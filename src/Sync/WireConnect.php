<?php
/**
 * The two connect payloads, built without WordPress (Blaupause 4.5/4.6;
 * Bauplan „Richtiger Shop“, E5; DECISIONS [761]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Connecting a shop, as the plugin puts it on the wire.
 *
 * Until 11.10.2026 this was one payload: e-mail and account password, typed
 * into the shop's WordPress and sent from there (LGP-0312-007) - for an
 * agency, through the WordPress of every client. Since then it is two, and
 * neither carries a password:
 *
 *   1. `anfrage()` - the plugin lodges a request with the service (PAR,
 *      RFC 9126): the stored address, the address the merchant knows, the
 *      way back, and the PKCE challenge. The browser then carries only the
 *      request's identifier to the app, where the account holder signs in
 *      and approves.
 *   2. `tausch()` - back on the way back, the plugin trades identifier,
 *      one-time code and its verifier for the site token (route 1).
 *
 * Befund 13-1 still holds for both: the payloads live in a pure builder so a
 * test can read them, and the contract file holds them against the server's
 * schemas from both sides:
 *
 *   plugin/tests/Sync/WireConnectTest.php      builds them and must hit `expected_*`
 *   saas/tests/connect-wire-contract.test.ts   parses `expected_*` with the schemas
 */
final class WireConnect {

	/**
	 * Upper bound of `shop_name` in the schemas (saas/lib/schemas.ts).
	 */
	private const NAME_MAX = 200;

	/**
	 * The two modes the app offers after the redirect.
	 */
	public const MODUS_ANMELDEN     = 'anmelden';
	public const MODUS_REGISTRIEREN = 'registrieren';

	/**
	 * The lodged request (step 1).
	 *
	 * Key ORDER is part of the frozen contract.
	 *
	 * @param array{adresse: string, anzeige: string, rueckweg: string, umgebung: string, alte_site_id: string|null} $installation This installation.
	 * @param array{shop_name: string, plugin_version: string}                                                       $shop         Facts about the shop.
	 * @param string                                                                                                 $challenge    PKCE challenge (S256).
	 * @param string                                                                                                 $modus        `anmelden` or `registrieren`.
	 * @return array<string, mixed>
	 */
	public static function anfrage( array $installation, array $shop, string $challenge, string $modus ): array {
		return array(
			'adresse'        => $installation['adresse'],
			'anzeige'        => $installation['anzeige'],
			'rueckweg'       => $installation['rueckweg'],
			'challenge'      => $challenge,
			'alte_site_id'   => $installation['alte_site_id'],
			'shop_name'      => self::shop_name( $shop['shop_name'], $installation['anzeige'] ),
			'umgebung'       => $installation['umgebung'],
			'plugin_version' => $shop['plugin_version'],
			'modus'          => self::MODUS_REGISTRIEREN === $modus ? self::MODUS_REGISTRIEREN : self::MODUS_ANMELDEN,
		);
	}

	/**
	 * The exchange (step 3, route 1).
	 *
	 * The settings travel here, not in the request: they are the plugin's
	 * half of the shop's settings, the same object route 28 pushes, and the
	 * service merges only the plugin-owned keys (LGP-0421-006).
	 *
	 * @param string                                                 $anfrage  The request's identifier.
	 * @param string                                                 $code     The one-time code from the way back.
	 * @param string                                                 $verifier The PKCE verifier only this plugin knows.
	 * @param array{wc_version: string|null, plugin_version: string} $shop     Versions.
	 * @param array<string, mixed>                                   $settings Wire settings (WireSettings::build).
	 * @return array<string, mixed>
	 */
	public static function tausch( string $anfrage, string $code, string $verifier, array $shop, array $settings ): array {
		return array(
			'anfrage'        => $anfrage,
			'code'           => $code,
			'verifier'       => $verifier,
			'wc_version'     => $shop['wc_version'],
			'plugin_version' => $shop['plugin_version'],
			'settings'       => $settings,
		);
	}

