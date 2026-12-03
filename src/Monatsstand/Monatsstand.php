<?php
/**
 * Der Monatsstand eines Monats: welcher Lauf gilt, und wie man an seinen fertigen Stand kommt (Paket 2, Bauplan 3.7).
 *
 * Es gilt der neueste Lauf des Monats, solange er rechnet - oder fertig ist und sein Abdruck noch stimmt; dann zeigt der
 * Export-Reiter einen Monat sofort, auch einen mit zehntausend Bestellungen. Ein gescheiterter Lauf gilt ebenso lange:
 * Eine unlesbare Bestellung bleibt unlesbar, bis sich der Monat aendert. Nur ein Lauf, der aufgab, weil der Monat sich
 * schneller aenderte, als er gerechnet wurde, gilt nie - der naechste Blick versucht es neu. Sonst beginnt ein neuer
 * Lauf; eine Sperre je Monat haelt zwei Reiter davon ab, zwei zu beginnen.
 *
 * `fertig()` rechnet in der Anfrage zu Ende, was noch fehlt - so, wie heute `preview()` und `run()` den Monat am Stueck
 * rechnen. Verschwindet der Lauf dabei unter der Hand (ein anderer Reiter hat ihn durch einen neueren ersetzt), nimmt
 * es den neuen.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\ExportsRepo;

/**
 * Gelten, rechnen, aufraeumen.
 */
final class Monatsstand {

