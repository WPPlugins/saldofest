<?php
/**
 * The local order push queue (Blaupause 4.5, F-P04/F-P05/F-P10).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Format;
use Saldofest\Log;
use Saldofest\Admin\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Option-backed FIFO of order ids, drained by the saldofest_push_queue cron event
 * in batches of at most 50. Failures back off 15 min / 1 h / 6 h (F-P04); a
 * 401 that `Leitung` judges a revoked token (`Leitung::ART_TOKEN_WEG`) pauses the
 * queue and marks the connection disconnected (F-P05, no automatic retries) -
 * every other 401 follows the state `Leitung` names; a payload the service
 * refuses outright is isolated and parked instead of blocking everything behind
 * it (F-P10). (Paket 2, Schritt 7.7, LGP-0226-007: Hier stand „a 401 pauses“.)
 *
 * Three properties this class owes and did not keep until the 04.09. audit:
 *
 *   - Nothing leaves silently. The 500-entry cap used to swallow whatever did
 *     not fit, which cost a grown shop the majority of its history on the very
 *     first sync (A7-6/6-5); the remainder now lives in a per-period cursor
 *     and is fetched as room appears.
 *   - A refusal names ONE payload, not fifty. A single order the service will
 *     not take used to park the whole batch it travelled with (A7-2/A7-3);
 *     the batch is now halved until the culprit stands alone.
 *   - An order that cannot be read is parked and logged, not dropped (5.9);
 *     an id with no order behind it any more (deleted) leaves the queue with
 *     a log line - its tombstone already told the service (C6-7).
 */
final class PushQueue {

	private const OPTION_QUEUE   = 'saldofest_push_queue';
	private const OPTION_STATE   = 'saldofest_push_state';
	private const OPTION_BLOCKED = 'saldofest_push_blocked';
	/** Je Monat, wo die naechste Seite der Ausgetretenen beginnt (Paket 2, Schritt 7.7, LGP-0226-021). */
	private const OPTION_DEPARTED = 'saldofest_push_departed';
	/** Gelöschte Bestellungen, als Kennungen (Paket 2, Schritt 5.8a; vorher volle Schnappschüsse). */
	private const OPTION_TOMBSTONES = 'saldofest_push_tombstones';

	/** Schritt 5.8b-2 ([771]): die Schlüsselmarke je vorgemerkter Löschung - die Bestellung ist danach weg. */
	private const OPTION_GRABSTEIN_MARKEN = 'saldofest_push_grabstein_marken';
	/**
	 * Die alte Parkliste der Grabsteine. Seit 5.8a wird ein Grabstein nie geparkt - er ist eine Kennung und kann am
	 * Schema nicht scheitern. Gelesen wird sie noch, damit nichts verloren geht, was vor dem Update dort lag.
	 */
	private const OPTION_BLOCKED_TOMBSTONES = 'saldofest_push_blocked_tombstones';
	/** Zähler je eingereihter Kennung (LGP-0226-001, `QueuePolicy::zaehle()`). */
	private const OPTION_ZAEHLER = 'saldofest_push_zaehler';
	/** Periods that still owe orders to the queue: [{period, offset, total}]. */
	private const OPTION_PENDING = 'saldofest_push_pending';
	/** Befund A10-04: seit wann die volle Warteschlange protokolliert ist. */
	private const OPTION_FULL = 'saldofest_push_full_at';
	/** Paket 2, Schritt 5.9 (LGP-0425-011): was der letzte Lauf geschafft hat - für die Restdauer. */
	private const OPTION_DURCHSATZ = 'saldofest_push_durchsatz';
	public const CRON_HOOK         = 'saldofest_push_queue';

	/** Der Code einer Bestellung, deren Schnappschuss sich nicht bauen ließ (LGP-0431-011). */
	public const UNLESBAR = 'unlesbar';

	/** Wie lange ein Lauf Stapel nacheinander senden darf, in Sekunden (LGP-0425-011). */
	public const SCHRITTBUDGET_S = 20;

	/**
	 * Höchstens so viele Stapel je Lauf: Der Dienst nimmt 60 Anfragen je Minute und Site an, über alle Wege - die
	 * Übertragung lässt den anderen Platz (Gegenlesung 5.9).
	 */
	public const STAPEL_JE_LAUF = 20;

	/**
	 * Ob der Stapel dieses Laufs ganz durchging und Arbeit bleibt - dann folgt der nächste im selben Lauf.
	 *
	 * @var bool
	 */
	private static $weiter = false;

	/**
	 * Wie viele Bestellungen dieser Lauf übertragen hat.
	 *
	 * @var int
	 */
	private static $gesendet = 0;

	/**
	 * Enqueue an order id and schedule a near-term drain (debounced).
	 *
	 * @param int $order_id Order id.
	 */
	public static function enqueue( int $order_id ): void {
		// Befund A10-02: EINREIHEN, nicht senden. Ein unlesbares Token (rotierte WordPress-Schluessel) machte
		// `connected()` falsch und hielt damit auch das Vormerken an, das gar keine Verbindung braucht.
		// Paket 2, Schritt 5.8a (LGP-5153-014): und auch kein Eingeschrieben-Sein - vorgemerkt wird für die zuletzt
		// verbundene Site, auch nach einem Trennen. Verbindet dieselbe Site wieder, geht es los; eine andere beginnt
		// neu (`VerbindenActions`).
		if ( ! self::merkt_vor() ) {
			return;
		}
		// Befund A10-04: hier stand der alte `enqueue`-Mantel aus `QueuePolicy`, der duenne
		// Mantel um `enqueue_all()`, der dessen `rejected` wegwirft. Bei
		// voller Warteschlange (500) verschwand die Bestellung damit ohne
		// Logzeile, ohne Bildschirm, ohne Zaehler - und der Docblock "Nothing
		// leaves silently" galt nur fuer `enqueue_many`/`enqueue_period`.
		// Alle fuenf Ereignis-Ausloeser riefen die stille Variante.
		// Befund B-9: lesen, rechnen und zurueckschreiben unter EINEM Riegel.
		$result = self::add_to_queue( array( $order_id ) );
		if ( array() !== $result['rejected'] ) {
			self::note_full();
			// LGP-0226-006: Voll ist nicht weg - der Monat der Bestellung wird verglichen, bis beide Seiten übereinstimmen,
			// auch wenn er längst aus dem Fenster der vier Monate gefallen ist.
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
			if ( $order instanceof \WC_Order ) {
				$grabstein = OrderPush::grabstein( $order );
				DailySync::nachpruefen( null === $grabstein ? array() : array( $grabstein['monat'] ) );
			}
		}
		self::nach_neuer_arbeit( 30 );
	}

	/**
	 * Say once that the queue is full.
	 *
	 * Not once per order: a shop whose queue is full is refusing an order a
	 * minute, and five hundred identical lines are a log nobody reads. The
	 * marker is cleared as soon as a batch gets through, so the next
	 * overflow is reported again. A full queue in the shop is not a
	 * rejection by the service, so it is not F-P10.
	 */
	private static function note_full(): void {
		if ( '' !== (string) get_option( self::OPTION_FULL, '' ) ) {
			return;
		}
		update_option( self::OPTION_FULL, (string) time(), false );
		Log::error(
			'sync_queue',
			'The push queue is full; an order could not be queued. The daily comparison re-sends it.',
			array( 'count' => count( self::queue() ) )
		);
	}

	/**
	 * Whether the queue is currently refusing (A10-04).
	 */
	public static function full(): bool {
		return '' !== (string) get_option( self::OPTION_FULL, '' )
			&& count( self::queue() ) >= QueuePolicy::MAX_ENTRIES;
	}

	/**
	 * Enqueue a known list of ids. Returns how many were accepted; whatever
	 * did not fit is reported rather than dropped in silence (Befund A7-6).
	 *
	 * For a whole period use enqueue_period(): a list is a snapshot, a cursor
	 * is a promise to finish.
	 *
	 * Seit Paket 2, Schritt 5.8a (LGP-0226-006): Was nicht hineinpasst, merkt sich seinen Monat zur Rückfrage - der
	 * Tagesabgleich vergleicht ihn dann, bis beide Seiten übereinstimmen, auch außerhalb seines Fensters.
	 *
	 * @param array<int, int> $order_ids Order ids.
	 * @param string|null     $period    Ihr Monat, wenn sie einen gemeinsamen haben.
	 */
	public static function enqueue_many( array $order_ids, ?string $period = null ): int {
		// Befund A10-02: einreihen, nicht senden (und seit 5.8a für die zuletzt verbundene Site).
		if ( ! self::merkt_vor() ) {
			return 0;
		}
		// Befund B-9: lesen, rechnen und zurueckschreiben unter EINEM Riegel.
		$result = self::add_to_queue( $order_ids );
		if ( array() !== $result['rejected'] ) {
			Log::warn(
				'sync_queue',
				count( $result['rejected'] ) . ' orders did not fit the queue and were not enqueued.',
				array(
					'rejected' => count( $result['rejected'] ),
					'period'   => $period,
				)
			);
			if ( null !== $period ) {
				DailySync::nachpruefen( array( $period ) );
			}
		}
		self::schedule( 5 );
		return count( $result['accepted'] );
	}

