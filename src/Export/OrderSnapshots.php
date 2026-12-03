<?php
/**
 * WooCommerce adapter: orders and refunds of a Berlin calendar month as
 * normalized snapshots (Blaupause 4.5 field set, 5.7 fixture schema).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

use Saldofest\Extf\TextRules;
use Saldofest\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts the pipeline input from WooCommerce via CRUD APIs only
 * (HPOS-safe, Blaupause 7.7). Amounts are taken from WooCommerce and never
 * recalculated; per-rate nets are derived from the order items and
 * reconciled against the order total (delta disclosed, DECISIONS #13).
 */
final class OrderSnapshots {

	/**
	 * Die Zeitzone, nach der ein Monat geschnitten wird (Befund P-7-017).
	 *
	 * Sie ist fest, und das ist richtig: Der Buchungsstapel geht in eine
	 * deutsche Buchführung, und dort beginnt der Monat nach deutscher Zeit —
	 * unabhängig davon, wo der Shop steht oder auf welche Zeitzone seine
	 * WordPress-Installation eingestellt ist.
	 *
	 * Sie steht hier als **Konstante**, weil die Prüfliste sie dem Händler
	 * **nennt** (Regel G23): Sein Shop rechnet womöglich in einer anderen,
	 * und dann liegt eine Bestellung kurz vor Mitternacht je nach Blick in
	 * zwei verschiedenen Monaten. Zwei Schreibweisen derselben Zeitzone —
	 * eine hier, eine im Satz — wären der nächste Befund: Der Satz behauptete
	 * dann etwas über eine Rechnung, die anders geht.
	 */
	public const BUCHUNGSZEITZONE = 'Europe/Berlin';

	/**
	 * Befund A2-7: generated from fixtures/order-statuses.json - this was a
	 * second, independent copy of the list in LinePipeline.php.
	 *
	 * @var string[]
	 */
	private const BOOKABLE_STATUSES = \Saldofest\Extf\OrderStatuses::BOOKABLE;

	/**
	 * The sort order every paged query here uses - and it must be a TOTAL
	 * order, i.e. no two rows may compare equal.
	 *
	 * Until 03.09.2026 the queries below sorted by `date` alone and paged
	 * over it. Orders that share a `date_created` down to the second - a
	 * bulk import, an automated order run, a busy minute in a shop - then
	 * have no defined order between them, and MySQL is free to return the
	 * ties differently for page 1 and page 2. The result is not a cosmetic
	 * one: a row can appear on both pages and another on neither.
	 *
	 * Measured on a seeded shop of 1.000 orders with 28 distinct timestamps
	 * (measure:plugin, 03.09.2026):
	 *
	 *   orderby date                1.000 Zeilen,   925 eindeutig
	 *   orderby date + ID           1.000 Zeilen, 1.000 eindeutig
	 *
	 * Seventy-five orders were booked TWICE and seventy-five never at all.
	 * The date stays the primary key of the sort so the batch keeps reading
	 * chronologically; the id only breaks ties, and it is unique.
	 *
	 * Guarded by tests/Unit/SnapshotPagingTest.php - the defect is invisible
	 * at the volumes a journey seeds and only appears in the thousands. That
	 * guard used to name THIS file and no other, which is why the identical
	 * defect survived in Sync\OrderPush::checksum() until the 04.09. audit
	 * (Befund A7-5); it now walks the whole source tree, and this constant is
	 * public so there is one paging order in the plugin rather than two.
	 *
	 * @var array<string, string>
	 */
	public const PAGING_ORDER = array(
		'date' => 'ASC',
		'ID'   => 'ASC',
	);

	/**
	 * What a period consists of, in three numbers (Befund A1-03).
	 *
	 * An exported month is a document that has gone to a Steuerberater. What
	 * happens to it afterwards - an order paid late, a refund entered, an
	 * order corrected - used to leave no trace at all: `saldofest_exports` records
	 * the line count and checksum of the FILE and nothing about the orders it
	 * was made from, so "has this month changed since I exported it?" was a
	 * question the plugin could not answer, and nobody was told.
	 *
	 * Deliberately over the same set the export books, and computed by the
	 * same paged queries - a fingerprint that counts a different set than the
	 * file would report differences that are not there.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * @return array{order_count: int, refund_count: int, sum_total_cents: int}
	 */
	public static function fingerprint( string $period ): array {
		return self::fingerprint_of( self::orders( $period ), self::refunds( $period ) );
	}

	/**
	 * The same three numbers from data already in hand - pure, and the form
	 * every caller here uses, because the preview and the export run have the
	 * snapshots loaded already and scanning the month twice for a comparison
	 * would be the very cost Befund I-4 is about.
	 *
	 * Paket 3 (LGP-2369-002, [818]): Die Erstattungen zaehlen die nicht
	 * zuordenbaren mit, das Begleitblatt nur die gebuchten. Gleich sind beide
	 * Zahlen nur, weil eine nicht zuordenbare Erstattung R3 rot macht und R3
	 * nicht freigebbar ist (`ExportWaivers::WAIVABLE`) - ein Lauf mit ihr
	 * entsteht nie. DECISIONS [377] nannte das einen offenen Rest, der „auf dem
	 * Blatt“ erscheine; er tritt nicht ein. Wer R3 freigebbar macht, muss hier
	 * entscheiden, welche Zahl gilt - `FingerabdruckUndR3Test` haelt die
	 * Kopplung.
	 *
	 * @param iterable                                                                                               $orders  Order snapshots.
	 * @param array{refunds: iterable<int, array<string, mixed>>, unassignable: iterable<int, array<string, mixed>>} $refunds Refund snapshots - lists or sequences.
	 * @return array{order_count: int, refund_count: int, sum_total_cents: int}
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function fingerprint_of( iterable $orders, array $refunds ): array {
		$order_count = 0;
		$sum_cents   = 0;
		foreach ( $orders as $order ) {
			++$order_count;
			$sum_cents += (int) $order['total_cents'];
		}
		return array(
			'order_count'     => $order_count,
			'refund_count'    => self::count_refunds( $refunds['refunds'], $refunds['unassignable'] ),
			'sum_total_cents' => $sum_cents,
		);
	}

	/**
	 * How many refunds a list of snapshots holds (Befund A1-15).
	 *
	 * `refunds()` yields ONE ENTRY PER REFUND AND TAX RATE, so `count()` over
	 * that list counts a refund spread over 19 % and 7 % twice. The
	 * fingerprint always knew this and deduplicated; the companion sheet's
	 * summary block did not - and printed a different number for the same
	 * word two blocks apart. One rule, one number, both places.
	 *
	 * @param iterable ...$lists Refund snapshot lists.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> ...$lists
	 */
	public static function count_refunds( iterable ...$lists ): int {
		$ids = array();
		foreach ( $lists as $list ) {
			foreach ( $list as $refund ) {
				$ids[ (int) $refund['woo_refund_id'] ] = true;
			}
		}
		return count( $ids );
	}

	/**
	 * UTC boundaries of a Berlin calendar month.
	 *
	 * @param string $period YYYY-MM.
	 * @return array{start: \DateTimeImmutable, end: \DateTimeImmutable}
	 */
	public static function month_bounds_utc( string $period ): array {
		$berlin = new \DateTimeZone( self::BUCHUNGSZEITZONE );
		$start  = new \DateTimeImmutable( $period . '-01 00:00:00', $berlin );
		$end    = $start->modify( 'first day of next month' );
		return array(
			'start' => $start->setTimezone( new \DateTimeZone( 'UTC' ) ),
			'end'   => $end->setTimezone( new \DateTimeZone( 'UTC' ) ),
		);
	}

	/**
	 * Der Buchungsmonat eines Zeitpunkts (JJJJ-MM) - die Umkehrung von `month_bounds_utc()`, in derselben Zeitzone.
	 *
	 * @param string $gmt Zeitpunkt in UTC, wie `gmt_iso()` ihn schreibt.
	 */
	public static function buchungsmonat( string $gmt ): string {
		return ( new \DateTimeImmutable( $gmt ) )->setTimezone( new \DateTimeZone( self::BUCHUNGSZEITZONE ) )->format( 'Y-m' );
	}

	/**
	 * Eine Erstattung als Vorgang: Kennung, Bestellung, Betrag, Zeitpunkt (Paket 2, Schritt 6.1, DECISIONS [773]).
	 *
	 * Der Monatsstand haengt die Erstattungen des Monats an die Zahlung ihrer Bestellung - in jeder Liste von
	 * `refund_parts()`, auch einer, die nicht gebucht wird: Der Dienst bindet eine Rueckzahlung beim Anbieter an sie.
	 *
	 * @param \WC_Order_Refund $refund Die Erstattung.
	 * @param \WC_Order|null   $eltern Ihre Bestellung; null, wenn es sie nicht mehr gibt.
	 * @return array{kennung: int, bestellung: int, betrag: int, datum: string}
	 *
	 * @throws \Saldofest\Extf\ExtfException A typed rejection, unchanged.
	 * @throws \Saldofest\Extf\PipelineException When the amount is not readable.
	 */
	public static function erstattung_vorgang( \WC_Order_Refund $refund, ?\WC_Order $eltern ): array {
		return array(
			'kennung'    => (int) $refund->get_id(),
			'bestellung' => (int) $refund->get_parent_id(),
			'betrag'     => self::refund_cents( $refund, $eltern ),
			'datum'      => self::gmt_iso( $refund->get_date_created(), null === $eltern ? null : self::gmt_iso( \Saldofest\Extf\Buchungstag::von( $eltern ) ) ),
		);
	}

	/**
	 * How many bookable orders the period holds, without loading one.
	 *
	 * Befund I-4: the export tab computed the whole preview on EVERY visit -
	 * including a look at the earlier exports - and the preview loads every
	 * order of the month into memory. The page asks this first now.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 */
	public static function bookable_count( string $period ): int {
		$spanne = self::spanne( $period );
		// Angelegt im Monat zaehlt nur ohne Zahlungsdatum (`buchbare_seite()`); "bezahlt, irgendwann" ist die Spanne ab 1.
		$zahl = self::buchbar( array( 'date_paid' => $spanne ), self::gebuchte_status() )
			+ self::buchbar( array( 'date_created' => $spanne ) )
			- self::buchbar(
				array(
					'date_created' => $spanne,
					'date_paid'    => '1...' . self::IRGENDWANN,
				)
			);
		// Liste 3 wird geladen, nicht gezaehlt: Ob eine stornierte Bestellung gebucht blieb, weiss erst `blieb_gebucht()`.
		// Es sind wenige - bezahlt und danach storniert.
		$versatz = 0;
		do {
			$ids     = self::buchbare_ids( array( 'date_paid' => $spanne ), $versatz, 100, self::VERLASSEN );
			$geladen = self::load_existing( 'shop_order', $ids );
			foreach ( $geladen as $order ) {
				if ( $order instanceof \WC_Order && self::blieb_gebucht( $order ) ) {
					++$zahl;
				}
			}
			$versatz += 100;
			$gelesen  = count( $ids );
		} while ( 100 === $gelesen );
		return $zahl;
	}

	/**
	 * Obergrenze fuer "bezahlt, irgendwann" (01.01.2100) - `wc_get_orders()` kennt kein "Datum vorhanden".
	 */
	private const IRGENDWANN = 4102444800;

	/**
	 * Die Status, in die eine bezahlte Bestellung danach wechseln kann, ohne erstattet zu sein (Liste 3, [802]).
	 *
	 * @var array<int, string>
	 */
	private const VERLASSEN = array( 'cancelled', 'on-hold', 'pending', 'failed' );

	/**
	 * Die Status einer eingegangenen Anzahlung (Paket 3, [797] 5, [816]; LGP-5156-010, LGP-0435-006, LGP-0207-001):
	 * WooCommerce Deposits fuehrt eine bezahlte Anzahlung als „Teilweise bezahlt“ (`partially-paid`), andere
	 * Anzahlungs-Erweiterungen als `partial-payment`. Seit [806] bucht eine Bestellung in einem shop-eigenen Status, sobald
	 * sie eine Zahlung traegt - eine Anzahlung buchte damit die ganze Bestellung als Umsatz, obwohl erst ein Teil bezahlt
	 * und nichts geliefert ist. Diese Status buchen nie; G27 nennt die Bestellungen.
	 */
	public const ANZAHLUNG = array( 'partially-paid', 'partial-payment' );

