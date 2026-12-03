<?php
/**
 * Der Abdruck eines Monats: woran ein Lauf merkt, dass sich seit seiner Stichzeit etwas geaendert hat (Paket 2,
 * DECISIONS [753], Probe Zeilen 3 und 6; zweite Fassung Bauplan 3.7, [755], [756]).
 *
 * Seit 3.7 liest der kostenlose Weg einen fertigen Monatsstand, statt den Monat bei jedem Ansehen neu zu rechnen. Der
 * Abdruck muss deshalb alles kennen, was Pruefliste und Zeilen lesen - sonst zeigte ein gespeicherter Monat nach einer
 * Aenderung still den alten Stand:
 *
 * - die Vorgaenge des Monats: Anzahl und zwei reihenfolgefreie Pruefsummen ueber Kennung, Aenderungszeit, Status und den
 *   Aenderungszaehler des Vorgangs (`Aenderungen`: In der aelteren Speicherart aendert eine Speicherung, die nur Felder,
 *   Positionen oder eine Rechnung betrifft, die Aenderungszeit nicht), in einer Abfrage (gemessen ohne Zaehler: 10 588
 *   Vorgaenge in 0,003 bis 0,008 s, beide Speicher). Seit [800] dazu die Bestellungen, die im Monat BEZAHLT wurden:
 *   Gebucht wird zum Tag der Zahlung (`Extf\Buchungstag`), und eine Vorkasse vom Vormonat gehoert in diesen. Mit den
 *   genauen Monatsgrenzen und ohne Entwuerfe und Papierkorb:
 *   Ein Tag Rand und die Kassen-Entwuerfe liessen den Abdruck am Monatsersten mit jeder neuen Bestellung wechseln - jeder
 *   Lauf haette neu begonnen, bis er aufgibt. Wechselt ein Vorgang in den Papierkorb oder aus dem Entwurf, aendert sich
 *   die Zaehlung trotzdem;
 * - die Eltern der Erstattungen des Monats, auch aus frueheren Monaten, ebenso mit ihrem Zaehler: Eine Korrektur an einer
 *   Dezember-Bestellung aendert Konto, Text und Belegnummer einer Januar-Erstattungszeile, und ihr Status entscheidet G12;
 * - den Einstellungsstand (`einstellungen()`).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\OrderSnapshots;

/**
 * Ein Abdruck, verglichen am Anfang und am Ende eines Laufs - und bei jedem Lesen eines fertigen.
 */
final class Abdruck {

