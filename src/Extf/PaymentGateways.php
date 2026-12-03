<?php
/**
 * GENERATED - do not edit. Source: fixtures/payment-gateways.json
 * Regenerate: node scripts/generate-shared-constants.mjs
 *
 * Befund A2-3: Diese Regel stand dreimal im Baum. Plugin (Prefill::gateway_kind) prüfte Präfixe und zwei exakte Kennungen; Dienst (gatewayProvider) prüfte Teilstrings, in umgekehrter Reihenfolge für Stripe und PayPal, und kannte 'kco' überhaupt nicht; ein dritter Erkenner stand inline in einem Test und wurde genau dort benutzt, wo der Dienst seine Regel prüfte. Für sechs gebräuchliche Kennungen entschieden sie verschieden. Der Kommentar über der Dienst-Fassung behauptete 'Mirror of the plugin's gateway classification' - niemand verglich die beiden.
 *
 * @package Saldofest
 */

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Which payment service a WooCommerce gateway id belongs to.
 */
final class PaymentGateways {
	/**
	 * The kinds that have a payment-service connection behind them.
	 *
	 * @var string[]
	 */
	public const PSP_KINDS = array( 'paypal', 'stripe', 'klarna' );

	/** 'transit' ist keine Fehlermeldung und kein 'unbekannt', sondern eine Aussage: dieses Geld läuft über das Geldtransitkonto (5.4). Für eine solche Zahlart entsteht keine Gebührenzeile, keine Auszahlungszeile und keine Differenz-Entscheidung, und AccountRoles überspringt ihre Kollisionsprüfung bewusst. Deshalb ist 'transit' der sichere Ausgang: Er behauptet keine Beziehung zu einem Zahlungsdienstleister, die es nicht gibt. */
	public const FALLBACK_KIND = 'transit';

	/**
	 * Brand names, written the way their owners write them (Befund I-6).
	 *
	 * @var array<string, string>
	 */
	public const LABELS = array(
		'paypal'  => 'PayPal',
		'stripe'  => 'Stripe',
		'klarna'  => 'Klarna',
		'transit' => 'Geldtransit',
	);

	/**
	 * Classify a gateway id. First match wins; the order is the rule.
	 *
	 * @param string $gateway_id WooCommerce gateway id.
	 */
	public static function kind( string $gateway_id ): string {
		$id = strtolower( $gateway_id );
		// Die offizielle Erweiterung 'PayPal Payments' von WooCommerce. In Blaupause 5.4 namentlich genannt; steht vor der 'ppcp'-Präfixregel, weil sie der benannte Fall ist.
		if ( 'ppcp-gateway' === $id ) {
			return 'paypal';
		}
		// Die PayPal-Familie einschließlich des alten Standard-Gateways 'paypal'. Eine Kennung, die mit 'paypal' BEGINNT und 'stripe' nur ENTHÄLT, gehört hierher; der Dienst prüfte auf Teilstrings und las sie als Stripe. Auf welche Regel es dabei zuerst trifft, spielt keine Rolle: Der Erzeuger weist eine Regelmenge zurück, in der zwei Regeln dieselbe Kennung verschieden einordnen könnten.
		if ( str_starts_with( $id, 'paypal' ) ) {
			return 'paypal';
		}
		// Die Commerce-Platform-Varianten derselben Erweiterung.
		if ( str_starts_with( $id, 'ppcp' ) ) {
			return 'paypal';
		}
		// Das offizielle Stripe-Plugin und seine Zahlungsmethoden ('stripe_sepa', 'stripe_sofort', 'stripe_klarna'). 'stripe_klarna' ist ABSICHTLICH Stripe: Die Zahlungsmethode heißt Klarna, abgerechnet und ausgezahlt wird sie von Stripe.
		if ( str_starts_with( $id, 'stripe' ) ) {
			return 'stripe';
		}
		// Klarna Payments ('klarna_payments') und seine Methoden.
		if ( str_starts_with( $id, 'klarna' ) ) {
			return 'klarna';
		}
		// Paket 5 (LGP-5156-013, [838] 7): 'WooCommerce PayPal Checkout Gateway' (PayPal Express Checkout), bis 2023 das offizielle PayPal-Plugin und in älteren Shops weiter aktiv. Das Geld liegt im PayPal-Konto des Händlers; als Geldtransit schlug der Assistent 1360/1460 vor, und alle PayPal-Zahlungen landeten auf dem Transitkonto.
		if ( 'ppec_paypal' === $id ) {
			return 'paypal';
		}
		// Paket 5 (LGP-0299-022, [838] 7): PayPal über Mollie wird laut Mollie 'paid out by PayPal itself and not by Mollie' - das Geld geht direkt in das PayPal-Geschäftskonto des Händlers. Anders als 'mollie_wc_gateway_klarnapaylater' (Mollie zahlt aus, bleibt Geldtransit, siehe cases) rechnet hier PayPal ab; mit PayPal verbunden hielt R13 jeden Monat an.
		if ( 'mollie_wc_gateway_paypal' === $id ) {
			return 'paypal';
		}
		// Paket 5 (LGP-0435-002, [838] 7): 'Payment Gateway for PayPal on WooCommerce' (wordpress.org, 10.000 aktive Installationen, 29.09.2026). Das Geld liegt im PayPal-Konto des Händlers.
		if ( 'wpg_paypal_checkout' === $id ) {
			return 'paypal';
		}
		// Paket 5 (LGP-0435-002, [838] 7): FunnelKit 'Payment Gateway for Stripe' (wordpress.org, 20.000 aktive Installationen, 29.09.2026) mit 26 Zahlweisen, alle mit diesem Präfix ('fkwcs_stripe', 'fkwcs_stripe_klarna', ...). Abgerechnet und ausgezahlt werden alle von Stripe - auch Klarna, wie bei 'stripe_klarna'.
		if ( str_starts_with( $id, 'fkwcs_stripe' ) ) {
			return 'stripe';
		}
		return self::FALLBACK_KIND;
	}

