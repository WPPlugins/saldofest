<?php
/**
 * Was der Händler über die Leitung liest: ein Hauptzustand je Bildschirm, ein Satz je Zustand (Paket 2, Schritt 5.2,
 * Phase C; DECISIONS [763]; Zustandsliste §1.3, §2).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Format;

defined( 'ABSPATH' ) || exit;

/**
 * Der Hauptzustand und sein Satz.
 *
 * Bis zum 12.10.2026 setzte jeder Bildschirm seine Sätze selbst zusammen: Der globale Hinweis, der Abgleich-Reiter und
 * die Einstellungen fragten je vier Zustände in eigener Reihenfolge ab, hängten den Hinweis des Dienstes an den eigenen
 * Satz (zwei widersprüchliche Uhr-Sätze, LGP-0207-003) und sagten bei jedem Zustand „es geht nichts verloren“ - auch
 * dort, wo nichts mehr ankam (LGP-0226-018). Auf dem Reiter standen dazu drei Kästen untereinander (LGP-5153-011).
 *
 * Hier steht der Satz EINMAL (G3: der Satz gehört dem Plugin, die Tatsachen dem Dienst), gebaut aus Zustand und
 * `details`. Den Hinweis des Dienstes zeigt er nur bei einer Ursache, die das Plugin nicht kennt - und jede Fläche zeigt
 * höchstens einen Hauptzustand (G4).
 */
final class Leitungsbild {

	/** Lokal: Diesem Server fehlt OpenSSL (L2). */
	public const L2_OPENSSL = 'openssl';
	/** Lokal: Der gespeicherte Zugangsschlüssel lässt sich nicht lesen (L4, F-P18). */
	public const L4_SCHLUESSEL = 'schluessel';
	/** Lokal: WP-Cron startet die Übertragung nicht (L5, F-P19). */
	public const L5_ZEITPLAN = 'zeitplan';

	/** Ab wann eine Störung auf jeder Seite steht und nicht nur grau auf der Karte (F-P04). */
	public const STOERUNG_HINWEIS_S = 86400;

	/** Ab wann „die Saldofest-App kennt die Fassung noch nicht“ um „melden Sie es uns“ wächst (V2). */
	public const APP_ALT_MELDEN_S = 3 * 86400;

	/** Wie lange der alte Schlüssel nach einer Erneuerung noch gilt (Dienst, Route 2). */
	public const ERNEUERUNG_FRIST_S = 86400;

	/** Wie viele geparkte Bestellungen der Satz beim Namen nennt (D1). */
	public const PARKLISTE_NAMEN = 10;

	/**
	 * Die Zeile des Fehlerkatalogs je Zustand (Blaupause 6.1/6.4) - für die Diagnosedatei, damit der Support den Satz
	 * findet, den der Händler gelesen hat.
	 */
	public const KATALOG = array(
		self::L2_OPENSSL                => 'F-P28',
		self::L4_SCHLUESSEL             => 'F-P18',
		self::L5_ZEITPLAN               => 'F-P19',
		Leitung::N1_GESPERRT            => 'F-P24',
		Leitung::N2_ZERTIFIKAT          => 'F-P25',
		Leitung::N3_STOERUNG            => 'F-P04',
		Leitung::N4_WEITERLEITUNG       => 'F-P26',
		Leitung::Z1_GETRENNT            => 'F-P05',
		Leitung::Z2_UMGEZOGEN           => 'F-P05',
		Leitung::Z3_UNBEKANNT           => 'F-P21',
		Leitung::Z4_UHR                 => 'F-P11',
		Leitung::Z5_KOPFZEILEN          => 'F-P22',
		Leitung::Z6A_ERNEUERUNG_OFFEN   => 'F-P23',
		Leitung::Z6B_ERNEUERUNG_ERSETZT => 'F-P23',
		Leitung::Z7_GEGABELT            => 'F-P29',
		Leitung::Z8_KOPIE               => 'F-P30',
		Leitung::V1_PLUGIN_ALT          => 'F-S11',
		Leitung::V2_APP_ALT             => 'F-S18',
		Leitung::V3_SYSTEMATISCH        => 'F-P27',
		Leitung::K1_KONTO_GESPERRT      => 'F-S16',
		Leitung::K2_SHOP_PAUSIERT       => 'F-S16',
		Leitung::K3_TESTPHASE_ENDE      => 'F-S16',
		Leitung::K4_ABO_ENDE            => 'F-S16',
	);

	/**
	 * Der Hauptzustand - der erste, der zutrifft (Zustandsliste §2.1) - oder null, wenn es nichts zu sagen gibt.
	 *
	 * Die lokalen Lagen werden bei jedem Lesen festgestellt, nie gespeichert; danach gilt der gespeicherte Dienstzustand,
	 * die jüngste Antwort, gleich von welchem Weg. Eine unbestätigte Erneuerung steht über allem außer Trennung und
	 * unbekanntem Zugang, solange ihre Frist läuft.
	 *
	 * @param int|null                  $jetzt    Unix-Sekunden.
	 * @param array<string, mixed>|null $vorschau Was eigene Abrufe am Zustand ändern werden (`Leitung::vorschau()`) - der
	 *                                            Abgleich-Reiter zeigt das sofort und speichert erst nach der Ausgabe (G6).
	 * @return array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null}|null
	 */
	public static function haupt( ?int $jetzt = null, ?array $vorschau = null ): ?array {
		$jetzt = null === $jetzt ? time() : $jetzt;
		if ( \Saldofest\Installation::angehalten() ) {
			return self::lage( Leitung::L1_ANGEHALTEN );
		}
		if ( null !== $vorschau && true === ( $vorschau['getrennt'] ?? false ) && ! Connection::disconnected() ) {
			// Der eigene Abruf hat eben den Widerruf gemeldet; gespeichert wird er nach der Ausgabe.
			$lage         = self::lage( Leitung::Z1_GETRENNT );
			$lage['seit'] = $jetzt;
			return $lage;
		}
		if ( Connection::disconnected() ) {
			$state = Connection::state();
			return array(
				'zustand' => null === Connection::umgezogen_nach() ? Leitung::Z1_GETRENNT : Leitung::Z2_UMGEZOGEN,
				'seit'    => $state['since'],
				'code'    => $state['reason'],
				'ursache' => null,
				'details' => array( 'erneuerung' => Leitung::erneuerung() ),
				'hinweis' => null,
			);
		}
		if ( ! Connection::enrolled() ) {
			return null;
		}
		if ( ! Connection::kann_verschluesseln() ) {
			return self::lage( self::L2_OPENSSL );
		}
		$adresse    = Client::base_url();
		$abweichung = Client::origin_divergence( $adresse );
		if ( 'api_url_plain' === $abweichung || 'api_url_unusable' === $abweichung ) {
			return self::lage(
				Leitung::L3_ADRESSE,
				array(
					'eingestellt' => $adresse,
					'art'         => $abweichung,
				)
			);
		}
		if ( class_exists( '\WP_Http' ) && ( new \WP_Http() )->block_request( $adresse ) ) {
			return self::lage( Leitung::N1_GESPERRT, array( 'host' => (string) wp_parse_url( $adresse, PHP_URL_HOST ) ) );
		}
		if ( Connection::token_unreadable() ) {
			$lage         = self::lage( self::L4_SCHLUESSEL );
			$lage['seit'] = Connection::unreadable_since();
			return $lage;
		}
		$stand = null === $vorschau ? Leitung::stand() : ( is_array( $vorschau['stand'] ?? null ) ? $vorschau['stand'] : null );
		$marke = null === $vorschau ? Leitung::erneuerung() : ( is_array( $vorschau['erneuerung'] ?? null ) ? $vorschau['erneuerung'] : null );
		if ( null !== $marke && ( null === $stand || Leitung::Z3_UNBEKANNT !== $stand['zustand'] ) ) {
			return array(
				'zustand' => $marke['zustand'],
				'seit'    => $marke['versucht_am'],
				'code'    => null,
				'ursache' => null,
				'details' => array( 'frist' => $marke['versucht_am'] + self::ERNEUERUNG_FRIST_S ),
				'hinweis' => null,
			);
		}
		if ( null !== $stand && Leitung::N3_STOERUNG !== $stand['zustand'] ) {
			return self::aus_stand( $stand );
		}
		if ( PushQueue::stalled() ) {
			return self::lage( self::L5_ZEITPLAN );
		}
		return null === $stand ? null : self::aus_stand( $stand );
	}

