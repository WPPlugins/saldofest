<?php
/**
 * Daily checksum delta and initial sync (Blaupause 4.2 Nr. 2, 4.5).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * The saldofest_daily_sync worker: pushes month checksums (route 5); mismatching
 * months are re-enqueued completely (upserts, idempotent). Opening the
 * "Abgleich" tab (`AbgleichTab::render` -> `schedule_catchup_after_output`)
 * triggers a catch-up run when the last run is older than 26 h (WP-Cron
 * unreliability compensation) - no other admin page does (LGP-0225-023).
 */
final class DailySync {

	public const CRON_HOOK = 'saldofest_daily_sync';

	/** Der Nachlauf einer Seite ohne PHP-FPM, als Einzelereignis (Paket 2, Schritt 5.9; LGP-5153-001). */
	public const NACHLAUF_HOOK = 'saldofest_nachlauf';

	/**
	 * Timestamp of the last ATTEMPT (Befund A7-11). Separate from the
	 * timestamp of the last success, because the two answer different
	 * questions: "is the shop reconciled?" and "have we just asked?".
	 */
	private const OPTION_ATTEMPT = 'saldofest_last_sync_attempt';

	/**
	 * How long a failed attempt suppresses the next one.
	 */
	private const RETRY_FLOOR = HOUR_IN_SECONDS;
	private const OPTION_LAST = 'saldofest_last_daily_sync';

	/**
	 * Periods the service asked us to keep comparing (Befund C2-02).
	 *
	 * They live outside the four-month window and stay here until the
	 * service stops naming them - which happens the moment the two sides
	 * agree again.
	 */
	private const OPTION_EXTRA = 'saldofest_sync_extra_periods';
	/**
	 * Monate, die das PLUGIN selbst prüfen lassen will (Paket 2, Schritt 5.8a): Eine Löschung oder Bestellung passte
	 * nicht mehr in ihre Liste. Sie stehen hier, bis Route 5 sagt, dass beide Seiten übereinstimmen - die Liste des
	 * Dienstes (`OPTION_EXTRA`) wird mit jeder Antwort ersetzt und taugt dafür nicht.
	 */
	private const OPTION_NACHPRUEFEN = 'saldofest_sync_nachpruefen';
	/** Was der letzte Abgleich gefunden hat - für die Rückmeldung auf „Jetzt abgleichen“ (LGP-5153-010). */
	public const OPTION_ERGEBNIS = 'saldofest_letzter_abgleich';
	/** Eine Periode: JJJJ-MM mit einem Monat 01 bis 12 - dieselbe Regel wie im Dienst (LGP-0256-007). */
	private const PERIODE       = '/^\d{4}-(0[1-9]|1[0-2])$/';
	private const CATCHUP_AFTER = 93600; // 26 h.

	/**
	 * Months covered: the last 3 full calendar months plus the current one
	 * (Berlin) - the initial-sync window of 4.5 - and the months the service
	 * still disagrees on or asked to recheck (C2-02, `extra_periods()`,
	 * `nachzupruefen()`), so the window is four months or more (LGP-0431-012).
	 *
	 * @param \DateTimeImmutable|null $now Clock override for tests.
	 * @return array<int, string>
	 */
	public static function window( ?\DateTimeImmutable $now = null ): array {
		$berlin  = new \DateTimeZone( 'Europe/Berlin' );
		$current = ( $now ?? new \DateTimeImmutable( 'now' ) )->setTimezone( $berlin );
		$first   = new \DateTimeImmutable( $current->format( 'Y-m-01' ), $berlin );
		$months  = array();
		for ( $i = 3; $i >= 0; $i-- ) {
			$months[] = $first->modify( "-{$i} months" )->format( 'Y-m' );
		}
		// Befund C2-02: plus die Monate, ueber die der Dienst noch uneins
		// ist. Ohne sie laesst sich ueber einen aelteren Monat, dessen
		// Grundlage sich geaendert hat, nie wieder sprechen - das Plugin
		// fragt nicht, also erfaehrt der Dienst nichts, also bleibt R11
		// dauerhaft rot, waehrend sein Text sagt, die Uebertragung hole
		// das von selbst nach.
		foreach ( array_merge( self::extra_periods(), self::nachzupruefen() ) as $period ) {
			if ( ! in_array( $period, $months, true ) ) {
				$months[] = $period;
			}
		}
		sort( $months );
		return $months;
	}

