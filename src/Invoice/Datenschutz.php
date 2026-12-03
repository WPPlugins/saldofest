<?php
/**
 * Der Kaeufer als betroffene Person: Auskunft, Loeschanfrage, Textvorschlag (Paket 4, LGP-6015-005).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress hat Werkzeuge fuer die Rechte der Betroffenen (Werkzeuge → „Personenbezogene Daten exportieren“ und
 * „… loeschen“) und einen Leitfaden fuer die Datenschutzerklaerung. Saldofest kam in keinem davon vor: Eine Auskunft
 * nach Art. 15 DSGVO zaehlte die Rechnungen nicht auf, die Saldofest ueber eine Kundin fuehrt, eine Loeschanfrage sagte
 * nicht, warum sie bleiben, und der Haendler fand keinen Satz dafuer, dass Rechnungsbilder an die Saldofest-App gehen.
 *
 * - Auskunft: je Bestellung der Kundin die Rechnungen und Stornorechnungen mit Nummer, Datum, Art und Betrag, dazu die
 *   Angaben, die Saldofest an der Kasse erfragt (USt-IdNr., Kaeuferreferenz).
 * - Loeschung: nichts - Rechnungen und ihre Angaben sind zehn Jahre aufzubewahren (§ 147 Abs. 1 Nr. 4 und Abs. 3 AO,
 *   § 14b UStG; Art. 17 Abs. 3 Buchst. b DSGVO). Die Antwort sagt es, statt still nichts zu tun. Die Bestellung selbst
 *   anonymisiert WooCommerce; was die Buchung davon behaelt, haelt `Export\Anonymisierung` fest.
 * - Textvorschlag fuer die Datenschutzerklaerung des Shops.
 */
final class Datenschutz {

	/** Kennung im Werkzeug von WordPress. */
	private const SCHLUESSEL = 'saldofest-rechnungen';

	/** Je Seite so viele Bestellungen. */
	private const JE_SEITE = 20;

