<?php
/**
 * GENERATED FILE - do not edit by hand.
 *
 * Source of truth: fixtures/extf/header-row.txt (caption row) and
 *                  fixtures/datev/buchungsstapel-fields.json (empty-field template);
 *                  fixtures/extf/example-rows.txt is the independent cross-check.
 * Generator:       scripts/generate-shared-constants.mjs
 * A unit test re-derives these values from the fixtures and fails on drift.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * The official 125-column caption row (file line 2) and the empty-field
 * serialization template derived from DATEV's field description: a field of
 * type "Text" writes an empty value as quoted `""`, every other field as
 * bare `;;`. The official example booking rows must agree (Blaupause 5.1).
 */
final class CaptionRow {

	/**
	 * Caption row exactly as published by DATEV (UTF-8 here; encoded to
	 * CP1252 when the file is written).
	 */
	public const ROW = 'Umsatz (ohne Soll/Haben-Kz);Soll/Haben-Kennzeichen;WKZ Umsatz;Kurs;Basis-Umsatz;WKZ Basis-Umsatz;Konto;Gegenkonto (ohne BU-Schlüssel);BU-Schlüssel;Belegdatum;Belegfeld 1;Belegfeld 2;Skonto;Buchungstext;Postensperre;Diverse Adressnummer;Geschäftspartnerbank;Sachverhalt;Zinssperre;Beleglink;Beleginfo - Art 1;Beleginfo - Inhalt 1;Beleginfo - Art 2;Beleginfo - Inhalt 2;Beleginfo - Art 3;Beleginfo - Inhalt 3;Beleginfo - Art 4;Beleginfo - Inhalt 4;Beleginfo - Art 5;Beleginfo - Inhalt 5;Beleginfo - Art 6;Beleginfo - Inhalt 6;Beleginfo - Art 7;Beleginfo - Inhalt 7;Beleginfo - Art 8;Beleginfo - Inhalt 8;KOST1 - Kostenstelle;KOST2 - Kostenstelle;Kost-Menge;EU-Land u. UStID (Bestimmung);EU-Steuersatz (Bestimmung);Abw. Versteuerungsart;Sachverhalt L+L;Funktionsergänzung L+L;BU 49 Hauptfunktionstyp;BU 49 Hauptfunktionsnummer;BU 49 Funktionsergänzung;Zusatzinformation - Art 1;Zusatzinformation- Inhalt 1;Zusatzinformation - Art 2;Zusatzinformation- Inhalt 2;Zusatzinformation - Art 3;Zusatzinformation- Inhalt 3;Zusatzinformation - Art 4;Zusatzinformation- Inhalt 4;Zusatzinformation - Art 5;Zusatzinformation- Inhalt 5;Zusatzinformation - Art 6;Zusatzinformation- Inhalt 6;Zusatzinformation - Art 7;Zusatzinformation- Inhalt 7;Zusatzinformation - Art 8;Zusatzinformation- Inhalt 8;Zusatzinformation - Art 9;Zusatzinformation- Inhalt 9;Zusatzinformation - Art 10;Zusatzinformation- Inhalt 10;Zusatzinformation - Art 11;Zusatzinformation- Inhalt 11;Zusatzinformation - Art 12;Zusatzinformation- Inhalt 12;Zusatzinformation - Art 13;Zusatzinformation- Inhalt 13;Zusatzinformation - Art 14;Zusatzinformation- Inhalt 14;Zusatzinformation - Art 15;Zusatzinformation- Inhalt 15;Zusatzinformation - Art 16;Zusatzinformation- Inhalt 16;Zusatzinformation - Art 17;Zusatzinformation- Inhalt 17;Zusatzinformation - Art 18;Zusatzinformation- Inhalt 18;Zusatzinformation - Art 19;Zusatzinformation- Inhalt 19;Zusatzinformation - Art 20;Zusatzinformation- Inhalt 20;Stück;Gewicht;Zahlweise;Forderungsart;Veranlagungsjahr;Zugeordnete Fälligkeit;Skontotyp;Auftragsnummer;Buchungstyp;USt-Schlüssel (Anzahlungen);EU-Land (Anzahlungen);Sachverhalt L+L (Anzahlungen);EU-Steuersatz (Anzahlungen);Erlöskonto (Anzahlungen);Herkunft-Kz;Buchungs GUID;KOST-Datum;SEPA-Mandatsreferenz;Skontosperre;Gesellschaftername;Beteiligtennummer;Identifikationsnummer;Zeichnernummer;Postensperre bis;Bezeichnung SoBil-Sachverhalt;Kennzeichen SoBil-Buchung;Festschreibung;Leistungsdatum;Datum Zuord. Steuerperiode;Fälligkeit;Generalumkehr (GU);Steuersatz;Land;Abrechnungsreferenz;BVV-Position;EU-Land u. UStID (Ursprung);EU-Steuersatz (Ursprung);Abw. Skontokonto';

	/**
	 * Per-field empty serialization: 'B' = bare empty, 'Q' = quoted empty ("").
	 * Index 0 corresponds to field 1.
	 *
	 * @var string[]
	 */
	public const EMPTY_TEMPLATE = array(
		// Fields 1-25.
		'B',
		'Q',
		'Q',
		'B',
		'B',
		'Q',
		'B',
		'B',
		'Q',
		'B',
		'Q',
		'Q',
		'B',
		'Q',
		'B',
		'Q',
		'B',
		'B',
		'B',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		// Fields 26-50.
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'B',
		'Q',
		'B',
		'Q',
		'B',
		'B',
		'B',
		'B',
		'B',
		'Q',
		'Q',
		'Q',
		// Fields 51-75.
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		// Fields 76-100.
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'Q',
		'B',
		'B',
		'B',
		'Q',
		'B',
		'B',
		'B',
		'Q',
		'Q',
		'B',
		'Q',
		'B',
		'B',
		// Fields 101-125.
		'B',
		'Q',
		'Q',
		'B',
		'Q',
		'B',
		'Q',
		'B',
		'Q',
		'Q',
		'B',
		'Q',
		'B',
		'B',
		'B',
		'B',
		'B',
		'Q',
		'B',
		'Q',
		'Q',
		'B',
		'Q',
		'B',
		'B',
	);
}