	/**
	 * Eine lokale Lage als Hauptzustand.
	 *
	 * @param string               $zustand Der Zustand.
	 * @param array<string, mixed> $details Was der Satz braucht.
	 * @return array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null}
	 */
	private static function lage( string $zustand, array $details = array() ): array {
		return array(
			'zustand' => $zustand,
			'seit'    => null,
			'code'    => null,
			'ursache' => null,
			'details' => $details,
			'hinweis' => null,
		);
	}

	/**
	 * Der gespeicherte Dienstzustand als Hauptzustand.
	 *
	 * @param array{zustand: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, seit: int} $stand Aus `Leitung::stand()`.
	 * @return array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null}
	 */
	private static function aus_stand( array $stand ): array {
		return array(
			'zustand' => $stand['zustand'],
			'seit'    => $stand['seit'],
			'code'    => $stand['code'],
			'ursache' => $stand['ursache'],
			'details' => $stand['details'],
			'hinweis' => $stand['hinweis'],
		);
	}

	/**
	 * Satz, Ton und Knopf eines Hauptzustands (Zustandsliste §1.3).
	 *
	 * `ton` ist `error`, wenn nichts mehr übertragen wird und ein Mensch etwas tun muss, `warning`, wenn es von selbst
	 * vergeht oder nur Auskunft ist, `info` für die Störung unter 24 Stunden. `knopf` nennt Beschriftung, Ziel und das
	 * Recht, das ihn braucht; ohne das Recht steht der Satz allein.
	 *
	 * @param array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null} $haupt Aus `haupt()`.
	 * @param int|null                                                                                                                             $jetzt Unix-Sekunden.
	 * @return array{text: string, ton: string, knopf: array{text: string, ziel: string, art: string, recht: string}|null}
	 */
	public static function satz( array $haupt, ?int $jetzt = null ): array {
		$jetzt   = null === $jetzt ? time() : $jetzt;
		$details = $haupt['details'];
		$seit    = null === $haupt['seit'] ? null : Format::zeitpunkt_de( $haupt['seit'] );
		switch ( $haupt['zustand'] ) {
			case self::L2_OPENSSL:
				return self::ohne_knopf( 'error', __( 'Diesem Server fehlt die PHP-Erweiterung OpenSSL. Ohne sie kann Saldofest seinen Zugangsschlüssel nicht lesen und überträgt nichts an die Saldofest-App; Ihre Bestellungen bleiben im Shop vorgemerkt. Bitten Sie Ihren Hoster, OpenSSL für PHP einzuschalten – danach läuft die Übertragung von selbst weiter.', 'saldofest' ) );
			case Leitung::L3_ADRESSE:
				return self::ohne_knopf( 'error', Client::origin_sentence( (string) ( $details['art'] ?? '' ), (string) ( $details['eingestellt'] ?? '' ) ) );
			case Leitung::N1_GESPERRT:
				$host = (string) ( $details['host'] ?? '' );
				return self::ohne_knopf(
					'error',
					sprintf(
						/* translators: 1: a line of PHP code for wp-config.php (do not translate), 2: host name of the Saldofest service */
						__( 'WordPress sperrt in diesem Shop ausgehende Verbindungen (WP_HTTP_BLOCK_EXTERNAL in der wp-config.php), auch die zur Saldofest-App. Es wird nichts übertragen; Ihre Bestellungen bleiben vorgemerkt. Geben Sie die Adresse in derselben Datei frei: %1$s – steht dort schon eine Liste, ergänzen Sie %2$s. Oder bitten Sie die Person, die Ihren Server betreut, darum.', 'saldofest' ),
						"define( 'WP_ACCESSIBLE_HOSTS', '" . $host . "' );",
						$host
					)
				);
			case self::L4_SCHLUESSEL:
				return self::mit_knopf( 'error', Connection::key_unreadable_sentence(), self::neu_verbinden() );
			case self::L5_ZEITPLAN:
				// Paket 2, Schritt 5.9: der Satz des Zeitplans - mit allem, was wartet, und der belegten Ursache.
				$lage = \Saldofest\Zeitplan::lage();
				return self::ohne_knopf(
					'error',
					null === $lage ? __( 'Geplante Aufgaben von Saldofest laufen nicht: Der Zeitplan von WordPress (WP-Cron) hat sie seit Stunden nicht mehr gestartet. Nichts geht verloren – alles läuft danach von selbst weiter.', 'saldofest' ) : \Saldofest\Zeitplan::satz( $lage )
				);
			case Leitung::Z1_GETRENNT:
			case Leitung::Z2_UMGEZOGEN:
				return self::mit_knopf( 'error', Connection::disconnected_sentence(), self::neu_verbinden() );
			case Leitung::Z3_UNBEKANNT:
				return self::mit_knopf( 'error', __( 'Die Saldofest-App erkennt den Zugangsschlüssel dieses Shops nicht mehr, und Wiederholen ändert daran nichts. Es wird nichts übertragen; Ihre Bestellungen bleiben vorgemerkt. Verbinden Sie den Shop neu – danach gilt ein neuer Schlüssel, und die Übertragung läuft weiter.', 'saldofest' ), self::neu_verbinden() );
			case Leitung::Z4_UHR:
				return self::ohne_knopf( 'error', self::uhr_satz( $haupt ) );
			case Leitung::Z5_KOPFZEILEN:
				return self::ohne_knopf(
					'error',
					sprintf(
						/* translators: 1: names of the three signature headers (do not translate), 2: host name of the Saldofest service */
						__( 'Die Anfragen dieses Shops kommen ohne ihre Signatur bei der Saldofest-App an – meist entfernt ein Sicherheits-Plugin, eine Firewall oder ein Zwischenspeicher die Kopfzeilen %1$s. Es wird nichts übertragen; Ihre Bestellungen bleiben vorgemerkt. Bitten Sie die Person, die Ihren Server betreut, diese Kopfzeilen zu %2$s durchzulassen; danach läuft die Übertragung von selbst weiter.', 'saldofest' ),
						// Die Namen, die der Unterzeichner wirklich sendet - nicht abgeschrieben.
						implode( ', ', array_keys( HmacSigner::headers( '', '', 'GET', '/', 0, '' ) ) ),
						(string) wp_parse_url( Client::base_url(), PHP_URL_HOST )
					)
				);
			case Leitung::Z6A_ERNEUERUNG_OFFEN:
				return self::mit_knopf( 'error', self::erneuerung_offen_satz( $haupt, $jetzt ), self::erneuerung_pruefen() );
			case Leitung::Z6B_ERNEUERUNG_ERSETZT:
				return self::mit_knopf( 'error', self::erneuerung_ersetzt_satz( $haupt, $jetzt ), self::neu_verbinden() );
			case Leitung::Z7_GEGABELT:
				// Paket 2, Schritt 5.8b-1 ([770]): keine Knöpfe hier - wer Zugang zur Kopie hat, kommt in die App nicht hinein.
				return self::mit_knopf(
					'error',
					__( 'Zwei Stände dieses Shops melden sich bei Saldofest – etwa eine zurückgespielte Sicherung, eine Testumgebung unter derselben Adresse oder eine Testumgebung, die auf den Live-Shop übertragen wurde. Bis Sie in der Saldofest-App entschieden haben, welcher Ihr Shop ist, wird nichts übertragen. In Ihrem Shop geht nichts verloren; Rechnungen werden weiter ausgestellt.', 'saldofest' ),
					self::app_knopf( __( 'In der Saldofest-App entscheiden', 'saldofest' ), '/' )
				);
			case Leitung::Z8_KOPIE:
				return self::mit_knopf( 'error', __( 'Diese Installation ist in Ihrem Saldofest-Konto als Kopie Ihres Shops gekennzeichnet. Sie überträgt nichts, vergibt keine Rechnungsnummern und verschickt keine Rechnungen. Ist das hier Ihr echter Shop, verbinden Sie ihn neu.', 'saldofest' ), self::neu_verbinden() );
			case Leitung::V1_PLUGIN_ALT:
				// LGP-0422-009: Kam die Ablehnung vor dem Update, prüft Saldofest gerade neu - kein Satz, der den Händler
				// ein zweites Mal aktualisieren lässt.
				$zuletzt = Leitung::stand()['zuletzt'] ?? null;
				$fassung = \Saldofest\Install::fassung_seit();
				if ( null !== $fassung && is_numeric( $zuletzt ) && (int) $zuletzt < $fassung ) {
					return self::ohne_knopf( 'info', __( 'Saldofest ist aktualisiert. Ob die Saldofest-App die neue Fassung annimmt, prüft Saldofest gerade – nach dem nächsten Seitenaufruf steht hier das Ergebnis.', 'saldofest' ) );
				}
				return self::mit_knopf(
					'error',
					self::plugin_alt_satz( isset( $details['min_version'] ) && is_string( $details['min_version'] ) ? $details['min_version'] : null ),
					array(
						'text'  => __( 'Zu den Plugins', 'saldofest' ),
						'ziel'  => admin_url( 'plugins.php' ),
						'art'   => 'link',
						'recht' => 'update_plugins',
					)
				);
			case Leitung::V2_APP_ALT:
				$alt = null !== $haupt['seit'] && $jetzt - $haupt['seit'] >= self::APP_ALT_MELDEN_S;
				return array(
					'text'  => self::app_alt_satz() . ( $alt ? ' ' . __( 'Dauert das länger, melden Sie es uns.', 'saldofest' ) : '' ),
					'ton'   => 'warning',
					'knopf' => $alt ? self::problem_melden() : null,
				);
			case Leitung::V3_SYSTEMATISCH:
				return self::mit_knopf( 'error', self::systematisch_satz( $haupt, $seit ), self::problem_melden() );
			case Leitung::K1_KONTO_GESPERRT:
				return self::mit_knopf(
					'error',
					__( 'Ihr Saldofest-Konto ist gesperrt; die Saldofest-App nimmt deshalb nichts von diesem Shop an. Meist fehlt nur die Bestätigung Ihrer E-Mail-Adresse – was zu tun ist, steht in der Saldofest-App. Ihre Bestellungen bleiben vorgemerkt und gehen danach von selbst hinaus.', 'saldofest' ),
					self::app_knopf( __( 'Saldofest-App öffnen', 'saldofest' ), '' )
				);
			case Leitung::K2_SHOP_PAUSIERT:
				return self::mit_knopf(
					'error',
					__( 'Dieser Shop ist in Ihrem Saldofest-Konto pausiert; die Saldofest-App nimmt bis zum Ende der Pause nichts von ihm an. Aufheben kann die Pause der Saldofest-Support – schreiben Sie uns. Ihre Bestellungen bleiben vorgemerkt und gehen danach von selbst hinaus.', 'saldofest' ),
					array(
						'text'  => __( 'Support schreiben', 'saldofest' ),
						'ziel'  => \Saldofest\Admin\AdminPage::url( 'hilfe' ) . '#sf-melden',
						'art'   => 'link',
						'recht' => \Saldofest\Plugin::CAPABILITY,
					)
				);
			case Leitung::K3_TESTPHASE_ENDE:
				return self::mit_knopf( 'error', self::testphase_satz( $details ), self::app_knopf( __( 'Tarif wählen', 'saldofest' ), '/einstellungen#abo' ) );
			case Leitung::K4_ABO_ENDE:
				return self::mit_knopf( 'error', self::abo_satz( $details ), self::app_knopf( __( 'Abo abschließen', 'saldofest' ), '/einstellungen#abo' ) );
			case Leitung::N2_ZERTIFIKAT:
				return self::ohne_knopf(
					'error',
					sprintf(
						/* translators: %s: the network error message, shortened */
						__( 'Ihr Server kann die verschlüsselte Verbindung zur Saldofest-App nicht prüfen (Zertifikatsfehler; für Ihren Hoster: „%s“). Es wird nichts übertragen; Ihre Bestellungen bleiben vorgemerkt. Meist sind die Stammzertifikate des Servers veraltet – Ihr Hoster kann das beheben, danach läuft die Übertragung von selbst weiter.', 'saldofest' ),
						(string) ( $details['netz_meldung'] ?? '' )
					)
				);
			case Leitung::N4_WEITERLEITUNG:
				return self::weiterleitung( $details );
			case Leitung::N3_STOERUNG:
				return self::stoerung( $haupt, $seit, $jetzt );
			default:
				// Ein Zustand, den diese Fassung nicht kennt: der Hinweis des Dienstes, wenn er einen gab (G3).
				return self::ohne_knopf(
					'error',
					null !== $haupt['hinweis'] ? $haupt['hinweis'] : __( 'Die Saldofest-App nimmt gerade nichts von diesem Shop an. Ihre Bestellungen bleiben vorgemerkt.', 'saldofest' )
				);
		}
	}

