<?php
/**
 * Was in einer Pause des Plugins ohne Rechnung blieb (Paket 4, LGP-0422-002).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Das Rechnungsmodul stellt aus, wenn WooCommerce den Status einer Bestellung setzt - waehrend Saldofest laeuft. War das
 * Plugin deaktiviert (Fehlersuche „alle Plugins aus“, ein Konflikt, ein gescheitertes Update), entstand fuer jede in
 * dieser Zeit bezahlte Bestellung keine Rechnung, und beim Reaktivieren suchte nichts danach. Der Haendler merkte es,
 * wenn ein Geschaeftskunde nachfragte, oder am Monatsende an G8.
 *
 * Jetzt merkt sich das Deaktivieren den Zeitpunkt (nur bei eingeschalteter Rechnungsstellung), das Aktivieren macht
 * daraus eine Pause von - bis, und der Reiter E-Rechnung nennt die Bestellungen, die darin bezahlt wurden und keine
 * Rechnung haben - mit dem Weg ueber die Sammelaktion der Bestellliste. Der Hinweis geht, wenn keine mehr fehlt oder der
 * Haendler ihn schliesst.
 */
final class Pause {

	/** Option: Seit wann das Plugin deaktiviert ist (Unix-Sekunden). */
	public const SEIT = 'saldofest_pause_seit';

	/** Option: Die letzte Pause, `array{von: int, bis: int}`. */
	public const PAUSE = 'saldofest_pause';

	/** Wie lange nach ihrem Ende eine Pause noch nachgesehen wird: die sechs Monate des § 14 Abs. 2 UStG. */
	public const NACHSEHEN_S = 183 * DAY_IN_SECONDS;

	/** Wie viele Bestellungen der Hinweis hoechstens nachsieht. */
	public const HOECHSTENS = 500;

	/**
	 * Das Plugin wird deaktiviert - bei eingeschalteter Rechnungsstellung den Zeitpunkt merken.
	 *
	 * @param int $jetzt Unix-Sekunden.
	 */
	public static function beginnen( int $jetzt ): void {
		if ( InvoiceSettings::active() ) {
			update_option( self::SEIT, $jetzt, false );
		}
	}

	/**
	 * Das Plugin wird aktiviert - aus dem gemerkten Zeitpunkt wird eine Pause.
	 *
	 * @param int $jetzt Unix-Sekunden.
	 */
	public static function beenden( int $jetzt ): void {
		$seit = (int) get_option( self::SEIT, 0 );
		delete_option( self::SEIT );
		if ( $seit > 0 && $seit < $jetzt ) {
			update_option(
				self::PAUSE,
				array(
					'von' => $seit,
					'bis' => $jetzt,
				),
				false
			);
		}
	}

	/**
	 * Die gemerkte Pause, oder null - auch, wenn sie laenger als sechs Monate vorbei ist: Fuer eine Rechnung an einen
	 * Unternehmer ist die Frist dann um (§ 14 Abs. 2 Satz 1 Nr. 2 UStG), und der Hinweis bliebe sonst fuer immer stehen.
	 * Weggeraeumt wird beim Lesen nichts - eine Seite, die nur gezeigt wird, schreibt nicht (`PackageContractTest`).
	 *
	 * @param int $jetzt Unix-Sekunden.
	 * @return array{von: int, bis: int}|null
	 */
	public static function letzte( int $jetzt ): ?array {
		$pause = get_option( self::PAUSE, null );
		if ( ! is_array( $pause ) || (int) ( $pause['von'] ?? 0 ) <= 0 || (int) ( $pause['bis'] ?? 0 ) <= 0 ) {
			return null;
		}
		if ( (int) $pause['bis'] < $jetzt - self::NACHSEHEN_S ) {
			return null;
		}
		return array(
			'von' => (int) $pause['von'],
			'bis' => (int) $pause['bis'],
		);
	}

	/**
	 * Den Hinweis schliessen.
	 */
	public static function vergessen(): void {
		delete_option( self::PAUSE );
	}

