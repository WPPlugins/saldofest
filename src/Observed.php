<?php
/**
 * What the shop actually contains, as opposed to what it contained at setup
 * time (Befund K-3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

use Saldofest\Export\ExportService;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the tax rates and gateway ids that really occur - in WooCommerce's
 * own tables and in the orders - so the settings form can offer a field for
 * every account the checklist can demand.
 *
 * Two deliberate limits keep this cheap enough for a page render:
 *
 *   - the window is the range the merchant can still export: the 24
 *     selectable months (`window_start()`), and only orders whose status
 *     books (`OrderStatuses::BOOKABLE`);
 *   - the answer is cached for ten minutes. A gateway that appears mid-hour
 *     is not urgent; a settings page that scans the order table on every
 *     keystroke of the browser's back button is.
 *
 * Paket 3 (LGP-0228-023, LGP-0228-022): Hier stand „three full months plus
 * the current one“ und „DISTINCT scans over columns the order stores already
 * index by date“. Beides stimmte nicht: Das Fenster sind seit A1-02 die 24
 * waehlbaren Monate, und die Steuersaetze wurden OHNE Datumsgrenze ueber jede
 * Steuerposition gelesen, die der Shop je hatte - ueber eine Spalte ohne
 * Index, bei jedem ersten Seitenaufruf nach jedem Speichern. Gezaehlt wurde
 * dazu jeder Status: Ein Kassen-Entwurf der Block-Kasse ohne Zahlart machte
 * die Zeile „Ohne Zahlart“, und gescheiterte oder stornierte Bestellungen
 * machten Zahlarten zu Zeilen. Jetzt beginnt jede Abfrage bei den
 * Bestellungen - Typ, Status, Datum, das, was die Bestelltabellen indizieren -
 * und keine laedt ein Bestellobjekt.
 *
 * The transient IS a write during a page render, and Befund B-9 is about
 * exactly that class. It is a cache and nothing else: it changes no product
 * state, is invisible to the merchant, and its absence changes only how long
 * the page takes. The alternative - scanning the order tables on every
 * render - is the worse of the two.
 */
final class Observed {

	private const CACHE_KEY = 'saldofest_observed_shop';
	private const CACHE_TTL = 600;

	/**
	 * Gateway ids and titles: every gateway WooCommerce has REGISTERED plus
	 * every gateway id that appears in the orders.
	 *
	 * Not `get_available_payment_gateways()`: it answers only for the current
	 * cart - empty in the admin, so a cash-on-delivery gateway with a cart
	 * condition would be missing - and only for installed plugins, so ids of
	 * an uninstalled gateway that orders still carry would be missing too.
	 *
	 * Each registered gateway carries its switch (`enabled`, "yes" in
	 * WooCommerce), so the wizard can keep switched-off gateways apart -
	 * judged by the switch, not by the cart, for the reason above.
	 *
	 * @return array{registered: array<int, array{gateway_id: string, title: string, enabled: bool}>, observed: array<int, array{gateway_id: string, title: string}>}
	 */
	public static function gateways(): array {
		return array(
			'registered' => self::registered_gateways(),
			'observed'   => self::cached()['gateways'],
		);
	}

	/**
	 * Only the gateways WooCommerce has registered, with their switch - without the scan of the orders (the invoice
	 * settings ask this, `Admin\OffeneZahlartenFeld`).
	 *
	 * @return array<int, array{gateway_id: string, title: string, enabled: bool}>
	 */
	public static function registered_gateways(): array {
		$registered = array();
		if ( function_exists( 'WC' ) && null !== WC()->payment_gateways() ) {
			foreach ( WC()->payment_gateways()->payment_gateways() as $id => $gateway ) {
				$registered[] = array(
					'gateway_id' => (string) $id,
					'title'      => (string) $gateway->get_method_title(),
					'enabled'    => 'yes' === (string) $gateway->enabled,
				);
			}
		}
		return $registered;
	}

