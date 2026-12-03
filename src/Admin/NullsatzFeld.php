<?php
/**
 * Wofuer ein Nullsatz im Inland steht - je Steuerklasse eine Einstellung (Paket 4, LGP-6007-032, LGP-0302-001, [833]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce kennt einen Steuersatz von 0 %, aber nicht den Grund. Die Rechnung braucht ihn: Ein echter Nullsatz
 * (§ 12 Abs. 3 UStG, Photovoltaik) ist Kategorie Z ohne Grund, eine Steuerbefreiung nach § 4 UStG ist E MIT dem
 * Hinweis auf die Befreiung (§ 14 Abs. 4 Satz 1 Nr. 8 UStG), die Steuerschuld des Empfaengers im Inland (§ 13b UStG) ist
 * AE mit dem Satz „Steuerschuldnerschaft des Leistungsempfängers“ (§ 14a Abs. 5 UStG). Bis Paket 4 wurde jeder
 * inlaendische Nullsatz Z, und die Rechnung einer Heilpraktikerin trug keinen Befreiungshinweis.
 *
 * Nach dem Produktgrundsatz ([728]): eine Einstellung des Haendlers mit gekennzeichnetem Vorschlag. Vorgeschlagen wird
 * der echte Nullsatz - die Behandlung, die der Shop bisher hatte. Differenzbesteuerung (§ 25a) braucht keine Einstellung:
 * Sie haengt am Artikel (Germanized), nicht an der Steuerklasse, und die Rechnung liest sie dort.
 */
final class NullsatzFeld {

	/** Die Lagen und ihre Bezeichnung. */
	public const LAGEN = array( 'z', 'befreit', '13b' );

	/**
	 * Der Schluessel der Standard-Steuerklasse im Formular (Paket 4, Durchsicht, [836]).
	 *
	 * WooCommerce fuehrt sie als leeren Slug. Im Feldnamen wurde daraus `inv_nullsatz[][lage]` - PHP liest `[]` als
	 * „naechste Zahl“, Lage und Grund landeten unter 0 und 1, und die Einstellung der Standardklasse liess sich nie
	 * speichern. Gespeichert wird weiter unter dem leeren Slug, den die Rechnung liest (`OrderInvoiceData::lage()`).
	 */
	public const STANDARD = 'standard';

	/**
	 * Der Schluessel einer Steuerklasse im Formular - und in Feldnamen und Kennungen.
	 *
	 * @param string $slug Slug der Steuerklasse, '' fuer Standard.
	 */
	public static function formularschluessel( string $slug ): string {
		return '' === $slug ? self::STANDARD : $slug;
	}

	/**
	 * Die Steuerklassen des Shops, die einen Satz von 0 % fuehren: Slug => Name.
	 *
	 * @return array<string, string>
	 */
	public static function klassen(): array {
		if ( ! class_exists( '\WC_Tax' ) ) {
			return array();
		}
		$klassen = array( '' => __( 'Standard', 'saldofest' ) );
		foreach ( (array) \WC_Tax::get_tax_classes() as $name ) {
			$klassen[ sanitize_title( (string) $name ) ] = (string) $name;
		}
		$aus = array();
		foreach ( $klassen as $slug => $name ) {
			foreach ( (array) \WC_Tax::get_rates_for_tax_class( $slug ) as $satz ) {
				if ( 0.0 === (float) ( $satz->tax_rate ?? 1 ) ) {
					$aus[ $slug ] = $name;
					break;
				}
			}
		}
		return $aus;
	}

