<?php
/**
 * GENERATED - do not edit. Source: fixtures/companion-sheet.json
 * Regenerate: node scripts/generate-shared-constants.mjs
 *
 * Befund 19-1 und A2-10: Zwei Erzeuger, ein Blatt - und sie trugen nicht dasselbe. Das Blatt des Dienstes kannte vier Kontengruppen; fuenf fehlten (innergemeinschaftliche Lieferung, Inland 0 %, Ausfuhr, OSS, sonstiger Erloes), und wo das Plugin den Umsatz JE STEUERSATZ druckt, fuehrte der Dienst eine einzige Zeile 'Umsatz brutto'. Umgekehrt fehlte dem Plugin die Zeile fuer den sonstigen Erloes ebenso. Der Satz ueber die Konventionskonten 1212/1812 und der Import-Hinweis aus 5.12 standen nur im Plugin. Die Kanzlei liest je nach Herkunft ein anderes Blatt - und beim Dienst eines, das die Konten verschweigt, auf denen der steuerfreie Umsatz gelandet ist. Dieselbe Bauart wie fixtures/forbidden-claims.json: eine Quelle, zwei Leser, ein Drift-Laeufer.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Which rows a companion sheet must carry (Blaupause 5.8).
 */
final class CompanionSheet {
	/** Fewest decimals a tax rate is printed with. */
	public const RATE_MIN_DECIMALS = 2;

	/** Most decimals a tax rate is printed with. */
	public const RATE_MAX_DECIMALS = 4;

	/**
	 * Die Ueberschrift der Tabelle je Steuersatz.
	 *
	 * Paket 3 (16.10.2026, DECISIONS [797] 2 und [811], LGP-5156-001, LGP-0285-002, LGP-0292-006): je Steuersatz das Brutto der Zeilen auf Automatikkonten (Bestellungen minus Erstattungen), die Steuer, die DATEV daraus Zeile für Zeile rechnet, die Steuer der Bestellungen laut WooCommerce und die Differenz (DATEV minus Bestellungen, mit Vorzeichen). Gerechnet wird nur im Plugin (Export\SteuerJeSatz, [774] ein Rechner); der Monatsstand trägt alle Sätze (blatt.steuer_je_satz), und beide Blätter zeigen eine Zeile erst ab threshold_cents Unterschied - darunter ist es der Rundungscent, den jede Einzelbuchung auf Automatikkonten erzeugt, und eine Tabelle voller Cent wäre Lärm auf einem Blatt, das eine Seite bleiben soll. Absteigend nach dem Satz, wie der Summenblock.
	 */
	public const TAX_PER_RATE_HEADING = 'Umsatzsteuer je Steuersatz';

	/**
	 * Ihre Spaltenkoepfe: Satz, Brutto, Steuer laut DATEV, Steuer laut Bestellungen, Differenz.
	 *
	 * @var array<int, string>
	 */
	public const TAX_PER_RATE_COLUMNS = array(
		'Steuersatz',
		'Brutto der Zeilen',
		'Steuer laut DATEV',
		'Steuer laut Bestellungen',
		'Differenz',
	);

	/** Ab diesem Unterschied je Satz, in Cent, steht eine Zeile - darunter keine. */
	public const TAX_PER_RATE_THRESHOLD_CENTS = 100;

	/**
	 * Die Ueberschrift der Tabelle je Erloeskonto.
	 *
	 * Paket 3 (17.10.2026, DECISIONS [824], LGP-0206-009, LGP-0223-009, LGP-0428-008): je Gegenkonto der Buchungszeilen - bei OSS je Land und Satz aus den Feldern 40/41 - der Umsatz (Soll), die Erstattungen (Haben), das Netto als Rest und die Umsatzsteuer, wie DATEV sie Zeile für Zeile aus dem Brutto rechnet. Damit stehen innergemeinschaftliche Lieferungen, Ausfuhr und Inland 0 % getrennt, ein OSS-Satz, der zahlengleich mit einem deutschen ist, nicht mehr in dessen Zeile, und die Kanzlei liest Netto und Steuer nach Erstattungen ab, wie die Konten sie nach dem Import zeigen. Gerechnet wird nur im Plugin (Export\ErloeseJeKonto, [774] ein Rechner) aus genau den Zeilen der Datei; der Monatsstand trägt das Ergebnis (blatt.erloese_je_konto), beide Blätter setzen es nur. Die Reihenfolge ist die des Rechners: aufsteigend nach dem Konto, dann Land und Satz. Griechenland steht als EL, wie in Feld 40.
	 */
	public const REVENUE_PER_ACCOUNT_HEADING = 'Erlöse je Konto';

	/**
	 * Ihre Spaltenkoepfe: Konto, Umsatz, Erstattungen, Netto, Umsatzsteuer.
	 *
	 * @var array<int, string>
	 */
	public const REVENUE_PER_ACCOUNT_COLUMNS = array(
		'Konto',
		'Umsatz',
		'Erstattungen',
		'Netto',
		'Umsatzsteuer',
	);

	/**
	 * Der linke Rand beider Blaetter in Millimetern.
	 *
	 * LGP-0224-014 (Paket 3, [821]): Der linke Rand stand nicht im Vertrag, und die Blätter liefen auseinander - das Plugin 20 mm („der deutsche Heftrand ist 20-25 mm“), der Dienst 70 pt = 24,7 mm mit der Begründung, nach DIN 5008 laufe bei 19,8 mm die Lochung in den Text. Gemessen an ISO 838 (Lochmitte 12 ± 1 mm vom Rand, Durchmesser 6 ± 0,5 mm) endet ein Loch spätestens 15,5 mm vom Rand; 20 mm lassen 4,5 mm Luft. DIN 5008 regelt den Geschäftsbrief, nicht ein abgeheftetes Begleitblatt. Beide Blätter lesen den Wert von hier. Dass es 20 mm sind und nicht 24,7: Der Regelfall des Dienstes hatte noch 3 pt frei, und die gut 13 pt Satzbreite tragen die Zeile, die die Zählweise seit LGP-0221-006 länger ist.
	 */
	public const MARGIN_LEFT_MM = 20.0;