	/**
	 * Tax rates: everything configured in WooCommerce plus every rate seen on
	 * an order tax line in the window.
	 *
	 * `observed` carries only the rates a DOMESTIC delivery has used
	 * (Befund C1-2). A rate that only ever appeared on a delivery into
	 * another EU country books through the OSS account (Blaupause 5.4/5.5)
	 * and must not become a mandatory revenue row - filling one in is what
	 * switched the OSS booking off: `LinePipeline::revenue_account()` prefers
	 * a configured rate, and the line then lost its BU key, its country and
	 * its rate. `Prefill::woo_tax_rates_split()` has made the same
	 * distinction for the RATE table since Befund I-4; this is the second
	 * source, which was missed.
	 *
	 * @return array{configured: array<int, float>, observed: array<int, float>, observed_foreign: array<int, float>}
	 */
	public static function tax_rates(): array {
		$cached = self::cached();
		return array(
			'configured'       => Prefill::woo_tax_rates(),
			'observed'         => $cached['rates'],
			'observed_foreign' => $cached['foreign_rates'],
		);
	}

	/**
	 * Drop the cache (called after a settings save, so a merchant who just
	 * changed something does not have to wait ten minutes to see it).
	 */
	public static function flush(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * The cached scan of the order tables.
	 *
	 * The guard asks for `foreign_rates` too (Befund C1-2): an entry written
	 * before the split would otherwise keep serving the undivided list for
	 * the rest of its ten minutes, and the whole point is that a foreign rate
	 * never reaches the form.
	 *
	 * @return array{gateways: array<int, array{gateway_id: string, title: string}>, rates: array<int, float>, foreign_rates: array<int, float>}
	 */
	private static function cached(): array {
		$cached = get_transient( self::CACHE_KEY );
		if ( is_array( $cached ) && isset( $cached['gateways'], $cached['rates'], $cached['foreign_rates'] ) ) {
			return $cached;
		}
		$rates = self::scan_rates();
		$fresh = array(
			'gateways'      => self::scan_gateways(),
			'rates'         => $rates['domestic'],
			'foreign_rates' => $rates['foreign'],
		);
		set_transient( self::CACHE_KEY, $fresh, self::CACHE_TTL );
		return $fresh;
	}

	/**
	 * Distinct payment methods of the orders in the window.
	 *
	 * Paket 3 (LGP-0228-022): nur gebuchte Status. Eine gescheiterte,
	 * stornierte oder abgebrochene Bestellung bucht nichts - ihre Zahlart
	 * brauchte trotzdem eine Zeile. Die klassische Abfrage beginnt jetzt bei
	 * den Bestellungen (Typ, Status - der Index der Beitragstabelle), nicht bei
	 * jeder `_payment_method`-Zeile, die der Shop je geschrieben hat
	 * (LGP-0228-023).
	 *
	 * @return array<int, array{gateway_id: string, title: string}>
	 */
	private static function scan_gateways(): array {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN list is built from OrderStatuses::BOOKABLE, a constant; every value still goes through prepare().
		global $wpdb;
		$since  = self::window_start();
		$status = self::booked_statuses();
		$platz  = implode( ', ', array_fill( 0, count( $status ), '%s' ) );
		$rows   = array();
		if ( self::hpos_active() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- read-only DISTINCT over the order table; the placeholders are built from a constant list; the transient above is the cache.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT payment_method AS gateway_id, payment_method_title AS title
					 FROM {$wpdb->prefix}wc_orders
					 WHERE type = 'shop_order' AND status IN ( {$platz} ) AND date_created_gmt >= %s AND payment_method <> ''
					 LIMIT 200",
					...array_merge( $status, array( $since ) )
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- read-only DISTINCT over posts and postmeta; the placeholders are built from a constant list; the transient above is the cache.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT m.meta_value AS gateway_id, COALESCE(t.meta_value, '') AS title
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_payment_method'
					 LEFT JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_payment_method_title'
					 WHERE p.post_type = 'shop_order' AND p.post_status IN ( {$platz} ) AND p.post_date_gmt >= %s
					   AND m.meta_value <> ''
					 LIMIT 200",
					...array_merge( $status, array( $since ) )
				),
				ARRAY_A
			);
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'gateway_id' => (string) $row['gateway_id'],
				'title'      => (string) ( $row['title'] ?? '' ),
			);
		}
		// Paket 3 (LGP-0220-011): Die Eltern der Erstattungen im Fenster - egal wie alt. R2 verlangt fuer sie ein Konto (C2-21),
		// und eine Zahlart, die nur an einer aelteren Bestellung haengt und deren Plugin entfernt ist, stand in keiner Quelle
		// des Formulars: rot ohne Zeile, die es erfuellt.
		$gesehen = array_column( $out, 'gateway_id' );
		foreach ( self::scan_refund_parent_gateways( $since ) as $row ) {
			if ( ! in_array( $row['gateway_id'], $gesehen, true ) ) {
				$out[]     = $row;
				$gesehen[] = $row['gateway_id'];
			}
		}
		// Befund A7-2: orders WITHOUT a gateway need a row too - but only if
		// there is money in them. A 0,00 EUR order books nothing and demands
		// no account, and offering the row for every voucher shop would be
		// noise on a page whose whole point is that every line matters.
		if ( self::has_gateway_less_order( $since ) ) {
			$out[] = array(
				'gateway_id' => '',
				'title'      => '',
			);
		}
		return $out;
		// phpcs:enable
	}

	/**
	 * Die Zahlarten der Eltern von Erstattungen, die im Fenster angelegt wurden (Paket 3, LGP-0220-011).
	 *
	 * @param string $since Beginn des Fensters (GMT, `Y-m-d H:i:s`).
	 * @return array<int, array{gateway_id: string, title: string}>
	 */
	private static function scan_refund_parent_gateways( string $since ): array {
		global $wpdb;
		if ( self::hpos_active() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only DISTINCT over the order table; the transient of cached() is the cache.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT o.payment_method AS gateway_id, o.payment_method_title AS title
					 FROM {$wpdb->prefix}wc_orders r
					 INNER JOIN {$wpdb->prefix}wc_orders o ON o.id = r.parent_order_id
					 WHERE r.type = 'shop_order_refund' AND r.date_created_gmt >= %s AND o.payment_method <> ''
					 LIMIT 200",
					$since
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only DISTINCT over posts and postmeta; the transient of cached() is the cache.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT DISTINCT m.meta_value AS gateway_id, COALESCE(t.meta_value, '') AS title
					 FROM {$wpdb->posts} r
					 INNER JOIN {$wpdb->postmeta} m ON m.post_id = r.post_parent AND m.meta_key = '_payment_method'
					 LEFT JOIN {$wpdb->postmeta} t ON t.post_id = r.post_parent AND t.meta_key = '_payment_method_title'
					 WHERE r.post_type = 'shop_order_refund' AND r.post_date_gmt >= %s AND m.meta_value <> ''
					 LIMIT 200",
					$since
				),
				ARRAY_A
			);
		}
		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'gateway_id' => (string) $row['gateway_id'],
				'title'      => (string) ( $row['title'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Whether the window holds a BOOKED order with no payment method and a
	 * total other than zero.
	 *
	 * Paket 3 (LGP-0228-022, aus LGP-0220-017): Hier fehlte der Status. Die
	 * Block-Kasse von WooCommerce legt bei jedem Kassenbesuch einen Entwurf an
	 * (`checkout-draft`), oft ohne Zahlart und mit Betrag - damit bekam
	 * praktisch jeder neue Shop die Zeile „Ohne Zahlart“, und sie war Pflicht.
	 * A7-2 wollte sie nur, „wenn Geld darin ist“; ein Entwurf bucht nichts.
	 *
	 * @param string $since UTC datetime string, start of the window.
	 */
	private static function has_gateway_less_order( string $since ): bool {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN list is built from OrderStatuses::BOOKABLE, a constant; every value still goes through prepare().
		global $wpdb;
		$status = self::booked_statuses();
		$platz  = implode( ', ', array_fill( 0, count( $status ), '%s' ) );
		if ( self::hpos_active() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- read-only EXISTS probe over the order table; the placeholders are built from a constant list; the transient above is the cache.
			$found = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1
					 FROM {$wpdb->prefix}wc_orders
					 WHERE type = 'shop_order' AND status IN ( {$platz} ) AND date_created_gmt >= %s
					   AND ( payment_method IS NULL OR payment_method = '' )
					   AND total_amount <> 0
					 LIMIT 1",
					...array_merge( $status, array( $since ) )
				)
			);
			return null !== $found;
		}
		// Classic store: the payment method may be an empty meta value or no
		// meta row at all, so the join has to be a LEFT one.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- read-only EXISTS probe over posts and postmeta; the placeholders are built from a constant list; the transient above is the cache.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT 1
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_payment_method'
				 INNER JOIN {$wpdb->postmeta} t ON t.post_id = p.ID AND t.meta_key = '_order_total'
				 WHERE p.post_type = 'shop_order' AND p.post_status IN ( {$platz} ) AND p.post_date_gmt >= %s
				   AND ( m.meta_value IS NULL OR m.meta_value = '' )
				   AND t.meta_value + 0 <> 0
				 LIMIT 1",
				...array_merge( $status, array( $since ) )
			)
		);
		return null !== $found;
		// phpcs:enable
	}

	/**
	 * Distinct tax rates on the order tax lines, split by destination.
	 *
	 * Rates that only ever existed on old orders - deleted from the rate
	 * table since - are exactly the ones the checklist can still demand.
	 *
	 * Befund C1-2: the scan used to read the rate alone, so an Austrian
	 * 20 % became a MANDATORY revenue row. The country comes from the rate
	 * row the tax line points at (`rate_id`), which is where WooCommerce
	 * keeps it. A rate whose row is gone counts as domestic - that is the
	 * conservative side: it stays demandable, exactly as before.
	 *
	 * Paket 3 (LGP-0228-023): Hier stand „Not bounded by date“. Die Abfrage
	 * begann bei `woocommerce_order_items` und filterte `order_item_type` -
	 * eine Spalte ohne Index -, las also jede Position, die der Shop je hatte,
	 * bei jedem ersten Aufruf nach jedem Speichern. Verlangen kann die
	 * Pruefliste aber nur, was in den 24 waehlbaren Monaten bucht. Die Abfrage
	 * beginnt jetzt bei den gebuchten Bestellungen des Fensters und geht ueber
	 * `order_id` (indiziert) zu ihren Steuerpositionen - dazu die Bestellungen,
	 * deren Erstattung im Fenster liegt: Eine Erstattung bucht mit dem Satz
	 * ihrer Bestellung, auch wenn die aelter ist.
	 *
	 * @return array{domestic: array<int, float>, foreign: array<int, float>}
	 */
	private static function scan_rates(): array {
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN list is built from OrderStatuses::BOOKABLE, a constant; every value still goes through prepare().
		global $wpdb;
		$since  = self::window_start();
		$status = self::booked_statuses();
		$platz  = implode( ', ', array_fill( 0, count( $status ), '%s' ) );
		// Order tax items live in the same two tables under both order
		// stores; `rate_percent` has been written since WooCommerce 3.7, and
		// order_itemmeta carries an index on meta_key.
		if ( self::hpos_active() ) {
			$bestellungen = "SELECT o.id FROM {$wpdb->prefix}wc_orders o
				 WHERE o.type = 'shop_order' AND o.status IN ( {$platz} )
				   AND ( o.date_created_gmt >= %s
				         OR o.id IN ( SELECT e.parent_order_id FROM {$wpdb->prefix}wc_orders e
				                      WHERE e.type = 'shop_order_refund' AND e.date_created_gmt >= %s ) )";
		} else {
			$bestellungen = "SELECT p.ID FROM {$wpdb->posts} p
				 WHERE p.post_type = 'shop_order' AND p.post_status IN ( {$platz} )
				   AND ( p.post_date_gmt >= %s
				         OR p.ID IN ( SELECT e.post_parent FROM {$wpdb->posts} e
				                      WHERE e.post_type = 'shop_order_refund' AND e.post_date_gmt >= %s ) )";
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- read-only DISTINCT over the order item tables; the placeholders are built from a constant list; the transient above is the cache.
		$rows     = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT rp.meta_value AS rate, COALESCE( r.tax_rate_country, '' ) AS country
				 FROM {$wpdb->prefix}woocommerce_order_items i
				 INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta rp
				         ON rp.order_item_id = i.order_item_id AND rp.meta_key = 'rate_percent'
				 LEFT JOIN {$wpdb->prefix}woocommerce_order_itemmeta ri
				        ON ri.order_item_id = i.order_item_id AND ri.meta_key = 'rate_id'
				 LEFT JOIN {$wpdb->prefix}woocommerce_tax_rates r ON r.tax_rate_id = ri.meta_value
				 WHERE i.order_id IN ( {$bestellungen} )
				   AND i.order_item_type = 'tax' AND rp.meta_value <> ''
				 LIMIT 400",
				...array_merge( $status, array( $since, $since ) )
			),
			ARRAY_A
		);
		$base     = Prefill::base_country();
		$domestic = array();
		$foreign  = array();
		foreach ( (array) $rows as $row ) {
			// Befund A22b-01: dieselbe Regel wie im Schreiber - der Satz waehlt
			// hier das Erloeskonto, das der Haendler danach eintraegt.
			$rate = (float) ( \Saldofest\Extf\TextRules::round_half_away_from_zero( (float) $row['rate'] * 10000 ) / 10000 );
			if ( $rate <= 0.0 ) {
				continue;
			}
			$country = strtoupper( trim( (string) $row['country'] ) );
			$key     = (string) $rate;
			if ( '' === $country || $country === $base ) {
				$domestic[ $key ] = $rate;
				continue;
			}
			$foreign[ $key ] = $rate;
		}
		// A rate a domestic delivery has used is domestic, even if a foreign
		// one used it too - the mandatory row is then genuinely needed.
		foreach ( array_keys( $domestic ) as $key ) {
			unset( $foreign[ $key ] );
		}
		return array(
			'domestic' => array_values( $domestic ),
			'foreign'  => array_values( $foreign ),
		);
		// phpcs:enable
	}

	/**
	 * Die Status, die buchen, so wie die Bestelltabellen sie speichern
	 * (`wc-processing`), aus derselben Liste wie die Monatsauswahl
	 * (`OrderSnapshots::gebuchte_status()`).
	 *
	 * Durchsicht Paket 3 (17.10.2026): mit den shop-eigenen Status ([806]). Bis hierher nur `OrderStatuses::BOOKABLE` -
	 * eine Zahlart, die nur Bestellungen auf „Versendet“ nutzten, hatte keine Formularzeile, und R2 verlangte ihr Konto.
	 *
	 * @return array<int, string>
	 */
	private static function booked_statuses(): array {
		return array_map( static fn( string $status ): string => 'wc-' . $status, \Saldofest\Export\OrderSnapshots::gebuchte_status() );
	}

	/**
	 * Start of the oldest month the merchant can still export.
	 *
	 * Befund A1-02: this used to be the SYNC window - three full months plus
	 * the current one (4.5) - while the month select offers the last 24
	 * closed months. A gateway used half a year ago, since uninstalled and
	 * never saved, therefore had no form row, and R2 went red on it with no
	 * way to satisfy it. The payment side now reaches at least as far as the
	 * question it has to answer - and since Paket 3 (LGP-0228-023) the rate
	 * scan stops there too instead of reading every tax line ever written.
	 */
	private static function window_start(): string {
		$months = ExportService::selectable_months();
		$last   = end( $months );
		// Z-5: Der Rueckfall stand in UTC, das Fenster daneben in Berlin. Er
		// greift nur, wenn `selectable_months()` leer antwortet (heute nie) -
		// aber eine zweite Uhr in einer Rueckfallzeile ist genau die Sorte
		// Zeile, die spaeter jemand ernst nimmt.
		$oldest = is_string( $last ) && '' !== $last
			? $last
			: ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )->format( 'Y-m' );
		return ( new \DateTimeImmutable( $oldest . '-01 00:00:00', new \DateTimeZone( 'Europe/Berlin' ) ) )
			->setTimezone( new \DateTimeZone( 'UTC' ) )
			->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Whether WooCommerce stores orders in its own tables (HPOS).
	 */
	private static function hpos_active(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}
}
