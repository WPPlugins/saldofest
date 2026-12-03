<?php
/**
 * The order-sync payload, built without WordPress (Blaupause 4.5).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Pure builder of exactly the server schema, split out of OrderPush so the
 * payload can be held against the server's Zod schema in a test - the plugin
 * suite runs without a WordPress runtime, and a WordPress-coupled builder is
 * therefore unreachable for it (Befund K-1).
 *
 * That gap is what let the `reason` field survive: the server proved it
 * REJECTS the field, the plugin proved nothing about SENDING it, and no test
 * anywhere brought the real payload and the real schema together. The frozen
 * cases in fixtures/sync/order-wire-cases.json close it from both sides -
 * PHP writes them, saas/tests/order-wire-contract.test.ts validates them.
 *
 * Data minimization is normative here: no names, no addresses, no item texts,
 * and (since DECISIONS 60) no refund reason - it is free text a merchant
 * writes, and a customer name belongs in it more naturally than anywhere else.
 */
final class WireSnapshot {

	/**
	 * Order statuses that never travel: WooCommerce's own draft states. Every
	 * other status does, including custom ones and `trash` - the service books
	 * only processing/completed/refunded and filters for itself (4.5/5.6).
	 *
	 * Befund K-2: filtering here instead meant a status REVERSAL produced no
	 * message at all, so the service kept booking an order the shop had taken
	 * back. Silence is not a correction.
	 */
	public const DRAFT_STATUSES = array( 'auto-draft', 'draft', 'checkout-draft', 'new' );

	/**
	 * Whether an order in this status is transmitted at all.
	 *
	 * @param string $status WooCommerce status without the wc- prefix.
	 */
	public static function transmits( string $status ): bool {
		return '' !== $status && ! in_array( $status, self::DRAFT_STATUSES, true );
	}

