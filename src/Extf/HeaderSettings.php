<?php
/**
 * EXTF header settings (Blaupause 5.1).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- pure layer without WordPress: typed developer-facing errors; the WP layer maps their codes to escaped German UI copy.

/**
 * Value object for the 31-field EXTF header. Validates the value ranges of
 * Blaupause 5.1; the clock is injected for reproducible output.
 */
final class HeaderSettings {

	public const CONSULTANT_PLACEHOLDER = 99999;
	public const CLIENT_PLACEHOLDER     = 1;

	/**
	 * Amtliche Laenge von Feld 17 (`kopfzeile-fields.json`).
	 */
	public const MAX_LABEL_LENGTH = 30;

	/**
	 * Amtliche Laenge von Feld 31 „Anwendungsinformation“ (`kopfzeile-fields.json`: `^["].{0,16}["]$`).
	 */
	public const MAX_APPLICATION_INFO_LENGTH = 16;

	/**
	 * Was Feld 31 tragen darf: Buchstaben, Ziffern, Leerzeichen, Punkt, Bindestrich, Plus, Unterstrich, Schraegstrich.
	 * DATEV laesst jedes Zeichen zu (`.`); ein Anfuehrungszeichen oder Semikolon zerbraeche aber das Feld, und eine
	 * Fassungsangabe braucht keines.
	 */
	private const APPLICATION_INFO_PATTERN = '/^[A-Za-z0-9 .+_\/-]*$/D';

	/**
	 * Beraternummer (placeholder 99999 when not configured).
	 *
	 * @var int
	 */
	public readonly int $consultant_number;

	/**
	 * Mandantennummer (placeholder 1 when not configured).
	 *
	 * @var int
	 */
	public readonly int $client_number;

	/**
	 * Kontenrahmen: '03' or '04'.
	 *
	 * @var string
	 */
	public readonly string $skr;

	/**
	 * First day of the fiscal year as MM-TT. Befund A-12: header field 13
	 * used to be hard-wired to 1 January. It is derived from this now, and
	 * any other start is refused instead of silently written wrong.
	 *
	 * @var string
	 */
	public readonly string $fiscal_year_start;

	/**
	 * Sachkontenlaenge 4-8.
	 *
	 * @var int
	 */
	public readonly int $account_length;

	/**
	 * Festschreibungs-Kennzeichen of header field 21 (0 or 1).
	 *
	 * @var int
	 */
	public readonly int $lock_flag;

	/**
	 * Calendar year of the batch period.
	 *
	 * @var int
	 */
	public readonly int $year;

	/**
	 * Calendar month of the batch period.
	 *
	 * @var int
	 */
	public readonly int $month;

	/**
	 * Lauf number (>= 1, Wiederholungslaeufe count up).
	 *
	 * @var int
	 */
	public readonly int $run_number;

	/**
	 * Injectable clock for the 17-digit created-at stamp.
	 *
	 * @var \DateTimeImmutable
	 */
	public readonly \DateTimeImmutable $generated_at;

	/**
	 * Welche der beiden Nummern im Kopf ein Platzhalter ist (Paket 3, LGP-0221-001, [824]) - aus den Einstellungen, wie sie
	 * hereinkamen: Nach dem Konstruktor steht in beiden Feldern eine Zahl, und eine echte Mandantennummer 1 sieht dann aus
	 * wie der Platzhalter.
	 *
	 * @var array{berater: bool, mandant: bool}
	 */
	public readonly array $platzhalter;

	/**
	 * Feld 31 „Anwendungsinformation“: welche Fassung den Stapel schrieb, etwa „Plugin 1.0.0“ - oder leer (Paket 3,
	 * LGP-0423-002, DECISIONS [829]).
	 *
	 * DATEV beschreibt das Feld als Verarbeitungskennzeichen der abgebenden Anwendung, bis 16 Zeichen. Bis zum 17.10.2026
	 * blieb es in beiden Schreibern leer, und ein Stapel aus Plugin 1.0.0 war von einem aus 1.0.4 am Kopf nicht zu
	 * unterscheiden - nach einem Fehler im Schreiber liess sich nicht sagen, wen er getroffen hat. Feld 9 („Exportiert
	 * von“) sagt weiter „Saldofest“; es fasst nur Wortzeichen.
	 *
	 * @var string
	 */
	public readonly string $application_info;

	/**
	 * Der Shop, den Feld 17 nennt (`Export\Dateinamen::shop()`), oder leer.
	 *
	 * @var string
	 */
	public readonly string $shop;