	/**
	 * Whether this kind settles at a payment service Saldofest talks to.
	 *
	 * @param string $kind Result of kind().
	 */
	public static function is_psp( string $kind ): bool {
		return in_array( $kind, self::PSP_KINDS, true );
	}

	/**
	 * Befund C9a-9: Der Erkenner oben liest den NAMEN einer Zahlart. Ein umbenannter PayPal-Zahlweg ('wc-zahlung-paypal', ein weisses Etikett, eine Uebersetzung) faellt damit auf Geldtransit - und aus der Vollstaendigkeitspruefung G9 heraus, die nur PSP-Zahlarten miteinander vergleicht. Die Bestellungen dieses Zahlwegs tragen aber die Spur des Anbieters mit sich: WooCommerce-Metadaten, die nur dessen Erweiterung schreibt. Diese Liste ist genau das - ein ZWEITES, datengetragenes Anzeichen. Es aendert keine Buchung (die Kontenwahl bleibt beim Namen, siehe extension_policy); es erlaubt der Pruefliste, den Fall zu NENNEN (G17).
	 *
	 * @var array<string, string>
	 */
	public const META_EVIDENCE = array(
		'_stripe_intent_id'     => 'stripe',
		'_payment_intent_id'    => 'stripe',
		'_ppcp_paypal_order_id' => 'paypal',
		'_wc_klarna_order_id'   => 'klarna',
		'_wc_klarna_capture_id' => 'klarna',
	);

	/**
	 * The provider an order's own metadata points at, or null.
	 *
	 * This is a SECOND opinion and never a booking: the account of a gateway
	 * follows its id (see the rules above). What this answers is the
	 * question the checklist asks - does this payment method carry the
	 * traces of a provider that its name does not admit to?
	 *
	 * @param array<string, mixed> $psp_refs The order's psp_refs.
	 */
	public static function kind_from_meta( array $psp_refs ): ?string {
		foreach ( array_keys( $psp_refs ) as $key ) {
			if ( isset( self::META_EVIDENCE[ (string) $key ] ) ) {
				return self::META_EVIDENCE[ (string) $key ];
			}
		}
		return null;
	}

	/**
	 * The brand name for a kind.
	 *
	 * @param string $kind Result of kind().
	 */
	public static function label( string $kind ): string {
		return self::LABELS[ $kind ] ?? $kind;
	}

