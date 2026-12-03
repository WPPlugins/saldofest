<?php
/**
 * Die Buchungszeilen eines Laufs als zaehlbare Folge (Paket 2, DECISIONS [753]).
 *
 * Der Schreiber liest sie einmal, das Begleitblatt mehrmals (Anzahl, Zeilen mit Beleg, Zeilen auf dem igL-Konto, …).
 * Jeder Durchgang liest die Zeilentabelle neu, in Schluesselreihenfolge und in Bloecken - nie alle Zeilen auf einmal.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

/**
 * Die Zeilen eines Laufs.
 *
 * @implements \IteratorAggregate<int, \Saldofest\Extf\BookingLine>
 */
final class ZeilenFolge implements \IteratorAggregate, \Countable {

	/**
	 * Einmal gezaehlt, dann gemerkt.
	 *
	 * @var int|null
	 */
	private ?int $anzahl = null;

	/**
	 * Die Folge anlegen - gelesen wird erst beim Durchlaufen.
	 *
	 * @param string        $lauf_id Der Lauf.
	 * @param callable|null $quelle  Liefert die Zeilen eines Durchgangs (`fn(): iterable`); ohne sie die
	 *                               Zeilentabelle. Die Proben reichen Zeilen aus einem Feld herein.
	 */
	public function __construct( private string $lauf_id, private $quelle = null ) {
	}

	/**
	 * Ein neuer Durchgang.
	 *
	 * @return \Generator<int, \Saldofest\Extf\BookingLine>
	 */
	public function getIterator(): \Generator {
		if ( null === $this->quelle ) {
			yield from Lauf::zeilen( $this->lauf_id );
			return;
		}
		$i = 0;
		foreach ( ( $this->quelle )() as $zeile ) {
			yield $i++ => $zeile;
		}
	}

	/** Wie viele Zeilen. */
	public function count(): int {
		if ( null === $this->anzahl ) {
			$this->anzahl = iterator_count( $this->getIterator() );
		}
		return $this->anzahl;
	}
}
