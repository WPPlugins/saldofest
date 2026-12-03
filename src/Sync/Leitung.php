<?php
/**
 * Die Leitung zum Dienst: ein Urteil für jede Antwort und ein gespeicherter Zustand (Paket 2, Schritt 5.2;
 * DECISIONS [762] E6–E8; Zustandsliste im Register, `belege\behebung\p2\spec-leitung-plugin.md`).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Urteil und Zustand der Leitung.
 *
 * Bis zum 12.10.2026 las jede Stelle dieselbe Antwort anders: die Einordnung der Warteschlange mit vier eigenen Zweigfolgen in
 * Warteschlange, Tagesabgleich, Einstellungen und Bildern, der Abgleich-Reiter mit `200 === code`, der Stapel-Abruf mit
 * `200 !== code`, das Erneuern mit zwei Antworten, das Verbinden mit einem eigenen Schalter. Ein toter Zugang hieß
 * deshalb hier „Uhr“, dort „nicht erreichbar“ (LGP-5153-007, LGP-5153-002).
 *
 * Diese Klasse urteilt EINMAL: am Fehlercode, nicht am Status - 409 heißt `contract_ahead`, `token_superseded` oder
 * `connect_conflict`, 401 hat fünf Ursachen. Sie hält den Zustand, den eine Antwort hinterlässt, mit dem Zeitpunkt
 * seines ERSTEN Auftretens (LGP-0225-008), und sie weiß, welche Tür welchen Zustand aufheben darf: Die Status-Abfrage
 * ist von der Fassungssperre ausgenommen, also beweist ihre 200 nie, dass das Plugin wieder neu genug ist.
 *
 * Getrennt bleibt, was nicht hierher gehört. Den ZUGANG (Site, Token, Adresse, getrennt, umgezogen) hält `Connection`.
 * Die lokalen Lagen - angehaltene Installation, fehlendes OpenSSL, unbrauchbare Adresse, unlesbarer Schlüssel,
 * gesperrte ausgehende Verbindungen - werden bei jedem Lesen festgestellt und nie gespeichert: Sie sind Eigenschaften der
 * Umgebung, und ein gespeicherter Wert überlebte seine Ursache.
 */
final class Leitung {

	/** Wo der Zustand liegt. */
	public const OPTION = 'saldofest_leitung';

	/** Der Haken, wenn eine angenommene Antwort einen Haltezustand aufhebt. */
	public const FREI = 'saldofest_leitung_frei';

	/** Eine angenommene Antwort. */
	public const OK = 'ok';

	/** Lokal: Diese Installation ist angehalten - Kopie, Umzug, ungültige Adresse (L1). */
	public const L1_ANGEHALTEN = 'angehalten';
	/** Lokal: Die Dienstadresse ist unbrauchbar oder unverschlüsselt (L3). */
	public const L3_ADRESSE = 'adresse';

	/** Netz: WordPress sperrt ausgehende Verbindungen (N1). */
	public const N1_GESPERRT = 'gesperrt';
	/** Netz: Der Server kann das Zertifikat nicht prüfen (N2). */
	public const N2_ZERTIFIKAT = 'zertifikat';
	/** Netz: Die Saldofest-App antwortet nicht - vorübergehend (N3, F-P04). */
	public const N3_STOERUNG = 'stoerung';
	/** Netz: Die Adresse leitet weiter, und dem folgt der Client nicht (N4). */
	public const N4_WEITERLEITUNG = 'weiterleitung';

	/** Zugang: getrennt, das Token ist widerrufen (Z1, F-P05). */
	public const Z1_GETRENNT = 'getrennt';
	/** Zugang: umgezogen (Z2, `site_moved`). */
	public const Z2_UMGEZOGEN = 'umgezogen';
	/** Zugang: Die Saldofest-App erkennt den Schlüssel nicht mehr (Z3, LGP-5153-007). */
	public const Z3_UNBEKANNT = 'zugang_unbekannt';
	/** Zugang: Die Uhr des Servers weicht ab (Z4, F-P11). */
	public const Z4_UHR = 'uhr';
	/** Zugang: Die Signatur-Kopfzeilen kommen nicht an (Z5). */
	public const Z5_KOPFZEILEN = 'kopfzeilen';
	/** Zugang: Die Antwort auf das Erneuern ist nicht angekommen (Z6a). */
	public const Z6A_ERNEUERUNG_OFFEN = 'erneuerung_offen';
	/** Zugang: Der Dienst hat schon erneuert, der neue Schlüssel kam nie an (Z6b, `token_superseded`). */
	public const Z6B_ERNEUERUNG_ERSETZT = 'erneuerung_ersetzt';
	/** Zugang: Zwei Stände des Shops melden sich - eine Kopie oder eine zurückgespielte Sicherung (Z7, `gegabelt`, [770]). */
	public const Z7_GEGABELT = 'gegabelt';
	/** Zugang: Diese Installation ist in der Saldofest-App als Kopie gekennzeichnet (Z8, `fremde_installation`, [770]). */
	public const Z8_KOPIE = 'als_kopie_gekennzeichnet';

	/** Vertrag: Das Plugin ist zu alt (V1, 426). */
	public const V1_PLUGIN_ALT = 'plugin_alt';
	/** Vertrag: Die Saldofest-App ist älter als das Plugin (V2, `contract_ahead`). */
	public const V2_APP_ALT = 'app_alt';
	/** Vertrag: Die Saldofest-App lehnt jede Sendung mit derselben Begründung ab (V3). */
	public const V3_SYSTEMATISCH = 'systematisch';

	/** Konto: gesperrt (K1). */
	public const K1_KONTO_GESPERRT = 'konto_gesperrt';
	/** Konto: Shop pausiert (K2). */
	public const K2_SHOP_PAUSIERT = 'shop_pausiert';
	/** Konto: Testphase abgelaufen (K3). */
	public const K3_TESTPHASE_ENDE = 'testphase_ende';
	/** Konto: Abo beendet - oder ohne Angabe des Anlasses (K4). */
	public const K4_ABO_ENDE = 'abo_ende';

	/** Eine Nutzlast wurde abgelehnt - das gilt ihr, nicht der Leitung (D1). */
	public const D1_NUTZLAST = 'nutzlast';
	/** Eine Antwort, die nur der Handgriff selbst meldet (Verbinden-Konflikt, fehlende Datei). */
	public const RUECKMELDUNG = 'rueckmeldung';

	/** Angenommen. */
	public const ART_OK = 'ok';
	/** Der Client hat gar nicht erst gefragt. */
	public const ART_LOKAL = 'lokal';
	/** Der Dienst sagt, das Token sei wertlos - das gehört `Connection`. */
	public const ART_TOKEN_WEG = 'token_weg';
	/** Ein Mensch muss handeln; das Plugin probt höchstens stündlich ohne Rumpf (G5). */
	public const ART_PROBE = 'probe';
	/** Wie Probe, aber ohne dass eine Probe ohne Rumpf etwas beweisen könnte. */
	public const ART_HALTEN = 'halten';
	/** Vorübergehend: Die Leiter 15 min / 1 h / 6 h läuft weiter (F-P04). */
	public const ART_LEITER = 'leiter';
	/** Die Nutzlast wird geparkt, die Leitung bleibt frei. */
	public const ART_PARKEN = 'parken';
	/** Gilt nur dem Handgriff, der gefragt hat. */
	public const ART_RUECKMELDUNG = 'rueckmeldung';

