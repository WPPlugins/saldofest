<?php
/**
 * Die Zeilen eines Monatsstands mit ihren Belegbildern (Paket 2, Bauplan 3.7).
 *
 * Die GUID eines Belegbilds entsteht erst beim Schreiben: Sie ist je Lauf neu, und ob es ein Bild gibt, entscheiden das
 * Rechnungsmodul, eine lesbare PDF und die Grenzen des Pakets in diesem Augenblick. Die Seiten eines Laufs legen deshalb
 * statt der GUID einen Platzhalter `bild:<Bestellung>` in jede Zeile einer Bestellung mit Rechnungsnummer - auch in die
 * Erstattungszeilen, deren Elternteil im Monat liegt, wie `build_lines()` sie heute ueber das Elternteil verlinkt.
 * Diese Folge setzt beim Lesen die GUID ein, die der Lauf fuer die Bestellung gezogen hat, oder nichts. Ein Platzhalter,
 * der den Schreiber doch erreicht, scheitert dort laut an der GUID-Pruefung.
 *
 * Schreiber und Begleitblatt lesen dieselbe Folge: Die Zahl der Zeilen mit Bild (`lines_with_image()`) zaehlt also genau
 * die GUIDs, die im Stapel stehen - auch nach dem Rueckfall ohne Paket (F-P14), der eine leere Zuordnung bekommt.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

use Saldofest\Extf\BookingLine;

/**
 * Zeilen, mehrfach lesbar und zaehlbar, mit eingesetzten Belegbildern.
 *
 * @implements \IteratorAggregate<int|string, BookingLine>
 */
final class Bildzeilen implements \IteratorAggregate, \Countable {

	/** Der Anfang eines Platzhalters. */
	public const PLATZHALTER = 'bild:';

	/**
	 * Die Zeilen mit Platzhaltern.
	 *
	 * @var iterable<int|string, BookingLine>
	 */
	private iterable $zeilen;

	/**
	 * Bestellung => GUID ihres Belegbilds.
	 *
	 * @var array<int, string>
	 */
	private array $guids;

	/**
	 * Zeilen und Zuordnung.
	 *
	 * @param iterable           $zeilen Die Zeilen mit Platzhaltern - eine Folge, die sich mehrfach lesen laesst.
	 * @param array<int, string> $guids  Bestellung => GUID; leer, wenn der Stapel kein Bild verlinkt.
	 *
	 * @phpstan-param iterable<int|string, BookingLine> $zeilen
	 */
	public function __construct( iterable $zeilen, array $guids ) {
		$this->zeilen = $zeilen;
		$this->guids  = $guids;
	}

	/**
	 * Die Zeilen, jede mit ihrer GUID oder ohne.
	 *
	 * @return \Generator<int|string, BookingLine>
	 */
	public function getIterator(): \Generator {
		foreach ( $this->zeilen as $schluessel => $zeile ) {
			yield $schluessel => self::eingesetzt( $zeile, $this->guids );
		}
	}

	/**
	 * Wie viele Zeilen.
	 */
	public function count(): int {
		return \Saldofest\Folgen::anzahl( $this->zeilen );
	}

	/**
	 * Den Platzhalter einer Zeile durch die GUID ihrer Bestellung ersetzen - oder durch nichts.
	 *
	 * @param BookingLine        $zeile Zeile.
	 * @param array<int, string> $guids Bestellung => GUID.
	 */
	public static function eingesetzt( BookingLine $zeile, array $guids ): BookingLine {
		$link = $zeile->beleglink_guid;
		if ( null === $link || ! str_starts_with( $link, self::PLATZHALTER ) ) {
			return $zeile;
		}
		return $zeile->mit_beleglink( $guids[ (int) substr( $link, strlen( self::PLATZHALTER ) ) ] ?? null );
	}

	/**
	 * Der Platzhalter einer Bestellung.
	 *
	 * @param int $bestellung Kennung der Bestellung.
	 */
	public static function platzhalter( int $bestellung ): string {
		return self::PLATZHALTER . $bestellung;
	}

	/**
	 * Der Platzhalter eines einzelnen Belegs - einer Stornorechnung (Paket 4, LGP-0423-005).
	 *
	 * Negativ, damit er sich nie mit einer Bestellung trifft: Die Schluessel der GUIDs sind Bestellungen (positiv) und
	 * Belegzeilen aus `saldofest_invoices` (negativ). `eingesetzt()` und `Lauf::bild_bestellungen()` lesen beide gleich.
	 *
	 * @param int $beleg Kennung der Belegzeile.
	 */
	public static function platzhalter_beleg( int $beleg ): string {
		return self::PLATZHALTER . ( -abs( $beleg ) );
	}
}
