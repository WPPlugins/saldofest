<?php
/**
 * Der Lauf: ein Monat in fortsetzbaren Schritten (Paket 2, DECISIONS [753], Entwurf Abschnitt 3).
 *
 * Jeder Schritt ist eine eigene Anfrage und rechnet eine Seite von hoechstens `groesse` Vorgaengen. Phasen: I und J
 * nehmen die Kennungen der Bestellungen und Erstattungen auf (dieselben Abfragen wie der heutige Export), O rechnet
 * Momentaufnahmen und Buchungszeilen der Bestellungen, R die Teile der Erstattungen samt ihrer Eltern, Z prueft den
 * Abdruck und fuehrt zusammen, F ist fertig, X gescheitert.
 *
 * Jeder Schritt rechnet erst und schreibt dann im Riegel: in einer Transaktion, die die Zeile des Laufs sperrt, alles
 * oder nichts, und nur, solange die Generation gilt, mit der er begann. Aendert sich der Monat - der Abdruck in Z, eine
 * Bestellung oder Erstattung, die seit der Inventur fehlt -, beginnt der Lauf mit erhoehter Generation neu; ein alter
 * Prozess schreibt dann nichts mehr. Beides hat die Machbarkeitsprobe zuerst rot gezeigt (Zeilen 2 und 3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\OrderSnapshots;
use Saldofest\Extf\BookingLine;
use Saldofest\Extf\LinePipeline;
use Saldofest\Extf\PipelineException;

/**
 * Ein Lauf, Schritt fuer Schritt.
 */
final class Lauf {

	/** Vorgaenge je Seite, wenn niemand etwas anderes sagt (gemessen: 36-38 MB je Schritt bei 128M). */
	public const GROESSE = 200;

	/** Nach so vielen Neustarts gibt ein Lauf auf - der Monat aendert sich schneller, als er gerechnet wird. */
	public const NEUSTARTS_MAX = 3;

	/** So viele Buchungszeilen schreibt eine Anweisung (`zeilen_ablegen()`). */
	private const ZEILEN_JE_ANWEISUNG = 100;

	/**
	 * Die Bauart der gespeicherten Teile (Paket 2, Schritt 5.5): 2 = jede Zeile mit Herkunft und Bild-Schluessel, der
	 * Stand mit Kopf und Umgebung. Sie steht im Abdruck - ein Lauf aelterer Bauart gilt nicht und wird neu gerechnet,
	 * auch ohne neue Plugin-Fassung (eine Werkstatt aktualisiert den Code unter derselben Nummer).
	 */
	public const BAUART = 2;

	/**
	 * Die Generation, mit der der laufende Schritt begann; geschrieben wird nur, solange sie gilt.
	 *
	 * @var int
	 */
	private static $generation = 0;