	/**
	 * Hand a whole period to the queue as a CURSOR rather than as a list.
	 *
	 * Befund A7-6/6-5: the initial sync and the daily healing both collected
	 * every id of a period and pushed them at a queue that stops accepting at
	 * 500. Everything beyond that was discarded without a word, and because
	 * the healing did the same thing the next day, a shop with more than 500
	 * orders in the window never caught up. A cursor cannot lose anything: the
	 * queue refills from it whenever it has room, and the period is only
	 * forgotten when it is exhausted.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 */
	public static function enqueue_period( string $period ): void {
		// Befund A10-02: einreihen, nicht senden (und seit 5.8a für die zuletzt verbundene Site).
		if ( ! self::merkt_vor() ) {
			return;
		}
		// Befund C6-3: a period is not only the orders CREATED in it. The
		// checksum counts a refund by its own date, so a September refund on
		// a January order makes September differ - and the walk below, which
		// picks by order date, never reaches that parent. The month then
		// reported a difference every day and no action reached it. The
		// parents come first because they are few and the walk is long.
		self::enqueue_refund_parents( $period );
		// Befund A10-03: und die Bestellungen, die die gebuchte Menge
		// VERLASSEN haben. Der Spaziergang darunter fragt nach
		// `SYNC_STATUSES` und findet sie nie - genau wie die Pruefsumme, die
		// den Monat als abweichend gemeldet hat. Beide Seiten der Heilung
		// hatten dasselbe Loch, und deshalb war eine verlassene Bestellung
		// nie heilbar. Sie sind wenige, und sie kommen zuerst.
		self::enqueue_departed( $period );
		// LGP-0226-011: gezählt wird vor dem Riegel (eine Abfrage, die dauern kann), geschrieben darunter - nur der
		// eigene Eintrag, nie eine vorher gelesene ganze Liste. Ein bekannter Monat beginnt von vorn: Der Grund, ihn
		// neu zu verlangen, ist, dass sich etwas geändert hat.
		$total = OrderPush::count_of_period( $period );
		self::under_queue_lock(
			static function () use ( $period, $total ): void {
				self::store_pending( QueuePolicy::periode_oeffnen( self::pending(), $period, $total ) );
			}
		);
		self::schedule( 5 );
	}

	/**
	 * Re-send the orders of a period that left the booked set (A10-03).
	 *
	 * Their snapshot carries the status they wear NOW - `on-hold`, `failed`,
	 * `trash` -, and the service stops booking what it is no longer told to
	 * book. Nothing here decides anything: it hands over an id, and the
	 * snapshot is taken when the queue drains, exactly as for every other
	 * order.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 */
	private static function enqueue_departed( string $period ): void {
		// Paket 2, Schritt 7.7 (LGP-0226-021): eine Seite je Lauf, und der Zeiger merkt sich, wo die naechste beginnt.
		// Bis hierher nahm dieser Weg immer dieselben ersten 500 - nach einem Kartentest-Angriff 500 nie gebuchte Versuche,
		// und die eine abgewanderte Bestellung dahinter erreichte er nie.
		$zeiger            = (array) get_option( self::OPTION_DEPARTED, array() );
		$ab                = (int) ( $zeiger[ $period ] ?? 0 );
		$ids               = OrderPush::departed_ids_of_period( $period, QueuePolicy::MAX_ENTRIES, $ab );
		$zeiger[ $period ] = QueuePolicy::naechste_seite( $ab, count( $ids ), QueuePolicy::MAX_ENTRIES );
		update_option( self::OPTION_DEPARTED, $zeiger, false );
		if ( array() === $ids ) {
			return;
		}
		self::enqueue_many( $ids, $period );
	}

	/**
	 * Queue the orders a refund of this period belongs to (Befund C6-3).
	 *
	 * The set is small - a month has few refunds - and `enqueue_all` drops
	 * what is already queued or parked, so calling this whenever a period is
	 * (re)opened costs one query and cannot duplicate work.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 */
	private static function enqueue_refund_parents( string $period ): void {
		// LGP-5153-005: nur Eltern aus anderen Monaten - die eigenen geht der Cursor durch.
		$ids = OrderPush::refund_parent_ids_of_period( $period, false, true );
		if ( array() === $ids ) {
			return;
		}
		self::enqueue_many( $ids, $period );
	}

	/**
	 * Ob dieses Plugin Arbeit vormerkt: Es gibt eine Site, für die sie gilt - die verbundene oder die zuletzt
	 * verbundene (Paket 2, Schritt 5.8a). Eine Installation, die nie verbunden war, merkt nichts vor.
	 */
	private static function merkt_vor(): bool {
		return null !== Connection::letzte_site();
	}

	/**
	 * Eine gelöschte Bestellung vormerken (Befund K-2; Paket 2, Schritt 5.8a, E12).
	 *
	 * Eine gelöschte Bestellung lässt sich später nicht mehr lesen - der Grabstein ist die einzige Nachricht, die sie
	 * dem Dienst noch bringt. Seit 5.8a ist er nur ihre Kennung: Er kann am Schema nicht scheitern, wird nie geparkt,
	 * und nach dem Trennen liegt keine Kopie der Bestelldaten mehr im Shop. Vorgemerkt wird auch getrennt
	 * (LGP-5153-014) - für die zuletzt verbundene Site; das Trennen leert die Liste nicht mehr. Unter dem Riegel der
	 * Warteschlange (LGP-6005-017). Über den Deckel hinaus merkt sich die Löschung ihren Monat zur Rückfrage: Der
	 * Tagesabgleich fragt dann gezielt, und der Shop bestätigt, dass es die Kennung nicht mehr gibt.
	 *
	 * @param int         $order_id Die gelöschte Bestellung.
	 * @param string      $period   Ihr Monat (JJJJ-MM, Berlin).
	 * @param string|null $marke    Ihre Schlüsselmarke (Schritt 5.8b-2) - gelesen, solange es sie noch gibt.
	 */
	public static function enqueue_tombstone( int $order_id, string $period, ?string $marke = null ): void {
		if ( $order_id <= 0 || ! self::merkt_vor() ) {
			return;
		}
		$voll = (bool) self::under_queue_lock(
			static function () use ( $order_id, $marke ): bool {
				$r = QueuePolicy::grabstein_dazu( self::tombstones(), $order_id );
				if ( ! $r['voll'] ) {
					self::store_tombstones( $r['liste'] );
					if ( null !== $marke ) {
						$marken              = self::grabstein_marken();
						$marken[ $order_id ] = $marke;
						update_option( self::OPTION_GRABSTEIN_MARKEN, $marken, false );
					}
				}
				return $r['voll'];
			}
		);
		if ( $voll ) {
			DailySync::nachpruefen( array( $period ) );
			Log::warn(
				'sync_grabsteine_voll',
				'The list of deleted orders is full; the month is checked against the service instead.',
				array(
					'order'  => $order_id,
					'period' => $period,
				)
			);
		}
		self::nach_neuer_arbeit( 30 );
	}

	/**
	 * Whether anything is waiting to be pushed (Befund A10-05/HP-02).
	 *
	 * Three places hold work, and all three have to be empty before the
	 * answer is no: the id queue, the tombstones of deleted orders, and the
	 * period cursors of a first sync or a healing run. A paused queue holds
	 * work too - it is just not allowed to move.
	 */
	public static function has_work(): bool {
		return array() !== self::queue()
			|| array() !== self::tombstones()
			|| array() !== self::pending();
	}

	/**
	 * Ob die Warteschlange ihre Arbeit bewegen darf (LGP-0226-005).
	 *
	 * `Cron::heal_queues()` pflanzte bei jeder Anfrage ein Ereignis in einer Minute, sobald Arbeit lag - auch nach einem
	 * Widerruf, bei unlesbarem Schlüssel oder in einer angehaltenen Kopie, wo der Lauf sofort wieder aussteigt: eine
	 * WP-Cron-Schleife im Minutentakt. Ein Haltezustand der Leitung plant seine stündliche Probe selbst.
	 */
	public static function kann_laufen(): bool {
		return Connection::connected() && ! self::state()['paused'];
	}

	/**
	 * Whether the transmission is standing still because nothing runs it
	 * (Befund A10-07).
	 *
	 * `process()` has exactly one caller: the cron hook. Without a working
	 * WP-Cron there is no push, no fallback and - this is the part that made
	 * it invisible - no notice either: `first_failed_at` is set INSIDE
	 * `process()`, so the 24-hour warning waits for a run that never happens.
	 * The tab meanwhile shows "Übertragung läuft: x von y … Sie müssen nichts
	 * tun", and that sentence has no end.
	 */
	public static function stalled(): bool {
		// Paket 2, Schritt 5.9: das bestätigte Urteil des Zeitplans (`Zeitplan`), nicht mehr „überfällig“ allein - das
		// schlug bei einem ruhigen oder zwischengespeicherten Shop morgens im ersten Aufruf an (LGP-0226-026).
		return self::has_work() && \Saldofest\Zeitplan::steht();
	}