	/**
	 * Die Konventionskonten: Nummer => Anbieter, in Vertragsreihenfolge.
	 *
	 * Paket 3 ([821], LGP-5107-021): die Verrechnungskonten, die Saldofest für Stripe und Klarna vorschlägt (Blaupause 5.4: SKR03 1212/1213, SKR04 1812/1813) - eine Konvention, kein Standardkonto, und frei belegbar. Der Satz account_conventions nennt von ihnen genau die, die die Kontenzuordnung des Blattes zeigt, in dieser Reihenfolge; zeigt sie keines, steht er nicht. Beide Blätter lesen die Liste von hier und halten sich an die Fälle darunter.
	 *
	 * @var array<int, string>
	 */
	public const CONVENTION_ACCOUNTS = array(
		1212 => 'Stripe',
		1812 => 'Stripe',
		1213 => 'Klarna',
		1813 => 'Klarna',
	);

	/**
	 * Bank 1 je Kontenrahmen, vierstellig.
	 *
	 * Paket 3 (LGP-0220-016, [824]): Bank 1 je Kontenrahmen, vierstellig - auf einer längeren Sachkontenlänge mit Nullen rechts (DATEV, wie `Prefill::at_length()`). Eine Zeile der Kontenzuordnung auf diesem Konto trägt den Zusatz `bank_eins`, gleich welche Zahlart darauf bucht. Beide Blätter lesen die Nummern von hier und halten sich an die Fälle darunter.
	 *
	 * @var array<string, int>
	 */
	public const BANK_EINS = array(
		'skr03' => 1210,
		'skr04' => 1810,
	);

