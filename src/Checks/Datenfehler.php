<?php
/**
 * Datenfehler im Shop: eine Bestellung, die Saldofest nicht richtig buchen kann (Paket 3, DECISIONS [812];
 * LGP-5151-009).
 *
 * Vier Regeln erkennen an einer Momentaufnahme, dass ihre Steuerdaten nicht zueinander passen: R14 (Steuer ohne
 * Aufschluesselung), R16 (ein negativer Posten der Aufteilung), R15 (die Aufteilung ergibt nicht die Bestellung) und
 * R19 (der Satz einer Steuerzeile widerspricht Steuer und Netto). Seit dem 17.10.2026 eine fuenfte ([830],
 * LGP-7030-015): R29 (der Steuersatz eines anderen Staats auf einer Lieferung, die dort nicht ankommt). Bis zum
 * 16.10.2026 hielten die ersten vier den Monat rot und ohne
 * Freigabe an, und ihr Rat war „Oeffnen Sie die Bestellung und pruefen Sie …“ - in eine bezahlte, abgeschlossene
 * Bestellung, die WooCommerce nicht mehr bearbeiten laesst. Der einzige Weg heraus war, sie auf „In Wartestellung“ zu
 * setzen, neu zu berechnen (mit den HEUTIGEN Steuersaetzen) und wieder abzuschliessen: Der Kaeufer bekam die
 * Abschlussmail ein zweites Mal, das Rechnungsmodul stellte eine neue Rechnung mit heutigem Datum aus, und ein
 * abgerechneter Beleg war veraendert (GoBD Rz. 58 f., Beispiel 4).
 *
 * Jetzt bucht eine solche Bestellung nie - wie eine Bestellung in fremder Waehrung ([773] F1) - und ihre Erstattungen
 * ebenso. Der Monatsstand listet sie (`datenfehler`), die Regel haelt den Monat an, bis der Haendler ihn bewusst ohne sie
 * freigibt, und das Begleitblatt nennt sie mit Betrag und Grund, damit die Kanzlei sie einzeln bucht.
 *
 * Rein, und die EINE Stelle, an der die Bedingungen stehen: Die Pruefliste baut ihre Saetze aus denselben
 * Antworten, mit denen der Lauf entscheidet, was gebucht wird. Zwei Fassungen derselben Bedingung waeren die Bauart,
 * aus der A1-02 entstand.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

use Saldofest\Extf\EuCountries;
use Saldofest\Extf\LinePipeline;
use Saldofest\Extf\Steuerland;

defined( 'ABSPATH' ) || exit;

/**
 * Die Datenfehler einer Bestellung.
 */
final class Datenfehler {

	/**
	 * Die Regeln - in der Reihenfolge, in der sie den EINEN Grund stellen, den das Begleitblatt je Bestellung nennt:
	 * Ohne Steuerzeilen (R14) laesst sich keine andere Frage stellen, ein negativer Posten (R16) erklaert eine falsche
	 * Summe (R15), und ein falscher Satz (R19) ist erst die Frage einer Aufteilung, die aufgeht. Wessen Steuer ein Satz
	 * ist (R29), fragt erst ein Satz, der zu seiner Steuer passt.
	 *
	 * Der Dienst haelt dieselbe Liste (`DATENFEHLER_REGELN` in `saas/lib/monatsstand/draht.ts`): Der Draht nimmt nur
	 * diese Regeln an, und `saas/tests/checklist-parity.test.ts` haelt beide gleich.
	 *
	 * @var array<int, string>
	 */
	public const REGELN = array( 'R14', 'R16', 'R15', 'R19', 'R29' );

	/**
	 * Ab wann ein Satz ein Satz ist - dieselbe Schranke wie `LinePipeline::RATE_EPSILON`, an der die Kontenwahl misst.
	 */
	private const SATZ_EPSILON = 0.001;

	/**
	 * R14: Steuer ohne Aufschluesselung nach Steuersaetzen.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 */
	public static function r14( array $order ): bool {
		return (int) $order['total_tax_cents'] > 0 && array() === (array) $order['tax_lines'];
	}

