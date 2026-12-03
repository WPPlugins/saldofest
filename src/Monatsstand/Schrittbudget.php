<?php
/**
 * Wie viele Schritte eine Anfrage tun darf (Paket 2, Bauplan 3.5, DECISIONS [754]).
 *
 * Ein Schritt je Anfrage ist sicher, aber langsam: Ein System-Cron je Minute braeuchte fuer 10 000 Bestellungen 111
 * Minuten (Machbarkeitsprobe, Zeile 4). Deshalb tut eine Anfrage so viele Schritte, wie Zeit und Speicher erlauben.
 * Die Zeit zaehlt ab dem Beginn der ANFRAGE, nicht ab dem ersten Schritt: Ein Lauf von `wp-cron.php` hat oft schon
 * fremde Arbeit hinter sich, und ein fremdes Ereignis, das an `max_execution_time` stirbt, nimmt den ganzen Lauf mit
 * (Probe Zeile 4, Entwurf Abschnitt 3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

/**
 * Noch ein Schritt - oder genug fuer diese Anfrage.
 */
final class Schrittbudget {

	/** Hoechstens so viele Sekunden je Anfrage, auch wenn PHP mehr erlaubt. */
	public const SEKUNDEN = 15.0;

	/** Hoechstens dieser Anteil von `max_execution_time` (der Rest gehoert WordPress und allem, was danach kommt). */
	public const ZEIT_ANTEIL = 0.5;

	/** Hoechstens dieser Anteil des Speicherlimits darf belegt sein, bevor ein weiterer Schritt beginnt. */
	public const SPEICHER_ANTEIL = 0.5;

	/**
	 * Darf noch ein Schritt beginnen?
	 *
	 * @param float $vergangen Sekunden seit Beginn der Anfrage.
	 * @param float $naechster Geschaetzte Sekunden fuer den naechsten Schritt (der laengste dieser Anfrage).
	 * @param int   $belegt    Belegter Speicher in Bytes.
	 * @param int   $grenze    Speicherlimit in Bytes, -1 ohne Grenze.
	 * @param int   $max_zeit  `max_execution_time` in Sekunden, 0 ohne Grenze.
	 * @param float $sekunden  Die eigene Obergrenze je Anfrage (`SEKUNDEN`, ueber den Filter kuerzbar).
	 */
	public static function noch_einer( float $vergangen, float $naechster, int $belegt, int $grenze, int $max_zeit, float $sekunden = self::SEKUNDEN ): bool {
		$budget = $sekunden;
		if ( $max_zeit > 0 ) {
			$budget = min( $budget, $max_zeit * self::ZEIT_ANTEIL );
		}
		if ( $vergangen + $naechster > $budget ) {
			return false;
		}
		return $grenze < 0 || $belegt <= (int) ( $grenze * self::SPEICHER_ANTEIL );
	}

	/**
	 * Dieselbe Frage fuer die laufende Anfrage: Zeit ab `REQUEST_TIME_FLOAT`, Speicher und Grenzen von PHP.
	 *
	 * Die eigene Obergrenze laesst sich kuerzen (Bauplan 3.8): Ein Hoster, dessen Proxy nach zehn Sekunden aufgibt,
	 * setzt `saldofest_schritt_sekunden` auf weniger; laenger als `SEKUNDEN` wird es nie. Die Plugin-Reise setzt ihn
	 * fast auf null, damit sie den Zustand „rechnet“ in einem kleinen Monat sieht - eine Anfrage tut dann genau einen
	 * Schritt.
	 *
	 * @param float $naechster Geschaetzte Sekunden fuer den naechsten Schritt.
	 */
	public static function jetzt_noch_einer( float $naechster ): bool {
		$beginn   = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		$sekunden = (float) apply_filters( 'saldofest_schritt_sekunden', self::SEKUNDEN );
		return self::noch_einer(
			max( 0.0, microtime( true ) - $beginn ),
			$naechster,
			memory_get_usage( true ),
			(int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ),
			(int) ini_get( 'max_execution_time' ),
			max( 0.0, min( self::SEKUNDEN, $sekunden ) )
		);
	}
}