	/** Wie oft ein Haltezustand höchstens geprüft wird (Zustandsliste G5). */
	public const PROBE_ABSTAND_S = 3600;

	/**
	 * Nach dieser Zeit beweist jede angenommene Antwort, dass eine unbestätigte Erneuerung nicht stattgefunden hat: Der
	 * alte Schlüssel gälte nach einer Erneuerung nur noch 24 Stunden (Zustandsliste Z6, eine Stunde Abstand).
	 */
	public const ERNEUERUNG_BEWEIS_S = 25 * 3600;

	/** Türen mit voller Beweiskraft: Tarif-, Fassungs- und Vertragstor (Zustandsliste §1.2). */
	public const TUER_VOLL = 'voll';
	/** Lesetüren: Fassungs- und Vertragstor, aber kein Tarif-Tor. */
	public const TUER_LESEN = 'lesen';
	/** Die Status-Abfrage (Route 21): weder Tarif- noch Fassungstor. */
	public const TUER_STATUS = 'status';

	/** Was eine angenommene Antwort einer Lesetür aufhebt: alles außer dem Tarif. */
	private const LESEN_HEBT_AUF = array(
		self::N2_ZERTIFIKAT,
		self::N3_STOERUNG,
		self::N4_WEITERLEITUNG,
		self::Z3_UNBEKANNT,
		self::Z4_UHR,
		self::Z5_KOPFZEILEN,
		self::K1_KONTO_GESPERRT,
		self::K2_SHOP_PAUSIERT,
		self::V1_PLUGIN_ALT,
		self::V2_APP_ALT,
		self::Z7_GEGABELT,
		self::Z8_KOPIE,
	);

	/**
	 * Was die Status-Abfrage aufhebt - nie die Fassung: Sie ist von der Sperre ausgenommen (c46b22e). Die Gabelung (Z7)
	 * hebt sie nur auf, wenn ihre Antwort keine Lage mehr nennt: Eine 200 mit `stab_lage` ist das Urteil Z7 selbst
	 * (`urteil()`), keine angenommene Antwort (Gegenlesung 5.8b, Fassung 2).
	 */
	private const STATUS_HEBT_AUF = array(
		self::N2_ZERTIFIKAT,
		self::N3_STOERUNG,
		self::N4_WEITERLEITUNG,
		self::Z3_UNBEKANNT,
		self::Z4_UHR,
		self::Z5_KOPFZEILEN,
		self::K1_KONTO_GESPERRT,
		self::K2_SHOP_PAUSIERT,
		self::Z7_GEGABELT,
		self::Z8_KOPIE,
	);

	/** Die Arten, deren Zustand festgehalten wird. */
	private const GEMERKT = array( self::ART_PROBE, self::ART_HALTEN, self::ART_LEITER );

	/** TLS-Fehler von cURL, an der Nummer erkannt (Zustandsliste §1.1, N2). */
	private const TLS_FEHLER = array( 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 80, 82, 83, 90, 91 );

	/**
	 * Unter welchem Code ein Zustand protokolliert wird: der aus Blaupause 6.1/6.4, wo es einen gibt. Eine Tafel und
	 * öffentlich, damit `LogTextTest` die Codes findet, die hier geschrieben werden - eine Zeile je Weg wäre die
	 * Zersplitterung, die diese Klasse beendet.
	 */
	public const PROTOKOLL = array(
		self::Z1_GETRENNT       => 'F-P05',
		self::Z2_UMGEZOGEN      => 'F-P05',
		self::Z3_UNBEKANNT      => 'F-P11',
		self::Z4_UHR            => 'F-P11',
		self::Z5_KOPFZEILEN     => 'F-P11',
		self::V1_PLUGIN_ALT     => 'F-S11',
		self::V2_APP_ALT        => 'F-S18',
		self::K1_KONTO_GESPERRT => 'F-S16',
		self::K2_SHOP_PAUSIERT  => 'F-S16',
		self::K3_TESTPHASE_ENDE => 'F-S16',
		self::K4_ABO_ENDE       => 'F-S16',
		self::Z7_GEGABELT       => 'F-P29',
		self::Z8_KOPIE          => 'F-P30',
	);

	/** Der Code der übrigen Haltezustände (N2, N4, V3). */
	public const PROTOKOLL_SONST = 'sync_leitung';

	/** Wie viel einer Netzmeldung in Speicher und Diagnose geht. */
	private const MELDUNG_ZEICHEN = 300;

