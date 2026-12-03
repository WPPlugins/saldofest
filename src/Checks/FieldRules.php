<?php
/**
 * Field-level validation rules of the wizard, the settings form and the
 * invoice assistant (Befund I-1).
 *
 * Pure and free of WordPress, like AccountRoles and LinePipeline, so the
 * rules can be tested directly - the plugin's PHPUnit suite runs without a
 * WordPress runtime (tests/bootstrap.php). A rule therefore returns an error
 * KEY plus parameters, never a translated sentence; WizardActions turns the
 * key into the German text with __(). That is the same split PipelineException
 * and Checklist already use.
 *
 * The second reason this layer exists: every caller COLLECTS. The old code
 * threw on the first bad value, so three wrong accounts meant three complete
 * re-entries of the form (Befund I-1).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

use Saldofest\Invoice\Cii\Identifiers;

defined( 'ABSPATH' ) || exit;

/**
 * Value rules for every user-entered field. Each check returns null when the
 * value is acceptable, or array{key: string, params: array<string, mixed>}.
 */
final class FieldRules {

	public const CONSULTANT_RANGE        = 'consultant_range';
	public const CLIENT_RANGE            = 'client_range';
	public const ACCOUNT_NOT_NUMERIC     = 'account_not_numeric';
	public const ACCOUNT_LENGTH          = 'account_length';
	public const ACCOUNT_LEADING_ZERO    = 'account_leading_zero';
	public const ACCOUNT_MISSING_RATE    = 'account_missing_rate';
	public const ACCOUNT_MISSING_GATEWAY = 'account_missing_gateway';
	public const ACCOUNT_MISSING_ROLE    = 'account_missing_role';
	public const START_NUMBER_TOO_LOW    = 'start_number_too_low';
	public const TAX_ID_MISSING          = 'tax_id_missing';
	public const ISSUER_NOT_GERMANY      = 'issuer_not_germany';
	public const VAT_ID_INVALID          = 'vat_id_invalid';
	public const TAX_NUMBER_INVALID      = 'tax_number_invalid';
	public const IBAN_INVALID            = 'iban_invalid';

	/**
	 * Beraternummer: optional, 4-7 digits, 1001-9999999 (Blaupause 5.1).
	 *
	 * @param string $raw Trimmed input.
	 * @return array{value: int|null, error: array{key: string, params: array<string, mixed>}|null}
	 */
	public static function consultant( string $raw ): array {
		if ( '' === $raw ) {
			return array(
				'value' => null,
				'error' => null,
			);
		}
		if ( 1 !== preg_match( '/^\d{4,7}$/', $raw ) || (int) $raw < 1001 ) {
			return array(
				'value' => null,
				'error' => array(
					'key'    => self::CONSULTANT_RANGE,
					'params' => array(),
				),
			);
		}
		return array(
			'value' => (int) $raw,
			'error' => null,
		);
	}

	/**
	 * Mandantennummer: optional, 1-5 digits, 1-99999 (Blaupause 5.1).
	 *
	 * @param string $raw Trimmed input.
	 * @return array{value: int|null, error: array{key: string, params: array<string, mixed>}|null}
	 */
	public static function client( string $raw ): array {
		if ( '' === $raw ) {
			return array(
				'value' => null,
				'error' => null,
			);
		}
		if ( 1 !== preg_match( '/^\d{1,5}$/', $raw ) || (int) $raw < 1 ) {
			return array(
				'value' => null,
				'error' => array(
					'key'    => self::CLIENT_RANGE,
					'params' => array(),
				),
			);
		}
		return array(
			'value' => (int) $raw,
			'error' => null,
		);
	}

	/**
	 * Sachkontenlaenge: 4-8; anything else falls back to 4 (Blaupause 5.1).
	 *
	 * @param string $raw Raw input.
	 */
	public static function account_length( string $raw ): int {
		$length = (int) preg_replace( '/\D/', '', $raw );
		return $length >= 4 && $length <= 8 ? $length : 4;
	}

