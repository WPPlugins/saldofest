<?php
/**
 * One way through every admin action of the plugin.
 *
 * Each `admin_post_` handler of the plugin is registered here. The guard answers the three ways an action can
 * end before its own code has decided anything, the same way for every handler:
 *
 * - The action throws: the detail goes into the event log, the merchant reads one sentence on the tab the
 *   action started from. A PHP fatal error is not an exception; WordPress' recovery mode handles it.
 * - The page was open too long and its security token expired: nothing is changed, the tab says so, and a form
 *   that can keep its draft gets the typed values back - but only when the request came from this shop's own
 *   administration. A failed token is also what a forged request from another site looks like; its values must
 *   never reach the form as if the merchant had typed them.
 * - The login expired: the merchant is sent to the login and, after it, back to the tab.
 *
 * And it is the one door for an account without the needed rights (`deny()`).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Registers admin-post handlers with a common failure path.
 */
final class Guard {

	/**
	 * Query flag that tells a tab a failure notice is waiting for it.
	 */
	public const FAILED = 'sf_failed';

	/**
	 * Query flag after a login that had expired while a form was sent.
	 */
	public const ABGEMELDET = 'sf_abgemeldet';

	/**
	 * The action that is running right now, while its handler runs.
	 *
	 * @var array{action: string, surface: string, satz: callable|null}|null
	 */
	private static $laufend = null;

	/**
	 * Register one admin-post handler behind the common failure path.
	 *
	 * @param string               $action   Action name without the `admin_post_` prefix.
	 * @param callable             $handler  The handler.
	 * @param string               $surface  Tab slug to return to, e.g. 'export'.
	 * @param array<string, mixed> $optionen 'satz': callable returning the sentence after a technical failure,
	 *                                       when the general one would point at the wrong way out (a callable,
	 *                                       because translations are not loaded yet when actions are
	 *                                       registered).
	 */
	public static function post( string $action, callable $handler, string $surface, array $optionen = array() ): void {
		$lauf = array(
			'action'  => $action,
			'surface' => $surface,
			'satz'    => isset( $optionen['satz'] ) && is_callable( $optionen['satz'] ) ? $optionen['satz'] : null,
		);
		add_action(
			'admin_post_' . $action,
			static function () use ( $lauf, $handler ): void {
				self::$laufend = $lauf;
				try {
					$handler();
				} catch ( \Throwable $error ) {
					self::fail( $lauf['action'], $lauf['surface'], $error, $lauf['satz'] );
				}
				self::$laufend = null;
			}
		);
		add_action(
			'admin_post_nopriv_' . $action,
			static function () use ( $surface ): void {
				wp_safe_redirect( self::anmelden_ziel( $surface ) );
				exit;
			}
		);
		// WordPress announces a failed token check before it prints its own page and stops.
		add_action( 'check_admin_referer', array( self::class, 'nonce_geprueft' ), 10, 2 );
	}

	/**
	 * After WordPress checked the security token of a request: when the check failed inside one of the
	 * plugin's actions, answer on the tab instead of WordPress' bare "link expired" page.
	 *
	 * @param string    $nonce_action The token's action.
	 * @param false|int $result       False when the token was invalid or expired.
	 */
	public static function nonce_geprueft( $nonce_action, $result ): void {
		unset( $nonce_action );
		if ( false !== $result || null === self::$laufend ) {
			return;
		}
		wp_safe_redirect( self::abgelaufen_ziel( self::$laufend['surface'] ) );
		exit;
	}

	/**
	 * Where an expired page leads: its tab, with the sentence that nothing was done.
	 *
	 * Nothing of the request is read: posted data is processed only after a valid nonce, and a failed token is also what
	 * a forged request looks like.
	 *
	 * @param string $surface Tab slug.
	 */
	public static function abgelaufen_ziel( string $surface ): string {
		Flash::set( self::key( $surface ), self::abgelaufen_satz() );
		return AdminPage::url( $surface, array( self::FAILED => '1' ) );
	}

	/**
	 * The sentence for an expired page.
	 */
	public static function abgelaufen_satz(): string {
		return __( 'Die Seite war zu lange geöffnet, deshalb wurde nichts ausgeführt. Versuchen Sie es auf der neu geladenen Seite noch einmal.', 'saldofest' );
	}

	/**
	 * The login page for a form sent after the login expired; after the login the merchant lands on the tab,
	 * which says that nothing was saved.
	 *
	 * @param string $surface Tab slug.
	 */
	public static function anmelden_ziel( string $surface ): string {
		return wp_login_url( AdminPage::url( $surface, array( self::ABGEMELDET => '1' ) ), true );
	}

