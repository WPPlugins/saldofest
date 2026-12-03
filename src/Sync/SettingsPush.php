<?php
/**
 * Settings push (route 28, Blaupause 4.5 ownership rule).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Checks\Einstellungsfeld;
use Saldofest\Log;
use Saldofest\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the normative 4.5 settings JSON from the local option and PUTs it
 * after every save (and on connect the same object travels in the connect
 * body). The server replaces only plugin-owned keys.
 *
 * Befund A7-7: this used to send once and forget. One failed request - a
 * restart, a proxy hiccup, a minute of no network - and the server kept the
 * previous settings forever, with a single line in a log table nobody reads.
 * The worst case is not a stale account mapping: `outgoing_images_upload`
 * travels here, and 4.12 promises that revoking it deletes the transferred
 * invoice PDFs within 24 hours. That promise hung on one HTTP request.
 *
 * So the push is a transaction with a state now: it knows what the server
 * last confirmed, it repeats what it has not, it tells a passing failure from
 * a refusal, and the settings screen shows the merchant which of the two it
 * is looking at.
 */
final class SettingsPush {

	private const OPTION_STATE = 'saldofest_settings_push_state';
	public const CRON_HOOK     = 'saldofest_settings_push';

	/**
	 * The wire settings object, or null while the wizard is incomplete
	 * (transit/fee accounts unset - the server schema rejects nulls there).
	 *
	 * @return array<string, mixed>|null
	 */
	public static function wire_settings(): ?array {
		$issuer = \Saldofest\Invoice\InvoiceSettings::all()['issuer'];
		return WireSettings::build(
			Settings::all(),
			true === ( $issuer['small_business'] ?? false ),
			// A5-18: ohne den Stichtag wuerde der Dienst dieselbe Regel
			// anders erheben als das Plugin - genau der Befund A19.
			null !== ( $issuer['small_business_since'] ?? null ) ? (string) $issuer['small_business_since'] : null,
			// C2-10: dasselbe fuer G8 - der Schalter, nicht sein Ergebnis.
			\Saldofest\Invoice\InvoiceSettings::active()
		);
	}

	/**
	 * What one answer means for this push - pure, so the rule that used not
	 * to exist at all can be tested (Befund A7-7).
	 *
	 * The old code had no rule: it sent, and on anything but 200 it wrote one
	 * line into a log table nobody reads. There was nothing to test, which is
	 * a large part of why nobody noticed that a revoked invoice-image consent
	 * could stay unsent forever.
	 *
	 * @param array<string, mixed> $state       Current state (see state()).
	 * @param string               $fingerprint Fingerprint of the object just sent.
	 * @param int                  $code        HTTP status; 0 when unreachable.
	 * @param string|null          $error       Error code of the 4.6 envelope.
	 * @param int                  $now         Unix seconds.
	 * @param string|null          $feld        The field the service refused (`details.feld`, Schritt 5.3).
	 * @return array{state: array<string, mixed>, retry_in: int|null, log: string|null}
	 */
	public static function outcome( array $state, string $fingerprint, int $code, ?string $error, int $now, ?string $feld = null ): array {
		// Paket 2, Schritt 5.2: dasselbe Urteil wie jeder andere Weg (`Leitung::urteil()`). Den Zustand hält und
		// protokolliert die Leitung (`push()` ruft `Leitung::antwort()`); hier bleibt, was er für DIESES Objekt heißt.
		$art = Leitung::urteil( $code, null === $error ? null : array( 'error' => array( 'code' => $error ) ), null, 'einstellungen' )['art'];
		if ( Leitung::ART_OK === $art ) {
			return array(
				'state'    => array(
					'confirmed'       => $fingerprint,
					'confirmed_at'    => $now,
					'failures'        => 0,
					'first_failed_at' => null,
					'last_code'       => 200,
					'last_error'      => null,
					'last_feld'       => null,
					'blocked'         => false,
				),
				'retry_in' => null,
				'log'      => null,
			);
		}
		$failures = (int) ( $state['failures'] ?? 0 ) + 1;
		$next     = array(
			'confirmed'       => $state['confirmed'] ?? null,
			'confirmed_at'    => $state['confirmed_at'] ?? null,
			'failures'        => $failures,
			'first_failed_at' => $state['first_failed_at'] ?? $now,
			'last_code'       => $code,
			'last_error'      => $error,
			// LGP-0225-004 (Schritt 5.3): welches Feld die Saldofest-App ablehnte - die Meldung nennt es beim Namen.
			'last_feld'       => Leitung::ART_PARKEN === $art ? $feld : null,
			'blocked'         => Leitung::ART_PARKEN === $art,
		);
		if ( Leitung::ART_TOKEN_WEG === $art ) {
			// The token is gone: this push resumes with the reconnect
			// (`mark_confirmed_by_connect()`), so no timer.
			return array(
				'state'    => $next,
				'retry_in' => null,
				'log'      => null,
			);
		}
		if ( in_array( $art, array( Leitung::ART_PROBE, Leitung::ART_HALTEN, Leitung::ART_LOKAL ), true ) ) {
			// The connection itself is held, not this payload - the clock, the
			// version, the account (G5). The object is kept, not blocked, and
			// the push looks again with the hourly probe; the moment the state
			// lifts, `SyncTriggers::on_leitung_frei()` brings it forward.
			return array(
				'state'    => $next,
				'retry_in' => Leitung::PROBE_ABSTAND_S,
				'log'      => null,
			);
		}
		if ( Leitung::ART_PARKEN === $art ) {
			// The server will not take this object however often it is sent;
			// repeating it would only hide the fact.
			return array(
				'state'    => $next,
				'retry_in' => null,
				'log'      => 'F-P10',
			);
		}
		// Befund 6-4: this logged F-P04, whose 6.1 row is about the ORDER
		// push. The settings push has had its own code since the first draft
		// - F-P12, together with the sentence next to the switch and the fact
		// that the 24-hour deletion of the receipt images (4.12) hangs on the
		// confirmation - and it was never once emitted. A code that exists
		// only in the document is the same defect as a sentence that does.
		return array(
			'state'    => $next,
			'retry_in' => QueuePolicy::retry_delay( $failures ),
			'log'      => 'F-P12',
		);
	}

