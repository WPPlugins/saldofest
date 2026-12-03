<?php
/**
 * GENERATED FILE - do not edit by hand.
 *
 * Source of truth: typografie.json among the fixtures of the repository.
 * Generator:       generate-shared-constants.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Where a line break must not fall (DIN 5008): between a number and its unit, after a section sign or an article
 * before its number, inside "z. B." - the list the website applies when it builds its pages. `Typografie` applies
 * it to what this plugin prints; this class only carries it.
 */
final class TypografieRegeln {

	/**
	 * The stand-in for the no-break space in every replacement; `Typografie` puts `Money::NBSP` in its place.
	 */
	public const PLATZHALTER = '{NBSP}';

	/**
	 * The rules in order: a PCRE pattern with the u modifier and its replacement.
	 *
	 * @var array<int, array{name: string, muster: string, ersatz: string}>
	 */
	public const REGELN = array(
		array(
			'name'   => 'Zahl und Einheit',
			'muster' => '/(\\d) (€|%|MB|GB|TB|kB|KB|KiB|MiB|GiB|ms|Bit|mm|cm|pt|px|dpi|EUR|Cent|Euro|Prozentpunkte?|Prozent)(?![\\p{L}\\d])/u',
			'ersatz' => '$1{NBSP}$2',
		),
		array(
			'name'   => 'Zahl und Zeit- oder Zähleinheit',
			'muster' => '/(\\d) (?=(?:Tage?n?|Werktage?n?|Wochen?|Monate?n?|Jahre?n?|Stunden?|Minuten?|Sekunden?|Millisekunden?|Byte|Kilobyte|Megabyte|Gigabyte|Terabyte|Shops?|Zeichen|Uhr)(?![\\p{L}\\d]))/u',
			'ersatz' => '$1{NBSP}',
		),
		array(
			'name'   => 'Paragraf und Zahl',
			'muster' => '/(§§?|(?<![\\p{L}\\d_])(?:(?:Art|Abs|Nr|S)\\.|Artikel|Absatz|Nummer|Paragra(?:f|ph)(?:en)?|Sätze|Satz(?! [\\d,.]+\\s?(?:%|Prozent)))) (?=\\d)/u',
			'ersatz' => '$1{NBSP}',
		),
		array(
			'name'   => 'Norm, Gliederung und Nummer',
			'muster' => '/((?<![\\p{L}\\d_])(?:Rz\\.|Rn\\.|Tz\\.|Randnummer|Randziffer|Ziff\\.|Ziffer|Buchst\\.|EN|ISO|DIN|SKR|PHP|ZUGFeRD|XRechnung|Klausel|Anlage|Anhang|Abschnitt|Kapitel)) (?=\\d)/u',
			'ersatz' => '$1{NBSP}',
		),
		array(
			'name'   => 'Gliederung und römische Zahl',
			'muster' => '/((?<![\\p{L}\\d_])(?:Anhang|Anlage)) (?=[IVX]+(?![\\p{L}\\d_]))/u',
			'ersatz' => '$1{NBSP}',
		),
		array(
			'name'   => 'lit. und Buchstabe',
			'muster' => '/((?<![\\p{L}\\d_])(?:lit\\.|Buchst\\.|Buchstaben?)) (?=[a-z](?![\\p{L}\\d_]))/u',
			'ersatz' => '$1{NBSP}',
		),
		array(
			'name'   => 'Abkürzung',
			'muster' => '/((?<![\\p{L}\\d_])z\\.) (B\\.)/u',
			'ersatz' => '$1{NBSP}$2',
		),
		array(
			'name'   => 'Abkürzung',
			'muster' => '/((?<![\\p{L}\\d_])i\\.) (V\\.) (m\\.)/u',
			'ersatz' => '$1{NBSP}$2{NBSP}$3',
		),
	);

	/**
	 * Elements whose content is no reading text: scripts, styles, code, preformatted text and the value of a text
	 * area, which a form would save. Attributes are never reading text either.
	 *
	 * @var array<int, string>
	 */
	public const AUSSER_ELEMENTE = array(
		'script',
		'style',
		'code',
		'pre',
		'textarea',
	);

