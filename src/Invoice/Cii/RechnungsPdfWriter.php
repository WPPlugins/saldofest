<?php
/**
 * Die Haelfte des PDF/A-3-Buendels, die die Bibliothek nicht einstellen laesst (Paket 4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

defined( 'ABSPATH' ) || exit;

use Saldofest\Vendor\horstoeko\zugferd\ZugferdDocumentPdfBuilderAbstract;
use Saldofest\Vendor\horstoeko\zugferd\ZugferdPdfWriter;
use Saldofest\Vendor\horstoeko\zugferd\ZugferdSettings;

/**
 * Der Schreiber, mit dem die Bibliothek die Rechnungs-PDF zusammensetzt - mit den Angaben, die sie fest verdrahtet.
 *
 * `PdfRenderer::render()` legt fest, was die Bibliothek einstellen laesst: Beziehung der Anlage, Anlagenleiste,
 * Titel, Betreff, Stichwoerter. Den Rest schreibt `ZugferdPdfWriter` aus festen Zeichenketten, und jeder dieser Werte
 * stand auf jeder Rechnung:
 *
 *  - Paket 4 (LGP-0229-013): die Beschreibung der Anlage, englisch („Factur-X Invoice“);
 *  - Paket 4 (LGP-0324-001): `xmp:CreateDate` war das Rechnungsdatum um Mitternacht, das Info-Verzeichnis nannte die
 *    wirkliche Erzeugungszeit - zwei Erstelldaten fuer eine Datei. `pdf:Producer` sagte „FPDF“, das Info-Verzeichnis
 *    „FPDF 1.x“; die Stichwoerter standen nur im Info-Verzeichnis. Und die Ausgabebedingung trug den Tippfehler
 *    `/OuputCondition` und beschrieb ein ICC-v4-Profil, eingebettet ist sRGB IEC61966-2.1;
 *  - Paket 4 (LGP-0427-002): der Katalog nannte keine Sprache und liess den Betrachter den Dateinamen statt des Titels
 *    zeigen.
 *
 * Eingesetzt wird er ueber die eine Stelle `einsetzen()`. Dass er dort ankommt, haelt `PdfTest` an einer gerenderten
 * Rechnung fest - eine neue Fassung der Bibliothek, die den Schreiber anders verwahrt, macht die Probe rot.
 */
final class RechnungsPdfWriter extends ZugferdPdfWriter {

	/** Die Beschreibung der eingebetteten Rechnungsdatei. */
	public const ANLAGE = 'Rechnungsdaten im Format ZUGFeRD/Factur-X (XML)';

	/**
	 * Der Augenblick, in dem die Datei entsteht - einer fuer XMP und Info-Verzeichnis.
	 *
	 * @var int|null
	 */
	private ?int $augenblick = null;

	/**
	 * Den Schreiber in einen Baukasten der Bibliothek einsetzen, bevor er etwas schreibt.
	 *
	 * Die Bibliothek legt ihren Schreiber im Konstruktor an und verwahrt ihn privat; einen Weg, ihn zu ersetzen, bietet
	 * sie nicht. Ersetzt wird er deshalb an genau dieser einen Stelle.
	 *
	 * @param ZugferdDocumentPdfBuilderAbstract $builder Baukasten, an dem noch nichts erzeugt wurde.
	 */
	public static function einsetzen( ZugferdDocumentPdfBuilderAbstract $builder ): void {
		$eigenschaft = new \ReflectionProperty( ZugferdDocumentPdfBuilderAbstract::class, 'pdfWriter' );
		$eigenschaft->setValue( $builder, new self() );
	}

	/**
	 * Die Beschreibung der Anlage auf Deutsch (LGP-0229-013).
	 *
	 * @param mixed  $file         Datei oder Strom.
	 * @param string $name         Dateiname.
	 * @param string $desc         Beschreibung der Bibliothek.
	 * @param string $relationship Beziehung der Anlage.
	 * @param string $mimetype     Medientyp.
	 * @param bool   $is_utf8      Ob der Name UTF-8 ist.
	 */
	public function attach( $file, $name = '', $desc = '', $relationship = 'Unspecified', $mimetype = '', $is_utf8 = false ): void { // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- ersetzt die feste Beschreibung der Bibliothek.
		parent::attach( $file, $name, 'Factur-X Invoice' === $desc ? self::ANLAGE : $desc, $relationship, $mimetype, $is_utf8 );
	}

