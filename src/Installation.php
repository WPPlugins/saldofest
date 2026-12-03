<?php
/**
 * Welche Installation hier läuft (Bauplan „Richtiger Shop“, E1, E3, E4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Die Akte der Installation und ihre Lage.
 *
 * BEFUND LGP-6009-022 (kritisch): Eine Kopie der Shop-Datenbank - Staging beim
 * Hoster, eine lokale Entwicklerkopie - trug Site-ID, lesbares Token, Bestell-
 * und Rechnungszähler des echten Shops und sendete als er. Weder Plugin noch
 * Dienst unterschieden die Installation.
 *
 * Eine Kopie kopiert jede Option - auch diese Akte. Was ein Staging-Werkzeug
 * aber ändert, ist die gespeicherte Adresse (Suchen/Ersetzen), und oft der
 * Umgebungstyp. Deshalb hält die Akte die Heimat fest (Adresse, Schlüssel,
 * Umgebungstyp), und die Lage entsteht bei jeder Frage neu aus Akte und
 * laufendem Stand:
 *
 *  - heimisch:  nichts weicht ab.
 *  - frage:     die Adresse weicht ab und die Umgebung ist `production` - oder
 *               dieselbe Adresse hat einen anderen Umgebungstyp. Ein Mensch
 *               muss sagen, ob das hier der echte Shop ist.
 *  - kopie:     die Adresse weicht ab und die Umgebung ist nicht
 *               `production`, oder die Adresse ist als Kopie erklärt.
 *  - unbekannt: die gespeicherte Adresse ist keine.
 *
 * Außer `heimisch` hält jede Lage an, was nach außen wirkt (Bauplan E3):
 * Übertragung, Rechnungsnummern, Versand an Käufer.
 *
 * Die Lage ist eine reine Frage - sie schreibt nichts, auch nicht beim ersten
 * Mal, und darf deshalb auf jedem Bildschirm gestellt werden (Befund 6-11).
 * Geschrieben wird in `beobachten()` beim Start jeder Anfrage: die Akte, wenn
 * es noch keine gibt, und der Zeitpunkt, an dem eine Adresse zum ersten Mal
 * abwich. Danach festgehalten wird die Heimat nur nach einem Verbinden über
 * die App und - bei einem Shop ohne Verbindung - auf die Antwort „echter
 * Shop“. NIE STILL: Der erste Entwurf zog sie nach, wenn nichts nach außen
 * wirkte; dann genügte in einer Kopie „Rechnungsmodul aus und wieder an“, und
 * ihr Feger schickte die offenen Rechnungen des Originals an dessen Käufer
 * (LGP-5154-004).
 */
final class Installation {

	public const HEIMISCH  = 'heimisch';
	public const FRAGE     = 'frage';
	public const KOPIE     = 'kopie';
	public const UNBEKANNT = 'unbekannt';
	/** In der Saldofest-App als Kopie gekennzeichnet (Paket 2, Schritt 5.8b-1, [770]) - gilt vor HEIMISCH. */
	public const GESPERRT = 'gesperrt';

	/** Was nach einem Umzug mit dem geschieht, was davor offen war (E4). */
	public const VORHER_OFFEN     = 'offen';
	public const VORHER_NACHHOLEN = 'nachholen';
	public const VORHER_VERWORFEN = 'verworfen';

	private const OPTION = 'saldofest_installation';

	/** Höchstens eine Mail je Tag (Gegenlesung 11.10.2026). */
	private const MAIL_ABSTAND_S = 86400;

	/**
	 * Die gespeicherte Adresse, einmal je Anfrage gelesen.
	 *
	 * @var string|null
	 */
	private static ?string $adresse = null;

	/**
	 * Rein: die Lage aus Akte und laufendem Stand.
	 *
	 * @param array{schluessel: string, umgebung: string, kopien: array<string, int>}|null $akte       Die Akte, oder null (noch keine).
	 * @param string|null                                                                  $schluessel Schlüssel der gespeicherten Adresse.
	 * @param string                                                                       $umgebung   Laufender Umgebungstyp.
	 */
	public static function urteil( ?array $akte, ?string $schluessel, string $umgebung ): string {
		// Gegenlesung 5.8b, Fassung 2 (B1): Eine Kopie unter derselben Adresse hat dieselbe Umgebung - die Liste `kopien`
		// käme nach HEIMISCH zu spät. Die Marke der App steht deshalb vor allem anderen.
		if ( null !== $akte && (int) ( $akte['gesperrt'] ?? 0 ) > 0 ) {
			return self::GESPERRT;
		}
		if ( null === $schluessel ) {
			return self::UNBEKANNT;
		}
		if ( null === $akte || ( $akte['schluessel'] === $schluessel && $akte['umgebung'] === $umgebung ) ) {
			return self::HEIMISCH;
		}
		if ( isset( $akte['kopien'][ $schluessel ] ) ) {
			return self::KOPIE;
		}
		// Eine andere Adresse in einer Testumgebung ist die Kopie, die der
		// Hoster angelegt hat. Dieselbe Adresse mit anderem Umgebungstyp ist
		// es nicht sicher: Ein echter Shop, dem jemand `staging` gesetzt hat,
		// darf nicht still anhalten - er wird gefragt.
		if ( $akte['schluessel'] !== $schluessel && 'production' !== $umgebung ) {
			return self::KOPIE;
		}
		return self::FRAGE;
	}

