<?php
/**
 * German texts for the failures the line pipeline raises (Befund I-3).
 *
 * The pipeline is pure and knows neither WordPress nor the user: it raises a
 * stable code plus the facts. Until now the checklist and the export preview
 * simply printed the exception message, so a blocked merchant read
 * "Fuer den Steuersatz 19.00 % ist kein Erloeskonto hinterlegt." - without
 * umlauts, with a decimal point, untranslatable, and without a word about
 * where the account would be entered. That reads like a program error, not
 * like an instruction.
 *
 * The exemplary wording already existed in the twin on the server
 * (saas/lib/close/run.ts): what is missing, what follows from it, and where
 * it is entered.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

use Saldofest\Export\CompanionSheet;
use Saldofest\Extf\ExtfException;
use Saldofest\Extf\InvalidHeader;
use Saldofest\Extf\PipelineException;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a PipelineException onto the sentence the merchant reads.
 */
final class PipelineMessages {

	/**
	 * The F-S09 text (5.6.3): the user never sees the arithmetic. The
	 * technical detail goes to Log and into the diagnose file.
	 */
	public static function invariant_text(): string {
		return __( 'Der Export wurde angehalten, weil eine interne Kontrollrechnung nicht aufging. Es wurde bewusst keine Datei erzeugt. Senden Sie uns die Diagnosedatei aus Hilfe & Diagnose — wir prüfen den Fall.', 'saldofest' );
	}

