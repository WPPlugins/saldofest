<?php
/**
 * The route-5 checksum payload, built without WordPress (Blaupause 4.5).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * The payload of the daily delta - the self-healing mechanism itself.
 *
 * Befund 13-1. This one differs from the others in that its shape and the
 * server's `checksumsSchema` agree today; the contract exists because of what
 * a disagreement would look like, not because of one that is there. Route 5
 * has no queue behind it and no screen of its own: a 400 here is one log line
 * (`sync_delta`), the day's healing does not happen, and the next run tries
 * the same rejected body again. That is K-1's shape exactly, in the mechanism
 * built to notice K-1.
 *
 * `OrderPush::checksum()` counts against WooCommerce and cannot be pure. The
 * ROW is what the schema constrains, so the row is what became pure:
 *
 *   plugin/tests/Sync/WireChecksumsTest.php      builds rows and must hit `expected`
 *   saas/tests/checksums-wire-contract.test.ts   parses `expected` with checksumsSchema
 */
final class WireChecksums {

	/**
	 * One month of the delta.
	 *
	 * @param string $period       Period as `YYYY-MM`.
	 * @param int    $order_count  Bookable orders of that month.
	 * @param int    $refund_count Refunds whose parent is bookable.
	 * @param int    $sum_cents    Sum of the order totals in cents.
	 * @param string $content_hash Fingerprint of the month (Befund A7-12).
	 * @return array<string, mixed>
	 */
	public static function row( string $period, int $order_count, int $refund_count, int $sum_cents, string $content_hash ): array {
		return array(
			'period'          => $period,
			'order_count'     => $order_count,
			'refund_count'    => $refund_count,
			'sum_total_cents' => $sum_cents,
			'content_hash'    => $content_hash,
		);
	}

	/**
	 * The fingerprint of a month (Befund A7-12).
	 *
	 * Three numbers cannot see a correction. A merchant who fixes the
	 * billing country of one order, or adds the VAT id, or changes the
	 * payment method, changes which account the line books to - and count,
	 * refund count and sum all stay exactly as they were. The daily delta,
	 * the mechanism whose whole purpose is to notice a difference, was
	 * blind to every difference that does not move a number.
	 *
	 * What it hashes is the pair (order id, last modification) of every
	 * bookable order of the month. WooCommerce moves the second value when
	 * an order is saved through its data store - not when a field is written
	 * past it (`update_post_meta`, WP-CLI, SQL; LGP-0225-019). Those writes
	 * reach the month state instead: `Monatsstand\Aenderungen` counts every
	 * post-meta write, the Abdruck moves, and the return channel requests
	 * the new state (DECISIONS [768]). Only raw SQL moves nothing at all.
	 * The pair is already in hand when the counting loop reads the order, so
	 * the fingerprint costs no extra query.
	 *
	 * The canonical form is fixed and shared with the service: ascending by
	 * numeric order id, one `id:timestamp` per line, joined with `\n`,
	 * SHA-256, lower-case hex. An empty month hashes the empty string.
	 *
	 * @param array<int, array{0: int, 1: string}> $pairs Order id and its `date_modified_gmt`.
	 */
	public static function content_hash( array $pairs ): string {
		usort(
			$pairs,
			static fn( array $a, array $b ): int => $a[0] <=> $b[0]
		);
		$lines = array();
		foreach ( $pairs as $pair ) {
			$lines[] = (string) $pair[0] . ':' . $pair[1];
		}
		return hash( 'sha256', implode( "\n", $lines ) );
	}

	/**
	 * The periods the service reports as differing.
	 *
	 * Befund 13-1, reading side. This is the whole self-healing mechanism in
	 * one field name: if the service ever renamed it, `mismatched_periods`
	 * would read as "nothing differs" and the healing would report success
	 * forever. Anything that is not a list of usable periods answers with an
	 * empty list, never with a guess.
	 *
	 * @param mixed $body Decoded response body.
	 * @return array<int, string>
	 */
	public static function mismatched( $body ): array {
		if ( ! is_array( $body ) || ! isset( $body['mismatched_periods'] ) || ! is_array( $body['mismatched_periods'] ) ) {
			return array();
		}
		$periods = array();
		foreach ( $body['mismatched_periods'] as $period ) {
			if ( ! is_string( $period ) && ! is_int( $period ) ) {
				continue;
			}
			$periods[] = (string) $period;
		}
		return $periods;
	}

	/**
	 * The periods the service is still uneasy about, unasked (Befund C2-02).
	 *
	 * The plugin compares four months by itself (4.5). A month older than
	 * that whose basis changed stays red in the service for good, while R11
	 * tells the merchant that "the transfer catches this up by itself" - an
	 * instruction that cannot reach it. The service knows which months those
	 * are, so the service names them, and the next comparison includes them.
	 *
	 * Read exactly like `mismatched()`, and for the same reason: this is a
	 * field name the merchant never sees, so anything that is not a list of
	 * usable periods answers with an empty list rather than a guess.
	 *
	 * @param mixed $body Decoded response body.
	 * @return array<int, string>
	 */
	public static function needing_check( $body ): array {
		if ( ! is_array( $body ) || ! isset( $body['periods_needing_check'] ) || ! is_array( $body['periods_needing_check'] ) ) {
			return array();
		}
		$periods = array();
		foreach ( $body['periods_needing_check'] as $period ) {
			if ( ! is_string( $period ) && ! is_int( $period ) ) {
				continue;
			}
			$periods[] = (string) $period;
		}
		return $periods;
	}

	/**
	 * The request body around the rows.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows from self::row().
	 * @return array<string, mixed>
	 */
	public static function payload( array $rows ): array {
		return array( 'months' => array_values( $rows ) );
	}
}
