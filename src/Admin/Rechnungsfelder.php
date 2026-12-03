<?php
/**
 * Die Felder der Rechnungseinstellungen: was ein Feld heisst, was darunter
 * steht und in welcher Form sein Wert gespeichert wird - einmal, fuer den
 * Assistenten und die Einstellungen zur E-Rechnung (Paket 4, LGP-0232-018,
 * LGP-0232-002, LGP-0416-019, LGP-0416-020, LGP-1007-019).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Invoice\Cii\Identifiers;

defined( 'ABSPATH' ) || exit;

/**
 * Paket 4 (LGP-0232-018): Assistent und Einstellungen zeichneten dieselben Einstellungen jede auf ihre Art - „Telefon“
 * hier, „Telefonnummer“ dort, „Startnummer“ mit Erklaerung hier, „Naechste Rechnungsnummer“ ohne dort, und die
 * XRechnung einmal „an Behoerden“, einmal „wenn eine Kaeuferreferenz vorliegt“. Was ein Haendler beim Einrichten las,
 * fehlte ihm danach jahrelang. Beschriftung und Hinweis stehen jetzt hier, und beide Formulare holen sie hier.
 *
 * Und die Regeln, in welcher Form ein Wert gespeichert wird (LGP-0232-002, LGP-0416-019, LGP-0416-020): Bis hierher
 * pruefte das Formular die bereinigte Form (`Identifiers::compact()`) und speicherte den Rohtext, las die naechste
 * Nummer mit `absint()` („1.000“ wurde 1) und schickte die E-Mail durch `sanitize_email()` (aus „müller-shop.de“
 * wurde „mller-shop.de“). Gespeichert wird jetzt, was geprueft wurde - oder das Feld sagt, was nicht stimmt.
 */
final class Rechnungsfelder {

