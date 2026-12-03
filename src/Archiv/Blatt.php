<?php
/**
 * Ein Blatt fuer die Kanzlei, das kein Begleitblatt ist: Jahresuebersicht und Kontenzuordnung (Paket 3, LGP-0423-011,
 * LGP-0228-018).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Archiv;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\Companion;
use Saldofest\Export\CompanionPdf;
use Saldofest\Extf\Cp1252;
use Saldofest\Typografie;

/**
 * Dieselbe Seite wie das Begleitblatt - Rand, Schrift, Fusszeile mit Herkunft und „Seite x von y“, Sprache und Titel
 * im PDF (`CompanionPdf`) -, mit den paar Bausteinen, die eine Tabelle und ein Kopfblock brauchen.
 *
 * Eine eigene Klasse statt eines zweiten Wegs in `Companion`: Das Begleitblatt gehoert einem Vertrag mit dem Dienst
 * (`fixtures/companion-sheet.json`); diese beiden Blaetter gibt es nur im Plugin. Was sie mit dem Begleitblatt teilen -
 * die Kontenzeilen und ihre Saetze -, lesen sie aus demselben Vertrag (`CompanionSheet`).
 */
final class Blatt {

	/**
	 * Die Seite.
	 *
	 * @var CompanionPdf
	 */
	private CompanionPdf $pdf;

	/**
	 * Eine neue Seite.
	 *
	 * @param string $lage      'P' hoch oder 'L' quer.
	 * @param string $titel     Titel im PDF und in der Fensterleiste.
	 * @param string $fusszeile Was unten auf jeder Seite vor „Seite x von y“ steht.
	 */
	public function __construct( string $lage, string $titel, string $fusszeile ) {
		Companion::fpdf_base();
		$this->pdf = new CompanionPdf( $lage, 'mm', 'A4' );
		$this->pdf->SetTitle( $titel, true );
		$this->pdf->SetAuthor( 'Saldofest', true );
		$this->pdf->SetCreator( 'Saldofest', true );
		$this->pdf->SetMargins( Companion::RAND_LINKS_MM, Companion::RAND_OBEN_MM, Companion::RAND_RECHTS_MM );
		$this->pdf->SetAutoPageBreak( true, Companion::RAND_UNTEN_MM );
		$this->pdf->AliasNbPages( Companion::SEITEN_ALIAS );
		$this->pdf->sf_fusszeile = self::t( $fusszeile );
		$this->pdf->AddPage();
	}

	/**
	 * Die Ueberschrift des Blattes.
	 *
	 * @param string $text UTF-8.
	 */
	public function titel( string $text ): void {
		$this->pdf->SetFont( 'Helvetica', 'B', 14 );
		$this->pdf->Cell( 0, 8, self::t( $text ), 0, 1 );
		$this->pdf->Ln( 1 );
	}

	/**
	 * Eine Zeile des Kopfblocks: Beschriftung grau, Wert daneben.
	 *
	 * @param string $beschriftung UTF-8.
	 * @param string $wert         UTF-8.
	 */
	public function kopfzeile( string $beschriftung, string $wert ): void {
		$this->pdf->SetFont( 'Helvetica', '', 9 );
		$this->pdf->SetTextColor( 85, 85, 85 );
		$this->pdf->Cell( 58, 5, self::t( $beschriftung ), 0, 0 );
		$this->pdf->SetTextColor( 0, 0, 0 );
		$this->pdf->MultiCell( 0, 5, self::fliesstext( $wert ), 0, 'L' );
	}

	/**
	 * Eine Abschnittsueberschrift - nie allein am Seitenende.
	 *
	 * @param string $text UTF-8.
	 */
	public function ueberschrift( string $text ): void {
		$this->pdf->Ln( 2 );
		if ( ! $this->passt( 7 + 3 * 5 ) ) {
			$this->pdf->AddPage();
		}
		$this->pdf->SetFont( 'Helvetica', 'B', 11 );
		$this->pdf->Cell( 0, 7, self::t( $text ), 0, 1 );
	}

	/**
	 * Ein Absatz, der umbricht.
	 *
	 * @param string $text   UTF-8.
	 * @param string $stil   '' oder 'I' oder 'B'.
	 * @param float  $groesse Schriftgroesse in Punkt.
	 */
	public function absatz( string $text, string $stil = '', float $groesse = 9.0 ): void {
		$this->pdf->SetFont( 'Helvetica', $stil, $groesse );
		$this->pdf->MultiCell( 0, $groesse <= 8.0 ? 4 : 5, self::fliesstext( $text ), 0, 'L' );
		$this->pdf->Ln( 1 );
	}

