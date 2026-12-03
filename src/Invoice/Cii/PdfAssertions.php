<?php
/**
 * Structural PDF/A-3b checks over the finished invoice bytes (Befund D-5).
 *
 * The shipped test only searched the file for the string that CLAIMS
 * PDF/A-3; no checker ever ran. This class asks the questions a PDF/A
 * validator asks about the parts we control, offline and without Java, so
 * every PHP run of the test suite catches a regression. The authoritative
 * check is veraPDF in the e-invoice gate; this is the fast one that runs
 * everywhere.
 *
 * Pure and free of WordPress.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

defined( 'ABSPATH' ) || exit;

/**
 * Findings in the shape RuntimeChecks uses; an empty array means the file
 * satisfies every structural requirement checked here.
 */
final class PdfAssertions {

	/**
	 * Check one PDF.
	 *
	 * @param string $pdf PDF bytes.
	 * @return array<int, string> Human-readable findings, empty when clean.
	 */
	public static function findings( string $pdf ): array {
		$findings = array();

		if ( ! str_starts_with( $pdf, '%PDF-' ) ) {
			return array( 'Die Datei beginnt nicht mit der PDF-Kennung.' );
		}
		if ( str_contains( $pdf, '/Encrypt' ) ) {
			$findings[] = 'PDF/A erlaubt keine Verschlüsselung.';
		}
		if ( ! str_contains( $pdf, '/OutputIntent' ) ) {
			$findings[] = 'Es fehlt die Ausgabebedingung (OutputIntent) mit dem Farbprofil.';
		}
		if ( ! str_contains( $pdf, '/Type /Metadata' ) && ! str_contains( $pdf, '/Type/Metadata' ) ) {
			$findings[] = 'Es fehlen die XMP-Metadaten.';
		}
		if ( 1 !== preg_match( '#/ID\s*\[\s*<#', $pdf ) ) {
			$findings[] = 'Im Trailer fehlt die Dateikennung (/ID).';
		}
		if ( 1 !== preg_match( '#pdfaid:part\s*[=>"\']*\s*3#', $pdf ) ) {
			$findings[] = 'Die XMP-Metadaten nennen nicht PDF/A Teil 3.';
		}
		if ( 1 !== preg_match( '#pdfaid:conformance\s*[=>"\']*\s*B#', $pdf ) ) {
			$findings[] = 'Die XMP-Metadaten nennen nicht die Konformitätsstufe B.';
		}
		// Paket 4 (LGP-0326-005): Die Ausgabebedingung der Rechnung ist sRGB. Ein CMYK-Bild - ein Logo als JPEG mit vier
		// Kanaelen, das FPDF ungewandelt einbettet - verletzt PDF/A-2/3 (veraPDF 6.2.4.3-3).
		if ( str_contains( $pdf, '/DeviceCMYK' ) ) {
			$findings[] = 'Die Datei enthält CMYK-Farben, die Ausgabebedingung ist sRGB.';
		}

		return array_merge( $findings, self::font_findings( $pdf ) );
	}

	/**
	 * Every font used for rendering must carry its program inside the file
	 * (ISO 19005-3, 6.2.11.4.1). This is the requirement the shipped code
	 * violated: FPDF's core fonts are never embedded, so the document failed
	 * every PDF/A check while claiming conformance in its own metadata.
	 *
	 * @param string $pdf PDF bytes.
	 * @return array<int, string>
	 */
	public static function font_findings( string $pdf ): array {
		$findings = array();

		preg_match_all( '#/BaseFont\s*/([^\s/>\]]+)#', $pdf, $base );
		$fonts = array_values( array_unique( $base[1] ) );
		if ( array() === $fonts ) {
			return array( 'Die Datei enthält keine Schriftangabe.' );
		}

		// Font descriptors carry the embedded program. FPDF writes plain
		// dictionaries (no object streams), so they are readable as text.
		$embedded = array();
		preg_match_all( '#/Type\s*/FontDescriptor(.*?)>>#s', $pdf, $descriptors );
		foreach ( $descriptors[1] as $descriptor ) {
			if ( 1 !== preg_match( '#/FontName\s*/([^\s/>\]]+)#', $descriptor, $name ) ) {
				continue;
			}
			if ( 1 === preg_match( '#/FontFile2?3?\s#', $descriptor ) ) {
				$embedded[ $name[1] ] = true;
			}
		}

		foreach ( $fonts as $font ) {
			if ( isset( $embedded[ $font ] ) ) {
				continue;
			}
			$findings[] = sprintf(
				'Die Schrift %s ist nicht in die Datei eingebettet. PDF/A verlangt die Einbettung auch für die Standardschriften.',
				$font
			);
		}

		/*
		 * Paket 4 (LGP-0229-012): DIE ZWEITE PRUEFUNG PRUEFTE NICHTS. Sie liess jede Schrift MIT Kennung und jede
		 * EINGEBETTETE durch - uebrig blieben die nicht eingebetteten ohne Kennung, die die erste schon meldet. Die
		 * Zusage („eine Teilmenge kuendigt sich mit der Kennung an“) gilt jetzt: Die Schriften dieser Rechnung sind
		 * Teilmengen (`build-einvoice/make-fonts.php`, CP1252), also traegt jede eingebettete die Kennung aus sechs
		 * Grossbuchstaben und „+“ (ISO 32000-1, 9.6.4) - und eine Kennung ohne diese Form ist keine.
		 */
		foreach ( $fonts as $font ) {
			if ( ! isset( $embedded[ $font ] ) ) {
				continue;
			}
			if ( 1 === preg_match( '#^[A-Z]{6}\+[^+]#', $font ) ) {
				continue;
			}
			$findings[] = sprintf(
				'Die Schrift %s ist als Teilmenge eingebettet, trägt aber keine gültige Teilmengen-Kennung (sechs Großbuchstaben und „+“).',
				$font
			);
		}

		return array_values( array_unique( $findings ) );
	}

