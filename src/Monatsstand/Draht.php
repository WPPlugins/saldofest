<?php
/**
 * Der Monatsstand auf dem Draht (Paket 2, Schritt 5.5, Bauplan E1, E2, E4, DECISIONS [766]).
 *
 * NDJSON, UTF-8, `\n`, eine Zeile je Satz, jeder Satz ein Objekt mit `t` als erstem Schluessel. Reihenfolge fest:
 * `lauf`, `kopf`, `zeile`*, `zahlung`*, `fremdwaehrung`*, `datenfehler`*, `pruefliste`*, `blatt`, `schluss`.
 *
 * - `lauf` - zu keinem Digest: Kennung und Stichzeit des Laufs, wann diese Datei entstand, Site, Adressschluessel der
 *   Installation, die Fassungen und die Rechenfassung. Eine neue Fassung, die denselben Stand rechnet, aendert keinen
 *   Digest.
 * - `kopf` - nur, was gerechnet wurde: Schema-Fassung, Monat, die Einstellungen zur Stichzeit (wie sie zum Dienst reisen,
 *   `SettingsPush::wire_settings()`), die Freigaben des Monats.
 * - `zeile` - nur bei `gebucht`: die Buchungswerte (`b`) genau wie `BookingLine`, ohne Belegbild-GUID; die Herkunft; der
 *   Sortierschluessel; der Schluessel, unter dem der Dienst das Bild der Rechnung haelt (`bild`, die Rechnungsnummer).
 * - `zahlung` - seit Schritt 6.1 ([773]): je Bestellung des Monats und je Elternteil einer Erstattung des Monats, was
 *   der Dienst braucht, um eine Bewegung beim Anbieter an sie zu binden (Kennung, Nummer, Schluesselmarke, Status,
 *   Zahlart, Transaktion, Anbieter-Verweise, Brutto, Waehrung) und die Erstattungen des Monats daran. Keine Buchung.
 * - `fremdwaehrung` - seit Schritt 6.1 ([773], F1): was der Stand in fremder Waehrung nicht bucht - jede Bestellung
 *   des Monats und jede Erstattung einer solchen, aus welchem Monat die Bestellung auch stammt.
 * - `datenfehler` - seit Paket 3 ([812]): was der Stand wegen eines Datenfehlers im Shop nicht bucht - jede Bestellung
 *   des Monats in Euro, die eine Regel aus `Checks\Datenfehler::REGELN` verletzt, und jede Erstattung einer solchen,
 *   mit der Regel, unter der sie auf dem Begleitblatt steht. Die Regel haelt den Monat an, bis er bewusst ohne sie
 *   freigegeben ist.
 * - `pruefliste` - je Fund einer: Code, Schwere, Satz, Verweis relativ zur Verwaltung.
 * - `blatt` - der Erloesteil des Begleitblatts; fehlt nur, wenn der Lauf an einem Vorgang scheiterte.
 * - `schluss` - Ergebnis, Zeilenzahl, Summen je Konto, beide Digests (`Pruefsumme`).
 *
 * IMMER DIESELBEN BYTES: ein Encoder mit festen Schaltern; keine Gleitkommazahl (ein Satz ist Text: `satz()` fuer die
 * Einstellungen und das Blatt, das DATEV-Feld 41 fuer `eu_rate`); nichts live Gelesenes ausser im `lauf` - alles kommt aus
 * den Tabellen des fertigen Laufs, Kopf und Fassungen aus dem Stand zur Stichzeit. Kein Steuerzeichen in einem Feld (der
 * Dienst weist es ab): Freitexte gehen durch `text()`, und `zeile()` wirft, wenn trotzdem eines ankommt.
 *
 * Der Durchgang (`stand()`) rechnet die Digests einmal je Lauf und legt sie als Teil `D` ab - samt der Zeilen `lauf` und
 * `schluss` und der Stellen, an denen die Teile beginnen. `teil()` erzeugt einen Teil ab seiner ersten Zeile.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\CompanionSheet;
use Saldofest\Extf\Cp1252;
use Saldofest\Extf\TextRules;

/**
 * Bauen, kodieren, durchgehen, teilen.
 */
final class Draht {

	/** Die Schema-Fassung im `kopf`. */
	public const SCHEMA = 1;

	/** Bis zu dieser Groesse waechst ein Teil (Bauplan E4: Ziel 1 MiB). */
	public const TEIL_ZIEL = 1048576;

	/** Vertrag mit dem Dienst: hoechstens so gross ist ein Teil. */
	public const TEIL_HOECHSTENS = 4194304;

	/** Vertrag mit dem Dienst: hoechstens so lang ist eine Zeile. */
	public const ZEILE_HOECHSTENS = 65536;

	/**
	 * Die Buchungswerte einer Zeile, in der Reihenfolge des Buchungs-Digests (`fixtures/sync/monatsstand-felder.json`).
	 *
	 * Paket 3 ([824]): die USt-IdNr. in Feld 40 einer Zeile fuer die Zusammenfassende Meldung (LGP-0286-008) und die drei
	 * Beleginfo-Werte (LGP-0221-011, LGP-0400-002) - der Dienst schreibt sie, also gehoeren sie zur Buchung.
	 */
	public const FELDER = array( 'amount_cents', 'debit_credit', 'account', 'contra_account', 'bu_key', 'document_day', 'document_month', 'belegfeld1', 'text', 'eu_country', 'eu_rate', 'eu_vat_id', 'order_ref', 'invoice_date', 'transaction_id' );

	/** Die Ergebnisse eines Monatsstands. */
	public const ERGEBNISSE = array( 'gebucht', 'leer', 'blockiert', 'stoerung' );

	/** Steuerzeichen: C0, DEL und C1 - wie `BookingText`. */
	private const STEUERZEICHEN = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u';

	// ---------------------------------------------------------------- Bausteine, rein.

	/**
	 * Woher eine Buchungszeile kommt.
	 *
	 * @param string $art        `bestellung` oder `erstattung`.
	 * @param int    $kennung    Kennung des Vorgangs.
	 * @param int    $bestellung Kennung der Bestellung (bei einer Erstattung: ihre Elternbestellung).
	 * @param string $nummer     Bestellnummer, wie der Shop sie zeigt.
	 * @return array{art: string, kennung: int, bestellung: int, nummer: string}
	 */
	public static function herkunft( string $art, int $kennung, int $bestellung, string $nummer ): array {
		return array(
			'art'        => $art,
			'kennung'    => $kennung,
			'bestellung' => $bestellung,
			'nummer'     => $nummer,
		);
	}

