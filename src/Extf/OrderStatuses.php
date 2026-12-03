<?php
/**
 * GENERATED - do not edit. Source: fixtures/order-statuses.json
 * Regenerate: node scripts/generate-shared-constants.mjs
 *
 * Befund A2-7: these lists used to be four separate literals in two
 * languages with nothing comparing them.
 *
 * @package Saldofest
 */

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Which WooCommerce order statuses count, and which of them are booked.
 */
final class OrderStatuses {
	/**
	 * Was Shop und Dienst für einen Monat gleich zählen: die Prüfsumme (Route 5: Anzahl, Summe, Fingerabdruck der Änderungszeiten), die Rückfrage (Route 5b) und welche Statuswechsel das Plugin meldet (einer, dessen altes oder neues Ende hier steht). Beide Seiten zählen dieselbe Menge, sonst meldet der Abgleich jeden Tag eine Abweichung, die nie heilt (K-2, [120]). 'cancelled' steht darin, weil beide Seiten eine stornierte Bestellung und ihre Erstattungen mitzählen - gebucht wird sie deshalb nicht (5.6). Über eine Buchung entscheidet diese Menge nicht mehr: Seit [774] bucht der Dienst aus dem Monatsstand des Plugins, und eine Zahlung bindet nur an eine Bestellung aus 'bookable' (LGP-0204-018). Hier stand bis zum 17.10.2026, an diese Menge werde eine Zahlung gebunden und die Monatsübersicht melde sie (LGP-7030-022).
	 *
	 * @var string[]
	 */
	public const SYNCED = array( 'processing', 'completed', 'refunded', 'cancelled' );

	/**
	 * Bestellungen, die Erlöszeilen erzeugen (5.6, normativ). Eine Erstattung wird gebucht, wenn ihre Bestellung hier steht - sonst gäbe es eine Gutschrift auf einen Erlös, der nie gebucht wurde (A2-7).
	 *
	 * @var string[]
	 */
	public const BOOKABLE = array( 'processing', 'completed', 'refunded' );

	/**
	 * Bezahlt: der Auslöser für die Rechnungsstellung (5.9) und die Menge, aus der die Musterrechnung ihre neueste Bestellung nimmt. Kein Teil der Buchungslogik - 'refunded' ist bezahlt und wird gebucht, bekommt aber keine neue Rechnung.
	 *
	 * @var string[]
	 */
	public const PAID = array( 'processing', 'completed' );

	/**
	 * Nicht gebucht, aber benannt: Blaupause 5.3 zaehlt genau diese Status als 'wird nicht gebucht' auf, und G2 nennt die ersten drei dem Haendler. Die Liste existiert, damit die Gegenfrage beantwortbar ist - eine uebertragene Bestellung, deren Status WEDER hier noch in 'bookable' steht, faellt aus beiden Buechern und wird von keinem Befund genannt (R3-03: shipped, abgeholt, jeder Status eines Status-Plugins). Genau diese Restmenge meldet G15.
	 *
	 * @var string[]
	 */
	public const NAMED_OPEN = array( 'pending', 'on-hold', 'failed', 'cancelled', 'checkout-draft' );

	/**
	 * LGP-0206-005, LGP-0256-003 ([818]): So nennt die deutsche Sprachdatei von WooCommerce die Status (translate.wordpress.org, WooCommerce stable, de und de/formal, Kontext „Order status“, beobachtet am 25.09.2026). Bis zum 17.10.2026 standen die deutschen Namen an drei Stellen von Hand - und an allen dreien anders: „Rückerstattet“ in G2, im Zählweise-Absatz beider Begleitblätter und im leeren Monat des Plugins, „Zahlung ausstehend“ und „Wartend“ auf der Konfliktseite des Dienstes, eine Probe verlangte „Rückerstattet“ auf dem Blatt. Der Satz, der geschrieben wurde, damit die Kanzlei die Status im Shop wiederfindet, nannte ein Wort, das es dort nicht gibt. Jetzt steht jeder Name einmal hier, und die Proben halten die Sätze dagegen.
	 *
	 * @var array<string, string>
	 */
	public const LABELS_DE = array(
		'pending'        => 'Bezahlung ausstehend',
		'processing'     => 'In Bearbeitung',
		'on-hold'        => 'In Wartestellung',
		'completed'      => 'Abgeschlossen',
		'cancelled'      => 'Storniert',
		'refunded'       => 'Erstattet',
		'failed'         => 'Fehlgeschlagen',
		'checkout-draft' => 'Entwurf',
	);

	/**
	 * Whether an order of this status produces revenue lines.
	 *
	 * @param string $status WooCommerce order status.
	 */
	public static function is_bookable( string $status ): bool {
		return in_array( $status, self::BOOKABLE, true );
	}

	/**
	 * Whether an order of this status is named to the merchant instead of
	 * booked (R3-03).
	 *
	 * Every transmitted order gets one of two answers: it is booked, or a
	 * checklist finding names it. A status in neither list is the silent
	 * remainder G15 reports.
	 *
	 * @param string $status WooCommerce order status.
	 */
	public static function is_named_open( string $status ): bool {
		return in_array( $status, self::NAMED_OPEN, true );
	}

	/**
	 * Whether a refund of an order with this status is booked (A2-7).
	 *
	 * A credit note against revenue that was never booked is not a
	 * correction, it is an invention - so the refund follows its parent.
	 * The service applies the identical rule; both are generated from the
	 * same file.
	 *
	 * @param string $parent_status Status of the refunded order.
	 */
	public static function refund_is_bookable( string $parent_status ): bool {
		return self::is_bookable( $parent_status );
	}
}
