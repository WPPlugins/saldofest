<?php
/**
 * GENERATED FILE - do not edit by hand.
 *
 * Source of truth: diagnose-inhalt.json among the claims of the repository.
 * Generator:       generate-shared-constants.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * What the diagnose file contains, in words - the same list the contact page
 * of the website prints.
 */
final class DiagnoseInhalt {

	/**
	 * One phrase per group of keys of the diagnose file, in order.
	 *
	 * @return array<int, string>
	 */
	public static function teile(): array {
		return array(
			__( 'die Versionen von Plugin, WordPress, WooCommerce und PHP', 'saldofest' ),
			__( 'die Zahlarten des Shops und ob sie eingeschaltet sind', 'saldofest' ),
			__( 'Ihren Kontenrahmen und Ihre Kontenzuordnung', 'saldofest' ),
			__( 'die Sachkontenlänge, die Festschreibung und ob Berater- und Mandantennummer noch Platzhalter sind (nie die Nummern selbst)', 'saldofest' ),
			__( 'Zeitpunkt der Erstellung und Zeitzone des Shops', 'saldofest' ),
			__( 'die Zahl der Bestellungen seit einem Stichtag, ohne die Bestellungen selbst', 'saldofest' ),
			__( 'Einstellungen des Shops wie Bestelltabellen, Rechnungsmodul, Kleinunternehmerregelung und Sprache', 'saldofest' ),
			__( 'den Zustand von Zwischenspeicher, Upload-Ordner, Zeitplan und Datenbanktabellen', 'saldofest' ),
			__( 'den Zustand der Verbindung zur Saldofest-App und ihre Meldungen zu den Monaten', 'saldofest' ),
			__( 'die Fehler und Warnungen des Ereignisprotokolls, je Art zusammengefasst', 'saldofest' ),
		);
	}
}
