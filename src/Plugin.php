<?php
/**
 * Plugin bootstrap: menu, notices, migrations (Blaupause 3.3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

use Saldofest\Admin\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the admin surface. All UI uses WP admin conventions - no own design
 * system in wp-admin (Blaupause 3.3).
 */
final class Plugin {

	public const PAGE_SLUG  = 'saldofest';
	public const CAPABILITY = 'manage_woocommerce';

	/**
	 * The stronger gate, for the few actions that are not shop work.
	 *
	 * Exporting is shop work, so shop managers may do it (Blaupause 7.7).
	 * Connecting the shop to a paid subscription, revoking this shop's access
	 * at the service (its data there stays), and switching on invoices that
	 * go to real customers bind the business; a shop manager should not be
	 * able to do them from a tab given for bookkeeping.
	 */
	public const CAPABILITY_ACCOUNT = 'manage_options';

	/**
	 * WooCommerce's own capabilities for its edit forms, which the plugin adds fields to: an order and a product. The
	 * hooks that save those fields check them again before they read a field.
	 */
	public const CAPABILITY_ORDERS   = 'edit_shop_orders';
	public const CAPABILITY_PRODUCTS = 'edit_products';

	/**
	 * Options read on every request. Primed in one query at boot, because
	 * they are stored without autoload and would otherwise cost one query
	 * each.
	 *
	 * @var array<int, string>
	 */
	public const START_OPTIONEN = array(
		'saldofest_schema_version',
		'saldofest_installation',
		'saldofest_invoice_settings',
		'saldofest_connection',
		'saldofest_zeitplan_verdacht',
		'saldofest_archiv_beobachtet',
	);

	/**
	 * Marker: this shop has had invoices to watch. Set when the archive
	 * check is first planned, kept across deactivation, so the check comes
	 * back after a reactivation even with the invoice module switched off.
	 */
	public const ARCHIV_BEOBACHTET = 'saldofest_archiv_beobachtet';

	/**
	 * Notice callbacks registered through `notice()`.
	 *
	 * @var array<int, callable>
	 */
	private static array $hinweise = array();

	/**
	 * Whether the one `admin_notices` handler is attached.
	 *
	 * @var bool
	 */
	private static bool $hinweise_angemeldet = false;

	/**
	 * Register an admin notice - the only way into `admin_notices`.
	 *
	 * The lock sits here: a notice shows only on a screen that concerns this
	 * plugin (`on_our_screen()`), never on the post editor, the media library
	 * or a foreign settings page. A notice may be narrower than that; it may
	 * not be wider. `AdminNoticeReachTest` keeps every other file from
	 * registering a notice of its own.
	 *
	 * All notices are printed by one handler, so the dashboard and the plugin
	 * list can get one summary box instead of a stack of boxes.
	 *
	 * @param callable $hinweis Prints the notice.
	 */
	public static function notice( callable $hinweis ): void {
		self::$hinweise[] = $hinweis;
		if ( self::$hinweise_angemeldet ) {
			return;
		}
		self::$hinweise_angemeldet = true;
		add_action(
			'admin_notices',
			static function (): void {
				if ( ! self::on_our_screen() ) {
					return;
				}
				Typografie::drucken( static fn() => self::hinweise_ausgeben() );
			}
		);
	}

