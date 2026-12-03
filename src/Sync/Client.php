<?php
/**
 * HTTP client for the SaaS API (Blaupause 4.4/4.6).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Thin wrapper over wp_remote_request: Saldofest user-agent (7.7), HMAC
 * signature headers on every call after connect, and TWO timeouts.
 *
 * Befund A7-17: the docblock said "15 s timeout" and named one number, which
 * is the shape of promise this repository keeps finding - a sentence that was
 * true when it was typed. Since Befund 6-11 a call made while a page is being
 * rendered gets 5 s, because a screen that waits fifteen has already failed;
 * everything else keeps the 15 s, because there nobody is waiting. Both
 * numbers stand below as constants, and `PromisesTest` holds this sentence
 * against them.
 */
final class Client {

	/**
	 * Die Vertragsfassung, die dieses Plugin auf der Leitung spricht
	 * (`X-SF-Vertrag`, DECISIONS [762] E6). Steigt, sobald das Plugin ein Feld
	 * schickt, das ein älterer Dienst nicht kennt (`fixtures/sync/leitungsfelder.json`);
	 * ein Dienst, der sie nicht kennt, antwortet `409 contract_ahead`, und das
	 * Plugin hält an, statt zu parken.
	 */
	public const VERTRAG = 2;

	private const TIMEOUT = 15;

	/**
	 * Wie lange ein gewöhnlicher Aufruf höchstens dauert - die Übertragung beginnt einen weiteren Stapel nur, wenn er in
	 * ihrem Schrittbudget fertig werden kann (Paket 2, Schritt 5.9).
	 */
	public static function zeitgrenze_s(): int {
		return self::TIMEOUT;
	}

	/**
	 * Die Zeitgrenze eines Mehrteil-Aufrufs (Route 34; Paket 2, Schritt 5.4, LGP-0225-011). Ein Stapel bis 8 MiB muss
	 * hinauf und beim Dienst verarbeitet werden - in den 15 Sekunden eines JSON-Aufrufs gelang das über eine langsame
	 * Leitung nie, und derselbe Stapel scheiterte bei jedem Versuch gleich.
	 */
	private const TIMEOUT_DATEIEN = 60;

	/**
	 * What a call is allowed to cost while a page is being rendered
	 * (Befund 6-11, A7-14). Blaupause 8.2 gives an admin page 300 ms over
	 * the baseline; five seconds is already far past that, and it is the
	 * point at which the answer stops being worth waiting for.
	 */
	private const RENDER_TIMEOUT = 5;

	/**
	 * How long a render answer stays good. Long enough that a reload and
	 * the second call of the same screen are free, short enough that
	 * "jetzt abgleichen" and the month list never disagree for long.
	 */
	private const RENDER_CACHE_TTL = 60;

	/**
	 * Die Generation der gemerkten Render-Antworten - sie steht in jedem Schlüssel (`get_for_render()`), und wer sie
	 * erhöht, verwirft alle auf einmal (`flush_render_cache()`).
	 */
	private const RENDER_GENERATION = 'saldofest_render_generation';

	/**
	 * Result shape of an unreachable request.
	 *
	 * @var array{code: int, body: array<string, mixed>|null}
	 */
	public const EMPTY_RESULT = array(
		'code' => 0,
		'body' => null,
	);

	/**
	 * Result shape of an unreachable file request.
	 *
	 * @var array{code: int, pfad: string, type: string, name: string, error: string|null}
	 */
	public const EMPTY_FILE = array(
		'code'  => 0,
		'pfad'  => '',
		'type'  => '',
		'name'  => '',
		'error' => null,
	);

	/**
	 * Die ausgelieferte Adresse des Dienstes.
	 *
	 * `SALDOFEST_API_URL` ist mit Absicht überschreibbar: Die
	 * Entwicklungs- und die E2E-Strecke zeigen damit auf eine lokale
	 * Instanz. Was fehlte, war die andere Hälfte — dass eine Abweichung
	 * SICHTBAR ist (Befund A11-02).
	 */
	public const SHIPPED_BASE = 'https://api.saldofest.de';

	/**
	 * Der Fehlercode, mit dem eine angehaltene Installation antwortet, statt
	 * zu senden (Bauplan „Richtiger Shop“, E3) - ein eigener, damit eine
	 * Meldung ihn beim Namen nennen kann. Die Warteschlange und die anderen
	 * Zeitpläne erreichen diese Linie nicht: Sie fragen vorher
	 * `Connection::connected()`, und das ist in der Pause falsch.
	 */
	public const ANGEHALTEN = 'installation_angehalten';

	private const ORIGIN_NOTED = 'saldofest_api_origin_noted';

