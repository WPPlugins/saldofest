<?php
/**
 * Belegfeld-1 cleaning (Blaupause 5.2, deterministic).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Deterministic cleaning of document reference values for Belegfeld 1.
 *
 * Allowed characters follow the blueprint's normative fixture expectation
 * (letters, digits and $ & % * + - /; underscore maps to '-', see
 * DECISIONS.md #11); the result always satisfies the official field regex
 * ^["][\w$&%*+\-\/]{0,36}["]$.
 */
final class Belegfeld {

	public const MAX_LENGTH = 36;

	/**
	 * Zeichen, die man nicht sieht und die deshalb keine Stelle der Nummer sind (LGP-0207-006): weiches Trennzeichen,
	 * Nullbreiten-Leerzeichen, -Nichtverbinder und -Verbinder, Wortverbinder, Byte-Order-Mark. Als PCRE-Klassenkoerper;
	 * Zwilling `UNSICHTBAR` in saas/lib/extf/belegfeld.ts.
	 */
	public const UNSICHTBAR = '\x{00AD}\x{200B}-\x{200D}\x{2060}\x{FEFF}';

	/**
	 * Clean a reference AND record it if it changed (Befund A3-1).
	 *
	 * `clean()` returns `changed`, and the pipeline dropped it - so the
	 * export service re-derived the same fact from a NARROWER set of orders
	 * than the pipeline actually wrote, and a prior-month parent's sanitised
	 * number never reached the sheet (Befund A1-17). One producer, and this
	 * is the only reader of `changed`.
	 *
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $notes    Collector, by reference.
	 * @param string                                                          $raw      Raw reference.
	 * @param string                                                          $fallback Fallback when cleaning empties it.
	 * @param string                                                          $source   order|refund|payout|decision.
	 * @param array<string, int>|null                                         $index    Schluesselindex des Aufrufers zu `$notes` (LGP-2304-001), oder null.
	 */
	public static function clean_into( array &$notes, string $raw, string $fallback, string $source, ?array &$index = null ): string {
		$result = self::clean( $raw, $fallback );
		if ( ! $result['changed'] ) {
			return $result['value'];
		}

		/*
		 * LGP-2304-001, LGP-1000-003: Hier lief vor jedem Eintrag eine Schleife ueber ALLE Notizen - ueber einen Monat
		 * gerufen quadratisch: 20 000 bereinigte Nummern 11 s, 40 000 schon 55 s, in der Web-Anfrage des Haendlers. Mit
		 * einem Schluesselindex (roh, NUL, bereinigt) -> Stelle ist es eine Frage je Eintrag. Der Index gehoert dem
		 * Aufrufer, der die Notizen fuehrt; er wird an der Stelle gegengeprueft, auf die er zeigt, sodass ein Index, der
		 * zu einer anderen Liste gehoert, nie einen Eintrag unterschlaegt - schlimmstenfalls steht er zweimal da, und
		 * `LinePipeline::merge_cleaned_refs()` fasst zusammen. Ohne Index bleibt die alte Suche.
		 */
		$schluessel = $raw . "\0" . $result['value'];
		if ( null === $index ) {
			foreach ( $notes as $note ) {
				if ( $note['raw'] === $raw && $note['cleaned'] === $result['value'] ) {
					return $result['value'];
				}
			}
		} elseif ( isset( $index[ $schluessel ] ) ) {
			$stelle = $index[ $schluessel ];
			if ( isset( $notes[ $stelle ] ) && $notes[ $stelle ]['raw'] === $raw && $notes[ $stelle ]['cleaned'] === $result['value'] ) {
				return $result['value'];
			}
		}
		$notes[] = array(
			'raw'     => $raw,
			'cleaned' => $result['value'],
			'source'  => $source,
		);
		if ( null !== $index ) {
			$index[ $schluessel ] = array_key_last( $notes );
		}
		return $result['value'];
	}

	/**
	 * Ob ein Wert unveraendert ins Belegfeld 1 passt (Paket 4, LGP-0418-009).
	 *
	 * Fuer eine Pruefung, die nichts schreibt, sondern einen Wert ablehnt, den `clean()` aendern wuerde - das Muster der
	 * Rechnungsnummer. Sie liest den bereinigten Wert nicht, also gibt es nichts offenzulegen.
	 *
	 * @param string $raw Der Wert.
	 */
	public static function passt( string $raw ): bool {
		return '' !== $raw && self::clean( $raw, '' )['value'] === $raw;
	}

