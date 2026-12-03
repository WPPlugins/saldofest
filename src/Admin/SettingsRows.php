<?php
/**
 * Which account rows the settings form shows (Befund K-3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Extf\PaymentGateways;
use Saldofest\Prefill;

defined( 'ABSPATH' ) || exit;

/**
 * The settings used to be a SNAPSHOT of the shop at setup time: the rows came
 * from what was stored, and WooCommerce was only ever consulted while nothing
 * was stored yet - which, after the wizard, is never again. The checklist
 * meanwhile derives its demands from the ORDERS. Those two drift apart the
 * moment anything changes, and every gap between them is a dead end: a red
 * finding whose "Beheben" link leads to a page where the demanded field does
 * not exist.
 *
 * Four ways that happened, all reproduced in the customer journey of the
 * 04.09. audit:
 *
 *   - a tax rate added after setup (7 % was),
 *   - a gateway that was not "available" at setup time because the cart was
 *     empty (Nachnahme was),
 *   - a gateway whose plugin is no longer installed but whose ORDERS are
 *     still there (two Klarna ids were),
 *   - the domestic zero rate, which had no field at all.
 *
 * The answer is a union rather than a snapshot: everything stored, plus
 * everything WooCommerce knows, plus everything the orders show. Pure and
 * free of WordPress, so it is tested directly - the same discipline as
 * Checks/AccountRoles and Sync/QueuePolicy.
 */
final class SettingsRows {

	/**
	 * Revenue rows: every stored rate, every rate WooCommerce has configured,
	 * every rate seen in the orders. Zero rates are NOT rows here - they have
	 * their own named accounts, because the destination country decides
	 * between three of them.
	 *
	 * @param array<int, array<string, mixed>> $saved    Stored revenue_accounts.
	 * @param array<int, float>                $woo      Rates configured in WooCommerce.
	 * @param array<int, float>                $observed Rates seen in orders.
	 * @param string                           $skr      Chart of accounts.
	 * @param int                              $length   Sachkontenlaenge.
	 * Befund 6-13: every row carries whether it is REQUIRED. A rate that
	 * exists only in the WooCommerce tax table has never produced a
	 * booking and therefore cannot block one - a shop that still carries
	 * the 16 % of 2020, or a 5 % class nobody deleted, could not finish
	 * the setup at all. Required is what a booking needs: a rate an order
	 * in the exportable window really carries.
	 *
	 * Paket 3 (LGP-5150-003): Hier stand auch „a rate that is stored“. Eine
	 * optionale Zeile, die der Händler leer liess, wird als `{rate, null}`
	 * gespeichert - und war damit beim naechsten Aufruf Pflicht. Die Seite
	 * nannte sie „Bestellungen buchen ihn aber bereits“ und wies jedes weitere
	 * Speichern ab, bis ein Konto fuer einen Satz erfunden war, den keine
	 * Bestellung traegt. Eine gespeicherte Zahl ist keine Buchung: Pflicht
	 * macht eine Zeile allein eine Bestellung, die den Satz bucht. Kommt eine
	 * nach dem Leeren, haelt R1 den Monat an und fuehrt hierher.
	 *
	 * @return array<int, array{rate: float, account: string, source: string, required: bool, refund_account: string}>
	 */
	public static function revenue_rows( array $saved, array $woo, array $observed, string $skr, int $length ): array {
		$defaults = Prefill::defaults_for_skr( $skr, $length );
		$rows     = array();
		$add      = static function ( float $rate, ?string $account, string $source, bool $required ) use ( &$rows ): void {
			if ( $rate <= 0.0 ) {
				return;
			}
			$key = self::rate_key( $rate );
			if ( isset( $rows[ $key ] ) ) {
				// First writer wins, but a later source may fill an empty
				// account - a stored row without a number is still a row the
				// merchant must see, and a proposal is better than nothing.
				if ( '' === $rows[ $key ]['account'] && null !== $account ) {
					$rows[ $key ]['account'] = $account;
				}
				// And a later source may make a row necessary that the first
				// one did not.
				$rows[ $key ]['required'] = $rows[ $key ]['required'] || $required;
				return;
			}
			$rows[ $key ] = array(
				'rate'     => $rate,
				'account'  => $account ?? '',
				'source'   => $source,
				'required' => $required,
			);
		};

		foreach ( $saved as $row ) {
			$account = $row['account'] ?? null;
			$add( (float) $row['rate'], null === $account || '' === $account ? null : (string) $account, 'saved', false );
		}
		foreach ( $observed as $rate ) {
			$add( (float) $rate, self::proposed_revenue( (float) $rate, $defaults ), 'orders', true );
		}
		foreach ( $woo as $rate ) {
			$add( (float) $rate, self::proposed_revenue( (float) $rate, $defaults ), 'shop', false );
		}
		// A shop with no rates at all still gets the two German standard rows
		// so the first export cannot dead-end (same rule as Prefill).
		if ( array() === $rows ) {
			foreach ( array( 19.0, 7.0 ) as $rate ) {
				$add( $rate, self::proposed_revenue( $rate, $defaults ), 'default', false );
			}
		}
		// Paket 3 (LGP-5158-002, [829]): das gespeicherte Erloesschmaelerungskonto je Satz - leer, wo keines steht.
		$erstattung = array();
		foreach ( $saved as $row ) {
			$konto = $row['refund_account'] ?? null;
			if ( null !== $konto && '' !== $konto ) {
				$erstattung[ self::rate_key( (float) $row['rate'] ) ] ??= (string) $konto;
			}
		}
		foreach ( $rows as $key => $row ) {
			$rows[ $key ]['refund_account'] = $erstattung[ $key ] ?? '';
		}
		$ordered = array_values( $rows );
		usort(
			$ordered,
			static fn( array $a, array $b ): int => $b['rate'] <=> $a['rate']
		);
		return $ordered;
	}