	/**
	 * Ein Freitext ohne Steuerzeichen und in gueltigem UTF-8: Ungueltiges wird U+FFFD (wie `BookingText`), ein
	 * Steuerzeichen ebenso - sichtbar, statt still zu verschwinden.
	 *
	 * @param string $roh Text.
	 */
	public static function text( string $roh ): string {
		$text = mb_check_encoding( $roh, 'UTF-8' ) ? $roh : Cp1252::scrub( $roh );
		return (string) preg_replace( self::STEUERZEICHEN, "\u{FFFD}", $text );
	}

	/**
	 * Ein Steuersatz als Text: so viele Stellen wie das Begleitblatt (`CompanionSheet::format_rate()`, zwei bis vier),
	 * mit Punkt. Was sich so nicht ohne Verlust schreiben laesst, wirft.
	 *
	 * @param float $satz Satz in Prozent.
	 *
	 * @throws \InvalidArgumentException Wenn der Text den Satz nicht traegt.
	 */
	public static function satz( float $satz ): string {
		$text = str_replace( ',', '.', CompanionSheet::format_rate( $satz ) );
		if ( abs( (float) $text - $satz ) > 1e-9 ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler und das Ereignisprotokoll, nie fuer einen Bildschirm (Befund 6-6); der Wert ist ein Satz, eine Zahl oder ein Feldname des Monatsstands.
			throw new \InvalidArgumentException( "Month state: rate {$satz} does not fit four decimals." );
		}
		return $text;
	}

	/**
	 * Feld 41 als Text: genau die zwei Nachkommastellen, die der DATEV-Schreiber schreibt, mit Punkt.
	 *
	 * @param float $satz EU-Steuersatz in Prozent.
	 */
	public static function eu_satz( float $satz ): string {
		$hundertstel = TextRules::round_half_away_from_zero( $satz * 100 );
		return intdiv( $hundertstel, 100 ) . '.' . sprintf( '%02d', $hundertstel % 100 );
	}

	/**
	 * Die Buchungswerte einer gespeicherten Zeile, in der Reihenfolge von `FELDER` - ohne Belegbild-GUID.
	 *
	 * @param array<string, mixed> $zeile `get_object_vars()` einer `BookingLine`.
	 * @return array<string, int|string|null>
	 */
	public static function b( array $zeile ): array {
		return array(
			'amount_cents'   => (int) $zeile['amount_cents'],
			'debit_credit'   => (string) $zeile['debit_credit'],
			'account'        => (int) $zeile['account'],
			'contra_account' => (int) $zeile['contra_account'],
			'bu_key'         => isset( $zeile['bu_key'] ) ? (string) $zeile['bu_key'] : null,
			'document_day'   => (int) $zeile['document_day'],
			'document_month' => (int) $zeile['document_month'],
			'belegfeld1'     => (string) $zeile['belegfeld1'],
			'text'           => (string) $zeile['text'],
			'eu_country'     => isset( $zeile['eu_country'] ) ? (string) $zeile['eu_country'] : null,
			'eu_rate'        => isset( $zeile['eu_rate'] ) ? self::eu_satz( (float) $zeile['eu_rate'] ) : null,
			'eu_vat_id'      => isset( $zeile['eu_vat_id'] ) ? (string) $zeile['eu_vat_id'] : null,
			'order_ref'      => isset( $zeile['order_ref'] ) ? self::text( (string) $zeile['order_ref'] ) : null,
			'invoice_date'   => isset( $zeile['invoice_date'] ) ? (string) $zeile['invoice_date'] : null,
			'transaction_id' => isset( $zeile['transaction_id'] ) ? self::text( (string) $zeile['transaction_id'] ) : null,
		);
	}

	/**
	 * Ein Wert ohne Gleitkommazahl und ohne Steuerzeichen: Saetze werden Text (`satz()`), Freitexte gehen durch `text()`.
	 *
	 * @param mixed $wert Wert.
	 * @return mixed
	 */
	public static function ohne_gleitkomma( $wert ) {
		if ( is_float( $wert ) ) {
			return self::satz( $wert );
		}
		if ( is_string( $wert ) ) {
			return self::text( $wert );
		}
		if ( is_array( $wert ) ) {
			return array_map( array( self::class, 'ohne_gleitkomma' ), $wert );
		}
		return $wert;
	}

	/**
	 * Der Kopf zur Stichzeit: die Einstellungen, wie sie zum Dienst reisen. `freigaben` bleibt leer (Paket 2, Schritt
	 * 6.5; [773] F1): Eine lokale Freigabe oeffnet nur den lokalen Export und aendert den Stand nicht - im Dienst gilt
	 * seine eigene, gebunden an ihre Lage.
	 *
	 * @return array{einstellungen: array<string, mixed>|null, freigaben: array<int, string>}
	 */
	public static function kopf_daten(): array {
		return array(
			'einstellungen' => self::ohne_gleitkomma( \Saldofest\Sync\SettingsPush::wire_settings() ),
			'freigaben'     => array(),
		);
	}

	/**
	 * Die Fassungen zur Stichzeit.
	 *
	 * @return array<string, int|string> Fassungen von Plugin, WooCommerce, WP und PHP, und die Rechenfassung.
	 */
	public static function umgebung_daten(): array {
		$wordpress = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '';
		return array(
			'plugin'        => defined( 'SALDOFEST_VERSION' ) ? (string) constant( 'SALDOFEST_VERSION' ) : '',
			'woocommerce'   => defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : '',
			'wordpress'     => $wordpress,
			'php'           => PHP_VERSION,
			'rechenfassung' => Monatsstand::RECHENFASSUNG,
		);
	}

