<?php
/**
 * Pure mapping layer: neutral invoice data -> CII XML via the scoped
 * horstoeko/zugferd library (Blaupause 5.9.5). Knows neither WordPress nor
 * WooCommerce; the WP-facing Issuer feeds it, the einvoice test suite feeds
 * it fixture JSON.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

use Saldofest\Extf\TextRules;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- pure layer without WordPress: typed developer-facing errors; the WP layer maps their codes to escaped German UI copy.

use Saldofest\Vendor\horstoeko\stringmanagement\PathUtils;
use Saldofest\Vendor\horstoeko\zugferd\ZugferdDocumentBuilder;
use Saldofest\Vendor\horstoeko\zugferd\ZugferdProfiles;
use Saldofest\Vendor\horstoeko\zugferd\ZugferdSettings;

/**
 * Builds EN 16931 (ZUGFeRD 2.5) and XRechnung 3.0.2 CII documents.
 *
 * Input schema (all amounts integer cents, "Bauauftrag: Cent-genau oder
 * gar nicht") - every key this class reads (Paket 4, LGP-0229-014: the list
 * was missing seven of them):
 *
 *   number, type_code ('380'|'381'), issue_date 'YYYY-MM-DD', currency,
 *   order_number (BT-14), buyer_order_reference (BT-13)|null,
 *   buyer_reference (BT-10, Leitweg-ID or agreed reference)|null,
 *   preceding_invoice {number, date}|null, notes string[],
 *   seller {company, street, postcode, city, country, vat_id, tax_number,
 *           email, phone, contact_name},
 *   buyer {name, street, postcode, city, country, state?, vat_id, email,
 *          company?, contact_name?},
 *   ship_to {name, street, postcode, city, country, state?}|null,
 *   delivery_date 'YYYY-MM-DD'|null,
 *   billing_period {start, end}|null,
 *   positions [{name, quantity, unit, unit_price_cents,
 *               unit_price_basis_qty, net_cents, tax_category, tax_rate,
 *               sku?, attributes? [{name, value}]}],
 *   allowances [{amount_cents, tax_category, tax_rate, reason}],
 *   taxes [{category, rate, basis_cents, tax_cents, exemption_reason,
 *           exemption_reason_code}],
 *   totals {line_net_cents, allowance_cents, net_cents, tax_cents,
 *           gross_cents, payable_cents, prepaid_cents, rounding_cents},
 *   payment {means_code, iban, account_holder, terms_text, reference?}
 */
final class CiiBuilder {

	public const PROFILE_ZUGFERD   = 'zugferd';
	public const PROFILE_XRECHNUNG = 'xrechnung';

	/**
	 * Die Region einer Anschrift (Bundesstaat, Provinz) - BT-54 beim Kaeufer, BT-79 bei der Lieferung; null, wo es keine
	 * gibt, damit Dateien ohne Region Byte fuer Byte bleiben, was sie waren (Paket 4, LGP-0427-004).
	 *
	 * @param array<string, mixed> $anschrift Kaeufer oder Lieferanschrift der neutralen Daten.
	 */
	private static function region( array $anschrift ): ?string {
		$region = trim( (string) ( $anschrift['state'] ?? '' ) );
		return '' === $region ? null : $region;
	}

	/**
	 * Der Steuersatz einer Position oder eines Abschlags - bei O keiner (Paket 4, LGP-0295-001).
	 *
	 * EN 16931 BR-O-05 bis -07: Eine Position, ein Abschlag oder ein Zuschlag „nicht steuerbar“ traegt keinen Satz
	 * (BT-152, BT-96, BT-103). Der amtliche Pruefsatz (FX-SCH-A-000248) lehnte fixture-34 (damals fixture-30) mit „0“ ab.
	 *
	 * @param string $kategorie Steuerkategorie.
	 * @param float  $satz      Satz in Prozent.
	 */
	private static function satz( string $kategorie, float $satz ): ?float {
		return 'O' === $kategorie ? null : $satz;
	}

