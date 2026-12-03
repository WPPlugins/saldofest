<?php
/**
 * Is the invoice archive still whole and unaltered? (Befund 19-8.)
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Export\Storage;
use Saldofest\Money;
use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Function list A11 promises "jede ausgestellte Rechnung unveraenderlich
 * abgelegt (Hash-Kette, Wiederherstellung bitidentisch)". There was no chain
 * and no `prev_hash` anywhere in the tree - `saldofest_invoices` carries one sha256
 * for the PDF and one for the XML, per row, and `InvoicesRepo::verify_files()`
 * checks them.
 *
 * WHY NOT A CHAIN. A chain would answer one question the per-row hashes
 * cannot: was a row REMOVED. It answers it badly here, for two reasons.
 * First, the guarantee is thin where it matters - anyone who can edit the
 * table can recompute the chain, so what a chain really catches is a partial
 * tamper, not a determined one. Second, this archive has no total order to
 * hang a chain on: the number circle resets per year (Numbering), storno
 * documents are drawn alongside their originals, and a chain that has to be
 * repaired after every legitimate reset is worse than no chain, because a
 * broken chain that everyone has learned to ignore proves nothing.
 *
 * WHAT ANSWERS THE SAME QUESTION BETTER, and is what this class does: every
 * number is drawn exactly once under a database lock, and the only gap is a
 * forward jump the merchant set, which is logged and excluded below. So
 * a removed document is a MISSING NUMBER, and a missing number is visible to
 * the tax office anyway - it is the thing the circle exists to make visible.
 * Completeness therefore needs no second mechanism, only somebody to look:
 *
 *   - every sequence number between the lowest drawn one and the last one the
 *     counter handed out, per year, has a row  ->  nothing was removed (Paket 4,
 *     LGP-0418-012: bis zum Zaehler, nicht nur bis zur hoechsten vorhandenen -
 *     fehlten die juengsten Rechnungen, sah die Pruefung sonst nichts);
 *   - every row's files still hash to what was recorded  ->  nothing was
 *     altered, and a restore is bit-identical.
 *
 * Both halves are needed. Files alone miss a deleted row; numbers alone miss
 * an edited PDF. Blaupause 1.2/5.9 carry the corrected wording.
 *
 * AND THE RAND, den beide Haelften nicht sehen (Befund A09-04). Die Begruendung
 * oben - "ein entferntes Dokument ist eine fehlende Nummer" - stimmt und deckt
 * drei Faelle nicht ab, die sie nicht abdecken kann:
 *
 *   - eine Nummer, die das HEUTIGE Muster nicht liest (wer sein Muster aendert,
 *     hat ein Archiv, dessen aeltere Haelfte in keiner Zaehlung mehr vorkommt);
 *   - eine Datei ohne ihre Zeile (die Pruefung ging nur in eine Richtung);
 *   - ein Zaehler, der HINTER dem Archiv steht. Nach dem Zuruecksspielen einer
 *     aelteren Datenbanksicherung vergibt der Kreis Nummern ein zweites Mal -
 *     und es fehlt nichts, also schweigt die Luecken-Pruefung. Zwei Rechnungen
 *     mit derselben Nummer sind der Fehler, gegen den ein Nummernkreis
 *     ueberhaupt existiert.
 */
final class ArchiveIntegrity {

	/**
	 * Hoechstens so viele Nummern hinter der hoechsten vorhandenen zaehlt die Pruefung als fehlend - ein Zaehler, der
	 * eine Million weiter steht, ist kein fehlender Bestand, sondern ein falscher Zaehler, und der Satz nennt die Zahl.
	 */
	private const RAND_GRENZE = 100000;

	/**
	 * Fehlende Folgenummern eines Jahres - innen UND am Ende (Paket 4, LGP-0418-012). Rein.
	 *
	 * `gaps()` suchte nur zwischen der kleinsten und der groessten vorhandenen Nummer. Fehlten die juengsten Rechnungen
	 * samt Dateien (eine Sicherung von gestern zurueckgespielt, die Zeilen von heute fort), meldete die Pruefung
	 * „vollstaendig“, obwohl der Zaehler es wusste: Er hat bis `$letzte` ausgegeben. Nummern, die der Haendler mit
	 * „Naechste Rechnungsnummer“ bewusst uebersprungen hat, stehen in `$ausgenommen` und fehlen nicht.
	 *
	 * Bewusst NICHT ab 1: Ein Haendler darf eine Startnummer waehlen (Assistent Schritt 3), und 1..n verlangte fuer jeden
	 * solchen Shop eine Luecke. Zugesagt ist, dass der Kreis ab der kleinsten vorhandenen Nummer ohne Luecke weiterzaehlt -
	 * ausser um einen Sprung, den der Haendler selbst gesetzt hat (`$ausgenommen`).
	 *
	 * @param array<int, int>             $drawn       Vorhandene Folgenummern eines Jahres.
	 * @param int|null                    $letzte      Die letzte Nummer, die der Zaehler fuer dieses Jahr ausgab, oder null.
	 * @param array<int, array{int, int}> $ausgenommen Bewusst uebersprungene Bereiche (von, bis).
	 * @return array<int, int> Fehlende Nummern, aufsteigend.
	 */
	public static function fehlende( array $drawn, ?int $letzte, array $ausgenommen = array() ): array {
		$seen = array();
		foreach ( $drawn as $number ) {
			$seen[ (int) $number ] = true;
		}
		if ( array() === $seen ) {
			// Ohne eine einzige Nummer weiss die Pruefung nicht, wo der Kreis begann.
			return array();
		}
		$numbers  = array_keys( $seen );
		$hoechste = max( $numbers );
		$bis      = null !== $letzte && $letzte > $hoechste ? min( $letzte, $hoechste + self::RAND_GRENZE ) : $hoechste;
		$missing  = array();
		for ( $n = min( $numbers ); $n <= $bis; $n++ ) {
			if ( isset( $seen[ $n ] ) ) {
				continue;
			}
			foreach ( $ausgenommen as $bereich ) {
				if ( $n >= (int) $bereich[0] && $n <= (int) $bereich[1] ) {
					continue 2;
				}
			}
			$missing[] = $n;
		}
		return $missing;
	}

	/**
	 * The regular expression that reads back what `Numbering::render()` wrote.
	 *
	 * Derived from the SAME pattern the draw uses, so there is no second
	 * definition of what an invoice number looks like. A first attempt here
	 * guessed - "the trailing run of digits is the sequence" - and got
	 * `RG00009-2026` exactly backwards, reading the year as the sequence.
	 * A guess about a number that decides whether an archive looks complete
	 * is not worth having.
	 *
	 * @param string $pattern Pattern with {JJJJ}/{MM}/{0...} placeholders.
	 */
	public static function matcher( string $pattern ): string {
		$out   = '';
		$parts = preg_split( '/(\{JJJJ\}|\{MM\}|\{0+1?\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( (array) $parts as $part ) {
			$part = (string) $part;
			if ( '{JJJJ}' === $part ) {
				$out .= '(?P<year>\d{4})';
			} elseif ( '{MM}' === $part ) {
				$out .= '\d{2}';
			} elseif ( 1 === preg_match( '/^\{0+1?\}$/', $part ) ) {
				$out .= '(?P<seq>\d+)';
			} else {
				$out .= preg_quote( $part, '/' );
			}
		}
		return '/^' . $out . '$/';
	}

	/**
	 * Split rendered invoice numbers by year, using the pattern that drew them.
	 *
	 * Numbers that do not match are NOT forced into a bucket: a shop that
	 * changed its numbering pattern has documents in two shapes, and mixing
	 * them would invent gaps. They are handed back so the caller can say so
	 * rather than quietly counting them or quietly losing them.
	 *
	 * @param array<int, string> $numbers Rendered invoice numbers.
	 * @param string             $pattern The numbering pattern in force.
	 * @return array{years: array<string, array<int, int>>, unparsed: array<int, string>}
	 */
	public static function by_year( array $numbers, string $pattern ): array {
		$matcher  = self::matcher( $pattern );
		$years    = array();
		$unparsed = array();
		foreach ( $numbers as $number ) {
			$number = (string) $number;
			if ( 1 !== preg_match( $matcher, $number, $hit ) ) {
				$unparsed[] = $number;
				continue;
			}
			$year             = isset( $hit['year'] ) && '' !== $hit['year'] ? $hit['year'] : '-';
			$years[ $year ]   = $years[ $year ] ?? array();
			$years[ $year ][] = (int) $hit['seq'];
		}
		ksort( $years );
		return array(
			'years'    => $years,
			'unparsed' => $unparsed,
		);
	}