	/**
	 * Payment rows: every stored gateway, every gateway WooCommerce has
	 * REGISTERED (not merely "available for the current cart"), and every
	 * gateway id that appears in the orders - including ones whose plugin is
	 * long uninstalled, because their orders still have to be booked.
	 *
	 * Paket 3 (LGP-2367-001): Eine Zahlart ohne Zahlungsdienstleister bekommt
	 * das GESPEICHERTE Geldtransitkonto vorgeschlagen, nicht den Standard des
	 * Rahmens. Wer 1361 statt 1360 fuehrt, bekam sonst fuer jede neue Zahlart
	 * wieder 1360 - und „alles Uebrige laeuft ueber das Geldtransitkonto“
	 * stimmte nicht mehr.
	 *
	 * Paket 3 (LGP-0220-019): Jede Zeile traegt, ob WooCommerce die Zahlart
	 * abgeschaltet fuehrt (`abgeschaltet`). Abgeschaltet heisst: registriert,
	 * `enabled` nicht „yes“, und in keiner Bestellung des Fensters - eine
	 * Zahlart, mit der bezahlt wurde, braucht ihr Konto, gleich was der
	 * Schalter heute sagt.
	 *
	 * @param array<int, array<string, mixed>>                                     $saved      Stored payment_accounts.
	 * @param array<int, array{gateway_id: string, title: string, enabled?: bool}> $registered Gateways WooCommerce knows.
	 * @param array<int, array{gateway_id: string, title: string}>                 $observed   Gateways seen in orders.
	 * @param string                                                               $skr        Chart of accounts.
	 * @param int                                                                  $length     Sachkontenlaenge.
	 * @param int|null                                                             $transit    Gespeichertes Geldtransitkonto.
	 * @return array<int, array{gateway_id: string, title: string, account: string, source: string, abgeschaltet: bool}>
	 */
	public static function payment_rows( array $saved, array $registered, array $observed, string $skr, int $length, ?int $transit = null ): array {
		$defaults = Prefill::defaults_for_skr( $skr, $length );
		if ( null !== $transit && $transit > 0 ) {
			$defaults['transit'] = $transit;
		}
		$rows = array();
		// Befund A7-2: the empty gateway id used to be dropped here. It is
		// not a broken value - WooCommerce writes it for backend-created
		// orders and for carts a voucher covers in full - and dropping it
		// meant the checklist could demand an account the form refused to
		// offer. It gets a row like every other key; the page names it,
		// because naming belongs where the translations live.
		$add = static function ( string $gateway_id, string $title, ?string $account, string $source ) use ( &$rows ): void {
			$gateway_id = trim( $gateway_id );
			if ( isset( $rows[ $gateway_id ] ) ) {
				if ( '' === $rows[ $gateway_id ]['account'] && null !== $account ) {
					$rows[ $gateway_id ]['account'] = $account;
				}
				// A real title beats a fallback that is just the id again.
				if ( '' !== $title && $rows[ $gateway_id ]['title'] === $rows[ $gateway_id ]['gateway_id'] ) {
					$rows[ $gateway_id ]['title'] = $title;
				}
				return;
			}
			$rows[ $gateway_id ] = array(
				'gateway_id' => $gateway_id,
				'title'      => '' !== $title ? $title : $gateway_id,
				'account'    => $account ?? '',
				'source'     => $source,
			);
		};

		foreach ( $saved as $row ) {
			$account = $row['account'] ?? null;
			$add(
				(string) ( $row['gateway_id'] ?? '' ),
				(string) ( $row['title'] ?? '' ),
				null === $account || '' === $account ? null : (string) $account,
				'saved'
			);
		}
		$abgeschaltet = array();
		foreach ( $registered as $row ) {
			$id = (string) ( $row['gateway_id'] ?? '' );
			$add( $id, (string) ( $row['title'] ?? '' ), self::proposed_payment( $id, $defaults ), 'shop' );
			if ( false === ( $row['enabled'] ?? true ) ) {
				$abgeschaltet[ trim( $id ) ] = true;
			}
		}
		foreach ( $observed as $row ) {
			$id = (string) ( $row['gateway_id'] ?? '' );
			$add( $id, (string) ( $row['title'] ?? '' ), self::proposed_payment( $id, $defaults ), 'orders' );
			unset( $abgeschaltet[ trim( $id ) ] );
		}
		foreach ( $rows as $id => $row ) {
			$rows[ $id ]['abgeschaltet'] = isset( $abgeschaltet[ (string) $id ] );
		}
		$ordered = array_values( $rows );
		usort(
			$ordered,
			static function ( array $a, array $b ): int {
				// The gateway-less row is the unusual one; it goes last so
				// the list still opens with the shop's real payment methods.
				if ( ( '' === $a['gateway_id'] ) !== ( '' === $b['gateway_id'] ) ) {
					return '' === $a['gateway_id'] ? 1 : -1;
				}
				return strcmp( $a['gateway_id'], $b['gateway_id'] );
			}
		);
		return $ordered;
	}