	/**
	 * The PKCE challenge of a verifier: base64url of its SHA-256, without
	 * padding (RFC 7636, S256).
	 *
	 * @param string $verifier The verifier.
	 */
	public static function herausforderung( string $verifier ): string {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * A fresh verifier: 32 random bytes, base64url - 43 characters.
	 *
	 * @throws \Exception When the system has no source of randomness.
	 */
	public static function pruefwert(): string {
		return self::base64url( random_bytes( 32 ) );
	}

	/**
	 * The identifier out of the answer to step 1, or null.
	 *
	 * @param mixed $body Decoded response body.
	 */
	public static function kennung( $body ): ?string {
		if ( ! is_array( $body ) || ! isset( $body['anfrage'] ) || ! is_string( $body['anfrage'] ) ) {
			return null;
		}
		// Dieselbe Form, die der Dienst verlangt: 43 Zeichen base64url. Eine
		// andere Kennung landet in einer Adresse und in einem Zwischenspeicher.
		return 1 === preg_match( '/^[A-Za-z0-9_-]{43}$/', $body['anfrage'] ) ? $body['anfrage'] : null;
	}

	/**
	 * The credentials out of a connect answer, or null when it carries none.
	 *
	 * Befund 13-1, reading side. Both fields have to be there: a site id
	 * without a token stores a connection that can never sign anything, and
	 * the merchant would see "verbunden" over a shop that pushes nothing.
	 *
	 * @param mixed $body Decoded response body.
	 * Seit Paket 2, Schritt 5.8b-1 ([770]) trägt der Tausch den ersten Staffelstab der neuen Linie (`stab`, `null`,
	 * wenn er fehlt oder die Form nicht hat).
	 *
	 * Seit Schritt 5.8b-2 ([771]) auch den Schlüssel der Schlüsselmarken (`marken_schluessel`, `null` ohne gültige Form).
	 *
	 * @return array{site_id: string, site_token: string, stab: string|null, marken_schluessel: string|null}|null
	 */
	public static function credentials( $body ): ?array {
		if ( ! is_array( $body ) ) {
			return null;
		}
		$site_id = isset( $body['site_id'] ) && is_scalar( $body['site_id'] ) ? (string) $body['site_id'] : '';
		$token   = isset( $body['site_token'] ) && is_scalar( $body['site_token'] ) ? (string) $body['site_token'] : '';
		if ( '' === $site_id || '' === $token ) {
			return null;
		}
		return array(
			'site_id'           => $site_id,
			'site_token'        => $token,
			'stab'              => Stab::gueltig( $body['stab'] ?? null ) ? (string) $body['stab'] : null,
			'marken_schluessel' => is_string( $body['marken_schluessel'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{64}$/', $body['marken_schluessel'] )
				? $body['marken_schluessel']
				: null,
		);
	}

	/**
	 * A shop name the schema accepts, without inventing one.
	 *
	 * An empty WordPress site title falls back to the host of the shop's own
	 * address - a true fact about this installation, shown to the merchant in
	 * the app, where a rename is one field away. Anything else here would be
	 * a made-up name in the accountant's list of shops.
	 *
	 * @param string $name     Site title as WordPress reports it.
	 * @param string $site_url Shop address, used only for the fallback.
	 */
	public static function shop_name( string $name, string $site_url ): string {
		// LGP-0225-001 (Paket 2, Schritt 5.3): WordPress speichert den Titel der Website HTML-maskiert. Aus
		// „Müller & Söhne“ wurde beim Verbinden „Müller &amp; Söhne“ - in jeder Mail an die Kanzlei, im Begleitblatt,
		// in den Dateinamen des Dienstes und für immer in der Empfangsadresse für Eingangsrechnungen.
		$trimmed = trim( html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $trimmed ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- this class stays WordPress-free so PHPUnit can build the payload.
			$host    = (string) parse_url( $site_url, PHP_URL_HOST );
			$trimmed = trim( $host );
		}
		if ( mb_strlen( $trimmed, 'UTF-8' ) > self::NAME_MAX ) {
			$trimmed = mb_substr( $trimmed, 0, self::NAME_MAX, 'UTF-8' );
		}
		return $trimmed;
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $bytes Raw bytes.
	 */
	private static function base64url( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url of a SHA-256 or of random bytes, the encoding RFC 7636 prescribes for PKCE.
	}
}
