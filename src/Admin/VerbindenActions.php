<?php
/**
 * Einen Shop über die Saldofest-App verbinden (Blaupause 3.6/4.6; Bauplan
 * „Richtiger Shop“, E5; DECISIONS [761]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Checks\Einstellungsfeld;
use Saldofest\Installation;
use Saldofest\Log;
use Saldofest\Plugin;
use Saldofest\Settings;
use Saldofest\Sync\Besitznachweis;
use Saldofest\Sync\Client;
use Saldofest\Sync\Connection;
use Saldofest\Sync\DailySync;
use Saldofest\Sync\Leitung;
use Saldofest\Sync\Leitungsbild;
use Saldofest\Sync\PushQueue;
use Saldofest\Sync\SettingsPush;
use Saldofest\Sync\WireConnect;

defined( 'ABSPATH' ) || exit;

/**
 * Die zwei Handgriffe des Verbindens: hinaus in die App, und zurück.
 *
 * Bis zum 11.10.2026 tippte der Händler E-Mail-Adresse und Kontopasswort in
 * einen Dialog dieses Plugins, und das WordPress des Shops schickte beides an
 * den Dienst (LGP-0312-007) - bei einer Agentur das WordPress jedes Kunden,
 * also jede Erweiterung und jeder Mitarbeiter mit Zugang dort. Sogar Konten
 * entstanden hier.
 *
 * Jetzt geht es wie bei den Zahlungs- und Versanddiensten, die WooCommerce
 * kennt (OAuth mit PKCE und vorab hinterlegter Anfrage):
 *
 *   1. `start()` legt die Anfrage beim Dienst an und schickt den Browser mit
 *      nichts als ihrer Kennung in die App.
 *   2. Dort meldet sich der Kontoinhaber an (oder erstellt ein Konto) und gibt
 *      frei - mit Blick auf den Shop, seine Adresse und, bei einem Umzug, die
 *      bisherige Adresse.
 *   3. `zurueck()` nimmt Kennung und Einmalcode entgegen - nur, wenn DIESER
 *      WordPress-Benutzer die Anfrage selbst angelegt hat - und tauscht sie
 *      mit dem Prüfwert, den nur dieses Plugin kennt, gegen das Token.
 *
 * Der Merker (Kennung und Prüfwert) liegt 15 Minuten je Benutzer: Er ist der
 * `state` dieses Weges. Ohne ihn könnte ein Fremder seinen eigenen Code in den
 * Shop eines Opfers tragen und dessen Shop mit SEINEM Konto verbinden.
 */
final class VerbindenActions {

	/**
	 * Der Merker je WordPress-Benutzer (Transient-Präfix).
	 */
	private const MERKER = 'saldofest_verbinden_';

	/**
	 * So lange gilt die Anfrage im Dienst - und so lange der Merker.
	 */
	private const GUELTIG_SEKUNDEN = 900;

	/**
	 * Die vier Urteile über eine Rückkehr aus der App.
	 */
	public const FREMD     = 'fremd';
	public const ABBRUCH   = 'abbruch';
	public const OHNE_CODE = 'ohne_code';
	public const TAUSCHEN  = 'tauschen';

	/**
	 * Die Handgriffe anmelden.
	 */
	public static function register(): void {
		Guard::post( 'saldofest_verbinden', array( self::class, 'start' ), 'abgleich' );
		// Die Rückkehr ist ein GET: Die App navigiert den Browser hierher.
		// `admin-post.php` ruft `admin_post_*` für beide Methoden.
		Guard::post( 'saldofest_verbinden_zurueck', array( self::class, 'zurueck' ), 'abgleich' );
		add_filter( 'allowed_redirect_hosts', array( self::class, 'app_als_ziel' ) );
	}

	/**
	 * Die App ist ein erlaubtes Ziel von `wp_safe_redirect()` - genau sie.
	 *
	 * @param mixed $hosts Die bisher erlaubten Hosts.
	 * @return array<int, string>
	 */
	public static function app_als_ziel( $hosts ): array {
		$liste = is_array( $hosts ) ? array_values( array_map( 'strval', $hosts ) ) : array();
		$host  = wp_parse_url( AbgleichTab::app_url(), PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host && ! in_array( $host, $liste, true ) ) {
			$liste[] = $host;
		}
		return $liste;
	}

