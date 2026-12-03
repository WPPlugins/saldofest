<?php
/**
 * Rechnungen, die in einem exportierten Stapel stehen und danach storniert wurden (Paket 3, LGP-5152-018).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Archiv;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\ExportService;
use Saldofest\Export\ExportsRepo;
use Saldofest\Export\Storage;
use Saldofest\Invoice\InvoicesRepo;

/**
 * Welcher Lauf auf eine Rechnung verweist, die es so nicht mehr gibt.
 *
 * WARUM ES DIESE KLASSE GIBT. Ein Storno aendert an einem exportierten Monat weder die Zahl der Bestellungen noch die
 * der Erstattungen noch die Summe - genau die drei Zahlen, an denen G11 und der Kopf des Export-Reiters einen
 * geaenderten Monat erkannten. Im Stapel bei der Kanzlei steht die Bestellung aber mit der Nummer und dem Bild der
 * aufgehobenen Rechnung; ein neuer Lauf bucht sie unter ihrer Bestellnummer ([810]: ein neuer Lauf waere eine andere
 * Datei). Vorgefuehrt: Storno nach dem Export, kein Wort auf dem Export-Reiter, und die Rueckfrage zum Storno sagte
 * nicht, dass die Rechnung schon bei der Kanzlei liegt.
 *
 * WIE ES BILLIG BLEIBT. Gefragt wird zuerst die Rechnungstabelle - gibt es seit dem Lauf ueberhaupt eine
 * Stornorechnung? Nur dann liest die Klasse den Stapel und sucht die Nummer der aufgehobenen Rechnung in Belegfeld 1,
 * bereinigt wie beim Schreiben (`Extf\Belegfeld::clean_into()`). Die Antwort liegt je Lauf und Stornostand im
 * Zwischenspeicher.
 */
final class StornoNachExport {

	/** Der Zwischenspeicher: je Lauf und Stornostand die Treffer. */
	private const TRANSIENT = 'saldofest_storno_nach_export';

	/** Die Spalte von Belegfeld 1 in einer Buchungszeile (Feld 11, null-basiert). */
	private const BELEGFELD_1 = 10;

	/** Die Spalte des Soll/Haben-Kennzeichens (Feld 2, null-basiert). */
	private const SOLL_HABEN = 1;

	/**
	 * Die Stornos, die eine Rechnung dieses Laufs nach dem Lauf aufheben.
	 *
	 * @param array<string, mixed>                  $lauf    Zeile aus saldofest_exports (mit `id`, `created_at`, `file_path`).
	 * @param array<int, array<string, mixed>>|null $stornos Die Stornorechnungen seit einem frueheren Zeitpunkt, oder null:
	 *                                                       dann fragt die Klasse selbst.
	 * @return array<int, array{rechnung: string, storno: string, am: string, bestellung: int}>
	 */
	public static function im_lauf( array $lauf, ?array $stornos = null ): array {
		$seit = (string) ( $lauf['created_at'] ?? '' );
		if ( '' === $seit ) {
			return array();
		}
		$stornos = array_values(
			array_filter(
				null === $stornos ? self::stornos_seit( $seit ) : $stornos,
				static fn( array $storno ): bool => (string) $storno['am'] > $seit
			)
		);
		if ( array() === $stornos ) {
			return array();
		}
		$schluessel = (int) ( $lauf['id'] ?? 0 ) . ':' . implode( ',', array_column( $stornos, 'id' ) );
		$gemerkt    = get_transient( self::TRANSIENT );
		$gemerkt    = is_array( $gemerkt ) ? $gemerkt : array();
		if ( isset( $gemerkt[ $schluessel ] ) && is_array( $gemerkt[ $schluessel ] ) ) {
			return $gemerkt[ $schluessel ];
		}
		$pfad = Storage::open( (string) ( $lauf['file_path'] ?? '' ) );
		// Paket 4 (LGP-0423-005, [833]): nur Erstattungen (Haben-Zeilen). Die Buchung des Verkaufs behaelt ihre Rechnung
		// auch nach dem Storno - sie war ihr Beleg; geaendert ist der Stapel nur, wenn eine Erstattung dort noch unter der
		// Rechnung steht, die ein neuer Lauf unter die Stornorechnung bucht.
		$treffer = null === $pfad ? array() : self::treffer( $stornos, self::gefunden_in( Jahresuebersicht::zeilen( $pfad ), array_column( $stornos, 'rechnung' ), 'H' ) );
		// Hoechstens die letzten 50 Fragen - jeder neue Lauf und jedes neue Storno ist ein neuer Schluessel.
		$gemerkt[ $schluessel ] = $treffer;
		set_transient( self::TRANSIENT, array_slice( $gemerkt, -50, null, true ), DAY_IN_SECONDS );
		return $treffer;
	}

