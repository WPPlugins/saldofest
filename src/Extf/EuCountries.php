<?php
/**
 * GENERATED - do not edit. Source: fixtures/eu-countries.json
 * Regenerate: node scripts/generate-shared-constants.mjs
 *
 * Befund A19: 26 Einträge, zweimal, in identischer Reihenfolge - einmal in LinePipeline.php, einmal in line-pipeline.ts. Sie stimmten überein, und nichts verglich sie. Zwei Zeilen unter der TypeScript-Kopie stand der Satz „Two copies of this rule is how the plugin and the service came to disagree about which orders exist at all" - über eine andere Liste, während die eigene daneben lag.
 *
 * @package Saldofest
 */

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * The rest of the Community, and the two rules that go with it.
 */
final class EuCountries {
	/**
	 * Die Liste enthält DE ABSICHTLICH NICHT: Sie ist das übrige Gemeinschaftsgebiet. Jeder Aufrufer schrieb deshalb von Hand „country !== DE && liste.enthält(country)" - der Konstantenname sagt „EU", gemeint war „EU-Ausland". Diese ungeschriebene Regel heißt jetzt is_eu_foreign() und wird nicht mehr an sechs Stellen neu erfunden.
	 *
	 * @var string[]
	 */
	public const CODES = array(
		'AT',
		'BE',
		'BG',
		'HR',
		'CY',
		'CZ',
		'DK',
		'EE',
		'FI',
		'FR',
		'GR',
		'HU',
		'IE',
		'IT',
		'LV',
		'LT',
		'LU',
		'MT',
		'NL',
		'PL',
		'PT',
		'RO',
		'SK',
		'SI',
		'ES',
		'SE',
	);

	/** The country whose VAT this shop charges by default. */
	public const HOME = 'DE';

	/**
	 * Steuergebiete der Gemeinschaft, die kein Land der Liste sind (Paket 3, LGP-0286-011): Nordirland für Waren.
	 *
	 * @var string[]
	 */
	public const GEMEINSCHAFTSGEBIETE = array(
		'XI',
	);

