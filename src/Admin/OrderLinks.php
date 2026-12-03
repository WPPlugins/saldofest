<?php
/**
 * Links into the WooCommerce order screens.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The edit URL of an order and the order list, whichever storage WooCommerce
 * uses.
 *
 * With HPOS - the default for new shops since WooCommerce 8.2 - orders are
 * no longer posts, so a hand-built `post.php?post={id}&action=edit` or
 * `edit.php?post_type=shop_order` lands on an error page or an empty list.
 * Every link into the order screens is built here.
 */
final class OrderLinks {

	/**
	 * Edit URL of an order id, or null for an id that cannot be an order
	 * (<= 0) and, where WooCommerce can be asked, for an order that is gone.
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public static function edit_url( int $order_id ): ?string {
		if ( $order_id <= 0 ) {
			return null;
		}
		// WooCommerce >= 7.8 answers this correctly for both storages; the
		// plugin requires 8.2 (SALDOFEST_MIN_WC).
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& method_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil', 'get_order_admin_edit_url' ) ) {
			return \Automattic\WooCommerce\Utilities\OrderUtil::get_order_admin_edit_url( $order_id );
		}
		if ( function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof \WC_Order ) {
				return $order->get_edit_order_url();
			}
			return null;
		}
		return admin_url( 'post.php?post=' . $order_id . '&action=edit' );
	}

	/**
	 * The same way relative to wp-admin - for the checklist of a month state,
	 * which must not depend on who asks (`Verweis`).
	 *
	 * @param int $order_id WooCommerce order id.
	 */
	public static function edit_path( int $order_id ): ?string {
		$url = self::edit_url( $order_id );
		return null === $url ? null : Verweis::relativ( $url );
	}

	/**
	 * The order list of the shop - in the storage this shop really uses, and
	 * opened on the month the checklist judges.
	 *
	 * Four yellow checklist findings ask for a look in WooCommerce (open
	 * orders, orders in an unbooked status, orders without a date of their
	 * own, orders marked tax-exempt that carry tax). The checklist judges a
	 * closed month, often an older one; without the month, a shop with two
	 * thousand orders a month found them on page five to a hundred of a list
	 * that starts with today. Both storages read `m=YYYYMM` - the HPOS list
	 * (`ListTable::set_date_args()`, by creation date) and `edit.php` (the
	 * WordPress month filter). WooCommerce cuts the month in the time zone of
	 * the site, Saldofest in Europe/Berlin; on a site set to UTC an order from
	 * the first hours of a month can appear in the neighbouring one.
	 *
	 * The STATUS is not filtered, on purpose: the list knows one status view
	 * at a time, and the findings mean three statuses, or any number from
	 * other plugins. A filter that shows two of three cases would be worse
	 * than none - the merchant would count and not find the number of the
	 * sentence. With `$suche` (one order number) the list searches for it.
	 *
	 * Relative to wp-admin: the checklist belongs to the month state, and the
	 * page puts the address in front when it shows it (`Verweis::absolut()`).
	 *
	 * @param string|null $period YYYY-MM of the month, or null for the whole list.
	 * @param string      $suche  An order number to search for, or ''.
	 */
	public static function list_path( ?string $period = null, string $suche = '' ): string {
		if ( class_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil' )
			&& method_exists( '\\Automattic\\WooCommerce\\Utilities\\OrderUtil', 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$pfad = 'admin.php?page=wc-orders';
		} else {
			$pfad = 'edit.php?post_type=shop_order';
		}
		if ( null !== $period && 1 === preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $period, $teile ) ) {
			$pfad .= '&m=' . $teile[1] . $teile[2];
		}
		if ( '' !== trim( $suche ) ) {
			$pfad .= '&s=' . rawurlencode( trim( $suche ) );
		}
		return $pfad;
	}
}
