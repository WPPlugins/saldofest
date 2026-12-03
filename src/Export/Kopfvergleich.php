<?php
/**
 * Was der Kopf eines neuen Laufs von seinem Vorgänger übernimmt (Paket 3, LGP-0421-011, DECISIONS [829]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

use Saldofest\Extf\HeaderSettings;

/**
 * Kanzleidaten und Kontenrahmen sind eine Einstellung ohne „ab Monat“. Bis zum 17.10.2026 nahm jeder neue Lauf die
 * Nummern, den Kontenrahmen und die Konten von heute - auch der neue Lauf eines Monats, der laengst bei einer Kanzlei
 * lag. Nach einem Kanzleiwechsel ging die Berichtigung des Maerz an den Mandanten der neuen Kanzlei, nach einem
 * Rahmenwechsel trug sie einen anderen Kontenrahmen als der Monat, den sie berichtigt; der Export-Reiter sagte nichts.
 *
 * Seither gilt fuer einen Monat, der schon einen Lauf dieses Plugins hat:
 *
 * - **Berater- und Mandantennummer** traegt der neue Lauf die des letzten Laufs - gelesen aus dessen Datei, wie die
 *   Kanzlei sie hat -, es sei denn, der Haendler waehlt beim Export die von heute (etwa, weil eine neue Kanzlei den
 *   Monat uebernimmt). Die Nummern sind ein Paar: Behalten werden beide, wenn die Beraternummer des Laufs echt war,
 *   sonst keine - eine Mandantennummer 1 kann echt sein ([824]), und ein halbes Paar ergaebe einen Kopf, der zu keiner
 *   Kanzlei gehoert.
 * - **Kontenrahmen und Sachkontenlaenge** kann ein neuer Lauf nicht behalten: Seine Zeilen rechnet der Monatsstand mit
 *   den Konten von heute, und ein Kopf, der etwas anderes meldet als die Zeilen, waere die falsche Kontierung, die R9
 *   verhindert. Der Export-Reiter sagt den Unterschied und verlangt die Bestaetigung, dass die Kanzlei Bescheid weiss.
 *
 * Gelesen wird die erste Zeile der Datei des letzten Laufs - so gilt die Regel auch fuer jeden Lauf von vorher, und
 * die Tabelle der Exporte braucht keine Spalte. Ist die Datei nicht mehr lesbar, gilt, was heute eingestellt ist.
 */
final class Kopfvergleich {

	/**
	 * Die Kopfwerte einer geschriebenen Datei aus ihrer ersten Zeile: Beraternummer (Feld 11), Mandantennummer (Feld 12),
	 * Sachkontenlaenge (Feld 14), Kontenrahmen (Feld 27) - oder null, wenn die Zeile kein EXTF-Kopf ist.
	 *
	 * @param string $zeile Die erste Zeile.
	 * @return array{consultant_number: int, client_number: int, account_length: int, skr: string}|null
	 */
	public static function aus_kopfzeile( string $zeile ): ?array {
		$felder = explode( ';', rtrim( $zeile, "\r\n" ) );
		if ( count( $felder ) < 27 || '"EXTF"' !== $felder[0] ) {
			return null;
		}
		$rahmen = trim( $felder[26], '"' );
		if ( 1 !== preg_match( '/^\d{4,7}$/', $felder[10] ) || 1 !== preg_match( '/^\d{1,5}$/', $felder[11] ) || 1 !== preg_match( '/^[4-8]$/', $felder[13] ) || ! in_array( $rahmen, array( '03', '04' ), true ) ) {
			return null;
		}
		return array(
			'consultant_number' => (int) $felder[10],
			'client_number'     => (int) $felder[11],
			'account_length'    => (int) $felder[13],
			'skr'               => '04' === $rahmen ? 'skr04' : 'skr03',
		);
	}

