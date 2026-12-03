<?php
/**
 * Die Umsatzsteuersaetze der EU-Mitgliedstaaten aus der mitgelieferten Liste.
 *
 * Ein Satz, den das Lieferland nicht kennt, ging bis hierher still ins OSS: ein Tippfehler in der Steuertabelle von
 * WooCommerce (2 statt 20 fuer Oesterreich) stand als „AT 02,00“ in Feld 41 und in der OSS-Meldung. Die Pruefliste
 * prueft ihn jetzt gegen die Liste der EU-Kommission (`data/eu-ust-saetze.json`, mit Quelle, Stand und Wiedervorlage) und
 * nennt ihn gelb (G49). Erfunden wird nichts: Fehlt die Datei, laesst sie sich nicht lesen oder fehlt ein Land, schweigt
 * die Regel fuer dieses Land. 0 % ist ueberall moeglich (Befreiung, innergemeinschaftliche Lieferung, Ausfuhr) und kein
 * unbekannter Satz; unter 0 und ab 100 % nennt R1 die Bestellung rot.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * Welche Saetze ein Mitgliedstaat kennt.
 */
final class EuSaetze {

	/** Die mitgelieferte Liste, relativ zum Plugin. */
	public const DATEI = '/data/eu-ust-saetze.json';

	/** So nah muss ein Satz an einem der Liste liegen - wie die Kontenwahl (`LinePipeline`, `RATE_EPSILON`). */
	private const TOLERANZ = 0.001;

	/**
	 * Einmal je Anfrage gelesen.
	 *
	 * @var array{stand: string, saetze: array<string, array<int, float>>}|null
	 */
	private static ?array $liste = null;

	/**
	 * Die Liste - leer, wenn die Datei fehlt oder sich nicht lesen laesst (dann steht es im Protokoll).
	 *
	 * @return array{stand: string, saetze: array<string, array<int, float>>}
	 */
	public static function liste(): array {
		if ( null === self::$liste ) {
			$pfad        = SALDOFEST_DIR . self::DATEI;
			$roh         = is_readable( $pfad ) ? file_get_contents( $pfad ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled data file.
			self::$liste = self::aus_json( false === $roh ? '' : (string) $roh );
			if ( array() === self::$liste['saetze'] && class_exists( '\Saldofest\Log' ) && function_exists( 'get_option' ) ) {
				\Saldofest\Log::warn( 'eu_rates_unreadable', 'data/eu-ust-saetze.json could not be read; the checklist does not compare OSS rates.' );
			}
		}
		return self::$liste;
	}

	/**
	 * Vergessen, was `liste()` gelesen hat - fuer Proben.
	 */
	public static function vergiss(): void {
		self::$liste = null;
	}

	/**
	 * Die Liste aus dem Inhalt der Datei - rein. Je Land die Saetze ueber 0 aus allen Gruppen (normal, ermaessigt, stark
	 * ermaessigt, Zwischensatz); Griechenland unter dem Kuerzel, das WooCommerce fuehrt (GR statt EL). Was keine Zahl
	 * ist, faellt weg; ein Land ohne lesbaren Satz fehlt - dann schweigt die Regel fuer es.
	 *
	 * @param string $roh Inhalt von `data/eu-ust-saetze.json`.
	 * @return array{stand: string, saetze: array<string, array<int, float>>}
	 */
	public static function aus_json( string $roh ): array {
		$daten = json_decode( $roh, true );
		$aus   = array(
			'stand'  => '',
			'saetze' => array(),
		);
		if ( ! is_array( $daten ) || ! is_array( $daten['saetze'] ?? null ) ) {
			return $aus;
		}
		$aus['stand'] = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $daten['stand_der_quelle'] ?? '' ) ) ? (string) $daten['stand_der_quelle'] : '';
		foreach ( $daten['saetze'] as $kuerzel => $gruppen ) {
			$land = 'EL' === strtoupper( (string) $kuerzel ) ? 'GR' : strtoupper( (string) $kuerzel );
			if ( ! is_array( $gruppen ) || 1 !== preg_match( '/^[A-Z]{2}$/', $land ) ) {
				continue;
			}
			$saetze = array();
			foreach ( array( 'normal', 'ermaessigt', 'stark_ermaessigt', 'zwischensatz' ) as $gruppe ) {
				foreach ( is_array( $gruppen[ $gruppe ] ?? null ) ? $gruppen[ $gruppe ] : array( $gruppen[ $gruppe ] ?? null ) as $satz ) {
					if ( is_int( $satz ) || is_float( $satz ) ) {
						if ( (float) $satz > 0.0 && (float) $satz < 100.0 ) {
							$saetze[] = (float) $satz;
						}
					}
				}
			}
			if ( array() !== $saetze ) {
				sort( $saetze );
				$aus['saetze'][ $land ] = array_values( array_unique( $saetze, SORT_REGULAR ) );
			}
		}
		return $aus;
	}

	/**
	 * Kennt das Land diesen Satz? Null heisst „nicht zu sagen“ - kein Land in der Liste, kein Satz ueber 0, oder einer,
	 * den R1 ohnehin nennt. Rein.
	 *
	 * @param string                                                         $land  Steuergebiet (`EuCountries::destination()`).
	 * @param float                                                          $satz  Der Satz in Prozent.
	 * @param array{stand: string, saetze: array<string, array<int, float>>} $liste Aus `liste()` oder `aus_json()`.
	 */
	public static function kennt( string $land, float $satz, array $liste ): ?bool {
		$bekannt = $liste['saetze'][ strtoupper( $land ) ] ?? null;
		if ( null === $bekannt || $satz <= 0.0 || $satz >= 100.0 ) {
			return null;
		}
		foreach ( $bekannt as $wert ) {
			if ( abs( $wert - $satz ) < self::TOLERANZ ) {
				return true;
			}
		}
		return false;
	}
}
