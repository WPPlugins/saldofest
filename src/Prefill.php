<?php
/**
 * Deterministic wizard prefill (Blaupause 5.4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

use Saldofest\Extf\PaymentGateways;

defined( 'ABSPATH' ) || exit;

/**
 * Reads WooCommerce tax rates and active gateways and proposes the account
 * mapping rows per the normative default tables of Blaupause 5.4.
 */
final class Prefill {

	/**
	 * Die Vorschläge für die drei Konten der sonstigen Leistungen (LGP-0295-001), je Kontenrahmen, vierstellig.
	 *
	 * @var array<string, array<string, int>>
	 */
	private const SERVICE_DEFAULTS = array(
		'skr03' => array(
			'eu_service'            => 8336,
			'third_country_service' => 8338,
			'oss_service'           => 8331,
		),
		'skr04' => array(
			'eu_service'            => 4336,
			'third_country_service' => 4338,
			'oss_service'           => 4331,
		),
	);

	/**
	 * Einstellungsfeld => Schlüssel in `defaults_for_skr()` (LGP-0295-001).
	 *
	 * @var array<string, string>
	 */
	public const SERVICE_ACCOUNT_FIELDS = array(
		'zero_rate_eu_service_account'            => 'eu_service',
		'zero_rate_third_country_service_account' => 'third_country_service',
		'oss_service_account'                     => 'oss_service',
	);

	/**
	 * Der Vorschlag für das Konto ausgegebener Mehrzweck-Gutscheine (Paket 3, DECISIONS [801]), je Kontenrahmen.
	 *
	 * 1796 / 3786 „Ausgegebene Geschenkgutscheine“ - so führen es die DATEV-Standardkontenrahmen und sevdesk; die
	 * Quellen sind nicht einig (manche nennen „Erhaltene Anzahlungen“), also ist es ein Vorschlag, den die Kanzlei
	 * bestätigt oder ändert ([728]). Im DATEV-Rahmen für die Einnahmen-Überschuss-Rechnung steht das Konto unter
	 * „Erhaltene Anzahlungen“ und ist dort Betriebseinnahme bei Zufluss - der Vorschlag ist für Bilanzierer und
	 * EÜR-Händler derselbe (LGP-5156-009, Berichtigung U4108).
	 *
	 * @var array<string, int>
	 */
	private const VOUCHER_DEFAULTS = array(
		'skr03' => 1796,
		'skr04' => 3786,
	);

	/**
	 * Jedes Einzelkonto mit Vorschlag: Einstellungsfeld => Schlüssel in `defaults_for_skr()`.
	 *
	 * Die drei Konten der sonstigen Leistungen (LGP-0295-001) und das Gutscheinkonto ([801]). Ein Shop von vorher
	 * bekommt sie beim Lesen (`fill_new_accounts()`), ein Wechsel des Kontenrahmens trägt sie mit.
	 *
	 * @var array<string, string>
	 */
	public const SUGGESTED_ACCOUNT_FIELDS = self::SERVICE_ACCOUNT_FIELDS + array( 'voucher_account' => 'voucher' );

	/**
	 * Der Kontovorschlag einer Zahlart (Paket 5, LGP-0428-001): Forderungen fuer Nachnahme und Kauf auf Rechnung, sonst das
	 * Konto ihres Anbieters oder Geldtransit.
	 *
	 * @param string             $gateway_id WooCommerce gateway id.
	 * @param array<string, int> $defaults   SKR defaults.
	 */
	public static function zahlart_vorschlag( string $gateway_id, array $defaults ): ?int {
		if ( PaymentGateways::ist_forderung( $gateway_id ) && isset( $defaults['receivable'] ) ) {
			return (int) $defaults['receivable'];
		}
		$kind = PaymentGateways::kind( $gateway_id );
		return isset( $defaults[ $kind ] ) ? (int) $defaults[ $kind ] : null;
	}

