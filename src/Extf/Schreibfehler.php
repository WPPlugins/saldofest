<?php
/**
 * Warum ein Schreiben scheiterte (Paket 3, LGP-0221-003).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Unterscheidet einen vollen Datentraeger von fehlenden Schreibrechten.
 *
 * Bis zum 17.10.2026 trug jedes gescheiterte Schreiben des Stapels denselben Code `uploads_not_writable`, und der
 * Export-Reiter riet dazu, den Hoster nach Schreibrechten zu fragen - auch wenn das Hosting-Kontingent voll war. Der
 * Hoster fand die Rechte in Ordnung, und der Export blieb unmoeglich. PHP sagt die Ursache in der Warnung, die es beim
 * Scheitern ausgibt („Write of 8192 bytes failed with errno=28 No space left on device“); diese Klasse faengt sie auf,
 * reicht sie an den Behandler davor weiter, und liest daraus den Code.
 *
 * Rein: kein WordPress. Ein Speicherstrom (`php://temp`) laeuft ab zwei Megabyte in eine Datei im temporaeren Verzeichnis
 * des Servers - auch dort ist „voll“ moeglich, „Uploads ohne Schreibrecht“ aber nie; dafuer gibt es einen eigenen Code.
 */
final class Schreibfehler {

	/** Kein Platz mehr auf dem Datentraeger oder im Kontingent (ENOSPC 28, EDQUOT 122). */
	public const VOLL = 'disk_full';

	/** Der temporaere Speicher des Servers nahm den Stapel nicht an - ohne Hinweis auf vollen Platz. */
	public const TEMP = 'temp_not_writable';

	/** Das Uploads-Verzeichnis nahm nicht an - die Ursache, die bisher fuer alles stand. */
	public const UPLOADS = 'uploads_not_writable';

	/**
	 * Woran ein voller Datentraeger in der Meldung von PHP zu erkennen ist: die Fehlernummer oder ihr Text, unter Linux
	 * wie unter Windows („There is not enough space on the disk“).
	 */
	private const VOLL_MUSTER = '/errno=(?:28|122)\b|No space left|Disk quota exceeded|not enough space/i';

	/**
	 * Der Code zu einer Meldung.
	 *
	 * @param string|null $meldung Was PHP beim Scheitern sagte, oder null.
	 * @param string      $sonst   Der Code, wenn die Meldung keinen vollen Datentraeger nennt.
	 */
	public static function code( ?string $meldung, string $sonst ): string {
		if ( null !== $meldung && 1 === preg_match( self::VOLL_MUSTER, $meldung ) ) {
			return self::VOLL;
		}
		return $sonst;
	}

	/**
	 * Einen Schritt ausfuehren und die Warnung auffangen, die PHP dabei ausgibt.
	 *
	 * Der Behandler davor bekommt jede Meldung weiter - auch die aufgefangene: Was bisher im Protokoll des Servers stand,
	 * steht dort weiter. Ohne Behandler davor uebernimmt PHPs eigener.
	 *
	 * @template T
	 * @param callable(): T $schritt Der Schreibschritt.
	 * @param string|null   $meldung Bekommt die letzte Meldung des Schritts, sonst null.
	 * @return T Was der Schritt liefert.
	 */
	public static function mit_meldung( callable $schritt, ?string &$meldung ) {
		$meldung = null;
		$vorher  = null;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- kein Fehlersuche-Code: liest fuer die Dauer EINES Schreibschritts die Ursache aus der Warnung von PHP und reicht jede Meldung an den vorigen Behandler weiter (LGP-0221-003).
		$vorher = set_error_handler(
			static function ( int $art, string $text, string $datei = '', int $zeile = 0 ) use ( &$meldung, &$vorher ): bool {
				$meldung = $text;
				return is_callable( $vorher ) ? (bool) $vorher( $art, $text, $datei, $zeile ) : false;
			}
		);
		try {
			return $schritt();
		} finally {
			restore_error_handler();
		}
	}
}
