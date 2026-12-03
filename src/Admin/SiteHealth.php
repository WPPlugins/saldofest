<?php
/**
 * Saldofest in „Werkzeuge → Website-Zustand“ (Paket 7, LGP-0426-007).
 *
 * WordPress bietet seit 5.2 zwei Stellen für Plugins: eigene Prüfungen (`site_status_tests`) und einen eigenen Abschnitt
 * im Bericht (`debug_information`), den Administratoren mit einem Klick kopieren und an Hoster oder Support schicken.
 * Saldofest nutzte keine davon. Was es vom Server braucht - PHP-Erweiterungen, einen laufenden WP-Cron, ein
 * beschreibbares Ablage- und Zwischenspeicher-Verzeichnis -, prüfte es verstreut oder gar nicht, und der Hoster, der eine
 * Serverfrage klärt, sah es an seinem Ort nicht. Jetzt stehen die Voraussetzungen dort, je eine Prüfung mit dem Satz,
 * was vom Hoster zu verlangen ist, und der Bericht nennt dieselben Zustände wie die Diagnosedatei - aus denselben
 * Funktionen, ohne Personendaten.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Cron;
use Saldofest\Export\Storage;
use Saldofest\Install;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Prüfungen und Berichtsabschnitt für „Website-Zustand“.
 */
final class SiteHealth {

	/** Ab wie vielen Sekunden Verspätung ein Zeitplan als stehend gilt - WP-Cron läuft mit jedem Seitenaufruf. */
	public const CRON_VERSPAETET_S = 3600;

	/**
	 * Die Haken anhängen.
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'tests' ) );
		add_filter( 'debug_information', array( self::class, 'debug_information' ) );
	}

	/**
	 * Je Voraussetzung eine direkte Prüfung.
	 *
	 * @param array<string, mixed> $tests Die Prüfungen, die WordPress schon kennt.
	 * @return array<string, mixed>
	 */
	public static function tests( $tests ): array {
		$tests           = is_array( $tests ) ? $tests : array();
		$tests['direct'] = isset( $tests['direct'] ) && is_array( $tests['direct'] ) ? $tests['direct'] : array();
		foreach ( Install::REQUIRED_EXTENSIONS as $erweiterung ) {
			/* translators: %s: name of a PHP extension, e.g. mbstring */
			$titel = sprintf( __( 'Saldofest: PHP-Erweiterung %s', 'saldofest' ), $erweiterung );
			$tests['direct'][ 'saldofest_erweiterung_' . $erweiterung ] = array(
				'label' => Typografie::text( $titel ),
				'test'  => static fn(): array => self::erweiterung( $erweiterung ),
			);
		}
		$tests['direct']['saldofest_cron']     = array(
			'label' => Typografie::text( __( 'Saldofest: Zeitpläne (WP-Cron)', 'saldofest' ) ),
			'test'  => array( self::class, 'cron' ),
		);
		$tests['direct']['saldofest_ablage']   = array(
			'label' => Typografie::text( __( 'Saldofest: Ablage der Rechnungen und Exporte', 'saldofest' ) ),
			'test'  => array( self::class, 'ablage' ),
		);
		$tests['direct']['saldofest_zwischen'] = array(
			'label' => Typografie::text( __( 'Saldofest: Zwischenspeicher', 'saldofest' ) ),
			'test'  => array( self::class, 'zwischenspeicher' ),
		);
		return $tests;
	}

	/**
	 * Eine Erweiterung: da oder nicht - und was ohne sie stehen bleibt.
	 *
	 * @param string $erweiterung Name der Erweiterung.
	 * @return array<string, mixed>
	 */
	public static function erweiterung( string $erweiterung ): array {
		$da = extension_loaded( $erweiterung );
		if ( $da ) {
			return self::ergebnis(
				'saldofest_erweiterung_' . $erweiterung,
				'good',
				/* translators: %s: name of a PHP extension */
				sprintf( __( 'Die PHP-Erweiterung %s ist da.', 'saldofest' ), $erweiterung ),
				''
			);
		}
		$export = Install::EXPORT_EXTENSION === $erweiterung;
		return self::ergebnis(
			'saldofest_erweiterung_' . $erweiterung,
			$export ? 'critical' : 'recommended',
			/* translators: %s: name of a PHP extension */
			sprintf( __( 'Die PHP-Erweiterung %s fehlt', 'saldofest' ), $erweiterung ),
			Install::fehlende_erweiterungen_satz( array( $erweiterung ) )
		);
	}