	/**
	 * SKR-dependent default accounts (Blaupause 5.4), at the configured
	 * Sachkontenlaenge.
	 *
	 * Befund I-2: this used to answer with four digits whatever the merchant
	 * had configured, so a shop on five digits was shown 8400, pressed
	 * "Weiter" and was told that 8400 has four digits. The extension rule is
	 * DATEV's own and is frozen in fixtures/extf/fixture-13 (SKR04, length 5):
	 * 4400 -> 44000, 1810 -> 18100, 6855 -> 68550. Zeros go on the RIGHT.
	 *
	 * @param string $skr    Chart of accounts: skr03 or skr04.
	 * @param int    $length Sachkontenlaenge (4-8).
	 * @return array<string, int>
	 */
	public static function defaults_for_skr( string $skr, int $length = 4 ): array {
		$skr04 = 'skr04' === $skr;
		$base  = array(
			'revenue_19'  => $skr04 ? 4400 : 8400,
			'revenue_7'   => $skr04 ? 4300 : 8300,
			'igl'         => $skr04 ? 4125 : 8125,
			'paypal'      => $skr04 ? 1810 : 1210,
			'stripe'      => $skr04 ? 1812 : 1212,
			'klarna'      => $skr04 ? 1813 : 1213,
			'transit'     => $skr04 ? 1460 : 1360,
			// Paket 5 (LGP-0428-001): Forderungen aus Lieferungen und Leistungen ohne Kontokorrent - der Vorschlag fuer
			// Nachnahme und Kauf auf Rechnung (`PaymentGateways::ist_forderung()`).
			'receivable'  => $skr04 ? 1210 : 1410,
			'fee_account' => $skr04 ? 6855 : 4970,
		)
		// LGP-0295-001: die drei Konten der sonstigen Leistungen. Anders als
		// Ausfuhr und OSS-Waren haben sie in beiden Rahmen ein Standardkonto:
		// 8336/4336 (im anderen EU-Land steuerpflichtige sonstige Leistung,
		// Kz 21), 8338/4338 (im Drittland steuerbare Leistung, Kz 45),
		// 8331/4331 (elektronische Dienstleistung im OSS, Schluessel 250).
		+ self::SERVICE_DEFAULTS[ $skr04 ? 'skr04' : 'skr03' ]
		// Paket 3 ([801]): das Konto ausgegebener Mehrzweck-Gutscheine.
		+ array( 'voucher' => self::VOUCHER_DEFAULTS[ $skr04 ? 'skr04' : 'skr03' ] );
		foreach ( $base as $key => $account ) {
			$base[ $key ] = self::at_length( $account, $length );
		}
		return $base;
	}

	/**
	 * One account at a given Sachkontenlaenge: zeros on the right when it
	 * grows, cut from the right when it shrinks (DATEV Sachkontenlaenge).
	 *
	 * @param int $account Account number.
	 * @param int $length  Target length (4-8).
	 */
	public static function at_length( int $account, int $length ): int {
		$digits = (string) $account;
		if ( strlen( $digits ) === $length ) {
			return $account;
		}
		return (int) ( strlen( $digits ) < $length
			? str_pad( $digits, $length, '0', STR_PAD_RIGHT )
			: substr( $digits, 0, $length ) );
	}

	/**
	 * Laesst sich das Konto auf diese Laenge bringen, ohne eine Ziffer zu verlieren? (Paket 3, LGP-5150-001)
	 *
	 * Verlaengern geht immer (Nullen am Ende). Gekuerzt wird nur um Nullen: aus 44000 wird 4400; aus 49701 wuerde 4970 -
	 * ein anderes Konto -, und 84001 und 84002 fielen auf 8400 zusammen.
	 *
	 * @param int $account Kontonummer.
	 * @param int $length  Ziel-Laenge.
	 */
	public static function kuerzbar( int $account, int $length ): bool {
		$digits = (string) $account;
		return strlen( $digits ) <= $length || '' === trim( substr( $digits, $length ), '0' );
	}

	/**
	 * Every settings key that holds a single Sachkonto (the two list keys
	 * are handled separately). One list, so a new account role cannot be
	 * forgotten by half the code.
	 *
	 * Paket 3 ([829], LGP-1011-013): ohne `misc_revenue_account`. Das Konto
	 * der sonstigen Erloese gehoert der Saldofest-App; das Plugin fuehrte es
	 * als Feld, das nie einen Wert bekam.
	 *
	 * @return string[]
	 */
	public static function account_keys(): array {
		return array(
			'zero_rate_eu_b2b_account',
			'zero_rate_export_account',
			'zero_rate_domestic_account',
			'oss_revenue_account',
			'zero_rate_eu_service_account',
			'zero_rate_third_country_service_account',
			'oss_service_account',
			'voucher_account',
			'foreign_tax_account',
			'transit_account',
			'fee_account',
		);
	}