	/**
	 * Schritt 1: die Anfrage anlegen und in die App weiterleiten.
	 */
	public static function start(): void {
		check_admin_referer( 'saldofest_verbinden' );
		self::recht();
		$modus = isset( $_POST['sf_modus'] ) ? sanitize_key( wp_unslash( $_POST['sf_modus'] ) ) : WireConnect::MODUS_ANMELDEN;

		// Without openssl, `Connection::store()` cannot keep the key. Asked
		// BEFORE the first request to the service - otherwise the service would
		// already hold an access and "Es wurde nichts verbunden" would be false.
		if ( ! extension_loaded( 'openssl' ) ) {
			self::zurueck_mit( self::ohne_openssl() );
		}
		// The merchant signs in at the app address; an unencrypted or unusable
		// one is never opened, not even by falling back to the shipped one.
		$app = AppAdresse::abweichung();
		if ( 'api_url_plain' === $app || 'api_url_unusable' === $app ) {
			self::zurueck_mit( AppAdresse::satz( $app, AppAdresse::eingestellt() ) . ' ' . __( 'Es wurde nichts verbunden.', 'saldofest' ) );
		}
		if ( null === SettingsPush::wire_settings() ) {
			// The fee account may stay empty without a connection; the reconciliation books the fees on it.
			$ohne_gebuehren = Settings::wizard_done() && null === ( Settings::all()['fee_account'] ?? null );
			self::zurueck_mit(
				$ohne_gebuehren
					? __( 'Tragen Sie zuerst unter Einstellungen · Kontenzuordnung das Gebührenkonto ein — auf dieses Konto gehören die Gebühren von PayPal, Stripe und Klarna, die der Abgleich liefert. Es wurde nichts verbunden.', 'saldofest' )
					: __( 'Bitte schließen Sie zuerst die Einrichtung ab (Kontenzuordnung) — sie ist die Grundlage des Abgleichs. Es wurde nichts verbunden.', 'saldofest' )
			);
		}
		if ( null === Installation::schluessel() ) {
			self::zurueck_mit( __( 'Die Website-Adresse dieses Shops ist leer oder ungültig. Prüfen Sie sie unter Einstellungen → Allgemein → Website-Adresse (URL). Es wurde nichts verbunden.', 'saldofest' ) );
		}

		$verifier = WireConnect::pruefwert();
		$antwort  = Client::verbindungsanfrage(
			WireConnect::anfrage(
				array(
					'adresse'      => Installation::adresse(),
					'anzeige'      => home_url(),
					'rueckweg'     => self::rueckweg(),
					'umgebung'     => Installation::umgebung(),
					// Die alte Kennung, auch wenn ihr Token tot ist: Die App
					// erkennt daran Neuverbinden und Umzug - und entscheidet
					// mit dem Kontoinhaber, nicht mit dieser Installation (E6).
					'alte_site_id' => Connection::site_id(),
				),
				array(
					'shop_name'      => (string) get_bloginfo( 'name' ),
					'plugin_version' => SALDOFEST_VERSION,
				),
				WireConnect::herausforderung( $verifier ),
				$modus
			)
		);
		$kennung  = 201 === $antwort['code'] ? WireConnect::kennung( $antwort['body'] ) : null;
		if ( null === $kennung ) {
			self::zurueck_mit( self::fehlersatz( $antwort ), self::app_ziel( $antwort ) );
			return;
		}
		set_transient(
			self::MERKER . get_current_user_id(),
			array(
				'anfrage'  => $kennung,
				'verifier' => $verifier,
				'seit'     => time(),
			),
			self::GUELTIG_SEKUNDEN
		);
		// When the account holder approves, the service asks this shop whether it lodged the request; the challenge is
		// the answer (Sync\Besitznachweis). Kept apart from the per-user marker: the service does not know the user.
		Besitznachweis::merken( $kennung, WireConnect::herausforderung( $verifier ) );
		wp_safe_redirect( AbgleichTab::app_url() . '/verbinden/' . rawurlencode( $kennung ) );
		exit;
	}

