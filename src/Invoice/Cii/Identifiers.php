<?php
/**
 * USt-IdNr. und IBAN werden geprüft, nicht nur gespeichert (Befund A5-8).
 *
 * Die ausfuehrliche Begruendung steht am KLASSENKOPF (P-8-027): Der amtliche
 * Pruefer sucht den Riegel `defined( 'ABSPATH' )` nur in den ersten 50 Zeilen
 * und zaehlt Kommentarzeilen mit - dieser Kopf lag mit Zeile 49 einen Satz vor
 * der Kante.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

use Saldofest\Extf\EuCountries;

defined( 'ABSPATH' ) || exit;

/**
 * Reine Regeln in der Bauart von LeitwegId: sie kennen kein WordPress und
 * geben nie einen übersetzten Satz zurück.
 *
 * Bis heute prüfte `FieldRules::tax_identification()`, ob EINES der beiden
 * Felder nicht leer ist. Ob das, was drinsteht, eine Umsatzsteuer-
 * Identifikationsnummer ist, fragte niemand. Die IBAN wurde beim Speichern
 * von Leerzeichen befreit (`InvoiceActions`) und sonst nichts; die einzige
 * IBAN-Regel im ganzen Baum war ein Nichtleer-Test in `XRechnungRules`. Und
 * die Käufer-USt-IdNr. ging als `sanitize_text_field()` durch bis roh ins
 * XML.
 *
 * `grep BR-CO-09` über den ganzen Baum: null Treffer — bei einer Regel, die
 * EN 16931 als **fatal** führt. Daneben stand `LeitwegId` mit Struktur- UND
 * Prüfziffernprüfung: Die Fähigkeit war da, sie war nur nie auf Kennungen
 * angewandt worden.
 *
 * ZWEI QUELLEN, BEIDE IM REPO — nichts davon ist geraten:
 *
 *  - **BR-CO-09**, wörtlich aus dem mitgelieferten Schematron
 *    (`plugin/build-einvoice/vendor/horstoeko/zugferd/src/schema/schematron/
 *    FACTUR-X_EN16931.sch`): „The Seller VAT identifier (BT-31), the Seller
 *    tax representative VAT identifier (BT-63) and the Buyer VAT identifier
 *    (BT-48) shall have a prefix in accordance with ISO code ISO 3166-1
 *    alpha-2 by which the country of issue may be identified. Nevertheless,
 *    Greece may use the prefix 'EL'."
 *  - **Die Präfixliste** ist die der Regel selbst: Der Prüfsatz führt
 *    hinter BR-CO-09 jedes zulässige Kürzel (Paket 4, LGP-0229-001).
 *    Das Gemeinschaftsgebiet kommt aus `fixtures/eu-countries.json` über
 *    den erzeugten `EuCountries` und gilt nur dort, wo es fachlich zählt
 *    (`eu_vat_prefixes()`).
 *
 * WAS DIESE REGELN BEWUSST NICHT TUN: kein länderspezifisches USt-IdNr.-
 * Format und keine länderspezifische IBAN-Länge. Beides wäre eine Tabelle
 * über fremde Systeme, für die es in diesem Repository keinen Beleg gibt —
 * und eine falsche Tabelle lehnt gültige Kennungen ab, was schlimmer ist als
 * eine ungeprüfte. Geprüft wird, was sich belegen lässt: das Präfix (BR-CO-09)
 * und die Prüfziffer (ISO 7064 MOD 97-10, ISO 13616-1), eine Eigenschaft des
 * Wertes selbst.
 */
final class Identifiers {

	/**
	 * Die Praefixe, die BR-CO-09 zulaesst - Zeichen fuer Zeichen die Liste der Regel.
	 *
	 * Paket 4 (LGP-0229-001, LGP-1010-006): Hier stand das Gemeinschaftsgebiet, mit der Begruendung, eine USt-IdNr.
	 * trage auf dieser Rechnung nur der deutsche Aussteller oder ein Kaeufer in der EU. Das stimmt nicht: Ein Schweizer,
	 * ein britischer, ein norwegischer Geschaeftskunde gibt seine Nummer an der Kasse an, die Ausfuhr ist trotzdem
	 * steuerfrei - und die Rechnung hielt mit einem Satz an, der eine Verletzung von BR-CO-09 behauptete - einer Regel, die genau diese Nummern
	 * zulaesst. BR-CO-09 verlangt ein Kuerzel nach ISO 3166-1 alpha-2, dazu EL fuer Griechenland; die Regel selbst fuehrt
	 * die Liste, mit XI (Nordirland) und 1A (Kosovo). Sie steht hier abgeschrieben, weil der Pruefsatz der Bibliothek nicht
	 * mit dem Plugin ausgeliefert wird (LGP-0324-003); `IdentifierRulesTest` haelt sie gegen den mitgelieferten Pruefsatz,
	 * und eine neue Fassung der Regel macht die Probe rot.
	 *
	 * Wo es fachlich auf das Gemeinschaftsgebiet ankommt - die innergemeinschaftliche Lieferung -, gilt
	 * `eu_vat_prefixes()`, nicht diese Liste.
	 */
	private const BR_CO_09 = '1A AD AE AF AG AI AL AM AN AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BL BJ BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH EL ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XI YE YT ZA ZM ZW';

