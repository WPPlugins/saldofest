<?php
/**
 * The hint line Blaupause 5.9.6 promises for a refunded order (Befund A5-9).
 *
 * 5.9.6, verbatim: "Eine Woo-Erstattung erzeugt KEINE automatische
 * Stornorechnung: Teilerstattungen sind der Normalfall, und ob eine
 * Teilerstattung eine Rechnungskorrektur ist, entscheidet der Haendler.
 * Stattdessen erscheint die Erstattung im Tab 'E-Rechnung' als Hinweiszeile
 * mit dem Aktionsvorschlag 'Storno erzeugen'."
 *
 * The first half was built and is right. The second was not: the invoice
 * module listened to no refund hook at all - `woocommerce_order_refunded`
 * reached the sync module and nothing else - and the tab rendered three
 * notice blocks, none of them about refunds. The merchant saw a refunded
 * order and an unchanged invoice list, and nothing anywhere said that the
 * two might belong together.
 *
 * "Storno erzeugen" did exist, but as an unconditional row action next to
 * EVERY invoice in force. That is a different thing: it is the button, not
 * the hint. A button that is always there says nothing about this order.
 *
 * The state lives on the order, in the same shape as `_saldofest_invoice_blocked`
 * and `_saldofest_invoice_findings` (3.16): one meta key, read back by a bounded
 * admin query. It is deliberately NOT a scan over the invoice list - that
 * list is capped at 200 rows, and loading 200 orders to ask each one about
 * its refunds is exactly the cost that made the same screen unusable in
 * DECISIONS [242].
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Money;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Marks orders whose refund the merchant has not answered yet.
 */
final class RefundNotice {

	/** Order meta carrying the refunded total in cents. */
	public const META = '_saldofest_invoice_refund_hint';

	/**
	 * Hook the refund.
	 */
	public static function register(): void {
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refund' ), 20, 2 );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'on_status' ), 20, 3 );
		// Paket 4 (LGP-0231-005): und auf das Loeschen einer Erstattung.
		add_action( 'woocommerce_refund_deleted', array( self::class, 'on_refund_deleted' ), 20, 2 );
		// Paket 4 (LGP-0422-003): Papierkorb und Loeschen - in beiden Speicherarten.
		add_action( 'woocommerce_before_trash_order', array( self::class, 'vor_dem_entfernen' ), 10, 1 );
		add_action( 'woocommerce_before_delete_order', array( self::class, 'vor_dem_entfernen' ), 10, 1 );
		add_action( 'wp_trash_post', array( self::class, 'vor_dem_entfernen_beitrag' ), 10, 1 );
		add_action( 'before_delete_post', array( self::class, 'vor_dem_entfernen_beitrag' ), 10, 1 );
		add_action( 'woocommerce_untrash_order', array( self::class, 'zurueckgeholt' ), 10, 1 );
		add_action( 'untrashed_post', array( self::class, 'zurueckgeholt' ), 10, 1 );
	}

	/** Option: Rechnungen in Kraft, deren Bestellung im Papierkorb liegt oder geloescht ist (Paket 4, LGP-0422-003). */
	public const OHNE_BESTELLUNG = 'saldofest_rechnung_ohne_bestellung';

