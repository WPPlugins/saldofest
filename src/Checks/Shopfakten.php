<?php
/**
 * Was die Pruefliste ueber den Shop wissen muss und die Momentaufnahme nicht traegt (Paket 3, DECISIONS [823]).
 *
 * Die Momentaufnahme einer Bestellung oder Erstattung traegt, was der Stapel bucht. Diese Fragen der Pruefliste gehen
 * daran vorbei:
 *
 * - wie WooCommerce eine Erstattung ausgeloest hat (`refunded_payment`; G32, LGP-0291-005),
 * - welche Erstattungen des Monats zu Bestellungen gehoeren, die es nicht mehr gibt (G34, LGP-0224-013),
 * - welche Bestellungen Artikel enthalten, die Germanized als differenzbesteuert fuehrt (G37, LGP-0287-004),
 * - was der Shop im laufenden Jahr eingenommen hat (G39, LGP-0425-003),
 * - mit wie vielen Nachkommastellen er rechnet (G33, R15; LGP-0223-007),
 * - welche Gutscheine einen festen Betrag gleich je Stueck auf mehrere Steuersaetze verteilt haben (G43, LGP-0288-001,
 *   [830]),
 * - welche geltenden Rechnungen des Monats zu einer Bestellung gehoeren, die nicht gebucht wird (G47),
 * - welche Bestellungen aus einer Kasse, von einem Marktplatz oder aus der Schnittstelle stammen (G48).
 *
 * Gefragt wird nur, was die Antwort braucht, und so billig wie moeglich: eine Erstattung, die es gibt, ueber die
 * Schicht von WooCommerce (beide Speicherarten); was es nicht gibt oder nur in Summen gebraucht wird, am Speicher selbst
 * - wie `Monatsstand\Marktplatz` und `OrderSnapshots::verwaiste_status()`, je Speicherart eine Abfrage. Eine
 * Momentaufnahme waechst damit nicht: Sie reist auf den Draht und in den Abdruck, und keine dieser Antworten aendert,
 * was gebucht wird.
 *
 * Die Pruefliste nimmt eine Antwort aus den Monatsfakten, wenn der Aufrufer sie schon hat (`Checklist::run()`), und
 * fragt sonst hier.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\OrderSnapshots;
use Saldofest\Money;

/**
 * Fragen an den Shop, die keine Momentaufnahme beantwortet.
 */
final class Shopfakten {

	/** Die Status, die WooCommerce nie herausgibt: Entwuerfe und Papierkorb (wie `Monatsstand\Marktplatz`). */
	private const NIE = array( 'wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash' );

	/** So viele Kennungen je Abfrage - die Laenge einer `IN`-Liste bleibt beschraenkt. */
	private const JE_ABFRAGE = 500;

	/**
	 * Mit wie vielen Nachkommastellen der Shop Preise rechnet - `wc_get_price_decimals()`, ohne WooCommerce die Option.
	 */
	public static function preisstellen(): int {
		if ( function_exists( 'wc_get_price_decimals' ) ) {
			return (int) wc_get_price_decimals();
		}
		return abs( (int) get_option( 'woocommerce_price_num_decimals', 2 ) );
	}

	/**
	 * Die Erstattungen, die WooCommerce nicht selbst beim Zahlungsdienst ausgeloest hat (`refunded_payment` falsch).
	 *
	 * Das sind die von Hand erfassten („Manuell erstatten“) und die, die ein Zahlungs-Plugin nach einer Rueckzahlung im
	 * Konto des Anbieters nachtraegt. Gelesen ueber WooCommerce (`OrderSnapshots::load_existing()`): Die Eigenschaft
	 * steht in beiden Speicherarten an anderer Stelle, und die Schicht kennt beide.
	 *
	 * @param array<int, int> $kennungen Kennungen der Erstattungen.
	 * @return array<int, int> Die Kennungen ohne Ausloesung beim Zahlungsdienst.
	 */
	public static function ohne_zahlungsdienst( array $kennungen ): array {
		$aus = array();
		foreach ( array_chunk( array_values( array_unique( array_filter( array_map( 'intval', $kennungen ) ) ) ), self::JE_ABFRAGE ) as $teil ) {
			foreach ( OrderSnapshots::load_existing( 'shop_order_refund', $teil ) as $kennung => $erstattung ) {
				// LGP-7040-001: WooCommerce 8.2 mit HPOS verliert das Kennzeichen; `Erstattungsweg` haelt es fest.
				if ( $erstattung instanceof \WC_Order_Refund && ! \Saldofest\Export\Erstattungsweg::ueber_zahlungsdienst( $erstattung ) ) {
					$aus[] = (int) $kennung;
				}
			}
		}
		sort( $aus );
		return $aus;
	}

