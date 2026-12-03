<?php
/**
 * WooCommerce order -> neutral invoice data (Blaupause 5.9.5 mapping).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Extf\EuCountries;
use Saldofest\Extf\Leistungsart;
use Saldofest\Extf\TextRules;
use Saldofest\Extf\PaymentGateways;
use Saldofest\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts everything the pure CII layer needs from a WC_Order plus the
 * invoice settings. Amounts are taken from WooCommerce and never
 * recalculated (Grundsatz 5.3); the runtime checks decide afterwards
 * whether they are consistent.
 *
 * The class has two halves, and the seam matters (Befund A5-5): `snapshot()`
 * is the only part that knows WooCommerce, `from_snapshot()` is pure and
 * carries every rule. Before that split the whole mapping needed a live
 * WordPress, so not one of the fourteen e-invoice fixtures could reach it -
 * they all begin at the neutral data this class PRODUCES. A rounding defect
 * that made ordinary orders unbillable therefore sat in the one stretch of
 * the e-invoice path that no test could see.
 */
final class OrderInvoiceData {

	// Paket 4 (LGP-0295-003, [833]): seit 2025 eine Steuerbefreiung (§ 19 Abs. 1 UStG, § 34a Satz 1 Nr. 5 UStDV) -
	// „wird keine Umsatzsteuer berechnet“ beschrieb die bis 2024 geltende Nichterhebung.
	public const SMALL_BUSINESS_SENTENCE = 'Steuerfreie Kleinunternehmerleistung gemäß § 19 Abs. 1 UStG.';

	/**
	 * Die Angabe fuer Ist-Versteuerer, Pflicht ab dem 01.01.2028 (Paket 4, LGP-4103-002).
	 *
	 * § 14 Abs. 4 Satz 1 Nr. 6a UStG i. d. F. des JStG 2024 (Art. 27, BGBl. 2024 I Nr. 387): Wer nach vereinnahmten
	 * Entgelten versteuert (§ 20 UStG), nennt das auf der Rechnung - der Kunde zieht seine Vorsteuer dann erst mit der
	 * Zahlung (§ 15 Abs. 1 Satz 1 Nr. 1 UStG n. F.). Ein fester deutscher Wortlaut wie der Kleinunternehmersatz: Er ist
	 * eine Pflichtangabe, keine Oberflaeche. Das Wort „Istversteuerung“ steht darin woertlich.
	 */
	public const IST_SENTENCE = 'Istversteuerung: Die Umsatzsteuer wird nach vereinnahmten Entgelten berechnet (§ 20 UStG).';

	/**
	 * Der zweite Vermerk jeder Stornorechnung: Die Rechnungsart 381 traegt die Umkehr, die Betraege stehen positiv, und
	 * der Leser erfaehrt, was sie tun (Blaupause 5.9.6, DECISIONS 42).
	 *
	 * Paket 4 ([833], LGP-0330-020): Jeder Text, der IN den Beleg geht - Vermerke, Zahlungssatz, Rabattgrund -, ist
	 * deutsch und geht nicht durch die Uebersetzung, wie die Beschriftungen des Blatts ([724]). Bis hierher lief er durch
	 * `__()`: Ein Storno, den ein Verwalter mit englischer Oberflaeche ausloeste, haette deutsche Pflichtbeschriftungen
	 * und englische Vermerke getragen, und dieselbe Rechnungsart je nach Ausloeser zwei Sprachen.
	 */
	public const STORNO_WIRKUNG = 'Die hier ausgewiesenen Beträge mindern den Betrag der genannten Rechnung in voller Höhe.';

	/**
	 * Der erste Vermerk jeder Stornorechnung (Paket 4, [833]: deutsch wie der Beleg).
	 *
	 * @param string $nummer Nummer der aufgehobenen Rechnung.
	 * @param string $datum  Ihr Datum, `Y-m-d`.
	 */
	public static function storno_vermerk( string $nummer, string $datum ): string {
		return sprintf( 'Storno zu Rechnung %1$s vom %2$s', $nummer, \Saldofest\Format::date_de( $datum ) );
	}

	/** Ab diesem Rechnungsdatum steht die Angabe auf der Rechnung. */
	public const IST_AB        = '2028-01-01';
	public const REASON_IGL    = 'Innergemeinschaftliche Lieferung, Art. 138 MwStSystRL';
	public const REASON_EXPORT = 'Steuerfreie Ausfuhrlieferung';

	/** Paket 4 (LGP-0295-001): eine Leistung ins Drittland - der Ort liegt im Ausland (§ 3a UStG), BT-120 zu O. */
	public const REASON_NOT_SUBJECT    = 'Nicht im Inland steuerbare Leistung (Leistungsort im Ausland)';
	public const REASON_REVERSE_CHARGE = 'Steuerschuldnerschaft des Leistungsempfängers, Art. 196 MwStSystRL';
	// Paket 4 (LGP-5055-005, [833]): der Satz, den § 14a Abs. 6 UStG fuer Gebrauchtgegenstaende verlangt.
	public const REASON_MARGIN = 'Gebrauchtgegenstände/Sonderregelung';
	// Paket 4 (LGP-0302-001, [833]): § 13b im Inland - der Satz aus § 14a Abs. 5 UStG.
	public const REASON_REVERSE_CHARGE_INLAND = 'Steuerschuldnerschaft des Leistungsempfängers';
	/** BT-121 der Differenzbesteuerung (frozen list: „Only use with VAT category code E“). */
	public const CODE_MARGIN = 'VATEX-EU-F';

	/**
	 * Zahlarten, bei denen die Kundin erst nach der Rechnung zahlt (Paket 4, LGP-1010-005, LGP-2395-001, LGP-0230-017):
	 * Nachnahme, Scheck, Kauf auf Rechnung (Germanized, German Market, PayPal „Rechnungskauf“).
	 */
	public const OFFENE_ZAHLARTEN = array( 'cod', 'cheque', 'invoice', 'german_market_purchase_on_account', 'ppcp-pay-upon-invoice-gateway' );

	/**
	 * Ob die Kundin mit dieser Zahlart erst nach der Rechnung zahlt (`OFFENE_ZAHLARTEN`) - eine Frage fuer Ausloeser,
	 * Ausstellung und Zahlstand (Paket 4, [833] 18).
	 *
	 * @param string $zahlart Kennung der Zahlart.
	 */
	public static function zahlt_nach_der_rechnung( string $zahlart ): bool {
		$kennung = strtolower( trim( $zahlart ) );
		$offen   = in_array( $kennung, self::OFFENE_ZAHLARTEN, true );
		// Die Liste war fest. Jede andere Rechnungskauf-Zahlart endete
		// „In Wartestellung“ in F-E07, auch von Hand, und auf „In Bearbeitung“ trug ihre unbezahlte Rechnung „Zahlung
		// erfolgte“ und Zahlbetrag 0. Weitere nennt der Haendler in den Rechnungsangaben; der Filter entscheidet zuletzt.
		if ( ! $offen && '' !== $kennung && function_exists( 'get_option' ) ) {
			$offen = in_array( $kennung, InvoiceSettings::offene_zahlarten( (array) ( InvoiceSettings::all()['format']['offene_zahlarten'] ?? array() ) ), true );
		}
		if ( function_exists( 'apply_filters' ) ) {
			$offen = (bool) apply_filters( 'saldofest_zahlt_nach_der_rechnung', $offen, $kennung );
		}
		return $offen;
	}

	/**
	 * Kauf auf Rechnung, bei dem der Kunde an den Haendler ueberweist (Paket 4, LGP-0267-003). PayPals „Rechnungskauf“
	 * gehoert nicht dazu - dort zahlt der Kunde an den Zahlungsdienst (68).
	 */
	public const KAUF_AUF_RECHNUNG = array( 'invoice', 'german_market_purchase_on_account' );

	/**
	 * Die Zahlungsmittel (BT-81, UNTDID 4461), die Saldofest schreibt - und die der Filter `saldofest_zahlungsmittel`
	 * waehlen darf (`fixtures/einvoice/payment-means-codes.txt`).
	 */
	public const ZAHLUNGSMITTEL = array( '1', '10', '20', '58', '68' );

	/**
	 * BT-121 exemption reason codes from the frozen code list
	 * (fixtures/einvoice/provenance/ZugferdVATExemptionReasonCode.php). The
	 * rules accept the reason as text OR as code; Saldofest emits both,
	 * because the code is the machine-readable half.
	 */
	public const CODE_IGL    = 'VATEX-EU-IC';
	public const CODE_EXPORT = 'VATEX-EU-G';

	/** Paket 4 (LGP-0295-001): „Not subject to VAT“ (BT-121 zu O). */
	public const CODE_NOT_SUBJECT    = 'VATEX-EU-O';
	public const CODE_REVERSE_CHARGE = 'VATEX-EU-AE';

	/**
	 * Ein Steuersatz auf vier Nachkommastellen — über die geteilte Regel
	 * (Befund A22b-01, R3-04).
	 *
	 * Bis zum 14.09.2026 stand hier dreimal `round( $v, 4 )`. Das ist
	 * dieselbe Stelle, die R3-04 im DATEV-Schreiber behoben hat, eine Datei
	 * weiter: Auch `round()` mit zwei Argumenten hat auf PHP 8.4 das
	 * Vorrunden verloren, und dieser Wert wandert — er wählt die
	 * Steuerkategorie, er gruppiert die USt-Aufschlüsselung (BG-23) und er
	 * steht als BT-119 in der E-Rechnung.
	 *
	 * Der Weg über die geteilte Regel ist auf 8.1 bitgleich zum bisherigen
	 * `round( $v, 4 )` — an dem, was heute ausgeliefert wird, ändert sich
	 * nichts — und auf 8.4 liefert er genau diese 8.1-Antwort zurück.
	 *
	 * @param float $rate Steuersatz in Prozent.
	 */
	private static function rate4( float $rate ): float {
		return (float) ( TextRules::round_half_away_from_zero( $rate * 10000 ) / 10000 );
	}


	/**
	 * Build the neutral data array for an order.
	 *
	 * @param \WC_Order            $order      The order.
	 * @param array<string, mixed> $settings   InvoiceSettings::all().
	 * @param string               $number     Invoice number ('' before the draw, 'MUSTER' for samples).
	 * @param string               $type_code  '380' invoice, '381' cancellation.
	 * @param string               $issue_date Issue date YYYY-MM-DD (Europe/Berlin).
	 * @return array<string, mixed> CiiBuilder input schema.
	 */
	public static function from_order( \WC_Order $order, array $settings, string $number, string $type_code, string $issue_date ): array {
		return self::from_snapshot( self::snapshot( $order ), $settings, $number, $type_code, $issue_date );
	}

	/**
	 * The WordPress half: everything the mapping reads off a WC_Order, and
	 * nothing else. Amounts stay the decimal strings WooCommerce stored - the
	 * rounding to cents is a rule and belongs in the pure half, where a
	 * fixture can reach it.
	 *
	 * Shape and naming follow the sibling this repo already has for the
	 * booking side, `Export\OrderSnapshots::order_snapshot()`.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, mixed>
	 */
	public static function snapshot( \WC_Order $order ): array {
		// Tax rate lookup: Woo tax items know rate id -> percent.
		$rate_by_id = array();
		foreach ( $order->get_taxes() as $tax_item ) {
			$rate_by_id[ (int) $tax_item->get_rate_id() ] = self::rate4( (float) $tax_item->get_rate_percent() );
		}
		// Paket 4 (LGP-0295-007): was vor der Ausstellung erstattet wurde, steht nicht auf der Rechnung.
		$erstattet = self::erstattet( $order, $rate_by_id );

		$positions = array();
		/**
		 * Befund P-8-013: `get_items()` ist als `WC_Order_Item[]` erklaert -
		 * die Basisklasse, die `get_total()` und `get_taxes()` nicht fuehrt.
		 * Was der Filter in der Klammer holt, ist enger als das, und diese
		 * Zeile sagt es: Wer die Klammer aendert, aendert sie hier mit.
		 *
		 * @var \WC_Order_Item_Product $item
		 */
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;

			/*
			 * BEFUND B-10: DIE POSITIONSZEILE WAR AERMER ALS DIE BESTELLTABELLE
			 * IN DERSELBEN MAIL.
			 *
			 * Uebernommen wurden Name, Menge, Betrag und Steuersatz - **nicht**
			 * die Variantenangaben (Groesse, Farbe; in WooCommerce
			 * Positions-Meta) und **nicht** die Artikelnummer. Die
			 * WooCommerce-Bestellbestaetigung, an der die Rechnung als Anhang
			 * haengt, zeigt die Variante. Die Rechnung im Anhang zeigte sie
			 * nicht.
			 *
			 * Was das kostet: § 14 Abs. 4 Nr. 5 UStG verlangt die
			 * handelsuebliche Bezeichnung; „T-Shirt" fuer „T-Shirt, Gr. L,
			 * blau" ist grenzwertig. Und beim Umtausch kann der Kunde mit
			 * dieser Rechnung nicht belegen, welche Groesse er gekauft hat.
			 *
			 * `get_formatted_meta_data()` ist die Liste, die WooCommerce selbst
			 * anzeigt: ohne die technischen Schluessel mit fuehrendem `_`, mit
			 * den Beschriftungen, die der Haendler vergeben hat.
			 */
			// Befund P-8-013: Hier stand dieselbe `instanceof`-Frage ein
			// zweites Mal - und sie schuetzte nichts:
			// `get_formatted_meta_data()` steht auf `WC_Order_Item` selbst,
			// nicht erst auf der Positionsklasse. Eine Vorsicht, die nie
			// zugreifen kann, liest sich wie eine, die es tut.
			$meta = array();
			foreach ( $item->get_formatted_meta_data() as $entry ) {
				$label = self::text( $entry->display_key ?? '' );
				$value = self::text( $entry->display_value ?? '' );
				if ( '' !== $label && '' !== $value ) {
					$meta[] = array(
						'label' => $label,
						'value' => $value,
					);
				}
			}
			$menge   = (float) $item->get_quantity();
			$betrag  = Money::decimal( $item->get_total() );
			$zurueck = $erstattet['je_position'][ (int) $item->get_id() ] ?? null;
			if ( null !== $zurueck ) {
				// Paket 4 (LGP-0295-007): erstattete Menge und erstatteter Betrag kommen von der Position herunter - die
				// Rechnung nennt, was geliefert und bezahlt ist (§ 14 Abs. 4 Satz 1 Nr. 5, 7, 8 UStG).
				$menge += (float) $zurueck['menge'];
				$cents  = Money::to_cents( $item->get_total() ) + (int) $zurueck['netto'];
				$betrag = number_format( $cents / 100, 2, '.', '' );
				if ( $menge <= 0.0 && $cents <= 0 ) {
					continue;
				}
			}
			$positions[] = array(
				'name'      => self::text( $item->get_name() ),
				'quantity'  => $menge,
				'total'     => $betrag,
				'rate'      => self::item_rate( $item, $rate_by_id ),
				// A missing product is not a service: the EU B2B letter falls
				// back to goods, exactly as the previous inline check did. The
				// rule lives in `Extf\Leistungsart` since LGP-0295-001 - the
				// booking asks the same question (`OrderSnapshots`).
				// Paket 4 (LGP-7030-002): nach dem Vermerk an der Position, wie die Buchung ([824]) - nicht nach dem Produkt
				// von heute. Wurde ein Download spaeter zur Ware (oder umgekehrt), buchte der Stapel das eine und die
				// Rechnung schrieb das andere.
				'service'   => Leistungsart::der_position( (string) $item->get_meta( Leistungsart::VERMERK ), $product ),
				'sku'       => $product instanceof \WC_Product ? self::text( $product->get_sku() ) : '',
				// Paket 4 (LGP-1008-011): die Einheit, in der die Menge zaehlt - am Produkt gefuehrt, sonst C62.
				'einheit'   => Mengeneinheit::der_position( $item, $product ),
				'meta'      => $meta,
				// Paket 4 (LGP-6007-032, LGP-5055-005, LGP-2005-001): woran die Rechnung die Lage eines Nullsatzes erkennt -
				// die Steuerklasse (Einstellung `format.nullsatz`), das Kennzeichen der Differenzbesteuerung (Germanized,
				// wie `Checks\Shopfakten::differenzbesteuert()`) und die Art eines Gutscheins (`Extf\Gutschein`, [801]).
				'tax_class' => (string) $item->get_tax_class(),
				'differenz' => self::differenzbesteuert( $product ),
				'gutschein' => \Saldofest\Extf\Gutschein::art_des_produkts( $product ),
				// Paket 4 (LGP-0409-006): was die Zeile die Kundin gekostet hat, inklusive Steuer, in Cent - nur ohne Erstattung vor der
				// Ausstellung; dann fehlt die Steuer der erstatteten Menge, und ein falscher Bruttobetrag ist schlechter als keiner.
				'brutto'    => null === $zurueck ? Money::to_cents( $item->get_total() ) + Money::to_cents( $item->get_total_tax() ) : null,
			);
		}

