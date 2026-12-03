<?php
/**
 * Protected file storage under wp-content/uploads/saldofest/
 * (Blaupause 4.3, 7.7).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the protected upload directory (index.html, index.php, .htaccess
 * and web.config deny) and writes files atomically (temp + rename,
 * F-P03/F-P07). File names carry a random suffix; files are never served by
 * URL. Paket 3 (LGP-0224-011, [818]): hier stand „exclusively through the
 * download endpoint“ - ausgeliefert wird durch mehrere Tueren, jede mit
 * eigener Pruefung: `Download`, der Stapel des Abgleichs, die Rechnung im
 * Verwaltungsbereich, die Kaeufertuer, der Mailanhang und der Bildversand an
 * den Dienst.
 */
final class Storage {

	/**
	 * Der Name des Stamms unter dem Hochladeverzeichnis - einmal, fuer `root()` und die Umzugsregel (`strip_root()`).
	 */
	public const STAMM = 'saldofest';

	/**
	 * Name und Inhalt der Probedatei im Stamm (Paket 3, LGP-6005-012; `schutz_state()`).
	 */
	public const SCHUTZPROBE        = 'schutzprobe.txt';
	public const SCHUTZPROBE_INHALT = 'saldofest-schutzprobe-7c1e4a9b';

	/**
	 * Absolute path of a protected subdirectory, created on demand.
	 *
	 * @param string $sub Subdirectory such as 'exports' or 'rechnungen/2026'.
	 * @return string Path without trailing slash.
	 *
	 * @throws \RuntimeException When the directory cannot be created or written (F-P03).
	 */
	public static function dir( string $sub ): string {
		$base = self::root();
		if ( null === $base ) {
			throw new \RuntimeException( 'uploads_dir_error' );
		}
		$path = $base . '/' . trim( $sub, '/' );
		if ( ! wp_mkdir_p( $path ) ) {
			throw new \RuntimeException( 'uploads_not_writable' );
		}
		self::protect( $base, $path );
		return $path;
	}

