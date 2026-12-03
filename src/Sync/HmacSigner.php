<?php
/**
 * Request signing for the SaaS API (Blaupause 4.4, DECISIONS 19).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Pure signer - no WordPress. Both sides derive the signature key as
 * sha256_hex(site_token) and sign
 * HMAC-SHA256(key, "{METHOD}\n{PATH}\n{timestamp}\n{SHA256(body)}") as
 * lowercase hex. PATH is pathname plus query string. The contract is frozen
 * in fixtures/sync/hmac-cases.json and asserted by PHPUnit and Vitest.
 */
final class HmacSigner {

	/**
	 * Signature key derived from the plaintext token.
	 *
	 * @param string $site_token Plaintext token (base64url wire format).
	 */
	public static function key( string $site_token ): string {
		return hash( 'sha256', $site_token );
	}

	/**
	 * Lowercase-hex signature of one request.
	 *
	 * @param string $key       Signature key (self::key()).
	 * @param string $method    HTTP method.
	 * @param string $path      Pathname plus query string.
	 * @param int    $timestamp Unix seconds.
	 * @param string $body      Raw request body ('' for GET/DELETE).
	 */
	public static function sign( string $key, string $method, string $path, int $timestamp, string $body ): string {
		$canonical = strtoupper( $method ) . "\n" . $path . "\n" . $timestamp . "\n" . hash( 'sha256', $body );
		return hash_hmac( 'sha256', $canonical, $key );
	}

	/**
	 * The three signature headers of a plugin request.
	 *
	 * @param string $site_id    Site UUID.
	 * @param string $site_token Plaintext token.
	 * @param string $method     HTTP method.
	 * @param string $path       Pathname plus query string.
	 * @param int    $timestamp  Unix seconds.
	 * @param string $body       Raw request body.
	 * @return array<string, string>
	 */
	public static function headers( string $site_id, string $site_token, string $method, string $path, int $timestamp, string $body ): array {
		return array(
			'X-SF-Site'      => $site_id,
			'X-SF-Timestamp' => (string) $timestamp,
			'X-SF-Signature' => self::sign( self::key( $site_token ), $method, $path, $timestamp, $body ),
		);
	}
}