	/**
	 * Die Erstattungen des Monats zu Bestellungen, die es nicht mehr gibt - mit Betrag, Steuer und Datum, wie das
	 * Begleitblatt sie nennt (`OrderSnapshots::refund_parts()`, Liste `orphaned`).
	 *
	 * Am Speicher wird nur vorgefragt, welche Erstattung kein Elternteil mehr hat; was sie ist, sagt dieselbe Stelle,
	 * die das Blatt fuellt. Eine einzige Abfrage, wenn es keine gibt - der Regelfall.
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 * @return array<int, array<string, mixed>>
	 *
	 * @throws \Saldofest\Extf\ExtfException Wie `refund_parts()` - dieselbe Erstattung haelt dann schon Phase R an.
	 */
	public static function verwaiste_erstattungen( string $period ): array {
		global $wpdb;
		$grenzen = OrderSnapshots::month_bounds_utc( $period );
		$von     = $grenzen['start']->format( 'Y-m-d H:i:s' );
		$bis     = $grenzen['end']->format( 'Y-m-d H:i:s' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce fragt nicht nach Erstattungen ohne Bestellung; gelesen werden nur Kennungen.
		if ( self::hpos() ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT r.id FROM %i r LEFT JOIN %i p ON p.id = r.parent_order_id WHERE r.type = 'shop_order_refund' AND r.status NOT IN ('wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash') AND r.date_created_gmt >= %s AND r.date_created_gmt < %s AND p.id IS NULL ORDER BY r.id LIMIT 1000",
					$wpdb->prefix . 'wc_orders',
					$wpdb->prefix . 'wc_orders',
					$von,
					$bis
				)
			);
		} else {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT r.ID FROM %i r LEFT JOIN %i p ON p.ID = r.post_parent WHERE r.post_type = 'shop_order_refund' AND r.post_status NOT IN ('wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash') AND r.post_date_gmt >= %s AND r.post_date_gmt < %s AND p.ID IS NULL ORDER BY r.ID LIMIT 1000",
					$wpdb->posts,
					$wpdb->posts,
					$von,
					$bis
				)
			);
		}
		// phpcs:enable
		$aus = array();
		foreach ( OrderSnapshots::load_existing( 'shop_order_refund', is_array( $ids ) ? $ids : array() ) as $erstattung ) {
			if ( $erstattung instanceof \WC_Order_Refund ) {
				array_push( $aus, ...OrderSnapshots::refund_parts( $erstattung )['orphaned'] );
			}
		}
		return $aus;
	}

	/**
	 * Ob der Shop ueberhaupt ein Produkt hat, das Germanized als differenzbesteuert fuehrt - fuer die Pruefliste (G37) und
	 * fuer die Einstellung, die nur ein solcher Shop sieht (Paket 4, LGP-0287-004, [835]).
	 */
	public static function gibt_differenzbesteuerte(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eine Eigenschaft eines fremden Plugins an Produkten.
		return 0 < (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE meta_key = '_differential_taxation' AND meta_value = 'yes'",
				$wpdb->postmeta
			)
		);
	}

	/**
	 * Die Bestellungen, die einen Artikel enthalten, den Germanized als differenzbesteuert fuehrt (Produkteigenschaft
	 * `_differential_taxation` = `yes`, am Produkt oder an der Variante).
	 *
	 * Zuerst eine Frage, ob der Shop ueberhaupt ein solches Produkt hat - der Regelfall ist nein, und dann bleibt es bei
	 * ihr. Die Positionen stehen in beiden Speicherarten in denselben Tabellen.
	 *
	 * @param array<int, int> $bestellungen Kennungen der Bestellungen des Monats.
	 * @return array<int, int> Die Kennungen mit einem solchen Artikel.
	 */
	public static function differenzbesteuert( array $bestellungen ): array {
		global $wpdb;
		$bestellungen = array_values( array_unique( array_filter( array_map( 'intval', $bestellungen ) ) ) );
		if ( array() === $bestellungen ) {
			return array();
		}
		$gibt_es = self::gibt_differenzbesteuerte();
		$aus     = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- eine Eigenschaft eines fremden Plugins an Produkten und Positionen; `{$platz}` sind gezaehlte Platzhalter, keine Werte.
		foreach ( ! $gibt_es ? array() : array_chunk( $bestellungen, self::JE_ABFRAGE ) as $teil ) {
			$platz   = implode( ', ', array_fill( 0, count( $teil ), '%d' ) );
			$treffer = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT oi.order_id FROM %i oi JOIN %i im ON im.order_item_id = oi.order_item_id AND im.meta_key IN ('_product_id', '_variation_id') JOIN %i pm ON pm.post_id = im.meta_value AND pm.meta_key = '_differential_taxation' AND pm.meta_value = 'yes' WHERE oi.order_item_type = 'line_item' AND oi.order_id IN ({$platz})",
					array_merge( array( $wpdb->prefix . 'woocommerce_order_items', $wpdb->prefix . 'woocommerce_order_itemmeta', $wpdb->postmeta ), $teil )
				)
			);
			foreach ( is_array( $treffer ) ? $treffer : array() as $kennung ) {
				$aus[] = (int) $kennung;
			}
		}
		// phpcs:enable
		sort( $aus );
		return array_values( array_unique( $aus ) );
	}

	/**
	 * Was der Shop vom 1. Januar bis zum Ende des Monats eingenommen hat, in Cent: Zahlungseingaenge abzueglich der
	 * Erstattungen.
	 *
	 * Fuer die Fruehwarnung des Kleinunternehmers (G39). § 19 Abs. 2 UStG zaehlt vereinnahmte Entgelte; ohne
	 * Umsatzsteuer ist das der Zahlbetrag (U4108). Gezaehlt wird jede Bestellung, an der WooCommerce in diesem Zeitraum
	 * eine Zahlung vermerkt hat - auch eine, die danach storniert und erstattet wurde, denn das Geld kam an, und die
	 * Erstattung zaehlt dagegen -, und eine gebuchte Bestellung ohne vermerkte Zahlung zum Tag der Bestellung, wie der
	 * Stapel sie bucht ([800]). Nicht gezaehlt wird eine Anzahlung (`OrderSnapshots::ANZAHLUNG`): Ihre Summe ist der Wert
	 * der ganzen Bestellung, eingegangen ist nur ein Teil. Eine Summe am Speicher, keine Bestellung wird geladen. Was
	 * ausserhalb dieses Shops eingenommen wurde, kennt Saldofest nicht - der Satz sagt es.
	 *
	 * @param string $period JJJJ-MM (Berlin), das Ende des Zeitraums.
	 */
	public static function jahreseinnahmen( string $period ): int {
		global $wpdb;
		$von_ts = OrderSnapshots::month_bounds_utc( substr( $period, 0, 4 ) . '-01' )['start'];
		$bis_ts = OrderSnapshots::month_bounds_utc( $period )['end'];
		$von    = $von_ts->format( 'Y-m-d H:i:s' );
		$bis    = $bis_ts->format( 'Y-m-d H:i:s' );
		$aus    = array_merge( self::NIE, array_map( static fn( string $s ): string => 'wc-' . $s, OrderSnapshots::ANZAHLUNG ) );
		$kern   = array_map( static fn( string $s ): string => 'wc-' . $s, \Saldofest\Extf\OrderStatuses::BOOKABLE );
		$platz  = implode( ', ', array_fill( 0, count( $aus ), '%s' ) );
		$kplatz = implode( ', ', array_fill( 0, count( $kern ), '%s' ) );
		$nie    = implode( ', ', array_fill( 0, count( self::NIE ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- eine Jahressumme am Speicher, keine Bestellung wird geladen; die Platzhalter sind gezaehlt, keine Werte.
		if ( self::hpos() ) {
			$bestellt  = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(o.total_amount), 0) FROM %i o LEFT JOIN %i d ON d.order_id = o.id WHERE o.type = 'shop_order' AND o.status NOT IN ({$platz}) AND ( ( d.date_paid_gmt >= %s AND d.date_paid_gmt < %s ) OR ( d.date_paid_gmt IS NULL AND o.status IN ({$kplatz}) AND o.date_created_gmt >= %s AND o.date_created_gmt < %s ) )",
					array_merge( array( $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_order_operational_data' ), $aus, array( $von, $bis ), $kern, array( $von, $bis ) )
				)
			);
			$erstattet = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(ABS(r.total_amount)), 0) FROM %i r WHERE r.type = 'shop_order_refund' AND r.status NOT IN ({$nie}) AND r.date_created_gmt >= %s AND r.date_created_gmt < %s",
					array_merge( array( $wpdb->prefix . 'wc_orders' ), self::NIE, array( $von, $bis ) )
				)
			);
		} else {
			$bestellt  = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(CAST(t.meta_value AS DECIMAL(20,4))), 0) FROM %i p JOIN %i t ON t.post_id = p.ID AND t.meta_key = '_order_total' LEFT JOIN %i z ON z.post_id = p.ID AND z.meta_key = '_date_paid' WHERE p.post_type = 'shop_order' AND p.post_status NOT IN ({$platz}) AND ( ( COALESCE(z.meta_value, '') <> '' AND CAST(z.meta_value AS UNSIGNED) >= %d AND CAST(z.meta_value AS UNSIGNED) < %d ) OR ( COALESCE(z.meta_value, '') = '' AND p.post_status IN ({$kplatz}) AND p.post_date_gmt >= %s AND p.post_date_gmt < %s ) )",
					array_merge( array( $wpdb->posts, $wpdb->postmeta, $wpdb->postmeta ), $aus, array( $von_ts->getTimestamp(), $bis_ts->getTimestamp() ), $kern, array( $von, $bis ) )
				)
			);
			$erstattet = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COALESCE(SUM(ABS(CAST(t.meta_value AS DECIMAL(20,4)))), 0) FROM %i r JOIN %i t ON t.post_id = r.ID AND t.meta_key = '_refund_amount' WHERE r.post_type = 'shop_order_refund' AND r.post_status NOT IN ({$nie}) AND r.post_date_gmt >= %s AND r.post_date_gmt < %s",
					array_merge( array( $wpdb->posts, $wpdb->postmeta ), self::NIE, array( $von, $bis ) )
				)
			);
		}
		// phpcs:enable
		return Money::to_cents( $bestellt ?? '0' ) - Money::to_cents( $erstattet ?? '0' );
	}

	/**
	 * Je Bestellung mit einem Gutschein ueber einen festen Warenkorb-Betrag (`fixed_cart`), wie weit ihre Steuer von der
	 * Aufteilung des Rabatts nach dem Verhaeltnis der Preise abweicht - in Cent, nur Bestellungen mit Abweichung (G43;
	 * Paket 3, [797] 1, [830]; LGP-0288-001).
	 *
	 * Die Art des Gutscheins steht an seiner Position: seit WooCommerce 8.7 als `coupon_info` (JSON, an dritter Stelle die
	 * Art, `null` heisst `fixed_cart` - `WC_Coupon::get_short_info()`), davor als `coupon_data` (das ganze Objekt). Zuerst
	 * eine Abfrage je 500 Bestellungen nach genau diesen Positionen - im Regelfall gibt es keine, und dann bleibt es bei
	 * ihr. Nur die Bestellungen mit einem solchen Gutschein werden geladen; je Artikel zaehlen Satz, Preis vor und nach
	 * dem Rabatt und die Steuer danach (`Checklist::rabatt_abweichung()`). Ein Artikel mit zwei Saetzen hat keinen
	 * eindeutigen Anteil - eine solche Bestellung wird nicht geschaetzt.
	 *
	 * @param array<int, int> $bestellungen Kennungen der Bestellungen des Monats mit Ware zu mehreren Saetzen.
	 * @return array<int, int> Kennung => Abweichung in Cent.
	 */
	public static function festbetrag_abweichungen( array $bestellungen ): array {
		global $wpdb;
		$bestellungen = array_values( array_unique( array_filter( array_map( 'intval', $bestellungen ) ) ) );
		$mit          = array();
		foreach ( array_chunk( $bestellungen, self::JE_ABFRAGE ) as $teil ) {
			$platz = implode( ', ', array_fill( 0, count( $teil ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- die Art eines Gutscheins an seiner Position; `{$platz}` sind gezaehlte Platzhalter, keine Werte.
			$zeilen = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT oi.order_id, im.meta_key, im.meta_value FROM %i oi JOIN %i im ON im.order_item_id = oi.order_item_id AND im.meta_key IN ('coupon_info', 'coupon_data') WHERE oi.order_item_type = 'coupon' AND oi.order_id IN ({$platz})",
					array_merge( array( $wpdb->prefix . 'woocommerce_order_items', $wpdb->prefix . 'woocommerce_order_itemmeta' ), $teil )
				),
				ARRAY_A
			);
			// phpcs:enable
			foreach ( is_array( $zeilen ) ? $zeilen : array() as $zeile ) {
				if ( self::ist_festbetrag( (string) $zeile['meta_key'], (string) $zeile['meta_value'] ) ) {
					$mit[ (int) $zeile['order_id'] ] = true;
				}
			}
		}
		$aus = array();
		foreach ( array() === $mit ? array() : OrderSnapshots::load_existing( 'shop_order', array_keys( $mit ) ) as $kennung => $bestellung ) {
			if ( ! $bestellung instanceof \WC_Order ) {
				continue;
			}
			$artikel = self::artikel_fuer_rabatt( $bestellung );
			$cent    = null === $artikel ? 0 : Checklist::rabatt_abweichung( $artikel );
			if ( 0 !== $cent ) {
				$aus[ (int) $kennung ] = $cent;
			}
		}
		ksort( $aus );
		return $aus;
	}

	/**
	 * Ob eine Gutscheinposition einen Festbetrag fuer den Warenkorb traegt - rein, aus dem gespeicherten Wert.
	 *
	 * @param string $schluessel `coupon_info` oder `coupon_data`.
	 * @param string $wert       Der gespeicherte Wert.
	 */
	public static function ist_festbetrag( string $schluessel, string $wert ): bool {
		if ( 'coupon_info' === $schluessel ) {
			$info = json_decode( $wert, true );
			return is_array( $info ) && array_key_exists( 2, $info ) && ( null === $info[2] || 'fixed_cart' === $info[2] );
		}
		// `coupon_data` ist das serialisierte Objekt mit Datumsobjekten darin. Gesucht wird nur das eine Paar, wie PHP es
		// schreibt - ohne `unserialize()` auf einen Wert aus der Datenbank.
		return str_contains( $wert, 's:13:"discount_type";s:10:"fixed_cart";' );
	}

	/**
	 * Die Artikel einer Bestellung, wie `Checklist::rabatt_abweichung()` sie braucht - oder null, wenn ein Artikel mehr als
	 * einen Satz traegt, ein Betrag unlesbar ist oder die Ware nur einen Satz hat.
	 *
	 * @param \WC_Order $bestellung Die Bestellung.
	 * @return array<int, array{satz: float, vorher: int, nachher: int, steuer: int}>|null
	 */
	private static function artikel_fuer_rabatt( \WC_Order $bestellung ): ?array {
		$saetze = array();
		foreach ( $bestellung->get_taxes() as $steuerzeile ) {
			$saetze[ (int) $steuerzeile->get_rate_id() ] = (float) $steuerzeile->get_rate_percent();
		}
		$artikel = array();
		$je_satz = array();
		foreach ( $bestellung->get_items( 'line_item' ) as $position ) {
			if ( ! $position instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$mit_steuer = array_keys( array_filter( (array) ( $position->get_taxes()['total'] ?? array() ), static fn( $betrag ): bool => 0.0 !== (float) $betrag ) );
			$werte      = array( $position->get_subtotal(), $position->get_subtotal_tax(), $position->get_total(), $position->get_total_tax() );
			// Ein Betrag, der kein Dezimalbetrag ist, nennt R15 oder die Zeilenleitung; geschaetzt wird dann nicht - ohne
			// Ausnahme, die hier niemand haelt.
			$lesbar = array() === array_filter( $werte, static fn( $wert ): bool => 1 !== preg_match( '/^-?\d+(\.\d+)?$/D', trim( (string) $wert ) ) );
			if ( count( $mit_steuer ) > 1 || ! $lesbar ) {
				return null;
			}
			$satz      = array() === $mit_steuer ? 0.0 : (float) ( $saetze[ (int) $mit_steuer[0] ] ?? 0.0 );
			$vorher    = Money::to_cents( trim( (string) $werte[0] ) ) + Money::to_cents( trim( (string) $werte[1] ) );
			$artikel[] = array(
				'satz'    => $satz,
				'vorher'  => $vorher,
				'nachher' => Money::to_cents( trim( (string) $werte[2] ) ) + Money::to_cents( trim( (string) $werte[3] ) ),
				'steuer'  => Money::to_cents( trim( (string) $werte[3] ) ),
			);
			if ( $vorher > 0 ) {
				$je_satz[ sprintf( '%.4f', $satz ) ] = true;
			}
		}
		return count( $je_satz ) > 1 ? $artikel : null;
	}

	/**
	 * Bestellungen, die die Bestelluebersicht des Shops in diesem Monat zeigt, die nach deutscher Zeit aber in einem
	 * anderen Monat angelegt sind (G23 im Monat ohne eigene Buchungen).
	 *
	 * Seit cca7a414 rechnet G23 aus den Bestellungen des Monats - ein Monat, dessen einzige Bestellung nach deutscher Zeit
	 * schon im Folgemonat liegt (31.07. 23:30 UTC), hat keine, und der Juli sagte nur „keine buchbaren Bestellungen“,
	 * waehrend die Uebersicht des Shops die Bestellung im Juli zeigt. Gefragt wird der Rand: angelegt im Monat der Zeitzone
	 * des Shops, aber nicht im Monat nach deutscher Zeit; in einem gebuchten Status. Hoechstens 50.
	 *
	 * @param string $period  JJJJ-MM.
	 * @param string $shop_tz Die Zeitzone der Website (`wp_timezone()`).
	 * @return array{vormonat: array<int, string>, folgemonat: array<int, string>} Bestellnummern je Richtung.
	 */
	public static function zeitzone_nachbarn( string $period, string $shop_tz ): array {
		$aus    = array(
			'vormonat'   => array(),
			'folgemonat' => array(),
		);
		$berlin = OrderSnapshots::month_bounds_utc( $period );
		// Der Name kommt aus `wp_timezone()` - eine Zeitzone, die PHP schon gebaut hat; wie `Checklist::timezone_finding()`.
		$shop_start = ( new \DateTimeImmutable( $period . '-01 00:00:00', new \DateTimeZone( $shop_tz ) ) )->setTimezone( new \DateTimeZone( 'UTC' ) );
		$shop_ende  = $shop_start->modify( '+1 month' );
		if ( $shop_start->getTimestamp() === $berlin['start']->getTimestamp() && $shop_ende->getTimestamp() === $berlin['end']->getTimestamp() ) {
			return $aus;
		}
		global $wpdb;
		$f      = 'Y-m-d H:i:s';
		$status = array_map( static fn( string $s ): string => 'wc-' . $s, \Saldofest\Extf\OrderStatuses::BOOKABLE );
		$platz  = implode( ', ', array_fill( 0, count( $status ), '%s' ) );
		$werte  = array( $shop_start->format( $f ), $shop_ende->format( $f ), $berlin['start']->format( $f ), $berlin['end']->format( $f ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- die Bestellungen am Monatsrand, hoechstens 50; die Platzhalter sind gezaehlt, keine Werte.
		$zeilen = self::hpos()
			? $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id AS id, date_created_gmt AS angelegt FROM %i WHERE type = 'shop_order' AND status IN ({$platz}) AND date_created_gmt >= %s AND date_created_gmt < %s AND NOT ( date_created_gmt >= %s AND date_created_gmt < %s ) ORDER BY date_created_gmt LIMIT 50",
					array_merge( array( $wpdb->prefix . 'wc_orders' ), $status, $werte )
				),
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID AS id, post_date_gmt AS angelegt FROM %i WHERE post_type = 'shop_order' AND post_status IN ({$platz}) AND post_date_gmt >= %s AND post_date_gmt < %s AND NOT ( post_date_gmt >= %s AND post_date_gmt < %s ) ORDER BY post_date_gmt LIMIT 50",
					array_merge( array( $wpdb->posts ), $status, $werte )
				),
				ARRAY_A
			);
		// phpcs:enable
		foreach ( (array) $zeilen as $zeile ) {
			$id                 = (int) ( $zeile['id'] ?? 0 );
			$bestell            = function_exists( 'wc_get_order' ) ? wc_get_order( $id ) : null;
			$nummer             = $bestell instanceof \WC_Order ? (string) $bestell->get_order_number() : (string) $id;
			$richtung           = (string) ( $zeile['angelegt'] ?? '' ) < $berlin['start']->format( $f ) ? 'vormonat' : 'folgemonat';
			$aus[ $richtung ][] = $nummer;
		}
		return $aus;
	}

	/**
	 * Welche Bestellungen des Monats nicht aus dem Bestellvorgang des Shops stammen - aus einer Kasse, von einem
	 * Marktplatz oder ueber die WooCommerce-Schnittstelle angelegt (G48).
	 *
	 * Dieselbe Erkennung wie der Ausloeser der Rechnung (`Invoice\Herkunft::kanal()`), am Speicher gefragt: `created_via`
	 * und die Merkmale eines Marktplatz-Imports, je 500 Bestellungen eine Abfrage je Frage, keine Bestellung wird
	 * geladen. Eine Bestellung aus der Schnittstelle zaehlt hier immer: Die Einstellung „WooCommerce-Schnittstelle“
	 * entscheidet nur ueber die Rechnung, gebucht wird sie in jedem Fall - eine eingespielte Altbestellung im Monat des
	 * Einspielens -, und das soll nie still geschehen.
	 *
	 * @param array<int, int> $bestellungen Kennungen der Bestellungen des Monats.
	 * @return array<int, string> Kennung => 'kasse', 'marktplatz' oder 'schnittstelle'.
	 */
	public static function kanal_bestellungen( array $bestellungen ): array {
		global $wpdb;
		$bestellungen = array_values( array_unique( array_filter( array_map( 'intval', $bestellungen ) ) ) );
		$wege         = array_merge( \Saldofest\Invoice\Herkunft::KASSE, array( \Saldofest\Invoice\Herkunft::SCHNITTSTELLE ) );
		$merkmale     = \Saldofest\Invoice\Herkunft::MARKTPLATZ_META;
		$hpos         = self::hpos();
		$via          = array();
		$markt        = array();
		foreach ( array_chunk( $bestellungen, self::JE_ABFRAGE ) as $teil ) {
			$platz = implode( ', ', array_fill( 0, count( $teil ), '%d' ) );
			$wplat = implode( ', ', array_fill( 0, count( $wege ), '%s' ) );
			$mplat = implode( ', ', array_fill( 0, count( $merkmale ), '%s' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- woher eine Bestellung kommt, an ihren eigenen Feldern; `{$platz}`, `{$wplat}` und `{$mplat}` sind gezaehlte Platzhalter, keine Werte.
			$zeilen  = $hpos
				? $wpdb->get_results(
					$wpdb->prepare(
						"SELECT order_id AS id, created_via AS via FROM %i WHERE order_id IN ({$platz}) AND LOWER(created_via) IN ({$wplat})",
						array_merge( array( $wpdb->prefix . 'wc_order_operational_data' ), $teil, $wege )
					),
					ARRAY_A
				)
				: $wpdb->get_results(
					$wpdb->prepare(
						"SELECT post_id AS id, meta_value AS via FROM %i WHERE meta_key = '_created_via' AND post_id IN ({$platz}) AND LOWER(meta_value) IN ({$wplat})",
						array_merge( array( $wpdb->postmeta ), $teil, $wege )
					),
					ARRAY_A
				);
			$treffer = $hpos
				? $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT order_id FROM %i WHERE meta_key IN ({$mplat}) AND meta_value <> '' AND order_id IN ({$platz})",
						array_merge( array( $wpdb->prefix . 'wc_orders_meta' ), $merkmale, $teil )
					)
				)
				: $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT post_id FROM %i WHERE meta_key IN ({$mplat}) AND meta_value <> '' AND post_id IN ({$platz})",
						array_merge( array( $wpdb->postmeta ), $merkmale, $teil )
					)
				);
			// phpcs:enable
			foreach ( is_array( $zeilen ) ? $zeilen : array() as $zeile ) {
				$via[ (int) $zeile['id'] ] = (string) $zeile['via'];
			}
			foreach ( is_array( $treffer ) ? $treffer : array() as $kennung ) {
				$markt[ (int) $kennung ] = true;
			}
		}
		$aus = array();
		foreach ( $bestellungen as $kennung ) {
			$kanal = \Saldofest\Invoice\Herkunft::kanal( $via[ $kennung ] ?? '', isset( $markt[ $kennung ] ), true );
			if ( null !== $kanal ) {
				$aus[ $kennung ] = $kanal;
			}
		}
		return $aus;
	}

	/**
	 * Die Rechnungen des Monats, die gelten, deren Bestellung aber nicht gebucht wird (G47).
	 *
	 * Am Speicher vorgefragt (`InvoicesRepo::in_kraft_ohne_buchung()`): Rechnung in Kraft, ausgestellt im Monat, die
	 * Bestellung storniert, fehlgeschlagen, im Papierkorb oder geloescht. Geladen werden nur diese wenigen - eine
	 * stornierte, deren Monat vor der Stornierung veroeffentlicht war, bleibt gebucht (`OrderSnapshots::blieb_gebucht()`)
	 * und faellt heraus. Die Nummer einer geloeschten Bestellung kennt die Liste, die das Rechnungsmodul beim Loeschen
	 * angelegt hat (`RefundNotice::OHNE_BESTELLUNG`); sonst bleibt ihre Kennung.
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 * @return array<int, array{rechnung: string, bestellung: string, kennung: int, lage: string}>
	 */
	public static function rechnungen_ohne_buchung( string $period ): array {
		$zeilen  = \Saldofest\Invoice\InvoicesRepo::in_kraft_ohne_buchung( $period, self::hpos() );
		$geladen = array() === $zeilen ? array() : OrderSnapshots::load_existing( 'shop_order', array_column( $zeilen, 'woo_order_id' ) );
		return self::faelle_ohne_buchung(
			$zeilen,
			\Saldofest\Invoice\RefundNotice::ohne_bestellung(),
			static function ( int $kennung ) use ( $geladen ): bool {
				$bestellung = $geladen[ $kennung ] ?? null;
				return $bestellung instanceof \WC_Order && OrderSnapshots::blieb_gebucht( $bestellung );
			},
			static function ( int $kennung ) use ( $geladen ): ?string {
				$bestellung = $geladen[ $kennung ] ?? null;
				return $bestellung instanceof \WC_Order ? (string) $bestellung->get_order_number() : null;
			}
		);
	}

	/**
	 * Die Faelle aus den Zeilen des Speichers - rein, damit eine Probe jede Lage ohne Datenbank faehrt.
	 *
	 * @param array<int, array{id: int, number: string, woo_order_id: int, status: string|null}> $zeilen   Aus `InvoicesRepo::in_kraft_ohne_buchung()`.
	 * @param array<int, array<string, mixed>>                                                   $entfernt `RefundNotice::ohne_bestellung()`, je Rechnungskennung.
	 * @param callable                                                                           $gebucht  fn( int $bestellung ): bool - ob eine stornierte oder fehlgeschlagene trotzdem gebucht blieb.
	 * @param callable                                                                           $nummer   fn( int $bestellung ): ?string - die Bestellnummer, wie der Shop sie zeigt.
	 * @return array<int, array{rechnung: string, bestellung: string, kennung: int, lage: string}>
	 */
	public static function faelle_ohne_buchung( array $zeilen, array $entfernt, callable $gebucht, callable $nummer ): array {
		$aus = array();
		foreach ( $zeilen as $zeile ) {
			$kennung = (int) $zeile['woo_order_id'];
			$status  = $zeile['status'];
			if ( null === $status ) {
				$lage = 'geloescht';
			} elseif ( 'trash' === $status ) {
				$lage = 'papierkorb';
			} else {
				if ( $gebucht( $kennung ) ) {
					continue;
				}
				$lage = 'wc-failed' === $status ? 'fehlgeschlagen' : 'storniert';
			}
			$bekannt = $entfernt[ (int) $zeile['id'] ] ?? array();
			$aus[]   = array(
				'rechnung'   => (string) $zeile['number'],
				'bestellung' => (string) ( $nummer( $kennung ) ?? ( is_array( $bekannt ) && '' !== (string) ( $bekannt['order_number'] ?? '' ) ? $bekannt['order_number'] : $kennung ) ),
				'kennung'    => 'geloescht' === $lage ? 0 : $kennung,
				'lage'       => $lage,
			);
		}
		return $aus;
	}

	/**
	 * Ob WooCommerce die Bestellungen in seinen eigenen Tabellen fuehrt (HPOS) - wie `Monatsstand\Marktplatz`.
	 */
	private static function hpos(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}
}