	/**
	 * Die gespeicherte Adresse: der ROHE Wert der Option `home`.
	 *
	 * An jedem Filter vorbei, und ausdrücklich NICHT `WP_HOME` (Gegenlesung
	 * 11.10.2026): Bitnami - und damit AWS Lightsail - baut `WP_HOME` aus
	 * `$_SERVER['HTTP_HOST']`. Ein Aufruf über die IP, eine Zweitdomain oder
	 * eine gefälschte `Host`-Kopfzeile hätte sonst eine neue Installation
	 * gemeldet und echte Rechnungen angehalten, und ein Server-Cron über die
	 * Kommandozeile sähe gar keine Adresse. Die rohe Option ändert nur, wer die
	 * Datenbank ändert. `home_url()` taugt aus demselben Grund nicht: Es baut
	 * das Schema aus dem laufenden Aufruf und lässt jeden Filter mitwirken
	 * (LGP-0431-005).
	 *
	 * Gelesen aus den Optionen, die WordPress beim Start ohnehin lädt
	 * (`wp_load_alloptions()` liefert sie, wie sie gespeichert sind - die
	 * `option_home`-Filter wirken erst in `get_option()`); eine eigene Abfrage
	 * nur, wenn `home` dort fehlt.
	 */
	public static function adresse(): string {
		if ( null !== self::$adresse ) {
			return self::$adresse;
		}
		$roh = null;
		if ( function_exists( 'wp_load_alloptions' ) ) {
			$alle = wp_load_alloptions();
			$roh  = is_array( $alle ) && isset( $alle['home'] ) && is_string( $alle['home'] ) ? $alle['home'] : null;
		}
		global $wpdb;
		// Nur das echte Datenbankobjekt: Proben setzen eigene Doppelgaenger
		// in `$wpdb` (LogSpy), und die kennen die Optionstabelle nicht.
		if ( null === $roh && isset( $wpdb ) && $wpdb instanceof \wpdb ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- der rohe Wert ist der Zweck: an jedem Optionsfilter vorbei; einmal je Anfrage, im Feld oben gehalten.
			$roh = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", 'home' ) );
		}
		// Ohne Datenbank (die reine Probenstrecke) antwortet der Stellvertreter
		// - dort gibt es keine Filter, an denen vorbeizulesen waere.
		self::$adresse = is_string( $roh ) ? $roh : (string) get_option( 'home', '' );
		return self::$adresse;
	}

	/**
	 * Den gelesenen Wert vergessen - wenn der Händler die Adresse in derselben
	 * Anfrage ändert (Einstellungen → Allgemein), und in Proben.
	 */
	public static function vergessen(): void {
		self::$adresse = null;
	}

	/**
	 * Der Schlüssel der gespeicherten Adresse, oder null.
	 */
	public static function schluessel(): ?string {
		return ShopAdresse::schluessel( self::adresse() );
	}

	/**
	 * Der Umgebungstyp der laufenden Installation.
	 */
	public static function umgebung(): string {
		return function_exists( 'wp_get_environment_type' ) ? (string) wp_get_environment_type() : 'production';
	}

	/**
	 * Die Lage der laufenden Installation - rein, ohne zu schreiben.
	 */
	public static function lage(): string {
		return self::urteil( self::akte(), self::schluessel(), self::umgebung() );
	}

	/**
	 * Ob hier gerade angehalten ist, was nach außen wirkt.
	 */
	public static function angehalten(): bool {
		return self::HEIMISCH !== self::lage();
	}

