<?php
/**
 * Die Schlüsselmarke einer Bestellung (Paket 2, Schritt 5.8b-2; DECISIONS [771]).
 *
 * Nach einer zurückgespielten Sicherung vergibt WooCommerce die Kennungen verlorener Bestellungen neu, und eine Kopie
 * unter derselben Adresse legt eigene Bestellungen unter Kennungen an, die der echte Shop auch vergibt. Für den Dienst
 * war „Bestellung 4711“ bis dahin eine Bestellung: Die neue überschrieb die verlorene samt ihrem Beleg.
 *
 * Woran sich zwei Bestellungen derselben Kennung unterscheiden, ist ihr `order_key` - WooCommerce vergibt ihn beim
 * Anlegen zufällig. Er reist nicht selbst (er öffnet die Bestellseite eines Käufers), sondern als Marke: 16 Hex-Zeichen
 * HMAC-SHA-256 mit dem Marken-Schlüssel der Site, den der Dienst beim ersten Verbinden erzeugt. Ein leerer `order_key`
 * (Import, sehr alte Daten) ergibt keine Marke - und keine Marke ist nie ein Konflikt.
 *
 * Die Fälle: `fixtures/sync/schluesselmarke-cases.json`.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Die Marke rechnen.
 */
final class Schluesselmarke {

	/** Der Schlüssel der Site - ohne `autoload`, er wird nur beim Senden gebraucht. */
	public const OPTION = 'saldofest_marken_schluessel';

	/**
	 * Der gespeicherte Schlüssel - oder null, solange der Dienst keinen gegeben hat.
	 */
	public static function schluessel(): ?string {
		$wert = get_option( self::OPTION, '' );
		return is_string( $wert ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $wert ) ? $wert : null;
	}

	/**
	 * Den Schlüssel aus einer Antwort des Dienstes übernehmen (Tausch oder Statusmeldung). Der Dienst erzeugt ihn einmal
	 * und gibt immer denselben; was nicht die Form hat, ändert nichts.
	 *
	 * @param mixed $wert Der Wert aus der Antwort.
	 * @return bool Ob er jetzt gespeichert ist.
	 */
	public static function speichern( $wert ): bool {
		if ( ! is_string( $wert ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $wert ) ) {
			return false;
		}
		if ( self::schluessel() !== $wert ) {
			update_option( self::OPTION, $wert, false );
		}
		return true;
	}

	/**
	 * Die Marke einer Bestellung mit dem gespeicherten Schlüssel - oder null.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	public static function fuer_bestellung( \WC_Order $order ): ?string {
		return self::fuer( (string) self::schluessel(), (string) $order->get_order_key( 'edit' ) );
	}

	/**
	 * Die Marke eines `order_key` - oder null, wenn es keinen Schlüssel oder keinen `order_key` gibt.
	 *
	 * @param string $schluessel Der Marken-Schlüssel der Site, 64 Hex-Zeichen.
	 * @param string $order_key  Der Schlüssel der Bestellung, ungefiltert (`get_order_key( 'edit' )`).
	 */
	public static function fuer( string $schluessel, string $order_key ): ?string {
		if ( '' === $order_key || 1 !== preg_match( '/^[0-9a-f]{64}$/', $schluessel ) ) {
			return null;
		}
		return substr( hash_hmac( 'sha256', $order_key, (string) hex2bin( $schluessel ) ), 0, 16 );
	}
}