	/**
	 * Die Kopfwerte eines Laufs aus seiner Datei - oder null (kein Lauf, Datei nicht lesbar, kein EXTF-Kopf).
	 *
	 * @param array<string, mixed>|null $lauf Zeile aus `saldofest_exports`.
	 * @return array{consultant_number: int, client_number: int, account_length: int, skr: string, run_number: int, created_at: string}|null
	 */
	public static function des_laufs( ?array $lauf ): ?array {
		if ( null === $lauf ) {
			return null;
		}
		$pfad = Storage::open( (string) ( $lauf['file_path'] ?? '' ) );
		if ( null === $pfad ) {
			return null;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- nur die erste Zeile einer Datei aus der eigenen Ablage; WP_Filesystem liest immer die ganze Datei.
		$datei = fopen( $pfad, 'rb' );
		if ( false === $datei ) {
			return null;
		}
		$zeile = fgets( $datei, 4096 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- siehe oben.
		fclose( $datei );
		$kopf = self::aus_kopfzeile( false === $zeile ? '' : $zeile );
		return null === $kopf ? null : $kopf + array(
			'run_number' => (int) ( $lauf['run_number'] ?? 0 ),
			'created_at' => (string) ( $lauf['created_at'] ?? '' ),
		);
	}

	/**
	 * Was ein neuer Lauf in den Kopf schriebe, verglichen mit dem letzten Lauf (rein).
	 *
	 * @param array<string, mixed>|null $vorher   Kopfwerte des letzten Laufs (`des_laufs()`), oder null.
	 * @param array<string, mixed>      $settings Einstellungen von heute.
	 * @return array{vorher: array<string, mixed>|null, heute: array{consultant_number: int, client_number: int, account_length: int, skr: string}, behalten: array{consultant_number: int|null, client_number: int|null}, nummern_anders: bool, rahmen_anders: bool}
	 */
	public static function vergleich( ?array $vorher, array $settings ): array {
		$heute = array(
			'consultant_number' => null === ( $settings['consultant_number'] ?? null ) ? HeaderSettings::CONSULTANT_PLACEHOLDER : (int) $settings['consultant_number'],
			'client_number'     => null === ( $settings['client_number'] ?? null ) ? HeaderSettings::CLIENT_PLACEHOLDER : (int) $settings['client_number'],
			'account_length'    => (int) ( $settings['account_length'] ?? 4 ),
			'skr'               => 'skr04' === (string) ( $settings['skr'] ?? 'skr03' ) ? 'skr04' : 'skr03',
		);
		// Durchsicht Paket 3 (17.10.2026): Die Nummern sind ein Paar. Eine 1 aus der Datei kann echt sein ([824]) - man sieht
		// es ihr nicht an. Bis hierher blieb sie nie stehen, die Beraternummer daneben schon, und ein Lauf 12345/1 nach einem
		// Kanzleiwechsel auf 54321/42 schrieb 12345/42. Behalten wird das ganze Paar, wenn die Beraternummer echt war.
		$paar     = null !== $vorher && HeaderSettings::CONSULTANT_PLACEHOLDER !== (int) $vorher['consultant_number'];
		$behalten = array(
			'consultant_number' => $paar ? (int) $vorher['consultant_number'] : null,
			'client_number'     => $paar ? (int) $vorher['client_number'] : null,
		);
		return array(
			'vorher'         => $vorher,
			'heute'          => $heute,
			'behalten'       => $behalten,
			'nummern_anders' => ( null !== $behalten['consultant_number'] && $behalten['consultant_number'] !== $heute['consultant_number'] )
				|| ( null !== $behalten['client_number'] && $behalten['client_number'] !== $heute['client_number'] ),
			'rahmen_anders'  => null !== $vorher && ( (string) $vorher['skr'] !== $heute['skr'] || (int) $vorher['account_length'] !== $heute['account_length'] ),
		);
	}

	/**
	 * Die Einstellungen, mit denen ein neuer Lauf schreibt: mit den Nummern des letzten Laufs - ausser der Haendler
	 * waehlt die von heute, oder der letzte Lauf trug die Platzhalter-Beraternummer (rein).
	 *
	 * @param array<string, mixed>      $settings Einstellungen von heute.
	 * @param array<string, mixed>|null $vorher   Kopfwerte des letzten Laufs, oder null.
	 * @param bool                      $heute    Ob der Haendler die Nummern von heute gewaehlt hat.
	 * @return array<string, mixed>
	 */
	public static function einstellungen_fuer_lauf( array $settings, ?array $vorher, bool $heute ): array {
		if ( $heute ) {
			return $settings;
		}
		$vergleich = self::vergleich( $vorher, $settings );
		foreach ( $vergleich['behalten'] as $schluessel => $wert ) {
			if ( null !== $wert ) {
				$settings[ $schluessel ] = $wert;
			}
		}
		return $settings;
	}
}