	/**
	 * Der Rückweg aus der App: `admin-post.php` mit einer eigenen Marke.
	 *
	 * Der Dienst setzt nur seine eigenen Werte dazu (`saldofest_anfrage` und `saldofest_code` oder `saldofest_abbruch`);
	 * die Marke kommt unverändert zurück, und `zurueck()` prüft sie, bevor es etwas liest. Die Adresse geht roh an den
	 * Dienst - `wp_nonce_url()` maskierte das `&` und machte aus dem zweiten Wert einen anderen Namen.
	 */
	public static function rueckweg(): string {
		return add_query_arg(
			array(
				'action'   => 'saldofest_verbinden_zurueck',
				'_wpnonce' => wp_create_nonce( 'saldofest_verbinden_zurueck' ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Schritt 3: zurück aus der App - tauschen oder sagen, warum nicht.
	 *
	 * Zwei Schlösser: die Marke des Rückwegs (ohne sie brach ein fremder Link ein laufendes Verbinden ab) und der
	 * Merker dieses Benutzers, der `state` des Weges (RFC 6749, 10.12) - getauscht wird nur die eigene Kennung.
	 */
	public static function zurueck(): void {
		check_admin_referer( 'saldofest_verbinden_zurueck' );
		self::recht();
		$kennung    = isset( $_GET['saldofest_anfrage'] ) ? sanitize_text_field( wp_unslash( $_GET['saldofest_anfrage'] ) ) : '';
		$code       = isset( $_GET['saldofest_code'] ) ? sanitize_text_field( wp_unslash( $_GET['saldofest_code'] ) ) : '';
		$abbruch    = isset( $_GET['saldofest_abbruch'] );
		$schluessel = self::MERKER . get_current_user_id();
		$roh        = get_transient( $schluessel );
		$merker     = is_array( $roh ) ? $roh : null;

		$urteil = self::rueckkehr( $merker, $kennung, $code, $abbruch );
		if ( self::FREMD !== $urteil ) {
			// Ein Merker gilt für genau eine Rückkehr.
			delete_transient( $schluessel );
			// Und mit ihm die Antwort an den Dienst: Die Freigabe liegt hinter uns.
			Besitznachweis::vergessen( $kennung );
		}
		if ( self::ABBRUCH === $urteil ) {
			Flash::set( 'abgleich', __( 'Verbinden abgebrochen. Es wurde nichts verbunden und nichts geändert.', 'saldofest' ) );
			wp_safe_redirect( AdminPage::url( 'abgleich', array( 'sf_verbinden' => 'abgebrochen' ) ) );
			exit;
		}
		if ( self::FREMD === $urteil ) {
			Log::warn( 'verbinden_fremd', 'A return from the app did not match a connection this user started; nothing was exchanged.' );
			self::zurueck_mit( __( 'Diese Rückkehr aus der Saldofest-App gehört zu keinem Verbinden, das Sie hier in den letzten 15 Minuten begonnen haben. Es wurde nichts verbunden. Starten Sie das Verbinden hier noch einmal.', 'saldofest' ) );
			return;
		}
		if ( self::OHNE_CODE === $urteil ) {
			self::zurueck_mit( __( 'Die Saldofest-App hat keinen gültigen Freigabe-Code mitgegeben. Es wurde nichts verbunden. Starten Sie das Verbinden hier noch einmal.', 'saldofest' ) );
			return;
		}

		// Asked again before the exchange: the exchange creates the access at
		// the service, and a plugin that cannot store it would leave a key
		// nobody holds.
		if ( ! extension_loaded( 'openssl' ) ) {
			self::zurueck_mit( self::ohne_openssl() );
			return;
		}
		$settings = SettingsPush::wire_settings();
		if ( null === $settings || null === $merker ) {
			self::zurueck_mit( __( 'Bitte schließen Sie zuerst die Einrichtung ab (Kontenzuordnung) — sie ist die Grundlage des Abgleichs. Es wurde nichts verbunden.', 'saldofest' ) );
			return;
		}
		$ergebnis    = Client::connect(
			WireConnect::tausch(
				$kennung,
				$code,
				(string) $merker['verifier'],
				array(
					'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : null,
					'plugin_version' => SALDOFEST_VERSION,
				),
				$settings
			)
		);
		$credentials = 201 === $ergebnis['code'] ? WireConnect::credentials( $ergebnis['body'] ) : null;
		if ( null === $credentials ) {
			self::zurueck_mit(
				201 === $ergebnis['code']
					? __( 'Die Antwort der Saldofest-App war unvollständig. Es wurde nichts verbunden. Starten Sie das Verbinden noch einmal.', 'saldofest' )
					: self::fehlersatz( $ergebnis ),
				201 === $ergebnis['code'] ? '' : self::app_ziel( $ergebnis )
			);
			return;
		}

		// The site connected last - also after a disconnect by the user, which
		// deletes the access row.
		$vorher = Connection::letzte_site();
		Connection::store( $credentials['site_id'], $credentials['site_token'] );
		// The first baton of the new line, stored under the lock the report
		// also takes; while it is held, the report hands out a value at once
		// and the old baton counts as its predecessor.
		$stab = $credentials['stab'];
		\Saldofest\Sync\Stab::unter_riegel( static fn(): bool => \Saldofest\Sync\Stab::speichern( $stab ) );
		// The key of the key marks - always the same for this site.
		\Saldofest\Sync\Schluesselmarke::speichern( $credentials['marken_schluessel'] );
		// The account holder confirmed in the app that this is his shop - also
		// after a move, with both addresses in view. This installation becomes
		// home; whatever was open before it diverged waits for his decision.
		Installation::nach_verbinden();
		// The same site keeps what it owes; another site starts afresh.
		if ( null !== $vorher && $vorher === $credentials['site_id'] ) {
			PushQueue::nach_neuverbinden();
		} else {
			PushQueue::reset();
			// The catch-up months of the old site do not belong to the new account.
			DailySync::vergiss_nachholmonate();
		}
		// The exchange carried the same settings route 28 would send - the
		// service is up to date already.
		SettingsPush::mark_confirmed_by_connect( $settings );
		DailySync::ensure_scheduled();
		if ( null !== $vorher && $vorher === $credentials['site_id'] ) {
			// The same site: reconcile selectively instead of resending four months.
			DailySync::bald();
		} else {
			DailySync::initial_sync();
		}
		Client::flush_render_cache();
		wp_safe_redirect( AdminPage::url( 'abgleich', array( 'sf_connected' => '1' ) ) );
		exit;
	}

	/**
	 * Was eine Rückkehr aus der App bedeutet - ohne WordPress, damit es eine
	 * Probe lesen kann.
	 *
	 * Abbrechen heißt abbrechen, auch ohne passenden Merker: Gesagt wird dann
	 * nur, dass nichts geschah - und das stimmt immer. Getauscht wird nur eine
	 * Kennung, die DIESER Benutzer selbst angelegt hat (E5).
	 *
	 * @param array<string, mixed>|null $merker  Der Merker des Benutzers, oder null.
	 * @param string                    $kennung Die Kennung aus der Adresse.
	 * @param string                    $code    Der Einmalcode aus der Adresse.
	 * @param bool                      $abbruch Ob die App einen Abbruch meldet.
	 * @return string Eines der vier Urteile.
	 */
	public static function rueckkehr( ?array $merker, string $kennung, string $code, bool $abbruch ): string {
		if ( $abbruch ) {
			return self::ABBRUCH;
		}
		$angelegt = null === $merker ? null : ( $merker['anfrage'] ?? null );
		if ( ! is_string( $angelegt ) || '' === $kennung || ! hash_equals( $angelegt, $kennung ) || ! is_string( $merker['verifier'] ?? null ) ) {
			return self::FREMD;
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $code ) ) {
			return self::OHNE_CODE;
		}
		return self::TAUSCHEN;
	}

	/**
	 * Der Satz zu einer Ablehnung des Dienstes - für beide Schritte (Zustandsliste §2.4, „Verbinden“).
	 *
	 * Seit dem 12.10.2026 über dasselbe Urteil wie jeder andere Weg (`Leitung::urteil()`): Eine eigene Verweigerung des
	 * Plugins (unbrauchbare oder unverschlüsselte Adresse) hieß hier „nicht erreichbar“ (LGP-0225-012), das Ende der
	 * Testphase „kein aktives Abo mehr“ (LGP-0227-018), und eine Bremse von einer Minute „Warten Sie 15 Minuten“
	 * (LGP-0417-018). Jeder Satz endet damit, dass nichts verbunden wurde.
	 *
	 * @param array<string, mixed> $result Antwort.
	 */
	public static function fehlersatz( array $result ): string {
		$code   = Client::error_code( $result );
		$nichts = __( 'Es wurde nichts verbunden.', 'saldofest' );
		switch ( $code ) {
			case 'address_invalid':
				return __( 'Die Website-Adresse dieses Shops ist keine gültige Web-Adresse. Prüfen Sie sie unter Einstellungen → Allgemein → Website-Adresse (URL). Es wurde nichts verbunden.', 'saldofest' );
			case 'return_mismatch':
				// Der Code geht nur an den Host, den die App dem Kontoinhaber
				// zeigt, und nur über https (Gegenlesung 11.10.2026).
				return __( 'Saldofest kann den Rückweg in diese Verwaltung nicht bestätigen: Die WordPress-Verwaltung muss über https und unter derselben Adresse wie der Shop erreichbar sein (Einstellungen → Allgemein). Es wurde nichts verbunden.', 'saldofest' );
			case 'code_invalid':
				return __( 'Die Freigabe aus der Saldofest-App ist abgelaufen oder wurde schon verwendet. Es wurde nichts verbunden. Starten Sie das Verbinden hier noch einmal.', 'saldofest' );
			case 'site_limit_reached':
				return self::grenze_satz( $result ) . ' ' . $nichts;
			case 'address_taken':
				return __( 'Unter dieser Adresse ist in Ihrem Saldofest-Konto schon ein anderer Shop verbunden. Entfernen Sie ihn in der Saldofest-App, wenn er nicht mehr gebraucht wird, und verbinden Sie dann erneut.', 'saldofest' );
			case 'account_locked':
				return __( 'Ihr Saldofest-Konto ist gesperrt, weil die E-Mail-Adresse nicht bestätigt wurde. Lassen Sie sich die Bestätigungs-Mail in der Saldofest-App erneut senden.', 'saldofest' );
			case 'connect_conflict':
				return __( 'Dieser Shop wurde soeben von einer anderen Anfrage verbunden — vermutlich einem zweiten Klick. Laden Sie die Seite neu; sehr wahrscheinlich steht die Verbindung bereits.', 'saldofest' );
			case 'validation_failed':
				// LGP-2002-002 (Schritt 5.3): Die Saldofest-App nennt die Angabe; der Satz nennt sie so, wie sie in den
				// Einstellungen heißt. Bis zum 12.10.2026 hieß jede Ablehnung hier „Aktualisieren Sie das Plugin“ - auch
				// eine leere Erlöszeile, die kein Update füllt.
				$feld = Einstellungsfeld::name( Client::error_detail( $result, 'feld' ), SettingsPush::wire_settings() );
				return null === $feld
					? __( 'Die Angaben dieses Shops waren unvollständig oder in einem Format, das die Saldofest-App nicht annimmt. Es wurde nichts verbunden. Aktualisieren Sie das Saldofest-Plugin und versuchen Sie es erneut.', 'saldofest' )
					: sprintf(
						/* translators: %s: name of the setting, like "Erlöskonto 7 %" */
						__( 'Die Saldofest-App nimmt die Angabe „%s“ dieses Shops nicht an: Sie fehlt oder hat eine Form, die sie nicht kennt. Prüfen Sie sie und verbinden Sie dann erneut. Es wurde nichts verbunden.', 'saldofest' ),
						$feld
					);
			case 'rate_limited':
				return self::bremse_satz( $result );
			case 'plugin_outdated':
				// F-S11: dieselben Worte wie auf jedem anderen Bildschirm für diesen Zustand.
				return Leitungsbild::plugin_alt_satz( Client::error_detail( $result, 'min_version' ) ) . ' ' . $nichts;
			case 'contract_ahead':
				return __( 'Die Saldofest-App kennt diese Plugin-Fassung noch nicht; verbinden können Sie, sobald sie aktualisiert ist.', 'saldofest' ) . ' ' . $nichts;
			// Befund A12-02 (HP-01): Ein gekündigtes oder abgelaufenes Konto verbindet keinen Shop - und das Ende der
			// Testphase ist kein Abo-Ende (LGP-0227-018).
			// Paket 6 (LGP-0417-014, Neufund): Eine Testphase je Shop - dieser Shop hatte seine in einem früheren Konto. Ohne
			// diesen Fall stand hier der allgemeine Satz mit dem Code, und der Weg (ein Tarif) fehlte.
			case 'trial_already_used':
				return __( 'Für diesen Shop lief schon eine Testphase – in einem früheren Saldofest-Konto. Eine zweite gibt es nicht: Wählen Sie in der Saldofest-App unter Einstellungen · Abo einen Tarif, dann können Sie den Shop verbinden. Stimmt das nicht, schreiben Sie an support@saldofest.de.', 'saldofest' ) . ' ' . $nichts;
			case 'plan_required':
				return 'testphase' === Client::error_detail( $result, 'anlass' )
					? __( 'Ihre Testphase ist abgelaufen – wählen Sie in der Saldofest-App unter Einstellungen · Abo einen Tarif, dann können Sie den Shop verbinden.', 'saldofest' ) . ' ' . $nichts
					: __( 'Ihr Saldofest-Abo ist beendet – schließen Sie in der Saldofest-App unter Einstellungen · Abo wieder ein Abo ab, dann können Sie den Shop verbinden.', 'saldofest' ) . ' ' . $nichts;
		}
		$urteil = Leitung::urteil_der_antwort( $result, 'verbinden' );
		switch ( $urteil['zustand'] ) {
			case Leitung::L3_ADRESSE:
				return Client::origin_sentence( (string) $code, Client::base_url() ) . ' ' . $nichts;
			case Leitung::N1_GESPERRT:
			case Leitung::N2_ZERTIFIKAT:
				$details = $urteil['details'];
				if ( Leitung::N1_GESPERRT === $urteil['zustand'] ) {
					$details['host'] = (string) wp_parse_url( Client::base_url(), PHP_URL_HOST );
				}
				$satz = Leitungsbild::satz(
					array(
						'zustand' => $urteil['zustand'],
						'seit'    => null,
						'code'    => null,
						'ursache' => null,
						'details' => $details,
						'hinweis' => null,
					)
				);
				return $satz['text'] . ' ' . $nichts;
			case Leitung::V1_PLUGIN_ALT:
				return Leitungsbild::plugin_alt_satz( null ) . ' ' . $nichts;
			case Leitung::N3_STOERUNG:
				// Keine Antwort, eine Störung beim Dienst oder ein Vermittler ohne Umschlag: niemand hat abgelehnt. Nennt der
				// Dienst einen Code, den dieses Plugin nicht kennt, steht er im Satz darunter.
				if ( 429 === (int) $result['code'] ) {
					return self::bremse_satz( $result );
				}
				if ( 0 === (int) $result['code'] || null === $code || 'service_unavailable' === $code ) {
					return __( 'Die Saldofest-App antwortet gerade nicht. Versuchen Sie es in einigen Minuten erneut.', 'saldofest' ) . ' ' . $nichts;
				}
				break;
		}
		// An internal error has a request number; that is what support looks up, not the code.
		$vorgang = Client::vorgangsnummer( $result );
		if ( null !== $vorgang ) {
			return sprintf(
				/* translators: %s: request number (a UUID) of the failed request */
				__( 'Die Verbindung ist fehlgeschlagen: Bei der Saldofest-App ist ein interner Fehler aufgetreten. Es wurde nichts verbunden. Versuchen Sie es erneut — bleibt es dabei, nennen Sie uns die Vorgangsnummer %s.', 'saldofest' ),
				$vorgang
			);
		}
		// Sagt der Dienst etwas Unbekanntes, steht der Code im Satz - ohne ihn kann der Support nichts damit anfangen.
		return sprintf(
			/* translators: %s: technical error code from the service */
			__( 'Die Verbindung ist fehlgeschlagen (Code: %s). Versuchen Sie es erneut — bleibt es dabei, nennen Sie uns diesen Code.', 'saldofest' ),
			null !== $code && '' !== $code ? $code : (string) $result['code']
		);
	}

	/**
	 * Die Bremse beim Verbinden: seit [761] die Adressbremse von einer Minute - die 15-Minuten-Bremse gilt der Anmeldung in
	 * der App (LGP-0417-018). Nennt der Dienst die Wartezeit (`details.warte_s`), gilt sie.
	 *
	 * @param array<string, mixed> $result Antwort.
	 */
	private static function bremse_satz( array $result ): string {
		$sekunden = Client::error_detail( $result, 'warte_s' );
		$minuten  = null !== $sekunden && is_numeric( $sekunden ) ? max( 1, (int) ceil( (float) $sekunden / 60 ) ) : 1;
		return 1 === $minuten
			? __( 'Zu viele Versuche in kurzer Zeit. Warten Sie eine Minute und versuchen Sie es dann erneut. Es wurde nichts verbunden.', 'saldofest' )
			: sprintf(
				/* translators: %s: minutes to wait, always two or more */
				_n( 'Zu viele Versuche in kurzer Zeit. Warten Sie %s Minute und versuchen Sie es dann erneut. Es wurde nichts verbunden.', 'Zu viele Versuche in kurzer Zeit. Warten Sie %s Minuten und versuchen Sie es dann erneut. Es wurde nichts verbunden.', $minuten, 'saldofest' ),
				\Saldofest\Format::count( $minuten )
			);
	}

	/**
	 * Die Shop-Grenze des Kontos (LGP-6007-028): Der Rat „wechseln Sie in den Business-Tarif“ stimmte nur im Starter-Tarif
	 * - ein Business- oder Testkonto hat schon fünf. Nennt der Dienst Tarif und Grenze, sagt der Satz das Richtige; sonst
	 * schickt er dorthin, wo es steht.
	 *
	 * Durchsicht D3 (LGP-7080-554): Jede Zahl im Satz kommt aus der Antwort (`grenze`). „im Starter-Tarif einen Shop“,
	 * „bis zu fünf Shops“ und „erlaubt einen Shop, solange …“ standen fest im ausgelieferten Plugin; wie viele Shops
	 * Business umfasst, sagt die Ablehnung nicht - der Satz verweist dafür auf die Preisseite.
	 *
	 * @param array<string, mixed> $result Antwort.
	 */
	private static function grenze_satz( array $result ): string {
		$tarif  = Client::error_detail( $result, 'tarif' );
		$grenze = Client::error_detail( $result, 'grenze' );
		$zahl   = null !== $grenze && is_numeric( $grenze ) && (int) $grenze > 0 ? (int) $grenze : null;
		if ( 'starter' === $tarif ) {
			$satz = null === $zahl
				? __( 'Ihr Saldofest-Konto hat im Starter-Tarif keinen Platz für einen weiteren Shop.', 'saldofest' )
				/* translators: %s: shops the plan allows, from the service's answer */
				: sprintf( _n( 'Ihr Saldofest-Konto erlaubt im Starter-Tarif %s Shop.', 'Ihr Saldofest-Konto erlaubt im Starter-Tarif %s Shops.', $zahl, 'saldofest' ), \Saldofest\Format::count( $zahl ) );
			return $satz . ' ' . __( 'Entfernen Sie einen Shop in der Saldofest-App oder wechseln Sie in den Business-Tarif; wie viele Shops er umfasst, steht auf saldofest.de/preise.', 'saldofest' );
		}
		// Seit dem 12.10.2026 nennt der Dienst den Tarif (§4.22): ohne Testphase und ohne Tarif gilt die Grenze aus der Antwort.
		if ( 'ohne' === $tarif ) {
			$satz = null === $zahl
				? __( 'Ihr Saldofest-Konto hat keinen Platz für einen weiteren Shop, solange weder eine Testphase läuft noch ein Tarif gewählt ist.', 'saldofest' )
				/* translators: %s: shops the account allows without trial or plan, from the service's answer */
				: sprintf( _n( 'Ihr Saldofest-Konto erlaubt %s Shop, solange weder eine Testphase läuft noch ein Tarif gewählt ist.', 'Ihr Saldofest-Konto erlaubt %s Shops, solange weder eine Testphase läuft noch ein Tarif gewählt ist.', $zahl, 'saldofest' ), \Saldofest\Format::count( $zahl ) );
			return $satz . ' ' . __( 'Verbinden Sie in der Saldofest-App einen Zahlungsanbieter – damit beginnt die Testphase – oder wählen Sie einen Tarif; oder entfernen Sie dort einen Shop.', 'saldofest' );
		}
		if ( null !== $grenze && is_numeric( $grenze ) && (int) $grenze > 1 ) {
			return sprintf(
				/* translators: %s: maximum number of shops, two or more */
				__( 'Ihr Saldofest-Konto erlaubt höchstens %s Shops. Entfernen Sie einen Shop in der Saldofest-App – oder schreiben Sie uns, wenn Sie mehr brauchen.', 'saldofest' ),
				\Saldofest\Format::count( (int) $grenze )
			);
		}
		return __( 'Ihr Saldofest-Konto erlaubt keinen weiteren Shop. Entfernen Sie einen Shop in der Saldofest-App; wie viele Shops Ihr Tarif erlaubt, steht dort unter Einstellungen · Abo.', 'saldofest' );
	}

	/**
	 * Verbinden begründet ein Abo und gibt einem Shop das Konto - ein Handgriff
	 * für Administratoren (Befund B-9).
	 */
	private static function recht(): void {
		if ( ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			Guard::deny( 'verbinden', __( 'Nur ein Benutzerkonto mit Administratorrechten kann den Shop mit Saldofest verbinden — das betrifft das Saldofest-Konto.', 'saldofest' ) );
		}
	}

	/**
	 * Der Satz, wenn diesem Server die Erweiterung openssl fehlt (LGP-0225-009).
	 */
	private static function ohne_openssl(): string {
		return __( 'Diesem Server fehlt die PHP-Erweiterung OpenSSL, ohne die Saldofest keinen Zugangsschlüssel sicher speichern kann. Es wurde nichts verbunden. Bitten Sie Ihren Hoster, OpenSSL für PHP einzuschalten, und verbinden Sie dann erneut.', 'saldofest' );
	}

	/**
	 * Back to the Abgleich tab, with the sentence and, where the sentence asks
	 * for a step in the app, the page of the app it names.
	 *
	 * Both stay on the server; the address only carries the flag.
	 *
	 * @param string $satz What the merchant reads.
	 * @param string $ziel Key of the app page (`app_ziel()`), or ''.
	 */
	private static function zurueck_mit( string $satz, string $ziel = '' ): void {
		Flash::set( 'abgleich', $satz );
		Flash::set( AbgleichTab::FLASH_APP_ZIEL, $ziel );
		wp_safe_redirect( AdminPage::url( 'abgleich', array( 'sf_sync_error' => '1' ) ) );
		exit;
	}

	/**
	 * The page of the app a refusal sends the merchant to - as a key, or ''
	 * when the sentence asks for nothing in the app.
	 *
	 * Every refusal whose sentence names a step in the app has a key here, so
	 * the notice can carry the link to that page (`app_ziel_link()`).
	 *
	 * @param array<string, mixed> $result Answer of the service.
	 */
	public static function app_ziel( array $result ): string {
		switch ( Client::error_code( $result ) ) {
			case 'address_taken':
			case 'site_limit_reached':
				return 'shops';
			case 'trial_already_used':
			case 'plan_required':
				return 'abo';
			case 'account_locked':
				return 'anmelden';
		}
		return '';
	}

	/**
	 * The link for a key from `app_ziel()` - finished, escaped HTML, or ''.
	 *
	 * @param string $ziel Key: 'shops', 'abo' or 'anmelden'.
	 */
	public static function app_ziel_link( string $ziel ): string {
		switch ( $ziel ) {
			case 'shops':
				return AbgleichTab::app_link( '/einstellungen#shops', __( 'Shops in der Saldofest-App öffnen', 'saldofest' ) );
			case 'abo':
				return AbgleichTab::abo_link();
			case 'anmelden':
				return AbgleichTab::app_link( '/anmelden', __( 'Zur Anmeldung in der Saldofest-App', 'saldofest' ) );
		}
		return '';
	}
}
