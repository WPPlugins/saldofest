<?php
/**
 * Begleitblatt PDF (Blaupause 5.8) - local edition.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

use Saldofest\Extf\Cp1252;
use Saldofest\Money;
use Saldofest\Vendor;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the companion sheet as a one/two-page PDF via FPDF. FPDF core
 * fonts expect CP1252, so all text runs through the shared encoder.
 *
 * DIESES BLATT IST IMMER DEUTSCH - und das ist eine Entscheidung, keine
 * Nachlaessigkeit (Befund R-144).
 *
 * Bis zum 21.09.2026 gingen zwei Saetze dieses Blattes durch `_n()` und
 * dreissig nicht. Das ist die schlechteste der drei moeglichen Lagen: Ein
 * Shop mit englischer Oberflaeche und einer geladenen Uebersetzung haette
 * ein halb englisches Blatt an eine deutsche Kanzlei geschickt.
 *
 * Die andere Richtung - alles uebersetzbar - kann dieses Produkt gar nicht
 * gehen: Die Saetze des Blattes stehen in `CompanionText::SENTENCES` und
 * `CompanionSheet::NOTES`, und ein `const`-Feld in PHP traegt keinen
 * Funktionsaufruf. Sie sind ausserdem der GETEILTE Vertrag mit dem Dienst
 * (`fixtures/companion-sentences.json`), und eine TypeScript-Seite hat keine
 * WordPress-Textdomaene.
 *
 * Bleibt die dritte Lage, und sie ist auch die richtige: Das Begleitblatt
 * reist mit einem DATEV-Buchungsstapel zu einer deutschen Kanzlei. Es nennt
 * deutsche Paragrafen, deutsche Kontenrahmen und deutsche Belegfelder. Ein
 * uebersetztes Begleitblatt haette keinen Leser.
 *
 * `BegleitblattKanzleiTest::testAufDemBlattRuftNiemandDieUebersetzung()`
 * haelt das fest - fuer alle vier Dateien des Blattes, nicht fuer die zwei
 * Zeilen, an denen es aufgefallen ist.
 */
final class Companion {

	/**
	 * Der linke Rand des Blattes.
	 *
	 * Befund G9-16: Hier stand nichts, und FPDFs Vorgabe ist 1 cm rundum.
	 * Jede Zeile des erzeugten Blattes begann damit bei x = 11,00 mm. Das
	 * Begleitblatt ist aber das eine Dokument dieses Produkts, das die Kanzlei
	 * **abheftet**; der deutsche Heftrand ist 20-25 mm, und bei 10 mm geht die
	 * Lochung durch die linke Spalte. Die Rechnung zeichnet aus demselben
	 * Grund ab 20 mm.
	 *
	 * Paket 3 ([821], LGP-0224-014): Der Wert steht im Blattvertrag - das Blatt des Dienstes hatte 24,7 mm und begruendete
	 * sie mit einer Regel, nach der dieses Blatt falsch waere. Beide lesen ihn jetzt von dort.
	 */
	public const RAND_LINKS_MM = CompanionSheet::MARGIN_LEFT_MM;

	/** Oben und rechts: genug Luft fuer jeden Drucker mit unbedruckbarem Rand. */
	public const RAND_OBEN_MM = 14.0;

	/** Rechts dasselbe wie oben; die Spaltenbreiten darunter sind relativ gesetzt. */
	public const RAND_RECHTS_MM = 14.0;

	/** Unten: Platz fuer die Fusszeile mit Shop, Zeitraum, Lauf und Seitenzahl (`CompanionPdf::Footer()`). */
	public const RAND_UNTEN_MM = 18.0;

	/** Haengender Einzug einer Aufzaehlung (LGP-0206-023): Folgezeilen fluchten mit dem Text, nicht mit dem Punkt. */
	public const PUNKT_MM = 3.5;

	/**
	 * Die Breite der Beschriftungsspalte von Zuordnungen und Summen.
	 *
	 * Befund G9-17: `Cell()` bricht nicht um und schneidet nicht ab. Eine
	 * Zahlartbezeichnung kommt aus dem Shop - der Haendler vergibt sie -, und
	 * ab etwa 110 Zeichen lief sie ueber die Kontonummer und ueber den Rand
	 * hinaus. Die Kontonummer ist genau das, wonach die Kanzlei sucht.
	 */
	public const LABEL_MM = 120.0;

	/**
	 * Die Breiten der fuenf Spalten der Tabelle „Umsatzsteuer je Steuersatz“, in Millimetern (Paket 3, [811]) - zusammen
	 * die Satzbreite des Blattes (210 mm minus beide Raender). Der Satz schmal, die Steuer der Bestellungen breit: Ihr
	 * Kopf ist der laengste. `BegleitblattRundungTest` haelt jeden Kopf in seiner Spalte.
	 *
	 * @var array<int, float>
	 */
	public const STEUER_SPALTEN_MM = array( 22.0, 36.0, 36.0, 46.0, 36.0 );

	/**
	 * Die Breiten der fuenf Spalten der Tabelle „Erloese je Konto“, in Millimetern (Paket 3, [824]) - zusammen die
	 * Satzbreite. Das Konto breit genug fuer „8320 · EL 24,00 %“, die vier Betraege gleich.
	 *
	 * @var array<int, float>
	 */
	public const ERLOES_SPALTEN_MM = array( 40.0, 34.0, 34.0, 34.0, 34.0 );

	/**
	 * Was `AliasNbPages()` beim Ausgeben durch die Seitenzahl ersetzt.
	 *
	 * Steht hier statt in `CompanionPdf`, weil beide Seiten dieselbe
	 * Zeichenkette meinen muessen: Wer sie in der Fusszeile schreibt, und wer
	 * sie FPDF als Platzhalter nennt.
	 */
	public const SEITEN_ALIAS = '{nb}';

	/**
	 * Ab welcher Groesse ein Belegbilder-Paket angekuendigt wird.
	 *
	 * Befund G9-21: `fixtures/datev/belegtransfer-rules.md` haelt als normativ
	 * fest, dass die ZIP hoechstens 465 MB haben darf und **DATEV empfiehlt,
	 * Datenpakete auf maximal 100 MB zu begrenzen** (Abbruch-/
	 * Timeout-Vermeidung). Die harte Grenze prueft `PackageBuilder`. Fuer die
	 * Empfehlung gab es nirgends etwas: kein Schwellwert, keine Warnung, kein
	 * Satz. Ein Shop mit 2.000 Rechnungen schickt 150 MB, der Belegtransfer
	 * bricht ab, und die Kanzlei sitzt vor einem Fehler, den niemand
	 * angekuendigt hat. Die Entscheidung, NICHT zu teilen, ist richtig und
	 * dokumentiert ([8]); das Verschweigen ist es nicht.
	 *
	 * Paket 3 ([821], LGP-0224-003): dezimal - 100 MB sind 100.000.000 Byte (DIN 1301, IEC 80000-13). Hier stand
	 * 100 × 1024 × 1024, und das Blatt schrieb Mebibyte als „MB“: Ein Paket von 102.000.000 Byte stand als „97,27 MB“
	 * ohne Hinweis da, obwohl es DATEVs 100 MB ueberschreitet.
	 */
	public const PAKET_RICHTGROESSE_BYTES = 100 * 1000 * 1000;

	/**
	 * Wie viele Rundungsausgleiche das Blatt einzeln nennt, bevor ein Sammelsatz den Rest zaehlt (Paket 3, [821];
	 * LGP-0224-021) - dieselbe Bauart und dieselbe Zahl wie die bereinigten Belegnummern (A-7).
	 */
	public const RUNDUNG_EINZELN = 20;

	/**
	 * Characters this sheet had to replace, in order of appearance.
	 *
	 * @var string[]
	 */
	private static array $replaced = array();

	/**
	 * Characters this sheet wrote as a similar letter - „Ł“ as „L“ (Paket 3, [821]; LGP-0224-010, A09-07).
	 *
	 * @var string[]
	 */
	private static array $transliterated = array();

	/**
	 * Vor dem wievielten Abschnitt der zweite Durchgang eine neue Seite beginnt (LGP-5010-007, Paket 2, Schritt 6.7).
	 *
	 * @var int|null
	 */
	private static ?int $umbruch_vor = null;

	/**
	 * Wie viele Abschnitte der laufende Durchgang gezeichnet hat.
	 *
	 * @var int
	 */
	private static int $abschnitte = 0;

	/**
	 * Ob der Fusssatz im laufenden Durchgang allein auf eine neue Seite musste.
	 *
	 * @var bool
	 */
	private static bool $fuss_allein = false;

	/**
	 * Render the companion sheet.
	 *
	 * LGP-0326-003: through `VendorNotices`, like the invoice - a deprecation
	 * raised by FPDF on a newer PHP must not end up in front of the PDF bytes.
	 *
	 * @param array<string, mixed> $data Aggregates from ExportService.
	 * @return string PDF bytes.
	 */
	public static function render( array $data ): string {
		return \Saldofest\VendorNotices::shielded( static fn (): string => self::render_twice( $data ) );
	}

	/**
	 * Kein Blatt Papier fuer einen Absatz (LGP-5010-007, Paket 2, Schritt 6.7; wie das Blatt des Dienstes).
	 *
	 * Passt der Fusssatz nicht mehr auf die letzte Seite, zeichnet ein zweiter Durchgang das Blatt noch einmal und
	 * beginnt die neue Seite schon vor dem letzten Abschnitt - dann traegt Seite 2 einen Abschnitt und den Fusssatz.
	 *
	 * @param array<string, mixed> $data Aggregates from ExportService.
	 * @return string PDF bytes.
	 */
	private static function render_twice( array $data ): string {
		self::$umbruch_vor = null;
		$pdf               = self::render_sheet( $data );
		if ( self::$fuss_allein && self::$abschnitte > 0 ) {
			self::$umbruch_vor = self::$abschnitte;
			$pdf               = self::render_sheet( $data );
			self::$umbruch_vor = null;
		}
		return $pdf;
	}

