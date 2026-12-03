<?php
/**
 * Which settings field a blocking finding actually points at (Befund K-3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

defined( 'ABSPATH' ) || exit;

/**
 * The checklist derives its demands from the ORDERS; the settings form used
 * to derive its fields from what was STORED. Nobody held the two against each
 * other, so four different findings could send a merchant to a page where the
 * demanded input did not exist - and for the domestic zero rate the field
 * existed nowhere at all.
 *
 * This is the missing link, and it is deliberately a plain map rather than a
 * comment: a test walks every code the pipeline can throw, looks it up here,
 * and then checks that the settings form really renders that input. A new
 * rule without a field fails the suite instead of the customer.
 *
 * Pure and free of WordPress, like AccountRoles next door.
 */
final class FixTargets {

	/**
	 * Finding code => form field name and anchor.
	 *
	 * A row per code, list keys included: `revenue_account[]` and
	 * `payment_account[]` are row fields, and the union in Admin\SettingsRows
	 * is what guarantees the row for the offending rate or gateway exists -
	 * for a rate above 0 %. Paket 3 (LGP-2414-001, [818]): `revenue_rows()`
	 * drops every rate at or below 0; a negative rate never reaches this map,
	 * the checklist names it with its order and leads there
	 * (`Checklist::unmoeglicher_satz()`).
	 *
	 * @return array<string, array{field: string, anchor: string}>
	 */
	public static function map(): array {
		return array(
			'revenue_account_missing_rate'        => array(
				'field'  => 'revenue_account[]',
				'anchor' => 'sf-s-rev-0',
			),
			'revenue_account_missing_igl'         => array(
				'field'  => 'zero_rate_eu_b2b_account',
				'anchor' => 'sf-s-igl',
			),
			'revenue_account_missing_export'      => array(
				'field'  => 'zero_rate_export_account',
				'anchor' => 'sf-s-export0',
			),
			'revenue_account_missing_zero'        => array(
				'field'  => 'zero_rate_domestic_account',
				'anchor' => 'sf-s-zero-domestic',
			),
			'revenue_account_missing_oss'         => array(
				'field'  => 'oss_revenue_account',
				'anchor' => 'sf-s-oss',
			),
			// LGP-0295-001: die drei Konten der sonstigen Leistungen.
			'revenue_account_missing_eu_service'  => array(
				'field'  => 'zero_rate_eu_service_account',
				'anchor' => 'sf-s-eu-service',
			),
			'revenue_account_missing_third_country_service' => array(
				'field'  => 'zero_rate_third_country_service_account',
				'anchor' => 'sf-s-third-service',
			),
			'revenue_account_missing_oss_service' => array(
				'field'  => 'oss_service_account',
				'anchor' => 'sf-s-oss-service',
			),
			// Paket 3 ([801]): das Konto fuer ausgegebene Mehrzweck-Gutscheine.
			'voucher_account_missing'             => array(
				'field'  => 'voucher_account',
				'anchor' => 'sf-s-voucher',
			),
			// Paket 3 ([805], LGP-0301-002): das Konto fuer auslaendische Umsatzsteuer.
			'foreign_tax_account_missing'         => array(
				'field'  => 'foreign_tax_account',
				'anchor' => 'sf-s-foreign-tax',
			),
			'payment_account_missing'             => array(
				'field'  => 'payment_account[]',
				'anchor' => 'sf-s-pay-0',
			),
		);
	}

