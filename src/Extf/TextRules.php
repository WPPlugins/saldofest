<?php
/**
 * GENERATED - do not edit. Source: fixtures/extf/text-rules.json
 * Regenerate: node scripts/generate-shared-constants.mjs
 *
 * Befund A3-4, A3-9, A3-10: Drei Regeln, die beide Schreiber ANWENDEN muessen und die beide fuer sich hatten. Der Buchungstext kollabierte Leerraum mit /\s+/u in PCRE und /\s+/gu in ECMAScript - und die beiden Zeichenklassen sind NICHT dieselbe: PHP setzt mit /u auch PCRE2_UCP, und dann zaehlt PCRE das geschuetzte Leerzeichen, die typografischen Zwischenraeume, U+2028/2029 und U+0085 (NEL), aber nicht die Byte-Order-Mark U+FEFF; ECMAScript zaehlt U+FEFF, aber nicht U+0085. Eine Bestellnummer mit einem dieser beiden Zeichen ergab in den beiden Sprachen zwei verschiedene Zeilen. (Berichtigt am 17.10.2026, LGP-0265-007: Hier stand, PCRE zaehle unter /u nur die ASCII-Zwischenraeume - das gilt nur ohne UCP, und PHP setzt UCP seit jeher; php-src ext/pcre/php_pcre.c, Fall 'u'.) Der Steuersatz wurde einmal mit PHPs round() und einmal mit Math.round gerundet - round() rundet auf 15 signifikante Stellen vor, Math.round nicht, und genau darin gehen sie auseinander. Und ein zerlegt geschriebenes Umlaut-a (a + kombinierendes Trema) wurde zu 'a?', weil die kombinierende Marke in CP1252 kein Byte hat, obwohl das zusammengesetzte Zeichen eines hat.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * How a string is treated before it is written.
 */
final class TextRules {
	/**
	 * The whitespace class both writers collapse, as a PCRE character class
	 * body. PCRE's own \s under /u (PHP sets PCRE2_UCP) has U+0085 and not
	 * U+FEFF, ECMAScript's the other way round (LGP-0265-007) - so neither
	 * language's built-in class may be used.
	 */
	public const WHITESPACE_CLASS = '\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}-\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

	/** Significant decimal digits the rounding rule pre-rounds to. */
	public const ROUND_SIGNIFICANT_DIGITS = 15;

	/**
	 * Decomposed sequence => the precomposed character CP1252 can represent.
	 *
	 * @var array<string, string>
	 */
	public const PRECOMPOSE = array(
		"\u{0053}\u{030C}" => "\u{0160}",
		"\u{005A}\u{030C}" => "\u{017D}",
		"\u{0073}\u{030C}" => "\u{0161}",
		"\u{007A}\u{030C}" => "\u{017E}",
		"\u{0059}\u{0308}" => "\u{0178}",
		"\u{0041}\u{0300}" => "\u{00C0}",
		"\u{0041}\u{0301}" => "\u{00C1}",
		"\u{0041}\u{0302}" => "\u{00C2}",
		"\u{0041}\u{0303}" => "\u{00C3}",
		"\u{0041}\u{0308}" => "\u{00C4}",
		"\u{0041}\u{030A}" => "\u{00C5}",
		"\u{0043}\u{0327}" => "\u{00C7}",
		"\u{0045}\u{0300}" => "\u{00C8}",
		"\u{0045}\u{0301}" => "\u{00C9}",
		"\u{0045}\u{0302}" => "\u{00CA}",
		"\u{0045}\u{0308}" => "\u{00CB}",
		"\u{0049}\u{0300}" => "\u{00CC}",
		"\u{0049}\u{0301}" => "\u{00CD}",
		"\u{0049}\u{0302}" => "\u{00CE}",
		"\u{0049}\u{0308}" => "\u{00CF}",
		"\u{004E}\u{0303}" => "\u{00D1}",
		"\u{004F}\u{0300}" => "\u{00D2}",
		"\u{004F}\u{0301}" => "\u{00D3}",
		"\u{004F}\u{0302}" => "\u{00D4}",
		"\u{004F}\u{0303}" => "\u{00D5}",
		"\u{004F}\u{0308}" => "\u{00D6}",
		"\u{0055}\u{0300}" => "\u{00D9}",
		"\u{0055}\u{0301}" => "\u{00DA}",
		"\u{0055}\u{0302}" => "\u{00DB}",
		"\u{0055}\u{0308}" => "\u{00DC}",
		"\u{0059}\u{0301}" => "\u{00DD}",
		"\u{0061}\u{0300}" => "\u{00E0}",
		"\u{0061}\u{0301}" => "\u{00E1}",
		"\u{0061}\u{0302}" => "\u{00E2}",
		"\u{0061}\u{0303}" => "\u{00E3}",
		"\u{0061}\u{0308}" => "\u{00E4}",
		"\u{0061}\u{030A}" => "\u{00E5}",
		"\u{0063}\u{0327}" => "\u{00E7}",
		"\u{0065}\u{0300}" => "\u{00E8}",
		"\u{0065}\u{0301}" => "\u{00E9}",
		"\u{0065}\u{0302}" => "\u{00EA}",
		"\u{0065}\u{0308}" => "\u{00EB}",
		"\u{0069}\u{0300}" => "\u{00EC}",
		"\u{0069}\u{0301}" => "\u{00ED}",
		"\u{0069}\u{0302}" => "\u{00EE}",
		"\u{0069}\u{0308}" => "\u{00EF}",
		"\u{006E}\u{0303}" => "\u{00F1}",
		"\u{006F}\u{0300}" => "\u{00F2}",
		"\u{006F}\u{0301}" => "\u{00F3}",
		"\u{006F}\u{0302}" => "\u{00F4}",
		"\u{006F}\u{0303}" => "\u{00F5}",
		"\u{006F}\u{0308}" => "\u{00F6}",
		"\u{0075}\u{0300}" => "\u{00F9}",
		"\u{0075}\u{0301}" => "\u{00FA}",
		"\u{0075}\u{0302}" => "\u{00FB}",
		"\u{0075}\u{0308}" => "\u{00FC}",
		"\u{0079}\u{0301}" => "\u{00FD}",
		"\u{0079}\u{0308}" => "\u{00FF}",
	);

