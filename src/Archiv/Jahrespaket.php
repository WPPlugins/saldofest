<?php
/**
 * Das Jahrespaket fuer die Kanzlei: ein Download je Jahr (Paket 3, LGP-0423-011).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Archiv;

defined( 'ABSPATH' ) || exit;

use Saldofest\Admin\Guard;
use Saldofest\Download;
use Saldofest\Export\Companion;
use Saldofest\Export\CompanionSheet;
use Saldofest\Export\Dateinamen;
use Saldofest\Export\ExportsRepo;
use Saldofest\Export\Storage;
use Saldofest\Plugin;
use Saldofest\Settings;

/**
 * Ein ZIP mit dem gueltigen Lauf jedes Monats eines Jahres und einer Uebersicht dazu.
 *
 * WARUM ES DIESE KLASSE GIBT. Im Januar bittet die Kanzlei um „alles fuer 2026“ - fuer die Abstimmung der
 * Jahreserklaerung mit den zwoelf Voranmeldungen, fuer den Abschluss und die Ablage. Im Plugin gab es dafuer keinen
 * Handgriff: unter „Frühere Exporte“ je Monat und Lauf „CSV“ und „Begleitblatt“ einzeln, 24 bis 36 Dateien, dazu die
 * ueberholten Laeufe, die nur die Tabelle als solche kennzeichnete. Jetzt laedt ein Klick je Jahr:
 *
 *  - je Monat im Ordner `JJJJ-MM/` den gueltigen Lauf - Buchungsstapel und Begleitblatt, unter dem Namen, den sie beim
 *    Export bekamen;
 *  - unter `ersetzt/` die frueheren Laeufe, mit `ERSETZT_` vor dem Namen, damit DATEV sie nicht als Stapel anbietet
 *    (dieselbe Regel wie das Jahresarchiv des Dienstes, `saas/lib/close/jahresarchiv.ts`);
 *  - die Jahresuebersicht als PDF und CSV (`Jahresuebersicht`) und eine Liesmich-Datei.
 *
 * Belegbilder-Pakete liegen nicht darin: Sie gehoeren je Monat zu DATEV Belegtransfer, sind bis zu 465 MB gross und
 * bleiben unter „Frühere Exporte“ herunterladbar. Hat die Saldofest-App einen Monat mit einem hoeheren Lauf
 * abgeschlossen, gilt deren Lauf; die Uebersicht sagt es, und die Laeufe des Plugins stehen unter `ersetzt/`.
 */
final class Jahrespaket {

	/** Was vor dem Namen eines ersetzten Laufs steht - wie im Jahresarchiv des Dienstes. */
	public const ERSETZT = 'ERSETZT_';

	/** So viele Laeufe traegt ein Jahrespaket hoechstens - zwoelf Monate mit je vierzig Laeufen. */
	private const HOECHSTENS = 480;

	/**
	 * Den Download anmelden.
	 */
	public static function register(): void {
		Guard::post( 'saldofest_jahrespaket', array( self::class, 'handle' ), 'export' );
	}

	/**
	 * Die Adresse des Downloads fuer ein Jahr, mit Einmal-Token.
	 *
	 * @param string $jahr JJJJ.
	 */
	public static function url( string $jahr ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_jahrespaket&jahr=' . rawurlencode( $jahr ) ), 'saldofest_jahrespaket' );
	}

