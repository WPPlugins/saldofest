<?php
/**
 * Runtime validation before any number is drawn (Blaupause 5.9.8, level 2).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

defined( 'ABSPATH' ) || exit;

/**
 * Pure checks over the neutral invoice data plus the generated XML:
 * (a) XSD via DOMDocument::schemaValidate, (b) mandatory fields of 5.9.4
 * with a plain-language message each, (b2) no negative amounts (BR-27),
 * (c) sum equations with zero cent tolerance, (d) category consistency. Any
 * finding means F-E01: no number, no dispatch, the draft stays.
 */
final class RuntimeChecks {

	/**
	 * The VAT category letters Saldofest produces, from the frozen code list
	 * (fixtures/einvoice/provenance/ZugferdDutyTaxFeeCategories.php).
	 */
	// Paket 4 (LGP-0295-001): O - eine im Inland nicht steuerbare Leistung ins Drittland (BR-O-*).
	public const CATEGORIES = array( 'S', 'Z', 'E', 'G', 'K', 'AE', 'O' );

	/**
	 * Bis zu diesem Bruttobetrag ist eine Rechnung im Inland eine Kleinbetragsrechnung (§ 33 UStDV): Sie nennt den
	 * Empfaenger nicht, und die E-Rechnungspflicht gilt fuer sie nicht. `is_small_amount()` prueft danach, und jeder
	 * Satz, der die Grenze nennt, nimmt sie von hier.
	 */
	public const KLEINBETRAG_CENTS = 25000;

	/**
	 * Run all levels for one profile.
	 *
	 * Befund D-2: the schema path used to be wired to the ZUGFeRD file and
	 * the XRechnung was never checked against anything. The profile now
	 * decides which schema is used - taken from the library's own profile
	 * definition, so it cannot drift - and which extra rule set applies.
	 *
	 * @param array<string, mixed> $data    Neutral invoice data (CiiBuilder schema).
	 * @param string               $xml     Generated CII XML.
	 * @param string               $profile CiiBuilder::PROFILE_*.
	 * @return array<int, array{code: string, field: string, message: string}> Findings; empty = passed.
	 */
	public static function run( array $data, string $xml, string $profile ): array {
		// Paket 4 (LGP-0324-002): Ein Zeichen, das XML 1.0 nicht traegt, zerbricht die Datei - und die Pruefung meldete
		// dann „nicht wohlgeformt (Zeile 21, Spalte 21 …)“ ueber eine Datei, die der Haendler nie sieht. Steht ein solches
		// Zeichen in den Daten, nennt die Pruefung das Feld, aus dem es kam; der Parserfehler daraus sagt nichts Neues.
		$zeichen  = self::check_characters( $data );
		$findings = array_merge(
			array() === $zeichen ? self::check_xsd( $xml, CiiBuilder::xsd_path( $profile ) ) : $zeichen,
			self::check_required( $data ),
			self::check_dates( $data ),
			self::check_identifiers( $data ),
			self::check_signs( $data ),
			self::check_currency( $data ),
			self::check_sums( $data ),
			self::check_categories( $data ),
			self::check_lage( $data )
		);
		if ( CiiBuilder::PROFILE_XRECHNUNG === $profile ) {
			// Paket 4 (LGP-1010-007): Eine Luecke, die schon die allgemeine Pruefung meldet, steht nicht ein zweites Mal
			// da - fehlte der Ort, las der Haendler zwei Saetze fuer ein Feld.
			$felder = array_column( $findings, 'field' );
			foreach ( XRechnungRules::run( $data ) as $befund ) {
				if ( ! in_array( $befund['field'], $felder, true ) ) {
					$findings[] = $befund;
				}
			}
		}
		return $findings;
	}

