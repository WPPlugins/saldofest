<?php
/**
 * Activation and schema management (Blaupause 4.3 plugin persistence, 4.10).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

use Saldofest\Export\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and migrates the plugin tables. Versioned via saldofest_schema_version;
 * columns are never removed in 1.x (Blaupause 4.10).
 */
final class Install {

	// 10 ([577]): saldofest_exports.sum_total_cents - die Summe aller Umsaetze eines
	// Laufs, NULL auf aelteren Zeilen; die Liste zeigt dort einen Strich.
	// 11 (Befund B-5): saldofest_invoices.delivery_claimed_at - wer eine Zustellung
	// gerade in der Hand hat. Zwei ueberlappende Cron-Laeufe schickten dieselbe
	// Rechnung sonst zweimal an dieselbe Kundin.
	// 12 (Befund M-6): KEY delivery_status auf saldofest_invoices. Drei Stellen
	// filtern danach - der Zustellfeger in jeder Cron-Runde, der Reiter
	// "Zustellung fehlgeschlagen" und seine Zaehlung -, und keine fand einen
	// Index vor. In einem GESUNDEN Archiv trifft der Filter nichts, und genau
	// dann liest MySQL die ganze Tabelle, um das festzustellen.
	// 18 (Paket 3, LGP-0423-002): saldofest_exports.plugin_version - die Fassung, die den Lauf geschrieben hat; NULL auf
	// aelteren Zeilen. Nach einem Fehler im Schreiber laesst sich damit sagen, welche Laeufe er getroffen hat.
	// 19 (Paket 4, LGP-0418-001, LGP-5159-004): saldofest_invoices.invoice_data - die Daten, aus denen der Beleg
	// gebaut wurde. Ein Storno spiegelt sie, statt die Bestellung von heute mit den Einstellungen von heute neu zu
	// lesen; NULL auf aelteren Zeilen (dort bleibt der alte Weg).
	// 20 (Paket 4, LGP-0231-014): saldofest_invoices.delivered_to - die Adresse, an die die Rechnung ging. Die Ansicht
	// nannte die Adresse, die die Bestellung HEUTE traegt; NULL auf aelteren Zeilen (dort bleibt es dabei).
	private const SCHEMA_VERSION = '20';

	/** Welche Plugin-Fassung zuletzt lief, und seit wann (LGP-0422-009). */
	private const FASSUNG = 'saldofest_plugin_fassung';

	/**
	 * Die Tabellen, die nach dem letzten Versuch nicht auf InnoDB stehen, je mit ihrer Speicherform (LGP-0230-011) -
	 * oder keine Option, wenn alle stehen. Der Hinweis auf den Saldofest-Seiten liest sie.
	 */
	public const OHNE_INNODB = 'saldofest_ohne_innodb';

	/**
	 * Wie lange die Aktivierung auf eine Wanderung wartet, die eine andere Anfrage gerade faehrt (LGP-0422-016). Danach
	 * tritt sie beiseite: Die andere Anfrage wandert zu Ende, und die naechste prueft es nach.
	 */
	private const AKTIVIERUNG_WARTET_S = 5;

	/**
	 * Wie lange ein ALTER auf seine Metadaten-Sperre wartet (LGP-0230-011). Die Voreinstellung von `lock_wait_timeout`
	 * ist ein Jahr - ein ALTER hinter einer offenen Transaktion hielte die Anfrage und jede weitere Abfrage auf die
	 * Tabelle so lange auf. Wer die Sperre nicht bekommt, scheitert laut, und die naechste Wanderung versucht es wieder.
	 */
	private const ALTER_WARTET_S = 5;