	/**
	 * The periods carried over from the last answer of route 5 (C2-02).
	 *
	 * @return array<int, string>
	 */
	public static function extra_periods(): array {
		$stored = get_option( self::OPTION_EXTRA, array() );
		$out    = array();
		foreach ( is_array( $stored ) ? $stored : array() as $period ) {
			if ( is_string( $period ) && 1 === preg_match( self::PERIODE, $period ) ) {
				$out[] = $period;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Remember what the service named, bounded (Befund C2-02).
	 *
	 * The list is the service's, not ours: what it stops naming is
	 * settled, and what it names is compared again next time. The cap is
	 * the same twenty-four the service applies, so a shop that has been
	 * broken for years cannot grow this option without end.
	 *
	 * @param array<int, string> $periods Periods from the answer.
	 */
	private static function store_extra_periods( array $periods ): void {
		$clean = array();
		foreach ( $periods as $period ) {
			if ( is_string( $period ) && 1 === preg_match( self::PERIODE, $period ) ) {
				$clean[] = $period;
			}
		}
		$clean = array_values( array_unique( $clean ) );
		rsort( $clean );
		update_option( self::OPTION_EXTRA, array_slice( $clean, 0, 24 ), false );
	}

	/**
	 * Monate zur Prüfung vormerken, die das Plugin selbst prüfen lassen will (Paket 2, Schritt 5.8a): Eine Löschung
	 * oder eine Bestellung fand keinen Platz mehr in ihrer Liste. Verloren geht sie damit nicht - der Monat wird
	 * verglichen, bis beide Seiten übereinstimmen, und was fehlt, wird nachgereicht.
	 *
	 * @param array<int, string> $periods Monate (JJJJ-MM).
	 */
	public static function nachpruefen( array $periods ): void {
		$alle = array_merge( self::nachzupruefen(), $periods );
		$gut  = array();
		foreach ( $alle as $period ) {
			if ( is_string( $period ) && 1 === preg_match( self::PERIODE, $period ) ) {
				$gut[ $period ] = $period;
			}
		}
		$gut = array_values( $gut );
		rsort( $gut );
		update_option( self::OPTION_NACHPRUEFEN, array_slice( $gut, 0, 24 ), false );
	}

	/**
	 * Die Monate, die das Plugin selbst prüfen lassen will.
	 *
	 * @return array<int, string>
	 */
	public static function nachzupruefen(): array {
		$roh = get_option( self::OPTION_NACHPRUEFEN, array() );
		$out = array();
		foreach ( is_array( $roh ) ? $roh : array() as $period ) {
			if ( is_string( $period ) && 1 === preg_match( self::PERIODE, $period ) ) {
				$out[] = $period;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Beim Verbinden mit einer ANDEREN Site: Die Nachholmonate der alten gehören nicht in das neue Konto (LGP-0225-015).
	 * Bis zum 12.10.2026 blieben sie nach „Verbindung trennen“ stehen, und das nächste Verbinden - auch mit einem
	 * anderen Saldofest-Konto - übertrug ihre Bestellungen mit.
	 */
	public static function vergiss_nachholmonate(): void {
		delete_option( self::OPTION_EXTRA );
		delete_option( self::OPTION_NACHPRUEFEN );
	}

	/**
	 * Ein Lauf ist schon unterwegs (LGP-0227-003): Bis zum 12.10.2026 startete jeder weitere Klick auf „Jetzt
	 * abgleichen“ während der (auf großen Shops langen) Rechnung einen zweiten vollen Lauf daneben.
	 */
	public const RESULT_LAEUFT = 'laeuft';

	/** Nothing ran: this shop is not connected. */
	public const RESULT_NOT_CONNECTED = 'not_connected';
	/**
	 * Enrolled, not severed - and the stored token cannot be read (F-P18,
	 * Befund A10-02). Distinct from `not_connected`, because the answer on
	 * the screen is a different one: reconnect, and nothing is lost.
	 */
	public const RESULT_KEY_UNREADABLE = 'key_unreadable';
	/** The service answered, and the delta is settled. */
	public const RESULT_OK = 'ok';
	/** The service did not answer, or not usefully. */
	public const RESULT_FAILED = 'failed';
	/**
	 * Nichts lief, weil die Leitung hält - ein Zustand, den ein Mensch beenden muss, und die Probe hat ihn bestätigt
	 * (Zustandsliste §4.20). Dann rechnet der Abgleich keine vier Monate Prüfsummen für eine Absage.
	 */
	public const RESULT_HELD = 'held';

	/**
	 * Der Haken selbst (Befund P-8-014).
	 *
	 * `do_action()` verwirft den Rueckgabewert eines Rueckrufs. `run()`
	 * antwortet seit Befund 6-4 mit einem der RESULT_*-Werte, weil der Knopf
	 * „Jetzt abgleichen“ ihn braucht; der Cron-Weg braucht ihn nicht, und ein
	 * Haken, der trotzdem etwas zurueckgibt, verspricht eine Auswertung, die
	 * es nicht gibt. Jeder Fehlschlag steht bereits im Protokoll - `run()`
	 * und `note_failure()` schreiben ihn dort mit seinem Grund hin.
	 */
	public static function on_cron(): void {
		self::run();
	}

	/**
	 * Run the checksum delta (cron worker).
	 *
	 * Befund 6-4: this answered `void`, so „Jetzt abgleichen" reported
	 * success on every path - including the one where nothing ran at all and
	 * the one where the service answered 500. A button that says the same
	 * thing whatever happened says nothing.
	 *
	 * @return string One of the RESULT_* constants.
	 */
	public static function run(): string {
		// Befund A10-02: der Lauf SENDET, also bleibt `connected()` richtig -
		// aber der Ausstieg bekommt seinen Namen, statt als "nicht verbunden"
		// zu erscheinen, was er nicht ist (F-P18).
		if ( Connection::token_unreadable() ) {
			Connection::note_token_unreadable();
			return self::RESULT_KEY_UNREADABLE;
		}
		if ( ! Connection::connected() ) {
			return self::RESULT_NOT_CONNECTED;
		}
		// LGP-0227-024 (Zustandsliste §4.20): In einem Haltezustand erst die Probe ohne Rumpf. Bis zum 12.10.2026 rechnete
		// der Lauf die Prüfsummen von vier Monaten, bevor die Absage kam - an einem gesperrten Konto jeden Tag.
		if ( ! Leitung::darf_senden( 'pruefsummen' ) ) {
			Leitung::probe();
			if ( ! Leitung::darf_senden( 'pruefsummen' ) ) {
				return self::RESULT_HELD;
			}
		}
		// Befund A7-11: the 26 h clock used to be reset HERE, before the
		// request. A failed run therefore bought itself another day of
		// silence: the catch-up saw a fresh timestamp and did nothing,
		// while nothing had been reconciled. The clock the catch-up reads
		// is the last SUCCESS; the attempt gets its own stamp, so a
		// service that is down is not asked on every page view either.
		// LGP-0227-003: ein Lauf zur Zeit - der Tageslauf und „Jetzt abgleichen“ teilen den Riegel.
		if ( ! self::riegel( true ) ) {
			return self::RESULT_LAEUFT;
		}
		try {
			return self::abgleichen();
		} catch ( \Throwable $e ) {
			// Paket 2, Schritt 5.9 (LGP-0431-011): Ein Gesamtbetrag, der sich nicht lesen lässt, brach den Lauf bis zum
			// 13.10.2026 mit einer Ausnahme ab - im Zeitplan still, auf „Jetzt abgleichen“ nur mit dem allgemeinen F-P17. Jetzt
			// steht der Grund im Ereignisprotokoll, und der Lauf endet als gescheitert.
			Log::error( 'sync_delta', 'The daily reconciliation stopped at a value it could not read.', array( 'grund' => substr( get_class( $e ) . ': ' . $e->getMessage(), 0, 300 ) ) );
			return self::RESULT_FAILED;
		} finally {
			self::riegel( false );
		}
	}

	/**
	 * Der Riegel des Tagesabgleichs - nehmen ohne zu warten, oder freigeben (LGP-0227-003). Über die Schreibverbindung
	 * (LGP-2386-001).
	 *
	 * @param bool $nehmen Nehmen (true) oder freigeben (false).
	 */
	private static function riegel( bool $nehmen ): bool {
		global $wpdb;
		\Saldofest\Riegel::zum_schreiber();
		// Paket 3 ([821], LGP-5055-013, LGP-5154-005): mit der Datenbank im Namen, und auch die Antwort der SQLite-Nachbildung.
		$name = \Saldofest\Riegel::name( 'saldofest_abgleich_' );
		if ( $nehmen ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, not a query result.
			return \Saldofest\Riegel::genommen( $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		return true;
	}

	/**
	 * Der eigentliche Abgleich, unter dem Riegel.
	 *
	 * @return string One of the RESULT_* constants.
	 */
	private static function abgleichen(): string {
		update_option( self::OPTION_ATTEMPT, time(), false );
		$months = array();
		foreach ( self::window() as $period ) {
			$months[] = OrderPush::checksum( $period );
		}
		$result = Client::send( 'POST', '/v1/orders/checksums', WireChecksums::payload( $months ) );
		// Ein gelungener signierter Aufruf ist der Gegenbeweis jedes Zustands, der ohne Neuverbinden endet - genauso wie
		// im Push (Befund A10-08). Das Urteil ist dasselbe wie dort (`Leitung::antwort()`).
		$urteil = Leitung::antwort( $result, 'pruefsummen' );
		if ( Leitung::ART_OK !== $urteil['art'] || ! is_array( $result['body'] ) ) {
			return self::note_failure( $result, $urteil );
		}
		update_option( self::OPTION_LAST, time(), false );
		// Befund C2-02: was der Dienst nennt, wird beim naechsten Lauf
		// mitverglichen - und was er nicht mehr nennt, ist erledigt.
		self::store_extra_periods( WireChecksums::needing_check( $result['body'] ) );
		$mismatched = WireChecksums::mismatched( $result['body'] );
		update_option(
			self::OPTION_ERGEBNIS,
			array(
				'monate'       => count( $mismatched ),
				'nachgereicht' => 0,
				'fehlt'        => 0,
			),
			false
		);
		// Paket 2, Schritt 5.8a: Ein selbst vorgemerkter Monat ist erledigt, sobald der Dienst ihn weder abweichend noch
		// nachzuprüfen nennt.
		$offen = array_merge( $mismatched, WireChecksums::needing_check( $result['body'] ) );
		update_option( self::OPTION_NACHPRUEFEN, array_values( array_intersect( self::nachzupruefen(), $offen ) ), false );
		if ( array() === $mismatched ) {
			return self::RESULT_OK;
		}
		// Paket 2, Schritt 5.8a: Ein abweichender Monat bleibt vorgemerkt, bis Route 5 übereinstimmt - der Dienst nennt
		// einen gefragten Monat nicht mehr unter `periods_needing_check` (LGP-0225-005).
		self::nachpruefen( $mismatched );
		// Paket 2, Schritt 5.8a (E12, LGP-5153-010, LGP-5154-007): gezielt zurückfragen statt den ganzen Monat neu zu
		// senden - die Rückfrage nennt, was fehlt, älter ist oder anders summiert, und erst der Shop sagt, was es nicht
		// mehr gibt. Nur wenn ein Filter den Betrag beim Lesen ändert, gilt der Zeilenstrom nicht; dann der alte Weg.
		if ( Monatsstrom::gilt() ) {
			$summe = array(
				'monate'       => count( $mismatched ),
				'nachgereicht' => 0,
				'fehlt'        => 0,
			);
			foreach ( $mismatched as $period ) {
				$ergebnis = Rueckfrage::monat( (string) $period );
				if ( null === $ergebnis ) {
					update_option( self::OPTION_ERGEBNIS, $summe, false );
					return self::RESULT_FAILED;
				}
				$summe['nachgereicht'] += $ergebnis['nachgereicht'];
				$summe['fehlt']        += $ergebnis['fehlt'];
			}
			update_option( self::OPTION_ERGEBNIS, $summe, false );
			Log::info( 'sync_delta', 'Asked back about mismatching months.', array_merge( array( 'months' => $mismatched ), $summe ) );
			return self::RESULT_OK;
		}
		// Befund A7-6/6-5: this used to collect every id of every mismatching
		// month and hand the lot to a queue that stops accepting at 500 - and
		// it logged the number BEFORE the cap, so the log said 3.000 while
		// 500 travelled. A month with more orders than the cap could never be
		// healed, no matter how many days ran. Periods are handed over as
		// cursors now; the queue works through them and forgets nothing.
		foreach ( $mismatched as $period ) {
			PushQueue::enqueue_period( (string) $period );
		}
		Log::info( 'sync_delta', 'Re-pushing mismatching months.', array( 'months' => $mismatched ) );
		return self::RESULT_OK;
	}

	/**
	 * What a refused checksum run means — the same question the push asks
	 * (Befund A10-08), and since the 12.10.2026 the same verdict
	 * (`Leitung::antwort()`): one judgement for every path.
	 *
	 * Route 5 answered every failure with one log line a day and left the
	 * screen looking normal. A `426` never set `outdated()`, because only the
	 * push called `mark_outdated()`, so a quiet shop - one that pushes rarely
	 * and reconciles daily - never learned that its version was too old. The
	 * same held for a locked account and for a refused signature. A refused
	 * checksum body is systematic by nature: it always has the same shape
	 * (Zustandsliste V3).
	 *
	 * Public because it is a NAMED DECISION, not an implementation detail:
	 * a decision that lives inside a private branch cannot be taken back by
	 * hand and measured (dieselbe Lehre wie [510] und [513]).
	 *
	 * @param array<string, mixed>      $result The answer.
	 * @param array<string, mixed>|null $urteil The verdict, when the caller has already judged the answer.
	 * @return string One of the RESULT_* constants.
	 */
	public static function note_failure( array $result, ?array $urteil = null ): string {
		$urteil = null === $urteil ? Leitung::antwort( $result, 'pruefsummen' ) : $urteil;
		if ( Leitung::ART_LEITER === $urteil['art'] ) {
			// Die Zustände protokolliert die Leitung; hier bleibt die Störung, die der nächste Lauf heilt.
			Log::warn(
				'sync_delta',
				'Checksum sync failed; next daily run heals.',
				array(
					'http' => (int) ( $result['code'] ?? 0 ),
					'code' => $urteil['code'],
				)
			);
		}
		return self::RESULT_FAILED;
	}

	/**
	 * Initial sync after connect: the full window, month by month.
	 */
	public static function initial_sync(): void {
		$total = 0;
		foreach ( self::window() as $period ) {
			PushQueue::enqueue_period( $period );
			$total += OrderPush::count_of_period( $period );
		}
		Log::info(
			'sync_initial',
			'Initial sync queued orders.',
			array(
				'total'  => $total,
				'months' => count( self::window() ),
			)
		);
		update_option( self::OPTION_LAST, time(), false );
		// LGP-6011-033, Schritt 6.2 (DECISIONS [774]): Der Dienst bucht aus dem Monatsstand. Den des zuletzt
		// abgeschlossenen Monats rechnet der Shop jetzt sofort, nicht erst im Nachtbau - wer am ersten Tag verbindet und
		// abschliesst, wartet sonst bis zum naechsten Morgen. Ist der Lauf fertig, laedt `Antrieb::weiter()` ihn hoch.
		$vormonat = \Saldofest\Export\ExportService::selectable_months()[0] ?? null;
		if ( null !== $vormonat ) {
			\Saldofest\Monatsstand\Antrieb::einplanen( $vormonat, 0 );
		}
	}

	/**
	 * Nach dem Neuverbinden DERSELBEN Site (Paket 2, Schritt 5.8a; E12, Gegenlesung 5.8 B6): kein Neuversand von vier
	 * ganzen Monaten, sondern ein Abgleich in einer Minute - der Dienst nennt jeden Monat mit Indexzeilen zur Prüfung, und
	 * die Rückfrage findet genau, was sich in der Zwischenzeit geändert hat.
	 */
	public static function bald(): void {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
	}

	/**
	 * Ensure the daily recurrence exists.
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Remove the recurrence (disconnect).
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Admin-page catch-up: run when the last run is older than 26 h.
	 */
	public static function maybe_catchup(): void {
		if ( ! self::catchup_due() ) {
			return;
		}
		self::run();
	}

	/**
	 * Whether a catch-up run is due: the last SUCCESS is older than 26 h
	 * and the last ATTEMPT is not within the retry floor.
	 *
	 * The second half is the price of the first (Befund A7-11). Once the
	 * clock only moves on success, an unreachable service would otherwise
	 * be asked again on every single page view - fifteen seconds each.
	 */
	public static function catchup_due(): bool {
		// Und nicht in einem Haltezustand (G5): Den beendet die Probe, nicht ein Abgleich.
		if ( ! Connection::connected() || ! Leitung::darf_senden( 'pruefsummen' ) ) {
			return false;
		}
		$last = (int) get_option( self::OPTION_LAST, 0 );
		if ( time() - $last <= self::CATCHUP_AFTER ) {
			return false;
		}
		$attempt = (int) get_option( self::OPTION_ATTEMPT, 0 );
		return time() - $attempt > self::RETRY_FLOOR;
	}

	/**
	 * Run the catch-up AFTER the page has been sent (Befund 6-11).
	 *
	 * It used to run inside `AbgleichTab::render()`, in front of the
	 * screen: a full checksum scan of four months plus one signed request,
	 * with the merchant looking at a blank page. On `shutdown` the same
	 * work happens in the same request and costs the merchant nothing -
	 * this is what WordPress core does with its own deferred work.
	 */
	public static function schedule_catchup_after_output(): void {
		// Befund A10-02: Der unlesbare Schluessel bekommt seine EINE Logzeile
		// hier - nach der Ausgabe, nicht davor. Befund 6-11 verbietet jeden
		// Zustandsschreiber vor dem Bildschirm, und ein Shop mit totem
		// WP-Cron wuerde den Zustand sonst nirgends protokollieren.
		$unreadable = Connection::token_unreadable();
		// Befund A10-07: Den Stillstand des Zeitplans meldet seit Schritt 5.9 `Zeitplan::beobachten()` nach der Ausgabe
		// jeder unserer Seiten - nicht nur dieser.
		// G5 (Paket 2, Schritt 5.2): Hält die Leitung, probt sie nach der Ausgabe dieser Seite - höchstens einmal je
		// Stunde. Wer gerade den Tarif gewählt oder die Uhr gestellt hat und nachsieht, wartet damit nicht auf den Zeitplan.
		$probe = Leitung::probe_faellig();
		if ( ! $unreadable && ! $probe && ! self::catchup_due() ) {
			return;
		}
		add_action(
			'shutdown',
			static function () use ( $unreadable, $probe ): void {
				self::nach_der_ausgabe( $unreadable, $probe );
			},
			100
		);
	}

	/**
	 * Was nach der Ausgabe geschieht (Befund 6-11) - und ohne PHP-FPM nicht mehr in derselben Anfrage (Paket 2,
	 * Schritt 5.9; LGP-5153-001).
	 *
	 * „After the page has been sent“ stimmte nur unter PHP-FPM: Unter Apache mit mod_php und jedem Server ohne
	 * `fastcgi_finish_request()` blieb die Antwort offen, bis Prüfsummen und signierter Aufruf fertig waren - gemessen
	 * 2,6 Sekunden mehr bis `load`, bis zu 15 bei einem langsamen Dienst. Lokal und schnell bleibt hier; die Netzarbeit
	 * geht dort an WP-Cron (`saldofest_nachlauf`). Steht WP-Cron, sagt es der Zeitplan.
	 *
	 * @param bool $unreadable Ob der Schlüssel sich nicht lesen lässt.
	 * @param bool $probe      Ob eine Probe fällig ist.
	 */
	public static function nach_der_ausgabe( bool $unreadable, bool $probe ): void {
		if ( $unreadable ) {
			Connection::note_token_unreadable();
			return;
		}
		if ( ! self::antwort_beenden() ) {
			self::nachlauf_planen();
			return;
		}
		if ( $probe ) {
			Leitung::probe();
		}
		self::maybe_catchup();
	}

	/**
	 * Die Antwort an den Browser beenden, bevor Netzarbeit beginnt - oder sagen, dass es nicht geht.
	 */
	public static function antwort_beenden(): bool {
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
			return true;
		}
		if ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
			return true;
		}
		return false;
	}

	/**
	 * Probe und Nachhol-Abgleich an WP-Cron geben - einmal, und gleich angestoßen.
	 */
	public static function nachlauf_planen(): void {
		if ( false === wp_next_scheduled( self::NACHLAUF_HOOK ) ) {
			wp_schedule_single_event( time(), self::NACHLAUF_HOOK );
		}
		// Durchsicht 5.9, Punkt 7: `spawn_cron()` fragt `DISABLE_WP_CRON` nicht - wer ihn abgeschaltet hat, will keinen
		// Anstoß aus einer Seite.
		if ( function_exists( 'spawn_cron' ) && ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			spawn_cron();
		}
	}

	/**
	 * Der Nachlauf in WP-Cron: die Probe, wenn sie fällig ist, und der Nachhol-Abgleich.
	 */
	public static function nachlauf(): void {
		if ( Connection::token_unreadable() ) {
			return;
		}
		if ( Leitung::probe_faellig() ) {
			Leitung::probe();
		}
		self::maybe_catchup();
	}
}
