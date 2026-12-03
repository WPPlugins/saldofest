<?php
/**
 * The route-28 settings payload, built without WordPress (Blaupause 4.5).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * The second payload on the wire, and until now the only one without a
 * contract test.
 *
 * Befund 13-1 was written about the order snapshot: no test held the plugin's
 * payload against the server's Zod schema, so a field the schema rejected
 * travelled for two days and stopped every order behind it. The remedy for
 * K-1 covered that payload. It did not cover this one - and this one carries
 * something the order payload does not: the revocation of the invoice-image
 * consent (4.12), on which a promised deletion within 24 hours hangs.
 *
 * So the builder is pure, exactly like WireSnapshot, and the same two tests
 * stand on either side of it:
 *
 *   plugin/tests/Sync/WireSettingsTest.php     builds it and must hit `expected`
 *   saas/tests/settings-wire-contract.test.ts  parses `expected` with pluginSettingsSchema
 */
final class WireSettings {

	/**
	 * Build the wire object, or null while the wizard is incomplete.
	 *
	 * Transit and fee account are the two the server schema will not take as
	 * null; an unfinished wizard therefore has nothing to say yet, and saying
	 * it anyway would be a 400 on every save.
	 *
	 * @param array<string, mixed> $all            Local settings (Settings::all()).
	 * @param bool                 $small_business Kleinunternehmer switch of the invoice module.
	 * @param string|null          $small_business_since Since when it applies (A5-18), or null for 'always'.
	 * @param bool                 $invoice_module_active Whether the invoice module is switched on (C2-10).
	 * @return array<string, mixed>|null
	 */
	public static function build( array $all, bool $small_business, ?string $small_business_since = null, bool $invoice_module_active = false ): ?array {
		if ( null === self::konto( $all['transit_account'] ?? null ) || null === self::konto( $all['fee_account'] ?? null ) ) {
			return null;
		}
		$revenue = array();
		foreach ( (array) ( $all['revenue_accounts'] ?? array() ) as $row ) {
			// LGP-6009-005 (Paket 2, Schritt 5.3): Eine optionale Zeile, die der Händler leer ließ (Befund 6-13), reiste
			// als Konto 0 - und der Dienst wies damit das Verbinden und JEDE Einstellungsübertragung ab. Ohne Konto ist
			// die Zeile keine Zuordnung; sie bleibt im Shop und reist nicht.
			$konto = self::konto( $row['account'] ?? null );
			if ( null === $konto ) {
				continue;
			}
			$revenue[] = array(
				'rate'    => (float) $row['rate'],
				'account' => $konto,
			);
		}
		$payment = array();
		foreach ( (array) ( $all['payment_accounts'] ?? array() ) as $row ) {
			// Dieselbe Bauart bei den Zahlarten: Eine Zeile ohne Konto reist nicht als Konto 0.
			$konto = self::konto( $row['account'] ?? null );
			if ( null === $konto ) {
				continue;
			}
			// A7-2: the gateway id may be an empty string - that is the key of
			// the orders WooCommerce records without a payment method.
			// Befund 6-12: the human name of the payment method travels with
			// the account. Without it the Begleitblatt the SERVICE builds for
			// the Kanzlei says 'Zahlart "bacs"' while the one the plugin
			// builds says 'Zahlart "Ueberweisung"' - two sheets about one
			// month, which is exactly what Block I.3 removed.
			$title     = trim( (string) ( $row['title'] ?? '' ) );
			$payment[] = array(
				'gateway_id' => (string) $row['gateway_id'],
				'title'      => '' === $title ? null : mb_substr( $title, 0, 200 ),
				'account'    => $konto,
			);
		}
		return array(
			'skr'                                     => (string) $all['skr'],
			'accounts_skr'                            => (string) ( $all['accounts_skr'] ?? $all['skr'] ),
			'consultant_number'                       => null === $all['consultant_number'] ? null : (int) $all['consultant_number'],
			'client_number'                           => null === $all['client_number'] ? null : (int) $all['client_number'],
			'account_length'                          => (int) $all['account_length'],

			/*
			 * BEFUND P-8-036: Hier stand die Konstante `'01-01'` zwischen
			 * lauter Nachbarn, die `$all[...]` lesen - die Leitung sagte
			 * also etwas anderes als die Einstellung.
			 *
			 * Berichtigt am 12.10.2026 (LGP-0225-018): Die Begründung
			 * sprach von zwei verschiedenen Stapeln für denselben Monat.
			 * Die gibt es nicht - der lokale Schreiber nimmt nur `01-01`
			 * an (`HeaderSettings` wirft sonst `InvalidHeader`), und der
			 * Dienst ebenso (`fiscal_year_start: z.literal("01-01")`).
			 * Reisen muss der gespeicherte Wert trotzdem: Steht dort je ein
			 * anderer, lehnen BEIDE Seiten ab, und der Händler liest auf
			 * beiden denselben Grund (Wirtschaftsjahresbeginn, Schritt 5.3).
			 * Ein still mitgeschicktes `01-01` ließe den Dienst rechnen, wo
			 * das Plugin anhält.
			 */
			'fiscal_year_start'                       => (string) ( $all['fiscal_year_start'] ?? '01-01' ),
			'lock_flag'                               => (int) $all['lock_flag'],
			'revenue_accounts'                        => $revenue,
			'zero_rate_eu_b2b_account'                => null === $all['zero_rate_eu_b2b_account'] ? null : (int) $all['zero_rate_eu_b2b_account'],
			'zero_rate_export_account'                => null === $all['zero_rate_export_account'] ? null : (int) $all['zero_rate_export_account'],
			// K-3: the domestic zero rate (Paragraf 12 Absatz 3 UStG and the
			// Kleinunternehmer case). Both writers need it or they book the
			// same order differently.
			'zero_rate_domestic_account'              => null === ( $all['zero_rate_domestic_account'] ?? null ) ? null : (int) $all['zero_rate_domestic_account'],
			'oss_revenue_account'                     => null === $all['oss_revenue_account'] ? null : (int) $all['oss_revenue_account'],
			// LGP-0295-001: die drei Konten der sonstigen Leistungen. Der Dienst bucht keinen Erloes mehr ([774]), aber sein
			// Begleitblatt nennt der Kanzlei die Konten, auf die der Stapel bucht - und dafuer muss es sie kennen.
			'zero_rate_eu_service_account'            => self::konto( $all['zero_rate_eu_service_account'] ?? null ),
			'zero_rate_third_country_service_account' => self::konto( $all['zero_rate_third_country_service_account'] ?? null ),
			'oss_service_account'                     => self::konto( $all['oss_service_account'] ?? null ),
			// Paket 3 ([801]): das Konto fuer ausgegebene Mehrzweck-Gutscheine - aus demselben Grund: Das Begleitblatt des
			// Dienstes nennt es, wenn der Stapel darauf bucht.
			'voucher_account'                         => self::konto( $all['voucher_account'] ?? null ),
			// Paket 3 ([805]): das Konto fuer auslaendische Umsatzsteuer - das Begleitblatt des Dienstes nennt es ebenso.
			'foreign_tax_account'                     => self::konto( $all['foreign_tax_account'] ?? null ),
			'payment_accounts'                        => $payment,
			'transit_account'                         => self::konto( $all['transit_account'] ),
			'fee_account'                             => self::konto( $all['fee_account'] ),
			'fee_bu_key'                              => null === $all['fee_bu_key'] || '' === $all['fee_bu_key'] ? null : (string) $all['fee_bu_key'],
			// LGP-0225-013 (Schritt 5.3): Sammelkonto, Umgang mit Differenzen und Monatsautomatik gehören dem Dienst und
			// werden in der Saldofest-App geändert. Sie reisten hier als Werkswerte mit, der Dienst warf sie weg und
			// schrieb dafür bei jeder Übertragung eine Protokollzeile. Sie reisen nicht mehr.
			'outgoing_images_upload'                  => (bool) $all['outgoing_images_upload'],
			// R7 (Befund A-9): the Kleinunternehmer switch as a plain yes/no
			// so the server can run the rule too. A shop setting, not customer
			// data - DECISIONS 37 amends 20.
			'small_business'                          => $small_business,
			// LGP-5153-003 (Schritt 5.3): Nur ein Datum reist als Datum. Ein gespeichertes '' ließ der Dienst als Datum
			// nicht gelten und wies damit das Verbinden ab (gemessen im vollen Lauf vom 12.10.2026, LGP-7020-007).
			'small_business_since'                    => null !== $small_business_since && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $small_business_since ) ? $small_business_since : null,
			// G8 (Befund C2-10): ob das Rechnungsmodul an ist. Ohne diese
			// Angabe fragte der Dienst „gibt es im Monat irgendeine
			// Rechnung" statt „ist das Modul an" - und ein frisch
			// eingeschaltetes Modul ohne erste Rechnung, der Fall, für den
			// die Regel da ist, blieb dort unsichtbar. Eine
			// Shop-Einstellung, keine Kundendaten, wie small_business.
			'invoice_module_active'                   => $invoice_module_active,
		);
	}

	/**
	 * Eine Kontonummer, die reisen darf - oder null (LGP-6009-005).
	 *
	 * Der Dienst nimmt Konten ab 1 (`accountNumber`). Leer, null oder 0 sind
	 * keine Zuordnung, und ein `(int)` machte aus jedem davon still eine 0.
	 *
	 * @param mixed $wert Der gespeicherte Wert.
	 */
	private static function konto( $wert ): ?int {
		if ( null === $wert || '' === $wert || ! is_numeric( $wert ) ) {
			return null;
		}
		$zahl = (int) $wert;
		return $zahl >= 1 ? $zahl : null;
	}

	/**
	 * A stable fingerprint of a wire object, so "this has already been
	 * confirmed" is a decidable statement (Befund A7-7).
	 *
	 * @param array<string, mixed> $settings Wire object.
	 */
	public static function fingerprint( array $settings ): string {
		// json_encode and not wp_json_encode: this class is pure so the
		// contract test can reach it without a WordPress runtime, and the
		// value never leaves the installation - it is compared with itself.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- fingerprint only, never output.
		return md5( (string) json_encode( $settings ) );
	}
}