	/**
	 * Jeder Vorschlag für ein Einzelkonto, als Einstellungsfelder - die drei Leistungskonten (LGP-0295-001) und das
	 * Gutscheinkonto ([801]). Bis Paket 3 hiess sie `service_account_suggestions()` und kannte nur die drei.
	 *
	 * @param string $skr    Chart of accounts: skr03 or skr04.
	 * @param int    $length Sachkontenlaenge (4-8).
	 * @return array<string, int>
	 */
	public static function suggested_accounts( string $skr, int $length = 4 ): array {
		$defaults = self::defaults_for_skr( $skr, $length );
		$out      = array();
		foreach ( self::SUGGESTED_ACCOUNT_FIELDS as $field => $key ) {
			$out[ $field ] = $defaults[ $key ];
		}
		return $out;
	}

	/**
	 * Was ein eingerichteter Shop nach dem Update für die drei neuen Konten bekommt (LGP-0295-001).
	 *
	 * Bis zum 16.10.2026 buchte ein Download an ein Unternehmen im EU-Ausland auf das igL-Konto. Seit er eine
	 * sonstige Leistung ist, braucht er ein eigenes Konto - und ein Shop, der vor dieser Fassung eingerichtet wurde,
	 * hat dafür keinen Wert. Ohne diese Zeile wäre sein nächster Monat mit einem Download rot geworden, obwohl es in
	 * beiden Kontenrahmen ein Standardkonto gibt. Er bekommt deshalb den Vorschlag, den ein neuer Shop im Assistenten
	 * sieht: für den Kontenrahmen seiner Konten (`accounts_skr`) und in seiner Sachkontenlänge. Die Einstellungsseite
	 * kennzeichnet ihn als Vorschlag, das Begleitblatt nennt das Konto der Kanzlei; der nächste Speichervorgang legt ihn
	 * ab wie jeden anderen Wert.
	 *
	 * Bewusst NUR, wo der Schlüssel gar nicht gespeichert ist - ein geleertes Feld (`null`) ist eine Entscheidung und
	 * bleibt leer - und nur nach dem Assistenten: Während der Einrichtung zeigt Schritt 3 die Vorschläge selbst, und ein
	 * untergeschobenes Konto ließe einen Wechsel des Kontenrahmens in Schritt 2 nach einer Bestätigung für Konten
	 * fragen, die der Händler nie gesehen hat (Befund 6-2). Dieselbe Bauart wie `accounts_skr` in `Settings::all()`.
	 *
	 * Paket 3 ([801]): ebenso das Gutscheinkonto. Ohne Vorschlag wäre der erste Monat mit einem verkauften
	 * Geschenkgutschein nach dem Update rot - mit Vorschlag bucht er auf 1796/3786, und die Einstellungsseite und das
	 * Begleitblatt sagen, dass es ein Vorschlag ist.
	 *
	 * @param array<string, mixed> $stored Gespeicherte Einstellungen (ohne Standardwerte).
	 * @param array<string, mixed> $merged Dieselben mit Standardwerten.
	 * @return array<string, mixed> `$merged`, ergänzt.
	 */
	public static function fill_new_accounts( array $stored, array $merged ): array {
		if ( -1 !== (int) ( $merged['wizard']['completed_step'] ?? 0 ) ) {
			return $merged;
		}
		$skr     = 'skr04' === (string) ( $merged['accounts_skr'] ?? $merged['skr'] ?? 'skr03' ) ? 'skr04' : 'skr03';
		$length  = (int) ( $merged['account_length'] ?? 4 );
		$length  = $length >= 4 && $length <= 8 ? $length : 4;
		$vorlage = self::suggested_accounts( $skr, $length );
		foreach ( $vorlage as $field => $account ) {
			if ( ! array_key_exists( $field, $stored ) ) {
				$merged[ $field ] = $account;
			}
		}
		return $merged;
	}

	/**
	 * Move every configured account onto another Sachkontenlaenge.
	 *
	 * @param array<string, mixed> $settings Settings (or a patch) with accounts.
	 * @param int                  $length   Target length.
	 * @return array<string, mixed>
	 */
	public static function accounts_at_length( array $settings, int $length ): array {
		foreach ( array( 'revenue_accounts', 'payment_accounts' ) as $list_key ) {
			$rows = array();
			foreach ( (array) ( $settings[ $list_key ] ?? array() ) as $row ) {
				if ( null !== ( $row['account'] ?? null ) ) {
					$row['account'] = self::at_length( (int) $row['account'], $length );
				}
				// Paket 3 (LGP-5158-002, [829]): das Erloesschmaelerungskonto der Zeile wandert mit.
				if ( null !== ( $row['refund_account'] ?? null ) ) {
					$row['refund_account'] = self::at_length( (int) $row['refund_account'], $length );
				}
				$rows[] = $row;
			}
			$settings[ $list_key ] = $rows;
		}
		foreach ( self::account_keys() as $key ) {
			if ( null !== ( $settings[ $key ] ?? null ) ) {
				$settings[ $key ] = self::at_length( (int) $settings[ $key ], $length );
			}
		}
		return $settings;
	}

