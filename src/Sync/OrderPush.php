<?php
/**
 * Wire snapshots of the order sync (Blaupause 4.5 payload).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Export\OrderSnapshots;
use Saldofest\Invoice\InvoicesRepo;
use Saldofest\Log;
use Saldofest\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Builds exactly the server schema (data minimization: no names, no
 * addresses, no item texts). The payload itself is assembled by the pure
 * WireSnapshot, which the contract test can reach without WordPress.
 *
 * Which orders are BOOKED is the service's decision (5.6): processing,
 * completed, refunded. Which orders are TRANSMITTED is a different question,
 * and answering both with the same list was Befund K-2 - an order that left
 * the booked set produced no message at all, so the service went on booking
 * what the shop no longer had.
 */
final class OrderPush {

	/**
	 * The statuses the checksum and the period listing count. It is the set
	 * the service treats as the shop's books; it is deliberately NOT the set
	 * of statuses that may travel (see WireSnapshot::transmits()). Befund
	 * A2-7: generated from fixtures/order-statuses.json.
	 *
	 * @var string[]
	 */
	public const SYNC_STATUSES = \Saldofest\Extf\OrderStatuses::SYNCED;

	/**
	 * Wire snapshot of one order, or null for a WooCommerce draft.
	 *
	 * @param \WC_Order   $order  The order.
	 * @param string|null $status Status override; tombstones force 'trash'.
	 * @return array<string, mixed>|null
	 */
	public static function wire_snapshot( \WC_Order $order, ?string $status = null ): ?array {
		if ( ! self::ist_bestellung( $order ) || ! WireSnapshot::transmits( $status ?? (string) $order->get_status() ) ) {
			return null;
		}
		// Paket 2, Schritt 6.12 (LGP-0226-025): EINE Regel und EINE Abfrage fuer die Rechnung - dieselbe, aus der der Export
		// Belegfeld 1 schreibt (`OrderSnapshots::rechnung`).
		$rechnung = OrderSnapshots::rechnung( $order->get_id(), $order );
		// Schritt 5.8b-2 ([771]): die Schlüsselmarke - woran der Dienst zwei Bestellungen derselben Kennung unterscheidet.
		return WireSnapshot::build(
			array_merge( OrderSnapshots::order_snapshot( $order, $rechnung ), array( 'schluesselmarke' => Schluesselmarke::fuer_bestellung( $order ) ) ),
			array(
				'number' => $rechnung['number'],
				'date'   => $rechnung['date'],
			),
			self::refunds_of( $order ),
			$status
		);
	}

	/**
	 * Ist das eine Bestellung - und nicht ein anderer Typ, der von `WC_Order` erbt? (Paket 3, LGP-0226-016)
	 *
	 * WooCommerce Subscriptions und die Abo-Funktion von WooPayments führen Abos als `shop_subscription`;
	 * `WC_Subscription` erbt von `WC_Order`, und die Bibliothek feuert bei jedem Speichern eines Abos
	 * `woocommerce_update_order`. Ein gekündigtes Abo ging deshalb als stornierte Bestellung an den Dienst; der zählte
	 * es mit, das Plugin nicht (`checksum` fragt `shop_order`), und R11 stand jeden Tag rot. Übertragen und gezählt
	 * werden Bestellungen; eine Verlängerungsbestellung eines Abos ist eine, das Abo selbst nicht.
	 *
	 * @param \WC_Order $order Was der Haken liefert.
	 */
	public static function ist_bestellung( \WC_Order $order ): bool {
		return 'shop_order' === $order->get_type();
	}