	/**
	 * Beim Start jeder Anfrage: die Akte anlegen, wenn es keine gibt, und den
	 * Zeitpunkt der ersten Abweichung einer Adresse festhalten.
	 *
	 * Höchstens ein Schreiben, und das einmal je Installation und Adresse -
	 * sonst liest es nur, was WordPress ohnehin geladen hat. Die erste
	 * Abweichung braucht E4: Was davor offen war, stammt aus der kopierten
	 * Datenbank, und das kann der alte Server schon erledigt haben.
	 */
	public static function beobachten(): void {
		$schluessel = self::schluessel();
		if ( null === $schluessel ) {
			return;
		}
		$akte = self::akte();
		if ( null === $akte ) {
			self::festhalten();
			return;
		}
		if ( self::HEIMISCH === self::urteil( $akte, $schluessel, self::umgebung() ) || isset( $akte['abweichung'][ $schluessel ] ) ) {
			return;
		}
		$akte['abweichung'][ $schluessel ] = time();
		self::schreiben( $akte );
	}

	/**
	 * Was nach dem letzten Umzug mit dem geschieht, was davor offen war: die
	 * Grenze und die Entscheidung - oder null, wenn es nichts zu entscheiden
	 * gibt (Bauplan E4).
	 *
	 * @return array{grenze: int, entscheidung: string}|null
	 */
	public static function vorher(): ?array {
		$akte = self::akte();
		if ( null === $akte || 0 === $akte['umzug_grenze'] ) {
			return null;
		}
		return array(
			'grenze'       => $akte['umzug_grenze'],
			'entscheidung' => $akte['umzug_vorher'],
		);
	}

	/**
	 * Die Akte, oder null, wenn es noch keine gibt.
	 *
	 * @return array{adresse: string, schluessel: string, umgebung: string, seit: int, kopien: array<string, int>, abweichung: array<string, int>, letzte_mail: int, umzug_grenze: int, umzug_vorher: string, gesperrt: int}|null
	 */
	public static function akte(): ?array {
		$roh = get_option( self::OPTION, null );
		if ( ! is_array( $roh ) || ! isset( $roh['schluessel'], $roh['umgebung'] ) || '' === (string) $roh['schluessel'] ) {
			return null;
		}
		$vorher = (string) ( $roh['umzug_vorher'] ?? '' );
		return array(
			'adresse'      => (string) ( $roh['adresse'] ?? '' ),
			'schluessel'   => (string) $roh['schluessel'],
			'umgebung'     => (string) $roh['umgebung'],
			'seit'         => (int) ( $roh['seit'] ?? 0 ),
			'kopien'       => self::zeitliste( $roh['kopien'] ?? array() ),
			'abweichung'   => self::zeitliste( $roh['abweichung'] ?? array() ),
			'letzte_mail'  => (int) ( $roh['letzte_mail'] ?? 0 ),
			'umzug_grenze' => (int) ( $roh['umzug_grenze'] ?? 0 ),
			'umzug_vorher' => in_array( $vorher, array( self::VORHER_OFFEN, self::VORHER_NACHHOLEN, self::VORHER_VERWORFEN ), true ) ? $vorher : self::VORHER_OFFEN,
			'gesperrt'     => (int) ( $roh['gesperrt'] ?? 0 ),
		);
	}

	/**
	 * Die laufende Installation wird Heimat.
	 *
	 * Erklärte Kopien und erste Abweichungen bleiben stehen - sie sagen etwas
	 * über ANDERE Adressen.
	 */
	public static function festhalten(): void {
		$schluessel = self::schluessel();
		if ( null === $schluessel ) {
			return;
		}
		$akte = self::akte();
		self::schreiben(
			array(
				'adresse'      => self::adresse(),
				'schluessel'   => $schluessel,
				'umgebung'     => self::umgebung(),
				'seit'         => time(),
				'kopien'       => null === $akte ? array() : $akte['kopien'],
				'abweichung'   => null === $akte ? array() : $akte['abweichung'],
				'letzte_mail'  => null === $akte ? 0 : $akte['letzte_mail'],
				'umzug_grenze' => null === $akte ? 0 : $akte['umzug_grenze'],
				'umzug_vorher' => null === $akte ? self::VORHER_OFFEN : $akte['umzug_vorher'],
				'gesperrt'     => null === $akte ? 0 : $akte['gesperrt'],
			)
		);
	}

	/**
	 * Der Kontoinhaber hat diese Installation in der App als Kopie gekennzeichnet (`409 fremde_installation`, [770]).
	 * Heraus kommt sie nur über ein Neuverbinden (`heimat_hier()` löscht die Marke).
	 */
	public static function als_kopie_sperren(): void {
		$akte = self::akte();
		if ( null === $akte ) {
			self::festhalten();
			$akte = self::akte();
		}
		if ( null === $akte || $akte['gesperrt'] > 0 ) {
			return;
		}
		$akte['gesperrt'] = time();
		self::schreiben( $akte );
	}

