<?php
/**
 * Die Kontenzuordnung als Blatt fuer die Kanzlei (Paket 3, LGP-0228-018).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Archiv;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\Companion;
use Saldofest\Export\CompanionSheet;
use Saldofest\Export\Dateinamen;

/**
 * Das Blatt, das die Kanzlei vor dem ersten Stapel bekommt: dieselben Kontenzeilen wie das Begleitblatt
 * (`CompanionSheet::account_rows()`), was nicht eingetragen ist, und die Kopfwerte, mit denen ein Stapel in den
 * Mandanten passt. Deutsch wie das Begleitblatt - es geht an eine deutsche Kanzlei; die Woerter, die es mit dem
 * Begleitblatt teilt, kommen aus dessen Vertrag. Den Weg dorthin bietet `Admin\Zuordnungsblatt`.
 */
final class Zuordnung {

	/**
	 * Das Blatt.
	 *
	 * @param array<string, mixed> $settings Die gespeicherten Einstellungen.
	 * @param string               $shop     Der Name des Shops.
	 * @param int                  $jetzt    Unix-Sekunden - der Stand des Blattes.
	 */
	public static function pdf( array $settings, string $shop, int $jetzt ): string {
		$stand = \Saldofest\Format::zeitpunkt_de( $jetzt );
		$skr   = 'skr04' === ( $settings['skr'] ?? 'skr03' ) ? 'SKR04' : 'SKR03';
		$blatt = new Blatt(
			'P',
			sprintf( 'Kontenzuordnung · %s', $shop ),
			sprintf( 'Kontenzuordnung · %s · Stand %s ·', $shop, $stand )
		);
		$blatt->titel( 'Saldofest — Kontenzuordnung für Ihre Kanzlei' );
		$blatt->kopfzeile( 'Shop', $shop );
		$blatt->kopfzeile( 'Stand', $stand );
		$blatt->kopfzeile(
			'Beraternummer / Mandantennummer',
			Companion::numbers_label(
				array(
					'settings'     => $settings,
					'placeholders' => null === ( $settings['consultant_number'] ?? null ) || null === ( $settings['client_number'] ?? null ),
				)
			)
		);
		$blatt->kopfzeile( 'Kontenrahmen', $skr );
		$blatt->kopfzeile( 'Sachkontenlänge', sprintf( '%d Stellen', (int) ( $settings['account_length'] ?? 4 ) ) );
		$blatt->kopfzeile( 'Festschreibung', 1 === (int) ( $settings['lock_flag'] ?? 1 ) ? 'ja — beim Import in DATEV' : 'nein — nach dem Import änderbar' );
		$blatt->kopfzeile( 'Wirtschaftsjahr ab', '01.01.' );
		$blatt->absatz( 'Mit dieser Zuordnung entstehen die Buchungsstapel dieses Shops. Bitte prüfen Sie die Zuordnung, bevor der erste Buchungsstapel entsteht, und nennen Sie Ihrem Mandanten, was er ändern soll – er trägt es im Plugin unter Einstellungen ein. Jeder Stapel entsteht danach mit ihr, und sein Begleitblatt zeigt sie wieder.', 'I', 8.0 );

		$zeilen = CompanionSheet::account_rows( $settings, 'plugin' );
		$blatt->ueberschrift( sprintf( 'Kontenzuordnung (%s)', $skr ) );
		$blatt->tabelle(
			array( $blatt->breite() - 30.0, 30.0 ),
			array( 'Zeile', 'Konto' ),
			array_map( static fn( array $zeile ): array => array( $zeile['label'], (string) $zeile['account'] ), $zeilen ),
			array( 1 )
		);
		$leer = self::nicht_eingetragen( $settings );
		if ( array() !== $leer ) {
			$blatt->absatz( 'Ohne Konto (nicht eingetragen): ' . implode( '; ', $leer ) . '.', '', 8.0 );
		}
		$konvention = Companion::konventionssatz( array_column( $zeilen, 'account' ) );
		$blatt->absatz(
			trim( ( '' === $konvention ? '' : $konvention . ' ' ) . CompanionSheet::note( 'mapping_changeable' ) . ' ' . CompanionSheet::note( 'automatik' ) . ' ' . CompanionSheet::note( 'beleg_rule' ) ),
			'I',
			8.0
		);
		return $blatt->bytes();
	}

	/**
	 * Rein: die Zeilen des Vertrags, fuer die die Einstellungen kein Konto nennen - auf dem Blatt des Plugins.
	 *
	 * @param array<string, mixed> $settings Einstellungen.
	 * @return array<int, string> Beschriftungen.
	 */
	public static function nicht_eingetragen( array $settings ): array {
		$leer = array();
		foreach ( CompanionSheet::ACCOUNT_ROWS as $zeile ) {
			if ( isset( $zeile['repeating'] ) || ! in_array( $zeile['side'], array( 'both', 'plugin' ), true ) ) {
				continue;
			}
			if ( null === ( $settings[ $zeile['setting'] ] ?? null ) ) {
				$leer[] = $zeile['label'];
			}
		}
		return $leer;
	}

	/**
	 * Der Name des Blattes: `Kontenzuordnung_<Merkmal>Stand-JJJJMMTT.pdf`.
	 *
	 * @param int $jetzt Unix-Sekunden.
	 */
	public static function name( int $jetzt ): string {
		$tag = ( new \DateTimeImmutable( '@' . $jetzt ) )->setTimezone( new \DateTimeZone( \Saldofest\Export\OrderSnapshots::BUCHUNGSZEITZONE ) )->format( 'Ymd' );
		return sprintf( 'Kontenzuordnung_%sStand-%s.pdf', Dateinamen::merkmal(), $tag );
	}
}
