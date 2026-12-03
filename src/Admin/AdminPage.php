<?php
/**
 * The Saldofest admin page: the tab shell, and the stylesheet and script of the plugin's own screens.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Plugin;
use Saldofest\Settings;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the tabbed page.
 */
final class AdminPage {

	/** Handle of the admin stylesheet and of the admin script. */
	public const ASSETS = 'saldofest-admin';

	/**
	 * The tabs of this page, in their order => label.
	 *
	 * @return array<string, string>
	 */
	public static function tabs(): array {
		return array(
			'export'        => __( 'Export', 'saldofest' ),
			'erechnung'     => __( 'E-Rechnung', 'saldofest' ),
			'abgleich'      => __( 'Abgleich', 'saldofest' ),
			'einstellungen' => __( 'Einstellungen', 'saldofest' ),
			'hilfe'         => __( 'Hilfe & Diagnose', 'saldofest' ),
		);
	}

	/**
	 * Resolve the requested tab, falling back to Export.
	 */
	public static function current_tab(): string {
		$tabs = self::tabs();
		$tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'export'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		return isset( $tabs[ $tab ] ) ? $tab : 'export';
	}

	/**
	 * Admin URL of a tab, optionally with extra query args.
	 *
	 * Values are rawurlencoded here because add_query_arg does not encode
	 * and wp_sanitize_redirect would otherwise strip characters like the
	 * curly braces in numbering-pattern error texts.
	 *
	 * @param string               $tab  Tab slug from tabs().
	 * @param array<string, mixed> $args Extra query arguments.
	 */
	public static function url( string $tab, array $args = array() ): string {
		return admin_url( self::pfad( $tab, $args ) );
	}

	/**
	 * The same address relative to `wp-admin/` - the form a checklist link travels in (`Verweis::absolut()` makes it
	 * whole where it is shown, also in the Saldofest app).
	 *
	 * @param string               $tab  Tab slug from tabs().
	 * @param array<string, mixed> $args Extra query arguments.
	 */
	public static function pfad( string $tab, array $args = array() ): string {
		$pfad = 'admin.php?page=' . Plugin::PAGE_SLUG . '&tab=' . $tab;
		if ( array() === $args ) {
			return $pfad;
		}
		$encoded = array();
		foreach ( $args as $key => $value ) {
			$encoded[ $key ] = rawurlencode( (string) $value );
		}
		return add_query_arg( $encoded, $pfad );
	}

	/**
	 * Hook the assets.
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'removable_query_args', array( self::class, 'ergebnis_parameter' ) );
	}

	/**
	 * The one-time result flags of the plugin's pages. WordPress removes them from the address bar after the page
	 * loaded, so a reload or a bookmark does not announce a result again. Flags that keep a form's draft on screen
	 * (`sf_invalid`) stay: a reload of a refused form must still show why. Which flag is which, `GuardWegeTest`
	 * derives from the redirects themselves.
	 *
	 * @param array<int, string> $parameter Removable query args so far.
	 * @return array<int, string>
	 */
	public static function ergebnis_parameter( array $parameter ): array {
		return array_merge(
			$parameter,
			array(
				Guard::FAILED,
				Guard::ABGEMELDET,
				'sf_connected',
				'sf_disconnected',
				'sf_synced',
				'sf_sync_error',
				'sf_saved',
				'sf_token_rotated',
				'sf_created',
				'sf_error',
				'sf_waived',
				'sf_unwaived',
				'sf_unveraendert',
				'sf_wizard',
				'sf_einrichtung_fertig',
				'sf_ergebnis',
				'sf_images_retry',
				'sf_settings_resent',
				'sf_queue_retry',
				'sf_rechnet',
				'sf_abweichung',
				'sf_verbinden',
				'sf_installation',
				SupportActions::GEMELDET,
			)
		);
	}

	/**
	 * The stylesheet and the script on the Saldofest page. The script is registered on every admin screen, so a
	 * form of the plugin on another screen (a notice) can request it when it prints its guard.
	 */
	public static function assets(): void {
		wp_register_script( self::ASSETS, plugins_url( 'js/admin.js', SALDOFEST_FILE ), array(), SALDOFEST_VERSION, true );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		$seite = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( Plugin::PAGE_SLUG !== $seite ) {
			return;
		}
		// The rules of the state pills stand in this stylesheet, in a block the generator writes from the state table;
		// the page receives no generated CSS.
		wp_enqueue_style( self::ASSETS, plugins_url( 'css/admin.css', SALDOFEST_FILE ), array(), SALDOFEST_VERSION );
		wp_enqueue_script( self::ASSETS );
	}

