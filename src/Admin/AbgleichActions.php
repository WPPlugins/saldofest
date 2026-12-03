<?php
/**
 * Disconnect, key rotation, sync and batch download of the Abgleich tab
 * (Blaupause 3.6/3.7). Connecting lives in VerbindenActions.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Log;
use Saldofest\Plugin;
use Saldofest\Sync\Client;
use Saldofest\Sync\Connection;
use Saldofest\Sync\Leitung;
use Saldofest\Sync\DailySync;
use Saldofest\Sync\SettingsPush;

defined( 'ABSPATH' ) || exit;

/**
 * Admin-post handlers of the Abgleich tab.
 *
 * Three rules hold for all of them:
 *
 * 1. Disconnecting and rotating the key are account actions: they revoke or
 *    reissue the site's keys at the service (the account's data stays). They
 *    take the account capability. Syncing now and downloading a batch are
 *    shop work and take the shop capability.
 * 2. An action answers on the tab its button is on - in success, in failure
 *    and when it breaks. The one exception is a completed disconnect, which
 *    lands on the Abgleich tab, because that is where the new state and the
 *    way back ("Neu verbinden") live.
 * 3. Every action that changes what the tab shows drops the cached answers
 *    of the service first, so the screen never contradicts the click.
 */
final class AbgleichActions {

	/**
	 * Register the admin-post hooks.
	 */
	public static function register(): void {
		// Both buttons live on the Einstellungen tab, so a technical failure
		// comes back there.
		Guard::post( 'saldofest_disconnect', array( self::class, 'disconnect' ), 'einstellungen' );
		Guard::post( 'saldofest_rotate_token', array( self::class, 'rotate_token' ), 'einstellungen' );
		Guard::post( 'saldofest_sync_now', array( self::class, 'sync_now' ), 'abgleich' );
		Guard::post( 'saldofest_download_batch', array( self::class, 'download_batch' ), 'abgleich' );
	}

	/**
	 * Route 3 plus the local wipe ("Verbindung trennen", 3.7).
	 *
	 * The server insists on the confirmation tick: without JavaScript the
	 * button is an ordinary submit, and the sentence that explains the
	 * consequence stands in the box next to the tick. A missing tick returns
	 * to the Einstellungen tab, where the box is.
	 *
	 * The local disconnect always happens - holding a merchant inside a
	 * connection he is leaving would be the worse dead end. Whether the
	 * service heard about it decides the sentence afterwards.
	 */
	public static function disconnect(): void {
		check_admin_referer( 'saldofest_disconnect' );
		self::require_account_capability(
			'abgleich_trennen',
			__( 'Nur ein Benutzerkonto mit Administratorrechten kann die Verbindung trennen, denn sie betrifft das Saldofest-Konto.', 'saldofest' )
		);

		if ( empty( $_POST['sf_disconnect_confirm'] ) ) {
			wp_safe_redirect( AdminPage::url( 'einstellungen', array( 'sf_trennen' => 'bestaetigen' ) ) );
			exit;
		}
		$revoked = true;
		$site_id = Connection::site_id();
		if ( null !== $site_id && Connection::connected() ) {
			$result  = Client::delete( '/v1/sites/' . $site_id );
			$revoked = self::trennen_bestaetigt( $result );
			if ( ! $revoked ) {
				Log::warn( 'disconnect_unconfirmed', 'The service did not confirm the disconnect.', array( 'http' => (int) $result['code'] ) );
			}
		} elseif ( \Saldofest\Installation::angehalten() ) {
			// A copy of the shop must not ask the service: that would revoke
			// the keys of the real shop. Only the local side is disconnected,
			// and the screen says exactly that.
			$revoked = false;
		} elseif ( Connection::token_unreadable() ) {
			// Without a readable token the request cannot be signed, so the
			// service is never asked and the keys over there stay valid.
			$revoked = false;
			Log::warn(
				'disconnect_unconfirmed',
				'The site token could not be read, so the service was never asked to revoke it.',
				array( 'reason' => 'key_unreadable' )
			);
		}
		Connection::clear();
		// Queue, tombstones and parked work stay: they belong to the site that
		// was connected last. Reconnecting the same site sends them; another
		// site starts afresh (VerbindenActions).
		SettingsPush::reset();
		DailySync::unschedule();
		self::refresh_render_cache();
		// The outcome travels on the server; the address only says that one is
		// waiting, so a crafted link cannot claim a confirmed disconnect.
		Flash::set( AbgleichTab::FLASH_TRENNEN, $revoked ? 'ok' : 'local' );
		wp_safe_redirect( AdminPage::url( 'abgleich', array( 'sf_disconnected' => '1' ) ) );
		exit;
	}