	/**
	 * Satz `lauf`.
	 *
	 * @param array<string, mixed> $lauf         Zeile des Laufs.
	 * @param array<string, mixed> $umgebung     Fassungen zur Stichzeit.
	 * @param string|null          $site         Die Site, fuer die die Installation verbunden ist.
	 * @param string|null          $installation Adressschluessel der Installation.
	 * @param int                  $erstellt     Wann diese Datei entstand (Unixzeit).
	 * @return array<string, mixed>
	 */
	public static function satz_lauf( array $lauf, array $umgebung, ?string $site, ?string $installation, int $erstellt ): array {
		return array(
			't'             => 'lauf',
			'lauf'          => (string) $lauf['lauf_id'],
			't0'            => self::zeit( (int) strtotime( (string) $lauf['t0'] . ' UTC' ) ),
			'erstellt'      => self::zeit( $erstellt ),
			'site'          => $site,
			'installation'  => $installation,
			'plugin'        => (string) ( $umgebung['plugin'] ?? '' ),
			'woocommerce'   => (string) ( $umgebung['woocommerce'] ?? '' ),
			'wordpress'     => (string) ( $umgebung['wordpress'] ?? '' ),
			'php'           => (string) ( $umgebung['php'] ?? '' ),
			'rechenfassung' => (int) ( $umgebung['rechenfassung'] ?? 0 ),
		);
	}

	/**
	 * Satz `kopf`.
	 *
	 * @param string               $period JJJJ-MM.
	 * @param array<string, mixed> $kopf   Kopf zur Stichzeit (`kopf_daten()`).
	 * @return array<string, mixed>
	 */
	public static function satz_kopf( string $period, array $kopf ): array {
		return array(
			't'             => 'kopf',
			'schema'        => self::SCHEMA,
			'monat'         => $period,
			'einstellungen' => $kopf['einstellungen'] ?? null,
			'freigaben'     => array_values( (array) ( $kopf['freigaben'] ?? array() ) ),
		);
	}

	/**
	 * Satz `zeile`.
	 *
	 * @param string                                                                          $schluessel Sortierschluessel.
	 * @param array{b: array<string, mixed>, h: array<string, int|string>, bild: string|null} $roh        Gespeicherte Zeile (`Lauf::zeilen_roh()`).
	 * @return array<string, mixed>
	 */
	public static function satz_zeile( string $schluessel, array $roh ): array {
		return array(
			't'          => 'zeile',
			'b'          => self::b( $roh['b'] ),
			'herkunft'   => array(
				'art'        => (string) $roh['h']['art'],
				'kennung'    => (int) $roh['h']['kennung'],
				'bestellung' => (int) $roh['h']['bestellung'],
				'nummer'     => self::text( (string) $roh['h']['nummer'] ),
			),
			'schluessel' => $schluessel,
			'bild'       => null === $roh['bild'] ? null : self::text( $roh['bild'] ),
		);
	}

	/**
	 * Die Zahlung einer Bestellung aus ihrer Momentaufnahme - was Phase O und Phase R im Teil ablegen (Schritt 6.1).
	 *
	 * @param array<string, mixed> $snapshot Momentaufnahme (`OrderSnapshots::order_snapshot()`).
	 * @param string|null          $marke    Schluesselmarke, null ohne Schluessel oder `order_key`.
	 * @param bool                 $im_monat Ob die Bestellung in diesem Monat angelegt wurde.
	 * @param bool                 $bucht    Ob der Stand sie in diesem Monat bucht - nach der Regel des Plugins, nicht nach
	 *                                       dem Namen ihres Status.
	 * @return array<string, mixed>
	 */
	public static function zahlung_daten( array $snapshot, ?string $marke, bool $im_monat, bool $bucht = false ): array {
		return array(
			'kennung'        => (int) $snapshot['woo_order_id'],
			'nummer'         => (string) $snapshot['order_number'],
			'marke'          => $marke,
			'status'         => (string) $snapshot['status'],
			'im_monat'       => $im_monat,
			'bucht'          => $bucht,
			'zahlart'        => (string) $snapshot['payment_method'],
			'transaction_id' => (string) $snapshot['transaction_id'],
			'psp_refs'       => (array) $snapshot['psp_refs'],
			'brutto'         => (int) $snapshot['total_cents'],
			'waehrung'       => (string) $snapshot['currency'],
		);
	}

	/**
	 * Satz `zahlung`.
	 *
	 * @param array<string, mixed>                                        $z            Aus `zahlung_daten()`.
	 * @param array<int, array{kennung: int, betrag: int, datum: string}> $erstattungen Die Erstattungen des Monats daran.
	 * @return array<string, mixed>
	 */
	public static function satz_zahlung( array $z, array $erstattungen ): array {
		$refs = array();
		foreach ( (array) $z['psp_refs'] as $feld => $wert ) {
			$refs[ self::text( (string) $feld ) ] = self::text( (string) $wert );
		}
		return array(
			't'              => 'zahlung',
			'kennung'        => (int) $z['kennung'],
			'nummer'         => self::text( (string) $z['nummer'] ),
			'marke'          => null === $z['marke'] ? null : (string) $z['marke'],
			'status'         => self::text( (string) $z['status'] ),
			'im_monat'       => (bool) $z['im_monat'],

			/*
			 * Ob der Stand die Bestellung bucht. Der Dienst las das aus dem Namen des
			 * Status (`isBookable`) - eine bezahlte Bestellung in „Versendet“ bucht, fehlte dort aber in Umsatz je
			 * Zahlart, im Anbieterumfang von R12 und in den Saetzen zu schwebenden Zahlungen; ebenso eine stornierte, die in
			 * einem veroeffentlichten Lauf gebucht blieb.
			 */
			'bucht'          => (bool) ( $z['bucht'] ?? false ),
			'zahlart'        => self::text( (string) $z['zahlart'] ),
			'transaction_id' => self::text( (string) $z['transaction_id'] ),
			'psp_refs'       => $refs,
			'brutto'         => (int) $z['brutto'],
			'waehrung'       => (string) $z['waehrung'],
			'erstattungen'   => array_values(
				array_map(
					static fn( array $e ): array => array(
						'kennung' => (int) $e['kennung'],
						'betrag'  => (int) $e['betrag'],
						'datum'   => self::zeit( (int) strtotime( (string) $e['datum'] ) ),
					),
					$erstattungen
				)
			),
		);
	}

	/**
	 * Satz `fremdwaehrung`.
	 *
	 * @param array{art: string, kennung: int, bestellung: int, nummer: string, waehrung: string, betrag: int, datum: string, monat: string} $f Was nicht gebucht wird.
	 * @return array<string, mixed>
	 */
	public static function satz_fremdwaehrung( array $f ): array {
		return array(
			't'          => 'fremdwaehrung',
			'art'        => (string) $f['art'],
			'kennung'    => (int) $f['kennung'],
			'bestellung' => (int) $f['bestellung'],
			'nummer'     => self::text( (string) $f['nummer'] ),
			'waehrung'   => (string) $f['waehrung'],
			'betrag'     => (int) $f['betrag'],
			'datum'      => self::zeit( (int) strtotime( (string) $f['datum'] ) ),
			'monat'      => (string) $f['monat'],
		);
	}