	/**
	 * Der Uhr-Satz (Z4). Er behauptet die Uhr nur, wenn der Dienst die Uhr nennt oder gar nichts; nennt er eine Ursache,
	 * die dieses Plugin nicht kennt, steht sein eigener Hinweis da (G3).
	 *
	 * Seit dem 12.10.2026 (LGP-0207-003, LGP-0225-017, §4.12): Verdächtigt die Saldofest-App ihre eigene Uhr, nimmt der
	 * Satz die Beschuldigung zurück, statt sie neben die Rücknahme zu stellen; und nennt sie die Abweichung, nennt er sie
	 * auch - über eine Stunde mit dem Hinweis auf die Zeitzone, die auch Bestell- und Rechnungszeiten verschiebt. Bis
	 * zu einer Stunde gleicht das Plugin selbst aus (`Uhr`); dieser Satz steht dann nur, wenn auch das nicht half.
	 *
	 * @param array{ursache: string|null, hinweis: string|null, details: array<string, mixed>} $haupt Der Hauptzustand.
	 */
	private static function uhr_satz( array $haupt ): string {
		if ( null !== $haupt['ursache'] && 'clock' !== $haupt['ursache'] ) {
			$satz = sprintf(
				/* translators: %s: technical cause named by the service */
				__( 'Die Saldofest-App hat die Anfragen dieses Shops abgelehnt (Kennung für den Support: %s). Es wird nichts übertragen; Ihre Bestellungen bleiben vorgemerkt.', 'saldofest' ),
				$haupt['ursache']
			);
			return null === $haupt['hinweis'] ? $satz : $satz . ' ' . $haupt['hinweis'];
		}
		$details = $haupt['details'];
		if ( in_array( $details['verdacht'] ?? null, array( 'dienst_vor', 'dienst_nach' ), true ) ) {
			return __( 'Vermutlich geht gerade die Uhr der Saldofest-App falsch, nicht Ihre – deshalb lehnt sie Anfragen dieses Shops wegen der Uhrzeit ab. Wir prüfen das. Es wird nichts übertragen; Ihre Bestellungen bleiben vorgemerkt, und die Übertragung läuft von selbst weiter, sobald es behoben ist. Sie müssen nichts tun.', 'saldofest' );
		}
		$abweichung = isset( $details['abweichung_s'] ) && is_numeric( $details['abweichung_s'] ) ? (int) $details['abweichung_s'] : null;
		if ( null === $abweichung || abs( $abweichung ) < Uhr::RICHTIG_S ) {
			return Connection::signature_rejected_sentence();
		}
		// Die Tatsache zuerst: Der Satz aus 6.1 (F-P11) vermutet die Uhr; dieser hat sie gemessen.
		$zone = abs( $abweichung ) > Uhr::GRENZE_S
			? ' ' . __( 'Bei so viel Abweichung ist meist eine falsche Zeitzone eingestellt – sie verschiebt auch die Bestell- und Rechnungszeiten im Shop.', 'saldofest' )
			: '';
		return self::gang_satz( $abweichung ) . ' '
			. __( 'Deshalb lehnt die Saldofest-App Anfragen dieses Shops ab; es wird nichts übertragen, Ihre Bestellungen bleiben vorgemerkt.', 'saldofest' ) . $zone . ' '
			. __( 'Bitten Sie Ihren Hoster, die Uhr des Servers per NTP zu stellen; danach läuft die Übertragung von selbst weiter.', 'saldofest' );
	}