	/**
	 * Paket 3 (LGP-0286-011 mit LGP-6008-002, LGP-6101-002, LGP-5156-014; DECISIONS [797] 6 und [805]): Das Gemeinschaftsgebiet ist nicht die Liste der Länderkürzel. Nordirland gehört für Warenlieferungen zum übrigen Gemeinschaftsgebiet (§ 30 Abs. 1 UStG), WooCommerce meldet es als GB; Monaco gilt als Frankreich (§ 1 Abs. 2a Satz 2 UStG, Art. 7 MwStSystRL), WooCommerce meldet MC; Helgoland und Büsingen sind kein Inland (§ 1 Abs. 2 UStG), die Kanarischen Inseln, Ceuta, Melilla, der Berg Athos, Livigno, Campione d'Italia, die Åland-Inseln und die französischen Überseegebiete gehören nicht zum Gebiet ihres Staats im Sinne der Richtlinie (Art. 6 MwStSystRL, konsolidierte Fassung vom 14.04.2025) - und alle tragen das Kürzel eines EU-Staats. Erkannt wird an dem, was die Anschrift trägt: Postleitzahl, Provinz von WooCommerce, Ort. Was keine Regel trifft, bleibt sein Land; eine Adresse ohne Postleitzahl bleibt, was das Kürzel sagt - die Grenze nennt das Begleitblatt. Der Luganer See und die deutschen Freihäfen haben keine eigene Anschrift und stehen deshalb nicht hier.
	 *
	 * @var array<int, array{gebiet: string, land: string, plz: string[], provinz: string[], orte: string[], nur_waren: bool, name: string}>
	 */
	public const GEBIETE = array(
		array(
			'gebiet'    => 'XI',
			'land'      => 'GB',
			'plz'       => array( 'BT' ),
			'provinz'   => array(),
			'orte'      => array(),
			'nur_waren' => true,
			'name'      => 'Nordirland',
		),
		array(
			'gebiet'    => 'FR',
			'land'      => 'MC',
			'plz'       => array(),
			'provinz'   => array(),
			'orte'      => array(),
			'nur_waren' => false,
			'name'      => 'Monaco',
		),
		array(
			'gebiet'    => 'ES-CN',
			'land'      => 'ES',
			'plz'       => array( '35', '38' ),
			'provinz'   => array( 'GC', 'TF' ),
			'orte'      => array(),
			'nur_waren' => false,
			'name'      => 'Kanarische Inseln',
		),
		array(
			'gebiet'    => 'ES-CE',
			'land'      => 'ES',
			'plz'       => array( '51' ),
			'provinz'   => array( 'CE' ),
			'orte'      => array(),
			'nur_waren' => false,
			'name'      => 'Ceuta',
		),
		array(
			'gebiet'    => 'ES-ML',
			'land'      => 'ES',
			'plz'       => array( '52' ),
			'provinz'   => array( 'ML' ),
			'orte'      => array(),
			'nur_waren' => false,
			'name'      => 'Melilla',
		),
		array(
			'gebiet'    => 'GR-69',
			'land'      => 'GR',
			'plz'       => array( '63086' ),
			'provinz'   => array(),
			'orte'      => array(),
			'nur_waren' => false,
			'name'      => 'Berg Athos',
		),
		array(
			'gebiet'    => 'IT-LIVIGNO',
			'land'      => 'IT',
			'plz'       => array( '23041' ),
			'provinz'   => array(),
			'orte'      => array( 'Livigno' ),
			'nur_waren' => false,
			'name'      => 'Livigno',
		),
		array(
			'gebiet'    => 'IT-CAMPIONE',
			'land'      => 'IT',
			'plz'       => array( '22061' ),
			'provinz'   => array(),
			'orte'      => array( 'Campione d\'Italia' ),
			'nur_waren' => false,
			'name'      => 'Campione d\'Italia',
		),
		array(
			'gebiet'    => 'DE-HELGOLAND',
			'land'      => 'DE',
			'plz'       => array( '27498' ),
			'provinz'   => array(),
			'orte'      => array( 'Helgoland' ),
			'nur_waren' => false,
			'name'      => 'Helgoland',
		),
		array(
			'gebiet'    => 'DE-BUESINGEN',
			'land'      => 'DE',
			'plz'       => array( '78266' ),
			'provinz'   => array(),
			'orte'      => array( 'Büsingen' ),
			'nur_waren' => false,
			'name'      => 'Büsingen',
		),
		array(
			'gebiet'    => 'FI-01',
			'land'      => 'FI',
			'plz'       => array( '22' ),
			'provinz'   => array(),
			'orte'      => array(),
			'nur_waren' => false,
			'name'      => 'Åland-Inseln',
		),
		array(
			'gebiet'    => 'FR-OM',
			'land'      => 'FR',
			'plz'       => array( '97', '984', '986', '987', '988' ),
			'provinz'   => array(),
			'orte'      => array(),
			'nur_waren' => false,
			'name'      => 'französische Überseegebiete',
		),
	);

	/**
	 * Whether a country - or a territory from `gebiet()` - is in the rest of the Community.
	 *
	 * @param string $country ISO 3166-1 alpha-2 or a territory code, any case.
	 */
	public static function is_eu( string $country ): bool {
		$code = strtoupper( $country );
		return in_array( $code, self::CODES, true ) || in_array( $code, self::GEMEINSCHAFTSGEBIETE, true );
	}

	/**
	 * Whether a delivery to this country is an intra-Community one.
	 *
	 * Identical to is_eu() because HOME is deliberately absent from the
	 * list - but the caller should not have to know that, and every caller
	 * that wrote the combination by hand had to.
	 *
	 * @param string $country ISO 3166-1 alpha-2, any case.
	 */
	public static function is_eu_foreign( string $country ): bool {
		return self::HOME !== strtoupper( $country ) && self::is_eu( $country );
	}

