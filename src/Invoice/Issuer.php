<?php
/**
 * Issuing orchestration: check -> number -> files -> row -> delivery
 * (Blaupause 4.x Ablauf 7, 5.9.3, 5.9.8).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Export\Storage;
use Saldofest\Extf\OrderStatuses;
use Saldofest\Invoice\Cii\CiiBuilder;
use Saldofest\Invoice\Cii\PdfRenderer;
use Saldofest\Invoice\Cii\RuntimeChecks;
use Saldofest\Invoice\Cii\XRechnungRules;
use Saldofest\Log;
use Saldofest\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Issues invoices and cancellations. A failed runtime check is F-E01: no
 * number is consumed, the order keeps a draft report, nothing is sent.
 */
final class Issuer {

	/**
	 * Second note of every cancellation: the 381 type code carries the
	 * reversal, so the printed amounts are positive and a human reader is
	 * told what they do (Blaupause 5.9.6 wording plus DECISIONS 42).
	 *
	 * BEFUND R-018 / P-5-036: Der Satz stand als `const`, und eine `const`
	 * kann `__()` nicht aufrufen - PHP wertet sie ohne Funktionsaufruf aus.
	 * Er steht auf der Stornorechnung, und die liest ein ENDKUNDE. In einer
	 * uebersetzten Installation waere er einer der wenigen deutschen Saetze
	 * auf einem sonst uebersetzten Beleg gewesen. Deshalb ist aus der
	 * Konstanten eine Methode geworden; der Wortlaut ist derselbe, und die
	 * eingefrorenen XML-Faelle bleiben Wort fuer Wort gueltig.
	 */
	public static function cancellation_effect_note(): string {
		// Paket 4 ([833], LGP-0330-020): deutsch wie der Beleg - siehe `OrderInvoiceData::STORNO_WIRKUNG`.
		return OrderInvoiceData::STORNO_WIRKUNG;
	}

	/**
	 * The two reasons an order gets no invoice (F-E07), as finding keys in
	 * the shape FieldRules uses.
	 */
	public const BLOCK_NOT_PAID = 'not_paid';

	public const BLOCK_FULLY_REFUNDED = 'fully_refunded';

	/** Die Rechnungsstellung ist ausgeschaltet - `issue()` stellt nichts aus (Paket 4). */
	public const AUS = 'invoicing_off';

	/**
	 * Sperrcode einer Bestellung in fremder Waehrung (Paket 4, LGP-0426-006): keine Pruefung, die scheitert, sondern ein
	 * Weg, den Saldofest nicht geht.
	 */
	public const FREMDWAEHRUNG = 'fremdwaehrung';

	/** Meta an der Bestellung: Der Haendler rechnet sie ausserhalb von Saldofest ab (Paket 4, LGP-0426-006). */
	public const EXTERN = '_saldofest_invoice_extern';

	/**
	 * Der Ausgang, wenn die Installation angehalten ist (Bauplan „Richtiger
	 * Shop“, E3): keine Nummer, die Rechnung ist gehalten.
	 */
	public const ANGEHALTEN = 'installation_angehalten';

	/**
	 * Placeholder-free tail of the F-E07 sentence (6.1), so the catalogue
	 * guard can prove the wording lives in the product and not only in the
	 * document.
	 *
	 * BEFUND R-018 / P-5-036: aus demselben Grund eine Methode - dieser Satz
	 * steht auf dem Rechnungs-Reiter unter jeder Bestellung, die keine
	 * Rechnung bekommen hat.
	 */
	public static function not_billable_sentence(): string {
		// Hier stand „zu einer vollstaendig erstatteten Bestellung gehoert eine
		// Stornorechnung“ - unter jeder Bestellung ohne Rechnung, auch denen, die nie eine hatten; und nach einer Lieferung
		// mit Erstattung bleibt die Rechnung richtig (§ 17 UStG). Wann ein Storno der Ausweg ist, sagt der Erstattungshinweis.
		return __( 'Eine Rechnung entsteht erst, wenn die Bestellung bezahlt ist; eine vollständig erstattete Bestellung bekommt keine neue.', 'saldofest' );
	}

	/**
	 * Issue a regular invoice for an order.
	 *
	 * @param \WC_Order $order The paid order.
	 * @return array{ok: bool, id?: int, blocked?: string, findings?: array<int, array{code: string, field: string, message: string}>, retried?: bool, reason?: string}
	 */
	public static function issue( \WC_Order $order ): array {
		// (Riegel unten: ausgeschaltet `AUS`, fremde Rechnung F-E05.)
		$refusal = self::not_billable( $order );
		if ( null !== $refusal ) {
			// F-E07. Three doors led here with three different locks: the
			// trigger checked the status, the order-action checked only
			// whether a document already existed, and "Erneut versuchen"
			// checked nothing at all - it issued a real invoice, with a real
			// number, for a cancelled and fully refunded order. The lock
			// belongs on the door everyone uses.
			$order->update_meta_data( '_saldofest_invoice_blocked', $refusal );
			// Befund A09-05: Der Bildschirm haengte an JEDE Sperrmeldung den
			// F-E07-Satz - auch an die des Nummernkreises, also an eine
			// bezahlte Bestellung. Er konnte es nicht besser wissen: Die
			// Meta trug den Satz und nicht den Grund.
			$order->update_meta_data( '_saldofest_invoice_blocked_code', 'F-E07' );
			$order->save();
			Log::warn(
				'invoice_not_billable',
				'Refused to issue for an order that gets no invoice.',
				array(
					'code'   => 'F-E07',
					'order'  => $order->get_id(),
					'status' => $order->get_status(),
				)
			);
			return array(
				'ok'      => false,
				'blocked' => $refusal,
			);
		}
		if ( '' !== (string) $order->get_meta( '_saldofest_invoice_blocked' ) ) {
			// The order became billable again (paid after all, refund
			// reversed): clear the note now rather than leaving it for
			// whichever later save happens to run.
			$order->delete_meta_data( '_saldofest_invoice_blocked' );
			$order->delete_meta_data( '_saldofest_invoice_blocked_code' );
			$order->save();
		}
		// Paket 4 (Zweig oberflaeche, Durchsicht): Zwei Riegel auf der Tuer, die alle benutzen - Ausloeser, „Erneut
		// versuchen“, Warteschlange und Haltestelle. Ausgeschaltet heisst: keine Rechnung, auch nicht ueber einen Termin
		// von vorher.
		if ( ! InvoiceSettings::active() ) {
			return array(
				'ok'     => false,
				'reason' => self::AUS,
			);
		}
		// F-E05 (LGP-5055-006): Schreibt ein anderes Plugin die Rechnung dieser Bestellung, stellt Saldofest keine zweite
		// aus - bisher fragte das nur der Ausloeser, und „Erneut versuchen“ oder die Warteschlange gingen daran vorbei.
		$fremd = ConflictDetection::fremde_rechnung( $order );
		if ( null !== $fremd ) {
			$order->update_meta_data( '_saldofest_invoice_blocked', $fremd );
			$order->update_meta_data( '_saldofest_invoice_blocked_code', 'F-E05' );
			$order->save();
			Log::warn( 'F-E05', 'Another invoicing plugin issues the invoice of this order; Saldofest issued none.', array( 'order' => $order->get_id() ) );
			return array(
				'ok'      => false,
				'blocked' => $fremd,
			);
		}
		// Paket 4 (LGP-0426-006): Eine Bestellung in fremder Waehrung bekommt keine Rechnung von Saldofest - und stand bis
		// hierher als F-E01 in der roten Liste „Prüfung fehlgeschlagen“, mit „Beheben Sie die genannten Punkte“, an einer
		// Bestellung, an der nichts zu beheben ist. Jetzt ist sie ein ruhiger Zustand mit Weg und laesst sich ablegen.
		$waehrung = strtoupper( (string) $order->get_currency() );
		if ( '' !== $waehrung && 'EUR' !== $waehrung ) {
			if ( 'yes' !== (string) $order->get_meta( self::EXTERN ) ) {
				$order->update_meta_data( '_saldofest_invoice_blocked', self::fremdwaehrung_satz( $waehrung ) );
				$order->update_meta_data( '_saldofest_invoice_blocked_code', self::FREMDWAEHRUNG );
				$order->save();
			}
			return array(
				'ok'      => false,
				'blocked' => self::fremdwaehrung_satz( $waehrung ),
			);
		}
		// Paket 4 (LGP-1007-009): Diese Methode laeuft im Statushaken der Kasse. Was VOR der Nummernziehung wirft -
		// Zwischenspeicher, Abbildung, Vorab-XML, Pruefung -, verliess den Haken bisher als Ausnahme und konnte den
		// Statuswechsel der Kundin abbrechen. Jetzt ist es F-E02 an der Bestellung, wie ein Wurf beim Schreiben.
		try {
			return self::issue_document( $order, InvoicesRepo::TYPE_INVOICE, null );
		} catch ( \Throwable $e ) {
			return self::technical_failure( $order, $e, $order->get_id(), (string) $order->get_order_number() );
		}
	}