	/**
	 * A Sachkonto: digits only, exactly the configured length (5.3 - no
	 * Personenkonten, so the "one digit more" rule never applies here).
	 *
	 * @param string $raw    Trimmed input.
	 * @param int    $length Configured Sachkontenlaenge.
	 * @return array{value: int|null, error: array{key: string, params: array<string, mixed>}|null}
	 */
	public static function account( string $raw, int $length ): array {
		if ( 1 !== preg_match( '/^\d+$/', $raw ) ) {
			return array(
				'value' => null,
				'error' => array(
					'key'    => self::ACCOUNT_NOT_NUMERIC,
					'params' => array( 'entered' => $raw ),
				),
			);
		}
		// Paket 3 (LGP-0228-003): „0960“ wurde als Ganzzahl 960 gespeichert - das Formular sagte „Gespeichert“, danach
		// sperrte R4 mit „Konto 960 hat 3 Stellen“, und „0000“ wurde Konto 0, das der Dienst abweist. Erlös-, Zahlungs-,
		// Transit-, Gebühren- und Gutscheinkonten liegen in SKR03 und SKR04 nie im Bereich 0…; die Eingabe wird abgewiesen.
		if ( '0' === $raw[0] ) {
			return array(
				'value' => null,
				'error' => array(
					'key'    => self::ACCOUNT_LEADING_ZERO,
					'params' => array( 'entered' => $raw ),
				),
			);
		}
		if ( strlen( $raw ) !== $length ) {
			$params = array(
				'entered'       => $raw,
				'digits'        => strlen( $raw ),
				'expected'      => $length,
				// Paket 3 (LGP-0228-017): Eine Stelle mehr als die Sachkonten
				// hat in DATEV ein Personenkonto - der Sammeldebitor 10000 bei
				// Laenge 4. Der Rat „stellen Sie die Sachkontenlaenge auf 5“
				// haette dann ALLE Konten verstellt.
				'personenkonto' => strlen( $raw ) === $length + 1,
			);
			if ( strlen( $raw ) < $length ) {
				// The way out, computed here so the message can name it:
				// DATEV extends Sachkonten with trailing zeros
				// (fixtures/extf/fixture-13: 4400 -> 44000).
				//
				// LGP-0222-019: Fuer ein ZU LANGES Konto schnitt die Zeile
				// hier ab (10000 -> 1000, in SKR03 die Kasse) und nannte das
				// ebenfalls den Ausweg. Die Nullen gelten nur in die kuerzere
				// Richtung; die laengere hat keinen Ausweg, den eine Rechnung
				// kennt.
				$params['padded'] = str_pad( $raw, $length, '0', STR_PAD_RIGHT );
			}
			return array(
				'value' => null,
				'error' => array(
					'key'    => self::ACCOUNT_LENGTH,
					'params' => $params,
				),
			);
		}
		return array(
			'value' => (int) $raw,
			'error' => null,
		);
	}

