<?php
/**
 * How a form of the plugin shows its findings, and the two small behaviours its forms share.
 *
 * One place decides how a rejected field looks, so the wizard, the settings form and the invoice assistant
 * cannot drift apart.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Summary banner, per-field message and the accessibility attributes that tie the two together.
 */
final class FormRender {

	/**
	 * The guard against a second click on a form that does real work.
	 *
	 * Prints a marker inside the form; the plugin's admin script finds the form from it, disables the button that
	 * was pressed and relabels it while the request runs. The pressed button's name and value travel in a hidden
	 * field, because a disabled button is not submitted. Without JavaScript the form works as before.
	 *
	 * @param string $busy_label Button label while the request runs.
	 * @param string $nur        Name of the one button the guard applies to, when the form has another button
	 *                           that does not create anything; empty: every button.
	 */
	public static function submit_guard( string $busy_label, string $nur = '' ): void {
		AdminPage::skript_anfordern();
		echo '<span hidden data-sf-sperre="' . esc_attr( $busy_label ) . '"' . ( '' !== $nur ? ' data-sf-nur="' . esc_attr( $nur ) . '"' : '' ) . '></span>';
	}

	/**
	 * The confirmation a consequential form asks for before it is sent.
	 *
	 * The box with its checkbox stands in the form and the server refuses the request without the tick, so the
	 * question works without JavaScript. With it, the box stays hidden until the merchant presses the button and
	 * then opens instead of sending. Printed inside the form, like the guard above.
	 *
	 * @param string $box_id   Id of the confirmation box.
	 * @param string $haken_id Id of the checkbox in it.
	 */
	public static function confirm_guard( string $box_id, string $haken_id ): void {
		AdminPage::skript_anfordern();
		echo '<span hidden data-sf-bestaetigung="' . esc_attr( $box_id ) . '" data-sf-haken="' . esc_attr( $haken_id ) . '"></span>';
	}

	/**
	 * Attributes of a confirmation box that matters only when a field leaves its stored value. The admin script
	 * shows the box while the field named `$feld` differs from `$gespeichert` (and, with `$nur_bei`, only while it
	 * has that value); without JavaScript the box stays open. Printed inside the opening tag of the box, each value
	 * escaped where it is printed.
	 *
	 * @param string $feld        Name attribute of the field.
	 * @param string $gespeichert The stored value ('1'/'0' for a checkbox).
	 * @param string $nur_bei     Show only for this new value; empty: for any other value.
	 */
	public static function zeige_wenn_drucken( string $feld, string $gespeichert, string $nur_bei = '' ): void {
		AdminPage::skript_anfordern();
		echo ' data-sf-feld="' . esc_attr( $feld ) . '" data-sf-gespeichert="' . esc_attr( $gespeichert ) . '"';
		if ( '' !== $nur_bei ) {
			echo ' data-sf-zeige-bei="' . esc_attr( $nur_bei ) . '"';
		}
	}