	/**
	 * PUT the current settings to the server, and keep trying until the
	 * server has confirmed them.
	 */
	public static function push(): void {
		if ( ! Connection::connected() ) {
			return;
		}
		// G5: In einem Haltezustand erst die Probe ohne Rumpf - das Objekt wartet, bis die Leitung frei ist.
		if ( ! Leitung::darf_senden( 'einstellungen' ) ) {
			Leitung::probe();
			if ( ! Leitung::darf_senden( 'einstellungen' ) ) {
				if ( self::has_work() ) {
					self::schedule( Leitung::PROBE_ABSTAND_S );
				}
				return;
			}
		}
		$settings = self::wire_settings();
		if ( null === $settings ) {
			// Nothing to say yet: the wizard has not produced a complete
			// object. Not an error, but no longer silent either.
			Log::info( 'sync_settings', 'Settings push skipped: the setup is not complete yet.' );
			return;
		}
		$fingerprint = WireSettings::fingerprint( $settings );
		$state       = self::state();
		if ( $state['confirmed'] === $fingerprint ) {
			return; // The server already has exactly this.
		}

		$result = Client::send( 'PUT', '/v1/sites/' . Connection::site_id() . '/settings', $settings );
		// Bis zum 12.10.2026 schwieg dieser Weg zu jedem Zustand der Leitung - eine Sperre, eine abgelehnte Signatur,
		// eine zu alte Fassung erfuhr der Händler nur, wenn auch die Warteschlange sendete (Zustandsliste G1).
		Leitung::antwort( $result, 'einstellungen' );
		$code    = (int) $result['code'];
		$error   = Client::error_code( $result );
		$outcome = self::outcome( $state, $fingerprint, $code, $error, time(), Client::error_detail( $result, 'feld' ) );

		self::store( $outcome['state'] );
		if ( null !== $outcome['log'] ) {
			$message = 'Settings push failed (HTTP ' . $code . ( null !== $error ? ', ' . $error : '' ) . ')';
			if ( 'F-P12' === $outcome['log'] ) {
				Log::warn( 'F-P12', $message . '; retrying with backoff.', array( 'failures' => $outcome['state']['failures'] ) );
			} else {
				Log::error( 'F-P10', $message . '; the app keeps the previous settings.', array( 'code' => $code ) );
			}
		}
		if ( null !== $outcome['retry_in'] ) {
			self::schedule( $outcome['retry_in'] );
		}
	}

	/**
	 * Ask for a push soon (after a save, or after a reconnect).
	 *
	 * @param int $delay Seconds from now.
	 */
	public static function schedule( int $delay = 10 ): void {
		// C9a-8: der frueheste Termin gewinnt. Vorher fragte diese Stelle
		// nur, OB etwas ansteht - nach drei Fehlschlaegen lag das sechs
		// Stunden entfernt, und jedes neue Speichern wurde verworfen.
		QueuePolicy::schedule_soonest( self::CRON_HOOK, $delay );
	}

	/**
	 * Whether the server has confirmed exactly what is stored locally.
	 */
	public static function is_confirmed(): bool {
		$settings = self::wire_settings();
		if ( null === $settings ) {
			return false;
		}
		return WireSettings::fingerprint( $settings ) === self::state()['confirmed'];
	}