	/**
	 * Feste Gegenstücke SKR03 => SKR04 aus den amtlichen DATEV-Kontenrahmen „Gültig für 2026“ (SKR03 Art.-Nr. 11174,
	 * SKR04 Art.-Nr. 11175, Stand 2026-01-01; Paket 3, LGP-0220-001).
	 *
	 * Nur Konten, die beide Rahmen mit derselben Bedeutung führen - abgelesen, nicht abgeleitet: Die Klassen liegen
	 * nicht einfach um 4000 verschoben (Kleinunternehmer 8192 / 4184, Kasse 1000 / 1600). 1212/1812 und 1213/1813
	 * sind Saldofests eigene Vorschläge für Stripe und Klarna (Bankbereich, ohne Standardbezeichnung).
	 *
	 * @var array<int, int>
	 */
	private const GEGENSTUECKE = array(
		1000 => 1600, // Kasse.
		1200 => 1800, // Bank.
		1210 => 1810, // Bank 1 (Vorschlag PayPal).
		1212 => 1812, // Vorschlag Stripe.
		1213 => 1813, // Vorschlag Klarna.
		1360 => 1460, // Geldtransit.
		1410 => 1210, // Forderungen aus L+L ohne Kontokorrent (Kauf auf Rechnung, Rückbelastungen; Paket 5, LGP-7050-016).
		1796 => 3786, // Ausgegebene Geschenkgutscheine.
		4970 => 6855, // Nebenkosten des Geldverkehrs.
		8100 => 4100, // Steuerfreie Umsätze § 4 Nr. 8 ff. UStG.
		8105 => 4105, // Steuerfreie Umsätze § 4 Nr. 12 UStG.
		8110 => 4110, // Sonstige steuerfreie Umsätze Inland.
		8120 => 4120, // Steuerfreie Umsätze § 4 Nr. 1a UStG (Ausfuhr).
		8125 => 4125, // Steuerfreie innergemeinschaftliche Lieferungen.
		8150 => 4150, // Sonstige steuerfreie Umsätze.
		8192 => 4184, // Steuerfreie Erlöse Kleinunternehmer § 19 Abs. 1 UStG.
		8200 => 4200, // Erlöse.
		8290 => 4290, // Erlöse 0 % USt.
		8300 => 4300, // Erlöse 7 % USt.
		8310 => 4310, // Erlöse aus im Inland steuerpflichtigen EU-Lieferungen 7 %.
		8315 => 4315, // Erlöse aus im Inland steuerpflichtigen EU-Lieferungen 19 %.
		8320 => 4320, // Erlöse aus im anderen EU-Land steuerpflichtigen Lieferungen (OSS), 8320-8329 / 4320-4329.
		8321 => 4321,
		8322 => 4322,
		8323 => 4323,
		8324 => 4324,
		8325 => 4325,
		8326 => 4326,
		8327 => 4327,
		8328 => 4328,
		8329 => 4329,
		8331 => 4331, // Elektronische Dienstleistungen im anderen EU-Land (OSS).
		8336 => 4336, // Im anderen EU-Land steuerpflichtige sonstige Leistungen.
		8337 => 4337, // Leistungen, für die der Leistungsempfänger die Steuer schuldet.
		8338 => 4338, // Im Drittland steuerbare Leistungen.
		8339 => 4339, // Im anderen EU-Land steuerpflichtige Leistungen.
		8340 => 4340, // Erlöse 16 % USt.
		8400 => 4400, // Erlöse 19 % USt.
		// Paket 3 (LGP-5158-002, [829]): die Erlösschmälerungen - ein Rahmenwechsel trägt sie wie die Erlöse.
		8700 => 4700, // Erlösschmälerungen.
		8710 => 4710, // Erlösschmälerungen 7 % USt.
		8720 => 4720, // Erlösschmälerungen 19 % USt.
	);

