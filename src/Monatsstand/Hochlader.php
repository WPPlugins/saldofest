<?php
/**
 * Der Monatsstand geht zum Dienst (Paket 2, Schritt 5.6, Bauplan E4, DECISIONS [767]).
 *
 * Nach jedem fertigen Lauf eines abgeschlossenen Monats - und jede Nacht fuer die Monate, die der Dienst abschliesst -
 * kuendigt das Plugin den Stand an (`POST /v1/monatsstand`), schickt die Teile, die dem Dienst fehlen
 * (`PUT /v1/monatsstand/{upload}/{n}`), und schliesst ab (`POST …/fertig`). Je Schritt mindestens ein Teil, weitere,
 * solange das Schrittbudget reicht. Je Teil haelt der Hochlader die Exportsperre des Monats und prueft vorher, dass es
 * den Lauf noch gibt - `Monatsstand::aufraeumen()` loescht ueberholte Laeufe unter derselben Sperre. Gesendet wird nur
 * verbunden, in der Lage „heimisch“ ([761]) und wenn die Leitung es erlaubt (`Leitung::darf_senden()`).
 *
 * Was der Dienst sagt, haelt der Zustand je Monat fest (`saldofest_monatsstand_hochladen`): `angenommen`, `bekannt`
 * (er hielt genau diesen Stand), `veraltet` (er haelt einen juengeren), `ungueltig` (422 - laut, mit Zeile und Grund)
 * oder `abgelehnt` (eine andere Ablehnung). Keiner der beiden letzten wird im Kreis wiederholt: Ein neuer Versuch kommt
 * mit einem neuen Stand des Monats - oder auf Anforderung des Dienstes (Schritt 5.7).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\ExportsRepo;
use Saldofest\Export\OrderSnapshots;
use Saldofest\Log;
use Saldofest\Sync\Client;
use Saldofest\Sync\Connection;
use Saldofest\Sync\Leitung;

/**
 * Ankuendigen, Teile, Abschliessen.
 */
final class Hochlader {

	/** Ein Monat wird hochgeladen (Argument: der Monat). */
	public const HOOK = 'saldofest_monatsstand_hochladen';

	/** Der Zustand je Monat. */
	public const OPTION = 'saldofest_monatsstand_hochladen';

	/** Die Monate, die der Dienst angefordert hat (Schritt 5.7): Monat => Grund und Zeitpunkt der Anforderung. */
	public const ANGEFORDERT = 'saldofest_monatsstand_angefordert';

	/** Was nichts mehr zu tun hat, solange der Stand derselbe ist. */
	public const ERLEDIGT = array( 'angenommen', 'bekannt', 'veraltet', 'ungueltig', 'abgelehnt' );

	/**
	 * So weit zurueck laedt das Plugin von selbst: die drei abgeschlossenen Monate vor dem laufenden - die Monate, die der
	 * Dienst abschliesst (dasselbe Fenster wie die Rechnungsbilder, [765]). Weitere fordert ab Schritt 5.7 der Dienst an.
	 */
	public const RUECKBLICK_MONATE = 3;

	/** So viele Monate behaelt der Zustand. */
	private const ZUSTAND_HOECHSTENS = 24;

	/**
	 * So oft schickt der Hochlader nach oder kuendigt neu an, ohne dass der Dienst den Stand annimmt - danach ist es
	 * laut und einmal, nicht im Kreis (Bauplan E4).
	 */
	private const RUNDEN_HOECHSTENS = 3;

	/**
	 * So viele Teile hoechstens je Schritt; liegen mehr an, folgt der naechste Schritt nach einer Minute. Der Dienst nimmt
	 * je Shop 60 signierte Anfragen in der Minute an - ein grosser Monat soll die Bestellungen daneben nicht ausbremsen.
	 */
	private const TEILE_JE_SCHRITT = 20;

	/**
	 * Den Haken anmelden.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'schritt' ) );
	}

	/**
	 * Ein Ereignis fuer den Monat planen - wenn es keins gibt.
	 *
	 * @param string $period JJJJ-MM.
	 * @param int    $in     Sekunden bis dahin.
	 */
	public static function einplanen( string $period, int $in = 0 ): void {
		if ( false !== wp_next_scheduled( self::HOOK, array( $period ) ) ) {
			return;
		}
		wp_schedule_single_event( time() + max( 0, $in ), self::HOOK, array( $period ) );
	}