	/**
	 * Das Urteil über eine Antwort. Rein - es liest weder Optionen noch Uhr.
	 *
	 * @param int                       $http     HTTP-Status; 0, wenn keine Antwort kam.
	 * @param array<string, mixed>|null $umschlag Der gelesene Rumpf (Fehlerumschlag 4.6), falls es einen gab.
	 * @param array<string, mixed>|null $netz     Bei Status 0: `code` und `meldung` des WP_Error; bei 3xx: `ziel_host`.
	 * @param string                    $weg      Welcher Weg fragte (`push`, `pruefsummen`, `einstellungen`, `bilder`,
	 *                                            `erneuern`, `status`, `stapel`, `datei`, `verbinden`, `trennen`).
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	public static function urteil( int $http, ?array $umschlag, ?array $netz, string $weg ): array {
		$urteil = self::urteil_roh( $http, $umschlag, $netz, $weg );
		// Beim Erneuern heißt „keine Antwort“ etwas anderes als überall sonst: Niemand weiß, ob der Dienst erneuert hat
		// (Z6a; Zustandsliste §1.3). Ein TLS-Fehler oder eine Sperre erreichen ihn gar nicht und bleiben, was sie sind.
		if ( 'erneuern' === $weg && self::N3_STOERUNG === $urteil['zustand'] && ( 0 === $http || 408 === $http || 502 === $http || 504 === $http ) ) {
			$urteil['zustand'] = self::Z6A_ERNEUERUNG_OFFEN;
			$urteil['art']     = self::ART_PROBE;
		}
		return $urteil;
	}

	/**
	 * Das Urteil ohne die Sonderregel des Erneuerns.
	 *
	 * @param int                       $http     HTTP-Status; 0, wenn keine Antwort kam.
	 * @param array<string, mixed>|null $umschlag Der gelesene Rumpf.
	 * @param array<string, mixed>|null $netz     Netzfehler oder Weiterleitungsziel.
	 * @param string                    $weg      Welcher Weg fragte.
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	private static function urteil_roh( int $http, ?array $umschlag, ?array $netz, string $weg ): array {
		$fehler  = is_array( $umschlag ) && is_array( $umschlag['error'] ?? null ) ? $umschlag['error'] : array();
		$code    = isset( $fehler['code'] ) && is_string( $fehler['code'] ) && '' !== $fehler['code'] ? $fehler['code'] : null;
		$details = isset( $fehler['details'] ) && is_array( $fehler['details'] ) ? $fehler['details'] : array();
		$ursache = isset( $details['cause'] ) && is_string( $details['cause'] ) && '' !== $details['cause'] ? $details['cause'] : null;
		$hinweis = isset( $fehler['hint'] ) && is_string( $fehler['hint'] ) && '' !== $fehler['hint'] ? $fehler['hint'] : null;
		if ( 0 === $http && is_array( $netz ) ) {
			$details['netz_code']    = (string) ( $netz['code'] ?? '' );
			$details['netz_meldung'] = self::meldung_kurz( (string) ( $netz['meldung'] ?? '' ) );
		}
		if ( $http >= 300 && $http < 400 ) {
			$details['ziel_host'] = is_array( $netz ) ? (string) ( $netz['ziel_host'] ?? '' ) : '';
		}
		// The service asks for the request number of an internal error; the sentence names it (`Leitungsbild`).
		$vorgang = Client::vorgangsnummer( array( 'body' => $umschlag ) );
		if ( null !== $vorgang ) {
			$details['vorgang'] = $vorgang;
		}
		$bau = static function ( string $zustand, string $art ) use ( $code, $ursache, $details, $hinweis, $http ): array {
			return array(
				'zustand' => $zustand,
				'art'     => $art,
				'code'    => $code,
				'ursache' => $ursache,
				'details' => $details,
				'hinweis' => $hinweis,
				'http'    => $http,
			);
		};

		if ( 200 === $http && is_array( $umschlag ) && isset( $umschlag['stab_lage'] ) ) {
			// Paket 2, Schritt 5.8b-1 ([770]): Die Status-Abfrage antwortet einer gegabelten Linie mit 200 und der Lage -
			// das ist das Urteil Z7, keine angenommene Antwort. Sonst höbe die stündliche Probe die Gabelung auf.
			return $bau( self::Z7_GEGABELT, self::ART_PROBE );
		}
		if ( 200 === $http ) {
			return $bau( self::OK, self::ART_OK );
		}
		if ( 0 === $http ) {
			return self::urteil_ohne_antwort( $code, $details, $bau );
		}
		if ( $http >= 300 && $http < 400 ) {
			return $bau( self::N4_WEITERLEITUNG, self::ART_PROBE );
		}
		if ( 401 === $http ) {
			return self::urteil_401( $code, $ursache, $weg, $bau );
		}
		if ( 403 === $http ) {
			return self::urteil_403( $code, $details, $bau );
		}
		if ( 409 === $http ) {
			// Am CODE, nicht am Status: 409 heißt dreierlei.
			if ( 'contract_ahead' === $code ) {
				return $bau( self::V2_APP_ALT, self::ART_PROBE );
			}
			if ( 'token_superseded' === $code ) {
				return $bau( self::Z6B_ERNEUERUNG_ERSETZT, self::ART_PROBE );
			}
			if ( 'connect_conflict' === $code ) {
				return $bau( self::RUECKMELDUNG, self::ART_RUECKMELDUNG );
			}
			// Paket 2, Schritt 5.8b-1 ([770]): der Staffelstab.
			if ( 'gegabelt' === $code ) {
				return $bau( self::Z7_GEGABELT, self::ART_PROBE );
			}
			if ( 'fremde_installation' === $code ) {
				return $bau( self::Z8_KOPIE, self::ART_PROBE );
			}
			if ( 'stab_veraltet' === $code ) {
				// Eine Einmal-Anfrage trug den Wert von vor der letzten Meldung - die nächste trägt den neuen.
				return $bau( self::N3_STOERUNG, self::ART_LEITER );
			}
			return $bau( self::V3_SYSTEMATISCH, self::ART_HALTEN );
		}
		if ( 426 === $http ) {
			return $bau( self::V1_PLUGIN_ALT, self::ART_PROBE );
		}
		if ( 400 === $http || 413 === $http || 422 === $http ) {
			// Eine Ablehnung nennt eine Nutzlast (Befund K-1) - außer bei den Prüfsummen: Deren Rumpf hat immer dieselbe
			// Form, also ist dort jede dauerhafte Ablehnung systematisch.
			return 'pruefsummen' === $weg
				? $bau( self::V3_SYSTEMATISCH, self::ART_HALTEN )
				: $bau( self::D1_NUTZLAST, self::ART_PARKEN );
		}
		if ( 404 === $http && ( 'stapel' === $weg || 'datei' === $weg ) ) {
			return $bau( self::RUECKMELDUNG, self::ART_RUECKMELDUNG );
		}
		// 408, 429, 5xx, andere 2xx und alles Unbekannte: vorübergehend.
		return $bau( self::N3_STOERUNG, self::ART_LEITER );
	}

	/**
	 * Keine Antwort: Der Client hat sich selbst geantwortet, oder WordPress meldet einen Netzfehler.
	 *
	 * @param string|null          $code    Fehlercode der eigenen Antwort.
	 * @param array<string, mixed> $details Mit `netz_code` und `netz_meldung`, falls es einen WP_Error gab.
	 * @param callable             $bau     Baut das Urteil.
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	private static function urteil_ohne_antwort( ?string $code, array $details, callable $bau ): array {
		if ( Client::ANGEHALTEN === $code ) {
			return $bau( self::L1_ANGEHALTEN, self::ART_LOKAL );
		}
		if ( 'api_url_plain' === $code || 'api_url_unusable' === $code ) {
			return $bau( self::L3_ADRESSE, self::ART_LOKAL );
		}
		if ( 'http_request_not_executed' === ( $details['netz_code'] ?? '' ) ) {
			// Eine Eigenschaft der wp-config.php, nicht des Dienstes: Jeder Lauf stellt sie kostenlos neu fest (G2).
			return $bau( self::N1_GESPERRT, self::ART_LOKAL );
		}
		if ( self::tls_fehler( (string) ( $details['netz_meldung'] ?? '' ) ) ) {
			return $bau( self::N2_ZERTIFIKAT, self::ART_PROBE );
		}
		return $bau( self::N3_STOERUNG, self::ART_LEITER );
	}

	/**
	 * Die fünf Ursachen eines 401.
	 *
	 * @param string|null $code    Fehlercode.
	 * @param string|null $ursache `details.cause`.
	 * @param string      $weg     Wer fragte.
	 * @param callable    $bau     Baut das Urteil.
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	private static function urteil_401( ?string $code, ?string $ursache, string $weg, callable $bau ): array {
		if ( 'token_revoked' === $code ) {
			return $bau( self::Z1_GETRENNT, self::ART_TOKEN_WEG );
		}
		if ( 'site_moved' === $code ) {
			return $bau( self::Z2_UMGEZOGEN, self::ART_TOKEN_WEG );
		}
		if ( 'invalid_signature' !== $code ) {
			// Ein nacktes 401 erzeugen auch Vermittler; es bleibt vorübergehend (Befund A12-02).
			return $bau( self::N3_STOERUNG, self::ART_LEITER );
		}
		if ( 'signature' === $ursache || 'site_id' === $ursache ) {
			return $bau( self::Z3_UNBEKANNT, self::ART_PROBE );
		}
		if ( 'headers' === $ursache ) {
			return $bau( self::Z5_KOPFZEILEN, self::ART_PROBE );
		}
		if ( 'replay' === $ursache ) {
			// Dieselbe Anfrage zweimal: beim Erneuern die verlorene erste Antwort, sonst eine Wiederholung unterwegs.
			return 'erneuern' === $weg
				? $bau( self::Z6A_ERNEUERUNG_OFFEN, self::ART_PROBE )
				: $bau( self::N3_STOERUNG, self::ART_LEITER );
		}
		// Die Uhr - oder ein Dienst, der keine Ursache nennt (vor dem 14.09.2026) oder eine, die dieses Plugin nicht kennt.
		return $bau( self::Z4_UHR, self::ART_PROBE );
	}

	/**
	 * Die Kontozustände eines 403.
	 *
	 * @param string|null          $code    Fehlercode.
	 * @param array<string, mixed> $details `details` des Umschlags.
	 * @param callable             $bau     Baut das Urteil.
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	private static function urteil_403( ?string $code, array $details, callable $bau ): array {
		if ( 'account_locked' === $code ) {
			return $bau( self::K1_KONTO_GESPERRT, self::ART_PROBE );
		}
		if ( 'site_paused' === $code ) {
			return $bau( self::K2_SHOP_PAUSIERT, self::ART_PROBE );
		}
		if ( 'plan_required' === $code ) {
			return 'testphase' === ( $details['anlass'] ?? null )
				? $bau( self::K3_TESTPHASE_ENDE, self::ART_PROBE )
				: $bau( self::K4_ABO_ENDE, self::ART_PROBE );
		}
		// Ein 403 ohne bekannten Code kommt von einem Vermittler, nicht vom Dienst.
		return $bau( self::N3_STOERUNG, self::ART_LEITER );
	}

	/**
	 * Ob eine Meldung von cURL ein Zertifikats- oder TLS-Fehler ist.
	 *
	 * @param string $meldung Die Meldung des WP_Error.
	 */
	public static function tls_fehler( string $meldung ): bool {
		$nummer = array();
		if ( 1 === preg_match( '/cURL error (\d+)/', $meldung, $nummer ) && in_array( (int) $nummer[1], self::TLS_FEHLER, true ) ) {
			return true;
		}
		return 1 === preg_match( '/\b(SSL|TLS|certificate)\b/i', $meldung );
	}