	/**
	 * Validate and freeze the header settings.
	 *
	 * @param int|null           $consultant_number Beraternummer 1001-9999999 or null (placeholder 99999).
	 * @param int|null           $client_number     Mandantennummer 1-99999 or null (placeholder 1).
	 * @param string             $skr               '03' or '04'.
	 * @param int                $account_length    Sachkontenlaenge 4-8.
	 * @param int                $lock_flag         Festschreibung header field: 0 or 1.
	 * @param int                $year              Calendar year of the period.
	 * @param int                $month             Calendar month of the period (1-12).
	 * @param int                $run_number        Lauf number >= 1.
	 * @param \DateTimeImmutable $generated_at      Injectable clock (Europe/Berlin wall time is used).
	 * @param string             $fiscal_year_start First day of the fiscal year, MM-TT ('01-01').
	 * @param string             $application_info  Feld 31, hoechstens 16 Zeichen (`fassungsangabe()`), oder leer.
	 * @param string             $shop              Der Shop fuer Feld 17 (`Export\Dateinamen::shop()`), oder leer.
	 *
	 * @throws InvalidHeader On any value outside its range.
	 */
	public function __construct(
		?int $consultant_number,
		?int $client_number,
		string $skr,
		int $account_length,
		int $lock_flag,
		int $year,
		int $month,
		int $run_number,
		\DateTimeImmutable $generated_at,
		string $fiscal_year_start = '01-01',
		string $application_info = '',
		string $shop = ''
	) {
		$consultant = $consultant_number ?? self::CONSULTANT_PLACEHOLDER;
		$client     = $client_number ?? self::CLIENT_PLACEHOLDER;

		if ( $consultant < 1001 || $consultant > 9999999 ) {
			throw new InvalidHeader(
				"Beraternummer out of range 1001-9999999: {$consultant}",
				null,
				array(
					'setting' => 'consultant_number',
					'value'   => $consultant,
				)
			);
		}
		if ( $client < 1 || $client > 99999 ) {
			throw new InvalidHeader(
				"Mandantennummer out of range 1-99999: {$client}",
				null,
				array(
					'setting' => 'client_number',
					'value'   => $client,
				)
			);
		}
		if ( '03' !== $skr && '04' !== $skr ) {
			throw new InvalidHeader( "SKR must be '03' or '04', got '{$skr}'", null, array( 'setting' => 'skr' ) );
		}
		if ( $account_length < 4 || $account_length > 8 ) {
			throw new InvalidHeader(
				"Sachkontenlaenge out of range 4-8: {$account_length}",
				null,
				array(
					'setting' => 'account_length',
					'value'   => $account_length,
				)
			);
		}
		if ( 0 !== $lock_flag && 1 !== $lock_flag ) {
			throw new InvalidHeader( "Festschreibung flag must be 0 or 1, got {$lock_flag}", null, array( 'setting' => 'lock_flag' ) );
		}
		if ( $month < 1 || $month > 12 ) {
			throw new InvalidHeader( "Month out of range 1-12: {$month}", null, array( 'setting' => 'period' ) );
		}
		if ( $year < 2000 || $year > 9999 ) {
			throw new InvalidHeader( "Year out of range: {$year}", null, array( 'setting' => 'period' ) );
		}
		if ( $run_number < 1 ) {
			throw new InvalidHeader( "Run number must be >= 1, got {$run_number}", null, array( 'setting' => 'run_number' ) );
		}
		// Befund A03a-08: Feld 17 fasst amtlich hoechstens 30 Zeichen
		// (`fixtures/datev/kopfzeile-fields.json`, Feld 17). „Saldofest
		// MM/JJJJ Lauf n" sind 23 Zeichen plus die Stellen der Laufnummer -
		// ab 10.000.000 also 31. Unerreichbar in einem Shop, der zwoelf
		// Stapel im Jahr schreibt, und trotzdem eine Grenze, die zwei
		// Zeilen kostet.
		//
		// Geprueft wird das ERGEBNIS, nicht eine ausgerechnete Laufnummer:
		// Wer den Text von Feld 17 aendert, bekommt die Grenze mit.
		$label = self::build_label( $month, $year, $run_number, $shop );
		if ( strlen( $label ) > self::MAX_LABEL_LENGTH ) {
			throw new InvalidHeader(
				'Bezeichnung (Feld 17) is ' . strlen( $label ) . ' characters, the field holds ' . self::MAX_LABEL_LENGTH . ": '{$label}'",
				null,
				array(
					'setting' => 'run_number',
					'value'   => $run_number,
				)
			);
		}
		if ( '01-01' !== $fiscal_year_start ) {
			throw new InvalidHeader(
				"Saldofest schreibt Buchungsstapel nur fuer ein Wirtschaftsjahr ab dem 1. Januar; eingestellt ist '{$fiscal_year_start}'.",
				null,
				array(
					'setting' => 'fiscal_year_start',
					'value'   => $fiscal_year_start,
				)
			);
		}

		if ( strlen( $application_info ) > self::MAX_APPLICATION_INFO_LENGTH || 1 !== preg_match( self::APPLICATION_INFO_PATTERN, $application_info ) ) {
			throw new InvalidHeader(
				'Anwendungsinformation (Feld 31) holds at most ' . self::MAX_APPLICATION_INFO_LENGTH . " plain characters: '{$application_info}'",
				null,
				array(
					'setting' => 'application_info',
					'value'   => $application_info,
				)
			);
		}

		$this->consultant_number = $consultant;
		$this->client_number     = $client;
		$this->application_info  = $application_info;
		$this->shop              = $shop;
		$this->platzhalter       = self::platzhalter( $consultant_number, $client_number );
		$this->skr               = $skr;
		$this->account_length    = $account_length;
		$this->lock_flag         = $lock_flag;
		$this->year              = $year;
		$this->month             = $month;
		$this->run_number        = $run_number;
		$this->generated_at      = $generated_at;
		$this->fiscal_year_start = $fiscal_year_start;
	}

