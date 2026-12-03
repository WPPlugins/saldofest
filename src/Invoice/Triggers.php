<?php
/**
 * Issuing triggers and the optional order/checkout fields
 * (Blaupause 3.16, 4.x Ablauf 7).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Invoice\Cii\Identifiers;
use Saldofest\Invoice\Cii\LeitwegId;
use Saldofest\Log;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the configured trigger to WooCommerce status changes and adds
 * the Leitweg-ID and USt-IdNr. fields where configured.
 */
final class Triggers {

	/**
	 * Wie viele Rechnungen eine Anfrage hoechstens im Statushaken selbst ausstellt (Paket 4, LGP-0230-015).
	 *
	 * Eine Kassenanfrage hat eine Bestellung. Eine Sammelaktion der Bestellliste („Status ändern zu Abgeschlossen“)
	 * oder ein REST-Stapel einer Warenwirtschaft hat bis zu hundert - und jede Rechnung kostet ein bis vier Sekunden.
	 * Nach zwanzig bis dreissig riss das Zeitlimit die Anfrage ab: Die Bestellung, deren Rechnung gerade entstand, war
	 * schon gespeichert, bekam aber weder Rechnung noch Spur. Die erste entsteht weiter sofort - vor der Mail, an der sie
	 * haengt (K-4) -, jede weitere einen Augenblick spaeter im Hintergrund (`RetryQueue::schedule_cold()`).
	 */
	public const SOFORT_JE_ANFRAGE = 1;

	/**
	 * Wie viele Rechnungen diese Anfrage schon im Statushaken ausgestellt hat.
	 *
	 * @var int
	 */
	private static int $sofort = 0;

	/** Meta an der Bestellung: Betrag und Steuer der Bestellung, als ihre Rechnung entstand (Paket 4, LGP-0230-009). */
	public const BESTELLSTAND = '_saldofest_rechnung_bestellstand';

	/** Meta an der Bestellung: der Satz, wenn die Bestellung nach der Rechnung geaendert wurde (Paket 4, LGP-0230-009). */
	public const ABWEICHUNG = '_saldofest_rechnung_abweichung';

	/** Meta an der Bestellung: die eigene Rechnungsadresse der Kundschaft (Paket 4, LGP-0295-011). */
	public const RECHNUNGS_EMAIL = '_saldofest_invoice_email';

	/** Die Sammelaktion der Bestellliste (Paket 4, LGP-0422-002). */
	private const SAMMELAKTION = 'saldofest_rechnungen_ausstellen';

	/** Hoechstens so viele Bestellungen je Sammelaktion - so viele haelt die Wiederholungsliste (`RetryQueue`). */
	private const SAMMEL_HOECHSTENS = 100;