	/**
	 * R16: der erste negative Posten der Aufteilung - Betrag und Satz -, oder null.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 * @return array{betrag: int, satz: float}|null
	 */
	public static function r16( array $order ): ?array {
		foreach ( (array) $order['tax_lines'] as $line ) {
			$betrag = LinePipeline::tax_line_amount( (array) $line );
			if ( $betrag < 0 ) {
				return array(
					'betrag' => $betrag,
					'satz'   => isset( $line['rate_percent'] ) ? (float) $line['rate_percent'] : 0.0,
				);
			}
		}
		return null;
	}

	/**
	 * R15: Die Aufteilung ergibt nicht die Bestellung - Summe oder Steuer, jenseits der Rundungsgrenze ([809]) -, oder
	 * null. Eine Bestellung ohne Steuerzeilen fragt R14, ein unlesbarer Betrag die Pipeline selbst.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 * @return array{summe: int, ziel: int, steuer: int, summe_weicht_ab: bool, steuer_weicht_ab: bool}|null
	 */
	public static function r15( array $order ): ?array {
		if ( array() === (array) $order['tax_lines'] ) {
			return null;
		}
		$sums = LinePipeline::breakdown_sums( $order );
		if ( null === $sums ) {
			return null;
		}
		// Paket 3 ([801]): Das Ziel ist die Bestellsumme ohne verkaufte Mehrzweck-Gutscheine und mit dem, was eine
		// Geschenkkarte bezahlt hat (`LinePipeline::aufteilungsziel()`) - ohne Gutschein die Bestellsumme.
		$ziel             = LinePipeline::aufteilungsziel( $order );
		$steuer_weicht_ab = Checklist::steuer_weicht_ab( $order, $sums['tax_cents'] );
		if ( $sums['gross_cents'] === $ziel && ! $steuer_weicht_ab ) {
			return null;
		}
		return array(
			'summe'            => $sums['gross_cents'],
			'ziel'             => $ziel,
			'steuer'           => $sums['tax_cents'],
			'summe_weicht_ab'  => $sums['gross_cents'] !== $ziel,
			'steuer_weicht_ab' => $steuer_weicht_ab,
		);
	}

	/**
	 * R19: die Steuerzeilen, deren Satz nicht zu Steuer und Netto passt (`OrderSnapshots::kontrolle()`, [798] 5).
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 * @return array<int, array<string, mixed>>
	 */
	public static function r19( array $order ): array {
		$falsch = array();
		foreach ( (array) ( $order['tax_kontrolle'] ?? array() ) as $pruefung ) {
			if ( empty( $pruefung['satz_passt'] ) ) {
				$falsch[] = (array) $pruefung;
			}
		}
		return $falsch;
	}

	/**
	 * R29: die erste Steuerzeile, die bucht und den Satz eines anderen Staats traegt, als die Lieferung erreicht - oder
	 * null (Paket 3, [830]; LGP-7030-015, LGP-0205-017).
	 *
	 * WARUM ES EIN DATENFEHLER IST. Seit [805] weiss die Kontenwahl, wessen Steuer ein Satz ist (`rate_country`, aus der
	 * Steuertabelle von WooCommerce): 20 % von AT auf einer Lieferung nach Deutschland ist oesterreichische Steuer auf
	 * einem Umsatz, der in Deutschland steuerbar ist - meist rechnet der Shop nach der Rechnungsanschrift. Eine
	 * eingetragene Erloeszeile mit derselben Zahl waere die stille Fehlbuchung; bis hierher hielt die Kontenwahl den Monat
	 * deshalb mit R1 `steuerland_abweichend` an. Einen Ausweg hatte das nicht: Die Bestellung ist bezahlt und
	 * abgeschlossen, WooCommerce laesst sie nicht mehr bearbeiten, und ein Neuberechnen veraendert einen abgerechneten
	 * Beleg ([812]). Welche Steuer geschuldet ist, entscheidet die Kanzlei - mit der Rechnung in der Hand. Wie die vier
	 * anderen bucht eine solche Bestellung nie, die Regel haelt den Monat an, bis er bewusst ohne sie freigegeben ist, und
	 * das Blatt nennt sie.
	 *
	 * DIESELBE FRAGE WIE DIE KONTENWAHL (`LinePipeline::revenue_account()`): ein Satz mit einem Land, das nicht
	 * Deutschland ist, und nicht null; eine Lieferung, die nicht ins Drittland geht (dort ist fremde Steuer auslaendische
	 * Steuer und bucht auf ihr eigenes Konto); und das Land des Satzes gehoert nicht zum Steuergebiet der Lieferung
	 * (`Steuerland::gehoert_zu()` - ein britischer Satz in Nordirland, ein franzoesischer in Monaco passen). Gefragt werden
	 * nur Zeilen, die buchen (`LinePipeline::tax_line_books()`), wie die Kontenwahl sie fragt. `R29GleichlaufTest` haelt
	 * beide Antworten ueber ein Raster von Laendern und Saetzen gleich.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 * @return array{satz: float, steuerland: string, ziel: string}|null
	 */
	public static function r29( array $order ): ?array {
		$ziel = EuCountries::destination( $order );
		if ( EuCountries::is_third_country( $ziel ) ) {
			return null;
		}
		foreach ( (array) $order['tax_lines'] as $line ) {
			$line = (array) $line;
			if ( ! LinePipeline::tax_line_books( $line ) ) {
				continue;
			}
			$satz       = (float) ( $line['rate_percent'] ?? 0.0 );
			$steuerland = strtoupper( trim( (string) ( $line['rate_country'] ?? '' ) ) );
			if ( '' === $steuerland || EuCountries::HOME === $steuerland || abs( $satz ) < self::SATZ_EPSILON ) {
				continue;
			}
			if ( ! Steuerland::gehoert_zu( $steuerland, $ziel ) ) {
				return array(
					'satz'       => $satz,
					'steuerland' => $steuerland,
					'ziel'       => $ziel,
				);
			}
		}
		return null;
	}

