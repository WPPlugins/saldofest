<?php
/**
 * Der Zeilenstrom eines Monats: die gebuchten Bestellungen als `[id, geaendert, cent]`, aufsteigend nach Kennung, aus
 * der Datenbank statt aus vollen Bestellobjekten (Paket 2, Schritt 5.8a; Feinentwurf 5.8 A4; LGP-5153-009).
 *
 * Bis zum 12.10.2026 lud die Prüfsumme der Route 5 jede Bestellung des Monats als volles `WC_Order` - gemessen rund 55 KB
 * je Bestellung, 203 MB für 2 324 Bestellungen. „Jetzt abgleichen“ endete ab rund 2 300 Bestellungen im laufenden Monat
 * in „There has been a critical error“, Tageslauf und Nachholen ab 3 000 bis 4 000. Der Strom liest drei Spalten je
 * Bestellung in Seiten zu tausend, nach Kennung (Keyset, kein Versatz), aus dem maßgeblichen Speicher: der HPOS-Tabelle,
 * wenn sie führt, sonst den Beiträgen - wie der Abdruck des Monatsstands (`Monatsstand\Abdruck`).
 *
 * GLEICH WIE BISHER, nicht ähnlich. Der Dienst hat seinen Index aus denselben Bestellungen gebaut; jede Abweichung wäre
 * eine Abweichung für immer. Deshalb rechnet der Strom mit denselben Werkzeugen wie WooCommerce selbst:
 * - die Summe: der gespeicherte Betrag durch `wc_format_decimal()` auf `wc_get_price_decimals()` - genau das tut
 *   `WC_Abstract_Order::set_total()` beim Lesen -, dann `Money::to_cents()` wie die Prüfsumme bisher;
 * - die Änderungszeit: die GMT-Spalte als „Y-m-d\TH:i:s\Z“; fehlt sie oder steht dort „0000-00-00 00:00:00“, liest
 *   WooCommerce `null`, und die Prüfsumme nahm die Anlagezeit - dasselbe hier;
 * - der Monat: Anlagezeit (GMT) in den UTC-Grenzen des Berliner Monats, wie `wc_get_orders( date_created )`.
 * Eines kann der Strom nicht: einen Filter auf `woocommerce_order_get_total` ausführen. Hängt einer, nimmt die Prüfsumme
 * den alten Weg über die Objekte (`gilt()`), geblättert und mit geleertem Zwischenspeicher je Seite.
 *
 * Die Gleichheit beider Wege prüft die Reise-Probe `e2e/plugin/assert-monatsstrom.php` auf beiden Speicherarten.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\OrderSnapshots;
use Saldofest\Money;

/**
 * Der Strom.
 */
final class Monatsstrom {

	/** So viele Zeilen je Seite. */
	public const SEITE = 1000;

	/*
	 * Die gebuchten Status stehen in den Abfragen wörtlich, wie im Abdruck des Monatsstands - die Probe
	 * `MonatsstromTest` hält jede Liste an `OrderPush::SYNC_STATUSES`.
	 */

	/**
	 * Ob der Strom dasselbe rechnet wie die Objekte: nur, wenn kein Filter den Betrag beim Lesen ändert.
	 *
	 * WooCommerce hängt in jedem Shop selbst an `woocommerce_order_get_total`: die Weiterleitung an den alten Namen
	 * `woocommerce_order_amount_total` (`WC_Deprecated_Filter_Hooks`). Sie ändert nichts, solange am alten Namen
	 * niemand hängt. Bis zum 13.10.2026 zählte sie als Filter, und der Strom lief in keinem Shop - die Messung bei
	 * 10 000 Bestellungen (LGP-5153-009) sah `strom: false`, die Reise-Probe `assert-monatsstrom.php` wurde rot.
	 */
	public static function gilt(): bool {
		return ! self::fremd_gefiltert( 'woocommerce_order_get_total' ) && ! self::fremd_gefiltert( 'woocommerce_order_amount_total' );
	}

