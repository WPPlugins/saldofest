<?php
/**
 * Was WooCommerce dem Plugin nicht sagt: Unterbestellungen eines Marktplatzes
 * und Erstattungen, die ein anderes Plugin aus den Abfragen nimmt (Paket 3,
 * LGP-0302-012, LGP-2002-001).
 *
 * Ein Shop, der selbst Marktplatz mehrerer Anbieter ist (Dokan, MultiVendorX
 * u. a.), teilt eine Bestellung auf je eine UNTERbestellung je Anbieter auf.
 * Saldofest fragte Bestellungen mit Typ, Status und Zeitraum ab - ohne
 * Elternfilter - und buchte Eltern- und Unterbestellungen: Umsatz und Steuer
 * doppelt, und keine Regel schlug an, weil jede Bestellung in sich stimmte.
 *
 * MultiVendorX haengt in der Verwaltung an JEDE `wc_get_orders()`-Abfrage
 * `parent = 0` - auch an die nach Erstattungen, deren Elternwert nie 0 ist. Der
 * Monat las dann keine einzige Erstattung und buchte die Bestellungen ohne sie.
 *
 * Beides zaehlt diese Klasse am Speicher selbst, an WooCommerce vorbei, ueber
 * dieselben Tabellen wie der Abdruck (`Abdruck::jetzt()`). Was sie findet, sagt
 * die Pruefliste (R20, R21); gezaehlt wird, nicht gebucht.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\OrderSnapshots;

/**
 * Zaehlungen am Speicher fuer R20 und R21.
 */
final class Marktplatz {

	/**
	 * Wie viele Unterbestellungen (Bestellungen mit Elternbestellung) in den Monat gehoeren - ausser Entwuerfen und
	 * Papierkorb.
	 *
	 * Nach derselben Monatsregel, nach der gebucht wird (`Extf\Buchungstag`,
	 * `OrderSnapshots::buchbare_seite()` seit 3122cfdb) - bezahlt im Monat, ohne Zahlung angelegt im Monat. Hier zaehlte
	 * das Anlagedatum: Eine Unterbestellung vom 30.10., bezahlt am 03.11., buchte im November mit ihrer Elternbestellung
	 * doppelt, und R20 schwieg dort, wenn im November keine neue angelegt wurde - waehrend der Oktober rot stand, in dem
	 * nichts buchte.
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function unterbestellungen( string $period ): int {
		global $wpdb;
		$grenzen = OrderSnapshots::month_bounds_utc( $period );
		$von     = $grenzen['start']->format( 'Y-m-d H:i:s' );
		$bis     = $grenzen['end']->format( 'Y-m-d H:i:s' );
		if ( self::hpos() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- gezaehlt wird am Speicher, an WooCommerce und seinen Filtern vorbei.
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i o LEFT JOIN %i d ON d.order_id = o.id WHERE o.type = 'shop_order' AND o.parent_order_id > 0 AND o.status NOT IN ('wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash') AND ( ( d.date_paid_gmt >= %s AND d.date_paid_gmt < %s ) OR ( d.date_paid_gmt IS NULL AND o.date_created_gmt >= %s AND o.date_created_gmt < %s ) )",
					$wpdb->prefix . 'wc_orders',
					$wpdb->prefix . 'wc_order_operational_data',
					$von,
					$bis,
					$von,
					$bis
				)
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- dito, im Beitragsspeicher; `_date_paid` ist dort ein Zeitstempel.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i p LEFT JOIN %i z ON z.post_id = p.ID AND z.meta_key = '_date_paid' WHERE p.post_type = 'shop_order' AND p.post_parent > 0 AND p.post_status NOT IN ('wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash') AND ( ( COALESCE(z.meta_value, '') <> '' AND CAST(z.meta_value AS UNSIGNED) >= %d AND CAST(z.meta_value AS UNSIGNED) < %d ) OR ( COALESCE(z.meta_value, '') = '' AND p.post_date_gmt >= %s AND p.post_date_gmt < %s ) )",
				$wpdb->posts,
				$wpdb->postmeta,
				$grenzen['start']->getTimestamp(),
				$grenzen['end']->getTimestamp(),
				$von,
				$bis
			)
		);
	}

	/** Ob WooCommerce die Bestellungen in eigenen Tabellen fuehrt (HPOS). */
	private static function hpos(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/**
	 * Wie viele Erstattungen der Monat am Speicher hat - ausser Entwuerfen und
	 * Papierkorb, wie `OrderSnapshots::refunds()` sie mit WooCommerce lesen soll.
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function erstattungen( string $period ): int {
		global $wpdb;
		$grenzen = OrderSnapshots::month_bounds_utc( $period );
		$von     = $grenzen['start']->format( 'Y-m-d H:i:s' );
		$bis     = $grenzen['end']->format( 'Y-m-d H:i:s' );
		if ( self::hpos() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- gezaehlt wird am Speicher, an WooCommerce und seinen Filtern vorbei.
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i WHERE type = 'shop_order_refund' AND status NOT IN ('wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash') AND date_created_gmt >= %s AND date_created_gmt < %s",
					$wpdb->prefix . 'wc_orders',
					$von,
					$bis
				)
			);
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- dito, im Beitragsspeicher.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE post_type = 'shop_order_refund' AND post_status NOT IN ('wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash') AND post_date_gmt >= %s AND post_date_gmt < %s",
				$wpdb->posts,
				$von,
				$bis
			)
		);
	}
}