	/**
	 * Account mapping rows, in sheet order.
	 *
	 * @var array<int, array<string, string>>
	 */
	public const ACCOUNT_ROWS = array(
		/* Je gebuchtem Steuersatz eine Zeile. Der Satz wird nach rate_format formatiert. */
		array(
			'id'        => 'revenue_rate',
			'repeating' => 'revenue_accounts',
			'label'     => 'Erlöse {rate} %',
			'side'      => 'both',
		),
		/* Paket 3 (17.10.2026, DECISIONS [829], LGP-5158-002): Je Steuersatz mit eingetragenem Erlösschmälerungskonto eine Zeile - Erstattungen zu diesem Satz buchen dorthin statt gegen das Erlöskonto (SKR03 8720/8710, SKR04 4720/4710, Automatikkonten des Satzes). Ohne die Zeile sähe die Kanzlei Haben-Buchungen auf einem Konto, das die Zuordnung nicht nennt. side='plugin' ist eine Ansage wie bei turnover_total: Die Einstellungen des Dienstes tragen das Konto heute nicht (WireSettings, pluginSettingsSchema), sein Blatt zeigt die Erstattungen auf dem Konto unter „Erlöse je Konto“. Der Dienst braucht die Zeile genauso, sobald der Draht das Konto trägt. */
		array(
			'id'        => 'revenue_refund_rate',
			'repeating' => 'revenue_refund_accounts',
			'label'     => 'Erlösschmälerungen {rate} % (Erstattungen)',
			'side'      => 'plugin',
		),
		/* 5.5: steuerfreie Lieferung in ein EU-Land an einen Unternehmer. Ohne diese Zeile sieht die Kanzlei nicht, auf welchem Konto der steuerfreie Umsatz liegt - und genau danach fragt sie bei der Umsatzsteuervoranmeldung zuerst. */
		array(
			'id'      => 'zero_rate_eu_b2b',
			'setting' => 'zero_rate_eu_b2b_account',
			'label'   => '0 % — innergemeinschaftliche Lieferung (EU-Geschäftskunden)',
			'side'    => 'both',
		),
		/* K-3: der inlaendische Nullsatz. Ein aelteres Plugin sendet den Schluessel gar nicht; Abwesenheit heisst 'nicht uebermittelt', nie 'geleert'. Befund R-092: Die Beschriftung nannte „z. B. § 12 Abs. 3 UStG“ - einen von vier möglichen Gründen, und die Kanzlei las das Beispiel als Feststellung. Der Grund gehört nicht in die Beschriftung einer Kontozeile, sondern in den Hinweis zero_rate_domestic_reason, der alle vier nennt und sagt, wer sie zuordnet. */
		array(
			'id'      => 'zero_rate_domestic',
			'setting' => 'zero_rate_domestic_account',
			'label'   => '0 % — Inland (steuerfrei oder Nullsatz)',
			'side'    => 'both',
		),
		/* 5.5: steuerfreie Ausfuhrlieferung. */
		array(
			'id'      => 'zero_rate_export',
			'setting' => 'zero_rate_export_account',
			'label'   => '0 % — Ausfuhr Drittland',
			'side'    => 'both',
		),
		/* 5.5: OSS-Umsatz mit auslaendischem Satz und DATEV-Schluessel 240. Ohne die Zeile fehlt der Kanzlei das Konto, aus dem die OSS-Meldung entsteht. */
		array(
			'id'      => 'oss_revenue',
			'setting' => 'oss_revenue_account',
			'label'   => 'OSS-Erlöse (EU-Lieferland, Schlüssel 240)',
			'side'    => 'both',
		),
		/* LGP-0295-001 (16.10.2026): Ein Download, eine Lizenz, ein Online-Kurs an ein Unternehmen im EU-Ausland ist eine sonstige Leistung nach Paragraf 3a Abs. 2 UStG - im Inland nicht steuerbar, Kz 21, in der ZM als sonstige Leistung. Bis zu diesem Tag stand er auf dem igL-Konto. */
		array(
			'id'      => 'zero_rate_eu_service',
			'setting' => 'zero_rate_eu_service_account',
			'label'   => '0 % — sonstige Leistung an EU-Unternehmen (nicht steuerbar, Kz 21)',
			'side'    => 'both',
		),
		/* LGP-0295-001 (16.10.2026): Dieselbe Leistung an einen Kunden ausserhalb der EU ist keine Ausfuhr - es verlaesst kein Gegenstand das Land. Im Inland nicht steuerbar, Kz 45. Bis zu diesem Tag stand sie auf dem Ausfuhrkonto. */
		array(
			'id'      => 'zero_rate_third_country_service',
			'setting' => 'zero_rate_third_country_service_account',
			'label'   => '0 % — sonstige Leistung ins Drittland (nicht steuerbar, Kz 45)',
			'side'    => 'both',
		),
		/* LGP-0295-001 (16.10.2026): Ein E-Book an eine Privatkundin im EU-Ausland ist im OSS eine elektronische Dienstleistung mit DATEV-Schluessel 250, keine Lieferung von Waren (240). Die OSS-Meldung trennt beides; ohne die Zeile fehlt der Kanzlei das Konto dafuer. */
		array(
			'id'      => 'oss_service',
			'setting' => 'oss_service_account',
			'label'   => 'OSS — elektronische Dienstleistungen (Schlüssel 250)',
			'side'    => 'both',
		),
		/* Paket 3 (16.10.2026, DECISIONS [801], LGP-5156-009): Der Verkauf eines Mehrzweck-Gutscheins ist kein Umsatz (Paragraf 3 Abs. 15 UStG) und bucht ohne BU-Schluessel auf dieses Konto; eingeloeste Geschenkkarten und erstattete Gutscheine buchen dagegen. Ohne die Zeile saehe die Kanzlei Buchungen auf einem Konto, das sonst nie aus dem Shop kommt, und wuesste nicht, warum. Vorschlag SKR03 1796 / SKR04 3786. */
		array(
			'id'      => 'voucher',
			'setting' => 'voucher_account',
			'label'   => 'Ausgegebene Mehrzweck-Gutscheine (ohne Steuerschlüssel)',
			'side'    => 'both',
		),
		/* Paket 3 (16.10.2026, DECISIONS [797] 6 und [805], LGP-0301-002): Die Steuer, die ein Shop bei Lieferungen ins Drittland fuer das Zielland erhebt (britische VAT, Schweizer MWST, norwegische MVA), ist kein Erloes der Ausfuhr. Sie bucht ohne BU-Schluessel auf dieses Konto, der Umsatz netto auf das Ausfuhrkonto. Kein Vorschlag: Die Kanzlei ordnet das Konto zu. */
		array(
			'id'      => 'foreign_tax',
			'setting' => 'foreign_tax_account',
			'label'   => 'Ausländische Umsatzsteuer (Drittland, ohne Steuerschlüssel)',
			'side'    => 'both',
		),
		/* Je verwendeter Zahlart eine Zeile. LGP-0402-005 (Paket 3, 17.10.2026, [824]): Zwei Zahlarten mit demselben Namen - „Klarna“ über Stripe und über Mollie, „PayPal“ aus dem Kern und aus Express Checkout - standen als zwei gleiche Zeilen mit zwei Konten da, und die Kanzlei sah nicht, welche Zahlart welches Konto bekommt. Gleiche Namen (ohne Groß- und Kleinschreibung) tragen jetzt ihre technische Kennung dahinter, wie die Einstellungsseite sie zeigt; ein einmaliger Name bleibt, wie er ist. */
		array(
			'id'        => 'payment_gateway',
			'repeating' => 'payment_accounts',
			'label'     => 'Zahlart „{gateway}“',
			'side'      => 'both',
		),
		/* 5.6: die Gegenseite jeder Auszahlung. */
		array(
			'id'      => 'transit',
			'setting' => 'transit_account',
			'label'   => 'Geldtransit',
			'side'    => 'both',
		),
		/* 5.6: der Aufwand, auf dem die Gebuehren der Zahlungsdienstleister landen. Befund P-9-001: NUR auf dem Blatt des Dienstes - das Plugin bucht darauf nie, weil die Gebuehren der kostenpflichtige Abgleich bucht. Auf dem Plugin-Blatt las die Kanzlei ein Gebuehrenkonto und suchte Buchungen, die es nicht geben kann. */
		array(
			'id'      => 'fee',
			'setting' => 'fee_account',
			'label'   => 'Gebühren der Zahlungsdienstleister (Nebenkosten des Geldverkehrs)',
			'side'    => 'service',
		),
		/* 5.6.2: das Konto, auf das eine mit 'book_misc' entschiedene Bewegung bucht. Befund P-9-001: NUR auf dem Blatt des Dienstes - diese Entscheidung gibt es nur dort, und der fruehere Kommentar sagte es bereits ('der Dienst bucht darauf'), waehrend die Zeile auf beiden Blaettern stand. */
		array(
			'id'      => 'misc_revenue',
			'setting' => 'misc_revenue_account',
			'label'   => 'Sonstiger Erlös (entschiedene Zahlungen ohne Bestellung)',
			'side'    => 'service',
		),
	);

