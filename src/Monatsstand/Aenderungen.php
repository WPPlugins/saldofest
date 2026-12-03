<?php
/**
 * Der Aenderungszaehler je Bestellung und Erstattung (Paket 2, Bauplan 3.7, DECISIONS [755], [756]).
 *
 * Seit 3.7 liest der kostenlose Weg einen fertigen Monatsstand, statt den Monat bei jedem Ansehen neu zu rechnen. Woran
 * merkt er, dass sich der Monat seitdem geaendert hat? Der Abdruck zaehlt die Vorgaenge mit ihrer Aenderungszeit - aber
 * in der aelteren Speicherart (HPOS aus) setzt WooCommerce die Aenderungszeit nur, wenn sich Datum, Status, Elternteil
 * oder Auszug aendern (`abstract-wc-order-data-store-cpt.php`, `update()`). Eine Rechnungsnummer, eine USt-IdNr., eine
 * Position: gespeichert, ohne dass der Abdruck es saehe. Die Gegenlesung des Entwurfs hat das gefunden.
 *
 * Deshalb zaehlt das Plugin selbst mit - je Vorgang eine Zeile: am Ende jeder Speicherung einer Bestellung oder
 * Erstattung, bei jedem Feld und jeder Position, die jemand ausserhalb einer solchen Speicherung schreibt, beim Loeschen
 * und Papierkorb. Der Abdruck rechnet den Zaehler in die Pruefsumme jedes Vorgangs ein - der Vorgaenge des Monats und der
 * Eltern seiner Erstattungen.
 *
 * Je Vorgang, nicht je Monat: Die erste Fassung zaehlte eine Zeile je Monat. Fuenf Prozesse, die gleichzeitig Rechnungen
 * fuer Januar-Bestellungen ausstellten, wollten alle dieselbe Zeile hochzaehlen - mitten in der Nummern-Transaktion der
 * Rechnung -, und MariaDB 11 lehnte das ab („Record has changed since last read“, Snapshot-Isolation). Eine Zeile je
 * Vorgang hat diese Enge nicht. Und gezaehlt wird nie innerhalb dieser Transaktion: Rechnung und Storno speichern die
 * Bestellung erst danach (`Issuer::issue_document()`), und dieses Speichern zaehlt.
 *
 * Innerhalb einer Speicherung feuert WordPress einen Haken je geaendertem Feld; die zaehlen nicht, die Speicherung zaehlt
 * an ihrem Ende einmal. Was ein Plugin an WordPress und WooCommerce vorbei direkt in die Datenbank schreibt, sieht der
 * Zaehler nicht.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

/**
 * Zaehlen.
 */
final class Aenderungen {

	/**
	 * Vorgaenge, die gerade gespeichert werden - Kennung => Tiefe.
	 *
	 * @var array<int, int>
	 */
	private static $in_speicherung = array();

	/**
	 * Die Haken.
	 */
	public static function register(): void {
		foreach ( array( 'woocommerce_before_order_object_save', 'woocommerce_before_order_refund_object_save' ) as $haken ) {
			add_action( $haken, array( self::class, 'vor_speichern' ), 10, 1 );
		}
		foreach ( array( 'woocommerce_after_order_object_save', 'woocommerce_after_order_refund_object_save' ) as $haken ) {
			add_action( $haken, array( self::class, 'nach_speichern' ), 10, 1 );
		}
		foreach ( array( 'woocommerce_before_delete_order', 'woocommerce_trash_order', 'woocommerce_untrash_order', 'woocommerce_order_refunded' ) as $haken ) {
			add_action( $haken, array( self::class, 'bei_vorgang' ), 10, 1 );
		}
		add_action( 'woocommerce_refund_deleted', array( self::class, 'bei_geloeschter_erstattung' ), 10, 2 );
		add_action( 'woocommerce_new_order_item', array( self::class, 'bei_position' ), 10, 3 );
		add_action( 'woocommerce_update_order_item', array( self::class, 'bei_position' ), 10, 3 );
		add_action( 'woocommerce_before_delete_order_item', array( self::class, 'bei_geloeschter_position' ), 10, 1 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $haken ) {
			add_action( $haken, array( self::class, 'bei_beitragsfeld' ), 10, 2 );
		}
		// Paket 3 (LGP-7030-001, [824]): Die Leistungsart haelt die Position beim Anlegen fest - ein spaeter umgestelltes
		// Produkt bucht einen alten Monat nicht anders. Und fuer Positionen von vorher, die keinen Vermerk tragen, zaehlt
		// eine Umstellung des Produkts als Aenderung seiner Bestellungen (LGP-7030-008).
		add_action( 'woocommerce_before_order_item_object_save', array( \Saldofest\Extf\Leistungsart::class, 'vermerken' ), 10, 1 );
		foreach ( array( 'woocommerce_before_product_object_save', 'woocommerce_before_product_variation_object_save' ) as $haken ) {
			add_action( $haken, array( self::class, 'bei_produktart' ), 10, 1 );
		}
	}

