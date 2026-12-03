<?php
/**
 * Mehrzweck-Gutschein, Einzweck-Gutschein oder keiner - eine Regel für Buchung und Prüfliste (Paket 3, DECISIONS [801]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Bis zum 16.10.2026 kannte Saldofest keinen Gutschein. Ein Geschenkgutschein,
 * der im ganzen Sortiment einlösbar ist, ist ein Mehrzweck-Gutschein: Sein
 * Verkauf unterliegt nicht der Umsatzsteuer, versteuert wird erst die
 * Lieferung bei der Einlösung (§ 3 Abs. 15 Satz 2 UStG). WooCommerce führt ihn
 * richtig ohne Steuer - und Saldofest buchte ihn als Umsatz zu 0 % auf das
 * Inlandskonto, nachdem es den Monat dafür angehalten hatte (LGP-5156-009).
 * Mit Steuerklasse wurde er still zum 19-%-Umsatz (LGP-0288-003).
 *
 * Die Regel steht hier, einmal. Die Quellen, in dieser Reihenfolge:
 *
 * 1. Die Markierung des Shops am Produkt, `_saldofest_gutschein` -
 *    `mehrzweck` oder `einzweck`. Sie geht immer vor, weil nur der Händler
 *    weiß, wofür sein Gutschein gilt: Ein Shop mit einem einzigen Steuersatz,
 *    der nur ins Inland liefert, verkauft Einzweck-Gutscheine (§ 3 Abs. 14
 *    UStG) - deren Verkauf IST Umsatz, und er bucht wie bisher.
 * 2. Die bekannten Gutschein-Erweiterungen aus `data/gutschein-plugins.json`
 *    (ein Produkt-Metafeld, zwei Produkttypen). Was nur eine Erweiterung als
 *    Geschenkkarte kennzeichnet, gilt als Mehrzweck-Gutschein: Eine
 *    Geschenkkarte ist ein Wertguthaben, und wer etwas anderes verkauft, sagt
 *    es mit der Markierung.
 *
 * Bewusst ohne WordPress bis auf das Lesen des Produkts in
 * `art_des_produkts()` - die Entscheidung selbst (`art()`) ist rein.
 */
final class Gutschein {

	/** Ein Mehrzweck-Gutschein: der Verkauf ist kein Umsatz. */
	public const MEHRZWECK = 'mehrzweck';

	/** Ein Einzweck-Gutschein: Ort und Steuer stehen beim Verkauf fest, der Verkauf ist Umsatz. */
	public const EINZWECK = 'einzweck';

	/** Das Produkt-Metafeld, in dem der Shop die Art seines Gutscheins vermerkt. */
	public const MARKIERUNG = '_saldofest_gutschein';

	/**
	 * Die Liste der bekannten Erweiterungen, einmal je Lauf gelesen.
	 *
	 * @var array{produkt_meta: array<int, array{key: string, kennwert: string}>, produkt_typen: array<int, string>, einloesung_positionen: array<int, string>}|null
	 */
	private static ?array $liste = null;

	/**
	 * Die Entscheidung, rein: Markierung, dann Metafelder, dann Produkttypen.
	 *
	 * @param string                $markierung Wert von `_saldofest_gutschein` - am Produkt, sonst am Elternprodukt.
	 * @param array<string, string> $meta       Die Metafelder aus der Liste, wie das Produkt sie trägt (Schlüssel => Wert).
	 * @param array<int, string>    $typen      Produkttyp, bei einer Variante auch der des Elternprodukts.
	 * @param array<string, mixed>  $liste      Die Liste (`liste()`); in einer Probe frei wählbar.
	 * @return string|null `mehrzweck`, `einzweck` oder null - kein Gutschein.
	 */
	public static function art( string $markierung, array $meta, array $typen, array $liste ): ?string {
		$markierung = strtolower( trim( $markierung ) );
		if ( self::MEHRZWECK === $markierung || self::EINZWECK === $markierung ) {
			return $markierung;
		}
		foreach ( (array) ( $liste['produkt_meta'] ?? array() ) as $eintrag ) {
			$key = (string) ( $eintrag['key'] ?? '' );
			if ( '' !== $key && isset( $meta[ $key ] ) && strtolower( trim( (string) $meta[ $key ] ) ) === strtolower( (string) ( $eintrag['kennwert'] ?? '' ) ) ) {
				return self::MEHRZWECK;
			}
		}
		$bekannt = array_map( 'strval', (array) ( $liste['produkt_typen'] ?? array() ) );
		foreach ( $typen as $typ ) {
			if ( in_array( (string) $typ, $bekannt, true ) ) {
				return self::MEHRZWECK;
			}
		}
		return null;
	}