	/**
	 * Der Abdruck des Monats jetzt.
	 *
	 * Gelesen wird der massgebliche Speicher - die HPOS-Tabelle, wenn sie fuehrt, sonst die Beitraege -, und er steht
	 * im Abdruck: Wechselt er waehrend des Laufs, ist das ein Grund zum Neustart wie jede andere Aenderung.
	 *
	 * @param string $period JJJJ-MM.
	 * @return array{anzahl: int, summe: string, xor: string, eltern: string, speicher: string, einstellungen: string}
	 */
	public static function jetzt( string $period ): array {
		global $wpdb;
		$grenzen = OrderSnapshots::month_bounds_utc( $period );
		$von     = $grenzen['start']->format( 'Y-m-d H:i:s' );
		$bis     = $grenzen['end']->format( 'Y-m-d H:i:s' );
		$zaehler = Tabellen::name( Tabellen::AENDERUNG );
		$hpos    = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			$tabelle = $wpdb->prefix . 'wc_orders';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ein Abdruck ist genau das Gegenteil eines Zwischenspeichers.
			$zeile = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS anzahl, COALESCE(SUM(CRC32(CONCAT(o.id, ':', COALESCE(o.date_updated_gmt, ''), ':', o.status, ':', COALESCE(a.zaehler, 0)))), 0) AS summe, COALESCE(BIT_XOR(CRC32(CONCAT(o.id, ':', COALESCE(o.date_updated_gmt, ''), ':', o.status, ':', COALESCE(a.zaehler, 0)))), 0) AS xor_wert FROM %i o LEFT JOIN %i a ON a.vorgang = o.id WHERE o.type IN ('shop_order', 'shop_order_refund') AND o.status NOT IN ('wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash') AND ( ( o.date_created_gmt >= %s AND o.date_created_gmt < %s ) OR o.id IN ( SELECT d.order_id FROM %i d WHERE d.date_paid_gmt >= %s AND d.date_paid_gmt < %s ) )",
					$tabelle,
					$zaehler,
					$von,
					$bis,
					$wpdb->prefix . 'wc_order_operational_data',
					$von,
					$bis
				),
				ARRAY_A
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
			$eltern = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS anzahl, COALESCE(SUM(CRC32(CONCAT(o.id, ':', COALESCE(o.date_updated_gmt, ''), ':', o.status, ':', COALESCE(a.zaehler, 0)))), 0) AS summe, COALESCE(BIT_XOR(CRC32(CONCAT(o.id, ':', COALESCE(o.date_updated_gmt, ''), ':', o.status, ':', COALESCE(a.zaehler, 0)))), 0) AS xor_wert FROM %i o LEFT JOIN %i a ON a.vorgang = o.id WHERE o.id IN (SELECT r.parent_order_id FROM %i r WHERE r.type = 'shop_order_refund' AND r.date_created_gmt >= %s AND r.date_created_gmt < %s)",
					$tabelle,
					$zaehler,
					$tabelle,
					$von,
					$bis
				),
				ARRAY_A
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
			$zeile = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS anzahl, COALESCE(SUM(CRC32(CONCAT(o.ID, ':', o.post_modified_gmt, ':', o.post_status, ':', COALESCE(a.zaehler, 0)))), 0) AS summe, COALESCE(BIT_XOR(CRC32(CONCAT(o.ID, ':', o.post_modified_gmt, ':', o.post_status, ':', COALESCE(a.zaehler, 0)))), 0) AS xor_wert FROM %i o LEFT JOIN %i a ON a.vorgang = o.ID WHERE o.post_type IN ('shop_order', 'shop_order_refund') AND o.post_status NOT IN ('wc-checkout-draft', 'checkout-draft', 'auto-draft', 'trash') AND ( ( o.post_date_gmt >= %s AND o.post_date_gmt < %s ) OR o.ID IN ( SELECT m.post_id FROM %i m WHERE m.meta_key = '_date_paid' AND CAST( m.meta_value AS UNSIGNED ) >= %d AND CAST( m.meta_value AS UNSIGNED ) < %d ) )",
					$wpdb->posts,
					$zaehler,
					$von,
					$bis,
					$wpdb->postmeta,
					$grenzen['start']->getTimestamp(),
					$grenzen['end']->getTimestamp()
				),
				ARRAY_A
			);
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
			$eltern = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(*) AS anzahl, COALESCE(SUM(CRC32(CONCAT(o.ID, ':', o.post_modified_gmt, ':', o.post_status, ':', COALESCE(a.zaehler, 0)))), 0) AS summe, COALESCE(BIT_XOR(CRC32(CONCAT(o.ID, ':', o.post_modified_gmt, ':', o.post_status, ':', COALESCE(a.zaehler, 0)))), 0) AS xor_wert FROM %i o LEFT JOIN %i a ON a.vorgang = o.ID WHERE o.ID IN (SELECT r.post_parent FROM %i r WHERE r.post_type = 'shop_order_refund' AND r.post_date_gmt >= %s AND r.post_date_gmt < %s)",
					$wpdb->posts,
					$zaehler,
					$wpdb->posts,
					$von,
					$bis
				),
				ARRAY_A
			);
		}
		return array(
			'anzahl'        => (int) ( $zeile['anzahl'] ?? 0 ),
			'summe'         => (string) ( $zeile['summe'] ?? '0' ),
			'xor'           => (string) ( $zeile['xor_wert'] ?? '0' ),
			'eltern'        => (int) ( $eltern['anzahl'] ?? 0 ) . ':' . (string) ( $eltern['summe'] ?? '0' ) . ':' . (string) ( $eltern['xor_wert'] ?? '0' ),
			'speicher'      => $hpos ? 'wc_orders' : 'posts',
			'einstellungen' => self::einstellungen( $period ),
		);
	}

	/**
	 * Der Einstellungsstand: alles ausser den Vorgaengen, was Pruefliste, Zeilen und Saetze eines Monats lesen.
	 *
	 * - die Einstellungen des Plugins und des Rechnungsmoduls (ob es an ist, bestimmt, ob eine Momentaufnahme eine
	 *   Rechnungsnummer traegt) und die Freigaben des Monats (R6 nimmt Fremdwaehrung aus den Zeilen);
	 * - die Zeitzone des Shops (die Regel zur Zeitzone) und die zwei Optionen der Konflikterkennung (G7, nicht verfuegbar);
	 * - die aktiven Plugins: Bestellnummern laufen durch ihre Filter, eigene Status melden sie an (G15);
	 * - die Fassungen von Saldofest und WooCommerce: Eine neue Fassung kann anders rechnen, und die Tabellen ueberleben
	 *   die Aktualisierung; dazu die Bauart der gespeicherten Teile (`Lauf::BAUART`);
	 * - die Sprache der Website: Saetze werden beim Rechnen geschrieben, in dieser Sprache (`Monatsstand::sprache()`);
	 * - ob der Monat noch offen ist (R5): Ein Lauf eines offenen Monats gilt nicht mehr, wenn er endet;
	 * - was die Pruefliste seit [823] am Shop fragt und keine Einstellung des Plugins ist (`shopfakten()`, Paket 3,
	 *   LGP-7030-025, [829]): die Nachkommastellen der Preise (G33, der Satz von R15), welche Produkte Germanized als
	 *   differenzbesteuert fuehrt (G37) und - nur fuer einen Kleinunternehmer - die Einnahmen des Jahres bis zum Ende des
	 *   Monats (G39), in denen die Belege frueherer Monate stehen. Bis dahin blieb ein Stand gueltig, wenn nur eines
	 *   davon sich aenderte, und die Pruefliste zeigte die neue Regel erst mit dem naechsten neuen Stand.
	 *
	 * Nicht mehr darin (Paket 2, Schritt 5.5, Bauplan E1): die Sprache des Benutzers und die Adresse der Verwaltung. Mit
	 * ihnen hing der Stand am Aufrufer - ein Verwalter mit englischer Oberflaeche oder eine Anfrage ueber HTTPS statt des
	 * Loopbacks von WP-Cron hatte einen anderen Abdruck, und jeder Blick begann den Monat neu. Der Lauf rechnet jetzt in
	 * der Sprache der Website und speichert Verweise relativ zur Verwaltung (`Admin\Verweis`).
	 *
	 * @param string $period JJJJ-MM - Freigaben und R5 gelten je Monat.
	 */
	public static function einstellungen( string $period ): string {
		$jetzt = new \DateTimeImmutable( 'now', new \DateTimeZone( OrderSnapshots::BUCHUNGSZEITZONE ) );
		return hash(
			'sha256',
			(string) wp_json_encode(
				array(
					\Saldofest\Settings::all(),
					\Saldofest\Invoice\InvoiceSettings::all(),
					// Die lokale Freigabe gehoert nicht dazu (Paket 2, Schritt 6.5; [773] F1): Fremdwaehrung bucht nie, eine
					// Freigabe oeffnet nur die Sperre des lokalen Exports und aendert keine Zeile des Stands.
					wp_timezone()->getName(),
					\Saldofest\Invoice\ConflictDetection::unavailable(),
					\Saldofest\Invoice\ConflictDetection::g7_findings(),
					(array) get_option( 'active_plugins', array() ),
					is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array(),
					defined( 'SALDOFEST_VERSION' ) ? (string) constant( 'SALDOFEST_VERSION' ) : '',
					Lauf::BAUART,
					defined( 'WC_VERSION' ) ? (string) constant( 'WC_VERSION' ) : '',
					Monatsstand::sprache(),
					$period >= $jetzt->format( 'Y-m' ),
					self::shopfakten( $period ),
				)
			)
		);
	}

	/**
	 * Was die Pruefliste am Shop fragt und keine Einstellung ist - G33, G37 und G39 (Paket 3, LGP-7030-025, [829]).
	 *
	 * - `preisstellen`: die Nachkommastellen, mit denen der Shop rechnet (`Shopfakten::preisstellen()`) - eine Option.
	 * - `differenzbesteuert`: welche Produkte und Varianten Germanized als differenzbesteuert fuehrt, als Anzahl und zwei
	 *   reihenfolgefreie Pruefsummen ueber ihre Kennungen; eine Abfrage am Index von `meta_key`. Welche Bestellungen des
	 *   Monats sie enthalten, kennt der Abdruck schon - das Kennzeichen am Produkt nicht.
	 * - `jahreseinnahmen`: nur, wenn am Ende des Monats die Kleinunternehmerregelung gilt - nur dann zaehlt G39 das Jahr
	 *   (`Checklist::kleinunternehmer_am()`), und nur dann kostet der Abdruck die Summe am Speicher. Sie enthaelt die
	 *   Zahlungen und Erstattungen frueherer Monate, die der Abdruck des Monats sonst nicht sieht.
	 *
	 * Ohne Datenbank (die reine Probe) bleiben die beiden letzten leer.
	 *
	 * @param string $period JJJJ-MM.
	 * @return array{preisstellen: int, differenzbesteuert: string|null, jahreseinnahmen: int|null}
	 */
	public static function shopfakten( string $period ): array {
		global $wpdb;
		$aus = array(
			'preisstellen'       => \Saldofest\Checks\Shopfakten::preisstellen(),
			'differenzbesteuert' => null,
			'jahreseinnahmen'    => null,
		);
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_row' ) || ! isset( $wpdb->postmeta ) ) {
			return $aus;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ein Abdruck ist das Gegenteil eines Zwischenspeichers; eine Eigenschaft eines fremden Plugins an Produkten.
		$zeile                     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS anzahl, COALESCE(SUM(CRC32(post_id)), 0) AS summe, COALESCE(BIT_XOR(CRC32(post_id)), 0) AS xor_wert FROM %i WHERE meta_key = '_differential_taxation' AND meta_value = 'yes'",
				$wpdb->postmeta
			),
			ARRAY_A
		);
		$aus['differenzbesteuert'] = (int) ( $zeile['anzahl'] ?? 0 ) . ':' . (string) ( $zeile['summe'] ?? '0' ) . ':' . (string) ( $zeile['xor_wert'] ?? '0' );
		$issuer                    = (array) ( \Saldofest\Invoice\InvoiceSettings::all()['issuer'] ?? array() );
		$monatsende                = gmdate( 'Y-m-d\TH:i:s\Z', OrderSnapshots::month_bounds_utc( $period )['end']->getTimestamp() - 1 );
		if ( \Saldofest\Checks\Checklist::kleinunternehmer_am( $monatsende, $issuer ) ) {
			$aus['jahreseinnahmen'] = \Saldofest\Checks\Shopfakten::jahreseinnahmen( $period );
		}
		return $aus;
	}
}