	/**
	 * Whether the service's answer to route 3 means the keys are gone.
	 *
	 * 200 and 204 confirm the disconnect, 404 means the site does not exist
	 * there any more. `401 token_revoked` is the service saying this shop's
	 * token is already worthless - the merchant removed the shop in the app
	 * first. In all four cases there is nothing left to revoke, and sending
	 * him to the app to remove a shop that is gone would only make him doubt
	 * the disconnect.
	 *
	 * @param array<string, mixed> $result Answer of `Client::delete()`.
	 */
	public static function trennen_bestaetigt( array $result ): bool {
		$code = (int) ( $result['code'] ?? 0 );
		if ( in_array( $code, array( 200, 204, 404 ), true ) ) {
			return true;
		}
		return 401 === $code && 'token_revoked' === Client::error_code( $result );
	}

	/**
	 * Route 2: token rotation - only here in the plugin (3.7).
	 *
	 * The button is on the Einstellungen tab, and every outcome returns there.
	 */
	public static function rotate_token(): void {
		check_admin_referer( 'saldofest_rotate_token' );
		self::require_account_capability(
			'schluessel_erneuern',
			__( 'Nur ein Benutzerkonto mit Administratorrechten kann den Zugangsschlüssel erneuern, denn er betrifft das Saldofest-Konto.', 'saldofest' )
		);
		$site_id = Connection::site_id();
		if ( null === $site_id || ! Connection::connected() ) {
			self::back_with_error(
				__( 'Es besteht keine Verbindung, die erneuert werden könnte — dieser Shop ist gerade mit keinem Saldofest-Konto verbunden. Es wurde nichts geändert. Verbinden Sie ihn über „Neu verbinden“, wenn Sie den Abgleich nutzen möchten.', 'saldofest' ),
				'einstellungen'
			);
			return;
		}
		$result = Client::send( 'POST', '/v1/sites/' . $site_id . '/rotate-token', array() );
		$satz   = self::erneuern_ergebnis( $result );
		if ( null !== $satz ) {
			// A rotation whose answer never arrived is not the same as one that
			// did not happen: the line remembers which of the two it may be,
			// with the deadline of the old key.
			Leitung::antwort( $result, 'erneuern' );
			self::back_with_error( $satz, 'einstellungen' );
			return;
		}
		Connection::store( $site_id, (string) $result['body']['site_token'] );
		self::refresh_render_cache();
		wp_safe_redirect( AdminPage::url( 'einstellungen', array( 'sf_token_rotated' => '1' ) ) );
		exit;
	}

	/**
	 * What a click on "Zugangsschlüssel erneuern" did - null when the new key
	 * has arrived. Pure, so it can be tested like
	 * `VerbindenActions::fehlersatz()`.
	 *
	 * The state itself is named by the notice at the top of the same page;
	 * this sentence does not repeat it.
	 *
	 * @param array<string, mixed> $result Answer of route 2.
	 */
	public static function erneuern_ergebnis( array $result ): ?string {
		$urteil = Leitung::urteil_der_antwort( $result, 'erneuern' );
		if ( Leitung::ART_OK === $urteil['art'] && is_string( $result['body']['site_token'] ?? null ) && '' !== $result['body']['site_token'] ) {
			return null;
		}
		switch ( $urteil['zustand'] ) {
			case Leitung::Z6A_ERNEUERUNG_OFFEN:
				return __( 'Die Antwort auf die Erneuerung ist nicht angekommen – was das heißt und wie Sie es prüfen, steht im Hinweis oben auf dieser Seite.', 'saldofest' );
			case Leitung::Z6B_ERNEUERUNG_ERSETZT:
				return __( 'Saldofest hat den Zugangsschlüssel bereits erneuert, der neue ist hier aber nicht angekommen – der Hinweis oben auf dieser Seite sagt, was jetzt zu tun ist.', 'saldofest' );
			case Leitung::K3_TESTPHASE_ENDE:
			case Leitung::K4_ABO_ENDE:
				return __( 'Es wurde nichts erneuert: Erneuern braucht ein laufendes Abo oder eine laufende Testphase. Um den Schlüssel sofort ungültig zu machen, trennen Sie die Verbindung unten auf dieser Seite – das geht auch ohne Abo.', 'saldofest' );
			case Leitung::N3_STOERUNG:
				return 429 === $urteil['http']
					? __( 'Es wurde nichts erneuert: zu viele Anfragen in kurzer Zeit. Versuchen Sie es in einer Minute erneut; der bisherige Schlüssel gilt unverändert.', 'saldofest' )
					: __( 'Es wurde nichts erneuert: Die Saldofest-App hat gerade nicht geantwortet. Versuchen Sie es später erneut; der bisherige Schlüssel gilt unverändert.', 'saldofest' ) . \Saldofest\Sync\Leitungsbild::vorgang_satz( $urteil['details']['vorgang'] ?? null );
			default:
				return __( 'Es wurde nichts erneuert; der bisherige Schlüssel gilt unverändert. Der Grund steht im Hinweis oben auf dieser Seite.', 'saldofest' );
		}
	}

