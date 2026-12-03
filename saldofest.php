<?php
/**
 * Plugin Name:       Saldofest – DATEV Export & E-Invoices for WooCommerce
 * Plugin URI:        https://saldofest.de/plugin/
 * Description:       Buchungsexport im DATEV-Format und E-Rechnung (ZUGFeRD/XRechnung) für WooCommerce — kostenlos. Optional: kostenpflichtiger Abgleich von PayPal, Stripe und Klarna.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * WC requires at least: 8.2
 * WC tested up to:   11.3
 * Author:            Christian Maluszycki, Saldofest
 * Author URI:        https://saldofest.de
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       saldofest
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 *
 * @package Saldofest
 */

defined( 'ABSPATH' ) || exit;

define( 'SALDOFEST_VERSION', '1.0.0' );
define( 'SALDOFEST_FILE', __FILE__ );
define( 'SALDOFEST_DIR', __DIR__ );
define( 'SALDOFEST_MIN_PHP', '8.1' );
define( 'SALDOFEST_MIN_WC', '8.2' );
define( 'SALDOFEST_SUPPORT_MAIL', 'support@saldofest.de' );
// API and app origins of the optional paid service; wp-config.php may
// override both (development, E2E).
if ( ! defined( 'SALDOFEST_API_URL' ) ) {
	define( 'SALDOFEST_API_URL', 'https://api.saldofest.de' );
}
if ( ! defined( 'SALDOFEST_APP_URL' ) ) {
	define( 'SALDOFEST_APP_URL', 'https://app.saldofest.de' );
}

// PHP guard first: this file must stay parseable on old PHP, so nothing
// below uses modern syntax before the version check (F-P02).
//
// LGP-5054-008 (10.10.2026): "parseable" is a property of the WHOLE file -
// PHP reads all of it before the first line runs. Eight closures further
// down declared `: void`, which PHP 7.0 cannot read, so on the oldest PHP
// WordPress 6.5 runs on, this guard never ran: the site died with a parse
// error instead of the notice. No return types in this file, then;
// `PhpSchrankeTest` holds it at PHP 7.0 with PHPCompatibility.
//
// BEFUND P-2-042: Beide Saetze nannten ihre Zahl SELBST - '8.1' und
// '8.2' -, waehrend die Konstanten darueber sie besitzen. Zwei Waechter
// halten die Konstanten an `fixtures/claims/support-matrix.json`; keiner hielt die Saetze. Eine angehobene Untergrenze haette also
// eine Zeile weiter unten still gelogen.
//
// Und der PHP-Satz sagte NICHT, was gerade passiert ist: Das Plugin
// schaltet sich in derselben Anfrage ab (`admin_init`), der Satz
// sprach nur von einer Voraussetzung. Sein Zwilling darunter sagte
// seit jeher 'aktivieren Sie Saldofest danach erneut' - zwei Saetze
// desselben Falles, zwei verschiedene Auskuenfte.
//
// LGP-6005-001 (13.10.2026): Ruhen statt abschalten. Bis zu diesem Tag schaltete der Wächter das Plugin an
// `admin_init` ab - endgültig, von jeder Anfrage auslösbar (auch einer anonymen an admin-ajax.php) und ohne dritten
// Parameter netzwerkweit. Jetzt lädt Saldofest nur nicht weiter und sagt es Verwaltern; ist die Voraussetzung wieder
// da, arbeitet es von selbst weiter. Die Aktivierung selbst prüft WordPress an „Requires PHP“.
if ( version_compare( PHP_VERSION, SALDOFEST_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: required PHP version, 2: PHP version of the server */
					__( 'Saldofest ruht: Es benötigt PHP %1$s oder neuer, Ihr Server hat %2$s. Ihr Hoster kann die PHP-Version meist in wenigen Minuten umstellen – danach arbeitet Saldofest von selbst weiter.', 'saldofest' ),
					SALDOFEST_MIN_PHP,
					PHP_VERSION
				)
			);
			echo '</p></div>';
		}
	);
	return;
}

