<?php
/**
 * Human-readable invoice PDF plus PDF/A-3 embedding (Blaupause 5.9.1).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

defined( 'ABSPATH' ) || exit;

use Saldofest\Format;
use Saldofest\Money;
use Saldofest\Vendor\horstoeko\zugferd\ZugferdDocumentPdfMerger;
use Saldofest\Vendor\horstoeko\zugferd\ZugferdSettings;
use Saldofest\Typografie;

/**
 * Pure layer: renders the visual invoice with FPDF and lets the scoped
 * library embed the CII XML as a PDF/A-3 attachment. The ZUGFeRD hybrid is
 * the merchant-facing document; XRechnung ships as a separate XML file
 * (5.9.9).
 *
 * The text font is embedded (Befund D-5). FPDF's core fonts are never
 * embedded, and ISO 19005-3 demands embedding even for the fourteen
 * standard fonts - a file built from them fails every PDF/A check while its
 * own metadata claims PDF/A-3. Liberation Sans is metrically compatible
 * with Helvetica, so the layout is unchanged; see fonts/README.md for
 * source, licence and how the definitions are regenerated.
 *
 * German on purpose ([724], P-10-039), like the companion sheet (P-9-068):
 * no label here goes through `__()`. The mandatory items of an invoice
 * (§ 14 Abs. 4 UStG) must not depend on the language of whoever is logged
 * in, of the cron run, or of a translation plugin - `__()` would hand each
 * of them the pen. The CII XML embedded next to them is language-neutral
 * anyway.
 */
final class PdfRenderer {

	/**
	 * Font family registered with FPDF. All three styles carry the same
	 * family name and differ only in the definition file.
	 *
	 * NOT "LiberationSans" (Befund 14-13). The Liberation licence header
	 * names "Liberation" as a Reserved Font Name, and OFL 1.1 clause 3
	 * forbids a Modified Version from using it - subsetting to CP1252 is a
	 * modification. This name is not cosmetic either: it becomes the
	 * /BaseFont entry of every invoice PDF the product produces, so it is
	 * the one place where the licence is actually kept or broken. Where the
	 * font comes from stays declared, in fonts/README.md and in NOTICE.
	 */
	public const FONT_FAMILY = 'SfInvoiceSans';

	/**
	 * The XMP extension schema of every invoice PDF, in the asset folder of the library: the PDF/A extension schema
	 * description that Factur-X/ZUGFeRD prescribes, which the library loads with `simplexml_load_file()` when it writes
	 * the metadata. The library calls it `facturx_extension_schema.xmp`; its content is plain XML (RDF/XML), and the
	 * package ships it unchanged under this name, because the plugin directory at wordpress.org does not admit the
	 * `.xmp` extension. The build of the bundled libraries renames the file; `render()` gives the library the name.
	 */
	public const XMP_SCHEMA = 'facturx_extension_schema.xml';

	/**
	 * Y position after which a position row starts a new page.
	 *
	 * BEFUND P-9-006, ZWEITE HAELFTE: Hier stand *„leaving 40 mm keeps the
	 * totals block from ever standing alone"*, und das ist nachgerechnet
	 * falsch. Die Pruefung lautet `GetY() + $height > 245`; eine Position darf
	 * also bei 244,9 beginnen und endet dann bei 250,9 (einzeilig) bis 262,9
	 * (dreizeilig).
	 *
	 * Paket 4 (LGP-0229-010): Auch der Satz, der danach hier stand („40 mm
	 * Reserve reichen dem Summenblock, wenn die letzte Position einzeilig
	 * ist“), stimmte nicht - der Block braucht 4 mm Abstand und 6 bis 7 mm je
	 * Zeile, bei zwei Steuersaetzen und einer Rundung 37 mm. Die Zahl sichert
	 * jetzt nur noch, wofuer sie da ist: wann eine POSITION die Seite wechselt.
	 * Den Summenblock haelt `visual_pdf()` selbst zusammen - es rechnet seine
	 * Hoehe aus `totals_rows()` und setzt ihn geschlossen auf die naechste
	 * Seite, wenn er nicht mehr passt.
	 */
	private const PAGE_BREAK_AT = 245.0;

	/** A4, hoch. */
	private const PAGE_HEIGHT_MM = 297.0;

	/** Der untere Rand, mit dem `SetAutoPageBreak()` arbeitet. */
	private const BOTTOM_MARGIN_MM = 25.0;

	/** Zeilenhoehe des Fusstextes (Befund P-9-007). */
	private const FOOTER_LINE_MM = 4.0;

	/**
	 * Was der Absenderzeile im Fenster zusteht (Befund P-9-010).
	 *
	 * Sie beginnt bei x = 20; das Blatt ist 210 mm breit und behaelt 10 mm
	 * Rand. 180 mm ist damit alles, was da ist - und nicht ein Millimeter
	 * mehr, weil `Cell()` eine zu lange Zeile nicht abschneidet, sondern
	 * ueber die Papierkante hinaus zeichnet.
	 */
	private const SENDER_WIDTH_MM = 180.0;

	/**
	 * Wo die Ruecksendeangabe steht: in der untersten Zeile der Zusatz- und
	 * Vermerkzone des Anschriftfeldes, DIN 5008 Form B (Befund B-11f; Paket 4,
	 * LGP-0229-009). Die Zone reicht von 45 bis 62,7 mm; die Zeile endet bei
	 * 62 mm.
	 */
	public const SENDER_LINE_Y_MM = 58.0;

	/** Wo die Anschrift beginnt - die Anschriftzone, DIN 5008 Form B. @see self::SENDER_LINE_Y_MM */
	public const ADDRESS_Y_MM = 62.7;

	/** Wo das Anschriftfeld endet - 45 mm + 45 mm, DIN 5008 Form B. */
	public const ADDRESS_END_MM = 90.0;

	/** Wo der Informationsblock rechts beginnt - DIN 5008 Form B. */
	public const INFO_Y_MM = 50.0;

	/** Breite einer Wertzeile im Informationsblock: von x = 155 bis zum Satzspiegel bei 190 mm. */
	public const INFO_VALUE_MM = 35.0;

	/**
	 * Obergrenze der Nachkommastellen im Einzelpreis (Befund P-9-002).
	 *
	 * Sechs, weil danach keine Menge mehr hilft, die auf einer Rechnung
	 * vorkommt, und weil eine Zahl mit sieben Stellen in eine 28 mm breite
	 * Spalte nicht mehr passt. Erreicht wird die Grenze nur von Mengen, die
	 * sich nicht glatt teilen lassen - die Schleife bricht sonst frueher ab.
	 */
	private const UNIT_PRICE_MAX_DECIMALS = 6;

	/**
	 * Characters the visible page could not carry (Befund A5-17).
	 *
	 * Filled while one document is drawn and handed to the caller when
	 * it is done. Static because `t()` is - and renders never nest:
	 * `render()` builds one document from start to finish.
	 *
	 * @var string[]
	 */
	private static array $unmappable = array();

	/**
	 * Die Zeichen, die ein ÄHNLICHER Buchstabe ersetzt hat (Befund A09-07).
	 *
	 * Getrennt vom Sammler darüber, weil es der Kundin etwas anderes sagt:
	 * Ein `?` sieht man, ein ersetzter Buchstabe nicht.
	 *
	 * @var string[]
	 */
	private static array $transliterated = array();

	/**
	 * Die Codepunkte, fuer die die Rechnungsschrift eine Glyphe hat (Paket 4, LGP-5152-013) - gesetzt, wenn die
	 * Schrift angemeldet wird, gefragt von `t()`.
	 *
	 * @var array<int, true>
	 */
	private static array $abdeckung = array();

	/**
	 * Render the complete ZUGFeRD PDF/A-3 for one document.
	 *
	 * The `$unmappable` collector is the point of Befund A5-17: the page
	 * is drawn in CP1252 and the embedded XML is UTF-8, so a Greek,
	 * Cyrillic or Turkish name exists in one layer and not in the other.
	 * `Cp1252::encode()` has reported that since A3-1 - the DATEV path
	 * turns it into the companion sheet's `cp1252_replacement` sentence -
	 * and this renderer threw the report away 41 times per invoice.
	 *
	 * @param array<string, mixed> $data       Neutral invoice data (CiiBuilder schema).
	 * @param string               $profile    CiiBuilder profile of the embedded XML.
	 * @param bool                 $is_sample  Adds the MUSTER watermark (assistant test invoice).
	 * @param string[]             $unmappable Receives the characters the page replaced by '?'.
	 * @param string[]             $transliterated Receives the characters a similar letter replaced (A09-07).
	 * @param string|null          $xml        Die gepruefte XML, die eingebettet wird; ohne sie baut `CiiBuilder::build()` sie.
	 * @return string PDF bytes.
	 */
	public static function render( array $data, string $profile, bool $is_sample = false, array &$unmappable = array(), array &$transliterated = array(), ?string $xml = null ): string {
		try {
			// LGP-0326-003: Veraltet-Hinweise der Bibliotheken (FPDF, FPDI,
			// horstoeko) erreichen die Ausgabe nicht - sonst stuende auf einem
			// Server mit `display_errors` eine Zeile vor den PDF-Bytes.
			$base = \Saldofest\VendorNotices::shielded( static fn (): string => self::visual_pdf( $data, $is_sample ) );

			/*
			 * Paket 4 (LGP-0229-023): EINGEBETTET WIRD, WAS GEPRUEFT WURDE. Hier stand `CiiBuilder::builder()`, und die
			 * Bibliothek serialisierte die XML beim Einbetten ein drittes Mal - neben der Datei, die `RuntimeChecks`
			 * geprueft und `Issuer` abgelegt hatte. Jetzt sind es Bytes: die uebergebenen, sonst die von
			 * `CiiBuilder::build()`, demselben Weg, den `Issuer` geht. `PdfTest` vergleicht die Anlage Byte fuer Byte.
			 */
			$xml = $xml ?? CiiBuilder::build( $data, $profile );

			/*
			 * BEFUND G9-08: DIE DATEI SPRACH ENGLISCH UND NANNTE EINE FREMDE
			 * BIBLIOTHEK.
			 *
			 * Ohne diese drei Setter setzt die Bibliothek ihre Vorgaben:
			 * `xmp:CreatorTool` = „Factur-X PHP library v… by HorstOeko",
			 * der Titel `{Verkaeufer} : {docTypeName} {Nummer}` mit ENGLISCHEM
			 * `docTypeName` („Invoice" / „Credit Note"), und als Betreff
			 * „FacturX/ZUGFeRD Invoice … dated … issued by …".
			 *
			 * Der Kunde oeffnet die Dokumenteigenschaften seiner deutschen
			 * Rechnung und liest englische Metadaten und den Namen einer
			 * fremden Bibliothek; „Saldofest" steht dort nicht - die Datei ist
			 * also auch nicht rueckverfolgbar, wenn ein Pruefer fragt, womit
			 * sie erzeugt wurde.
			 *
			 * `setAdditionalCreatorTool()` ERSETZT die Bibliothek nicht, es
			 * stellt uns davor („Saldofest x.y / Factur-X PHP library …") -
			 * und das ist die Wahrheit: Beide haben daran gearbeitet.
			 *
			 * Die Vorlagen bekommen `%1$s` = Nummer, `%2$s` = docTypeName,
			 * `%3$s` = Verkaeufer, `%4$s` = Datum. `%2$s` bleibt ungenutzt,
			 * weil es das englische Wort ist; die Dokumentart steht deutsch in
			 * `document_title()`, und die kennt nur diese Seite.
			 */
			// Die Vorlagen laufen bei der Bibliothek durch `sprintf()`. Eine
			// Rechnungsnummer darf ein Prozentzeichen tragen - das Muster
			// vergibt der Haendler -, und ein nacktes `%` waere dort kein
			// Zeichen, sondern eine Formatanweisung. Also verdoppelt.
			$titel = str_replace( '%', '%%', self::document_title( $data ) );
			return \Saldofest\VendorNotices::shielded(
				static function () use ( $xml, $base, $titel, $data ): string {
					// The library's own setting for the file it reads for the XMP metadata (see XMP_SCHEMA).
					ZugferdSettings::setXmpMetaDataFilename( self::XMP_SCHEMA );
					$buendel = new ZugferdDocumentPdfMerger( $xml, $base );
					// Paket 4 (LGP-0229-013, LGP-0324-001, LGP-0427-002): was die Bibliothek fest schreibt - siehe dort.
					RechnungsPdfWriter::einsetzen( $buendel );
					return $buendel
						->setAdditionalCreatorTool( 'Saldofest ' . ( defined( 'SALDOFEST_VERSION' ) ? SALDOFEST_VERSION : '' ) )
						->setTitleTemplate( $titel )
						->setSubjectTemplate( $titel . ' von %3$s — E-Rechnung im Format ZUGFeRD/Factur-X' )
						->setKeywordTemplate( '381' === (string) ( $data['type_code'] ?? '380' ) ? 'Stornorechnung, E-Rechnung, ZUGFeRD, Factur-X' : 'Rechnung, E-Rechnung, ZUGFeRD, Factur-X' )

						/*
						 * Paket 4 (LGP-0229-003, LGP-0229-013): Beziehung und Anlagenleiste legt die Rechnung selbst fest,
						 * statt die Vorgaben der Bibliothek zu erben. „Alternative“ verlangt ZUGFeRD fuer Deutschland
						 * (Factur-X 1.07.2, Kap. 6.2.2): Die XML IST die Rechnung, das Blatt ihre lesbare Form - die
						 * Vorgabe „Data“ sagte, die Anlage enthalte nur Daten zu einem Dokument. Und die Leiste mit den
						 * Anlagen oeffnete sich bei jeder Kundin, die die Rechnung ansehen will.
						 */
						->setAttachmentRelationshipTypeToAlternative()
						->hideAttachmentPane()
						->generateDocument()
						->downloadString();
				}
			);
		} finally {
			// Also on the way out of a throw: what was replaced up to that
			// point is still true, and leaving the static filled would let
			// it leak into the next document.
			$unmappable           = self::$unmappable;
			$transliterated       = self::$transliterated;
			self::$unmappable     = array();
			self::$transliterated = array();
		}
	}