	/**
	 * Summary rows, in sheet order.
	 *
	 * @var array<int, array<string, string>>
	 */
	public const SUMMARY_ROWS = array(
		/* Die Zahl, gegen die die Kanzlei den Import zaehlt. */
		array(
			'id'    => 'line_count',
			'label' => 'Buchungszeilen',
			'side'  => 'both',
		),
		/* Befund A1-15: EINE Erstattungszahl je Blatt. Sie zaehlt Erstattungen, nicht Erstattungszeilen - eine Erstattung ueber zwei Steuersaetze ist eine Erstattung. */
		array(
			'id'    => 'orders_refunds',
			'label' => 'Bestellungen / Erstattungen',
			'side'  => 'both',
		),
		/* 5.8 verlangt den Umsatz JE STEUERSATZ. Der Dienst fuehrte eine einzige Summenzeile - aus der die Kanzlei die Aufteilung nicht rekonstruieren kann. Paket 3 ([828], LGP-0206-009, LGP-0223-009, LGP-0428-008): nur noch, wenn das Blatt keine Tabelle „Erlöse je Konto“ trägt. Die Tabelle sagt dasselbe genauer - je Erlöskonto statt je Prozentzahl, also igL, Ausfuhr und Inland 0 % getrennt und ein OSS-Satz nicht in der Inlandszeile, mit Erstattungen, Netto und Steuer -, und beide zusammen druckten im Regelfall jede Inlandszahl zweimal und schoben das Blatt des Dienstes auf eine zweite Seite. Ein Stand von vor [824] trägt keine Tabelle; dann stehen diese Zeilen wie bisher. */
		array(
			'id'        => 'turnover_per_rate',
			'repeating' => 'per_rate',
			'label'     => 'Umsatz brutto {label}',
			'side'      => 'both',
			'condition' => 'revenue_rows_absent',
		),
		/* Befund R-155: Der Block führte den Umsatz je Steuersatz und die Kontrollzahl des Stapels - und die Kanzlei musste die Steuersatzzeilen von Hand addieren, um zu sehen, ob die Kontrollzahl aufgeht. Die Zeile ist die Summe genau der Zeilen darüber, also keine zweite Rechnung, sondern deren Summe. side='plugin' ist eine ANSAGE, kein Urteil: Der Dienst braucht sie genauso, sein Renderer (saas/lib/close/companion-summary.ts) kennt sie aber noch nicht und wirft bei einer unbekannten Zeile - deshalb steht sie zuerst auf der Seite, die sie druckt, statt das Blatt des Dienstes zu zerbrechen. */
		array(
			'id'    => 'turnover_total',
			'label' => 'Umsatz brutto (gesamt)',
			'side'  => 'plugin',
		),
		/* Die Summe, nicht die Anzahl. */
		array(
			'id'    => 'refund_sum',
			'label' => 'Erstattungen',
			'side'  => 'both',
		),
		/* 5.8: Gebuehren je Zahlungsdienstleister. Der lokale Export hat keine Anbieterdaten. */
		array(
			'id'        => 'fees_per_provider',
			'repeating' => 'fees_by_provider',
			'label'     => 'Gebühren {provider}',
			'side'      => 'service',
		),
		/* 5.8: Anzahl der Auszahlungen. Der lokale Export hat keine Anbieterdaten. */
		array(
			'id'    => 'payout_count',
			'label' => 'Gebuchte Auszahlungen (Anzahl)',
			'side'  => 'service',
		),
		/* Befund O-1-006 ([577]): Hier stand „Saldo des Stapels (Soll — Haben)“ mit der Differenz der S- und H-Zeilen - eine Zahl, die kein DATEV-Bildschirm zeigt und die ein Buchhalter als „der Stapel geht nicht auf“ liest. Was die Kanzlei beim Import sieht, sind Summe Soll und Summe Haben, und die sind bei einem Buchungsstapel immer gleich: jede Zeile bucht ihren Umsatz einmal im Soll und einmal im Haben. Die Zahl ist also die Summe aller Umsätze des Stapels - die eine Kontrollzahl, gegen die die Kanzlei den Import prüft (6.2 Nr. 4). */
		array(
			'id'    => 'batch_total',
			'label' => 'Summe Soll = Summe Haben',
			'side'  => 'both',
		),
	);