	/**
	 * Hook everything (only effective while the module is active).
	 */
	public static function register(): void {
		// Befund K-4. The intention was right and the hook was wrong: the
		// invoice has to exist BEFORE WooCommerce builds its customer mail on
		// the same transition, and `woocommerce_order_status_changed` is the
		// LAST of the three hooks a transition fires, not the first.
		//
		// WC_Order::status_transition() (verified against WooCommerce 11.1.0,
		// includes/class-wc-order.php) fires, in this order:
		//
		// 1. woocommerce_order_status_{to} (line 457), then
		// 2. woocommerce_order_status_{from}_to_{to} (line 477), then
		// 3. woocommerce_order_status_changed (line 478)
		//
		// and WC_Emails hooks the customer mails at priority 10 on (2) - and,
		// for a completed order, on (1) itself. So the old registration ran
		// after the mail had gone out, the attachment filter found nothing,
		// and Delivery::send() then returned without sending because it
		// assumed the attachment had done the job. A shop whose orders end at
		// "processing" never delivered an invoice at all.
		//
		// Hooking (1) fixes both ends: priority 5 beats the completed mail at
		// 10, and (1) also fires for a transition WITHOUT a previous status,
		// which (3) does not - so the coverage grows rather than shrinks.
		add_action( 'woocommerce_order_status_processing', array( self::class, 'on_processing' ), 5, 2 );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'on_completed' ), 5, 2 );
		// Paket 4 ([833] 18, LGP-0230-017, Durchsicht): Kauf auf Rechnung, Scheck, Nachnahme stehen bis zur Zahlung „In
		// Wartestellung“ - und die Kundin zahlt erst NACH der Rechnung. Nur fuer diese Zahlarten, nie fuer Vorkasse.
		add_action( 'woocommerce_order_status_on-hold', array( self::class, 'on_on_hold' ), 5, 2 );
		// The safety net for everything the attachment way cannot reach:
		// manual issuing, a shop with the WooCommerce mail switched off, and
		// WooCommerce's own deferred delivery (feature
		// `deferred_transactional_emails`).
		add_action( DeliverySweep::CRON_HOOK, array( DeliverySweep::class, 'on_cron' ) );
		add_action( DeliverySweep::SOON_HOOK, array( DeliverySweep::class, 'on_cron' ) );
		// Manual issuing via the order-actions select (the only path when
		// issue_trigger = manual; available for the other triggers too).
		add_filter( 'woocommerce_order_actions', array( self::class, 'order_action' ), 10, 2 );
		add_action( 'woocommerce_order_action_saldofest_issue_invoice', array( self::class, 'on_manual_issue' ) );

		// (a) The order-edit fields. Until Muster M-4 the buyer's USt-IdNr. had
		// NO field here at all - it could only ever be captured in the classic
		// checkout, and a tax-free EU B2B order that arrived without it stayed
		// at F-E01 forever, under a message telling the merchant to add the
		// number "in der Bestellung" (Befund A5-2). It is not tied to
		// XRechnung: an intra-community supply needs the number either way.
		//
		// Paket 4 (LGP-5154-009): ... und nicht an das Rechnungsmodul. R8 haelt den Export einer steuerfreien
		// EU-Lieferung ohne Nummer an und schickt den Haendler in die Bestellung - auch in einem Shop, der seine
		// Rechnungen woanders schreibt. Dort fand er bis Paket 4 kein Feld.
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( self::class, 'admin_invoice_fields' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'save_admin_invoice_fields' ) );

		$settings = InvoiceSettings::all();
		if ( ! InvoiceSettings::active() ) {
			DeliverySweep::unschedule();
			return;
		}
		// The hourly sweep is planted at `init` by `Plugin::ensure_schedules()`
		// ([584], O-4-017) - not here, on `plugins_loaded`.

		// Paket 4 (LGP-6011-027): Was zu dieser Bestellung ausgestellt ist, steht auf der Bestellseite.
		Rechnungsbox::register();
		// Paket 4 (LGP-0422-002): Bestellungen ohne Rechnung lassen sich in der Bestellliste gesammelt nachholen.
		add_filter( 'bulk_actions-edit-shop_order', array( self::class, 'sammelaktion_anbieten' ) );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( self::class, 'sammelaktion_anbieten' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( self::class, 'sammelaktion_ausfuehren' ), 10, 3 );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( self::class, 'sammelaktion_ausfuehren' ), 10, 3 );
		// Paket 4 (LGP-0230-009): Betrag und Steuer der Bestellung, als ihre Rechnung entstand - aus jeder Tuer, die
		// ausstellt; und der Vergleich, wann immer WooCommerce die Bestellung neu rechnet.
		add_action( 'saldofest_invoice_issued', array( self::class, 'bestellstand_merken' ) );
		add_action( 'woocommerce_order_after_calculate_totals', array( self::class, 'nach_neuberechnung' ), 10, 2 );

		// (b) Block checkout, through WooCommerce's own additional-fields API.
		add_action( 'woocommerce_init', array( self::class, 'register_block_fields' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'adopt_block_fields' ) );
		add_action( 'woocommerce_blocks_validate_location_contact_fields', array( self::class, 'block_kontakt_pruefen' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'block_bestellung_pruefen' ), 10, 2 );

		$kasse = false;
		if ( true === ( $settings['format']['xrechnung_for_public_buyers'] ?? false ) ) {
			// (c) optional classic-checkout field (3.16).
			add_filter( 'woocommerce_checkout_fields', array( self::class, 'checkout_leitweg_field' ) );
			$kasse = true;
		}
		// Own USt-IdNr. checkout field only when no foreign field exists
		// (5.9.7 priority chain step 2) and only when the merchant left it
		// on - it changes their public checkout (Befund I-4).
		if ( false !== ( $settings['format']['vat_checkout_field'] ?? true ) && ! self::foreign_vat_field_present() ) {
			add_filter( 'woocommerce_checkout_fields', array( self::class, 'checkout_vat_field' ) );
			$kasse = true;
		}
		if ( $kasse ) {
			add_action( 'woocommerce_checkout_update_order_meta', array( self::class, 'save_checkout_fields' ) );
			// Paket 4 (LGP-5055-016, LGP-5152-006, LGP-5152-008): Was die Ausstellung spaeter verweigert, prueft schon
			// die Kasse - dort kann die Kundin es selbst berichtigen.
			add_action( 'woocommerce_after_checkout_validation', array( self::class, 'checkout_pruefen' ), 10, 2 );
		}
	}

	/**
	 * An order reached "in Bearbeitung".
	 *
	 * @param int   $order_id Order id.
	 * @param mixed $order    The order.
	 */
	public static function on_processing( $order_id, $order = null ): void {
		self::gekapselt( (int) $order_id, $order, 'processing' );
	}

	/**
	 * An order reached "abgeschlossen".
	 *
	 * @param int   $order_id Order id.
	 * @param mixed $order    The order.
	 */
	public static function on_completed( $order_id, $order = null ): void {
		self::gekapselt( (int) $order_id, $order, 'completed' );
	}

	/**
	 * An order reached "in Wartestellung" - only a payment the customer makes after the invoice (Paket 4, [833] 18).
	 *
	 * @param int   $order_id Order id.
	 * @param mixed $order    The order.
	 */
	public static function on_on_hold( $order_id, $order = null ): void {
		$bestellung = $order instanceof \WC_Order ? $order : wc_get_order( (int) $order_id );
		if ( ! $bestellung instanceof \WC_Order || ! OrderInvoiceData::zahlt_nach_der_rechnung( (string) $bestellung->get_payment_method() ) ) {
			return;
		}
		self::gekapselt( (int) $order_id, $bestellung, 'on-hold' );
	}

	/**
	 * Ob ein Statuswechsel beim eingestellten Ausloeser eine Rechnung ausstellt (rein).
	 *
	 * „In Wartestellung“ erreicht diese Frage nur ueber `on_on_hold()`, also nur mit einer Zahlart, bei der die Kundin
	 * nach der Rechnung zahlt (Paket 4, [833] 18, LGP-0230-017) - nie Vorkasse.
	 *
	 * @param string $ausloeser  `issue_trigger` der Einstellungen.
	 * @param string $new_status Der neue Status ohne `wc-`.
	 */
	public static function loest_aus( string $ausloeser, string $new_status ): bool {
		if ( 'on_completed' === $ausloeser ) {
			return 'completed' === $new_status;
		}
		return 'on_payment' === $ausloeser
			&& ( in_array( $new_status, \Saldofest\Extf\OrderStatuses::PAID, true ) || 'on-hold' === $new_status );
	}

	/**
	 * Der Rechnungsweg im Statushaken - und nichts, was ihn verlaesst (Paket 4, LGP-0313-006).
	 *
	 * WooCommerce ruft diesen Haken in `WC_Order::status_transition()` in EINEM `try` mit den Kundenmails, den
	 * Download-Rechten, den Zaehlern und den Haken fremder Plugins. Eine Ausnahme, die hier herausfiel, brach den ganzen
	 * Block ab: keine Bestellbestaetigung, kein Lagerabgang, die rohe englische Meldung als Bestellnotiz - und ein `Error`
	 * endete im Bezahlvorgang als fataler Fehler. `Issuer::issue()` faengt seit Paket 4 (LGP-1007-009) seine eigene
	 * Arbeit; was davor laeuft - Herkunft, Einstellungen, die Pruefung auf eine fremde Rechnung, das Vertagen -, faengt
	 * diese Huelle. Ein Fehler im Rechnungsweg bleibt ein Rechnungsfehler.
	 *
	 * @param int    $order_id   Order id.
	 * @param mixed  $order      The order.
	 * @param string $new_status The status just reached.
	 */
	private static function gekapselt( int $order_id, $order, string $new_status ): void {
		try {
			self::maybe_issue( $order_id, $order, $new_status );
		} catch ( \Throwable $error ) {
			self::im_haken_gescheitert( $order_id, $error );
		}
	}

	/**
	 * Issue per issue_trigger (on_payment: processing or completed;
	 * on_completed: completed only; manual: never).
	 *
	 * @param int    $order_id   Order id.
	 * @param mixed  $order      The order (WooCommerce hands it over).
	 * @param string $new_status The status just reached.
	 */
	private static function maybe_issue( int $order_id, $order, string $new_status ): void {
		if ( ! InvoiceSettings::active() ) {
			return;
		}
		if ( ! $order instanceof \WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// Idempotent: one regular invoice per order. Deliberately NOT
		// `in_force()` (Befund A1-18) - a cancelled invoice is not in force,
		// but the order has had one, and issuing a second would be refused
		// by the dedupe key anyway.
		if ( InvoicesRepo::has_invoice( $order_id ) ) {
			// Paket 4 (LGP-0230-009): Ein erneuter Uebergang nach „In Bearbeitung“ ist der gewoehnliche Weg einer
			// Bestellung, die nach der Rechnung bearbeitet wurde (Wartestellung, Position geaendert, neu berechnet).
			// Er blieb hier stumm; jetzt haelt er die Rechnung gegen die Bestellung.
			self::abgleich( $order );
			return;
		}
		$trigger = (string) InvoiceSettings::all()['issue_trigger'];
		if ( ! self::loest_aus( $trigger, $new_status ) ) {
			return;
		}
		// Paket 4 (LGP-0230-016, LGP-0418-015): Nicht jede Bestellung, die einen bezahlten Status erreicht, ist ein
		// Verkauf, den dieser Shop heute in Rechnung stellt - eingespielte Altbestellungen, Kassen- und
		// Marktplatzbestellungen haben ihren Beleg schon. Von Hand bleibt die Rechnung moeglich; die Bestellung sagt,
		// warum keine von selbst kam.
		$grund = Herkunft::grund( $order, InvoiceSettings::aktiv_seit() );
		if ( null !== $grund ) {
			Herkunft::vermerke( $order, $grund );
			return;
		}
		// Paket 4 (LGP-5055-006, F-E05): Stellt ein anderes Plugin fuer diese Bestellung schon eine Rechnung aus, stellt
		// Saldofest keine zweite aus. Bis Paket 4 war das ein gelber Hinweis im Export, waehrend jede Bestellung zwei
		// Rechnungen mit zwei Nummern an die Kundschaft schickte.
		$fremd = ConflictDetection::fremde_rechnung( $order );
		if ( null !== $fremd ) {
			self::fremd_anhalten( $order, $fremd );
			return;
		}
		// Befund A5-10: Ohne Kompilat-Cache kostet JEDE Erzeugung rund vier
		// Sekunden (perf-M3), nicht nur die erste - und dieser Haken haengt
		// synchron am Zahlungsvorgang. 8.2 sagt fuer genau diesen Fall:
		// "Wird das Budget gerissen, ist die Erzeugung in einen
		// Hintergrundlauf zu verschieben, NICHT das Budget zu erhoehen."
		//
		// Die Rechnung entsteht dann Sekunden spaeter im geplanten Lauf; die
		// Zustellung faengt das Zustellnetz aus K-4 ohnehin ab, das genau
		// fuer den Fall gebaut wurde, dass keine Bestellmail folgt.
		// Befund F1-01 und A09-01, und sie sind eine Kette.
		//
		// Hier stand: "kein Zwischenspeicher, also vertagen". Vertagt wurde
		// auf die Wiederholung der Nummernziehung - und das ist die SPERR-Leiter.
		// Sie erhoeht `_saldofest_invoice_lock_attempts`, protokolliert
		// "F-E04 the numbering counter was locked" und schreibt beim dritten
		// Mal "Der Rechnungsnummernkreis war dreimal hintereinander belegt".
		// Der Nummernkreis war nie gesperrt. Auf jedem Host, auf dem die
		// Eigentuemerpruefung falsch antwortete (A09-01: ueberall, wo
		// PHP-Dateien einem anderen Benutzer gehoeren als dem Prozess), traf
		// das JEDE Rechnung - und ohne zuverlaessigen WP-Cron entstand nie
		// eine.
		//
		// Paket 4 (LGP-0323-003, [833]): UND DAS VERTAGEN SELBST GEHT. Es stand auf „zwei Sekunden kalte Erzeugung“
		// (A5-10, [89]) - gemessen im selben Prozess nach einem ersten Durchgang. In frischen Prozessen, wie jede Anfrage
		// einer ist, kostet die Erzeugung ohne Zwischenspeicher 0,145 s, mit ihm 0,133 s (20.10.2026,
		// `build-einvoice/measure-cache.php`). Vertagt, lag die Rechnung der Bestellbestaetigung nicht bei - fuer einen
		// Unterschied von Hundertsteln. Gesagt wird es weiter einmal im Protokoll.
		if ( null === \Saldofest\Export\Storage::cache_dir() ) {
			\Saldofest\Export\Storage::note_missing_cache();
		}
		// Paket 4 (LGP-0230-015): hoechstens eine Rechnung je Anfrage hier, jede weitere im Hintergrund.
		$kommandozeile = 'cli' === PHP_SAPI;
		if ( ! self::sofort_ausstellen( self::$sofort, $kommandozeile ) ) {
			RetryQueue::schedule_cold( $order_id );
			return;
		}
		++self::$sofort;
		Issuer::issue( $order );
	}

	/**
	 * Add the manual issuing entry to the order-actions select.
	 *
	 * Paket 4 (LGP-6011-026): Angeboten wurde der Eintrag jeder Bestellung, sobald das Modul an war - auch einer
	 * unbezahlten, einer erstatteten und einer mit Rechnung. Der Haendler waehlte ihn, las „Bestellung aktualisiert.“ und
	 * hielt die Rechnung fuer ausgestellt, waehrend nichts geschehen war. Jetzt steht er nur da, wo er etwas ausstellt.
	 *
	 * @param array<string, string> $actions Existing actions.
	 * @param mixed                 $order   The order WooCommerce shows (since WooCommerce 6.x).
	 * @return array<string, string>
	 */
	public static function order_action( $actions, $order = null ) {
		if ( ! is_array( $actions ) || ! InvoiceSettings::active() ) {
			return $actions;
		}
		if ( $order instanceof \WC_Order ) {
			if ( null !== InvoicesRepo::in_force( InvoicesRepo::for_order( $order->get_id() ) ) ) {
				return $actions;
			}
			if ( null !== Issuer::not_billable( $order ) ) {
				return $actions;
			}
		}
		$actions['saldofest_issue_invoice'] = Typografie::text( __( 'Rechnung ausstellen (Saldofest)', 'saldofest' ) );
		return $actions;
	}

	/**
	 * Manual issuing from the order screen (idempotent like the trigger).
	 *
	 * Paket 4 (LGP-6011-026): Das Ergebnis steht jetzt an der Bestellung - als Notiz, und was scheiterte zusaetzlich als
	 * Hinweis oben auf der Seite. Bis hierher endete jeder Ausgang in „Bestellung aktualisiert.“.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function on_manual_issue( $order ): void {
		if ( ! $order instanceof \WC_Order || ! InvoiceSettings::active() ) {
			return;
		}
		// Paket 4 (LGP-6011-021): Von Hand fragt dieser Weg nach einer GELTENDEN Rechnung - nach einem Storno stellt er
		// die Folgerechnung aus, wie es der Rat „storniert neu ausstellen“ verspricht. Der Ausloeser oben bleibt bei
		// `has_invoice()`: Von selbst entsteht nach einem Storno keine neue Rechnung (Befund A1-18).
		$geltend = InvoicesRepo::in_force( InvoicesRepo::for_order( $order->get_id() ) );
		if ( null !== $geltend ) {
			self::rueckmeldung(
				$order,
				sprintf(
					/* translators: %s: invoice number */
					__( 'Saldofest: Keine neue Rechnung – für diese Bestellung gilt schon die Rechnung %s. Soll eine neue sie ersetzen, stornieren Sie sie im Bereich E-Rechnung und wählen Sie die Bestellaktion danach noch einmal.', 'saldofest' ),
					(string) $geltend['number']
				),
				true
			);
			return;
		}
		$fremd = ConflictDetection::fremde_rechnung( $order );
		if ( null !== $fremd ) {
			self::fremd_anhalten( $order, $fremd );
			self::rueckmeldung( $order, self::keine_rechnung( $fremd ), true );
			return;
		}
		$ergebnis = Issuer::issue( $order );
		self::rueckmeldung( $order, self::ergebnis_satz( $ergebnis ), true !== ( $ergebnis['ok'] ?? false ) );
	}

	/**
	 * Whether a foreign VAT-id FIELD exists in the checkout (5.9.7, priority chain step 2).
	 *
	 * Paket 4 (LGP-5055-002, LGP-6005-004): Hier stand zusaetzlich `ConflictDetection::detect()` - jedes erkannte
	 * Rechnungs-Plugin galt als Lieferant eines Kassenfelds. Germanized (kostenlos) und „PDF Invoices & Packing Slips“
	 * bringen keines; die Kasse stand dann ohne USt-IdNr.-Feld da, waehrend die Einstellung sagte, es erscheine. Und
	 * `detect()` wirft bei fehlender Liste - hier, an `plugins_loaded` jeder Anfrage, ohne Fang: der kritische Fehler
	 * der ganzen Website. Gefragt wird jetzt nur die Liste der Plugins, die ein Feld bringen.
	 */
	private static function foreign_vat_field_present(): bool {
		return array() !== \Saldofest\Invoice\OrderInvoiceData::ust_id_plugins();
	}

	/**
	 * Darf diese Anfrage noch eine Rechnung im Statushaken ausstellen? (Paket 4, LGP-0230-015)
	 *
	 * Die Kommandozeile (WP-CLI, ein Import per `wp`) hat kein Zeitlimit, das reissen koennte - dort bleibt es bei der
	 * Ausstellung im Haken, wie bisher.
	 *
	 * @param int  $bisher         Wie viele sie schon ausgestellt hat.
	 * @param bool $ohne_zeitlimit Ob die Anfrage kein Zeitlimit hat (Kommandozeile).
	 */
	public static function sofort_ausstellen( int $bisher, bool $ohne_zeitlimit = false ): bool {
		return $ohne_zeitlimit || $bisher < self::SOFORT_JE_ANFRAGE;
	}

	/**
	 * Ein Wurf im Rechnungsweg des Statushakens: F-E02 an der Bestellung statt einer abgebrochenen Kasse (LGP-0313-006).
	 *
	 * @param int        $order_id Order id.
	 * @param \Throwable $error    What was thrown.
	 */
	private static function im_haken_gescheitert( int $order_id, \Throwable $error ): void {
		Log::error( 'F-E02', get_class( $error ) . ': ' . $error->getMessage(), array( 'order' => $order_id ) );
		try {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			$order->update_meta_data(
				'_saldofest_invoice_findings',
				wp_json_encode(
					array(
						array(
							'code'    => 'F-E02',
							'field'   => 'document',
							'message' => sprintf(
								/* translators: %s: order number */
								__( 'Die Rechnung zu Bestellung %s ist nicht entstanden: Beim Auslösen trat ein unerwarteter Fehler auf. Es wurde keine Rechnungsnummer verbraucht und nichts versendet; die Bestellung selbst ist vollständig. Wählen Sie „Erneut versuchen“ – bleibt der Fehler, senden Sie uns bitte die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' ),
								(string) $order->get_order_number()
							),
						),
					)
				)
			);
			$order->save();
		} catch ( \Throwable $zweiter ) {
			// Die Bestellung laesst sich gerade nicht schreiben - dann steht wenigstens das im Protokoll.
			Log::error( 'F-E02', 'The F-E02 finding could not be stored on the order: ' . get_class( $zweiter ) . ': ' . $zweiter->getMessage(), array( 'order' => $order_id ) );
		}
	}

	/**
	 * Eine fremde Rechnung haelt Saldofests Rechnung an (F-E05) - in derselben Form wie F-E07 (Paket 4, LGP-5055-006).
	 *
	 * @param \WC_Order $order Die Bestellung.
	 * @param string    $satz  Der Grund aus `ConflictDetection::fremde_rechnung()`.
	 */
	private static function fremd_anhalten( \WC_Order $order, string $satz ): void {
		$order->update_meta_data( '_saldofest_invoice_blocked', $satz );
		$order->update_meta_data( '_saldofest_invoice_blocked_code', 'F-E05' );
		$order->save();
		Log::warn( 'F-E05', 'Another invoicing plugin issues the invoice of this order; Saldofest issued none.', array( 'order' => $order->get_id() ) );
	}

	/**
	 * „Keine Rechnung ausgestellt: …“ - ein Grund als Notiz an der Bestellung.
	 *
	 * @param string $grund Der Grund, klein beginnend oder als ganzer Satz.
	 */
	private static function keine_rechnung( string $grund ): string {
		return sprintf(
			/* translators: %s: reason */
			__( 'Saldofest: Keine Rechnung ausgestellt – %s', 'saldofest' ),
			$grund
		);
	}

	/**
	 * Was die Ausstellung von Hand ergab, als ein Satz an den Haendler (Paket 4, LGP-6011-026).
	 *
	 * @param array<string, mixed> $ergebnis Antwort von `Issuer::issue()`.
	 */
	private static function ergebnis_satz( array $ergebnis ): string {
		if ( true === ( $ergebnis['ok'] ?? false ) ) {
			$row = InvoicesRepo::find( (int) ( $ergebnis['id'] ?? 0 ) );
			return sprintf(
				/* translators: %s: invoice number */
				__( 'Saldofest: Rechnung %s ausgestellt. Sie steht im Kasten „Rechnung (Saldofest)“ dieser Bestellung und im Bereich E-Rechnung.', 'saldofest' ),
				null === $row ? '' : (string) $row['number']
			);
		}
		if ( isset( $ergebnis['blocked'] ) ) {
			return self::keine_rechnung( (string) $ergebnis['blocked'] );
		}
		if ( true === ( $ergebnis['retried'] ?? false ) ) {
			return sprintf(
				/* translators: %s: time until the next attempt, e.g. "30 Sekunden" */
				__( 'Saldofest: Der Rechnungsnummernkreis war gerade belegt. Es wurde keine Nummer verbraucht; Saldofest versucht es in %s selbst noch einmal.', 'saldofest' ),
				RetryQueue::abstand_in_worten( (int) ( $ergebnis['retry_in'] ?? RetryQueue::verzoegerung( 1 ) ) )
			);
		}
		$befunde = (array) ( $ergebnis['findings'] ?? array() );
		return sprintf(
			/* translators: 1: number of findings, 2: first finding */
			_n(
				'Saldofest: Keine Rechnung ausgestellt – die Prüfung vor der Nummernvergabe hat %1$s Punkt gefunden: %2$s Es wurde keine Nummer verbraucht.',
				'Saldofest: Keine Rechnung ausgestellt – die Prüfung vor der Nummernvergabe hat %1$s Punkte gefunden, zuerst: %2$s Alle stehen im Bereich E-Rechnung; es wurde keine Nummer verbraucht.',
				max( 1, count( $befunde ) ),
				'saldofest'
			),
			\Saldofest\Format::count( max( 1, count( $befunde ) ) ),
			(string) ( $befunde[0]['message'] ?? '' )
		);
	}

	/**
	 * Eine Rueckmeldung an der Bestellung: immer als Notiz, ein Misserfolg zusaetzlich oben auf der Seite.
	 *
	 * @param \WC_Order $order       Die Bestellung.
	 * @param string    $satz        Der Satz.
	 * @param bool      $nicht_getan Ob die Handlung nichts ausgestellt hat.
	 */
	private static function rueckmeldung( \WC_Order $order, string $satz, bool $nicht_getan ): void {
		$order->add_order_note( Typografie::text( $satz ) );
		if ( $nicht_getan ) {
			self::bestellseitenhinweis( $satz );
		}
	}

	/**
	 * Ein Satz oben auf der Bestellseite nach dem Speichern - WooCommerces eigener Weg fuer Meldungen der Kaesten.
	 *
	 * @param string $satz Der Satz.
	 */
	private static function bestellseitenhinweis( string $satz ): void {
		// Die Klasse laedt WooCommerce nur in der Verwaltung; `add_error()` hat sie, seit es sie gibt.
		if ( class_exists( '\WC_Admin_Meta_Boxes' ) ) {
			\WC_Admin_Meta_Boxes::add_error( Typografie::text( $satz ) );
		}
	}

	/**
	 * Die Sammelaktion in der Bestellliste (Paket 4, LGP-0422-002).
	 *
	 * Eine Bestellung ohne Rechnung - weil das Plugin im Augenblick der Zahlung abgeschaltet war, weil der Ausloeser
	 * „von Hand“ ist - liess sich nur einzeln nachholen: Bestellung oeffnen, Aktion waehlen, speichern. Bei 200
	 * Bestellungen einer Woche rund 600 Klicks.
	 *
	 * @param array<string, string> $actions Bulk actions.
	 * @return array<string, string>
	 */
	public static function sammelaktion_anbieten( $actions ) {
		if ( is_array( $actions ) && current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			$actions[ self::SAMMELAKTION ] = Typografie::text( __( 'Rechnungen ausstellen (Saldofest)', 'saldofest' ) );
		}
		return $actions;
	}

	/**
	 * Die gewaehlten Bestellungen in den Hintergrund geben - und sagen, was mit jeder geschieht.
	 *
	 * Ausgestellt wird nicht in dieser Anfrage (LGP-0230-015: jede Rechnung kostet Sekunden), sondern ueber die
	 * Wiederholungsliste, die auch nach einem abgebrochenen Lauf weiss, was offen ist (`Cron::heal_queues()`).
	 *
	 * @param string          $redirect Where WooCommerce would go back to.
	 * @param string          $action   Chosen bulk action.
	 * @param array<int, int> $ids      Selected order ids.
	 * @return string Where to go back to.
	 */
	public static function sammelaktion_ausfuehren( $redirect, $action, $ids ) {
		if ( self::SAMMELAKTION !== (string) $action || ! is_array( $ids ) || ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			return $redirect;
		}
		$zahl = array(
			'geplant' => 0,
			'schon'   => 0,
			'nicht'   => 0,
			'fremd'   => 0,
		);
		foreach ( array_slice( array_map( 'intval', $ids ), 0, self::SAMMEL_HOECHSTENS ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			if ( null !== InvoicesRepo::in_force( InvoicesRepo::for_order( $order_id ) ) ) {
				++$zahl['schon'];
				continue;
			}
			if ( null !== Issuer::not_billable( $order ) ) {
				++$zahl['nicht'];
				continue;
			}
			$fremd = ConflictDetection::fremde_rechnung( $order );
			if ( null !== $fremd ) {
				self::fremd_anhalten( $order, $fremd );
				++$zahl['fremd'];
				continue;
			}
			RetryQueue::schedule_cold( $order_id );
			++$zahl['geplant'];
		}
		\Saldofest\Admin\Flash::set( 'erechnung', self::sammel_satz( $zahl, count( $ids ) > self::SAMMEL_HOECHSTENS ) );
		return \Saldofest\Admin\AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'ok' ) );
	}

	/**
	 * Der Satz nach der Sammelaktion - nur die Teile, die vorkamen.
	 *
	 * @param array{geplant: int, schon: int, nicht: int, fremd: int} $zahl     Wie viele Bestellungen in welcher Lage.
	 * @param bool                                                    $gekappt Ob mehr als die Obergrenze gewaehlt war.
	 */
	public static function sammel_satz( array $zahl, bool $gekappt ): string {
		$teile = array(
			sprintf(
				/* translators: %s: number of orders */
				_n( 'Für %s Bestellung wird die Rechnung in den nächsten Minuten ausgestellt; sie erscheint dann in der Liste unten.', 'Für %s Bestellungen werden die Rechnungen in den nächsten Minuten ausgestellt; sie erscheinen dann in der Liste unten.', $zahl['geplant'], 'saldofest' ),
				\Saldofest\Format::count( $zahl['geplant'] )
			),
		);
		if ( $zahl['schon'] > 0 ) {
			/* translators: %s: number of orders */
			$teile[] = sprintf( _n( '%s Bestellung hat schon eine Rechnung.', '%s Bestellungen haben schon eine Rechnung.', $zahl['schon'], 'saldofest' ), \Saldofest\Format::count( $zahl['schon'] ) );
		}
		if ( $zahl['nicht'] > 0 ) {
			/* translators: %s: number of orders */
			$teile[] = sprintf( _n( '%s Bestellung bekommt keine, weil sie unbezahlt oder vollständig erstattet ist.', '%s Bestellungen bekommen keine, weil sie unbezahlt oder vollständig erstattet sind.', $zahl['nicht'], 'saldofest' ), \Saldofest\Format::count( $zahl['nicht'] ) );
		}
		if ( $zahl['fremd'] > 0 ) {
			/* translators: %s: number of orders */
			$teile[] = sprintf( _n( '%s Bestellung hat schon die Rechnung eines anderen Plugins; sie steht unter „Ohne Rechnung geblieben“.', '%s Bestellungen haben schon die Rechnung eines anderen Plugins; sie stehen unter „Ohne Rechnung geblieben“.', $zahl['fremd'], 'saldofest' ), \Saldofest\Format::count( $zahl['fremd'] ) );
		}
		if ( $gekappt ) {
			/* translators: %s: maximum number of orders per bulk action */
			$teile[] = sprintf( __( 'Je Durchgang nimmt Saldofest höchstens %s Bestellungen; wählen Sie die übrigen danach noch einmal aus.', 'saldofest' ), \Saldofest\Format::count( self::SAMMEL_HOECHSTENS ) );
		}
		return implode( ' ', $teile );
	}

	/**
	 * Betrag und Steuer der Bestellung merken, als ihre Rechnung entstand (Paket 4, LGP-0230-009).
	 *
	 * Haengt an `saldofest_invoice_issued` - also an jeder Tuer, die ausstellt. Es laeuft dort INNERHALB des Fangs von
	 * `Issuer::issue()`; ein Wurf hier machte aus einer ausgestellten Rechnung einen „technischen Fehler“. Deshalb
	 * faengt diese Methode alles selbst.
	 *
	 * @param int $invoice_id Row id of the document just issued.
	 */
	public static function bestellstand_merken( $invoice_id ): void {
		try {
			$row = InvoicesRepo::find( (int) $invoice_id );
			if ( null === $row ) {
				return;
			}
			$order = wc_get_order( (int) $row['woo_order_id'] );
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			$order->delete_meta_data( self::ABWEICHUNG );
			if ( InvoicesRepo::TYPE_INVOICE === (string) $row['type'] ) {
				$order->update_meta_data(
					self::BESTELLSTAND,
					wp_json_encode(
						array(
							'nummer' => (string) $row['number'],
							'brutto' => \Saldofest\Money::to_cents( $order->get_total() ),
							'steuer' => \Saldofest\Money::to_cents( $order->get_total_tax() ),
						)
					)
				);
			} else {
				// Eine Stornorechnung: Die Rechnung, gegen die verglichen wurde, gilt nicht mehr.
				$order->delete_meta_data( self::BESTELLSTAND );
			}
			$order->save();
		} catch ( \Throwable $error ) {
			Log::warn( 'invoice_abgleich_unmoeglich', 'Could not remember the order state of an issued invoice: ' . get_class( $error ) . ': ' . $error->getMessage() );
		}
	}

	/**
	 * WooCommerce hat die Bestellung neu gerechnet („Neu berechnen“, eine Position geaendert).
	 *
	 * @param bool  $and_taxes Ob die Steuer mitgerechnet wurde.
	 * @param mixed $order     Die Bestellung.
	 */
	public static function nach_neuberechnung( $and_taxes, $order = null ): void {
		unset( $and_taxes );
		if ( ! $order instanceof \WC_Order || '' === (string) $order->get_meta( self::BESTELLSTAND ) ) {
			return;
		}
		try {
			self::abgleich( $order );
		} catch ( \Throwable $error ) {
			// Der Vergleich ist eine Auskunft, kein Teil der Neuberechnung - er darf sie nicht abbrechen.
			Log::warn( 'invoice_abgleich_unmoeglich', 'Could not hold the invoice against the recalculated order: ' . get_class( $error ) . ': ' . $error->getMessage(), array( 'order' => $order->get_id() ) );
		}
	}

	/**
	 * Haelt die Rechnung in Kraft gegen die heutige Bestellung (Paket 4, LGP-0230-009).
	 *
	 * Weicht die Bestellung ab, steht ein Satz an ihr (Notiz und `ABWEICHUNG`), den Bestellseite, Reiter und Pruefliste
	 * lesen; wird die Aenderung zurueckgenommen, verschwindet er wieder.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function abgleich( \WC_Order $order ): void {
		$stand = json_decode( (string) $order->get_meta( self::BESTELLSTAND ), true );
		if ( ! is_array( $stand ) ) {
			return;
		}
		$geltend = InvoicesRepo::in_force( InvoicesRepo::for_order( $order->get_id() ) );
		$nummer  = (string) ( $stand['nummer'] ?? '' );
		if ( null === $geltend || $nummer !== (string) $geltend['number'] ) {
			return;
		}
		$satz   = self::abweichung( $stand, \Saldofest\Money::to_cents( $order->get_total() ), \Saldofest\Money::to_cents( $order->get_total_tax() ) );
		$vorher = (string) $order->get_meta( self::ABWEICHUNG );
		if ( null === $satz ) {
			if ( '' !== $vorher ) {
				$order->delete_meta_data( self::ABWEICHUNG );
				$order->save();
			}
			return;
		}
		if ( $satz === $vorher ) {
			return;
		}
		$order->update_meta_data( self::ABWEICHUNG, $satz );
		$order->add_order_note( Typografie::text( 'Saldofest: ' . $satz ) );
		$order->save();
	}

	/**
	 * Die Regel dahinter, rein: weicht die Bestellung von dem Stand ab, aus dem ihre Rechnung entstand?
	 *
	 * Verglichen werden Gesamtbetrag und Steuer der Bestellung - nicht der Rechnungsbetrag. Eine Erstattung vor der
	 * Ausstellung steht nicht auf der Rechnung ([833] 4), aendert aber den Gesamtbetrag der Bestellung nicht; eine
	 * Erstattung danach ebenso wenig - fuer sie gibt es den Erstattungshinweis.
	 *
	 * @param array<string, mixed> $stand  Was beim Ausstellen gemerkt wurde (`nummer`, `brutto`, `steuer` in Cent).
	 * @param int                  $brutto Gesamtbetrag der Bestellung heute, in Cent.
	 * @param int                  $steuer Steuer der Bestellung heute, in Cent.
	 */
	public static function abweichung( array $stand, int $brutto, int $steuer ): ?string {
		$damals_brutto = (int) ( $stand['brutto'] ?? $brutto );
		$damals_steuer = (int) ( $stand['steuer'] ?? $steuer );
		if ( $damals_brutto === $brutto && $damals_steuer === $steuer ) {
			return null;
		}
		return sprintf(
			/* translators: 1: invoice number, 2: order total then, with its currency sign (e.g. "119,00 €"), 3: order total now, 4: tax then, 5: tax now */
			__( 'Die Bestellung wurde nach der Rechnung %1$s geändert: Damals betrug sie %2$s mit %4$s Umsatzsteuer, heute %3$s mit %5$s. Die Rechnung bleibt, wie sie ist – Rechnung und Buchung passen damit nicht mehr zusammen. Stornieren Sie die Rechnung im Bereich E-Rechnung und stellen Sie danach mit der Bestellaktion „Rechnung ausstellen (Saldofest)“ eine neue aus.', 'saldofest' ),
			(string) ( $stand['nummer'] ?? '' ),
			\Saldofest\Money::format_eur( $damals_brutto ),
			\Saldofest\Money::format_eur( $brutto ),
			\Saldofest\Money::format_eur( $damals_steuer ),
			\Saldofest\Money::format_eur( $steuer )
		);
	}

	/**
	 * The order-edit inputs: the buyer's USt-IdNr. (BT-48) and, where the
	 * shop issues XRechnung, the buyer reference (BT-10) and the buyer's own
	 * invoice address.
	 *
	 * The reference carries the Leitweg-ID for a public buyer and any agreed
	 * reference in ordinary business - without the second case an XRechnung
	 * would be unreachable outside public procurement (Befund D-8). The meta
	 * keys keep their old names so existing orders stay readable.
	 *
	 * Paket 4 (LGP-2250-001): Jeder Hinweis haengt ueber `aria-describedby` an seinem Feld - so wie in den eigenen
	 * Reitern (`FormRender`). Ein Bildschirmleser im Formularmodus las bis hierher nur „USt-IdNr. des Kunden,
	 * Eingabefeld“ und nie den Satz mit der Rechtsfolge.
	 *
	 * @param \WC_Order $order The order being edited.
	 */
	public static function admin_invoice_fields( \WC_Order $order ): void {
		Typografie::drucken( static fn() => self::admin_invoice_fields_inhalt( $order ) );
	}

	/**
	 * What `admin_invoice_fields()` prints; it binds the output (`Typografie::drucken()`).
	 *
	 * @param \WC_Order $order The order being edited.
	 */
	private static function admin_invoice_fields_inhalt( \WC_Order $order ): void {
		$found = \Saldofest\Invoice\OrderInvoiceData::buyer_vat_field( $order );
		$own   = (string) $order->get_meta( '_saldofest_billing_vat_id' );
		$other = null !== $found['key'] && '_saldofest_billing_vat_id' !== $found['key'];
		$aktiv = InvoiceSettings::active();

		echo '<div class="form-field form-field-wide">';
		echo '<label for="sf-buyer-vat">' . esc_html__( 'USt-IdNr. des Kunden', 'saldofest' ) . '</label>';
		echo '<input type="text" id="sf-buyer-vat" name="saldofest_billing_vat_id" value="' . esc_attr( $own ) . '" aria-describedby="sf-buyer-vat-hinweis" />';
		echo '<p class="description" id="sf-buyer-vat-hinweis">' . esc_html(
			self::ust_id_hinweis(
				$other ? array(
					'key'   => (string) $found['key'],
					'value' => (string) $found['value'],
				) : null,
				self::kassenwert( $order, 'saldofest/vat-id' ),
				$own,
				$aktiv
			)
		) . '</p>';
		echo '</div>';

		if ( ! $aktiv || true !== ( InvoiceSettings::all()['format']['xrechnung_for_public_buyers'] ?? false ) ) {
			return;
		}
		// Paket 4 (LGP-0230-005): der Wert, den die Rechnung liest - bei einer Block-Bestellung das Feld von WooCommerce.
		$value   = OrderInvoiceData::kaeuferreferenz( $order );
		$geltend = InvoicesRepo::in_force( InvoicesRepo::for_order( $order->get_id() ) );
		echo '<div class="form-field form-field-wide">';
		echo '<label for="sf-leitweg">' . esc_html__( 'Käuferreferenz (bei Behörden die Leitweg-ID)', 'saldofest' ) . '</label>';
		echo '<input type="text" id="sf-leitweg" name="saldofest_leitweg_id" maxlength="' . esc_attr( (string) self::REFERENZ_LAENGE ) . '" value="' . esc_attr( $value ) . '" aria-describedby="sf-leitweg-hinweis" />';
		echo '<p class="description" id="sf-leitweg-hinweis">' . esc_html( self::leitweg_hinweis( null === $geltend ? null : (string) $geltend['number'] ) ) . '</p>';
		echo '</div>';

		$adresse = (string) $order->get_meta( self::RECHNUNGS_EMAIL );
		echo '<div class="form-field form-field-wide">';
		echo '<label for="sf-rechnungs-email">' . esc_html__( 'E-Mail für Rechnungen', 'saldofest' ) . '</label>';
		echo '<input type="email" id="sf-rechnungs-email" name="saldofest_invoice_email" value="' . esc_attr( $adresse ) . '" aria-describedby="sf-rechnungs-email-hinweis" />';
		echo '<p class="description" id="sf-rechnungs-email-hinweis">' . esc_html__( 'Nur ausfüllen, wenn die Kundschaft ihre Rechnungen an einer eigenen Adresse empfängt, etwa rechnung@firma.de. Saldofest schickt die Rechnung dann als eigene Mail dorthin; die Bestellmails gehen weiter an die Adresse der Bestellung.', 'saldofest' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Eine Korrektur im eigenen Feld erreicht auch das Feld der Block-Kasse, wo es eines gibt (Paket 4, LGP-0230-005).
	 *
	 * Die Rechnung liest das Block-Feld zuerst (`OrderInvoiceData::kaeuferreferenz()`); ohne das hier ginge eine Korrektur
	 * im Saldofest-Feld unter dem Wert der Kasse verloren. Angelegt wird nichts - nur ein Feld, das die Kasse geschrieben
	 * hat, wird nachgezogen.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 * @param string    $wert  Die neue Referenz, oder '' zum Leeren.
	 */
	public static function referenz_mitziehen( \WC_Order $order, string $wert ): void {
		foreach ( OrderInvoiceData::BLOCKFELDER_REFERENZ as $key ) {
			if ( '' === (string) $order->get_meta( $key ) ) {
				continue;
			}
			if ( '' === $wert ) {
				$order->delete_meta_data( $key );
			} else {
				$order->update_meta_data( $key, $wert );
			}
		}
	}

	/**
	 * Hoechstlaenge einer Kaeuferreferenz: die Spalte `leitweg_id` (Paket 4, LGP-0313-003).
	 *
	 * Eine Leitweg-ID hat hoechstens 46 Zeichen, eine frei vereinbarte Referenz beliebig viele. Laenger als die Spalte
	 * scheiterte die Ausstellung als F-E02 - bei jedem weiteren Versuch wieder, mit dem Rat „Versuchen Sie es erneut“.
	 */
	public const REFERENZ_LAENGE = 64;

	/**
	 * Der Satz unter dem USt-IdNr.-Feld der Bestellung.
	 *
	 * @param array{key: string, value: string}|null $fremd  Nummer und Feld eines anderen Plugins, oder null.
	 * @param string                                 $kasse  Was das Kassenfeld der Block-Kasse traegt, oder ''.
	 * @param string                                 $eigen  Was in diesem Feld steht.
	 * @param bool                                   $aktiv  Ob Saldofest Rechnungen ausstellt.
	 */
	public static function ust_id_hinweis( ?array $fremd, string $kasse, string $eigen, bool $aktiv ): string {
		if ( null !== $fremd ) {
			return sprintf(
				/* translators: 1: VAT id, 2: meta field name of the other plugin */
				__( 'Diese Bestellung trägt bereits %1$s aus dem Feld %2$s eines anderen Plugins. Saldofest verwendet diese Nummer; ein Eintrag hier bleibt wirkungslos, solange sie dort steht.', 'saldofest' ),
				$fremd['value'],
				$fremd['key']
			);
		}
		// Paket 4 (LGP-0230-005): Die Block-Kasse zeigt ihren eigenen Wert im Bestellbildschirm und laesst ihn dort
		// bearbeiten. Gelesen wird dieses Feld - stehen zwei verschiedene Nummern da, sagt es der Satz.
		if ( '' !== $kasse && $kasse !== $eigen ) {
			return sprintf(
				/* translators: %s: VAT id the buyer entered at checkout */
				__( 'In der Kasse wurde %s eingetragen. Saldofest verwendet die Nummer in diesem Feld – berichtigen Sie sie hier, nicht im Kassenfeld.', 'saldofest' ),
				$kasse
			);
		}
		if ( ! $aktiv ) {
			return __( 'Nur bei Firmenkunden. Für eine steuerfreie Lieferung in die EU ist die Nummer Pflicht — ohne sie hält die Prüfliste den Export an.', 'saldofest' );
		}
		return __( 'Nur bei Firmenkunden. Für eine steuerfreie Lieferung in die EU ist die Nummer Pflicht — ohne sie wird die Rechnung nicht ausgestellt.', 'saldofest' );
	}

	/**
	 * Der Satz unter der Kaeuferreferenz - ehrlich, wenn die Rechnung schon steht (Paket 4, LGP-0418-010).
	 *
	 * Bis hierher stand dort immer „Liegt hier ein Wert, erzeugt Saldofest zusätzlich eine XRechnung“. Die Behoerde
	 * meldete sich nach der Rechnung mit ihrer Leitweg-ID, der Haendler trug sie ein, speicherte - und nichts geschah.
	 *
	 * @param string|null $rechnung Nummer der Rechnung in Kraft, oder null.
	 */
	public static function leitweg_hinweis( ?string $rechnung ): string {
		if ( null === $rechnung ) {
			return sprintf(
				/* translators: %s: maximum length */
				__( 'Liegt hier ein Wert, geht die Rechnung zusätzlich als XRechnung hinaus. Behörden nennen Ihnen eine Leitweg-ID; Geschäftskunden nennen die Referenz, unter der sie die Rechnung erwarten. Höchstens %s Zeichen.', 'saldofest' ),
				\Saldofest\Format::count( self::REFERENZ_LAENGE )
			);
		}
		return sprintf(
			/* translators: %s: invoice number */
			__( 'Die Rechnung %s ist schon ausgestellt – ein Wert, den Sie hier jetzt eintragen, ändert sie nicht. Soll eine Rechnung ihn tragen, stornieren Sie sie im Bereich E-Rechnung und wählen Sie danach die Bestellaktion „Rechnung ausstellen (Saldofest)“: Die neue Rechnung trägt die Referenz und geht als XRechnung hinaus.', 'saldofest' ),
			$rechnung
		);
	}

	/**
	 * Persist the order-edit fields. An empty value clears the meta - a typo
	 * has to be correctable.
	 *
	 * Paket 4 (LGP-0313-003, LGP-0418-010): Was die Ausstellung verweigern wuerde - eine zu lange Referenz, eine falsche
	 * Pruefziffer, eine Nummer ohne Laenderkuerzel -, wird nicht gespeichert, und der Haendler liest oben auf der Seite,
	 * warum. Und wer eine Referenz an einer Bestellung mit Rechnung aendert, erfaehrt, dass die Rechnung bleibt, wie sie
	 * ist.
	 *
	 * @param int $order_id Order id.
	 */
	public static function save_admin_invoice_fields( $order_id ): void {
		// WooCommerce prueft Marke und Recht, bevor es diesen Haken ruft; geprueft wird beides hier noch einmal, bevor ein
		// Feld gelesen wird.
		if ( ! isset( $_POST['woocommerce_meta_nonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' ) || ! current_user_can( \Saldofest\Plugin::CAPABILITY_ORDERS ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$dirty = false;
		foreach ( array(
			'saldofest_billing_vat_id' => '_saldofest_billing_vat_id',
			'saldofest_leitweg_id'     => '_saldofest_leitweg_id',
			'saldofest_invoice_email'  => self::RECHNUNGS_EMAIL,
		) as $field => $meta ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
			if ( $value === (string) $order->get_meta( $meta ) ) {
				continue;
			}
			if ( '' === $value ) {
				$order->delete_meta_data( $meta );
				$dirty = true;
				if ( 'saldofest_leitweg_id' === $field ) {
					self::referenz_mitziehen( $order, '' );
				}
				continue;
			}
			$fehler = self::feldfehler( $field, $value );
			if ( null !== $fehler ) {
				self::bestellseitenhinweis(
					sprintf(
						/* translators: %s: why the value was not stored */
						__( 'Saldofest hat einen Wert nicht gespeichert: %s', 'saldofest' ),
						$fehler
					)
				);
				continue;
			}
			$order->update_meta_data( $meta, $value );
			$dirty = true;
			if ( 'saldofest_leitweg_id' === $field ) {
				self::referenz_mitziehen( $order, $value );
				self::referenz_nach_rechnung( $order );
			}
		}
		if ( $dirty ) {
			$order->save();
		}
	}

	/**
	 * Eine Referenz an einer Bestellung mit Rechnung: sagen, was geschieht - und was nicht (LGP-0418-010).
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function referenz_nach_rechnung( \WC_Order $order ): void {
		$geltend = InvoicesRepo::in_force( InvoicesRepo::for_order( $order->get_id() ) );
		if ( null === $geltend ) {
			return;
		}
		$satz = 'Saldofest: ' . self::leitweg_hinweis( (string) $geltend['number'] );
		$order->add_order_note( Typografie::text( $satz ) );
		self::bestellseitenhinweis( $satz );
	}

	/**
	 * Warum ein Wert eines dieser Felder nicht genommen wird - oder null.
	 *
	 * @param string $feld  Feldname wie im Formular.
	 * @param string $wert  Eingabe.
	 */
	private static function feldfehler( string $feld, string $wert ): ?string {
		switch ( $feld ) {
			case 'saldofest_billing_vat_id':
				return self::kassenfehler_ust_id( $wert );
			case 'saldofest_leitweg_id':
				return self::kassenfehler_referenz( $wert );
			case 'saldofest_invoice_email':
				return self::kassenfehler_email( $wert );
			default:
				return null;
		}
	}

	/**
	 * Eine USt-IdNr., die die Ausstellung verweigern wuerde - als Satz an die Person, die sie eingibt (LGP-5055-016).
	 *
	 * Dieselbe Regel wie die Laufzeitpruefung (BR-CO-09, `Identifiers::vat_id_is_valid()`), nur eine Sekunde frueher:
	 * an der Stelle, an der die Kundin ihren Tippfehler selbst berichtigen kann.
	 *
	 * @param string $wert Eingabe; leer ist erlaubt.
	 */
	public static function kassenfehler_ust_id( string $wert ): ?string {
		$wert = trim( $wert );
		if ( '' === $wert || Identifiers::vat_id_is_valid( $wert ) ) {
			return null;
		}
		return sprintf(
			/* translators: %s: the entered VAT id */
			__( 'Die USt-IdNr. „%s“ ist so nicht gültig: Sie beginnt mit dem Länderkürzel, etwa DE123456789. Bitte prüfen Sie die Nummer – oder lassen Sie das Feld leer, wenn Sie nicht als Firma bestellen.', 'saldofest' ),
			$wert
		);
	}

	/**
	 * Eine Kaeuferreferenz, die die Ausstellung verweigern wuerde (LGP-5152-006, LGP-0313-003).
	 *
	 * Wie eine Leitweg-ID gebaut, aber mit falscher Pruefziffer: Die Behoerde wiese die Rechnung zurueck, und Saldofest
	 * haelt sie deshalb an ([43]) - die GANZE Rechnung, nicht nur die XRechnung. Laenger als die Spalte: Die Ausstellung
	 * scheiterte technisch. Beides fragt jetzt die Kasse.
	 *
	 * @param string $wert Eingabe; leer ist erlaubt.
	 */
	public static function kassenfehler_referenz( string $wert ): ?string {
		$wert = trim( $wert );
		if ( '' === $wert ) {
			return null;
		}
		if ( mb_strlen( $wert, 'UTF-8' ) > self::REFERENZ_LAENGE ) {
			return sprintf(
				/* translators: %s: maximum length */
				__( 'Die Leitweg-ID oder Käuferreferenz ist zu lang – sie darf höchstens %s Zeichen haben. Bitte kürzen Sie sie.', 'saldofest' ),
				\Saldofest\Format::count( self::REFERENZ_LAENGE )
			);
		}
		if ( LeitwegId::looks_like( $wert ) && ! LeitwegId::is_valid( $wert ) ) {
			return sprintf(
				/* translators: %s: the entered Leitweg-ID */
				__( 'Die Leitweg-ID „%s“ hat eine falsche Prüfziffer – die Behörde würde die Rechnung zurückweisen. Bitte prüfen Sie die Nummer bei der Stelle, die sie Ihnen genannt hat.', 'saldofest' ),
				$wert
			);
		}
		return null;
	}

	/**
	 * Eine Rechnungsadresse, an die keine Mail zugestellt werden kann (LGP-0295-011).
	 *
	 * @param string $wert Eingabe; leer ist erlaubt.
	 */
	public static function kassenfehler_email( string $wert ): ?string {
		$wert = trim( $wert );
		if ( '' === $wert || false !== filter_var( $wert, FILTER_VALIDATE_EMAIL ) ) {
			return null;
		}
		return sprintf(
			/* translators: %s: the entered e-mail address */
			__( 'Die E-Mail-Adresse für Rechnungen „%s“ ist unvollständig. Bitte prüfen Sie sie – oder lassen Sie das Feld leer, dann geht die Rechnung an die Adresse der Bestellung.', 'saldofest' ),
			$wert
		);
	}

	/**
	 * Fehlt der Name der Firma oder Behoerde, auf die die Rechnung lauten muss? (Paket 4, LGP-5152-008)
	 *
	 * Wer eine USt-IdNr. oder eine Leitweg-ID angibt, kauft fuer eine Firma oder Behoerde - und die ist der
	 * Leistungsempfaenger (§ 14 Abs. 4 Satz 1 Nr. 1 UStG). Ohne Firmenname lautete die Rechnung auf die Person, die
	 * bestellt hat.
	 *
	 * @param string $ust_id   USt-IdNr. aus der Kasse.
	 * @param string $referenz Kaeuferreferenz aus der Kasse.
	 * @param string $firma    Firmenname aus der Kasse.
	 */
	public static function kassenfehler_firma( string $ust_id, string $referenz, string $firma ): ?string {
		if ( '' === trim( $ust_id ) && '' === trim( $referenz ) ) {
			return null;
		}
		if ( '' !== trim( $firma ) ) {
			return null;
		}
		return __( 'Bitte geben Sie bei „Firmenname“ den Namen Ihrer Firma oder Behörde an – bei einem Einzelunternehmen Ihren eigenen. Auf diesen Namen lautet die Rechnung, weil Sie eine USt-IdNr. oder eine Leitweg-ID angegeben haben.', 'saldofest' );
	}

	/**
	 * Blendet der Shop das Firmenfeld der Kasse aus? Dann bringt Saldofest seines mit (LGP-5152-008).
	 */
	private static function firma_ausgeblendet(): bool {
		return 'hidden' === (string) get_option( 'woocommerce_checkout_company_field', 'optional' );
	}

	/**
	 * Der Satz, wenn die Block-Kasse die Kaeuferfelder nicht bekommen kann - oder null (Paket 4, LGP-0220-002).
	 *
	 * Die Felder der Block-Kasse brauchen WooCommerce 8.9; Saldofest laeuft ab 8.2. Auf einem Shop mit 8.2 bis 8.8 und
	 * Block-Kasse (seit 8.3 die Vorgabe fuer neue Shops) fragte die Kasse still keine USt-IdNr. und keine Leitweg-ID ab,
	 * obwohl der Haendler den Schalter dafuer gesetzt hatte.
	 *
	 * @param bool $api_da    Ob WooCommerce die Feld-API hat.
	 * @param bool $blockkasse Ob die Kassenseite die Block-Kasse traegt.
	 */
	public static function blockkasse_ohne_felder_satz( bool $api_da, bool $blockkasse ): ?string {
		if ( $api_da || ! $blockkasse ) {
			return null;
		}
		return __( 'Ihre Kasse ist die Block-Kasse, und Ihre WooCommerce-Fassung kann ihr noch keine eigenen Felder geben – das geht ab WooCommerce 8.9. Bis dahin fragt die Kasse weder die USt-IdNr. noch die Käuferreferenz ab; tragen Sie sie in der Bestellung nach, aktualisieren Sie WooCommerce oder nutzen Sie die klassische Kasse.', 'saldofest' );
	}

	/**
	 * Derselbe Satz fuer diesen Shop (Paket 4, LGP-0220-002).
	 */
	public static function blockkasse_ohne_felder(): ?string {
		$seite = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'checkout' ) : 0;
		return self::blockkasse_ohne_felder_satz(
			function_exists( 'woocommerce_register_additional_checkout_field' ),
			$seite > 0 && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout', $seite )
		);
	}

	/**
	 * Register the fields for the block checkout (Befund A5-2).
	 *
	 * WooCommerce grew the additional-fields API in 8.9; Saldofest supports
	 * 8.2 upwards, so the call is version-guarded. On an older shop the block
	 * checkout simply has no field - and the order-edit inputs above are then
	 * the way the number gets in, which is why they are the load-bearing half
	 * of this fix and this is the convenience.
	 *
	 * Paket 4 (LGP-0427-006, LGP-5055-014, LGP-5152-010): Die USt-IdNr. steht bei den Kontaktdaten - dort, wo ein
	 * Firmenkunde seine Angaben macht, und gespeichert wie sie, so dass ein Stammkunde sie beim naechsten Kauf schon
	 * eingetragen findet. Bis hierher stand sie unter „Zusätzliche Angaben“ nach den Zahlarten, als
	 * „USt-IdNr. (bei Firmenkunden) (optional)“, und war bei jedem Kauf leer. Die Kaeuferreferenz bleibt an der
	 * Bestellung - eine vereinbarte Referenz gilt einem Kauf, nicht dem Konto -, mit einer Beschriftung, die auf einem
	 * Telefon nicht abgeschnitten wird. Jedes Feld prueft seine Eingabe (LGP-5055-016, LGP-5152-006).
	 */
	public static function register_block_fields(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) || ! InvoiceSettings::active() ) {
			return;
		}
		$settings      = InvoiceSettings::all();
		$geschaeftlich = false;
		if ( false !== ( $settings['format']['vat_checkout_field'] ?? true ) && ! self::foreign_vat_field_present() ) {
			$feld                      = array(
				'id'       => 'saldofest/vat-id',
				'label'    => Typografie::text( __( 'USt-IdNr.', 'saldofest' ) ),
				'location' => 'contact',
				'type'     => 'text',
				'required' => false,
			);
			$feld['optionalLabel']     = Typografie::text( __( 'USt-IdNr. (nur bei Firmenkunden)', 'saldofest' ) );
			$feld['validate_callback'] = array( self::class, 'block_ust_id_pruefen' );
			woocommerce_register_additional_checkout_field( $feld );
			$geschaeftlich = true;
		}
		if ( true === ( $settings['format']['xrechnung_for_public_buyers'] ?? false ) ) {
			$feld                      = array(
				'id'       => 'saldofest/buyer-reference',
				'label'    => Typografie::text( __( 'Leitweg-ID / Käuferreferenz', 'saldofest' ) ),
				'location' => 'order',
				'type'     => 'text',
				'required' => false,
			);
			$feld['attributes']        = array( 'maxLength' => self::REFERENZ_LAENGE );
			$feld['validate_callback'] = array( self::class, 'block_referenz_pruefen' );
			woocommerce_register_additional_checkout_field( $feld );

			$feld                      = array(
				'id'       => 'saldofest/invoice-email',
				'label'    => Typografie::text( __( 'E-Mail für Rechnungen', 'saldofest' ) ),
				'location' => 'contact',
				'type'     => 'text',
				'required' => false,
			);
			$feld['optionalLabel']     = Typografie::text( __( 'E-Mail für Rechnungen (falls abweichend)', 'saldofest' ) );
			$feld['attributes']        = array( 'autocomplete' => 'email' );
			$feld['validate_callback'] = array( self::class, 'block_email_pruefen' );
			woocommerce_register_additional_checkout_field( $feld );
			$geschaeftlich = true;
		}
		if ( $geschaeftlich && self::firma_ausgeblendet() ) {
			$feld                  = array(
				'id'       => 'saldofest/company',
				'label'    => Typografie::text( __( 'Firmenname', 'saldofest' ) ),
				'location' => 'contact',
				'type'     => 'text',
				'required' => false,
			);
			$feld['optionalLabel'] = Typografie::text( __( 'Firmenname (nur bei Firmenkunden)', 'saldofest' ) );
			woocommerce_register_additional_checkout_field( $feld );
		}
	}

	/**
	 * Pruefung des USt-IdNr.-Felds der Block-Kasse.
	 *
	 * @param mixed $wert Eingabe.
	 * @return true|\WP_Error
	 */
	public static function block_ust_id_pruefen( $wert ) {
		return self::block_antwort( 'saldofest_ust_id', self::kassenfehler_ust_id( (string) $wert ) );
	}

	/**
	 * Pruefung der Kaeuferreferenz der Block-Kasse.
	 *
	 * @param mixed $wert Eingabe.
	 * @return true|\WP_Error
	 */
	public static function block_referenz_pruefen( $wert ) {
		return self::block_antwort( 'saldofest_referenz', self::kassenfehler_referenz( (string) $wert ) );
	}

	/**
	 * Pruefung der Rechnungsadresse der Block-Kasse.
	 *
	 * @param mixed $wert Eingabe.
	 * @return true|\WP_Error
	 */
	public static function block_email_pruefen( $wert ) {
		return self::block_antwort( 'saldofest_rechnungs_email', self::kassenfehler_email( (string) $wert ) );
	}

	/**
	 * Die Kontaktfelder der Block-Kasse zusammen: Wer eine USt-IdNr. angibt, nennt seine Firma (LGP-5152-008).
	 *
	 * Gefragt wird nur, wenn Saldofest das Firmenfeld selbst mitbringt - das Firmenfeld von WooCommerce steht bei der
	 * Anschrift, und diese Pruefung sieht nur die Kontaktfelder.
	 *
	 * @param mixed $errors WP_Error, den WooCommerce fuellt.
	 * @param mixed $fields Werte der Kontaktfelder.
	 * @param mixed $group  Gruppe.
	 */
	public static function block_kontakt_pruefen( $errors, $fields, $group = null ): void {
		unset( $group );
		// Neufund der Plugin-Reise (LGP-7040-031): Hier stand `array_key_exists( 'saldofest/company', $fields )`. Ein
		// leeres Zusatzfeld schickt die Block-Kasse gar nicht mit - genau dann fehlte die Firma, und die Pruefung schwieg.
		if ( ! $errors instanceof \WP_Error || ! is_array( $fields ) || ! self::firma_ausgeblendet() ) {
			return;
		}
		$fehler = self::kassenfehler_firma( (string) ( $fields['saldofest/vat-id'] ?? '' ), '', (string) ( $fields['saldofest/company'] ?? '' ) );
		if ( null !== $fehler ) {
			$errors->add( 'saldofest_firma', Typografie::text( $fehler ) );
		}
	}

	/**
	 * Die Bestellung der Block-Kasse als Ganzes, bevor bezahlt wird: Wer eine USt-IdNr. oder eine Kaeuferreferenz
	 * angibt, nennt seine Firma - auch wenn das Firmenfeld das von WooCommerce in der Anschrift ist (LGP-7040-031).
	 *
	 * Die Kontaktpruefung oben sieht nur die Kontaktfelder; das Firmenfeld von WooCommerce steht bei der Anschrift und
	 * die Kaeuferreferenz bei der Bestellung. Bis hierher nahm die Block-Kasse eine USt-IdNr. ohne Firma an, und die
	 * Ausstellung verweigerte danach die Rechnung (F-E01) - die Kundin bekam keine, der Haendler eine Aufgabe. Ein Wurf
	 * hier zeigt den Satz in der Kasse und haelt sie an (WooCommerce, `update_order_from_request`).
	 *
	 * @param mixed $order   Die Bestellung.
	 * @param mixed $request Die Anfrage der Kasse.
	 *
	 * @throws \Exception Mit dem Satz, wenn die Firma fehlt (`RouteException` der Store API).
	 */
	public static function block_bestellung_pruefen( $order, $request ): void {
		if ( ! $order instanceof \WC_Order || ! is_object( $request ) || ! method_exists( $request, 'get_param' ) ) {
			return;
		}
		// Nur beim Absenden: Derselbe Haken laeuft bei jedem Zwischenspeichern der Kasse (PUT), waehrend die Kundin noch
		// tippt - dort ist eine fehlende Firma noch kein Fehler.
		if ( ! method_exists( $request, 'get_method' ) || 'POST' !== $request->get_method() ) {
			return;
		}
		$fehler = self::kassenfehler_block( (array) $request->get_param( 'additional_fields' ), (string) ( ( (array) $request->get_param( 'billing_address' ) )['company'] ?? '' ) );
		if ( null === $fehler ) {
			return;
		}
		$ausnahme = '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException';
		if ( class_exists( $ausnahme ) ) {
			$wurf = new $ausnahme( 'saldofest_firma', esc_html( Typografie::text( $fehler ) ), 400 );
			throw $wurf;
		}
	}

	/**
	 * Rein: der Satz fuer eine Block-Bestellung ohne Firma - oder null (LGP-7040-031).
	 *
	 * @param array<string, mixed> $zusatz  Die Zusatzfelder der Kasse (`additional_fields`).
	 * @param string               $firma   Das Firmenfeld der Rechnungsanschrift von WooCommerce.
	 */
	public static function kassenfehler_block( array $zusatz, string $firma ): ?string {
		return self::kassenfehler_firma(
			(string) ( $zusatz['saldofest/vat-id'] ?? '' ),
			(string) ( $zusatz['saldofest/buyer-reference'] ?? '' ),
			'' !== trim( $firma ) ? $firma : (string) ( $zusatz['saldofest/company'] ?? '' )
		);
	}

	/**
	 * Ein Satz als Antwort an die Block-Kasse - oder `true`.
	 *
	 * @param string      $code   Fehlerkennung.
	 * @param string|null $fehler Satz oder null.
	 * @return true|\WP_Error
	 */
	private static function block_antwort( string $code, ?string $fehler ) {
		return null === $fehler ? true : new \WP_Error( $code, Typografie::text( $fehler ) );
	}

	/**
	 * Was die Block-Kasse in einem Feld erfasst hat, ueber WooCommerces eigenen Leser - oder ''.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 * @param string    $feld  Kennung des Felds.
	 */
	private static function kassenwert( \WC_Order $order, string $feld ): string {
		$fields = self::kassenfelder();
		if ( null === $fields ) {
			return '';
		}
		return trim( (string) $fields->get_field_from_object( $feld, $order, 'other' ) );
	}

	/**
	 * WooCommerces Dienst fuer die Zusatzfelder - oder null in einer Fassung ohne ihn.
	 *
	 * @return object|null
	 */
	private static function kassenfelder(): ?object {
		if ( ! function_exists( 'wc_get_container' ) ) {
			return null;
		}
		$class = '\Automattic\WooCommerce\Blocks\Domain\Services\CheckoutFields';
		if ( ! class_exists( $class ) ) {
			return null;
		}
		$fields = wc_get_container()->get( $class );
		return is_object( $fields ) && method_exists( $fields, 'get_field_from_object' ) ? $fields : null;
	}

	/**
	 * Copy what the block checkout collected into Saldofest's own meta keys.
	 *
	 * One canonical key per value: the booking export, the checklist and the
	 * invoice mapping all read `_saldofest_billing_vat_id` and `_saldofest_leitweg_id`, and
	 * teaching each of them a second key would be the twin this project keeps
	 * removing. Read through WooCommerce's own accessor rather than its
	 * internal meta-key format, which is not a documented contract.
	 *
	 * Paket 4 (LGP-0230-005): Ein leeres Feld loescht. Kauft eine Kundin nach einer abgelehnten Zahlung ein zweites Mal
	 * mit derselben Entwurfsbestellung und laesst die USt-IdNr. diesmal leer, blieb die erste an der Bestellung - und
	 * stand auf ihrer Rechnung.
	 *
	 * @param \WC_Order $order The order the Store API just built.
	 */
	public static function adopt_block_fields( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$fields = self::kassenfelder();
		if ( null === $fields ) {
			return;
		}
		$dirty = false;
		foreach ( array(
			'saldofest/vat-id'          => '_saldofest_billing_vat_id',
			'saldofest/buyer-reference' => '_saldofest_leitweg_id',
			'saldofest/invoice-email'   => self::RECHNUNGS_EMAIL,
		) as $field => $meta ) {
			// Nur, was diese Kasse wirklich angeboten hat: Ein Feld, das es nicht gab, hat nichts zu loeschen.
			if ( method_exists( $fields, 'is_field' ) && ! $fields->is_field( $field ) ) {
				continue;
			}
			$value = trim( (string) $fields->get_field_from_object( $field, $order, 'other' ) );
			if ( '' !== $value ) {
				$order->update_meta_data( $meta, $value );
				$dirty = true;
			} elseif ( '' !== (string) $order->get_meta( $meta ) ) {
				$order->delete_meta_data( $meta );
				$dirty = true;
			}
		}
		// Paket 4 (LGP-5152-008): Saldofests Firmenfeld fuellt das Firmenfeld der Bestellung - das liest die Rechnung.
		$firma = trim( (string) $fields->get_field_from_object( 'saldofest/company', $order, 'other' ) );
		if ( '' !== $firma && '' === trim( (string) $order->get_billing_company() ) ) {
			$order->set_billing_company( $firma );
			$dirty = true;
		}
		if ( $dirty ) {
			$order->save();
		}
	}

	/**
	 * Optional buyer-reference checkout field (3.16 wording, widened).
	 *
	 * Paket 4 (LGP-0295-011): daneben die eigene Rechnungsadresse - ein Shop, der Behoerden beliefert, hat Kundschaft
	 * mit zentralem Rechnungseingang.
	 *
	 * @param array<string, mixed> $fields Checkout fields.
	 * @return array<string, mixed>
	 */
	public static function checkout_leitweg_field( $fields ) {
		$fields['order']['saldofest_leitweg_id']    = array(
			'type'              => 'text',
			'label'             => Typografie::text( __( 'Leitweg-ID / Käuferreferenz', 'saldofest' ) ),
			'description'       => Typografie::text( __( 'Nur ausfüllen, wenn Ihre Buchhaltung eine Referenz auf der Rechnung braucht — Behörden nennen Ihnen dafür eine Leitweg-ID.', 'saldofest' ) ),
			'required'          => false,
			'priority'          => 95,
			'custom_attributes' => array( 'maxlength' => (string) self::REFERENZ_LAENGE ),
		);
		$fields['order']['saldofest_invoice_email'] = array(
			'type'        => 'email',
			'label'       => Typografie::text( __( 'E-Mail für Rechnungen', 'saldofest' ) ),
			'description' => Typografie::text( __( 'Nur ausfüllen, wenn Ihre Rechnungen an eine andere Adresse gehen sollen als die Bestellmails, etwa an Ihren Rechnungseingang.', 'saldofest' ) ),
			'required'    => false,
			'priority'    => 96,
		);
		return self::firmenfeld( $fields );
	}

	/**
	 * Optional own USt-IdNr. checkout field (5.9.7 step 2).
	 *
	 * Paket 4 (LGP-5055-014, LGP-0427-006): Beschriftung ohne zweite Klammer - WooCommerce haengt „(optional)“ selbst
	 * an -, der Hinweis darunter. Der Schluessel ist zugleich der Name im Kundenprofil: WooCommerce fuellt ein Feld,
	 * dessen Schluessel das Profil traegt, beim naechsten Kauf selbst aus (`save_checkout_fields()` legt ihn dort ab).
	 *
	 * @param array<string, mixed> $fields Checkout fields.
	 * @return array<string, mixed>
	 */
	public static function checkout_vat_field( $fields ) {
		$fields['billing']['saldofest_billing_vat_id'] = array(
			'type'        => 'text',
			'label'       => Typografie::text( __( 'USt-IdNr.', 'saldofest' ) ),
			'description' => Typografie::text( __( 'Nur bei Firmenkunden – die Nummer steht dann auf Ihrer Rechnung.', 'saldofest' ) ),
			'required'    => false,
			'priority'    => 120,
		);
		return self::firmenfeld( $fields );
	}

	/**
	 * Das Firmenfeld zurueck in die Kasse, wenn der Shop es ausblendet und Saldofest Firmenangaben erfragt (LGP-5152-008).
	 *
	 * @param array<string, mixed> $fields Checkout fields.
	 * @return array<string, mixed>
	 */
	private static function firmenfeld( array $fields ): array {
		if ( isset( $fields['billing']['billing_company'] ) || ! self::firma_ausgeblendet() ) {
			return $fields;
		}
		$fields['billing']['billing_company'] = array(
			'type'        => 'text',
			'label'       => Typografie::text( __( 'Firmenname', 'saldofest' ) ),
			'description' => Typografie::text( __( 'Nur bei Firmenkunden – auf diesen Namen lautet dann die Rechnung.', 'saldofest' ) ),
			'required'    => false,
			'priority'    => 30,
		);
		return $fields;
	}

	/**
	 * Die klassische Kasse: Was die Ausstellung spaeter verweigert, erfaehrt die Kundin jetzt (LGP-5055-016, LGP-5152-006,
	 * LGP-5152-008).
	 *
	 * @param array<string, mixed> $data   Posted checkout data.
	 * @param mixed                $errors WP_Error.
	 */
	public static function checkout_pruefen( $data, $errors ): void {
		if ( ! $errors instanceof \WP_Error ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before this hook.
		$ust_id   = isset( $_POST['saldofest_billing_vat_id'] ) ? sanitize_text_field( wp_unslash( $_POST['saldofest_billing_vat_id'] ) ) : '';
		$referenz = isset( $_POST['saldofest_leitweg_id'] ) ? sanitize_text_field( wp_unslash( $_POST['saldofest_leitweg_id'] ) ) : '';
		$adresse  = isset( $_POST['saldofest_invoice_email'] ) ? sanitize_text_field( wp_unslash( $_POST['saldofest_invoice_email'] ) ) : '';
		// phpcs:enable
		foreach ( array(
			'saldofest_ust_id'          => self::kassenfehler_ust_id( $ust_id ),
			'saldofest_referenz'        => self::kassenfehler_referenz( $referenz ),
			'saldofest_rechnungs_email' => self::kassenfehler_email( $adresse ),
		) as $code => $fehler ) {
			if ( null !== $fehler ) {
				$errors->add( $code, Typografie::text( $fehler ) );
			}
		}
		// Nur, wenn die Kasse ein Firmenfeld hat - sonst bittet der Satz um etwas, das niemand eintragen kann.
		if ( is_array( $data ) && array_key_exists( 'billing_company', $data ) ) {
			$fehler = self::kassenfehler_firma( $ust_id, $referenz, (string) $data['billing_company'] );
			if ( null !== $fehler ) {
				$errors->add( 'saldofest_firma', Typografie::text( $fehler ) );
			}
		}
	}

	/**
	 * Persist the checkout fields as order meta.
	 *
	 * Paket 4 (LGP-0230-005): Ein leeres Feld loescht, wie im Bestellbildschirm. Beim zweiten Bezahlversuch derselben
	 * Bestellung blieb sonst die USt-IdNr. des ersten an ihr stehen. Und die USt-IdNr. geht ins Kundenprofil
	 * (LGP-0427-006) - der Firmenkunde, der jeden Monat nachbestellt, findet sie beim naechsten Kauf eingetragen.
	 *
	 * @param int $order_id Order id.
	 */
	public static function save_checkout_fields( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before this hook.
		foreach ( array(
			'saldofest_leitweg_id'     => '_saldofest_leitweg_id',
			'saldofest_billing_vat_id' => '_saldofest_billing_vat_id',
			'saldofest_invoice_email'  => self::RECHNUNGS_EMAIL,
		) as $field => $meta ) {
			if ( ! isset( $_POST[ $field ] ) ) {
				continue;
			}
			$value = trim( sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
			if ( '' === $value ) {
				$order->delete_meta_data( $meta );
			} else {
				$order->update_meta_data( $meta, $value );
			}
			if ( 'saldofest_billing_vat_id' === $field && (int) $order->get_customer_id() > 0 ) {
				if ( '' === $value ) {
					delete_user_meta( (int) $order->get_customer_id(), $field );
				} else {
					update_user_meta( (int) $order->get_customer_id(), $field, $value );
				}
			}
		}
		// phpcs:enable
		$order->save();
	}
}
