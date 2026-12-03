<?php
/**
 * Invoice numbering under a row lock: every number exactly once, no gap on a
 * failure, a forward jump set by the merchant is logged (Blaupause 5.9.3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Export\Storage;
use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Pattern rendering plus the transactional number draw. Order is fixed by
 * the blueprint: validate first, then draw the number, stage the files, write
 * the row and commit; a failure up to the COMMIT rolls back and the number is
 * not consumed. After the COMMIT the number IS issued - a failure while the
 * files take their final names is logged (`invoice_file_missing`) and healed by
 * the nightly sweep, it rolls nothing back (Paket 4, LGP-0230-003, LGP-0230-012).
 */
final class Numbering {

	/**
	 * Validate a numbering pattern (assistant step 3 rules).
	 *
	 * @param string $pattern    Pattern with {JJJJ}/{MM}/{0...} placeholders.
	 * @param bool   $reset_yearly Whether the counter resets each year.
	 * @return string|null German error text, or null when valid.
	 */
	public static function validate_pattern( string $pattern, bool $reset_yearly ): ?string {
		// Placeholder shape per Blaupause 5.9.3: zeros with a trailing 1
		// ({00001}); digit count = length of the group.
		//
		// BEFUND P-8-031: Hier stand `preg_match`, also „mindestens einer".
		// `render()` ersetzt aber mit `$limit = 1` GENAU einen - ein Muster
		// wie `RE-{00001}-{00001}` war damit gueltig und ergab die
		// Rechnungsnummer `RE-00042-{00001}`. Geschweifte Klammern auf dem
		// PDF, in der XML-Rechnung, im DATEV-Belegfeld und im Archiv, und
		// eine ausgestellte Rechnungsnummer laesst sich nicht
		// richtigstellen. Gezaehlt wird deshalb.
		$laufende = preg_match_all( '/\{0+1?\}/', $pattern );
		if ( 0 === $laufende ) {
			return __( 'Das Muster braucht eine laufende Nummer, z. B. RE-{JJJJ}-{00001}.', 'saldofest' );
		}
		if ( 1 !== $laufende ) {
			return __( 'Das Muster darf nur eine laufende Nummer enthalten. Sonst bliebe die zweite als Platzhalter in der Rechnungsnummer stehen, zum Beispiel RE-00042-{00001}.', 'saldofest' );
		}
		if ( $reset_yearly && ! str_contains( $pattern, '{JJJJ}' ) ) {
			return __( 'Der Zähler beginnt jedes Jahr neu. Das Muster braucht deshalb das Jahr ({JJJJ}) – sonst wiederholen sich Rechnungsnummern.', 'saldofest' );
		}

		/*
		 * Paket 4 (LGP-0230-001, LGP-0418-009): das Muster probeweise ausgeschrieben, mit der groessten Nummer, die
		 * seine Stellen tragen. Geprueft wurde bisher nur die Form der laufenden Nummer - ein Tippfehler wie
		 * `RE-{JJJ}-{00001}`, ein zweites `{JJJJ}` oder ein Umlaut kam durch und stand fuer immer in jeder Rechnung. Und
		 * die Nummer ist zugleich Belegfeld 1 des Buchungsstapels: Was DATEV dort nicht annimmt (mehr als 36 Zeichen,
		 * andere Zeichen als A-Z, a-z, 0-9 und $ & % * + - /), bereinigte der Export still, und Rechnung und Buchung
		 * trugen verschiedene Nummern.
		 */
		if ( substr_count( $pattern, '{JJJJ}' ) > 1 ) {
			return __( 'Das Muster darf das Jahr ({JJJJ}) nur einmal enthalten.', 'saldofest' );
		}
		$stellen = 1 === preg_match( '/\{(0+1?)\}/', $pattern, $treffer ) ? strlen( $treffer[1] ) : 1;
		$probe   = self::render( $pattern, new \DateTimeImmutable( '2026-12-01' ), (int) str_repeat( '9', min( 9, $stellen ) ) );
		if ( 1 === preg_match( '/[{}]/', $probe ) ) {
			return __( 'Das Muster enthält einen Platzhalter, den Saldofest nicht kennt. Erlaubt sind {JJJJ} (Jahr), {MM} (Monat) und eine laufende Nummer wie {00001}.', 'saldofest' );
		}
		if ( ! \Saldofest\Extf\Belegfeld::passt( $probe ) ) {
			return sprintf(
				/* translators: %s: the longest number the pattern produces */
				__( 'Die Rechnungsnummer steht auch im Buchungsstapel für DATEV, und DATEV nimmt dort höchstens 36 Zeichen aus A–Z, a–z, 0–9, dem Bindestrich und $ & %% * + / an. Ihr Muster ergäbe zum Beispiel „%s“. Lassen Sie Umlaute, Leerzeichen, Punkte und Unterstriche weg.', 'saldofest' ),
				$probe
			);
		}
		return null;
	}

	/**
	 * Render a concrete number from the pattern.
	 *
	 * @param string             $pattern Pattern with placeholders.
	 * @param \DateTimeImmutable $date    Invoice issue date (Europe/Berlin).
	 * @param int                $seq     Sequential number to embed.
	 */
	public static function render( string $pattern, \DateTimeImmutable $date, int $seq ): string {
		$out = str_replace(
			array( '{JJJJ}', '{MM}' ),
			array( $date->format( 'Y' ), $date->format( 'm' ) ),
			$pattern
		);
		return (string) preg_replace_callback(
			'/\{(0+1?)\}/',
			static fn( array $m ): string => str_pad( (string) $seq, strlen( $m[1] ), '0', STR_PAD_LEFT ),
			$out,
			1
		);
	}