	/**
	 * Directory holding the FPDF font definitions and the compressed font
	 * programs. Resolved relative to this file so the pure layer keeps
	 * working in the test suite, where no WordPress constant exists.
	 */
	public static function font_dir(): string {
		return dirname( __DIR__, 3 ) . '/fonts';
	}

	/**
	 * The visual layer only (no embedding) - reused by render().
	 *
	 * @param array<string, mixed> $data      Neutral invoice data.
	 * @param bool                 $is_sample MUSTER watermark flag.
	 * @return string PDF bytes.
	 *
	 * @throws \RuntimeException When the bundled FPDF library is missing.
	 */
	public static function visual_pdf( array $data, bool $is_sample ): string {
		// Jedes Blatt beginnt leer: Wer nur das Blatt zeichnet (eine Probe, eine Vorschau), las die Liste nie aus, und das
		// naechste `render()` meldete die Zeichen des vorigen Dokuments als seine eigenen (Paket 4, LGP-7040-035).
		self::$unmappable     = array();
		self::$transliterated = array();
		self::fpdf_base();
		$pdf = new InvoicePdf( 'P', 'mm', 'A4' );
		$pdf->SetAutoPageBreak( true, 25 );
		// Italic is only used by the optional footer text; FPDF embeds every
		// registered face whether it is used or not, so it is registered on
		// demand and a shop without a footer ships a smaller invoice.
		$has_footer = '' !== trim( (string) ( $data['footer_text'] ?? '' ) );
		self::register_fonts( $pdf, $has_footer );
		$pdf->AliasNbPages();

		/*
		 * BEFUND P-9-006: DER KOPF GEHT VOR DIE ERSTE SEITE, NICHT DAHINTER.
		 *
		 * Der Seitenkopf stand an drei Stellen von Hand - und fehlte auf
		 * jeder Seite, die FPDF selbst anlegt. Jetzt haengt er an `Header()`,
		 * das FPDF bei JEDEM `AddPage()` ruft, auch bei den eigenen. Deshalb
		 * muss er vor dem ersten `AddPage()` gesetzt sein.
		 */
		$pdf->sf_header = static function ( $seite ) use ( $data, $is_sample ): void {
			// Befund P-9-008: Das Wasserzeichen stand einmal, vor der
			// Positionsschleife - eine mehrseitige Musterrechnung trug ab
			// Seite 2 kein Kennzeichen mehr. Es gehoert in denselben Kopf und
			// vor den Inhalt, damit es hinter ihm liegt.
			if ( $is_sample ) {
				$seite->SetFont( self::FONT_FAMILY, 'B', 72 );
				$seite->SetTextColor( 225, 225, 225 );
				$seite->Text( 35, 180, self::t( 'MUSTER' ) );
				$seite->SetTextColor( 0, 0, 0 );
			}
			self::page_marker( $seite, $data );
		};
		$pdf->AddPage();

		/*
		 * BEFUND P-9-009: METADATEN WOLLEN UTF-8, NICHT CP1252.
		 *
		 * Hier stand `SetTitle( self::t( … ), true )`. `t()` hat den Text da
		 * bereits nach CP1252 kodiert, und `true` sagt FPDF „das ist UTF-8".
		 * FPDF reicht ihn an `iconv( 'UTF-8', 'UTF-16BE', … )` weiter, und
		 * iconv gibt bei ungueltigem UTF-8 `false` zurueck **und meldet sich**.
		 *
		 * Gemessen mit der Rechnungsnummer `RE-2026-ÄÖÜ-1`:
		 * `Notice: iconv(): Detected an illegal character in input string`,
		 * und der Titel bestand nur noch aus der Byte-Order-Mark `feff` - also
		 * aus nichts. Auf einem Wirt mit `display_errors = On`, auf geteilten
		 * Paketen keine Seltenheit, steht diese Meldung mitten in der Antwort.
		 *
		 * Das Begleitblatt beantwortet dieselbe Frage seit jeher andersherum
		 * (`Companion.php:47` uebergibt `false`): zwei Blaetter, zwei
		 * Antworten. Metadaten sind der eine Ort im Dokument, der CP1252
		 * gerade NICHT will.
		 */
		// BEFUND B-11a: Hier stand fest „Rechnung", auch auf einer
		// Stornorechnung - waehrend die sichtbare Ueberschrift achtzig Zeilen
		// tiefer korrekt nach `type_code` verzweigt. Ein Wort, eine Quelle.
		//
		// Paket 4 (LGP-0229-014): Dieser Titel gehoert dem SICHTBLATT allein -
		// dem Zwischenstand, den `visual_pdf()` zurueckgibt und den Proben
		// lesen. Die ausgelieferte Datei uebernimmt nur die Seiten; ihren Titel
		// setzt `render()` ueber `setTitleTemplate()` aus derselben Quelle.
		$pdf->SetTitle( self::document_title( $data ), true );

		$seller   = (array) $data['seller'];
		$buyer    = (array) $data['buyer'];
		$currency = strtoupper( trim( (string) ( $data['currency'] ?? 'EUR' ) ) );
		if ( '' === $currency ) {
			$currency = 'EUR';
		}

		/*
		 * BEFUND P-9-010: DIE ABSENDERZEILE LIEF UEBER DIE BLATTKANTE HINAUS.
		 *
		 * `Cell()` bricht nicht um und schneidet nicht ab - FPDF zeichnet
		 * weiter, auch ueber das Papier hinaus. Gemessen mit der wirklich
		 * eingebetteten Schrift bei 8 pt: Eine Absenderzeile wie
		 * „Feinkost und Delikatessen Mueller-Luedenscheidt Handelsgesellschaft
		 * mbH & Co. KG · Industriestrasse 145b, Gebaeude C, Eingang Nord ·
		 * 12345 Duesseldorf-Oberkassel" misst 215,2 mm und endet ab x = 20 bei
		 * 235,2 mm. Das Blatt ist 210 mm breit: **25 mm liegen ausserhalb**,
		 * stehen aber vollstaendig im Inhaltsstrom - gezeichnet, nur nicht
		 * sichtbar. Die Ruecksendeangabe endet mitten im Wort an der Kante.
		 *
		 * Gekuerzt statt verkleinert: Die Zeile ist die Wiederholung des
		 * Briefkopfes im Fenster, keine Pflichtangabe. Ein zweiter Schriftgrad
		 * auf dem Blatt waere dafuer ein hoher Preis.
		 *
		 * Paket 4 (LGP-0229-018): Hier stand, die Zeile stehe „vollstaendig im
		 * Adressblock“. Der Adressblock ist der des KUNDEN - Strasse, PLZ und
		 * Ort des Haendlers standen nirgends sonst auf dem Blatt, und eine
		 * Rechnung muss sie tragen (§ 14 Abs. 4 Satz 1 Nr. 1 UStG). Sie stehen
		 * jetzt vollstaendig im Briefkopf (`letterhead()`), umgebrochen statt
		 * gekuerzt; nur die Zeile im Fenster darf gekuerzt bleiben.
		 */

		/*
		 * BEFUND B-11f: DER ANSCHRIFTBLOCK SASS ZU HOCH FUERS FENSTERKUVERT.
		 *
		 * Die Absenderzeile stand bei y = 30, der Empfaenger ab y = 40 -
		 * gemessen begann seine erste Zeile bei y = 43,66 mm. DIN 5008 setzt
		 * das Anschriftfeld in Form A ab 45 mm an, in Form B ab 50 mm. Wer
		 * die Rechnung ausdruckt und im Fensterumschlag verschickt, sieht die
		 * Anschrift nicht im Fenster. Fuer einen Webshop selten - aber es
		 * kostet nichts, es richtig zu setzen, und es ist genau die Sorte
		 * Kleinigkeit, an der ein Beleg als selbstgebaut erkannt wird.
		 *
		 * Paket 4 (LGP-0229-009): Hier stand „Form A: Ruecksendeangabe bei 45 mm,
		 * Anschrift ab 50 mm“ - das sind die Masse keiner der beiden Formen.
		 * Form A beginnt das Feld bei 27 mm, Form B bei 45 mm, und in beiden
		 * gehoert die Ruecksendeangabe in die Zusatz- und Vermerkzone UEBER der
		 * Anschriftzone. Gewaehlt ist Form B, die Form der gaengigen
		 * Fensterumschlaege mit Fenster ab 45 mm: Ruecksendeangabe in der
		 * untersten Zeile der Vermerkzone (bis 62,7 mm), Anschrift ab 62,7 mm.
		 */
		$pdf->SetFont( self::FONT_FAMILY, '', 8 );
		$pdf->SetXY( 20, self::SENDER_LINE_Y_MM );
		$absender = (string) $seller['company'] . ' · ' . (string) $seller['street'] . ' · ' . (string) $seller['postcode'] . ' ' . (string) $seller['city'];
		$pdf->Cell( 0, 4, self::t( self::ellipsize( $pdf, $absender, self::SENDER_WIDTH_MM ) ), 0, 1 );
		self::letterhead( $pdf, $seller );
		self::logo( $pdf, (string) ( $data['logo'] ?? '' ) );
		$pdf->SetFont( self::FONT_FAMILY, '', 11 );
		$pdf->SetXY( 20, self::ADDRESS_Y_MM );
		$pdf->MultiCell(
			85,
			5,
			self::fliesstext( self::anschrift( $buyer ) ),
			0,
			'L'
		);

		/*
		 * Meta block right.
		 *
		 * Paket 4 (LGP-0295-005): Der Wert stand als `Cell( 0, … )` ab x = 155 -
		 * ohne Umbruch und ohne Kuerzung. „buchhaltung@mein-shop.de · +49 221
		 * 98765432“ oder eine Leitweg-ID mit 46 Zeichen liefen ueber die
		 * Papierkante. Jeder Wert bricht jetzt auf die 35 mm bis zum
		 * Satzspiegel um, mit derselben `wrap()` wie die Positionen, und die
		 * Hoehe zaehlt mit; „Rueckfragen“ steht in zwei Zeilen.
		 */
		$meta = self::meta_rows( $data );
		$y    = self::INFO_Y_MM;
		foreach ( $meta as $row ) {
			$pdf->SetXY( 120, $y );
			$pdf->SetFont( self::FONT_FAMILY, '', 9 );
			$pdf->Cell( 35, 5, self::t( $row[0] ), 0, 0 );
			$pdf->SetFont( self::FONT_FAMILY, 'B', 9 );
			foreach ( explode( "\n", $row[1] ) as $absatz ) {
				foreach ( self::wrap( $pdf, $absatz, self::INFO_VALUE_MM - 2.0 ) as $zeile ) {
					$pdf->SetXY( 155, $y );
					$pdf->Cell( self::INFO_VALUE_MM, 5, self::t( $zeile ), 0, 1 );
					$y += 5;
				}
			}
		}

		// Title - unter dem Anschriftfeld und unter dem Informationsblock.
		$pdf->SetXY( 20, max( self::ADDRESS_END_MM + 5, $y + 10 ) );
		$pdf->SetFont( self::FONT_FAMILY, 'B', 14 );
		$pdf->Cell( 0, 8, self::t( self::document_title( $data ) ), 0, 1 );

		/*
		 * BEFUND B-11d: DIE LIEFERANSCHRIFT STAND IN DER XML UND NICHT AUF DEM
		 * BLATT.
		 *
		 * `ship_to` wird erhoben und als BG-13 uebertragen; `PdfRenderer` kam
		 * der Schluessel nirgends vor. Bei einer Ausfuhr- oder
		 * innergemeinschaftlichen Lieferung ist sie der Nachweis, WOHIN
		 * geliefert wurde - und wer die Rechnung liest, liest das Blatt.
		 * (Paket 4, LGP-0295-004: fuehrend ist die XML, nicht das Blatt; das
		 * Blatt traegt die Angabe, damit ein Mensch sie sieht.)
		 *
		 * Gedruckt wird sie nur, wenn sie von der Rechnungsanschrift ABWEICHT:
		 * Dieselbe Anschrift zweimal auf einem Blatt ist kein Nachweis,
		 * sondern Laerm.
		 */
		// Paket 4 (LGP-0427-007): Fuer einen Kaeufer im Ausland steht unter dem Titel ein fester englischer Schluessel zu den
		// Begriffen des Blattes. Fest geschrieben, nicht ueber `__()` - die Pflichtangaben haengen an keiner Sprache der
		// Oberflaeche ([724]); das Blatt bleibt deutsch und wird zweisprachig lesbar.
		$schluessel = self::english_key( $data );
		if ( null !== $schluessel ) {
			$pdf->SetFont( self::FONT_FAMILY, '', 8 );
			$pdf->SetX( 20 );
			$pdf->MultiCell( 170, 4, self::fliesstext( $schluessel ), 0, 'L' );
			$pdf->Ln( 1 );
		}

		$ship_to = self::differing_ship_to( $data );
		if ( null !== $ship_to ) {
			$pdf->SetFont( self::FONT_FAMILY, '', 9 );
			$pdf->SetX( 20 );
			$pdf->MultiCell( 170, 5, self::fliesstext( 'Lieferanschrift: ' . $ship_to ), 0, 'L' );
			$pdf->Ln( 1 );
		}

		// Positions table. A long invoice runs over several pages, and the
		// column headings are repeated on each of them - without that, page
		// two of a forty-position invoice is a wall of unlabelled numbers.
		self::table_header( $pdf );
		$pdf->SetFont( self::FONT_FAMILY, '', 9 );
		$pos = 0;
		foreach ( (array) $data['positions'] as $position ) {
			++$pos;
			$lines = self::wrap( $pdf, (string) $position['name'], 68.0 );
			// Paket 4 (LGP-0409-006): der Preis, den die Kundin im Shop gesehen hat, unter der Bezeichnung.
			$brutto = self::brutto_zeile( $position, $currency );
			if ( null !== $brutto ) {
				$lines[] = $brutto;
			}
			$line_count = count( $lines );
			$height     = 6 * $line_count;
			if ( $pdf->GetY() + $height > self::PAGE_BREAK_AT ) {
				$pdf->AddPage();
				$pdf->SetY( 30 );
				self::table_header( $pdf );
				$pdf->SetFont( self::FONT_FAMILY, '', 9 );
			}
			$top = $pdf->GetY();
			$pdf->SetXY( 20, $top );
			$pdf->Cell( 10, 6, (string) $pos, 0, 0 );
			$pdf->Cell( 70, 6, self::t( $lines[0] ), 0, 0 );
			$pdf->Cell( 18, 6, self::t( self::menge_mit_einheit( $position ) ), 0, 0, 'R' );
			$pdf->Cell( 28, 6, self::t( self::unit_price_label( $position, $currency ) ), 0, 0, 'R' );
			$pdf->Cell( 16, 6, self::t( self::rate_cell( (float) $position['tax_rate'], (string) $position['tax_category'] ) ), 0, 0, 'R' );
			$pdf->Cell( 28, 6, self::t( self::money( (int) $position['net_cents'], $currency ) ), 0, 1, 'R' );
			for ( $i = 1; $i < $line_count; $i++ ) {
				$pdf->SetX( 30 );
				$pdf->Cell( 70, 6, self::t( $lines[ $i ] ), 0, 1 );
			}
			$pdf->SetY( $top + $height );
		}
		foreach ( (array) ( $data['allowances'] ?? array() ) as $allowance ) {
			if ( $pdf->GetY() + 6 > self::PAGE_BREAK_AT ) {
				$pdf->AddPage();
				$pdf->SetY( 30 );
				self::table_header( $pdf );
				$pdf->SetFont( self::FONT_FAMILY, '', 9 );
			}
			$pdf->SetX( 20 );
			$pdf->Cell( 10, 6, '', 0, 0 );

			/*
			 * BEFUND G9-04: HIER STAND `…wrap( … )[0]` - NUR DIE ERSTE ZEILE.
			 *
			 * Die Positionsschleife zwoelf Zeilen darueber setzt lange Namen
			 * mehrzeilig; diese nahm davon die erste Zeile und warf den Rest
			 * weg. Gemessen an einem Grund von 103 Zeichen standen **44** auf
			 * dem Bogen - ohne Auslassungszeichen, ohne Hinweis: Der Leser
			 * sieht nicht einmal, dass etwas fehlt.
			 *
			 * Auf einem Steuerdokument steht damit ein abgeschnittener Grund -
			 * genau das, was der Kommentar an `OrderInvoiceData` als
			 * unzulaessig bezeichnet: „cutting it off would drop information
			 * from a tax document."
			 */
			$grund_zeilen = self::wrap( $pdf, (string) ( $allowance['reason'] ?? 'Gutschein' ), 68.0 );
			$grund_oben   = $pdf->GetY();
			$pdf->Cell( 70, 6, self::t( $grund_zeilen[0] ), 0, 0 );
			$pdf->Cell( 18, 6, '', 0, 0 );
			$pdf->Cell( 28, 6, '', 0, 0 );
			$pdf->Cell( 16, 6, self::t( self::rate_cell( (float) $allowance['tax_rate'], (string) $allowance['tax_category'] ) ), 0, 0, 'R' );
			$pdf->Cell( 28, 6, self::t( '-' . self::money( (int) $allowance['amount_cents'], $currency ) ), 0, 1, 'R' );
			$grund_anzahl = count( $grund_zeilen );
			for ( $i = 1; $i < $grund_anzahl; $i++ ) {
				$pdf->SetX( 30 );
				$pdf->Cell( 70, 6, self::t( $grund_zeilen[ $i ] ), 0, 1 );
			}
			$pdf->SetY( $grund_oben + 6 * $grund_anzahl );
		}

		// Totals block.
		$totals = (array) $data['totals'];
		$storno = '381' === (string) ( $data['type_code'] ?? '380' );
		// Befund B-08: Welche Zeilen der Block traegt, entscheidet jetzt eine
		// reine Regel (`totals_rows()`); hier wird nur noch gezeichnet.
		$summen = self::totals_rows( $totals, (array) $data['taxes'], $currency, (string) ( $data['type_code'] ?? '380' ) );
		// Paket 4 (LGP-0229-010): Der Block steht geschlossen. Passt er nicht
		// mehr bis zum Umbruch bei 272 mm, beginnt er auf der naechsten Seite -
		// sonst stand „Summe Netto“ unten auf der einen und der
		// „Rechnungsbetrag“ oben auf der anderen.
		$block = 4.0;
		foreach ( $summen as $row ) {
			$block += true === $row['strong'] ? 7.0 : 6.0;
		}
		if ( $pdf->GetY() + $block > self::PAGE_HEIGHT_MM - self::BOTTOM_MARGIN_MM ) {
			$pdf->AddPage();
			$pdf->SetY( 30 );
		}
		$pdf->Ln( 4 );
		foreach ( $summen as $row ) {
			$pdf->SetX( self::TOTALS_X_MM );
			$pdf->SetFont( self::FONT_FAMILY, true === $row['strong'] ? 'B' : '', true === $row['strong'] ? 10 : 9 );
			$hoehe  = true === $row['strong'] ? 7 : 6;
			$rahmen = true === $row['rule'] ? 'T' : 0;
			$pdf->Cell( self::TOTALS_LABEL_MM, $hoehe, self::t( (string) $row['label'] ), $rahmen, 0 );
			$pdf->Cell( self::TOTALS_AMOUNT_MM, $hoehe, self::t( (string) $row['value'] ), $rahmen, 1, 'R' );
		}

		// Notes (Storno reference, § 19 sentence, exemption reasons).
		$pdf->Ln( 6 );
		$pdf->SetFont( self::FONT_FAMILY, '', 9 );
		foreach ( (array) ( $data['notes'] ?? array() ) as $note ) {
			$pdf->SetX( 20 );
			$pdf->MultiCell( 170, 5, self::fliesstext( (string) $note ), 0, 'L' );
		}
		foreach ( (array) $data['taxes'] as $tax ) {
			$reason = trim( (string) ( $tax['exemption_reason'] ?? '' ) );
			if ( '' !== $reason && ! self::note_present( $data, $reason ) ) {
				$pdf->SetX( 20 );
				$pdf->MultiCell( 170, 5, self::fliesstext( $reason ), 0, 'L' );
			}
		}

		// Payment block.
		$payment = (array) ( $data['payment'] ?? array() );
		if ( '' !== trim( (string) ( $payment['terms_text'] ?? '' ) ) && ! ( $storno && self::is_payment_sentence( (string) $payment['terms_text'] ) ) ) {
			$pdf->SetX( 20 );
			$pdf->MultiCell( 170, 5, self::fliesstext( self::skonto_readable( (string) $payment['terms_text'] ) ), 0, 'L' );
		}

		/*
		 * Paket 4 (LGP-0427-010): Eine Stornorechnung fordert kein Geld an - die
		 * Bankverbindung des Haendlers darunter las sich wie ein Zahlungsziel,
		 * und „Zahlung erfolgte ueber …“ wie ein zweiter Zahlungseingang. Beides
		 * steht auf dem Blatt eines Stornos nicht mehr.
		 *
		 * Paket 4 (LGP-0229-008, LGP-0229-016): Die IBAN steht in der Papierform
		 * (ISO 13616-1: Vierergruppen) - im XML und gespeichert bleibt sie
		 * elektronisch -, und die Ueberweisung nennt ihren Verwendungszweck.
		 */
		if ( ! $storno && isset( $payment['iban'] ) && '' !== $payment['iban'] ) {
			$pdf->SetX( 20 );
			$holder = trim( (string) ( $payment['account_holder'] ?? $seller['company'] ) );
			$zweck  = CiiBuilder::payment_reference( $data );
			$pdf->MultiCell(
				170,
				5,
				self::fliesstext( 'Bankverbindung: ' . $holder . ' · IBAN ' . self::iban_paper( (string) $payment['iban'] ) . ( isset( $payment['bic'] ) && '' !== (string) $payment['bic'] ? ' · BIC ' . (string) $payment['bic'] : '' ) . ( null === $zweck ? '' : ' · Verwendungszweck: ' . $zweck ) ),
				0,
				'L'
			);
		}

		/*
		 * BEFUND P-9-007: DER FUSSTEXT HAENGTE JEDER RECHNUNG EINE SEITE AN.
		 *
		 * Hier stand `SetY( -32 )` - eine feste Zeile, 32 mm ueber dem Blattende.
		 * Nachgerechnet: y = 297,0 - 32 = 265,0; der Umbruch schlaegt bei
		 * 297,0 - 25 = 272,0 zu; `MultiCell` mit h = 4 bricht um, sobald
		 * y + h > 272,0. Zeile 1 endet bei 269,0 und passt. **Zeile 2 endet bei
		 * 273,0 und bekommt eine eigene Seite** - eine Seite, auf der nichts
		 * steht als der Rest des Fusstextes (und die bis P-9-006 nicht einmal
		 * die Rechnungsnummer trug).
		 *
		 * Es war also Platz fuer genau EINE Zeile. Gemessen an der Kursivschrift
		 * dieses Plugins bricht die Zeile bei 170 mm nach rund 108 Zeichen -
		 * und die vollstaendige Pflichtangabenzeile einer GmbH nach § 35a GmbHG
		 * (Firma, Sitz, Registergericht, HRB, Geschaeftsfuehrer, USt-IdNr.)
		 * misst gemessene 192 mm. Das ist kein Ausreisser, sondern das, wofuer
		 * das Feld da ist: Ein GmbH-Shop verschickte ab dem ersten Tag JEDE
		 * Rechnung zweiseitig.
		 *
		 * Gesetzt wird der Block jetzt nach seiner WIRKLICHEN Hoehe, gezaehlt
		 * mit derselben `wrap()`, die die Positionsspalte umbricht. Und er
		 * steht bei x = 20 wie alles andere auf dem Blatt: FPDFs Vorgabe ist
		 * 10 mm, und `MultiCell` nahm sie - der Fusstext stand 10 mm links von
		 * jeder anderen Zeile der Seite (Befund G9-02).
		 */
		if ( isset( $data['footer_text'] ) && '' !== trim( (string) $data['footer_text'] ) ) {
			$pdf->SetFont( self::FONT_FAMILY, 'I', 8 );
			$zeilen = self::wrap( $pdf, (string) $data['footer_text'], 170.0 );
			$hoehe  = self::FOOTER_LINE_MM * (float) count( $zeilen );
			$oben   = self::PAGE_HEIGHT_MM - self::BOTTOM_MARGIN_MM - $hoehe;
			// Ein Fusstext, der bis in den Inhalt reichen wuerde, bekommt eine
			// eigene Seite - mit Kopf, seit P-9-006. Abschneiden waere hier die
			// schlechtere Wahl: Was im Fuss steht, steht dort, weil das Gesetz
			// es verlangt.
			if ( $oben < $pdf->GetY() + self::FOOTER_LINE_MM ) {
				$pdf->AddPage();
			}
			$pdf->SetY( $oben );
			foreach ( $zeilen as $zeile ) {
				$pdf->SetX( 20 );
				$pdf->Cell( 170, self::FOOTER_LINE_MM, self::t( $zeile ), 0, 1 );
			}
		}

		return (string) $pdf->Output( 'S' );
	}

