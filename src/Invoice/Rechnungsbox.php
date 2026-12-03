<?php
/**
 * Die Rechnung auf der Bestellseite (Paket 4, LGP-6011-027).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Fragt ein Kaeufer „Wo ist meine Rechnung?“, oeffnet der Haendler die Bestellung. Dort stand bis Paket 4 nichts: keine
 * Nummer, kein Versandstand, kein Download - der Weg fuehrte ueber den Bereich E-Rechnung, die Liste, den Filter. Und
 * nach der Bestellaktion „Rechnung ausstellen (Saldofest)“ erfuhr er auf dieser Seite nicht, ob sie entstanden war
 * (LGP-6011-026).
 *
 * Der Kasten zeigt jedes Dokument der Bestellung - Rechnung, Stornorechnung - mit Stand und Download, und wenn es keines
 * gibt, warum nicht. Er liest nur; jede Handlung bleibt dort, wo sie ihre Rueckfrage hat (Reiter E-Rechnung,
 * Bestellaktion).
 */
final class Rechnungsbox {

	/**
	 * Den Kasten fuer beide Bestellbildschirme anmelden - Beitragsspeicher und HPOS.
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'anmelden' ) );
	}

	/**
	 * `add_meta_boxes`: auf der alten und der neuen Bestellseite.
	 */
	public static function anmelden(): void {
		foreach ( array( 'shop_order', 'woocommerce_page_wc-orders' ) as $bildschirm ) {
			add_meta_box( 'saldofest-rechnung', __( 'Rechnung (Saldofest)', 'saldofest' ), array( self::class, 'ausgeben' ), $bildschirm, 'side', 'default' );
		}
	}

	/**
	 * Der Inhalt des Kastens.
	 *
	 * @param mixed $objekt WP_Post (Beitragsspeicher) oder WC_Order (HPOS).
	 */
	public static function ausgeben( $objekt ): void {
		Typografie::drucken( static fn() => self::ausgeben_inhalt( $objekt ) );
	}

