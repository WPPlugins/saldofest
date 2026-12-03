<?php
/**
 * Die Zusammenfuehrung eines Laufs (Paket 2, DECISIONS [753], Bauplan 3.4).
 *
 * Was der heutige Export in `run_locked()` nach dem Lesen tut, hier aus den Seiten: die Pruefliste mit DEMSELBEN Code
 * (`Checklist::run()` bekommt Folgen aus der Teiltabelle statt Felder), die Freigabe, die Erstattungszeilen in
 * Buchungsreihenfolge, die Erloes-Invariante aus Summen. Im Speicher liegt immer nur eine Seite - und die Erstattungen
 * mit ihren Eltern, weil ihr Platz von der Sortierung aller Erstattungen abhaengt.
 *
 * Fremdwaehrung bucht nie (Schritt 6.1, DECISIONS [773], F1): Bestellungen in fremder Waehrung fallen vor der
 * Zeilenerzeugung heraus, ihre Erstattungen aus jedem Monat sammelt `refund_parts()` in einer eigenen Liste. Die
 * Freigabe (R6) aendert keine Zeile mehr, sie oeffnet nur die Sperre. Bis zum 13.10.2026 nahm sie die Bestellungen erst
 * heraus - eine Freigabe im Plugin aenderte den Stand, eine in der App nicht -, und eine Erstattung in einem spaeteren
 * Monat wurde als Euro gebucht (LGP-5151-003).
 *
 * Paket 3 ([812], LGP-5151-009): Eine Bestellung mit Datenfehler im Shop (`Datenfehler::REGELN`) bucht ebenso wenig, und ihre
 * Erstattungen aus jedem Monat stehen in einer siebten Liste. Die Regel haelt den Monat an, bis der Haendler ihn bewusst
 * ohne sie freigibt; die Zeilen der uebrigen Bestellungen traegt der Stand trotzdem.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

use Saldofest\Checks\Checklist;
use Saldofest\Checks\Datenfehler;
use Saldofest\Export\ExportWaivers;
use Saldofest\Export\OrderSnapshots;
use Saldofest\Extf\LinePipeline;
use Saldofest\Extf\PipelineException;

/**
 * Seiten zu einem Monat.
 */
final class Zusammenfuehrung {