	/**
	 * Register the embedded styles with tFPDF.
	 *
	 * Paket 4 (LGP-5152-013): Bis hierher waren es FPDF-Definitionen, auf den CP1252-Vorrat verkleinert - „Łukasz“
	 * stand als „Lukasz“, „Σοφία“ als „?????“ auf dem Blatt. Jetzt liegen die ganzen Schnitte als TrueType bei, und
	 * tFPDF bettet je Rechnung genau die Glyphen ein, die sie braucht. Welche Zeichen die Schrift kennt, merkt sich
	 * `t()` (`$abdeckung`); fuer alle anderen bleibt das Fragezeichen, und der Hinweis nennt sie.
	 *
	 * @param object $pdf         tFPDF instance (`InvoicePdf`).
	 * @param bool   $with_italic Whether the italic face is needed.
	 *
	 * @throws \RuntimeException When the font files are missing.
	 */
	private static function register_fonts( $pdf, bool $with_italic ): void {
		$dir   = self::font_dir();
		$faces = array(
			''  => 'Regular',
			'B' => 'Bold',
		);
		if ( $with_italic ) {
			$faces['I'] = 'Italic';
		}
		foreach ( $faces as $style => $schnitt ) {
			// Falling back to a core font would produce a file that claims PDF/A-3 and is not one. `schrift()` fails
			// loudly instead (invoice_font_missing).
			$abdeckung = $pdf->schrift(
				self::FONT_FAMILY,
				$style,
				$dir . '/' . self::FONT_FAMILY . '-' . $schnitt . '.ttf',
				'Regular' === $schnitt ? self::FONT_FAMILY : self::FONT_FAMILY . '-' . $schnitt
			);
			if ( '' === $style ) {
				self::$abdeckung = $abdeckung;
			}
		}
	}