	/**
	 * Ob hier etwas nach außen wirkt: eine Verbindung zum Dienst oder das
	 * Rechnungsmodul. Das entscheidet, ob der Hinweis erscheint - nicht die
	 * Lage (Korrektur des ersten Entwurfs, siehe Kopf der Klasse).
	 */
	public static function wirkt_nach_aussen(): bool {
		return Sync\Connection::enrolled() || Invoice\InvoiceSettings::active();
	}

	/**
	 * „Das ist mein echter Shop“ - im Shop gilt die Antwort nur ohne
	 * Verbindung (E4).
	 *
	 * Ein verbundener Shop bestätigt in der App: Dort meldet sich der
	 * Kontoinhaber an und sieht, wann sich der Shop unter der alten Adresse
	 * zuletzt gemeldet hat. Ein Entwickler mit WordPress-Zugang zu einer Kopie
	 * kommt dort nicht hin (Gegenlesung 11.10.2026: sonst nummerierte die
	 * Kopie Gehaltenes aus dem kopierten Zähler).
	 *
	 * @return bool Ob die Antwort hier gilt.
	 */
	public static function bestaetige_echt(): bool {
		if ( Sync\Connection::enrolled() ) {
			return false;
		}
		return self::heimat_hier();
	}

	/**
	 * Nach dem Verbinden über die App (E4/E5): Der Kontoinhaber hat dort
	 * bestätigt, dass dieser Shop seiner ist - bei einem Umzug mit beiden
	 * Adressen und der letzten Meldung der alten vor Augen. Die laufende
	 * Installation wird Heimat; ohne Akte entsteht sie hier. Was vor der ersten
	 * Abweichung offen war, wartet wie bei der lokalen Antwort auf den Händler.
	 */
	public static function nach_verbinden(): void {
		if ( null === self::akte() ) {
			self::festhalten();
			return;
		}
		if ( self::HEIMISCH === self::lage() ) {
			return;
		}
		self::heimat_hier();
	}

	/**
	 * „Das ist eine Kopie“: Die laufende Adresse bleibt angehalten, ohne Frage.
	 */
	public static function erklaere_kopie(): void {
		$akte       = self::akte();
		$schluessel = self::schluessel();
		if ( null === $akte || null === $schluessel ) {
			return;
		}
		$akte['kopien'][ $schluessel ] = time();
		self::schreiben( $akte );
	}

	/**
	 * Die Entscheidung über das, was vor der ersten Abweichung offen war (E4).
	 *
	 * @param string $entscheidung `nachholen` oder `verworfen`.
	 */
	public static function entscheide_vorher( string $entscheidung ): void {
		$akte = self::akte();
		if ( null === $akte || 0 === $akte['umzug_grenze'] || ! in_array( $entscheidung, array( self::VORHER_NACHHOLEN, self::VORHER_VERWORFEN ), true ) ) {
			return;
		}
		$akte['umzug_vorher'] = $entscheidung;
		self::schreiben( $akte );
	}

	/**
	 * Die laufende Adresse wird Heimat - und was vor ihrer ersten Abweichung
	 * offen war, wartet auf die Entscheidung des Händlers.
	 */
	private static function heimat_hier(): bool {
		$schluessel = self::schluessel();
		$akte       = self::akte();
		if ( null === $schluessel || null === $akte ) {
			return false;
		}
		$grenze = $akte['abweichung'][ $schluessel ] ?? 0;
		unset( $akte['kopien'][ $schluessel ] );
		$akte['adresse']      = self::adresse();
		$akte['schluessel']   = $schluessel;
		$akte['umgebung']     = self::umgebung();
		$akte['seit']         = time();
		$akte['umzug_grenze'] = $grenze;
		$akte['umzug_vorher'] = self::VORHER_OFFEN;
		$akte['gesperrt']     = 0;
		self::schreiben( $akte );
		return true;
	}

	/**
	 * Der eine Satz, der die Pause erklärt - überall, wo ein Handgriff an ihr
	 * scheitert. Ein Satz, der dreimal existiert, sind drei Sätze (Befund 6-4).
	 */
	public static function pause_satz(): string {
		return __( 'Diese WordPress-Installation läuft unter einer anderen Adresse oder Umgebung als bisher; Saldofest hat deshalb angehalten, bis bestätigt ist, dass hier der echte Shop läuft.', 'saldofest' );
	}