	/**
	 * Hand the merchant the extended booking batch of one month (function
	 * list A6, data flow 4.2 no. 5): list the exports of the period, then
	 * stream the file through.
	 *
	 * The link carries the PERIOD, not the export id: a regenerated batch gets
	 * a new id, and a bookmarked link would then point at nothing. The newest
	 * run of the month is resolved at click time - route 10 sorts by run
	 * number, newest first.
	 *
	 * Shop work, so the shop capability - it is the batch the Export tab
	 * already hands out, only richer.
	 */
	public static function download_batch(): void {
		check_admin_referer( 'saldofest_download_batch' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'abgleich_stapel' );
		}
		$period = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : '';
		if ( 1 !== preg_match( '/^[0-9]{4}-[0-9]{2}$/', $period ) ) {
			\Saldofest\Fehlerseite::satz( __( 'Dieser Link nennt keinen Monat, den Saldofest lesen kann — vermutlich ist er alt oder unterwegs abgeschnitten worden. Es wurde nichts geändert. Öffnen Sie den Bereich „Abgleich“ und wählen Sie den Monat dort.', 'saldofest' ), '', 400 );
		}

		$list   = Client::get( '/v1/exports?period=' . rawurlencode( $period ) );
		$urteil = Leitung::antwort( $list, 'stapel', Leitung::TUER_LESEN );
		$monat  = \Saldofest\Format::month_label( $period );
		if ( Leitung::ART_OK !== $urteil['art'] || ! is_array( $list['body']['exports'] ?? null ) ) {
			// An outdated plugin, a locked account and an outage each have
			// their own reason. This page carries no notices, so it names the
			// reason itself.
			$haupt = \Saldofest\Sync\Leitungsbild::haupt();
			$grund = null === $haupt ? '' : ' ' . \Saldofest\Sync\Leitungsbild::satz( $haupt )['text'];
			self::stapel_seite(
				sprintf(
					/* translators: %s: month like "September 2026" */
					__( 'Den Buchungsstapel für %s konnte Saldofest gerade nicht abrufen.', 'saldofest' ),
					$monat
				) . $grund,
				$period,
				502
			);
		}
		$batch = $list['body']['exports'][0] ?? null;
		if ( ! is_array( $batch ) ) {
			self::stapel_seite(
				sprintf(
					/* translators: %s: month like "September 2026" */
					__( 'Für %s liegt noch kein Buchungsstapel vor. Er entsteht mit dem Monatsabschluss in der Saldofest-App.', 'saldofest' ),
					$monat
				),
				$period,
				404
			);
		}

		// F-P09: two automatic retries; when the file still does not come, the
		// page offers the direct way to it in the app instead of a dead end.
		$file = Client::get_file_with_retries( '/v1/exports/' . rawurlencode( (string) $batch['id'] ) . '/file' );
		if ( 200 !== $file['code'] || '' === $file['pfad'] ) {
			// The file request is judged like the list: a redirect, a lock or a
			// certificate problem has its own sentence, and a state is kept.
			$antwort = array(
				'code' => $file['code'],
				'body' => $file['body'] ?? null,
			);
			if ( isset( $file['netz'] ) ) {
				$antwort['netz'] = $file['netz'];
			}
			Leitung::antwort( $antwort, 'datei', Leitung::TUER_LESEN );
			$haupt = \Saldofest\Sync\Leitungsbild::haupt();
			$grund = null === $haupt ? '' : \Saldofest\Sync\Leitungsbild::satz( $haupt )['text'] . ' ';
			self::stapel_seite( $grund . __( 'Die Datei konnte gerade nicht aus der Saldofest-App geladen werden. Sie können sie dort direkt herunterladen:', 'saldofest' ), $period, 404 === $file['code'] ? 404 : 502 );
		}