	/**
	 * Was eine Bestellung in fremder Waehrung bedeutet - und was der Haendler tut (Paket 4, LGP-0426-006).
	 *
	 * @param string $waehrung ISO-Kuerzel der Bestellung.
	 */
	public static function fremdwaehrung_satz( string $waehrung ): string {
		return sprintf(
			/* translators: %s: ISO currency code of the order */
			__( 'die Bestellung ist in %s abgerechnet, und Saldofest stellt Rechnungen nur in Euro aus (eine Rechnung in fremder Währung muss die Umsatzsteuer zusätzlich in Euro ausweisen). An der Bestellung ist nichts zu beheben: Stellen Sie die Rechnung außerhalb von Saldofest aus, mit einer Nummer aus einem eigenen Nummernkreis (etwa CHF-2026-001), damit sich keine Nummer doppelt – und legen Sie den Hinweis danach mit „Außerhalb abgerechnet“ ab.', 'saldofest' ),
			$waehrung
		);
	}

	/**
	 * Why this order gets no invoice - or null when it does (F-E07).
	 *
	 * Pure, so a test can reach it: the whole point of Muster M-4 is that the
	 * rules on this path used to hide behind a WC_Order. Returns the finding
	 * shape this repo uses for value rules (FieldRules): a key plus params,
	 * with the German sentence built on the WordPress side.
	 *
	 * Two cases, both of them real:
	 *
	 *   (a) the order is not paid. `OrderStatuses::PAID` is the same set the
	 *       issuing trigger uses, and `fixtures/order-statuses.json` already
	 *       says why `refunded` is not in it: it is booked, but it does not
	 *       get a NEW invoice.
	 *   (b) the order is paid on paper but fully refunded. That is the case
	 *       the audit found: a cancelled, fully refunded order was handed a
	 *       fresh invoice over 119,00 EUR because nothing looked.
	 *
	 * A free order (gross 0) is billable: without the amount guard "refunded
	 * >= total" would be true for every one of them.
	 *
	 * @param string $status          WooCommerce order status, without the wc- prefix.
	 * @param int    $total_cents     Order gross total.
	 * @param int    $refunded_cents  Amount refunded so far, positive.
	 * @return array{key: string, params: array<string, mixed>}|null
	 */
	public static function billing_block( string $status, int $total_cents, int $refunded_cents ): ?array {
		if ( ! in_array( $status, OrderStatuses::PAID, true ) ) {
			return array(
				'key'    => self::BLOCK_NOT_PAID,
				'params' => array( 'status' => $status ),
			);
		}
		if ( $total_cents > 0 && $refunded_cents >= $total_cents ) {
			return array(
				'key'    => self::BLOCK_FULLY_REFUNDED,
				'params' => array(),
			);
		}
		return null;
	}

