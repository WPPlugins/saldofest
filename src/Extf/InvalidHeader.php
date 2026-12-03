<?php
/**
 * Invalid header settings.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when header settings violate the value ranges of Blaupause 5.1.
 */
final class InvalidHeader extends ExtfException {

	/**
	 * The code a throw site inherits when it does not name one.
	 *
	 * @var string
	 */
	protected const DEFAULT_CODE = 'invalid_header';
}