	/**
	 * Column headings of the positions table, repeated on every page.
	 *
	 * @param object $pdf FPDF instance.
	 */
	private static function table_header( $pdf ): void {
		$pdf->SetFont( self::FONT_FAMILY, 'B', 9 );
		$pdf->SetX( 20 );
		$pdf->Cell( 10, 6, self::t( 'Pos.' ), 'B', 0 );
		$pdf->Cell( 70, 6, self::t( 'Bezeichnung' ), 'B', 0 );
		$pdf->Cell( 18, 6, self::t( 'Menge' ), 'B', 0, 'R' );
		$pdf->Cell( 28, 6, self::t( 'Einzelpreis' ), 'B', 0, 'R' );
		$pdf->Cell( 16, 6, self::t( 'USt.' ), 'B', 0, 'R' );
		$pdf->Cell( 28, 6, self::t( 'Netto' ), 'B', 1, 'R' );
	}

	/**
	 * Top-right page marker. {nb} is FPDF's alias for the final page count,
	 * substituted when the document is written.
	 *
	 * @param object               $pdf  FPDF instance.
	 * @param array<string, mixed> $data Neutral invoice data.
	 */
	private static function page_marker( $pdf, array $data ): void {
		$pdf->SetXY( 120, 20 );
		$pdf->SetFont( self::FONT_FAMILY, '', 8 );
		$pdf->Cell(
			70,
			4,
			self::t( (string) $data['number'] . ' · Seite ' . (string) $pdf->PageNo() . ' von {nb}' ),
			0,
			1,
			'R'
		);
	}