	/**
	 * Beschriftung und Hinweis je Einstellung. Rein.
	 *
	 * @return array<string, array{label: string, hinweis: string}>
	 */
	public static function alle(): array {
		return array(
			'company'            => array(
				'label'   => __( 'Firmenname', 'saldofest' ),
				// Paket 4 (LGP-0232-006): Was hierhin gehoert - der Seitentitel der Website ist es meist nicht.
				'hinweis' => __( 'Ihr vollständiger Name bzw. Ihre Firma mit Rechtsform, wie im Handelsregister oder Impressum — nicht der Name des Shops. Er steht als Aussteller auf jeder Rechnung (§ 14 Abs. 4 Nr. 1 UStG).', 'saldofest' ),
			),
			'street'             => array(
				'label'   => __( 'Straße und Hausnummer', 'saldofest' ),
				'hinweis' => '',
			),
			'postcode'           => array(
				'label'   => __( 'PLZ', 'saldofest' ),
				'hinweis' => '',
			),
			'city'               => array(
				'label'   => __( 'Ort', 'saldofest' ),
				'hinweis' => '',
			),
			'vat_id'             => array(
				'label'   => __( 'USt-IdNr.', 'saldofest' ),
				'hinweis' => __( 'Entweder USt-IdNr. oder Steuernummer — eine von beiden genügt.', 'saldofest' ),
			),
			'tax_number'         => array(
				'label'   => __( 'Steuernummer', 'saldofest' ),
				'hinweis' => '',
			),
			'small_business'     => array(
				'label'   => __( 'Kleinunternehmer nach § 19 UStG', 'saldofest' ),
				'hinweis' => __( 'Ja — Rechnungen weisen keine Umsatzsteuer aus; der Pflichthinweis nach § 19 UStG wird automatisch übernommen.', 'saldofest' ),
			),
			'ist_versteuerung'   => array(
				'label'   => __( 'Ist-Versteuerung', 'saldofest' ),
				// Paket 4 (LGP-4103-002): Wer nach vereinnahmten Entgelten versteuert, muss das ab 2028 auf der Rechnung sagen.
				'hinweis' => __( 'Kreuzen Sie das nur an, wenn Ihr Finanzamt Ihnen die Ist-Versteuerung erlaubt hat. Auf Rechnungen ab dem 01.01.2028 steht dann die Angabe „Istversteuerung“.', 'saldofest' ),
			),
			'iban'               => array(
				'label'   => __( 'IBAN', 'saldofest' ),
				'hinweis' => __( 'Für Vorkasse-/Überweisungsrechnungen; steht als Zahlweg in der E-Rechnung.', 'saldofest' ),
			),
			'bic'                => array(
				'label'   => __( 'BIC (optional)', 'saldofest' ),
				// Paket 4 (LGP-0229-021): Die BIC steht seither auf dem Blatt neben der IBAN und in der E-Rechnung (BT-86).
				'hinweis' => __( 'Steht neben der IBAN auf der Rechnung. Für Überweisungen im SEPA-Raum genügt die IBAN; die BIC hilft Kunden außerhalb davon.', 'saldofest' ),
			),
			'account_holder'     => array(
				'label'   => __( 'Kontoinhaber', 'saldofest' ),
				'hinweis' => '',
			),
			'payment_terms_text' => array(
				'label'   => __( 'Zahlungsbedingung', 'saldofest' ),
				'hinweis' => __( '{Zahlart} ersetzt Saldofest durch die Zahlart der Bestellung. Leer heißt: „Zahlung erfolgte über {Zahlart}.“', 'saldofest' ),
			),
			'footer_text'        => array(
				'label'   => __( 'Rechnungs-Fußtext (optional)', 'saldofest' ),
				// Paket 4 (LGP-0229-022): Das Blatt hat keinen Briefkopf - die Angaben des Handelsregisters stehen nur hier, und das
				// Feld sagte es nicht. Pflicht ist die Zeile nach Rechtsform, nicht nach Wunsch.
				'hinweis' => __( 'Steht unter jeder Rechnung. Bei einer GmbH, UG oder AG gehören hierher Rechtsform, Sitz, Registergericht, Registernummer und alle Geschäftsführer bzw. Vorstände (§ 35a GmbHG, § 80 AktG); bei einem eingetragenen Kaufmann, einer OHG oder KG Firma, Rechtsform, Sitz, Registergericht und Registernummer (§§ 37a, 125a, 177a HGB). Etwa: Muster GmbH · Sitz Köln · Amtsgericht Köln HRB 12345 · Geschäftsführer: Max Muster.', 'saldofest' ),
			),
			'email'              => array(
				'label'   => __( 'Rechnungs-E-Mail-Adresse', 'saldofest' ),
				// Paket 4 (LGP-0316-009): wo die Adresse steht - damit niemand die Verwaltungsadresse der Website hineinlaesst.
				'hinweis' => __( 'Steht auf jeder Rechnung unter „Rückfragen“ und als elektronische Adresse in der E-Rechnung — nehmen Sie die Adresse, unter der Ihre Kundschaft Sie erreichen soll.', 'saldofest' ),
			),
			'phone'              => array(
				'label'   => __( 'Telefon', 'saldofest' ),
				'hinweis' => '',
			),
			'contact_name'       => array(
				'label'   => __( 'Ansprechpartner', 'saldofest' ),
				// Paket 4 (LGP-0232-016): freiwillig, auch fuer die XRechnung - ohne ihn steht der Firmenname dort.
				'hinweis' => __( 'Freiwillig — ohne Ansprechpartner steht Ihr Firmenname dort.', 'saldofest' ),
			),
			'pattern'            => array(
				'label'   => __( 'Nummernkreis-Muster', 'saldofest' ),
				// Paket 4 (LGP-0232-040): Die Platzhalter standen nur im Code.
				'hinweis' => __( 'Platzhalter: {JJJJ} = Jahr, {MM} = Monat, {00001} = laufende Nummer mit so vielen Stellen, wie Nullen und die 1 zusammen haben. Alles andere steht wörtlich in der Nummer, etwa RE-{JJJJ}-{00001} → RE-2026-00042.', 'saldofest' ),
			),
			'next'               => array(
				'label'   => __( 'Nächste laufende Nummer', 'saldofest' ),
				// Paket 4 (LGP-0232-002, LGP-0418-011): nur die Zahl, und was ein Sprung nach vorn bedeutet.
				'hinweis' => __( 'Nur die Zahl, mit der die nächste Rechnung gezählt wird — etwa 1000 für RE-2026-01000. Eine Rechnungsnummer darf nie zweimal vergeben werden, auch nicht von einem anderen System; zurück geht der Zähler deshalb nie. Ein Sprung nach vorn ist erlaubt (eine lückenlose Folge verlangt das Gesetz nicht), bleibt aber als Lücke im Nummernkreis stehen — Saldofest hält ihn im Ereignisprotokoll fest.', 'saldofest' ),
			),
			'reset_yearly'       => array(
				'label'   => __( 'Jahreswechsel', 'saldofest' ),
				// Paket 4 (LGP-0418-008): eine Wahl, die bisher fest „an“ stand.
				'hinweis' => __( 'Angehakt beginnt die laufende Nummer jedes Jahr wieder bei 1 — das Muster muss dann {JJJJ} enthalten, damit keine Nummer zweimal vorkommt. Ohne Haken zählt sie über die Jahre weiter. Ändern Sie das am besten zum Jahreswechsel.', 'saldofest' ),
			),
			'issue_trigger'      => array(
				'label'   => __( 'Auslöser', 'saldofest' ),
				'hinweis' => '',
			),
			'xrechnung'          => array(
				'label'   => __( 'XRechnung', 'saldofest' ),
				// Paket 4 (LGP-0232-018, LGP-6015-001): fuer wen die XRechnung entsteht, und wie sie zur Behoerde kommt. Durchsicht
				// Paket 4 ([836]): „statt“, nicht „zusaetzlich“ - seit LGP-0427-001 ist es EINE E-Rechnung in zwei Formen.
				'hinweis' => __( 'Für Rechnungen an Behörden und öffentliche Auftraggeber. Jede Bestellung mit Käuferreferenz bekommt ihre Rechnung als XRechnung statt im Format ZUGFeRD — als XML-Datei und dasselbe Dokument eingebettet im PDF. Bei Behörden ist die Käuferreferenz die Leitweg-ID; auch die Bestellnummer eines Firmenkunden im selben Feld macht die Rechnung zur XRechnung. Das Feld „Käuferreferenz (bei Behörden die Leitweg-ID)“ erscheint an Bestellung und Kasse. Behörden des Bundes nehmen Rechnungen nur über ihr Rechnungsportal an (OZG-RE), Länder und Kommunen über eigene Portale: Laden Sie dort die XML-Datei aus der Rechnungsliste hoch — eine E-Mail an die Behörde genügt nicht.', 'saldofest' ),
			),
			// Eingespielte Altbestellungen tragen dort das Datum des Einspielens - nur der Haendler kann sie trennen.
			'schnittstelle'      => array(
				'label'   => __( 'WooCommerce-Schnittstelle', 'saldofest' ),
				'hinweis' => __( 'Schalten Sie das ein, bevor Sie alte Bestellungen aus einem früheren Shop oder Programm über die WooCommerce-Schnittstelle einspielen. Sonst bekommt jede eine neue Rechnung mit heutigem Datum und neuer Nummer, und Saldofest schickt sie Ihrer früheren Kundschaft. Legt über die Schnittstelle auch ein eigenes Bestellprogramm oder ein angebundener Verkaufskanal neue Verkäufe an, schalten Sie es nach dem Einspielen wieder aus. Von Hand bleibt jede Rechnung möglich: Bestellaktion „Rechnung ausstellen (Saldofest)“.', 'saldofest' ),
			),
			'vat_checkout_field' => array(
				'label'   => __( 'Kasse', 'saldofest' ),
				'hinweis' => __( 'Das Feld erscheint im öffentlichen Bestellformular Ihres Shops. Fehlt bei einer steuerfreien innergemeinschaftlichen Lieferung die USt-IdNr. des Käufers, blockiert die Prüfliste den Export. Saldofest prüft nur ihre Form: Ob sie gilt, bestätigt das Bundeszentralamt für Steuern (§ 18e UStG), und den Nachweis, dass die Ware ins EU-Ausland gelangt ist, führen Sie selbst. Bringt ein anderes Plugin bereits ein solches Feld mit, blendet Saldofest seines automatisch aus.', 'saldofest' ),
			),
		);
	}

