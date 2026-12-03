<?php
/**
 * Die Erloese je Konto, wie DATEV sie nach dem Import zeigt (Paket 3, DECISIONS [824]; LGP-0206-009, LGP-0223-009,
 * LGP-0428-008).
 *
 * Der Summenblock des Begleitblatts nennt den Umsatz je Prozentzahl, brutto und nur aus Bestellungen: „Umsatz brutto
 * 0,00 %“ warf innergemeinschaftliche Lieferungen, Ausfuhren und Inlands-Nullsatz zusammen, ein auslaendischer
 * OSS-Satz, der zahlengleich mit einem deutschen ist, stand in der Zeile des Inlandsumsatzes, und die Erstattungen
 * standen als eine Summe ohne Satz daneben. Die Zahlen, gegen die eine Kanzlei nach dem Import wirklich abstimmt - je
 * Erloeskonto das Netto und die Steuer, die DATEV aus den Automatikkonten rechnet -, standen nirgends.
 *
 * Diese Klasse rechnet sie aus den Buchungszeilen selbst - aus genau dem, was die Datei traegt: je Gegenkonto (bei
 * OSS-Zeilen je Land und Satz aus den Feldern 40/41) der Umsatz (Soll), die Erstattungen (Haben), die Umsatzsteuer, wie
 * DATEV sie Zeile fuer Zeile aus dem Brutto rechnet (`SteuerJeSatz::datev_steuer()`), und das Netto als Rest. Der Satz
 * einer Inlandszeile ist der des Automatikkontos laut Erloeskontenzuordnung; eine OSS-Zeile traegt ihren in Feld 41;
 * alles andere (igL, Ausfuhr, Inland 0 %, sonstige Leistungen) hat keine Steuer. Keine Erloese sind die Zeilen auf dem
 * Gutscheinkonto ([801]) und auf dem Konto der auslaendischen Steuer ([805]).
 *
 * Gerechnet wird nur hier, im Plugin ([774], ein Rechner); der Monatsstand traegt das Ergebnis (`blatt.erloese_je_konto`),
 * beide Begleitblaetter drucken es nur. Ein Sammler statt einer Liste: Der Monatsstand liest die Zeilen eines Laufs als
 * Strom (`Lauf::zeilen()`), in derselben Schleife wie die Erloes-Invariante - hunderttausend Zeilen passen nicht
 * zweimal in den Speicher.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

use Saldofest\Extf\BookingLine;

/**
 * Umsatz, Erstattungen und Steuer je Erloeskonto.
 */
final class ErloeseJeKonto {

	/** Ein Satz unter dieser Grenze ist 0 % - dieselbe Grenze wie in `LinePipeline`. */
	private const NULLSATZ = 0.001;

	/**
	 * Gegenkonten, die keine Erloese sind: Gutscheinkonto und Konto der auslaendischen Steuer.
	 *
	 * @var array<int, int>
	 */
	private array $keine;

	/**
	 * Automatikkonto => sein Satz, aus der Erloeskontenzuordnung.
	 *
	 * @var array<int, float>
	 */
	private array $saetze = array();

	/**
	 * Je Konto, Land und Satz die Summen bisher.
	 *
	 * @var array<string, array{konto: int, land: string|null, satz: string|null, umsatz: int, erstattungen: int, steuer: int}>
	 */
	private array $je = array();

	/**
	 * Ein Sammler fuer die Zeilen eines Laufs.
	 *
	 * @param array<string, mixed> $settings Die Einstellungen des Laufs: `revenue_accounts` (Satz => Automatikkonto, und
	 *                                       sein Erloesschmaelerungskonto), `voucher_account`, `foreign_tax_account`.
	 */
	public function __construct( array $settings ) {
		$keine       = array_filter(
			array( $settings['voucher_account'] ?? null, $settings['foreign_tax_account'] ?? null ),
			static fn( $konto ): bool => is_numeric( $konto )
		);
		$this->keine = array_values( array_map( 'intval', $keine ) );
		foreach ( (array) ( $settings['revenue_accounts'] ?? array() ) as $eintrag ) {
			$satz = (float) ( $eintrag['rate'] ?? 0 );
			// Paket 3 (LGP-5158-002, [829]): das Erloesschmaelerungskonto des Satzes ist ein Automatikkonto desselben Satzes -
			// die Erstattungen darauf rechnet DATEV mit ihm.
			foreach ( array( $eintrag['account'] ?? null, $eintrag['refund_account'] ?? null ) as $konto ) {
				// Das erste Vorkommen gilt - ein Automatikkonto hat einen Satz.
				if ( abs( $satz ) >= self::NULLSATZ && is_numeric( $konto ) && ! isset( $this->saetze[ (int) $konto ] ) ) {
					$this->saetze[ (int) $konto ] = $satz;
				}
			}
		}
	}

	/**
	 * Die Erloese einer Liste von Zeilen auf einmal.
	 *
	 * @param array<string, mixed> $settings Einstellungen (siehe Konstruktor).
	 * @param iterable             $zeilen   Die Buchungszeilen des Stapels.
	 * @return array<int, array{konto: int, land: string|null, satz: string|null, umsatz: int, erstattungen: int, steuer: int}>
	 *
	 * @phpstan-param iterable<int, BookingLine> $zeilen
	 */
	public static function rechnen( array $settings, iterable $zeilen ): array {
		$sammler = new self( $settings );
		foreach ( $zeilen as $zeile ) {
			$sammler->zeile( $zeile );
		}
		return $sammler->ergebnis();
	}

	/**
	 * Eine Buchungszeile zu ihrem Konto addieren - oder uebergehen, wenn ihr Gegenkonto kein Erloes ist.
	 *
	 * @param BookingLine $zeile Die Zeile.
	 */
	public function zeile( BookingLine $zeile ): void {
		if ( in_array( $zeile->contra_account, $this->keine, true ) ) {
			return;
		}
		$oss    = null !== $zeile->eu_rate && null !== $zeile->eu_country;
		$satz   = $oss ? (float) $zeile->eu_rate : (float) ( $this->saetze[ $zeile->contra_account ] ?? 0.0 );
		$land   = $oss ? strtoupper( (string) $zeile->eu_country ) : null;
		$text   = $oss ? str_replace( ',', '.', CompanionSheet::format_rate( $satz ) ) : null;
		$haben  = 'H' === $zeile->debit_credit;
		$brutto = ( $haben ? -1 : 1 ) * $zeile->amount_cents;
		$key    = sprintf( '%012d %s %s', $zeile->contra_account, (string) $land, null === $text ? '' : sprintf( '%012.4f', (float) $text ) );
		if ( ! isset( $this->je[ $key ] ) ) {
			$this->je[ $key ] = array(
				'konto'        => $zeile->contra_account,
				'land'         => $land,
				'satz'         => $text,
				'umsatz'       => 0,
				'erstattungen' => 0,
				'steuer'       => 0,
			);
		}
		$this->je[ $key ][ $haben ? 'erstattungen' : 'umsatz' ] += $zeile->amount_cents;
		$this->je[ $key ]['steuer']                             += abs( $satz ) < self::NULLSATZ ? 0 : SteuerJeSatz::datev_steuer( $brutto, $satz );
	}

	/**
	 * Die Summen - aufsteigend nach dem Konto, dann nach Land und Satz.
	 *
	 * @return array<int, array{konto: int, land: string|null, satz: string|null, umsatz: int, erstattungen: int, steuer: int}>
	 */
	public function ergebnis(): array {
		$je = $this->je;
		ksort( $je, SORT_STRING );
		return array_values( $je );
	}
}
