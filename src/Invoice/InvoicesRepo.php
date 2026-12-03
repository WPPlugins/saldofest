<?php
/**
 * Access to the saldofest_invoices table (Blaupause 4.x plugin persistence).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Export\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Invoice metadata rows. Issued documents are immutable: rows are only
 * inserted (invoice, cancellation) or updated in their delivery fields.
 */
final class InvoicesRepo {

	public const TYPE_INVOICE      = 'invoice';
	public const TYPE_CANCELLATION = 'cancellation';

	public const FORMAT_ZUGFERD   = 'zugferd';
	public const FORMAT_XRECHNUNG = 'xrechnung';

	/**
	 * Thrown when the unique dedupe key rejects a second document for the
	 * same subject (Befund D-8).
	 */
	public const DUPLICATE = 'invoice_duplicate';

	/**
	 * Thrown when the unique NUMBER rejects the row - a different fault
	 * entirely (Befund B-2).
	 *
	 * `saldofest_invoices` traegt zwei eindeutige Schluessel (`Install.php`):
	 * `number` und `dedupe_key`. Der Name `DUPLICATE` meint nur den zweiten -
	 * "ein zweiter Beleg zum selben Gegenstand", und `Issuer` antwortet darauf
	 * mit dem vorhandenen Beleg. Bei einer Kollision auf der NUMMER gibt es
	 * keinen vorhandenen Beleg; die Antwort war `ok = true, id = 0` - Erfolg
	 * fuer einen Beleg, den es nicht gibt, und die Bestellung stand danach in
	 * keiner Aufgabenliste.
	 *
	 * Eine Nummer kollidiert, wenn Zaehlerzeile und Belegtabelle
	 * auseinanderlaufen: Teilwiederherstellung aus einer Sicherung, ein
	 * geklonter Staging-Shop auf derselben Datenbank, eine von Hand
	 * angefasste Zaehlerzeile.
	 */
	public const NUMBER_COLLISION = 'invoice_number_collision';

	/**
	 * The uniqueness a database can enforce and a check-then-act cannot:
	 * one regular invoice per order, one cancellation per invoice. The
	 * trigger checked first and acted afterwards, outside any transaction,
	 * so two simultaneous calls produced two documents with two numbers.
	 *
	 * Paket 4 (LGP-6011-021): Nach einem Storno ist eine neue Rechnung zur selben Bestellung moeglich - der Rat „storniert
	 * neu ausstellen“ fuehrte bis dahin in eine Sackgasse, weil `invoice:<Bestellung>` vergeben blieb. Die Folgerechnung
	 * traegt die Zahl der stornierten Rechnungen davor (`invoice:<Bestellung>:<n>`); zwei gleichzeitige Klicks ziehen
	 * dieselbe Zahl, und die Datenbank laesst nur einen durch.
	 *
	 * @param string $type      TYPE_INVOICE or TYPE_CANCELLATION.
	 * @param int    $order_id  Woo order id (regular invoice).
	 * @param int    $cancels   Cancelled invoice row id (cancellation).
	 * @param int    $folge     Stornierte Rechnungen dieser Bestellung vor dieser (regular invoice).
	 */
	public static function dedupe_key( string $type, int $order_id, int $cancels = 0, int $folge = 0 ): string {
		if ( self::TYPE_CANCELLATION === $type ) {
			return 'cancel:' . $cancels;
		}
		return 0 === $folge ? 'invoice:' . $order_id : 'invoice:' . $order_id . ':' . $folge;
	}

	/**
	 * Ob Saldofest je eine Rechnung ausgestellt hat - einmal je Anfrage gefragt (Paket 3, LGP-0334-006).
	 *
	 * @var bool|null
	 */
	private static ?bool $gibt_es_welche = null;

	/**
	 * Hat Saldofest in diesem Shop je eine Rechnung ausgestellt?
	 *
	 * Die Frage, ob eine Bestellung eine Rechnung in Kraft hat, haengt nicht am heutigen Schalter: Wer die
	 * Rechnungsstellung abschaltet, hat seine ausgestellten Rechnungen trotzdem verschickt. Damit ein Shop, der nie eine
	 * ausgestellt hat, nicht je Bestellung eine leere Tabelle befragt, steht diese eine Frage davor.
	 */
	public static function gibt_es_welche(): bool {
		if ( null === self::$gibt_es_welche ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table, one row at most, once per request.
			self::$gibt_es_welche = null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', self::table() ) );
		}
		return self::$gibt_es_welche;
	}

	/**
	 * Vergessen, was `gibt_es_welche()` gemerkt hat - nach dem Ausstellen und in Proben.
	 */
	public static function vergiss(): void {
		self::$gibt_es_welche = null;
	}

	/**
	 * Fully qualified table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'saldofest_invoices';
	}

	/**
	 * Die zwei Wegspalten einer gelesenen Zeile werden absolut (A10-11).
	 *
	 * Gespeichert wird seit Schemastand 9 der Weg IM Archiv. Wer eine Zeile
	 * liest, bekommt weiterhin den vollen Weg - jede Stelle dahinter bleibt
	 * unveraendert, und ein Umzug des Dokumentenstamms ist eine Frage, die
	 * nur noch hier gestellt wird.
	 *
	 * Ein Wert, der aus dem Archiv herausfuehrt, wird zu null (A11-01).
	 *
	 * @param array<string, mixed>|null $row Rohzeile.
	 * @return array<string, mixed>|null
	 */
	private static function hydrate( ?array $row ): ?array {
		if ( null === $row ) {
			return null;
		}
		foreach ( array( 'pdf_path', 'xml_path' ) as $column ) {
			if ( array_key_exists( $column, $row ) ) {
				$row[ $column ] = Storage::locate( null === $row[ $column ] ? null : (string) $row[ $column ] );
			}
		}
		return $row;
	}

	/**
	 * Dasselbe fuer eine Liste.
	 *
	 * @param array<int, array<string, mixed>> $rows Rohzeilen.
	 * @return array<int, array<string, mixed>>
	 */
	private static function hydrate_all( array $rows ): array {
		return array_map( static fn( array $row ): array => (array) self::hydrate( $row ), $rows );
	}