	/**
	 * Dieselbe Landkarte für den Reiter E-Rechnung (Befund G3-05).
	 *
	 * BIS ZUM 21.09.2026 GAB ES SIE FUER DIESE FELDER GAR NICHT. `map()`
	 * darueber kennt ausschliesslich die sechs Pipeline-Codes der
	 * Einstellungsseite; R7 und G13 trugen den nackten Reiter-Link, obwohl
	 * beide Saetze ein bestimmtes Feld nennen: „Dann tragen Sie ihn unter
	 * ‚Kleinunternehmer seit' ein" und „Ihre eigene
	 * Umsatzsteuer-Identifikationsnummer fehlt". Der Reiter ist lang - Liste,
	 * Einstellungen und Assistent auf einem Bildschirm -, und der Haendler
	 * landete oben und suchte ein Feld, dessen Namen er gerade gelesen hatte.
	 *
	 * Sie steht getrennt von `map()`, weil die beiden auf verschiedene
	 * Fragen antworten: `map()` uebersetzt einen PIPELINE-Code (die Ursache
	 * eines Abbruchs), diese hier einen PRUEFLISTEN-Code. Ein gemeinsamer
	 * Schluesselraum waere die naechste Stelle, an der ein `R7` aus zwei
	 * Welten dasselbe Feld beansprucht.
	 *
	 * `JederAnkerHatEinZielTest` haelt jeden Anker gegen die Kennungen, die
	 * die Admin-Flaechen wirklich vergeben - und verlangt umgekehrt, dass
	 * jeder Befund mit dem Ziel „Reiter E-Rechnung" hier steht oder seinen
	 * Grund nennt.
	 *
	 * @return array<string, array{field: string, anchor: string}>
	 */
	public static function einvoice_map(): array {
		return array(
			'R7'  => array(
				'field'  => 'inv_small_business_since',
				// Die Kennung, die `SettingsPage::invoice_section()` direkt
				// ins `<input type="date">` schreibt.
				'anchor' => 'inv_small_business_since',
			),
			'G13' => array(
				'field'  => 'inv_vat_id',
				// `SettingsPage::inv_text_row()` bildet die Kennung als
				// `sf-` plus Feldname; die Probe haelt diese Regel fest.
				'anchor' => 'sf-inv_vat_id',
			),
			// Paket 3 ([823], LGP-0425-003): G39 nennt „Regelbesteuerung ab“ als Handgriff, wenn die Regelung endet.
			'G39' => array(
				'field'  => 'inv_small_business_until',
				'anchor' => 'inv_small_business_until',
			),
			// G7: Ein zweites Rechnungs-Plugin vergibt vielleicht Nummern. Der Hebel in Saldofest ist der Schalter
			// „Rechnungsstellung aktiv“ - der Satz rät, ihn abzuschalten, wenn das andere Plugin zuständig bleibt.
			'G7'  => array(
				'field'  => 'inv_active',
				'anchor' => 'sf-inv-aktiv',
			),
		);
	}

	/**
	 * The anchor a "Beheben" link should carry for a finding, or null when
	 * the code is not one the settings page can answer.
	 *
	 * Paket 3 (LGP-6011-009): Fuer einen fehlenden Steuersatz und eine
	 * fehlende Zahlart stand hier fest die ERSTE Zeile der Tabelle
	 * (`sf-s-rev-0`, `sf-s-pay-0`). Erloeskonten stehen absteigend nach Satz,
	 * Zahlarten nach Kennung - Zeile 0 ist meist 19 % oder Vorkasse, richtig
	 * ausgefuellt, und genau die rahmte der Sprung ein. Mit den Tatsachen des
	 * Befunds (`sf_context`) zeigt der Anker jetzt auf die Zeile des Satzes
	 * bzw. der Zahlart; die Seite vergibt dieselbe Kennung an ihre Zeile.
	 *
	 * @param string               $code    Pipeline finding code.
	 * @param array<string, mixed> $context Tatsachen des Befunds (`sf_context`).
	 */
	public static function anchor( string $code, array $context = array() ): ?string {
		if ( 'revenue_account_missing_rate' === $code && isset( $context['rate'] ) && is_numeric( $context['rate'] ) ) {
			return self::zeile_satz( (float) $context['rate'] );
		}
		if ( 'payment_account_missing' === $code && array_key_exists( 'gateway_id', $context ) ) {
			return self::zeile_zahlart( (string) $context['gateway_id'] );
		}
		$entry = self::map()[ $code ] ?? null;
		return null === $entry ? null : $entry['anchor'];
	}

