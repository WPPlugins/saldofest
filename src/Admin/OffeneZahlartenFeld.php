<?php
/**
 * Welche weiteren Zahlarten erst nach der Rechnung zahlen - eine Einstellung der Rechnungsangaben.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

use Saldofest\Extf\PaymentGateways;
use Saldofest\Invoice\OrderInvoiceData;

/**
 * Saldofest kennt fuenf Zahlarten, bei denen die Kundin erst nach der Rechnung zahlt (`OrderInvoiceData::OFFENE_ZAHLARTEN`:
 * Nachnahme, Scheck, Kauf auf Rechnung ueber Germanized, German Market und PayPal). Ein anderer Rechnungskauf - etwa
 * einer fuer Geschaeftskunden - bekam „In Wartestellung“ keine Rechnung, auch nicht von Hand, und auf „In Bearbeitung“
 * eine, die „Zahlung erfolgte“ sagte und nichts mehr verlangte. Hier nennt der Haendler, welche seiner Zahlarten das
 * sind; zur Wahl stehen die eingeschalteten Zahlarten ausser den bekannten und den Zahlungsdiensten (bei PayPal, Stripe
 * und Co. ist das Geld gezahlt, wenn die Bestellung bezahlt heisst).
 */
final class OffeneZahlartenFeld {

	/**
	 * Die Zahlarten zur Wahl: Kennung => Titel. Dazu jede gespeicherte, die es nicht mehr gibt - sonst verschwaende sie
	 * beim naechsten Speichern still.
	 *
	 * @param array<int, array{gateway_id: string, title: string, enabled: bool}> $angemeldet Die Zahlarten von WooCommerce
	 *                                                                                    (`Observed::gateways()`).
	 * @param array<int, string>                                                  $gewaehlt   Die gespeicherte Wahl.
	 * @return array<string, string>
	 */
	public static function zur_wahl( array $angemeldet, array $gewaehlt ): array {
		$aus = array();
		foreach ( $angemeldet as $zahlart ) {
			$kennung = strtolower( (string) $zahlart['gateway_id'] );
			if ( true !== $zahlart['enabled'] || in_array( $kennung, OrderInvoiceData::OFFENE_ZAHLARTEN, true ) || PaymentGateways::is_psp( PaymentGateways::kind( $kennung ) ) ) {
				continue;
			}
			$aus[ $kennung ] = '' !== trim( (string) $zahlart['title'] ) ? (string) $zahlart['title'] : $kennung;
		}
		foreach ( $gewaehlt as $kennung ) {
			$aus[ $kennung ] = $aus[ $kennung ] ?? $kennung;
		}
		return $aus;
	}

	/**
	 * Die Zeile der Einstellungsseite - nur, wenn es etwas zu waehlen gibt.
	 *
	 * @param array<string, string> $zur_wahl Kennung => Titel (`zur_wahl()`).
	 * @param array<int, string>    $gewaehlt Was angehakt ist.
	 */
	public static function render( array $zur_wahl, array $gewaehlt ): void {
		if ( array() === $zur_wahl ) {
			return;
		}
		echo '<tr><th scope="row">' . esc_html__( 'Zahlung nach der Rechnung', 'saldofest' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Zahlung nach der Rechnung', 'saldofest' ) . '</legend>';
		foreach ( $zur_wahl as $kennung => $titel ) {
			echo '<label><input type="checkbox" name="inv_offene_zahlarten[]" value="' . esc_attr( $kennung ) . '"' . checked( true, in_array( $kennung, $gewaehlt, true ), false ) . ' /> ' . esc_html( $titel ) . '</label><br />';
		}
		echo '</fieldset><p class="description">' . esc_html__( 'Bei Nachnahme, Scheck und Kauf auf Rechnung über Germanized, German Market oder PayPal weiß Saldofest, dass Ihre Kundschaft erst nach der Rechnung zahlt. Haken Sie weitere Zahlarten an, bei denen das so ist – etwa einen Rechnungskauf für Geschäftskunden. Für sie entsteht die Rechnung auch „In Wartestellung“, und sie weist den Betrag als offen aus statt als bezahlt.', 'saldofest' ) . '</p></td></tr>';
	}
}