	/**
	 * Das Gegenstück eines Kontos im anderen Kontenrahmen, oder null, wenn DATEV keines mit derselben Bedeutung führt
	 * (Paket 3, LGP-0220-001).
	 *
	 * Bei mehr als vier Stellen zählt ein Konto nur, wenn es das vierstellige Standardkonto mit Nullen am Ende ist -
	 * 81200 ist 8120, 81210 ist ein eigenes Unterkonto und hat kein Gegenstück.
	 *
	 * @param int    $account Konto im bisherigen Rahmen.
	 * @param string $new_skr Zielrahmen: skr03 oder skr04.
	 * @param int    $length  Sachkontenlänge.
	 */
	private static function gegenstueck( int $account, string $new_skr, int $length ): ?int {
		$ziffern = (string) $account;
		if ( strlen( $ziffern ) !== $length || $length < 4 ) {
			return null;
		}
		if ( $length > 4 && str_repeat( '0', $length - 4 ) !== substr( $ziffern, 4 ) ) {
			return null;
		}
		$basis = (int) substr( $ziffern, 0, 4 );
		$karte = 'skr04' === $new_skr ? self::GEGENSTUECKE : array_flip( self::GEGENSTUECKE );
		return isset( $karte[ $basis ] ) ? self::at_length( $karte[ $basis ], $length ) : null;
	}

	/**
	 * Move a settings patch onto another chart of accounts (Befund A-5).
	 *
	 * The merchant's set of tax rates and gateways is preserved; every account NUMBER moves into the new chart.
	 *
	 * Paket 3 (LGP-0220-001, LGP-0228-002): Hier stand „Ausfuhr, OSS and sonstige Erloese have none in any chart, so
	 * they keep their value“. Das war am amtlichen Kontenrahmen gemessen falsch - 8120/4120, 8290/4290, 8320/4320,
	 * 8340/4340 sind feste Gegenstücke -, und „behalten“ hieß: Nach dem Wechsel auf SKR04 stand ein Konto der Klasse 8
	 * im Stapel, die es im SKR04 nicht gibt, und keine Regel bemerkte es. Die Zeile „Ohne Zahlart“ bekam dazu das
	 * Geldtransitkonto, das [126] für sie ausdrücklich verbietet. Jetzt, für jedes Konto in dieser Reihenfolge:
	 *
	 *   1. das feste Gegenstück im neuen Rahmen (`gegenstueck()`);
	 *   2. sonst der Vorschlag des neuen Rahmens, wo es einen gibt (19 %, 7 %, igL, Zahlarten mit Zahlungsdienst-
	 *      leister oder Geldtransit, Leistungs- und Gutscheinkonto, Geldtransit, Gebühren) - das tat der Wechsel
	 *      schon immer, und der Bestätigungskasten sagt es;
	 *   3. sonst leer. Ein Konto des alten Rahmens ist im neuen keine Antwort; ein leeres Feld fragt die Prüfliste
	 *      (R1, R2), eine falsche Nummer bucht still.
	 *
	 * Das Konto für sonstige Erlöse gehört der Saldofest-App (`APP_OWNED_KEYS`) und bleibt hier unberührt.
	 *
	 * @param array<string, mixed> $settings Settings (or a patch) with accounts.
	 * @param string               $new_skr  Target chart: skr03 or skr04.
	 * @param int                  $length   Sachkontenlaenge of the shop.
	 * @return array<string, mixed> The same array with remapped accounts.
	 */
	public static function remap_accounts_to_skr( array $settings, string $new_skr, int $length = 4 ): array {
		$defaults = self::defaults_for_skr( $new_skr, $length );
		$umsetzen = static function ( $account, ?int $vorschlag ) use ( $new_skr ): ?int {
			if ( null !== $account && '' !== $account ) {
				// Durchsicht Paket 3: das Gegenstück in der Länge, in der das Konto steht - die Länge folgt danach
				// (`apply_length_change()`), wie im Dienst. Bis hierher galt die neue Länge, und wer Rahmen und Länge in
				// einem Speichern wechselte, verlor jedes Gegenstück.
				$gegen = self::gegenstueck( (int) $account, $new_skr, strlen( (string) (int) $account ) );
				if ( null !== $gegen ) {
					return $gegen;
				}
			}
			return $vorschlag;
		};

		$revenue = array();
		foreach ( (array) ( $settings['revenue_accounts'] ?? array() ) as $row ) {
			$rate      = (float) $row['rate'];
			$vorschlag = null;
			if ( abs( $rate - 19.0 ) < 0.001 ) {
				$vorschlag = $defaults['revenue_19'];
			} elseif ( abs( $rate - 7.0 ) < 0.001 ) {
				$vorschlag = $defaults['revenue_7'];
			}
			$zeile = array(
				'rate'    => $rate,
				'account' => $umsetzen( $row['account'] ?? null, $vorschlag ),
			);
			// Paket 3 (LGP-5158-002, [829]): ein Erloesschmaelerungskonto auf sein Gegenstueck (8720/4720, 8710/4710) - ohne
			// eines bleibt die Zeile leer, also bucht die Erstattung wieder gegen das Erloeskonto, wie ohne Eintrag.
			$erstattung = null === ( $row['refund_account'] ?? null ) || '' === $row['refund_account'] ? null : $umsetzen( $row['refund_account'], null );
			if ( null !== $erstattung ) {
				$zeile['refund_account'] = $erstattung;
			}
			$revenue[] = $zeile;
		}

		$payments = array();
		foreach ( (array) ( $settings['payment_accounts'] ?? array() ) as $row ) {
			$gateway_id = trim( (string) $row['gateway_id'] );
			// [126]: Für Bestellungen ohne Zahlart gibt es keinen Vorschlag - nur der Händler weiß, wo das Geld
			// eingeht. Ein Wechsel darf ihn nicht nachholen.
			$vorschlag  = '' === $gateway_id ? null : self::zahlart_vorschlag( $gateway_id, $defaults );
			$payments[] = array_merge(
				$row,
				array( 'account' => $umsetzen( $row['account'] ?? null, $vorschlag ) )
			);
		}

		$settings['revenue_accounts'] = $revenue;
		$settings['payment_accounts'] = $payments;
		$mit_vorschlag                = array(
			'zero_rate_eu_b2b_account' => $defaults['igl'],
			'transit_account'          => $defaults['transit'],
			'fee_account'              => $defaults['fee_account'],
		);
		foreach ( self::SUGGESTED_ACCOUNT_FIELDS as $field => $key ) {
			$mit_vorschlag[ $field ] = $defaults[ $key ];
		}
		foreach ( $mit_vorschlag as $field => $vorschlag ) {
			$settings[ $field ] = $umsetzen( $settings[ $field ] ?? null, $vorschlag );
		}
		foreach ( self::OHNE_VORSCHLAG as $field ) {
			$settings[ $field ] = $umsetzen( $settings[ $field ] ?? null, null );
		}
		$settings['accounts_skr'] = $new_skr;
		return $settings;
	}

