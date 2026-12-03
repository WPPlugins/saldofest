<?php
/**
 * Deterministic Windows-1252 encoder (Blaupause 5.1, DECISIONS.md #3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Encodes UTF-8 text to CP1252 bytes without relying on platform iconv
 * behavior. Characters outside CP1252 are transliterated via the shared
 * table; anything else becomes '?' and is reported to the caller.
 */
final class Cp1252 {

	/**
	 * Unicode codepoint => CP1252 byte for the 0x80-0x9F block.
	 *
	 * @var array<int, int>
	 */
	private const SPECIALS = array(
		0x20AC => 0x80, // EURO SIGN.
		0x201A => 0x82,
		0x0192 => 0x83,
		0x201E => 0x84,
		0x2026 => 0x85,
		0x2020 => 0x86,
		0x2021 => 0x87,
		0x02C6 => 0x88,
		0x2030 => 0x89,
		0x0160 => 0x8A,
		0x2039 => 0x8B,
		0x0152 => 0x8C,
		0x017D => 0x8E,
		0x2018 => 0x91,
		0x2019 => 0x92,
		0x201C => 0x93,
		0x201D => 0x94,
		0x2022 => 0x95,
		0x2013 => 0x96,
		0x2014 => 0x97,
		0x02DC => 0x98,
		0x2122 => 0x99,
		0x0161 => 0x9A,
		0x203A => 0x9B,
		0x0153 => 0x9C,
		0x017E => 0x9E,
		0x0178 => 0x9F,
	);

	/**
	 * Wie viele Bytes ein Text in CP1252 wird (LGP-0221-004).
	 *
	 * Bis zum 17.10.2026 ersetzte die Rueckfalltabelle jedes Zeichen durch genau eines, und Zeichen waren Bytes. Das
	 * grosse Eszett ẞ wird „SS“ - zwei Bytes aus einem Zeichen. Ein Buchungstext, der mit 60 Zeichen passte, haette in
	 * Feld 14 mit 61 gestanden. Gemessen wird deshalb, was geschrieben wird. Zwilling `breite()` in cp1252.ts.
	 *
	 * @param string $utf8 UTF-8-Text.
	 */
	public static function breite( string $utf8 ): int {
		$breite = 0;
		foreach ( mb_str_split( $utf8, 1, 'UTF-8' ) as $ch ) {
			$breite += isset( TranslitMap::CP1252_FALLBACK[ $ch ] ) ? strlen( TranslitMap::CP1252_FALLBACK[ $ch ] ) : 1;
		}
		return $breite;
	}

	/**
	 * Ein Text, gekuerzt auf hoechstens `$max` CP1252-Bytes - zeichenweise, ohne ein Zeichen zu teilen.
	 *
	 * @param string $utf8 UTF-8-Text.
	 * @param int    $max  Hoechstens so viele Bytes.
	 */
	public static function kuerze_auf_breite( string $utf8, int $max ): string {
		$aus    = '';
		$breite = 0;
		foreach ( mb_str_split( $utf8, 1, 'UTF-8' ) as $ch ) {
			$w = isset( TranslitMap::CP1252_FALLBACK[ $ch ] ) ? strlen( TranslitMap::CP1252_FALLBACK[ $ch ] ) : 1;
			if ( $breite + $w > $max ) {
				break;
			}
			$aus    .= $ch;
			$breite += $w;
		}
		return $aus;
	}

	/**
	 * Das Zeichen, hinter dem auf einem Bildschirmsatz das ZIEL steht
	 * (Befund A03b-01). Einmal benannt, damit nicht zwei Stellen raten.
	 */
	public const DESTINATION_MARK = '→';

	/**
	 * A screen sentence without its destination tail (Befund A03b-01).
	 *
	 * Die Bildschirmsätze der Prüfliste enden mit einem Ziel:
	 * „… → Einstellungen · Erlöskonten". Auf dem Bildschirm ist das ein Weg.
	 * Auf dem Begleitblatt ist es ein Pfeil, den CP1252 nicht kennt — er wird
	 * zu `?`, und das Blatt meldet ihn im Abschnitt „Zeichen" als nicht
	 * darstellbares Zeichen DER DATEN. Auf dem ersten echten Dienst-Blatt
	 * stand deshalb „? Einstellungen".
	 *
	 * Ein Blatt, das die Kanzlei liest, hat ohnehin keinen Weg zu den
	 * Einstellungen des Shops. Der Satz endet dort vor dem Pfeil — dieselbe
	 * Normalisierung, die der Paritätswächter seit jeher kennt.
	 *
	 * @param string $sentence Screen sentence.
	 */
	public static function without_destination( string $sentence ): string {
		$cut = mb_strpos( $sentence, self::DESTINATION_MARK, 0, 'UTF-8' );
		return false === $cut ? $sentence : rtrim( mb_substr( $sentence, 0, $cut, 'UTF-8' ) );
	}