	/**
	 * Ein Lauf ist fertig (`Antrieb::weiter()`): Gehoert sein Monat zu denen, die der Dienst abschliesst, geht er hinaus.
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function nach_lauf( string $period ): void {
		if ( self::darf() && self::zustaendig( $period ) ) {
			self::einplanen( $period );
		}
	}

	/**
	 * Die Nacht (`Antrieb::nacht()`): jeder Monat des Fensters, dessen Stand der Dienst noch nicht hat.
	 */
	public static function nachts(): void {
		if ( ! self::darf() ) {
			return;
		}
		foreach ( self::monate() as $period ) {
			self::einplanen( $period );
		}
	}

	/**
	 * Die abgeschlossenen Monate des Fensters, aeltester zuerst.
	 *
	 * @param \DateTimeImmutable|null $jetzt Zeitpunkt (Proben).
	 * @return array<int, string>
	 */
	public static function monate( ?\DateTimeImmutable $jetzt = null ): array {
		$berlin = new \DateTimeZone( OrderSnapshots::BUCHUNGSZEITZONE );
		$monat  = ( null === $jetzt ? new \DateTimeImmutable( 'now', $berlin ) : $jetzt->setTimezone( $berlin ) )->modify( 'first day of this month' );
		$aus    = array();
		for ( $i = self::RUECKBLICK_MONATE; $i >= 1; $i-- ) {
			$aus[] = $monat->modify( "-{$i} months" )->format( 'Y-m' );
		}
		return $aus;
	}

	/**
	 * Darf jetzt gesendet werden? Verbunden, heimisch, und die Leitung erlaubt es.
	 */
	public static function darf(): bool {
		return Connection::connected()
			&& \Saldofest\Installation::HEIMISCH === \Saldofest\Installation::lage()
			&& Leitung::darf_senden( 'monatsstand' );
	}

	/**
	 * Ein Schritt: ankuendigen, wenn noetig; Teile, solange das Budget reicht; abschliessen, wenn alle da sind.
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function schritt( string $period ): void {
		if ( ! self::darf() || ! self::zustaendig( $period ) ) {
			return;
		}
		self::hochladen( $period );
	}

	/**
	 * Laedt der Hochlader diesen Monat? Die drei abgeschlossenen vor dem laufenden - und jeder, den der Dienst angefordert
	 * hat (Schritt 5.7, `Sync\Rueckkanal`).
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function zustaendig( string $period ): bool {
		return in_array( $period, self::monate(), true ) || isset( self::angefordert()[ $period ] );
	}

	/**
	 * Die Monate, die der Dienst angefordert hat.
	 *
	 * @return array<string, array{grund: string, am: int|null}>
	 */
	public static function angefordert(): array {
		$alle = get_option( self::ANGEFORDERT, array() );
		$aus  = array();
		foreach ( is_array( $alle ) ? $alle : array() as $period => $roh ) {
			if ( is_array( $roh ) && 1 === preg_match( '/^\d{4}-\d{2}$/', (string) $period ) ) {
				$aus[ (string) $period ] = array(
					'grund' => (string) ( $roh['grund'] ?? '' ),
					'am'    => isset( $roh['am'] ) ? (int) $roh['am'] : null,
				);
			}
		}
		return $aus;
	}

	/**
	 * Der Dienst braucht diesen Monat (`fehlt`, `veraltet`, `angefordert`): festhalten und ein Ereignis planen. Ein Monat,
	 * dessen Stand abgelehnt oder ungueltig war, bleibt laut und wird nicht im Kreis geschickt - ausser jemand hat ihn in
	 * der App neu angefordert. Ein erledigter Stand wird noch einmal angekuendigt: Haelt der Dienst ihn, sagt er
	 * `bekannt`. Bei `angefordert` beginnt ein neuer Lauf, wenn der geltende aelter ist als die Anforderung.
	 *
	 * @param string   $period JJJJ-MM.
	 * @param string   $grund  `fehlt`, `veraltet` oder `angefordert`.
	 * @param int|null $am     Wann angefordert (Unix-Sekunden) - nur bei `angefordert`.
	 */
	public static function anfordern( string $period, string $grund, ?int $am ): void {
		$alle            = self::angefordert();
		$alle[ $period ] = array(
			'grund' => $grund,
			'am'    => $am,
		);
		update_option( self::ANGEFORDERT, $alle, false );
		$zustand = self::zustand( $period );
		if ( in_array( $zustand['zustand'], array( 'ungueltig', 'abgelehnt' ), true ) && 'angefordert' !== $grund ) {
			return;
		}
		if ( 'angefordert' === $grund && null !== $am ) {
			$neuester = Lauf::neuester( $period );
			if ( null === $neuester || (int) strtotime( (string) $neuester['t0'] . ' UTC' ) < $am ) {
				Lauf::beginnen( $period );
			}
		}
		if ( '' !== $zustand['zustand'] && 'laeuft' !== $zustand['zustand'] ) {
			$alle_zustaende = self::alle();
			unset( $alle_zustaende[ $period ] );
			update_option( self::OPTION, $alle_zustaende, false );
		}
		self::einplanen( $period );
	}