	/**
	 * Before and after, the same examples the generator runs in ECMAScript - `TypografieTest` runs them here.
	 *
	 * @var array<int, array{0: string, 1: string}>
	 */
	public const PROBEN = array(
		array( 'Starter 19 € netto, 2,99 % und 20 MB', 'Starter 19{NBSP}€ netto, 2,99{NBSP}% und 20{NBSP}MB' ),
		array( '§ 3 Abs. 2 und Art. 28 Abs. 3 DSGVO, §§ 521, 524 BGB, Nr. 2, S. 18', '§{NBSP}3 Abs.{NBSP}2 und Art.{NBSP}28 Abs.{NBSP}3 DSGVO, §§{NBSP}521, 524 BGB, Nr.{NBSP}2, S.{NBSP}18' ),
		array( 'Art. 6 Abs. 1 lit. f DSGVO, z. B. hier, i. V. m. dort', 'Art.{NBSP}6 Abs.{NBSP}1 lit.{NBSP}f DSGVO, z.{NBSP}B. hier, i.{NBSP}V.{NBSP}m. dort' ),
		array( 'nach § 13b UStG zu 19 %, zu 7 %.', 'nach §{NBSP}13b UStG zu 19{NBSP}%, zu 7{NBSP}%.' ),
		array( 'bis 250 € und 14 Tage, 3,3 MB, 5 Shops, bis 12 Uhr, 60 Zeichen, binnen 24 Stunden', 'bis 250{NBSP}€ und 14{NBSP}Tage, 3,3{NBSP}MB, 5{NBSP}Shops, bis 12{NBSP}Uhr, 60{NBSP}Zeichen, binnen 24{NBSP}Stunden' ),
		array( 'GoBD Rz. 21, EN 16931, XRechnung 3.0.2, ZUGFeRD 2.5, PHP 8.1, Anlage 1, Klausel 7.7', 'GoBD Rz.{NBSP}21, EN{NBSP}16931, XRechnung{NBSP}3.0.2, ZUGFeRD{NBSP}2.5, PHP{NBSP}8.1, Anlage{NBSP}1, Klausel{NBSP}7.7' ),
		array( 'eine 20 MBit-Leitung, 2 Tagesgelder, 10 Uhrzeiten, SKR03, DIN A4, BEN 5', 'eine 20 MBit-Leitung, 2 Tagesgelder, 10 Uhrzeiten, SKR03, DIN A4, BEN 5' ),
		array( 'die Zahl 19 endet. Neue Zeile', 'die Zahl 19 endet. Neue Zeile' ),
		array( 'Art. der Leistung, Abs. davor, Nr. A-17', 'Art. der Leistung, Abs. davor, Nr. A-17' ),
		array( 'GNr. 5 Teile, WS. 3 Haltestellen, Elit. f und bz. B. oder Ai. V. m.', 'GNr. 5 Teile, WS. 3 Haltestellen, Elit. f und bz. B. oder Ai. V. m.' ),
		array( '19 %-Satz und 20 %ig', '19{NBSP}%-Satz und 20 %ig' ),
		array( '§ 19 Abs. 1 Satz 2 UStG, § 14 Abs. 4 Satz 1 Nr. 4 UStG, Sätze 1 und 2', '§{NBSP}19 Abs.{NBSP}1 Satz{NBSP}2 UStG, §{NBSP}14 Abs.{NBSP}4 Satz{NBSP}1 Nr.{NBSP}4 UStG, Sätze{NBSP}1 und 2' ),
		array( 'Klausel 7.7 Buchstabe f, Buchstaben a und f, § 4 Nr. 1 Buchst. b UStG', 'Klausel{NBSP}7.7 Buchstabe{NBSP}f, Buchstaben{NBSP}a und f, §{NBSP}4 Nr.{NBSP}1 Buchst.{NBSP}b UStG' ),
		array( 'um 1 Cent, 19 Prozent, ab 100 Euro, 39,00 EUR, 0,05 Prozentpunkte, die 100 Euro-Grenze', 'um 1{NBSP}Cent, 19{NBSP}Prozent, ab 100{NBSP}Euro, 39,00{NBSP}EUR, 0,05{NBSP}Prozentpunkte, die 100{NBSP}Euro-Grenze' ),
		array( 'Artikel 28 Absatz 3 DSGVO, Paragraf 3a UStG, Nummer 4, Ziffer 8.1, Randnummer 12, Rn. 5, Tz. 9', 'Artikel{NBSP}28 Absatz{NBSP}3 DSGVO, Paragraf{NBSP}3a UStG, Nummer{NBSP}4, Ziffer{NBSP}8.1, Randnummer{NBSP}12, Rn.{NBSP}5, Tz.{NBSP}9' ),
		array( 'Abschnitt 14.1 UStAE, Kapitel 21, Anhang 2 des Vertrags, Anhang IV, Anlage II', 'Abschnitt{NBSP}14.1 UStAE, Kapitel{NBSP}21, Anhang{NBSP}2 des Vertrags, Anhang{NBSP}IV, Anlage{NBSP}II' ),
		array( 'bis zu 20 Megabyte in 500 Millisekunden', 'bis zu 20{NBSP}Megabyte in 500{NBSP}Millisekunden' ),
		array( 'mit 64 Bit, höchstens 6 × 2 cm, 20 mm Rand, 20 MiB, 10 pt, 300 dpi, unter 900 px', 'mit 64{NBSP}Bit, höchstens 6 × 2{NBSP}cm, 20{NBSP}mm Rand, 20{NBSP}MiB, 10{NBSP}pt, 300{NBSP}dpi, unter 900{NBSP}px' ),
		array( 'ein 64-Bit-PHP, 2 Bits, 3 cmd, 4 mmol', 'ein 64-Bit-PHP, 2 Bits, 3 cmd, 4 mmol' ),
		array( 'im Buchungssatz 5 steht der Steuersatz 19 %, Umsatz 2026, Rechnungsnummer 42, Artikelnummer 4711', 'im Buchungssatz 5 steht der Steuersatz 19{NBSP}%, Umsatz 2026, Rechnungsnummer 42, Artikelnummer 4711' ),
		array( 'der letzte Satz. 2. Schritt: zum Satz 19 % und beim Satz 7 Prozent', 'der letzte Satz. 2. Schritt: zum Satz 19{NBSP}% und beim Satz 7{NBSP}Prozent' ),
		array( 'Buchstaben und Ziffern, Großbuchstaben A, Buchstabe 3, im Anhang Informationen, Anlage IVa', 'Buchstaben und Ziffern, Großbuchstaben A, Buchstabe 3, im Anhang Informationen, Anlage IVa' ),
		array( '2 Euroländer, 1 Centstück, 19 Prozentsatz, 3 EURO', '2 Euroländer, 1 Centstück, 19 Prozentsatz, 3 EURO' ),
		array( 'zum Teil 3 Tage später, auf dieser Seite 2 Hinweise', 'zum Teil 3{NBSP}Tage später, auf dieser Seite 2 Hinweise' ),
	);
}