	/**
	 * The standard revenue account of a rate, or null when there is none.
	 *
	 * @param float              $rate     Tax rate in percent.
	 * @param array<string, int> $defaults SKR defaults.
	 */
	private static function proposed_revenue( float $rate, array $defaults ): ?string {
		if ( abs( $rate - 19.0 ) < 0.001 ) {
			return (string) $defaults['revenue_19'];
		}
		if ( abs( $rate - 7.0 ) < 0.001 ) {
			return (string) $defaults['revenue_7'];
		}
		// Befund 6-13: there is no SKR standard account for any other
		// domestic rate, so there is nothing honest to propose. What was
		// missing is not a number but the sentence - see
		// `no_standard_account_hint()`.
		return null;
	}

	/**
	 * The sentence for a rate the chart of accounts has no standard
	 * account for (Befund 6-13).
	 *
	 * Pflicht ist eine Zeile seit Paket 3 nur noch durch eine Bestellung
	 * (LGP-5150-003) - also ist „Bestellungen buchen ihn bereits“ jetzt wahr,
	 * wo es steht. Und eine Zeile, die nur gespeichert ist, steht nicht
	 * zwingend in der WooCommerce-Tabelle: Der Satz fragt deshalb ihre Herkunft.
	 *
	 * @param bool   $required Whether the row blocks the setup.
	 * @param string $quelle   Woher die Zeile kommt (`saved`, `shop`, `orders`, `default`).
	 */
	public static function no_standard_account_hint( bool $required, string $quelle = 'shop' ): string {
		if ( $required ) {
			return __( 'Für diesen Steuersatz gibt es kein Standardkonto — Bestellungen buchen ihn aber bereits. Ihre Kanzlei nennt Ihnen das Konto.', 'saldofest' );
		}
		if ( 'saved' === $quelle ) {
			return __( 'Optional — dieser Steuersatz ist hier gespeichert, es bucht ihn aber keine Bestellung. Sobald eine kommt, wird die Zeile zur Pflicht.', 'saldofest' );
		}
		return __( 'Optional — dieser Steuersatz steht in Ihrer WooCommerce-Tabelle, es bucht ihn aber keine Bestellung. Sobald eine kommt, wird die Zeile zur Pflicht.', 'saldofest' );
	}

