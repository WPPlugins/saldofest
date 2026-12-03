<?php
/**
 * Das Blatt, das seinen Kopf selbst traegt (Befund P-9-006).
 *
 * WARUM ES DIESE KLASSE GIBT. Der Seitenkopf - `RE-2026-00001 · Seite 1 von 3`
 * - wurde bis zum 21.09.2026 von Hand gesetzt: einmal nach dem ersten
 * `AddPage()` und einmal in jedem der beiden Umbrueche der Positionsschleife.
 * Drei Stellen, an denen jemand daran gedacht hat.
 *
 * FPDF legt Seiten aber auch **selbst** an: Jedes `Cell()` und jedes
 * `MultiCell()` bricht um, sobald die Zeile nicht mehr auf die Seite passt.
 * `PdfRenderer` leitet FPDF nicht ab, `Header()` der Bibliothek ist leer -
 * **jede so entstandene Seite blieb ohne Rechnungsnummer und ohne Seitenzahl.**
 *
 * Drei Wege fuehrten dorthin, und keiner ist selten:
 *
 *   1. Ein Fusstext ab zwei Zeilen - bei einer GmbH mit vollstaendiger
 *      Pflichtangabenzeile nach § 35a GmbHG der Normalfall (Befund P-9-007).
 *   2. Notizen, Zahlungsbedingung und Bankverbindung nach den Summen: alles
 *      `MultiCell` ohne eigene Umbruchpruefung.
 *   3. Der Summenblock selbst. Der Kommentar an `PAGE_BREAK_AT` behauptete,
 *      40 mm Reserve hielten ihn zusammen; nachgerechnet stimmt das nicht.
 *
 * Was ein loses Blatt kostet: Die **Betriebspruefung** findet im Archiv ein
 * Blatt „Rechnungsbetrag 1.190,00 EUR" ohne Rechnungsnummer. Der **Endkunde**
 * druckt und verliert Seite 1. Die **Kanzlei** kann ein Blatt keiner Buchung
 * zuordnen.
 *
 * DIE HEILUNG STEHT DESHALB IM MECHANISMUS, NICHT IN EINER LISTE VON ORTEN.
 * FPDF ruft `Header()` bei **jedem** `AddPage()` - auch bei denen, die es
 * selbst ausloest. Wer den Kopf dorthin legt, muss nicht mehr an die Orte
 * denken. Genau das ist die Regel aus CLAUDE.md §10: Ein Waechter, der die
 * Heilung nur nennt, ist eine Notiz.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

defined( 'ABSPATH' ) || exit;

/*
 * Der Alias muss stehen, BEVOR `extends FpdfBase` gelesen wird - und er steht
 * hier, nicht beim Aufrufer: Sonst waere diese Datei nur ladbar, wenn vorher
 * jemand anderes daran gedacht hat, und genau diese Bauart hat Befund P-9-006
 * ueberhaupt erst erzeugt. Der Waechter `StaticCallsResolveTest`, der jede
 * Klasse des Baums laedt, hat es sofort gefunden.
 */
PdfRenderer::fpdf_base();

/**
 * FPDF mit einem Kopf, der auf jeder Seite steht.
 *
 * Die Basisklasse ist `FpdfBase` - ein Alias, den `PdfRenderer::fpdf_base()`
 * setzt, bevor diese Datei geladen wird. Der Grund: Ausgeliefert wird das
 * praefixierte FPDF aus `vendor-prefixed`, im Entwicklungsbaum gibt es
 * daneben das unpraefixierte. Welche der beiden Klassen da ist, entscheidet
 * sich zur Laufzeit; ein `extends` entscheidet sich beim Uebersetzen.
 */
final class InvoicePdf extends FpdfBase {

	/**
	 * Was auf jede Seite gehoert, als Aufruf.
	 *
	 * Eine Eigenschaft statt eines Konstruktorarguments, weil FPDFs
	 * Konstruktor eine feste Gestalt hat und die Daten erst danach feststehen.
	 *
	 * @var callable|null
	 */
	public $sf_header = null;