	/**
	 * Einen Lauf beginnen - mit dem Abdruck des Monats zur Stichzeit T0.
	 *
	 * @param string $period  JJJJ-MM.
	 * @param int    $groesse Vorgaenge je Seite.
	 * @return string Die Kennung des Laufs.
	 */
	public static function beginnen( string $period, int $groesse = self::GROESSE ): string {
		global $wpdb;
		$lauf_id          = wp_generate_uuid4();
		self::$generation = 0;
		// `neuester()` ordnet die Laeufe eines Monats nach `angelegt`, und eine Sekunde ist grob: Zwei Laeufe derselben
		// Sekunde - ein neuer gleich nach einer Aenderung - waren nicht zu unterscheiden, und `neuester()` nahm einen von
		// beiden. Ein neuer Lauf steht deshalb immer mindestens eine Sekunde hinter dem letzten seines Monats.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- der Zeiger muss frisch sein.
		$letzter  = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(angelegt) FROM %i WHERE period = %s', Tabellen::name( Tabellen::LAUF ), $period ) );
		$angelegt = max( time(), null === $letzter ? 0 : (int) strtotime( $letzter . ' UTC' ) + 1 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- eigene Tabelle, eine Zeile.
		$wpdb->insert(
			Tabellen::name( Tabellen::LAUF ),
			array(
				'lauf_id'    => $lauf_id,
				'period'     => $period,
				'groesse'    => max( 1, $groesse ),
				'phase'      => 'I',
				'seite'      => 0,
				'generation' => 0,
				'zustand'    => 'laeuft',
				't0'         => gmdate( 'Y-m-d H:i:s' ),
				'herzschlag' => gmdate( 'Y-m-d H:i:s' ),
				'stand'      => self::stand_packen( $period, 0 ),
				'angelegt'   => gmdate( 'Y-m-d H:i:s', $angelegt ),
			)
		);
		return $lauf_id;
	}

	/**
	 * Einen Arbeitsschritt tun - in der Sprache der Website, gleich wer ihn ausloest (Paket 2, Schritt 5.5, Bauplan E1).
	 *
	 * Die Pruefliste schreibt ihre Saetze beim Rechnen, und Status-Namen fremder Plugins kommen uebersetzt. In der
	 * Sprache des Aufrufers waere derselbe Monat aus der Seite eines Verwalters mit englischer Oberflaeche ein anderer
	 * Stand als aus WP-Cron.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array{phase: string, seite: int, fertig: bool, naechste: string, geschrieben?: bool, verdraengt?: bool, neustart?: array<string, mixed>, fehler?: array<string, mixed>, anzahl?: int}
	 *
	 * @throws \RuntimeException Wenn es den Lauf nicht gibt.
	 */
	public static function schritt( string $lauf_id ): array {
		return Monatsstand::in_der_sprache_der_website( static fn(): array => self::schritt_rechnen( $lauf_id ) );
	}

	/**
	 * Der Schritt selbst.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array{phase: string, seite: int, fertig: bool, naechste: string, geschrieben?: bool, verdraengt?: bool, neustart?: array<string, mixed>, fehler?: array<string, mixed>, anzahl?: int}
	 *
	 * @throws \RuntimeException Wenn es den Lauf nicht gibt.
	 */
	private static function schritt_rechnen( string $lauf_id ): array {
		$lauf             = self::lesen( $lauf_id );
		self::$generation = (int) $lauf['generation'];
		$period           = (string) $lauf['period'];
		$groesse          = (int) $lauf['groesse'];
		$phase            = (string) $lauf['phase'];
		$seite            = (int) $lauf['seite'];
		$info             = array(
			'phase' => $phase,
			'seite' => $seite,
		);

		switch ( $phase ) {
			case 'I':
			case 'J':
				$ids                 = self::kennungen( $period, 'I' === $phase ? 'shop_order' : 'shop_order_refund', $seite, $groesse );
				$info['anzahl']      = count( $ids['ids'] );
				$voll                = count( $ids['ids'] ) === $groesse;
				$info['geschrieben'] = self::im_riegel(
					$lauf_id,
					static function () use ( $lauf_id, $phase, $seite, $ids, $voll ): void {
						self::teil_ablegen( $lauf_id, $phase, $seite, $ids );
						self::weiter( $lauf_id, $phase, $seite, $voll ? $phase : ( 'I' === $phase ? 'J' : 'O' ), $voll ? $seite + 1 : 0 );
					}
				);
				break;

			case 'O':
				$info = array_merge( $info, self::bestellseite( $lauf_id, $period, $seite, $groesse ) );
				break;

			case 'R':
				$info = array_merge( $info, self::erstattungsseite( $lauf_id, $period, $seite ) );
				break;

			case 'Z':
				$stand         = self::stand_lesen( (string) $lauf['stand'] );
				$abdruck_jetzt = Abdruck::jetzt( $period );
				if ( $abdruck_jetzt !== $stand['abdruck'] ) {
					$info['neustart'] = self::neu_beginnen(
						$lauf_id,
						$period,
						array(
							'vorher' => $stand['abdruck'],
							'jetzt'  => $abdruck_jetzt,
						)
					);
					break;
				}
				$ergebnis = array();
				try {
					$info['geschrieben'] = self::im_riegel(
						$lauf_id,
						static function () use ( $lauf_id, $period, &$ergebnis ): void {
							$ergebnis = Zusammenfuehrung::ausfuehren( $lauf_id, $period );
							self::teil_ablegen( $lauf_id, 'E', 0, $ergebnis );
							self::weiter( $lauf_id, 'Z', 0, 'F', 0, 'fertig' );
						}
					);
				} catch ( \Saldofest\Extf\ExtfException $lesefehler ) {
					// LGP-0223-006: Die Zusammenfuehrung liest selbst noch Bestellungen - die in shop-eigenen Status (G15). Eine
					// unlesbare Summe dort haelt den Monat an wie jede andere, mit Satz und Link, statt den Reiter zu beenden.
					\Saldofest\Log::error( 'monatsstand_gescheitert', $lesefehler->getMessage(), array( 'period' => $period ) );
					$info = array_merge( $info, self::scheitern( $lauf_id, $lesefehler ) );
				}
				break;

			default:
				$info['fertig'] = true;
		}

		if ( function_exists( 'wp_cache_flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
		// Ein Schritt, dessen Generation nicht mehr galt, hat nichts geschrieben - das sagt er laut.
		if ( false === ( $info['geschrieben'] ?? null ) ) {
			$info['verdraengt'] = true;
		}
		$jetzt            = self::lesen( $lauf_id );
		$info['naechste'] = (string) $jetzt['phase'];
		$info['fertig']   = in_array( $info['naechste'], array( 'F', 'X' ), true );
		return $info;
	}

	/**
	 * So viele Schritte, wie das Schrittbudget dieser Anfrage erlaubt - mindestens einen (Bauplan 3.5).
	 *
	 * Geschaetzt wird der naechste Schritt mit dem laengsten dieser Anfrage: Die Phasen sind verschieden schwer, und ein
	 * leichter Schritt der Inventur sagt nichts ueber die erste Seite Bestellungen. Drei Dinge beenden die Reihe vorher:
	 * Der Lauf ist fertig; ein Schritt war verdraengt (dann rechnet ein anderer Prozess); oder als Naechstes kommt die
	 * Zusammenfuehrung - der schwerste Schritt beginnt immer in einer frischen Anfrage, mit dem ganzen Budget und ohne
	 * den Speicher, den die Seiten davor belegt haben.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array{getan: int, fertig: bool, letzter: array<string, mixed>}
	 */
	public static function weiterrechnen( string $lauf_id ): array {
		$anzahl    = 0;
		$laengster = 0.0;
		do {
			$start = microtime( true );
			$info  = self::schritt( $lauf_id );
			++$anzahl;
			$laengster = max( $laengster, microtime( true ) - $start );
		} while ( true !== $info['fertig'] && true !== ( $info['verdraengt'] ?? false ) && 'Z' !== $info['naechste'] && Schrittbudget::jetzt_noch_einer( $laengster ) );
		return array(
			'getan'   => $anzahl,
			'fertig'  => true === $info['fertig'],
			'letzter' => $info,
		);
	}

	/**
	 * Phase O: eine Seite Bestellungen - Momentaufnahmen, Buchungszeilen, undatierte Vorgaenge, die Summe fuer die
	 * Erloes-Invariante und die erste Zeilenstoerung mit ihrer Stelle.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param string $period  JJJJ-MM.
	 * @param int    $seite   Seite.
	 * @param int    $groesse Vorgaenge je Seite.
	 * @return array<string, mixed>
	 */
	private static function bestellseite( string $lauf_id, string $period, int $seite, int $groesse ): array {
		$ids = self::teil( $lauf_id, 'I', $seite );
		if ( null === $ids ) {
			return array(
				'geschrieben' => self::im_riegel( $lauf_id, static fn() => self::weiter( $lauf_id, 'O', $seite, 'R', 0 ) ),
				'uebergang'   => 'R',
			);
		}
		$settings  = \Saldofest\Settings::all();
		$pipeline  = new LinePipeline();
		$refs      = array();
		$snapshots = array();
		$objekte   = array();
		$zahlungen = array();
		$eintraege = array();
		$summe     = 0;
		$stoerung  = null;
		$geladen   = OrderSnapshots::load_existing( 'shop_order', (array) $ids['ids'] );
		foreach ( (array) $ids['ids'] as $i => $id ) {
			$order = $geladen[ (int) $id ] ?? null;
			if ( ! $order instanceof \WC_Order ) {
				// Seit der Inventur geloescht - eine Aenderung im Lauf wie jede andere (Probe Zeile 3).
				return array( 'neustart' => self::neu_beginnen( $lauf_id, $period, array( 'fehlt' => "Bestellung {$id}" ) ) );
			}
			$liste3_ab = isset( $ids['liste3_ab'] ) ? (int) $ids['liste3_ab'] : null;
			if ( ! OrderSnapshots::zaehlt( $order, (int) $i, (int) ( $ids['liste2_ab'] ?? count( (array) $ids['ids'] ) ), $liste3_ab ) ) {
				continue; // Gehoert nicht in diesen Monat: bezahlt in einem anderen ([800]) oder nie gebucht ([802]).
			}
			// Liste 3 ([802]): storniert, aber gebucht geblieben - die Pipeline bucht sie trotz des Status.
			$liste3 = null !== $liste3_ab && $i >= $liste3_ab;
			try {
				$snapshot = OrderSnapshots::als_gebucht( OrderSnapshots::order_snapshot_checked( $order ), $liste3 );
			} catch ( \Saldofest\Extf\ExtfException $lesefehler ) {
				// Wie heute: Eine Bestellung, deren Betrag sich nicht lesen laesst, haelt den ganzen Monat an.
				\Saldofest\Log::error(
					'monatsstand_gescheitert',
					$lesefehler->getMessage(),
					array(
						'period'       => $period,
						'woo_order_id' => (int) $id,
					)
				);
				return self::scheitern( $lauf_id, $lesefehler );
			}
			$snapshots[] = $snapshot;
			$objekte[]   = $order;
			// Schritt 6.1 ([773]): jede Bestellung des Monats als Zahlung - auch eine in fremder Waehrung.
			// Jede Bestellung hier bucht in diesem Monat (`zaehlt()`), auch eine im eigenen
			// Status mit Zahlung und eine stornierte, die gebucht blieb - der Dienst liest es aus `bucht`.
			// Fremdwaehrung und Datenfehler buchen nie (unten).
			$zahlungen[] = Draht::zahlung_daten( $snapshot, \Saldofest\Sync\Schluesselmarke::fuer_bestellung( $order ), true, \Saldofest\Checks\Datenfehler::bucht( $snapshot ) );
			$position    = $seite * $groesse + $i;
			if ( ! \Saldofest\Checks\Datenfehler::bucht( $snapshot ) ) {
				// Keine Zeilen: Fremdwaehrung bucht nie, auch nach einer Freigabe nicht ([773] F1) - sie steht als
				// `fremdwaehrung` im Stand, und R6 haelt den Monat an, bis der Haendler ihn bewusst ohne sie freigibt.
				// Paket 3 ([812]): ebenso eine Bestellung mit Datenfehler im Shop - sie steht als `datenfehler` im Stand,
				// und ihre Regel (`Checks\Datenfehler::REGELN`) haelt den Monat an. Bis dahin rechnete der Lauf ihre
				// Zeilen: Die von R16 warf die Pipeline ab, die von R14 brach die Erloes-Invariante. Seit [830]
				// (LGP-7030-015) auch R29 - die Steuer eines anderen Staats auf einer Lieferung, die dort nicht ankommt;
				// bis dahin warf die Kontenwahl sie ab (`steuerland_abweichend`), und R1 hielt den Monat ohne Ausweg an.
				continue;
			}
			try {
				// Belegbilder (Bauplan 3.7): statt der GUID ein Platzhalter - die GUID zieht erst der Lauf, der schreibt.
				$fuer_zeilen = $snapshot;
				$bild        = '' !== (string) ( $snapshot['invoice_number'] ?? '' ) ? (string) $snapshot['invoice_number'] : null;
				if ( null !== $bild ) {
					$fuer_zeilen['beleglink_guid'] = Bildzeilen::platzhalter( (int) $snapshot['woo_order_id'] );
				}
				// Schritt 5.5: Jede Zeile traegt, woher sie kommt und unter welchem Schluessel der Dienst das Bild ihrer
				// Rechnung haelt - beides reist im Monatsstand neben den Buchungswerten (Bauplan E1).
				$herkunft = Draht::herkunft( 'bestellung', (int) $snapshot['woo_order_id'], (int) $snapshot['woo_order_id'], (string) $snapshot['order_number'] );
				foreach ( $pipeline->order_entries( $settings, $fuer_zeilen, $position, $refs ) as $eintrag ) {
					$eintraege[] = $eintrag + array(
						'herkunft' => $herkunft,
						'bild'     => $bild,
					);
				}
			} catch ( PipelineException $e ) {
				// Die Pruefliste braucht den ganzen Monat; die Stoerung zaehlt erst, wenn nichts den Monat anhaelt.
				$stoerung = $stoerung ?? self::stoerung( $e, $position );
				continue;
			}
			$summe += LinePipeline::booked_total( $snapshot );
		}
		$teil = array(
			'snapshots' => $snapshots,
			'zahlung'   => $zahlungen,
			'refs'      => $refs,
			'undated'   => OrderSnapshots::undated_of( $objekte ),
			'summe'     => $summe,
			'stoerung'  => $stoerung,
		);
		unset( $objekte );
		return array(
			'anzahl'      => count( $snapshots ),
			'geschrieben' => self::im_riegel(
				$lauf_id,
				static function () use ( $lauf_id, $seite, $eintraege, $teil ): void {
					self::zeilen_ablegen( $lauf_id, $eintraege );
					self::teil_ablegen( $lauf_id, 'O', $seite, $teil );
					self::weiter( $lauf_id, 'O', $seite, 'O', $seite + 1 );
				}
			),
		);
	}

	/**
	 * Phase R: eine Seite Erstattungen - die sieben Listen von `refund_parts()` und je gebuchter Erstattung ihr
	 * Elternteil: aus diesem Monat oder als Elternteil eines frueheren (dann auch fuer die Pruefliste, wie
	 * `context_orders_for_refunds()` es heute tut). Die Erstattungszeilen entstehen erst in der Zusammenfuehrung, weil
	 * ihr Platz von der Sortierung ALLER Erstattungen abhaengt.
	 *
	 * Seit Schritt 6.1 ([773]) dazu je Erstattung ihr Vorgang (`vorgaenge`) und je Elternteil, das nicht schon als
	 * Bestellung des Monats in Phase O steht, seine Zahlung (`zahlung`) - auch das einer nicht gebuchten Bestellung:
	 * Der Dienst bindet die Rueckzahlung beim Anbieter daran.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param string $period  JJJJ-MM.
	 * @param int    $seite   Seite.
	 * @return array<string, mixed>
	 */
	private static function erstattungsseite( string $lauf_id, string $period, int $seite ): array {
		$ids = self::teil( $lauf_id, 'J', $seite );
		if ( null === $ids ) {
			return array(
				'geschrieben' => self::im_riegel( $lauf_id, static fn() => self::weiter( $lauf_id, 'R', $seite, 'Z', 0 ) ),
				'uebergang'   => 'Z',
			);
		}
		$grenzen = OrderSnapshots::month_bounds_utc( $period );
		$teil    = array(
			'refunds'         => array(),
			'unassignable'    => array(),
			'unbooked_parent' => array(),
			'deltas'          => array(),
			'orphaned'        => array(),
			'fremdwaehrung'   => array(),
			'datenfehler'     => array(),
			'eltern'          => array(),
			'kontext'         => array(),
			'vorgaenge'       => array(),
			'zahlung'         => array(),
		);
		// Die Momentaufnahmen der Elternteile, je eine: `refund_parts()` fragt sie nach einem Datenfehler ([812]), und
		// unten werden sie das Elternteil der Erstattungszeilen.
		$aufnahmen = array();
		$geladen   = OrderSnapshots::load_existing( 'shop_order_refund', (array) $ids['ids'] );
		// Die Eltern der Seite in einem Zug: `refund_parts()` und die Momentaufnahme unten lesen sie aus dem Vorrat.
		$eltern_geladen = OrderSnapshots::load_existing(
			'shop_order',
			array_values( array_unique( array_filter( array_map( static fn( \WC_Abstract_Order $r ): int => (int) $r->get_parent_id(), $geladen ) ) ) )
		);
		foreach ( (array) $ids['ids'] as $id ) {
			$refund = $geladen[ (int) $id ] ?? null;
			if ( ! $refund instanceof \WC_Order_Refund ) {
				return array( 'neustart' => self::neu_beginnen( $lauf_id, $period, array( 'fehlt' => "Erstattung {$id}" ) ) );
			}
			$eltern_von = (int) $refund->get_parent_id();
			$elternteil = $eltern_von > 0 ? ( $eltern_geladen[ $eltern_von ] ?? wc_get_order( $eltern_von ) ) : null;
			$elternteil = $elternteil instanceof \WC_Order ? $elternteil : null;
			try {
				$teile               = OrderSnapshots::refund_parts( $refund, $aufnahmen );
				$teil['vorgaenge'][] = OrderSnapshots::erstattung_vorgang( $refund, $elternteil );
			} catch ( \Saldofest\Extf\ExtfException $lesefehler ) {
				\Saldofest\Log::error(
					'monatsstand_gescheitert',
					$lesefehler->getMessage(),
					array(
						'period'        => $period,
						'woo_refund_id' => (int) $id,
					)
				);
				return self::scheitern( $lauf_id, $lesefehler );
			}
			foreach ( $teile as $liste => $eintraege ) {
				array_push( $teil[ $liste ], ...$eintraege );
			}
			foreach ( $teile['refunds'] as $eintrag ) {
				$eltern_id = (int) $eintrag['parent_order_id'];
				if ( 0 === $eltern_id || isset( $teil['eltern'][ $eltern_id ] ) ) {
					continue;
				}
				$eltern = $eltern_geladen[ $eltern_id ] ?? wc_get_order( $eltern_id );
				if ( ! $eltern instanceof \WC_Order ) {
					continue; // `refund_parts()` hat es eben geladen; fehlt es jetzt, sieht der Abdruck die Aenderung.
				}
				// Seit [800] nach dem Buchungstag, wie Phase O liest.
				$gebucht  = \Saldofest\Extf\Buchungstag::von( $eltern );
				$im_monat = null !== $gebucht
					&& $gebucht->getTimestamp() >= $grenzen['start']->getTimestamp()
					&& $gebucht->getTimestamp() < $grenzen['end']->getTimestamp()
					&& OrderSnapshots::bucht_status( $eltern );
				// LGP-0223-006: Auch ein Elternteil aus einem frueheren Monat kann einen Betrag tragen, der sich nicht lesen
				// laesst. Ohne Fang beendete er den Reiter mit einem schweren Fehler (A1-08); mit ihm haelt er den Monat an,
				// mit Satz und Link, wie jede andere unlesbare Bestellung.
				try {
					$momentaufnahme = $aufnahmen[ $eltern_id ] ?? OrderSnapshots::order_snapshot_checked( $eltern );
				} catch ( \Saldofest\Extf\ExtfException $lesefehler ) {
					\Saldofest\Log::error(
						'monatsstand_gescheitert',
						$lesefehler->getMessage(),
						array(
							'period'       => $period,
							'woo_order_id' => $eltern_id,
						)
					);
					return self::scheitern( $lauf_id, $lesefehler );
				}
				$teil['eltern'][ $eltern_id ] = array(
					'im_monat' => $im_monat,
					'auftrag'  => $momentaufnahme,
				);
				if ( ! $im_monat ) {
					$teil['kontext'][] = $momentaufnahme;
				}
			}
			if ( null !== $elternteil && ! isset( $teil['zahlung'][ $eltern_von ] ) ) {
				$zahlung = self::zahlung_eines_elternteils( $elternteil, $teil['eltern'][ $eltern_von ]['auftrag'] ?? null, $grenzen, $period );
				if ( null !== $zahlung ) {
					$teil['zahlung'][ $eltern_von ] = $zahlung;
				}
			}
		}
		$teil['zahlung'] = array_values( $teil['zahlung'] );
		return array(
			'anzahl'      => count( (array) $ids['ids'] ),
			'geschrieben' => self::im_riegel(
				$lauf_id,
				static function () use ( $lauf_id, $seite, $teil ): void {
					self::teil_ablegen( $lauf_id, 'R', $seite, $teil );
					self::weiter( $lauf_id, 'R', $seite, 'R', $seite + 1 );
				}
			),
		);
	}

	/**
	 * Die Zahlung des Elternteils einer Erstattung (Schritt 6.1, [773]) - oder null, wenn es schon als Bestellung des
	 * Monats in Phase O steht oder sich nicht lesen laesst.
	 *
	 * Ein Elternteil, das gebucht wird, liest Phase R ohnehin (`order_snapshot_checked()`, ein unlesbarer Betrag haelt
	 * dort den Monat an); ein nicht gebuchtes las bis hierher niemand. Laesst sich dessen Betrag nicht lesen, haelt das
	 * den Monat nicht an - die Zahlung fehlt dann im Stand, und das Ereignisprotokoll sagt es.
	 *
	 * @param \WC_Order                                                 $eltern         Das Elternteil.
	 * @param array<string, mixed>|null                                 $momentaufnahme Seine Momentaufnahme, wenn Phase R sie schon hat.
	 * @param array{start: \DateTimeImmutable, end: \DateTimeImmutable} $grenzen Der Monat in UTC.
	 * @param string                                                    $period         JJJJ-MM.
	 * @return array<string, mixed>|null
	 */
	private static function zahlung_eines_elternteils( \WC_Order $eltern, ?array $momentaufnahme, array $grenzen, string $period ): ?array {
		$gebucht  = \Saldofest\Extf\Buchungstag::von( $eltern ); // Seit [800] nach dem Buchungstag, wie Phase O liest.
		$im_monat = null !== $gebucht
			&& $gebucht->getTimestamp() >= $grenzen['start']->getTimestamp()
			&& $gebucht->getTimestamp() < $grenzen['end']->getTimestamp();
		if ( $im_monat && OrderSnapshots::bucht_status( $eltern ) ) {
			return null; // Steht als Bestellung des Monats in Phase O.
		}
		if ( null === $momentaufnahme ) {
			try {
				$momentaufnahme = OrderSnapshots::order_snapshot_checked( $eltern );
			} catch ( \Saldofest\Extf\ExtfException $lesefehler ) {
				\Saldofest\Log::warn(
					'monatsstand_zahlung_fehlt',
					$lesefehler->getMessage(),
					array(
						'period'       => $period,
						'woo_order_id' => (int) $eltern->get_id(),
					)
				);
				return null;
			}
		}
		return Draht::zahlung_daten( $momentaufnahme, \Saldofest\Sync\Schluesselmarke::fuer_bestellung( $eltern ), $im_monat );
	}

	/**
	 * Die Abfrage, mit der `OrderSnapshots::refunds()` liest - nur als Kennungen. Dieselbe Abfrage, derselbe Versatz,
	 * dieselbe Reihenfolge: Die Probe hat in beiden Speichern gezeigt, dass daraus derselbe Monat wird. Bestellungen
	 * liest seit [800] `OrderSnapshots::buchbare_seite()`, wie `orders()` - nach dem Buchungstag.
	 *
	 * @param string $period  JJJJ-MM.
	 * @param string $typ     `shop_order` oder `shop_order_refund`.
	 * @param int    $seite   Seite, ab 0.
	 * @param int    $groesse Vorgaenge je Seite.
	 * @return array{ids: array<int, int>, liste2_ab?: int, liste3_ab?: int}
	 */
	private static function kennungen( string $period, string $typ, int $seite, int $groesse ): array {
		if ( 'shop_order' === $typ ) {
			return OrderSnapshots::buchbare_seite( $period, $seite * $groesse, $groesse );
		}
		// [808]: Erstattungen ohne eigenes Datum im Monat ihrer Bestellung - wie `OrderSnapshots::refunds()`.
		return OrderSnapshots::erstattungs_seite( $period, $seite * $groesse, $groesse );
	}

	/**
	 * Die erste Zeilenstoerung einer Seite, mit ihrer Stelle - gemeldet wird spaeter die frueheste, wie heute
	 * `build_lines()` die erste wirft (Bestellungen in Lesereihenfolge, dann Erstattungen in Buchungsreihenfolge).
	 *
	 * @param PipelineException $e        Die Stoerung.
	 * @param int               $position Stelle in der Lesereihenfolge.
	 * @return array{position: int, message: string, code: string|null, context: array<string, mixed>}
	 */
	public static function stoerung( PipelineException $e, int $position ): array {
		return array(
			'position' => $position,
			'message'  => $e->getMessage(),
			'code'     => $e->sf_code,
			'context'  => $e->sf_context,
		);
	}

	/**
	 * Den Lauf beenden, weil ein Vorgang sich nicht lesen laesst - mit genau dieser Ausnahme im Ergebnis.
	 *
	 * @param string                        $lauf_id Der Lauf.
	 * @param \Saldofest\Extf\ExtfException $fehler  Was der heutige Export geworfen haette.
	 * @return array<string, mixed>
	 */
	private static function scheitern( string $lauf_id, \Saldofest\Extf\ExtfException $fehler ): array {
		$ergebnis = array(
			'gescheitert' => array(
				'klasse'  => get_class( $fehler ),
				'message' => $fehler->getMessage(),
				'code'    => $fehler->sf_code,
				'context' => $fehler->sf_context,
			),
		);
		$lauf     = self::lesen( $lauf_id );
		return array(
			'fehler'      => $ergebnis['gescheitert'],
			'geschrieben' => self::im_riegel(
				$lauf_id,
				static function () use ( $lauf_id, $lauf, $ergebnis ): void {
					self::teil_ablegen( $lauf_id, 'E', 0, $ergebnis );
					self::weiter( $lauf_id, (string) $lauf['phase'], (int) $lauf['seite'], 'X', 0, 'gescheitert' );
				}
			),
		);
	}

	/**
	 * Schreiben im Riegel: Die Zeile des Laufs wird gesperrt, die Generation geprueft, und alles, was der Schritt
	 * schreibt, gilt zusammen oder gar nicht. Hat ein Neustart die Generation erhoeht, schreibt ein alter Prozess nichts
	 * mehr - weder Zeilen noch Teile noch den Zeiger.
	 *
	 * @param string   $lauf_id   Der Lauf.
	 * @param callable $schreiben Was geschrieben wird.
	 * @return bool Ob geschrieben wurde.
	 *
	 * @throws \Throwable Was das Schreiben warf, nachdem die Transaktion zurueckgerollt ist.
	 */
	private static function im_riegel( string $lauf_id, callable $schreiben ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Tabelle; eine Sperre ist das Gegenteil eines Zwischenspeichers.
		$wpdb->query( 'START TRANSACTION' );
		$gilt = $wpdb->get_var( $wpdb->prepare( 'SELECT generation FROM %i WHERE lauf_id = %s FOR UPDATE', Tabellen::name( Tabellen::LAUF ), $lauf_id ) );
		if ( null === $gilt || (int) $gilt !== self::$generation ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		try {
			$schreiben();
			$wpdb->update( Tabellen::name( Tabellen::LAUF ), array( 'herzschlag' => gmdate( 'Y-m-d H:i:s' ) ), array( 'lauf_id' => $lauf_id ) );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
		return true;
	}

	/**
	 * Den Lauf weiterstellen - nur von der Stelle, die dieser Schritt gerechnet hat. Ein doppelt gefahrener Schritt
	 * stellt den Zeiger so nie zurueck.
	 *
	 * @param string      $lauf_id   Der Lauf.
	 * @param string      $von_phase Phase, die dieser Schritt gerechnet hat.
	 * @param int         $von_seite Seite, die dieser Schritt gerechnet hat.
	 * @param string      $phase     Neue Phase.
	 * @param int         $seite     Neue Seite.
	 * @param string|null $zustand   Neuer Zustand (fertig, gescheitert), sonst bleibt er.
	 */
	private static function weiter( string $lauf_id, string $von_phase, int $von_seite, string $phase, int $seite, ?string $zustand = null ): void {
		global $wpdb;
		$felder = array(
			'phase' => $phase,
			'seite' => $seite,
		);
		// `prepare()` macht aus null eine leere Zeichenkette, kein NULL - der Zustand kommt deshalb nur mit, wenn es einen
		// neuen gibt.
		if ( null !== $zustand ) {
			$felder['zustand'] = $zustand;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Tabelle.
		$wpdb->update(
			Tabellen::name( Tabellen::LAUF ),
			$felder,
			array(
				'lauf_id' => $lauf_id,
				'phase'   => $von_phase,
				'seite'   => $von_seite,
			)
		);
	}

	/**
	 * Neu beginnen, weil sich der Monat seit T0 geaendert hat - mit erhoehter Generation, neuem T0 und neuem Abdruck.
	 * Einen halben Monatsstand gibt es nicht; nach drei Neustarts gibt der Lauf auf. Hat ein anderer Schritt schon neu
	 * begonnen, bleibt es bei dessen Neustart.
	 *
	 * @param string               $lauf_id Der Lauf.
	 * @param string               $period  JJJJ-MM.
	 * @param array<string, mixed> $grund   Was den Neustart ausloeste.
	 * @return array<string, mixed>
	 */
	private static function neu_beginnen( string $lauf_id, string $period, array $grund ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Tabellen, in einer Transaktion.
		$wpdb->query( 'START TRANSACTION' );
		$zeile = $wpdb->get_row( $wpdb->prepare( 'SELECT generation, stand FROM %i WHERE lauf_id = %s FOR UPDATE', Tabellen::name( Tabellen::LAUF ), $lauf_id ), ARRAY_A );
		if ( ! is_array( $zeile ) || (int) $zeile['generation'] !== self::$generation ) {
			$wpdb->query( 'ROLLBACK' );
			return $grund + array( 'schon_neu_begonnen' => true );
		}
		$stand = self::stand_lesen( (string) $zeile['stand'] );
		if ( $stand['neustarts'] >= self::NEUSTARTS_MAX ) {
			$wpdb->query( 'ROLLBACK' );
			$aufgegeben = array(
				'gescheitert' => array(
					'klasse'  => 'neustarts',
					'message' => 'The month changed during every run - given up after ' . self::NEUSTARTS_MAX . ' restarts.',
					'code'    => 'monatsstand_unruhig',
					'context' => $grund,
				),
			);
			self::im_riegel(
				$lauf_id,
				static function () use ( $lauf_id, $aufgegeben ): void {
					self::teil_ablegen( $lauf_id, 'E', 0, $aufgegeben );
					global $wpdb;
					$wpdb->update(
						Tabellen::name( Tabellen::LAUF ),
						array(
							'phase'   => 'X',
							'zustand' => 'gescheitert',
						),
						array( 'lauf_id' => $lauf_id )
					);
				}
			);
			return $grund + array( 'aufgegeben' => true );
		}
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET phase = 'I', seite = 0, generation = generation + 1, t0 = %s, herzschlag = %s, stand = %s WHERE lauf_id = %s",
				Tabellen::name( Tabellen::LAUF ),
				gmdate( 'Y-m-d H:i:s' ),
				gmdate( 'Y-m-d H:i:s' ),
				self::stand_packen( $period, $stand['neustarts'] + 1 ),
				$lauf_id
			)
		);
		$wpdb->delete( Tabellen::name( Tabellen::TEIL ), array( 'lauf_id' => $lauf_id ) );
		$wpdb->delete( Tabellen::name( Tabellen::ZEILE ), array( 'lauf_id' => $lauf_id ) );
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
		return $grund;
	}

	/**
	 * Alle Laeufe vergessen - Arbeitsdaten, die sich jederzeit neu rechnen lassen (Bauplan 3.7: nach dem Aktivieren, weil
	 * der Aenderungszaehler waehrend der Pause nichts gesehen hat). Der Zaehler selbst bleibt.
	 */
	public static function alle_vergessen(): void {
		global $wpdb;
		foreach ( array( Tabellen::ZEILE, Tabellen::TEIL, Tabellen::LAUF ) as $tabelle ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Arbeitstabellen, ganz.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Tabellen::name( $tabelle ) ) );
		}
	}

	/**
	 * Den Lauf lesen.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array<string, mixed>
	 *
	 * @throws \RuntimeException Wenn es ihn nicht gibt.
	 */
	public static function lesen( string $lauf_id ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- der Zeiger muss frisch sein.
		$zeile = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE lauf_id = %s', Tabellen::name( Tabellen::LAUF ), $lauf_id ), ARRAY_A );
		if ( ! is_array( $zeile ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler: die Kennung eines Laufs bzw. der Datenbankfehler, nie ein Wert aus einer Anfrage; die Meldung erreicht das Ereignisprotokoll, nie einen Bildschirm (Befund 6-6).
			throw new \RuntimeException( "No month-state run {$lauf_id}." );
		}
		return $zeile;
	}

	/**
	 * Ein Teilergebnis - oder null, wenn es die Seite nicht gibt.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param string $phase   Phase.
	 * @param int    $seite   Seite.
	 * @return array<string, mixed>|null
	 */
	public static function teil( string $lauf_id, string $phase, int $seite ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Teilergebnisse werden genau einmal je Durchgang gelesen.
		$roh = $wpdb->get_var( $wpdb->prepare( 'SELECT inhalt FROM %i WHERE lauf_id = %s AND phase = %s AND seite = %d', Tabellen::name( Tabellen::TEIL ), $lauf_id, $phase, $seite ) );
		if ( null === $roh ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- eigene Bytes aus der eigenen Tabelle, ohne Klassen; JSON vertraegt die Rohbytes einer Bestellnummer nicht.
		$teil = unserialize( (string) $roh, array( 'allowed_classes' => false ) );
		return is_array( $teil ) ? $teil : null;
	}

	/**
	 * Den Lauf lesen, wenn es ihn gibt - ohne Wurf (Bauplan 3.7: Ein Lauf kann unter der Hand ersetzt worden sein).
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array<string, mixed>|null
	 */
	public static function finden( string $lauf_id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- der Zeiger muss frisch sein.
		$zeile = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE lauf_id = %s', Tabellen::name( Tabellen::LAUF ), $lauf_id ), ARRAY_A );
		return is_array( $zeile ) ? $zeile : null;
	}

	/**
	 * Der neueste Lauf eines Monats.
	 *
	 * @param string $period JJJJ-MM.
	 * @return array<string, mixed>|null
	 */
	public static function neuester( string $period ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- der Zeiger muss frisch sein.
		$zeile = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE period = %s ORDER BY angelegt DESC LIMIT 1', Tabellen::name( Tabellen::LAUF ), $period ), ARRAY_A );
		return is_array( $zeile ) ? $zeile : null;
	}

	/**
	 * Der Abdruck, mit dem ein Lauf zuletzt begann - Z hat ihn bestaetigt, wenn der Lauf fertig ist.
	 *
	 * @param array<string, mixed> $lauf Zeile des Laufs.
	 * @return array<string, mixed>
	 */
	public static function abdruck( array $lauf ): array {
		return self::stand_lesen( (string) $lauf['stand'] )['abdruck'];
	}

	/**
	 * Warum ein Lauf gescheitert ist - als genau die Ausnahme, die der heutige Export an dieser Stelle wirft. Null, wenn
	 * es keine Ausnahme des Exports war: Der Monat aenderte sich schneller, als er gerechnet wurde (`monatsstand_unruhig`).
	 *
	 * @param string $lauf_id Der Lauf.
	 */
	public static function fehler( string $lauf_id ): ?\Saldofest\Extf\ExtfException {
		$e           = self::teil( $lauf_id, 'E', 0 );
		$gescheitert = is_array( $e ) ? ( $e['gescheitert'] ?? null ) : null;
		$klassen     = array( PipelineException::class, \Saldofest\Extf\InvalidBookingLine::class, \Saldofest\Extf\InvalidHeader::class );
		if ( ! is_array( $gescheitert ) || ! in_array( (string) $gescheitert['klasse'], $klassen, true ) ) {
			return null;
		}
		$klasse = (string) $gescheitert['klasse'];
		return new $klasse( (string) $gescheitert['message'], (string) $gescheitert['code'], (array) $gescheitert['context'] );
	}

	/**
	 * Die anderen Laeufe eines Monats loeschen - ueberholte Arbeitsdaten. Der Aufrufer haelt die Exportsperre des Monats,
	 * damit kein Lauf verschwindet, aus dem gerade ein Stapel geschrieben wird (Gegenlesung 3.7).
	 *
	 * @param string $period JJJJ-MM.
	 * @param string $ausser Der Lauf, der bleibt.
	 */
	public static function andere_loeschen( string $period, string $ausser ): void {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Arbeitstabellen.
		$alte = $wpdb->get_col( $wpdb->prepare( 'SELECT lauf_id FROM %i WHERE period = %s AND lauf_id <> %s', Tabellen::name( Tabellen::LAUF ), $period, $ausser ) );
		foreach ( (array) $alte as $alt ) {
			foreach ( array( Tabellen::ZEILE, Tabellen::TEIL, Tabellen::LAUF ) as $tabelle ) {
				$wpdb->delete( Tabellen::name( $tabelle ), array( 'lauf_id' => (string) $alt ) );
			}
		}
		// phpcs:enable
	}

	/**
	 * Ein Teilergebnis ablegen - idempotent: dieselbe Seite ueberschreibt sich selbst.
	 *
	 * @param string               $lauf_id Der Lauf.
	 * @param string               $phase   Phase.
	 * @param int                  $seite   Seite.
	 * @param array<string, mixed> $inhalt  Was die Seite gefunden hat.
	 *
	 * @throws \RuntimeException Wenn die Datenbank nicht schreibt.
	 */
	private static function teil_ablegen( string $lauf_id, string $phase, int $seite, array $inhalt ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Tabelle, im Riegel.
		$ok = $wpdb->replace(
			Tabellen::name( Tabellen::TEIL ),
			array(
				'lauf_id' => $lauf_id,
				'phase'   => $phase,
				'seite'   => $seite,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Rohbytes von Bestellnummern ueberleben JSON nicht (Analyse Abschnitt 6 Nr. 7).
				'inhalt'  => serialize( $inhalt ),
			)
		);
		if ( false === $ok ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler: die Kennung eines Laufs bzw. der Datenbankfehler, nie ein Wert aus einer Anfrage; die Meldung erreicht das Ereignisprotokoll, nie einen Bildschirm (Befund 6-6).
			throw new \RuntimeException( "Month-state part {$phase}/{$seite} not written: {$wpdb->last_error}" );
		}
	}

	/**
	 * Buchungszeilen ablegen - ihr Schluessel ist ihr Platz. In Bloecken zu hundert, eine Anweisung je Block
	 * (Bauplan 3.7: eine Anweisung je Zeile war die Haelfte der Abfragen von Phase O).
	 *
	 * Seit Schritt 5.5 mit Herkunft und Bild-Schluessel (Bauart 2): `b` sind die Buchungswerte, `h` die Herkunft,
	 * `bild` die Rechnungsnummer, unter der der Dienst das Bild haelt, oder null.
	 *
	 * @param string                                                                                                    $lauf_id   Der Lauf.
	 * @param array<int, array{key: string, line: BookingLine, herkunft: array<string, int|string>, bild: string|null}> $eintraege Zeilen mit ihrem Sortierschluessel.
	 *
	 * @throws \RuntimeException Wenn die Datenbank nicht schreibt.
	 */
	public static function zeilen_ablegen( string $lauf_id, array $eintraege ): void {
		global $wpdb;
		foreach ( array_chunk( $eintraege, self::ZEILEN_JE_ANWEISUNG ) as $block ) {
			$platz = array();
			$werte = array( Tabellen::name( Tabellen::ZEILE ) );
			foreach ( $block as $eintrag ) {
				$platz[] = '(%s, %s, %s)';
				$werte[] = $lauf_id;
				$werte[] = (string) $eintrag['key'];
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- eigene Bytes in die eigene Tabelle, ohne Klassen gelesen; JSON vertraegt die Rohbytes einer Bestellnummer nicht.
				$werte[] = serialize(
					array(
						'b'    => get_object_vars( $eintrag['line'] ),
						'h'    => $eintrag['herkunft'],
						'bild' => $eintrag['bild'],
					)
				);
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter -- eigene Tabelle, im Riegel; `$platz` sind nur Platzhalter `(%s, %s, %s)`, je Zeile einer, und jeder Wert geht durch prepare().
			$ok = $wpdb->query( $wpdb->prepare( 'REPLACE INTO %i (lauf_id, schluessel, werte) VALUES ' . implode( ', ', $platz ), ...$werte ) );
			if ( false === $ok ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler: die Kennung eines Laufs bzw. der Datenbankfehler, nie ein Wert aus einer Anfrage; die Meldung erreicht das Ereignisprotokoll, nie einen Bildschirm (Befund 6-6).
				throw new \RuntimeException( "Month-state lines of run {$lauf_id} not written: {$wpdb->last_error}" );
			}
		}
	}

	/**
	 * Die Zeilen eines Laufs in Schluesselreihenfolge, eine nach der anderen - aus der Datenbank in Bloecken, damit
	 * auch 18 000 Zeilen nie gleichzeitig im Speicher liegen.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return \Generator<int, BookingLine>
	 */
	public static function zeilen( string $lauf_id ): \Generator {
		$i = 0;
		foreach ( self::zeilen_roh( $lauf_id ) as $zeile ) {
			yield $i++ => BookingLine::from_array( $zeile['b'] );
		}
	}

	/**
	 * Die Bestellungen, auf deren Belegbild eine Zeile des Laufs zeigt (Paket 3, LGP-0298-004).
	 *
	 * Eine Menge, nicht zwei (Blaupause 5.12): Das Paket traegt genau die Bilder, die eine Zeile verlinkt. Eine
	 * 0-€-Bestellung mit Rechnung bucht keine Zeile und bekommt damit auch kein Bild - wie im Dienst (`belegbilder.ts`).
	 *
	 * @param string $lauf_id Der Lauf.
	 * @return array<int, bool> Kennung der Bestellung => true.
	 */
	public static function bild_bestellungen( string $lauf_id ): array {
		$aus = array();
		foreach ( self::zeilen_roh( $lauf_id ) as $zeile ) {
			$link = (string) ( $zeile['b']['beleglink_guid'] ?? '' );
			if ( str_starts_with( $link, Bildzeilen::PLATZHALTER ) ) {
				$aus[ (int) substr( $link, strlen( Bildzeilen::PLATZHALTER ) ) ] = true;
			}
		}
		return $aus;
	}

	/**
	 * Die Herkunft der Zeile an einer Stelle (Paket 3, LGP-0221-008) - fuer den Satz, wenn der Schreiber sie abweist.
	 *
	 * Der Schreiber kennt keine Bestellung (Blaupause 5.7) und nennt nur die Stelle; wer die Zeilen aus der Tabelle
	 * gereicht hat, kennt ihre Herkunft. Gelesen wird nur im Fehlerfall, Zeile fuer Zeile bis zur Stelle.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param int    $stelle  Null-basierte Stelle in Schluesselreihenfolge - dieselbe, die der Schreiber zaehlt.
	 * @return array<string, int|string>|null Art, Kennung, Bestellung, Nummer; null, wenn es die Stelle nicht gibt.
	 */
	public static function herkunft_an( string $lauf_id, int $stelle ): ?array {
		if ( $stelle < 0 ) {
			return null;
		}
		$i = 0;
		foreach ( self::zeilen_roh( $lauf_id ) as $zeile ) {
			if ( $i === $stelle ) {
				return array() === $zeile['h'] ? null : $zeile['h'];
			}
			++$i;
		}
		return null;
	}

	/**
	 * Die gespeicherten Zeilen eines Laufs in Schluesselreihenfolge, roh: Buchungswerte, Herkunft, Bild-Schluessel - fuer
	 * den Monatsstand auf dem Draht (`Draht`). Ab einem Schluessel, damit ein Teil dort beginnt, wo er beginnt, und nichts
	 * davor noch einmal gelesen wird.
	 *
	 * @param string $lauf_id Der Lauf.
	 * @param string $ab      Der erste Schluessel, der gilt; leer = von vorn.
	 * @return \Generator<string, array{b: array<string, mixed>, h: array<string, int|string>, bild: string|null}>
	 *
	 * @throws \RuntimeException Wenn eine Zeile nicht die Bauart dieses Laufs hat.
	 */
	public static function zeilen_roh( string $lauf_id, string $ab = '' ): \Generator {
		global $wpdb;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- ein Strom ueber die eigene Tabelle.
			$block   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT schluessel, werte FROM %i WHERE lauf_id = %s AND schluessel >= %s ORDER BY schluessel LIMIT 500', Tabellen::name( Tabellen::ZEILE ), $lauf_id, $ab ), ARRAY_A );
			$letzter = null;
			foreach ( $block as $zeile ) {
				$letzter = (string) $zeile['schluessel'];
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- eigene Bytes, ohne Klassen.
				$werte = unserialize( (string) $zeile['werte'], array( 'allowed_classes' => false ) );
				if ( ! is_array( $werte ) || ! is_array( $werte['b'] ?? null ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fuer Entwickler: die Kennung eines Laufs, nie ein Wert aus einer Anfrage; die Meldung erreicht das Ereignisprotokoll, nie einen Bildschirm (Befund 6-6).
					throw new \RuntimeException( "Month-state line of run {$lauf_id} has an unknown layout." );
				}
				yield $letzter => array(
					'b'    => $werte['b'],
					'h'    => (array) ( $werte['h'] ?? array() ),
					'bild' => isset( $werte['bild'] ) ? (string) $werte['bild'] : null,
				);
			}
			// Der naechste Block beginnt hinter dem letzten Schluessel dieses Blocks: Der Schluessel ist binaer, und der
			// kleinste Wert ueber ihm ist er selbst mit einem Nullbyte dahinter - `>=` darauf ist `>` auf ihn.
			$ab      = null === $letzter ? $ab : $letzter . "\0";
			$gelesen = count( $block );
		} while ( 500 === $gelesen );
	}

	/**
	 * Einem fertigen Lauf ein Teilergebnis nachtragen - den Monatsstand auf dem Draht (`Draht`, Phase `D`). Nur, solange
	 * es den Lauf gibt und er fertig ist: Ein Lauf, der eben ersetzt wurde, bekommt keinen verwaisten Teil.
	 *
	 * @param string               $lauf_id Der Lauf.
	 * @param string               $phase   Phase des Teils.
	 * @param array<string, mixed> $inhalt  Inhalt.
	 * @return bool Ob geschrieben wurde.
	 *
	 * @throws \Throwable Was das Schreiben warf, nachdem die Transaktion zurueckgerollt ist.
	 */
	public static function teil_nachtragen( string $lauf_id, string $phase, array $inhalt ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Tabelle; eine Sperre ist das Gegenteil eines Zwischenspeichers.
		$wpdb->query( 'START TRANSACTION' );
		$phase_jetzt = $wpdb->get_var( $wpdb->prepare( 'SELECT phase FROM %i WHERE lauf_id = %s FOR UPDATE', Tabellen::name( Tabellen::LAUF ), $lauf_id ) );
		if ( ! in_array( $phase_jetzt, array( 'F', 'X' ), true ) ) {
			$wpdb->query( 'ROLLBACK' );
			return false;
		}
		try {
			self::teil_ablegen( $lauf_id, $phase, 0, $inhalt );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
		$wpdb->query( 'COMMIT' );
		// phpcs:enable
		return true;
	}

	/**
	 * Was der Lauf zur Stichzeit festhielt: der Kopf des Monatsstands (Einstellungen, Freigaben) und die Umgebung
	 * (Fassungen) - beides zusammen mit dem Abdruck, also genau das, womit er rechnet (`Draht`).
	 *
	 * @param array<string, mixed> $lauf Zeile des Laufs.
	 * @return array{kopf: array<string, mixed>, umgebung: array<string, mixed>}
	 */
	public static function zur_stichzeit( array $lauf ): array {
		$stand = self::stand_lesen( (string) $lauf['stand'] );
		return array(
			'kopf'     => $stand['kopf'],
			'umgebung' => $stand['umgebung'],
		);
	}

	/**
	 * Den Stand packen: Abdruck, Neustarts, und zur selben Zeit Kopf und Umgebung des Monatsstands (Schritt 5.5).
	 *
	 * @param string $period    JJJJ-MM.
	 * @param int    $neustarts Bisherige Neustarts.
	 */
	private static function stand_packen( string $period, int $neustarts ): string {
		return (string) wp_json_encode(
			array(
				'abdruck'   => Abdruck::jetzt( $period ),
				'neustarts' => $neustarts,
				'kopf'      => Draht::kopf_daten(),
				'umgebung'  => Draht::umgebung_daten(),
			)
		);
	}

	/**
	 * Den Stand lesen.
	 *
	 * @param string $roh Gepackter Stand.
	 * @return array{abdruck: array<string, mixed>, neustarts: int, kopf: array<string, mixed>, umgebung: array<string, mixed>}
	 */
	private static function stand_lesen( string $roh ): array {
		$stand = json_decode( $roh, true );
		return array(
			'abdruck'   => is_array( $stand['abdruck'] ?? null ) ? $stand['abdruck'] : array(),
			'neustarts' => (int) ( $stand['neustarts'] ?? 0 ),
			'kopf'      => is_array( $stand['kopf'] ?? null ) ? $stand['kopf'] : array(),
			'umgebung'  => is_array( $stand['umgebung'] ?? null ) ? $stand['umgebung'] : array(),
		);
	}
}