	/**
	 * Die Erlöszeilen, wie ein abgelehnter Entwurf sie zeigt: mit den
	 * eingetippten Konten, aber mit Pflicht und Herkunft der Zeile, aus der sie
	 * stammen (Befund 6-13, G3-11).
	 *
	 * Stand bis Paket 3 zweimal - in `WizardPage::step_erloeskonten()` und in
	 * `SettingsPage::render()`, Zeile fuer Zeile gleich. Zwei Abschriften
	 * derselben Regel sind die naechste Stelle, an der eine davon die Herkunft
	 * vergisst.
	 *
	 * Paket 3 (LGP-5158-002, [829]): mit den eingetippten Erloesschmaelerungskonten - oder, wenn der Entwurf keine trug,
	 * denen der Zeile.
	 *
	 * @param array<int, array<string, mixed>> $rows     Zeilen aus `revenue_rows()`.
	 * @param array<int, mixed>                $rates    Sätze des Entwurfs.
	 * @param array<int, mixed>                $accounts Konten des Entwurfs.
	 * @param array<int, mixed>|null           $refunds  Erloesschmaelerungskonten des Entwurfs, oder null.
	 * @return array<int, array{rate: float, account: string, source: string, required: bool, refund_account: string}>
	 */
	public static function aus_entwurf( array $rows, array $rates, array $accounts, ?array $refunds = null ): array {
		$nach_satz = array();
		foreach ( $rows as $row ) {
			$nach_satz[ self::rate_key( (float) $row['rate'] ) ] = $row;
		}
		$out = array();
		foreach ( array_values( $rates ) as $index => $rate ) {
			$herkunft = $nach_satz[ self::rate_key( (float) $rate ) ] ?? array();
			$out[]    = array(
				'rate'           => (float) $rate,
				'account'        => (string) ( array_values( $accounts )[ $index ] ?? '' ),
				'source'         => (string) ( $herkunft['source'] ?? 'shop' ),
				'required'       => true === ( $herkunft['required'] ?? false ),
				'refund_account' => null === $refunds
					? (string) ( $herkunft['refund_account'] ?? '' )
					: (string) ( array_values( $refunds )[ $index ] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Der Satz über den Erlösschmälerungskonten, im Assistenten und in den Einstellungen (Paket 3, LGP-5158-002, [829]).
	 */
	public static function erstattung_hinweis(): string {
		return __( 'Optional. Leer mindert eine Erstattung das Erlöskonto ihres Steuersatzes, wie bisher. Viele Kanzleien buchen Rücksendungen und Erstattungen auf ein eigenes Erlösschmälerungskonto, um die Retourenquote in der Auswertung zu sehen. Das Konto muss ein Automatikkonto desselben Steuersatzes sein — DATEV rechnet die Umsatzsteuer der Erstattung aus ihm. Stimmen Sie es mit Ihrer Kanzlei ab; OSS, innergemeinschaftliche Lieferungen, Ausfuhr und 0 % erstatten weiter gegen ihr eigenes Konto.', 'saldofest' );
	}

	/**
	 * Der Vorschlag unter einem Erlösschmälerungsfeld - oder leer, wenn der Kontenrahmen für diesen Satz keinen führt
	 * (Paket 3, LGP-5158-002, [829]).
	 *
	 * @param string $skr    Kontenrahmen der Konten.
	 * @param float  $rate   Steuersatz in Prozent.
	 * @param int    $length Sachkontenlänge.
	 */
	public static function erstattung_vorschlag_satz( string $skr, float $rate, int $length ): string {
		$vorschlag = Prefill::erstattung_vorschlag( $skr, $rate, $length );
		if ( null === $vorschlag ) {
			return __( 'Für diesen Steuersatz führt der DATEV-Standardkontenrahmen kein Erlösschmälerungskonto; Ihre Kanzlei nennt Ihnen eines.', 'saldofest' );
		}
		return sprintf(
			/* translators: %s: suggested account */
			__( 'Vorschlag nach DATEV-Standard: %s.', 'saldofest' ),
			(string) $vorschlag
		);
	}

	/**
	 * The sentence under the delivery checkbox, in the assistant and in the
	 * settings: what happens with the tick and what without (P-9-046,
	 * P-9-055). Beide Stellen sagten nur "anhaengen" - was ohne Haken
	 * geschieht und dass die Rechnung bei zwei WooCommerce-Mails an beiden
	 * haengt, stand nirgends.
	 *
	 * Paket 4 (LGP-5152-001, LGP-5159-006, LGP-0418-007): Die Rechnung haengt seither nur an der ERSTEN Bestellmail nach
	 * der Ausstellung (`Delivery::anhang_erlaubt()`) - „an beiden (dieselbe Datei, dieselbe Nummer)“ beschrieb das alte
	 * Verhalten. Und „an der Bestellbestätigung“ stimmte in Shops mit Germanized nicht: Dort geht die Bestaetigung vor der
	 * Zahlung hinaus, und die Rechnung reist mit „Zahlung erhalten“.
	 */
	public static function versand_hinweis(): string {
		return __( 'Mit Haken hängt die Rechnung an der ersten Bestellmail Ihres Shops nach der Ausstellung — meist an der Bestellbestätigung, in Shops mit Germanized an der Mail „Zahlung erhalten“. Spätere Statusmails, etwa zu „Abgeschlossen“, tragen sie nicht noch einmal; die Bestelldetails, die Sie in der Bestellung unter „Bestellaktionen“ an die Kundschaft senden, tragen sie immer. Folgt keine solche Mail, versendet Saldofest die Rechnung als eigene E-Mail, frühestens sechs Minuten nach der Ausstellung, beim nächsten Lauf des Zeitplans von WordPress. Ohne Haken schickt Saldofest sie einmal als eigene E-Mail an die E-Mail-Adresse der Bestellung.', 'saldofest' );
	}

	/**
	 * The standard account of a gateway (its PSP kind, or Geldtransit).
	 *
	 * @param string             $gateway_id WooCommerce gateway id.
	 * @param array<string, int> $defaults   SKR defaults.
	 */
	private static function proposed_payment( string $gateway_id, array $defaults ): ?string {
		// No proposal for the gateway-less row: nobody but the merchant knows
		// where that money actually arrived - the till, a bank account, a
		// voucher liability. Guessing Geldtransit here would look like an
		// answer and be a wrong one. Seit Paket 3 (LGP-0228-022) ist die Zeile
		// dafuer auch keine Pflicht mehr (`FieldRules::collect_payments()`).
		if ( '' === trim( $gateway_id ) ) {
			return null;
		}
		// Paket 5 (LGP-0428-001): eine Regel fuer Assistent, Einstellungen und Kontenrahmenwechsel.
		$vorschlag = Prefill::zahlart_vorschlag( $gateway_id, $defaults );
		return null === $vorschlag ? null : (string) $vorschlag;
	}

	/**
	 * Rates are compared at four decimals everywhere in this product; the key
	 * has to agree with that or 19 and 19.0000 become two rows.
	 *
	 * @param float $rate Tax rate in percent.
	 */
	private static function rate_key( float $rate ): string {
		return \Saldofest\Checks\FieldRules::rate_key( $rate );
	}

	/**
	 * The rate keys a submission must fill (Befund 6-13). Computed from
	 * the same sources the form was built from - never from the POST,
	 * because "is this row optional?" must not be a value the browser
	 * sends.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows of revenue_rows().
	 * @return array<int, string>
	 */
	public static function required_rate_keys( array $rows ): array {
		$keys = array();
		foreach ( $rows as $row ) {
			if ( true === ( $row['required'] ?? false ) ) {
				$keys[] = self::rate_key( (float) $row['rate'] );
			}
		}
		return array_values( array_unique( $keys ) );
	}
}
