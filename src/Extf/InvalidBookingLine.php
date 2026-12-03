<?php
/**
 * Invalid booking line.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a booking line violates the field rules of Blaupause 5.2
 * (zero amount, date outside the batch period, malformed fields).
 */
final class InvalidBookingLine extends ExtfException {

	/**
	 * The code a throw site inherits when it does not name one.
	 *
	 * @var string
	 */
	protected const DEFAULT_CODE = 'invalid_booking_line';
}