	/**
	 * Eine Bestellung mit geltender Rechnung geht in den Papierkorb oder wird geloescht (Paket 4, LGP-0422-003).
	 *
	 * Bisher geschah das ohne ein Wort: Die Rechnung blieb in Kraft und beim Kaeufer, die Bestellung fiel aus jedem
	 * Export - eine Rechnung ohne Buchung, ueber die keine Pruefregel sprach. Jetzt steht eine Notiz an der Bestellung
	 * (sie ist zu lesen, solange es sie im Papierkorb gibt), und die Rechnung steht in der Liste `OHNE_BESTELLUNG`, bis
	 * die Bestellung zurueckgeholt oder die Rechnung storniert ist.
	 *
	 * @param int $order_id Order id.
	 */
	public static function vor_dem_entfernen( $order_id ): void {
		$geltend = InvoicesRepo::in_force( InvoicesRepo::for_order( (int) $order_id ) );
		if ( null === $geltend ) {
			return;
		}
		$order                         = wc_get_order( (int) $order_id );
		$liste                         = (array) get_option( self::OHNE_BESTELLUNG, array() );
		$liste[ (int) $geltend['id'] ] = array(
			'number'       => (string) $geltend['number'],
			'order'        => (int) $order_id,
			'order_number' => $order instanceof \WC_Order ? (string) $order->get_order_number() : (string) $order_id,
			'at'           => time(),
		);
		update_option( self::OHNE_BESTELLUNG, $liste, false );
		if ( $order instanceof \WC_Order ) {
			$order->add_order_note(
				Typografie::text(
					sprintf(
						/* translators: %s: invoice number */
						__( 'Saldofest: Zu dieser Bestellung gilt die Rechnung %s weiter. Fand der Verkauf nicht statt, stellen Sie eine Stornorechnung aus; sonst holen Sie die Bestellung zurück – ohne sie fehlt die Buchung zur Rechnung.', 'saldofest' ),
						(string) $geltend['number']
					)
				)
			);
		}
		\Saldofest\Log::warn( 'invoice_order_removed', 'An order with an invoice in force was trashed or deleted.', array( 'invoice' => (int) $geltend['id'] ) );
	}

	/**
	 * Dasselbe fuer die aeltere Speicherart: Bestellungen sind dort Beitraege des Typs `shop_order`.
	 *
	 * @param int $post_id Post id.
	 */
	public static function vor_dem_entfernen_beitrag( $post_id ): void {
		if ( 'shop_order' === get_post_type( (int) $post_id ) ) {
			self::vor_dem_entfernen( (int) $post_id );
		}
	}

	/**
	 * Die Bestellung ist aus dem Papierkorb zurueck - ihre Rechnung hat wieder eine Bestellung.
	 *
	 * @param int $order_id Order or post id.
	 */
	public static function zurueckgeholt( $order_id ): void {
		self::aus_der_liste( static fn( array $eintrag ): bool => (int) $eintrag['order'] === (int) $order_id );
	}

	/**
	 * Eintraege aus der Liste nehmen.
	 *
	 * @param callable $passt fn( array $eintrag ): bool.
	 */
	public static function aus_der_liste( callable $passt ): void {
		$liste = (array) get_option( self::OHNE_BESTELLUNG, array() );
		$rest  = array_filter( $liste, static fn( $eintrag ): bool => ! ( is_array( $eintrag ) && $passt( $eintrag ) ) );
		if ( count( $rest ) !== count( $liste ) ) {
			update_option( self::OHNE_BESTELLUNG, $rest, false );
		}
	}

	/**
	 * Die Rechnungen ohne Bestellung, fuer den Reiter: Nummer, Bestellnummer, seit wann.
	 *
	 * @return array<int, array{number: string, order: int, order_number: string, at: int}>
	 */
	public static function ohne_bestellung(): array {
		$liste = (array) get_option( self::OHNE_BESTELLUNG, array() );
		return array_filter( $liste, 'is_array' );
	}

