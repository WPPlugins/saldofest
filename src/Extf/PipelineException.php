<?php
/**
 * Pipeline-level failure (unmapped account, broken invariant).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when orders cannot be turned into booking lines: a used tax rate,
 * gateway or voucher has no account mapping, or a foreign rate does not fit
 * the destination (Pruefliste R1/R2 territory); the revenue invariant of
 * Blaupause 5.6.3 is violated; an order is not in euro, a refund has no
 * order, or an amount cannot be read. Carries a code so the caller can map
 * it onto the Pruefliste or a sentence (`Checks\PipelineMessages`).
 * Paket 3 (LGP-0221-005, [818]): hier standen nur die fehlenden Konten und
 * die Invariante.
 */
final class PipelineException extends ExtfException {

	/**
	 * The code a throw site inherits when it does not name one.
	 *
	 * @var string
	 */
	protected const DEFAULT_CODE = 'pipeline_error';
}
