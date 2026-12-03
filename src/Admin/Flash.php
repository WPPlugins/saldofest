<?php
/**
 * One notice that survives exactly one redirect (Befund 6-16).
 *
 * Every admin-post handler of this plugin validates, then redirects, so the
 * sentence it wants to show has to cross a redirect. Until now it crossed it
 * in the query string: `?sf_error=<ganzer%20deutscher%20Satz>` and
 * `?sf_sync_error=<...>`. The page sanitized and escaped it, so this was
 * never an injection - but it was still a screen whose text an outsider
 * writes. A link is enough to show a WordPress administrator any sentence at
 * all, inside the plugin's own error box, in the plugin's own voice: "Ihr
 * Zugang wurde gesperrt, rufen Sie ... an." Escaping does not help against a
 * sentence that is meant to be read.
 *
 * The same argument already stands in FormState, one file over, for the
 * submitted VALUES of a form: they do not travel in the query string either,
 * and for the same reason - a redirect URL ends up in the browser history,
 * in referrer headers and in the web server's log. What was missing was the
 * other half: the TEXT does not travel there either.
 *
 * So the query string carries a flag, and the sentence stays on the server.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * User-scoped, single-render notice store.
 */
final class Flash {

	/**
	 * Long enough for a redirect and a slow page load, short enough that a
	 * notice cannot resurface in a later session.
	 */
	private const TTL = 2 * MINUTE_IN_SECONDS;

	/**
	 * Keep one sentence for the next render of this surface.
	 *
	 * @param string $surface Surface id, e.g. 'export' or 'abgleich'.
	 * @param string $text    German sentence, already assembled by the plugin.
	 */
	public static function set( string $surface, string $text ): void {
		set_transient( self::key( $surface ), $text, self::TTL );
	}

	/**
	 * Read the sentence and delete it - a notice belongs to one render.
	 *
	 * @param string $surface Surface id used in set().
	 */
	public static function take( string $surface ): string {
		$stored = get_transient( self::key( $surface ) );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return '';
		}
		delete_transient( self::key( $surface ) );
		return $stored;
	}

	/**
	 * Transient key: per surface and per user, because two administrators
	 * may work in the same shop at the same time.
	 *
	 * @param string $surface Surface id.
	 */
	private static function key( string $surface ): string {
		return 'saldofest_flash_' . md5( $surface . '|' . get_current_user_id() );
	}
}