	/** Wie viele verwaiste Dateien die Pruefung hoechstens nennt (Paket 4, LGP-0231-020). */
	public const WAISEN_GRENZE = 20;

	/** Where the daily verification leaves its result. */
	private const OPTION = 'saldofest_archive_integrity';

	/**
	 * Option: die Dateien ohne Zeile, wie der Tageslauf sie zuletzt fand (Paket 4, LGP-6005-019) - `at` und `namen`.
	 *
	 * Gefragt wurde bei jedem Aufruf des Reiters: jede Zeile seit Beginn, zwei Verzeichnisse, ein `is_dir()` je Datei -
	 * bei 500 Rechnungen im Monat rund 24 000 Abfragen fuer eine Antwort, die sich mit einer Rechnung im Tag aendert.
	 */
	public const WAISEN = 'saldofest_archive_waisen';

	/**
	 * Wie viele Belege ein Lauf pruefet (Befund C5-10).
	 *
	 * Dieselbe Zahl wie bisher - was sich geaendert hat, ist WELCHE zehntausend:
	 * nicht jeden Tag die juengsten, sondern der naechste Stapel der Runde.
	 */
	private const BATCH = 10000;

	/** Cron hook of the daily verification. */
	private const CRON_HOOK = 'saldofest_daily_archive_check';

	/**
	 * Wie lange ein Lauf hoechstens prueft, in Sekunden (Paket 4, LGP-0231-012).
	 *
	 * Zehntausend Belege sind rund ein Gigabyte zu lesen, in EINER Anfrage des Zeitplans. Brach sie ab (Zeitgrenze des
	 * Webservers, Speicher, Neustart), war der ganze Stapel verloren - Zeiger und Befunde standen erst am Ende. Jetzt
	 * endet der Lauf nach dieser Frist, sichert seinen Stand alle `ZWISCHENSTAND` Belege und plant den Rest in einer
	 * Minute nach.
	 */
	private const ZEITBUDGET_S = 20;

	/** Nach wie vielen Belegen der Lauf seinen Stand sichert. */
	private const ZWISCHENSTAND = 500;

	/** Option: das Pruefbuch der Laeufe (Paket 4, LGP-0231-011). */
	public const PRUEFBUCH = 'saldofest_archive_pruefbuch';

	/** So viele Laeufe haelt das Pruefbuch - gut ein Jahr. */
	private const PRUEFBUCH_GROESSE = 400;

