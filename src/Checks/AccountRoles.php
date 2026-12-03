<?php
/**
 * Which two accounts meet in the same booking line (Befund A-6, Regel R10).
 *
 * A booking moves value between two accounts; a line whose Konto equals its
 * Gegenkonto is not a booking at all. The first version of this rule asked
 * whether an account holds two ROLES, which was too broad and blocked a
 * correct setup: a payment method without a payment service provider is
 * prefilled onto the Geldtransit account on purpose (Blaupause 5.4), and
 * those two never appear in one line together.
 *
 * Pure and free of WordPress, so it can be tested directly. The twin lives
 * in saas/lib/close/run.ts.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

use Saldofest\Extf\PaymentGateways;
use Saldofest\Prefill;

defined( 'ABSPATH' ) || exit;

/**
 * Finds account numbers that would book onto themselves.
 */
final class AccountRoles {

	/**
	 * The pairs that actually meet in one line:
	 *
	 *   Umsatz-/Erstattungszeile  Zahlartkonto   x Erloeskonto
	 *   Gutscheinzeile            Zahlartkonto   x Gutscheinkonto
	 *   Gebuehrenzeile            Gebuehrenkonto x Zahlartkonto eines PSP
	 *   Auszahlungszeile          Geldtransit    x Zahlartkonto eines PSP
	 *
	 * Die Entscheidungszeile (sonstige Erloese x Zahlartkonto eines PSP) bucht nur die Saldofest-App, und nur sie kennt
	 * das Konto der sonstigen Erloese; sie prueft das Paar selbst (`saas/lib/close/dienst-konten.ts`). Bis Paket 3 ([829],
	 * LGP-1011-013) stand es auch hier - gegen ein lokales Feld, das immer leer war.
	 *
	 * Paket 3 ([801]): Die Erloeskonten kommen aus `ROLE_OF_KEY` - bis dahin
	 * stand hier eine eigene Liste der vier Null-Satz-Konten, und die drei
	 * Konten der sonstigen Leistungen (LGP-0295-001) fehlten darin: Ein
	 * Zahlartkonto, das zugleich Leistungskonto war, buchte von sich auf sich,
	 * und R10 schwieg. Das Gutscheinkonto ist kein Erloeskonto, trifft das
	 * Zahlartkonto aber in derselben Zeile - eigene Rolle, dieselbe Frage.
	 *
	 * Paket 3 (LGP-0411-006): Jede Kollision traegt die Zahlarten, deren Konto
	 * sie ist (`gateways`: Kennung und Titel). R10 nannte nur die Nummer und die
	 * Rollen - bei fuenf Zahlarten musste der Haendler jede Zeile ansehen, und
	 * die Browsersuche findet Werte in Eingabefeldern nicht.
	 *
	 * @param array<string, mixed> $settings Settings JSON.
	 * @return array<int, array{account: int, subject: string, other: string, gateways: array<int, array{gateway_id: string, title: string}>}>
	 *         subject/other are role KEYS; the caller translates them.
	 */
	public static function collisions( array $settings ): array {
		$revenue = array();
		foreach ( (array) ( $settings['revenue_accounts'] ?? array() ) as $row ) {
			// Paket 3 (LGP-5158-002, [829]): das Erloesschmaelerungskonto steht in der Erstattungszeile dem Zahlartkonto
			// gegenueber wie das Erloeskonto in der Umsatzzeile.
			foreach ( array( $row['account'] ?? null, $row['refund_account'] ?? null ) as $wert ) {
				$account = self::account( $wert );
				if ( null !== $account ) {
					$revenue[ $account ] = true;
				}
			}
		}
		foreach ( self::ROLE_OF_KEY as $key => $role ) {
			$account = 'revenue' === $role ? self::account( $settings[ $key ] ?? null ) : null;
			if ( null !== $account ) {
				$revenue[ $account ] = true;
			}
		}

		$transit = self::account( $settings['transit_account'] ?? null );
		$fee     = self::account( $settings['fee_account'] ?? null );
		$voucher = self::account( $settings['voucher_account'] ?? null );
		// Paket 3 ([805]): auslaendische Steuer - sie steht mit der Zahlart in einer Zeile, wie das Gutscheinkonto.
		$fremd = self::account( $settings['foreign_tax_account'] ?? null );

		$found  = array();
		$merken = static function ( string $key, int $account, string $subject, string $other, array $row ) use ( &$found ): void {
			if ( ! isset( $found[ $key ] ) ) {
				$found[ $key ] = array(
					'account'  => $account,
					'subject'  => $subject,
					'other'    => $other,
					'gateways' => array(),
				);
			}
			$found[ $key ]['gateways'][] = array(
				'gateway_id' => (string) ( $row['gateway_id'] ?? '' ),
				'title'      => (string) ( $row['title'] ?? '' ),
			);
		};
		foreach ( (array) ( $settings['payment_accounts'] ?? array() ) as $row ) {
			$account = self::account( $row['account'] ?? null );
			if ( null === $account ) {
				continue;
			}
			if ( isset( $revenue[ $account ] ) ) {
				$merken( $account . '|revenue', $account, 'payment', 'revenue', (array) $row );
			}
			if ( null !== $voucher && $account === $voucher ) {
				$merken( $account . '|voucher', $account, 'payment', 'voucher', (array) $row );
			}
			if ( null !== $fremd && $account === $fremd ) {
				$merken( $account . '|foreign_tax', $account, 'payment', 'foreign_tax', (array) $row );
			}
			$kind = PaymentGateways::kind( (string) ( $row['gateway_id'] ?? '' ) );
			if ( ! PaymentGateways::is_psp( $kind ) ) {
				// Without a provider there is neither a fee line nor a payout
				// line nor a decision line for this gateway - and booking it
				// straight onto Geldtransit is the intended prefill.
				continue;
			}
			foreach ( array(
				'transit' => $transit,
				'fee'     => $fee,
			) as $role => $other ) {
				if ( null !== $other && $account === $other ) {
					$merken( $account . '|' . $role, $account, 'psp_payment', $role, (array) $row );
				}
			}
		}
		ksort( $found );
		return array_values( $found );
	}