	/**
	 * Activation hook: create tables and the wizard pointer flag.
	 *
	 * Befund 6-18: `$network_wide` was not read, so activating the plugin for
	 * a whole network created the tables of exactly ONE site - the main one -
	 * while every other shop of the network ran against tables that do not
	 * exist. WordPress hands the flag over; the plugin simply took no
	 * parameter.
	 *
	 * @param bool $network_wide Whether the plugin was activated network-wide.
	 */
	public static function activate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			self::for_every_site( array( self::class, 'activate_one' ) );
			return;
		}
		self::activate_one();
	}

	/**
	 * The PHP extensions the readme names, in the readme's order, so the
	 * notice and the text show the same list. mbstring first: without it no
	 * batch is written. simplexml and zlib are needed by the e-invoice
	 * libraries.
	 */
	public const REQUIRED_EXTENSIONS = array( 'mbstring', 'openssl', 'dom', 'libxml', 'simplexml', 'zlib', 'zip', 'gd' );

	/** The one extension without which the booking export itself does not run. */
	public const EXPORT_EXTENSION = 'mbstring';

	/**
	 * What each extension carries: the export, the connection to the app
	 * (key storage), the e-invoice (XML, PDF compression, images), or the
	 * ZIP files (document image package, yearly invoice archive, bulk download).
	 *
	 * @var array<string, string>
	 */
	public const ERWEITERUNG_FUNKTION = array(
		'mbstring'  => 'export',
		'openssl'   => 'verbindung',
		'dom'       => 'erechnung',
		'libxml'    => 'erechnung',
		'simplexml' => 'erechnung',
		'zlib'      => 'erechnung',
		'gd'        => 'erechnung',
		'zip'       => 'zip',
	);

	/**
	 * The sentence about missing extensions - with exactly what they stop.
	 *
	 * @param array<int, string> $missing Missing extensions.
	 */
	public static function fehlende_erweiterungen_satz( array $missing ): string {
		$namen  = array(
			'verbindung' => __( 'die Verbindung zur Saldofest-App', 'saldofest' ),
			'erechnung'  => __( 'die E-Rechnung', 'saldofest' ),
			'zip'        => __( 'das Belegbilder-Paket, das Jahrespaket der Rechnungen und der Sammeldownload', 'saldofest' ),
		);
		$fehlen = array();
		foreach ( $missing as $erweiterung ) {
			$funktion = self::ERWEITERUNG_FUNKTION[ $erweiterung ] ?? '';
			if ( isset( $namen[ $funktion ] ) ) {
				$fehlen[ $funktion ] = $namen[ $funktion ];
			}
		}
		$fehlt = Format::enumerate( array_values( $fehlen ) );
		if ( in_array( self::EXPORT_EXTENSION, $missing, true ) ) {
			if ( '' === $fehlt ) {
				return sprintf(
					/* translators: %s: comma-separated list of missing PHP extensions */
					__( 'Saldofest vermisst diese PHP-Erweiterungen: %s. Ohne mbstring entsteht kein Buchungsstapel. Fragen Sie Ihren Hoster, ob er sie einschalten kann.', 'saldofest' ),
					implode( ', ', $missing )
				);
			}
			return sprintf(
				/* translators: 1: comma-separated list of missing PHP extensions, 2: the features that stop, e.g. "die E-Rechnung" */
				__( 'Saldofest vermisst diese PHP-Erweiterungen: %1$s. Ohne mbstring entsteht kein Buchungsstapel; ohne die übrigen fehlen %2$s. Fragen Sie Ihren Hoster, ob er sie einschalten kann.', 'saldofest' ),
				implode( ', ', $missing ),
				$fehlt
			);
		}
		return sprintf(
			/* translators: 1: comma-separated list of missing PHP extensions, 2: the features that stop, e.g. "die E-Rechnung" */
			__( 'Saldofest vermisst diese PHP-Erweiterungen: %1$s. Der Buchungsexport läuft ohne sie; es fehlen %2$s. Fragen Sie Ihren Hoster, ob er sie einschalten kann.', 'saldofest' ),
			implode( ', ', $missing ),
			'' !== $fehlt ? $fehlt : implode( ', ', $missing )
		);
	}

	/** Wo die Aktivierungspruefung ihr Ergebnis hinterlegt. */
	public const MISSING_EXTENSIONS_OPTION = 'saldofest_missing_extensions';

	/**
	 * Welche der zugesagten Erweiterungen fehlen? (Befund C8-8)
	 *
	 * `plugin/readme.txt` sagt: "fehlt eine, sagt das Plugin es beim
	 * Aktivieren und nennt sie." Es gab keine solche Pruefung - im ganzen
	 * Plugin kein einziges `extension_loaded()`. Ohne die Zip-Erweiterung
	 * brach stattdessen der ERSTE Export mitten im Lauf ab, nach dem
	 * CSV-Teil, mit einem `\Error`, den der einzige Fang nicht nimmt.
	 *
	 * @return array<int, string> Fehlende Erweiterungen, in der Reihenfolge des readme.
	 */
	public static function missing_extensions(): array {
		$missing = array();
		foreach ( self::REQUIRED_EXTENSIONS as $extension ) {
			if ( ! extension_loaded( $extension ) ) {
				$missing[] = $extension;
			}
		}
		return $missing;
	}

	/**
	 * Activation for the site that is currently switched to.
	 */
	public static function activate_one(): void {
		// LGP-0422-016: unter demselben Riegel wie jede andere Wanderung (B-8). Bis zum 12.10.2026 wanderte die Aktivierung
		// ohne ihn - und jede Shop-Anfrage derselben Sekunde bekam ihn frei, weil die Aktivierung ihn nie nahm. Anders als
		// eine Seitenanfrage wandert die Aktivierung auch auf dem aktuellen Stand: Tabellen anlegen und Speicherform
		// pruefen, ohne eine Einmal-Umstellung - Deaktivieren und Aktivieren bleibt so der Weg, eine fehlende Tabelle oder
		// eine gescheiterte InnoDB-Umstellung neu anzustossen.
		self::unter_riegel( self::AKTIVIERUNG_WARTET_S, true );
		// Paket 2, Bauplan 3.7: Waehrend das Plugin aus war, hat der Aenderungszaehler nichts gesehen. Ein gespeicherter
		// Monatsstand ist Arbeitsdaten - er wird neu gerechnet, statt einem Stand zu trauen, der vielleicht veraltet ist.
		\Saldofest\Monatsstand\Lauf::alle_vergessen();
		// Paket 4 (LGP-0422-002): und eine Pause des Rechnungsmoduls endet hier.
		Invoice\Pause::beenden( time() );
		// Befund C8-8: die Zusage des readme, jetzt als Code. Das Ergebnis
		// wird abgelegt statt sofort gezeigt: Waehrend der Aktivierung laeuft
		// noch keine Admin-Seite, auf der eine Meldung stehen koennte.
		//
		// Das Plugin schaltet sich NICHT ab. Der Kern - der DATEV-Export -
		// laeuft ohne diese Erweiterungen; betroffen sind die E-Rechnung
		// (dom, libxml, mbstring, gd) und das Belegbilder-Paket (zip). Ein
		// Haendler, der nur exportieren will, verliert sonst eine Funktion,
		// die er hat, wegen einer, die er nicht braucht.
		$missing = self::missing_extensions();
		if ( array() === $missing ) {
			delete_option( self::MISSING_EXTENSIONS_OPTION );
		} else {
			update_option( self::MISSING_EXTENSIONS_OPTION, $missing, false );
		}
		// One-time dismissible pointer to the wizard (Blaupause 3.3, J2).
		if ( false === get_option( 'saldofest_activation_notice_dismissed', false ) ) {
			update_option( 'saldofest_activation_notice_dismissed', '0', false );
		}
	}

	/**
	 * Deactivation hook (Befund 6-18): unschedule everything.
	 *
	 * There was no deactivation routine at all. Eleven cron events survived
	 * switching the plugin off - callbacks that no longer exist, firing on
	 * schedule and doing nothing, until somebody reinstalled.
	 *
	 * Data is NOT touched: that is `uninstall.php`'s decision, it has a
	 * switch, and its default is off for exactly this reason - losing a chart
	 * of accounts to a deactivate/reactivate cycle would be worse than a few
	 * option rows left behind.
	 *
	 * @param bool $network_wide Whether the plugin was deactivated network-wide.
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			self::for_every_site(
				static function (): void {
					Cron::clear_all();
					Invoice\Pause::beginnen( time() );
				}
			);
			return;
		}
		Cron::clear_all();
		// Paket 4 (LGP-0422-002): Was in der Pause bezahlt wird, bekommt keine Rechnung - der Reiter nennt es danach.
		Invoice\Pause::beginnen( time() );
	}

	/**
	 * Run a callback once per site of the network, in batches.
	 *
	 * `get_sites()` is unbounded by default; a large network would exhaust
	 * the memory limit of an activation request. The batch size is the same
	 * order of magnitude WordPress core uses for its own network loops.
	 *
	 * @param callable $callback What to run while switched to each site.
	 */
	private static function for_every_site( callable $callback ): void {
		$offset = 0;
		$batch  = 100;
		while ( true ) {
			$ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => $batch,
					'offset' => $offset,
				)
			);
			if ( ! is_array( $ids ) || array() === $ids ) {
				return;
			}
			foreach ( $ids as $blog_id ) {
				switch_to_blog( (int) $blog_id );
				$callback();
				restore_current_blog();
			}
			if ( count( $ids ) < $batch ) {
				return;
			}
			$offset += $batch;
		}
	}

	/**
	 * Nach einem Update der Plugin-Fassung (Paket 2, Schritt 5.2; LGP-0422-009, Zustandsliste §4.14).
	 *
	 * Bis zum 12.10.2026 blieb nach dem Update, das der rote Hinweis „Plugin zu alt“ verlangt, genau dieser Hinweis bis
	 * zu sechs Stunden stehen: Ein Fassungswechsel löste keinen neuen Versuch aus. `upgrader_process_complete` taugt dafür
	 * nicht - der Haken läuft noch im alten Code. Gefragt wird deshalb hier, am ersten Seitenaufruf der neuen Fassung.
	 */
	public static function fassung_pruefen(): void {
		$roh = get_option( self::FASSUNG, null );
		$alt = is_array( $roh ) ? (string) ( $roh['fassung'] ?? '' ) : '';
		if ( SALDOFEST_VERSION === $alt ) {
			return;
		}
		update_option(
			self::FASSUNG,
			array(
				'fassung' => SALDOFEST_VERSION,
				'seit'    => time(),
			),
			true
		);
		// Auch beim ersten Mal: Wer von einer Fassung ohne diese Marke kommt, hat ebenfalls aktualisiert - und ein
		// gehaltenes „Plugin zu alt“ soll dann nicht „wird geprüft“ sagen, ohne dass etwas prüft.
		self::nach_fassungswechsel( $alt, SALDOFEST_VERSION );
		// Paket 4 (LGP-0422-008): Der Zwischenspeicher der E-Rechnung traegt die Fassung im Namen - nach jedem Update ist
		// er kalt, nicht nur nach einem Schemawechsel. Der Warmlauf lief bisher nur in `migrate()`, und die erste Rechnung
		// nach dem Update zahlte die kalte Erzeugung im Statushaken der Kasse.
		\Saldofest\Invoice\CacheWarmup::schedule_now();
	}

	/**
	 * Seit wann die laufende Fassung läuft - oder null, wenn es noch keiner gemerkt hat.
	 */
	public static function fassung_seit(): ?int {
		$roh = get_option( self::FASSUNG, null );
		return is_array( $roh ) && isset( $roh['seit'] ) && is_numeric( $roh['seit'] ) ? (int) $roh['seit'] : null;
	}

	/**
	 * Hält die Leitung an der Fassung (V1, V2), prüft sie sofort neu: die Probe nach der Ausgabe dieser Seite
	 * (`GET /v1/exports` - die Status-Abfrage bewiese keine Fassung) und die Warteschlange in fünf Sekunden.
	 *
	 * @param string $alt Die Fassung vorher.
	 * @param string $neu Die Fassung jetzt.
	 */
	public static function nach_fassungswechsel( string $alt, string $neu ): void {
		if ( $alt === $neu ) {
			return;
		}
		// LGP-0225-004 (Schritt 5.3): Eine abgelehnte Einstellung geht nach dem Update noch einmal hinaus.
		Sync\SettingsPush::nach_update();
		$stand = Sync\Leitung::stand();
		if ( null === $stand || ! in_array( $stand['zustand'], array( Sync\Leitung::V1_PLUGIN_ALT, Sync\Leitung::V2_APP_ALT ), true ) ) {
			return;
		}
		Sync\Leitung::probe_vorziehen();
		add_action(
			'shutdown',
			static function (): void {
				// LGP-5153-001: ohne PHP-FPM nicht in derselben Anfrage - sonst hielte die Probe die Seite fest.
				if ( Sync\DailySync::antwort_beenden() ) {
					Sync\Leitung::probe();
					return;
				}
				Sync\DailySync::nachlauf_planen();
			},
			95
		);
		Sync\PushQueue::nach_freigabe();
	}

	/**
	 * Runs dbDelta when the stored schema version is outdated. Hooked to
	 * `init` (priority 1) and `admin_init`, so an update migrates without a
	 * reactivation before the first checkout can issue an invoice.
	 */
	public static function maybe_migrate(): void {
		if ( get_option( 'saldofest_schema_version' ) === self::SCHEMA_VERSION ) {
			return;
		}

		/*
		 * BEFUND B-8: Die Wanderung hing ohne Riegel an `init` und
		 * `admin_init`, also an JEDER Anfrage - und `saldofest_schema_version` wird
		 * erst in der LETZTEN Zeile von `migrate()` gesetzt. Auf einem Shop
		 * mit Verkehr lief in der Minute nach einem Update alles dazwischen in
		 * so vielen Kopien gleichzeitig, wie Anfragen offen waren:
		 * die alte Umnummerierung doppelter Laeufe, fuenf `dbDelta()`, `convert_engines()`,
		 * `backfill_dedupe_keys()`, `relativise_paths()` in Stapeln ueber
		 * beide grossen Tabellen.
		 *
		 * Besonders unangenehm ist `convert_engines()`: `ALTER TABLE` braucht
		 * eine Metadaten-Sperre, und die gehorcht NICHT
		 * `innodb_lock_wait_timeout`, sondern `lock_wait_timeout`
		 * (Voreinstellung: ein Jahr). Laeuft gleichzeitig eine Ziehung mit
		 * offener Transaktion, wartet das `ALTER` - und jede weitere Abfrage
		 * auf diese Tabelle stellt sich dahinter. Die Frist aus `LOCK_WAIT_S`
		 * hilft dagegen nicht.
		 *
		 * Der Riegel ist derselbe, der sich beim Export bewaehrt hat, und mit
		 * derselben Eigenschaft: `GET_LOCK(name, 0)` - wer ihn nicht bekommt,
		 * tut nichts und kommt bei der naechsten Anfrage wieder. Und er haengt
		 * an der VERBINDUNG: Stirbt der Prozess mitten in der Wanderung,
		 * schliesst der Server die Verbindung und gibt den Riegel von selbst
		 * her. Es gibt in `wpdb` keinen Weg zu einer dauerhaften Verbindung,
		 * also auch keinen zu einem Riegel, der den Prozess ueberlebt.
		 */
		self::unter_riegel( 0, false );
	}

	/**
	 * Wandern unter dem Riegel - fuer jeden Weg, der wandert (Befund B-8, LGP-0422-016).
	 *
	 * Wer den Riegel bekommt, liest den Stand frisch aus der Datenbank: Der Wert von eben steht im Zwischenspeicher
	 * dieser Anfrage, und hat eine andere Anfrage die Wanderung zwischen dem Lesen und dem Riegel beendet, war der
	 * Riegel frei - und dieselbe Wanderung lief ein zweites Mal.
	 *
	 * @param int  $warten Sekunden, die dieser Weg auf den Riegel wartet; 0 tritt sofort beiseite.
	 * @param bool $immer  Auch auf dem aktuellen Stand wandern (Aktivierung): Tabellen und Speicherform, keine
	 *                     Einmal-Umstellung.
	 */
	private static function unter_riegel( int $warten, bool $immer ): void {
		if ( ! self::lock_migration( $warten ) ) {
			return;
		}
		try {
			$stand = self::gespeicherter_stand();
			if ( ! $immer && self::SCHEMA_VERSION === $stand ) {
				return;
			}
			self::migrate( null === $stand ? 0 : (int) $stand );
		} finally {
			self::unlock_migration();
		}
	}

	/**
	 * Der gespeicherte Schemastand, an jedem Zwischenspeicher vorbei - oder null, wenn es keinen gibt.
	 */
	private static function gespeicherter_stand(): ?string {
		global $wpdb;
		wp_cache_delete( 'saldofest_schema_version', 'options' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- genau das Gegenteil eines Zwischenspeichers: der Wert, den eine andere Anfrage eben geschrieben hat.
		$wert = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'saldofest_schema_version' ) );
		return null === $wert ? null : (string) $wert;
	}

	/**
	 * Der Name des Wanderungsriegels (Befund B-8).
	 *
	 * Benannte MySQL-Riegel gelten fuer den ganzen Server, also traegt der
	 * Name den Tabellenpraefix - zwei WordPress-Installationen auf einem
	 * Server duerfen einander nicht aufhalten, und in einem Netzwerk wandert
	 * jede Seite fuer sich. MySQL begrenzt den Namen auf 64 Zeichen, deshalb
	 * gehasht - dieselbe Bauart wie `ExportsRepo::lock_name()`.
	 */
	private static function migration_lock_name(): string {
		// Paket 3 ([821], LGP-5055-013): mit der Datenbank - `GET_LOCK` gilt serverweit.
		return Riegel::name( 'saldofest_migrate_' );
	}

	/**
	 * Den Riegel nehmen.
	 *
	 * @param int $warten Sekunden; 0 wartet nicht.
	 * @return bool Ob diese Anfrage die Wanderung fahren darf.
	 */
	private static function lock_migration( int $warten ): bool {
		global $wpdb;
		Riegel::zum_schreiber(); // LGP-2386-001.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, not a query result.
		$taken = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::migration_lock_name(), max( 0, $warten ) ) );
		return Riegel::genommen( $taken ); // LGP-5154-005: unter SQLite lief die Wanderung sonst nie.
	}

	/**
	 * Den Riegel zurueckgeben. Gefahrlos, auch ohne ihn zu halten.
	 */
	private static function unlock_migration(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, not a query result.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::migration_lock_name() ) );
	}

	/**
	 * Create/upgrade the plugin tables via dbDelta.
	 *
	 * LGP-0422-010: Jede Einmal-Umstellung traegt den Stand, mit dem sie kam, und laeuft nur, wenn die Wanderung ihn
	 * ueberschreitet - die Bauart, die WooCommerce selbst nutzt. Bis zum 12.10.2026 lief jede bei JEDEM Schemawechsel,
	 * gleich von welchem Stand aus: `relativise_paths()` (Stand 9) las in der ersten Anfrage nach jedem Update beide
	 * Archivtabellen ganz, mit `SELECT *` samt Pruefbericht, um festzustellen, dass seit Stand 9 nur relative Wege darin
	 * stehen - und das konnte ein Bezahlvorgang sein. Was jede Wanderung braucht, laeuft weiter jedes Mal: `dbDelta()`
	 * (es vergleicht nur) und die Pruefung der Speicherform, die eine Zusage ist, keine Umstellung.
	 *
	 * @param int $von Der gespeicherte Stand; 0, wenn es keinen gibt - eine neue Installation, oder eine nach einer
	 *                 Deinstallation mit Schalter, die das Archiv behaelt (§ 147 AO) und den Stand nicht. Von 0 aus laeuft
	 *                 jede Umstellung; auf leeren Tabellen tut sie nichts.
	 */
	private static function migrate( int $von ): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		// Schema 8 (Befund A5-7): die F-E03-Leiter aus 6.1. Der Katalog
		// verspricht "automatische Wiederholung nach 15 min und 2 h, danach
		// Aufgabe in der Liste"; gebaut war keine Wiederholung, und der
		// Zustellfeger sah `failed` ueberhaupt nie an. `delivery_attempts`
		// und `delivery_next_attempt_at` tragen die Sprosse; NULL im zweiten
		// Feld heisst "Leiter zu Ende" und ist genau der Zustand, den die
		// Liste als Aufgabe zeigt.
		$charset = $wpdb->get_charset_collate();
		$exports = $wpdb->prefix . 'saldofest_exports';
		$log     = $wpdb->prefix . 'saldofest_log';

		// Schema 7 (Befund A1-04) repaired duplicate run numbers here before the unique index below. Paket 2, Schritt 6.8
		// (LGP-0220-014, [773] F12): the repair gave the later duplicate MAX+1 and could jump it over a real follow-up run;
		// run numbers now run on across plugin and app, gaps are allowed, and no installation older than schema 7 exists.

		// ENGINE=InnoDB for the same reason as the invoice tables (see
		// below): on MyISAM the transaction around the draw would do nothing.
		dbDelta(
			"CREATE TABLE {$exports} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				period char(7) NOT NULL,
				run_number int(11) NOT NULL,
				line_count int(11) NOT NULL,
				sum_cents bigint(20) NOT NULL,
				sum_total_cents bigint(20) NULL,
				sha256 char(64) NOT NULL,
				file_path text NOT NULL,
				companion_path text NOT NULL,
				package_path text NULL,
				warnings_json longtext NULL,
				source_order_count int(11) NULL,
				source_refund_count int(11) NULL,
				source_sum_cents bigint(20) NULL,
				lauf_digest char(64) NULL,
				plugin_version varchar(20) NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY period_run (period, run_number),
				KEY period (period)
			) ENGINE=InnoDB {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$log} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				ts datetime NOT NULL,
				level varchar(10) NOT NULL,
				code varchar(40) NOT NULL,
				message text NOT NULL,
				context_json longtext NULL,
				PRIMARY KEY  (id)
			) {$charset};"
		);

		$invoices = $wpdb->prefix . 'saldofest_invoices';
		$counter  = $wpdb->prefix . 'saldofest_invoice_counter';

		// Schema per Blaupause 4.x "Plugin-eigene Persistenz".
		dbDelta(
			"CREATE TABLE {$invoices} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				woo_order_id bigint(20) unsigned NOT NULL,
				number varchar(64) NOT NULL,
				type varchar(20) NOT NULL DEFAULT 'invoice',
				cancels_invoice_id bigint(20) unsigned NULL,
				issue_date date NOT NULL,
				period char(7) NOT NULL,
				currency char(3) NOT NULL DEFAULT 'EUR',
				total_gross_cents bigint(20) NOT NULL,
				total_tax_cents bigint(20) NOT NULL,
				format varchar(20) NOT NULL DEFAULT 'zugferd',
				leitweg_id varchar(64) NULL,
				xml_path text NULL,
				pdf_path text NULL,
				sha256 char(64) NOT NULL,
				sha256_xml char(64) NULL,
				dedupe_key varchar(80) NULL,
				validation_status varchar(20) NOT NULL,
				validation_report_json longtext NULL,
				invoice_data longtext NULL,
				delivery_status varchar(20) NOT NULL DEFAULT 'not_sent',
				delivered_at datetime NULL,
				delivered_to text NULL,
				delivery_error text NULL,
				delivery_attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				delivery_next_attempt_at datetime NULL,
				delivery_claimed_at datetime NULL,
				created_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY number (number),
				UNIQUE KEY dedupe_key (dedupe_key),
				KEY woo_order_id (woo_order_id),
				KEY period (period),
				KEY delivery_status (delivery_status, id)
			) ENGINE=InnoDB {$charset};"
		);

		// Dedicated single-row counter carrying the numbering lock: number
		// draws run as InnoDB transaction + SELECT ... FOR UPDATE on this row
		// (Blaupause 5.9.3; the row lives outside saldofest_invoices because that
		// table enforces UNIQUE(number) for real documents only).
		//
		// ENGINE=InnoDB is spelled out on both tables (Befund D-8): on
		// MyISAM there are neither transactions nor row locks, so the
		// numbering lock would do nothing and a rollback would silently
		// keep the row - without an error anywhere. dbDelta never changes
		// the engine of an existing table, which is what the conversion
		// below is for.
		dbDelta(
			"CREATE TABLE {$counter} (
				id tinyint(1) unsigned NOT NULL,
				next_number bigint(20) unsigned NOT NULL,
				counter_year int(11) NOT NULL,
				PRIMARY KEY  (id)
			) ENGINE=InnoDB {$charset};"
		);

		// Schema 13 (Paket 2, DECISIONS [753]): der Monatsstand - Lauf, Teilergebnisse, Zeilen. Arbeitsdaten, die sich
		// jederzeit aus dem Shop neu rechnen lassen; die Deinstallation loescht sie immer. Schema 15 (Bauplan 3.7,
		// DECISIONS [756]): der Aenderungszaehler je Bestellung und Erstattung.
		foreach ( \Saldofest\Monatsstand\Tabellen::aufbau( $charset ) as $tabelle ) {
			dbDelta( $tabelle );
		}
		// Schema 14 zaehlte je Monat in einer Zeile - die hat nie ein Haendler gesehen (nur der Zweig von Paket 2), und
		// unter gleichzeitigen Rechnungen lehnte MariaDB 11 sie ab ([756]). Wo sie in einer Werkstatt steht, geht sie.
		if ( $von < 15 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- eine eigene, nie ausgelieferte Tabelle.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'saldofest_monatsstand_aenderung' ) );
		}

		self::convert_engines();
		// Schema 4: the dedupe key arrived with its unique index; every document written since carries one.
		if ( $von < 4 ) {
			self::backfill_dedupe_keys();
		}
		// Schema 19 (Paket 4, LGP-0231-007): gespeicherte Werkssaetze gehen, damit eine Berichtigung sie erreicht.
		if ( $von < 19 ) {
			\Saldofest\Invoice\InvoiceSettings::werkssaetze_entfernen();
		}
		// Schema 16 (Paket 2, Schritt 5.2): Die vier Dienstzustände ziehen aus der Zugangszeile in die Leitung.
		if ( $von < 16 ) {
			\Saldofest\Sync\Leitung::umwandern();
		}
		// Schemastand 9 (Befund A10-11): absolute Wege werden relativ. Seit Stand 9 schreibt jede Stelle relativ.
		if ( $von < 9 ) {
			self::relativise_paths();
		}
		// Schema 5 (Paket 12a): the serializer cache moved out of the web
		// root. Existing installs still have executable PHP under
		// uploads/saldofest/cache - it goes here, not on the next release.
		if ( $von < 5 ) {
			Storage::purge_legacy_cache();
		}
		// A5-10: Ein Update leert den Kompilat-Cache - er traegt die
		// Plugin-Version im Namen. Ohne diesen Anstoss zahlt die erste
		// Rechnung danach den kalten Lauf, im Zweifel im Checkout einer
		// Kundin. Der Warmlauf holt ihn dorthin, wo niemand wartet.
		\Saldofest\Invoice\CacheWarmup::schedule_now();
		update_option( 'saldofest_schema_version', self::SCHEMA_VERSION, false );
	}

	/**
	 * Schemastand 9 (Befund A10-11): Die fünf Wegspalten werden relativ.
	 *
	 * `saldofest_exports.file_path`, `companion_path`, `package_path` und
	 * `saldofest_invoices.pdf_path`, `xml_path` trugen ABSOLUTE Wege. Ein Umzug des
	 * Dokumentenstamms — anderer Hoster, anderer Container, eine Sicherung
	 * unter einem anderen Mount — machte damit auf einen Schlag jede
	 * gespeicherte Datei unsichtbar: für den Download, für die Zustellung und
	 * für die Archivprüfung, die daraufhin „Datei fehlt" für ein
	 * vollständiges Archiv meldet.
	 *
	 * Die Zeilen werden einmal umgeschrieben. `Storage::strip_root()`
	 * entscheidet dabei auch den Fall, für den es diese Migration gibt: Ist
	 * der Stamm schon ein anderer, fällt alles bis zum letzten
	 * „/saldofest/" weg, und die Zeile findet ihre Datei wieder.
	 *
	 * In Stapeln, weil ein Archiv zehntausende Zeilen haben kann und eine
	 * Migration in einem Admin-Request läuft.
	 */
	private static function relativise_paths(): void {
		global $wpdb;
		$root = Storage::root();
		if ( null === $root ) {
			// Ohne Uploadverzeichnis gibt es keinen Stamm, gegen den man
			// kürzen könnte. Der Schemastand wird trotzdem gesetzt: Die
			// Spalten bleiben absolut und werden weiterhin gelesen.
			return;
		}
		$tables = array(
			$wpdb->prefix . 'saldofest_exports'  => array( 'file_path', 'companion_path', 'package_path' ),
			$wpdb->prefix . 'saldofest_invoices' => array( 'pdf_path', 'xml_path' ),
		);
		foreach ( $tables as $table => $columns ) {
			$after = 0;
			$batch = 200;
			while ( true ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table, identifiers through %i.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d',
						$table,
						$after,
						$batch
					),
					ARRAY_A
				);
				// phpcs:enable
				if ( ! is_array( $rows ) || array() === $rows ) {
					break;
				}
				foreach ( $rows as $row ) {
					$after  = (int) $row['id'];
					$update = array();
					foreach ( $columns as $column ) {
						$value = $row[ $column ] ?? null;
						if ( ! is_string( $value ) || '' === $value ) {
							continue;
						}
						$short = Storage::strip_root( $value, $root );
						if ( $short !== $value ) {
							$update[ $column ] = $short;
						}
					}
					if ( array() !== $update ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
						$wpdb->update( $table, $update, array( 'id' => (int) $row['id'] ) );
					}
				}
				if ( count( $rows ) < $batch ) {
					break;
				}
			}
		}
	}

	/**
	 * Give the documents of an existing installation their dedupe key, so
	 * the new unique index protects them too. UPDATE IGNORE on purpose: if
	 * a shop already carries two invoices for one order, the first keeps
	 * the key and the second stays without one rather than the migration
	 * failing on data it cannot fix.
	 */
	private static function backfill_dedupe_keys(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'saldofest_invoices';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table, one-time migration.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE IGNORE %i SET dedupe_key = CONCAT('invoice:', woo_order_id) WHERE dedupe_key IS NULL AND type = 'invoice'",
				$table
			)
		);
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE IGNORE %i SET dedupe_key = CONCAT('cancel:', cancels_invoice_id) WHERE dedupe_key IS NULL AND type = 'cancellation' AND cancels_invoice_id IS NOT NULL",
				$table
			)
		);
		// phpcs:enable
	}

	/**
	 * Move the tables that carry a lock to InnoDB when an older
	 * installation created them on MyISAM (Befund D-8, und saldofest_exports seit
	 * Befund A1-04). dbDelta creates a table with the requested engine but
	 * never converts an existing one, and on MyISAM a transaction and its
	 * rollback are silently ineffective - the lock would look like a lock
	 * and hold nothing.
	 *
	 * LGP-0230-011: Die Umstellung wird nachgesehen, bevor das Protokoll sie meldet. Bis zum 12.10.2026 stand dort
	 * „umgestellt“ auch nach einem gescheiterten ALTER - fehlendes Recht, ein Host ohne InnoDB, eine Tabelle hinter einer
	 * offenen Transaktion -, und danach fragte niemand mehr nach der Speicherform. Was nicht auf InnoDB steht, steht
	 * jetzt in `OHNE_INNODB`, und die Saldofest-Seiten sagen es, bis es behoben ist.
	 */
	private static function convert_engines(): void {
		$ohne = array();
		foreach ( self::tabellen_mit_sperre() as $table ) {
			$engine = self::engine_of( $table );
			if ( null === $engine || self::innodb( $engine ) ) {
				continue;
			}
			$fehler = self::nach_innodb( $table );
			$jetzt  = self::engine_of( $table );
			if ( null !== $jetzt && self::innodb( $jetzt ) ) {
				Log::warn(
					'table_engine_converted',
					'Table was not on InnoDB; converted.',
					array(
						'table' => $table,
						'was'   => $engine,
					)
				);
				continue;
			}
			$ohne[] = array(
				'table'  => $table,
				'engine' => (string) $jetzt,
			);
			Log::error(
				'table_engine_failed',
				'Table is not on InnoDB and could not be converted: ' . $fehler,
				array(
					'table' => $table,
					'was'   => $engine,
				)
			);
		}
		if ( array() === $ohne ) {
			delete_option( self::OHNE_INNODB );
			return;
		}
		update_option( self::OHNE_INNODB, $ohne, false );
	}

	/**
	 * Die Tabellen, deren Sperre eine Transaktion braucht: Rechnungen, Zaehler, Exporte, Monatsstand.
	 *
	 * @return array<int, string> Volle Namen.
	 */
	private static function tabellen_mit_sperre(): array {
		global $wpdb;
		return array_merge(
			array( $wpdb->prefix . 'saldofest_invoices', $wpdb->prefix . 'saldofest_invoice_counter', $wpdb->prefix . 'saldofest_exports' ),
			\Saldofest\Monatsstand\Tabellen::alle()
		);
	}

	/**
	 * Eine Tabelle auf InnoDB stellen - mit kurzer Frist fuer die Metadaten-Sperre und ohne Fehlerausgabe auf der
	 * Seite: Ein gescheitertes ALTER meldet `convert_engines()` selbst.
	 *
	 * @param string $table Voller Name.
	 * @return string Der Datenbankfehler, oder leer.
	 */
	private static function nach_innodb( string $table ): string {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table; a MyISAM invoice table silently breaks the numbering lock, so this conversion is the point.
		$frist = (int) $wpdb->get_var( 'SELECT @@SESSION.lock_wait_timeout' );
		$still = $wpdb->suppress_errors( true );
		$wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', self::ALTER_WARTET_S ) );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ENGINE=InnoDB', $table ) );
		$fehler = (string) $wpdb->last_error;
		if ( $frist > 0 ) {
			$wpdb->query( $wpdb->prepare( 'SET SESSION lock_wait_timeout = %d', $frist ) );
		}
		$wpdb->suppress_errors( $still );
		// phpcs:enable
		return $fehler;
	}

	/**
	 * Die Tabellen, die nicht auf InnoDB stehen - nachgesehen, nicht geglaubt (LGP-0230-011).
	 *
	 * Gefragt wird nur, wenn die letzte Wanderung eine gemeldet hat: Ein gesunder Shop zahlt keine Abfrage. Steht
	 * inzwischen alles auf InnoDB - der Hoster hat umgestellt -, geht die Meldung von selbst.
	 *
	 * @return array<int, string> Volle Namen.
	 */
	public static function ohne_innodb(): array {
		$gemeldet = get_option( self::OHNE_INNODB, array() );
		if ( ! is_array( $gemeldet ) || array() === $gemeldet ) {
			return array();
		}
		$noch = array();
		foreach ( $gemeldet as $eintrag ) {
			$table  = is_array( $eintrag ) ? (string) ( $eintrag['table'] ?? '' ) : '';
			$engine = '' === $table ? null : self::engine_of( $table );
			if ( null !== $engine && ! self::innodb( $engine ) ) {
				$noch[] = $table;
			}
		}
		if ( array() === $noch ) {
			delete_option( self::OHNE_INNODB );
		}
		return $noch;
	}

	/**
	 * Ist diese Speicherform InnoDB?
	 *
	 * @param string $engine Wie `information_schema` sie nennt.
	 */
	private static function innodb( string $engine ): bool {
		return 0 === strcasecmp( $engine, 'InnoDB' );
	}

	/**
	 * Storage engine of a table, or null when it does not exist.
	 *
	 * @param string $table Fully qualified table name.
	 */
	public static function engine_of( string $table ): ?string {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$engine = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s',
				$table
			)
		);
		// phpcs:enable
		return null === $engine ? null : (string) $engine;
	}
}