	/**
	 * Welches Plugin das USt-IdNr.-Feld an der Kasse stellt, wenn Saldofest seines deshalb ausblendet - oder '' (Paket 4,
	 * LGP-5055-002).
	 *
	 * Der Hinweis darueber sagte nur „blendet Saldofest seines automatisch aus“. Wer das Feld vermisste, erfuhr nicht,
	 * dass es ausgeblendet IST, und nicht, wessen Feld jetzt gilt.
	 *
	 * @param array<string, string> $plugins Verzeichnis => Name, aus `OrderInvoiceData::ust_id_plugins()`.
	 */
	public static function fremdes_ust_feld_satz( array $plugins ): string {
		if ( array() === $plugins ) {
			return '';
		}
		return sprintf(
			/* translators: %s: plugin name(s), comma separated */
			__( 'Gerade ausgeblendet: Das Feld an Ihrer Kasse stellt %s. Saldofest liest die Nummer aus dessen Feld.', 'saldofest' ),
			implode( ', ', array_values( $plugins ) )
		);
	}

	/**
	 * Die Beschriftung einer Einstellung.
	 *
	 * @param string $feld Schluessel aus `alle()`.
	 */
	public static function label( string $feld ): string {
		return self::alle()[ $feld ]['label'] ?? $feld;
	}