	/**
	 * Eine Netzmeldung, wie sie in Speicher und Diagnose geht: ohne Abfrageteil einer Adresse, gekürzt.
	 *
	 * @param string $meldung Die Meldung des WP_Error.
	 */
	public static function meldung_kurz( string $meldung ): string {
		$ohne = (string) preg_replace( '/\?[^\s"\'<>]*/', '', $meldung );
		return function_exists( 'mb_substr' ) ? mb_substr( $ohne, 0, self::MELDUNG_ZEICHEN ) : substr( $ohne, 0, self::MELDUNG_ZEICHEN );
	}

	/**
	 * Der gespeicherte Zustand der Leitung - oder null, wenn sie frei ist.
	 *
	 * @return array{zustand: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int, seit: int, zuletzt: int, weg: string, probe_am: int}|null
	 *
	 * @phpstan-impure
	 */
	public static function stand(): ?array {
		return self::stand_aus( self::roh() );
	}

	/**
	 * Der Zustand einer Zeile - rein.
	 *
	 * @param array<string, mixed> $roh Die Zeile.
	 * @return array{zustand: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int, seit: int, zuletzt: int, weg: string, probe_am: int}|null
	 */
	private static function stand_aus( array $roh ): ?array {
		if ( '' === (string) ( $roh['zustand'] ?? '' ) ) {
			return null;
		}
		return array(
			'zustand'  => (string) $roh['zustand'],
			'code'     => isset( $roh['code'] ) && is_string( $roh['code'] ) ? $roh['code'] : null,
			'ursache'  => isset( $roh['ursache'] ) && is_string( $roh['ursache'] ) ? $roh['ursache'] : null,
			'details'  => isset( $roh['details'] ) && is_array( $roh['details'] ) ? $roh['details'] : array(),
			'hinweis'  => isset( $roh['hinweis'] ) && is_string( $roh['hinweis'] ) ? $roh['hinweis'] : null,
			'http'     => (int) ( $roh['http'] ?? 0 ),
			'seit'     => (int) ( $roh['seit'] ?? 0 ),
			'zuletzt'  => (int) ( $roh['zuletzt'] ?? 0 ),
			'weg'      => (string) ( $roh['weg'] ?? '' ),
			'probe_am' => (int) ( $roh['probe_am'] ?? 0 ),
		);
	}

	/**
	 * Die Marke einer unbestätigten Erneuerung (Z6) - oder null.
	 *
	 * Eine Marke, kein Zustand: Der bisherige Schlüssel überträgt weiter, bis der Dienst ihn widerruft, also hält sie
	 * keine Sendung an. Sie lebt neben dem Zustand, weil sie ihn überdauert - auch die Trennung, deren Satz dann sagt,
	 * dass die Erneuerung vom {versucht_am} den Shop nicht erreicht hat.
	 *
	 * @return array{zustand: string, versucht_am: int}|null
	 *
	 * @phpstan-impure
	 */
	public static function erneuerung(): ?array {
		return self::erneuerung_aus( self::roh() );
	}

	/**
	 * Die Marke einer Zeile - rein.
	 *
	 * @param array<string, mixed> $roh Die Zeile.
	 * @return array{zustand: string, versucht_am: int}|null
	 */
	private static function erneuerung_aus( array $roh ): ?array {
		$marke = $roh['erneuerung'] ?? null;
		if ( ! is_array( $marke ) || ! in_array( $marke['zustand'] ?? '', array( self::Z6A_ERNEUERUNG_OFFEN, self::Z6B_ERNEUERUNG_ERSETZT ), true ) ) {
			return null;
		}
		return array(
			'zustand'     => (string) $marke['zustand'],
			'versucht_am' => (int) ( $marke['versucht_am'] ?? 0 ),
		);
	}

