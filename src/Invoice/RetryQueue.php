<?php
/**
 * F-E04's second half: the retry that Blaupause 6.1 schedules (Befund A5-14).
 *
 * The catalogue says "Vorgang bricht folgenlos ab und wird in 30 s
 * wiederholt (max. 3 Versuche); keine zweite Nummer". Read literally that is
 * an APPOINTMENT, not a sleep - and the difference matters, because the
 * abort happens inside whatever request asked for the invoice. Until today
 * the code slept a second (against the 30 it promises) and, worse, slept it
 * ON TOP of MySQL's own lock wait, which has no bound of its own. In the
 * ordinary case that request is the customer's checkout.
 *
 * So the invoice is not issued now; it is issued shortly. Nothing was
 * created, no number was drawn, and the order is unchanged - the whole draw
 * runs inside one transaction that rolled back.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Schedules further goes at an invoice whose number was locked - growing apart, for about an hour (LGP-0295-006).
 */
final class RetryQueue {

	/** The single-event hook carrying one order. */
	public const HOOK = 'saldofest_invoice_issue_retry';

	/** 6.1 F-E04, verbatim: "wird in 30 s wiederholt". */
	public const DELAY_S = 30;

	/**
	 * Wie viele Versuche die Leiter hat, dieser eingeschlossen (Paket 4, LGP-0295-006; Blaupause 6.1 F-E04 sagte 3).
	 *
	 * Drei Versuche in einer Minute trugen einen einzelnen Halter der Sperre, aber keine Welle: Ein Gutschein-Newsletter,
	 * zehn Bestellungen in derselben Sekunde, und nach dem dritten Mal stand an der Bestellung „bitte von Hand
	 * ausloesen“ - fuer eine Sperre, die eine Minute spaeter frei war. Die Leiter laeuft jetzt rund eine Stunde, mit
	 * wachsendem Abstand (`verzoegerung()`); erst danach ist es ein Fall fuer den Haendler.
	 */
	public const MAX_ATTEMPTS = 8;

	/** Laengster Abstand zwischen zwei Versuchen. */
	private const MAX_DELAY_S = 3600;

	/** Where the attempt count lives while the ladder runs. */
	private const META = '_saldofest_invoice_lock_attempts';

	/**
	 * The one outcome the ladder counts (Befund A09-10).
	 *
	 * Everything else - a failed runtime check, a PDF that would not build -
	 * is a different story with its own screen, and it must not spend a rung
	 * of the numbering ladder.
	 */
	public const LOCK_OUTCOME = 'numbering_locked';

	/**
	 * The orders whose ladder is running, as an option (Befund A10-05,
	 * HP-02).
	 *
	 * The counter alone lives in order meta, and meta cannot be asked
	 * "which orders have you?" without a query over every order. That is why
	 * no boot path ever looked: the question was too expensive to ask on
	 * every request. As a list it costs one option read.
	 *
	 * It is a FINDING AID, not the truth. The truth stays the meta counter;
	 * this list may hold an order whose ladder ended, and the retry then
	 * finds an invoice that already exists and stops.
	 */
	private const OPTION_PENDING = 'saldofest_invoice_retry_orders';

