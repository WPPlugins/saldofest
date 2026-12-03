<?php
/**
 * The one output buffer of the plugin: opened and closed in the same function.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Two places need what a print callback printed before it reaches the page: `Typografie::drucken()` keeps number and
 * unit on one line, and the notices of the dashboard become one box (`Plugin::sammeln()`). Both go through `durch()`,
 * the only place where this plugin opens an output buffer.
 *
 * The buffer never outlives the call. `durch()` notes the buffer level it finds, opens its buffer, runs the callback
 * and closes down to the noted level before it returns or an exception travels on - also a buffer the callback opened
 * and left open. No hook that runs later meets a buffer of this plugin, and no later output lands in one.
 *
 * The handler form is deliberate: nothing is printed a second time, and every value is escaped where the callback
 * first prints it.
 */
final class Ausgabepuffer {

	/**
	 * Run a print callback inside one output buffer and close that buffer again.
	 *
	 * @param callable $handler      Receives what was printed and returns what goes to the page.
	 * @param callable $ausgabe      Prints; escapes its own output.
	 * @param mixed    ...$argumente Arguments of the print callback.
	 */
	public static function durch( callable $handler, callable $ausgabe, ...$argumente ): void {
		$stufe = ob_get_level();
		ob_start( $handler );
		try {
			$ausgabe( ...$argumente );
		} finally {
			// Close the buffer opened above - and before it any buffer the callback left open.
			while ( ob_get_level() > $stufe ) {
				if ( ! ob_end_flush() ) {
					break;
				}
			}
		}
	}
}