	/**
	 * A form that prints a guard needs the admin script, wherever it is printed. Enqueued scripts that are
	 * requested while the page body renders are printed in the footer.
	 */
	public static function skript_anfordern(): void {
		if ( function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( self::ASSETS );
		}
	}

	/**
	 * Render the page shell and dispatch to the active tab.
	 *
	 * The heading and WordPress' `wp-header-end` marker stand outside the German-language container: WordPress
	 * moves every notice without the class `inline` to the marker, and those of other plugins are not German. A box
	 * this plugin prints inside a tab carries `inline` and stays in the container; its admin notices, which WordPress
	 * moves there too, carry `lang="de"` themselves (`HinweisSpracheTest`).
	 *
	 * Every tab is printed through `Typografie::drucken()`: number and unit, section sign and number stay on one line.
	 */
	public static function render(): void {
		Typografie::drucken( static fn() => self::inhalt() );
	}

	/**
	 * The page shell and the active tab, as `render()` binds it.
	 */
	private static function inhalt(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'bildschirm' );
		}
		echo '<div class="wrap sf-wrap">';
		echo '<h1>' . esc_html__( 'Saldofest', 'saldofest' ) . '</h1>';
		echo '<hr class="wp-header-end" />';
		echo '<div lang="de">';
		self::quarantine_notice();

		$current = self::current_tab();
		// A failed action comes back to the tab it started from with one sentence (see Guard::fail()).
		if ( isset( $_GET[ Guard::FAILED ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			$failure = Flash::take( Guard::key( $current ) );
			if ( '' !== $failure ) {
				echo '<div class="notice notice-error inline" role="alert"><p>' . wp_kses_post( HelpPage::weg( $failure ) ) . '</p></div>';
			}
		}
		if ( isset( $_GET[ Guard::ABGEMELDET ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			echo '<div class="notice notice-warning inline"><p>' . esc_html( Guard::abgemeldet_satz() ) . '</p></div>';
		}
		echo '<nav class="nav-tab-wrapper" aria-label="' . esc_attr__( 'Saldofest-Bereiche', 'saldofest' ) . '">';
		foreach ( self::tabs() as $slug => $label ) {
			$class = 'nav-tab' . ( $slug === $current ? ' nav-tab-active' : '' );
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( self::url( $slug ) ) . '"';
			if ( $slug === $current ) {
				echo ' aria-current="page"';
			}
			echo '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';

		switch ( $current ) {
			case 'erechnung':
				InvoiceTab::render();
				break;
			case 'abgleich':
				AbgleichTab::render();
				break;
			case 'einstellungen':
				SettingsPage::render();
				break;
			case 'hilfe':
				HelpPage::render();
				break;
			case 'export':
			default:
				if ( ! Settings::wizard_done() ) {
					WizardPage::render();
				} else {
					ExportPage::render();
				}
				break;
		}
		echo '</div></div>';
	}

	/**
	 * Damaged settings are moved aside and the setup starts again. The notice stays until the setup has been
	 * walked again - a reload must not lose the only sentence that explains why the shop is suddenly
	 * unconfigured - and its button leads to the setup itself, which lives on the export tab.
	 */
	private static function quarantine_notice(): void {
		if ( Settings::is_corrupt() ) {
			Settings::quarantine_corrupt();
		}
		if ( ! Settings::was_quarantined() ) {
			return;
		}
		echo '<div class="notice notice-error inline"><p>';
		// "Saved" only when the copy read back equal, and under which name.
		$kopie = Settings::quarantine_copy();
		if ( '' !== $kopie ) {
			echo esc_html(
				sprintf(
					/* translators: %s: name of the database option that holds the backup */
					__( 'Die Saldofest-Einstellungen sind beschädigt (das kann nach fehlerhaften Datenbank-Migrationen passieren). Ihre bisherigen Rohdaten sind unverändert unter „%s“ gesichert. Bitte durchlaufen Sie die Einrichtung erneut — sie fragt dieselben Angaben noch einmal ab.', 'saldofest' ),
					$kopie
				)
			);
		} else {
			echo esc_html__( 'Die Saldofest-Einstellungen sind beschädigt (das kann nach fehlerhaften Datenbank-Migrationen passieren). Eine Sicherung der Rohdaten ließ sich nicht anlegen; sie stehen deshalb unverändert in der Datenbank (Option „saldofest_settings“), bis Sie die Einrichtung erneut durchlaufen. Wer sie aufheben will, lässt sie vorher von seinem Hoster sichern.', 'saldofest' );
		}
		echo '</p><p><a class="button button-primary" href="' . esc_url( self::url( 'export' ) ) . '">';
		echo esc_html__( 'Einrichtung erneut starten', 'saldofest' ) . '</a></p></div>';
	}
}