	/**
	 * Insert an issued document row (inside the numbering transaction).
	 *
	 * @param array<string, mixed> $row Column values.
	 *
	 * @throws \RuntimeException With the message self::DUPLICATE when the dedupe key already exists,
	 *                           self::NUMBER_COLLISION when the number does, or
	 *                           'invoice_insert_failed' for any other refused insert.
	 */
	public static function insert( array $row ): int {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own plugin table.
		$inserted = $wpdb->insert(
			self::table(),
			array(
				'woo_order_id'           => $row['woo_order_id'],
				'number'                 => $row['number'],
				'type'                   => $row['type'],
				'cancels_invoice_id'     => $row['cancels_invoice_id'] ?? null,
				'issue_date'             => $row['issue_date'],
				'period'                 => $row['period'],
				'currency'               => $row['currency'] ?? 'EUR',
				'total_gross_cents'      => $row['total_gross_cents'],
				'total_tax_cents'        => $row['total_tax_cents'],
				'format'                 => $row['format'],
				'leitweg_id'             => $row['leitweg_id'] ?? null,
				'xml_path'               => null === ( $row['xml_path'] ?? null ) ? null : Storage::relative( (string) $row['xml_path'] ),
				'pdf_path'               => null === ( $row['pdf_path'] ?? null ) ? null : Storage::relative( (string) $row['pdf_path'] ),
				'sha256'                 => $row['sha256'],
				'sha256_xml'             => $row['sha256_xml'] ?? null,
				'dedupe_key'             => $row['dedupe_key'] ?? null,
				'validation_status'      => $row['validation_status'],
				'validation_report_json' => $row['validation_report_json'] ?? null,
				// Paket 4 (LGP-0418-001): die Daten des Belegs, die ein Storno spiegelt.
				'invoice_data'           => $row['invoice_data'] ?? null,
				'delivery_status'        => $row['delivery_status'] ?? 'not_sent',
				'created_at'             => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $previous );
		if ( false === $inserted ) {
			$key = (string) ( $row['dedupe_key'] ?? '' );
			throw new \RuntimeException(
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- outcome_for() returns one of three stable CODES (DUPLICATE, NUMBER_COLLISION, 'invoice_insert_failed'), and Issuer.php compares getMessage() against those constants with ===. Wrapping the code in esc_html() would make the thrown value depend on the escaper instead of the constant - a silent break of that comparison the day a code gains a character esc_html touches. The German sentence is picked from the code at display time, already escaped.
				self::outcome_for( $error, '' === $key ? null : self::find_by_dedupe_key( $key ) )
			);
		}
		self::$gibt_es_welche = true;
		return (int) $wpdb->insert_id;
	}

	/**
	 * WELCHE der beiden Eindeutigkeiten hat abgelehnt? Eine reine Regel
	 * (Befund B-2).
	 *
	 * Bis hierher hiess JEDER Fehlertext mit dem Wort "duplicate"
	 * `DUPLICATE` - also "ein zweiter Beleg zum selben Gegenstand". Das ist
	 * fuer den einen der beiden Schluessel richtig und fuer den anderen
	 * falsch, und die falsche Haelfte endete bei `ok = true, id = 0`.
	 *
	 * Drei Signale, nach Verlaesslichkeit geordnet:
	 *
	 *   1. Der Fehlertext nennt den Schluessel beim Namen. MySQL 8 stellt den
	 *      Tabellennamen davor ("saldofest_invoices.dedupe_key"), MariaDB nicht -
	 *      beide meinen dasselbe, und die Regel haengt nicht daran.
	 *   2. Nennt er keinen, entscheidet die vorhandene Zeile zum
	 *      Dedupe-Schluessel. Das ist die namensunabhaengige Haelfte, die
	 *      schon im alten Code stand und die bessere ist.
	 *   3. Sonst: ein gewoehnlicher Fehlschlag.
	 *
	 * Die Regel muss nicht unfehlbar sein. `Issuer` fragt nach dem ROLLBACK
	 * noch einmal nach - und DIESE Lesung ist verlaesslich, weil die
	 * Transaktion dann zu Ende ist. Was hier entschieden wird, entscheidet
	 * deshalb ueber den Namen im Protokoll, nicht ueber "Erfolg".
	 *
	 * @param string                    $error    `$wpdb->last_error`.
	 * @param array<string, mixed>|null $existing Zeile zum Dedupe-Schluessel, oder null.
	 * @return string DUPLICATE, NUMBER_COLLISION oder 'invoice_insert_failed'.
	 */
	public static function outcome_for( string $error, ?array $existing ): string {
		$lower = strtolower( $error );
		$key   = '';
		if ( 1 === preg_match( '/for key [\'"`]?(?:[^\'"`.]+\.)?([a-z_]+)/', $lower, $treffer ) ) {
			$key = $treffer[1];
		}
		if ( 'dedupe_key' === $key ) {
			return self::DUPLICATE;
		}
		if ( 'number' === $key ) {
			return self::NUMBER_COLLISION;
		}
		if ( null !== $existing ) {
			return self::DUPLICATE;
		}
		return str_contains( $lower, 'duplicate' ) ? self::NUMBER_COLLISION : 'invoice_insert_failed';
	}

	/**
	 * One row by its dedupe key - the existing document a second call gets
	 * back instead of a second number (Blaupause 5.4 (i)).
	 *
	 * @param string $key Dedupe key.
	 * @return array<string, mixed>|null
	 */
	public static function find_by_dedupe_key( string $key ): ?array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE dedupe_key = %s', self::table(), $key ),
			ARRAY_A
		);
		// phpcs:enable
		return self::hydrate( is_array( $row ) ? $row : null );
	}

	/**
	 * Re-check the stored hashes against the files on disk. The value was
	 * written once and only ever displayed - a stored checksum nobody
	 * verifies proves nothing (Befund D-8). It now also covers the XML,
	 * which the old hash ignored entirely.
	 *
	 * @param array<string, mixed> $row saldofest_invoices row.
	 * @return array{pdf: string, xml: string} 'ok' | 'changed' | 'missing' | 'unknown'
	 */
	public static function verify_files( array $row ): array {
		return array(
			'pdf' => self::verify_one( (string) ( $row['pdf_path'] ?? '' ), (string) ( $row['sha256'] ?? '' ) ),
			'xml' => self::verify_one( (string) ( $row['xml_path'] ?? '' ), (string) ( $row['sha256_xml'] ?? '' ) ),
		);
	}

	/**
	 * Outcome for one file.
	 *
	 * @param string $path     Absolute file path.
	 * @param string $expected Stored SHA-256.
	 */
	private static function verify_one( string $path, string $expected ): string {
		if ( '' === $expected ) {
			// Documents issued before the hash covered this file.
			return 'unknown';
		}
		if ( '' === $path || ! is_readable( $path ) ) {
			return 'missing';
		}
		return hash_equals( $expected, (string) hash_file( 'sha256', $path ) ) ? 'ok' : 'changed';
	}

	/**
	 * Ob eine Rechnungsnummer schon eine Zeile hat - ueber den eindeutigen Schluessel, ohne das Archiv zu lesen (Paket 4,
	 * Durchsicht, `ArchiveIntegrity::sperre_vor_ziehung()`).
	 *
	 * @param string $nummer Rechnungsnummer.
	 */
	public static function nummer_vergeben( string $nummer ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table, identifier through %i.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE number = %s LIMIT 1', self::table(), $nummer ) );
	}

	/**
	 * One row by id.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ),
			ARRAY_A
		);
		// phpcs:enable
		return self::hydrate( is_array( $row ) ? $row : null );
	}

	/**
	 * All invoices of an order, newest first.
	 *
	 * @param int $woo_order_id Order id.
	 * @return array<int, array<string, mixed>>
	 */
	public static function for_order( int $woo_order_id ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM %i WHERE woo_order_id = %d ORDER BY id DESC', self::table(), $woo_order_id ),
			ARRAY_A
		);
		// phpcs:enable
		return self::hydrate_all( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Welche der Bestellungen einen Beleg haben - Rechnung oder Storno -, in Stuecken zu je 500 (Paket 4, LGP-0422-002).
	 *
	 * @param int[] $ids Bestellkennungen.
	 * @return int[]
	 */
	public static function mit_beleg( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$aus = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own plugin table; `{$platz}` sind gezaehlte Platzhalter, keine Werte.
		foreach ( array_chunk( $ids, 500 ) as $teil ) {
			$platz   = implode( ', ', array_fill( 0, count( $teil ), '%d' ) );
			$treffer = $wpdb->get_col(
				$wpdb->prepare( "SELECT DISTINCT woo_order_id FROM %i WHERE woo_order_id IN ({$platz})", array_merge( array( self::table() ), $teil ) )
			);
			foreach ( is_array( $treffer ) ? $treffer : array() as $kennung ) {
				$aus[] = (int) $kennung;
			}
		}
		// phpcs:enable
		return $aus;
	}

	/**
	 * Wie viele Rechnungen einer Bestellung storniert sind - die Folgenummer der naechsten (Paket 4, LGP-6011-021).
	 *
	 * @param int $woo_order_id Die Bestellung.
	 */
	public static function stornierte_rechnungen( int $woo_order_id ): int {
		return count( self::cancelled_ids( self::for_order( $woo_order_id ) ) );
	}

	/**
	 * The invoices a cancellation in this list withdraws.
	 *
	 * Pure, and expects the COMPLETE row set of an order - a cancellation
	 * that is not in the list cannot be seen, and a partial list would
	 * therefore answer "not cancelled" for a document that is.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows of saldofest_invoices.
	 * @return array<int, bool> Row ids of cancelled invoices, as a set.
	 */
	public static function cancelled_ids( array $rows ): array {
		$cancelled = array();
		foreach ( $rows as $row ) {
			if ( self::TYPE_CANCELLATION === ( $row['type'] ?? '' ) && null !== ( $row['cancels_invoice_id'] ?? null ) ) {
				$cancelled[ (int) $row['cancels_invoice_id'] ] = true;
			}
		}
		return $cancelled;
	}

	/**
	 * The invoice that is in force for an order (Befund A1-18).
	 *
	 * Three callers used to ask this question and all three asked it wrong:
	 * the local batch (`OrderSnapshots`), the Belegbilder package
	 * (`ExportService`) and the wire push that feeds the hosted edition
	 * (`OrderPush`). Each took the newest row of type `invoice` and never
	 * looked for the cancellation next to it. So Belegfeld 1 carried the
	 * number of a withdrawn document - in both editions - and its PDF went
	 * into the Belegbilder package: a receipt the Kanzlei books against and
	 * the merchant has already cancelled. The one screen that DID know the
	 * rule was the invoice list, which is where it now comes from.
	 *
	 * The number is not "the newest invoice", it is "the invoice
	 * nobody has withdrawn", and the dedupe key allows exactly one regular
	 * invoice per order (`invoice:<order_id>`): once it is cancelled, the
	 * order has none, and the booking falls back to the order number.
	 *
	 * Pure, over the complete row set of ONE order - see `cancelled_ids()`.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows of one order, newest first.
	 * @return array<string, mixed>|null
	 */
	public static function in_force( array $rows ): ?array {
		$cancelled = self::cancelled_ids( $rows );
		foreach ( $rows as $row ) {
			if ( self::TYPE_INVOICE !== ( $row['type'] ?? '' ) ) {
				continue;
			}
			if ( isset( $cancelled[ (int) ( $row['id'] ?? 0 ) ] ) ) {
				continue;
			}
			return $row;
		}
		return null;
	}

	/*
	 * Was this order's invoice withdrawn and not replaced? (Befund A1-18)
	 *
	 * The state the companion sheet has to name: the order books under its
	 * ORDER number, because the document that would otherwise stand in
	 * Belegfeld 1 has been cancelled and the dedupe key allows no second one.
	 *
	 * BEFUND M-3: HIER STAND `invoice_withdrawn( int $woo_order_id ): bool`,
	 * und sie fuhr `for_order()` ein zweites Mal. Ihr einziger Leser -
	 * `OrderSnapshots::order_snapshot()` - hatte die Zeilen zu dem Zeitpunkt
	 * schon in der Hand, weil er eine Zeile darueber die Rechnungsnummer
	 * daraus gelesen hatte. Zwei Abfragen je Bestellung, zehntausendmal im
	 * Monat eines erfolgreichen Shops.
	 *
	 * Eine Methode, die wie eine FRAGE aussieht und eine ABFRAGE ist, laedt
	 * genau dazu ein; solange sie im Baum steht, schreibt der naechste Leser
	 * sie wieder neben ein `for_order()`, und beide Zeilen sehen fuer sich
	 * richtig aus. Die REGEL bleibt und zieht zu ihrem Leser um: „es gab
	 * einen Beleg und keiner ist in Kraft" steht jetzt dort, wo der
	 * Zeilensatz ohnehin liegt. `EineFrageJeBestellungTest` haelt, dass die
	 * Tuer nicht wieder aufgeht.
	 */

	/** Status einer Bestellung, unter denen eine Rechnung keine Buchung mehr hat - im Speicher geschrieben, mit `wc-`. */
	private const OHNE_BUCHUNG_STATUS = array( 'wc-cancelled', 'wc-failed', 'trash' );

	/**
	 * Die Rechnungen eines Monats, die gelten, deren Bestellung aber storniert, fehlgeschlagen, im Papierkorb oder
	 * geloescht ist - die Kandidaten der Pruefregel G47.
	 *
	 * Eine Abfrage am Speicher, keine Bestellung wird geladen: Der Monat einer Rechnung ist ihre Spalte `period` (Tag der
	 * Ausstellung, deutsche Zeit), und der Status der Bestellung steht in der Tabelle der Speicherart. Ob eine stornierte
	 * Bestellung trotzdem gebucht blieb, weil ihr Monat vor der Stornierung veroeffentlicht war, fragt der Aufrufer
	 * (`Checks\Shopfakten::rechnungen_ohne_buchung()`). Hoechstens 500 - mehr nennt kein Satz.
	 *
	 * @param string $period JJJJ-MM.
	 * @param bool   $hpos   Ob WooCommerce die Bestellungen in seinen eigenen Tabellen fuehrt.
	 * @return array<int, array{id: int, number: string, woo_order_id: int, status: string|null}> `status` null: geloescht.
	 */
	public static function in_kraft_ohne_buchung( string $period, bool $hpos ): array {
		global $wpdb;
		if ( ! self::gibt_es_welche() ) {
			return array();
		}
		$platz = implode( ', ', array_fill( 0, count( self::OHNE_BUCHUNG_STATUS ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table against the order table of the storage in use; `{$platz}` are counted placeholders, no values.
		$zeilen = $hpos
			? $wpdb->get_results(
				$wpdb->prepare(
					"SELECT i.id AS id, i.number AS number, i.woo_order_id AS woo_order_id, o.status AS status, o.id AS gibt FROM %i i LEFT JOIN %i o ON o.id = i.woo_order_id WHERE i.type = %s AND i.period = %s AND NOT EXISTS ( SELECT 1 FROM %i c WHERE c.cancels_invoice_id = i.id ) AND ( o.id IS NULL OR o.status IN ({$platz}) ) ORDER BY i.id LIMIT 500",
					array_merge( array( self::table(), $wpdb->prefix . 'wc_orders', self::TYPE_INVOICE, $period, self::table() ), self::OHNE_BUCHUNG_STATUS )
				),
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare(
					"SELECT i.id AS id, i.number AS number, i.woo_order_id AS woo_order_id, p.post_status AS status, p.ID AS gibt FROM %i i LEFT JOIN %i p ON p.ID = i.woo_order_id WHERE i.type = %s AND i.period = %s AND NOT EXISTS ( SELECT 1 FROM %i c WHERE c.cancels_invoice_id = i.id ) AND ( p.ID IS NULL OR p.post_status IN ({$platz}) ) ORDER BY i.id LIMIT 500",
					array_merge( array( self::table(), $wpdb->posts, self::TYPE_INVOICE, $period, self::table() ), self::OHNE_BUCHUNG_STATUS )
				),
				ARRAY_A
			);
		// phpcs:enable
		$aus = array();
		foreach ( is_array( $zeilen ) ? $zeilen : array() as $zeile ) {
			$aus[] = array(
				'id'           => (int) $zeile['id'],
				'number'       => (string) $zeile['number'],
				'woo_order_id' => (int) $zeile['woo_order_id'],
				'status'       => null === ( $zeile['gibt'] ?? null ) ? null : (string) $zeile['status'],
			);
		}
		return $aus;
	}

	/**
	 * Has this order ever had a regular invoice? (idempotence of the trigger)
	 *
	 * A DIFFERENT question from `in_force()`, and the difference is the whole
	 * point of both: a cancelled invoice is not in force, but the order has
	 * had one - the dedupe key `invoice:<order_id>` allows exactly one, and
	 * an issuing trigger that asked `in_force()` here would try to write a
	 * second and be refused by the database. Named, so that the one shape
	 * `for_order()` has left in this plugin is `in_force( for_order() )` and
	 * nobody has to judge a bare loop again.
	 *
	 * @param int $woo_order_id Order id.
	 */
	public static function has_invoice( int $woo_order_id ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE woo_order_id = %d AND type = %s LIMIT 1',
				self::table(),
				$woo_order_id,
				self::TYPE_INVOICE
			)
		);
		// phpcs:enable
		return null !== $found;
	}

	/**
	 * Invoices that were never delivered, oldest first (Befund K-4).
	 *
	 * Its own query rather than a filter over the newest rows: an invoice
	 * that slipped past delivery is exactly the one that must not fall out of
	 * a listing window, and "oldest first" makes the sweep work off the
	 * backlog instead of circling the newest few.
	 *
	 * @param string $before_gmt Only rows created before this UTC timestamp.
	 * @param string $now_gmt    Now, for the F-E03 ladder (A5-7).
	 * @param int    $limit      Maximum rows.
	 * @param string $ab_gmt     Only rows created at or after this UTC timestamp - nach einem Umzug, solange der
	 *                           Händler über das Vorherige nicht entschieden hat (Bauplan „Richtiger Shop“, E4).
	 * @return array<int, array<string, mixed>>
	 */
	public static function undelivered( string $before_gmt, string $now_gmt, int $limit = 25, string $ab_gmt = '1000-01-01 00:00:00' ): array {
		global $wpdb;
		// Befund A5-7: `failed` stand hier nicht, und damit gab es die
		// F-E03-Leiter aus 6.1 gar nicht - eine abgelehnte Zustellung
		// wurde NIE wieder angefasst, nur der Knopf "Erneut senden"
		// blieb. Wiederholt wird, was faellig ist; ist die Leiter zu
		// Ende, steht `delivery_next_attempt_at` auf NULL und die Zeile
		// bleibt als Aufgabe stehen.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		// BEFUND B-5: Was ein anderer Feger gerade in der Hand hat, gehoert
		// nicht in diese Liste. Sonst verbraucht ein Lauf sein Budget von 25
		// Zeilen an Rechnungen, die schon jemand versendet - und meldet danach
		// "noch etwas offen", obwohl nichts offen ist. Abgelaufene
		// Inanspruchnahmen fallen zurueck: Kein laufender Versand kann so alt
		// sein (dieselbe Bauart wie `Storage::is_stale_temp()`).
		$claim_before_gmt = gmdate( 'Y-m-d H:i:s', (int) strtotime( $now_gmt . ' UTC' ) - self::CLAIM_STALE_S );
		$rows             = $wpdb->get_results(
			$wpdb->prepare(
				// Paket 4 (LGP-0231-015): Eine Rechnung, die inzwischen storniert ist, geht nicht mehr hinaus - das Netz
				// schickte sie sonst nach dem Storno an den Kaeufer, als gelte sie.
				'SELECT t.* FROM %i t
				 WHERE (t.delivery_claimed_at IS NULL OR t.delivery_claimed_at <= %s)
				   AND t.created_at >= %s
				   AND ( (t.delivery_status = %s AND t.created_at <= %s)
				      OR (t.delivery_status = %s AND t.delivery_next_attempt_at IS NOT NULL AND t.delivery_next_attempt_at <= %s) )
				   AND NOT EXISTS ( SELECT 1 FROM %i c WHERE c.cancels_invoice_id = t.id )
				 ORDER BY t.id ASC LIMIT %d',
				self::table(),
				$claim_before_gmt,
				$ab_gmt,
				'not_sent',
				$before_gmt,
				'failed',
				$now_gmt,
				self::table(),
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable
		return self::hydrate_all( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * The WHERE clause of the listing, as fragments plus their values.
	 *
	 * Befund 6-21: `status` stood in the docblock of `query()` and was
	 * never read - the tab filtered the RESULT in PHP, after the cap of
	 * 200 rows had already been applied. In a shop past its two-hundredth
	 * invoice "Zustellung fehlgeschlagen" therefore searched the newest
	 * two hundred and answered "nichts gefunden" for the one document the
	 * merchant was looking for. A filter that silently searches a window
	 * is worse than no filter.
	 *
	 * Paket 4 (LGP-0418-013): und die Belegart (`beleg`, siehe `beleg_bedingung()`).
	 *
	 * @param array{period?: string, status?: string, search?: string, beleg?: string} $filter Filters.
	 * @return array{sql: string, params: array<int, mixed>}
	 */
	private static function listing_where( array $filter ): array {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array();
		if ( isset( $filter['period'] ) && '' !== $filter['period'] ) {
			$where[]  = 'period = %s';
			$params[] = $filter['period'];
		}
		// Paket 4 (LGP-0421-008): ein ganzes Jahr - fuer das Archiv zum Mitnehmen.
		if ( isset( $filter['jahr'] ) && 1 === preg_match( '/^\d{4}$/', (string) $filter['jahr'] ) ) {
			$where[]  = 'period LIKE %s';
			$params[] = $wpdb->esc_like( (string) $filter['jahr'] ) . '-%';
		}
		if ( isset( $filter['status'] ) && '' !== $filter['status'] ) {
			$where[]  = 'delivery_status = %s';
			$params[] = (string) $filter['status'];
		}
		if ( isset( $filter['search'] ) && '' !== $filter['search'] ) {
			$like = '%' . $wpdb->esc_like( (string) $filter['search'] ) . '%';
			// Paket 4 (LGP-0418-004): auch die BESTELLNUMMER, die der Haendler sieht - mit einem Plugin fuer fortlaufende
			// Bestellnummern ist sie nicht die interne Kennung, und die Suche fand die Rechnung nicht. Sie steht seit
			// Schema 19 in den Daten des Belegs.
			$where[]  = '(number LIKE %s OR woo_order_id = %d OR invoice_data LIKE %s)';
			$params[] = $like;
			$params[] = (int) $filter['search'];
			$params[] = '%' . $wpdb->esc_like( '"order_number":"' . trim( (string) $filter['search'] ) . '"' ) . '%';
		}
		$beleg = self::beleg_bedingung( (string) ( $filter['beleg'] ?? '' ), self::table() );
		if ( null !== $beleg ) {
			$where[] = $beleg['sql'];
			$params  = array_merge( $params, $beleg['params'] );
		}
		return array(
			'sql'    => implode( ' AND ', $where ),
			'params' => $params,
		);
	}

	/** Die Belegarten, nach denen die Liste filtert (Paket 4, LGP-0418-013). */
	public const BELEGARTEN = array( 'gueltig', 'storniert', 'storno' );

	/**
	 * Die Bedingung fuer eine Belegart - oder null fuer „alle“. Rein (Paket 4, LGP-0418-013).
	 *
	 * Der Filter neben der Liste filterte nur die Zustellung; die Spalte daneben zeigt auch „Storniert“. Wer fuer die
	 * Kanzlei alle Stornos eines Monats suchte, musste blaettern, und unter „Versendet“ standen aufgehobene Rechnungen.
	 * Storniert ist eine Rechnung, auf die eine Stornorechnung verweist - dieselbe Regel wie `cancelled_ids()`.
	 *
	 * @param string $beleg `gueltig`, `storniert`, `storno` oder leer.
	 * @param string $table Die Tabelle.
	 * @return array{sql: string, params: array<int, string>}|null
	 */
	public static function beleg_bedingung( string $beleg, string $table ): ?array {
		$aufgehoben = 'id IN (SELECT s.cancels_invoice_id FROM %i s WHERE s.type = %s AND s.cancels_invoice_id IS NOT NULL)';
		switch ( $beleg ) {
			case 'gueltig':
				return array(
					'sql'    => 'type = %s AND NOT ' . $aufgehoben,
					'params' => array( self::TYPE_INVOICE, $table, self::TYPE_CANCELLATION ),
				);
			case 'storniert':
				return array(
					'sql'    => 'type = %s AND ' . $aufgehoben,
					'params' => array( self::TYPE_INVOICE, $table, self::TYPE_CANCELLATION ),
				);
			case 'storno':
				return array(
					'sql'    => 'type = %s',
					'params' => array( self::TYPE_CANCELLATION ),
				);
			default:
				return null;
		}
	}

	/**
	 * Filterable listing for the invoice tab.
	 *
	 * @param array{period?: string, status?: string, search?: string} $filter Filters.
	 * @param int                                                      $limit  Maximum rows.
	 * @param int                                                      $offset Rows to skip (paging, Befund 6-21).
	 * @return array<int, array<string, mixed>>
	 */
	public static function query( array $filter = array(), int $limit = 200, int $offset = 0 ): array {
		global $wpdb;
		$clause = self::listing_where( $filter );
		$params = array_merge( array( self::table() ), $clause['params'], array( $limit, max( 0, $offset ) ) );
		$sql    = 'SELECT * FROM %i WHERE ' . $clause['sql'] . ' ORDER BY id DESC LIMIT %d OFFSET %d';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own plugin table, every value runs through wpdb::prepare with the placeholders assembled above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$params ), ARRAY_A );
		// phpcs:enable
		return self::hydrate_all( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Ein Stapel Belege ab einer Kennung, aufsteigend (Befund C5-10).
	 *
	 * Die taegliche Archivpruefung fuhr `query( array(), 10000 )` - also die
	 * juengsten zehntausend, jeden Tag dieselben. Fuer alles darueber meldete
	 * sie "vollstaendig", ohne je hingesehen zu haben: Ein Shop mit mehr
	 * Belegen bekam fuer seinen aelteren Bestand nie wieder eine Antwort.
	 *
	 * Aufsteigend nach `id` und nicht ueber `OFFSET`, weil ein Archiv waechst:
	 * Bei absteigender Sortierung ruecken alte Zeilen mit jedem neuen Beleg
	 * nach hinten, und ein Zeiger auf eine Position zeigt am naechsten Tag auf
	 * etwas anderes. Eine Kennung verschiebt sich nicht.
	 *
	 * @param int $after_id Nur Zeilen mit groesserer Kennung.
	 * @param int $limit    Hoechstens so viele.
	 * @return array<int, array<string, mixed>>
	 */
	public static function batch_after( int $after_id, int $limit ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own plugin table, every value runs through wpdb::prepare.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d',
				self::table(),
				max( 0, $after_id ),
				max( 1, $limit )
			),
			ARRAY_A
		);
		// phpcs:enable
		return self::hydrate_all( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * How many rows the same filter matches - the number the pager needs,
	 * and the number the screen was missing entirely (Befund 6-21).
	 *
	 * @param array{period?: string, status?: string, search?: string} $filter Filters.
	 */
	public static function count_matching( array $filter = array() ): int {
		global $wpdb;
		$clause = self::listing_where( $filter );
		$params = array_merge( array( self::table() ), $clause['params'] );
		$sql    = 'SELECT COUNT(*) FROM %i WHERE ' . $clause['sql'];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own plugin table, every value runs through wpdb::prepare with the placeholders assembled above.
		$count = (int) $wpdb->get_var( $wpdb->prepare( $sql, ...$params ) );
		// phpcs:enable
		return $count;
	}

	/**
	 * Every drawn invoice number, nothing else.
	 *
	 * One column, no limit, no row objects: the completeness half of
	 * `ArchiveIntegrity` needs the numbers and only the numbers, and it runs
	 * on every render of the tab. Reading whole rows for that turned the
	 * screen into a 1,8-Sekunden-Seite (8.2 budget 300 ms over baseline)
	 * before this existed.
	 *
	 * @return array<int, string>
	 */
	public static function numbers(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table, identifier through %i.
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT number FROM %i', self::table() ) );
		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	/**
	 * Update delivery outcome fields of a row (the only mutable columns).
	 *
	 * @param int                  $id     Row id.
	 * Paket 4 (LGP-0231-014): mit der Adresse, an die die Mail ging (`delivered_to`, Schema 20). Ein Zustand ohne
	 * Versand setzt sie zurueck wie `delivered_at`.
	 *
	 * @param array<string, mixed> $fields delivery_status/delivered_at/delivered_to/delivery_error.
	 */
	public static function update_delivery( int $id, array $fields ): void {
		global $wpdb;
		$werte   = array(
			'delivery_status'          => $fields['delivery_status'],
			'delivered_at'             => $fields['delivered_at'] ?? null,
			'delivery_error'           => $fields['delivery_error'] ?? null,
			// A5-7: die F-E03-Leiter. Wer den Zustand setzt, sagt auch,
			// der wievielte Versuch es war und wann der naechste faellig
			// ist - sonst waere die Leiter eine zweite Wahrheit neben
			// dem Zustand.
			'delivery_attempts'        => (int) ( $fields['delivery_attempts'] ?? 0 ),
			'delivery_next_attempt_at' => $fields['delivery_next_attempt_at'] ?? null,
			'delivered_to'             => '' !== (string) ( $fields['delivered_to'] ?? '' ) ? (string) $fields['delivered_to'] : null,
		);
		$formate = array( '%s', '%s', '%s', '%d', '%s', '%s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$ok = $wpdb->update( self::table(), $werte, array( 'id' => $id ), $formate, array( '%d' ) );
		if ( false === $ok ) {
			// In der Minute nach einem Update kann die Spalte noch fehlen (die Wanderung laeuft in einer anderen Anfrage).
			// Ohne den Zustand ginge die Rechnung beim naechsten Lauf ein zweites Mal hinaus - also ohne die Adresse.
			unset( $werte['delivered_to'] );
			array_pop( $formate );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
			$wpdb->update( self::table(), $werte, array( 'id' => $id ), $formate, array( '%d' ) );
		}
	}

	/**
	 * Wie lange eine Inanspruchnahme gilt, in Sekunden (Befund B-5).
	 *
	 * Dieselbe Bauart wie `Storage::is_stale_temp()` fuer Dateien: keine
	 * Schaetzung, wie lange ein Versand dauert, sondern ein Abstand davon.
	 * `wp_mail()` faellt an jedem Zeitlimit lange vorher; zehn Minuten kann
	 * kein laufender Versand halten.
	 *
	 * Ohne diese Rueckholung waere die Inanspruchnahme eine neue haengende
	 * Sperre, und das waere kein Fortschritt (CLAUDE.md §10: "Eine Heilung,
	 * die eine fremde Hand braucht, ist keine.").
	 */
	public const CLAIM_STALE_S = 600;

	/**
	 * Wie viele Rechnungen aus der Zeit vor einem Umzug noch nicht zugestellt
	 * sind (Bauplan „Richtiger Shop“, E4) - die nicht verschickten und die,
	 * deren Wiederholung noch läuft.
	 *
	 * @param string $grenze_gmt Erste Abweichung der Adresse, UTC.
	 */
	public static function offen_vor( string $grenze_gmt ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$anzahl = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i
				 WHERE created_at < %s
				   AND (delivery_status = %s OR (delivery_status = %s AND delivery_next_attempt_at IS NOT NULL))',
				self::table(),
				$grenze_gmt,
				'not_sent',
				'failed'
			)
		);
		// phpcs:enable
		return (int) $anzahl;
	}

	/**
	 * „Nicht nachholen“: Die Rechnungen aus der Zeit vor dem Umzug gehen von
	 * hier nicht mehr hinaus (Bauplan „Richtiger Shop“, E4).
	 *
	 * Kein eigener Zustand: Die Zeile wird `failed` mit einem Satz, der sagt
	 * warum, und ohne nächsten Versuch. Der Feger greift sie nicht mehr auf, und
	 * „Erneut senden“ bleibt für den Fall, dass der Händler sich irrt.
	 *
	 * @param string $grenze_gmt Erste Abweichung der Adresse, UTC.
	 * @return int Betroffene Zeilen.
	 */
	public static function vorher_uebergehen( string $grenze_gmt ): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table, one decision for a group of rows.
		$betroffen = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i
				    SET delivery_status = %s, delivery_next_attempt_at = NULL, delivery_error = %s
				  WHERE created_at < %s
				    AND (delivery_status = %s OR (delivery_status = %s AND delivery_next_attempt_at IS NOT NULL))',
				self::table(),
				'failed',
				__( 'Nicht von hier verschickt: Nach dem Umzug haben Sie angegeben, dass der bisherige Server diese Rechnung erledigt hat. Mit „Erneut senden“ geht sie trotzdem hinaus.', 'saldofest' ),
				$grenze_gmt,
				'not_sent',
				'failed'
			)
		);
		// phpcs:enable
		return (int) $betroffen;
	}

	/**
	 * Eine Zustellung in Anspruch nehmen - die Datenbank entscheidet, nicht
	 * der Prozess (Befund B-5).
	 *
	 * DER FEHLER, DEN DAS BEHEBT. Der Zustellfeger las die faelligen Zeilen
	 * und rief fuer jede `Delivery::send()`; auf `sent` gesetzt wurde die
	 * Zeile erst NACHDEM `wp_mail()` zurueckgekehrt war. Zwischen "gelesen"
	 * und "gesetzt" lag der ganze Mailversand, und es gab keine
	 * Inanspruchnahme dazwischen. Zwei ueberlappende Laeufe schickten dieselbe
	 * Rechnung zweimal an dieselbe Kundin - und ueberlappende Laeufe sind bei
	 * WP-Cron der Normalfall: zwei Haken zeigen auf dieselbe Funktion,
	 * `wp-cron.php` ist oeffentlich erreichbar, und die `doing_cron`-Sperre
	 * ist eine Transiente, kein Riegel.
	 *
	 * EINE einzige bedingte Anweisung, zwei Bedingungen:
	 *
	 *   - der Zustand ist noch der, den der Aufrufer gelesen hat (ein anderer
	 *     Lauf, der inzwischen fertig wurde, hat ihn auf `sent` gesetzt), und
	 *   - die Zeile ist frei oder die letzte Inanspruchnahme ist abgelaufen.
	 *
	 * Nur wer GENAU EINE betroffene Zeile zurueckbekommt, versendet.
	 *
	 * Die Marke wird nach dem Versand NICHT geloescht: Der Zustandswechsel auf
	 * `sent` oder `failed` ist die eigentliche Freigabe, und die erste Sprosse
	 * der F-E03-Leiter liegt bei 15 Minuten - weit hinter der Verfallszeit.
	 * Ein Loeschen waere sogar schaedlich: Ein zweiter Lauf, der die Zeile
	 * VORHER gelesen hat, faende sie wieder frei.
	 *
	 * @param int    $id     Zeilen-Id.
	 * @param string $status Der Zustand, den der Aufrufer gelesen hat.
	 * @param int    $now    Unix-Sekunden, die als jetzt gelten.
	 * @return bool Ob diese Zeile jetzt uns gehoert.
	 */
	public static function claim_delivery( int $id, string $status, int $now ): bool {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table, conditional claim.
		$betroffen = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET delivery_claimed_at = %s
				  WHERE id = %d
				    AND delivery_status = %s
				    AND (delivery_claimed_at IS NULL OR delivery_claimed_at <= %s)',
				self::table(),
				gmdate( 'Y-m-d H:i:s', $now ),
				$id,
				$status,
				gmdate( 'Y-m-d H:i:s', $now - self::CLAIM_STALE_S )
			)
		);
		// phpcs:enable
		return 1 === (int) $betroffen;
	}

	/**
	 * Every stored file path this archive knows (Befund A09-04).
	 *
	 * Used to answer the question nobody asked: liegt im Verzeichnis eine
	 * Datei, zu der es KEINE Zeile gibt? Eine solche Datei ist entweder ein
	 * Rest eines abgebrochenen Laufs - harmlos - oder der Beleg einer
	 * Rechnung, deren Zeile jemand entfernt hat. Der zweite Fall ist der,
	 * gegen den ein Archiv ueberhaupt geprueft wird.
	 *
	 * Paket 4 (LGP-6005-019): nur die Zeilen ab einem Tag. Die Frage stellt sich fuer die Ordner zweier Jahre; gelesen
	 * wurde jede Zeile seit Beginn, ohne Grenze - bei 30 000 Rechnungen 60 000 Wege.
	 *
	 * @param string $ab Erster Rechnungstag, `Y-m-d`.
	 * @return array<int, string>
	 */
	public static function all_paths( string $ab ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'saldofest_invoices';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT pdf_path, xml_path FROM %i WHERE issue_date >= %s', $table, $ab ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			foreach ( array( 'pdf_path', 'xml_path' ) as $column ) {
				$path = Storage::locate( (string) ( $row[ $column ] ?? '' ) );
				if ( null !== $path ) {
					$out[] = $path;
				}
			}
		}
		return $out;
	}

	/**
	 * Wann der älteste Beleg entstand, Unix-Sekunden - oder null bei leerem Archiv (Paket 2, Schritt 5.9).
	 */
	public static function aeltester_beleg(): ?int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$roh = $wpdb->get_var( $wpdb->prepare( 'SELECT MIN(created_at) FROM %i', self::table() ) );
		// phpcs:enable
		if ( null === $roh || '' === (string) $roh ) {
			return null;
		}
		$zeit = strtotime( (string) $roh . ' UTC' );
		return false === $zeit ? null : $zeit;
	}

	/**
	 * Wie viele Belege das Archiv haelt.
	 */
	public static function count(): int {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) );
		// phpcs:enable
	}

	/**
	 * Die Monate, in denen es Rechnungen gibt, neueste zuerst (P-10-038) -
	 * fuer den Monatsfilter der Rechnungsliste. Die Spalte `period` traegt
	 * einen Index; die Frage liest keine einzige Zeile.
	 *
	 * @return array<int, string> Perioden als `YYYY-MM`.
	 */
	public static function periods(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table.
		$werte = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT period FROM %i ORDER BY period DESC', self::table() ) );
		// phpcs:enable
		return array_map( 'strval', is_array( $werte ) ? $werte : array() );
	}

	/**
	 * Welche Belege ein Bild fuer den Dienst haben - fuer `bilder_nach()` und `bilder_stand()` gleich (Paket 4,
	 * LGP-0423-005): eine Stornorechnung; eine Rechnung, die niemand storniert hat; eine stornierte Rechnung, wenn keine
	 * andere Rechnung derselben Bestellung in Kraft ist. Platzhalter: %s Storno, %s Rechnung, %i Tabelle, %i Tabelle,
	 * %s Rechnung, %i Tabelle.
	 */
	private const BELEGBILD_BEDINGUNG = '( i.type = %s OR ( i.type = %s AND ( NOT EXISTS ( SELECT 1 FROM %i c WHERE c.cancels_invoice_id = i.id )'
		. ' OR NOT EXISTS ( SELECT 1 FROM %i x WHERE x.woo_order_id = i.woo_order_id AND x.type = %s'
		. ' AND NOT EXISTS ( SELECT 1 FROM %i c2 WHERE c2.cancels_invoice_id = x.id ) ) ) ) )';

	/**
	 * Die nächsten Rechnungen für die Rechnungsbilder (Paket 2, Schritt 5.4; Bauplan „Weg zum Dienst“, E11): aufsteigend
	 * nach Kennung hinter dem Zeiger, ab dem ersten Monat, den der Dienst beobachtet.
	 *
	 * Nur Belege mit PDF, auf die eine Zeile zeigen kann (LGP-0226-022): Der Dienst wählt die Bilder eines Monats über die
	 * Nummer, die eine Zeile nennt (`bild` im Monatsstand), und verwendet keine anderen - einen Beleg ohne Zeile zu
	 * übertragen hieße, Käuferdaten ohne Zweck an einen Auftragsverarbeiter zu geben. Paket 4 (LGP-0423-005): Das sind
	 * Rechnungen in Kraft, Stornorechnungen (der Beleg der Erstattung) und eine stornierte Rechnung ohne Nachfolgerin (der
	 * Beleg des Verkaufs); eine stornierte Rechnung, die eine neue ersetzt hat, bleibt im Shop. Bis zum 12.10.2026 stand hier
	 * `ids_with_pdf()` - jede Datei seit Beginn, und davon die ersten 500 (LGP-1007-004).
	 *
	 * @param int    $nach  Nur Kennungen größer als diese.
	 * @param string $ab    Erster Monat (`JJJJ-MM`).
	 * @param int    $limit Höchstens so viele.
	 * @return array<int, array<string, mixed>>
	 */
	public static function bilder_nach( int $nach, string $ab, int $limit ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own plugin table, every value runs through wpdb::prepare; the count includes the placeholders of BELEGBILD_BEDINGUNG, which the sniff cannot read.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT i.* FROM %i i WHERE i.id > %d AND i.pdf_path IS NOT NULL AND i.period >= %s'
					. ' AND ' . self::BELEGBILD_BEDINGUNG
					. ' ORDER BY i.id ASC LIMIT %d',
				self::table(),
				max( 0, $nach ),
				$ab,
				self::TYPE_CANCELLATION,
				self::TYPE_INVOICE,
				self::table(),
				self::table(),
				self::TYPE_INVOICE,
				self::table(),
				max( 1, $limit )
			),
			ARRAY_A
		);
		// phpcs:enable
		return self::hydrate_all( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Wie viele Rechnungen die Rückfüllung umfasst und wie viele davon noch hinter dem Zeiger liegen - für den
	 * Fortschritt im Abgleich-Reiter (E11). Dieselbe Auswahl wie `bilder_nach()`.
	 *
	 * @param int    $nach Der Zeiger.
	 * @param string $ab   Erster Monat (`JJJJ-MM`).
	 * @return array{gesamt: int, offen: int}
	 */
	public static function bilder_stand( int $nach, string $ab ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own plugin table, every value runs through wpdb::prepare; the count includes the placeholders of BELEGBILD_BEDINGUNG, which the sniff cannot read.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS gesamt, COALESCE( SUM( i.id > %d ), 0 ) AS offen FROM %i i'
					. ' WHERE i.pdf_path IS NOT NULL AND i.period >= %s'
					. ' AND ' . self::BELEGBILD_BEDINGUNG,
				max( 0, $nach ),
				self::table(),
				$ab,
				self::TYPE_CANCELLATION,
				self::TYPE_INVOICE,
				self::table(),
				self::table(),
				self::TYPE_INVOICE,
				self::table()
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'gesamt' => (int) ( is_array( $row ) ? $row['gesamt'] : 0 ),
			'offen'  => (int) ( is_array( $row ) ? $row['offen'] : 0 ),
		);
	}
}