	/**
	 * „Die Uhr Ihres Servers geht um etwa 7 Minuten vor.“ - aus der Abweichung, eigene Zeit minus die der Saldofest-App.
	 *
	 * @param int $abweichung_s Sekunden; positiv: der Server geht vor.
	 */
	private static function gang_satz( int $abweichung_s ): string {
		$dauer = Format::dauer_de( abs( $abweichung_s ) );
		if ( $abweichung_s > 0 ) {
			return sprintf(
				/* translators: %s: a duration like "7 Minuten" */
				__( 'Die Uhr Ihres Servers geht um etwa %s vor.', 'saldofest' ),
				$dauer
			);
		}
		return sprintf(
			/* translators: %s: a duration like "7 Minuten" */
			__( 'Die Uhr Ihres Servers geht um etwa %s nach.', 'saldofest' ),
			$dauer
		);
	}

	/**
	 * Die Zeile, solange das Plugin die Uhr ausgleicht (§5.3) - gelb, wenn der Händler etwas tun kann, grau, wenn es die
	 * Uhr der Saldofest-App ist. Oder null.
	 *
	 * @param int|null $jetzt Unix-Sekunden.
	 * @return array{text: string, ton: string}|null
	 */
	public static function uhr_zeile( ?int $jetzt = null ): ?array {
		$versatz = Uhr::versatz( $jetzt );
		if ( null === $versatz ) {
			return null;
		}
		if ( $versatz['verdacht'] ) {
			return array(
				'ton'  => 'info',
				'text' => __( 'Die Uhr der Saldofest-App geht vermutlich gerade falsch. Saldofest gleicht das beim Übertragen aus – Sie müssen nichts tun.', 'saldofest' ),
			);
		}
		return array(
			'ton'  => 'warning',
			'text' => self::gang_satz( -$versatz['s'] ) . ' ' . __( 'Saldofest gleicht das beim Übertragen aus, damit nichts liegen bleibt – die Zeitangaben im Shop selbst, etwa bei Bestellungen und Rechnungen, stimmen aber nicht. Bitten Sie Ihren Hoster, die Uhr des Servers per NTP zu stellen.', 'saldofest' ),
		);
	}

	/**
	 * Z6a: Die Antwort auf das Erneuern kam nicht an.
	 *
	 * @param array{seit: int|null, details: array<string, mixed>} $haupt Der Hauptzustand.
	 * @param int                                                  $jetzt Unix-Sekunden.
	 */
	private static function erneuerung_offen_satz( array $haupt, int $jetzt ): string {
		$versucht = Format::zeitpunkt_de( (int) $haupt['seit'] );
		$frist    = (int) ( $haupt['details']['frist'] ?? 0 );
		if ( $jetzt >= $frist ) {
			return sprintf(
				/* translators: 1: when the renewal was attempted, 2: when the old key expired */
				__( 'Die Antwort auf die Erneuerung des Zugangsschlüssels vom %1$s ist nicht angekommen. Hat die Erneuerung geklappt, ist der bisherige Schlüssel seit %2$s abgelaufen – dann überträgt dieser Shop nichts mehr, bis er neu verbunden ist. Ob sie geklappt hat, zeigt ein zweiter Versuch: Klicken Sie auf „Erneuerung prüfen“.', 'saldofest' ),
				$versucht,
				Format::zeitpunkt_de( $frist )
			);
		}
		return sprintf(
			/* translators: 1: when the renewal was attempted, 2: until when the old key stays valid */
			__( 'Die Antwort auf die Erneuerung des Zugangsschlüssels vom %1$s ist nicht angekommen. Ob sie geklappt hat, zeigt ein zweiter Versuch: Klicken Sie auf „Erneuerung prüfen“. Hat die erste geklappt, gilt der bisherige Schlüssel nur noch bis %2$s – danach überträgt dieser Shop nichts mehr, bis er neu verbunden ist.', 'saldofest' ),
			$versucht,
			Format::zeitpunkt_de( $frist )
		);
	}

	/**
	 * Z6b: Der Dienst hat schon erneuert, der neue Schlüssel kam nie an.
	 *
	 * @param array{details: array<string, mixed>} $haupt Der Hauptzustand.
	 * @param int                                  $jetzt Unix-Sekunden.
	 */
	private static function erneuerung_ersetzt_satz( array $haupt, int $jetzt ): string {
		$frist = (int) ( $haupt['details']['frist'] ?? 0 );
		if ( $jetzt >= $frist ) {
			return sprintf(
				/* translators: %s: when the old key expired */
				__( 'Saldofest hat den Zugangsschlüssel dieses Shops erneuert, aber der neue ist hier nicht angekommen, und der bisherige ist seit %s abgelaufen. Verbinden Sie den Shop neu, um die Übertragung fortzusetzen.', 'saldofest' ),
				Format::zeitpunkt_de( $frist )
			);
		}
		return sprintf(
			/* translators: %s: until when the old key stays valid */
			__( 'Saldofest hat den Zugangsschlüssel dieses Shops bereits erneuert, aber der neue ist hier nicht angekommen. Der bisherige gilt nur noch bis %s. Verbinden Sie den Shop bis dahin neu – danach gilt nur noch der neue Zugang.', 'saldofest' ),
			Format::zeitpunkt_de( $frist )
		);
	}

	/**
	 * V1 (F-S11): ab „Aktualisieren“ wortgleich mit dem Hinweis des Dienstes (`HINWEIS_AKTUALISIEREN`, saas/lib/http.ts);
	 * ein Wächter hält beide Seiten zusammen.
	 *
	 * @param string|null $min_version Die Mindestfassung, die der Dienst nennt.
	 */
	public static function plugin_alt_satz( ?string $min_version ): string {
		$anfang = null === $min_version
			? __( 'Die Saldofest-App nimmt von dieser Plugin-Fassung nichts mehr an.', 'saldofest' )
			: sprintf(
				/* translators: %s: minimum plugin version, like "1.2.0" */
				__( 'Die Saldofest-App nimmt von dieser Plugin-Fassung nichts mehr an; sie verlangt mindestens Fassung %s.', 'saldofest' ),
				$min_version
			);
		return $anfang . ' ' . self::aktualisieren_satz();
	}

