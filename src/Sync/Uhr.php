<?php
/**
 * Die Uhr des Shops gegen die der Saldofest-App (Paket 2, Schritt 5.2; Zustandsliste §4.12, §5.3; LGP-0225-017).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Gemessen wird immer, ausgeglichen nur nach einer Ablehnung wegen der Uhr und nur bis zu einer Stunde.
 *
 * Bis zum 12.10.2026 stand die Übertragung ab fünf Minuten Abweichung still, und der Satz schickte den Händler an eine
 * Server-Uhr, die er selbst nicht stellen kann. Die Saldofest-App nennt seither die Abweichung (`details.abweichung_s`),
 * und jede ihrer Antworten trägt die Kopfzeile `Date`. Lehnt sie eine Anfrage wegen der Uhr ab, rechnet das Plugin den
 * Versatz, signiert mit der Zeit der Saldofest-App und fragt EINMAL erneut - wie es die SDKs großer Anbieter tun. Schutz
 * und Wiederholsperre bleiben unberührt: Der Dienst prüft dasselbe Fünf-Minuten-Fenster, nur gegen eine Zeit, die stimmt.
 *
 * Über eine Stunde wird nicht ausgeglichen: Das ist fast immer eine falsche Zeitzone, und die verschiebt auch Bestell-
 * und Rechnungszeiten im Shop - das muss der Händler sehen, nicht ein Ausgleich verdecken (§5.3). Der Ausgleich verfällt
 * 24 Stunden nach der letzten Ablehnung, und er endet sofort, sobald eine Antwort zeigt, dass die Uhr wieder stimmt.
 */
final class Uhr {

	/** Wo der Versatz liegt. */
	public const OPTION = 'saldofest_uhr_versatz';

	/** Bis wohin ausgeglichen wird - darüber ist es eine Zeitzone, keine Drift. */
	public const GRENZE_S = 3600;

	/** Wie lange ein Ausgleich nach der letzten Ablehnung gilt. */
	public const GILT_S = 86400;

	/** Unterhalb dieser Abweichung geht die Uhr richtig. */
	public const RICHTIG_S = 60;

	/**
	 * Die Zeit, mit der signiert wird: die eigene, um einen geltenden Versatz berichtigt.
	 *
	 * @param int|null $roh Die eigene Zeit, sonst `time()`.
	 */
	public static function jetzt( ?int $roh = null ): int {
		$roh     = null === $roh ? time() : $roh;
		$versatz = self::versatz( $roh );
		return null === $versatz ? $roh : $roh + $versatz['s'];
	}

	/**
	 * Der geltende Versatz - oder null.
	 *
	 * @param int|null $jetzt Unix-Sekunden.
	 * @return array{s: int, seit: int, zuletzt: int, verdacht: bool}|null
	 */
	public static function versatz( ?int $jetzt = null ): ?array {
		return self::versatz_aus( get_option( self::OPTION, null ), null === $jetzt ? time() : $jetzt );
	}

	/**
	 * Der geltende Versatz aus einer gespeicherten Zeile - rein.
	 *
	 * @param mixed $roh   Die Zeile.
	 * @param int   $jetzt Unix-Sekunden.
	 * @return array{s: int, seit: int, zuletzt: int, verdacht: bool}|null
	 */
	public static function versatz_aus( $roh, int $jetzt ): ?array {
		if ( ! is_array( $roh ) || ! isset( $roh['s'], $roh['zuletzt'] ) || ! is_numeric( $roh['s'] ) || ! is_numeric( $roh['zuletzt'] ) ) {
			return null;
		}
		$s = (int) $roh['s'];
		if ( 0 === $s || abs( $s ) > self::GRENZE_S || $jetzt - (int) $roh['zuletzt'] >= self::GILT_S ) {
			return null;
		}
		return array(
			's'        => $s,
			'seit'     => (int) ( $roh['seit'] ?? $roh['zuletzt'] ),
			'zuletzt'  => (int) $roh['zuletzt'],
			'verdacht' => ! empty( $roh['verdacht'] ),
		);
	}

	/**
	 * Den Versatz nach einer Ablehnung wegen der Uhr setzen - wenn er klein genug ist.
	 *
	 * @param int      $versatz_s Zeit der Saldofest-App minus eigene Zeit, in Sekunden.
	 * @param bool     $verdacht  Ob die Saldofest-App ihre eigene Uhr verdächtigt.
	 * @param int|null $jetzt     Unix-Sekunden.
	 * @return bool Ob ausgeglichen wird.
	 */
	public static function ausgleichen( int $versatz_s, bool $verdacht, ?int $jetzt = null ): bool {
		$jetzt = null === $jetzt ? time() : $jetzt;
		if ( abs( $versatz_s ) > self::GRENZE_S || abs( $versatz_s ) < self::RICHTIG_S ) {
			return false;
		}
		$alt = self::versatz( $jetzt );
		update_option(
			self::OPTION,
			array(
				's'        => $versatz_s,
				'seit'     => null === $alt ? $jetzt : $alt['seit'],
				'zuletzt'  => $jetzt,
				'verdacht' => $verdacht,
			),
			false
		);
		return true;
	}

	/**
	 * Eine Antwort zeigt, wie weit die eigene Uhr abweicht: Geht sie wieder richtig, endet der Ausgleich sofort.
	 *
	 * @param int|null $abweichung_s Eigene Zeit minus Zeit der Saldofest-App, oder null, wenn die Antwort es nicht sagt.
	 */
	public static function beobachte( ?int $abweichung_s ): void {
		if ( null === $abweichung_s || abs( $abweichung_s ) >= self::RICHTIG_S || null === self::versatz() ) {
			return;
		}
		self::vergiss();
	}

	/**
	 * Den Ausgleich vergessen.
	 */
	public static function vergiss(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Eigene Zeit minus Zeit der Saldofest-App, aus der Kopfzeile `Date` - oder null.
	 *
	 * @param string $date  Die Kopfzeile.
	 * @param int    $jetzt Die eigene Zeit, unberichtigt.
	 */
	public static function abweichung_aus_date( string $date, int $jetzt ): ?int {
		$dienst = '' === trim( $date ) ? false : strtotime( $date );
		return false === $dienst ? null : $jetzt - $dienst;
	}
}
