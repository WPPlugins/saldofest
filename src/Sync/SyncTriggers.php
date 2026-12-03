<?php
/**
 * Sync hook wiring (Blaupause 4.5 triggers).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Admin\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * (a) Every status transition that touches the booked set, in either
 * direction, plus trash, untrash, deletion and refund changes enqueue the
 * order; (b) daily checksum delta plus the 26-hour admin-load catch-up;
 * (c) settings saves push route 28.
 *
 * Befund K-2: only transitions INTO the booked set used to be reported, and
 * trash, deletion and a deleted refund were not wired at all. The service
 * went on booking what the shop had taken back, and the daily checksum
 * noticed the difference every day without ever being able to heal it -
 * because the very function that was supposed to heal it answered null.
 */
final class SyncTriggers {

	/**
	 * Register all hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status_changed' ), 10, 3 );
		// Befund A7-12: an order that is CORRECTED - the billing country, the
		// VAT id, the payment method, an added invoice number - changes the
		// booking and fired none of the hooks below. The month then differed
		// silently, and the daily delta could not see it either: its
		// checksum knew only count and sum. This hook fires on every save of
		// an order through WooCommerce's data store, on both order stores.
		add_action( 'woocommerce_update_order', array( self::class, 'on_updated' ), 10, 2 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refunded' ), 10, 2 );
		// A refund created by mistake and removed again stayed on the server
		// forever; the parent re-push replaces the whole refund set (4.6).
		add_action( 'woocommerce_refund_deleted', array( self::class, 'on_refund_deleted' ), 10, 2 );
		// LGP-1007-013: Scheitert die Rückzahlung beim Anbieter, löscht `wc_create_refund()` die eben gespeicherte
		// Erstattung mit `delete()` - ohne `woocommerce_refund_deleted`, das nur der Löschknopf auslöst. Vor JEDEM
		// Löschen eines Datenobjekts fragt WooCommerce diesen Filter; dort kennt die Erstattung ihre Bestellung noch.
		add_filter( 'woocommerce_pre_delete_order_refund', array( self::class, 'vor_erstattung_loeschen' ), 10, 2 );
		// Trash and untrash keep the row, so the id is enough - the snapshot
		// then carries 'trash' or the restored status.
		add_action( 'woocommerce_trash_order', array( self::class, 'on_trashed' ), 10, 1 );
		add_action( 'woocommerce_untrash_order', array( self::class, 'on_trashed' ), 10, 1 );
		// WordPress's own events as well, and not as belt-and-braces: with the
		// classic post store an order is trashed and deleted through
		// wp_trash_post()/wp_delete_post(), which never reach WooCommerce's
		// data store - so the three hooks above do not fire at all there.
		// Found by pushing to a real service and watching nothing happen.
		// Enqueueing twice is harmless: both queues deduplicate.
		add_action( 'trashed_post', array( self::class, 'on_trashed' ), 10, 1 );
		add_action( 'untrashed_post', array( self::class, 'on_trashed' ), 10, 1 );
		// Deletion is the one case where the id is worthless afterwards: the
		// payload has to be taken while the order still exists.
		add_action( 'woocommerce_before_delete_order', array( self::class, 'on_before_delete' ), 10, 2 );
		add_action( 'before_delete_post', array( self::class, 'on_before_delete_post' ), 10, 1 );
		add_action( PushQueue::CRON_HOOK, array( PushQueue::class, 'process' ) );
		add_action( DailySync::CRON_HOOK, array( DailySync::class, 'on_cron' ) );
		// Paket 2, Schritt 5.9 (LGP-5153-001): die Netzarbeit nach einer Seite, wenn der Server die Antwort nicht vorher
		// beenden kann.
		add_action( DailySync::NACHLAUF_HOOK, array( DailySync::class, 'nachlauf' ) );
		// Befund A10-05: `saldofest_daily_sync` war der EINZIGE wiederkehrende Haken
		// ohne Boot-Planer. Geplant wurde er allein beim Verbinden; ein
		// Deaktivieren und Reaktivieren beendete den Tagesabgleich damit
		// dauerhaft und still - und mit ihm die Heilung, auf die A10-03,
		// A10-04 und A04-01 verweisen, und die einzige Quelle von R11.
		// Gepflanzt wird er - wie die fuenf anderen - bei `init` durch
		// `Plugin::ensure_schedules()` ([584], O-4-017): `wp_schedule_event`
		// fragt `wp_get_schedules`, und WooCommerce uebersetzt darin seine
		// Intervallnamen; auf `plugins_loaded` ist das zu frueh.
		add_action( 'saldofest_settings_updated', array( self::class, 'on_settings_updated' ) );
		add_action( SettingsPush::CRON_HOOK, array( SettingsPush::class, 'push' ) );
		// Paket 2, Schritt 5.2: Hebt eine Antwort einen Haltezustand auf, warten die Sender nicht die Stunde ab.
		add_action( Leitung::FREI, array( self::class, 'on_leitung_frei' ) );
		// Paket 2, Schritt 5.2: EIN Hinweis der Leitung statt der Hinweise jedes Weges (Zustandsliste G4).
		\Saldofest\Plugin::notice( array( \Saldofest\Admin\Leitungshinweis::class, 'hinweis' ) );
		// Befund A7-7: a settings push the server refuses leaves the app
		// booking with values the merchant no longer sees on this screen.
		\Saldofest\Plugin::notice( array( SettingsPush::class, 'maybe_notice' ) );
		Guard::post( 'saldofest_dismiss_pushfail', array( PushQueue::class, 'dismiss_notice' ), 'abgleich' );
		Guard::post( 'saldofest_retry_blocked', array( PushQueue::class, 'retry_blocked' ), 'abgleich' );
		// LGP-0225-004 (Schritt 5.3): eine abgelehnte Einstellung noch einmal senden.
		Guard::post( 'saldofest_settings_resend', array( SettingsPush::class, 'erneut_senden' ), 'einstellungen' );
	}

	/**
	 * Push trigger for an ordinary edit (Befund A7-12).
	 *
	 * Only for orders that are actually synced: a draft, a cart or an order
	 * in a status the service never sees would otherwise fill the queue with
	 * rows the push discards again. The queue deduplicates, so a save that
	 * also changed the status enqueues once, not twice.
	 *
	 * LGP-0225-020: WooCommerce gibt die Bestellung mit - im Bezahlvorgang wird sie mehrfach gespeichert, und jedes
	 * Speichern lud sie hier noch einmal aus der Datenbank.
	 *
	 * @param int   $order_id Order id.
	 * @param mixed $order    Die gespeicherte Bestellung, wenn WooCommerce sie mitgibt.
	 */
	public static function on_updated( int $order_id, $order = null ): void {
		$order = $order instanceof \WC_Order ? $order : wc_get_order( $order_id );
		// Paket 3 (LGP-0226-016): Ein Abo erbt von WC_Order und feuert denselben Haken - es ist keine Bestellung.
		if ( ! $order instanceof \WC_Order || ! OrderPush::ist_bestellung( $order ) ) {
			return;
		}
		if ( ! in_array( $order->get_status(), OrderPush::SYNC_STATUSES, true ) ) {
			return;
		}
		PushQueue::enqueue( $order_id );
	}