	/**
	 * Der Dienst braucht den Monat nicht mehr - er hat ihn, oder er fragt nicht mehr.
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function nicht_mehr_angefordert( string $period ): void {
		$alle = self::angefordert();
		if ( isset( $alle[ $period ] ) ) {
			unset( $alle[ $period ] );
			update_option( self::ANGEFORDERT, $alle, false );
		}
	}

	/**
	 * Der Schritt hinter dem Fenster - fuer jeden Monat, den `schritt()` zulaesst: die drei abgeschlossenen vor dem
	 * laufenden und jeden, den der Dienst angefordert hat. Die Messung des Pruefstands (`e2e/plugin/probe/`) faehrt den
	 * Januar mit 10 000 Bestellungen ueber diesen Weg.
	 *
	 * @param string $period JJJJ-MM.
	 */
	private static function hochladen( string $period ): void {
		try {
			$stand = Monatsstand::fertig( $period, true );
		} catch ( \Throwable $fehler ) {
			Log::warn( 'monatsstand_hochladen', get_class( $fehler ) . ': ' . $fehler->getMessage(), array( 'period' => $period ) );
			return;
		}
		if ( null === $stand ) {
			// Er rechnet noch; ist er fertig, plant `Antrieb::weiter()` das Hochladen.
			Antrieb::einplanen( $period );
			return;
		}
		$lauf_id = (string) $stand['lauf_id'];
		if ( 'X' === (string) $stand['lauf']['phase'] && null === Lauf::fehler( $lauf_id ) ) {
			return; // Der Monat aenderte sich schneller, als er gerechnet wurde - kein Stand, den es zu senden gaebe.
		}
		try {
			$draht   = Draht::stand( $lauf_id );
			$zustand = self::zustand( $period );
			if ( (string) $draht['sha256'] !== $zustand['sha256'] ) {
				$zustand = self::neu( $draht );
			} elseif ( in_array( $zustand['zustand'], self::ERLEDIGT, true ) ) {
				return;
			}
			$weiter = self::weiter( $period, $lauf_id, $draht, $zustand );
		} catch ( \Throwable $fehler ) {
			// Wie der Antrieb: nicht neu planen - ein Fehler, der jede Minute wiederkehrt, waere Laerm. Die naechste Nacht
			// versucht es wieder, mit dem Lauf, der dann gilt. Und WP-Cron faehrt die Ereignisse nach diesem weiter.
			Log::warn( 'monatsstand_hochladen', get_class( $fehler ) . ': ' . $fehler->getMessage(), array( 'period' => $period ) );
			return;
		}
		self::merken( $period, $weiter['zustand'] );
		if ( null !== $weiter['wieder_in'] ) {
			self::einplanen( $period, $weiter['wieder_in'] );
		}
	}