	/**
	 * The sentence for one pipeline failure.
	 *
	 * @param PipelineException $error The failure.
	 */
	public static function text( PipelineException $error ): string {
		$context = $error->sf_context;
		// Paket 3 (LGP-0286-011, [805]): ein Sondergebiet heisst im Satz, wie es heisst - „Kanarische Inseln (ES)“,
		// nicht „ES-CN“. Ein Land bleibt sein Kuerzel.
		$country = \Saldofest\Extf\EuCountries::gebiet_name( trim( (string) ( $context['country'] ?? '' ) ) );
		switch ( $error->sf_code ) {
			case 'payment_account_missing':
				// Befund A7-2: an order WITHOUT a gateway is not a broken
				// order, it is an ordinary one - created in the backend, or
				// paid in full by a voucher. The old sentence named it with an
				// empty pair of quotation marks and sent the merchant looking
				// for a payment method that does not exist.
				if ( '' === trim( (string) ( $context['gateway_id'] ?? 'x' ) ) ) {
					// LGP-6007-033: Hier stand als Beispiel „oder solche, die
					// ein Gutschein vollständig deckt“ - eine solche Bestellung
					// kostet 0,00 €, bucht keine Zeile und kann diesen Satz nie
					// auslösen. Eine ganz mit Geschenkkarte bezahlte kann es
					// ([801]).
					return __( 'Es gibt Bestellungen ohne Zahlart — im Bestellbereich angelegte etwa, oder ganz mit einer Geschenkkarte bezahlte. Ohne ein Konto dafür lässt sich keine davon buchen, deshalb ist der ganze Monat blockiert. Tragen Sie das Konto ein, auf dem dieses Geld tatsächlich eingegangen ist. → Einstellungen · Zahlarten', 'saldofest' );
				}
				return sprintf(
					/* translators: %s: payment method title */
					__( 'Für die Zahlart „%s“ ist kein Konto hinterlegt. Ohne dieses Konto lässt sich keine Bestellung dieser Zahlart buchen, deshalb ist der ganze Monat blockiert. → Einstellungen · Zahlarten', 'saldofest' ),
					(string) ( $context['title'] ?? '' )
				);

			/*
			 * BEFUND G3-04: DREI VON FUENF R1-SAETZEN SAGTEN NUR, WAS FEHLT.
			 *
			 * Auf dem Bildschirm steht der Satz OHNE sein Ziel-Ende - der
			 * Beheben-Knopf steht daneben, also streicht
			 * `Cp1252::without_destination()` das „→ Einstellungen · …".
			 * Uebrig blieb: „Fuer den Steuersatz 19,00 % ist kein Erloeskonto
			 * hinterlegt." Eine Feststellung, kein Wort darueber, warum der
			 * GANZE MONAT deshalb steht. Der haeufigste rote Fall ueberhaupt -
			 * ein neuer Steuersatz im Shop - las sich wie eine Fehlermeldung
			 * statt wie ein Auftrag.
			 *
			 * Das Geschwister zwei Zweige darueber konnte es seit jeher:
			 * „Ohne es laesst sich keine Bestellung dieser Zahlart buchen."
			 *
			 * Alle fuenf bekommen denselben Halbsatz, nicht nur die drei aus
			 * dem Bericht: Auch „Ihre Kanzlei nennt Ihnen das Konto" sagt
			 * zwar, WEN man fragt, aber nicht, warum der Monat steht.
			 * `PruefsatzSagtWasFolgtTest` haelt die Regel ueber alle Zweige.
			 */
			case 'revenue_account_missing_rate':
				return sprintf(
					/* translators: %s: tax rate */
					__( 'Für den Steuersatz %s %% ist kein Erlöskonto hinterlegt. Ohne dieses Konto lässt sich kein Umsatz zu diesem Steuersatz buchen, deshalb ist der ganze Monat blockiert. Ihre Kanzlei nennt Ihnen das Konto. → Einstellungen · Erlöskonten', 'saldofest' ),
					// Befund 19-1: one rule for how a tax rate is written.
					CompanionSheet::format_rate( (float) ( $context['rate'] ?? 0.0 ) )
				);
			case 'revenue_account_missing_igl':
				return __( 'Für innergemeinschaftliche Lieferungen (0 %, EU-Geschäftskunden) ist kein Erlöskonto hinterlegt. Ohne dieses Konto lässt sich keine dieser Lieferungen buchen, deshalb ist der ganze Monat blockiert. Ihre Kanzlei nennt Ihnen das Konto. → Einstellungen · Erlöskonten', 'saldofest' );
			case 'revenue_account_missing_export':
				return sprintf(
					/* translators: %s: destination country */
					__( 'Für steuerfreie Ausfuhren in Drittländer (0 %%, Lieferland %s) ist kein Erlöskonto hinterlegt. Ohne dieses Konto lässt sich keine dieser Ausfuhren buchen, deshalb ist der ganze Monat blockiert. Ihre Kanzlei nennt Ihnen das Konto für Ausfuhrlieferungen. → Einstellungen · Erlöskonten', 'saldofest' ),
					$country
				);
			case 'revenue_account_missing_oss':
				return sprintf(
					/* translators: %s: destination country */
					__( 'Für OSS-Bestellungen (ausländischer EU-Steuersatz, Lieferland %s) ist kein Erlöskonto hinterlegt. Ohne dieses Konto lässt sich keine dieser Bestellungen buchen, deshalb ist der ganze Monat blockiert. Es muss ein Konto sein, auf dem DATEV die Steuer nicht selbst errechnet (ohne Automatik-Funktion) — stimmen Sie es mit Ihrer Kanzlei ab. → Einstellungen · Erlöskonten', 'saldofest' ),
					$country
				);

			/*
			 * LGP-0295-001: drei Ursachen mehr, drei Saetze mehr. Eine Bestellung
			 * nur aus virtuellen oder herunterladbaren Artikeln ist eine
			 * sonstige Leistung - der Satz sagt, woran Saldofest das erkennt,
			 * damit ein Haendler mit einem falsch markierten Produkt weiss, wo
			 * er nachsehen muss.
			 */
			case 'revenue_account_missing_eu_service':
				return sprintf(
					/* translators: %s: destination country */
					__( 'Für sonstige Leistungen an Unternehmen im EU-Ausland (0 %%, nicht steuerbar, Lieferland %s) ist kein Erlöskonto hinterlegt. Ohne dieses Konto lässt sich keine dieser Bestellungen buchen, deshalb ist der ganze Monat blockiert. Saldofest zählt eine Bestellung dazu, wenn jeder Artikel virtuell oder herunterladbar ist — Downloads, Lizenzen, Online-Kurse. Der Vorschlag ist das Konto für im anderen EU-Land steuerpflichtige sonstige Leistungen; stimmen Sie es mit Ihrer Kanzlei ab. → Einstellungen · Erlöskonten', 'saldofest' ),
					'' !== $country ? $country : __( 'ohne Angabe', 'saldofest' )
				);
			case 'revenue_account_missing_third_country_service':
				return sprintf(
					/* translators: %s: destination country */
					__( 'Für sonstige Leistungen ins Drittland (0 %%, nicht steuerbar, Lieferland %s) ist kein Erlöskonto hinterlegt. Ohne dieses Konto lässt sich keine dieser Bestellungen buchen, deshalb ist der ganze Monat blockiert. Saldofest zählt eine Bestellung dazu, wenn jeder Artikel virtuell oder herunterladbar ist — Downloads, Lizenzen, Online-Kurse; eine Ausfuhr ist das nicht. Stimmen Sie das Konto mit Ihrer Kanzlei ab. → Einstellungen · Erlöskonten', 'saldofest' ),
					'' !== $country ? $country : __( 'ohne Angabe', 'saldofest' )
				);
			case 'revenue_account_missing_oss_service':
				return sprintf(
					/* translators: %s: destination country */
					__( 'Für OSS-Bestellungen elektronischer Dienstleistungen (ausländischer EU-Steuersatz, Lieferland %s, Buchungsschlüssel 250) ist kein Erlöskonto hinterlegt. Ohne dieses Konto lässt sich keine dieser Bestellungen buchen, deshalb ist der ganze Monat blockiert. Saldofest zählt eine Bestellung dazu, wenn jeder Artikel virtuell oder herunterladbar ist — E-Books, Downloads, Online-Kurse. Es muss ein Konto sein, auf dem DATEV die Steuer nicht selbst errechnet (ohne Automatik-Funktion) — stimmen Sie es mit Ihrer Kanzlei ab. → Einstellungen · Erlöskonten', 'saldofest' ),
					'' !== $country ? $country : __( 'ohne Angabe', 'saldofest' )
				);

			/*
			 * Paket 3 (DECISIONS [801], LGP-5156-009): das Konto fuer ausgegebene
			 * Mehrzweck-Gutscheine. Kein Erloeskonto - der Satz sagt, warum es
			 * gebraucht wird, damit niemand ein Erloeskonto eintraegt.
			 */
			case 'voucher_account_missing':
				return __( 'Für verkaufte Mehrzweck-Gutscheine (Geschenkgutscheine, die im ganzen Sortiment einlösbar sind) ist kein Gutscheinkonto hinterlegt. Ohne dieses Konto lässt sich keine dieser Bestellungen buchen, deshalb ist der ganze Monat blockiert. Der Verkauf eines solchen Gutscheins ist kein Umsatz: Er bucht ohne Steuerschlüssel auf dieses Konto, und eine eingelöste Geschenkkarte bucht dagegen. Der Vorschlag ist das DATEV-Konto „Ausgegebene Geschenkgutscheine“ — stimmen Sie es mit Ihrer Kanzlei ab. → Einstellungen · Erlöskonten', 'saldofest' );

			/*
			 * Paket 3 ([797] 6, [805], LGP-0301-002): Bis hierher verlangte R1 fuer britische, Schweizer oder norwegische
			 * Steuer „ein Erloeskonto fuer den Steuersatz 20,00 %“ - eine Zeile, die das Formular gar nicht anbot. Der Satz
			 * sagt jetzt, was gebucht wird und welches Konto fehlt.
			 */
			case 'foreign_tax_account_missing':
				return sprintf(
					/* translators: %s: destination country */
					__( 'Für ausländische Umsatzsteuer auf Lieferungen ins Drittland (Lieferland %s) ist kein Konto hinterlegt. Ohne dieses Konto lässt sich keine dieser Bestellungen buchen, deshalb ist der ganze Monat blockiert. Im Buchungsstapel steht der Umsatz netto als steuerfreie Ausfuhr und die Steuer des Ziellands — britische VAT, Schweizer MWST, norwegische MVA — ohne Steuerschlüssel auf diesem Konto. Ihre Kanzlei nennt Ihnen das Konto. → Einstellungen · Erlöskonten', 'saldofest' ),
					'' !== $country ? $country : __( 'ohne Angabe', 'saldofest' )
				);

			/*
			 * Paket 3 (LGP-0205-017, [805]): die Steuer eines anderen Staats auf einer Lieferung, die dort nicht ankommt.
			 * Bis hierher hiess das „fuer den Steuersatz 20,00 % ist kein Erloeskonto hinterlegt“ - und wer der Kanzlei
			 * folgte und eines eintrug, buchte jede oesterreichische OSS-Bestellung danach als Inlandsumsatz.
			 */
			case 'steuerland_abweichend':
				return sprintf(
					/* translators: 1: order number, 2: destination, 3: tax rate, 4: country of the tax rate */
					__( 'Bestellung %1$s wird nach %2$s geliefert, trägt aber den Steuersatz %3$s %% von %4$s. Meist berechnet der Shop die Steuer nach der Rechnungsanschrift (unter WooCommerce · Einstellungen · Steuer: „Steuer berechnen auf Basis von“) — bei Waren zählt, wohin sie geliefert werden. Welche Steuer hier geschuldet ist, kann Saldofest nicht entscheiden, deshalb ist der Monat blockiert. Klären Sie mit Ihrer Kanzlei, wie die Bestellung zu berichtigen ist, und stellen Sie die Berechnung auf die Lieferanschrift um.', 'saldofest' ),
					(string) ( $context['order_number'] ?? '' ),
					'' !== $country ? $country : __( 'ohne Angabe', 'saldofest' ),
					CompanionSheet::format_rate( (float) ( $context['rate'] ?? 0.0 ) ),
					(string) ( $context['rate_country'] ?? '' )
				);
			case 'revenue_account_missing_zero':
				return sprintf(
					/* translators: %s: destination country, or a placeholder when none was given */
					__( 'Für den Steuersatz 0 %% (Lieferland %s) ist kein Erlöskonto hinterlegt. Ohne dieses Konto lässt sich kein Umsatz zu diesem Steuersatz buchen, deshalb ist der ganze Monat blockiert. Ihre Kanzlei nennt Ihnen das Konto. → Einstellungen · Erlöskonten', 'saldofest' ),
					'' !== $country ? $country : __( 'ohne Angabe', 'saldofest' )
				);
			case 'unreadable_amount':
				// Befund A1-08: `Money::to_cents` refuses a value that is not a
				// decimal amount, and that is right. What was missing is the
				// order number - without it the merchant has a dead export tab
				// and nothing to look at.
				return sprintf(
					/* translators: %s: order number */
					__( 'Bestellung %s enthält einen Betrag, den Saldofest nicht lesen kann. Solange er so in der Bestellung steht, lässt sich der Monat nicht buchen — es wurde bewusst nichts erzeugt. Öffnen Sie die Bestellung und prüfen Sie die Beträge.', 'saldofest' ),
					(string) ( $context['order_number'] ?? '' )
				);
			case 'unreadable_refund_amount':
				// LGP-0223-006: dieselbe Lage an einer Erstattung, deren
				// Bestellung geloescht ist. Oeffnen laesst sich dann nichts -
				// „Öffnen Sie die Bestellung“ waere ein Rat ins Leere.
				return sprintf(
					/* translators: 1: refund id, 2: id of the deleted order */
					__( 'Eine Erstattung (Kennung %1$s) zu einer gelöschten Bestellung (Kennung %2$s) enthält einen Betrag, den Saldofest nicht lesen kann. Solange sie so gespeichert ist, lässt sich der Monat nicht buchen — es wurde bewusst nichts erzeugt. In WooCommerce lässt sie sich nicht mehr öffnen: Senden Sie uns die Diagnosedatei aus Hilfe & Diagnose, wir helfen beim Bereinigen.', 'saldofest' ),
					(string) ( $context['woo_refund_id'] ?? '' ),
					(string) ( $context['parent_order_id'] ?? '' )
				);
			case 'invariant_violation':
				return self::invariant_text();
			default:
				return __( 'Der Export wurde angehalten. Senden Sie uns die Diagnosedatei aus Hilfe & Diagnose — wir prüfen den Fall.', 'saldofest' );
		}
	}