	/**
	 * Clean a raw reference into a valid Belegfeld-1 value.
	 *
	 * @param string $raw      Raw reference (order number, payout reference ...).
	 * @param string $fallback Value used when cleaning yields an empty string
	 *                         (Blaupause 5.2 step 5, e.g. "B{woo_order_id}").
	 * @return array{value: string, changed: bool}
	 */
	public static function clean( string $raw, string $fallback ): array {
		// Step 0: a decomposed character is the same character (Befund
		// A03a-06). "a" plus U+0308 ist derselbe Buchstabe wie "ä" - der
		// Buchungstext weiss das seit jeher (`BookingText` ruft
		// `precompose()`), der Belegbezeichner wusste es nicht: Schritt 1
		// fand kein "ä", Schritt 2 machte aus dem Zeichen darüber ein '-',
		// und dieselbe Bestellnummer stand im Buchungstext als "Müller" und
		// im Belegfeld als "Mu-ller". Ein Mac schreibt so.
		$value = TextRules::precompose( $raw );
		// Step 0b: unsichtbare Zeichen verschwinden (LGP-0207-006). Ein
		// Nullbreiten-Leerzeichen oder ein weiches Trennzeichen, das ein
		// Haendler beim Kopieren eines Praefixes mitnimmt, wurde in Schritt 2
		// zu „-": Aus der Nummer, die im Shop „1001" aussieht, wurde in DATEV
		// „10-01". Sie sind kein Zeichen der Nummer, also fallen sie weg.
		$value = (string) preg_replace( '/[' . self::UNSICHTBAR . ']/u', '', $value );
		// Step 1: transliterate umlauts and sharp s.
		$value = strtr( $value, TranslitMap::BELEGFELD );
		// Step 1b: jeder andere lateinische Buchstabe wird sein ASCII-Grund-
		// buchstabe (LGP-6004-011). Bis zum 17.10.2026 kannte dieser Schritt
		// nur die deutsche Tabelle, und Schritt 2 machte aus jedem anderen
		// Buchstaben ein „-": „Śliwka" stand im Buchungstext derselben Zeile
		// als „Sliwka", im Belegfeld als „liwka". Dieselbe Rueckfalltabelle
		// wie der Buchungstext, dazu die CP1252-Buchstaben (é, ñ, æ), die der
		// Buchungstext behalten darf, das Belegfeld aber nicht.
		$value = strtr( $value, TranslitMap::CP1252_FALLBACK );
		$value = strtr( $value, TranslitMap::BELEGFELD_LATIN );
		// Step 2: every disallowed character becomes '-'.
		$value = (string) preg_replace( '/[^A-Za-z0-9$&%*+\-\/]/u', '-', $value );
		// Step 2b: no '-' at either end (Befund A03a-05), and no '+' in front
		// (LGP-5201-006).
		//
		// Die Bereinigung erzeugte die Striche SELBST: „#1001" wurde zu
		// „-1001", „=SUM(A1)" zu „-SUM-A1-". Ein führendes Minus in einem
		// Feld, das eine Buchhaltungssoftware liest, sieht aus wie ein
		// Vorzeichen, und ein nachlaufendes ist ein Rest ohne Bedeutung.
		//
		// Das Plus stand hier als „dieselbe Regel, die R3-S4 schon kennt" -
		// eine Regel, die es nirgends gab. Ein „+" ist in Belegfeld 1 erlaubt
		// und kam deshalb ungeschuetzt durch: „+1+1" stand so in der Datei,
		// und eine Tabellenkalkulation liest eine Zelle, die mit „+" beginnt,
		// als Formel (OWASP CSV Injection). Vorn faellt es weg, innen bleibt es.
		//
		// VOR dem Zusammenfassen, weil Schritt 2 selbst Läufe erzeugt
		// („##1001"): Danach wäre der Lauf-Teil dieser Regel unerreichbar.
		$value = rtrim( ltrim( $value, '+-' ), '-' );
		// Step 3: collapse runs of '-'.
		$value = (string) preg_replace( '/-{2,}/', '-', $value );
		// Step 4: cut to the maximum length - und der Schnitt kann einen Rand
		// erzeugen, den es vorher nicht gab. Genau EINEN: Laeufe gibt es nach
		// Schritt 3 keine mehr.
		$value = rtrim( substr( $value, 0, self::MAX_LENGTH ), '-' );
		// Step 5: empty result falls back to the synthetic reference.
		if ( '' === $value ) {
			$value = $fallback;
		}
		return array(
			'value'   => $value,
			'changed' => $value !== $raw,
		);
	}
}
