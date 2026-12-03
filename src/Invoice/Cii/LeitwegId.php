<?php
/**
 * Leitweg-ID structure and check-digit validation (frozen procedure from
 * fixtures/einvoice/leitweg-id-pruefziffer.md; KoSIT spec v2.0.2).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

defined( 'ABSPATH' ) || exit;

/**
 * Pure validator: pattern check plus ISO/IEC 7064 MOD 97-10.
 *
 * Paket 4 (LGP-1010-010): Hier stand, eine fehlgeschlagene Pruefung halte nie eine Rechnung an. Sie haelt sie an -
 * `XRechnungRules::check_buyer_reference()` meldet eine Leitweg-ID mit falscher Pruefziffer, und die XRechnung entsteht
 * nicht (DECISIONS [43]); in der Monatspruefliste steht dieselbe Nummer als gelber Hinweis G6.
 *
 * Paket 4 (LGP-5152-006): Genauer - es entsteht GAR KEINE Rechnung, auch die ZUGFeRD-Rechnung nicht. Der Befund ist
 * F-E01 (`Issuer`): keine Nummer, kein Versand, der Satz steht an der Bestellung, bis die Nummer dort korrigiert und die
 * Rechnung erneut ausgestellt ist. Wer hier „nie blockierend“ liest und weiterbaut, baut gegen das Produkt.
 */
final class LeitwegId {

	/**
	 * Whether the given Leitweg-ID is structurally valid and carries a
	 * correct check digit.
	 *
	 * @param string $leitweg_id Candidate, e.g. "04011000-1234512345-06".
	 */
	public static function is_valid( string $leitweg_id ): bool {
		if ( ! self::looks_like( $leitweg_id ) ) {
			return false;
		}
		// Validation rule: digits (letters as A=10..Z=35), without the
		// hyphens, modulo 97 must equal 1.
		return 1 === Mod97::remainder( Mod97::digits( str_replace( '-', '', $leitweg_id ) ) );
	}

	/**
	 * Whether a value has the SHAPE of a Leitweg-ID, check digit aside.
	 *
	 * BT-10 carries the Leitweg-ID for a public buyer and any agreed
	 * reference in ordinary business. Only a value that looks like a
	 * Leitweg-ID is held to the official check-digit procedure; anything else
	 * is a legitimate buyer reference and is left alone.
	 *
	 * @param string $leitweg_id Candidate.
	 */
	public static function looks_like( string $leitweg_id ): bool {
		/*
		 * Paket 4 (LGP-0229-002): Die Gestalt war zu weit. `^\d{2,12}(-…)?-\d{2}$` traf jede Zahl mit zwei Ziffern
		 * hinten - „4500-12“, „0815-17“, das Datum „2026-09-15“ -, und die gewoehnliche Bestellnummer eines Firmenkunden
		 * hielt die Rechnung mit „falsche Pruefziffer … Behoerde“ an. Die Formatspezifikation 2.0.2 (Kap. 2.1-2.5) ist
		 * enger: Die Grobadressierung beginnt mit der Kennzahl des Bundeslandes (01-16) oder 99 fuer den Bund und hat 2,
		 * 3, 5, 8, 9 oder 12 Stellen (Land, Regierungsbezirk, Kreis, Gemeindeverband, Gemeinde, Regionalschluessel).
		 * Alles andere ist eine gewoehnliche Kaeuferreferenz und bleibt unangetastet (DECISIONS [43]). Die Monatspruefliste
		 * (G6) fragt dieselbe Funktion.
		 */
		if ( 1 !== preg_match( '/^(\d{2,12})(-[A-Za-z0-9]{1,30})?-\d{2}$/', $leitweg_id, $teile ) ) {
			return false;
		}
		$grob = $teile[1];
		if ( ! in_array( strlen( $grob ), array( 2, 3, 5, 8, 9, 12 ), true ) ) {
			return false;
		}
		$land = (int) substr( $grob, 0, 2 );
		if ( ( $land < 1 || $land > 16 ) && 99 !== $land ) {
			return false;
		}
		$length = strlen( $leitweg_id );
		return $length >= 5 && $length <= 46;
	}

	/**
	 * Compute the two-digit check digit for an id without one.
	 *
	 * @param string $without_check "Grob[-Fein]" part, e.g. "04011000-1234512345".
	 * @return string Two digits, leading zero kept.
	 */
	public static function check_digit( string $without_check ): string {
		$digits = Mod97::digits( str_replace( '-', '', $without_check ) ) . '00';
		return str_pad( (string) ( 98 - Mod97::remainder( $digits ) ), 2, '0', STR_PAD_LEFT );
	}
}