	/**
	 * Break a label into lines that fit a column. FPDF's Cell does not wrap,
	 * so a long product name used to run straight across the neighbouring
	 * columns; cutting it off would drop information from a tax document.
	 *
	 * @param object $pdf   FPDF instance (knows the current font metrics).
	 * @param string $text  Label.
	 * @param float  $width Available width in mm.
	 * @return array<int, string> At least one line.
	 */
	private static function wrap( $pdf, string $text, float $width ): array {
		// Gebunden NACH dem Zusammenfassen: `\s` faengt unter /u auch das geschuetzte Leerzeichen. Zerlegt wird danach nur
		// am gewoehnlichen - „10 %“ in einem Produktnamen bleibt so in einer Zeile, wie im Fliesstext (`fliesstext()`).
		$text = Typografie::text( trim( preg_replace( '/\s+/u', ' ', $text ) ?? '' ) );
		if ( '' === $text ) {
			return array( '' );
		}
		$lines   = array();
		$current = '';
		foreach ( explode( ' ', $text ) as $word ) {
			$candidate = '' === $current ? $word : $current . ' ' . $word;
			if ( (float) $pdf->GetStringWidth( self::t( $candidate ) ) <= $width ) {
				$current = $candidate;
				continue;
			}
			if ( '' !== $current ) {
				$lines[] = $current;
			}
			// A single word longer than the column is broken by characters.
			while ( (float) $pdf->GetStringWidth( self::t( $word ) ) > $width ) {
				$cut = 1;
				while ( $cut < mb_strlen( $word ) && (float) $pdf->GetStringWidth( self::t( mb_substr( $word, 0, $cut + 1 ) ) ) <= $width ) {
					++$cut;
				}
				$lines[] = mb_substr( $word, 0, $cut );
				$word    = mb_substr( $word, $cut );
			}
			$current = $word;
		}
		if ( '' !== $current ) {
			$lines[] = $current;
		}
		return array() === $lines ? array( '' ) : $lines;
	}

	/**
	 * German decimal quantity without trailing zeros (1 / 2,5 / 1,255).
	 *
	 * Paket 4 (LGP-0229-005, LGP-1010-010): Hier versprach der Kommentar
	 * „2,5“, und gedruckt wurde „2,50“ - und 1,255 kg als „1,26“, waehrend
	 * der Zeilenbetrag zur wirklichen Menge gehoerte. Die Stellenzahl kommt
	 * aus derselben Regel wie im XML (`CiiBuilder::quantity_decimals()`).
	 *
	 * @param float $quantity Billed quantity.
	 */
	private static function quantity( float $quantity ): string {
		return number_format( $quantity, CiiBuilder::quantity_decimals( $quantity ), ',', '.' );
	}

	/**
	 * Der Bruttobetrag einer Position, wie die Kundin ihn bezahlt hat (Paket 4, LGP-0409-006) - oder null.
	 *
	 * Die Rechnung ist netto aufgebaut, und seit [675] stehen Einzelpreise mit bis zu sechs Stellen da: Wer im Shop
	 * 2 x 14,99 EUR bezahlt hat, las „Einzelpreis 12,595 EUR · Netto 25,19 EUR“ und fand seinen Preis in keiner Zeile.
	 * Jetzt steht er unter der Bezeichnung - der Zeilenbetrag, und bei einer ganzen Menge, die ihn glatt teilt, auch der
	 * Preis je Stueck. Die Pflichtangaben (§ 14 Abs. 4 Satz 1 Nr. 7, 8 UStG) bleiben netto.
	 *
	 * @param array<string, mixed> $position Eine Position des Datenmodells.
	 * @param string               $currency Waehrung.
	 */
	public static function brutto_zeile( array $position, string $currency ): ?string {
		if ( ! isset( $position['gross_cents'] ) ) {
			return null;
		}
		$brutto = (int) $position['gross_cents'];
		$menge  = (float) ( $position['quantity'] ?? 1 );
		$ganz   = \Saldofest\Extf\TextRules::round_half_away_from_zero( $menge );
		$zeile  = 'inkl. USt.: ' . self::money( $brutto, $currency );
		if ( $ganz > 1 && abs( $menge - $ganz ) < 0.0001 && 0 === $brutto % $ganz ) {
			$zeile .= ' (' . $ganz . ' × ' . self::money( intdiv( $brutto, $ganz ), $currency ) . ')';
		}
		return $zeile;
	}

	/**
	 * Die Menge mit dem Kurzzeichen ihrer Einheit: „2,5 m“ (Paket 4, LGP-1008-011). Bei C62 die Zahl allein, wie bisher -
	 * eine Rechnung ohne Einheit am Produkt sieht aus wie immer.
	 *
	 * @param array<string, mixed> $position Eine Position des Datenmodells.
	 */
	public static function menge_mit_einheit( array $position ): string {
		$zahl = self::quantity( (float) ( $position['quantity'] ?? 0 ) );
		$kurz = \Saldofest\Invoice\Mengeneinheit::kurz( (string) ( $position['unit'] ?? '' ) );
		return '' === $kurz ? $zahl : $zahl . ' ' . $kurz;
	}

	/**
	 * Der Briefkopf: Name und vollstaendige Anschrift des Haendlers (Paket 4, LGP-0229-018).
	 *
	 * Links oben, neben der Seitenmarke rechts; ein langer Name bricht um,
	 * statt gekuerzt zu werden - er ist hier Pflichtangabe.
	 *
	 * @param object               $pdf    FPDF instance.
	 * @param array<string, mixed> $seller Seller block of the document.
	 */
	private static function letterhead( $pdf, array $seller ): void {
		$pdf->SetXY( 20, 20 );
		$pdf->SetFont( self::FONT_FAMILY, 'B', 11 );
		foreach ( self::wrap( $pdf, (string) ( $seller['company'] ?? '' ), 95.0 ) as $zeile ) {
			$pdf->SetX( 20 );
			$pdf->Cell( 95, 5, self::t( $zeile ), 0, 1 );
		}
		$pdf->SetFont( self::FONT_FAMILY, '', 9 );
		$land = strtoupper( trim( (string) ( $seller['country'] ?? 'DE' ) ) );
		foreach ( array(
			trim( (string) ( $seller['street'] ?? '' ) ),
			trim( (string) ( $seller['postcode'] ?? '' ) . ' ' . (string) ( $seller['city'] ?? '' ) ),
			'DE' === $land ? '' : $land,
		) as $teil ) {
			if ( '' === $teil ) {
				continue;
			}
			foreach ( self::wrap( $pdf, $teil, 95.0 ) as $zeile ) {
				$pdf->SetX( 20 );
				$pdf->Cell( 95, 4.5, self::t( $zeile ), 0, 1 );
			}
		}
	}

	/**
	 * Das Logo des Haendlers oben rechts (Paket 4, LGP-0295-010): rechtsbuendig am Satzspiegel, unter der Seitenmarke,
	 * ueber dem Informationsblock - hoechstens 60 x 20 mm. Ohne Logo, oder wenn die Datei fehlt, bleibt das Blatt, wie es
	 * war: Ein fehlendes Bild haelt keine Rechnung an.
	 *
	 * @param object $pdf         FPDF instance.
	 * @param string $gespeichert Der Weg aus den Rechnungsdaten, oder ''.
	 */
	private static function logo( $pdf, string $gespeichert ): void {
		$weg = \Saldofest\Invoice\Logo::datei( $gespeichert );
		if ( null === $weg ) {
			return;
		}
		$groesse = getimagesize( $weg );
		if ( false === $groesse ) {
			return;
		}
		list( $breite, $hoehe ) = \Saldofest\Invoice\Logo::masse( (int) $groesse[0], (int) $groesse[1] );
		if ( $breite <= 0.0 ) {
			return;
		}
		$pdf->Image( $weg, 190.0 - $breite, 26.0, $breite, $hoehe, 'PNG' );
	}

	/**
	 * Die IBAN in Papierform: Vierergruppen (ISO 13616-1; Paket 4, LGP-0229-008).
	 *
	 * @param string $iban IBAN, wie gespeichert.
	 */
	public static function iban_paper( string $iban ): string {
		return trim( chunk_split( Identifiers::compact( $iban ), 4, ' ' ) );
	}

	/**
	 * Ob eine Zahlungsbedingung von einer Zahlung spricht, die ein Storno nicht hat (Paket 4, LGP-0427-010).
	 *
	 * @param string $text Zahlungsbedingung.
	 */
	private static function is_payment_sentence( string $text ): bool {
		return str_starts_with( $text, 'Zahlung erfolgte' ) || str_starts_with( $text, 'Zahlbar' );
	}

	/**
	 * Skonto-Angaben, wie ein Mensch sie liest (Paket 4, LGP-2225-001).
	 *
	 * Auf dem Blatt stand „#SKONTO#TAGE=14#PROZENT=2.00#“ - die
	 * Maschinenschreibweise der XRechnung, gedruckt fuer die Kundin. Das Blatt
	 * nennt sie als Satz; das XML behaelt die Schreibweise, die BR-DE-18
	 * verlangt (`XRechnungRules::skonto_text()`).
	 *
	 * @param string $terms Zahlungsbedingung.
	 */
	private static function skonto_readable( string $terms ): string {
		return trim(
			(string) preg_replace_callback(
				'/#SKONTO#TAGE=([0-9]+)#PROZENT=([0-9]+)\.([0-9]{2})(?:#BASISBETRAG=(-?)([0-9]+)\.([0-9]{2}))?#/',
				static function ( array $teil ): string {
					$satz = 'Bei Zahlung innerhalb von ' . (int) $teil[1] . ' Tagen ' . $teil[2] . ',' . $teil[3] . ' % Skonto';
					if ( isset( $teil[5] ) && '' !== $teil[5] ) {
						$satz .= ' auf ' . ( '-' === $teil[4] ? '-' : '' ) . Money::format_de( (int) $teil[5] * 100 + (int) $teil[6] ) . ' EUR';
					}
					return $satz . '.';
				},
				$terms
			)
		);
	}

	/**
	 * Der englische Schluessel des Blattes fuer einen Kaeufer im Ausland - oder null (Paket 4, LGP-0427-007).
	 *
	 * Eine Kundin in Frankreich bekam ein Blatt, auf dem sie „Rechnungsbetrag“, „Leistungsdatum“ und „zzgl. USt.“ raten
	 * musste. Uebersetzt wird nicht das Blatt - es traegt die Pflichtangaben einer deutschen Rechnung -, sondern ein
	 * Schluessel steht dabei: die Begriffe, die eine Rechnung lesbar machen, mit ihrer englischen Entsprechung.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 */
	public static function english_key( array $data ): ?string {
		$land = strtoupper( trim( (string) ( $data['buyer']['country'] ?? '' ) ) );
		if ( '' === $land || 'DE' === $land ) {
			return null;
		}
		$art = '381' === (string) ( $data['type_code'] ?? '380' ) ? 'Stornorechnung = Cancellation invoice' : 'Rechnung = Invoice';
		return $art . ' · Rechnungsnummer = Invoice number · Rechnungsdatum = Invoice date · Leistungsdatum = Date of supply'
			. ' · Menge = Quantity · Einzelpreis = Unit price · USt. = VAT · Netto = Net · Rechnungsbetrag = Invoice total'
			. ' · Zahlbetrag = Amount due';
	}

	/**
	 * Wie das Dokument heisst - auf dem Blatt UND im Dateititel (B-11a).
	 *
	 * Es gab zwei Stellen, die diese Frage beantworteten, und sie gaben auf
	 * einer Stornorechnung zwei verschiedene Antworten.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 */
	public static function document_title( array $data ): string {
		$art = '381' === (string) ( $data['type_code'] ?? '380' ) ? 'Stornorechnung' : 'Rechnung';
		return $art . ' ' . (string) ( $data['number'] ?? '' );
	}