	/**
	 * Hook the daily verification.
	 */
	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'on_daily_check' ) );
	}

	/**
	 * Ensure the daily recurrence exists - at `init`, via
	 * `Plugin::ensure_schedules()` ([584], O-4-017).
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 2 * HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Die Gegenrichtung (Befund P-10-006).
	 *
	 * Ein Shop ohne einen einzigen Beleg braucht keine taegliche Pruefung
	 * seines Archivs. Wer den ersten Beleg ausstellt, bekommt den Haken beim
	 * naechsten `init` zurueck - `Plugin::ensure_schedules()` fragt bei jedem
	 * Aufruf neu.
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * Missing numbers - the half that runs on EVERY render.
	 *
	 * Cheap on purpose: one column, no row objects, no file access. It is
	 * also the half that catches the worse failure, because a removed
	 * document takes its file with it.
	 *
	 * @param array{years: array<string, array<int, int>>, unparsed: array<int, string>}|null $gruppen Schon gelesene Gruppen (Befund M-4), oder null.
	 * @return array<string, array<int, int>> Year => missing sequence numbers.
	 */
	public static function completeness( ?array $gruppen = null ): array {
		$out = array();
		// Paket 4 (LGP-0418-012): der Zaehler sagt, bis wohin der Kreis seines Jahres reicht - eine Zeile, keine Datei.
		$stand = Numbering::zaehlerstand();
		foreach ( ( $gruppen ?? self::gruppiert() )['years'] as $year => $drawn ) {
			$eigenes = null !== $stand && ( '-' === (string) $year || (string) $stand['year'] === (string) $year );
			$gaps    = self::fehlende( $drawn, $eigenes ? $stand['last'] : null, Numbering::spruenge( (string) $year ) );
			if ( array() !== $gaps ) {
				$out[ (string) $year ] = $gaps;
			}
		}
		return $out;
	}

	/**
	 * Der Nummernkreis, einmal gelesen und einmal nach Jahren sortiert
	 * (Befund M-4).
	 *
	 * HIER LAG DREIMAL DIESELBE ARBEIT. `check()` läuft bei jedem Aufruf des
	 * Rechnungsreiters und rief drei Auskünfte auf — `completeness()`,
	 * `unreadable_numbers()`, `counter_behind_archive()`. Jede holte sich
	 * `InvoicesRepo::numbers()` selbst und schickte die Nummern durch
	 * `by_year()`. Drei vollständige Lesungen der Spalte `number`, drei
	 * Durchläufe des Musters.
	 *
	 * Gemessen am 21.09.2026 (PHP 8.1, nur die Regex-Hälfte, ohne
	 * Datenbank): 30 000 Nummern dreimal gruppiert kosten 67,4 ms, 5 000
	 * Nummern 28,6 ms. Blaupause 8.2 gibt dem Reiter 300 ms über Grundlast —
	 * und fünf Jahre mit 500 Rechnungen im Monat sind genau die 30 000, für
	 * die sich diese Software lohnt.
	 *
	 * Wer die Gruppen schon hat, reicht sie weiter; wer sie nicht hat,
	 * bekommt sie hier. Ein leeres Muster ergibt leere Gruppen — dieselbe
	 * Antwort wie vorher, nur an einer Stelle statt an dreien.
	 *
	 * Paket 4 (LGP-5154-001): mit den Nummern, die als Datei im Archiv des laufenden Jahres liegen. Die Zeilen fallen mit
	 * einer zurueckgespielten Datenbank zurueck, die Dateien nicht - und genau gegen diese Lage steht
	 * `counter_behind_archive()`. Eine Datei ohne Zeile ist damit keine Luecke mehr; sie steht als Waise in
	 * `orphan_files()`.
	 *
	 * @param int|null $jahr Das Jahr, dessen Archivordner mitzaehlt; null fuer das laufende (Berlin).
	 * @return array{years: array<string, array<int, int>>, unparsed: array<int, string>}
	 */
	private static function gruppiert( ?int $jahr = null ): array {
		$pattern = (string) ( InvoiceSettings::all()['numbering']['pattern'] ?? '' );
		if ( '' === $pattern ) {
			return array(
				'years'    => array(),
				'unparsed' => array(),
			);
		}
		$jahr = $jahr ?? (int) ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )->format( 'Y' );
		return self::by_year( array_values( array_unique( array_merge( InvoicesRepo::numbers(), self::nummern_aus_dateien( $jahr ) ) ) ), $pattern );
	}

	/**
	 * The numbers this archive holds that the CURRENT pattern cannot read
	 * (Befund A09-04).
	 *
	 * `by_year()` trennt sie seit jeher heraus - ausdruecklich, damit keine
	 * Nummer in einen falschen Jahreskorb gezwungen wird - und
	 * `completeness()` liess den Topf danach fallen. Nirgends gezaehlt,
	 * nirgends gemeldet. Wer sein Nummernmuster aendert, hat ab diesem Tag
	 * ein Archiv, dessen aeltere Haelfte in keiner Vollstaendigkeitspruefung
	 * mehr vorkommt - und die Pruefung sagt "vollstaendig".
	 *
	 * @param array{years: array<string, array<int, int>>, unparsed: array<int, string>}|null $gruppen Schon gelesene Gruppen (Befund M-4), oder null.
	 * @return array<int, string>
	 */
	public static function unreadable_numbers( ?array $gruppen = null ): array {
		return ( $gruppen ?? self::gruppiert() )['unparsed'];
	}

	/**
	 * Whether the counter stands ABOVE everything the archive holds
	 * (Befund A09-04).
	 *
	 * Die gefaehrlichste Lage, die dieses Archiv kennt, und bis zum
	 * 14.09.2026 sah sie niemand: Nach dem Zuruecksspielen einer AELTEREN
	 * Datenbanksicherung steht der Zaehler wieder auf einer Nummer, die es
	 * schon gibt. Die Luecken-Pruefung schweigt dazu - es fehlt ja nichts -,
	 * und der Kreis vergibt die naechsten Nummern ein zweites Mal. Zwei
	 * Rechnungen mit derselben Nummer sind der Fehler, gegen den ein
	 * Nummernkreis ueberhaupt existiert.
	 *
	 * Null heisst "kann ich nicht sagen" (kein Zaehler, keine Nummer, ein
	 * Muster, das nichts liest); eine Zahl ist die naechste Nummer, die
	 * bereits vergeben waere.
	 *
	 * @param \DateTimeImmutable|null                                                         $on Stichtag, oder null fuer heute.
	 * @param array{years: array<string, array<int, int>>, unparsed: array<int, string>}|null $gruppen Schon gelesene Gruppen (Befund M-4), oder null.
	 */
	public static function counter_behind_archive( ?\DateTimeImmutable $on = null, ?array $gruppen = null ): ?int {
		$on = $on ?? new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) );
		// Paket 4 (LGP-5154-001): Die Gruppen tragen seither auch die Dateien des Archivs (`gruppiert()`).
		$years = ( $gruppen ?? self::gruppiert( (int) $on->format( 'Y' ) ) )['years'];
		// Kein Muster, oder ein Archiv ohne lesbare Nummer: Dann gibt es
		// nichts, wovor der Zaehler stehen koennte - und der Zaehler selbst
		// muss dafuer nicht gezogen werden.
		if ( array() === $years ) {
			return null;
		}
		$next = Numbering::next_number( $on );
		return self::reuse_ahead( $years, $next, $on );
	}

	/**
	 * Die Rechnungsnummern, die als Datei im Archiv eines Jahres liegen (Paket 4, LGP-5154-001).
	 *
	 * Eine Rechnung heisst auf der Platte `<Nummer>-<16 Hexzeichen>.pdf` und `.xml` (`Issuer`, `Storage::random_suffix()`;
	 * `/` und `\` der Nummer als `-`). Was anders heisst - Schutzdateien, Wartestaende, Fremdes -, ist keine Nummer.
	 *
	 * @param int $jahr Das Jahr des Ordners `rechnungen/<Jahr>`.
	 * @return array<int, string>
	 */
	public static function nummern_aus_dateien( int $jahr ): array {
		// Ueber `root()`, nicht `dir()`: Eine Frage legt keine Ordner an (LGP-6005-005).
		$root = Storage::root();
		$dir  = null === $root ? '' : $root . '/rechnungen/' . $jahr;
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}
		return self::nummern_aus_namen( (array) scandir( $dir ) );
	}

	/**
	 * Die Regel dahinter, rein: Dateinamen zu Rechnungsnummern.
	 *
	 * @param array<int, mixed> $namen Dateinamen ohne Pfad.
	 * @return array<int, string>
	 */
	public static function nummern_aus_namen( array $namen ): array {
		$nummern = array();
		foreach ( $namen as $name ) {
			if ( 1 === preg_match( '/^(.+)-[0-9a-f]{16}\.(?:pdf|xml)$/', (string) $name, $teile ) ) {
				$nummern[ $teile[1] ] = true;
			}
		}
		return array_map( 'strval', array_keys( $nummern ) );
	}

	/**
	 * Der Befund vor einer Nummernziehung, wenn der Zaehler hinter dem Archiv steht - oder null (Paket 4, LGP-5154-001).
	 *
	 * Bis Paket 4 sah nur der Reiter die Lage, und nur an den Zeilen; ausgestellt wurde trotzdem. Jetzt haelt die
	 * Ausstellung an, bevor eine Nummer zum zweiten Mal entsteht, und der Satz nennt den Handgriff.
	 *
	 * Durchsicht Paket 4 ([836]): Gefragt wird nach der EINEN Nummer, die gleich gezogen wird - am eindeutigen Schluessel
	 * der Tabelle und unter den Dateien ihres Jahres. Hier stand `counter_behind_archive()`: jede Ausstellung, auch die im
	 * Bezahlvorgang der Kundin, las alle Nummern aller Jahre aus der Datenbank und den ganzen Jahresordner durch einen
	 * regulaeren Ausdruck. Nach einer zurueckgespielten Datenbank liegt die naechste Nummer als Datei da - die Lage, fuer
	 * die es die Sperre gibt -; die Uebersicht ueber den ganzen Bestand bleibt dem Reiter.
	 *
	 * @param \DateTimeImmutable $on Tag der Ausstellung.
	 * @return array{code: string, field: string, message: string}|null
	 */
	public static function sperre_vor_ziehung( \DateTimeImmutable $on ): ?array {
		$pattern = (string) ( InvoiceSettings::all()['numbering']['pattern'] ?? '' );
		if ( '' === $pattern ) {
			return null;
		}
		$doppelt = Numbering::next_number( $on );
		$nummer  = Numbering::render( $pattern, $on, $doppelt );
		if ( ! InvoicesRepo::nummer_vergeben( $nummer ) && ! self::datei_mit_nummer( (int) $on->format( 'Y' ), $nummer ) ) {
			return null;
		}
		return array(
			'code'    => 'numbering',
			'field'   => 'numbering.next',
			'message' => sprintf(
				/* translators: 1: invoice number that already exists, 2: next free sequence number */
				__( 'Ihr Rechnungsarchiv enthält schon die Rechnung %1$s – der Nummernkreis würde sie ein zweites Mal vergeben. Das geschieht, wenn eine ältere Datenbanksicherung zurückgespielt wurde. Saldofest stellt keine Rechnung aus, bis der Zähler hinter der höchsten Nummer steht: Tragen Sie unter E-Rechnung bei „Nächste Rechnungsnummer“ %2$d ein. Es wurde keine Nummer verbraucht.', 'saldofest' ),
				$nummer,
				self::naechste_freie( $on )
			),
		);
	}

	/**
	 * Liegt eine Rechnung dieser Nummer als Datei im Ordner ihres Jahres? Ein Blick je Eintrag, ohne Muster und ohne
	 * Liste (`sperre_vor_ziehung()`).
	 *
	 * @param int    $jahr   Das Jahr des Ordners `rechnungen/<Jahr>`.
	 * @param string $nummer Rechnungsnummer.
	 */
	public static function datei_mit_nummer( int $jahr, string $nummer ): bool {
		// Ueber `root()`, nicht `dir()`: Eine Frage legt keine Ordner an (LGP-6005-005).
		$root = Storage::root();
		$pfad = null === $root ? '' : $root . '/rechnungen/' . $jahr;
		if ( '' === $pfad || ! is_dir( $pfad ) ) {
			return false;
		}
		$ordner = opendir( $pfad );
		if ( false === $ordner ) {
			return false;
		}
		// Wie `Issuer` die Datei nennt: `/` und `\` der Nummer als `-`, dann `-<16 Hexzeichen>.pdf|.xml`.
		$anfang   = str_replace( array( '/', '\\' ), '-', $nummer ) . '-';
		$gefunden = false;
		$name     = readdir( $ordner );
		while ( false !== $name && ! $gefunden ) {
			$gefunden = str_starts_with( $name, $anfang ) && 1 === preg_match( '/^-[0-9a-f]{16}\.(?:pdf|xml)$/', substr( $name, strlen( $anfang ) - 1 ) );
			$name     = readdir( $ordner );
		}
		closedir( $ordner );
		return $gefunden;
	}

	/**
	 * Die hoechste Folgenummer, die Zeilen und Dateien des Jahres tragen - oder 0 (Paket 4, LGP-0232-001, LGP-5152-019).
	 *
	 * „Vergeben“ ist, was es gibt: Die Zaehlerzeile allein faellt mit einer zurueckgespielten Datenbank zurueck.
	 *
	 * @param \DateTimeImmutable $on Tag, fuer den gefragt wird.
	 */
	public static function hoechste_im_archiv( \DateTimeImmutable $on ): int {
		$years  = self::gruppiert( (int) $on->format( 'Y' ) )['years'];
		$bucket = $years[ $on->format( 'Y' ) ] ?? ( $years['-'] ?? array() );
		return array() === $bucket ? 0 : (int) max( $bucket );
	}

	/**
	 * Die erste Folgenummer hinter allem, was Zeilen und Dateien des Jahres tragen.
	 *
	 * @param \DateTimeImmutable $on Tag der Ausstellung.
	 */
	private static function naechste_freie( \DateTimeImmutable $on ): int {
		$hoechste = self::hoechste_im_archiv( $on );
		return 0 === $hoechste ? Numbering::next_number( $on ) : $hoechste + 1;
	}

	/**
	 * Die Regel dahinter, rein: Steht die naechste Nummer NICHT ueber allem,
	 * was der Jahreskorb schon haelt, wird sie ein zweites Mal vergeben.
	 *
	 * Ein Muster ohne Jahresgruppe sammelt alles im Korb `-`; dann gilt die
	 * Frage ueber den ganzen Bestand, und das ist richtig so - ohne
	 * Jahreswechsel gibt es nur eine Folge.
	 *
	 * @param array<string, array<int, int>> $years Jahr => vergebene Folgenummern.
	 * @param int                            $next  Die Nummer, die der Zaehler als naechste ausgeben wuerde.
	 * @param \DateTimeImmutable             $on    Der Tag, fuer den gezogen wuerde.
	 * @return int|null Die Nummer, die doppelt entstuende - oder null.
	 */
	public static function reuse_ahead( array $years, int $next, \DateTimeImmutable $on ): ?int {
		$bucket = $years[ $on->format( 'Y' ) ] ?? ( $years['-'] ?? array() );
		if ( array() === $bucket ) {
			return null;
		}
		return $next <= max( $bucket ) ? $next : null;
	}

	/**
	 * Files in the invoice directories that no row points at (Befund A09-04).
	 *
	 * Die Pruefung ging bis zum 14.09.2026 nur in EINE Richtung: zu jeder
	 * Zeile die Datei. Die andere Richtung - zu jeder Datei die Zeile - stellte
	 * niemand, und genau dort steht der Fall, den ein Archiv fuerchtet: eine
	 * Rechnung, deren Zeile verschwunden ist. Sie faellt aus jeder Zaehlung,
	 * aus jeder Luecken-Pruefung und aus jedem Export - und ihre Datei liegt
	 * weiter da.
	 *
	 * Zwei Jahre, wie beim Kehraus: das laufende und das davor. Weiter zurueck
	 * kostet Verzeichnisse, die sich nie aendern.
	 *
	 * @param int $limit Obergrenze der gemeldeten Namen.
	 * @return array<int, string> Dateinamen ohne Pfad.
	 */
	public static function orphan_files( int $limit = self::WAISEN_GRENZE ): array {
		// Z-5: das BERLINER Jahr, nicht das von UTC. Die Verzeichnisse heissen
		// nach `Issuer::today()`, und das ist Berlin (5.9.5); in der ersten
		// Stunde des Neujahrsmorgens suchte diese Schleife im falschen Ordner.
		$year  = (int) ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )->format( 'Y' );
		$known = array();
		// Paket 4 (LGP-6005-019): die Zeilen der beiden Jahre, deren Ordner hier gelesen werden - der Ordner traegt das
		// Jahr des Rechnungsdatums.
		foreach ( InvoicesRepo::all_paths( ( $year - 1 ) . '-01-01' ) as $path ) {
			$known[ basename( $path ) ] = true;
		}
		$out = array();
		foreach ( array( $year, $year - 1 ) as $folder ) {
			// Paket 4 (LGP-6005-005): suchen, nicht anlegen. `Storage::dir()` legte den Ordner samt vier Schutzdateien an -
			// die Pruefung darunter konnte nie greifen - und warf ohne beschreibbare Ablage mitten im Tageslauf.
			$dir = Storage::locate( 'rechnungen/' . $folder );
			if ( null === $dir || ! is_dir( $dir ) ) {
				continue;
			}
			foreach ( (array) scandir( $dir ) as $entry ) {
				$entry = (string) $entry;
				if ( '.' === $entry || '..' === $entry || is_dir( $dir . '/' . $entry ) ) {
					continue;
				}
				// Die Schutzdateien, die `Storage::protect()` selbst anlegt,
				// gehoeren keiner Rechnung und sind keine Waisen.
				if ( in_array( $entry, array( '.htaccess', 'web.config', 'index.html', 'index.php' ), true ) ) {
					continue;
				}
				// Ein Rest eines abgebrochenen Laufs traegt seine eigene
				// Endung und wird vom Kehraus abgeraeumt (STALE_TEMP_SECONDS).
				// Paket 4 (LGP-0224-024): nach derselben Regel wie der Kehraus.
				if ( Storage::ist_wartename( $entry ) || str_ends_with( $entry, '.tmp' ) || str_ends_with( $entry, '.part' ) ) {
					continue;
				}
				if ( ! isset( $known[ $entry ] ) ) {
					$out[] = $entry;
				}
				if ( count( $out ) >= $limit ) {
					return $out;
				}
			}
		}
		return $out;
	}

	/**
	 * Wo die naechste Runde anfaengt - die Entscheidung des rollierenden
	 * Laufs, getrennt von der Datenbank (Befund C5-10).
	 *
	 * Sie steht hier fuer sich, weil sie sonst nirgends geprueft werden kann:
	 * `BATCH` ist zehntausend, und ein Test, der zehntausendein Belege saet,
	 * ist keiner. Dasselbe Muster wie beim DATEV-Treiber - der Lauf liest,
	 * dieses Stueck urteilt.
	 *
	 * Drei Ausgaenge:
	 *   - der Anfang (`after === 0`): frische Runde, Befunde von vorn
	 *   - mittendrin mit Zeilen: weiter, Befunde der Runde bleiben stehen
	 *   - mittendrin OHNE Zeilen: die Runde ist zu Ende, es faengt von vorn an
	 *
	 * `fresh` heisst "die Befundliste beginnt leer" - ein Stapel, der heute
	 * nichts findet, sagt nichts ueber den Beleg von gestern, aber am
	 * Rundenanfang zaehlt nur, was diese Runde sieht.
	 *
	 * @param int  $after       Zuletzt gepruefte Kennung (0 = Anfang).
	 * @param bool $batch_empty Ob der Stapel ab `$after` leer war.
	 * @return array{after: int, restarted: bool, fresh: bool}
	 */
	public static function round_start( int $after, bool $batch_empty ): array {
		if ( $after > 0 && $batch_empty ) {
			return array(
				'after'     => 0,
				'restarted' => true,
				'fresh'     => true,
			);
		}
		return array(
			'after'     => $after,
			'restarted' => false,
			'fresh'     => 0 === $after,
		);
	}

	/**
	 * Wo der naechste Lauf weitermacht (Paket 4, LGP-0231-001).
	 *
	 * Eine Runde endete nur an einem LEEREN Stapel. Ein Shop, der jeden Tag Rechnungen ausstellt, hat nach dem Ende der
	 * Tabelle immer einen neuen Stapel - die eine Rechnung von heute -, und die Runde fing nie wieder von vorn an: Aeltere
	 * Belege wurden nach der ersten Runde nie mehr geprueft. Ein Stapel, der nicht voll war, hat das Ende erreicht; der
	 * naechste Lauf beginnt die naechste Runde.
	 *
	 * @param int $cursor  Zuletzt gepruefte Kennung.
	 * @param int $gelesen Wie viele Belege dieser Lauf las.
	 * @param int $stapel  Wie viele er hoechstens las.
	 */
	public static function naechster_cursor( int $cursor, int $gelesen, int $stapel ): int {
		return $gelesen < $stapel ? 0 : $cursor;
	}

	/**
	 * Hash every stored document against what was recorded - the half that
	 * runs on the DAILY schedule, never on a page view.
	 *
	 * It costs about five milliseconds per document. On the screen that was
	 * measured at **1786 ms median** against a budget of 300 ms over baseline
	 * (8.2), for 300 invoices - and it grows with the archive, so a shop with
	 * ten thousand documents would have waited most of a minute for its
	 * invoice list. A verification that makes the screen unusable is a
	 * verification that gets removed, and then nobody checks at all.
	 *
	 * @return array<int, array{number: string, pdf: string, xml: string}>
	 */
	public static function verify_files_daily(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		// Befund C5-10: Hier stand `InvoicesRepo::query( array(), 10000 )` -
		// die juengsten zehntausend, jeden Tag dieselben. Fuer alles darueber
		// meldete der Lauf "vollstaendig", ohne je hingesehen zu haben. Ein
		// Shop mit mehr Belegen bekam fuer seinen aelteren Bestand nie wieder
		// eine Antwort, und der Bildschirm sagte trotzdem nichts anderes.
		//
		// Jetzt rollierend: jeder Lauf nimmt den naechsten Stapel ab der
		// zuletzt geprueften Kennung; ist er leer, faengt die Runde von vorn
		// an. Damit ist jeder Beleg regelmaessig an der Reihe - wie oft,
		// haengt an der Groesse des Archivs, und genau das sagt der Zustand
		// unten auch.
		$after = isset( $stored['cursor'] ) ? (int) $stored['cursor'] : 0;
		$rows  = InvoicesRepo::batch_after( $after, self::BATCH );
		$round = self::round_start( $after, array() === $rows );
		$after = $round['after'];
		if ( $round['restarted'] ) {
			$rows = InvoicesRepo::batch_after( 0, self::BATCH );
		}

		// Befunde bleiben ueber die Runde stehen: Ein Stapel, der heute
		// nichts findet, sagt nichts ueber den Beleg von gestern. Sie werden
		// beim Rundenanfang geleert und dabei je Nummer entdoppelt.
		$findings = $round['fresh'] ? array() : self::last_file_findings();
		$known    = array();
		foreach ( $findings as $finding ) {
			$known[ (string) $finding['number'] ] = true;
		}

		$cursor      = $after;
		$frist       = microtime( true ) + self::ZEITBUDGET_S;
		$gelesen     = 0;
		$abgebrochen = false;
		foreach ( $rows as $row ) {
			if ( $gelesen > 0 && microtime( true ) > $frist ) {
				$abgebrochen = true;
				break;
			}
			++$gelesen;
			$cursor  = max( $cursor, (int) ( $row['id'] ?? 0 ) );
			$verdict = InvoicesRepo::verify_files( $row );
			$number  = (string) ( $row['number'] ?? '' );
			// Paket 4 (LGP-0422-013): Die Pruefsummen sagen, dass die Dateien unveraendert sind - nicht, dass die Zeile
			// noch zu ihnen passt. Wer Nummer, Datum oder Betrag in der Tabelle von Hand aenderte, blieb unbemerkt, und der
			// Buchungsstapel trug eine Nummer, die auf keinem Beleg steht. Die XML ist ohnehin gelesen; sie ist der Massstab.
			$weg   = 'ok' === $verdict['xml'] ? Storage::open( (string) ( $row['xml_path'] ?? '' ) ) : null;
			$zeile = null !== $weg ? self::zeile_gegen_beleg( $row, (string) file_get_contents( $weg ) ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- eigene Datei im Archiv, ueber Storage::open() geprueft.
			if ( 'ok' !== $verdict['pdf'] || ( 'ok' !== $verdict['xml'] && 'unknown' !== $verdict['xml'] ) || array() !== $zeile ) {
				if ( ! isset( $known[ $number ] ) ) {
					$finding = array(
						'number' => $number,
						'pdf'    => $verdict['pdf'],
						'xml'    => $verdict['xml'],
					);
					if ( array() !== $zeile ) {
						$finding['zeile'] = $zeile;
					}
					$findings[]       = $finding;
					$known[ $number ] = true;
				}
			} elseif ( isset( $known[ $number ] ) ) {
				// Wieder in Ordnung - der Betreiber hat die Datei
				// zurueckgelegt. Ein Befund, der stehenbleibt, obwohl er
				// behoben ist, ist derselbe Fehler in der anderen Richtung.
				$findings = array_values(
					array_filter(
						$findings,
						static function ( array $finding ) use ( $number ): bool {
							return (string) $finding['number'] !== $number;
						}
					)
				);
				unset( $known[ $number ] );
			}
			if ( 0 === $gelesen % self::ZWISCHENSTAND ) {
				// Bricht die Anfrage danach ab, ist dieser Teil nicht verloren.
				self::stand_sichern( $findings, $cursor, $gelesen );
			}
		}

		$naechster = $abgebrochen ? $cursor : self::naechster_cursor( $cursor, count( $rows ), self::BATCH );
		self::stand_sichern( $findings, $naechster, $gelesen );
		if ( $abgebrochen ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
		}
		self::ins_pruefbuch(
			array(
				'at'          => time(),
				'von'         => $after,
				'bis'         => $cursor,
				'geprueft'    => $gelesen,
				'befunde'     => count( $findings ),
				'nummern'     => array_slice( array_column( $findings, 'number' ), 0, 20 ),
				'abgebrochen' => $abgebrochen,
			)
		);
		return $findings;
	}

	/**
	 * Der Stand eines Laufs, gesichert (Paket 4, LGP-0231-012).
	 *
	 * @param array<int, array<string, mixed>> $findings Befunde der Runde.
	 * @param int                              $cursor   Wo der naechste Lauf beginnt.
	 * @param int                              $gelesen  Wie viele Belege dieser Lauf las.
	 */
	private static function stand_sichern( array $findings, int $cursor, int $gelesen ): void {
		update_option(
			self::OPTION,
			array(
				'at'      => time(),
				'files'   => $findings,
				'cursor'  => $cursor,
				'checked' => $gelesen,
				'total'   => InvoicesRepo::count(),
			),
			false
		);
	}

	/**
	 * Ein Eintrag im Pruefbuch (Paket 4, LGP-0231-011).
	 *
	 * Ein Lauf ohne Befund schrieb keine Zeile, der Zustand wurde jeden Tag ueberschrieben, und Warnungen verdraengte der
	 * Ring des Protokolls. Wer nach der Sicherung der Unveraenderbarkeit fragt (GoBD), bekam keine Antwort darauf, DASS
	 * geprueft wurde. Das Pruefbuch haelt jeden Lauf: wann, welcher Bereich, wie viele Belege, was gefunden wurde.
	 *
	 * @param array<string, mixed> $eintrag Der Lauf.
	 */
	private static function ins_pruefbuch( array $eintrag ): void {
		$buch   = self::pruefbuch();
		$buch[] = $eintrag;
		update_option( self::PRUEFBUCH, array_slice( $buch, -self::PRUEFBUCH_GROESSE ), false );
	}

	/**
	 * Das Pruefbuch, aelteste Eintraege zuerst.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function pruefbuch(): array {
		$buch = get_option( self::PRUEFBUCH, array() );
		return is_array( $buch ) ? array_values( array_filter( $buch, 'is_array' ) ) : array();
	}

	/**
	 * Das Pruefbuch als CSV fuer den Download - Semikolon, deutsche Kopfzeile, Datum in Berliner Zeit. Rein.
	 *
	 * @param array<int, array<string, mixed>> $buch Eintraege aus `pruefbuch()`.
	 */
	public static function pruefbuch_csv( array $buch ): string {
		$zeilen = array( 'Zeitpunkt;Ab Beleg-Kennung;Bis Beleg-Kennung;Geprüfte Belege;Befunde;Nummern mit Befund;Vorzeitig beendet' );
		$zone   = new \DateTimeZone( 'Europe/Berlin' );
		foreach ( $buch as $eintrag ) {
			$zeilen[] = implode(
				';',
				array(
					( new \DateTimeImmutable( '@' . (int) ( $eintrag['at'] ?? 0 ) ) )->setTimezone( $zone )->format( 'd.m.Y H:i' ),
					(string) (int) ( $eintrag['von'] ?? 0 ),
					(string) (int) ( $eintrag['bis'] ?? 0 ),
					(string) (int) ( $eintrag['geprueft'] ?? 0 ),
					(string) (int) ( $eintrag['befunde'] ?? 0 ),
					'"' . str_replace( '"', '""', implode( ', ', array_map( 'strval', (array) ( $eintrag['nummern'] ?? array() ) ) ) ) . '"',
					empty( $eintrag['abgebrochen'] ) ? 'nein' : 'ja',
				)
			);
		}
		return implode( "\r\n", $zeilen ) . "\r\n";
	}

	/**
	 * Passt die Zeile noch zu ihrem Beleg? Rein (Paket 4, LGP-0422-013).
	 *
	 * Gelesen werden Nummer (BT-1), Datum (BT-2) und Gesamtbetrag (BT-112) aus der XML - dieselben drei Werte, die der
	 * Buchungsstapel aus der Zeile nimmt.
	 *
	 * @param array<string, mixed> $row Die Zeile.
	 * @param string               $xml Die XML ihres Belegs.
	 * @return array<int, string> Die Felder, die abweichen (deutsch), leer bei Uebereinstimmung.
	 */
	public static function zeile_gegen_beleg( array $row, string $xml ): array {
		if ( 1 !== preg_match( '#<rsm:ExchangedDocument>\s*<ram:ID>([^<]*)</ram:ID>#', $xml, $nummer ) ) {
			return array();
		}
		$abweichend = array();
		if ( (string) ( $row['number'] ?? '' ) !== html_entity_decode( $nummer[1], ENT_QUOTES | ENT_XML1, 'UTF-8' ) ) {
			$abweichend[] = 'Nummer';
		}
		if ( 1 === preg_match( '#<ram:IssueDateTime>\s*<udt:DateTimeString format="102">(\d{8})</udt:DateTimeString>#', $xml, $datum )
			&& str_replace( '-', '', (string) ( $row['issue_date'] ?? '' ) ) !== $datum[1] ) {
			$abweichend[] = 'Datum';
		}
		if ( 1 === preg_match( '#<ram:GrandTotalAmount[^>]*>(-?\d+(?:\.\d+)?)</ram:GrandTotalAmount>#', $xml, $betrag )
			&& (int) ( $row['total_gross_cents'] ?? 0 ) !== Money::to_cents( $betrag[1] ) ) {
			$abweichend[] = 'Betrag';
		}
		return $abweichend;
	}

	/**
	 * Der Haken selbst (Befund P-8-014).
	 *
	 * `do_action()` nimmt keinen Rueckgabewert entgegen und wirft ihn
	 * wortlos weg. Der taegliche Lauf ist der EINZIGE Weg, auf dem diese
	 * Pruefung im Alltag stattfindet - und seine Befundliste, die Liste der
	 * Belege, die nicht mehr zu ihrer Pruefsumme passen, endete damit im
	 * Nichts. Im Zustand steht sie zwar, aber nur als Momentaufnahme: Wer
	 * morgen nachsieht, sieht die Lage von morgen und erfaehrt nie, dass
	 * gestern etwas war.
	 *
	 * Deshalb eine `void`-Huelle: Sie ist das, was ein Haken sein darf, und
	 * sie schreibt die Zahl ins Protokoll, bevor sie sie fallen laesst.
	 * Diagnose (Blaupause 3.7) ist die Stelle, an der der Haendler sie
	 * spaeter wiederfindet.
	 */
	public static function on_daily_check(): void {
		self::waisen_pruefen();
		$findings = self::verify_files_daily();
		if ( array() === $findings ) {
			return;
		}
		// Paket 4 (LGP-1007-003): ein Fehler, keine Warnung. Ein veraenderter oder fehlender Beleg bleibt, bis jemand ihn
		// zuruecklegt - und Statuszeile, Diagnosedatei und Bewertungsbremse zaehlen nur Fehler.
		Log::error(
			'archive_integrity',
			'Daily archive check: documents no longer match their stored checksum.',
			array(
				'count'   => count( $findings ),
				'numbers' => array_slice( array_column( $findings, 'number' ), 0, 20 ),
			)
		);
	}

	/**
	 * Die Dateien ohne Zeile suchen und das Ergebnis ablegen - im Tageslauf, nicht im Seitenaufruf (Paket 4,
	 * LGP-6005-019; P-7-025 hatte es festgehalten und nie umgesetzt).
	 */
	private static function waisen_pruefen(): void {
		$namen = self::orphan_files();
		update_option(
			self::WAISEN,
			array(
				'at'    => time(),
				'namen' => $namen,
			),
			false
		);
		if ( array() !== $namen ) {
			// Eine Datei ohne Zeile ist der Fall, gegen den ein Archiv geprueft wird (A09-04) - ein Fehler, damit sie in
			// Statuszeile und Diagnosedatei steht.
			Log::error( 'archive_orphan_files', 'Daily archive check: files in the invoice folder without a stored invoice.', array( 'files' => $namen ) );
		}
	}

	/**
	 * Die Dateien ohne Zeile aus dem letzten Tageslauf - leer, solange er nicht lief (Paket 4, LGP-6005-019).
	 *
	 * @return array<int, string>
	 */
	public static function letzte_waisen(): array {
		$stand = get_option( self::WAISEN, array() );
		return is_array( $stand ) && isset( $stand['namen'] ) && is_array( $stand['namen'] )
			? array_values( array_map( 'strval', $stand['namen'] ) )
			: array();
	}

	/**
	 * What the last daily verification found. Empty when it never ran - an
	 * unanswered question, not an answer of "everything fine".
	 *
	 * @return array<int, array{number: string, pdf: string, xml: string}>
	 */
	public static function last_file_findings(): array {
		$stored = get_option( self::OPTION, array() );
		return is_array( $stored ) && isset( $stored['files'] ) && is_array( $stored['files'] )
			? $stored['files']
			: array();
	}

	/**
	 * Both halves, for the screen: the numbers now, the hashes from the last
	 * scheduled run.
	 *
	 * @return array{documents: int, missing_numbers: array<string, array<int, int>>, files: array<int, array{number: string, pdf: string, xml: string}>, coverage: array{at: int, cursor: int, total: int, rounds: int}, unreadable: array<int, string>, reuse_at: int|null, reuse_names?: array{next: string, highest: string}|null, orphans: array<int, string>}
	 */
	public static function check(): array {
		// Befund M-4: einmal lesen, einmal gruppieren, einmal zaehlen - und
		// die vier Auskuenfte darunter rechnen damit. Drei der Zeilen unten
		// holten sich das ganze Archiv frueher selbst.
		$gruppen = self::gruppiert();
		$total   = InvoicesRepo::count();
		$reuse   = self::counter_behind_archive( null, $gruppen );
		return array(
			'documents'       => $total,
			'missing_numbers' => self::completeness( $gruppen ),
			'files'           => self::last_file_findings(),
			'coverage'        => self::coverage( $total ),
			// Befund A09-04: die zwei Fragen, die der Rand stellt.
			'unreadable'      => self::unreadable_numbers( $gruppen ),
			'reuse_at'        => $reuse,
			'reuse_names'     => null === $reuse ? null : self::reuse_names( $reuse, $gruppen ),
			// Paket 4 (LGP-6005-019): aus dem Tageslauf, wie `files`.
			'orphans'         => self::letzte_waisen(),
		);
	}

	/**
	 * Die doppelte und die hoechste Nummer so, wie sie auf der Rechnung stehen (Paket 4, LGP-0231-018).
	 *
	 * Hier und nicht im Satz: Der Satz rechnet nur mit dem, was `check()` ihm gibt, und liest keine Einstellung.
	 *
	 * @param int                                                                        $reuse   Die Folgenummer, die es schon gibt.
	 * @param array{years: array<string, array<int, int>>, unparsed: array<int, string>} $gruppen Die gelesenen Gruppen.
	 * @return array{next: string, highest: string}
	 */
	private static function reuse_names( int $reuse, array $gruppen ): array {
		$pattern  = (string) ( InvoiceSettings::all()['numbering']['pattern'] ?? '' );
		$jetzt    = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) );
		$bucket   = $gruppen['years'][ $jetzt->format( 'Y' ) ] ?? ( $gruppen['years']['-'] ?? array() );
		$hoechste = array() === $bucket ? 0 : (int) max( $bucket );
		return array(
			'next'    => '' !== $pattern ? Numbering::render( $pattern, $jetzt, $reuse ) : (string) $reuse,
			'highest' => '' !== $pattern ? Numbering::render( $pattern, $jetzt, $hoechste ) : (string) $hoechste,
		);
	}

	/**
	 * Wie weit die rollierende Pruefung ist (Befund C5-10).
	 *
	 * Ohne diese Zahl behauptet der Bildschirm dasselbe wie vorher: Er zeigt
	 * die Befunde der letzten Runde und sagt nichts darueber, wie viel der
	 * Runde ueberhaupt geprueft wurde. Ein Bestand von 40.000 Belegen braucht
	 * vier Laeufe fuer eine Runde - das darf man wissen.
	 *
	 * Befund M-4: `$total` wird uebergeben statt selbst gezaehlt. Der
	 * einzige Aufrufer - `check()` - hat die Zahl eine Zeile vorher schon,
	 * und zwei `COUNT(*)` fuer eine Auskunft waren eines zu viel. Der
	 * Parameter ist absichtlich PFLICHT: Ein Vorgabewert waere eine zweite
	 * Zaehlung, die niemand sieht.
	 *
	 * @param int $total Wie viele Belege das Archiv haelt.
	 * @return array{at: int, cursor: int, total: int, rounds: int}
	 */
	public static function coverage( int $total ): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'at'     => isset( $stored['at'] ) ? (int) $stored['at'] : 0,
			'cursor' => isset( $stored['cursor'] ) ? (int) $stored['cursor'] : 0,
			'total'  => $total,
			// Wie viele Laeufe eine volle Runde braucht - 1, solange das
			// Archiv in einen Stapel passt.
			'rounds' => (int) max( 1, (int) ceil( $total / self::BATCH ) ),
		);
	}

	/**
	 * How much is wrong, as two numbers. Pure, so the rule can be tested by
	 * calling it - the test suite deliberately has no WordPress runtime, so
	 * anything that translates has to sit above this line (bootstrap.php).
	 *
	 * @param array{documents: int, missing_numbers: array<string, array<int, int>>, files: array<int, array{number: string, pdf: string, xml: string}>, coverage: array{at: int, cursor: int, total: int, rounds: int}, unreadable: array<int, string>, reuse_at: int|null, reuse_names?: array{next: string, highest: string}|null, orphans: array<int, string>} $result Result of check().
	 * @return array{missing: int, changed: int, unreadable: int, orphans: int, reuse_at: int|null, whole: bool}
	 */
	public static function summary( array $result ): array {
		$missing = 0;
		foreach ( $result['missing_numbers'] as $gaps ) {
			$missing += count( $gaps );
		}
		$changed = count( $result['files'] );
		// Befund A09-04: drei Fragen mehr, und die dritte ist die lauteste,
		// die dieses Archiv kennt.
		$unreadable = count( (array) ( $result['unreadable'] ?? array() ) );
		$orphans    = count( (array) ( $result['orphans'] ?? array() ) );
		$reuse      = isset( $result['reuse_at'] ) ? (int) $result['reuse_at'] : null;
		return array(
			'missing'    => $missing,
			'changed'    => $changed,
			'unreadable' => $unreadable,
			'orphans'    => $orphans,
			'reuse_at'   => $reuse,
			'whole'      => 0 === $missing && 0 === $changed && 0 === $unreadable && 0 === $orphans && null === $reuse,
		);
	}

	/**
	 * Die Befunde des Tageslaufs nach Art (Paket 4, LGP-5152-012): eine Datei fehlt, eine ist veraendert, oder die Zeile
	 * der Rechnungsliste weicht vom Beleg ab. Fehlt eine der beiden Dateien, zaehlt der Beleg als „fehlt“ - zuerst muss er
	 * wieder da sein.
	 *
	 * @param array<int, array<string, mixed>> $files Befunde aus `verify_files_daily()`.
	 * @return array{fehlt: string[], veraendert: string[], zeile: string[]} Rechnungsnummern je Art.
	 */
	public static function befund_arten( array $files ): array {
		$arten = array(
			'fehlt'      => array(),
			'veraendert' => array(),
			'zeile'      => array(),
		);
		foreach ( $files as $befund ) {
			$nummer  = (string) ( $befund['number'] ?? '' );
			$urteile = array( (string) ( $befund['pdf'] ?? '' ), (string) ( $befund['xml'] ?? '' ) );
			if ( in_array( 'missing', $urteile, true ) ) {
				$arten['fehlt'][] = $nummer;
			} elseif ( in_array( 'changed', $urteile, true ) ) {
				$arten['veraendert'][] = $nummer;
			} else {
				$arten['zeile'][] = $nummer;
			}
		}
		return $arten;
	}

	/**
	 * Hoechstens fuenf Nummern, dann „und N weitere“ - der Satz steht oben im Reiter, die ganze Liste im Pruefbuch.
	 *
	 * @param string[] $nummern Rechnungsnummern.
	 */
	private static function nummern_liste( array $nummern ): string {
		$gezeigt = array_slice( $nummern, 0, 5 );
		$rest    = count( $nummern ) - count( $gezeigt );
		return implode( ', ', $gezeigt ) . ( $rest > 0 ? ' ' . sprintf(
			/* translators: %s: how many more invoice numbers there are */
			_n( 'und %s weitere', 'und %s weitere', $rest, 'saldofest' ),
			\Saldofest\Format::count( $rest )
		) : '' );
	}

	/**
	 * Ob die tägliche Prüfung der Dateien noch nie lief, obwohl es sie längst hätte geben müssen - rein (Paket 2,
	 * Schritt 5.9; LGP-6003-011).
	 *
	 * `summary()` zählt eine Prüfung, die nie lief, als null veränderte Belege - und der Reiter zeigte ein ungeprüftes
	 * Archiv wie ein intaktes. Ab drei Tagen nach dem ersten Beleg ist „nie gelaufen“ eine Auskunft; davor wäre es ein
	 * Fehlalarm - nach dem Einschalten des Rechnungsmoduls, oder in einem ruhigen Shop, dessen erster Aufruf seit einem
	 * Tag die Prüfung eben erst anstößt (Durchsicht 5.9, wie LGP-0226-026).
	 *
	 * @param array{documents: int, coverage: array{at: int}} $result    Result of check().
	 * @param int|null                                        $aeltester Wann der älteste Beleg entstand.
	 * @param int                                             $jetzt     Unix-Sekunden.
	 */
	public static function ungeprueft( array $result, ?int $aeltester, int $jetzt ): bool {
		return 0 === (int) $result['coverage']['at'] && $result['documents'] > 0 && null !== $aeltester && $jetzt - $aeltester > 3 * DAY_IN_SECONDS;
	}

	/**
	 * Der Satz dazu.
	 */
	public static function ungeprueft_satz(): string {
		return __( 'Die tägliche Prüfung der Rechnungsdateien gegen ihre gespeicherten Prüfsummen ist noch nie gelaufen – ob eine Datei verändert wurde oder fehlt, ist also nicht geprüft. Sie läuft über den Zeitplan von WordPress (WP-Cron); steht der, sagt es ein Hinweis auf den Saldofest-Seiten.', 'saldofest' );
	}

	/**
	 * One German sentence for the merchant, or null when everything is whole.
	 *
	 * @param array{documents: int, missing_numbers: array<string, array<int, int>>, files: array<int, array{number: string, pdf: string, xml: string}>, coverage: array{at: int, cursor: int, total: int, rounds: int}, unreadable: array<int, string>, reuse_at: int|null, reuse_names?: array{next: string, highest: string}|null, orphans: array<int, string>} $result Result of check().
	 */
	public static function sentence( array $result ): ?string {
		$counts  = self::summary( $result );
		$missing = $counts['missing'];
		$changed = $counts['changed'];
		if ( $counts['whole'] ) {
			return null;
		}
		$parts = array();
		if ( $missing > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of missing invoice numbers */
				_n( '%s Rechnungsnummer fehlt im Archiv', '%s Rechnungsnummern fehlen im Archiv', $missing, 'saldofest' ),
				\Saldofest\Format::count( $missing )
			);
		}
		// Paket 4 (LGP-5152-012): Hier stand fuer jeden Befund des Tageslaufs „stimmt nicht mehr mit seiner gespeicherten
		// Pruefsumme ueberein“ - auch fuer eine Datei, die gar nicht mehr da ist -, und welche Belege, stand nur im
		// Ereignisprotokoll. Jetzt je Art ein Satz mit den Nummern: fehlt, veraendert, Liste weicht vom Beleg ab.
		$arten = self::befund_arten( (array) ( $result['files'] ?? array() ) );
		if ( array() !== $arten['fehlt'] ) {
			$parts[] = 1 === count( $arten['fehlt'] )
				/* translators: %s: invoice number */
				? sprintf( __( 'die Datei der Rechnung %s fehlt', 'saldofest' ), $arten['fehlt'][0] )
				: sprintf(
					/* translators: 1: number of invoices, 2: their numbers, comma separated */
					_n( 'die Dateien von %1$s Rechnung fehlen (%2$s)', 'die Dateien von %1$s Rechnungen fehlen (%2$s)', count( $arten['fehlt'] ), 'saldofest' ),
					\Saldofest\Format::count( count( $arten['fehlt'] ) ),
					self::nummern_liste( $arten['fehlt'] )
				);
		}
		if ( array() !== $arten['veraendert'] ) {
			$parts[] = 1 === count( $arten['veraendert'] )
				/* translators: %s: invoice number */
				? sprintf( __( 'die Datei der Rechnung %s wurde nach der Ausstellung verändert – sie passt nicht mehr zu ihrer gespeicherten Prüfsumme', 'saldofest' ), $arten['veraendert'][0] )
				: sprintf(
					/* translators: 1: number of invoices, 2: their numbers, comma separated */
					_n(
						'die Dateien von %1$s Rechnung wurden nach der Ausstellung verändert (%2$s) – sie passen nicht mehr zu ihren gespeicherten Prüfsummen',
						'die Dateien von %1$s Rechnungen wurden nach der Ausstellung verändert (%2$s) – sie passen nicht mehr zu ihren gespeicherten Prüfsummen',
						count( $arten['veraendert'] ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $arten['veraendert'] ) ),
					self::nummern_liste( $arten['veraendert'] )
				);
		}
		if ( array() !== $arten['zeile'] ) {
			$parts[] = 1 === count( $arten['zeile'] )
				/* translators: %s: invoice number */
				? sprintf( __( 'bei Rechnung %s weicht die Rechnungsliste vom Beleg ab', 'saldofest' ), $arten['zeile'][0] )
				: sprintf(
					/* translators: 1: number of invoices, 2: their numbers, comma separated */
					_n( 'bei %1$s Rechnung weicht die Rechnungsliste vom Beleg ab (%2$s)', 'bei %1$s Rechnungen weicht die Rechnungsliste vom Beleg ab (%2$s)', count( $arten['zeile'] ), 'saldofest' ),
					\Saldofest\Format::count( count( $arten['zeile'] ) ),
					self::nummern_liste( $arten['zeile'] )
				);
		}
		// Befund A09-04, drei Raender, die bis zum 14.09.2026 unsichtbar waren.
		if ( $counts['unreadable'] > 0 ) {
			$parts[] = sprintf(
				/* translators: %s: number of invoice numbers outside the current pattern */
				_n(
					'%s Rechnungsnummer passt nicht zum eingestellten Nummernmuster und wird von der Vollständigkeitsprüfung nicht erfasst',
					'%s Rechnungsnummern passen nicht zum eingestellten Nummernmuster und werden von der Vollständigkeitsprüfung nicht erfasst',
					$counts['unreadable'],
					'saldofest'
				),
				\Saldofest\Format::count( $counts['unreadable'] )
			);
		}
		if ( $counts['orphans'] > 0 ) {
			// Paket 4 (LGP-0231-020): `orphan_files()` zaehlt hoechstens bis zu seiner Grenze - dann heisst es „mindestens“.
			$parts[] = sprintf(
				/* translators: 1: "mindestens " or empty, 2: number of files without a matching row */
				_n(
					'%1$s%2$s Datei liegt im Rechnungsarchiv, ohne dass eine Rechnung dazu in der Rechnungsliste steht',
					'%1$s%2$s Dateien liegen im Rechnungsarchiv, ohne dass Rechnungen dazu in der Rechnungsliste stehen',
					$counts['orphans'],
					'saldofest'
				),
				$counts['orphans'] >= self::WAISEN_GRENZE ? __( 'mindestens ', 'saldofest' ) : '',
				\Saldofest\Format::count( $counts['orphans'] )
			);
		}
		if ( null !== $counts['reuse_at'] ) {
			// Paket 4 (LGP-0231-018): die ganze Nummer, nicht die Folgezahl - „die Nummer 42“ sagt niemandem, welche.
			$namen   = $result['reuse_names'] ?? null;
			$parts[] = is_array( $namen )
				? sprintf(
					/* translators: 1: the invoice number that would be issued twice, 2: the highest existing invoice number */
					__( 'der Nummernkreis würde als Nächstes die Nummer %1$s vergeben, die es bereits gibt (die höchste vorhandene ist %2$s) — das passiert nach dem Zurückspielen einer älteren Datenbanksicherung, und es würde zwei Rechnungen mit derselben Nummer ausstellen', 'saldofest' ),
					$namen['next'],
					$namen['highest']
				)
				: sprintf(
					/* translators: %d: the running number that would be issued twice */
					__( 'der Nummernkreis würde als Nächstes die laufende Nummer %d vergeben, die es bereits gibt — das passiert nach dem Zurückspielen einer älteren Datenbanksicherung, und es würde zwei Rechnungen mit derselben Nummer ausstellen', 'saldofest' ),
					(int) $counts['reuse_at']
				);
		}

		/*
		 * Paket 4 (LGP-6011-024): je Ursache ihr Rat. Hier stand fuer alle fuenf derselbe Satz - „spielen Sie die Sicherung
		 * des Rechnungsverzeichnisses zurueck“ -, auch fuer ein geaendertes Nummernmuster, das gar nichts zurueckzuspielen hat,
		 * und fuer einen Zaehler hinter dem Archiv, dem ein Eintrag im Feld hilft.
		 */
		$rat = array();
		if ( $missing > 0 || $changed > 0 || $counts['orphans'] > 0 ) {
			$rat[] = __( 'Fehlende oder veränderte Belege holen Sie aus der Sicherung Ihres Rechnungsarchivs zurück (die Dateien, nicht die Datenbank) – die gesicherte Datei ist die gültige.', 'saldofest' );
		}
		if ( null !== $counts['reuse_at'] ) {
			$rat[] = __( 'Den Zähler stellen Sie unter E-Rechnung bei „Nächste Rechnungsnummer“ hinter die höchste vorhandene Nummer; bis dahin stellt Saldofest keine Rechnung aus.', 'saldofest' );
		}
		if ( $counts['unreadable'] > 0 && 0 === $missing + $changed + $counts['orphans'] && null === $counts['reuse_at'] ) {
			return sprintf(
				/* translators: %s: what was found */
				__( 'Hinweis zum Rechnungsarchiv: %s. Das ist nach einer Änderung des Nummernmusters normal; Lücken unter den älteren Nummern sieht die Prüfung dann nicht mehr.', 'saldofest' ),
				\Saldofest\Format::enumerate( $parts )
			);
		}
		return sprintf(
			/* translators: 1: what was found, e.g. "2 Rechnungsnummern fehlen im Archiv"; 2: what to do */
			__( 'Das Rechnungsarchiv ist nicht mehr vollständig: %1$s. %2$s Melden Sie sich beim Support, bevor Sie weitere Rechnungen ausstellen.', 'saldofest' ),
			// Befund P-8-003: Hier koennen FUENF Teile stehen. `implode` machte
			// daraus "A und B und C" - der Satz, den ein Haendler liest, wenn sein
			// Rechnungsarchiv Luecken hat.
			\Saldofest\Format::enumerate( $parts ),
			implode( ' ', $rat )
		);
	}
}
