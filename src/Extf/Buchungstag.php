<?php
/**
 * Der Buchungstag einer Bestellung - der Tag ihrer Zahlung, sonst der Tag der Bestellung (Paket 3, LGP-0285-007,
 * DECISIONS [800]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Bis zum 16.10.2026 buchte Saldofest jede Bestellung zum Tag der Bestellung, und Readme, Hilfe und Website nannten
 * das „nach vereinbarten Entgelten (Soll-Versteuerung)“. Das Recht knuepft an keiner Stelle an die Bestellung: Bei
 * der Sollversteuerung entsteht die Steuer mit Ablauf des Monats der Lieferung - und wird vorher bezahlt, mit Ablauf
 * des Monats der Zahlung (§ 13 Abs. 1 Nr. 1 Buchst. a Satz 1 und 4 UStG); bei der Istversteuerung mit der Zahlung
 * (Buchst. b). Eine Vorkasse vom 30. September, am 2. Oktober bezahlt, gehoert in den Oktober. Gebucht wurde sie im
 * September - und weil sie erst mit der Zahlung buchbar wurde, aenderte sie einen Monat, der oft schon bei der
 * Kanzlei lag (LGP-0222-006).
 *
 * WooCommerce vermerkt die Zahlung (`date_paid`), sobald eine Bestellung bezahlt in Bearbeitung geht - bei Karte und
 * PayPal im Augenblick der Bestellung, bei Vorkasse, wenn der Haendler den Eingang bestaetigt. Die Rechnung nennt
 * genau diesen Tag schon als Liefer- und Leistungsdatum (Blaupause 5.9.5, BT-72). Fehlt er, gilt der Tag der Bestellung.
 *
 * Wo bezahlt wird, NACHDEM geliefert ist (Nachnahme, Kauf auf Rechnung), setzt WooCommerce das Datum, wenn die
 * Bestellung in Bearbeitung geht - meist mit der Bestellung. Dann bucht der Tag wie bisher; die Grenze
 * `ist-versteuerung` nennt es.
 *
 * Bewusst ohne WordPress bis auf die eine Frage an die Bestellung in `von()`; die Monatsauswahl steht in
 * `Export\OrderSnapshots::buchbare_seite()`.
 */
final class Buchungstag {

	/**
	 * Der Buchungstag einer Bestellung, oder null, wenn sie weder Zahlung noch Anlage traegt (G16 nennt sie).
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	public static function von( \WC_Order $order ): ?\WC_DateTime {
		return $order->get_date_paid() ?? $order->get_date_created();
	}

	/**
	 * Der Buchungstag aus einer Momentaufnahme (`date_paid_gmt`, sonst `date_created_gmt`), in UTC wie `gmt_iso()`.
	 *
	 * Eine Momentaufnahme ohne `date_paid_gmt` - aus der Zeit vor Paket 3, oder aus einer Probe - bucht wie bisher.
	 *
	 * @param array<string, mixed> $order Momentaufnahme einer Bestellung.
	 */
	public static function aus( array $order ): string {
		$bezahlt = (string) ( $order['date_paid_gmt'] ?? '' );
		return '' !== $bezahlt ? $bezahlt : (string) ( $order['date_created_gmt'] ?? '' );
	}
}
