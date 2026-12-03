<?php
/**
 * Der Zeitplan meldet seinen Stillstand - für jede geplante Arbeit (Paket 2, Schritt 5.9; Bauplan E9; LGP-6003-011,
 * LGP-0226-026).
 *
 * Bis zum 13.10.2026 fragte nur die Übertragung, ob ihr Ereignis überfällig ist. Rechnungen, die im
 * Bezahlvorgang nicht entstehen konnten, ihre Zustellung, die tägliche Prüfung des Archivs, Belegbilder, Einstellungen und
 * Monatsstände standen still, ohne dass es jemand erfuhr - in einem Shop mit abgeschaltetem WP-Cron und ohne
 * Serverauftrag, einem verbreiteten Zustand. Und der eine Wächter schlug falsch an: Ein ruhiger oder voll
 * zwischengespeicherter Shop hat nachts oft sechs Stunden lang keinen PHP-Aufruf, und der erste Aufruf am Morgen - die
 * Verwaltung - stieß WP-Cron an und zeigte im selben Aufruf „Die Übertragung steht … DISABLE_WP_CRON“.
 *
 * Jetzt urteilt ein Ort über jeden Haken in `Cron::HOOKS`, Einzelereignisse eingeschlossen:
 *
 * - *Verdacht:* ein Ereignis, das seit über sechs Stunden fällig ist. Gemerkt wird genau dieses Ereignis (Haken, Zeit,
 *   Schlüssel der Argumente) - nach der Ausgabe einer Seite, nur beim Wechsel (`beobachten()`).
 * - *Bestätigt:* Dasselbe Ereignis steht 15 Minuten später noch im Cron-Feld. Der Aufruf, der den Verdacht weckte, hat
 *   WP-Cron selbst angestoßen; läuft WP-Cron, ist das Ereignis bis dahin gelaufen und weg. Eine Uhr, die ein Lauf
 *   zurückstellen müsste, gibt es nicht - und damit keinen Wettlauf zwischen Lauf und Verdacht (Gegenlesung 5.9).
 * - *Ursache* nur mit Beleg: `DISABLE_WP_CRON`, oder ein angestoßener Lauf, der nie ankam (`doing_cron` älter als eine
 *   Minute). Sonst sagt der Satz, wo WordPress den Grund nennt, statt einen zu raten.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Verdacht, Urteil und Satz des stehenden Zeitplans.
 */
final class Zeitplan {

	/** Der Verdacht: das früheste überfällige Ereignis, wie es zuerst gesehen wurde. */
	public const OPTION = 'saldofest_zeitplan_verdacht';

	/** Der bestätigte Stillstand, den das Ereignisprotokoll schon kennt (F-P19 einmal je Stillstand). */
	public const OPTION_GEMELDET = 'saldofest_zeitplan_gemeldet';

	/** Wie lange ein überfälliges Ereignis nach dem ersten Blick noch stehen muss, in Sekunden. */
	public const BESTAETIGT_NACH_S = 900;

	/** Ab wann ein angestoßener Lauf, der nie ankam, als Beleg gilt (`WP_CRON_LOCK_TIMEOUT`). */
	public const ANGESTOSSEN_S = 60;

	/**
	 * Der Vermerk eines angestoßenen Laufs, wie er beim Start des Plugins stand - bevor diese Anfrage WP-Cron selbst
	 * anstößt (bei `wp_loaded`, ab WordPress 6.9 beim Herunterfahren) und den Vermerk erneuert (Durchsicht 5.9, Punkt 5).
	 *
	 * @var mixed
	 */
	private static $angestossen_vorher = null;

	public const ABGESCHALTET = 'abgeschaltet';
	public const LOOPBACK     = 'loopback';
	public const UNBEKANNT    = 'unbekannt';