// LGP-0220-004 (Paket 3): 64 Bit. Die Steuer-Eimer rechnen in Mikro-Euro (`Money::SUBCENT_SCALE`); auf einem 32-Bit-PHP
// reicht das bis 2.147 € je Position, und jeder Monat mit einer groesseren scheiterte mit einem Satz, der zur Bestellung
// schickte. Saldofest ruht dann wie bei zu altem PHP und sagt, warum.
if ( PHP_INT_SIZE < 8 ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			// Der Betrag kommt aus der Grenze selbst - der groessten Zahl in Mikro-Euro - und aus Money, das Zahl und
			// Zeichen mit dem geschuetzten Leerzeichen verbindet. Money laedt hier allein; das Plugin ruht weiter. Die
			// Bitbreiten sind Argumente aus demselben Grund: Ohne die Klassen bindet hier keine Ausgabe, und Zahl und
			// Einheit gehoeren auf eine Zeile.
			require_once SALDOFEST_DIR . '/src/Money.php';
			$ab = \Saldofest\Money::format_eur_ganz( ( intdiv( PHP_INT_MAX, 10 ** \Saldofest\Money::SUBCENT_SCALE ) + 1 ) * 100 );
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: smallest amount per line a 32-bit PHP cannot hold, e.g. 2.148 €; 2: the server's integer width, "32 Bit"; 3: the width Saldofest needs, "64 Bit" */
					__( 'Saldofest ruht: Es benötigt ein 64-Bit-PHP, Ihr Server arbeitet mit %2$s. Damit ließen sich Beträge ab %1$s je Position nicht rechnen. Fast jedes Hosting-Paket bietet %3$s an – fragen Sie Ihren Hoster; danach arbeitet Saldofest von selbst weiter.', 'saldofest' ),
					$ab,
					'32' . \Saldofest\Money::NBSP . 'Bit',
					'64' . \Saldofest\Money::NBSP . 'Bit'
				)
			);
			echo '</p></div>';
		}
	);
	return;
}

// Scoped runtime libraries (Saldofest\Vendor\*, Blaupause 4.1): the
// e-invoice module depends on them; everything else works without, so a
// missing build only surfaces inside that module (typed 'fpdf_missing'
// class of errors, never a fatal at plugin load).
//
// LGP-0220-015, LGP-0326-001 (10.10.2026): through the entry PHP-Scoper
// writes for exactly this purpose, not through Composer's `autoload.php`.
// It keeps Composer's table of loaded files as it found it - until today
// Saldofest marked the polyfills and `trigger_deprecation()` of every plugin
// loading after it as "already loaded" - and it provides the ctype functions
// the libraries call on a server without that extension.
if ( is_readable( SALDOFEST_DIR . '/vendor-prefixed/vendor/scoper-autoload.php' ) ) {
	require_once SALDOFEST_DIR . '/vendor-prefixed/vendor/scoper-autoload.php';
}

// PSR-4 autoloader for the plugin's own namespace. Seit Befund A10-06
// steht er in einer eigenen Datei: `uninstall.php` braucht ihn auch.
//
// LGP-5150-009 (10.10.2026): und er wird geprueft, bevor er geladen wird.
// Vom 14.09. bis zum 10.10.2026 fehlte die Datei im ausgelieferten ZIP.
// `require_once` auf eine fehlende Datei ist ein fataler Fehler, und eine
// Aktualisierung per Upload ueber eine laufende Installation legte damit
// JEDE Anfrage des Shops still - Startseite, Kasse, Anmeldung -, nachdem
// WordPress „Plugin updated successfully" gemeldet hatte. Die Bibliotheken
// darueber waren schon so geschuetzt, der eigene Code nicht. Ein
// unvollstaendiges Paket haelt den Shop nicht an: Es sagt in der
// Verwaltung, was fehlt, und tut sonst nichts.
$saldofest_fehlt = is_readable( SALDOFEST_DIR . '/autoload.php' ) ? '' : 'autoload.php';
if ( '' === $saldofest_fehlt ) {
	require_once SALDOFEST_DIR . '/autoload.php';
	if ( ! class_exists( \Saldofest\Plugin::class ) ) {
		$saldofest_fehlt = 'src/Plugin.php';
	}
}
if ( '' !== $saldofest_fehlt ) {
	add_action(
		'admin_notices',
		static function () use ( $saldofest_fehlt ) {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: file name that is missing from the installed package */
					__( 'Saldofest ist unvollständig installiert: Die Datei %s fehlt. Saldofest ist deshalb außer Betrieb, Ihr Shop läuft normal weiter. Laden Sie Saldofest erneut hoch und ersetzen Sie die installierte Fassung – Ihre Einstellungen und Rechnungen bleiben dabei erhalten.', 'saldofest' ),
					$saldofest_fehlt
				)
			);
			echo '</p></div>';
		}
	);
	return;
}
unset( $saldofest_fehlt );

// Translations: the plugin does not load its text domain itself (Paket 8,
// LGP-5053-012).
// The source strings are German, so a de_DE translation would translate
// German into German. A translation into another language lands in
// wp-content/languages/plugins/saldofest-<locale>.mo - from
// translate.wordpress.org or by hand - and WordPress loads that place by
// itself, just in time, since 4.6, for every plugin with a Text Domain,
// listed or not. Until 27.10.2026 a call here loaded the plugin's own
// languages/ folder, which every update overwrites; it carried a Plugin
// Check warning and an exception whose reason did not hold.

