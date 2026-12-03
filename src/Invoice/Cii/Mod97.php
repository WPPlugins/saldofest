<?php
/**
 * ISO/IEC 7064 MOD 97-10 - the check-digit procedure behind both the
 * Leitweg-ID and the IBAN.
 *
 * It stood once, private inside `LeitwegId`, with the comment "IBAN-style
 * chunking" above it. When Befund A5-8 asked for IBAN validation, the choice
 * was a second copy of the same nine lines or one home for them. This repo
 * has spent eight patterns on that question and answers it the same way
 * every time: one source, two callers.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

defined( 'ABSPATH' ) || exit;

/**
 * Pure arithmetic. Knows nothing about what the digits mean.
 */
final class Mod97 {

	/**
	 * Replace letters by their alphabet position (A=10 .. Z=35), keep digits.
	 *
	 * @param string $value Alphanumeric input, case-insensitive.
	 */
	public static function digits( string $value ): string {
		$out = '';
		foreach ( str_split( strtoupper( $value ) ) as $char ) {
			if ( $char >= 'A' && $char <= 'Z' ) {
				$out .= (string) ( ord( $char ) - ord( 'A' ) + 10 );
			} else {
				$out .= $char;
			}
		}
		return $out;
	}

	/**
	 * Modulo 97 over an arbitrarily long digit string, in seven-digit
	 * chunks - so no value ever leaves the range of a native integer and the
	 * plugin needs no bcmath.
	 *
	 * BEFUND P-8-002: DIE ZUSICHERUNG STAND NIRGENDS. `$remainder . $chunk`
	 * ist eine Zeichenkette, und `%` auf einer nicht-numerischen Zeichenkette
	 * ist in PHP 8 ein `TypeError`. Heute kann das nicht passieren - beide
	 * echten Aufrufer pruefen vorher die Gestalt (`LeitwegId::looks_like()`
	 * mit `^\d{2,12}(-[A-Za-z0-9]{1,30})?-\d{2}$`, `Identifiers::iban_is_valid()`
	 * mit seinem eigenen Muster) -, aber diese Methode ist `public static`,
	 * sie sieht den Pfad der Leitweg-ID, und `check_digit()` daneben prueft
	 * gar nichts.
	 *
	 * Die Wandlung wandert nach innen, damit nie eine Zeichenkette in das
	 * Modulo geht (hoechstens neun Ziffern, passt immer in einen nativen
	 * Integer) - und weil das aus einem lauten Abbruch sonst ein stilles
	 * Falschrechnen machte, sagt die Methode ihre Bedingung jetzt selbst.
	 * Bei einer Pruefziffer ist eine falsche Zahl schlimmer als ein Halt.
	 *
	 * @param string $digits Digit string.
	 * @throws \InvalidArgumentException Wenn die Eingabe keine reine Ziffernfolge ist.
	 */
	public static function remainder( string $digits ): int {
		if ( '' !== $digits && ! ctype_digit( $digits ) ) {
			throw new \InvalidArgumentException( 'mod97_not_digits' );
		}
		$remainder = 0;
		foreach ( str_split( $digits, 7 ) as $chunk ) {
			$remainder = (int) ( $remainder . $chunk ) % 97;
		}
		return $remainder;
	}
}