	/**
	 * Was nach der Ausgabe einer unserer Seiten geschieht: den Verdacht merken oder vergessen.
	 */
	public static function register(): void {
		self::$angestossen_vorher = function_exists( 'get_transient' ) ? get_transient( 'doing_cron' ) : false;
		add_action(
			'shutdown',
			static function (): void {
				if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() || ! Plugin::on_our_screen() ) {
					return;
				}
				self::beobachten();
			},
			90
		);
	}

	/**
	 * Alle überfälligen Ereignisse der Saldofest-Haken, das früheste zuerst - rein.
	 *
	 * @param array<int|string, mixed> $cron  Das Cron-Feld (`_get_cron_array()`).
	 * @param int                      $jetzt Unix-Sekunden.
	 * @return array<int, array{hook: string, zeit: int, schluessel: string}>
	 */
	public static function ueberfaellige( array $cron, int $jetzt ): array {
		$aus = array();
		foreach ( $cron as $zeit => $slot ) {
			if ( ! is_array( $slot ) || $jetzt - (int) $zeit <= Cron::OVERDUE_S ) {
				continue;
			}
			foreach ( Cron::HOOKS as $hook ) {
				if ( ! isset( $slot[ $hook ] ) || ! is_array( $slot[ $hook ] ) ) {
					continue;
				}
				foreach ( array_keys( $slot[ $hook ] ) as $schluessel ) {
					$aus[] = array(
						'hook'       => $hook,
						'zeit'       => (int) $zeit,
						'schluessel' => (string) $schluessel,
					);
				}
			}
		}
		usort( $aus, static fn( array $a, array $b ): int => $a['zeit'] <=> $b['zeit'] );
		return $aus;
	}

	/**
	 * Das Urteil - rein: Steht das gemerkte Ereignis noch da, ist es nach 15 Minuten bestätigt; sonst wird das früheste
	 * überfällige Ereignis der neue Verdacht.
	 *
	 * @param array<int|string, mixed>                                              $cron     Das Cron-Feld.
	 * @param array{hook: string, zeit: int, schluessel: string, gesehen: int}|null $verdacht Der gemerkte Verdacht.
	 * @param int                                                                   $jetzt    Unix-Sekunden.
	 * @return array{bestaetigt: bool, verdacht: array{hook: string, zeit: int, schluessel: string, gesehen: int}|null}
	 */
	public static function urteil( array $cron, ?array $verdacht, int $jetzt ): array {
		if ( null !== $verdacht && isset( $cron[ $verdacht['zeit'] ][ $verdacht['hook'] ][ $verdacht['schluessel'] ] ) ) {
			return array(
				'bestaetigt' => $jetzt - $verdacht['gesehen'] >= self::BESTAETIGT_NACH_S,
				'verdacht'   => $verdacht,
			);
		}
		$frueh = self::ueberfaellige( $cron, $jetzt )[0] ?? null;
		return array(
			'bestaetigt' => false,
			'verdacht'   => null === $frueh ? null : $frueh + array( 'gesehen' => $jetzt ),
		);
	}

	/**
	 * Der gemerkte Verdacht, oder null.
	 *
	 * @return array{hook: string, zeit: int, schluessel: string, gesehen: int}|null
	 */
	private static function verdacht(): ?array {
		$roh = get_option( self::OPTION, null );
		if ( ! is_array( $roh ) || ! isset( $roh['hook'], $roh['zeit'], $roh['schluessel'], $roh['gesehen'] ) ) {
			return null;
		}
		return array(
			'hook'       => (string) $roh['hook'],
			'zeit'       => (int) $roh['zeit'],
			'schluessel' => (string) $roh['schluessel'],
			'gesehen'    => (int) $roh['gesehen'],
		);
	}

	/**
	 * Das Cron-Feld, wie WordPress es hält.
	 *
	 * @return array<int|string, mixed>
	 */
	private static function cron(): array {
		$cron = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		return is_array( $cron ) ? $cron : array();
	}

	/**
	 * Den Verdacht merken oder vergessen - nach der Ausgabe, und geschrieben wird nur ein Wechsel. Ein bestätigter
	 * Stillstand bekommt seine eine Zeile im Ereignisprotokoll (F-P19).
	 *
	 * @param int|null $jetzt Unix-Sekunden.
	 */
	public static function beobachten( ?int $jetzt = null ): void {
		$jetzt  = null === $jetzt ? time() : $jetzt;
		$vorher = self::verdacht();
		$urteil = self::urteil( self::cron(), $vorher, $jetzt );
		if ( null === $urteil['verdacht'] ) {
			if ( null !== $vorher ) {
				delete_option( self::OPTION );
			}
			if ( '' !== (string) get_option( self::OPTION_GEMELDET, '' ) ) {
				delete_option( self::OPTION_GEMELDET );
			}
			return;
		}
		if ( $urteil['verdacht'] !== $vorher ) {
			update_option( self::OPTION, $urteil['verdacht'], false );
		}
		$marke = $urteil['verdacht']['hook'] . '@' . $urteil['verdacht']['zeit'];
		if ( $urteil['bestaetigt'] && (string) get_option( self::OPTION_GEMELDET, '' ) !== $marke ) {
			update_option( self::OPTION_GEMELDET, $marke, false );
			Log::error(
				'F-P19',
				'Scheduled work is long overdue and did not run after a page view started WP-Cron; WP-Cron is not running.',
				array(
					'hook'    => $urteil['verdacht']['hook'],
					'faellig' => gmdate( 'c', $urteil['verdacht']['zeit'] ),
					'ursache' => self::ursache( $jetzt ),
				)
			);
		}
	}

	/**
	 * Steht der Zeitplan - bestätigt?
	 *
	 * @param int|null $jetzt Unix-Sekunden.
	 */
	public static function steht( ?int $jetzt = null ): bool {
		return null !== self::lage( $jetzt );
	}

	/**
	 * Die Lage eines bestätigten Stillstands, oder null. Liest nur - geschrieben wird nach der Ausgabe.
	 *
	 * @param int|null $jetzt Unix-Sekunden.
	 * @return array{seit: int, ursache: string, haken: array<int, string>, nebensite: bool}|null
	 */
	public static function lage( ?int $jetzt = null ): ?array {
		$jetzt  = null === $jetzt ? time() : $jetzt;
		$cron   = self::cron();
		$urteil = self::urteil( $cron, self::verdacht(), $jetzt );
		if ( ! $urteil['bestaetigt'] || null === $urteil['verdacht'] ) {
			return null;
		}
		return array(
			'seit'      => $urteil['verdacht']['zeit'],
			'ursache'   => self::ursache( $jetzt ),
			'haken'     => array_values( array_unique( array_column( self::ueberfaellige( $cron, $jetzt ), 'hook' ) ) ),
			'nebensite' => function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'is_main_site' ) && ! is_main_site(),
		);
	}

	/**
	 * Die belegte Ursache: abgeschaltet, ein Anstoß, der nie ankam - oder keine.
	 *
	 * @param int $jetzt Unix-Sekunden.
	 */
	public static function ursache( int $jetzt ): string {
		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return self::ABGESCHALTET;
		}
		$angestossen = null !== self::$angestossen_vorher ? self::$angestossen_vorher : ( function_exists( 'get_transient' ) ? get_transient( 'doing_cron' ) : false );
		if ( is_numeric( $angestossen ) && $jetzt - (float) $angestossen > self::ANGESTOSSEN_S ) {
			return self::LOOPBACK;
		}
		return self::UNBEKANNT;
	}

	/**
	 * Was wartet, als Satzglieder - gezählt nur, was billig zu zählen ist (Gegenlesung 5.9).
	 *
	 * @param array<int, string> $haken Die überfälligen Haken.
	 * @return array<int, string>
	 */
	public static function wartet( array $haken ): array {
		$aus      = array();
		$bestellt = Sync\PushQueue::transfer_progress()['outstanding'];
		if ( $bestellt > 0 ) {
			$aus[] = sprintf(
				/* translators: %s: number of orders */
				_n( '%s Bestellung für Saldofest', '%s Bestellungen für Saldofest', $bestellt, 'saldofest' ),
				Format::count( $bestellt )
			);
		}
		$auszustellen = count( Invoice\RetryQueue::pending_orders() );
		if ( $auszustellen >= 100 ) {
			$aus[] = __( 'mindestens 100 Rechnungen, die noch ausgestellt werden müssen', 'saldofest' );
		} elseif ( $auszustellen > 0 ) {
			$aus[] = sprintf(
				/* translators: %s: number of invoices */
				_n( '%s Rechnung, die noch ausgestellt werden muss', '%s Rechnungen, die noch ausgestellt werden müssen', $auszustellen, 'saldofest' ),
				Format::count( $auszustellen )
			);
		} elseif ( in_array( 'saldofest_invoice_gehalten_frei', $haken, true ) ) {
			$aus[] = __( 'Rechnungen, die noch ausgestellt werden müssen', 'saldofest' );
		}
		$namen = array(
			'saldofest_invoice_delivery_soon'  => __( 'Rechnungen, die noch per E-Mail zugestellt werden müssen', 'saldofest' ),
			'saldofest_invoice_delivery_sweep' => __( 'Rechnungen, die noch per E-Mail zugestellt werden müssen', 'saldofest' ),
			'saldofest_daily_archive_check'    => __( 'die tägliche Prüfung des Rechnungsarchivs', 'saldofest' ),
			'saldofest_image_push_cron'        => __( 'Rechnungsbilder für Saldofest', 'saldofest' ),
			'saldofest_settings_push'          => __( 'Ihre geänderten Einstellungen', 'saldofest' ),
			'saldofest_monatsstand_weiter'     => __( 'Monatsstände für Saldofest', 'saldofest' ),
			'saldofest_monatsstand_nacht'      => __( 'Monatsstände für Saldofest', 'saldofest' ),
			'saldofest_monatsstand_hochladen'  => __( 'Monatsstände für Saldofest', 'saldofest' ),
			'saldofest_daily_sync'             => __( 'der tägliche Abgleich mit Saldofest', 'saldofest' ),
			'saldofest_rueckkanal'             => __( 'die stündliche Meldung an Saldofest', 'saldofest' ),
		);
		foreach ( $haken as $hook ) {
			if ( isset( $namen[ $hook ] ) ) {
				$aus[] = $namen[ $hook ];
			}
		}
		$aus = array_values( array_unique( $aus ) );
		return array() === $aus ? array( __( 'Wartungsarbeiten', 'saldofest' ) ) : $aus;
	}

	/**
	 * Der Satz eines bestätigten Stillstands - mit dem, was wartet, und der belegten Ursache.
	 *
	 * @param array{seit: int, ursache: string, haken: array<int, string>, nebensite: bool} $lage Aus `lage()`.
	 */
	public static function satz( array $lage ): string {
		return sprintf(
			/* translators: 1: since when (date and time), 2: what is waiting, 3: the cause and what to do */
			__( 'Geplante Aufgaben von Saldofest laufen nicht: Der Zeitplan von WordPress (WP-Cron) hat sie seit %1$s nicht mehr gestartet. Es warten %2$s. %3$s Nichts geht verloren – alles läuft danach von selbst weiter.', 'saldofest' ),
			Format::zeitpunkt_de( $lage['seit'] ),
			Format::enumerate( self::wartet( $lage['haken'] ) ),
			self::ursache_satz( $lage )
		);
	}

	/**
	 * Die Zeile neben einem anderen Hauptzustand der Leitung: kurz, mit der Ursache.
	 *
	 * @param array{seit: int, ursache: string, haken: array<int, string>, nebensite: bool} $lage Aus `lage()`.
	 */
	public static function zeile( array $lage ): string {
		return sprintf(
			/* translators: %s: the cause and what to do */
			__( 'Außerdem startet WordPress hier keine geplanten Aufgaben (WP-Cron) – ohne sie läuft auch danach nichts von selbst weiter. %s', 'saldofest' ),
			self::ursache_satz( $lage )
		);
	}

	/**
	 * Was die Ursache ist und was zu tun ist - nur, was belegt ist.
	 *
	 * @param array{ursache: string, nebensite: bool} $lage Die Lage.
	 */
	private static function ursache_satz( array $lage ): string {
		if ( self::ABGESCHALTET === $lage['ursache'] ) {
			return $lage['nebensite']
				? __( 'WP-Cron ist in der wp-config.php abgeschaltet (DISABLE_WP_CRON), und für diese Website startet ihn kein Serverauftrag – oft läuft er nur für die erste Website des Netzwerks. Ihr Hoster richtet ihn für jede Website ein.', 'saldofest' )
				: __( 'WP-Cron ist in der wp-config.php abgeschaltet (DISABLE_WP_CRON), und kein Serverauftrag ist an seine Stelle getreten – bitten Sie Ihren Hoster, einen einzurichten.', 'saldofest' );
		}
		if ( self::LOOPBACK === $lage['ursache'] ) {
			return __( 'WordPress stößt den Zeitplan an, der Aufruf kommt aber nie an – meist sperrt der Server Anfragen der Website an sich selbst. Unter Werkzeuge → Website-Zustand nennt WordPress den Grund; Ihr Hoster kann es beheben.', 'saldofest' );
		}
		return __( 'Den Grund nennt WordPress meist unter Werkzeuge → Website-Zustand; Ihr Hoster kann ihn beheben oder einen Serverauftrag einrichten, der den Zeitplan regelmäßig startet.', 'saldofest' );
	}
}
