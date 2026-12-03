<?php
/**
 * Buchungstext cleaning (Befund A-10) - twin of saas/lib/extf/booking-text.ts.
 *
 * The booking text is "Bestellung {Nummer}", and the order number is freely
 * settable in WooCommerce through a filter, which many invoicing plugins
 * use. Two things went wrong with that: a CR or LF inside the number split
 * the row into two physical lines and made the file unusable from that point
 * on, and a text over 60 characters aborted the ENTIRE month export with an
 * English developer message instead of shortening it.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Makes any string safe as a Buchungstext.
 */
final class BookingText {

	/**
	 * DATEV field 14 holds at most 60 characters.
	 */
	public const MAX_LENGTH = 60;

	/**
	 * Every booking text the plugin writes into field 14, as a `sprintf` pattern. The line pipeline builds its
	 * texts from these and the settings page shows them (`muster_anzeige()`), so the page cannot describe a text
	 * the export does not write.
	 *
	 * @var array<string, string>
	 */
	public const MUSTER = array(
		'bestellung'           => 'Bestellung %s',
		'bestellung_oss'       => 'Bestellung %s OSS %s',
		'bestellung_steuer'    => 'Bestellung %s Steuer %s',
		'gutscheinverkauf'     => 'Gutscheinverkauf Bestellung %s',
		'gutscheineinloesung'  => 'Gutscheineinlösung Bestellung %s',
		// A refund names the id under which WooCommerce shows it at the order ("%s" with its trailing space, or empty
		// when the snapshot has none), then the order - and, like the order's own line, what kind of line it is.
		'erstattung'           => 'Erstattung %szu Bestellung %s',
		'erstattung_gutschein' => 'Erstattung %sGutschein zu Bestellung %s',
		'erstattung_oss'       => 'Erstattung %szu Bestellung %s OSS %s',
		'erstattung_steuer'    => 'Erstattung %szu Bestellung %s Steuer %s',
	);

	/**
	 * The patterns in words, with named placeholders, for the settings page - one line per pattern, in the order of
	 * `MUSTER`.
	 *
	 * @return array<int, string>
	 */
	public static function muster_anzeige(): array {
		$nummer  = '{' . __( 'Bestellnummer', 'saldofest' ) . '}';
		$land    = '{' . __( 'Land', 'saldofest' ) . '}';
		$kennung = '{' . __( 'Kennung', 'saldofest' ) . '} ';
		$werte   = array(
			'bestellung'           => array( $nummer ),
			'bestellung_oss'       => array( $nummer, $land ),
			'bestellung_steuer'    => array( $nummer, $land ),
			'gutscheinverkauf'     => array( $nummer ),
			'gutscheineinloesung'  => array( $nummer ),
			'erstattung'           => array( $kennung, $nummer ),
			'erstattung_gutschein' => array( $kennung, $nummer ),
			'erstattung_oss'       => array( $kennung, $nummer, $land ),
			'erstattung_steuer'    => array( $kennung, $nummer, $land ),
		);
		$zeilen  = array();
		foreach ( self::MUSTER as $name => $muster ) {
			$zeilen[] = vsprintf( $muster, $werte[ $name ] );
		}
		return $zeilen;
	}

	/**
	 * Ein Beleginfo-Inhalt (Felder 22, 24, … 36) haelt hoechstens 210 Zeichen (Paket 3, LGP-0221-011, [824]).
	 */
	public const BELEGINFO_MAX_LENGTH = 210;

	/**
	 * Control characters become spaces, runs of whitespace collapse, and the
	 * result is cut to 60 characters.
	 *
	 * Shortening is silent on purpose: the booking is identified by Belegfeld
	 * 1, not by the text, so a shortened text costs nothing - while refusing
	 * to write the month costs the customer the export.
	 *
	 * Paket 3 (LGP-0221-011, [824]): Dieselbe Regel fuer jeden Freitext der Zeile - die Beleginfo traegt die Bestellnummer
	 * und die Kennung der Zahlung aus dem Shop, frei setzbar wie der Buchungstext, mit 210 statt 60 Zeichen.
	 *
	 * @param string $raw Raw text.
	 * @param int    $max Hoechstens so viele Zeichen in der Datei (CP1252-Breite).
	 */
	public static function clean( string $raw, int $max = self::MAX_LENGTH ): string {
		// Befund A3-6: the byte-level fallback below used to be undone one
		// line later. `preg_replace` with /u returns NULL on invalid UTF-8,
		// and `(string) null` is "" - so a text this branch had just rescued
		// was wiped out silently, and the Buchungstext vanished from the
		// file without a word. Invalid input is repaired ONCE, here, at the
		// boundary: mb_scrub replaces every invalid sequence with U+FFFD,
		// which CP1252 cannot map either - it becomes '?' with a note on the
		// companion sheet, which is the honest outcome and the same one the
		// TypeScript twin reaches.
		// Befund A03a-02: `Cp1252::scrub()` statt `mb_scrub()` - die Vorgabe
		// von `mbstring.substitute_character` ist das ASCII-Fragezeichen, und
		// das haette der Zeichensammler nie gesehen.
		$text    = mb_check_encoding( $raw, 'UTF-8' ) ? $raw : Cp1252::scrub( $raw );
		$without = (string) preg_replace( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', ' ', $text );
		// Befund A3-4: `\s` is not the same class in the two languages - PCRE
		// under /u (with UCP, as PHP sets it) has U+0085 and not U+FEFF,
		// ECMAScript the other way round (LGP-0265-007). Both sides collapse
		// the union of the two, from one generated class - a no-break space in an order number used to produce two
		// different rows depending on which edition wrote the file.
		//
		// Befund A3-10: composing happens BEFORE the length cut, because a
		// decomposed "a" plus a combining diaeresis is two code points and
		// one character, and CP1252 has a byte for the composed character
		// but none for the mark - the file used to read "Ma?rz".
		$collapsed = TextRules::precompose( TextRules::collapse_whitespace( $without ) );
		// LGP-0221-004: gemessen wird, was in die Datei kommt - das grosse Eszett wird dort „SS“, zwei Bytes.
		if ( Cp1252::breite( $collapsed ) > $max ) {
			return Cp1252::kuerze_auf_breite( $collapsed, $max );
		}
		return $collapsed;
	}
}
