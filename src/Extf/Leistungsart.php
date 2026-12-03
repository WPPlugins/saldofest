<?php
/**
 * Ware oder sonstige Leistung - eine Regel für Rechnung und Buchung (LGP-0295-001).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Bis zum 16.10.2026 kannte nur die Rechnung den Unterschied: Eine Bestellung,
 * die ausschliesslich aus virtuellen oder herunterladbaren Artikeln besteht, ist
 * eine sonstige Leistung (Kategorie AE statt K, DECISIONS [44]). Die Buchung
 * fragte allein nach dem Lieferland - und buchte ein E-Book an ein Unternehmen in
 * Frankreich als innergemeinschaftliche Lieferung, eine Softwarelizenz in die USA
 * als Ausfuhr, ein E-Book an eine Privatkundin im OSS als Warenlieferung.
 *
 * Die Regel steht jetzt hier, einmal, und beide fragen sie:
 * `Invoice\OrderInvoiceData` je Position, `Export\OrderSnapshots` je Bestellung.
 * Zwei Kopien derselben Regel driften - genau so entstand der Befund.
 *
 * Bewusst ohne WordPress bis auf die Klassenfragen in `ist_leistung()` und `vermerken()`.
 *
 * Paket 3 (LGP-7030-001, LGP-7030-008, LGP-7030-011; DECISIONS [824]): Die Leistungsart ist eine Eigenschaft des
 * Verkaufs, nicht des heutigen Produkts. Bis zum 17.10.2026 fragte die Buchung das Produkt in seinem heutigen Zustand -
 * stellte der Händler es nach dem Verkauf auf „herunterladbar“ um, buchte ein neuer Lauf eines alten Monats dieselbe
 * Bestellung auf ein anderes Konto (Kz 21 statt Kz 41), und der gespeicherte Monatsstand merkte die Umstellung nicht.
 * Jetzt hält jede Position beim Anlegen fest, was ihr Produkt war (`VERMERK`); gefragt wird zuerst sie. Nur eine
 * Position von vorher hat keinen Vermerk - dann gilt das Produkt wie bisher, und seine Umstellung zählt als Änderung
 * des Monats (`Monatsstand\Aenderungen`).
 */
final class Leistungsart {

	/** Das Metafeld der Bestellposition: `ja` - beim Verkauf virtuell oder herunterladbar -, sonst `nein`. */
	public const VERMERK = '_saldofest_leistung';

	/**
	 * Ob ein Artikel eine Leistung ist: virtuell oder herunterladbar.
	 *
	 * Ein fehlendes Produkt - gelöscht, oder eine Position ohne Produkt - ist
	 * keine Leistung: Im Zweifel bleibt es Ware, wie bisher auf der Rechnung.
	 *
	 * @param mixed $product Das Produkt der Position (`WC_Order_Item_Product::get_product()`), oder etwas anderes.
	 */
	public static function ist_leistung( $product ): bool {
		return $product instanceof \WC_Product && ( $product->is_virtual() || $product->is_downloadable() );
	}

	/**
	 * Ob ein Artikel eine Leistung vor Ort sein kann: virtuell, aber kein Download (Paket 4, LGP-0232-032, [835]).
	 *
	 * „Virtuell“ heisst in WooCommerce nur „ohne Versand“ - darunter fallen auch Eintrittskarten, Seminarplaetze,
	 * Uebernachtungen. Deren Ort liegt nicht beim Kunden (§ 3a Abs. 3 UStG). Ein Download ist praktisch immer eine
	 * Leistung mit Ort beim Kunden und braucht keinen Hinweis. Gefragt wird das Produkt von heute: Die Antwort entscheidet
	 * keine Buchung, sie nennt nur eine Bestellung zum Pruefen (G45).
	 *
	 * @param mixed $product Das Produkt der Position, oder etwas anderes.
	 */
	public static function vor_ort_moeglich( $product ): bool {
		return $product instanceof \WC_Product && $product->is_virtual() && ! $product->is_downloadable();
	}

	/**
	 * Ob eine Position eine Leistung ist - nach ihrem Vermerk, ohne Vermerk nach ihrem Produkt.
	 *
	 * @param string $vermerk Wert von `VERMERK` an der Position, `''` ohne.
	 * @param mixed  $product Das Produkt der Position - nur gefragt, wenn es keinen Vermerk gibt.
	 */
	public static function der_position( string $vermerk, $product ): bool {
		if ( 'ja' === $vermerk || 'nein' === $vermerk ) {
			return 'ja' === $vermerk;
		}
		return self::ist_leistung( $product );
	}

	/**
	 * Hält an einer neuen Bestellposition fest, ob ihr Produkt beim Verkauf eine Leistung war (Haken
	 * `woocommerce_before_order_item_object_save`, `Monatsstand\Aenderungen::register()`).
	 *
	 * Nur beim Anlegen - eine Position von vorher bekommt ihren Vermerk nicht nachträglich aus dem Produkt von heute.
	 * Gespeichert wird er mit der Position selbst, in derselben Speicherung.
	 *
	 * @param mixed $item Die Position, die gleich gespeichert wird.
	 */
	public static function vermerken( $item ): void {
		if ( ! $item instanceof \WC_Order_Item_Product || 0 !== (int) $item->get_id() || '' !== (string) $item->get_meta( self::VERMERK ) ) {
			return;
		}
		$item->add_meta_data( self::VERMERK, self::ist_leistung( $item->get_product() ) ? 'ja' : 'nein', true );
	}

	/**
	 * Ob eine Bestellung nur aus Leistungen besteht.
	 *
	 * Mindestens ein Artikel, und jeder ist eine Leistung. Ein gemischter
	 * Warenkorb - das Buch und sein E-Book - ist Ware; eine Bestellung ohne
	 * Artikel ebenso. Versand und Gebühren zählen nicht mit: Sie teilen die
	 * Leistungsart der Artikel, mit denen sie kommen.
	 *
	 * @param array<int, bool> $je_artikel Je Artikel, ob er eine Leistung ist.
	 */
	public static function nur_leistungen( array $je_artikel ): bool {
		if ( array() === $je_artikel ) {
			return false;
		}
		foreach ( $je_artikel as $leistung ) {
			if ( true !== $leistung ) {
				return false;
			}
		}
		return true;
	}
}