	/**
	 * Revenue rows: one account per configured tax rate. Every row is
	 * checked; the caller gets ALL findings, keyed by field name.
	 *
	 * @param array<int, float>       $rates    Posted tax rates, in form order.
	 * @param array<int, string>      $accounts Posted accounts, in form order.
	 * @param int                     $length   Configured Sachkontenlaenge.
	 * @param array<int, string>|null $required Rate keys that must not stay
	 *                                          empty; null demands every row
	 *                                          (Befund 6-13).
	 * @param array<int, string>|null $refunds  Paket 3 (LGP-5158-002, [829]): die wahlweisen Erloesschmaelerungskonten, in
	 *                                          derselben Reihenfolge - leer heisst „wie bisher“, und eine Zeile ohne eines
	 *                                          traegt den Schluessel nicht. null: das Formular bot sie nicht an.
	 * @return array{rows: array<int, array{rate: float, account: int|null, refund_account?: int}>, errors: array<string, array{key: string, params: array<string, mixed>}>}
	 */
	public static function collect_revenue( array $rates, array $accounts, int $length, ?array $required = null, ?array $refunds = null ): array {
		$rows     = array();
		$errors   = array();
		$accounts = array_values( $accounts );
		$refunds  = null === $refunds ? null : array_values( $refunds );
		foreach ( array_values( $rates ) as $index => $rate ) {
			$erstattung = array();
			$roh        = null === $refunds ? '' : trim( (string) ( $refunds[ $index ] ?? '' ) );
			if ( '' !== $roh ) {
				$geprueft = self::account( $roh, $length );
				if ( null !== $geprueft['error'] ) {
					$errors[ 'revenue_refund_account.' . $index ] = $geprueft['error'];
				} else {
					$erstattung = array( 'refund_account' => (int) $geprueft['value'] );
				}
			}
			$raw   = trim( (string) ( $accounts[ $index ] ?? '' ) );
			$field = 'revenue_account.' . $index;
			if ( '' === $raw ) {
				// Befund 6-13: EVERY rate of the WooCommerce tax table was a
				// mandatory row. A shop that still carries the 16 % of 2020,
				// or a 5 % class nobody deleted, could not finish the setup
				// at all - for a rate no order has ever booked, and for
				// which no chart of accounts offers a standard account, so
				// the row had no proposal either. Required is what a
				// booking needs: a rate that is stored, or that an order in
				// the exportable window really carries.
				if ( null === $required || in_array( self::rate_key( (float) $rate ), $required, true ) ) {
					$errors[ $field ] = array(
						'key'    => self::ACCOUNT_MISSING_RATE,
						'params' => array( 'rate' => (float) $rate ),
					);
				}
				$rows[] = array(
					'rate'    => (float) $rate,
					'account' => null,
				) + $erstattung;
				continue;
			}
			$check = self::account( $raw, $length );
			if ( null !== $check['error'] ) {
				$errors[ $field ] = $check['error'];
			}
			$rows[] = array(
				'rate'    => (float) $rate,
				'account' => $check['value'],
			) + $erstattung;
		}
		return array(
			'rows'   => $rows,
			'errors' => $errors,
		);
	}

	/**
	 * The key a rate is known by - the same rounding SettingsRows uses, so
	 * "19" and "19.0000" are one rate and not two (Befund 6-13).
	 *
	 * @param float $rate Tax rate in percent.
	 */
	public static function rate_key( float $rate ): string {
		return number_format( $rate, 4, '.', '' );
	}

	/**
	 * Payment rows: one account per active gateway. Every row is checked.
	 *
	 * @param array<int, string> $gateways Posted gateway ids, in form order.
	 * @param array<int, string> $titles   Posted gateway titles, kept with the row.
	 * @param array<int, string> $accounts Posted accounts, in form order.
	 * @param int                $length   Configured Sachkontenlaenge.
	 * @return array{rows: array<int, array{gateway_id: string, title: string, account: int|null}>, errors: array<string, array{key: string, params: array<string, mixed>}>}
	 */
	public static function collect_payments( array $gateways, array $titles, array $accounts, int $length ): array {
		$rows     = array();
		$errors   = array();
		$accounts = array_values( $accounts );
		$titles   = array_values( $titles );
		foreach ( array_values( $gateways ) as $index => $gateway_id ) {
			$raw   = trim( (string) ( $accounts[ $index ] ?? '' ) );
			$field = 'payment_account.' . $index;
			$title = trim( (string) ( $titles[ $index ] ?? '' ) );
			if ( '' === $raw ) {
				// Paket 3 (LGP-0228-022): Die Zeile fuer Bestellungen ohne
				// Zahlart hat bewusst keinen Vorschlag ([126]) - nur der
				// Haendler weiss, wo dieses Geld eingeht. Als Pflichtzeile
				// sperrte sie den Assistenten mit allen Vorschlaegen, bis er ein
				// Konto erfand. Gebraucht wird es erst, wenn ein Monat eine
				// solche Bestellung mit Betrag bucht; dann haelt R2 an und
				// nennt sie.
				if ( '' !== trim( (string) $gateway_id ) ) {
					$errors[ $field ] = array(
						'key'    => self::ACCOUNT_MISSING_GATEWAY,
						'params' => array( 'title' => '' !== $title ? $title : (string) $gateway_id ),
					);
				}
				$rows[] = array(
					'gateway_id' => (string) $gateway_id,
					'title'      => $title,
					'account'    => null,
				);
				continue;
			}
			$check = self::account( $raw, $length );
			if ( null !== $check['error'] ) {
				$errors[ $field ] = $check['error'];
			}
			// Befund 6-12: the title was read from the form, used once for an
			// error message and then dropped. Everything that names a payment
			// method afterwards - the settings screen, the wizard summary,
			// the Begleitblatt the Kanzlei reads - therefore fell back to the
			// technical id: "bacs" instead of "Ueberweisung". The shop knows
			// the name at the moment of saving; that is the moment to keep it.
			$rows[] = array(
				'gateway_id' => (string) $gateway_id,
				'title'      => $title,
				'account'    => $check['value'],
			);
		}
		return array(
			'rows'   => $rows,
			'errors' => $errors,
		);
	}