	/**
	 * Does this screen concern us? Our own tabs, the plugin list and the
	 * dashboard - a fourth screen would be a decision and belongs here.
	 */
	public static function on_our_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen ) {
			return false;
		}
		return in_array( $screen->id, array( 'plugins', 'dashboard' ), true )
			|| false !== strpos( (string) $screen->id, self::PAGE_SLUG );
	}

	/**
	 * Register a notice of the network administration - the only way into `network_admin_notices`.
	 *
	 * The same lock as `notice()`, for the network: only the network dashboard, its sites list and its plugin list
	 * (`on_our_network_screen()`), never every network screen (Guideline 11 of the plugin directory). A network notice
	 * that does not resolve itself also carries a way to dismiss it.
	 *
	 * @param callable $hinweis Prints the notice.
	 */
	public static function netzwerk_notice( callable $hinweis ): void {
		add_action(
			'network_admin_notices',
			static function () use ( $hinweis ): void {
				if ( ! self::on_our_network_screen() ) {
					return;
				}
				Typografie::drucken( $hinweis );
			}
		);
	}

	/**
	 * Does this network screen concern us? The network dashboard, the sites list (where a site is deleted) and the
	 * network plugin list.
	 */
	public static function on_our_network_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen ) {
			return false;
		}
		return in_array( $screen->id, array( 'dashboard-network', 'sites-network', 'plugins-network' ), true );
	}

	/**
	 * Is this the dashboard or the plugin list - a screen the merchant opened for something else? There notices are
	 * collected into one box, and a request for a subscription does not stand at all (Guideline 11).
	 */
	public static function auf_fremder_seite(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && in_array( $screen->id, array( 'plugins', 'dashboard' ), true );
	}

	/**
	 * Print the registered notices.
	 *
	 * On our own tabs each notice stands on its own, with its buttons. On
	 * the dashboard and the plugin list, where the merchant came for
	 * something else, two or more notices become one box: an ordered list
	 * (errors first), one sentence each, and a link to the tab that has the
	 * details and the buttons.
	 */
	private static function hinweise_ausgeben(): void {
		$fremd = self::auf_fremder_seite();
		if ( ! $fremd ) {
			foreach ( self::$hinweise as $hinweis ) {
				$hinweis();
			}
			return;
		}
		// Each notice escapes what it prints; collecting runs as the handler of the plugin's one output buffer, so nothing
		// is printed a second time. The buffer is opened and closed inside `Ausgabepuffer::durch()`.
		Ausgabepuffer::durch(
			array( self::class, 'sammeln' ),
			static function (): void {
				foreach ( self::$hinweise as $hinweis ) {
					$hinweis();
				}
			}
		);
	}

	/**
	 * The notices of one screen, collected: unchanged if there is at most
	 * one box, otherwise one summary box.
	 *
	 * @param string $html Everything the notice callbacks printed.
	 */
	public static function sammeln( string $html ): string {
		$kaesten = self::kaesten( $html );
		if ( count( $kaesten ) < 2 ) {
			return $html;
		}
		return self::sammel_kasten( $kaesten );
	}

	/**
	 * Split printed notices into boxes, each with its tone, its first
	 * sentence as plain text and the tab it leads to.
	 *
	 * The tab comes from a `data-sf-weg` attribute on the box, else from the
	 * first link into the plugin page, else it is the export tab.
	 *
	 * @param string $html Printed notices.
	 * @return array<int, array{ton: string, satz: string, weg: string}>
	 */
	public static function kaesten( string $html ): array {
		$teile = preg_split( '/(?=<div class="notice\b)/', $html, -1, PREG_SPLIT_NO_EMPTY );
		$aus   = array();
		foreach ( (array) $teile as $teil ) {
			$teil = (string) $teil;
			if ( 1 !== preg_match( '/^<div class="notice\b[^"]*"/', $teil, $kopf ) ) {
				continue;
			}
			$ton = 'info';
			if ( 1 === preg_match( '/\bnotice-(error|warning|info|success)\b/', $kopf[0], $treffer ) ) {
				$ton = 'success' === $treffer[1] ? 'info' : $treffer[1];
			}
			$satz = self::erster_satz( $teil );
			if ( '' === $satz ) {
				continue;
			}
			$aus[] = array(
				'ton'  => $ton,
				'satz' => $satz,
				'weg'  => self::weg_des_kastens( $teil ),
			);
		}
		return $aus;
	}

	/**
	 * The text of the first paragraph of a box, without its buttons,
	 * forms, scripts and links that act (admin-post).
	 *
	 * @param string $teil HTML of one box.
	 */
	private static function erster_satz( string $teil ): string {
		$ohne = (string) preg_replace(
			array(
				'#<script\b.*?</script>#is',
				'#<form\b.*?</form>#is',
				'#<button\b.*?</button>#is',
				'#<a\b[^>]*?(?:\bbutton\b|admin-post\.php)[^>]*>.*?</a>#is',
			),
			'',
			$teil
		);
		$text = 1 === preg_match( '#<p\b[^>]*>(.*?)</p>#is', $ohne, $absatz ) ? $absatz[1] : $ohne;
		$text = html_entity_decode( (string) preg_replace( '/<[^>]*>/', '', $text ), ENT_QUOTES, 'UTF-8' );
		$text = (string) preg_replace( '/\s+([,.;:])/u', '$1', (string) preg_replace( '/\s+/u', ' ', $text ) );
		return trim( $text );
	}

	/**
	 * The tab a box leads to.
	 *
	 * @param string $teil HTML of one box.
	 */
	private static function weg_des_kastens( string $teil ): string {
		if ( 1 === preg_match( '/^<div[^>]*\bdata-sf-weg="([a-z]+)"/', $teil, $treffer ) ) {
			return $treffer[1];
		}
		if ( 1 === preg_match( '/href="[^"]*page=' . self::PAGE_SLUG . '(?:&amp;|&)tab=([a-z]+)/', $teil, $treffer ) ) {
			return $treffer[1];
		}
		return 'export';
	}

	/**
	 * The summary box.
	 *
	 * @param array<int, array{ton: string, satz: string, weg: string}> $kaesten At least two boxes.
	 */
	private static function sammel_kasten( array $kaesten ): string {
		$rang = array(
			'error'   => 0,
			'warning' => 1,
			'info'    => 2,
		);
		$nr   = array_keys( $kaesten );
		usort(
			$nr,
			static fn( int $a, int $b ): int => array( $rang[ $kaesten[ $a ]['ton'] ] ?? 2, $a ) <=> array( $rang[ $kaesten[ $b ]['ton'] ] ?? 2, $b )
		);
		$reiter = Admin\AdminPage::tabs();
		$ton    = $kaesten[ $nr[0] ]['ton'];
		$aus    = '<div class="notice notice-' . esc_attr( $ton ) . '" lang="de" data-sf-notice="sammlung"><p><strong>' . esc_html(
			sprintf(
				/* translators: %s: number of notices */
				_n( 'Saldofest: %s Hinweis braucht Ihre Aufmerksamkeit.', 'Saldofest: %s Hinweise brauchen Ihre Aufmerksamkeit.', count( $kaesten ), 'saldofest' ),
				Format::count( count( $kaesten ) )
			)
		) . '</strong></p><ol>';
		foreach ( $nr as $i ) {
			$weg  = isset( $reiter[ $kaesten[ $i ]['weg'] ] ) ? $kaesten[ $i ]['weg'] : 'export';
			$aus .= '<li>' . esc_html( $kaesten[ $i ]['satz'] ) . ' <a href="' . esc_url( Admin\AdminPage::url( $weg ) ) . '">' . esc_html(
				sprintf(
					/* translators: %s: name of a Saldofest tab, e.g. Abgleich */
					__( 'Zum Bereich „%s“', 'saldofest' ),
					$reiter[ $weg ]
				)
			) . '</a></li>';
		}
		return $aus . '</ol></div>';
	}

	/**
	 * Plant every missing recurrence, at `init`, and only those this shop
	 * needs: what `needed_schedules()` does not name is unscheduled. The
	 * planner runs on every `init`, so a hook comes back the moment its
	 * condition holds again.
	 */
	public static function ensure_schedules(): void {
		$archiv    = Cron::has_any_event( 'saldofest_daily_archive_check' ) || '1' === (string) get_option( self::ARCHIV_BEOBACHTET, '' );
		$gebraucht = self::needed_schedules(
			Invoice\InvoiceSettings::active(),
			$archiv,
			Sync\Connection::enrolled() || Sync\Connection::disconnected()
		);
		if ( in_array( 'saldofest_daily_archive_check', $gebraucht, true ) && '1' !== (string) get_option( self::ARCHIV_BEOBACHTET, '' ) ) {
			update_option( self::ARCHIV_BEOBACHTET, '1', false );
		}
		$planer = array(
			'saldofest_daily_storage_sweep'    => array( Export\StorageSweep::class, null ),
			'saldofest_monatsstand_nacht'      => array( Monatsstand\Antrieb::class, null ),
			'saldofest_invoice_cache_warmup'   => array( Invoice\CacheWarmup::class, 'unschedule' ),
			'saldofest_daily_archive_check'    => array( Invoice\ArchiveIntegrity::class, 'unschedule' ),
			'saldofest_daily_conflict_check'   => array( Invoice\ConflictDetection::class, 'unschedule' ),
			'saldofest_invoice_delivery_sweep' => array( Invoice\DeliverySweep::class, 'unschedule' ),
			'saldofest_daily_sync'             => array( Sync\DailySync::class, 'unschedule' ),
			'saldofest_rueckkanal'             => array( Sync\Rueckkanal::class, 'unschedule' ),
		);
		foreach ( $planer as $hook => $paar ) {
			list( $klasse, $abbestellen ) = $paar;
			if ( in_array( $hook, $gebraucht, true ) ) {
				$klasse::ensure_scheduled();
				continue;
			}
			if ( null !== $abbestellen ) {
				$klasse::$abbestellen();
			}
		}
	}

	/**
	 * Which recurring hooks this shop needs.
	 *
	 * A scheduled run that only checks a switch and leaves still costs: WP-Cron
	 * fires on page views, and the shop's event list shows a free plugin with
	 * daily jobs for features that are off. So:
	 *
	 *   - The archive check (and the delivery sweep) do NOT depend on the
	 *     invoice module: issued invoices are records under § 147 AO and keep
	 *     being checked after the module is switched off. Whether there are
	 *     any is answered by a marker set when the check is first planned,
	 *     not by counting the invoice table on every request.
	 *   - The daily sync and the hourly report depend on having an account,
	 *     connected or not: a shop whose key cannot be read any more is not
	 *     connected, and its daily run is what tells it so.
	 *   - The storage sweep and the nightly month computation belong to the
	 *     free export and always run.
	 *
	 * Pure, so the decision can be built in a test.
	 *
	 * @param bool $invoice_active  Whether the invoice module is on.
	 * @param bool $archive_watched Whether the archive check was ever planned.
	 * @param bool $has_account     Whether there is an account at the service, also a disconnected one.
	 * @return string[] The hooks that belong planned.
	 */
	public static function needed_schedules( bool $invoice_active, bool $archive_watched, bool $has_account ): array {
		$hooks = array( 'saldofest_daily_storage_sweep', 'saldofest_monatsstand_nacht' );
		if ( $invoice_active ) {
			$hooks[] = 'saldofest_invoice_cache_warmup';
			$hooks[] = 'saldofest_daily_conflict_check';
		}
		if ( $invoice_active || $archive_watched ) {
			$hooks[] = 'saldofest_daily_archive_check';
			// An invoice not yet delivered when the module went off is issued
			// and belongs to its buyer; a switched-off module issues no new ones.
			$hooks[] = 'saldofest_invoice_delivery_sweep';
		}
		if ( $has_account ) {
			$hooks[] = 'saldofest_daily_sync';
			$hooks[] = 'saldofest_rueckkanal';
		}
		sort( $hooks );
		return $hooks;
	}

	/**
	 * Whether this request re-plants queues that hold work but have no event.
	 *
	 * Only in the admin (including admin-post and admin-ajax) and in WP-Cron:
	 * a storefront request must not pay for it, and a queue without an event
	 * is found the next time anyone opens the admin or cron runs.
	 *
	 * @param bool $verwaltung Admin request.
	 * @param bool $zeitplan   WP-Cron request.
	 */
	public static function heilt_warteschlangen( bool $verwaltung, bool $zeitplan ): bool {
		return $verwaltung || $zeitplan;
	}

	/**
	 * Hook everything (called from the main file once WooCommerce is there).
	 */
	public static function boot(): void {
		if ( function_exists( 'wp_prime_option_caches' ) ) {
			wp_prime_option_caches( self::START_OPTIONEN );
		}
		// The schema check runs on `init` too, not only on `admin_init`: a
		// shop whose first request after an update is a checkout would
		// otherwise issue an invoice against the previous schema.
		add_action( 'init', array( Install::class, 'maybe_migrate' ), 1 );
		// The installation record, and the first deviation of an address -
		// early, and never on a screen.
		add_action( 'init', array( Installation::class, 'beobachten' ), 2 );
		// Recurrences are planted at `init`, not on `plugins_loaded`:
		// `wp_schedule_event` asks `wp_get_schedules`, and WooCommerce
		// translates its interval names in that filter, which WordPress
		// reports as too early before `after_setup_theme`.
		add_action( 'init', array( self::class, 'ensure_schedules' ), 5 );
		add_action( 'admin_init', array( Install::class, 'maybe_migrate' ) );
		// After an update, "plugin too old" is checked again at once.
		add_action( 'admin_init', array( Install::class, 'fassung_pruefen' ) );
		// Re-seal a token under the plugin's own key as soon as there is one.
		add_action( 'admin_init', array( Sync\Connection::class, 'versiegelung_auffrischen' ) );
		add_action( 'admin_menu', array( self::class, 'register_menu' ), 60 );
		self::notice( array( self::class, 'activation_notice' ) );
		self::notice( array( self::class, 'missing_extensions_notice' ) );
		self::notice( array( self::class, 'innodb_notice' ) );
		self::notice( array( Monatsstand\Hochlader::class, 'hinweis' ) );
		self::notice( array( Sync\Rueckkanal::class, 'hinweis' ) );
		// `SALDOFEST_API_URL` may be overridden on purpose (a test stand points
		// it at a local instance); the deviation must be visible.
		self::notice( array( Sync\Client::class, 'origin_notice' ) );
		self::notice( array( Admin\AppAdresse::class, 'hinweis' ) );
		self::notice( array( self::class, 'export_reminder_notice' ) );
		self::notice( array( self::class, 'geaendert_notice' ) );
		add_action( 'admin_init', array( Sync\Client::class, 'note_origin' ) );
		add_action( 'admin_init', array( Admin\AppAdresse::class, 'notiere' ) );
		// The installation reads its stored address once per request; a
		// change of the site address in the same request takes effect at once.
		add_action( 'update_option_home', array( Installation::class, 'vergessen' ), 10, 0 );
		Guard::post( 'saldofest_dismiss_notice', array( self::class, 'dismiss_notice' ), 'export' );
		Admin\WizardActions::register();
		Admin\ExportActions::register();
		Admin\ExportFortschritt::register();
		Admin\AdminPage::register();
		Admin\InvoiceActions::register();
		Admin\SupportActions::register();
		Admin\SiteHealth::register();
		Admin\AbgleichActions::register();
		Admin\VerbindenActions::register();
		Admin\InstallationHinweis::register();
		Admin\UpdateHinweis::register();
		Admin\GutscheinFeld::register();
		Admin\MengeneinheitFeld::register();
		Admin\Steuerbefreiung::register();
		Download::register();
		Export\Anonymisierung::register();
		Export\Erstattungsweg::register();
		Invoice\Delivery::register();
		Invoice\CustomerDownload::register();
		Invoice\RefundNotice::register();
		Invoice\Datenschutz::register();
		Invoice\Netzwerk::register();
		Invoice\RetryQueue::register();
		Invoice\Haltestelle::register();
		Invoice\CacheWarmup::register();
		Invoice\ArchiveIntegrity::register();
		Zeitplan::register();
		Invoice\Triggers::register();
		Invoice\ConflictDetection::register();
		Export\StorageSweep::register();
		Sync\SyncTriggers::register();
		Monatsstand\Aenderungen::register();
		Monatsstand\Antrieb::register();
		Monatsstand\Hochlader::register();
		Sync\Rueckkanal::register();
		Sync\ImagePush::register();
		// The service asks back at the shop address when a connection is approved.
		Sync\Besitznachweis::register();
		// A queue can hold work and have no event - after a deactivation, a
		// restored backup or a cleared cron array. The finder plants it again,
		// in the admin and in WP-Cron; a storefront request does not pay for it.
		if ( self::heilt_warteschlangen( function_exists( 'is_admin' ) && is_admin(), function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			Cron::heal_queues();
		}

		// The two lines under the plugin name in the plugin list. Both on the
		// general filters: the per-file `plugin_action_links_{$file}` would need
		// `plugin_basename()` at boot, which the unit suite does not have; both
		// callbacks compare the file name themselves.
		add_filter( 'plugin_action_links', array( self::class, 'plugin_action_links' ), 10, 2 );
		add_filter( 'plugin_row_meta', array( self::class, 'plugin_row_meta' ), 10, 2 );
	}

	/**
	 * One link in the plugin list, the one that is next: "Einrichten" before
	 * the setup, "Einstellungen" after it. The filter runs for every row, so
	 * it compares the file name first.
	 *
	 * @param array<int, string> $links WordPress' own links (Deaktivieren, Loeschen).
	 * @param string             $datei The plugin file of this row.
	 * @return array<int, string>
	 */
	public static function plugin_action_links( $links, $datei = '' ): array {
		if ( plugin_basename( SALDOFEST_FILE ) !== $datei || ! current_user_can( self::CAPABILITY ) ) {
			return (array) $links;
		}
		$eingerichtet = Settings::wizard_done();
		$url          = admin_url(
			'admin.php?page=' . self::PAGE_SLUG . '&tab=' . ( $eingerichtet ? 'einstellungen' : 'export' )
		);
		$text         = $eingerichtet
			? __( 'Einstellungen', 'saldofest' )
			: __( 'Einrichten', 'saldofest' );
		array_unshift(
			$links,
			'<a href="' . esc_url( $url ) . '">' . esc_html( Typografie::text( $text ) ) . '</a>'
		);
		return (array) $links;
	}

	/**
	 * The right column of the same row: one entry, the way to "Hilfe &
	 * Diagnose". No rating request and no advert for the paid service - the
	 * plugin list is the merchant's list of tools. The filter runs for every
	 * row, so it compares the file name first.
	 *
	 * @param array<int, string> $links The existing meta links.
	 * @param string             $datei The plugin file of this row.
	 * @return array<int, string>
	 */
	public static function plugin_row_meta( $links, $datei ): array {
		if ( plugin_basename( SALDOFEST_FILE ) !== $datei || ! current_user_can( self::CAPABILITY ) ) {
			return (array) $links;
		}
		$links   = (array) $links;
		$links[] = '<a href="'
			. esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=hilfe' ) ) . '">'
			. esc_html( Typografie::text( __( 'Hilfe & Diagnose', 'saldofest' ) ) ) . '</a>';
		return $links;
	}

	/**
	 * "Juli 2026 ist abgeschlossen" - the one reminder of the free plugin.
	 *
	 * Unobtrusive on purpose: only on our screens, only for closed months
	 * that have something to book and no batch yet, only after the setup
	 * (before it the activation notice leads), not for a connected shop (the
	 * service closes and delivers its month), dismissable up to the months it
	 * showed, and an info, not a warning - nothing is broken, something is
	 * ready. Which months, and what that costs: `Export\MonateOhneStapel`.
	 * The export tab names the same months itself, under its selection, so
	 * the notice stays off there.
	 */
	public static function export_reminder_notice(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		if ( ! Settings::wizard_done() ) {
			return;
		}
		if ( Sync\Connection::connected() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab is shown, read only.
		if ( isset( $_GET['tab'] ) && 'export' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) {
			return;
		}
		$offen = Export\MonateOhneStapel::liste( (string) get_option( 'saldofest_export_reminder_dismissed', '' ) );
		if ( array() === $offen ) {
			return;
		}
		self::erinnerung_ausgeben( $offen );
	}

	/**
	 * The reminder box for the closed months without a batch.
	 *
	 * The button leads to the oldest month: batches are worked off in order,
	 * and after it the reminder names the rest by itself. "Ausblenden"
	 * carries the newest month the box names, and only a month after it
	 * brings the reminder back - the click acknowledges what the merchant
	 * saw, not whatever is the latest closed month at the moment of the
	 * click (a box rendered on the last of the month and clicked after
	 * midnight would otherwise hide a month nobody has seen yet).
	 *
	 * @param array<int, string> $offen YYYY-MM, oldest first, at least one.
	 */
	public static function erinnerung_ausgeben( array $offen ): void {
		$saetze      = self::erinnerung_saetze( $offen );
		$export_url  = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=export&sf_period=' . rawurlencode( (string) reset( $offen ) ) );
		$dismiss_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=saldofest_dismiss_notice&sf_notice=export-reminder&sf_monat=' . rawurlencode( (string) end( $offen ) ) ),
			'saldofest_dismiss_notice'
		);
		echo '<div class="notice notice-info" lang="de" data-sf-notice="export-reminder"><p>';
		echo '<strong>' . esc_html( $saetze['kopf'] ) . '</strong> ' . esc_html( $saetze['satz'] );
		echo ' <a class="button button-primary" style="margin-left:8px" href="' . esc_url( $export_url ) . '">';
		echo esc_html( $saetze['knopf'] ) . '</a>';
		echo ' <a href="' . esc_url( $dismiss_url ) . '">' . esc_html( $saetze['ausblenden'] ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * The words of the reminder box.
	 *
	 * One month keeps the sentences it always had. Up to three are named
	 * together; more are counted, with the oldest and the newest - a list of
	 * twenty months is no sentence. With several months the button names the
	 * month it leads to.
	 *
	 * @param array<int, string> $offen YYYY-MM, oldest first, at least one.
	 * @return array{kopf: string, satz: string, knopf: string, ausblenden: string}
	 */
	public static function erinnerung_saetze( array $offen ): array {
		$offen = array_values( $offen );
		if ( count( $offen ) < 2 ) {
			return array(
				'kopf'       => sprintf(
					/* translators: %s: month label like "Juli 2026" */
					__( '%s ist abgeschlossen.', 'saldofest' ),
					Format::month_label( (string) ( $offen[0] ?? '' ) )
				),
				'satz'       => __( 'Für diesen Monat gibt es noch keinen Buchungsstapel.', 'saldofest' ),
				'knopf'      => __( 'Buchungsstapel erstellen', 'saldofest' ),
				'ausblenden' => __( 'Diesen Monat ausblenden', 'saldofest' ),
			);
		}
		$wenige = count( $offen ) <= 3;
		return array(
			'kopf'       => $wenige
				? sprintf(
					/* translators: %s: two or three month labels, e.g. "August 2026 und September 2026" */
					__( '%s sind abgeschlossen.', 'saldofest' ),
					Format::enumerate( array_map( array( Format::class, 'month_label' ), $offen ) )
				)
				: sprintf(
					/* translators: %s: number of closed months without a batch, always more than three */
					__( '%s abgeschlossene Monate haben noch keinen Buchungsstapel.', 'saldofest' ),
					Format::count( count( $offen ) )
				),
			'satz'       => $wenige
				? __( 'Für diese Monate gibt es noch keinen Buchungsstapel.', 'saldofest' )
				: sprintf(
					/* translators: 1: label of the oldest month, 2: label of the newest month */
					__( 'Der älteste ist %1$s, der jüngste %2$s.', 'saldofest' ),
					Format::month_label( (string) $offen[0] ),
					Format::month_label( (string) $offen[ count( $offen ) - 1 ] )
				),
			'knopf'      => Admin\ExportPage::knopf_text( (string) $offen[0] ),
			'ausblenden' => __( 'Diese Monate ausblenden', 'saldofest' ),
		);
	}

	/**
	 * The reminder about exported months that changed after their run - by a
	 * later cancellation, a correction, or an invoice issued after the run.
	 *
	 * Same rules as the month reminder: our screens only, after the setup,
	 * not for a connected shop (the service reports the changed month), and
	 * dismissable until the list changes. The export tab shows the same
	 * lines itself, so the notice stays off there.
	 */
	public static function geaendert_notice(): void {
		if ( ! current_user_can( self::CAPABILITY ) || ! Settings::wizard_done() || Sync\Connection::connected() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which tab is shown, read only.
		if ( isset( $_GET['tab'] ) && 'export' === sanitize_key( wp_unslash( $_GET['tab'] ) ) ) {
			return;
		}
		$lage      = self::geaendert_lage();
		$stornos   = $lage['stornos'];
		$geaendert = $lage['geaendert'];
		if ( array() === $geaendert || (string) get_option( 'saldofest_geaendert_ausgeblendet', '' ) === $lage['signatur'] ) {
			return;
		}
		$dismiss_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=saldofest_dismiss_notice&sf_notice=geaendert' ),
			'saldofest_dismiss_notice'
		);
		echo '<div class="notice notice-warning" lang="de" data-sf-notice="geaendert" data-sf-weg="export">';
		Admin\ExportPage::render_geaenderte( $geaendert );
		Admin\ExportPage::render_stornos( $stornos );
		echo '<p><a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Diesen Hinweis ausblenden, bis sich wieder ein Monat ändert', 'saldofest' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * What the reminder shows and how dismissing recognises it - one place
	 * for both: changed months, months whose batch holds an invoice cancelled
	 * after the run, and months with an invoice issued after the run.
	 *
	 * @return array{geaendert: array<int, array{period: string, run_number: int}>, stornos: array<int, array<string, mixed>>, signatur: string}
	 */
	private static function geaendert_lage(): array {
		$stornos   = Archiv\StornoNachExport::liste();
		$spaete    = Archiv\RechnungNachExport::liste();
		$geaendert = Export\GeaenderteMonate::mit_stornos( Export\GeaenderteMonate::mit_stornos( Export\GeaenderteMonate::liste(), $stornos ), $spaete );
		return array(
			'geaendert' => $geaendert,
			'stornos'   => $stornos,
			'signatur'  => self::geaendert_signatur( $geaendert, array_merge( $stornos, $spaete ) ),
		);
	}

	/**
	 * How dismissing recognises the list: months, runs, and every
	 * cancellation or late invoice. A new run, another month, another
	 * cancellation or another late invoice shows the notice again.
	 *
	 * @param array<int, array{period: string, run_number: int}> $geaendert The list.
	 * @param array<int, array<string, mixed>>                   $belege    Cancellations and invoices issued after the run.
	 */
	public static function geaendert_signatur( array $geaendert, array $belege = array() ): string {
		$signatur = implode( ',', array_map( static fn( array $m ): string => $m['period'] . ':' . $m['run_number'], $geaendert ) );
		foreach ( $belege as $beleg ) {
			$signatur .= isset( $beleg['storno'] ) ? ';' . (string) $beleg['storno'] : ';R' . (string) ( $beleg['rechnung'] ?? '' );
		}
		return $signatur;
	}

	/**
	 * The transient key of one month's reminder answer - in one place,
	 * because a string key in two places becomes two keys as soon as one of
	 * them changes. A written batch deletes it (`ExportService::run_locked()`).
	 *
	 * @param string $period YYYY-MM.
	 */
	public static function reminder_key( string $period ): string {
		return 'saldofest_reminder_' . $period;
	}

	/**
	 * Submenu entry under WooCommerce (Blaupause 3.3).
	 */
	public static function register_menu(): void {
		add_submenu_page(
			'woocommerce',
			__( 'Saldofest', 'saldofest' ),
			__( 'Saldofest', 'saldofest' ),
			self::CAPABILITY,
			self::PAGE_SLUG,
			array( Admin\AdminPage::class, 'render' )
		);
	}

	/**
	 * One-time dismissible pointer after activation (Guideline 11,
	 * Blaupause 3.3): only on the plugins and dashboard screens, and only
	 * until the setup is done - after that it has nothing left to point at.
	 *
	 * A real "Ausblenden" link and no `is-dismissible` X: WordPress does not
	 * persist the X of a plain notice, so the two would look alike and do
	 * different things.
	 */
	public static function activation_notice(): void {
		if ( Settings::wizard_done() ) {
			return;
		}
		if ( '0' !== get_option( 'saldofest_activation_notice_dismissed', null ) ) {
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || ! in_array( $screen->id, array( 'plugins', 'dashboard' ), true ) ) {
			return;
		}
		$wizard_url  = admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=export' );
		$dismiss_url = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_dismiss_notice' ), 'saldofest_dismiss_notice' );
		echo '<div class="notice notice-info" lang="de" data-sf-notice="activation"><p>';
		echo esc_html__( 'Saldofest ist aktiv. Richten Sie jetzt den Buchungsexport ein — der Assistent fragt Schritt für Schritt nach Ihren Konten.', 'saldofest' );
		// The currency limit, before anyone starts the setup.
		$waehrung = Prefill::shop_waehrung();
		if ( 'EUR' !== $waehrung ) {
			echo ' ' . esc_html(
				sprintf(
					/* translators: %s: ISO currency code of the shop, e.g. CHF */
					__( 'Ihr Shop rechnet in %s ab; Saldofest verarbeitet nur Euro.', 'saldofest' ),
					$waehrung
				)
			);
		}
		echo ' <a class="button button-primary" style="margin-left:8px" href="' . esc_url( $wizard_url ) . '">';
		echo esc_html__( 'Einrichtung starten', 'saldofest' );
		echo '</a> <a href="' . esc_url( $dismiss_url ) . '">' . esc_html__( 'Ausblenden', 'saldofest' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Name missing PHP extensions and what they stop.
	 *
	 * Not dismissable: it describes a state that stays until the host
	 * changes it. It is checked again on each render instead of trusting the
	 * stored list, so installing the extension removes the notice and
	 * removing one shows it, without reactivating the plugin.
	 */
	public static function missing_extensions_notice(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$stored  = get_option( Install::MISSING_EXTENSIONS_OPTION, array() );
		$missing = Install::missing_extensions();
		if ( array() === $missing ) {
			if ( array() !== $stored && is_array( $stored ) ) {
				delete_option( Install::MISSING_EXTENSIONS_OPTION );
			}
			return;
		}
		echo '<div class="notice notice-warning" lang="de" data-sf-weg="hilfe"><p>';
		echo esc_html( Install::fehlende_erweiterungen_satz( $missing ) );
		echo '</p></div>';
	}

	/**
	 * Tables without InnoDB: invoice numbers and the month state rely on
	 * transactions. Not dismissable, like the missing extensions - a state
	 * that stays until the host changes it, and goes by itself once he has.
	 */
	public static function innodb_notice(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$ohne = Install::ohne_innodb();
		if ( array() === $ohne ) {
			return;
		}
		echo '<div class="notice notice-error" lang="de" data-sf-weg="hilfe"><p>';
		echo esc_html(
			sprintf(
				/* translators: %s: comma-separated list of database table names */
				__( 'Saldofest konnte diese Tabellen nicht auf die Speicherform InnoDB umstellen: %s. Ohne InnoDB sind Rechnungsnummern und Monatsstände nicht gegen Abbrüche und gleichzeitige Läufe geschützt. Bitten Sie Ihren Hoster, die Tabellen auf InnoDB umzustellen – danach verschwindet dieser Hinweis von selbst. Einen neuen Versuch starten Sie, indem Sie Saldofest unter „Plugins“ deaktivieren und wieder aktivieren.', 'saldofest' ),
				implode( ', ', $ohne )
			)
		);
		echo '</p></div>';
	}

	/**
	 * Persist the notice dismissal and bounce back.
	 *
	 * The activation notice goes for good; the month reminder up to the
	 * newest month it named, so one click cannot end every future reminder;
	 * the changed-month notice until its list changes.
	 */
	public static function dismiss_notice(): void {
		check_admin_referer( 'saldofest_dismiss_notice' );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			Guard::deny( 'plugin_handgriff' );
		}
		$welcher = isset( $_GET['sf_notice'] ) ? sanitize_key( wp_unslash( $_GET['sf_notice'] ) ) : 'activation';
		if ( 'export-reminder' === $welcher ) {
			$monat = isset( $_GET['sf_monat'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_monat'] ) ) : '';
			update_option( 'saldofest_export_reminder_dismissed', self::ausgeblendeter_monat( $monat, Export\ExportService::selectable_months() ), false );
		} elseif ( 'geaendert' === $welcher ) {
			update_option( 'saldofest_geaendert_ausgeblendet', self::geaendert_lage()['signatur'], false );
		} else {
			update_option( 'saldofest_activation_notice_dismissed', '1', false );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * The month a click on "Ausblenden" stores: the one the box named, when
	 * it is a month of the selection; otherwise (a link from before the box
	 * carried its month) the latest closed one, as the click always did.
	 *
	 * @param string             $angefragt `sf_monat` of the link.
	 * @param array<int, string> $monate    `Export\ExportService::selectable_months()` at the moment of the click.
	 */
	public static function ausgeblendeter_monat( string $angefragt, array $monate ): string {
		return in_array( $angefragt, $monate, true ) ? $angefragt : (string) ( $monate[0] ?? '' );
	}
}