	/**
	 * Was eine Antwort fuer das Hochladen heisst - bevor die Leitung sie deutet. Die Codes dieses Wegs sagen etwas ueber
	 * das Hochladen, nicht ueber die Leitung: ein ungueltiger Stand, fehlende Teile, ein abgelaufenes Hochladen. Rein.
	 *
	 * @param int                  $http    Status.
	 * @param string|null          $code    Code der Ablehnung.
	 * @param array<string, mixed> $details `error.details` der Antwort.
	 * @return array{tun: string, teile?: array<int, int>, in?: int, grund?: array<string, int|string>}|null
	 */
	public static function eigene_antwort( int $http, ?string $code, array $details ): ?array {
		if ( 422 === $http && 'monatsstand_ungueltig' === $code ) {
			return array(
				'tun'   => 'ungueltig',
				'grund' => array(
					'code'   => $code,
					'zeile'  => (int) ( $details['zeile'] ?? 0 ),
					'grund'  => (string) ( $details['grund'] ?? '' ),
					'detail' => (string) ( $details['detail'] ?? '' ),
				),
			);
		}
		if ( 409 === $http && 'teile_fehlen' === $code ) {
			$fehlen = array_values(
				array_filter(
					array_map( 'intval', explode( ',', (string) ( $details['fehlen'] ?? '' ) ) ),
					static fn( int $n ): bool => $n >= 0
				)
			);
			return array(
				'tun'   => 'fehlende',
				'teile' => $fehlen,
			);
		}
		if ( 429 === $http && 'rate_limited' === $code ) {
			// Die Mengenbremse des Dienstes: abwarten, was er nennt - ohne die Leitung in eine Stoerung zu setzen, die die
			// Bestellungen daneben anhielte.
			return array(
				'tun' => 'spaeter',
				'in'  => max( MINUTE_IN_SECONDS, (int) ( $details['warte_s'] ?? 0 ) ),
			);
		}
		if ( 409 === $http && 'upload_laeuft' === $code ) {
			return array(
				'tun' => 'spaeter',
				'in'  => MINUTE_IN_SECONDS,
			);
		}
		if ( 422 === $http && 'monat_offen' === $code ) {
			// Die Uhren von Shop und Dienst stehen um Mitternacht verschieden - in einer Stunde ist der Monat zu.
			return array(
				'tun' => 'spaeter',
				'in'  => HOUR_IN_SECONDS,
			);
		}
		if ( ( 409 === $http && 'upload_geschlossen' === $code ) || ( 404 === $http && 'not_found' === $code ) ) {
			return array(
				'tun'   => 'neu_ankuendigen',
				'grund' => array( 'code' => $code ),
			);
		}
		if ( 409 === $http && 'upload_widerspruch' === $code ) {
			return array(
				'tun'   => 'abgelehnt',
				'grund' => array( 'code' => $code ),
			);
		}
		return null;
	}

	/**
	 * Der Zustand eines Monats.
	 *
	 * @param string $period JJJJ-MM.
	 * @return array{sha256: string, stand: string, upload: string|null, gesendet: array<int, int>, zustand: string, seit: int, grund: array<string, int|string>|null, runden: int}
	 */
	public static function zustand( string $period ): array {
		$alle = get_option( self::OPTION, array() );
		$roh  = is_array( $alle ) && is_array( $alle[ $period ] ?? null ) ? $alle[ $period ] : array();
		return array(
			'sha256'   => (string) ( $roh['sha256'] ?? '' ),
			'stand'    => (string) ( $roh['stand'] ?? '' ),
			'upload'   => isset( $roh['upload'] ) ? (string) $roh['upload'] : null,
			'gesendet' => array_values( array_map( 'intval', (array) ( $roh['gesendet'] ?? array() ) ) ),
			'zustand'  => (string) ( $roh['zustand'] ?? '' ),
			'seit'     => (int) ( $roh['seit'] ?? 0 ),
			'grund'    => is_array( $roh['grund'] ?? null ) ? $roh['grund'] : null,
			'runden'   => (int) ( $roh['runden'] ?? 0 ),
		);
	}

	/**
	 * Alle Zustaende - fuer den Hinweis und die Diagnosedatei.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function alle(): array {
		$alle = get_option( self::OPTION, array() );
		return is_array( $alle ) ? $alle : array();
	}

	/**
	 * Ein Stand, der dem Dienst noch nicht gemeldet ist.
	 *
	 * @param array<string, mixed> $draht Der Durchgang (`Draht::stand()`).
	 * @return array{sha256: string, stand: string, upload: string|null, gesendet: array<int, int>, zustand: string, seit: int, grund: array<string, int|string>|null, runden: int}
	 */
	private static function neu( array $draht ): array {
		return array(
			'sha256'   => (string) $draht['sha256'],
			'stand'    => (string) $draht['stand_digest'],
			'upload'   => null,
			'gesendet' => array(),
			'zustand'  => 'laeuft',
			'seit'     => time(),
			'grund'    => null,
			'runden'   => 0,
		);
	}

