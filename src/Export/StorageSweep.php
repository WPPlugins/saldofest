<?php
/**
 * The cleanup F-P07 has promised since the first day (Befund A1-16).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Removes temporary files an interrupted run left behind.
 *
 * F-P07 (Blaupause 6.1) says of a plugin update during an export: "Ein Update
 * dazwischen laesst schlimmstenfalls eine Temp-Datei zurueck, die beim
 * naechsten Aufruf geloescht wird" - and nothing anywhere deleted it. There
 * was no `glob()` and no cleanup schedule in the whole plugin. A host that
 * kills PHP mid-run, an update, a fatal in the Belegbilder builder: each
 * leaves a file that nobody ever looks at again, in a directory the merchant
 * cannot see.
 *
 * Two callers, because there are two directories and only one of them has a
 * "next call" worth the name:
 *
 *   - the export run sweeps its own directory before it writes. That is
 *     F-P07 word for word, and it costs one `glob()` on a path with a few
 *     dozen entries.
 *   - the daily schedule sweeps the invoice directories as well. There the
 *     "next call" is a payment hook, and globbing on every payment would be
 *     a cost the promise never asked for.
 */
final class StorageSweep {

	private const CRON_HOOK = 'saldofest_daily_storage_sweep';

	/**
	 * Hook the daily sweep.
	 */
	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'on_daily_sweep' ) );
	}

	/**
	 * Der Haken selbst (Befund P-8-014).
	 *
	 * `do_action()` verwirft, was ein Rueckruf zurueckgibt. Ein Haken, der
	 * trotzdem etwas zurueckgibt, verspricht einem Leser eine Auswertung, die
	 * es nicht gibt. Die Zahl bleibt der Antwort fuer den Export-Lauf
	 * vorbehalten, der `daily_sweep()` direkt ruft; was der Haendler von
	 * diesem Weg wissen muss, schreibt `daily_sweep()` selbst ins Protokoll.
	 */
	public static function on_daily_sweep(): void {
		self::daily_sweep();
	}

	/**
	 * Ensure the daily recurrence exists - at `init`, via
	 * `Plugin::ensure_schedules()` ([584], O-4-017).
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Directories the daily sweep visits: exports and the invoice years that
	 * actually exist. The current and the previous year - an invoice written
	 * on 31.12. and interrupted is swept on 01.01.
	 *
	 * BEFUND Z-5: Das Jahr stand hier in UTC (`gmdate( 'Y' )`), die
	 * Verzeichnisse heissen aber nach dem BERLINER Jahr - `Issuer` legt sie
	 * unter `substr( Issuer::today(), 0, 4 )` an, und `today()` ist Berlin
	 * (5.9.5). Zwischen 00:00 und 01:00 Uhr am Neujahrsmorgen sind das zwei
	 * verschiedene Zahlen: Eine Rechnung, die in dieser Stunde entsteht,
	 * liegt in `rechnungen/2027`, und der Kehraus sah 2026 und 2025.
	 *
	 * Eine Stunde im Jahr, und der naechste Tageslauf raeumt ohnehin - der
	 * Grund, es trotzdem zu aendern, ist nicht die Stunde, sondern die zweite
	 * Uhr. Wer das Verzeichnis benennt und wer es sucht, muessen dieselbe
	 * Frage stellen.
	 *
	 * @return array<int, string>
	 */
	public static function directories(): array {
		$year = (int) ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )->format( 'Y' );
		return array( 'exports', 'rechnungen/' . $year, 'rechnungen/' . ( $year - 1 ) );
	}

	/**
	 * Sweep every directory that exists, quietly.
	 *
	 * Deliberately NOT through `Storage::dir()`: that function CREATES the
	 * directory, so a sweep would conjure `rechnungen/2025` (plus four guard
	 * files) on an installation that never wrote an invoice. A cleanup has no
	 * business creating anything. `Storage::sweep_temp()` refuses any path
	 * outside uploads/saldofest, so the guard that matters is still there.
	 *
	 * @return int Number of files removed.
	 */
	public static function daily_sweep(): int {
		// (Paket 4, LGP-0298-019: und die Pakete ueberholter Laeufe, `ueberholte_pakete_raeumen()`.)
		// Paket 3, LGP-2316-001: der Stamm aus der einen Quelle, nicht noch einmal aus `wp_upload_dir()`.
		$root = Storage::root();
		if ( null === $root ) {
			return 0;
		}
		$base    = $root . '/';
		$removed = 0;
		// Paket 4 (LGP-0224-023): die Endnamen festgeschriebener Rechnungen - deren Wartestand wird umbenannt, nicht
		// geloescht.
		$bekannt         = null;
		$festgeschrieben = static function ( string $endname ) use ( &$bekannt ): bool {
			if ( null === $bekannt ) {
				// Paket 4 (LGP-6005-019): die Zeilen der beiden Jahre, deren Ordner `directories()` kehrt.
				$ab      = ( (int) ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )->format( 'Y' ) - 1 ) . '-01-01';
				$bekannt = array_flip( array_map( static fn( string $p ): string => str_replace( '\\', '/', $p ), \Saldofest\Invoice\InvoicesRepo::all_paths( $ab ) ) );
			}
			return isset( $bekannt[ str_replace( '\\', '/', $endname ) ] );
		};
		foreach ( self::directories() as $sub ) {
			$path = $base . $sub;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_dir -- WP_Filesystem is not available on the cron path and adds nothing to a stat.
			if ( ! is_dir( $path ) ) {
				continue;
			}
			$removed += Storage::sweep_temp( $path, null, $festgeschrieben );
		}
		$removed += self::ueberholte_pakete_raeumen( time() );
		if ( $removed > 0 ) {
			Log::info(
				'storage_sweep',
				sprintf( '%d incomplete temporary file(s) removed.', $removed ),
				array( 'removed' => $removed )
			);
		}
		return $removed;
	}

	/** Wie lange das Paket eines ueberholten Laufs bleibt (Paket 4, LGP-0298-019). */
	public const PAKET_FRIST_TAGE = 30;

	/** Option: Kennung des Laufs => wann sein Paket ging und welcher Lauf es ersetzt. */
	public const PAKETE_ENTFERNT = 'saldofest_pakete_entfernt';

	/**
	 * Die Belegbilder-Pakete ueberholter Laeufe raeumen (Paket 4, LGP-0298-019).
	 *
	 * Jeder Lauf legte eine vollstaendige zweite Kopie aller Rechnungs-PDFs seines Monats als ZIP ab und behielt sie fuer
	 * immer - auch fuer Laeufe, die ein neuerer ersetzt hat. Bei 1.000 Rechnungen im Monat rund ein Gigabyte Webspace je
	 * Jahr, der in jede Sicherung des Shops wandert. Die Rechnungen selbst liegen im Rechnungsarchiv; das Paket ist eine
	 * Kopie. Das Paket des NEUESTEN Laufs eines Monats bleibt; das eines ersetzten geht nach `PAKET_FRIST_TAGE`, und der
	 * Download sagt danach, warum es fehlt.
	 *
	 * @param int $jetzt Unix-Sekunden.
	 * @return int Wie viele Pakete entfernt wurden.
	 */
	public static function ueberholte_pakete_raeumen( int $jetzt ): int {
		$vor      = gmdate( 'Y-m-d H:i:s', $jetzt - self::PAKET_FRIST_TAGE * DAY_IN_SECONDS );
		$entfernt = get_option( self::PAKETE_ENTFERNT, array() );
		$entfernt = is_array( $entfernt ) ? $entfernt : array();
		$anzahl   = 0;
		$neu      = false;
		$nach     = 0;
		do {
			$seite  = ExportsRepo::ueberholte_pakete( $vor, $nach );
			$weiter = count( $seite ) === ExportsRepo::PAKETE_SEITE;
			foreach ( $seite as $lauf ) {
				$nach = $lauf['id'];
				if ( isset( $entfernt[ $lauf['id'] ] ) ) {
					continue;
				}
				$pfad = Storage::open( $lauf['package_path'] );
				if ( null !== $pfad ) {
					wp_delete_file( $pfad );
					++$anzahl;
				}
				$neu                     = true;
				$entfernt[ $lauf['id'] ] = array(
					'am'            => $jetzt,
					'ersetzt_durch' => $lauf['ersetzt_durch'],
				);
			}
		} while ( $weiter );
		if ( $neu ) {
			update_option( self::PAKETE_ENTFERNT, $entfernt, false );
		}
		return $anzahl;
	}

	/**
	 * Warum das Paket eines Laufs fehlt, wenn es geraeumt wurde - oder null.
	 *
	 * @param int $id Kennung des Laufs.
	 */
	public static function paket_entfernt_satz( int $id ): ?string {
		$entfernt = get_option( self::PAKETE_ENTFERNT, array() );
		if ( ! is_array( $entfernt ) || ! isset( $entfernt[ $id ] ) || ! is_array( $entfernt[ $id ] ) ) {
			return null;
		}
		return sprintf(
			/* translators: 1: number of days, 2: run number that replaced this one */
			__( 'Das Belegbilder-Paket dieses Laufs wurde %1$s Tage nach dem Ersatz durch Lauf %2$d entfernt – es war eine Kopie der Rechnungen, die weiter im Rechnungsarchiv liegen. Laden Sie das Paket des neuesten Laufs; es enthält die Rechnungen dieses Monats.', 'saldofest' ),
			\Saldofest\Format::count( self::PAKET_FRIST_TAGE ),
			(int) ( $entfernt[ $id ]['ersetzt_durch'] ?? 0 )
		);
	}
}