	/**
	 * Whether the service still owes a confirmation for the current settings
	 * (Befund A10-05/HP-02).
	 *
	 * Not "is there a state row" - there almost always is. Work means: what
	 * the shop has on file is not what the service confirmed, and the push
	 * was not refused for good. A blocked push is a merchant decision away,
	 * not a missing event.
	 */
	public static function has_work(): bool {
		if ( ! Connection::enrolled() ) {
			// Ohne Konto gibt es nichts zu bestaetigen. Ohne diese Zeile
			// plante der Finder bei JEDEM Start eines nicht verbundenen Shops
			// ein Ereignis, das sofort wieder aussteigt.
			return false;
		}
		$settings = self::wire_settings();
		if ( null === $settings ) {
			// LGP-0225-007 (Schritt 5.3): Ohne vollständige Kontenzuordnung - etwa nach der Quarantäne beschädigter
			// Einstellungen (F-P08) - kann `push()` nichts senden. Hier stand trotzdem „Arbeit“, und die Heilung pflanzte
			// jede Minute ein Ereignis, das nur „Settings push skipped“ ins Protokoll schrieb, bis der Ring voll war.
			// Weiter geht es mit dem Speichern der Einstellungen (`saldofest_settings_updated`).
			return false;
		}
		$state = self::state();
		return ! $state['blocked'] && WireSettings::fingerprint( $settings ) !== $state['confirmed'];
	}

	/**
	 * Push state.
	 *
	 * @return array{confirmed: string|null, confirmed_at: int|null, failures: int, first_failed_at: int|null, last_code: int, last_error: string|null, last_feld: string|null, blocked: bool}
	 */
	public static function state(): array {
		$state = get_option( self::OPTION_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		return array(
			'confirmed'       => isset( $state['confirmed'] ) ? (string) $state['confirmed'] : null,
			'confirmed_at'    => isset( $state['confirmed_at'] ) ? (int) $state['confirmed_at'] : null,
			'failures'        => (int) ( $state['failures'] ?? 0 ),
			'first_failed_at' => isset( $state['first_failed_at'] ) ? (int) $state['first_failed_at'] : null,
			'last_code'       => (int) ( $state['last_code'] ?? 0 ),
			'last_error'      => isset( $state['last_error'] ) ? (string) $state['last_error'] : null,
			'last_feld'       => isset( $state['last_feld'] ) ? (string) $state['last_feld'] : null,
			'blocked'         => (bool) ( $state['blocked'] ?? false ),
		);
	}

	/**
	 * Forget the confirmation (reconnect: a new site knows nothing).
	 */
	public static function reset(): void {
		delete_option( self::OPTION_STATE );
	}

	/**
	 * Record what the connect call already confirmed - the same object
	 * travels in the connect body, so a fresh connection starts confirmed
	 * instead of pushing the identical settings again.
	 *
	 * LGP-0225-024 (Paket 2, Schritt 5.3): bestätigt ist, was GESENDET wurde. Hier wurde der Fingerabdruck nach der
	 * Antwort neu berechnet - wer während der bis zu fünfzehn Sekunden des Verbindens Einstellungen speicherte, dessen
	 * neue Werte galten als bestätigt, der Dienst hatte die alten, und kein Push folgte. Weicht der Stand jetzt ab,
	 * sendet die Übertragung ihn gleich nach.
	 *
	 * @param array<string, mixed> $gesendet Das Einstellungsobjekt aus dem Tausch.
	 */
	public static function mark_confirmed_by_connect( array $gesendet ): void {
		$fingerprint = WireSettings::fingerprint( $gesendet );
		self::store(
			array(
				'confirmed'       => $fingerprint,
				'confirmed_at'    => time(),
				'failures'        => 0,
				'first_failed_at' => null,
				'last_code'       => 200,
				'last_error'      => null,
				'last_feld'       => null,
				'blocked'         => false,
			)
		);
		$jetzt = self::wire_settings();
		if ( null !== $jetzt && WireSettings::fingerprint( $jetzt ) !== $fingerprint ) {
			self::schedule( 5 );
		}
	}

	/**
	 * Nach dem Update der Plugin-Fassung: eine abgelehnte Einstellung noch einmal senden (LGP-0225-004).
	 *
	 * Eine neue Fassung schickt dasselbe Objekt vielleicht anders - in Schritt 5.3 etwa ohne die leere Erlöszeile, an
	 * der die Ablehnung hing. Bis zum 12.10.2026 sendete danach nichts neu: `has_work()` ist bei einer Ablehnung falsch,
	 * und kein Fassungswechsel löste etwas aus, bis der Händler zufällig speicherte.
	 */
	public static function nach_update(): void {
		$state = self::state();
		if ( ! $state['blocked'] ) {
			return;
		}
		$state['blocked'] = false;
		self::store( $state );
		self::schedule( 5 );
	}

	/**
	 * „Erneut senden“ unter der Meldung einer Ablehnung (LGP-0225-004) - für eine Ursache, die nicht im Shop lag.
	 */
	public static function erneut_senden(): void {
		check_admin_referer( 'saldofest_settings_resend' );
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			\Saldofest\Admin\Guard::deny( 'einstellungen' );
		}
		self::nach_update();
		\Saldofest\Admin\Flash::set(
			'einstellungen_senden',
			__( 'Saldofest sendet Ihre Einstellungen in den nächsten Sekunden noch einmal an die Saldofest-App. Lehnt sie sie wieder ab, steht hier wieder, welche Angabe.', 'saldofest' )
		);
		$ziel = wp_get_referer() ? wp_get_referer() : admin_url();
		wp_safe_redirect( add_query_arg( 'sf_settings_resent', '1', $ziel ) );
		exit;
	}

