<?php
/**
 * Local booking pipeline: order snapshots -> booking lines
 * (Blaupause 5.3 Buchungsmodell, 5.4 Merkmalsregeln, 5.5 OSS/igL).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- pure layer without WordPress: typed developer-facing errors; the WP layer maps their codes to escaped German UI copy.

/**
 * Turns normalized order/refund snapshots (the fixture schema of Blaupause
 * 5.7, which is also what the plugin extracts from WooCommerce) into booking
 * lines.
 *
 * Pure PHP: diese Klasse kennt WooCommerce nicht. Gefuellt wird sie von
 * `Saldofest\Export\OrderSnapshots`, das die Momentaufnahmen aus den
 * Bestellungen liest, und von den eingefrorenen Faellen unter `fixtures/`,
 * die dieselbe Gestalt haben.
 *
 * BEFUND P-8-038 (Restliste R-097): Hier stand „the WooCommerce adapter
 * feeds it in M2" - ein Versprechen aus einer Zeit, die vorbei ist. Ein
 * Kommentar im Futur ueber etwas, das es laengst gibt, laesst den naechsten
 * Leser nach einer Baustelle suchen, die keine ist.
 */
final class LinePipeline {

	/**
	 * Befund A2-7: generated from fixtures/order-statuses.json, like the
	 * service's copy. This used to be one of four hand-kept literals that no
	 * test compared.
	 *
	 * @var string[]
	 */
	private const BOOKABLE_STATUSES = OrderStatuses::BOOKABLE;


	private const OSS_BU_KEY = '240';

	/**
	 * Der BU-Schluessel einer OSS-Zeile fuer eine sonstige Leistung - etwa eine elektronische Dienstleistung
	 * (LGP-0295-001): DATEV fuehrt fuer Leistungen, die im anderen EU-Land steuerpflichtig sind, einen eigenen Schluessel
	 * neben dem der Waren. Ein E-Book an eine Privatkundin in Frankreich ist keine Lieferung von Waren.
	 *
	 * 250 und nicht 280, wie der Befund vorschlug: Blaupause 5.5 nennt fuer die sonstigen Leistungen im OSS aus
	 * DATEV-Hilfedok. 1020263 den Schluessel 250 („OSS-Leistungen"; 240 „OSS-Fernverkauf"), und dieselbe Zuordnung
	 * steht in der DATEV-Schluesseltabelle anderer Programme. Fuer 280 fand sich keine Quelle. Ein Schluessel, den DATEV
	 * nicht so kennt, waere ein Fehler in jeder Datei - deshalb gilt die dokumentierte Norm, bis die Kanzlei etwas
	 * anderes belegt.
	 */
	private const OSS_SERVICE_BU_KEY = '250';

	private const RATE_EPSILON = 0.001;

	/**
	 * Wo eine bereinigte Belegnummer in der Sammelliste steht: (roh, NUL, bereinigt) -> Stelle (LGP-2304-001). Ein
	 * Pipeline-Objekt sammelt in eine Liste; `Belegfeld::clean_into()` prueft die Stelle gegen, ehe es ihr glaubt.
	 *
	 * @var array<string, int>
	 */
	private array $beleg_index = array();

	/**
	 * How an order without a payment gateway is named wherever a gateway
	 * title is expected. WooCommerce leaves `payment_method` empty for
	 * backend-created orders and for carts a voucher covers in full; the id
	 * stays empty on the wire because that is the truth, but an empty string
	 * in a sentence is not a name (Befund A7-2). Both writers use it, so the
	 * two produce the same message for the same shop.
	 */
	public const NO_GATEWAY_TITLE = 'ohne Zahlart';

	/**
	 * Build the revenue and refund lines of a period.
	 *
	 * Paket 2 (DECISIONS [752]): seither nur noch die Zusammensetzung der
	 * Bausteine darunter - `order_entries()`, `refund_entry()`, Sortieren nach
	 * `sort_key()`, Invariante. Ein Monatsstand, der in Seiten entsteht, setzt
	 * dieselben Bausteine Seite fuer Seite zusammen (GoldenPagedPipelineTest
	 * haelt beide Wege bytegleich). Hier stand ein Zaehler `next_seq`, der ueber
	 * den ganzen Lauf mitlief; einen solchen Lauf hat eine Seite nicht.
	 *
	 * @param array<string, mixed>                                            $settings Settings JSON (Blaupause 4.5 schema).
	 * @param array<int, array<string, mixed>>                                $orders   Order snapshots of the period.
	 * @param array<int, array<string, mixed>>                                $refunds  Refund snapshots of the period.
	 * @param array<int, array<string, mixed>>                                $context_orders Earlier-month parents for refund resolution (no sale lines).
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $cleaned_refs   Collector for references the Belegfeld rule had to change (A3-1).
	 * @return BookingLine[] Lines in chronological order.
	 *
	 * @throws PipelineException On unmapped accounts or broken invariants.
	 */
	public function build_lines( array $settings, array $orders, array $refunds, array $context_orders = array(), array &$cleaned_refs = array() ): array {
		$entries       = array();
		$orders_by_num = array();
		// Befund A2-13: `order_number` is a free text field in WooCommerce and
		// carries no uniqueness - a plugin that restarts its counter per year
		// produces two orders called "1042", and the later one displaced the
		// earlier in this map. The refund was then booked against ITS payment
		// account, ITS revenue account and ITS document reference. The id is
		// in hand on both sides and was thrown away.
		$orders_by_id = array();

		// Context orders resolve refunds pointing at earlier months (G5:
		// "das ist normal") without producing sale lines of their own.
		foreach ( $context_orders as $order ) {
			$orders_by_num[ (string) $order['order_number'] ] = $order;
			$orders_by_id[ (int) $order['woo_order_id'] ]     = $order;
		}

		foreach ( array_values( $orders ) as $position => $order ) {
			$orders_by_num[ (string) $order['order_number'] ] = $order;
			$orders_by_id[ (int) $order['woo_order_id'] ]     = $order;
			foreach ( $this->order_entries( $settings, $order, $position, $cleaned_refs ) as $entry ) {
				$entries[] = $entry;
			}
		}

		foreach ( self::sorted_refunds( $refunds ) as $position => $refund ) {
			foreach ( $this->refund_entry( $settings, $refund, self::parent_for( $refund, $orders_by_id, $orders_by_num ), $position, $cleaned_refs ) as $entry ) {
				$entries[] = $entry;
			}
		}

		usort(
			$entries,
			static fn( array $a, array $b ): int => strcmp( $a['key'], $b['key'] )
		);

		$this->assert_revenue_invariant( $entries, $orders, $refunds );

		return array_map(
			static fn( array $entry ): BookingLine => $entry['line'],
			$entries
		);
	}

	/**
	 * Wohin eine Zeile im Stapel gehoert - als Zeichenkette, die so sortiert,
	 * wie der Stapel geordnet ist (Paket 2, DECISIONS [752]).
	 *
	 * Der Tag zuerst; an einem Tag alle Bestellzeilen vor allen
	 * Erstattungszeilen (Art 0 vor 1); dann die Stelle im Monat - fuer
	 * Bestellungen die Lesereihenfolge, fuer Erstattungen die von
	 * `sorted_refunds()` -; zuletzt der Rang innerhalb der Bestellung. Das ist
	 * genau die Ordnung, die der Zaehler `next_seq` ergab, nur aus dem
	 * gewonnen, was jede Seite selbst weiss.
	 *
	 * @param string $sort_date Berliner Tag `Y-m-d` der Zeile.
	 * @param int    $kind      0 Bestellung, 1 Erstattung.
	 * @param int    $position  Stelle im Monat (0-basiert).
	 * @param int    $rank      Rang innerhalb der Bestellung (0-basiert).
	 */
	public static function sort_key( string $sort_date, int $kind, int $position, int $rank ): string {
		return sprintf( '%s|%d|%09d|%04d', $sort_date, $kind, $position, $rank );
	}

	/**
	 * Die Zeilen EINER Bestellung, jede mit ihrem Schluessel - leer, wenn die
	 * Bestellung nicht gebucht wird.
	 *
	 * @param array<string, mixed>                                            $settings     Settings JSON.
	 * @param array<string, mixed>                                            $order        Order snapshot.
	 * @param int                                                             $position     Stelle der Bestellung in der Lesereihenfolge des Monats (0-basiert).
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $cleaned_refs Collector for sanitised references (A3-1).
	 * @return array<int, array{line: BookingLine, key: string}>
	 * @throws PipelineException Fremdwaehrung (R6) oder ein fehlendes Konto - wie build_lines().
	 */
	public function order_entries( array $settings, array $order, int $position, array &$cleaned_refs ): array {
		if ( ! self::wird_gebucht( $order ) ) {
			return array();
		}
		if ( 'EUR' !== $order['currency'] ) {
			throw new PipelineException(
				"Order {$order['order_number']} uses currency {$order['currency']}; Saldofest is EUR-only (R6).",
				'currency_not_eur'
			);
		}
		return $this->order_lines( $settings, $order, $position, $cleaned_refs );
	}