	/**
	 * Rein: was an der eingestellten Adresse zu sagen ist — oder null.
	 *
	 * Drei Antworten, weil es drei Lagen sind:
	 *
	 * * `api_url_unusable` — kein `http`/`https` davor. Dann ist es keine
	 *   Adresse, sondern irgendetwas; die Übertragung kann nicht laufen.
	 * * `api_url_plain` — `http://` auf etwas, das nicht der eigene Rechner
	 *   ist. Buchungsdaten gingen unverschlüsselt über das Netz.
	 * * `api_url_redirected` — gültig, aber nicht die ausgelieferte Adresse.
	 *   Das ist der Normalfall der Prüfstrecke und trotzdem eine Auskunft,
	 *   die dem Händler gehört.
	 *
	 * Kein Schutz gegen einen übernommenen Server — wer die wp-config.php
	 * schreiben kann, kann mehr als das. Aber gegen einen UNBEMERKTEN
	 * Umweg, und das ist der Unterschied zwischen einem Vorfall und einem
	 * Vorfall, den niemand sieht.
	 *
	 * Seit dem 12.10.2026 (Paket 2, Schritt 5.2, LGP-0422-012) gilt dieselbe Regel für die Adresse der Saldofest-App:
	 * Über sie meldet sich der Händler beim Verbinden an, und sie ließ sich still auf http oder eine fremde Adresse
	 * umbiegen (die Klasse `AppAdresse` im Adminbereich).
	 *
	 * @param string      $configured   Eingestellte Adresse.
	 * @param string|null $ausgeliefert Die ausgelieferte Adresse, mit der verglichen wird; sonst die des Dienstes.
	 * @return string|null Kennung der Abweichung, oder null.
	 */
	public static function origin_divergence( string $configured, ?string $ausgeliefert = null ): ?string {
		// Absichtlich ohne WordPress: Diese Regel entscheidet, ob ein Shop
		// seine Buchungsdaten woanders hinschickt. Sie gehoert in die reine
		// Strecke, wo sie ohne WordPress gefahren werden kann.
		$url = rtrim( trim( $configured ), '/' );
		if ( rtrim( null === $ausgeliefert ? self::SHIPPED_BASE : $ausgeliefert, '/' ) === $url ) {
			return null;
		}
		$parts  = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure rule, no WordPress runtime; wp_parse_url only adds compatibility for PHP versions this plugin does not support.
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
		if ( '' === $host || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return 'api_url_unusable';
		}
		if ( 'http' === $scheme && ! self::is_own_machine( $host ) ) {
			return 'api_url_plain';
		}
		return 'api_url_redirected';
	}

	/**
	 * Ob ein Rechnername der eigene Rechner ist.
	 *
	 * @param string $host Rechnername.
	 */
	private static function is_own_machine( string $host ): bool {
		$host = strtolower( $host );
		return in_array( $host, array( 'localhost', '127.0.0.1', '[::1]', '::1', 'host.docker.internal' ), true )
			|| str_ends_with( $host, '.localhost' )
			|| str_ends_with( $host, '.test' );
	}

	/**
	 * Der Satz zu einer Abweichung (Befund A11-02).
	 *
	 * @param string $reason Kennung aus origin_divergence().
	 * @param string $url    Eingestellte Adresse.
	 */
	public static function origin_sentence( string $reason, string $url ): string {
		if ( 'api_url_unusable' === $reason ) {
			return sprintf(
				/* translators: %s: configured API address */
				__( 'In der wp-config.php ist SALDOFEST_API_URL auf „%s“ gesetzt – das ist keine gültige Web-Adresse. Solange das so bleibt, überträgt Saldofest nichts; Ihre Bestellungen bleiben vorgemerkt. Bitten Sie die Person, die Ihren Server betreut, die Zeile zu berichtigen oder zu entfernen.', 'saldofest' ),
				$url
			);
		}
		if ( 'api_url_plain' === $reason ) {
			return sprintf(
				/* translators: %s: configured API address */
				__( 'In der wp-config.php ist SALDOFEST_API_URL auf „%s“ gesetzt – ohne Verschlüsselung (http). Damit nichts offen über das Netz geht, überträgt Saldofest an diese Adresse nichts; Ihre Bestellungen bleiben vorgemerkt. Bitten Sie die Person, die Ihren Server betreut, die Zeile zu berichtigen oder zu entfernen.', 'saldofest' ),
				$url
			);
		}
		return sprintf(
			/* translators: 1: configured API address, 2: shipped API address */
			__( 'Dieser Shop überträgt an „%1$s“ statt an „%2$s“ (SALDOFEST_API_URL in der wp-config.php). Das ist normal, wenn hier entwickelt oder geprüft wird; war es nicht Ihre Entscheidung, lassen Sie es von der Person prüfen, die Ihren Server betreut.', 'saldofest' ),
			$url,
			rtrim( self::SHIPPED_BASE, '/' )
		);
	}

	/**
	 * Einmal ins Protokoll, und danach auf jeden Bildschirm.
	 *
	 * Die Logzeile steht einmal je Adresse: Ein Hinweis, der bei jeder
	 * Anfrage neu geschrieben wird, verdeckt das Protokoll, das ihn
	 * erklären soll.
	 */
	public static function note_origin(): void {
		$url    = self::base_url();
		$reason = self::origin_divergence( $url );
		if ( null === $reason ) {
			if ( '' !== (string) get_option( self::ORIGIN_NOTED, '' ) ) {
				delete_option( self::ORIGIN_NOTED );
			}
			return;
		}
		if ( (string) get_option( self::ORIGIN_NOTED, '' ) === $url ) {
			return;
		}
		update_option( self::ORIGIN_NOTED, $url, false );
		// Ein Code, drei Lagen: Was sich zwischen zwei Benutzungen desselben
		// Codes unterscheidet, gehoert in den Kontext - so steht es in
		// LogText selbst.
		Log::warn(
			'api_url_diverted',
			'The API origin differs from the shipped one.',
			array(
				'reason' => $reason,
				'url'    => $url,
			)
		);
	}