	/**
	 * Der Weg zur neuen Fassung: die Aktualisierungen von WordPress. Wortgleich mit `HINWEIS_AKTUALISIEREN` des Dienstes.
	 */
	public static function aktualisieren_satz(): string {
		return __( 'Aktualisieren Sie Saldofest unter Dashboard → Aktualisierungen oder unter Plugins → Installierte Plugins. Ihre Daten warten im Shop.', 'saldofest' );
	}

	/**
	 * V2 (F-S18): Die Saldofest-App ist älter als dieses Plugin.
	 */
	public static function app_alt_satz(): string {
		return __( 'Die Saldofest-App kennt diese Plugin-Fassung noch nicht. Ihre Daten warten im Shop und gehen von selbst hinaus, sobald die Saldofest-App aktualisiert ist – Sie müssen nichts tun.', 'saldofest' );
	}

	/**
	 * V3: jede Sendung mit derselben Begründung abgelehnt - oder die Parkliste voll.
	 *
	 * @param array{code: string|null} $haupt Der Hauptzustand.
	 * @param string|null              $seit  Der erste Zeitpunkt, deutsch.
	 */
	private static function systematisch_satz( array $haupt, ?string $seit ): string {
		if ( PushQueue::UNLESBAR === $haupt['code'] ) {
			// Paket 2, Schritt 5.9 (LGP-0431-011): Nicht die Saldofest-App lehnt ab - das Plugin kann nicht lesen.
			return sprintf(
				/* translators: %s: since when (date and time) */
				__( 'Saldofest kann seit %s die Bestellungen dieses Shops nicht mehr lesen – meist ändert ein anderes Plugin die Beträge beim Lesen. Saldofest hält deshalb alles im Shop zurück, statt Bestellungen auszusortieren, und versucht es stündlich erneut. Bleibt es dabei, melden Sie es uns (Kennung für den Support: unlesbar).', 'saldofest' ),
				(string) $seit
			);
		}
		if ( 'parkliste_voll' === $haupt['code'] ) {
			return __( 'Die Saldofest-App hat inzwischen mindestens 500 Bestellungen dieses Shops einzeln zurückgewiesen. Mehr merkt Saldofest nicht einzeln vor; damit keine Bestellung still verloren geht, hält es die Übertragung an. Prüfen Sie die zurückgewiesenen Bestellungen und klicken Sie auf „Erneut versuchen“ – oder melden Sie es uns.', 'saldofest' );
		}
		return sprintf(
			/* translators: 1: since when (date and time), 2: technical code for the support */
			__( 'Die Saldofest-App lehnt seit %1$s jede Übertragung dieses Shops mit derselben Begründung ab (Kennung für den Support: %2$s). Das liegt nicht an einzelnen Bestellungen; Saldofest hält deshalb alles im Shop zurück, statt Bestellungen auszusortieren. Melden Sie es uns – die Übertragung läuft von selbst weiter, sobald die Ursache behoben ist.', 'saldofest' ),
			(string) $seit,
			(string) ( $haupt['code'] ?? '' )
		);
	}

	/**
	 * K3: Die Testphase ist abgelaufen.
	 *
	 * @param array<string, mixed> $details `endete_am`, `loeschung_am` (JJJJ-MM-TT), wenn der Dienst sie nennt.
	 */
	private static function testphase_satz( array $details ): string {
		$endete   = self::tag( $details['endete_am'] ?? null );
		$loeschen = self::tag( $details['loeschung_am'] ?? null );
		$anfang   = null === $endete
			? __( 'Ihre Testphase ist abgelaufen.', 'saldofest' )
			: sprintf(
				/* translators: %s: date */
				__( 'Ihre Testphase ist am %s abgelaufen.', 'saldofest' ),
				$endete
			);
		$ende = null === $loeschen
			? __( 'Ohne Tarif wird Ihr Saldofest-Konto mit allen Abschlüssen 90 Tage nach dem Ende der Testphase gelöscht.', 'saldofest' )
			: sprintf(
				/* translators: %s: date */
				__( 'Ohne Tarif wird Ihr Saldofest-Konto mit allen Abschlüssen nach dem %s gelöscht.', 'saldofest' ),
				$loeschen
			);
		return $anfang . ' ' . __( 'Seitdem nimmt die Saldofest-App keine Bestellungen dieses Shops mehr an; sie bleiben im Shop vorgemerkt. Wählen Sie einen Tarif, dann läuft die Übertragung von selbst weiter.', 'saldofest' ) . ' ' . $ende;
	}

	/**
	 * K4: Das Abo ist beendet - oder der Dienst nennt keinen Anlass.
	 *
	 * @param array<string, mixed> $details `anlass`, `endete_am`, `loeschung_am`.
	 */
	private static function abo_satz( array $details ): string {
		$endete   = self::tag( $details['endete_am'] ?? null );
		$loeschen = self::tag( $details['loeschung_am'] ?? null );
		if ( 'gekuendigt' !== ( $details['anlass'] ?? null ) ) {
			$anfang = __( 'Ihr Zugang zu Saldofest ist beendet.', 'saldofest' );
		} elseif ( null === $endete ) {
			$anfang = __( 'Ihr Saldofest-Abo ist beendet.', 'saldofest' );
		} else {
			$anfang = sprintf(
				/* translators: %s: date */
				__( 'Ihr Saldofest-Abo ist seit dem %s beendet.', 'saldofest' ),
				$endete
			);
		}
		$ende = null === $loeschen
			? __( 'Ihre bisherigen Abschlüsse können Sie noch 90 Tage nach dem Ende in der Saldofest-App herunterladen; danach wird das Saldofest-Konto gelöscht.', 'saldofest' )
			: sprintf(
				/* translators: %s: date */
				__( 'Ihre bisherigen Abschlüsse können Sie bis einschließlich %s in der Saldofest-App herunterladen; danach wird das Saldofest-Konto gelöscht.', 'saldofest' ),
				$loeschen
			);
		return $anfang . ' ' . __( 'Seitdem nimmt die Saldofest-App keine Bestellungen dieses Shops mehr an; sie bleiben im Shop vorgemerkt. Schließen Sie wieder ein Abo ab, dann läuft die Übertragung von selbst weiter.', 'saldofest' ) . ' ' . $ende;
	}

	/**
	 * N4: Die Adresse antwortet mit einer Weiterleitung.
	 *
	 * @param array<string, mixed> $details `ziel_host`.
	 * @return array{text: string, ton: string, knopf: array{text: string, ziel: string, art: string, recht: string}|null}
	 */
	private static function weiterleitung( array $details ): array {
		$satz = sprintf(
			/* translators: %s: host name the service redirects to */
			__( 'Die Adresse der Saldofest-App antwortet mit einer Weiterleitung (nach „%s“). Saldofest folgt aus Sicherheitsgründen keiner Weiterleitung und überträgt deshalb nichts; Ihre Bestellungen bleiben vorgemerkt.', 'saldofest' ),
			(string) ( $details['ziel_host'] ?? '' )
		);
		if ( null !== Client::origin_divergence( Client::base_url() ) ) {
			return self::ohne_knopf( 'error', $satz . ' ' . __( 'Prüfen Sie SALDOFEST_API_URL in der wp-config.php.', 'saldofest' ) );
		}
		return self::mit_knopf( 'error', $satz . ' ' . __( 'Das liegt vermutlich nicht an Ihrem Shop; die Übertragung läuft von selbst weiter, sobald die Saldofest-App wieder direkt antwortet. Dauert es länger als einen Tag, melden Sie es uns.', 'saldofest' ), self::problem_melden() );
	}