	/**
	 * A single named account field (igL, Ausfuhr, OSS, Geldtransit,
	 * Gebuehren).
	 *
	 * @param string $raw      Trimmed input.
	 * @param int    $length   Configured Sachkontenlaenge.
	 * @param bool   $required Whether an empty value is a finding.
	 * @param string $role     Role label for the message ("Geldtransitkonto").
	 * @return array{value: int|null, error: array{key: string, params: array<string, mixed>}|null}
	 */
	public static function named_account( string $raw, int $length, bool $required, string $role ): array {
		if ( '' === $raw ) {
			return array(
				'value' => null,
				'error' => $required
					? array(
						'key'    => self::ACCOUNT_MISSING_ROLE,
						'params' => array( 'role' => $role ),
					)
					: null,
			);
		}
		return self::account( $raw, $length );
	}

	/**
	 * Invoice start number: must lie above every number already drawn.
	 *
	 * @param int $next    Requested start number.
	 * @param int $highest Highest sequential number already consumed.
	 * @return array{key: string, params: array<string, mixed>}|null
	 */
	public static function start_number( int $next, int $highest ): ?array {
		if ( $next > $highest ) {
			return null;
		}
		return array(
			'key'    => self::START_NUMBER_TOO_LOW,
			'params' => array( 'highest' => $highest ),
		);
	}

	/**
	 * Saldofest rechnet fuer Haendler mit Sitz in Deutschland (Paket 4, LGP-6017-010). Rein.
	 *
	 * Die Steuerlogik behandelt Deutschland fest als Inland (Steuersaetze, OSS, § 13b, DATEV-Konten). Ein Aussteller mit
	 * Sitz in Oesterreich bekaeme Rechnungen mit deutscher Umsatzsteuer. P-8-043 hatte das Land als freie Auswahl
	 * gelassen; dieser Grund traegt nicht mehr.
	 *
	 * @param string $land ISO-Laenderkuerzel des Ausstellers.
	 * @return array{key: string, params: array<string, mixed>}|null
	 */
	public static function issuer_country( string $land ): ?array {
		$land = strtoupper( trim( $land ) );
		if ( '' === $land || 'DE' === $land ) {
			return null;
		}
		return array(
			'key'    => self::ISSUER_NOT_GERMANY,
			'params' => array( 'country' => $land ),
		);
	}

	/**
	 * Paragraph 14 UStG: an invoice needs either the VAT id or the tax number.
	 *
	 * @param string $vat_id     Trimmed USt-IdNr.
	 * @param string $tax_number Trimmed Steuernummer.
	 * @return array{key: string, params: array<string, mixed>}|null
	 */
	public static function tax_identification( string $vat_id, string $tax_number ): ?array {
		if ( '' !== $vat_id || '' !== $tax_number ) {
			return null;
		}
		return array(
			'key'    => self::TAX_ID_MISSING,
			'params' => array(),
		);
	}

