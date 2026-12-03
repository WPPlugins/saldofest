<?php
/**
 * Die Umsatzsteuer je Steuersatz, wie DATEV sie aus den Buchungszeilen rechnet - neben der Steuer der Bestellungen
 * (Paket 3, DECISIONS [797] 2 und [811]; LGP-5156-001, LGP-0285-002, LGP-0292-006).
 *
 * Der Stapel bucht je Bestellung und Satz EINE Zeile: das Brutto auf das Automatikkonto des Satzes, ohne BU-Schluessel
 * (Blaupause 5.3). Einen Steuerbetrag traegt das DATEV-Format nicht; DATEV rechnet ihn aus dem Brutto jeder Zeile
 * (Brutto × Satz / (100 + Satz), kaufmaennisch gerundet). WooCommerce rundet die Steuer dagegen je Position - bei
 * Nettopreisen mit vielen Positionen weist die Rechnung einer Bestellung bis zu einigen Cent mehr Steuer aus, als DATEV
 * aus der Zeile bucht (0285-B5a: 130,57 gegen 130,44 €). Bis zum 16.10.2026 verglich kein Teil von Saldofest beide
 * Betraege, und das Begleitblatt sagte, die Werte von WooCommerce wuerden „nicht neu berechnet“.
 *
 * [797] 2 entscheidet: offenlegen, nicht korrigieren - keine Korrekturzeilen mit BU 40. Diese Klasse rechnet die
 * Offenlegung, und zwar NUR hier, im Plugin ([774], ein Rechner): je Satz das Brutto der Zeilen auf Automatikkonten,
 * die Steuer, die DATEV daraus rechnet, und die Steuer der Bestellungen. Erstattungen mindern beide Seiten. Der
 * Monatsstand traegt das Ergebnis (`blatt.steuer_je_satz`), beide Begleitblaetter drucken es nur.
 *
 * Gezaehlt wird, was DATEV wirklich ausrechnet: Zeilen ueber einem Satz groesser null auf einem Erloeskonto mit
 * Automatik - die Inlandserloese und die OSS-Zeilen (Schluessel 240/250 mit dem Satz in Feld 41). Nicht gezaehlt
 * werden 0-%-Zeilen, Gutscheine und die auslaendische Steuer ins Drittland ([805]): Dort bucht der Erloes netto und die
 * fremde Steuer auf ein eigenes Konto, DATEV rechnet nichts.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

use Saldofest\Extf\LinePipeline;
use Saldofest\Extf\PipelineException;
use Saldofest\Extf\TextRules;

/**
 * Brutto, DATEV-Steuer und Steuer der Bestellungen je Satz.
 */
final class SteuerJeSatz {

	/** Ein Satz unter dieser Grenze ist 0 % - dieselbe Grenze wie in `LinePipeline`. */
	private const NULLSATZ = 0.001;

	/**
	 * Die Steuer, die DATEV aus dem Bruttobetrag EINER Buchungszeile auf einem Automatikkonto rechnet.
	 *
	 * Brutto × Satz / (100 + Satz), kaufmaennisch gerundet (ab der halben Stelle von null weg, UStAE 14.5 Abs. 20) -
	 * dieselbe Regel, die beide Schreiber fuer jede Rundung nehmen (`TextRules::round_half_away_from_zero()`). Eine
	 * Haben-Zeile hat negatives Brutto und negative Steuer; die Regel ist symmetrisch.
	 *
	 * @param int   $brutto Bruttobetrag der Zeile in Cent, mit Vorzeichen (Soll positiv, Haben negativ).
	 * @param float $satz   Steuersatz in Prozent.
	 */
	public static function datev_steuer( int $brutto, float $satz ): int {
		if ( abs( $satz ) < self::NULLSATZ ) {
			return 0;
		}
		return TextRules::round_half_away_from_zero( $brutto * $satz / ( 100 + $satz ) );
	}