	/**
	 * Ein Erstelldatum fuer die ganze Datei: der Augenblick, in dem sie entsteht (LGP-0324-001).
	 *
	 * Die Bibliothek reicht ihre Angaben als Verweis herein und schreibt `createdDate` danach als `xmp:CreateDate`.
	 * Gesetzt wird hier derselbe Augenblick, den FPDF als `/CreationDate` ins Info-Verzeichnis schreibt.
	 *
	 * @param array<mixed> $meta_data_infos Angaben der Bibliothek (sie fuehrt sie als `array`).
	 */
	public function setPdfMetadataInfos( array &$meta_data_infos ): void {
		parent::setPdfMetadataInfos( $meta_data_infos );
		if ( true !== $this->deterministicModeEnabled ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaft der Bibliothek.
			$this->augenblick                = time();
			$meta_data_infos['createdDate']  = gmdate( 'Y-m-d\TH:i:s\Z', $this->augenblick );
			$meta_data_infos['modifiedDate'] = gmdate( 'Y-m-d\TH:i:s\Z', $this->augenblick );
			$this->metaDataInfos             = $meta_data_infos; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaft der Bibliothek.
		}
	}

	/**
	 * Die Stichwoerter auch in XMP, wo sie im Info-Verzeichnis stehen (LGP-0324-001).
	 *
	 * @param string $description Ein rdf:Description-Knoten als XML.
	 */
	public function addMetadataDescriptionNode( $description ): void {
		$stichwoerter = (string) ( $this->metaDataInfos['keywords'] ?? '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaft der Bibliothek.
		if ( '' !== $stichwoerter && str_contains( (string) $description, '<pdf:Producer>' ) && ! str_contains( (string) $description, 'pdf:Keywords' ) ) {
			$description = str_replace(
				'</pdf:Producer>',
				'</pdf:Producer><pdf:Keywords>' . htmlspecialchars( $stichwoerter, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</pdf:Keywords>',
				(string) $description
			);
		}
		parent::addMetadataDescriptionNode( $description );
	}

	/**
	 * Ein Erzeuger in beiden Verzeichnissen, und das Datum in UTC wie in XMP (LGP-0324-001).
	 */
	protected function _putinfo(): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Name der Bibliothek.
		$this->metadata['Producer'] = 'FPDF';
		if ( true === $this->deterministicModeEnabled ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaft der Bibliothek.
			parent::_putinfo();
			return;
		}
		$this->metadata['CreationDate'] = 'D:' . gmdate( 'YmdHis', $this->augenblick ?? time() ) . 'Z';
		foreach ( $this->metadata as $schluessel => $wert ) {
			$this->_put( '/' . $schluessel . ' ' . $this->_textstring( (string) $wert ) );
		}
	}

	/**
	 * Die Ausgabebedingung, richtig geschrieben und richtig beschrieben (LGP-0324-001).
	 */
	protected function _putoutputintent(): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Name der Bibliothek.
		$this->_newobj();
		$this->_put( '<<' );
		$this->_put( '/Type /OutputIntent' );
		$this->_put( '/S /GTS_PDFA1' );
		$this->_put( '/OutputCondition (sRGB IEC61966-2.1)' );
		$this->_put( '/OutputConditionIdentifier (Custom)' );
		$this->_put( '/DestOutputProfile ' . ( $this->n + 1 ) . ' 0 R' );
		$this->_put( '/Info (sRGB IEC61966-2.1)' );
		$this->_put( '>>' );
		$this->_put( 'endobj' );
		$this->outputIntentIndex = $this->n; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Eigenschaft der Bibliothek.
		$icc                     = gzcompress( (string) file_get_contents( ZugferdSettings::getFullIccProfileFilename() ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Farbprofil der Bibliothek, eine lokale Datei.
		$this->_newobj();
		$this->_put( '<<' );
		$this->_put( '/Length ' . strlen( (string) $icc ) );
		$this->_put( '/N 3' );
		$this->_put( '/Filter /FlateDecode' );
		$this->_put( '>>' );
		$this->_putstream( (string) $icc );
		$this->_put( 'endobj' );
	}

	/**
	 * Sprache und Titel im Katalog (LGP-0427-002).
	 *
	 * `/Lang` nennt Vorlesehilfen die Sprache des Dokuments; `/DisplayDocTitle` laesst den Betrachter „Rechnung
	 * RE-2026-00042“ in die Fensterleiste schreiben statt eines Dateinamens.
	 */
	protected function _putcatalog(): void { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore -- Name der Bibliothek.
		parent::_putcatalog();
		$this->_put( '/Lang (de-DE)' );
		$this->_put( '/ViewerPreferences << /DisplayDocTitle true >>' );
	}
}