	/**
	 * Ein Produkt wird gespeichert: Wird es virtuell oder herunterladbar - oder hoert auf, es zu sein -, zaehlt jede
	 * Bestellung, die es verkauft (Paket 3, LGP-7030-008).
	 *
	 * Eine Position, die beim Verkauf ihren Vermerk bekam (`Extf\Leistungsart::VERMERK`), bucht danach wie zuvor; ihr
	 * Monat rechnet einmal neu und ergibt dieselbe Datei. Eine Position von vorher bucht nach dem Produkt von heute - ohne
	 * diese Zaehlung bliebe ihr gespeicherter Monatsstand bei der alten Kontenwahl, bis sich etwas anderes aendert.
	 *
	 * @param mixed $product Das Produkt, das gleich gespeichert wird.
	 */
	public static function bei_produktart( $product ): void {
		if ( ! $product instanceof \WC_Product || (int) $product->get_id() <= 0 ) {
			return;
		}
		$aenderungen = $product->get_changes();
		if ( array_key_exists( 'virtual', $aenderungen ) || array_key_exists( 'downloadable', $aenderungen ) ) {
			self::bei_produkt( (int) $product->get_id() );
		}
	}

	/**
	 * Eine Speicherung beginnt - Felder und Positionen dieses Vorgangs zaehlen bis zu ihrem Ende nicht einzeln.
	 *
	 * @param mixed $vorgang Bestellung oder Erstattung.
	 */
	public static function vor_speichern( $vorgang ): void {
		$id = $vorgang instanceof \WC_Abstract_Order ? (int) $vorgang->get_id() : 0;
		if ( $id > 0 ) {
			self::$in_speicherung[ $id ] = ( self::$in_speicherung[ $id ] ?? 0 ) + 1;
		}
	}

	/**
	 * Eine Speicherung ist zu Ende: Jetzt zaehlt sie, einmal.
	 *
	 * @param mixed $vorgang Bestellung oder Erstattung.
	 */
	public static function nach_speichern( $vorgang ): void {
		if ( ! $vorgang instanceof \WC_Abstract_Order ) {
			return;
		}
		$id = (int) $vorgang->get_id();
		if ( isset( self::$in_speicherung[ $id ] ) && --self::$in_speicherung[ $id ] <= 0 ) {
			unset( self::$in_speicherung[ $id ] );
		}
		self::zaehlen( $id );
	}

	/**
	 * Eine Bestellung wird geloescht, in den Papierkorb gelegt, zurueckgeholt oder erstattet.
	 *
	 * @param mixed $id Kennung der Bestellung.
	 */
	public static function bei_vorgang( $id ): void {
		self::zaehlen( (int) $id );
	}

	/**
	 * Eine Erstattung ist geloescht. Ihr Monat verliert einen Vorgang - das sieht die Zaehlung im Abdruck; hier zaehlt
	 * das Elternteil.
	 *
	 * @param mixed $refund_id Erstattung (gibt es nicht mehr).
	 * @param mixed $order_id  Elternteil.
	 */
	public static function bei_geloeschter_erstattung( $refund_id, $order_id = 0 ): void {
		unset( $refund_id );
		self::zaehlen( (int) $order_id );
	}