	/**
	 * Cron worker: Stapel nacheinander, solange das Schrittbudget reicht (Paket 2, Schritt 5.9; LGP-0425-011).
	 *
	 * Bis zum 13.10.2026 sendete jeder Lauf genau einen Stapel, und WP-Cron startet höchstens einmal je Minute: 50
	 * Bestellungen je Minute - das Nachladen eines großen Shops dauerte Tage seiner Testphase. Jetzt folgt Stapel auf
	 * Stapel, solange der letzte ganz durchging und Zeit und Speicher reichen; jeder andere Ausgang endet den Lauf wie
	 * bisher, mit seinem eigenen Termin.
	 */
	public static function process(): void {
		// Ein Lauf zur Zeit: Dauert ein WP-Cron-Lauf über eine Minute, verfällt dessen Sperre, und ein zweiter Lauf sendete
		// denselben Stapel (Gegenlesung 5.9).
		if ( ! self::laufriegel( true ) ) {
			return;
		}
		$beginn = time();
		$weich  = microtime( true ) + self::schrittbudget();
		// Die harte Grenze ist die Laufzeitgrenze von PHP, gezählt ab dem Beginn der Anfrage - vor diesem Haken liefen
		// vielleicht schon andere. Ohne Grenze (WP-CLI, Serverauftrag) gibt es keine.
		$grenze         = (int) ini_get( 'max_execution_time' );
		$hart           = $grenze > 0 ? ( isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true ) ) + $grenze : null;
		self::$gesendet = 0;
		$stapel         = 0;
		try {
			do {
				if ( $stapel > 0 && function_exists( 'wp_cache_flush_runtime' ) ) {
					wp_cache_flush_runtime();
				}
				self::$weiter = false;
				self::stapel();
				++$stapel;
				// Ein weiterer Stapel nur im Budget - und nur, wenn er vor der harten Grenze fertig werden kann, auch wenn der
				// Dienst die ganze Wartezeit des Clients braucht.
			} while ( self::$weiter && $stapel < self::STAPEL_JE_LAUF && QueuePolicy::noch_ein_stapel( microtime( true ), $weich, $hart, Client::zeitgrenze_s() ) && self::speicher_reicht() );
		} catch ( \Throwable $e ) {
			// Anything else that can throw - tombstones, refilling from a month, the probe - counts as a failure, so the
			// queue does not stop silently; after 24 hours its sentence stands on every Saldofest screen.
			Log::error( 'sync_push_ausnahme', 'The transfer stopped at an exception; it retries on the failure ladder.', array( 'grund' => substr( get_class( $e ) . ': ' . $e->getMessage(), 0, 300 ) ) );
			$state = self::state();
			// Ohne Stapel in der Hand gibt es keinen Schlüssel - die Hülle darf daran nicht selbst scheitern (die Reise sah
			// es: ein TypeError im Fang).
			self::nach_stoerung( $state, (string) ( $state['last_batch'] ?? '' ), $state['event_uuid'] ?? wp_generate_uuid4(), 0, 'ausnahme' );
		} finally {
			self::laufriegel( false );
		}
		if ( self::$gesendet > 0 ) {
			self::merke_durchsatz( self::$gesendet, $beginn, time() );
		}
	}

	/**
	 * Der Riegel des Laufs - nehmen ohne zu warten, oder freigeben. Über die Schreibverbindung, wie der Tagesabgleich.
	 *
	 * @param bool $nehmen Nehmen (true) oder freigeben (false).
	 */
	private static function laufriegel( bool $nehmen ): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return true;
		}
		\Saldofest\Riegel::zum_schreiber();
		// Paket 3 ([821], LGP-5055-013, LGP-5154-005): mit der Datenbank im Namen, und auch die Antwort der SQLite-Nachbildung.
		$name = \Saldofest\Riegel::name( 'saldofest_push_' );
		if ( $nehmen ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, not a query result.
			return \Saldofest\Riegel::genommen( $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		return true;
	}

	/**
	 * Wie lange ein Lauf Stapel senden darf: 20 Sekunden, höchstens die Hälfte der Laufzeitgrenze von PHP.
	 */
	public static function schrittbudget(): float {
		return QueuePolicy::schrittbudget( (int) ini_get( 'max_execution_time' ), self::SCHRITTBUDGET_S );
	}

	/**
	 * Ob noch Platz für einen Stapel ist: unter 60 % der Speichergrenze von PHP.
	 */
	private static function speicher_reicht(): bool {
		$grenze = function_exists( 'wp_convert_hr_to_bytes' ) ? (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) ) : -1;
		return $grenze <= 0 || memory_get_usage( true ) < 0.6 * $grenze;
	}

	/**
	 * Den Durchsatz merken: übertragene Bestellungen je Laufabstand. Der Abstand ist der zum vorigen Lauf, der etwas
	 * übertrug - lag der länger als 15 Minuten zurück, stand die Warteschlange leer, und es gilt eine Minute (WP-Cron
	 * startet höchstens so oft), mindestens aber die Dauer dieses Laufs.
	 *
	 * @param int $gesendet Übertragene Bestellungen.
	 * @param int $beginn   Beginn dieses Laufs.
	 * @param int $jetzt    Ende dieses Laufs.
	 */
	private static function merke_durchsatz( int $gesendet, int $beginn, int $jetzt ): void {
		$vorher  = get_option( self::OPTION_DURCHSATZ, array() );
		$vorher  = is_array( $vorher ) && isset( $vorher['beginn'] ) ? (int) $vorher['beginn'] : null;
		$abstand = null !== $vorher && $beginn - $vorher > 0 && $beginn - $vorher <= 900 ? $beginn - $vorher : MINUTE_IN_SECONDS;
		update_option(
			self::OPTION_DURCHSATZ,
			array(
				'beginn' => $beginn,
				'n'      => $gesendet,
				's'      => max( $abstand, $jetzt - $beginn ),
			),
			false
		);
	}

	/**
	 * Wie viele Minuten die Übertragung voraussichtlich noch braucht - aus dem Durchsatz des letzten Laufs, oder null,
	 * wenn es keinen frischen gibt (LGP-0425-011).
	 *
	 * @param int $offen Wartende Bestellungen.
	 * @param int $jetzt Unix-Sekunden.
	 */
	public static function restdauer_minuten( int $offen, int $jetzt ): ?int {
		$d = get_option( self::OPTION_DURCHSATZ, array() );
		if ( $offen < 1 || ! is_array( $d ) || (int) ( $d['n'] ?? 0 ) < 1 || $jetzt - (int) ( $d['beginn'] ?? 0 ) > 1800 ) {
			return null;
		}
		return QueuePolicy::restdauer_minuten( $offen, (int) $d['n'], (int) ( $d['s'] ?? MINUTE_IN_SECONDS ) );
	}

	/**
	 * Ein Stapel: senden, auswerten, den nächsten Termin setzen.
	 */
	private static function stapel(): void {
		// §5.4: Gibt es einen eigenen Schlüssel, steht das Token spätestens jetzt darunter - auch in einem Shop, dessen
		// Verwaltung niemand öffnet, bevor die Salze das nächste Mal wechseln.
		Connection::versiegelung_auffrischen();
		// Senden - hier bleibt `connected()` richtig. Aber der stille
		// Ausstieg wird benannt: ein unlesbares Token ist ein Zustand, kein
		// Nichtstun (Befund A10-02, F-P18).
		if ( Connection::token_unreadable() ) {
			Connection::note_token_unreadable();
			return;
		}
		// A10-04: und sobald ein Stapel durchgeht, ist die Warteschlange nicht
		// mehr voll - der naechste Ueberlauf bekommt seine eigene Zeile.
		if ( count( self::queue() ) < QueuePolicy::MAX_ENTRIES && '' !== (string) get_option( self::OPTION_FULL, '' ) ) {
			delete_option( self::OPTION_FULL );
		}
		if ( ! Connection::connected() ) {
			return;
		}
		$state = self::state();
		if ( $state['paused'] ) {
			return;
		}
		// G5 (Paket 2, Schritt 5.2): In einem Zustand, den ein Mensch beenden muss, sendet die Warteschlange keinen
		// Stapel - sie probt höchstens stündlich ohne Rumpf. Bis zum 12.10.2026 schickte sie alle sechs Stunden den vollen
		// Stapel an ein gesperrtes Konto und stündlich an eine Saldofest-App, die die Fassung nicht kennt.
		if ( ! Leitung::darf_senden( 'push' ) ) {
			Leitung::probe();
			if ( ! Leitung::darf_senden( 'push' ) ) {
				if ( self::has_work() ) {
					self::schedule_ersetzen( Leitung::PROBE_ABSTAND_S );
				}
				return;
			}
		}
		$tombstones = self::tombstones();
		if ( array() !== $tombstones ) {
			// Paket 2, Schritt 5.8a: Löschungen zuerst und in eigenen Übertragungen - nur Kennungen.
			self::sende_grabsteine( array_slice( $tombstones, 0, QueuePolicy::GRABSTEINE_JE_STAPEL ), $state );
			return;
		}
		$queue = self::queue();
		if ( array() === $queue ) {
			// Nothing in hand - which is not the same as nothing to do.
			if ( self::refill_from_pending() ) {
				self::schedule( 5 );
			}
			return;
		}

		// The batch shrinks while the service is refusing something in it and
		// returns to fifty as soon as one gets through (Befund A7-2). The rule
		// lives in QueuePolicy, where its probe reads it (P-10-033).
		$teil      = QueuePolicy::split_batch( $queue, (int) $state['batch_size'] );
		$snapshots = array();
		$batch     = $teil['batch'];
		$rest      = $teil['rest'];
		// LGP-0226-001: der Zähler jeder Kennung, BEVOR ihr Schnappschuss gebaut wird. Wird eine Bestellung danach
		// geändert und erneut eingereiht, steht ihr Zähler nach der Antwort höher, und sie bleibt für den nächsten Lauf.
		$stand = self::zaehler();

		$gone     = array();
		$unlesbar = array();
		foreach ( $batch as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order ) {
				// Befund A7-3: this used to `continue` while the id had
				// already been sliced off the queue - the order simply
				// vanished from the sync.
				//
				// Befund C6-7: parking it was right for an order that cannot
				// be READ and wrong for one that no longer EXISTS. A deleted
				// order stayed in the parked list for good: the id has no
				// order behind it, so every run parked it again, and "Erneut
				// versuchen" emptied the list and refilled it in the same
				// breath - a red notice the merchant could not get rid of.
				// The service already learns about the deletion through the
				// tombstone the delete hook carries (K-2), so there is
				// nothing left to transmit here. It is finished, and said
				// once in the log rather than forever on the screen.
				$gone[] = (int) $order_id;
				continue;
			}
			try {
				$snapshot = OrderPush::wire_snapshot( $order );
			} catch ( \Throwable $e ) {
				// Paket 2, Schritt 5.9 (LGP-0431-011): Ein Betrag, der sich nicht lesen lässt (A1-08), oder auf 32-Bit-PHP
				// einer, der zu groß ist, warf bis zum 13.10.2026 aus dem ganzen Lauf - an derselben Bestellung an der Spitze,
				// bei jedem Lauf, und nichts dahinter ging mehr hinaus. Sie wird geparkt wie eine abgewiesene, mit Nummer.
				$unlesbar[ (int) $order_id ] = (string) $order->get_order_number();
				Log::error(
					'sync_unlesbar',
					'An order could not be read for the transfer; it is parked, the batch goes on without it.',
					array(
						'order' => (int) $order_id,
						'grund' => substr( get_class( $e ) . ': ' . $e->getMessage(), 0, 300 ),
					)
				);
				continue;
			}
			if ( null === $snapshot ) {
				// A WooCommerce draft. Never transmitted by design
				// (WireSnapshot::transmits), so dropping it is the answer,
				// not a loss.
				continue;
			}
			$snapshots[] = $snapshot;
		}
		// Durchsicht 5.9, Punkt 3: erst gegenprüfen - lässt sich eine Bestellung außerhalb des Stapels lesen, sind die am
		// Anfang einzeln kaputt (etwa alte importierte), und Halten löste sich nie: Derselbe Anfangsstapel käme stündlich.
		if ( count( $unlesbar ) >= QueuePolicy::BREMSE && array() === $snapshots && ! self::lesbar_ausserhalb( $batch ) ) {
			// Die Bremse von LGP-0226-004 auch hier (Gegenlesung 5.9): Lässt sich keine Bestellung des Stapels lesen - typisch
			// ein Filter eines anderen Plugins auf den Betrag -, ist nicht die Bestellung gemeint, sondern jede. Parken
			// sortierte den Shop aus; die Warteschlange hält, und die stündliche Probe ist der nächste Stapel.
			Leitung::merke( Leitung::als_systematisch( self::urteil_unlesbar(), self::UNLESBAR ), 'push' );
			self::store_state( QueuePolicy::stopped_state( $state, '', $state['event_uuid'] ) );
			Log::error( 'sync_leitung', 'No order of the batch could be read; the queue holds instead of parking every order.', array( 'count' => count( $unlesbar ) ) );
			self::schedule_ersetzen( Leitung::PROBE_ABSTAND_S );
			return;
		}
		if ( array() !== $unlesbar && array() !== self::parke_unlesbar( $unlesbar, $stand ) ) {
			// Durchsicht 5.9, Punkt 4: Die Parkliste ist voll - die übrigen bleiben vorgemerkt, und die Warteschlange hält wie
			// bei vollen Ablehnungen (§4.7), statt sie mit dem Stapel still zu entfernen.
			Leitung::merke( Leitung::als_systematisch( self::urteil_unlesbar(), 'parkliste_voll' ), 'push' );
			self::store_state( QueuePolicy::stopped_state( $state, '', $state['event_uuid'] ) );
			Log::error( 'sync_leitung', 'The parked list is full; unreadable orders stay queued and the queue holds.', array( 'count' => count( $unlesbar ) ) );
			self::schedule_ersetzen( Leitung::PROBE_ABSTAND_S );
			return;
		}
		// Nachlese 5.8a: die Hochwassermarke der Meldung „fehlt“ - die höchste je übertragene Kennung.
		Rueckfrage::merke_gesendet( array_column( $snapshots, 'woo_order_id' ) );
		if ( array() !== $gone ) {
			Log::info(
				'sync_push',
				count( $gone ) . ' queued orders no longer exist in this shop and were dropped from the queue.',
				array(
					'orders' => $gone,
					'count'  => count( $gone ),
				)
			);
		}

		if ( array() === $snapshots ) {
			// Befund B-9: Was dieser Lauf verbraucht hat, wird ENTFERNT - der
			// Rest der Liste, die vor dem Netzaufruf gelesen wurde, wird nicht
			// zurueckgeschrieben. Sonst verschwaende jede Bestellung, die
			// waehrend des Aufrufs dazukam.
			self::remove_from_queue( $batch, $stand );
			if ( array() !== $rest || self::refill_from_pending() ) {
				self::schedule( 5 );
				self::$weiter = true;
			}
			return;
		}

		// LGP-6009-004: der Fingerabdruck des Stapels über seinen INHALT - eine Wiederholung, in der sich eine Bestellung
		// geändert hat, ist eine andere Sendung und bekommt einen anderen Schlüssel.
		$fingerprint = QueuePolicy::batch_fingerprint( $snapshots );

		// Befund C6-15: the service treats `event_uuid` as a seven-day
		// idempotency key - the same key twice is answered without writing
		// anything a second time. A fresh uuid on every attempt made that
		// promise unreachable for exactly the case it exists for: the RETRY
		// of a batch whose answer never arrived. It belongs to the batch, so
		// it is minted with the batch and kept while the batch is the same
		// one; a narrowed or re-formed batch is a different send.
		$event_uuid = QueuePolicy::keeps_event_uuid( $state['event_uuid'], $state['last_batch'], $fingerprint )
			? (string) $state['event_uuid']
			: wp_generate_uuid4();
		self::store_state(
			array_merge(
				$state,
				array(
					'last_batch' => $fingerprint,
					'event_uuid' => $event_uuid,
				)
			)
		);

		$result = Client::send(
			'POST',
			'/v1/orders/bulk',
			array(
				'event_uuid' => $event_uuid,
				'orders'     => $snapshots,
			)
		);
		// Paket 2, Schritt 5.2: das EINE Urteil (`Leitung`) - es hält den Zustand, trennt bei einem wertlosen Token und
		// schreibt die Protokollzeile eines neuen Zustands.
		$urteil = Leitung::antwort( $result, 'push' );
		$error  = $urteil['code'];

		if ( Leitung::ART_OK === $urteil['art'] ) {
			// Befund B-9: Was dieser Lauf verbraucht hat, wird ENTFERNT - der
			// Rest der Liste, die vor dem Netzaufruf gelesen wurde, wird nicht
			// zurueckgeschrieben. Sonst verschwaende jede Bestellung, die
			// waehrend des Aufrufs dazukam. Und seit 5.8a nur, was seit dem
			// Lesen unveraendert blieb (LGP-0226-001).
			self::remove_from_queue( $batch, $stand );
			self::reset_failures();
			self::$gesendet += count( $snapshots );
			$more            = array() !== $rest || array() !== self::tombstones();
			if ( ! $more ) {
				$more = self::refill_from_pending();
			}
			if ( $more ) {
				self::schedule( 5 );
				self::$weiter = true;
			}
			return;
		}

		if ( Leitung::ART_TOKEN_WEG === $urteil['art'] ) {
			// F-P05: pause, no automatic retries. The service says the token is
			// worthless (`Leitung::antwort()` has marked the connection
			// disconnected), so repeating is pointless and reconnecting is the
			// only way back.
			$state['paused'] = true;
			update_option( self::OPTION_STATE, $state, false );
			return;
		}

		if ( in_array( $urteil['art'], array( Leitung::ART_PROBE, Leitung::ART_HALTEN, Leitung::ART_LOKAL ), true ) ) {
			// Ein Mensch muss handeln - die Uhr stellen, das Plugin aktualisieren, das Konto freigeben -, oder die Umgebung
			// sendet gar nicht erst. Nichts an der Nutzlast ist falsch: nichts wird geparkt, nichts halbiert, und die
			// Leiter der Störung zählt nicht mit, denn ihr Satz („seit 24 Stunden gestört“) wäre hier falsch
			// (`QueuePolicy::stopped_state()`). Weiter geht es nach der stündlichen Probe.
			self::store_state( QueuePolicy::stopped_state( $state, $fingerprint, $event_uuid ) );
			self::schedule_ersetzen( Leitung::PROBE_ABSTAND_S );
			return;
		}

		if ( Leitung::ART_PARKEN === $urteil['art'] ) {
			self::nach_ablehnung( $urteil, $state, $snapshots, $fingerprint, $event_uuid, $stand );
			return;
		}

		self::nach_stoerung( $state, $fingerprint, $event_uuid, (int) $result['code'], $error );
	}

	/**
	 * Das Urteil, unter dem eine Warteschlange voller unlesbarer Bestellungen hält - es kommt von keiner Antwort.
	 *
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	private static function urteil_unlesbar(): array {
		return array(
			'zustand' => Leitung::V3_SYSTEMATISCH,
			'art'     => Leitung::ART_HALTEN,
			'code'    => self::UNLESBAR,
			'ursache' => null,
			'details' => array(),
			'hinweis' => null,
			'http'    => 0,
		);
	}

	/**
	 * Unlesbare Bestellungen parken - mit Nummer, ohne Feld (LGP-0431-011). Aus der Warteschlange geht nur, was die
	 * Parkliste wirklich aufnahm; ist sie voll, bleibt eine Bestellung vorgemerkt, statt verloren zu gehen.
	 *
	 * @param array<int, string> $unlesbar Nummer je Kennung.
	 * @param array<int, int>    $stand    Die Zähler beim Lesen (LGP-0226-001).
	 * @return array<int, int> Die Kennungen, die keinen Platz mehr fanden.
	 */
	private static function parke_unlesbar( array $unlesbar, array $stand ): array {
		$nachher = QueuePolicy::block(
			self::blocked(),
			array_keys( $unlesbar ),
			0,
			self::UNLESBAR,
			time(),
			array_map(
				static fn( string $nummer ): array => array(
					'nummer' => $nummer,
					'feld'   => '',
				),
				$unlesbar
			)
		);
		self::store_blocked( $nachher );
		$geparkt = array_values( array_intersect( array_keys( $unlesbar ), array_column( $nachher, 'id' ) ) );
		self::remove_from_queue( $geparkt, $stand );
		return array_values( array_diff( array_keys( $unlesbar ), $geparkt ) );
	}

	/**
	 * Ob sich eine Bestellung außerhalb des Stapels lesen lässt - die jüngste der Warteschlange (Durchsicht 5.9, Punkt 3).
	 * Ohne eine solche gilt der Stapel als Zeichen für jede: Halten ist dann der sichere Weg.
	 *
	 * @param array<int, int> $batch Der Stapel.
	 */
	private static function lesbar_ausserhalb( array $batch ): bool {
		$aussen = array_values( array_diff( self::queue(), $batch ) );
		$id     = end( $aussen );
		if ( false === $id ) {
			return false;
		}
		$order = wc_get_order( (int) $id );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}
		try {
			OrderPush::wire_snapshot( $order );
			return true;
		} catch ( \Throwable $e ) {
			Log::warn( 'sync_unlesbar', 'An order outside the batch cannot be read either; the queue holds.', array( 'order' => (int) $id ) );
			return false;
		}
	}

	/**
	 * F-P04: Der Stapel bleibt, die Warteschlange weicht zurück (15 min, 1 h, 6 h).
	 *
	 * @param array<string, mixed> $state       Zustand vor dem Lauf.
	 * @param string               $fingerprint Fingerabdruck des Stapels.
	 * @param string               $event_uuid  Sein Schlüssel - derselbe Stapel, derselbe Schlüssel (C6-15).
	 * @param int                  $http        HTTP-Status.
	 * @param string|null          $error       Fehlercode.
	 */
	private static function nach_stoerung( array $state, string $fingerprint, string $event_uuid, int $http, ?string $error ): void {
		$failures = (int) $state['failures'] + 1;
		self::store_state(
			array_merge(
				$state,
				array(
					'failures'        => $failures,
					'first_failed_at' => $state['first_failed_at'] ?? time(),
					'paused'          => false,
					'last_batch'      => $fingerprint,
					// C6-15: derselbe Stapel, also derselbe Schluessel.
					'event_uuid'      => $event_uuid,
				)
			)
		);
		Log::warn(
			'F-P04',
			'Push failed; retrying with backoff.',
			array(
				'failures' => $failures,
				'http'     => $http,
				'code'     => $error,
			)
		);
		self::schedule_ersetzen( QueuePolicy::retry_delay( $failures ) );
	}

	/**
	 * Die gemerkten Schlüsselmarken vorgemerkter Löschungen, nach Kennung (Schritt 5.8b-2).
	 *
	 * @return array<int, string>
	 */
	private static function grabstein_marken(): array {
		$roh = get_option( self::OPTION_GRABSTEIN_MARKEN, array() );
		$aus = array();
		foreach ( is_array( $roh ) ? $roh : array() as $id => $marke ) {
			if ( is_string( $marke ) && 1 === preg_match( '/^[0-9a-f]{16}$/', $marke ) ) {
				$aus[ (int) $id ] = $marke;
			}
		}
		return $aus;
	}

	/**
	 * Die Einträge des Teils `geloescht` - je Kennung, mit Schlüsselmarke, wo eine gemerkt ist (Schritt 5.8b-2;
	 * `fixtures/sync/geloescht-wire-cases.json`).
	 *
	 * @param array<int, int>    $ids    Die Kennungen.
	 * @param array<int, string> $marken Die gemerkten Marken.
	 * @return array<int, array<string, int|string>>
	 */
	public static function grabstein_eintraege( array $ids, array $marken ): array {
		return array_map(
			static fn( int $id ): array => isset( $marken[ $id ] ) ? array(
				'id'              => $id,
				'schluesselmarke' => $marken[ $id ],
			) : array( 'id' => $id ),
			array_values( $ids )
		);
	}

	/**
	 * Löschungen senden - nur Kennungen, in eigenen Übertragungen (Paket 2, Schritt 5.8a; E12; LGP-0431-001).
	 *
	 * Nach der Antwort gehen genau die gesendeten Kennungen aus der Liste; was während des Sendens dazukam, bleibt
	 * (LGP-6005-017). Eine Ablehnung eines solchen Stapels meint nie eine Bestellung - eine Kennung kann am Schema nicht
	 * scheitern -, sondern jede: Die Leitung hält an, nichts wird geparkt.
	 *
	 * @param array<int, int>      $ids   Die Kennungen dieses Stapels.
	 * @param array<string, mixed> $state Zustand der Warteschlange.
	 */
	private static function sende_grabsteine( array $ids, array $state ): void {
		$fingerprint = 'g' . QueuePolicy::batch_fingerprint( $ids );
		$event_uuid  = QueuePolicy::keeps_event_uuid( $state['event_uuid'], $state['last_batch'], $fingerprint )
			? (string) $state['event_uuid']
			: wp_generate_uuid4();
		self::store_state(
			array_merge(
				$state,
				array(
					'last_batch' => $fingerprint,
					'event_uuid' => $event_uuid,
				)
			)
		);
		$result = Client::send(
			'POST',
			'/v1/orders/bulk',
			array(
				'event_uuid' => $event_uuid,
				'orders'     => array(),
				'geloescht'  => self::grabstein_eintraege( $ids, self::grabstein_marken() ),
			)
		);
		$urteil = Leitung::antwort( $result, 'push' );
		if ( Leitung::ART_OK === $urteil['art'] ) {
			self::under_queue_lock(
				static function () use ( $ids ): void {
					self::store_tombstones( QueuePolicy::ohne_grabsteine( self::tombstones(), $ids ) );
					$marken = array_diff_key( self::grabstein_marken(), array_flip( $ids ) );
					if ( array() === $marken ) {
						delete_option( self::OPTION_GRABSTEIN_MARKEN );
					} else {
						update_option( self::OPTION_GRABSTEIN_MARKEN, $marken, false );
					}
				}
			);
			self::reset_failures();
			if ( self::has_work() ) {
				self::schedule( 5 );
			}
			return;
		}
		if ( Leitung::ART_TOKEN_WEG === $urteil['art'] ) {
			$state['paused'] = true;
			update_option( self::OPTION_STATE, $state, false );
			return;
		}
		if ( in_array( $urteil['art'], array( Leitung::ART_PROBE, Leitung::ART_HALTEN, Leitung::ART_LOKAL ), true ) ) {
			self::store_state( QueuePolicy::stopped_state( $state, $fingerprint, $event_uuid ) );
			self::schedule_ersetzen( Leitung::PROBE_ABSTAND_S );
			return;
		}
		if ( Leitung::ART_PARKEN === $urteil['art'] ) {
			Leitung::merke( Leitung::als_systematisch( $urteil, $urteil['code'] ), 'push' );
			self::store_state( QueuePolicy::stopped_state( $state, $fingerprint, $event_uuid ) );
			Log::error(
				'sync_leitung',
				'The service refused a batch of deleted orders; the queue holds instead of dropping them.',
				array(
					'http'  => $urteil['http'],
					'code'  => $urteil['code'],
					'count' => count( $ids ),
				)
			);
			self::schedule_ersetzen( Leitung::PROBE_ABSTAND_S );
			return;
		}
		self::nach_stoerung( $state, $fingerprint, $event_uuid, (int) $result['code'], $urteil['code'] );
	}

	/**
	 * Was eine abgelehnte Nutzlast mit der Warteschlange macht (F-P10; Zustandsliste §4.7, §4.16, §4.17).
	 *
	 * Vier Regeln, in dieser Reihenfolge:
	 *
	 * 1. Hält die Leitung schon systematisch an (V3), ist die Ablehnung dieses Stapels seine stündliche Probe - sie
	 *    bestätigt das Halten und parkt nichts.
	 * 2. Mehrere Nutzlasten: Nennt der Dienst die schuldige (R3-01), wird genau sie geparkt; sonst wird der Stapel
	 *    halbiert (A7-2).
	 * 3. Eine einzelne Nutzlast wird erst nach einer Bestätigungsrunde geparkt - und die Marke dafür setzt NUR eine
	 *    Ablehnung (LGP-0226-009). Bis zum 12.10.2026 las die Regel `last_batch`, und das setzt jeder Lauf schon vor dem
	 *    Senden: Nach einer 503 für denselben Stapel parkte die erste 400 sofort.
	 * 4. Vor dem Parken fragt die Bremse, ob nicht die Bestellung gemeint ist, sondern jede (LGP-0226-004). Dann hält die
	 *    Leitung an, und die zuletzt Geparkten gehen an den Kopf der Warteschlange zurück, statt dass Bestellung um
	 *    Bestellung aussortiert wird. Ebenso, wenn die Parkliste voll ist: Was nicht geparkt werden kann, bleibt in der
	 *    Warteschlange (LGP-0422-017) - nie geht eine Bestellung ohne Eintrag hinaus.
	 *
	 * @param array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int} $urteil      Das Urteil.
	 * @param array<string, mixed>                                                                                                                         $state       Zustand der Warteschlange vor dem Lauf.
	 * @param array<int, array<string, mixed>>                                                                                                             $snapshots   Der abgelehnte Stapel.
	 * @param string                                                                                                                                       $fingerprint Fingerabdruck des Stapels.
	 * @param string                                                                                                                                       $event_uuid  Schlüssel des Stapels.
	 * @param array<int, int>                                                                                                                              $gelesen     Die Zähler vor dem Bau der Schnappschüsse.
	 */
	private static function nach_ablehnung( array $urteil, array $state, array $snapshots, string $fingerprint, string $event_uuid, array $gelesen ): void {
		$http  = $urteil['http'];
		$error = $urteil['code'];
		$stand = Leitung::stand();
		if ( null !== $stand && Leitung::V3_SYSTEMATISCH === $stand['zustand'] && 'push' === $stand['weg'] ) {
			Leitung::merke( Leitung::als_systematisch( $urteil, $stand['code'] ), 'push' );
			self::store_state( QueuePolicy::stopped_state( $state, $fingerprint, $event_uuid ) );
			self::schedule_ersetzen( Leitung::PROBE_ABSTAND_S );
			return;
		}

		$named = QueuePolicy::named_index( isset( $urteil['details']['order_index'] ) && is_scalar( $urteil['details']['order_index'] ) ? (string) $urteil['details']['order_index'] : null, count( $snapshots ) );
		if ( count( $snapshots ) > 1 && null === $named ) {
			// Befund A7-2: do NOT park fifty orders because the service
			// refused one of them. Halve and try again; in about six rounds
			// the offending payload stands alone, and everything in front of
			// it has already gone through.
			self::store_state(
				array_merge(
					$state,
					array(
						'failures'        => $state['failures'] + 1,
						'first_failed_at' => $state['first_failed_at'] ?? time(),
						'paused'          => false,
						'last_batch'      => $fingerprint,
						'batch_size'      => QueuePolicy::narrow( count( $snapshots ) ),
					)
				)
			);
			Log::warn(
				'F-P10',
				'Push refused; narrowing the batch to find the payload at fault.',
				array(
					'http'  => $http,
					'code'  => $error,
					'count' => count( $snapshots ),
				)
			);
			self::schedule( 15 );
			return;
		}

		$index = null === $named ? 0 : $named;
		if ( null === $named && ( $state['last_refused'] ?? null ) !== $fingerprint ) {
			// Eine einzelne Nutzlast, zum ersten Mal abgelehnt: eine Bestätigungsrunde nach einer Minute - eine Saldofest-App,
			// die eine schlechte Minute hat, soll keine Bestellung kosten.
			self::store_state(
				array_merge(
					$state,
					array(
						'failures'        => $state['failures'] + 1,
						'first_failed_at' => $state['first_failed_at'] ?? time(),
						'paused'          => false,
						'last_batch'      => $fingerprint,
						'last_refused'    => $fingerprint,
						'event_uuid'      => $event_uuid,
					)
				)
			);
			self::schedule( 60 );
			return;
		}

		$schuldig    = $snapshots[ $index ];
		$schuldig_id = (int) $schuldig['woo_order_id'];
		$ablehnungen = QueuePolicy::mit_ablehnung( (array) ( $state['ablehnungen'] ?? array() ), $schuldig_id, $error, false );
		$voll        = count( self::blocked() ) >= QueuePolicy::MAX_BLOCKED;
		if ( QueuePolicy::systematisch( $ablehnungen ) || $voll ) {
			// Nicht die Bestellung ist gemeint, sondern jede - oder es ist kein Platz mehr, sie einzeln zu nennen.
			self::zurueck_an_den_kopf( array_slice( $ablehnungen, 0, -1 ) );
			Leitung::merke( Leitung::als_systematisch( $urteil, $voll ? 'parkliste_voll' : $error ), 'push' );
			$halten                = QueuePolicy::stopped_state( $state, $fingerprint, $event_uuid );
			$halten['ablehnungen'] = array();
			self::store_state( $halten );
			Log::error(
				'sync_leitung',
				$voll ? 'The parked list is full; the queue holds instead of dropping orders.' : 'Three different orders were refused with the same code; the queue holds instead of parking every order.',
				array(
					'http'  => $http,
					'code'  => $error,
					'count' => count( $ablehnungen ),
				)
			);
			self::schedule_ersetzen( Leitung::PROBE_ABSTAND_S );
			return;
		}

		self::store_blocked(
			QueuePolicy::block(
				self::blocked(),
				array( $schuldig_id ),
				$http,
				$error,
				time(),
				array(
					$schuldig_id => array(
						'nummer' => (string) ( $schuldig['order_number'] ?? '' ),
						'feld'   => isset( $urteil['details']['feld'] ) && is_string( $urteil['details']['feld'] ) ? $urteil['details']['feld'] : '',
					),
				)
			)
		);
		// Befund B-9: die eine Id geht weg, die ganze alte Liste wird nicht zurueckgeschrieben - und nur, wenn sie seit dem
		// Lesen unveraendert blieb (LGP-0226-001): Eine unterwegs berichtigte Bestellung bekommt ihren neuen Versuch.
		self::remove_from_queue( array( $schuldig_id ), $gelesen );
		// Geparkt ist geparkt: Der Rest geht wieder in vollen Stapeln, und eine Störung war es nicht. Was bleibt, ist die
		// Serie, aus der die Bremse liest.
		self::store_state(
			array(
				'failures'        => 0,
				'first_failed_at' => null,
				'paused'          => false,
				'last_batch'      => '',
				'batch_size'      => QueuePolicy::BATCH_SIZE,
				'ablehnungen'     => $ablehnungen,
			)
		);
		Log::error(
			'F-P10',
			'Push refused; the payload at fault was parked and the queue continues.',
			array(
				'orders' => array( $schuldig_id ),
				'http'   => $http,
				'code'   => $error,
				'count'  => count( $snapshots ),
			)
		);
		self::schedule( 5 );
	}

	/**
	 * Die zuletzt geparkten Bestellungen einer Serie gehen an den Kopf der Warteschlange zurück (Zustandsliste V3).
	 *
	 * Bestellungen an den Anfang der Warteschlange (Grabsteine werden seit 5.8a nie geparkt) - unter ihrem Riegel, und
	 * auch dann, wenn sie dadurch kurz über 500 wächst: Eine Bestellung, die schon einmal in ihr stand, fällt nicht
	 * wegen einer Grenze heraus, die nur das Arbeitspensum begrenzt.
	 *
	 * @param array<int, array{id: int, code: string|null, grabstein: bool}> $ablehnungen Die Serie.
	 */
	private static function zurueck_an_den_kopf( array $ablehnungen ): void {
		if ( array() === $ablehnungen ) {
			return;
		}
		$ids        = array_map( static fn( array $a ): int => (int) $a['id'], $ablehnungen );
		$geparkte   = self::blocked();
		$verbleiben = array();
		foreach ( $geparkte as $eintrag ) {
			if ( ! in_array( $eintrag['id'], $ids, true ) ) {
				$verbleiben[] = $eintrag;
			}
		}
		self::store_blocked( $verbleiben );
		$bestellungen = $ids;
		self::under_queue_lock(
			static function () use ( $bestellungen ): void {
				$rest = array_values( array_diff( self::queue(), $bestellungen ) );
				update_option( self::OPTION_QUEUE, array_merge( $bestellungen, $rest ), false );
			}
		);
	}

	/**
	 * Top the queue up from the pending periods. Returns whether anything was
	 * added, so the caller knows whether another run is worth scheduling.
	 */
	private static function refill_from_pending(): bool {
		$pending = self::pending();
		if ( array() === $pending ) {
			return false;
		}
		$queue = self::queue();
		$room  = QueuePolicy::MAX_ENTRIES - count( $queue );
		if ( $room <= 0 ) {
			return false;
		}
		$entry = $pending[0];
		$ids   = OrderPush::order_ids_of_period( (string) $entry['period'], $room, (int) $entry['offset'] );
		if ( array() === $ids ) {
			// This period is walked to its end; the next one may still owe.
			self::under_queue_lock(
				static function () use ( $entry ): void {
					self::store_pending(
						QueuePolicy::cursor_setzen(
							self::pending(),
							(string) $entry['period'],
							(int) $entry['offset'],
							array(
								'offset' => (int) $entry['offset'],
								'done'   => true,
							)
						)
					);
				}
			);
			return array() !== self::pending();
		}
		// Befund B-9: lesen, rechnen und zurueckschreiben unter EINEM Riegel.
		// `$queue` oben diente nur der Platzberechnung; gerechnet wird mit dem
		// Stand, der unter dem Riegel wirklich dasteht.
		$result = self::add_to_queue( $ids );
		$cursor = QueuePolicy::advance_cursor( (int) $entry['offset'], $room, count( $ids ), count( $result['rejected'] ) );
		$moved  = $cursor['offset'] > (int) $entry['offset'];
		// LGP-0226-011: nur den eigenen Eintrag, und nur, wenn ihn seit dem Lesen niemand neu gesetzt hat - unter dem
		// Riegel. Bis zum 12.10.2026 wurde die ganze Liste zurückgeschrieben, die vor der Abfrage gelesen war.
		self::under_queue_lock(
			static function () use ( $entry, $cursor ): void {
				self::store_pending( QueuePolicy::cursor_setzen( self::pending(), (string) $entry['period'], (int) $entry['offset'], $cursor ) );
			}
		);
		return $moved;
	}

	/**
	 * Release the parked orders and try them again (F-P10).
	 */
	public static function retry_blocked(): void {
		check_admin_referer( 'saldofest_retry_blocked' );
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			Guard::deny( 'abgleich_warteschlange' );
		}
		$ids = self::blocked_ids();
		delete_option( self::OPTION_STATE );
		// Hielt die Warteschlange systematisch an (Bremse oder volle Parkliste), ist dieser Klick der Versuch: Lehnt die
		// Saldofest-App wieder jede ab, hält sie nach drei Bestellungen wieder an.
		$stand = Leitung::stand();
		if ( null !== $stand && Leitung::V3_SYSTEMATISCH === $stand['zustand'] && 'push' === $stand['weg'] ) {
			Leitung::frei();
		}
		// Befund C6-7: an id whose order is gone must not come back. Before
		// this, the button emptied the parked list and refilled it with the
		// same ids on the very next run - and one deleted order kept the red
		// notice on the screen for good.
		$alive = QueuePolicy::still_present(
			$ids,
			static fn( int $order_id ): bool => wc_get_order( $order_id ) instanceof \WC_Order
		);
		if ( count( $alive ) !== count( $ids ) ) {
			Log::info(
				'sync_push',
				( count( $ids ) - count( $alive ) ) . ' parked orders no longer exist and were not queued again.',
				array( 'count' => count( $ids ) - count( $alive ) )
			);
		}
		// LGP-0226-019: erst einreihen, dann aus der Parkliste nur, was eingereiht wurde oder nicht mehr existiert - unter
		// dem Riegel. Was nicht in die Warteschlange passt, bleibt geparkt, mit Nummer und Grund.
		$gone = array_values( array_diff( $ids, $alive ) );
		$r    = (array) self::under_queue_lock(
			static function () use ( $alive, $gone ): array {
				$r = QueuePolicy::freigeben( self::queue(), self::blocked(), $alive, $gone );
				update_option( self::OPTION_QUEUE, $r['queue'], false );
				self::store_zaehler( QueuePolicy::zaehle( self::zaehler(), $r['accepted'] ) );
				self::store_blocked( $r['blocked'] );
				return $r;
			}
		);
		self::schedule( 5 );
		// Befund G3-19, dieselbe Bauart wie bei den Rechnungsbildern: Der
		// Klick nahm die rote Meldung weg und stellte nichts an ihre Stelle.
		// Der Satz bleibt auf dem Server (6-16), die Adresse traegt eine
		// Flagge, und `blocked_notice()` druckt ihn dort, wo die Meldung
		// stand.
		// LGP-5155-005: und er nennt die Bestellungen, die es nicht mehr gibt.
		\Saldofest\Admin\Flash::set( 'warteschlange', Leitungsbild::erneut_satz( count( $r['accepted'] ), count( $gone ), count( $r['rejected'] ) ) );
		$ziel = wp_get_referer() ? wp_get_referer() : admin_url();
		wp_safe_redirect( add_query_arg( 'sf_queue_retry', '1', $ziel ) );
		exit;
	}

	/**
	 * Persist the dismissal until the next successful push (Befund I-4).
	 */
	public static function dismiss_notice(): void {
		check_admin_referer( 'saldofest_dismiss_pushfail' );
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			Guard::deny( 'abgleich_hinweis_aus' );
		}
		// Dismissed is THIS state - noted with its name and its first moment. A new one has another note and shows
		// again, even if no batch went through in between. A state that cannot be dismissed leaves no note.
		$haupt   = Leitungsbild::haupt();
		$vermerk = null !== $haupt && \Saldofest\Admin\Leitungshinweis::ausblendbar( $haupt ) ? \Saldofest\Admin\Leitungshinweis::schluessel( $haupt ) : '';
		update_option( \Saldofest\Admin\Leitungshinweis::WEGGEKLICKT, $vermerk, false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Reset queue and failure state - beim Verbinden mit einer ANDEREN Site (seit 5.8a nicht mehr beim Trennen: Was ein
	 * Shop schuldet, schuldet er seiner Site weiter, bis feststeht, dass er sie wechselt).
	 */
	public static function reset(): void {
		delete_option( self::OPTION_QUEUE );
		delete_option( self::OPTION_ZAEHLER );
		delete_option( self::OPTION_STATE );
		delete_option( self::OPTION_BLOCKED );
		delete_option( self::OPTION_BLOCKED_TOMBSTONES );
		delete_option( self::OPTION_TOMBSTONES );
		delete_option( self::OPTION_GRABSTEIN_MARKEN );
		delete_option( self::OPTION_PENDING );
		delete_option( self::OPTION_DEPARTED );
		delete_option( 'saldofest_pushfail_notice_dismissed' );
	}

	/**
	 * Nach dem Neuverbinden DERSELBEN Site (Paket 2, Schritt 5.2; Zustandsliste §5.9, LGP-5153-014): Warteschlange,
	 * Grabsteine, Nachschub und Parkliste bleiben - nur die Fehlschlagsfolge des alten Zugangs endet.
	 *
	 * Bis zum 12.10.2026 leerte jedes Neuverbinden die Warteschlange. Jeder neue Knopf „Neu verbinden“ (getrennt,
	 * Schlüssel unbekannt oder unlesbar, Erneuerung nicht angekommen) hätte damit Grabsteine und Parkliste gekostet -
	 * und der Satz zum unlesbaren Schlüssel verspricht „Ihre Bestellungen werden weiter vorgemerkt“. Dieselbe Site ist
	 * derselbe Shop im selben Saldofest-Konto; was er schuldet, schuldet er weiter.
	 */
	public static function nach_neuverbinden(): void {
		self::reset_failures();
		if ( self::has_work() ) {
			self::schedule( 5 );
		}
	}

	/**
	 * Clear the failure streak after a success. The parked orders are NOT
	 * cleared here: a later batch getting through says nothing about the one
	 * the service refused.
	 */
	private static function reset_failures(): void {
		delete_option( self::OPTION_STATE );
		delete_option( 'saldofest_pushfail_notice_dismissed' );
	}

	/**
	 * Current queue.
	 *
	 * @return array<int, int>
	 */
	public static function queue(): array {
		$queue = get_option( self::OPTION_QUEUE, array() );
		return is_array( $queue ) ? array_map( 'intval', $queue ) : array();
	}

	/**
	 * Der Name des Warteschlangen-Riegels (Befund B-9).
	 *
	 * Benannte MySQL-Riegel gelten fuer den ganzen Server, also traegt der
	 * Name den Tabellenpraefix; MySQL begrenzt ihn auf 64 Zeichen, deshalb
	 * gehasht. Dieselbe Bauart wie `ExportsRepo::lock_name()`.
	 */
	private static function queue_lock_name(): string {
		// Paket 3 ([821], LGP-5055-013): mit der Datenbank - `GET_LOCK` gilt serverweit.
		return \Saldofest\Riegel::name( 'saldofest_queue_' );
	}

	/**
	 * EIN Lesen-Aendern-Schreiben der Warteschlange, unter einem Riegel
	 * (Befund B-9).
	 *
	 * WAS FALSCH WAR. Die Warteschlange liegt in einer WordPress-Option, und
	 * sie wurde an vierzehn Stellen im Muster *lesen, rechnen, ganz
	 * zurueckschreiben* geaendert. `update_option()` kennt kein
	 * Vergleichen-und-Setzen. Zwei Bestellungen, die im selben Moment
	 * abschliessen, lesen beide dieselbe Liste, haengen jede IHRE Id an und
	 * schreiben beide die ganze Liste zurueck: Die zweite Schreibung gewinnt,
	 * die erste Bestellung ist verschwunden. Dasselbe zwischen dem Entleeren
	 * im Cron-Lauf und einer gleichzeitig eintreffenden Bestellung.
	 *
	 * Ein Umsatz fehlt danach im Dienst, und der Shop meldet nichts - die
	 * Bestellung war ja "eingereiht". Genau der Schaden, den A10-04 an anderer
	 * Stelle ausdruecklich ernst nimmt, nur ohne Ursache im eigenen Code.
	 *
	 * ZWEI DINGE MACHEN DAS DICHT:
	 *
	 *   1. Der Riegel. Unter ihm faellt Lesen und Schreiben zusammen, also
	 *      kann keine Schreibung eine andere verschlucken.
	 *   2. Die frische Lesung. Ein dauerhafter Objektzwischenspeicher koennte
	 *      den Stand halten, den DIESE Anfrage vor dem Riegel gelesen hat -
	 *      dann waere der Riegel umsonst.
	 *
	 * Bekommen wir ihn in zwei Sekunden nicht, wird trotzdem geschrieben. Eine
	 * Schreibung unter dem Riegel dauert Mikrosekunden - er umschliesst
	 * NIEMALS einen Netzaufruf -, also heisst "zwei Sekunden vergeblich" nicht
	 * "belegt", sondern "die Datenbank antwortet nicht". Und dann ist die alte
	 * Bauart immer noch besser als eine Bestellung, die den Bestellabschluss
	 * scheitern laesst.
	 *
	 * @param callable $arbeit Was unter dem Riegel geschieht.
	 * @return mixed Was die Arbeit zurueckgibt.
	 */
	private static function under_queue_lock( callable $arbeit ) {
		global $wpdb;
		// LGP-2386-001: Riegel und frische Lesung über die Schreibverbindung (HyperDB, LudicrousDB).
		\Saldofest\Riegel::zum_schreiber();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, not a query result.
		$taken = \Saldofest\Riegel::genommen( $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 2)', self::queue_lock_name() ) ) );
		foreach ( array( self::OPTION_QUEUE, self::OPTION_ZAEHLER, self::OPTION_TOMBSTONES, self::OPTION_PENDING, self::OPTION_BLOCKED ) as $option ) {
			wp_cache_delete( $option, 'options' );
		}
		try {
			return $arbeit();
		} finally {
			if ( $taken ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::queue_lock_name() ) );
			}
		}
	}

	/**
	 * Ids einreihen (Befund B-9).
	 *
	 * @param array<int, int> $ids Bestell-Ids.
	 * @return array{queue: array<int, int>, accepted: array<int, int>, rejected: array<int, int>}
	 */
	private static function add_to_queue( array $ids ): array {
		return (array) self::under_queue_lock(
			static function () use ( $ids ): array {
				$result = QueuePolicy::enqueue_all( self::queue(), $ids, self::blocked_ids() );
				update_option( self::OPTION_QUEUE, $result['queue'], false );
				// LGP-0226-001: Jede Kennung, die jetzt in der Warteschlange steht - neu oder schon da -, zählt hoch.
				self::store_zaehler( QueuePolicy::zaehle( self::zaehler(), array_values( array_intersect( array_map( 'intval', $ids ), $result['queue'] ) ) ) );
				return $result;
			}
		);
	}

	/**
	 * Ids aus der Warteschlange nehmen (Befund B-9).
	 *
	 * Hier lag der zweite Teil desselben Fehlers: Der Entleerungslauf schrieb
	 * den REST der Liste zurueck, die er vor dem Netzaufruf gelesen hatte -
	 * und loeschte damit jede Bestellung, die waehrend des Aufrufs dazukam.
	 * Ein Netzaufruf dauert Sekunden; genau darin faellt ein Bestellabschluss.
	 *
	 * Entfernt werden deshalb die Ids, die dieser Lauf wirklich verbraucht
	 * hat, statt eine alte Liste zurueckzuschreiben.
	 *
	 * Seit 5.8a (LGP-0226-001) nur, was seit dem Lesen unveraendert blieb: `QueuePolicy::verbraucht()`.
	 *
	 * @param array<int, int> $ids   Verbrauchte Bestell-Ids.
	 * @param array<int, int> $stand Die Zähler, gelesen vor dem Bau der Schnappschüsse.
	 */
	private static function remove_from_queue( array $ids, array $stand ): void {
		if ( array() === $ids ) {
			return;
		}
		self::under_queue_lock(
			static function () use ( $ids, $stand ): void {
				$r = QueuePolicy::verbraucht( self::queue(), self::zaehler(), $stand, $ids );
				update_option( self::OPTION_QUEUE, $r['queue'], false );
				self::store_zaehler( $r['zaehler'] );
			}
		);
	}

	/**
	 * Die Zähler je Kennung (LGP-0226-001).
	 *
	 * @return array<int, int>
	 */
	private static function zaehler(): array {
		$roh = get_option( self::OPTION_ZAEHLER, array() );
		$aus = array();
		foreach ( is_array( $roh ) ? $roh : array() as $id => $n ) {
			$aus[ (int) $id ] = (int) $n;
		}
		return $aus;
	}

	/**
	 * Die Zähler schreiben.
	 *
	 * @param array<int, int> $zaehler Kennung => Zähler.
	 */
	private static function store_zaehler( array $zaehler ): void {
		if ( array() === $zaehler ) {
			delete_option( self::OPTION_ZAEHLER );
			return;
		}
		update_option( self::OPTION_ZAEHLER, $zaehler, false );
	}

	/**
	 * Periods that still owe orders to the queue.
	 *
	 * @return array<int, array{period: string, offset: int, total: int}>
	 */
	public static function pending(): array {
		$rows = get_option( self::OPTION_PENDING, array() );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['period'] ) ) {
				$out[] = array(
					'period' => (string) $row['period'],
					'offset' => (int) ( $row['offset'] ?? 0 ),
					'total'  => (int) ( $row['total'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Orders still to be transmitted: the queue plus everything the pending
	 * cursors have not reached yet. This is the number the Abgleich tab shows
	 * while an initial sync runs (Befund A7-6).
	 *
	 * Seit 5.8a mit den wartenden Löschungen (LGP-2292-001): Eine vorgemerkte Löschung ist Arbeit, die lokal wartet.
	 *
	 * @return array{outstanding: int, total: int, geloescht: int}
	 */
	public static function transfer_progress(): array {
		$outstanding = count( self::queue() );
		$total       = $outstanding;
		foreach ( self::pending() as $entry ) {
			$left         = max( 0, $entry['total'] - $entry['offset'] );
			$outstanding += $left;
			$total       += $entry['total'];
		}
		return array(
			'outstanding' => $outstanding,
			'total'       => $total,
			'geloescht'   => count( self::tombstones() ),
		);
	}

	/**
	 * Die Kennungen gelöschter Bestellungen, die auf den Dienst warten - samt der alten Form und der alten Parkliste
	 * (`QueuePolicy::grabsteine()`).
	 *
	 * @return array<int, int>
	 */
	public static function tombstones(): array {
		return QueuePolicy::grabsteine( get_option( self::OPTION_TOMBSTONES, array() ), get_option( self::OPTION_BLOCKED_TOMBSTONES, array() ) );
	}

	/**
	 * Orders the service refused permanently.
	 *
	 * Seit dem 12.10.2026 mit Bestellnummer und beanstandetem Feld (LGP-0226-003): Die Liste nannte nur die interne Id, und
	 * der Händler fand die Bestellung nicht, die er prüfen sollte.
	 *
	 * @return array<int, array{id: int, code: int, error: string|null, at: int, nummer: string, feld: string}>
	 */
	public static function blocked(): array {
		$rows = get_option( self::OPTION_BLOCKED, array() );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$out[] = array(
					'id'     => (int) $row['id'],
					'code'   => (int) ( $row['code'] ?? 0 ),
					'error'  => isset( $row['error'] ) ? (string) $row['error'] : null,
					'at'     => (int) ( $row['at'] ?? 0 ),
					'nummer' => (string) ( $row['nummer'] ?? '' ),
					'feld'   => (string) ( $row['feld'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Ids of the parked orders.
	 *
	 * @return array<int, int>
	 */
	public static function blocked_ids(): array {
		return array_map( static fn( array $row ): int => $row['id'], self::blocked() );
	}

	/**
	 * Failure state.
	 *
	 * @return array{failures: int, first_failed_at: int|null, paused: bool, last_batch: string|null, batch_size: int, event_uuid: string|null, last_refused: string|null, ablehnungen: array<int, mixed>}
	 */
	public static function state(): array {
		$state = get_option( self::OPTION_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		return array(
			'failures'        => (int) ( $state['failures'] ?? 0 ),
			'first_failed_at' => isset( $state['first_failed_at'] ) ? (int) $state['first_failed_at'] : null,
			'paused'          => (bool) ( $state['paused'] ?? false ),
			'last_batch'      => isset( $state['last_batch'] ) ? (string) $state['last_batch'] : null,
			'batch_size'      => (int) ( $state['batch_size'] ?? QueuePolicy::BATCH_SIZE ),
			// Befund C6-15: the idempotency key of the batch in flight. It
			// survives a retry of the SAME batch and only that.
			'event_uuid'      => isset( $state['event_uuid'] ) ? (string) $state['event_uuid'] : null,
			// LGP-0226-009: der Stapel, den der Dienst zuletzt als Nutzlast abgelehnt hat - gesetzt NUR von einer
			// Ablehnung, nicht von jedem Lauf wie `last_batch`.
			'last_refused'    => isset( $state['last_refused'] ) ? (string) $state['last_refused'] : null,
			// LGP-0226-004: die Serie, aus der die Bremse liest (`QueuePolicy::systematisch()`).
			'ablehnungen'     => isset( $state['ablehnungen'] ) && is_array( $state['ablehnungen'] ) ? array_values( $state['ablehnungen'] ) : array(),
		);
	}

	/**
	 * Persist the failure state.
	 *
	 * @param array<string, mixed> $state New state.
	 */
	private static function store_state( array $state ): void {
		update_option( self::OPTION_STATE, $state, false );
	}

	/**
	 * Persist the pending period cursors.
	 *
	 * @param array<int, array{period: string, offset: int, total: int}> $pending Cursors.
	 */
	private static function store_pending( array $pending ): void {
		if ( array() === $pending ) {
			delete_option( self::OPTION_PENDING );
			return;
		}
		update_option( self::OPTION_PENDING, array_values( $pending ), false );
	}

	/**
	 * Die Grabsteine schreiben - in der neuen Form; die alte Parkliste ist damit übernommen.
	 *
	 * @param array<int, int> $tombstones Kennungen.
	 */
	private static function store_tombstones( array $tombstones ): void {
		delete_option( self::OPTION_BLOCKED_TOMBSTONES );
		if ( array() === $tombstones ) {
			delete_option( self::OPTION_TOMBSTONES );
			delete_option( self::OPTION_GRABSTEIN_MARKEN );
			return;
		}
		update_option( self::OPTION_TOMBSTONES, array_values( array_map( 'intval', $tombstones ) ), false );
	}

	/**
	 * Persist the parked orders.
	 *
	 * @param array<int, array{id: int, code: int, error: string|null, at: int}> $blocked Parked orders.
	 */
	private static function store_blocked( array $blocked ): void {
		update_option( self::OPTION_BLOCKED, array_values( $blocked ), false );
	}

	/**
	 * Die Leitung ist wieder frei (`Leitung::FREI`): Liegt Arbeit, läuft die Warteschlange in fünf Sekunden statt nach
	 * der Stunde, die sie im Haltezustand gewartet hätte.
	 */
	public static function nach_freigabe(): void {
		if ( self::has_work() ) {
			self::schedule( 5 );
		}
	}

	/**
	 * Neue Arbeit zieht den nächsten Lauf nur vor, wenn die Leitung frei ist (LGP-0226-027).
	 *
	 * Bis zum 12.10.2026 holte jede neue Bestellung den Lauf auf dreißig Sekunden heran - auch nach drei Fehlschlägen,
	 * wenn die Leiter ihn bewusst sechs Stunden weggelegt hatte, und auch an ein gesperrtes Konto. Ein Shop mit Verkehr
	 * hämmerte damit genau dann an die Tür, wenn sie zu war. Jetzt plant neue Arbeit nur dort, wo nichts geplant ist, und
	 * dann im Takt des Zustands.
	 *
	 * @param int $delay Sekunden ab jetzt bei freier Leitung.
	 */
	private static function nach_neuer_arbeit( int $delay ): void {
		$failures = self::state()['failures'];
		$frei     = Leitung::darf_senden( 'push' );
		if ( 0 === $failures && $frei ) {
			self::schedule( $delay );
			return;
		}
		if ( false !== wp_next_scheduled( self::CRON_HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + ( $frei ? QueuePolicy::retry_delay( max( 1, $failures ) ) : Leitung::PROBE_ABSTAND_S ), self::CRON_HOOK );
	}

	/**
	 * Schedule the drain once, no earlier event pending.
	 *
	 * @param int $delay Seconds from now.
	 */
	private static function schedule_ersetzen( int $delay ): void {
		// Durchsicht 5.9, Punkt 6: Seit ein Lauf mehrere Stapel sendet, kann ein früherer, erfolgreicher Stapel schon einen
		// Lauf in fünf Sekunden geplant haben - „der früheste Termin gewinnt“ hätte dann die Wartezeit nach einem Fehler
		// oder in einem Haltezustand übersprungen. Eine lange Wartezeit ersetzt deshalb den Termin.
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_schedule_single_event( time() + $delay, self::CRON_HOOK );
	}

	/**
	 * Den nächsten Lauf planen - der früheste Termin gewinnt.
	 *
	 * @param int $delay Sekunden ab jetzt.
	 */
	private static function schedule( int $delay ): void {
		// C9a-8: der frueheste Termin gewinnt. Vorher fragte diese Stelle
		// nur, OB etwas ansteht - nach drei Fehlschlaegen lag das sechs
		// Stunden entfernt, und jedes neue Speichern wurde verworfen.
		QueuePolicy::schedule_soonest( self::CRON_HOOK, $delay );
	}
}