	/**
	 * Fuer jeden exportierten Monat der Auswahl die Stornos nach seinem neuesten Lauf - fuer den Kopf des Export-Reiters
	 * und die Liste „Frühere Exporte“.
	 *
	 * @return array<int, array{period: string, run_number: int, rechnung: string, storno: string, am: string, bestellung: int}>
	 */
	public static function liste(): array {
		$monate = ExportService::selectable_months();
		$laeufe = ExportsRepo::neueste_je_monat( (string) end( $monate ) );
		if ( array() === $laeufe ) {
			return array();
		}
		$stornos = self::stornos_seit( (string) min( array_column( $laeufe, 'created_at' ) ) );
		if ( array() === $stornos ) {
			return array();
		}
		$aus = array();
		foreach ( $laeufe as $lauf ) {
			foreach ( self::im_lauf( $lauf, $stornos ) as $storno ) {
				$aus[] = array(
					'period'     => (string) $lauf['period'],
					'run_number' => (int) $lauf['run_number'],
				) + $storno;
			}
		}
		return $aus;
	}

	/**
	 * Der neueste Lauf eines dieser Monate, in dessen Stapel die Rechnung steht - oder null (fuer die Rueckfrage zum
	 * Storno).
	 *
	 * @param string             $nummer   Die Nummer der Rechnung.
	 * @param array<int, string> $perioden Die Monate, in denen sie gebucht sein kann (JJJJ-MM).
	 * @return array{period: string, run_number: int}|null
	 */
	public static function lauf_mit_rechnung( string $nummer, array $perioden ): ?array {
		foreach ( array_unique( $perioden ) as $period ) {
			$lauf = ExportsRepo::newest_for_period( (string) $period );
			$pfad = null === $lauf ? null : Storage::open( (string) ( $lauf['file_path'] ?? '' ) );
			if ( null !== $pfad && array() !== self::gefunden_in( Jahresuebersicht::zeilen( $pfad ), array( $nummer ) ) ) {
				return array(
					'period'     => (string) $lauf['period'],
					'run_number' => (int) $lauf['run_number'],
				);
			}
		}
		return null;
	}