	/**
	 * Header field 13: first day of the fiscal year, JJJJMMTT.
	 */
	public function fiscal_year_start_field(): string {
		return sprintf( '%04d%s', $this->year, str_replace( '-', '', $this->fiscal_year_start ) );
	}

	/**
	 * Whether Berater-/Mandantennummer still use the wizard placeholders
	 * (drives the G1 hint and the Begleitblatt notice).
	 */
	public function uses_placeholders(): bool {
		return $this->platzhalter['berater'] || $this->platzhalter['mandant'];
	}

	/**
	 * Rein: Traegt eine Datei mit diesen Einstellungen die Platzhalter?
	 *
	 * Befund A03b-06: Dieselbe Frage wurde an zwei Stellen verschieden
	 * beantwortet. Das Begleitblatt fragte nach den WERTEN (99999/1), die
	 * Pruefliste G1 fragte nach `null`. Ein Haendler, der 99999 von Hand
	 * eintraegt, bekam den einen Hinweis und den anderen nicht - und wer
	 * nichts eintrug, bekam beide, in zwei Wortlauten, auf einem Blatt.
	 *
	 * Der Katalog sagt, was gemeint ist: „Berater-/Mandantennummer auf
	 * Platzhalter." Das ist die Frage nach dem Wert, und `null` fuehrt zu
	 * ihm - also beides.
	 *
	 * Paket 3 (LGP-0221-001, [824]): je Nummer gefragt (`platzhalter()`), und die Mandantennummer 1 nur, wenn sie fehlt.
	 *
	 * @param int|null $consultant Beraternummer oder null.
	 * @param int|null $client     Mandantennummer oder null.
	 */
	public static function placeholders_in( ?int $consultant, ?int $client ): bool {
		$platzhalter = self::platzhalter( $consultant, $client );
		return $platzhalter['berater'] || $platzhalter['mandant'];
	}

	/**
	 * Rein: Welche der beiden Nummern ein Platzhalter ist - je Nummer (Paket 3, LGP-0221-001, DECISIONS [824]).
	 *
	 * Bis zum 17.10.2026 galt beides als Platzhalter, sobald EINE Nummer fehlte, 99999 war oder die Mandantennummer 1 -
	 * und das Begleitblatt druckte dann „99999 / 1 (Platzhalter …)“, auch wenn der Kopf der Datei „12345;1“ trug. Die 1 ist
	 * aber eine gueltige Mandantennummer (1 bis 99999), die eine Kanzlei vergibt; eine eingetragene 1 ist von der Vorgabe
	 * nur an `null` zu unterscheiden. Die Beraternummer 99999 dagegen vergibt DATEV keiner Kanzlei als ihre eigene - wer sie
	 * eintraegt, hat den Platzhalter abgeschrieben, und der Import scheitert wie ohne Nummer.
	 *
	 * @param int|null $consultant Beraternummer oder null.
	 * @param int|null $client     Mandantennummer oder null.
	 * @return array{berater: bool, mandant: bool}
	 */
	public static function platzhalter( ?int $consultant, ?int $client ): array {
		return array(
			'berater' => null === $consultant || self::CONSULTANT_PLACEHOLDER === $consultant,
			'mandant' => null === $client,
		);
	}

