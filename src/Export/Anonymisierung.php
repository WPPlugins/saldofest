<?php
/**
 * Was eine anonymisierte Bestellung zum Buchen behaelt (Paket 3, LGP-0431-008).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce anonymisiert Bestellungen auf zwei regulaeren Wegen - eine Loeschanfrage nach Art. 17 DSGVO und die
 * Aufbewahrungsfristen unter „Konten & Datenschutz“ - und leert dabei auch `billing_country`, `shipping_country` und
 * `transaction_id` (`WC_Privacy_Erasers::remove_order_personal_data()`). Seit dem einen Rechner ([774]) rechnet das
 * Plugin einen Monat aus der lebenden Bestellung: Ohne Land buchte eine OSS- oder Auslandsbestellung danach als
 * Inlandsumsatz, und ein Wiederholungslauf eines laengst gelieferten Monats waere ein anderer Stapel.
 *
 * Unmittelbar vor dem Leeren (`woocommerce_privacy_before_remove_order_personal_data`) haelt Saldofest fest, was die
 * Buchung braucht: die beiden Laenderkuerzel, das daraus abgeleitete Steuergebiet, die Kennung des Zahlungsvorgangs,
 * die USt-IdNr. des Kaeufers und ob die Anschrift eine Firma nannte. Die Buchung muss sie zehn Jahre nachvollziehbar
 * halten (§ 147 AO, § 14b UStG; Art. 17 Abs. 3 Buchst. b DSGVO). Name, Anschrift, Postleitzahl, Ort, Telefon und
 * E-Mail bleiben geloescht ([822]).
 */
final class Anonymisierung {

	/** Der Metaschluessel an der Bestellung. */
	public const META = '_saldofest_buchungsangaben';

	/** Haengt sich an WooCommerces Loeschung. */
	public static function register(): void {
		add_action( 'woocommerce_privacy_before_remove_order_personal_data', array( self::class, 'merke' ) );
	}

	/**
	 * Haelt die Buchungsangaben fest, bevor WooCommerce sie leert.
	 *
	 * @param mixed $order Die Bestellung, die gleich anonymisiert wird.
	 */
	public static function merke( $order ): void {
		// Durchsicht Paket 3 ([832]): Wer zweimal anonymisiert, findet beim zweiten Mal schon die Platzhalter in der
		// Bestellung - festgehalten bleibt, was beim ersten Mal da war.
		if ( ! $order instanceof \WC_Order || array() !== self::gemerkt( $order ) ) {
			return;
		}
		$order->update_meta_data(
			self::META,
			array(
				'billing_country'         => (string) $order->get_billing_country(),
				'shipping_country'        => (string) $order->get_shipping_country(),
				'transaction_id'          => (string) $order->get_transaction_id(),
				// Die USt-IdNr. des Kaeufers belegt die steuerfreie Lieferung (G26, R18) - manches Plugin loescht sie mit.
				'buyer_vat_id'            => (string) \Saldofest\Invoice\OrderInvoiceData::buyer_vat_id( $order ),
				// Ob die Anschrift eine Firma nannte (G26) - ja oder nein, nicht der Name.
				'firma'                   => '' !== trim( (string) $order->get_billing_company() ),
				// Das Steuergebiet aus Postleitzahl, Provinz und Ort - das Ergebnis, nicht die Anschrift ([805]).
				'steuergebiet_waren'      => OrderSnapshots::steuergebiet( $order, false ),
				'steuergebiet_leistungen' => OrderSnapshots::steuergebiet( $order, true ),
			)
		);
		// Kein eigenes Speichern: WooCommerce speichert die Bestellung gleich danach, mit diesem Feld.
	}

	/**
	 * Der Wert, mit dem gebucht wird: nach einer Anonymisierung der festgehaltene, sonst der lebende.
	 *
	 * Festgehalten wird nur unmittelbar vor WooCommerces Loeschung; was danach in der Bestellung steht, ist ein Platzhalter.
	 * WooCommerce ersetzt je nach Art des Felds durch leer (Land), durch „0“ (Kennung des Zahlungsvorgangs) oder durch
	 * „[deleted]“ - uebersetzt, auf Deutsch „[gelöscht]“ (Text, etwa die USt-IdNr. eines Plugins). Gebucht werden darf
	 * keiner davon; geprueft am echten WooCommerce in `e2e/plugin/assert-anonymisierung.php`.
	 *
	 * Rein, damit eine Probe sie ohne WooCommerce erreicht.
	 *
	 * @param string               $live       Was die Bestellung heute traegt.
	 * @param array<string, mixed> $gemerkt    Was vor der Anonymisierung festgehalten wurde.
	 * @param string               $schluessel billing_country, shipping_country oder transaction_id.
	 */
	public static function buchungswert( string $live, array $gemerkt, string $schluessel ): string {
		return array_key_exists( $schluessel, $gemerkt ) ? (string) $gemerkt[ $schluessel ] : $live;
	}

	/**
	 * Was vor der Anonymisierung unter diesem Schluessel festgehalten wurde - oder null.
	 *
	 * @param array<string, mixed> $gemerkt    Was vor der Anonymisierung festgehalten wurde.
	 * @param string               $schluessel Der Schluessel.
	 */
	public static function vorher( array $gemerkt, string $schluessel ): ?string {
		$wert = trim( (string) ( $gemerkt[ $schluessel ] ?? '' ) );
		return '' !== $wert ? $wert : null;
	}

	/**
	 * Die festgehaltenen Buchungsangaben einer Bestellung - leer, wenn sie nie anonymisiert wurde.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 * @return array<string, mixed>
	 */
	public static function gemerkt( \WC_Order $order ): array {
		$wert = $order->get_meta( self::META );
		return is_array( $wert ) ? $wert : array();
	}
}