	/**
	 * Push trigger (a): the primary order sync hook. A transition counts when
	 * EITHER end of it is in the booked set - leaving it is exactly the
	 * message the service needs.
	 *
	 * @param int    $order_id   Order id.
	 * @param string $old_status Previous status.
	 * @param string $new_status New status.
	 */
	public static function on_status_changed( int $order_id, string $old_status, string $new_status ): void {
		if ( QueuePolicy::should_enqueue_transition( $old_status, $new_status ) ) {
			PushQueue::enqueue( $order_id );
		}
	}

	/**
	 * Refunds re-push their parent order (the snapshot carries refunds).
	 *
	 * @param int $order_id  Parent order id.
	 * @param int $refund_id Refund id (unused - part of the snapshot).
	 */
	public static function on_refunded( int $order_id, int $refund_id ): void {
		unset( $refund_id );
		PushQueue::enqueue( $order_id );
	}

	/**
	 * A deleted refund re-pushes its parent: the service replaces the whole
	 * refund set of an order on every upsert, so the removal travels with it.
	 *
	 * @param int $refund_id Refund id (unused).
	 * @param int $order_id  Parent order id.
	 */
	public static function on_refund_deleted( $refund_id, $order_id ): void {
		unset( $refund_id );
		PushQueue::enqueue( (int) $order_id );
	}