	/**
	 * Das Anschriftfeld des Empfaengers, Zeile fuer Zeile (DIN 5008).
	 *
	 * Paket 4 (LGP-0427-004, LGP-0427-005): Bestellt eine Firma, steht die Person, die bestellt hat, in der Zeile unter
	 * ihr - ohne „z. Hd.“, wie DIN 5008 es heute schreibt. Im Ausland steht die Region (Bundesstaat, Provinz) vor dem
	 * Land; eine Anschrift in Kalifornien ohne „CA“ erreicht ihren Empfaenger nicht sicher.
	 *
	 * @param array<string, mixed> $buyer Kaeufer der neutralen Daten.
	 */
	public static function anschrift( array $buyer ): string {
		$zeilen = array( (string) ( $buyer['name'] ?? '' ) );
		$person = trim( (string) ( $buyer['contact_name'] ?? '' ) );
		if ( '' !== $person ) {
			$zeilen[] = $person;
		}
		$zeilen[] = (string) ( $buyer['street'] ?? '' );
		$zeilen[] = trim( (string) ( $buyer['postcode'] ?? '' ) . ' ' . (string) ( $buyer['city'] ?? '' ) );
		$land     = self::land_zeile( $buyer );
		if ( '' !== $land ) {
			$zeilen[] = $land;
		}
		return implode( "\n", $zeilen );
	}

	/**
	 * Die Zeile mit Region und Land - leer im Inland, wo beides auf keinen Brief gehoert (Paket 4, LGP-0427-004).
	 *
	 * @param array<string, mixed> $party Kaeufer oder Lieferanschrift der neutralen Daten.
	 */
	private static function land_zeile( array $party ): string {
		$land = strtoupper( trim( (string) ( $party['country'] ?? 'DE' ) ) );
		if ( 'DE' === $land ) {
			return '';
		}
		$region = trim( (string) ( $party['state'] ?? '' ) );
		return '' === $region ? $land : $region . ', ' . $land;
	}

	/**
	 * Die Lieferanschrift als eine Zeile - oder null, wenn sie nichts Neues
	 * sagt (Befund B-11d).
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 */
	public static function differing_ship_to( array $data ): ?string {
		$ship = $data['ship_to'] ?? null;
		if ( ! is_array( $ship ) ) {
			return null;
		}
		$buyer     = (array) ( $data['buyer'] ?? array() );
		$zeile     = static function ( array $party ): string {
			return trim(
				implode(
					', ',
					array_filter(
						array(
							trim( (string) ( $party['name'] ?? '' ) ),
							trim( (string) ( $party['street'] ?? '' ) ),
							trim( trim( (string) ( $party['postcode'] ?? '' ) . ' ' . (string) ( $party['city'] ?? '' ) ) ),
							self::land_zeile( $party ),
						),
						static fn( string $teil ): bool => '' !== $teil
					)
				)
			);
		};
		$geliefert = $zeile( $ship );
		if ( '' === $geliefert || $geliefert === $zeile( $buyer ) ) {
			return null;
		}
		return $geliefert;
	}

	/**
	 * Der Metablock rechts oben: Beschriftung und Wert, Zeile fuer Zeile (Befund P-9-005).
	 *
	 * Rein und oeffentlich, damit die Regel in einer Probe konstruierbar ist:
	 * Der Block entsteht sonst mitten in einem 200-Zeilen-Zeichenlauf, und was
	 * dort entsteht, kann nur ein gerendertes Blatt bezeugen.
	 *
	 * DIE USt-IdNr. DES EMPFAENGERS FEHLTE AUF DEM BLATT. `OrderInvoiceData`
	 * erhebt sie, `CiiBuilder` schreibt sie als BT-48 in die XML - aber
	 * `$buyer['vat_id']` kam im Renderer nicht vor. Bei `K` (§ 14a Abs. 3 UStG)
	 * und `AE` (§ 14a Abs. 1 UStG) ist sie Pflichtangabe der Rechnung. Gedruckt
	 * wird sie, sobald sie da ist.
	 *
	 * Paket 4 (LGP-0295-004): Hier stand, bei einem ZUGFeRD-Beleg gebe im
	 * Zweifel das Blatt den Ausschlag. Es ist umgekehrt: Die
	 * E-Rechnung ist die XML (§ 14 Abs. 1 Satz 3 UStG; ZUGFeRD erklaert sie zum
	 * fuehrenden Teil); das Blatt traegt dieselben Angaben, damit ein Mensch
	 * sie lesen kann. Die Nummer gehoert trotzdem darauf - eine Rechnung, deren
	 * lesbare Form eine Pflichtangabe verschweigt, verwirrt jeden, der sie
	 * ausdruckt.
	 *
	 * Mehrzeilige Werte trennt ein Zeilenumbruch; das Blatt setzt jede Zeile
	 * einzeln (LGP-0295-005).
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{0: string, 1: string}> Beschriftung und Wert.
	 */
	public static function meta_rows( array $data ): array {
		$seller = (array) ( $data['seller'] ?? array() );
		$buyer  = (array) ( $data['buyer'] ?? array() );
		$meta   = array(
			array( 'Rechnungsnummer', (string) $data['number'] ),
			array( 'Rechnungsdatum', Format::date_de( (string) $data['issue_date'] ) ),
		);
		// BEFUND B-11c: Diese Zeile stand UNBEDINGT da, waehrend die beiden
		// optionalen darunter auf Inhalt pruefen. Bei einer echten Bestellung
		// ist sie immer gefuellt - aber die Musterrechnung des Assistenten
		// geht denselben Weg, und dort stand „Bestellnummer" ueber nichts.
		if ( '' !== trim( (string) ( $data['order_number'] ?? '' ) ) ) {
			$meta[] = array( 'Bestellnummer', (string) $data['order_number'] );
		}
		$meta[] = array( 'Leistungsdatum', Format::date_de( (string) ( $data['delivery_date'] ?? $data['issue_date'] ) ) );
		if ( isset( $data['buyer_reference'] ) && '' !== $data['buyer_reference'] ) {
			$meta[] = array( 'Käuferreferenz', (string) $data['buyer_reference'] );
		}
		if ( '' !== trim( (string) ( $seller['vat_id'] ?? '' ) ) ) {
			$meta[] = array( 'USt-IdNr.', (string) $seller['vat_id'] );
		} elseif ( '' !== trim( (string) ( $seller['tax_number'] ?? '' ) ) ) {
			$meta[] = array( 'Steuernummer', (string) $seller['tax_number'] );
		}
		if ( '' !== trim( (string) ( $buyer['vat_id'] ?? '' ) ) ) {
			$meta[] = array( 'USt-IdNr. Kunde', (string) $buyer['vat_id'] );
		}

		/*
		 * BEFUND B-07: DIE SEITE TRUG KEINEN WEG, EINE FRAGE ZU STELLEN.
		 *
		 * Das Plugin erhebt Ansprechpartner, E-Mail und Telefon (Eingabefelder
		 * in den Einstellungen und im Assistenten), reicht sie durch und
		 * schreibt sie als BT-43 und BG-6 in die XML. Auf der Sichtseite kamen
		 * `seller['email']`, `seller['phone']` und `seller['contact_name']`
		 * **kein einziges Mal** vor.
		 *
		 * Was das den Endkunden kostet: Er hat eine Frage zur Rechnung und
		 * findet auf dem Blatt keinen Weg, sie zu stellen. Er sucht den Shop,
		 * findet das Impressum, schreibt an `info@` - oder gibt auf und macht
		 * eine Ruecklastschrift. Genau die Angabe, die diesen Anruf erspart,
		 * war erhoben, geprueft und weggeworfen.
		 *
		 * Hier statt in einem eigenen Block oben rechts: Der Metablock hat die
		 * Spalte schon, wandert mit seinem Inhalt und kostet kein Layoutrisiko.
		 * Und jede Zeile steht nur, wenn sie gefuellt ist - eine leere Zeile
		 * „Rueckfragen" waere schlimmer als keine.
		 */
		$contact = trim( (string) ( $seller['contact_name'] ?? '' ) );
		if ( '' !== $contact ) {
			$meta[] = array( 'Ansprechpartner', $contact );
		}
		$reach = array();
		foreach ( array( 'email', 'phone' ) as $sf_key ) {
			$value = trim( (string) ( $seller[ $sf_key ] ?? '' ) );
			if ( '' !== $value ) {
				$reach[] = $value;
			}
		}
		if ( array() !== $reach ) {
			$meta[] = array( 'Rückfragen', implode( "\n", $reach ) );
		}
		return $meta;
	}

	/**
	 * Wo der Summenblock steht und wie breit seine beiden Spalten sind.
	 *
	 * BEFUND B-09: Die Betragsspalte war 28 mm breit, FPDFs `cMargin` nimmt
	 * davon 1 mm je Seite - rechtsbuendig blieben 26 mm. Gemessen in der
	 * eingebetteten Schrift bei 10 pt fett misst `1.000.000,00 EUR` **29,02
	 * mm**: Bei einem B2B-Grosshaendler stehen Steuersatz und Summe
	 * ineinander. Selten - aber wenn, dann bei dem Kunden, bei dem es am
	 * meisten weh tut.
	 *
	 * Der Block wandert deshalb nach LINKS statt die Beschriftungsspalte zu
	 * verschmaelern: Die Steuerzeile traegt dort `zzgl. 19,00 % USt. auf
	 * 1.000.000,00 EUR`, und die ist bei einem solchen Beleg selbst lang.
	 * Die rechte Kante bleibt bei 190 mm, dem Satzspiegel des ganzen Blattes.
	 */
	public const TOTALS_X_MM = 90.0;

	/** Die Beschriftungsspalte des Summenblocks. @see self::TOTALS_X_MM */
	public const TOTALS_LABEL_MM = 66.0;

	/** Die Betragsspalte des Summenblocks. @see self::TOTALS_X_MM */
	public const TOTALS_AMOUNT_MM = 34.0;