	/**
	 * FPDF ruft diesen Namen - auch bei den Seiten, die es selbst anlegt.
	 *
	 * Der Name ist nicht unserer: `FPDF::AddPage()` ruft woertlich `Header()`.
	 * Deshalb steht hier eine Ausnahme von der Namensregel - und sie steht auf
	 * der Zeile, zu der sie gehoert, statt zwischen Docblock und Funktion, wo
	 * sie den Docblock von seiner Funktion trennen wuerde.
	 *
	 * @return void
	 */
	public function Header() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FPDF ruft genau diesen Namen auf.
		if ( null === $this->sf_header ) {
			return;
		}
		( $this->sf_header )( $this );
	}

	/**
	 * Eine TrueType-Schrift fuer Unicode anmelden - ohne Zwischendateien (Paket 4, LGP-5152-013).
	 *
	 * `tFPDF::AddFont()` liest die Schrift aus `<Schriftpfad>/unifont/` und legt dort Zwischenstaende ab
	 * (`.mtx.php`, `.cw.dat`, `.cw127.php`), sobald es darf - in einem Shop also ins Plugin-Verzeichnis, und mit einem
	 * festen Dateipfad darin, der nach einem Umzug ins Leere zeigt. Diese Methode macht dasselbe Woerterbuch, das
	 * `AddFont()` anlegt, aus der Datei selbst und schreibt nichts: Der Schriftpfad zeigt auf `fonts/`, das keinen
	 * Ordner `unifont/` hat, und `_putTTfontwidths()` rechnet seine Breiten dann im Lauf.
	 *
	 * Der Name im Dokument (`/BaseFont`) ist der ausgelieferte, nicht der aus der Datei - wie bei der FPDF-Fassung
	 * davor (Befund 14-13).
	 *
	 * @param string $familie Familienname fuer `SetFont()`.
	 * @param string $schnitt '' (normal), 'B' oder 'I'.
	 * @param string $ttf     Pfad der TrueType-Datei.
	 * @param string $name    Der Name im Dokument.
	 * @return array<int, true> Die Codepunkte, fuer die die Schrift eine Glyphe hat.
	 *
	 * @throws \RuntimeException When the font cannot be read.
	 */
	public function schrift( string $familie, string $schnitt, string $ttf, string $name ): array {
		if ( ! is_readable( $ttf ) ) {
			throw new \RuntimeException( 'invoice_font_missing' );
		}
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- die Eigenschaften gehoeren tFPDF und seinem TrueType-Leser; ihre Namen sind nicht unsere.
		// Kein `unifont/` darunter: tFPDF findet dort keinen Zwischenstand und darf dort keinen schreiben.
		$this->fontpath = dirname( $ttf ) . '/';
		$schluessel     = strtolower( $familie ) . strtoupper( $schnitt );
		$leser          = new \Saldofest\Vendor\TTFontFile();
		$leser->getMetrics( $ttf );
		// Die Breitentabelle traegt zwei Bytes je Codepunkt der Grundebene; was die Schrift nicht kennt, steht dort mit 0.
		$breiten   = (string) $leser->charWidths;
		$abdeckung = array();
		$ende      = intdiv( strlen( $breiten ), 2 );
		for ( $punkt = 0; $punkt < $ende; $punkt++ ) {
			if ( "\0\0" !== substr( $breiten, 2 * $punkt, 2 ) ) {
				$abdeckung[ $punkt ] = true;
			}
		}
		// Schriftmasse in Einheiten des Schriftprogramms, ganzzahlig wie in tFPDF selbst - kein Betrag, kein Text.
		$ganz                                = static fn( $wert ): int => (int) round( (float) $wert );
		$groesse                             = (int) filesize( $ttf );
		$this->fonts[ $schluessel ]          = array(
			'i'           => count( $this->fonts ) + 1,
			'type'        => 'TTF',
			'name'        => $name,
			'desc'        => array(
				'Ascent'       => $ganz( $leser->ascent ),
				'Descent'      => $ganz( $leser->descent ),
				'CapHeight'    => $ganz( $leser->capHeight ),
				'Flags'        => $leser->flags,
				'FontBBox'     => '[' . implode( ' ', array_map( $ganz, (array) $leser->bbox ) ) . ']',
				'ItalicAngle'  => $leser->italicAngle,
				'StemV'        => $ganz( $leser->stemV ),
				'MissingWidth' => $ganz( $leser->defaultWidth ),
			),
			'up'          => $ganz( $leser->underlinePosition ),
			'ut'          => $ganz( $leser->underlineThickness ),
			'cw'          => $leser->charWidths,
			'ttffile'     => $ttf,
			'fontkey'     => $schluessel,
			'subset'      => ! empty( $this->AliasNbPages ) ? range( 0, 57 ) : range( 0, 32 ),
			'unifilename' => $this->fontpath . 'unifont/' . $schluessel,
		);
		$this->FontFiles[ $schluessel ]      = array(
			'length1' => $groesse,
			'type'    => 'TTF',
			'ttffile' => $ttf,
		);
		$this->FontFiles[ basename( $ttf ) ] = array( 'type' => 'TTF' );
		// phpcs:enable
		return $abdeckung;
	}
}