	/**
	 * Hook the retry.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ), 10, 2 );
	}

	/**
	 * Ask for another go after `verzoegerung()`, unless the ladder is done.
	 *
	 * Paket 4 (Durchsicht, [836]): Die Antwort sagt, wann - oder null, wenn die Leiter zu Ende ist. Bis dahin meldete
	 * jeder Fehlversuch „in 30 Sekunden“, auch der letzte, nach dem nichts mehr von selbst geschah.
	 *
	 * @param int                       $order_id Order id.
	 * @param string                    $type     Document type.
	 * @param array<string, mixed>|null $original The cancelled invoice, for a storno.
	 * @return int|null Sekunden bis zum naechsten Versuch; null, wenn keiner mehr kommt.
	 */
	public static function schedule_issue( int $order_id, string $type, ?array $original = null ): ?int {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}
		$attempts = (int) $order->get_meta( self::META ) + 1;
		if ( $attempts >= self::MAX_ATTEMPTS ) {
			// Last rung: F-E04 says "erst nach dem letzten Fehlversuch wie
			// F-E02" - no number consumed, nothing on disk, and a sentence
			// the merchant can act on. The order carries the reason the same
			// way F-E06 and F-E07 do (3.16).
			$order->delete_meta_data( self::META );
			$order->update_meta_data( '_saldofest_invoice_blocked', self::satz_am_ende() );
			$order->update_meta_data( '_saldofest_invoice_blocked_code', 'F-E04' );
			$order->save();
			self::forget( $order_id );
			Log::error( 'F-E04', 'The numbering lock held for all ' . self::MAX_ATTEMPTS . ' attempts; no number was consumed.', array( 'order' => $order_id ) );
			return null;
		}
		$order->update_meta_data( self::META, (string) $attempts );
		$order->save();
		self::remember( $order_id );
		$abstand = self::verzoegerung( $attempts );
		if ( false === wp_next_scheduled( self::HOOK, array( $order_id, $type ) ) ) {
			wp_schedule_single_event( time() + $abstand, self::HOOK, array( $order_id, $type ) );
		}
		unset( $original );
		Log::info( 'F-E04', 'The numbering counter was locked; the invoice is retried in ' . $abstand . ' s.', array( 'order' => $order_id ) );
		return $abstand;
	}

	/**
	 * Was an der Bestellung steht, wenn die Leiter zu Ende ist - ein Fall fuer den Haendler.
	 */
	public static function satz_am_ende(): string {
		return sprintf(
			/* translators: %s: number of attempts */
			__( 'Der Rechnungsnummernkreis war bei %s Versuchen über rund eine Stunde jedes Mal belegt. Es wurde keine Nummer verbraucht und nichts erzeugt. Lösen Sie die Rechnung im Bereich „E-Rechnung“ mit „Erneut versuchen“ aus; bleibt es dabei, senden Sie uns die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' ),
			\Saldofest\Format::count( self::MAX_ATTEMPTS )
		);
	}

	/**
	 * Ein Abstand aus `verzoegerung()` in Worten, fuer „… versucht es in %s noch einmal“ (Paket 4, Durchsicht).
	 *
	 * @param int $sekunden Abstand in Sekunden.
	 */
	public static function abstand_in_worten( int $sekunden ): string {
		if ( $sekunden >= 3600 ) {
			return __( 'einer Stunde', 'saldofest' );
		}
		if ( $sekunden >= 60 ) {
			$minuten = intdiv( $sekunden, 60 );
			/* translators: %s: minutes */
			return sprintf( _n( '%s Minute', '%s Minuten', $minuten, 'saldofest' ), \Saldofest\Format::count( $minuten ) );
		}
		/* translators: %s: seconds */
		return sprintf( _n( '%s Sekunde', '%s Sekunden', $sekunden, 'saldofest' ), \Saldofest\Format::count( $sekunden ) );
	}

	/**
	 * Der Abstand vor dem naechsten Versuch: 30 s, dann jeweils das Doppelte, hoechstens eine Stunde. Rein.
	 *
	 * Der erste Abstand ist der aus 6.1 F-E04 („in 30 s wiederholt“). Danach waechst er, damit eine Welle sich
	 * auseinanderzieht, statt im selben Takt wieder gegeneinander anzulaufen.
	 *
	 * @param int $versuch Der wievielte Versuch gerade scheiterte (1 = der erste).
	 */
	public static function verzoegerung( int $versuch ): int {
		return (int) min( self::MAX_DELAY_S, self::DELAY_S * ( 2 ** max( 0, $versuch - 1 ) ) );
	}

	/**
	 * Move ONE issuing out of the customer request, without touching the
	 * numbering ladder (Befund F1-01, A5-10).
	 *
	 * These are two different reasons to postpone, and until the 14.09.2026
	 * they shared one path. `schedule_issue()` is the F-E04 ladder: it counts
	 * attempts, logs "the numbering counter was locked", and on its last rung
	 * writes that the numbering circle was locked at every attempt.
	 * A missing serializer cache is none of that - the numbering circle was
	 * never locked, nothing was ever drawn, and the diagnosis sent the
	 * merchant looking for a lock that does not exist.
	 *
	 * The deferral itself stays right (A5-10): two seconds of cold generation
	 * do not belong in a checkout request. And the deferred run issues COLD
	 * if the cache is still missing - nobody is waiting on a cron request.
	 *
	 * @param int $order_id Order id.
	 */
	public static function schedule_cold( int $order_id ): void {
		self::remember( $order_id );
		if ( false === wp_next_scheduled( self::HOOK, array( $order_id, InvoicesRepo::TYPE_INVOICE ) ) ) {
			wp_schedule_single_event( time() + self::DELAY_S, self::HOOK, array( $order_id, InvoicesRepo::TYPE_INVOICE ) );
		}
	}

	/**
	 * The scheduled go.
	 *
	 * @param int    $order_id Order id.
	 * @param string $type     Document type.
	 */
	public static function run( $order_id, $type = InvoicesRepo::TYPE_INVOICE ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( InvoicesRepo::TYPE_INVOICE !== (string) $type ) {
			// A storno carries the invoice it withdraws, and that reference
			// cannot survive a cron argument. It is a merchant action with a
			// screen in front of it - the button says so and stays the way
			// back.
			// Paket 4 (LGP-0230-014): und die Merkliste vergisst ihn - ein Termin von vorher stand dort sonst fuer immer.
			self::forget( (int) $order_id );
			return;
		}
		$result = Issuer::issue( $order );
		if ( true === ( $result['ok'] ?? false ) ) {
			$order->delete_meta_data( self::META );
			$order->delete_meta_data( '_saldofest_invoice_blocked' );
			$order->delete_meta_data( '_saldofest_invoice_blocked_code' );
			$order->save();
			self::forget( (int) $order_id );
			return;
		}
		// Befund A09-10: Hier endete die Methode. Ein Fehlschlag, der KEINE
		// Sperre war - eine F-E01-Pruefung, ein F-E02-Fehler beim PDF -, liess
		// den Sperrzaehler stehen. Er zaehlt aber nur eines: wie oft der
		// Nummernkreis in Folge belegt war. Ein stehengebliebener Zaehler
		// verkuerzt die Leiter des NAECHSTEN echten Sperrfalls, und beim
		// dritten Mal steht in der Bestellung "dreimal hintereinander belegt"
		// fuer einen Kreis, der einmal belegt war.
		if ( self::LOCK_OUTCOME !== (string) ( $result['reason'] ?? '' ) ) {
			$order->delete_meta_data( self::META );
			$order->save();
			self::forget( (int) $order_id );
		}
	}

	/**
	 * The orders whose ladder is running, newest last.
	 *
	 * @return array<int, int>
	 */
	public static function pending_orders(): array {
		$rows = get_option( self::OPTION_PENDING, array() );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $id ) {
			$id = (int) $id;
			if ( 0 !== $id && ! in_array( $id, $out, true ) ) {
				$out[] = $id;
			}
		}
		// Bounded on purpose: a shop whose numbering has been broken for a
		// week must not hand the boot path an unbounded list.
		return array_slice( $out, -100 );
	}

	/**
	 * Put an order on the finding aid.
	 *
	 * @param int $order_id Order id.
	 */
	private static function remember( int $order_id ): void {
		$rows = self::pending_orders();
		if ( in_array( $order_id, $rows, true ) ) {
			return;
		}
		$rows[] = $order_id;
		update_option( self::OPTION_PENDING, array_slice( $rows, -100 ), false );
	}

	/**
	 * Take an order off it again.
	 *
	 * @param int $order_id Order id.
	 */
	private static function forget( int $order_id ): void {
		$rows = array_values( array_filter( self::pending_orders(), static fn( int $id ): bool => $id !== $order_id ) );
		if ( array() === $rows ) {
			delete_option( self::OPTION_PENDING );
			return;
		}
		update_option( self::OPTION_PENDING, $rows, false );
	}
	// Paket 4 (LGP-0231-010): Hier stand `clear()` - kein Aufrufer im ganzen Baum; `run()` vergisst selbst.
}
