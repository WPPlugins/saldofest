<?php
/**
 * Ob eine Erstattung ueber den Zahlungsdienst lief - festgehalten, wo WooCommerce es verliert (LGP-7040-001).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce setzt `refunded_payment` erst NACH dem ersten Speichern einer Erstattung: `wc_create_refund()` speichert
 * sie, erstattet beim Zahlungsdienst, setzt das Kennzeichen und speichert noch einmal. Mit HPOS schreibt WooCommerce 8.2
 * beim zweiten Speichern nur die Bestellzeile und die freien Metadaten - die Eigenschaften einer Erstattung schreibt
 * `OrdersTableRefundDataStore` nur beim Anlegen (in 8.2.2 ruft `update()` nur `persist_updates()`). Das Kennzeichen geht
 * verloren, und G32 nannte in dieser Fassung JEDE Erstattung „manuell“. Gefunden in der Matrix-Spur floor (WordPress
 * 6.5, WooCommerce 8.2.2, HPOS an) am 18.10.2026; WooCommerce 11.1 speichert es.
 *
 * Saldofest haelt das Kennzeichen im Augenblick des Speicherns als eigene Angabe fest - freie Metadaten speichert
 * WooCommerce in jeder Fassung. Gelesen wird beides: das Kennzeichen von WooCommerce oder die eigene Angabe. Erstattungen
 * von vor diesem Haken bleiben, wie WooCommerce sie gespeichert hat.
 */
final class Erstattungsweg {

	/** Der Metaschluessel an der Erstattung. */
	public const META = '_saldofest_ueber_zahlungsdienst';

	/** Haengt sich an das Speichern jeder Erstattung. */
	public static function register(): void {
		add_action( 'woocommerce_before_order_refund_object_save', array( self::class, 'merke' ) );
	}

	/**
	 * Haelt fest, dass die Erstattung ueber den Zahlungsdienst lief, solange WooCommerce es noch im Speicher hat.
	 *
	 * @param mixed $refund Die Erstattung, die gleich gespeichert wird.
	 */
	public static function merke( $refund ): void {
		if ( $refund instanceof \WC_Order_Refund && true === $refund->get_refunded_payment( 'edit' ) && 'yes' !== $refund->get_meta( self::META ) ) {
			$refund->update_meta_data( self::META, 'yes' );
		}
	}

	/**
	 * Lief die Erstattung ueber den Zahlungsdienst?
	 *
	 * @param \WC_Order_Refund $refund Die Erstattung.
	 */
	public static function ueber_zahlungsdienst( \WC_Order_Refund $refund ): bool {
		return true === $refund->get_refunded_payment() || 'yes' === $refund->get_meta( self::META );
	}
}
