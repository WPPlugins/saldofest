<?php
/**
 * Eine Domain mit Umlauten in der Schreibweise, die Mailsysteme verstehen (Paket 4, LGP-0416-019).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * „müller-shop.de“ heisst fuer jede Mailsoftware und jede E-Rechnung „xn--mller-shop-9db.de“.
 *
 * Die Umwandlung kann PHP mit der Erweiterung `intl` (`idn_to_ascii()`). Fehlt sie - bei manchem Hoster, und im
 * Pruefbehaelter, den GitHub faehrt -, lehnte Saldofest die Rechnungs-E-Mail ab, und der Satz schob es auf den Server.
 * Das Verfahren selbst ist kurz und fest (RFC 3492, Punycode); es steht deshalb hier als Rueckfall. Mit `intl` gilt
 * deren Abbildung (UTS 46), die auch Sonderfaelle der Schreibweise kennt.
 */
final class Idna {

	private const BASE         = 36;
	private const TMIN         = 1;
	private const TMAX         = 26;
	private const SKEW         = 38;
	private const DAMP         = 700;
	private const INITIAL_BIAS = 72;
	private const INITIAL_N    = 128;

	/**
	 * Die Domain in ASCII, oder null, wenn sie sich nicht uebertragen laesst.
	 *
	 * @param string $domain Die Domain, wie sie getippt wurde (UTF-8).
	 */
	public static function ascii( string $domain ): ?string {
		$domain = function_exists( 'mb_strtolower' ) ? mb_strtolower( $domain, 'UTF-8' ) : strtolower( $domain );
		if ( function_exists( 'idn_to_ascii' ) ) {
			$ascii = idn_to_ascii( $domain, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46 );
			return is_string( $ascii ) && '' !== $ascii ? $ascii : null;
		}
		$teile = array();
		foreach ( explode( '.', $domain ) as $label ) {
			$teil = 1 === preg_match( '/[^\x00-\x7F]/', $label ) ? self::punycode( $label ) : $label;
			if ( null === $teil ) {
				return null;
			}
			$teil = 1 === preg_match( '/[^\x00-\x7F]/', $label ) ? 'xn--' . $teil : $teil;
			if ( '' === $teil || strlen( $teil ) > 63 ) {
				return null;
			}
			$teile[] = $teil;
		}
		$ascii = implode( '.', $teile );
		return strlen( $ascii ) <= 253 ? $ascii : null;
	}

	/**
	 * Ein Label in Punycode (RFC 3492, Abschnitt 6.3) - ohne das Praefix „xn--“.
	 *
	 * @param string $label Ein Label der Domain (UTF-8).
	 * @return string|null Null bei ungueltigem UTF-8.
	 */
	public static function punycode( string $label ): ?string {
		$zeichen = preg_split( '//u', $label, -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $zeichen ) {
			return null;
		}
		$punkte = array_map( array( self::class, 'codepunkt' ), $zeichen );
		$aus    = '';
		foreach ( $punkte as $punkt ) {
			if ( $punkt < 0x80 ) {
				$aus .= chr( $punkt );
			}
		}
		$basis = strlen( $aus );
		$h     = $basis;
		if ( $basis > 0 ) {
			$aus .= '-';
		}
		$n     = self::INITIAL_N;
		$delta = 0;
		$bias  = self::INITIAL_BIAS;
		$alle  = count( $punkte );
		while ( $h < $alle ) {
			$m = PHP_INT_MAX;
			foreach ( $punkte as $punkt ) {
				if ( $punkt >= $n && $punkt < $m ) {
					$m = $punkt;
				}
			}
			$delta += ( $m - $n ) * ( $h + 1 );
			$n      = $m;
			foreach ( $punkte as $punkt ) {
				if ( $punkt < $n ) {
					++$delta;
				}
				if ( $punkt !== $n ) {
					continue;
				}
				$q = $delta;
				for ( $k = self::BASE; ; $k += self::BASE ) {
					$t = $k <= $bias ? self::TMIN : ( $k >= $bias + self::TMAX ? self::TMAX : $k - $bias );
					if ( $q < $t ) {
						break;
					}
					$aus .= self::ziffer( $t + ( $q - $t ) % ( self::BASE - $t ) );
					$q    = intdiv( $q - $t, self::BASE - $t );
				}
				$aus  .= self::ziffer( $q );
				$bias  = self::anpassen( $delta, $h + 1, $h === $basis );
				$delta = 0;
				++$h;
			}
			++$delta;
			++$n;
		}
		return $aus;
	}

	/**
	 * Der Codepunkt eines Zeichens (UTF-8, ein bis vier Bytes).
	 *
	 * @param string $zeichen Ein Zeichen.
	 */
	private static function codepunkt( string $zeichen ): int {
		$b = array_values( (array) unpack( 'C*', $zeichen ) );
		switch ( count( $b ) ) {
			case 1:
				return (int) $b[0];
			case 2:
				return ( ( $b[0] & 0x1F ) << 6 ) | ( $b[1] & 0x3F );
			case 3:
				return ( ( $b[0] & 0x0F ) << 12 ) | ( ( $b[1] & 0x3F ) << 6 ) | ( $b[2] & 0x3F );
			default:
				return ( ( $b[0] & 0x07 ) << 18 ) | ( ( $b[1] & 0x3F ) << 12 ) | ( ( $b[2] & 0x3F ) << 6 ) | ( $b[3] & 0x3F );
		}
	}

	/**
	 * Eine Ziffer der Basis 36: 0 bis 25 sind a bis z, 26 bis 35 sind 0 bis 9.
	 *
	 * @param int $wert Wert der Ziffer.
	 */
	private static function ziffer( int $wert ): string {
		return chr( $wert < 26 ? 97 + $wert : 22 + $wert );
	}

	/**
	 * Die Anpassung der Verzerrung (RFC 3492, Abschnitt 6.1).
	 *
	 * @param int  $delta  Delta.
	 * @param int  $punkte Zahl der bisher kodierten Codepunkte.
	 * @param bool $erstes Ob es die erste Anpassung ist.
	 */
	private static function anpassen( int $delta, int $punkte, bool $erstes ): int {
		$delta  = $erstes ? intdiv( $delta, self::DAMP ) : intdiv( $delta, 2 );
		$delta += intdiv( $delta, $punkte );
		$k      = 0;
		while ( $delta > intdiv( ( self::BASE - self::TMIN ) * self::TMAX, 2 ) ) {
			$delta = intdiv( $delta, self::BASE - self::TMIN );
			$k    += self::BASE;
		}
		return $k + intdiv( ( self::BASE - self::TMIN + 1 ) * $delta, $delta + self::SKEW );
	}
}