	/**
	 * Jeder Text der Rechnung ist gueltiges UTF-8 aus Zeichen, die XML 1.0 traegt (Paket 4, LGP-0324-002).
	 *
	 * Die Bibliothek schreibt Texte ungeprueft in den Baum. Ein Name mit einem einzelnen Latin-1-Byte („M\xFCller“ aus
	 * einem alten Import) oder ein Steuerzeichen aus einer kopierten Artikelbezeichnung ergibt eine Datei, die kein
	 * Empfaenger oeffnet. Erlaubt sind TAB, LF, CR und alles ab U+0020 ausser den Ersatzhaelften und U+FFFE/U+FFFF.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_characters( array $data ): array {
		$findings = array();
		$walk     = static function ( array $node, string $pfad ) use ( &$walk, &$findings ): void {
			foreach ( $node as $key => $value ) {
				$feld = '' === $pfad ? (string) $key : $pfad . '.' . ( is_int( $key ) ? (string) ( $key + 1 ) : (string) $key );
				if ( is_array( $value ) ) {
					$walk( $value, $feld );
					continue;
				}
				if ( ! is_string( $value ) || '' === $value ) {
					continue;
				}
				if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
					$grund = __( 'eine ungültige Zeichenkodierung', 'saldofest' );
				} elseif ( 1 === preg_match( '/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', $value, $treffer ) ) {
					/* translators: %s: Unicode code point like U+0001 */
					$grund = sprintf( __( 'ein unsichtbares Steuerzeichen (%s)', 'saldofest' ), sprintf( 'U+%04X', (int) mb_ord( $treffer[0], 'UTF-8' ) ) );
				} else {
					continue;
				}
				$findings[] = array(
					'code'    => 'characters',
					'field'   => self::field_of( $feld ),
					'message' => str_starts_with( $feld, 'seller.' ) || 'footer_text' === $feld
						? sprintf(
							/* translators: 1: name of the field, 2: what is wrong with the character */
							__( 'In Ihren Rechnungsangaben steht im Feld „%1$s“ %2$s, das eine E-Rechnung nicht tragen kann. Geben Sie den Text dort neu ein; danach lässt sich die Rechnung ausstellen.', 'saldofest' ),
							self::field_label( $feld ),
							$grund
						)
						: sprintf(
							/* translators: 1: name of the field, 2: what is wrong with the character */
							__( 'In der Bestellung steht im Feld „%1$s“ %2$s, das eine E-Rechnung nicht tragen kann. Öffnen Sie die Bestellung und geben Sie den Text dort neu ein; danach lässt sich die Rechnung ausstellen.', 'saldofest' ),
							self::field_label( $feld ),
							$grund
						),
				);
			}
		};
		$walk( $data, '' );
		return $findings;
	}

	/**
	 * Der Feldschluessel eines Befunds - in der Form, die die uebrigen Regeln benutzen (`issuer.…` fuer Ihre Angaben).
	 *
	 * @param string $pfad Pfad in den neutralen Daten, z. B. `seller.company` oder `positions.2.name`.
	 */
	private static function field_of( string $pfad ): string {
		return str_starts_with( $pfad, 'seller.' ) ? 'issuer.' . substr( $pfad, 7 ) : $pfad;
	}

	/**
	 * Wie das Feld fuer den Haendler heisst.
	 *
	 * @param string $pfad Pfad in den neutralen Daten.
	 */
	private static function field_label( string $pfad ): string {
		if ( 1 === preg_match( '/^positions\.(\d+)\./', $pfad, $nummer ) ) {
			/* translators: %d: number of the line item */
			return sprintf( __( 'Position %d', 'saldofest' ), (int) $nummer[1] );
		}
		$namen = array(
			'seller.company'      => __( 'Firmenname', 'saldofest' ),
			'seller.street'       => __( 'Straße und Hausnummer', 'saldofest' ),
			'seller.postcode'     => __( 'PLZ', 'saldofest' ),
			'seller.city'         => __( 'Ort', 'saldofest' ),
			'seller.email'        => __( 'Rechnungs-E-Mail-Adresse', 'saldofest' ),
			'seller.phone'        => __( 'Telefonnummer', 'saldofest' ),
			'seller.contact_name' => __( 'Ansprechpartner', 'saldofest' ),
			'footer_text'         => __( 'Rechnungs-Fußtext', 'saldofest' ),
			'buyer_reference'     => __( 'Käuferreferenz', 'saldofest' ),
			'buyer.company'       => __( 'Firmenname des Käufers', 'saldofest' ),
		);
		if ( isset( $namen[ $pfad ] ) ) {
			return $namen[ $pfad ];
		}
		switch ( (string) strtok( $pfad, '.' ) ) {
			case 'buyer':
				return __( 'Rechnungsadresse', 'saldofest' );
			case 'ship_to':
				return __( 'Lieferadresse', 'saldofest' );
			case 'payment':
				return __( 'Zahlungsbedingung', 'saldofest' );
			case 'allowances':
				return __( 'Rabatt oder Gutschein', 'saldofest' );
			default:
				return $pfad;
		}
	}

	/**
	 * (a) Schema validation of the generated XML.
	 *
	 * @param string $xml      Generated XML.
	 * @param string $xsd_path Profile XSD path.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_xsd( string $xml, string $xsd_path ): array {
		// Befund A09-08: Die Fehlersammlung wurde erst NACH `loadXML()`
		// eingeschaltet. Der Parserfehler - die einzige Angabe, mit der
		// jemand etwas anfangen kann - war damit weg, und uebrig blieb "Das
		// erzeugte XML ist nicht wohlgeformt.": ein Satz ohne Zeile, ohne
		// Spalte, ohne Ursache, ueber eine Datei, die der Haendler nicht
		// sieht. Sie wird jetzt VORHER eingeschaltet.
		$previous = \libxml_use_internal_errors( true );
		\libxml_clear_errors();
		$dom = new \DOMDocument();
		if ( ! $dom->loadXML( $xml ) ) {
			$message = __( 'Das erzeugte XML ist nicht wohlgeformt.', 'saldofest' );
			foreach ( \libxml_get_errors() as $error ) {
				/* translators: 1: line number, 2: column number, 3: message of the XML parser */
				$vorlage = __( 'Das erzeugte XML ist nicht wohlgeformt (Zeile %1$d, Spalte %2$d: %3$s).', 'saldofest' );
				$message = sprintf( $vorlage, (int) $error->line, (int) $error->column, trim( $error->message ) );
				break;
			}
			\libxml_clear_errors();
			\libxml_use_internal_errors( $previous );
			return array(
				array(
					'code'    => 'xsd',
					'field'   => 'xml',
					'message' => $message,
				),
			);
		}
		$valid    = $dom->schemaValidate( $xsd_path );
		$findings = array();
		if ( ! $valid ) {
			/* translators: %s: message of the XML schema validator */
			$vorlage = __( 'Schemaprüfung: %s', 'saldofest' );
			foreach ( \libxml_get_errors() as $error ) {
				$findings[] = array(
					'code'    => 'xsd',
					'field'   => 'xml',
					'message' => sprintf( $vorlage, trim( $error->message ) ),
				);
			}
		}
		\libxml_clear_errors();
		\libxml_use_internal_errors( $previous );
		return $findings;
	}

	/**
	 * (b) Mandatory content of Blaupause 5.9.4, one plain message per gap.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_required( array $data ): array {
		$findings = array();
		$add      = static function ( string $field, string $message ) use ( &$findings ): void {
			$findings[] = array(
				'code'    => 'required',
				'field'   => $field,
				'message' => $message,
			);
		};

		$seller = (array) ( $data['seller'] ?? array() );
		// Befund P-5-005: Hier stand „Der vollständige Name des Ausstellers
		// fehlt." — das Wort der Norm. Auf keinem Bildschirm dieses Plugins
		// heißt der Händler „Aussteller"; dort heißt er „Sie", und diese
		// Felder heißen „Firmenname", „Straße und Hausnummer", „PLZ",
		// „Ort". Der Weg dorthin steht jetzt in der Zwischenzeile über der
		// Gruppe (`InvoiceTab::render_drafts()`), nicht sechzehnmal im Satz.
		foreach ( array(
			'company'  => __( 'Ihr Firmenname fehlt in Ihren Rechnungsangaben.', 'saldofest' ),
			'street'   => __( 'Ihre Straße und Hausnummer fehlen in Ihren Rechnungsangaben.', 'saldofest' ),
			'postcode' => __( 'Ihre PLZ fehlt in Ihren Rechnungsangaben.', 'saldofest' ),
			'city'     => __( 'Ihr Ort fehlt in Ihren Rechnungsangaben.', 'saldofest' ),
			'country'  => __( 'Ihr Land fehlt in Ihren Rechnungsangaben.', 'saldofest' ),
		) as $key => $message ) {
			if ( '' === trim( (string) ( $seller[ $key ] ?? '' ) ) ) {
				$add( "issuer.{$key}", $message );
			}
		}
		$vat = trim( (string) ( $seller['vat_id'] ?? '' ) );
		$tax = trim( (string) ( $seller['tax_number'] ?? '' ) );
		if ( '' === $vat && '' === $tax ) {
			$add( 'issuer.vat_id', __( 'Eine Rechnung braucht entweder Ihre Umsatzsteuer-Identifikationsnummer oder Ihre Steuernummer; in Ihren Rechnungsangaben steht keine von beiden.', 'saldofest' ) );
		}

		if ( '' === trim( (string) ( $data['number'] ?? '' ) ) ) {
			$add( 'number', __( 'Zu dieser Rechnung wurde keine Rechnungsnummer gebildet. Das Nummernkreis-Muster in Ihren Rechnungsangaben ergibt keine Nummer — prüfen Sie es dort.', 'saldofest' ) );
		}
		if ( '' === trim( (string) ( $data['issue_date'] ?? '' ) ) ) {
			$add( 'issue_date', __( 'Das Rechnungsdatum fehlt. Eine Rechnung muss ihren Ausstellungstag tragen (§ 14 Abs. 4 Nr. 3 UStG); Saldofest setzt ihn selbst — bleibt der Punkt bestehen, melden Sie sich beim Support.', 'saldofest' ) );
		}
		if ( '' === trim( (string) ( $data['delivery_date'] ?? '' ) ) ) {
			$add( 'delivery_date', __( 'Der Liefer-/Leistungszeitpunkt fehlt. Saldofest nimmt dafür das Zahlungsdatum der Bestellung, ersatzweise das Bestelldatum — öffnen Sie die Bestellung und prüfen Sie diese beiden Daten.', 'saldofest' ) );
		}

		$buyer       = (array) ( $data['buyer'] ?? array() );
		$kleinbetrag = self::is_small_amount( $data );
		if ( '' === trim( (string) ( $buyer['name'] ?? '' ) ) ) {
			$add(
				'buyer.name',
				$kleinbetrag
					// Paket 4 (LGP-5053-015): Bis 250 € verlangt das Gesetz keinen Empfaenger (§ 33 UStDV) - die E-Rechnung
					// aber einen Namen (EN 16931, BT-44). Der Satz nennt den Grund, der fuer diesen Betrag gilt.
					? sprintf(
						/* translators: %s: the limit of a small-amount invoice, e.g. "250 €" */
						__( 'Der Name des Rechnungsempfängers fehlt. Auch eine Rechnung bis %s nennt in der E-Rechnung einen Empfänger – ergänzen Sie den Namen in der Bestellung.', 'saldofest' ),
						\Saldofest\Money::format_eur_ganz( self::KLEINBETRAG_CENTS )
					)
					: __( 'Der Name des Rechnungsempfängers fehlt. Eine Rechnung muss den Empfänger benennen (§ 14 Abs. 4 Nr. 1 UStG) — ergänzen Sie die Rechnungsadresse in der Bestellung.', 'saldofest' )
			);
		}

		/*
		 * BEFUND M-8: DIE ZWEITE HAELFTE DESSELBEN SATZES FEHLTE.
		 *
		 * Vom Aussteller verlangt die Schleife darueber fuenf Felder -
		 * Firmenname, Strasse, PLZ, Ort, Land. Vom Empfaenger verlangte sie
		 * zwei: Name und Land. § 14 Abs. 4 Nr. 1 UStG, den die Meldung eine
		 * Zeile weiter oben selbst zitiert, macht diesen Unterschied nicht:
		 * verlangt ist „der vollstaendige Name UND DIE VOLLSTAENDIGE
		 * ANSCHRIFT ... des Leistungsempfaengers".
		 *
		 * Die Lage entsteht ohne Zutun: WooCommerce sammelt die
		 * Rechnungsadresse nur, wenn der Kassenvorgang danach fragt. Ein
		 * Shop mit ausschliesslich virtuellen Artikeln blendet die
		 * Adressfelder oft aus; eine im Backend angelegte, eine importierte
		 * und eine ueber die REST-API erzeugte Bestellung tragen ohnehin
		 * nur, was jemand eingetippt hat. `billing_country` steht dann
		 * trotzdem (die Steuer braucht es) - Strasse, PLZ und Ort sind leer.
		 * Herausgekommen ist ein Beleg mit „Max Mustermann, DE", den die
		 * Pruefung als gueltig durchliess: kein Vorsteuerabzug fuer den
		 * Kunden, ein Fund fuer die Betriebspruefung.
		 *
		 * DIE PLZ BLEIBT DRAUSSEN, und das ist kein Vergessen. Es gibt
		 * Laender ohne Postleitzahlen (Hongkong, die Vereinigten Arabischen
		 * Emirate, Panama); WooCommerce markiert das Feld dort selbst als
		 * nicht erforderlich. Eine Rechnung an einen solchen Kunden zu
		 * sperren hiesse, eine Wand fuer eine Bestellung zu bauen, an der
		 * nichts falsch ist - dieselbe Bauart wie Befund A22b-02. Strasse
		 * und Ort hat jede Anschrift der Welt, und genau sie fehlen in dem
		 * Fall, um den es geht: Sind die Adressfelder aus, sind alle drei
		 * zugleich leer.
		 *
		 * Paket 4 (LGP-5053-015): DIE ANSCHRIFT GILT UEBER 250 EURO. Eine Rechnung bis 250 € brutto ist eine
		 * Kleinbetragsrechnung (§ 33 UStDV): Sie nennt den leistenden Unternehmer, nicht den Empfaenger, und der
		 * Vorsteuerabzug bleibt (§ 35 Abs. 1 UStDV). Die E-Rechnungsnorm verlangt Strasse und Ort ebenfalls nicht (nur die
		 * XRechnung Ort und PLZ, `XRechnungRules`). Ein Shop mit digitalen Artikeln, der die Adressfelder ausblendet,
		 * bekam bisher keine einzige Rechnung. Ausgenommen bleiben, wie im Gesetz, innergemeinschaftliche Lieferungen und
		 * die Steuerschuld des Empfaengers (§ 33 Satz 3 UStDV) - und Kaeufer im Ausland, weil dort ein Fernverkauf
		 * (§ 3c UStG) von hier aus nicht sicher auszuschliessen ist.
		 */
		if ( ! $kleinbetrag ) {
			foreach ( array(
				'street' => sprintf(
					/* translators: %s: the limit of a small-amount invoice, e.g. "250 €" */
					__( 'Die Straße des Rechnungsempfängers fehlt. Eine Rechnung über mehr als %s muss die vollständige Anschrift des Empfängers tragen (§ 14 Abs. 4 Nr. 1 UStG) — ergänzen Sie die Rechnungsadresse in der Bestellung.', 'saldofest' ),
					\Saldofest\Money::format_eur_ganz( self::KLEINBETRAG_CENTS )
				),
				'city'   => sprintf(
					/* translators: %s: the limit of a small-amount invoice, e.g. "250 €" */
					__( 'Der Ort des Rechnungsempfängers fehlt. Eine Rechnung über mehr als %s muss die vollständige Anschrift des Empfängers tragen (§ 14 Abs. 4 Nr. 1 UStG) — ergänzen Sie die Rechnungsadresse in der Bestellung.', 'saldofest' ),
					\Saldofest\Money::format_eur_ganz( self::KLEINBETRAG_CENTS )
				),
			) as $key => $message ) {
				if ( '' === trim( (string) ( $buyer[ $key ] ?? '' ) ) ) {
					$add( "buyer.{$key}", $message );
				}
			}
		}

		/*
		 * Paket 4 (LGP-5152-008): Mit USt-IdNr. oder Kaeuferreferenz kauft eine Firma oder Behoerde - sie ist der
		 * Leistungsempfaenger (§ 14 Abs. 4 Nr. 1 UStG, BT-44), nicht die Person, die bestellt hat. Fehlt der Firmenname
		 * (ein Shop, der das Feld ausblendet; eine Bestellung aus dem Backend), lautete die Rechnung auf die Mitarbeiterin -
		 * die Behoerde weist sie zurueck, das Unternehmen bekommt keinen Vorsteuerabzug. Beide Kassen verlangen den Namen
		 * schon; hier faellt auf, was an ihnen vorbei entstand. Nur Daten aus einer Bestellung tragen `company`, und nur
		 * die Rechnung wird geprueft: Ein Storno spiegelt, was die Rechnung auswies.
		 */
		$firma_noetig = '' !== trim( (string) ( $buyer['vat_id'] ?? '' ) ) || '' !== trim( (string) ( $data['buyer_reference'] ?? '' ) );
		if ( $firma_noetig && array_key_exists( 'company', $buyer ) && '' === trim( (string) $buyer['company'] ) && '381' !== (string) ( $data['type_code'] ?? '' ) ) {
			$add( 'buyer.company', __( 'Die Bestellung nennt eine USt-IdNr. oder Käuferreferenz, aber keinen Firmennamen – die Rechnung lautete auf die Person, die bestellt hat, nicht auf die Firma oder Behörde. Tragen Sie in der Bestellung unter „Rechnungsadresse“ den Firmennamen ein. Kauft die Person als Einzelunternehmer unter eigenem Namen, tragen Sie diesen Namen dort ein.', 'saldofest' ) );
		}
		if ( '' === trim( (string) ( $buyer['country'] ?? '' ) ) ) {
			$add( 'buyer.country', __( 'Das Land der Rechnungsadresse fehlt. Ohne Land lässt sich nicht entscheiden, welche Umsatzsteuer gilt — ergänzen Sie es in der Bestellung.', 'saldofest' ) );
		}

		$positions = (array) ( $data['positions'] ?? array() );
		if ( array() === $positions ) {
			$add( 'positions', __( 'Diese Bestellung enthält keine Position, über die eine Rechnung lauten könnte. Öffnen Sie die Bestellung und prüfen Sie, ob die Artikel noch darin stehen.', 'saldofest' ) );
		}
		foreach ( $positions as $i => $position ) {
			$n = $i + 1;
			if ( '' === trim( (string) ( $position['name'] ?? '' ) ) ) {
				/* translators: %d: number of the line item */
				$vorlage = __( 'Position %d der Bestellung hat keine Bezeichnung. Eine Rechnung muss jede Leistung benennen (§ 14 Abs. 4 Nr. 5 UStG). Öffnen Sie die Bestellung und tragen Sie sie nach.', 'saldofest' );
				$add( "positions.{$n}.name", sprintf( $vorlage, (int) $n ) );
			}
			if ( (float) ( $position['quantity'] ?? 0 ) <= 0.0 ) {
				/* translators: %d: number of the line item */
				$vorlage = __( 'Position %d der Bestellung hat keine Menge. Eine Rechnung muss die Menge ausweisen (§ 14 Abs. 4 Nr. 5 UStG). Öffnen Sie die Bestellung und prüfen Sie diese Zeile.', 'saldofest' );
				$add( "positions.{$n}.quantity", sprintf( $vorlage, (int) $n ) );
			}
		}

		if ( array() === (array) ( $data['taxes'] ?? array() ) ) {
			$add( 'taxes', __( 'Zu dieser Bestellung fehlt die Aufteilung nach Steuersätzen — eine Rechnung muss ausweisen, welcher Betrag mit welchem Satz besteuert wurde. Öffnen Sie die Bestellung und prüfen Sie die Steuerzeilen.', 'saldofest' ) );
		}
		return $findings;
	}

	/**
	 * Ob die Rechnung eine Kleinbetragsrechnung sein darf (§ 33 UStDV; Paket 4, LGP-5053-015).
	 *
	 * Bis 250 € brutto, im Inland (Kaeufer im Land des Ausstellers) und nur mit Kategorien, fuer die § 33 gilt: S, Z, E.
	 * Innergemeinschaftliche Lieferung (K) und Steuerschuld des Empfaengers (AE) schliesst § 33 Satz 3 UStDV aus; die
	 * Ausfuhr (G) und jeder Kaeufer im Ausland bleiben bei der vollen Anschrift, weil sie dort Nachweis ist.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 */
	public static function is_small_amount( array $data ): bool {
		$gross = (int) ( $data['totals']['gross_cents'] ?? PHP_INT_MAX );
		if ( $gross > self::KLEINBETRAG_CENTS ) {
			return false;
		}
		$inland = strtoupper( trim( (string) ( $data['seller']['country'] ?? '' ) ) );
		$inland = '' === $inland ? 'DE' : $inland;
		$land   = strtoupper( trim( (string) ( $data['buyer']['country'] ?? '' ) ) );
		if ( $inland !== $land ) {
			return false;
		}
		$taxes = (array) ( $data['taxes'] ?? array() );
		foreach ( $taxes as $tax ) {
			if ( ! in_array( (string) ( $tax['category'] ?? '' ), array( 'S', 'Z', 'E' ), true ) ) {
				return false;
			}
		}
		return array() !== $taxes;
	}

	/**
	 * (b2) The two dates of one document (Befund A5-13; Paket 4, LGP-0229-015).
	 *
	 * Paket 4 (LGP-0229-015): Hier stand eine Sperre fuer jedes Leistungsdatum NACH dem Rechnungsdatum, mit dem Satz
	 * „Eine Leistung kann nicht nach der Rechnung liegen, die sie abrechnet“. Das Gesetz sieht es anders: Eine Rechnung
	 * vor der Leistung ist ein Regelfall (§ 14 Abs. 5 Satz 1 UStG), und anzugeben ist der Zeitpunkt der Lieferung, auch
	 * ein kuenftiger (§ 14 Abs. 4 Satz 1 Nr. 6 UStG) - bei Vorkasse geht die Ware nach der Rechnung hinaus. Die Sperre
	 * schuetzte die alte Datumswahl gegen ihre Berichtigung (DECISIONS [261], abgeloest).
	 *
	 * Was bleibt, ist die Frage, ob beide Daten Kalendertage sind: Ein Datum, das keines ist, laesst die Bibliothek
	 * mitten im Bau abbrechen, und der Haendler laese einen Satz ueber eine Ausnahme statt ueber seine Bestellung.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_dates( array $data ): array {
		$findings = array();
		foreach ( array( 'issue_date', 'delivery_date' ) as $key ) {
			$wert = trim( (string) ( $data[ $key ] ?? '' ) );
			if ( '' === $wert ) {
				// Ein fehlendes Feld gehoert check_required.
				continue;
			}
			$tag = \DateTimeImmutable::createFromFormat( '!Y-m-d', $wert );
			if ( false !== $tag && $tag->format( 'Y-m-d' ) === $wert ) {
				continue;
			}
			$findings[] = array(
				'code'    => 'dates',
				'field'   => $key,
				'message' => sprintf(
					/* translators: %s: the value that is not a date */
					__( 'Das Datum „%s“ dieser Rechnung ist kein gültiger Kalendertag. Öffnen Sie die Bestellung und prüfen Sie Bestell- und Zahlungsdatum; bleibt der Punkt bestehen, melden Sie sich beim Support.', 'saldofest' ),
					$wert
				),
			);
		}
		return $findings;
	}

	/**
	 * (b3) The identifiers a document carries (Befund A5-8).
	 *
	 * BR-CO-09 is FATAL in EN 16931: a VAT identifier without a country
	 * prefix makes the invoice one a receiver refuses. `grep BR-CO-09`
	 * over the whole tree returned nothing, on either side.
	 *
	 * The IBAN is not a norm rule - BT-84 is a plain string - and it is
	 * the one field on the page a customer ACTS on. A wrong check digit
	 * means the money goes nowhere, and the merchant learns it from the
	 * customer, weeks later. It blocks here for the same reason a missing
	 * one already blocks an XRechnung.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_identifiers( array $data ): array {
		$findings = array();
		$add      = static function ( string $field, string $message ) use ( &$findings ): void {
			$findings[] = array(
				'code'    => 'identifiers',
				'field'   => $field,
				'message' => $message,
			);
		};

		/*
		 * Das Land einer Anschrift kam ungeprueft aus WooCommerce - ein Kuerzel,
		 * das EN 16931 nicht kennt (WooCommerce fuehrt Kosovo als XK, die Norm als 1A), lehnt der Empfaenger ab (BR-CL-14).
		 * Zahlungsmittel und Befreiungsgruende kommen aus festen Listen; `IdentifierRulesTest` haelt sie gegen die Norm.
		 */
		$anschriften = array(
			'seller.country'  => (string) ( $data['seller']['country'] ?? '' ),
			'buyer.country'   => (string) ( $data['buyer']['country'] ?? '' ),
			'ship_to.country' => (string) ( is_array( $data['ship_to'] ?? null ) ? ( $data['ship_to']['country'] ?? '' ) : '' ),
		);
		foreach ( $anschriften as $feld => $land ) {
			if ( '' !== trim( $land ) && ! Identifiers::country_code_is_valid( $land ) ) {
				$add(
					$feld,
					sprintf(
						/* translators: %s: country code as stored in WooCommerce */
						__( 'Das Land „%s“ einer Anschrift steht nicht in der Länderliste der E-Rechnung (ISO 3166-1, EN 16931 BR-CL-14); der Empfänger würde die Rechnung ablehnen. Öffnen Sie die Bestellung und prüfen Sie das Land der Rechnungs- und der Lieferanschrift.', 'saldofest' ),
						$land
					)
				);
			}
		}

		// Paket 4 (LGP-5152-009, LGP-0229-019): je Ursache ein eigener Satz - ein falsches Kuerzel ist etwas anderes als
		// eine Ziffer zu viel, und wer am Praefix sucht, wenn die Laenge nicht stimmt, findet nichts. Das Normkuerzel steht
		// in Klammern am Ende statt mitten im Satz.
		$seller = (array) ( $data['seller'] ?? array() );
		$vat    = trim( (string) ( $seller['vat_id'] ?? '' ) );
		$fehler = '' === $vat || Identifiers::vat_id_is_valid( $vat ) ? null : Identifiers::vat_id_problem( $vat );
		if ( 'prefix' === $fehler ) {
			$add(
				'issuer.vat_id',
				sprintf(
					/* translators: %s: the entered VAT id */
					__( 'Ihre Umsatzsteuer-Identifikationsnummer (%s) beginnt nicht mit einem Länderkürzel wie DE. Ohne Kürzel weist ein Empfänger die Rechnung ab. Korrigieren Sie den Wert in Ihren Rechnungsangaben (EN 16931, BR-CO-09).', 'saldofest' ),
					$vat
				)
			);
		} elseif ( 'structure' === $fehler ) {
			$add(
				'issuer.vat_id',
				sprintf(
					/* translators: %s: the entered VAT id */
					__( 'Ihre Umsatzsteuer-Identifikationsnummer (%s) hat zu wenige oder zu viele Stellen oder enthält andere Zeichen als Buchstaben und Ziffern. Vergleichen Sie sie mit dem Bescheid des Bundeszentralamts für Steuern und korrigieren Sie sie in Ihren Rechnungsangaben.', 'saldofest' ),
					$vat
				)
			);
		}

		$buyer     = (array) ( $data['buyer'] ?? array() );
		$buyer_vat = trim( (string) ( $buyer['vat_id'] ?? '' ) );
		$fehler    = '' === $buyer_vat || Identifiers::vat_id_is_valid( $buyer_vat ) ? null : Identifiers::vat_id_problem( $buyer_vat );
		if ( 'prefix' === $fehler ) {
			$add(
				'buyer.vat_id',
				sprintf(
					/* translators: %s: the entered buyer VAT id */
					__( 'Die Umsatzsteuer-Identifikationsnummer des Käufers (%s) beginnt nicht mit einem Länderkürzel wie DE, AT oder FR. Sie kam so aus der Bestellung. Korrigieren Sie sie dort oder entfernen Sie sie – eine Rechnung ohne Käufer-USt-IdNr. ist zulässig, eine mit falscher nicht (EN 16931, BR-CO-09).', 'saldofest' ),
					$buyer_vat
				)
			);
		} elseif ( 'structure' === $fehler ) {
			$add(
				'buyer.vat_id',
				sprintf(
					/* translators: %s: the entered buyer VAT id */
					__( 'Die Umsatzsteuer-Identifikationsnummer des Käufers (%s) hat zu wenige oder zu viele Stellen oder enthält andere Zeichen als Buchstaben und Ziffern. Sie kam so aus der Bestellung. Korrigieren Sie sie dort oder entfernen Sie sie – eine Rechnung ohne Käufer-USt-IdNr. ist zulässig, eine mit falscher nicht.', 'saldofest' ),
					$buyer_vat
				)
			);
		}

		// Paket 4 (LGP-0313-003): Die Referenz steht mit der Rechnung in einer Spalte fuer 64 Zeichen. Laenger scheiterte
		// die Ausstellung als technischer Fehler (F-E02) - bei jedem Versuch wieder, mit dem Rat, es erneut zu versuchen.
		// Beide Kassen und das Bestellfeld begrenzen sie inzwischen; ein aelterer Wert faellt hier auf, mit dem Feld.
		$referenz = trim( (string) ( $data['buyer_reference'] ?? '' ) );
		if ( mb_strlen( $referenz ) > \Saldofest\Invoice\Triggers::REFERENZ_LAENGE ) {
			$add(
				'buyer_reference',
				sprintf(
					/* translators: 1: length of the reference, 2: maximum length */
					__( 'Die Käuferreferenz dieser Bestellung ist %1$s Zeichen lang; eine Rechnung nimmt höchstens %2$s auf. Kürzen Sie sie in der Bestellung (Feld „Käuferreferenz“) und wählen Sie danach „Erneut versuchen“.', 'saldofest' ),
					\Saldofest\Format::count( mb_strlen( $referenz ) ),
					\Saldofest\Format::count( \Saldofest\Invoice\Triggers::REFERENZ_LAENGE )
				)
			);
		}

		$payment = (array) ( $data['payment'] ?? array() );
		$iban    = trim( (string) ( $payment['iban'] ?? '' ) );
		if ( '' !== $iban && ! Identifiers::iban_is_valid( $iban ) ) {
			// Paket 4 (LGP-0229-019): „Ihre Pruefziffer“ las sich als die des Haendlers - gemeint ist die der IBAN.
			$add(
				'issuer.iban',
				__( 'Die IBAN in Ihren Rechnungsangaben stimmt nicht: Die Prüfziffer der IBAN geht nicht auf. Sie steht auf jeder Rechnung, die Sie schreiben, und Ihre Kunden überweisen darauf. Vergleichen Sie sie mit Ihrem Kontoauszug.', 'saldofest' )
			);
		}
		// Paket 4 (LGP-1010-002): Eine Ueberweisung ohne Konto ist nach EN 16931 kein gueltiger Zahlungsweg (BR-61: Code 30
		// oder 58 verlangt BT-84). Bisher pruefte nur das XRechnung-Profil das - die ZUGFeRD-Rechnung einer Vorkasse ohne
		// IBAN ging hinaus und fiel erst beim Empfaenger durch.
		if ( '' === $iban && in_array( (string) ( $payment['means_code'] ?? '' ), array( '30', '58' ), true ) ) {
			$add(
				'issuer.iban',
				__( 'Für Zahlungen per Überweisung braucht die Rechnung Ihre IBAN – sie fehlt in Ihren Rechnungsangaben. Tragen Sie sie unter E-Rechnung ein; danach lässt sich die Rechnung ausstellen.', 'saldofest' )
			);
		}
		return $findings;
	}

	/**
	 * (b4) No negative amount anywhere (Befund D-1).
	 *
	 * EN 16931 rule BR-27 is fatal: "The Item net price (BT-146) shall NOT be
	 * negative." A cancellation therefore carries type code 381 with POSITIVE
	 * amounts - the code expresses the reversal, not the sign. This check is
	 * the guard that keeps the old double negation from coming back.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_signs( array $data ): array {
		$findings = array();
		$fail     = static function ( string $field, string $message ) use ( &$findings ): void {
			$findings[] = array(
				'code'    => 'signs',
				'field'   => $field,
				'message' => $message,
			);
		};

		foreach ( (array) ( $data['positions'] ?? array() ) as $i => $position ) {
			$n = $i + 1;
			if ( (int) ( $position['unit_price_cents'] ?? 0 ) < 0 ) {
				/* translators: %d: number of the line item */
				$vorlage = __( 'Position %d hat einen negativen Einzelpreis. Eine Rechnung darf das nicht enthalten; eine Korrektur stellt Saldofest als Stornorechnung mit positiven Beträgen aus. Öffnen Sie die Bestellung und prüfen Sie diese Zeile.', 'saldofest' );
				$fail( "positions.{$n}.unit_price_cents", sprintf( $vorlage, (int) $n ) );
			}
			if ( (int) ( $position['net_cents'] ?? 0 ) < 0 ) {
				/* translators: %d: number of the line item */
				$vorlage = __( 'Position %d hat einen negativen Nettobetrag. Eine Rechnung darf das nicht enthalten; eine Korrektur stellt Saldofest als Stornorechnung mit positiven Beträgen aus. Öffnen Sie die Bestellung und prüfen Sie diese Zeile.', 'saldofest' );
				$fail( "positions.{$n}.net_cents", sprintf( $vorlage, (int) $n ) );
			}
		}
		foreach ( (array) ( $data['allowances'] ?? array() ) as $i => $allowance ) {
			$n = $i + 1;
			if ( (int) ( $allowance['amount_cents'] ?? 0 ) < 0 ) {
				/* translators: %d: number of the allowance */
				$vorlage = __( 'Der Abschlag %d ist negativ. Ein Abschlag wird mit positivem Betrag ausgewiesen; die Umkehr steckt in der Rechnungsart. Öffnen Sie die Bestellung und prüfen Sie Rabatte und Gutscheine.', 'saldofest' );
				$fail( "allowances.{$n}.amount_cents", sprintf( $vorlage, (int) $n ) );
			}
		}
		foreach ( (array) ( $data['taxes'] ?? array() ) as $i => $tax ) {
			$n = $i + 1;
			if ( (int) ( $tax['basis_cents'] ?? 0 ) < 0 || (int) ( $tax['tax_cents'] ?? 0 ) < 0 ) {
				/* translators: %d: number of the VAT breakdown row */
				$vorlage = __( 'Die USt-Aufschlüsselung %d enthält einen negativen Betrag. Auch eine Stornorechnung weist positive Beträge aus.', 'saldofest' );
				$fail( "taxes.{$n}", sprintf( $vorlage, (int) $n ) );
			}
		}
		// Befund P-5-004: Hier stand sechsmal ein halber Satz, an den eine
		// siebte Zeichenkette geklebt wurde („… ist negativ." . ' Auch eine
		// Stornorechnung …"). Ein Übersetzer bekam ein Fragment mit
		// führendem Leerzeichen und keinen Zusammenhang; in einer Sprache,
		// die anders baut, steht es am falschen Ende. Ein Satz ist eine
		// Zeichenkette.
		foreach ( array(
			'line_net_cents'  => __( 'Die Summe der Positionen dieser Bestellung ist negativ. Eine Rechnung weist positive Beträge aus; die Umkehr steckt in der Rechnungsart. Öffnen Sie die Bestellung und prüfen Sie Rabatte und Gutscheine.', 'saldofest' ),
			'allowance_cents' => __( 'Die Summe der Abschläge ist negativ. Ein Abschlag wird mit positivem Betrag ausgewiesen; die Umkehr steckt in der Rechnungsart. Öffnen Sie die Bestellung und prüfen Sie Rabatte und Gutscheine.', 'saldofest' ),
			'net_cents'       => __( 'Der Gesamtbetrag ohne Umsatzsteuer ist negativ. Auch eine Stornorechnung weist positive Beträge aus; die Umkehr steckt in der Rechnungsart.', 'saldofest' ),
			'tax_cents'       => __( 'Der Umsatzsteuerbetrag ist negativ. Auch eine Stornorechnung weist positive Beträge aus; die Umkehr steckt in der Rechnungsart.', 'saldofest' ),
			'gross_cents'     => __( 'Der Bruttobetrag ist negativ. Auch eine Stornorechnung weist positive Beträge aus; die Umkehr steckt in der Rechnungsart.', 'saldofest' ),
			'payable_cents'   => __( 'Der Zahlbetrag ist negativ. Auch eine Stornorechnung weist positive Beträge aus; die Umkehr steckt in der Rechnungsart.', 'saldofest' ),
		) as $key => $message ) {
			if ( (int) ( $data['totals'][ $key ] ?? 0 ) < 0 ) {
				$fail( "totals.{$key}", $message );
			}
		}
		return $findings;
	}

	/**
	 * (b5) Currency. Blaupause 5.9.5 fixes BT-5 to EUR and lists foreign
	 * currency as a non-goal (1.3). A German invoice in another currency must
	 * additionally carry the VAT amount in euro (BT-6 plus BT-111, rule
	 * BR-53) - which needs an exchange rate Saldofest does not have. Refusing
	 * is honest; issuing a document without the euro amount is not.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_currency( array $data ): array {
		// Paket 4 (LGP-0426-006): Der Satz endete beim Grund. Der Haendler las darunter „Beheben Sie die genannten Punkte“ -
		// an einer Bestellung, an der nichts zu beheben ist. Er nennt jetzt den Weg, den es gibt.
		$currency = strtoupper( trim( (string) ( $data['currency'] ?? 'EUR' ) ) );
		if ( '' === $currency || 'EUR' === $currency ) {
			return array();
		}
		return array(
			array(
				'code'    => 'currency',
				'field'   => 'currency',
				'message' => sprintf(
					/* translators: %s: ISO currency code of the order */
					__( 'Diese Bestellung ist in %s abgerechnet. Saldofest stellt Rechnungen nur in Euro aus, weil eine Rechnung in Fremdwährung die Umsatzsteuer zusätzlich in Euro ausweisen muss. An der Bestellung ist nichts zu beheben: Stellen Sie die Rechnung außerhalb von Saldofest aus, mit einer Nummer aus einem eigenen Nummernkreis, damit sich keine Nummer doppelt.', 'saldofest' ),
					$currency
				),
			),
		);
	}

	/**
	 * Lagen der Bestellung, die eine richtige Rechnung ausschliessen (Paket 4) - jede mit dem Handgriff, der weiterhilft.
	 *
	 * - Ware ins EU-Ausland an einen Kaeufer mit USt-IdNr., mit deutscher Steuer (LGP-5152-007; in der Buchung R18).
	 * - Ein differenzbesteuerter Artikel mit Steuer, ohne den ausdruecklichen Verzicht des Haendlers (LGP-0287-004; in
	 *   der Buchung G37).
	 * - Eine Erstattung vor der Ausstellung, die sich keinem Steuersatz zuordnen laesst (LGP-0295-007). Die Rechnung
	 *   nennt, was nach den Erstattungen geliefert und bezahlt ist. Ein Betrag, der keinem Satz zugeht (dieselbe Lage,
	 *   die in der Buchung R3 heisst), liesse einen falschen Zahlbetrag oder eine falsche Steuer stehen.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_lage( array $data ): array {
		$findings = array();
		// Paket 4 (LGP-6007-032): zwei verschiedene Befreiungsgruende in derselben Gruppe - EN 16931 traegt einen je
		// Gruppe, die Rechnung naennte fuer einen Teil der Positionen den falschen.
		if ( true === ( $data['mixed_exemptions'] ?? false ) ) {
			$findings[] = array(
				'code'    => 'category',
				'field'   => 'taxes.exemption_reason',
				'message' => __( 'In dieser Bestellung stehen Positionen mit 0 % Umsatzsteuer aus verschiedenen Gründen – etwa ein differenzbesteuerter Artikel neben einer Steuerbefreiung. Eine E-Rechnung kann je Steuerart nur einen Grund nennen. Teilen Sie die Bestellung auf oder stellen Sie diese Rechnung außerhalb von Saldofest aus.', 'saldofest' ),
			);
		}
		// Paket 4 (LGP-0287-004, [835]): ein differenzbesteuerter Artikel mit Steuer - ein Verzicht, den die Rechnung nicht
		// still erklaeren darf.
		if ( true === ( $data['differenz_mit_steuer'] ?? false ) ) {
			$findings[] = array(
				'code'    => 'category',
				'field'   => 'format.differenz_verzicht',
				'message' => __( 'In dieser Bestellung steht ein differenzbesteuerter Artikel, auf den Ihr Shop Umsatzsteuer berechnet hat. Eine Rechnung mit Steuerausweis ist ein Verzicht auf die Differenzbesteuerung (§ 25a Abs. 8 UStG): Dann gilt die Regelbesteuerung auf den vollen Preis. Klären Sie mit Ihrer Kanzlei, ob Sie verzichten. Wenn ja, setzen Sie unter Einstellungen zur E-Rechnung den Haken bei „Differenzbesteuerung“. Wenn nein, darf Ihr Shop auf diesen Artikel keine Umsatzsteuer berechnen – stellen Sie seine Steuerklasse um und lassen Sie die Steuer der Bestellung neu berechnen.', 'saldofest' ),
			);
		}
		// Ware ins EU-Ausland an einen Kaeufer mit USt-IdNr., mit Steuer. Der Satz nennt, welche: deutsche, oder die eines
		// anderen Staats wie bei einem Fernverkauf im OSS-Verfahren - dann war „deutsche Umsatzsteuer“ falsch, und der
		// Grund, warum sie an ein Unternehmen nicht passt, ist ein anderer.
		if ( true === ( $data['eu_b2b_taxed'] ?? false ) ) {
			$findings[] = array(
				'code'    => 'category',
				'field'   => 'buyer.vat_id',
				'message' => true === ( $data['eu_b2b_auslaendisch'] ?? false )
					? __( 'Die Bestellung geht an ein Unternehmen im EU-Ausland mit USt-IdNr., trägt für Ware aber ausländische Umsatzsteuer wie ein Fernverkauf im OSS-Verfahren. Das OSS-Verfahren gilt nur für Lieferungen an Privatkunden; an ein Unternehmen ist eine solche Lieferung in der Regel steuerfrei (innergemeinschaftliche Lieferung). Setzen Sie in der Bestellung den Haken „Steuerfreie innergemeinschaftliche Lieferung“ und lassen Sie die Steuer neu berechnen – oder entfernen Sie die USt-IdNr., wenn der Kunde nicht als Unternehmen kauft. Danach lässt sich die Rechnung ausstellen.', 'saldofest' )
					: __( 'Die Bestellung geht an ein Unternehmen im EU-Ausland mit USt-IdNr., trägt für Ware aber deutsche Umsatzsteuer. Eine solche Lieferung ist in der Regel steuerfrei (innergemeinschaftliche Lieferung). Setzen Sie in der Bestellung den Haken „Steuerfreie innergemeinschaftliche Lieferung“ und lassen Sie die Steuer neu berechnen – oder entfernen Sie die USt-IdNr., wenn der Kunde nicht als Unternehmen kauft. Danach lässt sich die Rechnung ausstellen.', 'saldofest' ),
			);
		}
		foreach ( (array) ( $data['refunds_unsplit'] ?? array() ) as $datum ) {
			$findings[] = array(
				'code'    => 'refund',
				'field'   => 'refunds',
				'message' => sprintf(
					/* translators: %s: date of the refund */
					__( 'Die Erstattung vom %s lässt sich keinem Steuersatz zuordnen – die Rechnung nennt sonst einen falschen Betrag oder eine falsche Umsatzsteuer. Löschen Sie diese Erstattung in der Bestellung und erfassen Sie sie dort neu über die Artikel der Bestellung (Menge oder Betrag je Artikel), mit „Manuell erstatten“: Das Löschen holt kein Geld zurück, und „Manuell erstatten“ zahlt keines ein zweites Mal aus. Danach lässt sich die Rechnung ausstellen.', 'saldofest' ),
					'' !== (string) $datum ? \Saldofest\Format::date_de( (string) $datum ) : __( 'unbekanntem Datum', 'saldofest' )
				),
			);
		}
		return $findings;
	}

	/**
	 * (c) Sum equations, tolerance zero cents (Blaupause 5.9.8c).
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_sums( array $data ): array {
		// Paket 4 (LGP-5152-014): Kleinunternehmer, aber mit Steuer bezahlt - die eine Ursache statt der Summen, die aus
		// ihr folgen (der Zahlbetrag enthaelt eine Steuer, die die Rechnung nicht ausweisen darf).
		if ( isset( $data['small_business_tax_cents'] ) ) {
			return array(
				array(
					'code'    => 'sums',
					'field'   => 'taxes',
					'message' => sprintf(
						/* translators: %s: tax amount WooCommerce charged, with its currency sign */
						__( 'Sie sind am Tag dieser Lieferung als Kleinunternehmer eingetragen, aber WooCommerce hat für die Bestellung %s Umsatzsteuer berechnet. Eine Rechnung ohne Steuer über den bezahlten Betrag wäre falsch, eine mit Steuer schuldeten Sie ans Finanzamt (§ 14c UStG). Schalten Sie unter „WooCommerce · Einstellungen · Allgemein“ die Steuerberechnung aus und klären Sie diese Bestellung mit Ihrer Kanzlei – oder tragen Sie unter E-Rechnung „Regelbesteuerung ab“ ein, wenn Sie seit diesem Tag regelbesteuert sind.', 'saldofest' ),
						self::betrag( (int) $data['small_business_tax_cents'], $data )
					),
				),
			);
		}
		$findings  = array();
		$totals    = (array) ( $data['totals'] ?? array() );
		$positions = (array) ( $data['positions'] ?? array() );
		$taxes     = (array) ( $data['taxes'] ?? array() );
		$allowance = (int) ( $totals['allowance_cents'] ?? 0 );

		$line_sum = 0;
		foreach ( $positions as $position ) {
			$line_sum += (int) ( $position['net_cents'] ?? 0 );
		}
		$tax_sum   = 0;
		$basis_sum = 0;
		foreach ( $taxes as $tax ) {
			$tax_sum   += (int) ( $tax['tax_cents'] ?? 0 );
			$basis_sum += (int) ( $tax['basis_cents'] ?? 0 );
		}

		$fail = static function ( string $field, string $message ) use ( &$findings ): void {
			$findings[] = array(
				'code'    => 'sums',
				'field'   => $field,
				'message' => $message,
			);
		};

		if ( (int) ( $totals['line_net_cents'] ?? -1 ) !== $line_sum ) {
			$fail( 'totals.line_net_cents', __( 'Die Summe der Positionsnetto-Beträge stimmt nicht mit der Positionssumme der Rechnung überein.', 'saldofest' ) );
		}
		if ( (int) ( $totals['net_cents'] ?? -1 ) !== $line_sum - $allowance ) {
			$fail( 'totals.net_cents', __( 'Positionssumme abzüglich Abschläge ergibt nicht den Gesamtbetrag ohne Umsatzsteuer.', 'saldofest' ) );
		}
		if ( (int) ( $totals['net_cents'] ?? -1 ) !== $basis_sum ) {
			$fail( 'taxes.basis', __( 'Die steuerpflichtigen Beträge der USt-Aufschlüsselung ergeben nicht den Gesamtbetrag ohne Umsatzsteuer.', 'saldofest' ) );
		}
		if ( (int) ( $totals['tax_cents'] ?? -1 ) !== $tax_sum ) {
			$fail( 'totals.tax_cents', __( 'Die Steuerbeträge der USt-Aufschlüsselung ergeben nicht den ausgewiesenen Gesamtsteuerbetrag.', 'saldofest' ) );
		}
		if ( (int) ( $totals['net_cents'] ?? 0 ) + (int) ( $totals['tax_cents'] ?? 0 ) !== (int) ( $totals['gross_cents'] ?? -1 ) ) {
			$fail( 'totals.gross_cents', __( 'Nettobetrag plus Umsatzsteuer ergibt nicht den Bruttobetrag (Toleranz 0 Cent).', 'saldofest' ) );
		}
		// BR-CO-16: amount due = gross - prepaid + rounding. Without a
		// prepayment and without a rounding amount the first two are equal,
		// which is what the check used to demand outright.
		//
		// Befund C2-08: the rounding amount is the reason this check still
		// catches a broken order. The bound in OrderInvoiceData::rounding()
		// answers 0 when the difference is larger than rounding can explain -
		// and then the payable no longer matches, which is F-E01, exactly as
		// before. What changed is only WHERE the cent goes when it IS
		// rounding: into BT-114 instead of into a position.
		$prepaid  = (int) ( $totals['prepaid_cents'] ?? 0 );
		$rounding = (int) ( $totals['rounding_cents'] ?? 0 );
		$due      = (int) ( $totals['gross_cents'] ?? 0 ) - $prepaid + $rounding;
		if ( (int) ( $totals['payable_cents'] ?? -1 ) !== $due ) {
			// Befund A09-08: Hier standen zwei Saetze ohne eine einzige Zahl -
			// obwohl alle drei Betraege zwei Zeilen darueber in der Hand
			// liegen. Ein Haendler, der liest "Der Zahlbetrag weicht vom
			// Bruttobetrag ab", weiss danach genau so viel wie vorher; mit den
			// Zahlen sieht er in zwei Sekunden, ob es um einen Cent geht oder
			// um einen Posten.
			// Paket 4 (LGP-5053-021): mit Waehrung und mit den Namen der beiden Werte - „119,00 statt 0,00“ liess offen,
			// welcher der Zahlbetrag ist.
			/* translators: 1: amount due on the document, 2: amount that follows from the totals */
			$ohne_anzahlung = __( 'Der Zahlbetrag stimmt nicht mit dem Bruttobetrag überein: Zahlbetrag %1$s, aus den Summen folgen %2$s.', 'saldofest' );
			/* translators: 1: amount due on the document, 2: amount that follows from the totals, 3: gross amount, 4: prepaid amount, 5: rounding amount */
			$mit_anzahlung = __( 'Bruttobetrag abzüglich Anzahlung ergibt nicht den Zahlbetrag: Zahlbetrag %1$s, aus den Summen folgen %2$s (Bruttobetrag %3$s, Anzahlung %4$s, Rundung %5$s).', 'saldofest' );
			$fail(
				'totals.payable_cents',
				sprintf(
					0 === $prepaid ? $ohne_anzahlung : $mit_anzahlung,
					self::betrag( (int) ( $totals['payable_cents'] ?? 0 ), $data ),
					self::betrag( $due, $data ),
					self::betrag( (int) ( $totals['gross_cents'] ?? 0 ), $data ),
					self::betrag( $prepaid, $data ),
					self::betrag( $rounding, $data )
				)
			);
		}
		if ( $prepaid < 0 ) {
			$fail( 'totals.prepaid_cents', __( 'Die Anzahlung darf nicht negativ sein. Öffnen Sie die Bestellung und prüfen Sie die Teilzahlungen.', 'saldofest' ) );
		}

		/*
		 * Paket 4 (LGP-5006-008): je Steuergruppe, nicht nur in der Summe. Bis hierher stimmten nur die GESAMTsummen - ein
		 * Versand, der zu 19 % und 7 % besteuert war und ganz in der 19-%-Gruppe stand (LGP-1010-004), bestand jede
		 * Pruefung, auch die amtliche: BR-CO-17 duldet je Gruppe einen ganzen Euro. Hier gilt die Rundung, die WooCommerce
		 * wirklich hatte - ein Cent je Position und Nachlass der Gruppe, mindestens einer.
		 */
		$basis_je_gruppe = array();
		$teile_je_gruppe = array();
		$gruppe          = static fn( array $zeile ): string => strtoupper( (string) ( $zeile['tax_category'] ?? '' ) ) . '|' . \Saldofest\Checks\FieldRules::rate_key( (float) ( $zeile['tax_rate'] ?? 0 ) );
		foreach ( $positions as $position ) {
			$schluessel                     = $gruppe( (array) $position );
			$basis_je_gruppe[ $schluessel ] = ( $basis_je_gruppe[ $schluessel ] ?? 0 ) + (int) ( $position['net_cents'] ?? 0 );
			$teile_je_gruppe[ $schluessel ] = ( $teile_je_gruppe[ $schluessel ] ?? 0 ) + 1;
		}
		foreach ( (array) ( $data['allowances'] ?? array() ) as $nachlass ) {
			$schluessel                     = $gruppe( (array) $nachlass );
			$basis_je_gruppe[ $schluessel ] = ( $basis_je_gruppe[ $schluessel ] ?? 0 ) - (int) ( $nachlass['amount_cents'] ?? 0 );
			$teile_je_gruppe[ $schluessel ] = ( $teile_je_gruppe[ $schluessel ] ?? 0 ) + 1;
		}
		foreach ( $taxes as $tax ) {
			$satz       = (float) ( $tax['rate'] ?? 0 );
			$basis      = (int) ( $tax['basis_cents'] ?? 0 );
			$steuer     = (int) ( $tax['tax_cents'] ?? 0 );
			$schluessel = strtoupper( (string) ( $tax['category'] ?? '' ) ) . '|' . \Saldofest\Checks\FieldRules::rate_key( $satz );
			$satz_text  = rtrim( rtrim( number_format( $satz, 2, ',', '' ), '0' ), ',' );
			if ( ( $basis_je_gruppe[ $schluessel ] ?? 0 ) !== $basis ) {
				$fail(
					'taxes.basis_cents',
					sprintf(
						/* translators: 1: tax rate, 2: taxable amount of the group, 3: sum of the positions of the group - both amounts with their currency sign */
						__( 'Die Bemessungsgrundlage zu %1$s %% (%2$s) ist nicht die Summe ihrer Positionen (%3$s).', 'saldofest' ),
						$satz_text,
						self::betrag( $basis, $data ),
						self::betrag( (int) ( $basis_je_gruppe[ $schluessel ] ?? 0 ), $data )
					)
				);
			}
			$erwartet = (int) \Saldofest\Extf\TextRules::round_half_away_from_zero( $basis * $satz / 100 );
			if ( $satz > 0.0 && abs( $steuer - $erwartet ) > max( 1, (int) ( $teile_je_gruppe[ $schluessel ] ?? 0 ) ) ) {
				$fail(
					'taxes.tax_cents',
					sprintf(
						/* translators: 1: tax rate, 2: tax amount of the group, 3: taxable amount of the group, 4: tax that follows from it - the amounts with their currency sign */
						__( 'Die Umsatzsteuer zu %1$s %% (%2$s) passt nicht zu ihrer Bemessungsgrundlage: %3$s × %1$s %% ergibt %4$s. Meist hat der Shop einen Posten zu einem anderen Satz besteuert, als die Rechnung ihn ausweist – öffnen Sie die Bestellung und prüfen Sie die Steuer von Versand und Gebühren.', 'saldofest' ),
						$satz_text,
						self::betrag( $steuer, $data ),
						self::betrag( $basis, $data ),
						self::betrag( $erwartet, $data )
					)
				);
			}
		}
		return $findings;
	}

	/**
	 * Ein Betrag mit der Waehrung der Rechnung, wie ihn ein Mensch liest: „119,00 €“ (Paket 4, LGP-5053-021).
	 *
	 * @param int                  $cents Betrag in Cent.
	 * @param array<string, mixed> $data  Neutral invoice data.
	 */
	private static function betrag( int $cents, array $data ): string {
		return \Saldofest\Money::format_currency( $cents, (string) ( $data['currency'] ?? 'EUR' ) );
	}

	/**
	 * (d) Category consistency, completed against the shipped EN 16931 rules
	 * (Befunde D-3 and D-4). Every letter Saldofest can produce has its own
	 * mandatory shape:
	 *
	 *   S  rate > 0, no exemption reason                 BR-S-05, BR-S-10
	 *   Z  rate 0, tax 0, NO exemption reason            BR-Z-05, BR-Z-09/10
	 *   E  rate 0, tax 0, reason required                BR-E-05/09/10
	 *   G  rate 0, tax 0, reason required, seller VAT id BR-G-02/05/09/10
	 *   K  as G, plus BOTH VAT ids and delivery country BR-IC-02/05/09/10/11/12
	 *   AE as E, plus the buyer's VAT id                 BR-AE-02/05/09/10
	 *   O  as E, and no other category on the invoice   BR-O-05/09/10/11-14
	 *
	 * "Both" is the half that was missing (Befund A5-3): BR-IC-02 is about the
	 * SELLER's identifier too, and only the buyer's was ever checked.
	 *
	 * Paket 4 (LGP-1010-010): BR-AE-02 laesst beim Verkaeufer auch die Steuernummer zu (BT-32, Schema FC). Die eigene
	 * USt-IdNr. verlangt bei AE das deutsche Recht, und nur fuer die Leistung ins EU-Ausland (§ 14a Abs. 1 UStG) - eine
	 * Steuerschuld des Empfaengers im Inland (§ 13b UStG, [833]) traegt die Steuernummer wie jede Inlandsrechnung.
	 * Paket 4 (LGP-0295-002, LGP-1010-003): Fuer G verlangt BR-G-02 die USt-IdNr. des Verkaeufers (BT-31) oder seines
	 * Fiskalvertreters (BT-63) - eine Ausfuhr aus einem Shop mit nur einer Steuernummer fiel beim Empfaenger durch, und
	 * die Rechnung trug trotzdem den Stempel „geprueft“.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_categories( array $data ): array {
		$findings    = array();
		$buyer_vat   = trim( (string) ( ( $data['buyer']['vat_id'] ?? '' ) ) );
		$seller_vat  = trim( (string) ( ( $data['seller']['vat_id'] ?? '' ) ) );
		$buyer_land  = strtoupper( trim( (string) ( $data['buyer']['country'] ?? '' ) ) );
		$seller_raw  = strtoupper( trim( (string) ( $data['seller']['country'] ?? '' ) ) );
		$seller_land = '' === $seller_raw ? 'DE' : $seller_raw;
		$ship_to     = $data['ship_to'] ?? null;
		$add         = static function ( string $field, string $message ) use ( &$findings ): void {
			$findings[] = array(
				'code'    => 'categories',
				'field'   => $field,
				'message' => $message,
			);
		};

		/*
		 * Versand ohne Steuer neben Ware mit Steuer. Die Gruppe zu 0 % kam dann allein vom Versand: ins Ausland verlangte
		 * der Satz die USt-IdNr. einer Privatkundin oder nannte die eigene Nummer fuer eine „Ausfuhr“, die keine ist, im
		 * Inland stand „0 % USt.“. Der wirkliche Grund ist die Besteuerung der Bestellung - nur er
		 * wird genannt (`OrderInvoiceData::from_snapshot()` setzt das Feld nur, wenn jede Ware Steuer traegt).
		 */
		$versand_ohne_steuer = (int) ( $data['versand_ohne_steuer'] ?? 0 );
		if ( $versand_ohne_steuer > 0 ) {
			$add(
				'positions',
				sprintf(
					/* translators: %s: shipping amount without tax */
					__( 'Die Versandkosten (%s) tragen keine Umsatzsteuer, die Waren dieser Bestellung schon. Versand ist eine Nebenleistung und teilt die Steuer der Ware (UStAE 3.10 Abs. 5) – steuerfrei ist er hier nicht. Stellen Sie die Versandart in WooCommerce auf „steuerpflichtig“, lassen Sie die Steuern der Bestellung neu berechnen und stellen Sie die Rechnung dann aus.', 'saldofest' ),
					self::betrag( $versand_ohne_steuer, $data )
				)
			);
		}

		foreach ( (array) ( $data['taxes'] ?? array() ) as $i => $tax ) {
			$n        = $i + 1;
			$category = (string) ( $tax['category'] ?? '' );
			$cents    = (int) ( $tax['tax_cents'] ?? 0 );
			$rate     = (float) ( $tax['rate'] ?? 0 );
			$reason   = trim( (string) ( $tax['exemption_reason'] ?? '' ) );
			$code     = trim( (string) ( $tax['exemption_reason_code'] ?? '' ) );
			$field    = "taxes.{$n}";

			if ( ! in_array( $category, self::CATEGORIES, true ) ) {
				/* translators: 1: number of the VAT breakdown row, 2: the unknown tax category letter */
				$vorlage = __( 'USt-Aufschlüsselung %1$d: unbekannte Steuerkategorie „%2$s“.', 'saldofest' );
				$add( $field, sprintf( $vorlage, (int) $n, $category ) );
				continue;
			}

			$needs_reason = in_array( $category, array( 'E', 'K', 'G', 'AE', 'O' ), true );
			$zero_rated   = 'S' !== $category;

			if ( $zero_rated && 0 !== $cents ) {
				/* translators: %d: number of the VAT breakdown row */
				$vorlage = __( 'USt-Aufschlüsselung %d: Eine befreite Kategorie darf keinen Steuerbetrag tragen.', 'saldofest' );
				$add( $field, sprintf( $vorlage, (int) $n ) );
			}
			if ( $zero_rated && $rate > 0.0 ) {
				/* translators: %d: number of the VAT breakdown row */
				$vorlage = __( 'USt-Aufschlüsselung %d: Eine befreite Kategorie darf keinen Steuersatz über null tragen.', 'saldofest' );
				$add( $field, sprintf( $vorlage, (int) $n ) );
			}
			if ( 'S' === $category && $rate <= 0.0 ) {
				// Paket 4 (LGP-0229-019): Der Rat nannte eine „Kategorie Nullsatz“, die der Haendler nirgends einstellen kann.
				/* translators: %d: number of the VAT breakdown row */
				$vorlage = __( 'USt-Aufschlüsselung %d: Regelbesteuerung verlangt einen Steuersatz über null. Öffnen Sie die Bestellung und prüfen Sie den Steuersatz dieser Zeile; bleibt der Punkt bestehen, melden Sie sich beim Support.', 'saldofest' );
				$add( $field, sprintf( $vorlage, (int) $n ) );
			}
			if ( 'S' === $category && $cents > 0 && $rate <= 0.0 ) {
				/* translators: %d: number of the VAT breakdown row */
				$vorlage = __( 'USt-Aufschlüsselung %d: Steuerbetrag ohne Steuersatz.', 'saldofest' );
				$add( $field, sprintf( $vorlage, (int) $n ) );
			}
			if ( $needs_reason && '' === $reason && '' === $code ) {
				/* translators: %d: number of the VAT breakdown row */
				$vorlage = __( 'USt-Aufschlüsselung %d: Für die befreite Kategorie fehlt der Befreiungsgrund.', 'saldofest' );
				$add( $field, sprintf( $vorlage, (int) $n ) );
			}
			if ( ! $needs_reason && ( '' !== $reason || '' !== $code ) ) {
				/* translators: %d: number of the VAT breakdown row */
				$vorlage = __( 'USt-Aufschlüsselung %d: Diese Kategorie darf keinen Befreiungsgrund tragen.', 'saldofest' );
				$add( $field, sprintf( $vorlage, (int) $n ) );
			}
			if ( $versand_ohne_steuer > 0 ) {
				// Die Gruppe zu 0 % ist der unversteuerte Versand - was sie verlangen wuerde, gilt fuer ihn nicht (oben).
				continue;
			}
			$ins_ausland = '' !== $buyer_land && $buyer_land !== $seller_land;
			if ( '' === $seller_vat && ( in_array( $category, array( 'K', 'G' ), true ) || ( 'AE' === $category && $ins_ausland ) ) ) {
				// BR-IC-02 demands the SELLER's VAT identifier (BT-31), and check_required() lets a tax number stand in
				// for it - so a shop with only a Steuernummer passed here and the document was rejected at the recipient
				// instead (Befund A5-3).
				// Paket 4 (LGP-0309-011): Die Norm dahinter ist nicht § 6a UStG. Die Rechnung muss die eigene Nummer tragen
				// (§ 14a Abs. 3 UStG), und ohne sie gibt es keine Zusammenfassende Meldung (§ 18a UStG) - ohne die entfaellt
				// die Steuerbefreiung (§ 4 Nr. 1 Buchst. b UStG, letzter Halbsatz).
				/* translators: %d: number of the VAT breakdown row */
				$ohne_eigene_ustid = __( 'USt-Aufschlüsselung %d: Eine steuerfreie innergemeinschaftliche Lieferung muss Ihre eigene Umsatzsteuer-Identifikationsnummer tragen (§ 14a Abs. 3 UStG); ohne sie können Sie auch keine Zusammenfassende Meldung abgeben, und die Steuerbefreiung entfällt (§ 4 Nr. 1 Buchst. b UStG). Beantragen Sie die Nummer beim Bundeszentralamt für Steuern und tragen Sie sie unter Einstellungen zur E-Rechnung ein.', 'saldofest' );
				/* translators: %d: number of the VAT breakdown row */
				$reverse_charge = __( 'USt-Aufschlüsselung %d: Bei Steuerschuldnerschaft des Leistungsempfängers verlangt die Rechnung Ihre eigene Umsatzsteuer-Identifikationsnummer (§ 14a Abs. 1 UStG). Tragen Sie sie unter Einstellungen zur E-Rechnung ein.', 'saldofest' );
				/* translators: %d: number of the VAT breakdown row */
				$ausfuhr = __( 'USt-Aufschlüsselung %d: Eine steuerfreie Ausfuhr verlangt in der E-Rechnung Ihre eigene Umsatzsteuer-Identifikationsnummer; die Steuernummer genügt dort nicht. Beantragen Sie die Nummer beim Bundeszentralamt für Steuern und tragen Sie sie unter Einstellungen zur E-Rechnung ein (EN 16931, BR-G-02).', 'saldofest' );
				$saetze  = array(
					'K'  => $ohne_eigene_ustid,
					'AE' => $reverse_charge,
					'G'  => $ausfuhr,
				);
				$add( 'issuer.vat_id', sprintf( $saetze[ $category ], (int) $n ) );
			}
			if ( in_array( $category, array( 'K', 'AE' ), true ) && '' === $buyer_vat ) {
				/* translators: %d: number of the VAT breakdown row */
				$kaeufer_igl = __( 'USt-Aufschlüsselung %d: Eine steuerfreie innergemeinschaftliche Lieferung verlangt die Umsatzsteuer-Identifikationsnummer des Käufers (§ 6a UStG). Tragen Sie sie in der Bestellung nach.', 'saldofest' );
				/* translators: %d: number of the VAT breakdown row */
				$kaeufer_reverse = __( 'USt-Aufschlüsselung %d: Bei Steuerschuldnerschaft des Leistungsempfängers verlangt die Rechnung die Umsatzsteuer-Identifikationsnummer des Käufers. Tragen Sie sie in der Bestellung nach.', 'saldofest' );
				$add(
					'buyer.vat_id',
					sprintf( 'K' === $category ? $kaeufer_igl : $kaeufer_reverse, (int) $n )
				);
			}
			// Paket 4 (LGP-0229-001): Wo es fachlich auf das Gemeinschaftsgebiet ankommt, gilt seine Liste - nicht die von
			// BR-CO-09, die jedes Land der Welt kennt. Steuerfrei ist eine Lieferung nur an einen Abnehmer, der eine Nummer
			// aus einem ANDEREN Mitgliedstaat verwendet (§ 6a Abs. 1 Satz 1 Nr. 4 UStG).
			$praefix = substr( Identifiers::compact( $buyer_vat ), 0, 2 );
			if ( 'K' === $category && '' !== $buyer_vat && ( 'DE' === $praefix || ! in_array( $praefix, Identifiers::eu_vat_prefixes(), true ) ) ) {
				/* translators: 1: number of the VAT breakdown row, 2: the buyer VAT id */
				$vorlage = __( 'USt-Aufschlüsselung %1$d: Steuerfrei als innergemeinschaftliche Lieferung ist eine Lieferung nur an einen Käufer mit einer USt-IdNr. aus einem anderen EU-Land. Die Bestellung trägt %2$s. Prüfen Sie die Nummer in der Bestellung – oder lassen Sie die Steuer neu berechnen, wenn die Lieferung nicht steuerfrei ist (§ 6a UStG).', 'saldofest' );
				$add( 'buyer.vat_id', sprintf( $vorlage, (int) $n, $buyer_vat ) );
			}
			if ( 'K' === $category && ( ! is_array( $ship_to ) || '' === trim( (string) ( $ship_to['country'] ?? '' ) ) ) ) {
				/* translators: %d: number of the VAT breakdown row */
				$vorlage = __( 'USt-Aufschlüsselung %d: Eine innergemeinschaftliche Lieferung verlangt das Lieferland. Ohne Lieferanschrift weist der Empfänger die Rechnung zurück. Ergänzen Sie die Lieferadresse in der Bestellung.', 'saldofest' );
				$add( 'ship_to.country', sprintf( $vorlage, (int) $n ) );
			}
		}

		foreach ( (array) ( $data['positions'] ?? array() ) as $i => $position ) {
			$n        = $i + 1;
			$category = (string) ( $position['tax_category'] ?? '' );
			if ( ! in_array( $category, self::CATEGORIES, true ) ) {
				/* translators: 1: number of the line item, 2: the unknown tax category letter */
				$vorlage = __( 'Position %1$d: unbekannte Steuerkategorie „%2$s“.', 'saldofest' );
				$add( "positions.{$n}.tax_category", sprintf( $vorlage, (int) $n, $category ) );
				continue;
			}
			if ( 'S' === $category && (float) ( $position['tax_rate'] ?? 0 ) <= 0.0 ) {
				/* translators: %d: number of the line item */
				$vorlage = __( 'Position %d: Regelbesteuerung verlangt einen Steuersatz über null.', 'saldofest' );
				$add( "positions.{$n}.tax_rate", sprintf( $vorlage, (int) $n ) );
			}
			if ( 'S' !== $category && (float) ( $position['tax_rate'] ?? 0 ) > 0.0 ) {
				/* translators: %d: number of the line item */
				$vorlage = __( 'Position %d: Eine befreite Kategorie darf keinen Steuersatz über null tragen.', 'saldofest' );
				$add( "positions.{$n}.tax_rate", sprintf( $vorlage, (int) $n ) );
			}
		}

		// Paket 4 (LGP-0295-001): „Nicht steuerbar“ (O) laesst EN 16931 nur allein auf einer Rechnung zu (BR-O-11 bis
		// BR-O-14). Ein Korb ins Drittland aus einer Leistung zu 0 % und einer, die der Shop mit Steuer verkauft, ergaebe
		// beides - und eine Rechnung, die der Empfaenger ablehnt. Sie geht nicht hinaus; der Satz sagt, wo es klemmt.
		$kategorien = array_unique(
			array_map( static fn( $t ): string => (string) ( ( (array) $t )['category'] ?? '' ), array_values( (array) ( $data['taxes'] ?? array() ) ) )
		);
		if ( in_array( 'O', $kategorien, true ) && count( $kategorien ) > 1 ) {
			$add( 'taxes', __( 'Diese Bestellung enthält Leistungen, die in Deutschland nicht steuerbar sind, und zugleich Positionen einer anderen Steuerkategorie. Eine E-Rechnung darf beides nicht zusammen führen (EN 16931, BR-O-11 bis BR-O-14). Prüfen Sie die Steuerklassen der Artikel dieser Bestellung.', 'saldofest' ) );
		}

		return $findings;
	}
}
