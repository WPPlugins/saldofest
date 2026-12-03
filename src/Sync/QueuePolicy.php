<?php
/**
 * Pure queue policy of the order push (Blaupause 4.5, F-P04/F-P05/F-P10).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Deterministic rules, testable without WordPress: FIFO with a 500-entry
 * cap, batches of at most 50, retry backoff 15 min / 1 h / 6 h, the 24-hour
 * threshold for the single dismissible F-P04 notice, and the classification
 * that tells a passing failure from one that repetition cannot fix.
 */
final class QueuePolicy {

	public const MAX_ENTRIES    = 500;
	public const MAX_BLOCKED    = 500;
	public const BATCH_SIZE     = 50;
	public const NOTICE_AFTER_S = 86400;
	private const BACKOFF_S     = array( 900, 3600, 21600 );

	/**
	 * So viele gelöschte Bestellungen merkt sich das Plugin höchstens (Paket 2, Schritt 5.8a). Eine Kennung ist eine
	 * Zahl - der Deckel schützt die Option, nicht den Speicher. Was darüber hinausgeht, merkt sich seinen Monat zur
	 * Rückfrage (Route 5b): Verloren geht nichts.
	 */
	public const MAX_GRABSTEINE = 5000;

	/** So viele Löschungen trägt eine Übertragung (Dienst: `GELOESCHT_HOECHSTENS`). */
	public const GRABSTEINE_JE_STAPEL = 200;

	/**
	 * Wie viele verschiedene Bestellungen hintereinander mit demselben Code abgelehnt sein müssen, bis die Bremse hält
	 * (Zustandsliste §4.17, Entscheidung §5.8).
	 */
	public const BREMSE = 3;

	/**
	 * The three envelope codes of a service that has STOPPED this shop (F-S16, Befund A10-01): locked account, paused
	 * site, ended plan. Seit dem 12.10.2026 urteilt `Leitung::urteil()` darüber (K1-K4); die Liste hält die Schalter
	 * der Oberflächen-Batterie gegen die Codes, die das Urteil kennt (`saas/tests/plugin-zustandsmatrix.test.ts`).
	 *
	 * @var array<int, string>
	 */
	public const STOP_CODES = array( 'account_locked', 'site_paused', 'plan_required' );

	/**
	 * Append many ids and SAY which ones did not fit. Ids the service has already refused permanently stay out until
	 * the merchant releases them; without that the daily delta would re-enqueue the same rejected batch every single
	 * day and never get anywhere (Befund K-1).
	 *
	 * LGP-0226-008: Hier stand bis zum 12.10.2026 noch `enqueue()`, der dünne Mantel, der `rejected` wegwarf - ohne
	 * Aufrufer im Produkt, nur von einer Probe gehalten, die genau das stille Wegwerfen festschrieb.
	 *
	 * Befund A7-6/6-5: the old enqueue() returned the unchanged queue when the
	 * cap was reached, and it returned exactly the same thing when the id was
	 * already there. The caller could not tell "nothing to do" from "dropped
	 * on the floor", so an initial sync of a grown shop lost the majority of
	 * its history without a line in the log - while the screen promised that
	 * nothing gets lost. Rejection is now a fact the caller receives.
	 *
	 * @param array<int, int> $queue     Current queue.
	 * @param array<int, int> $order_ids Ids to append, in order.
	 * @param array<int, int> $blocked   Ids parked after a permanent refusal.
	 * @return array{queue: array<int, int>, accepted: array<int, int>, rejected: array<int, int>}
	 */
	public static function enqueue_all( array $queue, array $order_ids, array $blocked = array() ): array {
		$present = array();
		foreach ( $queue as $known ) {
			$present[ (int) $known ] = true;
		}
		$parked = array();
		foreach ( $blocked as $known ) {
			$parked[ (int) $known ] = true;
		}
		$accepted = array();
		$rejected = array();
		foreach ( $order_ids as $order_id ) {
			$order_id = (int) $order_id;
			if ( isset( $present[ $order_id ] ) || isset( $parked[ $order_id ] ) ) {
				continue;
			}
			if ( count( $queue ) >= self::MAX_ENTRIES ) {
				$rejected[] = $order_id;
				continue;
			}
			$queue[]              = $order_id;
			$present[ $order_id ] = true;
			$accepted[]           = $order_id;
		}
		return array(
			'queue'    => array_values( $queue ),
			'accepted' => $accepted,
			'rejected' => $rejected,
		);
	}

