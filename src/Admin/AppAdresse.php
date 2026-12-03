<?php
/**
 * Die Adresse der Saldofest-App - geprüft wie die des Dienstes (Paket 2, Schritt 5.2; LGP-0422-012, Zustandsliste
 * §4.4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Sync\Client;

defined( 'ABSPATH' ) || exit;

/**
 * Wohin die Knöpfe zur Saldofest-App führen.
 *
 * Bis zum 12.10.2026 ließ sich `SALDOFEST_APP_URL` - das Ziel jedes Knopfes „Saldofest-App öffnen“, also auch der
 * Anmeldeseite, auf der der Händler sein Passwort eintippt - in der wp-config.php still umbiegen, auf http oder eine
 * fremde Adresse; für die Dienstadresse gab es seit A11-02 einen Hinweis und seit A17-14 eine Sperre. Jetzt gilt dieselbe
 * Regel (`Client::origin_divergence()`): Eine unverschlüsselte oder unbrauchbare Adresse gilt nicht, die Knöpfe führen
 * zur ausgelieferten, und Verbinden hält an (`VerbindenActions::start()`). Eine andere https-Adresse bleibt erlaubt -
 * die Prüfstrecke braucht sie - und steht als gelber Hinweis da.
 *
 * Eine eigene Klasse und nicht der Reiter: Das Protokollieren schreibt eine Marke, und ein Reiter schreibt beim
 * Anzeigen nichts (`PackageContractTest`).
 */
final class AppAdresse {

	/** Die Marke, unter der eine abweichende App-Adresse einmal protokolliert ist. */
	private const NOTIERT = 'saldofest_app_origin_noted';

	/**
	 * Die Adresse, zu der die Knöpfe führen.
	 */
	public static function url(): string {
		return self::url_aus( self::eingestellt() );
	}

	/**
	 * Die eingestellte Adresse, ungeprüft - für die Sätze, die sie nennen.
	 */
	public static function eingestellt(): string {
		return untrailingslashit( defined( 'SALDOFEST_APP_URL' ) ? (string) SALDOFEST_APP_URL : AbgleichTab::APP_AUSGELIEFERT );
	}

	/**
	 * Wie die eingestellte Adresse von der ausgelieferten abweicht - oder null.
	 */
	public static function abweichung(): ?string {
		return Client::origin_divergence( self::eingestellt(), AbgleichTab::APP_AUSGELIEFERT );
	}

	/**
	 * Die Adresse, zu der die Knöpfe führen - rein.
	 *
	 * @param string $eingestellt Die eingestellte Adresse.
	 */
	public static function url_aus( string $eingestellt ): string {
		$abweichung = Client::origin_divergence( $eingestellt, AbgleichTab::APP_AUSGELIEFERT );
		return 'api_url_plain' === $abweichung || 'api_url_unusable' === $abweichung ? AbgleichTab::APP_AUSGELIEFERT : $eingestellt;
	}

	/**
	 * Der Satz zu einer abweichenden Adresse.
	 *
	 * @param string $reason Kennung aus `Client::origin_divergence()`.
	 * @param string $url    Die eingestellte Adresse.
	 */
	public static function satz( string $reason, string $url ): string {
		if ( 'api_url_unusable' === $reason ) {
			return sprintf(
				/* translators: %s: configured app address */
				__( 'In der wp-config.php ist SALDOFEST_APP_URL auf „%s“ gesetzt – das ist keine gültige Web-Adresse. Die Knöpfe zur Saldofest-App führen deshalb zur ausgelieferten Adresse, und Verbinden ist gesperrt, bis die Zeile berichtigt oder entfernt ist. Bitten Sie die Person, die Ihren Server betreut, darum.', 'saldofest' ),
				$url
			);
		}
		if ( 'api_url_plain' === $reason ) {
			return sprintf(
				/* translators: %s: configured app address */
				__( 'In der wp-config.php ist SALDOFEST_APP_URL auf „%s“ gesetzt – ohne Verschlüsselung (http). Über diese Adresse melden Sie sich beim Verbinden an; die Knöpfe zur Saldofest-App führen deshalb zur ausgelieferten Adresse, und Verbinden ist gesperrt, bis die Zeile berichtigt oder entfernt ist. Bitten Sie die Person, die Ihren Server betreut, darum.', 'saldofest' ),
				$url
			);
		}
		return sprintf(
			/* translators: 1: configured app address, 2: shipped app address */
			__( 'Die Knöpfe zur Saldofest-App führen zu „%1$s“ statt zu „%2$s“ (SALDOFEST_APP_URL in der wp-config.php). Das ist normal, wenn hier entwickelt oder geprüft wird; war es nicht Ihre Entscheidung, lassen Sie es von der Person prüfen, die Ihren Server betreut.', 'saldofest' ),
			$url,
			AbgleichTab::APP_AUSGELIEFERT
		);
	}

	/**
	 * Der Hinweis zu einer abweichenden Adresse - rot, wenn sie nicht gilt, gelb, wenn sie anderswohin führt.
	 */
	public static function hinweis(): void {
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			return;
		}
		$reason = self::abweichung();
		if ( null === $reason ) {
			return;
		}
		printf(
			'<div class="notice notice-%1$s" lang="de" data-sf-weg="abgleich"><p>%2$s</p></div>',
			esc_attr( 'api_url_redirected' === $reason ? 'warning' : 'error' ),
			esc_html( self::satz( $reason, self::eingestellt() ) )
		);
	}

	/**
	 * Einmal ins Protokoll je Adresse - wie `Client::note_origin()`.
	 */
	public static function notiere(): void {
		$url    = self::eingestellt();
		$reason = self::abweichung();
		if ( null === $reason ) {
			if ( '' !== (string) get_option( self::NOTIERT, '' ) ) {
				delete_option( self::NOTIERT );
			}
			return;
		}
		if ( (string) get_option( self::NOTIERT, '' ) === $url ) {
			return;
		}
		update_option( self::NOTIERT, $url, false );
		\Saldofest\Log::warn(
			'app_url_diverted',
			'The app origin differs from the shipped one.',
			array(
				'reason' => $reason,
				'url'    => $url,
			)
		);
	}
}
