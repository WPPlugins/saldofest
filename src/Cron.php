<?php
/**
 * The scheduled hooks of this plugin, in one place.
 *
 * Every hook the plugin schedules is listed in `HOOKS`. Deactivation and
 * uninstall clear from this list, so a hook added anywhere in the tree has
 * to stand here - `LifecycleTest` checks both directions (every scheduled
 * hook is listed, every listed hook is scheduled somewhere), and
 * `CronHealingTest` checks that each one is either recurring or belongs to
 * a queue.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Inventory of the plugin's scheduled hooks.
 */
final class Cron {

	/**
	 * Every hook this plugin schedules.
	 *
	 * @var array<int, string>
	 */
	public const HOOKS = array(
		'saldofest_daily_sync',
		'saldofest_push_queue',
		'saldofest_settings_push',
		'saldofest_image_push_cron',
		'saldofest_daily_conflict_check',
		'saldofest_invoice_delivery_sweep',
		'saldofest_invoice_delivery_soon',
		'saldofest_invoice_issue_retry',
		'saldofest_invoice_cache_warmup',
		'saldofest_daily_storage_sweep',
		'saldofest_daily_archive_check',
		'saldofest_monatsstand_weiter',
		'saldofest_monatsstand_nacht',
		'saldofest_monatsstand_hochladen',
		'saldofest_invoice_gehalten_frei',
		'saldofest_rueckkanal',
		'saldofest_nachlauf',
	);

	/**
	 * The hooks that repeat by themselves, and therefore need a boot
	 * planner: a WordPress event that is removed once never comes back.
	 *
	 * @var array<int, string>
	 */
	public const RECURRING = array(
		'saldofest_daily_sync',
		'saldofest_daily_conflict_check',
		'saldofest_invoice_delivery_sweep',
		'saldofest_invoice_cache_warmup',
		'saldofest_daily_storage_sweep',
		'saldofest_daily_archive_check',
		'saldofest_monatsstand_nacht',
		'saldofest_rueckkanal',
	);

	/**
	 * The hooks that are planned per piece of work, and therefore need a
	 * finder: a queue with entries and no event waits forever.
	 *
	 * @var array<int, string>
	 */
	public const QUEUES = array(
		'saldofest_push_queue',
		'saldofest_settings_push',
		'saldofest_image_push_cron',
		'saldofest_invoice_issue_retry',
		'saldofest_invoice_gehalten_frei',
	);

	/**
	 * Unschedule every occurrence of every hook, whatever its arguments.
	 *
	 * `wp_clear_scheduled_hook()` would remove only the events scheduled with
	 * the same arguments (by default none), and the invoice retry carries the
	 * order id. Removing more than before needs a way back: `heal_queues()`.
	 */
	public static function clear_all(): void {
		foreach ( self::HOOKS as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}

	/**
	 * Whether ANY event is scheduled for this hook, whatever its arguments.
	 *
	 * `wp_next_scheduled( $hook )` answers for the empty argument list only.
	 * The cron array is one autoloaded option; reading it is cheap.
	 *
	 * @param string $hook Hook name.
	 */
	public static function has_any_event( string $hook ): bool {
		return null !== self::naechster( $hook );
	}

	/**
	 * The earliest event of a hook, whatever its arguments - or `null`.
	 *
	 * @param string $hook Hook name.
	 * @return int|null Unix time of the earliest event.
	 */
	public static function naechster( string $hook ): ?int {
		$cron = _get_cron_array();
		if ( ! is_array( $cron ) ) {
			return null;
		}
		$fruehester = null;
		foreach ( $cron as $zeit => $slot ) {
			if ( is_array( $slot ) && isset( $slot[ $hook ] ) && array() !== $slot[ $hook ] && ( null === $fruehester || (int) $zeit < $fruehester ) ) {
				$fruehester = (int) $zeit;
			}
		}
		return $fruehester;
	}

	/**
	 * How long an event may be overdue before WP-Cron is the suspect.
	 * `Zeitplan` judges every hook by it, and only after a second look.
	 *
	 * WP-Cron fires on page views. A quiet shop can be an hour late without
	 * anything being wrong; six hours late means nobody has visited and no
	 * server job runs - and in both cases nothing has been transmitted.
	 */
	public const OVERDUE_S = 21600;

	/**
	 * Re-plant every queue that holds work and has no event.
	 *
	 * Every `schedule()` in this plugin sits inside the work itself: an
	 * order arrives, so its queue is planned. A deactivation, a cleared cron
	 * array or a restored backup can leave work without an event, and only
	 * the next new order would end that state. This finder asks the other
	 * question. It reads each queue's own state and the cron array; the
	 * boot runs it in the admin and in WP-Cron, not on storefront requests.
	 */
	public static function heal_queues(): void {
		foreach ( self::QUEUES as $hook ) {
			if ( self::has_any_event( $hook ) ) {
				continue;
			}
			// One minute ahead, not now: an event in the past fires at once,
			// in the middle of the page being built.
			if ( 'saldofest_invoice_issue_retry' === $hook ) {
				foreach ( Invoice\RetryQueue::pending_orders() as $order_id ) {
					wp_schedule_single_event( time() + MINUTE_IN_SECONDS, $hook, array( $order_id, Invoice\InvoicesRepo::TYPE_INVOICE ) );
				}
				continue;
			}
			if ( self::queue_has_work( $hook ) ) {
				wp_schedule_single_event( time() + MINUTE_IN_SECONDS, $hook );
			}
		}
	}

	/**
	 * Whether the queue behind one hook is holding work - asked of the class
	 * that owns it, because what counts as work differs for each.
	 *
	 * @param string $hook Hook name.
	 */
	public static function queue_has_work( string $hook ): bool {
		switch ( $hook ) {
			case 'saldofest_push_queue':
				// Work that may not move plants no event; it would only leave every minute.
				return Sync\PushQueue::has_work() && Sync\PushQueue::kann_laufen();
			case 'saldofest_settings_push':
				return Sync\SettingsPush::has_work();
			case 'saldofest_image_push_cron':
				return Sync\ImagePush::has_work();
			case 'saldofest_invoice_issue_retry':
				return array() !== Invoice\RetryQueue::pending_orders();
			case 'saldofest_invoice_gehalten_frei':
				return Invoice\Haltestelle::has_work();
			default:
				return false;
		}
	}
}