	/**
	 * The sheet itself (see render()).
	 *
	 * @param array<string, mixed> $data Aggregates from ExportService.
	 * @return string PDF bytes.
	 */
	private static function render_sheet( array $data ): string {
		// Befund P22/R3-09: `Cp1252::encode()` bietet den Sammelparameter
		// seit jeher an, und dieses Blatt hat ihn nie benutzt - die
		// Ersetzungen fielen still weg. Die DATEV-Datei weist ihre
		// dagegen aus (ExtfWriter). Ein statisches Feld, weil `t()` an
		// neunzehn Stellen gerufen wird; es wird hier zurückgesetzt, und
		// `render()` läuft synchron von hier bis zum Output.
		self::$replaced       = array();
		self::$transliterated = array();
		self::$abschnitte     = 0;
		self::$fuss_allein    = false;
		self::fpdf_base();
		$pdf = new CompanionPdf( 'P', 'mm', 'A4' );
		// Befund G9-23: Der PDF-Titel hiess „Saldofest Begleitblatt", die
		// Ueberschrift auf dem Blatt „Saldofest — Begleitblatt zum
		// Buchungsstapel" - zwei Namen fuer ein Dokument, und im Dateimanager
		// und im Betrachterfenster stand der kuerzere. Der laengere gewinnt,
		// weil er die Frage beantwortet, wozu dieses PDF gehoert (A03b-07).
		// Und er geht ROH hinein: `$isUTF8 = true` ist hier die Wahrheit,
		// waehrend `t()` CP1252-Bytes erzeugt, die FPDF danach als Latin-1
		// laese - aus dem Gedankenstrich (0x97) wuerde ein Steuerzeichen.
		// Paket 3 ([821], LGP-0224-009): und mit Shop, Monat und Lauf, wie das Blatt des Dienstes seit D-6-058 - der feste
		// Titel stand bei jedem Mandanten und jedem Monat gleich in Betrachter, Taskleiste und Ablage. Dazu Autor, Gegenstand
		// und Erzeuger; Sprache und „Titel statt Dateiname“ setzt `CompanionPdf::_putcatalog()`.
		$pdf->SetTitle( self::pdf_titel( $data ), true );
		$pdf->SetAuthor( 'Saldofest', true );
		$pdf->SetSubject( 'DATEV-Buchungsstapel', true );
		$pdf->SetCreator( 'Saldofest', true );
		$pdf->SetMargins( self::RAND_LINKS_MM, self::RAND_OBEN_MM, self::RAND_RECHTS_MM );
		$pdf->SetAutoPageBreak( true, self::RAND_UNTEN_MM );
		$pdf->AliasNbPages( self::SEITEN_ALIAS );
		$pdf->sf_fusszeile = self::t( self::fusszeile( $data ) );
		$pdf->AddPage();

		$settings = $data['settings'];
		$skr      = 'skr04' === $settings['skr'] ? 'SKR04' : 'SKR03';

		// --- Kopf -------------------------------------------------------
		// [577] (O-1-005, O-1-032, O-1-003): ein Kopfblock mit einer Angabe je
		// Zeile, der Monat mit Namen wie auf jeder anderen Flaeche, und die
		// zwei Nummern, mit denen die Datei beim Import steht oder faellt.
		$pdf->SetFont( 'Helvetica', 'B', 14 );
		$pdf->Cell( 0, 8, self::t( CompanionText::say( 'sheet_title' ) ), 0, 1 );
		$pdf->Ln( 1 );
		self::kopfzeile( $pdf, 'Shop', self::shop_name( $data ) );
		self::kopfzeile(
			$pdf,
			'Zeitraum',
			sprintf( '%s · Lauf %d', self::monat( (string) $data['period'] ), (int) $data['run_number'] )
		);
		// In derselben Zeile, womit das Blatt entstand (GoBD Rz. 80) - wie das Blatt des Dienstes.
		self::kopfzeile( $pdf, 'Erstellt am', $data['created_at']->format( 'd.m.Y, H:i' ) . ' Uhr · ' . self::erzeugt_mit( $data ) );
		self::kopfzeile( $pdf, 'Beraternummer / Mandantennummer', self::numbers_label( $data ) );
		// Befund R-034: Drei Werte der DATEV-Kopfzeile entscheiden, ob der
		// Stapel in den Mandanten passt - Sachkontenlaenge (Feld 14),
		// Festschreibung (Feld 21) und der Beginn des Wirtschaftsjahres
		// (Feld 13). Sie standen in der CSV, und die Kanzlei musste sie dort
		// in einem Editor nachsehen: Ein Stapel mit vierstelligen
		// Sachkonten, der in einen Mandanten mit fuenfstelligen laeuft, ist
		// beim Import ein Haufen unbekannter Konten. Und ob die Buchungen
		// festgeschrieben ankommen, entscheidet, ob die Kanzlei sie noch
		// aendern kann - das ist die erste Frage, die sie stellt.
		self::kopfzeile( $pdf, 'Sachkontenlänge', self::account_length_label( $data ) );
		self::kopfzeile( $pdf, 'Festschreibung', self::lock_flag_label( $data ) );
		self::kopfzeile( $pdf, 'Wirtschaftsjahr ab', self::fiscal_year_label( $data ) );
		// Befund G9-20: Das Blatt nannte keine der drei Dateien, zu denen es
		// gehoert - und die 64 Zeichen Pruefsumme standen ohne Gegenstand da.
		// Die Kanzlei hat drei Dateien im Umschlag; sie muss lesen koennen,
		// WELCHE gemeint ist und womit sie sie nachrechnet.
		$batch_name = trim( (string) ( $data['batch_file_name'] ?? '' ) );
		if ( '' !== $batch_name ) {
			self::kopfzeile( $pdf, 'Buchungsstapel', $batch_name );
		}
		self::kopfzeile( $pdf, 'SHA-256 des Buchungsstapels', (string) $data['sha256'] );
		$package_name = trim( (string) ( $data['package_file_name'] ?? '' ) );
		if ( true === ( $data['has_package'] ?? false ) && '' !== $package_name ) {
			self::kopfzeile( $pdf, 'Belegbilder-Paket', $package_name . self::package_size_label( $data ) );
		}
		$pdf->Ln( 3 );

		if ( $data['run_number'] > 1 ) {
			$pdf->SetFont( 'Helvetica', 'B', 9 );
			// Befund A1-03: 4.7 asks for "ersetzt Lauf {n-1} vom {Datum};
			// Unterschiede: {Zeilen-Delta, Summen-Delta}". This printed the
			// run number alone, which is derivable from the file name and
			// states nothing - the same sentence the service replaced in M-1.
			$pdf->MultiCell( 0, 5, self::fliesstext( self::repeat_sentence( $data ) ), 0, 'L' );
			$pdf->SetFont( 'Helvetica', '', 9 );
			$pdf->Ln( 2 );
		}

		if ( true === ( $data['has_package'] ?? false ) ) {
			// Verbatim package hint (Blaupause 5.12), from the sheet contract
			// both editions read - it used to stand only here (Befund A2-10).
			$pdf->MultiCell( 0, 5, self::fliesstext( CompanionSheet::note( 'package_import_hint' ) ), 0, 'L' );
			$pdf->Ln( 2 );
		}

		// --- Kontenzuordnung ---------------------------------------------
		// Befund 19-1: which rows a sheet must carry is a CONTRACT now
		// (fixtures/companion-sheet.json), not a list each edition keeps for
		// itself. This one was the shorter of the two by five accounts on the
		// service side - and both editions forgot the misc-revenue account
		// the service actually books onto.
		// Befund A03b-07: Der Kontenrahmen gehoert in die Ueberschrift - eine
		// Kanzlei, die nach SKR04 importiert, muss die Lesart der Liste
		// darunter sehen. Der Dienst hatte ihn nicht; jetzt haben beide
		// denselben Satz.
		// LGP-0206-020 (Paket 2, Schritt 6.7): only the accounts this batch books on - an empty batch books on none, and
		// then the section is left out, as on the service's sheet.
		$used   = isset( $data['used_accounts'] ) ? array_map( 'intval', (array) $data['used_accounts'] ) : null;
		$konten = CompanionSheet::account_rows( (array) $settings, 'plugin', $used );
		if ( array() !== $konten ) {
			self::heading( $pdf, CompanionText::say( 'mapping_heading', array( 'skr' => $skr ) ) );
			foreach ( $konten as $row ) {
				// Paket 3 (LGP-0220-016, [824]): Eine Zeile auf Bank 1 des Kontenrahmens sagt es selbst.
				self::mapping_row( $pdf, self::bank_eins_label( (string) ( $settings['skr'] ?? '' ), $row['label'], $row['account'] ), $row['account'] );
			}
			$pdf->SetFont( 'Helvetica', 'I', 8 );
			// Paket 3 (LGP-0416-017, [805]): und woraus die Steuer der Inlandsumsaetze entsteht - die Automatik der Konten.
			// Paket 3 ([797] 2, [811], LGP-5156-001): und dass DATEV sie aus dem Brutto je Zeile rechnet, WooCommerce je
			// Position - bis zum 16.10.2026 stand dazu nichts, und das Blatt sagte, die Werte von WooCommerce wuerden „nicht
			// neu berechnet“ (bis [801]).
			// Paket 3 ([821], LGP-5107-021): die Konventionskonten nur, wenn die Tabelle darueber eines zeigt.
			$sf_konvention = self::konventionssatz( array_column( $konten, 'account' ) );
			$pdf->MultiCell( 0, 4, self::fliesstext( ( '' === $sf_konvention ? '' : $sf_konvention . ' ' ) . CompanionSheet::note( 'mapping_changeable' ) . ' ' . CompanionSheet::note( 'automatik' ) . ' ' . CompanionSheet::note( 'tax_from_lines' ) ), 0, 'L' );
			$pdf->Ln( 2 );
		}

		// --- Summenblock ------------------------------------------------
		self::heading( $pdf, 'Summen' );
		foreach ( self::summary_rows( $data, 'plugin' ) as $row ) {
			self::sum_row( $pdf, $row['label'], $row['value'] );
		}
		// Befund R-155: „Summe Soll = Summe Haben" ist die Kontrollzahl, gegen
		// die die Kanzlei den Import prueft (6.2 Nr. 4). Warum die beiden
		// Summen gleich sind und was in der Zahl steckt, stand seit [577] nur
		// im Quelltextkommentar - eine Kontrollzahl, die niemand erklaert, ist
		// eine Zahl, gegen die niemand prueft.
		$pdf->SetFont( 'Helvetica', 'I', 8 );
		$pdf->MultiCell( 0, 4, self::fliesstext( CompanionSheet::note( 'batch_total_reading' ) ), 0, 'L' );
		$pdf->Ln( 2 );

		// --- Erloese je Konto ------------------------------------------------
		// Paket 3 (LGP-0206-009, LGP-0223-009, LGP-0428-008, [824]): je Erloeskonto, wie DATEV es nach dem Import zeigt -
		// Umsatz, Erstattungen, Netto und Steuer, gerechnet im Monatsstand (`ErloeseJeKonto`) aus den Zeilen der Datei.
		$sf_erloese = self::erloes_zeilen( (array) ( $data['erloese_je_konto'] ?? array() ) );
		if ( array() !== $sf_erloese ) {
			self::heading( $pdf, CompanionSheet::REVENUE_PER_ACCOUNT_HEADING );
			self::tabelle( $pdf, CompanionSheet::REVENUE_PER_ACCOUNT_COLUMNS, $sf_erloese, self::ERLOES_SPALTEN_MM );
			$pdf->SetFont( 'Helvetica', 'I', 8 );
			$pdf->MultiCell( 0, 4, self::fliesstext( CompanionSheet::note( 'revenue_per_account_reading' ) ), 0, 'L' );
			$pdf->Ln( 2 );
		}

		// --- Umsatzsteuer je Steuersatz -----------------------------------
		// Paket 3 ([797] 2, [811]; LGP-5156-001, LGP-0285-002, LGP-0292-006): offengelegt, nicht korrigiert. Je Satz ab
		// 1,00 € Unterschied das Brutto der Zeilen, die Steuer, die DATEV daraus rechnet, die der Bestellungen und die
		// Differenz - gerechnet im Monatsstand (`SteuerJeSatz`), hier nur gedruckt. Darunter, was die Tabelle zeigt und dass
		// die Kanzlei ueber § 14c UStG entscheidet; ohne Zeile keine Tabelle und kein Satz.
		$sf_steuer = self::steuer_zeilen( (array) ( $data['steuer_je_satz'] ?? array() ) );
		if ( array() !== $sf_steuer ) {
			self::heading( $pdf, CompanionSheet::TAX_PER_RATE_HEADING );
			self::steuertabelle( $pdf, $sf_steuer );
			$pdf->SetFont( 'Helvetica', 'I', 8 );
			$pdf->MultiCell( 0, 4, self::fliesstext( str_replace( '{schwelle}', Money::format_eur( CompanionSheet::TAX_PER_RATE_THRESHOLD_CENTS ), CompanionSheet::note( 'tax_per_rate_reading' ) ) ), 0, 'L' );
			$pdf->Ln( 2 );
		}

		// --- Belegabschnitt ---------------------------------------------
		self::heading( $pdf, 'Belege' );
		$pdf->SetFont( 'Helvetica', '', 9 );
		$pdf->MultiCell( 0, 5, self::fliesstext( CompanionSheet::note( 'beleg_rule' ) ), 0, 'L' );
		// Befund C2-15: der Dienst druckte diese Zahlen, das Plugin nicht -
		// zwei Ausgaben desselben Dokuments zeigten Verschiedenes. 5.8
		// verlangt sie, und der Satz kommt jetzt aus dem Blattvertrag.
		$pdf->MultiCell(
			0,
			5,
			self::fliesstext(
				strtr(
					CompanionSheet::note( 'beleglink_counts' ),
					array(
						'{with}'    => (string) (int) ( $data['lines_with_image'] ?? 0 ),
						'{without}' => (string) (int) ( $data['lines_without_image'] ?? 0 ),
						'{total}'   => (string) (int) ( $data['line_count'] ?? 0 ),
						'{images}'  => (string) (int) ( $data['image_count'] ?? 0 ),
					)
				)
			),
			0,
			'L'
		);
		// Befund G9-23: Die Zeile darueber nennt Zahlen und sagt nicht, WO die
		// Bilder liegen. Die Kanzlei zaehlt „zu 12 von 30 Buchungszeilen liegt
		// ein Bild vor" und sucht danach im Umschlag. Der Satz steht nur, wenn
		// das Paket wirklich dabei ist - ein Hinweis auf eine ZIP, die nicht
		// im Umschlag liegt, ist schlimmer als keiner.
		if ( true === ( $data['has_package'] ?? false ) && '' !== $package_name ) {
			$pdf->MultiCell(
				0,
				5,
				self::fliesstext(
					// LGP-1001-001 (Paket 2, Schritt 6.7): der Satz aus dem Blattvertrag - beide Blaetter sagen ihn gleich.
					str_replace( '{package}', $package_name, CompanionSheet::note( 'package_location' ) )
				),
				0,
				'L'
			);
		} else {
			// Befund R-079: Ohne Paket zaehlte das Blatt hier nur „0" und
			// schwieg dazu - und die Kanzlei suchte im Umschlag nach Bildern,
			// die nie dabei waren. Der Satz dafuer steht seit A2-10 im
			// Blattvertrag und war fuer den Dienst reserviert, obwohl der
			// lokale Export der Fall ist, in dem er fast immer gilt: Das Paket
			// entsteht nur, wenn der Haendler es ausdruecklich einschaltet.
			$pdf->MultiCell( 0, 5, self::fliesstext( CompanionSheet::note( 'invoice_images_not_included' ) ), 0, 'L' );
		}
		$pdf->Ln( 1 );

		// [577] (O-1-050): kein Abschnitt "Eingangsrechnungen" auf dem Blatt
		// des Plugins. Der lokale Export hat keine, und ein Satz, der der
		// Kanzlei einen Dienst nennt, den der Haendler nicht hat, ist Werbung
		// auf einem Buchhaltungsbeleg.

		// --- Zaehlweise --------------------------------------------------
		self::heading( $pdf, 'Zählweise' );
		// Paket 2, Schritt 7.7: eine Erlaeuterung, die jeden Monat gleich lautet - wie auf dem Blatt des Dienstes in der
		// Schrift der Erlaeuterungen (8 pt, kursiv).
		$pdf->SetFont( 'Helvetica', 'I', 8 );
		// C2-17: derselbe Absatz stand mit zwei Wortlauten auf zwei Blaettern
		// derselben Firma. Er steht jetzt in fixtures/companion-sentences.json.
		$pdf->MultiCell( 0, 4, self::fliesstext( CompanionText::say( 'counting' ) ), 0, 'L' );
		$pdf->Ln( 1 );

		// --- Meldungen der Pruefliste (LGP-0301-012: bis [818] „Offene Punkte“ - auch ueber Saetzen, die sagen, dass
		// nichts offen ist) ---------------------------------------------------
		// Befund R-015: Die gelben Befunde standen hier zwischen den Hinweisen
		// des Blattes - woertlich, wie der HAENDLER sie auf seinem Bildschirm
		// liest. Auf einem Blatt, das die KANZLEI liest, sagt „besprechen Sie
		// diesen Fall mit Ihrer Kanzlei" ihr, sie solle sich selbst fragen,
		// und „Setzen Sie bezahlte Bestellungen in WooCommerce auf
		// Abgeschlossen" schickt sie an einen Bildschirm, den sie nicht hat.
		//
		// Jeden Prueflistensatz in zwei Stimmen zu pflegen hiesse, hundert
		// Saetze zu verdoppeln - und die zweite Fassung liefe binnen eines
		// Gangs von der ersten weg. Das Blatt sagt stattdessen EINMAL, wessen
		// Stimme da spricht, und stellt die Befunde unter eine eigene
		// Ueberschrift: Die Kanzlei sieht auf einen Blick, was Zitat aus dem
		// Shop ist und was das Blatt selbst ihr sagt.
		$befunde = array();
		foreach ( (array) ( $data['findings'] ?? array() ) as $finding ) {
			if ( 'yellow' === ( $finding['severity'] ?? '' ) ) {
				// Befund A03b-01: ohne das Ziel-Ende. Ein Blatt, das die
				// Kanzlei liest, hat keinen Weg zu den Einstellungen des
				// Shops - und der Pfeil dorthin wird hier zu einem
				// Fragezeichen, das sich selbst als Zeichen der Daten meldet.
				$befunde[] = \Saldofest\Extf\Cp1252::without_destination( (string) $finding['text'] );
			}
		}
		if ( array() !== $befunde ) {
			self::heading( $pdf, 'Meldungen der Prüfliste' );
			$pdf->SetFont( 'Helvetica', 'I', 8 );
			$pdf->MultiCell( 0, 4, self::fliesstext( CompanionSheet::note( 'findings_voice' ) ), 0, 'L' );
			$pdf->SetFont( 'Helvetica', '', 9 );
			foreach ( $befunde as $befund ) {
				self::punkt( $pdf, $befund );
			}
			$pdf->Ln( 1 );
		}

		// --- Hinweise ----------------------------------------------------
		$hints = array();
		// Befund A22a-10: Die Reihenfolge der Hinweise war auf beiden Blaettern
		// ein Zufall der Auswertungsreihenfolge - der Dienst begann mit den
		// gelben Befunden, das Plugin mit dem Platzhalter-Satz, und dieselbe
		// Lage las sich auf zwei Blaettern in zwei Reihenfolgen. Festgelegt:
		// zuerst die BEFUNDE (das ist die Antwort auf die Frage, die die
		// Kanzlei stellt), dann die Hinweise des Blattes selbst, zuletzt die
		// Kodierwarnungen - die sagen etwas ueber Zeichen, nicht ueber Geld.
		// Befund C2-07: die GELBEN Befunde der Prüfliste standen auf dem
		// Blatt des Dienstes und auf dem des Plugins nicht - dieselbe
		// Prüfung, zwei Blätter, ein Blatt schweigt. Seit R-015 stehen sie
		// eine Ueberschrift weiter oben, unter ihrem eigenen Namen.
		// Befund A22b-02: Was eine bewusste Freigabe aus dem Lauf genommen hat,
		// steht hier - mit Nummer. Genau das sagt der R6-Satz zu, und genau
		// das tut der Dienst seit C8-17.
		// Paket 2, Schritt 7.7 (LGP-5151-005): Bis hierher nannte das Blatt hoechstens zwanzig Nummern - ohne Hinweis auf die
		// uebrigen - und weder Waehrung noch Betrag noch Datum. Die Kanzlei, die diese Vorgaenge einzeln bucht, hatte nichts
		// als Nummern, und nicht einmal alle. Jetzt nennt der Satz jede Nummer, und mit dem Monatsstand steht jeder Vorgang
		// mit Datum und Betrag unter „Nicht gebucht“ weiter unten (`waived_details`, `Draht::fremde()`).
		$sf_details = (array) ( $data['waived_details'] ?? array() );
		$sf_unten   = array() === $sf_details ? '' : ' Datum und Betrag jeder einzelnen stehen unter „Nicht gebucht“.';
		if ( array() !== (array) ( $data['waived_orders'] ?? array() ) ) {
			$sf_waived = (array) $data['waived_orders'];
			// Befund R-144: Hier stand `_n()` - einer von zwei uebersetzbaren
			// Saetzen auf einem Blatt, dessen uebrige dreissig als rohe
			// deutsche Zeichenketten in einem `const`-Feld stehen. Verzweigt
			// wird jetzt von Hand, genau wie beim Storno acht Zeilen weiter
			// unten; die Begruendung steht im Klassen-Docblock.
			$sf_nummern = implode( ', ', $sf_waived );
			// Paket 3 ([821], LGP-6004-041, Geschwister): „auf Ihre ausdrückliche Freigabe“ sprach auf dem Blatt an die
			// Kanzlei den Haendler an - freigegeben hat der Haendler, und das Blatt sagt es so.
			$hints[] = 1 === count( $sf_waived )
				? sprintf(
					'Bewusst nicht gebucht: 1 Bestellung in Fremdwährung (%s). Sie wurde auf ausdrückliche Freigabe des Händlers aus diesem Lauf genommen und gehört einzeln gebucht.%s',
					$sf_nummern,
					$sf_unten
				)
				: sprintf(
					'Bewusst nicht gebucht: %d Bestellungen in Fremdwährung (%s). Sie wurden auf ausdrückliche Freigabe des Händlers aus diesem Lauf genommen und gehören einzeln gebucht.%s',
					count( $sf_waived ),
					$sf_nummern,
					$sf_unten
				);
		}
		// Schritt 6.1 (DECISIONS [773], F1): eine Erstattung einer Bestellung in fremder Waehrung bucht nie - bis zum
		// 13.10.2026 wurde sie als Euro gebucht. Das Blatt nennt sie mit der Nummer ihrer Bestellung.
		if ( array() !== (array) ( $data['waived_refunds'] ?? array() ) ) {
			$sf_erstattet = (array) $data['waived_refunds'];
			$sf_nummern   = implode( ', ', array_values( array_unique( $sf_erstattet ) ) );
			$hints[]      = 1 === count( $sf_erstattet )
				? sprintf(
					'Bewusst nicht gebucht: 1 Erstattung zu einer Bestellung in Fremdwährung (Bestellung %s). Sie gehört einzeln gebucht.%s',
					$sf_nummern,
					$sf_unten
				)
				: sprintf(
					'Bewusst nicht gebucht: %d Erstattungen zu Bestellungen in Fremdwährung (Bestellungen %s). Sie gehören einzeln gebucht.%s',
					count( $sf_erstattet ),
					$sf_nummern,
					$sf_unten
				);
		}
		// LGP-0221-007 ([818]): Was der lokale Stapel bei Zahlungsdiensten NICHT enthaelt - und dass eine Kanzlei mit einem
		// DATEV-Datenservice die Umsaetze nicht ein zweites Mal uebernimmt.
		$sf_anbieter = (array) ( $data['psp_anbieter'] ?? array() );
		if ( array() !== $sf_anbieter ) {
			$hints[] = CompanionText::say( 'psp_ohne_gebuehren', array( 'providers' => self::aufzaehlung( array_map( 'strval', $sf_anbieter ) ) ) );
		}
		// Paket 5 (LGP-7050-018, [838] 14): Zahlarten eines Anbieters, den Saldofest nicht anbindet - wie auf dem Blatt des Dienstes.
		$sf_fremde = array_map( 'strval', (array) ( $data['fremde_abrechner'] ?? array() ) );
		if ( array() !== $sf_fremde ) {
			$sf_namen = self::aufzaehlung( $sf_fremde );
			$hints[]  = sprintf(
				'Zahlungen über %1$s: Saldofest gleicht %1$s nicht ab. Dieser Stapel bucht die Bestellungen brutto gegen das Konto der Zahlart; Gebühren und Auszahlungen buchen Sie aus der Abrechnung von %1$s.',
				$sf_namen
			);
		}
		// Paket 5 (LGP-0317-004, [838]): was Stripe und PayPal selbst als Gebuehr in die Bestellungen schrieben - als
		// Auskunft, nicht gebucht und ausdruecklich unvollstaendig.
		$sf_gebuehren = (array) ( $data['gebuehren_laut_shop'] ?? array() );
		if ( array() !== $sf_gebuehren ) {
			$sf_teile = array();
			foreach ( $sf_gebuehren as $sf_gebuehr ) {
				// Paket 5 (LGP-7050-019): die Zahl der Bestellungen je Anbieter, nicht eine Summe ueber alle.
				$sf_zahl    = (int) $sf_gebuehr['bestellungen'];
				$sf_teile[] = sprintf(
					'%s %s aus %s',
					(string) $sf_gebuehr['anbieter'],
					\Saldofest\Money::format_currency( (int) $sf_gebuehr['cents'], (string) $sf_gebuehr['currency'] ),
					1 === $sf_zahl ? '1 Bestellung' : $sf_zahl . ' Bestellungen'
				);
			}
			$hints[] = sprintf(
				'Gebühren laut Shop (nicht gebucht, unvollständig): %1$s. Gebühren für Erstattungen, Rückbelastungen und Monatsgebühren fehlen darin, ebenso Bestellungen ohne diesen Vermerk der Zahlungserweiterung; maßgeblich ist die Abrechnung des Anbieters – vollständig mit dem Abgleich der Saldofest-App.',
				self::aufzaehlung( $sf_teile )
			);
		}
		// Paket 3 ([821], LGP-0227-027): und wer die Freigabe wann und warum erteilt hat - der Dienst haelt Grund, Person
		// und Zeitpunkt fest, das Plugin hielt nur „Monat → Regel“.
		foreach ( self::freigabe_hinweise( (array) ( $data['freigaben'] ?? array() ) ) as $hint ) {
			$hints[] = $hint;
		}
		// Befund A03b-06: Hier stand der Platzhalter-Satz ein ZWEITES Mal,
		// fest verdrahtet und in einem anderen Wortlaut als die Regel G1,
		// die seit C2-07 ohnehin auf diesem Blatt steht. Zwei Saetze ueber
		// dieselbe Lage, auf einem Blatt, in zwei Formulierungen - und der
		// Dienst hatte nur einen. Die Regel bleibt, der Satz geht.
		foreach ( self::cleaned_ref_hints( (array) $data['cleaned_refs'] ) as $hint ) {
			$hints[] = $hint;
		}
		// Befund A1-11: the refund half of the same number used to be computed, assigned and dropped. Both are disclosed.
		// Paket 3 ([821], LGP-0224-007, LGP-0224-021): je Ausgleich die Richtung in Worten („um 1 Cent gesenkt“ statt „um -1
		// Cent ausgeglichen“) und der Satz, dessen Anteil den Cent bekam - und hoechstens zwanzig einzeln, dann ein
		// Sammelsatz, dieselbe Bauart wie die bereinigten Belegnummern (A-7).
		foreach ( self::rundung_hinweise( (array) $data['tax_deltas'] ) as $hint ) {
			$hints[] = $hint;
		}
		// A refund whose order no longer exists cannot be booked - a credit
		// against revenue that is not in this batch would be invented. It was
		// dropped in silence until this run; money did go back, and the
		// Kanzlei is the one who has to decide what happens with it. Same
		// shape as G12, one branch further (A2-7).
		$orphaned = (array) ( $data['orphaned'] ?? array() );
		if ( array() !== $orphaned ) {
			$sum = 0;
			foreach ( $orphaned as $entry ) {
				$sum += (int) $entry['amount_cents'];
			}
			// Befund G9-18: Hier stand ein fester Mehrzahl-Satz mit einer
			// eingesetzten Zahl - „1 Erstattungen ... gehören" auf einem
			// Dokument, das an einen Steuerberater geht. Verzweigt wird ueber
			// den GANZEN Satz: „Fälle" und „sind" und „gehören" haengen an
			// derselben Zahl.
			// Befund R-144: Und zwar von Hand, nicht ueber `_n()` - dieses
			// Blatt ist immer deutsch (Klassen-Docblock).
			// Befund R-015: Der Schluss lautete „Besprechen Sie diesen Fall
			// mit Ihrer Kanzlei." Das ist ein Satz des Blattes, kein Zitat aus
			// der Pruefliste - und er stand auf dem Dokument, das die Kanzlei
			// in der Hand haelt. Er sagt jetzt, was die Kanzlei wissen muss:
			// dass Geld zurueckgeflossen ist und gebucht werden will.
			// Paket 3 ([821], LGP-0224-013): und wo sie Datum, Betrag und Steuer jeder einzelnen findet - bis dahin nannte
			// das Blatt nur Anzahl und Summe, und buchen liess sich damit nichts.
			$sf_betrag = \Saldofest\Money::format_eur( $sum );
			$hints[]   = 1 === count( $orphaned )
				? sprintf(
					'1 Erstattung über %s gehört zu einer Bestellung, die es im Shop nicht mehr gibt. Sie ist deshalb nicht als Gegenbuchung enthalten — das Geld ist trotzdem zurückgeflossen und will gebucht werden. Datum, Betrag und Steuer stehen unter „Erstattungen ohne Bestellung“.',
					$sf_betrag
				)
				: sprintf(
					'%d Erstattungen über %s gehören zu Bestellungen, die es im Shop nicht mehr gibt. Sie sind deshalb nicht als Gegenbuchung enthalten — das Geld ist trotzdem zurückgeflossen und will gebucht werden. Datum, Betrag und Steuer jeder einzelnen stehen unter „Erstattungen ohne Bestellung“.',
					count( $orphaned ),
					$sf_betrag
				);
		}
		// Paket 3 ([821], LGP-5156-006): Erstattungen, deren Beleg im Shop keine Steuer ausweist, obwohl sie eine besteuerte
		// Position mindern. Gebucht ist richtig; die Kanzlei soll wissen, dass der Beleg dazu nicht passt.
		$sf_ohne_steuer = self::ohne_steuer_satz( (array) ( $data['ohne_steuer_erstattet'] ?? array() ) );
		if ( '' !== $sf_ohne_steuer ) {
			$hints[] = $sf_ohne_steuer;
		}
		// Paket 3 ([821], LGP-0224-020): ein gescheitertes Belegbilder-Paket - in der Stimme an die Kanzlei. Bis dahin stand
		// hier der Satz an den Haendler („Ihr Hoster schaltet sie … frei“, „Wenden Sie sich an den Support“).
		$sf_paket = self::paket_fehlt_satz( isset( $data['package_lost'] ) ? (string) $data['package_lost'] : '' );
		if ( '' !== $sf_paket ) {
			$hints[] = $sf_paket;
		}
		// Paket 3 ([821], LGP-0223-012): Rechnungsbilder, die seit der Ausstellung veraendert wurden oder im Archiv fehlen -
		// sie liegen nicht im Paket, und ihre Zeilen tragen keinen Beleglink.
		$sf_bilder = self::bild_fehler_satz( (array) ( $data['bild_fehler'] ?? array() ) );
		if ( '' !== $sf_bilder ) {
			$hints[] = $sf_bilder;
		}
		// Befund A1-18 hatte eine Bestellung mit stornierter Rechnung unter
		// ihrer Bestellnummer gebucht. Paket 4 (LGP-0423-005, [833]): Der
		// Verkauf behaelt die Rechnung, die ihn auswies, mit Bild; die
		// Stornorechnung ist der Beleg der Erstattung. Der Satz sagt der
		// Kanzlei, warum eine Buchung unter einer stornierten Nummer steht.
		$cancelled = (array) ( $data['cancelled_invoices'] ?? array() );
		if ( array() !== $cancelled ) {
			// Befund G9-18: Die erste Haelfte war sauber verzweigt, die zweite
			// stand fest in der Mehrzahl - „Zu Bestellung 1077 ... Diese
			// Bestellungen tragen". Und die Ueberschrift „Stornierte
			// Rechnungen" zu EINER Rechnung laedt zur Rueckfrage ein, also
			// genau zu dem, was der Pruefstein ausschliesst.
			$hints[] = 1 === count( $cancelled )
				? sprintf(
					'Stornierte Rechnung: Zu Bestellung %s wurde die Rechnung storniert. Der Verkauf trägt weiter die Rechnung, die ihn auswies, mit ihrem Belegbild; die Stornorechnung ist der Beleg der Erstattung.',
					(string) $cancelled[0]
				)
				: sprintf(
					'Stornierte Rechnungen: Zu %d Bestellungen (%s) wurde die Rechnung storniert. Die Verkäufe tragen weiter die Rechnungen, die sie auswiesen, mit ihren Belegbildern; die Stornorechnungen sind die Belege der Erstattungen.',
					count( $cancelled ),
					implode( ', ', array_map( 'strval', $cancelled ) )
				);
		}
		// 5.5 und 5.8 verlangen diese beiden Sätze auf dem Blatt, und sie
		// standen auf keinem von beiden (Befund C2-07). Der OSS-Satz ist
		// zugleich das „Kapitel OSS", auf das G3 verweist (C2-18).
		if ( (int) ( $data['igl_lines'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say( 'igl_zm' );
		}
		if ( (int) ( $data['oss_lines'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say(
				'oss_lines',
				array(
					'count'   => (int) $data['oss_lines'],
					'account' => (int) ( $data['oss_account'] ?? 0 ),
				)
			);
		}
		// LGP-0295-001: die elektronischen Dienstleistungen im OSS tragen 250, nicht 240 - eigener Satz, eigenes Konto.
		if ( (int) ( $data['oss_service_lines'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say(
				'oss_service_lines',
				array(
					'count'   => (int) $data['oss_service_lines'],
					'account' => (int) ( $data['oss_service_account'] ?? 0 ),
				)
			);
		}
		// LGP-0295-001: Auch die sonstigen Leistungen an EU-Unternehmen gehoeren in die Zusammenfassende Meldung.
		if ( (int) ( $data['eu_service_lines'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say(
				'eu_service_zm',
				array(
					'count'   => (int) $data['eu_service_lines'],
					'account' => (int) ( $data['eu_service_account'] ?? 0 ),
				)
			);
		}
		// Paket 3 ([801]): das Gutscheinkonto - kein Umsatz, keine Voranmeldung, und die Kanzlei soll wissen, warum.
		if ( (int) ( $data['voucher_lines'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say(
				'voucher_lines',
				array(
					'count'   => (int) $data['voucher_lines'],
					'account' => (int) ( $data['voucher_account'] ?? 0 ),
				)
			);
		}
		// Befund R-092 und R-033 (D-2-015): Ein Konto, vier Rechtslagen. Die
		// Bestellung traegt einen Steuersatz und keinen Paragrafen - also kann
		// dieses Produkt den Grund nicht kennen, und genau das gehoert
		// dagestanden. Die Kontozeile nannte bis heute EINEN der vier als
		// Beispiel, und die Kanzlei las ihn als Feststellung.
		if ( (int) ( $data['zero_rate_domestic_lines'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say(
				'zero_rate_domestic_reason',
				array(
					'count'   => (int) $data['zero_rate_domestic_lines'],
					'account' => (int) ( $settings['zero_rate_domestic_account'] ?? 0 ),
				)
			);
		}
		// Befund R-033 (D-2-017): Nordirland. WooCommerce kennt das
		// Laenderkennzeichen XI nicht und meldet GB; Saldofest bucht GB als
		// steuerfreie Ausfuhr. Das ist richtig, solange es wirklich
		// Grossbritannien ist - und die einzige Stelle, an der jemand die
		// Frage stellen kann, ist die Kanzlei.
		if ( (int) ( $data['gb_zero_orders'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say( 'northern_ireland', array( 'count' => (int) $data['gb_zero_orders'] ) );
		}
		// Paket 3 ([797] 6, [805], LGP-0301-002): auslaendische Umsatzsteuer - ein Konto, auf dem die Kanzlei sonst keine
		// Zeilen aus dem Shop erwartet, und die offene Frage zu Kz 43.
		if ( (int) ( $data['foreign_tax_lines'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say(
				'foreign_tax_lines',
				array(
					'count'   => (int) $data['foreign_tax_lines'],
					'account' => (int) ( $data['foreign_tax_account'] ?? 0 ),
				)
			);
		}
		// Paket 3 (LGP-0286-006): OSS-Erstattungen - die OSS-Erklaerung will den Zeitraum der Lieferung.
		if ( (int) ( $data['oss_refund_lines'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say( 'oss_refund_lines', array( 'count' => (int) $data['oss_refund_lines'] ) );
		}
		// Paket 3 (LGP-0222-017): ohne Land als Inland gebucht - nur das Land entscheidet, ob das stimmt.
		if ( (int) ( $data['orders_without_country'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say( 'orders_without_country', array( 'count' => (int) $data['orders_without_country'] ) );
		}
		// Paket 3 (LGP-0435-004, [829]): ohne Waehrungsangabe in der Waehrung des Shops gebucht - wie WooCommerce sie zeigt.
		if ( (int) ( $data['orders_without_currency'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say( 'orders_without_currency', array( 'count' => (int) $data['orders_without_currency'] ) );
		}
		// Befund R-033 (D-2-020): Bestellungen ohne Zahlart buchen auf ein
		// eigens hinterlegtes Konto. Die Kanzlei sieht eine Buchung auf einem
		// Konto, das sonst nie vorkommt, und ruft an.
		if ( (int) ( $data['no_gateway_orders'] ?? 0 ) > 0 ) {
			$hints[] = CompanionText::say( 'orders_without_gateway', array( 'count' => (int) $data['no_gateway_orders'] ) );
		}
		// Befund G9-21: Ueber DATEVs Richtgroesse wird das Paket angekuendigt -
		// mit seiner Groesse, mit der Empfehlung und mit dem Ausweg, der schon
		// im Blattvertrag steht: Der Stapel ist auch OHNE das Paket
		// importierbar.
		$package_hint = self::package_size_hint( $data );
		if ( '' !== $package_hint ) {
			$hints[] = $package_hint;
		}
		// Befund G9-22: Die Ersetzungen des Schreibers kamen hier als
		// gewoehnliche Warnung an und trugen denselben Satz wie der Abschnitt
		// „Zeichen" darunter, der ueber das BLATT spricht. Zweimal derselbe
		// Wortlaut, zwei verschiedene Dokumente gemeint, keines genannt. Sie
		// stehen jetzt unten, unter der Ueberschrift ihrer Datei; hier bleiben
		// nur die Warnungen, die von Geld handeln.
		foreach ( self::without_character_notices( (array) $data['warnings'], self::file_replaced( $data ) ) as $warning ) {
			$hints[] = $warning;
		}
		if ( array() !== $hints ) {
			self::heading( $pdf, 'Hinweise' );
			$pdf->SetFont( 'Helvetica', '', 9 );
			foreach ( $hints as $hint ) {
				// Befund A03b-07: Der Dienst setzt einen Punkt, das Plugin
				// setzte einen Gedankenstrich - am Zeilenanfang liest der
				// sich wie ein Bindestrich.
				self::punkt( $pdf, $hint );
			}
			$pdf->Ln( 1 );
		}
		// Paket 2, Schritt 7.7 (LGP-5151-005): jeder Vorgang in fremder Waehrung, den dieser Lauf nicht bucht - so, wie die
		// Kanzlei ihn einzeln bucht.
		if ( array() !== $sf_details ) {
			self::heading( $pdf, 'Nicht gebucht' );
			foreach ( $sf_details as $sf_vorgang ) {
				self::punkt( $pdf, self::fremder_vorgang( (array) $sf_vorgang ) );
			}
			$pdf->Ln( 1 );
		}
		// Paket 3 ([821], LGP-0224-013): jede Erstattung zu einer Bestellung, die es im Shop nicht mehr gibt - mit Datum,
		// Betrag, Steuer und der Kennung der Bestellung, so wie die Kanzlei sie bucht.
		if ( array() !== $orphaned ) {
			self::heading( $pdf, 'Erstattungen ohne Bestellung' );
			foreach ( $orphaned as $sf_erstattung ) {
				self::punkt( $pdf, self::verwaiste_erstattung( (array) $sf_erstattung ) );
			}
			$pdf->Ln( 1 );
		}
		// Paket 3 ([812], LGP-5151-009): was der Monat wegen eines Datenfehlers im Shop nicht bucht - jede Bestellung und
		// Erstattung mit Datum, Betrag und Grund. Ueberschrift, Vorsatz und Gruende sagt das Blatt des Dienstes wortgleich
		// (`fixtures/companion-sentences.json`); die Kanzlei bucht jede einzeln.
		$sf_datenfehler = (array) ( $data['datenfehler'] ?? array() );
		if ( array() !== $sf_datenfehler ) {
			self::heading( $pdf, CompanionText::say( 'datenfehler_titel' ) );
			$pdf->SetFont( 'Helvetica', '', 9 );
			$pdf->MultiCell( 0, 5, self::fliesstext( CompanionText::say( 'datenfehler_vorsatz' ) ), 0, 'L' );
			foreach ( $sf_datenfehler as $sf_vorgang ) {
				self::punkt( $pdf, self::vorgang_mit_datenfehler( (array) $sf_vorgang ) );
			}
			$pdf->Ln( 1 );
		}

		// --- Ersetzte Zeichen --------------------------------------------
		// Befund P22/R3-09: was ersetzt werden musste, sagt das Blatt - mit
		// dem Satz, den die Datei dafür seit jeher hat. Hier, weil bis
		// hierhin jeder Rumpftext gezeichnet ist; die Fußzeile darunter ist
		// eine Konstante dieser Datei.
		// Befund G9-22: Bis hierher sprach dieser Abschnitt ueber das BLATT und
		// benutzte dafuer den Satz, der fuer die DATEI geschrieben ist. Die
		// Kanzlei sieht ein `?` in der CSV, schlaegt hier nach - und fand
		// entweder nichts (weil die Ersetzung der Datei unter „Hinweise"
		// stand) oder einen Hinweis, der eine andere Datei meinte. Jetzt sagt
		// jede Gruppe, welches Dokument gemeint ist.
		$sf_groups = array();
		if ( array() !== self::file_replaced( $data ) ) {
			$sf_groups[] = array(
				'title' => '' === $batch_name
					? 'Im Buchungsstapel ersetzt:'
					: sprintf( 'Im Buchungsstapel (%s) ersetzt:', $batch_name ),
				'chars' => self::file_replaced( $data ),
			);
		}
		if ( array() !== self::$replaced ) {
			$sf_groups[] = array(
				'title' => 'Auf diesem Blatt ersetzt:',
				'chars' => self::$replaced,
			);
		}
		// Paket 3 ([821], LGP-0224-010): und was auf diesem Blatt STILL umgeschrieben wurde - „Łódź“ steht als „Lodz“ da, ohne
		// Fragezeichen, und bis hierher erfuhr die Kanzlei es nicht. Den zweiten Sammler bietet der Kodierer seit A09-07 an;
		// die Rechnung nutzte ihn, das Blatt nicht.
		$sf_umschrift = self::$transliterated;
		if ( array() !== $sf_groups || array() !== $sf_umschrift ) {
			self::heading( $pdf, 'Zeichen' );
			foreach ( $sf_groups as $sf_group ) {
				$pdf->SetFont( 'Helvetica', 'I', 9 );
				$pdf->MultiCell( 0, 5, self::fliesstext( (string) $sf_group['title'] ), 0, 'L' );
				$pdf->SetFont( 'Helvetica', '', 9 );
				foreach ( self::character_notices( (array) $sf_group['chars'] ) as $sf_notice ) {
					self::punkt( $pdf, $sf_notice );
				}
			}
			if ( array() !== $sf_umschrift ) {
				$pdf->SetFont( 'Helvetica', 'I', 9 );
				$pdf->MultiCell( 0, 5, self::fliesstext( 'Auf diesem Blatt umgeschrieben:' ), 0, 'L' );
				foreach ( self::umschrift_notices( $sf_umschrift ) as $sf_notice ) {
					self::punkt( $pdf, $sf_notice );
				}
			}
			$pdf->Ln( 1 );
		}

		// --- Fusszeile ---------------------------------------------------
		// LGP-5010-007 (Paket 2, Schritt 6.7): Der Fusssatz bleibt zusammen - sein zweiter Satz, „gueltig ist der hoechste
		// Lauf“, stand sonst allein auf einer Seite. Passt er nicht mehr ganz, geht er ganz auf die naechste, und
		// `render_twice()` zeichnet dann noch einmal.
		$pdf->SetFont( 'Helvetica', 'I', 8 );
		// Paket 3 ([821], LGP-0206-016, LGP-5005-009): aus dem Blattvertrag, wie im Dienst - hier stand ein zweites Literal,
		// das keine Probe hielt, und es nannte einen festgeschriebenen Stapel „Buchungsvorschläge“.
		$fuss = self::fliesstext( CompanionSheet::note( 'footer' ) );
		if ( $pdf->GetY() + 4 * self::zeilen( $pdf, $fuss ) > $pdf->GetPageHeight() - self::RAND_UNTEN_MM ) {
			self::$fuss_allein = true;
			$pdf->AddPage();
		}
		$pdf->MultiCell( 0, 4, $fuss, 0, 'L' );

		return (string) $pdf->Output( 'S' );
	}

	/**
	 * Der Titel in den Metadaten des PDF: „Begleitblatt zum Buchungsstapel — Shop, Juni 2026, Lauf 1“ - wortgleich mit dem
	 * Blatt des Dienstes (`companion.ts`, D-6-058; Paket 3, [821], LGP-0224-009).
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	public static function pdf_titel( array $data ): string {
		$teile = array_filter(
			array(
				self::shop_name( $data ),
				self::monat( (string) $data['period'] ),
				sprintf( 'Lauf %d', (int) $data['run_number'] ),
			),
			static fn( string $teil ): bool => '' !== $teil
		);
		return 'Begleitblatt zum Buchungsstapel — ' . implode( ', ', $teile );
	}

	/**
	 * Der Name des Shops, wie er auf dem Blatt steht.
	 *
	 * Er kommt aus der Nutzlast, wenn sie ihn traegt, und sonst aus WordPress.
	 * Die Nutzlast-Fassung ist keine Bequemlichkeit, sondern die Bedingung
	 * dafuer, dass ueberhaupt eine Probe lesen kann, was auf diesem Blatt
	 * steht: `render()` verlangte bis zum 21.09.2026 wegen dieser EINEN Zeile
	 * ein laufendes WordPress, und deshalb gab es im ganzen Baum keine einzige
	 * Unit-Probe ueber das Begleitblatt - die acht Befunde G9-15 bis G9-23
	 * sind alle an einem Pruefstand-Lauf gefunden worden, nicht an einer
	 * Probe.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	private static function shop_name( array $data ): string {
		$given = trim( (string) ( $data['shop_name'] ?? '' ) );
		if ( '' !== $given ) {
			return $given;
		}
		if ( ! function_exists( 'get_bloginfo' ) ) {
			return '';
		}
		return wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
	}

	/**
	 * Welche FPDF-Klasse `CompanionPdf` beerbt - entschieden zur Laufzeit.
	 *
	 * Wortgleich zu `PdfRenderer::fpdf_base()`, und aus demselben Grund:
	 * `extends` entscheidet sich beim Uebersetzen, der Name der Klasse erst,
	 * wenn der gescopte Fremdcode geladen ist. Welche FPDF gilt, sagt nur
	 * `Vendor::fpdf()` - seit LGP-5051-003 (10.10.2026) die mitgelieferte,
	 * keine andere.
	 *
	 * @throws \RuntimeException When the library is missing entirely.
	 */
	public static function fpdf_base(): void {
		if ( class_exists( __NAMESPACE__ . '\\FpdfBase', false ) ) {
			return;
		}
		class_alias( Vendor::fpdf(), __NAMESPACE__ . '\\FpdfBase' );
	}

	/**
	 * Wie breit ein Text auf diesem Blatt wird, in Millimetern.
	 *
	 * Gemessen wird der KODIERTE Text: FPDF rechnet in CP1252-Bytes, und der
	 * Kodierer ersetzt Zeichen ohne Byte durch `?`. Wer den UTF-8-Text misst,
	 * misst eine Breite, die nie gedruckt wird.
	 *
	 * @param string $text  UTF-8-Text.
	 * @param string $style FPDF-Schriftschnitt ('' oder 'B' oder 'I').
	 * @param float  $size  Schriftgroesse in Punkt.
	 */
	public static function string_width( string $text, string $style = '', float $size = 9.0 ): float {
		if ( null === self::$ruler ) {
			self::fpdf_base();
			$ruler = new CompanionPdf( 'P', 'mm', 'A4' );
			$ruler->AddPage();
			self::$ruler = $ruler;
		}
		self::$ruler->SetFont( 'Helvetica', $style, $size );
		$unused = array();
		return (float) self::$ruler->GetStringWidth( Cp1252::encode( $text, $unused ) );
	}

	/**
	 * Ein einziges FPDF, nur zum Messen.
	 *
	 * `fit()` misst je gekuerztem Zeichen einmal; ein eigenes FPDF je Messung
	 * waere bei einer 300 Zeichen langen Zahlartbezeichnung dreihundert
	 * Dokumente fuer eine einzige Zeile.
	 *
	 * @var CompanionPdf|null
	 */
	private static ?CompanionPdf $ruler = null;

	/**
	 * Die Zeile, die auf jeder Seite unten steht (Befund G9-15).
	 *
	 * Shop, Zeitraum und Lauf - dieselben drei Angaben, die der Kopfblock
	 * fuehrt. Die Seitenzahl haengt `CompanionPdf::Footer()` an, weil nur FPDF
	 * weiss, auf welcher Seite es gerade steht.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	public static function fusszeile( array $data ): string {
		$rest = array(
			self::monat( (string) $data['period'] ),
			sprintf( 'Lauf %d', (int) $data['run_number'] ),
		);
		$shop = self::shop_name( $data );
		if ( '' === $shop ) {
			return implode( ' · ', $rest ) . ' ·';
		}
		// LGP-5102-014 (Paket 2, Schritt 6.7; Geschwister im Plugin): Die Zeile ist eine `Cell()` - ein Shopname von
		// zweihundert Zeichen lief nach links ueber den Rand. Gekuerzt wird nur der Name; den vollen traegt der Kopfblock.
		$frei = 210.0 - self::RAND_LINKS_MM - self::RAND_RECHTS_MM
			- self::string_width( ' · ' . implode( ' · ', $rest ) . ' · Seite 99 von 99', 'I', 8.0 );
		return self::fit( $shop, $frei ) . ' · ' . implode( ' · ', $rest ) . ' ·';
	}

	/**
	 * Ein Monat mit deutschem Namen: „Juni 2026“ (Paket 3, LGP-0224-017, DECISIONS [824]).
	 *
	 * Hier stand `Format::month_label()` - und das uebersetzt Monatsnamen und Reihenfolge mit `__()`/`_x()`, in der Sprache
	 * des Benutzers, der exportiert. Kopf, Zeitraum, Wirtschaftsjahr und Fusszeile dieses Blattes waren damit die einzigen
	 * Stellen, an denen ein Sprachpaket das Blatt erreichte, das immer deutsch ist (Klassen-Docblock). Die Namen stehen
	 * jetzt hier, wie im Dienst (`periodLabel()`); eine Probe sieht nach, dass das Blatt keine Uebersetzung ruft.
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function monat( string $period ): string {
		$monate = array( 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember' );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})$/D', $period, $teile ) || (int) $teile[2] < 1 || (int) $teile[2] > 12 ) {
			return $period;
		}
		return $monate[ (int) $teile[2] - 1 ] . ' ' . $teile[1];
	}

	/**
	 * „Stripe, PayPal und Klarna“ - deutsch, ohne Uebersetzung (Paket 3, LGP-0224-017, DECISIONS [824]).
	 *
	 * Hier stand `Format::enumerate()`, und das schreibt „und“ und das Komma ueber `_x()` in der Sprache des Benutzers,
	 * der exportiert. Wie `monat()`: Dieses Blatt ist immer deutsch, und eine Probe sieht nach, dass es keinen Helfer ruft,
	 * der uebersetzt.
	 *
	 * @param array<int, string> $teile Die Glieder; leere fallen weg.
	 */
	public static function aufzaehlung( array $teile ): string {
		$teile = array_values( array_filter( $teile, static fn( string $teil ): bool => '' !== $teil ) );
		if ( count( $teile ) < 2 ) {
			return $teile[0] ?? '';
		}
		$letztes = (string) array_pop( $teile );
		return implode( ', ', $teile ) . ' und ' . $letztes;
	}

	/**
	 * Die Sachkontenlaenge, wie ein Mensch sie liest (Kopfzeilenfeld 14).
	 *
	 * Befund R-034: Ein Stapel mit vierstelligen Sachkonten, der in einen
	 * Mandanten mit fuenfstelligen laeuft, ist beim Import ein Haufen
	 * unbekannter Konten. Die Zahl stand in der CSV und auf keinem Blatt.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	private static function account_length_label( array $data ): string {
		$settings = (array) ( $data['settings'] ?? array() );
		return sprintf( '%d Stellen', (int) ( $settings['account_length'] ?? 4 ) );
	}

	/**
	 * Ob die Buchungen festgeschrieben ankommen (Kopfzeilenfeld 21).
	 *
	 * Befund R-034: `fixtures/datev/kopfzeile-fields.json` haelt als normativ
	 * fest, dass Feld 21 „0 (keine) oder 1 (festgeschrieben)" traegt. Ob sie
	 * die Buchungen nach dem Import noch aendern kann, ist die erste Frage,
	 * die eine Kanzlei stellt - und die Antwort stand nur in der Datei.
	 *
	 * Paket 3 (LGP-0300-014, [818]): Festgeschrieben wird ein Stapel erst nach
	 * dem Import („wird der gesamte Stapel nach dem Import festgeschrieben“,
	 * DATEV-Formatbeschreibung). Hier stand „ja — die Buchungen sind
	 * festgeschrieben“ ueber einer Datei, die noch niemand importiert hat. Der
	 * Unterschied ist, was die Kanzlei bei einem Wiederholungslauf braucht:
	 * vorher loeschbar, danach nur per Generalumkehr (das sagt der Satz zum
	 * Wiederholungslauf). Wortgleich mit dem Blatt des Dienstes.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	private static function lock_flag_label( array $data ): string {
		$settings = (array) ( $data['settings'] ?? array() );
		return 1 === (int) ( $settings['lock_flag'] ?? 1 )
			? 'ja — beim Import in DATEV'
			: 'nein — nach dem Import änderbar';
	}

	/**
	 * Der erste Tag des Wirtschaftsjahres, auf das dieser Stapel gebaut ist
	 * (Kopfzeilenfeld 13).
	 *
	 * Befund R-034: `HeaderSettings` laesst ausschliesslich den 1. Januar zu
	 * und sagt das dem Haendler auch. Dass der Wert damit fest ist, macht ihn
	 * auf dem Blatt nicht ueberfluessig, sondern erst recht noetig: Ein
	 * Mandant mit abweichendem Wirtschaftsjahr sieht in einer Zeile, dass
	 * dieser Stapel nicht fuer ihn gerechnet ist.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	private static function fiscal_year_label( array $data ): string {
		$settings = (array) ( $data['settings'] ?? array() );
		$beginn   = (string) ( $settings['fiscal_year_start'] ?? '01-01' );
		$teile    = explode( '-', $beginn );
		$monat    = isset( $teile[0] ) && '' !== $teile[0] ? $teile[0] : '01';
		$tag      = isset( $teile[1] ) && '' !== $teile[1] ? $teile[1] : '01';
		$jahr     = (int) substr( (string) $data['period'], 0, 4 );
		return sprintf( '%d. %s', (int) $tag, self::monat( sprintf( '%04d-%s', $jahr, $monat ) ) );
	}

	/**
	 * Die Groesse des Pakets in Klammern hinter seinem Namen - oder nichts.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	private static function package_size_label( array $data ): string {
		$bytes = (int) ( $data['package_bytes'] ?? 0 );
		if ( $bytes <= 0 ) {
			return '';
		}
		return sprintf( ' (%s)', self::megabyte( $bytes ) );
	}

	/**
	 * Der Hinweis zu einem Paket ueber DATEVs Richtgroesse (Befund G9-21).
	 *
	 * Er nennt drei Dinge, weil die Kanzlei drei Dinge braucht: wie gross das
	 * Paket ist, was DATEV empfiehlt, und dass der Buchungsstapel auch ohne
	 * das Paket vollstaendig importierbar ist. Der dritte Satz ist keine
	 * Erfindung dieses Ortes - er steht seit jeher im Blattvertrag
	 * (`package_import_hint`) und wird hier nur beim Namen genannt.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	private static function package_size_hint( array $data ): string {
		$bytes = (int) ( $data['package_bytes'] ?? 0 );
		if ( true !== ( $data['has_package'] ?? false ) || $bytes <= self::PAKET_RICHTGROESSE_BYTES ) {
			return '';
		}
		// Paket 3 ([821], LGP-0224-004): Hier stand „darüber bricht der Belegtransfer erfahrungsgemäß ab“. Belegt ist eine
		// Empfehlung (fixtures/datev/belegtransfer-rules.md: höchstens 100 MB je Paket zur Vermeidung von Abbrüchen, hart
		// erst 476 MB), und Saldofest hat keine Erfahrung mit dem Belegtransfer. Die Kanzlei las, ein solches Paket werde
		// abbrechen, und versuchte es womöglich gar nicht.
		return sprintf(
			'Großes Belegbilder-Paket: %s. DATEV empfiehlt, ein Datenpaket auf höchstens 100 MB zu begrenzen, damit die Übertragung nicht abbricht; zulässig sind bis 476 MB. Der Buchungsstapel ist davon unberührt und auch ohne das Paket vollständig importierbar.',
			self::megabyte( $bytes )
		);
	}

	/**
	 * Eine Byte-Zahl, wie ein Mensch sie liest: dezimale Megabyte mit zwei Stellen.
	 *
	 * Paket 3 ([821], LGP-0224-003): Bis zur Richtgroesse abgeschnitten, darueber aufgerundet. Hier wurde immer
	 * abgeschnitten - und der Kommentar versprach beide Richtungen: Ein Paket von 104.857.601 Byte stand als „100,00 MB“
	 * unter dem Satz, DATEV empfehle „höchstens 100 MB“. Jetzt bleibt eine Groesse knapp unter der Richtgroesse unter ihr
	 * und eine knapp darueber darueber, in ganzen Zahlen gerechnet (`TextRulesTest` verbietet ein nacktes `round(`).
	 *
	 * @param int $bytes Groesse in Bytes.
	 */
	public static function megabyte( int $bytes ): string {
		$hundertstel = intdiv( $bytes, 10000 );
		if ( $bytes > self::PAKET_RICHTGROESSE_BYTES && 0 !== $bytes % 10000 ) {
			++$hundertstel;
		}
		return Money::format_de( $hundertstel ) . ' MB';
	}

	/**
	 * Die Zeichen, die der Schreiber im Buchungsstapel ersetzen musste.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 * @return string[]
	 */
	private static function file_replaced( array $data ): array {
		$out = array();
		foreach ( (array) ( $data['file_replaced'] ?? array() ) as $char ) {
			$char = (string) $char;
			if ( '' !== $char && ! in_array( $char, $out, true ) ) {
				$out[] = $char;
			}
		}
		return $out;
	}

	/**
	 * Ein Satz je ersetztem Zeichen.
	 *
	 * Ein Zeichen, das gar keines ist, bekommt einen anderen Satz: U+FFFD
	 * entsteht, wo Bytes standen, die keine gueltige Kodierung ergeben, und
	 * „Zeichen U+FFFD ist in Windows-1252 nicht darstellbar" sagt einem
	 * Haendler nichts. Genau dafuer steht `invalid_bytes` im Blattvertrag -
	 * und genau dafuer wurde er bis heute nirgends benutzt (Befund G9-22).
	 *
	 * @param string[] $chars Ersetzte Zeichen.
	 * @return string[]
	 */
	private static function character_notices( array $chars ): array {
		$out = array();
		foreach ( $chars as $char ) {
			$out[] = "\u{FFFD}" === $char
				? CompanionText::say( 'invalid_bytes' )
				: CompanionText::say( 'cp1252_replacement', array( 'char' => self::codepoint( (string) $char ) ) );
		}
		return $out;
	}

	/**
	 * Ein Satz je Zeichen, das auf diesem Blatt als aehnlicher Buchstabe steht (Paket 3, [821]; LGP-0224-010).
	 *
	 * Genannt wird das Zeichen ueber seinen Codepunkt - das Blatt kann es ja gerade nicht drucken - und die Schreibweise,
	 * die es ersetzt (dieselbe Tabelle wie Rechnung und Stapel, `TranslitMap`).
	 *
	 * @param string[] $chars Umgeschriebene Zeichen.
	 * @return string[]
	 */
	public static function umschrift_notices( array $chars ): array {
		$out = array();
		foreach ( $chars as $char ) {
			// Paket 3 (LGP-0332-001, [824]): der Satz des Vertrags - das Blatt des Dienstes sagt denselben.
			$out[] = CompanionText::say(
				'cp1252_transliteration',
				array(
					'char'   => self::codepoint( (string) $char ),
					'ersatz' => (string) ( \Saldofest\Extf\TranslitMap::CP1252_FALLBACK[ (string) $char ] ?? '?' ),
				)
			);
		}
		return $out;
	}

	/**
	 * Wer eine Freigabe wann und warum erteilt hat - je Entscheidung ein Satz (Paket 3, [821]; LGP-0227-027).
	 *
	 * Eine Entscheidung, die Umsaetze aus der Buchungsuebergabe nimmt, muss fuer einen sachverstaendigen Dritten
	 * nachvollziehbar sein (GoBD Rz. 30 ff.): wer, wann, warum. Der Name ist der, unter dem das WordPress-Konto im
	 * Augenblick der Freigabe stand. Eine Freigabe aus einer Fassung vor Paket 3 hat keine Herkunft, und der Satz sagt
	 * das, statt sie wegzulassen. Rein, damit eine Probe die Saetze liest.
	 *
	 * @param array<int, array<string, mixed>> $freigaben `ExportWaivers::wirksame()`.
	 * @return string[]
	 */
	public static function freigabe_hinweise( array $freigaben ): array {
		$saetze = array();
		foreach ( $freigaben as $freigabe ) {
			$regeln = array_map( 'strval', (array) ( $freigabe['regeln'] ?? array() ) );
			if ( array() === $regeln ) {
				continue;
			}
			$fremd = in_array( 'R6', $regeln, true );
			$was   = $fremd ? 'Fremdwährung' : 'Datenfehler';
			if ( $fremd && count( $regeln ) > 1 ) {
				$was = 'Fremdwährung und Datenfehler';
			}
			$kopf = sprintf( 'Freigabe %s (%s):', $was, implode( ', ', $regeln ) );
			$am   = (string) ( $freigabe['am'] ?? '' );
			if ( '' === $am ) {
				$saetze[] = $kopf . ' Wer sie wann erteilt hat, ist nicht festgehalten – sie stammt aus einer früheren Fassung des Plugins.';
				continue;
			}
			$name = trim( (string) ( $freigabe['name'] ?? '' ) );
			if ( '' === $name ) {
				$name = (int) ( $freigabe['user'] ?? 0 ) > 0 ? sprintf( 'Benutzerkonto %d', (int) $freigabe['user'] ) : 'unbekannt';
			}
			$grund    = trim( (string) ( $freigabe['grund'] ?? '' ) );
			$saetze[] = sprintf(
				'%s erteilt am %s Uhr von %s.%s',
				$kopf,
				\Saldofest\Format::berlin( $am ),
				$name,
				'' === $grund ? ' Ein Grund ist nicht angegeben.' : ' Grund: „' . $grund . '“.'
			);
		}
		return $saetze;
	}

	/**
	 * Die Saetze zu den Rundungsausgleichen: je Ausgleich einer, hoechstens `RUNDUNG_EINZELN`, dann ein Sammelsatz (Paket 3,
	 * [821]; LGP-0224-007, LGP-0224-021).
	 *
	 * Bis zum 17.10.2026 stand je Bestellung und Erstattung ein Satz ohne Deckel da - „… um -1 Cent ausgeglichen“, ein
	 * Minus als Bindestrich und ohne den Satz, dessen Anteil den Cent bekam. Ein grosser Monat mit vielen Ausgleichen
	 * machte aus dem einen Blatt ein mehrseitiges, und die Hinweise mit Steuerfolge verschwanden dazwischen. Rein, damit
	 * eine Probe die Saetze liest, nicht ein PDF.
	 *
	 * @param array<int, array<string, mixed>> $deltas `ExportService::tax_deltas()`.
	 * @return string[]
	 */
	public static function rundung_hinweise( array $deltas ): array {
		$out = array();
		foreach ( array_slice( $deltas, 0, self::RUNDUNG_EINZELN ) as $delta ) {
			$cent      = (int) $delta['delta'];
			$is_refund = 'refund' === ( $delta['source'] ?? 'order' );
			$subject   = $is_refund
				? sprintf( 'einer Erstattung zu Bestellung %s', $delta['order_number'] )
				: sprintf( 'Bestellung %s', $delta['order_number'] );
			$richtung  = $cent > 0 ? 'erhöht' : 'gesenkt';
			$ziel      = $is_refund ? 'den Erstattungsbetrag' : 'die Bestellsumme';
			$out[]     = isset( $delta['satz'] )
				? sprintf(
					'Rundungsausgleich: Bei %s wurde der Anteil zu %s %% um %d Cent %s, damit die Aufteilung auf Steuersätze %s aus WooCommerce ergibt.',
					$subject,
					CompanionSheet::format_rate( (float) $delta['satz'] ),
					abs( $cent ),
					$richtung,
					$ziel
				)
				: sprintf(
					'Rundungsausgleich: Bei %s wurde die Aufteilung auf Steuersätze um %d Cent %s, damit sie %s aus WooCommerce ergibt.',
					$subject,
					abs( $cent ),
					$richtung,
					$ziel
				);
		}
		$rest = array_slice( $deltas, self::RUNDUNG_EINZELN );
		if ( array() !== $rest ) {
			$hoechstens = 0;
			foreach ( $rest as $delta ) {
				$hoechstens = max( $hoechstens, abs( (int) $delta['delta'] ) );
			}
			$out[] = sprintf( '… weitere Rundungsausgleiche: %d, je höchstens %d Cent.', count( $rest ), $hoechstens );
		}
		return $out;
	}

	/**
	 * Der Satz zu Erstattungen ohne ausgewiesene Steuer auf besteuerte Positionen - oder '' (Paket 3, [821];
	 * LGP-5156-006).
	 *
	 * @param array<int, string> $nummern Die Bestellnummern.
	 */
	public static function ohne_steuer_satz( array $nummern ): string {
		if ( array() === $nummern ) {
			return '';
		}
		return sprintf(
			'Erstattungen ohne ausgewiesene Steuer auf besteuerte Positionen (Bestellung %1$s): Der Erstattungsbeleg des Shops weist %2$s Umsatzsteuer aus. Gebucht ist die Minderung zum Satz der Position, die Steuer daraus errechnet DATEV. Ein Geschäftskunde berichtigt seine Vorsteuer nur nach einer Rechnungskorrektur, die die Steuer ausweist (§ 17 Abs. 1 Satz 2 UStG).',
			implode( ', ', array_map( 'strval', $nummern ) ),
			Money::format_eur( 0 )
		);
	}

	/**
	 * Der Satz zu einem gescheiterten Belegbilder-Paket, an die Kanzlei - oder '' (Paket 3, [821]; LGP-0224-020).
	 *
	 * Derselbe Grund wie der Satz an den Haendler (`ExportService::package_failed_hint()`), ohne seine Handlungen: Den
	 * Hoster, den Support und den Wiederholungslauf hat die Kanzlei nicht. In der Bauart des Dienstes
	 * (`packageFailureText()`): was nicht entstand, warum, und dass der Stapel gilt.
	 *
	 * @param string $grund Der getippte Grund aus dem Paketbau, oder ''.
	 */
	public static function paket_fehlt_satz( string $grund ): string {
		if ( '' === $grund ) {
			return '';
		}
		$warum = array(
			'zip_extension_missing'  => 'auf dem Server des Shops fehlt die PHP-Erweiterung „zip“',
			'package_too_large'      => 'die Bilder dieses Monats überschreiten zusammen die zulässige Archivgröße',
			'package_too_many_files' => 'dieser Monat trägt mehr Rechnungen, als ein Archiv aufnehmen darf',
			'package_file_too_large' => 'mindestens eine Datei ist größer als 20 MB, die DATEV im Belegtransfer höchstens annimmt',
			'no_images_available'    => 'für diesen Monat liegt kein Rechnungsbild vor',
			'package_duplicate_name' => 'zwei Rechnungsbilder tragen denselben Dateinamen, und DATEV Belegtransfer nimmt ein solches Paket nicht an',
		);
		return sprintf(
			'Ein Belegbilder-Paket entstand nicht: %s. Der Buchungsstapel ist vollständig und gültig; seine Zeilen tragen keine Belegverweise, und die Rechnungen liegen weiterhin im Shop.',
			$warum[ $grund ] ?? 'beim Packen ist ein Fehler aufgetreten'
		);
	}

	/**
	 * Der Satz zu Rechnungsbildern, die nicht im Paket liegen, weil sie veraendert sind oder fehlen - oder '' (Paket 3,
	 * [821]; LGP-0223-012).
	 *
	 * @param array<int, array<string, string>> $fehler Je Bild `nummer` und `zustand` (`changed`, `missing`).
	 */
	public static function bild_fehler_satz( array $fehler ): string {
		$veraendert = array();
		$fehlt      = array();
		foreach ( $fehler as $eintrag ) {
			if ( 'changed' === ( $eintrag['zustand'] ?? '' ) ) {
				$veraendert[] = (string) $eintrag['nummer'];
			} elseif ( 'missing' === ( $eintrag['zustand'] ?? '' ) ) {
				$fehlt[] = (string) $eintrag['nummer'];
			}
		}
		$teile = array();
		if ( array() !== $veraendert ) {
			$teile[] = sprintf( 'seit der Ausstellung verändert und deshalb nicht im Paket: %s', implode( ', ', $veraendert ) );
		}
		if ( array() !== $fehlt ) {
			$teile[] = sprintf( 'im Archiv des Shops nicht mehr vorhanden: %s', implode( ', ', $fehlt ) );
		}
		if ( array() === $teile ) {
			return '';
		}
		return 'Rechnungsbilder ' . implode( '; ', $teile ) . '. Die Buchungszeilen dieser Rechnungen tragen keinen Belegverweis; Belegfeld 1 nennt die Rechnungsnummer.';
	}

	/**
	 * Eine Erstattung zu einer Bestellung, die es nicht mehr gibt, wie die Kanzlei sie bucht (Paket 3, [821];
	 * LGP-0224-013): „Erstattung 512 vom 03.06.2026 über 25,00 €, darin 3,99 € Umsatzsteuer – zur gelöschten Bestellung
	 * mit der Kennung 140“.
	 *
	 * @param array<string, mixed> $eintrag Ein Eintrag von `orphaned`.
	 */
	public static function verwaiste_erstattung( array $eintrag ): string {
		$datum  = (string) ( $eintrag['date_created_gmt'] ?? '' );
		$zeit   = '' === $datum ? false : date_create( $datum );
		$vom    = false === $zeit ? '' : ' vom ' . $zeit->setTimezone( new \DateTimeZone( OrderSnapshots::BUCHUNGSZEITZONE ) )->format( 'd.m.Y' );
		$steuer = isset( $eintrag['tax_cents'] )
			? sprintf( ', darin %s Umsatzsteuer', Money::format_eur( abs( (int) $eintrag['tax_cents'] ) ) )
			: '';
		return sprintf(
			'Erstattung %d%s über %s%s – zur gelöschten Bestellung mit der Kennung %d',
			(int) ( $eintrag['woo_refund_id'] ?? 0 ),
			$vom,
			Money::format_eur( abs( (int) ( $eintrag['amount_cents'] ?? 0 ) ) ),
			$steuer,
			(int) ( $eintrag['parent_order_id'] ?? 0 )
		);
	}

	/**
	 * Die Warnungen ohne die Zeichensaetze, die der Abschnitt „Zeichen" fuehrt.
	 *
	 * Verglichen wird auf Gleichheit mit dem Satz, den DIESE Datei gleich
	 * drucken wird - nicht mit einem Muster. Aendert sich der Wortlaut im
	 * Blattvertrag, aendert er sich auf beiden Seiten dieses Vergleichs
	 * zugleich; ein regulaerer Ausdruck haette hier still danebengegriffen.
	 *
	 * @param array<int, string> $warnings Warnungen des Laufs.
	 * @param string[]           $chars    Zeichen, die der Schreiber ersetzt hat.
	 * @return array<int, string>
	 */
	private static function without_character_notices( array $warnings, array $chars ): array {
		$notices = self::character_notices( $chars );
		// Paket 3 ([821], LGP-0221-002): Der Schreiber meldet U+FFFD mit dem allgemeinen Satz („Zeichen „U+FFFD“ ist in
		// Windows-1252 nicht darstellbar …“), dieses Blatt sagt dafuer `invalid_bytes`. Verglichen wurde nur mit der Fassung
		// des Blattes, und der Satz des Schreibers blieb unter „Hinweise“ stehen - zwei Erklaerungen fuer ein einziges „?“.
		// Jetzt faellt fuer jedes Zeichen, das der Abschnitt „Zeichen“ nennt, auch die Fassung des Schreibers weg.
		foreach ( $chars as $char ) {
			$notices[] = CompanionText::say( 'cp1252_replacement', array( 'char' => self::codepoint( (string) $char ) ) );
		}
		$out = array();
		foreach ( $warnings as $warning ) {
			if ( ! in_array( (string) $warning, $notices, true ) ) {
				$out[] = $warning;
			}
		}
		return $out;
	}

	/**
	 * Ein Text, der in eine Spalte passt - notfalls gekuerzt (Befund G9-17).
	 *
	 * `Cell()` bricht nicht um und schneidet nicht ab: Ein Text, der breiter
	 * ist als seine Zelle, laeuft ueber den Nachbarn und ueber den Rand
	 * hinaus. Gekuerzt wird mit `…` - das Zeichen hat in CP1252 ein Byte
	 * (0x85), es wird also nicht selbst zum Fragezeichen.
	 *
	 * @param string $text UTF-8-Text.
	 * @param float  $mm   Verfuegbare Breite in Millimetern.
	 */
	public static function fit( string $text, float $mm ): string {
		if ( self::string_width( $text ) <= $mm ) {
			return $text;
		}
		$kurz = $text;
		while ( '' !== $kurz && self::string_width( $kurz . '…' ) > $mm ) {
			$kurz = mb_substr( $kurz, 0, mb_strlen( $kurz, 'UTF-8' ) - 1, 'UTF-8' );
		}
		return rtrim( $kurz ) . '…';
	}

	/**
	 * The summary rows this sheet carries, in contract order (Befund 19-1).
	 *
	 * Pure so it can be read by a test instead of by eye. A row the local
	 * edition has no data for - fees per provider, payout count - is marked
	 * `service` in the contract and never reaches this loop.
	 *
	 * Befund P-8-020: Die Seite stand hier fest verdrahtet - `'plugin' !==
	 * $row['side']` -, und weil der Vertrag heute nur `both` und `service`
	 * kennt, war die Frage immer wahr. Sie zu STREICHEN waere falsch gewesen:
	 * Sie wird in dem Augenblick gebraucht, in dem jemand eine reine
	 * `plugin`-Zeile eintraegt. `CompanionSheet::account_rows()` stellt
	 * dieselbe Frage zwei Dateien weiter mit der Seite als WERT und hat das
	 * Problem nicht - also bekommt sie diese Methode genauso.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 * @param string               $side 'plugin' or 'service' - die Ausgabe, fuer die gerendert wird.
	 * @return array<int, array{label: string, value: string}>
	 * @throws \InvalidArgumentException When the contract carries a row this edition has no renderer for.
	 */
	public static function summary_rows( array $data, string $side = 'plugin' ): array {
		$out = array();
		foreach ( CompanionSheet::SUMMARY_ROWS as $row ) {
			if ( 'both' !== $row['side'] && $side !== $row['side'] ) {
				continue;
			}
			// Paket 3 ([828], LGP-0206-009): Traegt das Blatt die Tabelle „Erloese je Konto“, sagt sie den Umsatz je Satz und
			// mehr - die Zeilen „Umsatz brutto {Satz}“ entfallen, wie auf dem Blatt des Dienstes (`revenue_rows_absent`).
			if ( 'revenue_rows_absent' === ( $row['condition'] ?? '' ) && array() !== (array) ( $data['erloese_je_konto'] ?? array() ) ) {
				continue;
			}
			switch ( $row['id'] ) {
				case 'line_count':
					$out[] = array(
						'label' => $row['label'],
						'value' => self::zahl( (int) $data['line_count'] ),
					);
					break;
				case 'orders_refunds':
					// Befund A1-15: ONE refund number per sheet. It used to
					// count entries of a per-rate list here and distinct ids
					// in the repeat sentence - two numbers, same word, two
					// blocks apart. Refunds the period holds but this batch
					// does not book are named rather than folded in.
					$unbooked = (int) ( $data['refund_unbooked_count'] ?? 0 );
					$value    = self::zahl( (int) $data['order_count'] ) . ' / ' . self::zahl( (int) $data['refund_count'] );
					if ( $unbooked > 0 ) {
						$value .= sprintf( ' (%s nicht gebucht)', self::zahl( $unbooked ) );
					}
					$out[] = array(
						'label' => $row['label'],
						'value' => $value,
					);
					break;
				case 'turnover_per_rate':
					// LGP-0206-011 (Paket 2, Schritt 6.7): absteigend nach dem Satz, hier und nicht erst in
					// `ExportService::per_rate_sums()` - die Gleichlauf-Probe gab die Saetze ungeordnet herein, und das Blatt
					// druckte sie so. Dieselbe Regel wie `summaryRows()` im Dienst.
					$sf_saetze = (array) $data['per_rate'];
					uksort( $sf_saetze, static fn ( $a, $b ): int => self::satz_aus( (string) $b ) <=> self::satz_aus( (string) $a ) );
					foreach ( $sf_saetze as $label => $cents ) {
						$out[] = array(
							'label' => str_replace( '{label}', (string) $label, $row['label'] ),
							'value' => Money::format_eur( (int) $cents ),
						);
					}
					break;
				case 'turnover_total':
					// Befund R-155: Der Block fuehrte den Umsatz je
					// Steuersatz und die Kontrollzahl des Stapels - und die
					// Kanzlei musste die Steuersatzzeilen von Hand addieren,
					// um zu sehen, ob die Kontrollzahl aufgeht. Gerechnet
					// wird aus GENAU den Zahlen, die die Zeilen darueber
					// drucken: keine zweite Rechnung, sondern deren Summe.
					$sf_gesamt = 0;
					foreach ( (array) $data['per_rate'] as $sf_cents ) {
						$sf_gesamt += (int) $sf_cents;
					}
					$out[] = array(
						'label' => $row['label'],
						'value' => Money::format_eur( $sf_gesamt ),
					);
					break;
				case 'refund_sum':
					$out[] = array(
						'label' => $row['label'],
						'value' => Money::format_eur( (int) $data['refund_sum'] ),
					);
					break;
				case 'batch_total':
					// [577] (O-1-006): die Summe aller Umsaetze - beim
					// DATEV-Import "Summe Soll" und "Summe Haben" zugleich.
					$out[] = array(
						'label' => $row['label'],
						'value' => Money::format_eur( (int) $data['sum_total_cents'] ),
					);
					break;
				default:
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- programmer-facing: $row['id'] comes from CompanionSheet's own constant table, never from a request, and this branch means the table gained a row that this switch does not render. It reaches the event log, never a screen (Guard::fail, Befund 6-6).
					throw new \InvalidArgumentException( "Companion sheet row '{$row['id']}' has no local renderer" );
			}
		}
		return $out;
	}

	/**
	 * Die Zeilen der Tabelle „Umsatzsteuer je Steuersatz“ (Paket 3, [797] 2, [811]; LGP-5156-001).
	 *
	 * Rein, damit eine Probe sie liest statt eines PDF - und die Wahrheitstabelle `tax_per_rate.cases` aus
	 * `fixtures/companion-sheet.json` haelt dieses Blatt und das des Dienstes (`steuerZeilen()` in
	 * `saas/lib/close/companion-summary.ts`) an dieselben Zeilen. Gerechnet wird hier nichts: Brutto, DATEV-Steuer und
	 * Steuer der Bestellungen kommen aus dem Monatsstand (`SteuerJeSatz::rechnen()`), die Differenz ist ihr Unterschied.
	 *
	 * Eine Zeile steht erst ab `TAX_PER_RATE_THRESHOLD_CENTS` Unterschied je Satz; darunter ist es der Rundungscent jeder
	 * Einzelbuchung, und das Blatt soll eine Seite bleiben. Absteigend nach dem Satz, wie der Summenblock. Die Differenz
	 * ist DATEV minus Bestellungen, mit Vorzeichen: „-1,20 €“ heisst, die Rechnungen weisen mehr Steuer aus, als DATEV bucht.
	 *
	 * @param array<int, array<string, mixed>> $je_satz Je Satz `satz` (Text, „19.00“), `brutto`, `steuer_datev`, `steuer_shop`.
	 * @return array<int, array<int, string>> Je Zeile die fuenf Zellen in der Reihenfolge von `TAX_PER_RATE_COLUMNS`.
	 */
	public static function steuer_zeilen( array $je_satz ): array {
		$zeilen = array();
		foreach ( $je_satz as $eintrag ) {
			$differenz = (int) $eintrag['steuer_datev'] - (int) $eintrag['steuer_shop'];
			if ( abs( $differenz ) < CompanionSheet::TAX_PER_RATE_THRESHOLD_CENTS ) {
				continue;
			}
			$zeilen[] = array(
				'satz'   => (float) $eintrag['satz'],
				'zellen' => array(
					CompanionSheet::format_rate( (float) $eintrag['satz'] ) . ' %',
					Money::format_eur( (int) $eintrag['brutto'] ),
					Money::format_eur( (int) $eintrag['steuer_datev'] ),
					Money::format_eur( (int) $eintrag['steuer_shop'] ),
					( $differenz > 0 ? '+' : '' ) . Money::format_eur( $differenz ),
				),
			);
		}
		usort( $zeilen, static fn ( array $a, array $b ): int => $b['satz'] <=> $a['satz'] );
		return array_column( $zeilen, 'zellen' );
	}

	/**
	 * Die Zeilen der Tabelle „Erloese je Konto“ (Paket 3, LGP-0206-009, LGP-0223-009, LGP-0428-008, DECISIONS [824]).
	 *
	 * Rein, damit die Wahrheitstabelle `revenue_per_account.cases` aus `fixtures/companion-sheet.json` dieses Blatt und das
	 * des Dienstes (`erloesZeilen()` in `saas/lib/close/companion-summary.ts`) an dieselben Zeilen haelt. Gerechnet wird
	 * hier nur das Netto (Umsatz minus Erstattungen minus Steuer); alles andere kommt aus dem Monatsstand. Die
	 * Reihenfolge ist die des Rechners. Eine OSS-Zeile nennt Land und Satz, das Land als DATEV-Kuerzel wie in Feld 40.
	 *
	 * @param array<int, array<string, mixed>> $je_konto Je Konto `konto`, `land`, `satz` (Text, „20.00“), `umsatz`,
	 *                                                   `erstattungen`, `steuer`.
	 * @return array<int, array<int, string>> Je Zeile die fuenf Zellen in der Reihenfolge von `REVENUE_PER_ACCOUNT_COLUMNS`.
	 */
	public static function erloes_zeilen( array $je_konto ): array {
		$zeilen = array();
		foreach ( $je_konto as $eintrag ) {
			$konto = (string) (int) $eintrag['konto'];
			if ( null !== ( $eintrag['land'] ?? null ) && null !== ( $eintrag['satz'] ?? null ) ) {
				$konto .= ' · ' . \Saldofest\Extf\EuCountries::datev_code( (string) $eintrag['land'] ) . ' ' . CompanionSheet::format_rate( (float) $eintrag['satz'] ) . ' %';
			}
			$netto    = (int) $eintrag['umsatz'] - (int) $eintrag['erstattungen'] - (int) $eintrag['steuer'];
			$zeilen[] = array(
				$konto,
				Money::format_eur( (int) $eintrag['umsatz'] ),
				Money::format_eur( (int) $eintrag['erstattungen'] ),
				Money::format_eur( $netto ),
				Money::format_eur( (int) $eintrag['steuer'] ),
			);
		}
		return $zeilen;
	}

	/**
	 * Eine Tabelle: Kopf fett in 8 pt, Zeilen in 9 pt, die erste Spalte links, die uebrigen rechtsbuendig (Paket 3, [824];
	 * die Bauart von `steuertabelle()`).
	 *
	 * @param object                         $pdf     FPDF instance.
	 * @param array<int, string>             $kopf    Die Spaltenkoepfe.
	 * @param array<int, array<int, string>> $zeilen  Die Zeilen.
	 * @param array<int, float>              $breiten Die Spaltenbreiten in Millimetern.
	 */
	private static function tabelle( object $pdf, array $kopf, array $zeilen, array $breiten ): void {
		$pdf->SetFont( 'Helvetica', 'B', 8 );
		foreach ( $kopf as $i => $zelle ) {
			$pdf->Cell( $breiten[ $i ], 5, self::t( $zelle ), 0, 0, 0 === $i ? 'L' : 'R' );
		}
		$pdf->Ln( 5 );
		$pdf->SetFont( 'Helvetica', '', 9 );
		foreach ( $zeilen as $zeile ) {
			foreach ( $zeile as $i => $zelle ) {
				$pdf->Cell( $breiten[ $i ], 5, self::t( $zelle ), 0, 0, 0 === $i ? 'L' : 'R' );
			}
			$pdf->Ln( 5 );
		}
	}

	/**
	 * Die Tabelle je Steuersatz: Kopf fett in 8 pt, Zeilen in 9 pt, der Satz links, die Betraege rechtsbuendig.
	 *
	 * @param object                         $pdf    FPDF instance.
	 * @param array<int, array<int, string>> $zeilen Aus `steuer_zeilen()`.
	 */
	private static function steuertabelle( object $pdf, array $zeilen ): void {
		$pdf->SetFont( 'Helvetica', 'B', 8 );
		foreach ( CompanionSheet::TAX_PER_RATE_COLUMNS as $i => $kopf ) {
			$pdf->Cell( self::STEUER_SPALTEN_MM[ $i ], 5, self::t( $kopf ), 0, 0, 0 === $i ? 'L' : 'R' );
		}
		$pdf->Ln( 5 );
		$pdf->SetFont( 'Helvetica', '', 9 );
		foreach ( $zeilen as $zeile ) {
			foreach ( $zeile as $i => $zelle ) {
				$pdf->Cell( self::STEUER_SPALTEN_MM[ $i ], 5, self::t( $zelle ), 0, 0, 0 === $i ? 'L' : 'R' );
			}
			$pdf->Ln( 5 );
		}
	}

	/**
	 * The repeat-run sentence of Blaupause 4.7: which run this replaces, when
	 * it was made, and what is different about it (Befund A1-03).
	 *
	 * Falls back to the bare sentence when the previous run is unknown - a
	 * row written before the source figures existed, or a run whose
	 * predecessor was removed by hand. Claiming a delta of zero there would
	 * be an assertion beyond what is known.
	 *
	 * Paket 2, Schritt 7.3 (LGP-0423-006): Hat der Lauf ein Belegbilder-Paket, folgt der Satz, dass es das des vorigen
	 * Laufs ersetzt - mit neuen Kennungen; wer beide uebertraegt, hat die Belege zweimal. Dieselbe Regel wie
	 * `mitPaketSatz()` im Dienst.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	public static function repeat_sentence( array $data ): string {
		$satz = self::wiederholung( $data );
		if ( true !== ( $data['has_package'] ?? false ) ) {
			return $satz;
		}
		$dienst   = $data['dienst_vorher'] ?? null;
		$previous = $data['previous_run'] ?? null;
		$vorher   = is_array( $dienst )
			? (int) $dienst['lauf']
			: ( is_array( $previous ) && isset( $previous['run_number'] ) ? (int) $previous['run_number'] : (int) $data['run_number'] - 1 );
		return $satz . ' ' . CompanionText::say( 'repeat_package', array( 'previous' => $vorher ) );
	}

	/**
	 * Der Wiederholungssatz selbst - ohne den Satz zum Paket.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	private static function wiederholung( array $data ): string {
		$run      = (int) $data['run_number'];
		$previous = $data['previous_run'] ?? null;
		// Befund A03b-07: Blaupause 4.7 verlangt das Datum des ersetzten
		// Laufs. Das Plugin kannte es, der Dienst nannte es nicht - und weil
		// der Dienst es nicht immer kennt, traegt der Platzhalter seine
		// eigene Praeposition. Ein Satz, zwei Faelle.
		$when = is_array( $previous ) && '' !== (string) ( $previous['created_at'] ?? '' )
			? ' vom ' . (string) $previous['created_at']
			: '';
		// LGP-0297-008 (Paket 2, Schritt 6.7): der Lauf, der wirklich geschrieben wurde - nicht „Lauf n-1“.
		$vorher = is_array( $previous ) && isset( $previous['run_number'] ) ? (int) $previous['run_number'] : $run - 1;
		// Paket 2, Schritt 6.8 ([773] F12): Ersetzt dieser Export einen Lauf der Saldofest-App, sagt das Blatt welchen.
		$dienst = $data['dienst_vorher'] ?? null;
		if ( is_array( $dienst ) ) {
			return CompanionText::say(
				'repeat_after_service',
				array(
					'previous' => (int) $dienst['lauf'],
					'when'     => '' === (string) $dienst['am'] ? '' : ' vom ' . (string) $dienst['am'],
				)
			) . ' ' . CompanionText::say( 'repeat_datev', array( 'previous' => (int) $dienst['lauf'] ) );
		}
		// LGP-0300-006: was die Kanzlei mit dem ersetzten Stapel tut.
		$datev = ' ' . CompanionText::say( 'repeat_datev', array( 'previous' => $vorher ) );
		if ( ! is_array( $previous ) ) {
			// A row written before the source figures existed. Claiming
			// "nothing changed" would be an assertion beyond what is known.
			return CompanionText::say(
				'repeat_unknown',
				array(
					'previous' => $vorher,
					'when'     => $when,
				)
			) . $datev;
		}
		$before = $previous['source'];
		$now    = $data['source'];
		if ( $before === $now ) {
			// Paket 2, Schritt 6.8 (LGP-5102-001): Dieselben drei Zahlen sind noch nicht dieselbe Datei - wie im Dienst.
			$abdruck_vorher = $previous['lauf_digest'] ?? null;
			$abdruck_jetzt  = $data['lauf_digest'] ?? null;
			$gebucht        = is_string( $abdruck_vorher ) && is_string( $abdruck_jetzt ) && $abdruck_vorher !== $abdruck_jetzt;
			return CompanionText::say(
				$gebucht ? 'repeat_bookings_changed' : 'repeat_unchanged',
				array(
					'previous' => $vorher,
					'when'     => $when,
					'orders'   => (int) $now['order_count'],
					'refunds'  => (int) $now['refund_count'],
					'gross'    => Money::format_eur( (int) $now['sum_total_cents'] ),
				)
			) . $datev;
		}
		return CompanionText::say(
			'repeat_changed',
			array(
				'previous'       => $vorher,
				'when'           => $when,
				'orders_before'  => (int) $before['order_count'],
				'orders_now'     => (int) $now['order_count'],
				'orders_delta'   => self::signed( (int) $now['order_count'] - (int) $before['order_count'] ),
				'refunds_before' => (int) $before['refund_count'],
				'refunds_now'    => (int) $now['refund_count'],
				'refunds_delta'  => self::signed( (int) $now['refund_count'] - (int) $before['refund_count'] ),
				'gross_before'   => Money::format_eur( (int) $before['sum_total_cents'] ),
				'gross_now'      => Money::format_eur( (int) $now['sum_total_cents'] ),
			)
		) . $datev;
	}

	/**
	 * A count with its sign, so "0" and "-3" read as what they are.
	 *
	 * @param int $value The difference.
	 */
	private static function signed( int $value ): string {
		return ( $value > 0 ? '+' : '' ) . (string) $value;
	}

	/**
	 * Bold section heading.
	 *
	 * @param object $pdf  FPDF instance.
	 * @param string $text Heading text (UTF-8).
	 */
	private static function heading( object $pdf, string $text ): void {
		++self::$abschnitte;
		// Paket 3 ([821], LGP-5151-007): Eine Ueberschrift steht nie allein am Seitenende. Sie braucht Platz fuer sich und
		// zwei Zeilen darunter - sonst beginnt ihr Abschnitt auf der naechsten Seite. Bis dahin stand „Hinweise“ als letzte
		// Zeile von Seite 1 und die Hinweise selbst auf Seite 2; geschuetzt war nur der Fusssatz.
		if ( self::$abschnitte === self::$umbruch_vor || ! self::passt( $pdf, 7 + 2 * 5 ) ) {
			$pdf->AddPage();
		}
		$pdf->SetFont( 'Helvetica', 'B', 11 );
		$pdf->Cell( 0, 7, self::t( $text ), 0, 1 );
	}

	/**
	 * Ob auf der laufenden Seite noch so viel Hoehe frei ist, in Millimetern - dieselbe Grenze, an der FPDF selbst umbricht.
	 *
	 * @param object $pdf   FPDF instance.
	 * @param float  $hoehe Benoetigte Hoehe in Millimetern.
	 */
	private static function passt( object $pdf, float $hoehe ): bool {
		return $pdf->GetY() + $hoehe <= $pdf->GetPageHeight() - self::RAND_UNTEN_MM;
	}

	/**
	 * Der Satz aus einer Beschriftung wie "19,00 %" - zum Sortieren der Umsatzzeilen.
	 *
	 * @param string $label Beschriftung.
	 */
	private static function satz_aus( string $label ): float {
		return (float) str_replace( ',', '.', (string) preg_replace( '/[^0-9,]/', '', $label ) );
	}

	/**
	 * "102.000" - eine Anzahl mit Tausenderpunkt (LGP-5105-011, Paket 2, Schritt 6.7), wie `zahl()` im Dienst.
	 *
	 * Nicht `Format::count()`: Das Blatt ist ein deutsches Dokument, auch in einem Shop, dessen WordPress Englisch
	 * spricht - und `count()` nimmt die Trennzeichen aus der Uebersetzung.
	 *
	 * @param int $n Die Anzahl.
	 */
	private static function zahl( int $n ): string {
		return number_format( (float) $n, 0, ',', '.' );
	}

	/**
	 * Ein Vorgang in fremder Waehrung, wie die Kanzlei ihn einzeln bucht: „Bestellung 139 vom 05.01.2026: 45,00 CHF“
	 * (Paket 2, Schritt 7.7, LGP-5151-005). Das Datum in der Zeit des Shops, der Betrag in seiner Waehrung.
	 *
	 * @param array<string, mixed> $vorgang Ein Eintrag von `Draht::fremde()`.
	 */
	private static function fremder_vorgang( array $vorgang ): string {
		$datum = (string) ( $vorgang['datum'] ?? '' );
		// Lieber die Rohform auf dem Blatt als ein erfundenes Datum (`Format::date_de`) - `date_create()` sagt `false`.
		$zeit = date_create( $datum );
		if ( false !== $zeit ) {
			$datum = $zeit->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) )->format( 'd.m.Y' );
		}
		$betrag = number_format( abs( (int) ( $vorgang['betrag'] ?? 0 ) ) / 100, 2, ',', '.' ) . ' ' . (string) ( $vorgang['waehrung'] ?? '' );
		return sprintf(
			'erstattung' === ( $vorgang['art'] ?? '' ) ? 'Erstattung zu Bestellung %1$s vom %2$s: %3$s' : 'Bestellung %1$s vom %2$s: %3$s',
			(string) ( $vorgang['nummer'] ?? '' ),
			$datum,
			$betrag
		);
	}

	/**
	 * Ein Vorgang mit Datenfehler im Shop, wie die Kanzlei ihn einzeln bucht: „Bestellung 1234 vom 02.06.2026 über
	 * 130,00 €: Die Aufteilung nach Steuersaetzen …“ (Paket 3, [812]). Das Datum in der Zeit des Shops wie bei
	 * `fremder_vorgang()`; der Grund ist der Satz des geteilten Vertrags zu seiner Regel.
	 *
	 * @param array<string, mixed> $vorgang Ein Eintrag von `Draht::datenfehler()`.
	 */
	private static function vorgang_mit_datenfehler( array $vorgang ): string {
		$datum = (string) ( $vorgang['datum'] ?? '' );
		$zeit  = date_create( $datum );
		if ( false !== $zeit ) {
			$datum = $zeit->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) )->format( 'd.m.Y' );
		}
		$gruende = array(
			'R14' => CompanionText::say( 'datenfehler_R14' ),
			'R15' => CompanionText::say( 'datenfehler_R15' ),
			'R16' => CompanionText::say( 'datenfehler_R16' ),
			'R19' => CompanionText::say( 'datenfehler_R19' ),
			// Paket 3 ([830], LGP-7030-015): der fuenfte Datenfehler.
			'R29' => CompanionText::say( 'datenfehler_R29' ),
		);
		$regel   = (string) ( $vorgang['regel'] ?? '' );
		return sprintf(
			'erstattung' === ( $vorgang['art'] ?? '' ) ? 'Erstattung zu Bestellung %1$s vom %2$s über %3$s: %4$s' : 'Bestellung %1$s vom %2$s über %3$s: %4$s',
			(string) ( $vorgang['nummer'] ?? '' ),
			$datum,
			Money::format_eur( abs( (int) ( $vorgang['betrag'] ?? 0 ) ) ),
			$gruende[ $regel ] ?? $regel
		);
	}

	/**
	 * Ein Aufzaehlungspunkt mit haengendem Einzug (LGP-0206-023, Paket 2, Schritt 6.7).
	 *
	 * Der Punkt stand im Text, und jede Folgezeile begann wieder unter ihm statt unter dem ersten Wort. Jetzt steht er
	 * in einer eigenen schmalen Zelle; `MultiCell()` setzt jede Zeile an dieselbe x-Position wie die erste.
	 *
	 * @param object $pdf  FPDF instance.
	 * @param string $text Der Punkt (UTF-8), ohne Aufzaehlungszeichen.
	 */
	private static function punkt( object $pdf, string $text ): void {
		$pdf->SetFont( 'Helvetica', '', 9 );
		$kodiert = self::fliesstext( $text );
		// Paket 3 ([821], LGP-5151-007): Ein Punkt bis drei Zeilen bricht nicht ueber die Seite, ein laengerer nicht vor
		// seiner zweiten Zeile. Bis dahin brach ein Prueflistenpunkt nach „Diese“ auf die naechste Seite.
		$zeilen = self::zeilen( $pdf, $kodiert, self::PUNKT_MM );
		if ( ! self::passt( $pdf, 5.0 * ( $zeilen <= 3 ? $zeilen : 2 ) ) ) {
			$pdf->AddPage();
		}
		$pdf->Cell( self::PUNKT_MM, 5, self::t( '•' ), 0, 0 );
		$pdf->MultiCell( 0, 5, $kodiert, 0, 'L' );
	}

	/**
	 * Wie viele Zeilen ein schon kodierter Text ueber die volle Breite braucht - in der gerade gesetzten Schrift.
	 *
	 * Dieselbe Rechnung wie `MultiCell()`: Woerter, bis die naechste nicht mehr passt. FPDF selbst sagt es nicht.
	 *
	 * @param object $pdf  FPDF instance.
	 * @param string $text   CP1252-Text.
	 * @param float  $einzug Was links vom Text abgeht, in Millimetern (der Punkt einer Aufzaehlung).
	 */
	private static function zeilen( object $pdf, string $text, float $einzug = 0.0 ): int {
		$breite = $pdf->GetPageWidth() - self::RAND_LINKS_MM - self::RAND_RECHTS_MM - $einzug - 2;
		$zeilen = 1;
		$zeile  = '';
		foreach ( explode( ' ', $text ) as $wort ) {
			$probe = '' === $zeile ? $wort : $zeile . ' ' . $wort;
			if ( '' !== $zeile && $pdf->GetStringWidth( $probe ) > $breite ) {
				++$zeilen;
				$zeile = $wort;
			} else {
				$zeile = $probe;
			}
		}
		return $zeilen;
	}

	/**
	 * Two-column mapping row (label, account).
	 *
	 * @param object     $pdf     FPDF instance.
	 * @param string     $label   Row label (UTF-8).
	 * @param int|string $account Account number or placeholder.
	 */
	private static function mapping_row( object $pdf, string $label, $account ): void {
		$pdf->SetFont( 'Helvetica', '', 9 );
		// Befund G9-17: Die Beschriftung kommt aus dem Shop - der Haendler
		// vergibt den Titel seiner Zahlart selbst. `Cell()` bricht nicht um
		// und schneidet nicht ab; ab etwa 110 Zeichen stand die Bezeichnung
		// ueber der Kontonummer. Zwei Millimeter Abzug sind FPDFs `cMargin`
		// links und rechts in der Zelle.
		$pdf->Cell( self::LABEL_MM, 5, self::t( self::fit( $label, self::LABEL_MM - 2.0 ) ), 0, 0 );
		$pdf->Cell( 0, 5, self::t( (string) $account ), 0, 1, 'R' );
	}

	/**
	 * One line of the header block: the label in grey in a fixed column,
	 * the value beside it ([577]).
	 *
	 * @param object $pdf   FPDF instance.
	 * @param string $label Label (UTF-8).
	 * @param string $value Value (UTF-8).
	 */
	private static function kopfzeile( object $pdf, string $label, string $value ): void {
		$pdf->SetFont( 'Helvetica', '', 9 );
		$pdf->SetTextColor( 85, 85, 85 );
		$pdf->Cell( 58, 5, self::t( $label ), 0, 0 );
		$pdf->SetTextColor( 0, 0, 0 );
		$pdf->MultiCell( 0, 5, self::fliesstext( $value ), 0, 'L' );
	}

	/**
	 * Womit das Blatt entstand: Plugin-Fassung und Rechenfassung. GoBD Rz. 80 und 150 ff. verlangen, dass die Regeln
	 * eines Stapels mit ihrer Fassung nachvollziehbar bleiben; die Fassung stand nur in Feld 31 der Datei, die
	 * Rechenfassung nirgends. Das Blatt des Dienstes druckt dieselbe Zeile mit seiner eigenen Fassung.
	 *
	 * @param array<string, mixed> $data Blattdaten; `plugin_version` und `rechenfassung` ueberschreiben die laufenden Werte.
	 */
	public static function erzeugt_mit( array $data ): string {
		$fassung = (string) ( $data['plugin_version'] ?? ( defined( 'SALDOFEST_VERSION' ) ? SALDOFEST_VERSION : '' ) );
		$rechen  = (int) ( $data['rechenfassung'] ?? \Saldofest\Monatsstand\Monatsstand::RECHENFASSUNG );
		return 'Saldofest-Plugin ' . ( '' === $fassung ? 'unbekannt' : $fassung ) . ', Rechenfassung ' . $rechen;
	}

	/**
	 * Beraternummer / Mandantennummer as the file carries them - with the
	 * word "Platzhalter" when they are 99999/1 ([577], O-1-003).
	 *
	 * Paket 3 (LGP-0221-001, [824]): je Nummer. Gedruckt werden die Werte aus den Feldern 11 und 12 der Datei, und genannt
	 * wird, welche davon ein Platzhalter ist (`HeaderSettings::platzhalter()`). Bis hierher druckte das Blatt bei EINER
	 * fehlenden Nummer „99999 / 1 (Platzhalter …)“ - auch neben einer Datei mit „12345;1“ -, und eine echte
	 * Mandantennummer 1 galt immer als Platzhalter.
	 *
	 * @param array<string, mixed> $data Companion payload.
	 */
	public static function numbers_label( array $data ): string {
		$settings    = (array) ( $data['settings'] ?? array() );
		$berater     = is_numeric( $settings['consultant_number'] ?? null ) ? (int) $settings['consultant_number'] : null;
		$mandant     = is_numeric( $settings['client_number'] ?? null ) ? (int) $settings['client_number'] : null;
		$platzhalter = \Saldofest\Extf\HeaderSettings::platzhalter( $berater, $mandant );
		$werte       = array(
			'berater' => (string) ( $berater ?? \Saldofest\Extf\HeaderSettings::CONSULTANT_PLACEHOLDER ),
			'mandant' => (string) ( $mandant ?? \Saldofest\Extf\HeaderSettings::CLIENT_PLACEHOLDER ),
		);
		if ( $platzhalter['berater'] && $platzhalter['mandant'] ) {
			return CompanionText::say( 'numbers_placeholders', $werte );
		}
		if ( $platzhalter['berater'] || $platzhalter['mandant'] ) {
			return CompanionText::say( 'numbers_placeholder_one', $werte + array( 'nummer' => $platzhalter['berater'] ? 'Beraternummer' : 'Mandantennummer' ) );
		}
		return $werte['berater'] . ' / ' . $werte['mandant'];
	}

	/**
	 * Der Satz zu den Konventionskonten - nur fuer die, die die Kontenzuordnung zeigt, sonst '' (Paket 3, [821];
	 * LGP-5107-021).
	 *
	 * Bis zum 17.10.2026 stand der Satz zu den vier Konventionskonten von Stripe und Klarna unter
	 * jeder Kontenzuordnung - auch unter einer mit den Konten der Kanzlei (Stripe 1220, Klarna 1230) und unter der eines
	 * Shops ohne Stripe und Klarna. Rein, damit die Wahrheitstabelle `convention_accounts.cases` aus
	 * `fixtures/companion-sheet.json` dieses Blatt und das des Dienstes (`konventionsSatz()`) an dieselben Saetze haelt.
	 *
	 * @param array<int, int|string> $konten Die Konten, die die Kontenzuordnung des Blattes zeigt.
	 */
	public static function konventionssatz( array $konten ): string {
		$genannt = array();
		foreach ( CompanionSheet::CONVENTION_ACCOUNTS as $konto => $anbieter ) {
			if ( in_array( $konto, array_map( 'intval', $konten ), true ) ) {
				$genannt[] = sprintf( '%d (%s)', $konto, $anbieter );
			}
		}
		if ( array() === $genannt ) {
			return '';
		}
		return str_replace( '{konten}', implode( ', ', $genannt ), CompanionSheet::note( 'account_conventions' ) );
	}

	/**
	 * Die Beschriftung einer Zeile der Kontenzuordnung - mit dem Zusatz „Bank 1“, wenn ihr Konto das Konto „Bank 1“ des
	 * Kontenrahmens ist (Paket 3, LGP-0220-016, DECISIONS [824]).
	 *
	 * Saldofest schlaegt fuer PayPal 1210 (SKR03) / 1810 (SKR04) vor, und das ist im DATEV-Standardkontenrahmen „Bank 1“ -
	 * in vielen Kanzleien schon das Geschaeftskonto des Mandanten. Fuer Stripe und Klarna nannte das Blatt seine Nummern
	 * Konventionen, fuer PayPal nichts. Erkannt wird Bank 1 in jeder Sachkontenlaenge: 1210, 12100, 121000 - nicht 12101.
	 * Rein, damit die Wahrheitstabelle `bank_eins.cases` dieses Blatt und das des Dienstes (`bankEinsLabel()`) haelt.
	 *
	 * @param string     $skr     `skr03` oder `skr04` (Gross- oder Kleinschreibung).
	 * @param string     $label   Die Beschriftung der Zeile.
	 * @param int|string $account Ihr Konto.
	 */
	public static function bank_eins_label( string $skr, string $label, $account ): string {
		$bank_eins = CompanionSheet::BANK_EINS[ strtolower( $skr ) ] ?? null;
		if ( null === $bank_eins || 1 !== preg_match( '/^' . $bank_eins . '0*$/D', (string) $account ) ) {
			return $label;
		}
		return str_replace( '{label}', $label, CompanionSheet::note( 'bank_eins' ) );
	}

	/**
	 * Two-column sum row with right-aligned value.
	 *
	 * @param object $pdf   FPDF instance.
	 * @param string $label Row label (UTF-8).
	 * @param string $value Formatted amount.
	 */
	private static function sum_row( object $pdf, string $label, string $value ): void {
		$pdf->SetFont( 'Helvetica', '', 9 );
		// Dieselbe Regel wie in `mapping_row()`: Die Beschriftung „Umsatz
		// brutto {label}" traegt einen Steuersatz aus den Einstellungen.
		$pdf->Cell( self::LABEL_MM, 5, self::t( self::fit( $label, self::LABEL_MM - 2.0 ) ), 0, 0 );
		$pdf->Cell( 0, 5, self::t( $value ), 0, 1, 'R' );
	}

	/**
	 * Flowing text as the sheet sets it: bound (`Typografie`), then encoded like `t()`. A single-line `Cell()` never
	 * breaks and takes `t()`.
	 *
	 * @param string $utf8 UTF-8 input text.
	 */
	private static function fliesstext( string $utf8 ): string {
		return self::t( Typografie::text( $utf8 ) );
	}

	/**
	 * FPDF core fonts are CP1252: run text through the shared encoder.
	 *
	 * @param string $utf8 UTF-8 input text.
	 */
	private static function t( string $utf8 ): string {
		// Paket 3 (LGP-0326-002, [824]): Ein Tabulator, Zeilenumbruch oder anderes Steuerzeichen in einem Shop- oder
		// Zahlartnamen kam als Steuerbyte in den Inhaltsstrom - die Schrift hat dafuer kein Zeichen. `MultiCell()` bricht an
		// Leerzeichen um; ein Umbruch im Namen ist auf diesem Blatt keiner.
		return Cp1252::encode( Cp1252::ohne_steuerzeichen( $utf8 ), self::$replaced, self::$transliterated );
	}

	/**
	 * A character the page cannot draw, named so it can be found.
	 *
	 * The shared sentence has a place for the character itself, and the
	 * DATEV warning puts it there - that text is UTF-8. A CP1252 page is
	 * exactly the place where it cannot stand, so it is named by its
	 * codepoint instead. Same sentence, the only value that survives.
	 *
	 * @param string $char One UTF-8 character.
	 */
	private static function codepoint( string $char ): string {
		// Befund A03b-01: eine Regel, ein Ort - der Kodierer, der die Frage
		// ueberhaupt stellt.
		return \Saldofest\Extf\Cp1252::codepoint( $char );
	}

	/**
	 * Hint lines for the sanitised references (Befund A3-1).
	 *
	 * Split by whether the merchant can act on it. An order or invoice number
	 * lives in the shop and can be changed, so it is named. A payment-service
	 * payout id cannot be changed by anyone, and every Stripe id carries an
	 * underscore that always becomes '-' - one line per payout would put
	 * thirty lines on the sheet of an ordinary month. That is the A-7
	 * mistake, where one hint per transaction turned two hundred orders into
	 * four hundred unreadable lines.
	 *
	 * The cap is new for this side too: a shop whose invoicing plugin hands
	 * out five hundred hand-formatted numbers would otherwise get five
	 * hundred lines on a sheet that is meant to be read.
	 *
	 * The sentences are generated from fixtures/companion-sentences.json, so
	 * this sheet and the service's cannot drift apart.
	 *
	 * @param array<int, array{raw: string, cleaned: string, source?: string}> $refs Sanitised references.
	 * @return array<int, string>
	 */
	private static function cleaned_ref_hints( array $refs ): array {
		$actionable = array();
		$bundled    = array();
		foreach ( $refs as $ref ) {
			$source = (string) ( $ref['source'] ?? 'order' );
			if ( 'order' === $source || 'refund' === $source ) {
				$actionable[] = $ref;
			} else {
				$bundled[] = $ref;
			}
		}

		$hints = array();
		$shown = array_slice( $actionable, 0, CompanionText::INDIVIDUAL_CLEANED_REFS );
		foreach ( $shown as $ref ) {
			$hints[] = CompanionText::say(
				'cleaned_ref',
				array(
					'raw'     => $ref['raw'],
					'cleaned' => $ref['cleaned'],
				)
			);
		}
		if ( count( $actionable ) > count( $shown ) ) {
			$hints[] = CompanionText::say( 'cleaned_ref_more', array( 'count' => count( $actionable ) - count( $shown ) ) );
		}
		if ( array() !== $bundled ) {
			$first   = $bundled[0];
			$hints[] = CompanionText::say(
				'cleaned_ref_bundled',
				array(
					'count'   => count( $bundled ),
					'raw'     => $first['raw'],
					'cleaned' => $first['cleaned'],
				)
			);
		}
		return $hints;
	}
}
