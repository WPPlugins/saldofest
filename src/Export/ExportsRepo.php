<?php
/**
 * Access to the saldofest_exports table (Blaupause 4.3, 4.7).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Metadata of locally created exports. A changed month gets a new run_number
 * (Wiederholungslauf, Blaupause 4.7) and a new row; the export never rewrites
 * one. A schema migration may (`Install` shortens stored paths to the part
 * below the upload root) - Paket 3, LGP-0223-011: hier stand „append-only“,
 * und bis Paket 2 nummerierte eine Migration doppelte Laeufe sogar um.
 */
final class ExportsRepo {

	/**
	 * Fully qualified table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'saldofest_exports';
	}

	/**
	 * Die drei Wegspalten einer gelesenen Zeile werden absolut (A10-11).
	 *
	 * Gespeichert wird seit Schemastand 9 der Weg IM Archiv; wer eine Zeile
	 * liest, bekommt trotzdem den vollen Weg. Damit bleibt jede Stelle
	 * dahinter unveraendert - und der Umzug des Dokumentenstamms ist eine
	 * Frage, die nur noch hier gestellt wird.
	 *
	 * Ein Wert, der aus dem Archiv herausfuehrt, wird zu null: Eine Zeile
	 * darf auf nichts ausserhalb zeigen (Befund A11-01).
	 *
	 * @param array<string, mixed>|null $row Rohzeile.
	 * @return array<string, mixed>|null
	 */
	private static function hydrate( ?array $row ): ?array {
		if ( null === $row ) {
			return null;
		}
		foreach ( array( 'file_path', 'companion_path', 'package_path' ) as $column ) {
			if ( array_key_exists( $column, $row ) ) {
				$row[ $column ] = Storage::locate( null === $row[ $column ] ? null : (string) $row[ $column ] );
			}
		}
		return $row;
	}

