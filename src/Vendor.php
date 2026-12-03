<?php
/**
 * Loader for bundled third-party libraries.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the bundled libraries: the scoper-prefixed tree under
 * vendor-prefixed/ that ships with the plugin (Blaupause 4.1) - and
 * nothing else.
 *
 * LGP-5051-003 (10.10.2026): Bis zu diesem Tag fiel der Lader auf zwei
 * weitere Tueren zurueck. Die erste war ein globales `\FPDF` - im Shop eines
 * Haendlers die FPDF IRGENDEINES anderen Plugins, in unbekannter Fassung,
 * fuer eine PDF/A-3-Rechnung. Die zweite war `vendor/setasign/fpdf` aus dem
 * Entwicklungsbaum, den das Paket gar nicht hat. Sie war Absicht (P-8-001:
 * „ein Auschecken ohne build.sh laedt die ungescopte Fassung") und hatte
 * einen Preis: Der Entwicklungsordner, durch den alle Reisen gehen,
 * verhielt sich anders als das Paket - eine kaputte gescopte FPDF bliebe in
 * jeder Reise gruen. Die Proben ohne gebauten Fremdcode bekommen ihre FPDF
 * seither vom Proben-Bootstrap (`tests/bootstrap.php`), nicht vom Produkt.
 */
final class Vendor {

	/**
	 * Load FPDF and return the usable class name.
	 *
	 * @throws \RuntimeException When the bundled library is missing.
	 */
	public static function fpdf(): string {
		if ( class_exists( '\\Saldofest\\Vendor\\FPDF' ) ) {
			return '\\Saldofest\\Vendor\\FPDF';
		}
		// Befund P-8-001: Der Bau legt die gescopte FPDF nach
		// `vendor-prefixed/vendor/setasign/...` - eine Ebene tiefer, als hier
		// bis zum 21.09.2026 gesucht wurde. Sichtbar wurde das nie, weil der
		// gescopte Autoloader vorher greift und `class_exists()` oben schon
		// zurueckkehrt. Erreichbar ist der Zweig genau dann, wenn der
		// Autoloader fehlt - und dann soll das Modul nicht `fpdf_missing`
		// melden, obwohl die Bibliothek im Paket liegt.
		$prefixed = SALDOFEST_DIR . '/vendor-prefixed/vendor/setasign/fpdf/fpdf.php';
		if ( is_readable( $prefixed ) ) {
			require_once $prefixed;
			if ( class_exists( '\\Saldofest\\Vendor\\FPDF' ) ) {
				return '\\Saldofest\\Vendor\\FPDF';
			}
		}
		throw new \RuntimeException( 'fpdf_missing' );
	}

	/**
	 * Load tFPDF - FPDF with Unicode fonts - and return the usable class name (Paket 4, LGP-5152-013).
	 *
	 * Die Rechnungsseite zeichnet seit Paket 4 mit tFPDF: Die eingebettete Schrift traegt dann jeden Buchstaben, den sie
	 * kennt, statt nur CP1252. Das Begleitblatt bleibt bei FPDF (`fpdf()`). Dieselbe Regel wie dort: nur der gescopte
	 * Baum des Pakets, nie die Bibliothek eines fremden Plugins.
	 *
	 * @throws \RuntimeException When the bundled library is missing.
	 */
	public static function tfpdf(): string {
		if ( class_exists( '\\Saldofest\\Vendor\\tFPDF' ) && class_exists( '\\Saldofest\\Vendor\\TTFontFile' ) ) {
			return '\\Saldofest\\Vendor\\tFPDF';
		}
		$basis = SALDOFEST_DIR . '/vendor-prefixed/vendor/setasign/tfpdf/';
		if ( is_readable( $basis . 'tfpdf.php' ) && is_readable( $basis . 'font/unifont/ttfonts.php' ) ) {
			require_once $basis . 'tfpdf.php';
			require_once $basis . 'font/unifont/ttfonts.php';
			if ( class_exists( '\\Saldofest\\Vendor\\tFPDF' ) && class_exists( '\\Saldofest\\Vendor\\TTFontFile' ) ) {
				return '\\Saldofest\\Vendor\\tFPDF';
			}
		}
		throw new \RuntimeException( 'fpdf_missing' );
	}
}
