<?php
/**
 * Das Begleitblatt, das seine Herkunft auf jeder Seite traegt (Befund G9-15).
 *
 * WARUM ES DIESE KLASSE GIBT. `Companion::render()` legte bis zum 21.09.2026
 * die **rohe** FPDF-Klasse an; `Header()` und `Footer()` der Bibliothek sind
 * leer. Gleichzeitig steht dort `SetAutoPageBreak( true, 18 )` - das Blatt
 * bricht also um, sobald genug Hinweise anfallen: gelbe Befunde der
 * Pruefliste, bis zu zwanzig bereinigte Belegnummern, ein Rundungsausgleich
 * je Bestellung, verwaiste Erstattungen, Stornos, OSS, IGL, Warnungen. Zwei
 * Seiten sind der **Normalfall** eines belebten Monats; gemessen an einem
 * Lauf mit 412 Zeilen begann Seite 2 so:
 *
 *     x=11.00 y=803.75  • Stornierte Rechnungen: Zu Bestellung 1077 ...
 *
 * Kein Shop, kein Zeitraum, keine Laufnummer, keine Seitenangabe.
 *
 * WAS DAS DIE KANZLEI KOSTET. Dreissig Mandanten, dreissig Umschlaege, ein
 * Stapel. Rutscht Seite 2 heraus, ist sie keiner Buchung und keinem Mandanten
 * mehr zuzuordnen - und wer eine Seite verliert, merkt es nicht, weil keine
 * Seite sagt, wie viele es sind.
 *
 * DIE HEILUNG STEHT IM MECHANISMUS, NICHT IN EINER LISTE VON ORTEN. FPDF ruft
 * `Footer()` beim Abschluss **jeder** Seite - auch derer, die es selbst
 * ausloest. Dieselbe Lehre wie bei der Rechnung (`InvoicePdf`, Befund
 * P-9-006): Wer die Zeile dorthin legt, muss nicht mehr an die Orte denken.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/*
 * Der Alias muss stehen, BEVOR `extends FpdfBase` gelesen wird - und er steht
 * hier, nicht beim Aufrufer: Sonst waere diese Datei nur dann ladbar, wenn
 * vorher jemand anderes daran gedacht hat. Genau diese Bauart hat den
 * Zwillingsbefund P-9-006 erzeugt.
 */
Companion::fpdf_base();

/**
 * FPDF mit einer Fusszeile, die auf jeder Seite steht.
 *
 * Die Basisklasse ist `FpdfBase` - ein Alias, den `Companion::fpdf_base()`
 * setzt, bevor diese Datei geladen wird. Der Grund: Ausgeliefert wird das
 * praefixierte FPDF aus `vendor-prefixed`, im Entwicklungsbaum gibt es
 * daneben das unpraefixierte. Welche der beiden Klassen da ist, entscheidet
 * sich zur Laufzeit; ein `extends` entscheidet sich beim Uebersetzen.
 */
final class CompanionPdf extends FpdfBase {

	/**
	 * Was auf jeder Seite unten steht, schon in CP1252.
	 *
	 * Eine Eigenschaft statt eines Konstruktorarguments, weil FPDFs
	 * Konstruktor eine feste Gestalt hat und Shop, Zeitraum und Laufnummer
	 * erst danach feststehen.
	 *
	 * @var string
	 */
	public string $sf_fusszeile = '';

	/**
	 * FPDF ruft diesen Namen - auch bei den Seiten, die es selbst anlegt.
	 *
	 * Der Name ist nicht unserer: `FPDF::_endpage()` ruft woertlich
	 * `Footer()`. Deshalb steht hier eine Ausnahme von der Namensregel - und
	 * sie steht auf der Zeile, zu der sie gehoert.
	 *
	 * `{nb}` loest `AliasNbPages()` beim Ausgeben auf; die Gesamtzahl der
	 * Seiten kennt niemand, solange noch eine dazukommen kann. Der Rest der
	 * Zeile kommt fertig kodiert aus `Companion` - ein Shopname kann jedes
	 * Zeichen tragen, und der Kodierer gehoert dorthin, wo auch der Sammler
	 * der ersetzten Zeichen steht.
	 *
	 * @return void
	 */
	public function Footer() { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FPDF ruft genau diesen Namen auf.
		if ( '' === $this->sf_fusszeile ) {
			return;
		}
		$this->SetY( -12 );
		$this->SetFont( 'Helvetica', 'I', 8 );
		$this->SetTextColor( 85, 85, 85 );
		$this->Cell(
			0,
			5,
			$this->sf_fusszeile . sprintf( ' Seite %d von %s', $this->PageNo(), Companion::SEITEN_ALIAS ),
			0,
			0,
			'R'
		);
		$this->SetTextColor( 0, 0, 0 );
	}

	/**
	 * Der Katalog des PDF - mit Dokumentsprache und der Anweisung, den Titel statt des Dateinamens zu zeigen (Paket 3,
	 * [821]; LGP-0224-009).
	 *
	 * FPDF 1.86 hat fuer beides keine oeffentliche Methode; `_enddoc()` ruft diese hier ueber `$this`, wie `Footer()`. Das
	 * Blatt des Dienstes traegt `/Lang (de-DE)` seit D-6-058; ein Vorleser las dieses Blatt bis dahin in der Sprache des
	 * Systems, und ein Betrachter zeigte als Titel den Dateinamen. Kein Strukturbaum: Eine vollstaendige PDF/UA-
	 * Auszeichnung ist mit FPDF nicht zu haben, und sie zu behaupten waere schlimmer, als sie zu lassen.
	 *
	 * @return void
	 */
	protected function _putcatalog() { // phpcs:ignore PSR2.Methods.MethodDeclaration.Underscore, WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- FPDF ruft genau diesen Namen auf.
		parent::_putcatalog();
		$this->_put( '/Lang (de-DE)' );
		$this->_put( '/ViewerPreferences << /DisplayDocTitle true >>' );
	}
}