	/**
	 * Die Zeilen EINER Erstattung - leer, wenn sie null Euro bucht.
	 *
	 * Paket 3 ([805]): eine Liste wie bei `order_entries()`, nicht mehr eine Zeile oder null - die Erstattung einer
	 * Bestellung mit auslaendischer Steuer bucht zwei (`refund_line()`).
	 *
	 * @param array<string, mixed>                                            $settings     Settings JSON.
	 * @param array<string, mixed>                                            $refund       Refund snapshot.
	 * @param array<string, mixed>|null                                       $parent_order Die erstattete Bestellung (`parent_for()`), null wenn unbekannt.
	 * @param int                                                             $position     Stelle in der Reihenfolge von `sorted_refunds()` (0-basiert).
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $cleaned_refs Collector for sanitised references (A3-1).
	 * @return array<int, array{line: BookingLine, key: string}>
	 * @throws PipelineException `refund_orphan`, oder ein fehlendes Konto.
	 */
	public function refund_entry( array $settings, array $refund, ?array $parent_order, int $position, array &$cleaned_refs ): array {
		if ( null === $parent_order ) {
			throw new PipelineException(
				"Refund {$refund['woo_refund_id']} references unknown order {$refund['order_number']}.",
				'refund_orphan'
			);
		}
		if ( 0 === self::cents( $refund['amount_cents'], 'refund.amount_cents' ) ) {
			return array(); // Nullbetraege erzeugen keine Zeile (5.2), wie auf der Umsatzseite.
		}
		return $this->refund_line( $settings, $refund, self::mit_erstattungsbeleg( $parent_order ), $position, $cleaned_refs );
	}

	/**
	 * Der Beleg einer Erstattung (Paket 4, LGP-0423-005).
	 *
	 * Ist die Rechnung der Bestellung storniert und keine neue in Kraft, ist die Stornorechnung der Beleg der Erstattung -
	 * sie traegt die Minderung von Entgelt und Umsatzsteuer (§ 17 UStG, GoBD Rz. 61 ff.). Bis hierher buchte die
	 * Erstattung dann unter der Bestellnummer, ohne Bild, und die Stornorechnung erreichte die Kanzlei auf keinem Weg.
	 * Belegfeld 1 und das Datum der Beleginfo nennen jetzt sie; das Bild verlinkt der Monatsstand
	 * (`Monatsstand\Zusammenfuehrung`). Rein.
	 *
	 * @param array<string, mixed> $eltern Momentaufnahme der erstatteten Bestellung.
	 * @return array<string, mixed>
	 */
	public static function mit_erstattungsbeleg( array $eltern ): array {
		$storno = $eltern['invoice_storno'] ?? null;
		if ( ! is_array( $storno ) || '' === (string) ( $storno['number'] ?? '' ) || true !== ( $eltern['invoice_cancelled'] ?? false ) ) {
			return $eltern;
		}
		$eltern['invoice_number'] = (string) $storno['number'];
		$eltern['invoice_date']   = '' !== (string) ( $storno['date'] ?? '' ) ? (string) $storno['date'] : null;
		return $eltern;
	}

	/**
	 * Die erstattete Bestellung einer Erstattung.
	 *
	 * Befund C9b-5: the number map is the fallback for a refund that carries
	 * NO parent id - never for one that carries an id we did not load. An
	 * order number is free text in WooCommerce, so answering an unresolved id
	 * with "the order that happens to have the same number" is how a refund
	 * reached the wrong bank account. Unknown is unknown, and `refund_orphan`
	 * says so.
	 *
	 * @param array<string, mixed>                $refund    Refund snapshot.
	 * @param array<int, array<string, mixed>>    $by_id     Bestellungen (Kontext und Monat) nach Kennung.
	 * @param array<string, array<string, mixed>> $by_number Dieselben nach Nummer - die spaetere gewinnt.
	 * @return array<string, mixed>|null
	 */
	public static function parent_for( array $refund, array $by_id, array $by_number ): ?array {
		$parent_id = isset( $refund['parent_order_id'] ) ? (int) $refund['parent_order_id'] : 0;
		return 0 !== $parent_id
			? ( $by_id[ $parent_id ] ?? null )
			: ( $by_number[ (string) $refund['order_number'] ] ?? null );
	}

	/**
	 * Was eine Bestellung zur Erloes-Invariante beitraegt: ihren Bruttobetrag,
	 * wenn sie gebucht wird, sonst nichts.
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 */
	public static function booked_total( array $order ): int {
		return self::wird_gebucht( $order )
			? self::cents( $order['total_cents'], 'order.total_cents' )
			: 0;
	}

	/**
	 * Ob eine Bestellung gebucht wird: in einem gebuchten Status, in einem shop-eigenen mit Zahlung (`status_bucht`,
	 * [806]) - oder storniert, nachdem ihr Monat mit ihr
	 * veroeffentlicht war (`blieb_gebucht`, LGP-5156-007, [802]). Was bei der Kanzlei liegt, bleibt gebucht.
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 */
	public static function wird_gebucht( array $order ): bool {
		return in_array( (string) $order['status'], self::BOOKABLE_STATUSES, true )
			|| true === ( $order['status_bucht'] ?? false )
			|| true === ( $order['blieb_gebucht'] ?? false );
	}

	/**
	 * Die bereinigten Belegnummern einer Seite an die des Monats haengen -
	 * dieselbe Regel wie `Belegfeld::clean_into()`: ein Paar (roh, bereinigt)
	 * steht einmal da, und die erste Quelle gewinnt.
	 *
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $month Bisher gesammelt.
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $page  Die Seite, in ihrer Reihenfolge.
	 * @return array<int, array{raw: string, cleaned: string, source: string}>
	 */
	public static function merge_cleaned_refs( array $month, array $page ): array {
		// LGP-2304-001: ein Schluessel je Paar statt einer Schleife ueber den ganzen Monat je Eintrag - der Monat wird
		// hier Seite fuer Seite zusammengefuehrt, und die doppelte Schleife war quadratisch. Die Liste des Monats bleibt,
		// wie sie ist; auch Doppel in ihr (ein Index, der zu einer anderen Liste gehoerte) fasst diese Stelle nicht an.
		$bekannt = array();
		foreach ( $month as $known ) {
			$bekannt[ $known['raw'] . "\0" . $known['cleaned'] ] = true;
		}
		foreach ( $page as $note ) {
			$schluessel = $note['raw'] . "\0" . $note['cleaned'];
			if ( isset( $bekannt[ $schluessel ] ) ) {
				continue;
			}
			$bekannt[ $schluessel ] = true;
			$month[]                = $note;
		}
		return $month;
	}

	/**
	 * Die Erstattung einer Bestellung, die nicht gebucht wird - der eine Fall,
	 * den die Erloes-Invariante neben den Summen prueft. Gefragt wird nach dem
	 * Status in den Bestellungen DES MONATS (ohne Kontext), die Kennung vor der
	 * Nummer - wie in `assert_revenue_invariant()`.
	 *
	 * @param array<string, mixed>                $refund    Refund snapshot.
	 * @param array<int, array<string, mixed>>    $by_id     Bestellungen des Monats nach Kennung.
	 * @param array<string, array<string, mixed>> $by_number Dieselben nach Nummer.
	 * @return PipelineException|null Der Abbruch, den die Invariante werfen wird - oder null.
	 */
	public static function parent_not_booked( array $refund, array $by_id, array $by_number ): ?PipelineException {
		$number    = (string) $refund['order_number'];
		$parent_id = isset( $refund['parent_order_id'] ) ? (int) $refund['parent_order_id'] : 0;
		$parent    = 0 !== $parent_id && isset( $by_id[ $parent_id ] )
			? $by_id[ $parent_id ]
			: ( $by_number[ $number ] ?? null );
		if ( null === $parent || self::wird_gebucht( $parent ) ) {
			return null;
		}
		return new PipelineException(
			sprintf(
				'Refund of order %s belongs to a \'%s\' order, which is not booked. No file is written (F-S09).',
				$number,
				(string) $parent['status']
			),
			'invariant_violation'
		);
	}

	/**
	 * Die Erloes-Invariante aus Summen: gebuchte Zeilen (Soll minus Haben)
	 * gleich gebuchte Bestellungen minus Erstattungen, centgenau.
	 *
	 * @param int $line_sum Vorzeichenbehaftete Summe aller Zeilen.
	 * @param int $expected Gebuchte Bestellungen minus alle Erstattungen.
	 * @throws PipelineException When the sums do not reconcile (F-S09).
	 */
	public static function assert_invariant_sums( int $line_sum, int $expected ): void {
		if ( $line_sum !== $expected ) {
			throw new PipelineException(
				sprintf(
					'Revenue invariant violated: lines sum to %d cents, orders minus refunds are %d cents. No file is written (F-S09).',
					$line_sum,
					$expected
				),
				'invariant_violation'
			);
		}
	}

	/**
	 * Whether a tax line produces a booking line at all (Befund A1-02).
	 *
	 * The writer has skipped zero-amount lines since Befund A7-2 - a 0,00 EUR
	 * order books nothing, so demanding an account for it blocked a month
	 * over a booking that does not exist. The checklist asked the same
	 * resolver WITHOUT this guard, so R1 and R2 could go red on exactly the
	 * orders the writer ignores. One question, one place.
	 *
	 * Unreadable amounts answer TRUE on purpose: the checklist must not turn
	 * a broken value into a silent pass. The writer refuses such a line
	 * loudly; here the account is still demanded, exactly as before.
	 *
	 * @param array<string, mixed> $tax_line One tax line of an order snapshot.
	 */
	public static function tax_line_books( array $tax_line ): bool {
		return 0 !== self::tax_line_amount( $tax_line );
	}