	/**
	 * Bevor WooCommerce eine Erstattung löscht - auf welchem Weg auch immer -, wird ihre Bestellung eingereiht. Die
	 * Warteschlange liest sie erst später, nach dem Löschen, und überträgt den Satz Erstattungen ohne sie (LGP-1007-013).
	 *
	 * @param mixed $pruefen    Was ein früherer Filter entschieden hat; `null` heißt: es wird gelöscht.
	 * @param mixed $erstattung Die Erstattung.
	 * @return mixed Unverändert - der Filter entscheidet nichts.
	 */
	public static function vor_erstattung_loeschen( $pruefen, $erstattung ) {
		if ( null === $pruefen && is_a( $erstattung, 'WC_Order_Refund' ) && $erstattung->get_parent_id() > 0 ) {
			PushQueue::enqueue( (int) $erstattung->get_parent_id() );
		}
		return $pruefen;
	}

	/**
	 * Trashing and untrashing both re-push the order; the snapshot carries
	 * the status the order has afterwards.
	 *
	 * @param int $order_id Order id (or post id for the classic store).
	 */
	public static function on_trashed( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order ) {
			PushQueue::enqueue( (int) $order_id );
		}
	}

	/**
	 * Final deletion: take the tombstone now and carry it (Befund K-2). By the
	 * time the queue drains, wc_get_order() answers false and an id-based
	 * entry would be silently dropped - which is how a deleted order stayed
	 * booked on the server. Seit Paket 2, Schritt 5.8a ist der Grabstein nur
	 * die Kennung, und ein Entwurf hinterlässt keinen (LGP-0431-001).
	 *
	 * @param int   $order_id Order id (unused - the object carries it).
	 * @param mixed $order    The order about to be deleted.
	 */
	public static function on_before_delete( $order_id, $order = null ): void {
		unset( $order_id );
		// A refund is a WC_Abstract_Order, never a WC_Order, so this hook can
		// only ever see a real order here - a removed refund travels through
		// its parent (on_refund_deleted).
		if ( $order instanceof \WC_Order ) {
			self::grabstein( $order );
		}
	}

	/**
	 * Den Grabstein einer Bestellung vormerken - keinen für einen Entwurf.
	 *
	 * @param \WC_Order $order Die Bestellung, die gleich gelöscht wird.
	 */
	private static function grabstein( \WC_Order $order ): void {
		$grabstein = OrderPush::grabstein( $order );
		if ( null !== $grabstein ) {
			PushQueue::enqueue_tombstone( $grabstein['id'], $grabstein['monat'], $grabstein['marke'] );
		}
	}

	/**
	 * The same as on_before_delete, for the classic post store: WordPress
	 * deletes the post and WooCommerce's own delete hook never fires.
	 *
	 * @param int $post_id Post id.
	 */
	public static function on_before_delete_post( $post_id ): void {
		$order = wc_get_order( (int) $post_id );
		if ( $order instanceof \WC_Order ) {
			self::grabstein( $order );
		}
	}

	/**
	 * Die Leitung ist wieder frei (`Leitung::FREI`): Wer Arbeit hat, sendet bald - nicht erst nach der Stunde, die er im
	 * Haltezustand gewartet hätte. Ein Händler, der den Tarif gewählt hat und den Reiter öffnet, sieht die Übertragung
	 * damit binnen Minuten weiterlaufen (Zustandsliste §5.6).
	 */
	public static function on_leitung_frei(): void {
		PushQueue::nach_freigabe();
		if ( SettingsPush::has_work() ) {
			SettingsPush::schedule( 10 );
		}
		ImagePush::nach_freigabe();
	}

	/**
	 * Route-28 push after each settings save (debounced via single event).
	 */
	public static function on_settings_updated(): void {
		// Befund A10-02: hier wird nur EIN EREIGNIS geplant; gesendet wird in
		// `SettingsPush::push()`, und das fragt weiterhin `connected()`. Ohne
		// den Unterschied verlor ein Shop mit unlesbarem Token die
		// Einstellungsaenderung, statt sie nachzureichen.
		if ( ! Connection::enrolled() ) {
			return;
		}
		SettingsPush::schedule( 10 );
	}
}
