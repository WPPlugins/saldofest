<?php
/**
 * Die Markierung „Gutschein (Saldofest)“ am Produkt (Paket 3, DECISIONS [801]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Extf\Gutschein;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Ob ein Geschenkgutschein im ganzen Sortiment einlösbar ist, steht in keinem
 * Feld von WooCommerce - es steht in den Bedingungen des Händlers. Saldofest
 * fragt deshalb am Produkt: kein Gutschein, Mehrzweck-Gutschein (der Verkauf
 * ist kein Umsatz) oder Einzweck-Gutschein (der Verkauf ist Umsatz). Die
 * Auswahl steht im Reiter „Allgemein“ des Produkts und wird über WooCommerces
 * eigenes Speichern abgelegt (`woocommerce_admin_process_product_object`):
 * Dort hat WooCommerce Berechtigung und Nonce schon geprüft, und das Produkt
 * wird mit allen anderen Feldern in einem Zug gespeichert.
 *
 * Was die Markierung bewirkt, entscheidet `Extf\Gutschein` - sie geht jeder
 * Erkennung über eine Gutschein-Erweiterung vor.
 */
final class GutscheinFeld {

	/** Der Name des Formularfelds - derselbe wie das Metafeld, wie WooCommerce es bei seinen eigenen hält. */
	private const FELD = Gutschein::MARKIERUNG;

	/**
	 * Hängt Feld und Speichern an WooCommerce.
	 */
	public static function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'zeigen' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'speichern' ) );
	}

	/**
	 * Die drei Antworten, mit dem, was jede bedeutet.
	 *
	 * @return array<string, string>
	 */
	public static function optionen(): array {
		return array(
			''                   => __( 'kein Gutschein', 'saldofest' ),
			Gutschein::MEHRZWECK => __( 'Mehrzweck-Gutschein (im ganzen Sortiment einlösbar – beim Verkauf kein Umsatz)', 'saldofest' ),
			Gutschein::EINZWECK  => __( 'Einzweck-Gutschein (Ort und Steuersatz stehen beim Verkauf fest – Umsatz beim Verkauf)', 'saldofest' ),
		);
	}

	/**
	 * Das Auswahlfeld im Reiter „Allgemein“.
	 *
	 * `woocommerce_wp_select()` schreibt Beschriftung, Werte und Hilfetext selbst maskiert.
	 */
	public static function zeigen(): void {
		Typografie::drucken( static fn() => self::zeigen_inhalt() );
	}

	/**
	 * What `zeigen()` prints; it binds the output (`Typografie::drucken()`).
	 */
	private static function zeigen_inhalt(): void {
		global $product_object;
		$wert = $product_object instanceof \WC_Product ? (string) $product_object->get_meta( self::FELD ) : '';
		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'          => self::FELD,
				'label'       => __( 'Gutschein (Saldofest)', 'saldofest' ),
				'options'     => self::optionen(),
				'value'       => isset( self::optionen()[ $wert ] ) ? $wert : '',
				'desc_tip'    => true,
				'description' => __( 'Ein Gutschein, der im ganzen Sortiment einlösbar ist, ist ein Mehrzweck-Gutschein: Sein Verkauf ist kein Umsatz; im Buchungsstapel steht er auf dem Gutscheinkonto. Legen Sie ihn mit dem Steuerstatus „Keine“ an. Nur wenn beim Verkauf schon feststeht, wofür er eingelöst wird und zu welchem Steuersatz, ist er ein Einzweck-Gutschein. Im Zweifel fragen Sie Ihre Kanzlei.', 'saldofest' ),
			)
		);
		echo '</div>';
	}

	/**
	 * Legt die Auswahl am Produkt ab - oder entfernt sie, wenn „kein Gutschein“ gewählt ist.
	 *
	 * @param \WC_Product $product Das Produkt, das WooCommerce gleich speichert.
	 */
	public static function speichern( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		// WooCommerce prueft Marke und Recht, bevor es diesen Haken ruft; geprueft wird beides hier noch einmal, bevor ein
		// Feld gelesen wird.
		if ( ! isset( $_POST['woocommerce_meta_nonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' ) || ! current_user_can( \Saldofest\Plugin::CAPABILITY_PRODUCTS ) ) {
			return;
		}
		if ( ! isset( $_POST[ self::FELD ] ) ) {
			return;
		}
		$wert = sanitize_key( wp_unslash( $_POST[ self::FELD ] ) );
		if ( self::anwenden( $product, $wert ) ) {
			// Die Art des Gutscheins wird am Produkt gelesen: Jede Bestellung, die es verkauft, rechnet neu - sonst hielte
			// R22 einen Monat weiter an, den der Haendler gerade geloest hat.
			\Saldofest\Monatsstand\Aenderungen::bei_produkt( (int) $product->get_id() );
		}
	}

	/**
	 * Die Regel des Speicherns, ohne Formular: nur eine der beiden Arten bleibt stehen.
	 *
	 * @param \WC_Product $product Das Produkt.
	 * @param string      $wert    Der gewählte Wert.
	 * @return bool Ob sich die Markierung geändert hat.
	 */
	public static function anwenden( \WC_Product $product, string $wert ): bool {
		$vorher = (string) $product->get_meta( self::FELD );
		if ( Gutschein::MEHRZWECK === $wert || Gutschein::EINZWECK === $wert ) {
			$product->update_meta_data( self::FELD, $wert );
			return $vorher !== $wert;
		}
		$product->delete_meta_data( self::FELD );
		return '' !== $vorher;
	}
}