	/**
	 * The sentence on the tab after such a login.
	 */
	public static function abgemeldet_satz(): string {
		return __( 'Ihre Anmeldung war abgelaufen, deshalb wurde nichts gespeichert. Bitte geben Sie Ihre Änderung noch einmal ein.', 'saldofest' );
	}

	/**
	 * The failure path: log the detail, keep the sentence, return.
	 *
	 * @param string        $action  Action name.
	 * @param string        $surface Tab slug.
	 * @param \Throwable    $error   What was thrown.
	 * @param callable|null $satz    The action's own sentence, or null for the general one.
	 */
	private static function fail( string $action, string $surface, \Throwable $error, ?callable $satz = null ): void {
		// The detail is for whoever reads the event log; it never reaches a screen, which is why it may carry the
		// class name and the message.
		Log::error(
			'admin_action_failed',
			get_class( $error ) . ': ' . $error->getMessage(),
			array(
				'reason' => $action,
				'code'   => 'F-P17',
			)
		);
		Flash::set( self::key( $surface ), null !== $satz ? (string) $satz() : self::sentence() );
		wp_safe_redirect( AdminPage::url( $surface, array( self::FAILED => '1' ) ) );
		exit;
	}

	/**
	 * The sentence after a technical failure. The action may have done part of its work before it failed, so the
	 * sentence promises nothing about that and asks to check first. The invoice module answers the failure it
	 * can name itself (F-E02 in `Invoice\Issuer`); this one is for everything nobody could name in advance.
	 */
	public static function sentence(): string {
		return __( 'Die Aktion konnte technisch nicht abgeschlossen werden. Prüfen Sie, ob Ihre Änderung trotzdem übernommen wurde, bevor Sie es erneut versuchen. Bleibt der Fehler bestehen, senden Sie uns bitte die Diagnosedatei aus Hilfe & Diagnose (Kennung für den Support: F-P17).', 'saldofest' );
	}

	/**
	 * The sentence when the diagnose file itself could not be built - the general sentence would send the
	 * merchant to exactly that button.
	 */
	public static function diagnose_satz(): string {
		return sprintf(
			/* translators: %s: support e-mail address */
			__( 'Die Diagnosedatei ließ sich nicht erstellen. Schreiben Sie uns bitte an %s mit Ihrer WooCommerce-Version und der Kennung F-P17.', 'saldofest' ),
			SALDOFEST_SUPPORT_MAIL
		);
	}

	/**
	 * The door for an account without the needed rights - once for the whole plugin.
	 *
	 * The way back is WordPress' own (`back_link`): it leads to where the click happened, even when this account
	 * may not see the Saldofest page at all.
	 *
	 * @param string $was   The action in one word, for the event log; never shown. Inside a registered
	 *                      action the log names that action instead, so the two cannot disagree.
	 * @param string $grund The particular first sentence, when this door knows one; empty: the general one. The
	 *                      other two answers - nothing was changed, and the way out - never depend on it.
	 */
	public static function deny( string $was = '', string $grund = '' ): void {
		$name = null !== self::$laufend ? self::$laufend['action'] : $was;
		if ( '' !== $name ) {
			// Whoever was refused tried it, and an operator should be able to see a pattern.
			Log::warn(
				'permission_denied',
				$name,
				array(
					'reason' => $name,
					'code'   => 'F-P20',
				)
			);
		}
		// The window title says what happened, without blame (Blaupause 11.3); the sentence below says why. Every refusal
		// page of this plugin is drawn by `Fehlerseite`, which escapes where it prints.
		\Saldofest\Fehlerseite::satz( self::denial_sentence( $grund ), __( 'Aktion nicht ausgeführt', 'saldofest' ), 403 );
	}

	/**
	 * The refusal answers three questions: what happened (the action did not run), what it means (nothing was
	 * changed) and what to do (ask someone with administrator rights). Only the first sentence changes; three
	 * whole sentences and no assembled fragments, so every language can translate them.
	 *
	 * The general reason names no capability: that is developer language. A door that can name the missing role
	 * passes its own first sentence.
	 *
	 * @param string $grund The particular first sentence, or empty.
	 */
	public static function denial_sentence( string $grund = '' ): string {
		$erster = '' !== $grund
			? $grund
			: __( 'Diese Aktion wurde nicht ausgeführt, weil Ihr Benutzerkonto in diesem Shop nicht die nötigen Rechte hat.', 'saldofest' );
		return $erster . ' ' . __( 'Es wurde nichts geändert. Bitten Sie jemanden mit Administratorrechten darum, oder melden Sie sich mit einem solchen Benutzerkonto an.', 'saldofest' );
	}

	/**
	 * Flash key of one surface. Prefixed, so a failure notice can never be taken for the ordinary notice of the
	 * same tab.
	 *
	 * @param string $surface Tab slug.
	 */
	public static function key( string $surface ): string {
		return 'failure:' . $surface;
	}
}