	/**
	 * What `ausgeben()` prints; it binds the output (`Typografie::drucken()`).
	 *
	 * @param mixed $objekt WP_Post (Beitragsspeicher) oder WC_Order (HPOS).
	 */
	private static function ausgeben_inhalt( $objekt ): void {
		$order = $objekt instanceof \WC_Order ? $objekt : null;
		if ( null === $order && is_object( $objekt ) && isset( $objekt->ID ) ) {
			$gefunden = wc_get_order( (int) $objekt->ID );
			$order    = $gefunden instanceof \WC_Order ? $gefunden : null;
		}
		if ( null === $order ) {
			return;
		}
		$rows    = InvoicesRepo::for_order( $order->get_id() );
		$geltend = InvoicesRepo::in_force( $rows );

		$abweichung = (string) $order->get_meta( Triggers::ABWEICHUNG );
		if ( '' !== $abweichung && null !== $geltend ) {
			echo '<p><strong>' . esc_html__( 'Bestellung nach der Rechnung geändert', 'saldofest' ) . '</strong><br />' . esc_html( $abweichung ) . '</p>';
		}

		if ( array() === $rows ) {
			echo '<p>' . esc_html( self::ohne_rechnung( $order ) ) . '</p>';
			return;
		}

		$storniert = InvoicesRepo::cancelled_ids( $rows );
		$darf      = current_user_can( \Saldofest\Plugin::CAPABILITY );
		echo '<ul style="margin:0">';
		foreach ( $rows as $row ) {
			echo '<li style="margin-bottom:10px">';
			echo '<strong>' . esc_html( self::titel( $row, isset( $storniert[ (int) $row['id'] ] ), null !== $geltend && (int) $geltend['id'] === (int) $row['id'] ) ) . '</strong><br />';
			echo esc_html( self::stand( $row ) );
			if ( $darf ) {
				echo '<br />' . wp_kses_post( self::verweise( $row ) );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * „Rechnung RE-2026-00001 · in Kraft“ - Art, Nummer und Geltung eines Dokuments.
	 *
	 * @param array<string, mixed> $row       Zeile aus `saldofest_invoices`.
	 * @param bool                 $storniert Ob eine Stornorechnung dieser Bestellung sie aufhebt.
	 * @param bool                 $in_kraft  Ob sie die Rechnung in Kraft ist.
	 */
	public static function titel( array $row, bool $storniert, bool $in_kraft ): string {
		if ( InvoicesRepo::TYPE_CANCELLATION === (string) ( $row['type'] ?? '' ) ) {
			/* translators: %s: cancellation number */
			return sprintf( __( 'Stornorechnung %s', 'saldofest' ), (string) $row['number'] );
		}
		if ( $storniert ) {
			/* translators: %s: invoice number */
			return sprintf( __( 'Rechnung %s · storniert', 'saldofest' ), (string) $row['number'] );
		}
		return $in_kraft
			/* translators: %s: invoice number */
			? sprintf( __( 'Rechnung %s · in Kraft', 'saldofest' ), (string) $row['number'] )
			/* translators: %s: invoice number */
			: sprintf( __( 'Rechnung %s', 'saldofest' ), (string) $row['number'] );
	}

	/**
	 * Datum, Format und Versandstand eines Dokuments.
	 *
	 * Paket 4 (LGP-0418-014): „versendet“, nicht „zugestellt“ - WordPress oder das Mail-Plugin hat die Mail angenommen;
	 * ob sie im Postfach ankam, weiss niemand ausser dem Postfach.
	 *
	 * @param array<string, mixed> $row Zeile aus `saldofest_invoices`.
	 */
	public static function stand( array $row ): string {
		$format = InvoicesRepo::FORMAT_XRECHNUNG === (string) ( $row['format'] ?? '' ) ? 'XRechnung' : 'ZUGFeRD';
		switch ( (string) ( $row['delivery_status'] ?? '' ) ) {
			case 'sent':
				$versand = '' === (string) ( $row['delivered_at'] ?? '' )
					? __( 'versendet', 'saldofest' )
					/* translators: %s: date and time */
					: sprintf( __( 'versendet am %s', 'saldofest' ), \Saldofest\Format::datetime_de( (string) $row['delivered_at'] ) );
				break;
			case 'failed':
				$versand = __( 'Versand fehlgeschlagen – der Grund steht in den Details im Bereich E-Rechnung', 'saldofest' );
				break;
			default:
				$versand = __( 'noch nicht versendet', 'saldofest' );
		}
		return sprintf(
			/* translators: 1: issue date, 2: format name, 3: delivery state */
			__( 'vom %1$s · %2$s · %3$s', 'saldofest' ),
			\Saldofest\Format::date_de( (string) ( $row['issue_date'] ?? '' ) ),
			$format,
			$versand
		);
	}

	/**
	 * PDF, XML und der Weg in den Bereich E-Rechnung - dieselbe Haendlertuer wie die Liste dort.
	 *
	 * @param array<string, mixed> $row Zeile aus `saldofest_invoices`.
	 */
	private static function verweise( array $row ): string {
		// The links go through the same door as the list in the E-Rechnung tab and are built by the same function: the
		// nonce of that door is bound to the invoice.
		$id      = (int) $row['id'];
		$links   = array();
		$tuer    = static function ( string $art ) use ( $id ): string {
			return \Saldofest\Admin\InvoiceTab::action_url( 'saldofest_inv_download', $id, array( 'kind' => $art ) );
		};
		$links[] = '<a href="' . esc_url( $tuer( 'pdf' ) ) . '">' . esc_html__( 'PDF', 'saldofest' ) . '</a>';
		if ( '' !== (string) ( $row['xml_path'] ?? '' ) ) {
			$links[] = '<a href="' . esc_url( $tuer( 'xml' ) ) . '">' . esc_html__( 'XML', 'saldofest' ) . '</a>';
		}
		$links[] = '<a href="' . esc_url( \Saldofest\Admin\AdminPage::url( 'erechnung', array( 'sf_invoice' => $id ) ) ) . '">' . esc_html__( 'Details im Bereich E-Rechnung', 'saldofest' ) . '</a>';
		return implode( ' · ', $links );
	}

	/**
	 * Warum diese Bestellung keine Rechnung hat - aus dem, was die Bestellung selbst traegt.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function ohne_rechnung( \WC_Order $order ): string {
		$gesperrt = (string) $order->get_meta( '_saldofest_invoice_blocked' );
		if ( '' !== $gesperrt ) {
			/* translators: %s: reason */
			return sprintf( __( 'Keine Rechnung ausgestellt – %s', 'saldofest' ), $gesperrt );
		}
		$befunde = json_decode( (string) $order->get_meta( '_saldofest_invoice_findings' ), true );
		if ( is_array( $befunde ) && array() !== $befunde ) {
			return sprintf(
				/* translators: 1: number of findings, 2: first finding */
				_n(
					'Keine Rechnung ausgestellt – die Prüfung vor der Nummernvergabe hat %1$s Punkt gefunden: %2$s',
					'Keine Rechnung ausgestellt – die Prüfung vor der Nummernvergabe hat %1$s Punkte gefunden, zuerst: %2$s Alle stehen im Bereich E-Rechnung.',
					count( $befunde ),
					'saldofest'
				),
				\Saldofest\Format::count( count( $befunde ) ),
				(string) ( $befunde[0]['message'] ?? '' )
			);
		}
		$herkunft = (string) $order->get_meta( Herkunft::META );
		if ( '' !== $herkunft ) {
			return Herkunft::satz( $herkunft );
		}
		if ( in_array( (string) $order->get_status(), \Saldofest\Export\OrderSnapshots::ANZAHLUNG, true ) ) {
			return self::anzahlung_satz();
		}
		return self::noch_keine( (string) InvoiceSettings::all()['issue_trigger'] );
	}

	/**
	 * Was der Kasten zu einer Bestellung sagt, auf die erst eine Anzahlung eingegangen ist (Durchsicht Paket 4, [836]).
	 *
	 * Sie bekommt keine Rechnung, solange sie „Teilweise bezahlt“ steht (`OrderStatuses::PAID` kennt den Status nicht),
	 * und die Schlussrechnung zieht keine Anzahlungsrechnung ab. Der Kasten sagte nur „Noch keine Rechnung“. Gelesen wird
	 * nur, was die Bestellung traegt - der Kasten schreibt nichts.
	 */
	public static function anzahlung_satz(): string {
		return __( 'Noch keine Rechnung: Auf diese Bestellung ist erst eine Anzahlung eingegangen. Saldofest stellt die Rechnung aus, wenn sie ganz bezahlt ist – über den ganzen Betrag. Haben Sie über die Anzahlung selbst eine Rechnung ausgestellt, muss die Schlussrechnung sie abziehen (§ 14 Abs. 5 Satz 2 UStG); das tut Saldofests Rechnung nicht. Stellen Sie die Schlussrechnung dann selbst aus.', 'saldofest' );
	}

	/**
	 * „Noch keine Rechnung“ - und wann sie entsteht, nach dem Ausloeser dieses Shops.
	 *
	 * @param string $ausloeser `on_payment`, `on_completed` oder `manual`.
	 */
	public static function noch_keine( string $ausloeser ): string {
		switch ( $ausloeser ) {
			case 'on_completed':
				return __( 'Noch keine Rechnung. Sie entsteht, wenn die Bestellung auf „Abgeschlossen“ steht.', 'saldofest' );
			case 'manual':
				return __( 'Noch keine Rechnung. Sie entsteht, wenn Sie bei den Bestellaktionen „Rechnung ausstellen (Saldofest)“ wählen.', 'saldofest' );
			default:
				return __( 'Noch keine Rechnung. Sie entsteht, sobald die Bestellung bezahlt ist.', 'saldofest' );
		}
	}
}
