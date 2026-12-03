<?php
/**
 * Eine zaehlbare Folge aus der Teiltabelle (Paket 2, DECISIONS [753]).
 *
 * Pruefliste und Begleitblatt durchlaufen die Bestellungen eines Monats mit `foreach` und zaehlen sie. Bekommen sie
 * diese Folge, liest jeder Durchgang die Seiten einer Phase neu, eine nach der anderen - es liegt immer nur eine Seite
 * im Speicher, und dieselben Regeln rechnen wie bei einem Feld (bewiesen in `FolgeGleichlaufTest`).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

/**
 * Ein Feld der Teilergebnisse einer Phase, ueber alle Seiten.
 *
 * @implements \IteratorAggregate<int, array<string, mixed>>
 */
final class TeilFolge implements \IteratorAggregate, \Countable {

	/**
	 * Einmal gezaehlt, dann gemerkt.
	 *
	 * @var int|null
	 */
	private ?int $anzahl = null;

	/**
	 * Die Folge anlegen - gelesen wird erst beim Durchlaufen.
	 *
	 * @param string        $lauf_id  Der Lauf.
	 * @param string        $phase    Die Phase, deren Seiten gelesen werden.
	 * @param string        $feld     Das Feld in jedem Teilergebnis.
	 * @param callable|null $behalten Nur Eintraege, fuer die er wahr ist.
	 * @param string|null   $einmalig Jeden Wert dieses Schluessels nur beim ersten Mal (Eltern frueherer Monate stehen
	 *                                auf jeder Seite, die eine ihrer Erstattungen traegt).
	 * @param callable|null $leser    Liest eine Seite (`fn( int $seite ): ?array`); ohne ihn die Teiltabelle. Die Proben
	 *                                reichen Seiten aus einem Feld herein - die Datenbank braucht es dafuer nicht.
	 */
	public function __construct(
		private string $lauf_id,
		private string $phase,
		private string $feld,
		private $behalten = null,
		private ?string $einmalig = null,
		private $leser = null
	) {
	}

	/**
	 * Ein neuer Durchgang.
	 *
	 * @return \Generator<int, array<string, mixed>>
	 */
	public function getIterator(): \Generator {
		$gesehen = array();
		$stelle  = 0;
		for ( $seite = 0; ; $seite++ ) {
			$teil = null === $this->leser ? Lauf::teil( $this->lauf_id, $this->phase, $seite ) : ( $this->leser )( $seite );
			if ( null === $teil ) {
				return;
			}
			foreach ( (array) ( $teil[ $this->feld ] ?? array() ) as $eintrag ) {
				if ( null !== $this->behalten && true !== ( $this->behalten )( $eintrag ) ) {
					continue;
				}
				if ( null !== $this->einmalig ) {
					$schluessel = (string) $eintrag[ $this->einmalig ];
					if ( isset( $gesehen[ $schluessel ] ) ) {
						continue;
					}
					$gesehen[ $schluessel ] = true;
				}
				yield $stelle++ => $eintrag;
			}
			unset( $teil );
		}
	}

	/** Wie viele - beim ersten Mal gezaehlt, ohne die Folge zu verbrauchen. */
	public function count(): int {
		if ( null === $this->anzahl ) {
			$this->anzahl = iterator_count( $this->getIterator() );
		}
		return $this->anzahl;
	}
}