	/**
	 * Den Zustand festhalten, den eine Antwort hinterlässt.
	 *
	 * Festgehalten wird nur, was die Leitung betrifft (Probe, Halten, Leiter). Ein Widerruf gehört `Connection`, eine
	 * abgelehnte Nutzlast dem Weg, der sie geschickt hat, eine Rückmeldung dem Handgriff. Es gilt die jüngste Antwort,
	 * gleich von welchem Weg (Zustandsliste §2.1) - mit einer Ausnahme: Eine vorübergehende Störung ist KEINE Antwort und
	 * hebt einen Zustand, den ein Mensch beenden muss, nicht auf. Sonst schickte der nächste Lauf wieder den vollen
	 * Stapel an ein gesperrtes Konto.
	 *
	 * „Seit“ ist das ERSTE Auftreten desselben Zustands mit derselben Ursache (LGP-0225-008); kein weiterer Versuch
	 * verschiebt es.
	 *
	 * @param array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int} $urteil Aus `urteil()`.
	 * @param string                                                                                                                                       $weg    Wer fragte.
	 * @param int|null                                                                                                                                     $jetzt  Unix-Sekunden.
	 * @return bool Ob der Zustand neu ist - ein anderer als zuvor, oder dieselbe Lage mit anderer Ursache.
	 */
	public static function merke( array $urteil, string $weg, ?int $jetzt = null ): bool {
		$nach = self::nach_merke( self::roh(), $urteil, $weg, null === $jetzt ? time() : $jetzt );
		if ( $nach['geaendert'] ) {
			self::schreibe( $nach['roh'] );
		}
		return $nach['neu'];
	}

	/**
	 * Die Zeile, die ein Urteil hinterlässt - rein (`merke()`, `vorschau()`).
	 *
	 * @param array<string, mixed>                                                                                                                         $roh    Die Zeile vorher.
	 * @param array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int} $urteil Das Urteil.
	 * @param string                                                                                                                                       $weg    Wer fragte.
	 * @param int                                                                                                                                          $jetzt  Unix-Sekunden.
	 * @return array{roh: array<string, mixed>, neu: bool, geaendert: bool}
	 */
	private static function nach_merke( array $roh, array $urteil, string $weg, int $jetzt ): array {
		if ( ! in_array( $urteil['art'], self::GEMERKT, true ) ) {
			return array(
				'roh'       => $roh,
				'neu'       => false,
				'geaendert' => false,
			);
		}
		if ( self::Z6A_ERNEUERUNG_OFFEN === $urteil['zustand'] || self::Z6B_ERNEUERUNG_ERSETZT === $urteil['zustand'] ) {
			$alt               = self::erneuerung_aus( $roh );
			$roh['erneuerung'] = array(
				'zustand'     => $urteil['zustand'],
				'versucht_am' => null === $alt ? $jetzt : $alt['versucht_am'],
			);
			return array(
				'roh'       => $roh,
				'neu'       => null === $alt || $alt['zustand'] !== $urteil['zustand'],
				'geaendert' => true,
			);
		}
		$alt = self::stand_aus( $roh );
		if ( self::N3_STOERUNG === $urteil['zustand'] && null !== $alt && self::N3_STOERUNG !== $alt['zustand'] ) {
			$roh['zuletzt']  = $jetzt;
			$roh['probe_am'] = $jetzt;
			return array(
				'roh'       => $roh,
				'neu'       => false,
				'geaendert' => true,
			);
		}
		$gleich          = null !== $alt && $alt['zustand'] === $urteil['zustand'] && $alt['ursache'] === $urteil['ursache'];
		$roh['zustand']  = $urteil['zustand'];
		$roh['code']     = $urteil['code'];
		$roh['ursache']  = $urteil['ursache'];
		$roh['details']  = $urteil['details'];
		$roh['hinweis']  = $urteil['hinweis'];
		$roh['http']     = $urteil['http'];
		$roh['seit']     = $gleich ? $alt['seit'] : $jetzt;
		$roh['zuletzt']  = $jetzt;
		$roh['weg']      = $weg;
		$roh['probe_am'] = $jetzt;
		return array(
			'roh'       => $roh,
			'neu'       => ! $gleich,
			'geaendert' => true,
		);
	}

	/**
	 * Was ein Sender mit der Antwort auf seinen Aufruf tut - das EINE Urteil, festgehalten. Erklärt der Dienst das Token
	 * für wertlos, trennt `Connection`; eine angenommene Antwort hebt auf, was ihre Tür beweisen kann.
	 *
	 * Eine 200 ohne lesbaren Rumpf ist keine Antwort des Dienstes, sondern die eines Vermittlers oder ein abgeschnittener
	 * Rumpf - sie zählt als Störung und beweist nichts.
	 *
	 * @param array<string, mixed> $result        Antwort des Clients (`code`, `body`, gegebenenfalls `netz`).
	 * @param string               $weg           Wer fragte.
	 * @param string               $tuer          Welche Beweiskraft eine 200 dieses Wegs hat (Zustandsliste §1.2).
	 * @param string|null          $konto_zustand Bei der Status-Abfrage: `account_status` der Antwort.
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	public static function antwort( array $result, string $weg, string $tuer = self::TUER_VOLL, ?string $konto_zustand = null ): array {
		$http   = (int) ( $result['code'] ?? 0 );
		$urteil = self::urteil_der_antwort( $result, $weg );
		if ( self::ART_OK === $urteil['art'] ) {
			self::bestaetigt( $tuer, $weg, $konto_zustand );
			// `latest_plugin_version` der Status-Abfrage liest das Plugin nicht: Neue Fassungen meldet WordPress selbst.
			return $urteil;
		}
		if ( self::ART_TOKEN_WEG === $urteil['art'] ) {
			Connection::mark_revoked_by( $result );
			self::protokolliere( $urteil, $weg );
			return $urteil;
		}
		if ( self::Z8_KOPIE === $urteil['zustand'] ) {
			// Der Kontoinhaber hat diese Installation in der App als Kopie gekennzeichnet: Sie hält an, was nach außen
			// wirkt - auch Rechnungsnummern und Käufer-Mails (Gegenlesung 5.8b, Fassung 2, B1).
			\Saldofest\Installation::als_kopie_sperren();
		}
		if ( self::ART_PARKEN === $urteil['art'] ) {
			// Eine abgelehnte Nutzlast hat Signatur, Konto, Tarif und Fassung passiert - sie beweist die Leitung, nur nicht
			// die Nutzlast. Sonst stünde nach einer 503 und tagelangen Ablehnungen einzelner Bestellungen „antwortet
			// nicht“ auf dem Bildschirm (gesehen in `e2e/plugin/assert-leitung.php`, 12.10.2026). Zwei Ausnahmen: Ein
			// systematisches Halten beendet nur eine angenommene Sendung, und eine 413 kommt, bevor die Tore fragen.
			if ( self::nutzlast_beweist( $http, self::stand() ) ) {
				self::bestaetigt( $tuer, $weg, $konto_zustand );
			}
			return $urteil;
		}
		if ( self::merke( $urteil, $weg ) && self::N3_STOERUNG !== $urteil['zustand'] ) {
			// Eine Zeile je Zustand, nicht je Versuch: Die stündliche Probe schriebe sonst 24 gleiche Zeilen am Tag.
			self::protokolliere( $urteil, $weg );
		}
		return $urteil;
	}

	/**
	 * Das Urteil über eine Antwort des Clients: eine 200 ohne lesbaren Rumpf ist keine Antwort des Dienstes, sondern die
	 * eines Vermittlers oder ein abgeschnittener Rumpf - sie zählt als Störung und beweist nichts.
	 *
	 * @param array<string, mixed> $result Antwort des Clients.
	 * @param string               $weg    Wer fragte.
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	public static function urteil_der_antwort( array $result, string $weg ): array {
		$http = (int) ( $result['code'] ?? 0 );
		$body = isset( $result['body'] ) && is_array( $result['body'] ) ? $result['body'] : null;
		$netz = isset( $result['netz'] ) && is_array( $result['netz'] ) ? $result['netz'] : null;
		if ( 200 === $http && null === $body ) {
			return self::urteil(
				0,
				null,
				array(
					'code'    => 'antwort_ohne_rumpf',
					'meldung' => 'HTTP 200 ohne lesbaren Rumpf',
				),
				$weg
			);
		}
		return self::urteil( $http, $body, $netz, $weg );
	}

	/**
	 * Ob eine abgelehnte Nutzlast die Leitung beweist: Sie hat alle Tore passiert - außer als 413, die vor den Toren kommt,
	 * und außer gegen ein systematisches Halten, das nur eine angenommene Sendung beendet.
	 *
	 * @param int                         $http  Status der Ablehnung.
	 * @param array{zustand: string}|null $stand Der Zustand vorher.
	 */
	private static function nutzlast_beweist( int $http, ?array $stand ): bool {
		return 413 !== $http && null !== $stand && self::V3_SYSTEMATISCH !== $stand['zustand'];
	}