	/**
	 * Notes with their condition.
	 *
	 * @var array<string, array<string, string>>
	 */
	public const NOTES = array(
		/* 5.8 verlangt die Belegbezeichner-Regel im Klartext. Beide Seiten drucken sie bereits woertlich gleich; sie steht hier, damit das so bleibt. */
		'beleg_rule'                  => array(
			'text'      => 'Belegfeld 1 enthält die Rechnungsnummer, wo Saldofest die Rechnung ausgestellt hat, sonst die Bestellnummer.',
			'side'      => 'both',
			'condition' => 'always',
		),
		/* LGP-2362-001 (Paket 2, Schritt 6.7): Das Blatt versicherte unbedingt „Belegfeld 1 enthält die Rechnungsnummer … sonst die Bestellnummer“ - derselbe Stapel trug in der Gebührenzeile „STGEB0826“ und in den Auszahlungszeilen die Kennung des Anbieters. Für diese Zeilen war die Regel eine falsche Auskunft, und die Kanzlei fand vom Belegfeld nicht zum Beleg (GoBD Rz. 71-72). */
		'beleg_rule_provider'         => array(
			'text'      => 'Gebühren, Auszahlungen und entschiedene Zahlungen tragen in Belegfeld 1 keine Rechnungs- oder Bestellnummer, sondern ein Zeichen des Zahlungsdienstleisters: die Gebührenzeile eines Monats eine Sammelkennung wie „STGEB0826“ (Anbieter, Gebühren, Monat, Jahr), eine Auszahlung ihre Auszahlungskennung, eine entschiedene Zahlung ihre Zahlungskennung. Den Beleg dazu stellt der Zahlungsdienstleister mit seiner Abrechnung.',
			'side'      => 'service',
			'condition' => 'provider_lines_present',
		),
		/* Befund C2-15: Blaupause 5.8 verlangt im Belegabschnitt die Anzahl der Zeilen mit und ohne Rechnungsbild. Der Dienst druckte sie als handgeschriebene Zeile, das Plugin gar nicht - und weil der Vertrag keine Zeile dafuer fuehrte, konnte der Drift-Lauf die Luecke nicht sehen. Die Platzhalter setzt jede Seite selbst ein; der SATZ kommt aus einer Quelle. Befund O-1-011 ([577]): drei Zahlen mit Mittelpunkten („2 · 1 · 1“) las die Kanzlei als Rätsel; der Satz sagt jetzt, wovon die Zahlen der Anteil sind. Befund R-079: Der Kopf nennt ein „Belegbilder-Paket“, diese Zeile zählte „Rechnungsbilder“ - zwei Wörter auf einem Blatt für dieselbe Sache, und die Kanzlei fragt, ob sie zwei Dinge bekommen hat. Auf dem Blatt heißt die Sache „Belegbild“: so heißt die ZIP, so heißt das Feld im DATEV-Belegtransfer. Die Oberfläche des Händlers sagt weiter „Rechnungsbilder“ - sie spricht von seinen Rechnungen, nicht vom Belegtransfer. */
		'beleglink_counts'            => array(
			'text'      => 'Belegbilder: {images} — zu {with} von {total} Buchungszeilen liegt ein Bild vor, zu {without} nicht.',
			'side'      => 'both',
			'condition' => 'always',
		),
		/* 5.8 nennt die Produkt-Konventionen ausdruecklich. Sie standen nur auf dem Blatt des Plugins - und der Dienst ist die Seite, die wirklich auf 1212/1812 bucht. LGP-5107-021 (Paket 3, [821]): Der Satz stand unbedingt da - „Die Konten 1212/1812 (Stripe) und 1213/1813 (Klarna) sind Saldofest-Konventionen“ - direkt unter einer Tabelle, die seit LGP-0206-020 nur die gebuchten Konten zeigt: bei einem Händler mit den Konten seiner Kanzlei (Stripe 1220, Klarna 1230) und bei einem Shop ohne Stripe und Klarna. Zwei Nummern für dasselbe Verrechnungskonto auf einer Seite. Blaupause 5.4 nennt die Konten „Konvention, kein Fakt“, und 5.8 will die verwendeten Konten. Der Satz steht jetzt nur, wenn die Tabelle eines davon zeigt, und nennt nur diese (`convention_accounts`); die Zahl hinter dem Doppelpunkt, damit eine Nummer keine Wortform erzwingt (R-079). */
		'account_conventions'         => array(
			'text'      => 'Konvention von Saldofest in der Bankkonten-Klasse: {konten}.',
			'side'      => 'both',
			'condition' => 'convention_accounts_booked',
		),
		/* Paket 3 (LGP-0220-016, [824]): Der Vorschlag für PayPal, 1210 (SKR03) / 1810 (SKR04), ist im DATEV-Standardkontenrahmen das Konto „Bank 1“ - in vielen Kanzleien schon das Geschäftskonto des Mandanten, auf das die Kontoauszüge buchen. Für Stripe und Klarna nannte das Blatt seine eigenen Nummern ausdrücklich Konventionen, für PayPal nichts; ein unbemerkt übernommener Vorschlag bucht PayPal-Umsätze auf ein echtes Bankkonto. Die Zeile der Kontenzuordnung, die Bank 1 des Kontenrahmens zeigt (`bank_eins`, in jeder Sachkontenlänge: 1210, 12100, …), sagt es selbst - als Zusatz an ihrer Beschriftung, nicht als Absatz darunter: Der Regelfall des Dienst-Blatts hat 3 pt frei, ein Absatz machte ihn zweiseitig. */
		'bank_eins'                   => array(
			'text'      => '{label} (im DATEV-Standardkontenrahmen „Bank 1“)',
			'side'      => 'both',
			'condition' => 'bank_eins_booked',
		),
		/* 5.8 zitiert diesen Satz woertlich. */
		'mapping_changeable'          => array(
			'text'      => 'Alle Zuordnungen sind in Saldofest änderbar.',
			'side'      => 'both',
			'condition' => 'always',
		),
		/* LGP-0416-017 (Paket 3, [805]): Dass die Steuer der Inlandsumsaetze allein ueber die Automatik-Funktion der Erloeskonten entsteht, stand nirgends - Assistent und Einstellungen nannten jede Erloeszeile ueberschreibbar und die Automatik nur beim OSS-Konto. Ein eingetragenes Konto ohne Automatik bucht brutto als Erloes, ohne Umsatzsteuer. Die Kanzlei, die das Blatt liest, ist die Stelle, die es pruefen kann. */
		'automatik'                   => array(
			'text'      => 'Erlöse je Steuersatz buchen ohne BU-Schlüssel, also auf Automatikkonten dieses Satzes.',
			'side'      => 'both',
			'condition' => 'always',
		),
		/* Paket 3 (16.10.2026, DECISIONS [797] 2 und [811], LGP-5156-001, LGP-0285-002, LGP-0292-006): Das Blatt sagte, die Werte von WooCommerce würden übernommen und nicht neu berechnet (bis [801]), und danach nichts mehr über die Steuer - für sie stimmte das nie. Der Stapel trägt je Bestellung und Satz nur das Brutto, DATEV rechnet die Steuer daraus je Zeile, WooCommerce rundet sie je Position; bei Nettopreisen mit vielen Positionen weist die Rechnung mehr Steuer aus, als DATEV bucht (0285-B5a: 130,57 gegen 130,44 €). Der Satz steht auf jedem Blatt, auch ohne Tabelle: Wer Rechnungssteuer und gebuchte Steuer vergleicht, findet Cent und muss wissen, woher sie kommen. Er ist bewusst kurz - eine Zeile; der Regelfall des Dienstes hatte keine zweite mehr frei. */
		'tax_from_lines'              => array(
			'text'      => 'Die Umsatzsteuer errechnet DATEV aus dem Brutto jeder Buchungszeile, WooCommerce rundet sie je Position.',
			'side'      => 'both',
			'condition' => 'always',
		),
		/* Paket 3 (LGP-0206-009, LGP-0223-009, LGP-0428-008, [824]): was die Tabelle „Erlöse je Konto“ zeigt. Der Summenblock nennt den Umsatz je Prozentzahl, brutto und nur aus Bestellungen; die Zahlen, gegen die eine Kanzlei nach dem Import abstimmt - Netto und Steuer je Erlöskonto, nach Erstattungen -, standen nirgends. Der Satz steht nur unter der Tabelle. */
		'revenue_per_account_reading' => array(
			'text'      => 'Je Erlöskonto, wie DATEV es nach dem Import zeigt: Umsatz und Erstattungen brutto, Netto und Umsatzsteuer so, wie DATEV sie Zeile für Zeile aus dem Brutto rechnet – bei OSS je Land und Satz aus Feld 41. Gutscheine und ausländische Steuer sind keine Erlöse und stehen nicht hier.',
			'side'      => 'both',
			'condition' => 'revenue_rows_present',
		),
		/* Paket 3 (16.10.2026, DECISIONS [797] 2 und [811], LGP-5156-001): was die Tabelle „Umsatzsteuer je Steuersatz“ zeigt und was nicht. [797] 2 entscheidet offenlegen statt mit BU 40 korrigieren; ob ein Rundungsunterschied - bei Geschäftskunden mit Nettopreisen ein Mehrausweis der Rechnung - nach § 14c UStG geschuldet ist, ist nicht höchstrichterlich entschieden (UStAE 14.5 Abs. 20, 14c.1; Berichtigungen U4106, U4107). Das entscheidet die Kanzlei, nicht ein Werkzeug. Der Satz steht nur unter der Tabelle: Ohne Zeile gibt es nichts zu lesen, und der Regelfall bleibt eine Seite. LGP-6004-041 (Paket 3, [821]): „beurteilt Ihre Kanzlei“ sprach auf einem Blatt an die Kanzlei den Händler an; der Satz sagt „beurteilen Sie“. */
		'tax_per_rate_reading'        => array(
			'text'      => 'Eine Zeile steht je Steuersatz, sobald die Steuer, die DATEV aus den Buchungszeilen rechnet, um {schwelle} oder mehr von der Steuer der Bestellungen abweicht; die Differenz ist DATEV minus Bestellungen. Ob ein Unterschied nach § 14c UStG geschuldet ist, beurteilen Sie – Saldofest entscheidet darüber nicht.',
			'side'      => 'both',
			'condition' => 'tax_rows_present',
		),
		/* 5.8 verlangt 'bei beigefuegtem Paket der Import-Hinweis aus 5.12'. Er stand nur auf dem Blatt des Plugins. LGP-6004-041 (Paket 3, [821]): Das Blatt spricht die Kanzlei an - „damit Sie beim Buchen wissen“ (findings_voice) -, und dieser Satz sprach zwei Zeilen darüber den Händler an („Alternativ importiert Ihre Kanzlei …“). Er sagt jetzt „importieren Sie“; der Bildschirm des Händlers behält seine eigene Fassung. */
		'package_import_hint'         => array(
			'text'      => 'Zu diesem Lauf gehört ein Belegbilder-Paket: Die ZIP-Datei wird unentpackt über DATEV Belegtransfer verarbeitet, aus einem Verzeichnis, das dort als XML-Schnittstelle eingerichtet ist. Liegt die CSV-Datei auch im Paket, ist sie derselbe Buchungsstapel wie die einzelne; importiert wird er nur einmal. Alternativ importieren Sie weiterhin nur die CSV-Datei — das Paket ist ein Angebot, keine Voraussetzung.',
			'side'      => 'both',
			'condition' => 'package_attached',
		),
		/* Befund A2-10: 5.8 setzt diesen Satz ausdruecklich unter die Bedingung 'wenn 4.12 nicht freigegeben ist'. Der Dienst druckte ihn UNBEDINGT, waehrend deliver.ts das Paket derselben Zustellung anhaengt - eine Zeile, die dem Leser das Gegenteil dessen sagt, was im Umschlag liegt. Befund O-1-010 ([577]): „Ausgangsrechnungen als Bild: im Shop verfügbar“ verstand außerhalb des Codes niemand; der Satz sagt jetzt, was fehlt und was stattdessen als Beleg dient. Befund R-079: „die Buchungen tragen die Rechnungs- bzw. Bestellnummer ALS BELEG“ ist genau der Satz, den eine Betriebsprüfung in vier Jahren zitiert - der Beleg ist das Dokument, die Nummer ist der Verweis darauf. Und der Satz war für den Dienst reserviert, obwohl der lokale Export der Fall ist, in dem er fast immer gilt: Ohne Paket zählte das Blatt nur „0“ und schwieg dazu, während die Kanzlei im Umschlag nach Bildern suchte, die nie dabei waren. Paket 3 ([821]): zwanzig Zeichen kürzer und damit eine Zeile statt zwei - „bzw. Bestellnummer.“ stand allein auf der zweiten. Die Zeile gibt der Zählweise den Platz, die seit LGP-0221-006 das Gegenkonto der Erstattungen nennt; der Regelfall des Dienstes bleibt eine Seite. */
		'invoice_images_not_included' => array(
			'text'      => 'Belegbilder liegen diesem Buchungsstapel nicht bei; Belegfeld 1 verweist auf die Rechnungs- bzw. Bestellnummer.',
			'side'      => 'both',
			'condition' => 'no_package_attached',
		),
		/* Befund G9-23 (Plugin) und LGP-1001-001 (Paket 2, Schritt 6.7): Die Zeile darüber nennt Zahlen und sagt nicht, WO die Bilder liegen. Der Satz stand nur im Plugin, von Hand geschrieben; das Blatt des Dienstes schwieg dazu, während deliver.ts das Paket derselben Zustellung anhängte. Jetzt aus dem Vertrag, mit dem ausgelieferten Dateinamen. */
		'package_location'            => array(
			'text'      => 'Die Bilder liegen in {package}; die Buchungszeile zeigt über das Feld Beleglink (BEDI) darauf.',
			'side'      => 'both',
			'condition' => 'package_attached',
		),
		/* LGP-1000-010 und LGP-0208-016 (Paket 2, Schritt 7.3; Bauplan Z7): Ein Monat über DATEVs Grenzen bekam gar kein Paket, und ein Paket bis 476 MB ging hinaus, obwohl DATEV höchstens 100 MB je Datenpaket empfiehlt. Der Dienst teilt jetzt; jede document.xml nennt nur die Dateien ihres Teils, und der Stapel liegt daneben (DATEV-Dok. 1005516: „Die CSV-Datei kann als Einzeldatei bereitgestellt werden“). Nur im Dienst: Das Plugin baut sein Paket auf dem Rechner des Händlers und lehnt über den harten Grenzen weiter ab. */
		'package_parts'               => array(
			'text'      => 'Die Bilder liegen in {count} Teilen ({first} bis {last}), weil DATEV höchstens 100 MB je Datenpaket empfiehlt; die Buchungszeile zeigt über das Feld Beleglink (BEDI) darauf. Übertragen Sie jeden Teil für sich über DATEV Belegtransfer – der Buchungsstapel liegt als eigene Datei bei und gehört in keinen Teil.',
			'side'      => 'service',
			'condition' => 'package_split',
		),
		/* Befund R-155: Die Zeile heißt seit [577]/O-1-006 richtig - was sie bedeutet, stand aber nur im Quelltextkommentar. Eine Kontrollzahl, die niemand erklärt, ist eine Zahl, gegen die niemand prüft; und in vier Jahren muss aus dem Blatt hervorgehen, was in ihr steckt. */
		'batch_total_reading'         => array(
			'text'      => 'Die Zeile „Summe Soll = Summe Haben“ ist die Kontrollzahl des Imports: Jede Buchungszeile steht einmal im Soll und einmal im Haben, deshalb sind beide Summen gleich. Sie enthält jede Buchungszeile dieses Stapels – Umsätze und Erstattungen, und wo der Stapel sie trägt, auch Gebühren, Auszahlungen und entschiedene Zahlungen.',
			'side'      => 'both',
			'condition' => 'always',
		),
		/* Befund R-015: Die gelben Befunde werden wörtlich übernommen, und sie sind für den Bildschirm des Händlers geschrieben: „besprechen Sie diesen Fall mit Ihrer Kanzlei“, „Lassen Sie von Ihrer Kanzlei prüfen“, „Setzen Sie bezahlte Bestellungen in WooCommerce auf Abgeschlossen“. Auf einem Blatt, das die Kanzlei liest, schickt das erste sie zu sich selbst und das dritte an einen Bildschirm, den sie nicht hat. Jeden Prüflistensatz in zwei Stimmen zu pflegen hieße, hundert Sätze zu verdoppeln und beide auseinanderlaufen zu lassen - das Blatt sagt stattdessen EINMAL, wessen Stimme da spricht. LGP-0301-012 ([818]): Der Satz endete mit „damit Sie beim Buchen wissen, was offen ist“, und die Überschrift hieß „Offene Punkte aus der Prüfliste“ - über Sätzen wie G5 („das ist normal“) und G23 („Zu tun ist nichts“). Die Überschrift heißt jetzt „Meldungen der Prüfliste“, und der Satz sagt, was wahr ist: Manche betreffen eine Buchung, andere erklären nur. Die Prüfliste stellt die erklärenden zuletzt (`gelb_folge` im Regelkatalog). */
		'findings_voice'              => array(
			'text'      => 'Die folgenden Punkte hat die Prüfliste vor dem Export gemeldet. Sie sind an den Händler gerichtet und haben den Export nicht blockiert; manche betreffen eine Buchung, andere erklären nur.',
			'side'      => 'both',
			'condition' => 'findings_present',
		),
		/* LGP-0206-016 und LGP-5005-009 (Paket 3, [821]): Der Satz stand zweimal als Literal - in Companion.php und in companion.ts -, außerhalb dieses Vertrags, und auf der Seite des Plugins hielt ihn keine Probe; sein Wegfall entkam dem Mutationslauf. Und er nannte den Stapel „Buchungsvorschläge“: In DATEV ist ein Buchungsvorschlag etwas, das die Kanzlei prüft, ändert und dann bucht - geliefert wird der Stapel ab Werk festgeschrieben (Kopffeld 21 und Spalte 114 = 1, [223]); einzelne Zeilen lassen sich nach der Verarbeitung nur per Generalumkehr berichtigen. Der Satz sagt jetzt, was entsteht. Die Abgrenzung zur Steuerberatung (Blaupause 3, fixtures/claims/scope-limits.json) bleibt wörtlich. */
		'footer'                      => array(
			'text'      => 'Saldofest erstellt den Buchungsstapel nach dokumentierten Konventionen; die steuerliche Würdigung obliegt dem Steuerberater. Ein späterer Lauf ersetzt frühere desselben Monats — den früheren löschen oder per Generalumkehr stornieren.',
			'side'      => 'both',
			'condition' => 'always',
		),
	);