	/** Haengt sich an die Werkzeuge von WordPress. */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'eraser' ) );
		add_action( 'admin_init', array( self::class, 'textvorschlag' ) );
	}

	/**
	 * Meldet den Exporter an.
	 *
	 * @param array<string, mixed> $exporters Die Exporter.
	 * @return array<string, mixed>
	 */
	public static function exporter( $exporters ): array {
		$exporters                     = is_array( $exporters ) ? $exporters : array();
		$exporters[ self::SCHLUESSEL ] = array(
			'exporter_friendly_name' => __( 'Rechnungen (Saldofest)', 'saldofest' ),
			'callback'               => array( self::class, 'exportieren' ),
		);
		return $exporters;
	}

	/**
	 * Meldet den Loescher an.
	 *
	 * @param array<string, mixed> $erasers Die Loescher.
	 * @return array<string, mixed>
	 */
	public static function eraser( $erasers ): array {
		$erasers                     = is_array( $erasers ) ? $erasers : array();
		$erasers[ self::SCHLUESSEL ] = array(
			'eraser_friendly_name' => __( 'Rechnungen (Saldofest)', 'saldofest' ),
			'callback'             => array( self::class, 'loeschen' ),
		);
		return $erasers;
	}

	/**
	 * Die Rechnungen einer E-Mail-Adresse, seitenweise.
	 *
	 * @param string $email E-Mail-Adresse.
	 * @param int    $seite Seite, ab 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function exportieren( $email, $seite = 1 ): array {
		$bestellungen = self::bestellungen( (string) $email, max( 1, (int) $seite ) );
		$daten        = array();
		foreach ( $bestellungen as $bestellung ) {
			$daten = array_merge( $daten, self::eintraege( $bestellung ) );
		}
		return array(
			'data' => $daten,
			'done' => count( $bestellungen ) < self::JE_SEITE,
		);
	}

	/**
	 * Was eine Loeschanfrage mit den Rechnungen tut: nichts, mit Begruendung.
	 *
	 * @param string $email E-Mail-Adresse.
	 * @param int    $seite Seite, ab 1.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function loeschen( $email, $seite = 1 ): array {
		$bestellungen = self::bestellungen( (string) $email, max( 1, (int) $seite ) );
		$behalten     = false;
		foreach ( $bestellungen as $bestellung ) {
			if ( InvoicesRepo::has_invoice( $bestellung->get_id() ) ) {
				$behalten = true;
				break;
			}
		}
		return array(
			'items_removed'  => false,
			'items_retained' => $behalten,
			'messages'       => $behalten ? array( self::aufbewahrungssatz() ) : array(),
			'done'           => count( $bestellungen ) < self::JE_SEITE,
		);
	}

	/**
	 * Warum Rechnungen bleiben.
	 */
	public static function aufbewahrungssatz(): string {
		return __( 'Rechnungen und Stornorechnungen zu Bestellungen dieser Person bewahrt Saldofest auf: Sie sind zehn Jahre aufzubewahren (§ 147 AO, § 14b UStG). Die Löschpflicht greift erst danach (Art. 17 Abs. 3 Buchst. b DSGVO).', 'saldofest' );
	}

	/**
	 * Rein: die Eintraege einer Bestellung fuer die Auskunft.
	 *
	 * @param array<int, array<string, mixed>> $belege   Die Belege der Bestellung (Zeilen aus `saldofest_invoices`).
	 * @param string                           $bestellnr Bestellnummer.
	 * @param array<string, string>            $angaben  Angaben von der Kasse (Bezeichnung => Wert).
	 * @param int                              $geltend  Kennung der Rechnung, die gilt (`InvoicesRepo::in_force()`), oder 0.
	 * @return array<int, array{group_id: string, group_label: string, item_id: string, data: array<int, array{name: string, value: string}>}>
	 */
	public static function eintraege_aus( array $belege, string $bestellnr, array $angaben, int $geltend = 0 ): array {
		$aus = array();
		foreach ( $belege as $beleg ) {
			$daten = array(
				array(
					'name'  => __( 'Nummer', 'saldofest' ),
					'value' => (string) ( $beleg['number'] ?? '' ),
				),
				array(
					'name'  => __( 'Art', 'saldofest' ),
					'value' => InvoicesRepo::TYPE_CANCELLATION === (string) ( $beleg['type'] ?? '' ) ? __( 'Stornorechnung', 'saldofest' ) : __( 'Rechnung', 'saldofest' ),
				),
				array(
					'name'  => __( 'Stand', 'saldofest' ),
					'value' => InvoicesRepo::TYPE_INVOICE === (string) ( $beleg['type'] ?? '' ) && (int) ( $beleg['id'] ?? 0 ) !== $geltend ? __( 'aufgehoben', 'saldofest' ) : __( 'gültig', 'saldofest' ),
				),
				array(
					'name'  => __( 'Datum', 'saldofest' ),
					'value' => (string) ( $beleg['issue_date'] ?? '' ),
				),
				array(
					'name'  => __( 'Bestellung', 'saldofest' ),
					'value' => $bestellnr,
				),
				array(
					'name'  => __( 'Betrag', 'saldofest' ),
					'value' => \Saldofest\Money::format_de( (int) ( $beleg['total_gross_cents'] ?? 0 ) ) . ' ' . (string) ( $beleg['currency'] ?? 'EUR' ),
				),
			);
			foreach ( $angaben as $name => $wert ) {
				$daten[] = array(
					'name'  => (string) $name,
					'value' => (string) $wert,
				);
			}
			$aus[] = array(
				'group_id'    => self::SCHLUESSEL,
				'group_label' => __( 'Rechnungen (Saldofest)', 'saldofest' ),
				'item_id'     => 'saldofest-beleg-' . (int) ( $beleg['id'] ?? 0 ),
				'data'        => $daten,
			);
		}
		return $aus;
	}

	/**
	 * Der Textvorschlag fuer die Datenschutzerklaerung des Shops.
	 */
	public static function textvorschlag(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			'Saldofest',
			Typografie::html(
				'<p>' . esc_html__( 'Zu jeder Bestellung stellen wir eine Rechnung aus und bewahren sie zehn Jahre auf (§ 147 AO, § 14b UStG). Sie enthält Ihren Namen, Ihre Anschrift, die bestellten Waren und Leistungen und gegebenenfalls Ihre Umsatzsteuer-Identifikationsnummer.', 'saldofest' ) . '</p>'
				. '<p>' . esc_html__( 'Für unsere Buchhaltung übertragen wir Angaben zu Bestellungen an die Saldofest-App, die daraus die Buchungsdaten für unsere Steuerkanzlei erstellt. Haben wir die Übertragung der Rechnungsbilder eingeschaltet, gehen auch die Rechnungen selbst dorthin. Grundlage ist unsere gesetzliche Buchführungspflicht (Art. 6 Abs. 1 Buchst. c DSGVO); die Verarbeitung geschieht in unserem Auftrag (Art. 28 DSGVO).', 'saldofest' ) . '</p>'
			)
		);
	}

	/**
	 * Die Eintraege einer Bestellung.
	 *
	 * @param \WC_Order $bestellung Die Bestellung.
	 * @return array<int, array<string, mixed>>
	 */
	private static function eintraege( \WC_Order $bestellung ): array {
		$angaben = array();
		$ust     = OrderInvoiceData::buyer_vat_id( $bestellung );
		if ( null !== $ust ) {
			$angaben[ __( 'Umsatzsteuer-Identifikationsnummer', 'saldofest' ) ] = $ust;
		}
		$referenz = trim( (string) $bestellung->get_meta( '_saldofest_leitweg_id' ) );
		if ( '' !== $referenz ) {
			$angaben[ __( 'Käuferreferenz (Leitweg-ID)', 'saldofest' ) ] = $referenz;
		}
		$belege  = InvoicesRepo::for_order( $bestellung->get_id() );
		$geltend = InvoicesRepo::in_force( $belege );
		return self::eintraege_aus( $belege, (string) $bestellung->get_order_number(), $angaben, null === $geltend ? 0 : (int) $geltend['id'] );
	}

	/**
	 * Die Bestellungen einer E-Mail-Adresse, eine Seite.
	 *
	 * @param string $email E-Mail-Adresse.
	 * @param int    $seite Seite, ab 1.
	 * @return array<int, \WC_Order>
	 */
	private static function bestellungen( string $email, int $seite ): array {
		if ( '' === trim( $email ) || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}
		$gefunden = wc_get_orders(
			array(
				'billing_email' => $email,
				'limit'         => self::JE_SEITE,
				'page'          => $seite,
				'orderby'       => 'ID',
				'order'         => 'ASC',
				'status'        => array_keys( wc_get_order_statuses() ),
			)
		);
		return array_values( array_filter( is_array( $gefunden ) ? $gefunden : array(), static fn( $b ): bool => $b instanceof \WC_Order ) );
	}
}