	/**
	 * Was eine gelöschte Bestellung dem Dienst hinterlässt (K-2; Paket 2, Schritt 5.8a, E12): ihre Kennung - und ihren
	 * Monat, damit eine Löschung, die keinen Platz mehr in der Liste findet, den Monat zur Rückfrage vormerken kann.
	 *
	 * Null für einen WooCommerce-Entwurf (LGP-0431-001): Er wurde nie übertragen, also hat der Dienst nichts
	 * auszubuchen. Bis zum 12.10.2026 ging jeder Kassen-Entwurf, den WooCommerce nach einem Tag selbst wegräumt, als
	 * „gelöschte Bestellung“ mit vollem Schnappschuss an den Dienst, und der legte für ihn eine Zeile an.
	 *
	 * Gebaut, solange es die Bestellung noch gibt - der Löschhaken feuert vorher, die Warteschlange läuft Minuten danach.
	 *
	 * @param \WC_Order $order Die Bestellung, die gleich gelöscht wird.
	 * Seit Schritt 5.8b-2 ([771]) auch ihre Schlüsselmarke: Ein Grabstein mit einer fremden Marke entfernt beim Dienst
	 * nicht die Bestellung, die heute unter dieser Kennung gilt.
	 *
	 * @return array{id: int, monat: string, marke: string|null}|null
	 */
	public static function grabstein( \WC_Order $order ): ?array {
		if ( ! self::ist_bestellung( $order ) || ! WireSnapshot::transmits( (string) $order->get_status() ) ) {
			return null;
		}
		$angelegt = $order->get_date_created();
		$monat    = ( null === $angelegt ? new \DateTimeImmutable( 'now' ) : new \DateTimeImmutable( '@' . $angelegt->getTimestamp() ) )
			->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) )
			->format( 'Y-m' );
		return array(
			'id'    => (int) $order->get_id(),
			'monat' => $monat,
			'marke' => Schluesselmarke::fuer_bestellung( $order ),
		);
	}

	/**
	 * The refunds of an order, read out of WooCommerce and nothing more.
	 *
	 * A-1: the per-rate split travels with the refund. Without it the service
	 * computed one rate from the totals and booked the whole amount onto that
	 * account - a refund spanning 19 % and 7 % landed entirely on the 19 %
	 * account. null means the split is not derivable; the service then blocks
	 * with R3 instead of guessing.
	 *
	 * Befund R3-01: what this function must NOT do is decide the refund's tax.
	 * It reads WooCommerce's number and hands it on; WireSnapshot::refund_entry()
	 * is the single place where a refund's tax is settled, and it prefers the
	 * split it is given. This is an adapter, not a calculation.
	 *
	 * @param \WC_Order $order The order.
	 * @return array<int, array<string, mixed>>
	 */
	private static function refunds_of( \WC_Order $order ): array {
		$refunds = array();
		foreach ( $order->get_refunds() as $refund ) {
			$refunds[] = array(
				'woo_refund_id'    => $refund->get_id(),
				// C3-3: derselbe Ersatz wie im lokalen Export, aus derselben
				// Funktion - sonst buchen die beiden Seiten dieselbe
				// Erstattung in zwei verschiedene Monate.
				'date_created_gmt' => OrderSnapshots::gmt_iso(
					$refund->get_date_created(),
					OrderSnapshots::gmt_iso( $order->get_date_created() )
				),
				'amount_cents'     => Money::to_cents( $refund->get_amount() ),
				'tax_cents'        => Money::to_cents( $refund->get_total_tax() ),
				'rate_split'       => OrderSnapshots::refund_rate_split( $refund, $order ),
			);
		}
		return $refunds;
	}

	/**
	 * Ids of the synced orders whose Berlin period matches, as one slice.
	 *
	 * Both arguments matter for the same reason (Befund A7-6/6-5): the initial
	 * sync of a grown shop is not one list but a walk, and a walk needs a
	 * cursor. `$limit = 0` still answers with the whole period - the e2e tools
	 * use it that way - but the queue asks in slices and remembers where it
	 * stopped.
	 *
	 * The ordering is the one thing that must not be left to the database
	 * here: an offset over an ambiguous sort skips and repeats rows exactly
	 * the way paging does (Befund A7-5).
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * @param int    $limit  Maximum ids to return; 0 or less means all.
	 * @param int    $offset Ids to skip.
	 * @return array<int, int>
	 */
	public static function order_ids_of_period( string $period, int $limit = 0, int $offset = 0 ): array {
		$bounds = OrderSnapshots::month_bounds_utc( $period );
		$args   = array(
			'type'         => 'shop_order',
			'status'       => self::SYNC_STATUSES,
			'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
			'limit'        => $limit > 0 ? $limit : -1,
			'offset'       => max( 0, $offset ),
			'orderby'      => OrderSnapshots::PAGING_ORDER,
			'return'       => 'ids',
		);
		$ids    = wc_get_orders( $args );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * The statuses an order can WEAR after it has left the booked set.
	 *
	 * Not the complement of everything WooCommerce knows - `checkout-draft`
	 * is never transmitted at all (`WireSnapshot::transmits`), and a custom
	 * status nobody has heard of is nothing this list can promise. These are
	 * the four a shop actually produces.
	 *
	 * @var array<int, string>
	 */
	public const DEPARTED_STATUSES = array( 'pending', 'on-hold', 'failed', 'trash' );

	/**
	 * The orders of a period that have LEFT the booked set (Befund A10-03).
	 *
	 * The healing had a hole exactly the shape of this finding. Checksum and
	 * re-push both filter by `SYNC_STATUSES`, so an order that moved out of
	 * the set - trash, `on-hold`, a failed payment - is missing from BOTH
	 * sides of the repair: the shop no longer counts it, and the shop no
	 * longer sends it. The service keeps booking an order the shop withdrew,
	 * and the month stays "abweichend" for good, with an instruction that
	 * cannot reach it.
	 *
	 * The event that carries the departure is sent within thirty seconds and
	 * is right. What was missing is the SAFETY NET: after any interruption -
	 * a full queue, a lost event, a crash between two lines - nothing could
	 * ever say it again.
	 *
	 * Cheap on purpose: the answer is a status query WooCommerce indexes.
	 *
	 * Paket 2, Schritt 7.7 (LGP-0226-021): A normal month has a handful of
	 * these - a shop under a card-testing attack has hundreds of `failed`
	 * attempts, none of them ever booked. A page begins where the caller's
	 * cursor says (`PushQueue::enqueue_departed`), in the stable paging order,
	 * so the one order that matters is reached even behind five hundred
	 * attempts - a page a day, never the same first five hundred again.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * @param int    $limit  Upper bound, 0 for all.
	 * @param int    $offset Where the page begins.
	 * @return array<int, int>
	 */
	public static function departed_ids_of_period( string $period, int $limit = 0, int $offset = 0 ): array {
		$bounds = OrderSnapshots::month_bounds_utc( $period );
		$ids    = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => self::DEPARTED_STATUSES,
				'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
				'limit'        => $limit > 0 ? $limit : -1,
				'offset'       => $limit > 0 ? max( 0, $offset ) : 0,
				'orderby'      => OrderSnapshots::PAGING_ORDER,
				'return'       => 'ids',
			)
		);
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * How many orders of the period the service is supposed to hold. The
	 * transfer progress the merchant sees is this number against the cursor
	 * (Befund A7-6: the cap used to be silent, so nobody could tell a finished
	 * transfer from a truncated one).
	 *
	 * @param string $period YYYY-MM (Berlin).
	 */
	public static function count_of_period( string $period ): int {
		$bounds = OrderSnapshots::month_bounds_utc( $period );
		$result = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => self::SYNC_STATUSES,
				'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
				'limit'        => 1,
				'return'       => 'ids',
				// Ask the store to count instead of handing over every id: on
				// a grown shop the count is wanted for a progress line, not
				// for a list.
				'paginate'     => true,
			)
		);
		return is_object( $result ) && isset( $result->total ) ? (int) $result->total : 0;
	}

	/**
	 * Local checksum of a period: order_count, refund_count and
	 * sum_total_cents over the synced statuses (route 5).
	 *
	 * Seit Paket 2, Schritt 5.8a aus dem Zeilenstrom (`Monatsstrom`, LGP-5153-009): drei Spalten je Bestellung statt
	 * eines vollen Objekts. Den Weg über die Objekte nimmt sie nur noch, wenn ein Filter den Betrag beim Lesen ändert.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * @return array{period: string, order_count: int, refund_count: int, sum_total_cents: int, content_hash: string}
	 */
	public static function checksum( string $period ): array {
		return Monatsstrom::gilt() ? Monatsstrom::pruefsumme( $period ) : self::checksum_objekte( $period );
	}

	/**
	 * Dieselbe Prüfsumme über die Bestellobjekte - der Rückfall, wenn ein Filter auf `woocommerce_order_get_total`
	 * hängt, und das Maß, an dem die Reise-Probe den Strom misst (`e2e/plugin/assert-monatsstrom.php`). Seit 5.8a
	 * leert sie den Zwischenspeicher nach jeder Seite: Bis dahin hielt er jede gelesene Bestellung bis zum Ende des
	 * Laufs, und der Speicher wuchs mit dem Monat.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * @return array{period: string, order_count: int, refund_count: int, sum_total_cents: int, content_hash: string}
	 */
	public static function checksum_objekte( string $period ): array {
		$bounds      = OrderSnapshots::month_bounds_utc( $period );
		$order_count = 0;
		$sum_cents   = 0;
		$page        = 1;
		// Befund A7-12: the pair that makes a correction visible. Taken
		// from the order the loop already holds, so it costs no query.
		$fingerprint = array();
		$unlesbar    = array();
		do {
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => self::SYNC_STATUSES,
					'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
					'limit'        => 100,
					'paged'        => $page,
					// Befund A7-5. Without this the pages sort by date alone,
					// and orders sharing a second land on two pages or on
					// none - the checksum is then wrong in both directions at
					// once. It reports months as differing that agree, so the
					// daily healing pushes them again every day, and months as
					// agreeing that differ, so the real gap is never healed.
					// The same defect cost the export 75 of 1.000 orders on
					// 03.09. (DECISIONS [109]); it was fixed in OrderSnapshots
					// and left standing here.
					'orderby'      => OrderSnapshots::PAGING_ORDER,
				)
			);
			foreach ( $orders as $order ) {
				++$order_count;
				try {
					$sum_cents += Money::to_cents( $order->get_total() );
				} catch ( \InvalidArgumentException $e ) {
					// Paket 2, Schritt 5.9 (LGP-0431-011, Gegenlesung): Ein Betrag, der sich nicht lesen lässt, brach den
					// Abgleich ALLER Monate ab, jeden Tag. Die Bestellung zählt, ihr Betrag nicht - der Monat bleibt für den
					// Dienst abweichend, bis sie lesbar ist, und die übrigen Monate gleichen ab.
					$unlesbar[] = (int) $order->get_id();
				}
				$fingerprint[] = array(
					(int) $order->get_id(),
					OrderSnapshots::gmt_iso( $order->get_date_modified(), OrderSnapshots::gmt_iso( $order->get_date_created() ) ),
				);
			}
			++$page;
			$batch_size = count( $orders );
			unset( $orders );
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		} while ( 100 === $batch_size );

		if ( array() !== $unlesbar ) {
			Log::error(
				'sync_delta',
				'Orders whose total cannot be read count in the checksum without their amount; the month stays different until they are readable.',
				array(
					'period' => $period,
					'orders' => array_slice( $unlesbar, 0, 20 ),
					'count'  => count( $unlesbar ),
				)
			);
		}
		$refund_count = count( self::refund_parent_ids_of_period( $period, true ) );

		// Befund 13-1: the shape the server schema constrains lives in one
		// pure place, so a contract test can build it without WooCommerce.
		return WireChecksums::row( $period, $order_count, $refund_count, $sum_cents, WireChecksums::content_hash( $fingerprint ) );
	}

	/**
	 * The orders a refund of this period belongs to, ascending.
	 *
	 * Befund C6-3: the checksum counts a refund by ITS OWN date, the
	 * transfer picked orders by the ORDER date - so a September refund on a
	 * January order raised September's refund count, the month was reported
	 * as differing, `enqueue_period('2026-09')` ran, and it never found the
	 * January parent. The month reported a difference every day, and no
	 * action a merchant could take reached it. One definition of "belongs
	 * to this month", used by both: the checksum counts what this returns.
	 *
	 * LGP-5153-005: `$nur_fremde` lässt die Eltern weg, die selbst in diesem Monat angelegt sind - die geht der Cursor
	 * des Monats ohnehin durch. Die Warteschlange reihte sie zusätzlich ein; sie wurden zweimal gesendet, und der
	 * Fortschritt zählte sie zweimal („0 von 40 Bestellungen“ bei 29).
	 *
	 * @param string $period      YYYY-MM (Berlin).
	 * @param bool   $per_refund  Count once per refund (the checksum) rather
	 *                            than once per parent (the transfer).
	 * @param bool   $nur_fremde  Only parents created outside this month (the transfer queue).
	 * @return array<int, int>
	 */
	public static function refund_parent_ids_of_period( string $period, bool $per_refund = false, bool $nur_fremde = false ): array {
		$bounds  = OrderSnapshots::month_bounds_utc( $period );
		$parents = array();
		$page    = 1;
		do {
			$refund_ids = wc_get_orders(
				array(
					'type'         => 'shop_order_refund',
					'status'       => 'any',
					'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
					'limit'        => 100,
					'paged'        => $page,
					'orderby'      => OrderSnapshots::PAGING_ORDER,
					'return'       => 'ids',
				)
			);
			$refund_ids = is_array( $refund_ids ) ? $refund_ids : array();
			// Befund A7-14: this loaded each refund AND its parent one by one -
			// two hundred single reads per page, four months per run, six
			// hundred queries where five do. The batch read primes like
			// WooCommerce's own (`read_multiple`), in both order stores.
			// LGP-7020-002: `load_existing()` returns only what exists. The factory throws for one deleted record with the
			// legacy storage - even with `$skip_invalid`, which WooCommerce 11.2.1 answers with `new false()` - and the
			// whole month's push ended there.
			$refunds    = OrderSnapshots::load_existing( 'shop_order_refund', $refund_ids );
			$parent_ids = array();
			foreach ( $refunds as $refund ) {
				if ( $refund instanceof \WC_Order_Refund ) {
					$parent_ids[] = (int) $refund->get_parent_id();
				}
			}
			$known = array();
			foreach ( OrderSnapshots::load_existing( 'shop_order', $parent_ids ) as $parent ) {
				if ( ! $parent instanceof \WC_Order || ! in_array( $parent->get_status(), self::SYNC_STATUSES, true ) ) {
					continue;
				}
				$angelegt = $parent->get_date_created();
				if ( $nur_fremde && null !== $angelegt && $angelegt->getTimestamp() >= $bounds['start']->getTimestamp() && $angelegt->getTimestamp() < $bounds['end']->getTimestamp() ) {
					continue;
				}
				$known[ (int) $parent->get_id() ] = true;
			}
			foreach ( $parent_ids as $parent_id ) {
				if ( isset( $known[ $parent_id ] ) ) {
					$parents[] = $parent_id;
				}
			}
			++$page;
			$batch_size = count( $refund_ids );
		} while ( 100 === $batch_size );
		if ( $per_refund ) {
			return $parents;
		}
		$unique = array_values( array_unique( $parents ) );
		sort( $unique );
		return $unique;
	}
}
