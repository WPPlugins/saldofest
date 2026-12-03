<?php
/**
 * The safety net under invoice delivery (Befund K-4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * An invoice that stays `not_sent` is an invoice the customer never got, and
 * before this it could stay that way forever without a single sign of it.
 *
 * The default delivery way rides along on WooCommerce's own customer mail:
 * the attachment filter appends the PDF while that mail is being built. That
 * works - once the invoice exists before the mail, which is what the trigger
 * change fixes. But it can only ever work when a mail actually follows, and
 * four ordinary situations mean none does:
 *
 *   - the merchant issues by hand from the order screen,
 *   - the shop has the WooCommerce customer mail switched off,
 *   - WooCommerce defers its mails (feature `deferred_transactional_emails`,
 *     present since WC 10.8) and the deferral fails,
 *   - the mail goes out but carries no attachment because the PDF was not
 *     readable at that moment.
 *
 * So the state is checked again a few minutes later, and whatever is still
 * undelivered is sent as its own mail: `not_sent` rows after a short grace
 * period, `failed` rows when their next attempt on the F-E03 ladder is due.
 * Nothing here sends twice - every row is claimed in the database before it
 * goes out (`InvoicesRepo::claim_delivery()`, Befund B-5), so two overlapping
 * runs cannot both send it. The attachment way marks nothing as `sent` while
 * WooCommerce is still building its mail; it notes the intent, and `sent`
 * follows once WordPress has accepted the mail (Befund A5-7). (P-10-035: this
 * paragraph described the attachment way from before A5-7.)
 *
 * Paket 4 (LGP-0231-009): Hier stand „present in WC 11“. Die Warteschlange
 * `DeferredEmailQueue` traegt `@since 10.8.0` (nachgelesen in WooCommerce 11.2.1).
 *
 * Two schedules, deliberately not a render hook. An hourly recurrence is the
 * floor, and one single event a few minutes after an undelivered issuing is
 * the fast path. Doing it on page load instead - the way the daily checksum
 * catch-up does - would mean opening a tab sends real mail to real
 * customers, and a side effect that large does not belong on a GET.
 */
final class DeliverySweep {

	/** The hourly floor. */
	public const CRON_HOOK = 'saldofest_invoice_delivery_sweep';

	/** The single run shortly after an invoice was left undelivered. */
	public const SOON_HOOK = 'saldofest_invoice_delivery_soon';

	/** Give the ordinary way its chance before stepping in. */
	private const GRACE_S = 300;

	/** Never more than this in one run - a mail storm is its own defect. */
	private const MAX_PER_RUN = 25;

	/**
	 * Ensure the hourly recurrence exists (module activation, plugin load).
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Remove the recurrence (module switched off).
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Ask for a sweep soon after an invoice was issued but not delivered.
	 */
	public static function schedule(): void {
		if ( false === wp_next_scheduled( self::SOON_HOOK ) ) {
			wp_schedule_single_event( time() + self::GRACE_S + 60, self::SOON_HOOK );
		}
	}

	/**
	 * Der Haken selbst, fuer beide Haken (Befund P-8-014).
	 *
	 * `do_action()` verwirft den Rueckgabewert eines Rueckrufs. `run()`
	 * antwortet mit der Zahl der versendeten Rechnungen, weil ein manueller
	 * Aufruf sie braucht; der Cron-Weg braucht sie nicht, und ein Haken, der
	 * trotzdem etwas zurueckgibt, verspricht eine Auswertung, die es nicht
	 * gibt. Was der Haendler von diesem Weg wissen muss, schreibt `run()`
	 * selbst ins Protokoll.
	 *
	 * Die Huelle nimmt ABSICHTLICH kein Argument: WordPress reicht an einen
	 * Cron-Rueckruf die Argumente des geplanten Ereignisses weiter, und ein
	 * `$now` von dort waere eine fremde Uhr.
	 */
	public static function on_cron(): void {
		self::run();
	}