	/**
	 * Where a period cursor stands after one refill, and whether the period is
	 * finished (Befund A7-6/6-5).
	 *
	 * The rule that matters is the second line: the cursor moves past what was
	 * TAKEN, never past what was refused. Advancing over a rejected id would
	 * be the 500-cap loss all over again, one layer deeper - and that loss was
	 * silent for exactly as long as nobody had written the rule down.
	 *
	 * @param int $offset    Cursor before the refill.
	 * @param int $requested How many ids there was room for.
	 * @param int $returned  How many the period still had.
	 * @param int $rejected  How many of those the queue would not take.
	 * @return array{offset: int, done: bool}
	 */
	public static function advance_cursor( int $offset, int $requested, int $returned, int $rejected ): array {
		$consumed = max( 0, $returned - $rejected );
		return array(
			'offset' => $offset + $consumed,
			// Fewer ids than there was room for AND nothing refused: there is
			// nothing left behind this cursor.
			'done'   => $returned < $requested && 0 === $rejected,
		);
	}

	/**
	 * How large the next batch should be after the service refused this one
	 * outright.
	 *
	 * Befund A7-2 showed what parking a whole batch costs: one order without a
	 * payment gateway made the service reject all fifty it travelled with, and
	 * all fifty were then reported to the merchant as unsendable. Halving
	 * isolates the payload that is actually at fault in about six rounds, and
	 * every order in front of it goes through in the meantime.
	 *
	 * @param int $current Size of the batch that was refused.
	 */
	public static function narrow( int $current ): int {
		return max( 1, intdiv( max( 1, $current ), 2 ) );
	}

	/**
	 * The payload the service named, or null.
	 *
	 * Befund R3-01: since 4.6 a refused bulk request carries
	 * `details.order_index` - the position of the payload that broke it.
	 * With it the queue parks one order instead of halving its way to the
	 * same answer while forty-nine others wait behind it. The value comes
	 * from outside, so it is treated as such: digits only, and inside the
	 * batch that was actually sent.
	 *
	 * @param string|null $named Raw value of details.order_index.
	 * @param int         $count Number of payloads in the refused batch.
	 */
	public static function named_index( ?string $named, int $count ): ?int {
		if ( null === $named || '' === $named || ! ctype_digit( $named ) ) {
			return null;
		}
		$index = (int) $named;
		return $index < $count ? $index : null;
	}

	/**
	 * How one batch is made up (Blaupause 4.5, Befund A7-2): at most as many
	 * orders as the batch size allows right now - and that size shrinks while
	 * the service refuses something in the batch, never below one and never
	 * above fifty. Seit Paket 2, Schritt 5.8a reisen Löschungen in eigenen
	 * Übertragungen (`geloescht`), nicht mehr als Schnappschüsse in diesem Stapel.
	 *
	 * P-10-033: Here stood `take_batch()` with a fixed fifty, and its probe
	 * held it fast - while `PushQueue` computed the real batch itself, with
	 * the shrinking and the tombstones the probe never saw. The push asks
	 * here now, so the probe reads what the push does.
	 *
	 * @param array<int, int> $queue      Waiting order ids, in order.
	 * @param int             $batch_size The batch size from the push state.
	 * @return array{batch: array<int, int>, rest: array<int, int>}
	 */
	public static function split_batch( array $queue, int $batch_size ): array {
		$limit = max( 1, min( self::BATCH_SIZE, $batch_size ) );
		return array(
			'batch' => array_slice( $queue, 0, $limit ),
			'rest'  => array_slice( $queue, $limit ),
		);
	}