	/**
	 * Der Hinweis auf dem Bildschirm.
	 */
	public static function origin_notice(): void {
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			return;
		}
		$url    = self::base_url();
		$reason = self::origin_divergence( $url );
		if ( null === $reason ) {
			return;
		}
		// For a connected shop, an unusable or unencrypted address is the connection's main state and stands in the
		// connection notice - not a second time here.
		if ( 'api_url_redirected' !== $reason && Connection::enrolled() ) {
			return;
		}
		printf(
			'<div class="notice notice-%1$s" lang="de" data-sf-weg="abgleich"><p>%2$s</p></div>',
			esc_attr( 'api_url_redirected' === $reason ? 'warning' : 'error' ),
			esc_html( self::origin_sentence( $reason, $url ) )
		);
	}

	/**
	 * API origin (wp-config may override for development/E2E).
	 *
	 * Der Rueckfall ist nicht Zierde (Befund A10-06): WordPress ruft
	 * `uninstall.php`, NACHDEM das Plugin deaktiviert wurde - die Hauptdatei
	 * laeuft in dieser Anfrage nicht mehr, und mit ihr fehlt die Konstante.
	 * Gemessen in wp-env am 14.09.2026: Ohne diesen Rueckfall bricht der
	 * Widerruf beim Dienst mit einem fatalen Fehler ab, und der
	 * Deinstallationslauf endet MITTEN DRIN - die Haken sind weg, die
	 * Verbindung steht noch.
	 *
	 * Keine zweite Wahrheit: Die ausgelieferte Adresse steht in der
	 * Konstante darueber, und ein Waechter haelt den Wert in
	 * `saldofest.php` daran fest.
	 */
	public static function base_url(): string {
		return rtrim( defined( 'SALDOFEST_API_URL' ) ? (string) SALDOFEST_API_URL : self::SHIPPED_BASE, '/' );
	}

	/**
	 * Wie sich dieses Plugin dem Dienst vorstellt.
	 *
	 * Dieselbe Lage wie bei `base_url()`: Ohne die Hauptdatei gibt es
	 * `SALDOFEST_VERSION` nicht. Die Version steht dann dort, wo sie
	 * ohnehin steht - im Dateikopf des Plugins.
	 */
	private static function agent(): string {
		if ( defined( 'SALDOFEST_VERSION' ) ) {
			return 'Saldofest/' . SALDOFEST_VERSION;
		}
		$header  = function_exists( 'get_file_data' )
			? get_file_data( dirname( __DIR__, 2 ) . '/saldofest.php', array( 'Version' => 'Version' ) )
			: array();
		$version = (string) ( $header['Version'] ?? '' );
		return 'Saldofest/' . ( '' !== $version ? $version : '0' );
	}

	/**
	 * Verbinden, Schritt 1: die Anfrage hinterlegen (Bauplan „Richtiger
	 * Shop“, E5). Unsigniert - der Shop hat noch kein Token; was ihn später
	 * ausweist, ist der Prüfwert hinter der Herausforderung.
	 *
	 * @param array<string, mixed> $payload `WireConnect::anfrage()`.
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function verbindungsanfrage( array $payload ): array {
		return self::request( 'POST', '/v1/sites/connect/anfrage', $payload, false );
	}

	/**
	 * Route 1: Anfrage, Einmalcode und Prüfwert gegen das Token tauschen.
	 * Unsigniert wie Schritt 1; seit dem 11.10.2026 ohne Passwort
	 * (LGP-0312-007).
	 *
	 * @param array<string, mixed> $payload `WireConnect::tausch()`.
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function connect( array $payload ): array {
		return self::request( 'POST', '/v1/sites/connect', $payload, false );
	}

	/**
	 * Signed POST/PUT with a JSON body.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $path   Path with query string.
	 * @param array<string, mixed> $body   JSON payload.
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function send( string $method, string $path, array $body ): array {
		return self::request( $method, $path, $body, true );
	}

	/**
	 * Signed GET.
	 *
	 * @param string $path Path with query string.
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function get( string $path ): array {
		return self::request( 'GET', $path, null, true );
	}

	/**
	 * Signed GET made WHILE A PAGE IS BEING RENDERED (Befund 6-11, A7-14).
	 *
	 * The Abgleich tab made up to three of these on every visit, each with
	 * the ordinary fifteen-second timeout, one after the other. Against a
	 * service that answers slowly that is 45 seconds of a blank screen -
	 * past the `max_execution_time` of most shared hosts, so the page does
	 * not merely feel broken, it IS broken, and the 8.2 budget for an
	 * admin page is 300 ms.
	 *
	 * Two things are different here. The timeout is the RENDER budget, not
	 * the background one: a screen that has to wait five seconds has
	 * already failed, and waiting fifteen does not make the answer better.
	 * And the answer is cached for a minute, so a reload - or the second
	 * call of the same render - costs nothing.
	 *
	 * @param string $path Path with query string.
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function get_for_render( string $path ): array {
		$key    = 'saldofest_render_' . md5( $path . '|' . (string) Connection::site_id() . '|' . (string) get_option( self::RENDER_GENERATION, '0' ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['code'] ) ) {
			return $cached;
		}
		$result = self::request( 'GET', $path, null, true, self::RENDER_TIMEOUT );
		// A failed call is cached too, and deliberately: a service that is
		// down must not cost five seconds on every reload of the tab.
		set_transient( $key, $result, self::RENDER_CACHE_TTL );
		return $result;
	}

	/**
	 * Forget the cached render answers - after every action that changes
	 * what they say (connect, disconnect, rotate, manual sync), and whenever
	 * the line changes what the screens show (`Leitung`, G6).
	 *
	 * LGP-6005-009, LGP-6009-003: Bis zum 12.10.2026 löschte diese Methode die
	 * Zeilen per LIKE-Abfrage aus wp_options. Mit einem dauerhaften
	 * Objekt-Cache (Redis, Memcached) liegen Transients dort gar nicht, und das
	 * Leeren griff ins Leere. Seither steht eine Generation im Schlüssel: Wer
	 * sie erhöht, macht jede ältere Antwort unauffindbar, wo immer sie liegt,
	 * und sie verfällt nach einer Minute von selbst.
	 */
	public static function flush_render_cache(): void {
		update_option( self::RENDER_GENERATION, (string) ( (int) get_option( self::RENDER_GENERATION, '0' ) + 1 ), true );
	}

	/**
	 * Wie oft eine Datei hoechstens geholt wird (F-P09: "2 automatische
	 * Retries").
	 */
	public const FILE_ATTEMPTS = 3;

	/**
	 * Bis zu wie vielen Sekunden ein Fehlschlag als SCHNELL gilt.
	 *
	 * Der Katalog verlangt zwei Wiederholungen. Woertlich befolgt hiesse das
	 * bei einer Zeitgrenze von 15 Sekunden: dreimal 15 Sekunden, waehrend ein
	 * Haendler auf einen leeren Reiter sieht. Eine Zeitgrenze IST aber schon
	 * die Antwort - der Dienst antwortet nicht, und ein zweiter Versuch
	 * fragt dieselbe Leitung noch einmal. Wiederholt wird deshalb nur, was
	 * schnell fehlschlaegt: eine abgewiesene Verbindung, ein 502 des
	 * Vorbaus. Das sind genau die Faelle, die eine Wiederholung heilt.
	 */
	public const FILE_FAST_SECONDS = 5.0;

	/**
	 * Die Regel selbst - ohne WordPress, ohne Netz, damit sie pruefbar ist.
	 *
	 * Gefragt wird nur nach einem FEHLGESCHLAGENEN Versuch.
	 *
	 * @param int   $versuch   Der wievielte Versuch gerade vorbei ist (ab 1).
	 * @param int   $code      HTTP-Kode; 0 heisst "gar keine Verbindung".
	 * @param float $gedauert  Sekunden, die dieser Versuch gebraucht hat.
	 */
	public static function should_retry_file( int $versuch, int $code, float $gedauert ): bool {
		if ( $versuch >= self::FILE_ATTEMPTS ) {
			return false;
		}
		// Eine 403 oder 404 heilt kein zweiter Versuch - sie ist eine Auskunft,
		// keine Stoerung.
		if ( $code >= 400 && $code < 500 ) {
			return false;
		}
		return $gedauert < self::FILE_FAST_SECONDS;
	}

	/**
	 * `get_file` mit den Wiederholungen aus F-P09.
	 *
	 * @param string $path Pfad mit Abfrage.
	 * @return array{code: int, pfad: string, type: string, name: string, error: string|null, body?: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function get_file_with_retries( string $path ): array {
		$antwort = self::EMPTY_FILE;
		for ( $versuch = 1; $versuch <= self::FILE_ATTEMPTS; $versuch++ ) {
			$start   = microtime( true );
			$antwort = self::get_file( $path );
			if ( 200 === $antwort['code'] && '' !== $antwort['pfad'] ) {
				return $antwort;
			}
			if ( ! self::should_retry_file( $versuch, (int) $antwort['code'], microtime( true ) - $start ) ) {
				return $antwort;
			}
			usleep( 500000 );
		}
		return $antwort;
	}

	/**
	 * Signed GET that hands back the response BYTES.
	 *
	 * Every other call here decodes a 4.6 envelope; route 11 answers with a
	 * CP1252 booking batch, which json_decode would turn into null. Befund
	 * O-4: that is the single reason the plugin could reach the file route
	 * and still not take the file - the client had no return path for it.
	 *
	 * The signing side is untouched: a GET with an empty body signs exactly
	 * as it always did.
	 *
	 * Paket 2, Schritt 7.5 (LGP-1000-013, LGP-1007-008): Die Datei geht nicht mehr durch den PHP-Speicher. Bis hierher
	 * kam der ganze Stapel als eine Zeichenkette - mehrfach kopiert, ohne Größengrenze, in 15 Sekunden Gesamtzeit -, und
	 * ein großer Monat endete im weißen Bildschirm statt beim versprochenen Direktlink. Jetzt schreibt WordPress die
	 * Antwort in eine Arbeitsdatei (`stream`), die Zeitgrenze ist die der Dateien (60 s), und der Aufrufer reicht die
	 * Datei weiter und löscht sie (`pfad`). Eine Fehlerantwort ist ein kleiner Umschlag und wird gelesen wie bisher.
	 *
	 * @param string $path Path with query string.
	 * @return array{code: int, pfad: string, type: string, name: string, error: string|null, body?: array<string, mixed>|null, netz?: array<string, string>}
	 *         `pfad` is the work file holding the bytes (only on 200; the caller deletes it), `name` the file name the
	 *         server put in its Content-Disposition, empty when it sent none; `error` carries the 4.6 error code when the
	 *         answer was an envelope, not a file.
	 */
	public static function get_file( string $path ): array {
		// Bauplan „Richtiger Shop“, E3: auch der Abruf einer Datei ist eine
		// signierte Anfrage im Namen des echten Shops.
		if ( \Saldofest\Installation::angehalten() ) {
			return array_merge( self::EMPTY_FILE, array( 'error' => self::ANGEHALTEN ) );
		}
		// Und die Sperre aus Befund A11-02, die nur `perform()` kannte: Diese
		// Methode ruft `wp_remote_request` selbst und ging deshalb auch über
		// unverschlüsseltes http zu einem fremden Rechner (Geschwister,
		// gefunden beim Einbau der Pause, 11.10.2026).
		$abweichung = self::origin_divergence( self::base_url() );
		if ( 'api_url_plain' === $abweichung || 'api_url_unusable' === $abweichung ) {
			Log::warn( 'sync_http', 'Refused: SALDOFEST_API_URL is not a usable https address.', array( 'reason' => $abweichung ) );
			return array_merge( self::EMPTY_FILE, array( 'error' => $abweichung ) );
		}
		$site_id = Connection::site_id();
		$token   = Connection::token();
		if ( null === $site_id || null === $token ) {
			return self::EMPTY_FILE;
		}
		$pfad = (string) tempnam( get_temp_dir(), 'sf-stapel' );
		if ( '' === $pfad ) {
			return array_merge( self::EMPTY_FILE, array( 'error' => 'arbeitsdatei' ) );
		}
		$response = wp_remote_request(
			self::base_url() . $path,
			array(
				'method'      => 'GET',
				'timeout'     => self::TIMEOUT_DATEIEN,
				'headers'     => array_merge(
					HmacSigner::headers( $site_id, $token, 'GET', $path, Uhr::jetzt(), '' ),
					array( 'X-SF-Vertrag' => (string) self::VERTRAG ),
					Stab::kopf()
				),
				'user-agent'  => self::agent(),
				// Wie in `perform()`: keiner Weiterleitung folgen (LGP-1007-007).
				'redirection' => 0,
				// Paket 2, Schritt 7.5: in die Arbeitsdatei, nicht in den Speicher.
				'stream'      => true,
				'filename'    => $pfad,
			)
		);
		// Ein `pre_http_request`-Filter (Prüfstand, Caching-Plugins) beantwortet die Anfrage, ohne die Datei zu schreiben;
		// dann steht der Rumpf in der Antwort, und er kommt hier in die Datei.
		if ( ! is_wp_error( $response ) && 0 === (int) @filesize( $pfad ) && '' !== (string) wp_remote_retrieve_body( $response ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file is size 0 here, not an error.
			file_put_contents( $pfad, (string) wp_remote_retrieve_body( $response ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- the work file of this request.
			// Die Größe neu fragen (LGP-7020-034): PHP merkt sich die 0 von eben, und unter Linux sagte jedes `filesize()`
			// danach wieder 0 - der Abruf galt als leer, der Download endete in 502 (gesehen in der Plugin-Reise).
			clearstatcache( true, $pfad );
		}
		if ( is_wp_error( $response ) ) {
			wp_delete_file( $pfad );
			// Paket 2, Schritt 5.2 (LGP-1007-007): Die Ursache reist mit wie in `perform()` - gesperrt, Zertifikat und
			// Zeitüberschreitung sind drei Zustände (`Leitung::urteil()`), nicht ein stummer leerer Abruf.
			$netz = self::netz_fehler( $response );
			Log::warn(
				'sync_http',
				'File request failed.',
				array(
					'reason'  => $netz['code'],
					'meldung' => $netz['meldung'],
				)
			);
			return array_merge( self::EMPTY_FILE, array( 'netz' => $netz ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		Uhr::beobachte( Uhr::abweichung_aus_date( (string) wp_remote_retrieve_header( $response, 'date' ), time() ) );
		if ( 200 !== $code || 0 === (int) filesize( $pfad ) ) {
			// Ein Umschlag ist klein; mehr als 64 KiB liest hier niemand.
			$bytes = (string) file_get_contents( $pfad, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local work file, not a URL.
			wp_delete_file( $pfad );
			$decoded = json_decode( $bytes, true );
			$antwort = array(
				'code'  => $code,
				'pfad'  => '',
				'type'  => '',
				'name'  => '',
				'error' => is_array( $decoded ) && isset( $decoded['error']['code'] )
					? (string) $decoded['error']['code']
					: null,
				'body'  => is_array( $decoded ) ? $decoded : null,
			);
			if ( $code >= 300 && $code < 400 ) {
				// N4: Auch der Dateiabruf folgt keiner Weiterleitung, und das Urteil nennt, wohin sie zeigte.
				$antwort['netz'] = array( 'ziel_host' => self::ziel_host( $response ) );
			}
			return $antwort;
		}
		$name = array();
		preg_match( '/filename="([^"]+)"/', (string) wp_remote_retrieve_header( $response, 'content-disposition' ), $name );
		return array(
			'code'  => $code,
			'pfad'  => $pfad,
			'type'  => (string) wp_remote_retrieve_header( $response, 'content-type' ),
			'name'  => isset( $name[1] ) ? sanitize_file_name( $name[1] ) : '',
			'error' => null,
		);
	}

	/**
	 * Signed DELETE.
	 *
	 * @param string $path Path with query string.
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function delete( string $path ): array {
		return self::request( 'DELETE', $path, null, true );
	}

	/**
	 * Signierter PUT roher Bytes - ein Teil des Monatsstands (Paket 2, Schritt 5.6, Bauplan E4). Die Signatur deckt den
	 * SHA-256 genau dieser Bytes; die Zeitgrenze ist die der Dateien (60 s): Ein Teil von 1 MiB braucht ueber eine
	 * Leitung mit 256 kbit/s 32 Sekunden.
	 *
	 * @param string $path  Path with query string.
	 * @param string $bytes Rohe Bytes.
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function put_bytes( string $path, string $bytes ): array {
		return self::request_raw( 'PUT', $path, $bytes, 'application/x-ndjson', self::TIMEOUT_DATEIEN );
	}

	/**
	 * Signed multipart POST (route 34). The raw body bytes are signed -
	 * the server hashes the same bytes (4.4).
	 *
	 * @param string                                                                            $path   Path with query string.
	 * @param array<string, string>                                                             $fields Plain form fields.
	 * @param array<int, array{field: string, filename: string, type: string, content: string}> $files  File parts.
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	public static function send_multipart( string $path, array $fields, array $files ): array {
		$boundary = 'sf' . bin2hex( random_bytes( 16 ) );
		$raw      = self::multipart_body( $boundary, $fields, $files );
		return self::request_raw( 'POST', $path, $raw, 'multipart/form-data; boundary=' . $boundary, self::TIMEOUT_DATEIEN );
	}

	/**
	 * Ein Wert, der in eine Kopfzeile dieses Rumpfes eingesetzt wird
	 * (Befund B-22).
	 *
	 * Befund A09-09 hat diese Regel fuer die drei Download-Tueren
	 * durchgesetzt, und `Download::disposition_params()` schreibt sie auf:
	 * „Wer eine Kopfzeile baut, kann sie nicht mehr zerbrechen." Sie gilt
	 * hinter allen Tueren - diese war die letzte ohne sie. Was hier
	 * hereinkommt, stammt am Ende aus einer haendlereigenen Rechnungsnummer
	 * (5.9.2): ein `"` beendete den Wert mitten in der Zeile, ein `\r\n`
	 * haengte eine eigene Kopfzeile an, die der Empfaenger als seine liest.
	 *
	 * ENTFERNT, NICHT ERSETZT: Der Wert ist hier eine Beschriftung, kein
	 * Inhalt. Route 34 ordnet Eintrag und Datei ueber die POSITION zu (4.12),
	 * nicht ueber den Namen - ein gekuerzter Name kostet nichts, eine
	 * zerbrochene Kopfzeile den ganzen Stapel von bis zu zwanzig Bildern.
	 *
	 * Die Regel steht HIER und nicht in den Aufrufern: Ein Aufrufer, der sie
	 * vergisst, faellt sonst niemandem auf - genau so ist B-22 entstanden.
	 *
	 * @param string $wert Roher Wert.
	 */
	private static function kopfwert( string $wert ): string {
		return (string) preg_replace( '/["\x00-\x1F\x7F]/', '', $wert );
	}

	/**
	 * Build a multipart/form-data body (pure; unit-tested).
	 *
	 * @param string                                                                            $boundary Boundary token.
	 * @param array<string, string>                                                             $fields   Plain form fields.
	 * @param array<int, array{field: string, filename: string, type: string, content: string}> $files    File parts.
	 */
	public static function multipart_body( string $boundary, array $fields, array $files ): string {
		$raw = '';
		foreach ( $fields as $name => $value ) {
			$raw .= "--{$boundary}\r\n";
			$raw .= 'Content-Disposition: form-data; name="' . self::kopfwert( (string) $name ) . '"' . "\r\n\r\n";
			$raw .= $value . "\r\n";
		}
		foreach ( $files as $file ) {
			$raw .= "--{$boundary}\r\n";
			$raw .= 'Content-Disposition: form-data; name="' . self::kopfwert( $file['field'] ) . '"; filename="' . self::kopfwert( $file['filename'] ) . '"' . "\r\n";
			$raw .= 'Content-Type: ' . self::kopfwert( $file['type'] ) . "\r\n\r\n";
			$raw .= $file['content'] . "\r\n";
		}
		return $raw . "--{$boundary}--\r\n";
	}

	/**
	 * Error code from a 4.6 envelope response, or null.
	 *
	 * @param array{code: int, body: array<string, mixed>|null} $result Response.
	 */
	public static function error_code( array $result ): ?string {
		$body = $result['body'];
		if ( is_array( $body ) && isset( $body['error']['code'] ) ) {
			return (string) $body['error']['code'];
		}
		return null;
	}

	/**
	 * The service's own next step from the 4.6 error envelope.
	 *
	 * Befund A7-9: the server answers a rejected signature with the sentence
	 * "Prüfen Sie die Server-Uhrzeit Ihres Shops." - and the plugin threw the
	 * whole envelope away, kept the status code, and told the merchant
	 * nothing at all.
	 *
	 * @param array<string, mixed> $result Result of send()/get().
	 */
	public static function error_hint( array $result ): ?string {
		$body = $result['body'];
		if ( is_array( $body ) && isset( $body['error']['hint'] ) && '' !== (string) $body['error']['hint'] ) {
			return (string) $body['error']['hint'];
		}
		return null;
	}

	/**
	 * The request number of an internal error from the 4.6 envelope, or null.
	 *
	 * On `internal_error` the service asks the merchant to name the request number ("nennen Sie uns die
	 * Vorgangsnummer"), and the number travels only in `error.request_id`. Without reading it the plugin passed the
	 * request on and left the merchant nothing to name. Only a UUID counts - that is what the service assigns and what
	 * support can look up; anything else in the field is not a number one can name.
	 *
	 * @param array<string, mixed> $result Result of send()/get().
	 */
	public static function vorgangsnummer( array $result ): ?string {
		$body = $result['body'] ?? null;
		if ( ! is_array( $body ) || ! is_array( $body['error'] ?? null ) || 'internal_error' !== ( $body['error']['code'] ?? null ) ) {
			return null;
		}
		$nummer = $body['error']['request_id'] ?? null;
		if ( ! is_string( $nummer ) || 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $nummer ) ) {
			return null;
		}
		return strtolower( $nummer );
	}

	/**
	 * One machine-readable fact from the 4.6 error envelope, or null.
	 *
	 * Befund 19-3: F-S11 answers `426` with `min_version`, and that number
	 * has to survive as a number. Reading it out of the German sentence
	 * would be a parser that breaks the day the sentence is reworded - and
	 * the sentence is fixed by 6.4 precisely so it CAN be reworded there and
	 * nowhere else.
	 *
	 * @param array<string, mixed> $result Result of send()/get().
	 * @param string               $key    Field name inside `error.details`.
	 */
	public static function error_detail( array $result, string $key ): ?string {
		$body = $result['body'];
		if ( is_array( $body ) && isset( $body['error']['details'][ $key ] ) && is_scalar( $body['error']['details'][ $key ] ) ) {
			$value = (string) $body['error']['details'][ $key ];
			return '' === $value ? null : $value;
		}
		return null;
	}

	/**
	 * Die Antwort einer angehaltenen Installation - in der Form der
	 * 4.6-Hülle, damit jeder Aufrufer sie liest wie jede andere.
	 *
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	private static function angehalten(): array {
		return array(
			'code' => 0,
			'body' => array( 'error' => array( 'code' => self::ANGEHALTEN ) ),
		);
	}

	/**
	 * Perform one request.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Path with query string.
	 * @param array<string, mixed>|null $body    JSON payload or null.
	 * @param bool                      $signed  Whether to add signature headers.
	 * @param int|null                  $timeout Seconds, or null for the default (Befund 6-11).
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	private static function request( string $method, string $path, ?array $body, bool $signed, ?int $timeout = null ): array {
		$raw = null === $body ? '' : (string) wp_json_encode( $body );
		if ( ! $signed ) {
			return self::perform( $method, $path, $raw, array( 'Content-Type' => 'application/json' ), $timeout );
		}
		return self::request_raw( $method, $path, $raw, 'application/json', $timeout );
	}

	/**
	 * Signed request with a prebuilt raw body (JSON or multipart).
	 *
	 * @param string   $method       HTTP method.
	 * @param string   $path         Path with query string.
	 * @param string   $raw          Raw body bytes.
	 * @param string   $content_type Content type header.
	 * @param int|null $timeout      Seconds, or null for the default (Befund 6-11).
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	private static function request_raw( string $method, string $path, string $raw, string $content_type, ?int $timeout = null ): array {
		// Bauplan „Richtiger Shop“, E3 - die letzte Linie. Wer sendet, fragt
		// vorher `Connection::connected()`, und das ist in einer angehaltenen
		// Installation falsch; hier hält an, wer es nicht fragt. Die
		// unsignierten Anfragen des Verbindens (`verbindungsanfrage()`,
		// `connect()`) gehen nicht hier durch, mit Absicht: Sie sind der Weg
		// aus der Pause heraus.
		if ( \Saldofest\Installation::angehalten() ) {
			return self::angehalten();
		}
		$site_id = Connection::site_id();
		$token   = Connection::token();
		if ( null === $site_id || null === $token ) {
			return array(
				'code' => 0,
				'body' => null,
			);
		}
		$headers = array_merge(
			array( 'Content-Type' => $content_type ),
			HmacSigner::headers( $site_id, $token, $method, $path, Uhr::jetzt(), $raw )
		);
		$result  = self::perform( $method, $path, $raw, $headers, $timeout );
		$versatz = self::versatz_nach_uhr_ablehnung( $result );
		if ( null !== $versatz && Uhr::ausgleichen( $versatz['s'], $versatz['verdacht'] ) ) {
			// LGP-0225-017 (§4.12, §5.3): einmal erneut, mit der Zeit der Saldofest-App signiert. Die erste Anfrage
			// scheiterte an der Vorprüfung, bevor der Dienst etwas las - sie zu wiederholen, verdoppelt nichts.
			$headers = array_merge(
				array( 'Content-Type' => $content_type ),
				HmacSigner::headers( $site_id, $token, $method, $path, Uhr::jetzt(), $raw )
			);
			$result  = self::perform( $method, $path, $raw, $headers, $timeout );
		}
		return $result;
	}

	/**
	 * Der Versatz, den eine Ablehnung wegen der Uhr nahelegt - oder null.
	 *
	 * `details.abweichung_s` ist die Zeit der Anfrage minus die der Saldofest-App (§4.22 b). Signiert war mit der eigenen
	 * Zeit plus einem geltenden Versatz; der neue Versatz zieht die Abweichung davon ab.
	 *
	 * @param array<string, mixed> $result Antwort von `perform()`.
	 * @return array{s: int, verdacht: bool}|null
	 */
	private static function versatz_nach_uhr_ablehnung( array $result ): ?array {
		$fehler = is_array( $result['body'] ?? null ) && is_array( $result['body']['error'] ?? null ) ? $result['body']['error'] : array();
		if ( 401 !== (int) ( $result['code'] ?? 0 ) || 'invalid_signature' !== ( $fehler['code'] ?? null ) ) {
			return null;
		}
		$details = is_array( $fehler['details'] ?? null ) ? $fehler['details'] : array();
		$ursache = $details['cause'] ?? null;
		if ( ( null !== $ursache && 'clock' !== $ursache ) || ! isset( $details['abweichung_s'] ) || ! is_numeric( $details['abweichung_s'] ) ) {
			return null;
		}
		$alt = Uhr::versatz();
		return array(
			's'        => ( null === $alt ? 0 : $alt['s'] ) - (int) $details['abweichung_s'],
			'verdacht' => in_array( $details['verdacht'] ?? null, array( 'dienst_vor', 'dienst_nach' ), true ),
		);
	}

	/**
	 * Execute the wp_remote_request and decode the envelope.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $path    Path with query string.
	 * @param string                $raw     Raw body bytes.
	 * @param array<string, string> $headers Request headers.
	 * @param int|null              $timeout Seconds, or null for the default (Befund 6-11).
	 * @return array{code: int, body: array<string, mixed>|null, netz?: array<string, string>}
	 */
	private static function perform( string $method, string $path, string $raw, array $headers, ?int $timeout = null ): array {
		// Befund A17-14: Ueber diese eine Stelle gehen ALLE fuenf Nutzlasten,
		// und die erste davon traegt das Kennwort des Kontos im Klartext
		// des Rumpfes. Wohin sie geht, entscheidet eine Konstante aus der
		// wp-config.php.
		//
		// Seit A11-02 wird eine abweichende Adresse EINGEORDNET und als
		// Hinweis angezeigt. Das reicht fuer einen Umweg nach https - der
		// ist der Normalfall einer Testumgebung und gehoert dem Haendler.
		// Es reicht NICHT fuer `api_url_plain`: unverschluesseltes http zu
		// einem fremden Rechner. Dann liegt das Kennwort auf der Leitung,
		// und ein Hinweis, den jemand spaeter liest, kommt zu spaet.
		//
		// Der eigene Rechner bleibt erlaubt (`is_own_machine`) - das ist die
		// Testumgebung, die das readme zusagt.
		$abweichung = self::origin_divergence( self::base_url() );
		if ( 'api_url_plain' === $abweichung || 'api_url_unusable' === $abweichung ) {
			Log::warn(
				'sync_http',
				'Refused: SALDOFEST_API_URL is not a usable https address.',
				array( 'reason' => $abweichung )
			);
			return array(
				'code' => 0,
				'body' => array( 'error' => array( 'code' => $abweichung ) ),
			);
		}
		$response = wp_remote_request(
			self::base_url() . $path,
			array(
				'method'      => $method,
				'timeout'     => null === $timeout ? self::TIMEOUT : $timeout,
				// Paket 2, Schritt 5.8b-1 ([770]): Mit Vertrag 2 trägt jede signierte Anfrage den Staffelstab - frisch gelesen.
				'headers'     => array_merge( $headers, array( 'X-SF-Vertrag' => (string) self::VERTRAG ), Stab::kopf() ),
				'body'        => '' === $raw ? null : $raw,
				'user-agent'  => self::agent(),
				// LGP-1007-007, LGP-0225-003: Einer Weiterleitung folgt dieser
				// Client nicht. Sie trüge Signatur und Rumpf - früher das
				// Kontopasswort - an eine Adresse, die niemand geprüft hat; der
				// Dienst leitet keine dieser Anfragen weiter.
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $response ) ) {
			// LGP-0225-002: Die Ursache reist mit - eine gesperrte Verbindung, ein Zertifikat und eine Zeitüberschreitung
			// sind drei Zustände mit drei verschiedenen Handgriffen (`Leitung::urteil()`), und das Protokoll trägt die
			// Meldung, ohne die niemand beim Hoster nachfragen kann.
			$netz = self::netz_fehler( $response );
			Log::warn(
				'sync_http',
				'Request failed.',
				array(
					'reason'  => $netz['code'],
					'meldung' => $netz['meldung'],
				)
			);
			return array(
				'code' => 0,
				'body' => null,
				'netz' => $netz,
			);
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$antwort = array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => is_array( $decoded ) ? $decoded : null,
		);
		// LGP-0225-017: Jede Antwort trägt `Date`. Geht die eigene Uhr wieder richtig, endet ein Ausgleich sofort; und
		// nennt eine Ablehnung wegen der Uhr keine Zahl (ein älterer Dienst), steht die gemessene im Urteil.
		$date = (string) wp_remote_retrieve_header( $response, 'date' );
		Uhr::beobachte( Uhr::abweichung_aus_date( $date, time() ) );
		$antwort = self::mit_gemessener_uhr( $antwort, Uhr::abweichung_aus_date( $date, Uhr::jetzt() ) );
		if ( $antwort['code'] >= 300 && $antwort['code'] < 400 ) {
			// N4: wohin die Weiterleitung zeigt - der Host, ohne Pfad und Abfrage.
			$antwort['netz'] = array( 'ziel_host' => self::ziel_host( $response ) );
		}
		return $antwort;
	}

	/**
	 * Eine Ablehnung wegen der Uhr ohne `abweichung_s` bekommt die aus `Date` gemessene - in derselben Lesart wie die
	 * des Dienstes: Zeit der Anfrage minus Zeit der Saldofest-App.
	 *
	 * @param array<string, mixed> $antwort    Die gelesene Antwort.
	 * @param int|null             $abweichung Gemessene Abweichung, oder null.
	 * @return array<string, mixed>
	 */
	private static function mit_gemessener_uhr( array $antwort, ?int $abweichung ): array {
		if ( null === $abweichung || 401 !== $antwort['code'] || ! is_array( $antwort['body'] ) ) {
			return $antwort;
		}
		$fehler = is_array( $antwort['body']['error'] ?? null ) ? $antwort['body']['error'] : null;
		if ( null === $fehler || 'invalid_signature' !== ( $fehler['code'] ?? null ) ) {
			return $antwort;
		}
		$details = is_array( $fehler['details'] ?? null ) ? $fehler['details'] : array();
		if ( ( isset( $details['cause'] ) && 'clock' !== $details['cause'] ) || isset( $details['abweichung_s'] ) ) {
			return $antwort;
		}
		$details['abweichung_s']             = $abweichung;
		$antwort['body']['error']['details'] = $details;
		return $antwort;
	}

	/**
	 * Code und Meldung eines Netzfehlers, wie sie in Urteil und Protokoll gehen.
	 *
	 * @param \WP_Error $fehler Der Fehler von `wp_remote_request()`.
	 * @return array{code: string, meldung: string}
	 */
	private static function netz_fehler( \WP_Error $fehler ): array {
		return array(
			'code'    => (string) $fehler->get_error_code(),
			'meldung' => Leitung::meldung_kurz( (string) $fehler->get_error_message() ),
		);
	}

	/**
	 * Der Host, auf den eine Weiterleitung zeigt - oder leer.
	 *
	 * @param array<string, mixed> $response Antwort von `wp_remote_request()`.
	 */
	private static function ziel_host( array $response ): string {
		$host = wp_parse_url( (string) wp_remote_retrieve_header( $response, 'location' ), PHP_URL_HOST );
		return is_string( $host ) ? $host : '';
	}
}
