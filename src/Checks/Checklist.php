<?php
/**
 * Plausibility checklist run before every export (Blaupause 6.3).
 *
 * BEFUND P-8-038 (R-097): Hier stand ein Meilenstein-Satz aus einer Zeit,
 * die vorbei ist - „M2 scope: R1, R2, R5, R6 …; the remaining rules follow
 * in M3/M4“. Der Rumpf erhebt laengst ALLE Regeln des Kapitels 6.3, und
 * wer den Kopf las, suchte die uebrigen an einer Stelle, die es nicht
 * gibt. Ein Kommentar in Zukunftsform altert genau einmal: zu einer
 * Falschaussage. (Paket 3, LGP-0222-004: Hier stand die Kennung P-8-048 -
 * das ist im Buch die Naht-Frage R-161.)
 *
 * Welche Regeln das Plugin erhebt und welche der Dienst, steht im Katalog
 * `fixtures/checklist-rules.json` (`side`, Befund A19), nicht hier. Bis
 * Paket 3 ([818]) stand hier eine Spanne der Codes; sie war bei jedem neuen
 * Code veraltet - zuletzt mit R17, das nur der Dienst kennt, und ohne R9
 * und R10, und in parallelen Bauten wurde sie dreimal von Hand nachgezogen.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

use Saldofest\Checks\AccountRoles;
use Saldofest\Checks\PipelineMessages;
use Saldofest\Export\CompanionSheet;
use Saldofest\Export\OrderSnapshots;
use Saldofest\Extf\EuCountries;
use Saldofest\Extf\LinePipeline;
use Saldofest\Extf\PaymentGateways;
use Saldofest\Extf\PipelineException;
use Saldofest\Money;
use Saldofest\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Computes findings for a period. Red findings block the export.
 */
final class Checklist {

	/**
	 * So viele Buchungszeilen fasst ein Stapel (Paket 3, [797] 7, [817]; LGP-1000-012, LGP-5006-013).
	 *
	 * DATEV verarbeitet in einem Buchungsstapel hoechstens 99 999 Saetze, und zwei davon braucht der Import fuer Abstimm-
	 * und Gruppensummen - Buchungen also hoechstens 99 997 (DATEV-Community, drei Nutzer unabhaengig; das Pruefprogramm
	 * prueft Format, nicht Importgrenzen, und nahm 100 005 Zeilen ohne Meldung an). Der echte Import bei einer Kanzlei
	 * (Spur C, B07) bestaetigt die Kante; bis dahin haelt R27 lieber einen Monat zu frueh an als einen Stapel
	 * auszuliefern, den DATEV abschneidet.
	 */
	public const ZEILEN_HOECHSTENS = 99997;

	/**
	 * R27: Der Monat hat mehr Buchungszeilen, als ein Stapel fasst - rot, nicht freigebbar.
	 *
	 * Gezaehlt werden die Zeilen, die der Monatsstand rechnet (`Zusammenfuehrung`), also genau die, die der Stapel
	 * traege. Saldofest teilt einen Monat nicht in mehrere Stapel ([780]: ein Monat, ein Stapel; Teilstapel nur mit einem
	 * eigenen Eintrag). Der Ausweg steht im Satz: die Kanzlei, und Saldofest ueber Hilfe & Diagnose.
	 *
	 * @param int $zeilen Buchungszeilen des Monats.
	 * @return array{code: string, severity: string, text: string, fix_url: string, fix_label: string}|null Null bis zur Grenze.
	 */
	public static function zeilengrenze( int $zeilen ): ?array {
		if ( $zeilen <= self::ZEILEN_HOECHSTENS ) {
			return null;
		}
		return array(
			'code'      => 'R27',
			'severity'  => 'red',
			'text'      => sprintf(
				/* translators: 1: number of booking lines in the month, 2: the most a batch holds */
				__( 'Der Monat ergibt %1$s Buchungszeilen. Ein DATEV-Buchungsstapel fasst höchstens %2$s Buchungen, und Saldofest teilt einen Monat nicht in mehrere Stapel — einen Stapel, den DATEV beim Import abschneidet, liefert es nicht aus. Deshalb wurde kein Stapel erzeugt. Sprechen Sie mit Ihrer Kanzlei, wie sie einen Monat dieser Größe übernimmt, und schreiben Sie uns über Hilfe & Diagnose — wir klären mit Ihnen, wie der Monat zu ihr kommt.', 'saldofest' ),
				number_format( $zeilen, 0, ',', '.' ),
				number_format( self::ZEILEN_HOECHSTENS, 0, ',', '.' )
			),
			'fix_url'   => 'admin.php?page=' . Plugin::PAGE_SLUG . '&tab=hilfe',
			'fix_label' => __( 'Hilfe & Diagnose öffnen', 'saldofest' ),
		);
	}

	/**
	 * R9 as a pure rule: the chart the file will announce against the chart
	 * the stored accounts belong to (Befund 6-2).
	 *
	 * Pure on purpose. The condition itself was never wrong - what was wrong
	 * was that the wizard forged the value it compares, so nothing could
	 * fail. A rule that can be constructed in a test is a rule that can be
	 * counter-proved.
	 *
	 * @param array<string, mixed> $settings Settings JSON.
	 * @return array{skr: string, accounts_skr: string}|null Null when they agree or nothing is claimed.
	 */
	public static function skr_mismatch( array $settings ): ?array {
		// A missing key (data written before it existed) claims nothing.
		$accounts_skr = $settings['accounts_skr'] ?? null;
		if ( null === $accounts_skr || (string) $accounts_skr === (string) $settings['skr'] ) {
			return null;
		}
		return array(
			'skr'          => (string) $settings['skr'],
			'accounts_skr' => (string) $accounts_skr,
		);
	}

	/**
	 * G1 - Berater- oder Mandantennummer auf Platzhalter, je Nummer (Paket 3, [824], [830]; LGP-0221-001).
	 *
	 * Befund A03b-06: Eine Frage, eine Regel - und die steht dort, wo die Platzhalter definiert sind
	 * (`HeaderSettings::platzhalter()`). Seit [824] gilt sie je Nummer: Platzhalter ist eine fehlende Nummer oder die
	 * Beraternummer 99999; eine eingetragene Mandantennummer 1 ist echt. Der Satz sagte trotzdem fuer beide
	 * „Platzhalter (99999/1)“ - wer seine Beraternummer eingetragen hatte und nur die Mandantennummer nicht, suchte den
	 * Fehler an der falschen Stelle, und wer die Mandantennummer 1 von seiner Kanzlei hatte, las sie als Platzhalter.
	 * Jetzt nennt der Satz die Nummer, die Platzhalter ist, und der Link fuehrt an ihr Feld.
	 *
	 * LGP-6004-006 ([813]): Dass die Kanzlei die Platzhalter beim Import ersetzt, belegt keine Quelle - DATEV lehnte mit
	 * ihnen jedes Belegbilder-Paket ab (`saas/lib/close/belegbilder.ts`). Gesagt wird, was sicher hilft.
	 *
	 * @param array<string, mixed> $settings     Settings JSON.
	 * @param string               $settings_url Basis-URL der Einstellungen.
	 * @return array{code: string, severity: string, text: string, fix_url: string, fix_label: string}|null Null ohne Platzhalter.
	 */
	public static function platzhalter_befund( array $settings, string $settings_url ): ?array {
		$berater = null === ( $settings['consultant_number'] ?? null ) ? null : (int) $settings['consultant_number'];
		$mandant = null === ( $settings['client_number'] ?? null ) ? null : (int) $settings['client_number'];
		if ( ! \Saldofest\Extf\HeaderSettings::placeholders_in( $berater, $mandant ) ) {
			return null;
		}
		$platzhalter = \Saldofest\Extf\HeaderSettings::platzhalter( $berater, $mandant );
		if ( $platzhalter['berater'] && $platzhalter['mandant'] ) {
			$text  = __( 'Der Buchungsstapel verwendet Platzhalter (99999/1). Tragen Sie die echten Nummern ein, bevor Ihre Kanzlei importiert.', 'saldofest' );
			$anker = '#sf-s-consultant';
		} elseif ( $platzhalter['berater'] ) {
			$text  = __( 'Der Buchungsstapel verwendet als Beraternummer den Platzhalter 99999. Tragen Sie die Beraternummer Ihrer Kanzlei ein, bevor sie importiert.', 'saldofest' );
			$anker = '#sf-s-consultant';
		} elseif ( $platzhalter['mandant'] ) {
			$text  = __( 'Der Buchungsstapel verwendet als Mandantennummer den Platzhalter 1, weil keine eingetragen ist. Tragen Sie die Mandantennummer ein, die Ihre Kanzlei Ihnen gibt, bevor sie importiert – ist es die 1, tragen Sie die 1 ein.', 'saldofest' );
			$anker = '#sf-s-client';
		} else {
			return null;
		}
		return array(
			'code'      => 'G1',
			'severity'  => 'yellow',
			'text'      => $text,
			'fix_url'   => $settings_url . $anker,
			'fix_label' => __( 'Einstellungen · Kanzleidaten', 'saldofest' ),
		);
	}

	/**
	 * Der Weg zur Bestellung statt zu den Einstellungen, wo eine Luecke der Kontenwahl kein Feld hat (Paket 3, [805]).
	 *
	 * K-3: Sonst fuehrt der Link zum Feld, um das es geht - der Anker aus `FixTargets`. Eine Steuer, die zum Lieferland
	 * nicht passt (`steuerland_abweichend`), hat aber kein Feld in den Einstellungen: Der Weg fuehrt zur Bestellung.
	 *
	 * @param PipelineException $e Was die Kontenwahl abgelehnt hat.
	 * @return array<string, string> Leer, wenn der Weg zum Feld der richtige ist.
	 */
	private static function bestellweg( PipelineException $e ): array {
		if ( 'steuerland_abweichend' !== $e->sf_code ) {
			return array();
		}
		return array(
			'fix_url'   => \Saldofest\Admin\OrderLinks::edit_path( (int) ( $e->sf_context['woo_order_id'] ?? 0 ) ),
			'fix_label' => __( 'Bestellung öffnen', 'saldofest' ),
		);
	}

	/**
	 * Eine R1-Zeile in die Liste - einmal je Satz und Ziel, nicht je Satz und Lieferland (Paket 3, [818]).
	 *
	 * LGP-5159-002: Der Schluessel war Satz, Lieferland und Code. Fehlte das Erloeskonto fuer 20 %, stand fuer
	 * Lieferungen nach Nordirland und Monaco zweimal derselbe Satz da - behoben mit EINEM Eintrag, denn die Einstellung
	 * kennt keine Laenderspalte. Dasselbe traf das igL-Konto (ein Satz ohne Land) und das OSS-Konto bei zwei Saetzen.
	 * Entkoppelt wird jetzt nach dem, was der Haendler liest und anklickt: Satz und Ziel. Nennt der Satz das Land oder
	 * die Bestellung, steht er je Land oder Bestellung da - Saetze, die eine Bestellung nennen, gedeckelt wie R8 und R18
	 * (`gedeckelt()`); bis dahin verschwand die zweite Bestellung mit derselben falschen Steuer hinter der ersten.
	 *
	 * @param array<string, mixed>|null        $zeile       Die Zeile, null fuer keine.
	 * @param array<string, bool>              $seen_r1     Schon gemeldete R1-Zeilen.
	 * @param array<int, array<string, mixed>> $findings    Die Liste.
	 * @param array<int, array<string, mixed>> $bestellzeilen R1-Zeilen, die eine Bestellung nennen.
	 */
	private static function r1_aufnehmen( ?array $zeile, array &$seen_r1, array &$findings, array &$bestellzeilen ): void {
		if ( null === $zeile ) {
			return;
		}
		$key = (string) $zeile['text'] . '|' . (string) ( $zeile['fix_url'] ?? '' );
		if ( isset( $seen_r1[ $key ] ) ) {
			return;
		}
		$seen_r1[ $key ] = true;
		if ( isset( $zeile['bestellung'] ) ) {
			unset( $zeile['bestellung'] );
			$bestellzeilen[] = $zeile;
			return;
		}
		$findings[] = $zeile;
	}

	/**
	 * Die R1-Zeile zu dem, was die Kontenwahl abgelehnt hat - oder null, wenn R18 dieselbe Ursache nennt.
	 *
	 * LGP-5159-003, LGP-5151-010 (Paket 3, [818]): Eine Bestellung ins EU-Ausland ohne Steuer und ohne Kennzeichen faellt
	 * in der Kontenwahl auf das Inlandskonto 0 %. Fehlte es, verlangte R1 „0 % (Lieferland FR)“ und fuehrte zum Feld
	 * „0 % — Inland“ (Photovoltaik, Kleinunternehmer) - vor R18 und zum falschen Handgriff: Wer ihm folgte, buchte danach
	 * jede solche Bestellung still als Inlandsumsatz. Hat der Kunde eine USt-IdNr., nennt R18 die Ursache, und das
	 * Haekchen loest beides: R1 schweigt. Ohne Nummer nennt R1 die Bestellung, fuehrt zu ihr und sagt beide Auswege.
	 *
	 * Durchsicht Paket 3 (17.10.2026): R1 schweigt nur, wo R18 die Bestellung sieht - unter den Bestellungen DIESES Monats.
	 * Die Erstattung zu einer Bestellung aus einem Vormonat braucht dasselbe Konto; bis hierher stand dazu kein roter Punkt
	 * da, und der Export brach an der fehlenden Zeile ab.
	 *
	 * @param PipelineException    $e            Was die Kontenwahl abgelehnt hat.
	 * @param array<string, mixed> $order        Die Bestellung, die das Konto braucht.
	 * @param string               $settings_url Basis-URL der Einstellungen.
	 * @param array<string, mixed> $issuer       `InvoiceSettings::all()['issuer']`.
	 * @param bool                 $r18_sieht_sie Ob die Bestellung unter denen dieses Monats steht (R18 nennt sie dann).
	 * @return array<string, mixed>|null
	 */
	private static function r1_zeile( PipelineException $e, array $order, string $settings_url, array $issuer, bool $r18_sieht_sie = true ): ?array {
		if ( 'revenue_account_missing_zero' === $e->sf_code && self::eu_ohne_steuer_ohne_kennzeichen( $order, $issuer ) ) {
			if ( $r18_sieht_sie && null !== ( $order['buyer_vat_id'] ?? null ) ) {
				return null; // R18 nennt die Bestellung und den Handgriff.
			}
			return array(
				'code'       => 'R1',
				'severity'   => 'red',
				'text'       => sprintf(
					/* translators: 1: order number, 2: destination */
					__( 'Bestellung %1$s geht ohne Umsatzsteuer ins EU-Ausland (%2$s), ist in WooCommerce aber nicht als steuerbefreit gekennzeichnet. Saldofest würde sie als steuerfreien Inlandsumsatz buchen, und dafür ist kein Konto hinterlegt, deshalb ist der Monat blockiert. Ist der Kunde ein Unternehmen, tragen Sie in der Bestellung seine Umsatzsteuer-Identifikationsnummer nach und setzen das Häkchen bei „Steuerfreie innergemeinschaftliche Lieferung“. Sonst fehlt der Bestellung die Steuer: Klären Sie mit Ihrer Kanzlei, wie sie zu berichtigen ist.', 'saldofest' ),
					(string) $order['order_number'],
					EuCountries::gebiet_name( EuCountries::destination( $order ) )
				),
				'fix_url'    => \Saldofest\Admin\OrderLinks::edit_path( (int) $order['woo_order_id'] ),
				'fix_label'  => __( 'Bestellung öffnen', 'saldofest' ),
				'bestellung' => true,
				'vorgang'    => self::vorgang( $order ),
			);
		}
		$zeile = array_merge(
			array(
				'code'     => 'R1',
				'severity' => 'red',
				'text'     => self::finding_text( $e ),
				'fix_url'  => self::fix_url( $settings_url, $e->sf_code, $e->sf_context ),
			),
			self::bestellweg( $e )
		);
		if ( 'steuerland_abweichend' === $e->sf_code ) {
			$zeile['bestellung'] = true;
			$zeile['vorgang']    = self::vorgang( $order );
		}
		return $zeile;
	}

	/**
	 * Die Bestellung einer Zeile, die eine nennt - fuer die Sammelzeile hinter den ersten fuenf (`gedeckelt()`; Paket 3,
	 * [823], LGP-0301-011).
	 *
	 * @param array<string, mixed> $order Die Bestellung (oder ein Eintrag mit `order_number` und `woo_order_id`).
	 * @return array{nummer: string, kennung: int}
	 */
	private static function vorgang( array $order ): array {
		return array(
			'nummer'  => (string) ( $order['order_number'] ?? '' ),
			'kennung' => (int) ( $order['woo_order_id'] ?? 0 ),
		);
	}

	/**
	 * Ein unmoeglicher Steuersatz - die R1-Zeile, die zur Bestellung fuehrt, nicht zu einem Konto (Paket 3, [818]).
	 *
	 * Die Kontenwahl verlangte ein Erloeskonto fuer „-19,00 %“, und „Beheben“ fuehrte zu den Erloeskonten - wo
	 * `SettingsRows::revenue_rows()` jeden Satz unter 0 verwirft. Einen negativen Steuersatz gibt es in keinem Staat, einen
	 * von 100 % oder mehr auch nicht; keine Kanzlei kann dafuer ein Konto nennen. Ins EU-Ausland lief ein Satz ab 100 %
	 * sonst durch jede Regel und scheiterte erst am Schreiber - mit einem Satz ohne Bestellung. Der Ausweg ist die
	 * Bestellung und die Steuertabelle.
	 *
	 * @param array<string, mixed> $order Die Bestellung.
	 * @param float                $rate  Der Satz.
	 * @return array<string, mixed>|null Null, wenn der Satz moeglich ist.
	 */
	private static function unmoeglicher_satz( array $order, float $rate ): ?array {
		if ( $rate > -0.001 && $rate < 100.0 ) {
			return null;
		}
		return array(
			'code'       => 'R1',
			'severity'   => 'red',
			'text'       => $rate < 0
				? sprintf(
					/* translators: 1: order number, 2: tax rate */
					__( 'Bestellung %1$s trägt den Steuersatz %2$s %% — einen negativen Steuersatz gibt es nicht. Meist stammt er aus einer fehlerhaften Zeile der WooCommerce-Steuertabelle oder aus einem Plugin, das Steuerzeilen schreibt. Solange er so in der Bestellung steht, lässt sich der Monat nicht buchen. Berichtigen Sie die Steuer der Bestellung und prüfen Sie die Steuertabelle (WooCommerce · Einstellungen · Steuer).', 'saldofest' ),
					(string) $order['order_number'],
					CompanionSheet::format_rate( $rate )
				)
				: sprintf(
					/* translators: 1: order number, 2: tax rate */
					__( 'Bestellung %1$s trägt den Steuersatz %2$s %% — einen Umsatzsteuersatz von 100 %% oder mehr gibt es nicht. Meist ist der Satz in der WooCommerce-Steuertabelle vertippt (etwa 190 statt 19) oder stammt aus einem Plugin, das Steuerzeilen schreibt. Solange er so in der Bestellung steht, lässt sich der Monat nicht buchen. Berichtigen Sie die Steuer der Bestellung und prüfen Sie die Steuertabelle (WooCommerce · Einstellungen · Steuer).', 'saldofest' ),
					(string) $order['order_number'],
					CompanionSheet::format_rate( $rate )
				),
			'fix_url'    => \Saldofest\Admin\OrderLinks::edit_path( (int) $order['woo_order_id'] ),
			'fix_label'  => __( 'Bestellung öffnen', 'saldofest' ),
			'bestellung' => true,
			'vorgang'    => self::vorgang( $order ),
		);
	}

	/**
	 * Geht die Bestellung ohne Steuer und ohne Kennzeichen ins EU-Ausland - nicht beim Kleinunternehmer (R18, R1)?
	 *
	 * Eine Frage, zwei Regeln ([818]): R18 fragt sie mit USt-IdNr., R1 ohne. Die Kontenwahl bucht eine solche Bestellung
	 * auf das Inlandskonto 0 % (`LinePipeline::revenue_account()`).
	 *
	 * @param array<string, mixed> $order  Die Bestellung.
	 * @param array<string, mixed> $issuer `InvoiceSettings::all()['issuer']`.
	 */
	private static function eu_ohne_steuer_ohne_kennzeichen( array $order, array $issuer ): bool {
		return EuCountries::is_eu_foreign( EuCountries::destination( $order ) )
			&& 0 === (int) $order['total_tax_cents']
			&& true !== ( $order['is_vat_exempt'] ?? false )
			&& ! self::kleinunternehmer_am( \Saldofest\Extf\Buchungstag::aus( $order ), $issuer );
	}

	/**
	 * The one R2 row: this gateway has no account (Befund C2-21).
	 *
	 * Two callers ask it - the orders of the month, and the parents its
	 * refunds book against - and the sentence exists once, so the two can
	 * never drift apart and the catalogue holds one msgid, not two.
	 *
	 * Paket 3 (LGP-0222-023, [818]): Hier stand ein Parameter `$order`, „The order that needs the account“ - und in
	 * der ersten Zeile `unset( $order )`. Satz und Ziel kommen aus der Ausnahme; wer den Parameter fuellte, glaubte,
	 * er werde gebraucht (dieselbe Bauart wie P-8-047).
	 *
	 * @param PipelineException $e            What the resolver refused.
	 * @param string            $settings_url Base URL of the settings tab.
	 * @return array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}
	 */
	private static function no_payment_account( PipelineException $e, string $settings_url ): array {
		// Befund A03b-02: hier stand der Satz ein ZWEITES Mal, mit EINFACHEN
		// deutschen Anfuehrungszeichen, waehrend jede andere Fassung derselben
		// Regel doppelte benutzt - der Katalog, der Dienst und
		// `PipelineMessages` selbst. Und weil der Satz hier gebaut statt
		// geholt wurde, erreichte die Ausnahme aus Befund A7-2 diesen
		// Bildschirm nie: Eine Bestellung OHNE Zahlart ist keine kaputte
		// Bestellung - im Bestellbereich angelegt, oder ganz mit einer
		// Geschenkkarte bezahlt (LGP-6007-033) - und wurde hier mit leeren
		// Anfuehrungszeichen als Zahlungsart genannt.
		//
		// Der Docblock zwei Zeilen darueber sagte, der Satz existiere genau
		// einmal und koenne deshalb nicht driften. Er stand zwanzig Zeilen
		// neben seiner zweiten Fassung.
		return array(
			'code'     => 'R2',
			'severity' => 'red',
			'text'     => self::finding_text( $e ),
			'fix_url'  => self::fix_url( $settings_url, $e->sf_code, $e->sf_context ),
		);
	}

	/**
	 * Die Adresse der Einstellungsseite, auf die „Beheben“ eines Monats zeigt
	 * (Paket 3, LGP-0222-021): mit dem Monat, damit die Seite nach dem
	 * Speichern dorthin zurückführt. Bis dahin stand nach dem Speichern nur
	 * „Gespeichert“, und der Reiter Export öffnete wieder den jüngsten Monat.
	 *
	 * @param string $period YYYY-MM.
	 */
	public static function einstellungen_url( string $period ): string {
		return 'admin.php?page=' . Plugin::PAGE_SLUG . '&tab=einstellungen&sf_zurueck=' . rawurlencode( $period );
	}

	/**
	 * Die Namen der Kontenrollen, wie R4 und R10 sie nennen.
	 *
	 * @return array<string, string>
	 */
	private static function rollen(): array {
		return array(
			'payment'     => __( 'Zahlartkonto', 'saldofest' ),
			'psp_payment' => __( 'Zahlartkonto eines Zahlungsdienstleisters', 'saldofest' ),
			'revenue'     => __( 'Erlöskonto', 'saldofest' ),
			'transit'     => __( 'Geldtransitkonto', 'saldofest' ),
			'fee'         => __( 'Gebührenkonto', 'saldofest' ),
			'misc'        => __( 'Konto für sonstige Erlöse', 'saldofest' ),
			// Paket 3 ([801]): ausgegebene Mehrzweck-Gutscheine - kein Erloeskonto.
			'voucher'     => __( 'Gutscheinkonto', 'saldofest' ),
			// Paket 3 ([805]): auslaendische Umsatzsteuer - kein Erloeskonto.
			'foreign_tax' => __( 'Konto für ausländische Umsatzsteuer', 'saldofest' ),
		);
	}

	/**
	 * R10: ein Konto in zwei Rollen, die in derselben Buchungszeile stehen.
	 *
	 * Paket 3 (LGP-0411-006): Der Satz nennt die Zahlart, zu der das Konto
	 * gehört, und „Beheben“ springt auf ihre Zeile. Bis dahin führte der Link
	 * ohne Anker an den Seitenkopf, und der Satz nannte nur die Nummer - die
	 * Browsersuche findet sie in einem Eingabefeld nicht. Die Längenregel
	 * daneben hatte diese Heilung seit dem 21.09.2026.
	 *
	 * LGP-0301-003 ([818]): Mit `$nur_stapel` nur die Kollisionen, die in einer Zeile DIESES Stapels zusammentreffen.
	 * Gebuehren-, Auszahlungs- und Entscheidungszeilen bucht nur der Dienst, und er prueft ihre Konten selbst
	 * (`AccountRoles::NUR_DIENST`). Der Assistent fragt weiter alle - eine Nummer in zwei Rollen ist am Feld ein
	 * Tippfehler, gleich wer die Zeile spaeter bucht; er liest die Saetze in der Reihenfolge von `collisions()`.
	 *
	 * @param array<string, mixed> $settings     Settings JSON.
	 * @param string               $settings_url Basis-Adresse der Einstellungsseite.
	 * @param bool                 $nur_stapel   Nur, was der Stapel des Plugins bucht.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string}>
	 */
	public static function kollisionsbefunde( array $settings, string $settings_url, bool $nur_stapel = false ): array {
		$roles    = self::rollen();
		$findings = array();
		foreach ( AccountRoles::collisions( $settings ) as $collision ) {
			if ( $nur_stapel && in_array( $collision['other'], AccountRoles::NUR_DIENST, true ) ) {
				continue;
			}
			$namen = array();
			foreach ( $collision['gateways'] as $gateway ) {
				$titel   = trim( $gateway['title'] );
				$namen[] = '' !== $titel ? $titel : ( '' !== trim( $gateway['gateway_id'] ) ? $gateway['gateway_id'] : __( 'Ohne Zahlart', 'saldofest' ) );
			}
			$erste      = $collision['gateways'][0]['gateway_id'] ?? null;
			$findings[] = array(
				'code'     => 'R10',
				'severity' => 'red',
				'text'     => sprintf(
					/* translators: 1: account number, 2: first role, 3: payment method(s), 4: second role */
					__( 'Konto %1$s ist zugleich als %2$s (%3$s) und als %4$s hinterlegt. Beide stehen in derselben Buchungszeile — das wäre eine Buchung von einem Konto auf sich selbst. Vergeben Sie für die beiden Rollen getrennte Konten.', 'saldofest' ),
					(string) $collision['account'],
					$roles[ $collision['subject'] ],
					\Saldofest\Format::enumerate( array_values( array_unique( $namen ) ) ),
					$roles[ $collision['other'] ]
				),
				'fix_url'  => null === $erste ? $settings_url : $settings_url . '#' . FixTargets::zeile_zahlart( $erste ),
			);
		}
		return $findings;
	}

	/**
	 * R28: ein Konto in zwei Erloesrollen, die getrennt gemeldet werden (Paket 3, [819], LGP-2380-001).
	 *
	 * Rot: Auf einem Konto lassen sich Ausfuhr und innergemeinschaftliche Lieferung, OSS und Inland nicht mehr trennen -
	 * DATEV ordnet beide derselben Kennzahl zu, und die Voranmeldung stimmt nicht. „Beheben“ springt auf das Feld, das
	 * die Nummer zuletzt bekam.
	 *
	 * @param array<string, mixed> $settings     Einstellungen.
	 * @param string               $settings_url Basis-Adresse der Einstellungsseite.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string}>
	 */
	public static function erloeskollisionsbefunde( array $settings, string $settings_url ): array {
		$anker = array();
		foreach ( FixTargets::map() as $ziel ) {
			$anker[ $ziel['field'] ] = $ziel['anchor'];
		}
		$befunde = array();
		foreach ( AccountRoles::erloeskollisionen( $settings ) as $kollision ) {
			$namen = array();
			foreach ( $kollision['felder'] as $pfad ) {
				$namen[] = (string) Einstellungsfeld::name( $pfad, $settings );
			}
			$letztes   = (string) end( $kollision['felder'] );
			$befunde[] = array(
				'code'     => 'R28',
				'severity' => 'red',
				'text'     => sprintf(
					/* translators: 1: account number, 2: the roles it is entered for */
					__( 'Konto %1$s ist zugleich als %2$s hinterlegt. Diese Umsätze gehören in verschiedene Kennzahlen der Voranmeldung oder in die Zusammenfassende Meldung — auf einem Konto lassen sie sich nicht trennen. Vergeben Sie jedem ein eigenes Konto.', 'saldofest' ),
					(string) $kollision['account'],
					\Saldofest\Format::enumerate( $namen )
				),
				'fix_url'  => $settings_url . '#' . ( $anker[ $letztes ] ?? 'sf-s-rev-0' ),
			);
		}
		return $befunde;
	}

	/**
	 * G23, die andere Seite: Bestellungen, die die Bestellübersicht des Shops in diesem Monat zeigt, die nach deutscher
	 * Zeit aber in einem anderen Monat angelegt sind. Seit cca7a414 rechnete G23 nur aus den Bestellungen des Monats - ein Monat, dessen einzige Bestellung
	 * nach deutscher Zeit schon im Folgemonat liegt, hatte keine, und der Händler las „keine buchbaren Bestellungen“ neben
	 * einer Übersicht, die sie zeigt. Rein; die Nummern fragt `Shopfakten::zeitzone_nachbarn()`.
	 *
	 * @param array{vormonat?: array<int, string>, folgemonat?: array<int, string>} $nachbarn Bestellnummern je Richtung.
	 * @param string                                                                $shop_tz  Der Name aus `wp_timezone()`.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: null}>
	 */
	public static function zeitzone_nachbarn_finding( array $nachbarn, string $shop_tz ): array {
		$out = array();
		$vor = array_values( array_map( 'strval', (array) ( $nachbarn['vormonat'] ?? array() ) ) );
		if ( array() !== $vor ) {
			$out[] = array(
				'code'     => 'G23',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders (formatted), 2: order numbers, 3: the site's timezone, e.g. "Europe/Athens", 4: the booking timezone */
					_n(
						'%1$s Bestellung, die Ihre Bestellübersicht in diesem Monat zeigt, ist nach deutscher Zeit noch im Vormonat angelegt: %2$s. Ihr Shop zeigt die Zeit in der Zeitzone %3$s, gebucht wird nach deutscher Zeit (%4$s), weil der Stapel in eine deutsche Buchführung geht. Zu tun ist nichts; die Zahlen stimmen.',
						'%1$s Bestellungen, die Ihre Bestellübersicht in diesem Monat zeigt, sind nach deutscher Zeit noch im Vormonat angelegt: %2$s. Ihr Shop zeigt die Zeit in der Zeitzone %3$s, gebucht wird nach deutscher Zeit (%4$s), weil der Stapel in eine deutsche Buchführung geht. Zu tun ist nichts; die Zahlen stimmen.',
						count( $vor ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $vor ) ),
					self::nummern( $vor ),
					$shop_tz,
					OrderSnapshots::BUCHUNGSZEITZONE
				),
				'fix_url'  => null,
			);
		}
		$nach = array_values( array_map( 'strval', (array) ( $nachbarn['folgemonat'] ?? array() ) ) );
		if ( array() !== $nach ) {
			$out[] = array(
				'code'     => 'G23',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders (formatted), 2: order numbers, 3: the site's timezone, e.g. "UTC", 4: the booking timezone */
					_n(
						'%1$s Bestellung, die Ihre Bestellübersicht in diesem Monat zeigt, ist nach deutscher Zeit schon im Folgemonat angelegt: %2$s. Ihr Shop zeigt die Zeit in der Zeitzone %3$s, gebucht wird nach deutscher Zeit (%4$s), weil der Stapel in eine deutsche Buchführung geht. Zu tun ist nichts; die Zahlen stimmen.',
						'%1$s Bestellungen, die Ihre Bestellübersicht in diesem Monat zeigt, sind nach deutscher Zeit schon im Folgemonat angelegt: %2$s. Ihr Shop zeigt die Zeit in der Zeitzone %3$s, gebucht wird nach deutscher Zeit (%4$s), weil der Stapel in eine deutsche Buchführung geht. Zu tun ist nichts; die Zahlen stimmen.',
						count( $nach ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $nach ) ),
					self::nummern( $nach ),
					$shop_tz,
					OrderSnapshots::BUCHUNGSZEITZONE
				),
				'fix_url'  => null,
			);
		}
		return $out;
	}

	/**
	 * G23 als reine Regel: Bestellungen dieses Monats, die die Bestellübersicht des Shops in einem anderen Monat zeigt.
	 *
	 * Sie steht hier und nicht mittendrin, damit eine Probe sie lesen kann:
	 * `run()` braucht WooCommerce für ein halbes Dutzend anderer Regeln, und
	 * eine Probe, die sich dafür eine Attrappe stellt, prüft am Ende die
	 * Attrappe.
	 *
	 * Paket 3 ([818]): Hier stand ein Vergleich des Zeitzonen-NAMENS mit Europe/Berlin. G23 stand damit jeden Monat da,
	 * auch ohne eine einzige Bestellung am Monatsrand, und nannte keine (LGP-0222-022); er stand für Wien, Zürich und
	 * Büsingen da, deren Uhr seit 1996 Stunde für Stunde der Berliner gleicht (LGP-0301-014); und er erklärte nur die
	 * Richtung westlich von Berlin - für Athen falsch herum (LGP-2363-002). Jetzt rechnet die Regel aus den Bestellungen:
	 * angelegt in diesem Monat nach deutscher Zeit, in der Übersicht aber in einem anderen Monat. Was in einem anderen
	 * Monat angelegt als bezahlt wurde, nennt schon `buchungstag_finding()`; das nennt diese Regel nicht noch einmal. Die
	 * Richtung kommt aus der Uhr.
	 *
	 * @param iterable $orders  Die Momentaufnahmen des Monats.
	 * @param string   $period  JJJJ-MM.
	 * @param string   $shop_tz Der Name aus `wp_timezone()`, z. B. `UTC`.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: null}> Höchstens eine Zeile je Richtung.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function timezone_finding( iterable $orders, string $period, string $shop_tz ): array {
		$shop  = new \DateTimeZone( $shop_tz );
		$utc   = new \DateTimeZone( 'UTC' );
		$frueh = array();
		$spaet = array();
		foreach ( $orders as $order ) {
			$angelegt = (string) ( $order['date_created_gmt'] ?? '' );
			if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}/', $angelegt ) || OrderSnapshots::buchungsmonat( $angelegt ) !== $period ) {
				continue;
			}
			$monat_im_shop = ( new \DateTimeImmutable( $angelegt, $utc ) )->setTimezone( $shop )->format( 'Y-m' );
			if ( $monat_im_shop < $period ) {
				$frueh[] = (string) $order['order_number'];
			} elseif ( $monat_im_shop > $period ) {
				$spaet[] = (string) $order['order_number'];
			}
		}
		$out = array();
		if ( array() !== $frueh ) {
			$out[] = array(
				'code'     => 'G23',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers, 3: the site's timezone, e.g. "UTC", 4: the booking timezone */
					_n(
						'%1$s Bestellung aus dem Buchungsstapel dieses Monats steht in Ihrer Bestellübersicht noch am Letzten des Vormonats: %2$s. Ihr Shop zeigt die Zeit in der Zeitzone %3$s, gebucht wird nach deutscher Zeit (%4$s), weil der Stapel in eine deutsche Buchführung geht; ebenso steht eine Bestellung vom späten Abend des Monatsletzten schon im Buchungsstapel des Folgemonats. Zu tun ist nichts; die Zahlen stimmen.',
						'%1$s Bestellungen aus dem Buchungsstapel dieses Monats stehen in Ihrer Bestellübersicht noch am Letzten des Vormonats: %2$s. Ihr Shop zeigt die Zeit in der Zeitzone %3$s, gebucht wird nach deutscher Zeit (%4$s), weil der Stapel in eine deutsche Buchführung geht; ebenso steht eine Bestellung vom späten Abend des Monatsletzten schon im Buchungsstapel des Folgemonats. Zu tun ist nichts; die Zahlen stimmen.',
						count( $frueh ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $frueh ) ),
					self::nummern( $frueh ),
					$shop_tz,
					OrderSnapshots::BUCHUNGSZEITZONE
				),
				'fix_url'  => null,
			);
		}
		if ( array() !== $spaet ) {
			$out[] = array(
				'code'     => 'G23',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers, 3: the site's timezone, e.g. "Europe/Athens", 4: the booking timezone */
					_n(
						'%1$s Bestellung aus dem Buchungsstapel dieses Monats steht in Ihrer Bestellübersicht schon am Ersten des Folgemonats: %2$s. Ihr Shop zeigt die Zeit in der Zeitzone %3$s, gebucht wird nach deutscher Zeit (%4$s), weil der Stapel in eine deutsche Buchführung geht; ebenso steht eine Bestellung aus den ersten Stunden des Monatsersten noch im Buchungsstapel des Vormonats. Zu tun ist nichts; die Zahlen stimmen.',
						'%1$s Bestellungen aus dem Buchungsstapel dieses Monats stehen in Ihrer Bestellübersicht schon am Ersten des Folgemonats: %2$s. Ihr Shop zeigt die Zeit in der Zeitzone %3$s, gebucht wird nach deutscher Zeit (%4$s), weil der Stapel in eine deutsche Buchführung geht; ebenso steht eine Bestellung aus den ersten Stunden des Monatsersten noch im Buchungsstapel des Vormonats. Zu tun ist nichts; die Zahlen stimmen.',
						count( $spaet ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $spaet ) ),
					self::nummern( $spaet ),
					$shop_tz,
					OrderSnapshots::BUCHUNGSZEITZONE
				),
				'fix_url'  => null,
			);
		}
		return $out;
	}

	/**
	 * G24 als reine Regel: Bestellungen, die in einem anderen Monat aufgegeben als bezahlt wurden (Paket 3,
	 * LGP-0285-007, DECISIONS [800]).
	 *
	 * Gebucht wird zum Tag der Zahlung (`Extf\Buchungstag`). Die Bestelluebersicht von WooCommerce sortiert nach dem
	 * Tag der Bestellung - eine Vorkasse vom 30. September, am 2. Oktober bezahlt, steht dort im September und im Stapel
	 * im Oktober. Der Satz erklaert das, mit den Nummern; er verlangt nichts. Er faengt nebenbei, was ein Import
	 * anrichtet, der alte Bestellungen heute auf „Abgeschlossen“ setzt: WooCommerce vermerkt dann heute als Zahlung.
	 *
	 * @param iterable $orders Die Momentaufnahmen des Monats.
	 * @param string   $period JJJJ-MM.
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function buchungstag_finding( iterable $orders, string $period ): ?array {
		$nummern = array();
		foreach ( $orders as $order ) {
			$angelegt = (string) ( $order['date_created_gmt'] ?? '' );
			if ( '' !== $angelegt && OrderSnapshots::buchungsmonat( $angelegt ) !== $period ) {
				$nummern[] = (string) $order['order_number'];
			}
		}
		if ( array() === $nummern ) {
			return null;
		}
		return array(
			'code'     => 'G24',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of orders, 2: order numbers */
				_n(
					'%1$s Bestellung wurde in einem anderen Monat aufgegeben, als sie bezahlt wurde: %2$s. Gebucht wird sie zum Tag der Zahlung, also in diesem Monat — wird vor der Lieferung bezahlt, entsteht die Umsatzsteuer mit der Zahlung. Zu tun ist nichts; es erklärt nur, warum sie nicht im Monat ihrer Bestellung steht.',
					'%1$s Bestellungen wurden in einem anderen Monat aufgegeben, als sie bezahlt wurden: %2$s. Gebucht werden sie zum Tag der Zahlung, also in diesem Monat — wird vor der Lieferung bezahlt, entsteht die Umsatzsteuer mit der Zahlung. Zu tun ist nichts; es erklärt nur, warum sie nicht im Monat ihrer Bestellung stehen.',
					count( $nummern ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $nummern ) ),
				self::nummern( $nummern )
			),
			'fix_url'  => null,
		);
	}

	/**
	 * R22 als reine Regel: ein Mehrzweck-Gutschein mit Umsatzsteuer (Paket 3, DECISIONS [801], LGP-0288-003).
	 *
	 * Der Verkauf eines Mehrzweck-Gutscheins ist kein Umsatz (§ 3 Abs. 15 Satz 2 UStG). Traegt die Position trotzdem
	 * Steuer, ist eines von beidem falsch: die Steuerklasse des Produkts - dann wuerde Saldofest den Verkauf als Umsatz
	 * buchen, und bei der Einloesung fiele die Steuer ein zweites Mal an - oder die Kennzeichnung, weil der Gutschein in
	 * Wahrheit ein Einzweck-Gutschein ist. Welches, weiss nur der Haendler; still buchen darf Saldofest keines von
	 * beiden. Rot und nicht freigebbar: Eine Freigabe waere die stille Buchung mit Unterschrift. Steht schon ein Beleg
	 * mit Steuer beim Kunden, schuldet der Haendler die Steuer nach Verwaltungsauffassung bis zur Berichtigung
	 * (§ 14c Abs. 2 UStG) - das klaert er mit der Kanzlei, nicht mit Saldofest (Empfehlung LGP-0288-003).
	 *
	 * Eine Zeile je Bestellung, mit dem Weg zu ihr - wie die Steuerkontrolle.
	 *
	 * @param iterable $orders Die Momentaufnahmen des Monats.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string}>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function gutschein_steuer_findings( iterable $orders ): array {
		$out = array();
		foreach ( $orders as $order ) {
			if ( (int) ( $order['gutschein_mit_steuer'] ?? 0 ) <= 0 ) {
				continue;
			}
			$out[] = array(
				'code'     => 'R22',
				'severity' => 'red',
				'text'     => sprintf(
					/* translators: 1: order number */
					__( 'Bestellung %1$s verkauft einen Mehrzweck-Gutschein mit Umsatzsteuer. Der Verkauf eines Mehrzweck-Gutscheins ist kein Umsatz (§ 3 Abs. 15 UStG) – versteuert wird erst die Lieferung, wenn er eingelöst wird; als Umsatz gebucht, fiele die Steuer zweimal an. Stellen Sie am Produkt den Steuerstatus auf „Keine“ und berechnen Sie die Bestellung neu – oder kennzeichnen Sie das Produkt als Einzweck-Gutschein, wenn es einer ist. Wurde schon ein Beleg mit Umsatzsteuer ausgestellt, sprechen Sie mit Ihrer Kanzlei (§ 14c Abs. 2 UStG).', 'saldofest' ),
					(string) $order['order_number']
				),
				'fix_url'  => \Saldofest\Admin\OrderLinks::edit_path( (int) $order['woo_order_id'] ),
				'vorgang'  => self::vorgang( $order ),
			);
		}
		return $out;
	}

	/**
	 * G31 als reine Regel: vor dem Wechsel zur Regelbesteuerung aufgegeben, danach bezahlt (Paket 3, [797] 4, [820];
	 * LGP-0287-003).
	 *
	 * Saldofest bucht zum Tag der Zahlung ([800]) - mit der Steuer, die an der Bestellung steht. Ob ein vor dem Wechsel
	 * ausgefuehrter, danach vereinnahmter Umsatz schon der Regelbesteuerung unterliegt, sagt UStAE 19.7 Abs. 1 nur fuer
	 * den Fall der Vereinnahmung; fuer die Ausfuehrung davor nennt er keinen Zeitpunkt, und eine Kleinunternehmer-
	 * Rechnung ohne Steuer kann schon ausgestellt sein. Saldofest entscheidet das nicht; es nennt die Bestellungen.
	 * Gelb und ohne Link. Das Datum der Bestellung steht fuer die Ausfuehrung - genauer weiss es WooCommerce nicht.
	 *
	 * @param iterable             $orders Die Momentaufnahmen des Monats.
	 * @param array<string, mixed> $issuer `InvoiceSettings::all()['issuer']`.
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function wechsel_finding( iterable $orders, array $issuer ): ?array {
		$bis = (string) ( $issuer['small_business_until'] ?? '' );
		if ( '' === $bis ) {
			return null;
		}
		$nummern = array();
		foreach ( $orders as $order ) {
			$angelegt = (string) ( $order['date_created_gmt'] ?? '' );
			if ( '' === $angelegt || self::on_or_after( $angelegt, $bis ) ) {
				continue;
			}
			if ( self::on_or_after( \Saldofest\Extf\Buchungstag::aus( $order ), $bis ) ) {
				$nummern[] = (string) $order['order_number'];
			}
		}
		if ( array() === $nummern ) {
			return null;
		}
		return array(
			'code'     => 'G31',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of orders, 2: date of the switch, 3: order numbers */
				_n(
					'%1$s Bestellung wurde vor Ihrem Wechsel zur Regelbesteuerung am %2$s aufgegeben und danach bezahlt: %3$s. Der Buchungsstapel führt sie zum Tag der Zahlung mit der Steuer, die an ihr steht. In welchem Zeitraum ein solcher Umsatz der Regelbesteuerung unterliegt, regelt UStAE 19.7 Abs. 1 nicht ausdrücklich — Ihre Kanzlei entscheidet.',
					'%1$s Bestellungen wurden vor Ihrem Wechsel zur Regelbesteuerung am %2$s aufgegeben und danach bezahlt: %3$s. Der Buchungsstapel führt sie zum Tag der Zahlung mit der Steuer, die an ihnen steht. In welchem Zeitraum ein solcher Umsatz der Regelbesteuerung unterliegt, regelt UStAE 19.7 Abs. 1 nicht ausdrücklich — Ihre Kanzlei entscheidet.',
					count( $nummern ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $nummern ) ),
				\Saldofest\Format::date_de( $bis ),
				self::nummern( $nummern )
			),
			'fix_url'  => null,
		);
	}

	/**
	 * G27 als reine Regel: Bestellungen mit eingegangener Anzahlung (Paket 3, [797] 5, [816]; LGP-5156-010,
	 * LGP-0435-006, LGP-0207-001).
	 *
	 * Saldofest bucht Bestellungen in einem Status einer Anzahlung nicht (`OrderSnapshots::ANZAHLUNG`). Die Umsatzsteuer
	 * einer Anzahlung entsteht aber mit ihrem Eingang (§ 13 Abs. 1 Nr. 1 Buchst. a Satz 4 UStG); gebucht wird sie als
	 * erhaltene Anzahlung, nicht als Erloes - das kann Saldofest aus WooCommerce nicht ableiten (wie viel bezahlt ist,
	 * fuehrt jede Erweiterung anders). Der Satz sagt es der Kanzlei, die ihn auf dem Blatt liest, und warnt vor dem Rat,
	 * den der Satz zu shop-eigenen Status gab: Eine Anzahlung auf „Abgeschlossen“ gesetzt buchte als Umsatz, bevor
	 * geliefert ist. Gelb und ohne Link.
	 *
	 * @param array<int, string> $nummern Bestellnummern.
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 */
	public static function anzahlung_finding( array $nummern ): ?array {
		if ( array() === $nummern ) {
			return null;
		}
		return array(
			'code'     => 'G27',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of orders, 2: order numbers */
				_n(
					'%1$s Bestellung steht auf „Teilweise bezahlt“ — eine Anzahlung ist eingegangen: %2$s. Der Buchungsstapel nimmt Bestellungen in diesem Status nicht auf. Die Umsatzsteuer einer Anzahlung entsteht aber schon mit ihrem Eingang (§ 13 Abs. 1 Nr. 1 Buchst. a Satz 4 UStG); Ihre Kanzlei bucht sie als erhaltene Anzahlung. Setzen Sie die Bestellung nicht von Hand auf „Abgeschlossen“, bevor geliefert ist — dann steht sie im Buchungsstapel als Umsatz.',
					'%1$s Bestellungen stehen auf „Teilweise bezahlt“ — eine Anzahlung ist eingegangen: %2$s. Der Buchungsstapel nimmt Bestellungen in diesem Status nicht auf. Die Umsatzsteuer einer Anzahlung entsteht aber schon mit ihrem Eingang (§ 13 Abs. 1 Nr. 1 Buchst. a Satz 4 UStG); Ihre Kanzlei bucht sie als erhaltene Anzahlung. Setzen Sie die Bestellungen nicht von Hand auf „Abgeschlossen“, bevor geliefert ist — dann stehen sie im Buchungsstapel als Umsatz.',
					count( $nummern ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $nummern ) ),
				self::nummern( $nummern )
			)
			// Durchsicht Paket 4 ([836]): Mit Saldofests Rechnungsstellung entsteht die Rechnung erst, wenn die Bestellung
			// ganz bezahlt ist - ueber den ganzen Betrag. Eine Anzahlungsrechnung, die der Haendler selbst ausgestellt hat,
			// zieht sie nicht ab (§ 14 Abs. 5 Satz 2 UStG); die Steuer stuende zweimal auf Rechnungen (§ 14c UStG).
			. ( \Saldofest\Invoice\InvoiceSettings::active()
				? ' ' . __( 'Ihre Rechnung stellt Saldofest erst aus, wenn die Bestellung ganz bezahlt ist – über den ganzen Betrag. Haben Sie über eine Anzahlung selbst eine Rechnung ausgestellt, muss die Schlussrechnung sie abziehen (§ 14 Abs. 5 Satz 2 UStG); das tut Saldofests Rechnung nicht. Stornieren Sie sie dann und stellen Sie die Schlussrechnung selbst aus.', 'saldofest' )
				: '' ),
			'fix_url'  => null,
		);
	}

	/**
	 * G29 als reine Regel: Versand und Gebuehren, deren Steuer nicht den Saetzen der Ware folgt.
	 *
	 * Als Nebenleistung teilen sie das Schicksal der Ware (UStAE 3.10 Abs. 5); liegt Ware zu mehreren Saetzen im Korb,
	 * sind sie den unterschiedlich besteuerten Waren zuzuordnen, nach geeigneten Merkmalen, z. B. nach dem Verhaeltnis der
	 * Werte oder Gewichte (UStAE 14.5 Abs. 21 Satz 2 und 3). Geschaetzt wird nach Werten (`OrderSnapshots::nebenkosten()`);
	 * eine schon aufgeteilte Zeile - auch nach Gewicht - wird nie gemeldet.
	 *
	 * Gebucht wird, wie WooCommerce besteuert hat - die Rechnung an den Kaeufer weist genau das aus. Ob berichtigt wird,
	 * entscheidet die Kanzlei (bei Unternehmern schuldet der Haendler einen zu hoch ausgewiesenen Betrag nach § 14c
	 * UStG). Der Satz nennt deshalb die Tatsache, die geschaetzte Abweichung und die Methode, nicht „Sie zahlen zu
	 * viel“. Gelb, je Monat zusammengefasst, ohne Link: Im Monat ist nichts zu beheben; fuer kuenftige Bestellungen
	 * hilft eine Erweiterung, die Versand und Gebuehren anteilig besteuert.
	 *
	 * @param iterable $orders Die Momentaufnahmen des Monats.
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function nebenkosten_finding( iterable $orders ): ?array {
		$nummern  = array();
		$summe    = 0;
		$nullsatz = false;
		foreach ( $orders as $order ) {
			if ( ! isset( $order['nebenkosten_cents'] ) ) {
				continue;
			}
			$nummern[] = (string) $order['order_number'];
			$summe    += (int) $order['nebenkosten_cents'];
			$nullsatz  = $nullsatz || true === ( $order['nebenkosten_nullsatz'] ?? false );
		}
		if ( array() === $nummern ) {
			return null;
		}
		// Der Code steht vor dem Satz, wie in jedem Befund dieser Datei: `DerHandgriffHatEinenWegTest` liest den Satz dem
		// Code zu, der ihm vorangeht.
		$befund = array(
			'code'     => 'G29',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of orders, 2: order numbers, 3: estimated amount with its currency sign, e.g. "1,55 €", 4: "weniger" or "mehr" */
				_n(
					'Bei %1$s Bestellung folgt die Steuer auf Versand oder Gebühren nicht den Steuersätzen der Waren: %2$s. Versand und Gebühren teilen umsatzsteuerlich das Schicksal der Ware; nach dem Verhältnis der Warenentgelte aufgeteilt, wären es geschätzt %3$s Umsatzsteuer %4$s. Gebucht wird, wie WooCommerce besteuert hat — ob berichtigt wird, entscheidet Ihre Kanzlei. Germanized und German Market können Versand und Gebühren anteilig besteuern.',
					'Bei %1$s Bestellungen folgt die Steuer auf Versand oder Gebühren nicht den Steuersätzen der Waren: %2$s. Versand und Gebühren teilen umsatzsteuerlich das Schicksal der Ware; nach dem Verhältnis der Warenentgelte aufgeteilt, wären es geschätzt %3$s Umsatzsteuer %4$s. Gebucht wird, wie WooCommerce besteuert hat — ob berichtigt wird, entscheidet Ihre Kanzlei. Germanized und German Market können Versand und Gebühren anteilig besteuern.',
					count( $nummern ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $nummern ) ),
				// LGP-0205-015 ([818]): jede Bestellung einmal, der Rest als Zahl.
				self::nummern( $nummern ),
				\Saldofest\Money::format_eur( abs( $summe ) ),
				$summe > 0 ? __( 'weniger', 'saldofest' ) : __( 'mehr', 'saldofest' )
			),
			'fix_url'  => null,
		);
		if ( $nullsatz ) {
			$befund['text'] .= ' ' . __( 'Darunter sind Körbe mit Ware zu 0 % oder ohne Steuer — dort ist die Abweichung am größten.', 'saldofest' );
		}
		return $befund;
	}

	/**
	 * G25 als reine Regel: Bestellungen, die eine Geschenkkarte ganz oder teilweise bezahlt hat (Paket 3, [801],
	 * LGP-0426-002).
	 *
	 * WooCommerce Gift Cards senkt die Bestellsumme und laesst Positionen und Steuer stehen. Saldofest bucht die
	 * Lieferung mit dem vollen Entgelt und den Teil, den die Karte bezahlt hat, gegen das Gutscheinkonto - richtig fuer
	 * einen Mehrzweck-Gutschein. War die Karte ein Einzweck-Gutschein, ist die Steuer auf diesen Teil schon beim Verkauf
	 * entstanden; das kann Saldofest an der Einloesung nicht sehen, also sagt es der Satz. Gelb und ohne Link: Bei einem
	 * Mehrzweck-Gutschein ist nichts zu tun.
	 *
	 * @param iterable $orders Die Momentaufnahmen des Monats.
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function gutschein_karten_finding( iterable $orders ): ?array {
		$nummern = array();
		foreach ( $orders as $order ) {
			if ( (int) ( $order['gutschein_eingeloest_cents'] ?? 0 ) > 0 ) {
				$nummern[] = (string) $order['order_number'];
			}
		}
		if ( array() === $nummern ) {
			return null;
		}
		return array(
			'code'     => 'G25',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of orders, 2: order numbers */
				_n(
					'%1$s Bestellung wurde ganz oder teilweise mit einer Geschenkkarte bezahlt: %2$s. Im Buchungsstapel steht der Umsatz mit dem vollen Entgelt und der Betrag der Karte gegen das Gutscheinkonto, auf dem ihr Verkauf steht. Bei einem Mehrzweck-Gutschein ist nichts zu tun. War die Karte ein Einzweck-Gutschein, wurde die Steuer schon beim Verkauf gebucht — dann besprechen Sie diese Bestellung mit Ihrer Kanzlei.',
					'%1$s Bestellungen wurden ganz oder teilweise mit einer Geschenkkarte bezahlt: %2$s. Im Buchungsstapel steht der Umsatz mit dem vollen Entgelt und der Betrag der Karte gegen das Gutscheinkonto, auf dem ihr Verkauf steht. Bei einem Mehrzweck-Gutschein ist nichts zu tun. War die Karte ein Einzweck-Gutschein, wurde die Steuer schon beim Verkauf gebucht — dann besprechen Sie diese Bestellungen mit Ihrer Kanzlei.',
					count( $nummern ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $nummern ) ),
				self::nummern( $nummern )
			),
			'fix_url'  => null,
		);
	}

	/**
	 * Ab dieser Summe der Einnahmen des laufenden Jahres warnt G39 den Kleinunternehmer (Paket 3, [823]): vier Fuenftel
	 * der Grenze des § 19 Abs. 1 UStG.
	 */
	public const KLEINUNTERNEHMER_VORWARNUNG_CENTS = 8000000;

	/** Die Grenze des laufenden Jahres nach § 19 Abs. 1 UStG (seit 2025 hart). */
	public const KLEINUNTERNEHMER_GRENZE_CENTS = 10000000;

	/**
	 * Die Grenze des Vorjahres nach § 19 Abs. 1 UStG: Wer im laufenden Jahr mehr einnimmt, ist im naechsten keine
	 * Kleinunternehmerin mehr. Saldofest prueft sie nicht (es kennt nur diesen Shop); G39 und die Einstellungen nennen sie.
	 */
	public const KLEINUNTERNEHMER_VORJAHR_CENTS = 2500000;

	/**
	 * Die Umsatzschwelle des § 3c Abs. 4 UStG fuer Lieferungen an Privatkunden im EU-Ausland. Saldofest zaehlt sie nicht
	 * (sie zaehlt alle Vertriebswege); G3, G18, G19 und G22 nennen sie.
	 */
	public const FERNVERKAUF_SCHWELLE_CENTS = 1000000;

	/**
	 * G32 als reine Regel: Erstattungen, die WooCommerce nicht selbst beim Zahlungsdienst ausgeloest hat (Paket 3, [823];
	 * LGP-0291-005).
	 *
	 * Saldofest bucht eine Erstattung im Monat, in dem sie im Shop angelegt wurde. § 17 Abs. 1 Satz 8 UStG berichtigt im
	 * Zeitraum der Aenderung, und ist das Entgelt vereinnahmt, entsteht der Anspruch erst mit der Rueckgewaehr (UStAE 17.1
	 * Abs. 8): Ueber die Schnittstelle des Zahlungsdienstes fallen Anlegen und Rueckzahlung zusammen, bei einer manuellen
	 * Erstattung nicht zwingend - der Haendler legt sie am 31. an und ueberweist am 2. Welcher Tag es war, steht nirgends
	 * im Shop; der Satz nennt die Erstattungen und die Regel, die Kanzlei bucht um, wo noetig. `refunded_payment` ist auch
	 * bei einer Erstattung falsch, die ein Zahlungs-Plugin nach einer Rueckzahlung im Konto des Anbieters nachtraegt
	 * ([821], Zaehlweise) - deshalb sagt der Satz „nicht selbst ausgeloest“, nicht „von Hand“. Gelb, eine Zeile je Monat,
	 * mit dem Weg zur einen Bestellung oder in die Liste.
	 *
	 * @param iterable        $refunds             Die gebuchten Erstattungsteile des Monats (je Satz einer).
	 * @param array<int, int> $ohne_zahlungsdienst Kennungen der Erstattungen ohne Ausloesung beim Zahlungsdienst.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $refunds
	 */
	public static function zahlungsdienst_finding( iterable $refunds, array $ohne_zahlungsdienst ): ?array {
		$ohne         = array_flip( array_map( 'intval', $ohne_zahlungsdienst ) );
		$erstattungen = array();
		$bestellungen = array();
		foreach ( $refunds as $teil ) {
			$kennung = (int) ( $teil['woo_refund_id'] ?? 0 );
			if ( ! isset( $ohne[ $kennung ] ) ) {
				continue;
			}
			$erstattungen[ $kennung ]                       = true;
			$bestellungen[ (string) $teil['order_number'] ] = (int) ( $teil['parent_order_id'] ?? 0 );
		}
		if ( array() === $erstattungen ) {
			return null;
		}
		return array_merge(
			array(
				'code'     => 'G32',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of refunds, 2: order numbers */
					_n(
						'%1$s Erstattung hat WooCommerce nicht selbst beim Zahlungsdienst ausgelöst; sie wurde manuell erstattet oder von einem Zahlungs-Plugin nachgetragen: Bestellung %2$s. Eine Erstattung steht im Buchungsstapel des Monats, in dem sie im Shop angelegt wurde; maßgeblich für die Umsatzsteuer ist der Tag der Rückzahlung (§ 17 UStG). Haben Sie das Geld in einem anderen Monat zurückgezahlt, sagen Sie es Ihrer Kanzlei – die Minderung gehört in jenen Monat.',
						'%1$s Erstattungen hat WooCommerce nicht selbst beim Zahlungsdienst ausgelöst; sie wurden manuell erstattet oder von einem Zahlungs-Plugin nachgetragen: Bestellung %2$s. Eine Erstattung steht im Buchungsstapel des Monats, in dem sie im Shop angelegt wurde; maßgeblich für die Umsatzsteuer ist der Tag der Rückzahlung (§ 17 UStG). Haben Sie das Geld in einem anderen Monat zurückgezahlt, sagen Sie es Ihrer Kanzlei – die Minderung gehört in jenen Monat.',
						count( $erstattungen ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $erstattungen ) ),
					self::nummern( array_map( 'strval', array_keys( $bestellungen ) ) )
				),
			),
			self::weg_zu( $bestellungen, \Saldofest\Admin\OrderLinks::list_path() )
		);
	}

	/**
	 * G33 als reine Regel: Der Shop rechnet nicht mit zwei Nachkommastellen (Paket 3, [823]; LGP-0223-007).
	 *
	 * WooCommerce rechnet Summen in Einheiten von 10^-Stellen und rundet die Steuer jeder Position in diesen Einheiten
	 * (`wc_round_tax_total()`): Bei 0 Stellen traegt ein Buch zu 10 € mit 7 % 1,00 € statt 0,65 € Steuer, und so steht es
	 * auf der Rechnung. Die Regel ueber die Summen der Bestellung hielt fast jede solche Bestellung an und schickte zur
	 * Rundungseinstellung; seither nennt sie diese Ursache (`text_dezimalstellen`). Bei mehr als zwei
	 * Stellen rundet Saldofest jeden Betrag auf den Cent. Die Einstellung gilt dem Shop, nicht einer Bestellung - der
	 * Fund steht, solange sie so steht, mit dem Weg zur Seite von WooCommerce.
	 *
	 * @param int $stellen Nachkommastellen des Shops (`Shopfakten::preisstellen()`).
	 * @return array<string, mixed>|null
	 */
	public static function preisstellen_finding( int $stellen ): ?array {
		if ( 2 === $stellen ) {
			return null;
		}
		return array(
			'code'      => 'G33',
			'severity'  => 'yellow',
			'text'      => $stellen < 2
				? sprintf(
					/* translators: 1: decimals of the shop's prices (0 or 1), 2: price of the example book, e.g. "10 €", 3: its tax rounded to whole euros, e.g. "1,00 €", 4: its exact tax, e.g. "0,65 €" */
					_n(
						'Ihr Shop rechnet Preise mit %1$d Nachkommastelle (WooCommerce · Einstellungen · Allgemein, „Anzahl Dezimalstellen“). WooCommerce rundet dann auch die Umsatzsteuer jeder Position auf diese Stelle: Ein Buch zu %2$s mit 7 %% trägt bei 0 Stellen %3$s statt %4$s Steuer, und so steht es auf der Rechnung. Passt die Steuer einer Bestellung deshalb nicht mehr zu ihrer Summe, nimmt der Buchungsstapel die Bestellung nicht auf (R15). Stellen Sie die Anzahl auf 2.',
						'Ihr Shop rechnet Preise mit %1$d Nachkommastellen (WooCommerce · Einstellungen · Allgemein, „Anzahl Dezimalstellen“). WooCommerce rundet dann auch die Umsatzsteuer jeder Position auf diese Stellen: Ein Buch zu %2$s mit 7 %% trägt bei 0 Stellen %3$s statt %4$s Steuer, und so steht es auf der Rechnung. Passt die Steuer einer Bestellung deshalb nicht mehr zu ihrer Summe, nimmt der Buchungsstapel die Bestellung nicht auf (R15). Stellen Sie die Anzahl auf 2.',
						$stellen,
						'saldofest'
					),
					$stellen,
					Money::format_eur_ganz( 1000 ),
					Money::format_eur( 100 ),
					Money::format_eur( 65 )
				)
				: sprintf(
					/* translators: %d: decimals of the shop's prices (3 or more) */
					__( 'Ihr Shop rechnet Preise mit %d Nachkommastellen (WooCommerce · Einstellungen · Allgemein, „Anzahl Dezimalstellen“). Eine Buchung kennt nur Cent: Saldofest rundet jeden Betrag auf zwei Stellen, und die Summen einer Bestellung können dadurch um Cent von ihrer Rechnung abweichen. Stellen Sie die Anzahl auf 2.', 'saldofest' ),
					$stellen
				),
			'fix_url'   => 'admin.php?page=wc-settings&tab=general',
			'fix_label' => __( 'WooCommerce-Einstellungen öffnen', 'saldofest' ),
		);
	}

	/**
	 * G34 als reine Regel: Erstattungen zu Bestellungen, die es im Shop nicht mehr gibt (Paket 3, [823]; LGP-0224-013).
	 *
	 * Gebucht werden sie nicht - eine Gegenbuchung ohne den Erloes daneben waere erfunden (A2-7). Bis hierher nannte sie
	 * nur das Begleitblatt ([821]: mit Datum, Betrag und Steuer); der Haendler erfuhr auf keinem Bildschirm davon, dass
	 * Geld zurueckging, das niemand bucht. Die gelöschte Bestellung laesst sich nicht oeffnen - ein Link gibt es nicht,
	 * der Satz nennt ihre Kennung.
	 *
	 * @param array<int, array<string, mixed>> $verwaist Die Eintraege der Liste `orphaned` (`OrderSnapshots::refund_parts()`).
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 */
	public static function verwaist_finding( array $verwaist ): ?array {
		$kennungen = array();
		$eltern    = array();
		$summe     = 0;
		foreach ( $verwaist as $eintrag ) {
			$kennung = (int) ( $eintrag['woo_refund_id'] ?? 0 );
			if ( isset( $kennungen[ $kennung ] ) ) {
				continue;
			}
			$kennungen[ $kennung ] = true;
			$eltern[]              = (string) (int) ( $eintrag['parent_order_id'] ?? 0 );
			$summe                += abs( (int) ( $eintrag['amount_cents'] ?? 0 ) );
		}
		if ( array() === $kennungen ) {
			return null;
		}
		return array(
			'code'     => 'G34',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of refunds, 2: amount, 3: ids of the deleted orders */
				_n(
					'%1$s Erstattung über %2$s gehört zu einer Bestellung, die es im Shop nicht mehr gibt (Kennung der gelöschten Bestellung: %3$s). Der Buchungsstapel führt sie nicht – eine Gegenbuchung ohne den Umsatz daneben wäre erfunden. Das Geld ist trotzdem zurückgeflossen: Sie steht mit Datum, Betrag und Steuer auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln.',
					'%1$s Erstattungen über %2$s gehören zu Bestellungen, die es im Shop nicht mehr gibt (Kennungen der gelöschten Bestellungen: %3$s). Der Buchungsstapel führt sie nicht – eine Gegenbuchung ohne den Umsatz daneben wäre erfunden. Das Geld ist trotzdem zurückgeflossen: Sie stehen mit Datum, Betrag und Steuer auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln.',
					count( $kennungen ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $kennungen ) ),
				Money::format_eur( $summe ),
				self::nummern( $eltern )
			),
			'fix_url'  => null,
		);
	}

	/**
	 * G47 als reine Regel: Rechnungen des Monats, die gelten, deren Bestellung aber nicht gebucht wird.
	 *
	 * Das Rechnungsmodul setzt bei „Storniert“, „Fehlgeschlagen“, Papierkorb und Loeschen einen Hinweis
	 * mit Storno-Vorschlag. Die Pruefliste aber hielt keine geltende Rechnung gegen die Buchung: Wer den Hinweis schloss
	 * oder nie in den Reiter E-Rechnung sah, exportierte einen Monat ohne den Umsatz zu einer Rechnung, die beim Kaeufer
	 * liegt - und das Belegbilder-Paket ohne ihr Bild. Gemeldet wird im Monat der Rechnung (ihr Tag der Ausstellung),
	 * gelb: Ob der Verkauf stattfand, weiss nur der Haendler, und beide Auswege stehen im Satz.
	 *
	 * @param array<int, array{rechnung: string, bestellung: string, kennung: int, lage: string}> $faelle Aus `Shopfakten::rechnungen_ohne_buchung()`.
	 * @return array<string, mixed>|null
	 */
	public static function rechnung_ohne_buchung_finding( array $faelle ): ?array {
		$faelle = array_values( $faelle );
		if ( array() === $faelle ) {
			return null;
		}
		$liste = array();
		foreach ( $faelle as $fall ) {
			$rechnung   = (string) $fall['rechnung'];
			$bestellung = (string) $fall['bestellung'];
			switch ( (string) $fall['lage'] ) {
				case 'papierkorb':
					/* translators: 1: invoice number, 2: order number */
					$liste[] = sprintf( __( '%1$s zu Bestellung %2$s (im Papierkorb)', 'saldofest' ), $rechnung, $bestellung );
					break;
				case 'geloescht':
					/* translators: 1: invoice number, 2: order number */
					$liste[] = sprintf( __( '%1$s zu Bestellung %2$s (gelöscht)', 'saldofest' ), $rechnung, $bestellung );
					break;
				default:
					$liste[] = sprintf(
						/* translators: 1: invoice number, 2: order number, 3: order status as WooCommerce names it */
						__( '%1$s zu Bestellung %2$s („%3$s“)', 'saldofest' ),
						$rechnung,
						$bestellung,
						\Saldofest\Extf\OrderStatuses::LABELS_DE[ 'fehlgeschlagen' === (string) $fall['lage'] ? 'failed' : 'cancelled' ]
					);
			}
		}
		$anzahl = count( $faelle );
		return array(
			'code'      => 'G47',
			'severity'  => 'yellow',
			'text'      => sprintf(
				/* translators: 1: number of invoices, 2: invoices with their orders */
				_n(
					'%1$s Rechnung gilt weiter, ihre Bestellung wird aber nicht gebucht: %2$s. Im Buchungsstapel fehlt damit der Umsatz zu einer Rechnung, die Ihre Kundschaft hat, und im Belegbilder-Paket fehlt sie. Fand der Verkauf nicht statt, heben Sie die Rechnung im Bereich „E-Rechnung“ mit einer Stornorechnung auf (§ 14c Abs. 2 UStG). Fand er statt, setzen Sie die Bestellung wieder auf „Abgeschlossen“ oder holen Sie sie aus dem Papierkorb; ist sie gelöscht, geben Sie die Rechnung Ihrer Kanzlei, damit sie von Hand gebucht wird.',
					'%1$s Rechnungen gelten weiter, ihre Bestellungen werden aber nicht gebucht: %2$s. Im Buchungsstapel fehlt damit der Umsatz zu Rechnungen, die Ihre Kundschaft hat, und im Belegbilder-Paket fehlen sie. Fand ein Verkauf nicht statt, heben Sie die Rechnung im Bereich „E-Rechnung“ mit einer Stornorechnung auf (§ 14c Abs. 2 UStG). Fand er statt, setzen Sie die Bestellung wieder auf „Abgeschlossen“ oder holen Sie sie aus dem Papierkorb; ist sie gelöscht, geben Sie die Rechnung Ihrer Kanzlei, damit sie von Hand gebucht wird.',
					$anzahl,
					'saldofest'
				),
				\Saldofest\Format::count( $anzahl ),
				self::nummern( $liste )
			),
			// Eine Rechnung: die Liste mit ihrer Nummer im Suchfeld - dort steht ihre Zeile mit dem Storno.
			'fix_url'   => \Saldofest\Admin\InvoiceTab::rechnungen_pfad( 1 === $anzahl ? array( 'sf_search' => (string) $faelle[0]['rechnung'] ) : array() ),
			'fix_label' => __( 'Rechnungen öffnen', 'saldofest' ),
		);
	}

	/**
	 * G48 als reine Regel: Bestellungen, die nicht aus dem Bestellvorgang des Shops stammen - aus einer Kasse, von einem
	 * Marktplatz oder ueber die WooCommerce-Schnittstelle angelegt.
	 *
	 * Der Stapel bucht sie wie jede Bestellung; die Website sagt das, die Pruefliste nannte sie nie. Eine Bestellung aus
	 * der Schnittstelle steht immer da - eine eingespielte Altbestellung bucht im Monat des Einspielens, gleich ob sie eine
	 * Rechnung bekam; die Bezeichnung stimmt fuer sie wie fuer den neuen Verkauf eines Bestellprogramms. Bucht die
	 * Kanzlei dieselben Umsaetze schon aus dem Kassenabschluss, der Marktplatzabrechnung oder dem frueheren System, stehen
	 * sie doppelt in der Buchhaltung - welcher Weg bucht, sprechen Haendler und Kanzlei ab. Gelb, ohne Link: Im Shop ist
	 * nichts zu aendern.
	 *
	 * @param iterable           $orders  Die gebuchten Bestellungen des Monats.
	 * @param array<int, string> $kanaele Kennung => Kanal (`Shopfakten::kanal_bestellungen()`).
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function kanal_finding( iterable $orders, array $kanaele ): ?array {
		$liste = array();
		foreach ( $orders as $order ) {
			$kanal = $kanaele[ (int) ( $order['woo_order_id'] ?? 0 ) ] ?? null;
			if ( null === $kanal ) {
				continue;
			}
			$nummer = (string) $order['order_number'];
			switch ( $kanal ) {
				case 'kasse':
					/* translators: %s: order number */
					$liste[ $nummer ] = sprintf( __( '%s (Kasse)', 'saldofest' ), $nummer );
					break;
				case 'marktplatz':
					/* translators: %s: order number */
					$liste[ $nummer ] = sprintf( __( '%s (Marktplatz)', 'saldofest' ), $nummer );
					break;
				default:
					/* translators: %s: order number */
					$liste[ $nummer ] = sprintf( __( '%s (über die WooCommerce-Schnittstelle angelegt)', 'saldofest' ), $nummer );
			}
		}
		if ( array() === $liste ) {
			return null;
		}
		$anzahl = count( $liste );
		return array(
			'code'     => 'G48',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of orders, 2: order numbers with their channel */
				_n(
					'%1$s Bestellung stammt nicht aus dem Bestellvorgang Ihres Shops: %2$s. Der Buchungsstapel bucht sie wie jede Bestellung; ohne Rechnung trägt die Buchung die Bestellnummer im Belegfeld. Bucht Ihre Kanzlei diesen Umsatz schon aus dem Kassenabschluss, der Abrechnung des Marktplatzes oder Ihrem früheren System, steht er doppelt in der Buchhaltung. Sprechen Sie mit Ihrer Kanzlei ab, welcher Weg ihn bucht.',
					'%1$s Bestellungen stammen nicht aus dem Bestellvorgang Ihres Shops: %2$s. Der Buchungsstapel bucht sie wie jede Bestellung; ohne Rechnung trägt die Buchung die Bestellnummer im Belegfeld. Bucht Ihre Kanzlei diese Umsätze schon aus dem Kassenabschluss, der Abrechnung des Marktplatzes oder Ihrem früheren System, stehen sie doppelt in der Buchhaltung. Sprechen Sie mit Ihrer Kanzlei ab, welcher Weg sie bucht.',
					$anzahl,
					'saldofest'
				),
				\Saldofest\Format::count( $anzahl ),
				self::nummern( array_values( $liste ) )
			),
			'fix_url'  => null,
		);
	}

	/**
	 * G35 als reine Regel: Erstattungen ohne ausgewiesene Steuer auf eine besteuerte Position (Paket 3, [823];
	 * LGP-5156-006).
	 *
	 * Dieselbe Frage wie das Begleitblatt ([821], `ExportService::erstattungen_ohne_steuer()`): Satz ueber null, Steuer
	 * null, nicht nach dem Verhaeltnis der Entgelte gerechnet. Gebucht wird richtig - die Minderung zum Satz der
	 * Position, DATEV rechnet die Steuer daraus. Aber die Gutschrift an den Kunden weist keine Steuer aus, und ein
	 * Geschaeftskunde berichtigt seine Vorsteuer nur nach einer Rechnungskorrektur, die sie ausweist (§ 17 Abs. 1 Satz 2
	 * UStG). Bis hierher sagte es nur das Blatt der Kanzlei; den Beleg korrigieren kann nur der Haendler.
	 *
	 * @param iterable $refunds Die gebuchten Erstattungsteile des Monats.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $refunds
	 */
	public static function ohne_steuer_finding( iterable $refunds ): ?array {
		$nummern = \Saldofest\Export\ExportService::erstattungen_ohne_steuer( $refunds );
		if ( array() === $nummern ) {
			return null;
		}
		$wege = array();
		foreach ( $refunds as $teil ) {
			if ( in_array( (string) ( $teil['order_number'] ?? '' ), $nummern, true ) ) {
				$wege[ (string) $teil['order_number'] ] = (int) ( $teil['parent_order_id'] ?? 0 );
			}
		}
		return array_merge(
			array(
				'code'     => 'G35',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers */
					_n(
						'Zu %1$s Bestellung gibt es eine Erstattung, deren Beleg im Shop keine Umsatzsteuer ausweist, obwohl sie eine besteuerte Position mindert: %2$s. Der Buchungsstapel führt die Minderung zum Steuersatz der Position; die Steuer daraus errechnet DATEV. Ist der Kunde ein Unternehmen, berichtigt er seine Vorsteuer nur nach einer Rechnungskorrektur, die die Steuer ausweist (§ 17 Abs. 1 Satz 2 UStG) – stellen Sie ihm eine aus. Bei Privatkunden ist nichts zu tun.',
						'Zu %1$s Bestellungen gibt es eine Erstattung, deren Beleg im Shop keine Umsatzsteuer ausweist, obwohl sie eine besteuerte Position mindert: %2$s. Der Buchungsstapel führt die Minderung zum Steuersatz der Position; die Steuer daraus errechnet DATEV. Ist der Kunde ein Unternehmen, berichtigt er seine Vorsteuer nur nach einer Rechnungskorrektur, die die Steuer ausweist (§ 17 Abs. 1 Satz 2 UStG) – stellen Sie ihm eine aus. Bei Privatkunden ist nichts zu tun.',
						count( $nummern ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $nummern ) ),
					self::nummern( $nummern )
				),
			),
			self::weg_zu( $wege, \Saldofest\Admin\OrderLinks::list_path() )
		);
	}

	/**
	 * G36 als reine Regel: Verschiedene Bestell- oder Rechnungsnummern, die in DATEV dieselbe Belegnummer werden (Paket 3,
	 * [823]; LGP-0207-006).
	 *
	 * Belegfeld 1 nimmt nur Buchstaben, Ziffern und `$ & % * + - /` auf; `Extf\Belegfeld` ersetzt den Rest, und
	 * „WC-1_2“, „WC-1 2“ und „WC-1.2“ werden alle „WC-1-2“. Die Buchungen stimmen, aber die Kanzlei findet unter einer
	 * Belegnummer zwei Belege, und nichts sagte es. Gefragt wird mit denselben Rohwerten wie der Schreiber
	 * (`LinePipeline::document_reference()`: die Rechnung in Kraft vor der Bestellnummer), ueber die Bestellungen des Monats
	 * und die Eltern seiner Erstattungen, deren Zeilen dieselbe Belegnummer tragen. Dieselbe Nummer zweimal ist ein
	 * anderer Fall - hier zaehlt, dass VERSCHIEDENE Nummern zusammenfallen. Gelb, ohne Link: Eine vergebene Nummer laesst
	 * sich nicht mehr aendern.
	 *
	 * @param iterable $orders         Die Momentaufnahmen des Monats.
	 * @param iterable $context_orders Die Eltern seiner Erstattungen aus frueheren Monaten.
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 * @phpstan-param iterable<int, array<string, mixed>> $context_orders
	 */
	public static function belegnummern_finding( iterable $orders, iterable $context_orders = array() ): ?array {
		$roh_je_beleg = array();
		// Die Notizen der Bereinigung braucht nur der Schreiber (das Blatt nennt jede bereinigte Nummer); hier zaehlt der Wert.
		$notizen = array();
		$index   = array();
		foreach ( array( $orders, $context_orders ) as $liste ) {
			foreach ( $liste as $order ) {
				$roh                           = isset( $order['invoice_number'] ) && '' !== (string) $order['invoice_number']
					? (string) $order['invoice_number']
					: (string) $order['order_number'];
				$wert                          = \Saldofest\Extf\Belegfeld::clean_into( $notizen, $roh, 'B' . (int) $order['woo_order_id'], 'order', $index );
				$roh_je_beleg[ $wert ][ $roh ] = true;
			}
		}
		$kollisionen = array();
		foreach ( $roh_je_beleg as $wert => $rohe ) {
			if ( count( $rohe ) > 1 ) {
				$liste = array_map( 'strval', array_keys( $rohe ) );
				usort( $liste, 'strnatcmp' );
				$kollisionen[ (string) $wert ] = $liste;
			}
		}
		if ( array() === $kollisionen ) {
			return null;
		}
		uksort( $kollisionen, 'strnatcmp' );
		$teile = array();
		foreach ( array_slice( $kollisionen, 0, self::JE_BESTELLUNG_MAX, true ) as $wert => $rohe ) {
			$teile[] = sprintf(
				/* translators: 1: the document number in DATEV, 2: the shop's numbers it stands for */
				__( '„%1$s“ für %2$s', 'saldofest' ),
				(string) $wert,
				\Saldofest\Format::enumerate( array_map( static fn( string $r ): string => '„' . self::lesbar( $r ) . '“', $rohe ) )
			);
		}
		$liste = implode( '; ', $teile );
		if ( count( $kollisionen ) > self::JE_BESTELLUNG_MAX ) {
			$liste = sprintf(
				/* translators: 1: the first five collisions, 2: how many more there are */
				__( '%1$s und %2$s weitere', 'saldofest' ),
				$liste,
				\Saldofest\Format::count( count( $kollisionen ) - self::JE_BESTELLUNG_MAX )
			);
		}
		return array(
			'code'     => 'G36',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of document numbers, 2: the document numbers with the shop's numbers they stand for */
				_n(
					'%1$s Belegnummer steht in DATEV für verschiedene Nummern aus Ihrem Shop: %2$s. Belegfeld 1 nimmt nur Buchstaben, Ziffern und wenige Zeichen auf; Saldofest ersetzt die übrigen, und dabei fallen verschiedene Nummern zusammen. Die Buchungen stimmen, aber Ihre Kanzlei findet unter einer Belegnummer Belege zu verschiedenen Bestellungen. Vergeben Sie Bestell- und Rechnungsnummern möglichst nur aus Buchstaben, Ziffern und Bindestrichen.',
					'%1$s Belegnummern stehen in DATEV für verschiedene Nummern aus Ihrem Shop: %2$s. Belegfeld 1 nimmt nur Buchstaben, Ziffern und wenige Zeichen auf; Saldofest ersetzt die übrigen, und dabei fallen verschiedene Nummern zusammen. Die Buchungen stimmen, aber Ihre Kanzlei findet unter einer Belegnummer Belege zu verschiedenen Bestellungen. Vergeben Sie Bestell- und Rechnungsnummern möglichst nur aus Buchstaben, Ziffern und Bindestrichen.',
					count( $kollisionen ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $kollisionen ) ),
				$liste
			),
			'fix_url'  => null,
		);
	}

	/**
	 * Eine Nummer aus dem Shop, lesbar gemacht: ungueltige Bytes werden U+FFFD (`Cp1252::scrub()`), damit ein Satz, der
	 * sie zitiert, nicht als Ganzes verschwindet (`esc_html()` leert eine Zeichenkette mit ungueltigem UTF-8).
	 *
	 * @param string $roh Die Nummer, wie WooCommerce sie fuehrt.
	 */
	private static function lesbar( string $roh ): string {
		return \Saldofest\Extf\Cp1252::scrub( $roh );
	}

	/**
	 * G37 als reine Regel: Artikel, die Germanized als differenzbesteuert fuehrt, mit Umsatzsteuer gebucht (Paket 3,
	 * [797] 5, [823]; LGP-0287-004 nach der Empfehlung).
	 *
	 * Germanized kennzeichnet ein Produkt (`_differential_taxation` = `yes`), berechnet die Steuer aber ueber die
	 * Steuerklasse: In der Bestellung steht dann in der Regel Steuer auf den vollen Preis, und so bucht Saldofest - als
	 * Regelbesteuerung, wie ausgewiesen (Grenze `differenzbesteuerung`). Wer mit gesondertem Steuerausweis abrechnet,
	 * verzichtet damit regelmaessig auf die Differenzbesteuerung (§ 25a Abs. 8 UStG, UStAE 25a.1 Abs. 21 mit 9.1 Abs. 3);
	 * weist eine Rechnung die Steuer auf die Marge aus, schuldet er sie nach Verwaltungsauffassung zusaetzlich (§ 14c
	 * Abs. 2 UStG, UStAE 25a.1 Abs. 16). Saldofest entscheidet das nicht, es sagt es. Ohne Steuer gebucht, ist es kein
	 * Verzicht - dann nennt die Regel ueber den inlaendischen Nullsatz die Bestellung, mit der Differenzbesteuerung als
	 * einer ihrer Lagen. Die Rechnungsseite
	 * (anhalten, Verzichtsschalter, eine Rechnung nach § 25a) gehoert zu Paket 4.
	 *
	 * @param iterable        $orders             Die Momentaufnahmen des Monats.
	 * @param array<int, int> $differenzbesteuert Kennungen der Bestellungen mit einem solchen Artikel.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function differenz_finding( iterable $orders, array $differenzbesteuert ): ?array {
		$mit   = array_flip( array_map( 'intval', $differenzbesteuert ) );
		$daran = array();
		foreach ( $orders as $order ) {
			if ( isset( $mit[ (int) $order['woo_order_id'] ] ) && (int) $order['total_tax_cents'] > 0 ) {
				$daran[ (string) $order['order_number'] ] = (int) $order['woo_order_id'];
			}
		}
		if ( array() === $daran ) {
			return null;
		}
		return array_merge(
			array(
				'code'     => 'G37',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers */
					_n(
						'%1$s Bestellung enthält Artikel, die in Germanized als differenzbesteuert gekennzeichnet sind, und trägt Umsatzsteuer: %2$s. Der Buchungsstapel führt sie mit den Steuersätzen der Bestellung, also mit Regelbesteuerung. Weist die Rechnung für diese Artikel Umsatzsteuer aus, gilt das in der Regel als Verzicht auf die Differenzbesteuerung (§ 25a Abs. 8 UStG). Wollen Sie die Differenzbesteuerung anwenden, darf die Rechnung keine Umsatzsteuer ausweisen – klären Sie mit Ihrer Kanzlei, wie diese Bestellung zu behandeln ist.',
						'%1$s Bestellungen enthalten Artikel, die in Germanized als differenzbesteuert gekennzeichnet sind, und tragen Umsatzsteuer: %2$s. Der Buchungsstapel führt sie mit den Steuersätzen der Bestellung, also mit Regelbesteuerung. Weist die Rechnung für diese Artikel Umsatzsteuer aus, gilt das in der Regel als Verzicht auf die Differenzbesteuerung (§ 25a Abs. 8 UStG). Wollen Sie die Differenzbesteuerung anwenden, darf die Rechnung keine Umsatzsteuer ausweisen – klären Sie mit Ihrer Kanzlei, wie diese Bestellungen zu behandeln sind.',
						count( $daran ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $daran ) ),
					self::nummern( array_map( 'strval', array_keys( $daran ) ) )
				),
			),
			self::weg_zu( $daran, \Saldofest\Admin\OrderLinks::list_path() )
		);
	}

	/**
	 * Besteht eine Bestellung im Inland nur aus Versand, ohne Steuer - nicht beim Kleinunternehmer (G38; Paket 3, [823];
	 * LGP-2368-002)?
	 *
	 * Erkannt an den Summen: Der Versand ist die ganze Bestellung, und sie traegt keine Steuer. Einen Artikel zu 0,00 €
	 * und Versand kann das ebenso sein - dann haengt der Versand an der Steuerklasse dieses Artikels, und der Satz sagt,
	 * woran es liegen kann, nicht, dass es so ist. Eine Frage fuer G38 und G10, damit dieselbe Bestellung nicht zwei
	 * Ursachen bekommt.
	 *
	 * @param array<string, mixed> $order  Momentaufnahme.
	 * @param array<string, mixed> $issuer `InvoiceSettings::all()['issuer']`.
	 */
	public static function ist_nur_versand( array $order, array $issuer ): bool {
		$land = EuCountries::destination( $order );
		return ( 'DE' === $land || '' === $land )
			&& 0 === (int) $order['total_tax_cents']
			&& (int) ( $order['shipping_cents'] ?? 0 ) > 0
			&& (int) $order['total_cents'] === (int) $order['shipping_cents']
			&& true !== ( $order['is_vat_exempt'] ?? false )
			&& ! self::kleinunternehmer_am( \Saldofest\Extf\Buchungstag::aus( $order ), $issuer );
	}

	/**
	 * G38 als reine Regel: Bestellungen nur aus Versand ohne Umsatzsteuer (Paket 3, [797] 1, [823]; LGP-2368-002).
	 *
	 * WooCommerce vor 11.1 (PR #66639) laesst den Versand einer von Hand angelegten Bestellung ohne Artikel unversteuert,
	 * wenn sich die Versandsteuerklasse nach den Artikeln richtet - die Voreinstellung; eine Nachberechnung fuer einen
	 * erneuten Versand bucht dann als steuerfreier Inlandsumsatz. Saldofest bucht, wie WooCommerce sie fuehrt ([797]),
	 * schaetzt die Steuer zum Regelsatz und nennt Ursache und Weg. Die Regel ueber den inlaendischen Nullsatz nennt
	 * dieselbe Bestellung nicht (`ist_nur_versand()`): Ihr Rat, eine Steuerklasse zu pruefen, ging an einer Bestellung
	 * ohne Artikel ins Leere.
	 *
	 * @param iterable             $orders Die Momentaufnahmen des Monats.
	 * @param array<string, mixed> $issuer `InvoiceSettings::all()['issuer']`.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function nur_versand_finding( iterable $orders, array $issuer ): ?array {
		$versand    = array();
		$geschaetzt = 0;
		foreach ( $orders as $order ) {
			if ( ! self::ist_nur_versand( (array) $order, $issuer ) ) {
				continue;
			}
			$versand[ (string) $order['order_number'] ] = (int) $order['woo_order_id'];
			// 19/119 der Summe, kaufmaennisch gerundet in ganzen Cent (die Summe ist hier positiv): ohne Fliesskomma.
			$geschaetzt += intdiv( 38 * (int) $order['total_cents'] + 119, 238 );
		}
		if ( array() === $versand ) {
			return null;
		}
		return array_merge(
			array(
				'code'     => 'G38',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers, 3: estimated VAT with its currency sign, e.g. "0,78 €" */
					_n(
						'%1$s Bestellung besteht nur aus Versand und trägt keine Umsatzsteuer: %2$s. WooCommerce vor Version 11.1 besteuert den Versand einer von Hand angelegten Bestellung ohne Artikel nicht, wenn sich die Versandsteuerklasse nach den Artikeln im Warenkorb richtet, wie voreingestellt. Der Buchungsstapel übernimmt sie, wie WooCommerce sie führt, als steuerfreien Inlandsumsatz; zum Regelsatz wären darin geschätzt %3$s Umsatzsteuer enthalten. Ob berichtigt wird, entscheidet Ihre Kanzlei. Für künftige Nachberechnungen stellen Sie unter WooCommerce · Einstellungen · Steuer die Versandsteuerklasse auf „Standard“, oder aktualisieren Sie WooCommerce.',
						'%1$s Bestellungen bestehen nur aus Versand und tragen keine Umsatzsteuer: %2$s. WooCommerce vor Version 11.1 besteuert den Versand einer von Hand angelegten Bestellung ohne Artikel nicht, wenn sich die Versandsteuerklasse nach den Artikeln im Warenkorb richtet, wie voreingestellt. Der Buchungsstapel übernimmt sie, wie WooCommerce sie führt, als steuerfreien Inlandsumsatz; zum Regelsatz wären darin geschätzt %3$s Umsatzsteuer enthalten. Ob berichtigt wird, entscheidet Ihre Kanzlei. Für künftige Nachberechnungen stellen Sie unter WooCommerce · Einstellungen · Steuer die Versandsteuerklasse auf „Standard“, oder aktualisieren Sie WooCommerce.',
						count( $versand ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $versand ) ),
					self::nummern( array_map( 'strval', array_keys( $versand ) ) ),
					Money::format_eur( $geschaetzt )
				),
			),
			self::weg_zu( $versand, \Saldofest\Admin\OrderLinks::list_path() )
		);
	}

	/**
	 * Besteht eine Bestellung im Inland nur aus Versand, mit Umsatzsteuer (G38, zweiter Satz; Paket 3, [797] 1, [830];
	 * LGP-0285-005)?
	 *
	 * Erkannt an den Summen wie `ist_nur_versand()`: Versand und seine Steuer sind die ganze Bestellung, und alle Steuer
	 * ist Versandsteuer. Seit WooCommerce 11.1 - und mit einer festen Versandsteuerklasse schon vorher - besteuert
	 * WooCommerce eine solche Nachberechnung zum Satz der Versandsteuerklasse, meist zum Regelsatz.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 */
	public static function ist_nur_versand_mit_steuer( array $order ): bool {
		$land   = EuCountries::destination( $order );
		$steuer = (int) $order['total_tax_cents'];
		return ( 'DE' === $land || '' === $land )
			&& $steuer > 0
			&& (int) ( $order['shipping_cents'] ?? 0 ) > 0
			&& (int) ( $order['shipping_tax_cents'] ?? 0 ) === $steuer
			&& (int) $order['shipping_cents'] + $steuer === (int) $order['total_cents']
			&& true !== ( $order['is_vat_exempt'] ?? false );
	}

	/**
	 * G38, zweiter Satz: Bestellungen nur aus Versand mit Umsatzsteuer (Paket 3, [797] 1, [830]; LGP-0285-005).
	 *
	 * Haendler legen eine Nachberechnung oft als eigene Bestellung an, die nur Versand enthaelt (erneuter Versand,
	 * Zustellung an eine zweite Anschrift). Ist der Versand die Nebenleistung einer frueheren Lieferung, teilt er deren
	 * Steuersatz (UStAE 3.10 Abs. 5) - bei Buechern oder Lebensmitteln 7 % -; ist er eine eigene Befoerderungsleistung,
	 * gilt der Regelsatz. Welche Lieferung er begleitet, steht in keiner Bestellung ohne Artikel; Saldofest bucht, wie
	 * WooCommerce besteuert hat ([797]), und sagt es. Gelb, je Monat, mit dem Weg zur Bestellung wie der erste Satz.
	 *
	 * @param iterable $orders Die Momentaufnahmen des Monats.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function nur_versand_mit_steuer_finding( iterable $orders ): ?array {
		$versand = array();
		$steuer  = 0;
		foreach ( $orders as $order ) {
			if ( ! self::ist_nur_versand_mit_steuer( (array) $order ) ) {
				continue;
			}
			$versand[ (string) $order['order_number'] ] = (int) $order['woo_order_id'];
			$steuer                                    += (int) $order['total_tax_cents'];
		}
		if ( array() === $versand ) {
			return null;
		}
		return array_merge(
			array(
				'code'     => 'G38',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers, 3: VAT with its currency sign, e.g. "0,93 €" */
					_n(
						'%1$s Bestellung besteht nur aus Versand, mit %3$s Umsatzsteuer: %2$s. Gebucht wird, wie WooCommerce besteuert hat. Berechnen Sie damit den Versand einer früheren Lieferung nach, teilt er umsatzsteuerlich deren Steuersatz – war die Ware ermäßigt besteuert, gilt für den Versand ebenfalls der ermäßigte Satz (UStAE 3.10 Abs. 5); ist er eine eigene Beförderung, bleibt es beim Regelsatz. Ob berichtigt wird, entscheidet Ihre Kanzlei.',
						'%1$s Bestellungen bestehen nur aus Versand, mit zusammen %3$s Umsatzsteuer: %2$s. Gebucht wird, wie WooCommerce besteuert hat. Berechnen Sie damit den Versand einer früheren Lieferung nach, teilt er umsatzsteuerlich deren Steuersatz – war die Ware ermäßigt besteuert, gilt für den Versand ebenfalls der ermäßigte Satz (UStAE 3.10 Abs. 5); ist er eine eigene Beförderung, bleibt es beim Regelsatz. Ob berichtigt wird, entscheidet Ihre Kanzlei.',
						count( $versand ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $versand ) ),
					self::nummern( array_map( 'strval', array_keys( $versand ) ) ),
					Money::format_eur( $steuer )
				),
			),
			self::weg_zu( $versand, \Saldofest\Admin\OrderLinks::list_path() )
		);
	}

	/**
	 * G39 als reine Regel: Der Kleinunternehmer naehert sich der Grenze des laufenden Jahres oder hat sie ueberschritten
	 * (Paket 3, [797] 4, [823]; LGP-0425-003).
	 *
	 * Seit 2025 ist die Grenze hart: Schon der Umsatz, mit dem 100.000 € ueberschritten werden, ist steuerpflichtig (§ 19
	 * Abs. 1 UStG, UStAE 19.1 Abs. 2). Gezaehlt wird nach vereinnahmten Entgelten (§ 19 Abs. 2 UStG) -
	 * `Shopfakten::jahreseinnahmen()`: Zahlungseingaenge abzueglich Erstattungen. Saldofest kennt nur diesen Shop; der Satz
	 * sagt, dass Umsaetze ausserhalb mitzaehlen, und nennt die 25.000 € des Folgejahres. Nie „Sie muessen anmelden“
	 * ([797] 4) - der Satz nennt die Kanzlei und den Handgriff „Regelbesteuerung ab“. Gelb, ab vier Fuenfteln der Grenze.
	 *
	 * @param string $period       JJJJ-MM.
	 * @param int    $einnahmen    Einnahmen des Shops vom 1. Januar bis zum Monatsende, in Cent.
	 * @param string $einvoice_url Basis-Adresse des Reiters E-Rechnung.
	 * @return array{code: string, severity: string, text: string, fix_url: string}|null
	 */
	public static function kleinunternehmer_grenze_finding( string $period, int $einnahmen, string $einvoice_url ): ?array {
		if ( $einnahmen < self::KLEINUNTERNEHMER_VORWARNUNG_CENTS ) {
			return null;
		}
		return array(
			'code'     => 'G39',
			'severity' => 'yellow',
			'text'     => $einnahmen > self::KLEINUNTERNEHMER_GRENZE_CENTS
				? sprintf(
					/* translators: 1: month and year, 2: amount with its currency sign, e.g. "92.340,00 €", 3: the limit of the current year, e.g. "100.000 €" */
					__( 'Ihr Shop hat vom 1. Januar bis Ende %1$s %2$s eingenommen, bezahlte Bestellungen abzüglich Erstattungen, und damit mehr als die %3$s, bis zu denen die Kleinunternehmerregelung im laufenden Jahr gilt (§ 19 Abs. 1 UStG). Schon der Umsatz, mit dem die Grenze überschritten wurde, ist steuerpflichtig, auch wenn Ihre Bestellungen keine Umsatzsteuer ausweisen. Sprechen Sie sofort mit Ihrer Kanzlei und tragen Sie unter E-Rechnung „Regelbesteuerung ab“ ein.', 'saldofest' ),
					\Saldofest\Format::month_label( $period ),
					Money::format_eur( $einnahmen ),
					Money::format_eur_ganz( self::KLEINUNTERNEHMER_GRENZE_CENTS )
				)
				: sprintf(
					/* translators: 1: month and year, 2: amount with its currency sign, e.g. "92.340,00 €", 3: the limit of the current year, e.g. "100.000 €", 4: the limit of the previous year, e.g. "25.000 €" */
					__( 'Ihr Shop hat vom 1. Januar bis Ende %1$s %2$s eingenommen, bezahlte Bestellungen abzüglich Erstattungen. Die Kleinunternehmerregelung gilt nur, solange Ihr Gesamtumsatz im laufenden Jahr %3$s nicht überschreitet (§ 19 Abs. 1 UStG); schon der Umsatz, mit dem Sie die Grenze überschreiten, ist steuerpflichtig, und über %4$s gilt die Regelung im nächsten Jahr nicht mehr. Umsätze außerhalb dieses Shops zählen mit. Sprechen Sie mit Ihrer Kanzlei, bevor Sie die Grenze erreichen; verlassen Sie die Regelung, tragen Sie unter E-Rechnung „Regelbesteuerung ab“ ein.', 'saldofest' ),
					\Saldofest\Format::month_label( $period ),
					Money::format_eur( $einnahmen ),
					Money::format_eur_ganz( self::KLEINUNTERNEHMER_GRENZE_CENTS ),
					Money::format_eur_ganz( self::KLEINUNTERNEHMER_VORJAHR_CENTS )
				),
			'fix_url'  => FixTargets::einvoice_url( $einvoice_url, 'G39' ),
		);
	}

	/**
	 * G40 als reine Regel: Bestellungen ohne Liefer- und Rechnungsland (Paket 3, [823]; LGP-0222-017).
	 *
	 * `EuCountries::destination()` liefert dann nichts, und die Kontenwahl bucht die Bestellung wie eine inlaendische -
	 * dabei entscheidet allein das Land, ob Inland, innergemeinschaftliche Lieferung, OSS oder Ausfuhr vorliegt. Das
	 * Begleitblatt zaehlt solche Bestellungen ([805], `orders_without_country`); der Haendler erfuhr es nicht. Die Anschrift
	 * laesst WooCommerce auch an einer abgeschlossenen Bestellung nachtragen.
	 *
	 * @param iterable $orders Die Momentaufnahmen des Monats.
	 * @return array<string, mixed>|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function ohne_land_finding( iterable $orders ): ?array {
		$ohne = array();
		foreach ( $orders as $order ) {
			if ( '' === EuCountries::destination( (array) $order ) && LinePipeline::books_any_line( (array) $order ) ) {
				$ohne[ (string) $order['order_number'] ] = (int) $order['woo_order_id'];
			}
		}
		if ( array() === $ohne ) {
			return null;
		}
		return array_merge(
			array(
				'code'     => 'G40',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers */
					_n(
						'%1$s Bestellung trägt weder ein Liefer- noch ein Rechnungsland: %2$s. Der Buchungsstapel führt sie wie eine inländische. Ob eine Lieferung im Inland blieb, ins EU-Ausland oder ins Drittland ging, entscheidet aber allein das Land, und damit Steuer und Konto. Ging sie nicht ins Inland, tragen Sie die Anschrift in der Bestellung nach und exportieren den Monat danach.',
						'%1$s Bestellungen tragen weder ein Liefer- noch ein Rechnungsland: %2$s. Der Buchungsstapel führt sie wie inländische. Ob eine Lieferung im Inland blieb, ins EU-Ausland oder ins Drittland ging, entscheidet aber allein das Land, und damit Steuer und Konto. Ging eine davon nicht ins Inland, tragen Sie die Anschrift in der Bestellung nach und exportieren den Monat danach.',
						count( $ohne ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $ohne ) ),
					self::nummern( array_map( 'strval', array_keys( $ohne ) ) )
				),
			),
			self::weg_zu( $ohne, \Saldofest\Admin\OrderLinks::list_path() )
		);
	}

	/**
	 * G41 als reine Regel: steuerfreie Bestellungen an Unternehmen im EU-Ausland, deren USt-IdNr. die Form von Feld 40
	 * verfehlt (Paket 3, [824], [830]).
	 *
	 * Seit [824] traegt jede Zeile fuer die Zusammenfassende Meldung - igL und sonstige Leistung an ein EU-Unternehmen - in
	 * Feld 40 die USt-IdNr. des Abnehmers, in der Form, die DATEV verlangt (`Extf\UstId::feld40()`). Laesst sie sich nicht
	 * in diese Form bringen - ein Tippfehler, Sonderzeichen, eine deutsche Nummer -, bleibt das Feld leer: Eine falsch
	 * geformte Nummer in der Datei waere schlimmer als keine. Bis hierher sagte das nur das Blatt der Kanzlei („Eine
	 * Zeile ohne Nummer in Feld 40 ergänzen Sie in DATEV“); der Haendler, der die Nummer in der Bestellung berichtigen
	 * kann, erfuhr es nicht. Gelb: Gebucht ist richtig, der Meldung fehlt nur die Nummer. Eine Bestellung ganz ohne
	 * Nummer haelt den Monat rot an (`invoice_findings()`), nicht hier.
	 *
	 * @param array<string, int> $bestellungen Bestellnummer => Kennung.
	 * @return array<string, mixed>|null
	 */
	public static function ustid_form_finding( array $bestellungen ): ?array {
		if ( array() === $bestellungen ) {
			return null;
		}
		return array_merge(
			array(
				'code'     => 'G41',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers */
					_n(
						'%1$s Bestellung an ein Unternehmen im EU-Ausland ist steuerfrei gebucht, ihre Umsatzsteuer-Identifikationsnummer hat aber nicht die Form, die DATEV verlangt: %2$s. Saldofest lässt sie deshalb im Buchungsstapel weg, und in der Zusammenfassenden Meldung fehlt sie, bis Ihre Kanzlei sie in DATEV ergänzt. Prüfen Sie die Nummer in der Bestellung – meist ist es ein Tippfehler oder eine deutsche Nummer, die keine Lieferung in einen anderen EU-Staat belegt. Ist sie falsch, berichtigen Sie sie und exportieren den Monat danach.',
						'%1$s Bestellungen an Unternehmen im EU-Ausland sind steuerfrei gebucht, ihre Umsatzsteuer-Identifikationsnummern haben aber nicht die Form, die DATEV verlangt: %2$s. Saldofest lässt sie deshalb im Buchungsstapel weg, und in der Zusammenfassenden Meldung fehlen sie, bis Ihre Kanzlei sie in DATEV ergänzt. Prüfen Sie die Nummern in den Bestellungen – meist ist es ein Tippfehler oder eine deutsche Nummer, die keine Lieferung in einen anderen EU-Staat belegt. Ist eine falsch, berichtigen Sie sie und exportieren den Monat danach.',
						count( $bestellungen ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $bestellungen ) ),
					self::nummern( array_map( 'strval', array_keys( $bestellungen ) ) )
				),
			),
			self::weg_zu( $bestellungen, \Saldofest\Admin\OrderLinks::list_path() )
		);
	}

	/**
	 * Traegt eine Bestellung einen Artikel ohne Preis zu einem Steuersatz, den kein bezahlter Artikel der Bestellung
	 * traegt - eine Zugabe mit anderem Satz (G42; Paket 3, [797] 1, [830]; LGP-0285-004)?
	 *
	 * Erkannt an den Steuerzeilen der Momentaufnahme: WooCommerce legt fuer jeden Satz einer Position eine Steuerzeile an,
	 * auch fuer eine Position zu 0,00 € (`WC_Checkout::create_order_tax_lines()` nimmt jede Kennung, die
	 * `WC_Tax::calc_tax()` liefert - auch mit 0). Eine Zeile ueber 0,00 €, die also keine Buchungszeile ergibt, deren Satz
	 * keine bezahlte Zeile traegt, neben einer bezahlten Zeile zu einem anderen Satz: das ist die Zugabe. Ein ganz
	 * rabattierter Artikel sieht genauso aus und ist dieselbe Frage. Gerechnet wird mit dem Betrag, den die Zeilenleitung
	 * bucht (`LinePipeline::tax_line_amount()`) - eine Frage, keine zweite Rechnung (Befund A1-02).
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 */
	public static function hat_zugabe_anderen_satzes( array $order ): bool {
		$bezahlt = array();
		$null    = array();
		foreach ( (array) $order['tax_lines'] as $zeile ) {
			$satz   = sprintf( '%.4f', (float) ( $zeile['rate_percent'] ?? 0.0 ) );
			$betrag = LinePipeline::tax_line_amount( (array) $zeile );
			if ( $betrag > 0 ) {
				$bezahlt[ $satz ] = true;
			} elseif ( 0 === $betrag ) {
				$null[ $satz ] = true;
			}
		}
		return array() !== $bezahlt && array() !== array_diff_key( $null, $bezahlt );
	}

	/**
	 * G42 als reine Regel: Zugaben mit anderem Steuersatz (Paket 3, [797] 1, [830]; LGP-0285-004).
	 *
	 * „Espressomaschine 119,00 € (19 %) und Kaffee gratis (7 %)“: Nach UStAE 3.3 Abs. 18 Satz 3 ist die unberechnete
	 * Zugabe Teil einer insgesamt entgeltlichen Lieferung, und das Entgelt ist auf die verschieden besteuerten Teile
	 * aufzuteilen, grundsaetzlich nach den Einzelverkaufspreisen (UStAE 10.1 Abs. 11). WooCommerce bucht den ganzen Preis
	 * zum Satz der Maschine. Saldofest rechnet nicht um ([797]) und kann es nicht: Den Einzelverkaufspreis der Zugabe kennt
	 * die Bestellung nicht. Eine 0,00-€-Zeile entsteht nie (DATEV lehnt sie ab). Der Satz sagt die Tatsache und wer
	 * entscheidet; gelb, je Monat, ohne Link - an der Bestellung ist nichts zu aendern.
	 *
	 * @param iterable $orders Die Momentaufnahmen des Monats.
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function zugabe_finding( iterable $orders ): ?array {
		$nummern = array();
		foreach ( $orders as $order ) {
			if ( self::hat_zugabe_anderen_satzes( (array) $order ) ) {
				$nummern[] = (string) $order['order_number'];
			}
		}
		if ( array() === $nummern ) {
			return null;
		}
		return array(
			'code'     => 'G42',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of orders, 2: order numbers */
				_n(
					'%1$s Bestellung enthält einen Artikel ohne Preis zu einem Steuersatz, den kein bezahlter Artikel der Bestellung trägt: %2$s. Eine solche Zugabe gehört umsatzsteuerlich zur bezahlten Lieferung (UStAE 3.3 Abs. 18); der Preis wäre nach den Einzelverkaufspreisen auf beide Steuersätze aufzuteilen. Gebucht wird, wie WooCommerce besteuert hat – der ganze Preis zum Satz der bezahlten Artikel. Ob aufgeteilt wird, entscheidet Ihre Kanzlei; den Einzelverkaufspreis der Zugabe nennen Sie ihr.',
					'%1$s Bestellungen enthalten einen Artikel ohne Preis zu einem Steuersatz, den kein bezahlter Artikel der Bestellung trägt: %2$s. Eine solche Zugabe gehört umsatzsteuerlich zur bezahlten Lieferung (UStAE 3.3 Abs. 18); der Preis wäre nach den Einzelverkaufspreisen auf beide Steuersätze aufzuteilen. Gebucht wird, wie WooCommerce besteuert hat – der ganze Preis zum Satz der bezahlten Artikel. Ob aufgeteilt wird, entscheidet Ihre Kanzlei; den Einzelverkaufspreis der Zugaben nennen Sie ihr.',
					count( $nummern ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $nummern ) ),
				self::nummern( $nummern )
			),
			'fix_url'  => null,
		);
	}

	/**
	 * Wie weit die Steuer einer Bestellung von der Aufteilung ihres Rabatts nach dem Verhaeltnis der Preise abweicht, in
	 * Cent (Paket 3, [797] 1, [830]; LGP-0288-001) - positiv: gebucht ist mehr Steuer, als die Aufteilung ergaebe.
	 *
	 * Rein, auf Zahlen je Artikel: Satz, Preis vor und nach dem Rabatt (brutto) und die Steuer nach dem Rabatt. Nach der
	 * Prozentmethode traegt jeder Artikel denselben Anteil am Rabatt; sein Preis nach dem Rabatt ist dann der Anteil seines
	 * Preises vorher an dem, was die Bestellung nach dem Rabatt kostet. Beispiel des Befunds: Kochbuch 49,90 € (7 %) und
	 * Schuerze 14,90 € (19 %), 20 € Rabatt, von WooCommerce je Stueck 10 € verteilt - 3,39 € Steuer gebucht, nach dem
	 * Verhaeltnis 3,90 € (-51 Cent).
	 *
	 * @param array<int, array{satz: float, vorher: int, nachher: int, steuer: int}> $artikel Je Artikel brutto in Cent.
	 */
	public static function rabatt_abweichung( array $artikel ): int {
		$vorher  = 0;
		$nachher = 0;
		$steuer  = 0;
		foreach ( $artikel as $a ) {
			$vorher  += (int) $a['vorher'];
			$nachher += (int) $a['nachher'];
			$steuer  += (int) $a['steuer'];
		}
		if ( $vorher <= 0 || $nachher >= $vorher ) {
			return 0;
		}
		$anteilig = 0.0;
		foreach ( $artikel as $a ) {
			$brutto    = $nachher * (int) $a['vorher'] / $vorher;
			$anteilig += $brutto * (float) $a['satz'] / ( 100 + (float) $a['satz'] );
		}
		return (int) \Saldofest\Extf\TextRules::round_half_away_from_zero( $steuer - $anteilig );
	}

	/**
	 * Traegt eine Bestellung Entgelt zu mehr als einem Steuersatz - die Vorfrage fuer G43, ohne die Bestellung zu laden.
	 *
	 * @param array<string, mixed> $order Momentaufnahme.
	 */
	public static function mehrere_saetze( array $order ): bool {
		$saetze = array();
		foreach ( (array) $order['tax_lines'] as $zeile ) {
			if ( LinePipeline::tax_line_amount( (array) $zeile ) > 0 ) {
				$saetze[ sprintf( '%.4f', (float) ( $zeile['rate_percent'] ?? 0.0 ) ) ] = true;
			}
		}
		return count( $saetze ) > 1;
	}

	/**
	 * G43 als reine Regel: ein Gutschein ueber einen festen Betrag, von WooCommerce gleich je Stueck auf Artikel mit
	 * verschiedenen Steuersaetzen verteilt (Paket 3, [797] 1, [830]; LGP-0288-001).
	 *
	 * WooCommerce teilt einen Warenkorb-Rabatt mit festem Betrag (`fixed_cart`) nicht nach dem Wert, sondern gleich je
	 * Stueck (`WC_Discounts::apply_coupon_fixed_cart()`). Liegen Artikel zu 7 % und 19 % im Korb, verschiebt das Entgelt
	 * zwischen den Saetzen; sachgerecht waere grundsaetzlich die Aufteilung nach dem Verhaeltnis der Preise (UStAE 10.1
	 * Abs. 11). Saldofest bucht, was WooCommerce besteuert und die Rechnung ausweist ([797]), schaetzt die Abweichung
	 * (`rabatt_abweichung()`, die Positionen liest `Shopfakten::festbetrag_abweichungen()`) und sagt sie - gelb, je Monat,
	 * ohne Link, wie bei Versand und Gebuehren (`nebenkosten_finding()`).
	 *
	 * @param iterable        $orders       Die Momentaufnahmen des Monats.
	 * @param array<int, int> $abweichungen Kennung => geschaetzte Abweichung in Cent, nur Bestellungen mit einem solchen
	 *                                      Gutschein und mehreren Saetzen.
	 * @return array{code: string, severity: string, text: string, fix_url: null}|null
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function festbetrag_finding( iterable $orders, array $abweichungen ): ?array {
		$nummern = array();
		$summe   = 0;
		foreach ( $orders as $order ) {
			$cent = (int) ( $abweichungen[ (int) $order['woo_order_id'] ] ?? 0 );
			if ( 0 !== $cent ) {
				$nummern[] = (string) $order['order_number'];
				$summe    += $cent;
			}
		}
		if ( array() === $nummern || 0 === $summe ) {
			return null;
		}
		return array(
			'code'     => 'G43',
			'severity' => 'yellow',
			'text'     => sprintf(
				/* translators: 1: number of orders, 2: order numbers, 3: estimated amount with its currency sign, e.g. "0,51 €", 4: "weniger" or "mehr" */
				_n(
					'Bei %1$s Bestellung hat WooCommerce einen Gutschein über einen festen Betrag gleich je Stück auf Artikel mit verschiedenen Steuersätzen verteilt: %2$s. Nach dem Verhältnis der Preise aufgeteilt, wären es geschätzt %3$s Umsatzsteuer %4$s. Gebucht wird, wie WooCommerce besteuert hat – ob berichtigt wird, entscheidet Ihre Kanzlei. Ein Gutschein mit Prozent-Rabatt verteilt sich von selbst nach dem Verhältnis der Preise.',
					'Bei %1$s Bestellungen hat WooCommerce einen Gutschein über einen festen Betrag gleich je Stück auf Artikel mit verschiedenen Steuersätzen verteilt: %2$s. Nach dem Verhältnis der Preise aufgeteilt, wären es geschätzt %3$s Umsatzsteuer %4$s. Gebucht wird, wie WooCommerce besteuert hat – ob berichtigt wird, entscheidet Ihre Kanzlei. Ein Gutschein mit Prozent-Rabatt verteilt sich von selbst nach dem Verhältnis der Preise.',
					count( $nummern ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $nummern ) ),
				self::nummern( $nummern ),
				Money::format_eur( abs( $summe ) ),
				$summe > 0 ? __( 'weniger', 'saldofest' ) : __( 'mehr', 'saldofest' )
			),
			'fix_url'  => null,
		);
	}

	/**
	 * Eine Antwort aus den Monatsfakten, sonst vom Shop (Paket 3, [823]; `Shopfakten`).
	 *
	 * Ein Monatsstand, der eine Antwort schon hat, reicht sie herein; sonst fragt die Pruefliste selbst - erst dann, wenn
	 * die Regel sie braucht.
	 *
	 * @param array<string, mixed>|null $month_facts Die Monatsfakten.
	 * @param string                    $schluessel  Der Name der Antwort.
	 * @param callable                  $sonst       Wie sie sonst entsteht.
	 * @return mixed
	 */
	private static function fakt( ?array $month_facts, string $schluessel, callable $sonst ) {
		return null !== $month_facts && array_key_exists( $schluessel, $month_facts ) ? $month_facts[ $schluessel ] : $sonst();
	}

	/**
	 * Weicht die Steuer der Steuerzeilen von der Steuer der Bestellung um mehr ab, als Rundung erklaeren kann (R15; Paket
	 * 3, LGP-5158-003, LGP-5105-003, [809])?
	 *
	 * Bis Paket 3 verlangte R15 Gleichheit auf den Cent. WooCommerce rundet aber jeden Steuerbetrag einer Position, einer
	 * Gebuehr und des Versands fuer sich und die Bestellsteuer einmal - zwei besteuerte Gebuehren zum selben Satz, oder
	 * "Auf Zwischensumme runden" mit zwei Saetzen, ergeben einen Cent, den WooCommerce selbst erzeugt. Der sperrte den ganzen
	 * Monat, nicht freigebbar, mit dem Satz "Das ist mehr, als Rundung erklaeren kann". Dieselbe Grenze wie fuer die Summe
	 * ([13], `OrderSnapshots::rounding_bound()`): ein Cent je unabhaengig gerundetem Betrag (`rundungsteile`). Darunter
	 * bucht Saldofest die Bruttobetraege; die Steuer rechnet DATEV aus ihnen, und das Begleitblatt legt die Differenz offen
	 * ([797] 2). Eine Momentaufnahme ohne `rundungsteile` (aelter als [809]) vergleicht weiter auf den Cent.
	 *
	 * @param array<string, mixed> $order   Momentaufnahme.
	 * @param int                  $sum_tax Steuer der Steuerzeilen in Cent.
	 */
	public static function steuer_weicht_ab( array $order, int $sum_tax ): bool {
		$abweichung = abs( $sum_tax - (int) $order['total_tax_cents'] );
		$grenze     = isset( $order['rundungsteile'] ) ? OrderSnapshots::rounding_bound( (int) $order['rundungsteile'] ) : 0;
		return $abweichung > $grenze;
	}

	/**
	 * Whether an order falls on or after a cut-off date (Befund A5-18).
	 *
	 * Pure, and deliberately lenient in one direction only: an EMPTY cut-off
	 * means "no cut-off", so a setting that says nothing about the past
	 * claims nothing - the same principle as the optional wire fields of
	 * DECISIONS 37. An unreadable order date counts as inside, because a
	 * missing date must never quietly remove an order from a red rule.
	 *
	 * BEFUND Z-1: DIE BEIDEN SEITEN DES VERGLEICHS STANDEN AUF ZWEI UHREN.
	 *
	 * Hier stand `substr( $order_date_gmt, 0, 10 )` - der **UTC**-Kalendertag.
	 * Der Stichtag daneben ist der deutsche Kalendertag, den die Haendlerin in
	 * ein Feld namens „Kleinunternehmer seit" getippt hat. Zwischen 22 und 24
	 * Uhr Berliner Zeit (im Winter zwischen 23 und 24) sind das zwei
	 * verschiedene Tage: Eine Bestellung vom 01.07. um 00:30 Uhr traegt
	 * `2026-06-30T22:30:00Z` und galt damit als „vor dem 01.07.".
	 *
	 * Zwei harte rote Regeln entscheiden danach, und beide gingen in die
	 * falsche Richtung. R7 schwieg, wo sie feuern musste - der Monat wurde mit
	 * einer Umsatzsteuer exportiert, die es unter der Kleinunternehmerregelung
	 * nicht gibt. R18 feuerte, wo sie schweigen musste - und der Ausweg, den
	 * ihr eigener Satz nennt, waere fuer einen Kleinunternehmer die FALSCHE
	 * Buchung gewesen (genau die Sackgasse aus Befund K-3).
	 *
	 * 4.9 nennt fuer JEDE Frage der Bauart „welcher Kalendertag ist das?"
	 * genau eine Zeitzone. Ein Kalendertag entsteht deshalb durch Umrechnen,
	 * nicht durch Abschneiden - `ZeitgrenzenTest` haelt den ganzen Baum daran.
	 *
	 * @param string $order_date_gmt Order date, `YYYY-MM-DD...` (GMT).
	 * @param string $since          Cut-off `YYYY-MM-DD`, or empty.
	 */
	public static function on_or_after( string $order_date_gmt, string $since ): bool {
		if ( '' === $since ) {
			return true;
		}
		$day = self::berlin_day( $order_date_gmt );
		if ( null === $day ) {
			return true;
		}
		return $day >= $since;
	}

	/**
	 * Ob an einem Buchungstag die Kleinunternehmerregelung galt (Paket 3, LGP-0425-002, [797] 4, [805]).
	 *
	 * Der Schalter allein ist eine Aussage ueber HEUTE. Wer die Grenze ueberschreitet und ihn ausschaltet, verlor bis
	 * dahin rueckwirkend die Kleinunternehmer-Behandlung aller frueheren Monate - R18 sperrte jeden neuen Lauf eines
	 * alten Monats, R7 jeden neuen, wenn er ihn anliess. „Regelbesteuerung ab“ (`small_business_until`) haelt den
	 * Wechsel fest: davor Kleinunternehmer, ab dem Tag nicht mehr - ob der Schalter heute an ist oder aus. Der Stichtag
	 * „seit“ zaehlt wie bisher (A5-18). Gelesen wird der Tag, an dem die Bestellung bucht (`Extf\Buchungstag`).
	 *
	 * @param string               $buchungstag_gmt Buchungstag der Bestellung, `YYYY-MM-DD...` (GMT).
	 * @param array<string, mixed> $issuer          `InvoiceSettings::all()['issuer']`.
	 */
	public static function kleinunternehmer_am( string $buchungstag_gmt, array $issuer ): bool {
		$an   = true === ( $issuer['small_business'] ?? false );
		$seit = (string) ( $issuer['small_business_since'] ?? '' );
		$bis  = (string) ( $issuer['small_business_until'] ?? '' );
		if ( ! $an && '' === $bis ) {
			return false;
		}
		if ( ! self::on_or_after( $buchungstag_gmt, $seit ) ) {
			return false;
		}
		return '' === $bis || ! self::on_or_after( $buchungstag_gmt, $bis );
	}

	/**
	 * Der Berliner Kalendertag eines UTC-Zeitstempels - oder null (Z-1).
	 *
	 * Null heisst „das ist kein lesbares Datum", und der Aufrufer behandelt
	 * das als DRIN: Ein fehlendes Datum darf eine Bestellung nie
	 * stillschweigend aus einer roten Regel nehmen (A5-18).
	 *
	 * @param string $order_date_gmt Order date, `YYYY-MM-DD...` (GMT).
	 * @return string|null `YYYY-MM-DD` in Europe/Berlin.
	 */
	private static function berlin_day( string $order_date_gmt ): ?string {
		$teile = array();
		// Erst die Form: `DateTimeImmutable` nimmt auch „next tuesday", und
		// „irgendwas" ginge als HEUTE durch - eine erfundene Antwort waere
		// schlechter als gar keine.
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2}):(\d{2}))?/', trim( $order_date_gmt ), $teile ) ) {
			return null;
		}
		// Dann der Inhalt - HIER und nicht unten in einem `catch`. Der 45.
		// eines Monats hat die richtige Form und ist trotzdem kein Datum;
		// `DateTimeImmutable` wuerfe dafuer. Ein stiller Fangzweig waere ein
		// Verstoss gegen Verbote 11.5 und stuende dann als Ausnahme in
		// `PromisesTest` - geprueft wird lieber vorher, dann kann darunter
		// nichts mehr fliegen.
		$stunde  = (int) ( $teile[4] ?? 0 );
		$minute  = (int) ( $teile[5] ?? 0 );
		$sekunde = (int) ( $teile[6] ?? 0 );
		if ( ! checkdate( (int) $teile[2], (int) $teile[3], (int) $teile[1] )
			|| $stunde > 23 || $minute > 59 || $sekunde > 59 ) {
			return null;
		}
		return ( new \DateTimeImmutable(
			sprintf( '%04d-%02d-%02dT%02d:%02d:%02d', (int) $teile[1], (int) $teile[2], (int) $teile[3], $stunde, $minute, $sekunde ),
			new \DateTimeZone( 'UTC' )
		) )
			->setTimezone( new \DateTimeZone( \Saldofest\Export\OrderSnapshots::BUCHUNGSZEITZONE ) )
			->format( 'Y-m-d' );
	}

	/**
	 * Run all checks for a period against the given snapshots.
	 *
	 * @param string                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                  $period   YYYY-MM.
	 * @param array<string, mixed>                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    $settings Settings JSON.
	 * @param iterable                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                $orders   Order snapshots of the period.
	 * @param iterable                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                $unassignable_refunds Refunds without derivable tax rate.
	 * @param iterable                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                $refunds              Refund snapshots of the period (G5).
	 * @param array{run_number: int, changed: bool, before: array<string, int>, now?: array<string, int>, stornos?: array<int, array<string, mixed>>, rechnungen?: array<int, array<string, mixed>>}|null                                                                                                                                                                                                                                                                                                                                                                                                                                                             $drift How the period differs from its last export (G11), or null when there is nothing to compare.
	 * @param iterable                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                $unbooked_parent_refunds Refunds whose order is not booked (G12).
	 * @param iterable                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                $context_orders          Parents of this month's refunds that are NOT in $orders (Befund C2-21).
	 * @param array{open_count: int, unnamed: array{count: int, sum_cents: int, labels: array<string, int>, anzahlung?: array<int, string>}, undated: array{orders: array<int, string>, refunds: array<int, string>}, fremde_erstattungen?: array<string, int>, unterbestellungen?: int, erstattungen_sql?: int, erstattungen_lauf?: int, datenfehler_erstattungen?: array<string, array{anzahl: int, summe: int, nummern: array<int, string>}>, ohne_zahlungsdienst?: array<int, int>, verwaiste_erstattungen?: array<int, array<string, mixed>>, differenzbesteuert?: array<int, int>, jahreseinnahmen_cents?: int, festbetrag_abweichungen?: array<int, int>}|null $month_facts Die drei Monatsabfragen, schon gerechnet - von einem Monatsstand, der sie Seite fuer Seite sammelt (Paket 2, DECISIONS [752]); null fragt sie hier, wie bisher. Seit Schritt 6.1 dazu `fremde_erstattungen` (Waehrung => Anzahl), seit [812] `datenfehler_erstattungen` (Regel => Anzahl, Summe, Nummern), seit [823] was sonst `Shopfakten` fragt.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 * @phpstan-param iterable<int, array<string, mixed>> $unassignable_refunds
	 * @phpstan-param iterable<int, array<string, mixed>> $refunds
	 * @phpstan-param iterable<int, array<string, mixed>> $unbooked_parent_refunds
	 * @phpstan-param iterable<int, array<string, mixed>> $context_orders
	 */
	public static function run( string $period, array $settings, iterable $orders, iterable $unassignable_refunds = array(), iterable $refunds = array(), ?array $drift = null, iterable $unbooked_parent_refunds = array(), iterable $context_orders = array(), ?array $month_facts = null ): array {
		$findings     = array();
		$settings_url = self::einstellungen_url( $period );

		// Schritt 6.1 (DECISIONS [773], F1; LGP-0222-012): Fremdwaehrung bucht nie, also urteilt jede Regel ausser R6
		// ueber das, was gebucht wird. Bis dahin rechneten R3, R7, R8, R14-R16, R18 und G8 auch ueber die
		// Fremdwaehrungsbestellungen - eine Bestellung in Franken mit einem Rappen Aufteilungsdifferenz hielt mit R15 einen
		// Monat an, den die Freigabe gerade geoeffnet hatte, und G8 zaehlte sie unter den Bestellungen ohne Rechnung.
		$alle = $orders;
		$euro = \Saldofest\Folgen::gefiltert( $orders, static fn( $o ): bool => 'EUR' === (string) $o['currency'] );
		// Paket 3 ([812], LGP-5151-009): Eine Bestellung mit Datenfehler im Shop bucht ebenso wenig - die Datenfehler
		// (`Datenfehler::REGELN`, seit [830] auch R29) urteilen ueber jede Bestellung in Euro (`$euro`), jede andere Regel
		// ueber das, was gebucht wird. Bis dahin hielt eine
		// solche Bestellung den Monat rot an, und dieselbe Bestellung forderte daneben ein Erloeskonto fuer einen Satz, den
		// ihre Steuerzeile falsch nennt (R1), oder zaehlte unter G4 als Rundungsfall.
		$orders = \Saldofest\Folgen::gefiltert( $euro, static fn( $o ): bool => Datenfehler::bucht( (array) $o ) );

		// R4 checks the digit count of every configured account; server-side
		// four of them were missing (Befund A-9). R10 checks that two accounts
		// which meet in the SAME booking line are not the same number - that
		// would be a booking from an account onto itself (Befund A-6). Both
		// lists come from AccountRoles, which is pure and unit-tested.
		$length = (int) $settings['account_length'];
		$roles  = self::rollen();
		// LGP-0301-003 ([818]): nur, was dieser Stapel bucht - Geldtransit-, Gebuehren- und Sonstige-Erloese-Konto prueft
		// der Dienst, der sie bucht.
		$findings = array_merge( $findings, self::kollisionsbefunde( $settings, $settings_url, true ) );
		// R28 (Paket 3, [819]): zwei Erloesrollen, die getrennt gemeldet werden, auf einem Konto.
		$findings = array_merge( $findings, self::erloeskollisionsbefunde( $settings, $settings_url ) );

		/*
		 * BEFUND G3-02: R4 WAR DER EINZIGE ROTE SATZ OHNE WARUM UND OHNE
		 * HANDLUNG - UND ER NANNTE NICHT EINMAL, UM WELCHES FELD ES GEHT.
		 *
		 * Hier stand vollstaendig: „Konto %1$s hat %2$d Stellen, eingestellt
		 * sind %3$d." Eine Feststellung. Sie sagt nicht, warum der Monat
		 * deshalb steht (DATEV nimmt einen Stapel mit abweichender
		 * Sachkontenlaenge nicht an), sie sagt nicht, welche der beiden
		 * Zahlen falsch ist - das weiss nur die Kanzlei -, und sie nannte als
		 * einzige Konten-Regel die ROLLE des Kontos nicht, obwohl `$roles`
		 * sechs Zeilen darueber steht und R10 sie benutzt. Ein Haendler mit
		 * fuenfzehn hinterlegten Konten las eine nackte Zahl und suchte sie
		 * in einem 650-Zeilen-Formular; der Beheben-Link fuehrte ohne Anker
		 * an den Seitenkopf.
		 *
		 * Der Nachbar im selben Block zeigt seit jeher, wie es aussieht:
		 * R10 nennt beide Rollen, die Folge und die Handlung.
		 *
		 * LGP-0205-007, LGP-0272-003 ([818]): Das Warum war falsch. „DATEV nimmt einen Buchungsstapel nur an, wenn jedes
		 * Konto genau die eingestellte Sachkontenlaenge hat“ - die DATEV-Formatbeschreibung laesst fuer Konto und
		 * Gegenkonto 1 bis 9 Stellen zu und ein Personenkonto eine Stelle laenger ([395], [528]); das Pruefprogramm nahm
		 * vierstellige Konten bei Laenge 5 ohne Meldung an (U5006). Die Gefahr ist nicht die Ablehnung, sondern das
		 * andere Konto: ein kuerzeres meint in DATEV ein anderes Sachkonto, ein um eine Stelle laengeres ein Personenkonto.
		 * Saldofest bucht nur Sachkonten - die Regel ist seine, und der Satz sagt das.
		 *
		 * LGP-0301-003 ([818]): nur Konten, die der Stapel des Plugins bucht; ein Konto, das nur Geldtransit-, Gebuehren-
		 * oder Sonstige-Erloese-Konto ist, prueft der Dienst. LGP-5151-017: Beheben fuehrt zum Feld des genannten Kontos;
		 * die Sachkontenlaenge nennt der Satz als zweiten Weg.
		 */
		foreach ( AccountRoles::accounts_with_roles( $settings ) as $eintrag ) {
			$account = $eintrag['account'];
			$digits  = strlen( (string) $account );
			if ( $digits !== $length && AccountRoles::bucht_der_stapel( $eintrag['roles'] ) ) {
				$findings[] = array(
					'code'     => 'R4',
					'severity' => 'red',
					'text'     => sprintf(
						/* translators: 1: account number, 2: the roles it is configured for, 3: its digit count, 4: configured length */
						__( 'Konto %1$s (%2$s) hat %3$d Stellen, eingestellt sind %4$d. Der Buchungsstapel führt nur Sachkonten mit genau dieser Länge: In DATEV meint ein kürzeres Konto ein anderes Sachkonto, ein um eine Stelle längeres ein Personenkonto, und ein noch längeres lehnt DATEV ab. Eine der beiden Zahlen ist falsch: Korrigieren Sie das Konto — oder, wenn Ihre Kanzlei mit %3$d Stellen arbeitet, die Sachkontenlänge unter Einstellungen · Kanzleidaten.', 'saldofest' ),
						(string) $account,
						\Saldofest\Format::enumerate(
							array_map(
								static fn( string $role ): string => $roles[ $role ] ?? $role,
								$eintrag['roles']
							)
						),
						$digits,
						$length
					),
					// Befund G3-02: Der Anker auf das Feld, das der Satz nennt
					// - dieselbe Kennung, die `SettingsPage` schon vergibt.
					// `JederAnkerHatEinZielTest` haelt beide zusammen.
					// LGP-5151-017 ([818]): das Feld des Kontos; die Laenge nur, wo das Konto keines auf dieser Seite hat.
					'fix_url'  => $settings_url . '#' . ( $eintrag['anker'] ?? 'sf-s-length' ),
				);
			}
		}

		// R9 - the chart of accounts was switched without carrying the
		// accounts along (Befund A-5). Exact, not a guess: compared is what
		// the accounts were last prefilled or confirmed FOR. A missing key
		// (older data) claims nothing.
		$mismatch = self::skr_mismatch( $settings );
		if ( null !== $mismatch ) {
			$findings[] = array(
				'code'     => 'R9',
				'severity' => 'red',
				'text'     => sprintf(
					/* translators: 1: configured chart of accounts, 2: chart the accounts belong to */
					__( 'Der Kontenrahmen ist auf %1$s eingestellt, die hinterlegten Konten gehören aber zu %2$s. Der Buchungsstapel würde %1$s melden und weiterhin %2$s-Konten buchen — jede einzelne Zeile auf dem falschen Konto. Stellen Sie den Kontenrahmen zurück oder lassen Sie die Konten umstellen.', 'saldofest' ),
					strtoupper( $mismatch['skr'] ),
					strtoupper( $mismatch['accounts_skr'] )
				),
				'fix_url'  => $settings_url,
			);
		}

		// R5 - period not closed yet (second line of defense; the month
		// select does not even offer open months).
		$now_berlin     = new \DateTimeImmutable( 'now', new \DateTimeZone( \Saldofest\Export\OrderSnapshots::BUCHUNGSZEITZONE ) );
		$current_period = $now_berlin->format( 'Y-m' );
		if ( $period >= $current_period ) {
			$findings[] = array(
				'code'     => 'R5',
				'severity' => 'red',
				'text'     => __( 'Exporte sind erst nach Monatsende möglich, damit keine Buchungen fehlen.', 'saldofest' ),
				'fix_url'  => null,
			);
		}

		// R6 - non-EUR orders in the period.
		$foreign = array();
		foreach ( $alle as $order ) {
			if ( 'EUR' !== $order['currency'] ) {
				$foreign[ $order['currency'] ] = ( $foreign[ $order['currency'] ] ?? 0 ) + 1;
			}
		}
		// Befund C2-12: eine Meldung je Währung - hier seit jeher, im Dienst
		// erst jetzt. Die Reihenfolge ist auf beiden Seiten die der Währung
		// und nicht die der Bestellungen, sonst nennt dieselbe Lage zwei
		// Reihenfolgen.
		ksort( $foreign );
		foreach ( $foreign as $currency => $count ) {
			$findings[] = array(
				'code'      => 'R6',
				'severity'  => 'red',

				/*
				 * LGP-0435-004 (Paket 3, [823]): Eine Bestellung ohne Waehrungsangabe - ein Import oder eine
				 * Datenbankuebernahme ohne `_order_currency` - stand hier als „1 Bestellung in  kann deshalb nicht gebucht
				 * werden“. Sie bucht nicht, wie eine Fremdwaehrung, und der Ausweg ist derselbe; der Satz sagt, was ihr
				 * fehlt. LGP-0227-001 ([823]): und er nennt den Ausweg mit dem Wort des Knopfes - „freigeben“, nicht
				 * „abschliessen“, das im Produkt der Monatsabschluss der Saldofest-App ist.
				 */
				'text'      => '' === (string) $currency
					? sprintf(
						/* translators: %d: number of orders */
						_n(
							'Saldofest arbeitet ausschließlich mit Euro. %s Bestellung trägt keine Währung, meist nach einem Import aus einem anderen Shopsystem, und kann deshalb nicht gebucht werden; der Export ist blockiert. WooCommerce zeigt sie in der Währung Ihres Shops, Saldofest verarbeitet nur, was ausdrücklich in Euro geführt ist. Diese Bestellung bucht Ihre Kanzlei einzeln: Geben Sie den Monat ohne sie frei, dann steht sie mit ihrer Nummer auf dem Begleitblatt.',
							'Saldofest arbeitet ausschließlich mit Euro. %s Bestellungen tragen keine Währung, meist nach einem Import aus einem anderen Shopsystem, und können deshalb nicht gebucht werden; der Export ist blockiert. WooCommerce zeigt sie in der Währung Ihres Shops, Saldofest verarbeitet nur, was ausdrücklich in Euro geführt ist. Diese Bestellungen bucht Ihre Kanzlei einzeln: Geben Sie den Monat ohne sie frei, dann stehen sie mit ihrer Nummer auf dem Begleitblatt.',
							$count,
							'saldofest'
						),
						\Saldofest\Format::count( $count )
					)
					: sprintf(
						/* translators: 1: number of orders, 2: currency code */
						_n(
							'Saldofest arbeitet ausschließlich mit Euro. %1$s Bestellung in %2$s kann deshalb nicht gebucht werden, und der Export ist blockiert — eine Fremdwährungsbuchung ohne amtlichen Umrechnungskurs wäre falsch. Diese Bestellung bucht Ihre Kanzlei einzeln: Geben Sie den Monat ohne sie frei, dann steht sie mit ihrer Nummer auf dem Begleitblatt.',
							'Saldofest arbeitet ausschließlich mit Euro. %1$s Bestellungen in %2$s können deshalb nicht gebucht werden, und der Export ist blockiert — eine Fremdwährungsbuchung ohne amtlichen Umrechnungskurs wäre falsch. Diese Bestellungen bucht Ihre Kanzlei einzeln: Geben Sie den Monat ohne sie frei, dann stehen sie mit ihrer Nummer auf dem Begleitblatt.',
							$count,
							'saldofest'
						),
						\Saldofest\Format::count( $count ),
						$currency
					),

				/*
				 * BEFUND B-05: HIER STAND `null`, UND DAMIT BLIEB DIE
				 * HANDLUNGSSPALTE DES EINZIGEN ROTEN BEFUNDS MIT AUSWEG LEER.
				 *
				 * Der Satz daneben verspricht ihn seit jeher: „der Monat
				 * lässt sich bewusst ohne sie abschließen". Der Knopf, der
				 * genau das tut, steht auf derselben Seite - nur ueber der
				 * Pruefliste, und die kann fuenfzehn rote Zeilen lang sein.
				 * Auf dem Telefon (`sf-stapel`, jede Zeile ein Block) liegt
				 * er dann weit ausserhalb des Bildes.
				 *
				 * Eine fruehere Sitzung hat den Link ausdruecklich als
				 * „Laerm" verworfen („ein Link auf die eigene Seite waere
				 * Laerm", `RoterPunktHatAuswegTest`). Gemessen an der Laenge
				 * der Liste war das falsch: Ein Weg, den man erst suchen
				 * muss, ist fuer den muede Haendler am Kuechentisch kein Weg.
				 *
				 * Und das Wort dazu ist nicht „Beheben": Die Waehrung einer
				 * Bestellung laesst sich nicht beheben. Der Klick fuehrt zu
				 * einer ENTSCHEIDUNG, und `fix_label` sagt, zu welcher.
				 *
				 * LGP-0227-001 ([823]): Das Wort hiess „Ohne sie exportieren“ -
				 * der Link fuehrt zur Freigabe, und die exportiert nichts. Es heisst
				 * jetzt wie der Knopf des Reiters ([821]).
				 */
				'fix_url'   => '#sf-freigabe-r6',
				'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
			);
		}

		/*
		 * R20 (Paket 3, LGP-0302-012) - der Shop ist selbst ein Marktplatz.
		 *
		 * Dokan, MultiVendorX und aehnliche Plugins teilen eine Bestellung auf je
		 * eine Unterbestellung je Anbieter auf. Saldofest buchte Eltern- und
		 * Unterbestellungen: Umsatz und Steuer doppelt, und keine Regel schlug
		 * an. Ob der Betreiber die Umsaetze der Anbieter ueberhaupt als eigene
		 * bucht oder nur Provisionen, kann Saldofest nicht wissen - also haelt es
		 * an, statt zu raten. Gezaehlt am Speicher (`Monatsstand\Marktplatz`).
		 */
		$unterbestellungen = (int) ( $month_facts['unterbestellungen'] ?? 0 );
		if ( $unterbestellungen > 0 ) {
			$findings[] = array(
				'code'     => 'R20',
				'severity' => 'red',
				'text'     => sprintf(
					/* translators: %d: number of sub-orders */
					_n(
						'Im Monat steht %s Unterbestellung: Ihr Shop teilt Bestellungen auf Anbieter auf (ein Marktplatz-Plugin wie Dokan oder MultiVendorX). Saldofest würde Elternbestellung und Unterbestellungen buchen, also Umsatz und Steuer doppelt — und ob Sie die Umsätze der Anbieter als eigene buchen oder nur Ihre Provision, kann Saldofest nicht wissen. Einen Shop, der selbst Marktplatz ist, unterstützt Saldofest nicht. Sprechen Sie mit Ihrer Kanzlei, wie diese Umsätze gebucht werden.',
						'Im Monat stehen %s Unterbestellungen: Ihr Shop teilt Bestellungen auf Anbieter auf (ein Marktplatz-Plugin wie Dokan oder MultiVendorX). Saldofest würde Elternbestellungen und Unterbestellungen buchen, also Umsatz und Steuer doppelt — und ob Sie die Umsätze der Anbieter als eigene buchen oder nur Ihre Provision, kann Saldofest nicht wissen. Einen Shop, der selbst Marktplatz ist, unterstützt Saldofest nicht. Sprechen Sie mit Ihrer Kanzlei, wie diese Umsätze gebucht werden.',
						$unterbestellungen,
						'saldofest'
					),
					\Saldofest\Format::count( $unterbestellungen )
				),
				'fix_url'  => null,
			);
		}

		/*
		 * R21 (Paket 3, LGP-2002-001) - ein anderes Plugin nimmt Erstattungen aus
		 * den Abfragen.
		 *
		 * MultiVendorX haengt in der Verwaltung an jede `wc_get_orders()`-Abfrage
		 * `parent = 0`, auch an die nach Erstattungen; der Monat las dann keine
		 * einzige und buchte die Bestellungen ohne sie. Erkannt wird nicht das
		 * Plugin, sondern die Folge: Am Speicher stehen mehr Erstattungen, als
		 * der Lauf ueber WooCommerce gelesen hat.
		 */
		$sql_erstattungen  = (int) ( $month_facts['erstattungen_sql'] ?? 0 );
		$lauf_erstattungen = (int) ( $month_facts['erstattungen_lauf'] ?? $sql_erstattungen );
		if ( $sql_erstattungen > $lauf_erstattungen ) {
			$findings[] = array(
				'code'      => 'R21',
				'severity'  => 'red',
				'text'      => sprintf(
					/* translators: 1: refunds in the database, 2: refunds WooCommerce returned */
					__( 'Im Monat stehen %1$s Erstattungen in der Datenbank, WooCommerce hat Saldofest aber nur %2$s davon gegeben — ein anderes Plugin verändert die Bestellabfragen von WooCommerce (bekannt: MultiVendorX blendet in der Verwaltung Unterbestellungen aus und Erstattungen gleich mit). Gebucht würden die Bestellungen ohne ihre Erstattungen. Prüfen Sie unter „Plugins“, welches Plugin das tut, und exportieren Sie, solange es deaktiviert ist.', 'saldofest' ),
					\Saldofest\Format::count( $sql_erstattungen ),
					\Saldofest\Format::count( $lauf_erstattungen )
				),
				'fix_url'   => 'plugins.php',
				'fix_label' => __( 'Plugins öffnen', 'saldofest' ),
			);
		}

		/*
		 * R25 (Paket 3, LGP-0301-015, [806]) - bezahlte Bestellungen in einem Status, den kein aktives Plugin mehr anmeldet.
		 * WooCommerce gibt sie nicht mehr heraus; ihr Umsatz fehlte still im Stapel, und der Export lief gruen. Gezaehlt am
		 * Speicher (`OrderSnapshots::verwaiste_status()`), angehalten mit dem Weg zu den Plugins.
		 */
		$verwaist = null !== $month_facts ? (array) ( $month_facts['unnamed']['verwaist'] ?? array() ) : OrderSnapshots::verwaiste_status( $period );
		if ( (int) ( $verwaist['bezahlt'] ?? 0 ) > 0 ) {
			$status_liste = array();
			foreach ( (array) ( $verwaist['status'] ?? array() ) as $status => $anzahl ) {
				$status_liste[] = sprintf( '%1$s (%2$d)', (string) $status, (int) $anzahl );
			}
			$findings[] = array(
				'code'      => 'R25',
				'severity'  => 'red',
				'text'      => sprintf(
					/* translators: 1: number of orders, 2: sum, 3: status slugs with counts */
					_n(
						'%1$s bezahlte Bestellung über %2$s steht in einem Status, den kein aktives Plugin mehr anmeldet (%3$s). WooCommerce gibt sie nicht mehr heraus, deshalb kann Saldofest sie nicht in den Buchungsstapel aufnehmen — ihr Umsatz fehlte darin. Aktivieren Sie unter „Plugins“ das Plugin wieder, das diesen Status angelegt hat; dann nimmt der Buchungsstapel sie auf.',
						'%1$s bezahlte Bestellungen über %2$s stehen in einem Status, den kein aktives Plugin mehr anmeldet (%3$s). WooCommerce gibt sie nicht mehr heraus, deshalb kann Saldofest sie nicht in den Buchungsstapel aufnehmen — ihr Umsatz fehlte darin. Aktivieren Sie unter „Plugins“ das Plugin wieder, das diese Status angelegt hat; dann nimmt der Buchungsstapel sie auf.',
						(int) $verwaist['bezahlt'],
						'saldofest'
					),
					\Saldofest\Format::count( (int) $verwaist['bezahlt'] ),
					Money::format_eur( (int) ( $verwaist['bezahlt_cents'] ?? 0 ) ),
					implode( ', ', $status_liste )
				),
				'fix_url'   => 'plugins.php',
				'fix_label' => __( 'Plugins öffnen', 'saldofest' ),
			);
		}

		// Schritt 6.1 ([773], F1): eine Erstattung einer Bestellung in fremder Waehrung - aus welchem Monat die Bestellung
		// auch stammt. Bis dahin wurde sie im Monat der Erstattung als Euro gebucht (LGP-5151-003), ohne dass ein Satz es
		// sagte. Dieselbe Regel, dieselbe Freigabe; der Satz nennt, was es ist.
		$fremde_erstattungen = (array) ( $month_facts['fremde_erstattungen'] ?? array() );
		ksort( $fremde_erstattungen );
		foreach ( $fremde_erstattungen as $currency => $count ) {
			$findings[] = array(
				'code'      => 'R6',
				'severity'  => 'red',
				'text'      => sprintf(
					/* translators: 1: number of refunds, 2: currency code */
					_n(
						'Saldofest arbeitet ausschließlich mit Euro. %1$s Erstattung zu einer Bestellung in %2$s kann deshalb nicht gebucht werden, und der Export ist blockiert — eine Fremdwährungsbuchung ohne amtlichen Umrechnungskurs wäre falsch. Diese Erstattung bucht Ihre Kanzlei einzeln: Geben Sie den Monat ohne sie frei, dann steht sie mit der Nummer ihrer Bestellung auf dem Begleitblatt.',
						'Saldofest arbeitet ausschließlich mit Euro. %1$s Erstattungen zu Bestellungen in %2$s können deshalb nicht gebucht werden, und der Export ist blockiert — eine Fremdwährungsbuchung ohne amtlichen Umrechnungskurs wäre falsch. Diese Erstattungen bucht Ihre Kanzlei einzeln: Geben Sie den Monat ohne sie frei, dann stehen sie mit der Nummer ihrer Bestellung auf dem Begleitblatt.',
						(int) $count,
						'saldofest'
					),
					\Saldofest\Format::count( (int) $count ),
					(string) $currency
				),
				'fix_url'   => '#sf-freigabe-r6',
				'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
			);
		}

		// R1/R2 - mapping gaps, detected with the same resolvers the
		// pipeline uses (no duplicated logic).
		$pipeline = new LinePipeline();
		$seen_r1  = array();
		$seen_r2  = array();
		// Paket 3 ([818]): R1-Zeilen, die eine Bestellung nennen - gedeckelt wie R8 und R18 (`r1_aufnehmen()`).
		$r1_bestellungen = array();
		$issuer          = (array) ( \Saldofest\Invoice\InvoiceSettings::all()['issuer'] ?? array() );
		// Befund A1-02: a refund books against its PARENT's payment account
		// (5.6.3), so an order that produces no sale line can still need one.
		// The question is "does the month book anything that needs this
		// account?", not "does the order sell something?".
		$refunded = array();
		foreach ( $refunds as $refund ) {
			if ( 0 !== (int) $refund['amount_cents'] ) {
				$refunded[ (string) $refund['order_number'] ] = true;
			}
		}

		/*
		 * Befund C2-21: eine Erstattung bucht gegen die Konten ihres
		 * ELTERNTEILS, und das kann eine Bestellung eines frueheren
		 * Monats sein (5.6.3). Diese Bestellungen erreichen die Zeilen
		 * ueber `context_orders_for_refunds()` - die Pruefliste sah sie
		 * nicht. Fehlte dem Elternteil das Zahlartkonto, wurde daraus
		 * keine rote Zeile mit Beheben-Link, sondern erst spaeter der
		 * technische Abbruch der Pipeline als `F-S09` ganz ohne Link.
		 * Der Dienst nennt denselben Fall als R2 mit Beheben-Link.
		 *
		 * Gefragt wird nur, was die Erstattung wirklich bucht: das
		 * Zahlartkonto des Elternteils und die Erloeskonten der Saetze,
		 * die seine Erstattungen tragen. Die uebrigen Saetze des
		 * Elternteils erzeugen in diesem Monat keine Zeile und duerfen
		 * ihn nicht blockieren.
		 */
		$context_by_id = array();
		foreach ( $context_orders as $context_order ) {
			$context_by_id[ (int) $context_order['woo_order_id'] ] = $context_order;
		}
		// Paket 3 ([801]): Das Gutscheinkonto - fuer die Erstattung eines verkauften Gutscheins (die Bestellungen
		// fragen es unten). Ein Satz, eine Zeile, gleich wie oft es fehlt (`gutscheinkonto_pruefen()`).
		foreach ( $refunds as $refund ) {
			if ( 0 !== (int) $refund['amount_cents'] && true === ( $refund['gutschein'] ?? false ) ) {
				self::gutscheinkonto_pruefen( $settings, $settings_url, $findings, $seen_r1 );
			}
		}

		$refunded_parents = array();
		foreach ( $refunds as $refund ) {
			$parent_id = (int) ( $refund['parent_order_id'] ?? 0 );
			if ( 0 === (int) $refund['amount_cents'] || 0 === $parent_id || ! isset( $context_by_id[ $parent_id ] ) ) {
				continue; // Ein Elternteil DIESES Monats steht ohnehin in $orders.
			}
			if ( true === ( $refund['gutschein'] ?? false ) ) {
				// Paket 3 ([801]): bucht gegen das Gutscheinkonto, nicht gegen ein Erloeskonto - nur die Zahlart zaehlt.
				if ( ! isset( $refunded_parents[ $parent_id ] ) ) {
					$refunded_parents[ $parent_id ] = array(
						'order' => $context_by_id[ $parent_id ],
						'rates' => array(),
					);
				}
				continue;
			}
			if ( ! isset( $refunded_parents[ $parent_id ] ) ) {
				$refunded_parents[ $parent_id ] = array(
					'order' => $context_by_id[ $parent_id ],
					'rates' => array(),
				);
			}
			$refunded_parents[ $parent_id ]['rates'][ sprintf( '%.4f', (float) $refund['rate_percent'] ) ] = (float) $refund['rate_percent'];
		}
		foreach ( $refunded_parents as $parent ) {
			$order = $parent['order'];
			if ( 'EUR' !== $order['currency'] ) {
				continue;
			}
			foreach ( $parent['rates'] as $rate_percent ) {
				$negativ = self::unmoeglicher_satz( $order, $rate_percent );
				if ( null !== $negativ ) {
					self::r1_aufnehmen( $negativ, $seen_r1, $findings, $r1_bestellungen );
					continue;
				}
				try {
					$pipeline->revenue_account( $settings, $order, $rate_percent );
				} catch ( PipelineException $e ) {
					// Ein Elternteil aus einem Vormonat: R18 sieht nur die Bestellungen dieses Monats.
					self::r1_aufnehmen( self::r1_zeile( $e, $order, $settings_url, $issuer, false ), $seen_r1, $findings, $r1_bestellungen );
				}
			}
			try {
				$pipeline->payment_account( $settings, (string) $order['payment_method'], (string) ( $order['payment_method_title'] ?? $order['payment_method'] ) );
			} catch ( PipelineException $e ) {
				$key = (string) $order['payment_method'];
				if ( ! isset( $seen_r2[ $key ] ) ) {
					$seen_r2[ $key ] = true;
					$findings[]      = self::no_payment_account( $e, $settings_url );
				}
			}
		}

		foreach ( $orders as $order ) {
			if ( 'EUR' !== $order['currency'] ) {
				continue;
			}
			// Befund A1-02: only what books needs an account. This asked the
			// resolver for EVERY order, while the writer asks only once a
			// line exists - so a month whose only gateway-less order was a
			// 0,00 EUR one went red on a payment method that books nothing,
			// pointing at a form row that Observed refuses to offer for
			// exactly that case. Unsatisfiable, and the merchant's only way
			// out was to delete the order.
			if ( ! LinePipeline::books_any_line( $order ) && ! isset( $refunded[ (string) $order['order_number'] ] ) ) {
				continue;
			}
			try {
				$pipeline->payment_account( $settings, (string) $order['payment_method'], (string) ( $order['payment_method_title'] ?? $order['payment_method'] ) );
			} catch ( PipelineException $e ) {
				$key = (string) $order['payment_method'];
				if ( ! isset( $seen_r2[ $key ] ) ) {
					$seen_r2[ $key ] = true;
					$findings[]      = self::no_payment_account( $e, $settings_url );
				}
			}
			if ( LinePipeline::bucht_gutschein( $order ) ) {
				self::gutscheinkonto_pruefen( $settings, $settings_url, $findings, $seen_r1 );
			}
			foreach ( $order['tax_lines'] as $tax_line ) {
				if ( ! LinePipeline::tax_line_books( (array) $tax_line ) ) {
					continue; // Befund A1-02, same question as the writer.
				}
				$negativ = self::unmoeglicher_satz( $order, (float) $tax_line['rate_percent'] );
				if ( null !== $negativ ) {
					self::r1_aufnehmen( $negativ, $seen_r1, $findings, $r1_bestellungen );
					continue;
				}
				try {
					$pipeline->revenue_account( $settings, $order, (float) $tax_line['rate_percent'], (string) ( $tax_line['rate_country'] ?? '' ) );
				} catch ( PipelineException $e ) {
					// Befund I-3: the sentence, not the developer message. K-3: the link carries the anchor of the field the
					// finding is about - Paket 3 ([805]): or leads to the order itself. [818]: once per sentence and target.
					self::r1_aufnehmen( self::r1_zeile( $e, $order, $settings_url, $issuer ), $seen_r1, $findings, $r1_bestellungen );
				}
			}
		}
		$findings = array_merge( $findings, self::gedeckelt( $r1_bestellungen ) );

		// Refunds whose tax rate cannot be derived (data error class of R3).
		// Befund G3-07: gesammelt statt einzeln angehaengt - siehe gedeckelt().
		$r3 = array();
		foreach ( $unassignable_refunds as $refund ) {
			$r3[] = array(
				'code'     => 'R3',
				'severity' => 'red',
				'text'     => self::r3_satz( $refund ),
				// Befund P-3-007: derselbe Weg wie bei R8, R14, R15, R16 und
				// R18 - der Haendler oeffnet die Bestellung und sieht die
				// Erstattung. Ein roter Punkt, der eine Bestellnummer nennt
				// und nicht dorthin fuehrt, laesst ihn suchen.
				'fix_url'  => \Saldofest\Admin\OrderLinks::edit_path( (int) ( $refund['woo_order_id'] ?? 0 ) ),
				'vorgang'  => self::vorgang(
					array(
						'order_number' => $refund['order_number'] ?? '',
						'woo_order_id' => $refund['woo_order_id'] ?? 0,
					)
				),
			);
		}
		$findings = array_merge( $findings, self::gedeckelt( $r3 ) );

		/*
		 * R14 (Befund A19) - an order that carries tax without a tax
		 * breakdown.
		 *
		 * This is the rule blueprint 6.3 has described under R3 since the
		 * first draft, and that NEITHER side ever implemented: both built a
		 * different rule under that number and agreed with each other, so
		 * nothing looked wrong. The guard that holds the catalogue against
		 * 6.3 forced the question, and the honest answer is to implement it -
		 * the case is real.
		 *
		 * The sentence that used to stand here - "it is not undetected today:
		 * the revenue invariant catches it" - was WRONG, and it was the
		 * justification for this rule (Befund A1-07). The invariant compares
		 * sums, and the sum was right: `tax_buckets()` put the entire tax of
		 * such an order into an invented 0 % bucket, so the order DID produce
		 * a line, on the wrong account, and everything stayed green. The
		 * breakdown is empty now when it is empty, which is what this rule
		 * reads.
		 *
		 * PAKET 3 ([812], LGP-5151-009): DER RAT FUEHRTE IN EINE GESPERRTE BESTELLUNG.
		 *
		 * R14, R15, R16 und R19 sagten „Öffnen Sie die Bestellung und prüfen
		 * Sie …“, und der Link fuehrte in eine bezahlte, abgeschlossene
		 * Bestellung - WooCommerce laesst sie nicht mehr bearbeiten („This
		 * order is no longer editable“). Der einzige Weg heraus (In
		 * Wartestellung, Neu berechnen, Abschliessen) rechnete mit den
		 * HEUTIGEN Steuersaetzen, schickte dem Kaeufer die Abschlussmail noch
		 * einmal und liess das Rechnungsmodul eine neue Rechnung mit heutigem
		 * Datum ausstellen - ein abgerechneter Beleg war veraendert (GoBD
		 * Rz. 58 f.). Jetzt bucht eine solche Bestellung nie
		 * (`Datenfehler::bucht()`), die Regel haelt den Monat an, bis er
		 * bewusst ohne sie freigegeben ist, und das Begleitblatt nennt sie
		 * mit Betrag und Grund. Der Verweis fuehrt zur Freigabe.
		 */
		$r14 = array();
		foreach ( $euro as $order ) {
			if ( Datenfehler::r14( (array) $order ) ) {
				$r14[] = array(
					'code'      => 'R14',
					'severity'  => 'red',
					'text'      => sprintf(
						/* translators: 1: order number */
						__( 'Bestellung %1$s enthält Steuern ohne Aufschlüsselung nach Steuersätzen – meist hat ein anderes Plugin oder ein Import die Steuerzeilen verloren. Saldofest kann den Umsatz keinem Steuersatz zuordnen; der Buchungsstapel nimmt diese Bestellung deshalb nicht auf. Geben Sie den Monat ohne sie frei: Dann steht sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln aus Rechnung oder Bestellung. Die abgeschlossene Bestellung ändern Sie dafür nicht; sie ist abgerechnet und bleibt, wie sie ist. Häuft es sich, prüfen Sie unter „Plugins“, welches Plugin Bestellungen nachträglich verändert.', 'saldofest' ),
						(string) $order['order_number']
					),
					'fix_url'   => self::FREIGABE_DATENFEHLER,
					'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
				);
			}
		}
		$findings = array_merge( $findings, self::gedeckelt( $r14, true ), self::datenfehler_erstattungen( 'R14', $month_facts ) );

		/*
		 * R19 (Paket 3, LGP-0435-001) - der Satz einer Steuerzeile passt nicht
		 * zu ihrer Steuer.
		 *
		 * WooCommerce setzt `rate_percent` beim Aktualisieren einer Bestellung
		 * aus der HEUTIGEN Steuertabelle neu und laesst die Steuer stehen
		 * (WooCommerce #30365, offen seit 2021). Ein geloeschter 19-%-Satz macht
		 * aus 19,00 EUR Steuer eine 0-%-Bestellung, ein auf 19 % geaenderter
		 * 7-%-Satz eine 19-%-Bestellung mit 7,00 EUR Steuer - und Saldofest
		 * buchte den Satz, den die Zeile nannte: auf das falsche Konto, mit dem
		 * falschen Schluessel. Die Kontrolle rechnet Steuer gegen Satz × Netto
		 * (`OrderSnapshots::kontrolle()`); was nur Rundung ist, sagt G4.
		 *
		 * Paket 3 ([812]): Welcher Satz galt, weiss nur die Kanzlei - Saldofest
		 * setzt keinen aus eigener Rechnung ([728]) und bucht die Bestellung
		 * nicht. Der Monat laesst sich ohne sie freigeben (siehe R14).
		 */
		$r19 = array();
		foreach ( $euro as $order ) {
			foreach ( Datenfehler::r19( (array) $order ) as $pruefung ) {
				$r19[] = array(
					'code'      => 'R19',
					'severity'  => 'red',
					'text'      => sprintf(
						/* translators: 1: order number, 2: rate of the tax line, 3: tax amount with its currency sign, 4: net amount with its currency sign, 5: rate the amounts give */
						__( 'Bestellung %1$s: Die Steuerzeile nennt %2$s %%, die Steuer von %3$s auf %4$s netto entspricht aber %5$s %%. WooCommerce setzt den Satz beim Aktualisieren einer Bestellung neu aus der heutigen Steuertabelle – wurde ein Steuersatz seitdem geändert oder gelöscht, steht hier der falsche. Welcher Satz galt, weiß Ihre Kanzlei; der Buchungsstapel nimmt diese Bestellung deshalb nicht auf. Geben Sie den Monat ohne sie frei: Dann steht sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln aus Rechnung oder Bestellung. Die abgeschlossene Bestellung ändern Sie dafür nicht; sie ist abgerechnet und bleibt, wie sie ist. Damit es nicht wieder vorkommt: Aktualisieren Sie ältere Bestellungen nicht mehr, nachdem Sie einen Steuersatz geändert oder gelöscht haben.', 'saldofest' ),
						(string) $order['order_number'],
						self::satz_de( (float) $pruefung['rate_percent'] ),
						Money::format_eur( (int) $pruefung['tax_cents'] ),
						Money::format_eur( (int) $pruefung['net_cents'] ),
						null === $pruefung['satz_ergibt'] ? '–' : self::satz_de( (float) $pruefung['satz_ergibt'] )
					),
					'fix_url'   => self::FREIGABE_DATENFEHLER,
					'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
				);
			}
		}
		$findings = array_merge( $findings, self::gedeckelt( $r19, true ), self::datenfehler_erstattungen( 'R19', $month_facts ) );

		/*
		 * R29 (Paket 3, [830], LGP-7030-015) - die Steuer eines anderen Staats auf einer Lieferung, die dort nicht ankommt.
		 *
		 * Bis hierher sagte das R1 (`steuerland_abweichend`, [805]) - ohne Freigabe, und der Rat „Klären Sie mit Ihrer
		 * Kanzlei, wie die Bestellung zu berichtigen ist“ fuehrte in eine bezahlte, abgeschlossene Bestellung, die
		 * WooCommerce nicht mehr bearbeiten laesst. Ein Monat hing so an einer einzigen Bestellung. Jetzt ist es ein
		 * Datenfehler wie R14 bis R19 ([812]): Die Bestellung bucht nie (`Datenfehler::r29()`), der Monat laesst sich ohne
		 * sie freigeben, und das Blatt nennt sie mit Betrag und Grund. Welche Steuer geschuldet ist, entscheidet die
		 * Kanzlei; der Satz nennt die Einstellung, die es beim naechsten Mal verhindert.
		 */
		$r29 = array();
		foreach ( $euro as $order ) {
			$fremd = Datenfehler::r29( (array) $order );
			if ( null === $fremd ) {
				continue;
			}
			$r29[] = array(
				'code'      => 'R29',
				'severity'  => 'red',
				'text'      => sprintf(
					/* translators: 1: order number, 2: destination, 3: tax rate, 4: country of the tax rate */
					__( 'Bestellung %1$s wird nach %2$s geliefert, trägt aber den Steuersatz %3$s %% von %4$s. Meist berechnet der Shop die Steuer nach der Rechnungsanschrift – bei Waren zählt, wohin sie geliefert werden. Welche Steuer geschuldet ist, entscheidet Ihre Kanzlei; der Buchungsstapel nimmt diese Bestellung deshalb nicht auf. Geben Sie den Monat ohne sie frei: Dann steht sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln aus Rechnung oder Bestellung. Die abgeschlossene Bestellung ändern Sie dafür nicht; sie ist abgerechnet und bleibt, wie sie ist. Damit es nicht wieder vorkommt: Stellen Sie unter WooCommerce · Einstellungen · Steuer bei „Steuer berechnen auf Basis von“ die Lieferanschrift ein.', 'saldofest' ),
					(string) $order['order_number'],
					'' !== $fremd['ziel'] ? EuCountries::gebiet_name( $fremd['ziel'] ) : __( 'ohne Angabe', 'saldofest' ),
					CompanionSheet::format_rate( $fremd['satz'] ),
					$fremd['steuerland']
				),
				'fix_url'   => self::FREIGABE_DATENFEHLER,
				'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
			);
		}
		$findings = array_merge( $findings, self::gedeckelt( $r29, true ), self::datenfehler_erstattungen( 'R29', $month_facts ) );

		// R22 (Paket 3, [801], LGP-0288-003) - ein Mehrzweck-Gutschein mit Umsatzsteuer; siehe `gutschein_steuer_findings()`.
		$findings = array_merge( $findings, self::gedeckelt( self::gutschein_steuer_findings( $orders ) ) );

		/*
		 * R16 (Befund C1-3) - a negative item in the breakdown.
		 *
		 * A discount without tax - a fee line with a negative total and no tax
		 * rows - lands in the untaxed remainder, and if it is larger than the
		 * untaxed positions the 0 % bucket turns negative. Both writers then
		 * refuse the line with "Amount must be positive", and the sentence the
		 * merchant read pointed at a DATEV FORMAT rule and asked for a
		 * diagnose file - about an order this rule can simply name.
		 */
		$r16 = array();
		foreach ( $euro as $order ) {
			$negativ = Datenfehler::r16( (array) $order );
			if ( null === $negativ ) {
				continue;
			}

			/*
			 * Befund A04-08: Der Satz nannte EINE Ursache - "ein
			 * steuerfreier Rabatt groesser als die steuerfreien
			 * Positionen" -, die Pruefung dahinter fragt aber nur
			 * `$amount < 0` und kennt den Steuersatz gar nicht. Bei
			 * einem negativen 19-%-Posten schickte der Satz den
			 * Haendler auf die Suche nach einem steuerfreien Rabatt,
			 * den es in dieser Bestellung nicht gibt.
			 *
			 * LGP-0222-025 ([823]): „ein Posten der Aufteilung nach Steuersaetzen“ zeigt keine Bestellung - sie zeigt Artikel,
			 * Versand und Gebuehren. Der Satz sagt es in diesen Woertern.
			 */
			if ( 0.0 === $negativ['satz'] ) {
				$ursache = __( 'Das entsteht, wenn ein Rabatt ohne Steuer größer ist als die Artikel ohne Steuer.', 'saldofest' );
			} else {
				$ursache = sprintf(
					/* translators: 1: the tax rate of the negative bucket */
					__( 'Betroffen ist der Steuersatz %1$s — das entsteht, wenn ein Rabatt oder eine Gutschrift diesem Steuersatz zugeordnet ist und größer ausfällt als die Artikel zu diesem Satz.', 'saldofest' ),
					CompanionSheet::format_rate( $negativ['satz'] ) . ' %'
				);
			}
			$r16[] = array(
				'code'      => 'R16',
				'severity'  => 'red',
				'text'      => sprintf(
					/* translators: 1: order number, 2: the negative amount, 3: the cause */
					__( 'Bei Bestellung %1$s ergeben Artikel, Versand und Gebühren zu einem Steuersatz zusammen einen negativen Betrag (%2$s). %3$s Einen negativen Umsatz gibt es im DATEV-Format nicht, und der Buchungsstapel nimmt diese Bestellung deshalb nicht auf. Geben Sie den Monat ohne sie frei: Dann steht sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln aus Rechnung oder Bestellung. Die abgeschlossene Bestellung ändern Sie dafür nicht; sie ist abgerechnet und bleibt, wie sie ist.', 'saldofest' ),
					(string) $order['order_number'],
					Money::format_eur( $negativ['betrag'] ),
					$ursache
				),
				'fix_url'   => self::FREIGABE_DATENFEHLER,
				'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
			);
		}
		$findings = array_merge( $findings, self::gedeckelt( $r16, true ), self::datenfehler_erstattungen( 'R16', $month_facts ) );

		/*
		 * R15 (Befund A1-07) - the breakdown does not add up to the order.
		 *
		 * DECISIONS #13 lets a ROUNDING delta be assigned to the largest
		 * bucket and disclosed as G4. Rounding of k independently rounded
		 * values cannot exceed k cents; beyond that the difference is not
		 * rounding, and absorbing it silently moved a whole tax amount onto
		 * the wrong account. Out of bounds the buckets stay as derived, and
		 * this rule reads the mismatch that is then visible.
		 *
		 * Deliberately built from the three numbers BOTH sides hold - order
		 * total, order tax, and the buckets. `tax_reconcile_delta` does not
		 * travel and must not (4.5), so a rule that needed it would be
		 * plugin-only, and the service would export the file the plugin
		 * refuses. That is the "two books" of M-3, and it is not worth
		 * repeating for a rule about wrong accounts.
		 */
		$mismatched   = array();
		$r15          = array();
		$preisstellen = Shopfakten::preisstellen();
		foreach ( $euro as $order ) {
			$abweichung = Datenfehler::r15( (array) $order );
			if ( null === $abweichung ) {
				continue;
			}
			$mismatched[ (string) $order['order_number'] ] = true;
			// Befund C2-03: the sentence named BOTH figures even when only one
			// of them differed, so a merchant read "Steuer 0,20 statt 0,20" as
			// the evidence for a difference. It names what differs, and only
			// that.
			$parts = array();
			if ( $abweichung['summe_weicht_ab'] ) {
				$parts[] = sprintf(
					/* translators: 1: sum of the breakdown, 2: order total */
					__( 'die Summe ergibt %1$s statt %2$s', 'saldofest' ),
					Money::format_eur( $abweichung['summe'] ),
					Money::format_eur( $abweichung['ziel'] )
				);
			}
			if ( $abweichung['steuer_weicht_ab'] ) {
				$parts[] = sprintf(
					/* translators: 1: tax of the breakdown, 2: tax of the order */
					__( 'die Steuer ergibt %1$s statt %2$s', 'saldofest' ),
					Money::format_eur( $abweichung['steuer'] ),
					Money::format_eur( (int) $order['total_tax_cents'] )
				);
			}
			$r15[] = array(
				'code'      => 'R15',
				'severity'  => 'red',
				// Befund A04-08: Der Satz schickte zur BESTELLUNG - und bei der
				// haeufigsten Ursache ist dort nichts zu sehen. Paket 3 ([812]): Er
				// schickt zur Freigabe und nennt die beiden haeufigsten Ursachen als
				// Weg fuer das naechste Mal. LGP-0222-025 ([823]): in den Woertern
				// der Bestellung, nicht „die Aufteilung nach Steuersaetzen“.
				// LGP-0223-007 ([823]): Rechnet der Shop nicht mit zwei
				// Nachkommastellen, rundet WooCommerce die Steuer auf seine - dann
				// ist das die Ursache, nicht die Rundungseinstellung (G33).
				'text'      => 2 === $preisstellen
					? sprintf(
						/* translators: 1: order number, 2: what differs, one or two clauses */
						__( 'Bei Bestellung %1$s ergeben Artikel, Versand und Gebühren mit ihrer Steuer nicht die Summen der Bestellung: %2$s – mehr, als Rundung erklären kann. Saldofest weiß nicht, welcher Betrag stimmt; der Buchungsstapel nimmt diese Bestellung deshalb nicht auf. Geben Sie den Monat ohne sie frei: Dann steht sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln aus Rechnung oder Bestellung. Die abgeschlossene Bestellung ändern Sie dafür nicht; sie ist abgerechnet und bleibt, wie sie ist. Damit es nicht wieder vorkommt: Meist verändert ein weiteres Plugin die Steuerzeilen nachträglich, oder unter WooCommerce · Einstellungen · Steuer ist bei „Rundung“ der Haken „Steuern auf der Ebene der Zwischensumme runden, statt pro Position zu runden“ gesetzt – prüfen Sie beides.', 'saldofest' ),
						(string) $order['order_number'],
						\Saldofest\Format::enumerate( $parts )
					)
					: sprintf(
						/* translators: 1: order number, 2: what differs, one or two clauses, 3: decimals of the shop's prices */
						_n(
							'Bei Bestellung %1$s ergeben Artikel, Versand und Gebühren mit ihrer Steuer nicht die Summen der Bestellung: %2$s – mehr, als Rundung erklären kann. Saldofest weiß nicht, welcher Betrag stimmt; der Buchungsstapel nimmt diese Bestellung deshalb nicht auf. Geben Sie den Monat ohne sie frei: Dann steht sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln aus Rechnung oder Bestellung. Die abgeschlossene Bestellung ändern Sie dafür nicht; sie ist abgerechnet und bleibt, wie sie ist. Damit es nicht wieder vorkommt: Ihr Shop rechnet mit %3$d Nachkommastelle, und WooCommerce rundet die Steuer dann auf diese Stelle – stellen Sie unter WooCommerce · Einstellungen · Allgemein die „Anzahl Dezimalstellen“ auf 2.',
							'Bei Bestellung %1$s ergeben Artikel, Versand und Gebühren mit ihrer Steuer nicht die Summen der Bestellung: %2$s – mehr, als Rundung erklären kann. Saldofest weiß nicht, welcher Betrag stimmt; der Buchungsstapel nimmt diese Bestellung deshalb nicht auf. Geben Sie den Monat ohne sie frei: Dann steht sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln aus Rechnung oder Bestellung. Die abgeschlossene Bestellung ändern Sie dafür nicht; sie ist abgerechnet und bleibt, wie sie ist. Damit es nicht wieder vorkommt: Ihr Shop rechnet mit %3$d Nachkommastellen, und WooCommerce rundet die Steuer dann auf diese Stellen – stellen Sie unter WooCommerce · Einstellungen · Allgemein die „Anzahl Dezimalstellen“ auf 2.',
							$preisstellen,
							'saldofest'
						),
						(string) $order['order_number'],
						\Saldofest\Format::enumerate( $parts ),
						$preisstellen
					),
				'fix_url'   => self::FREIGABE_DATENFEHLER,
				'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
			);
		}
		$findings = array_merge( $findings, self::gedeckelt( $r15, true ), self::datenfehler_erstattungen( 'R15', $month_facts ) );

		// G11 (Befund A1-03) - the month was exported once and has moved
		// since. The file is with the Kanzlei and no longer matches the shop;
		// yellow, because a second run is the answer and the merchant decides
		// when to make it. The drift is computed by the caller so this class
		// stays free of the database.
		if ( null !== $drift && true === ( $drift['changed'] ?? false ) ) {
			$findings[] = self::drift_befund( $drift, \Saldofest\Folgen::anzahl( $orders ) );
		}

		// Befund C2-09: `$mismatched` was built here and read in
		// yellow_findings() - a variable that never crossed the function
		// boundary, so `isset()` on it was silently false and the G4
		// exception below it was dead code since the day it was written.
		// The same order was then called "wrong accounts" in red and
		// "rounding" in yellow, which is the pair of sentences DECISIONS
		// [209] set out to prevent.
		return self::sortiert(
			array_merge(
				$findings,
				self::yellow_findings( $period, $settings, $orders, $refunds, $unbooked_parent_refunds, $mismatched, $month_facts, $context_orders ),
				self::invoice_findings( $orders )
			)
		);
	}

	/**
	 * Wie viele Bestellungen eine Regel einzeln nennt, bevor sie zusammenfasst.
	 *
	 * Fünf, wie bei G12 und G16 — dieselbe Zahl, damit die Prüfliste nicht an
	 * zwei Stellen zwei Maße hat.
	 */
	public const JE_BESTELLUNG_MAX = 5;

	/**
	 * Die Folge der gelben Befunde: zuerst, was eine Buchung betreffen kann, zuletzt, was nur erklärt (LGP-0222-009,
	 * [818]). Gehalten gegen `fixtures/checklist-rules.json` (`gelb_folge.codes`, `GelbNachTragweiteTest`).
	 *
	 * @var array<int, string>
	 */
	public const GELB_FOLGE = array( 'G11', 'G15', 'G27', 'G12', 'G34', 'G47', 'G48', 'G19', 'G21', 'G20', 'G3', 'G41', 'G40', 'G22', 'G31', 'G39', 'G18', 'G49', 'G26', 'G37', 'G29', 'G43', 'G42', 'G38', 'G4', 'G45', 'G33', 'G25', 'G28', 'G32', 'G35', 'G10', 'G13', 'G6', 'G8', 'G44', 'G36', 'G7', 'G9', 'G17', 'G1', 'G2', 'G16', 'G24', 'G5', 'G23' );

	/**
	 * Die gelben Befunde, die nur erklären - ihr Satz sagt selbst, dass nichts zu tun ist (LGP-0301-012, LGP-0301-013,
	 * [818]). Sie stehen zuletzt und heißen auf dem Bildschirm „Auskunft“, nicht „Hinweis“.
	 *
	 * @var array<int, string>
	 */
	public const AUSKUNFT = array( 'G24', 'G5', 'G23' );

	/**
	 * Bestellnummern für einen Satz: jede einmal, nach Nummer, höchstens fünf, und der Rest als Zahl (LGP-0205-015,
	 * LGP-0416-012, LGP-0222-007; [818]).
	 *
	 * G12 nannte die Nummer je Erstattung - eine Bestellung mit zwei Erstattungen stand zweimal da - und schnitt nach
	 * fünf ab, ohne es zu sagen; G4, G24, G25, G26, G28 und G29 hängten „ …“ an, ohne zu sagen, wie viele fehlen. Die
	 * Kanzlei klärte fünf Fälle und hielt die Sache für erledigt. Die Folge nach Nummer macht die fünf genannten zu
	 * denselben fünf, gleich in welcher Reihenfolge die Abfrage sie lieferte.
	 *
	 * @param array<int, string> $nummern Bestellnummern, auch doppelt.
	 */
	public static function nummern( array $nummern ): string {
		$eindeutig = array_values( array_unique( array_map( 'strval', $nummern ) ) );
		usort( $eindeutig, 'strnatcmp' );
		$rest = count( $eindeutig ) - self::JE_BESTELLUNG_MAX;
		if ( $rest <= 0 ) {
			return \Saldofest\Format::enumerate( $eindeutig );
		}
		return sprintf(
			/* translators: 1: the first five order numbers, comma-separated, 2: how many more there are */
			__( '%1$s und %2$s weitere', 'saldofest' ),
			implode( ', ', array_slice( $eindeutig, 0, self::JE_BESTELLUNG_MAX ) ),
			\Saldofest\Format::count( $rest )
		);
	}

	/**
	 * Wohin die Datenfehler fuehren (R14, R15, R16, R19, seit [830] R29): zur Freigabe auf derselben Seite (Paket 3, [812]) -
	 * wie R6 seit B-05. Die
	 * Bestellung selbst laesst WooCommerce nicht mehr bearbeiten; ein Link dorthin versprach eine Handlung, die es nicht
	 * gibt (LGP-5151-009). `JederAnkerHatEinZielTest` haelt den Anker gegen den Bereich der Exportseite.
	 */
	public const FREIGABE_DATENFEHLER = '#sf-freigabe-datenfehler';

	/**
	 * Die Erstattungen dieses Monats zu Bestellungen mit einem Datenfehler - ein Fund je Regel, mit derselben Freigabe
	 * wie die Bestellungen (Paket 3, [812]).
	 *
	 * Die Bestellung kann aus einem frueheren Monat stammen; gebucht wird ihre Erstattung trotzdem nicht. Bei R14 liess
	 * sie sich ohnehin keinem Satz zuordnen (bis dahin R3, ohne Freigabe: „Erst wenn die Bestellung stimmt …“), bei R19
	 * waere sie zum falschen Satz gebucht worden. Wie bei der Fremdwaehrung ([773] F1) bucht die Kanzlei sie einzeln.
	 *
	 * @param string                    $regel       Eine Regel aus `Datenfehler::REGELN`.
	 * @param array<string, mixed>|null $month_facts Die Monatsfakten; `datenfehler_erstattungen` je Regel mit `anzahl`,
	 *                                               `summe` und `nummern`.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}>
	 */
	private static function datenfehler_erstattungen( string $regel, ?array $month_facts ): array {
		$je = (array) ( $month_facts['datenfehler_erstattungen'][ $regel ] ?? array() );
		if ( (int) ( $je['anzahl'] ?? 0 ) < 1 ) {
			return array();
		}
		$anzahl  = (int) $je['anzahl'];
		$nummern = array_values( array_unique( array_map( 'strval', (array) ( $je['nummern'] ?? array() ) ) ) );
		// LGP-0205-015 ([818]): jede Bestellung einmal, nach Nummer, der Rest als Zahl.
		$liste = self::nummern( $nummern );
		return array(
			array(
				'code'      => $regel,
				'severity'  => 'red',
				'text'      => 1 === $anzahl
					? sprintf(
						/* translators: 1: number of refunds (1), 2: amount, 3: the data error in a few words, 4: order number */
						__( '%1$s Erstattung über %2$s gehört zu einer Bestellung mit einem Datenfehler im Shop – %3$s (Bestellung %4$s). Der Buchungsstapel führt sie deshalb nicht. Geben Sie den Monat ohne sie frei: Dann steht sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln.', 'saldofest' ),
						\Saldofest\Format::count( $anzahl ),
						Money::format_eur( (int) ( $je['summe'] ?? 0 ) ),
						Datenfehler::kurz( $regel ),
						$liste
					)
					: sprintf(
						/* translators: 1: number of refunds, 2: amount, 3: the data error in a few words, 4: order numbers */
						__( '%1$s Erstattungen über %2$s gehören zu Bestellungen mit einem Datenfehler im Shop – %3$s (Bestellungen %4$s). Der Buchungsstapel führt sie deshalb nicht. Geben Sie den Monat ohne sie frei: Dann stehen sie mit Betrag und Grund auf dem Begleitblatt, und Ihre Kanzlei bucht sie einzeln.', 'saldofest' ),
						\Saldofest\Format::count( $anzahl ),
						Money::format_eur( (int) ( $je['summe'] ?? 0 ) ),
						Datenfehler::kurz( $regel ),
						$liste
					),
				'fix_url'   => self::FREIGABE_DATENFEHLER,
				'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
			),
		);
	}

	/**
	 * Der Weg zu den Bestellungen eines gelben Befunds: zu der einen, wenn es eine ist (LGP-0416-012, [818]).
	 *
	 * @param array<string, int> $bestellungen Bestellnummer => Kennung.
	 * @param string|null        $sonst        Der Weg bei mehreren (`null`: keiner).
	 * @return array{fix_url: string|null, fix_label?: string}
	 */
	private static function weg_zu( array $bestellungen, ?string $sonst ): array {
		if ( 1 === count( $bestellungen ) ) {
			return array(
				'fix_url'   => \Saldofest\Admin\OrderLinks::edit_path( (int) reset( $bestellungen ) ),
				'fix_label' => __( 'Bestellung öffnen', 'saldofest' ),
			);
		}
		return null === $sonst
			? array( 'fix_url' => null )
			: array(
				'fix_url'   => $sonst,
				'fix_label' => __( 'Bestellungen ansehen', 'saldofest' ),
			);
	}

	/**
	 * Der Satz von R3 - je nach dem Weg, auf dem die Aufteilung scheiterte.
	 *
	 * Der Grund reist mit der Erstattung, und jeder hat seinen ganzen Satz (Katalog: `text`, `text_positionen`,
	 * `text_ueberschritten`, `text_keine_aufteilung`) - nicht die Zahl der Steuersaetze der Bestellung entscheidet, denn
	 * eine Erstattung MIT Positionen auf einer Bestellung mit zwei Saetzen ist ein anderer Fall als eine ohne. Ein
	 * Monatsstand ohne Grund traegt noch `parent_rates`; er bekommt die alte Unterscheidung.
	 *
	 * Eine Erstattung laesst WooCommerce nicht bearbeiten, nur loeschen. Wo der Weg aus dem roten Punkt eine neue
	 * Erfassung ist, sagt der Satz deshalb auch, womit: „Manuell erstatten“ - wer loescht und ueber den Zahlungsanbieter
	 * neu erstattet, zahlt den Betrag ein zweites Mal aus.
	 *
	 * @param array<string, mixed> $refund Die nicht zuordenbare Erstattung.
	 */
	private static function r3_satz( array $refund ): string {
		$nummer = (string) ( $refund['order_number'] ?? '' );
		$grund  = (string) ( $refund['grund'] ?? '' );
		if ( '' === $grund ) {
			$grund = (int) ( $refund['parent_rates'] ?? 2 ) > 1 ? 'mehrere_saetze' : 'positionen';
		}
		if ( 'positionen' === $grund ) {
			return sprintf(
				/* translators: 1: order number */
				__( 'Zu Bestellung %1$s existiert eine Erstattung, deren Positionen nicht ihren Betrag ergeben – die Differenz ist größer, als Rundung erklären kann. Diese Erstattung würde falsch gebucht. Löschen Sie die Erstattung in der Bestellung und erfassen Sie sie dort neu über die Artikel, die sie betrifft, mit „Manuell erstatten“: Das Löschen holt kein Geld zurück, und „Manuell erstatten“ zahlt keines ein zweites Mal aus.', 'saldofest' ),
				$nummer
			);
		}
		if ( 'ueberschritten' === $grund ) {
			$satz = self::satz_de( (float) ( $refund['satz'] ?? 0 ) );
			return sprintf(
				/* translators: 1: order number, 2: tax rate without the percent sign */
				__( 'Zu Bestellung %1$s übersteigen die Erstattungen zu %2$s %% zusammen den Anteil dieses Steuersatzes an der Bestellung – vermutlich ist eine Erstattung doppelt erfasst. Diese Erstattung würde zu viel mindern. Öffnen Sie die Bestellung und prüfen Sie ihre Erstattungen.', 'saldofest' ),
				$nummer,
				$satz
			);
		}
		if ( 'keine_aufteilung' === $grund ) {
			return sprintf(
				/* translators: 1: order number */
				__( 'Zu Bestellung %1$s existiert eine Erstattung, bei der nur ein Betrag und keine Artikel eingetragen sind, und die Bestellung selbst hat keine Steuerzeilen (siehe R14). Erst wenn die Bestellung stimmt, lässt sich die Erstattung zuordnen. Öffnen Sie die Bestellung.', 'saldofest' ),
				$nummer
			);
		}
		return sprintf(
			/* translators: 1: order number */
			__( 'Zu Bestellung %1$s existiert eine Erstattung, bei der nur ein Betrag und keine Artikel eingetragen sind; ihr Steuersatz lässt sich nicht eindeutig ableiten (die Bestellung bucht zu mehreren Steuersätzen; ein unversteuerter Anteil wie eine Geschenkkarte zählt als eigener). Diese Erstattung würde falsch gebucht. Löschen Sie die Erstattung in der Bestellung und erfassen Sie sie dort neu über die Artikel, die sie betrifft, mit „Manuell erstatten“: Das Löschen holt kein Geld zurück, und „Manuell erstatten“ zahlt keines ein zweites Mal aus.', 'saldofest' ),
			$nummer
		);
	}

	/**
	 * R1 fuer das Gutscheinkonto (Paket 3, [801]): ein verkaufter Mehrzweck-Gutschein, eine eingeloeste Geschenkkarte
	 * oder die Erstattung eines Gutscheins braucht es. Eine Zeile, gleich wie oft es fehlt.
	 *
	 * @param array<string, mixed>                                                                  $settings     Settings JSON.
	 * @param string                                                                                $settings_url Base URL of the settings tab.
	 * @param array<int, array{code: string, severity: string, text: string, fix_url: string|null}> $findings     Die Befunde, ergaenzt.
	 * @param array<string, bool>                                                                   $seen_r1      Schon gemeldete R1-Ursachen.
	 */
	private static function gutscheinkonto_pruefen( array $settings, string $settings_url, array &$findings, array &$seen_r1 ): void {
		if ( isset( $seen_r1['gutschein'] ) ) {
			return;
		}
		try {
			LinePipeline::gutscheinkonto( $settings );
		} catch ( PipelineException $e ) {
			$seen_r1['gutschein'] = true;
			$findings[]           = array(
				'code'     => 'R1',
				'severity' => 'red',
				'text'     => self::finding_text( $e ),
				'fix_url'  => self::fix_url( $settings_url, $e->sf_code, $e->sf_context ),
			);
		}
	}

	/**
	 * Ein Steuersatz deutsch, ohne nutzlose Nachkommastellen: 19, 5,5, 25,5.
	 *
	 * @param float $satz Der Satz in Prozent.
	 */
	private static function satz_de( float $satz ): string {
		return rtrim( rtrim( number_format( $satz, 2, ',', '' ), '0' ), ',' );
	}

	/**
	 * Eine Regel, die je Bestellung meldet, auf ein lesbares Maß gebracht
	 * (Befund G3-07).
	 *
	 * R1 und R2 entkoppeln seit jeher (`$seen_r1`, `$seen_r2`), R6 fasst je
	 * Waehrung zusammen, G12 und G16 schneiden nach fuenf Nummern ab. **R3,
	 * R8, R14, R15, R16 und R18 meldeten je Bestellung eine eigene Zeile,
	 * ungedeckelt.** Ein Plugin, das die Steuerzeilen aller Bestellungen
	 * zerschiesst - genau der Fall, den R14 selbst beschreibt -, erzeugte in
	 * einem Monat mit 2.000 Bestellungen bis zu 2.000 rote Zeilen: jede mit
	 * eigenem Satz, eigenem Link, auf dem Telefon jede als eigener Block. Die
	 * Pruefliste, die den Stand zeigen soll, wurde selbst unlesbar, und der
	 * Vorschau-Block darunter ist bei `blocked` ohnehin ausgeblendet - es
	 * blieb eine rote Wand. `PREVIEW_LIMIT` schuetzt davor nicht: Es schuetzt
	 * vor dem RECHNEN, nicht vor dem DRUCKEN.
	 *
	 * DIE SAMMELZEILE TRAEGT DENSELBEN CODE UND DIESELBE FARBE. Sie ist kein
	 * Hinweis ueber den Befund, sie IST der Befund - nur zusammengefasst. Ein
	 * eigener Code haette jede Zaehlung, jeden Filter und das Begleitblatt
	 * daneben laufen lassen.
	 *
	 * IHR `fix_url` IST `null`, UND DAS IST KEINE LUECKE: Sie meint keine
	 * einzelne Bestellung, sondern die uebrigen. Der Weg steht im Satz - die
	 * fuenf genannten zuerst, danach zeigt die Liste die naechsten. Die
	 * beiden Waechter, die jeden roten Punkt auf Ausweg und Handlung pruefen
	 * (`RoterPunktHatAuswegTest`, `RoterSatzNenntDieHandlungTest`), lesen
	 * Code-LITERALE aus dem Quelltext und sehen diese Zeile deshalb nicht;
	 * `KeineRoteWandTest` prueft sie an ihrer Stelle.
	 *
	 * PAKET 3 ([812]): EIN DATENFEHLER WIRD NICHT BEHOBEN, SONDERN FREIGEGEBEN.
	 * Fuer die Datenfehler (`Datenfehler::REGELN`) waere „beheben Sie zuerst die fuenf
	 * genannten“ der Rat, den LGP-5151-009 als Sackgasse fand: Die
	 * abgeschlossene Bestellung laesst sich nicht bearbeiten. Ihre
	 * Sammelzeile (`$freigebbar`) sagt, dass das Begleitblatt jede nennt, und
	 * fuehrt zur Freigabe.
	 *
	 * PAKET 3 ([823], LGP-0301-011): UND DIE UEBRIGEN STEHEN NICHT NUR ALS ZAHL DA.
	 * Fuer die anderen Regeln blieb der Rat „beheben Sie zuerst die fuenf
	 * genannten“ - bei einer Ursache, die hundert Bestellungen auf einmal
	 * trifft, brauchen Haendler und Kanzlei die ganze Liste, nicht die
	 * naechsten fuenf. Eine Zeile bringt ihre Bestellung mit (`vorgang`:
	 * Nummer und Kennung); hinter den ersten fuenf traegt die Sammelzeile sie
	 * als `weitere`, und der Export-Reiter klappt sie mit ihrem Weg auf. Der
	 * Satz bleibt, wie er ist: Der Dienst zeigt ihn ohne die Liste, die nur
	 * im Plugin reist (`Draht::satz_pruefliste()` nimmt sie nicht mit).
	 *
	 * @param array<int, array<string, mixed>> $zeilen     Alle Zeilen EINER Regel.
	 * @param bool                             $freigebbar Ein Datenfehler, den der Haendler freigibt statt behebt.
	 * @return array<int, array<string, mixed>>
	 */
	public static function gedeckelt( array $zeilen, bool $freigebbar = false ): array {
		$vorgaenge = array();
		foreach ( array_keys( $zeilen ) as $stelle ) {
			$vorgaenge[] = $zeilen[ $stelle ]['vorgang'] ?? null;
			unset( $zeilen[ $stelle ]['vorgang'] );
		}
		$zeilen = array_values( $zeilen );
		if ( count( $zeilen ) <= self::JE_BESTELLUNG_MAX ) {
			return $zeilen;
		}
		$rest    = count( $zeilen ) - self::JE_BESTELLUNG_MAX;
		$gekappt = array_slice( $zeilen, 0, self::JE_BESTELLUNG_MAX );
		if ( $freigebbar ) {
			$gekappt[] = array(
				'code'      => $zeilen[0]['code'],
				'severity'  => $zeilen[0]['severity'],
				'text'      => sprintf(
					/* translators: %d: number of further orders */
					_n(
						'%s weitere Bestellung hat denselben Datenfehler. Sie steht hier nicht einzeln, damit die Prüfliste lesbar bleibt; geben Sie den Monat frei, steht sie mit allen anderen auf dem Begleitblatt.',
						'%s weitere Bestellungen haben denselben Datenfehler. Sie stehen hier nicht einzeln, damit die Prüfliste lesbar bleibt; geben Sie den Monat frei, stehen sie mit allen anderen auf dem Begleitblatt.',
						$rest,
						'saldofest'
					),
					\Saldofest\Format::count( $rest )
				),
				'fix_url'   => self::FREIGABE_DATENFEHLER,
				'fix_label' => __( 'Monat ohne sie freigeben', 'saldofest' ),
			);
			return $gekappt;
		}
		$gekappt[] = array(
			'code'     => $zeilen[0]['code'],
			'severity' => $zeilen[0]['severity'],
			'text'     => sprintf(
				/* translators: 1: number of further orders, 2: how many are named individually */
				_n(
					'%1$s weitere Bestellung hat denselben Befund. Sie steht hier nicht einzeln, damit die Prüfliste lesbar bleibt — beheben Sie zuerst die %2$s genannten, danach zeigt die Liste die nächste.',
					'%1$s weitere Bestellungen haben denselben Befund. Sie stehen hier nicht einzeln, damit die Prüfliste lesbar bleibt — beheben Sie zuerst die %2$s genannten, danach zeigt die Liste die nächsten.',
					$rest,
					'saldofest'
				),
				\Saldofest\Format::count( $rest ),
				\Saldofest\Format::count( self::JE_BESTELLUNG_MAX )
			),
			'fix_url'  => null,
		);
		$weitere   = array_values( array_filter( array_slice( $vorgaenge, self::JE_BESTELLUNG_MAX ), 'is_array' ) );
		if ( count( $weitere ) === $rest ) {
			$gekappt[ self::JE_BESTELLUNG_MAX ]['weitere'] = $weitere;
		}
		return $gekappt;
	}

	/**
	 * Rot über Gelb — die einzige Reihenfolge, die der Händler lesen kann
	 * (Befund G3-03).
	 *
	 * BIS ZUM 21.09.2026 WAR DIE PRUEFLISTE NACH HERKUNFT SORTIERT, NICHT
	 * NACH DRINGLICHKEIT. Hier stand das nackte `array_merge` der drei
	 * Erheber, und das hiess auf dem Bildschirm:
	 *
	 *     R10 R4 R9 R5 R6 R1 R2 R3 R14 R16 R15   (rot)
	 *     G1 G2 G15 G16 G17 G3 G18 G4 G5 G12 G8 G9   (gelb)
	 *     R7 R18 R8   (ROT - unter zwoelf Hinweisen)
	 *     G13 G6 G10 G7   (gelb)
	 *
	 * Ueber dem Knopf stand damals „Der Export ist blockiert, bis die rot
	 * markierten Punkte behoben sind." (seit Befund G3-08 nennt der Satz
	 * statt der Farbe das Wort, das die Statusspalte druckt: „Blockiert").
	 * Ein Shop mit EU-Lieferungen und
	 * Kleinunternehmer-Haken behob also, was oben rot stand, und der Knopf
	 * blieb grau - weil R8 unter zwoelf Hinweisen begraben lag, die ihn gar
	 * nicht aufhalten. Auf dem Telefon (`sf-stapel`, jede Zeile ein Block)
	 * ist die Strecke dorthin noch laenger.
	 *
	 * ZWEI LISTEN STATT `usort`, MIT ABSICHT. Die Reihenfolge INNERHALB einer
	 * Farbe ist ueberall eine Entscheidung - R6 je Waehrung (C2-12), R1/R2 in
	 * der Reihenfolge der Bestellungen; die Nummern IN einem Satz stehen nach
	 * Bestellnummer (`nummern()` - bis LGP-0222-007 stand hier „G16 und G12
	 * nach Bestellnummer“, und beide nannten sie in der Folge der Abfrage). Ein
	 * Vergleich, der bei Gleichstand 0 liefert, haengt dann an der Stabilitaet
	 * der Sortierfunktion; zwei Listen haengen an nichts.
	 *
	 * Sie steht HIER und nicht im Reiter, damit jeder Aufrufer dieselbe
	 * Reihenfolge sieht: Vorschau, Exportlauf und das Begleitblatt, das die
	 * Kanzlei liest.
	 *
	 * @param array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}> $findings Erhobene Befunde.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}>
	 */
	public static function sortiert( array $findings ): array {
		$rot  = array();
		$gelb = array();
		foreach ( $findings as $finding ) {
			if ( 'red' === ( $finding['severity'] ?? '' ) ) {
				$rot[] = $finding;
				continue;
			}
			$gelb[] = $finding;
		}
		return array_merge( $rot, self::gelb_nach_tragweite( $gelb ) );
	}

	/**
	 * Gelb nach Tragweite (LGP-0222-009, [818]): in der Folge von `GELB_FOLGE`; Zeilen desselben Codes behalten ihre
	 * Reihenfolge. Ein Code, den die Liste nicht kennt, steht vor den Auskünften - `GelbNachTragweiteTest` verlangt,
	 * dass es keinen gibt.
	 *
	 * Bis hierher stand Gelb in der Folge, in der der Quelltext seine Regeln erhebt: G23 („Zu tun ist nichts“) zuerst,
	 * G15 (fehlender Umsatz) hinter Zeitzone, Platzhaltern und offenen Bestellungen - auf dem Telefon und auf dem
	 * Begleitblatt der Kanzlei. Der Grund, aus dem G3-03 Rot über Gelb stellt, gilt in Gelb genauso.
	 *
	 * @param array<int, array<string, mixed>> $gelb Die gelben Befunde.
	 * @return array<int, array<string, mixed>>
	 */
	private static function gelb_nach_tragweite( array $gelb ): array {
		$rang      = array_flip( self::GELB_FOLGE );
		$unbekannt = count( self::GELB_FOLGE ) - count( self::AUSKUNFT );
		$mit_rang  = array();
		foreach ( array_values( $gelb ) as $stelle => $finding ) {
			$mit_rang[] = array( $rang[ (string) ( $finding['code'] ?? '' ) ] ?? $unbekannt, $stelle, $finding );
		}
		usort(
			$mit_rang,
			static fn( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] )
		);
		return array_column( $mit_rang, 2 );
	}

	/**
	 * Ob ein Befund nur erklärt (LGP-0301-013, [818]).
	 *
	 * @param array<string, mixed> $finding Eine Zeile der Prüfliste.
	 */
	public static function ist_auskunft( array $finding ): bool {
		return 'red' !== ( $finding['severity'] ?? '' ) && in_array( (string) ( $finding['code'] ?? '' ), self::AUSKUNFT, true );
	}

	/**
	 * G11: Der Monat wurde schon exportiert und hat sich seitdem bewegt (Befund A1-03).
	 *
	 * @param array{run_number: int, changed: bool, before: array<string, int>, now?: array<string, int>, stornos?: array<int, array<string, mixed>>, rechnungen?: array<int, array<string, mixed>>} $drift  Wie der Monat von seinem letzten Export abweicht.
	 * @param int                                                                                                                                                                                    $anzahl Bestellungen des Monats jetzt.
	 * @return array{code: string, severity: string, text: string, fix_url: null}
	 */
	private static function drift_befund( array $drift, int $anzahl ): array {
		/*
		 * LGP-5151-021 ([818]): Die Drift vergleicht Bestellungen, Erstattungen und Summe; der Satz nannte immer nur die
		 * Bestellungen - nach einer nachtraeglichen Erstattung „(damals 5, jetzt 5)“ als Beleg einer Aenderung, die im
		 * Satz nicht vorkam. Genannt wird, was sich wirklich geaendert hat, und nur das (wie C2-03 bei R15).
		 */
		$vorher = (array) ( $drift['before'] ?? array() );
		$jetzt  = (array) ( $drift['now'] ?? array() ) + array( 'order_count' => $anzahl );
		$teile  = array();
		if ( (int) ( $vorher['order_count'] ?? 0 ) !== (int) $jetzt['order_count'] ) {
			$teile[] = sprintf(
				/* translators: 1: order count at export time, 2: order count now */
				__( 'Bestellungen: damals %1$s, jetzt %2$s', 'saldofest' ),
				\Saldofest\Format::count( (int) ( $vorher['order_count'] ?? 0 ) ),
				\Saldofest\Format::count( (int) $jetzt['order_count'] )
			);
		}
		if ( isset( $vorher['refund_count'], $jetzt['refund_count'] ) && (int) $vorher['refund_count'] !== (int) $jetzt['refund_count'] ) {
			$teile[] = sprintf(
				/* translators: 1: refund count at export time, 2: refund count now */
				__( 'Erstattungen: damals %1$s, jetzt %2$s', 'saldofest' ),
				\Saldofest\Format::count( (int) $vorher['refund_count'] ),
				\Saldofest\Format::count( (int) $jetzt['refund_count'] )
			);
		}
		if ( isset( $vorher['sum_total_cents'], $jetzt['sum_total_cents'] ) && (int) $vorher['sum_total_cents'] !== (int) $jetzt['sum_total_cents'] ) {
			$teile[] = sprintf(
				/* translators: 1: gross at export time, 2: gross now */
				__( 'Brutto: damals %1$s, jetzt %2$s', 'saldofest' ),
				Money::format_eur( (int) $vorher['sum_total_cents'] ),
				Money::format_eur( (int) $jetzt['sum_total_cents'] )
			);
		}

		/*
		 * LGP-7030-033 (Paket 3, [830]): Ein Storno nach dem Export aendert keine der drei Zahlen - seit [827] gilt der Monat
		 * trotzdem als geaendert (`ExportsRepo::drift_since_export()`, `stornos`), und G11 stand mit seinem allgemeinen
		 * Satz da, ohne zu sagen, was sich geaendert hat. Er nennt jetzt die aufgehobene Rechnung und ihre Stornorechnung.
		 *
		 * Paket 4 (LGP-0423-005, [833]): Geaendert ist der Monat nur noch, wenn eine ERSTATTUNG darin unter der Rechnung
		 * steht - ein neuer Lauf bucht sie unter der Stornorechnung, mit ihrem Bild. Der Verkauf behaelt seine Rechnung.
		 */
		$stornos = array_values( array_filter( (array) ( $drift['stornos'] ?? array() ), 'is_array' ) );
		if ( array() !== $stornos ) {
			$teile[] = self::storno_teil( $stornos );
		}
		// Paket 4 (LGP-0298-010): Rechnungen, die erst nach dem Lauf entstanden - der Stapel bucht ihre Bestellungen unter
		// der Bestellnummer, ohne Beleglink und Bild.
		$rechnungen = array_values( array_filter( (array) ( $drift['rechnungen'] ?? array() ), 'is_array' ) );
		if ( array() !== $rechnungen ) {
			$teile[] = self::rechnungen_teil( $rechnungen );
		}
		$text = array() === $teile
			? sprintf(
				/* translators: %d: run number */
				__( 'Dieser Monat wurde bereits als Lauf %d exportiert und hat sich seither geändert. Die Datei bei Ihrer Kanzlei ist nicht mehr aktuell — ein neuer Lauf ersetzt sie.', 'saldofest' ),
				(int) $drift['run_number']
			)
			: sprintf(
				/* translators: 1: run number, 2: what changed, e.g. "Erstattungen: damals 0, jetzt 1" */
				__( 'Dieser Monat wurde bereits als Lauf %1$d exportiert und hat sich seither geändert – %2$s. Die Datei bei Ihrer Kanzlei ist nicht mehr aktuell — ein neuer Lauf ersetzt sie.', 'saldofest' ),
				(int) $drift['run_number'],
				implode( '; ', $teile )
			);
		if ( array() !== $stornos ) {
			$text .= ' ' . __( 'In einem neuen Lauf steht die Erstattung unter der Stornorechnung, und ihr Bild liegt im Paket; der Verkauf behält seine Rechnung.', 'saldofest' );
		}
		if ( array() !== $rechnungen ) {
			$text .= ' ' . __( 'In einem neuen Lauf stehen diese Bestellungen unter ihrer Rechnungsnummer, mit Beleglink und Rechnungsbild.', 'saldofest' );
		}
		return array(
			'code'     => 'G11',
			'severity' => 'yellow',
			'text'     => $text,
			'fix_url'  => null,
		);
	}

	/**
	 * Der Teil von G11, der die nach dem Export ausgestellten Rechnungen nennt - hoechstens fuenf, der Rest als Zahl
	 * (Paket 4, LGP-0298-010).
	 *
	 * @param array<int, array<string, mixed>> $rechnungen Die Rechnungen aus `ExportsRepo::drift_since_export()`.
	 */
	private static function rechnungen_teil( array $rechnungen ): string {
		$paare = array();
		foreach ( array_slice( $rechnungen, 0, self::JE_BESTELLUNG_MAX ) as $rechnung ) {
			$paare[] = sprintf(
				/* translators: 1: invoice number, 2: order number */
				__( '%1$s (Bestellung %2$s)', 'saldofest' ),
				(string) ( $rechnung['rechnung'] ?? '' ),
				(string) ( $rechnung['bestellnummer'] ?? '' )
			);
		}
		$liste = \Saldofest\Format::enumerate( $paare );
		$rest  = count( $rechnungen ) - count( $paare );
		if ( $rest > 0 ) {
			$liste = sprintf(
				/* translators: 1: the first five invoices, 2: how many more there are */
				__( '%1$s und %2$s weitere', 'saldofest' ),
				implode( ', ', $paare ),
				\Saldofest\Format::count( $rest )
			);
		}
		return sprintf(
			/* translators: %s: invoice numbers with their order numbers */
			_n( 'Rechnung %s ist erst nach dem Export entstanden', 'Rechnungen %s sind erst nach dem Export entstanden', count( $rechnungen ), 'saldofest' ),
			$liste
		);
	}

	/**
	 * Der Teil von G11, der die nach dem Export stornierten Rechnungen nennt - jede mit ihrer Stornorechnung, hoechstens
	 * fuenf, der Rest als Zahl (Paket 3, [830]; LGP-7030-033).
	 *
	 * @param array<int, array<string, mixed>> $stornos Die Stornos aus `ExportsRepo::drift_since_export()`.
	 */
	private static function storno_teil( array $stornos ): string {
		$paare = array();
		foreach ( array_slice( $stornos, 0, self::JE_BESTELLUNG_MAX ) as $storno ) {
			$rechnung = (string) ( $storno['rechnung'] ?? '' );
			$paare[]  = '' === (string) ( $storno['storno'] ?? '' )
				? $rechnung
				: sprintf(
					/* translators: 1: invoice number, 2: number of the cancellation invoice */
					__( '%1$s (Stornorechnung %2$s)', 'saldofest' ),
					$rechnung,
					(string) $storno['storno']
				);
		}
		$liste = \Saldofest\Format::enumerate( $paare );
		$rest  = count( $stornos ) - count( $paare );
		if ( $rest > 0 ) {
			$liste = sprintf(
				/* translators: 1: the first five invoices, 2: how many more there are */
				__( '%1$s und %2$s weitere', 'saldofest' ),
				implode( ', ', $paare ),
				\Saldofest\Format::count( $rest )
			);
		}
		return sprintf(
			/* translators: %s: invoice numbers with their cancellation invoices */
			_n( 'Rechnung %s ist seither storniert', 'Rechnungen %s sind seither storniert', count( $stornos ), 'saldofest' ),
			$liste
		);
	}

	/**
	 * Eine Pruefliste, die ohne Drift gerechnet wurde, mit der Drift von jetzt (Paket 2, Bauplan 3.7).
	 *
	 * Ein fertiger Monatsstand traegt seine Pruefliste; ob der Monat seit dem letzten Export gewandert ist, haengt aber
	 * an der Exporttabelle und wird beim Lesen gefragt. G11 steht dann genau dort, wo `run()` ihn einsetzt: Vor ihm
	 * erhebt `run()` nur rote Befunde, und `sortiert()` stellt Rot vor Gelb - G11 ist der erste gelbe.
	 * `DriftBeimLesenTest` haelt das ueber erzeugte Monate gegen `run()` mit Drift.
	 *
	 * @param array<int, array<string, mixed>>                                                                                                                                                            $findings Pruefliste aus `run()` ohne Drift.
	 * @param array{run_number: int, changed: bool, before: array<string, int>, now?: array<string, int>, stornos?: array<int, array<string, mixed>>, rechnungen?: array<int, array<string, mixed>>}|null $drift    Die Drift jetzt.
	 * @param int                                                                                                                                                                                         $anzahl   Bestellungen, die der Stapel jetzt buchen wuerde (nach einer Freigabe, wie der abgelegte Abdruck; LGP-5151-004).
	 * @return array<int, array<string, mixed>>
	 */
	public static function mit_drift( array $findings, ?array $drift, int $anzahl ): array {
		if ( null === $drift || true !== ( $drift['changed'] ?? false ) ) {
			return $findings;
		}
		$rot  = array();
		$gelb = array();
		foreach ( $findings as $finding ) {
			if ( 'red' === ( $finding['severity'] ?? '' ) ) {
				$rot[] = $finding;
				continue;
			}
			$gelb[] = $finding;
		}
		return array_merge( $rot, self::gelb_nach_tragweite( array_merge( array( self::drift_befund( $drift, $anzahl ) ), $gelb ) ) );
	}

	/**
	 * Der Satz einer Prüflistenzeile — ohne sein Ziel-Ende (Befund A03b-09).
	 *
	 * Der Katalog sagt die Form, und er sagt sie seit jeher: „`text` ist der
	 * Satz OHNE den Zielhinweis. Das Plugin rendert das Ziel als
	 * Beheben-Link in einer eigenen Spalte, der Dienst nennt es am
	 * Satzende." Jede Regel des Plugins hielt sich daran — ausser R1 und
	 * R2, deren Sätze aus `PipelineMessages` kommen und das Ziel im Text
	 * tragen. Auf dem Bildschirm stand es damit zweimal: einmal als
	 * „→ Einstellungen · Erlöskonten" mitten im Satz und einmal als Knopf
	 * daneben.
	 *
	 * Dieselbe Normalisierung, die das Begleitblatt seit A03b-01 benutzt —
	 * eine Regel, zwei Orte.
	 *
	 * @param PipelineException $e Die Ausnahme, die die Zeile erzeugt.
	 */
	private static function finding_text( PipelineException $e ): string {
		return \Saldofest\Extf\Cp1252::without_destination( PipelineMessages::text( $e ) );
	}

	/**
	 * Das Verrechnungskonto eines Anbieters, wie G17 es nennt: das Konto einer erkannten Zahlart dieses Anbieters, sonst der
	 * Vorschlag des Assistenten (Paket 5, LGP-2391-003, [838] 7).
	 *
	 * Paket 5 (LGP-7050-017): das KLEINSTE, wie G9 und der Dienst ([838] 27) - bis hierher das der ersten Zeile, und bei
	 * mehreren Konten nannte G17 eines, auf das weder Gebuehren noch Auszahlungen buchen.
	 *
	 * @param array<string, mixed> $settings Die Einstellungen.
	 * @param string               $provider paypal, stripe oder klarna.
	 */
	public static function verrechnungskonto( array $settings, string $provider ): string {
		$konten = array();
		foreach ( (array) ( $settings['payment_accounts'] ?? array() ) as $row ) {
			if ( PaymentGateways::kind( (string) $row['gateway_id'] ) === $provider && null !== ( $row['account'] ?? null ) ) {
				$konten[] = (int) $row['account'];
			}
		}
		if ( array() !== $konten ) {
			return (string) min( $konten );
		}
		$vorschlag = \Saldofest\Prefill::defaults_for_skr( (string) ( $settings['skr'] ?? 'skr03' ), (int) ( $settings['account_length'] ?? 4 ) );
		return (string) ( $vorschlag[ $provider ] ?? '' );
	}

	/**
	 * Die gelben Regeln: G1, G2, G3, G4, G5, G8, G9, G12, G15, G16, G17, G18,
	 * G19, G20, G21, G22, G23, G24, G25, G26, G27, G28, G29, G31, G32, G33, G34,
	 * G35, G36, G37, G38, G39, G40, G42, G43, G44, G47, G48 und G49 (Blaupause 6.3, woertliche Texte).
	 *
	 * BEFUND P-8-046 (R-159), zweite Fundstelle: Hier stand „G1-G5, G8, G9,
	 * G12“ - acht von fünfzehn, und die Spanne „G1-G5“ verbarg zusätzlich, dass
	 * vier weitere gelbe Regeln gar nicht hierher gehören (sie stehen im
	 * Rechnungsmodul). Gefunden hat es nicht ein Leser, sondern die Regel, die
	 * für `invoice_findings()` gebaut wurde: `PrueflisteDocblockTest` zählt
	 * jeden Kopf nach, der aufzählt. Eine Spanne steht hier deshalb nicht mehr.
	 *
	 * @param string                    $period   YYYY-MM.
	 * @param array<string, mixed>      $settings Settings JSON.
	 * @param iterable                  $orders   Order snapshots.
	 * @param iterable                  $refunds  Refund snapshots.
	 * @param iterable                  $unbooked_parent_refunds Refunds whose order is not booked (G12).
	 * @param array<string, true>       $mismatched Order numbers R15 already names (Befund C2-09).
	 * @param array<string, mixed>|null $month_facts Die drei Monatsabfragen, schon gerechnet (siehe `run()`).
	 * @param iterable                  $context_orders Die Eltern der Erstattungen aus frueheren Monaten (G36, [823]).
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 * @phpstan-param iterable<int, array<string, mixed>> $refunds
	 * @phpstan-param iterable<int, array<string, mixed>> $unbooked_parent_refunds
	 * @phpstan-param iterable<int, array<string, mixed>> $context_orders
	 */
	private static function yellow_findings( string $period, array $settings, iterable $orders, iterable $refunds, iterable $unbooked_parent_refunds = array(), array $mismatched = array(), ?array $month_facts = null, iterable $context_orders = array() ): array {
		$findings = array();
		// LGP-0222-021: Beheben traegt den Monat - nach dem Speichern fuehrt ein Link zu genau dieser Pruefliste zurueck.
		$settings_url = 'admin.php?page=' . Plugin::PAGE_SLUG . '&tab=einstellungen&sf_zurueck=' . rawurlencode( $period );

		/*
		 * G23 - DIE UHR DES SHOPS IST NICHT DIE UHR DER BUCHHALTUNG
		 * (Befund P-7-017).
		 *
		 * `OrderSnapshots::month_bounds_utc()` schneidet den Monat nach
		 * **Europe/Berlin** - richtig, der Stapel geht in eine deutsche
		 * Buchfuehrung. Die Bestelluebersicht von WooCommerce zeigt
		 * dieselben Bestellungen in der Zeitzone der WEBSITE.
		 *
		 * Stehen die beiden auseinander, faellt eine Bestellung kurz vor
		 * Mitternacht am Monatsersten oder -letzten in verschiedene Monate,
		 * je nachdem, wo man hinsieht. Das Plugin las `wp_timezone()` bis
		 * zum 22.09.2026 an KEINER Stelle - und WordPress steht ab Werk auf
		 * UTC. Der Haendler, der die Einstellung nie angefasst hat, ist
		 * also nicht der Sonderfall, sondern der Normalfall; er sah eine
		 * Bestellung vom Ersten im Vormonat und bekam nirgends ein Wort.
		 *
		 * GELB, und mit Absicht ohne Beheben-Link: Es ist NICHTS zu
		 * beheben. Die Zahlen stimmen, die Buchung ist richtig, und die
		 * Zeitzone der Website umzustellen waere ein Eingriff in den
		 * ganzen Shop fuer eine Erklaerung. Diese Zeile erklaert.
		 */
		// Paket 3 ([818], LGP-0222-022): aus den Bestellungen dieses Monats, nicht aus dem Namen der Zeitzone.
		$findings = array_merge( $findings, self::timezone_finding( $orders, $period, wp_timezone()->getName() ) );
		// Und aus denen, die die Uebersicht in diesem Monat zeigt, die nach
		// deutscher Zeit aber in einem anderen liegen - sonst bekam ein Monat ohne eigene Buchungen nie eine Erklaerung.
		$findings = array_merge(
			$findings,
			self::zeitzone_nachbarn_finding(
				(array) self::fakt( $month_facts, 'zeitzone_nachbarn', static fn(): array => Shopfakten::zeitzone_nachbarn( $period, wp_timezone()->getName() ) ),
				wp_timezone()->getName()
			)
		);

		// G1 - placeholder consultant/client numbers.
		//
		// Befund A03b-06: Hier stand `null === …`, waehrend das Begleitblatt
		// nach den WERTEN fragte. Eine Frage, eine Regel - und die steht
		// dort, wo die Platzhalter definiert sind.
		$g1 = self::platzhalter_befund( $settings, $settings_url );
		if ( null !== $g1 ) {
			$findings[] = $g1;
		}

		// G2 - unpaid/open orders in the month.
		// Paket 2: Die drei Monatsabfragen (G2, G15, G16) laden selbst Bestellungen -
		// G16 sogar jede buchbare noch einmal. Ein Monatsstand in Seiten sammelt sie
		// unterwegs und reicht sie herein; sonst wird hier gefragt, wie bisher.
		$open = null !== $month_facts ? (int) $month_facts['open_count'] : \Saldofest\Export\OrderSnapshots::open_count( $period );
		if ( $open > 0 ) {
			$findings[] = array(
				'code'      => 'G2',
				'severity'  => 'yellow',
				'text'      => sprintf(
					/* translators: %d: number of open orders */
					_n(
						'%s Bestellung ist unbezahlt oder offen und daher nicht enthalten. Gebucht werden nur bezahlte Bestellungen — in WooCommerce die Status „In Bearbeitung“, „Abgeschlossen“ und „Erstattet“. Wird sie später bezahlt, bucht sie im Monat der Zahlung.',
						'%s Bestellungen sind unbezahlt oder offen und daher nicht enthalten. Gebucht werden nur bezahlte Bestellungen — in WooCommerce die Status „In Bearbeitung“, „Abgeschlossen“ und „Erstattet“. Wird eine davon später bezahlt, bucht sie im Monat der Zahlung.',
						$open,
						'saldofest'
					),
					\Saldofest\Format::count( $open )
				),

				/*
				 * The sentence asks for a look in WooCommerce, so it leads to
				 * the order list of the month it counted (by creation date,
				 * like the count). The word is "ansehen", not "Beheben": G2
				 * asks for a look, not a correction.
				 */
				'fix_url'   => \Saldofest\Admin\OrderLinks::list_path( $period ),
				'fix_label' => __( 'Bestellungen ansehen', 'saldofest' ),
			);
		}

		// G15 - transmitted, but neither booked nor named (Befund R3-03).
		// The counterpart of G2: an order in a shop's own status after
		// payment ("shipped", "abgeholt") used to fall out of both books
		// with nothing said about it on either side.
		$unnamed = null !== $month_facts ? $month_facts['unnamed'] : \Saldofest\Export\OrderSnapshots::unnamed_status_counts( $period );
		// [806]: Unbezahlte Bestellungen in einem Status, den kein aktives Plugin mehr anmeldet, gehoeren dazu; bezahlte haelt R25 an.
		$verwaist_offen = (int) ( $unnamed['verwaist']['count'] ?? 0 ) - (int) ( $unnamed['verwaist']['bezahlt'] ?? 0 );
		if ( $verwaist_offen > 0 ) {
			$unnamed['count']    += $verwaist_offen;
			$unnamed['sum_cents'] = (int) $unnamed['sum_cents'] + (int) ( $unnamed['verwaist']['sum_cents'] ?? 0 ) - (int) ( $unnamed['verwaist']['bezahlt_cents'] ?? 0 );
			$unnamed['labels'][ __( 'Status ohne aktives Plugin', 'saldofest' ) ] = $verwaist_offen;
		}
		if ( $unnamed['count'] > 0 ) {
			$labels = array();
			foreach ( $unnamed['labels'] as $label => $number ) {
				$labels[] = sprintf( '%1$s (%2$s)', $label, \Saldofest\Format::count( (int) $number ) );
			}
			if ( 1 === $unnamed['count'] ) {
				/* translators: 1: number of orders (always 1 here), 2: sum, 3: status names with counts */
				$g15_format = __( 'Eine Bestellung über %2$s steht in einem shop-eigenen Status ohne vermerkte Zahlung (%3$s). Der Buchungsstapel nimmt Bestellungen in solchen Status auf, sobald WooCommerce eine Zahlung vermerkt hat; dieser fehlt sie, deshalb fehlt ihr Umsatz im Buchungsstapel. Ist sie bezahlt, setzen Sie sie in WooCommerce auf „Abgeschlossen“ — beim nächsten Export wird sie gebucht; sonst besprechen Sie diesen Fall mit Ihrer Kanzlei.', 'saldofest' );
			} else {
				/* translators: 1: number of orders, 2: sum, 3: status names with counts */
				$g15_format = __( '%1$s Bestellungen über %2$s stehen in einem shop-eigenen Status ohne vermerkte Zahlung (%3$s). Der Buchungsstapel nimmt Bestellungen in solchen Status auf, sobald WooCommerce eine Zahlung vermerkt hat; diesen fehlt sie, deshalb fehlt ihr Umsatz im Buchungsstapel. Ist eine davon bezahlt, setzen Sie sie in WooCommerce auf „Abgeschlossen“ — beim nächsten Export wird sie gebucht; sonst besprechen Sie diese Fälle mit Ihrer Kanzlei.', 'saldofest' );
			}
			$findings[] = array(
				'code'      => 'G15',
				'severity'  => 'yellow',
				'text'      => sprintf(
					$g15_format,
					\Saldofest\Format::count( (int) $unnamed['count'] ),
					Money::format_eur( $unnamed['sum_cents'] ),
					implode( ', ', $labels )
				),
				// The sentence asks to set paid orders to "Abgeschlossen" in
				// WooCommerce; the link leads to the list of that month.
				'fix_url'   => \Saldofest\Admin\OrderLinks::list_path( $period ),
				'fix_label' => __( 'Bestellungen ansehen', 'saldofest' ),
			);
		}

		// G27 - eingegangene Anzahlungen, die nicht buchen (Paket 3, [797] 5, [816]).
		$g27 = self::anzahlung_finding( (array) ( $unnamed['anzahlung'] ?? array() ) );
		if ( null !== $g27 ) {
			$findings[] = $g27;
		}

		// G16 - orders and refunds without a date of their own (C3-3/C2-22).
		// The substitute is deterministic since 08.09.2026, which is what
		// makes the two sides agree - but a substitute is still a substitute,
		// and only the shop can see which rows carry one.
		$undated         = null !== $month_facts ? $month_facts['undated'] : \Saldofest\Export\OrderSnapshots::undated( $period );
		$undated_numbers = self::nummern( array_merge( $undated['orders'], $undated['refunds'] ) );
		$undated_count   = count( $undated['orders'] ) + count( $undated['refunds'] );
		if ( $undated_count > 0 ) {
			$findings[] = array(
				'code'      => 'G16',
				'severity'  => 'yellow',
				'text'      => sprintf(
					/* translators: 1: number of orders and refunds, 2: order numbers */
					_n(
						'%1$s Vorgang in diesem Monat trägt kein eigenes Datum (%2$s). Eine Erstattung ohne Datum steht im Buchungsstapel des Monats ihrer Bestellung, eine Bestellung ohne Anlagedatum zum Tag ihrer Zahlung — damit jeder Lauf dasselbe Ergebnis hat. Prüfen Sie diesen Vorgang in WooCommerce, wenn Ihnen die Zuordnung wichtig ist.',
						'%1$s Vorgänge in diesem Monat tragen kein eigenes Datum (%2$s). Eine Erstattung ohne Datum steht im Buchungsstapel des Monats ihrer Bestellung, eine Bestellung ohne Anlagedatum zum Tag ihrer Zahlung — damit jeder Lauf dasselbe Ergebnis hat. Prüfen Sie diese Vorgänge in WooCommerce, wenn Ihnen die Zuordnung wichtig ist.',
						$undated_count,
						'saldofest'
					),
					\Saldofest\Format::count( $undated_count ),
					$undated_numbers
				),

				/*
				 * The sentence names up to five order numbers. It leads to the
				 * list, not to one order: `undated()` collects order NUMBERS
				 * (what the merchant reads), not ids, and a number is not
				 * unique in WooCommerce. With exactly one order the list
				 * searches for its number. Never filtered by month: these
				 * orders lack the very date the month filter reads.
				 */
				'fix_url'   => \Saldofest\Admin\OrderLinks::list_path( null, 1 === count( $undated['orders'] ) && array() === $undated['refunds'] ? (string) reset( $undated['orders'] ) : '' ),
				'fix_label' => __( 'Bestellungen ansehen', 'saldofest' ),
			);
		}

		/*
		 * G17 - a payment method that carries a provider's traces without
		 * being recognised as that provider (Befund C9a-9).
		 *
		 * The classifier reads the NAME of a gateway. A renamed PayPal route
		 * - a white label, a translation, a marketplace plugin - falls to
		 * 'transit' and drops out of G9, which only compares PSP gateways
		 * with each other: the shop was not checked for completeness at all.
		 * Its orders carry the provider's own metadata all the same.
		 */
		$evidence = array();
		foreach ( $orders as $order ) {
			$gateway = (string) $order['payment_method'];
			// Paket 5 ([838] 14): Kustom Checkout schreibt weiter die Kennungen von Klarna - rechnet aber selbst ab.
			if ( PaymentGateways::is_psp( PaymentGateways::kind( $gateway ) ) || null !== PaymentGateways::fremder_abrechner( $gateway ) ) {
				continue;
			}
			$from_meta = PaymentGateways::kind_from_meta( (array) ( $order['psp_refs'] ?? array() ) );
			if ( null === $from_meta ) {
				continue;
			}
			$key              = $gateway . '|' . $from_meta;
			$evidence[ $key ] = $evidence[ $key ] ?? array(
				'gateway'  => $gateway,
				// Paket 5 (LGP-0205-014): Unter Einstellungen · Zahlarten steht die Zahlart unter ihrem Namen.
				'titel'    => (string) ( $order['payment_method_title'] ?? '' ),
				'provider' => $from_meta,
				'count'    => 0,
			);
			++$evidence[ $key ]['count'];
		}
		// LGP-0222-011 ([818]): Ohne Verbindung zum Dienst gibt es weder Gebuehren- und Auszahlungszeilen noch einen
		// Abgleich - die Saetze von G9 und G17 sagten trotzdem, was dort geschieht, auch auf dem Blatt des lokalen Stapels.
		$verbunden = \Saldofest\Sync\Connection::connected();

		/*
		 * Paket 5 (LGP-2391-003, [838] 7): Seit [838] 7 zaehlt der Abgleich eine Zahlart zum Anbieter, wenn er ihre Zahlungen
		 * meldet - ihr Konto entscheidet dann, ob Erloes und Auszahlung auf demselben Verrechnungskonto stehen. Der Satz nennt
		 * es: das Konto einer erkannten Zahlart desselben Anbieters, sonst den Vorschlag des Assistenten.
		 */
		$psp_konto = static fn( string $provider ): string => self::verrechnungskonto( $settings, $provider );
		foreach ( $evidence as $entry ) {
			// Paket 5 (LGP-0205-014): „Die Zahlart „Mein PayPal“ (mein_paypal_weg)“ - der Name, den der Händler kennt, und
			// die Kennung, die Saldofest braucht.
			$zahlart = ( '' !== $entry['titel'] && $entry['titel'] !== $entry['gateway'] )
				/* translators: 1: payment method title, 2: gateway id */
				? sprintf( __( '„%1$s“ (%2$s)', 'saldofest' ), $entry['titel'], $entry['gateway'] )
				: $entry['gateway'];

			/*
			 * Paket 3 (LGP-6011-034): Hier stand „Ordnen Sie die Zahlart unter
			 * Einstellungen · Zahlarten dem richtigen Konto zu“, mit einem
			 * Beheben-Link dorthin. Die Erkennung liest aber allein die Kennung
			 * der Zahlart (`PaymentGateways::kind()`); ein Konto ändert sie
			 * nicht. Nach dem Handgriff kam G17 im nächsten Monat wieder, und
			 * die Differenzen blieben. Der Satz sagt jetzt, was hilft - die
			 * Kennung in die Erkennung aufnehmen, und das kann nur Saldofest -,
			 * und der Link fällt, weil es keinen Ort im Plugin dafür gibt.
			 */
			$findings[] = array(
				'code'     => 'G17',
				'severity' => 'yellow',
				'text'     => $verbunden
					? sprintf(
						/* translators: 1: payment method (title and gateway id), 2: number of orders, 3: provider name, 4: clearing account of the provider, 5: gateway id */
						_n(
							'Die Zahlart %1$s trägt %2$s Bestellung mit Kennungen von %3$s, wird aber nicht als %3$s erkannt. Meldet %3$s ihre Zahlung, zählt der Abgleich die Zahlart zu %3$s, und ihr Umsatz gehört auf das Verrechnungskonto von %3$s: Legen Sie %1$s unter Einstellungen · Zahlarten auf Konto %4$s. Nennen Sie uns außerdem die Kennung %5$s (support@saldofest.de) – wir nehmen sie in die Erkennung auf.',
							'Die Zahlart %1$s trägt %2$s Bestellungen mit Kennungen von %3$s, wird aber nicht als %3$s erkannt. Meldet %3$s ihre Zahlungen, zählt der Abgleich die Zahlart zu %3$s, und ihre Umsätze gehören auf das Verrechnungskonto von %3$s: Legen Sie %1$s unter Einstellungen · Zahlarten auf Konto %4$s. Nennen Sie uns außerdem die Kennung %5$s (support@saldofest.de) – wir nehmen sie in die Erkennung auf.',
							$entry['count'],
							'saldofest'
						),
						$zahlart,
						\Saldofest\Format::count( $entry['count'] ),
						PaymentGateways::label( $entry['provider'] ),
						$psp_konto( $entry['provider'] ),
						$entry['gateway']
					)
					: sprintf(
						/* translators: 1: payment method (title and gateway id), 2: number of orders, 3: provider name, 4: gateway id */
						_n(
							'Die Zahlart %1$s trägt %2$s Bestellung mit Kennungen von %3$s, wird aber nicht als %3$s erkannt. Für diesen Buchungsstapel ändert das nichts; im Abgleich der Saldofest-App ließen sich Gebühren und Auszahlungen von %3$s dieser Bestellung aber nicht zuordnen. Erkannt wird ein Zahlungsdienstleister allein an der Kennung der Zahlart; keine Einstellung ändert das. Nennen Sie uns die Kennung %4$s (support@saldofest.de) — wir nehmen sie in die Erkennung auf.',
							'Die Zahlart %1$s trägt %2$s Bestellungen mit Kennungen von %3$s, wird aber nicht als %3$s erkannt. Für diesen Buchungsstapel ändert das nichts; im Abgleich der Saldofest-App ließen sich Gebühren und Auszahlungen von %3$s diesen Bestellungen aber nicht zuordnen. Erkannt wird ein Zahlungsdienstleister allein an der Kennung der Zahlart; keine Einstellung ändert das. Nennen Sie uns die Kennung %4$s (support@saldofest.de) — wir nehmen sie in die Erkennung auf.',
							$entry['count'],
							'saldofest'
						),
						$zahlart,
						\Saldofest\Format::count( $entry['count'] ),
						PaymentGateways::label( $entry['provider'] ),
						$entry['gateway']
					),
				// Paket 5 ([838] 7): Verbunden fuehrt der Handgriff wieder in die Einstellungen - er hilft jetzt.
				'fix_url'  => $verbunden ? $settings_url : null,
			);
		}

		/*
		 * G3 - Bestellungen ohne Steuer ins EU-Ausland, die keine innergemeinschaftliche Lieferung sind.
		 *
		 * Paket 3 ([805]). LGP-5151-001: G3 zaehlte auch jede richtig gekennzeichnete innergemeinschaftliche Lieferung an
		 * ein Unternehmen, riet zur OSS-Pruefung und verwies auf OSS-Hinweise des Begleitblatts, die fuer eine
		 * steuerfreie Bestellung nie gedruckt werden. LGP-0301-008: Und beim Kleinunternehmer schob G22 eine
		 * Richtigstellung nach, statt G3 gar nicht erst zu erheben. Jetzt zaehlt G3, was die Pipeline als inlaendischen
		 * Nullsatz bucht: ohne Steuer, ohne Kennzeichen, ohne USt-IdNr. (die nennt R18), nicht beim Kleinunternehmer (G22).
		 */
		$issuer = (array) ( \Saldofest\Invoice\InvoiceSettings::all()['issuer'] ?? array() );
		$g3     = 0;
		$g22    = 0;
		foreach ( $orders as $order ) {
			$country = EuCountries::destination( $order );
			if ( 0 !== (int) $order['total_tax_cents'] || ! EuCountries::is_eu_foreign( $country ) || true === ( $order['is_vat_exempt'] ?? false ) ) {
				continue;
			}
			if ( self::kleinunternehmer_am( \Saldofest\Extf\Buchungstag::aus( $order ), $issuer ) ) {
				++$g22;
				continue;
			}
			if ( null === ( $order['buyer_vat_id'] ?? null ) ) {
				++$g3;
			}
		}
		if ( $g3 > 0 ) {
			$findings[] = array(
				'code'     => 'G3',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: the delivery threshold of § 3c UStG, e.g. "10.000 €" */
					_n(
						'%1$s Bestellung geht ohne Umsatzsteuer ins EU-Ausland, ist aber nicht als steuerfreie innergemeinschaftliche Lieferung gekennzeichnet. Der Buchungsstapel führt sie als inländischen Umsatz mit 0 %%. An Privatkunden ist eine Lieferung ins EU-Ausland aber steuerpflichtig — bis zur Umsatzschwelle von %2$s mit deutscher Steuer, darüber mit der des Bestimmungslands (OSS). Prüfen Sie mit Ihrer Kanzlei die Steuereinstellungen Ihres Shops für das EU-Ausland.',
						'%1$s Bestellungen gehen ohne Umsatzsteuer ins EU-Ausland, sind aber nicht als steuerfreie innergemeinschaftliche Lieferung gekennzeichnet. Der Buchungsstapel führt sie als inländischen Umsatz mit 0 %%. An Privatkunden ist eine Lieferung ins EU-Ausland aber steuerpflichtig — bis zur Umsatzschwelle von %2$s mit deutscher Steuer, darüber mit der des Bestimmungslands (OSS). Prüfen Sie mit Ihrer Kanzlei die Steuereinstellungen Ihres Shops für das EU-Ausland.',
						$g3,
						'saldofest'
					),
					\Saldofest\Format::count( $g3 ),
					Money::format_eur_ganz( self::FERNVERKAUF_SCHWELLE_CENTS )
				),
				'fix_url'  => null,
			);
		}

		/*
		 * G22 - der Kleinunternehmer mit Bestellungen ins EU-Ausland.
		 *
		 * An Unternehmen ist die Lieferung ohne Steuer richtig: Eine innergemeinschaftliche Lieferung bewirkt der
		 * Kleinunternehmer nicht (§ 19 Abs. 1 Satz 2 UStG), die Lieferung ist im Inland steuerbar und befreit. An
		 * Privatkunden nur, solange der Ort des Fernverkaufs im Inland liegt: bis zur EU-weiten Umsatzschwelle von
		 * 10.000 € (§ 3c Abs. 4 Satz 1 UStG) und ohne Verzicht auf sie (Satz 2; ab 2027 gilt schon die Registrierung zum
		 * OSS-Verfahren als Verzicht). Sonst liegt der Ort im Bestimmungsland, und § 19 UStG befreit nur Umsaetze im Inland
		 * (§ 19 Abs. 1 Satz 1 mit § 1 Abs. 1 Nr. 1 UStG). G18 sagt Schwelle und Verzicht mit denselben Worten.
		 */
		if ( $g22 > 0 ) {
			$findings[] = array(
				'code'     => 'G22',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: the delivery threshold of § 3c UStG, e.g. "10.000 €" */
					_n(
						'Sie nutzen die Kleinunternehmerregelung nach § 19 UStG, und %1$s Bestellung geht ohne Umsatzsteuer ins EU-Ausland. An Unternehmen ist das richtig. An Privatkunden ist es richtig, solange Ihre Lieferungen in andere EU-Länder samt elektronischer Dienstleistungen im Vorjahr und im laufenden Jahr jeweils %2$s nicht überschreiten (§ 3c Abs. 4 UStG) und Sie nicht auf diese Schwelle verzichtet haben — ab 2027 gilt schon die Registrierung zum OSS-Verfahren als Verzicht. Sonst sind sie im Bestimmungsland steuerpflichtig: Die Kleinunternehmerregelung gilt nur für Umsätze im Inland, außer Sie nehmen am besonderen Meldeverfahren für Kleinunternehmer teil (§ 19a UStG). Prüfen Sie das mit Ihrer Kanzlei.',
						'Sie nutzen die Kleinunternehmerregelung nach § 19 UStG, und %1$s Bestellungen gehen ohne Umsatzsteuer ins EU-Ausland. An Unternehmen ist das richtig. An Privatkunden ist es richtig, solange Ihre Lieferungen in andere EU-Länder samt elektronischer Dienstleistungen im Vorjahr und im laufenden Jahr jeweils %2$s nicht überschreiten (§ 3c Abs. 4 UStG) und Sie nicht auf diese Schwelle verzichtet haben — ab 2027 gilt schon die Registrierung zum OSS-Verfahren als Verzicht. Sonst sind sie im Bestimmungsland steuerpflichtig: Die Kleinunternehmerregelung gilt nur für Umsätze im Inland, außer Sie nehmen am besonderen Meldeverfahren für Kleinunternehmer teil (§ 19a UStG). Prüfen Sie das mit Ihrer Kanzlei.',
						$g22,
						'saldofest'
					),
					\Saldofest\Format::count( $g22 ),
					Money::format_eur_ganz( self::FERNVERKAUF_SCHWELLE_CENTS )
				),
				'fix_url'  => null,
			);
		}

		/*
		 * G18, G19, G20, G21 und G26 - wie eine Bestellung mit Steuer ausserhalb Deutschlands gebucht wird.
		 *
		 * G18 (Befund C1-2): eine eingetragene Erloeszeile gewinnt in `LinePipeline::revenue_account()` vor dem OSS -
		 * unter der Umsatzschwelle (§ 3c Abs. 4 UStG) richtig, darueber nicht; die Entscheidung trifft der Haendler.
		 * G19, G20, G21 (Befunde D-2-014, D-2-016, D-2-017; P-6-005): drei Fragen, die nur die Kanzlei beantworten kann.
		 *
		 * Paket 3 ([805]): Gefragt wird die Kontenwahl selbst, nicht eine eigene Liste daneben. Bis hierher zaehlte G18
		 * jede Zeile, deren Satz eine eingetragene Zeile hat - auch eine OSS-Zeile, seit ein Satz ein Land traegt
		 * (LGP-0205-001); G19 nannte auslaendische OSS-Steuer „deutsche Umsatzsteuer“ (LGP-5152-017); G21 nannte
		 * britische VAT so (LGP-0301-002). Und G18 und G19 widersprachen sich fuer dieselbe Bestellung - „unterhalb der
		 * Lieferschwelle richtig“ neben „das Argument der Lieferschwelle gilt nicht“ (LGP-0301-008): Eine Bestellung mit
		 * USt-IdNr. nennt jetzt nur G19. Den Begriff „Lieferschwelle“ kennt das Gesetz seit dem 01.07.2021 nicht mehr
		 * (LGP-6007-024), und ab 2027 gilt schon die Registrierung zum OSS-Verfahren als Verzicht auf die Schwelle (Art.
		 * 59c Abs. 3 UAbs. 2 MwStSystRL in der Fassung der RL (EU) 2025/516, LGP-4110-001).
		 *
		 * G26 (LGP-0286-002, [797] 6): eine Firma im EU-Ausland ohne USt-IdNr., wie an Privatkunden im OSS gebucht. Fuer
		 * Warenlieferungen gibt es keine Vermutung „ohne Nummer = Privatperson“ (Empfehlung LGP-0286-002, U4110: Art. 18
		 * Abs. 2 MwStVO gilt fuer Dienstleistungen) - ob der Kaeufer regulaerer Unternehmer ist, weiss nur er. Leistungen
		 * zaehlen deshalb nicht mit.
		 */
		$kontenwahl = new LinePipeline();
		$g18        = 0;
		$g18_saetze = array();
		// LGP-0416-012 ([818]): Bestellnummer => Kennung - der Satz nennt sie, und eine einzelne bekommt ihren Weg.
		$g19     = array();
		$g19_oss = array();
		$g20     = array();
		$g21     = array();
		$g26     = array();
		// G49: ein OSS-Satz, den das Lieferland nach der Liste der EU-Kommission nicht kennt.
		$eu_saetze        = (array) self::fakt( $month_facts, 'eu_saetze', static fn(): array => EuSaetze::liste() );
		$g49              = array();
		$g49_bestellungen = array();
		foreach ( $orders as $order ) {
			$land       = EuCountries::destination( $order );
			$eu         = EuCountries::is_eu_foreign( $land );
			$mit_nummer = null !== ( $order['buyer_vat_id'] ?? null );
			$mit_steuer = false;
			$inland     = array();
			$oss        = false;
			foreach ( (array) $order['tax_lines'] as $line ) {
				$rate = (float) $line['rate_percent'];
				if ( $rate <= 0.0 || 0 === (int) ( $line['tax_total_cents'] ?? 0 ) ) {
					continue;
				}
				$mit_steuer = true;
				try {
					$konto = $kontenwahl->revenue_account( $settings, $order, $rate, (string) ( $line['rate_country'] ?? '' ) );
				} catch ( PipelineException $luecke ) {
					continue; // R1 nennt sie.
				}
				if ( $konto['oss'] ) {
					$oss = true;
					if ( false === EuSaetze::kennt( $land, $rate, $eu_saetze ) ) {
						$g49[ $order['order_number'] . '|' . sprintf( '%.4f', $rate ) ] = sprintf(
							/* translators: 1: order number, 2: country code, 3: tax rate, e.g. "2,00" */
							__( '%1$s (%2$s, %3$s %%)', 'saldofest' ),
							(string) $order['order_number'],
							$land,
							CompanionSheet::format_rate( $rate )
						);
						$g49_bestellungen[ (string) $order['order_number'] ] = (int) $order['woo_order_id'];
					}
				} elseif ( ! isset( $konto['fremdsteuer'] ) ) {
					$inland[ sprintf( '%.4f', $rate ) ] = $rate;
				}
			}
			if ( ! $mit_steuer ) {
				continue;
			}
			// G18: EU-Ausland, deutsche Steuer auf dem Inlandskonto - und kein Unternehmer mit Nummer (das ist G19).
			if ( $eu && array() !== $inland && ! $mit_nummer ) {
				++$g18;
				$g18_saetze += $inland;
			}
			// G19: EU-Ausland, Steuer, und der Kaeufer ist Unternehmer - deutsche Steuer oder die des Bestimmungslands.
			$nummer = (string) $order['order_number'];
			$id     = (int) $order['woo_order_id'];
			if ( $eu && $mit_nummer && array() !== $inland ) {
				$g19[ $nummer ] = $id;
			} elseif ( $eu && $mit_nummer && $oss ) {
				$g19_oss[ $nummer ] = $id;
			}
			// G20: als steuerbefreit gekennzeichnet - und trotzdem Steuer.
			if ( true === ( $order['is_vat_exempt'] ?? false ) ) {
				$g20[ $nummer ] = $id;
			}
			// G21: Ausfuhr ins Drittland, und trotzdem deutsche Steuer auf dem Inlandskonto.
			if ( EuCountries::is_third_country( $land ) && array() !== $inland ) {
				$g21[ $nummer ] = $id;
			}
			// G26: eine Firma ohne Nummer, im OSS gebucht - nur fuer Waren.
			if ( $eu && $oss && ! $mit_nummer && true === ( $order['firma'] ?? false ) && true !== ( $order['nur_leistungen'] ?? false ) ) {
				$g26[] = (string) $order['order_number'];
			}
		}

		if ( $g18 > 0 ) {
			ksort( $g18_saetze );
			$saetze = array_map( static fn( float $satz ): string => CompanionSheet::format_rate( $satz ) . ' %', array_values( $g18_saetze ) );
			// LGP-0222-026: „Steuersatz“ vor einem Satz, „Steuersätze“ vor einer Aufzählung - aufsteigend.
			$satzwort = 1 === count( $saetze )
				/* translators: %s: one tax rate, e.g. "19,00 %" */
				? __( 'Steuersatz %s', 'saldofest' )
				/* translators: %s: tax rates, e.g. "7,00 % und 19,00 %" */
				: __( 'Steuersätze %s', 'saldofest' );

			/*
			 * Der Weg, der wirkt: An den Erloeskonten aendert kein Handgriff diese Buchung - die Zeile eines Satzes, den es
			 * auch in Deutschland gibt (Zypern 19 %, Malta 7 %), braucht jeder Inlandsumsatz. Ein Satz mit dem Land des
			 * Kunden bucht im OSS (`LinePipeline::revenue_account()`); G18 entsteht, wenn der Satz kein fremdes Land hat,
			 * meist ein Satz fuer alle Laender. Deshalb nennt der Satz den eigenen Steuersatz mit Land, und der Link fuehrt
			 * in die Steuereinstellungen von WooCommerce, wo er entsteht.
			 */
			$findings[] = array(
				'code'      => 'G18',
				'severity'  => 'yellow',
				'text'      => sprintf(
					/* translators: 1: number of orders, 2: "Steuersatz 19,00 %" or "Steuersätze 7,00 % und 19,00 %", 3: the delivery threshold of § 3c UStG, e.g. "10.000 €" */
					_n(
						'%1$s Bestellung ins EU-Ausland wird über ein eingetragenes Inlands-Erlöskonto gebucht statt über OSS (%2$s), also mit deutscher Umsatzsteuer. Das ist richtig, solange Ihre Fernverkäufe an Privatkunden in andere EU-Länder samt elektronischer Dienstleistungen weder im Vorjahr noch im laufenden Jahr %3$s überschreiten (§ 3c Abs. 4 UStG) und Sie nicht auf diese Schwelle verzichtet haben — ab 2027 gilt schon die Registrierung zum OSS-Verfahren als Verzicht. Sonst gilt die Steuer des Bestimmungslands: Legen Sie dafür unter WooCommerce · Einstellungen · Steuer für das Bestimmungsland einen eigenen Steuersatz mit diesem Land an – auch wenn er so hoch ist wie ein deutscher, etwa 19 %% für Zypern. Ein Satz mit dem Land des Kunden steht im Stapel auf dem OSS-Konto. Ist der Kunde ein Unternehmen, sprechen Sie mit Ihrer Kanzlei.',
						'%1$s Bestellungen ins EU-Ausland werden über ein eingetragenes Inlands-Erlöskonto gebucht statt über OSS (%2$s), also mit deutscher Umsatzsteuer. Das ist richtig, solange Ihre Fernverkäufe an Privatkunden in andere EU-Länder samt elektronischer Dienstleistungen weder im Vorjahr noch im laufenden Jahr %3$s überschreiten (§ 3c Abs. 4 UStG) und Sie nicht auf diese Schwelle verzichtet haben — ab 2027 gilt schon die Registrierung zum OSS-Verfahren als Verzicht. Sonst gilt die Steuer des Bestimmungslands: Legen Sie dafür unter WooCommerce · Einstellungen · Steuer für jedes Bestimmungsland einen eigenen Steuersatz mit diesem Land an – auch wenn er so hoch ist wie ein deutscher, etwa 19 %% für Zypern. Ein Satz mit dem Land des Kunden steht im Stapel auf dem OSS-Konto. Ist der Kunde ein Unternehmen, sprechen Sie mit Ihrer Kanzlei.',
						$g18,
						'saldofest'
					),
					\Saldofest\Format::count( $g18 ),
					sprintf( $satzwort, \Saldofest\Format::enumerate( $saetze ) ),
					Money::format_eur_ganz( self::FERNVERKAUF_SCHWELLE_CENTS )
				),
				'fix_url'   => 'admin.php?page=wc-settings&tab=tax',
				'fix_label' => __( 'WooCommerce-Einstellungen öffnen', 'saldofest' ),
			);
		}

		/*
		 * G49: ein OSS-Satz, den das Lieferland nicht kennt - meist ein Tippfehler in der
		 * Steuertabelle (AT 2 statt 20). Er ging bis hierher still als „AT 02,00“ in Feld 41 und in die OSS-Meldung.
		 * Gelb und mit „pruefen Sie“: Regionale Saetze (Madeira, Azoren) fuehrt die Liste nicht, und ein Satz kann sich
		 * nach ihrem Stand geaendert haben - der Satz nennt den Stand.
		 */
		if ( array() !== $g49 ) {
			$anzahl     = count( $g49_bestellungen );
			$stand      = (string) ( $eu_saetze['stand'] ?? '' );
			$findings[] = array(
				'code'      => 'G49',
				'severity'  => 'yellow',
				'text'      => sprintf(
					/* translators: 1: number of orders, 2: orders with country and rate, 3: date of the EU list */
					_n(
						'%1$s Bestellung ins EU-Ausland trägt einen Steuersatz, den das Lieferland nicht kennt: %2$s. Der Buchungsstapel bucht ihn im OSS-Verfahren, wie WooCommerce ihn berechnet hat; mit diesem Satz ginge er in die OSS-Meldung. Meist ist es ein Tippfehler in der Steuertabelle, etwa 2 %% statt 20 %%. Prüfen Sie den Satz unter WooCommerce · Einstellungen · Steuer. Gilt für die Lieferadresse ein regionaler Satz, etwa auf Madeira oder den Azoren, ist er richtig. Verglichen wird mit den Sätzen, die die EU-Kommission veröffentlicht (Stand %3$s).',
						'%1$s Bestellungen ins EU-Ausland tragen einen Steuersatz, den das Lieferland nicht kennt: %2$s. Der Buchungsstapel bucht sie im OSS-Verfahren, wie WooCommerce sie berechnet hat; mit diesen Sätzen gingen sie in die OSS-Meldung. Meist ist es ein Tippfehler in der Steuertabelle, etwa 2 %% statt 20 %%. Prüfen Sie die Sätze unter WooCommerce · Einstellungen · Steuer. Gilt für die Lieferadresse ein regionaler Satz, etwa auf Madeira oder den Azoren, ist er richtig. Verglichen wird mit den Sätzen, die die EU-Kommission veröffentlicht (Stand %3$s).',
						$anzahl,
						'saldofest'
					),
					\Saldofest\Format::count( $anzahl ),
					self::nummern( array_values( $g49 ) ),
					'' !== $stand ? \Saldofest\Format::date_de( $stand ) : '-'
				),
				// Der Satz entsteht in der Steuertabelle, nicht in der Bestellung - dorthin fuehrt der Weg (wie G18).
				'fix_url'   => 'admin.php?page=wc-settings&tab=tax',
				'fix_label' => __( 'WooCommerce-Einstellungen öffnen', 'saldofest' ),
			);
		}

		// LGP-0416-012 ([818]): G19, G20 und G21 nennen ihre Bestellungen - die Kanzlei soll sie prüfen und findet im Stapel
		// eine EU- oder Drittlandsbestellung mit deutscher Steuer nicht neben einer inländischen. Eine einzelne bekommt den
		// Weg zu ihr.
		if ( array() !== $g19 ) {
			$findings[] = array_merge(
				array(
					'code'     => 'G19',
					'severity' => 'yellow',
					'text'     => sprintf(
						/* translators: 1: number of orders, 2: order numbers, 3: the delivery threshold of § 3c UStG, e.g. "10.000 €" */
						_n(
							'%1$s Bestellung ins EU-Ausland trägt deutsche Umsatzsteuer, obwohl der Kunde eine Umsatzsteuer-Identifikationsnummer angegeben hat: %2$s. Die Umsatzschwelle von %3$s gilt nur für Lieferungen an Privatkunden: An einen Unternehmer im EU-Ausland ist die Lieferung steuerfrei, wenn die Voraussetzungen der innergemeinschaftlichen Lieferung erfüllt sind (§ 6a UStG); fehlen sie, ist sie in Deutschland steuerpflichtig, und die deutsche Steuer ist richtig. Lassen Sie von Ihrer Kanzlei prüfen, ob deutsche Umsatzsteuer hier richtig ist.',
							'%1$s Bestellungen ins EU-Ausland tragen deutsche Umsatzsteuer, obwohl der Kunde eine Umsatzsteuer-Identifikationsnummer angegeben hat: %2$s. Die Umsatzschwelle von %3$s gilt nur für Lieferungen an Privatkunden: An einen Unternehmer im EU-Ausland ist die Lieferung steuerfrei, wenn die Voraussetzungen der innergemeinschaftlichen Lieferung erfüllt sind (§ 6a UStG); fehlen sie, ist sie in Deutschland steuerpflichtig, und die deutsche Steuer ist richtig. Lassen Sie von Ihrer Kanzlei prüfen, ob deutsche Umsatzsteuer hier richtig ist.',
							count( $g19 ),
							'saldofest'
						),
						\Saldofest\Format::count( count( $g19 ) ),
						self::nummern( array_map( 'strval', array_keys( $g19 ) ) ),
						Money::format_eur_ganz( self::FERNVERKAUF_SCHWELLE_CENTS )
					),
				),
				self::weg_zu( $g19, null )
			);
		}
		// G19, zweiter Fall (LGP-5152-017): die Steuer des Bestimmungslands, im OSS gebucht - an ein Unternehmen.
		if ( array() !== $g19_oss ) {
			$findings[] = array_merge(
				array(
					'code'     => 'G19',
					'severity' => 'yellow',
					'text'     => sprintf(
						/* translators: 1: number of orders, 2: order numbers */
						_n(
							'%1$s Bestellung ins EU-Ausland trägt die Umsatzsteuer des Bestimmungslands und wird als OSS-Fernverkauf gebucht, obwohl der Kunde eine Umsatzsteuer-Identifikationsnummer angegeben hat: %2$s. Das OSS-Verfahren gilt nur für Lieferungen an Privatkunden: An einen Unternehmer ist die Lieferung steuerfrei, wenn die Voraussetzungen der innergemeinschaftlichen Lieferung erfüllt sind (§ 6a UStG); fehlen sie, ist sie in Deutschland steuerpflichtig. Lassen Sie von Ihrer Kanzlei prüfen, wie diese Bestellung zu buchen ist.',
							'%1$s Bestellungen ins EU-Ausland tragen die Umsatzsteuer des Bestimmungslands und werden als OSS-Fernverkauf gebucht, obwohl der Kunde eine Umsatzsteuer-Identifikationsnummer angegeben hat: %2$s. Das OSS-Verfahren gilt nur für Lieferungen an Privatkunden: An einen Unternehmer ist die Lieferung steuerfrei, wenn die Voraussetzungen der innergemeinschaftlichen Lieferung erfüllt sind (§ 6a UStG); fehlen sie, ist sie in Deutschland steuerpflichtig. Lassen Sie von Ihrer Kanzlei prüfen, wie diese Bestellungen zu buchen sind.',
							count( $g19_oss ),
							'saldofest'
						),
						\Saldofest\Format::count( count( $g19_oss ) ),
						self::nummern( array_map( 'strval', array_keys( $g19_oss ) ) )
					),
				),
				self::weg_zu( $g19_oss, null )
			);
		}
		if ( array() !== $g20 ) {
			$findings[] = array_merge(
				array(
					'code'     => 'G20',
					'severity' => 'yellow',
					'text'     => sprintf(
						/* translators: 1: number of orders, 2: order numbers */
						_n(
							'%1$s Bestellung ist in WooCommerce als steuerbefreit gekennzeichnet und trägt trotzdem Umsatzsteuer: %2$s. Gebucht wird die berechnete Steuer — sie steht so auf der Rechnung, und eine Buchung darf nicht etwas anderes behaupten. Eines von beidem ist ein Versehen: Prüfen Sie in der Bestellung das Häkchen bei „Steuerfreie innergemeinschaftliche Lieferung“ oder die Steuerklasse der Positionen.',
							'%1$s Bestellungen sind in WooCommerce als steuerbefreit gekennzeichnet und tragen trotzdem Umsatzsteuer: %2$s. Gebucht wird die berechnete Steuer — sie steht so auf der Rechnung, und eine Buchung darf nicht etwas anderes behaupten. Eines von beidem ist ein Versehen: Prüfen Sie in der Bestellung das Häkchen bei „Steuerfreie innergemeinschaftliche Lieferung“ oder die Steuerklasse der Positionen.',
							count( $g20 ),
							'saldofest'
						),
						\Saldofest\Format::count( count( $g20 ) ),
						self::nummern( array_map( 'strval', array_keys( $g20 ) ) )
					),
				),
				// Both stand in WooCommerce: to the one order, otherwise to the list of the month.
				self::weg_zu( $g20, \Saldofest\Admin\OrderLinks::list_path( $period ) )
			);
		}
		if ( array() !== $g21 ) {
			$findings[] = array_merge(
				array(
					'code'     => 'G21',
					'severity' => 'yellow',
					'text'     => sprintf(
						/* translators: 1: number of deliveries, 2: order numbers */
						_n(
							'%1$s Lieferung ins Drittland trägt deutsche Umsatzsteuer und wird deshalb wie eine inländische gebucht: %2$s. In der Voranmeldung steht sie als steuerpflichtiger Inlandsumsatz. Eine Ausfuhr wäre nach § 4 Nr. 1 Buchst. a UStG steuerfrei. Prüfen Sie die Steuerklasse für das Zielland.',
							'%1$s Lieferungen ins Drittland tragen deutsche Umsatzsteuer und werden deshalb wie inländische gebucht: %2$s. In der Voranmeldung stehen sie als steuerpflichtiger Inlandsumsatz. Eine Ausfuhr wäre nach § 4 Nr. 1 Buchst. a UStG steuerfrei. Prüfen Sie die Steuerklasse für das Zielland.',
							count( $g21 ),
							'saldofest'
						),
						\Saldofest\Format::count( count( $g21 ) ),
						self::nummern( array_map( 'strval', array_keys( $g21 ) ) )
					),
				),
				self::weg_zu( $g21, null )
			);
		}
		if ( array() !== $g26 ) {
			$findings[] = array(
				'code'     => 'G26',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers */
					_n(
						'%1$s Bestellung ins EU-Ausland nennt in der Rechnungsanschrift eine Firma, aber keine Umsatzsteuer-Identifikationsnummer, und wird wie an eine Privatperson im OSS gebucht: %2$s. Ob das stimmt, hängt am Käufer. Ist er ein regulärer Unternehmer, ist die Lieferung ohne verwendete Nummer in Deutschland steuerpflichtig; ist er Kleinunternehmer oder privat, bleibt es beim OSS. Eine Vermutung gibt es für Warenlieferungen nicht — Ihre Kanzlei entscheidet. Fragen Sie Firmenkunden im EU-Ausland nach ihrer Nummer.',
						'%1$s Bestellungen ins EU-Ausland nennen in der Rechnungsanschrift eine Firma, aber keine Umsatzsteuer-Identifikationsnummer, und werden wie an Privatpersonen im OSS gebucht: %2$s. Ob das stimmt, hängt am Käufer. Ist er ein regulärer Unternehmer, ist die Lieferung ohne verwendete Nummer in Deutschland steuerpflichtig; ist er Kleinunternehmer oder privat, bleibt es beim OSS. Eine Vermutung gibt es für Warenlieferungen nicht — Ihre Kanzlei entscheidet. Fragen Sie Firmenkunden im EU-Ausland nach ihrer Nummer.',
						count( $g26 ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $g26 ) ),
					self::nummern( $g26 )
				),
				'fix_url'  => null,
			);
		}

		/*
		 * G4 - die WooCommerce-Steuer weicht um mehr als Rundung von Satz × Netto
		 * ab, der Satz selbst stimmt (Paket 3, LGP-0222-001).
		 *
		 * Bis Paket 3 zaehlte G4 den Rundungsrest der NETTO-Verteilung
		 * (`tax_reconcile_delta`) - eine andere Zahl als die, die Blaupause und
		 * Katalog versprachen; eine Kontrolle der Steuer gab es nicht. Jetzt
		 * liest G4 `tax_kontrolle`; passt der Satz nicht, sagt es R19 (rot). Eine
		 * Bestellung, die R15 schon nennt, ist kein Rundungsfall (Befund A1-07).
		 * Die Nummern stehen im Satz: Ein Hinweis, dessen Bestellungen nur auf
		 * einem anderen Blatt stehen, laesst den Haendler suchen.
		 */
		$g4 = array();
		foreach ( $orders as $order ) {
			if ( isset( $mismatched[ (string) $order['order_number'] ] ) ) {
				continue;
			}
			foreach ( (array) ( $order['tax_kontrolle'] ?? array() ) as $pruefung ) {
				if ( ! empty( $pruefung['satz_passt'] ) ) {
					$g4[ (string) $order['order_number'] ] = true;
				}
			}
		}
		if ( array() !== $g4 ) {
			// Numerische Bestellnummern werden als Schluessel zu Zahlen - die Aufzaehlung braucht Text.
			$nummern    = array_map( 'strval', array_keys( $g4 ) );
			$findings[] = array(
				'code'     => 'G4',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers, 3: the difference per tax rate from which the companion sheet shows a line, e.g. "1,00 €" */
					_n(
						'Bei %1$s Bestellung weicht die WooCommerce-Steuer um mehr als Rundung von Satz × Netto ab, der Steuersatz selbst stimmt (Rundung eines anderen Plugins): %2$s. Gebucht wird das Brutto aus WooCommerce; die Steuer errechnet DATEV daraus, und ab %3$s Unterschied je Steuersatz nennt ihn das Begleitblatt.',
						'Bei %1$s Bestellungen weicht die WooCommerce-Steuer um mehr als Rundung von Satz × Netto ab, der Steuersatz selbst stimmt (Rundung eines anderen Plugins): %2$s. Gebucht wird das Brutto aus WooCommerce; die Steuer errechnet DATEV daraus, und ab %3$s Unterschied je Steuersatz nennt ihn das Begleitblatt.',
						count( $nummern ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $nummern ) ),
					self::nummern( $nummern ),
					Money::format_eur( CompanionSheet::TAX_PER_RATE_THRESHOLD_CENTS )
				),
				'fix_url'  => null,
			);
		}

		// G24 - aufgegeben in einem anderen Monat, als bezahlt (Paket 3, LGP-0285-007).
		$g24 = self::buchungstag_finding( $orders, $period );
		if ( null !== $g24 ) {
			$findings[] = $g24;
		}

		// G25 - mit einer Geschenkkarte bezahlt (Paket 3, [801], LGP-0426-002).
		$g25 = self::gutschein_karten_finding( $orders );
		if ( null !== $g25 ) {
			$findings[] = $g25;
		}

		// G31 - vor dem Wechsel zur Regelbesteuerung aufgegeben, danach bezahlt (Paket 3, [797] 4, [820]).
		$g31 = self::wechsel_finding( $orders, (array) ( \Saldofest\Invoice\InvoiceSettings::all()['issuer'] ?? array() ) );
		if ( null !== $g31 ) {
			$findings[] = $g31;
		}

		// G29 - Versand und Gebuehren, deren Steuer nicht den Saetzen der Ware folgt (Paket 3, [797] 1, [814]).
		$g29 = self::nebenkosten_finding( $orders );
		if ( null !== $g29 ) {
			$findings[] = $g29;
		}

		// G28 - Betragserstattungen, nach dem Verhaeltnis der Entgelte aufgeteilt. Der Weg fuer eine, die bestimmte Artikel
		// meinte, ist derselbe wie bei R3: loeschen und mit „Manuell erstatten“ ueber die Artikel neu erfassen.
		$verhaeltnis = array();
		foreach ( $refunds as $refund ) {
			if ( true === ( $refund['nach_verhaeltnis'] ?? false ) ) {
				$verhaeltnis[ (int) $refund['woo_refund_id'] ] = (string) $refund['order_number'];
			}
		}
		if ( array() !== $verhaeltnis ) {
			$nummern    = array_values( array_unique( array_values( $verhaeltnis ) ) );
			$findings[] = array(
				'code'     => 'G28',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of refunds, 2: order numbers */
					_n(
						'%1$s Erstattung nur mit Betrag, ohne Artikel, auf eine Bestellung mit mehreren Steuersätzen hat Saldofest nach dem Verhältnis der Entgelte auf die Sätze aufgeteilt: Bestellung %2$s. Betraf sie bestimmte Artikel, löschen Sie die Erstattung in der Bestellung und erstatten Sie dort die Artikel einzeln mit „Manuell erstatten“ — dann folgt die Buchung den Artikeln. Das Löschen holt kein Geld zurück, und „Manuell erstatten“ zahlt keines ein zweites Mal aus.',
						'%1$s Erstattungen nur mit Betrag, ohne Artikel, auf Bestellungen mit mehreren Steuersätzen hat Saldofest nach dem Verhältnis der Entgelte auf die Sätze aufgeteilt: Bestellung %2$s. Betraf eine davon bestimmte Artikel, löschen Sie die Erstattung in der Bestellung und erstatten Sie dort die Artikel einzeln mit „Manuell erstatten“ — dann folgt die Buchung den Artikeln. Das Löschen holt kein Geld zurück, und „Manuell erstatten“ zahlt keines ein zweites Mal aus.',
						count( $verhaeltnis ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $verhaeltnis ) ),
					self::nummern( $nummern )
				),
				'fix_url'  => null,
			);
		}

		/*
		 * G5 - refunds pointing at earlier-month orders.
		 *
		 * Befund C2-11, Plugin-Hälfte: gezählt wurden EINTRÄGE, und eine
		 * Erstattung ergibt einen Eintrag JE STEUERSATZ (A1-15). Eine
		 * einzige Erstattung über zwei Sätze meldete „2 Erstattungen";
		 * `count_refunds()` gibt es genau dafür, und diese Stelle rief sie
		 * als einzige nicht.
		 *
		 * Und geschlüsselt wurde nach BESTELLNUMMER - der Zeichenkette,
		 * von der C9b-5 gezeigt hat, dass WooCommerce sie nicht eindeutig
		 * hält. Trug eine Bestellung dieses Monats die Nummer des
		 * Vormonats-Elternteils, galt dessen Erstattung als „aus diesem
		 * Monat". Die Kennung ist an beiden Enden da.
		 */
		$known = array();
		foreach ( $orders as $order ) {
			$known[ (int) $order['woo_order_id'] ] = true;
		}
		$g5_refunds = array();
		foreach ( $refunds as $refund ) {
			if ( ! isset( $known[ (int) ( $refund['parent_order_id'] ?? 0 ) ] ) ) {
				$g5_refunds[] = $refund;
			}
		}
		$g5 = OrderSnapshots::count_refunds( $g5_refunds );
		if ( $g5 > 0 ) {
			$findings[] = array(
				'code'     => 'G5',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: %d: number of refunds */
					_n(
						'%s Erstattung bezieht sich auf eine Bestellung eines früheren Monats — das ist normal; sie wird im Erstattungsmonat gebucht.',
						'%s Erstattungen beziehen sich auf Bestellungen früherer Monate — das ist normal; sie werden im Erstattungsmonat gebucht.',
						$g5,
						'saldofest'
					),
					\Saldofest\Format::count( $g5 )
				),
				'fix_url'  => null,
			);
		}

		/**
		 * G12 (Befund A2-7) - a refund whose order is not booked.
		 *
		 * The adapter dropped these in silence, and the service booked them:
		 * same shop, same month, one line more in the service's file, and
		 * both revenue invariants green because each subtracts exactly the
		 * refunds it was handed. Both sides now skip the refund - a credit
		 * against revenue that was never booked would be invented - and both
		 * say so, because the money did go back to the customer.
		 */
		if ( \Saldofest\Folgen::anzahl( $unbooked_parent_refunds ) > 0 ) {
			$g12_sum     = 0;
			$g12_numbers = array();
			foreach ( $unbooked_parent_refunds as $entry ) {
				$g12_sum      += (int) $entry['amount_cents'];
				$g12_numbers[] = (string) $entry['order_number'];
			}
			$findings[] = array(
				'code'     => 'G12',
				'severity' => 'yellow',
				// Befund A03b-03: hier stand nur die Mehrzahl, also las eine
				// einzelne Erstattung „1 Erstattungen … gehören". Der Dienst
				// verzweigt seit jeher richtig; der Paritätswächter sah es
				// nicht, weil seine Zählregel `text_match` liest und G12s
				// `text_match` keine Anzahl trägt.
				'text'     => sprintf(
					/* translators: 1: number of refunds, 2: amount, 3: order numbers */
					_n(
						'%1$s Erstattung über %2$s gehört zu einer Bestellung, die nicht gebucht wird (z. B. storniert): %3$s. Sie ist deshalb nicht als Gegenbuchung enthalten — eine Gutschrift auf einen Erlös, der nie gebucht wurde, wäre falsch. Das Geld ist trotzdem zurückgeflossen; besprechen Sie diesen Fall mit Ihrer Kanzlei.',
						'%1$s Erstattungen über %2$s gehören zu Bestellungen, die nicht gebucht werden (z. B. storniert): %3$s. Sie sind deshalb nicht als Gegenbuchung enthalten — eine Gutschrift auf einen Erlös, der nie gebucht wurde, wäre falsch. Das Geld ist trotzdem zurückgeflossen; besprechen Sie diese Fälle mit Ihrer Kanzlei.',
						\Saldofest\Folgen::anzahl( $unbooked_parent_refunds ),
						'saldofest'
					),
					\Saldofest\Format::count( \Saldofest\Folgen::anzahl( $unbooked_parent_refunds ) ),
					Money::format_eur( $g12_sum ),
					self::nummern( $g12_numbers )
				),
				'fix_url'  => null,
			);
		}

		// G48: Bestellungen aus einer Kasse, von einem Marktplatz oder aus der Schnittstelle - dieselbe
		// Erkennung wie der Ausloeser der Rechnung. G8 nennt sie nicht noch einmal, soweit sie keine Rechnung von selbst
		// bekommen: Kasse und Marktplatz nie, die Schnittstelle nur mit der Einstellung. Ohne sie stellt der Ausloeser eine
		// aus, und eine fehlende ist wieder ein Fehlschlag.
		$kanaele = (array) self::fakt(
			$month_facts,
			'kanal_bestellungen',
			static function () use ( $orders ): array {
				$kennungen = array();
				foreach ( $orders as $order ) {
					$kennungen[] = (int) $order['woo_order_id'];
				}
				return Shopfakten::kanal_bestellungen( $kennungen );
			}
		);
		$g48     = self::kanal_finding( $orders, $kanaele );
		if ( null !== $g48 ) {
			$findings[] = $g48;
		}

		// G8 - orders without an issued invoice while the module is active.
		// Paket 4 (LGP-0224-015): nur Bestellungen ab dem Einschalten - die davor bekommen seit [833] 14 bewusst keine
		// Rechnung von selbst, und der Hinweis zaehlte einen ganzen eingespielten Altbestand mit.
		if ( \Saldofest\Invoice\InvoiceSettings::active() ) {
			$g8          = 0;
			$g8_nummern  = array();
			$g44         = array();
			$aktiv_seit  = \Saldofest\Invoice\InvoiceSettings::aktiv_seit();
			$bestand_bis = \Saldofest\Invoice\InvoiceSettings::bestand_bis();
			// Ob eine Bestellung aus der Schnittstelle bewusst ohne Rechnung bleibt.
			$schnittstelle_ohne_rechnung = \Saldofest\Invoice\InvoiceSettings::schnittstelle_ohne_rechnung();
			$zeit                        = static function ( string $wert ): ?int {
				$sekunden = '' === $wert ? false : strtotime( $wert );
				return false === $sekunden ? null : $sekunden;
			};
			foreach ( $orders as $order ) {
				// Paket 4 (Zweig kundentuer, Durchsicht): eine Bestellung, die nach ihrer Rechnung geaendert wurde. Vor der
				// Frage nach dem Einschalten (Durchsicht Paket 4, [836]): Eine Altbestellung mit einer Rechnung von Hand,
				// die danach geaendert wurde, ist derselbe Fall - sie fiel hier mit aus G8 heraus.
				if ( true === ( $order['rechnung_abweichend'] ?? false ) ) {
					$g44[] = (string) ( $order['order_number'] ?? '' );
				}
				// LGP-7040-030, LGP-7040-034: dieselbe Regel wie die Ausstellung (`Herkunft::vor_einschalten()`). Eine vor dem
				// Einschalten angelegte, danach bezahlte Bestellung zaehlt mit; eine danach eingespielte nicht.
				if ( \Saldofest\Invoice\Herkunft::vor_einschalten( $zeit( (string) ( $order['date_paid_gmt'] ?? '' ) ), $zeit( (string) ( $order['date_created_gmt'] ?? '' ) ), (int) ( $order['woo_order_id'] ?? 0 ), $aktiv_seit, $bestand_bis ) ) {
					continue;
				}
				// G48 nennt sie mit ihrer Herkunft; eine aus der Schnittstelle bleibt nur mit der Einstellung ohne Rechnung.
				$kanal = $kanaele[ (int) ( $order['woo_order_id'] ?? 0 ) ] ?? null;
				if ( null !== $kanal && ( 'schnittstelle' !== $kanal || $schnittstelle_ohne_rechnung ) ) {
					continue;
				}
				if ( null === ( $order['invoice_number'] ?? null ) ) {
					++$g8;
					// Paket 4 (Zweig kundentuer, Durchsicht): mit den Bestellungen - „4 Bestellungen haben keine Rechnung“
					// ohne zu sagen, welche, war keine Handlung, die sich gehen liess.
					$g8_nummern[] = (string) ( $order['order_number'] ?? '' );
				}
			}
			if ( array() !== $g44 ) {
				$findings[] = array(
					'code'     => 'G44',
					'severity' => 'yellow',
					'text'     => sprintf(
						/* translators: 1: number of orders, 2: order numbers */
						_n(
							'Bei %1$s Bestellung weicht die Bestellung von ihrer Rechnung ab: %2$s. Gebucht wird die Bestellung, wie sie heute steht – die Rechnung zeigt den Stand ihrer Ausstellung, und Beleg und Buchung tragen verschiedene Beträge. Gilt die Änderung, stornieren Sie die Rechnung im Bereich „E-Rechnung“ und stellen Sie eine neue aus.',
							'Bei %1$s Bestellungen weicht die Bestellung von ihrer Rechnung ab: %2$s. Gebucht wird die Bestellung, wie sie heute steht – die Rechnung zeigt den Stand ihrer Ausstellung, und Beleg und Buchung tragen verschiedene Beträge. Gilt die Änderung, stornieren Sie die Rechnung im Bereich „E-Rechnung“ und stellen Sie eine neue aus.',
							count( $g44 ),
							'saldofest'
						),
						\Saldofest\Format::count( count( $g44 ) ),
						self::nummern( $g44 )
					),
					'fix_url'  => null,
				);
			}
			if ( $g8 > 0 ) {
				$findings[] = array(
					'code'     => 'G8',
					'severity' => 'yellow',
					// Befund 6-19: "1 Bestellungen" - the plural form was a
					// single string with a %d in front of it.
					'text'     => sprintf(
						/* translators: 1: number of orders, 2: order numbers */
						_n(
							'%1$s Bestellung hat keine Rechnung: %2$s (z. B. weil die Ausstellung fehlgeschlagen ist). Diese Buchung trägt die Bestellnummer im Belegfeld; im Belegbilder-Paket fehlt für sie das Bild.',
							'%1$s Bestellungen haben keine Rechnung: %2$s (z. B. weil die Ausstellung fehlgeschlagen ist). Diese Buchungen tragen die Bestellnummer im Belegfeld; im Belegbilder-Paket fehlt für sie das Bild.',
							$g8,
							'saldofest'
						),
						\Saldofest\Format::count( $g8 ),
						self::nummern( $g8_nummern )
					)
					// Paket 4 (LGP-0298-010): Beim Ausloeser „bei Abschluss“ ist eine Bestellung ohne Rechnung meist nur noch
					// nicht abgeschlossen - und ein Export davor bucht sie fuer immer ohne Rechnung.
					. ( 'on_completed' === (string) ( \Saldofest\Invoice\InvoiceSettings::all()['issue_trigger'] ?? '' )
						? ' ' . __( 'Ihre Rechnungen entstehen erst mit dem Abschluss der Bestellung. Exportieren Sie den Monat, wenn seine Bestellungen abgeschlossen sind – sonst bucht der Lauf sie ohne Rechnung.', 'saldofest' )
						: '' ),
					'fix_url'  => null,
				);
			}
		}

		/*
		 * G9 - several gateways of one PSP mapped to different accounts.
		 *
		 * The sentence promises the account that is ACTUALLY booked, and
		 * 5.6.3 says which one that is: of several gateways of one provider,
		 * the one with the highest gross revenue of the month wins. This
		 * printed the first distinct account instead - so a merchant with two
		 * Stripe methods read a number that was not the one in their file
		 * whenever the first row happened not to be the biggest (Befund A19,
		 * Nebenbefund). The service resolves the winner; now both do.
		 *
		 * Paket 5 (LGP-0203-008, [838] 27; Korrektur zu 5.6.3): Der Gewinner ist nicht mehr die umsatzstaerkste Zahlart des
		 * Monats, sondern das kleinste Konto - sonst wechselte das Verrechnungskonto von Monat zu Monat.
		 */
		$by_kind = array();
		foreach ( (array) $settings['payment_accounts'] as $row ) {
			$kind = PaymentGateways::kind( (string) $row['gateway_id'] );
			if ( ! PaymentGateways::is_psp( $kind ) || null === ( $row['account'] ?? null ) ) {
				continue;
			}
			$by_kind[ $kind ][] = array( 'account' => (int) $row['account'] );
		}
		// Befund C2-13: in der Reihenfolge der geteilten Anbieterliste, nicht
		// in der der Einstellungszeilen - sonst nennt dieselbe Lage hier und
		// im Dienst zwei Reihenfolgen.
		foreach ( PaymentGateways::PSP_KINDS as $kind ) {
			if ( ! isset( $by_kind[ $kind ] ) ) {
				continue;
			}
			$entries       = $by_kind[ $kind ];
			$kind_accounts = array_column( $entries, 'account' );
			$distinct      = array_values( array_unique( $kind_accounts ) );
			// Paket 5 (LGP-0203-008, [838] 27): das kleinste der Konten - wie im Dienst, fest von Monat zu Monat. Bis hierher
			// gewann die umsatzstaerkste Zahlart des Monats, und das Verrechnungskonto wechselte mit ihr.
			$winner = min( $distinct );
			if ( count( $distinct ) > 1 ) {
				$findings[] = array(
					'code'     => 'G9',
					'severity' => 'yellow',
					// Befund C2-13: gezählt wurden hier die ZAHLARTEN, im Dienst
					// die verschiedenen KONTEN - eine Größe, zwei Zahlen, und der
					// Satz behauptete beide Male, es seien Zahlarten. Gezählt wird
					// jetzt, worum es geht, und der Satz sagt es.
					// LGP-0222-011 ([818]): Ohne Verbindung bucht kein Stapel Gebuehren oder Auszahlungen - der Satz sagt das, statt
					// eine Buchung zu nennen, die es nicht gibt.
					'text'     => \Saldofest\Sync\Connection::connected()
						? sprintf(
							/* translators: 1: provider name, 2: number of distinct accounts, 3: account used */
							__( 'Die Zahlarten von %1$s verweisen auf %2$s verschiedene Konten. Gebühren und Auszahlungen von %1$s werden auf %3$s gebucht. Auf den übrigen Konten bleibt ein Saldo stehen, den keine Auszahlung von %1$s ausgleicht – vergeben Sie allen Zahlarten von %1$s dasselbe Konto.', 'saldofest' ),
							PaymentGateways::label( $kind ),
							\Saldofest\Format::count( count( $distinct ) ),
							(string) $winner
						)
						: sprintf(
							/* translators: 1: provider name, 2: number of distinct accounts, 3: account the service would use */
							__( 'Die Zahlarten von %1$s verweisen auf %2$s verschiedene Konten. Dieser Buchungsstapel enthält keine Gebühren und Auszahlungen von %1$s; in den Buchungsstapeln der Saldofest-App stehen sie auf %3$s.', 'saldofest' ),
							PaymentGateways::label( $kind ),
							\Saldofest\Format::count( count( $distinct ) ),
							(string) $winner
						),
					'fix_url'  => $settings_url,
				);
			}
		}

		/*
		 * Paket 3, Pruefliste II ([823]): was der Stapel richtig bucht oder richtig weglaesst und der Haendler bis dahin auf
		 * keinem Bildschirm erfuhr. Was die Momentaufnahme nicht traegt, kommt aus den Monatsfakten oder vom Shop
		 * (`Shopfakten`) - und erst, wenn die Regel es braucht.
		 */
		$weitere = array(
			// G32 (LGP-0291-005) - Erstattungen, die WooCommerce nicht selbst beim Zahlungsdienst ausgeloest hat.
			self::zahlungsdienst_finding(
				$refunds,
				(array) self::fakt(
					$month_facts,
					'ohne_zahlungsdienst',
					static function () use ( $refunds ): array {
						$kennungen = array();
						foreach ( $refunds as $teil ) {
							$kennungen[] = (int) ( $teil['woo_refund_id'] ?? 0 );
						}
						return array() === $kennungen ? array() : Shopfakten::ohne_zahlungsdienst( $kennungen );
					}
				)
			),
			// G33 (LGP-0223-007) - der Shop rechnet nicht mit zwei Nachkommastellen.
			self::preisstellen_finding( Shopfakten::preisstellen() ),
			// G34 (LGP-0224-013) - Erstattungen zu Bestellungen, die es nicht mehr gibt.
			self::verwaist_finding( (array) self::fakt( $month_facts, 'verwaiste_erstattungen', static fn(): array => Shopfakten::verwaiste_erstattungen( $period ) ) ),
			// G47 - Rechnungen des Monats, die gelten, deren Bestellung aber nicht gebucht wird.
			self::rechnung_ohne_buchung_finding( (array) self::fakt( $month_facts, 'rechnungen_ohne_buchung', static fn(): array => Shopfakten::rechnungen_ohne_buchung( $period ) ) ),
			// G35 (LGP-5156-006) - Erstattungen ohne ausgewiesene Steuer auf eine besteuerte Position.
			self::ohne_steuer_finding( $refunds ),
			// G36 (LGP-0207-006) - verschiedene Nummern, dieselbe Belegnummer.
			self::belegnummern_finding( $orders, $context_orders ),
			// G37 (LGP-0287-004) - differenzbesteuerte Artikel mit Umsatzsteuer.
			self::differenz_finding(
				$orders,
				(array) self::fakt(
					$month_facts,
					'differenzbesteuert',
					static function () use ( $orders ): array {
						$kennungen = array();
						foreach ( $orders as $order ) {
							$kennungen[] = (int) $order['woo_order_id'];
						}
						return Shopfakten::differenzbesteuert( $kennungen );
					}
				)
			),
			// G38 (LGP-2368-002) - eine Bestellung nur aus Versand ohne Steuer.
			self::nur_versand_finding( $orders, $issuer ),
			// G38, zweiter Satz (LGP-0285-005, [830]) - eine Bestellung nur aus Versand mit Steuer.
			self::nur_versand_mit_steuer_finding( $orders ),
			// G42 (LGP-0285-004, [830]) - eine Zugabe zu einem Satz, den kein bezahlter Artikel traegt.
			self::zugabe_finding( $orders ),
			// G43 (LGP-0288-001, [830]) - ein Festbetrag-Gutschein, gleich je Stueck auf mehrere Saetze verteilt. Gefragt
			// werden nur Bestellungen mit Ware zu mehreren Saetzen; die Positionen liest `Shopfakten`.
			self::festbetrag_finding(
				$orders,
				(array) self::fakt(
					$month_facts,
					'festbetrag_abweichungen',
					static function () use ( $orders ): array {
						$kennungen = array();
						foreach ( $orders as $order ) {
							if ( self::mehrere_saetze( (array) $order ) ) {
								$kennungen[] = (int) $order['woo_order_id'];
							}
						}
						return Shopfakten::festbetrag_abweichungen( $kennungen );
					}
				)
			),
			// G40 (LGP-0222-017) - eine Bestellung ohne Land.
			self::ohne_land_finding( $orders ),
		);
		// G39 (LGP-0425-003) - nur, wer am Ende des Monats Kleinunternehmer ist; erst dann wird das Jahr gezaehlt.
		$monatsende = gmdate( 'Y-m-d\TH:i:s\Z', OrderSnapshots::month_bounds_utc( $period )['end']->getTimestamp() - 1 );
		if ( self::kleinunternehmer_am( $monatsende, $issuer ) ) {
			$weitere[] = self::kleinunternehmer_grenze_finding(
				$period,
				(int) self::fakt( $month_facts, 'jahreseinnahmen_cents', static fn(): int => Shopfakten::jahreseinnahmen( $period ) ),
				'admin.php?page=' . Plugin::PAGE_SLUG . '&tab=erechnung'
			);
		}
		foreach ( $weitere as $befund ) {
			if ( null !== $befund ) {
				$findings[] = $befund;
			}
		}

		return $findings;
	}

	/**
	 * Die Regeln des Rechnungsmoduls: R7, R23, R18, R8, G41, G13, G45, G6, G10 und G7
	 * (Blaupause 6.3, woertliche Texte) - in der Reihenfolge, in der der
	 * Rumpf sie vergibt. G41 ([830]) steht hier, weil es dieselbe Frage nach der
	 * innergemeinschaftlichen Lieferung stellt wie die Regel zur fehlenden Nummer.
	 *
	 * BEFUND P-8-046 (R-159): Hier standen vier von sieben. Wer den
	 * Docblock las, suchte R18, G13 und G10 an einer anderen Stelle - und
	 * fand sie nicht, weil es keine gibt. Ein Kommentar, der weniger sagt
	 * als der Rumpf tut, schickt den naechsten Leser in die Irre.
	 *
	 * BEFUND P-8-047 (R-160): Und `$settings` stand nur da, um in der
	 * naechsten Zeile `unset` zu werden - „kept for symmetry“. Symmetrie
	 * ist kein Grund, einen Wert durch drei Ebenen zu reichen, den niemand
	 * liest.
	 *
	 * @param iterable $orders Order snapshots of the period.
	 * @return array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	private static function invoice_findings( iterable $orders ): array {
		$findings         = array();
		$invoice_settings = \Saldofest\Invoice\InvoiceSettings::all();
		$einvoice_url     = 'admin.php?page=' . Plugin::PAGE_SLUG . '&tab=erechnung';

		$issuer = (array) ( $invoice_settings['issuer'] ?? array() );

		// R7 - Kleinunternehmer setting vs orders carrying tax (blocks the
		// export AND the invoicing; the per-invoice guard is F-E01).
		//
		// LGP-6011-023 (Paket 3, [805]): nur bei aktiver Rechnungsstellung. Schalter und Stichtag stehen im Formular der
		// E-Rechnung, und das gibt es erst mit ihr; ein Haken aus einem nie beendeten Assistenten sperrte den Monat mit
		// einem Ausweg, den keine Seite zeigte. Und Bestellungen mit Steuer sagen ohnehin, dass der Haken nicht stimmt.
		if ( \Saldofest\Invoice\InvoiceSettings::active() ) {
			// A5-18: nur ab dem Stichtag. Ohne Stichtag gilt die Regel wie
			// bisher fuer alles - eine Einstellung ohne Datum behauptet
			// nichts ueber die Vergangenheit, und Schweigen ist keine
			// Behauptung (DECISIONS 37). LGP-0425-002: und nur bis zur
			// Regelbesteuerung (`kleinunternehmer_am()`).
			$with_tax     = 0;
			$mit_rechnung = 0;
			foreach ( $orders as $order ) {
				if ( (int) $order['total_tax_cents'] <= 0 ) {
					continue;
				}
				if ( ! self::kleinunternehmer_am( \Saldofest\Extf\Buchungstag::aus( $order ), $issuer ) ) {
					continue;
				}
				++$with_tax;
				// Paket 3 ([797] 4, [820], LGP-0287-002): eine eigene Rechnung mit Steuer an ein Unternehmen.
				if ( null !== ( $order['invoice_number'] ?? null ) && true !== ( $order['invoice_cancelled'] ?? false ) && '' !== trim( (string) ( $order['buyer_vat_id'] ?? '' ) ) ) {
					++$mit_rechnung;
				}
			}
			if ( $with_tax > 0 ) {
				$findings[] = array(
					'code'     => 'R7',
					'severity' => 'red',
					'text'     => sprintf(
						/* translators: %d: number of orders with VAT */
						_n(
							'Sie haben die Kleinunternehmerregelung aktiviert, es gibt aber %s Bestellung mit ausgewiesener Umsatzsteuer. Eines von beidem ist falsch — bis zur Klärung wird nichts exportiert. Nutzen Sie die Regelung erst seit einem Stichtag? Dann tragen Sie ihn unter „Kleinunternehmer seit“ ein; ältere Monate bleiben dann buchbar.',
							'Sie haben die Kleinunternehmerregelung aktiviert, es gibt aber %s Bestellungen mit ausgewiesener Umsatzsteuer. Eines von beidem ist falsch — bis zur Klärung wird nichts exportiert. Nutzen Sie die Regelung erst seit einem Stichtag? Dann tragen Sie ihn unter „Kleinunternehmer seit“ ein; ältere Monate bleiben dann buchbar.',
							$with_tax,
							'saldofest'
						),
						\Saldofest\Format::count( $with_tax )
					) . ( $mit_rechnung > 0 ? ' ' . sprintf(
						/* translators: %d: number of orders with an own invoice showing VAT to a business */
						__( '%s davon haben Sie mit einer eigenen Rechnung mit Umsatzsteuer an ein Unternehmen abgerechnet: Den ausgewiesenen Betrag schuldet ein Kleinunternehmer nach § 14c Abs. 1 UStG. Wie er ihn erklärt, besprechen Sie mit Ihrer Kanzlei.', 'saldofest' ),
						\Saldofest\Format::count( $mit_rechnung )
					) : '' ),
					// Befund G3-05: Der Satz nennt das Feld („Kleinunternehmer
					// seit“), der Link fuehrte aber an den Kopf eines langen
					// Reiters. `FixTargets` kennt jetzt auch die Felder der
					// E-Rechnung.
					'fix_url'  => FixTargets::einvoice_url( $einvoice_url, 'R7' ),
				);
			}
		}

		// R8 - intra-community supply without the buyer's VAT id (only when
		// such orders exist in the month). The same pass counts the tax-free
		// EU orders for G13, so there is one place that decides what "igL"
		// means rather than two that drift apart.
		$igl_count   = 0;
		$r18         = array();
		$r8          = array();
		$r23         = array();
		$feld40_leer = array();
		$g45         = array();
		foreach ( $orders as $order ) {
			$country = EuCountries::destination( $order );
			if ( ! EuCountries::is_eu_foreign( $country ) ) {
				continue;
			}

			/*
			 * LGP-0301-001 (mit -1011-008, -5156-012, -0425-001; Paket 3, [805]): Steuerfrei ins EU-Ausland bucht die
			 * Pipeline NUR mit dem Kennzeichen von WooCommerce (`LinePipeline::revenue_account()`). Hier stand „eine
			 * 0-%-Zeile ODER das Kennzeichen“ - und jede voll versteuerte OSS-Bestellung nach Oesterreich mit einem
			 * Versand ohne Steuer, einer Gebuehr oder einem Gutschein galt als innergemeinschaftliche Lieferung: R8 rot,
			 * „Nummer nachtragen“, fuer eine Buchung, die gar nicht stattfand. Eine Frage, eine Antwort - dieselbe wie
			 * die Kontenwahl.
			 */
			$ohne_steuer    = 0 === (int) $order['total_tax_cents'];
			$befreit        = true === ( $order['is_vat_exempt'] ?? false );
			$is_igl         = $befreit && $ohne_steuer;
			$kleinunternehm = self::kleinunternehmer_am( \Saldofest\Extf\Buchungstag::aus( $order ), $issuer );
			$leistung       = true === ( $order['nur_leistungen'] ?? false );
			$has_zero_line  = false;
			foreach ( (array) $order['tax_lines'] as $tax_line ) {
				if ( (float) $tax_line['rate_percent'] <= 0.0 ) {
					$has_zero_line = true;
				}
			}
			if ( $is_igl && ! $kleinunternehm ) {
				++$igl_count;
			}
			// G45 (Paket 4, LGP-0232-032, [835]): steuerfrei an ein EU-Unternehmen, nur Leistungen, und eine davon virtuell,
			// aber kein Download. Gebucht und berechnet wird sie mit Ort beim Kunden (§ 3a Abs. 2 UStG) - fuer eine
			// Eintrittskarte oder ein Seminar vor Ort in Deutschland ist das falsch (§ 3a Abs. 3 UStG).
			if ( $is_igl && ! $kleinunternehm && $leistung && true === ( $order['vor_ort_moeglich'] ?? false ) ) {
				$g45[] = (string) $order['order_number'];
			}
			// G41 (Paket 3, [824], [830]): Die Zeile traegt in Feld 40 die USt-IdNr. des Abnehmers - nur, wenn sie sich in
			// dessen Form bringen laesst (`UstId::feld40()`, dieselbe Frage wie die Zeilenleitung). Sonst bleibt das Feld
			// leer, und der Zusammenfassenden Meldung fehlt die Nummer. Ohne Nummer nennt R8 die Bestellung.
			if ( $is_igl && ! $kleinunternehm && null !== ( $order['buyer_vat_id'] ?? null )
				&& null === \Saldofest\Extf\UstId::feld40( (string) $order['buyer_vat_id'], $country ) ) {
				$feld40_leer[ (string) $order['order_number'] ] = (int) $order['woo_order_id'];
			}

			/*
			 * R23 (LGP-0221-010, Paket 3, [805]): Ein Kleinunternehmer bewirkt keine steuerfreie innergemeinschaftliche
			 * Lieferung - § 19 Abs. 1 Satz 2 UStG nimmt ihm § 4 Nr. 1 Buchst. b und § 6a. Setzt WooCommerce oder ein
			 * USt-IdNr.-Plugin trotzdem das Kennzeichen, buchte der Stapel still 8125 / Kz 41 / ZM. Rot, weil die
			 * Buchung falsch waere; der Ausweg ist das Kennzeichen in der Bestellung (`Admin\Steuerbefreiung`) - oder der
			 * Schalter, wenn die Regelung nicht mehr gilt. Gemeldet, nicht umgerechnet ([797]).
			 */
			if ( $is_igl && $kleinunternehm ) {
				$r23[] = array(
					'code'     => 'R23',
					'severity' => 'red',
					'text'     => sprintf(
						/* translators: 1: order number, 2: destination */
						__( 'Bestellung %1$s ist als steuerfreie Lieferung ins EU-Ausland (%2$s) gekennzeichnet, Sie nutzen aber die Kleinunternehmerregelung. Als Kleinunternehmer bewirken Sie keine steuerfreie innergemeinschaftliche Lieferung (§ 19 Abs. 1 Satz 2 UStG) — gebucht würde sie trotzdem so, mit Zusammenfassender Meldung. Entfernen Sie in der Bestellung das Häkchen bei „Steuerfreie innergemeinschaftliche Lieferung“; dann bucht sie als Ihr steuerfreier Umsatz. Gilt die Regelung nicht mehr, tragen Sie unter E-Rechnung „Regelbesteuerung ab“ ein.', 'saldofest' ),
						(string) $order['order_number'],
						EuCountries::gebiet_name( $country )
					),
					'fix_url'  => \Saldofest\Admin\OrderLinks::edit_path( (int) $order['woo_order_id'] ),
					'vorgang'  => self::vorgang( $order ),
				);
				continue;
			}

			/*
			 * R18 (Befunde D-2-013, P-6-003): die stille Fehlbuchung.
			 *
			 * `LinePipeline::revenue_account()` waehlt das igL-Konto NUR bei
			 * `is_vat_exempt === true`. Eine Bestellung ins EU-Ausland mit
			 * einer 0-%-Zeile, einer Kaeufer-USt-IdNr. und OHNE dieses
			 * Kennzeichen faellt durch bis zum Inlandskonto 0 % - und bis
			 * zum 21.09.2026 sagte das Plugin dazu kein Wort. R8 greift
			 * nicht: Die fragt nach einer FEHLENDEN Nummer, und hier ist
			 * eine da. Der Monat ging gruen an die Kanzlei, und in der
			 * Voranmeldung stand eine innergemeinschaftliche Lieferung als
			 * steuerfreier Inlandsumsatz - mit Folgen fuer die
			 * Zusammenfassende Meldung.
			 *
			 * WARUM DIE REGEL UND NICHT DIE KONTENWAHL. Die Kontenwahl steht
			 * zweimal im Baum - hier und im Dienst -, und beide muessen aus
			 * denselben Daten dieselbe Datei erzeugen (Blaupause 5.2,
			 * Golden-Tests). Einseitig anders zu buchen machte aus einem
			 * stillen Fehler zwei verschiedene Dateien. Die Regel haelt den
			 * Monat an; der Haendler setzt das Kennzeichen in WooCommerce,
			 * und danach buchen beide Seiten dasselbe.
			 *
			 * NICHT BEIM KLEINUNTERNEHMER (Befund P-6-004). Er rechnet
			 * ueberall ohne Steuer; sein EU-Geschaeftskunde gibt trotzdem
			 * eine USt-IdNr. an. Wuerde die Regel hier feuern, waere sein
			 * Monat gesperrt - und der Ausweg, den der Satz nennt, waere
			 * die FALSCHE Buchung: Das Kennzeichen schickte die Bestellung
			 * aufs igL-Konto, und ein Kleinunternehmer bewirkt keine
			 * innergemeinschaftliche Lieferung. Genau die Sackgasse, die
			 * Befund K-3 schon einmal gekostet hat. Der Stichtag zaehlt mit,
			 * wie bei R7: Eine Einstellung ohne Datum behauptet nichts ueber
			 * die Vergangenheit.
			 *
			 * Paket 3 ([805]): nur eine Bestellung OHNE Steuer. Eine versteuerte mit einer unversteuerten Zeile (Versand,
			 * Gebuehr) geht nicht „mit 0 %“ ins EU-Ausland - fuer sie fragt G19 (LGP-0301-001). Und der Ausweg steht in
			 * der Bestellung selbst (`Admin\Steuerbefreiung`, LGP-5151-008): WooCommerce bot dafuer kein Bedienelement.
			 * Bei einer Bestellung nur aus Leistungen sagt der Satz, was dann gebucht wird (LGP-7030-003).
			 */
			if ( $has_zero_line
				&& null !== ( $order['buyer_vat_id'] ?? null )
				&& self::eu_ohne_steuer_ohne_kennzeichen( $order, $issuer )
			) {
				$r18[] = array(
					'code'     => 'R18',
					'severity' => 'red',
					'text'     => $leistung
						? sprintf(
							/* translators: 1: order number, 2: destination */
							__( 'Bestellung %1$s geht mit 0 %% an ein Unternehmen im EU-Ausland (%2$s) — der Kunde hat eine Umsatzsteuer-Identifikationsnummer angegeben —, ist in WooCommerce aber nicht als steuerbefreit gekennzeichnet. Saldofest würde diese Leistung deshalb als steuerfreien Inlandsumsatz buchen statt als im Inland nicht steuerbare sonstige Leistung; in der Voranmeldung und in der Zusammenfassenden Meldung stünde sie falsch. Setzen Sie in der Bestellung das Häkchen bei „Steuerfreie innergemeinschaftliche Lieferung“, dann ist der Monat wieder buchbar.', 'saldofest' ),
							(string) $order['order_number'],
							EuCountries::gebiet_name( $country )
						)
						: sprintf(
							/* translators: 1: order number, 2: destination */
							__( 'Bestellung %1$s geht mit 0 %% ins EU-Ausland (%2$s) und der Kunde hat eine Umsatzsteuer-Identifikationsnummer angegeben — in WooCommerce ist die Bestellung aber nicht als steuerbefreit gekennzeichnet. Saldofest würde sie deshalb als steuerfreien Inlandsumsatz buchen statt als innergemeinschaftliche Lieferung; in der Voranmeldung und in der Zusammenfassenden Meldung stünde sie falsch. Setzen Sie in der Bestellung das Häkchen bei „Steuerfreie innergemeinschaftliche Lieferung“, dann ist der Monat wieder buchbar.', 'saldofest' ),
							(string) $order['order_number'],
							EuCountries::gebiet_name( $country )
						),
					'fix_url'  => \Saldofest\Admin\OrderLinks::edit_path( (int) $order['woo_order_id'] ),
					'vorgang'  => self::vorgang( $order ),
				);
			}
			// LGP-0425-001: nie beim Kleinunternehmer - fuer ihn hat R23 die Bestellung schon genannt.
			if ( $is_igl && null === ( $order['buyer_vat_id'] ?? null ) && $leistung ) {
				// LGP-7030-003: eine Leistung, keine Lieferung - sie bucht als nicht steuerbare sonstige Leistung (Kz 21).
				$r8[] = array(
					'code'     => 'R8',
					'severity' => 'red',
					'text'     => sprintf(
						/* translators: %s: order number */
						__( 'Bestellung %s ist als im Inland nicht steuerbare sonstige Leistung an ein Unternehmen im EU-Ausland gebucht, es fehlt aber die Umsatzsteuer-Identifikationsnummer des Kunden. Ohne sie ist nicht belegt, dass der Kunde Unternehmer ist. Öffnen Sie die Bestellung und tragen Sie die Nummer nach; liegt keine vor, ist die Leistung steuerpflichtig — entfernen Sie dann das Häkchen bei „Steuerfreie innergemeinschaftliche Lieferung“ und besprechen Sie den Fall mit Ihrer Kanzlei.', 'saldofest' ),
						(string) $order['order_number']
					),
					'fix_url'  => \Saldofest\Admin\OrderLinks::edit_path( (int) $order['woo_order_id'] ),
					'vorgang'  => self::vorgang( $order ),
				);
				continue;
			}
			if ( $is_igl && null === ( $order['buyer_vat_id'] ?? null ) ) {
				$r8[] = array(
					'code'     => 'R8',
					'severity' => 'red',
					// Befund G3-06: Der Satz endete nach „nicht belegt." - als
					// einziger der sechs Regeln, die eine Bestellung nennen
					// und auf sie verlinken (R3, R14, R15, R16, R18 enden alle
					// mit einer Handlung). Nachtragen, umbuchen oder die
					// Kanzlei fragen? Der Beheben-Knopf daneben rettete den
					// Weg, nicht die Entscheidung - und die zweite Haelfte ist
					// die wichtigere: Liegt keine Nummer vor, ist die
					// Lieferung steuerpflichtig, und dann ist der Weg NICHT
					// „Nummer nachtragen". Paket 3 ([805]): und der Weg dorthin
					// ist das Haekchen in der Bestellung. LGP-4112-002 ([823]):
					// Ein neues Fahrzeug ist auch ohne Nummer steuerfrei (§ 6a
					// Abs. 1 Satz 1 Nr. 2 Buchst. c UStG) - der Satz sagt, dass
					// Saldofest den Fall nicht abbildet, statt ihn zu versteuern.
					'text'     => sprintf(
						/* translators: %s: order number */
						__( 'Bestellung %s ist als steuerfreie innergemeinschaftliche Lieferung gebucht, es fehlt aber die Umsatzsteuer-Identifikationsnummer des Kunden. Ohne sie ist die Steuerbefreiung nicht belegt. Öffnen Sie die Bestellung und tragen Sie die Nummer nach; liegt keine vor, ist die Lieferung steuerpflichtig — entfernen Sie dann das Häkchen bei „Steuerfreie innergemeinschaftliche Lieferung“ und besprechen Sie den Fall mit Ihrer Kanzlei. Ein neues Fahrzeug an eine Privatperson ist auch ohne Nummer steuerfrei; diesen Fall bildet Saldofest nicht ab.', 'saldofest' ),
						(string) $order['order_number']
					),
					// Befund I-4: hand-built post.php links land on an error
					// page under HPOS, the default since WooCommerce 8.2.
					'fix_url'  => \Saldofest\Admin\OrderLinks::edit_path( (int) $order['woo_order_id'] ),
					'vorgang'  => self::vorgang( $order ),
				);
			}
		}

		$findings = array_merge( $findings, self::gedeckelt( $r23 ), self::gedeckelt( $r18 ), self::gedeckelt( $r8 ) );
		$g41      = self::ustid_form_finding( $feld40_leer );
		if ( null !== $g41 ) {
			$findings[] = $g41;
		}

		// G13 - the other half of Befund A5-3, seen before the first invoice
		// is refused: BR-IC-02 and BR-AE-02 want the SELLER's VAT id.
		// Paket 4 (LGP-0309-011): Here stood that without it the supply is not
		// tax-free at all under Paragraph 6a UStG - wrong: 6a names the
		// BUYER's number. The seller's own number is required by the invoice
		// rule (Paragraph 14a Abs. 3 UStG) and the recapitulative statement
		// (Paragraph 18a, Paragraph 4 Nr. 1 b UStG). Yellow, not red: an
		// e-invoice setting must never block the booking export - that is the
		// dead end K-3 was about. Only while the module issues; a shop that
		// has it switched off never filled the field.
		if ( $igl_count > 0 && \Saldofest\Invoice\InvoiceSettings::active()
			&& '' === trim( (string) ( \Saldofest\Invoice\InvoiceSettings::all()['issuer']['vat_id'] ?? '' ) ) ) {
			$findings[] = array(
				'code'     => 'G13',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: %d: number of tax-free EU orders in the month */
					_n(
						'Für %s Bestellung ist eine steuerfreie Lieferung in die EU gebucht, aber Ihre eigene Umsatzsteuer-Identifikationsnummer fehlt. Ohne sie ist die Steuerbefreiung nicht belegt, und Saldofest stellt zu dieser Bestellung keine Rechnung aus.',
						'Für %s Bestellungen ist eine steuerfreie Lieferung in die EU gebucht, aber Ihre eigene Umsatzsteuer-Identifikationsnummer fehlt. Ohne sie ist die Steuerbefreiung nicht belegt, und Saldofest stellt zu diesen Bestellungen keine Rechnung aus.',
						$igl_count,
						'saldofest'
					),
					\Saldofest\Format::count( $igl_count )
				),
				// Befund G3-05: dasselbe fuer das Feld „USt-IdNr.".
				'fix_url'  => FixTargets::einvoice_url( $einvoice_url, 'G13' ),
			);
		}

		// G45 (Paket 4, LGP-0232-032, LGP-0295-001, [835]): Leistungsort pruefen - die EU-Unternehmen von oben, und ins
		// Drittland jede Bestellung ohne Steuer nur aus Leistungen: Sie bucht als nicht steuerbar (Kz 45, Rechnung O), und
		// fuer eine Eintrittskarte nach Berlin ist auch das falsch.
		foreach ( $orders as $order ) {
			if ( true === ( $order['vor_ort_moeglich'] ?? false ) && 0 === (int) $order['total_tax_cents']
				&& EuCountries::is_third_country( EuCountries::destination( $order ) )
				&& ! self::kleinunternehmer_am( \Saldofest\Extf\Buchungstag::aus( $order ), $issuer ) ) {
				$g45[] = (string) $order['order_number'];
			}
		}
		if ( array() !== $g45 ) {
			$findings[] = array(
				'code'     => 'G45',
				'severity' => 'yellow',
				'text'     => sprintf(
					/* translators: 1: number of orders, 2: order numbers */
					_n(
						'%1$s Bestellung ohne Umsatzsteuer an einen Kunden im Ausland enthält einen Artikel, der virtuell, aber kein Download ist: %2$s. Der Buchungsstapel führt sie als Leistung, deren Ort beim Kunden liegt – ohne deutsche Umsatzsteuer. Für Leistungen vor Ort in Deutschland stimmt das nicht: Eintrittskarten, Seminare mit Anwesenheit, Übernachtungen, Bewirtung. Dafür schulden Sie deutsche Umsatzsteuer, und Ihr Shop muss sie berechnen. Prüfen Sie den Leistungsort, im Zweifel mit Ihrer Kanzlei.',
						'%1$s Bestellungen ohne Umsatzsteuer an Kunden im Ausland enthalten einen Artikel, der virtuell, aber kein Download ist: %2$s. Der Buchungsstapel führt sie als Leistungen, deren Ort beim Kunden liegt – ohne deutsche Umsatzsteuer. Für Leistungen vor Ort in Deutschland stimmt das nicht: Eintrittskarten, Seminare mit Anwesenheit, Übernachtungen, Bewirtung. Dafür schulden Sie deutsche Umsatzsteuer, und Ihr Shop muss sie berechnen. Prüfen Sie den Leistungsort, im Zweifel mit Ihrer Kanzlei.',
						count( $g45 ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $g45 ) ),
					self::nummern( $g45 )
				),
				'fix_url'  => null,
			);
		}

		// G6 - Leitweg-IDs with a wrong check digit (never blocking here; at
		// issuing time the same value stops the document, DECISIONS 43). A
		// buyer reference that does not even have the shape of a Leitweg-ID
		// is an ordinary business reference and no finding.
		// LGP-0416-012 ([818]): mit den Bestellungen - „Korrigieren Sie die Nummer in der Bestellung“ ohne zu sagen, in
		// welcher, war keine Handlung, die sich gehen liess.
		// Durchsicht Paket 4 ([836]): nur, wo die Pruefziffer die Rechnung wirklich anhaelt - die Pruefung gehoert zur
		// XRechnung (`XRechnungRules::check_buyer_reference()`). Ohne Rechnungsstellung oder ohne XRechnung sagte G6
		// „stellt keine Rechnung aus“, und die Rechnung entstand doch (oder nie, aus einem anderen Grund).
		$rechnung_haelt_an = \Saldofest\Invoice\InvoiceSettings::active()
			&& true === ( \Saldofest\Invoice\InvoiceSettings::all()['format']['xrechnung_for_public_buyers'] ?? false );
		$invalid_leitweg   = array();
		foreach ( $rechnung_haelt_an ? $orders : array() as $order ) {
			$leitweg = (string) ( $order['leitweg_id'] ?? '' );
			if ( '' === $leitweg || ! \Saldofest\Invoice\Cii\LeitwegId::looks_like( $leitweg ) ) {
				continue;
			}
			if ( ! \Saldofest\Invoice\Cii\LeitwegId::is_valid( $leitweg ) ) {
				$invalid_leitweg[ (string) $order['order_number'] ] = (int) $order['woo_order_id'];
			}
		}
		if ( array() !== $invalid_leitweg ) {
			$findings[] = array_merge(
				array(
					'code'     => 'G6',
					'severity' => 'yellow',
					'text'     => sprintf(
						/* translators: 1: number of orders with invalid Leitweg-ID, 2: order numbers */
						_n(
							'Bei %1$s Bestellung stimmt die Prüfziffer der Leitweg-ID nicht: %2$s. Für diese Bestellung stellt Saldofest keine Rechnung aus, bis die Nummer stimmt – die Behörde wiese sie zurück. Korrigieren Sie die Nummer in der Bestellung und wählen Sie danach „Erneut versuchen“.',
							'Bei %1$s Bestellungen stimmt die Prüfziffer der Leitweg-ID nicht: %2$s. Für diese Bestellungen stellt Saldofest keine Rechnung aus, bis die Nummer stimmt – die Behörde wiese sie zurück. Korrigieren Sie die Nummer in der Bestellung und wählen Sie danach „Erneut versuchen“.',
							count( $invalid_leitweg ),
							'saldofest'
						),
						\Saldofest\Format::count( count( $invalid_leitweg ) ),
						self::nummern( array_map( 'strval', array_keys( $invalid_leitweg ) ) )
					),
				),
				self::weg_zu( $invalid_leitweg, null )
			);
		}

		// G10 - domestic zero rate. Legal (§ 12 Abs. 3 UStG on photovoltaic
		// modules is exactly this), but far more often a tax class that was
		// assigned by mistake - and the invoice then carries category
		// "Nullsatz" for something that should be taxed. Never blocking: the
		// merchant knows their own products.
		//
		// LGP-0222-020 (Paket 3, [805]): nicht beim Kleinunternehmer - fuer ihn ist der Nullsatz der Normalfall, und G10
		// feuerte jeden Monat auf jede Inlandsbestellung.
		// LGP-0416-012 ([818]): mit den Bestellungen - eine falsch zugewiesene Steuerklasse findet der Haendler an der
		// Bestellung, nicht an einer Zahl.
		$domestic_zero = array();
		foreach ( $orders as $order ) {
			$country = EuCountries::destination( $order );
			if ( 'DE' !== $country && '' !== $country ) {
				continue;
			}
			if ( self::kleinunternehmer_am( \Saldofest\Extf\Buchungstag::aus( $order ), $issuer ) ) {
				continue;
			}
			// LGP-2368-002 ([823]): Eine Bestellung nur aus Versand hat keine Steuerklasse, die sich pruefen liesse - sie
			// nennt G38 mit ihrer Ursache.
			if ( self::ist_nur_versand( (array) $order, $issuer ) ) {
				continue;
			}
			foreach ( (array) $order['tax_lines'] as $tax_line ) {
				if ( (float) $tax_line['rate_percent'] <= 0.0 ) {
					$domestic_zero[ (string) $order['order_number'] ] = (int) $order['woo_order_id'];
					break;
				}
			}
		}
		if ( array() !== $domestic_zero ) {
				/*
				 * BEFUND R-092: EIN NULLSATZ, VIER RECHTSLAGEN - UND DER
				 * SATZ NANNTE EINE.
				 *
				 * Hier stand „Das ist zulässig — etwa bei
				 * Photovoltaikmodulen nach § 12 Abs. 3 UStG —, häufiger
				 * steckt aber eine versehentlich falsch zugewiesene
				 * Steuerklasse dahinter."
				 *
				 * Ein inlaendischer Nullsatz ist in VIER Lagen richtig:
				 * § 19 (Kleinunternehmer), § 12 Abs. 3 (Photovoltaik),
				 * § 4 (echte Befreiungen) und § 25a
				 * (Differenzbesteuerung - Gebrauchtware steht in
				 * WooCommerce genauso als 0 % da). Fuer einen
				 * Kleinunternehmer ist der Nullsatz der NORMALFALL, fuer
				 * einen Haendler mit Gebrauchtware auch: Beide lasen
				 * einen gelben Befund, der nach ihrer Lage gar nicht
				 * fragt, dazu die Behauptung, ein Versehen sei
				 * haeufiger - und hielten ein richtiges Ergebnis fuer
				 * einen Fehler.
				 *
				 * DER BILDSCHIRM NENNT DIE LAGE, DAS BLATT DEN
				 * PARAGRAFEN. Der Haendler erkennt sich an
				 * „Kleinunternehmer", nicht an „§ 19 UStG"; die Kanzlei
				 * zitiert den Paragrafen und findet ihn im Begleitblatt
				 * (`CompanionText::zero_rate_domestic_reason`, P-9-067),
				 * das fuer sie geschrieben ist. Vier Woerter statt vier
				 * Paragrafen - der Satz waechst dadurch um eine Zeile,
				 * nicht um einen Absatz.
				 *
				 * `NullsatzNenntAlleLagenTest` haelt Blatt und Bildschirm
				 * zusammen: Waechst der Katalog um eine fuenfte Lage,
				 * faellt die Probe.
				 */

			/*
			 * Paket 3 ([801], LGP-5156-009): Ein Geschenkgutschein ohne
			 * Steuer stand hier als 0-%-Umsatz, und der Satz nannte vier
			 * Lagen, aber nicht ihn. Ein erkannter Mehrzweck-Gutschein steht
			 * in keinem Eimer mehr und erreicht diese Regel nicht; einer, den
			 * Saldofest nicht erkennt, erreicht sie - also sagt der Satz,
			 * was dann zu tun ist.
			 */
			$findings[] = array_merge(
				array(
					'code'     => 'G10',
					'severity' => 'yellow',
					// LGP-0222-020: Der Schlusssatz ueber die Rechnung nur, wenn Saldofest Rechnungen ausstellt - ohne Modul
					// gibt es keine Saldofest-Rechnung, und der Satz stand trotzdem da.
					'text'     => \Saldofest\Invoice\InvoiceSettings::active()
						? sprintf(
							/* translators: 1: number of domestic orders with a zero-rated position, 2: order numbers */
							_n(
								'%1$s inländische Bestellung enthält Positionen mit 0 %% Umsatzsteuer: %2$s. Das ist in mehreren Lagen richtig — als Kleinunternehmer, bei Photovoltaik, bei einer echten Steuerbefreiung oder bei Differenzbesteuerung. Trifft nichts davon zu, ist meist eine Steuerklasse falsch zugewiesen. Ist eine der Positionen ein Geschenkgutschein, kennzeichnen Sie das Produkt als Mehrzweck-Gutschein — sein Verkauf ist kein Umsatz und bucht dann auf das Gutscheinkonto. Wofür der Nullsatz einer Steuerklasse steht – echter Nullsatz, Steuerbefreiung oder § 13b –, legen Sie unter E-Rechnung fest; die Rechnung nennt dann den Grund. Differenzbesteuerte Artikel erkennt Saldofest selbst.',
								'%1$s inländische Bestellungen enthalten Positionen mit 0 %% Umsatzsteuer: %2$s. Das ist in mehreren Lagen richtig — als Kleinunternehmer, bei Photovoltaik, bei einer echten Steuerbefreiung oder bei Differenzbesteuerung. Trifft nichts davon zu, ist meist eine Steuerklasse falsch zugewiesen. Ist eine der Positionen ein Geschenkgutschein, kennzeichnen Sie das Produkt als Mehrzweck-Gutschein — sein Verkauf ist kein Umsatz und bucht dann auf das Gutscheinkonto. Wofür der Nullsatz einer Steuerklasse steht – echter Nullsatz, Steuerbefreiung oder § 13b –, legen Sie unter E-Rechnung fest; die Rechnung nennt dann den Grund. Differenzbesteuerte Artikel erkennt Saldofest selbst.',
								count( $domestic_zero ),
								'saldofest'
							),
							\Saldofest\Format::count( count( $domestic_zero ) ),
							self::nummern( array_map( 'strval', array_keys( $domestic_zero ) ) )
						)
						: sprintf(
							/* translators: 1: number of domestic orders with a zero-rated position, 2: order numbers */
							_n(
								'%1$s inländische Bestellung enthält Positionen mit 0 %% Umsatzsteuer: %2$s. Das ist in mehreren Lagen richtig — als Kleinunternehmer, bei Photovoltaik, bei einer echten Steuerbefreiung oder bei Differenzbesteuerung. Trifft nichts davon zu, ist meist eine Steuerklasse falsch zugewiesen. Ist eine der Positionen ein Geschenkgutschein, kennzeichnen Sie das Produkt als Mehrzweck-Gutschein — sein Verkauf ist kein Umsatz und bucht dann auf das Gutscheinkonto.',
								'%1$s inländische Bestellungen enthalten Positionen mit 0 %% Umsatzsteuer: %2$s. Das ist in mehreren Lagen richtig — als Kleinunternehmer, bei Photovoltaik, bei einer echten Steuerbefreiung oder bei Differenzbesteuerung. Trifft nichts davon zu, ist meist eine Steuerklasse falsch zugewiesen. Ist eine der Positionen ein Geschenkgutschein, kennzeichnen Sie das Produkt als Mehrzweck-Gutschein — sein Verkauf ist kein Umsatz und bucht dann auf das Gutscheinkonto.',
								count( $domestic_zero ),
								'saldofest'
							),
							\Saldofest\Format::count( count( $domestic_zero ) ),
							self::nummern( array_map( 'strval', array_keys( $domestic_zero ) ) )
						),
				),
				self::weg_zu( $domestic_zero, null )
			);
		}

		// C6-16: Die Pruefung selbst konnte nicht laufen - das ist etwas
		// anderes als "kein Konflikt", und es steht als solches da.
		if ( \Saldofest\Invoice\ConflictDetection::unavailable() ) {
			$findings[] = array(
				'code'     => 'G7',
				'severity' => 'yellow',
				'text'     => __( 'Die Prüfung auf andere Rechnungs-Plugins konnte nicht laufen: Die mitgelieferte Erkennungsliste fehlt in dieser Installation. Installieren Sie Saldofest neu; bis dahin prüfen Sie bitte selbst, ob ein zweites Plugin Rechnungsnummern vergibt.', 'saldofest' ),
				'fix_url'  => FixTargets::einvoice_url( $einvoice_url, 'G7' ),
			);
		}

		// G7 - another invoicing plugin appeared while Saldofest issues.
		// Paket 4 (Zweig kundentuer, Durchsicht): Haengt es seine Rechnung selbst an Kundenmails, haelt F-E05 Saldofests
		// Rechnungen an - der Satz sagt es, statt nur zur Pruefung der Nummern zu raten.
		$anhaengend = \Saldofest\Invoice\ConflictDetection::anhaengende();
		foreach ( \Saldofest\Invoice\ConflictDetection::g7_findings() as $kennung => $name ) {
			$findings[] = array(
				'code'     => 'G7',
				'severity' => 'yellow',
				'text'     => isset( $anhaengend[ (string) $kennung ] )
					? sprintf(
						/* translators: %s: plugin display name */
						__( '%s hängt selbst Rechnungen an Ihre Kundenmails. Saldofest hält seine Rechnungen deshalb an (F-E05), sonst bekäme Ihre Kundschaft zwei. Schalten Sie dort die Rechnung als Mailanhang ab – oder die Rechnungsstellung in Saldofest, wenn das andere Plugin weiter Ihre Rechnungen stellen soll.', 'saldofest' ),
						(string) $name
					)
					: sprintf(
						/* translators: %s: plugin display name */
						__( '%s kann ebenfalls Rechnungen ausstellen. Prüfen Sie, dass dort keine zweiten Rechnungsnummern vergeben werden.', 'saldofest' ),
						(string) $name
					),
				'fix_url'  => FixTargets::einvoice_url( $einvoice_url, 'G7' ),
			);
		}

		return $findings;
	}

	/**
	 * The settings link for a finding, with the anchor of the field it is
	 * actually about (Befund K-3).
	 *
	 * A red finding whose link lands on a page that does not contain the
	 * demanded input is a dead end, and four of them existed. FixTargets is
	 * the map, and a test walks every code the pipeline can throw against
	 * the fields the form renders - so a new rule without a field fails the
	 * suite instead of the customer.
	 *
	 * Paket 3 (LGP-6011-009): mit den Tatsachen des Befunds, damit ein
	 * fehlender Satz und eine fehlende Zahlart auf IHRE Zeile zeigen und nicht
	 * auf die erste der Tabelle.
	 *
	 * @param string               $settings_url Base URL of the settings tab.
	 * @param string               $code         Pipeline finding code.
	 * @param array<string, mixed> $context      Tatsachen des Befunds (`sf_context`).
	 */
	private static function fix_url( string $settings_url, string $code, array $context = array() ): string {
		$anchor = FixTargets::anchor( $code, $context );
		return null === $anchor ? $settings_url : $settings_url . '#' . $anchor;
	}
}