	/**
	 * Der Vorschlag für ein Erlösschmälerungskonto eines Satzes (Paket 3, LGP-5158-002, [829]): SKR03 8720 / SKR04 4720
	 * „Erlösschmälerungen 19 % USt“, 8710 / 4710 „… 7 % USt“ (DATEV-Kontenrahmen 2026, Automatikkonten), in der
	 * Sachkontenlänge - oder null für jeden anderen Satz.
	 *
	 * Ein Vorschlag, der unter dem Feld steht, nicht im Feld: Leer bucht die Erstattung wie bisher gegen das Erlöskonto, und
	 * ob eine Kanzlei Erlösschmälerungen getrennt führt, entscheidet sie ([728]).
	 *
	 * @param string $skr    Chart of accounts: skr03 or skr04.
	 * @param float  $rate   Steuersatz in Prozent.
	 * @param int    $length Sachkontenlaenge (4-8).
	 */
	public static function erstattung_vorschlag( string $skr, float $rate, int $length = 4 ): ?int {
		$skr04 = 'skr04' === $skr;
		if ( abs( $rate - 19.0 ) < 0.001 ) {
			return self::at_length( $skr04 ? 4720 : 8720, $length );
		}
		if ( abs( $rate - 7.0 ) < 0.001 ) {
			return self::at_length( $skr04 ? 4710 : 8710, $length );
		}
		return null;
	}

	/**
	 * Die Einzelkonten des Plugins ohne Vorschlag: Ein Wechsel des Kontenrahmens setzt sie auf ihr Gegenstück oder
	 * leert sie (Paket 3, LGP-0220-001).
	 *
	 * @var array<int, string>
	 */
	private const OHNE_VORSCHLAG = array(
		'zero_rate_export_account',
		'zero_rate_domestic_account',
		'oss_revenue_account',
		// Durchsicht Paket 3 (17.10.2026): fehlte - nach einem Wechsel buchte die Steuer eines anderen Staats still auf die
		// Nummer des alten Rahmens (`RahmenwechselTraegtJedesKontoTest`).
		'foreign_tax_account',
	);