	/**
	 * Was Feld 31 fuer eine Fassung traegt: „Plugin 1.0.0“ - oder, wenn das nicht in 16 Zeichen passt, die Fassung allein,
	 * und wenn auch die nicht passt, nichts (Paket 3, LGP-0423-002, DECISIONS [829]).
	 *
	 * Rein und an einer Stelle, damit die Fassung eines Stapels nie an einer zu langen Zeichenkette scheitert: Lieber ein
	 * leeres Feld 31 als kein Stapel. Zwilling: `fassungsangabe()` in `saas/lib/extf/header.ts`.
	 *
	 * @param string $wer     Wer schreibt, etwa „Plugin“.
	 * @param string $fassung Die Fassung, etwa „1.0.0“.
	 */
	public static function fassungsangabe( string $wer, string $fassung ): string {
		$fassung = trim( $fassung );
		foreach ( array( trim( $wer . ' ' . $fassung ), $fassung ) as $kandidat ) {
			if ( '' !== $fassung && strlen( $kandidat ) <= self::MAX_APPLICATION_INFO_LENGTH && 1 === preg_match( self::APPLICATION_INFO_PATTERN, $kandidat ) ) {
				return $kandidat;
			}
		}
		return '';
	}

	/**
	 * First day of the period as JJJJMMTT (header field 15).
	 */
	public function period_start(): string {
		return sprintf( '%04d%02d01', $this->year, $this->month );
	}

	/**
	 * Last day of the period as JJJJMMTT (header field 16).
	 */
	public function period_end(): string {
		$last_day = (int) ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $this->year, $this->month ) ) )
			->modify( 'last day of this month' )
			->format( 'd' );
		return sprintf( '%04d%02d%02d', $this->year, $this->month, $last_day );
	}

	/**
	 * Batch label of header field 17.
	 */
	public function label(): string {
		return self::build_label( $this->month, $this->year, $this->run_number, $this->shop );
	}

	/**
	 * Der Text von Feld 17, an einer Stelle (Befund A03a-08).
	 *
	 * Der Konstruktor braucht ihn, bevor es die Eigenschaften gibt - und
	 * zweimal ausgeschrieben waere er zweimal aenderbar.
	 *
	 * Zwei Shops eines Unternehmens beim selben Mandanten schrieben denselben Monat
	 * als „Saldofest 06/2026 Lauf 1“ - in DATEV zwei Stapel mit gleicher Bezeichnung und gleichem Zeitraum, und das Blatt
	 * sagt „gueltig ist der hoechste Lauf“. Mit einem Shop nennt Feld 17 ihn: „Gartenbedarf-Nord 06/2026 L1“, der Shop
	 * auf den Platz gekuerzt, den 30 Zeichen lassen (`Export\Dateinamen::kuerzen()`). Woher der Stapel kommt, sagt
	 * weiter Feld 9 („Saldofest“). Ohne Shop bleibt der Text, wie er war. Zwilling: `bezeichnung()` im
	 * Dienst; die Faelle stehen in der gemeinsamen Datei der Dateinamen.
	 *
	 * @param int    $month      Monat.
	 * @param int    $year       Jahr.
	 * @param int    $run_number Laufnummer.
	 * @param string $shop       Der Shop (`Export\Dateinamen::shop()`), oder leer.
	 */
	public static function build_label( int $month, int $year, int $run_number, string $shop = '' ): string {
		$hinten = sprintf( ' %02d/%04d L%d', $month, $year, $run_number );
		$platz  = self::MAX_LABEL_LENGTH - strlen( $hinten );
		$shop   = $platz > 0 ? \Saldofest\Export\Dateinamen::kuerzen( trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $shop ), '-' ), $platz ) : '';
		if ( '' !== $shop ) {
			return $shop . $hinten;
		}
		return sprintf( 'Saldofest %02d/%04d Lauf %d', $month, $year, $run_number );
	}

	/**
	 * 17-digit created-at stamp JJJJMMTTHHMMSSFFF in Europe/Berlin wall time.
	 */
	public function timestamp17(): string {
		$berlin = $this->generated_at->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) );
		return $berlin->format( 'YmdHis' ) . $berlin->format( 'v' );
	}
}