	/**
	 * The banner above a rejected form.
	 *
	 * @param array<string, string> $errors   Field key => message.
	 * @param bool                  $restored Whether the draft came back.
	 * @param bool                  $invalid  Whether this render follows a rejection.
	 */
	public static function summary( array $errors, bool $restored, bool $invalid ): void {
		if ( ! $invalid ) {
			return;
		}
		if ( ! $restored ) {
			// The draft expired or the object cache was flushed. Say so -
			// silently showing the stored values as if they were the input
			// would be the same lie the finding is about.
			echo '<div class="notice notice-error inline" role="alert"><p>';
			echo esc_html__( 'Ihre Eingaben konnten nicht wiederhergestellt werden (die Sitzung war zu lange offen). Unten stehen die zuletzt gespeicherten Werte — bitte prüfen Sie sie und speichern Sie erneut.', 'saldofest' );
			echo '</p></div>';
			return;
		}

		// A finding about the whole form (a stale page, for instance) shares the list with the field findings but
		// is no field: it is shown as its own sentence and not counted.
		$form_level = $errors[ WizardActions::FORM_ERROR ] ?? '';
		$felder     = count( $errors ) - ( '' !== $form_level ? 1 : 0 );
		echo '<div class="notice notice-error inline" role="alert">';
		if ( $felder > 0 ) {
			echo '<p><strong>';
			echo esc_html(
				1 === $felder
					? __( 'Ein Feld muss noch korrigiert werden. Ihre übrigen Eingaben stehen unverändert unten.', 'saldofest' )
					: sprintf(
						/* translators: %s: number of fields with a finding (2 or more) */
						__( '%s Felder müssen noch korrigiert werden. Ihre übrigen Eingaben stehen unverändert unten.', 'saldofest' ),
						\Saldofest\Format::count( $felder )
					)
			);
			echo '</strong></p>';
		}
		if ( '' !== $form_level ) {
			echo '<p>' . esc_html( $form_level ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Attributes for an input that may carry a finding, printed inside its opening tag - each value escaped where it
	 * is printed.
	 *
	 * @param array<string, string> $errors    Field key => message.
	 * @param string                $field     Field key.
	 * @param string                $id        Input id (the message gets $id-error).
	 * @param string                $described Additional aria-describedby ids.
	 */
	public static function attrs_drucken( array $errors, string $field, string $id, string $described = '' ): void {
		$ids = self::beschrieben_von( $errors, $field, $id, $described );
		if ( '' !== $ids ) {
			echo ' aria-describedby="' . esc_attr( $ids ) . '"';
		}
		if ( isset( $errors[ $field ] ) ) {
			echo ' aria-invalid="true" style="border-color:#b32d2e"';
		}
	}

	/**
	 * ` disabled` for a field this account may not change - printed where it is output.
	 *
	 * @param bool $gesperrt Whether the field is locked.
	 */
	public static function gesperrt_drucken( bool $gesperrt ): void {
		if ( $gesperrt ) {
			echo ' disabled';
		}
	}

	/**
	 * The ids an input is described by: its message first, when the field carries one, then the others.
	 *
	 * @param array<string, string> $errors    Field key => message.
	 * @param string                $field     Field key.
	 * @param string                $id        Input id.
	 * @param string                $described Additional aria-describedby ids.
	 */
	private static function beschrieben_von( array $errors, string $field, string $id, string $described ): string {
		$ids = trim( $described );
		return isset( $errors[ $field ] ) ? trim( $id . '-error ' . $ids ) : $ids;
	}

	/**
	 * The message under an input, if the field carries one.
	 *
	 * @param array<string, string> $errors Field key => message.
	 * @param string                $field  Field key.
	 * @param string                $id     Input id (the message gets $id-error).
	 */
	public static function message( array $errors, string $field, string $id ): void {
		if ( ! isset( $errors[ $field ] ) ) {
			return;
		}
		echo '<p class="description" id="' . esc_attr( $id ) . '-error" style="color:#b32d2e;font-weight:600">';
		echo esc_html( $errors[ $field ] );
		echo '</p>';
	}

	/**
	 * A submitted value, falling back to the stored one.
	 *
	 * @param array<string, mixed> $values   Draft values.
	 * @param string               $key      Value key.
	 * @param string               $fallback Stored value.
	 */
	public static function value( array $values, string $key, string $fallback ): string {
		return array_key_exists( $key, $values ) ? (string) $values[ $key ] : $fallback;
	}

	/**
	 * A submitted list, falling back to the stored one.
	 *
	 * @param array<string, mixed> $values   Draft values.
	 * @param string               $key      Value key.
	 * @param array<int, mixed>    $fallback Stored list.
	 * @return array<int, mixed>
	 */
	public static function list_value( array $values, string $key, array $fallback ): array {
		return array_key_exists( $key, $values ) && is_array( $values[ $key ] )
			? array_values( $values[ $key ] )
			: $fallback;
	}

	/**
	 * The label of one payment row. The row for orders without a payment method has no id and no title to show,
	 * so it gets a name of its own - in one place, because the wizard and the settings form must call it the same
	 * thing.
	 *
	 * @param string $gateway_id WooCommerce gateway id ('' for none).
	 * @param string $title      Title as stored or observed.
	 */
	public static function gateway_label( string $gateway_id, string $title ): string {
		if ( '' !== trim( $gateway_id ) ) {
			return '' !== $title ? $title : $gateway_id;
		}
		return __( 'Ohne Zahlart', 'saldofest' );
	}

	/**
	 * The explanatory line under the gateway-less row, or an empty string.
	 *
	 * @param string $gateway_id WooCommerce gateway id ('' for none).
	 */
	public static function gateway_hint( string $gateway_id ): string {
		if ( '' !== trim( $gateway_id ) ) {
			return '';
		}

		// An order paid in full with a coupon books nothing and needs no account; one paid in full with a gift card
		// books two lines over this account that cancel out. So the row is optional until a month books such an
		// order with an amount.
		return __( 'Optional. Bestellungen, die WooCommerce ohne Zahlart führt — im Bestellbereich angelegte etwa, oder ganz mit einer Geschenkkarte bezahlte. Tragen Sie das Konto ein, auf dem dieses Geld eingeht. Leer lassen können Sie die Zeile, bis ein Monat eine solche Bestellung mit Betrag bucht; dann hält die Prüfliste ihn an und nennt sie.', 'saldofest' );
	}
}