	/**
	 * The keys a chart switch touches, as a patch (Befund 6-2).
	 *
	 * The remapper answers with the WHOLE array it was handed, and
	 * both list keys are always present in that answer. Handing it a patch
	 * that carries no accounts - the wizard's step 2 posts none - would
	 * therefore return two EMPTY lists, and Settings::update() replaces lists
	 * wholesale: the merchant's mapping would be deleted by a chart switch.
	 * This returns only what the switch decided, so the caller merges it onto
	 * a patch instead of replacing one.
	 *
	 * @param array<string, mixed> $accounts Settings holding the accounts to carry.
	 * @param string               $new_skr  Target chart: skr03 or skr04.
	 * @param int                  $length   Sachkontenlaenge of the shop.
	 * @return array<string, mixed>
	 */
	public static function remap_patch( array $accounts, string $new_skr, int $length = 4 ): array {
		$remapped = self::remap_accounts_to_skr( $accounts, $new_skr, $length );
		$patch    = array();
		$keys     = array_merge(
			array( 'revenue_accounts', 'payment_accounts', 'zero_rate_eu_b2b_account', 'transit_account', 'fee_account', 'accounts_skr' ),
			self::OHNE_VORSCHLAG,
			array_keys( self::SUGGESTED_ACCOUNT_FIELDS )
		);
		foreach ( $keys as $key ) {
			$patch[ $key ] = $remapped[ $key ];
		}
		return $patch;
	}