	/**
	 * Die Zeilen des Summenblocks - als reine Regel (Befund B-08).
	 *
	 * WARUM SIE HIER STEHT UND NICHT IM ZEICHENLAUF. Der Block entstand
	 * mitten in einem zweihundert Zeilen langen `render()`; was dort entsteht,
	 * kann nur ein gerendertes Blatt bezeugen. Als reine Funktion ist jede
	 * Lage in einer Probe konstruierbar - und genau eine Lage war es, die
	 * niemand sehen konnte.
	 *
	 * BEFUND B-08: DER BEZAHLTE BETRAG STAND NIE AUF DEM BLATT. Der Renderer
	 * kannte einen Block „abzueglich Anzahlung / Zahlbetrag", der an
	 * `prepaid_cents` hing - einem Schluessel, den **niemand setzt** (gesucht
	 * ueber `src/`, `tests/`, `fixtures/`: nur drei Leser, kein Schreiber).
	 * Der Block lief also nie. Gedruckt wurde als „Rechnungsbetrag"
	 * ausschliesslich `gross_cents`, die aus den Positionen abgeleitete Summe
	 * (BR-CO-15). Der Betrag, den der Shop dem Kunden wirklich abgebucht hat,
	 * liegt daneben als `payable_cents` (BR-CO-16) und wurde nie gedruckt.
	 *
	 * Weichen die beiden um einen Cent ab - und genau dafuer gibt es BT-114,
	 * `rounding_cents` -, dann zahlt der Endkunde 118,99 EUR und haelt eine
	 * Rechnung ueber 119,00 EUR in der Hand; die Kanzlei bekommt einen
	 * Zahlungseingang, der nicht auf die Rechnung passt, und bucht die
	 * Differenz von Hand. Der Kommentar in `OrderInvoiceData` hielt dazu fest,
	 * *„eine Kundenrechnung hat keinen Ort, an dem sie eine Korrektur
	 * offenlegen koennte"*. Den Ort gab es: dreissig Zeilen weiter, unbenutzt.
	 *
	 * Paket 4 (LGP-0427-010): Auf einer Stornorechnung heisst die Summe
	 * „Stornobetrag“ - „Rechnungsbetrag“ las sich wie eine zweite Forderung.
	 *
	 * @param array<string, mixed>     $totals    Totals block of the document.
	 * @param array<int, array<mixed>> $taxes     Tax breakdown.
	 * @param string                   $currency  ISO currency code.
	 * @param string                   $type_code Rechnungsart, '380' oder '381'.
	 * @return array<int, array{label: string, value: string, strong: bool, rule: bool}>
	 */
	public static function totals_rows( array $totals, array $taxes, string $currency, string $type_code = '380' ): array {
		$rows = array(
			array(
				'label'  => 'Summe Netto',
				'value'  => self::money( (int) ( $totals['net_cents'] ?? 0 ), $currency ),
				'strong' => false,
				'rule'   => true,
			),
		);
		foreach ( $taxes as $tax ) {
			$rows[] = array(
				'label'  => self::tax_label( (array) $tax, $currency ),
				'value'  => self::money( (int) ( $tax['tax_cents'] ?? 0 ), $currency ),
				'strong' => false,
				'rule'   => false,
			);
		}
		$gross  = (int) ( $totals['gross_cents'] ?? 0 );
		$rows[] = array(
			'label'  => '381' === $type_code ? 'Stornobetrag' : 'Rechnungsbetrag',
			'value'  => self::money( $gross, $currency ),
			'strong' => true,
			'rule'   => true,
		);

		$prepaid = (int) ( $totals['prepaid_cents'] ?? 0 );
		if ( 0 !== $prepaid ) {
			$rows[] = array(
				// Paket 4 (Durchsicht, [836]): Eine voll bezahlte Bestellung traegt ihren ganzen Betrag hier (BR-CO-16,
				// Zahlbetrag 0) - „Anzahlung“ las sich dann, als sei nur ein Teil gezahlt.
				// Was eine Geschenkkarte bezahlt hat, ist keine Anzahlung.
				'label'  => $prepaid >= $gross ? 'bereits bezahlt' : ( (int) ( $totals['karte_cents'] ?? 0 ) === $prepaid ? 'mit Geschenkkarte bezahlt' : 'abzüglich Anzahlung' ),
				'value'  => '-' . self::money( $prepaid, $currency ),
				'strong' => false,
				'rule'   => false,
			);
		}
		$rounding = (int) ( $totals['rounding_cents'] ?? 0 );
		if ( 0 !== $rounding ) {
			$rows[] = array(
				'label'  => 'Rundung',
				'value'  => ( $rounding > 0 ? '+' : '-' ) . self::money( abs( $rounding ), $currency ),
				'strong' => false,
				'rule'   => false,
			);
		}
		$payable = (int) ( $totals['payable_cents'] ?? $gross );
		if ( 0 !== $prepaid || 0 !== $rounding ) {
			$rows[] = array(
				'label'  => 'Zahlbetrag',
				'value'  => self::money( $payable, $currency ),
				'strong' => true,
				'rule'   => true,
			);
		}
		return $rows;
	}

	/**
	 * Die Beschriftung der Steuerzeile im Summenblock (Befund P-9-004).
	 *
	 * HIER STAND: `'S' !== $category ? 'Steuerbefreit' : …`. Fuenf von sechs
	 * Kategorien bekamen damit dasselbe Wort, und bei dreien ist es **sachlich
	 * falsch**:
	 *
	 *   - `E` — Kleinunternehmer nach § 19 UStG. Seit dem 01.01.2025 ist der
	 *     Umsatz **steuerfrei** (§ 19 Abs. 1 Satz 1 UStG n. F.), und die
	 *     Rechnung nennt die Steuerbefreiung (§ 34a Nr. 5 UStDV) - im Hinweis
	 *     darunter, nicht in der Summenzeile. (Paket 4, LGP-1010-010: Hier
	 *     stand „wird nicht erhoben … eine Befreiung ist etwas anderes“ - die
	 *     Fassung vor dem Jahressteuergesetz 2024.)
	 *   - `AE` — Reverse Charge. Die Steuer **entsteht**, sie schuldet nur der
	 *     Leistungsempfaenger. Wer „Steuerbefreit" liest und deshalb nichts
	 *     anmeldet, hat einen Schaden - und der Vorwurf trifft den Aussteller.
	 *   - `Z` — Nullsteuersatz (§ 12 Abs. 3 UStG, Photovoltaik). Ausdruecklich
	 *     **keine** Befreiung; der Quelltext von `OrderInvoiceData::category()`
	 *     sagt das selbst, die Sichtseite erfuhr es nie.
	 *
	 * Und das Blatt widersprach sich: Bei `E` und `AE` steht der richtige Satz
	 * zwei Zeilen tiefer als Notiz. Bei `Z` steht gar keine - BR-Z-10 verbietet
	 * einen Befreiungsgrund, weil es keinen gibt -, sodass dort
	 * „Steuerbefreit" **ohne jeden Rechtsgrund** stand, waehrend § 14 Abs. 4
	 * Nr. 8 UStG genau den verlangt, sobald man eine Befreiung behauptet.
	 *
	 * KURZ, WEIL DIE SPALTE 58 mm BREIT IST. Der Rechtsgrund gehoert nicht in
	 * die Summenzeile - „ohne USt. — Steuerschuldnerschaft des
	 * Leistungsempfaengers" misst bei 9 pt rund 88 mm und liefe quer ueber die
	 * Betragsspalte. Er steht, wo er hingehoert: in der Notiz darunter.
	 * `E` und `AE` lesen sich in der Summenzeile gleich und werden durch diese
	 * Notiz unterschieden; auf einem Blatt koennen sie nicht zusammen
	 * vorkommen, weil `E` eine Eigenschaft des Shops ist und nicht der Zeile.
	 *
	 * @param array<string, mixed> $tax      One entry of the document's tax breakdown.
	 * @param string               $currency ISO currency code of the document.
	 */
	public static function tax_label( array $tax, string $currency ): string {
		$category = (string) ( $tax['category'] ?? '' );
		$basis    = self::money( (int) ( $tax['basis_cents'] ?? 0 ), $currency );
		if ( 'S' === $category ) {
			return 'zzgl. ' . self::rate( (float) ( $tax['rate'] ?? 0.0 ) ) . ' USt. auf ' . $basis;
		}
		if ( 'Z' === $category ) {
			return '0 % USt. auf ' . $basis;
		}
		if ( 'K' === $category || 'G' === $category ) {
			return 'steuerfrei auf ' . $basis;
		}
		// `E`, `AE` - und jede Kategorie, die eine kuenftige Fassung der Norm
		// bringt. „Ohne Umsatzsteuer" ist die einzige Aussage, die fuer jede
		// Nicht-S-Zeile dieses Datenmodells wahr ist: Ihr Steuerbetrag ist
		// null. Eine Behauptung ueber den GRUND waere geraten.
		return 'ohne USt. auf ' . $basis;
	}

	/**
	 * Der Wert der Spalte „USt.“ einer Position oder eines Abschlags - aus derselben Regel wie `tax_label()`
	 * (Paket 4, LGP-0229-007).
	 *
	 * Hier stand fuer jede Nicht-S-Kategorie „0 %“. Bei der Steuerschuld des Empfaengers (AE) ist das falsch - die
	 * Steuer entsteht, der Empfaenger schuldet sie -, und neben der Summenzeile „ohne USt.“ widersprach sich das Blatt.
	 * Jetzt sagt die Spalte dasselbe Wort wie die Summenzeile: Satz, „0 %“, „frei“ oder „ohne“.
	 *
	 * @param float  $rate     Percentage.
	 * @param string $category VAT category letter.
	 */
	public static function rate_cell( float $rate, string $category ): string {
		if ( 'S' === $category ) {
			return self::rate( $rate );
		}
		if ( 'Z' === $category ) {
			return '0 %';
		}
		if ( 'K' === $category || 'G' === $category ) {
			return 'frei';
		}
		return 'ohne';
	}

	/**
	 * Einen Text auf eine Breite kuerzen, mit Auslassungszeichen (P-9-010).
	 *
	 * Rueckgabe ist der Text selbst, solange er passt - eine Zeile, die passt,
	 * wird nicht angefasst.
	 *
	 * @param object $pdf   Das laufende FPDF mit gesetzter Schrift.
	 * @param string $text  Der Text (UTF-8).
	 * @param float  $width Die verfuegbare Breite in Millimetern.
	 */
	private static function ellipsize( $pdf, string $text, float $width ): string {
		if ( (float) $pdf->GetStringWidth( self::t( $text ) ) <= $width ) {
			return $text;
		}
		$cut = mb_strlen( $text );
		while ( $cut > 0 && (float) $pdf->GetStringWidth( self::t( mb_substr( $text, 0, $cut ) . '…' ) ) > $width ) {
			--$cut;
		}
		// Paket 4 (LGP-0229-006): `rtrim()` liest seine Maske Byte fuer Byte. „·“ sind zwei Bytes (C2 B7), und die
		// Maske schnitt so auch das letzte Byte eines anderen Zeichens ab - aus „ķ“ (C4 B7) wurde ein halbes Zeichen.
		return (string) preg_replace( '/[\s·\-]+$/u', '', mb_substr( $text, 0, $cut ) ) . '…';
	}