	/**
	 * Die Bestellnummern, die in der Pause bezahlt wurden und keine Rechnung haben.
	 *
	 * @param array{von: int, bis: int} $pause Die Pause.
	 * @return string[]
	 */
	public static function ohne_rechnung( array $pause ): array {
		$bestellungen = wc_get_orders(
			array(
				'status'    => \Saldofest\Export\OrderSnapshots::gebuchte_status(),
				'date_paid' => $pause['von'] . '...' . $pause['bis'],
				'limit'     => self::HOECHSTENS,
				// Eine totale Ordnung (Befund vom 03.09.2026, `SnapshotPagingTest`).
				'orderby'   => array(
					'date' => 'ASC',
					'ID'   => 'ASC',
				),
			)
		);
		$nummern      = array();
		foreach ( is_array( $bestellungen ) ? $bestellungen : array() as $bestellung ) {
			if ( $bestellung instanceof \WC_Order ) {
				$nummern[ (int) $bestellung->get_id() ] = (string) $bestellung->get_order_number();
			}
		}
		$ids = array_keys( $nummern );
		return self::luecke( $ids, InvoicesRepo::mit_beleg( $ids ), static fn( int $id ): string => $nummern[ $id ] ?? (string) $id );
	}

	/**
	 * Rein: welche der bezahlten Bestellungen keinen Beleg haben, als Bestellnummern.
	 *
	 * @param int[]                 $bezahlt  Kennungen der in der Pause bezahlten Bestellungen.
	 * @param int[]                 $mit_beleg Kennungen der Bestellungen, zu denen es einen Beleg gibt.
	 * @param callable(int): string $nummer   Kennung => Bestellnummer.
	 * @return string[]
	 */
	public static function luecke( array $bezahlt, array $mit_beleg, callable $nummer ): array {
		$haben = array_flip( array_map( 'intval', $mit_beleg ) );
		$ohne  = array();
		foreach ( $bezahlt as $id ) {
			if ( ! isset( $haben[ (int) $id ] ) ) {
				$ohne[] = $nummer( (int) $id );
			}
		}
		return $ohne;
	}

	/**
	 * Der Satz im Reiter.
	 *
	 * @param array{von: int, bis: int} $pause   Die Pause.
	 * @param string[]                  $nummern Bestellnummern ohne Rechnung.
	 */
	public static function satz( array $pause, array $nummern ): string {
		$gezeigt = array_slice( $nummern, 0, 10 );
		$rest    = count( $nummern ) - count( $gezeigt );
		$liste   = implode( ', ', $gezeigt ) . ( $rest > 0 ? ' ' . sprintf(
			/* translators: %s: how many more orders there are */
			_n( 'und %s weitere', 'und %s weitere', $rest, 'saldofest' ),
			\Saldofest\Format::count( $rest )
		) : '' );
		return sprintf(
			/* translators: 1: start of the pause, 2: end of the pause, 3: number of orders, 4: order numbers */
			_n(
				'Saldofest war vom %1$s bis %2$s deaktiviert. In dieser Zeit wurde %3$s Bestellung bezahlt, zu der keine Rechnung entstanden ist: %4$s. Wählen Sie sie in der Bestellliste von WooCommerce aus und nehmen Sie die Aktion „Rechnungen ausstellen (Saldofest)“.',
				'Saldofest war vom %1$s bis %2$s deaktiviert. In dieser Zeit wurden %3$s Bestellungen bezahlt, zu denen keine Rechnung entstanden ist: %4$s. Wählen Sie sie in der Bestellliste von WooCommerce aus und nehmen Sie die Aktion „Rechnungen ausstellen (Saldofest)“.',
				count( $nummern ),
				'saldofest'
			),
			\Saldofest\Format::zeitpunkt_de( $pause['von'] ),
			\Saldofest\Format::zeitpunkt_de( $pause['bis'] ),
			\Saldofest\Format::count( count( $nummern ) ),
			$liste
		);
	}
}