	/**
	 * Die Art des Gutscheins, den eine Bestellposition verkauft - gefragt am heutigen Produkt.
	 *
	 * Eine Variante (PW Gift Cards führt die Beträge als Varianten) fragt ihr
	 * Elternprodukt mit: Die Markierung steht im Reiter „Allgemein“ des
	 * Elternprodukts, ebenso Metafeld und Typ der Erweiterung. Ein Produkt, das
	 * es nicht mehr gibt, ist kein Gutschein - wie bei `Leistungsart`: Im Zweifel
	 * bucht es wie bisher.
	 *
	 * @param mixed $product Das Produkt der Position (`WC_Order_Item_Product::get_product()`), oder etwas anderes.
	 */
	public static function art_des_produkts( $product ): ?string {
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$teile  = array( $product );
		$eltern = (int) $product->get_parent_id();
		if ( $eltern > 0 && function_exists( 'wc_get_product' ) ) {
			$parent = wc_get_product( $eltern );
			if ( $parent instanceof \WC_Product ) {
				$teile[] = $parent;
			}
		}
		$liste      = self::liste();
		$markierung = '';
		$meta       = array();
		$typen      = array();
		foreach ( $teile as $teil ) {
			if ( '' === $markierung ) {
				$markierung = trim( (string) $teil->get_meta( self::MARKIERUNG ) );
			}
			foreach ( $liste['produkt_meta'] as $eintrag ) {
				$wert = (string) $teil->get_meta( $eintrag['key'] );
				if ( '' !== $wert && ! isset( $meta[ $eintrag['key'] ] ) ) {
					$meta[ $eintrag['key'] ] = $wert;
				}
			}
			$typen[] = (string) $teil->get_type();
		}
		return self::art( $markierung, $meta, $typen, $liste );
	}

	/**
	 * Ob eine Bestellposition dieser Art eine eingelöste Geschenkkarte ist (`einloesung_positionen`).
	 *
	 * @param string $typ `order_item_type` aus `woocommerce_order_items`.
	 */
	public static function ist_einloesung( string $typ ): bool {
		return in_array( $typ, self::liste()['einloesung_positionen'], true );
	}

	/**
	 * Die Liste aus `data/gutschein-plugins.json` - geprüft und auf das Nötige gekürzt.
	 *
	 * @return array{produkt_meta: array<int, array{key: string, kennwert: string}>, produkt_typen: array<int, string>, einloesung_positionen: array<int, string>}
	 */
	public static function liste(): array {
		if ( null === self::$liste ) {
			self::$liste = self::liste_aus( SALDOFEST_DIR );
		}
		return self::$liste;
	}

	/**
	 * Dieselbe Liste aus einem gegebenen Verzeichnis.
	 *
	 * Fehlt die Datei oder ist sie unbrauchbar, kennt Saldofest keine
	 * Erweiterung - die eigene Markierung wirkt weiter. Das ist die schwächere
	 * Erkennung, nicht die falsche Buchung: Ohne Liste bucht ein Gutschein wie
	 * vor dem 16.10.2026, und G10 nennt ihn.
	 *
	 * @param string $root Installationsverzeichnis.
	 * @return array{produkt_meta: array<int, array{key: string, kennwert: string}>, produkt_typen: array<int, string>, einloesung_positionen: array<int, string>}
	 */
	public static function liste_aus( string $root ): array {
		$leer  = array(
			'produkt_meta'          => array(),
			'produkt_typen'         => array(),
			'einloesung_positionen' => array(),
		);
		$datei = $root . '/data/gutschein-plugins.json';
		if ( ! is_readable( $datei ) ) {
			return $leer;
		}
		$roh = json_decode( (string) file_get_contents( $datei ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled data file.
		if ( ! is_array( $roh ) ) {
			return $leer;
		}
		foreach ( (array) ( $roh['produkt_meta'] ?? array() ) as $eintrag ) {
			if ( is_array( $eintrag ) && '' !== (string) ( $eintrag['key'] ?? '' ) ) {
				$leer['produkt_meta'][] = array(
					'key'      => (string) $eintrag['key'],
					'kennwert' => (string) ( $eintrag['kennwert'] ?? '' ),
				);
			}
		}
		foreach ( array( 'produkt_typen', 'einloesung_positionen' ) as $art ) {
			foreach ( (array) ( $roh[ $art ] ?? array() ) as $eintrag ) {
				if ( is_array( $eintrag ) && '' !== (string) ( $eintrag['typ'] ?? '' ) ) {
					$leer[ $art ][] = (string) $eintrag['typ'];
				}
			}
		}
		return $leer;
	}
}