	/**
	 * Rein: welche der gesuchten Rechnungsnummern in Belegfeld 1 einer Buchungszeile stehen - bereinigt, wie der
	 * Schreiber sie geschrieben hat. Die ersten zwei Zeilen (Kopf und Spaltennamen) zaehlen nicht.
	 *
	 * @param iterable           $zeilen   Die Zeilen des Stapels, in CP1252.
	 * @param array<int, string> $gesucht  Rechnungsnummern, wie sie in der Rechnungstabelle stehen.
	 * @param string|null        $seite    Nur Zeilen mit diesem Soll/Haben-Kennzeichen (`H`: Erstattungen), oder alle.
	 * @return array<int, string> Die gefundenen, wie gesucht.
	 *
	 * @phpstan-param iterable<int, string> $zeilen
	 */
	public static function gefunden_in( iterable $zeilen, array $gesucht, ?string $seite = null ): array {
		$bereinigt = array();
		// Die Hinweise auf bereinigte Nummern sammelt hier niemand: Sie stehen schon auf dem Blatt des Laufs.
		$hinweise = array();
		foreach ( $gesucht as $nummer ) {
			$bereinigt[ \Saldofest\Extf\Belegfeld::clean_into( $hinweise, (string) $nummer, (string) $nummer, 'storno' ) ][] = (string) $nummer;
		}
		$gefunden = array();
		$stelle   = 0;
		foreach ( $zeilen as $zeile ) {
			if ( ++$stelle <= 2 ) {
				continue;
			}
			$felder = str_getcsv( rtrim( (string) $zeile, "\r\n" ), ';', '"', '' );
			if ( null !== $seite && (string) ( $felder[ self::SOLL_HABEN ] ?? '' ) !== $seite ) {
				continue;
			}
			$feld = (string) ( $felder[ self::BELEGFELD_1 ] ?? '' );
			if ( isset( $bereinigt[ $feld ] ) ) {
				foreach ( $bereinigt[ $feld ] as $nummer ) {
					$gefunden[ $nummer ] = true;
				}
				if ( count( $gefunden ) === count( $gesucht ) ) {
					break;
				}
			}
		}
		// Paket 4 (LGP-0298-010): als Text. PHP macht aus dem Schluessel „1042“ die Zahl 1042, und der strenge Vergleich in
		// `treffer()` fand eine rein numerische Nummer danach nie wieder - ein Storno zu Rechnung „12345“ blieb unerkannt.
		return array_map( 'strval', array_keys( $gefunden ) );
	}

	/**
	 * Rein: die Stornos, deren aufgehobene Rechnung gefunden wurde - in der Reihenfolge der Stornos.
	 *
	 * @param array<int, array<string, mixed>> $stornos  Stornorechnungen mit `rechnung`, `storno`, `am`, `bestellung`.
	 * @param array<int, string>               $gefunden Die Rechnungsnummern, die im Stapel stehen.
	 * @return array<int, array{rechnung: string, storno: string, am: string, bestellung: int}>
	 */
	public static function treffer( array $stornos, array $gefunden ): array {
		$aus = array();
		foreach ( $stornos as $storno ) {
			if ( in_array( (string) $storno['rechnung'], $gefunden, true ) ) {
				$aus[] = array(
					'rechnung'   => (string) $storno['rechnung'],
					'storno'     => (string) $storno['storno'],
					'am'         => (string) $storno['am'],
					'bestellung' => (int) $storno['bestellung'],
				);
			}
		}
		return $aus;
	}

	/**
	 * Die Stornorechnungen, die nach einem Zeitpunkt entstanden sind, mit der Nummer der Rechnung, die sie aufheben.
	 *
	 * @param string $seit UTC, 'Y-m-d H:i:s'.
	 * @return array<int, array{id: int, rechnung: string, storno: string, am: string, bestellung: int}>
	 */
	private static function stornos_seit( string $seit ): array {
		global $wpdb;
		$tabelle = $wpdb->prefix . 'saldofest_invoices';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, read once per screen and kept in a transient above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT s.id, s.number AS storno, s.created_at AS am, i.number AS rechnung, i.woo_order_id AS bestellung FROM %i s JOIN %i i ON i.id = s.cancels_invoice_id WHERE s.type = %s AND s.created_at > %s ORDER BY s.id', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				$tabelle,
				$tabelle,
				InvoicesRepo::TYPE_CANCELLATION,
				$seit
			),
			ARRAY_A
		);
		return array_map(
			static fn( array $row ): array => array(
				'id'         => (int) $row['id'],
				'rechnung'   => (string) $row['rechnung'],
				'storno'     => (string) $row['storno'],
				'am'         => (string) $row['am'],
				'bestellung' => (int) $row['bestellung'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}
}