	/**
	 * Satz `datenfehler` (Paket 3, [812]).
	 *
	 * @param array{art: string, kennung: int, bestellung: int, nummer: string, regel: string, betrag: int, datum: string, monat: string} $d Was wegen eines Datenfehlers nicht gebucht wird.
	 * @return array<string, mixed>
	 */
	public static function satz_datenfehler( array $d ): array {
		return array(
			't'          => 'datenfehler',
			'art'        => (string) $d['art'],
			'kennung'    => (int) $d['kennung'],
			'bestellung' => (int) $d['bestellung'],
			'nummer'     => self::text( (string) $d['nummer'] ),
			'regel'      => (string) $d['regel'],
			'betrag'     => (int) $d['betrag'],
			'datum'      => self::zeit( (int) strtotime( (string) $d['datum'] ) ),
			'monat'      => (string) $d['monat'],
		);
	}

	/**
	 * Satz `pruefliste` - ein Fund.
	 *
	 * @param array<string, mixed> $befund Fund der Pruefliste.
	 * @return array<string, mixed>
	 */
	public static function satz_pruefliste( array $befund ): array {
		$satz = array(
			't'            => 'pruefliste',
			'code'         => self::text( (string) $befund['code'] ),
			'schwere'      => self::text( (string) $befund['severity'] ),
			'text'         => self::text( (string) $befund['text'] ),
			'verweis'      => isset( $befund['fix_url'] ) ? self::text( (string) $befund['fix_url'] ) : null,
			'verweis_text' => isset( $befund['fix_label'] ) ? self::text( (string) $befund['fix_label'] ) : null,
		);

		/*
		 * Paket 3 ([823], [828], LGP-0301-011): Hinter den ersten fuenf Bestellungen einer Regel traegt die Sammelzeile die
		 * uebrigen (`Checklist::gedeckelt()`), und der Export-Reiter klappt sie auf. Der Dienst zeigte nur den Satz - dieser
		 * Satz nahm die Liste nicht mit. Jetzt reisen die Nummern, nur an der Sammelzeile (die Schluessel fehlen sonst,
		 * damit jeder andere Satz dieselben Bytes behaelt), und hoechstens so viele, wie eine Zeile des Drahts traegt.
		 */
		$weitere = self::weitere( (array) ( $befund['weitere'] ?? array() ) );
		if ( array() !== $weitere['nummern'] ) {
			$satz['weitere']        = $weitere['nummern'];
			$satz['weitere_anzahl'] = $weitere['anzahl'];
		}
		return $satz;
	}

	/** Hoechstens so viele Nummern der Sammelzeile reisen (der Dienst nennt den Rest als Zahl). */
	public const WEITERE_HOECHSTENS = 1000;

	/** Hoechstens so viele Bytes nehmen sie ein - die Zeile darf 64 KiB nicht ueberschreiten (`ZEILE_HOECHSTENS`). */
	public const WEITERE_BYTES = 40000;