	/**
	 * Eine Tabelle: Kopf fett, Zahlen rechtsbuendig, eine Zeile fett (die Summe), Zellen gekuerzt statt uebergelaufen.
	 * Der Kopf steht auf jeder Seite neu, auf der die Tabelle weitergeht.
	 *
	 * @param array<int, float>              $breiten Spaltenbreiten in Millimetern.
	 * @param array<int, string>             $kopf    Spaltenkoepfe.
	 * @param array<int, array<int, string>> $zeilen  Zellen je Zeile.
	 * @param array<int, int>                $rechts  Spalten, die rechtsbuendig stehen.
	 * @param int|null                       $fett    Die Zeile, die fett steht, oder null.
	 * @param string                         $schrift 'Helvetica' oder 'Courier'.
	 */
	public function tabelle( array $breiten, array $kopf, array $zeilen, array $rechts = array(), ?int $fett = null, string $schrift = 'Helvetica' ): void {
		$this->tabellenkopf( $breiten, $kopf );
		foreach ( array_values( $zeilen ) as $stelle => $zellen ) {
			if ( ! $this->passt( 5 ) ) {
				$this->pdf->AddPage();
				$this->tabellenkopf( $breiten, $kopf );
			}
			$this->pdf->SetFont( $schrift, $stelle === $fett ? 'B' : '', 'Courier' === $schrift ? 7.0 : 8.0 );
			foreach ( $breiten as $spalte => $breite ) {
				$this->pdf->Cell( $breite, 5, self::t( $this->passend( (string) ( $zellen[ $spalte ] ?? '' ), $breite ) ), 'B', 0, in_array( $spalte, $rechts, true ) ? 'R' : 'L' );
			}
			$this->pdf->Ln();
		}
		$this->pdf->Ln( 2 );
	}

	/**
	 * Die Bytes des fertigen Blattes - vor Veraltet-Hinweisen der Bibliothek geschuetzt (LGP-0326-003).
	 */
	public function bytes(): string {
		return (string) \Saldofest\VendorNotices::shielded( fn (): string => (string) $this->pdf->Output( 'S' ) );
	}

	/**
	 * Die nutzbare Breite der Seite in Millimetern.
	 */
	public function breite(): float {
		return (float) $this->pdf->GetPageWidth() - Companion::RAND_LINKS_MM - Companion::RAND_RECHTS_MM;
	}

	/**
	 * Der Kopf einer Tabelle.
	 *
	 * @param array<int, float>  $breiten Spaltenbreiten.
	 * @param array<int, string> $kopf    Koepfe.
	 */
	private function tabellenkopf( array $breiten, array $kopf ): void {
		$this->pdf->SetFont( 'Helvetica', 'B', 8 );
		foreach ( $breiten as $spalte => $breite ) {
			$this->pdf->Cell( $breite, 6, self::t( $this->passend( (string) ( $kopf[ $spalte ] ?? '' ), $breite ) ), 'B', 0, 'L' );
		}
		$this->pdf->Ln();
	}

	/**
	 * Ein Text, der in eine Zelle passt - gekuerzt mit „…“, gemessen in der Schrift, die gerade gesetzt ist.
	 *
	 * @param string $text   UTF-8.
	 * @param float  $breite Zellbreite in Millimetern.
	 */
	private function passend( string $text, float $breite ): string {
		$frei = $breite - 2.0;
		if ( $this->pdf->GetStringWidth( self::t( $text ) ) <= $frei ) {
			return $text;
		}
		while ( '' !== $text && $this->pdf->GetStringWidth( self::t( $text . '…' ) ) > $frei ) {
			$text = mb_substr( $text, 0, -1 );
		}
		return $text . '…';
	}

	/**
	 * Ob auf der Seite noch so viel Hoehe frei ist.
	 *
	 * @param float $hoehe Millimeter.
	 */
	private function passt( float $hoehe ): bool {
		return $this->pdf->GetY() + $hoehe <= $this->pdf->GetPageHeight() - Companion::RAND_UNTEN_MM;
	}

	/**
	 * Fliesstext, wie das Blatt ihn setzt: gebunden (`Typografie`), dann wie `t()`.
	 *
	 * @param string $utf8 UTF-8 input text.
	 */
	private static function fliesstext( string $utf8 ): string {
		return self::t( Typografie::text( $utf8 ) );
	}

	/**
	 * FPDF schreibt CP1252.
	 *
	 * @param string $utf8 UTF-8.
	 */
	private static function t( string $utf8 ): string {
		return Cp1252::encode( $utf8 );
	}
}