	/**
	 * Build the wire payload. Key order and types follow the server schema
	 * (saas/lib/schemas.ts, orderSnapshotSchema) exactly; the schema is
	 * strict, so one key too many is a 400 for the whole batch.
	 *
	 * @param array<string, mixed>                          $local   OrderSnapshots::order_snapshot() output.
	 * @param array{number: string|null, date: string|null} $invoice Invoice number/date of the order.
	 * @param array<int, array<string, mixed>>              $refunds Refunds: woo_refund_id, date_created_gmt, amount_cents, tax_cents, rate_split.
	 * @param string|null                                   $status  Status override (tombstones force 'trash').
	 * @return array<string, mixed>
	 */
	public static function build( array $local, array $invoice, array $refunds, ?string $status = null ): array {
		// Paket 2, Schritt 6.12 (Entwurf §11, LGP-0216-017): keine Steuerzeilen mehr - der Dienst rechnet keine Erloese,
		// er bucht aus dem Monatsstand, und den rechnet dieses Plugin. Bis dahin reisten sie bei jeder Uebertragung, und
		// `label` fest als null.
		$wire_refunds = array();
		foreach ( $refunds as $refund ) {
			$wire_refunds[] = self::refund_entry(
				(int) $refund['woo_refund_id'],
				(string) $refund['date_created_gmt'],
				(int) $refund['amount_cents'],
				(int) $refund['tax_cents'],
				$refund['rate_split'] ?? null
			);
		}

		return array(
			'woo_order_id'         => (int) $local['woo_order_id'],
			'order_number'         => (string) $local['order_number'],
			'status'               => (string) ( $status ?? $local['status'] ),
			// Paket 5 (LGP-2401-001, [838] 9): ob die Bestellung nach ihrem Status bucht (`OrderSnapshots::bucht_status()`) - in
			// einem gebuchten Status von WooCommerce oder in einem shop-eigenen mit Zahlung ([806]). Der Dienst band eine Zahlung
			// in einem anderen Monat an eine Bestellung im eigenen Status sonst nie. Ein Grabstein (Status vorgegeben) bucht nie.
			'status_bucht'         => null === $status && true === ( $local['status_bucht'] ?? false ),
			'currency'             => (string) $local['currency'],
			'date_created_gmt'     => (string) $local['date_created_gmt'],
			'total_cents'          => (int) $local['total_cents'],
			'total_tax_cents'      => (int) $local['total_tax_cents'],
			'shipping_cents'       => (int) $local['shipping_cents'],
			'shipping_tax_cents'   => (int) $local['shipping_tax_cents'],
			'payment_method'       => (string) $local['payment_method'],
			'payment_method_title' => '' !== (string) $local['payment_method_title'] ? (string) $local['payment_method_title'] : null,
			'transaction_id'       => '' !== (string) $local['transaction_id'] ? (string) $local['transaction_id'] : null,
			'psp_refs'             => (object) ( (array) $local['psp_refs'] ),
			'billing_country'      => '' !== (string) $local['billing_country'] ? (string) $local['billing_country'] : null,
			'shipping_country'     => '' !== (string) $local['shipping_country'] ? (string) $local['shipping_country'] : null,
			'is_vat_exempt'        => (bool) $local['is_vat_exempt'],
			// R8 (A-9): the flag only, never the number itself - DECISIONS 37
			// amends 20 and the privacy notice names this field.
			'has_buyer_vat_id'     => '' !== trim( (string) ( $local['buyer_vat_id'] ?? '' ) ),
			'invoice_number'       => $invoice['number'],
			'invoice_date'         => $invoice['date'],
			'date_modified_gmt'    => (string) $local['date_modified_gmt'],
			// Schritt 5.8b-2 ([771]): die Schlüsselmarke, null ohne `order_key` oder ohne Schlüssel.
			'schluesselmarke'      => is_string( $local['schluesselmarke'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{16}$/', $local['schluesselmarke'] )
				? $local['schluesselmarke']
				: null,
			'refunds'              => $wire_refunds,
		);
	}

	/**
	 * One refund's per-rate split in wire form (A-1), or null when the plugin
	 * could not derive it - the service then blocks with R3 instead of
	 * guessing a rate.
	 *
	 * @param mixed $split Raw split or null.
	 * @return array<int, array{rate_percent: float, amount_cents: int, tax_cents: int}>|null
	 */
	private static function split( $split ): ?array {
		if ( ! is_array( $split ) ) {
			return null;
		}
		$wire = array();
		foreach ( $split as $entry ) {
			$wire[] = array(
				'rate_percent' => (float) $entry['rate_percent'],
				'amount_cents' => abs( (int) $entry['amount_cents'] ),
				'tax_cents'    => abs( (int) $entry['tax_cents'] ),
			);
		}
		return $wire;
	}

	/**
	 * One refund in wire form - and the one place its tax is decided.
	 *
	 * Befund R3-01: this used to be two numbers from two calculations.
	 * `tax_cents` came from WC_Order_Refund::get_total_tax(), `rate_split`
	 * from OrderSnapshots::refund_rate_split(). For an amount refund on a
	 * taxed order - the one WooCommerce writes ITSELF when a merchant sets an
	 * order to "Refunded" - WooCommerce carries no tax at all while the split
	 * derives it from the parent rate. Since A7-18 the server schema requires
	 * the two to agree, so every such refund answered 400 invalid_snapshot,
	 * and with it the up to fifty orders of its batch.
	 *
	 * The split is not the second opinion here, it is the booking: the refund
	 * line takes amount and rate from it (LinePipeline::refund_line), and
	 * `tax_cents` reaches no booking line at all. So where a split exists,
	 * its sum IS the tax; WooCommerce's own number is used only where no
	 * split could be derived - and there the service blocks with R3 anyway.
	 *
	 * Signs are settled here too, for both halves at once: a refund carries
	 * negative amounts in some WooCommerce paths, and abs() on the totals
	 * without abs() on the split would have re-created the same mismatch
	 * from the other side.
	 *
	 * @param int    $woo_refund_id    Refund id.
	 * @param string $date_created_gmt ISO-8601 UTC.
	 * @param int    $amount_cents     Refund gross, any sign.
	 * @param int    $woo_tax_cents    WooCommerce's own tax, any sign.
	 * @param mixed  $split            Raw per-rate split or null.
	 * @return array<string, mixed>
	 */
	public static function refund_entry( int $woo_refund_id, string $date_created_gmt, int $amount_cents, int $woo_tax_cents, $split ): array {
		$wire_split = self::split( $split );
		$tax_cents  = null === $wire_split
			? abs( $woo_tax_cents )
			: array_sum( array_column( $wire_split, 'tax_cents' ) );
		// Paket 2, Schritt 6.12: die Aufteilung selbst reist nicht mehr - sie steht im Monatsstand. Sie bestimmt hier nur
		// noch `tax_cents`, wie bisher.
		return array(
			'woo_refund_id'    => $woo_refund_id,
			'date_created_gmt' => $date_created_gmt,
			'amount_cents'     => abs( $amount_cents ),
			'tax_cents'        => (int) $tax_cents,
		);
	}
}
