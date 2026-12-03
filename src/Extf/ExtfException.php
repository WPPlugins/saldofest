<?php
/**
 * Typed exceptions of the EXTF writer (Blaupause 8.4: invalid input is
 * rejected with typed errors, never written approximately).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Base class for all EXTF writer errors.
 */
abstract class ExtfException extends \InvalidArgumentException {

	/**
	 * The code a subclass carries when a throw site does not name one.
	 *
	 * Late static binding rather than a constructor per subclass: the only
	 * thing the two writer errors add is their default, and three
	 * pass-through constructors would say that three times.
	 *
	 * @var string
	 */
	protected const DEFAULT_CODE = 'extf_error';

	/**
	 * Machine-readable code (Befund A3-8).
	 *
	 * It used to live on PipelineException alone, so the writer's errors had
	 * only a message - while the TypeScript twin has carried a code on every
	 * one of them from the start. A shared error-behaviour fixture cannot
	 * hold two languages to one contract if one of them has nothing to
	 * compare but a sentence.
	 *
	 * @var string
	 */
	public readonly string $sf_code;

	/**
	 * The facts behind the code - tax rate, destination country, gateway
	 * title (Befund I-3). They are what lets the caller write a German
	 * sentence that says WHERE the missing account is entered.
	 *
	 * @var array<string, mixed>
	 */
	public readonly array $sf_context;

	/**
	 * Create the error with a developer message, a code and its facts.
	 *
	 * @param string               $message    Developer message (log, diagnose file).
	 * @param string|null          $sf_code    Machine-readable code; null takes the subclass default.
	 * @param array<string, mixed> $sf_context Facts for the user-facing text.
	 */
	public function __construct( string $message, ?string $sf_code = null, array $sf_context = array() ) {
		parent::__construct( $message );
		$this->sf_code    = $sf_code ?? static::DEFAULT_CODE;
		$this->sf_context = $sf_context;
	}
}