	/**
	 * WP-Cron: Laufen die Zeitpläne von Saldofest?
	 *
	 * @return array<string, mixed>
	 */
	public static function cron(): array {
		$verspaetet = self::verspaetete_zeitplaene( time() );
		$aus        = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		if ( array() === $verspaetet ) {
			return self::ergebnis( 'saldofest_cron', 'good', __( 'Die Zeitpläne von Saldofest laufen.', 'saldofest' ), '' );
		}
		// Singular and plural through _n(), counts through Format::count().
		$anzahl  = count( $verspaetet );
		$stunden = (int) ( self::CRON_VERSPAETET_S / 3600 );
		$dauer   = sprintf(
			/* translators: %s: number of hours */
			_n( '%s Stunde', '%s Stunden', $stunden, 'saldofest' ),
			\Saldofest\Format::count( $stunden )
		);
		$satz = sprintf(
			/* translators: 1: number of overdue schedules, 2: duration like "1 Stunde" */
			_n(
				'%1$s Zeitplan von Saldofest ist seit über %2$s fällig und lief nicht. Ohne die Zeitpläne gehen keine Rechnungen per Mail hinaus, der tägliche Abgleich und die Archivprüfung bleiben aus.',
				'%1$s Zeitpläne von Saldofest sind seit über %2$s fällig und liefen nicht. Ohne sie gehen keine Rechnungen per Mail hinaus, der tägliche Abgleich und die Archivprüfung bleiben aus.',
				$anzahl,
				'saldofest'
			),
			\Saldofest\Format::count( $anzahl ),
			$dauer
		);
		$satz .= ' ' . ( $aus
			? __( 'In wp-config.php steht DISABLE_WP_CRON – dann braucht der Server einen eigenen Zeitplan (Cronjob), der wp-cron.php regelmäßig aufruft. Bitten Sie Ihren Hoster, ihn alle 5 Minuten einzurichten.', 'saldofest' )
			: __( 'Meist sperrt der Hoster die Aufrufe, mit denen WordPress seine Zeitpläne anstößt. Bitten Sie ihn, einen Cronjob einzurichten, der wp-cron.php alle 5 Minuten aufruft.', 'saldofest' ) );
		return self::ergebnis( 'saldofest_cron', 'recommended', __( 'Zeitpläne von Saldofest laufen nicht', 'saldofest' ), $satz );
	}

	/**
	 * Lässt sich in die Ablage schreiben?
	 *
	 * @return array<string, mixed>
	 */
	public static function ablage(): array {
		if ( self::ablage_beschreibbar() ) {
			return self::ergebnis( 'saldofest_ablage', 'good', __( 'Saldofest kann Rechnungen und Exporte ablegen.', 'saldofest' ), '' );
		}
		return self::ergebnis(
			'saldofest_ablage',
			'critical',
			__( 'Saldofest kann keine Rechnungen und Exporte ablegen', 'saldofest' ),
			__( 'Das Verzeichnis, in dem Saldofest Rechnungen und Buchungsstapel aufbewahrt, ist nicht beschreibbar. Bitten Sie Ihren Hoster, dem Webserver Schreibrechte für den Upload-Ordner von WordPress zu geben.', 'saldofest' )
		);
	}

	/**
	 * Gibt es einen Zwischenspeicher für E-Rechnung und Pakete?
	 *
	 * @return array<string, mixed>
	 */
	public static function zwischenspeicher(): array {
		$stand = Storage::cache_state();
		if ( true === $stand['ok'] ) {
			return self::ergebnis( 'saldofest_zwischen', 'good', __( 'Saldofest hat einen Zwischenspeicher.', 'saldofest' ), '' );
		}
		return self::ergebnis(
			'saldofest_zwischen',
			'recommended',
			__( 'Saldofest findet keinen beschreibbaren Zwischenspeicher', 'saldofest' ),
			sprintf(
				/* translators: %s: technical reason, e.g. open_basedir */
				__( 'Ohne ihn entstehen keine E-Rechnungen und keine Belegbilder-Pakete (Grund für den Hoster: %s). Bitten Sie Ihren Hoster, das temporäre Verzeichnis von PHP freizugeben oder beschreibbar zu machen.', 'saldofest' ),
				(string) $stand['reason']
			)
		);
	}