	/**
	 * Jedes Einreihen zählt - auch das einer Kennung, die schon in der Warteschlange steht (LGP-0226-001).
	 *
	 * Bis zum 12.10.2026 prallte das erneute Einreihen einer Bestellung, die gerade unterwegs war, an ihrer schon
	 * eingereihten Kennung ab, und die 200 entfernte sie danach: Der Dienst behielt den Stand von vor der Änderung. Der
	 * Zähler macht die Änderung sichtbar - `verbraucht()` entfernt nur, was seit dem Lesen gleich blieb.
	 *
	 * @param array<int, int> $zaehler Kennung => Zähler.
	 * @param array<int, int> $ids     Kennungen, die jetzt in der Warteschlange stehen (aufgenommen oder schon da).
	 * @return array<int, int>
	 */
	public static function zaehle( array $zaehler, array $ids ): array {
		foreach ( $ids as $id ) {
			$id             = (int) $id;
			$zaehler[ $id ] = (int) ( $zaehler[ $id ] ?? 0 ) + 1;
		}
		return $zaehler;
	}

	/**
	 * Was ein Lauf verbraucht hat - ohne die Kennungen, die unterwegs erneut eingereiht wurden (LGP-0226-001).
	 *
	 * `$stand` ist der Zähler, gelesen bevor die Schnappschüsse gebaut wurden. Steht eine Kennung jetzt höher, wurde die
	 * Bestellung danach geändert: Sie bleibt, und der nächste Lauf sendet den neuen Stand. Eine Kennung ohne Zähler
	 * (eingereiht vor dieser Fassung) geht wie bisher.
	 *
	 * @param array<int, int> $queue   Die Warteschlange jetzt.
	 * @param array<int, int> $zaehler Die Zähler jetzt.
	 * @param array<int, int> $stand   Die Zähler vor dem Bau der Schnappschüsse.
	 * @param array<int, int> $ids     Die verbrauchten Kennungen.
	 * @return array{queue: array<int, int>, zaehler: array<int, int>, behalten: array<int, int>}
	 */
	public static function verbraucht( array $queue, array $zaehler, array $stand, array $ids ): array {
		$weg      = array();
		$behalten = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( (int) ( $zaehler[ $id ] ?? 0 ) === (int) ( $stand[ $id ] ?? 0 ) ) {
				$weg[ $id ] = true;
				unset( $zaehler[ $id ] );
			} else {
				$behalten[] = $id;
			}
		}
		$rest = array();
		foreach ( $queue as $id ) {
			if ( ! isset( $weg[ (int) $id ] ) ) {
				$rest[] = (int) $id;
			}
		}
		return array(
			'queue'    => $rest,
			'zaehler'  => $zaehler,
			'behalten' => $behalten,
		);
	}

	/**
	 * Die Grabsteine in ihrer heutigen Form: Kennungen, jede einmal (Paket 2, Schritt 5.8a; Feinentwurf 5.8 A1).
	 *
	 * Bis zum 12.10.2026 war ein Grabstein ein voller Schnappschuss mit `trash` - er konnte am Schema des Dienstes
	 * scheitern, wurde dann geparkt, und nach dem Trennen lag eine Kopie der Bestelldaten im Shop. Gelesen werden auch
	 * die alte Form und die alte Parkliste der Grabsteine: Was vor dem Update vorgemerkt war, geht nicht verloren.
	 *
	 * @param mixed $roh     Die Option der Grabsteine.
	 * @param mixed $geparkt Die alte Parkliste der Grabsteine.
	 * @return array<int, int>
	 */
	public static function grabsteine( $roh, $geparkt = array() ): array {
		$aus = array();
		foreach ( array_merge( is_array( $roh ) ? $roh : array(), is_array( $geparkt ) ? $geparkt : array() ) as $eintrag ) {
			$id = is_array( $eintrag ) ? (int) ( $eintrag['woo_order_id'] ?? 0 ) : ( is_numeric( $eintrag ) ? (int) $eintrag : 0 );
			if ( $id > 0 ) {
				$aus[ $id ] = $id;
			}
		}
		return array_values( $aus );
	}

	/**
	 * Einen Grabstein dazunehmen - einmal, und nie über den Deckel; `voll` sagt dem Aufrufer, dass er den Monat zur
	 * Rückfrage vormerken muss.
	 *
	 * @param array<int, int> $liste Die Grabsteine.
	 * @param int             $id    Die gelöschte Bestellung.
	 * @return array{liste: array<int, int>, voll: bool}
	 */
	public static function grabstein_dazu( array $liste, int $id ): array {
		if ( in_array( $id, $liste, true ) ) {
			return array(
				'liste' => $liste,
				'voll'  => false,
			);
		}
		if ( count( $liste ) >= self::MAX_GRABSTEINE ) {
			return array(
				'liste' => $liste,
				'voll'  => true,
			);
		}
		$liste[] = $id;
		return array(
			'liste' => $liste,
			'voll'  => false,
		);
	}

	/**
	 * Die Grabsteine ohne die gesendeten - was während des Sendens dazukam, bleibt (LGP-6005-017).
	 *
	 * @param array<int, int> $liste    Die Grabsteine jetzt.
	 * @param array<int, int> $gesendet Die gesendeten.
	 * @return array<int, int>
	 */
	public static function ohne_grabsteine( array $liste, array $gesendet ): array {
		return array_values( array_diff( $liste, $gesendet ) );
	}

	/**
	 * Den Nachschub-Cursor eines Monats setzen - nur, wenn ihn seit dem Lesen niemand neu gesetzt hat (LGP-0226-011).
	 *
	 * Bis zum 12.10.2026 las `refill_from_pending()` die Liste, fragte WooCommerce (auf großen Shops Sekunden) und schrieb
	 * sie ganz zurück: Ein Monat, den „Jetzt abgleichen“ oder der Tagesabgleich in dieser Zeit einreihte oder von vorn
	 * begann, verschwand. Jetzt ändert der Lauf nur seinen Eintrag, und nur, wenn der noch da steht, wo er ihn las.
	 *
	 * @param array<int, array{period: string, offset: int, total: int}> $pending Die Cursor jetzt.
	 * @param string                                                     $period  Der Monat des Laufs.
	 * @param int                                                        $gelesen Der Stand, den der Lauf las.
	 * @param array{offset: int, done: bool}                             $cursor  Was der Lauf erreicht hat.
	 * @return array<int, array{period: string, offset: int, total: int}>
	 */
	public static function cursor_setzen( array $pending, string $period, int $gelesen, array $cursor ): array {
		foreach ( $pending as $index => $eintrag ) {
			if ( $eintrag['period'] !== $period ) {
				continue;
			}
			if ( (int) $eintrag['offset'] !== $gelesen ) {
				return $pending;
			}
			if ( $cursor['done'] ) {
				unset( $pending[ $index ] );
				return array_values( $pending );
			}
			$pending[ $index ]['offset'] = $cursor['offset'];
			return $pending;
		}
		return $pending;
	}

	/**
	 * Wo die naechste Seite der Ausgetretenen eines Monats beginnt (Paket 2, Schritt 7.7, LGP-0226-021): hinter dieser,
	 * solange eine Seite voll war - sonst wieder vorn, denn dann ist der Monat einmal ganz gelesen.
	 *
	 * @param int $ab       Wo diese Seite begann.
	 * @param int $gefunden Wie viele sie brachte.
	 * @param int $seite    Wie viele eine volle Seite hat.
	 */
	public static function naechste_seite( int $ab, int $gefunden, int $seite ): int {
		return $gefunden < $seite ? 0 : $ab + $seite;
	}

	/**
	 * Einen Monat (wieder) öffnen: Steht sein Cursor schon da, beginnt er von vorn - der Grund, ihn neu zu verlangen,
	 * ist, dass sich etwas geändert hat -, sonst kommt er hinten an. Die anderen bleiben, wie sie sind (LGP-0226-011).
	 *
	 * @param array<int, array{period: string, offset: int, total: int}> $pending Die Cursor jetzt.
	 * @param string                                                     $period  Der Monat.
	 * @param int                                                        $total   Seine Bestellungen, vor dem Riegel gezählt.
	 * @return array<int, array{period: string, offset: int, total: int}>
	 */
	public static function periode_oeffnen( array $pending, string $period, int $total ): array {
		foreach ( $pending as $index => $eintrag ) {
			if ( $eintrag['period'] === $period ) {
				$pending[ $index ]['offset'] = 0;
				$pending[ $index ]['total']  = $total;
				return $pending;
			}
		}
		$pending[] = array(
			'period' => $period,
			'offset' => 0,
			'total'  => $total,
		);
		return $pending;
	}

	/**
	 * „Erneut versuchen“: erst einreihen, dann aus der Parkliste nur, was eingereiht wurde oder nicht mehr existiert
	 * (LGP-0226-019).
	 *
	 * Bis zum 12.10.2026 leerte der Knopf die Parkliste zuerst - bei voller Warteschlange fielen die Bestellungen aus
	 * beiden Listen, und die Meldung sagte „stehen wieder in der Warteschlange“.
	 *
	 * @param array<int, int>                  $queue   Die Warteschlange.
	 * @param array<int, array<string, mixed>> $blocked Die Parkliste (Zeilen mit `id`).
	 * @param array<int, int>                  $alive   Geparkte Kennungen, deren Bestellung es noch gibt.
	 * @param array<int, int>                  $gone    Geparkte Kennungen ohne Bestellung.
	 * @return array{queue: array<int, int>, blocked: array<int, array<string, mixed>>, accepted: array<int, int>, rejected: array<int, int>}
	 */
	public static function freigeben( array $queue, array $blocked, array $alive, array $gone ): array {
		$freigegeben = array_map( 'intval', $alive );
		$weiter      = array();
		foreach ( $blocked as $zeile ) {
			if ( ! in_array( (int) $zeile['id'], $freigegeben, true ) ) {
				$weiter[] = (int) $zeile['id'];
			}
		}
		$r     = self::enqueue_all( $queue, $freigegeben, $weiter );
		$raus  = array_merge( $r['accepted'], array_map( 'intval', $gone ) );
		$bleib = array();
		foreach ( $blocked as $zeile ) {
			if ( ! in_array( (int) $zeile['id'], $raus, true ) && ! in_array( (int) $zeile['id'], $r['queue'], true ) ) {
				$bleib[] = $zeile;
			}
		}
		return array(
			'queue'    => $r['queue'],
			'blocked'  => $bleib,
			'accepted' => $r['accepted'],
			'rejected' => $r['rejected'],
		);
	}

	/**
	 * The failure state of a queue the service holds (Befund A10-01; seit dem 12.10.2026 jeder Haltezustand der Leitung).
	 *
	 * A function, and not four lines inside `PushQueue::process()`, because
	 * a decision that lives inside a branch cannot be taken back by hand and
	 * measured - and this one has two halves that look like nothing and are
	 * the whole finding.
	 *
	 * `failures` stays at zero: it feeds the ladder of a PASSING fault, and a
	 * locked account is not one. `first_failed_at` is cleared: it drives the
	 * 24-hour notice whose sentence was written for an unreachable service
	 * ("handed in automatically, nothing is lost"). That sentence is half
	 * false here, and this state has its own notice, at once.
	 *
	 * @param array<string, mixed> $state       Current failure state.
	 * @param string               $fingerprint Fingerprint of the batch in flight.
	 * @param string|null          $event_uuid  Idempotency key of that batch.
	 * @return array{failures: int, first_failed_at: null, paused: bool, last_batch: string, batch_size: int, event_uuid: string|null}
	 */
	public static function stopped_state( array $state, string $fingerprint, ?string $event_uuid ): array {
		return array(
			'failures'        => 0,
			'first_failed_at' => null,
			'paused'          => false,
			'last_batch'      => $fingerprint,
			'batch_size'      => (int) ( $state['batch_size'] ?? self::BATCH_SIZE ),
			// C6-15: derselbe Stapel, also derselbe Schluessel.
			'event_uuid'      => $event_uuid,
		);
	}

	/**
	 * Whether a status transition has to be reported to the service.
	 *
	 * Befund K-2: only the NEW status used to be looked at, so moving an
	 * order out of the booked set - the ordinary way a chargeback is handled -
	 * was silence, and the service kept booking it. A transition matters when
	 * either end of it is in the books.
	 *
	 * @param string $old_status Previous status.
	 * @param string $new_status New status.
	 */
	public static function should_enqueue_transition( string $old_status, string $new_status ): bool {
		return in_array( $new_status, OrderPush::SYNC_STATUSES, true )
			|| in_array( $old_status, OrderPush::SYNC_STATUSES, true );
	}

	/**
	 * Das Schrittbudget eines Laufs - rein: höchstens die Hälfte der Laufzeitgrenze von PHP; ohne Grenze (WP-CLI,
	 * Serverauftrag) das volle Budget (LGP-0425-011).
	 *
	 * @param int $grenze `max_execution_time`, 0 für keine.
	 * @param int $budget Das Budget in Sekunden.
	 */
	public static function schrittbudget( int $grenze, int $budget ): float {
		return (float) ( $grenze > 0 ? min( $budget, intdiv( $grenze, 2 ) ) : $budget );
	}

	/**
	 * Ob ein Lauf noch einen Stapel beginnt - rein: innerhalb des weichen Budgets, und vor der harten Grenze von PHP
	 * mit Platz für eine ganze Wartezeit des Clients und fünf Sekunden Puffer (LGP-0425-011, Gegenlesung 5.9).
	 *
	 * @param float      $jetzt      Jetzt, Sekunden mit Bruchteil.
	 * @param float      $weich      Ende des Budgets.
	 * @param float|null $hart       Die Laufzeitgrenze von PHP ab Anfragebeginn, oder null ohne Grenze.
	 * @param int        $zeitgrenze Die Wartezeit des Clients in Sekunden.
	 */
	public static function noch_ein_stapel( float $jetzt, float $weich, ?float $hart, int $zeitgrenze ): bool {
		return $jetzt < $weich && ( null === $hart || $jetzt + $zeitgrenze + 5 < $hart );
	}

	/**
	 * Die Restdauer in Minuten: wartende Bestellungen geteilt durch den gemessenen Durchsatz, aufgerundet (LGP-0425-011).
	 *
	 * @param int $offen    Wartende Bestellungen.
	 * @param int $gesendet Im letzten Lauf übertragen.
	 * @param int $sekunden Laufabstand in Sekunden.
	 */
	public static function restdauer_minuten( int $offen, int $gesendet, int $sekunden ): int {
		return (int) max( 1, (int) ceil( $offen * max( 1, $sekunden ) / max( 1, $gesendet ) / 60 ) );
	}

	/**
	 * Park the ids of a permanently refused batch, newest last, capped.
	 *
	 * Seit dem 12.10.2026 mit Bestellnummer und beanstandetem Feld je Eintrag (LGP-0226-003): Die Liste nannte nur die
	 * interne Id, und der Händler fand die Bestellung nicht, die er prüfen sollte. Wer parkt, prüft vorher, ob Platz
	 * ist - was hier über die Grenze fiele, ginge sonst still verloren (LGP-0422-017, `PushQueue::nach_ablehnung()`).
	 *
	 * @param array<int, array<string, mixed>>                  $blocked Current list.
	 * @param array<int, int>                                   $ids     Ids of the refused batch.
	 * @param int                                               $code    HTTP status.
	 * @param string|null                                       $error   Envelope error code.
	 * @param int                                               $now     Unix seconds.
	 * @param array<int, array{nummer?: string, feld?: string}> $angaben Bestellnummer und Feld je Id.
	 * @return array<int, array<string, mixed>>
	 */
	public static function block( array $blocked, array $ids, int $code, ?string $error, int $now, array $angaben = array() ): array {
		$known = array();
		foreach ( $blocked as $entry ) {
			$known[ (int) $entry['id'] ] = true;
		}
		foreach ( $ids as $id ) {
			if ( isset( $known[ (int) $id ] ) || count( $blocked ) >= self::MAX_BLOCKED ) {
				continue;
			}
			$blocked[] = array(
				'id'     => (int) $id,
				'code'   => $code,
				'error'  => $error,
				'at'     => $now,
				'nummer' => (string) ( $angaben[ (int) $id ]['nummer'] ?? '' ),
				'feld'   => (string) ( $angaben[ (int) $id ]['feld'] ?? '' ),
			);
		}
		return array_values( $blocked );
	}

	/**
	 * Die Serie, aus der die Bremse liest (Zustandsliste §4.17): die letzten verschiedenen Bestellungen, die geparkt
	 * wurden, seit zuletzt ein Stapel ankam - dieselbe Bestellung zweimal ist eine.
	 *
	 * @param array<int, mixed> $serie     Bisherige Serie.
	 * @param int               $id        Die abgelehnte Bestellung.
	 * @param string|null       $code      Der Code der Ablehnung.
	 * @param bool              $grabstein Ob sie als Grabstein reiste.
	 * @return array<int, array{id: int, code: string|null, grabstein: bool}>
	 */
	public static function mit_ablehnung( array $serie, int $id, ?string $code, bool $grabstein ): array {
		$out = array();
		foreach ( $serie as $eintrag ) {
			if ( is_array( $eintrag ) && isset( $eintrag['id'] ) && (int) $eintrag['id'] !== $id ) {
				$out[] = array(
					'id'        => (int) $eintrag['id'],
					'code'      => isset( $eintrag['code'] ) ? (string) $eintrag['code'] : null,
					'grabstein' => (bool) ( $eintrag['grabstein'] ?? false ),
				);
			}
		}
		$out[] = array(
			'id'        => $id,
			'code'      => $code,
			'grabstein' => $grabstein,
		);
		return array_slice( $out, -self::BREMSE );
	}

	/**
	 * Ob eine Serie systematisch ist: drei verschiedene Bestellungen, derselbe Code, kein Erfolg dazwischen (LGP-0226-004).
	 *
	 * Befund K-1 sagt „eine Ablehnung nennt eine Nutzlast“, und für EINE Ablehnung stimmt das. Bei der dritten
	 * verschiedenen Bestellung mit derselben Begründung nennt sie keine Bestellung mehr, sondern einen Vertrag, den beide
	 * Seiten verschieden lesen - und das Parken sortierte bis zum 12.10.2026 den ganzen Shop aus. Ein echtes Datenproblem
	 * vieler Bestellungen lässt gute Stapel durch (der Erfolg leert die Serie) oder hat verschiedene Codes; es bleibt
	 * Parken.
	 *
	 * @param array<int, array{id: int, code: string|null, grabstein: bool}> $serie Die Serie.
	 */
	public static function systematisch( array $serie ): bool {
		if ( count( $serie ) < self::BREMSE ) {
			return false;
		}
		return 1 === count( array_unique( array_map( static fn( array $eintrag ): string => (string) $eintrag['code'], $serie ) ) );
	}

	/**
	 * The soonest of "what is already planned" and "what is asked for now".
	 *
	 * Befund C9a-8: both queues asked only WHETHER an event was scheduled,
	 * never WHEN. After three consecutive failures the retry ladder plants
	 * the next attempt six hours out (QueuePolicy::BACKOFF_S), and every
	 * save made in the meantime was silently discarded - including the
	 * REVOCATION of the invoice-image upload, which 4.12 promises to carry
	 * out within 24 hours. A merchant who switches something off and sees
	 * "wird uebertragen" has been told something that is not true for the
	 * next six hours.
	 *
	 * The tree already had the right shape (Invoice\CacheWarmup): an earlier
	 * moment wins, a later one is left alone.
	 *
	 * @param string $hook  Cron hook.
	 * @param int    $delay Seconds from now.
	 */
	public static function schedule_soonest( string $hook, int $delay ): void {
		$planned = wp_next_scheduled( $hook );
		$wanted  = time() + max( 0, $delay );
		if ( false !== $planned && $planned <= $wanted ) {
			return;
		}
		if ( false !== $planned ) {
			wp_unschedule_event( (int) $planned, $hook );
		}
		wp_schedule_single_event( $wanted, $hook );
	}

	/**
	 * Whether the idempotency key of the batch in flight still applies.
	 *
	 * Befund C6-15: `event_uuid` is a seven-day key on the service side -
	 * the same key twice is answered without writing anything a second time.
	 * The plugin minted a fresh one on every attempt, so the promise could
	 * never hold for the one case it exists for: the retry of a send whose
	 * answer never arrived. The key belongs to the batch, not to the try.
	 *
	 * @param string|null $stored     The key of the batch in flight.
	 * @param string|null $last_batch Fingerprint that key was minted for.
	 * @param string      $fingerprint Fingerprint of the batch about to go.
	 */
	public static function keeps_event_uuid( ?string $stored, ?string $last_batch, string $fingerprint ): bool {
		return null !== $stored && '' !== $stored && $last_batch === $fingerprint;
	}

	/**
	 * The ids that still have an order behind them.
	 *
	 * Befund C6-7: after an order was deleted for good, its id stayed in the
	 * parked list. Every run found no order behind it, parked it again, and
	 * "Erneut versuchen" emptied the list and refilled it in the same breath
	 * - a red notice the merchant could not get rid of. Existence is asked
	 * through a callable so the rule can be tested without WordPress; the
	 * caller passes wc_get_order().
	 *
	 * @param array<int, int> $ids    Order ids.
	 * @param callable        $exists fn(int $id): bool.
	 * @return array<int, int>
	 */
	public static function still_present( array $ids, callable $exists ): array {
		$alive = array();
		foreach ( $ids as $order_id ) {
			if ( (bool) $exists( (int) $order_id ) ) {
				$alive[] = (int) $order_id;
			}
		}
		return $alive;
	}

	/**
	 * A stable fingerprint of a batch, so "the same batch failed twice" is a
	 * decidable statement rather than a guess.
	 *
	 * LGP-6009-004: über den INHALT, nicht über die Kennungen. Bis zum 12.10.2026 hing der Idempotenzschlüssel an den
	 * Kennungen allein - eine Wiederholung nach verlorener Antwort trug denselben Schlüssel, auch wenn sich eine
	 * Bestellung inzwischen geändert hatte, und der Dienst verwarf die Änderung als schon gesehen.
	 *
	 * @param array<int, mixed> $batch Die gesendeten Schnappschüsse (oder Kennungen).
	 */
	public static function batch_fingerprint( array $batch ): string {
		return md5( (string) wp_json_encode( array_values( $batch ) ) );
	}

	/**
	 * Retry delay in seconds after the nth consecutive failure (F-P04:
	 * 15 min, 1 h, then every 6 h).
	 *
	 * @param int $consecutive_failures Failure count so far (>= 1).
	 */
	public static function retry_delay( int $consecutive_failures ): int {
		$index = max( 0, min( $consecutive_failures - 1, count( self::BACKOFF_S ) - 1 ) );
		return self::BACKOFF_S[ $index ];
	}
}