	/**
	 * The sentence for ANY rejection the EXTF layer raises (Befund A1-12).
	 *
	 * `ExportActions` used to catch the shared base class and answer with
	 * `invariant_text()` for every one of them: "eine interne Kontrollrechnung
	 * ist nicht aufgegangen" — for a Beraternummer outside its range, for a
	 * Wirtschaftsjahr that does not start on 1 January, for a Belegfeld with a
	 * forbidden character. Sixteen line rules and nine header rules, one
	 * sentence, and none of them is a control calculation.
	 *
	 * The base class has carried `sf_code` and `sf_context` on every subclass
	 * since Befund A3-8; exactly ONE throw site used it. All of them do now,
	 * and this is where the code becomes a sentence (F-P16).
	 *
	 * @param ExtfException $error The rejection.
	 */
	public static function for_error( ExtfException $error ): string {
		if ( $error instanceof PipelineException ) {
			return self::text( $error );
		}
		if ( $error instanceof InvalidHeader ) {
			return self::header_text( $error );
		}
		return self::line_text( $error );
	}

	/**
	 * A header setting the DATEV format does not accept (F-P16).
	 *
	 * These are the ones the merchant can fix himself, and the sentence says
	 * where: most values come from Einstellungen · Kanzleidaten, the lock flag
	 * from Einstellungen · Export, and the fiscal year from no screen at all
	 * (LGP-6011-010).
	 *
	 * @param InvalidHeader $error The rejection.
	 */
	private static function header_text( InvalidHeader $error ): string {
		// Keyed on the CONTEXT, not on the code: `sf_code` is the shared
		// contract with the TypeScript writer (fixtures/extf/error-cases.json
		// holds both languages to it), and a per-rule code here would have
		// been a second meaning for a field that already has one.
		$value = (string) ( $error->sf_context['value'] ?? '' );
		switch ( (string) ( $error->sf_context['setting'] ?? '' ) ) {
			case 'consultant_number':
				return sprintf(
					/* translators: %s: the configured consultant number */
					__( 'Die Beraternummer muss zwischen 1001 und 9999999 liegen; eingetragen ist %s. Mit einer anderen Nummer nimmt DATEV die Datei nicht an, deshalb wurde nichts erzeugt. → Einstellungen · Kanzleidaten', 'saldofest' ),
					$value
				);
			case 'client_number':
				return sprintf(
					/* translators: %s: the configured client number */
					__( 'Die Mandantennummer muss zwischen 1 und 99999 liegen; eingetragen ist %s. Mit einer anderen Nummer nimmt DATEV die Datei nicht an, deshalb wurde nichts erzeugt. → Einstellungen · Kanzleidaten', 'saldofest' ),
					$value
				);
			case 'account_length':
				return sprintf(
					/* translators: %s: the configured account length */
					__( 'Die Sachkontenlänge muss zwischen 4 und 8 Stellen liegen; eingestellt sind %s. Mit einer anderen Länge nimmt DATEV die Datei nicht an, deshalb wurde nichts erzeugt. Ihre Kanzlei nennt Ihnen die richtige Länge. → Einstellungen · Kanzleidaten', 'saldofest' ),
					$value
				);
			case 'skr':
				return __( 'Der Kontenrahmen muss SKR03 oder SKR04 sein. Es wurde keine Datei erzeugt. → Einstellungen · Kanzleidaten', 'saldofest' );

			/*
			 * Paket 3 (LGP-0426-004, LGP-6011-010): Hier stand „Ein
			 * abweichendes Wirtschaftsjahr besprechen Sie bitte mit uns — bis
			 * dahin wurde nichts erzeugt. → Einstellungen · Kanzleidaten“. Die
			 * Grenze ist „nie“ - nach dem Gespräch gäbe es nichts zu tun -, und
			 * ein Feld für den Beginn gibt es auf keinem Bildschirm: Der Wert
			 * kommt nur aus zurückgespielten oder von Hand geänderten
			 * Einstellungen. Also ein klares Nein, was weiter geht, und die
			 * Diagnosedatei statt eines Wegs ins Leere.
			 */
			case 'fiscal_year_start':
				return sprintf(
					/* translators: %s: the configured fiscal year start */
					__( 'Saldofest erzeugt Buchungsstapel nur für das Kalenderjahr als Wirtschaftsjahr, also mit Beginn am 1. Januar; gespeichert ist %s. Ein abweichendes Wirtschaftsjahr unterstützt Saldofest nicht, deshalb wurde nichts erzeugt — Rechnungen stellt das Plugin weiter aus. Einen anderen Beginn lässt kein Bildschirm zu: Haben Sie ihn nicht selbst gesetzt, senden Sie uns die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' ),
					'' !== $value ? $value : __( 'ein anderer Termin', 'saldofest' )
				);
			case 'lock_flag':
				return __( 'Das Festschreibungs-Kennzeichen muss 1 (Festschreibung) oder 0 (keine Festschreibung) sein. Es wurde keine Datei erzeugt. → Einstellungen · Export', 'saldofest' );
			default:
				// 'period' and 'run_number': neither comes from a
				// field the merchant can reach, so the honest answer is the
				// diagnose file rather than a settings link into nowhere.
				return __( 'Der Kopf des Buchungsstapels konnte nicht erzeugt werden. Es wurde bewusst keine Datei geschrieben. Senden Sie uns die Diagnosedatei aus Hilfe & Diagnose — wir prüfen den Fall.', 'saldofest' );
		}
	}