	/**
	 * Ankuendigen, Teile, Abschliessen - so weit, wie dieser Schritt kommt.
	 *
	 * @param string                                                                                                                                                               $period  JJJJ-MM.
	 * @param string                                                                                                                                                               $lauf_id Der Lauf.
	 * @param array<string, mixed>                                                                                                                                                 $draht   Der Durchgang.
	 * @param array{sha256: string, stand: string, upload: string|null, gesendet: array<int, int>, zustand: string, seit: int, grund: array<string, int|string>|null, runden: int} $zustand Zustand.
	 * @return array{zustand: array<string, mixed>, wieder_in: int|null}
	 */
	private static function weiter( string $period, string $lauf_id, array $draht, array $zustand ): array {
		if ( null === $zustand['upload'] ) {
			$antwort = self::deute( Client::send( 'POST', '/v1/monatsstand', self::ankuendigung( $period, $draht ) ) );
			if ( 'neu_ankuendigen' === $antwort['tun'] ) {
				// Auf die Ankuendigung selbst heisst das: Diesen Weg gibt es dort nicht. Gleich noch einmal waere ein Kreis.
				$antwort['tun'] = 'abgelehnt';
			}
			if ( 'ok' !== $antwort['tun'] ) {
				return self::ohne_erfolg( $period, $zustand, $antwort );
			}
			$gelesen = self::ankuendigung_gelesen( (array) ( $antwort['body'] ?? array() ) );
			if ( 'bekannt' === $gelesen['ergebnis'] || 'veraltet' === $gelesen['ergebnis'] ) {
				return self::ende( $period, $zustand, $gelesen['ergebnis'] );
			}
			if ( 'hochladen' !== $gelesen['ergebnis'] ) {
				return self::ohne_erfolg(
					$period,
					$zustand,
					array(
						'tun'   => 'abgelehnt',
						'grund' => array( 'code' => 'keine_kennung' ),
					)
				);
			}
			$zustand['upload']   = $gelesen['upload'];
			$zustand['gesendet'] = $gelesen['vorhanden'];
		}
		$teile     = count( (array) $draht['teile'] );
		$laengster = 0.0;
		$gesendet  = 0;
		for ( $n = 0; $n < $teile; $n++ ) {
			if ( in_array( $n, $zustand['gesendet'], true ) ) {
				continue;
			}
			if ( $gesendet >= self::TEILE_JE_SCHRITT ) {
				return array(
					'zustand'   => $zustand,
					'wieder_in' => MINUTE_IN_SECONDS,
				);
			}
			if ( $gesendet > 0 && ! Schrittbudget::jetzt_noch_einer( $laengster ) ) {
				return array(
					'zustand'   => $zustand,
					'wieder_in' => 0,
				);
			}
			$beginn = microtime( true );
			$bytes  = self::teil_unter_sperre( $period, $lauf_id, $n );
			if ( null === $bytes ) {
				// Die Sperre ist besetzt, oder der Lauf wurde eben ersetzt: Der naechste Schritt sieht, was jetzt gilt.
				return array(
					'zustand'   => $zustand,
					'wieder_in' => MINUTE_IN_SECONDS,
				);
			}
			$antwort = self::deute( Client::put_bytes( '/v1/monatsstand/' . rawurlencode( (string) $zustand['upload'] ) . '/' . $n, $bytes ) );
			if ( 'ok' !== $antwort['tun'] ) {
				return self::ohne_erfolg( $period, $zustand, $antwort );
			}
			$zustand['gesendet'][] = $n;
			++$gesendet;
			$laengster = max( $laengster, microtime( true ) - $beginn );
		}
		$antwort = self::deute( Client::send( 'POST', '/v1/monatsstand/' . rawurlencode( (string) $zustand['upload'] ) . '/fertig', array() ) );
		if ( 'ok' !== $antwort['tun'] ) {
			return self::ohne_erfolg( $period, $zustand, $antwort );
		}
		$ergebnis = self::fertig_gelesen( (array) ( $antwort['body'] ?? array() ) );
		if ( null === $ergebnis ) {
			return self::ohne_erfolg(
				$period,
				$zustand,
				array(
					'tun'   => 'abgelehnt',
					'grund' => array( 'code' => 'antwort_ohne_annahme' ),
				)
			);
		}
		return self::ende( $period, $zustand, $ergebnis );
	}