	/**
	 * Welche der Regeln eine Bestellung verletzt, in der Reihenfolge von `REGELN`.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 * @return array<int, string>
	 */
	public static function von( array $order ): array {
		$regeln = array();
		if ( self::r14( $order ) ) {
			$regeln[] = 'R14';
		}
		if ( null !== self::r16( $order ) ) {
			$regeln[] = 'R16';
		}
		if ( null !== self::r15( $order ) ) {
			$regeln[] = 'R15';
		}
		if ( array() !== self::r19( $order ) ) {
			$regeln[] = 'R19';
		}
		if ( null !== self::r29( $order ) ) {
			$regeln[] = 'R29';
		}
		return $regeln;
	}

	/**
	 * Der eine Grund, unter dem die Bestellung auf dem Begleitblatt steht - oder null, wenn ihre Daten stimmen.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 */
	public static function erste( array $order ): ?string {
		return self::von( $order )[0] ?? null;
	}

	/**
	 * Ob der Stapel eine Bestellung bucht: in Euro ([773] F1) und ohne Datenfehler ([812]). Eine Stelle fuer den Lauf,
	 * die Zusammenfuehrung und den Export - der Stapel bucht genau, was der Monatsstand rechnet.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 */
	public static function bucht( array $order ): bool {
		return 'EUR' === (string) $order['currency'] && null === self::erste( $order );
	}

	/**
	 * Der Grund in wenigen Worten - fuer den Satz einer Erstattung, deren Bestellung den Fehler traegt. Die Bestellung
	 * kann in einem frueheren Monat liegen; dann steht in diesem keine Zeile, die den Fehler naeher beschreibt.
	 *
	 * LGP-0222-025 (Paket 3, [823]): in den Woertern der Bestellung - Artikel, Versand, Gebuehren -, nicht „Posten der
	 * Aufteilung nach Steuersaetzen“, das kein Bildschirm zeigt.
	 *
	 * @param string $regel Eine Regel aus `REGELN`.
	 */
	public static function kurz( string $regel ): string {
		switch ( $regel ) {
			case 'R14':
				return __( 'Steuern ohne Aufschlüsselung nach Steuersätzen', 'saldofest' );
			case 'R16':
				return __( 'Artikel, Versand und Gebühren eines Steuersatzes ergeben einen negativen Betrag', 'saldofest' );
			case 'R15':
				return __( 'Artikel, Versand und Gebühren ergeben mit ihrer Steuer nicht die Summen der Bestellung', 'saldofest' );
			case 'R29':
				return __( 'der Steuersatz gehört zu einem anderen Staat als dem Lieferland', 'saldofest' );
			default:
				return __( 'der Steuersatz passt nicht zur Steuer', 'saldofest' );
		}
	}
}
