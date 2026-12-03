<?php
/**
 * Rechnungen, die eine angehaltene Installation zurückhält (Bauplan
 * „Richtiger Shop“, E3 und E4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Installation;
use Saldofest\Log;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * BEFUND LGP-6101-003 und LGP-5154-004 (aufgegangen in LGP-6009-022): Eine
 * Kopie des Shops vergab Rechnungsnummern aus dem Kreis des echten Shops - in
 * der Werkstatt entstand RE-2026-00038 in Kopie und Original für zwei
 * verschiedene Käufer (§ 14 Abs. 4 Satz 1 Nr. 4 UStG).
 *
 * Läuft die Installation nicht daheim, bekommt eine Rechnung keine Nummer,
 * sondern eine Marke an der Bestellung. Freigegeben wird aus den Daten - aus
 * den Bestellungen mit Marke, in Portionen -, nicht aus einer gekappten Liste,
 * die ab einer Länge still vergäße. Die vorhandene Wiederholung
 * (`RetryQueue`) taugt als Halteplatz nicht: Ihr `run()` verwirft alles, was
 * kein Sperrfall ist.
 *
 * Nach einem Umzug entscheidet der Händler, was mit den Bestellungen von VOR
 * der ersten Abweichung geschieht (E4): Sie stammen aus der kopierten
 * Datenbank, und ihre Rechnung kann der alte Server schon ausgestellt haben.
 * Solange er nicht entschieden hat, tragen sie die Marke `warten`.
 */
final class Haltestelle {

	/** Die Marke an der Bestellung: Zeitpunkt des Haltens, oder `warten`. */
	public const META = '_saldofest_invoice_gehalten';

	/** Wartet auf die Entscheidung über „vor der Abweichung“. */
	public const WARTEN = 'warten';

	/** Das Ereignis, das freigibt. */
	public const HOOK = 'saldofest_invoice_gehalten_frei';

	/** Ob es etwas Freizugebendes gibt - eine Frage, die `Cron::heal_queues()` bei jeder Anfrage stellt. */
	private const OFFEN = 'saldofest_invoice_gehalten_offen';

	/** Bestellungen je Durchgang. */
	private const PORTION = 50;

	/**
	 * Das Ereignis anmelden.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Eine Rechnung halten, statt sie zu nummerieren.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	public static function halte( \WC_Order $order ): void {
		if ( '' === (string) $order->get_meta( self::META ) ) {
			$order->update_meta_data( self::META, (string) time() );
			$order->save();
			$order->add_order_note( Typografie::text( self::notiz() ) );
			Log::info( 'invoice_gehalten', 'An invoice was held because this installation is paused.', array( 'order' => $order->get_id() ) );
		}
		update_option( self::OFFEN, '1', true );
		Installation::melde();
	}

	/**
	 * Der Satz an der Bestellung.
	 */
	public static function notiz(): string {
		return __( 'Saldofest hat die Rechnung zurückgehalten: Diese WordPress-Installation läuft unter einer anderen Adresse oder Umgebung als bisher. Sie wird ausgestellt, sobald bestätigt ist, dass hier der echte Shop läuft – eine Nummer wurde nicht verbraucht.', 'saldofest' );
	}

	/**
	 * Der Satz an einer Bestellung, deren Rechnung nach der Entscheidung des
	 * Händlers hier nicht mehr entsteht.
	 */
	private static function notiz_verworfen(): string {
		return __( 'Saldofest stellt die zurückgehaltene Rechnung nicht aus: Sie stammt aus der Zeit vor dem Umzug, und nach Ihrer Entscheidung hat der bisherige Server sie erledigt.', 'saldofest' );
	}

	/**
	 * Ob gehaltene Rechnungen auf ihre Freigabe warten (für `Cron::heal_queues()`).
	 *
	 * Zuerst die Marke, die mit jeder Anfrage geladen ist; die Lage nur, wenn
	 * überhaupt etwas gehalten wird.
	 */
	public static function has_work(): bool {
		return '' !== (string) get_option( self::OFFEN, '' ) && ! Installation::angehalten();
	}

	/**
	 * Rein: was mit einer gehaltenen Bestellung geschieht.
	 *
	 * @param int                                           $bezahlt Wann sie bezahlt (sonst angelegt) wurde, Unix-Sekunden.
	 * @param array{grenze: int, entscheidung: string}|null $vorher  `Installation::vorher()`.
	 * @return string `ausstellen`, `warten` oder `verwerfen`.
	 */
	public static function urteil( int $bezahlt, ?array $vorher ): string {
		if ( null === $vorher || $bezahlt >= $vorher['grenze'] ) {
			return 'ausstellen';
		}
		if ( Installation::VORHER_NACHHOLEN === $vorher['entscheidung'] ) {
			return 'ausstellen';
		}
		return Installation::VORHER_VERWORFEN === $vorher['entscheidung'] ? 'verwerfen' : 'warten';
	}