	/**
	 * Wie breit ein Text auf dem Blatt wirklich ist, in Millimetern.
	 *
	 * Ein Lineal fuer die Proben (Befund P-9-004). Ohne es ist jede Aussage
	 * ueber eine Spaltenbreite eine Schaetzung, und dieses Blatt hat Spalten,
	 * die nebeneinander liegen: Was zu breit ist, laeuft in die naechste.
	 * Gemessen wird mit **derselben** Schrift, die auch druckt.
	 *
	 * @param string $text  Der zu messende Text (UTF-8).
	 * @param string $style '' oder 'B'.
	 * @param float  $size  Schriftgroesse in Punkt.
	 *
	 * @throws \RuntimeException When the bundled FPDF library is missing.
	 */
	public static function string_width( string $text, string $style = '', float $size = 9.0 ): float {
		self::fpdf_base();
		$pdf = new InvoicePdf( 'P', 'mm', 'A4' );
		self::register_fonts( $pdf, 'I' === $style );
		$pdf->AddPage();
		$pdf->SetFont( self::FONT_FAMILY, $style, $size );
		return (float) $pdf->GetStringWidth( self::t( $text ) );
	}

	/**
	 * Welche FPDF-Klasse `InvoicePdf` beerbt - entschieden zur Laufzeit.
	 *
	 * Ausgeliefert wird das praefixierte FPDF aus `vendor-prefixed`
	 * (Abhaengigkeit der ZUGFeRD-Bibliothek). Ein `extends` steht beim
	 * Uebersetzen fest, der Name der Klasse erst, wenn der Fremdcode geladen
	 * ist. Der Alias schliesst die Luecke, und er wird gesetzt, BEVOR
	 * `InvoicePdf` das erste Mal genannt wird: Dann laedt der Autoloader die
	 * Datei, und `FpdfBase` gibt es bereits.
	 *
	 * LGP-5051-003 (10.10.2026): Hier stand bis heute ein eigener Rueckfall
	 * auf ein globales `\FPDF` - im Shop eines Haendlers die Bibliothek eines
	 * fremden Plugins. Welche FPDF gilt, entscheidet jetzt nur noch
	 * `Vendor::fpdf()`, fuer die Rechnung wie fuer das Begleitblatt. Seit Paket 4 (LGP-5152-013) zeichnet die Rechnung
	 * mit tFPDF (`Vendor::tfpdf()`), das Begleitblatt weiter mit FPDF.
	 *
	 * @throws \RuntimeException When the bundled FPDF library is missing.
	 */
	public static function fpdf_base(): void {
		if ( class_exists( __NAMESPACE__ . '\\FpdfBase', false ) ) {
			return;
		}
		class_alias( \Saldofest\Vendor::tfpdf(), __NAMESPACE__ . '\\FpdfBase' );
	}

	/**
	 * Der Preis EINER Einheit, wie ein Mensch ihn liest (Befund P-9-002).
	 *
	 * HIER STAND `money( $position['unit_price_cents'] )`, und das war bei
	 * jeder Menge ueber 1 sehr oft der **ganze Zeilenbetrag**.
	 *
	 * Warum: `OrderInvoiceData::position()` benutzt den EN-16931-Bau „Preis je
	 * N Einheiten" (BT-149/BT-150), wenn der Zeilennetto nicht glatt durch die
	 * Menge teilbar ist. Dann steht in `unit_price_cents` der Zeilenbetrag und
	 * in `unit_price_basis_qty` die Menge, auf die er sich bezieht. Die XML
	 * nimmt beide Werte; das Blatt nahm nur den ersten - und schrieb ihn unter
	 * die Ueberschrift „Einzelpreis".
	 *
	 * Gerechnet am deutschen Normalfall (Preise inklusive Steuer): Artikel
	 * 14,99 EUR, Menge 2, 19 % - Woo rechnet den Zeilennetto zu 25,19 EUR, und
	 * 2519 ist ungerade. Auf der Rechnung stand dann „Menge 2 · Einzelpreis
	 * 25,19 EUR · Netto 25,19 EUR". Das Blatt geht unter dem Namen des
	 * Haendlers an dessen Kunden.
	 *
	 * WIE VIELE NACHKOMMASTELLEN, und warum nicht einfach vier: Gedruckt wird
	 * mit so vielen Stellen, dass **Einzelpreis mal Menge wieder den
	 * gedruckten Zeilenbetrag ergibt** - mindestens zwei, hoechstens sechs.
	 * Damit bleibt das Blatt in sich stimmig, und der Kunde, der nachrechnet,
	 * kommt auf dieselbe Zahl. Eine feste Stellenzahl koennte das nicht
	 * zusichern: Bei Menge 3 und 25,19 EUR braucht es vier Stellen, bei
	 * Menge 2 genuegen drei, bei einer teilbaren Zeile zwei.
	 *
	 * Die XML bleibt unveraendert. Preis je N Einheiten und Preis je einer
	 * Einheit sind derselbe Wert in zwei Schreibweisen, und die Zahl, die
	 * beide Seiten wirklich tragen muessen - der Zeilenbetrag - steht
	 * daneben.
	 *
	 * @param array<string, mixed> $position One position of the neutral data.
	 * @param string               $currency ISO currency code of the document.
	 */
	public static function unit_price_label( array $position, string $currency ): string {
		$basis = (float) ( $position['unit_price_basis_qty'] ?? 1.0 );
		$cents = (int) $position['unit_price_cents'];
		if ( $basis <= 0.0 || abs( $basis - 1.0 ) < 0.0001 ) {
			return self::money( $cents, $currency );
		}
		$je  = $cents / 100 / $basis;
		$qty = (float) ( $position['quantity'] ?? $basis );
		$net = (int) ( $position['net_cents'] ?? $cents );

		/*
		 * Geprueft wird die Zahl, die WIRKLICH GEDRUCKT WIRD - nicht eine
		 * gerundete Naeherung davon. `number_format()` ist der Schreiber
		 * dieser Zeile, also fragt die Schleife ihn; ein eigenes `round()`
		 * waere eine zweite Meinung ueber denselben Wert. Der Waechter
		 * `TextRulesTest::test_no_writer_reaches_for_its_own_rounding_on_a_written_value`
		 * verlangt genau das, und er hat recht.
		 */
		for ( $stellen = 2; $stellen < self::UNIT_PRICE_MAX_DECIMALS; $stellen++ ) {
			$gedruckt = (float) number_format( $je, $stellen, '.', '' );
			if ( abs( $gedruckt * $qty * 100 - $net ) < 0.5 ) {
				break;
			}
		}
		return number_format( $je, $stellen, ',', '.' ) . ' ' . $currency;
	}

	/**
	 * German amount from integer cents, in the document's own currency. The
	 * code used to print "EUR" whatever the XML said (Befund D-8).
	 *
	 * @param int    $cents    Amount in cents.
	 * @param string $currency ISO currency code of the document.
	 */
	private static function money( int $cents, string $currency ): string {
		/*
		 * BEFUND P-10-007: EINE REGEL, EIN ORT.
		 *
		 * Hier stand `number_format( $cents / 100, 2, ',', '.' )` - Zeichen
		 * fuer Zeichen dieselbe Regel wie in `Money::format_de()`, deren
		 * Docblock sie seit jeher als „Cents to a German-formatted amount for
		 * UI output" beschreibt. Zwei Orte fuer einen Betrag laufen
		 * auseinander, ohne dass es jemand merkt: Waere das Trennzeichen
		 * einmal zu entscheiden, folgte das Blatt dem Bildschirm nicht.
		 *
		 * Dieselbe Naht, die P-9-017 beim Dateinamen und P-5-003 beim Wort
		 * gefunden hat - hier bei der Zahl.
		 */
		return Money::format_de( $cents ) . ' ' . $currency;
	}

	/**
	 * Rate label of a standard-rated line: "19 %", "5,5 %".
	 *
	 * @param float $rate Percentage.
	 */
	private static function rate( float $rate ): string {
		$formatted = number_format( $rate, 2, ',', '' );
		if ( str_ends_with( $formatted, ',00' ) ) {
			$formatted = substr( $formatted, 0, -3 );
		}
		return $formatted . ' %';
	}

	/**
	 * Whether a note with this text is already in the notes list.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @param string               $text Candidate text.
	 */
	private static function note_present( array $data, string $text ): bool {
		foreach ( (array) ( $data['notes'] ?? array() ) as $note ) {
			if ( str_contains( (string) $note, $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Fliesstext, wie die Seite ihn setzt: gebunden (`Typografie`), dann wie `t()`. `MultiCell()` bricht nur am
	 * gewoehnlichen Leerzeichen; „§ 19 UStG“ oder ein Betrag in einer Notiz („Mit Geschenkkarte bezahlt: 50,00 €.“)
	 * bleibt so auf einer Zeile. Die Notizen selbst behalten das gewoehnliche Leerzeichen - die XML fuehrt sie Zeichen
	 * fuer Zeichen als Freitext (BT-22). Eine einzeilige `Cell()` bricht nie um und nimmt `t()`.
	 *
	 * @param string $utf8 UTF-8 input text.
	 */
	private static function fliesstext( string $utf8 ): string {
		return self::t( Typografie::text( $utf8 ) );
	}

	/**
	 * Text, wie die Rechnungsschrift ihn setzen kann (UTF-8).
	 *
	 * Befund A5-17: Was die Seite nicht tragen kann, wird zum Fragezeichen UND gemerkt - der Hinweis zur Rechnung nennt
	 * es (`CharacterNotice`). Bis Paket 4 war das alles ausserhalb von CP1252; seit LGP-5152-013 ist es nur noch, was die
	 * eingebettete Schrift nicht kennt (etwa chinesische Schriftzeichen oder Emoji).
	 *
	 * LGP-0326-002: Steuerzeichen - Tabulator, Wagenruecklauf, alles unter U+0020 ausser dem Zeilenumbruch, und die
	 * C1-Gruppe - werden Leerzeichen. Die Schrift hat fuer sie keine Glyphe; die Seite zeigte auf `.notdef`, was PDF/A
	 * verbietet. Der Zeilenumbruch bleibt: `MultiCell()` bricht an ihm und zeichnet ihn nie.
	 *
	 * @param string $utf8 UTF-8 input.
	 */
	private static function t( string $utf8 ): string {
		if ( 1 !== preg_match( '//u', $utf8 ) ) {
			$utf8 = (string) mb_convert_encoding( $utf8, 'UTF-8', 'UTF-8' );
		}
		$utf8 = str_replace( array( "\r\n", "\r" ), "\n", $utf8 );
		$utf8 = (string) preg_replace( '/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}]/u', ' ', $utf8 );
		if ( class_exists( '\Normalizer' ) ) {
			$normal = \Normalizer::normalize( $utf8, \Normalizer::FORM_C );
			$utf8   = is_string( $normal ) ? $normal : $utf8;
		}
		$zeichen = preg_split( '//u', $utf8, -1, PREG_SPLIT_NO_EMPTY );
		$aus     = '';
		foreach ( false === $zeichen ? array() : $zeichen as $eines ) {
			$punkt = mb_ord( $eines, 'UTF-8' );
			if ( "\n" === $eines || ( false !== $punkt && isset( self::$abdeckung[ $punkt ] ) ) ) {
				$aus .= $eines;
				continue;
			}
			if ( ! in_array( $eines, self::$unmappable, true ) ) {
				self::$unmappable[] = $eines;
			}
			$aus .= '?';
		}
		return $aus;
	}
}