	/**
	 * Die Rechenfassung (Paket 2, Bauplan E3): eine ganze Zahl, erhoeht mit jeder Aenderung, die ein Ergebnis aendern
	 * kann. Sie steht im Satz `lauf` des Monatsstands, nicht in einem Digest - rechnet eine neue Fassung denselben Stand,
	 * bleibt er derselbe, und der Dienst vermerkt nur die hoehere Fassung. Unter seiner Mindestfassung fordert der Dienst
	 * einen Monat neu an (Schritt 5.7).
	 *
	 * 2 (Schritt 6.1, DECISIONS [773]): Fremdwaehrung bucht nie - auch nicht als Erstattung in einem spaeteren Monat -,
	 * und jede Regel ausser R6 urteilt ueber das, was gebucht wird.
	 *
	 * 3 (16.10.2026, LGP-0295-001): Eine Bestellung nur aus virtuellen oder herunterladbaren Artikeln ist eine sonstige
	 * Leistung - ins EU-Ausland an Unternehmen und ins Drittland auf eigenen Konten statt igL und Ausfuhr, im OSS mit
	 * Schluessel 250 statt 240. Ein Monat ohne solche Bestellungen rechnet dasselbe; der Dienst vermerkt dann nur die Fassung.
	 *
	 * 4 (16.10.2026, [800] bis [802]): Gebucht wird zum Tag der Zahlung, nicht der Bestellung - eine Vorkasse vom Monatsende
	 * steht im Monat ihrer Zahlung. Eine Bestellung, die nach der Veroeffentlichung ihres Monats storniert wird, bleibt in
	 * ihm gebucht; eine, die vorher erstattet wurde, gilt nicht als gebucht (LGP-0285-007, LGP-5156-007, LGP-7030-005).
	 * Ein Mehrzweck-Gutschein ist beim Verkauf kein Umsatz, eine eingeloeste Geschenkkarte eine Zahlung (LGP-5156-009,
	 * LGP-0426-002). Dazu, noch vor jeder Auslieferung und deshalb in derselben Fassung: gebucht wird nach Steuergebiet und
	 * nach dem Land des Steuersatzes, auslaendische Steuer auf ein eigenes Konto ([805]); eine bezahlte Bestellung in einem
	 * eigenen Status bucht ([806]); ein Betrag ohne Positionen verteilt sich nach dem Verhaeltnis der Entgelte ([807]);
	 * Vorgaenge ohne eigenes Datum buchen ([808]); R15 laesst der Steuer die Rundungsgrenze ([809]); eine Bestellung mit
	 * Datenfehler im Shop (`Checks\Datenfehler::REGELN`) bucht nie, wie Fremdwaehrung - sie und ihre Erstattungen stehen als
	 * `datenfehler` im Stand, die Regel haelt den Monat an, bis er bewusst ohne sie freigegeben ist, und die uebrigen
	 * Zeilen traegt er trotzdem ([812]).
	 * Ebenfalls in dieser Fassung ([817], Paket 3, DATEV-Datei): Belegfeld 1 behaelt jeden lateinischen Buchstaben in
	 * seiner Grundform, verliert unsichtbare Zeichen und ein fuehrendes „+“; eine Erstattungszeile nennt ihre Kennung und
	 * wie ihr Umsatz das OSS-Land (Griechenland „EL“); ein Monat ab 99 998 Zeilen traegt R27 und sperrt; ein Belegbild
	 * gibt es nur fuer eine Bestellung, auf die eine Zeile zeigt, und eine Rechnung in Kraft auch nach dem Abschalten der
	 * Rechnungsstellung.
	 * Ebenfalls in dieser Fassung ([829], Paket 3, Konten und Kopf): Eine Bestellung ohne Waehrungsangabe bucht in der
	 * Waehrung des Shops statt als Fremdwaehrung (LGP-0435-004); eine Erstattung zu einem Satz mit eingetragenem
	 * Erloesschmaelerungskonto bucht dorthin (LGP-5158-002) - ohne Eintrag wie bisher.
	 * Ebenfalls in dieser Fassung ([830], Paket 3, Pruefliste III): Die Steuer eines anderen Staats auf einer Lieferung,
	 * die dort nicht ankommt, ist der fuenfte Datenfehler (R29) - bis hierher hielt sie den Stand mit R1 an und rechnete
	 * keine Zeile; jetzt steht die Bestellung als `datenfehler` im Stand, und die uebrigen Zeilen traegt er.
	 *
	 * 5 (22.10.2026, Paket 5, [838] 27): G9 nennt als Verrechnungskonto eines Anbieters mit mehreren Zahlartkonten das
	 * kleinste - wie der Dienst, der Gebuehren und Auszahlungen dorthin bucht -, nicht mehr das der umsatzstaerksten
	 * Zahlart. Die Buchungszeilen sind dieselben; die Pruefliste eines Monats der Fassung 4 nannte aber ein anderes Konto
	 * als der Stapel. Die Mindestfassung des Dienstes bleibt deshalb 4: Kein Stand der Fassung 4 bucht etwas anderes.
	 *
	 * 6 (29.10.2026): Den unversteuerten Rest einer Rabattgebuehr tragen
	 * unversteuerte Ware und Mehrzweck-Gutscheine nach ihren Betraegen - bis hierher stand er allein im 0-%-Eimer, neben
	 * einem Gutschein als einziger unversteuerter Position negativ, und R16 nahm die Bestellung aus dem Stapel
	 * R20 zaehlt Unterbestellungen im Monat, in dem sie buchen, nicht in dem ihrer Anlage.
	 */
	public const RECHENFASSUNG = 6;

	/** Wie lange ein Reiter auf die Sperre des Monats wartet, bevor er ohne sie weitermacht. */
	private const SPERRE_SEKUNDEN = 10;

	/** Wie oft `fertig()` einen Lauf nimmt, der unter der Hand verschwand. */
	private const VERSUCHE = 3;