	/**
	 * Der Satz zu einer Rechnung ohne Bestellung (LGP-0422-003).
	 *
	 * @param string $number       Rechnungsnummer.
	 * @param string $order_number Bestellnummer.
	 * @param bool   $geloescht    Die Bestellung ist endgueltig geloescht, nicht nur im Papierkorb.
	 */
	public static function ohne_bestellung_satz( string $number, string $order_number, bool $geloescht = false ): string {
		if ( $geloescht ) {
			return sprintf(
				/* translators: 1: invoice number, 2: order number */
				__( 'Rechnung %1$s gilt weiter, aber ihre Bestellung %2$s ist endgültig gelöscht – im Buchungsstapel fehlt damit die Buchung zu dieser Rechnung. Fand der Verkauf nicht statt, stellen Sie eine Stornorechnung aus. Fand er statt, geben Sie die Rechnung Ihrer Kanzlei, damit sie von Hand gebucht wird.', 'saldofest' ),
				$number,
				$order_number
			);
		}
		return sprintf(
			/* translators: 1: invoice number, 2: order number */
			__( 'Rechnung %1$s gilt weiter, aber ihre Bestellung %2$s liegt im Papierkorb – zur Rechnung fehlt damit die Buchung. Fand der Verkauf statt, holen Sie die Bestellung aus dem Papierkorb zurück; fand er nicht statt, stellen Sie eine Stornorechnung aus.', 'saldofest' ),
			$number,
			$order_number
		);
	}

	/**
	 * Status, in denen eine Bestellung keine Leistung mehr traegt (Paket 4, LGP-0418-019).
	 */
	public const OHNE_LEISTUNG = array( 'cancelled', 'refunded', 'failed' );