	/**
	 * Zusammenfuehren. Laeuft im Riegel des Lauf-Schritts Z.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param string $period  JJJJ-MM.
	 * @return array<string, mixed> Das Ergebnis, abgelegt als Teil E.
	 */
	public static function ausfuehren( string $lauf_id, string $period ): array {
		$settings = \Saldofest\Settings::all();
		$orders   = new TeilFolge( $lauf_id, 'O', 'snapshots' );
		$refunds  = array(
			'refunds'         => new TeilFolge( $lauf_id, 'R', 'refunds' ),
			'unassignable'    => new TeilFolge( $lauf_id, 'R', 'unassignable' ),
			'unbooked_parent' => new TeilFolge( $lauf_id, 'R', 'unbooked_parent' ),
			'deltas'          => new TeilFolge( $lauf_id, 'R', 'deltas' ),
			'orphaned'        => new TeilFolge( $lauf_id, 'R', 'orphaned' ),
		);
		$context  = new TeilFolge( $lauf_id, 'R', 'kontext', null, 'woo_order_id' );

		// Jede Regel ausser R6 urteilt ueber das, was gebucht wird (`Checklist::run()`); R6 sieht alles.
		$findings = Checklist::run(
			$period,
			$settings,
			$orders,
			$refunds['unassignable'],
			$refunds['refunds'],
			null,
			$refunds['unbooked_parent'],
			$context,
			array(
				'open_count'               => OrderSnapshots::open_count( $period ),
				'unnamed'                  => OrderSnapshots::unnamed_status_counts( $period ),
				'undated'                  => self::undatiert( $lauf_id ),
				'fremde_erstattungen'      => self::fremde_erstattungen( $lauf_id ),
				// Paket 3 (LGP-0302-012, LGP-2002-001): was WooCommerce dem Plugin nicht sagt - am Speicher gezaehlt.
				'unterbestellungen'        => Marktplatz::unterbestellungen( $period ),
				'erstattungen_sql'         => Marktplatz::erstattungen( $period ),
				'erstattungen_lauf'        => OrderSnapshots::count_refunds(
					$refunds['refunds'],
					$refunds['unassignable'],
					$refunds['unbooked_parent'],
					$refunds['orphaned'],
					new TeilFolge( $lauf_id, 'R', 'fremdwaehrung' ),
					new TeilFolge( $lauf_id, 'R', 'datenfehler' )
				),
				// Paket 3 ([812]): die Erstattungen zu Bestellungen mit Datenfehler - die Regel der Bestellung nennt sie.
				'datenfehler_erstattungen' => self::datenfehler_je_regel( $lauf_id ),
			)
		);
		// Eine freigebbare Regel sperrt den Export, nie die Zeilen ([773] F1): Fremdwaehrung bucht ohnehin nie, eine
		// Bestellung mit Datenfehler ebenso wenig ([812]), und eine Freigabe in der Saldofest-App muss einen Stand mit Zeilen
		// vorfinden. Bis zum 13.10.2026 trug ein Monat, den nur R6 anhielt, keine Zeile - eine Freigabe im Dienst haette ihn
		// nie abschliessen koennen. Ob der lokale Export laeuft, fragt `ExportService::blocked()` mit den Freigaben des
		// Plugins; der Stand haengt an keiner von ihnen ([777] 4).
		$ergebnis = array(
			'findings'  => $findings,
			'blockiert' => array() !== ExportWaivers::still_blocking( $findings, ExportWaivers::WAIVABLE ),
		);

		// Was gebucht wird: die Bestellungen in Euro ohne Datenfehler (`Datenfehler::bucht()`). Die in fremder Waehrung stehen
		// im Stand als `fremdwaehrung` und auf dem Blatt mit Nummer; R6 haelt den Monat an, bis der Haendler ihn bewusst ohne
		// sie freigibt. Die mit Datenfehler stehen als `datenfehler` im Stand und auf dem Blatt mit Betrag und Grund ([812]).
		$behalten    = new TeilFolge( $lauf_id, 'O', 'snapshots', static fn( array $o ): bool => Datenfehler::bucht( $o ) );
		$ausgenommen = array();
		foreach ( new TeilFolge( $lauf_id, 'O', 'snapshots', static fn( array $o ): bool => 'EUR' !== (string) $o['currency'] ) as $order ) {
			$ausgenommen[] = (string) $order['order_number'];
		}
		sort( $ausgenommen );
		$fremde_erstattungen = array();
		foreach ( new TeilFolge( $lauf_id, 'R', 'fremdwaehrung' ) as $erstattung ) {
			$fremde_erstattungen[] = (string) $erstattung['order_number'];
		}
		sort( $fremde_erstattungen );
		$exportiert                      = self::erstattungen( $lauf_id );
		$ergebnis['freigabe']            = ExportWaivers::has( $period, 'R6' );
		$ergebnis['ausgenommen']         = $ausgenommen;
		$ergebnis['fremde_erstattungen'] = $fremde_erstattungen;
		// Paket 3 ([812]): was der Stand wegen eines Datenfehlers nicht bucht - Kennung, Nummer und Regel, wie die Vorschau sie
		// in der Freigabe zeigt. Betrag und Datum liest das Blatt aus den Teilen (`Draht::datenfehler()`).
		$ergebnis['datenfehler_bestellungen'] = array();
		foreach ( new TeilFolge( $lauf_id, 'O', 'snapshots', static fn( array $o ): bool => 'EUR' === (string) $o['currency'] && ! Datenfehler::bucht( $o ) ) as $order ) {
			$ergebnis['datenfehler_bestellungen'][] = array(
				'kennung' => (int) $order['woo_order_id'],
				'nummer'  => (string) $order['order_number'],
				'regel'   => (string) Datenfehler::erste( $order ),
			);
		}
		$ergebnis['datenfehler_erstattungen'] = array();
		foreach ( new TeilFolge( $lauf_id, 'R', 'datenfehler' ) as $erstattung ) {
			$ergebnis['datenfehler_erstattungen'][] = array(
				'kennung'    => (int) $erstattung['woo_refund_id'],
				'bestellung' => (int) $erstattung['parent_order_id'],
				'nummer'     => (string) $erstattung['order_number'],
				'regel'      => (string) $erstattung['regel'],
			);
		}
		// LGP-5156-002 ([818]): gezaehlt wird, was bucht - ein Monat nur aus 0-€-Bestellungen ist leer.
		$ergebnis['leer'] = \Saldofest\Export\ExportService::nothing_to_book( \Saldofest\Export\ExportService::buchbare_bestellungen( $behalten ), count( $exportiert['refunds'] ) );
		// Der Abdruck dessen, was der Stapel bucht: Der Lauf legt ihn in der Exporttabelle ab, und die Vorschau fragt mit
		// demselben die Drift (G11). Bis zum 11.10.2026 fragte sie mit dem Monat VOR der Freigabe - und meldete nach jedem
		// Export mit Freigabe „damals 2, jetzt 3“, obwohl sich nichts geaendert hatte (LGP-5151-004).
		$ergebnis['source'] = OrderSnapshots::fingerprint_of( $behalten, $exportiert );
		// Die Form der Vorschau (Bauplan 3.7): was `preview()` neben der Pruefliste zeigt - Bestellungen und Bruttosumme
		// sind genau die des Abdrucks.
		$ergebnis['bestellungen']     = (int) $ergebnis['source']['order_count'];
		$ergebnis['summe_brutto']     = (int) $ergebnis['source']['sum_total_cents'];
		$ergebnis['je_satz']          = \Saldofest\Export\ExportService::per_rate_sums( $behalten );
		$ergebnis['erstattungen']     = OrderSnapshots::count_refunds( $exportiert['refunds'] );
		$ergebnis['erstattungssumme'] = \Saldofest\Export\ExportService::refund_sum( $exportiert['refunds'] );
		// Schritt 5.5: die Rundungsausgleiche (G4) - der letzte Posten des Erloesteils des Begleitblatts, den der Monatsstand
		// auf dem Draht traegt (Bauplan E1, `blatt`).
		$ergebnis['rundung'] = \Saldofest\Export\ExportService::tax_deltas( $behalten, $exportiert['deltas'] );
		// Schritt 6.7 (C2-05, D-2-017): zwei Zahlen des Erloesteils, die das Blatt des Dienstes bis 6.2 aus seiner Kopie
		// zog - die Erstattungen des Monats, die der Stapel NICHT bucht, und die Bestellungen nach GB mit 0 % (Nordirland).
		// Dieselben Rechnungen wie auf dem Blatt des Plugins (`ExportService::companion_input()`).
		$ergebnis['erstattungen_nicht_gebucht'] = OrderSnapshots::count_refunds(
			\Saldofest\Folgen::liste( $refunds['unassignable'] ),
			\Saldofest\Folgen::liste( $refunds['unbooked_parent'] ),
			\Saldofest\Folgen::liste( $refunds['orphaned'] )
		);
		$ergebnis['nordirland']                 = \Saldofest\Export\ExportService::orders_zero_rated_to( $behalten, 'GB' );
		// Paket 3 (LGP-0222-017, [805]): Bestellungen ohne Liefer- und Rechnungsland, als Inland gebucht.
		$ergebnis['ohne_land'] = \Saldofest\Export\ExportService::orders_without_country( $behalten );
		// Paket 3 ([797] 2, [811], LGP-5156-001): je Satz die Steuer, wie DATEV sie aus den Zeilen rechnet, neben der Steuer
		// der Bestellungen. Ein Monat ohne Zeilen hat keine - gerechnet wird unten, mit den Erstattungen und ihren Eltern.
		$ergebnis['steuer_je_satz'] = array();
		// Paket 3 (LGP-0206-009, LGP-0223-009, LGP-0428-008, [824]): je Erloeskonto Umsatz, Erstattungen und Steuer - aus den
		// Zeilen des Laufs, unten in derselben Schleife wie die Erloes-Invariante.
		$ergebnis['erloese_je_konto'] = array();
		$ergebnis['refs']             = array();
		$ergebnis['stoerung']         = null;
		if ( $ergebnis['blockiert'] || $ergebnis['leer'] ) {
			return $ergebnis;
		}

		// Bestellzeilen stehen schon in der Zeilentabelle; die frueheste Stoerung einer Seite haelt den Monat an.
		$seiten_refs = array();
		$summe       = 0;
		for ( $seite = 0; ; $seite++ ) {
			$teil = Lauf::teil( $lauf_id, 'O', $seite );
			if ( null === $teil ) {
				break;
			}
			if ( null === $ergebnis['stoerung'] && null !== $teil['stoerung'] ) {
				$ergebnis['stoerung'] = $teil['stoerung'];
			}
			// LGP-2304-001: gesammelt und EINMAL zusammengefuehrt - Seite fuer Seite gegen den ganzen Monat war quadratisch.
			foreach ( (array) $teil['refs'] as $note ) {
				$seiten_refs[] = $note;
			}
			$summe += (int) $teil['summe'];
		}
		$refs = LinePipeline::merge_cleaned_refs( array(), $seiten_refs );
		unset( $seiten_refs );
		if ( null !== $ergebnis['stoerung'] ) {
			// Die Seite hat die Stoerung still festgehalten (eine Zeile je Seite waere Laerm); hier ist sie das Urteil.
			\Saldofest\Log::warn( 'monatsstand_stoerung', (string) $ergebnis['stoerung']['message'], array( 'period' => $period ) );
			return $ergebnis;
		}

		// Erstattungszeilen in Buchungsreihenfolge (`sorted_refunds()` ueber alle Erstattungen, die der Stapel bucht), das
		// Elternteil aus Phase R.
		$eintraege = array();
		$eltern    = array();
		for ( $seite = 0; ; $seite++ ) {
			$teil = Lauf::teil( $lauf_id, 'R', $seite );
			if ( null === $teil ) {
				break;
			}
			foreach ( (array) $teil['refunds'] as $eintrag ) {
				$eintraege[] = $eintrag;
			}
			$eltern += (array) $teil['eltern'];
		}
		$pipeline    = new LinePipeline();
		$refund_refs = array();
		$neue_zeilen = array();
		$erstattet   = 0;
		foreach ( LinePipeline::sorted_refunds( $eintraege ) as $stelle => $refund ) {
			$eintrag = $eltern[ (int) ( $refund['parent_order_id'] ?? 0 ) ] ?? null;
			$parent  = null;
			$bild    = null;
			if ( null !== $eintrag ) {
				$parent = $eintrag['auftrag'];
				$storno = true === ( $parent['invoice_cancelled'] ?? false ) && is_array( $parent['invoice_storno'] ?? null )
					? $parent['invoice_storno']
					: null;
				// Paket 4 (LGP-0423-005): Ist die Rechnung storniert, ist die Stornorechnung der Beleg dieser Zeile - ihr
				// Bild gehoert in DIESEN Monat, ganz gleich, wann die Bestellung gebucht wurde. Der Platzhalter traegt die
				// Belegzeile statt der Bestellung (`Bildzeilen::platzhalter_beleg()`).
				if ( null !== $storno && (int) ( $storno['id'] ?? 0 ) > 0 ) {
					$parent['beleglink_guid'] = Bildzeilen::platzhalter_beleg( (int) $storno['id'] );
					$bild                     = (string) $storno['number'];
				} elseif ( true === $eintrag['im_monat'] && '' !== (string) ( $parent['invoice_number'] ?? '' ) ) {
					// Belegbilder (Bauplan 3.7): Die Zeile verlinkt das Bild ihres Elternteils, wenn es in diesem Monat
					// liegt - wie `build_lines()`, das Eltern aus frueheren Monaten nur als Kontext ohne GUID kennt.
					$parent['beleglink_guid'] = Bildzeilen::platzhalter( (int) $parent['woo_order_id'] );
					$bild                     = (string) $parent['invoice_number'];
				}
			}
			try {
				$zeilen = $pipeline->refund_entry( $settings, $refund, $parent, $stelle, $refund_refs );
			} catch ( PipelineException $e ) {
				$ergebnis['stoerung'] = Lauf::stoerung( $e, $stelle );
				\Saldofest\Log::warn( 'monatsstand_stoerung', $e->getMessage(), array( 'period' => $period ) );
				return $ergebnis;
			}
			// Paket 3 ([805]): eine Liste - die Erstattung einer Bestellung mit auslaendischer Steuer bucht zwei Zeilen.
			foreach ( $zeilen as $zeile ) {
				// Schritt 5.5: Herkunft und Bild-Schluessel reisen neben den Buchungswerten (Bauplan E1).
				$neue_zeilen[] = $zeile + array(
					'herkunft' => Draht::herkunft( 'erstattung', (int) $refund['woo_refund_id'], (int) $refund['parent_order_id'], (string) $refund['order_number'] ),
					'bild'     => $bild,
				);
			}
			$erstattet += (int) $refund['amount_cents'];
		}
		// Paket 3 ([797] 2, [811], LGP-5156-001): die Offenlegung je Satz - aus denselben Bestellungen und Erstattungen, mit
		// denselben Konten wie die Zeilen; der Monatsstand traegt sie auf dem Draht (`blatt.steuer_je_satz`).
		$ergebnis['steuer_je_satz'] = \Saldofest\Export\SteuerJeSatz::rechnen(
			$settings,
			$behalten,
			$eintraege,
			array_map( static fn ( array $eintrag ): array => (array) $eintrag['auftrag'], $eltern )
		);
		unset( $eintraege, $eltern );
		Lauf::zeilen_ablegen( $lauf_id, $neue_zeilen );
		$ergebnis['refs'] = LinePipeline::merge_cleaned_refs( $refs, $refund_refs );

		// Die Erloes-Invariante aus Summen: Zeilen (Soll minus Haben) gegen gebuchte Bestellsummen minus Erstattungen.
		// `parent_not_booked()` faellt weg: Die Inventur nimmt nur buchbare Bestellungen auf, und ein Statuswechsel
		// waehrend des Laufs aendert den Abdruck - ein ungebuchtes Elternteil unter den Bestellungen gibt es hier nicht.
		$zeilensumme = 0;
		$gesamt      = 0;
		$anzahl      = 0;
		$erloese     = new \Saldofest\Export\ErloeseJeKonto( $settings );
		foreach ( Lauf::zeilen( $lauf_id ) as $line ) {
			$zeilensumme += ( 'S' === $line->debit_credit ? 1 : -1 ) * $line->amount_cents;
			$gesamt      += $line->amount_cents;
			++$anzahl;
			$erloese->zeile( $line );
		}
		$ergebnis['erloese_je_konto'] = $erloese->ergebnis();
		try {
			LinePipeline::assert_invariant_sums( $zeilensumme, $summe - $erstattet );
		} catch ( PipelineException $e ) {
			$ergebnis['stoerung'] = Lauf::stoerung( $e, PHP_INT_MAX );
			\Saldofest\Log::warn( 'monatsstand_stoerung', $e->getMessage(), array( 'period' => $period ) );
			return $ergebnis;
		}
		$ergebnis['zeilen']     = $anzahl;
		$ergebnis['summe']      = $zeilensumme;
		$ergebnis['summe_alle'] = $gesamt;
		// Paket 3 ([797] 7, [817]; LGP-1000-012): R27 - mehr Zeilen, als ein Stapel fasst. Erst hier ist die Zahl bekannt;
		// der Befund steht in derselben Pruefliste wie alle anderen (rot vor gelb), und der Stand gilt als gesperrt: Er
		// traegt keine Zeile auf den Draht, der Export und der Abschluss im Dienst halten an.
		$grenze = Checklist::zeilengrenze( $anzahl );
		if ( null !== $grenze ) {
			$ergebnis['findings']  = Checklist::sortiert( array_merge( (array) $ergebnis['findings'], array( $grenze ) ) );
			$ergebnis['blockiert'] = true;
		}
		return $ergebnis;
	}