	/**
	 * Replace decomposed sequences by the precomposed character wherever
	 * CP1252 has one (Befund A3-10).
	 *
	 * Everything else is left exactly as it is: a decomposed character CP1252
	 * cannot represent either way becomes '?' further down, WITH a note on
	 * the companion sheet, and that is the honest outcome.
	 *
	 * @param string $text Input text.
	 */
	public static function precompose( string $text ): string {
		if ( '' === $text ) {
			return $text;
		}
		return strtr( $text, self::PRECOMPOSE );
	}

	/**
	 * Collapse runs of whitespace to a single space and trim (Befund A3-4).
	 *
	 * @param string $text Input text, valid UTF-8.
	 */
	public static function collapse_whitespace( string $text ): string {
		$collapsed = preg_replace( '/[' . self::WHITESPACE_CLASS . ']+/u', ' ', $text );
		if ( null === $collapsed ) {
			// Not valid UTF-8: the caller is responsible for scrubbing first
			// (Befund A3-6). Returning the input unchanged is honest; an
			// empty string would silently delete the booking text.
			return $text;
		}
		return trim( $collapsed, ' ' );
	}

	/**
	 * Round half away from zero, after pre-rounding to
	 * ROUND_SIGNIFICANT_DIGITS significant digits (Befund A3-9, R3-04).
	 *
	 * The pre-rounding is WRITTEN OUT here instead of being left to the
	 * interpreter. Up to PHP 8.3 round() did it by itself, and this function
	 * only had to name the rule; 8.4 removed it, and the same order then
	 * produced two different files depending on the PHP version of the shop
	 * - 1999.4999999999998 IS 1999.5, and on 8.4 it became 1999. Math.round
	 * does neither half of the rule, which is why the TypeScript twin spells
	 * it out as well.
	 *
	 * Every caller that turns a float into a written or transmitted value
	 * goes through here; a bare round() anywhere near the writer is a defect
	 * by construction, and TextRulesTest checks for one.
	 *
	 * BEFUND A03a-01: der Formatbuchstabe ist %H, nicht %G. Die beiden tun
	 * dasselbe bis auf EINEN Unterschied: %G schreibt das Dezimaltrennzeichen
	 * der LOCALE, %H immer den Punkt. Unter einer Komma-Locale - und die ist
	 * auf einem deutschen Shop das Naheliegende - wurde aus 213,49999999999997
	 * die Zeichenkette "213,5", und (float) "213,5" ist in PHP 213. Aus der
	 * Vorrundung wurde eine Abschneidung: Feld 41 las 02,13 statt 02,14, und
	 * die Gewichte der Steueraufteilung wurden abgeschnitten, sodass ein Cent
	 * zwischen zwei Erloeskonten wandert. Gemessen mit erzeugter de_DE-Locale:
	 * %G ergibt 213, %H ergibt 214. Der TypeScript-Zwilling (toPrecision) war
	 * nie betroffen - zwei Dateien, zwei Wahrheiten.
	 *
	 * Ueber die ganze Fixture-Tabelle und 316 Werte auf 8.1 und 8.4 ist %H
	 * zeichengleich zu %G unter der C-Locale: an den ausgelieferten Dateien
	 * aendert sich nichts.
	 *
	 * @param float $value Value to round.
	 */
	public static function round_half_away_from_zero( float $value ): int {
		$pre = (float) sprintf( '%.' . self::ROUND_SIGNIFICANT_DIGITS . 'H', $value );
		return (int) round( $pre );
	}
}