	/**
	 * Send everything that is still undelivered and old enough.
	 *
	 * @param int|null $now Clock override for tests.
	 * @return int Number of invoices actually handed to wp_mail.
	 */
	public static function run( ?int $now = null ): int {
		$now = $now ?? time();
		// Paket 4 (LGP-5154-003): Hier endete der Feger, sobald die Rechnungsstellung aus war - Rechnungen, die beim
		// Ausschalten noch „nicht zugestellt“ oder „Zustellung fehlgeschlagen“ standen, erreichten ihre Kaeufer nie. Sie sind
		// ausgestellt (§ 14 Abs. 2 UStG); der Schalter haelt neue Rechnungen an, nicht die Zustellung der vorhandenen. Nur ein
		// Shop, der nie eine ausgestellt hat, faellt hier gleich durch.
		if ( ! InvoiceSettings::active() && ! InvoicesRepo::gibt_es_welche() ) {
			return 0;
		}
		// Bauplan „Richtiger Shop“, E3 (LGP-5154-004): Der Feger einer Kopie
		// schickte die offenen Rechnungen des Originals an dessen echte
		// Käufer. Angehalten wird VOR dem Beanspruchen - sonst nähme der Feger
		// die Zeile in die Hand und plante sich im Kreis neu ein. Die Zeilen
		// bleiben `not_sent` und gehen nach der Bestätigung hinaus.
		if ( \Saldofest\Installation::angehalten() ) {
			\Saldofest\Installation::melde();
			return 0;
		}
		$sent = 0;
		foreach ( self::pending( $now ) as $row ) {
			/*
			 * BEFUND B-5: erst in Anspruch nehmen, dann versenden.
			 *
			 * Zwischen "gelesen" und "auf `sent` gesetzt" lag bisher der ganze
			 * Mailversand, ohne irgendeine Inanspruchnahme dazwischen. Zwei
			 * ueberlappende Laeufe schickten dieselbe Rechnung zweimal an
			 * dieselbe Kundin - und ueberlappende Laeufe sind bei WP-Cron der
			 * Normalfall: Der Feger haengt an ZWEI Haken, `wp-cron.php` ist
			 * oeffentlich erreichbar und wird von jedem Seitenaufruf
			 * angestossen, und die `doing_cron`-Sperre ist eine Transiente,
			 * kein Riegel. Auf einem Shop mit `DISABLE_WP_CRON` und einem
			 * Systemtakt jede Minute ueberlappt ein Feger, der bis zu 25 Mails
			 * schickt, regelmaessig mit dem naechsten.
			 *
			 * Entscheiden tut die Datenbank, nicht dieser Prozess: Nur wer
			 * genau eine betroffene Zeile zurueckbekommt, versendet.
			 */
			if ( ! InvoicesRepo::claim_delivery( (int) $row['id'], (string) $row['delivery_status'], $now ) ) {
				continue;
			}
			$order = wc_get_order( (int) $row['woo_order_id'] );
			if ( ! $order instanceof \WC_Order ) {
				// The order is gone; the invoice stays valid and stays a
				// document, but there is nobody left to send it to. Recorded
				// rather than skipped - a row that keeps coming back and can
				// never be handled would keep the sweep circling forever.
				InvoicesRepo::update_delivery(
					(int) $row['id'],
					array(
						'delivery_status' => 'failed',
						'delivery_error'  => __( 'Die zugehörige Bestellung existiert nicht mehr; es gibt keine Empfängeradresse. Die Rechnung bleibt gültig und steht hier zum Download.', 'saldofest' ),
					)
				);
				continue;
			}
			// force = true: this IS the separate mail. Without it Delivery
			// would hand the job back to the attachment way that already
			// did not happen.
			if ( Delivery::send( (int) $row['id'], $order, true ) ) {
				++$sent;
			}
			if ( $sent >= self::MAX_PER_RUN ) {
				break;
			}
		}
		if ( $sent > 0 ) {
			Log::info( 'invoice_delivery_sweep', 'Delivered invoices that the order mail did not carry.', array( 'sent' => $sent ) );
		}
		// Anything left over gets the next slot rather than the next month.
		if ( array() !== self::pending( $now ) ) {
			self::schedule();
		}
		return $sent;
	}

	/**
	 * Undelivered invoices older than the grace period.
	 *
	 * @param int $now Unix seconds.
	 * @return array<int, array<string, mixed>>
	 */
	private static function pending( int $now ): array {
		// A5-7: der zweite Zeitpunkt ist die F-E03-Leiter. Bis hierher sah
		// der Feger `failed` ueberhaupt nicht an - eine abgelehnte Zustellung
		// wurde nie wieder versucht.
		// Bauplan „Richtiger Shop“, E4: Was vor einem Umzug offen war, kann
		// der alte Server schon zugestellt haben. Bis der Händler entschieden
		// hat, bleibt es liegen.
		$vorher = \Saldofest\Installation::vorher();
		$ab     = null !== $vorher && \Saldofest\Installation::VORHER_OFFEN === $vorher['entscheidung']
			? gmdate( 'Y-m-d H:i:s', $vorher['grenze'] )
			: '1000-01-01 00:00:00';
		return InvoicesRepo::undelivered( gmdate( 'Y-m-d H:i:s', $now - self::GRACE_S ), gmdate( 'Y-m-d H:i:s', $now ), self::MAX_PER_RUN, $ab );
	}
}