	/**
	 * N3 (F-P04): Die Saldofest-App antwortet nicht - unter 24 Stunden grau und nur auf der Karte, danach auf jeder
	 * Seite; ist die Ursache beim Dienst, sofort und ohne Firewall-Vermutung.
	 *
	 * Der Satz „automatisch nachgereicht – es geht nichts verloren“ entfällt: Er stimmte bei voller Warteschlange nur für
	 * das Abgleichsfenster (LGP-0226-006).
	 *
	 * @param array{zustand: string, seit: int|null, code: string|null} $haupt Der Hauptzustand.
	 * @param string|null                                               $seit  Der erste Zeitpunkt, deutsch.
	 * @param int                                                       $jetzt Unix-Sekunden.
	 * @return array{text: string, ton: string, knopf: array{text: string, ziel: string, art: string, recht: string}|null}
	 */
	private static function stoerung( array $haupt, ?string $seit, int $jetzt ): array {
		if ( 'service_unavailable' === $haupt['code'] ) {
			return self::ohne_knopf(
				'warning',
				sprintf(
					/* translators: %s: since when (date and time) */
					__( 'Bei Saldofest liegt seit %s eine Störung vor; die Saldofest-App nimmt gerade nichts an. Ihre Bestellungen warten im Shop und gehen von selbst hinaus, sobald sie behoben ist – Sie müssen nichts tun.', 'saldofest' ),
					(string) $seit
				)
			);
		}
		$vorgang = self::vorgang_satz( $haupt['details']['vorgang'] ?? null );
		if ( ! self::stoerung_lange( $haupt, $jetzt ) ) {
			return self::ohne_knopf(
				'info',
				sprintf(
					/* translators: %s: date and time of the first failed attempt */
					__( 'Die Saldofest-App hat zuletzt nicht geantwortet (seit %s). Ihre Bestellungen warten im Shop und gehen von selbst hinaus, sobald sie wieder antwortet.', 'saldofest' ),
					(string) $seit
				) . $vorgang
			);
		}
		return array(
			'text'  => sprintf(
				/* translators: %s: since when (date and time) */
				__( 'Die Saldofest-App antwortet seit %s nicht. Ihre Bestellungen warten im Shop und gehen von selbst hinaus, sobald sie wieder antwortet. Hält das an, kann auch eine Firewall Ihres Hosters die Verbindung sperren – Einzelheiten stehen unter Hilfe & Diagnose.', 'saldofest' ),
				(string) $seit
			) . $vorgang,
			'ton'   => 'warning',
			'knopf' => null,
		);
	}

	/**
	 * Der Satz zur Vorgangsnummer eines internen Fehlers, mit führendem Leerzeichen - oder '', wenn es keine gibt.
	 *
	 * Der Dienst sagt bei `internal_error` „nennen Sie uns die Vorgangsnummer“; dieser Satz gibt sie dem Händler in die
	 * Hand, wo die Störung steht.
	 *
	 * @param mixed $nummer Die Vorgangsnummer aus `Client::vorgangsnummer()`.
	 */
	public static function vorgang_satz( $nummer ): string {
		if ( ! is_string( $nummer ) || '' === $nummer ) {
			return '';
		}
		return ' ' . sprintf(
			/* translators: %s: request number (a UUID) of the failed request */
			__( 'Bei der Saldofest-App ist dabei ein interner Fehler aufgetreten. Bleibt er, nennen Sie uns die Vorgangsnummer %s.', 'saldofest' ),
			$nummer
		);
	}

	/**
	 * Ob eine Störung schon so lange dauert, dass sie auf jeder Seite steht (F-P04: 24 Stunden).
	 *
	 * @param array{zustand: string, seit: int|null, code?: string|null} $haupt Der Hauptzustand.
	 * @param int|null                                                   $jetzt Unix-Sekunden.
	 */
	public static function stoerung_lange( array $haupt, ?int $jetzt = null ): bool {
		$jetzt = null === $jetzt ? time() : $jetzt;
		return Leitung::N3_STOERUNG === $haupt['zustand'] && null !== $haupt['seit'] && $jetzt - $haupt['seit'] >= self::STOERUNG_HINWEIS_S;
	}

	/**
	 * D2: die volle Warteschlange - nur noch Begleitzeile, nie mehr allein im Hinweis (LGP-0226-002).
	 *
	 * Der alte Satz „Verloren geht dadurch nichts“ stand auch dann, wenn ein Zustand darüber nichts mehr durchließ; was
	 * der tägliche Abgleich nachholt, ist ein Fenster von vier Monaten, nicht alles.
	 *
	 * @param bool $unter_haupt Ob ein Hauptzustand darüber steht.
	 */
	public static function voll_satz( bool $unter_haupt ): string {
		$zahl = Format::count( QueuePolicy::MAX_ENTRIES );
		return $unter_haupt
			? sprintf(
				/* translators: %s: number of orders, like "500" */
				__( 'Es warten %s Bestellungen – mehr merkt Saldofest nicht einzeln vor. Ist das oben Genannte behoben, gleicht der tägliche Abgleich die Bestellungen des laufenden und der drei vorangegangenen Monate nach.', 'saldofest' ),
				$zahl
			)
			: sprintf(
				/* translators: %s: number of orders, like "500" */
				__( 'Gerade warten %s Bestellungen auf die Übertragung; weitere holt der tägliche Abgleich nach.', 'saldofest' ),
				$zahl
			);
	}

	/**
	 * K5: Noch kein Zahlungsanbieter - nur eine Auskunft auf der Karte, kein Zustand der Leitung (LGP-5153-006).
	 *
	 * Paket 6 (Neufund, nach LGP-0202-006): Der Satz sagte, die Testphase beginne nur mit der Anbieterverbindung. Seit
	 * dem 22.10.2026 startet sie in der Saldofest-App auch per Knopf „Testphase jetzt starten“, ohne Anbieter - und
	 * abschließen kann Saldofest einen Monat ab der Testphase, nicht erst ab der Verbindung.
	 */
	public static function kein_anbieter_satz(): string {
		return __( 'Noch ist kein Zahlungsanbieter verbunden. Ihre Bestellungen werden schon übertragen; Monate abschließen kann Saldofest ab Ihrer kostenlosen Testphase. Sie beginnt mit der ersten Verbindung zu Stripe, PayPal oder Klarna in der Saldofest-App – oder dort auf dem Dashboard mit „Testphase jetzt starten“, auch ohne Anbieter.', 'saldofest' );
	}

	/**
	 * K5: Die Adresse des Saldofest-Kontos ist noch nicht bestätigt (LGP-5153-006, §5.13) - der Satz vor der Sperre nach
	 * sieben Tagen, nicht erst danach.
	 */
	public static function adresse_unbestaetigt_satz(): string {
		return __( 'Die E-Mail-Adresse Ihres Saldofest-Kontos ist noch nicht bestätigt. Öffnen Sie den Link in der Bestätigungsmail – ohne Bestätigung wird Ihr Saldofest-Konto sieben Tage nach der Anmeldung gesperrt, und die Übertragung hält an.', 'saldofest' );
	}