	/**
	 * Draw the next number inside an InnoDB transaction and hand it to the
	 * writer callback; commit only when the callback succeeds.
	 *
	 * The callback receives (string $number, int $seq, array &$staged) and
	 * must persist the saldofest_invoices row on the same connection. Files are
	 * staged through Storage::stage() and appended to $staged; they are moved
	 * into place only after the COMMIT and removed on a rollback, so a
	 * rolled-back draw can never leave a file bearing a number that was never
	 * issued (Befund D-8). Its return value is passed through.
	 *
	 * @param \DateTimeImmutable $issue_date Invoice date (drives {JJJJ}/reset).
	 * @param callable           $writer     function(string $number, int $seq, array &$staged): mixed.
	 * @return mixed The writer's return value.
	 *
	 * @throws \RuntimeException With code string 'numbering_locked' when the
	 *                           counter row is held (F-E04; the retry is
	 *                           `RetryQueue`'s, not this function's), or
	 *                           whatever the writer throws (after rollback).
	 */
	public static function draw( \DateTimeImmutable $issue_date, callable $writer ) {
		// Befund A5-14: hier stand `sleep( 1 )` in einer Schleife ueber drei
		// Versuche, gegen die 30 Sekunden, die 6.1 zusagt - und der Vorgang
		// wartete ZWEIMAL: `SELECT ... FOR UPDATE` laeuft ohne `NOWAIT` und
		// ohne eigene Zeitgrenze, MySQL wartet also erst seine Voreinstellung
		// ab (haeufig 50 s), und danach kam die Sekunde obendrauf. Beides in
		// einem Web-Request, im schlimmsten Fall im Checkout.
		//
		// 6.1 F-E04 liest sich anders, wenn man es woertlich nimmt: "Vorgang
		// bricht folgenlos ab und wird IN 30 s wiederholt (max. 3 Versuche)".
		// Das ist ein Termin, kein Schlaf. Der Versuch bricht jetzt schnell ab
		// (die Sperre bekommt eine kurze eigene Frist), und die Wiederholung
		// plant der Aufrufer als eigenen Lauf.
		return self::attempt( $issue_date, $writer );
	}

	/**
	 * How long one attempt waits for the counter lock, in seconds.
	 *
	 * BEFUND B-1: Die Zahl gehoert ans Budget der Arbeit, die die Sperre
	 * haelt, und nicht frei gewaehlt. Blaupause 8.2 sagt fuer die Erzeugung
	 * EINER E-Rechnung <= 2,5 s - und genau diese Arbeit laeuft heute im
	 * Sperrbereich (`attempt()`: der Schreiber steht zwischen
	 * `SELECT ... FOR UPDATE` und `COMMIT`). Gemessen (`docs/perf-M3.md`):
	 * 1,19 s im Dauerbetrieb, 2,569 s unter Last, rund 4 s ohne
	 * Kompilat-Zwischenspeicher.
	 *
	 * Eine Frist, die dem Budget nur GLEICHT, faellt in dem Moment, in dem
	 * das Budget ausgeschoepft ist. Acht Sekunden - das Doppelte des Budgets
	 * plus Reserve - decken alle drei gemessenen Lagen. Die drei Sekunden,
	 * die A5-14 gesetzt hat, waren gegen die MySQL-Voreinstellung von fuenfzig
	 * gerichtet und nicht gegen dieses Budget; sie waren kuerzer als die
	 * Arbeit, die sie schuetzen.
	 */
	public const LOCK_WAIT_S = 8;