	/**
	 * Ob an einem Haken ein Rückruf hängt, der nicht die Weiterleitung von WooCommerce ist.
	 *
	 * @param string $haken Name des Hakens.
	 */
	private static function fremd_gefiltert( string $haken ): bool {
		global $wp_filter;
		$eintrag   = is_array( $wp_filter ) ? ( $wp_filter[ $haken ] ?? null ) : null;
		$rueckrufe = is_object( $eintrag ) && isset( $eintrag->callbacks ) && is_array( $eintrag->callbacks ) ? $eintrag->callbacks : array();
		foreach ( $rueckrufe as $je_rang ) {
			foreach ( (array) $je_rang as $rueckruf ) {
				$funktion = is_array( $rueckruf ) ? ( $rueckruf['function'] ?? null ) : null;
				if ( is_array( $funktion ) && isset( $funktion[0] ) && is_a( $funktion[0], 'WC_Deprecated_Filter_Hooks' ) ) {
					continue;
				}
				return true;
			}
		}
		return false;
	}

	/**
	 * Ob die HPOS-Tabelle führt.
	 */
	public static function hpos(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Eine Seite gebuchter Bestellungen des Monats, nach Kennung aufsteigend, mit Kennungen größer `$nach`.
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 * @param int    $nach   Die letzte Kennung der vorigen Seite (0 am Anfang).
	 * @param int    $limit  Wie viele höchstens.
	 * @return array<int, array{0: int, 1: string, 2: int, 3: string|null}> Je Bestellung: Kennung, Änderungszeit (ISO,
	 *         GMT), Cent und - seit Schritt 5.8b-2 ([771]) - ihre Schlüsselmarke (null ohne `order_key` oder Schlüssel).
	 */
	public static function bestellungen( string $period, int $nach, int $limit = self::SEITE ): array {
		global $wpdb;
		$grenzen = OrderSnapshots::month_bounds_utc( $period );
		$von     = $grenzen['start']->format( 'Y-m-d H:i:s' );
		$bis     = $grenzen['end']->format( 'Y-m-d H:i:s' );
		if ( self::hpos() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ein Strom über den Speicher, kein Zwischenspeicher.
			$zeilen = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.id AS id, o.date_updated_gmt AS geaendert, o.date_created_gmt AS angelegt, o.total_amount AS betrag, d.order_key AS schluessel FROM %i o LEFT JOIN %i d ON d.order_id = o.id WHERE o.type = 'shop_order' AND o.status IN ('wc-processing', 'wc-completed', 'wc-refunded', 'wc-cancelled') AND o.date_created_gmt >= %s AND o.date_created_gmt < %s AND o.id > %d ORDER BY o.id LIMIT %d",
					$wpdb->prefix . 'wc_orders',
					$wpdb->prefix . 'wc_order_operational_data',
					$von,
					$bis,
					$nach,
					$limit
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
			$zeilen = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID AS id, p.post_modified_gmt AS geaendert, p.post_date_gmt AS angelegt, m.meta_value AS betrag, k.meta_value AS schluessel FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = '_order_total' LEFT JOIN %i k ON k.post_id = p.ID AND k.meta_key = '_order_key' WHERE p.post_type = 'shop_order' AND p.post_status IN ('wc-processing', 'wc-completed', 'wc-refunded', 'wc-cancelled') AND p.post_date_gmt >= %s AND p.post_date_gmt < %s AND p.ID > %d ORDER BY p.ID LIMIT %d",
					$wpdb->posts,
					$wpdb->postmeta,
					$wpdb->postmeta,
					$von,
					$bis,
					$nach,
					$limit
				),
				ARRAY_A
			);
		}
		$aus        = array();
		$schluessel = (string) Schluesselmarke::schluessel();
		foreach ( is_array( $zeilen ) ? $zeilen : array() as $zeile ) {
			$aus[] = array(
				(int) $zeile['id'],
				self::iso( $zeile['geaendert'] ?? null, $zeile['angelegt'] ?? null ),
				Money::to_cents( wc_format_decimal( (string) ( $zeile['betrag'] ?? '0' ), wc_get_price_decimals() ) ),
				Schluesselmarke::fuer( $schluessel, (string) ( $zeile['schluessel'] ?? '' ) ),
			);
		}
		return $aus;
	}

	/**
	 * Die Erstattungen des Monats, deren Bestellung gebucht ist - je Erstattung ihre Kennung und die ihrer Bestellung,
	 * nach Kennung aufsteigend. Dieselbe Menge, die `OrderPush::refund_parent_ids_of_period( $period, true )` zählt:
	 * Erstattungen nach IHREM Datum (C6-3), jede Bestellung gleich welchen Monats, solange sie gebucht ist.
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 * @return array<int, array{0: int, 1: int}>
	 */
	public static function erstattungen( string $period ): array {
		global $wpdb;
		$grenzen = OrderSnapshots::month_bounds_utc( $period );
		$von     = $grenzen['start']->format( 'Y-m-d H:i:s' );
		$bis     = $grenzen['end']->format( 'Y-m-d H:i:s' );
		if ( self::hpos() ) {
			$tabelle = $wpdb->prefix . 'wc_orders';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
			$zeilen = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.id AS id, r.parent_order_id AS eltern FROM %i r JOIN %i o ON o.id = r.parent_order_id WHERE r.type = 'shop_order_refund' AND r.status NOT IN ('trash', 'auto-draft') AND r.date_created_gmt >= %s AND r.date_created_gmt < %s AND o.type = 'shop_order' AND o.status IN ('wc-processing', 'wc-completed', 'wc-refunded', 'wc-cancelled') ORDER BY r.id",
					$tabelle,
					$tabelle,
					$von,
					$bis
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
			$zeilen = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT r.ID AS id, r.post_parent AS eltern FROM %i r JOIN %i o ON o.ID = r.post_parent WHERE r.post_type = 'shop_order_refund' AND r.post_status NOT IN ('trash', 'auto-draft') AND r.post_date_gmt >= %s AND r.post_date_gmt < %s AND o.post_type = 'shop_order' AND o.post_status IN ('wc-processing', 'wc-completed', 'wc-refunded', 'wc-cancelled') ORDER BY r.ID",
					$wpdb->posts,
					$wpdb->posts,
					$von,
					$bis
				),
				ARRAY_A
			);
		}
		$aus = array();
		foreach ( is_array( $zeilen ) ? $zeilen : array() as $zeile ) {
			$aus[] = array( (int) $zeile['id'], (int) $zeile['eltern'] );
		}
		return $aus;
	}

	/**
	 * Die Prüfsumme der Route 5 aus dem Strom - Anzahl, Erstattungen, Summe, Inhaltsabdruck.
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 * @return array{period: string, order_count: int, refund_count: int, sum_total_cents: int, content_hash: string}
	 */
	public static function pruefsumme( string $period ): array {
		$anzahl = 0;
		$summe  = 0;
		$paare  = array();
		$nach   = 0;
		do {
			$seite = self::bestellungen( $period, $nach );
			$voll  = self::SEITE === count( $seite );
			foreach ( $seite as $zeile ) {
				++$anzahl;
				$summe  += $zeile[2];
				$paare[] = array( $zeile[0], $zeile[1] );
				$nach    = $zeile[0];
			}
		} while ( $voll );
		return WireChecksums::row( $period, $anzahl, count( self::erstattungen( $period ) ), $summe, WireChecksums::content_hash( $paare ) );
	}

	/**
	 * Eine GMT-Spalte als ISO-Zeit - und wie WooCommerce: ohne Wert die Anlagezeit (`OrderSnapshots::gmt_iso()`).
	 *
	 * @param mixed $geaendert Die Änderungszeit aus der Datenbank.
	 * @param mixed $angelegt  Die Anlagezeit.
	 */
	public static function iso( $geaendert, $angelegt ): string {
		foreach ( array( $geaendert, $angelegt ) as $wert ) {
			if ( is_string( $wert ) && '' !== $wert && '0000-00-00 00:00:00' !== $wert ) {
				$zeit = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $wert, new \DateTimeZone( 'UTC' ) );
				if ( false !== $zeit ) {
					return $zeit->format( 'Y-m-d\TH:i:s\Z' );
				}
			}
		}
		return gmdate( 'Y-m-d\TH:i:s\Z' );
	}
}
