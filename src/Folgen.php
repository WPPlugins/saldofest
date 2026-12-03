<?php
/**
 * Felder oder Folgen (Paket 2, Monatsstand, DECISIONS [753]).
 *
 * Pruefliste und Begleitblatt durchlaufen die Bestellungen eines Monats nur mit `foreach` und zaehlen sie. Der
 * Monatsstand reicht sie ihnen als Folge, die Seite fuer Seite aus der Teiltabelle liest - dann liegt immer nur eine
 * Seite im Speicher, und dieselben Regeln rechnen wie bisher. Gezaehlt wird hier, damit niemand `count()` auf eine
 * Folge ruft, die nicht zaehlen kann.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Was ein Feld und eine zaehlbare Folge gemeinsam koennen.
 */
final class Folgen {

	/**
	 * Wie viele Eintraege - ohne die Folge zu verbrauchen.
	 *
	 * Ein Feld und eine zaehlbare Folge antworten sofort, eine Folge, die sich neu erzeugen laesst, wird einmal
	 * durchlaufen. Ein einmaliger Strom (ein Generator) wuerde beim Zaehlen verbraucht, und der naechste `foreach` saehe
	 * nichts mehr - der wird abgelehnt, laut, statt still eine leere Pruefliste zu rechnen.
	 *
	 * @param iterable $folge Feld oder Folge.
	 *
	 * @throws \InvalidArgumentException Wenn die Folge sich nur einmal lesen laesst.
	 *
	 * @phpstan-param iterable<mixed> $folge
	 */
	public static function anzahl( iterable $folge ): int {
		if ( is_array( $folge ) || $folge instanceof \Countable ) {
			return count( $folge );
		}
		if ( $folge instanceof \IteratorAggregate ) {
			return iterator_count( $folge->getIterator() );
		}
		throw new \InvalidArgumentException( 'A sequence that can be read only once cannot be counted and then read again.' );
	}

	/**
	 * Ein Wert aus einem `array<string, mixed>` als Liste zum Durchlaufen - Feld und Folge bleiben, was sie sind, alles
	 * andere ist leer.
	 *
	 * Hier stand an vier Stellen `(array) $refunds['…']`. Fuer ein Feld ist das harmlos; auf eine Folge angewandt
	 * liefert der Cast still die inneren Felder des Objekts statt seiner Eintraege - kein Typfehler, nur falsche
	 * Zaehlungen auf dem Begleitblatt (gesehen von `FolgeGleichlaufTest`).
	 *
	 * @param mixed $wert Feld, Folge oder nichts.
	 * @return iterable<mixed>
	 */
	public static function liste( $wert ): iterable {
		return is_iterable( $wert ) ? $wert : array();
	}

	/**
	 * Nur die Eintraege, fuer die `$behalten` wahr ist - als Feld fuer ein Feld, als Folge, die sich wie ihre Quelle
	 * mehrfach lesen laesst, fuer eine Folge (Schritt 6.1: die Pruefliste urteilt ueber das, was gebucht wird).
	 *
	 * @param iterable $folge    Feld oder Folge.
	 * @param callable $behalten fn( mixed $eintrag ): bool.
	 * @return iterable<mixed>
	 *
	 * @phpstan-param iterable<mixed> $folge
	 */
	public static function gefiltert( iterable $folge, callable $behalten ): iterable {
		if ( is_array( $folge ) ) {
			return array_values( array_filter( $folge, $behalten ) );
		}
		return new class( $folge, $behalten ) implements \IteratorAggregate {
			/**
			 * Quelle und Filter merken - gelesen wird erst beim Durchlaufen.
			 *
			 * @param iterable $quelle   Die Quelle.
			 * @param callable $behalten Der Filter.
			 *
			 * @phpstan-param iterable<mixed> $quelle
			 */
			public function __construct( private iterable $quelle, private $behalten ) {
			}

			/**
			 * Ein neuer Durchgang durch die Quelle.
			 *
			 * @return \Generator<int, mixed>
			 */
			public function getIterator(): \Generator {
				$stelle = 0;
				foreach ( $this->quelle as $eintrag ) {
					if ( true === ( $this->behalten )( $eintrag ) ) {
						yield $stelle++ => $eintrag;
					}
				}
			}
		};
	}

	/**
	 * Ein Feld - fuer Werte, die vollstaendig weitergereicht werden (etwa eine Liste, die das Begleitblatt ganz
	 * abdruckt). Eine Folge wird dafuer einmal gelesen.
	 *
	 * @param mixed $wert Feld, Folge oder nichts.
	 * @return array<int|string, mixed>
	 */
	public static function feld( $wert ): array {
		if ( is_array( $wert ) ) {
			return $wert;
		}
		return $wert instanceof \Traversable ? iterator_to_array( $wert, false ) : array();
	}
}