	/**
	 * The embedded e-invoice attachment, as Factur-X 1.07.2 (chapter 6.2.2) and ZUGFeRD for Germany describe it.
	 *
	 * Paket 4 (LGP-0229-012): Bis hierher genuegte es, dass der Dateiname IRGENDWO stand - er steht auch in den
	 * XMP-Metadaten, und eine Anlage unter anderem Namen bestand die Pruefung. Und die Beziehung wurde gezaehlt, nicht
	 * gelesen. Jetzt gilt: genau eine Anlage; ihr Dateieintrag nennt den Namen in /F und /UF; die Beziehung ist
	 * /Alternative (die Rechnung selbst, LGP-0229-003); die eingebettete Datei ist text/xml; der Katalog verweist mit /AF
	 * auf sie.
	 *
	 * @param string $pdf      PDF bytes.
	 * @param string $filename Expected attachment name.
	 * @return array<int, string>
	 */
	public static function attachment_findings( string $pdf, string $filename ): array {
		$findings = array();
		$count    = substr_count( $pdf, '/AFRelationship' );
		if ( 1 !== $count ) {
			$findings[] = sprintf( 'Die Datei enthält %d eingebettete Dateien; genau eine ist erlaubt.', $count );
		}
		$spec = '';
		if ( 1 === preg_match( '#/Type\s*/Filespec#', $pdf, $marke, PREG_OFFSET_CAPTURE ) ) {
			$stelle = (int) $marke[0][1];
			$start  = strrpos( substr( $pdf, 0, $stelle ), ' obj' );
			$ende   = strpos( $pdf, 'endobj', $stelle );
			if ( false !== $start && false !== $ende ) {
				$spec = substr( $pdf, $start, $ende - $start );
			}
		}
		$name = preg_quote( $filename, '#' );
		if ( '' === $spec ) {
			$findings[] = 'Die Datei enthält keinen Dateieintrag (Filespec) für die Rechnungsdatei.';
			return $findings;
		}
		if ( 1 !== preg_match( '#/F\s*\(' . $name . '\)#', $spec ) || 1 !== preg_match( '#/UF\s*\(' . $name . '\)#', $spec ) ) {
			$findings[] = sprintf( 'Die eingebettete Rechnungsdatei heißt nicht %s (/F und /UF des Dateieintrags).', $filename );
		}
		if ( 1 !== preg_match( '#/AFRelationship\s*/Alternative\b#', $spec ) ) {
			$findings[] = 'Die Beziehung der Rechnungsdatei ist nicht /Alternative.';
		}
		if ( 1 !== preg_match( '#/Subtype\s*/text\#2Fxml\b#', $pdf ) ) {
			$findings[] = 'Die eingebettete Datei ist nicht als text/xml ausgewiesen.';
		}
		if ( 1 !== preg_match( '#/Type\s*/Catalog(?:(?!endobj).)*/AF\s*\[#s', $pdf ) ) {
			$findings[] = 'Der Katalog verweist nicht mit /AF auf die Rechnungsdatei.';
		}
		return $findings;
	}
}