	/**
	 * A tax rate as a MACHINE reads it back: dot as the separator, always
	 * RATE_MAX_DECIMALS digits (Befund A22b-03).
	 *
	 * Das Formularfeld der Einstellungen und des Assistenten schrieb den Satz
	 * mit (string) (float), und das folgt der ini-Direktive precision des
	 * Wirts: Unter precision=6 wird aus einem krummen Satz eine
	 * Exponentialschreibweise, die floatval beim Zurueckschicken nicht mehr
	 * trifft. number_format mit ausgeschriebener Stellenzahl beachtet
	 * precision nicht.
	 *
	 * Zwei Formen, eine Quelle: format_rate schreibt den Satz fuer MENSCHEN
	 * (deutsches Komma, gekuerzte Nullen), diese hier fuer eine MASCHINE.
	 * Beide kennen dieselbe Stellenzahl, und beide stehen hier.
	 *
	 * @param float $rate Percentage, e.g. 19.0.
	 */
	public static function rate_value( float $rate ): string {
		return number_format( $rate, self::RATE_MAX_DECIMALS, '.', '' );
	}

	/**
	 * A tax rate as the sheet prints it: at least two decimals, at most four,
	 * comma as the separator. Two rates that differ must not print alike.
	 *
	 * @param float $rate Percentage, e.g. 19.0.
	 */
	public static function format_rate( float $rate ): string {
		$text                 = number_format( $rate, self::RATE_MAX_DECIMALS, '.', '' );
		[ $whole, $fraction ] = explode( '.', $text );
		$length               = strlen( $fraction );
		while ( $length > self::RATE_MIN_DECIMALS && '0' === substr( $fraction, -1 ) ) {
			$fraction = substr( $fraction, 0, -1 );
			--$length;
		}
		return $whole . ',' . $fraction;
	}

