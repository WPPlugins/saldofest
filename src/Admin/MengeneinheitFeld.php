<?php
/**
 * Das Feld „Mengeneinheit auf der Rechnung“ am Produkt (Paket 4, LGP-1008-011).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Invoice\Mengeneinheit;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Wer Stoff je Meter oder Kaffee je Kilogramm verkauft, sagt hier, in welcher Einheit die Menge zählt. Die Rechnung
 * schreibt sie dann ins XML (BT-130) und hinter die Menge auf dem Blatt; ohne Auswahl bleibt es „Stück“.
 *
 * Gebaut wie `GutscheinFeld`: im Reiter „Allgemein“, gespeichert über WooCommerces eigenes Speichern
 * (`woocommerce_admin_process_product_object`), wo Berechtigung und Nonce schon geprüft sind. Varianten erben die
 * Einheit ihres Elternprodukts (`Mengeneinheit::der_position()`).
 */
final class MengeneinheitFeld {

	/** Der Name des Formularfelds - derselbe wie das Metafeld. */
	private const FELD = Mengeneinheit::META;

	/**
	 * Hängt Feld und Speichern an WooCommerce.
	 */
	public static function register(): void {
		add_action( 'woocommerce_product_options_general_product_data', array( self::class, 'zeigen' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'speichern' ) );
	}

	/**
	 * Die Auswahl, in der Reihenfolge von `Mengeneinheit::EINHEITEN`.
	 *
	 * @return array<string, string>
	 */
	public static function optionen(): array {
		return array(
			''    => __( 'Stück (ohne Angabe)', 'saldofest' ),
			'KGM' => __( 'Kilogramm (kg)', 'saldofest' ),
			'GRM' => __( 'Gramm (g)', 'saldofest' ),
			'LTR' => __( 'Liter (l)', 'saldofest' ),
			'MLT' => __( 'Milliliter (ml)', 'saldofest' ),
			'MTR' => __( 'Meter (m)', 'saldofest' ),
			'CMT' => __( 'Zentimeter (cm)', 'saldofest' ),
			'MTK' => __( 'Quadratmeter (m²)', 'saldofest' ),
			'MTQ' => __( 'Kubikmeter (m³)', 'saldofest' ),
			'HUR' => __( 'Stunde (Std.)', 'saldofest' ),
			'DAY' => __( 'Tag (Tg.)', 'saldofest' ),
			'MON' => __( 'Monat (Mon.)', 'saldofest' ),
			'PR'  => __( 'Paar', 'saldofest' ),
			'SET' => __( 'Satz', 'saldofest' ),
			'LS'  => __( 'Pauschale (psch.)', 'saldofest' ),
		);
	}

	/**
	 * Das Auswahlfeld im Reiter „Allgemein“ - nur, wenn Saldofest Rechnungen schreibt.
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
		if ( ! \Saldofest\Invoice\InvoiceSettings::active() ) {
			return;
		}
		global $product_object;
		$wert = $product_object instanceof \WC_Product ? (string) $product_object->get_meta( self::FELD ) : '';
		echo '<div class="options_group">';
		woocommerce_wp_select(
			array(
				'id'          => self::FELD,
				'label'       => __( 'Mengeneinheit auf der Rechnung', 'saldofest' ),
				'options'     => self::optionen(),
				'value'       => isset( self::optionen()[ $wert ] ) ? $wert : '',
				'desc_tip'    => true,
				'description' => __( 'Verkaufen Sie dieses Produkt je Meter, Kilogramm oder Liter, wählen Sie die Einheit: Die Rechnung nennt dann „2,5 m“ statt „2,5 Stück“ – auch in den Daten der E-Rechnung. Varianten übernehmen die Einheit dieses Produkts.', 'saldofest' ),
			)
		);
		echo '</div>';
	}

	/**
	 * Legt die Auswahl am Produkt ab - oder entfernt sie bei „Stück“.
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
		$wert = sanitize_text_field( wp_unslash( $_POST[ self::FELD ] ) );
		self::anwenden( $product, $wert );
	}

	/**
	 * Die Regel des Speicherns, ohne Formular: nur ein Code der Liste außer C62 bleibt stehen.
	 *
	 * @param \WC_Product $product Das Produkt.
	 * @param string      $wert    Der gewählte Wert.
	 * @return bool Ob sich die Einheit geändert hat.
	 */
	public static function anwenden( \WC_Product $product, string $wert ): bool {
		$vorher = (string) $product->get_meta( self::FELD );
		$code   = Mengeneinheit::gueltig( $wert );
		if ( Mengeneinheit::STUECK !== $code ) {
			$product->update_meta_data( self::FELD, $code );
			return $vorher !== $code;
		}
		$product->delete_meta_data( self::FELD );
		return '' !== $vorher;
	}
}