	/**
	 * Die kurze Sperrfrist nehmen - und sie wieder zurueckgeben (Befund C3-5).
	 *
	 * A5-14 hat sie eingefuehrt, damit eine Ziehung im Checkout-Request nicht
	 * die MySQL-Voreinstellung von fuenfzig Sekunden abwartet. Zurueckgestellt
	 * wurde sie nie - und `$wpdb` haelt EINE Verbindung fuer den ganzen
	 * Request. Die drei Sekunden galten damit fuer alles, was WooCommerce
	 * danach in derselben Anfrage schreibt: Bestellung, Session, Bestand. Der
	 * Weg dorthin ist der gewoehnliche Bestellabschluss
	 * (`woocommerce_order_status_completed`, Prioritaet 5).
	 *
	 * Der vorige Wert wird gelesen und im `finally` gesetzt. Laesst er sich
	 * nicht lesen, wird nichts zurueckgestellt - eine erfundene Zahl waere
	 * schlechter als die kurze Frist, die dann eben stehen bleibt.
	 *
	 * @return callable(): void Die Rueckstellung.
	 */
	private static function short_lock_wait(): callable {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- session variable of our own connection.
		$before = $wpdb->get_var( 'SELECT @@SESSION.innodb_lock_wait_timeout' );
		$wpdb->query( $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', self::LOCK_WAIT_S ) );
		// phpcs:enable
		return static function () use ( $wpdb, $before ): void {
			if ( null === $before ) {
				return;
			}
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
			$wpdb->query( $wpdb->prepare( 'SET SESSION innodb_lock_wait_timeout = %d', (int) $before ) );
			// phpcs:enable
		};
	}

	/**
	 * Was ein leeres `get_row` bedeutet - eine reine Regel (Befund A5-14).
	 *
	 * MySQL nennt die zwei Faelle, die wirklich eine Sperre sind, beim
	 * Namen: 1205 (Lock wait timeout) und 1213 (Deadlock). Alles andere ist
	 * ein Fehler, der sich durch Warten nicht bessert und deshalb auch nicht
	 * wiederholt werden darf. Eine leere Meldung heisst "kein Fehler" - dann
	 * war die Zeile schlicht nicht da, und das ist die Sperre der ersten
	 * Ziehung.
	 *
	 * @param string $last_error `$wpdb->last_error`, moeglicherweise leer.
	 * @return string 'numbering_locked' oder eine eigene Meldung.
	 */
	public static function lock_or_error( string $last_error ): string {
		$lower = strtolower( $last_error );
		if ( '' === $lower
			|| false !== strpos( $lower, 'lock wait timeout' )
			|| false !== strpos( $lower, 'deadlock' ) ) {
			return 'numbering_locked';
		}
		return 'numbering_unavailable: ' . $last_error;
	}

	/**
	 * Der Ausgang, wenn die Verbindung mitten in der Ziehung abgerissen ist
	 * (Befund B-3).
	 *
	 * `Issuer` behandelt ihn wie F-E02 - und der F-E02-Satz stimmt dabei
	 * woertlich: Es wurde keine Rechnungsnummer verbraucht (der Zaehlerschritt
	 * lief nie) und nichts versendet.
	 */
	public const CONNECTION_LOST = 'numbering_connection_lost';

	/**
	 * Die Verbindungsnummer, die MySQL dieser Verbindung gegeben hat.
	 *
	 * Sie ist die einzige Groesse, an der ein PHP-Prozess merken kann, dass
	 * `wpdb` unter ihm die Verbindung gewechselt hat: Eine neue Verbindung
	 * bekommt eine neue Nummer, und mit ihr ist die offene Transaktion
	 * verschwunden.
	 *
	 * @return int Verbindungsnummer, 0 wenn sie sich nicht lesen laesst.
	 */
	private static function connection_id(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- server variable of our own connection.
		return (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
	}

	/**
	 * Laeuft diese Anweisung noch auf derselben Verbindung wie die
	 * Transaktion? (Befund B-3)
	 *
	 * Laesst sich die Nummer gar nicht lesen (0), wird NICHT geworfen: Eine
	 * erfundene Gewissheit waere schlechter als keine, und der Griff soll
	 * einen Abriss finden, nicht eine Ziehung an einer Diagnoseabfrage
	 * scheitern lassen.
	 *
	 * @param int    $expected Verbindungsnummer beim Beginn der Transaktion.
	 * @param string $number   Die gezogene Nummer, fuer das Protokoll.
	 *
	 * @throws \RuntimeException Mit self::CONNECTION_LOST, wenn sie gewechselt hat.
	 */
	private static function assert_same_connection( int $expected, string $number ): void {
		if ( 0 === $expected ) {
			return;
		}
		$now = self::connection_id();
		if ( 0 === $now || $now === $expected ) {
			return;
		}
		// Der Code ist der bestehende: Was hier passiert, IST die Rueckgabe
		// einer gezogenen Nummer, weil das Dokument nicht zustande kam - und
		// ein Code ohne deutschen Satz waere auf der Oberflaeche ein
		// Rueckfalltext (`LogTextTest`). Die Ursache steht in der Meldung.
		Log::error(
			'invoice_number_rollback',
			'The database connection was replaced inside the numbering transaction; '
				. 'the draw was abandoned. A row for this number may have been written on the new '
				. 'connection and committed there - if so, it has no file.',
			array(
				'number' => $number,
				'before' => $expected,
				'after'  => $now,
			)
		);
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a class constant that is a CODE ('numbering_connection_lost'), not copy. Nobody shows it: Issuer catches it and answers with F-E02 and its German sentence (technical_failure()); the code only reaches the log line (P-10-035: here it said LogText translated it - it never did). esc_html() on a constant escapes nothing and only hides which constant is thrown.
		throw new \RuntimeException( self::CONNECTION_LOST );
	}

	/**
	 * One transactional attempt of the draw.
	 *
	 * @param \DateTimeImmutable $issue_date Invoice date.
	 * @param callable           $writer     Persistence callback.
	 * @return mixed
	 *
	 * @throws \RuntimeException On lock failure ('numbering_locked').
	 * @throws \Throwable        Rethrown writer errors after rollback.
	 */
	private static function attempt( \DateTimeImmutable $issue_date, callable $writer ) {
		global $wpdb;
		$table    = $wpdb->prefix . 'saldofest_invoice_counter';
		$settings = InvoiceSettings::all();
		$year     = (int) $issue_date->format( 'Y' );
		$staged   = array();
		$gezogen  = null;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own counter table inside an explicit transaction.
		// A5-14: die Sperre bekommt ihre eigene, kurze Frist. C3-5: und sie
		// gibt sie im `finally` wieder zurueck.
		$restore_lock_wait = self::short_lock_wait();
		try {
			// Paket 4 (LGP-0230-010, LGP-2376-002): Beginn und Abschluss der Transaktion werden geprueft. Scheiterte das
			// `START TRANSACTION` still (eine verlorene Verbindung, ein Datenbank-Aufsatz, der die Anweisung woanders
			// hinschickt), liefen Zug und Zaehlerschritt ohne Transaktion - und eine Sperre, die es nicht gab, schuetzte
			// den Kreis. Wo WordPress Lese- und Schreibserver trennt (HyperDB, LudicrousDB), geht jede Anfrage dieser
			// Ziehung an den Schreibserver.
			if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
				$wpdb->send_reads_to_masters();
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				throw new \RuntimeException( self::lock_or_error( (string) $wpdb->last_error ) );
			}
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT next_number, counter_year FROM %i WHERE id = 1 FOR UPDATE', $table ),
				ARRAY_A
			);
			if ( null === $row && '' !== (string) $wpdb->last_error ) {
				/*
				 * BEFUND B-1, zweite Haelfte: "keine Zeile" und "die Zeile ist
				 * gesperrt" sahen hier gleich aus.
				 *
				 * `get_row` antwortet bei BEIDEM mit null. Eine gesperrte
				 * Zeile lief deshalb in den Zweig fuer die allererste Ziehung:
				 * Der `insert()` darunter wartet ein ZWEITES Mal auf dieselbe
				 * Sperre, die zweite Lesung ein DRITTES Mal - drei volle
				 * Wartefenster fuer einen Vorgang, dessen Konstante EINES
				 * verspricht. Gemessen am 21.09.2026 gegen eine gehaltene
				 * Sperre: 10,18 s bei `LOCK_WAIT_S = 3`. Das ist genau die
				 * Zusage, die A5-14 gegeben hat ("der Versuch bricht schnell
				 * ab"), dreifach gebrochen - und bei einer Frist, die das 8.2-
				 * Budget wirklich deckt, waeren es 24 Sekunden im Checkout
				 * einer Kundin geworden.
				 *
				 * Eine Fehlermeldung heisst: Die Zeile war nicht "nicht da".
				 * Welcher Fehler es war, entscheidet `lock_or_error()` - eine
				 * echte Sperre wird wiederholt, alles andere nicht.
				 */
				throw new \RuntimeException( self::lock_or_error( (string) $wpdb->last_error ) );
			}
			if ( null === $row ) {
				// First draw ever: seed from the settings' displayed start.
				//
				// Befund A09-03: Der Rueckgabewert von `insert()` wurde hier
				// weggeworfen. Zwei Ausstellungen zugleich auf einem frischen
				// Shop legen beide an; eine gewinnt, die andere bekommt einen
				// Duplicate-Key-Fehler - den ERWARTETEN Ausgang eines
				// Wettlaufs. Weggeworfen wurde damit zweierlei: die
				// Information, dass es ein Wettlauf war, und der Fehlertext,
				// der danach in `$wpdb->last_error` stand. Blieb die zweite
				// Lesung leer, las `lock_or_error()` genau diesen
				// Duplicate-Key und nannte ihn `numbering_unavailable` -
				// "Datenbank kaputt" fuer ein Gedraenge, das die Datenbank
				// selbst aufloest. Und die Zusage "bricht schnell ab" galt mit
				// zwei vollen Wartefenstern statt einem.
				$seed     = self::sequence_for( null, (array) $settings['numbering'], $year );
				$inserted = $wpdb->insert(
					$table,
					array(
						'id'           => 1,
						'next_number'  => $seed,
						'counter_year' => $year,
					),
					array( '%d', '%d', '%d' )
				);
				$raced    = false === $inserted;
				// Paket 4 (LGP-0230-007): Nur ein Duplicate-Key ist der Wettlauf. Ein Deadlock oder Sperrablauf beim
				// Anlegen rollt die GANZE Transaktion zurueck - die Lesung danach liefe ohne sie, und der Zug mit ihr.
				if ( $raced && false === strpos( strtolower( (string) $wpdb->last_error ), 'duplicate' ) ) {
					throw new \RuntimeException( self::lock_or_error( (string) $wpdb->last_error ) );
				}
				if ( $raced ) {
					// Der Wettlauf ist kein Fehler. Sein Text darf deshalb
					// nicht als Fehler weiterwirken.
					$wpdb->last_error = '';
				}
				$row = $wpdb->get_row(
					$wpdb->prepare( 'SELECT next_number, counter_year FROM %i WHERE id = 1 FOR UPDATE', $table ),
					ARRAY_A
				);
				if ( null === $row && $raced ) {
					// Der Gewinner haelt die Zeile und ist noch nicht fertig.
					// Das ist eine Sperre, und sie heisst so - nicht
					// "Datenbank nicht verfuegbar".
					throw new \RuntimeException( 'numbering_locked' );
				}
			}
			if ( null === $row ) {
				// A5-14: `get_row` liefert bei JEDEM Fehler null - fehlende
				// Tabelle, fehlende Rechte, Deadlock, abgerissene Verbindung.
				// Alles davon hiess bisher `numbering_locked` und wurde still
				// wiederholt; die Haendlerin sah am Ende einen F-E02-Text ueber
				// einen Fehler, der keiner war. Nur eine echte Sperre heisst ab
				// jetzt so.
				throw new \RuntimeException( self::lock_or_error( (string) $wpdb->last_error ) );
			}

			// BEFUND B-3: die Verbindung, auf der diese Transaktion laeuft.
			//
			// Gelesen JETZT, weil die Zeilensperre in der Hand ist - erst das
			// beweist, dass die Transaktion auf dieser Verbindung wirklich
			// offen ist.
			$connection = self::connection_id();

			// Paket 4 (LGP-0434-003, LGP-0258-001): Steht die Zeile schon im naechsten Jahr, hat zwischen Vorschau und
			// Ziehung ein Jahreswechsel stattgefunden (eine andere Rechnung zog um Mitternacht). Aus dieser Zeile zu ziehen
			// gaebe eine Nummer des alten Jahres, die es schon gibt. Das ist eine Sperre im Sinne des Ablaufs: Der naechste
			// Versuch liest das Datum neu.
			if ( true === ( $settings['numbering']['reset_yearly'] ?? true ) && (int) $row['counter_year'] > $year ) {
				// Das Protokoll sagt, was es war: kein belegter Kreis, sondern ein Jahreswechsel unterwegs.
				Log::info(
					'invoice_year_rolled_over',
					'The counter already stands in a later year than the invoice date; the next attempt reads the date again.',
					array(
						'counter_year' => (int) $row['counter_year'],
						'year'         => $year,
					)
				);
				throw new \RuntimeException( 'numbering_locked' );
			}
			$seq     = self::sequence_for( $row, (array) $settings['numbering'], $year );
			$number  = self::render( (string) $settings['numbering']['pattern'], $issue_date, $seq );
			$gezogen = $number;

			$result = $writer( $number, $seq, $staged );

			// BEFUND B-3, der wichtige der beiden Griffe: VOR dem Zaehlerschritt.
			//
			// Hier liegt die ganze teure Arbeit hinter uns - ein bis vier
			// Sekunden, in denen nichts gesendet wurde. Genau das ist das
			// Zeitfenster, in dem ein Datenbank-Proxy oder ein kurzes
			// `wait_timeout` die Verbindung kappt. Passiert das, stellt
			// `wpdb::query()` STILL eine neue her und wiederholt die naechste
			// Abfrage darauf (`class-wpdb.php`, Fehler 2006) - und die neue
			// Verbindung hat keine offene Transaktion und `autocommit = 1`.
			// Der Zaehlerschritt darunter wuerde dort sofort festgeschrieben,
			// waehrend der Beleg mit der toten Verbindung zurueckgerollt wurde.
			//
			// Gemessen am 21.09.2026 mit zwei Verbindungen (`KILL` aus dem
			// Schreiber heraus): Zaehler 91001 -> 91002, null Zeilen, EINE
			// veroeffentlichte Datei. Eine verbrauchte Nummer ohne ihren Beleg,
			// und ein PDF im Archiv, das sie traegt.
			//
			// Eine Luecke ist erklaerungsbeduerftig; unzulaessig ist, dass
			// niemand von ihr erfaehrt. Deshalb wird hier nicht repariert,
			// sondern geworfen: nichts festschreiben, Wartestand verwerfen,
			// Fehler benennen.
			self::assert_same_connection( $connection, $number );

			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET next_number = %d, counter_year = %d WHERE id = 1',
					$table,
					$seq + 1,
					self::counter_year_after( (int) $row['counter_year'], $year )
				)
			);
			if ( false === $updated ) {
				throw new \RuntimeException( 'numbering_locked' );
			}
			// Paket 4 (LGP-0230-010): Ein gescheitertes COMMIT (ein Deadlock beim Festschreiben, Fehler 1213) liess die
			// Dateien bisher ihre Endnamen bekommen - fuer eine Nummer, die die Datenbank verworfen hatte.
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw new \RuntimeException( self::lock_or_error( (string) $wpdb->last_error ) );
			}
			// BEFUND B-3, der zweite Griff: das Fenster zwischen dem
			// Zaehlerschritt und dem COMMIT. Reisst sie DORT ab, rollt der
			// Server beides zurueck und das COMMIT laeuft ins Leere - es fliegt
			// nichts, und die Dateien bekaemen unten ihre Endnamen fuer eine
			// Nummer, die niemand vergeben hat.
			self::assert_same_connection( $connection, $number );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			Storage::discard( $staged );
			// Paket 4 (LGP-1007-005): „zurueckgegeben“ nur, wenn eine Nummer gezogen war. Eine Sperre oder ein Abbruch davor
			// hat keine Nummer in der Hand, und das Protokoll sagte trotzdem, eine sei zurueckgegeben worden.
			if ( null === $gezogen ) {
				Log::warn( 'invoice_draw_aborted', $e->getMessage(), array( 'year' => $year ) );
			} else {
				Log::warn( 'invoice_number_rollback', $e->getMessage(), array( 'year' => $year ) );
			}
			throw $e;
		} finally {
			$restore_lock_wait();
		}

		// The number is consumed and the row exists: now the files may take
		// their final names. A failure here leaves the document without its
		// file, which the invoice detail reports - the reverse would leave a
		// file for a number nobody ever issued.
		//
		// Paket 4 (LGP-0230-003, LGP-0224-023): Scheitert das hier, IST die Rechnung ausgestellt - Nummer und Zeile sind
		// festgeschrieben. Bisher flog die Ausnahme bis in `Issuer::technical_failure()` und sagte dem Haendler „Es wurde
		// keine Rechnungsnummer verbraucht“. Jetzt steht der Ausgang im Protokoll, die Kopie in Wartestellung bleibt liegen,
		// und der naechtliche Kehraus gibt ihr den Namen, sobald die Ursache (Speicher, Rechte) behoben ist.
		self::ablegen( $staged, $year );
		// phpcs:enable

		return $result;
	}

	/**
	 * Die bereitgestellten Dateien einer festgeschriebenen Nummer unter ihren endgueltigen Namen ablegen.
	 *
	 * Scheitert eine, bleibt die Rechnung ausgestellt; der Ausgang steht im Protokoll, und die Kopie in Wartestellung
	 * bekommt ihren Namen beim naechtlichen Kehraus (`Storage::sweep_temp()`).
	 *
	 * @param array<int, array{temp: string, target: string}> $staged Die bereitgestellten Dateien.
	 * @param int                                             $year   Das Jahr der Rechnung (fuer das Protokoll).
	 */
	private static function ablegen( array $staged, int $year ): void {
		try {
			foreach ( $staged as $entry ) {
				Storage::publish( $entry );
			}
		} catch ( \RuntimeException $e ) {
			Log::error( 'invoice_file_missing', $e->getMessage(), array( 'year' => $year ) );
		}
	}

	/**
	 * Which sequential number comes next - the ONE rule, pure so a test can
	 * reach it (Befund A5-4).
	 *
	 * The counter row is the authority. The stored `next` is only a seed: it
	 * decides the very first draw and is never consulted again. Before A5-4
	 * three screens and the runtime validation all read that seed instead,
	 * and a draw wrote it back afterwards - so a start number a merchant
	 * changed showed up everywhere and was then quietly discarded.
	 *
	 * `reset_yearly` is applied here exactly as the draw applies it, which
	 * closes a fourth display defect: on 1 January the header kept showing
	 * last year's number while the next draw started at 1.
	 *
	 * @param array<string, mixed>|null $row       Counter row, null when none exists yet.
	 * @param array<string, mixed>      $numbering The `numbering` settings block.
	 * @param int                       $year      Year of the invoice date.
	 */
	public static function sequence_for( ?array $row, array $numbering, int $year ): int {
		if ( null === $row ) {
			return max( 1, (int) ( $numbering['next'] ?? 1 ) );
		}
		// BEFUND P-8-030: Hier stand `!==`, und damit lief der Jahresneustart
		// in BEIDE Richtungen. Vorwaerts ist er gewollt; rueckwaerts - die
		// Zeile steht auf 2027, ausgestellt wird fuer 2026 - gab er die 1
		// zurueck, also eine Nummer, die es in diesem Kreis schon gibt.
		// Einmalig vergeben ist die Zusage von § 14 Abs. 4 Nr. 4 UStG, und
		// eine Luecke in der Reihe ist erklaerbar, eine Dublette nie.
		if ( true === ( $numbering['reset_yearly'] ?? true ) && (int) $row['counter_year'] < $year ) {
			return 1;
		}
		return max( 1, (int) $row['next_number'] );
	}

	/**
	 * Das Jahr, das nach einer Ziehung in der Zaehlerzeile steht - rein, so
	 * dass eine Probe sie erreicht.
	 *
	 * BEFUND P-8-030, zweite Haelfte. Beide Zaehlerschritte schrieben
	 * `counter_year = $year` bedingungslos. Eine 2026er Ausstellung aus
	 * einem 2027er Zaehler haette das Jahr damit zurueckgedreht - und die
	 * naechste 2027er Ausstellung saehe wieder einen Jahreswechsel nach
	 * vorn, finge bei 1 an und erzeugte genau die Dublette, die die Zeile
	 * darueber verhindert. Die Zeile merkt sich deshalb das HOECHSTE Jahr,
	 * in dem gezogen wurde.
	 *
	 * @param int $gespeichert Jahr, das die Zeile bisher nennt.
	 * @param int $jahr        Jahr der Ausstellung.
	 */
	public static function counter_year_after( int $gespeichert, int $jahr ): int {
		return max( $gespeichert, $jahr );
	}

	/**
	 * The next sequential number, read from the counter row. Every screen and
	 * the pre-numbering validation use this - there is no second source.
	 *
	 * @param \DateTimeImmutable $on Date the number would be drawn on.
	 */
	public static function next_number( \DateTimeImmutable $on ): int {
		return self::sequence_for(
			self::counter_row(),
			(array) InvoiceSettings::all()['numbering'],
			(int) $on->format( 'Y' )
		);
	}

	/**
	 * Move the counter, so a changed start number actually takes effect.
	 *
	 * Never backwards: `FieldRules::start_number` refuses anything at or
	 * below what was already drawn, and an invoice-number range that can be
	 * wound back would be the graver defect. Without a counter row yet
	 * nothing has been drawn, so only the seed is written and the value stays
	 * freely editable.
	 *
	 * Befund C9b-3: die Funktion lehnte aus zwei sehr verschiedenen Gruenden
	 * ab und sagte beide Male nur `false` - die Zahl liefe rueckwaerts, oder
	 * die gesperrte Abfrage lieferte gar nichts (fehlende Tabelle, fehlende
	 * Rechte, Deadlock, abgerissene Verbindung). Beide Aufrufer warfen die
	 * Antwort weg und leiteten auf "Gespeichert." weiter. Sie sagt jetzt,
	 * WARUM - mit derselben Unterscheidung, die `attempt()` seit A5-14 trifft.
	 *
	 * @param int                $seq New next number.
	 * @param \DateTimeImmutable $on  Date the numbering applies to.
	 * @return string 'ok', 'too_low', oder das Urteil aus `lock_or_error()`.
	 *
	 * @throws \Throwable Rethrown database failures, after the rollback.
	 */
	public static function set_next( int $seq, \DateTimeImmutable $on ): string {
		global $wpdb;
		$seq   = max( 1, $seq );
		$table = $wpdb->prefix . 'saldofest_invoice_counter';
		$year  = (int) $on->format( 'Y' );

		/*
		 * BEFUND B-7: Hier stand die Entscheidung "es gibt noch keinen
		 * Zaehler" OHNE die Sperre und AUSSERHALB jeder Transaktion - eine
		 * ungesperrte Lesung der Zaehlerzeile, und wenn sie leer blieb, wurde
		 * nur die Option geschrieben und 'ok' gemeldet.
		 *
		 * Der Ablauf, der sie kostet: Die Haendlerin traegt "Naechste
		 * Rechnungsnummer 1000" ein und speichert. Im selben Moment schliesst
		 * eine Bestellung ab, `attempt()` findet keine Zaehlerzeile und legt
		 * sie mit der ALTEN Saat an. `set_next()` liest (noch) nichts, schreibt
		 * 1000 in die Option und antwortet 'ok' - der Bildschirm sagt
		 * "Gespeichert." Danach entscheidet die Zeile, und die Option wird laut
		 * [164] nie wieder gelesen. Die 1000 ist verschwunden, leise, mit einer
		 * Erfolgsmeldung davor - und der Nummernkreis kann nicht mehr zurueck.
		 *
		 * Das Fenster steht genau dann offen, wenn es am wahrscheinlichsten
		 * ist: beim Scharfschalten eines Shops.
		 *
		 * Jetzt nimmt die Funktion IMMER zuerst die Sperre, und den Sonderfall
		 * erledigt sie darin: Liefert `SELECT ... FOR UPDATE` keine Zeile, wird
		 * die Zaehlerzeile SELBST mit `next_number = $seq` angelegt. Danach
		 * gibt es fuer jeden Fall genau eine Autoritaet - was [164] ohnehin
		 * behauptet.
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own counter table inside an explicit transaction.
		// A5-14: die Sperre bekommt ihre eigene, kurze Frist. C3-5: und sie
		// gibt sie im `finally` wieder zurueck.
		$restore_lock_wait = self::short_lock_wait();
		try {
			// Paket 4 (LGP-0230-010, LGP-2376-002): Beginn und Abschluss der Transaktion werden geprueft. Scheiterte das
			// `START TRANSACTION` still (eine verlorene Verbindung, ein Datenbank-Aufsatz, der die Anweisung woanders
			// hinschickt), liefen Zug und Zaehlerschritt ohne Transaktion - und eine Sperre, die es nicht gab, schuetzte
			// den Kreis. Wo WordPress Lese- und Schreibserver trennt (HyperDB, LudicrousDB), geht jede Anfrage dieser
			// Ziehung an den Schreibserver.
			if ( method_exists( $wpdb, 'send_reads_to_masters' ) ) {
				$wpdb->send_reads_to_masters();
			}
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return self::lock_or_error( (string) $wpdb->last_error );
			}
			$row = $wpdb->get_row(
				$wpdb->prepare( 'SELECT next_number, counter_year FROM %i WHERE id = 1 FOR UPDATE', $table ),
				ARRAY_A
			);
			if ( null === $row && '' === (string) $wpdb->last_error ) {
				// Es gibt noch keinen Zaehler - und niemand haelt die Luecke,
				// sonst waere hier ein Sperrfehler statt einer leeren Antwort.
				// Die Zeile entsteht JETZT, in dieser Transaktion, mit der
				// gewuenschten Zahl.
				$inserted = $wpdb->insert(
					$table,
					array(
						'id'           => 1,
						'next_number'  => $seq,
						'counter_year' => $year,
					),
					array( '%d', '%d', '%d' )
				);
				if ( false === $inserted ) {
					// Ein anderer Zug war schneller. Das ist kein Fehler der
					// Haendlerin, aber ihre Zahl gilt nicht - und sie erfaehrt
					// es, statt "Gespeichert." zu lesen.
					$wpdb->query( 'ROLLBACK' );
					return self::lock_or_error( (string) $wpdb->last_error );
				}
				// Paket 4 (LGP-0230-010): ein gescheitertes Festschreiben ist kein „ok“.
				if ( false === $wpdb->query( 'COMMIT' ) ) {
					return self::lock_or_error( (string) $wpdb->last_error );
				}
				// Die Option bleibt, was ihr Name sagt: die angezeigte Saat.
				// Sie traegt keine Entscheidung mehr - die trifft die Zeile.
				InvoiceSettings::update( array( 'numbering' => array( 'next' => $seq ) ) );
				return 'ok';
			}
			if ( null === $row ) {
				// C9b-3: das ist keine zu niedrige Zahl, sondern ein
				// technisches Problem - und die Haendlerin bekam dafuer
				// "Gespeichert." zu lesen.
				$wpdb->query( 'ROLLBACK' );
				return self::lock_or_error( (string) $wpdb->last_error );
			}
			$settings = InvoiceSettings::all();
			if ( ! self::accepts_next( $row, (array) $settings['numbering'], $seq, $year ) ) {
				$wpdb->query( 'ROLLBACK' );
				return 'too_low';
			}
			$updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET next_number = %d, counter_year = %d WHERE id = 1',
					$table,
					$seq,
					self::counter_year_after( (int) $row['counter_year'], $year )
				)
			);
			// C9b-3: `attempt()` wirft hier seit jeher; hier wurde der
			// Rueckgabewert verworfen, und ein gescheitertes UPDATE endete
			// mit COMMIT und `true`.
			if ( false === $updated ) {
				$wpdb->query( 'ROLLBACK' );
				return self::lock_or_error( (string) $wpdb->last_error );
			}
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				return self::lock_or_error( (string) $wpdb->last_error );
			}
			self::sprung_vermerken( self::sequence_for( $row, (array) $settings['numbering'], $year ), $seq, $year, (string) $settings['numbering']['pattern'] );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		} finally {
			$restore_lock_wait();
		}
		// phpcs:enable
		return 'ok';
	}

	/**
	 * Die Zaehlerzeile verwerfen, solange keine Nummer gezogen ist (Paket 4, LGP-0232-026).
	 *
	 * Schritt 3 des Assistenten legt die Zeile mit der Startnummer an (`set_next()`). Brach der Haendler die Einrichtung
	 * ab und verwarf seine Angaben, blieb sie stehen - und beim naechsten Versuch lehnte `accepts_next()` jede kleinere
	 * Startnummer ab, als waere schon eine Rechnung ausgestellt. Geprueft wird unter derselben Sperre, die jede Ziehung
	 * nimmt: Steht eine Rechnung im Archiv, bleibt die Zeile.
	 *
	 * @return bool Ob es danach keine Zaehlerzeile mehr gibt.
	 *
	 * @throws \Throwable Rethrown database failures, after the rollback.
	 */
	public static function zaehler_verwerfen(): bool {
		global $wpdb;
		$table = $wpdb->prefix . 'saldofest_invoice_counter';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own counter table inside an explicit transaction.
		$restore_lock_wait = self::short_lock_wait();
		try {
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return false;
			}
			$wpdb->get_row( $wpdb->prepare( 'SELECT next_number FROM %i WHERE id = 1 FOR UPDATE', $table ) );
			$belege = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', $wpdb->prefix . 'saldofest_invoices' ) );
			if ( '' !== (string) $wpdb->last_error || null !== $belege ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}
			if ( false === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = 1', $table ) ) || false === $wpdb->query( 'COMMIT' ) ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		} finally {
			$restore_lock_wait();
		}
		// phpcs:enable
		// Ohne gezogene Nummer gibt es nichts, worueber ein Sprung haette springen koennen.
		delete_option( self::SPRUENGE );
		return true;
	}

	/**
	 * Nimmt der Zaehler diese Nummer an? Eine reine Regel (Befund C9b-3).
	 *
	 * Die Entscheidung stand mitten in einer Transaktion, die ohne echtes
	 * `$wpdb` nicht zu fahren ist - also pruefte sie niemand, und was
	 * `set_next()` bei einer Ablehnung sagte, las erst recht niemand. Hier
	 * steht sie fuer sich: nie rueckwaerts, und die Grenze ist dieselbe, die
	 * `FieldRules::start_number` der Oberflaeche nennt.
	 *
	 * @param array<string, mixed> $row       Zaehlerzeile.
	 * @param array<string, mixed> $numbering Nummernkreis-Einstellungen.
	 * @param int                  $seq       Gewuenschte naechste Nummer.
	 * @param int                  $year      Jahr, fuer das sie gelten soll.
	 * @return bool
	 */
	public static function accepts_next( array $row, array $numbering, int $seq, int $year ): bool {
		return $seq > self::highest_from( $row, $numbering, $year );
	}

	/**
	 * Highest sequential number already consumed (assistant step 3 blocks
	 * start numbers at or below this).
	 *
	 * With a date it answers for THAT year: after a yearly reset nothing has
	 * been drawn in the new year, so a low start number there is legitimate.
	 * Without one it answers from the raw row, which is what the "consumes no
	 * number" assertions compare before and after an attempt.
	 *
	 * @param \DateTimeImmutable|null $on Date the numbering applies to.
	 */
	public static function highest_drawn( ?\DateTimeImmutable $on = null ): int {
		$row = self::counter_row();
		if ( null === $row ) {
			return 0;
		}
		if ( null === $on ) {
			return max( 0, (int) $row['next_number'] - 1 );
		}
		// Paket 4 (LGP-0232-001, LGP-5152-019): mit einem Tag auch das Archiv dieses Jahres - Zeilen und Dateien. Nach
		// einer zurueckgespielten Datenbank stand die Zaehlerzeile tiefer als die hoechste ausgestellte Rechnung, und das
		// Formular nahm eine Startnummer an, die es schon gab.
		return max(
			self::highest_from( $row, (array) InvoiceSettings::all()['numbering'], (int) $on->format( 'Y' ) ),
			ArchiveIntegrity::hoechste_im_archiv( $on )
		);
	}

	/**
	 * Highest consumed number for a year, given the row.
	 *
	 * @param array<string, mixed> $row       Counter row.
	 * @param array<string, mixed> $numbering The `numbering` settings block.
	 * @param int                  $year      Year in question.
	 */
	public static function highest_from( array $row, array $numbering, int $year ): int {
		// BEFUND P-8-030: `<` und nicht `!==` - dieselbe Richtungsfrage wie in
		// `sequence_for()`. Steht die Zeile auf einem SPAETEREN Jahr, ist
		// vergeben, was vergeben ist; eine Startnummer darunter bleibt
		// abgelehnt.
		if ( true === ( $numbering['reset_yearly'] ?? true ) && (int) $row['counter_year'] < $year ) {
			return 0;
		}
		return max( 0, (int) $row['next_number'] - 1 );
	}

	/** Option: Bereiche, die der Haendler mit „Naechste Rechnungsnummer“ bewusst uebersprungen hat (Paket 4, LGP-0418-012). */
	public const SPRUENGE = 'saldofest_invoice_spruenge';

	/**
	 * Wo der Zaehler steht: das Jahr seiner Zeile und die letzte Nummer, die er darin ausgab. Null ohne Zeile.
	 *
	 * @return array{year: int, last: int}|null
	 */
	public static function zaehlerstand(): ?array {
		$row = self::counter_row();
		return null === $row ? null : array(
			'year' => (int) $row['counter_year'],
			'last' => max( 0, (int) $row['next_number'] - 1 ),
		);
	}

	/**
	 * Die bewusst uebersprungenen Bereiche eines Jahreskorbs (`-` fuer ein Muster ohne Jahr).
	 *
	 * @param string $korb Jahr oder `-`.
	 * @return array<int, array{int, int}>
	 */
	public static function spruenge( string $korb ): array {
		$alle = get_option( self::SPRUENGE, array() );
		$out  = array();
		foreach ( is_array( $alle ) ? $alle : array() as $sprung ) {
			if ( is_array( $sprung ) && (string) ( $sprung['korb'] ?? '' ) === $korb ) {
				$out[] = array( (int) $sprung['von'], (int) $sprung['bis'] );
			}
		}
		return $out;
	}

	/**
	 * Ein Sprung nach vorn ist eine Entscheidung, keine Luecke (Paket 4, LGP-0418-012).
	 *
	 * Seit die Pruefung bis zum Zaehler zaehlt, saehe ein Haendler, der die naechste Nummer von 120 auf 1000 setzt, die
	 * 880 Nummern dazwischen als „fehlend“. Sie stehen hier, mit Datum im Protokoll.
	 *
	 * @param int    $alt     Die Nummer, die vorher die naechste war.
	 * @param int    $neu     Die neue naechste Nummer.
	 * @param int    $jahr    Das Jahr, fuer das sie gilt.
	 * @param string $pattern Das Muster (mit oder ohne Jahr).
	 */
	private static function sprung_vermerken( int $alt, int $neu, int $jahr, string $pattern ): void {
		if ( $neu <= $alt ) {
			return;
		}
		$alle   = get_option( self::SPRUENGE, array() );
		$alle   = is_array( $alle ) ? $alle : array();
		$alle[] = array(
			'korb' => str_contains( $pattern, '{JJJJ}' ) ? (string) $jahr : '-',
			'von'  => $alt,
			'bis'  => $neu - 1,
			'am'   => time(),
		);
		update_option( self::SPRUENGE, $alle, false );
		Log::info(
			'invoice_number_jump',
			'The next invoice number was moved forward on purpose.',
			array(
				'from' => $alt,
				'to'   => $neu,
				'year' => $jahr,
			)
		);
	}

	/**
	 * The counter row, or null when no number was ever drawn.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function counter_row(): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'saldofest_invoice_counter';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own counter table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT next_number, counter_year FROM %i WHERE id = 1', $table ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}
}