	/**
	 * Die Laenderkuerzel, die EN 16931 in einer Anschrift zulaesst (BR-CL-14: ISO 3166-1 alpha-2, dazu 1A fuer Kosovo und
	 * XI fuer Nordirland) - die Liste 7 der Codedatenbank des mitgelieferten Pruefsatzes.
	 * Abgeschrieben wie `BR_CO_09`, weil der Pruefsatz nicht ausgeliefert wird; `IdentifierRulesTest`
	 * haelt sie gegen ihn. Griechenland heisst hier GR - EL gibt es nur als Praefix einer USt-IdNr.
	 */
	private const BR_CL_14 = '1A AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XI YE YT ZA ZM ZW';

	/**
	 * Ob ein Laenderkuerzel in einer E-Rechnung stehen darf (BR-CL-14).
	 *
	 * @param string $code Das Kuerzel, wie WooCommerce es fuehrt.
	 */
	public static function country_code_is_valid( string $code ): bool {
		return in_array( self::country_code( $code ), self::country_codes(), true );
	}

	/**
	 * Das Kuerzel, unter dem ein Land in der E-Rechnung steht: WooCommerce fuehrt Kosovo als XK, die Liste von EN 16931
	 * als 1A - sonst dasselbe Kuerzel, gross geschrieben.
	 *
	 * @param string $code Das Kuerzel, wie WooCommerce es fuehrt.
	 */
	public static function country_code( string $code ): string {
		$code = strtoupper( trim( $code ) );
		return 'XK' === $code ? '1A' : $code;
	}

	/**
	 * Die Laenderkuerzel nach BR-CL-14, aufsteigend.
	 *
	 * @return string[]
	 */
	public static function country_codes(): array {
		$out = explode( ' ', self::BR_CL_14 );
		sort( $out );
		return array_values( array_unique( $out ) );
	}

	/**
	 * Die USt-IdNr.-Praefixe, die BR-CO-09 zulaesst (Paket 4, LGP-0229-001).
	 *
	 * Griechenland steht mit BEIDEN Kuerzeln darin, EL und GR - so fuehrt es die Regel selbst. Der Fehler, den sie
	 * faengt, ist die Nummer OHNE Praefix, nicht die eines Landes ausserhalb der EU.
	 *
	 * @return string[] Zwei Zeichen je Eintrag, aufsteigend, ohne Dopplung.
	 */
	public static function vat_prefixes(): array {
		$out = explode( ' ', self::BR_CO_09 );
		sort( $out );
		return array_values( array_unique( $out ) );
	}

	/**
	 * Die Praefixe des Gemeinschaftsgebiets - fuer die Regeln, die es fachlich verlangen.
	 *
	 * Abgeleitet, nicht aufgeschrieben: das Inland plus das uebrige Gemeinschaftsgebiet, jedes Land zusaetzlich durch
	 * `EuCountries::datev_code()` (Griechenlands EL), dazu die Gebiete, die fuer Waren zum Gemeinschaftsgebiet gehoeren
	 * (XI, Nordirland). Eine steuerfreie innergemeinschaftliche Lieferung verlangt eine Nummer aus einem ANDEREN
	 * Mitgliedstaat (§ 6a Abs. 1 Satz 1 Nr. 4 UStG); das prueft `RuntimeChecks::check_categories()` mit dieser Liste.
	 *
	 * @return string[] Zwei Buchstaben je Eintrag, aufsteigend, ohne Dopplung.
	 */
	public static function eu_vat_prefixes(): array {
		$out = array( EuCountries::HOME );
		foreach ( EuCountries::CODES as $country ) {
			$out[] = $country;
			$out[] = EuCountries::datev_code( $country );
		}
		foreach ( EuCountries::GEMEINSCHAFTSGEBIETE as $gebiet ) {
			$out[] = $gebiet;
		}
		$out = array_values( array_unique( $out ) );
		sort( $out );
		return $out;
	}

