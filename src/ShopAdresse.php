<?php
/**
 * Die Normalform einer Shop-Adresse (Bauplan „Richtiger Shop“, E1).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Rein, ohne WordPress: aus einer Adresse wird ein Schlüssel, der für
 * dieselbe Installation gleich bleibt.
 *
 * Gleich bleiben muss er bei allem, was kein Umzug ist: http oder https,
 * mit oder ohne `www.`, groß oder klein, ein Schrägstrich am Ende, ein
 * Standardport. Anders werden muss er bei allem, was eine andere
 * Installation sein kann: ein anderer Host, eine Subdomain, ein anderer
 * Port, ein anderes Unterverzeichnis.
 *
 * Die Fälle stehen in `fixtures/sync/shop-address-cases.json`, und der
 * Dienst urteilt über dieselben Fälle gleich (`saas/lib/shop-adresse.ts`).
 * Verglichen werden die Schlüssel beider Seiten nie miteinander - jede
 * Seite vergleicht nur ihre eigenen.
 *
 * VORSICHT: Der Schlüssel geht in die Ableitung des Zugangsschlüssels ein
 * (`Sync\Connection`). Wer eine Regel ändert, macht jedes gespeicherte Token
 * unlesbar - das braucht einen Übergang, keine Bearbeitung.
 */
final class ShopAdresse {

	/**
	 * Der Schlüssel einer Adresse, oder null, wenn sie keine Shop-Adresse ist.
	 *
	 * @param string $adresse Adresse, wie WordPress sie speichert.
	 */
	public static function schluessel( string $adresse ): ?string {
		$teile = parse_url( trim( $adresse ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- reine Regel ohne WordPress; wp_parse_url gleicht nur PHP-Fassungen aus, die dieses Plugin nicht unterstützt.
		if ( ! is_array( $teile ) ) {
			return null;
		}
		$schema = strtolower( (string) ( $teile['scheme'] ?? '' ) );
		$host   = rtrim( strtolower( (string) ( $teile['host'] ?? '' ) ), '.' );
		if ( '' === $host || ! in_array( $schema, array( 'http', 'https' ), true ) ) {
			return null;
		}
		$host = self::ascii( $host );
		// Ein `www.` vorn ist derselbe Shop - aber nicht, wenn danach nur noch
		// die Endung stuende (`www.de` ist ein eigener Host, kein `de`).
		if ( str_starts_with( $host, 'www.' ) && str_contains( substr( $host, 4 ), '.' ) ) {
			$host = substr( $host, 4 );
		}
		$port = (int) ( $teile['port'] ?? 0 );
		$port = in_array( $port, array( 0, 80, 443 ), true ) ? '' : ':' . $port;
		$pfad = rtrim( (string) ( $teile['path'] ?? '' ), '/' );
		return $host . $port . $pfad;
	}

	/**
	 * Ein internationaler Host als Punycode.
	 *
	 * Zuerst über den Kodierer, den WordPress selbst mitbringt
	 * (`WpOrg\Requests\IdnaEncoder`, seit 6.2 im Kern): Er ist in jedem Shop
	 * da, und der Schlüssel hängt damit nicht daran, ob dem Server gerade
	 * `intl` fehlt oder dazukommt. Dann `intl`, und erst ohne beides bleibt
	 * der Host, wie er ist - in sich gleich, denn jede Seite vergleicht nur
	 * ihre eigenen Schlüssel.
	 *
	 * @param string $host Host in Kleinbuchstaben.
	 */
	private static function ascii( string $host ): string {
		if ( 1 !== preg_match( '/[^\x00-\x7F]/', $host ) ) {
			return $host;
		}
		// `strtolower()` kennt seit PHP 8.2 nur noch ASCII; ein „Ü“ bliebe
		// groß, und der Kodierer aus dem Kern faltet nicht selbst.
		$host = function_exists( 'mb_strtolower' ) ? mb_strtolower( $host, 'UTF-8' ) : $host;
		if ( class_exists( '\WpOrg\Requests\IdnaEncoder' ) ) {
			try {
				return strtolower( \WpOrg\Requests\IdnaEncoder::encode( $host ) );
			} catch ( \Throwable $fehler ) {
				unset( $fehler );
				// Ein Host, den der Kodierer ablehnt, ist kein Grund, die
				// Seite scheitern zu lassen - er bleibt, wie er ist.
				return $host;
			}
		}
		if ( function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			return is_string( $ascii ) && '' !== $ascii ? $ascii : $host;
		}
		return $host;
	}
}