	/**
	 * Traegt die Rechnung die Kategorie O - eine im Inland nicht steuerbare Leistung (Paket 4, LGP-0295-001)?
	 *
	 * @param array<string, mixed> $data Neutrale Rechnungsdaten.
	 */
	private static function hat_kategorie_o( array $data ): bool {
		foreach ( (array) ( $data['taxes'] ?? array() ) as $gruppe ) {
			if ( 'O' === (string) ( $gruppe['category'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Compile-cache directory for the library's JMS serializer metadata:
	 * cuts both time and the additional memory of one generation sharply
	 * (performance budget 8.2). Optional - without it every run parses the
	 * metadata YAML cold.
	 *
	 * @param string $dir Writable directory.
	 */
	public static function set_cache_dir( string $dir ): void {
		\Saldofest\Vendor\horstoeko\zugferd\ZugferdSettings::setSerializerCacheDirectory( $dir );
	}

	/**
	 * Render the CII XML for one document.
	 *
	 * @param array<string, mixed> $data    Neutral invoice data (schema above).
	 * @param string               $profile self::PROFILE_ZUGFERD or ..._XRECHNUNG.
	 * @return string UTF-8 XML bytes.
	 *
	 * @throws \InvalidArgumentException On an unknown profile.
	 */
	public static function build( array $data, string $profile ): string {
		/*
		 * Paket 4 (LGP-0229-005, LGP-1010-008): Die Bibliothek schreibt jede Menge mit ihrer Vorgabe von zwei
		 * Nachkommastellen - 1,255 kg standen als „1.26“ im XML, 0,004 Stueck als „0.00“, waehrend das Blatt „1,26“
		 * druckte und der Zeilenbetrag zur wirklichen Menge gehoerte. Die Stellenzahl folgt jetzt der Menge, die sie
		 * braucht (hoechstens sechs, mindestens die zwei, mit denen jeder Referenzfall gebaut ist), fuer das ganze
		 * Dokument - die Einstellung der Bibliothek gilt nur waehrend dieses einen Schreibens.
		 */
		$stellen = 2;
		foreach ( (array) ( $data['positions'] ?? array() ) as $position ) {
			$stellen = max(
				$stellen,
				self::quantity_decimals( (float) ( $position['quantity'] ?? 0 ) ),
				self::quantity_decimals( (float) ( $position['unit_price_basis_qty'] ?? 1 ) )
			);
		}
		$vorher = ZugferdSettings::getQuantityDecimals();
		ZugferdSettings::setQuantityDecimals( $stellen );
		try {
			return self::builder( $data, $profile )->getContent();
		} finally {
			ZugferdSettings::setQuantityDecimals( $vorher );
		}
	}

	/**
	 * Wie viele Nachkommastellen eine Menge braucht - fuer das XML und fuer das Blatt (Paket 4, LGP-0229-005).
	 *
	 * Die kleinste Zahl von 0 bis 6, mit der die Menge geschrieben wieder sie selbst ist. Gefragt wird der Schreiber
	 * (`number_format()`), kein eigenes Runden: eine Regel fuer den geschriebenen Wert.
	 *
	 * @param float $quantity Menge.
	 */
	public static function quantity_decimals( float $quantity ): int {
		for ( $stellen = 0; $stellen < 6; $stellen++ ) {
			if ( abs( (float) number_format( $quantity, $stellen, '.', '' ) - $quantity ) < 0.0000001 ) {
				return $stellen;
			}
		}
		return 6;
	}

	/**
	 * Der Verwendungszweck einer Ueberweisung (BT-83) - oder null (Paket 4, LGP-0229-016).
	 *
	 * Wer per Ueberweisung zahlt, braucht einen Verwendungszweck, sonst ordnet der Haendler den Eingang von Hand zu.
	 * Die Rechnung nannte keinen, weder im XML noch auf dem Blatt. Gilt fuer die Ueberweisung (Code 58 und 30) mit
	 * Konto; der Zweck ist, was die Daten nennen, sonst die Rechnungsnummer. Eine Stornorechnung fordert nichts an,
	 * eine bezahlte Rechnung auch nicht.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 */
	public static function payment_reference( array $data ): ?string {
		$payment = (array) ( $data['payment'] ?? array() );
		if ( '381' === (string) ( $data['type_code'] ?? '380' )
			|| (int) ( $data['totals']['payable_cents'] ?? 0 ) <= 0
			|| ! in_array( (string) ( $payment['means_code'] ?? '' ), array( '30', '58' ), true )
			|| '' === trim( (string) ( $payment['iban'] ?? '' ) ) ) {
			return null;
		}
		$zweck = trim( (string) ( $payment['reference'] ?? '' ) );
		if ( '' === $zweck ) {
			$zweck = trim( (string) ( $data['number'] ?? '' ) );
		}
		return '' === $zweck ? null : $zweck;
	}

	/**
	 * The populated library builder.
	 *
	 * Paket 4 (LGP-0229-023): nur noch fuer `build()`. Die PDF bettet die fertigen Bytes ein, nicht ein zweites Mal
	 * dieses Objekt (`PdfRenderer::render()`).
	 *
	 * @param array<string, mixed> $data    Neutral invoice data (schema above).
	 * @param string               $profile self::PROFILE_ZUGFERD or ..._XRECHNUNG.
	 *
	 * @throws \InvalidArgumentException On an unknown profile.
	 */
	private static function builder( array $data, string $profile ): ZugferdDocumentBuilder {
		$doc = ZugferdDocumentBuilder::createNew( self::profile_id( $profile ) );

		$doc->setDocumentInformation(
			(string) $data['number'],
			(string) $data['type_code'],
			new \DateTime( (string) $data['issue_date'] ),
			(string) ( $data['currency'] ?? 'EUR' )
		);

		if ( isset( $data['buyer_reference'] ) && '' !== $data['buyer_reference'] ) {
			$doc->setDocumentBuyerReference( (string) $data['buyer_reference'] );
		}

		foreach ( (array) ( $data['notes'] ?? array() ) as $note ) {
			$doc->addDocumentNote( (string) $note );
		}

		$seller     = (array) $data['seller'];
		$seller_vat = (string) ( $seller['vat_id'] ?? '' );
		$seller_tax = (string) ( $seller['tax_number'] ?? '' );
		// Paket 4 (LGP-0295-001): Eine Rechnung mit der Kategorie O („nicht steuerbar“) traegt weder die USt-IdNr. des
		// Verkaeufers noch die des Kaeufers (EN 16931 BR-O-02). Den Verkaeufer weist dann die Steuernummer aus (BT-32), und
		// als Kennung (BT-29, BR-CO-26) dient sie - oder, ohne Steuernummer, die USt-IdNr. als Kennung, nicht als BT-31.
		$nicht_steuerbar = self::hat_kategorie_o( $data );
		$seller_kennung  = '' === $seller_vat && '' !== $seller_tax ? $seller_tax : null;
		if ( $nicht_steuerbar ) {
			$seller_kennung = '' !== $seller_tax ? $seller_tax : ( '' !== $seller_vat ? Identifiers::compact( $seller_vat ) : null );
			$seller_vat     = '';
		}
		// BR-CO-26 wants the supplier machine-identifiable: seller identifier
		// (BT-29), legal registration identifier (BT-30) AND/OR VAT
		// identifier (BT-31). A Kleinunternehmer usually has no VAT id, and
		// the tax number alone sits in BT-32, which the rule does not accept -
		// so every such invoice failed the official Schematron. Where there is
		// no VAT id, the tax number doubles as the seller identifier: it is an
		// official identifier of this seller, and § 14 Abs. 4 Nr. 2 UStG puts
		// it on the face of the invoice anyway.
		$doc->setDocumentSeller(
			(string) $seller['company'],
			$seller_kennung
		);
		$doc->setDocumentSellerAddress(
			(string) $seller['street'],
			null,
			null,
			(string) $seller['postcode'],
			(string) $seller['city'],
			(string) $seller['country']
		);
		// Paket 4 (LGP-0229-001): BR-CO-09 liest die ersten zwei Zeichen, wie sie im XML stehen - „de 123 456 789“
		// bestand die eigene Pruefung (die nach `Identifiers::compact()` urteilt) und fiel beim Empfaenger durch, weil
		// „de“ kein Kuerzel der Regel ist. Geschrieben wird die Kennung deshalb in der Form, die geprueft wurde: dieselbe
		// Nummer, ohne Trennzeichen, in Grossbuchstaben.
		if ( '' !== $seller_vat ) {
			$doc->addDocumentSellerTaxRegistration( 'VA', Identifiers::compact( $seller_vat ) );
		}
		if ( '' !== $seller_tax ) {
			$doc->addDocumentSellerTaxRegistration( 'FC', $seller_tax );
		}
		// BT-34 electronic address and BG-6 contact: mandatory for
		// XRechnung (BR-DE-2/5/6/7 per KoSIT validator), optional in the
		// EN 16931 profile - emitted whenever present (DECISIONS 17).
		if ( null !== ( $seller['email'] ?? null ) && '' !== $seller['email'] ) {
			$doc->setDocumentSellerCommunication( 'EM', (string) $seller['email'] );
		}
		$contact_name = (string) ( $seller['contact_name'] ?? '' );
		$phone        = (string) ( $seller['phone'] ?? '' );
		if ( '' !== $contact_name || '' !== $phone ) {
			$doc->setDocumentSellerContact(
				'' !== $contact_name ? $contact_name : (string) $seller['company'],
				null,
				'' !== $phone ? $phone : null,
				null,
				null !== ( $seller['email'] ?? null ) && '' !== $seller['email'] ? (string) $seller['email'] : null
			);
		}

		$buyer = (array) $data['buyer'];
		$doc->setDocumentBuyer( (string) $buyer['name'] );
		$doc->setDocumentBuyerAddress(
			(string) ( $buyer['street'] ?? '' ),
			null,
			null,
			(string) ( $buyer['postcode'] ?? '' ),
			(string) ( $buyer['city'] ?? '' ),
			Identifiers::country_code( (string) ( $buyer['country'] ?? '' ) ),
			self::region( $buyer )
		);
		// Paket 4 (LGP-0427-005, LGP-5152-008): Bestellt eine Firma, ist sie der Kaeufer (BT-44) und die Person, die
		// bestellt hat, sein Ansprechpartner (BT-56) - der Name ging bisher verloren.
		$ansprechpartner = trim( (string) ( $buyer['contact_name'] ?? '' ) );
		if ( '' !== $ansprechpartner ) {
			$doc->setDocumentBuyerContact( $ansprechpartner, null, null, null, null );
		}
		if ( ! $nicht_steuerbar && null !== ( $buyer['vat_id'] ?? null ) && '' !== $buyer['vat_id'] ) {
			$doc->addDocumentBuyerTaxRegistration( 'VA', Identifiers::compact( (string) $buyer['vat_id'] ) );
		}
		// BT-49 buyer electronic address (mandatory for XRechnung).
		// Paket 4 (LGP-0427-012): nur dort, wo sie gebraucht wird - in der XRechnung und fuer einen Geschaeftskunden mit
		// USt-IdNr. Im Profil EN 16931 ist sie frei; die E-Mail-Adresse jeder Privatkundin stand trotzdem in jeder Datei,
		// die der Haendler weitergibt (Art. 5 Abs. 1 lit. c DSGVO, Datenminimierung).
		$geschaeftlich = '' !== trim( (string) ( $buyer['vat_id'] ?? '' ) );
		if ( null !== ( $buyer['email'] ?? null ) && '' !== $buyer['email'] && ( self::PROFILE_XRECHNUNG === $profile || $geschaeftlich ) ) {
			$doc->setDocumentBuyerCommunication( 'EM', (string) $buyer['email'] );
		}

		/*
		 * Paket 4 (LGP-0309-009): Die Bestellnummer des SHOPS ist die Auftragsreferenz des Verkaeufers (BT-14). Sie stand
		 * als BT-13, die Bestellnummer des KAEUFERS - und ein Rechnungseingang, der BT-13 gegen seine eigenen
		 * Bestellungen abgleicht, fand eine Nummer, die er nie vergeben hat. BT-13 steht nur, wo der Kaeufer eine nennt.
		 */
		if ( isset( $data['order_number'] ) && '' !== (string) $data['order_number'] ) {
			$doc->setDocumentSellerOrderReferencedDocument( (string) $data['order_number'] );
		}
		if ( isset( $data['buyer_order_reference'] ) && '' !== trim( (string) $data['buyer_order_reference'] ) ) {
			$doc->setDocumentBuyerOrderReferencedDocument( trim( (string) $data['buyer_order_reference'] ) );
		}
		if ( isset( $data['preceding_invoice'] ) && is_array( $data['preceding_invoice'] ) ) {
			$doc->setDocumentInvoiceReferencedDocument(
				(string) $data['preceding_invoice']['number'],
				null,
				new \DateTime( (string) $data['preceding_invoice']['date'] )
			);
		}
		// BG-13 delivery information. Emitted only when the caller supplies
		// it, so documents without a delivery address stay byte-identical to
		// what they were before this block existed. BR-IC-12 makes the
		// country mandatory for an intra-community supply: without it every
		// such invoice is rejected (Befund D-3).
		$ship_to = self::written_ship_to( $data, $profile );
		if ( is_array( $ship_to ) ) {
			$doc->setDocumentShipTo( (string) ( $ship_to['name'] ?? '' ) );
			$doc->setDocumentShipToAddress(
				(string) ( $ship_to['street'] ?? '' ),
				null,
				null,
				(string) ( $ship_to['postcode'] ?? '' ),
				(string) ( $ship_to['city'] ?? '' ),
				Identifiers::country_code( (string) ( $ship_to['country'] ?? '' ) ),
				self::region( $ship_to )
			);
		}
		if ( isset( $data['delivery_date'] ) ) {
			$doc->setDocumentSupplyChainEvent( new \DateTime( (string) $data['delivery_date'] ) );
		}
		// BG-14 invoicing period; BR-IC-11 accepts it instead of BT-72.
		$period = $data['billing_period'] ?? null;
		if ( is_array( $period ) ) {
			$doc->setDocumentBillingPeriod(
				new \DateTime( (string) $period['start'] ),
				new \DateTime( (string) $period['end'] ),
				null
			);
		}

		$payment = (array) ( $data['payment'] ?? array() );
		$zweck   = self::payment_reference( $data );
		if ( null !== $zweck ) {
			$doc->setDocumentGeneralPaymentInformation( null, $zweck );
		}
		if ( isset( $payment['means_code'] ) && '' !== $payment['means_code'] ) {
			$doc->addDocumentPaymentMean(
				(string) $payment['means_code'],
				null,
				null,
				null,
				null,
				null,
				isset( $payment['iban'] ) ? (string) $payment['iban'] : null,
				isset( $payment['account_holder'] ) ? (string) $payment['account_holder'] : null,
				null,
				// Paket 4: die BIC des Haendlers (BT-86), wo die Einstellungen eine tragen.
				isset( $payment['bic'] ) && '' !== (string) $payment['bic'] ? (string) $payment['bic'] : null
			);
		}
		if ( isset( $payment['terms_text'] ) && '' !== $payment['terms_text'] ) {
			// Paket 4 (LGP-2225-001): Skonto-Angaben in der Form, die BR-DE-18 verlangt - jede in ihrer Zeile, mit dem
			// Umbruch danach. Das Einstellungsfeld kann keinen Umbruch speichern; `check_payment()` prueft denselben Text.
			$doc->addDocumentPaymentTerm( XRechnungRules::skonto_text( (string) $payment['terms_text'] ) );
		}

		$line = 0;
		foreach ( (array) $data['positions'] as $position ) {
			++$line;
			// unit_price_basis_qty > 1 expresses "price per N units" for
			// line nets that do not divide evenly into a cent unit price
			// (BT-149); amounts stay exactly WooCommerce's.
			$basis_qty = (float) ( $position['unit_price_basis_qty'] ?? 1 );
			// Paket 4 (LGP-0229-020): Artikelnummer (BT-155) und Merkmale (BG-32) eigene Felder, wo die Daten sie nennen -
			// ein Rechnungseingang ordnet nach der Nummer zu, nicht nach einem Namen, der sie irgendwo enthaelt.
			$sku = trim( (string) ( $position['sku'] ?? '' ) );
			$doc->addNewPosition( (string) $line )
				->setDocumentPositionProductDetails( (string) $position['name'], null, '' === $sku ? null : $sku );
			foreach ( (array) ( $position['attributes'] ?? array() ) as $merkmal ) {
				$name = trim( (string) ( $merkmal['name'] ?? '' ) );
				$wert = trim( (string) ( $merkmal['value'] ?? '' ) );
				if ( '' !== $name && '' !== $wert ) {
					$doc->addDocumentPositionProductCharacteristic( $name, $wert );
				}
			}
			$doc
				->setDocumentPositionNetPrice(
					self::amount( (int) $position['unit_price_cents'] ),
					1.0 === $basis_qty ? null : $basis_qty,
					1.0 === $basis_qty ? null : (string) ( $position['unit'] ?? 'C62' )
				)
				->setDocumentPositionQuantity( (float) $position['quantity'], (string) ( $position['unit'] ?? 'C62' ) )
				->addDocumentPositionTax(
					(string) $position['tax_category'],
					'VAT',
					self::satz( (string) $position['tax_category'], (float) $position['tax_rate'] )
				)
				->setDocumentPositionLineSummation( self::amount( (int) $position['net_cents'] ) );
		}

		foreach ( (array) ( $data['allowances'] ?? array() ) as $allowance ) {
			$doc->addDocumentAllowanceCharge(
				self::amount( (int) $allowance['amount_cents'] ),
				false,
				(string) $allowance['tax_category'],
				'VAT',
				self::satz( (string) $allowance['tax_category'], (float) $allowance['tax_rate'] ),
				null,
				null,
				null,
				null,
				null,
				null,
				(string) ( $allowance['reason'] ?? 'Gutschein' )
			);
		}

		foreach ( (array) $data['taxes'] as $tax ) {
			$doc->addDocumentTax(
				(string) $tax['category'],
				'VAT',
				self::amount( (int) $tax['basis_cents'] ),
				self::amount( (int) $tax['tax_cents'] ),
				(float) $tax['rate'],
				isset( $tax['exemption_reason'] ) ? (string) $tax['exemption_reason'] : null,
				isset( $tax['exemption_reason_code'] ) ? (string) $tax['exemption_reason_code'] : null
			);
		}

		$totals    = (array) $data['totals'];
		$allowance = (int) ( $totals['allowance_cents'] ?? 0 );
		$prepaid   = (int) ( $totals['prepaid_cents'] ?? 0 );
		// Befund C2-08: the eighth argument is BT-114, the rounding amount,
		// and it was passed as `null` while up to half a cent per position
		// was moved into the largest position instead - silently, on the
		// document the customer receives. BR-CO-16 is where it belongs:
		// Zahlbetrag = Brutto - Anzahlung + Rundung.
		$rounding = (int) ( $totals['rounding_cents'] ?? 0 );
		$doc->setDocumentSummation(
			self::amount( (int) $totals['gross_cents'] ),
			self::amount( (int) ( $totals['payable_cents'] ?? $totals['gross_cents'] ) ),
			self::amount( (int) $totals['line_net_cents'] ),
			0.0,
			self::amount( $allowance ),
			self::amount( (int) $totals['net_cents'] ),
			self::amount( (int) $totals['tax_cents'] ),
			0 === $rounding ? null : self::amount( $rounding ),
			0 === $prepaid ? null : self::amount( $prepaid )
		);

		return $doc;
	}

	/**
	 * Die Lieferanschrift, die das XML wirklich traegt - oder null (Paket 4, LGP-0295-013).
	 *
	 * Die XRechnung verlangt fuer eine Lieferanschrift Ort und PLZ (BR-DE-10/11). Eine Bestellung mit nur virtuellen
	 * Artikeln traegt in WooCommerce oft eine Lieferanschrift, die nur aus einem Land besteht; sie sagt nichts und hielte
	 * die XRechnung an. Sie wird dort deshalb weggelassen - ausser bei einer innergemeinschaftlichen Lieferung, die das
	 * Lieferland braucht (BR-IC-12): Dann meldet `XRechnungRules::check_addresses()` die Luecke. Im Profil EN 16931 gilt
	 * keine solche Regel, und die Anschrift bleibt, wie sie war.
	 *
	 * @param array<string, mixed> $data    Neutral invoice data.
	 * @param string               $profile self::PROFILE_*.
	 * @return array<string, mixed>|null
	 */
	public static function written_ship_to( array $data, string $profile ): ?array {
		$ship_to = $data['ship_to'] ?? null;
		if ( ! is_array( $ship_to ) ) {
			return null;
		}
		if ( self::PROFILE_XRECHNUNG !== $profile
			|| '' !== trim( (string) ( $ship_to['city'] ?? '' ) )
			|| '' !== trim( (string) ( $ship_to['postcode'] ?? '' ) ) ) {
			return $ship_to;
		}
		foreach ( (array) ( $data['taxes'] ?? array() ) as $tax ) {
			if ( 'K' === (string) ( $tax['category'] ?? '' ) ) {
				return $ship_to;
			}
		}
		return null;
	}

	/**
	 * The library's profile id for one of our two profile names.
	 *
	 * @param string $profile self::PROFILE_ZUGFERD or ..._XRECHNUNG.
	 *
	 * @throws \InvalidArgumentException On an unknown profile.
	 */
	public static function profile_id( string $profile ): int {
		if ( self::PROFILE_ZUGFERD === $profile ) {
			return ZugferdProfiles::PROFILE_EN16931;
		}
		if ( self::PROFILE_XRECHNUNG === $profile ) {
			return ZugferdProfiles::PROFILE_XRECHNUNG_3;
		}
		throw new \InvalidArgumentException( "Unknown e-invoice profile: {$profile}" );
	}

	/**
	 * Schema of a profile, taken from the library's own profile definition
	 * instead of a hard-coded file name. Befund D-2: the runtime check used
	 * one fixed path for both profiles, so the XRechnung was never validated
	 * against anything - and a wired path can drift when the library moves.
	 *
	 * @param string $profile self::PROFILE_ZUGFERD or ..._XRECHNUNG.
	 *
	 * @throws \InvalidArgumentException On an unknown profile.
	 */
	public static function xsd_path( string $profile ): string {
		$definition = ZugferdProfiles::PROFILEDEF[ self::profile_id( $profile ) ];
		return PathUtils::combineAllPaths( ZugferdSettings::getSchemaDirectory(), (string) $definition['xsdfilename'] );
	}

	/**
	 * Integer cents to the float the library expects (exact for 2 decimals).
	 *
	 * @param int $cents Amount in cents.
	 */
	private static function amount( int $cents ): float {
		// Befund A22b-01: hier stand `round( $cents / 100, 2 )`, und das ist
		// die schwerste der sieben Stellen - JEDER Geldbetrag der E-Rechnung
		// geht durch sie, und was sie liefert, steht danach im XML. Ganze
		// Cent durch 100 sind zwar nie ein Grenzfall der Vorrundung, aber
		// eine Regel, die an sechs Stellen gilt und an der siebten nicht,
		// ist keine Regel - sie ist eine Gewohnheit mit einer Ausnahme, und
		// die Ausnahme steht dort, wo es am meisten kostet.
		return (float) ( TextRules::round_half_away_from_zero( $cents ) / 100 );
	}
}