	/**
	 * A booking line the DATEV format does not accept (F-P16).
	 *
	 * The pipeline cleans everything the format forbids, so these rules are
	 * the last line of defence and none of them should be reachable. That is
	 * exactly why the sentence must not pretend the merchant did something
	 * wrong: it names the field and the line, and asks for the diagnose file.
	 *
	 * @param ExtfException $error The rejection.
	 */
	private static function line_text( ExtfException $error ): string {
		// LGP-0222-024 ([818]): Der Schreiber nennt das Feld in Ersatzschreibweise („BU-Schluessel“) - sein Name reist
		// auch ins Protokoll und in die Diagnosedatei. Der Händler liest ihn hier, also mit Umlaut.
		$field      = strtr( (string) ( $error->sf_context['field'] ?? '' ), array( 'Schluessel' => 'Schlüssel' ) );
		$line       = (int) ( $error->sf_context['line'] ?? 0 );
		$bestellung = (string) ( $error->sf_context['bestellung'] ?? '' );
		if ( '' === $field || $line < 1 ) {
			return __( 'Der Buchungsstapel wurde angehalten, weil eine Zeile eine Formatregel des DATEV-Formats verletzt. Es wurde bewusst keine Datei erzeugt. Senden Sie uns die Diagnosedatei aus Hilfe & Diagnose — wir prüfen den Fall.', 'saldofest' );
		}
		if ( '' !== $bestellung ) {
			// LGP-0221-008: die Bestellung, aus der die Zeile entstand - der Support muss den Monat nicht nachbauen.
			return sprintf(
				/* translators: 1: DATEV field name, 2: line number within the batch, 3: order number */
				__( 'Der Buchungsstapel wurde angehalten: Buchungszeile %2$d (aus Bestellung %3$s) verletzt die DATEV-Formatregel für „%1$s“. Es wurde bewusst keine Datei erzeugt. Senden Sie uns die Diagnosedatei aus Hilfe & Diagnose — wir prüfen den Fall.', 'saldofest' ),
				$field,
				$line,
				$bestellung
			);
		}
		return sprintf(
			/* translators: 1: DATEV field name, 2: line number within the batch */
			__( 'Der Buchungsstapel wurde angehalten: Zeile %2$d verletzt die DATEV-Formatregel für „%1$s“. Es wurde bewusst keine Datei erzeugt. Senden Sie uns die Diagnosedatei aus Hilfe & Diagnose — wir prüfen den Fall.', 'saldofest' ),
			$field,
			$line
		);
	}
}
