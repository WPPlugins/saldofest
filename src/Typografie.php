<?php
/**
 * Where a line break must not fall - bound where the plugin prints.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Number and unit („19 %“, „20 MB“, „50,00 €“, spelled out „1 Cent“, „19 Prozent“), section sign and number („§ 14“,
 * „Art. 138“, „Abs. 1 Satz 2“, „Buchstabe f“) and „z. B.“ stay on one line (DIN 5008): the space between them is a
 * no-break space. The rules are the website's
 * (`TypografieRegeln`, generated from the shared list of the repository); this class applies them on every surface
 * a person reads - the admin page and its notices, the order and product screens, the buyer's pages, the plugin's
 * mails and the flowing text of its PDFs.
 *
 * The plugin binds where it prints, never where it stores or transmits. The notes of an invoice go into the XML of
 * the e-invoice as they are, the booking text into the DATEV batch, the checklist sentences into the month state for
 * the service, and the CSV files, the personal data export and the logs keep the ordinary space: those are data whose
 * form a foreign standard or a reader fixes. A sentence in the source is written with the ordinary space as well -
 * a translation would lose a no-break space in a msgid, and nobody sees it there.
 *
 * Every place that prints goes through `drucken()` (HTML), `text()` (a mail, a label, a sentence for the script) or
 * a renderer's `fliesstext()` (PDF); a probe of the service tests holds the list of those places against the plugin's
 * hooks and calls.
 */
final class Typografie {

	/**
	 * Attributes whose value the admin script shows as text (the label of a button while its form is sent, the
	 * sentences of the month calculation). Every other attribute is no reading text and stays as it is.
	 *
	 * @var array<int, string>
	 */
	public const LESEATTRIBUTE = array(
		'data-sf-sperre',
		'data-sf-beginn',
		'data-sf-fehler',
	);

	/**
	 * The rules with the no-break space in place, built once.
	 *
	 * @var array<int, array{0: string, 1: string}>|null
	 */
	private static ?array $regeln = null;

	/**
	 * A text with its no-break spaces. Text that is not valid UTF-8 comes back unchanged.
	 *
	 * @param string $text Plain text (UTF-8).
	 */
	public static function text( string $text ): string {
		if ( null === self::$regeln ) {
			self::$regeln = array();
			foreach ( TypografieRegeln::REGELN as $regel ) {
				self::$regeln[] = array( $regel['muster'], str_replace( TypografieRegeln::PLATZHALTER, Money::NBSP, $regel['ersatz'] ) );
			}
		}
		$aus = $text;
		foreach ( self::$regeln as $regel ) {
			$aus = preg_replace( $regel[0], $regel[1], $aus );
			if ( null === $aus ) {
				return $text;
			}
		}
		return $aus;
	}

	/**
	 * HTML with its no-break spaces: only the text between the tags and the reading attributes change. Tags and their
	 * attributes stay byte for byte, and so does the content of scripts, styles, code, preformatted text and text
	 * areas.
	 *
	 * @param string $html HTML as printed.
	 */
	public static function html( string $html ): string {
		if ( '' === $html ) {
			return $html;
		}
		$ausser = '~<(' . implode( '|', TypografieRegeln::AUSSER_ELEMENTE ) . ')\b[\s\S]*?</\1>|<[^>]*>~i';
		if ( false === preg_match_all( $ausser, $html, $treffer, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$aus = '';
		$pos = 0;
		foreach ( $treffer[0] as $marke ) {
			$aus .= self::text( substr( $html, $pos, $marke[1] - $pos ) ) . self::leseattribute( $marke[0] );
			$pos  = $marke[1] + strlen( $marke[0] );
		}
		return $aus . self::text( substr( $html, $pos ) );
	}

	/**
	 * Print what a callback prints, bound. The callback escapes its own output where it prints it; the binding runs as
	 * the handler of the plugin's one output buffer and changes only the spaces between words - also when the callback
	 * throws. The buffer is opened and closed inside `Ausgabepuffer::durch()`, before this function returns.
	 *
	 * @param callable $ausgabe      Prints HTML.
	 * @param mixed    ...$argumente Its arguments.
	 */
	public static function drucken( callable $ausgabe, ...$argumente ): void {
		Ausgabepuffer::durch( array( self::class, 'puffer' ), $ausgabe, ...$argumente );
	}

	/**
	 * The output buffer's handler for `drucken()`: binds the buffered HTML.
	 *
	 * @param string $puffer What the callback printed.
	 */
	public static function puffer( string $puffer ): string {
		return self::html( $puffer );
	}

	/**
	 * The value of a reading attribute, bound; a tag without one comes back as it is.
	 *
	 * @param string $marke One tag, or an excluded element with its content.
	 */
	private static function leseattribute( string $marke ): string {
		if ( '<' !== substr( $marke, 0, 1 ) || 1 !== preg_match( '~^<[a-z]~i', $marke ) ) {
			return $marke;
		}
		foreach ( TypografieRegeln::AUSSER_ELEMENTE as $element ) {
			if ( 1 === preg_match( '~^<' . $element . '\b~i', $marke ) ) {
				return $marke;
			}
		}
		$muster = '~(\s(?:' . implode( '|', array_map( 'preg_quote', self::LESEATTRIBUTE ) ) . ')=")([^"]*)(")~';
		$neu    = preg_replace_callback(
			$muster,
			static function ( array $teil ): string {
				return $teil[1] . self::text( $teil[2] ) . $teil[3];
			},
			$marke
		);
		return null === $neu ? $marke : $neu;
	}
}