	/**
	 * Was Antworten am Zustand ändern würden - ohne zu speichern (G6).
	 *
	 * Der Abgleich-Reiter fragt beim Zeichnen die Status-Abfrage und die Stapelliste. Er zeigt sofort, was sie sagen,
	 * aber er schreibt nichts vor dem Bildschirm (Befund 6-11): Gespeichert wird nach der Ausgabe (`nach_ausgabe()`).
	 * Die Vorschau rechnet dieselben Regeln auf einer Abschrift der Zeile.
	 *
	 * @param array<int, array{0: array<string, mixed>, 1: string, 2: string, 3: string|null}> $antworten Je Antwort: Ergebnis des Clients, Weg, Tür, Kontostand.
	 * @param int|null                                                                         $jetzt     Unix-Sekunden.
	 * @return array{stand: array{zustand: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int, seit: int, zuletzt: int, weg: string, probe_am: int}|null, erneuerung: array{zustand: string, versucht_am: int}|null, getrennt: bool}
	 */
	public static function vorschau( array $antworten, ?int $jetzt = null ): array {
		$jetzt    = null === $jetzt ? time() : $jetzt;
		$roh      = self::roh();
		$getrennt = false;
		foreach ( $antworten as $antwort ) {
			$urteil = self::urteil_der_antwort( $antwort[0], $antwort[1] );
			if ( self::ART_OK === $urteil['art'] || ( self::ART_PARKEN === $urteil['art'] && self::nutzlast_beweist( $urteil['http'], self::stand_aus( $roh ) ) ) ) {
				$roh = self::nach_bestaetigt( $roh, $antwort[2], $antwort[1], $antwort[3], $jetzt )['roh'];
			} elseif ( self::ART_TOKEN_WEG === $urteil['art'] ) {
				$getrennt = true;
			} else {
				$roh = self::nach_merke( $roh, $urteil, $antwort[1], $jetzt )['roh'];
			}
		}
		return array(
			'stand'      => self::stand_aus( $roh ),
			'erneuerung' => self::erneuerung_aus( $roh ),
			'getrennt'   => $getrennt,
		);
	}

	/**
	 * Die Antworten eines Bildschirms festhalten, NACHDEM er ausgeliefert ist (G6; dieselbe Bauart wie
	 * `DailySync::schedule_catchup_after_output()`).
	 *
	 * Diese Schreibung nimmt nichts aus der Anfrage des Benutzers, nur die Antworten des Dienstes, die der Bildschirm
	 * ohnehin geholt hat - deshalb steht sie als begründete Ausnahme in `PackageContractTest`.
	 *
	 * @param array<int, array{0: array<string, mixed>, 1: string, 2: string, 3: string|null}> $antworten Wie bei `vorschau()`.
	 */
	public static function nach_ausgabe( array $antworten ): void {
		if ( array() === $antworten ) {
			return;
		}
		add_action(
			'shutdown',
			static function () use ( $antworten ): void {
				foreach ( $antworten as $antwort ) {
					self::antwort( $antwort[0], $antwort[1], $antwort[2], $antwort[3] );
				}
			},
			90
		);
	}

	/**
	 * Die Probe ohne Rumpf (G5): eine Anfrage an die Tür, die beweisen kann, was den gespeicherten Zustand aufhebt - und
	 * höchstens einmal je `PROBE_ABSTAND_S`.
	 *
	 * Die Fassung prüft nur eine Tür mit Fassungstor (`GET /v1/exports`); die Status-Abfrage ist davon ausgenommen und
	 * bewiese nichts. Alles andere fragt die Status-Abfrage, die auch den Kontostand nennt - und damit das Ende von
	 * Testphase und Abo. Ein systematisches Halten (V3) prüft keine Probe: Ob die Saldofest-App die Sendung wieder
	 * annimmt, zeigt nur die Sendung (`darf_senden()`).
	 *
	 * @param int|null $jetzt Unix-Sekunden.
	 */
	public static function probe( ?int $jetzt = null ): void {
		$jetzt = null === $jetzt ? time() : $jetzt;
		$stand = self::stand();
		if ( null === $stand || ! self::probe_faellig( $jetzt ) || self::V3_SYSTEMATISCH === $stand['zustand'] ) {
			return;
		}
		if ( self::V1_PLUGIN_ALT === $stand['zustand'] || self::V2_APP_ALT === $stand['zustand'] ) {
			self::antwort( Client::get( '/v1/exports' ), 'probe', self::TUER_LESEN );
		} else {
			$result = Client::get( '/v1/plugin/status' );
			$konto  = is_array( $result['body'] ) && is_string( $result['body']['account_status'] ?? null ) ? $result['body']['account_status'] : null;
			self::antwort( $result, 'probe', self::TUER_STATUS, $konto );
		}
		// Hat die Antwort den Zustand nicht aufgehoben, ist die nächste Probe erst in einer Stunde fällig - auch dann, wenn
		// sie ihn nur bestätigt hat, ohne ihn neu zu schreiben (eine 200 der Status-Abfrage gegen eine alte Fassung).
		$roh = self::roh();
		if ( '' !== (string) ( $roh['zustand'] ?? '' ) ) {
			$roh['probe_am'] = $jetzt;
			self::schreibe( $roh );
		}
	}