	/**
	 * Take the export lock of a period, or answer false at once.
	 *
	 * Befund A1-04: the run number was drawn as MAX+1 and written minutes
	 * later, at the end of the run. Two exports of one month therefore both
	 * became "Lauf N" - with different bytes, different checksums, and one
	 * user-facing file name, because Download.php rebuilds the name from the
	 * number. The service solved exactly this with pg_try_advisory_lock plus
	 * a unique index (A-11); this is the same answer in MySQL.
	 *
	 * A named lock rather than a row lock: the lock has to cover the WHOLE
	 * run - pipeline, writer, file, ZIP, companion - and holding a row lock
	 * open for that long would block on a table the UI reads.
	 *
	 * No timeout on purpose. The export is synchronous and single-request; a
	 * second click should be told that a run is under way, not queue behind
	 * one that may take half a minute (F-P13).
	 *
	 * @param string $period Period as YYYY-MM.
	 */
	public static function lock( string $period ): bool {
		global $wpdb;
		\Saldofest\Riegel::zum_schreiber(); // LGP-2386-001.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, not a query result.
		$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name( $period ) ) );
		return \Saldofest\Riegel::genommen( $taken ); // LGP-5154-005.
	}

	/**
	 * Release the export lock of a period. Safe to call without holding it.
	 *
	 * @param string $period Period as YYYY-MM.
	 */
	public static function unlock( string $period ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, not a query result.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $period ) ) );
	}

	/**
	 * The lock name. Hashed over database, prefix and period, because named locks are global to the database server:
	 * two WordPress installations sharing one server must not block each other, and MySQL caps the name at 64
	 * characters.
	 *
	 * Paket 3 ([821], LGP-5055-013): Hier ging nur der Praefix ein - und zwei Shops mit `wp_` in zwei Datenbanken eines
	 * Servers hielten sich gegenseitig auf, waehrend dieser Kommentar das Gegenteil sagte (`Riegel::name()`).
	 *
	 * @param string $period Period as YYYY-MM.
	 */
	private static function lock_name( string $period ): string {
		return \Saldofest\Riegel::name( 'saldofest_export_', $period );
	}

	/**
	 * Next run number for a period (1 for the first export).
	 *
	 * Paket 2, Schritt 6.8 ([773] F12): The numbers run on across both sides - the plugin's own table and the runs
	 * the Saldofest app reported in its last status answer. A local export after an app run of the same month is run
	 * N+1, never a second "run 1" at the tax office.
	 *
	 * @param string $period Period as YYYY-MM.
	 */
	public static function next_run_number( string $period ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$max    = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT MAX(run_number) FROM %i WHERE period = %s', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$period
			)
		);
		$lokal  = null === $max ? 0 : (int) $max;
		$dienst = \Saldofest\Sync\Rueckkanal::dienst( $period );
		// Paket 3 (LGP-0422-014): und die Stapel im Ordner - nach einer zurueckgespielten Datenbanksicherung kennt die
		// Tabelle einen Lauf nicht mehr, dessen Datei noch daliegt und bei der Kanzlei ist.
		return max( $lokal, (int) ( $dienst['hoechster_lauf'] ?? 0 ), self::hoechster_lauf_auf_platte( $period ) ) + 1;
	}

	/**
	 * Die hoechste Laufnummer unter den Stapeln eines Monats in einer Liste von Dateinamen (Paket 3, LGP-0422-014).
	 *
	 * Erkannt wird der Name, den `Dateinamen::stapel()` baut und `Dateinamen::abgelegt()` um eine Endung verlaengert:
	 * `EXTF_Saldofest_<Merkmal><JJJJMM>_L<n>[-<Endung>].csv`. Halbe Dateien (`.tmp`) zaehlen nicht.
	 *
	 * @param array<int, string> $dateinamen Dateinamen.
	 * @param string             $period     JJJJ-MM.
	 */
	public static function hoechster_lauf_in( array $dateinamen, string $period ): int {
		$muster    = '/^EXTF_Saldofest_.*' . preg_quote( Dateinamen::periode( $period ), '/' ) . '_L(\d+)(?:-[A-Za-z0-9]+)?\.csv$/';
		$hoechster = 0;
		foreach ( $dateinamen as $name ) {
			if ( 1 === preg_match( $muster, (string) $name, $treffer ) ) {
				$hoechster = max( $hoechster, (int) $treffer[1] );
			}
		}
		return $hoechster;
	}

	/**
	 * Die hoechste Laufnummer unter den Stapeln eines Monats im Exportordner - 0 ohne Ordner.
	 *
	 * Paket 3 (LGP-0422-014): Der Ordner ist der der Ablage (`Storage::root()`). Hier stand `wp_upload_dir()` mit
	 * `saldofest/exports` - seit [821] kann die Ablage ausserhalb des Webspace liegen (`SALDOFEST_STORAGE_DIR`), und dann
	 * suchte die Zaehlung in einem Ordner, in den nie ein Stapel geschrieben wird.
	 *
	 * @param string $period JJJJ-MM.
	 */
	private static function hoechster_lauf_auf_platte( string $period ): int {
		return self::hoechster_lauf_in( self::namen_im_ordner(), $period );
	}

	/**
	 * Die Dateinamen im Exportordner der Ablage - leer, wenn es ihn (noch) nicht gibt (Paket 3, LGP-0422-014).
	 *
	 * @return array<int, string>
	 */
	public static function namen_im_ordner(): array {
		$ordner = self::exportordner();
		$namen  = null !== $ordner && is_dir( $ordner ) ? scandir( $ordner ) : false;
		return is_array( $namen ) ? array_values( array_diff( $namen, array( '.', '..' ) ) ) : array();
	}

	/**
	 * Der Exportordner der Ablage, ohne ihn anzulegen - oder null ohne Ablage.
	 */
	public static function exportordner(): ?string {
		// Ausserhalb von WordPress (die reinen Proben) gibt es keine Ablage.
		if ( ! function_exists( 'wp_upload_dir' ) ) {
			return null;
		}
		$stamm = Storage::root();
		return null === $stamm ? null : $stamm . '/exports';
	}

	/**
	 * Persist a completed export run.
	 *
	 * @param array<string, mixed> $row Column values.
	 * @throws \RuntimeException When the row was refused (Befund A1-04).
	 */
	public static function insert( array $row ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own plugin table.
		$wpdb->insert(
			self::table(),
			array(
				'period'              => $row['period'],
				'run_number'          => $row['run_number'],
				'line_count'          => $row['line_count'],
				'sum_cents'           => $row['sum_cents'],
				// [577]: Summe aller Umsaetze; NULL auf Zeilen von vor Schema 10.
				'sum_total_cents'     => $row['sum_total_cents'] ?? null,
				'sha256'              => $row['sha256'],
				'file_path'           => Storage::relative( (string) $row['file_path'] ),
				'companion_path'      => Storage::relative( (string) $row['companion_path'] ),
				'package_path'        => null === ( $row['package_path'] ?? null ) ? null : Storage::relative( (string) $row['package_path'] ),
				'warnings_json'       => $row['warnings_json'],
				// Befund A1-03: what the file was made FROM, so a later change
				// to the month is a comparison and not a guess.
				'source_order_count'  => (int) ( $row['source']['order_count'] ?? 0 ),
				'source_refund_count' => (int) ( $row['source']['refund_count'] ?? 0 ),
				'source_sum_cents'    => (int) ( $row['source']['sum_total_cents'] ?? 0 ),
				// Paket 2, Schritt 6.8 ([773] F2): der Abdruck des Laufs - gleicher Abdruck, gleiche Datei.
				'lauf_digest'         => $row['lauf_digest'] ?? null,
				// Paket 3 (LGP-0423-002): die Fassung des Plugins, die den Stapel geschrieben hat. Nach einem Fehler im
				// Schreiber liess sich nicht feststellen, welche Laeufe er getroffen hat - Datei, Blatt und Zeile schwiegen.
				'plugin_version'      => self::fassung(),
				'created_at'          => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s' )
		);
		$id = (int) $wpdb->insert_id;
		if ( 0 === $id ) {
			// The second line of defence behind the lock (Befund A1-04):
			// UNIQUE(period, run_number). Answering 0 would send the caller
			// on to a success screen for a run that was never recorded.
			throw new \RuntimeException( 'export_not_recorded' );
		}
		return $id;
	}

	/**
	 * Ob ein Lauf des Monats zwischen zwei Zeitpunkten entstand (Paket 3, LGP-5156-007, [802]).
	 *
	 * Gefragt wird nach IRGENDEINEM Lauf, nicht nach dem neuesten: Was in einem veroeffentlichten Lauf stand, bleibt
	 * gebucht - auch wenn ein spaeterer Lauf desselben Monats nach der Stornierung entsteht. Am neuesten gemessen,
	 * kippte die Antwort mit jedem neuen Lauf.
	 *
	 * @param string   $period Period as YYYY-MM.
	 * @param int      $von    Ab diesem Zeitpunkt (Unix, eingeschlossen).
	 * @param int|null $bis    Vor diesem Zeitpunkt (Unix, ausgeschlossen); null ohne Grenze.
	 */
	public static function veroeffentlicht_zwischen( string $period, int $von, ?int $bis ): bool {
		global $wpdb;
		$bis_text = null === $bis ? '9999-12-31 23:59:59' : gmdate( 'Y-m-d H:i:s', $bis );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$treffer = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT 1 FROM %i WHERE period = %s AND created_at >= %s AND created_at < %s LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$period,
				gmdate( 'Y-m-d H:i:s', $von ),
				$bis_text
			)
		);
		return null !== $treffer;
	}

	/**
	 * The newest run of a period, or null (Befund A1-03).
	 *
	 * @param string $period Period as YYYY-MM.
	 * @return array<string, mixed>|null
	 */
	public static function newest_for_period( string $period ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE period = %s ORDER BY run_number DESC, id DESC LIMIT 1', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$period
			),
			ARRAY_A
		);
		return self::hydrate( is_array( $row ) ? $row : null );
	}

	/** Wie viele ueberholte Laeufe `ueberholte_pakete()` auf einmal liefert. */
	public const PAKETE_SEITE = 200;

	/**
	 * Laeufe mit Paket, die ein neuerer Lauf desselben Monats vor einem Zeitpunkt ersetzt hat (Paket 4, LGP-0298-019) -
	 * mit der Nummer des neuesten Laufs, seitenweise nach Kennung.
	 *
	 * Durchsicht Paket 4 ([836]): Die Frist zaehlt ab dem ERSETZEN, nicht ab dem eigenen Lauf - ein Januarlauf, den ein
	 * Lauf im Maerz ersetzt, verlor sein Paket sonst am Tag darauf. Und gelesen wird ab einer Kennung: Die Zeile behaelt
	 * ihren Pfad, wenn das Paket geht, und nach 200 geraeumten Laeufen lieferte die Abfrage jeden Tag dieselben 200.
	 *
	 * @param string $vor     UTC, 'Y-m-d H:i:s'.
	 * @param int    $nach_id Nur Laeufe mit groesserer Kennung (die letzte der vorigen Seite).
	 * @return array<int, array{id: int, period: string, run_number: int, package_path: string, ersetzt_durch: int}>
	 */
	public static function ueberholte_pakete( string $vor, int $nach_id = 0 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, daily sweep.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.id, e.period, e.run_number, e.package_path, (SELECT MAX(n.run_number) FROM %i n WHERE n.period = e.period) AS ersetzt_durch FROM %i e WHERE e.id > %d AND e.package_path IS NOT NULL AND e.package_path <> %s AND EXISTS (SELECT 1 FROM %i n2 WHERE n2.period = e.period AND n2.run_number > e.run_number AND n2.created_at < %s) ORDER BY e.id LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				self::table(),
				$nach_id,
				'',
				self::table(),
				$vor,
				self::PAKETE_SEITE
			),
			ARRAY_A
		);
		$aus  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$aus[] = array(
				'id'            => (int) $row['id'],
				'period'        => (string) $row['period'],
				'run_number'    => (int) $row['run_number'],
				'package_path'  => (string) $row['package_path'],
				'ersetzt_durch' => (int) $row['ersetzt_durch'],
			);
		}
		return $aus;
	}

	/**
	 * The newest runs of a period, newest first - for the hourly report to the service (Paket 2, Schritt 5.7,
	 * LGP-0417-023: the service learns which months already went to the accountant as a plugin batch).
	 *
	 * @param string $period Period as YYYY-MM.
	 * @param int    $limit  Maximum number of runs.
	 * @return array<int, array<string, mixed>>
	 */
	public static function newest_runs( string $period, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE period = %s ORDER BY run_number DESC, id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$period,
				$limit
			),
			ARRAY_A
		);
		return array_map(
			static fn( array $row ): array => (array) self::hydrate( $row ),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Whether a period has changed since its newest export run.
	 *
	 * Answers three ways on purpose: `null` when there is nothing to compare -
	 * no export yet, or one written before this column existed. Claiming
	 * "unchanged" for a run whose source was never recorded would be an
	 * assertion beyond what is known.
	 *
	 * Paket 3 ([818]): Mit dem Abdruck von jetzt (`now`), damit G11 nennt, was sich geaendert hat (LGP-5151-021). Und
	 * null, wenn die Saldofest-App den Monat danach mit einem hoeheren Lauf abgeschlossen hat (LGP-1001-004): Dann liegt
	 * bei der Kanzlei deren Datei, nicht die dieses Exports, und die App fuehrt fuer ihren Lauf die Aenderungsmarke ([810]).
	 *
	 * @param string                                                           $period Period as YYYY-MM.
	 * @param array{order_count: int, refund_count: int, sum_total_cents: int} $now    Current fingerprint.
	 * @return array{run_number: int, changed: bool, before: array<string, int>, now: array<string, int>, stornos: array<int, array<string, mixed>>, rechnungen: array<int, array<string, mixed>>}|null
	 */
	public static function drift_since_export( string $period, array $now ): ?array {
		$row = self::newest_for_period( $period );
		if ( null === $row || null === ( $row['source_order_count'] ?? null ) ) {
			return null;
		}
		$dienst = \Saldofest\Sync\Rueckkanal::dienst( $period );
		if ( (int) ( $dienst['hoechster_lauf'] ?? 0 ) > (int) $row['run_number'] ) {
			return null;
		}
		$before = array(
			'order_count'     => (int) $row['source_order_count'],
			'refund_count'    => (int) $row['source_refund_count'],
			'sum_total_cents' => (int) $row['source_sum_cents'],
		);
		// Paket 3 (LGP-5152-018): und eine Rechnung, die im Stapel steht und seither storniert ist. Anzahl, Erstattungen
		// und Summe bleiben dabei gleich - aber ein neuer Lauf bucht die Bestellung unter ihrer Bestellnummer, ohne das
		// Bild der aufgehobenen Rechnung: Er waere eine andere Datei ([810]), und die bei der Kanzlei verweist auf einen
		// aufgehobenen Beleg.
		$stornos = \Saldofest\Archiv\StornoNachExport::im_lauf( $row );
		// Paket 4 (LGP-0298-010): und eine Rechnung, die erst nach dem Lauf zu einer Bestellung entstand, die er unter
		// ihrer Bestellnummer bucht - ohne Beleglink und ohne Bild. Auch das aendert keine der drei Zahlen.
		$rechnungen = \Saldofest\Archiv\RechnungNachExport::im_lauf( $row );
		return array(
			'run_number' => (int) $row['run_number'],
			'changed'    => $before !== $now || array() !== $stornos || array() !== $rechnungen,
			'before'     => $before,
			'now'        => $now,
			'stornos'    => $stornos,
			'rechnungen' => $rechnungen,
		);
	}

	/**
	 * Je Monat ab einem Monat der neueste Lauf - mit den Zahlen der Grundlage, die er festhielt (Paket 3, [821];
	 * LGP-0222-006). Eine Abfrage fuer alle Monate; der neueste je Monat wird hier ausgewaehlt.
	 *
	 * @param string $ab JJJJ-MM, der aelteste Monat.
	 * @return array<int, array<string, mixed>> Neueste Monate zuerst.
	 */
	public static function neueste_laeufe_seit( string $ab ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT period, run_number, source_order_count, source_refund_count, source_sum_cents FROM %i WHERE period >= %s ORDER BY period DESC, run_number DESC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$ab
			),
			ARRAY_A
		);
		$neueste = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$period = (string) $row['period'];
			if ( ! isset( $neueste[ $period ] ) ) {
				$neueste[ $period ] = $row;
			}
		}
		return array_values( $neueste );
	}

	/**
	 * Je Monat ab einem Monat die ganze Zeile des neuesten Laufs, mit vollen Wegen (Paket 3, LGP-5152-018).
	 *
	 * @param string $ab JJJJ-MM, der aelteste Monat.
	 * @return array<int, array<string, mixed>> Neueste Monate zuerst.
	 */
	public static function neueste_je_monat( string $ab ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE period >= %s ORDER BY period DESC, run_number DESC, id DESC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$ab
			),
			ARRAY_A
		);
		$neueste = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! isset( $neueste[ (string) $row['period'] ] ) ) {
				$neueste[ (string) $row['period'] ] = (array) self::hydrate( $row );
			}
		}
		return array_values( $neueste );
	}

	/**
	 * A single export row by id.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$id
			),
			ARRAY_A
		);
		return self::hydrate( is_array( $row ) ? $row : null );
	}

	/**
	 * All export rows, newest first (Blaupause 3.5 "Fruehere Exporte").
	 *
	 * @param int $limit Maximum number of rows.
	 * @return array<int, array<string, mixed>>
	 */
	public static function all( int $limit = 50 ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i ORDER BY id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$limit
			),
			ARRAY_A
		);
		return array_map(
			static fn( array $row ): array => (array) self::hydrate( $row ),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Number of export RUNS. A month exported twice counts twice - that is
	 * what a run is.
	 */
	public static function count(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
		// phpcs:enable
	}

	/**
	 * Number of distinct MONTHS a batch was created for (Befund 6-14).
	 *
	 * Blaupause 3.9 triggers the review request on the "zweiter
	 * Monats-Export" and says so in the sentence the merchant reads:
	 * "Saldofest hat jetzt zwei Monatsabschluesse fuer Sie erstellt." The
	 * trigger asked count() - runs - so a repeat run of the SAME month
	 * claimed two months, on the very screen where the merchant can see
	 * that it was one. Asking for a review with a sentence the merchant
	 * knows to be wrong is the worst possible moment to ask.
	 */
	public static function count_periods(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT period) FROM %i', self::table() ) );
		// phpcs:enable
	}

	/**
	 * The oldest month a batch was ever created for, or null before the first one.
	 *
	 * The month reminder starts there: before the first batch, which month the
	 * Kanzlei takes over first is an agreement with her, not a gap.
	 */
	public static function erster_monat(): ?string {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$monat = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(period) FROM %i', self::table() ) );
		// phpcs:enable
		return is_string( $monat ) && '' !== $monat ? $monat : null;
	}

	/**
	 * Die Fassung dieses Plugins, wie sie an einem neuen Lauf steht (Paket 3, LGP-0423-002) - oder null ausserhalb von
	 * WordPress.
	 */
	public static function fassung(): ?string {
		return defined( 'SALDOFEST_VERSION' ) ? (string) SALDOFEST_VERSION : null;
	}

	/**
	 * Die Jahre, in denen es Laeufe gibt, und wie viele je Jahr - neueste zuerst (Paket 3, LGP-0297-003).
	 *
	 * „Frühere Exporte“ zeigte hoechstens die 500 juengsten Laeufe; ein aelterer war ueber keine Flaeche mehr zu
	 * erreichen. Jetzt fuehrt die Liste ueber Jahr und Monat zu jedem.
	 *
	 * @return array<string, int> JJJJ => Zahl der Laeufe.
	 */
	public static function jahre(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT LEFT(period, 4) AS jahr, COUNT(*) AS laeufe FROM %i GROUP BY LEFT(period, 4) ORDER BY jahr DESC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table()
			),
			ARRAY_A
		);
		$jahre = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$jahre[ (string) $row['jahr'] ] = (int) $row['laeufe'];
		}
		return $jahre;
	}

	/**
	 * Die Monate eines Jahres, in denen es Laeufe gibt, und wie viele je Monat - neueste zuerst (Paket 3, LGP-0297-003).
	 *
	 * @param string $jahr JJJJ.
	 * @return array<string, int> JJJJ-MM => Zahl der Laeufe.
	 */
	public static function monate_im_jahr( string $jahr ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT period, COUNT(*) AS laeufe FROM %i WHERE period >= %s AND period <= %s GROUP BY period ORDER BY period DESC', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$jahr . '-01',
				$jahr . '-12'
			),
			ARRAY_A
		);
		$monate = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$monate[ (string) $row['period'] ] = (int) $row['laeufe'];
		}
		return $monate;
	}

	/**
	 * Die Laeufe eines Jahres (JJJJ) oder eines Monats (JJJJ-MM) - neueste zuerst (Paket 3, LGP-0297-003, LGP-0423-011).
	 *
	 * @param string $zeitraum JJJJ oder JJJJ-MM.
	 * @param int    $limit    Hoechstens so viele.
	 * @return array<int, array<string, mixed>>
	 */
	public static function im_zeitraum( string $zeitraum, int $limit ): array {
		global $wpdb;
		$von = 7 === strlen( $zeitraum ) ? $zeitraum : $zeitraum . '-01';
		$bis = 7 === strlen( $zeitraum ) ? $zeitraum : $zeitraum . '-12';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE period >= %s AND period <= %s ORDER BY period DESC, run_number DESC, id DESC LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table(),
				$von,
				$bis,
				$limit
			),
			ARRAY_A
		);
		return array_map(
			static fn( array $row ): array => (array) self::hydrate( $row ),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Die Dateinamen, die die Tabelle kennt - je Lauf die drei Wege, nur der Name (Paket 3, LGP-0422-014).
	 *
	 * Eine Datei im Exportordner, deren Name hier fehlt, gehoert zu keinem Lauf der Liste - etwa nach einer
	 * zurueckgespielten Datenbanksicherung (`Archiv\Waisen`).
	 *
	 * @return array<int, string>
	 */
	public static function bekannte_dateinamen(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT file_path, companion_path, package_path FROM %i', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table()
			),
			ARRAY_A
		);
		$namen = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			foreach ( array( 'file_path', 'companion_path', 'package_path' ) as $spalte ) {
				$wert = (string) ( $row[ $spalte ] ?? '' );
				if ( '' !== $wert ) {
					$namen[] = basename( str_replace( '\\', '/', $wert ) );
				}
			}
		}
		return $namen;
	}

	/**
	 * Woran sich ein Zwischenergebnis ueber die Tabelle messen laesst: Zahl der Laeufe und der juengste (Paket 3).
	 *
	 * Ein neuer Lauf aendert ihn; ein gespeichertes Ergebnis mit einem anderen Stand gilt nicht mehr.
	 */
	public static function stand(): string {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS laeufe, COALESCE(MAX(id), 0) AS juengster FROM %i', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				self::table()
			),
			ARRAY_A
		);
		return (int) ( $row['laeufe'] ?? 0 ) . ':' . (int) ( $row['juengster'] ?? 0 );
	}
}