	/**
	 * Rechte und Token pruefen, das Paket bauen und ausliefern.
	 *
	 * @throws \RuntimeException Wenn die Ablage nicht beschreibbar ist (Guard faengt es).
	 */
	public static function handle(): void {
		check_admin_referer( 'saldofest_jahrespaket' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'download' );
		}
		$jahr = isset( $_GET['jahr'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['jahr'] ) ) : '';
		if ( 1 !== preg_match( '/^\d{4}$/', $jahr ) || ! isset( ExportsRepo::jahre()[ $jahr ] ) ) {
			\Saldofest\Fehlerseite::satz( __( 'Für dieses Jahr gibt es keinen Buchungsstapel. Die Jahre mit Läufen stehen im Bereich „Export“ unter „Frühere Exporte“.', 'saldofest' ), '', 404 );
		}
		if ( ! class_exists( '\ZipArchive' ) ) {
			\Saldofest\Fehlerseite::satz( __( 'Das Jahrespaket lässt sich auf diesem Server nicht packen: Die PHP-Erweiterung zip fehlt. Bitten Sie Ihren Hoster, sie einzuschalten – bis dahin laden Sie die Dateien unter „Frühere Exporte“ einzeln.', 'saldofest' ), '', 500 );
		}
		$laeufe = ExportsRepo::im_zeitraum( $jahr, self::HOECHSTENS + 1 );
		if ( count( $laeufe ) > self::HOECHSTENS ) {
			\Saldofest\Fehlerseite::satz( __( 'Für dieses Jahr liegen zu viele Läufe für ein einziges Paket vor. Laden Sie die gültigen Läufe unter „Frühere Exporte“ je Monat.', 'saldofest' ), '', 422 );
		}
		$inhalt = self::inhalt( $jahr, $laeufe );
		$ziel   = Storage::wartename( Storage::dir( 'exports' ) . '/' . self::name( $jahr ) );
		try {
			self::packen( $ziel, $inhalt );
			Download::begin_stream( 'application/zip', self::name( $jahr ), (int) filesize( $ziel ) );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming the package this request just built inside the archive.
			readfile( $ziel );
		} finally {
			if ( file_exists( $ziel ) ) {
				wp_delete_file( $ziel );
			}
		}
		exit;
	}

	/**
	 * Was in das Paket eines Jahres gehoert: je Monat der gueltige Lauf mit seinen Summen, die ersetzten, und die Dateien.
	 *
	 * @param string                           $jahr   JJJJ.
	 * @param array<int, array<string, mixed>> $laeufe Alle Laeufe des Jahres (`ExportsRepo::im_zeitraum()`), neueste zuerst.
	 * @return array<string, mixed>
	 */
	public static function inhalt( string $jahr, array $laeufe ): array {
		$settings = Settings::all();
		$je_monat = array();
		foreach ( array_reverse( $laeufe ) as $lauf ) {
			$je_monat[ (string) $lauf['period'] ][] = $lauf;
		}
		ksort( $je_monat );
		$waisen = array();
		foreach ( Waisen::finden() as $waise ) {
			if ( 'stapel' === $waise['art'] ) {
				$waisen[ $waise['period'] ][] = $waise['run_number'];
			}
		}
		$monate  = array();
		$dateien = array();
		foreach ( $je_monat as $period => $runs ) {
			usort( $runs, static fn( array $a, array $b ): int => (int) $a['run_number'] <=> (int) $b['run_number'] );
			$dienst   = \Saldofest\Sync\Rueckkanal::dienst( (string) $period );
			$monat    = self::monat( (string) $period, $runs, $dienst, $waisen[ $period ] ?? array() );
			$dateien  = array_merge( $dateien, self::dateien_des_monats( (string) $period, $runs, null !== $monat['app_lauf'] ) );
			$monate[] = $monat;
		}
		$kontennamen = array();
		foreach ( CompanionSheet::account_rows( $settings, 'plugin' ) as $zeile ) {
			if ( ! isset( $kontennamen[ $zeile['account'] ] ) ) {
				$kontennamen[ $zeile['account'] ] = $zeile['label'];
			}
		}
		return array(
			'jahr'        => $jahr,
			'shop'        => \Saldofest\Format::seitentitel(),
			'nummern'     => Companion::numbers_label(
				array(
					'settings'     => $settings,
					'placeholders' => null === ( $settings['consultant_number'] ?? null ) || null === ( $settings['client_number'] ?? null ),
				)
			),
			'erstellt'    => \Saldofest\Format::zeitpunkt_de( time() ),
			'fassung'     => (string) ExportsRepo::fassung(),
			'kontennamen' => $kontennamen,
			'monate'      => $monate,
			'dateien'     => $dateien,
		);
	}

	/**
	 * Ein Monat der Uebersicht: der gueltige Lauf und seine Summen, aus dem Stapel gelesen.
	 *
	 * @param string                           $period JJJJ-MM.
	 * @param array<int, array<string, mixed>> $runs   Die Laeufe des Monats, aufsteigend.
	 * @param array<string, mixed>|null        $dienst `Rueckkanal::dienst()`.
	 * @param array<int, int>                  $waisen Laufnummern von Stapeln dieses Monats, die nur noch als Datei da sind.
	 * @return array<string, mixed>
	 */
	private static function monat( string $period, array $runs, ?array $dienst, array $waisen ): array {
		$lauf       = (array) end( $runs );
		$lokal      = (int) $lauf['run_number'];
		$app        = (int) ( $dienst['hoechster_lauf'] ?? 0 );
		$app_gilt   = $app > $lokal;
		$pfad       = Storage::open( (string) ( $lauf['file_path'] ?? '' ) );
		$summen     = null === $pfad ? null : Jahresuebersicht::summen( Jahresuebersicht::zeilen( $pfad ) );
		$ersetzt    = array_map( static fn( array $r ): int => (int) $r['run_number'], $app_gilt ? $runs : array_slice( $runs, 0, -1 ) );
		[ $j, $m ]  = explode( '-', $period );
		$zugestellt = $app_gilt && is_array( $dienst['zugestellt'] ?? null ) && $app === (int) $dienst['zugestellt']['lauf']
			? \Saldofest\Format::datetime_de( substr( str_replace( 'T', ' ', (string) $dienst['zugestellt']['am'] ), 0, 19 ) )
			: '';
		$hinweise   = Jahresuebersicht::hinweise(
			$app_gilt ? $app : null,
			$zugestellt,
			! $app_gilt && null === $pfad ? $lokal : null,
			array_values( array_filter( $waisen, static fn( int $n ): bool => $n > max( $lokal, $app ) ) )
		);
		return array(
			'period'   => $period,
			'gilt'     => $app_gilt ? $app : $lokal,
			'app_lauf' => $app_gilt ? $app : null,
			'erstellt' => $app_gilt ? '' : \Saldofest\Format::datetime_de( (string) $lauf['created_at'] ),
			'fassung'  => $app_gilt ? '' : (string) ( $lauf['plugin_version'] ?? '' ),
			'zeilen'   => $app_gilt ? null : ( null === $summen ? (int) $lauf['line_count'] : $summen['zeilen'] ),
			'soll'     => $app_gilt || null === $summen ? null : $summen['soll'],
			'haben'    => $app_gilt || null === $summen ? null : $summen['haben'],
			'summe'    => $app_gilt ? null : ( null === $summen ? ( null === ( $lauf['sum_total_cents'] ?? null ) ? null : (int) $lauf['sum_total_cents'] ) : $summen['soll'] + $summen['haben'] ),
			'konten'   => $app_gilt || null === $summen ? null : $summen['konten'],
			'oss'      => $app_gilt || null === $summen ? null : $summen['oss'],
			'sha256'   => $app_gilt ? '' : (string) $lauf['sha256'],
			'datei'    => $app_gilt ? '' : Dateinamen::ausgeliefert( (string) ( $lauf['file_path'] ?? '' ), Dateinamen::stapel( $j, $m, $lokal ) ),
			'ersetzt'  => $ersetzt,
			'hinweise' => $hinweise,
		);
	}

	/**
	 * Die Dateien eines Monats im Paket: der gueltige Lauf oben, die anderen unter `ersetzt/`.
	 *
	 * @param string                           $period   JJJJ-MM.
	 * @param array<int, array<string, mixed>> $runs     Laeufe, aufsteigend.
	 * @param bool                             $app_gilt Die App hat einen hoeheren Lauf - dann ist jeder hier ersetzt.
	 * @return array<int, array{quelle: string, name: string, zeit: int}>
	 */
	private static function dateien_des_monats( string $period, array $runs, bool $app_gilt ): array {
		[ $j, $m ] = explode( '-', $period );
		$hoechste  = (int) end( $runs )['run_number'];
		$aus       = array();
		foreach ( $runs as $lauf ) {
			$nummer  = (int) $lauf['run_number'];
			$gilt    = ! $app_gilt && $nummer === $hoechste;
			$ordner  = $gilt ? $period . '/' : sprintf( 'ersetzt/%s_Lauf%d/', $period, $nummer );
			$praefix = $gilt ? '' : self::ERSETZT;
			$zeit    = (int) strtotime( (string) $lauf['created_at'] . ' UTC' );
			$paare   = array(
				'file_path'      => Dateinamen::stapel( $j, $m, $nummer ),
				'companion_path' => Dateinamen::blatt( $j, $m, $nummer ),
			);
			foreach ( $paare as $spalte => $sonst ) {
				$quelle = Storage::open( (string) ( $lauf[ $spalte ] ?? '' ) );
				if ( null === $quelle ) {
					continue;
				}
				$aus[] = array(
					'quelle' => $quelle,
					'name'   => $ordner . $praefix . Dateinamen::ausgeliefert( (string) $lauf[ $spalte ], $sonst ),
					'zeit'   => $zeit,
				);
			}
		}
		return $aus;
	}

	/**
	 * Das ZIP schreiben.
	 *
	 * @param string               $ziel   Wartename in der Ablage.
	 * @param array<string, mixed> $inhalt `inhalt()`.
	 * @throws \RuntimeException Wenn sich das ZIP nicht schreiben laesst.
	 */
	public static function packen( string $ziel, array $inhalt ): void {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $ziel, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			throw new \RuntimeException( 'jahrespaket_zip_open' );
		}
		$jahr       = (string) $inhalt['jahr'];
		$uebersicht = sprintf( 'Jahresuebersicht_%s%s', Dateinamen::merkmal(), $jahr );
		$zip->addFromString( 'LIESMICH.txt', Jahresuebersicht::liesmich( $inhalt ) );
		$zip->addFromString( $uebersicht . '.pdf', Jahresuebersicht::pdf( $inhalt ) );
		$zip->addFromString( $uebersicht . '.csv', Jahresuebersicht::csv( $inhalt ) );
		foreach ( (array) $inhalt['dateien'] as $datei ) {
			$zip->addFile( (string) $datei['quelle'], (string) $datei['name'] );
			// Die Zeit des Laufs, nicht die des Pakets (wie das Jahresarchiv des Dienstes, LGP-5104-005).
			$zip->setMtimeName( (string) $datei['name'], (int) $datei['zeit'] );
		}
		if ( true !== $zip->close() ) {
			throw new \RuntimeException( 'jahrespaket_zip_close' );
		}
	}

	/**
	 * Der Name des Pakets: `Jahrespaket_<Merkmal><JJJJ>.zip` - mit dem Mandantenmerkmal wie jede Datei an die Kanzlei.
	 *
	 * @param string $jahr JJJJ.
	 */
	public static function name( string $jahr ): string {
		return sprintf( 'Jahrespaket_%s%s.zip', Dateinamen::merkmal(), $jahr );
	}
}