	/**
	 * Type and autocomplete of a field, so a browser offers the shop's own data and a phone shows the fitting
	 * keyboard. One table for the assistant and the settings form; printed inside the opening tag, each value escaped
	 * where it is printed.
	 *
	 * @param string $feld Field key without prefix, e.g. 'email'.
	 */
	public static function eingabe_drucken( string $feld ): void {
		foreach ( self::eingabe_werte( $feld ) as $name => $wert ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $wert ) . '"';
		}
	}

	/**
	 * Die Attribute von `eingabe_drucken()` als Liste.
	 *
	 * @param string $feld Field key without prefix.
	 * @return array<string, string>
	 */
	private static function eingabe_werte( string $feld ): array {
		$art = array(
			'company'      => array( 'text', 'organization', '' ),
			'street'       => array( 'text', 'address-line1', '' ),
			'postcode'     => array( 'text', 'postal-code', 'numeric' ),
			'city'         => array( 'text', 'address-level2', '' ),
			'email'        => array( 'email', 'email', '' ),
			'phone'        => array( 'tel', 'tel', '' ),
			'contact_name' => array( 'text', 'name', '' ),
		);
		if ( ! isset( $art[ $feld ] ) ) {
			return array( 'type' => 'text' );
		}
		list( $typ, $auto, $modus ) = $art[ $feld ];
		$werte                      = array(
			'type'         => $typ,
			'autocomplete' => $auto,
		);
		if ( '' !== $modus ) {
			$werte['inputmode'] = $modus;
		}
		return $werte;
	}

	/**
	 * Der Satz unter einer Einstellung, oder leer.
	 *
	 * @param string $feld Schluessel aus `alle()`.
	 */
	public static function hinweis( string $feld ): string {
		return self::alle()[ $feld ]['hinweis'] ?? '';
	}

	/**
	 * Die naechste laufende Nummer aus dem Getippten - oder der Satz, warum sie keine ist (Paket 4, LGP-0232-002).
	 *
	 * `absint()` las nur den fuehrenden Zahlteil: „1.000“ (deutsch: tausend) wurde 1, „10.000“ wurde 10, und
	 * „RE-2026-01000“ wurde 0 - im Einstellungsformular „nicht anfassen“, also still verworfen mit „Gespeichert.“.
	 * Die deutsche Gliederung (Punkt oder Leerzeichen zwischen Dreiergruppen) wird verstanden; alles andere ist ein
	 * Feldfehler mit dem Satz, was hierhin gehoert. Rein.
	 *
	 * @param string $roh Das Getippte.
	 * @return array{0: int|null, 1: string|null} Wert und Fehlersatz; genau einer ist gesetzt.
	 */
	public static function laufende_nummer( string $roh ): array {
		$wert = trim( $roh );
		if ( 1 === preg_match( '/^[0-9]{1,3}(?:([.\x{00A0}\x{202F} ])[0-9]{3})(?:\1[0-9]{3})*$/u', $wert ) ) {
			$wert = (string) preg_replace( '/[.\x{00A0}\x{202F} ]/u', '', $wert );
		}
		if ( 1 !== preg_match( '/^[0-9]{1,9}$/', $wert ) || 0 === (int) $wert ) {
			return array(
				null,
				sprintf(
					/* translators: %s: what was typed */
					__( '„%s“ ist keine laufende Nummer. Tragen Sie nur die Zahl ein, mit der die nächste Rechnung gezählt wird — etwa 1000 für RE-2026-01000, ohne Präfix, Jahr oder Komma.', 'saldofest' ),
					$roh
				),
			);
		}
		return array( (int) $wert, null );
	}

	/**
	 * Die Rechnungs-E-Mail-Adresse in der Form, die gespeichert wird - oder der Satz, warum es keine ist (Paket 4,
	 * LGP-0416-019, LGP-6009-001).
	 *
	 * `sanitize_email()` prueft nicht, es saeubert: Aus „info@meinshop,de“ wurde ein leerer Text, aus
	 * „rechnung@müller-shop.de“ still „rechnung@mller-shop.de“ - eine fremde Domain, auf jeder Rechnung. Eine Domain mit
	 * Umlaut wird hier in ihre ASCII-Form gebracht (IDNA, „xn--…“), damit jede Mailsoftware und jede E-Rechnung sie
	 * traegt; vor dem @ bleibt ASCII Pflicht. Was keine Adresse ist, wird ein Feldfehler. Leer ist erlaubt. Rein.
	 *
	 * @param string $roh Das Getippte.
	 * @return array{0: string|null, 1: string|null} Wert (null = leer) und Fehlersatz.
	 */
	public static function rechnungs_email( string $roh ): array {
		$wert = trim( $roh );
		if ( '' === $wert ) {
			return array( null, null );
		}
		$fehler = sprintf(
			/* translators: %s: what was typed */
			__( '„%s“ ist keine gültige E-Mail-Adresse. Prüfen Sie @, Punkt und Endung, etwa rechnung@ihr-shop.de.', 'saldofest' ),
			$roh
		);
		$at = strrpos( $wert, '@' );
		if ( false === $at || 0 === $at || strlen( $wert ) - 1 === $at ) {
			return array( null, $fehler );
		}
		$lokal  = substr( $wert, 0, $at );
		$domain = strtolower( substr( $wert, $at + 1 ) );
		if ( 1 === preg_match( '/[^\x20-\x7E]/', $lokal ) ) {
			return array(
				null,
				sprintf(
					/* translators: %s: what was typed */
					__( '„%s“: Vor dem @ stehen Zeichen, die viele Mailsysteme nicht zustellen (etwa Umlaute). Nehmen Sie eine Adresse ohne sie, etwa buero@ statt büro@.', 'saldofest' ),
					$roh
				),
			);
		}
		if ( 1 === preg_match( '/[^\x20-\x7E]/', $domain ) ) {
			// Paket 4 (LGP-0416-019): mit `intl` nach UTS 46, ohne sie nach RFC 3492 - auf jedem Server (`Idna`).
			$ascii = \Saldofest\Idna::ascii( $domain );
			if ( null === $ascii ) {
				return array(
					null,
					sprintf(
						/* translators: %s: what was typed */
						__( '„%s“: Die Domain lässt sich nicht in die Schreibweise übertragen, die Mailsysteme verstehen – meist ist ein Teil zu lang oder enthält ein Zeichen, das in Domains nicht vorkommt. Prüfen Sie die Adresse, oder tragen Sie die Domain in der Form „xn--…“ ein, die Ihr Domain-Anbieter nennt.', 'saldofest' ),
						$roh
					),
				);
			}
			$domain = $ascii;
		}
		$adresse = $lokal . '@' . $domain;
		if ( false === filter_var( $adresse, FILTER_VALIDATE_EMAIL ) || 1 !== preg_match( '/\.[a-z0-9-]{2,}$/i', $domain ) ) {
			return array( null, $fehler );
		}
		return array( $adresse, null );
	}

	/**
	 * Eine Kennung (USt-IdNr., IBAN) in der Form, in der sie geprueft wird: Grossbuchstaben, ohne Leerzeichen, Punkte,
	 * Bindestriche (Paket 4, LGP-0416-020). Leer bleibt null.
	 *
	 * Geprueft wurde `Identifiers::compact()`, gespeichert der Rohtext - und genau der stand danach in jeder E-Rechnung.
	 * „de123456789“ bestand jede Pruefung Saldofests und verletzte die amtliche Regel BR-CO-09 (fatal).
	 *
	 * @param string $roh Das Getippte.
	 */
	public static function kennung( string $roh ): ?string {
		$wert = Identifiers::compact( trim( $roh ) );
		return '' === $wert ? null : $wert;
	}

	/**
	 * Welche Pflichtangaben der Anschrift leer sind - Feld => Satz (Paket 4, LGP-1007-019). Rein.
	 *
	 * Dieselben vier, die `RuntimeChecks::check_required()` vor jeder Nummer verlangt. Das Einstellungsformular nahm sie
	 * leer an („Gespeichert.“), und ab der naechsten bezahlten Bestellung entstand keine Rechnung mehr.
	 *
	 * @param array<string, mixed> $werte   Die Formularwerte - Firmenname, Strasse, PLZ, Ort unter ihren Formularnamen.
	 * @param string               $praefix Praefix der Formularnamen (`inv_` in den Einstellungen).
	 * @return array<string, string>
	 */
	public static function anschrift_fehlt( array $werte, string $praefix = '' ): array {
		$saetze = array(
			'company'  => __( 'Tragen Sie Ihren Firmennamen ein — er steht als Aussteller auf jeder Rechnung (§ 14 Abs. 4 Nr. 1 UStG).', 'saldofest' ),
			'street'   => __( 'Tragen Sie Straße und Hausnummer ein — Ihre vollständige Anschrift gehört auf jede Rechnung.', 'saldofest' ),
			'postcode' => __( 'Tragen Sie Ihre PLZ ein — Ihre vollständige Anschrift gehört auf jede Rechnung.', 'saldofest' ),
			'city'     => __( 'Tragen Sie Ihren Ort ein — Ihre vollständige Anschrift gehört auf jede Rechnung.', 'saldofest' ),
		);
		$fehlt  = array();
		foreach ( $saetze as $feld => $satz ) {
			if ( '' === trim( (string) ( $werte[ $praefix . $feld ] ?? '' ) ) ) {
				$fehlt[ $praefix . $feld ] = $satz;
			}
		}
		return $fehlt;
	}
}
