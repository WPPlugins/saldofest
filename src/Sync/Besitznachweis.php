<?php
/**
 * Der Rückruf des Dienstes beim Verbinden: Hat dieser Shop die Anfrage selbst hinterlegt?
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Proof that the shop at this address asked for the connection.
 *
 * Connecting goes through a request the plugin lodges with the service and an
 * approval in the app (`Admin\VerbindenActions`). PKCE keeps a stranger from
 * using the merchant's code - it does not show that whoever approves runs the
 * shop: anyone can lodge a request naming any shop address, approve it in
 * their own browser and read the code from their own redirect. The service
 * would then write to an accounting firm "on behalf of" a shop it never heard
 * from.
 *
 * So when the account holder approves, the service asks this plugin, server to
 * server, at the address the consent page shows: "did you lodge request X?"
 * The plugin remembers the PKCE challenge of every request it lodged (fifteen
 * minutes, as long as the request lives) and names it; the service compares.
 * A plugin that does not know the request says so, and the service refuses the
 * approval.
 *
 * The answer is public on purpose - the service has no key yet. It reveals
 * nothing worth having: the identifier is 256 random bits that only the
 * merchant's browser has seen, and the challenge is a hash the service already
 * holds; without the verifier it exchanges nothing.
 */
final class Besitznachweis {

	/**
	 * REST namespace and route.
	 */
	public const NAMENSRAUM = 'saldofest/v1';
	public const ROUTE      = '/nachweis/(?P<kennung>[A-Za-z0-9_-]{43})';

	/**
	 * What the plugin answers for a request it did not lodge - the service tells
	 * it apart from WordPress' own "no such route".
	 */
	public const UNBEKANNT = 'saldofest_anfrage_unbekannt';

	/**
	 * As long as the request lives at the service.
	 */
	public const GUELTIG_SEKUNDEN = 900;

	/**
	 * Transient prefix.
	 */
	private const PRAEFIX = 'saldofest_nachweis_';

	/**
	 * Hook the route.
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'route' ) );
	}

	/**
	 * Register the route (on `rest_api_init`).
	 */
	public static function route(): void {
		register_rest_route(
			self::NAMENSRAUM,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'beantworten' ),
				// Public by design - see the class comment. It answers only for a request this plugin lodged itself.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Remember a request this plugin just lodged.
	 *
	 * @param string $kennung         The request's identifier.
	 * @param string $herausforderung Its PKCE challenge.
	 */
	public static function merken( string $kennung, string $herausforderung ): void {
		set_transient( self::schluessel( $kennung ), $herausforderung, self::GUELTIG_SEKUNDEN );
	}

	/**
	 * Forget it once the way back from the app has been taken.
	 *
	 * @param string $kennung The request's identifier.
	 */
	public static function vergessen( string $kennung ): void {
		if ( '' !== $kennung ) {
			delete_transient( self::schluessel( $kennung ) );
		}
	}

	/**
	 * The transient key: a hash, so no identifier sits in the options table in plain.
	 *
	 * @param string $kennung The request's identifier.
	 */
	public static function schluessel( string $kennung ): string {
		return self::PRAEFIX . hash( 'sha256', $kennung );
	}

	/**
	 * The REST callback.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @phpstan-param \WP_REST_Request<array<string, mixed>> $request
	 */
	public static function beantworten( \WP_REST_Request $request ): \WP_REST_Response {
		$antwort  = self::antwort_fuer( (string) $request->get_param( 'kennung' ) );
		$response = new \WP_REST_Response( $antwort['body'], $antwort['status'] );
		// A cached answer would be the answer for another request.
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * What the route answers for an identifier - read from the transient.
	 *
	 * @param string $kennung The identifier from the address.
	 * @return array{status: int, body: array<string, string>}
	 */
	public static function antwort_fuer( string $kennung ): array {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $kennung ) ) {
			return self::antwort( $kennung, null );
		}
		$gemerkt = get_transient( self::schluessel( $kennung ) );
		return self::antwort( $kennung, is_string( $gemerkt ) ? $gemerkt : null );
	}

	/**
	 * The answer itself - without WordPress, so a test can read it.
	 *
	 * @param string      $kennung         The identifier asked for.
	 * @param string|null $herausforderung The remembered challenge, or null.
	 * @return array{status: int, body: array<string, string>}
	 */
	public static function antwort( string $kennung, ?string $herausforderung ): array {
		if ( null === $herausforderung || 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $kennung ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $herausforderung ) ) {
			return array(
				'status' => 404,
				'body'   => array( 'code' => self::UNBEKANNT ),
			);
		}
		return array(
			'status' => 200,
			'body'   => array(
				'anfrage'   => $kennung,
				'challenge' => $herausforderung,
			),
		);
	}
}
