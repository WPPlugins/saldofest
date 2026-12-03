<?php
/**
 * Die Nummer der Rechnung eines fremden Rechnungs-Plugins (Paket 4, LGP-5055-007).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Bleibt ein anderes Rechnungs-Plugin zustaendig, steht seine Rechnungsnummer offen an der Bestellung - und Saldofest
 * buchte trotzdem unter der Bestellnummer. Beleg und Buchung trugen verschiedene Bezeichner, und die Kanzlei suchte die
 * Rechnung zur Buchung von Hand. Gelesen wird nur aus Feldern bekannter Plugins - denselben, an denen Saldofest eine
 * zweite Rechnung anhaelt (`data/invoice-plugins.json`, `nummer_meta`; bis Paket 4 eine eigene, zweite Liste, die fuer
 * PDF Invoices andere Felder nannte); gibt es keines, bleibt es bei der Bestellnummer.
 */
final class FremdeRechnung {

	/**
	 * Die Nummer der fremden Rechnung, oder null.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	public static function nummer( \WC_Order $order ): ?string {
		foreach ( self::felder() as $feld ) {
			$wert = self::aus_feld( $order->get_meta( $feld['meta'] ), $feld['teil'] );
			if ( null !== $wert ) {
				return $wert;
			}
		}
		return null;
	}

	/**
	 * Rein: ein gespeicherter Wert als Nummer - aus einem Feld, oder aus einem Teil eines gespeicherten Felds.
	 *
	 * @param mixed       $wert Der gespeicherte Wert.
	 * @param string|null $teil Der Schluessel im gespeicherten Feld, oder null.
	 */
	public static function aus_feld( $wert, ?string $teil ): ?string {
		if ( null !== $teil ) {
			$wert = is_array( $wert ) ? ( $wert[ $teil ] ?? null ) : null;
		}
		if ( ! is_scalar( $wert ) ) {
			return null;
		}
		$wert = trim( (string) $wert );
		return '' === $wert ? null : $wert;
	}

	/**
	 * Die bekannten Felder - aus der Liste der Rechnungs-Plugins, die die Erkennung einmal je Anfrage liest.
	 *
	 * @return array<int, array{meta: string, teil: string|null}>
	 */
	private static function felder(): array {
		return \Saldofest\Invoice\ConflictDetection::alle_nummer_felder();
	}
}