	/**
	 * Die Offenlegung eines Monats - je Satz, absteigend nach dem Satz.
	 *
	 * @param array<string, mixed>             $settings Die Einstellungen des Laufs (sie entscheiden das Konto einer Zeile).
	 * @param iterable                         $orders   Die gebuchten Bestellungen in Euro (Momentaufnahmen).
	 * @param iterable                         $refunds  Die Erstattungen, die der Stapel bucht - je Erstattung und Satz ein Eintrag (`OrderSnapshots::refund_parts()`).
	 * @param array<int, array<string, mixed>> $eltern   Kennung der Bestellung => ihre Momentaufnahme, fuer jede Erstattung.
	 * @return array<int, array{satz: string, brutto: int, steuer_datev: int, steuer_shop: int}>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 * @phpstan-param iterable<int, array<string, mixed>> $refunds
	 */
	public static function rechnen( array $settings, iterable $orders, iterable $refunds, array $eltern ): array {
		$pipeline = new LinePipeline();
		$je       = array();
		foreach ( $orders as $order ) {
			if ( ! LinePipeline::wird_gebucht( $order ) ) {
				continue;
			}
			foreach ( (array) ( $order['tax_lines'] ?? array() ) as $tax_line ) {
				$satz   = (float) $tax_line['rate_percent'];
				$steuer = (int) $tax_line['tax_total_cents'];
				$brutto = (int) $tax_line['taxable_net_cents'] + $steuer;
				// Dieselbe Frage wie `LinePipeline::order_lines()`: das Land des Satzes, wie die Zeile es traegt.
				if ( 0 === $brutto || ! self::automatik( $pipeline, $settings, $order, $satz, (string) ( $tax_line['rate_country'] ?? '' ) ) ) {
					continue;
				}
				self::addiere( $je, $satz, $brutto, $steuer );
			}
		}
		foreach ( $refunds as $refund ) {
			// Die Erstattung eines verkauften Mehrzweck-Gutscheins bucht gegen das Gutscheinkonto - kein Umsatz ([801]).
			if ( true === ( $refund['gutschein'] ?? false ) ) {
				continue;
			}
			$eltern_teil = $eltern[ (int) ( $refund['parent_order_id'] ?? 0 ) ] ?? null;
			$betrag      = (int) $refund['amount_cents'];
			$satz        = (float) $refund['rate_percent'];
			// Wie `LinePipeline::refund_line()`: das Land des Satzes aus den Steuerzeilen der Bestellung.
			if ( null === $eltern_teil || 0 === $betrag || ! self::automatik( $pipeline, $settings, $eltern_teil, $satz, null ) ) {
				continue;
			}
			self::addiere( $je, $satz, -$betrag, 0 - (int) ( $refund['tax_cents'] ?? 0 ) );
		}
		uksort( $je, static fn ( $a, $b ): int => (float) $b <=> (float) $a );
		return array_values( $je );
	}

	/**
	 * Ob DATEV die Steuer dieser Zeile aus ihrem Brutto rechnet: ein Satz ueber null auf einem Erloeskonto mit Automatik.
	 *
	 * Gefragt wird genau die Stelle, die das Konto der Zeile bestimmt (`LinePipeline::revenue_account()`). Hat sie kein
	 * Konto, entsteht gar keine Zeile - der Monat haelt mit R1 an, und hier zaehlt nichts. Die auslaendische Steuer ins
	 * Drittland (`fremdsteuer`) bucht der Stapel netto und ohne Automatik ([805]).
	 *
	 * @param LinePipeline         $pipeline Die Pipeline.
	 * @param array<string, mixed> $settings Einstellungen.
	 * @param array<string, mixed> $order    Die Bestellung (bei einer Erstattung ihre Elternbestellung).
	 * @param float                $satz     Steuersatz in Prozent.
	 * @param string|null          $land     Land des Satzes, wie die Zeile es traegt; null fragt die Bestellung.
	 */
	private static function automatik( LinePipeline $pipeline, array $settings, array $order, float $satz, ?string $land ): bool {
		if ( abs( $satz ) < self::NULLSATZ ) {
			return false;
		}
		try {
			$konto = $pipeline->revenue_account( $settings, $order, $satz, $land );
		} catch ( PipelineException $kein_konto ) {
			return false;
		}
		return ! isset( $konto['fremdsteuer'] );
	}

	/**
	 * Eine Zeile zu ihrem Satz addieren.
	 *
	 * @param array<string, array{satz: string, brutto: int, steuer_datev: int, steuer_shop: int}> $je     Je Satz (Schluessel: der Satz als Text).
	 * @param float                                                                                $satz   Steuersatz in Prozent.
	 * @param int                                                                                  $brutto Brutto der Zeile, mit Vorzeichen.
	 * @param int                                                                                  $steuer Steuer der Bestellung bzw. Erstattung, mit Vorzeichen.
	 */
	private static function addiere( array &$je, float $satz, int $brutto, int $steuer ): void {
		// Der Satz als Text, wie der Monatsstand ihn auf dem Draht traegt („19.00“): kein Gleitkomma im Schluessel.
		$text = str_replace( ',', '.', CompanionSheet::format_rate( $satz ) );
		if ( ! isset( $je[ $text ] ) ) {
			$je[ $text ] = array(
				'satz'         => $text,
				'brutto'       => 0,
				'steuer_datev' => 0,
				'steuer_shop'  => 0,
			);
		}
		$je[ $text ]['brutto']       += $brutto;
		$je[ $text ]['steuer_datev'] += self::datev_steuer( $brutto, $satz );
		$je[ $text ]['steuer_shop']  += $steuer;
	}
}