	/**
	 * Whether a delivery leaves the Community altogether (Ausfuhr).
	 *
	 * Not the negation of is_eu_foreign(): an unknown country is neither an
	 * intra-Community supply nor a proven export, and a zero rate on it is
	 * not something to book against the export account.
	 *
	 * @param string $country ISO 3166-1 alpha-2, any case.
	 */
	public static function is_third_country( string $country ): bool {
		$code = strtoupper( $country );
		return '' !== $code && self::HOME !== $code && ! self::is_eu( $code );
	}

	/**
	 * Befund A3-2 (hoch): DATEV-Feld 40 traegt EU-Land UND USt-IdNr., und die amtliche Beschreibung nennt dazu ausdruecklich zwei Ausnahmen vom ISO-Code: „Griechenland = EL, Nordirland = XI“ (fixtures/datev/source-datev-format-strapi.json, Feld 40). Der Baum kannte keine einzige Abbildung: eine OSS-Bestellung nach Griechenland schrieb „GR“ in ein Feld, das „EL“ verlangt. Der Formatpruefer konnte es prinzipiell nicht sehen, weil Feld 40 im Feldregister nur eine Laenge von 15 hat und keine Werteliste. XI braucht keine Abbildung: Seit Paket 3 (LGP-0286-011, [805]) erkennt `gebiet()` Nordirland an der Postleitzahl BT, und das Steuergebiet heisst dann schon XI - das Kuerzel, das DATEV verlangt.
	 *
	 * @var array<string, string>
	 */
	public const DATEV_CODES = array(
		'GR' => 'EL',
	);

	/**
	 * The code DATEV field 40 expects for a country.
	 *
	 * Identical to the ISO code everywhere except where the official
	 * description names an exception. Never call this for anything but
	 * field 40: every other surface of this product speaks ISO, and a
	 * Kanzlei reading 'EL' in a checklist message would look for a country
	 * that does not exist under that name.
	 *
	 * @param string $country ISO 3166-1 alpha-2, any case.
	 */
	public static function datev_code( string $country ): string {
		$code = strtoupper( $country );
		return self::DATEV_CODES[ $code ] ?? $code;
	}

	/**
	 * Ebenso ungeschrieben war, welches Land überhaupt zählt: Lieferland, sonst Rechnungsland, in Großbuchstaben. Diese Regel stand handgeschrieben in Checklist.php (dreimal), LinePipeline.php, line-pipeline.ts und run.ts - und im serverseitigen G3 stand sie NICHT, weder der Rückfall auf das Rechnungsland noch die Normalisierung. Das ist die Hälfte von Befund A2-19. Paket 3 (LGP-0286-011, DECISIONS [805]): Gefragt wird seither nicht mehr das Land, sondern das Steuergebiet - aus Land, Postleitzahl, Provinz und Ort derselben Anschrift (`gebiet()`). Das Länderkürzel allein irrte bei Nordirland, Monaco und den Sondergebieten mit dem Kürzel eines EU-Staats.
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 */
	public static function destination( array $order ): string {
		// Die Momentaufnahme traegt das Gebiet schon (`OrderSnapshots::order_snapshot()`): Postleitzahl und Ort sind
		// personenbezogen und reisen nicht weiter als bis zu dieser Frage.
		if ( isset( $order['steuergebiet'] ) && is_string( $order['steuergebiet'] ) ) {
			return strtoupper( $order['steuergebiet'] );
		}
		// Postleitzahl, Provinz und Ort aus DERSELBEN Anschrift wie das Land: Eine Lieferanschrift in Las Palmas mit
		// einer Rechnungsanschrift in Madrid ist eine Lieferung auf die Kanarischen Inseln.
		$art = '' !== trim( (string) ( $order['shipping_country'] ?? '' ) ) ? 'shipping' : 'billing';
		return self::gebiet(
			(string) ( $order[ $art . '_country' ] ?? '' ),
			(string) ( $order[ $art . '_postcode' ] ?? '' ),
			(string) ( $order[ $art . '_state' ] ?? '' ),
			(string) ( $order[ $art . '_city' ] ?? '' ),
			true === ( $order['nur_leistungen'] ?? false )
		);
	}