	/**
	 * The same question for a live order, answered as a German sentence.
	 *
	 * A cancellation of an existing invoice is a different act and stays
	 * available - `cancel()` deliberately does not pass here.
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function not_billable( \WC_Order $order ): ?string {
		$block = self::billing_block(
			(string) $order->get_status(),
			Money::to_cents( $order->get_total() ),
			Money::to_cents( $order->get_total_refunded() )
		);
		if ( null === $block ) {
			// Paket 4 (LGP-2005-001, [801]): Der Verkauf eines Mehrzweck-Gutscheins ist kein Umsatz (§ 3 Abs. 15 UStG);
			// eine Bestellung, die nur ihn verkauft, bekommt keine Rechnung - die Steuer entsteht bei der Einloesung.
			return self::nur_mehrzweck_gutscheine( $order )
				? self::gutschein_satz()
				: null;
		}
		if ( self::BLOCK_FULLY_REFUNDED === $block['key'] ) {
			return __( 'Die Bestellung ist vollständig erstattet.', 'saldofest' );
		}
		// Paket 4 (LGP-0295-015, LGP-0435-006): Ein shop-eigener Status („Versendet“, „Zugestellt“) mit vermerkter Zahlung
		// bucht seit Paket 3 ([816]) - eine Rechnung bekam er nicht, auch nicht von Hand. Dieselbe Regel wie die Buchung.
		if ( in_array( (string) $order->get_status(), \Saldofest\Export\OrderSnapshots::eigene_status(), true ) && null !== $order->get_date_paid() ) {
			return self::nur_mehrzweck_gutscheine( $order ) ? self::gutschein_satz() : null;
		}
		// Paket 4 (LGP-0230-017): Kauf auf Rechnung, Nachnahme, Scheck - die Kundin zahlt nach der Rechnung, und die
		// Bestellung steht bis dahin „In Wartestellung“. Bis Paket 4 bekam sie dort keine Rechnung, auch nicht von Hand.
		if ( 'on-hold' === (string) $order->get_status()
			&& OrderInvoiceData::zahlt_nach_der_rechnung( (string) $order->get_payment_method() ) ) {
			return self::nur_mehrzweck_gutscheine( $order )
				? self::gutschein_satz()
				: null;
		}
		return sprintf(
			/* translators: %s: WooCommerce order status label */
			__( 'Die Bestellung hat den Status „%s“.', 'saldofest' ),
			wc_get_order_status_name( (string) $block['params']['status'] )
		);
	}

	/**
	 * Point the library's serializer at a compile cache (budget 8.2).
	 *
	 * The cache lives outside the web root since Paket 12a (Befund B-9):
	 * the library writes executable PHP and includes it back, which has no
	 * business under wp-content/uploads. Without a usable directory the
	 * generation runs without a cache - slower, never broken.
	 */
	public static function prepare_cache(): void {
		$dir = Storage::cache_dir();
		if ( null !== $dir ) {
			CiiBuilder::set_cache_dir( $dir );
		}
	}

	/**
	 * Compile the serializer metadata into the cache (Befund A5-10).
	 *
	 * The whole cost of a cold run is the library working out how to
	 * serialise its document classes. Building ONE document does that; the
	 * document itself is thrown away. No order, no number, no file, no mail -
	 * which is why this can run in a cron job on a shop that has never
	 * issued anything.
	 */
	public static function warm(): void {
		self::prepare_cache();
		CiiBuilder::build( OrderInvoiceData::warmup_sample( self::today() ), CiiBuilder::PROFILE_ZUGFERD );
	}

	/**
	 * Issue a cancellation for an already issued invoice (5.9.6).
	 *
	 * @param \WC_Order            $order    The order.
	 * @param array<string, mixed> $original The saldofest_invoices row being cancelled.
	 * @return array{ok: bool, id?: int, findings?: array<int, array{code: string, field: string, message: string}>, retried?: bool, reason?: string}
	 */
	public static function cancel( \WC_Order $order, array $original ): array {
		$ergebnis = self::issue_document( $order, InvoicesRepo::TYPE_CANCELLATION, $original );
		if ( true === $ergebnis['ok'] ) {
			// Paket 4 (LGP-0422-003): Die aufgehobene Rechnung braucht keine Bestellung mehr.
			RefundNotice::aus_der_liste( static fn( array $eintrag ): bool => (string) $eintrag['number'] === (string) $original['number'] );
		}
		return $ergebnis;
	}

	/**
	 * Ein Storno zu einer Rechnung, deren Bestellung endgueltig geloescht ist (Paket 4, LGP-0422-003).
	 *
	 * Seit Schema 19 traegt jede Rechnung die Daten, aus denen sie gebaut ist, und ein Storno spiegelt genau diese
	 * (`gespiegelt()`). Die Bestellung braucht er dafuer nicht. Bis hierher endete die Frage „Storno?“ zu einer
	 * geloeschten Bestellung mit „die zugehoerige Bestellung gibt es nicht mehr“ - die Rechnung galt weiter, und kein
	 * Weg fuehrte zu ihrer Aufhebung. Eine aeltere Rechnung ohne gespeicherte Daten bleibt abgelehnt: Aus nichts laesst
	 * sich kein Spiegelbild bauen.
	 *
	 * Ohne Bestellung gibt es keine Kaeuferadresse aus WooCommerce und keinen Mailweg dorthin; der Storno wird
	 * ausgestellt und archiviert, versendet wird er nicht (`mailed` ist dann false, der Bildschirm sagt es).
	 *
	 * @param array<string, mixed> $original Die Zeile der aufgehobenen Rechnung.
	 * @return array{ok: bool, id?: int, findings?: array<int, array{code: string, field: string, message: string}>, retried?: bool, reason?: string, mailed?: bool}
	 */
	public static function cancel_ohne_bestellung( array $original ): array {
		if ( null === self::gespiegelt( $original, '', self::today() ) ) {
			return array(
				'ok'     => false,
				'reason' => 'no_invoice_data',
			);
		}
		$ergebnis = self::issue_document( null, InvoicesRepo::TYPE_CANCELLATION, $original );
		if ( true === $ergebnis['ok'] ) {
			RefundNotice::aus_der_liste( static fn( array $eintrag ): bool => (string) $eintrag['number'] === (string) $original['number'] );
			$ergebnis['mailed'] = false;
		}
		return $ergebnis;
	}

	/**
	 * Wo der Befundbericht eines Belegs an der Bestellung steht (Paket 4, Zweig oberflaeche, Durchsicht).
	 *
	 * Ein gescheiterter Storno schrieb seinen Bericht unter den Schluessel der Rechnung - die Bestellung stand danach in
	 * der Liste „Ohne Rechnung geblieben“, obwohl ihre Rechnung gilt. Der Storno hat seinen eigenen Schluessel; sein
	 * Ergebnis sagt ohnehin der Bildschirm, der ihn ausgeloest hat.
	 *
	 * @param string $type Belegart.
	 */
	public static function befund_meta( string $type ): string {
		return InvoicesRepo::TYPE_CANCELLATION === $type ? '_saldofest_storno_findings' : '_saldofest_invoice_findings';
	}

	/**
	 * Die verletzten Regeln fuer das Protokoll (Paket 7, LGP-5155-003): `pruefart feld`, jede einmal, hoechstens 200
	 * Zeichen. Nur Kennungen - die Meldung eines Befunds kann einen Wert zitieren und bleibt an der Bestellung.
	 *
	 * @param array<int, array<string, string>> $findings Befunde.
	 */
	public static function regeln_der_befunde( array $findings ): string {
		$regeln = array();
		foreach ( $findings as $befund ) {
			$regel = trim( (string) ( $befund['code'] ?? '' ) . ' ' . (string) ( $befund['field'] ?? '' ) );
			if ( '' !== $regel ) {
				$regeln[ $regel ] = true;
			}
		}
		$text = implode( '; ', array_keys( $regeln ) );
		return strlen( $text ) > 200 ? substr( $text, 0, 197 ) . '...' : $text;
	}

	/**
	 * Rein: dieselben Befunde nur einmal (Paket 4, LGP-5152-009).
	 *
	 * Mit XRechnung laufen die Pruefungen fuer beide Dateien; was beide Profile verlangen (Anschrift, Kennung, Summen),
	 * stand zweimal in der Liste an der Bestellung.
	 *
	 * @param array<int, array<string, string>> $findings Befunde.
	 * @return array<int, array<string, string>>
	 */
	public static function entdoppelt( array $findings ): array {
		$gesehen = array();
		$aus     = array();
		foreach ( $findings as $befund ) {
			$schluessel = (string) ( $befund['code'] ?? '' ) . "\0" . (string) ( $befund['field'] ?? '' ) . "\0" . (string) ( $befund['message'] ?? '' );
			if ( isset( $gesehen[ $schluessel ] ) ) {
				continue;
			}
			$gesehen[ $schluessel ] = true;
			$aus[]                  = $befund;
		}
		return $aus;
	}

	/**
	 * Warum eine Bestellung nur aus Mehrzweck-Gutscheinen keine Rechnung bekommt (Paket 4, LGP-2005-001).
	 */
	private static function gutschein_satz(): string {
		return __( 'Die Bestellung verkauft nur Mehrzweck-Gutscheine. Ihr Verkauf ist kein Umsatz (§ 3 Abs. 15 UStG); Umsatzsteuer und Rechnung gehören zur Einlösung.', 'saldofest' );
	}

	/**
	 * Ob eine Bestellung nur Mehrzweck-Gutscheine ohne Steuer verkauft - keine Ware, kein Versand, keine Gebuehr
	 * (Paket 4, LGP-2005-001).
	 *
	 * @param \WC_Order $order The order.
	 */
	private static function nur_mehrzweck_gutscheine( \WC_Order $order ): bool {
		$posten = $order->get_items( 'line_item' );
		if ( array() === $posten || array() !== $order->get_items( array( 'shipping', 'fee' ) ) ) {
			return false;
		}
		foreach ( $posten as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product
				|| \Saldofest\Extf\Gutschein::MEHRZWECK !== \Saldofest\Extf\Gutschein::art_des_produkts( $item->get_product() )
				|| 0.0 !== (float) $item->get_total_tax() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Die Daten eines Stornos aus den gespeicherten Daten des Belegs, den es aufhebt (Paket 4, LGP-0418-001).
	 *
	 * Neu sind nur Nummer, Belegart und Datum; Verweis und Hinweise setzt der Aufrufer wie bisher davor.
	 *
	 * @param array<string, mixed> $original Die Zeile des aufgehobenen Belegs.
	 * @param string               $number   Die (vorlaeufige) Nummer des Stornos.
	 * @param string               $date     Das Datum des Stornos, YYYY-MM-DD.
	 * @return array<string, mixed>|null Null, wenn die Zeile keine Daten traegt (aelter als Schema 19).
	 */
	public static function gespiegelt( array $original, string $number, string $date ): ?array {
		$daten = json_decode( (string) ( $original['invoice_data'] ?? '' ), true );
		if ( ! is_array( $daten ) || ! isset( $daten['positions'], $daten['taxes'], $daten['totals'] ) ) {
			return null;
		}
		$daten['number']          = $number;
		$daten['type_code']       = '381';
		$daten['issue_date']      = $date;
		$daten['refunds_unsplit'] = array();
		$daten['notes']           = array_values( (array) ( $daten['notes'] ?? array() ) );
		return $daten;
	}

	/**
	 * Ob ein Beleg als XRechnung entsteht.
	 *
	 * Ein Storno nimmt das Format der Rechnung, die er aufhebt - wie seit Schema 19 ihre Betraege, Positionen und Parteien
	 * (`gespiegelt()`). Hier entschied der Schalter von heute: Eine XRechnung an eine Behoerde, deren Haendler den Schalter
	 * danach ausschaltete, bekam ein ZUGFeRD-Storno, und umgekehrt. Eine Rechnung entscheidet wie bisher nach Leitweg-ID
	 * und Schalter; eine aeltere Zeile ohne gespeichertes Format ebenso.
	 *
	 * @param array<string, mixed>|null $original Die Zeile des aufgehobenen Belegs, oder null fuer eine Rechnung.
	 * @param array<string, mixed>      $data     Die Daten des Belegs.
	 * @param array<string, mixed>      $settings InvoiceSettings::all().
	 */
	public static function als_xrechnung( ?array $original, array $data, array $settings ): bool {
		$format = null !== $original ? (string) ( $original['format'] ?? '' ) : '';
		if ( InvoicesRepo::FORMAT_XRECHNUNG === $format || InvoicesRepo::FORMAT_ZUGFERD === $format ) {
			return InvoicesRepo::FORMAT_XRECHNUNG === $format;
		}
		return null !== ( $data['buyer_reference'] ?? null )
			&& true === ( $settings['format']['xrechnung_for_public_buyers'] ?? false );
	}

	/**
	 * Build the MUSTER test invoice of the assistant: identical generation
	 * path, no number, no dispatch (Blaupause 3.16).
	 *
	 * @param \WC_Order $order The newest paid order.
	 * @return array{ok: bool, pdf?: string, findings: array<int, array{code: string, field: string, message: string}>}
	 */
	public static function sample( \WC_Order $order ): array {
		self::prepare_cache();
		$settings = InvoiceSettings::all();
		$date     = self::today();
		$data     = OrderInvoiceData::from_order( $order, $settings, 'MUSTER', '380', $date );
		$xml      = CiiBuilder::build( $data, CiiBuilder::PROFILE_ZUGFERD );
		$findings = RuntimeChecks::run( $data, $xml, CiiBuilder::PROFILE_ZUGFERD );
		if ( true === ( $settings['format']['xrechnung_for_public_buyers'] ?? false ) ) {
			// The sample used to prove nothing about the strictest path the
			// shop can take. It now also checks the XRechnung rules that are
			// about the SHOP, not about one order - contact data, IBAN,
			// discount format. The per-order rules (buyer reference, buyer
			// address) are left out on purpose: the sample order is usually
			// not a public buyer, and blocking activation over that would be
			// wrong.
			$findings = array_merge( $findings, XRechnungRules::configuration_findings( $data ) );
		}
		if ( array() !== $findings ) {
			return array(
				'ok'       => false,
				'findings' => $findings,
			);
		}
		return array(
			'ok'       => true,
			'pdf'      => PdfRenderer::render( $data, CiiBuilder::PROFILE_ZUGFERD, true ),
			'findings' => array(),
		);
	}

	/**
	 * Shared issue path for invoice and cancellation.
	 *
	 * @param \WC_Order                 $order    The order.
	 * @param string                    $type     InvoicesRepo::TYPE_*.
	 * @param array<string, mixed>|null $original Cancelled row for type cancellation.
	 * @return array{ok: bool, id?: int, findings?: array<int, array{code: string, field: string, message: string}>, retried?: bool, reason?: string}
	 *
	 * @throws \RuntimeException Rethrown writer or numbering failures; the
	 *                           duplicate case is handled here and returns
	 *                           the existing document instead.
	 */
	private static function issue_document( ?\WC_Order $order, string $type, ?array $original ): array {
		// Paket 4 (LGP-0422-003): Ohne Bestellung (`cancel_ohne_bestellung()`) kommen Kennung, Nummer und Waehrung aus
		// der aufgehobenen Rechnung.
		$order_id     = null !== $order ? $order->get_id() : (int) ( $original['woo_order_id'] ?? 0 );
		$gespeichert  = json_decode( (string) ( $original['invoice_data'] ?? '' ), true );
		$order_number = null !== $order ? (string) $order->get_order_number() : (string) ( is_array( $gespeichert ) ? ( $gespeichert['order_number'] ?? $order_id ) : $order_id );
		$currency     = null !== $order ? (string) $order->get_currency() : (string) ( $original['currency'] ?? 'EUR' );
		// Bauplan „Richtiger Shop“, E3 (LGP-6009-022 mit LGP-6101-003): die
		// einzige Stelle vor der Ziehung der Nummer. Läuft diese Installation
		// nicht daheim, bekommt keine Rechnung eine Nummer aus dem Kreis des
		// echten Shops; sie wird gehalten und nach der Bestätigung
		// ausgestellt. Ein Storno ist eine Handlung mit Bildschirm davor (wie
		// in `RetryQueue::run()`): Er wird abgelehnt und danach neu ausgelöst.
		if ( \Saldofest\Installation::angehalten() ) {
			if ( InvoicesRepo::TYPE_INVOICE === $type && null !== $order ) {
				Haltestelle::halte( $order );
			}
			return array(
				'ok'     => false,
				'reason' => self::ANGEHALTEN,
			);
		}
		self::prepare_cache();
		$settings  = InvoiceSettings::all();
		$date      = self::today();
		$type_code = InvoicesRepo::TYPE_CANCELLATION === $type ? '381' : '380';

		// Validation runs with the previewed next number; only the literal
		// changes when the real number is drawn, no validation rule depends
		// on its value (5.9.8 before 5.9.3).
		$on      = new \DateTimeImmutable( $date );
		$preview = Numbering::render(
			(string) $settings['numbering']['pattern'],
			$on,
			Numbering::next_number( $on )
		);
		// Paket 4 (LGP-0418-001, LGP-5159-004): Ein Storno spiegelt den Beleg, den es aufhebt - dieselben Positionen,
		// Kategorien, Betraege und Parteien. Neu gelesen aus der Bestellung von heute hob es nach einer spaeteren
		// Erstattung, einer geaenderten Anschrift oder einem anderen Schalter etwas anderes auf, als die Rechnung
		// auswies. Nur aeltere Zeilen ohne gespeicherte Daten nehmen noch den alten Weg.
		$gespiegelt = null !== $original ? self::gespiegelt( $original, $preview, $date ) : null;
		if ( null !== $gespiegelt ) {
			$data = $gespiegelt;
		} elseif ( null !== $order ) {
			$data = OrderInvoiceData::from_order( $order, $settings, $preview, $type_code, $date );
		} else {
			return array(
				'ok'     => false,
				'reason' => 'no_invoice_data',
			);
		}
		if ( null !== $original ) {
			// A cancellation is type code 381 with POSITIVE amounts: the code
			// already expresses the reversal, and BR-27 forbids a negative
			// item net price. Negating on top of the 381 was a double
			// negation that made every cancellation formally invalid
			// (Befund D-1, DECISIONS 42).
			$data['preceding_invoice'] = array(
				'number' => (string) $original['number'],
				'date'   => (string) $original['issue_date'],
			);
			array_unshift(
				$data['notes'],
				self::cancellation_effect_note()
			);
			array_unshift( $data['notes'], OrderInvoiceData::storno_vermerk( (string) $original['number'], (string) $original['issue_date'] ) );
			// Paket 4 (LGP-0427-010): kein Zahlungsziel des Haendlers auf der Gutschrift, und ein Satz, was mit dem Geld
			// geschieht.
			$data = OrderInvoiceData::als_storno(
				$data,
				(string) $original['number'],
				null !== $order ? null !== $order->get_date_paid() : null,
				null !== $order ? Money::to_cents( $order->get_total_refunded() ) >= (int) $original['total_gross_cents'] : null
			);
		}

		$use_xrechnung = self::als_xrechnung( $original, $data, $settings );

		// Befund D-2: every file that will be written is checked, each
		// against its own profile. Die ZUGFeRD-Fassung wird immer geprueft; bei
		// einer XRechnung (LGP-0427-001: PDF und XML tragen dann sie) dazu ihr
		// eigenes Profil - sie ging einmal ungeprueft hinaus.
		$preview_xml = array( CiiBuilder::PROFILE_ZUGFERD => CiiBuilder::build( $data, CiiBuilder::PROFILE_ZUGFERD ) );
		$findings    = RuntimeChecks::run( $data, $preview_xml[ CiiBuilder::PROFILE_ZUGFERD ], CiiBuilder::PROFILE_ZUGFERD );
		// Paket 4 (LGP-5154-001): Steht der Zaehler hinter dem Archiv (eine aeltere Datenbank zurueckgespielt), entstuende
		// eine Nummer zum zweiten Mal. Das ist ein Befund wie F-E01 - keine Nummer verbraucht, der Satz an der Bestellung.
		$sperre = ArchiveIntegrity::sperre_vor_ziehung( $on );
		if ( null !== $sperre ) {
			$findings[] = $sperre;
		}
		// Paket 4 (LGP-6017-010): Saldofest rechnet deutsches Umsatzsteuerrecht - ein Aussteller mit Sitz anderswo bekaeme
		// Rechnungen mit deutscher Steuer. Ein Shop, der das Land frueher anders gespeichert hat, haelt hier an.
		$sitz = \Saldofest\Checks\FieldRules::issuer_country( (string) ( $settings['issuer']['country'] ?? 'DE' ) );
		if ( null !== $sitz ) {
			$findings[] = array(
				'code'    => 'sitz',
				'field'   => 'issuer.country',
				'message' => \Saldofest\Admin\WizardActions::message_for( $sitz ),
			);
		}
		if ( $use_xrechnung ) {
			$preview_xml[ CiiBuilder::PROFILE_XRECHNUNG ] = CiiBuilder::build( $data, CiiBuilder::PROFILE_XRECHNUNG );
			$findings                                     = self::entdoppelt(
				array_merge(
					$findings,
					RuntimeChecks::run( $data, $preview_xml[ CiiBuilder::PROFILE_XRECHNUNG ], CiiBuilder::PROFILE_XRECHNUNG )
				)
			);
		}
		if ( array() !== $findings ) {
			// F-E01: keep the draft report at the order, consume nothing.
			if ( null !== $order ) {
				$order->update_meta_data( self::befund_meta( $type ), wp_json_encode( $findings ) );
				$order->save();
			}
			Log::error(
				'invoice_check_failed',
				'Runtime validation failed before numbering (F-E01).',
				array(
					'order'  => $order_id,
					'count'  => count( $findings ),
					// Paket 7 (LGP-5155-003): WELCHE Regeln - Pruefart und Feldname, nie ein Wert. Die Diagnosedatei nannte
					// zwanzigmal „Anzahl 4“, und der Support musste nachfragen, woran die Rechnung scheiterte.
					'regeln' => self::regeln_der_befunde( $findings ),
				)
			);
			return array(
				'ok'       => false,
				'findings' => $findings,
			);
		}

		// One document per subject, enforced by the database. Checking first
		// and acting afterwards - which is what the trigger and the storno
		// action do - cannot survive two simultaneous calls (Befund D-8).
		// Paket 4 (LGP-6011-021): Eine Rechnung nach einem Storno ist die Folgerechnung - ihr Schluessel traegt die Zahl
		// der stornierten davor, damit die erste nicht fuer immer den Weg versperrt.
		$dedupe = InvoicesRepo::dedupe_key(
			$type,
			$order_id,
			null !== $original ? (int) $original['id'] : 0,
			InvoicesRepo::TYPE_INVOICE === $type ? InvoicesRepo::stornierte_rechnungen( $order_id ) : 0
		);

		// Befund A5-17: was der sichtbare Bogen nicht tragen konnte.
		// Gesammelt IM Lauf, ausgewertet NACH dem Commit - ein
		// zurueckgerollter Versuch hinterlaesst keinen Hinweis auf eine
		// Rechnung, die es nicht gibt.
		$unmappable     = array();
		$transliterated = array();
		try {
			/*
			 * BEFUND P-8-032 (Restliste R-035): Das Verzeichnis entstand
			 * MITTEN in der Zaehlersperre.
			 *
			 * `Storage::dir()` ruft `wp_upload_dir()`, legt bis zu vier
			 * Ebenen an und schreibt auf jeder vier Schutzdateien -
			 * sechzehn Dateisystemfragen je Rechnung, und ihre Antwort
			 * haengt an keiner gezogenen Nummer. Solange sie zwischen
			 * `SELECT … FOR UPDATE` und `COMMIT` standen, hielt jede
			 * andere Ausstellung sie mit aus; wer die acht Sekunden von
			 * `LOCK_WAIT_S` ueberschreitet, bekommt F-E04 und einen
			 * Termin in 30 Sekunden.
			 *
			 * Und es ist mehr als Tempo: Ein nicht beschreibbares
			 * Upload-Verzeichnis warf bisher INNERHALB der Transaktion.
			 * Der Rollback war richtig - genommen war die Sperre trotzdem.
			 * Jetzt scheitert dieser Fall, bevor eine Sperre im Spiel ist.
			 *
			 * Innerhalb des `try` und nicht davor: Der Wurf gehoert
			 * weiterhin in `technical_failure()` (F-E02) und nicht auf die
			 * Fehlerseite von WordPress.
			 */
			$dir    = Storage::dir( 'rechnungen/' . substr( $date, 0, 4 ) );
			$suffix = Storage::random_suffix();

			/*
			 * Paket 4 (LGP-0295-006): Das Teure vor die Sperre. Das Blatt (PDF/A-3 mit eingebetteter XML) entstand INNERHALB
			 * von `SELECT … FOR UPDATE` - eine bis zweieinhalb Sekunden, in denen jede gleichzeitige Ausstellung wartete. Die
			 * Sperrfrist ist auf einen Halter bemessen (8 s); ab etwa fuenf gleichzeitig bezahlten Bestellungen endete der
			 * Rest in F-E04. Jetzt entsteht das Blatt mit der vorab gelesenen Nummer VOR der Sperre - mit denselben Daten,
			 * die die Pruefung eben gesehen hat. Ist die gezogene Nummer dieselbe (der Regelfall), traegt der Beleg genau
			 * diese Bytes, und unter der Sperre geschieht nur noch: Nummer setzen, Dateien bereitstellen, Zeile schreiben.
			 * Hat eine andere Ausstellung die Nummer dazwischen genommen, entsteht das Blatt wie bisher unter der Sperre.
			 */
			$vorab_unmappable     = array();
			$vorab_transliterated = array();
			// Paket 4 (LGP-0427-001): Eine XRechnung traegt das PDF selbst eingebettet - dieselbe Datei, die daneben
			// hinausgeht. Bis hierher bekam ein Geschaeftskunde zwei E-Rechnungen mit derselben Nummer in einer Mail (die
			// ZUGFeRD-Hybrid-PDF im Profil EN 16931 und die XRechnung), und ein Eingang, der beide liest, erfasste sie
			// doppelt. Jetzt ist es EINE E-Rechnung in zwei Formen.
			$profil_im_pdf = $use_xrechnung ? CiiBuilder::PROFILE_XRECHNUNG : CiiBuilder::PROFILE_ZUGFERD;
			// Paket 4 (LGP-0229-023): eingebettet wird die XML, die die Pruefung gesehen hat - Byte fuer Byte.
			$vorab_pdf = PdfRenderer::render( $data, $profil_im_pdf, false, $vorab_unmappable, $vorab_transliterated, $preview_xml[ $profil_im_pdf ] );

			$id = Numbering::draw(
				new \DateTimeImmutable( $date ),
				static function ( string $number, int $seq, array &$staged ) use ( $data, $order_id, $currency, $type, $original, $use_xrechnung, $date, $dir, $suffix, $preview, $preview_xml, $dedupe, $vorab_pdf, $vorab_unmappable, $vorab_transliterated, $profil_im_pdf, &$unmappable, &$transliterated ): int {
					unset( $seq );
					$data['number'] = $number;

					$written_profile = $use_xrechnung ? CiiBuilder::PROFILE_XRECHNUNG : CiiBuilder::PROFILE_ZUGFERD;
					if ( $number === $preview ) {
						// Dieselbe Nummer: Die geprueften Bytes SIND der Beleg.
						$xml_out        = $preview_xml[ $profil_im_pdf ];
						$pdf            = $vorab_pdf;
						$unmappable     = $vorab_unmappable;
						$transliterated = $vorab_transliterated;
					} else {
						// Das PDF traegt dieselbe XML, die daneben hinausgeht - ZUGFeRD, oder bei einer Bestellung
						// mit Kaeuferreferenz die XRechnung (LGP-0427-001). Einmal gebaut deckt beides (8.2).
						$xml_out = CiiBuilder::build( $data, $profil_im_pdf );

						// The checked document carried the previewed number; these
						// bytes carry the drawn one. Nothing else may differ - the
						// number is the only value that changes between the two, and
						// no rule depends on it. A mismatch rolls the transaction
						// back, so the number stays unconsumed.
						self::assert_only_the_number_changed( $xml_out, $preview_xml[ $profil_im_pdf ], $number, $preview );

						$pdf = PdfRenderer::render( $data, $profil_im_pdf, false, $unmappable, $transliterated, $xml_out );
					}

					$safe     = str_replace( array( '/', '\\' ), '-', $number );
					$pdf_file = Storage::stage( $dir, "{$safe}-{$suffix}.pdf", $pdf );
					$xml_file = Storage::stage( $dir, "{$safe}-{$suffix}.xml", $xml_out );
					$staged[] = $pdf_file;
					$staged[] = $xml_file;
					$pdf_path = $pdf_file['target'];
					$xml_path = $xml_file['target'];

					return InvoicesRepo::insert(
						array(
							'woo_order_id'           => $order_id,
							'number'                 => $number,
							'type'                   => $type,
							'cancels_invoice_id'     => null !== $original ? (int) $original['id'] : null,
							'issue_date'             => $date,
							'period'                 => substr( $date, 0, 7 ),
							'currency'               => $currency,
							'total_gross_cents'      => (int) $data['totals']['gross_cents'],
							'total_tax_cents'        => (int) $data['totals']['tax_cents'],
							'format'                 => $use_xrechnung ? InvoicesRepo::FORMAT_XRECHNUNG : InvoicesRepo::FORMAT_ZUGFERD,
							'leitweg_id'             => $data['buyer_reference'],
							'xml_path'               => $xml_path,
							'pdf_path'               => $pdf_path,
							'dedupe_key'             => $dedupe,
							'sha256'                 => hash( 'sha256', $pdf ),
							'sha256_xml'             => hash( 'sha256', $xml_out ),
							'validation_status'      => 'passed',
							'validation_report_json' => wp_json_encode(
								array(
									'profile'    => $written_profile,
									'schema'     => basename( CiiBuilder::xsd_path( $written_profile ) ),
									'checked'    => $use_xrechnung ? array( 'zugferd', 'xrechnung' ) : array( 'zugferd' ),
									// Paket 4 (LGP-2008-001): was wirklich lief. Hier stand „EN 16931“ (bei XRechnung „+ BR-DE“) -
									// zur Laufzeit laufen aber das XSD und Saldofests eigene Auswahl der Geschaeftsregeln, nicht der
									// Schematron der Norm; der laeuft im Pruefnetz (KoSIT, `verify:all --only=einvoice`). Ein Bericht,
									// der mehr behauptet, als geprueft wurde, ist im Streitfall der falsche Beleg.
									'rules'      => $use_xrechnung ? 'XSD + Saldofest-Laufzeitregeln (Auswahl aus EN 16931 und BR-DE)' : 'XSD + Saldofest-Laufzeitregeln (Auswahl aus EN 16931)',
									'stufen'     => array( 'xsd', 'pflichtangaben', 'daten', 'kennungen', 'vorzeichen', 'waehrung', 'summen', 'kategorien', 'lage' ),
									'schematron' => false,
									'verified'   => gmdate( 'c' ),
									// A5-5: a cent of rounding is noise on the document and a
									// fact in the record. It is bounded precisely BECAUSE the
									// customer's copy has nowhere to disclose it - so it is
									// disclosed here.
									'rounding'   => (int) ( $data['rounding_adjustment_cents'] ?? 0 ),
								)
							),
							// Paket 4 (LGP-0418-001, LGP-5159-004): woraus dieser Beleg gebaut ist - ein Storno spiegelt es.
							'invoice_data'           => wp_json_encode( $data ),
							'delivery_status'        => 'not_sent',
						)
					);
				}
			);
		} catch ( \Throwable $e ) {
			if ( ! $e instanceof \RuntimeException ) {
				// F-E02: the PDF/A-3 layer, the font or the object store threw
				// something nobody named in advance. Same answer as F-E01.
				return self::technical_failure( $order, $e, $order_id, $order_number, $type );
			}
			// F-E04 (Befund A5-14): "Vorgang bricht folgenlos ab und wird IN
			// 30 s wiederholt (max. 3 Versuche)". Das ist ein Termin, kein
			// Schlaf - bis heute schlief der Vorgang eine Sekunde und hielt
			// dabei einen Web-Request offen, im schlimmsten Fall den der
			// Kundin. Nichts ist entstanden, keine Nummer verbraucht; der
			// naechste Lauf holt es nach.
			if ( RetryQueue::LOCK_OUTCOME === $e->getMessage() ) {
				// Paket 4 (LGP-0230-014): Nur eine Rechnung wiederholt sich von selbst. Ein Storno ist eine Handlung mit
				// Bildschirm davor - vorgemerkt wurde er trotzdem, der Lauf liess ihn liegen, und die Bestellung stand
				// fuer immer in der Liste „wird wiederholt“.
				$abstand = InvoicesRepo::TYPE_INVOICE === $type ? RetryQueue::schedule_issue( $order_id, $type, $original ) : null;
				$ausgang = array(
					'ok'      => false,
					// Paket 4 (Durchsicht, [836]): nur, wenn wirklich noch ein Versuch kommt - und wann.
					'retried' => null !== $abstand,
					// Befund A09-10: Der Ausgang muss beim Namen genannt
					// werden, sonst kann der Wiederholungslauf eine Sperre
					// nicht von einem gescheiterten Pruefen unterscheiden -
					// und laesst den Sperrzaehler in beiden Faellen stehen.
					'reason'  => RetryQueue::LOCK_OUTCOME,
				);
				if ( null !== $abstand ) {
					$ausgang['retry_in'] = $abstand;
				} elseif ( InvoicesRepo::TYPE_INVOICE === $type ) {
					// Die Leiter ist zu Ende: Was an der Bestellung steht, sagt auch die Antwort.
					$ausgang['blocked'] = RetryQueue::satz_am_ende();
				}
				return $ausgang;
			}
			if ( InvoicesRepo::DUPLICATE !== $e->getMessage()
				&& InvoicesRepo::NUMBER_COLLISION !== $e->getMessage() ) {
				return self::technical_failure( $order, $e, $order_id, $order_number, $type );
			}
			// BEFUND B-2: Welche der beiden Eindeutigkeiten abgelehnt hat,
			// entscheidet hier die Zeile - nicht der Fehlertext.
			//
			// Diese Lesung ist die verlaessliche: Die Transaktion ist mit dem
			// ROLLBACK zu Ende, also sieht sie, was wirklich festgeschrieben
			// ist. (Dieselbe Frage INNERHALB der Transaktion kann eine Zeile
			// uebersehen, die der Gewinner erst danach festgeschrieben hat -
			// deshalb ist `InvoicesRepo::outcome_for()` fuer den Namen im
			// Protokoll zustaendig und nicht fuer diese Entscheidung.
			$existing = InvoicesRepo::find_by_dedupe_key( $dedupe );
			if ( null !== $existing ) {
				// Ein zweiter Beleg zum selben Gegenstand. Die Nummer wurde
				// zurueckgerollt und die Wartestandsdateien entfernt; der
				// Aufrufer bekommt den Beleg, den es schon gibt.
				Log::info(
					'invoice_duplicate_ignored',
					'A second document for the same subject was refused by the unique key.',
					array(
						'order' => $order_id,
						'key'   => $dedupe,
					)
				);
				return array(
					'ok' => true,
					'id' => (int) $existing['id'],
				);
			}
			// Keine Zeile zum Dedupe-Schluessel: Abgelehnt hat die NUMMER.
			// Zaehlerzeile und Belegtabelle stehen auseinander - eine
			// Teilwiederherstellung aus der Sicherung, ein geklonter Shop auf
			// derselben Datenbank, eine von Hand angefasste Zaehlerzeile.
			//
			// Das ist F-E02 und nichts anderes: Die Transaktion ist
			// zurueckgerollt, es wurde keine Nummer verbraucht und nichts
			// versendet - der Satz stimmt hier woertlich. `ok = true` ohne Id
			// waere die einzige Antwort, die in KEINER Lage richtig ist.
			// Der Code ist der bestehende `invoice_number_rollback`: Genau das
			// ist geschehen - die gezogene Nummer wurde zurueckgegeben, weil
			// das Dokument nicht zustande kam. Ein eigener Code saehe im
			// Protokoll des Haendlers aus wie ein eigenes Ereignis; es ist aber
			// dasselbe, und fuer ihn aendert sich nichts: keine Nummer
			// verbraucht, nichts versendet. Die Ursache steht in der Meldung,
			// wo der Support sie liest. P-10-035: Hier stand als Grund die
			// gesperrte `.pot` - die Sperre ist seit P-10-020 ein Handgriff,
			// der Grund war also keiner mehr; dieser traegt.
			Log::error(
				'invoice_number_rollback',
				'The drawn invoice number already exists in saldofest_invoices: counter row and document table disagree.',
				array(
					'order' => $order_id,
					'key'   => $dedupe,
				)
			);
			return self::technical_failure( $order, $e, $order_id, $order_number, $type );
		}

		if ( null === $order ) {
			Log::info(
				'invoice_issued',
				'Cancellation issued for a deleted order.',
				array(
					'order' => $order_id,
					'id'    => $id,
				)
			);
			do_action( 'saldofest_invoice_issued', (int) $id );
			return array(
				'ok' => true,
				'id' => (int) $id,
			);
		}
		$order->delete_meta_data( self::befund_meta( $type ) );
		// Paket 4 (LGP-0230-013): Das Metafeld heisst „Rechnung“ - ein Storno ueberschrieb es mit seiner eigenen Kennung,
		// und wer es las, fand den Storno statt der Rechnung. Massgeblich ist `InvoicesRepo::in_force()`.
		if ( InvoicesRepo::TYPE_INVOICE === $type ) {
			$order->update_meta_data( '_saldofest_invoice_id', (string) $id );
		}
		// A5-17: Der Beleg ist ausgestellt und gueltig - und die sichtbare
		// Seite traegt nicht jedes Zeichen, das im XML steht. Das ist eine
		// Aussage ueber DIESE Rechnung, also haengt sie an der Bestellung,
		// nicht an einer Einstellung - und sie faehrt im selben Speichern
		// mit, statt einen zweiten Schreibvorgang in den Checkout zu legen.
		// Paket 4 (Zweig oberflaeche, Durchsicht): nur fuer die Rechnung - ein Storno schrieb den Hinweis der Rechnung neu,
		// mit seinen eigenen (gespiegelten) Zeichen, und hob damit einen schon gelesenen Hinweis wieder auf.
		if ( InvoicesRepo::TYPE_INVOICE === $type ) {
			CharacterNotice::record( $order, $unmappable, $transliterated );
		}
		$order->save();
		Log::info(
			'invoice_issued',
			'Invoice issued.',
			array(
				'order'    => $order->get_id(),
				'id'       => $id,
				'rounding' => (int) ( $data['rounding_adjustment_cents'] ?? 0 ),
			)
		);
		do_action( 'saldofest_invoice_issued', (int) $id );

		Delivery::send( (int) $id, $order );
		// K-4: on the attachment way Delivery::send() deliberately does not
		// mail - the WooCommerce customer mail is supposed to carry the
		// invoice moments from now. When it does not, nothing else ever
		// would have. The sweep looks again in a few minutes.
		$row = InvoicesRepo::find( (int) $id );
		if ( null !== $row && 'not_sent' === (string) $row['delivery_status'] ) {
			DeliverySweep::schedule();
		}

		return array(
			'ok' => true,
			'id' => (int) $id,
		);
	}

	/**
	 * Guard for the one difference between the checked document and the
	 * written one (Befund D-2, second half): validation runs with the
	 * previewed number, the file is rebuilt with the drawn one.
	 *
	 * @param string $written  Bytes that are about to be written.
	 * @param string $checked  Bytes that passed the runtime check.
	 * @param string $number   Drawn invoice number.
	 * @param string $previewd Previewed invoice number used during the check (the name keeps its old spelling).
	 *
	 * @throws \RuntimeException When anything but the number differs.
	 */
	private static function assert_only_the_number_changed( string $written, string $checked, string $number, string $previewd ): void {
		if ( $number !== $previewd ) {
			// This branch was dead while the drawn number always equalled the
			// preview. Since A5-4 it is reachable - a concurrent draw between
			// check and write - so it has to be exact rather than plausible:
			// substituting a string that occurs a different number of times in
			// the two documents would compare something nobody wrote.
			if ( substr_count( $written, $number ) !== substr_count( $checked, $previewd ) ) {
				throw new \RuntimeException( 'invoice_document_changed_after_check' );
			}
			$written = str_replace( $number, $previewd, $written );
		}
		if ( $written !== $checked ) {
			throw new \RuntimeException( 'invoice_document_changed_after_check' );
		}
	}

	/**
	 * Today's date in Europe/Berlin (5.9.5) - fixed, not the shop's own timezone setting: the date of a German
	 * invoice is the German date, and a shop set to UTC would otherwise date an invoice at 00:30 on the day before.
	 */
	private static function today(): string {
		return ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )->format( 'Y-m-d' );
	}

	/**
	 * F-E02 (Blaupause 6.1): the document could not be produced for a
	 * technical reason.
	 *
	 * Until Befund 6-10 the wording of F-E02 existed in the blueprint and
	 * nowhere else, and the code it describes was not handled at all: a
	 * throw from the PDF layer, the font or the object store left the
	 * request, and the merchant got WordPress' fatal-error page. The
	 * blueprint says what has to happen - "Wie F-E01: keine Nummer, kein
	 * Teilergebnis auf der Platte; Fehlerdetails ins Log, nicht in die UI" -
	 * and `Numbering::draw()` already guarantees the first half: the
	 * transaction rolls back and the staged files are removed.
	 *
	 * @param \WC_Order|null $order        The order, or null for a cancellation without one.
	 * @param \Throwable     $error        What was thrown.
	 * @param int            $order_id     Order id (for the log).
	 * @param string         $order_number Order number (for the sentence).
	 * @param string         $type         Belegart - der Befund eines Stornos steht unter eigenem Schluessel.
	 * @return array{ok: bool, findings: array<int, array{code: string, field: string, message: string}>}
	 */
	private static function technical_failure( ?\WC_Order $order, \Throwable $error, int $order_id, string $order_number, string $type = InvoicesRepo::TYPE_INVOICE ): array {
		// Paket 4 (LGP-6011-025): Die Zahl ist die Bestellnummer - der Satz nannte sie „Rechnung %s“, und der Haendler
		// suchte eine Rechnung, die es nicht gibt. LGP-0230-018: Eine bekannte Ursache bekommt ihren Satz und ihren
		// Handgriff (derselbe Rat wie beim Buchungsstapel); der allgemeine Satz bleibt fuer das Unbekannte.
		switch ( $error->getMessage() ) {
			case \Saldofest\Extf\Schreibfehler::VOLL:
				/* translators: %s: order number */
				$satz = __( 'Die Rechnung zu Bestellung %s konnte nicht gespeichert werden, weil auf dem Server kein Speicherplatz mehr frei ist. Es wurde keine Rechnungsnummer verbraucht und nichts versendet. Geben Sie Speicherplatz frei oder bitten Sie Ihren Hoster, das Kontingent zu erhöhen; danach wählen Sie „Erneut versuchen“.', 'saldofest' );
				break;
			case \Saldofest\Extf\Schreibfehler::UPLOADS:
			case 'uploads_dir_error':
				/* translators: %s: order number */
				$satz = __( 'Die Rechnung zu Bestellung %s konnte nicht gespeichert werden, weil das Uploads-Verzeichnis nicht beschreibbar ist. Es wurde keine Rechnungsnummer verbraucht und nichts versendet. Bitten Sie Ihren Hoster, Schreibrechte für wp-content/uploads zu prüfen; danach wählen Sie „Erneut versuchen“.', 'saldofest' );
				break;
			default:
				/* translators: %s: order number */
				$satz = __( 'Die Rechnung zu Bestellung %s konnte technisch nicht erzeugt werden. Es wurde keine Rechnungsnummer verbraucht und nichts versendet. Versuchen Sie es erneut — bleibt der Fehler bestehen, senden Sie uns bitte die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' );
		}
		$findings = array(
			array(
				'code'    => 'F-E02',
				'field'   => 'document',
				'message' => sprintf( $satz, $order_number ),
			),
		);
		if ( null !== $order ) {
			$order->update_meta_data( self::befund_meta( $type ), wp_json_encode( $findings ) );
			$order->save();
		}
		Log::error(
			'F-E02',
			get_class( $error ) . ': ' . $error->getMessage(),
			array( 'order' => $order_id )
		);
		return array(
			'ok'       => false,
			'findings' => $findings,
		);
	}
}