	/**
	 * Die Spanne eines Monats, wie `wc_get_orders()` sie liest: erste bis letzte Sekunde, UTC.
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 */
	private static function spanne( string $period ): string {
		$bounds = self::month_bounds_utc( $period );
		return $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 );
	}

	/**
	 * Wie viele Bestellungen eines Datums in diesen Status es gibt - gezaehlt, nicht geladen.
	 *
	 * @param array<string, string> $datum  `date_paid` und/oder `date_created`.
	 * @param array<int, string>    $status Ohne Angabe die buchbaren.
	 */
	private static function buchbar( array $datum, array $status = self::BOOKABLE_STATUSES ): int {
		$result = wc_get_orders(
			array(
				'type'     => 'shop_order',
				'status'   => $status,
				'limit'    => 1,
				'paginate' => true,
				'return'   => 'ids',
			) + $datum
		);
		return is_object( $result ) ? (int) $result->total : 0;
	}

	/**
	 * Eine Seite Bestellungen eines Datums in diesen Status, als Kennungen.
	 *
	 * @param array<string, string> $datum   `date_paid` oder `date_created`.
	 * @param int                   $versatz Ab hier, ab 0.
	 * @param int                   $anzahl  Hoechstens so viele.
	 * @param array<int, string>    $status  Ohne Angabe die buchbaren.
	 * @return array<int, int>
	 */
	private static function buchbare_ids( array $datum, int $versatz, int $anzahl, array $status = self::BOOKABLE_STATUSES ): array {
		return array_map(
			'intval',
			(array) wc_get_orders(
				array(
					'type'    => 'shop_order',
					'status'  => $status,
					'limit'   => $anzahl,
					'offset'  => $versatz,
					// See PAGING_ORDER: sorting by date alone is not a total
					// order, and paging over one loses and duplicates rows.
					'orderby' => self::PAGING_ORDER,
					'return'  => 'ids',
				) + $datum
			)
		);
	}

	/**
	 * Eine Seite der buchbaren Bestellungen eines Monats, als Kennungen - nach ihrem Buchungstag (Paket 3,
	 * LGP-0285-007, DECISIONS [800]).
	 *
	 * Gebucht wird zum Tag der Zahlung, sonst zum Tag der Bestellung (`Extf\Buchungstag`). Das sagt keine einzelne
	 * Abfrage: `wc_get_orders()` verbindet zwei Daten nur mit UND. Es sind deshalb drei, hintereinander gelesen wie eine
	 * Liste, jede in beiden Speichern von WooCommerce selbst gerechnet:
	 *
	 * 1. bezahlt in diesem Monat (`date_paid`), in einem gebuchten Status oder einem shop-eigenen (`gebuchte_status()`,
	 *    LGP-0426-008, [806]) - jede davon bucht hier;
	 * 2. angelegt in diesem Monat (`date_created`), in einem gebuchten Status - eine davon bucht hier nur OHNE
	 *    Zahlungsdatum: Mit einem im Monat steht sie schon in Liste 1, mit einem anderen gehoert sie in dessen Monat;
	 * 3. bezahlt in diesem Monat, heute storniert oder zurueckgestellt - eine davon bucht hier, wenn sie in einem
	 *    veroeffentlichten Lauf dieses Monats stand (`blieb_gebucht()`, LGP-5156-007, [802]). Was bei der Kanzlei liegt,
	 *    bleibt gebucht; die Stornierung bucht als Erstattung im Monat der Rueckzahlung (§ 17 UStG). Ohne diese Liste
	 *    fiel die Bestellung aus einem neuen Lauf ihres Monats, G11 meldete eine Aenderung, und die Gutschrift im
	 *    Folgemonat stand neben einem Monat ohne ihren Erloes.
	 *
	 * `liste2_ab` und `liste3_ab` sagen, ab welcher Stelle der Seite die Listen beginnen; wer die Seite laedt, fragt
	 * `zaehlt()` je STELLE. Eine Bestellung, die im Monat angelegt und bezahlt wurde, steht in Liste 1 und 2 - auf einer
	 * grossen Seite also zweimal. Gefragt nach der Kennung, fiel sie beide Male weg (gefunden von `assert-buchungstag.php`,
	 * Seiten zu 100; der Monatsstand in Seiten zu einer hatte es nicht gezeigt). Aendert sich eine Liste zwischen zwei
	 * Seiten, sieht es der Abdruck, und der Lauf beginnt neu.
	 *
	 * @param string $period  JJJJ-MM (Berlin).
	 * @param int    $versatz Stelle in der ganzen Liste, ab 0.
	 * @param int    $anzahl  Hoechstens so viele.
	 * @return array{ids: array<int, int>, liste2_ab: int, liste3_ab: int}
	 */
	public static function buchbare_seite( string $period, int $versatz, int $anzahl ): array {
		$spanne      = self::spanne( $period );
		$mit_zahlung = self::gebuchte_status();
		$bezahlt     = self::buchbar( array( 'date_paid' => $spanne ), $mit_zahlung );
		$angelegt    = self::buchbar( array( 'date_created' => $spanne ) );
		$eins        = $versatz < $bezahlt ? self::buchbare_ids( array( 'date_paid' => $spanne ), $versatz, $anzahl, $mit_zahlung ) : array();
		$rest        = $anzahl - count( $eins );
		$von2        = max( 0, $versatz - $bezahlt );
		$zwei        = $rest > 0 && $von2 < $angelegt ? self::buchbare_ids( array( 'date_created' => $spanne ), $von2, $rest ) : array();
		$rest       -= count( $zwei );
		$drei        = $rest > 0 ? self::buchbare_ids( array( 'date_paid' => $spanne ), max( 0, $versatz - $bezahlt - $angelegt ), $rest, self::VERLASSEN ) : array();
		return array(
			'ids'       => array_merge( $eins, $zwei, $drei ),
			'liste2_ab' => count( $eins ),
			'liste3_ab' => count( $eins ) + count( $zwei ),
		);
	}

	/**
	 * Die Status, die WooCommerce selbst nicht anlegt: die eines Status-Plugins ("Versendet", "Zugestellt", "Abgeholt").
	 *
	 * @return array<int, string> Ohne `wc-`.
	 */
	public static function eigene_status(): array {
		// [816]: Eine Anzahlung ist kein shop-eigener Status, der mit Zahlung bucht - G27 nennt sie.
		$kern   = array_merge( self::BOOKABLE_STATUSES, \Saldofest\Extf\OrderStatuses::NAMED_OPEN, array( 'trash', 'auto-draft' ), self::ANZAHLUNG );
		$eigene = array();
		foreach ( array_keys( wc_get_order_statuses() ) as $slug ) {
			$status = str_starts_with( (string) $slug, 'wc-' ) ? substr( (string) $slug, 3 ) : (string) $slug;
			if ( ! in_array( $status, $kern, true ) ) {
				$eigene[] = $status;
			}
		}
		return $eigene;
	}

	/**
	 * Die Status, in denen eine Bestellung mit vermerkter Zahlung bucht: die gebuchten von WooCommerce und jeder
	 * shop-eigene (Paket 3, LGP-0426-008, LGP-0435-005, [806]).
	 *
	 * Bis dahin bucht Saldofest nur "In Bearbeitung", "Abgeschlossen" und "Erstattet". Ein Shop mit einem
	 * Versand-Plugin setzt bezahlte Bestellungen auf "Versendet" oder "Zugestellt" - und ihr Umsatz fehlte im Stapel; G15
	 * nannte ihn gelb, und der Stapel ging trotzdem hinaus. Welche dieser Status bezahlt sind, sagt nicht ihr Name und
	 * nicht jedes Plugin (`wc_get_is_paid_statuses()` fuehren nur manche), sondern WooCommerce selbst an der Bestellung:
	 * Es vermerkt die Zahlung, sobald sie bezahlt in Bearbeitung geht. Gebucht wird also jede Bestellung in einem
	 * shop-eigenen Status, die eine Zahlung traegt - Liste 1 der Monatsauswahl fragt ohnehin nach ihr. Eine ohne Zahlung
	 * nennt G15 weiter.
	 *
	 * @return array<int, string>
	 */
	public static function gebuchte_status(): array {
		return array_values( array_unique( array_merge( self::BOOKABLE_STATUSES, self::eigene_status() ) ) );
	}

	/**
	 * Die Waehrung einer Bestellung, wie WooCommerce sie zeigt - eine fehlende Angabe ist die Waehrung des Shops (Paket 3,
	 * LGP-0435-004, DECISIONS [829]).
	 *
	 * Eine Bestellung, die ein Import ohne `_order_currency` oder mit leerer Spalte `currency` (HPOS) anlegt, liefert in
	 * `get_currency()` eine leere Zeichenkette. WooCommerce selbst zeigt sie in der Waehrung des Shops
	 * (`get_woocommerce_currency_symbol( '' )` faellt auf `get_woocommerce_currency()` zurueck); fuer den Haendler ist es
	 * eine Euro-Bestellung. Saldofest nahm den leeren Wert: R6 hielt sie als Fremdwaehrung an, der einzige Ausweg schickte
	 * die Euro-Bestellung als Fremdwaehrungsfall an die Kanzlei, und der Dienst wies sie an der Schnittstelle ab
	 * (`currency` mit drei Zeichen) - geparkt fuer immer. Jetzt gilt, was WooCommerce zeigt; die Momentaufnahme haelt fest,
	 * dass die Angabe fehlte (`waehrung_aus_shop`), und das Begleitblatt nennt die Bestellungen der Kanzlei.
	 *
	 * @param string   $gespeichert Was die Bestellung traegt (`get_currency()`).
	 * @param callable $shop        fn(): string - die Waehrung des Shops (`Prefill::shop_waehrung()`), nur gefragt, wenn die
	 *                              Angabe fehlt: Ein Plugin fuer mehrere Waehrungen haengt sich in diese Frage.
	 * @return array{waehrung: string, aus_shop: bool}
	 */
	public static function waehrung( string $gespeichert, callable $shop ): array {
		if ( '' === trim( $gespeichert ) ) {
			return array(
				'waehrung' => (string) $shop(),
				'aus_shop' => true,
			);
		}
		return array(
			'waehrung' => $gespeichert,
			'aus_shop' => false,
		);
	}

	/**
	 * Ob eine Bestellung nach ihrem Status bucht: in einem gebuchten Status, oder in einem shop-eigenen mit Zahlung.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	public static function bucht_status( \WC_Order $order ): bool {
		$status = (string) $order->get_status();
		return in_array( $status, self::BOOKABLE_STATUSES, true )
			|| ( null !== $order->get_date_paid() && in_array( $status, self::eigene_status(), true ) );
	}

	/**
	 * Ob die Bestellung an dieser Stelle einer Seite in ihren Monat gehoert: aus Liste 1 immer, aus Liste 2 nur ohne
	 * Zahlung, aus Liste 3 nur, wenn sie gebucht blieb.
	 *
	 * @param \WC_Order $order     Die Bestellung.
	 * @param int       $stelle    Ihre Stelle auf der Seite, ab 0.
	 * @param int       $liste2_ab Ab dieser Stelle steht Liste 2 (`buchbare_seite()`).
	 * @param int|null  $liste3_ab Ab dieser Stelle steht Liste 3; null fuer eine Seite ohne sie.
	 */
	public static function zaehlt( \WC_Order $order, int $stelle, int $liste2_ab, ?int $liste3_ab = null ): bool {
		if ( $stelle < $liste2_ab ) {
			return true;
		}
		if ( null === $liste3_ab || $stelle < $liste3_ab ) {
			return null === $order->get_date_paid();
		}
		return self::blieb_gebucht( $order );
	}

	/**
	 * Stand eine Bestellung, die heute nicht in einem gebuchten Status steht, in einem veroeffentlichten Lauf ihres
	 * Monats (LGP-5156-007, [802])?
	 *
	 * Ja, wenn ihr Monat nach der Zahlung und VOR dem Verlassen veroeffentlicht wurde (`verlassen_am()`). Eine Notiz, die
	 * nach der Veroeffentlichung an eine schon vorher stornierte Bestellung geht, haelt sie damit faelschlich im Monat -
	 * dann bleibt ein Erloes gebucht, der nie bei der Kanzlei lag, und G11 sagt es. Andersherum - eine gebuchte Bestellung
	 * verschwaende still - waere schlimmer.
	 *
	 * Dieselbe Antwort gilt fuer jede Erstattung der Bestellung (`refund_parts()`): Stand ihr Erloes in einem
	 * veroeffentlichten Lauf, bucht jede Erstattung als Gutschrift in ihrem Monat (§ 17 UStG); sonst keine (G12). Bis
	 * Paket 3 entschied dort allein der HEUTIGE Status - eine nach dem Export stornierte Bestellung galt als nie gebucht,
	 * und der Erloes blieb fuer immer in der Buchhaltung (LGP-5156-007). Und wer bezahlt, vor dem Export erstattet und
	 * storniert wurde, stand nie im Stapel; seine Erstattung bucht nicht (LGP-7030-005). Bis zur Durchsicht des Pakets
	 * fragte `gilt_als_gebucht()` das je Erstattung, mit deren Zeitpunkt als Grenze - eine Teilerstattung vor dem Export
	 * galt so als „nicht gebucht“, obwohl der ganze Erloes im Stapel stand.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	public static function blieb_gebucht( \WC_Order $order ): bool {
		if ( self::bucht_status( $order ) ) {
			return true;
		}
		$bezahlt = $order->get_date_paid();
		// Durchsicht Paket 3: Eine Anzahlung bucht nie ([816]) - kein Stapel trug ihren Erloes, also bucht auch eine
		// Erstattung keine Gutschrift dagegen. Bis hierher genuegten Zahlung und Veroeffentlichung.
		if ( null === $bezahlt || in_array( (string) $order->get_status(), self::ANZAHLUNG, true ) ) {
			return false;
		}
		return self::veroeffentlicht_nach( self::buchungsmonat( self::gmt_iso( $bezahlt ) ), $bezahlt->getTimestamp(), self::verlassen_am( $order ) );
	}

	/**
	 * Wann eine Bestellung die Buchung verliess - den Zeitpunkt des Statuswechsels fuehrt WooCommerce nicht ([802] 2).
	 *
	 * Die Erstattung, mit der sie GANZ erstattet war; reicht keine so weit oder gibt es keine, die letzte Aenderung der
	 * Bestellung. Durchsicht Paket 3 (17.10.2026): Bis hierher war es die ERSTE Erstattung. Eine Teilerstattung laesst die
	 * Bestellung aber im gebuchten Status - bezahlt am 20.03., 30 EUR erstattet am 01.04., der Maerz am 03.04. mit dem
	 * ganzen Erloes exportiert, der Rest am 20.04. erstattet und storniert: Der Maerz verlor die Bestellung bei jedem
	 * neuen Lauf, die Teilerstattung buchte nie (G12), und die zweite wurde gutgeschrieben - gegen einen Erloes, den es
	 * dann nicht mehr gab (`assert-storno-nach-export.php`, Fall I).
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function verlassen_am( \WC_Order $order ): ?int {
		$erstattungen = array();
		foreach ( $order->get_refunds() as $refund ) {
			$am = $refund->get_date_created();
			if ( null !== $am ) {
				$erstattungen[] = array( $am->getTimestamp(), self::refund_cents( $refund, $order ) );
			}
		}
		usort( $erstattungen, static fn( array $a, array $b ): int => $a[0] <=> $b[0] );
		$gesamt = Money::to_cents( $order->get_total() );
		$summe  = 0;
		foreach ( $erstattungen as $erstattung ) {
			$summe += $erstattung[1];
			if ( $summe >= $gesamt ) {
				return $erstattung[0];
			}
		}
		$geaendert = $order->get_date_modified();
		return null === $geaendert ? null : $geaendert->getTimestamp();
	}

	/**
	 * Bookable orders of the period as snapshots - in the order of `buchbare_seite()`.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * @return array<int, array<string, mixed>>
	 * @throws \Saldofest\Extf\ExtfException A typed rejection from the pipeline, unchanged.
	 * @throws \Saldofest\Extf\PipelineException When an amount is not readable (Befund A1-08).
	 */
	public static function orders( string $period ): array {
		$snapshots = array();
		$versatz   = 0;
		do {
			$seite   = self::buchbare_seite( $period, $versatz, 100 );
			$geladen = self::load_existing( 'shop_order', $seite['ids'] );
			foreach ( $seite['ids'] as $stelle => $id ) {
				$order = $geladen[ $id ] ?? null;
				if ( $order instanceof \WC_Order && self::zaehlt( $order, $stelle, $seite['liste2_ab'], $seite['liste3_ab'] ) ) {
					$snapshots[] = self::als_gebucht( self::order_snapshot_checked( $order ), $stelle >= $seite['liste3_ab'] );
				}
			}
			$versatz += 100;
			$gelesen  = count( $seite['ids'] );
		} while ( 100 === $gelesen );
		return $snapshots;
	}

	/**
	 * Eine Momentaufnahme aus Liste 3 traegt `blieb_gebucht`: Ihr Status sagt "storniert", gebucht wird sie trotzdem
	 * (`LinePipeline::wird_gebucht()`).
	 *
	 * @param array<string, mixed> $snapshot Momentaufnahme.
	 * @param bool                 $liste3   Ob sie aus Liste 3 kommt.
	 * @return array<string, mixed>
	 */
	public static function als_gebucht( array $snapshot, bool $liste3 ): array {
		if ( $liste3 ) {
			$snapshot['blieb_gebucht'] = true;
		}
		return $snapshot;
	}

	/**
	 * Die Momentaufnahme EINER Bestellung, wie `orders()` sie aufnimmt - mit derselben
	 * Antwort auf einen Betrag, den WooCommerce nicht als Dezimalzahl liefert
	 * (Paket 2, DECISIONS [752]: ein Monatsstand in Seiten nimmt jede Bestellung
	 * hiermit auf, und `orders()` besteht aus genau diesem Baustein).
	 *
	 * @param \WC_Order $order Die Bestellung.
	 * @return array<string, mixed>
	 * @throws \Saldofest\Extf\ExtfException A typed rejection from the pipeline, unchanged.
	 * @throws \Saldofest\Extf\PipelineException When an amount is not readable (Befund A1-08).
	 */
	public static function order_snapshot_checked( \WC_Order $order ): array {
		// Befund A1-08: `Money::to_cents` refuses a value that is not a
		// decimal amount - correctly, because a broken amount must not be
		// booked approximately. But it throws the BASE class, and every
		// catch on the export path is narrower than that, so one such
		// order took down the whole export tab with a fatal error, no
		// sentence and no log entry. The rejection keeps its meaning and
		// gains the one fact that makes it actionable: WHICH order.
		try {
			return self::order_snapshot( $order );
		} catch ( \Saldofest\Extf\ExtfException $typed ) {
			throw $typed;
		} catch ( \InvalidArgumentException $unreadable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- what is thrown is an OBJECT from a factory, not a message: the sniff sees the factory's two arguments. Escaping them is not possible (one is a \WC_Order), and the PipelineException it builds is caught by ExportActions, which prints its typed code as German copy and keeps the message - which carries the order number - in the event log only (Befund 6-6, A1-12).
			throw self::unreadable_amount( $order, $unreadable );
		}
	}

	/**
	 * Vorgaenge nach Kennung in einem Zug laden - was es nicht gibt, fehlt (LGP-7020-002).
	 *
	 * `wc_get_orders()` mit `post__in` laedt sie samt Feldern, Positionen und Erstattungen vor (`prime_caches_for_orders()`)
	 * und liefert in beiden Speicherarten nur, was es gibt; gemessen fuer den Monatsstand (Bauplan 3.7) mit rund einer
	 * Abfrage je Bestellung statt achtzehn. Nicht `WC_Order_Factory::get_orders()`: Das wirft in der aelteren Speicherart
	 * fuer eine geloeschte Bestellung - auch mit `$skip_invalid`, weil WooCommerce 11.2.1 dann `new false()` ruft und
	 * den `Error` nicht faengt. Die Obergrenze ist die Zahl der gewuenschten Kennungen: Der Rechnungsreiter hat gemessen,
	 * dass ein anderer Filter (`include`) mit HPOS still ignoriert wird und alle Bestellungen des Shops liefert - kaeme
	 * das hier vor, waeren es hoechstens so viele wie bestellt. Was die Abfrage nicht kennt (der Papierkorb), laedt
	 * `wc_get_order()` einzeln nach; eine Kennung ohne Vorgang beantwortet es mit `false`.
	 *
	 * @param string            $type `shop_order` oder `shop_order_refund`.
	 * @param array<int, mixed> $ids  Kennungen.
	 * @return array<int, \WC_Abstract_Order> Kennung => Vorgang; was es nicht gibt, fehlt.
	 */
	public static function load_existing( string $type, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}
		$loaded  = array();
		$objects = wc_get_orders(
			array(
				'type'     => $type,
				'status'   => 'any',
				'post__in' => $ids,
				'limit'    => count( $ids ),
				'orderby'  => 'post__in',
			)
		);
		foreach ( is_array( $objects ) ? $objects : array() as $object ) {
			if ( $object instanceof \WC_Abstract_Order ) {
				$loaded[ (int) $object->get_id() ] = $object;
			}
		}
		foreach ( $ids as $id ) {
			if ( ! isset( $loaded[ $id ] ) ) {
				$single = wc_get_order( $id );
				if ( $single instanceof \WC_Abstract_Order ) {
					$loaded[ $id ] = $single;
				}
			}
		}
		return $loaded;
	}

	/**
	 * Die Kennung der Bestellung, zu der eine Erstattung gehoert - so, wie sie im Speicher steht (Paket 3, LGP-7030-035).
	 *
	 * Ist die Bestellung geloescht, laedt WooCommerce die Erstattung trotzdem, verwirft aber ihre Eltern-Kennung:
	 * `WC_Abstract_Order::set_parent_id()` wirft fuer eine Bestellung, die es nicht gibt, und `set_props()` uebergeht den
	 * Wert. G34 und das Begleitblatt nannten deshalb „Kennung 0“ - genau die eine Angabe, mit der eine Kanzlei die
	 * Erstattung noch zuordnen kann.
	 *
	 * @param \WC_Order_Refund $refund Die Erstattung.
	 */
	private static function eltern_kennung_am_speicher( \WC_Order_Refund $refund ): int {
		$geladen = (int) $refund->get_parent_id();
		if ( $geladen > 0 ) {
			return $geladen;
		}
		global $wpdb;
		$hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eine Kennung, die WooCommerce beim Laden verwirft; WooCommerce bietet keinen anderen Weg.
		$roh = $hpos
			? $wpdb->get_var( $wpdb->prepare( 'SELECT parent_order_id FROM %i WHERE id = %d', $wpdb->prefix . 'wc_orders', $refund->get_id() ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT post_parent FROM %i WHERE ID = %d', $wpdb->posts, $refund->get_id() ) );
		// phpcs:enable
		return max( 0, (int) $roh );
	}

	/**
	 * Was EINE Erstattung zu den Listen von `refunds()` beitraegt - in derselben
	 * Reihenfolge, mit denselben Fragen an die erstattete Bestellung (Paket 2,
	 * DECISIONS [752]: ein Monatsstand in Seiten haengt die Teile Seite fuer Seite an,
	 * und `refunds()` besteht aus genau diesem Baustein).
	 *
	 * Seit Schritt 6.1 (DECISIONS [773], F1) hat sie eine sechste Liste: die Erstattung
	 * einer Bestellung in fremder Waehrung, aus welchem Monat die Bestellung auch stammt.
	 * Bis dahin landete sie unter `refunds` und wurde als Euro gebucht (LGP-5151-003) -
	 * Franken als Euro, im Monat der Erstattung, ohne dass ein Satz es sagte. Sie wird
	 * nie gebucht; der Monatsstand listet sie, und R6 sagt es.
	 *
	 * Seit Paket 3 ([812], LGP-5151-009) eine siebte: die Erstattung einer Bestellung mit
	 * einem Datenfehler im Shop (R14, R15, R16, R19 - `Checks\Datenfehler`). Die Bestellung
	 * bucht nie, und ihre Erstattung ebenso wenig: Bei R14 liess sie sich keinem Satz
	 * zuordnen (bis dahin R3 ohne Freigabe, „Erst wenn die Bestellung stimmt …“), bei R19
	 * buchte sie zum falschen Satz. Der Monatsstand listet sie, und die Regel der Bestellung
	 * sagt es - mit derselben Freigabe.
	 *
	 * @param \WC_Order_Refund                 $refund    Die Erstattung.
	 * @param array<int, array<string, mixed>> $aufnahmen Momentaufnahmen der Elternteile, die der Aufrufer schon hat -
	 *                                                    gefuellt mit denen, die hier entstehen (Phase R liest jedes
	 *                                                    Elternteil damit einmal).
	 * @return array{refunds: array<int, array<string, mixed>>, unassignable: array<int, array<string, mixed>>, unbooked_parent: array<int, array<string, mixed>>, deltas: array<int, array{order_number: string, delta: int}>, orphaned: array<int, array<string, mixed>>, fremdwaehrung: array<int, array<string, mixed>>, datenfehler: array<int, array<string, mixed>>}
	 * @throws \Saldofest\Extf\ExtfException A typed rejection from the pipeline, unchanged.
	 * @throws \Saldofest\Extf\PipelineException When an amount is not readable (Befund A1-08).
	 */
	public static function refund_parts( \WC_Order_Refund $refund, array &$aufnahmen = array() ): array {
		$teile        = array(
			'refunds'         => array(),
			'unassignable'    => array(),
			'unbooked_parent' => array(),
			'deltas'          => array(),
			'orphaned'        => array(),
			'fremdwaehrung'   => array(),
			'datenfehler'     => array(),
		);
		$parent_order = wc_get_order( $refund->get_parent_id() );
		if ( false === $parent_order || null === $parent_order ) {
			// Same shape as A2-7 one branch further: money went back
			// to the customer, and dropping the refund in silence was
			// the only thing this branch did. A refund whose parent
			// order no longer exists cannot be booked - but it can be
			// named, and the merchant decides with his Kanzlei.
			// Paket 3 ([821], LGP-0224-013): mit dem Datum und der Steuer, die die Erstattung selbst noch traegt - die Kanzlei
			// soll sie buchen und hatte bis dahin nur Anzahl und Summe. Die Nummer der Bestellung gibt es nicht mehr, ihre
			// Kennung schon.
			$teile['orphaned'][] = array(
				'woo_refund_id'    => $refund->get_id(),
				// Paket 3 (17.10.2026, LGP-7030-035): aus dem Speicher - WooCommerce verwirft beim Laden eine Eltern-Kennung,
				// deren Bestellung es nicht mehr gibt (`set_parent_id()`), und `get_parent_id()` gibt dann 0.
				'parent_order_id'  => self::eltern_kennung_am_speicher( $refund ),
				'amount_cents'     => self::refund_cents( $refund, null ),
				'tax_cents'        => self::erstattungssteuer( $refund ),
				'date_created_gmt' => self::gmt_iso( $refund->get_date_created() ),
			);
			return $teile;
		}
		/**
		 * Befund A2-7: this dropped the refund and said nothing.
		 *
		 * Skipping it is right - a credit against revenue that was
		 * never booked would be an invented booking, and it is what
		 * the service now does too. What was missing is that money
		 * DID go back to the customer, and only this side knew. It
		 * is collected and reported as G12.
		 */
		if ( ! self::blieb_gebucht( $parent_order ) ) {
			$teile['unbooked_parent'][] = array(
				// Befund A1-15: the id is what makes this refund
				// countable exactly once, here as everywhere else.
				'woo_refund_id' => $refund->get_id(),
				'order_number'  => (string) $parent_order->get_order_number(),
				'status'        => (string) $parent_order->get_status(),
				'amount_cents'  => self::refund_cents( $refund, $parent_order ),
			);
			return $teile;
		}
		// Paket 3 (LGP-0435-004, [829]): eine fehlende Angabe ist die Waehrung des Shops - wie an der Bestellung selbst.
		$waehrung = self::waehrung( (string) $parent_order->get_currency(), array( \Saldofest\Prefill::class, 'shop_waehrung' ) )['waehrung'];
		if ( 'EUR' !== $waehrung ) {
			// Schritt 6.1 ([773], F1): Fremdwaehrung bucht nie - auch nicht als Erstattung in einem spaeteren Monat.
			$teile['fremdwaehrung'][] = array(
				'woo_refund_id'    => $refund->get_id(),
				'parent_order_id'  => $parent_order->get_id(),
				'order_number'     => (string) $parent_order->get_order_number(),
				'currency'         => $waehrung,
				'amount_cents'     => self::refund_cents( $refund, $parent_order ),
				'date_created_gmt' => self::gmt_iso( $refund->get_date_created(), self::gmt_iso( \Saldofest\Extf\Buchungstag::von( $parent_order ) ) ),
				'order_date_gmt'   => self::gmt_iso( \Saldofest\Extf\Buchungstag::von( $parent_order ) ),
			);
			return $teile;
		}
		// Paket 3 ([812]): Die Bestellung traegt einen Datenfehler - sie bucht nie, ihre Erstattung ebenso wenig.
		$eltern_id = (int) $parent_order->get_id();
		if ( ! isset( $aufnahmen[ $eltern_id ] ) ) {
			$aufnahmen[ $eltern_id ] = self::order_snapshot_checked( $parent_order );
		}
		$regel = \Saldofest\Checks\Datenfehler::erste( $aufnahmen[ $eltern_id ] );
		if ( null !== $regel ) {
			$teile['datenfehler'][] = array(
				'woo_refund_id'    => $refund->get_id(),
				'parent_order_id'  => $eltern_id,
				'order_number'     => (string) $parent_order->get_order_number(),
				'regel'            => $regel,
				'amount_cents'     => self::refund_cents( $refund, $parent_order ),
				'date_created_gmt' => self::gmt_iso( $refund->get_date_created(), self::gmt_iso( \Saldofest\Extf\Buchungstag::von( $parent_order ) ) ),
				'order_date_gmt'   => self::gmt_iso( \Saldofest\Extf\Buchungstag::von( $parent_order ) ),
			);
			return $teile;
		}
		$refund_delta = 0;
		$grund        = null;
		$ueber_satz   = null;
		try {
			$split = self::refund_rate_split( $refund, $parent_order, $refund_delta, $grund );
			if ( null !== $split ) {
				$ueber_satz = self::ueber_anteil( $refund, $parent_order, $split );
			}
		} catch ( \Saldofest\Extf\ExtfException $typed ) {
			throw $typed;
		} catch ( \InvalidArgumentException $unreadable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- see the same catch above: a factory call, not a message.
			throw self::unreadable_amount( $parent_order, $unreadable );
		}

		/*
		 * LGP-2418-001: Jede Erstattung wurde nur gegen ihren EIGENEN Betrag
		 * geprueft. Zwei Erstattungen derselben 7-%-Position - jede fuer sich im
		 * Wert der Position - minderten zusammen das Doppelte des 7-%-Anteils der
		 * Bestellung, und beide wurden gebucht. WooCommerce prueft nur den
		 * Gesamtrest. Die Erstattung, mit der die Summe eines Satzes ueber den
		 * Anteil dieses Satzes an der Bestellung steigt, bucht nicht: R3 nennt sie
		 * mit dem Satz.
		 */
		if ( null !== $ueber_satz ) {
			$split = null;
			$grund = 'ueberschritten';
		}
		if ( null === $split ) {
			$teile['unassignable'][] = array(
				'woo_refund_id' => $refund->get_id(),
				// Befund P-3-007: die KENNUNG, nicht nur die Nummer.
				// R3 nannte die Bestellnummer und verlinkte sie nicht -
				// als einzige von sechs Regeln derselben Gestalt. Der
				// Grund stand hier: `OrderLinks::edit_url()` braucht die
				// WooCommerce-Kennung, und die reiste nicht mit. Unter
				// einem Nummernkreis-Plugin sind die beiden verschieden.
				'woo_order_id'  => $parent_order->get_id(),
				'order_number'  => $parent_order->get_order_number(),
				'amount_cents'  => self::refund_cents( $refund, $parent_order ),

				/*
				 * WARUM die Aufteilung nicht ableitbar ist (LGP-2264-001).
				 *
				 * Bis Paket 3 stand hier `parent_rates`, die Zahl der Saetze
				 * der Bestellung, und R3 waehlte danach seinen Zusatz. Ueber
				 * den Weg sagt die Zahl nichts: Eine Erstattung MIT Positionen,
				 * die nicht ihren Betrag ergeben, auf einer Bestellung mit zwei
				 * Saetzen bekam den Satz "die Bestellung enthaelt mehrere
				 * Steuersaetze" - und der Haendler suchte an der falschen
				 * Stelle. Jetzt reist der Grund selbst.
				 */
				'grund'         => (string) $grund,
				'satz'          => $ueber_satz,
			);
			return $teile;
		}

		/*
		 * LGP-0223-010: Der Rundungsausgleich steht erst hier, hinter dem Zweig, der nicht bucht. Er stand davor - und
		 * eine Erstattung, die R3 als „ueberschritten“ anhielt, legte den Cent ihrer Aufteilung trotzdem in die Liste der
		 * Rundungsausgleiche, die das Begleitblatt druckt: ein Ausgleich fuer eine Buchung, die es nicht gibt.
		 */
		if ( 0 !== $refund_delta ) {
			// Paket 3 ([821], LGP-0224-007): und er nennt den Satz, dessen Anteil den Cent bekam.
			$teile['deltas'][] = array(
				'order_number' => (string) $parent_order->get_order_number(),
				'delta'        => $refund_delta,
				'satz'         => self::ausgleich_satz( $split, $refund_delta, 'amount_cents' ),
			);
		}
		foreach ( $split as $entry ) {
			$entry['woo_refund_id'] = $refund->get_id();
			$entry['order_number']  = (string) $parent_order->get_order_number();
			// C3-3: eine Erstattung ohne eigenes Datum erbt das ihrer
			// Bestellung - nicht den Augenblick des Lesens.
			// [808]: ohne eigenes Datum der Buchungstag der Bestellung - der Monat, in dem die Erstattung jetzt gelesen wird.
			$entry['date_created_gmt'] = self::gmt_iso(
				$refund->get_date_created(),
				self::gmt_iso( \Saldofest\Extf\Buchungstag::von( $parent_order ) )
			);
			$entry['parent_order_id']  = $parent_order->get_id();
			$teile['refunds'][]        = $entry;
		}
		return $teile;
	}

	/**
	 * Wurde der Monat veroeffentlicht, nachdem `$seit` war - und vor `$bis`?
	 *
	 * Lokal zaehlt IRGENDEIN Lauf in dieser Spanne, nicht der neueste ([802]): Was in einem veroeffentlichten Lauf stand,
	 * bleibt gebucht (`blieb_gebucht()`), also steht es auch in jedem spaeteren - am neuesten gemessen, kippte die Antwort
	 * mit dem naechsten Lauf. Beim Dienst zaehlt die erste Zustellung; ohne sie, oder wenn nur eine spaetere bekannt ist,
	 * das Monatsende - frueher schliesst der Dienst keinen Monat.
	 *
	 * @param string   $period JJJJ-MM.
	 * @param int      $seit   Zeitpunkt (Unix), meist die Zahlung.
	 * @param int|null $bis    Zeitpunkt (Unix), vor dem es gewesen sein muss, meist das Verlassen (`verlassen_am()`); null ohne Grenze.
	 */
	public static function veroeffentlicht_nach( string $period, int $seit, ?int $bis = null ): bool {
		if ( ExportsRepo::veroeffentlicht_zwischen( $period, $seit, $bis ) ) {
			return true;
		}
		$ende       = self::month_bounds_utc( $period )['end']->getTimestamp();
		$rueckkanal = get_option( \Saldofest\Sync\Rueckkanal::OPTION, array() );
		foreach ( (array) ( is_array( $rueckkanal ) ? ( $rueckkanal['monate'] ?? array() ) : array() ) as $monat ) {
			if ( ! is_array( $monat ) || ( $monat['monat'] ?? null ) !== $period ) {
				continue;
			}
			if ( null !== ( $monat['hoechster_lauf'] ?? null ) || null !== ( $monat['zugestellt'] ?? null ) ) {
				$zustellung = is_array( $monat['zugestellt'] ?? null ) ? $monat['zugestellt'] : array();
				$erste      = 1 === (int) ( $zustellung['lauf'] ?? 0 ) ? strtotime( (string) ( $zustellung['am'] ?? '' ) ) : false;
				$am         = false === $erste ? $ende : $erste;
				return $seit < $ende && ( null === $bis || $am < $bis );
			}
		}
		return false;
	}

	/**
	 * Steigt mit dieser Erstattung die Summe der Erstattungen eines Satzes ueber
	 * den Anteil dieses Satzes an der Bestellung? Dann der Satz, sonst null
	 * (LGP-2418-001).
	 *
	 * Gezaehlt werden die Erstattungen der Bestellung in der Reihenfolge, in der
	 * sie entstanden sind, bis einschliesslich dieser - so bucht die erste, die
	 * im Anteil liegt, und erst die, mit der er ueberschritten wird, haelt an.
	 * Eine Erstattung, deren Aufteilung selbst nicht ableitbar ist, zaehlt nicht
	 * mit: Sie steht schon in R3. Die Grenze ist die der Rundung - ein Cent je
	 * Erstattung.
	 *
	 * @param \WC_Order_Refund                                                                            $refund     Die Erstattung.
	 * @param \WC_Order                                                                                   $bestellung Die Bestellung.
	 * @param array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein?: bool}> $split      Ihre Aufteilung.
	 */
	private static function ueber_anteil( \WC_Order_Refund $refund, \WC_Order $bestellung, array $split ): ?float {
		$anteil = array();
		$eimer  = self::tax_buckets( $bestellung );
		foreach ( $eimer['lines'] as $line ) {
			$key            = self::satz_schluessel( (float) $line['rate_percent'] );
			$anteil[ $key ] = ( $anteil[ $key ] ?? 0 ) + (int) $line['taxable_net_cents'] + (int) $line['tax_total_cents'];
		}
		// Paket 3 ([801]): Der Anteil der verkauften Mehrzweck-Gutscheine ist ein eigener - kein Satz, ein Konto.
		$anteil[ self::GUTSCHEIN_SCHLUESSEL ] = $eimer['gutschein'];
		$fruehere                             = self::fruehere_aufteilungen( $refund, $bestellung );
		$bisher                               = array();
		$zahl                                 = 1 + count( $fruehere );
		foreach ( $fruehere as $teil ) {
			foreach ( $teil as $entry ) {
				$key            = self::anteil_schluessel( $entry );
				$bisher[ $key ] = ( $bisher[ $key ] ?? 0 ) + (int) $entry['amount_cents'];
			}
		}
		foreach ( $split as $entry ) {
			$key = self::anteil_schluessel( $entry );
			if ( ( $bisher[ $key ] ?? 0 ) + (int) $entry['amount_cents'] > ( $anteil[ $key ] ?? 0 ) + self::rounding_bound( $zahl ) ) {
				return (float) $entry['rate_percent'];
			}
		}
		return null;
	}

	/**
	 * Der Schluessel, unter dem ein Teil einer Erstattung gegen den Anteil der Bestellung gezaehlt wird: sein Satz -
	 * oder, fuer einen verkauften Mehrzweck-Gutschein, der eigene Anteil der Gutscheine (Paket 3, [801]).
	 *
	 * @param array<string, mixed> $entry Ein Teil der Aufteilung.
	 */
	private static function anteil_schluessel( array $entry ): string {
		return true === ( $entry['gutschein'] ?? false ) ? self::GUTSCHEIN_SCHLUESSEL : self::satz_schluessel( (float) $entry['rate_percent'] );
	}

	/** Der Anteil der verkauften Mehrzweck-Gutscheine in `ueber_anteil()` - kein Satz, deshalb kein Zahlenschluessel. */
	private const GUTSCHEIN_SCHLUESSEL = 'gutschein';

	/**
	 * Ist `$a` vor `$b` entstanden? Nach Datum, bei gleichem Datum nach Kennung.
	 *
	 * @param \WC_Order_Refund $a Die eine Erstattung.
	 * @param \WC_Order_Refund $b Die andere.
	 */
	private static function vor( \WC_Order_Refund $a, \WC_Order_Refund $b ): bool {
		$ta = null === $a->get_date_created() ? 0 : $a->get_date_created()->getTimestamp();
		$tb = null === $b->get_date_created() ? 0 : $b->get_date_created()->getTimestamp();
		return $ta !== $tb ? $ta < $tb : $a->get_id() < $b->get_id();
	}

	/**
	 * Die Aufteilungen der Erstattungen, die vor `$refund` an derselben Bestellung entstanden - ohne die, deren Aufteilung
	 * nicht ableitbar ist (sie haelt R3 ohnehin an).
	 *
	 * Nur fruehere: Eine spaetere Erstattung aendert die Aufteilung einer Erstattung nicht, die schon in einem
	 * exportierten Monat steht.
	 *
	 * @param \WC_Order_Refund $refund     Die Erstattung.
	 * @param \WC_Order        $bestellung Ihre Bestellung.
	 * @return array<int, array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein?: bool}>>
	 */
	private static function fruehere_aufteilungen( \WC_Order_Refund $refund, \WC_Order $bestellung ): array {
		$fruehere = array_values(
			array_filter(
				$bestellung->get_refunds(),
				static fn( $andere ): bool => $andere instanceof \WC_Order_Refund && $andere->get_id() !== $refund->get_id() && self::vor( $andere, $refund )
			)
		);
		usort( $fruehere, static fn( \WC_Order_Refund $a, \WC_Order_Refund $b ): int => self::vor( $a, $b ) ? -1 : ( self::vor( $b, $a ) ? 1 : 0 ) );
		// Der Reihe nach: Jede kennt die Aufteilungen vor ihr schon - eine Aufteilung je Erstattung statt einer Kette.
		$aus = array();
		foreach ( $fruehere as $andere ) {
			$teil = self::aufteilung( $andere, $bestellung, $aus );
			if ( null !== $teil ) {
				$aus[] = $teil;
			}
		}
		return $aus;
	}

	/**
	 * Was nach frueheren Erstattungen je Satz von der Bestellung bleibt - rein (Neufund der Plugin-Reise, LGP-7040-033).
	 *
	 * Ein Satz, von dem nichts bleibt, faellt heraus. Ein erstatteter Mehrzweck-Gutschein mindert keinen Satz ([801]).
	 * Bleibt von keinem Satz etwas, gelten die Anteile der Bestellung: Dann erstattet die Erstattung mehr, als verkauft
	 * war, und `ueber_anteil()` nennt sie.
	 *
	 * @param array<string, int>                                                                                      $anteile  Satzschluessel => Bruttoanteil der Bestellung in Cent.
	 * @param array<int, array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein?: bool}>> $fruehere Aufteilungen frueherer Erstattungen (`fruehere_aufteilungen()`).
	 * @return array<string, int>
	 */
	public static function restanteile( array $anteile, array $fruehere ): array {
		$rest = $anteile;
		foreach ( $fruehere as $teil ) {
			foreach ( $teil as $entry ) {
				if ( true === ( $entry['gutschein'] ?? false ) ) {
					continue;
				}
				$schluessel = self::satz_schluessel( (float) $entry['rate_percent'] );
				if ( isset( $rest[ $schluessel ] ) ) {
					$rest[ $schluessel ] -= (int) $entry['amount_cents'];
				}
			}
		}
		// Heraus faellt nur, was die Erstattungen aufgebraucht haben; ein Anteil, der schon in der Bestellung nicht positiv
		// war, bleibt, wie er war (`nach_verhaeltnis()` entscheidet ueber ihn wie zuvor).
		$verbraucht = array_filter( $rest, static fn( int $betrag, string $schluessel ): bool => $betrag <= 0 && $anteile[ $schluessel ] > 0, ARRAY_FILTER_USE_BOTH );
		if ( count( $verbraucht ) === count( array_filter( $anteile, static fn( int $betrag ): bool => $betrag > 0 ) ) ) {
			return $anteile;
		}
		return array_diff_key( $rest, $verbraucht );
	}

	/**
	 * Refund snapshots of the period, one entry per refund and tax rate.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * @return array{refunds: array<int, array<string, mixed>>, unassignable: array<int, array<string, mixed>>, unbooked_parent: array<int, array<string, mixed>>, deltas: array<int, array{order_number: string, delta: int}>, orphaned: array<int, array<string, mixed>>, fremdwaehrung: array<int, array<string, mixed>>, datenfehler: array<int, array<string, mixed>>}
	 * @throws \Saldofest\Extf\ExtfException A typed rejection from the pipeline, unchanged.
	 * @throws \Saldofest\Extf\PipelineException When an amount is not readable (Befund A1-08).
	 */
	public static function refunds( string $period ): array {
		$bounds          = self::month_bounds_utc( $period );
		$entries         = array();
		$unassignable    = array();
		$unbooked_parent = array();
		$deltas          = array();
		$orphaned        = array();
		$fremd           = array();
		$datenfehler     = array();
		$aufnahmen       = array();
		$page            = 1;
		do {
			$refunds = wc_get_orders(
				array(
					'type'         => 'shop_order_refund',
					'status'       => 'any',
					'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
					'limit'        => 100,
					'paged'        => $page,
					// Same trap, same fix - and refunds hit it harder: a
					// batch of refunds issued in one go shares a second.
					'orderby'      => self::PAGING_ORDER,
				)
			);
			/**
			 * Befund P-8-012: `wc_get_orders()` ist im Stub als `WC_Order[]`
			 * erklaert - eine Gestalt fuer jede Abfrage. Diese hier fragt
			 * `'type' => 'shop_order_refund'` und bekommt deshalb
			 * Erstattungen; `get_amount()` und `refund_rate_split()` gibt es
			 * nur auf ihnen. Der Code wusste das, der Typ nicht - und damit
			 * war der ganze Erstattungsweg, an dem Befund [702] hing, fuer
			 * jedes Werkzeug typlos.
			 *
			 * @var \WC_Order_Refund $refund
			 */
			foreach ( $refunds as $refund ) {
				$teile = self::refund_parts( $refund, $aufnahmen );
				array_push( $entries, ...$teile['refunds'] );
				array_push( $unassignable, ...$teile['unassignable'] );
				array_push( $unbooked_parent, ...$teile['unbooked_parent'] );
				array_push( $deltas, ...$teile['deltas'] );
				array_push( $orphaned, ...$teile['orphaned'] );
				array_push( $fremd, ...$teile['fremdwaehrung'] );
				array_push( $datenfehler, ...$teile['datenfehler'] );
			}
			++$page;
			$batch_size = count( $refunds );
		} while ( 100 === $batch_size );
		// LGP-1011-014 ([808]): und die Erstattungen ohne eigenes Datum, im Monat ihrer Bestellung.
		$ohne = self::load_existing( 'shop_order_refund', self::undatierte_erstattungen( $period, 0, PHP_INT_MAX ) );
		foreach ( $ohne as $refund ) {
			if ( ! $refund instanceof \WC_Order_Refund ) {
				continue;
			}
			$teile = self::refund_parts( $refund, $aufnahmen );
			array_push( $entries, ...$teile['refunds'] );
			array_push( $unassignable, ...$teile['unassignable'] );
			array_push( $unbooked_parent, ...$teile['unbooked_parent'] );
			array_push( $deltas, ...$teile['deltas'] );
			array_push( $orphaned, ...$teile['orphaned'] );
			array_push( $fremd, ...$teile['fremdwaehrung'] );
			array_push( $datenfehler, ...$teile['datenfehler'] );
		}
		return array(
			'refunds'         => $entries,
			'unassignable'    => $unassignable,
			'unbooked_parent' => $unbooked_parent,
			'deltas'          => $deltas,
			'orphaned'        => $orphaned,
			'fremdwaehrung'   => $fremd,
			'datenfehler'     => $datenfehler,
		);
	}

	/**
	 * Erstattungen ohne eigenes Datum, deren Bestellung in diesem Monat bucht - als Kennungen, am Speicher gelesen
	 * (Paket 3, LGP-1011-014, [808]).
	 *
	 * Eine Erstattung ohne Datum lag in keinem Monat: Jede Monatsabfrage fragt nach dem Datum, und G16 behauptete, sie
	 * buche "mit dem Datum der Bestellung". Jetzt tut sie es - im Monat, in dem ihre Bestellung bucht (Buchungstag,
	 * [800]). WooCommerce selbst legt eine solche Erstattung nicht an; sie entsteht durch einen Import oder eine Hand in
	 * der Datenbank, deshalb fragt `wc_get_orders()` nach ihr gar nicht erst.
	 *
	 * @param string $period  JJJJ-MM (Berlin).
	 * @param int    $versatz Ab hier, ab 0.
	 * @param int    $anzahl  Hoechstens so viele.
	 * @return array<int, int>
	 */
	public static function undatierte_erstattungen( string $period, int $versatz, int $anzahl ): array {
		global $wpdb;
		$grenzen = self::month_bounds_utc( $period );
		$von     = $grenzen['start']->format( 'Y-m-d H:i:s' );
		$bis     = $grenzen['end']->format( 'Y-m-d H:i:s' );
		$anzahl  = max( 0, min( $anzahl, 1000000 ) );
		$hpos    = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		if ( $hpos ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce fragt nicht nach Vorgaengen ohne Datum.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT r.id FROM %i r JOIN %i p ON p.id = r.parent_order_id LEFT JOIN %i d ON d.order_id = p.id WHERE r.type = 'shop_order_refund' AND r.date_created_gmt IS NULL AND COALESCE( d.date_paid_gmt, p.date_created_gmt ) >= %s AND COALESCE( d.date_paid_gmt, p.date_created_gmt ) < %s ORDER BY r.id LIMIT %d OFFSET %d",
					$wpdb->prefix . 'wc_orders',
					$wpdb->prefix . 'wc_orders',
					$wpdb->prefix . 'wc_order_operational_data',
					$von,
					$bis,
					$anzahl,
					$versatz
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- wie oben.
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT r.ID FROM %i r JOIN %i p ON p.ID = r.post_parent LEFT JOIN %i z ON z.post_id = p.ID AND z.meta_key = '_date_paid' WHERE r.post_type = 'shop_order_refund' AND r.post_date_gmt = '0000-00-00 00:00:00' AND ( ( COALESCE( z.meta_value, '' ) <> '' AND CAST( z.meta_value AS UNSIGNED ) >= %d AND CAST( z.meta_value AS UNSIGNED ) < %d ) OR ( COALESCE( z.meta_value, '' ) = '' AND p.post_date_gmt >= %s AND p.post_date_gmt < %s ) ) ORDER BY r.ID LIMIT %d OFFSET %d",
					$wpdb->posts,
					$wpdb->posts,
					$wpdb->postmeta,
					$grenzen['start']->getTimestamp(),
					$grenzen['end']->getTimestamp(),
					$von,
					$bis,
					$anzahl,
					$versatz
				)
			);
		}
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * One page of a month's refunds, as ids: the dated ones (`date_created`) first, then the undated ones in the month
	 * of their order (`undatierte_erstattungen()`).
	 *
	 * @param string $period  JJJJ-MM (Berlin).
	 * @param int    $versatz Stelle in der ganzen Liste, ab 0.
	 * @param int    $anzahl  Hoechstens so viele.
	 * @return array{ids: array<int, int>}
	 */
	public static function erstattungs_seite( string $period, int $versatz, int $anzahl ): array {
		$spanne  = self::spanne( $period );
		$datiert = self::datierte_erstattungen( $spanne );
		$ids     = array();
		if ( $versatz < $datiert ) {
			$ids = array_map(
				'intval',
				(array) wc_get_orders(
					array(
						'type'         => 'shop_order_refund',
						'status'       => 'any',
						'date_created' => $spanne,
						'limit'        => $anzahl,
						'offset'       => $versatz,
						'orderby'      => self::PAGING_ORDER,
						'return'       => 'ids',
					)
				)
			);
		}
		$rest = $anzahl - count( $ids );
		if ( $rest > 0 ) {
			$ids = array_merge( $ids, self::undatierte_erstattungen( $period, max( 0, $versatz - $datiert ), $rest ) );
		}
		return array( 'ids' => $ids );
	}

	/**
	 * How many refunds the period holds, counted, not loaded: the dated ones and the undated ones in the month of their
	 * order - the same two lists as `erstattungs_seite()`.
	 *
	 * For the month reminder: a month with only refunds has something to book, or the refunded revenue stays in the
	 * books. A refund the batch does not book (its order never booked) still counts here; the export tab shows the
	 * exact answer once the month is computed.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 */
	public static function erstattungen_anzahl( string $period ): int {
		return self::datierte_erstattungen( self::spanne( $period ) ) + count( self::undatierte_erstattungen( $period, 0, 1000000 ) );
	}

	/**
	 * How many refunds carry a creation date in the span - counted, not loaded.
	 *
	 * @param string $spanne `spanne()` of a month.
	 */
	private static function datierte_erstattungen( string $spanne ): int {
		$gesamt = wc_get_orders(
			array(
				'type'         => 'shop_order_refund',
				'status'       => 'any',
				'date_created' => $spanne,
				'limit'        => 1,
				'paginate'     => true,
				'return'       => 'ids',
			)
		);
		return is_object( $gesamt ) ? (int) $gesamt->total : 0;
	}

	/**
	 * Number of unpaid/open orders of the period (G2: pending, on-hold,
	 * failed are informational, never booked).
	 *
	 * @param string $period YYYY-MM (Berlin).
	 */
	public static function open_count( string $period ): int {
		$bounds = self::month_bounds_utc( $period );
		// Befund M-5: gezaehlt, nicht geladen. Hier stand `'limit' => -1`
		// mit `count()` darueber - ein Shop mit Bot-Verkehr sammelt
		// `failed`-Bestellungen zu Tausenden, und sie alle als Kennungen zu
		// holen, um ihre ANZAHL zu erfahren, ist Arbeit, die WooCommerce
		// selbst billiger kann. Dieselbe Bauart wie `bookable_count()`
		// vierzig Zeilen darueber.
		$result = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array( 'pending', 'on-hold', 'failed' ),
				'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
				'limit'        => 1,
				'paginate'     => true,
				'return'       => 'ids',
			)
		);
		return is_object( $result ) ? (int) $result->total : 0;
	}

	/**
	 * Orders of the period whose status is neither booked nor named (R3-03).
	 *
	 * G2 names the orders that are open; the booking rule names the ones that
	 * are booked. Everything else - `shipped`, `abgeholt`, whatever a status
	 * plugin adds after payment - fell between the two: transmitted, stored,
	 * not booked, in no checksum, in no overview and in no finding. Both
	 * sides were consistent with each other, so nothing could go red.
	 *
	 * The two lists come from fixtures/order-statuses.json and are disjoint
	 * by construction (the generator refuses an overlap), so "neither" is a
	 * decidable question rather than a guess.
	 *
	 * Seit [806] bucht eine Bestellung in einem shop-eigenen Status, sobald sie eine Zahlung traegt (`gebuchte_status()`);
	 * gezaehlt wird hier nur noch, was keine traegt. Und ein Status, den kein aktives Plugin mehr anmeldet, ist keine
	 * Nebensache (LGP-0301-015): Bis dahin fiel er aus jeder Zaehlung, und der Export lief gruen ohne den Umsatz. Er wird
	 * jetzt am Speicher gezaehlt (`verwaiste_status()`); unbezahlte nennt G15, bezahlte haelt R25 an.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * Seit [816] dazu `anzahlung`: die Nummern der Bestellungen des Monats in einem Status einer Anzahlung (G27).
	 *
	 * @return array{count: int, sum_cents: int, labels: array<string, int>, verwaist: array{count: int, sum_cents: int, bezahlt: int, bezahlt_cents: int, status: array<string, int>}, anzahlung: array<int, string>}
	 *
	 * @throws \Saldofest\Extf\PipelineException When the total of such an order is not readable (LGP-0223-006).
	 */
	public static function unnamed_status_counts( string $period ): array {
		$eigene    = self::eigene_status();
		$labels    = array();
		$verwaist  = self::verwaiste_status( $period );
		$anzahlung = self::anzahlungen( $period );
		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$status = str_starts_with( (string) $slug, 'wc-' ) ? substr( (string) $slug, 3 ) : (string) $slug;
			if ( in_array( $status, $eigene, true ) ) {
				$labels[ $status ] = (string) $label;
			}
		}
		if ( array() === $labels ) {
			return array(
				'count'     => 0,
				'sum_cents' => 0,
				'labels'    => array(),
				'verwaist'  => $verwaist,
				'anzahlung' => $anzahlung,
			);
		}
		$bounds = self::month_bounds_utc( $period );
		$count  = 0;
		$sum    = 0;
		$found  = array();

		/*
		 * Befund M-5: geblaettert wie ueberall sonst in dieser Datei.
		 *
		 * Hier stand `'limit' => -1` OHNE `'return' => 'ids'` - also volle
		 * `WC_Order`-Objekte fuer jede Bestellung des Monats in einem
		 * shop-eigenen Status. Gebraucht werden davon zwei Werte: der Status
		 * und die Summe. Ein Shop mit einem Statusplugin und einem starken
		 * Monat legte damit seine komplette Bestellmenge als Objekte in den
		 * Speicher - und zwar in `Checklist::run()`, also auch im LAUF, wo
		 * die Schwelle `PREVIEW_LIMIT` nicht greift und die
		 * Monats-Schnappschuesse schon danebenliegen.
		 *
		 * Gezaehlt werden kann das nicht in einer Abfrage: Der Satz nennt
		 * die Summe und die Statusnamen einzeln. Also derselbe Stapelgang
		 * wie bei `orders()`, mit derselben totalen Sortierordnung
		 * (`PAGING_ORDER`) - ohne sie verliert und verdoppelt ein
		 * Stapelgang Zeilen.
		 */
		$page = 1;
		do {
			$orders = wc_get_orders(
				array(
					'type'         => 'shop_order',
					'status'       => array_keys( $labels ),
					'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
					'limit'        => 100,
					'paged'        => $page,
					'orderby'      => self::PAGING_ORDER,
				)
			);
			$orders = is_array( $orders ) ? $orders : array();
			foreach ( $orders as $order ) {
				if ( ! $order instanceof \WC_Order || null !== $order->get_date_paid() ) {
					continue; // Mit Zahlung bucht sie im Monat ihrer Zahlung ([806]).
				}
				$status = (string) $order->get_status();
				++$count;
				$sum                                   += self::total_cents( $order );
				$found[ $labels[ $status ] ?? $status ] = ( $found[ $labels[ $status ] ?? $status ] ?? 0 ) + 1;
			}
			++$page;
			$batch_size = count( $orders );
		} while ( 100 === $batch_size );
		return array(
			'count'     => $count,
			'sum_cents' => $sum,
			'labels'    => $found,
			'verwaist'  => $verwaist,
			'anzahlung' => $anzahlung,
		);
	}

	/**
	 * Die Bestellungen des Monats in einem Status einer Anzahlung - im Monat der Zahlung, ohne Zahlung im Monat der
	 * Anlage, wie die Monatsauswahl (Paket 3, [816]).
	 *
	 * Gefragt werden nur Status, die ein aktives Plugin anmeldet; ist die Erweiterung abgeschaltet, zaehlt der Speicher
	 * sie als verwaist (R25, G15).
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 * @return array<int, string> Bestellnummern.
	 */
	public static function anzahlungen( string $period ): array {
		$angemeldet = array();
		foreach ( array_keys( wc_get_order_statuses() ) as $slug ) {
			$status = str_starts_with( (string) $slug, 'wc-' ) ? substr( (string) $slug, 3 ) : (string) $slug;
			if ( in_array( $status, self::ANZAHLUNG, true ) ) {
				$angemeldet[] = $status;
			}
		}
		if ( array() === $angemeldet ) {
			return array();
		}
		$spanne  = self::spanne( $period );
		$nummern = array();
		foreach ( array( 'date_paid', 'date_created' ) as $feld ) {
			$page = 1;
			do {
				$orders = wc_get_orders(
					array(
						'type'    => 'shop_order',
						'status'  => $angemeldet,
						$feld     => $spanne,
						'limit'   => 100,
						'paged'   => $page,
						'orderby' => self::PAGING_ORDER,
					)
				);
				$orders = is_array( $orders ) ? $orders : array();
				foreach ( $orders as $order ) {
					if ( ! $order instanceof \WC_Order || ( 'date_created' === $feld && null !== $order->get_date_paid() ) ) {
						continue; // Mit Zahlung zaehlt sie im Monat der Zahlung.
					}
					$nummern[ (int) $order->get_id() ] = (string) $order->get_order_number();
				}
				++$page;
				$batch_size = count( $orders );
			} while ( 100 === $batch_size );
		}
		return array_values( $nummern );
	}

	/**
	 * Bestellungen des Monats in einem Status, den kein aktives Plugin anmeldet - am Speicher gezaehlt, weil WooCommerce
	 * sie nicht mehr herausgibt (LGP-0301-015, [806]).
	 *
	 * Wird ein Status-Plugin abgeschaltet, bleiben seine Bestellungen mit ihrem Status in der Datenbank; `wc_get_orders()`
	 * kennt den Status nicht mehr. Bezahlte zaehlen im Monat ihrer Zahlung, unbezahlte im Monat ihrer Anlage - wie die
	 * Monatsauswahl. Gelesen wird der massgebliche Speicher, wie im Abdruck.
	 *
	 * @param string $period JJJJ-MM (Berlin).
	 * @return array{count: int, sum_cents: int, bezahlt: int, bezahlt_cents: int, status: array<string, int>}
	 */
	public static function verwaiste_status( string $period ): array {
		global $wpdb;
		$bekannt = array( 'trash', 'auto-draft', 'checkout-draft', 'wc-checkout-draft', 'draft' );
		foreach ( array_keys( wc_get_order_statuses() ) as $slug ) {
			$bekannt[] = (string) $slug;
		}
		$grenzen = self::month_bounds_utc( $period );
		$von     = $grenzen['start']->format( 'Y-m-d H:i:s' );
		$bis     = $grenzen['end']->format( 'Y-m-d H:i:s' );
		$platz   = implode( ', ', array_fill( 0, count( $bekannt ), '%s' ) );
		$hpos    = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- WooCommerce gibt diese Bestellungen nicht mehr heraus; `{$platz}` sind gezaehlte Platzhalter, keine Werte.
		if ( $hpos ) {
			$zeilen = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.status AS status, COUNT(*) AS anzahl, COALESCE(SUM(o.total_amount), 0) AS summe, SUM(CASE WHEN d.date_paid_gmt IS NULL THEN 0 ELSE 1 END) AS bezahlt, COALESCE(SUM(CASE WHEN d.date_paid_gmt IS NULL THEN 0 ELSE o.total_amount END), 0) AS bezahlt_summe FROM %i o LEFT JOIN %i d ON d.order_id = o.id WHERE o.type = 'shop_order' AND o.status NOT IN ({$platz}) AND ( ( d.date_paid_gmt >= %s AND d.date_paid_gmt < %s ) OR ( d.date_paid_gmt IS NULL AND o.date_created_gmt >= %s AND o.date_created_gmt < %s ) ) GROUP BY o.status",
					array_merge( array( $wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_order_operational_data' ), $bekannt, array( $von, $bis, $von, $bis ) )
				),
				ARRAY_A
			);
		} else {
			$zeilen = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.post_status AS status, COUNT(*) AS anzahl, COALESCE(SUM(CAST(t.meta_value AS DECIMAL(20,4))), 0) AS summe, SUM(CASE WHEN COALESCE(z.meta_value, '') = '' THEN 0 ELSE 1 END) AS bezahlt, COALESCE(SUM(CASE WHEN COALESCE(z.meta_value, '') = '' THEN 0 ELSE CAST(t.meta_value AS DECIMAL(20,4)) END), 0) AS bezahlt_summe FROM %i p LEFT JOIN %i t ON t.post_id = p.ID AND t.meta_key = '_order_total' LEFT JOIN %i z ON z.post_id = p.ID AND z.meta_key = '_date_paid' WHERE p.post_type = 'shop_order' AND p.post_status NOT IN ({$platz}) AND ( ( COALESCE(z.meta_value, '') <> '' AND CAST(z.meta_value AS UNSIGNED) >= %d AND CAST(z.meta_value AS UNSIGNED) < %d ) OR ( COALESCE(z.meta_value, '') = '' AND p.post_date_gmt >= %s AND p.post_date_gmt < %s ) ) GROUP BY p.post_status",
					array_merge( array( $wpdb->posts, $wpdb->postmeta, $wpdb->postmeta ), $bekannt, array( $grenzen['start']->getTimestamp(), $grenzen['end']->getTimestamp(), $von, $bis ) )
				),
				ARRAY_A
			);
		}
		// phpcs:enable
		$aus = array(
			'count'         => 0,
			'sum_cents'     => 0,
			'bezahlt'       => 0,
			'bezahlt_cents' => 0,
			'status'        => array(),
		);
		foreach ( is_array( $zeilen ) ? $zeilen : array() as $zeile ) {
			$status                   = (string) $zeile['status'];
			$status                   = str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status;
			$aus['status'][ $status ] = (int) $zeile['anzahl'];
			$aus['count']            += (int) $zeile['anzahl'];
			$aus['sum_cents']        += Money::to_cents( $zeile['summe'] );
			$aus['bezahlt']          += (int) $zeile['bezahlt'];
			$aus['bezahlt_cents']    += Money::to_cents( $zeile['bezahlt_summe'] );
		}
		return $aus;
	}

	/**
	 * Snapshot of a single order (fixture schema of Blaupause 5.7).
	 *
	 * @param \WC_Order                                                           $order    The order.
	 * @param array{number: string|null, date: string|null, cancelled: bool}|null $rechnung Die Rechnung, wenn der Aufrufer sie schon kennt (`rechnung()`).
	 * @return array<string, mixed>
	 */
	public static function order_snapshot( \WC_Order $order, ?array $rechnung = null ): array {
		$buckets = self::tax_buckets( $order );
		$gemerkt = Anonymisierung::gemerkt( $order );
		// Befund M-3: EINE Frage je Bestellung, nicht zwei - und seit Paket 2, Schritt 6.12 (LGP-0226-025) auch fuer die
		// Uebertragung: Wer die Rechnung schon kennt, reicht sie herein.
		$invoice = $rechnung ?? self::rechnung( $order->get_id(), $order );
		// Paket 3 (LGP-7030-001, LGP-7030-011, [824]): die Leistungsart je Position aus ihrem Vermerk beim Verkauf - gelesen
		// in derselben Schleife wie die Art ihres Gutscheins, das Produkt einmal.
		$nur_leistungen = \Saldofest\Extf\Leistungsart::nur_leistungen( $buckets['leistungen'] );
		// Paket 3 (LGP-0435-004, [829]): eine fehlende Waehrungsangabe ist die Waehrung des Shops, wie WooCommerce sie zeigt.
		$waehrung = self::waehrung( (string) $order->get_currency(), array( \Saldofest\Prefill::class, 'shop_waehrung' ) );
		return array(
			'woo_order_id'         => $order->get_id(),
			'order_number'         => (string) $order->get_order_number(),
			'status'               => $order->get_status(),
			// [806]: ein shop-eigener Status mit Zahlung bucht - die reine Pipeline kennt die Status des Shops nicht.
			'status_bucht'         => self::bucht_status( $order ),
			// [808]: ohne Anlagedatum der Tag der Zahlung - jetzt waere morgen ein anderer Wert (A15-10).
			'date_created_gmt'     => self::gmt_iso( $order->get_date_created(), null === $order->get_date_paid() ? null : self::gmt_iso( $order->get_date_paid() ) ),
			// Paket 3 (LGP-0285-007, [800]): gebucht wird zum Tag der Zahlung (`Extf\Buchungstag`). Leer ohne Zahlung -
			// dann gilt der Tag der Bestellung. Bleibt im Plugin: `WireSnapshot` und `Draht` nehmen nur, was sie benennen.
			'date_paid_gmt'        => null === $order->get_date_paid() ? '' : self::gmt_iso( $order->get_date_paid() ),
			// C2-22: ohne eigenes Aenderungsdatum gilt das Anlagedatum. Mit
			// "jetzt" ging in den Fingerabdruck des Monats ein Wert ein, der
			// morgen ein anderer ist - der Monat meldete sich jeden Tag als
			// geaendert, ohne dass sich etwas geaendert hatte.
			'date_modified_gmt'    => self::gmt_iso( $order->get_date_modified(), self::gmt_iso( $order->get_date_created() ) ),
			'currency'             => $waehrung['waehrung'],
			'total_cents'          => Money::to_cents( $order->get_total() ),
			'total_tax_cents'      => Money::to_cents( $order->get_total_tax() ),
			'shipping_cents'       => Money::to_cents( $order->get_shipping_total() ),
			'shipping_tax_cents'   => Money::to_cents( $order->get_shipping_tax() ),
			'payment_method'       => (string) $order->get_payment_method(),
			'payment_method_title' => (string) $order->get_payment_method_title(),
			// Paket 3 (LGP-0431-008): Nach einer Anonymisierung stehen an Land und Kennung des Zahlungsvorgangs Platzhalter;
			// gebucht wird mit dem, was Saldofest davor festhielt (`Anonymisierung`).
			'transaction_id'       => Anonymisierung::buchungswert( (string) $order->get_transaction_id(), $gemerkt, 'transaction_id' ),
			'psp_refs'             => self::psp_refs( $order ),
			// Paket 5 (LGP-0317-004, [838]): die Gebuehr, die Stripe oder PayPal selbst in die Bestellung schreibt - nur zur
			// Auskunft auf dem Blatt des lokalen Stapels, nie gebucht und nicht auf der Leitung zum Dienst.
			'gebuehr_laut_shop'    => self::gebuehr_aus_meta(
				\Saldofest\Extf\PaymentGateways::kind( (string) $order->get_payment_method() ),
				$order->get_meta( '_stripe_fee' ),
				$order->get_meta( '_stripe_currency' ),
				$order->get_meta( '_ppcp_paypal_fees' )
			),
			'billing_country'      => Anonymisierung::buchungswert( (string) $order->get_billing_country(), $gemerkt, 'billing_country' ),
			'shipping_country'     => Anonymisierung::buchungswert( (string) $order->get_shipping_country(), $gemerkt, 'shipping_country' ),
			// Paket 3 (LGP-0286-011, [805]): das Steuergebiet - Nordirland, Monaco, die Sondergebiete -, aus Land,
			// Postleitzahl, Provinz und Ort derselben Anschrift (`EuCountries::gebiet()`). Gespeichert wird das Ergebnis,
			// nicht die Postleitzahl und nicht der Ort: Sie sind personenbezogen, und keine Regel braucht sie danach.
			'steuergebiet'         => isset( $gemerkt['steuergebiet_waren'] )
				? (string) $gemerkt[ $nur_leistungen ? 'steuergebiet_leistungen' : 'steuergebiet_waren' ]
				: self::steuergebiet( $order, $nur_leistungen ),
			// Paket 3 (LGP-0286-002, G26): ob die Rechnungsanschrift eine Firma nennt - der Name selbst bleibt im Shop.
			'firma'                => array_key_exists( 'firma', $gemerkt ) ? true === $gemerkt['firma'] : '' !== trim( (string) $order->get_billing_company() ),

			/*
			 * BEFUND P-8-033 (Restliste R-031): EIN Metafeld hier, FUENF
			 * eine Zeile tiefer - und das ist richtig so.
			 *
			 * Die Unsymmetrie sieht nach einem vergessenen Fall aus und ist
			 * keiner. `is_vat_exempt` ist WooCommerces EIGENES Feld:
			 * `WC_Customer::set_is_vat_exempt()` fuehrt es, es steht in
			 * `WC_Customer::$session_keys`, und der Checkout schreibt es an
			 * die Bestellung. Jedes Plugin, das eine Bestellung
			 * steuerbefreit stellt, geht durch diese Tuer - es gibt genau
			 * eine. Die Kaeufer-USt-IdNr. hat im Kern KEINE Heimat;
			 * deshalb, und nur deshalb, fuehrt `plugin/data/vatid-meta-keys.json`
			 * fuenf verbreitete Konventionen.
			 *
			 * Wer die Symmetrie herstellte, muesste die Felder fremder
			 * Plugins RATEN. Ein falsch geratenes Feld macht aus einem
			 * besteuerten Umsatz einen steuerfreien - der eine Fehler, den
			 * dieses Produkt nie machen darf. Die Blaupause sagt dasselbe
			 * aus der anderen Richtung (R18): „Setzen Sie in der Bestellung
			 * die Steuerbefreiung" - in WooCommerce, nicht in einem Plugin.
			 */
			'is_vat_exempt'        => 'yes' === $order->get_meta( 'is_vat_exempt' ),
			// Paket 3 (LGP-0431-008): nach einer Anonymisierung die festgehaltene - ein Plugin, das sein Feld mitloeschen
			// laesst, hinterlaesst dort „[deleted]“ (`Anonymisierung`).
			'buyer_vat_id'         => array_key_exists( 'buyer_vat_id', $gemerkt ) ? Anonymisierung::vorher( $gemerkt, 'buyer_vat_id' ) : \Saldofest\Invoice\OrderInvoiceData::buyer_vat_id( $order ),
			'leitweg_id'           => '' !== trim( (string) $order->get_meta( '_saldofest_leitweg_id' ) ) ? trim( (string) $order->get_meta( '_saldofest_leitweg_id' ) ) : null,
			'invoice_number'       => $invoice['number'],
			// Paket 3 (LGP-0400-002, [824]): das Datum der Rechnung in Belegfeld 1 - die Zeile nennt es in der Beleginfo.
			'invoice_date'         => $invoice['date'],
			'invoice_cancelled'    => $invoice['cancelled'],
			// Paket 4 (LGP-0423-005): die Stornorechnung, unter der eine Erstattung bucht. Bleibt im Plugin.
			'invoice_storno'       => $invoice['storno'],
			// Paket 4 (Zweig kundentuer, Durchsicht): Weicht die Bestellung von ihrer Rechnung ab (G44)? Bleibt im Plugin.
			'rechnung_abweichend'  => '' !== (string) $order->get_meta( \Saldofest\Invoice\Triggers::ABWEICHUNG ),
			// LGP-0295-001: ob jeder Artikel virtuell oder herunterladbar ist - dieselbe Regel wie die Rechnung
			// (`Extf\Leistungsart`). Dann ist eine 0-%-Bestellung ins Ausland keine Lieferung, sondern eine sonstige
			// Leistung, und eine OSS-Bestellung eine elektronische Dienstleistung (`LinePipeline::revenue_account()`).
			// Bleibt im Plugin: `WireSnapshot` und `Draht` nehmen nur, was sie benennen.
			'nur_leistungen'       => $nur_leistungen,
			// Paket 4 (LGP-0232-032, [835]): nur Leistungen, und eine davon virtuell, aber kein Download (G45). Bleibt im Plugin.
			'vor_ort_moeglich'     => $nur_leistungen && $buckets['vor_ort'],
			'tax_lines'            => $buckets['lines'],
			'tax_reconcile_delta'  => $buckets['delta'],
			// Paket 3 ([797] 1, [814]): G29 - wie weit die Steuer auf Versand und Gebuehren von der Aufteilung nach den
			// Warenentgelten abweicht (`nebenkosten()`), und ob Ware zu 0 % im Korb liegt. Null: sie folgt der Ware.
			'nebenkosten_cents'    => null === $buckets['nebenkosten'] ? null : $buckets['nebenkosten']['cents'],
			'nebenkosten_nullsatz' => null !== $buckets['nebenkosten'] && $buckets['nebenkosten']['nullsatz'],
			// LGP-5158-003, LGP-5105-003 ([809]): wie viele Steuerbetraege WooCommerce unabhaengig rundet - je Position,
			// Gebuehr und Versand einer, je Steuerzeile einer. So weit darf die Steuer der Zeilen von der Bestellsteuer abweichen.
			'rundungsteile'        => count( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) ) + count( $order->get_taxes() ),
			// Paket 3 (LGP-0435-001, LGP-0222-001): Steuer gegen Satz × Netto - nur im Plugin, nicht auf der Leitung.
			'tax_kontrolle'        => $buckets['kontrolle'],
		) + self::gutschein_felder( $buckets )
			// Paket 3 (LGP-0435-004, [829]): nur an einer Bestellung ohne Waehrungsangabe - fuer das Begleitblatt. Bleibt im
			// Plugin wie die Felder darueber; jede andere Momentaufnahme bleibt, wie sie war.
			+ ( $waehrung['aus_shop'] ? array( 'waehrung_aus_shop' => true ) : array() );
	}

	/**
	 * Die Gutscheine einer Bestellung im Schnappschuss (Paket 3, DECISIONS [801], LGP-5156-009, LGP-0288-003,
	 * LGP-0426-002).
	 *
	 * `gutschein_cents` - verkaufte Mehrzweck-Gutscheine ohne Steuer. Sie stehen in keinem Steuereimer; der Verkauf ist
	 * kein Umsatz (§ 3 Abs. 15 Satz 2 UStG) und bucht auf das Gutscheinkonto.
	 * `gutschein_mit_steuer` - so viele Mehrzweck-Gutscheine tragen Umsatzsteuer. Sie bleiben in ihren Eimern, und R22
	 * haelt den Monat an: still buchen darf Saldofest sie weder als Umsatz noch ohne die Steuer, die auf dem Beleg steht.
	 * `gutschein_eingeloest_cents` - so viel hat eine Geschenkkarte der Bestellung bezahlt (WooCommerce Gift Cards senkt
	 * die Bestellsumme und laesst Positionen und Steuer stehen). Bucht gegen das Gutscheinkonto.
	 *
	 * Bleiben im Plugin: `WireSnapshot` und `Draht` nehmen nur, was sie benennen.
	 *
	 * @param array{gutschein: int, gutschein_mit_steuer: int, eingeloest: int} $buckets Die Eimer der Bestellung (`tax_buckets()`).
	 * @return array{gutschein_cents: int, gutschein_mit_steuer: int, gutschein_eingeloest_cents: int}
	 */
	private static function gutschein_felder( array $buckets ): array {
		return array(
			'gutschein_cents'            => $buckets['gutschein'],
			'gutschein_mit_steuer'       => $buckets['gutschein_mit_steuer'],
			'gutschein_eingeloest_cents' => $buckets['eingeloest'],
		);
	}

	/**
	 * Ob an einer Bestellung eine eingeloeste Geschenkkarte haengt - als Bestellposition einer Art aus
	 * `data/gutschein-plugins.json` (Paket 3, LGP-0426-002).
	 *
	 * Gefragt wird die Tabelle der Bestellpositionen selbst, ohne die Klassen der Erweiterung. `get_items( 'gift_card' )`
	 * liefert ohne die Erweiterung nichts: WooCommerce 11.2.1 ordnet eine fremde Positionsart nur ueber den Filter
	 * `woocommerce_order_type_to_group` einer Gruppe zu, und `WC_Order_Factory::get_order_item()` gibt ohne Klasse
	 * `false` zurueck - ein Monat, der nach dem Deaktivieren der Erweiterung exportiert wird, saehe die Karte nicht mehr.
	 * Die Zeilen liest WooCommerce selbst so ein (`Abstract_WC_Order_Data_Store_CPT::read_items()`) und legt sie, auch
	 * beim Vorladen einer Seite, unter `order-items-{id}` in den Objektzwischenspeicher; der wird zuerst gefragt, die
	 * Abfrage ist der Rueckweg. Beide Speicherarten fuehren die Positionen in dieser Tabelle.
	 *
	 * Oeffentlich, weil die Rechnung dieselbe Frage stellt (`Invoice\OrderInvoiceData::snapshot()`): Was
	 * die Karte bezahlt hat, ist dort ein gezahlter Betrag (BT-113) - eine Erkennung fuer Buchung und Rechnung.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	public static function karte_eingeloest( \WC_Order $order ): bool {
		$id = (int) $order->get_id();
		if ( $id <= 0 ) {
			return false;
		}
		$zeilen = wp_cache_get( 'order-items-' . $id, 'orders' );
		if ( ! is_array( $zeilen ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- dieselbe Abfrage, mit der WooCommerce die Positionen liest; ohne die Klassen der Erweiterung gibt es keinen Weg ueber die CRUD-Schicht (siehe oben).
			$zeilen = $wpdb->get_results( $wpdb->prepare( "SELECT order_item_type FROM {$wpdb->prefix}woocommerce_order_items WHERE order_id = %d", $id ) );
		}
		foreach ( (array) $zeilen as $zeile ) {
			$typ = is_object( $zeile ) ? (string) ( $zeile->order_item_type ?? '' ) : '';
			if ( '' !== $typ && \Saldofest\Extf\Gutschein::ist_einloesung( $typ ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Das Steuergebiet einer Bestellung (Paket 3, LGP-0286-011, [805]).
	 *
	 * Dieselbe Regel wie `EuCountries::destination()`: die Lieferanschrift, sonst die Rechnungsanschrift - und aus
	 * DERSELBEN Anschrift Land, Postleitzahl, Provinz und Ort.
	 *
	 * @param \WC_Order $order          Die Bestellung.
	 * @param bool      $nur_leistungen Ob sie nur aus Leistungen besteht (Nordirland gilt nur fuer Waren).
	 */
	public static function steuergebiet( \WC_Order $order, bool $nur_leistungen ): string {
		return '' !== trim( (string) $order->get_shipping_country() )
			? \Saldofest\Extf\EuCountries::gebiet(
				(string) $order->get_shipping_country(),
				(string) $order->get_shipping_postcode(),
				(string) $order->get_shipping_state(),
				(string) $order->get_shipping_city(),
				$nur_leistungen
			)
			: \Saldofest\Extf\EuCountries::gebiet(
				(string) $order->get_billing_country(),
				(string) $order->get_billing_postcode(),
				(string) $order->get_billing_state(),
				(string) $order->get_billing_city(),
				$nur_leistungen
			);
	}

	/**
	 * Wessen Steuer ein Satz ist - das Land aus der Steuertabelle von WooCommerce.
	 *
	 * Die Zeile der Tabelle wird einmal je Satz und Anfrage gelesen; ein Shop hat wenige Saetze, ein Monat viele
	 * Bestellungen. Die Rechnung fragt dasselbe (`Invoice\OrderInvoiceData::snapshot()`), damit sie die Steuer eines
	 * Satzes so nennt, wie die Buchung sie liest.
	 *
	 * @param \WC_Order_Item_Tax $tax_item Die Steuerzeile der Bestellung.
	 */
	public static function steuerland( \WC_Order_Item_Tax $tax_item ): string {
		static $zeilen  = array();
		static $laender = null;
		$rate_id        = (int) $tax_item->get_rate_id();
		if ( ! array_key_exists( $rate_id, $zeilen ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- dieselbe Zeile, die `WC_Tax::get_rate_code()` liest; zwischengespeichert in `$zeilen`.
			$zeile              = $wpdb->get_row( $wpdb->prepare( "SELECT tax_rate_country, tax_rate_state, tax_rate_name, tax_rate_priority FROM {$wpdb->prefix}woocommerce_tax_rates WHERE tax_rate_id = %d", $rate_id ) );
			$zeilen[ $rate_id ] = is_object( $zeile )
				? array(
					'country'  => (string) $zeile->tax_rate_country,
					'state'    => (string) $zeile->tax_rate_state,
					'name'     => (string) $zeile->tax_rate_name,
					'priority' => (int) $zeile->tax_rate_priority,
				)
				: null;
		}
		if ( null === $laender ) {
			$laender = function_exists( 'WC' ) && is_object( WC()->countries ) ? array_keys( WC()->countries->get_countries() ) : array();
		}
		return \Saldofest\Extf\Steuerland::bestimmen( (string) $tax_item->get_rate_code(), $zeilen[ $rate_id ], $laender );
	}

	/**
	 * Die beiden Rechnungsfelder eines Schnappschusses - aus EINER Abfrage.
	 *
	 * BEFUND M-3: HIER STANDEN ZWEI HILFEN, UND JEDE HOLTE SICH IHRE ANTWORT
	 * SELBST. `invoice_number()` fuhr `for_order()`, `invoice_cancelled()`
	 * fuhr `invoice_withdrawn()`, das wieder `for_order()` fuhr - dieselbe
	 * Abfrage, dieselben Zeilen, zweimal je Bestellung, und `SELECT *` holt
	 * dabei `validation_report_json` (longtext) mit, das an dieser Stelle
	 * niemand liest. Ein Monat mit zehntausend Bestellungen kostete damit
	 * zwanzigtausend Abfragen statt zehntausend - in einem Lauf, dem
	 * Blaupause 8.2 zehn Sekunden gibt, und auf einem Hoster, dessen
	 * Datenbank auf einem anderen Rechner steht.
	 *
	 * Beide Antworten stecken im selben Zeilensatz, und die Regeln dafuer
	 * sind schon rein: `in_force()` und `cancelled_ids()` verlangen
	 * ausdruecklich den VOLLSTAENDIGEN Satz einer Bestellung. Also wird er
	 * einmal geholt und zweimal gelesen.
	 *
	 * Die beiden Regeln selbst sind unveraendert (Befund A1-18): Belegfeld 1
	 * traegt die Rechnung IN KRAFT, nicht die neueste Zeile; und
	 * „zurueckgezogen" heisst, es gab eine und keine ist in Kraft - dann
	 * bucht die Bestellung unter ihrer Bestellnummer, und das Begleitblatt
	 * sagt der Kanzlei, warum.
	 *
	 * Paket 2, Schritt 6.12 (LGP-0226-025): Die Uebertragung (`OrderPush`) hatte eine eigene Kopie derselben Regel fuer
	 * Nummer und Datum - zwei Abfragen je Bestellung, und wer die Regel an einer Stelle aenderte, aenderte, was der Export
	 * in Belegfeld 1 schreibt, aber nicht, was der Dienst bekam. Jetzt gibt es diese eine, mit dem Datum dazu.
	 *
	 * @param int            $order_id Order id.
	 * @param \WC_Order|null $order Die Bestellung, wenn der Aufrufer sie hat - fuer die Nummer eines fremden Rechnungs-Plugins
	 *                             (Paket 4, LGP-5055-007).
	 * Paket 4 (LGP-0423-005): und, wenn keine Rechnung mehr in Kraft ist, die neueste Stornorechnung (`storno`). Sie ist
	 * der Beleg der Erstattung (§ 17 UStG) - die Erstattungszeile bucht unter ihr und verlinkt ihr Bild
	 * (`LinePipeline::mit_erstattungsbeleg()`, `Monatsstand\Zusammenfuehrung`).
	 *
	 * @return array{number: string|null, date: string|null, cancelled: bool, storno: array{id: int, number: string, date: string}|null}
	 */
	public static function rechnung( int $order_id, ?\WC_Order $order = null ): array {
		// LGP-0334-006: Gefragt wird, ob zur Bestellung eine Rechnung IN KRAFT ist - nicht, ob die Rechnungsstellung
		// heute eingeschaltet ist. Wer sie abschaltete, verlor in jedem spaeteren Stapel die Rechnungsnummern und
		// Belegbilder aller schon ausgestellten Rechnungen: Ein Wiederholungslauf trug Bestellnummern in Belegfeld 1,
		// ohne Beleglink und ohne ein Wort. Nur ein Shop, der nie eine ausgestellt hat, faellt hier gleich durch.
		if ( ! \Saldofest\Invoice\InvoiceSettings::active() && ! \Saldofest\Invoice\InvoicesRepo::gibt_es_welche() ) {
			return array(
				'number'    => null !== $order ? FremdeRechnung::nummer( $order ) : null,
				'date'      => null,
				'cancelled' => false,
				'storno'    => null,
			);
		}
		$documents = \Saldofest\Invoice\InvoicesRepo::for_order( $order_id );
		$in_force  = \Saldofest\Invoice\InvoicesRepo::in_force( $documents );
		// Paket 4 (LGP-5055-007): keine eigene Rechnung, aber die eines anderen Plugins - dann deren Nummer.
		if ( null === $in_force && array() === $documents && null !== $order ) {
			$fremd = FremdeRechnung::nummer( $order );
			if ( null !== $fremd ) {
				return array(
					'number'    => $fremd,
					'date'      => null,
					'cancelled' => false,
					'storno'    => null,
				);
			}
		}
		// Paket 4 (LGP-0423-005, [833]): Ist keine Rechnung in Kraft, bleibt die stornierte der Beleg des Verkaufs - sie
		// wies ihn aus, als er gebucht wurde (GoBD Rz. 61 ff.). Bis hierher buchte die Bestellung dann unter ihrer
		// Bestellnummer: Ein Storno im April veraenderte den exportierten Maerz, und ein neuer Lauf loeste die Buchung von
		// ihrem Beleg. Der Storno ist ein Ereignis seines eigenen Monats; er ist der Beleg der Erstattung (`storno`).
		$beleg = $in_force ?? self::stornierte_rechnung( $documents );
		return array(
			'number'    => null === $beleg ? null : (string) $beleg['number'],
			'date'      => null === $beleg ? null : (string) $beleg['issue_date'],
			'cancelled' => null === $in_force
				&& array() !== \Saldofest\Invoice\InvoicesRepo::cancelled_ids( $documents ),
			'storno'    => null === $in_force ? self::storno_beleg( $documents ) : null,
		);
	}

	/**
	 * Die neueste stornierte Rechnung einer Bestellung, ohne Nachfolgerin - oder null (Paket 4, LGP-0423-005). Rein,
	 * ueber die Zeilen EINER Bestellung, neueste zuerst; der Aufrufer fragt `in_force()` vorher.
	 *
	 * @param array<int, array<string, mixed>> $documents Belege der Bestellung.
	 * @return array<string, mixed>|null
	 */
	public static function stornierte_rechnung( array $documents ): ?array {
		foreach ( $documents as $document ) {
			if ( \Saldofest\Invoice\InvoicesRepo::TYPE_INVOICE === ( $document['type'] ?? '' ) ) {
				return $document;
			}
		}
		return null;
	}

	/**
	 * Die neueste Stornorechnung einer Bestellung - oder null. Rein, ueber die Zeilen EINER Bestellung, neueste zuerst
	 * (Paket 4, LGP-0423-005).
	 *
	 * @param array<int, array<string, mixed>> $documents Belege der Bestellung.
	 * @return array{id: int, number: string, date: string}|null
	 */
	public static function storno_beleg( array $documents ): ?array {
		foreach ( $documents as $document ) {
			if ( \Saldofest\Invoice\InvoicesRepo::TYPE_CANCELLATION === ( $document['type'] ?? '' ) && '' !== (string) ( $document['number'] ?? '' ) ) {
				return array(
					'id'     => (int) ( $document['id'] ?? 0 ),
					'number' => (string) $document['number'],
					'date'   => (string) ( $document['issue_date'] ?? '' ),
				);
			}
		}
		return null;
	}

	/**
	 * Per-rate tax buckets of an order: tax totals from the order-level tax
	 * items (authoritative Woo values), nets derived from the items and
	 * reconciled against the order total.
	 *
	 * BEFUND P-8-034 (Restliste R-152): Diese Methode war `private static`
	 * und nahm eine `\WC_Order` - damit war die ganze Rechnung darunter aus
	 * der puren Probenstrecke nicht erreichbar, und ein Versand mit eigenem
	 * Steuersatz hatte bis zum 21.09.2026 keine einzige Probe. Sie ist
	 * jetzt nur noch das LESEN; die Rechnung steht in `buckets_from()`.
	 * Dieselbe Naht wie `Issuer::billing_block()` gegen `not_billable()`
	 * (Muster M-4).
	 *
	 * Die Versandsteuer kommt bei WooCommerce aus einer eigenen Spalte
	 * (`get_shipping_tax_total()`) und wird je Satz zur Positionssteuer
	 * addiert; das Netto des Versands liefert die Versandposition selbst,
	 * die in der Klammer unten steht.
	 *
	 * Paket 3 (DECISIONS [801]): Jede Position traegt die Art ihres Gutscheins (`Extf\Gutschein`), und die Bestellung
	 * sagt, ob eine Geschenkkarte an ihr haengt (`karte_eingeloest()`) - was daraus folgt, entscheidet `buckets_from()`.
	 *
	 * Paket 3 (LGP-7030-011, [824]): Dieselbe Schleife liest je Artikel auch, ob er eine Leistung ist (`leistungen`) - aus
	 * dem Vermerk der Position, und nur ohne ihn aus dem Produkt, das fuer die Gutscheinart ohnehin geladen ist. Bis dahin
	 * lud `nur_leistungen()` jedes Produkt ein zweites Mal.
	 *
	 * @param \WC_Order $order The order.
	 * @return array{lines: array<int, array<string, mixed>>, delta: int, kontrolle: array<int, array<string, mixed>>, gutschein: int, gutschein_mit_steuer: int, eingeloest: int, nebenkosten: array{cents: int, nullsatz: bool}|null, leistungen: array<int, bool>, vor_ort: bool}
	 */
	private static function tax_buckets( \WC_Order $order ): array {
		$rate_percent = array();
		$tax_cents    = array();
		$rate_country = array();
		foreach ( $order->get_taxes() as $tax_item ) {
			$rate_id                  = (int) $tax_item->get_rate_id();
			$rate_percent[ $rate_id ] = self::rate_percent( (float) $tax_item->get_rate_percent() );
			$tax_cents[ $rate_id ]    = Money::to_cents( $tax_item->get_tax_total() )
				+ Money::to_cents( $tax_item->get_shipping_tax_total() );
			// Paket 3 (LGP-0205-001, [805]): wessen Steuer der Satz ist.
			$rate_country[ $rate_id ] = self::steuerland( $tax_item );
		}

		$items      = array();
		$leistungen = array();
		$vor_ort    = false;
		/**
		 * Befund P-8-013: `get_items()` ist als `WC_Order_Item[]` erklaert -
		 * die Basisklasse, die weder `get_total()` noch `get_taxes()` fuehrt.
		 * Beide stehen erst auf den drei Unterklassen, die die Klammer oben
		 * holt. Die Warnung steckt in derselben Klammer: Wer dort 'coupon'
		 * ergaenzt, bekommt ein `WC_Order_Item_Coupon` - und das hat
		 * `get_taxes()` nicht. Ab hier sagt das jeder Pruefer, statt es dem
		 * Haendler im Export zu zeigen.
		 *
		 * @var \WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $item
		 */
		foreach ( $order->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$item_taxes = $item->get_taxes();
			$applied    = array();
			foreach ( ( $item_taxes['total'] ?? array() ) as $rate_id => $amount ) {
				if ( '' !== (string) $amount ) {
					$applied[ (int) $rate_id ] = Money::to_scaled( $amount, Money::SUBCENT_SCALE );
				}
			}
			$produkt  = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			$leistung = false;
			if ( $item instanceof \WC_Order_Item_Product ) {
				$leistung     = \Saldofest\Extf\Leistungsart::der_position( (string) $item->get_meta( \Saldofest\Extf\Leistungsart::VERMERK ), $produkt );
				$leistungen[] = $leistung;
				// Paket 4 (LGP-0232-032, [835]): virtuell, aber kein Download - vielleicht eine Leistung vor Ort (G45).
				$vor_ort = $vor_ort || ( $leistung && \Saldofest\Extf\Leistungsart::vor_ort_moeglich( $produkt ) );
			}
			$items[] = array(
				// Paket 4 (LGP-0400-001): fuer den Anteil der Leistungen je Satz (`leistung_net_cents`).
				'leistung'   => $leistung,
				'net_scaled' => Money::to_scaled( $item->get_total(), Money::SUBCENT_SCALE ),
				'applied'    => $applied,
				// Paket 3 ([801]): verkauft diese Position einen Gutschein? Versand und Gebuehren nie.
				'gutschein'  => $item instanceof \WC_Order_Item_Product ? \Saldofest\Extf\Gutschein::art_des_produkts( $produkt ) : null,
				// Paket 3 (LGP-0223-003): eine Gebuehr besteuert WooCommerce anders als eine Ware.
				'art'        => $item->get_type(),
			);
		}

		return self::buckets_from(
			$rate_percent,
			$tax_cents,
			$items,
			Money::to_cents( $order->get_total() ),
			Money::to_cents( $order->get_total_tax() ),
			(bool) $order->get_prices_include_tax(),
			self::karte_eingeloest( $order ),
			$rate_country
		) + array(
			'leistungen' => $leistungen,
			'vor_ort'    => $vor_ort,
		);
	}

	/**
	 * Die Regel selbst, auf Zahlen - rein, damit eine Probe sie erreicht
	 * (Befund P-8-034).
	 *
	 * Die Steuerbetraege stammen aus den Steuerzeilen der Bestellung und
	 * sind massgeblich; die Nettobetraege werden aus den Positionen
	 * abgeleitet und gegen die Bestellsumme abgeglichen.
	 *
	 * Paket 3 (DECISIONS [801]) - zwei Arten Gutschein, zwei Wege:
	 *
	 * - **Verkauf eines Mehrzweck-Gutscheins.** Eine Position mit `gutschein = mehrzweck`, auf der keine Steuer liegt,
	 *   steht in keinem Eimer: Ihr Verkauf ist kein Umsatz (§ 3 Abs. 15 Satz 2 UStG), sie bucht als
	 *   `gutschein` auf das Gutscheinkonto. Die Bestellsumme, gegen die die Eimer abgeglichen werden, sinkt um
	 *   genau sie - so bleibt R15 genau. Traegt sie Steuer, bleibt sie in ihrem Eimer und wird gezaehlt
	 *   (`gutschein_mit_steuer`); R22 haelt den Monat an. Ein Einzweck-Gutschein ist Umsatz und bucht wie jede
	 *   Ware.
	 * - **Einloesung einer Geschenkkarte** (`$karte_eingeloest`, WooCommerce Gift Cards): Die Erweiterung senkt die
	 *   Bestellsumme und laesst Positionen und Steuer stehen. Ergeben die Eimer MEHR als die Bestellsumme, und mehr,
	 *   als Rundung erklaeren kann, ist die Differenz mit der Karte bezahlt (`eingeloest`) - kein Rundungsausgleich,
	 *   und R15 schweigt, weil sein Ziel um sie steigt. Ohne Karte bleibt R15, wie es war.
	 *
	 * @param array<int, float>                                                                               $rate_percent rate_id => Steuersatz in Prozent.
	 * @param array<int, int>                                                                                 $tax_cents    rate_id => Steuer in Cent, Positionen UND Versand.
	 * @param array<int, array{net_scaled: int, applied: array<int, int>, gutschein?: ?string, art?: string}> $items Positionen mit Netto, den auf sie angewandten Saetzen, der Art ihres Gutscheins (`Extf\Gutschein`) und ihrer Art (line_item, fee, shipping).
	 * @param int                                                                                             $order_total  Bruttosumme der Bestellung in Cent.
	 * @param int                                                                                             $order_tax    Steuersumme der Bestellung in Cent.
	 * @param bool                                                                                            $preise_inkl_steuer Ob die Preise der Bestellung die Steuer enthalten (LGP-5158-001).
	 * @param bool                                                                                            $karte_eingeloest   Ob eine Geschenkkarte an der Bestellung haengt (LGP-0426-002).
	 * @param array<int, string>                                                                              $rate_country       rate_id => Land des Satzes (`Extf\Steuerland`, Paket 3, [805]); ein Eimer traegt es als `rate_country`.
	 * @return array{lines: array<int, array<string, mixed>>, delta: int, kontrolle: array<int, array<string, mixed>>, gutschein: int, gutschein_mit_steuer: int, eingeloest: int, nebenkosten: array{cents: int, nullsatz: bool}|null}
	 */
	public static function buckets_from( array $rate_percent, array $tax_cents, array $items, int $order_total, int $order_tax, bool $preise_inkl_steuer = false, bool $karte_eingeloest = false, array $rate_country = array() ): array {
		/**
		 * Befund A1-07: an order that reports tax but carries no tax rows is
		 * not a zero-rated order, it is a broken one.
		 *
		 * Inventing a 0 % bucket over its gross is what made R14 unreachable:
		 * the rule asks for an EMPTY breakdown, and this function never
		 * produced one - the fallback below built a bucket, and the delta
		 * step then pushed the entire tax into it. A 119,00 EUR order with
		 * 19 % tax and no tax rows was booked as 0 % revenue, and the revenue
		 * invariant stayed green because the SUM was right. An empty
		 * breakdown is the honest answer, and R14 names the order.
		 */
		if ( array() === $rate_percent && 0 !== $order_tax ) {
			return array(
				'lines'                => array(),
				'delta'                => 0,
				'kontrolle'            => array(),
				'gutschein'            => 0,
				'gutschein_mit_steuer' => 0,
				'eingeloest'           => 0,
				'nebenkosten'          => null,
			);
		}

		// Befund R3-07: the item nets are summed BEFORE they are rounded.
		// Rounding each of them to a cent first made the sum of the buckets
		// differ from the order by one cent per item - ten items of 0,105 EUR
		// are 1,05 EUR, ten times 11 cents are 1,10 EUR - while the bound
		// below allows one cent per BUCKET. R15 then blocked a healthy month
		// and named the wrong cause. Summed at sub-cent scale and rounded
		// once per bucket, DECISIONS [209] holds again by construction.
		$net_scaled       = array_fill_keys( array_keys( $rate_percent ), 0 );
		$leistung_scaled  = array_fill_keys( array_keys( $rate_percent ), 0 );
		$untaxed_scaled   = 0;
		$gutschein_scaled = 0;
		$mit_steuer       = 0;
		// Was eine negative Gebuehr unversteuert laesst, und was davon unversteuerte
		// Ware ist (ohne Gutscheine) - verteilt wird erst nach allen Positionen.
		$rabatt_rest  = 0;
		$untaxed_ware = 0;
		$positionen   = array_fill_keys( array_keys( $rate_percent ), 0 );
		foreach ( $items as $item ) {
			$item_net = (int) $item['net_scaled'];
			$applied  = array();
			foreach ( (array) $item['applied'] as $rate_id => $amount ) {
				if ( isset( $net_scaled[ (int) $rate_id ] ) ) {
					$applied[ (int) $rate_id ] = (int) $amount;
				}
			}
			if ( \Saldofest\Extf\Gutschein::MEHRZWECK === ( $item['gutschein'] ?? null ) ) {
				// Paket 3 ([801]): Ein Mehrzweck-Gutschein ohne Steuer ist kein Umsatz - er verlaesst die Eimer. Eine
				// "0" in einer Steuerspalte ist keine Steuer; erst ein Betrag ist eine.
				if ( array() === array_filter( $applied, static fn( int $steuer ): bool => 0 !== $steuer ) ) {
					$gutschein_scaled += $item_net;
					continue;
				}
				++$mit_steuer;
			}
			if ( array() === $applied ) {
				$untaxed_scaled += $item_net;
				if ( $item_net > 0 ) {
					$untaxed_ware += $item_net;
				}
				continue;
			}

			/*
			 * LGP-5158-001: Bei Preisen inkl. Steuer und Rundung je Position
			 * speichert WooCommerce das Netto ungerundet (8,394958 fuer 9,99 EUR)
			 * und die Steuer gerundet (1,60). Je Satz zusammengezaehlt lag jede
			 * Position bis zu einem halben Cent neben ihrem Preis, und der Umsatz
			 * wanderte zwischen den Saetzen - 64,95 / 13,46 EUR gebucht, 64,92 /
			 * 13,49 EUR bezahlt und auf der eigenen Rechnung. Das Netto einer
			 * solchen Position wird deshalb auf den Cent gerundet, wie die Rechnung
			 * es tut: Netto + Steuer = Preis. Erkannt an den DATEN, nicht an der
			 * heutigen Einstellung: Eine auf den Cent gerundete Positionssteuer ist
			 * Rundung je Position; bei "auf Zwischensumme runden" ist sie
			 * ungerundet, und dann bleibt die Summe vor dem Runden ([384]).
			 */
			$cent = (int) ( 10 ** ( Money::SUBCENT_SCALE - 2 ) );
			if ( $preise_inkl_steuer && array() === array_filter( $applied, static fn( int $steuer ): bool => 0 !== $steuer % $cent ) ) {
				$item_net = Money::scaled_to_cents( $item_net, Money::SUBCENT_SCALE ) * $cent;
			}
			foreach ( array_keys( $applied ) as $rate_id ) {
				++$positionen[ $rate_id ];
			}
			if ( 'fee' === ( $item['art'] ?? null ) && $item_net < 0 ) {
				$rabatt = self::rabatt_anteile( $applied, $rate_percent, $item_net );
				if ( null !== $rabatt ) {
					foreach ( $rabatt['saetze'] as $rate_id => $share ) {
						$net_scaled[ $rate_id ] += $share;
					}
					$rabatt_rest += $rabatt['rest'];
					continue;
				}
			}
			if ( 1 === count( $applied ) ) {
				$net_scaled[ (int) array_key_first( $applied ) ] += $item_net;
				if ( true === ( $item['leistung'] ?? false ) ) {
					$leistung_scaled[ (int) array_key_first( $applied ) ] += $item_net;
				}
				continue;
			}
			// Befund A1-10: with several applied rates the WHOLE net used to
			// go to the first one. The second rate then carried tax without a
			// base, and that pure tax amount was booked as revenue on its
			// account - silently, because the order sum still added up.
			foreach ( self::split_by_tax( $applied, $rate_percent, $item_net ) as $rate_id => $share ) {
				$net_scaled[ $rate_id ] += $share;
				if ( true === ( $item['leistung'] ?? false ) ) {
					$leistung_scaled[ $rate_id ] += $share;
				}
			}
		}

		/*
		 * Den unversteuerten Anteil einer negativen Gebuehr tragen die unversteuerten
		 * Positionen des Korbs, wie WooCommerce ihn verteilt hat - und dazu gehoert ein Mehrzweck-Gutschein, der die
		 * Eimer verlassen hat. Er bekam bisher nichts: Der Rest stand allein im 0-%-Eimer, bei einer Karte als einziger
		 * unversteuerter Position negativ (-10,00 €), und R16 nahm die stimmige Bestellung aus dem Stapel. Geteilt wird
		 * nach den Betraegen; vereinnahmt fuer den Gutschein ist dann, was die Kundin fuer ihn bezahlt hat.
		 */
		if ( 0 !== $rabatt_rest && $gutschein_scaled > 0 ) {
			$auf_gutschein     = (int) TextRules::round_half_away_from_zero( $rabatt_rest * $gutschein_scaled / ( $gutschein_scaled + $untaxed_ware ) );
			$gutschein_scaled += $auf_gutschein;
			$rabatt_rest      -= $auf_gutschein;
		}
		$untaxed_scaled += $rabatt_rest;

		$lines = array();
		foreach ( $rate_percent as $rate_id => $percent ) {
			$line = array(
				'rate_percent'      => $percent,
				'tax_total_cents'   => $tax_cents[ $rate_id ],
				'taxable_net_cents' => Money::scaled_to_cents( $net_scaled[ $rate_id ], Money::SUBCENT_SCALE ),
			);
			// Paket 3 ([805]): wessen Steuer - nur, wenn der Leser es weiss; ein Eimer ohne Land rechnet wie bisher.
			if ( array_key_exists( $rate_id, $rate_country ) ) {
				$line['rate_country'] = $rate_country[ $rate_id ];
			}
			// Paket 4 (LGP-0400-001): wie viel vom Netto dieses Satzes auf Leistungen (virtuell oder herunterladbar)
			// entfaellt - nur, wenn es welche gibt; eine Bestellung nur aus Ware bleibt, wie sie war.
			if ( $leistung_scaled[ $rate_id ] > 0 ) {
				$line['leistung_net_cents'] = Money::scaled_to_cents( $leistung_scaled[ $rate_id ], Money::SUBCENT_SCALE );
			}
			$lines[] = $line;
		}
		if ( 0 !== $untaxed_scaled ) {
			$lines[] = array(
				'rate_percent'      => 0.0,
				'tax_total_cents'   => 0,
				'taxable_net_cents' => Money::scaled_to_cents( $untaxed_scaled, Money::SUBCENT_SCALE ),
			);
		}
		// Paket 3 ([801]): Das Ziel der Eimer ist die Bestellsumme OHNE die verkauften Mehrzweck-Gutscheine - die
		// buchen auf ihr eigenes Konto, nicht als Umsatz.
		$gutschein = Money::scaled_to_cents( $gutschein_scaled, Money::SUBCENT_SCALE );
		$ziel      = $order_total - $gutschein;
		// VAT-exempt orders without any tax rows: one 0 % bucket over the
		// total. Reachable only when the order reports no tax either - the
		// branch above returns before this one (Befund A1-07). Eine
		// Bestellung, die nur Mehrzweck-Gutscheine verkauft, hat keinen Umsatz
		// und damit keinen Eimer - ein 0-%-Eimer ueber null Euro waere fuer G10
		// eine inlaendische Nullsatzposition, die es nicht gibt.
		if ( array() === $lines && ! ( 0 === $ziel && 0 !== $gutschein ) ) {
			$lines[] = array(
				'rate_percent'      => 0.0,
				'tax_total_cents'   => 0,
				'taxable_net_cents' => $ziel,
			);
		}

		// Reconcile: Sum(bucket net+tax) must equal the order total; a
		// rounding delta is assigned to the largest bucket and disclosed
		// (DECISIONS #13). The order total is the authoritative Woo value.
		//
		// Befund A1-07, second half: [13] says ROUNDING delta, and rounding
		// of k independently rounded values cannot exceed k cents. Beyond
		// that the order is broken, not rounded - and absorbing it silently
		// is how a whole tax amount disappeared into a bucket. Out of bounds
		// the buckets stay as derived; the sum then no longer matches the
		// order, which is exactly what R15 reads - on BOTH sides, because
		// both hold the same three numbers.
		$sum = 0;
		foreach ( $lines as $line ) {
			$sum += $line['taxable_net_cents'] + $line['tax_total_cents'];
		}
		$delta      = $ziel - $sum;
		$eingeloest = 0;
		// LGP-0426-002: Mit einer Geschenkkarte ergeben die Eimer mehr als die Bestellsumme - genau um das, was die Karte
		// bezahlt hat. Erst jenseits der Rundungsgrenze; darunter ist es Rundung wie bei jeder Bestellung.
		if ( $karte_eingeloest && $delta < 0 && -$delta > self::rounding_bound( count( $lines ) ) ) {
			$eingeloest = -$delta;
			$delta      = 0;
		}
		if ( 0 !== $delta && abs( $delta ) <= self::rounding_bound( count( $lines ) ) ) {
			$largest = 0;
			foreach ( $lines as $i => $line ) {
				if ( $line['taxable_net_cents'] > $lines[ $largest ]['taxable_net_cents'] ) {
					$largest = $i;
				}
			}
			$lines[ $largest ]['taxable_net_cents'] += $delta;
		}
		return array(
			'lines'                => $lines,
			'delta'                => $delta,
			'kontrolle'            => self::kontrolle( $rate_percent, $tax_cents, $net_scaled, $positionen ),
			'gutschein'            => $gutschein,
			'gutschein_mit_steuer' => $mit_steuer,
			'eingeloest'           => $eingeloest,
			'nebenkosten'          => self::nebenkosten( $items, $rate_percent ),
		);
	}

	/**
	 * G29 als Rechnung: Folgt die Steuer auf Versand und Gebuehren den Saetzen der Ware?
	 *
	 * Versand und Zuschlaege sind unselbstaendige Nebenleistungen und teilen das Schicksal der Ware (UStAE 3.10 Abs. 5);
	 * liegt Ware zu mehreren Saetzen im Korb, sind sie den unterschiedlich besteuerten Waren zuzuordnen, nach geeigneten
	 * Merkmalen, z. B. nach dem Verhaeltnis der Werte oder Gewichte (UStAE 14.5 Abs. 21 Satz 2 und 3; marktueblich
	 * Germanized „anteilig“). WooCommerce besteuert den Versand mit einem Satz - meist dem Regelsatz -, eine
	 * Geschenkverpackung zu 19 % liegt beim Buch zu 7 %. Saldofest rechnet nicht um: Gebucht wird, was WooCommerce
	 * besteuert und die Rechnung ausweist - Saldofest entscheidet kein Steuerrecht. Es schaetzt die Abweichung nach
	 * Werten und sagt sie - gelb, je Monat zusammengefasst.
	 *
	 * Geschaetzt wird je Versand- und Gebuehrenzeile mit HOECHSTENS einem Satz und positivem Netto: die Steuer zu ihrem
	 * Satz gegen die Steuer, die sich nach dem Verhaeltnis der Warenentgelte (Netto je Satz, unversteuerte Ware als 0 %)
	 * ergaebe. Eine schon mehrsaetzige Zeile ist aufgeteilt und wird nie gemeldet; eine negative Gebuehr verteilt
	 * WooCommerce selbst (LGP-0223-003). Eine Bestellung ohne Ware hat keinen Massstab und meldet nichts. Ein Mehrzweck-
	 * Gutschein ist keine Ware ([801]). `cents` > 0: gebucht ist mehr Steuer, als die Aufteilung ergaebe.
	 *
	 * @param array<int, array{net_scaled: int, applied: array<int, int>, gutschein?: ?string, art?: string}> $items        Positionen der Bestellung.
	 * @param array<int, float>                                                                               $rate_percent rate_id => Satz.
	 * @return array{cents: int, nullsatz: bool}|null
	 */
	public static function nebenkosten( array $items, array $rate_percent ): ?array {
		$satz = static function ( array $applied ) use ( $rate_percent ): ?float {
			$mit_steuer = array_keys( array_filter( $applied, static fn( int $steuer ): bool => 0 !== $steuer ) );
			if ( count( $mit_steuer ) > 1 ) {
				return null;
			}
			return array() === $mit_steuer ? 0.0 : (float) ( $rate_percent[ (int) $mit_steuer[0] ] ?? 0.0 );
		};
		$ware = array();
		foreach ( $items as $item ) {
			if ( 'line_item' !== ( $item['art'] ?? 'line_item' ) || \Saldofest\Extf\Gutschein::MEHRZWECK === ( $item['gutschein'] ?? null ) || (int) $item['net_scaled'] <= 0 ) {
				continue;
			}
			$prozent = $satz( (array) $item['applied'] );
			if ( null === $prozent ) {
				continue;
			}
			$schluessel          = sprintf( '%.4f', $prozent );
			$ware[ $schluessel ] = ( $ware[ $schluessel ] ?? 0 ) + (int) $item['net_scaled'];
		}
		$summe = array_sum( $ware );
		if ( $summe <= 0 ) {
			return null;
		}
		$abweichung = 0.0;
		foreach ( $items as $item ) {
			$art = $item['art'] ?? 'line_item';
			$net = (int) $item['net_scaled'];
			if ( ( 'shipping' !== $art && 'fee' !== $art ) || $net <= 0 ) {
				continue;
			}
			$eigen = $satz( (array) $item['applied'] );
			if ( null === $eigen ) {
				continue;
			}
			$anteilig = 0.0;
			foreach ( $ware as $schluessel => $wert ) {
				$anteilig += $net * $wert / $summe * (float) $schluessel / 100;
			}
			$abweichung += $net * $eigen / 100 - $anteilig;
		}
		$cents = (int) TextRules::round_half_away_from_zero( $abweichung / ( 10 ** ( Money::SUBCENT_SCALE - 2 ) ) );
		if ( 0 === $cents ) {
			return null;
		}
		$saetze = array_map( 'floatval', array_keys( $ware ) );
		return array(
			'cents'    => $cents,
			'nullsatz' => count( $saetze ) > 1 && min( $saetze ) <= 0.0,
		);
	}

	/**
	 * Die Steuer jedes Satzes gegen Satz × Netto (Paket 3, LGP-0435-001,
	 * LGP-0222-001).
	 *
	 * Die Blaupause verspricht seit dem ersten Entwurf einen Kontrollcheck der
	 * Steuer (G4: "Woo-Steuerbetrag weicht > 1 Cent von der rechnerischen
	 * Kontrolle ab"). Gebaut war etwas anderes: G4 zaehlte den Rundungsrest der
	 * Netto-Verteilung. Eine Rechnung "Steuer gegen Satz × Netto" gab es nirgends -
	 * und WooCommerce setzt `rate_percent` einer Bestellung beim Aktualisieren aus
	 * der HEUTIGEN Steuertabelle neu, waehrend die Steuer bleibt (WooCommerce
	 * #30365): Ein geloeschter 19-%-Satz macht aus 19,00 EUR Steuer eine
	 * "0-%-Bestellung", die als steuerfreier Umsatz gebucht wurde.
	 *
	 * Erlaubt ist, was Rundung erzeugen kann: ein Cent je Position, die den Satz
	 * traegt. Daruber liegt eine Abweichung. Passt der Satz, den Steuer und Netto
	 * ergeben, auf 0,05 Prozentpunkte zum Satz der Zeile (Durchsicht Paket 3: hier stand „hundertstel“), rundet ein anderes
	 * Plugin anders (G4, gelb, gebucht wird WooCommerce); sonst ist der Satz
	 * falsch (R19, rot).
	 *
	 * @param array<int, float> $rate_percent rate_id => Satz.
	 * @param array<int, int>   $tax_cents    rate_id => Steuer in Cent.
	 * @param array<int, int>   $net_scaled   rate_id => Netto in Teilcent.
	 * @param array<int, int>   $positionen   rate_id => Zahl der Positionen mit diesem Satz.
	 * @return array<int, array{rate_percent: float, tax_cents: int, net_cents: int, erwartet_cents: int, abweichung_cents: int, satz_ergibt: float|null, satz_passt: bool}>
	 */
	private static function kontrolle( array $rate_percent, array $tax_cents, array $net_scaled, array $positionen ): array {
		$out = array();
		foreach ( $rate_percent as $rate_id => $percent ) {
			$steuer   = (int) ( $tax_cents[ $rate_id ] ?? 0 );
			$netto    = (int) ( $net_scaled[ $rate_id ] ?? 0 );
			$erwartet = Money::scaled_to_cents( (int) TextRules::round_half_away_from_zero( $netto * (float) $percent / 100 ), Money::SUBCENT_SCALE );
			$abw      = $steuer - $erwartet;
			if ( abs( $abw ) <= self::rounding_bound( (int) ( $positionen[ $rate_id ] ?? 0 ) ) ) {
				continue;
			}
			$netto_cents = Money::scaled_to_cents( $netto, Money::SUBCENT_SCALE );
			$ergibt      = 0 !== $netto_cents ? TextRules::round_half_away_from_zero( $steuer * 10000 / $netto_cents ) / 100 : null;
			$out[]       = array(
				'rate_percent'     => (float) $percent,
				'tax_cents'        => $steuer,
				'net_cents'        => $netto_cents,
				'erwartet_cents'   => $erwartet,
				'abweichung_cents' => $abw,
				'satz_ergibt'      => $ergibt,
				'satz_passt'       => null !== $ergibt && abs( $ergibt - (float) $percent ) <= 0.05,
			);
		}
		return $out;
	}

	/**
	 * An amount WooCommerce holds that is not a decimal amount, named with
	 * the order it belongs to (Befund A1-08).
	 *
	 * Befund P-8-011: der Docblock nannte hier `\WC_Order_Abstract` mit -
	 * und `get_order_number()` steht nicht darauf, sondern erst auf
	 * `\WC_Order`. `\WC_Order_Refund` erbt von der Basisklasse, nicht von
	 * `\WC_Order`: Wer dem alten Docblock glaubte und eine Erstattung
	 * hereinreichte, bekam einen fatalen Fehler in genau der Methode, die
	 * einen Fehler MELDEN soll. Beide Aufrufer uebergeben eine Bestellung -
	 * der zweite die Eltern-Bestellung einer Erstattung -, also sagt der
	 * Vertrag jetzt, was er wirklich vertraegt.
	 *
	 * @param \WC_Order                 $order      The order the value came from.
	 * @param \InvalidArgumentException $unreadable What Money refused.
	 */
	private static function unreadable_amount( $order, \InvalidArgumentException $unreadable ): \Saldofest\Extf\PipelineException {
		return new \Saldofest\Extf\PipelineException(
			sprintf( 'Order %s: %s', (string) $order->get_order_number(), $unreadable->getMessage() ),
			'unreadable_amount',
			array(
				'order_number' => (string) $order->get_order_number(),
				'woo_order_id' => (int) $order->get_id(),
			)
		);
	}

	/**
	 * Die Steuer einer Erstattung in Cent, ohne Vorzeichen - oder null, wenn sie sich nicht lesen laesst (Paket 3, [821];
	 * LGP-0224-013).
	 *
	 * @param \WC_Order_Refund $refund Die Erstattung.
	 */
	private static function erstattungssteuer( \WC_Order_Refund $refund ): ?int {
		try {
			return abs( Money::to_cents( $refund->get_total_tax() ) );
		} catch ( \InvalidArgumentException $unlesbar ) {
			// Die Steuer einer Erstattung zu einer geloeschten Bestellung steht nur auf dem Blatt; unlesbar steht sie nicht da.
			return null;
		}
	}

	/**
	 * Wonach `buckets_from()` den Eimer waehlt, der einen Rundungsausgleich bekommt: das Netto - fuer `ausgleich_satz()`.
	 */
	public const AUSGLEICH_BESTELLUNG = 'taxable_net_cents';

	/**
	 * Der Satz, dessen Anteil einen Rundungsausgleich bekam - oder null, wenn er sich nicht eindeutig ablesen laesst
	 * (Paket 3, [821]; LGP-0224-007).
	 *
	 * `buckets_from()` und `nach_positionen()` geben den Ausgleich dem ersten Eintrag mit dem groessten Wert VOR dem
	 * Ausgleich. Gespeichert ist der Stand danach; zurueckgerechnet wird, welcher Eintrag die Regel trifft, wenn er den
	 * Ausgleich bekam. Rein, damit eine Probe ihn liest; ohne neues Feld in der Momentaufnahme, die auch die Leitung
	 * traegt.
	 *
	 * @param array<int, array<string, mixed>> $eintraege Die Eintraege nach dem Ausgleich, mit `rate_percent`.
	 * @param int                              $delta     Der Ausgleich in Cent.
	 * @param string                           $feld      Der Wert, nach dem der groesste gewaehlt wurde.
	 */
	public static function ausgleich_satz( array $eintraege, int $delta, string $feld ): ?float {
		$eintraege = array_values( $eintraege );
		$saetze    = array();
		foreach ( array_keys( $eintraege ) as $empfaenger ) {
			$vorher                 = array_map( static fn( array $eintrag ): int => (int) ( $eintrag[ $feld ] ?? 0 ), $eintraege );
			$vorher[ $empfaenger ] -= $delta;
			$groesster              = 0;
			foreach ( $vorher as $i => $wert ) {
				if ( $wert > $vorher[ $groesster ] ) {
					$groesster = $i;
				}
			}
			if ( $groesster === $empfaenger ) {
				$saetze[] = (float) ( $eintraege[ $empfaenger ]['rate_percent'] ?? 0.0 );
			}
		}
		$saetze = array_values( array_unique( $saetze, SORT_REGULAR ) );
		return 1 === count( $saetze ) ? $saetze[0] : null;
	}

	/**
	 * Der Betrag einer Erstattung - mit derselben Umwandlung wie `order_snapshot_checked()` (LGP-0223-006).
	 *
	 * Drei Zweige von `refund_parts()` lasen ihn ohne: die Erstattung einer geloeschten, einer nicht gebuchten und einer
	 * nicht zuordenbaren Bestellung. Eine Zahl, die keine Dezimalzahl ist, beendete den Export-Reiter dann mit einem
	 * schweren Fehler, ohne Satz und ohne Protokoll - genau das, was A1-08 fuer die Bestellungen des Monats behoben hat.
	 * Gibt es die Bestellung nicht mehr, nennt die Ablehnung beide Kennungen: Oeffnen laesst sich dann nichts, und der
	 * Satz sagt das (`unreadable_refund_amount`).
	 *
	 * @param \WC_Order_Refund $refund Die Erstattung.
	 * @param \WC_Order|null   $eltern Ihre Bestellung; null, wenn es sie nicht mehr gibt.
	 *
	 * @throws \Saldofest\Extf\ExtfException A typed rejection, unchanged.
	 * @throws \Saldofest\Extf\PipelineException When the amount is not readable.
	 */
	private static function refund_cents( \WC_Order_Refund $refund, ?\WC_Order $eltern ): int {
		try {
			return Money::to_cents( $refund->get_amount() );
		} catch ( \Saldofest\Extf\ExtfException $typed ) {
			throw $typed;
		} catch ( \InvalidArgumentException $unreadable ) {
			if ( null !== $eltern ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- see order_snapshot_checked(): a factory call, not a message.
				throw self::unreadable_amount( $eltern, $unreadable );
			}
			throw new \Saldofest\Extf\PipelineException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- two ids and Money's own message, for the event log only; ExportActions prints the typed code as German copy (Befund 6-6, A1-12).
				sprintf( 'Refund %d of deleted order %d: %s', $refund->get_id(), $refund->get_parent_id(), $unreadable->getMessage() ),
				'unreadable_refund_amount',
				array(
					'woo_refund_id'   => (int) $refund->get_id(),
					'parent_order_id' => (int) $refund->get_parent_id(),
				)
			);
		}
	}

	/**
	 * Die Summe einer Bestellung - mit derselben Umwandlung (LGP-0223-006). `unnamed_status_counts()` las sie fuer jede
	 * Bestellung in einem shop-eigenen Status ohne; die Ablehnung nennt jetzt die Bestellung und fuehrt zu ihr.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 *
	 * @throws \Saldofest\Extf\ExtfException A typed rejection, unchanged.
	 * @throws \Saldofest\Extf\PipelineException When the total is not readable.
	 */
	private static function total_cents( \WC_Order $order ): int {
		try {
			return Money::to_cents( $order->get_total() );
		} catch ( \Saldofest\Extf\ExtfException $typed ) {
			throw $typed;
		} catch ( \InvalidArgumentException $unreadable ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- see order_snapshot_checked(): a factory call, not a message.
			throw self::unreadable_amount( $order, $unreadable );
		}
	}

	/**
	 * A WooCommerce tax rate, normalized to four decimals (Befund R3-04).
	 *
	 * `get_rate_percent()` hands out a float from the database, and the
	 * value it carries travels: it picks the revenue account, it decides
	 * whether a line is OSS, and it reaches field 41. Rounding it with
	 * PHP's two-argument round() made that value depend on the interpreter:
	 * up to 8.3 round() pre-rounded to fifteen significant digits, 8.4 does
	 * not. Measured at the time: 306 divergences in 2.8 million sampled
	 * rates.
	 *
	 * Befund A03a-10, nachgemessen am 15.09.2026: Das Beispiel, das hier
	 * stand - „8,10025 wurde 8,1003 auf einer Spur und 8,1002 auf der
	 * anderen" -, laesst sich auf PHP 8.4.25 NICHT nachstellen; beide
	 * Container antworten 8,1003. Welcher 8.4-Stand die 8,1002 lieferte,
	 * ist nicht festgehalten, und ein Beispiel, das niemand nachrechnen
	 * kann, ist keine Begruendung. Der Befund selbst bleibt richtig - die
	 * Vorrundung IST in 8.4 weg, und genau darum steht sie hier
	 * ausgeschrieben. Nur das Beispiel geht.
	 *
	 * Written through the shared rule instead, the answer is the one PHP
	 * 8.1 always gave - verified bit for bit against round( $v, 4 ) on 8.1
	 * over the same sample - and it is the same answer on 8.4.
	 *
	 * @param float $rate Rate percent as WooCommerce holds it.
	 */
	private static function rate_percent( float $rate ): float {
		return (float) ( TextRules::round_half_away_from_zero( $rate * 10000 ) / 10000 );
	}

	/**
	 * The largest delta that half-up rounding of `$parts` independently
	 * rounded values can produce, in cents (Befund A1-07).
	 *
	 * One cent per rounded value is the arithmetic maximum, not an estimate.
	 * At least one, so a single bucket still tolerates the cent that
	 * DECISIONS #13 was written for.
	 *
	 * @param int $parts Number of independently rounded values.
	 */
	public static function rounding_bound( int $parts ): int {
		return max( 1, $parts );
	}

	/**
	 * Eine negative Gebuehr auf die Saetze, deren Steuer sie traegt - und den Rest auf den unversteuerten Anteil
	 * (Paket 3, LGP-0223-003).
	 *
	 * WooCommerce besteuert eine negative Gebuehr („3 % Rabatt bei Vorkasse“, Staffelrabatte als Gebuehr) nur im
	 * Verhaeltnis der BESTEUERTEN Anteile des Korbs: `WC_Cart_Totals::get_fees_from_cart()` ueberspringt den Anteil
	 * „non-taxable“. Das Netto der Gebuehr bleibt der ganze Rabatt. Bis dahin ging das ganze Netto an den Satz der
	 * Gebuehr (bei mehreren Saetzen im Verhaeltnis auf sie): 19 % stand mit 80,00 Netto zu 17,10 Steuer im Stapel, und
	 * DATEV rechnete aus dem Brutto 15,50 heraus; seit der Steuerkontrolle hielt R19 den Monat an.
	 *
	 * Die Basis eines Satzes folgt aus seiner Steuer (Netto = Steuer / Satz) - dieselbe Rechnung wie `split_by_tax()`.
	 * Was die Basen zusammen nicht decken, ist der Anteil der unversteuerten Positionen, und nur er: Eine Ware traegt
	 * ihre Steuerklasse ganz und kommt hier nie an. Erst jenseits dessen, was ein halber Cent Steuer je Satz an Basis
	 * verschiebt; darunter ist es Rundung, und die Gebuehr bleibt, wie sie war. Null auch, wenn ein Nullsatz an der
	 * Gebuehr steht (dann weiss `split_by_tax()`, wohin der Rest gehoert) oder die Basen mehr ergeben als das Netto.
	 *
	 * @param array<int, int>   $tax_by_rate  Steuer je Satz, in der Einheit von $item_net (Teilcent).
	 * @param array<int, float> $rate_percent Prozent je Satz.
	 * @param int               $item_net     Netto der Gebuehr, negativ.
	 * @return array{saetze: array<int, int>, rest: int}|null
	 */
	public static function rabatt_anteile( array $tax_by_rate, array $rate_percent, int $item_net ): ?array {
		$cent   = (int) ( 10 ** ( Money::SUBCENT_SCALE - 2 ) );
		$saetze = array();
		$summe  = 0;
		$spiel  = $cent;
		foreach ( $tax_by_rate as $rate_id => $tax ) {
			$percent = (float) ( $rate_percent[ $rate_id ] ?? 0.0 );
			if ( $percent <= 0.0 ) {
				return null;
			}
			$saetze[ $rate_id ] = (int) TextRules::round_half_away_from_zero( $tax * 100 / $percent );
			$summe             += $saetze[ $rate_id ];
			$spiel             += (int) ceil( $cent * 50 / $percent );
		}
		$rest = $item_net - $summe;
		if ( array() === $saetze || $summe >= 0 || $rest >= -$spiel ) {
			return null;
		}
		return array(
			'saetze' => $saetze,
			'rest'   => $rest,
		);
	}

	/**
	 * Split one item's net across the rates it carries, using the tax each
	 * rate carries as its base (Befund A1-10).
	 *
	 * This is arithmetic, not an assumption: the base of a rate follows from
	 * the tax it carries (net = tax / rate). DECISIONS #13 rejected deriving
	 * the net per rate from the tax amounts FOR THE WHOLE ORDER, because
	 * there the items are the better source; inside a single item with
	 * several applied rates there is no better source, and the alternative -
	 * everything to the first rate - is not approximately right but plainly
	 * wrong. A zero-rated share carries no tax and therefore says nothing
	 * about its base; it takes what the others leave.
	 *
	 * Tax and net come in ONE common unit and the shares come back in it
	 * (Befund R3-07): the callers hand over sub-cent units so that nothing
	 * is rounded per item, the tests hand over cents. The arithmetic does
	 * not care which - it only requires that both arguments agree.
	 *
	 * @param array<int, int>   $tax_by_rate  Tax per rate id, in the unit of $item_net.
	 * @param array<int, float> $rate_percent Percent per rate id.
	 * @param int               $item_net     Net of the item.
	 * @return array<int, int> Net per rate id, in the unit of $item_net.
	 */
	public static function split_by_tax( array $tax_by_rate, array $rate_percent, int $item_net ): array {
		$weights   = array();
		$sum       = 0;
		$zero_rate = null;
		foreach ( $tax_by_rate as $rate_id => $tax ) {
			$percent = (float) ( $rate_percent[ $rate_id ] ?? 0.0 );
			if ( $percent <= 0.0 ) {
				$zero_rate           = null === $zero_rate ? $rate_id : $zero_rate;
				$weights[ $rate_id ] = 0;
				continue;
			}
			$weights[ $rate_id ] = TextRules::round_half_away_from_zero( $tax * 100 / $percent );
			$sum                += $weights[ $rate_id ];
		}
		// A zero-rated share carries no tax and therefore says nothing about
		// its base; it takes what the others leave. That is the ONLY place a
		// remainder may land, because it is the only share whose base is not
		// derivable.
		if ( null !== $zero_rate ) {
			$rest = $item_net - $sum;

			/*
			 * LGP-2373-002: Rundet WooCommerce die Steuer so, dass die
			 * abgeleiteten Basen zusammen MEHR ergeben als das Netto der
			 * Position, wurde der Rest des Nullsatzes negativ - eine 0-%-Zeile
			 * mit umgekehrtem Vorzeichen. Der Nullsatz traegt dann nichts, und
			 * das Netto verteilt sich im Verhaeltnis auf die besteuerten Saetze.
			 */
			if ( ( $item_net >= 0 && $rest < 0 ) || ( $item_net < 0 && $rest > 0 ) ) {
				$besteuert = $weights;
				unset( $besteuert[ $zero_rate ] );
				$out               = self::allocate( $besteuert, $sum, $item_net );
				$out[ $zero_rate ] = 0;
				return $out;
			}
			$weights[ $zero_rate ] += $rest;
			return $weights;
		}
		// Befund C1-6: without a zero-rated share the remainder used to be
		// dumped on the LARGEST derived base. Each base is `tax * 100 / rate`
		// and the tax was rounded to a cent, so at 7 % half a cent of tax
		// moves the base by seven - and all of that error landed on one
		// account while the total stayed right. DECISIONS [13] rejected
		// deriving the net from the tax for exactly this reason.
		//
		// The derived bases are a RATIO; the item's own net is the total. So
		// the net is distributed in that ratio, largest remainder first, and
		// no single share carries the whole error any more.
		return self::allocate( $weights, $sum, $item_net );
	}

	/**
	 * Distribute `$total` over `$weights` in their ratio (Befund C1-6).
	 *
	 * Largest remainder, ties by key, so two runs of the same data produce
	 * the same bytes. Signs are handled on the magnitude: a refund hands over
	 * negative amounts on some WooCommerce paths, and `floor()` on a negative
	 * total would round the wrong way.
	 *
	 * @template K of array-key
	 * @param array<K, int> $weights Derived base per rate id (or per rate key, [807]).
	 * @param int           $sum     Sum of the weights.
	 * @param int           $total   The amount to distribute.
	 * @return array<K, int>
	 */
	private static function allocate( array $weights, int $sum, int $total ): array {
		if ( array() === $weights ) {
			return $weights;
		}
		if ( 0 === $sum ) {
			// No tax anywhere: nothing says how to split, so the first share
			// takes it - the same answer the old code gave.
			$keys            = array_keys( $weights );
			$out             = array_fill_keys( $keys, 0 );
			$out[ $keys[0] ] = $total;
			return $out;
		}
		$sign      = $total < 0 ? -1 : 1;
		$abs_total = abs( $total );
		$abs_sum   = abs( $sum );
		$out       = array();
		$fraction  = array();
		$assigned  = 0;
		foreach ( $weights as $rate_id => $weight ) {
			$exact                = $abs_total * abs( $weight ) / $abs_sum;
			$whole                = (int) floor( $exact );
			$out[ $rate_id ]      = $whole;
			$fraction[ $rate_id ] = $exact - $whole;
			$assigned            += $whole;
		}
		$left = $abs_total - $assigned;
		$keys = array_keys( $fraction );
		usort(
			$keys,
			static function ( $a, $b ) use ( $fraction ): int {
				$by_fraction = $fraction[ $b ] <=> $fraction[ $a ];
				return 0 !== $by_fraction ? $by_fraction : $a <=> $b;
			}
		);
		foreach ( $keys as $rate_id ) {
			if ( $left <= 0 ) {
				break;
			}
			++$out[ $rate_id ];
			--$left;
		}
		foreach ( $out as $rate_id => $share ) {
			$out[ $rate_id ] = $sign * $share;
		}
		return $out;
	}

	/**
	 * Split a refund into per-rate amounts. Returns null when the split is not
	 * derivable - a blocking finding (R3, DECISIONS #13), and `$grund` says
	 * which way it failed.
	 *
	 * Public because the wire snapshot transmits the same split (Befund A-1).
	 * `$delta` carries the reconciliation delta out (Befund A1-11).
	 *
	 * Paket 3 (16.10.2026, LGP-0223-002, -1011-009, -2007-001, -2408-001,
	 * -2420-001, -1008-001, -2264-001): Die Saetze einer Erstattung kamen aus
	 * den Steuerspalten der Erstattungsmaske und aus den SteuerZEILEN der
	 * Bestellung - nicht aus dem, was die Bestellung wirklich gebucht hatte.
	 * Eine Geschenkkarte wurde zu 19 % gemindert, eine "0" in der Maske galt
	 * als angewandter Satz, `abs()` drehte das Vorzeichen einer erstatteten
	 * Rabattgebuehr, und ein Betrag ohne Positionen auf einer Bestellung mit
	 * einem Satz und einem unversteuerten Anteil ging ganz zu diesem Satz.
	 * Jetzt: Die Saetze einer Position kommen aus der ORIGINALposition der
	 * Bestellung (`_refunded_item_id`), das Vorzeichen jeder Position bleibt
	 * relativ zur Erstattung, und der Betragsweg zaehlt die Saetze, zu denen die
	 * Bestellung BUCHT - der unversteuerte Anteil eingeschlossen. Die Rechnung
	 * selbst steht rein in `refund_split_from()`.
	 *
	 * @param \WC_Order_Refund $refund       The refund.
	 * @param \WC_Order        $parent_order The refunded order.
	 * @param int|null         $delta        Out: the reconciliation delta in cents.
	 * @param string|null      $grund        Out: why the split is not derivable - 'positionen', 'mehrere_saetze', 'keine_aufteilung'; null when it is.
	 * @param-out int          $delta
	 * @param-out string|null  $grund
	 * @return array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein?: bool}>|null
	 */
	public static function refund_rate_split( \WC_Order_Refund $refund, \WC_Order $parent_order, ?int &$delta = null, ?string &$grund = null ): ?array {
		return self::aufteilung( $refund, $parent_order, null, $delta, $grund );
	}

	/**
	 * `refund_rate_split()` mit den Aufteilungen der frueheren Erstattungen, wenn der Aufrufer sie schon kennt
	 * (`fruehere_aufteilungen()` geht die Erstattungen einmal der Reihe nach durch - Durchsicht, LGP-7040-033: rekursiv
	 * verdoppelte sich die Arbeit mit jeder Erstattung ohne Positionen).
	 *
	 * @param \WC_Order_Refund                                                                                             $refund       Die Erstattung.
	 * @param \WC_Order                                                                                                    $parent_order Ihre Bestellung.
	 * @param array<int, array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein?: bool}>>|null $fruehere     Die Aufteilungen der frueheren Erstattungen, oder null.
	 * @param int|null                                                                                                     $delta        Out: the reconciliation delta in cents.
	 * @param string|null                                                                                                  $grund        Out: why the split is not derivable.
	 * @param-out int          $delta
	 * @param-out string|null  $grund
	 * @return array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein?: bool}>|null
	 */
	private static function aufteilung( \WC_Order_Refund $refund, \WC_Order $parent_order, ?array $fruehere, ?int &$delta = null, ?string &$grund = null ): ?array {
		$delta       = 0;
		$grund       = null;
		$total_cents = abs( Money::to_cents( $refund->get_amount() ) );
		if ( 0 === $total_cents ) {
			return array();
		}
		// Die Saetze, die die Bestellung kennt, ergaenzt um die der Erstattung.
		$rate_percent = array();
		foreach ( $parent_order->get_taxes() as $tax_item ) {
			$rate_percent[ (int) $tax_item->get_rate_id() ] = self::rate_percent( (float) $tax_item->get_rate_percent() );
		}
		$tax_raw = array();
		foreach ( $refund->get_taxes() as $tax_item ) {
			$rate_id = (int) $tax_item->get_rate_id();
			if ( ! isset( $rate_percent[ $rate_id ] ) ) {
				$rate_percent[ $rate_id ] = self::rate_percent( (float) $tax_item->get_rate_percent() );
			}
			$tax_raw[ $rate_id ] = Money::to_cents( $tax_item->get_tax_total() )
				+ Money::to_cents( $tax_item->get_shipping_tax_total() );
		}
		$items = array();
		/**
		 * Befund P-8-013, Erstattungsseite: dieselbe Klammer, derselbe Grund wie
		 * in `order_snapshot()`.
		 *
		 * @var \WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $item
		 */
		foreach ( $refund->get_items( array( 'line_item', 'fee', 'shipping' ) ) as $item ) {
			$items[] = array(
				'net_scaled' => Money::to_scaled( $item->get_total(), Money::SUBCENT_SCALE ),
				'own'        => self::angewandte_saetze( $item ),
				'original'   => self::original_saetze( $item, $parent_order ),
				// Paket 3 ([801]): erstattet sie einen verkauften Mehrzweck-Gutschein?
				'gutschein'  => self::original_gutschein( $item, $parent_order ),
			);
		}
		$eimer   = self::tax_buckets( $parent_order );
		$anteile = array();
		foreach ( $eimer['lines'] as $line ) {
			$schluessel             = self::satz_schluessel( (float) $line['rate_percent'] );
			$anteile[ $schluessel ] = ( $anteile[ $schluessel ] ?? 0 ) + (int) $line['taxable_net_cents'] + (int) $line['tax_total_cents'];
		}
		$gebucht = self::gebuchte_saetze_aus( $eimer['lines'] );
		// Neufund der Plugin-Reise (LGP-7040-033): Ein Betrag ohne Positionen teilt sich nach dem, was die frueheren
		// Erstattungen von der Bestellung uebrig liessen - ein ganz erstatteter Satz bekommt nichts mehr.
		if ( array() === $items && array() === $tax_raw && count( $gebucht ) > 1 ) {
			$rest = self::restanteile( $anteile, $fruehere ?? self::fruehere_aufteilungen( $refund, $parent_order ) );
			if ( $rest !== $anteile ) {
				$anteile = $rest;
				$gebucht = array_values( array_filter( $gebucht, static fn( float $satz ): bool => isset( $rest[ self::satz_schluessel( $satz ) ] ) ) );
			}
		}
		$ergebnis = self::refund_split_from( $total_cents, $rate_percent, $tax_raw, $items, $gebucht, (bool) $parent_order->get_prices_include_tax(), 0 !== $eimer['gutschein'], $anteile );
		$delta    = $ergebnis['delta'];
		$grund    = $ergebnis['grund'];
		return $ergebnis['split'];
	}

	/**
	 * Die Saetze, die auf einer Position stehen: rate_id => Steuer (Teilcent).
	 * Eine leere Spalte steht fuer "nicht angewandt" - dieselbe Lesart wie
	 * `tax_buckets()` auf der Bestellseite.
	 *
	 * @param \WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $item Die Position.
	 * @return array<int, int>
	 */
	private static function angewandte_saetze( $item ): array {
		$out = array();
		foreach ( ( $item->get_taxes()['total'] ?? array() ) as $rate_id => $amount ) {
			if ( '' !== (string) $amount ) {
				$out[ (int) $rate_id ] = Money::to_scaled( $amount, Money::SUBCENT_SCALE );
			}
		}
		return $out;
	}

	/**
	 * Die Saetze der ORIGINALposition, die eine Erstattungsposition erstattet -
	 * oder null, wenn WooCommerce keinen Verweis gespeichert hat (Erstattung
	 * ueber die API, ein fremdes Plugin) oder die Position nicht mehr da ist.
	 *
	 * @param \WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $item       Die Erstattungsposition.
	 * @param \WC_Order                                                         $bestellung Die Bestellung.
	 * @return array<int, int>|null
	 */
	private static function original_saetze( $item, \WC_Order $bestellung ): ?array {
		$id = (int) $item->get_meta( '_refunded_item_id' );
		if ( $id <= 0 ) {
			return null;
		}
		$original = $bestellung->get_item( $id );
		if ( ! $original instanceof \WC_Order_Item_Product && ! $original instanceof \WC_Order_Item_Fee && ! $original instanceof \WC_Order_Item_Shipping ) {
			return null;
		}
		return self::angewandte_saetze( $original );
	}

	/**
	 * Ob eine Erstattungsposition einen verkauften Mehrzweck-Gutschein erstattet - einen, der als Gutschein gebucht
	 * wurde, also ohne Steuer auf der Originalposition (Paket 3, [801]).
	 *
	 * Ohne Verweis auf die Originalposition (Erstattung ueber die API, ein fremdes Plugin) weiss es niemand; dann
	 * entscheidet der Betragsweg in `refund_split_from()`, ob die Bestellung nur den Gutschein verkauft hat.
	 *
	 * @param \WC_Order_Item_Product|\WC_Order_Item_Fee|\WC_Order_Item_Shipping $item       Die Erstattungsposition.
	 * @param \WC_Order                                                         $bestellung Die Bestellung.
	 */
	private static function original_gutschein( $item, \WC_Order $bestellung ): bool {
		$id = (int) $item->get_meta( '_refunded_item_id' );
		if ( $id <= 0 ) {
			return false;
		}
		$original = $bestellung->get_item( $id );
		if ( ! $original instanceof \WC_Order_Item_Product ) {
			return false;
		}
		if ( \Saldofest\Extf\Gutschein::MEHRZWECK !== \Saldofest\Extf\Gutschein::art_des_produkts( $original->get_product() ) ) {
			return false;
		}
		return array() === array_filter( self::angewandte_saetze( $original ), static fn( int $steuer ): bool => 0 !== $steuer );
	}

	/**
	 * Die Saetze, zu denen eine Bestellung BUCHT - jeder Eimer mit Betrag, der
	 * unversteuerte Anteil als 0 %.
	 *
	 * @param array<int, array<string, mixed>> $lines Die Eimer der Bestellung (`tax_buckets()`).
	 * @return array<int, float>
	 */
	private static function gebuchte_saetze_aus( array $lines ): array {
		$saetze = array();
		foreach ( $lines as $line ) {
			if ( 0 !== (int) $line['taxable_net_cents'] + (int) $line['tax_total_cents'] ) {
				$saetze[ self::satz_schluessel( (float) $line['rate_percent'] ) ] = (float) $line['rate_percent'];
			}
		}
		return array_values( $saetze );
	}

	/**
	 * Ein Satz als Schluessel - 19.0 und 19 sind derselbe.
	 *
	 * @param float $percent Der Satz.
	 */
	private static function satz_schluessel( float $percent ): string {
		return number_format( $percent, 2, '.', '' );
	}

	/**
	 * Die Aufteilung einer Erstattung, rein auf Zahlen - damit eine Probe sie
	 * erreicht (Paket 3, wie `buckets_from()` fuer die Bestellung).
	 *
	 * Paket 3 (DECISIONS [801]): Eine Erstattung, die einen verkauften Mehrzweck-Gutschein erstattet, mindert keinen
	 * Umsatz - der Verkauf war keiner. Ihr Teil traegt `gutschein => true` und bucht gegen das Gutscheinkonto
	 * (`LinePipeline::refund_line()`). Erkannt an der Originalposition (`gutschein` je Position); ohne Positionen nur,
	 * wenn die Bestellung NICHTS anderes verkauft hat - sonst zaehlt der Gutschein wie ein Satz mit, und R3 nennt die
	 * Erstattung mit dem Satz ueber mehrere Saetze, der die Geschenkkarte schon nennt.
	 *
	 * @param int                                                                                                    $total_cents     Betrag der Erstattung, positiv.
	 * @param array<int, float>                                                                                      $rate_percent    rate_id => Satz in Prozent.
	 * @param array<int, int>                                                                                        $tax_raw         rate_id => Steuer der Erstattungs-Steuerzeile in Cent, Vorzeichen wie gespeichert.
	 * @param array<int, array{net_scaled: int, own: array<int, int>, original: ?array<int, int>, gutschein?: bool}> $items           Positionen: Netto in Teilcent mit dem Vorzeichen, das WooCommerce speichert; `own` die Spalten der Erstattungsmaske, `original` die der Originalposition oder null, `gutschein`, ob die Originalposition ein als Gutschein gebuchter Mehrzweck-Gutschein ist.
	 * @param array<int, float>                                                                                      $gebuchte_saetze Die Saetze, zu denen die Bestellung bucht (0.0 = unversteuerter Anteil).
	 * @param bool                                                                                                   $preise_inkl_steuer Ob die Preise der Bestellung die Steuer enthalten (LGP-5158-001).
	 * @param bool                                                                                                   $gutschein_gebucht  Ob die Bestellung einen Mehrzweck-Gutschein als Gutschein gebucht hat ([801]).
	 * @param array<string, int>                                                                                     $anteile            Satzschluessel => Bruttoanteil der Bestellung in Cent; mit ihnen teilt ein Betrag ohne Positionen nach dem Verhaeltnis der Entgelte ([807]).
	 * @return array{split: array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein?: bool, nach_verhaeltnis?: bool}>|null, delta: int, grund: string|null}
	 */
	public static function refund_split_from( int $total_cents, array $rate_percent, array $tax_raw, array $items, array $gebuchte_saetze, bool $preise_inkl_steuer = false, bool $gutschein_gebucht = false, array $anteile = array() ): array {
		if ( 0 === $total_cents ) {
			return array(
				'split' => array(),
				'delta' => 0,
				'grund' => null,
			);
		}
		if ( array() !== $items || array() !== $tax_raw ) {
			return self::nach_positionen( $total_cents, $rate_percent, $tax_raw, $items, $gebuchte_saetze, $preise_inkl_steuer, $gutschein_gebucht );
		}
		// Betrag ohne Positionen: ableitbar nur, wenn die Bestellung zu genau
		// EINEM Satz bucht - ein unversteuerter Anteil (Geschenkkarte, Spende,
		// Versand ohne Steuer) zaehlt als eigener (LGP-0223-002, -1011-009).
		// Ein als Gutschein gebuchter Mehrzweck-Gutschein ebenso ([801]).
		$teile = count( $gebuchte_saetze ) + ( $gutschein_gebucht ? 1 : 0 );
		if ( $teile > 1 && ! $gutschein_gebucht ) {
			$verhaeltnis = self::nach_verhaeltnis( $total_cents, $gebuchte_saetze, $anteile );
			if ( null !== $verhaeltnis ) {
				return array(
					'split' => $verhaeltnis,
					'delta' => 0,
					'grund' => 'verhaeltnis',
				);
			}
		}
		if ( 1 !== $teile ) {
			return array(
				'split' => null,
				'delta' => 0,
				'grund' => 0 === $teile ? 'keine_aufteilung' : 'mehrere_saetze',
			);
		}
		if ( $gutschein_gebucht ) {
			return array(
				'split' => array( self::gutschein_teil( $total_cents ) ),
				'delta' => 0,
				'grund' => null,
			);
		}
		$rate      = (float) $gebuchte_saetze[0];
		$tax_share = 0.0 === $rate ? 0 : (int) TextRules::round_half_away_from_zero( $total_cents - ( $total_cents / ( 1 + $rate / 100 ) ) );
		return array(
			'split' => array(
				array(
					'amount_cents' => $total_cents,
					'tax_cents'    => $tax_share,
					'rate_percent' => $rate,
				),
			),
			'delta' => 0,
			'grund' => null,
		);
	}

	/**
	 * Ein Betrag ohne Positionen auf eine Bestellung mit mehreren Saetzen, aufgeteilt nach dem Verhaeltnis der Entgelte
	 * (Paket 3, LGP-5156-004, [807]) - oder null, wenn die Anteile der Bestellung fehlen.
	 *
	 * "Betrag erstatten" ist in WooCommerce der gewoehnliche Weg fuer eine Kulanz oder eine Teilerstattung ohne
	 * Ruecksendung. Auf einer Bestellung mit 19 % und 7 % sagt der Betrag nicht, welchen Satz er mindert; bis Paket 3 hielt
	 * das den ganzen Monat mit R3 an, und der Satz nannte keinen Weg - WooCommerce laesst eine Erstattung nicht bearbeiten.
	 * Eine Minderung des Entgelts fuer Leistungen zu verschiedenen Saetzen verteilt sich nach dem Verhaeltnis ihrer
	 * Entgelte, solange nichts anderes vereinbart ist (dieselbe Regel wie fuer Versand im gemischten Korb, [797] 1). G28
	 * nennt jede so aufgeteilte Erstattung; betraf sie bestimmte Artikel, erstattet der Haendler ueber die Positionen.
	 *
	 * Verteilt wird der Bruttobetrag nach den Bruttoanteilen der Bestellung je Satz (groesster Rest, Summe exakt); die
	 * Steuer je Satz folgt aus seinem Teil wie auf dem Betragsweg mit einem Satz.
	 *
	 * @param int                $total_cents     Bruttobetrag der Erstattung (positiv).
	 * @param array<int, float>  $gebuchte_saetze Die Saetze, zu denen die Bestellung bucht.
	 * @param array<string, int> $anteile         Satzschluessel (`satz_schluessel()`) => Bruttoanteil der Bestellung in Cent.
	 * @return array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, nach_verhaeltnis: bool}>|null
	 */
	private static function nach_verhaeltnis( int $total_cents, array $gebuchte_saetze, array $anteile ): ?array {
		$gewichte = array();
		$saetze   = array();
		foreach ( $gebuchte_saetze as $satz ) {
			$schluessel = self::satz_schluessel( (float) $satz );
			if ( ! isset( $anteile[ $schluessel ] ) || $anteile[ $schluessel ] <= 0 ) {
				return null;
			}
			$gewichte[ $schluessel ] = (int) $anteile[ $schluessel ];
			$saetze[ $schluessel ]   = (float) $satz;
		}
		$teile = self::allocate( $gewichte, (int) array_sum( $gewichte ), $total_cents );
		$split = array();
		foreach ( $teile as $schluessel => $betrag ) {
			if ( 0 === (int) $betrag ) {
				continue;
			}
			$satz    = $saetze[ (string) $schluessel ] ?? 0.0;
			$split[] = array(
				'amount_cents'     => (int) $betrag,
				'tax_cents'        => 0.0 === $satz ? 0 : (int) TextRules::round_half_away_from_zero( $betrag - ( $betrag / ( 1 + $satz / 100 ) ) ),
				'rate_percent'     => $satz,
				'nach_verhaeltnis' => true,
			);
		}
		return $split;
	}

	/**
	 * Der Teil einer Erstattung, der einen verkauften Mehrzweck-Gutschein erstattet - ohne Steuer, ohne Satz (Paket 3, [801]).
	 *
	 * @param int $amount Betrag in Cent.
	 * @return array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein: bool}
	 */
	private static function gutschein_teil( int $amount ): array {
		return array(
			'amount_cents' => $amount,
			'tax_cents'    => 0,
			'rate_percent' => 0.0,
			'gutschein'    => true,
		);
	}

	/**
	 * Der Positionsweg von `refund_split_from()`.
	 *
	 * @param int                                                                                                    $total_cents  Betrag, positiv.
	 * @param array<int, float>                                                                                      $rate_percent rate_id => Satz.
	 * @param array<int, int>                                                                                        $tax_raw      rate_id => Steuer in Cent, Vorzeichen wie gespeichert.
	 * @param array<int, array{net_scaled: int, own: array<int, int>, original: ?array<int, int>, gutschein?: bool}> $items        Positionen.
	 * @param array<int, float>                                                                                      $gebuchte_saetze Die Saetze, zu denen die Bestellung bucht.
	 * @param bool                                                                                                   $preise_inkl_steuer Ob die Preise die Steuer enthalten.
	 * @param bool                                                                                                   $gutschein_gebucht  Ob die Bestellung einen Mehrzweck-Gutschein als Gutschein gebucht hat.
	 * @return array{split: array<int, array{amount_cents: int, tax_cents: int, rate_percent: float, gutschein?: bool}>|null, delta: int, grund: string|null}
	 */
	private static function nach_positionen( int $total_cents, array $rate_percent, array $tax_raw, array $items, array $gebuchte_saetze, bool $preise_inkl_steuer = false, bool $gutschein_gebucht = false ): array {
		/*
		 * Das Vorzeichen (LGP-1008-001, -2373-002): WooCommerce speichert die
		 * Positionen einer Erstattung negativ, und eine erstattete
		 * Rabattgebuehr steht darin POSITIV - sie verringert die Erstattung.
		 * `abs()` je Position machte aus ihr einen Zuschlag, die Summe stimmte
		 * nicht mehr, und die Erstattung landete in R3. Massgeblich ist die
		 * Richtung der ganzen Erstattung; jede Position behaelt ihre relativ
		 * dazu.
		 */
		$roh = 0;
		foreach ( $items as $item ) {
			$roh += (int) $item['net_scaled'];
		}
		if ( 0 === $roh ) {
			$roh = (int) array_sum( $tax_raw );
		}
		$richtung = $roh > 0 ? 1 : -1;

		$net_scaled       = array();
		$untaxed_scaled   = 0;
		$gutschein_scaled = 0;
		$eigene_steuer    = array();
		foreach ( $items as $item ) {
			$net = $richtung * (int) $item['net_scaled'];

			/*
			 * Paket 3 ([801]): Erstattet die Position einen verkauften Mehrzweck-Gutschein - oder sagt sie nichts ueber
			 * sich, und die Bestellung hat NUR ihn verkauft -, mindert sie keinen Umsatz, sondern das Gutscheinkonto.
			 */
			$ohne_angabe = null === $item['original'] && array() === (array) $item['own'];
			if ( true === ( $item['gutschein'] ?? false ) || ( $ohne_angabe && $gutschein_gebucht && array() === $gebuchte_saetze ) ) {
				$gutschein_scaled += $net;
				continue;
			}
			foreach ( (array) $item['own'] as $rate_id => $betrag ) {
				$eigene_steuer[ (int) $rate_id ] = ( $eigene_steuer[ (int) $rate_id ] ?? 0 ) + $richtung * (int) $betrag;
			}
			// LGP-5158-001, Erstattungsseite: dieselbe Rundung je Position wie die
			// Bestellung - sonst mindert eine volle Erstattung andere Betraege je
			// Satz, als die Bestellung gebucht hat.
			$cent = (int) ( 10 ** ( Money::SUBCENT_SCALE - 2 ) );
			if ( $preise_inkl_steuer && array() !== (array) $item['own'] && array() === array_filter( (array) $item['own'], static fn( int $steuer ): bool => 0 !== $steuer % $cent ) ) {
				$net = Money::scaled_to_cents( $net, Money::SUBCENT_SCALE ) * $cent;
			}
			$saetze = self::saetze_der_position( $item, $rate_percent, $richtung );

			/*
			 * Eine Position ohne Verweis auf ihr Original und ohne Steuerspalten
			 * (ueber die API angelegt, ein fremdes Plugin) sagt nichts ueber
			 * ihren Satz. Bucht die Bestellung zu genau einem, ist es dieser -
			 * dieselbe Ableitung wie der Betragsweg.
			 */
			if ( array() === $saetze && $ohne_angabe && 1 === count( $gebuchte_saetze ) && ! $gutschein_gebucht ) {
				$einziger = (float) $gebuchte_saetze[0];
				foreach ( $rate_percent as $rate_id => $percent ) {
					if ( $einziger > 0.0 && abs( (float) $percent - $einziger ) < 0.001 ) {
						$saetze = array( (int) $rate_id => 0 );
						break;
					}
				}
			}
			if ( array() === $saetze ) {
				$untaxed_scaled += $net;
				continue;
			}
			if ( 1 === count( $saetze ) ) {
				$rate_id                = (int) array_key_first( $saetze );
				$net_scaled[ $rate_id ] = ( $net_scaled[ $rate_id ] ?? 0 ) + $net;
				continue;
			}
			// Befund A1-10, Erstattungsseite: dieselbe Ableitung, derselbe Grund.
			foreach ( self::split_by_tax( $saetze, $rate_percent, $net ) as $rate_id => $share ) {
				$net_scaled[ $rate_id ] = ( $net_scaled[ $rate_id ] ?? 0 ) + $share;
			}
		}

		$entries = array();
		$sum     = 0;
		foreach ( $rate_percent as $rate_id => $percent ) {
			if ( ! isset( $net_scaled[ $rate_id ] ) && ! isset( $tax_raw[ $rate_id ] ) ) {
				continue;
			}

			/*
			 * Die Richtung der Steuer eines Satzes kommt aus den POSITIONEN
			 * dieses Satzes, nicht aus der Steuerzeile: Ein fremder Weg kann die
			 * Steuerzeile positiv und die Positionen negativ speichern
			 * (`assert-refund-parent.php` tut genau das), und eine erstattete
			 * Rabattgebuehr dreht die Richtung eines Satzes um (LGP-1008-001).
			 * Ohne Positionen dieses Satzes zaehlt die Steuerzeile in Richtung
			 * der Erstattung - wie bisher.
			 */
			$tax = abs( (int) ( $tax_raw[ $rate_id ] ?? 0 ) );
			if ( ( $eigene_steuer[ $rate_id ] ?? 0 ) < 0 ) {
				$tax = -$tax;
			}
			$amount = Money::scaled_to_cents( (int) ( $net_scaled[ $rate_id ] ?? 0 ), Money::SUBCENT_SCALE ) + $tax;
			if ( 0 === $amount ) {
				continue;
			}
			$entries[] = array(
				'amount_cents' => $amount,
				'tax_cents'    => $tax,
				'rate_percent' => $percent,
			);
			$sum      += $amount;
		}
		$untaxed = Money::scaled_to_cents( $untaxed_scaled, Money::SUBCENT_SCALE );
		if ( 0 !== $untaxed ) {
			$entries[] = array(
				'amount_cents' => $untaxed,
				'tax_cents'    => 0,
				'rate_percent' => 0.0,
			);
			$sum      += $untaxed;
		}
		$gutschein = Money::scaled_to_cents( $gutschein_scaled, Money::SUBCENT_SCALE );
		if ( 0 !== $gutschein ) {
			$entries[] = self::gutschein_teil( $gutschein );
			$sum      += $gutschein;
		}
		// Befund C1-5: eine leere Aufteilung ueber einen Betrag ungleich null
		// ist nicht ableitbar - und hinterlaesst keinen Rundungsausgleich.
		if ( array() === $entries ) {
			return array(
				'split' => null,
				'delta' => 0,
				'grund' => 'positionen',
			);
		}
		// Ein Rundungsausgleich geht an den groessten Eintrag (der Betrag der
		// Erstattung ist massgeblich, DECISIONS #13) - und nur innerhalb der
		// Grenze, die Rundung erzeugen kann (Befund A1-07/A1-11). Jenseits davon
		// ist die Aufteilung nicht ableitbar.
		$delta = $total_cents - $sum;
		if ( 0 !== $delta && abs( $delta ) > self::rounding_bound( count( $entries ) ) ) {
			return array(
				'split' => null,
				'delta' => 0,
				'grund' => 'positionen',
			);
		}
		if ( 0 !== $delta ) {
			$largest = 0;
			foreach ( $entries as $i => $entry ) {
				if ( $entry['amount_cents'] > $entries[ $largest ]['amount_cents'] ) {
					$largest = $i;
				}
			}
			$entries[ $largest ]['amount_cents'] += $delta;
		}
		return array(
			'split' => $entries,
			'delta' => $delta,
			'grund' => null,
		);
	}

	/**
	 * Zu welchen Saetzen eine Erstattungsposition mindert, mit den Gewichten
	 * fuer `split_by_tax()`.
	 *
	 * Die Saetze kommen aus der ORIGINALposition (LGP-2408-001, -2420-001,
	 * -2007-001): Seit WooCommerce 11.1 schickt das Erstattungsformular auch fuer
	 * eine unversteuerte Geschenkkarte eine Steuerspalte "0", und eine Maske mit
	 * "0" in der 19-%- UND der 0-%-Spalte gab einer 19-%-Position das ganze
	 * Netto zu 0 %. Die Gewichte sind die Steuern der Maske, wo sie welche
	 * traegt, sonst die der Originalposition - beide nur fuer das Verhaeltnis.
	 * Ohne Verweis auf die Originalposition bleibt die Maske die Quelle; eine
	 * "0" bei einem Satz ueber 0 % gilt dort nicht als angewandt.
	 *
	 * @param array{net_scaled: int, own: array<int, int>, original: ?array<int, int>} $item         Die Position.
	 * @param array<int, float>                                                        $rate_percent rate_id => Satz.
	 * @param int                                                                      $richtung     1 oder -1.
	 * @return array<int, int> rate_id => Gewicht (Teilcent)
	 */
	private static function saetze_der_position( array $item, array $rate_percent, int $richtung ): array {
		$own = (array) $item['own'];
		if ( null !== $item['original'] ) {
			$saetze = array();
			$eigene = 0;
			foreach ( array_keys( (array) $item['original'] ) as $rate_id ) {
				if ( ! isset( $rate_percent[ (int) $rate_id ] ) ) {
					continue;
				}
				$saetze[ (int) $rate_id ] = isset( $own[ (int) $rate_id ] ) ? $richtung * (int) $own[ (int) $rate_id ] : 0;
				$eigene                  += abs( $saetze[ (int) $rate_id ] );
			}
			if ( 0 === $eigene && count( $saetze ) > 1 ) {
				foreach ( array_keys( $saetze ) as $rate_id ) {
					$saetze[ $rate_id ] = (int) ( $item['original'][ $rate_id ] ?? 0 );
				}
			}
			return $saetze;
		}
		$saetze = array();
		foreach ( $own as $rate_id => $betrag ) {
			$percent = $rate_percent[ (int) $rate_id ] ?? null;
			if ( null === $percent || ( 0 === (int) $betrag && $percent > 0.0 ) ) {
				continue;
			}
			$saetze[ (int) $rate_id ] = $richtung * (int) $betrag;
		}
		return $saetze;
	}

	/**
	 * Die Gebuehr einer Bestellung, wie das Zahlungs-Plugin sie in die Bestellung schreibt (Paket 5, LGP-0317-004).
	 *
	 * Das offizielle Stripe-Plugin schreibt `_stripe_fee` (Betrag in Hauptwaehrungseinheiten) und `_stripe_currency`,
	 * WooCommerce PayPal Payments `_ppcp_paypal_fees` mit `paypal_fee.value` und `paypal_fee.currency_code`. Beides ist
	 * Auskunft der Erweiterung, kein Beleg: Was sich nicht als Betrag lesen laesst, zaehlt nicht. Gebuehren fuer
	 * Erstattungen, Rueckbelastungen und Monatsgebuehren stehen ohnehin nicht darin.
	 *
	 * @param string $art             Die Art der Zahlart (`PaymentGateways::kind()`).
	 * @param mixed  $stripe_fee      `_stripe_fee`.
	 * @param mixed  $stripe_currency `_stripe_currency`.
	 * @param mixed  $ppcp_fees       `_ppcp_paypal_fees`.
	 * @return array{anbieter: string, cents: int, currency: string}|null
	 */
	public static function gebuehr_aus_meta( string $art, $stripe_fee, $stripe_currency, $ppcp_fees ): ?array {
		$betrag   = null;
		$waehrung = '';
		if ( 'stripe' === $art ) {
			$betrag   = $stripe_fee;
			$waehrung = is_string( $stripe_currency ) ? $stripe_currency : '';
		} elseif ( 'paypal' === $art && is_array( $ppcp_fees ) && is_array( $ppcp_fees['paypal_fee'] ?? null ) ) {
			$betrag   = $ppcp_fees['paypal_fee']['value'] ?? null;
			$waehrung = is_string( $ppcp_fees['paypal_fee']['currency_code'] ?? null ) ? $ppcp_fees['paypal_fee']['currency_code'] : '';
		}
		$text = is_string( $betrag ) || is_int( $betrag ) || is_float( $betrag ) ? trim( (string) $betrag ) : '';
		// Nur ein schlichter Betrag mit hoechstens zwei Nachkommastellen - alles andere zaehlt nicht (kein stiller catch:
		// die Form wird vorher geprueft, nicht der Wurf geschluckt).
		if ( 1 !== preg_match( '/^\d{1,9}(\.\d{1,2})?$/', $text ) ) {
			return null;
		}
		$cents    = Money::to_cents( $text );
		$waehrung = strtoupper( trim( $waehrung ) );
		if ( 0 === $cents || 1 !== preg_match( '/^[A-Z]{3}$/', $waehrung ) ) {
			return null;
		}
		return array(
			'anbieter' => $art,
			'cents'    => $cents,
			'currency' => $waehrung,
		);
	}

	/**
	 * Fallback PSP references from gateway metadata (Blaupause 4.3).
	 *
	 * @param \WC_Order $order The order.
	 * @return array<string, string>
	 */
	private static function psp_refs( \WC_Order $order ): array {
		$refs = array();
		// C9a-9: dieselbe Liste, aus der die Pruefliste ihr zweites Anzeichen
		// nimmt - sie stand hier als Literal und dort waere sie ein zweites
		// geworden.
		foreach ( array_keys( \Saldofest\Extf\PaymentGateways::META_EVIDENCE ) as $key ) {
			$value = (string) $order->get_meta( $key );
			if ( '' !== $value ) {
				$refs[ $key ] = $value;
			}
		}
		return $refs;
	}

	/**
	 * UTC ISO-8601 string for a Woo date, with a DETERMINISTIC substitute.
	 *
	 * Befund C3-3 und C2-22: this used to answer `gmdate()` - the moment of
	 * the call - whenever WooCommerce held no date. That is the one answer
	 * that must not be given here, and it was given three times:
	 *
	 *   * A refund without a creation date was booked into the month of the
	 *     PUSH. The local export looked for it in the month of its own date
	 *     and found it in none; the service filed it where the push happened.
	 *     The two checksums then differed for good, and every daily healing
	 *     re-derived a new "now" and a new month.
	 *   * An order without a modification date entered the period fingerprint
	 *     as "now" - a different value every day. The month reported itself
	 *     as changed every morning without anything having changed.
	 *
	 * A substitute has to be the same tomorrow: the refund inherits its
	 * parent order's date, and a missing modification date falls back to the
	 * creation date. The case is not hidden - G16 names it.
	 *
	 * @param \WC_DateTime|null $date     Source date.
	 * @param string|null       $fallback ISO-8601 UTC to use when it is absent.
	 */
	public static function gmt_iso( ?\WC_DateTime $date, ?string $fallback = null ): string {
		if ( null === $date ) {
			// Only the creation date of an ORDER has no deterministic
			// substitute - it is the anchor everything else falls back to.
			// WooCommerce writes it with the row; if it is gone, the row is
			// broken, and G16 says so.
			//
			// BEFUND A15-10, entschieden und festgehalten: `gmdate()` bleibt.
			// Es ist der EINZIGE nicht-deterministische Zeitstempel in der
			// Periodenzuordnung, und das ist keine Nachlaessigkeit, sondern
			// das Ende der Kette. Ein Ersatz muesste aus einer anderen
			// Zeitangabe DIESER Bestellung kommen - und die gibt es nicht:
			// Erstattungen erben seit C3-3 das Bestelldatum (deterministisch,
			// beide Seiten aus dieser Funktion), aber eine Bestellung ohne
			// `date_created` hat nichts, was sie erben koennte. Ein fester
			// Wert (Monatsanfang, Epoche) waere deterministisch und FALSCH;
			// er sortierte den Vorgang in einen Monat, in dem er nicht ist.
			//
			// Der Umgang damit ist deshalb kein Ersatzwert, sondern eine
			// Meldung: G16 nennt die betroffenen Vorgaenge beim Namen, der
			// Haendler sieht sie in seiner Checkliste, und nur er kann das
			// Datum in WooCommerce nachtragen. Sichtbar statt geraten.
			return null === $fallback ? gmdate( 'Y-m-d\TH:i:s\Z' ) : $fallback;
		}
		$utc = new \DateTimeImmutable( '@' . $date->getTimestamp() );
		return $utc->format( 'Y-m-d\TH:i:s\Z' );
	}

	/**
	 * Orders and refunds of the period that carry no date of their own.
	 *
	 * Befund C3-3/C2-22, the naming half: a substitute that is deterministic
	 * is still a substitute, and the merchant is the only one who can look at
	 * the row and see what happened to it.
	 *
	 * @param string $period YYYY-MM (Berlin).
	 * @return array{orders: array<int, string>, refunds: array<int, string>}
	 */
	public static function undated( string $period ): array {
		$orders  = array();
		$refunds = array();
		$versatz = 0;
		do {
			// [808]: dieselbe Monatsauswahl wie `orders()` - eine Bestellung ohne Anlagedatum liegt in keiner Datumsspanne.
			$seite   = self::buchbare_seite( $period, $versatz, 100 );
			$geladen = self::load_existing( 'shop_order', $seite['ids'] );
			$batch   = array();
			foreach ( $seite['ids'] as $stelle => $id ) {
				$order = $geladen[ $id ] ?? null;
				if ( $order instanceof \WC_Order && self::zaehlt( $order, $stelle, $seite['liste2_ab'], $seite['liste3_ab'] ) ) {
					$batch[] = $order;
				}
			}
			$teil     = self::undated_of( $batch );
			$orders   = array_merge( $orders, $teil['orders'] );
			$refunds  = array_merge( $refunds, $teil['refunds'] );
			$versatz += 100;
			$gelesen  = count( $seite['ids'] );
		} while ( 100 === $gelesen );
		return array(
			'orders'  => array_values( array_unique( $orders ) ),
			'refunds' => array_values( array_unique( $refunds ) ),
		);
	}

	/**
	 * Die undatierten Vorgaenge EINER Seite Bestellungen - in Lesereihenfolge,
	 * noch nicht entdoppelt (Paket 2, DECISIONS [752]).
	 *
	 * `undated()` stellt diese Frage Seite fuer Seite und entdoppelt am Ende; ein
	 * Monatsstand, der die Seiten in eigenen Anfragen rechnet, haengt die Ergebnisse
	 * in Seitenreihenfolge aneinander und entdoppelt genauso - `array_unique`
	 * behaelt das erste Vorkommen, also kommt dieselbe Liste heraus.
	 *
	 * @param array<int, mixed> $orders Die Bestellungen der Seite (\WC_Order; anderes wird uebergangen).
	 * @return array{orders: array<int, string>, refunds: array<int, string>}
	 */
	public static function undated_of( array $orders ): array {
		$undated = array(
			'orders'  => array(),
			'refunds' => array(),
		);
		foreach ( $orders as $order ) {
			if ( ! $order instanceof \WC_Order ) {
				continue;
			}
			// [808]: ohne Anlagedatum bucht sie zum Tag ihrer Zahlung (`Buchungstag`) - hier stand die Aenderungszeit.
			if ( null === $order->get_date_created() ) {
				$undated['orders'][] = (string) $order->get_order_number();
			}
			foreach ( $order->get_refunds() as $refund ) {
				if ( null === $refund->get_date_created() ) {
					$undated['refunds'][] = (string) $order->get_order_number();
				}
			}
		}
		return $undated;
	}
}