	/**
	 * Der Anker eines einzelnen Kontofeldes der Einstellungsseite, nach seinem Einstellungsschluessel (LGP-5151-017,
	 * [818]) - fuer R4, das ein Konto mit seiner Rolle nennt und bis dahin immer auf die Sachkontenlaenge sprang.
	 *
	 * Die benannten Erloes-, Gutschein- und Steuerkonten stehen schon in `map()`. Geldtransit-, Gebuehren- und
	 * Sonstige-Erloese-Konto bucht der Stapel des Plugins nicht (`AccountRoles::NUR_DIENST`), R4 nennt sie im Plugin
	 * also nie allein - fuer sie gibt es hier keinen Anker.
	 *
	 * @param string $key Einstellungsschluessel, z. B. `oss_revenue_account`.
	 */
	public static function feld_anker( string $key ): ?string {
		foreach ( self::map() as $ziel ) {
			if ( $ziel['field'] === $key ) {
				return $ziel['anchor'];
			}
		}
		return null;
	}

	/**
	 * Die Kennung der Zeile eines Steuersatzes auf der Einstellungsseite
	 * (LGP-6011-009) - `sf-s-satz-19-0000` für 19 %.
	 *
	 * @param float $rate Steuersatz in Prozent.
	 */
	public static function zeile_satz( float $rate ): string {
		return 'sf-s-satz-' . str_replace( '.', '-', FieldRules::rate_key( $rate ) );
	}

	/**
	 * Die Kennung der Zeile des Erlösschmälerungskontos eines Steuersatzes auf der Einstellungsseite (Paket 3,
	 * LGP-5158-002, [829]) - `sf-s-erstattung-19-0000` für 19 %.
	 *
	 * @param float $rate Steuersatz in Prozent.
	 */
	public static function zeile_erstattung( float $rate ): string {
		return 'sf-s-erstattung-' . str_replace( '.', '-', FieldRules::rate_key( $rate ) );
	}

	/**
	 * Die Kennung der Zeile einer Zahlart auf der Einstellungsseite
	 * (LGP-6011-009, LGP-0411-006) - `sf-s-zahlart-ppcp-gateway`; die Zeile
	 * ohne Zahlart heißt `sf-s-zahlart-ohne`.
	 *
	 * @param string $gateway_id WooCommerce-Kennung der Zahlart.
	 */
	public static function zeile_zahlart( string $gateway_id ): string {
		$kennung = trim( strtolower( $gateway_id ) );
		return 'sf-s-zahlart-' . ( '' === $kennung ? 'ohne' : (string) preg_replace( '/[^a-z0-9_-]/', '-', $kennung ) );
	}

	/**
	 * Der Link auf den Reiter E-Rechnung, mit dem Anker des Feldes, das der
	 * Befund meint (Befund G3-05).
	 *
	 * @param string $einvoice_url Basis-Adresse des Reiters.
	 * @param string $code         Prüflisten-Code.
	 */
	public static function einvoice_url( string $einvoice_url, string $code ): string {
		$entry = self::einvoice_map()[ $code ] ?? null;
		// The fields live on the sub-tab with the invoice details; its address has one builder.
		return null === $entry ? $einvoice_url : \Saldofest\Admin\InvoiceTab::angaben_pfad( $entry['anchor'] );
	}

	/**
	 * Every finding code that has to be answerable on the settings page.
	 *
	 * @return array<int, string>
	 */
	public static function codes(): array {
		return array_keys( self::map() );
	}

	/**
	 * The form field names the settings page must render for those codes.
	 *
	 * @return array<int, string>
	 */
	public static function fields(): array {
		return array_values( array_unique( array_map( static fn( array $entry ): string => $entry['field'], self::map() ) ) );
	}
}
