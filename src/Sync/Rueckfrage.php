<?php
/**
 * Die Rückfrage in zwei Schritten (Paket 2, Schritt 5.8a; Bauplan „Weg zum Dienst“ E12; Feinentwurf 5.8 A5;
 * DECISIONS [769]).
 *
 * Route 5 sagt, DASS ein Monat abweicht, nicht WO. Bis zum 12.10.2026 übertrug das Plugin dann den ganzen Monat neu -
 * jeden Tag, für zehn fehlende Bestellungen alle 2 347 (LGP-5153-010) -, und die Richtung „der Dienst hat mehr als der
 * Shop“ heilte nie (LGP-5154-007).
 *
 * Jetzt schickt das Plugin für einen abweichenden Monat seinen Zeilenstrom (`Monatsstrom`) in Teilen an Route 5b; der
 * Dienst nennt die Kennungen, die es NACHSCHLAGEN soll. Gibt es eine im Shop - gleich in welchem Status, auch im
 * Papierkorb -, wird sie übertragen, und ihr Schnappschuss berichtigt Status, Monat, Betrag und Erstattungen (auch eine,
 * die die gebuchte Menge verlassen hat, LGP-0226-021). Gibt es sie nicht, meldet das Plugin sie an Route 5c - und erst
 * dieses Wort nimmt sie beim Dienst aus der gebuchten Menge. Eine Liste allein entfernt dort nie etwas.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

use Saldofest\Log;

/**
 * Die Rückfrage.
 */
final class Rueckfrage {

	/** Die höchste je übertragene Bestellkennung (`hoechste_gesendet()`). */
	public const OPTION_HOECHSTE = 'saldofest_hoechste_gesendet';

	/** So viele Bestellungen trägt ein Teil (Dienst: `KENNUNGEN_JE_TEIL`). */
	public const TEIL = 5000;

	/** So viele Kennungen meldet ein Aufruf der Route 5c. */
	public const FEHLT_JE_AUFRUF = 1000;

	/**
	 * Einen abweichenden Monat zurückfragen, nachschlagen und nachreichen.
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 * @return array{nachgereicht: int, fehlt: int, neuer: int}|null Null, wenn der Dienst nicht antwortete.
	 */
	public static function monat( string $period ): ?array {
		$pruefen = array();
		$neuer   = 0;
		$von     = 0;
		$nach    = 0;
		$teil    = array();
		$erster  = true;
		$ende    = false;
		while ( ! $ende ) {
			$seite = Monatsstrom::bestellungen( $period, $nach );
			$ende  = count( $seite ) < Monatsstrom::SEITE;
			foreach ( $seite as $zeile ) {
				$teil[] = array(
					'id'        => $zeile[0],
					'geaendert' => $zeile[1],
					'cent'      => $zeile[2],
					// Schritt 5.8b-2 ([771]): die Schlüsselmarke - null ohne `order_key` oder Schlüssel.
					'marke'     => $zeile[3] ?? null,
				);
				$nach   = $zeile[0];
			}
			if ( ! $ende && count( $teil ) < self::TEIL ) {
				continue;
			}
			$rumpf   = self::rumpf( $period, $von, $ende ? null : $nach, $teil, $erster ? Monatsstrom::erstattungen( $period ) : null );
			$antwort = Client::send( 'POST', '/v1/orders/kennungen', $rumpf );
			$urteil  = Leitung::antwort( $antwort, 'pruefsummen' );
			if ( Leitung::ART_OK !== $urteil['art'] || ! is_array( $antwort['body'] ) ) {
				return null;
			}
			foreach ( (array) ( $antwort['body']['pruefen'] ?? array() ) as $id ) {
				if ( is_int( $id ) && $id > 0 ) {
					$pruefen[ $id ] = $id;
				}
			}
			$neuer += max( 0, (int) ( $antwort['body']['neuer'] ?? 0 ) );
			$von    = $nach;
			$teil   = array();
			$erster = false;
		}

		$nachgeschlagen = self::nachschlagen( array_values( $pruefen ) );
		$nachgereicht   = array() === $nachgeschlagen['da'] ? 0 : PushQueue::enqueue_many( $nachgeschlagen['da'], $period );
		$hoechste       = self::hoechste_kennung();
		foreach ( array_chunk( $nachgeschlagen['weg'], self::FEHLT_JE_AUFRUF ) as $stueck ) {
			$antwort = Client::send( 'POST', '/v1/orders/fehlt', self::fehlt_rumpf( $stueck, $hoechste ) );
			if ( Leitung::ART_OK !== Leitung::antwort( $antwort, 'pruefsummen' )['art'] ) {
				return null;
			}
		}
		if ( $neuer > 0 ) {
			// Der Index hält eine neuere Fassung als der Shop: Eine Kopie hat gesendet, oder eine Sicherung wurde
			// zurückgespielt. Nachreichen hülfe nicht - das benennt Schritt 5.8b. Bis dahin steht es im Protokoll.
			Log::warn(
				'sync_delta',
				'The service holds newer versions of some orders than this shop.',
				array(
					'period' => $period,
					'count'  => $neuer,
				)
			);
		}
		return array(
			'nachgereicht' => $nachgereicht,
			'fehlt'        => count( $nachgeschlagen['weg'] ),
			'neuer'        => $neuer,
		);
	}