	/**
	 * Den Händler einmal erreichen, wenn eine Frage Arbeit zurückhält.
	 *
	 * Nur in der Lage `frage` - eine Kopie ist gewollt und braucht keine Mail
	 * -, höchstens einmal am Tag, an die Adresse des Shops. Ein Umzug, den
	 * niemand bestätigt, hält sonst Rechnungen echter Käufer an, und der
	 * Händler erfährt es erst, wenn er die Verwaltung öffnet.
	 *
	 * @param int|null $jetzt Uhr für Proben.
	 */
	public static function melde( ?int $jetzt = null ): void {
		$jetzt = $jetzt ?? time();
		$akte  = self::akte();
		if ( null === $akte || self::FRAGE !== self::lage() || $jetzt - $akte['letzte_mail'] < self::MAIL_ABSTAND_S ) {
			return;
		}
		$an = (string) get_option( 'admin_email', '' );
		if ( '' === $an ) {
			return;
		}
		$akte['letzte_mail'] = $jetzt;
		self::schreiben( $akte );
		$gesendet = wp_mail( $an, Typografie::text( self::mail_betreff() ), Typografie::text( self::mail_text( $akte['adresse'], self::adresse() ) ) );
		if ( ! $gesendet ) {
			Log::warn( 'installation_mail', 'The notice that this installation is paused could not be mailed.', array( 'reason' => 'wp_mail' ) );
		}
	}

	/**
	 * Betreff der Mail.
	 */
	public static function mail_betreff(): string {
		return __( 'Saldofest hält in Ihrem Shop an – bitte kurz bestätigen', 'saldofest' );
	}

	/**
	 * Text der Mail: was geschehen ist, was ruht, was zu tun ist.
	 *
	 * @param string $bisher Adresse der Heimat.
	 * @param string $jetzt  Adresse, unter der das Plugin jetzt läuft.
	 */
	public static function mail_text( string $bisher, string $jetzt ): string {
		$verwaltung = function_exists( 'admin_url' ) ? admin_url( 'admin.php?page=saldofest' ) : $jetzt . '/wp-admin/';
		// Zeilenumbrüche als Zeichen, nicht als Escape: Dieser Quelltext reist
		// durch Werkzeuge, die Backslashes verschlucken (Erinnerung im Projekt).
		$zeile = chr( 10 );
		return implode(
			$zeile . $zeile,
			array(
				__( 'Guten Tag,', 'saldofest' ),
				__( 'Saldofest läuft in einer WordPress-Installation, die anders aussieht als bisher:', 'saldofest' ),
				sprintf( /* translators: %s: previous shop address */ __( 'bisher: %s', 'saldofest' ), $bisher ) . $zeile
					. sprintf( /* translators: %s: current shop address */ __( 'jetzt: %s', 'saldofest' ), $jetzt ),
				__( 'Das passiert bei einem Umzug – oder wenn eine Kopie des Shops entsteht, etwa eine Testumgebung.', 'saldofest' ),
				__( 'Bis Sie es bestätigen, vergibt Saldofest dort keine Rechnungsnummern, verschickt keine Rechnungen an Käufer und überträgt nichts an Ihr Saldofest-Konto. Es geht nichts verloren.', 'saldofest' ),
				sprintf( /* translators: %s: admin URL of the Saldofest screen */ __( 'Ist das Ihr echter Shop, zum Beispiel nach einem Umzug? Dann bestätigen Sie es hier: %s', 'saldofest' ), $verwaltung ),
				__( 'Ist es eine Testumgebung? Dann müssen Sie nichts tun. Am einfachsten deaktivieren Sie Saldofest dort.', 'saldofest' ),
				__( 'Diese Nachricht kommt höchstens einmal am Tag.', 'saldofest' ),
			)
		);
	}

	/**
	 * Die Akte schreiben - geladen mit jeder Anfrage, denn jede fragt nach ihr.
	 *
	 * @param array<string, mixed> $akte Die Akte.
	 */
	private static function schreiben( array $akte ): void {
		update_option( self::OPTION, $akte, true );
	}

	/**
	 * Zeitstempel je Adressschlüssel, begrenzt.
	 *
	 * @param mixed $roh Gespeicherter Wert.
	 * @return array<string, int>
	 */
	private static function zeitliste( $roh ): array {
		if ( ! is_array( $roh ) ) {
			return array();
		}
		$liste = array();
		foreach ( $roh as $schluessel => $zeit ) {
			if ( is_string( $schluessel ) && '' !== $schluessel ) {
				$liste[ $schluessel ] = (int) $zeit;
			}
		}
		// Begrenzt: Eine Testumgebung, die jede Woche unter einer neuen
		// Adresse entsteht, soll die Akte nicht wachsen lassen.
		return array_slice( $liste, -20, null, true );
	}
}
