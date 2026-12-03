<?php
/**
 * GENERATED FILE - do not edit by hand.
 *
 * Source of truth: zustaende.json among the claims of the repository.
 * Generator:       generate-shared-constants.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * State pills: one shape and one colour per state, the same colours the Saldofest app uses for the same words. Their
 * rules stand in the stylesheet file `css/admin.css`, in the block the generator writes from the same table.
 */
final class Zustand {

	/**
	 * The variants a pill can take.
	 *
	 * @var array<int, string>
	 */
	public const VARIANTEN = array(
		'ok',
		'warn',
		'err',
		'neutral',
		'accent',
	);

	/**
	 * A pill: a coloured dot and the word, which carries the meaning on its own. An unknown variant falls back to
	 * the neutral one rather than to no colour at all.
	 *
	 * @param string $variante One of VARIANTEN.
	 * @param string $wort     The word shown, already translated.
	 */
	public static function pille( string $variante, string $wort ): string {
		if ( ! in_array( $variante, self::VARIANTEN, true ) ) {
			$variante = 'neutral';
		}
		return '<span class="sf-pill sf-pill--' . esc_attr( $variante ) . '">' . esc_html( $wort ) . '</span>';
	}
}