	/**
	 * Eine Bestellung mit geltender Rechnung geht auf „Storniert“, „Erstattet“ oder „Fehlgeschlagen“ (LGP-0418-019).
	 *
	 * Bis Paket 4 hoerte das Rechnungsmodul nach der Ausstellung nur auf eine Erstattung in WooCommerce. Wer eine
	 * Bestellung stornierte, ohne Geld zurueckzubuchen (Vorkasse nie bezahlt, Ware nie versandt), sah eine Rechnung in
	 * Kraft und nirgends einen Satz dazu - die Rechnung blieb, die Buchung nicht.
	 *
	 * @param int    $order_id Order id.
	 * @param string $von      Previous status (unused).
	 * @param string $nach     New status, without the `wc-` prefix.
	 */
	public static function on_status( $order_id, $von = '', $nach = '' ): void {
		unset( $von );
		if ( ! in_array( (string) $nach, self::OHNE_LEISTUNG, true ) ) {
			return;
		}
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof \WC_Order || null === InvoicesRepo::in_force( InvoicesRepo::for_order( (int) $order_id ) ) ) {
			return;
		}
		$order->update_meta_data( self::META, (string) self::refunded_cents( $order ) );
		$order->save();
	}

	/**
	 * A refund happened: mark the order if it has an invoice in force.
	 *
	 * @param int $order_id  Order id.
	 * @param int $refund_id Refund id (unused - the total is read from the
	 *                       order, because a second refund must update the
	 *                       hint rather than add a second one).
	 */
	public static function on_refund( $order_id, $refund_id = 0 ): void {
		unset( $refund_id );

		/*
		 * Paket 4 (LGP-0231-021): Dieser Haken laeuft INNERHALB von `wc_create_refund()`, in dessen `try`. Wirft er, loescht
		 * WooCommerce die Erstattung - obwohl der Zahlungsdienst das Geld zu diesem Zeitpunkt schon zurueckgebucht hat.
		 * Ein Hinweis, der nicht entstehen konnte, ist ein Protokolleintrag; eine verschwundene Erstattung waere ein
		 * Buchungsfehler. Kein Saldofest-Rueckruf in einem Transaktionshaken von WooCommerce wirft.
		 */
		try {
			$order = wc_get_order( (int) $order_id );
			if ( ! $order instanceof \WC_Order ) {
				return;
			}
			// No invoice in force means there is nothing to correct: either none
			// was ever issued, or the merchant has already answered with a
			// cancellation. `in_force` IS that rule - a wrapper around it would
			// only be a second name for the same sentence.
			$documents = InvoicesRepo::for_order( (int) $order_id );
			if ( null === InvoicesRepo::in_force( $documents ) ) {
				return;
			}
			$order->update_meta_data( self::META, (string) self::refunded_cents( $order ) );
			$order->save();
		} catch ( \Throwable $e ) {
			\Saldofest\Log::error( 'refund_notice_failed', get_class( $e ) . ': ' . $e->getMessage(), array( 'order' => (int) $order_id ) );
		}
	}

	/**
	 * Eine Erstattung wurde geloescht (Paket 4, LGP-0231-005).
	 *
	 * WooCommerce bietet das im Bestellbildschirm an - fuer eine versehentlich gebuchte Erstattung. Der Hinweis hoerte
	 * nur auf das Anlegen: Er blieb mit dem alten Betrag stehen, und sein erster Knopf war „Stornorechnung ausstellen“.
	 *
	 * @param int $refund_id Refund id (unused).
	 * @param int $order_id  Order id.
	 */
	public static function on_refund_deleted( $refund_id, $order_id ): void {
		unset( $refund_id );
		try {
			$order = wc_get_order( (int) $order_id );
			if ( $order instanceof \WC_Order && '' !== (string) $order->get_meta( self::META ) ) {
				self::nachziehen( $order );
			}
		} catch ( \Throwable $e ) {
			\Saldofest\Log::error( 'refund_notice_failed', get_class( $e ) . ': ' . $e->getMessage(), array( 'order' => (int) $order_id ) );
		}
	}

	/**
	 * Stimmt der Hinweis noch? Wenn nicht, wird er richtig: neuer Betrag, oder er geht (Paket 4, LGP-0231-005,
	 * LGP-1007-011).
	 *
	 * Gefragt wird die Bestellung, nicht die Kopie in der Marke: Eine Erstattung, die WooCommerce nach diesem Haken
	 * zurueckrollte, oder eine, die der Haendler loeschte, hinterliess sonst einen Hinweis ueber Geld, das nie oder
	 * nicht mehr zurueckging. Eine Bestellung ohne Erstattung, die auf „Storniert“, „Erstattet“ oder „Fehlgeschlagen“
	 * steht, behaelt ihn - das ist der Fall aus `on_status()`.
	 *
	 * @param \WC_Order $order Order.
	 * @return bool Ob der Hinweis bleibt.
	 */
	public static function nachziehen( \WC_Order $order ): bool {
		$cents = self::refunded_cents( $order );
		if ( 0 === $cents && ! in_array( (string) $order->get_status(), self::OHNE_LEISTUNG, true ) ) {
			self::clear( $order );
			return false;
		}
		if ( (string) $cents !== (string) $order->get_meta( self::META ) ) {
			$order->update_meta_data( self::META, (string) $cents );
			$order->save();
		}
		return true;
	}

	/**
	 * The refunded amount of an order in cents, positive.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function refunded_cents( \WC_Order $order ): int {
		// Befund A22b-03: Hier stand `(int) round( (float) ... * 100 )` -
		// Geld ueber einen Float, an `Money::to_cents` vorbei. Zwei Dinge
		// waren daran falsch: Die Multiplikation mit 100 im Float erzeugt
		// genau die Ungenauigkeit, gegen die es diese Klasse gibt (5.6.1,
		// "never via float"), und `round()` rundet zur naechsten geraden
		// Zahl hin, wo dieses Haus von der Null weg rundet (R3-04). Bei
		// einem Betrag, der auf 5 endet, ergeben die beiden Wege
		// verschiedene Cent - und die Erstattungszahl steht im Hinweis, den
		// der Haendler liest.
		return Money::to_cents( $order->get_total_refunded() );
	}

	/**
	 * The merchant has answered - the hint goes.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function clear( \WC_Order $order ): void {
		if ( '' === (string) $order->get_meta( self::META ) ) {
			return;
		}
		$order->delete_meta_data( self::META );
		$order->save();
	}

	/**
	 * Der Haendler hat entschieden, dass keine Korrektur noetig ist - der Hinweis geht, mit einer Notiz an der Bestellung
	 * (Paket 4, LGP-0418-005, LGP-1007-012). Bis dahin liess er sich nur mit einem Storno schliessen; wer eine
	 * Teilerstattung zu Recht stehen liess, behielt ihn fuer immer.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $wer   Wer entschieden hat (Anzeigename).
	 */
	public static function schliessen( \WC_Order $order, string $wer ): void {
		if ( '' === (string) $order->get_meta( self::META ) ) {
			return;
		}
		$order->add_order_note(
			Typografie::text(
				sprintf(
					/* translators: %s: user who decided */
					__( 'Saldofest: Hinweis „Rechnung noch in Kraft“ geschlossen – die Rechnung gilt weiter, keine Korrektur (von %s).', 'saldofest' ),
					$wer
				)
			)
		);
		self::clear( $order );
	}

	/**
	 * The sentence the tab prints (11.3: what, what it means, what next).
	 *
	 * @param string $order_number Order number as the shop shows it.
	 * @param int    $cents        Refunded amount in cents.
	 * @param string $status       Status of the order now (Paket 4, LGP-0418-019) - names a cancellation without refund.
	 */
	public static function sentence( string $order_number, int $cents, string $status = '' ): string {
		if ( 0 === $cents && in_array( $status, self::OHNE_LEISTUNG, true ) ) {
			return sprintf(
				/* translators: 1: order number, 2: status name as WooCommerce shows it */
				__( 'Bestellung %1$s steht auf „%2$s“, ihre Rechnung gilt aber weiter. Wurde nicht geliefert, heben Sie die Rechnung mit einer Stornorechnung auf; war der Status nur ein Versehen, schließen Sie den Hinweis.', 'saldofest' ),
				$order_number,
				function_exists( 'wc_get_order_status_name' ) ? (string) wc_get_order_status_name( $status ) : $status
			);
		}
		// Der Massstab, nicht nur „entscheiden Sie“ - geliefert oder
		// nicht. Nach einer Lieferung berichtigt die Erstattung die Steuer, nicht die Rechnung (§ 17 Abs. 1, Abs. 2 Nr. 3 UStG;
		// Abschnitt 17.1 Abs. 3a UStAE). Ohne Lieferung ist die ausgewiesene Steuer unberechtigt; berichtigt wird sie erst,
		// wenn die Rechnung gegenueber dem Kunden fuer ungueltig erklaert ist - das ist der Storno (§ 14c Abs. 2 UStG,
		// Abschnitt 14c.2 Abs. 2 Nr. 2 und Abs. 3 UStAE).
		return sprintf(
			/* translators: 1: order number, 2: refunded amount */
			__( 'Zu Bestellung %1$s wurde eine Erstattung über %2$s gebucht. Saldofest stellt dazu keine automatische Stornorechnung aus. Wurde geliefert und nur ein Teil erstattet oder Ware zurückgegeben, bleibt die Rechnung richtig: Die Erstattung berichtigt die Umsatzsteuer, nicht die Rechnung (§ 17 UStG) – schließen Sie den Hinweis. Wurde nie geliefert und alles erstattet, heben Sie die Rechnung mit einer Stornorechnung auf (§ 14c Abs. 2 UStG).', 'saldofest' ),
			$order_number,
			self::euro( $cents )
		);
	}

	/**
	 * German amount with two decimals.
	 *
	 * Bis zum 07.09.2026 stand hier `number_format_i18n()`. Das schreibt in
	 * der Sprache der WEBSITE - auf einem englischen WordPress also
	 * "1,234.56 €", mitten in einem deutschen Satz ueber eine Erstattung. Ein
	 * Punkt und ein Komma entscheiden dort ueber den Faktor tausend.
	 *
	 * `Money::format_de()` ist der Weg, den die anderen zehn Geldausgaben des
	 * Plugins schon vorher gegangen sind. Diese eine war die Ausnahme. Mit
	 * dem Zeichen ist es `Money::format_eur()`: Ein geschuetztes Leerzeichen
	 * haelt Betrag und Euro in einer Zeile.
	 *
	 * @param int $cents Amount in cents.
	 */
	private static function euro( int $cents ): string {
		return \Saldofest\Money::format_eur( $cents );
	}
}