	/**
	 * The account rows this sheet carries, in contract order.
	 *
	 * Paket 2, Schritt 6.7 (LGP-0206-020): with `$used`, only the accounts the batch books on - blueprint 5.8 and the
	 * contract ("one row per payment method used"). Without it, every account the settings name.
	 *
	 * @param array<string, mixed> $settings Account mapping.
	 * @param string               $side     'plugin' or 'service'.
	 * @param array<int, int>|null $used     The accounts the batch books on, or null for all.
	 * @return array<int, array{label: string, account: int}>
	 */
	public static function account_rows( array $settings, string $side, ?array $used = null ): array {
		$out = array();
		foreach ( self::ACCOUNT_ROWS as $row ) {
			if ( 'both' !== $row['side'] && $side !== $row['side'] ) {
				continue;
			}
			if ( 'revenue_accounts' === ( $row['repeating'] ?? '' ) ) {
				foreach ( (array) ( $settings['revenue_accounts'] ?? array() ) as $entry ) {
					$out[] = array(
						'label'   => str_replace( '{rate}', self::format_rate( (float) $entry['rate'] ), $row['label'] ),
						'account' => (int) $entry['account'],
					);
				}
				continue;
			}
			if ( 'revenue_refund_accounts' === ( $row['repeating'] ?? '' ) ) {
				// Paket 3 (LGP-5158-002, [829]): je Satz mit Erloesschmaelerungskonto eine Zeile, ohne keines.
				foreach ( (array) ( $settings['revenue_accounts'] ?? array() ) as $entry ) {
					if ( null === ( $entry['refund_account'] ?? null ) || '' === $entry['refund_account'] ) {
						continue;
					}
					$out[] = array(
						'label'   => str_replace( '{rate}', self::format_rate( (float) $entry['rate'] ), $row['label'] ),
						'account' => (int) $entry['refund_account'],
					);
				}
				continue;
			}
			if ( 'payment_accounts' === ( $row['repeating'] ?? '' ) ) {
				$entries = array_values( (array) ( $settings['payment_accounts'] ?? array() ) );
				$names   = array();
				foreach ( $entries as $entry ) {
					// Befund 6-12: the name the shop gives a payment method,
					// falling back to its technical id. One rule, and the
					// TypeScript twin implements the same one.
					$title   = trim( (string) ( $entry['title'] ?? '' ) );
					$names[] = '' !== $title ? $title : (string) $entry['gateway_id'];
				}
				// LGP-0402-005 (Paket 3, [824]): Zwei Zahlarten mit demselben Namen - „Klarna“ ueber Stripe und ueber Mollie -
				// stehen mit ihrer technischen Kennung dahinter; sonst liest die Kanzlei zwei gleiche Zeilen mit zwei Konten.
				$count = array_count_values( array_map( static fn ( string $name ): string => mb_strtolower( $name, 'UTF-8' ), $names ) );
				foreach ( $entries as $i => $entry ) {
					$id    = (string) $entry['gateway_id'];
					$twice = $count[ mb_strtolower( $names[ $i ], 'UTF-8' ) ] > 1 && $names[ $i ] !== $id;
					$out[] = array(
						'label'   => str_replace( '{gateway}', $names[ $i ], $row['label'] ) . ( $twice ? ' (' . $id . ')' : '' ),
						'account' => (int) $entry['account'],
					);
				}
				continue;
			}
			$account = $settings[ $row['setting'] ] ?? null;
			if ( null === $account ) {
				continue;
			}
			$out[] = array(
				'label'   => $row['label'],
				'account' => (int) $account,
			);
		}
		if ( null === $used ) {
			return $out;
		}
		return array_values( array_filter( $out, static fn ( array $row ): bool => in_array( $row['account'], $used, true ) ) );
	}

	/**
	 * One note's text.
	 *
	 * @param string $id Note id.
	 * @throws \InvalidArgumentException When the note id is unknown.
	 */
	public static function note( string $id ): string {
		if ( ! isset( self::NOTES[ $id ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- programmer-facing: $id is a literal from this file's own NOTES table, never a request value, and this class carries no WordPress at all - esc_html() would give a pure copy table a WordPress dependency it does not have. The message reaches the event log, never a screen (Guard::fail, Befund 6-6).
			throw new \InvalidArgumentException( "Unknown companion note: {$id}" );
		}
		return self::NOTES[ $id ]['text'];
	}
}