	/**
	 * Die Protokollzeile eines Zustands - unter dem Code aus Blaupause 6.1/6.4, wo es einen gibt.
	 *
	 * @param array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int} $urteil Das Urteil.
	 * @param string                                                                                                                                       $weg    Wer fragte.
	 */
	private static function protokolliere( array $urteil, string $weg ): void {
		\Saldofest\Log::error(
			self::PROTOKOLL[ $urteil['zustand'] ] ?? self::PROTOKOLL_SONST,
			'The service answer holds the transmission: ' . $urteil['zustand'] . '.',
			array(
				'zustand'      => $urteil['zustand'],
				'weg'          => $weg,
				'http'         => $urteil['http'],
				'code'         => $urteil['code'],
				'ursache'      => $urteil['ursache'],
				'netz_code'    => $urteil['details']['netz_code'] ?? null,
				'netz_meldung' => $urteil['details']['netz_meldung'] ?? null,
			)
		);
	}

	/**
	 * Eine angenommene Antwort: Sie hebt auf, was die Tür beweisen kann (Zustandsliste §1.2).
	 *
	 * @param string      $tuer          `TUER_VOLL`, `TUER_LESEN` oder `TUER_STATUS`.
	 * @param string|null $weg           Wer fragte - ein systematisches Halten hebt nur ein Erfolg derselben Art auf.
	 * @param string|null $konto_zustand Bei der Status-Abfrage: `account_status` der Antwort.
	 * @param int|null    $jetzt         Unix-Sekunden.
	 */
	public static function bestaetigt( string $tuer, ?string $weg = null, ?string $konto_zustand = null, ?int $jetzt = null ): void {
		$vorher = self::roh();
		$nach   = self::nach_bestaetigt( $vorher, $tuer, $weg, $konto_zustand, null === $jetzt ? time() : $jetzt );
		if ( $nach['roh'] !== $vorher ) {
			self::schreibe( $nach['roh'] );
		}
		if ( $nach['frei'] ) {
			// Wer wegen des Zustands eine Stunde wartet, soll es nicht mehr tun (`SyncTriggers::on_leitung_frei()`).
			// Der Name als Wortlaut, wie der Prüfer des Verzeichnisses ihn verlangt; er ist `self::FREI`.
			do_action( 'saldofest_leitung_frei' );
		}
	}

	/**
	 * Die Zeile nach einer angenommenen Antwort - rein (`bestaetigt()`, `vorschau()`).
	 *
	 * @param array<string, mixed> $roh           Die Zeile vorher.
	 * @param string               $tuer          Die Tür.
	 * @param string|null          $weg           Wer fragte.
	 * @param string|null          $konto_zustand `account_status` der Status-Abfrage.
	 * @param int                  $jetzt         Unix-Sekunden.
	 * @return array{roh: array<string, mixed>, frei: bool}
	 */
	private static function nach_bestaetigt( array $roh, string $tuer, ?string $weg, ?string $konto_zustand, int $jetzt ): array {
		$marke = self::erneuerung_aus( $roh );
		if ( null !== $marke && self::Z6A_ERNEUERUNG_OFFEN === $marke['zustand']
			&& ( 'erneuern' === $weg || $jetzt - $marke['versucht_am'] >= self::ERNEUERUNG_BEWEIS_S ) ) {
			// Nach 25 Stunden hätte eine geglückte Erneuerung den alten Schlüssel entwertet - er gilt, also fand sie nicht statt.
			unset( $roh['erneuerung'] );
		}
		$stand = self::stand_aus( $roh );
		$frei  = null !== $stand && self::hebt_auf( $tuer, $stand, $weg, $konto_zustand );
		if ( $frei ) {
			$roh = isset( $roh['erneuerung'] ) ? array( 'erneuerung' => $roh['erneuerung'] ) : array();
		}
		return array(
			'roh'  => $roh,
			'frei' => $frei,
		);
	}

	/**
	 * Ob eine angenommene Antwort dieser Tür den Zustand aufhebt.
	 *
	 * @param string                              $tuer          Die Tür.
	 * @param array{zustand: string, weg: string} $stand         Der gespeicherte Zustand.
	 * @param string|null                         $weg           Wer fragte.
	 * @param string|null                         $konto_zustand `account_status` der Status-Abfrage.
	 */
	private static function hebt_auf( string $tuer, array $stand, ?string $weg, ?string $konto_zustand ): bool {
		$z = $stand['zustand'];
		if ( self::TUER_VOLL === $tuer ) {
			// Ein systematisches Halten (V3) hebt nur ein angenommener Stapel derselben Art auf.
			return self::V3_SYSTEMATISCH !== $z || null === $weg || $weg === $stand['weg'];
		}
		if ( self::TUER_LESEN === $tuer ) {
			return in_array( $z, self::LESEN_HEBT_AUF, true );
		}
		if ( self::TUER_STATUS !== $tuer ) {
			return false;
		}
		if ( in_array( $z, self::STATUS_HEBT_AUF, true ) ) {
			return true;
		}
		// Das Ende von Testphase oder Abo endet, sobald der Dienst kein Ende mehr meldet.
		return ( self::K3_TESTPHASE_ENDE === $z || self::K4_ABO_ENDE === $z )
			&& null !== $konto_zustand && 'canceled' !== $konto_zustand && 'trial_expired' !== $konto_zustand;
	}

	/**
	 * Darf dieser Weg jetzt senden? Nur, wenn die Leitung frei ist oder vorübergehend gestört - die Leiter läuft dann
	 * weiter. In jedem Haltezustand sendet das Plugin keinen Stapel mehr, höchstens eine Probe ohne Rumpf (G5).
	 *
	 * Ein systematisches Halten (V3) gilt dem Weg, der es ausgelöst hat: Lehnt die Saldofest-App jede Prüfsummen-Anfrage
	 * ab, sagt das nichts über Bestellungen. Sein eigener Weg sendet einmal je Stunde den Kopfstapel - das ist seine
	 * Probe, denn ob die Saldofest-App ihn wieder annimmt, zeigt nur die Sendung selbst.
	 *
	 * @param string   $weg   Wer senden will.
	 * @param int|null $jetzt Unix-Sekunden.
	 *
	 * @phpstan-impure
	 */
	public static function darf_senden( string $weg, ?int $jetzt = null ): bool {
		$stand = self::stand();
		if ( null === $stand || self::N3_STOERUNG === $stand['zustand'] ) {
			return true;
		}
		if ( self::V3_SYSTEMATISCH === $stand['zustand'] ) {
			return $weg !== $stand['weg'] || self::probe_faellig( $jetzt );
		}
		return false;
	}

	/**
	 * Ist eine Probe fällig? In einem Haltezustand höchstens einmal je `PROBE_ABSTAND_S`.
	 *
	 * @param int|null $jetzt Unix-Sekunden.
	 *
	 * @phpstan-impure
	 */
	public static function probe_faellig( ?int $jetzt = null ): bool {
		$stand = self::stand();
		if ( null === $stand || self::N3_STOERUNG === $stand['zustand'] ) {
			return false;
		}
		$jetzt = null === $jetzt ? time() : $jetzt;
		return ( $jetzt - $stand['probe_am'] ) >= self::PROBE_ABSTAND_S;
	}