	/**
	 * Die Erstattungslisten, die der Stapel bucht - die fuenf Listen von `OrderSnapshots::refund_parts()` ohne die
	 * sechste, die Fremdwaehrung, und die siebte, die Datenfehler ([812]): Seit Schritt 6.1 steht eine Erstattung einer
	 * Bestellung in fremder Waehrung nie unter `refunds` und hat keinen Rundungsausgleich, seit Paket 3 ebenso die einer
	 * Bestellung mit Datenfehler im Shop. Die Zusammenfuehrung rechnet damit Zahlen, Summen und Zeilen, der Lauf
	 * veroeffentlicht damit (`ExportService::run_locked()`) - eine Stelle, eine Antwort.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array<string, TeilFolge>
	 */
	public static function erstattungen( string $lauf_id ): array {
		$listen = array();
		foreach ( array( 'refunds', 'unassignable', 'unbooked_parent', 'deltas', 'orphaned' ) as $liste ) {
			$listen[ $liste ] = new TeilFolge( $lauf_id, 'R', $liste );
		}
		return $listen;
	}

	/**
	 * Erstattungen von Bestellungen in fremder Waehrung je Waehrung - fuer R6 (Schritt 6.1, [773]).
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array<string, int> Waehrung => Anzahl.
	 */
	private static function fremde_erstattungen( string $lauf_id ): array {
		$je = array();
		foreach ( new TeilFolge( $lauf_id, 'R', 'fremdwaehrung' ) as $erstattung ) {
			$je[ (string) $erstattung['currency'] ] = ( $je[ (string) $erstattung['currency'] ] ?? 0 ) + 1;
		}
		return $je;
	}