		$shipping_rate  = 0.0;
		$shipping_parts = array();
		/**
		 * Befund P-8-013, Versandseite.
		 *
		 * Paket 4 (LGP-1010-004, LGP-5055-004): Versand, den der Shop anteilig zu mehreren Saetzen besteuert, steht je
		 * Satz mit seinem Anteil auf der Rechnung - wie in der Buchung. `shipping_rate` (der hoechste Satz) bleibt fuer
		 * Momentaufnahmen ohne Anteile.
		 *
		 * @var \WC_Order_Item_Shipping $item
		 */
		foreach ( $order->get_items( 'shipping' ) as $item ) {
			$shipping_rate          = max( $shipping_rate, self::item_rate( $item, $rate_by_id ) );
			list( $steuer, $netto ) = self::nach_erstattung( $item, $erstattet );
			foreach ( self::anteile( $steuer, $rate_by_id, $netto, false ) as $anteil ) {
				$key                    = number_format( $anteil['rate'], 4, '.', '' );
				$shipping_parts[ $key ] = array(
					'cents' => ( $shipping_parts[ $key ]['cents'] ?? 0 ) + $anteil['cents'],
					'rate'  => $anteil['rate'],
				);
			}
		}

		$fees = array();
		/**
		 * Befund P-8-013, Gebuehrenseite.
		 *
		 * Paket 4 (LGP-0223-013): je Gebuehr ihre Anteile je Satz - eine negative Gebuehr ueber einen gemischten Korb ist
		 * ein Nachlass zu jedem Satz, nicht einer zum ersten.
		 *
		 * @var \WC_Order_Item_Fee $item
		 */
		foreach ( $order->get_items( 'fee' ) as $item ) {
			list( $steuer, $netto ) = self::nach_erstattung( $item, $erstattet );
			$fees[]                 = array(
				'name'  => self::text( $item->get_name() ),
				'total' => $netto,
				'rate'  => self::item_rate( $item, $rate_by_id ),
				'parts' => self::anteile( $steuer, $rate_by_id, $netto, true ),
			);
		}

		$taxes = array();
		foreach ( $order->get_taxes() as $tax_item ) {
			$taxes[] = array(
				'rate'               => self::rate4( (float) $tax_item->get_rate_percent() ),
				'tax_total'          => Money::decimal( $tax_item->get_tax_total() ),
				'shipping_tax_total' => (string) $tax_item->get_shipping_tax_total(),
				// Die vor der Ausstellung erstattete Steuer dieses Satzes, in Cent.
				'refunded_cents'     => (int) ( $erstattet['steuer_je_satz'][ (int) $tax_item->get_rate_id() ] ?? 0 ),
				// Wessen Steuer der Satz ist - wie die Buchung es liest; '' wenn es nicht sicher feststeht.
				'land'               => \Saldofest\Export\OrderSnapshots::steuerland( $tax_item ),
			);
		}

		$paid    = $order->get_date_paid();
		$created = $order->get_date_created();