	/**
	 * Paket 5 (LGP-0299-003, [838] 14): Zahlarten, deren Geld bei einem Anbieter liegt, den Saldofest nicht anbindet. 'kco' war Klarna Checkout und stand bis hierher als Klarna-Regel (A2-3). Klarna hat den Checkout im Oktober 2024 verkauft; er heisst Kustom, das Plugin 'Kustom Checkout for WooCommerce' registriert weiter die Kennung 'kco', und Kustom rechnet die Zahlungen selbst ab (eigenes Portal, eigene Settlement API; nach der Umstellung laufen alle neuen Bestellungen ueber Kustom - Kustom Knowledge hub, abgerufen 25.09.2026, Krokedil-Quelltext). Nach der extension_policy gehoert eine Zahlart zu dem Anbieter, bei dem das Geld liegt - also nicht mehr zu Klarna. Sie bucht auf Geldtransit (die sichere Antwort), traegt die Spuren von Klarna weiter (G17 fragt sie deshalb nicht), und das Begleitblatt sagt, dass Saldofest Kustom nicht abgleicht.
	 *
	 * @var array<string, string>
	 */
	public const FREMDE_ABRECHNER = array(
		'kco' => 'Kustom',
	);

	/**
	 * Bei welchem Anbieter, den Saldofest nicht anbindet, eine Zahlart abrechnet - oder null.
	 *
	 * @param string $gateway_id WooCommerce gateway id.
	 */
	public static function fremder_abrechner( string $gateway_id ): ?string {
		$id = strtolower( trim( $gateway_id ) );
		if ( isset( self::FREMDE_ABRECHNER[ $id ] ) ) {
			return self::FREMDE_ABRECHNER[ $id ];
		}
		if ( 'transit' !== self::kind( $id ) ) {
			return null;
		}
		foreach ( self::FREMDE_ABRECHNER_PRAEFIXE as $praefix => $name ) {
			if ( str_starts_with( $id, $praefix ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Paket 5 (LGP-0402-002, 21.10.2026): Zahlarten weiterer Zahlungsdienstleister, die selbst abrechnen und Saldofest nicht anbindet - Mollie registriert je Zahlweise 'mollie_wc_gateway_<weise>', WooPayments 'woocommerce_payments' und 'woocommerce_payments_<weise>', Amazon Pay 'amazon_payments_advanced'. Ein Praefix gilt NUR fuer eine Kennung, die ohnehin auf Geldtransit steht: 'mollie_wc_gateway_paypal' zahlt PayPal selbst aus und bleibt PayPal (LGP-0299-022). An der Buchung aendert das nichts - die Zahlart bleibt auf ihrem Konto; das Blatt sagt, dass Gebuehren und Auszahlungen aus der Abrechnung dieses Anbieters kommen, und G17 haelt sie nicht fuer einen unerkannten Anbieter. Ob Mollie netto auszahlt, ist an einem Konto nicht belegt (Spur C); der Satz stimmt in beiden Faellen.
	 *
	 * @var array<string, string>
	 */
	public const FREMDE_ABRECHNER_PRAEFIXE = array(
		'mollie_wc_gateway_'       => 'Mollie',
		'woocommerce_payments'     => 'WooPayments',
		'amazon_payments_advanced' => 'Amazon Pay',
	);

	/**
	 * Paket 5 (LGP-0428-001, 21.10.2026): Nachnahme ('cod', WooCommerce-Kern) und Kauf auf Rechnung (Germanized 'invoice', German Market 'german_market_purchase_on_account') setzen die Bestellung auf „In Bearbeitung“, bevor Geld fliesst. Auf dem Geldtransitkonto stand dann eine offene Kundenforderung - ohne Debitor, im falschen Bilanzposten. Vorgeschlagen wird deshalb das Konto „Forderungen aus Lieferungen und Leistungen ohne Kontokorrent“ (SKR03 1410, SKR04 1210); es bleibt ein Vorschlag, den die Kanzlei bestaetigt oder aendert.
	 *
	 * @var array<int, string>
	 */
	public const FORDERUNG_ZAHLARTEN = array(
		'cod',
		'invoice',
		'german_market_purchase_on_account',
	);

	/**
	 * Ist am Buchungstag einer Bestellung mit dieser Zahlart noch kein Geld geflossen (Nachnahme, Kauf auf Rechnung)?
	 *
	 * @param string $gateway_id WooCommerce gateway id.
	 */
	public static function ist_forderung( string $gateway_id ): bool {
		return in_array( strtolower( trim( $gateway_id ) ), self::FORDERUNG_ZAHLARTEN, true );
	}
}