	/**
	 * Das Steuergebiet einer Anschrift (Paket 3, LGP-0286-011): das Land, ausser eine Regel aus `GEBIETE` trifft.
	 *
	 * Eine Regel ohne Postleitzahl, Provinz und Ort gilt fuer das ganze Land (Monaco). Sonst genuegt eines der drei:
	 * der Anfang der Postleitzahl, die Provinz, wie WooCommerce sie fuehrt, oder der Anfang des Ortsnamens.
	 *
	 * @param string $country        ISO-Kuerzel, wie WooCommerce es fuehrt.
	 * @param string $postcode       Postleitzahl, beliebig geschrieben.
	 * @param string $state          Provinz-Kuerzel von WooCommerce.
	 * @param string $city           Ort.
	 * @param bool   $nur_leistungen Ob die Bestellung nur aus Leistungen besteht - Nordirland gilt nur fuer Waren.
	 */
	public static function gebiet( string $country, string $postcode = '', string $state = '', string $city = '', bool $nur_leistungen = false ): string {
		$land    = strtoupper( trim( $country ) );
		$plz     = (string) preg_replace( '/[^A-Z0-9]+/', '', strtoupper( $postcode ) );
		$provinz = strtoupper( trim( $state ) );
		$ort     = self::ort( $city );
		foreach ( self::GEBIETE as $regel ) {
			if ( $regel['land'] !== $land || ( $regel['nur_waren'] && $nur_leistungen ) ) {
				continue;
			}
			if ( array() === $regel['plz'] && array() === $regel['provinz'] && array() === $regel['orte'] ) {
				return $regel['gebiet'];
			}
			foreach ( $regel['plz'] as $anfang ) {
				if ( '' !== $plz && 0 === strpos( $plz, $anfang ) ) {
					return $regel['gebiet'];
				}
			}
			if ( '' !== $provinz && in_array( $provinz, $regel['provinz'], true ) ) {
				return $regel['gebiet'];
			}
			foreach ( $regel['orte'] as $name ) {
				if ( '' !== $ort && 0 === strpos( $ort, self::ort( $name ) ) ) {
					return $regel['gebiet'];
				}
			}
		}
		return $land;
	}

	/**
	 * Der Name eines Steuergebiets fuer einen Satz - das Kuerzel, wenn es ein Land ist.
	 *
	 * @param string $code Steuergebiet aus `gebiet()`.
	 */
	public static function gebiet_name( string $code ): string {
		if ( ! self::ist_sondergebiet( $code ) && ! in_array( $code, self::GEMEINSCHAFTSGEBIETE, true ) ) {
			return $code; // Ein Land heisst, wie es heisst - Monaco wird zu FR, und FR bleibt FR.
		}
		foreach ( self::GEBIETE as $regel ) {
			if ( $regel['gebiet'] === $code ) {
				return $regel['name'] . ' (' . $regel['land'] . ')';
			}
		}
		return $code;
	}

	/**
	 * Ob ein Steuergebiet ein Sondergebiet ist, das umsatzsteuerlich nicht zu dem Staat gehoert, dessen Kuerzel die
	 * Anschrift traegt (Kanarische Inseln, Helgoland, ...).
	 *
	 * @param string $code Steuergebiet aus `gebiet()`.
	 */
	public static function ist_sondergebiet( string $code ): bool {
		return false !== strpos( $code, '-' );
	}

	/**
	 * Ein Ortsname zum Vergleichen: klein, nur Buchstaben.
	 *
	 * @param string $city Ort.
	 */
	private static function ort( string $city ): string {
		return (string) preg_replace( '/[^\p{L}]+/u', '', mb_strtolower( $city, 'UTF-8' ) );
	}
}
