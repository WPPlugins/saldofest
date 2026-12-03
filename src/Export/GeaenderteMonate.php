<?php
/**
 * Exportierte Monate, die sich seit ihrem Lauf geaendert haben - fuer jeden Monat, nicht nur den gewaehlten (Paket 3,
 * [821]; LGP-0222-006).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Welche exportierten Monate G11 traegt - billig genug fuer jeden Blick auf den Export-Reiter und die Erinnerung.
 *
 * WARUM ES DIESE KLASSE GIBT. G11 („Dieser Monat wurde bereits als Lauf 1 exportiert; seither haben sich die
 * Bestellungen geändert …“) entstand nur in der Vorschau des Monats, den der Haendler gerade gewaehlt hatte. Beim
 * naechsten Export ist der neue Monat gewaehlt; der alte wird nie wieder aufgerufen. Die Liste „Frühere Exporte“ sagte
 * bewusst nichts dazu („one click away“), die Monatserinnerung fragte nur „noch kein Lauf“. Ein exportierter Monat, den
 * eine Stornierung oder eine Korrektur danach aendert, meldete sich damit nirgends - und die Kanzlei buchte weiter den
 * alten Stapel. Seit [800] bucht eine Vorkasse im Monat ihrer Zahlung; geaendert wird ein exportierter Monat seither vor
 * allem durch Storno und Korrektur, und genau dann ist ein neuer Lauf - oder die Kanzlei - gefragt.
 *
 * WIE ES BILLIG BLEIBT. Gerechnet wird kein Monat. Gefragt wird je exportiertem Monat im Fenster der Auswahl (24
 * Monate) der fertige Monatsstand: Steht er und ist er aktuell (`Monatsstand::stehendes_e()`, eine Abfrage fuer den
 * Lauf, zwei fuer den Abdruck, eine fuer Teil E), vergleicht dieselbe Frage wie G11 seine Grundlage mit der des neuesten
 * Laufs (`ExportsRepo::drift_since_export()`). Ist er veraltet, wird er im Hintergrund nachgerechnet (`Antrieb`), und
 * der Monat zaehlt erst, wenn er steht - eine Meldung, die raet, waere eine falsche Meldung ([810]). Die Antwort liegt
 * eine Stunde im Zwischenspeicher; ein neuer Lauf und ein fertig gerechneter Stand loeschen sie.
 */
final class GeaenderteMonate {

	/** Der Zwischenspeicher der Antwort. */
	public const TRANSIENT = 'saldofest_geaenderte_monate';

	/**
	 * Die exportierten Monate, deren Grundlage sich seit ihrem neuesten Lauf geaendert hat - neueste zuerst.
	 *
	 * @return array<int, array{period: string, run_number: int}>
	 */
	public static function liste(): array {
		$gemerkt = get_transient( self::TRANSIENT );
		if ( is_array( $gemerkt ) ) {
			return $gemerkt;
		}
		$monate  = ExportService::selectable_months();
		$laeufe  = ExportsRepo::neueste_laeufe_seit( (string) end( $monate ) );
		$antwort = self::aus(
			$laeufe,
			static function ( string $period ): ?array {
				$e = \Saldofest\Monatsstand\Monatsstand::stehendes_e( $period );
				return null === $e ? null : (array) ( $e['source'] ?? array() );
			}
		);
		// Im Hintergrund nachrechnen, was nicht steht - ohne Konto: Mit einem verbundenen Shop schliesst die
		// Saldofest-App ab, und ein Stand eines alten Monats ginge sonst an sie (`Hochlader`).
		if ( ! \Saldofest\Sync\Connection::connected() ) {
			foreach ( $antwort['offen'] as $period ) {
				\Saldofest\Monatsstand\Antrieb::einplanen( $period );
			}
		}
		set_transient( self::TRANSIENT, $antwort['geaendert'], HOUR_IN_SECONDS );
		return $antwort['geaendert'];
	}