		$name = '' !== $file['name']
			? $file['name']
			: \Saldofest\Export\Dateinamen::stapel( $period, '', max( 1, (int) ( $batch['run_number'] ?? 1 ) ) );

		// Passed through byte for byte: the file is CP1252, and its bytes are
		// what DATEV's Prüfprogramm was run against. The content type is this
		// plugin's own decision, not forwarded from the answer, so no future
		// service release can turn the batch into something a browser renders
		// and a "Speichern unter" then corrupts.
		//
		// Streamed from the local work file in chunks - the batch never sits
		// in PHP memory as a whole, and the file is deleted afterwards.
		\Saldofest\Download::begin_stream(
			\Saldofest\Download::CSV_CONTENT_TYPE,
			$name,
			(int) filesize( $file['pfad'] )
		);
		readfile( $file['pfad'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- the local work file of this download, streamed raw (CP1252).
		wp_delete_file( $file['pfad'] );
		exit;
	}

	/**
	 * The "Herunterladen" page when there is nothing to download: the
	 * sentence, the way into the app and the way back to the Abgleich tab.
	 *
	 * @param string $satz     What the merchant reads.
	 * @param string $period   YYYY-MM.
	 * @param int    $antwort  HTTP status of the page.
	 * @return never
	 */
	private static function stapel_seite( string $satz, string $period, int $antwort ): void {
		$app = AbgleichTab::monat_in_der_app( $period );
		\Saldofest\Fehlerseite::html(
			'<div lang="de"><p>' . esc_html( $satz ) . '</p><p>'
			. '<a class="button button-primary" href="' . esc_url( $app ) . '" target="_blank" rel="noreferrer">' . esc_html__( 'Monat in der Saldofest-App öffnen', 'saldofest' ) . '</a> '
			. '<a class="button" href="' . esc_url( AdminPage::url( 'abgleich' ) ) . '">' . esc_html__( 'Zurück zum Abgleich', 'saldofest' ) . '</a></p></div>',
			__( 'Herunterladen', 'saldofest' ),
			404 === $antwort ? 404 : 502
		);
	}

	/**
	 * Run the reconciliation now instead of waiting for the daily run.
	 *
	 * Shop work, not an account action - it moves no money and changes no
	 * contract. Nonce-checked, so it is a deliberate click and not something
	 * a link can do. The screen afterwards says what actually happened.
	 */
	public static function sync_now(): void {
		check_admin_referer( 'saldofest_sync_now' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'abgleich_jetzt' );
		}
		$outcome = DailySync::run();
		self::refresh_render_cache();
		Flash::set( AbgleichTab::FLASH_LAUF, $outcome );
		wp_safe_redirect( AdminPage::url( 'abgleich', array( 'sf_synced' => '1' ) ) );
		exit;
	}

	/**
	 * Capability gate of the account actions. A refusal goes the common way
	 * (`Guard::deny()`): it is logged, says that nothing changed and offers
	 * the way back.
	 *
	 * @param string $was   The action, for the event log.
	 * @param string $grund The first sentence the merchant reads.
	 */
	private static function require_account_capability( string $was, string $grund ): void {
		if ( ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			Guard::deny( $was, $grund );
		}
	}

	/**
	 * Every action of this tab changes what the two cached render answers
	 * say. A cache that survives the action it contradicts is a screen that
	 * lies for a minute.
	 */
	private static function refresh_render_cache(): void {
		Client::flush_render_cache();
	}

	/**
	 * Redirect back to the tab the button is on, with an error notice.
	 *
	 * The caller names the tab, because only the caller knows where its button
	 * is. The sentence stays on the server; the address carries a flag, not a
	 * text somebody else could write.
	 *
	 * @param string $message German error text.
	 * @param string $ziel    Tab the button is on.
	 */
	private static function back_with_error( string $message, string $ziel = 'abgleich' ): void {
		Flash::set( $ziel, $message );
		wp_safe_redirect( AdminPage::url( $ziel, array( 'sf_sync_error' => '1' ) ) );
		exit;
	}
}