	/**
	 * Ein Text fuer eine gedruckte Seite: jedes Steuerzeichen (C0, DEL, C1) ein Leerzeichen (Paket 3, LGP-0326-002,
	 * DECISIONS [824]).
	 *
	 * `encode()` laesst Zeichen bis 0x7F unveraendert durch - richtig fuer die DATEV-Datei, deren Zeilen auf CRLF enden.
	 * Auf einer PDF-Seite aber wird ein Tabulator, ein Zeilenumbruch oder ein anderes Steuerzeichen in einem Kaeufer-,
	 * Shop- oder Zahlartnamen zum Steuerbyte im Inhaltsstrom: Die eingebettete Schrift hat dafuer keine Glyphe, die Seite
	 * zeigt auf `.notdef` (PDF/A verbietet das, ISO 19005-2/-3, 6.2.11.8), und `Cell()` rechnet mit einer Breite, die nie
	 * gedruckt wird. Beide Begleitblaetter schicken jeden Text hierdurch, bevor sie kodieren (Dienst: `ohneSteuerzeichen`).
	 *
	 * `$zeilen` laesst den Zeilenumbruch `\n` stehen - fuer einen Absatz, dessen Umbrueche gewollt sind und den
	 * `MultiCell()` an ihnen bricht (die Zahlungsbedingungen einer Rechnung). Ein `\r` davor faellt dann weg.
	 *
	 * @param string $utf8   UTF-8-Text.
	 * @param bool   $zeilen Ob Zeilenumbrueche bleiben.
	 */
	public static function ohne_steuerzeichen( string $utf8, bool $zeilen = false ): string {
		if ( $zeilen ) {
			$utf8 = str_replace( array( "\r\n", "\r" ), "\n", $utf8 );
		}
		$ohne = preg_replace(
			$zeilen ? '/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u' : '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u',
			' ',
			$utf8
		);
		if ( null !== $ohne ) {
			return $ohne;
		}
		// Ungueltiges UTF-8 laesst `preg_replace` mit /u scheitern. Dann byteweise: C0 und DEL sind in UTF-8 immer einzelne
		// Bytes; die ungueltigen Folgen repariert `encode()` danach (U+FFFD, „Ungültige Zeichen in den Daten“).
		return (string) preg_replace( $zeilen ? '/[\x00-\x09\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', ' ', $utf8 );
	}

	/**
	 * A character as its Unicode name, `U+2192` (Befund A03b-01).
	 *
	 * Der Satz ueber ein nicht darstellbares Zeichen darf dieses Zeichen
	 * nicht ENTHALTEN. Sonst geht er selbst durch den Kodierer, wird selbst
	 * zu `?`, und meldet sich selbst als nicht darstellbares Zeichen DER
	 * DATEN - auf dem ersten echten Dienst-Blatt stand deshalb
	 * "? Einstellungen".
	 *
	 * @param string $char One UTF-8 character.
	 */
	public static function codepoint( string $char ): string {
		return sprintf( 'U+%04X', mb_ord( $char, 'UTF-8' ) );
	}

	/**
	 * Ungueltiges UTF-8 wird zu U+FFFD statt still zu verschwinden
	 * (Befund A03a-02).
	 *
	 * `mb_scrub()` ersetzt mit dem GLOBALEN Ersatzzeichen, und das ist in
	 * PHP standardmaessig `?` - genau das Zeichen, das der Kodierer danach
	 * fuer ein nicht abbildbares Zeichen setzt. Beide Faelle sahen gleich
	 * aus, und das Blatt konnte sie nicht mehr trennen. U+FFFD ist
	 * unterscheidbar, und die Einstellung wird zurueckgegeben, wie sie war.
	 * U+FFFD hat in CP1252 kein Byte und geht denselben Weg wie jedes andere
	 * nicht darstellbare Zeichen: gesammelt, gemeldet, als `'?'` geschrieben.
	 *
	 * @param string $utf8 Beliebige Bytes.
	 */
	public static function scrub( string $utf8 ): string {
		$previous = mb_substitute_character();
		mb_substitute_character( 0xFFFD );
		$clean = mb_scrub( $utf8, 'UTF-8' );
		mb_substitute_character( $previous );
		return $clean;
	}