	/**
	 * Was die Ankuendigung sagt (Route 36, `fixtures/sync/response-cases.json`): `bekannt`, `veraltet` - oder
	 * `hochladen` mit der Kennung und den Teilen, die der Dienst schon hat. Ohne Kennung ist es `ohne_kennung`: keine
	 * Antwort, mit der sich weiterarbeiten liesse. Rein.
	 *
	 * @param array<string, mixed> $body Rumpf der Antwort.
	 * @return array{ergebnis: string, upload: string, vorhanden: array<int, int>}
	 */
	public static function ankuendigung_gelesen( array $body ): array {
		$aus = array(
			'ergebnis'  => 'ohne_kennung',
			'upload'    => '',
			'vorhanden' => array(),
		);
		if ( true === ( $body['bekannt'] ?? false ) ) {
			$aus['ergebnis'] = 'bekannt';
			return $aus;
		}
		if ( true === ( $body['veraltet'] ?? false ) ) {
			$aus['ergebnis'] = 'veraltet';
			return $aus;
		}
		$upload = $body['upload'] ?? null;
		if ( ! is_string( $upload ) || '' === $upload ) {
			return $aus;
		}
		$vorhanden = array();
		foreach ( (array) ( $body['vorhanden'] ?? array() ) as $n ) {
			if ( is_int( $n ) && $n >= 0 ) {
				$vorhanden[] = $n;
			}
		}
		return array(
			'ergebnis'  => 'hochladen',
			'upload'    => $upload,
			'vorhanden' => $vorhanden,
		);
	}

	/**
	 * Was `fertig` sagt (Route 38): `bekannt` (der Dienst hielt genau diesen Stand schon), `angenommen` (er gilt jetzt)
	 * oder `veraltet` (angenommen, aber ein juengerer gilt) - oder null, wenn die Antwort keine Annahme ist. Rein.
	 *
	 * @param array<string, mixed> $body Rumpf der Antwort.
	 */
	public static function fertig_gelesen( array $body ): ?string {
		if ( true !== ( $body['angenommen'] ?? null ) ) {
			return null;
		}
		if ( true === ( $body['bekannt'] ?? false ) ) {
			return 'bekannt';
		}
		return true === ( $body['geltend'] ?? false ) ? 'angenommen' : 'veraltet';
	}

	/**
	 * Ein Teil, gebaut unter der Exportsperre des Monats - oder null, wenn die Sperre besetzt ist oder der Lauf fort.
	 *
	 * @param string $period  JJJJ-MM.
	 * @param string $lauf_id Der Lauf.
	 * @param int    $n       Nummer des Teils.
	 */
	private static function teil_unter_sperre( string $period, string $lauf_id, int $n ): ?string {
		if ( ! ExportsRepo::lock( $period ) ) {
			return null;
		}
		try {
			if ( null === Lauf::finden( $lauf_id ) ) {
				return null;
			}
			return Draht::teil( $lauf_id, $n );
		} finally {
			ExportsRepo::unlock( $period );
		}
	}

	/**
	 * Die Ankuendigung: was der Stand sein will.
	 *
	 * @param string               $period JJJJ-MM.
	 * @param array<string, mixed> $draht  Der Durchgang.
	 * @return array<string, mixed>
	 */
	private static function ankuendigung( string $period, array $draht ): array {
		$lauf = json_decode( (string) $draht['lauf'], true );
		return array(
			'monat'           => $period,
			'stand_digest'    => (string) $draht['stand_digest'],
			'buchungs_digest' => (string) $draht['buchungs_digest'],
			'bytes'           => (int) $draht['bytes'],
			'sha256'          => (string) $draht['sha256'],
			'teile'           => count( (array) $draht['teile'] ),
			't0'              => (string) ( $lauf['t0'] ?? '' ),
			'rechenfassung'   => (int) ( $lauf['rechenfassung'] ?? Monatsstand::RECHENFASSUNG ),
		);
	}

