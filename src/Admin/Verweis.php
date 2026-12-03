<?php
/**
 * Verweise relativ zur Verwaltung des Shops (Paket 2, Schritt 5.5, Bauplan E1).
 *
 * Ein Monatsstand rechnet unabhaengig davon, wer ihn ausloest. Die Beheben-Verweise der Pruefliste waren aber volle
 * Adressen aus `admin_url()` - und die haengt am Aufrufer: Eine Anfrage ueber HTTPS schreibt `https://`, ein Lauf aus
 * WP-Cron ueber den Loopback oft `http://`. Derselbe Monat hatte so je nach Aufrufer zwei Staende. Gespeichert wird
 * deshalb der Weg hinter `wp-admin/`; die Seite, die ihn zeigt, setzt die Adresse davor - und der Dienst, der die
 * Pruefliste spaeter zeigt, die Adresse der Verwaltung des Shops.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Relativ speichern, absolut zeigen.
 */
final class Verweis {

	/**
	 * Der Weg hinter `wp-admin/` - eine Adresse ausserhalb der Verwaltung bleibt, wie sie ist.
	 *
	 * @param string $adresse Volle Adresse, wie `admin_url()` sie baut.
	 */
	public static function relativ( string $adresse ): string {
		foreach ( array( admin_url( '', 'https' ), admin_url( '', 'http' ) ) as $stamm ) {
			if ( '' !== $stamm && str_starts_with( $adresse, $stamm ) ) {
				return substr( $adresse, strlen( $stamm ) );
			}
		}
		return $adresse;
	}

	/**
	 * Die volle Adresse zum Zeigen: Ein Sprungziel auf derselben Seite (`#…`) und eine volle Adresse bleiben, ein Weg
	 * bekommt die Verwaltung davor.
	 *
	 * @param string|null $verweis Gespeicherter Verweis, oder null.
	 */
	public static function absolut( ?string $verweis ): ?string {
		if ( null === $verweis || '' === $verweis || str_starts_with( $verweis, '#' ) || 1 === preg_match( '#^[a-z][a-z0-9+.-]*://#i', $verweis ) ) {
			return $verweis;
		}
		return admin_url( $verweis );
	}
}