	/**
	 * D1: die zurückgewiesenen Bestellungen, beim Namen und mit dem beanstandeten Feld (LGP-0226-003) - rein.
	 *
	 * Die Liste nannte bis zum 12.10.2026 eine Zahl und einen Antwortcode; welche Bestellung, und was an ihr, sagte sie
	 * nicht. Der Rat sagte „Erneut versuchen schickt sie unverändert noch einmal“ - ohne Änderung an der Bestellung
	 * ändert sich auch die Antwort nicht.
	 *
	 * @param array<int, array{id: int, code: int, error: string|null, at: int, nummer: string, feld: string}> $geparkt Die Einträge.
	 * @return array{anfang: string, eintraege: array<int, array{id: int, name: string, zusatz: string}>, weitere: string, rat: string}
	 */
	public static function parkliste( array $geparkt ): array {
		$anzahl    = count( $geparkt );
		$eintraege = array();
		foreach ( array_slice( $geparkt, 0, self::PARKLISTE_NAMEN ) as $eintrag ) {
			$feld   = (string) ( $eintrag['feld'] ?? '' );
			$code   = (string) ( $eintrag['error'] ?? '' );
			$zusatz = '';
			if ( \Saldofest\Sync\PushQueue::UNLESBAR === $code ) {
				// LGP-0431-011: Nicht die Saldofest-App hat sie zurückgewiesen - Saldofest kann sie nicht lesen.
				$zusatz = ' ' . __( '(Saldofest kann einen Wert dieser Bestellung nicht lesen, meist einen Betrag)', 'saldofest' );
			} elseif ( '' !== $feld ) {
				$zusatz = ' ' . sprintf(
					/* translators: %s: name of the field the service objected to */
					__( '(beanstandet: %s)', 'saldofest' ),
					$feld
				);
			} elseif ( '' !== $code ) {
				$zusatz = ' ' . sprintf(
					/* translators: %s: technical code for the support */
					__( '(Kennung für den Support: %s)', 'saldofest' ),
					$code
				);
			}
			$nummer      = '' !== (string) ( $eintrag['nummer'] ?? '' ) ? (string) $eintrag['nummer'] : (string) $eintrag['id'];
			$eintraege[] = array(
				'id'     => (int) $eintrag['id'],
				'name'   => sprintf(
					/* translators: %s: order number */
					__( 'Nr. %s', 'saldofest' ),
					$nummer
				),
				'zusatz' => $zusatz,
			);
		}
		$rest     = $anzahl - count( $eintraege );
		$unlesbar = count( array_filter( $geparkt, static fn( array $e ): bool => \Saldofest\Sync\PushQueue::UNLESBAR === (string) ( $e['error'] ?? '' ) ) );
		if ( $unlesbar === $anzahl && $anzahl < QueuePolicy::MAX_BLOCKED ) {
			$anfang = sprintf(
				/* translators: %s: number of orders */
				_n(
					'%s Bestellung kann Saldofest nicht lesen; sie fehlt im Abgleich und im Monatsabschluss, bis sie übertragen ist:',
					'%s Bestellungen kann Saldofest nicht lesen; sie fehlen im Abgleich und im Monatsabschluss, bis sie übertragen sind:',
					$anzahl,
					'saldofest'
				),
				Format::count( $anzahl )
			);
		} elseif ( $unlesbar > 0 && $anzahl < QueuePolicy::MAX_BLOCKED ) {
			$anfang = sprintf(
				/* translators: %s: number of orders */
				__( '%s Bestellungen konnten nicht übertragen werden; sie fehlen im Abgleich und im Monatsabschluss, bis sie übertragen sind:', 'saldofest' ),
				Format::count( $anzahl )
			);
		} elseif ( $anzahl >= QueuePolicy::MAX_BLOCKED ) {
			$anfang = sprintf(
				/* translators: %s: number of orders, like "500" */
				__( 'Die Saldofest-App hat mindestens %s Bestellungen zurückgewiesen; sie fehlen im Abgleich und im Monatsabschluss, bis sie übertragen sind:', 'saldofest' ),
				Format::count( QueuePolicy::MAX_BLOCKED )
			);
		} else {
			$anfang = sprintf(
				/* translators: %s: number of orders */
				_n(
					'Die Saldofest-App hat %s Bestellung zurückgewiesen; sie fehlt im Abgleich und im Monatsabschluss, bis sie übertragen ist:',
					'Die Saldofest-App hat %s Bestellungen zurückgewiesen; sie fehlen im Abgleich und im Monatsabschluss, bis sie übertragen sind:',
					$anzahl,
					'saldofest'
				),
				Format::count( $anzahl )
			);
		}
		return array(
			'anfang'    => $anfang,
			'eintraege' => $eintraege,
			'weitere'   => $rest > 0
				? sprintf(
					/* translators: %s: number of further orders */
					_n( 'und %s weitere Bestellung', 'und %s weitere Bestellungen', $rest, 'saldofest' ),
					Format::count( $rest )
				)
				: '',
			'rat'       => _n(
				'Öffnen Sie die Bestellung, prüfen Sie die genannte Angabe und speichern Sie sie – „Erneut versuchen“ überträgt dann den aktuellen Stand. Bleibt es bei der Ablehnung, melden Sie es uns.',
				'Öffnen Sie die Bestellungen, prüfen Sie die genannten Angaben und speichern Sie sie – „Erneut versuchen“ überträgt dann den aktuellen Stand. Bleibt es bei der Ablehnung, melden Sie es uns.',
				$anzahl,
				'saldofest'
			),
		);
	}

	/**
	 * Die Antwort auf „Erneut versuchen“ unter der Parkliste (D1, LGP-5155-005) - rein.
	 *
	 * Bis zum 12.10.2026 hieß es „1 Bestellungen stehen wieder in der Warteschlange“, und eine geparkte Bestellung, die es
	 * im Shop nicht mehr gibt, fiel still aus der Zahl. Gab es keine mehr, sagte der Satz „es wurde nichts geändert“ -
	 * und die Liste war doch leer.
	 *
	 * Seit Paket 2, Schritt 5.8a (LGP-0226-019) auch, was geparkt blieb: Bis dahin leerte der Knopf die Parkliste zuerst,
	 * und was nicht mehr in die volle Warteschlange passte, fiel aus beiden Listen - während der Satz „stehen wieder in
	 * der Warteschlange“ sagte.
	 *
	 * @param int $wieder   Wie viele Bestellungen wieder in der Warteschlange stehen.
	 * @param int $weg      Wie viele geparkte Bestellungen es im Shop nicht mehr gibt.
	 * @param int $geparkt  Wie viele geparkt bleiben, weil die Warteschlange voll ist.
	 */
	public static function erneut_satz( int $wieder, int $weg, int $geparkt = 0 ): string {
		$fort = '';
		if ( $geparkt > 0 ) {
			$fort = sprintf(
				/* translators: %s: number of orders */
				_n(
					'%s Bestellung bleibt geparkt, weil die Warteschlange gerade voll ist; versuchen Sie es nach der nächsten Übertragung noch einmal.',
					'%s Bestellungen bleiben geparkt, weil die Warteschlange gerade voll ist; versuchen Sie es nach der nächsten Übertragung noch einmal.',
					$geparkt,
					'saldofest'
				),
				Format::count( $geparkt )
			);
		}
		if ( $weg > 0 ) {
			$fort = trim(
				$fort . ' ' . sprintf(
				/* translators: %s: number of orders */
					_n(
						'%s geparkte Bestellung gibt es im Shop nicht mehr; sie wird nicht mehr übertragen.',
						'%s geparkte Bestellungen gibt es im Shop nicht mehr; sie werden nicht mehr übertragen.',
						$weg,
						'saldofest'
					),
					Format::count( $weg )
				)
			);
		}
		if ( 0 === $wieder ) {
			return '' === $fort
				? __( 'Es stand keine Bestellung mehr zur erneuten Übertragung bereit — es wurde nichts geändert.', 'saldofest' )
				: $fort;
		}
		$satz = sprintf(
			/* translators: %s: number of orders */
			_n(
				'Die Übertragung wurde erneut angestoßen: %s Bestellung steht wieder in der Warteschlange.',
				'Die Übertragung wurde erneut angestoßen: %s Bestellungen stehen wieder in der Warteschlange.',
				$wieder,
				'saldofest'
			),
			Format::count( $wieder )
		);
		$satz .= ' ' . __( 'Der nächste Versuch läuft im Hintergrund, sobald Ihr Shop das nächste Mal aufgerufen wird; bleibt er erfolglos, erscheint hier wieder eine Meldung.', 'saldofest' );
		return '' === $fort ? $satz : $satz . ' ' . $fort;
	}