// HPOS compatibility declaration (Blaupause 13.4).
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SALDOFEST_FILE, true );
			// Since Muster M-4 the invoice module registers its two buyer
			// fields for the block checkout as well (Befund A5-2) - from
			// WooCommerce 8.9 on, where the additional-fields API exists.
			// Paket 4 (LGP-0220-002): Unter 8.2 bis 8.8 laeuft die Block-Kasse
			// ohne die Felder; das sagt `Triggers::blockkasse_ohne_felder_satz()`
			// in den Einstellungen und im Assistenten, statt es still zu lassen.
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SALDOFEST_FILE, true );
		}
	}
);

// WooCommerce guard (F-P01). LGP-6005-001 (13.10.2026): without Woo >= 8.2 Saldofest rests - it does not boot and
// says so to administrators - instead of deactivating itself for good, from any request and network-wide. The
// moment WooCommerce is back in that version, everything runs again; the activation is the one place that refuses.
add_action(
	'plugins_loaded',
	static function () {
		$wc_version = defined( 'WC_VERSION' ) ? WC_VERSION : null;
		if ( null === $wc_version || version_compare( $wc_version, SALDOFEST_MIN_WC, '<' ) ) {
			add_action(
				'admin_notices',
				static function () {
					if ( ! current_user_can( 'activate_plugins' ) ) {
						return;
					}
					\Saldofest\Typografie::drucken(
						static function () {
							echo '<div class="notice notice-error"><p>';
							echo esc_html(
								sprintf(
									/* translators: %s: required WooCommerce version */
									__( 'Saldofest ruht: Es benötigt WooCommerce ab Version %s. Sobald WooCommerce in dieser Fassung aktiv ist, arbeitet Saldofest von selbst weiter.', 'saldofest' ),
									SALDOFEST_MIN_WC
								)
							);
							echo '</p></div>';
						}
					);
				}
			);
			return;
		}
		\Saldofest\Plugin::boot();
	}
);

// Befund 6-18: activation and deactivation for a network as well.
// `register_activation_hook` hands over whether the plugin was switched
// on for the whole network; without reading it, a network activation
// created the tables of exactly ONE site - the main one - and every
// other shop of the network ran against tables that do not exist.
register_activation_hook(
	SALDOFEST_FILE,
	static function ( bool $network_wide = false ) {
		// Blaupause F-P01: „WooCommerce fehlt oder < 8.2 bei Aktivierung → Aktivierung abbrechen“ - hier, und nur hier
		// (LGP-6005-001). Netzwerkweit nicht: Dort ist WooCommerce oft je Website aktiv, und Saldofest ruht, wo es fehlt.
		if ( ! $network_wide && ( ! defined( 'WC_VERSION' ) || version_compare( WC_VERSION, SALDOFEST_MIN_WC, '<' ) ) ) {
			wp_die(
				esc_html(
					\Saldofest\Typografie::text(
						sprintf(
							/* translators: %s: required WooCommerce version */
							__( 'Saldofest wurde nicht aktiviert: Es benötigt WooCommerce ab Version %s. Aktivieren oder aktualisieren Sie WooCommerce und aktivieren Sie Saldofest danach.', 'saldofest' ),
							SALDOFEST_MIN_WC
						)
					)
				),
				'',
				array( 'back_link' => true )
			);
		}
		if ( class_exists( \Saldofest\Install::class ) ) {
			\Saldofest\Install::activate( $network_wide );
		}
	}
);

// And a site created later, while the plugin is active for the network.
add_action(
	'wp_initialize_site',
	static function ( $site ) {
		if ( ! is_plugin_active_for_network( plugin_basename( SALDOFEST_FILE ) ) ) {
			return;
		}
		if ( ! class_exists( \Saldofest\Install::class ) || ! is_object( $site ) || ! isset( $site->blog_id ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		\Saldofest\Install::activate();
		restore_current_blog();
	},
	100
);

// Befund 6-18: there was no deactivation routine at all. Eleven cron
// events survived switching the plugin off - callbacks that no longer
// exist, firing on schedule, until somebody reinstalled.
register_deactivation_hook(
	SALDOFEST_FILE,
	static function ( bool $network_wide = false ) {
		if ( class_exists( \Saldofest\Install::class ) ) {
			\Saldofest\Install::deactivate( $network_wide );
		}
	}
);