	/**
	 * Das Feld im Formular „Einstellungen zur E-Rechnung“.
	 *
	 * @param array<string, mixed>  $gespeichert `InvoiceSettings::all()['format']['nullsatz']`.
	 * @param array<string, mixed>  $werte       Werte eines abgewiesenen Formulars (FormState), oder leer.
	 * @param array<string, string> $fehler      Befunde je Feld.
	 */
	public static function render( array $gespeichert, array $werte, array $fehler ): void {
		$klassen = self::klassen();
		echo '<tr><th scope="row">' . esc_html__( 'Positionen mit 0 % Umsatzsteuer im Inland', 'saldofest' ) . '</th><td>';
		if ( array() === $klassen ) {
			echo '<p class="description">' . esc_html__( 'Ihr Shop führt keinen Steuersatz von 0 %. Hier ist nichts einzustellen.', 'saldofest' ) . '</p></td></tr>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'WooCommerce kennt den Satz, aber nicht den Grund – die Rechnung braucht ihn. Wählen Sie je Steuerklasse, wofür ihr Nullsatz steht. Differenzbesteuerte Artikel (Germanized) erkennt Saldofest selbst.', 'saldofest' ) . '</p>';
		foreach ( array_keys( $klassen ) as $slug ) {
			$slug  = (string) $slug;
			$name  = self::formularschluessel( $slug );
			$id    = 'sf-inv-nullsatz-' . $name;
			$lage  = (string) ( $werte['nullsatz'][ $slug ]['lage'] ?? $gespeichert[ $slug ]['lage'] ?? 'z' );
			$grund = (string) ( $werte['nullsatz'][ $slug ]['grund'] ?? $gespeichert[ $slug ]['grund'] ?? '' );
			$feld  = 'inv_nullsatz_' . $name;
			echo '<fieldset style="margin:0 0 12px"><legend><strong>' . esc_html( $klassen[ $slug ] ) . '</strong></legend>';
			foreach ( array(
				'z'       => __( 'Echter Nullsatz (§ 12 Abs. 3 UStG, z. B. Photovoltaik) – Vorschlag', 'saldofest' ),
				'befreit' => __( 'Steuerbefreiung (z. B. § 4 Nr. 14 UStG Heilbehandlung) – die Rechnung nennt den Grund', 'saldofest' ),
				'13b'     => __( 'Steuerschuldnerschaft des Leistungsempfängers im Inland (§ 13b UStG)', 'saldofest' ),
			) as $wert => $text ) {
				echo '<p style="margin:2px 0"><label><input type="radio" name="inv_nullsatz[' . esc_attr( $name ) . '][lage]" value="' . esc_attr( $wert ) . '"' . checked( $lage, $wert, false ) . ' /> ' . esc_html( $text ) . '</label></p>';
			}
			echo '<p style="margin:4px 0 0"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Grund der Befreiung, wie er auf der Rechnung steht', 'saldofest' ) . '</label><br />';
			echo '<input type="text" id="' . esc_attr( $id ) . '" name="inv_nullsatz[' . esc_attr( $name ) . '][grund]" class="regular-text" value="' . esc_attr( $grund ) . '" placeholder="' . esc_attr__( 'Steuerfrei nach § 4 Nr. 14 UStG', 'saldofest' ) . '"';
			FormRender::attrs_drucken( $fehler, $feld, $id );
			echo ' />';
			FormRender::message( $fehler, $feld, $id );
			echo '</p></fieldset>';
		}
		echo '</td></tr>';
	}

	/**
	 * Die Eingabe lesen und pruefen.
	 *
	 * @param array<string, mixed> $post `$_POST`, schon entschaerft (wp_unslash).
	 * @return array{0: array<string, array{lage: string, grund: string}>, 1: array<string, string>} Werte und Befunde je Feld.
	 */
	public static function lesen( array $post ): array {
		$werte  = array();
		$fehler = array();
		foreach ( (array) ( $post['inv_nullsatz'] ?? array() ) as $schluessel => $eintrag ) {
			$slug  = self::STANDARD === (string) $schluessel ? '' : sanitize_title( (string) $schluessel );
			$lage  = sanitize_key( (string) ( $eintrag['lage'] ?? 'z' ) );
			$grund = sanitize_text_field( (string) ( $eintrag['grund'] ?? '' ) );
			$lage  = in_array( $lage, self::LAGEN, true ) ? $lage : 'z';
			if ( 'befreit' === $lage && '' === trim( $grund ) ) {
				$fehler[ 'inv_nullsatz_' . self::formularschluessel( $slug ) ] = __( 'Eine Steuerbefreiung braucht ihren Grund auf der Rechnung (§ 14 Abs. 4 Satz 1 Nr. 8 UStG), etwa „Steuerfrei nach § 4 Nr. 14 UStG“.', 'saldofest' );
			}
			$werte[ $slug ] = array(
				'lage'  => $lage,
				'grund' => $grund,
			);
		}
		return array( $werte, $fehler );
	}
}