	/**
	 * Der kurze Name eines Zustands - für die Statuszeile der Einstellungen (Zustandsliste §2.3 E).
	 *
	 * @param string $zustand Der Zustand.
	 */
	public static function kurzname( string $zustand ): string {
		$namen = array(
			Leitung::L1_ANGEHALTEN          => __( 'angehalten (Kopie oder Umzug)', 'saldofest' ),
			self::L2_OPENSSL                => __( 'OpenSSL fehlt', 'saldofest' ),
			Leitung::L3_ADRESSE             => __( 'Dienstadresse unbrauchbar', 'saldofest' ),
			Leitung::N1_GESPERRT            => __( 'ausgehende Verbindungen gesperrt', 'saldofest' ),
			self::L4_SCHLUESSEL             => __( 'Zugangsschlüssel unlesbar', 'saldofest' ),
			self::L5_ZEITPLAN               => __( 'Zeitplan steht', 'saldofest' ),
			Leitung::N2_ZERTIFIKAT          => __( 'Zertifikatsfehler', 'saldofest' ),
			Leitung::N3_STOERUNG            => __( 'Saldofest-App antwortet nicht', 'saldofest' ),
			Leitung::N4_WEITERLEITUNG       => __( 'Weiterleitung', 'saldofest' ),
			Leitung::Z1_GETRENNT            => __( 'getrennt', 'saldofest' ),
			Leitung::Z2_UMGEZOGEN           => __( 'umgezogen', 'saldofest' ),
			Leitung::Z3_UNBEKANNT           => __( 'Zugangsschlüssel unbekannt', 'saldofest' ),
			Leitung::Z4_UHR                 => __( 'Uhrzeit abgelehnt', 'saldofest' ),
			Leitung::Z5_KOPFZEILEN          => __( 'Signatur kommt nicht an', 'saldofest' ),
			Leitung::Z6A_ERNEUERUNG_OFFEN   => __( 'Erneuerung unbestätigt', 'saldofest' ),
			Leitung::Z6B_ERNEUERUNG_ERSETZT => __( 'Erneuerung nicht angekommen', 'saldofest' ),
			Leitung::Z7_GEGABELT            => __( 'zwei Stände des Shops', 'saldofest' ),
			Leitung::Z8_KOPIE               => __( 'als Kopie gekennzeichnet', 'saldofest' ),
			Leitung::V1_PLUGIN_ALT          => __( 'Plugin-Fassung zu alt', 'saldofest' ),
			Leitung::V2_APP_ALT             => __( 'Saldofest-App kennt die Fassung noch nicht', 'saldofest' ),
			Leitung::V3_SYSTEMATISCH        => __( 'jede Übertragung abgelehnt', 'saldofest' ),
			Leitung::K1_KONTO_GESPERRT      => __( 'Saldofest-Konto gesperrt', 'saldofest' ),
			Leitung::K2_SHOP_PAUSIERT       => __( 'Shop pausiert', 'saldofest' ),
			Leitung::K3_TESTPHASE_ENDE      => __( 'Testphase abgelaufen', 'saldofest' ),
			Leitung::K4_ABO_ENDE            => __( 'Abo beendet', 'saldofest' ),
		);
		return $namen[ $zustand ] ?? $zustand;
	}

	/**
	 * Ein Datum des Dienstes (JJJJ-MM-TT) deutsch - oder null, wenn er keines nannte.
	 *
	 * @param mixed $wert Der Wert aus `details`.
	 */
	private static function tag( $wert ): ?string {
		return is_string( $wert ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $wert ) ? Format::date_de( $wert ) : null;
	}

	/**
	 * Ein Satz ohne Knopf.
	 *
	 * @param string $ton  `error`, `warning` oder `info`.
	 * @param string $text Der Satz.
	 * @return array{text: string, ton: string, knopf: null}
	 */
	private static function ohne_knopf( string $ton, string $text ): array {
		return array(
			'text'  => $text,
			'ton'   => $ton,
			'knopf' => null,
		);
	}

	/**
	 * Ein Satz mit Knopf.
	 *
	 * @param string                                                        $ton   `error`, `warning` oder `info`.
	 * @param string                                                        $text  Der Satz.
	 * @param array{text: string, ziel: string, art: string, recht: string} $knopf Der Knopf.
	 * @return array{text: string, ton: string, knopf: array{text: string, ziel: string, art: string, recht: string}}
	 */
	private static function mit_knopf( string $ton, string $text, array $knopf ): array {
		return array(
			'text'  => $text,
			'ton'   => $ton,
			'knopf' => $knopf,
		);
	}

	/**
	 * „Neu verbinden“: das Formular des Abgleich-Reiters, über die Saldofest-App ([761]).
	 *
	 * @return array{text: string, ziel: string, art: string, recht: string}
	 */
	private static function neu_verbinden(): array {
		return array(
			'text'  => __( 'Neu verbinden', 'saldofest' ),
			'ziel'  => 'saldofest_verbinden',
			'art'   => 'verbinden',
			'recht' => \Saldofest\Plugin::CAPABILITY_ACCOUNT,
		);
	}

	/**
	 * „Erneuerung prüfen“: dieselbe Handlung wie „Zugangsschlüssel erneuern“ - sicher, denn ein vorgemerktes Token
	 * bekommt seit 8fa0d89 keinen zweiten Schlüssel.
	 *
	 * @return array{text: string, ziel: string, art: string, recht: string}
	 */
	private static function erneuerung_pruefen(): array {
		return array(
			'text'  => __( 'Erneuerung prüfen', 'saldofest' ),
			'ziel'  => 'saldofest_rotate_token',
			'art'   => 'post',
			'recht' => \Saldofest\Plugin::CAPABILITY_ACCOUNT,
		);
	}

	/**
	 * „Problem melden“ - der Abschnitt unter Hilfe & Diagnose.
	 *
	 * @return array{text: string, ziel: string, art: string, recht: string}
	 */
	private static function problem_melden(): array {
		return array(
			'text'  => __( 'Problem melden', 'saldofest' ),
			'ziel'  => \Saldofest\Admin\AdminPage::url( 'hilfe' ) . '#sf-melden',
			'art'   => 'link',
			'recht' => \Saldofest\Plugin::CAPABILITY,
		);
	}

	/**
	 * Ein Knopf in die Saldofest-App.
	 *
	 * @param string $text Beschriftung.
	 * @param string $pfad Pfad in der App, mit Anker.
	 * @return array{text: string, ziel: string, art: string, recht: string}
	 */
	private static function app_knopf( string $text, string $pfad ): array {
		return array(
			'text'  => $text,
			'ziel'  => \Saldofest\Admin\AbgleichTab::app_url() . $pfad,
			'art'   => 'app',
			'recht' => \Saldofest\Plugin::CAPABILITY,
		);
	}
}