	/**
	 * Eine Position ist angelegt oder gespeichert - ausserhalb der Speicherung ihrer Bestellung.
	 *
	 * @param mixed $item_id  Position.
	 * @param mixed $item     Die Position (unbenutzt).
	 * @param mixed $order_id Bestellung.
	 */
	public static function bei_position( $item_id, $item = null, $order_id = 0 ): void {
		unset( $item );
		$order_id = (int) $order_id;
		if ( 0 === $order_id && function_exists( 'wc_get_order_id_by_order_item_id' ) ) {
			$order_id = (int) wc_get_order_id_by_order_item_id( (int) $item_id );
		}
		if ( ! isset( self::$in_speicherung[ $order_id ] ) ) {
			self::zaehlen( $order_id );
		}
	}

	/**
	 * Eine Position wird geloescht - solange sie noch zu einer Bestellung gehoert.
	 *
	 * @param mixed $item_id Position.
	 */
	public static function bei_geloeschter_position( $item_id ): void {
		if ( ! function_exists( 'wc_get_order_id_by_order_item_id' ) ) {
			return;
		}
		$order_id = (int) wc_get_order_id_by_order_item_id( (int) $item_id );
		if ( ! isset( self::$in_speicherung[ $order_id ] ) ) {
			self::zaehlen( $order_id );
		}
	}

	/**
	 * Ein Feld eines Beitrags wurde geschrieben - zaehlt nur fuer eine Bestellung oder Erstattung, die gerade nicht
	 * gespeichert wird: ein Plugin, das in der aelteren Speicherart `update_post_meta()` statt der Bestellung ruft.
	 *
	 * @param mixed $meta_id   Feld (unbenutzt).
	 * @param mixed $object_id Beitrag.
	 */
	public static function bei_beitragsfeld( $meta_id, $object_id ): void {
		unset( $meta_id );
		$object_id = (int) $object_id;
		if ( isset( self::$in_speicherung[ $object_id ] ) ) {
			return;
		}
		$typ = get_post_type( $object_id );
		if ( 'shop_order' === $typ || 'shop_order_refund' === $typ ) {
			self::zaehlen( $object_id );
		}
	}

	/**
	 * Ein Produkt hat eine andere Gutschein-Markierung bekommen (Paket 3, [801]): Jede Bestellung, die es verkauft,
	 * zaehlt weiter.
	 *
	 * Die Art eines Gutscheins wird am Produkt gelesen, nicht an der Bestellung (`Extf\Gutschein`). Ohne diese Zeile
	 * hielte R22 einen Monat weiter an, nachdem der Haendler das Produkt - wie der Satz es ihm sagt - als
	 * Einzweck-Gutschein gekennzeichnet hat: Der Monatsstand rechnet nur neu, was sich an einer Bestellung geaendert hat.
	 * Gesucht wird in den Bestellpositionen selbst (`_product_id`, `_variation_id`), wie WooCommerce sie fuehrt - in
	 * beiden Speicherarten dieselbe Tabelle.
	 *
	 * @param int $produkt Kennung des Produkts.
	 */
	public static function bei_produkt( int $produkt ): void {
		global $wpdb;
		if ( $produkt <= 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- die Positionen aller Bestellungen eines Produkts; eine CRUD-Abfrage dafuer gibt es nicht, und der Zaehler muss sie jetzt sehen.
		$vorgaenge = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT i.order_id FROM {$wpdb->prefix}woocommerce_order_items i INNER JOIN {$wpdb->prefix}woocommerce_order_itemmeta m ON m.order_item_id = i.order_item_id WHERE i.order_item_type = 'line_item' AND m.meta_key IN ('_product_id', '_variation_id') AND m.meta_value = %s",
				(string) $produkt
			)
		);
		foreach ( (array) $vorgaenge as $vorgang ) {
			self::zaehlen( (int) $vorgang );
		}
	}

	/**
	 * Einen Vorgang weiterzaehlen - in einer Anweisung, auf seiner eigenen Zeile.
	 *
	 * @param int $vorgang Bestellung oder Erstattung.
	 */
	private static function zaehlen( int $vorgang ): void {
		global $wpdb;
		if ( $vorgang <= 0 ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Tabelle; INSERT ... ON DUPLICATE KEY UPDATE ist die eine atomare Form.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (vorgang, zaehler, geaendert) VALUES (%d, 1, %s) ON DUPLICATE KEY UPDATE zaehler = zaehler + 1, geaendert = VALUES(geaendert)',
				Tabellen::name( Tabellen::AENDERUNG ),
				$vorgang,
				gmdate( 'Y-m-d H:i:s' )
			)
		);
	}
}
