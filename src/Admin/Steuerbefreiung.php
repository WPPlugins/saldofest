<?php
/**
 * Das Kennzeichen „steuerfreie innergemeinschaftliche Lieferung“ an der Bestellung (Paket 3, LGP-5151-008, [805]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Extf\EuCountries;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * R18 verlangte seit jeher „Setzen Sie in der Bestellung die Steuerbefreiung“ - und weder WooCommerce noch Saldofest
 * boten dafuer im Bestellbildschirm ein Bedienelement. Der einzige Weg war der Kasten „Benutzerdefinierte Felder“: von
 * Hand den Schluessel `is_vat_exempt` mit dem Wert `yes` anlegen, unter HPOS und bei ausgeblendetem Kasten nicht einmal
 * das. R8 und R23 brauchen den umgekehrten Weg - das Kennzeichen entfernen.
 *
 * Gesetzt wird WooCommerces EIGENES Feld (`is_vat_exempt`, das der Checkout schreibt und `WC_Order::calculate_taxes()`
 * liest), kein zweites daneben: Sonst wuessten Buchung und Rechnung von verschiedenen Dingen. Der Kasten steht nur an
 * Bestellungen ins EU-Ausland - oder wenn das Kennzeichen schon steht, damit es sich entfernen laesst. Jede Aenderung
 * steht als Notiz an der Bestellung und im Ereignisprotokoll, mit dem Benutzer, der sie gemacht hat.
 *
 * Gespeichert ueber `woocommerce_process_shop_order_meta`: Dort hat WooCommerce Berechtigung und Nonce des
 * Bestellbildschirms schon geprueft, in beiden Speicherarten.
 */
final class Steuerbefreiung {

	/** Das Feld des Formulars. */
	private const FELD = 'saldofest_is_vat_exempt';

	/** Die Marke, dass der Kasten gezeigt wurde - ohne sie heisst ein fehlender Haken nichts. */
	private const GEZEIGT = 'saldofest_is_vat_exempt_shown';

	/**
	 * Hängt Kasten und Speichern an WooCommerce.
	 */
	public static function register(): void {
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( self::class, 'zeigen' ) );
		add_action( 'woocommerce_process_shop_order_meta', array( self::class, 'speichern' ) );
	}

	/**
	 * Ob der Kasten an dieser Bestellung steht: ins EU-Ausland, oder mit Kennzeichen.
	 *
	 * @param string $steuergebiet Steuergebiet der Bestellung (`EuCountries::gebiet()`).
	 * @param bool   $befreit      Ob das Kennzeichen steht.
	 */
	public static function zeigt( string $steuergebiet, bool $befreit ): bool {
		return $befreit || EuCountries::is_eu_foreign( $steuergebiet );
	}

	/**
	 * Der Kasten unter der Rechnungsanschrift.
	 *
	 * @param mixed $order Die Bestellung.
	 */
	public static function zeigen( $order ): void {
		Typografie::drucken( static fn() => self::zeigen_inhalt( $order ) );
	}

	/**
	 * What `zeigen()` prints; it binds the output (`Typografie::drucken()`).
	 *
	 * @param mixed $order Die Bestellung.
	 */
	private static function zeigen_inhalt( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$befreit = 'yes' === $order->get_meta( 'is_vat_exempt' );
		if ( ! self::zeigt( self::gebiet( $order ), $befreit ) ) {
			return;
		}
		echo '<div class="form-field form-field-wide">';
		echo '<input type="hidden" name="' . esc_attr( self::GEZEIGT ) . '" value="1" />';
		echo '<label for="sf-is-vat-exempt"><input type="checkbox" id="sf-is-vat-exempt" name="' . esc_attr( self::FELD ) . '" value="1"' . checked( $befreit, true, false ) . ' /> ';
		echo esc_html__( 'Steuerfreie innergemeinschaftliche Lieferung', 'saldofest' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Saldofest: Setzen Sie den Haken nur, wenn der Kunde ein Unternehmen im EU-Ausland mit gültiger Umsatzsteuer-Identifikationsnummer ist und die Bestellung ohne Steuer berechnet wurde. Der Buchungsstapel führt sie dann als steuerfreie Lieferung für die Zusammenfassende Meldung. Als Kleinunternehmer setzen Sie ihn nie. Es ist das Kennzeichen „is_vat_exempt“ von WooCommerce.', 'saldofest' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Legt das Kennzeichen ab, wenn es sich geändert hat - mit Notiz und Protokoll.
	 *
	 * @param int|string $order_id Kennung der Bestellung.
	 */
	public static function speichern( $order_id ): void {
		// WooCommerce prueft Marke und Recht, bevor es diesen Haken ruft; geprueft wird beides hier noch einmal, bevor ein
		// Feld gelesen wird.
		if ( ! isset( $_POST['woocommerce_meta_nonce'] ) || false === wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' ) || ! current_user_can( \Saldofest\Plugin::CAPABILITY_ORDERS ) ) {
			return;
		}
		if ( ! isset( $_POST[ self::GEZEIGT ] ) ) {
			return;
		}
		$neu   = isset( $_POST[ self::FELD ] );
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! self::anwenden( $order, $neu ) ) {
			return;
		}
		$benutzer = wp_get_current_user();
		$name     = '' !== (string) $benutzer->display_name ? (string) $benutzer->display_name : (string) $benutzer->ID;
		$notiz    = $neu
			/* translators: %s: display name of the user */
			? __( 'Saldofest: als steuerfreie innergemeinschaftliche Lieferung gekennzeichnet (von %s).', 'saldofest' )
			/* translators: %s: display name of the user */
			: __( 'Saldofest: Kennzeichen „steuerfreie innergemeinschaftliche Lieferung“ entfernt (von %s).', 'saldofest' );
		$order->add_order_note( Typografie::text( sprintf( $notiz, $name ) ) );
		\Saldofest\Log::info(
			'steuerbefreiung_geaendert',
			'is_vat_exempt changed on the order screen.',
			array(
				'order_id' => (int) $order->get_id(),
				'user_id'  => (int) $benutzer->ID,
				'vorher'   => $neu ? 'no' : 'yes',
				'nachher'  => $neu ? 'yes' : 'no',
			)
		);
		$order->save();
	}

	/**
	 * Die Regel des Speicherns, ohne Formular.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 * @param bool      $neu   Ob das Kennzeichen stehen soll.
	 * @return bool Ob es sich geändert hat.
	 */
	public static function anwenden( \WC_Order $order, bool $neu ): bool {
		$vorher = 'yes' === $order->get_meta( 'is_vat_exempt' );
		if ( $vorher === $neu ) {
			return false;
		}
		$order->update_meta_data( 'is_vat_exempt', $neu ? 'yes' : 'no' );
		return true;
	}

	/**
	 * Das Steuergebiet der Bestellung - dieselbe Regel wie die Momentaufnahme.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function gebiet( \WC_Order $order ): string {
		return EuCountries::destination(
			array(
				'shipping_country'  => (string) $order->get_shipping_country(),
				'shipping_postcode' => (string) $order->get_shipping_postcode(),
				'shipping_state'    => (string) $order->get_shipping_state(),
				'shipping_city'     => (string) $order->get_shipping_city(),
				'billing_country'   => (string) $order->get_billing_country(),
				'billing_postcode'  => (string) $order->get_billing_postcode(),
				'billing_state'     => (string) $order->get_billing_state(),
				'billing_city'      => (string) $order->get_billing_city(),
			)
		);
	}
}