	/**
	 * Welche Rolle ein Konto aus `Prefill::account_keys()` spielt.
	 *
	 * Rollen-SCHLUESSEL, wie bei `collisions()` - der Aufrufer uebersetzt sie.
	 * Die vier Null-Satz-Konten sind Erloeskonten; die drei uebrigen tragen
	 * ihren Namen selbst.
	 *
	 * @var array<string, string>
	 */
	private const ROLE_OF_KEY = array(
		'zero_rate_eu_b2b_account'                => 'revenue',
		'zero_rate_export_account'                => 'revenue',
		'zero_rate_domestic_account'              => 'revenue',
		'oss_revenue_account'                     => 'revenue',
		// LGP-0295-001: die Konten der sonstigen Leistungen sind Erloeskonten.
		'zero_rate_eu_service_account'            => 'revenue',
		'zero_rate_third_country_service_account' => 'revenue',
		'oss_service_account'                     => 'revenue',
		// Paket 3 ([801]): kein Erloeskonto - ausgegebene Mehrzweck-Gutscheine, eine Verbindlichkeit.
		'voucher_account'                         => 'voucher',
		// Paket 3 ([805], LGP-0301-002): auslaendische Umsatzsteuer - kein Erloes; die Kanzlei ordnet das Konto zu.
		'foreign_tax_account'                     => 'foreign_tax',
		'transit_account'                         => 'transit',
		'fee_account'                             => 'fee',
	);

	/**
	 * Die Rollen, deren Konten nur der Dienst bucht (LGP-0301-003, [818]).
	 *
	 * Der Stapel des Plugins bucht Bestellungen und Erstattungen: Zahlartkonto an Erloes-, Gutschein- oder Steuerkonto.
	 * Gebuehren-, Auszahlungs- und Entscheidungszeilen entstehen nur im Dienst (siehe `collisions()`); das Plugin-Blatt
	 * sagt seit P-9-001 selbst, dass es auf Gebuehren- und Sonstige-Erloese-Konto nie bucht. Trotzdem hielten R4 und R10
	 * den kostenlosen Export wegen dieser drei Konten an - mit der Begruendung, sie stuenden in derselben Buchungszeile
	 * bzw. DATEV nehme die Datei so nicht an, beides fuer diese Datei falsch. Seither erhebt das Plugin R4 und R10 nur
	 * ueber Konten, die sein Stapel bucht, und der Dienst prueft die drei, die nur er bucht (`saas/lib/close/dienst-konten.ts`).
	 *
	 * Paket 3 ([829], LGP-1011-013): Die dritte Rolle, `misc`, fuehrt das Plugin nicht mehr - das Konto der sonstigen
	 * Erloese gehoert der App, und das Plugin hat kein Feld dafuer.
	 *
	 * @var array<int, string>
	 */
	public const NUR_DIENST = array( 'transit', 'fee' );

	/**
	 * Ob der Stapel des Plugins ein Konto mit diesen Rollen bucht (LGP-0301-003, [818]).
	 *
	 * @param array<int, string> $roles Rollen-Schluessel eines Kontos.
	 */
	public static function bucht_der_stapel( array $roles ): bool {
		return array() !== array_diff( $roles, self::NUR_DIENST );
	}