	/**
	 * Der fertige Monatsstand: der Lauf und sein Ergebnis (Teil E).
	 *
	 * Im Budget rechnet die Anfrage nur so viele Schritte, wie ihr Schrittbudget erlaubt (Bauplan 3.7: die Vorschau des
	 * Export-Reiters); reicht es nicht, ist die Antwort null, und die naechste Anfrage rechnet weiter. Ohne Budget
	 * rechnet sie zu Ende - wie heute der Lauf des Knopfes, der sich die Zeit nimmt (`set_time_limit()`).
	 *
	 * @param string $period    JJJJ-MM.
	 * @param bool   $im_budget Nur so viele Schritte, wie das Budget dieser Anfrage erlaubt.
	 * @return array{lauf_id: string, lauf: array<string, mixed>, e: array<string, mixed>}|null
	 *
	 * @throws \RuntimeException `month_state_unsteady`, wenn der Lauf dreimal unter der Hand verschwand.
	 */
	public static function fertig( string $period, bool $im_budget = false ): ?array {
		for ( $versuch = 0; $versuch < self::VERSUCHE; $versuch++ ) {
			$lauf_id = self::lauf( $period );
			$ende    = self::bis_fertig( $lauf_id, $im_budget );
			if ( 'budget' === $ende ) {
				return null;
			}
			if ( 'weg' === $ende ) {
				continue;
			}
			$lauf = Lauf::finden( $lauf_id );
			$e    = Lauf::teil( $lauf_id, 'E', 0 );
			if ( null !== $lauf && null !== $e ) {
				return array(
					'lauf_id' => $lauf_id,
					'lauf'    => $lauf,
					'e'       => $e,
				);
			}
		}
		throw new \RuntimeException( 'month_state_unsteady' );
	}

