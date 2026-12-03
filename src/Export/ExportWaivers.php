<?php
/**
 * Die bewusste Freigabe eines Monats, den R6 sonst dauerhaft sperrt
 * (Befund A22b-02, C8-17) - und seit Paket 3 ([812]) einer, den ein
 * Datenfehler im Shop sperrt (R14, R15, R16, R19 und seit [830] R29).
 *
 * Der gemeinsame R6-Satz sagt auf BEIDEN Seiten:
 *
 *   „… der Monat lässt sich bewusst ohne sie abschließen, dann stehen sie
 *   mit ihrer Nummer auf dem Begleitblatt."
 *
 * Bis zum 21.09.2026 stand dort „im Saldofest-Konto lässt sich …" — ein Satz,
 * der den Händler zum bezahlten Dienst schickte, während der Knopf für genau
 * dasselbe zwei Zeilen tiefer auf derselben Seite steht. Befund P-3-002.
 *
 * Der Dienst hat diesen Ausweg seit C8-17 (`POST /v1/closes/{id}/waivers`).
 * Das Plugin hatte ihn nicht: `ExportService` warf `checklist_blocked`, die
 * Prüflistenzeile trug `fix_url => null`, der Knopf blieb gesperrt — und die
 * Freigabe des Dienstes öffnet die Tür des LOKALEN Exports nicht. Ein Händler
 * ohne Saldofest-Konto, der den lokalen Export benutzt, stand vor einer Wand,
 * zu der sein eigener Bildschirm ihm einen Weg versprach.
 *
 * Die Währung einer Bestellung ist in WooCommerce eingefroren; ein erneuter
 * Lauf liest denselben Wert. Ohne Ausweg wäre der Monat für immer gesperrt —
 * genau das, was dieses Produkt nicht haben darf (C8-17, wörtlich).
 *
 * Bewusst KEIN zweiter Mechanismus: Die Freigabe gilt für einen Monat und für
 * eine Regel, sie wird protokolliert, und die betroffenen Bestellungen stehen
 * danach mit ihrer Nummer auf dem Begleitblatt. Das ist genau, was der Satz
 * zusagt — und was der Dienst tut.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Per-period, per-rule acknowledgements for the local export.
 */
final class ExportWaivers {

	private const OPTION = 'saldofest_export_waivers';

	/**
	 * Wer, wann und warum - je Monat und Regel (Paket 3, [821]; LGP-0227-027).
	 *
	 * Neben der Liste oben, nicht in ihr: `OPTION` behaelt seine Form (Monat → Regeln), die jeder Leser seit A22b-02
	 * kennt, und eine Freigabe aus einer aelteren Fassung bleibt gueltig - sie hat dann eben keine Herkunft, und das
	 * Blatt sagt das.
	 */
	private const HERKUNFT = 'saldofest_export_waiver_herkunft';

	/** Wie lang ein Grund sein darf - ein Satz, kein Aufsatz. */
	public const GRUND_LAENGE = 200;

	/**
	 * The rules a merchant may wave through, and why only these.
	 *
	 * R6 war bis zum 16.10.2026 die einzige rote Regel, deren Ursache der
	 * Händler NICHT beheben kann: Die Währung einer Bestellung steht fest.
	 * Jede andere rote Regel nennt etwas, das sich eintragen oder korrigieren
	 * lässt — und eine Freigabe dafür wäre ein Weg, eine Buchung falsch zu
	 * erzeugen.
	 *
	 * Paket 3 ([812], LGP-5151-009): Die vier Datenfehler R14, R15, R16 und
	 * R19 gehören dazu. Sie stehen in einer bezahlten, abgeschlossenen
	 * Bestellung, die WooCommerce nicht mehr bearbeiten lässt, und der
	 * einzige Weg, sie zu „korrigieren“ (neu berechnen), änderte einen
	 * abgerechneten Beleg mit den heutigen Steuersätzen. Falsch gebucht wird
	 * mit der Freigabe nichts: Eine solche Bestellung bucht nie
	 * (`Checks\Datenfehler::bucht()`), die Freigabe öffnet nur die Sperre,
	 * und das Begleitblatt nennt sie, damit die Kanzlei sie einzeln bucht.
	 *
	 * Paket 3 ([830], LGP-7030-015): R29 ebenso - der Steuersatz eines anderen Staats auf einer Lieferung, die dort nicht
	 * ankommt. Bis dahin hielt R1 `steuerland_abweichend` den Monat an, und die Bestellung liess sich nicht berichtigen.
	 *
	 * @var array<int, string>
	 */
	public const WAIVABLE = array( 'R6', 'R14', 'R15', 'R16', 'R19', 'R29' );

	/**
	 * Whether this period was waved through for this rule.
	 *
	 * @param string $period YYYY-MM.
	 * @param string $rule   Rule code.
	 */
	public static function has( string $period, string $rule ): bool {
		$rows = self::all();
		return in_array( $rule, (array) ( $rows[ $period ] ?? array() ), true );
	}