	/**
	 * Rein: die geaenderten Monate und die, in deren neuestem Lauf eine danach stornierte Rechnung steht - fuer die
	 * Erinnerung in der Verwaltung (Paket 3, [827] 5, [830]; LGP-7030-033, LGP-5152-018).
	 *
	 * Ein Storno aendert weder Anzahl noch Erstattungen noch Summe eines Monats - die drei Zahlen, nach denen `aus()`
	 * fragt. Seit [827] gilt der Monat trotzdem als geaendert: G11 steht, der Kopf des Export-Reiters nennt Rechnung und
	 * Stornorechnung, „Frühere Exporte“ sagt es. Nur die Erinnerung auf den uebrigen Seiten der Verwaltung zaehlte den
	 * Fall nicht - wer den Export-Reiter nicht oeffnete, erfuhr nie, dass die Kanzlei einen Stapel mit einer aufgehobenen
	 * Rechnung hat. Neueste zuerst, jeder Monat einmal, mit dem Lauf, auf den sich der Storno bezieht.
	 *
	 * @param array<int, array{period: string, run_number: int}> $geaendert `liste()`.
	 * @param array<int, array<string, mixed>>                   $stornos   `Archiv\StornoNachExport::liste()`.
	 * @return array<int, array{period: string, run_number: int}>
	 */
	public static function mit_stornos( array $geaendert, array $stornos ): array {
		$je_monat = array();
		foreach ( array_merge( $geaendert, $stornos ) as $eintrag ) {
			$period = (string) ( $eintrag['period'] ?? '' );
			if ( '' === $period || isset( $je_monat[ $period ] ) ) {
				continue;
			}
			$je_monat[ $period ] = array(
				'period'     => $period,
				'run_number' => (int) ( $eintrag['run_number'] ?? 0 ),
			);
		}
		krsort( $je_monat );
		return array_values( $je_monat );
	}

	/**
	 * Die Antwort vergessen - nach einem neuen Lauf und nach einem fertig gerechneten Stand.
	 */
	public static function vergessen(): void {
		delete_transient( self::TRANSIENT );
	}

	/**
	 * Rein: aus den neuesten Laeufen und der Grundlage, die der fertige Stand jetzt nennt, die geaenderten Monate - und
	 * die, deren Stand erst gerechnet werden muss.
	 *
	 * Dieselbe Frage wie G11 (`Checklist::mit_drift()`): Anzahl der Bestellungen, Anzahl der Erstattungen und Bruttosumme
	 * der Grundlage, die der Lauf festhielt, gegen die von jetzt. Ein Lauf von vor diesen Zahlen (A1-03) zaehlt nicht.
	 *
	 * @param array<int, array<string, mixed>> $laeufe Je Monat der neueste Lauf: period, run_number, source_order_count,
	 *                                                 source_refund_count, source_sum_cents.
	 * @param callable                         $jetzt  fn( string $period ): ?array - die Grundlage des fertigen,
	 *                                                 aktuellen Stands, oder null, wenn keiner steht.
	 * @return array{geaendert: array<int, array{period: string, run_number: int}>, offen: array<int, string>}
	 */
	public static function aus( array $laeufe, callable $jetzt ): array {
		$geaendert = array();
		$offen     = array();
		foreach ( $laeufe as $lauf ) {
			if ( null === ( $lauf['source_order_count'] ?? null ) ) {
				continue;
			}
			$period = (string) $lauf['period'];
			$quelle = $jetzt( $period );
			if ( null === $quelle ) {
				$offen[] = $period;
				continue;
			}
			$vorher  = array(
				'order_count'     => (int) $lauf['source_order_count'],
				'refund_count'    => (int) $lauf['source_refund_count'],
				'sum_total_cents' => (int) $lauf['source_sum_cents'],
			);
			$nachher = array(
				'order_count'     => (int) ( $quelle['order_count'] ?? 0 ),
				'refund_count'    => (int) ( $quelle['refund_count'] ?? 0 ),
				'sum_total_cents' => (int) ( $quelle['sum_total_cents'] ?? 0 ),
			);
			if ( $vorher !== $nachher ) {
				$geaendert[] = array(
					'period'     => $period,
					'run_number' => (int) $lauf['run_number'],
				);
			}
		}
		return array(
			'geaendert' => $geaendert,
			'offen'     => $offen,
		);
	}
}