	/**
	 * Die Bestellungen, die auf die Entscheidung über das Vorherige warten.
	 *
	 * @return array<int, int> Bestell-Ids.
	 */
	public static function wartende(): array {
		return self::mit_marke( '=', -1 );
	}

	/**
	 * Die Bestellungen, deren Rechnung freigegeben ist: Sie tragen eine Marke, aber nicht `warten`.
	 *
	 * @param int $limit Höchstens so viele, aufsteigend nach Kennung.
	 * @return array<int, int> Bestell-Ids.
	 */
	public static function freizugeben( int $limit = self::PORTION ): array {
		return self::mit_marke( '!=', $limit );
	}

	/**
	 * Bestellungen nach ihrer Marke - in beiden Speichern.
	 *
	 * BEFUND LGP-7020-008: Hier stand `meta_query`. Die ältere Speicherart wirft dieses Argument weg
	 * (`WC_Data_Store_WP::get_wp_query_args()` überspringt es, seit WooCommerce 9.2 mit einem Hinweis), und die Abfrage
	 * lieferte ALLE Bestellungen: Die Freigabe hätte für die ältesten bezahlten Bestellungen ohne Rechnung Rechnungen
	 * ausgestellt und sich danach jede Sekunde neu eingeplant. `meta_key`, `meta_value` und `meta_compare` verstehen
	 * beide - die ältere reicht sie an `WP_Query` weiter, HPOS macht daraus seine eigene Bedingung
	 * (`OrdersTableQuery`, „shortcut“). `e2e/plugin/assert-haltestelle.php` hält es in beiden Stellungen fest.
	 *
	 * @param string $vergleich `=` für `warten`, `!=` für jede andere Marke (eine Marke muss es geben).
	 * @param int    $limit     Höchstens so viele, aufsteigend nach Kennung; -1 für alle.
	 * @return array<int, int> Bestell-Ids.
	 */
	private static function mit_marke( string $vergleich, int $limit ): array {
		$ids   = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => 'any',
				'limit'        => $limit,
				'orderby'      => 'ID',
				'order'        => 'ASC',
				'return'       => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- nur Bestellungen mit Marke, und die gibt es nur nach einer Pause.
				'meta_key'     => self::META,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- wie oben.
				'meta_value'   => self::WARTEN,
				'meta_compare' => $vergleich,
			)
		);
		$liste = array();
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			if ( is_numeric( $id ) ) {
				$liste[] = (int) $id;
			}
		}
		return $liste;
	}

	/**
	 * Die Entscheidung über das Vorherige ausführen (E4).
	 *
	 * @param bool $nachholen Ob die Rechnungen jetzt entstehen sollen.
	 */
	public static function wartende_entscheiden( bool $nachholen ): void {
		foreach ( self::wartende() as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			if ( $nachholen ) {
				$order->update_meta_data( self::META, (string) time() );
				$order->save();
				continue;
			}
			$order->delete_meta_data( self::META );
			$order->save();
			$order->add_order_note( Typografie::text( self::notiz_verworfen() ) );
		}
		if ( $nachholen ) {
			update_option( self::OFFEN, '1', true );
			wp_schedule_single_event( time(), self::HOOK );
		}
	}

	/**
	 * Eine Portion freigeben - nur daheim.
	 */
	public static function run(): void {
		if ( Installation::angehalten() ) {
			return;
		}
		$vorher = Installation::vorher();
		$ids    = self::freizugeben();
		foreach ( $ids as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			$datum  = $order->get_date_paid() ?? $order->get_date_created();
			$urteil = self::urteil( null === $datum ? 0 : $datum->getTimestamp(), $vorher );
			if ( 'warten' === $urteil ) {
				$order->update_meta_data( self::META, self::WARTEN );
				$order->save();
				continue;
			}
			$order->delete_meta_data( self::META );
			$order->save();
			if ( 'verwerfen' === $urteil ) {
				$order->add_order_note( Typografie::text( self::notiz_verworfen() ) );
				continue;
			}
			if ( ! InvoicesRepo::has_invoice( $order->get_id() ) ) {
				Issuer::issue( $order );
			}
		}
		if ( count( $ids ) >= self::PORTION ) {
			// Mehr als eine Portion: gleich weiter, aber nicht in dieser Anfrage.
			wp_schedule_single_event( time() + 1, self::HOOK );
			return;
		}
		delete_option( self::OFFEN );
		Log::info( 'invoice_gehalten_frei', 'The invoices held during a pause were released.', array( 'count' => count( $ids ) ) );
	}
}
