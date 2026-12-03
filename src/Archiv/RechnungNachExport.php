<?php
/**
 * Rechnungen, die erst nach dem Export ihres Monats entstanden sind (Paket 4, LGP-0298-010).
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
 * Welcher Lauf eine Bestellung unter ihrer Bestellnummer gebucht hat, zu der es inzwischen eine Rechnung gibt.
 *
 * WARUM ES DIESE KLASSE GIBT. Mit dem Ausloeser „bei Abschluss der Bestellung“, von Hand oder als Nachholung entsteht
 * eine Rechnung oft erst, nachdem ihr Monat exportiert ist. Anzahl, Erstattungen und Summe des Monats bleiben gleich -
 * die drei Zahlen, an denen G11 einen geaenderten Monat erkannte. Bei der Kanzlei steht die Bestellung dann mit ihrer
 * Bestellnummer in Belegfeld 1, ohne Beleglink und ohne Bild; die Rechnung erreicht sie nie.
 *
 * WIE ES BILLIG BLEIBT. Dieselbe Bauart wie `StornoNachExport`: zuerst die Rechnungstabelle (gibt es seit dem Lauf
 * ueberhaupt eine Rechnung?), nur dann der Stapel; die Antwort liegt je Lauf und Rechnungsstand im Zwischenspeicher.
 */
final class RechnungNachExport {

	/** Der Zwischenspeicher: je Lauf und Rechnungsstand die Treffer. */
	private const TRANSIENT = 'saldofest_rechnung_nach_export';

	/**
	 * Die Rechnungen, die nach dem Lauf zu einer Bestellung entstanden, die der Lauf unter ihrer Bestellnummer bucht.
	 *
	 * @param array<string, mixed>                  $lauf       Zeile aus saldofest_exports (mit `id`, `created_at`, `file_path`).
	 * @param array<int, array<string, mixed>>|null $rechnungen Die Rechnungen seit einem frueheren Zeitpunkt, oder null.
	 * @return array<int, array{rechnung: string, bestellnummer: string, am: string, bestellung: int}>
	 */
	public static function im_lauf( array $lauf, ?array $rechnungen = null ): array {
		$seit = (string) ( $lauf['created_at'] ?? '' );
		if ( '' === $seit ) {
			return array();
		}
		$rechnungen = array_values(
			array_filter(
				null === $rechnungen ? self::rechnungen_seit( $seit ) : $rechnungen,
				static fn( array $rechnung ): bool => (string) $rechnung['am'] > $seit
			)
		);
		if ( array() === $rechnungen ) {
			return array();
		}
		$schluessel = (int) ( $lauf['id'] ?? 0 ) . ':' . implode( ',', array_column( $rechnungen, 'id' ) );
		$gemerkt    = get_transient( self::TRANSIENT );
		$gemerkt    = is_array( $gemerkt ) ? $gemerkt : array();
		if ( isset( $gemerkt[ $schluessel ] ) && is_array( $gemerkt[ $schluessel ] ) ) {
			return $gemerkt[ $schluessel ];
		}
		$pfad                   = Storage::open( (string) ( $lauf['file_path'] ?? '' ) );
		$gefunden               = null === $pfad ? array() : StornoNachExport::gefunden_in( Jahresuebersicht::zeilen( $pfad ), array_column( $rechnungen, 'bestellnummer' ) );
		$treffer                = self::treffer( $rechnungen, $gefunden );
		$gemerkt[ $schluessel ] = $treffer;
		set_transient( self::TRANSIENT, array_slice( $gemerkt, -50, null, true ), DAY_IN_SECONDS );
		return $treffer;
	}

	/**
	 * Fuer jeden exportierten Monat der Auswahl die Rechnungen nach seinem neuesten Lauf - fuer die Erinnerung in der
	 * Verwaltung.
	 *
	 * @return array<int, array{period: string, run_number: int, rechnung: string, bestellnummer: string, am: string, bestellung: int}>
	 */
	public static function liste(): array {
		$monate = ExportService::selectable_months();
		$laeufe = ExportsRepo::neueste_je_monat( (string) end( $monate ) );
		if ( array() === $laeufe ) {
			return array();
		}
		$rechnungen = self::rechnungen_seit( (string) min( array_column( $laeufe, 'created_at' ) ) );
		if ( array() === $rechnungen ) {
			return array();
		}
		$aus = array();
		foreach ( $laeufe as $lauf ) {
			foreach ( self::im_lauf( $lauf, $rechnungen ) as $rechnung ) {
				$aus[] = array(
					'period'     => (string) $lauf['period'],
					'run_number' => (int) $lauf['run_number'],
				) + $rechnung;
			}
		}
		return $aus;
	}

	/**
	 * Rein: die Rechnungen, deren Bestellnummer im Stapel gefunden wurde - in der Reihenfolge der Rechnungen.
	 *
	 * @param array<int, array<string, mixed>> $rechnungen Rechnungen mit `rechnung`, `bestellnummer`, `am`, `bestellung`.
	 * @param array<int, string>               $gefunden   Die Bestellnummern, die in Belegfeld 1 stehen.
	 * @return array<int, array{rechnung: string, bestellnummer: string, am: string, bestellung: int}>
	 */
	public static function treffer( array $rechnungen, array $gefunden ): array {
		$aus = array();
		foreach ( $rechnungen as $rechnung ) {
			if ( in_array( (string) $rechnung['bestellnummer'], $gefunden, true ) ) {
				$aus[] = array(
					'rechnung'      => (string) $rechnung['rechnung'],
					'bestellnummer' => (string) $rechnung['bestellnummer'],
					'am'            => (string) $rechnung['am'],
					'bestellung'    => (int) $rechnung['bestellung'],
				);
			}
		}
		return $aus;
	}

	/**
	 * Die Rechnungen (kein Storno), die nach einem Zeitpunkt entstanden sind, mit der Bestellnummer, die sie traegt.
	 *
	 * Die Bestellnummer steht in den Daten der Rechnung (Schema 19); aeltere Zeilen nennen die Kennung der Bestellung -
	 * in einem Shop ohne eigene Nummernfolge ist das dieselbe Zahl.
	 *
	 * @param string $seit UTC, 'Y-m-d H:i:s'.
	 * @return array<int, array{id: int, rechnung: string, bestellnummer: string, am: string, bestellung: int}>
	 */
	private static function rechnungen_seit( string $seit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, read once per screen and kept in a transient above.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, number, woo_order_id, created_at, invoice_data FROM %i WHERE type = %s AND created_at > %s ORDER BY id', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				$wpdb->prefix . 'saldofest_invoices',
				InvoicesRepo::TYPE_INVOICE,
				$seit
			),
			ARRAY_A
		);
		$aus  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$daten = json_decode( (string) ( $row['invoice_data'] ?? '' ), true );
			$aus[] = array(
				'id'            => (int) $row['id'],
				'rechnung'      => (string) $row['number'],
				'bestellnummer' => is_array( $daten ) && '' !== (string) ( $daten['order_number'] ?? '' ) ? (string) $daten['order_number'] : (string) $row['woo_order_id'],
				'am'            => (string) $row['created_at'],
				'bestellung'    => (int) $row['woo_order_id'],
			);
		}
		return $aus;
	}
}