	/**
	 * Record one acknowledgement. Returns false for a rule that may not be
	 * waved through — the list is the gate, not the caller.
	 *
	 * Paket 3 ([821], LGP-0227-027): mit Benutzer, Zeitpunkt und einem freiwilligen Grund - wie im Dienst
	 * (`close_gate_waivers`). Bis dahin hielt der Shop nur „Monat → R6“ fest; wer wann warum Umsaetze aus dem Stapel
	 * genommen hatte, stand allein in einer Protokollzeile, die der Ring von 500 Zeilen nach Tagen ueberschreibt.
	 *
	 * @param string $period YYYY-MM.
	 * @param string $rule   Rule code.
	 * @param string $grund  Warum, in den Worten des Haendlers - freiwillig.
	 */
	public static function add( string $period, string $rule, string $grund = '' ): bool {
		if ( ! in_array( $rule, self::WAIVABLE, true ) || 1 !== preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			return false;
		}
		$rows = self::all();
		$have = (array) ( $rows[ $period ] ?? array() );
		if ( in_array( $rule, $have, true ) ) {
			return true;
		}
		$have[]          = $rule;
		$rows[ $period ] = array_values( $have );
		update_option( self::OPTION, $rows, false );
		$benutzer                     = get_current_user_id();
		$herkunft                     = self::herkunft_alle();
		$herkunft[ $period ][ $rule ] = array(
			'user'  => $benutzer,
			'name'  => self::name_von( $benutzer ),
			'am'    => gmdate( 'Y-m-d H:i:s' ),
			'grund' => self::grund( $grund ),
		);
		update_option( self::HERKUNFT, $herkunft, false );
		// Eine Freigabe ist eine Entscheidung des Haendlers ueber seine
		// Buchfuehrung. Sie gehoert ins Protokoll, damit sie spaeter jemand
		// wiederfindet - so wie im Dienst. Seit Paket 3 ([821]) mit der
		// Benutzerkennung, nie mit einem Namen.
		Log::warn(
			'export_waiver',
			'The merchant waived a blocking checklist rule for a period.',
			array(
				'period' => $period,
				'code'   => $rule,
				'user'   => $benutzer,
			)
		);
		return true;
	}

