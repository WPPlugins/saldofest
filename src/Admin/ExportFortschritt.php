<?php
/**
 * Der Export-Reiter rechnet den Monatsstand weiter, waehrend der Haendler zusieht (Paket 2, Bauplan 3.8).
 *
 * Rechnet ein Monat laenger, als eine Anfrage darf, zeigt der Reiter die Zone „rechnen“. Bis hierher hiess das: auf
 * „Weiter berechnen“ druecken, bis die Pruefliste erscheint. Jetzt holt ein eigenes Skript (`js/monatsstand.js`)
 * Schritt um Schritt ueber `admin-ajax.php`, und diese Klasse beantwortet jeden Schritt: so viel, wie das Budget einer
 * Anfrage erlaubt (`Monatsstand::fertig( $period, true )`), und der Satz, wie weit der Monat ist. Ohne JavaScript
 * bleibt der Knopf.
 *
 * Dieselbe Haltung wie `Guard::post()`: Was unerwartet scheitert, steht im Ereignisprotokoll, und auf dem Bildschirm
 * steht der Satz von F-P17 - nie eine weisse Seite und nie eine Ausnahme im Skript.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Log;
use Saldofest\Plugin;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Ein Schritt je Aufruf, und das Skript, das sie aufruft.
 */
final class ExportFortschritt {

	/** Die Aktion in `admin-ajax.php` - und der Name des Nonce. */
	public const AKTION = 'saldofest_monatsstand_weiter';

	/** Der Name des Skripts. */
	public const SKRIPT = 'saldofest-monatsstand';

	/**
	 * Anmelden.
	 */
	public static function register(): void {
		add_action( 'wp_ajax_' . self::AKTION, array( self::class, 'schritt' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'skript' ) );
	}

	/**
	 * Das Skript - nur auf dem Export-Reiter.
	 */
	public static function skript(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing, wie AdminPage.
		$seite = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing, wie AdminPage.
		$reiter = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'export';
		if ( Plugin::PAGE_SLUG !== $seite || 'export' !== $reiter ) {
			return;
		}
		wp_enqueue_script( self::SKRIPT, plugins_url( 'js/monatsstand.js', SALDOFEST_FILE ), array(), SALDOFEST_VERSION, true );
	}

	/**
	 * Ein Schritt: so viel, wie das Budget dieser Anfrage erlaubt.
	 */
	public static function schritt(): void {
		if ( false === check_ajax_referer( self::AKTION, '_ajax_nonce', false ) || ! current_user_can( Plugin::CAPABILITY ) ) {
			wp_send_json_error( array( 'satz' => Typografie::text( __( 'Diese Seite ist abgelaufen. Laden Sie sie neu, dann rechnet der Monat weiter.', 'saldofest' ) ) ), 403 );
		}
		$period = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( $_POST['period'] ) ) : '';
		if ( ! in_array( $period, \Saldofest\Export\ExportService::selectable_months(), true ) ) {
			wp_send_json_error( array( 'satz' => Typografie::text( __( 'Dieser Monat lässt sich hier nicht berechnen. Wählen Sie ihn oben neu.', 'saldofest' ) ) ), 400 );
		}
		try {
			$stand = \Saldofest\Monatsstand\Monatsstand::fertig( $period, true );
		} catch ( \RuntimeException $unruhig ) {
			// Der Monat aendert sich schneller, als er gerechnet wird: Neu geladen zeigt die Seite den Satz dazu (F-P18) -
			// protokolliert wie in der Vorschau.
			Log::warn( 'monatsstand_unruhig', $unruhig->getMessage(), array( 'period' => $period ) );
			wp_send_json_success( array( 'fertig' => true ) );
		} catch ( \Throwable $fehler ) {
			Log::error(
				'admin_action_failed',
				get_class( $fehler ) . ': ' . $fehler->getMessage(),
				array(
					'reason' => self::AKTION,
					'code'   => 'F-P17',
				)
			);
			wp_send_json_error( array( 'satz' => Typografie::text( Guard::sentence() ) ), 500 );
		}
		if ( null !== $stand ) {
			wp_send_json_success( array( 'fertig' => true ) );
		}
		\Saldofest\Monatsstand\Antrieb::einplanen( $period );
		wp_send_json_success(
			array(
				'fertig' => false,
				'satz'   => Typografie::text(
					ExportPage::fortschritt_satz(
						\Saldofest\Monatsstand\Monatsstand::fortschritt( $period ),
						\Saldofest\Export\OrderSnapshots::bookable_count( $period )
					)
				),
			)
		);
	}
}