	/**
	 * UTF-8 nach CP1252, mit einer Liste dessen, was nicht ging.
	 *
	 * Zwei Sammler, weil es zwei Dinge sind (Befund A09-07):
	 *
	 * * `$unmappable` — das Zeichen hat kein Byte und wird zu `?`. Der
	 *   Leser sieht, dass etwas fehlt.
	 * * `$transliterated` — das Zeichen hat kein Byte und wird durch einen
	 *   ÄHNLICHEN Buchstaben ersetzt (`Ł` → `L`, `ź` → `z`, geteilte
	 *   Tabelle). Der Leser sieht **nichts**: Auf der gedruckten Rechnung
	 *   steht ein Name in anderer Schreibweise, und bis zum 14.09.2026
	 *   erfuhr das niemand.
	 *
	 * LGP-0332-001: Hier stand, der Zwilling im Dienst habe den zweiten
	 * Sammler nicht, „und das ist kein Versehen: Dort entsteht keine
	 * gedruckte Seite“. Das stimmt nicht - der Dienst druckt das
	 * Begleitblatt mit derselben stillen Umschreibung. Gesammelt wird der
	 * zweite Sammler von der Rechnung (PdfRenderer) und von beiden
	 * Begleitblaettern, die jede Umschreibung unter „Zeichen“ nennen - das
	 * des Plugins seit [821], das des Dienstes seit [824] (`cp1252Text()`
	 * mit seinem dritten Sammler).
	 *
	 * @param string            $utf8           UTF-8-Text.
	 * @param array<int,string> $unmappable     Sammler: Zeichen ohne Byte.
	 * @param array<int,string> $transliterated Sammler: Zeichen, die ein ähnlicher Buchstabe ersetzt.
	 */
	public static function encode( string $utf8, array &$unmappable = array(), array &$transliterated = array() ): string {
		// Befund A3-6 and A3-10, defensively: every caller cleans first, but
		// this is the last place before bytes. Invalid UTF-8 is repaired to
		// U+FFFD rather than silently dropped, and a decomposed character
		// becomes the precomposed one wherever CP1252 has a byte for it.
		if ( ! mb_check_encoding( $utf8, 'UTF-8' ) ) {
			$utf8 = self::scrub( $utf8 );
		}
		$utf8 = TextRules::precompose( $utf8 );
		// Befund A1-06: this used to split the WHOLE file into an array with
		// one PHP string per character before it encoded anything - on the
		// 1.000-order measurement a batch of roughly a megabyte, so about a
		// million array entries, and the run peaked at 182 MB where the
		// promise of 8.2 is 64 MB extra on a host capped at 128M.
		//
		// A booking batch is ASCII almost everywhere, and ASCII IS CP1252.
		// So only the non-ASCII runs are looked at character by character;
		// PHP moves everything between them in one piece. Byte-for-byte the
		// same output - the golden fixtures compare bytes, not strings.
		$encoded = preg_replace_callback(
			'/[^\x00-\x7F]+/u',
			static function ( array $chunk ) use ( &$unmappable, &$transliterated ): string {
				$out = '';
				foreach ( mb_str_split( $chunk[0], 1, 'UTF-8' ) as $ch ) {
					$out .= self::encode_char( $ch, $unmappable, $transliterated );
				}
				return $out;
			},
			$utf8
		);
		if ( null !== $encoded ) {
			return $encoded;
		}
		// Unreachable since the scrub above: preg only gives up on invalid
		// UTF-8. Kept as the last line of defence, and it now produces the
		// same bytes as the fast path rather than a different answer - and
		// the same two collectors (LGP-0332-001: the second one was missing
		// here, so a transliteration on this path was silent again).
		$out = '';
		foreach ( mb_str_split( $utf8, 1, 'UTF-8' ) as $ch ) {
			$out .= self::encode_char( $ch, $unmappable, $transliterated );
		}
		return $out;
	}

	/**
	 * Encode a single UTF-8 character.
	 *
	 * Befund P-8-021: Die beiden Sammler standen hier als `string[]` und eine
	 * Zeile weiter oben, in `encode()`, als `array<int, string>` - fuer einen
	 * statischen Pruefer `array<int|string, string>` gegen `array<int,
	 * string>`. Bei einem Referenzparameter ist das kein Haarspalten: Der
	 * Aufgerufene darf hineinschreiben, also gilt sein Typ. Gefuellt werden
	 * beide nur mit `[] =`, also ist die engere Angabe die richtige, und der
	 * Widerspruch stand auf der falschen Seite.
	 *
	 * @param string            $ch             One UTF-8 character.
	 * @param array<int,string> $unmappable     Collector for replaced characters.
	 * @param array<int,string> $transliterated Collector for characters a similar letter replaced (A09-07).
	 * @return string One or more CP1252 bytes.
	 */
	private static function encode_char( string $ch, array &$unmappable, array &$transliterated = array() ): string {
		$cp = mb_ord( $ch, 'UTF-8' );
		if ( $cp <= 0x7F ) {
			return chr( $cp );
		}
		if ( isset( self::SPECIALS[ $cp ] ) ) {
			return chr( self::SPECIALS[ $cp ] );
		}
		if ( $cp >= 0xA0 && $cp <= 0xFF ) {
			return chr( $cp );
		}
		$fallback = TranslitMap::CP1252_FALLBACK[ $ch ] ?? null;
		if ( null !== $fallback ) {
			// Befund A09-07: Das hier geschah STILL. „Włocławek" wurde auf
			// der gedruckten Rechnung zu „Wloclawek" - ein anderer Name auf
			// einem Beleg, und niemand erfuhr es. Fallbacks are plain ASCII
			// by construction.
			if ( ! in_array( $ch, $transliterated, true ) ) {
				$transliterated[] = $ch;
			}
			return $fallback;
		}
		if ( ! in_array( $ch, $unmappable, true ) ) {
			$unmappable[] = $ch;
		}
		return '?';
	}
}
