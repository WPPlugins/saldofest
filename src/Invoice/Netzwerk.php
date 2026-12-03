<?php
/**
 * Eine Website im Netzwerk wird geloescht - ihre Rechnungen bleiben (Paket 4, LGP-5154-006).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\Storage;
use Saldofest\Log;
use Saldofest\Monatsstand\Tabellen;

/**
 * Im Netzwerk (Multisite) loescht „Website loeschen“ das Upload-Verzeichnis der Website - und mit ihm die Rechnungen
 * und Buchungsstapel, die Saldofest dort ablegt. Rechnungen sind zehn Jahre aufzubewahren (§ 147 AO, § 14b UStG). Die
 * vier Tabellen blieben verwaist stehen, kein Wort davon, und keine spaetere Deinstallation erreichte sie.
 *
 * - Vor dem Loeschen zieht der Ordner der Website (`uploads/sites/N/saldofest`) unter den Ordner der Hauptwebsite
 *   (`saldofest/geloeschte-websites/website-N-<Zeit>`). Liegt die Ablage ausserhalb der Uploads (eigener Stamm), beruehrt
 *   WordPress sie nicht, und es gibt nichts zu tun.
 * - Die Tabellen der Rechnungen, des Zaehlers und der Laeufe bleiben - sie sind dieselben Aufzeichnungen. Die
 *   Arbeitsdaten (Protokoll, Monatsstand) gehen mit der Website.
 * - Die Netzwerkverwaltung nennt den neuen Ort, 30 Tage lang, auf Uebersicht, Websites und Plugins des Netzwerks -
 *   bis ein Verwalter des Netzwerks ihn mit „Verstanden, ausblenden“ wegnimmt (Richtlinie 11 des Verzeichnisses).
 */
final class Netzwerk {

	/** Netzwerk-Option: Kennung der Website => wohin ihre Ablage zog und wann. */
	public const GESICHERT = 'saldofest_geloeschte_websites';

	/** So lange nennt die Netzwerkverwaltung den neuen Ort. */
	private const HINWEIS_TAGE = 30;