	/**
	 * Der Rumpf eines Teils der Route 5b - rein, damit der Vertrag ihn ohne WordPress prüfen kann
	 * (`fixtures/sync/kennungen-wire-cases.json`).
	 *
	 * @param string                                                                        $period       JJJJ-MM.
	 * @param int                                                                           $von          Die letzte Kennung des vorigen Teils (0 am Anfang).
	 * @param int|null                                                                      $bis          Die letzte Kennung dieses Teils, null am Ende.
	 * @param array<int, array{id: int, geaendert: string, cent: int, marke?: string|null}> $bestellungen Die Bestellungen des Teils.
	 * @param array<int, array{0: int, 1: int}>|null                                        $erstattungen Im ersten Teil: Erstattung und Bestellung.
	 * @return array<string, mixed>
	 */
	public static function rumpf( string $period, int $von, ?int $bis, array $bestellungen, ?array $erstattungen ): array {
		$rumpf = array(
			'monat'        => $period,
			'von'          => $von,
			'bis'          => $bis,
			'bestellungen' => array_values( $bestellungen ),
		);
		if ( null !== $erstattungen ) {
			$rumpf['erstattungen'] = array_map(
				static fn( array $e ): array => array(
					'id'     => (int) $e[0],
					'eltern' => (int) $e[1],
				),
				array_values( $erstattungen )
			);
		}
		return $rumpf;
	}

	/**
	 * Der Rumpf der Meldung „fehlt“ (Route 5c) - gehalten gegen `fixtures/sync/fehlt-wire-cases.json`.
	 *
	 * @param array<int, int> $ids      Kennungen, die es im Shop nicht gibt.
	 * @param int             $hoechste Die höchste Bestellkennung des Shops.
	 * @return array{ids: array<int, int>, hoechste: int}
	 */
	public static function fehlt_rumpf( array $ids, int $hoechste ): array {
		return array(
			'ids'      => array_values( array_map( 'intval', $ids ) ),
			'hoechste' => $hoechste,
		);
	}

	/**
	 * Die höchste Kennung einer Bestellung, die es in diesem Shop gibt - gleich in welchem Status (Gegenlesung 5.8b §4 a).
	 *
	 * Sie reist mit jeder Meldung „fehlt“: Eine Kopie unter derselben Adresse kennt die echten Bestellungen nicht, die
	 * nach ihrem Klon kamen - über ihrer höchsten Kennung entfernt der Dienst auf ihr Wort nichts. Unter der älteren
	 * Speicherart teilen sich Bestellungen die Kennungen mit anderen Beiträgen; gezählt werden nur Bestellungen.
	 */
	public static function hoechste_kennung(): int {
		global $wpdb;
		if ( Monatsstrom::hpos() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eine Zahl aus dem Speicher, kein Zwischenspeicher.
			$vorhanden = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(id), 0) FROM %i WHERE type = 'shop_order'", $wpdb->prefix . 'wc_orders' ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
			$vorhanden = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(MAX(ID), 0) FROM %i WHERE post_type = 'shop_order'", $wpdb->posts ) );
		}
		return max( $vorhanden, self::hoechste_gesendet() );
	}

	/**
	 * Die höchste Kennung, die dieses Plugin je übertragen hat - die Hochwassermarke über dem, was es noch gibt.
	 *
	 * Naht-Geschichte 15 (13.10.2026): Die neueste Bestellung, an WooCommerce vorbei gelöscht, liegt über dem Maximum
	 * dessen, was es noch gibt, und die Meldung „fehlt“ hielt sie für immer zurück. Die Marke liegt in der Datenbank des
	 * Shops: Eine Kopie und eine zurückgespielte Sicherung tragen den Stand ihrer Zeit, und was danach kam, bleibt
	 * geschützt. Zwei gleichzeitige Läufe können sie höchstens zu niedrig schreiben - dann hält sie mehr zurück, nie
	 * weniger.
	 */
	public static function hoechste_gesendet(): int {
		return max( 0, (int) get_option( self::OPTION_HOECHSTE, 0 ) );
	}

	/**
	 * Die Marke heben, wenn Bestellungen übertragen werden - nie senken.
	 *
	 * @param array<int, mixed> $ids Kennungen der gesendeten Bestellungen.
	 */
	public static function merke_gesendet( array $ids ): void {
		$hoechste = array() === $ids ? 0 : max( array_map( 'intval', $ids ) );
		if ( $hoechste > self::hoechste_gesendet() ) {
			update_option( self::OPTION_HOECHSTE, $hoechste, false );
		}
	}

	/**
	 * Welche Kennungen es im Shop als Bestellung gibt - gleich in welchem Status, auch im Papierkorb - und welche nicht.
	 *
	 * @param array<int, int> $ids Kennungen.
	 * @return array{da: array<int, int>, weg: array<int, int>}
	 */
	public static function nachschlagen( array $ids ): array {
		$da = array();
		foreach ( array_chunk( $ids, 200 ) as $stueck ) {
			/**
			 * Mit `return => ids` Kennungen, keine Objekte - die Stub-Angabe von WooCommerce kennt den Schalter nicht.
			 *
			 * @var mixed $gefunden
			 */
			$gefunden = wc_get_orders(
				array(
					'type'     => 'shop_order',
					'status'   => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ),
					'post__in' => $stueck,
					'limit'    => count( $stueck ),
					'return'   => 'ids',
				)
			);
			// `return => ids` liefert Kennungen - wie in `OrderPush::refund_parent_ids_of_period()`.
			foreach ( is_array( $gefunden ) ? $gefunden : array() as $roh ) {
				$id = is_scalar( $roh ) ? (int) $roh : 0;
				if ( $id > 0 ) {
					$da[ $id ] = $id;
				}
			}
		}
		$weg = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $da[ (int) $id ] ) ) {
				$weg[] = (int) $id;
			}
		}
		sort( $weg );
		return array(
			'da'  => array_values( $da ),
			'weg' => $weg,
		);
	}
}
