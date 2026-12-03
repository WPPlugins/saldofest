<?php
/**
 * Dateien im Exportordner, die keine Zeile der Liste kennt (Paket 3, LGP-0422-014).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Archiv;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\ExportsRepo;
use Saldofest\Export\Storage;

/**
 * Welche Stapel, Begleitblaetter und Pakete nur noch als Datei da sind.
 *
 * WARUM ES DIESE KLASSE GIBT. Spielt der Hoster eine Datenbanksicherung zurueck, vergisst `saldofest_exports` jeden
 * Lauf, der danach entstand - seine Dateien liegen weiter im Exportordner, und die Kanzlei hat sie. Seit Paket 3 zaehlt
 * die naechste Laufnummer diese Dateien mit (`ExportsRepo::next_run_number()`), damit keine Nummer zweimal vergeben
 * wird. „Frühere Exporte“ nannte den vergessenen Lauf aber weiter nicht: Der Haendler sah Lauf 1 und daneben einen
 * neuen Lauf 3 und wusste nicht, wo Lauf 2 geblieben war. Jetzt nennt der Export-Reiter jede solche Datei, mit Monat,
 * Lauf und einem Download.
 *
 * WIE ES BILLIG BLEIBT. Ein Blick in den Ordner und eine Abfrage ueber die drei Wegspalten - und das Ergebnis liegt im
 * Zwischenspeicher, solange sich weder die Tabelle (`ExportsRepo::stand()`) noch der Ordner (Aenderungszeit) bewegt.
 */
final class Waisen {

	/** Der Zwischenspeicher des Ergebnisses. */
	private const TRANSIENT = 'saldofest_export_waisen';

	/**
	 * Die drei Namen, die `Dateinamen` baut, mit der Zufallsendung von `Dateinamen::abgelegt()` - Merkmal, Monat, Lauf.
	 * Ein Wartestand (`Storage::WARTEMARKE`) endet nicht auf die Dateiendung und faellt deshalb heraus.
	 *
	 * @var array<string, string>
	 */
	private const MUSTER = array(
		'stapel' => '/^EXTF_Saldofest_(.*?)(\d{4})(\d{2})_L(\d+)(?:-[a-z0-9]+)?\.csv$/',
		'blatt'  => '/^Begleitblatt_(.*?)(\d{4})(\d{2})_L(\d+)(?:-[a-z0-9]+)?\.pdf$/',
		'paket'  => '/^Belegbilder_(.*?)(\d{4})(\d{2})_L(\d+)(?:-[a-z0-9]+)?\.zip$/',
	);

	/**
	 * Rein: aus den Namen im Ordner und denen, die die Tabelle kennt, die Dateien ohne Lauf - nach Monat und Lauf
	 * absteigend, je Lauf Stapel vor Blatt vor Paket.
	 *
	 * @param array<int, string> $im_ordner Dateinamen im Exportordner.
	 * @param array<int, string> $bekannt   Dateinamen, die eine Zeile der Tabelle traegt.
	 * @return array<int, array{name: string, art: string, period: string, run_number: int}>
	 */
	public static function aus( array $im_ordner, array $bekannt ): array {
		$kennt = array_fill_keys( $bekannt, true );
		$aus   = array();
		foreach ( $im_ordner as $name ) {
			$name = (string) $name;
			if ( isset( $kennt[ $name ] ) ) {
				continue;
			}
			foreach ( self::MUSTER as $art => $muster ) {
				if ( 1 === preg_match( $muster, $name, $teile ) && (int) $teile[3] >= 1 && (int) $teile[3] <= 12 ) {
					$aus[] = array(
						'name'       => $name,
						'art'        => $art,
						'period'     => $teile[2] . '-' . $teile[3],
						'run_number' => (int) $teile[4],
					);
					break;
				}
			}
		}
		$rang = array_flip( array_keys( self::MUSTER ) );
		usort(
			$aus,
			static fn( array $a, array $b ): int => array( $b['period'], $b['run_number'], $rang[ $a['art'] ], $a['name'] ) <=> array( $a['period'], $a['run_number'], $rang[ $b['art'] ], $b['name'] )
		);
		return $aus;
	}

	/**
	 * Die Dateien ohne Lauf in diesem Shop - aus dem Zwischenspeicher, solange Tabelle und Ordner stillstehen.
	 *
	 * @return array<int, array{name: string, art: string, period: string, run_number: int}>
	 */
	public static function finden(): array {
		$ordner = ExportsRepo::exportordner();
		if ( null === $ordner || ! is_dir( $ordner ) ) {
			return array();
		}
		clearstatcache( true, $ordner );
		$stand   = ExportsRepo::stand() . '|' . (string) filemtime( $ordner );
		$gemerkt = get_transient( self::TRANSIENT );
		if ( is_array( $gemerkt ) && ( $gemerkt['stand'] ?? null ) === $stand && is_array( $gemerkt['waisen'] ?? null ) ) {
			return $gemerkt['waisen'];
		}
		$waisen = self::aus( ExportsRepo::namen_im_ordner(), ExportsRepo::bekannte_dateinamen() );
		set_transient(
			self::TRANSIENT,
			array(
				'stand'  => $stand,
				'waisen' => $waisen,
			),
			DAY_IN_SECONDS
		);
		return $waisen;
	}

	/**
	 * Der lesbare Weg einer Datei ohne Lauf - nur fuer einen Namen, der wirklich eine ist (die Tuer des Downloads).
	 *
	 * Ein Name aus der Anfrage oeffnet nichts, was nicht in `finden()` steht: kein Lauf der Liste (die haben ihre eigene
	 * Tuer mit Rechtepruefung je Zeile), kein Wartestand, keine Datei ausserhalb des Ordners.
	 *
	 * @param string $name Der Dateiname aus der Anfrage.
	 */
	public static function pfad( string $name ): ?string {
		foreach ( self::finden() as $waise ) {
			if ( $waise['name'] === $name ) {
				$ordner = ExportsRepo::exportordner();
				return null === $ordner ? null : Storage::open( $ordner . '/' . $name );
			}
		}
		return null;
	}

	/**
	 * Was eine Datei ist, in einem Wort fuer die Liste.
	 *
	 * @param string $art `stapel`, `blatt` oder `paket`.
	 */
	public static function art_wort( string $art ): string {
		if ( 'blatt' === $art ) {
			return __( 'Begleitblatt', 'saldofest' );
		}
		if ( 'paket' === $art ) {
			return __( 'Belegbilder-Paket', 'saldofest' );
		}
		return __( 'Buchungsstapel', 'saldofest' );
	}
}