	/**
	 * The one non-dismissible notice of this path: the server refuses the
	 * settings, so what it books with is not what the screen shows.
	 *
	 * It names the setting the app refused, leads to the settings, and offers "Erneut senden" for a cause that did not
	 * lie in the shop.
	 */
	public static function maybe_notice(): void {
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) || ! Connection::connected() ) {
			return;
		}
		if ( isset( $_GET['sf_settings_resent'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			$rueckmeldung = \Saldofest\Admin\Flash::take( 'einstellungen_senden' );
			if ( '' !== $rueckmeldung ) {
				echo '<div class="notice notice-info" lang="de" data-sf-weg="abgleich"><p>' . esc_html( $rueckmeldung ) . '</p></div>';
			}
		}
		$state = self::state();
		if ( ! $state['blocked'] ) {
			return;
		}
		echo '<div class="notice notice-error" lang="de" data-sf-weg="abgleich"><p>' . esc_html( self::ablehnung_satz( $state['last_error'], Einstellungsfeld::name( $state['last_feld'], self::wire_settings() ) ) ) . '</p><p>';
		echo '<a class="button button-primary" href="' . esc_url( \Saldofest\Admin\AdminPage::url( 'einstellungen' ) ) . '">' . esc_html__( 'Einstellungen öffnen', 'saldofest' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_settings_resend' ), 'saldofest_settings_resend' ) ) . '">' . esc_html__( 'Erneut senden', 'saldofest' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Der Satz zu einer abgelehnten Einstellung - rein (LGP-0225-004).
	 *
	 * @param string|null $code Der Code der Ablehnung.
	 * @param string|null $feld Der Name der Angabe (`Einstellungsfeld::name()`), oder null.
	 */
	public static function ablehnung_satz( ?string $code, ?string $feld ): string {
		$wirkung = __( 'Sie rechnet weiter mit dem zuletzt bestätigten Stand – Ihre Änderungen wirken dort erst, wenn sie angenommen sind.', 'saldofest' );
		if ( null === $feld ) {
			return sprintf(
				/* translators: %s: error code of the service, e.g. invalid_settings */
				__( 'Die Saldofest-App hat Ihre Einstellungen nicht angenommen (Kennung für den Support: %s).', 'saldofest' ),
				null === $code || '' === $code ? __( 'ohne Angabe', 'saldofest' ) : $code
			) . ' ' . $wirkung . ' ' . __( 'Senden Sie uns bitte die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' );
		}
		if ( 'unknown_field' === $code ) {
			return sprintf(
				/* translators: %s: name of the setting */
				__( 'Die Saldofest-App kennt die Angabe „%s“ nicht, die diese Plugin-Fassung sendet. Das liegt nicht an Ihren Eingaben.', 'saldofest' ),
				$feld
			) . ' ' . $wirkung . ' ' . __( 'Senden Sie uns bitte die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' );
		}
		return sprintf(
			/* translators: %s: name of the setting, like "Erlöskonto 7 %" */
			__( 'Die Saldofest-App hat Ihre Einstellungen nicht angenommen: Die Angabe „%s“ fehlt oder hat eine Form, die sie nicht annimmt.', 'saldofest' ),
			$feld
		) . ' ' . $wirkung . ' ' . __( 'Prüfen Sie die Angabe in den Einstellungen und speichern Sie – danach überträgt Saldofest sie von selbst.', 'saldofest' );
	}

	/**
	 * Persist the state.
	 *
	 * @param array<string, mixed> $state New state.
	 */
	private static function store( array $state ): void {
		update_option( self::OPTION_STATE, $state, false );
	}
}