	/**
	 * Der Grund, wie er gespeichert wird: eine Zeile, hoechstens `GRUND_LAENGE` Zeichen (Paket 3, [821]).
	 *
	 * @param string $roh Was im Feld stand.
	 */
	public static function grund( string $roh ): string {
		$zeile = trim( (string) preg_replace( '/\s+/u', ' ', $roh ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $zeile, 0, self::GRUND_LAENGE ) : substr( $zeile, 0, self::GRUND_LAENGE );
	}

	/**
	 * Der Name, unter dem ein Benutzer heute in WordPress steht - festgehalten im Augenblick der Freigabe, weil ein
	 * spaeter umbenanntes oder geloeschtes Konto die Frage „wer?“ sonst nicht mehr beantwortet.
	 *
	 * @param int $benutzer WordPress-Benutzerkennung.
	 */
	private static function name_von( int $benutzer ): string {
		$daten = $benutzer > 0 && function_exists( 'get_userdata' ) ? get_userdata( $benutzer ) : false;
		if ( is_object( $daten ) ) {
			$name = trim( (string) ( $daten->display_name ?? '' ) );
			if ( '' === $name ) {
				$name = trim( (string) ( $daten->user_login ?? '' ) );
			}
			if ( '' !== $name ) {
				return $name;
			}
		}
		return '';
	}

	/**
	 * Wer, wann und warum eine Regel dieses Monats freigegeben hat - oder null fuer eine Freigabe ohne Herkunft (aus
	 * einer Fassung vor Paket 3) und fuer eine Regel ohne Freigabe.
	 *
	 * @param string $period YYYY-MM.
	 * @param string $rule   Rule code.
	 * @return array{user: int, name: string, am: string, grund: string}|null
	 */
	public static function herkunft( string $period, string $rule ): ?array {
		if ( ! self::has( $period, $rule ) ) {
			return null;
		}
		$eintrag = self::herkunft_alle()[ $period ][ $rule ] ?? null;
		if ( ! is_array( $eintrag ) ) {
			return null;
		}
		return array(
			'user'  => (int) ( $eintrag['user'] ?? 0 ),
			'name'  => (string) ( $eintrag['name'] ?? '' ),
			'am'    => (string) ( $eintrag['am'] ?? '' ),
			'grund' => (string) ( $eintrag['grund'] ?? '' ),
		);
	}

	/**
	 * Die Freigaben, die in einem Lauf wirken, fuer das Begleitblatt: je Entscheidung die Regeln, die sie traf, mit
	 * Herkunft (Paket 3, [821]; LGP-0227-027). Wirksam ist eine Freigabe nur, wenn ihre Regel den Monat rot anhielte -
	 * eine stehengebliebene Freigabe ohne Befund nimmt nichts aus dem Stapel und gehoert nicht auf das Blatt.
	 *
	 * @param string                                            $period   YYYY-MM.
	 * @param array<int, array{code: string, severity: string}> $findings Die Pruefliste des Laufs.
	 * @return array<int, array{regeln: array<int, string>, name: string, user: int, am: string, grund: string}>
	 */
	public static function wirksame( string $period, array $findings ): array {
		$gruppen = array();
		foreach ( self::of( $period ) as $regel ) {
			if ( ! self::freigebbar( $regel, $findings ) ) {
				continue;
			}
			$herkunft = self::herkunft( $period, $regel ) ?? array(
				'user'  => 0,
				'name'  => '',
				'am'    => '',
				'grund' => '',
			);
			// Eine Entscheidung, mehrere Regeln: Die Freigabe der Datenfehler gilt allen, die den Monat anhalten, auf einmal.
			$schluessel = $herkunft['user'] . '|' . substr( $herkunft['am'], 0, 16 ) . '|' . $herkunft['grund'];
			if ( ! isset( $gruppen[ $schluessel ] ) ) {
				$gruppen[ $schluessel ] = $herkunft + array( 'regeln' => array() );
			}
			$gruppen[ $schluessel ]['regeln'][] = $regel;
		}
		return array_values( $gruppen );
	}

	/**
	 * Take it back — the next export blocks again.
	 *
	 * @param string $period YYYY-MM.
	 * @param string $rule   Rule code.
	 */
	public static function remove( string $period, string $rule ): void {
		$rows = self::all();
		if ( ! isset( $rows[ $period ] ) ) {
			return;
		}
		$rows[ $period ] = array_values(
			array_filter( (array) $rows[ $period ], static fn( $code ): bool => (string) $code !== $rule )
		);
		if ( array() === $rows[ $period ] ) {
			unset( $rows[ $period ] );
		}
		$herkunft = self::herkunft_alle();
		unset( $herkunft[ $period ][ $rule ] );
		if ( array() === ( $herkunft[ $period ] ?? null ) ) {
			unset( $herkunft[ $period ] );
		}
		if ( array() === $herkunft ) {
			delete_option( self::HERKUNFT );
		} else {
			update_option( self::HERKUNFT, $herkunft, false );
		}
		if ( array() === $rows ) {
			delete_option( self::OPTION );
			return;
		}
		update_option( self::OPTION, $rows, false );
	}

	/**
	 * Ob sich diese Regel jetzt freigeben laesst: nur, wenn sie den Export gerade anhaelt - als roter Fund des Monats
	 * (Paket 2, Schritt 6.5; DECISIONS [773] F1, [777]). Bis dahin nahm die Freigabe jeden Monat an, auch einen ohne
	 * eine einzige Bestellung in fremder Waehrung - und die Freigabe stand danach still bereit fuer jede, die spaeter kam.
	 *
	 * @param string                                            $rule     Rule code.
	 * @param array<int, array{code: string, severity: string}> $findings Die Funde des Monats, wie die Vorschau sie zeigt.
	 */
	public static function freigebbar( string $rule, array $findings ): bool {
		if ( ! in_array( $rule, self::WAIVABLE, true ) ) {
			return false;
		}
		foreach ( $findings as $finding ) {
			$code = is_array( $finding ) ? (string) ( $finding['code'] ?? '' ) : '';
			if ( $code === $rule && 'red' === ( $finding['severity'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Which findings still block after the acknowledgements of this period.
	 *
	 * Pure: the rule that decides whether the button is open is the same rule
	 * the export runs, and it can be counter-proved by calling it.
	 *
	 * @param array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}> $findings Findings.
	 * @param array<int, string>                                                                                        $waived   Rules waved through.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}>
	 */
	public static function still_blocking( array $findings, array $waived ): array {
		$out = array();
		foreach ( $findings as $finding ) {
			if ( 'red' !== ( $finding['severity'] ?? '' ) ) {
				continue;
			}
			if ( in_array( (string) $finding['code'], $waived, true ) ) {
				continue;
			}
			$out[] = $finding;
		}
		return $out;
	}

	/**
	 * Rules waved through for one period.
	 *
	 * @param string $period YYYY-MM.
	 * @return array<int, string>
	 */
	public static function of( string $period ): array {
		$rows = self::all();
		return array_values( array_filter( (array) ( $rows[ $period ] ?? array() ), 'is_string' ) );
	}

	/**
	 * The stored map.
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function all(): array {
		$rows = get_option( self::OPTION, array() );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Die gespeicherte Herkunft aller Freigaben.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private static function herkunft_alle(): array {
		$rows = get_option( self::HERKUNFT, array() );
		return is_array( $rows ) ? $rows : array();
	}
}