	/**
	 * Erstattungen zu Bestellungen mit Datenfehler je Regel - Anzahl, Summe und die Nummern ihrer Bestellungen, fuer den
	 * Fund der Regel (Paket 3, [812]; `Checklist::datenfehler_erstattungen()`).
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array<string, array{anzahl: int, summe: int, nummern: array<int, string>}>
	 */
	private static function datenfehler_je_regel( string $lauf_id ): array {
		$je = array();
		foreach ( new TeilFolge( $lauf_id, 'R', 'datenfehler' ) as $erstattung ) {
			$regel = (string) $erstattung['regel'];
			if ( ! isset( $je[ $regel ] ) ) {
				$je[ $regel ] = array(
					'anzahl'  => 0,
					'summe'   => 0,
					'nummern' => array(),
				);
			}
			++$je[ $regel ]['anzahl'];
			$je[ $regel ]['summe'] += abs( (int) $erstattung['amount_cents'] );
			// Der Satz nennt fuenf Nummern und „…“ (`Checklist::JE_BESTELLUNG_MAX`); mehr behaelt der Speicher nicht.
			$nummer = (string) $erstattung['order_number'];
			if ( count( $je[ $regel ]['nummern'] ) <= Checklist::JE_BESTELLUNG_MAX && ! in_array( $nummer, $je[ $regel ]['nummern'], true ) ) {
				$je[ $regel ]['nummern'][] = $nummer;
			}
		}
		return $je;
	}

	/**
	 * Die undatierten Vorgaenge (G16) aus den Seiten - wie `OrderSnapshots::undated()`: je Liste die Nummern in
	 * Lesereihenfolge, jede einmal.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array{orders: array<int, string>, refunds: array<int, string>}
	 */
	private static function undatiert( string $lauf_id ): array {
		$orders  = array();
		$refunds = array();
		for ( $seite = 0; ; $seite++ ) {
			$teil = Lauf::teil( $lauf_id, 'O', $seite );
			if ( null === $teil ) {
				break;
			}
			array_push( $orders, ...(array) $teil['undated']['orders'] );
			array_push( $refunds, ...(array) $teil['undated']['refunds'] );
		}
		return array(
			'orders'  => array_values( array_unique( $orders ) ),
			'refunds' => array_values( array_unique( $refunds ) ),
		);
	}
}