	/**
	 * Put guard files on every level from the base down to the target.
	 *
	 * Befund B-9: this used to run on exactly two levels, the base and the
	 * final path - so wp_mkdir_p's intermediate levels
	 * (uploads/saldofest/rechnungen, for instance) got nothing at all. And
	 * .htaccess only speaks to Apache; on nginx or IIS the only thing left
	 * between the world and a booking batch was the random suffix.
	 *
	 * @param string $base   uploads/saldofest.
	 * @param string $target The directory that was just created.
	 */
	private static function protect( string $base, string $target ): void {
		$guards   = self::schutzdateien();
		$relative = trim( substr( $target, strlen( $base ) ), '/' );
		$levels   = array( $base );
		$walk     = $base;
		foreach ( '' === $relative ? array() : explode( '/', $relative ) as $segment ) {
			$walk    .= '/' . $segment;
			$levels[] = $walk;
		}
		foreach ( $levels as $dir ) {
			foreach ( $guards as $name => $contents ) {
				// Paket 3 (LGP-0313-004, [821] LGP-0224-016): Eine Schutzdatei aus einer frueheren Fassung dieses Plugins wird
				// ersetzt - die alte web.config und die .htaccess ohne Rewrite-Sperre; ohne das blieben alle schon angelegten
				// Ordner bei der alten. Was ein Verwalter selbst hineingeschrieben hat, bleibt.
				if ( ! file_exists( $dir . '/' . $name ) || self::schutzdatei_veraltet( $name, (string) file_get_contents( $dir . '/' . $name ) ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- own guard file.
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- guard file, no WP_Filesystem context needed.
					file_put_contents( $dir . '/' . $name, $contents );
				}
			}
		}
	}

	/**
	 * Die Schutzdatei fuer Apache und LiteSpeed (Blaupause 4.3, 7.7; Paket 3, [821], LGP-0224-016).
	 *
	 * OpenLiteSpeed (CyberPanel und viele guenstige Server) liest aus .htaccess nur Rewrite-Regeln und verwirft „Require
	 * all denied“ als ungueltige Anweisung; Apache mit `AllowOverride FileInfo` - dem, was WordPress fuer seine Permalinks
	 * braucht - wertet die Regel ebenfalls aus. Wer beides liest, sperrt doppelt.
	 */
	public const HTACCESS = "# Saldofest: Belege und Buchungsstapel werden nur über das Plugin ausgeliefert.\n"
		. "Require all denied\n"
		. "<IfModule mod_rewrite.c>\n"
		. "RewriteEngine On\n"
		. "RewriteRule ^ - [F]\n"
		. "</IfModule>\n";

	/**
	 * Die Schutzdateien jedes Ordners unter uploads/saldofest.
	 *
	 * Paket 3 (LGP-0313-004): Die `web.config` trug `<system.webServer><authorization>` - einen Abschnitt, den IIS nicht
	 * kennt (`authorization` gehoert unter `security`, und das Modul fehlt oft). IIS sperrte nur ueber den Fehler 500.19.
	 * Jetzt sperrt die Anfragefilterung, die jedes IIS ab 7 mitbringt: Keine Dateiendung ist erlaubt.
	 *
	 * @return array<string, string> Dateiname => Inhalt.
	 */
	public static function schutzdateien(): array {
		return array(
			// Apache 2.4 und LiteSpeed ([821], LGP-0224-016).
			'.htaccess'  => self::HTACCESS,
			// IIS reads this one; nginx reads neither, which is why the file
			// names carry entropy as well.
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><requestFiltering>"
				. "<fileExtensions allowUnlisted=\"false\" /></requestFiltering></security></system.webServer></configuration>\n",
			// Against directory listings where the server allows them.
			'index.html' => '',
			// And against a server configured to run index.php in any folder.
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
	}

	/**
	 * Ob eine vorhandene Schutzdatei eine alte Fassung dieses Plugins ist, die ersetzt wird - die alte `web.config`
	 * (LGP-0313-004) und die .htaccess ohne Rewrite-Sperre ([821], LGP-0224-016). Was ein Verwalter selbst
	 * hineingeschrieben hat, bleibt.
	 *
	 * @param string $name   Dateiname.
	 * @param string $inhalt Was in der Datei steht.
	 */
	public static function schutzdatei_veraltet( string $name, string $inhalt ): bool {
		$alt = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization>"
			. "<deny users=\"*\" /></authorization></system.webServer></configuration>\n";
		return ( 'web.config' === $name && $alt === $inhalt ) || ( '.htaccess' === $name && "Require all denied\n" === $inhalt );
	}

	/**
	 * A directory for the e-invoice serializer's compile cache - deliberately
	 * OUTSIDE the web root.
	 *
	 * Befund B-9: the library caches its metadata as executable PHP
	 * (`<?php return unserialize(...)`) and reads it back with `include`.
	 * Under wp-content/uploads that is a file somebody can request by URL,
	 * and unlike everything else written there it carries no random suffix -
	 * it is named after its class.
	 *
	 * Measured on 03.09.2026, one full generation (CII plus PDF/A-3), PHP 8.1
	 * in the toolchain container: 0.054 s with the cache, 2.282 s without it.
	 * Paket 4 (LGP-0323-003, [833]): BERICHTIGT. Beide Zahlen kamen aus EINEM
	 * Prozess - der „warme“ Lauf folgte dem kalten, Klassen und Metadaten waren
	 * schon geladen. In frischen Prozessen, wie jede Anfrage einer ist: 0,145 s
	 * ohne, 0,133 s mit Cache, je 6 MB (20.10.2026, CLI ohne OPcache). Der Cache
	 * bleibt, weil er nichts kostet; ein fehlender ist kein Grund mehr, eine
	 * Rechnung aus dem Bezahlvorgang zu vertagen.
	 *
	 * WordPress's own get_temp_dir() falls back to WP_CONTENT_DIR when the
	 * system temp directory is unwritable - which would put the executable
	 * files straight back into the web root. Every candidate is therefore
	 * checked against ABSPATH and WP_CONTENT_DIR before it is used (the web
	 * root itself is not known to PHP), and a directory inside either is
	 * refused even if WordPress would have offered it.
	 *
	 * The name carries the plugin version and a hash of this installation's
	 * own salt: two sites on one host never share a cache, an update starts a
	 * fresh one rather than reading yesterday's classes, and on a shared
	 * /tmp nobody can guess the path to plant a file there. Created 0700 for
	 * the same reason, and a directory owned by somebody else is refused.
	 *
	 * @return string|null Path without trailing slash, or null when no
	 *                     candidate is usable. The caller then runs without a
	 *                     cache: slower than the budget of 8.2 allows, but
	 *                     correct - and never with executable PHP in the web
	 *                     root, which is the trade this makes on purpose.
	 */
	public static function cache_dir(): ?string {
		$candidates = array(
			defined( 'WP_TEMP_DIR' ) ? (string) WP_TEMP_DIR : '',
			(string) ini_get( 'upload_tmp_dir' ),
			function_exists( 'sys_get_temp_dir' ) ? sys_get_temp_dir() : '',
			get_temp_dir(),
		);
		foreach ( $candidates as $candidate ) {
			$path = self::prepare_cache_dir( $candidate );
			if ( null !== $path ) {
				return $path;
			}
		}
		return null;
	}

	/**
	 * One candidate temp directory, or null when it is unusable or inside
	 * the web root.
	 *
	 * @param string $candidate Directory to try.
	 */
	private static function prepare_cache_dir( string $candidate ): ?string {
		$candidate = untrailingslashit( str_replace( '\\', '/', trim( $candidate ) ) );
		// Paket 3 (LGP-5055-012, [818]): ausserhalb von open_basedir warnt schon `is_dir()` - bei jeder Bestellung.
		if ( '' !== $candidate && ! self::im_open_basedir( $candidate, (string) ini_get( 'open_basedir' ) ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- WP_Filesystem is unavailable on the payment hook and cannot reach outside the WordPress tree, which is the point.
		if ( '' === $candidate || ! is_dir( $candidate ) || ! is_writable( $candidate ) ) {
			return null;
		}
		if ( self::is_inside( $candidate, array( ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '' ) ) ) {
			return null;
		}
		$path  = $candidate . '/saldofest-' . SALDOFEST_VERSION . '-' . substr( md5( wp_salt( 'nonce' ) ), 0, 16 );
		$us    = self::process_uid( $candidate );
		$grund = '';
		$ours  = self::own_cache_dir( $path, $us, $grund );
		// Nur beim fremden Besitzer: Eine Verknuepfung im Ordner hat jemand hineingelegt (LGP-0313-001) - dann kein Ausweg.
		if ( null === $ours && null !== $us && 'fremd' === $grund ) {
			// Paket 3 ([821], LGP-0224-019): Hat ein anderer Benutzer den Ordner zuerst angelegt - ein System-Cron oder
			// `wp …` als root nach einem Update, typisch fuer den Warmlauf -, war er fuer den Webserver bis zum Aufraeumen von
			// /tmp gesperrt, und jede Rechnung entstand kalt im Bezahlvorgang. Ein zweiter Name je Benutzer haelt die
			// Sicherheit (wir binden nur ein, was uns gehoert) und gibt jedem Prozess seinen eigenen Speicher.
			$ours = self::own_cache_dir( $path . '-u' . $us, $us, $grund );
		}
		return $ours;
	}

	/**
	 * Ein Ordner fuer den Zwischenspeicher, der diesem Prozess gehoert - angelegt, wenn es ihn nicht gibt - oder null.
	 *
	 * @param string   $path  Der Ordner.
	 * @param int|null $us    Die Kennung, unter der dieser Prozess schreibt; null, wenn sie sich nicht feststellen laesst.
	 * @param string   $grund Gesetzt auf `fremd`, wenn der Ordner einem anderen Benutzer gehoert.
	 */
	private static function own_cache_dir( string $path, ?int $us, string &$grund = '' ): ?string {
		// Paket 3 (LGP-0313-001): gleich mit 0700 anlegen. `wp_mkdir_p()` nahm die Rechte des Elternordners - unter /tmp
		// 01777, fuer jeden beschreibbar, bis das `chmod()` weiter unten kam.
		if ( ! is_dir( $path ) ) {
			$maske = umask( 0077 );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir, WordPress.PHP.NoSilencedErrors.Discouraged -- outside the WordPress tree on purpose; a race with a parallel request is answered by is_dir() below.
			@mkdir( $path, 0700 );
			umask( $maske );
			if ( ! is_dir( $path ) ) {
				return null;
			}
		}
		// A directory somebody else owns is not ours to include from, and a
		// symlink is not a directory we created.
		//
		// Befund A09-01/F1-01: hier stand die Kennung des Dateieigentuemers,
		// die PHP fuer die SKRIPTDATEI liefert - nicht die des Prozesses. Und ueberall,
		// wo PHP-Dateien einem Deploy-Benutzer gehoeren und der Prozess als
		// www-data laeuft (Docker, VPS, jede gewoehnliche Auslieferung), sind
		// die zwei verschieden. Die Bedingung war dort IMMER wahr, also gab
		// `cache_dir()` immer `null` zurueck, und der Zwischenspeicher war nie
		// nutzbar. Gesucht war die Frage "gehoert das Verzeichnis dem Prozess,
		// der es gerade angelegt hat" - und die beantwortet der Prozess.
		if ( is_link( $path ) ) {
			return null;
		}
		$owner = function_exists( 'fileowner' ) ? @fileowner( $path ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid the stat; treated as unknown, not as ours.
		if ( false !== $owner && null !== $us && $us !== $owner ) {
			$grund = 'fremd';
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- best effort; filesystems without permissions are fine.
		@chmod( $path, 0700 );
		// Paket 3 (LGP-0313-001): Eine Verknuepfung darin hat nicht dieses Plugin angelegt - wer sie hineinlegte, wollte die
		// Bibliothek in fremde Dateien schreiben oder aus ihnen einbinden lassen.
		if ( self::enthaelt_verknuepfung( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- see above.
		return is_writable( $path ) ? $path : null;
	}

	/**
	 * Ob unter einem Verzeichnis irgendwo eine Verknuepfung liegt (Paket 3, LGP-0313-001). Verknuepfungen selbst werden
	 * nicht verfolgt.
	 *
	 * @param string $verzeichnis Das Verzeichnis.
	 */
	private static function enthaelt_verknuepfung( string $verzeichnis ): bool {
		try {
			$alle = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $verzeichnis, \FilesystemIterator::SKIP_DOTS ),
				\RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $alle as $eintrag ) {
				if ( $eintrag instanceof \SplFileInfo && $eintrag->isLink() ) {
					return true;
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			// Nicht lesbar ist nicht unseres - und gesagt wird es, damit „kein Zwischenspeicher“ einen Grund hat.
			\Saldofest\Log::warn( 'cache_dir_unlesbar', 'The serializer cache directory could not be read; it is not used.', array( 'grund' => substr( $e->getMessage(), 0, 200 ) ) );
			return true;
		}
		return false;
	}

	/** Die Marke, die den fehlenden Zwischenspeicher einmal protokolliert hat. */
	private const OPTION_NO_CACHE = 'saldofest_invoice_cache_unavailable';

	/**
	 * Whether the serializer cache is usable, and if not, in one word why
	 * (Befund A10-12).
	 *
	 * `cache_dir()` answers `null` for five different reasons and says which
	 * to nobody. Three readers then bail out silently, the support file knows
	 * nothing about it, and the help page shows the F-E04 diagnosis instead -
	 * „Nummernkreis gesperrt" for a numbering circle that was never locked.
	 *
	 * @return array{ok: bool, reason: string}
	 */
	public static function cache_state(): array {
		if ( null !== self::cache_dir() ) {
			return array(
				'ok'     => true,
				'reason' => '',
			);
		}
		// Paket 3 (LGP-5055-012, [818]): Sperrt open_basedir das Verzeichnis des Systems, weicht WordPress auf
		// wp-content aus - und der Grund hiess „temp_dir_inside_web_root“. Der wirkliche Grund steht zuerst.
		$system = function_exists( 'sys_get_temp_dir' ) ? untrailingslashit( str_replace( DIRECTORY_SEPARATOR, '/', sys_get_temp_dir() ) ) : '';
		if ( '' !== $system && ! self::im_open_basedir( $system, (string) ini_get( 'open_basedir' ) ) ) {
			return array(
				'ok'     => false,
				'reason' => 'open_basedir',
			);
		}
		// Welcher der Kandidaten warum ausfaellt, ist fuer den Haendler eine
		// Zeile zu viel; fuer den Support ist die ERSTE Antwort die
		// nuetzliche, weil sie die haeufigste Ursache nennt.
		$first = untrailingslashit( str_replace( DIRECTORY_SEPARATOR, '/', (string) get_temp_dir() ) );
		if ( '' === $first || ! self::im_open_basedir( $first, (string) ini_get( 'open_basedir' ) ) || ! is_dir( $first ) ) {
			return array(
				'ok'     => false,
				'reason' => 'no_temp_dir',
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- see prepare_cache_dir().
		if ( ! is_writable( $first ) ) {
			return array(
				'ok'     => false,
				'reason' => 'temp_dir_not_writable',
			);
		}
		if ( self::is_inside( $first, array( ABSPATH, defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : '' ) ) ) {
			return array(
				'ok'     => false,
				'reason' => 'temp_dir_inside_web_root',
			);
		}
		return array(
			'ok'     => false,
			'reason' => 'not_ours',
		);
	}

	/**
	 * Say once that the cache is unavailable (Befund A10-12, F1-01).
	 *
	 * Once, because it is a property of the HOST: it does not come and go,
	 * and a line per invoice would be a log full of the same sentence. The
	 * marker carries the reason, so a host that changes gets a new line.
	 */
	public static function note_missing_cache(): void {
		$state = self::cache_state();
		if ( $state['ok'] ) {
			if ( '' !== (string) get_option( self::OPTION_NO_CACHE, '' ) ) {
				delete_option( self::OPTION_NO_CACHE );
			}
			return;
		}
		if ( (string) get_option( self::OPTION_NO_CACHE, '' ) === $state['reason'] ) {
			return;
		}
		update_option( self::OPTION_NO_CACHE, $state['reason'], false );
		\Saldofest\Log::warn(
			'invoice_cache_unavailable',
			'No usable serializer cache directory; invoices are generated cold.',
			array( 'reason' => $state['reason'] )
		);
	}

	/**
	 * Liegt ein Pfad innerhalb der Verzeichnisse, die `open_basedir` erlaubt? (Paket 3, LGP-5055-012, [818])
	 *
	 * Rein, damit sich die Regel ohne Server pruefen laesst. Ohne Einschraenkung ist alles erlaubt; ein Eintrag ist ein
	 * Verzeichnis, kein Praefix (`/tmp` erlaubt `/tmp/x`, nicht `/tmpfoo`).
	 *
	 * @param string $pfad     Absoluter Pfad.
	 * @param string $erlaubt  Wert von `open_basedir`, mit PATH_SEPARATOR getrennt.
	 */
	public static function im_open_basedir( string $pfad, string $erlaubt ): bool {
		if ( '' === trim( $erlaubt ) ) {
			return true;
		}
		$pfad = rtrim( str_replace( '\\', '/', $pfad ), '/' ) . '/';
		foreach ( explode( PATH_SEPARATOR, $erlaubt ) as $eintrag ) {
			$eintrag = rtrim( str_replace( '\\', '/', trim( $eintrag ) ), '/' ) . '/';
			if ( '/' !== $eintrag && str_starts_with( $pfad, $eintrag ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The sentence the help page shows while the cache is unavailable.
	 *
	 * Paket 3 (LGP-5055-012, [818]): Hier stand „nur langsamer … nötig ist es nicht“. Ohne Zwischenspeicher vertagt der
	 * Bezahlvorgang die Ausstellung (`RetryQueue::schedule_cold()`, A5-10) - die Rechnung liegt der Bestellbestätigung
	 * dann nicht bei. Und der haeufigste Grund auf Shared Hosting, open_basedir, kam im Satz nicht vor.
	 *
	 * Paket 4 (LGP-0323-003, [833]): Seit der Messung in frischen Prozessen vertagt nichts mehr (0,145 s ohne, 0,133 s mit
	 * Cache) - beide Saetze sagen, dass es keinen Unterschied macht, den der Haendler merkt, und dass nichts zu tun ist.
	 *
	 * @param string $reason `cache_state()['reason']` - seit Paket 3 ([821], LGP-0224-019) auch `not_ours`.
	 */
	public static function missing_cache_sentence( string $reason = '' ): string {
		if ( 'not_ours' === $reason ) {
			// Paket 3 ([821], LGP-0224-019): Hier stand fuer jeden Grund „meist, weil das Verzeichnis fuer temporaere Dateien
			// fehlt oder nicht beschreibbar ist“ - beim fremden Besitzer trifft keines davon zu, und der Haendler suchte beim
			// Hoster nach einem Fehler, den es nicht gab.
			return __( 'Für die E-Rechnung steht auf diesem Server kein Zwischenspeicher zur Verfügung — ein anderer Benutzer des Servers, etwa ein Zeitplan, der als root läuft, hat ihn angelegt, und auch unter einem eigenen Namen ließ er sich nicht einrichten. Ihre Rechnungen entstehen trotzdem vollständig, richtig und sofort; ohne Zwischenspeicher dauert jede nur Hundertstelsekunden länger. Zu tun ist nichts.', 'saldofest' );
		}
		return __( 'Für die E-Rechnung steht auf diesem Server kein Zwischenspeicher zur Verfügung — meist, weil das Verzeichnis für temporäre Dateien fehlt, nicht beschreibbar ist oder die PHP-Einstellung open_basedir es sperrt. Ihre Rechnungen entstehen trotzdem vollständig, richtig und sofort; ohne Zwischenspeicher dauert jede nur Hundertstelsekunden länger. Zu tun ist nichts.', 'saldofest' );
	}

	/**
	 * The uid this PROCESS writes as, or null when it cannot be established.
	 *
	 * `posix_geteuid()` is the direct answer and is missing on plenty of
	 * hosts (`ext-posix` is not in the plugin's required list, and Windows
	 * has neither). The fallback asks the filesystem the same question the
	 * only way that always works: create a file and look at who owns it.
	 *
	 * Null means "cannot say", and a check that cannot say must not refuse -
	 * that is exactly the mistake A09-01 was.
	 *
	 * @param string $dir A writable directory to probe in.
	 */
	private static function process_uid( string $dir ): ?int {
		if ( function_exists( 'posix_geteuid' ) ) {
			return (int) posix_geteuid();
		}
		if ( ! function_exists( 'fileowner' ) ) {
			return null;
		}
		$probe = @tempnam( $dir, 'sf-uid-' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a host that forbids this answers "cannot say", which is the safe answer here.
		// Befund P-8-017: Hier stand `|| '' === $probe`. `tempnam()` gibt
		// einen Pfad oder `false`, nie eine leere Zeichenkette - `false` ist
		// die ganze Absage.
		if ( false === $probe ) {
			return null;
		}
		$owner = @fileowner( $probe ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- see above.
		wp_delete_file( $probe );
		return false === $owner ? null : (int) $owner;
	}

	/**
	 * Whether a path lies inside any of the given roots.
	 *
	 * Pure on purpose: this is the check that keeps executable cache files
	 * out of the web root, and it is the one part of cache_dir() that can be
	 * tested without a WordPress runtime. Compares on segment boundaries, so
	 * /var/tmp is not "inside" /var/tm, and tolerates Windows separators and
	 * trailing slashes on either side.
	 *
	 * @param string             $path  Absolute path to test.
	 * @param array<int, string> $roots Absolute roots; empty entries ignored.
	 */
	public static function is_inside( string $path, array $roots ): bool {
		$normalise = static fn( string $value ): string => rtrim( str_replace( '\\', '/', trim( $value ) ), '/' );
		$path      = $normalise( $path );
		if ( '' === $path ) {
			return false;
		}
		foreach ( $roots as $root ) {
			$root = $normalise( (string) $root );
			if ( '' !== $root && ( $path === $root || 0 === strpos( $path . '/', $root . '/' ) ) ) {
				return true;
			}
		}
		return false;
	}


	/**
	 * Der Dokumentenstamm dieses Shops: uploads/saldofest, ohne Schrägstrich
	 * am Ende — oder null, wenn WordPress kein Uploadverzeichnis hat.
	 *
	 * Jede Datei, die dieses Plugin aufbewahrt, liegt darunter. Deshalb ist
	 * das auch die einzige Grenze, die eine Dateitür zu prüfen hat
	 * (Befund A11-01).
	 */
	public static function root(): ?string {
		// Paket 3 ([821], LGP-0224-022): ein Ort ausserhalb des Webspace, wenn der Shop ihn nennt. Alles, was dieses Plugin
		// aufbewahrt - Rechnungen mit Namen und Anschriften der Kaeufer, Buchungsstapel, Pakete -, lag zwingend unter
		// wp-content/uploads und war dort nur so geschuetzt, wie der Server die Schutzdateien liest: nginx, OpenLiteSpeed,
		// IIS und Apache mit `AllowOverride None` lesen sie nicht. Keine Datei wird je ueber ihre Adresse gebraucht (jede
		// Auslieferung geht durch `open()`), und seit A10-11 ist der gespeicherte Weg relativ - ein anderer Stamm ist eine
		// Zeile in wp-config.php. Gesetzt wird er, BEVOR das erste Mal exportiert wird; was schon liegt, zieht der
		// Haendler mit um (readme, „Ablageort“).
		$eigener = self::eigener_stamm();
		if ( null !== $eigener ) {
			return $eigener;
		}
		return self::stamm_aus( self::hochladen() );
	}

	/**
	 * Die Antwort von `wp_upload_dir()` - die einzige Stelle, die sie erfragt (LGP-2316-001).
	 *
	 * @return array<string, mixed>
	 */
	private static function hochladen(): array {
		$uploads = wp_upload_dir();
		return is_array( $uploads ) ? $uploads : array();
	}

	/**
	 * Greift die Sperre der Ablage auf diesem Server (Paket 3, LGP-6005-012)?
	 *
	 * `protect()` legt Sperrdateien fuer Apache und IIS; nginx liest keine davon, und wo nginx statische Dateien an
	 * Apache vorbei ausliefert (Plesk: „Statische Dateien direkt ueber nginx ausliefern“), gelten sie auch nicht. Die
	 * Dateinamen tragen deshalb Entropie - ob die zweite Sperre greift, wusste bis hierher niemand. Hoechstens einmal am
	 * Tag ruft der Reiter „Hilfe & Diagnose“ die Probedatei im Stamm ueber die eigene Adresse ab; kommt ihr Inhalt
	 * zurueck, ist die Ablage erreichbar, und der Reiter nennt die nginx-Regel. Ohne Antwort bleibt es unklar und still.
	 *
	 * @return array{erreichbar: bool|null, pfad: string}
	 */
	public static function schutz_state(): array {
		$gemerkt = get_transient( 'saldofest_ablage_schutz' );
		if ( is_array( $gemerkt ) && array_key_exists( 'erreichbar', $gemerkt ) && is_string( $gemerkt['pfad'] ?? null ) ) {
			return array(
				'erreichbar' => is_bool( $gemerkt['erreichbar'] ) ? $gemerkt['erreichbar'] : null,
				'pfad'       => $gemerkt['pfad'],
			);
		}
		$stand = self::schutzprobe();
		set_transient( 'saldofest_ablage_schutz', $stand, null === $stand['erreichbar'] ? HOUR_IN_SECONDS : DAY_IN_SECONDS );
		return $stand;
	}

	/**
	 * Der Abruf hinter `schutz_state()`.
	 *
	 * @return array{erreichbar: bool|null, pfad: string}
	 */
	private static function schutzprobe(): array {
		$uploads = self::hochladen();
		$root    = self::stamm_aus( $uploads );
		$adresse = rtrim( (string) ( $uploads['baseurl'] ?? '' ), '/' ) . '/' . self::STAMM . '/';
		$pfad    = (string) wp_parse_url( $adresse, PHP_URL_PATH );
		$stand   = array(
			'erreichbar' => null,
			'pfad'       => '' === $pfad ? '/wp-content/uploads/' . self::STAMM . '/' : $pfad,
		);
		if ( null === $root || '' === (string) ( $uploads['baseurl'] ?? '' ) || ! is_dir( $root ) ) {
			// Kein Stamm, nichts darin - nichts, was zu schuetzen waere.
			return $stand;
		}
		$datei = $root . '/' . self::SCHUTZPROBE;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- WP_Filesystem fragt im Zweifel nach Zugangsdaten; eine Probedatei, die sich nicht schreiben laesst, heisst nur „unklar“.
		if ( ! is_file( $datei ) && false === @file_put_contents( $datei, self::SCHUTZPROBE_INHALT ) ) {
			return $stand;
		}
		$antwort             = wp_remote_get(
			$adresse . self::SCHUTZPROBE,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				// Wie die Website-Zustand-Pruefung von WordPress: Die eigene Adresse traegt oft ein Zertifikat, das der
				// Server selbst nicht pruefen kann - ueber den Filter, den WordPress fuer Anfragen an die eigene Seite vorsieht.
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress' own filter for requests to the site itself (Site Health, WP-Cron), not a hook of this plugin.
				// Die Anfrage geht an den eigenen Shop, nicht an den Dienst; die Kopfzeile kostet nichts und haelt die
				// Regel „jede Anfrage nennt ihre Vertragsfassung“ ohne Ausnahme (JedeAnfrageFolgtKeinerWeiterleitungTest).
				'headers'     => array( 'X-SF-Vertrag' => (string) \Saldofest\Sync\Client::VERTRAG ),
			)
		);
		$stand['erreichbar'] = is_wp_error( $antwort )
			? null
			: self::schutz_urteil( (int) wp_remote_retrieve_response_code( $antwort ), (string) wp_remote_retrieve_body( $antwort ) );
		return $stand;
	}

	/**
	 * Rein: das Urteil ueber eine Antwort auf die Probedatei - erreichbar (true), gesperrt (false) oder unklar (null).
	 *
	 * Erreichbar ist die Ablage nur, wenn der Inhalt der Probedatei zurueckkommt; eine Fehlerseite mit Status 200 ist
	 * keine Datei. Keine Antwort oder ein Serverfehler sagen nichts ueber die Sperre.
	 *
	 * @param int|null $status HTTP-Status, oder null ohne Antwort.
	 * @param string   $body   Inhalt der Antwort.
	 */
	public static function schutz_urteil( ?int $status, string $body ): ?bool {
		if ( null === $status || $status < 100 || $status >= 500 ) {
			return null;
		}
		return 200 === $status && str_contains( $body, self::SCHUTZPROBE_INHALT );
	}

	/**
	 * Die nginx-Regel fuer den Stamm dieses Shops.
	 *
	 * @param string $pfad Pfad des Stamms in der Adresse, etwa `/wp-content/uploads/saldofest/`.
	 */
	public static function nginx_regel( string $pfad ): string {
		return 'location ^~ /' . trim( $pfad, '/' ) . '/ { deny all; }';
	}

	/**
	 * Der Satz zur erreichbaren Ablage - was ist, was es bedeutet, was zu tun ist.
	 */
	public static function schutz_satz(): string {
		return __( 'Die Ablage von Saldofest ist auf diesem Server über ihre Adresse erreichbar: Der Webserver beachtet die Sperrdatei nicht, wie es bei nginx der Fall ist. Die Dateinamen lassen sich nicht erraten – gelangt aber einer nach außen, könnte jeder eine Rechnung mit Name und Anschrift Ihrer Kundschaft abrufen. Bitten Sie Ihren Hoster, diese Regel in die Konfiguration des Webservers einzutragen:', 'saldofest' );
	}

	/**
	 * Rein: der Stamm aus der Antwort von `wp_upload_dir()` (Paket 3, LGP-2316-001).
	 *
	 * Bis hierher setzten fuenf weitere Stellen denselben Stamm selbst zusammen - `dir()`, `purge_legacy_cache()`, die
	 * beiden Loeschgrenzen `remove_tree()` und `sweep_temp()` und `StorageSweep::daily_sweep()`. Sie fragen jetzt alle
	 * hier. Und eine Frage, die bis hierher nur `remove_tree()` stellte, gilt jetzt fuer alle: Nennt WordPress kein
	 * Hochladeverzeichnis, gibt es keinen Stamm - nicht `/saldofest` an der Wurzel der Platte (P-8-017).
	 *
	 * @param array<string, mixed> $uploads Antwort von `wp_upload_dir()`.
	 */
	public static function stamm_aus( array $uploads ): ?string {
		$basedir = (string) ( $uploads['basedir'] ?? '' );
		if ( ! empty( $uploads['error'] ) || '' === trim( $basedir ) ) {
			return null;
		}
		return rtrim( $basedir, '/\\' ) . '/' . self::STAMM;
	}

	/**
	 * Der Stamm aus der Konstante `SALDOFEST_STORAGE_DIR` - oder null, wenn sie fehlt, leer ist oder keinen absoluten Weg
	 * nennt (Paket 3, [821]; LGP-0224-022). Rein, damit eine Probe die Regel liest.
	 *
	 * @param string|null $wert Der Wert der Konstante; null liest sie.
	 */
	public static function eigener_stamm( ?string $wert = null ): ?string {
		if ( null === $wert ) {
			if ( ! defined( 'SALDOFEST_STORAGE_DIR' ) ) {
				return null;
			}
			$wert = (string) constant( 'SALDOFEST_STORAGE_DIR' );
		}
		$norm = rtrim( str_replace( '\\', '/', trim( $wert ) ), '/' );
		if ( '' === $norm || ! self::looks_absolute( $norm ) || 1 === preg_match( '#^[A-Za-z][A-Za-z0-9+.-]+://#', $norm ) ) {
			return null;
		}
		return self::collapse( $norm );
	}

	/**
	 * Rein: der Weg, der GESPEICHERT wird (Befund A10-11).
	 *
	 * Bis hierher standen in `saldofest_exports.file_path`, `companion_path`,
	 * `package_path` und in `saldofest_invoices.pdf_path`, `xml_path` ABSOLUTE
	 * Wege. Ein Umzug des Dokumentenstamms — anderer Hoster, anderer
	 * Container, eine Sicherung unter einem anderen Mount — machte damit
	 * jede gespeicherte Datei auf einen Schlag unsichtbar: für den
	 * Download, für die Zustellung und für die Archivprüfung, die daraufhin
	 * „Datei fehlt" für ein vollständiges Archiv meldet.
	 *
	 * Gespeichert wird deshalb der Weg IM Archiv. Der Stamm kommt beim
	 * Lesen dazu.
	 *
	 * @param string $absolute Absoluter Weg.
	 * @param string $root     Dokumentenstamm.
	 */
	public static function strip_root( string $absolute, string $root ): string {
		$norm = str_replace( '\\', '/', trim( $absolute ) );
		$base = rtrim( str_replace( '\\', '/', trim( $root ) ), '/' );
		if ( '' !== $base && self::is_inside( $norm, array( $base ) ) ) {
			return ltrim( substr( $norm, strlen( $base ) ), '/' );
		}
		// Eine Zeile aus der Zeit VOR dem Umzug: den Stamm von damals gibt
		// es nicht mehr, den Weg im Archiv schon. Alles bis zum letzten
		// "/saldofest/" fällt weg — genau der Teil, den ein Umzug ändert.
		// Beim Schreiben wird dieser Zweig nie erreicht; er ist für die
		// Migration da.
		$marke = '/' . self::STAMM . '/';
		$mark  = strrpos( $norm, $marke );
		if ( false !== $mark ) {
			return substr( $norm, $mark + strlen( $marke ) );
		}
		return $absolute;
	}

	/**
	 * Rein: der absolute Weg, den ein gespeicherter Wert benennt — oder
	 * null, wenn er aus dem Archiv herausführt (Befund A11-01).
	 *
	 * Beides in einer Regel, weil es eine Frage ist: Wohin zeigt dieser
	 * Wert, und liegt das noch im Archiv? Relativ oder absolut, mit „..",
	 * mit Windows-Trennern oder mit einem Stream-Wrapper davor — die
	 * Antwort ist entweder ein Weg unter dem Stamm oder gar keiner.
	 *
	 * @param string $stored Gespeicherter Wert.
	 * @param string $root   Dokumentenstamm.
	 */
	public static function under_root( string $stored, string $root ): ?string {
		$stored = trim( $stored );
		$base   = rtrim( str_replace( '\\', '/', trim( $root ) ), '/' );
		if ( '' === $stored || '' === $base ) {
			return null;
		}
		$norm = str_replace( '\\', '/', $stored );
		// Ein Stream-Wrapper ist kein Dateiweg: `phar://` liest ein Archiv
		// und kann dabei serialisierte Objekte entpacken. Ein Schema mit
		// mindestens zwei Zeichen, damit ein Windows-Laufwerk ("C:/") nicht
		// wie eines aussieht.
		if ( 1 === preg_match( '#^[A-Za-z][A-Za-z0-9+.-]+://#', $norm ) ) {
			return null;
		}
		$joined = self::looks_absolute( $norm ) ? $norm : $base . '/' . ltrim( $norm, '/' );
		$abs    = self::collapse( $joined );
		return self::is_inside( $abs, array( $base ) ) ? $abs : null;
	}

	/**
	 * Ob ein normalisierter Weg von der Wurzel aus zählt.
	 *
	 * @param string $norm Weg mit Schrägstrichen.
	 */
	private static function looks_absolute( string $norm ): bool {
		return 0 === strpos( $norm, '/' ) || 1 === preg_match( '#^[A-Za-z]:/#', $norm );
	}

	/**
	 * "." und ".." auflösen, ohne die Festplatte zu fragen.
	 *
	 * `realpath()` kann das auch — aber nur für eine Datei, die es gibt.
	 * Die Archivprüfung fragt gerade nach denen, die es NICHT mehr gibt,
	 * und muss trotzdem sagen können, wohin die Zeile zeigte.
	 *
	 * @param string $norm Weg mit Schrägstrichen.
	 */
	private static function collapse( string $norm ): string {
		$prefix = '';
		if ( 1 === preg_match( '#^([A-Za-z]:)?/#', $norm, $head ) ) {
			$prefix = ( $head[1] ?? '' ) . '/';
			$norm   = substr( $norm, strlen( $head[0] ) );
		}
		$out = array();
		foreach ( explode( '/', $norm ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				array_pop( $out );
				continue;
			}
			$out[] = $segment;
		}
		return $prefix . implode( '/', $out );
	}

	/**
	 * Was für eine gerade geschriebene Datei in die Datenbank kommt.
	 *
	 * @param string $absolute Absoluter Weg.
	 */
	public static function relative( string $absolute ): string {
		$root = self::root();
		return null === $root ? $absolute : self::strip_root( $absolute, $root );
	}

	/**
	 * Was eine gespeicherte Zeile meint: der absolute Weg, oder null.
	 *
	 * Absichtlich OHNE die Frage, ob die Datei da ist. Wer eine fehlende
	 * Datei melden will, muss sie benennen können.
	 *
	 * @param string|null $stored Gespeicherter Wert.
	 */
	public static function locate( ?string $stored ): ?string {
		if ( null === $stored ) {
			return null;
		}
		$root = self::root();
		if ( null === $root ) {
			return null;
		}
		return self::under_root( $stored, $root );
	}

	/**
	 * Die Tür (Befund A11-01): der Weg einer Datei, die JETZT gelesen wird.
	 *
	 * Vier Stellen gaben einen Wert aus der Datenbank wörtlich an
	 * `readfile()` bzw. `file_get_contents()` weiter und prüften nur
	 * `is_readable()`. Dass diese Werte heute serverseitig entstehen, ist
	 * richtig — und trotzdem die falsche Begründung: Eine Dateitür, die
	 * ihren Stamm nicht prüft, hängt an der Unversehrtheit einer
	 * Datenbankspalte.
	 *
	 * `realpath()` löst dabei auch Verknüpfungen auf: Eine Datei im Archiv,
	 * die auf wp-config.php zeigt, ist danach wp-config.php und liegt nicht
	 * unter dem Stamm.
	 *
	 * @param string|null $stored Gespeicherter Wert oder absoluter Weg.
	 * @return string|null Lesbarer Weg unter dem Stamm, sonst null.
	 */
	public static function open( ?string $stored ): ?string {
		$located = self::locate( $stored );
		$root    = self::root();
		if ( null === $located || null === $root ) {
			return null;
		}
		$real = realpath( $located );
		$base = realpath( $root );
		if ( false === $real || false === $base || ! self::is_inside( $real, array( $base ) ) ) {
			return null;
		}
		return is_readable( $real ) ? $real : null;
	}

	/**
	 * Remove the pre-12a cache tree under uploads, including the executable
	 * PHP the serializer left there. Called once, by the migration from a
	 * schema older than 5 - not per version bump (LGP-0224-011).
	 */
	public static function purge_legacy_cache(): void {
		$root = self::root();
		if ( null === $root ) {
			return;
		}
		self::remove_tree( $root . '/cache' );
	}

	/**
	 * Recursively delete a directory. Refuses anything outside uploads.
	 *
	 * @param string $dir Absolute path.
	 */
	private static function remove_tree( string $dir ): void {
		// Befund P-8-017: Nennt WordPress kein Hochladeverzeichnis, waere der Stamm `/saldofest`, und diese Methode
		// loescht rekursiv. Seit LGP-2316-001 beantwortet `root()` die Frage fuer alle Stellen: dann null.
		$root = self::root();
		if ( null === $root ) {
			return;
		}
		if ( 0 !== strpos( $dir, $root . '/' ) || ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				@rmdir( $item->getPathname() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cleanup, a leftover is harmless.
				continue;
			}
			wp_delete_file( $item->getPathname() );
		}
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- cleanup.
	}

	/**
	 * First half of the atomic write: put the bytes on disk under a temporary
	 * name and hand back both paths.
	 *
	 * Invoices need the two halves apart. The blueprint fixes the order
	 * "check, draw the number, write the files, commit the row" (5.9.3), so
	 * the file must exist before the transaction ends - but if the
	 * transaction rolls back, what stayed behind was a file bearing a number
	 * that was never issued, which is exactly the kind of leftover a GoBD
	 * argument cannot afford (Befund D-8). Staged files are published after
	 * the commit and discarded on a rollback.
	 *
	 * @param string $dir       Target directory (from self::dir()).
	 * @param string $file_name Final file name.
	 * @param string $bytes     Raw content.
	 * @return array{temp: string, target: string}
	 *
	 * @throws \RuntimeException When writing fails (F-P03).
	 */
	public static function stage( string $dir, string $file_name, string $bytes ): array {
		$target  = $dir . '/' . $file_name;
		$temp    = self::wartename( $target );
		$meldung = null;
		$written = \Saldofest\Extf\Schreibfehler::mit_meldung(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- atomic write requires direct FS control.
			static fn() => file_put_contents( $temp, $bytes ),
			$meldung
		);
		if ( false === $written || strlen( $bytes ) !== $written ) {
			if ( file_exists( $temp ) ) {
				wp_delete_file( $temp );
			}
			// LGP-0221-003: ein volles Kontingent heisst `disk_full`, nicht „Schreibrechte“.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ein fester Code aus `Schreibfehler` (disk_full, uploads_not_writable), kein Text: ExportActions::message_for() uebersetzt ihn in escapten deutschen Text.
			throw new \RuntimeException( \Saldofest\Extf\Schreibfehler::code( $meldung, \Saldofest\Extf\Schreibfehler::UPLOADS ) );
		}
		return array(
			'temp'   => $temp,
			'target' => $target,
		);
	}

	/**
	 * Stage a file that is WRITTEN rather than handed over as bytes.
	 *
	 * Befund A1-06: the booking batch used to exist as one string before it
	 * reached this class. It is streamed into the temporary file instead, and
	 * only the rename afterwards makes it visible (F-P07) - so the ordering
	 * that Befund A1-05 established stays intact: nothing reaches the final
	 * path before the result of the Belegbilder package is known.
	 *
	 * @param string   $dir       Target directory (from self::dir()).
	 * @param string   $file_name Final file name.
	 * @param callable $write     Receives the open handle and writes the content.
	 * @return array{temp: string, target: string}
	 *
	 * @throws \RuntimeException When the file cannot be opened or closed (F-P03).
	 * @throws \Throwable Whatever the writer threw, after the temp file is removed.
	 */
	public static function stage_stream( string $dir, string $file_name, callable $write ): array {
		$target  = $dir . '/' . $file_name;
		$temp    = self::wartename( $target );
		$meldung = null;
		$handle  = \Saldofest\Extf\Schreibfehler::mit_meldung(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- atomic write requires direct FS control.
			static fn() => fopen( $temp, 'wb' ),
			$meldung
		);
		if ( false === $handle ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ein fester Code aus `Schreibfehler` (disk_full, uploads_not_writable), kein Text: ExportActions::message_for() uebersetzt ihn in escapten deutschen Text.
			throw new \RuntimeException( \Saldofest\Extf\Schreibfehler::code( $meldung, \Saldofest\Extf\Schreibfehler::UPLOADS ) );
		}
		try {
			$write( $handle );
		} catch ( \Throwable $error ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see fopen above.
			fclose( $handle );
			wp_delete_file( $temp );
			throw $error;
		}
		// LGP-0221-003: Beim Schliessen leert PHP den Puffer - auf einem vollen Datentraeger scheitert genau das.
		$geschlossen = \Saldofest\Extf\Schreibfehler::mit_meldung(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see fopen above.
			static fn() => fclose( $handle ),
			$meldung
		);
		if ( ! $geschlossen ) {
			wp_delete_file( $temp );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ein fester Code aus `Schreibfehler` (disk_full, uploads_not_writable), kein Text: ExportActions::message_for() uebersetzt ihn in escapten deutschen Text.
			throw new \RuntimeException( \Saldofest\Extf\Schreibfehler::code( $meldung, \Saldofest\Extf\Schreibfehler::UPLOADS ) );
		}
		return array(
			'temp'   => $temp,
			'target' => $target,
		);
	}

	/**
	 * Second half: move a staged file to its final name.
	 *
	 * @param array{temp: string, target: string} $staged Result of self::stage().
	 * @return string Absolute path of the published file.
	 *
	 * @throws \RuntimeException When the rename fails (F-P03).
	 */
	public static function publish( array $staged ): string {
		$meldung   = null;
		$umbenannt = \Saldofest\Extf\Schreibfehler::mit_meldung(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic rename is the point.
			static fn() => rename( $staged['temp'], $staged['target'] ),
			$meldung
		);
		if ( ! $umbenannt ) {
			wp_delete_file( $staged['temp'] );
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ein fester Code aus `Schreibfehler` (disk_full, uploads_not_writable), kein Text: ExportActions::message_for() uebersetzt ihn in escapten deutschen Text.
			throw new \RuntimeException( \Saldofest\Extf\Schreibfehler::code( $meldung, \Saldofest\Extf\Schreibfehler::UPLOADS ) );
		}
		return $staged['target'];
	}

	/**
	 * Drop staged files that will never be published.
	 *
	 * @param array<int, array{temp: string, target: string}> $staged Staged entries.
	 */
	public static function discard( array $staged ): void {
		foreach ( $staged as $entry ) {
			if ( file_exists( $entry['temp'] ) ) {
				wp_delete_file( $entry['temp'] );
			}
		}
	}

	/**
	 * Random file suffix (unguessable names, Blaupause 4.3).
	 *
	 * Paket 3 ([821], LGP-0224-012): aus `random_bytes()`, 64 Bit als 16 Hexzeichen. Hier stand
	 * `strtolower( wp_generate_password( 10, false ) )` - eine austauschbare Funktion von WordPress, deren Ergebnis
	 * zusaetzlich durch den Filter `random_password` laeuft, den Passwort- und Sicherheits-Plugins benutzen; und das
	 * Kleinschreiben machte aus 62 gleich wahrscheinlichen Zeichen 36 ungleich wahrscheinliche (rund 51 Bit). Auf nginx
	 * ist diese Endung der einzige Schutz der Belege; sie haengt jetzt an keinem fremden Plugin mehr.
	 */
	public static function random_suffix(): string {
		return bin2hex( random_bytes( 8 ) );
	}

	/**
	 * Woran ein Wartestand dieses Plugins zu erkennen ist - und nur er (Paket 3, [821]; LGP-0224-001).
	 *
	 * Bis zum 17.10.2026 hiessen Wartestaende `<Endname>.tmp-<Zufall>` und das Paket `<Endname>.tmp`, und der Kehrlauf
	 * erkannte sie an „endet auf .tmp oder enthaelt .tmp-“. Beides irrte: Die Zwischendatei, die libzip beim Packen neben
	 * das Ziel legt (`….zip.tmp.XXXXXX.part`), fiel durch und blieb nach einem harten Abbruch fuer immer liegen; eine
	 * fertige Rechnung, deren Nummer „.tmp-“ enthaelt, fiel hinein und waere nach sechs Stunden geloescht worden. Die
	 * Marke steht in keinem Namen, den ein Haendler vergibt, und `is_stale_temp()` verlangt sie am Ende des Namens.
	 */
	public const WARTEMARKE = '.sf-wartestand-';

	/**
	 * Der Name, unter dem eine Datei entsteht, bevor sie ihren Endnamen bekommt.
	 *
	 * @param string $target Der Endname (Weg).
	 */
	public static function wartename( string $target ): string {
		return $target . self::WARTEMARKE . bin2hex( random_bytes( 8 ) );
	}

	/**
	 * How old a temporary file must be before it is certainly nobody's.
	 *
	 * An export is synchronous and single-request; the longest one measured
	 * is seconds to minutes. Six hours is not a guess about how long a run
	 * takes but a distance from it: no in-flight run can own a file this old.
	 * Paket 3 (LGP-0224-011, [818]): hier stand, PHPs max_execution_time
	 * beende einen Export lange vorher - seit Befund A1-06 setzt
	 * `ExportActions` sie fuer den Export auf null, die Grenze ist also gerade
	 * abgeschaltet. Der Abstand traegt die Zahl, nicht PHP.
	 */
	public const STALE_TEMP_SECONDS = 6 * 3600;

	/**
	 * Is this a temporary file that no run can still be writing? (F-P07)
	 *
	 * Pure, and the whole of the rule: both halves of it - the NAME this
	 * class gives its staged files, and the AGE beyond which no run can own
	 * one - are readable by a test rather than hidden inside a glob call and
	 * a WordPress runtime. Befund A1-16: F-P07 has promised since the first
	 * day that a leftover temp file "beim naechsten Aufruf geloescht wird",
	 * and no line of code anywhere did it.
	 *
	 * @param string $path  Absolute path of the candidate.
	 * @param int    $mtime Its modification time, unix seconds.
	 * @param int    $now   Unix seconds treated as now.
	 */
	public static function is_stale_temp( string $path, int $mtime, int $now ): bool {
		$name = basename( str_replace( '\\', '/', $path ) );
		// `stage()` and `stage_stream()` write `<final name>.sf-wartestand-<random>`,
		// the Belegbilder package too (`wartename()`). A published file never
		// matches, whatever its age.
		//
		// Befund C5-15: hier stand "retention deletes those, and it answers
		// to the merchant's retention setting". Es gibt im Plugin **keine**
		// Aufbewahrungseinstellung und keinen Lauf, der eine veroeffentlichte
		// Exportdatei loescht - der Satz beschrieb einen Mechanismus, den
		// niemand gebaut hat, und liess diesen Kehrlauf harmloser aussehen,
		// als er ist ("er raeumt nur auf, worum sich sonst jemand kuemmert").
		//
		// Was wirklich gilt: Veroeffentlichte Dateien bleiben liegen, und das
		// ist Absicht. Ein Buchungsstapel und sein Begleitblatt sind Belege im
		// Sinne des § 147 AO; sie ungefragt zu loeschen waere fuer den
		// Haendler ein Buchfuehrungsmangel - dasselbe Argument, mit dem
		// `uninstall.php` die ausgestellten Rechnungen von der
		// Deinstallation ausnimmt (7.7). Wer sie loeschen will, tut es selbst.
		//
		// Paket 3 ([821], LGP-0224-001): verankert am Ende des Namens. Ein Wartestand ist `<Endname>.sf-wartestand-<16 Hex>`,
		// dazu die Zwischendatei, die libzip daneben schreibt (`.<6 Zeichen>` und je nach Fassung `.part`). Aus der Zeit
		// davor die alten Namen - `.tmp-<8 Zeichen>` am Ende und das Paket `.zip.tmp` samt libzip-Rest -, damit ein Rest von
		// vor dem Update auch weggeraeumt wird. Hier stand „endet auf .tmp oder enthaelt irgendwo .tmp-“: Der libzip-Rest
		// fiel durch, und eine fertige Rechnung „RE.tmp-2026-0001-….pdf“ fiel hinein. Eine Rechnung endet auf `.pdf` oder
		// `.xml` und trifft keine der Formen.
		if ( ! self::ist_wartename( $name ) ) {
			return false;
		}
		return ( $now - $mtime ) >= self::STALE_TEMP_SECONDS;
	}

	/**
	 * Ob ein Dateiname ein Wartestand dieses Plugins ist - die eine Regel fuer den Kehraus und die Archivpruefung
	 * (Paket 4, LGP-0224-024). Die Archivpruefung kannte nur `.tmp` und `.part`, seit Paket 3 heissen Wartestaende
	 * anders, und ein gewoehnlicher Rest eines abgebrochenen Laufs stand dort als „Waise“ - eine Rechnung ohne Zeile.
	 *
	 * @param string $name Dateiname ohne Pfad.
	 */
	public static function ist_wartename( string $name ): bool {
		return 1 === preg_match( '/\.sf-wartestand-[0-9a-f]{16}(\.[A-Za-z0-9]{6}(\.part)?)?$/D', $name )
			|| 1 === preg_match( '/\.tmp-[A-Za-z0-9]{8}$/D', $name )
			|| 1 === preg_match( '/\.zip\.tmp(\.[A-Za-z0-9]{6}(\.part)?)?$/D', $name );
	}

	/**
	 * Delete the temporary files an interrupted run left behind (F-P07).
	 *
	 * Refuses any directory outside uploads/saldofest - the same guard
	 * `remove_tree()` carries, for the same reason: this function deletes.
	 *
	 * @param string        $dir             Directory from self::dir().
	 * @param int|null      $now             Unix seconds treated as now; null means time().
	 * @param callable|null $festgeschrieben Ob ein Endname zu einer festgeschriebenen Rechnung gehoert (LGP-0224-023);
	 *                                       null ohne diese Frage.
	 * @return int Number of files removed.
	 */
	public static function sweep_temp( string $dir, ?int $now = null, ?callable $festgeschrieben = null ): int {
		$root = self::root();
		if ( null === $root || ! self::is_inside( $dir, array( $root ) ) ) {
			return 0;
		}
		$moment  = null === $now ? time() : $now;
		$removed = 0;
		// Paket 3 ([821], LGP-0224-001): die Wartestaende dieses Plugins und, aus der Zeit davor, die alten Namen.
		// Durchsicht Paket 3: `glob()` antwortet bei einem Fehler mit false - `(array) false` waere `[false]`, und `is_file()`
		// wirft unter strict_types bei einem bool.
		$wartend = glob( $dir . '/*' . self::WARTEMARKE . '*' );
		$alt     = glob( $dir . '/*.tmp*' );
		$found   = array_merge( false === $wartend ? array() : $wartend, false === $alt ? array() : $alt );
		foreach ( array_unique( $found ) as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_file -- WP_Filesystem is not available on the cron path and adds nothing to a stat.
			if ( ! is_file( $path ) ) {
				continue;
			}
			$mtime = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that vanished between glob and stat is exactly what this sweep is for.
			if ( false === $mtime || ! self::is_stale_temp( $path, (int) $mtime, $moment ) ) {
				continue;
			}

			/*
			 * Paket 4 (LGP-0224-023, LGP-0230-003): Ein Wartestand, dessen Endname zu einer festgeschriebenen Rechnung
			 * gehoert, ist kein Rest - er ist die Rechnung, deren Ablage nach dem COMMIT scheiterte (voller Speicher, ein
			 * Recht). Geloescht verlor das Archiv ihre einzige Datei; jetzt bekommt sie ihren Namen.
			 */
			$name  = basename( str_replace( '\\', '/', $path ) );
			$marke = strpos( $name, self::WARTEMARKE );
			if ( null !== $festgeschrieben && false !== $marke ) {
				$endname = substr( $path, 0, strlen( $path ) - strlen( $name ) + $marke );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_exists -- WP_Filesystem is not available on the cron path.
				if ( ! file_exists( $endname ) && true === $festgeschrieben( $endname ) ) {
					// Ein atomares Umbenennen ist der Sinn; misslingt es, bleibt die Datei fuer den naechsten Lauf.
					if ( @rename( $path, $endname ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.rename_rename -- see the line above.
						\Saldofest\Log::warn( 'storage_restored', 'A committed invoice got its file from its waiting copy.', array( 'file' => basename( $endname ) ) );
					}
					continue;
				}
			}
			wp_delete_file( $path );
			++$removed;
		}
		return $removed;
	}
}