	/**
	 * Erloesrollen, die die Kanzlei getrennt melden muss: die Satzzeilen und die Konten der Null-Saetze, des OSS, der
	 * sonstigen Leistungen, der Gutscheine und der auslaendischen Steuer (Paket 3, [819], LGP-2380-001).
	 *
	 * @var array<int, string>
	 */
	private const ERLOESROLLEN = array(
		'zero_rate_eu_b2b_account',
		'zero_rate_export_account',
		'zero_rate_domestic_account',
		'oss_revenue_account',
		'zero_rate_eu_service_account',
		'zero_rate_third_country_service_account',
		'oss_service_account',
		'voucher_account',
		'foreign_tax_account',
	);

	/**
	 * R28 als reine Regel: ein Konto in zwei Erloesrollen, die in verschiedene Kennzahlen der Voranmeldung oder in die
	 * Zusammenfassende Meldung gehoeren (Paket 3, [819], LGP-2380-001).
	 *
	 * Wer ins leere Feld „0 % — Ausfuhr Drittland“ die 8125 des Feldes darueber eintrug, buchte jede Ausfuhr still als
	 * innergemeinschaftliche Lieferung - Kz 41 statt 43. R10 sieht das nicht: Es fragt Konten, die in DERSELBEN
	 * Buchungszeile zusammentreffen. Eine Ausnahme: OSS-Waren und elektronische Dienstleistungen im OSS trennt der
	 * Buchungsschluessel (240, 250), dasselbe Konto ist dort kein Fehler.
	 *
	 * Paket 3 (LGP-5158-002, [829]): Das Erloesschmaelerungskonto eines Satzes (`revenue_accounts.N.refund_account`) gehoert
	 * zu dessen Kennzahl - auf dem Erloeskonto desselben Satzes ist es kein Fehler (dann bucht die Erstattung wie ohne).
	 * Auf dem Konto eines anderen Satzes oder einer anderen Rolle schon: Ein Automatikkonto rechnet einen Satz, und eine
	 * Erstattung zu 7 % auf dem 19-%-Konto minderte die Steuer falsch.
	 *
	 * @param array<string, mixed> $settings Einstellungen.
	 * @return array<int, array{account: int, felder: array<int, string>}> `felder`: Pfade wie `revenue_accounts.0` oder
	 *         `revenue_accounts.0.refund_account`.
	 */
	public static function erloeskollisionen( array $settings ): array {
		$je_konto = array();
		foreach ( (array) ( $settings['revenue_accounts'] ?? array() ) as $i => $row ) {
			$konto = self::account( $row['account'] ?? null );
			if ( null !== $konto ) {
				$je_konto[ $konto ][] = 'revenue_accounts.' . $i;
			}
			$erstattung = self::account( $row['refund_account'] ?? null );
			if ( null !== $erstattung ) {
				$je_konto[ $erstattung ][] = 'revenue_accounts.' . $i . '.refund_account';
			}
		}
		foreach ( self::ERLOESROLLEN as $feld ) {
			$konto = self::account( $settings[ $feld ] ?? null );
			if ( null !== $konto ) {
				$je_konto[ $konto ][] = $feld;
			}
		}
		$aus = array();
		foreach ( $je_konto as $konto => $felder ) {
			// Eine Rolle je Satz: Erloes- und Erloesschmaelerungskonto derselben Zeile gehoeren zusammen.
			$rollen        = array_values( array_unique( array_map( static fn( string $pfad ): string => (string) preg_replace( '/\.refund_account$/', '', $pfad ), $felder ) ) );
			$ohne_oss_paar = array_values( array_diff( $rollen, array( 'oss_service_account' ) ) );
			$nur_oss       = array( 'oss_revenue_account' ) === $ohne_oss_paar && in_array( 'oss_service_account', $rollen, true );
			if ( count( $rollen ) < 2 || $nur_oss ) {
				continue;
			}
			$aus[] = array(
				'account' => (int) $konto,
				'felder'  => $felder,
			);
		}
		return $aus;
	}

	/**
	 * Every configured account, deduplicated and sorted - the input of the
	 * length check R4. Server-side four of these were missing (Befund A-9).
	 *
	 * @param array<string, mixed> $settings Settings JSON.
	 * @return array<int, int>
	 */
	public static function all_accounts( array $settings ): array {
		// Befund G3-02: Eine Liste, nicht zwei. Die Rollen kamen dazu, und
		// zwei Schleifen ueber dieselben sieben Schluessel waeren die naechste
		// Stelle, an der ein neues Konto nur in einer von beiden auftaucht.
		return array_map(
			static fn( array $eintrag ): int => $eintrag['account'],
			self::accounts_with_roles( $settings )
		);
	}