	/**
	 * The amount a tax line would book, in cents (Befund C1-3).
	 *
	 * The arithmetic of `tax_line_books()`, named once so a second reader
	 * does not copy it: R16 asks whether it is NEGATIVE, and a hand-written
	 * `taxable_net_cents + tax_total_cents` in the checklist is exactly the
	 * duplication A1-02 was about. An unreadable amount answers 1 - not zero
	 * and not negative, so neither rule swallows it; the pipeline names it
	 * properly when it gets there.
	 *
	 * @param array<string, mixed> $tax_line One entry of the breakdown.
	 */
	public static function tax_line_amount( array $tax_line ): int {
		try {
			return self::cents( $tax_line['taxable_net_cents'] ?? null, 'tax_line.taxable_net_cents' )
				+ self::cents( $tax_line['tax_total_cents'] ?? null, 'tax_line.tax_total_cents' );
		} catch ( PipelineException $unreadable ) {
			return 1;
		}
	}

	/**
	 * Whether an order produces any booking line at all (Befund A1-02).
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 */
	public static function books_any_line( array $order ): bool {
		// Paket 3 ([801]): Ein Gutschein bucht auch ohne Umsatz - Zahlart an Gutscheinkonto, oder zurueck.
		if ( self::bucht_gutschein( $order ) ) {
			return true;
		}
		foreach ( (array) ( $order['tax_lines'] ?? array() ) as $tax_line ) {
			if ( self::tax_line_books( (array) $tax_line ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The two sums an order's tax breakdown must reproduce (Befund A1-07):
	 * gross over all buckets, and tax over all buckets. R15 holds them
	 * against the order's own two numbers.
	 *
	 * Pure, and deliberately here and not in the checklists. A1-02 has
	 * already shown what a hand-written copy of the pipeline's arithmetic in
	 * a checklist costs: two guards for one question, and they disagreed.
	 * Both sides ask this one through their own reader of the same rule.
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 * @return array{gross_cents: int, tax_cents: int}|null Null when a value cannot be read as cents.
	 */
	public static function breakdown_sums( array $order ): ?array {
		$gross = 0;
		$tax   = 0;
		try {
			foreach ( (array) ( $order['tax_lines'] ?? array() ) as $tax_line ) {
				$line   = (array) $tax_line;
				$amount = self::cents( $line['tax_total_cents'] ?? null, 'tax_line.tax_total_cents' );
				$gross += self::cents( $line['taxable_net_cents'] ?? null, 'tax_line.taxable_net_cents' ) + $amount;
				$tax   += $amount;
			}
		} catch ( PipelineException $unreadable ) {
			// An unreadable amount is refused by the pipeline itself, with a
			// message that names the field. Claiming a mismatch here would
			// print a number nobody can check.
			return null;
		}
		return array(
			'gross_cents' => $gross,
			'tax_cents'   => $tax,
		);
	}

	/**
	 * Read an amount as integer cents (Befund A-12).
	 *
	 * PHP's (int) cast turned 119.7 silently into 119, while the TypeScript
	 * twin rejects a non-integer cent amount at the API boundary. Two
	 * writers, two books - so this one refuses too. An integral float (JSON
	 * has no integer type, so 119 arrives as 119.0) is fine; 119.7 is not.
	 *
	 * @param mixed  $value Raw value from a snapshot.
	 * @param string $field Field name for the message.
	 *
	 * @throws PipelineException When the value is not an integer cent amount.
	 */
	private static function cents( $value, string $field ): int {
		if ( is_int( $value ) ) {
			return $value;
		}
		if ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value
			&& abs( $value ) <= 1.0e15 ) {
			return (int) $value;
		}
		if ( is_string( $value ) && 1 === preg_match( '/^-?\d+$/', trim( $value ) ) ) {
			return (int) trim( $value );
		}
		$shown = is_scalar( $value ) ? (string) $value : gettype( $value );
		throw new PipelineException(
			sprintf( '%s is not an integer cent amount: %s', $field, $shown ),
			'invalid_amount'
		);
	}

	/**
	 * Normative order of the booking lines one order or one refund produces
	 * (Befund N-1): the highest tax rate first, the smaller amount on a tie.
	 * Both writers apply it, so the same shop yields byte-identical files in
	 * plugin and service. WooCommerce returns its tax rows in insertion
	 * order and Postgres promises no order at all - neither is a guarantee.
	 *
	 * @param float $a_rate   Rate of the first entry.
	 * @param int   $a_amount Amount of the first entry in cents.
	 * @param float $b_rate   Rate of the second entry.
	 * @param int   $b_amount Amount of the second entry in cents.
	 */
	public static function compare_rate_then_amount( float $a_rate, int $a_amount, float $b_rate, int $b_amount ): int {
		if ( $a_rate !== $b_rate ) {
			return $b_rate <=> $a_rate;
		}
		return $a_amount <=> $b_amount;
	}

	/**
	 * Tax lines of an order in the normative order (N-1).
	 *
	 * @param array<int, array<string, mixed>> $tax_lines Tax lines as delivered.
	 * @return array<int, array<string, mixed>>
	 */
	private static function sorted_tax_lines( array $tax_lines ): array {
		$sorted = array_values( $tax_lines );
		usort(
			$sorted,
			static fn( array $a, array $b ): int => self::compare_rate_then_amount(
				(float) $a['rate_percent'],
				(int) $a['taxable_net_cents'] + (int) $a['tax_total_cents'],
				(float) $b['rate_percent'],
				(int) $b['taxable_net_cents'] + (int) $b['tax_total_cents']
			)
		);
		return $sorted;
	}

	/**
	 * Refunds in a deterministic order across refunds and rates (N-1).
	 *
	 * Oeffentlich seit Paket 2: Die Stelle einer Erstattung in dieser Ordnung ist
	 * ihr Platz im Schluessel (`sort_key()`), und ein Monatsstand in Seiten muss
	 * sie kennen, bevor er die Erstattungszeilen rechnet.
	 *
	 * @param array<int, array<string, mixed>> $refunds Refund snapshots.
	 * @return array<int, array<string, mixed>>
	 */
	public static function sorted_refunds( array $refunds ): array {
		$sorted = array_values( $refunds );
		usort(
			$sorted,
			static function ( array $a, array $b ): int {
				$by_date = (string) $a['date_created_gmt'] <=> (string) $b['date_created_gmt'];
				if ( 0 !== $by_date ) {
					return $by_date;
				}
				$by_id = (int) $a['woo_refund_id'] <=> (int) $b['woo_refund_id'];
				if ( 0 !== $by_id ) {
					return $by_id;
				}
				return self::compare_rate_then_amount(
					(float) $a['rate_percent'],
					(int) $a['amount_cents'],
					(float) $b['rate_percent'],
					(int) $b['amount_cents']
				);
			}
		);
		return $sorted;
	}

	/**
	 * Lines of one order: one per tax line (Blaupause 5.3).
	 *
	 * @param array<string, mixed>                                            $settings     Settings JSON.
	 * @param array<string, mixed>                                            $order        Order snapshot.
	 * @param int                                                             $position     Stelle der Bestellung im Monat (`sort_key()`).
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $cleaned_refs Collector for sanitised references (A3-1).
	 * @return array<int, array{line: BookingLine, key: string}>
	 */
	private function order_lines( array $settings, array $order, int $position, array &$cleaned_refs ): array {
		// Paket 3 (LGP-0285-007, [800]): Belegdatum ist der Buchungstag - der Tag der Zahlung, sonst der Bestellung.
		$date      = $this->berlin_date( Buchungstag::aus( $order ) );
		$belegfeld = $this->document_reference( $order, $cleaned_refs, 'order' );
		// Paket 3 (LGP-0221-011, LGP-0400-002, [824]): was jede Zeile dieser Bestellung in der Beleginfo traegt.
		$info  = self::beleginfo( $order, $belegfeld );
		$lines = array();

		foreach ( self::sorted_tax_lines( (array) $order['tax_lines'] ) as $tax_line ) {
			$amount = self::cents( $tax_line['taxable_net_cents'], 'tax_line.taxable_net_cents' )
				+ self::cents( $tax_line['tax_total_cents'], 'tax_line.tax_total_cents' );
			if ( 0 === $amount ) {
				// Nullbetraege erzeugen keine Zeile (5.2). Dieselbe Frage
				// stellt die Pruefliste ueber tax_line_books() (Befund A1-02).
				continue;
			}
			// Befund A7-2: the account is resolved HERE, not before the loop.
			// A 0,00 EUR order - a fully discounted cart, a free sample, a
			// backend correction - produces no line at all, so demanding an
			// account for it blocked a month over a booking that does not
			// exist. The refund side already worked this way.
			$payment_account = $this->payment_account( $settings, (string) $order['payment_method'], (string) ( $order['payment_method_title'] ?? $order['payment_method'] ) );
			$revenue         = $this->revenue_account( $settings, $order, (float) $tax_line['rate_percent'], (string) ( $tax_line['rate_country'] ?? '' ) );
			$is_oss          = $revenue['oss'];

			/*
			 * Paket 3 (LGP-0301-002, [805]): auslaendische Steuer ins Drittland - zwei Zeilen statt einer. Der Erloes netto
			 * als Ausfuhr (Kz 43; bei Leistungen Kz 45), die fremde Steuer auf ihr eigenes Konto, beide ohne BU-Schluessel
			 * und ohne EU-Felder. Ob die Kanzlei die Steuer in Kz 43 einrechnet, entscheidet sie ([797] 6, Empfehlung
			 * LGP-0286-003); das Begleitblatt sagt es.
			 */
			if ( isset( $revenue['fremdsteuer'] ) ) {
				$steuer = self::cents( $tax_line['tax_total_cents'], 'tax_line.tax_total_cents' );
				foreach ( array(
					array( $amount - $steuer, $revenue['account'], BookingText::MUSTER['bestellung'] ),
					array( $steuer, $revenue['fremdsteuer'], sprintf( BookingText::MUSTER['bestellung_steuer'], '%s', (string) $revenue['country'] ) ),
				) as list( $betrag, $konto, $muster ) ) {
					if ( 0 === $betrag ) {
						continue;
					}
					$lines[] = array(
						'line' => new BookingLine(
							$betrag,
							'S',
							$payment_account,
							(int) $konto,
							null,
							(int) $date['day'],
							(int) $date['month'],
							$belegfeld,
							BookingText::clean( sprintf( $muster, $order['order_number'] ) ),
							null,
							null,
							isset( $order['beleglink_guid'] ) && '' !== (string) $order['beleglink_guid'] ? (string) $order['beleglink_guid'] : null,
							null,
							$info['order_ref'],
							$info['invoice_date'],
							$info['transaction_id']
						),
						'key'  => self::sort_key( $date['sort'], 0, $position, count( $lines ) ),
					);
				}
				continue;
			}
			foreach ( $this->nach_leistungsart( $settings, $order, $tax_line, $amount, self::cents( $tax_line['tax_total_cents'], 'tax_line.tax_total_cents' ), self::cents( $tax_line['taxable_net_cents'], 'tax_line.taxable_net_cents' ), $revenue ) as list( $betrag, $teil_revenue ) ) {
				$teil_oss = $teil_revenue['oss'];
				// Befund A-10: the order number is freely settable in WooCommerce,
				// so the text is cleaned and shortened here instead of aborting
				// the export.
				// LGP-0265-008: das Land im Text, wie es in Feld 40 steht - Griechenland „EL“, nicht „GR“ daneben.
				$text = BookingText::clean(
					$teil_oss
						? sprintf( BookingText::MUSTER['bestellung_oss'], $order['order_number'], EuCountries::datev_code( (string) $teil_revenue['country'] ) )
						: sprintf( BookingText::MUSTER['bestellung'], $order['order_number'] )
				);

				$lines[] = array(
					'line' => new BookingLine(
						$betrag,
						'S',
						$payment_account,
						$teil_revenue['account'],
						$teil_revenue['bu_key'],
						(int) $date['day'],
						(int) $date['month'],
						$belegfeld,
						$text,
						$teil_oss ? $teil_revenue['country'] : null,
						$teil_oss ? (float) $tax_line['rate_percent'] : null,
						isset( $order['beleglink_guid'] ) && '' !== (string) $order['beleglink_guid'] ? (string) $order['beleglink_guid'] : null,
						self::ust_id( $teil_revenue, $order ),
						$info['order_ref'],
						$info['invoice_date'],
						$info['transaction_id']
					),
					'key'  => self::sort_key( $date['sort'], 0, $position, count( $lines ) ),
				);
			}
		}

		/*
		 * Paket 3 (DECISIONS [801], LGP-5156-009, LGP-0426-002): die Gutscheine der Bestellung, je eine Zeile, ohne
		 * BU-Schluessel und ohne EU-Felder.
		 *
		 * Verkauf eines Mehrzweck-Gutscheins: Zahlart an Gutscheinkonto. Kein Umsatz, keine Voranmeldung - versteuert
		 * wird die Lieferung bei der Einloesung (§ 3 Abs. 15 Satz 2 UStG).
		 *
		 * Einloesung einer Geschenkkarte: Gutscheinkonto an Zahlart, als Gegenbuchung ('H') gegen das Zahlartkonto.
		 * Die Erloeszeilen oben buchen die Lieferung mit dem vollen Entgelt auf die Zahlart; diese Zeile nimmt der
		 * Zahlart, was die Karte bezahlt hat - netto steht auf ihr, was wirklich eingegangen ist.
		 */
		$gutscheine = array(
			array( 'S', self::cents( $order['gutschein_cents'] ?? 0, 'order.gutschein_cents' ), BookingText::MUSTER['gutscheinverkauf'] ),
			array( 'H', self::cents( $order['gutschein_eingeloest_cents'] ?? 0, 'order.gutschein_eingeloest_cents' ), BookingText::MUSTER['gutscheineinloesung'] ),
		);
		foreach ( $gutscheine as list( $seite, $betrag, $text ) ) {
			if ( $betrag <= 0 ) {
				continue;
			}
			$lines[] = array(
				'line' => new BookingLine(
					$betrag,
					$seite,
					$this->payment_account( $settings, (string) $order['payment_method'], (string) ( $order['payment_method_title'] ?? $order['payment_method'] ) ),
					self::gutscheinkonto( $settings ),
					null,
					(int) $date['day'],
					(int) $date['month'],
					$belegfeld,
					BookingText::clean( sprintf( $text, $order['order_number'] ) ),
					null,
					null,
					isset( $order['beleglink_guid'] ) && '' !== (string) $order['beleglink_guid'] ? (string) $order['beleglink_guid'] : null,
					null,
					$info['order_ref'],
					$info['invoice_date'],
					$info['transaction_id']
				),
				'key'  => self::sort_key( $date['sort'], 0, $position, count( $lines ) ),
			);
		}
		return $lines;
	}

	/**
	 * Das Konto fuer ausgegebene Mehrzweck-Gutscheine - oder der rote Fund R1 mit eigenem Code (Paket 3, [801]).
	 *
	 * Ein Shop von vor der Einfuehrung kennt den Schluessel gar nicht; das heisst dasselbe wie leer: Ein Gutschein faellt
	 * nie still auf ein Erloeskonto zurueck.
	 *
	 * @param array<string, mixed> $settings Settings JSON.
	 *
	 * @throws PipelineException When no account is mapped (Pruefliste R1, `voucher_account_missing`).
	 */
	public static function gutscheinkonto( array $settings ): int {
		$account = $settings['voucher_account'] ?? null;
		if ( null === $account ) {
			throw new PipelineException(
				'Fuer verkaufte Mehrzweck-Gutscheine ist kein Gutscheinkonto hinterlegt.',
				'voucher_account_missing' // Pruefliste R1.
			);
		}
		return (int) $account;
	}

	/**
	 * Wogegen die Aufteilung nach Steuersaetzen einer Bestellung aufgehen muss (Paket 3, [801]; R15).
	 *
	 * Die Bestellsumme - ohne die verkauften Mehrzweck-Gutscheine (sie stehen in keinem Eimer) und mit dem, was eine
	 * Geschenkkarte bezahlt hat (die Erweiterung senkt die Bestellsumme, nicht die Positionen). Ohne Gutschein ist es die
	 * Bestellsumme, wie bisher. Gelesen wie R15 seine Zahlen immer las; einen unlesbaren Betrag nennt die Pipeline
	 * selbst, mit seinem Feld.
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 */
	public static function aufteilungsziel( array $order ): int {
		return (int) $order['total_cents'] - (int) ( $order['gutschein_cents'] ?? 0 ) + (int) ( $order['gutschein_eingeloest_cents'] ?? 0 );
	}

	/**
	 * Ob eine Bestellung das Gutscheinkonto braucht - fuer einen Verkauf oder eine Einloesung (Paket 3, [801]; R1).
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 */
	public static function bucht_gutschein( array $order ): bool {
		return (int) ( $order['gutschein_cents'] ?? 0 ) > 0 || (int) ( $order['gutschein_eingeloest_cents'] ?? 0 ) > 0;
	}

	/**
	 * The mirrored refund booking (Blaupause 5.3): same accounts, 'H'.
	 *
	 * @param array<string, mixed>                                            $settings     Settings JSON.
	 * @param array<string, mixed>                                            $refund       Refund snapshot.
	 * @param array<string, mixed>                                            $parent_order Snapshot of the refunded order.
	 * @param int                                                             $position     Stelle in der Reihenfolge von `sorted_refunds()`.
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $cleaned_refs Collector for sanitised references (A3-1).
	 * @return array<int, array{line: BookingLine, key: string}>
	 */
	private function refund_line( array $settings, array $refund, array $parent_order, int $position, array &$cleaned_refs ): array {
		$payment_account = $this->payment_account( $settings, (string) $parent_order['payment_method'], (string) ( $parent_order['payment_method_title'] ?? $parent_order['payment_method'] ) );
		$date            = $this->berlin_date( (string) $refund['date_created_gmt'] );
		$belegfeld       = $this->document_reference( $parent_order, $cleaned_refs, 'refund' );
		// Paket 3 (LGP-0221-011, LGP-0400-002, [824]): die Beleginfo der erstatteten Bestellung - Belegfeld 1 nennt ihren
		// Beleg, und die Kennung ist die der Zahlung, auf die sich die Erstattung beim Zahlungsdienst bezieht.
		$info = self::beleginfo( $parent_order, $belegfeld );

		/*
		 * Paket 3 ([801]): Die Erstattung eines verkauften Mehrzweck-Gutscheins mindert keinen Umsatz - der Verkauf war
		 * keiner. Sie bucht gespiegelt gegen das Gutscheinkonto, auf dem der Verkauf steht (`refund_split_from()`).
		 */
		if ( true === ( $refund['gutschein'] ?? false ) ) {
			$gutschein = array(
				'line' => new BookingLine(
					self::cents( $refund['amount_cents'], 'refund.amount_cents' ),
					'H',
					$payment_account,
					self::gutscheinkonto( $settings ),
					null,
					(int) $date['day'],
					(int) $date['month'],
					$belegfeld,
					self::erstattungstext( $refund, $parent_order, 'erstattung_gutschein' ),
					null,
					null,
					isset( $parent_order['beleglink_guid'] ) && '' !== (string) $parent_order['beleglink_guid'] ? (string) $parent_order['beleglink_guid'] : null,
					null,
					$info['order_ref'],
					$info['invoice_date'],
					$info['transaction_id']
				),
				'key'  => self::sort_key( $date['sort'], 1, $position, 0 ),
			);
			return array( $gutschein );
		}
		$revenue = $this->revenue_account( $settings, $parent_order, (float) $refund['rate_percent'] );
		$is_oss  = $revenue['oss'];

		/*
		 * Paket 3 (LGP-0301-002, [805]): Die Erstattung einer Bestellung mit auslaendischer Steuer mindert beide Konten,
		 * auf denen die Bestellung gebucht hat - den Erloes netto und die fremde Steuer. Eine Zeile auf dem
		 * Ausfuhrkonto ueber den vollen Betrag naehme der Ausfuhr die Steuer weg, die nie Erloes war.
		 */
		if ( isset( $revenue['fremdsteuer'] ) ) {
			$betrag = self::cents( $refund['amount_cents'], 'refund.amount_cents' );
			$steuer = self::cents( $refund['tax_cents'] ?? 0, 'refund.tax_cents' );
			$teile  = array();
			foreach ( array(
				array( $betrag - $steuer, $revenue['account'], 'erstattung' ),
				array( $steuer, $revenue['fremdsteuer'], 'erstattung_steuer' ),
			) as list( $teil, $konto, $muster ) ) {
				if ( 0 === $teil ) {
					continue;
				}
				$teile[] = array(
					'line' => new BookingLine(
						$teil,
						'H',
						$payment_account,
						(int) $konto,
						null,
						(int) $date['day'],
						(int) $date['month'],
						$belegfeld,
						self::erstattungstext( $refund, $parent_order, $muster, (string) $revenue['country'] ),
						null,
						null,
						isset( $parent_order['beleglink_guid'] ) && '' !== (string) $parent_order['beleglink_guid'] ? (string) $parent_order['beleglink_guid'] : null,
						null,
						$info['order_ref'],
						$info['invoice_date'],
						$info['transaction_id']
					),
					'key'  => self::sort_key( $date['sort'], 1, $position, count( $teile ) ),
				);
			}
			return $teile;
		}

		/*
		 * Paket 3 (LGP-5158-002, [829]): Hier stand immer das Erloeskonto des Satzes - die Erstattung minderte den Erloes
		 * auf dem Konto, auf dem er gebucht war. Das ist zulaessig, aber viele Kanzleien trennen Ruecksendungen und
		 * Erstattungen auf einem Erloesschmaelerungskonto (SKR03 8720/8710, SKR04 4720/4710, Automatikkonten des Satzes),
		 * um die Retourenquote in der BWA zu sehen, und buchten jede Zeile von Hand um. Traegt die Zeile des Satzes eines,
		 * bucht die Erstattung dorthin; leer bleibt alles, wie es war.
		 *
		 * Paket 4 (LGP-0400-001): Bucht die Bestellung Ware und Leistung dieses Satzes auf verschiedene Konten, mindert die
		 * Erstattung beide im Verhaeltnis der Bestellung - dieselbe Teilung wie die Umsatzzeilen (`nach_leistungsart()`).
		 * Eine Erstattung, die nur den Download zurueckgibt, mindert damit auch die Ware anteilig; das sagt [833].
		 */
		$satzzeile = self::satzzeile( $parent_order, (float) $refund['rate_percent'] );
		$zeilen    = array();
		foreach ( $this->nach_leistungsart(
			$settings,
			$parent_order,
			null === $satzzeile ? array( 'rate_percent' => (float) $refund['rate_percent'] ) : $satzzeile,
			self::cents( $refund['amount_cents'], 'refund.amount_cents' ),
			self::cents( $refund['tax_cents'] ?? 0, 'refund.tax_cents' ),
			null === $satzzeile ? 0 : self::cents( $satzzeile['taxable_net_cents'], 'tax_line.taxable_net_cents' ),
			$revenue
		) as list( $betrag, $teil_revenue ) ) {
			$teil_oss = $teil_revenue['oss'];
			$zeilen[] = array(
				'line' => new BookingLine(
					$betrag,
					'H',
					$payment_account,
					(int) ( $teil_revenue['erstattung'] ?? $teil_revenue['account'] ),
					$teil_revenue['bu_key'],
					(int) $date['day'],
					(int) $date['month'],
					$belegfeld,
					self::erstattungstext( $refund, $parent_order, $teil_oss ? 'erstattung_oss' : 'erstattung', $teil_oss ? EuCountries::datev_code( (string) $teil_revenue['country'] ) : '' ),
					$teil_oss ? $teil_revenue['country'] : null,
					$teil_oss ? (float) $refund['rate_percent'] : null,
					isset( $parent_order['beleglink_guid'] ) && '' !== (string) $parent_order['beleglink_guid'] ? (string) $parent_order['beleglink_guid'] : null,
					// LGP-0286-008: die Erstattung einer innergemeinschaftlichen Lieferung mindert sie in der ZM - mit derselben Nummer.
					self::ust_id( $teil_revenue, $parent_order ),
					$info['order_ref'],
					$info['invoice_date'],
					$info['transaction_id']
				),
				'key'  => self::sort_key( $date['sort'], 1, $position, count( $zeilen ) ),
			);
		}
		return $zeilen;
	}

	/**
	 * Die Steuerzeile einer Bestellung zu einem Satz, oder null (Paket 4, LGP-0400-001).
	 *
	 * @param array<string, mixed> $order Die Bestellung.
	 * @param float                $rate  Der Satz in Prozent.
	 * @return array<string, mixed>|null
	 */
	private static function satzzeile( array $order, float $rate ): ?array {
		foreach ( (array) ( $order['tax_lines'] ?? array() ) as $zeile ) {
			if ( is_array( $zeile ) && abs( (float) ( $zeile['rate_percent'] ?? 0 ) - $rate ) < self::RATE_EPSILON ) {
				return $zeile;
			}
		}
		return null;
	}

	/**
	 * Der Buchungstext einer Erstattung, aus einem der Erstattungsmuster in `BookingText::MUSTER`.
	 *
	 * Der Text nennt die Kennung, unter der WooCommerce die Erstattung an der Bestellung zeigt - zwei Teilerstattungen
	 * derselben Bestellung am selben Tag sind sonst zwei gleiche Zeilen, und die Kanzlei findet keine von beiden im Shop
	 * wieder -, und wie die Umsatzzeile die Art der Zeile: Gutschein, OSS mit Land, fremde Steuer mit Land. Die Muster
	 * stehen dort, wo auch die Einstellungsseite sie liest; so zeigt sie jeden Text, den der Export schreibt.
	 *
	 * @param array<string, mixed> $refund       Refund snapshot.
	 * @param array<string, mixed> $parent_order Snapshot of the refunded order.
	 * @param string               $muster       Schluessel in `BookingText::MUSTER`, einer der `erstattung…`.
	 * @param string               $land         Das Land der OSS- oder Steuerzeile, sonst leer.
	 */
	private static function erstattungstext( array $refund, array $parent_order, string $muster = 'erstattung', string $land = '' ): string {
		$kennung = (string) ( $refund['woo_refund_id'] ?? '' );
		$wer     = '' === $kennung || '0' === $kennung ? '' : $kennung . ' ';
		$text    = BookingText::MUSTER[ $muster ];
		// Kennung, Bestellung und - nur in den Mustern mit Land - das Land, so viele Werte wie das Muster Stellen hat.
		$werte = array_slice( array( $wer, (string) $parent_order['order_number'], $land ), 0, substr_count( $text, '%s' ) );
		return BookingText::clean( vsprintf( $text, $werte ) );
	}

	/**
	 * Belegbezeichner-Regel (Blaupause 5.2): the invoice number issued by
	 * Saldofest wins over the order number.
	 *
	 * @param array<string, mixed>                                            $order        Order snapshot.
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $cleaned_refs Collector for sanitised references (A3-1).
	 * @param string                                                          $source       order|refund - the sheet reports them differently.
	 */
	private function document_reference( array $order, array &$cleaned_refs, string $source ): string {
		$raw      = isset( $order['invoice_number'] ) && '' !== $order['invoice_number']
			? (string) $order['invoice_number']
			: (string) $order['order_number'];
		$fallback = 'B' . $order['woo_order_id'];
		return Belegfeld::clean_into( $cleaned_refs, $raw, $fallback, $source, $this->beleg_index );
	}

	/**
	 * Die USt-IdNr. des Abnehmers fuer Feld 40 - auf einer Zeile fuer die Zusammenfassende Meldung, sonst null
	 * (Paket 3, LGP-0286-008, DECISIONS [824]).
	 *
	 * Bis zum 17.10.2026 trug eine innergemeinschaftliche Lieferung kein Feld 40, und das Begleitblatt sagte, Saldofest
	 * uebertrage keine USt-IdNrn. DATEV bildet die ZM aber aus genau diesem Feld; ohne es ergaenzte die Kanzlei jede Zeile
	 * von Hand. Eine Nummer, die sich nicht in die Form von Feld 40 bringen laesst, bleibt draussen (`UstId::feld40()`) -
	 * DATEV meldet die Zeile dann beim Import, statt eine falsche Nummer an das Bundeszentralamt zu geben.
	 *
	 * @param array{zm?: bool, country: string} $revenue Das Erloeskonto der Zeile (`revenue_account()`).
	 * @param array<string, mixed>              $order   Die Bestellung (bei einer Erstattung: die erstattete).
	 */
	private static function ust_id( array $revenue, array $order ): ?string {
		if ( true !== ( $revenue['zm'] ?? false ) ) {
			return null;
		}
		$roh = $order['buyer_vat_id'] ?? null;
		return UstId::feld40( null === $roh ? null : (string) $roh, (string) $revenue['country'] );
	}

	/**
	 * Was eine Zeile in der Beleginfo traegt (Paket 3, LGP-0221-011, LGP-0400-002, DECISIONS [824]) - fuer jede Zeile
	 * einer Bestellung dasselbe, fuer eine Erstattung das der erstatteten Bestellung.
	 *
	 * - `order_ref`: die Bestellnummer, wie der Shop sie zeigt - wenn Belegfeld 1 sie nicht traegt, weil dort die
	 *   Rechnungsnummer steht oder die Nummer bereinigt werden musste. Bis dahin war die Bestellnummer einer Rechnung im
	 *   Stapel gar nicht sichtbar.
	 * - `invoice_date`: das Datum der Rechnung, deren Nummer in Belegfeld 1 steht. Belegdatum ist der Tag der Zahlung
	 *   ([800]); stellt der Shop die Rechnung erst beim Abschluss aus, liegt ihr Datum danach - und der Beleg, auf den
	 *   Belegfeld 1 zeigt, nannte ein anderes Datum als die Buchung, ohne dass die Datei es sagte.
	 * - `transaction_id`: die Kennung der Zahlung beim Zahlungsdienst (PayPal, Stripe, Klarna …). Die Kanzlei kommt
	 *   damit vom Auszug des Anbieters zur Buchung und zurueck, ohne den Shop (GoBD Rz. 32 f.).
	 *
	 * @param array<string, mixed> $order     Die Bestellung.
	 * @param string               $belegfeld Belegfeld 1 ihrer Zeilen.
	 * @return array{order_ref: string|null, invoice_date: string|null, transaction_id: string|null}
	 */
	private static function beleginfo( array $order, string $belegfeld ): array {
		$nummer    = (string) ( $order['order_number'] ?? '' );
		$rechnung  = isset( $order['invoice_number'] ) && '' !== (string) $order['invoice_number'];
		$datum     = (string) ( $order['invoice_date'] ?? '' );
		$kennung   = BookingText::clean( (string) ( $order['transaction_id'] ?? '' ), BookingText::BELEGINFO_MAX_LENGTH );
		$bestellnr = BookingText::clean( $nummer, BookingText::BELEGINFO_MAX_LENGTH );
		return array(
			'order_ref'      => '' !== $bestellnr && $belegfeld !== $nummer ? $bestellnr : null,
			'invoice_date'   => $rechnung && self::ist_datum( $datum ) ? $datum : null,
			// WooCommerce fuehrt ein fehlendes Kennzeichen als '' - und nach einer Anonymisierung als „0“ ([822]).
			'transaction_id' => '' !== $kennung && '0' !== $kennung ? $kennung : null,
		);
	}

	/**
	 * Ob ein Text ein Kalendertag JJJJ-MM-TT ist.
	 *
	 * @param string $datum Text.
	 */
	private static function ist_datum( string $datum ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $datum, $teile )
			&& checkdate( (int) $teile[2], (int) $teile[3], (int) $teile[1] );
	}

	/**
	 * Resolve the payment (Zahlart) account for a gateway id.
	 *
	 * BEFUND P-8-041 (Restliste R-153): HIER BUCHT DER LOKALE STAPEL SEHR
	 * WOHL AUF GELDTRANSIT.
	 *
	 * Der Befund sagte, „Geldtransit" stehe auf dem Plugin-Blatt, obwohl der
	 * lokale Stapel nie darauf buche - wie die Gebuehren- und die
	 * Sonstige-Erloes-Zeile, die P-9-001 aus genau diesem Grund auf die
	 * Dienst-Seite gestellt hat. Der Schluss traegt fuer diese Zeile nicht:
	 * Nachgesehen wurde nach dem EINSTELLUNGSNAMEN `transit_account`, und
	 * der kommt hier wirklich nicht vor - die KONTONUMMER aber sehr wohl.
	 * `PaymentGateways::FALLBACK_KIND` ist `transit` (Blaupause 5.4: „alle
	 * uebrigen → Geldtransit"), der Assistent belegt eine unbekannte Zahlart
	 * damit vor, und diese Methode liest genau diese Vorbelegung aus
	 * `payment_accounts`.
	 *
	 * Betroffen ist damit jede Bestellung auf Rechnung, per Vorkasse,
	 * Ueberweisung oder Nachnahme - in Deutschland kein Randfall. Die
	 * Kanzlei findet auf dem Plugin-Blatt also Buchungen auf Geldtransit,
	 * und die Zeile gehoert dort hin (`side => 'both'`).
	 *
	 * @param array<string, mixed> $settings      Settings JSON.
	 * @param string               $gateway_id    WooCommerce gateway id.
	 * @param string               $gateway_title Human title for the error text.
	 *
	 * @throws PipelineException When no account is mapped (Pruefliste R2).
	 */
	public function payment_account( array $settings, string $gateway_id, string $gateway_title ): int {
		foreach ( $settings['payment_accounts'] ?? array() as $entry ) {
			if ( (string) $entry['gateway_id'] === $gateway_id && null !== ( $entry['account'] ?? null ) ) {
				return (int) $entry['account'];
			}
		}
		// An order without a gateway is a real order - WooCommerce writes an
		// empty payment method for backend-created ones and for carts a
		// voucher paid in full. It needs a row like any other, and a name a
		// human recognizes; '' in the message helped nobody (Befund A7-2).
		//
		// Befund M1-7: the condition asked whether EITHER field was filled and
		// then inserted the title - including when the title itself was the
		// empty one. An order paying by 'bacs' with no title read "Fuer die
		// Zahlart '' ist kein Konto hinterlegt.", the very empty name A7-2
		// set out to avoid. The name now falls back to the id first and to the
		// stand-in second. Twin of resolvePaymentAccount() in the service.
		$title = '' !== trim( $gateway_title )
			? $gateway_title
			: ( '' !== trim( $gateway_id ) ? $gateway_id : self::NO_GATEWAY_TITLE );
		throw new PipelineException(
			"Fuer die Zahlungsart '{$title}' ist kein Konto hinterlegt.",
			'payment_account_missing', // Pruefliste R2.
			array(
				'title'      => $title,
				'gateway_id' => $gateway_id,
			)
		);
	}

	/**
	 * Die Erloeszeile eines Satzes, geteilt nach Leistungsart - wo Ware und Leistung verschieden buchen (Paket 4,
	 * LGP-0400-001).
	 *
	 * Bis hierher entschied die Bestellung als Ganzes: nur Leistungen buchten als Leistung, ein gemischter Korb ganz als
	 * Ware ([805]). Ein Buch und sein E-Book an eine Privatkundin in Frankreich standen damit beide als Fernverkauf
	 * (OSS, Schluessel 240) da - die OSS-Erklaerung trennt aber Lieferungen und Dienstleistungen, und die Kanzlei buchte
	 * den Anteil des E-Books von Hand um. Dasselbe an ein Unternehmen in der EU (innergemeinschaftliche Lieferung gegen
	 * sonstige Leistung, Kz 41 gegen Kz 21) und ins Drittland (Ausfuhr gegen nicht steuerbare Leistung). Die Rechnung
	 * trennt seit Paket 4 je Position (K/AE, LGP-0230-004); die Buchung tut es jetzt auch.
	 *
	 * Geteilt wird nur, wo die beiden Arten wirklich verschieden buchen - im Inland bleibt es eine Zeile. Der Anteil der
	 * Leistung ist ihr Netto in diesem Satz (`leistung_net_cents`, aus den Positionen) und die Steuer im selben
	 * Verhaeltnis; der Rest ist Ware. Eine Bestellung nur aus Leistungen bucht wie bisher (`nur_leistungen`).
	 *
	 * @param array<string, mixed> $settings Einstellungen.
	 * @param array<string, mixed> $order    Die Bestellung (oder bei einer Erstattung ihre Elternbestellung).
	 * @param array<string, mixed> $tax_line Die Steuerzeile des Satzes in der Bestellung.
	 * @param int                  $betrag   Der Bruttobetrag, der zu teilen ist.
	 * @param int                  $steuer   Seine Steuer.
	 * @param int                  $netto    Das Netto des Satzes in der Bestellung (Nenner des Anteils).
	 * @param array<string, mixed> $revenue  Das Konto der Bestellung als Ganzes (`revenue_account()`).
	 * @return array<int, array{0: int, 1: array<string, mixed>}> Je Teil Betrag und Konto.
	 *
	 * @throws PipelineException Wie `revenue_account()`, wenn das Konto der Leistung fehlt.
	 */
	private function nach_leistungsart( array $settings, array $order, array $tax_line, int $betrag, int $steuer, int $netto, array $revenue ): array {
		$leistung_netto = min( max( 0, (int) ( $tax_line['leistung_net_cents'] ?? 0 ) ), max( 0, $netto ) );
		if ( 0 === $leistung_netto || 0 === $netto || true === ( $order['nur_leistungen'] ?? false ) ) {
			return array( array( $betrag, $revenue ) );
		}
		$leistung = $this->revenue_account( $settings, array( 'nur_leistungen' => true ) + $order, (float) $tax_line['rate_percent'], (string) ( $tax_line['rate_country'] ?? '' ) );
		if ( $leistung['account'] === $revenue['account'] && $leistung['bu_key'] === $revenue['bu_key'] ) {
			return array( array( $betrag, $revenue ) );
		}
		$teile = self::teile_nach_anteil( $betrag, $steuer, $leistung_netto, $netto );
		$aus   = array();
		if ( 0 !== $teile[0] ) {
			$aus[] = array( $teile[0], $revenue );
		}
		if ( 0 !== $teile[1] ) {
			$aus[] = array( $teile[1], $leistung );
		}
		return $aus;
	}

	/**
	 * Rein: ein Bruttobetrag in Ware und Leistung, nach dem Anteil der Leistung am Netto (Paket 4, LGP-0400-001).
	 *
	 * Netto und Steuer werden je fuer sich im Verhaeltnis geteilt und von der Null weg gerundet (R3-04); die Ware
	 * bekommt den Rest, damit beide Teile genau den Betrag ergeben.
	 *
	 * @param int $betrag  Brutto.
	 * @param int $steuer  Seine Steuer.
	 * @param int $zaehler Netto der Leistung im Satz.
	 * @param int $nenner  Netto des Satzes.
	 * @return array{0: int, 1: int} Ware, Leistung.
	 */
	public static function teile_nach_anteil( int $betrag, int $steuer, int $zaehler, int $nenner ): array {
		if ( $nenner <= 0 || $zaehler <= 0 ) {
			return array( $betrag, 0 );
		}
		if ( $zaehler >= $nenner ) {
			return array( 0, $betrag );
		}
		$netto          = $betrag - $steuer;
		$leistung_netto = TextRules::round_half_away_from_zero( $netto * $zaehler / $nenner );
		$leistung_st    = TextRules::round_half_away_from_zero( $steuer * $zaehler / $nenner );
		$leistung       = $leistung_netto + $leistung_st;
		return array( $betrag - $leistung, $leistung );
	}

	/**
	 * Resolve the revenue account for a tax rate per the Merkmalsregeln of
	 * Blaupause 5.4/5.5.
	 *
	 * LGP-0295-001: An order made only of virtual or downloadable items
	 * (`nur_leistungen`, the rule of the invoice - `Leistungsart`) is a
	 * sonstige Leistung, not a supply of goods. Abroad at 0 % it is not
	 * taxable in Germany (Paragraf 3a Absatz 2 and 5 UStG): to an EU business
	 * Kz 21 instead of the intra-community supply (Kz 41), to a third country
	 * Kz 45 instead of the export (Kz 43). At a foreign EU rate it is an
	 * electronic service in the OSS, with DATEV key 250 instead of 240. Goods
	 * book as before; a mixed basket is split per rate into its goods and its
	 * services share wherever the two book differently (Paket 4, LGP-0400-001,
	 * `teile_nach_anteil()`).
	 *
	 * Paket 3 (LGP-0286-011, LGP-0205-001, LGP-0301-002, LGP-0205-017; DECISIONS [805]) - zwei Fragen mehr:
	 *
	 * - WOHIN, als Steuergebiet (`EuCountries::destination()`): Nordirland ist fuer Waren EU-Ausland (XI), Monaco
	 *   Frankreich, die Kanarischen Inseln, Helgoland und die uebrigen Sondergebiete sind Drittland.
	 * - WESSEN Steuer der Satz ist (`rate_country`, `Extf\Steuerland`): Ein Satz eines anderen Staats trifft nie eine
	 *   eingetragene deutsche Erloeszeile - 19 % nach Zypern ist zyprische Steuer, auch wenn die Zahl deutsch aussieht.
	 *   Ins EU-Ausland bucht er im OSS; ins Drittland ist er auslaendische Steuer: Der Erloes bucht netto als Ausfuhr
	 *   (bei Leistungen als nicht steuerbare Leistung), die Steuer auf das Konto, das die Kanzlei dafuer nennt
	 *   (`fremdsteuer`). Auf eine Lieferung im Inland - oder in ein anderes EU-Land als seines - passt er nicht; das
	 *   haelt den Monat mit eigenem Satz an (`steuerland_abweichend`), statt eine erfundene Zeile zu buchen.
	 *   Ohne bekanntes Land (ein Satz fuer alle Laender, eine eingefrorene Momentaufnahme) bleibt es bei der Zahl.
	 *
	 * @param array<string, mixed> $settings     Settings JSON.
	 * @param array<string, mixed> $order        Order snapshot (country, VAT flags, nur_leistungen).
	 * @param float                $rate         Tax rate in percent.
	 * @param string|null          $rate_country Land des Satzes; null fragt die Steuerzeilen der Bestellung (`steuerland_fuer()`).
	 * Paket 3 (LGP-5158-002, [829]): Traegt die eingetragene Zeile eines Inlandssatzes ein Erloesschmaelerungskonto
	 * (`refund_account`), steht es unter `erstattung`; die Erstattungszeile bucht darauf (`refund_line()`), die Umsatzzeile
	 * nicht.
	 *
	 * @return array{account: int, oss: bool, country: string, bu_key: string|null, fremdsteuer?: int, zm?: bool, erstattung?: int}
	 *
	 * @throws PipelineException When no account is mapped (Pruefliste R1).
	 */
	public function revenue_account( array $settings, array $order, float $rate, ?string $rate_country = null ): array {
		$country    = EuCountries::destination( $order );
		$leistung   = true === ( $order['nur_leistungen'] ?? false );
		$steuerland = strtoupper( trim( (string) ( $rate_country ?? self::steuerland_fuer( $order, $rate ) ) ) );
		// Ein Satz eines anderen Staats - der Shop hat ihn mit Land angelegt, und das Land ist nicht Deutschland.
		$fremder_satz = '' !== $steuerland && EuCountries::HOME !== $steuerland && abs( $rate ) >= self::RATE_EPSILON;

		if ( $fremder_satz && ! EuCountries::is_third_country( $country ) && ! Steuerland::gehoert_zu( $steuerland, $country ) ) {
			// LGP-0205-017: Die Steuer eines anderen Staats auf einer Lieferung, die dort nicht ankommt - meist rechnet der
			// Shop nach der Rechnungsanschrift. Eine eingetragene Zeile mit derselben Zahl waere die stille Fehlbuchung.
			throw new PipelineException(
				sprintf( 'Rate %.2f %% of %s on a delivery to %s.', $rate, $steuerland, '' !== $country ? $country : '-' ),
				'steuerland_abweichend', // Pruefliste R1.
				array(
					'rate'         => $rate,
					'country'      => $country,
					'rate_country' => $steuerland,
					'order_number' => (string) ( $order['order_number'] ?? '' ),
					'woo_order_id' => (int) ( $order['woo_order_id'] ?? 0 ),
				)
			);
		}

		// A configured German rate always wins (19 %, 7 %, custom rows) -
		// except at 0 %, where the destination country decides between three
		// different accounts (igL, Ausfuhr, Inland). A stray 0 % row in the
		// list would otherwise shadow all three and book an intra-community
		// supply onto a domestic account without a word.
		//
		// Paket 3 ([805]): und ausser der Satz ist erkennbar der eines anderen Staats - dann ist die Zahl Zufall.
		foreach ( $fremder_satz ? array() : ( $settings['revenue_accounts'] ?? array() ) as $entry ) {
			if ( abs( (float) $entry['rate'] ) < self::RATE_EPSILON ) {
				continue;
			}
			if ( abs( (float) $entry['rate'] - $rate ) < self::RATE_EPSILON && null !== ( $entry['account'] ?? null ) ) {
				// Paket 3 (LGP-5158-002, [829]): das wahlweise Erloesschmaelerungskonto der Zeile - nur hier, bei einem
				// eingetragenen Inlandssatz. OSS, igL, Ausfuhr und 0 % erstatten weiter gegen ihr Erloeskonto.
				$erstattung = $entry['refund_account'] ?? null;
				return self::erloes( (int) $entry['account'], $country )
					+ ( null === $erstattung || '' === $erstattung ? array() : array( 'erstattung' => (int) $erstattung ) );
			}
		}

		if ( abs( $rate ) < self::RATE_EPSILON ) {
			$is_eu_foreign = EuCountries::is_eu_foreign( $country );
			// Befund A-12: !empty() treated the STRING "no" as true, while the
			// TypeScript twin compares strictly. Two writers, two books.
			if ( $is_eu_foreign && true === ( $order['is_vat_exempt'] ?? false ) ) {
				if ( $leistung ) {
					// LGP-0295-001: nicht steuerbar, Kz 21 - und in der ZM als sonstige Leistung.
					return self::erloes(
						self::konto(
							$settings,
							'zero_rate_eu_service_account',
							'Fuer sonstige Leistungen an EU-Unternehmen (0 %, nicht steuerbar) ist kein Erloeskonto hinterlegt.',
							'revenue_account_missing_eu_service', // Pruefliste R1.
							$country
						),
						$country
					) + array( 'zm' => true );
				}
				// LGP-0286-008 ([824]): beide Zeilen gehoeren in die Zusammenfassende Meldung und tragen in Feld 40 die
				// USt-IdNr. des Abnehmers (`ust_id()`).
				return self::erloes(
					self::konto(
						$settings,
						'zero_rate_eu_b2b_account',
						'Fuer innergemeinschaftliche Lieferungen (0 %) ist kein Erloeskonto hinterlegt.',
						'revenue_account_missing_igl', // Pruefliste R1.
						$country
					),
					$country
				) + array( 'zm' => true );
			}
			if ( EuCountries::is_third_country( $country ) ) {
				if ( $leistung ) {
					// LGP-0295-001: nicht steuerbar, Kz 45 - keine Ausfuhr, denn ausgefuehrt wird kein Gegenstand.
					return self::erloes(
						self::konto(
							$settings,
							'zero_rate_third_country_service_account',
							'Fuer sonstige Leistungen ins Drittland (0 %, nicht steuerbar) ist kein Erloeskonto hinterlegt.',
							'revenue_account_missing_third_country_service', // Pruefliste R1.
							$country
						),
						$country
					);
				}
				return self::erloes(
					self::konto(
						$settings,
						'zero_rate_export_account',
						'Fuer steuerfreie Ausfuhren (0 %) ist kein Erloeskonto hinterlegt.',
						'revenue_account_missing_export', // Pruefliste R1.
						$country
					),
					$country
				);
			}
			// Befund K-3: this was a dead end. The rule demanded an account
			// for the domestic zero rate, the settings form had no field for
			// it, and the "Beheben" link led to a page where the demanded
			// input did not exist. G10 calls the same case legitimate three
			// lines further down (Paragraf 12 Absatz 3 UStG), and a
			// Kleinunternehmer shop that calculates no tax at all meets it on
			// EVERY order - so its export was blocked from day one.
			return self::erloes(
				self::konto(
					$settings,
					'zero_rate_domestic_account',
					"Fuer den Steuersatz 0 % (Lieferland {$country}) ist kein Erloeskonto hinterlegt.",
					'revenue_account_missing_zero',
					$country
				),
				$country
			);
		}

		// Paket 3 ([805]): Ein deutscher Satz (mit Land DE angelegt) ohne eingetragene Zeile ist weder OSS noch
		// auslaendische Steuer - er braucht seine Erloeszeile, wie im Inland.
		$deutscher_satz = EuCountries::HOME === $steuerland;

		// Paket 3 (LGP-0301-002, [797] 6, [805]): Steuer auf einer Lieferung ins Drittland, die keine deutsche ist -
		// britische VAT bis 135 £, Schweizer MWST, norwegische MVA. Aus deutscher Sicht bleibt es eine steuerfreie
		// Ausfuhr (bei Leistungen: nicht steuerbar); die fremde Steuer bucht auf ihr eigenes Konto.
		if ( EuCountries::is_third_country( $country ) && ! $deutscher_satz ) {
			$netto = $leistung
				? self::konto(
					$settings,
					'zero_rate_third_country_service_account',
					'Fuer sonstige Leistungen ins Drittland (0 %, nicht steuerbar) ist kein Erloeskonto hinterlegt.',
					'revenue_account_missing_third_country_service', // Pruefliste R1.
					$country
				)
				: self::konto(
					$settings,
					'zero_rate_export_account',
					'Fuer steuerfreie Ausfuhren (0 %) ist kein Erloeskonto hinterlegt.',
					'revenue_account_missing_export', // Pruefliste R1.
					$country
				);
			return self::erloes( $netto, $country ) + array(
				'fremdsteuer' => self::konto(
					$settings,
					'foreign_tax_account',
					'Fuer auslaendische Umsatzsteuer (Drittland) ist kein Konto hinterlegt.',
					'foreign_tax_account_missing', // Pruefliste R1.
					$country
				),
			);
		}

		// Foreign rate with an EU destination => OSS (Blaupause 5.4/5.5).
		if ( EuCountries::is_eu_foreign( $country ) && ! $deutscher_satz ) {
			if ( $leistung ) {
				// LGP-0295-001: eine elektronische Dienstleistung, im anderen EU-Land steuerpflichtig - Schluessel 250.
				return array(
					'account' => self::konto(
						$settings,
						'oss_service_account',
						'Fuer OSS-Bestellungen elektronischer Dienstleistungen ist kein Erloeskonto hinterlegt.',
						'revenue_account_missing_oss_service', // Pruefliste R1 (OSS-Zeile).
						$country
					),
					'oss'     => true,
					'country' => $country,
					'bu_key'  => self::OSS_SERVICE_BU_KEY,
				);
			}
			return array(
				'account' => self::konto(
					$settings,
					'oss_revenue_account',
					'Fuer OSS-Bestellungen ist kein Erloeskonto hinterlegt.',
					'revenue_account_missing_oss', // Pruefliste R1 (OSS-Zeile).
					$country
				),
				'oss'     => true,
				'country' => $country,
				'bu_key'  => self::OSS_BU_KEY,
			);
		}

		throw new PipelineException(
			sprintf( 'Fuer den Steuersatz %.2f %% ist kein Erloeskonto hinterlegt.', $rate ),
			'revenue_account_missing_rate',
			array(
				'rate'    => $rate,
				'country' => $country,
			)
		);
	}

	/**
	 * Das Land eines Satzes der Bestellung, aus ihren Steuerzeilen (Paket 3, [805]) - fuer Erstattungen und die
	 * Pruefliste, die nur den Satz in der Hand haben.
	 *
	 * Tragen zwei Zeilen derselben Bestellung denselben Satz mit verschiedenen Laendern, ist es unbekannt (''): Dann
	 * entscheidet die Zahl, wie bisher - geraten wird nicht.
	 *
	 * @param array<string, mixed> $order Order snapshot.
	 * @param float                $rate  Satz in Prozent.
	 */
	public static function steuerland_fuer( array $order, float $rate ): string {
		$gefunden = null;
		foreach ( (array) ( $order['tax_lines'] ?? array() ) as $line ) {
			if ( abs( (float) ( $line['rate_percent'] ?? 0.0 ) - $rate ) >= self::RATE_EPSILON ) {
				continue;
			}
			$land = strtoupper( trim( (string) ( $line['rate_country'] ?? '' ) ) );
			if ( null !== $gefunden && $gefunden !== $land ) {
				return '';
			}
			$gefunden = $land;
		}
		return $gefunden ?? '';
	}

	/**
	 * Ein Erloes ausserhalb des OSS: ohne BU-Schluessel und ohne EU-Felder.
	 *
	 * @param int    $account Konto.
	 * @param string $country Lieferland.
	 * @return array{account: int, oss: bool, country: string, bu_key: string|null}
	 */
	private static function erloes( int $account, string $country ): array {
		return array(
			'account' => $account,
			'oss'     => false,
			'country' => $country,
			'bu_key'  => null,
		);
	}

	/**
	 * Das Konto aus einem benannten Einstellungsfeld - oder der rote Fund R1 mit seinem eigenen Code.
	 *
	 * Ein Shop von vor der Einfuehrung eines Feldes kennt den Schluessel gar nicht; das heisst dasselbe wie leer
	 * (LGP-0295-001): Eine Leistung faellt nie still auf das Konto der Ware zurueck.
	 *
	 * @param array<string, mixed> $settings Settings JSON.
	 * @param string               $field    Einstellungsfeld.
	 * @param string               $message  Entwickler-Nachricht (der deutsche Satz steht in `PipelineMessages`).
	 * @param string               $code     Befundcode.
	 * @param string               $country  Lieferland.
	 *
	 * @throws PipelineException When the field holds no account.
	 */
	private static function konto( array $settings, string $field, string $message, string $code, string $country ): int {
		$account = $settings[ $field ] ?? null;
		if ( null === $account ) {
			throw new PipelineException( $message, $code, array( 'country' => $country ) );
		}
		return (int) $account;
	}

	/**
	 * Convert a UTC ISO timestamp to Europe/Berlin calendar parts (Blaupause 4.9).
	 *
	 * @param string $utc_iso ISO 8601 timestamp in UTC.
	 * @return array{day: string, month: string, sort: string}
	 */
	private function berlin_date( string $utc_iso ): array {
		$dt = ( new \DateTimeImmutable( $utc_iso, new \DateTimeZone( 'UTC' ) ) )
			->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) );
		return array(
			'day'   => $dt->format( 'd' ),
			'month' => $dt->format( 'm' ),
			'sort'  => $dt->format( 'Y-m-d' ),
		);
	}

