<?php
/**
 * The cold generation belongs anywhere but the customer's request
 * (Befund A5-10).
 *
 * 8.2 is one E-Rechnung in <= 2.5 s, and it says what to do when that is
 * missed: "Wird das Budget gerissen, ist die Erzeugung in einen
 * Hintergrundlauf zu verschieben, NICHT das Budget zu erhoehen."
 *
 * Measured (docs/perf-M3.md): warm 1.155 s, cold 2.547 s, and WITHOUT a
 * usable cache directory around four seconds - every time, not once. The
 * generation hangs off `woocommerce_order_status_processing` at priority 5,
 * synchronously, so on a host whose temp directory is unusable every single
 * customer waited those four seconds inside the payment request. And the
 * gate only ever enforced the WARM number; the cold one stood next to it as
 * a note.
 *
 * Two answers, both from 8.2:
 *
 *  - Fill the cache where nobody is waiting: right after a schema migration
 *    (which is what a plugin update looks like from here) and, as a floor,
 *    once a day. That turns "cold on the first invoice after every update"
 *    into "cold in a cron run".
 *  - Where the cache cannot be had at all, do not make the customer pay for
 *    it: the invoice is issued in a scheduled run instead. It exists a
 *    minute later, and the ordinary path (attachment to the order mail)
 *    hands over to the delivery net, which was built for exactly this.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Export\Storage;
use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the serializer's compile cache warm outside the checkout.
 */
final class CacheWarmup {

	/** Daily floor, and the hook a migration fires straight away. */
	public const HOOK = 'saldofest_invoice_cache_warmup';

	/**
	 * Hook the warm-up.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Ensure the daily recurrence exists. Called at `init` by
	 * `Plugin::ensure_schedules()`, not at plugin load ([584], O-4-017):
	 * `wp_schedule_event` asks `wp_get_schedules`, and WooCommerce
	 * translates its interval names in that filter - too early before
	 * `after_setup_theme`, with a WordPress notice in the response.
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			// Four hours in: far enough from a release that an update has
			// settled, close enough that the first order of the day is warm.
			wp_schedule_event( time() + 4 * HOUR_IN_SECONDS, 'daily', self::HOOK );
		}
	}

	/**
	 * Ask for a warm-up now (called after a schema migration).
	 */
	public static function schedule_now(): void {
		if ( false === wp_next_scheduled( self::HOOK ) || wp_next_scheduled( self::HOOK ) > time() + MINUTE_IN_SECONDS ) {
			wp_schedule_single_event( time() + 30, self::HOOK );
		}
	}

	/**
	 * Build one document into the void so the compile cache exists.
	 *
	 * Deliberately the SAMPLE path: it needs no order, draws no number,
	 * writes no file and sends nothing - it only makes the library compile
	 * its serializer metadata, which is the whole cost of a cold run.
	 */
	public static function run(): void {
		if ( ! InvoiceSettings::active() ) {
			return;
		}
		if ( null === Storage::cache_dir() ) {
			// Nothing to warm: this host has no directory outside the web
			// root, so every generation stays cold.
			//
			// Befund A10-12: bis zum 14.09.2026 war das ein `return` ohne
			// eine einzige Zeile - einer von drei stillen Ausstiegen. Der
			// Zustand ist harmlos und kostet zwei Sekunden je Rechnung; was
			// ihn schaedlich machte, war, dass ihn niemand aussprach.
			Storage::note_missing_cache();
			return;
		}
		// Und die Gegenrichtung: Ist er wieder da, ist die Marke weg.
		Storage::note_missing_cache();
		Issuer::prepare_cache();
		$started = microtime( true );
		Issuer::warm();
		Log::info(
			'invoice_cache_warm',
			'The serializer cache was filled outside a customer request.',
			array( 'seconds' => round( microtime( true ) - $started, 3 ) )
		);
	}

	/**
	 * Remove the recurrence (module switched off, uninstall).
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::HOOK );
		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::HOOK );
		}
	}
}