	/**
	 * Dieselben Konten, mit den ROLLEN, in denen sie hinterlegt sind
	 * (Befund G3-02).
	 *
	 * R4 nannte bis zum 21.09.2026 eine nackte Zahl: „Konto 8400 hat 4
	 * Stellen, eingestellt sind 5." Ein Haendler mit fuenfzehn hinterlegten
	 * Konten weiss danach nicht, welches Feld er suchen soll - waehrend R10
	 * zwei Zeilen darueber seit jeher die Rolle nennt. Sie stand die ganze
	 * Zeit zur Verfuegung; sie wurde nur nicht mitgegeben.
	 *
	 * Ein Konto kann in mehreren Rollen stehen (das ist nicht per se falsch -
	 * erst wenn zwei davon in DERSELBEN Buchungszeile zusammentreffen, und
	 * das ist R10). Deshalb eine Liste je Konto, nicht eine Rolle.
	 *
	 * LGP-5151-017 ([818]): Und mit dem Anker des ersten Feldes, in dem das Konto fuer den Stapel des Plugins steht. R4
	 * sprang per „Beheben“ immer auf die Sachkontenlaenge - die seltenere und folgenreichere Handlung; zum genannten
	 * Konto fuehrte kein Weg. Ein Konto nur in Rollen des Dienstes (`NUR_DIENST`) hat keinen; R4 nennt es im Plugin nicht.
	 *
	 * @param array<string, mixed> $settings Settings JSON.
	 * @return array<int, array{account: int, roles: array<int, string>, anker: string|null}>
	 *         roles sind Rollen-SCHLUESSEL; der Aufrufer uebersetzt sie.
	 */
	public static function accounts_with_roles( array $settings ): array {
		$roles = array();
		$anker = array();
		foreach ( (array) ( $settings['revenue_accounts'] ?? array() ) as $row ) {
			$account = self::account( $row['account'] ?? null );
			if ( null !== $account ) {
				$roles[ $account ]['revenue'] = true;
				$anker[ $account ]          ??= isset( $row['rate'] ) && is_numeric( $row['rate'] ) ? FixTargets::zeile_satz( (float) $row['rate'] ) : null;
			}
			// Paket 3 (LGP-5158-002, [829]): das Erloesschmaelerungskonto ist ein Erloeskonto - R4 nennt es so und springt
			// auf seine Zeile.
			$erstattung = self::account( $row['refund_account'] ?? null );
			if ( null !== $erstattung ) {
				$roles[ $erstattung ]['revenue'] = true;
				$anker[ $erstattung ]          ??= isset( $row['rate'] ) && is_numeric( $row['rate'] ) ? FixTargets::zeile_erstattung( (float) $row['rate'] ) : null;
			}
		}
		foreach ( (array) ( $settings['payment_accounts'] ?? array() ) as $row ) {
			$account = self::account( $row['account'] ?? null );
			if ( null !== $account ) {
				$roles[ $account ]['payment'] = true;
				$anker[ $account ]          ??= FixTargets::zeile_zahlart( (string) ( $row['gateway_id'] ?? '' ) );
			}
		}
		foreach ( Prefill::account_keys() as $key ) {
			$account = self::account( $settings[ $key ] ?? null );
			if ( null !== $account ) {
				// Ein Schluessel ohne Rolle waere eine stille Luecke: Das
				// Konto stuende dann ohne Rollenangabe da, und der Satz von
				// R4 waere wieder die nackte Zahl. `RolleJedesKontosTest`
				// haelt die Karte gegen `Prefill::account_keys()`.
				$rolle                       = self::ROLE_OF_KEY[ $key ] ?? 'revenue';
				$roles[ $account ][ $rolle ] = true;
				if ( ! in_array( $rolle, self::NUR_DIENST, true ) ) {
					$anker[ $account ] ??= FixTargets::feld_anker( $key );
				}
			}
		}
		ksort( $roles );
		$out = array();
		foreach ( $roles as $account => $held ) {
			$out[] = array(
				'account' => (int) $account,
				'roles'   => array_keys( $held ),
				'anker'   => $anker[ $account ] ?? null,
			);
		}
		return $out;
	}

	/**
	 * Die Rollen-Schluessel, die `accounts_with_roles()` vergeben kann.
	 *
	 * @return array<int, string>
	 */
	public static function role_keys(): array {
		return array_values( array_unique( array_merge( array( 'revenue', 'payment' ), array_values( self::ROLE_OF_KEY ) ) ) );
	}

	/**
	 * Die Einstellungsschluessel, fuer die eine Rolle hinterlegt ist.
	 *
	 * @return array<int, string>
	 */
	public static function keys_with_role(): array {
		return array_keys( self::ROLE_OF_KEY );
	}

	/**
	 * A configured account number, or null when the field is empty.
	 *
	 * @param mixed $value Raw settings value.
	 */
	private static function account( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}
		return (int) $value;
	}
}