	/**
	 * Invariant (b) of Blaupause 5.6.3: revenue lines minus refund lines must
	 * equal gross orders minus refunds - cent-exact or no file.
	 *
	 * Befund A2-7: it was blind to the one difference that mattered. Orders
	 * were added FILTERED by status and refunds subtracted UNFILTERED, so the
	 * check only asked whether the lines match the set it was handed - never
	 * whether that set was right. This side dropped a cancelled order's refund
	 * in the adapter and the service booked it; both were smooth with their
	 * own numbers, and the two files differed by a line.
	 *
	 * @param array<int, array{line: BookingLine}> $entries Built entries.
	 * @param array<int, array<string, mixed>>     $orders  Order snapshots.
	 * @param array<int, array<string, mixed>>     $refunds Refund snapshots.
	 *
	 * @throws PipelineException When the sums do not reconcile (F-S09).
	 */
	private function assert_revenue_invariant( array $entries, array $orders, array $refunds ): void {
		$by_number = array();
		// Befund A2-13: also by id, and the id wins. Two orders called "1042"
		// made the later one answer for the earlier, and the wrong parent
		// status decides whether this invariant refuses the file.
		$by_id    = array();
		$expected = 0;
		foreach ( $orders as $order ) {
			$by_number[ (string) $order['order_number'] ] = $order;
			$by_id[ (int) $order['woo_order_id'] ]        = $order;
			$expected                                    += self::booked_total( $order );
		}
		$line_sum = 0;
		foreach ( $entries as $entry ) {
			$line      = $entry['line'];
			$line_sum += ( 'S' === $line->debit_credit ? 1 : -1 ) * $line->amount_cents;
		}
		foreach ( $refunds as $refund ) {
			$not_booked = self::parent_not_booked( $refund, $by_id, $by_number );
			if ( null !== $not_booked ) {
				throw $not_booked;
			}
			$expected -= self::cents( $refund['amount_cents'], 'refund.amount_cents' );
		}
		self::assert_invariant_sums( $line_sum, $expected );
	}
}