	/**
	 * Eine Antwort deuten: erst die Codes dieses Wegs, dann die Leitung.
	 *
	 * @param array<string, mixed> $result Antwort des Clients.
	 * @return array{tun: string, body?: array<string, mixed>, teile?: array<int, int>, in?: int, grund?: array<string, int|string>}
	 */
	private static function deute( array $result ): array {
		$fehler  = is_array( $result['body'] ?? null ) && is_array( $result['body']['error'] ?? null ) ? $result['body']['error'] : array();
		$details = is_array( $fehler['details'] ?? null ) ? $fehler['details'] : array();
		$eigen   = self::eigene_antwort( (int) ( $result['code'] ?? 0 ), Client::error_code( $result ), $details );
		if ( null !== $eigen ) {
			return $eigen;
		}
		$urteil = Leitung::antwort( $result, 'monatsstand' );
		switch ( $urteil['art'] ) {
			case Leitung::ART_OK:
				return array(
					'tun'  => 'ok',
					'body' => is_array( $result['body'] ?? null ) ? $result['body'] : array(),
				);
			case Leitung::ART_LEITER:
				return array(
					'tun' => 'spaeter',
					'in'  => 15 * MINUTE_IN_SECONDS,
				);
			case Leitung::ART_PARKEN:
				return array(
					'tun'   => 'abgelehnt',
					'grund' => array(
						'code' => (string) ( $urteil['code'] ?? '' ),
						'http' => (int) $urteil['http'],
					),
				);
			default:
				// Token fort, ein Haltezustand, lokal nicht gefragt: Die Leitung hat es festgehalten; die naechste Nacht
				// - oder das Ende des Haltezustands - fragt wieder.
				return array( 'tun' => 'halten' );
		}
	}

	/**
	 * Ohne Erfolg - was als Naechstes geschieht.
	 *
	 * @param string               $period  JJJJ-MM.
	 * @param array<string, mixed> $zustand Zustand.
	 * @param array<string, mixed> $antwort Gedeutete Antwort.
	 * @return array{zustand: array<string, mixed>, wieder_in: int|null}
	 */
	private static function ohne_erfolg( string $period, array $zustand, array $antwort ): array {
		switch ( $antwort['tun'] ) {
			case 'fehlende':
			case 'neu_ankuendigen':
				$zustand['runden'] = (int) ( $zustand['runden'] ?? 0 ) + 1;
				if ( $zustand['runden'] > self::RUNDEN_HOECHSTENS ) {
					// Nachgeschickt oder neu angekuendigt, und der Dienst nimmt ihn trotzdem nicht an: Ein weiterer Kreis
					// aendert daran nichts.
					return self::ohne_erfolg(
						$period,
						$zustand,
						array(
							'tun'   => 'abgelehnt',
							'grund' => array( 'code' => 'kein_fortschritt' ) + (array) ( $antwort['grund'] ?? array() ),
						)
					);
				}
				if ( 'fehlende' === $antwort['tun'] ) {
					$zustand['gesendet'] = array_values( array_diff( (array) $zustand['gesendet'], (array) $antwort['teile'] ) );
				} else {
					$zustand['upload']   = null;
					$zustand['gesendet'] = array();
				}
				return array(
					'zustand'   => $zustand,
					'wieder_in' => 0,
				);
			case 'spaeter':
				return array(
					'zustand'   => $zustand,
					'wieder_in' => (int) $antwort['in'],
				);
			case 'ungueltig':
			case 'abgelehnt':
				$zustand['grund'] = (array) ( $antwort['grund'] ?? array() );
				Log::error(
					'monatsstand_abgelehnt',
					'The service refused the month state: ' . (string) wp_json_encode( $zustand['grund'] ),
					array( 'period' => $period )
				);
				return self::ende( $period, $zustand, (string) $antwort['tun'] );
			default:
				return array(
					'zustand'   => $zustand,
					'wieder_in' => null,
				);
		}
	}

	/**
	 * Erledigt, mit diesem Ergebnis.
	 *
	 * @param string               $period   JJJJ-MM.
	 * @param array<string, mixed> $zustand  Zustand.
	 * @param string               $ergebnis Einer aus `ERLEDIGT`.
	 * @return array{zustand: array<string, mixed>, wieder_in: null}
	 */
	private static function ende( string $period, array $zustand, string $ergebnis ): array {
		$zustand['zustand'] = $ergebnis;
		$zustand['seit']    = time();
		if ( 'angenommen' === $ergebnis || 'bekannt' === $ergebnis ) {
			Log::info( 'monatsstand_angenommen', 'The service holds this month state.', array( 'period' => $period ) );
		}
		if ( 'ungueltig' !== $ergebnis && 'abgelehnt' !== $ergebnis ) {
			self::nicht_mehr_angefordert( $period );
		}
		return array(
			'zustand'   => $zustand,
			'wieder_in' => null,
		);
	}