	/**
	 * Schreibweise ohne Trennzeichen — Leerzeichen, Punkte, Bindestriche.
	 *
	 * Nur für die PRÜFUNG. Was gespeichert und ins XML geschrieben wird,
	 * bleibt die Eingabe der Händlerin; eine Kennung still umzuschreiben wäre
	 * eine zweite Wahrheit über denselben Wert.
	 *
	 * @param string $value Eingabe.
	 */
	public static function compact( string $value ): string {
		return strtoupper( (string) preg_replace( '/[\s.\-\x{00A0}]/u', '', $value ) );
	}

	/**
	 * BR-CO-09: Das Präfix ist ein Länderkennzeichen, das wir kennen.
	 *
	 * @param string $vat_id Eingabe, beliebig geschrieben.
	 */
	public static function vat_prefix_is_known( string $vat_id ): bool {
		$compact = self::compact( $vat_id );
		if ( strlen( $compact ) < 2 ) {
			return false;
		}
		return in_array( substr( $compact, 0, 2 ), self::vat_prefixes(), true );
	}

	/**
	 * Ob eine USt-IdNr. gueltig aussieht: bekanntes Praefix nach BR-CO-09, danach 2 bis 28 Buchstaben und Ziffern.
	 *
	 * @param string $vat_id Eingabe, beliebig geschrieben.
	 */
	public static function vat_id_is_valid( string $vat_id ): bool {
		return null === self::vat_id_problem( $vat_id );
	}

	/**
	 * Was an einer USt-IdNr. nicht stimmt - das Praefix oder der Rest (Paket 4, LGP-5152-009).
	 *
	 * Bis hierher gab es nur ja oder nein, und die Meldung sagte bei jedem Nein „kein gueltiges Laenderkuerzel“ - auch bei
	 * „DE12345678“, deren Kuerzel stimmt und der eine Ziffer fehlt. Wer am Praefix sucht, findet dort nichts.
	 *
	 * Die Laenge prueft BR-CO-09 nicht (LGP-2406-001). Hier stand eine Obergrenze von 13 Zeichen nach dem Praefix, „die
	 * laengste im Gemeinschaftsgebiet vergebene Form“ - und die Schweizer MWST-Nummer in ihrer amtlichen deutschen
	 * Schreibweise („CHE-123.456.789 MWST“, ohne Trennzeichen 16 Zeichen) lag eines darueber; die franzoesische Form kam
	 * durch. Die Grenze sitzt jetzt bei 30 Zeichen insgesamt: Sie faengt die eingefuegte Zahlenkolonne, nicht ein Land.
	 * Die Untergrenze faengt das halb ausgefuellte Feld.
	 *
	 * @param string $vat_id Eingabe, beliebig geschrieben.
	 * @return 'prefix'|'structure'|null Null, wenn die Kennung gueltig aussieht.
	 */
	public static function vat_id_problem( string $vat_id ): ?string {
		if ( ! self::vat_prefix_is_known( $vat_id ) ) {
			return 'prefix';
		}
		return 1 === preg_match( '/^[0-9A-Z]{2}[0-9A-Z]{2,28}$/', self::compact( $vat_id ) ) ? null : 'structure';
	}

	/**
	 * IBAN nach ISO 13616-1: Länderkennzeichen, zwei Prüfziffern, 11 bis 30
	 * weitere Zeichen — und ISO 7064 MOD 97-10 muss 1 ergeben.
	 *
	 * Das Länderkennzeichen wird als Kennzeichen geprüft (zwei Buchstaben),
	 * nicht gegen eine Länge je Land: Diese Tabelle steht in der SWIFT-IBAN-
	 * Registry, die dieses Repository nicht führt. Die Prüfziffer fängt den
	 * Vertipper ohnehin — sie ist eine Eigenschaft des Wertes, keine Aussage
	 * über ein fremdes System.
	 *
	 * @param string $iban Eingabe, beliebig geschrieben.
	 */
	public static function iban_is_valid( string $iban ): bool {
		$compact = self::compact( $iban );
		if ( 1 !== preg_match( '/^[A-Z]{2}[0-9]{2}[0-9A-Z]{11,30}$/', $compact ) ) {
			return false;
		}
		// Die ersten vier Zeichen wandern ans Ende, dann wird gerechnet.
		$rotated = substr( $compact, 4 ) . substr( $compact, 0, 4 );
		return 1 === Mod97::remainder( Mod97::digits( $rotated ) );
	}
}