	/**
	 * Der Lauf, der fuer den Monat gilt - oder ein neuer.
	 *
	 * @param string $period JJJJ-MM.
	 * @return string Die Kennung des Laufs.
	 */
	public static function lauf( string $period ): string {
		global $wpdb;
		// Paket 3 ([821], LGP-5055-013): mit der Datenbank - `GET_LOCK` gilt serverweit.
		$sperre = \Saldofest\Riegel::name( 'sf_ms_', $period );
		\Saldofest\Riegel::zum_schreiber(); // LGP-2386-001.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eine benannte Sperre, kein Ergebnis.
		$gesperrt = \Saldofest\Riegel::genommen( $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $sperre, self::SPERRE_SEKUNDEN ) ) );
		try {
			$neuester = Lauf::neuester( $period );
			if ( null !== $neuester && self::gilt( $neuester ) ) {
				return (string) $neuester['lauf_id'];
			}
			return Lauf::beginnen( $period );
		} finally {
			if ( $gesperrt ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $sperre ) );
			}
		}
	}

	/**
	 * Die ueberholten Laeufe des Monats loeschen - nur, wenn gerade kein Stapel geschrieben wird (die Exportsperre ist
	 * frei); sonst beim naechsten Mal.
	 *
	 * @param string $period JJJJ-MM.
	 * @param string $lauf_id Der Lauf, der gilt.
	 */
	public static function aufraeumen( string $period, string $lauf_id ): void {
		if ( ! ExportsRepo::lock( $period ) ) {
			return;
		}
		try {
			Lauf::andere_loeschen( $period, $lauf_id );
		} finally {
			ExportsRepo::unlock( $period );
		}
	}

	/**
	 * Gilt ein Lauf noch?
	 *
	 * @param array<string, mixed> $lauf Zeile des Laufs.
	 */
	private static function gilt( array $lauf ): bool {
		$phase = (string) $lauf['phase'];
		if ( 'F' !== $phase && 'X' !== $phase ) {
			// Er rechnet noch; was sich seit seiner Stichzeit geaendert hat, findet Z und beginnt neu.
			return true;
		}
		if ( 'X' === $phase && null === Lauf::fehler( (string) $lauf['lauf_id'] ) ) {
			return false;
		}
		return Abdruck::jetzt( (string) $lauf['period'] ) === Lauf::abdruck( $lauf );
	}

	/**
	 * Den Lauf in dieser Anfrage zu Ende rechnen - oder so weit, wie das Budget reicht (mindestens einen Schritt).
	 *
	 * @param string $lauf_id   Der Lauf.
	 * @param bool   $im_budget Nur so viele Schritte, wie das Budget dieser Anfrage erlaubt.
	 * @return string `fertig`, `budget` (die Zeit reichte nicht) oder `weg` (der Lauf verschwand unter der Hand).
	 *
	 * @throws \RuntimeException Was ein Schritt sonst wirft.
	 */
	private static function bis_fertig( string $lauf_id, bool $im_budget ): string {
		$laengster = 0.0;
		for ( $i = 0; $i < 100000; $i++ ) {
			if ( $im_budget && $i > 0 && ! Schrittbudget::jetzt_noch_einer( $laengster ) ) {
				return 'budget';
			}
			$start = microtime( true );
			try {
				$info = Lauf::schritt( $lauf_id );
			} catch ( \RuntimeException $e ) {
				if ( null === Lauf::finden( $lauf_id ) ) {
					return 'weg';
				}
				throw $e;
			}
			$laengster = max( $laengster, microtime( true ) - $start );
			if ( true === $info['fertig'] ) {
				return 'fertig';
			}
		}
		return 'budget';
	}

	/**
	 * Steht fuer den Monat ein fertiger, aktueller Stand? Dann zeigt der Export-Reiter auch einen Monat ueber
	 * `ExportService::PREVIEW_LIMIT` sofort - eine Abfrage fuer den Abdruck, kein Rechnen.
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function steht( string $period ): bool {
		$neuester = Lauf::neuester( $period );
		return null !== $neuester && 'F' === (string) $neuester['phase'] && self::gilt( $neuester );
	}

	/**
	 * Teil E des fertigen, aktuellen Stands - oder null, wenn keiner steht. Rechnet nichts (Paket 3, [821];
	 * LGP-0222-006): fuer die Frage, welche exportierten Monate sich geaendert haben, ohne jeden Monat anzufassen.
	 *
	 * @param string $period JJJJ-MM.
	 * @return array<string, mixed>|null
	 */
	public static function stehendes_e( string $period ): ?array {
		$neuester = Lauf::neuester( $period );
		if ( null === $neuester || 'F' !== (string) $neuester['phase'] || ! self::gilt( $neuester ) ) {
			return null;
		}
		return Lauf::teil( (string) $neuester['lauf_id'], 'E', 0 );
	}

	/**
	 * Wie weit der Lauf eines Monats ist - fuer den Satz des Reiters, solange er rechnet.
	 *
	 * @param string $period JJJJ-MM.
	 * @return array{phase: string, seite: int, groesse: int}
	 */
	public static function fortschritt( string $period ): array {
		$neuester = Lauf::neuester( $period );
		return array(
			'phase'   => null === $neuester ? 'I' : (string) $neuester['phase'],
			'seite'   => null === $neuester ? 0 : (int) $neuester['seite'],
			'groesse' => null === $neuester ? Lauf::GROESSE : (int) $neuester['groesse'],
		);
	}

	/**
	 * Die Sprache, in der ein Monatsstand rechnet: die der Website (Paket 2, Schritt 5.5, Bauplan E1).
	 *
	 * Gelesen wie `get_locale()`, aber ohne dessen Filter: Ein Sprach-Plugin setzt dort je Anfrage die Sprache der
	 * aufgerufenen Seite, und dann hinge der Stand wieder am Aufrufer. Die Einstellung „Sprache der Website“ ist die
	 * Sprache des Geschaefts - in ihr schreibt der Lauf seine Saetze, gleich wer ihn ausloest.
	 */
	public static function sprache(): string {
		$sprache = (string) get_option( 'WPLANG', '' );
		if ( '' === $sprache && is_multisite() ) {
			$sprache = (string) get_site_option( 'WPLANG', '' );
		}
		return '' === $sprache ? 'en_US' : $sprache;
	}

	/**
	 * Etwas in der Sprache der Website tun - und danach die des Aufrufers zurueck.
	 *
	 * @template T
	 * @param callable(): T $tun Was in dieser Sprache geschieht.
	 * @return T
	 */
	public static function in_der_sprache_der_website( callable $tun ) {
		$umgeschaltet = function_exists( 'switch_to_locale' ) && switch_to_locale( self::sprache() );
		try {
			return $tun();
		} finally {
			if ( $umgeschaltet ) {
				restore_previous_locale();
			}
		}
	}
}