	/**
	 * Der Abschnitt „Saldofest“ im Bericht - dieselben Zustände wie die Diagnosedatei, ohne Personendaten.
	 *
	 * @param array<string, mixed> $info Die Abschnitte, die WordPress schon kennt.
	 * @return array<string, mixed>
	 */
	public static function debug_information( $info ): array {
		$info              = is_array( $info ) ? $info : array();
		$fehlend           = Install::missing_extensions();
		$cache             = Storage::cache_state();
		$spaet             = self::verspaetete_zeitplaene( time() );
		$ohne_inn          = Install::ohne_innodb();
		$info['saldofest'] = array(
			'label'  => 'Saldofest',
			'fields' => array(
				'version'       => array(
					'label' => __( 'Fassung', 'saldofest' ),
					'value' => defined( 'SALDOFEST_VERSION' ) ? (string) SALDOFEST_VERSION : '',
				),
				'erweiterungen' => array(
					'label' => __( 'Fehlende PHP-Erweiterungen', 'saldofest' ),
					'value' => array() === $fehlend ? __( 'keine', 'saldofest' ) : implode( ', ', $fehlend ),
				),
				'cron'          => array(
					'label' => __( 'Verspätete Zeitpläne', 'saldofest' ),
					'value' => array() === $spaet ? __( 'keine', 'saldofest' ) : implode( ', ', $spaet ),
				),
				'wp_cron_aus'   => array(
					'label' => 'DISABLE_WP_CRON',
					'value' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? __( 'ja', 'saldofest' ) : __( 'nein', 'saldofest' ),
				),
				'ablage'        => array(
					'label' => __( 'Ablage beschreibbar', 'saldofest' ),
					'value' => self::ablage_beschreibbar() ? __( 'ja', 'saldofest' ) : __( 'nein', 'saldofest' ),
				),
				'zwischen'      => array(
					'label' => __( 'Zwischenspeicher', 'saldofest' ),
					'value' => true === $cache['ok'] ? __( 'ja', 'saldofest' ) : (string) $cache['reason'],
				),
				'innodb'        => array(
					'label' => __( 'Tabellen ohne InnoDB', 'saldofest' ),
					'value' => array() === $ohne_inn ? __( 'keine', 'saldofest' ) : implode( ', ', $ohne_inn ),
				),
			),
		);
		return $info;
	}

	/**
	 * Die Zeitpläne von Saldofest, die länger als `CRON_VERSPAETET_S` überfällig sind.
	 *
	 * @param int $jetzt Unix-Sekunden.
	 * @return array<int, string>
	 */
	public static function verspaetete_zeitplaene( int $jetzt ): array {
		$spaet = array();
		foreach ( Cron::HOOKS as $haken ) {
			$naechster = wp_next_scheduled( $haken );
			if ( false !== $naechster && (int) $naechster < $jetzt - self::CRON_VERSPAETET_S ) {
				$spaet[] = $haken;
			}
		}
		return $spaet;
	}

	/**
	 * Wie die Diagnosedatei: Lässt sich der Stamm der Ablage (oder der Ordner darüber) beschreiben?
	 */
	private static function ablage_beschreibbar(): bool {
		$stamm = (string) Storage::root();
		$da    = '' !== $stamm && is_dir( $stamm ) ? $stamm : dirname( $stamm );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- a yes/no for the site health report; WP_Filesystem would need credentials.
		return '' !== $stamm && is_dir( $da ) && is_writable( $da );
	}

	/**
	 * Ein Ergebnis in der Form, die „Website-Zustand“ erwartet.
	 *
	 * @param string $test        Kennung der Prüfung.
	 * @param string $status      good|recommended|critical.
	 * @param string $label       Überschrift.
	 * @param string $beschreibung Was zu tun ist (leer: nichts).
	 * @return array<string, mixed>
	 */
	private static function ergebnis( string $test, string $status, string $label, string $beschreibung ): array {
		return array(
			'label'       => Typografie::text( $label ),
			'status'      => $status,
			'badge'       => array(
				'label' => 'Saldofest',
				'color' => 'good' === $status ? 'green' : ( 'critical' === $status ? 'red' : 'orange' ),
			),
			'description' => '' === $beschreibung ? '' : '<p>' . esc_html( Typografie::text( $beschreibung ) ) . '</p>',
			'actions'     => '',
			'test'        => $test,
		);
	}
}