	/**
	 * Die Nummern hinter der Sammelzeile, wie sie reisen: als Text, in der Reihenfolge der Pruefliste, gekappt nach Zahl und
	 * Bytes - und wie viele es insgesamt sind.
	 *
	 * @param array<int, mixed> $vorgaenge Die Eintraege `weitere` der Sammelzeile (je `nummer` und `kennung`).
	 * @return array{nummern: array<int, string>, anzahl: int}
	 */
	public static function weitere( array $vorgaenge ): array {
		$nummern = array();
		$anzahl  = 0;
		$bytes   = 0;
		$voll    = false;
		foreach ( $vorgaenge as $vorgang ) {
			$nummer = self::text( (string) ( is_array( $vorgang ) ? ( $vorgang['nummer'] ?? '' ) : '' ) );
			if ( '' === $nummer ) {
				continue;
			}
			++$anzahl;
			// Gemessen wie `zeile()` kodiert: die Nummer als JSON-Text und ein Komma.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- dieselben Schalter wie `zeile()`; die Nummer ist schon sauber (`text()`).
			$laenge = strlen( (string) json_encode( $nummer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) + 1;
			// Die ersten, in der Reihenfolge der Pruefliste: Passt eine nicht mehr, kommt keine spaetere nach.
			$voll = $voll || count( $nummern ) >= self::WEITERE_HOECHSTENS || $bytes + $laenge > self::WEITERE_BYTES;
			if ( ! $voll ) {
				$nummern[] = $nummer;
				$bytes    += $laenge;
			}
		}
		return array(
			'nummern' => $nummern,
			'anzahl'  => $anzahl,
		);
	}

	/**
	 * Satz `blatt` - der Erloesteil des Begleitblatts aus dem Ergebnis der Zusammenfuehrung.
	 *
	 * @param array<string, mixed> $e Teil E.
	 * @return array<string, mixed>
	 */
	public static function satz_blatt( array $e ): array {
		$je_satz = array();
		foreach ( (array) $e['je_satz'] as $label => $brutto ) {
			$je_satz[] = array(
				'satz'   => self::satz_aus_label( (string) $label ),
				'brutto' => (int) $brutto,
			);
		}
		$rundung = array();
		foreach ( (array) ( $e['rundung'] ?? array() ) as $ausgleich ) {
			$rundung[] = array(
				'nummer' => self::text( (string) $ausgleich['order_number'] ),
				'delta'  => (int) $ausgleich['delta'],
				'quelle' => 'order' === $ausgleich['source'] ? 'bestellung' : 'erstattung',
			);
		}
		// Paket 3 ([797] 2, [811], LGP-5156-001): je Satz Brutto, die Steuer, wie DATEV sie aus den Zeilen rechnet, und die
		// Steuer der Bestellungen - gerechnet in `SteuerJeSatz`, gedruckt von beiden Blaettern. Ein Teil E von vorher hat
		// keine: dann eine leere Liste, und das Blatt zeigt keine Zeile.
		$steuer = array();
		foreach ( (array) ( $e['steuer_je_satz'] ?? array() ) as $eintrag ) {
			$steuer[] = array(
				'satz'         => (string) $eintrag['satz'],
				'brutto'       => (int) $eintrag['brutto'],
				'steuer_datev' => (int) $eintrag['steuer_datev'],
				'steuer_shop'  => (int) $eintrag['steuer_shop'],
			);
		}
		// Paket 3 (LGP-0206-009, LGP-0223-009, LGP-0428-008, [824]): je Erloeskonto - bei OSS je Land und Satz - Umsatz,
		// Erstattungen und die Steuer, wie DATEV sie rechnet; gerechnet in `ErloeseJeKonto`, gedruckt von beiden Blaettern.
		$erloese = array();
		foreach ( (array) ( $e['erloese_je_konto'] ?? array() ) as $eintrag ) {
			$erloese[] = array(
				'konto'        => (int) $eintrag['konto'],
				'land'         => null === $eintrag['land'] ? null : (string) $eintrag['land'],
				'satz'         => null === $eintrag['satz'] ? null : (string) $eintrag['satz'],
				'umsatz'       => (int) $eintrag['umsatz'],
				'erstattungen' => (int) $eintrag['erstattungen'],
				'steuer'       => (int) $eintrag['steuer'],
			);
		}
		return array(
			't'                          => 'blatt',
			'bestellungen'               => (int) $e['bestellungen'],
			'brutto'                     => (int) $e['summe_brutto'],
			'je_satz'                    => $je_satz,
			'erstattungen'               => (int) $e['erstattungen'],
			'erstattungssumme'           => (int) $e['erstattungssumme'],
			'rundung'                    => $rundung,
			'ausgenommen'                => array_values( array_map( static fn( $n ): string => self::text( (string) $n ), (array) $e['ausgenommen'] ) ),
			// Schritt 6.7 (C2-05, D-2-017): zwei Zahlen fuer das Blatt des Dienstes.
			'erstattungen_nicht_gebucht' => (int) ( $e['erstattungen_nicht_gebucht'] ?? 0 ),
			'nordirland'                 => (int) ( $e['nordirland'] ?? 0 ),
			// Paket 3 (LGP-0222-017, [805]): Bestellungen ohne Land - Vertragsfassung 2, wie die beiden davor.
			'ohne_land'                  => (int) ( $e['ohne_land'] ?? 0 ),
			// Paket 3 ([811]): fakultativ fuer den Dienst - Vertragsfassung 2, wie die drei davor.
			'steuer_je_satz'             => $steuer,
			// Paket 3 ([824]): fakultativ fuer den Dienst - Vertragsfassung 2, wie die vier davor.
			'erloese_je_konto'           => $erloese,
		);
	}

	/**
	 * Satz `schluss`.
	 *
	 * @param string                                                                                                    $ergebnis Ergebnis.
	 * @param string|null                                                                                               $grund    Code der Stoerung, sonst null.
	 * @param array{stand_digest: string, buchungs_digest: string, zeilen: int, summen: array<int, array<string, int>>} $digests  Aus `Pruefsumme::digests()`.
	 * @return array<string, mixed>
	 */
	public static function satz_schluss( string $ergebnis, ?string $grund, array $digests ): array {
		return array(
			't'               => 'schluss',
			'ergebnis'        => $ergebnis,
			'grund'           => null === $grund ? null : self::text( $grund ),
			'zeilen'          => $digests['zeilen'],
			'summen'          => $digests['summen'],
			'buchungs_digest' => $digests['buchungs_digest'],
			'stand_digest'    => $digests['stand_digest'],
		);
	}

	/**
	 * Ein Satz als Zeile: JSON mit festen Schaltern, ohne `\n`.
	 *
	 * @param array<string, mixed> $satz Satz.
	 *
	 * @throws \InvalidArgumentException Bei einer Gleitkommazahl, einem Steuerzeichen oder einer zu langen Zeile.
	 */
	public static function zeile( array $satz ): string {
		self::pruefe( $satz, (string) ( $satz['t'] ?? '?' ) );
		if ( 'zahlung' === ( $satz['t'] ?? '' ) && array() === ( $satz['psp_refs'] ?? null ) ) {
			// Ein leeres Feld waere in JSON eine Liste; der Vertrag sagt Objekt (`{}`), wie Route 4.
			$satz['psp_refs'] = new \stdClass();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- feste Schalter, und ein Fehler wirft: `wp_json_encode()` repariert ungueltiges UTF-8 still - hier ist es ein Fehler im Plugin.
		$json = (string) json_encode( $satz, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
		if ( strlen( $json ) > self::ZEILE_HOECHSTENS ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler und das Ereignisprotokoll, nie fuer einen Bildschirm (Befund 6-6); der Wert ist ein Satz, eine Zahl oder ein Feldname des Monatsstands.
			throw new \InvalidArgumentException( 'Month state: a line of ' . strlen( $json ) . ' bytes (' . (string) $satz['t'] . ').' );
		}
		return $json;
	}

	/**
	 * Das Ergebnis eines Laufs und, bei einer Stoerung, ihr Code.
	 *
	 * @param string               $phase Phase des Laufs (`F` oder `X`).
	 * @param array<string, mixed> $e     Teil E.
	 * @return array{ergebnis: string, grund: string|null}
	 */
	public static function ergebnis( string $phase, array $e ): array {
		if ( 'X' === $phase ) {
			$gescheitert = (array) ( $e['gescheitert'] ?? array() );
			return array(
				'ergebnis' => 'stoerung',
				'grund'    => (string) ( $gescheitert['code'] ?? $gescheitert['klasse'] ?? 'month_state_failed' ),
			);
		}
		if ( true === ( $e['blockiert'] ?? false ) ) {
			return array(
				'ergebnis' => 'blockiert',
				'grund'    => null,
			);
		}
		if ( true === ( $e['leer'] ?? false ) ) {
			return array(
				'ergebnis' => 'leer',
				'grund'    => null,
			);
		}
		if ( null !== ( $e['stoerung'] ?? null ) ) {
			return array(
				'ergebnis' => 'stoerung',
				'grund'    => (string) ( $e['stoerung']['code'] ?? 'pipeline' ),
			);
		}
		return array(
			'ergebnis' => 'gebucht',
			'grund'    => null,
		);
	}

	// ---------------------------------------------------------------- Der Lauf auf dem Draht.

	/**
	 * Digests, Summen und Teilgrenzen eines fertigen Laufs - einmal gerechnet und als Teil `D` abgelegt.
	 *
	 * Der Aufrufer weiss, dass der Lauf gilt (`Monatsstand::fertig()`); ein fertiger Lauf aendert sich nicht mehr.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException Wenn der Lauf fehlt, nicht fertig ist oder sich unter der Hand aenderte.
	 */
	public static function stand( string $lauf_id ): array {
		$abgelegt = Lauf::teil( $lauf_id, 'D', 0 );
		if ( null !== $abgelegt ) {
			return $abgelegt;
		}
		$stand = self::durchgang( $lauf_id, time() );
		Lauf::teil_nachtragen( $lauf_id, 'D', $stand );
		return $stand;
	}

	/**
	 * Die ganze Datei - fuer Proben und kleine Monate; der Hochlader nimmt `teil()`.
	 *
	 * @param string $lauf_id Der Lauf.
	 */
	public static function datei( string $lauf_id ): string {
		$stand = self::stand( $lauf_id );
		$text  = '';
		foreach ( array_keys( (array) $stand['teile'] ) as $n ) {
			$text .= self::teil( $lauf_id, (int) $n );
		}
		return $text;
	}

	/**
	 * Teil `$n` der Datei - ab seiner ersten Zeile erzeugt, nichts davor noch einmal.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param int    $n       Nummer des Teils, ab 0.
	 *
	 * @throws \RuntimeException Wenn es den Teil nicht gibt oder seine Bytes nicht mehr die gezaehlten sind.
	 */
	public static function teil( string $lauf_id, int $n ): string {
		$stand = self::stand( $lauf_id );
		$teile = (array) $stand['teile'];
		if ( ! isset( $teile[ $n ] ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler und das Ereignisprotokoll, nie fuer einen Bildschirm (Befund 6-6); der Wert ist ein Satz, eine Zahl oder ein Feldname des Monatsstands.
			throw new \RuntimeException( "Month state: no part {$n}." );
		}
		$von   = (array) $teile[ $n ];
		$bis   = isset( $teile[ $n + 1 ] ) ? (int) $teile[ $n + 1 ]['zeile'] : (int) $stand['zeilen_gesamt'];
		$soll  = ( isset( $teile[ $n + 1 ] ) ? (int) $teile[ $n + 1 ]['versatz'] : (int) $stand['bytes'] ) - (int) $von['versatz'];
		$text  = '';
		$zeile = (int) $von['zeile'];
		foreach ( self::folge( $lauf_id, $stand, $von ) as $eintrag ) {
			if ( $zeile >= $bis ) {
				break;
			}
			$text .= $eintrag['json'] . "\n";
			++$zeile;
		}
		if ( strlen( $text ) !== $soll ) {
			throw new \RuntimeException( 'month_state_changed' );
		}
		return $text;
	}

	/**
	 * Der Durchgang: jede Zeile einmal, in Dateireihenfolge, durch die Pruefsumme.
	 *
	 * @param string $lauf_id  Der Lauf.
	 * @param int    $erstellt Wann diese Datei entsteht.
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException Wenn der Lauf fehlt, nicht fertig ist, oder die Zeilen nicht die gezaehlten sind.
	 */
	private static function durchgang( string $lauf_id, int $erstellt ): array {
		$lauf = Lauf::finden( $lauf_id );
		if ( null === $lauf || ! in_array( (string) $lauf['phase'], array( 'F', 'X' ), true ) ) {
			throw new \RuntimeException( 'month_state_not_finished' );
		}
		$e         = (array) ( Lauf::teil( $lauf_id, 'E', 0 ) ?? array() );
		$stichzeit = Lauf::zur_stichzeit( $lauf );
		$ergebnis  = self::ergebnis( (string) $lauf['phase'], $e );
		$summe     = new Pruefsumme();
		$lauf_json = self::zeile( self::satz_lauf( $lauf, $stichzeit['umgebung'], \Saldofest\Sync\Connection::site_id(), \Saldofest\Installation::schluessel(), $erstellt ) );
		$summe->zeile( $lauf_json, 'lauf', null, self::stelle( 'lauf' ) );
		$vorlaeufig = array(
			'lauf'     => $lauf_json,
			'ergebnis' => $ergebnis['ergebnis'],
		);
		foreach ( self::folge( $lauf_id, $vorlaeufig, self::stelle( 'kopf' ) ) as $eintrag ) {
			if ( 'schluss' === $eintrag['art'] ) {
				break;
			}
			$summe->zeile( $eintrag['json'], $eintrag['art'], $eintrag['b'], $eintrag['stelle'] );
		}
		$digests = $summe->digests();
		if ( 'gebucht' === $ergebnis['ergebnis'] && (int) ( $e['zeilen'] ?? -1 ) !== $digests['zeilen'] ) {
			// Gegenlesung 3.7, Punkt 9: Ein fertiger Lauf aendert sich nicht - fehlte unterwegs eine Zeile, gilt er nicht.
			throw new \RuntimeException( 'month_state_changed' );
		}
		$schluss_json = self::zeile( self::satz_schluss( $ergebnis['ergebnis'], $ergebnis['grund'], $digests ) );
		$summe->zeile( $schluss_json, 'schluss', null, self::stelle( 'schluss' ) );
		return array(
			'lauf'     => $lauf_json,
			'schluss'  => $schluss_json,
			'ergebnis' => $ergebnis['ergebnis'],
		) + $digests + $summe->ende();
	}

	/**
	 * Die Zeilen ab einer Stelle: `lauf` und `schluss` aus dem Durchgang, alles dazwischen aus dem fertigen Lauf.
	 *
	 * @param string               $lauf_id Der Lauf.
	 * @param array<string, mixed> $stand   Durchgang (mindestens `lauf` und `ergebnis`; `schluss`, sobald es ihn gibt).
	 * @param array<string, mixed> $ab      Stelle: `abschnitt` und `ab`.
	 * @return \Generator<int, array{json: string, art: string, b: array<string, mixed>|null, stelle: array<string, mixed>}>
	 *
	 * @throws \RuntimeException Bei einer unbekannten Stelle, oder wenn der Lauf verschwand.
	 */
	private static function folge( string $lauf_id, array $stand, array $ab ): \Generator {
		$abschnitte = array( 'lauf', 'kopf', 'zeile', 'zahlung', 'fremdwaehrung', 'datenfehler', 'pruefliste', 'blatt', 'schluss' );
		$beginn     = array_search( (string) $ab['abschnitt'], $abschnitte, true );
		if ( false === $beginn ) {
			throw new \RuntimeException( 'Month state: unknown section.' );
		}
		$lauf = Lauf::finden( $lauf_id );
		if ( null === $lauf ) {
			throw new \RuntimeException( 'month_state_changed' );
		}
		$e = (array) ( Lauf::teil( $lauf_id, 'E', 0 ) ?? array() );
		foreach ( array_slice( $abschnitte, (int) $beginn ) as $abschnitt ) {
			$hier = $abschnitt === $ab['abschnitt'] ? $ab['ab'] : null;
			switch ( $abschnitt ) {
				case 'lauf':
					yield self::eintrag( (string) $stand['lauf'], 'lauf', null, self::stelle( 'lauf' ) );
					break;
				case 'kopf':
					yield self::eintrag( self::zeile( self::satz_kopf( (string) $lauf['period'], Lauf::zur_stichzeit( $lauf )['kopf'] ) ), 'kopf', null, self::stelle( 'kopf' ) );
					break;
				case 'zeile':
					if ( 'gebucht' !== $stand['ergebnis'] ) {
						break;
					}
					foreach ( Lauf::zeilen_roh( $lauf_id, null === $hier ? '' : (string) $hier ) as $schluessel => $roh ) {
						$satz = self::satz_zeile( (string) $schluessel, $roh );
						yield self::eintrag( self::zeile( $satz ), 'zeile', $satz['b'], self::stelle( 'zeile', (string) $schluessel ) );
					}
					break;
				case 'zahlung':
					if ( 'X' === (string) $lauf['phase'] ) {
						break; // Ein gescheiterter Lauf hat nicht alle Seiten.
					}
					$erstattungen = self::erstattungen_je_bestellung( $lauf_id );
					$i            = 0;
					foreach ( self::zahlungen( $lauf_id ) as $z ) {
						if ( null === $hier || $i >= (int) $hier ) {
							yield self::eintrag( self::zeile( self::satz_zahlung( $z, $erstattungen[ (int) $z['kennung'] ] ?? array() ) ), 'zahlung', null, self::stelle( 'zahlung', $i ) );
						}
						++$i;
					}
					break;
				case 'fremdwaehrung':
					if ( 'X' === (string) $lauf['phase'] ) {
						break;
					}
					$i = 0;
					foreach ( self::fremde( $lauf_id, (string) $lauf['period'] ) as $f ) {
						if ( null === $hier || $i >= (int) $hier ) {
							yield self::eintrag( self::zeile( self::satz_fremdwaehrung( $f ) ), 'fremdwaehrung', null, self::stelle( 'fremdwaehrung', $i ) );
						}
						++$i;
					}
					break;
				case 'datenfehler':
					if ( 'X' === (string) $lauf['phase'] ) {
						break;
					}
					$i = 0;
					foreach ( self::datenfehler( $lauf_id, (string) $lauf['period'] ) as $d ) {
						if ( null === $hier || $i >= (int) $hier ) {
							yield self::eintrag( self::zeile( self::satz_datenfehler( $d ) ), 'datenfehler', null, self::stelle( 'datenfehler', $i ) );
						}
						++$i;
					}
					break;
				case 'pruefliste':
					$befunde = array_values( (array) ( $e['findings'] ?? array() ) );
					for ( $i = null === $hier ? 0 : (int) $hier, $n = count( $befunde ); $i < $n; $i++ ) {
						yield self::eintrag( self::zeile( self::satz_pruefliste( (array) $befunde[ $i ] ) ), 'pruefliste', null, self::stelle( 'pruefliste', $i ) );
					}
					break;
				case 'blatt':
					if ( 'X' !== (string) $lauf['phase'] ) {
						yield self::eintrag( self::zeile( self::satz_blatt( $e ) ), 'blatt', null, self::stelle( 'blatt' ) );
					}
					break;
				default:
					if ( isset( $stand['schluss'] ) ) {
						yield self::eintrag( (string) $stand['schluss'], 'schluss', null, self::stelle( 'schluss' ) );
					} else {
						// Im Durchgang selbst entsteht `schluss` erst aus den Digests; der Durchgang haelt hier an.
						yield self::eintrag( '', 'schluss', null, self::stelle( 'schluss' ) );
					}
			}
		}
	}

	/**
	 * Die Zahlungen eines Laufs in Dateireihenfolge: die Bestellungen des Monats (Phase O), dann die Elternteile von
	 * Erstattungen, die keine sind (Phase R, jedes einmal).
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return \Generator<int, array<string, mixed>>
	 */
	private static function zahlungen( string $lauf_id ): \Generator {
		yield from new TeilFolge( $lauf_id, 'O', 'zahlung' );
		yield from new TeilFolge( $lauf_id, 'R', 'zahlung', null, 'kennung' );
	}

	/**
	 * Die Erstattungen des Monats je Bestellung - aus den Vorgaengen von Phase R.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array<int, array<int, array{kennung: int, betrag: int, datum: string}>>
	 */
	private static function erstattungen_je_bestellung( string $lauf_id ): array {
		$je = array();
		foreach ( new TeilFolge( $lauf_id, 'R', 'vorgaenge' ) as $vorgang ) {
			$je[ (int) $vorgang['bestellung'] ][] = array(
				'kennung' => (int) $vorgang['kennung'],
				'betrag'  => (int) $vorgang['betrag'],
				'datum'   => (string) $vorgang['datum'],
			);
		}
		return $je;
	}

	/**
	 * Was in fremder Waehrung nicht gebucht wird, in Dateireihenfolge: die Bestellungen des Monats (Phase O), dann die
	 * Erstattungen solcher Bestellungen aus jedem Monat (Phase R). Paket 2, Schritt 7.7 (LGP-5151-005): oeffentlich - das
	 * Blatt des Plugins nennt dieselben Vorgaenge mit Betrag und Datum, nicht nur zwanzig Nummern.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param string $period  JJJJ-MM.
	 * @return \Generator<int, array{art: string, kennung: int, bestellung: int, nummer: string, waehrung: string, betrag: int, datum: string, monat: string}>
	 */
	public static function fremde( string $lauf_id, string $period ): \Generator {
		foreach ( new TeilFolge( $lauf_id, 'O', 'snapshots', static fn( array $o ): bool => 'EUR' !== (string) $o['currency'] ) as $o ) {
			yield array(
				'art'        => 'bestellung',
				'kennung'    => (int) $o['woo_order_id'],
				'bestellung' => (int) $o['woo_order_id'],
				'nummer'     => (string) $o['order_number'],
				'waehrung'   => (string) $o['currency'],
				'betrag'     => (int) $o['total_cents'],
				'datum'      => (string) $o['date_created_gmt'],
				'monat'      => $period,
			);
		}
		foreach ( new TeilFolge( $lauf_id, 'R', 'fremdwaehrung' ) as $r ) {
			yield array(
				'art'        => 'erstattung',
				'kennung'    => (int) $r['woo_refund_id'],
				'bestellung' => (int) $r['parent_order_id'],
				'nummer'     => (string) $r['order_number'],
				'waehrung'   => (string) $r['currency'],
				'betrag'     => (int) $r['amount_cents'],
				'datum'      => (string) $r['date_created_gmt'],
				'monat'      => \Saldofest\Export\OrderSnapshots::buchungsmonat( (string) $r['order_date_gmt'] ),
			);
		}
	}

	/**
	 * Was wegen eines Datenfehlers im Shop nicht gebucht wird, in Dateireihenfolge: die Bestellungen des Monats in Euro
	 * (Phase O), dann die Erstattungen solcher Bestellungen aus jedem Monat (Phase R). Paket 3 ([812]): oeffentlich wie
	 * `fremde()` - das Blatt des Plugins nennt dieselben Vorgaenge mit Betrag, Datum und Grund.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param string $period  JJJJ-MM.
	 * @return \Generator<int, array{art: string, kennung: int, bestellung: int, nummer: string, regel: string, betrag: int, datum: string, monat: string}>
	 */
	public static function datenfehler( string $lauf_id, string $period ): \Generator {
		$fehlerhaft = static fn( array $o ): bool => 'EUR' === (string) $o['currency'] && ! \Saldofest\Checks\Datenfehler::bucht( $o );
		foreach ( new TeilFolge( $lauf_id, 'O', 'snapshots', $fehlerhaft ) as $o ) {
			yield array(
				'art'        => 'bestellung',
				'kennung'    => (int) $o['woo_order_id'],
				'bestellung' => (int) $o['woo_order_id'],
				'nummer'     => (string) $o['order_number'],
				'regel'      => (string) \Saldofest\Checks\Datenfehler::erste( $o ),
				'betrag'     => (int) $o['total_cents'],
				'datum'      => (string) $o['date_created_gmt'],
				'monat'      => $period,
			);
		}
		foreach ( new TeilFolge( $lauf_id, 'R', 'datenfehler' ) as $r ) {
			yield array(
				'art'        => 'erstattung',
				'kennung'    => (int) $r['woo_refund_id'],
				'bestellung' => (int) $r['parent_order_id'],
				'nummer'     => (string) $r['order_number'],
				'regel'      => (string) $r['regel'],
				'betrag'     => (int) $r['amount_cents'],
				'datum'      => (string) $r['date_created_gmt'],
				'monat'      => \Saldofest\Export\OrderSnapshots::buchungsmonat( (string) $r['order_date_gmt'] ),
			);
		}
	}

	/**
	 * Ein Eintrag der Folge.
	 *
	 * @param string                    $json   Zeile.
	 * @param string                    $art    Satzart.
	 * @param array<string, mixed>|null $b      Buchungswerte einer `zeile`.
	 * @param array<string, mixed>      $stelle Stelle.
	 * @return array{json: string, art: string, b: array<string, mixed>|null, stelle: array<string, mixed>}
	 */
	private static function eintrag( string $json, string $art, ?array $b, array $stelle ): array {
		return array(
			'json'   => $json,
			'art'    => $art,
			'b'      => $b,
			'stelle' => $stelle,
		);
	}

	/**
	 * Wo eine Zeile in ihrer Quelle steht - damit ein Teil dort wieder beginnen kann.
	 *
	 * @param string          $abschnitt Satzart.
	 * @param int|string|null $ab        Schluessel einer `zeile`, Nummer einer `zahlung`, `fremdwaehrung`, `datenfehler`
	 *                                   oder eines Funds, sonst null.
	 * @return array{abschnitt: string, ab: int|string|null}
	 */
	private static function stelle( string $abschnitt, $ab = null ): array {
		return array(
			'abschnitt' => $abschnitt,
			'ab'        => $ab,
		);
	}

	/**
	 * Zeit in UTC, wie der Dienst sie liest.
	 *
	 * @param int $unix Unixzeit.
	 */
	private static function zeit( int $unix ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $unix );
	}

	/**
	 * Der Satz aus einem Schluessel von `je_satz` („19,00 %“ -> „19.00“) - die eine Form, die `format_rate()` schreibt.
	 *
	 * @param string $label Schluessel.
	 *
	 * @throws \InvalidArgumentException Wenn der Schluessel nicht diese Form hat.
	 */
	private static function satz_aus_label( string $label ): string {
		if ( 1 !== preg_match( '/^(\d+),(\d{2,4}) %$/D', $label, $teile ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler und das Ereignisprotokoll, nie fuer einen Bildschirm (Befund 6-6); der Wert ist ein Satz, eine Zahl oder ein Feldname des Monatsstands.
			throw new \InvalidArgumentException( "Month state: unexpected rate label {$label}." );
		}
		return $teile[1] . '.' . $teile[2];
	}

	/**
	 * Kein Gleitkomma, kein Steuerzeichen, kein ungueltiges UTF-8 - irgendwo im Satz.
	 *
	 * @param mixed  $wert Wert.
	 * @param string $wo   Wo er steht, fuer die Meldung.
	 *
	 * @throws \InvalidArgumentException Wenn doch.
	 */
	private static function pruefe( $wert, string $wo ): void {
		if ( is_float( $wert ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler und das Ereignisprotokoll, nie fuer einen Bildschirm (Befund 6-6); der Wert ist ein Satz, eine Zahl oder ein Feldname des Monatsstands.
			throw new \InvalidArgumentException( "Month state: a floating point number in {$wo}." );
		}
		if ( is_string( $wert ) && ( ! mb_check_encoding( $wert, 'UTF-8' ) || 1 === preg_match( self::STEUERZEICHEN, $wert ) ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler und das Ereignisprotokoll, nie fuer einen Bildschirm (Befund 6-6); der Wert ist ein Satz, eine Zahl oder ein Feldname des Monatsstands.
			throw new \InvalidArgumentException( "Month state: a control character or invalid UTF-8 in {$wo}." );
		}
		if ( is_array( $wert ) ) {
			foreach ( $wert as $schluessel => $teil ) {
				self::pruefe( $teil, $wo . '.' . $schluessel );
			}
		}
	}
}