	/**
	 * Die nächste Probe sofort fällig machen - nach einem Update, das genau der Handgriff ist, den „Plugin zu alt“
	 * verlangt (LGP-0422-009). Bis zum 12.10.2026 endete der Zustand erst mit dem nächsten Stufen-Versuch, bis zu sechs
	 * Stunden später.
	 */
	public static function probe_vorziehen(): void {
		$roh = self::roh();
		if ( '' === (string) ( $roh['zustand'] ?? '' ) ) {
			return;
		}
		$roh['probe_am'] = 0;
		self::schreibe( $roh );
	}

	/**
	 * Den Dienstzustand vergessen und die Marke einer Erneuerung behalten - nach einer Trennung, deren Satz die Marke
	 * braucht, und wenn ein Mensch ein Halten der Warteschlange selbst aufhebt („Erneut versuchen“).
	 */
	public static function frei(): void {
		$marke = self::roh()['erneuerung'] ?? null;
		self::schreibe( is_array( $marke ) ? array( 'erneuerung' => $marke ) : array() );
	}

	/**
	 * Dasselbe Urteil als systematisches Halten (V3): wenn die Bremse der Warteschlange erkennt, dass nicht eine einzelne
	 * Nutzlast gemeint ist, sondern jede (Zustandsliste §4.17), oder wenn die Parkliste voll ist (§4.7).
	 *
	 * @param array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int} $urteil Das Urteil über die Ablehnung.
	 * @param string|null                                                                                                                                  $code   Der Code, unter dem das Halten steht.
	 * @return array{zustand: string, art: string, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null, http: int}
	 */
	public static function als_systematisch( array $urteil, ?string $code ): array {
		$urteil['zustand'] = self::V3_SYSTEMATISCH;
		$urteil['art']     = self::ART_HALTEN;
		$urteil['code']    = $code;
		return $urteil;
	}

	/**
	 * Alles vergessen - ein neuer Zugang beginnt eine neue Geschichte (Verbinden, Erneuern, Entfernen).
	 */
	public static function vergiss(): void {
		self::schreibe( array() );
	}

	/**
	 * Die vier Dienstzustände, die bis zum 12.10.2026 in `saldofest_connection` standen, wandern einmal hierher
	 * (Schema 16). Danach kennt die Zugangszeile nur noch „verbunden“ und „getrennt“.
	 *
	 * Gefahrlos mehrfach: Ohne einen der alten Werte tut sie nichts.
	 */
	public static function umwandern(): void {
		$zeile = get_option( 'saldofest_connection', null );
		if ( ! is_array( $zeile ) ) {
			return;
		}
		$umschlag = self::alter_umschlag( $zeile );
		if ( null === $umschlag ) {
			return;
		}
		$seit = (int) ( $zeile['stopped_at'] ?? 0 );
		self::merke( self::urteil( $umschlag['http'], array( 'error' => $umschlag['error'] ), null, '' ), '', $seit > 0 ? $seit : time() );
		$zeile['status']     = Connection::STATUS_CONNECTED;
		$zeile['reason']     = '';
		$zeile['hint']       = '';
		$zeile['cause']      = '';
		$zeile['stopped_at'] = 0;
		update_option( 'saldofest_connection', $zeile, false );
	}

	/**
	 * Die Antwort, die einen der vier alten Zustände hinterlassen hätte - oder null.
	 *
	 * @param array<string, mixed> $zeile Die alte Zugangszeile.
	 * @return array{http: int, error: array<string, mixed>}|null
	 */
	private static function alter_umschlag( array $zeile ): ?array {
		$hinweis = (string) ( $zeile['hint'] ?? '' );
		$mit     = static function ( array $fehler, string $hinweis ): array {
			return '' === $hinweis ? $fehler : array_merge( $fehler, array( 'hint' => $hinweis ) );
		};
		switch ( (string) ( $zeile['status'] ?? '' ) ) {
			case 'signature_rejected':
				$ursache = (string) ( $zeile['cause'] ?? '' );
				return array(
					'http'  => 401,
					'error' => $mit(
						array(
							'code'    => 'invalid_signature',
							'details' => '' === $ursache ? array() : array( 'cause' => $ursache ),
						),
						$hinweis
					),
				);
			case 'plugin_outdated':
				// Der alte Zustand trug die Mindestfassung im Feld `hint`.
				return array(
					'http'  => 426,
					'error' => array(
						'code'    => 'plugin_outdated',
						'details' => 1 === preg_match( '/^\d+\.\d+\.\d+$/', $hinweis ) ? array( 'min_version' => $hinweis ) : array(),
					),
				);
			case 'service_stopped':
				return array(
					'http'  => 403,
					'error' => $mit( array( 'code' => (string) ( $zeile['reason'] ?? '' ) ), $hinweis ),
				);
			case 'service_behind':
				// Und dieser die höchste Vertragsfassung des Dienstes.
				return array(
					'http'  => 409,
					'error' => array(
						'code'    => 'contract_ahead',
						'details' => is_numeric( $hinweis ) ? array( 'vertrag_max' => (int) $hinweis ) : array(),
					),
				);
			default:
				return null;
		}
	}

	/**
	 * Die gespeicherte Zeile.
	 *
	 * @return array<string, mixed>
	 */
	private static function roh(): array {
		$roh = get_option( self::OPTION, array() );
		return is_array( $roh ) ? $roh : array();
	}

	/**
	 * Die Zeile schreiben - leer heißt: Es gibt nichts mehr zu merken.
	 *
	 * Ändert sich dabei, was die Flächen zeigen, verwirft sie die Antworten, die sich der Reiter Abgleich gemerkt hat
	 * (G6): Er urteilt über sie, und eine Antwort von vor dem Wechsel höbe den neuen Zustand mit seinem Besuch wieder
	 * auf oder setzte den alten zurück - gefunden am 12.10.2026 von drei Stationen der Oberflächenprobe.
	 *
	 * @param array<string, mixed> $roh Die Zeile.
	 */
	private static function schreibe( array $roh ): void {
		$vorher = self::bild( self::roh() );
		if ( array() === $roh ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $roh, false );
		}
		if ( self::bild( $roh ) !== $vorher ) {
			Client::flush_render_cache();
		}
	}

	/**
	 * Was die Flächen aus einer Zeile lesen: Zustand, Code, Ursache und die Marke einer Erneuerung.
	 *
	 * @param array<string, mixed> $roh Die Zeile.
	 * @return array<int, mixed>
	 */
	private static function bild( array $roh ): array {
		$marke = $roh['erneuerung'] ?? null;
		return array( $roh['zustand'] ?? null, $roh['code'] ?? null, $roh['ursache'] ?? null, is_array( $marke ) ? ( $marke['zustand'] ?? null ) : null );
	}
}