	/**
	 * Whether any account has been chosen yet (Befund 6-2).
	 *
	 * Decides whether a chart switch has anything to carry. During the first
	 * pass of the wizard - step 2 before step 3 - it has not, and demanding a
	 * confirmation there would ask the merchant to approve the migration of
	 * accounts that do not exist.
	 *
	 * @param array<string, mixed> $settings Stored settings.
	 */
	public static function has_stored_accounts( array $settings ): bool {
		if ( array() !== (array) ( $settings['revenue_accounts'] ?? array() ) ) {
			return true;
		}
		if ( array() !== (array) ( $settings['payment_accounts'] ?? array() ) ) {
			return true;
		}
		foreach ( self::account_keys() as $key ) {
			if ( null !== ( $settings[ $key ] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Distinct tax rates configured in WooCommerce, split by destination.
	 *
	 * Befund I-4: this used to read the rate column alone. A shop with EU
	 * distance-selling tax classes therefore got a mandatory revenue account
	 * for every foreign rate - twenty and more empty required fields, none
	 * of them with a proposal, while the error text recommended "den
	 * Vorschlag übernehmen". Filling them in would even switch the OSS
	 * handling off, because a configured rate wins over the OSS branch in
	 * LinePipeline::revenue_account().
	 *
	 * Foreign EU rates never needed an account of their own: they book
	 * through the OSS account (Blaupause 5.4/5.5). Rates without a country
	 * apply everywhere and stay mandatory.
	 *
	 * `foreign` sind nur noch die Saetze eines anderen EU-Landes. Britische, Schweizer
	 * und norwegische Saetze standen dort mit - und der Assistent nannte sie „EU-Steuersaetze … ueber das OSS-Konto“,
	 * obwohl sie netto als Ausfuhr und mit der Steuer auf das Konto fuer auslaendische Umsatzsteuer buchen. Sie
	 * stehen jetzt unter `drittland`.
	 *
	 * @return array{domestic: float[], foreign: array<int, array{rate: float, country: string}>, drittland: array<int, array{rate: float, country: string}>}
	 */
	public static function woo_tax_rates_split(): array {
		global $wpdb;
		// Woo core keeps rates in this table; there is no CRUD API for
		// listing all rates across classes.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only rate listing.
		$rows = $wpdb->get_results( "SELECT DISTINCT tax_rate, tax_rate_country FROM {$wpdb->prefix}woocommerce_tax_rates", ARRAY_A );
		$base = self::base_country();

		$domestic  = array();
		$foreign   = array();
		$drittland = array();
		foreach ( (array) $rows as $row ) {
			// Befund A22b-01: dieselbe Regel wie im Schreiber.
			$rate    = (float) ( \Saldofest\Extf\TextRules::round_half_away_from_zero( (float) $row['tax_rate'] * 10000 ) / 10000 );
			$country = strtoupper( trim( (string) $row['tax_rate_country'] ) );
			if ( '' === $country || $country === $base ) {
				$domestic[] = $rate;
				continue;
			}
			$eintrag = array(
				'rate'    => $rate,
				'country' => $country,
			);
			if ( \Saldofest\Extf\EuCountries::is_eu( $country ) ) {
				$foreign[ $country . '|' . (string) $rate ] = $eintrag;
			} else {
				$drittland[ $country . '|' . (string) $rate ] = $eintrag;
			}
		}
		$domestic = array_values( array_unique( $domestic ) );
		rsort( $domestic );
		ksort( $foreign );
		ksort( $drittland );
		return array(
			'domestic'  => $domestic,
			'foreign'   => array_values( $foreign ),
			'drittland' => array_values( $drittland ),
		);
	}

	/**
	 * Distinct domestic tax rates, sorted descending.
	 *
	 * @return float[]
	 */
	public static function woo_tax_rates(): array {
		return self::woo_tax_rates_split()['domestic'];
	}

	/**
	 * Der Vorschlag für „0 % — Inland“ bei einem Kleinunternehmer (Paket 3,
	 * LGP-5156-011): SKR03 8192 / SKR04 4184 „Steuerfreie Erlöse
	 * Kleinunternehmer nach § 19 Abs. 1 UStG“ (DATEV-Kontenrahmen 2026, AM),
	 * in der Sachkontenlänge - oder null, wenn der Shop kein Kleinunternehmer
	 * ist.
	 *
	 * Ohne ihn endete der erste Export eines Kleinunternehmers mit R1, obwohl
	 * Saldofest aus dem Schalter weiß, dass es einer ist. Ein Vorschlag, als
	 * Vorschlag gekennzeichnet ([728]); für Photovoltaik nach § 12 Abs. 3 UStG
	 * gibt es keinen, deshalb nur mit dem Schalter.
	 *
	 * @param string $skr    Chart of accounts: skr03 or skr04.
	 * @param int    $length Sachkontenlaenge (4-8).
	 */
	public static function kleinunternehmer_konto( string $skr, int $length ): ?int {
		if ( true !== ( \Saldofest\Invoice\InvoiceSettings::all()['issuer']['small_business'] ?? false ) ) {
			return null;
		}
		return self::at_length( 'skr04' === $skr ? 4184 : 8192, $length );
	}

	/**
	 * Die Grundwährung des Shops (ISO-Code), ohne WooCommerce die gespeicherte
	 * Option und sonst EUR (Paket 3, LGP-0416-021).
	 *
	 * Saldofest bucht nur Euro; Assistent und Aktivierungshinweis sagen es, wenn
	 * der Shop anders abrechnet - bevor jemand fünf Schritte einrichtet.
	 */
	public static function shop_waehrung(): string {
		$waehrung = function_exists( 'get_woocommerce_currency' )
			? (string) get_woocommerce_currency()
			: (string) get_option( 'woocommerce_currency', 'EUR' );
		$waehrung = strtoupper( trim( $waehrung ) );
		return '' === $waehrung ? 'EUR' : $waehrung;
	}

	/**
	 * Das Inland der Buchung: Deutschland (`EuCountries::HOME`).
	 *
	 * Public since Befund C1-2: the scan of the ORDER tables has to make the
	 * same domestic/foreign distinction as the scan of the rate table, and a
	 * second copy of "which country are we" is exactly the kind of duplicate
	 * this project keeps removing.
	 *
	 * Paket 3 (LGP-0433-004): Bis dahin las diese Funktion das Shopland von WooCommerce - und Buchung und R1 teilten nach
	 * `EuCountries::HOME`. Zwei Definitionen von „Inland“: Ein Shop mit Sitz „AT“ in WooCommerce bekam 20 % als
	 * Pflichtzeile und 19 % als Auslandssatz vorgeschlagen, gebucht wurde nach Deutschland. Saldofest bucht fuer
	 * Unternehmen mit Sitz in Deutschland; was WooCommerce anders meint, sagt Schritt 1 (`woo_sitzland()`).
	 */
	public static function base_country(): string {
		return \Saldofest\Extf\EuCountries::HOME;
	}

	/**
	 * Das Shopland, das WooCommerce fuehrt („Shop-Adresse“) - '' wenn keines eingetragen ist (Paket 3, LGP-0433-004).
	 */
	public static function woo_sitzland(): string {
		$roh = (string) get_option( 'woocommerce_default_country', '' );
		return strtoupper( trim( explode( ':', $roh )[0] ) );
	}
}