	/** Haengt sich an das Loeschen einer Website. */
	public static function register(): void {
		if ( ! is_multisite() ) {
			return;
		}
		add_action( 'wp_uninitialize_site', array( self::class, 'vor_dem_loeschen' ), 5 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'tabellen' ), 10, 2 );
		// Only the network dashboard, its sites and its plugins (Guideline 11), and dismissible: the notice does not
		// resolve itself - it says where the records went and that they are kept for ten years.
		\Saldofest\Plugin::netzwerk_notice( array( self::class, 'hinweis' ) );
		\Saldofest\Admin\Guard::post( 'saldofest_netzwerk_gelesen', array( self::class, 'gelesen' ), 'hilfe' );
	}

	/**
	 * „Verstanden, ausblenden“: every sentence shown so far is marked as read, network-wide. A site deleted later brings
	 * its own sentence.
	 */
	public static function gelesen(): void {
		check_admin_referer( 'saldofest_netzwerk_gelesen' );
		if ( ! current_user_can( 'manage_network' ) ) {
			\Saldofest\Admin\Guard::deny();
			return;
		}
		$liste = get_site_option( self::GESICHERT, array() );
		if ( is_array( $liste ) ) {
			foreach ( $liste as $id => $eintrag ) {
				if ( is_array( $eintrag ) && ! isset( $eintrag['gelesen'] ) ) {
					$liste[ $id ]['gelesen'] = time();
				}
			}
			update_site_option( self::GESICHERT, $liste );
		}
		wp_safe_redirect( network_admin_url() );
		exit;
	}

	/**
	 * Die Ablage der Website in Sicherheit, bevor WordPress ihr Upload-Verzeichnis leert.
	 *
	 * @param mixed $site Die Website (`WP_Site`).
	 */
	public static function vor_dem_loeschen( $site ): void {
		if ( ! $site instanceof \WP_Site ) {
			return;
		}
		$id = (int) $site->blog_id;
		// Paket 4 (Durchsicht, [836]): `Storage::dir()` wirft, wenn die Hauptwebsite keinen beschreibbaren Ordner hat. Der
		// Wurf liess die Anfrage in der fremden Website stehen und brach das Loeschen ab - jetzt kehrt sie zurueck, das
		// Protokoll sagt es, und WordPress loescht weiter.
		try {
			list( $ablage, $hochladen ) = self::in_website( $id, static fn(): array => array( Storage::root(), wp_upload_dir( null, false ) ) );
			$basis                      = is_array( $hochladen ) ? (string) ( $hochladen['basedir'] ?? '' ) : '';
			if ( null === $ablage || ! self::im_upload( $ablage, $basis ) || ! is_dir( $ablage ) ) {
				return;
			}
			$ziel = self::in_website( (int) get_main_site_id(), static fn(): string => Storage::dir( 'geloeschte-websites' ) . '/website-' . $id . '-' . gmdate( 'Ymd-His' ) );
		} catch ( \Throwable $fehler ) {
			Log::error(
				'site_deleted_archive_kept_failed',
				'The invoice files of a deleted site could not be moved; WordPress deletes them with the site.',
				array(
					'site'  => $id,
					'error' => $fehler->getMessage(),
				)
			);
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- ein Verzeichnis im selben Upload-Baum, atomar.
		if ( ! rename( $ablage, $ziel ) ) {
			Log::error( 'site_deleted_archive_kept_failed', 'The invoice files of a deleted site could not be moved; WordPress deletes them with the site.', array( 'site' => $id ) );
			return;
		}
		$liste        = get_site_option( self::GESICHERT, array() );
		$liste        = is_array( $liste ) ? $liste : array();
		$liste[ $id ] = array(
			'ziel' => $ziel,
			'am'   => time(),
		);
		update_site_option( self::GESICHERT, $liste );
		Log::warn( 'site_deleted_archive_moved', 'The invoice files of a deleted site were moved to the main site.', array( 'site' => $id ) );
	}

	/**
	 * Eine Arbeit im Zusammenhang einer Website - und danach zurueck, auch wenn sie wirft (Paket 4, Durchsicht).
	 *
	 * @template T
	 * @param int           $id     Die Website.
	 * @param callable(): T $arbeit Was dort geschieht.
	 * @return T
	 */
	public static function in_website( int $id, callable $arbeit ) {
		switch_to_blog( $id );
		try {
			return $arbeit();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Rein: liegt die Ablage im Upload-Verzeichnis der Website?
	 *
	 * @param string $ablage Ablage der Website.
	 * @param string $basis  Upload-Verzeichnis der Website.
	 */
	public static function im_upload( string $ablage, string $basis ): bool {
		$ablage = rtrim( str_replace( '\\', '/', $ablage ), '/' );
		$basis  = rtrim( str_replace( '\\', '/', $basis ), '/' );
		return '' !== $basis && ( $ablage === $basis || str_starts_with( $ablage, $basis . '/' ) );
	}

	/**
	 * Welche Saldofest-Tabellen mit der Website gehen: nur die Arbeitsdaten.
	 *
	 * @param mixed $tables  Die Tabellen, die WordPress loescht.
	 * @param mixed $site_id Die Website.
	 * @return array<int|string, string>
	 */
	public static function tabellen( $tables, $site_id = 0 ): array {
		global $wpdb;
		$tables = is_array( $tables ) ? $tables : array();
		$prefix = $wpdb->get_blog_prefix( (int) $site_id );
		foreach ( array( 'saldofest_log', Tabellen::LAUF, Tabellen::TEIL, Tabellen::ZEILE, Tabellen::AENDERUNG ) as $name ) {
			$tables[ $name ] = $prefix . $name;
		}
		return $tables;
	}

	/**
	 * Die Netzwerkverwaltung nennt, wohin die Rechnungen einer geloeschten Website zogen.
	 *
	 * One box for all sites, one paragraph each: WordPress lifts every `.notice` to the top of the page, and deleting
	 * several sites used to put one box per site there. The door (`Plugin::netzwerk_notice()`) binds the output with
	 * `Typografie::drucken()` and shows it only on the network screens that concern it.
	 */
	public static function hinweis(): void {
		if ( ! current_user_can( 'manage_network' ) ) {
			return;
		}
		$liste  = get_site_option( self::GESICHERT, array() );
		$saetze = array();
		foreach ( is_array( $liste ) ? $liste : array() as $id => $eintrag ) {
			if ( ! is_array( $eintrag ) || isset( $eintrag['gelesen'] ) || time() - (int) ( $eintrag['am'] ?? 0 ) > self::HINWEIS_TAGE * DAY_IN_SECONDS ) {
				continue;
			}
			$saetze[] = sprintf(
				/* translators: 1: site id, 2: folder */
				__( 'Saldofest: Die Rechnungen und Buchungsstapel der gelöschten Website %1$d liegen jetzt im Ordner %2$s der Haupt-Website, ihre Rechnungsliste weiter in der Datenbank. Bewahren Sie beides zehn Jahre auf (§ 147 AO, § 14b UStG) und nehmen Sie den Ordner in Ihre Sicherung auf.', 'saldofest' ),
				(int) $id,
				(string) ( $eintrag['ziel'] ?? '' )
			);
		}
		if ( array() === $saetze ) {
			return;
		}
		echo '<div class="notice notice-warning" lang="de">';
		foreach ( $saetze as $satz ) {
			echo '<p>' . esc_html( $satz ) . '</p>';
		}
		$weg = wp_nonce_url( add_query_arg( array( 'action' => 'saldofest_netzwerk_gelesen' ), admin_url( 'admin-post.php' ) ), 'saldofest_netzwerk_gelesen' );
		echo '<p><a href="' . esc_url( $weg ) . '">' . esc_html__( 'Verstanden, ausblenden', 'saldofest' ) . '</a></p>';
		echo '</div>';
	}
}