		return array(
			'status'               => (string) $order->get_status(),
			// Befund B-11e: Welche Gutscheine auf die Bestellung gewirkt
			// haben. WooCommerce rechnet den Rabatt in die Zeilensummen
			// hinein; auf der Rechnung war er damit unsichtbar, und der Kunde
			// fragt „wo ist mein 10-%-Gutschein?".
			'coupons'              => array_map( array( self::class, 'text' ), (array) $order->get_coupon_codes() ),
			'currency'             => (string) $order->get_currency(),
			// Paket 4 (LGP-0409-006): Zeigt der Shop Bruttopreise, nennt das Blatt je Position auch den Preis inkl. USt.
			'preise_brutto'        => (bool) $order->get_prices_include_tax(),
			'order_number'         => (string) $order->get_order_number(),
			// Paket 4 (LGP-0295-007): der Zahlbetrag ist, was nach den Erstattungen bleibt.
			'total'                => 0.0 === (float) $order->get_total_refunded()
				? Money::decimal( $order->get_total() )
				: number_format( ( Money::to_cents( $order->get_total() ) - Money::to_cents( $order->get_total_refunded() ) ) / 100, 2, '.', '' ),
			'total_refunded'       => Money::decimal( $order->get_total_refunded() ),
			'erstattungen'         => $erstattet['betraege'],
			'erstattung_ohne_satz' => $erstattet['ohne_aufteilung'],
			'positions'            => $positions,
			'shipping_total'       => Money::decimal( $order->get_shipping_total() ),
			'shipping_rate'        => $shipping_rate,
			'shipping_parts'       => array_values( $shipping_parts ),
			'fees'                 => $fees,
			'taxes'                => $taxes,
			// Paket 4 (LGP-2380-002): das Steuergebiet, nach derselben Regel wie die Buchung.
			'steuergebiet'         => \Saldofest\Export\OrderSnapshots::steuergebiet(
				$order,
				Leistungsart::nur_leistungen( array_map( static fn( array $p ): bool => true === $p['service'], $positions ) )
			),
			'buyer_vat_id'         => self::buyer_vat_id( $order ),
			'buyer_reference'      => self::text( self::kaeuferreferenz( $order ) ),
			'billing'              => array(
				'company'        => self::text( $order->get_billing_company() ),
				'first_name'     => self::text( $order->get_billing_first_name() ),
				'last_name'      => self::text( $order->get_billing_last_name() ),
				'address_1'      => self::text( $order->get_billing_address_1() ),
				'address_2'      => self::text( $order->get_billing_address_2() ),
				'postcode'       => self::text( $order->get_billing_postcode() ),
				'city'           => self::text( $order->get_billing_city() ),
				'country'        => self::text( $order->get_billing_country() ),
				// Paket 4 (LGP-0427-004): Bundesstaat, Provinz, Region - mit Namen, wie WooCommerce ihn fuehrt.
				'state'          => self::region( $order->get_billing_country(), $order->get_billing_state() ),
				'email'          => self::text( $order->get_billing_email() ),
				// Paket 4 (Zweig kundentuer, Durchsicht): die eigene Adresse fuer Rechnungen, wenn der Kaeufer eine nennt.
				'rechnung_email' => self::text( (string) $order->get_meta( Triggers::RECHNUNGS_EMAIL ) ),
			),
			'shipping'             => array(
				'company'    => self::text( $order->get_shipping_company() ),
				'first_name' => self::text( $order->get_shipping_first_name() ),
				'last_name'  => self::text( $order->get_shipping_last_name() ),
				'address_1'  => self::text( $order->get_shipping_address_1() ),
				'address_2'  => self::text( $order->get_shipping_address_2() ),
				'postcode'   => self::text( $order->get_shipping_postcode() ),
				'city'       => self::text( $order->get_shipping_city() ),
				'country'    => self::text( $order->get_shipping_country() ),
				'state'      => self::region( $order->get_shipping_country(), $order->get_shipping_state() ),
			),
			'payment_method'       => (string) $order->get_payment_method(),
			'payment_title'        => self::text( $order->get_payment_method_title() ),
			'date_paid'            => self::berlin_day( $paid ),
			'date_created'         => self::berlin_day( $created ),
			// Paket 4 (LGP-0418-018, LGP-4107-001): der Tag des Abschlusses - beim Ausloeser „bei Abschluss“ der Tag der
			// Lieferung.
			'date_completed'       => self::berlin_day( $order->get_date_completed() ),
			// Paket 4 (LGP-1010-005, LGP-5150-007, LGP-2395-001): ob der Betrag bei der Ausstellung schon bezahlt ist.
			// WooCommerce setzt `date_paid` auch fuer Nachnahme und Kauf auf Rechnung, sobald der Status „bezahlt“ heisst -
			// diese Zahlarten zahlen trotzdem erst spaeter.
			'zahlstand'            => null !== $paid && ! self::zahlt_nach_der_rechnung( (string) $order->get_payment_method() ) ? 'bezahlt' : 'offen',
			// Ob eine Geschenkkarte einen Teil bezahlt hat - dieselbe Erkennung wie in der Buchung.
			'karte_eingeloest'     => \Saldofest\Export\OrderSnapshots::karte_eingeloest( $order ),
		);
	}

	/**
	 * A WooCommerce timestamp as a Berlin calendar day (Befund A5-13).
	 *
	 * BT-2, the invoice date, has always been Berlin: `Issuer::today()`
	 * builds it in `Europe/Berlin`, and so does every counting rule of the
	 * product (4.9, Zaehlweise-Absatz). BT-72, the delivery date, came from
	 * `date_i18n()` - the SHOP's timezone. Two clocks, one document.
	 *
	 * On a UTC shop a payment at 00:30 Berlin time is still yesterday, and
	 * on a shop east of Berlin it is already tomorrow: there the delivery
	 * date lands AFTER the invoice date, which cannot be. Nothing held the
	 * two against each other - `RuntimeChecks` only asked whether the field
	 * was non-empty.
	 *
	 * The conversion goes through the epoch, never through the object's own
	 * zone: `WC_DateTime` is mutable, and moving the order's date object
	 * would change what the rest of the request sees.
	 *
	 * @param \WC_DateTime|null $at Order timestamp.
	 * @return string|null YYYY-MM-DD in Europe/Berlin, or null.
	 */
	public static function berlin_day( $at ): ?string {
		if ( null === $at ) {
			return null;
		}
		return ( new \DateTimeImmutable( '@' . $at->getTimestamp() ) )
			->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) )
			->format( 'Y-m-d' );
	}

	/**
	 * The pure half: neutral order snapshot -> neutral invoice data. Knows no
	 * WordPress, so a fixture can drive it.
	 *
	 * @param array<string, mixed> $order      Snapshot from snapshot().
	 * @param array<string, mixed> $settings   InvoiceSettings::all().
	 * @param string               $number     Invoice number.
	 * @param string               $type_code  '380' invoice, '381' cancellation.
	 * @param string               $issue_date Issue date YYYY-MM-DD.
	 * @return array<string, mixed> CiiBuilder input schema.
	 */
	public static function from_snapshot( array $order, array $settings, string $number, string $type_code, string $issue_date ): array {
		$issuer = self::kennungen_gepresst( (array) $settings['issuer'] );
		// Paket 4 (LGP-1007-015, LGP-7030-014): Kleinunternehmer am Tag der Leistung, nicht nach dem Schalter von heute -
		// dieselbe Regel, nach der die Buchung fragt (`Checklist::kleinunternehmer_am()`, [805]). Durchsicht Paket 4: am
		// Tag, den die Rechnung als Leistungsdatum nennt - hier stand das Zahlungsdatum, und beim Ausloeser „bei Abschluss“
		// nannte die Rechnung den Abschluss als Leistung und rechnete mit der Regelung vom Tag der Zahlung.
		$leistungstag   = self::leistungstag( $order, $settings, $issue_date );
		$small_business = \Saldofest\Checks\Checklist::kleinunternehmer_am( $leistungstag, $issuer );
		$leitweg        = trim( (string) ( $order['buyer_reference'] ?? '' ) );
		// Paket 4 (LGP-0416-020): in der Form, die BR-CO-09 prueft - „de 123.456.789“ von der Kasse wird DE123456789.
		$buyer_vat = null !== ( $order['buyer_vat_id'] ?? null ) ? self::kennung( (string) $order['buyer_vat_id'] ) : null;
		$billing   = (array) ( $order['billing'] ?? array() );
		$shipping  = (array) ( $order['shipping'] ?? array() );
		// Paket 4 (LGP-2380-002, LGP-7030-014): das Steuergebiet wie in der Buchung - Kanaren, Helgoland, Buesingen,
		// Nordirland und Monaco entscheiden sich nicht am Laenderkuerzel. Aeltere Momentaufnahmen kennen nur das Land.
		$country = strtoupper(
			isset( $order['steuergebiet'] ) && '' !== (string) $order['steuergebiet']
				? (string) $order['steuergebiet']
				: ( '' !== (string) ( $shipping['country'] ?? '' ) ? (string) $shipping['country'] : (string) ( $billing['country'] ?? '' ) )
		);

		// Tax-free EU B2B turnover: goods are an intra-community supply (K), services put the tax on the buyer (AE,
		// § 3a Abs. 2 UStG / Art. 196 MwStSystRL). Paket 4 (LGP-0230-004, loest [44] ab): in der Einstellung „auto“ je
		// Position nach ihrer Art - ein Korb aus Ware und Download ist beides, und EN 16931 fuehrt jede Kategorie in
		// einer eigenen Gruppe. Versand und Gebuehren folgen als Nebenleistung der Bestellung.
		$eu_zero_category = self::eu_zero_category( $order, $settings );
		$eu_zero_je_art   = 'auto' === (string) ( $settings['format']['eu_b2b_zero_rate'] ?? 'auto' );
		// Paket 4 (LGP-0295-001): ins Drittland nur Leistungen - dann nicht steuerbar (O), wie im Stapel. Ein gemischter
		// Korb bleibt auf der Rechnung ganz Ausfuhr (G): EN 16931 laesst O mit keiner anderen Kategorie zu (BR-O-11 bis
		// -14). Der Stapel trennt ihn seit LGP-0400-001 (Ware Kz 43, Leistung Kz 45) - die Rechnung kann es nicht, ohne
		// abgelehnt zu werden ([837]).
		$drittland_leistung = EuCountries::is_third_country( $country )
			&& \Saldofest\Extf\Leistungsart::nur_leistungen(
				array_map( static fn( $p ): bool => true === ( ( (array) $p )['service'] ?? false ), array_values( (array) ( $order['positions'] ?? array() ) ) )
			);

		$taxes      = array();
		$allowances = array();
		// Cent amounts first, position entries afterwards. The rounding
		// reconciliation below has to move a line net BEFORE the unit price
		// is derived from it (Befund A5-5).
		$raw = array();

		// Product positions (line discounts are inside the totals, 5.9.5).
		$gutscheine = array();
		foreach ( (array) ( $order['positions'] ?? array() ) as $item ) {
			// Paket 4 (LGP-2005-001, [801]): Ein verkaufter Mehrzweck-Gutschein ohne Steuer ist kein Umsatz und keine
			// Position dieser Rechnung - EN 16931 kennt fuer „nicht steuerbar“ nur eine Kategorie (O), die sich mit keiner
			// anderen mischen laesst (BR-O-11). Er steht als Hinweis auf dem Beleg; der Zahlbetrag ist der der Waren.
			if ( \Saldofest\Extf\Gutschein::MEHRZWECK === ( $item['gutschein'] ?? null ) && 0.0 === (float) $item['rate'] ) {
				$gutscheine[] = array(
					'name'  => (string) $item['name'],
					'cents' => Money::to_cents( $item['total'] ),
				);
				continue;
			}
			$raw[] = array(
				// Befund B-10: die handelsuebliche Bezeichnung, nicht nur der
				// Produktname. Aeltere Momentaufnahmen tragen weder `meta`
				// noch `sku`; dort bleibt der Name der Name.
				'name'     => self::item_label( (array) $item ),
				'quantity' => (float) $item['quantity'],
				'cents'    => Money::to_cents( $item['total'] ),
				'rate'     => (float) $item['rate'],
				// Paket 4 (LGP-0230-004): K oder AE nach der Art dieser Position.
				'eu_zero'  => $eu_zero_je_art ? ( true === ( $item['service'] ?? false ) ? 'AE' : 'K' ) : $eu_zero_category,
				// Paket 4 (LGP-6007-032, LGP-5055-005): wofuer ein Nullsatz im Inland steht.
				'lage'     => self::lage( (array) $item, $settings ),
				// Paket 4 (LGP-0229-020, Zweig tor): Artikelnummer (BT-155) und Merkmale (BG-32) als eigene Felder.
				'sku'      => trim( (string) ( $item['sku'] ?? '' ) ),
				'einheit'  => (string) ( $item['einheit'] ?? '' ),
				'brutto'   => true === ( $order['preise_brutto'] ?? false ) && null !== ( $item['brutto'] ?? null ) ? (int) $item['brutto'] : null,
				'merkmale' => array_values(
					array_map(
						static fn( array $m ): array => array(
							'name'  => (string) ( $m['label'] ?? '' ),
							'value' => (string) ( $m['value'] ?? '' ),
						),
						array_filter( (array) ( $item['meta'] ?? array() ), 'is_array' )
					)
				),
			);
		}
		// Eine Position zu 0,00 € ohne Steuerdaten (eine Gratisbeigabe) hat keinen Satz zu
		// sagen. Sie bildete bisher eine eigene Gruppe nach dem Land - in einer Bestellung ins EU-Ausland die Kategorie K,
		// die eine USt-IdNr. verlangt, und die ganze Rechnung wurde verweigert. Sie steht jetzt beim Satz der Bestellung.
		$saetze = array();
		foreach ( $raw as $entry ) {
			if ( (float) $entry['rate'] > 0.0 ) {
				$schluessel            = \Saldofest\Checks\FieldRules::rate_key( (float) $entry['rate'] );
				$saetze[ $schluessel ] = ( $saetze[ $schluessel ] ?? 0 ) + abs( (int) $entry['cents'] );
			}
		}
		if ( array() !== $saetze ) {
			arsort( $saetze );
			$haupt_satz = (float) array_key_first( $saetze );
			foreach ( $raw as $i => $entry ) {
				if ( 0 === (int) $entry['cents'] && 0.0 === (float) $entry['rate'] ) {
					$raw[ $i ]['rate'] = $haupt_satz;
				}
			}
		}
		// Paket 4 (Durchsicht, [836]): Versand, Gebuehren und Abschlaege zu 0 % folgen der Lage der Artikel zu 0 %.
		$neben_lage = self::nebenleistung_lage( $raw );

		/*
		 * Traegt die Ware Steuer, Versand oder Gebuehr aber keine, hat
		 * der Shop den Nebenposten anders behandelt als die Ware - und bei Satz 0 entschied bisher allein das Land: eine
		 * Spende an eine Privatkundin in Oesterreich wurde „innergemeinschaftliche Lieferung“ (K, Rechnung verweigert mit
		 * der Bitte um eine USt-IdNr., die es nicht gibt), in der Schweiz „Steuerfreie Ausfuhrlieferung“, im Inland „0 %“.
		 * Eine solche Gebuehr ist nicht Teil der Rechnung (unten, mit Notiz); Versand teilt als Nebenleistung das Schicksal
		 * der Ware (UStAE 3.10 Abs. 5) - ohne Steuer neben versteuerter Ware ist die Bestellung falsch besteuert, und die
		 * Laufzeitpruefung sagt das (`versand_ohne_steuer`) - auch im Inland. Dort stand der Versand
		 * bis hierher als eigene Gruppe „0 % USt.“ auf der Rechnung - ein Steuersatz, den das Gesetz fuer ihn nicht kennt;
		 * die Buchung nennt denselben Fall (G29).
		 */
		$ware_mit_steuer     = array() !== $saetze && ! $small_business;
		$ware_ganz_besteuert = $ware_mit_steuer && array() === array_filter( $raw, static fn( array $e ): bool => 0.0 === (float) $e['rate'] && 0 !== (int) $e['cents'] );
		$ohne_steuer         = array();
		$versand_ohne_steuer = 0;
		// Den unversteuerten Rest eines Nachlasses tragen die unversteuerte Ware und die
		// Mehrzweck-Gutscheine nach ihren Betraegen - wie in der Buchung (`OrderSnapshots::buckets_from()`).
		$unversteuerte_ware  = array_sum( array_map( static fn( array $e ): int => 0.0 === (float) $e['rate'] && (int) $e['cents'] > 0 ? (int) $e['cents'] : 0, $raw ) );
		$gutschein_summe     = array_sum( array_column( $gutscheine, 'cents' ) );
		$gutschein_minderung = 0;
		// Shipping as its own position named "Versandkosten" (5.9.5) - one per rate when the shop taxed it at several
		// (Paket 4, LGP-1010-004, LGP-5055-004). A snapshot without parts has one rate, the highest.
		$shipping_parts = isset( $order['shipping_parts'] )
			? (array) $order['shipping_parts']
			: array(
				array(
					'cents' => Money::to_cents( ( $order['shipping_total'] ?? '0' ) ),
					'rate'  => (float) ( $order['shipping_rate'] ?? 0.0 ),
				),
			);
		$shipping_parts = array_values( array_filter( $shipping_parts, static fn( array $anteil ): bool => 0 !== (int) $anteil['cents'] ) );
		foreach ( $shipping_parts as $anteil ) {
			if ( $ware_ganz_besteuert && 0.0 === (float) $anteil['rate'] && (int) $anteil['cents'] > 0 ) {
				$versand_ohne_steuer += (int) $anteil['cents'];
			}
			$raw[] = array(
				'name'     => self::mit_satz( 'Versandkosten', (float) $anteil['rate'], count( $shipping_parts ) > 1 ),
				'quantity' => 1.0,
				'cents'    => (int) $anteil['cents'],
				'rate'     => (float) $anteil['rate'],
				'lage'     => $neben_lage,
			);
		}
		// Fees: positive ones are positions, negative ones document-level
		// allowances (order-level vouchers per 5.9.5) - per rate, as the shop taxed them (Paket 4, LGP-0223-013).
		foreach ( (array) ( $order['fees'] ?? array() ) as $item ) {
			$parts = isset( $item['parts'] )
				? (array) $item['parts']
				: array(
					array(
						'cents' => Money::to_cents( $item['total'] ),
						'rate'  => (float) $item['rate'],
					),
				);
			// Paket 4 (LGP-1010-009): Eine Gebuehr ohne Namen ergab einen Abschlag ohne Grund (BR-33) oder ein leeres
			// Element (PEPPOL-EN16931-R008) - sie heisst dann, was sie ist.
			$fee_name = trim( (string) $item['name'] );
			$einziger = 1 === count( $parts ) ? (array) reset( $parts ) : null;
			if ( $ware_mit_steuer && null !== $einziger && 0.0 === (float) $einziger['rate'] && (int) $einziger['cents'] > 0 ) {
				$ohne_steuer[] = array(
					'name'  => '' !== $fee_name ? $fee_name : 'Gebühr',
					'cents' => (int) $einziger['cents'],
				);
				continue;
			}
			foreach ( $parts as $anteil ) {
				$fee_cents = (int) $anteil['cents'];
				$fee_rate  = (float) $anteil['rate'];
				$name      = self::mit_satz( '' !== $fee_name ? $fee_name : ( $fee_cents >= 0 ? 'Gebühr' : 'Nachlass' ), $fee_rate, count( $parts ) > 1 );
				if ( $fee_cents < 0 && true === ( $anteil['rest'] ?? false ) && $gutschein_summe > 0 ) {
					$auf_gutschein        = (int) \Saldofest\Extf\TextRules::round_half_away_from_zero( $fee_cents * $gutschein_summe / ( $gutschein_summe + $unversteuerte_ware ) );
					$gutschein_minderung -= $auf_gutschein;
					$fee_cents           -= $auf_gutschein;
					if ( 0 === $fee_cents ) {
						continue;
					}
				}
				if ( $fee_cents >= 0 ) {
					$raw[] = array(
						'name'     => $name,
						'quantity' => 1.0,
						'cents'    => $fee_cents,
						'rate'     => $fee_rate,
						'lage'     => $neben_lage,
					);
				} else {
					$category     = self::category( $fee_rate, $small_business, $country, $buyer_vat, $eu_zero_category, $neben_lage, $drittland_leistung );
					$allowances[] = array(
						'amount_cents' => -$fee_cents,
						'tax_category' => $category['category'],
						'tax_rate'     => $category['rate'],
						'reason'       => $name,
					);
				}
			}
		}

		// Paket 4 (LGP-0295-007): ein Betrag, der vor der Ausstellung ohne Positionen erstattet wurde, ist je Satz ein
		// Nachlass mit seinem Datum - die Steuer dazu kommt unten von der Steuer des Satzes herunter.
		foreach ( (array) ( $order['erstattungen'] ?? array() ) as $erstattung ) {
			foreach ( (array) $erstattung['teile'] as $teil ) {
				if ( (int) $teil['cents'] <= 0 ) {
					continue;
				}
				$category     = self::category( (float) $teil['rate'], $small_business, $country, $buyer_vat, $eu_zero_category, $neben_lage, $drittland_leistung );
				$allowances[] = array(
					'amount_cents' => (int) $teil['cents'],
					'tax_category' => $category['category'],
					'tax_rate'     => $category['rate'],
					'reason'       => sprintf( 'Erstattung vom %s', \Saldofest\Format::date_de( (string) $erstattung['datum'] ) ),
				);
			}
		}

		// Tax amounts come from Woo's own per-rate lines and are never
		// recalculated. The booking export does NOT write these figures
		// (LGP-2392-002, [811]): it books the gross per rate, and DATEV
		// computes the tax from it per line - the companion sheet lists the
		// difference per rate from 1,00 EUR (`Export\SteuerJeSatz`).
		$tax_by_rate = array();
		// Paket 3 (LGP-0256-002, [829]): wie viele Steuerwerte hier in Cent umgerechnet werden - je Steuerzeile zwei
		// (Steuer und Versandsteuer). Die Rundungsschranke zaehlte je Satz einen.
		$tax_values = 0;
		foreach ( (array) ( $order['taxes'] ?? array() ) as $tax_item ) {
			$rate                = self::rate4( (float) $tax_item['rate'] );
			$key                 = number_format( $rate, 4, '.', '' );
			$tax_by_rate[ $key ] = ( $tax_by_rate[ $key ] ?? 0 )
				+ Money::to_cents( $tax_item['tax_total'] )
				+ Money::to_cents( $tax_item['shipping_tax_total'] )
				- (int) ( $tax_item['refunded_cents'] ?? 0 );
			if ( $rate > 0.0 ) {
				$tax_values += 2;
			}
		}

		// Paket 4 (LGP-2005-001): Der Zahlbetrag dieser Rechnung ist der der Waren - verkaufte Mehrzweck-Gutscheine sind
		// keine Position und kein Teil davon.
		// Was ein Nachlass einem Gutschein abnahm, hat die Kundin fuer ihn nicht bezahlt -
		// je Gutschein nach seinem Betrag, der Rundungsrest beim letzten.
		$offen = $gutschein_minderung;
		foreach ( $gutscheine as $i => $gutschein ) {
			$teil                        = array_key_last( $gutscheine ) === $i ? $offen : (int) \Saldofest\Extf\TextRules::round_half_away_from_zero( $gutschein_minderung * (int) $gutschein['cents'] / $gutschein_summe );
			$gutscheine[ $i ]['bezahlt'] = (int) $gutschein['cents'] - $teil;
			$offen                      -= $teil;
		}
		$gross = Money::to_cents( ( $order['total'] ?? '0' ) ) - array_sum( array_column( $gutscheine, 'bezahlt' ) ) - array_sum( array_column( $ohne_steuer, 'cents' ) );

		$positions = array();
		// Paket 4 (LGP-6007-032): der Befreiungsgrund je Gruppe, wo eine Lage ihn bestimmt; sonst der des Buchstabens.
		$gruende = array();
		foreach ( $raw as $entry ) {
			$lage     = isset( $entry['lage'] ) && is_array( $entry['lage'] ) ? $entry['lage'] : null;
			$eu_zero  = (string) ( $entry['eu_zero'] ?? $eu_zero_category );
			$position = self::position(
				(string) $entry['name'],
				(float) $entry['quantity'],
				(int) $entry['cents'],
				(float) $entry['rate'],
				$small_business,
				$country,
				$buyer_vat,
				$eu_zero,
				$lage,
				$drittland_leistung
			);
			// Paket 4 (LGP-1008-011): BT-130 aus der Einheit der Momentaufnahme; aeltere und solche ohne Angabe: C62.
			$position['unit'] = Mengeneinheit::gueltig( (string) ( $entry['einheit'] ?? '' ) );
			// Paket 4 (LGP-0409-006): der Bruttobetrag der Zeile, nur fuer das Blatt - wo es Steuer gibt, und nur, wo der Shop
			// Bruttopreise zeigt. Die XML traegt ihn nicht: Sie ist netto, und das bleibt sie.
			if ( null !== ( $entry['brutto'] ?? null ) && (float) $position['tax_rate'] > 0.0 ) {
				$position['gross_cents'] = (int) $entry['brutto'];
			}
			// Nur, wo die Momentaufnahme sie nennt - die Vergleichsdateien bleiben, wie sie sind.
			if ( '' !== (string) ( $entry['sku'] ?? '' ) ) {
				$position['sku'] = (string) $entry['sku'];
			}
			if ( array() !== ( $entry['merkmale'] ?? array() ) ) {
				$position['attributes'] = $entry['merkmale'];
			}
			$positions[] = $position;
			$kategorie   = self::category( (float) $entry['rate'], $small_business, $country, $buyer_vat, $eu_zero, $lage, $drittland_leistung );
			if ( true === ( $kategorie['aus_lage'] ?? false ) ) {
				$gruende[ self::group_key( $kategorie['category'], $kategorie['rate'] ) ][ (string) $kategorie['reason'] ] = $kategorie['code'] ?? null;
			}
		}

		// Grouped by (category, rate), not by rate alone: BR-Z-01, BR-E-01,
		// BR-G-01, BR-IC-01 and BR-AE-01 each demand exactly one breakdown per
		// category, and two categories can share the rate 0.
		$basis_by_group = array();
		foreach ( $positions as $position ) {
			$key                    = self::group_key( (string) $position['tax_category'], (float) $position['tax_rate'] );
			$basis_by_group[ $key ] = ( $basis_by_group[ $key ] ?? 0 ) + (int) $position['net_cents'];
		}
		foreach ( $allowances as $allowance ) {
			$key                    = self::group_key( (string) $allowance['tax_category'], (float) $allowance['tax_rate'] );
			$basis_by_group[ $key ] = ( $basis_by_group[ $key ] ?? 0 ) - (int) $allowance['amount_cents'];
		}
		$gemischt = false;
		foreach ( $basis_by_group as $key => $basis_cents ) {
			list( $letter, $rate_key ) = explode( '|', (string) $key, 2 );
			$rate                      = (float) $rate_key;
			$exemption                 = self::exemption( $letter );
			// Paket 4 (LGP-6007-032): Eine Gruppe, deren Positionen ihren Grund aus der Lage haben, traegt diesen Grund.
			// Zwei verschiedene Gruende in derselben Gruppe kann EN 16931 nicht ausdruecken (ein Grund je Gruppe) - die
			// Laufzeitpruefung haelt dann an (`mixed_exemptions`).
			if ( isset( $gruende[ $key ] ) ) {
				$exemption = array(
					'reason' => (string) array_key_first( $gruende[ $key ] ),
					'code'   => $gruende[ $key ][ array_key_first( $gruende[ $key ] ) ],
				);
				if ( count( $gruende[ $key ] ) > 1 ) {
					$gemischt = true;
				}
			}
			$taxes[] = array(
				'category'              => $letter,
				'rate'                  => $rate,
				'basis_cents'           => $basis_cents,
				// Only a rate above zero can carry tax, and above zero the
				// category is always S - so the Woo amount cannot land on
				// two groups.
				'tax_cents'             => $rate > 0.0 ? (int) ( $tax_by_rate[ $rate_key ] ?? 0 ) : 0,
				'exemption_reason'      => $exemption['reason'],
				'exemption_reason_code' => $exemption['code'],
			);
		}

		$line_net  = array_sum( array_map( static fn( array $p ): int => (int) $p['net_cents'], $positions ) );
		$allowance = array_sum( array_map( static fn( array $a ): int => (int) $a['amount_cents'], $allowances ) );
		$tax_total = array_sum( array_map( static fn( array $t ): int => (int) $t['tax_cents'], $taxes ) );

		/*
		 * Befund D-2-032: `null` heisst "diese Differenz ist keine Rundung".
		 * Auf dem Dokument steht dann trotzdem 0 - eine Kundenrechnung hat
		 * keinen Ort, an dem sie eine Korrektur offenlegen koennte -, und
		 * genau deshalb geht `Zahlbetrag = brutto - Anzahlung + Rundung`
		 * nicht auf und `RuntimeChecks::check_sums()` faellt mit F-E01.
		 *
		 * DAS IST DIE EINE STELLE, an der die beiden Lagen zusammenfallen,
		 * und sie faellt hier bewusst zusammen. Ueberall davor sind sie
		 * unterscheidbar; vorher waren sie es nirgends.
		 */
		$rounding = self::rounding( $positions, $allowances, $tax_by_rate, $gross, $tax_values );

		/*
		 * Eine Geschenkkarte (WooCommerce Gift Cards) mindert nicht die Positionen,
		 * sondern die Bestellsumme nach der Steuer. Der Rechnungsbetrag bleibt der Wert der Lieferung; was die Karte
		 * bezahlt hat, ist ein gezahlter Betrag (BT-113, BR-CO-16) - dieselbe Lesart wie in der Buchung, die ihn
		 * „Gutscheinkonto an Zahlart“ bucht (`OrderSnapshots::buckets_from()`). Nur jenseits der Rundung und nur mit einer
		 * erkannten Karte: Ohne sie ist eine solche Abweichung eine kaputte Bestellung und bleibt F-E01.
		 */
		$karte = 0;
		if ( null === $rounding && true === ( $order['karte_eingeloest'] ?? false ) ) {
			$karte = max( 0, $line_net - $allowance + $tax_total - $gross );
		}
		$rounding = $rounding ?? 0;

		// Die Notizen stehen Zeichen fuer Zeichen auch als Freitext in der XML (BT-22); ein Betrag darin behaelt deshalb das
		// gewoehnliche Leerzeichen vor dem €. Auf dem Blatt haelt `PdfRenderer::t()` Zahl und Zeichen zusammen.
		$notes = array();
		if ( $small_business ) {
			$notes[] = self::SMALL_BUSINESS_SENTENCE;
		} elseif ( true === ( $issuer['ist_versteuerung'] ?? false ) && $issue_date >= self::IST_AB ) {
			$notes[] = self::IST_SENTENCE;
		}
		// Paket 4 (LGP-2005-001): Was die Kundin daneben gekauft hat, aber kein Teil dieser Rechnung ist.
		foreach ( $gutscheine as $gutschein ) {
			// Minderte ein Nachlass den Gutschein, nennt die Notiz, was bezahlt ist.
			$notes[] = (int) $gutschein['bezahlt'] === (int) $gutschein['cents']
				? sprintf(
					'Mehrzweck-Gutschein „%1$s“ über %2$s €: Sein Verkauf ist kein Umsatz (§ 3 Abs. 15 UStG) und nicht Teil dieser Rechnung; Umsatzsteuer entsteht erst bei der Einlösung.',
					$gutschein['name'],
					Money::format_de( (int) $gutschein['cents'] )
				)
				: sprintf(
					'Mehrzweck-Gutschein „%1$s“ über %2$s €, bezahlt %3$s €: Sein Verkauf ist kein Umsatz (§ 3 Abs. 15 UStG) und nicht Teil dieser Rechnung; Umsatzsteuer entsteht erst bei der Einlösung.',
					$gutschein['name'],
					Money::format_de( (int) $gutschein['cents'] ),
					Money::format_de( (int) $gutschein['bezahlt'] )
				);
		}
		// Eine Gebuehr ohne Steuer neben versteuerter Ware (oben) - genannt, nicht eingeordnet.
		foreach ( $ohne_steuer as $posten ) {
			$notes[] = sprintf( '„%1$s“ über %2$s €: im Shop ohne Umsatzsteuer berechnet und nicht Teil dieser Rechnung.', $posten['name'], Money::format_de( (int) $posten['cents'] ) );
		}
		if ( $karte > 0 ) {
			$notes[] = sprintf( 'Mit Geschenkkarte bezahlt: %s €.', Money::format_de( $karte ) );
		}

		/*
		 * BEFUND B-11e: EIN GUTSCHEIN AUF BESTELLEBENE WAR AUF DEM BLATT
		 * UNSICHTBAR.
		 *
		 * WooCommerce rechnet Coupon-Rabatte in die Positions-Zeilensummen
		 * hinein; nur ein negativer Gebuehrenposten wird als `allowance` mit
		 * Grund gedruckt. Fuer einen Rabatt-Code ist das richtig - das Entgelt
		 * IST gemindert -, fuer den Kunden aber unbefriedigend: „Wo ist mein
		 * 10-%-Gutschein?"
		 *
		 * Paket 4 (LGP-0302-018): Hier stand „Rechtlich ist das in Ordnung“ -
		 * fuer einen verkauften Mehrzweck-Gutschein, der als Code eingeloest
		 * wird, stimmt das nicht: Seine Einloesung ist Zahlung, das Entgelt
		 * bleibt (§ 3 Abs. 15 UStG). Einem Code sieht Saldofest das nicht an;
		 * die Grenze `gutscheine` (fixtures/claims/scope-limits.json) sagt dem
		 * Haendler, solche Gutscheine als Zahlung einzuloesen. Die Notiz sagt
		 * deshalb nur, was geschah - ein Code, ein Nachlass -, und nennt es
		 * nicht „Rabatt“.
		 *
		 * Die Notiz nennt bewusst KEINEN Betrag. Eine zweite Zahl neben den
		 * Summen, die in keiner Summe auftaucht, waere auf einem Steuerbeleg
		 * gefaehrlicher als die Frage, die sie beantwortet.
		 */
		$coupons = array();
		foreach ( (array) ( $order['coupons'] ?? array() ) as $code ) {
			$code = trim( (string) $code );
			if ( '' !== $code ) {
				$coupons[] = $code;
			}
		}
		if ( array() !== $coupons ) {
			$notes[] = sprintf(
				1 === count( $coupons )
					? 'Eingelöster Gutschein-Code: %s. Der Preisnachlass ist in den Positionsbeträgen bereits abgezogen.'
					: 'Eingelöste Gutschein-Codes: %s. Die Preisnachlässe sind in den Positionsbeträgen bereits abgezogen.',
				implode( ', ', $coupons )
			);
		}

		$data = array(
			'number'                    => $number,
			'type_code'                 => $type_code,
			'issue_date'                => $issue_date,
			'currency'                  => (string) ( $order['currency'] ?? 'EUR' ),
			'order_number'              => (string) ( $order['order_number'] ?? '' ),
			'buyer_reference'           => '' !== $leitweg ? $leitweg : null,
			'preceding_invoice'         => null,
			'notes'                     => $notes,
			'seller'                    => array(
				'company'      => (string) $issuer['company'],
				'street'       => (string) $issuer['street'],
				'postcode'     => (string) $issuer['postcode'],
				'city'         => (string) $issuer['city'],
				'country'      => (string) $issuer['country'],
				'vat_id'       => $issuer['vat_id'],
				'tax_number'   => $issuer['tax_number'],
				'email'        => $issuer['email'] ?? null,
				'phone'        => $issuer['phone'] ?? null,
				'contact_name' => $issuer['contact_name'] ?? null,
			),
			'buyer'                     => array(
				'name'     => '' !== (string) ( $billing['company'] ?? '' )
					? (string) $billing['company']
					: trim( (string) ( $billing['first_name'] ?? '' ) . ' ' . (string) ( $billing['last_name'] ?? '' ) ),
				'street'   => trim( (string) ( $billing['address_1'] ?? '' ) . ' ' . (string) ( $billing['address_2'] ?? '' ) ),
				'postcode' => (string) ( $billing['postcode'] ?? '' ),
				'city'     => (string) ( $billing['city'] ?? '' ),
				'country'  => (string) ( $billing['country'] ?? '' ),
				'vat_id'   => $buyer_vat,
				// Paket 4 (LGP-5152-008): ob eine Firma bestellt hat - `name` sagt es nicht, er ist Firma ODER Person.
				'company'  => trim( (string) ( $billing['company'] ?? '' ) ),
				'email'    => '' !== (string) ( $billing['rechnung_email'] ?? '' ) ? (string) $billing['rechnung_email'] : ( '' !== (string) ( $billing['email'] ?? '' ) ? (string) $billing['email'] : null ),
			),
			'ship_to'                   => self::ship_to( $order, $taxes ),
			'delivery_date'             => $leistungstag,
			'positions'                 => $positions,
			'allowances'                => $allowances,
			'taxes'                     => $taxes,
			'totals'                    => array(
				'line_net_cents'  => $line_net,
				'allowance_cents' => $allowance,
				'net_cents'       => $line_net - $allowance,
				'tax_cents'       => $tax_total,
				// Befund C2-08: the gross is DERIVED from the positions now
				// (BR-CO-15), the difference to WooCommerce's order total is
				// the rounding amount BT-114, and the payable stays the sum
				// the customer sees in the shop (BR-CO-16).
				'gross_cents'     => $line_net - $allowance + $tax_total,
				'rounding_cents'  => $rounding,
				'payable_cents'   => $gross,
			),
			'payment'                   => self::payment( $order, $issuer, $order['zahlstand'] ?? null ),
			'footer_text'               => $issuer['footer_text'],
			// Befund C2-08: this used to be the cents that were moved INTO a
			// position, and the claim next to it was that a customer invoice
			// has nowhere to disclose them. It has: BT-114. The number is the
			// same one, it is on the document now, and it is still recorded
			// with the invoice row and in the log.
			'rounding_adjustment_cents' => $rounding,
		);
		// Paket 4 (LGP-0427-004, LGP-0427-005): BT-54 und BT-56 - nur, wo es sie gibt. Bestellt eine Firma, ging der Name der
		// Person bisher verloren („z. Hd.“ auf dem Blatt); ohne Firma IST der Name der Kaeufer.
		$data['buyer'] += self::region_feld( $billing );
		$person         = trim( (string) ( $billing['first_name'] ?? '' ) . ' ' . (string) ( $billing['last_name'] ?? '' ) );
		if ( '' !== (string) ( $billing['company'] ?? '' ) && '' !== $person ) {
			$data['buyer']['contact_name'] = $person;
		}
		// Paket 4 (LGP-1010-005, LGP-5150-007): Eine bezahlte Bestellung weist den Betrag als gezahlt aus (BT-113), der
		// Zahlbetrag ist null (BR-CO-16: Brutto - Anzahlung + Rundung). „Zahlung erfolgte über …“ stand bis dahin auch
		// unter einer Nachnahme - und maschinenlesbar verlangte die Rechnung den vollen Betrag noch einmal.
		// Was die Geschenkkarte bezahlt hat, ist gezahlt - auch wenn der Rest noch offen ist.
		if ( $karte > 0 ) {
			$data['totals']['prepaid_cents'] = $karte;
			$data['totals']['karte_cents']   = $karte;
		}
		if ( 'bezahlt' === ( $order['zahlstand'] ?? null ) ) {
			$data['totals']['prepaid_cents'] = $gross + $karte;
			$data['totals']['payable_cents'] = 0;
		}
		// Paket 4 (LGP-0295-007): Erstattungen, die sich keinem Satz zuordnen lassen - die Laufzeitpruefung haelt an.
		// Nur, wenn es welche gibt: Die Referenzfaelle (`fixtures/einvoice`) halten die Ausgabe Feld fuer Feld fest.
		$unsplit = array_values( array_map( 'strval', (array) ( $order['erstattung_ohne_satz'] ?? array() ) ) );
		if ( array() !== $unsplit ) {
			$data['refunds_unsplit'] = $unsplit;
		}
		if ( $gemischt ) {
			$data['mixed_exemptions'] = true;
		}
		// Versand ohne Steuer neben versteuerter Ware ins Ausland - die Laufzeitpruefung haelt an und sagt warum.
		if ( $versand_ohne_steuer > 0 ) {
			$data['versand_ohne_steuer'] = $versand_ohne_steuer;
		}
		// Paket 4 (LGP-0295-010): das Logo, das beim Ausstellen galt - nur, wenn es eins gibt. Die Rechnung merkt sich den
		// Namen der Datei; ein spaeteres Logo aendert sie nicht.
		$logo = trim( (string) ( $issuer['logo'] ?? '' ) );
		if ( '' !== $logo ) {
			$data['logo'] = $logo;
		}
		// Paket 4 (LGP-5152-014): Kleinunternehmer am Leistungstag, aber WooCommerce hat Steuer berechnet. Die Rechnung
		// ohne Steuer ueber den bezahlten Betrag ginge nicht auf, und der Haendler las nur „Zahlbetrag weicht ab“.
		$woo_steuer = array_sum( $tax_by_rate );
		if ( $small_business && $woo_steuer > 0 ) {
			$data['small_business_tax_cents'] = $woo_steuer;
		}
		// Ware ins EU-Ausland an einen Kaeufer mit USt-IdNr., und trotzdem Steuer - deutsche oder, wie ein Fernverkauf im
		// OSS-Verfahren, die eines anderen Staats. Leistungen bleiben aussen vor: Eine Leistung mit festem Ort in
		// Deutschland (Eintritt, Uebernachtung) traegt zu Recht deutsche Steuer. Welche Steuer es ist, sagt das Land des
		// Satzes; die Laufzeitpruefung nennt sie beim Namen, statt jede Steuer „deutsch“ zu nennen.
		if ( ! $small_business && null !== $buyer_vat && EuCountries::is_eu_foreign( $country ) ) {
			foreach ( (array) ( $order['positions'] ?? array() ) as $item ) {
				if ( true !== ( $item['service'] ?? false ) && (float) ( $item['rate'] ?? 0 ) > 0.0 ) {
					$data['eu_b2b_taxed'] = true;
					break;
				}
			}
			if ( isset( $data['eu_b2b_taxed'] ) && self::auslaendische_steuer( (array) ( $order['taxes'] ?? array() ) ) ) {
				$data['eu_b2b_auslaendisch'] = true;
			}
		}
		// Paket 4 (LGP-0287-004, [835]): ein differenzbesteuerter Artikel (Germanized), auf den der Shop Steuer berechnet
		// hat. Eine Rechnung mit Steuerausweis waere der Verzicht auf die Differenzbesteuerung (§ 25a Abs. 8 UStG) - das
		// entscheidet der Haendler mit seiner Kanzlei, nicht die Rechnung still. Ohne seinen Haken haelt sie an.
		if ( ! $small_business && true !== ( $settings['format']['differenz_verzicht'] ?? false ) ) {
			foreach ( (array) ( $order['positions'] ?? array() ) as $item ) {
				if ( true === ( $item['differenz'] ?? false ) && (float) ( $item['rate'] ?? 0 ) > 0.0 ) {
					$data['differenz_mit_steuer'] = true;
					break;
				}
			}
		}

		return $data;
	}

	/**
	 * The smallest document the builder will compile (Befund A5-10).
	 *
	 * Its only job is to make the library work out how to serialise its
	 * document classes - that compilation IS the cold start. The result is
	 * thrown away: it never gets a number, never reaches a file, never
	 * leaves the process. Built from the shop's own issuer data so it does
	 * not become a second, drifting idea of what a document looks like.
	 *
	 * @param string $issue_date Today, `YYYY-MM-DD`.
	 * @return array<string, mixed>
	 */
	public static function warmup_sample( string $issue_date ): array {
		$issuer = self::kennungen_gepresst( (array) InvoiceSettings::all()['issuer'] );
		return array(
			'number'                    => 'WARMUP',
			'type_code'                 => '380',
			'issue_date'                => $issue_date,
			'currency'                  => 'EUR',
			'order_number'              => '0',
			'buyer_reference'           => null,
			'notes'                     => array(),
			'seller'                    => array(
				'company'      => '' !== (string) $issuer['company'] ? (string) $issuer['company'] : 'Warmup',
				'street'       => '' !== (string) $issuer['street'] ? (string) $issuer['street'] : 'Weg 1',
				'postcode'     => '' !== (string) $issuer['postcode'] ? (string) $issuer['postcode'] : '10115',
				'city'         => '' !== (string) $issuer['city'] ? (string) $issuer['city'] : 'Berlin',
				'country'      => (string) $issuer['country'],
				'vat_id'       => $issuer['vat_id'],
				'tax_number'   => null !== $issuer['vat_id'] ? null : ( $issuer['tax_number'] ?? '00/000/00000' ),
				'email'        => $issuer['email'] ?? null,
				'phone'        => $issuer['phone'] ?? null,
				'contact_name' => $issuer['contact_name'] ?? null,
			),
			'buyer'                     => array(
				'name'     => 'Warmup',
				'street'   => 'Weg 1',
				'postcode' => '10115',
				'city'     => 'Berlin',
				'country'  => 'DE',
				'vat_id'   => null,
				'email'    => null,
			),
			'ship_to'                   => null,
			'delivery_date'             => $issue_date,
			// Befund A5-10, nachgemessen am 15.09.2026: Hier standen drei
			// Feldnamen, die es nicht gibt - `unit_price` statt
			// `unit_price_cents`, `tax_percent` statt `tax_rate`, `percent`
			// statt `rate`. Der Erbauer las sie als `null`, machte daraus 0
			// und warf bei JEDEM Vorlauf drei PHP-Warnungen in das
			// Fehlerprotokoll des Hosters: beim Aktivieren, nach jedem
			// Update und taeglich.
			//
			// Gesehen hat das niemand, weil der Vorlauf bis Befund F1-01 gar
			// nicht lief: `cache_dir()` antwortete auf jedem Server, dessen
			// Programmdateien einem anderen Benutzer gehoeren als dem
			// PHP-Prozess, immer `null`. Ein Vorwaermen, das nichts
			// vorwaermt, meldet auch nichts.
			//
			// Die Form ist jetzt die einer ECHTEN Position und einer echten
			// Steuerzeile - `warmup_sample_matches_the_real_shape` haelt sie
			// dagegen. Ein Vorlauf, der einen anderen Weg geht als die erste
			// Rechnung, waermt den falschen Weg vor.
			'positions'                 => array(
				array(
					'name'                 => 'Warmup',
					'quantity'             => 1.0,
					'unit'                 => 'C62',
					'unit_price_cents'     => 100,
					'unit_price_basis_qty' => 1,
					'net_cents'            => 100,
					'tax_category'         => 'S',
					'tax_rate'             => 19.0,
				),
			),
			'allowances'                => array(),
			'taxes'                     => array(
				array(
					'category'              => 'S',
					'rate'                  => 19.0,
					'basis_cents'           => 100,
					'tax_cents'             => 19,
					'exemption_reason'      => null,
					'exemption_reason_code' => null,
				),
			),
			'totals'                    => array(
				'line_net_cents'  => 100,
				'allowance_cents' => 0,
				'net_cents'       => 100,
				'tax_cents'       => 19,
				'gross_cents'     => 119,
				'payable_cents'   => 119,
			),
			'payment'                   => array(
				'means_code' => '68',
				'iban'       => null,
				'terms_text' => null,
			),
			'footer_text'               => null,
			'rounding_adjustment_cents' => 0,
		);
	}

	/**
	 * Buyer VAT id via the priority chain of Blaupause 5.9.7 (data file
	 * order = priority; Saldofest's own checkout field is last).
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function buyer_vat_id( \WC_Order $order ): ?string {
		return self::buyer_vat_field( $order )['value'];
	}

	/**
	 * The same chain, but it also says WHICH field won.
	 *
	 * The order-edit screen needs that: where another plugin already supplies
	 * the number, Saldofest uses that one, and a second input box that
	 * silently loses would be a worse answer than naming the source
	 * (Befund A5-2).
	 *
	 * @param \WC_Order $order The order.
	 * @return array{key: string|null, value: string|null}
	 */
	public static function buyer_vat_field( \WC_Order $order ): array {
		// Paket 4 (LGP-0435-007): Das eigene Kassenfeld steht im Code als letzter Schritt, nicht nur in der Liste - fehlt
		// die Datei oder ist sie kaputt, las die Kette bisher GAR NICHTS, auch nicht die Nummer, die Saldofest selbst
		// erfragt hat, und eine steuerfreie Lieferung stand ohne USt-IdNr. auf der Rechnung.
		// Paket 4 (Zweig kundentuer, Durchsicht): das Feld der Block-Kasse, wie WooCommerce es speichert - vor der Kopie, die
		// Saldofest daraus macht. Aendert der Haendler die Nummer in der Bestellung, aendert er das Feld, nicht die Kopie.
		$keys = array_values( array_unique( array_merge( (array) ( self::ust_id_liste()['meta_keys'] ?? array() ), self::BLOCKFELDER_UST, array( self::EIGENES_UST_FELD ) ) ) );
		foreach ( $keys as $key ) {
			$value = trim( (string) $order->get_meta( (string) $key ) );
			if ( '' !== $value ) {
				return array(
					'key'   => (string) $key,
					'value' => $value,
				);
			}
		}
		return array(
			'key'   => null,
			'value' => null,
		);
	}

	/** Wo WooCommerce das Feld `saldofest/vat-id` der Block-Kasse speichert - bei den Kontakt- oder den Rechnungsangaben. */
	public const BLOCKFELDER_UST = array( '_wc_other/saldofest/vat-id', '_wc_billing/saldofest/vat-id' );

	/** Wo WooCommerce das Feld `saldofest/buyer-reference` der Block-Kasse speichert (Paket 4, LGP-0230-005). */
	public const BLOCKFELDER_REFERENZ = array( '_wc_other/saldofest/buyer-reference', '_wc_billing/saldofest/buyer-reference' );

	/** Saldofests eigenes Feld fuer die Kaeuferreferenz - klassische Kasse und Bestellbildschirm. */
	public const EIGENE_REFERENZ = '_saldofest_leitweg_id';

	/**
	 * Die Kaeuferreferenz einer Bestellung (Paket 4, LGP-0230-005): das Feld der Block-Kasse, wie WooCommerce es
	 * speichert, vor Saldofests eigenem - wie bei der USt-IdNr. (`buyer_vat_field()`).
	 *
	 * Gelesen wurde nur die Kopie, die Saldofest beim Bezahlen aus dem Block-Feld macht. Korrigierte der Haendler die
	 * Referenz dort, wo er die Eingabe der Kundin sieht - im Feld von WooCommerce -, erreichte die Korrektur die Rechnung
	 * nie. Eine Korrektur im eigenen Feld zieht das Block-Feld mit (`Triggers::referenz_mitziehen()`).
	 *
	 * @param \WC_Order $order The order.
	 */
	public static function kaeuferreferenz( \WC_Order $order ): string {
		foreach ( array_merge( self::BLOCKFELDER_REFERENZ, array( self::EIGENE_REFERENZ ) ) as $key ) {
			$wert = trim( (string) $order->get_meta( $key ) );
			if ( '' !== $wert ) {
				return $wert;
			}
		}
		return '';
	}

	/** Saldofests eigenes Kassenfeld fuer die USt-IdNr. des Kaeufers. */
	public const EIGENES_UST_FELD = '_saldofest_billing_vat_id';

	/**
	 * Die mitgelieferte Liste `data/vatid-meta-keys.json`, einmal je Anfrage gelesen (Paket 4, LGP-0435-007).
	 *
	 * Bisher las jeder Aufruf die Datei neu - je Bestellung im Export, je Zeile im Reiter -, und ein Lesefehler fiel
	 * stumm auf eine leere Liste. Jetzt einmal, und ein Fehler steht im Protokoll (`vatid_list_unreadable`).
	 *
	 * @return array<string, mixed>
	 */
	public static function ust_id_liste(): array {
		static $liste = null;
		if ( null === $liste ) {
			$roh   = is_readable( SALDOFEST_DIR . '/data/vatid-meta-keys.json' ) ? file_get_contents( SALDOFEST_DIR . '/data/vatid-meta-keys.json' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled data file.
			$liste = false === $roh ? null : json_decode( (string) $roh, true );
			if ( ! is_array( $liste ) ) {
				$liste = array();
				if ( class_exists( '\Saldofest\Log' ) && function_exists( 'get_option' ) ) {
					\Saldofest\Log::warn( 'vatid_list_unreadable', 'data/vatid-meta-keys.json could not be read; only the own checkout field is consulted.' );
				}
			}
		}
		return $liste;
	}

	/**
	 * Bringt ein aktives Plugin ein eigenes USt-IdNr.-Feld an die Kasse? (Paket 3, LGP-0230-002)
	 *
	 * Bis dahin fragte Saldofest nur die Liste der Rechnungs-Plugins (`ConflictDetection`). Aelia „EU VAT Assistant“ und
	 * WPFactory „EU/UK VAT Validation Manager“ schreiben keine Rechnungen - der Shop bekam dann zwei Felder für dieselbe
	 * Nummer. Die Plugins stehen in derselben Datei wie die Metafelder, die sie füllen.
	 *
	 * @return array<string, string> Verzeichnis => Name der aktiven Plugins.
	 */
	public static function ust_id_plugins(): array {
		$known  = (array) ( self::ust_id_liste()['plugins'] ?? array() );
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$found = array();
		foreach ( $active as $plugin_file ) {
			$dir = explode( '/', (string) $plugin_file )[0];
			if ( isset( $known[ $dir ] ) ) {
				$found[ $dir ] = (string) $known[ $dir ];
			}
		}
		return $found;
	}

	/**
	 * Which letter a tax-free EU B2B line gets: K (intra-community supply of
	 * goods) or AE (reverse charge for services). Setting `auto` decides by
	 * product type - an order made entirely of virtual or downloadable items
	 * is a service, anything else is goods.
	 *
	 * @param array<string, mixed> $order    Order snapshot.
	 * @param array<string, mixed> $settings InvoiceSettings::all().
	 */
	private static function eu_zero_category( array $order, array $settings ): string {
		$configured = (string) ( $settings['format']['eu_b2b_zero_rate'] ?? 'auto' );
		if ( 'goods' === $configured ) {
			return 'K';
		}
		if ( 'services' === $configured ) {
			return 'AE';
		}
		$je_artikel = array();
		foreach ( (array) ( $order['positions'] ?? array() ) as $item ) {
			$je_artikel[] = true === ( $item['service'] ?? false );
		}
		// LGP-0295-001: dieselbe Regel, die die Buchung fragt.
		return Leistungsart::nur_leistungen( $je_artikel ) ? 'AE' : 'K';
	}

	/**
	 * Delivery address (BG-13). BR-IC-12 makes the country mandatory for an
	 * intra-community supply, so a K breakdown without a shipping address
	 * falls back to the billing address instead of producing a document that
	 * is certain to be rejected (Befund D-3).
	 *
	 * @param array<string, mixed>             $order Order snapshot.
	 * @param array<int, array<string, mixed>> $taxes Tax breakdown built above.
	 * @return array<string, string>|null
	 */
	private static function ship_to( array $order, array $taxes ): ?array {
		$shipping = (array) ( $order['shipping'] ?? array() );
		$billing  = (array) ( $order['billing'] ?? array() );
		$country  = strtoupper( (string) ( $shipping['country'] ?? '' ) );
		$named    = static function ( array $party ): string {
			return '' !== (string) ( $party['company'] ?? '' )
				? (string) $party['company']
				: trim( (string) ( $party['first_name'] ?? '' ) . ' ' . (string) ( $party['last_name'] ?? '' ) );
		};
		if ( '' !== $country ) {
			$name = $named( $shipping );
			if ( '' === $name ) {
				$name = $named( $billing );
			}
			return array(
				'name'     => $name,
				'street'   => trim( (string) ( $shipping['address_1'] ?? '' ) . ' ' . (string) ( $shipping['address_2'] ?? '' ) ),
				'postcode' => (string) ( $shipping['postcode'] ?? '' ),
				'city'     => (string) ( $shipping['city'] ?? '' ),
				'country'  => $country,
			) + self::region_feld( $shipping );
		}
		foreach ( $taxes as $tax ) {
			if ( 'K' !== (string) $tax['category'] ) {
				continue;
			}
			return array(
				'name'     => $named( $billing ),
				'street'   => trim( (string) ( $billing['address_1'] ?? '' ) . ' ' . (string) ( $billing['address_2'] ?? '' ) ),
				'postcode' => (string) ( $billing['postcode'] ?? '' ),
				'city'     => (string) ( $billing['city'] ?? '' ),
				'country'  => strtoupper( (string) ( $billing['country'] ?? '' ) ),
			);
		}
		return null;
	}

	/**
	 * Make the amounts add up before the runtime check looks at them
	 * (Befund A5-5).
	 *
	 * WooCommerce stores a line net with six decimals and rounds tax at the
	 * subtotal when the shop is configured that way - a widespread setting
	 * with prices entered inclusive of tax. Three separate 10,00 EUR lines at
	 * 19 % then give 3 x 840 cents of net plus 479 cents of tax, against an
	 * order total of 3000: one cent short, and Blaupause 5.9.8(c) allows zero.
	 * Ordinary orders were refused with F-E01.
	 *
	 * Befund C2-08: the difference used to be moved INTO the largest
	 * POSITION, and the comment here said a customer invoice has nowhere to
	 * disclose it. It has: **BT-114 Rounding amount**, part of EN 16931 and
	 * of the library in this tree since forever - `setDocumentSummation()`
	 * takes it as its eighth argument, and it was passed as `null`. The
	 * document that the customer receives silently differed from the shop by
	 * up to half a cent per position.
	 *
	 * So nothing is moved any more. The positions stay exactly as WooCommerce
	 * holds them, the gross (BT-112) follows from them (BR-CO-15), and the
	 * difference to the order total stands in BT-114, where BR-CO-16 puts it:
	 * `Zahlbetrag = Brutto - Anzahlung + Rundung`.
	 *
	 * Bounded as before. Every amount is rounded once, so the largest
	 * difference rounding can explain is half a cent per rounded value. Beyond
	 * that the data is wrong, not rounded - the bound answers 0, the payable
	 * then no longer matches, and `RuntimeChecks::check_sums()` says F-E01.
	 *
	 * Befund D-2-032 (21.09.2026): This used to answer `0` for BOTH "nothing
	 * to round" and "too large to be rounding", and the bound itself lived
	 * here instead of with the other money rules. It now answers `null` for
	 * the second case and the bound sits in `Money::rounding_within_reach()`.
	 * Nothing about the arithmetic changed - only that a reader can no longer
	 * mistake a refusal for an agreement.
	 *
	 * @param array<int, array<string, mixed>> $positions   The positions, unchanged.
	 * @param array<int, array<string, mixed>> $allowances  Document-level allowances.
	 * Paket 3 (LGP-0256-002, [829]): Gezaehlt wird jeder Wert, der hier in Cent
	 * umgerechnet wurde - jede Position, jeder Abzug, je Steuerzeile Steuer und
	 * Versandsteuer (`$tax_values`) - und die Bestellsumme, die WooCommerce
	 * selbst einmal gerundet hat. Bis dahin zaehlte die Regel je Steuersatz
	 * einen Wert und die Summe nicht und legte dafuer einen festen Cent auf die
	 * Schranke; fuer eine Bestellung mit einem Satz traegt sie dasselbe wie
	 * vorher.
	 *
	 * @param array<string, int>               $tax_by_rate Woo tax amount per rate key.
	 * @param int                              $gross       Woo order total in cents.
	 * @param int                              $tax_values  Wie viele Steuerwerte (rate > 0) umgerechnet wurden.
	 * @return int|null The rounding amount, 0 when none is needed, `null` when
	 *                  the difference is larger than rounding can explain.
	 */
	private static function rounding( array $positions, array $allowances, array $tax_by_rate, int $gross, int $tax_values ): ?int {
		if ( array() === $positions ) {
			return 0;
		}
		$sum = 0;
		foreach ( $positions as $entry ) {
			$sum += (int) $entry['net_cents'];
		}
		foreach ( $allowances as $entry ) {
			$sum -= (int) $entry['amount_cents'];
		}
		foreach ( $tax_by_rate as $rate_key => $cents ) {
			// Same rule the breakdown uses: only a rate above zero carries tax.
			if ( (float) $rate_key > 0.0 ) {
				$sum += (int) $cents;
			}
		}
		return \Saldofest\Money::rounding_within_reach(
			$gross - $sum,
			// Jede Position, jeder Abzug, jeder Steuerwert - und die Bestellsumme selbst.
			count( $positions ) + count( $allowances ) + $tax_values + 1
		);
	}

	/**
	 * Grouping key of the VAT breakdown: category letter plus rate.
	 *
	 * @param string $category Category letter.
	 * @param float  $rate     Rate percent.
	 */
	private static function group_key( string $category, float $rate ): string {
		return $category . '|' . number_format( $rate, 4, '.', '' );
	}

	/**
	 * Exemption reason (BT-120) and code (BT-121) of a category letter.
	 * BR-Z-10 and BR-S-10 forbid both for Z and S; BR-E-10, BR-G-10,
	 * BR-IC-10 and BR-AE-10 demand at least one for E, G, K and AE.
	 *
	 * @param string $category Category letter.
	 * @return array{reason: string|null, code: string|null}
	 */
	public static function exemption( string $category ): array {
		switch ( $category ) {
			case 'E':
				// The only E case Saldofest produces is the Kleinunternehmer;
				// § 19 UStG has no VATEX code, the sentence is the reason.
				return array(
					'reason' => self::SMALL_BUSINESS_SENTENCE,
					'code'   => null,
				);
			case 'K':
				return array(
					'reason' => self::REASON_IGL,
					'code'   => self::CODE_IGL,
				);
			case 'AE':
				return array(
					'reason' => self::REASON_REVERSE_CHARGE,
					'code'   => self::CODE_REVERSE_CHARGE,
				);
			case 'G':
				return array(
					'reason' => self::REASON_EXPORT,
					'code'   => self::CODE_EXPORT,
				);
			case 'O':
				return array(
					'reason' => self::REASON_NOT_SUBJECT,
					'code'   => self::CODE_NOT_SUBJECT,
				);
			default:
				return array(
					'reason' => null,
					'code'   => null,
				);
		}
	}

	/**
	 * Die Region einer Anschrift als Feld - leer, wo die Anschrift keine traegt (Paket 4, LGP-0427-004).
	 *
	 * @param array<string, mixed> $anschrift Rechnungs- oder Lieferanschrift der Momentaufnahme.
	 * @return array<string, string>
	 */
	private static function region_feld( array $anschrift ): array {
		$region = trim( (string) ( $anschrift['state'] ?? '' ) );
		return '' === $region ? array() : array( 'state' => $region );
	}

	/**
	 * Der Name einer Region (Bundesstaat, Provinz), wie WooCommerce ihn zum Kuerzel fuehrt; das Kuerzel, wenn es keinen
	 * Namen gibt (Paket 4, LGP-0427-004).
	 *
	 * @param string $land ISO-Laenderkuerzel.
	 * @param string $kurz Regionskuerzel aus der Bestellung.
	 */
	private static function region( string $land, string $kurz ): string {
		$kurz = self::text( $kurz );
		if ( '' === $kurz || '' === $land || ! function_exists( 'WC' ) || null === WC()->countries ) {
			return $kurz;
		}
		$namen = WC()->countries->get_states( $land );
		return is_array( $namen ) && isset( $namen[ $kurz ] ) ? self::text( (string) $namen[ $kurz ] ) : $kurz;
	}

	/**
	 * Die Bezeichnung einer Position, wie § 14 Abs. 4 Nr. 5 UStG sie meint
	 * (Befund B-10).
	 *
	 * Name, dann die Variantenangaben, dann die Artikelnummer - in derselben
	 * Reihenfolge, in der WooCommerce sie in der Bestellbestaetigung zeigt.
	 * Jede Angabe steht nur, wenn es sie gibt: Ein Shop ohne Varianten und
	 * ohne Artikelnummern bekommt genau den Namen, den er vorher bekam.
	 *
	 * Warum in den Namen und nicht in eigene Felder: EN 16931 kennt dafuer
	 * BT-155 (Artikelnummer des Verkaeufers) und BG-32 (Merkmale). Beide
	 * stehen in der XML zur Verfuegung und blieben hier leer - die Frage,
	 * ob sie zusaetzlich gefuellt werden sollen, gehoert zur XML und nicht
	 * zum Blatt. Auf dem Blatt gibt es nur eine Spalte „Bezeichnung", und
	 * sie bricht seit jeher mehrzeilig um.
	 *
	 * @param array<string, mixed> $item Eine Position der Momentaufnahme.
	 */
	public static function item_label( array $item ): string {
		$teile    = array( trim( (string) ( $item['name'] ?? '' ) ) );
		$merkmale = array();
		foreach ( (array) ( $item['meta'] ?? array() ) as $entry ) {
			$label = trim( (string) ( $entry['label'] ?? '' ) );
			$value = trim( (string) ( $entry['value'] ?? '' ) );
			if ( '' !== $label && '' !== $value ) {
				$merkmale[] = $label . ': ' . $value;
			}
		}
		if ( array() !== $merkmale ) {
			$teile[] = implode( ', ', $merkmale );
		}
		$sku = trim( (string) ( $item['sku'] ?? '' ) );
		if ( '' !== $sku ) {
			$teile[] = 'Art.-Nr. ' . $sku;
		}
		return implode( ' · ', array_filter( $teile, static fn( string $teil ): bool => '' !== $teil ) );
	}

	/**
	 * Eine Positionszeile im neutralen Datenmodell.
	 *
	 * @param string      $name           Bezeichnung.
	 * @param float       $quantity       Menge.
	 * @param int         $net_cents      Zeilennetto in Cent.
	 * @param float       $rate           Steuersatz in Prozent.
	 * @param bool        $small_business Kleinunternehmer-Kennzeichen.
	 * @param string      $country        Lieferland (Versand vor Rechnung).
	 * @param string|null $buyer_vat_id   USt-IdNr. des Kaeufers, falls vorhanden.
	 * @param string      $eu_zero        'K' oder 'AE' fuer steuerfreien EU-B2B-Umsatz.
	 * @param array|null  $lage           Lage eines inlaendischen Nullsatzes (`lage()`), oder null.
	 * @param bool        $drittland_leistung Ins Drittland nur Leistungen (Paket 4, LGP-0295-001).
	 * @phpstan-param array{lage: string, grund: string}|null $lage
	 * @return array<string, mixed>
	 */
	private static function position( string $name, float $quantity, int $net_cents, float $rate, bool $small_business, string $country, ?string $buyer_vat_id, string $eu_zero, ?array $lage = null, bool $drittland_leistung = false ): array {
		$category = self::category( $rate, $small_business, $country, $buyer_vat_id, $eu_zero, $lage, $drittland_leistung );
		// Exact unit price where the line divides into cents; otherwise
		// "price per N units" (BT-149) keeps Woo's numbers untouched.
		$qty_int   = TextRules::round_half_away_from_zero( $quantity );
		$divisible = $quantity > 0 && abs( $quantity - $qty_int ) < 0.0001 && 0 === $net_cents % max( 1, $qty_int );
		return array(
			'name'                 => $name,
			'quantity'             => $quantity,
			'unit'                 => 'C62',
			'unit_price_cents'     => $divisible ? intdiv( $net_cents, max( 1, $qty_int ) ) : $net_cents,
			'unit_price_basis_qty' => $divisible ? 1 : $quantity,
			'net_cents'            => $net_cents,
			'tax_category'         => $category['category'],
			'tax_rate'             => $category['rate'],
		);
	}

	/**
	 * USt-IdNr. und IBAN des Ausstellers in der gepruefen Form (Paket 4, LGP-0416-020).
	 *
	 * Gespeichert wird seit LGP-0416-020 die gepruefte Form - aber nicht in Einstellungen, die davor gespeichert wurden:
	 * „de123456789“ hatte jede Pruefung bestanden (sie pruefte die bereinigte Form) und stand so im XML, wo BR-CO-09 sie
	 * verwirft; eine IBAN mit geschuetzten Leerzeichen aus dem Online-Banking ebenso. Die Rechnung schreibt, was geprueft
	 * wurde.
	 *
	 * @param array<string, mixed> $issuer Ausstellerangaben, wie gespeichert.
	 * @return array<string, mixed>
	 */
	private static function kennungen_gepresst( array $issuer ): array {
		foreach ( array( 'vat_id', 'iban' ) as $feld ) {
			if ( null !== ( $issuer[ $feld ] ?? null ) ) {
				$issuer[ $feld ] = self::kennung( (string) $issuer[ $feld ] );
			}
		}
		return $issuer;
	}

	/**
	 * Eine Kennung ohne Leerraum, Punkte und Bindestriche, in Grossbuchstaben - oder null, wenn nichts bleibt.
	 *
	 * @param string $roh Wie gespeichert oder eingegeben.
	 */
	private static function kennung( string $roh ): ?string {
		$wert = Cii\Identifiers::compact( trim( $roh ) );
		return '' === $wert ? null : $wert;
	}

	/**
	 * Das Leistungsdatum der Rechnung (BT-72) - und der Tag, an dem sie fragt, ob die Kleinunternehmerregelung galt.
	 *
	 * Paket 4 (LGP-0418-018, LGP-4107-001): Beim Ausloeser „bei Abschluss“ ist der Abschluss die Lieferung - das
	 * Zahlungsdatum einer Vorkasse lag Tage davor und stand als Leistungsdatum auf der Rechnung. Sonst der Tag der Zahlung,
	 * dann der der Bestellung, zuletzt der Ausstellungstag.
	 *
	 * @param array<string, mixed> $order      Momentaufnahme.
	 * @param array<string, mixed> $settings   InvoiceSettings::all().
	 * @param string               $issue_date Ausstellungstag YYYY-MM-DD.
	 */
	private static function leistungstag( array $order, array $settings, string $issue_date ): string {
		if ( 'on_completed' === (string) ( $settings['issue_trigger'] ?? '' ) && null !== ( $order['date_completed'] ?? null ) ) {
			return (string) $order['date_completed'];
		}
		return (string) ( $order['date_paid'] ?? $order['date_created'] ?? $issue_date );
	}

	/**
	 * Die Kategorie eines differenzbesteuerten Artikels: steuerbar, Bemessung nach der Marge, kein Steuerausweis
	 * (§ 25a UStG, § 14a Abs. 6 UStG) - E mit „Gebrauchtgegenstände/Sonderregelung“ (Paket 4, [833] 10).
	 *
	 * @return array{category: string, rate: float, reason: string, code: string, aus_lage: bool}
	 */
	private static function differenz(): array {
		return array(
			'category' => 'E',
			'rate'     => 0.0,
			'reason'   => self::REASON_MARGIN,
			'code'     => self::CODE_MARGIN,
			'aus_lage' => true,
		);
	}

	/**
	 * Die Lage, der Versand, Gebuehren und Abschlaege zu 0 % folgen: die eine Lage der Artikel zu 0 % (Paket 4,
	 * Durchsicht, [836]; [833] 8 - Nebenleistungen teilen das Schicksal der Bestellung).
	 *
	 * Hier galt fuer sie immer der Vorschlag Z. In einem Shop, dessen Artikel befreit (E) sind, bildete ein Abschlag zu
	 * 0 % dann eine eigene Z-Gruppe mit negativer Basis, und die Laufzeitpruefung hielt die Rechnung an. Tragen die
	 * Artikel zu 0 % verschiedene oder keine Lage, bleibt es bei Z: Eine Rechtsaussage, die der Shop nicht gemacht hat,
	 * erfindet die Rechnung nicht.
	 *
	 * @param array<int, array<string, mixed>> $artikel Die Positionen der Artikel (mit `rate` und `lage`).
	 * @return array{lage: string, grund: string}|null
	 */
	private static function nebenleistung_lage( array $artikel ): ?array {
		$lagen = array();
		foreach ( $artikel as $eintrag ) {
			if ( 0.0 !== (float) ( $eintrag['rate'] ?? 0.0 ) ) {
				continue;
			}
			$lage = isset( $eintrag['lage'] ) && is_array( $eintrag['lage'] ) ? $eintrag['lage'] : null;
			$lagen[ null === $lage ? '' : $lage['lage'] . '|' . $lage['grund'] ] = $lage;
		}
		return 1 === count( $lagen ) ? reset( $lagen ) : null;
	}

	/**
	 * Category mapping of Blaupause 5.9.5, completed against the shipped
	 * EN 16931 rule set (Befunde D-3 and D-4).
	 *
	 * @param float       $rate           Tax rate percent.
	 * @param bool        $small_business Kleinunternehmer flag.
	 * @param string      $country        Delivery country.
	 * @param string|null $buyer_vat_id   Buyer VAT id, if the order carries one.
	 * BEFUND P-8-052 (Restliste R-092): `public`, damit die Regel eine Probe
	 * hat. Sie entscheidet auf jeder Rechnung ueber die Steuerkategorie
	 * (BT-118) und war bis zum 22.09.2026 nur ueber eine `\WC_Order`
	 * erreichbar - also aus der puren Probenstrecke gar nicht.
	 *
	 * @param string      $eu_zero        'K' or 'AE' for tax-free EU B2B turnover.
	 * @param array|null  $lage           Paket 4 (LGP-6007-032): wofuer ein inlaendischer Nullsatz steht (`lage()`).
	 * @param bool        $drittland_leistung Paket 4 (LGP-0295-001): die Bestellung geht ins Drittland und besteht nur
	 *                                    aus Leistungen (`Extf\Leistungsart::nur_leistungen()`).
	 * @phpstan-param array{lage: string, grund: string}|null $lage
	 * @return array{category: string, rate: float, reason: string|null, code?: string|null, aus_lage?: bool}
	 */
	public static function category( float $rate, bool $small_business, string $country, ?string $buyer_vat_id, string $eu_zero, ?array $lage = null, bool $drittland_leistung = false ): array {
		if ( $small_business ) {
			return array(
				'category' => 'E',
				'rate'     => 0.0,
				'reason'   => self::SMALL_BUSINESS_SENTENCE,
			);
		}
		if ( $rate > 0.0 ) {
			// Normal, reduced and OSS foreign rates: Regelbesteuerung.
			return array(
				'category' => 'S',
				'rate'     => $rate,
				'reason'   => null,
			);
		}
		// Paket 4 (Durchsicht, [836]): Die Differenzbesteuerung gilt auch fuer eine Lieferung ins EU-Ausland - § 25a Abs. 7
		// Nr. 3 UStG schliesst die Befreiung der innergemeinschaftlichen Lieferung aus. Hier stand der EU-Zweig davor, und
		// ein Gebrauchtgegenstand an ein Unternehmen in Oesterreich wurde K, an eine Privatperson eine abgelehnte Rechnung.
		if ( null !== $lage && 'differenz' === $lage['lage'] && EuCountries::is_eu( $country ) ) {
			return self::differenz();
		}
		if ( EuCountries::is_eu( $country ) ) {
			// Without the buyer's VAT id neither letter is defensible; the
			// runtime check refuses the document and names the missing field,
			// so K is only the label the message hangs on.
			$letter = null !== $buyer_vat_id && 'AE' === $eu_zero ? 'AE' : 'K';
			return array(
				'category' => $letter,
				'rate'     => 0.0,
				'reason'   => self::exemption( $letter )['reason'],
			);
		}
		if ( 'DE' !== $country && '' !== $country ) {
			// Paket 4 (LGP-0295-001): Eine Bestellung ins Drittland nur aus Leistungen - Download, Online-Kurs - ist keine
			// Ausfuhrlieferung, sondern im Inland nicht steuerbar (Leistungsort im Ausland). So bucht sie der Stapel seit
			// Paket 3 (Kz 45, `Extf\Leistungsart`, [799]); die Rechnung schrieb „Steuerfreie Ausfuhrlieferung“.
			if ( $drittland_leistung ) {
				return array(
					'category' => 'O',
					'rate'     => 0.0,
					'reason'   => self::REASON_NOT_SUBJECT,
				);
			}
			return array(
				'category' => 'G',
				'rate'     => 0.0,
				'reason'   => self::REASON_EXPORT,
			);
		}

		// Paket 4 (LGP-6007-032, LGP-5055-005, LGP-0302-001, [833]): Der Shop SAGT die Lage eines inlaendischen
		// Nullsatzes - je Steuerklasse in den Einstellungen (`format.nullsatz`), die Differenzbesteuerung am Artikel
		// (Germanized). Mit ihr entsteht der richtige Buchstabe mit seinem Grund; ohne sie bleibt Z (unten).
		if ( null !== $lage ) {
			if ( 'differenz' === $lage['lage'] ) {
				return self::differenz();
			}
			if ( 'befreit' === $lage['lage'] && '' !== trim( $lage['grund'] ) ) {
				return array(
					'category' => 'E',
					'rate'     => 0.0,
					'reason'   => trim( $lage['grund'] ),
					'code'     => null,
					'aus_lage' => true,
				);
			}
			if ( '13b' === $lage['lage'] ) {
				return array(
					'category' => 'AE',
					'rate'     => 0.0,
					'reason'   => self::REASON_REVERSE_CHARGE_INLAND,
					'code'     => self::CODE_REVERSE_CHARGE,
					'aus_lage' => true,
				);
			}
		}

		/*
		 * Inlaendischer Nullsatz: Kategorie Z (zero rated), NICHT S mit Satz
		 * 0 - BR-S-05 ist darauf fatal (Befund D-4). BR-Z-10 verbietet hier
		 * jeden Befreiungsgrund, also traegt Z keinen.
		 *
		 * BEFUND P-8-052 (Restliste R-092): Hier stand „Real case: § 12
		 * Abs. 3 UStG". Das ist EINE von VIER Rechtslagen, und der Satz gab
		 * sie als die Erklaerung aus:
		 *
		 *   - § 19 UStG (Kleinunternehmer) - eine Befreiung, kein Satz von
		 *     null. Faellt oben in den Zweig `E` mit Befreiungsgrund.
		 *   - § 12 Abs. 3 UStG (Photovoltaik) - ein echter Steuersatz von
		 *     null: steuerbar und steuerpflichtig, nur eben mit 0 %. Das
		 *     ist Z.
		 *   - § 4 UStG (Heilbehandlung, Bildung, Finanzumsaetze) - steuerbar,
		 *     aber befreit. Fachlich E, und § 14 Abs. 4 Nr. 8 UStG verlangt
		 *     dann den Hinweis auf die Befreiung.
		 *   - § 25a UStG (Differenzbesteuerung) - fachlich ebenfalls E, mit
		 *     dem Hinweis auf die Sonderregelung.
		 *
		 * WARUM ZWEI DAVON TROTZDEM Z BEKOMMEN, und zwar nicht aus
		 * Bequemlichkeit: Das Plugin sieht von einer Bestellung den
		 * Steuersatz, das Lieferland und das Kleinunternehmer-Kennzeichen.
		 * Welcher Paragraph hinter einem 0-%-Satz steht, steht in
		 * WooCommerce nirgends. BR-E-10 VERLANGT fuer E einen
		 * Befreiungsgrund - als Text oder als Code. Ein E ohne Grund waere
		 * ein formal ungueltiges Dokument, und einen Grund zu erfinden waere
		 * schlimmer als keiner. Z ist damit der einzige Buchstabe, den
		 * dieser Zweig ohne eine Rechtsaussage vergeben kann, die er nicht
		 * hat.
		 *
		 * Die Kanzlei erfaehrt es trotzdem: Das Begleitblatt nennt seit
		 * P-9-067 alle vier Lagen zu den Nullsatz-Zeilen des Stapels.
		 * (Seit Paket 4 sagt der Shop die Lage - der Zweig darueber.)
		 */
		return array(
			'category' => 'Z',
			'rate'     => 0.0,
			'reason'   => null,
		);
	}

	/**
	 * Tax rate of an order item from its applied tax data.
	 *
	 * Befund P-8-013: Die Signatur liess die BASISKLASSE herein, und
	 * `get_taxes()` steht nicht darauf. Ein `WC_Order_Item_Coupon` oder
	 * `WC_Order_Item_Tax` waere hier ein fataler Fehler gewesen, und die
	 * Signatur lud dazu ein. Der Docblock nennt jetzt die drei Arten, die
	 * diese Methode wirklich rechnen kann; die Methode ist `private`, also
	 * sieht jeder Pruefer jeden Aufrufer.
	 *
	 * @param \WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $item       Line/shipping/fee item.
	 * @param array<int,float>                                                  $rate_by_id Rate id -> percent.
	 */
	private static function item_rate( \WC_Order_Item $item, array $rate_by_id ): float {
		$taxes = $item->get_taxes();
		foreach ( (array) ( $taxes['total'] ?? array() ) as $rate_id => $amount ) {
			if ( '' !== (string) $amount && isset( $rate_by_id[ (int) $rate_id ] ) ) {
				return $rate_by_id[ (int) $rate_id ];
			}
		}
		return 0.0;
	}

	/**
	 * Das Netto einer Position je Steuersatz (Paket 4, LGP-1010-004, LGP-5055-004, LGP-0223-013).
	 *
	 * WooCommerce besteuert Versand „anteilig“ (Germanized, WooCommerce selbst bei manchen Versandklassen) und eine
	 * Gebuehr ueber einen gemischten Korb zu mehreren Saetzen und speichert je Satz nur die STEUER. Die Rechnung nahm
	 * bisher den hoechsten Satz fuer das ganze Netto: 10 € Versand zu 19 % und 7 % stand als 10 € zu 19 % da, die
	 * Steuergruppen passten nicht mehr zu ihrer Steuer (BR-S-08/BR-CO-17), und der Kunde zog die falsche Vorsteuer.
	 * Die Buchung teilt seit Befund A1-10 nach der Steuer jedes Satzes (`OrderSnapshots::split_by_tax()`), einen
	 * Nachlass seit LGP-0223-003 mit seinem steuerfreien Rest (`rabatt_anteile()`) - dieselbe Regel hier, ein Rechner.
	 *
	 * @param array<int|string, mixed> $steuer  rate_id => Steuer der Position, wie WooCommerce sie speichert.
	 * @param array<int, float>        $saetze  rate_id => Steuersatz in Prozent.
	 * @param string                   $netto   Netto der Position.
	 * @param bool                     $gebuehr Eine Gebuehr: ein Nachlass behaelt seinen steuerfreien Rest wie in der Buchung.
	 * @return array<int, array{cents: int, rate: float, rest?: bool}> Je Satz ein Anteil in Cent; ihre Summe ist das Netto in
	 *                                                               Cent. `rest` traegt der unversteuerte Rest eines Nachlasses.
	 */
	public static function anteile( array $steuer, array $saetze, string $netto, bool $gebuehr ): array {
		$applied = array();
		foreach ( $steuer as $rate_id => $betrag ) {
			if ( '' !== (string) $betrag && isset( $saetze[ (int) $rate_id ] ) ) {
				$applied[ (int) $rate_id ] = Money::to_scaled( $betrag, Money::SUBCENT_SCALE );
			}
		}
		$cents    = Money::to_cents( $netto );
		$item_net = Money::to_scaled( $netto, Money::SUBCENT_SCALE );
		// Auch mit EINEM Satz - die Buchung fragt `rabatt_anteile()`
		// fuer jede negative Gebuehr, hier stand die Frage erst ab zwei Saetzen. Fall d2 (Rabatt -20,00 mit -1,90 Steuer
		// ueber 19-%-Ware und eine unversteuerte Position) stand ganz bei 19 %, Basis 80,00 zu 17,10 Steuer, und die
		// Laufzeitpruefung verweigerte die Rechnung.
		$rabatt = $gebuehr && $item_net < 0 && array() !== $applied ? \Saldofest\Export\OrderSnapshots::rabatt_anteile( $applied, $saetze, $item_net ) : null;
		if ( null === $rabatt && count( $applied ) < 2 ) {
			$rate = array() === $applied ? 0.0 : (float) $saetze[ (int) array_key_first( $applied ) ];
			return array(
				array(
					'cents' => $cents,
					'rate'  => $rate,
				),
			);
		}
		$teile = array();
		$rest  = null;
		if ( null !== $rabatt ) {
			foreach ( $rabatt['saetze'] as $rate_id => $share ) {
				$teile[] = array( (float) $saetze[ $rate_id ], $share );
			}
			// Der unversteuerte Rest - `from_snapshot()` gibt ihn einem Mehrzweck-Gutschein anteilig (Schlusspruefung SP2).
			$rest    = count( $teile );
			$teile[] = array( 0.0, (int) $rabatt['rest'] );
		} else {
			foreach ( \Saldofest\Export\OrderSnapshots::split_by_tax( $applied, $saetze, $item_net ) as $rate_id => $share ) {
				$teile[] = array( (float) $saetze[ $rate_id ], $share );
			}
		}
		// Je Anteil auf den Cent - der Rundungsrest geht an den groessten, damit die Anteile zusammen das Netto bleiben.
		$aus     = array();
		$groesst = 0;
		$summe   = 0;
		foreach ( $teile as $i => list( $rate, $share ) ) {
			$aus[ $i ] = array(
				'cents' => Money::scaled_to_cents( (int) $share, Money::SUBCENT_SCALE ),
				'rate'  => $rate,
			);
			$summe    += $aus[ $i ]['cents'];
			$groesst   = abs( $aus[ $i ]['cents'] ) > abs( $aus[ $groesst ]['cents'] ) ? $i : $groesst;
		}
		$aus[ $groesst ]['cents'] += $cents - $summe;
		if ( null !== $rest ) {
			$aus[ $rest ]['rest'] = true;
		}
		return array_values( array_filter( $aus, static fn( array $anteil ): bool => 0 !== $anteil['cents'] ) );
	}

	/**
	 * Ob unter den Steuerzeilen einer Bestellung Steuer eines anderen Staats steht: ein Satz mit Steuer, dessen Land
	 * WooCommerce als anderen Staat als Deutschland fuehrt. Ein Satz ohne sicheres Land (ein Satz fuer alle Laender, eine
	 * Momentaufnahme ohne Land) zaehlt wie in der Buchung nach seiner Zahl, also als deutscher.
	 *
	 * @param array<int, array<string, mixed>> $taxes Die Steuerzeilen der Momentaufnahme (`snapshot()`).
	 */
	private static function auslaendische_steuer( array $taxes ): bool {
		foreach ( $taxes as $tax ) {
			$land   = strtoupper( trim( (string) ( $tax['land'] ?? '' ) ) );
			$steuer = Money::to_cents( $tax['tax_total'] ?? '0' ) + Money::to_cents( $tax['shipping_tax_total'] ?? '0' );
			if ( '' !== $land && 'DE' !== $land && $steuer > 0 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Ein Freitext aus der Bestellung, so wie ihn eine Rechnung tragen kann (Paket 4, LGP-1007-010, LGP-5006-009,
	 * LGP-0314-004, LGP-0230-008, LGP-1010-009).
	 *
	 * Namen, Merkmale, Firma und Anschrift kamen roh in die Rechnung. Ein Steuerzeichen (Words manueller Zeilenumbruch,
	 * ein Seitenvorschub) machte das XML ungueltig, und die Rechnung blieb mit einer englischen Parsermeldung haengen; ein
	 * Nullbyte kuerzte den Namen still im XML, waehrend das PDF ihn ganz druckte; kaputtes UTF-8 aus einem Import hielt die
	 * Rechnung an; „Schwarz &amp;amp; Weiss“ stand so auf dem Beleg; ein Text aus Leerzeichen wurde ein leeres Element, das
	 * XRechnung ablehnt. Der Buchungsstapel bereinigt dieselben Texte seit Befund A-10 - jetzt auch die Rechnung.
	 *
	 * @param mixed $wert Der Text, wie WooCommerce ihn liefert.
	 */
	public static function text( $wert ): string {
		$text = (string) $wert;
		if ( 1 !== preg_match( '//u', $text ) ) {
			// Kein gueltiges UTF-8: ein Import aus einer Latin-1-Quelle. Gerettet wird nach Windows-1252, dem Zeichensatz,
			// den solche Quellen fast immer meinen.
			$text = function_exists( 'mb_convert_encoding' )
				? (string) mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' )
				: (string) iconv( 'Windows-1252', 'UTF-8//IGNORE', $text );
		}
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- ohne WordPress (Proben) dieselbe Regel.
		// Zweimal: Ein Shop, der beim Speichern schon kodierte, liefert `&amp;amp;`.
		for ( $runde = 0; $runde < 2; $runde++ ) {
			if ( false !== strpos( $text, '&' ) ) {
				$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Wofuer der Nullsatz einer Position im Inland steht - oder null fuer den Vorschlag Z (Paket 4, LGP-6007-032).
	 *
	 * Ein Artikel, den Germanized als differenzbesteuert fuehrt, ist es; sonst sagt es die Einstellung je Steuerklasse
	 * (`format.nullsatz`, `Admin\NullsatzFeld`). Die Lage wirkt nur, wo `category()` beim inlaendischen Nullsatz ankommt.
	 *
	 * @param array<string, mixed> $item     Eine Position der Momentaufnahme.
	 * @param array<string, mixed> $settings InvoiceSettings::all().
	 * @return array{lage: string, grund: string}|null
	 */
	private static function lage( array $item, array $settings ): ?array {
		if ( true === ( $item['differenz'] ?? false ) ) {
			return array(
				'lage'  => 'differenz',
				'grund' => '',
			);
		}
		$eintrag = $settings['format']['nullsatz'][ (string) ( $item['tax_class'] ?? '' ) ] ?? null;
		if ( ! is_array( $eintrag ) || 'z' === (string) ( $eintrag['lage'] ?? 'z' ) ) {
			return null;
		}
		return array(
			'lage'  => (string) $eintrag['lage'],
			'grund' => (string) ( $eintrag['grund'] ?? '' ),
		);
	}

	/**
	 * Ob ein Produkt als differenzbesteuert gekennzeichnet ist (Germanized, `_differential_taxation`; wie
	 * `Checks\Shopfakten::differenzbesteuert()` - Produkt oder Variante).
	 *
	 * @param mixed $product Das Produkt der Position.
	 */
	private static function differenzbesteuert( $product ): bool {
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		foreach ( array_filter( array( (int) $product->get_id(), (int) $product->get_parent_id() ) ) as $id ) {
			if ( 'yes' === (string) get_post_meta( $id, '_differential_taxation', true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Was vor der Ausstellung erstattet wurde (Paket 4, LGP-0295-007).
	 *
	 * WooCommerce fuehrt eine Erstattung als eigenes Objekt; Positionen und Summe der Bestellung bleiben stehen. Die
	 * Rechnung baute aus genau diesen Werten - ein Artikel, der nicht lieferbar war und vor dem Abschluss erstattet
	 * wurde, stand mit vollem Betrag und voller Steuer darauf, und eine Berichtigung gab es im Plugin nicht. Jetzt:
	 *
	 * - Eine Erstattung ueber Positionen mindert diese Positionen (Menge, Netto, Steuer je Satz) - die Werte, die
	 *   WooCommerce an der Erstattung gespeichert hat, ueber `_refunded_item_id` an ihrer Originalposition.
	 * - Ein Betrag ohne Positionen (Kulanz) wird je Satz ein Nachlass - aufgeteilt von derselben Regel wie in der
	 *   Buchung (`OrderSnapshots::refund_rate_split()`, [807]); ein Rechner.
	 * - Laesst sich ein Betrag keinem Satz zuordnen (dieselbe Lage, die in der Buchung R3 ist), nennt das
	 *   `ohne_aufteilung`, und die Laufzeitpruefung haelt die Rechnung an, statt sie falsch auszustellen.
	 *
	 * @param \WC_Order         $order      Die Bestellung.
	 * @param array<int, float> $rate_by_id rate_id => Steuersatz in Prozent.
	 * @return array{je_position: array<int, array{menge: float, netto: int, steuer: array<int, int>}>, steuer_je_satz: array<int, int>, betraege: array<int, array{datum: string, teile: array<int, array{cents: int, rate: float}>}>, ohne_aufteilung: array<int, string>}
	 */
	private static function erstattet( \WC_Order $order, array $rate_by_id ): array {
		$aus = array(
			'je_position'     => array(),
			'steuer_je_satz'  => array(),
			'betraege'        => array(),
			'ohne_aufteilung' => array(),
		);
		foreach ( $order->get_refunds() as $refund ) {
			$datum  = (string) self::berlin_day( $refund->get_date_created() );
			$posten = $refund->get_items( array( 'line_item', 'fee', 'shipping' ) );
			if ( array() === $posten ) {
				$teile = \Saldofest\Export\OrderSnapshots::refund_rate_split( $refund, $order );
				if ( null === $teile ) {
					$aus['ohne_aufteilung'][] = $datum;
					continue;
				}
				$betrag = array(
					'datum' => $datum,
					'teile' => array(),
				);
				foreach ( $teile as $teil ) {
					$rate              = self::rate4( (float) $teil['rate_percent'] );
					$betrag['teile'][] = array(
						'cents' => (int) $teil['amount_cents'] - (int) $teil['tax_cents'],
						'rate'  => $rate,
					);
					$rate_id           = array_search( $rate, $rate_by_id, true );
					if ( false !== $rate_id && 0 !== (int) $teil['tax_cents'] ) {
						$aus['steuer_je_satz'][ (int) $rate_id ] = ( $aus['steuer_je_satz'][ (int) $rate_id ] ?? 0 ) + (int) $teil['tax_cents'];
					}
				}
				$aus['betraege'][] = $betrag;
				continue;
			}
			$brutto = 0;
			/**
			 * Befund P-8-013, Erstattungsseite: dieselbe Klammer wie in `OrderSnapshots::refund_rate_split()`.
			 *
			 * @var \WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $posten_item
			 */
			foreach ( $posten as $posten_item ) {
				$id     = (int) $posten_item->get_meta( '_refunded_item_id' );
				$bisher = $aus['je_position'][ $id ] ?? array(
					'menge'  => 0.0,
					'netto'  => 0,
					'steuer' => array(),
				);
				foreach ( (array) ( $posten_item->get_taxes()['total'] ?? array() ) as $rate_id => $wert ) {
					if ( '' === (string) $wert ) {
						continue;
					}
					$bisher['steuer'][ (int) $rate_id ]      = ( $bisher['steuer'][ (int) $rate_id ] ?? 0 ) + Money::to_scaled( $wert, Money::SUBCENT_SCALE );
					$aus['steuer_je_satz'][ (int) $rate_id ] = ( $aus['steuer_je_satz'][ (int) $rate_id ] ?? 0 ) - Money::to_cents( $wert );
					$brutto                                 += Money::to_cents( $wert );
				}
				$bisher['menge']          += (float) $posten_item->get_quantity();
				$bisher['netto']          += Money::to_cents( $posten_item->get_total() );
				$brutto                   += Money::to_cents( $posten_item->get_total() );
				$aus['je_position'][ $id ] = $bisher;
			}
			// Was die Erstattung ueber ihre Positionen hinaus erstattet, sagt keinem Satz, wem es gehoert.
			if ( abs( abs( Money::to_cents( $refund->get_amount() ) ) + $brutto ) > count( $posten ) ) {
				$aus['ohne_aufteilung'][] = $datum;
			}
		}
		return $aus;
	}

	/**
	 * Steuer und Netto einer Versand- oder Gebuehrenposition nach den Erstattungen vor der Ausstellung (LGP-0295-007).
	 *
	 * @param \WC_Order_Item_Fee|\WC_Order_Item_Shipping $item      Die Position.
	 * @param array<string, mixed>                       $erstattet Was `erstattet()` gefunden hat.
	 * @return array{0: array<int|string, mixed>, 1: string} Steuer je rate_id und Netto, wie WooCommerce sie schreibt.
	 */
	private static function nach_erstattung( \WC_Order_Item $item, array $erstattet ): array {
		$steuer  = (array) ( $item->get_taxes()['total'] ?? array() );
		$zurueck = $erstattet['je_position'][ (int) $item->get_id() ] ?? null;
		if ( null === $zurueck ) {
			return array( $steuer, Money::decimal( $item->get_total() ) );
		}
		foreach ( $steuer as $rate_id => $wert ) {
			if ( '' !== (string) $wert ) {
				$steuer[ $rate_id ] = number_format( ( Money::to_scaled( $wert, Money::SUBCENT_SCALE ) + (int) ( $zurueck['steuer'][ (int) $rate_id ] ?? 0 ) ) / ( 10 ** Money::SUBCENT_SCALE ), Money::SUBCENT_SCALE, '.', '' );
			}
		}
		return array( $steuer, number_format( ( Money::to_cents( $item->get_total() ) + (int) $zurueck['netto'] ) / 100, 2, '.', '' ) );
	}

	/**
	 * Der Name einer Position, die zu mehreren Saetzen auf der Rechnung steht: „Versandkosten (19 %)“.
	 *
	 * @param string $name    Name der Position.
	 * @param float  $rate    Steuersatz in Prozent.
	 * @param bool   $mehrere Ob dieselbe Position zu mehreren Saetzen auf der Rechnung steht.
	 */
	private static function mit_satz( string $name, float $rate, bool $mehrere ): string {
		if ( ! $mehrere ) {
			return $name;
		}
		return sprintf( '%s (%s %%)', $name, rtrim( rtrim( number_format( $rate, 2, ',', '' ), '0' ), ',' ) );
	}

	/**
	 * Zahlungsangaben und Summen einer Stornorechnung (Paket 4, LGP-0427-010). Rein bis auf die Uebersetzung.
	 *
	 * Der Storno spiegelte die Zahlungsangaben seiner Rechnung: „Zahlung erfolgte über …“, bei Ueberweisung das Konto
	 * des Haendlers mit Code 58 - auf einer Gutschrift (381) ist das Zahlungskonto aber das des Empfaengers der Zahlung,
	 * also des Kaeufers, und Verbraucher lasen den Beleg als neue Forderung. Jetzt: kein Konto des Haendlers (Code 1),
	 * keine Anzahlung, der Betrag als Zahlbetrag der Gutschrift (BR-CO-16), und ein Satz, was mit dem Geld geschieht -
	 * so, wie die Referenzfaelle 15 und 22 es zeigen.
	 *
	 * @param array<string, mixed> $data       Die Daten des Stornos (gespiegelt oder neu gelesen).
	 * @param string               $aufgehoben Nummer der aufgehobenen Rechnung.
	 * @param bool|null            $bezahlt    Ob die Bestellung heute bezahlt ist; null ohne Bestellung.
	 * @param bool|null            $erstattet  Ob ihr Betrag erstattet ist; null ohne Bestellung.
	 * @return array<string, mixed>
	 */
	public static function als_storno( array $data, string $aufgehoben, ?bool $bezahlt, ?bool $erstattet ): array {
		$totals  = (array) ( $data['totals'] ?? array() );
		$prepaid = (int) ( $totals['prepaid_cents'] ?? 0 );
		// Eine Rechnung, die bei Ausstellung offen war (Nachnahme, Kauf auf Rechnung), kann seither bezahlt sein.
		$gezahlt = $prepaid > 0 || true === $bezahlt;

		$totals['payable_cents'] = (int) ( $totals['payable_cents'] ?? 0 ) + $prepaid;
		unset( $totals['prepaid_cents'], $totals['karte_cents'] );
		$data['totals'] = $totals;

		if ( ! $gezahlt ) {
			$satz = sprintf( 'Die Forderung aus Rechnung %s entfällt; es ist nichts zu zahlen.', $aufgehoben );
		} elseif ( true === $erstattet ) {
			$satz = 'Der gezahlte Betrag wird erstattet.';
		} else {
			// Ein Storno zur Berichtigung (neue Anschrift, geaenderte Bestellung) erstattet nichts - der Betrag gehoert dann
			// zur neuen Rechnung. Der Satz verspricht nicht, was nicht feststeht.
			$satz = 'Bereits gezahlte Beträge werden erstattet oder mit einer neuen Rechnung zu dieser Bestellung verrechnet.';
		}
		$data['payment'] = array(
			'means_code'     => '1',
			'iban'           => null,
			'account_holder' => null,
			'terms_text'     => $satz,
		);
		return $data;
	}

	/**
	 * Payment block per the frozen means-code list (68 PSP, 58 SEPA + IBAN, 10 cash on delivery, 20 cheque,
	 * 1 not defined).
	 *
	 * Paket 4 (LGP-1010-005, LGP-5150-007, LGP-2395-002): Der Satz folgt dem Zahlstand - „Zahlung erfolgte über …“ nur,
	 * wenn sie erfolgt ist; eine offene Rechnung sagt, dass sie zu zahlen ist. Ein Kontoinhaber steht nur neben einem
	 * Konto (ohne IBAN beschrieb er unter Code 68 ein Konto, das es nicht gibt), und ein leerer Zahlartentitel hinterlaesst
	 * keinen Satzrest.
	 *
	 * @param array<string, mixed> $order     Order snapshot.
	 * @param array<string, mixed> $issuer    Issuer settings.
	 * @param string|null          $zahlstand 'bezahlt', 'offen' oder null (aeltere Momentaufnahme: wie bisher).
	 * @return array<string, mixed>
	 */
	private static function payment( array $order, array $issuer, ?string $zahlstand = null ): array {
		$gateway = (string) ( $order['payment_method'] ?? '' );
		$kind    = PaymentGateways::kind( $gateway );
		if ( PaymentGateways::is_psp( $kind ) ) {
			$code = '68';
			$iban = null;
		} elseif ( 'bacs' === $gateway ) {
			$code = '58';
			$iban = $issuer['iban'];
		} elseif ( in_array( strtolower( $gateway ), self::KAUF_AUF_RECHNUNG, true ) && '' !== trim( (string) ( $issuer['iban'] ?? '' ) ) ) {
			// Paket 4 (LGP-0267-003): Kauf auf Rechnung heisst: der Kunde ueberweist - mit dem Konto des Haendlers auf der
			// Rechnung (SEPA-Ueberweisung, 58). Bisher Code 1 ohne Konto, gerade fuer Geschaeftskunden und Behoerden.
			$code = '58';
			$iban = $issuer['iban'];
		} elseif ( 'cod' === strtolower( $gateway ) ) {
			// Nachnahme: bar bei Lieferung (UNTDID 4461: 10).
			$code = '10';
			$iban = null;
		} elseif ( 'cheque' === strtolower( $gateway ) ) {
			$code = '20';
			$iban = null;
		} else {
			$code = '1';
			$iban = null;
		}
		// Paket 4 (LGP-0267-003): Eine Zahlart, die Saldofest nicht kennt - ein weiteres Rechnungskauf-Plugin -, ordnet
		// der Filter zu. '58' bringt das Konto des Haendlers auf die Rechnung, aber nur, wenn es eins gibt (BR-61).
		// Lastschrift (59) bietet er bewusst nicht an: Sie verlangt Mandatsreferenz und belastetes Konto (BG-19), die
		// Saldofest nicht kennt.
		if ( function_exists( 'apply_filters' ) ) {
			$gefiltert = apply_filters( 'saldofest_zahlungsmittel', $code, $gateway );
			if ( is_string( $gefiltert ) && $gefiltert !== $code && in_array( $gefiltert, self::ZAHLUNGSMITTEL, true ) ) {
				$konto = '' !== trim( (string) ( $issuer['iban'] ?? '' ) );
				$code  = '58' !== $gefiltert || $konto ? $gefiltert : '1';
				$iban  = '58' === $code ? $issuer['iban'] : null;
			}
		}
		$titel = trim( (string) ( $order['payment_title'] ?? '' ) );
		$text  = (string) ( $issuer['payment_terms_text'] ?? '' );
		$terms = '' === $titel
			? str_replace( array( ' über {Zahlart}', '{Zahlart}' ), '', $text )
			: str_replace( '{Zahlart}', $titel, $text );
		if ( 'offen' === $zahlstand ) {
			if ( 'cod' === strtolower( $gateway ) ) {
				$terms = 'Zahlbar bei Lieferung (Nachnahme).';
			} elseif ( '' !== $titel ) {
				$terms = sprintf( 'Zahlbar ohne Abzug über %s.', $titel );
			} else {
				$terms = 'Zahlbar ohne Abzug.';
			}
		}
		$zahlung = array(
			'means_code'     => $code,
			'iban'           => $iban,
			'account_holder' => null !== $iban ? $issuer['account_holder'] : null,
			'terms_text'     => $terms,
		);
		// Paket 4 (Zweig oberflaeche, Durchsicht): Das Feld BIC stand in den Einstellungen und auf keiner Rechnung (BT-86).
		// Nur neben einem Konto und nur, wenn es eine gibt - die Vergleichsdateien bleiben, wie sie sind.
		$bic = strtoupper( str_replace( ' ', '', (string) ( $issuer['bic'] ?? '' ) ) );
		if ( null !== $iban && '' !== $bic ) {
			$zahlung['bic'] = $bic;
		}
		return $zahlung;
	}
}