	/**
	 * Die Steuernummer des Ausstellers: 10 bis 13 Ziffern (Paket 3, LGP-0222-003).
	 *
	 * Im Format des Landes hat sie 10 oder 11 Ziffern (12/345/67890), bundeseinheitlich 13 (2181508150123); Schraegstriche,
	 * Leerzeichen und Bindestriche zaehlen nicht. Bis dahin nahm das Feld jeden Text an - „folgt“ oder „-“ erfuellten die
	 * Pflichtregel und standen als Steuernummer auf jeder Rechnung (BT-32). Ein leeres Feld ist in Ordnung; ob eines der
	 * beiden Felder gefuellt ist, fragt `tax_identification()`.
	 *
	 * @param string $tax_number Getrimmte Steuernummer.
	 * @return array{key: string, params: array<string, mixed>}|null
	 */
	public static function tax_number_form( string $tax_number ): ?array {
		$ziffern = preg_replace( '/[\s\/\-.]/', '', $tax_number );
		if ( '' === $tax_number || 1 === preg_match( '/^[0-9]{10,13}$/', (string) $ziffern ) ) {
			return null;
		}
		return array(
			'key'    => self::TAX_NUMBER_INVALID,
			'params' => array(),
		);
	}

	/**
	 * BR-CO-09 (Befund A5-8): Eine USt-IdNr. traegt ein Laenderpraefix.
	 *
	 * Die Regel darueber fragt nur, ob EINES der beiden Felder gefuellt
	 * ist. Was drinsteht, fragte bis heute niemand - und BR-CO-09 ist
	 * in EN 16931 fatal, also scheitert die Rechnung spaeter beim
	 * Empfaenger statt hier beim Eintippen.
	 *
	 * Ein leeres Feld ist in Ordnung: Paragraph 14 UStG laesst die
	 * Steuernummer als Alternative zu, und darueber wacht
	 * tax_identification().
	 *
	 * @param string $vat_id Trimmed USt-IdNr.
	 * @return array{key: string, params: array<string, mixed>}|null
	 */
	public static function vat_identification( string $vat_id ): ?array {
		/*
		 * Paket 3 (LGP-0222-002): Dieses Feld gehoert dem AUSSTELLER, und
		 * Saldofest stellt Rechnungen nur fuer deutsche Aussteller aus. Hier
		 * stand `Identifiers::vat_id_is_valid()` - die Form, die irgendein
		 * EU-Land vergibt: „DE12“, „DEXYZ“, eine Ziffer zu wenig oder eine
		 * oesterreichische Nummer gingen durch und standen auf jeder Rechnung.
		 * Die deutsche USt-IdNr. ist DE und neun Ziffern (§ 27a UStG, BZSt).
		 * Die Pruefziffer rechnet die Regel bewusst nicht nach: Sie wuerde die
		 * Beispielnummer DE123456789 abweisen, mit der Proben und Anleitungen
		 * arbeiten, und eine echte Nummer hat das BZSt ohnehin vergeben.
		 */
		if ( '' === $vat_id || 1 === preg_match( '/^DE[0-9]{9}$/', Identifiers::compact( $vat_id ) ) ) {
			return null;
		}
		return array(
			'key'    => self::VAT_ID_INVALID,
			'params' => array(
				// Die Wirtschafts-Identifikationsnummer (§ 139c AO) beginnt wie die USt-IdNr. und traegt fuenf Ziffern mehr.
				'wirtschafts_id' => 1 === preg_match( '/^DE[0-9]{9}[0-9]{5}$/', Identifiers::compact( $vat_id ) ),
			),
		);
	}

	/**
	 * ISO 13616-1 (Befund A5-8): Eine IBAN hat eine Pruefziffer.
	 *
	 * Sie stand bis heute ungeprueft im Formular, ging ungeprueft ins
	 * XML und ungeprueft auf den sichtbaren Bogen - und die Kundin
	 * ueberweist danach ins Leere. Die einzige IBAN-Regel im Baum war
	 * ein Nichtleer-Test.
	 *
	 * @param string $iban Trimmed IBAN, beliebig geschrieben.
	 * @return array{key: string, params: array<string, mixed>}|null
	 */
	public static function iban( string $iban ): ?array {
		if ( '' === $iban || Identifiers::iban_is_valid( $iban ) ) {
			return null;
		}
		return array(
			'key'    => self::IBAN_INVALID,
			'params' => array(),
		);
	}
}