	/**
	 * Den Zustand eines Monats festhalten - die juengsten `ZUSTAND_HOECHSTENS` Monate bleiben.
	 *
	 * @param string               $period  JJJJ-MM.
	 * @param array<string, mixed> $zustand Zustand.
	 */
	private static function merken( string $period, array $zustand ): void {
		$alle            = self::alle();
		$alle[ $period ] = $zustand;
		krsort( $alle );
		update_option( self::OPTION, array_slice( $alle, 0, self::ZUSTAND_HOECHSTENS, true ), false );
	}

	/**
	 * The notice on the Saldofest screens: the month states the Saldofest app
	 * did not accept, each with the reason as a sentence.
	 *
	 * One box for all months, one paragraph each. WordPress lifts every
	 * `.notice` to the top of the page; a box per month put up to
	 * `ZUSTAND_HOECHSTENS` red boxes above the tabs.
	 */
	public static function hinweis(): void {
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			return;
		}
		$saetze = array();
		foreach ( self::alle() as $period => $zustand ) {
			if ( ! is_array( $zustand ) || ! in_array( (string) ( $zustand['zustand'] ?? '' ), array( 'ungueltig', 'abgelehnt' ), true ) ) {
				continue;
			}
			$grund    = is_array( $zustand['grund'] ?? null ) ? $zustand['grund'] : array();
			$saetze[] = sprintf(
				/* translators: 1: month and year, 2: the reason as a sentence part, e.g. "weil die Übertragung zu groß war" */
				__( 'Die Saldofest-App hat den Monatsstand für %1$s nicht angenommen, %2$s. Saldofest versucht es wieder, sobald sich der Monat ändert. Bleibt es dabei, schicken Sie uns die Diagnosedatei aus „Hilfe & Diagnose“.', 'saldofest' ),
				\Saldofest\Format::month_label( (string) $period ),
				self::grund_satz( $grund )
			);
		}
		if ( array() === $saetze ) {
			return;
		}
		echo '<div class="notice notice-error" lang="de" data-sf-weg="abgleich">';
		foreach ( $saetze as $satz ) {
			echo '<p>' . esc_html( $satz ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * The reason of a rejection as the second half of a sentence - no raw
	 * code in front of the merchant. A format error names the line of the
	 * transmission; a code without a sentence of its own is named only as an
	 * id for support.
	 *
	 * @param array<string, int|string> $grund Stored reason: `code`, and for a format error `zeile` and `grund`.
	 */
	public static function grund_satz( array $grund ): string {
		$code  = (string) ( $grund['code'] ?? '' );
		$art   = (string) ( $grund['grund'] ?? '' );
		$zeile = (int) ( $grund['zeile'] ?? 0 );
		if ( 'monatsstand_ungueltig' === $code ) {
			$satz = in_array( $art, array( 'stand_zu_gross', 'zeile_zu_lang' ), true )
				? __( 'weil die Übertragung zu groß war', 'saldofest' )
				: ( in_array( $art, array( 'summen', 'zeilenzahl', 'stand_digest', 'buchungs_digest' ), true )
					? __( 'weil die Prüfsummen der Übertragung nicht zu ihrem Inhalt passten', 'saldofest' )
					: __( 'weil die Übertragung nicht dem vereinbarten Format entsprach', 'saldofest' ) );
			if ( $zeile > 0 ) {
				$satz .= ' ' . sprintf(
					/* translators: 1: line number of the transmission, 2: technical id for support */
					__( '(in Zeile %1$s der Übertragung; Kennung für den Support: %2$s)', 'saldofest' ),
					\Saldofest\Format::count( $zeile ),
					'' !== $art ? $art : $code
				);
			}
			return $satz;
		}
		if ( 'upload_widerspruch' === $code ) {
			return __( 'weil dieser Shop dieselbe Datei zweimal mit verschiedenen Angaben angekündigt hat', 'saldofest' );
		}
		if ( 'kein_fortschritt' === $code ) {
			return __( 'weil die Übertragung mehrmals ohne Fortschritt abgebrochen ist', 'saldofest' );
		}
		return sprintf(
			/* translators: %s: technical id for support */
			__( 'aus einem technischen Grund (Kennung für den Support: %s)', 'saldofest' ),
			'' !== $code ? $code : '–'
		);
	}
}
