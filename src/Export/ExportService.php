<?php
/**
 * The local export run: month state -> writer -> files -> saldofest_exports
 * (Blaupause 3.5, 4.7, 5.x). Since Paket 2 (Bauplan 3.7) the month itself is
 * computed in resumable steps by `Saldofest\Monatsstand`; this class reads
 * its finished state and publishes it.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

use Saldofest\Checks\Checklist;
use Saldofest\Extf\ExtfException;
use Saldofest\Extf\ExtfWriter;
use Saldofest\Extf\HeaderSettings;
use Saldofest\Log;
use Saldofest\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Orchestrates one export run. Everything is computed before anything is
 * written; files are written atomically; the metadata row is the last step
 * (F-P03/F-P07: no half states).
 */
final class ExportService {

	/**
	 * The room an export needs under whatever ceiling the host allows
	 * (F-P15, Befund A1-06).
	 *
	 * This is the number Blaupause 8.2 writes for the export: "Speicher
	 * <= 64 MB zusaetzlich". Measured on 05.09.2026 with 1.000 orders and 300
	 * images: 32 MB - thirty of them the month's snapshots, two the writing.
	 *
	 * Seit dem Monatsstand (Paket 2, DECISIONS [759]) liegt nie der ganze
	 * Monat im Speicher, und die Zahl haengt nicht mehr an seiner Groesse.
	 * Gemessen am 11.10.2026, Rechnen und Veroeffentlichen in einem Prozess:
	 * 1.000 Bestellungen mit 300 Bildern +10 MB (Median, `measure:plugin`),
	 * 1.000 gemischte +18 MB, 1.024 +26 MB und 10.000 +30 MB unter echten
	 * 256 MB (10k-Pruefstand); das Veroeffentlichen eines fertigen Monats +2 MB.
	 * Bis dahin brauchte der Monat rund 100 KB je Bestellung (LGP-5158-004) -
	 * und die Vorpruefung mit 64 MB liess Monate durch, die danach starben
	 * (LGP-6007-019). Jetzt sagt sie die Wahrheit, gleich wie gross der Monat ist.
	 *
	 * What matters is not how big the ceiling is but how much is left UNDER
	 * it when the run starts. A shop with a big month on a small package and
	 * a shop with a small month on the same package are different cases, and
	 * a fixed floor would get both wrong: it refuses hosts where the export
	 * would finish, and lets through hosts where it dies.
	 *
	 * Starting anyway means a fatal error somewhere in the middle - a blank
	 * screen, no batch, no sentence, and the merchant none the wiser.
	 *
	 * Paket 3 (LGP-5151-016, [818]): Hier standen die 64 MB des Budgets aus 8.2 als BEDARF. Gemessen sind hoechstens
	 * +30 MB (10.000 Bestellungen); verlangt wird die groesste Messung, aufgerundet. Mit 64 MB lehnte ein Hoster mit
	 * festem memory_limit 64M jeden Monat ab - auch einen mit 24 Bestellungen, der wenige MB braucht -, und der Satz
	 * nannte 64 MB als gemessenen Bedarf. Das Budget von 8.2 bleibt die Obergrenze, die `measure:plugin` haelt.
	 */
	public const MEMORY_HEADROOM_BYTES = 32 * 1024 * 1024;

	/**
	 * Der unveraenderliche Kern des Satzes fuer ein gescheitertes
	 * Belegbilder-Paket (F-P14, Befund A1-05) - woran ihn eine gespeicherte
	 * Warnung wiedererkennt (Befund C8-8).
	 *
	 * Er steht hier, weil drei Flaechen dasselbe sagen muessen: der
	 * Erfolgsbildschirm, das Begleitblatt und die abgelegte Zeile. Seit
	 * P-9-021 haengt nur noch der KERN hier; was danach kommt, haengt am
	 * Grund. (Paket 3, LGP-0223-011: Das stand in einem zweiten Docblock
	 * ohne Element direkt darueber.)
	 *
	 * `ExportPage` verglich die abgelegte Warnung mit dem VOLLSTAENDIGEN
	 * Satz. Sobald der letzte Teil von der Ursache abhaengt, findet ein
	 * solcher Vergleich nichts mehr - und der Hinweis verschwaende vom
	 * Bildschirm, obwohl er in der Zeile steht. Wiedererkannt wird deshalb
	 * der Kern.
	 */
	public static function package_failed_core(): string {
		return __( 'Zu diesem Lauf konnte kein Belegbilder-Paket erzeugt werden. Die Buchungszeilen tragen deshalb keine Belegverweise — der Stapel ist vollständig und gültig, es fehlen nur die Bilder.', 'saldofest' );
	}

	/**
	 * Der Satz unter der Kernaussage: was der Haendler jetzt tun kann.
	 *
	 * @param string $reason Der getippte Grund aus dem Paketbau, oder ''.
	 */
	public static function package_failed_hint( string $reason = '' ): string {
		// Befund 6-19: this was a class constant, and a constant cannot be
		// translated - a PHP constant expression may not call __(). It is
		// still exactly one sentence in exactly one place; it is now a
		// place that can hold a translation.
		//
		// Befund C8-8: der Satz endete mit "Erstellen Sie den Export spaeter
		// erneut, wenn Sie das Paket brauchen." Bei einer FEHLENDEN
		// PHP-Erweiterung hilft das nicht - der zweite Lauf scheitert
		// genauso. Das ist dieselbe Bauart wie C9a-7: eine Meldung, die eine
		// Handlung empfiehlt, die nichts aendert, und danach meldet sich der
		// Haendler beim Support.
		//
		// Also nennt der Satz die Ursache, wo sie bekannt ist. Der Rumpf
		// bleibt einer und an einer Stelle; nur der letzte Satz haengt daran,
		// was wirklich hilft.
		$core = self::package_failed_core();
		if ( 'zip_extension_missing' === $reason ) {
			return $core . ' ' . __( 'Grund: Auf Ihrem Server fehlt die PHP-Erweiterung „zip“. Ein erneuter Export ändert daran nichts — fragen Sie Ihren Hoster, ob er sie einschalten kann; danach genügt ein Wiederholungslauf.', 'saldofest' );
		}

		/*
		 * BEFUND P-9-021: FUENF VON SECHS GRUENDEN BEKAMEN DENSELBEN SATZ.
		 *
		 * Der Kommentar oben schreibt fuer C8-8 genau diesen Fehler auf - und
		 * liess fuenf Codes stehen. Bei den drei **Grenzen** aendert derselbe
		 * Lauf auf denselben Daten nichts: Ein Haendler mit 300 gescannten
		 * Rechnungen à 2 MB liest „spaeter erneut", tut es, wartet den vollen
		 * Lauf noch einmal ab und bekommt denselben Satz. Niemand hat ihm
		 * gesagt, dass er das Paket monatsweise **nie** bekommen wird.
		 *
		 * Keiner der drei Grenzsaetze raet deshalb zu einem zweiten Lauf. Bei
		 * `package_file_too_large` stand bis zum 14.10.2026 „Uebertragen Sie die
		 * betroffene Rechnung als kleinere PDF-Datei erneut aus dem Shop" - einen
		 * solchen Weg gibt es nicht: Das Plugin erzeugt jedes PDF selbst, einmal,
		 * und keine Oberflaeche ersetzt es (LGP-0298-015, Paket 2, Schritt 7.3).
		 * Der Satz sagt jetzt, was wirklich geht. Seit demselben Tag faellt auch
		 * ein Buchungsstapel ueber 20 MB unter diesen Grund (LGP-0208-016) -
		 * deshalb „eine Datei", nicht „ein Bild".
		 *
		 * UND DIE SAETZE SIND DIE DES DIENSTES (`saas/lib/datei-gruende.ts`).
		 * Dieselbe Sache zweimal verschieden zu erklaeren waere der naechste
		 * Befund - P-5-003 hat genau das gefunden.
		 */
		if ( 'package_too_large' === $reason ) {
			return $core . ' ' . __( 'Die Rechnungsbilder dieses Laufs ergeben zusammen mehr, als sich als eine Datei ausliefern lässt. Laden Sie den Buchungsstapel einzeln herunter; Ihre Kanzlei kann ihn auch ohne das Belegbilder-Paket importieren.', 'saldofest' );
		}
		if ( 'package_too_many_files' === $reason ) {
			return $core . ' ' . __( 'Dieser Lauf hat mehr Rechnungsbilder, als sich als eine Datei ausliefern lässt. Laden Sie den Buchungsstapel einzeln herunter; Ihre Kanzlei kann ihn auch ohne das Belegbilder-Paket importieren.', 'saldofest' );
		}
		if ( 'package_file_too_large' === $reason ) {
			return $core . ' ' . __( 'Mindestens eine Datei dieses Laufs ist größer als 20 MB; DATEV nimmt im Belegtransfer keine größere Datei an. Ihre Kanzlei importiert den Buchungsstapel auch ohne das Paket; eine betroffene Rechnung lädt sie von Hand hoch.', 'saldofest' );
		}
		if ( 'no_images_available' === $reason ) {
			return $core . ' ' . __( 'Zu den Bestellungen dieses Laufs liegt kein einziges Rechnungsbild vor. Das ist kein Fehler des Laufs: Der Buchungsstapel bleibt vollständig und gültig — er verweist auf die Rechnung, nicht auf das Bild.', 'saldofest' );
		}
		if ( 'package_duplicate_name' === $reason ) {
			return $core . ' ' . __( 'Zwei Rechnungsbilder dieses Laufs tragen denselben Dateinamen; DATEV Belegtransfer nimmt ein solches Paket nicht an. Wenden Sie sich an den Support — ein erneuter Export ändert daran nichts.', 'saldofest' );
		}
		// `package_io` und alles Unbekannte: Hier hilft ein zweiter Lauf
		// wirklich - eine volle Platte, eine belegte Datei, ein Zeitlimit.
		return $core . ' ' . __( 'Erstellen Sie den Export später erneut, wenn Sie das Paket brauchen.', 'saldofest' );
	}

	/** Wie viele zu grosse Dateien der Satz hoechstens beim Namen nennt (Paket 4, LGP-2331-001). */
	private const PAKET_NAMEN = 10;

	/**
	 * Welche Datei das Paket scheitern liess (Paket 3, LGP-0331-016).
	 *
	 * Die Vorabpruefung kennt Name und Groesse seit P-9-020, und P-8-035 liess sie bis ins Ereignisprotokoll reisen - nur
	 * zeigt die Ereignisliste den Kontext nicht, und die Diagnosedatei nimmt keine Warnung. Der Haendler las „eine
	 * betroffene Rechnung“ und konnte nirgends sehen, welche. Der geteilte Satz bleibt, wie er ist (`datei-gruende.ts`);
	 * dieser Satz haengt sich an, wo eine Datei bekannt ist - auf der Erfolgsflaeche und im Ereignistext.
	 *
	 * @param string               $reason Der Grund aus dem Paketbau.
	 * @param array<string, mixed> $detail Was der Paketbau dazu weiss (`name`, `bytes`, `dateien`).
	 */
	public static function package_failed_detail( string $reason, array $detail ): string {
		$name = (string) ( $detail['name'] ?? '' );
		if ( '' === $name ) {
			return '';
		}
		// Durchsicht Paket 3: dezimal wie die Grenze, auf ein Zehntel aufgerundet - über der Grenze nie „20,0 MB“.
		$mb = static fn( int $bytes ): string => number_format( ceil( $bytes / 100000 ) / 10, 1, ',', '.' ) . ' MB';
		// Paket 4 (LGP-2331-001): ALLE zu grossen Dateien - mit nur der ersten verkleinerte der Haendler sie, liess den
		// Export erneut laufen und las den Satz wieder, mit der naechsten. Die Vorabpruefung kennt sie alle (`dateien`).
		$dateien = array_values( array_filter( (array) ( $detail['dateien'] ?? array() ), 'is_array' ) );
		if ( 'package_file_too_large' === $reason && count( $dateien ) > 1 ) {
			$namen = array();
			foreach ( array_slice( $dateien, 0, self::PAKET_NAMEN ) as $datei ) {
				$namen[] = '„' . (string) ( $datei['name'] ?? '' ) . '“ (' . $mb( (int) ( $datei['bytes'] ?? 0 ) ) . ')';
			}
			$rest = count( $dateien ) - count( $namen );
			return ' ' . sprintf(
				/* translators: 1: number of files (always more than one), 2: list of file names with sizes */
				__( 'Betroffen sind %1$s Dateien: %2$s.', 'saldofest' ),
				\Saldofest\Format::count( count( $dateien ) ),
				implode( ', ', $namen ) . ( $rest > 0 ? ' ' . sprintf(
					/* translators: %s: number of further files */
					__( 'und %s weitere', 'saldofest' ),
					\Saldofest\Format::count( $rest )
				) : '' )
			);
		}
		if ( 'package_file_too_large' === $reason && isset( $detail['bytes'] ) ) {
			return ' ' . sprintf(
				/* translators: 1: file name inside the package, 2: its size, e.g. "25,3 MB" */
				__( 'Betroffen ist die Datei „%1$s“ mit %2$s.', 'saldofest' ),
				$name,
				$mb( (int) $detail['bytes'] )
			);
		}
		return ' ' . sprintf(
			/* translators: %s: file name inside the package */
			__( 'Betroffen ist die Datei „%s“.', 'saldofest' ),
			$name
		);
	}

	/**
	 * Above this many orders the export tab does not compute the checklist
	 * by itself any more (Befund I-4). The number is not a capacity limit -
	 * it is the point where the wait stops being invisible, and where the
	 * merchant should be the one who decides to wait.
	 */
	public const PREVIEW_LIMIT = 2000;

	/**
	 * Hat dieser Monat überhaupt etwas zu buchen? (Befund M-1)
	 *
	 * HIER STAND `array() === $orders`, an drei Stellen verschieden
	 * geschrieben: im Lauf als Abbruch mit `no_orders`, in der Vorschau als
	 * `$bookable > 0` vor der Zeilenerzeugung, auf dem Bildschirm als
	 * `0 === $order_count`. Alle drei fragten dasselbe Falsche — nämlich, ob
	 * der Monat **neu angelegte** Bestellungen hat.
	 *
	 * Ein Monat kann ohne eine einzige neue Bestellung Buchungen enthalten:
	 * Betriebsferien im August, und im Juli wurde etwas bestellt, das jetzt
	 * zurückgeht. Ein Saisonshop. Ein Shop, der den Verkauf einstellt und die
	 * letzten Rückläufer abwickelt. Das Geld ist beim Kunden, und die
	 * Gegenbuchung gehört in den Monat, in dem es geflossen ist.
	 *
	 * Der Händler las stattdessen „Im gewählten Monat gibt es keine
	 * abgeschlossenen Bestellungen. Wählen Sie einen anderen Monat." — und
	 * die Erstattungen standen auf diesem Bildschirm nirgends, weil die
	 * Vorschautabelle im Zustand „leer" gar nicht gerendert wird. Der
	 * erstattete Umsatz blieb damit in der Buchführung stehen, und die
	 * Umsatzsteuer-Voranmeldung meldete Umsatz, den es nicht mehr gibt.
	 *
	 * Die Maschine konnte den Fall immer: Phase R des Monatsstands lädt die
	 * Eltern aus früheren Monaten (bis Paket 2 `context_orders_for_refunds()`),
	 * `LinePipeline` bucht die Gegenbuchung
	 * dagegen, und die Kontrollrechnung F-S09 geht auf — bei null
	 * Bestellungen ist `Σ Bestellungen − Σ Erstattungen` genau die negative
	 * Erstattungssumme, und genau das ergeben die Zeilen.
	 *
	 * Rein und an einer Stelle, aus demselben Grund wie `blocked()`
	 * (Befund A22b-02): Drei Fassungen einer Frage sind die Bauart, aus der
	 * dieser Befund entstanden ist.
	 *
	 * @param int $order_count  Buchbare Bestellungen des Monats.
	 * @param int $refund_count Erstattungen des Monats (Zeilen, nicht Vorgänge - beides antwortet hier gleich).
	 */
	public static function nothing_to_book( int $order_count, int $refund_count ): bool {
		return $order_count < 1 && $refund_count < 1;
	}

	/**
	 * Wie viele Bestellungen wirklich eine Buchungszeile erzeugen (Paket 3, LGP-5156-002, [818]).
	 *
	 * Ein kostenloses Warenmuster, ein Gewinnspielpreis mit 100-%-Gutschein: eine Bestellung, keine Buchung. Der
	 * Monatsstand zaehlte Bestellungen - ein Monat nur aus solchen galt als nicht leer, der Knopf stand offen, und der
	 * Export brach am Schreiber ab („eine Zeile verletzt eine Formatregel … Diagnosedatei“). Dieselbe Frage wie die
	 * Pruefliste (`LinePipeline::books_any_line()`, Befund A1-02).
	 *
	 * @param iterable $orders Bestellungen in Euro.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function buchbare_bestellungen( iterable $orders ): int {
		$anzahl = 0;
		foreach ( $orders as $order ) {
			if ( \Saldofest\Extf\LinePipeline::books_any_line( $order ) ) {
				++$anzahl;
			}
		}
		return $anzahl;
	}

	/**
	 * Ein Monat ohne Buchung, dessen Blatt trotzdem etwas sagen muss: Bestellungen oder Erstattungen in fremder Waehrung,
	 * die nicht gebucht werden (Schritt 6.1, DECISIONS [773]) - oder seit Paket 3 ([812]) solche mit einem Datenfehler.
	 *
	 * Der R6-Satz sagt zu: „der Monat laesst sich bewusst ohne sie abschliessen, dann stehen sie mit ihrer Nummer auf dem
	 * Begleitblatt“. Bestand ein Monat nur aus solchen Bestellungen, war er nach der Freigabe leer, und der Knopf sagte
	 * „nichts zu buchen“ - die Kanzlei bekam das Blatt nie, das die Freigabe versprach. Ein solcher Monat bekommt einen
	 * Stapel ohne Buchungszeile und das Blatt mit der Liste.
	 *
	 * @param array<string, mixed> $e Teil E des Monatsstands.
	 */
	public static function leer_mit_liste( array $e ): bool {
		return true === ( $e['leer'] ?? false ) && self::nicht_gebucht( $e ) > 0;
	}

	/**
	 * Ob ein Monat ohne Buchung trotzdem einen Lauf bekommt (Paket 3, [821]; LGP-1007-016, LGP-5151-011): wenn sein
	 * Blatt eine Liste schuldet (`leer_mit_liste()`) - oder wenn er schon exportiert war und sich seither geleert hat.
	 *
	 * Der zweite Fall: Die einzige Bestellung eines exportierten Monats wird storniert oder geloescht. Bei der Kanzlei
	 * liegt ein Stapel mit ihrem Umsatz, G11 sagt „ein neuer Lauf ersetzt sie“ - und der Knopf war gesperrt („nichts zu
	 * buchen“), der Lauf brach mit `no_orders` ab. Die Berichtigung gehoert im haeufigsten Fall in denselben Monat (keine
	 * Lieferung, keine Zahlung: die Steuer ist nie entstanden). Jetzt entsteht ein Lauf ohne Buchungszeile, dessen Blatt
	 * sagt, welchen Lauf er ersetzt. Ohne Aenderung seit dem Export entsteht keiner - und ergaebe er dieselbe Datei wie
	 * der letzte, auch nicht (`month_unchanged`).
	 *
	 * @param array<string, mixed> $e                    Teil E des Monatsstands.
	 * @param bool                 $seit_export_geaendert `ExportsRepo::drift_since_export()` sagt `changed` - dieselbe
	 *                                                   Frage wie G11.
	 */
	public static function leer_veroeffentlichen( array $e, bool $seit_export_geaendert ): bool {
		if ( true !== ( $e['leer'] ?? false ) ) {
			return false;
		}
		return self::leer_mit_liste( $e ) || $seit_export_geaendert;
	}

	/**
	 * Wie viele Vorgaenge der Monat nicht bucht und auf dem Blatt nennt - Bestellungen und Erstattungen in fremder
	 * Waehrung, und seit Paket 3 ([812]) die mit einem Datenfehler im Shop. Besteht ein Monat nur aus ihnen, bekommt er
	 * nach der Freigabe trotzdem Stapel und Blatt.
	 *
	 * @param array<string, mixed> $e Teil E des Monatsstands.
	 */
	public static function nicht_gebucht( array $e ): int {
		return count( (array) ( $e['ausgenommen'] ?? array() ) )
			+ count( (array) ( $e['fremde_erstattungen'] ?? array() ) )
			+ count( (array) ( $e['datenfehler_bestellungen'] ?? array() ) )
			+ count( (array) ( $e['datenfehler_erstattungen'] ?? array() ) );
	}

	/**
	 * Is there still room under the ceiling for what an export needs?
	 *
	 * Pure on purpose (Befund A1-06): the run needs WordPress, the DECISION
	 * does not - and a decision no test can reach is a decision that can be
	 * quietly disabled. No ceiling at all means no refusal: wp-cli runs
	 * without a limit, and so does the measurement that proves the budget.
	 *
	 * @param int|null $ceiling Effective ceiling in bytes, null for none.
	 * @param int      $in_use  Bytes already allocated to this request.
	 */
	public static function refuses_for_memory( ?int $ceiling, int $in_use ): bool {
		return null !== $ceiling && ( $ceiling - $in_use ) < self::MEMORY_HEADROOM_BYTES;
	}

	/**
	 * PHP's effective memory ceiling in bytes, or null when there is none.
	 *
	 * `memory_limit` is a shorthand notation: "128M", "1G", "-1" for
	 * unlimited, or a plain byte count. wp-cli runs without a limit, which is
	 * why the measurement of 8.2 says nothing on its own about a shared host
	 * (Befund A1-06) - and why null here means "no ceiling", not "zero".
	 */
	public static function memory_ceiling_bytes(): ?int {
		$raw = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $raw || '-1' === $raw ) {
			return null;
		}
		$unit  = strtolower( substr( $raw, -1 ) );
		$value = (int) $raw;
		if ( 'g' === $unit ) {
			return $value * 1024 * 1024 * 1024;
		}
		if ( 'm' === $unit ) {
			return $value * 1024 * 1024;
		}
		if ( 'k' === $unit ) {
			return $value * 1024;
		}
		return $value;
	}

	/**
	 * Stream one serialization of the batch into a staged file.
	 *
	 * Befund A1-06. Used twice: once for the batch with its Beleglink GUIDs,
	 * and once more without them when the package could not be built - and
	 * exactly one of the two is ever published.
	 *
	 * Befund P-8-010: Hier stand `BookingLine[]` ohne Backslash. Die Klasse
	 * liegt in `Saldofest\Extf\`, diese Datei in `Saldofest\Export\`, und ein
	 * `use` gibt es nicht - der Typ zeigte also auf eine Klasse, die es nicht
	 * gibt. Ein unbekannter Typ prueft nichts: Was in der Methode mit den
	 * Buchungszeilen geschieht, die den Stapel auf die Platte schreibt, sah
	 * kein Werkzeug und keine Entwicklungsumgebung nach. Drei andere
	 * Docbloecke DERSELBEN Datei schreiben den Backslash.
	 *
	 * @param string         $dir      Export directory.
	 * @param string         $stored   Stored file name (with random suffix).
	 * @param ExtfWriter     $writer   Writer instance.
	 * @param HeaderSettings $header   Validated header settings.
	 * @param iterable       $lines    Booking lines in final order - an array or a sequence (Paket 2).
	 * @param string[]       $warnings Collects encoding warnings.
	 * @param bool           $leer     Der Monat bucht nichts, schuldet aber sein Blatt - ein Stapel aus Kopf und Spaltenzeile.
	 * @return array{temp: string, target: string}
	 *
	 * @phpstan-param iterable<int|string, \Saldofest\Extf\BookingLine> $lines
	 */
	private static function stage_batch( string $dir, string $stored, ExtfWriter $writer, HeaderSettings $header, iterable $lines, array &$warnings, bool $leer = false ): array {
		return Storage::stage_stream(
			$dir,
			$stored,
			static function ( $handle ) use ( $writer, $header, $lines, &$warnings, $leer ): void {
				$writer->write_batch_to( $handle, $header, $lines, $warnings, $leer );
			}
		);
	}

	/**
	 * Zahl und Summen der Zeilen eines Stapels - und, wenn der Lauf es verlangt, die Probe gegen das, was er gerechnet
	 * hat (Paket 2, Bauplan 3.7: Ein Monatsstand liest seine Zeilen aus der Zeilentabelle; fehlte unterwegs eine, waere
	 * der Stapel still kuerzer).
	 *
	 * @param iterable      $lines   Die Zeilen.
	 * @param callable|null $pruefen fn( int $zeilen, int $summe, int $summe_alle ): void.
	 * @return array{0: int, 1: int, 2: int} Zeilen, Summe (Soll minus Haben), Summe aller Betraege.
	 *
	 * @phpstan-param iterable<int|string, \Saldofest\Extf\BookingLine> $lines
	 */
	private static function line_sums( iterable $lines, ?callable $pruefen ): array {
		$anzahl          = 0;
		$sum_cents       = 0;
		$sum_total_cents = 0;
		foreach ( $lines as $line ) {
			++$anzahl;
			$sum_cents       += ( 'S' === $line->debit_credit ? 1 : -1 ) * $line->amount_cents;
			$sum_total_cents += $line->amount_cents;
		}
		if ( null !== $pruefen ) {
			$pruefen( $anzahl, $sum_cents, $sum_total_cents );
		}
		return array( $anzahl, $sum_cents, $sum_total_cents );
	}

	/**
	 * Was das Begleitblatt aus einem Lauf liest - in EINER Hand (Paket 2, DECISIONS [752]).
	 *
	 * Bis zum 11.10.2026 stand dieses Feld mitten in `run_locked()`. Ein Monatsstand, der den
	 * Monat in Seiten rechnet, braucht dieselben Zahlen aus denselben Teilen - und zwei
	 * Abschriften desselben Feldes laufen auseinander, wie R-091 es fuer Vorschau und Blatt
	 * gezeigt hat. Gerechnet wird hier nur, was vorher schon im Lauf stand.
	 *
	 * @param array<string, mixed>                                            $lauf     Was nur der Lauf weiss: period, run_number, sha256, batch_file_name, package_file_name, package_bytes, file_replaced, sum_cents, sum_total_cents, placeholders, image_count, warnings, has_package, source, previous - und, seit Paket 3 ([811]), steuer_je_satz aus dem Monatsstand.
	 * @param array<string, mixed>                                            $settings Settings JSON.
	 * @param iterable                                                        $orders   Die gebuchten Bestellungen (nach der Freigabe) - ein Feld oder eine zaehlbare Folge, die sich mehrfach lesen laesst (Monatsstand, Paket 2).
	 * @param array<string, mixed>                                            $refunds  Was `OrderSnapshots::refunds()` liefert (nach der Freigabe); jede Liste darin darf eine Folge sein.
	 * @param iterable                                                        $lines    Die Zeilen des Stapels.
	 * @param array<int, array<string, mixed>>                                $findings Die Pruefliste.
	 * @param array<int, string>                                              $excluded Die Nummern der Bestellungen in fremder Waehrung.
	 * @param array<int, array{raw: string, cleaned: string, source: string}> $cleaned  Bereinigte Belegnummern.
	 * @param array<int, string>                                              $excluded_refunds Je Erstattung einer Bestellung in fremder Waehrung die Nummer ihrer Bestellung (Schritt 6.1).
	 * @param array<int, array<string, mixed>>                                $waived_details Jeder Vorgang in fremder Waehrung mit Waehrung, Betrag und Datum (`Draht::fremde()`, Schritt 7.7).
	 * @param array<int, array<string, mixed>>                                $datenfehler Jeder Vorgang mit Datenfehler im Shop mit Regel, Betrag und Datum (`Draht::datenfehler()`, Paket 3, [812]).
	 * @return array<string, mixed>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 * @phpstan-param iterable<int, \Saldofest\Extf\BookingLine> $lines
	 */
	public static function companion_input( array $lauf, array $settings, iterable $orders, array $refunds, iterable $lines, array $findings, array $excluded, array $cleaned, array $excluded_refunds = array(), array $waived_details = array(), array $datenfehler = array() ): array {
		return array(
			'period'                   => $lauf['period'],
			'run_number'               => $lauf['run_number'],
			'created_at'               => new \DateTimeImmutable( 'now', new \DateTimeZone( OrderSnapshots::BUCHUNGSZEITZONE ) ),
			'sha256'                   => $lauf['sha256'],
			// Befund G9-20: Die Kanzlei hat drei Dateien im Umschlag und
			// hatte ein Blatt, das keine davon beim Namen nannte - die
			// 64 Zeichen Pruefsumme standen ohne Gegenstand da. Beide
			// Namen sind hier die AUSGELIEFERTEN (ohne Streuzusatz);
			// genau die sieht der Mensch, der den Umschlag oeffnet.
			'batch_file_name'          => $lauf['batch_file_name'],
			'package_file_name'        => $lauf['package_file_name'],
			// Befund G9-21: die Groesse, die DATEVs Richtgroesse von
			// 100 MB ueberschreiten kann. `filesize()` auf der
			// Wartestandsdatei - der Endname wird erst weiter unten
			// vergeben (Befund B-4).
			'package_bytes'            => $lauf['package_bytes'],
			// Befund G9-22: die Zeichen, die der SCHREIBER ersetzen
			// musste. Ohne sie kann das Blatt nicht sagen, ob ein
			// Fragezeichen in der CSV oder auf dem Blatt entstanden ist.
			'file_replaced'            => $lauf['file_replaced'],
			'settings'                 => $settings,
			// LGP-0206-020 (Paket 2, Schritt 6.7): the accounts this batch books on - the sheet lists only those.
			'used_accounts'            => self::used_accounts( $lines ),
			// LGP-0221-007 ([818]): die Zahlungsdienste, deren Bestellungen dieser Stapel bucht - ohne ihre Gebuehren.
			'psp_anbieter'             => self::psp_anbieter( $orders ),
			// Paket 5 (LGP-7050-018): Zahlarten, die ein Anbieter abrechnet, den Saldofest nicht anbindet (Kustom, Mollie …).
			'fremde_abrechner'         => self::fremde_abrechner( $orders ),
			// Paket 5 (LGP-0317-004): was Stripe und PayPal als Gebuehr in die Bestellungen schrieben - nur Auskunft.
			'gebuehren_laut_shop'      => self::gebuehren_laut_shop( $orders ),
			'line_count'               => \Saldofest\Folgen::anzahl( $lines ),
			'order_count'              => \Saldofest\Folgen::anzahl( $orders ),
			// Befund A1-15: one number per sheet. `refunds` holds one
			// entry per refund AND rate; the repeat sentence two blocks
			// above always counted distinct ids, this row did not.
			'refund_count'             => OrderSnapshots::count_refunds( $refunds['refunds'] ),
			'refund_unbooked_count'    => OrderSnapshots::count_refunds(
				\Saldofest\Folgen::liste( $refunds['unassignable'] ),
				\Saldofest\Folgen::liste( $refunds['unbooked_parent'] ),
				\Saldofest\Folgen::liste( $refunds['orphaned'] )
			),
			'sum_cents'                => $lauf['sum_cents'],
			// [577] (O-1-006): Summe aller Umsaetze = Summe Soll = Summe Haben.
			'sum_total_cents'          => $lauf['sum_total_cents'],
			'per_rate'                 => self::per_rate_sums( $orders ),
			// Paket 3 ([797] 2, [811], LGP-5156-001): je Satz Brutto, Steuer laut DATEV und laut Bestellungen - gerechnet im
			// Monatsstand (`SteuerJeSatz`), nicht hier; das Blatt druckt ab 1,00 € Unterschied eine Zeile.
			'steuer_je_satz'           => (array) ( $lauf['steuer_je_satz'] ?? array() ),
			// Paket 3 (LGP-0206-009, LGP-0223-009, LGP-0428-008, [824]): je Erloeskonto Umsatz, Erstattungen, Netto und
			// Steuer - gerechnet im Monatsstand (`ErloeseJeKonto`) aus den Zeilen der Datei.
			'erloese_je_konto'         => (array) ( $lauf['erloese_je_konto'] ?? array() ),
			// Paket 3 ([821], LGP-0227-027): die Herkunft der Freigaben, die in diesem Lauf wirken.
			'freigaben'                => (array) ( $lauf['freigaben'] ?? array() ),
			'refund_sum'               => self::refund_sum( $refunds['refunds'] ),
			'placeholders'             => $lauf['placeholders'],
			// Befund C2-15: die Belegzahlen, die 5.8 im Belegabschnitt
			// verlangt und die bisher nur der Dienst druckte.
			'lines_with_image'         => self::lines_with_image( $lines ),
			'lines_without_image'      => \Saldofest\Folgen::anzahl( $lines ) - self::lines_with_image( $lines ),
			'image_count'              => $lauf['image_count'],
			// Befund C2-07/C2-18: die gelben Befunde und die beiden Sätze,
			// die 5.5/5.8 fordern.
			'findings'                 => $findings,
			// Befund A22b-02: die Bestellungen, die eine bewusste Freigabe
			// aus dem Lauf genommen hat - mit ihrer Nummer, genau wie der
			// R6-Satz es zusagt.
			'waived_orders'            => $excluded,
			// Schritt 6.1 ([773]): Erstattungen von Bestellungen in fremder Waehrung - sie buchen nie, und das Blatt nennt sie.
			'waived_refunds'           => $excluded_refunds,
			// Paket 2, Schritt 7.7 (LGP-5151-005): dieselben Vorgaenge mit Waehrung, Betrag und Datum - die Kanzlei bucht sie
			// einzeln und braucht dafuer mehr als eine Nummer.
			'waived_details'           => $waived_details,
			// Paket 3 ([812], LGP-5151-009): was der Monat wegen eines Datenfehlers im Shop nicht bucht - jede Bestellung und
			// Erstattung mit Betrag, Datum und Grund, damit die Kanzlei sie einzeln bucht.
			'datenfehler'              => $datenfehler,
			'igl_lines'                => self::lines_on_account( $lines, $settings['zero_rate_eu_b2b_account'] ?? null ),
			// [577] (O-1-009): eine OSS-Zeile ist eine Zeile mit BU-Schluessel
			// 240 - nicht jede Zeile auf dem Konto, das zufaellig auch das
			// OSS-Konto ist.
			'oss_lines'                => self::lines_with_bu_key( $lines, ExtfWriter::OSS_BU_KEY ),
			'oss_account'              => (int) ( $settings['oss_revenue_account'] ?? 0 ),
			// LGP-0295-001: die elektronischen Dienstleistungen im OSS (Schluessel 250) und die sonstigen Leistungen an
			// EU-Unternehmen - beide mit eigenem Satz, denn der Satz zu 240 sagt nichts ueber 250, und die
			// Zusammenfassende Meldung braucht auch die Leistungen.
			'oss_service_lines'        => self::lines_with_bu_key( $lines, ExtfWriter::OSS_SERVICE_BU_KEY ),
			'oss_service_account'      => (int) ( $settings['oss_service_account'] ?? 0 ),
			'eu_service_lines'         => self::lines_on_account( $lines, $settings['zero_rate_eu_service_account'] ?? null ),
			'eu_service_account'       => (int) ( $settings['zero_rate_eu_service_account'] ?? 0 ),
			// Paket 3 ([801]): die Zeilen auf dem Gutscheinkonto - Verkauf, Einloesung, Erstattung eines Gutscheins.
			'voucher_lines'            => self::lines_on_account( $lines, $settings['voucher_account'] ?? null ),
			'voucher_account'          => (int) ( $settings['voucher_account'] ?? 0 ),
			// Befund R-092/R-033: Drei Lagen, die der Dienst seit D-2-015,
			// D-2-017 und D-2-020 auf sein Blatt schreibt und das Plugin
			// nicht - obwohl `LinePipeline` dieselben Buchungen macht. Das
			// Blatt braucht dafuer nur je eine Zahl; die Saetze stehen im
			// geteilten Vertrag.
			'zero_rate_domestic_lines' => self::lines_on_account( $lines, $settings['zero_rate_domestic_account'] ?? null ),
			'gb_zero_orders'           => self::orders_zero_rated_to( $orders, 'GB' ),
			'no_gateway_orders'        => self::orders_without_gateway( $orders ),
			// Paket 3 ([805]): auslaendische Umsatzsteuer ins Drittland (LGP-0301-002) und Bestellungen ohne Land
			// (LGP-0222-017) - je eine Zahl, die Saetze stehen im geteilten Vertrag.
			'foreign_tax_lines'        => self::lines_on_account( $lines, $settings['foreign_tax_account'] ?? null ),
			'foreign_tax_account'      => (int) ( $settings['foreign_tax_account'] ?? 0 ),
			'orders_without_country'   => self::orders_without_country( $orders ),
			// Paket 3 (LGP-0435-004, [829]): Bestellungen ohne Waehrungsangabe, in der Waehrung des Shops gebucht.
			'orders_without_currency'  => self::orders_without_currency( $orders ),
			// LGP-0286-006: OSS-Erstattungen - die Kanzlei ordnet sie dem Zeitraum der Lieferung zu.
			'oss_refund_lines'         => self::oss_refund_lines( $lines ),
			'cleaned_refs'             => $cleaned,
			'warnings'                 => $lauf['warnings'],
			// Paket 3 ([821], LGP-0224-020): der Grund eines gescheiterten Pakets - das Blatt sagt ihn der Kanzlei, nicht den
			// Satz an den Haendler („Ihr Hoster …“, „Wenden Sie sich an den Support“).
			'package_lost'             => $lauf['package_lost'] ?? null,
			// Paket 3 ([821], LGP-0223-012): Rechnungsbilder, die veraendert oder verschwunden sind und nicht im Paket liegen.
			'bild_fehler'              => (array) ( $lauf['bild_fehler'] ?? array() ),
			// Paket 3 ([821], LGP-5156-006): Erstattungen ohne ausgewiesene Steuer auf eine besteuerte Position.
			'ohne_steuer_erstattet'    => self::erstattungen_ohne_steuer( $refunds['refunds'] ),
			'tax_deltas'               => self::tax_deltas( $orders, \Saldofest\Folgen::liste( $refunds['deltas'] ) ),
			'orphaned'                 => \Saldofest\Folgen::feld( $refunds['orphaned'] ),
			// Befund A1-18: the orders that book under their order number
			// because their invoice was cancelled.
			'cancelled_invoices'       => self::cancelled_invoice_orders( $orders ),
			'has_package'              => $lauf['has_package'],
			'source'                   => $lauf['source'],
			// Paket 2, Schritt 6.8 (LGP-5102-001): Dieselben drei Zahlen sind noch nicht dieselbe Datei.
			'lauf_digest'              => $lauf['lauf_digest'] ?? null,
			// ... und ein Lauf der App zwischen dem letzten lokalen und diesem ist der, den dieser ersetzt ([773] F12).
			'dienst_vorher'            => self::dienst_vorher( $lauf ),
			'previous_run'             => null === $lauf['previous'] || null === ( $lauf['previous']['source_order_count'] ?? null ) ? null : array(
				'run_number'  => (int) $lauf['previous']['run_number'],
				'lauf_digest' => $lauf['previous']['lauf_digest'] ?? null,
				// Befund C3-6: zwei Uhren auf einem Blatt. Der aktuelle Lauf
				// stand in Berliner Zeit, der ersetzte in der Zeitzone des
				// Shops - bei einem Shop auf America/New_York lagen zwischen
				// den beiden Zeitangaben sechs Stunden ohne ein Wort dazu.
				// Das Begleitblatt ist ein Dokument für die Kanzlei, und 4.9
				// nennt dafür genau eine Zeitzone. Seit Paket 3 ([821],
				// LGP-0220-006) rechnen auch die Bildschirme des Händlers in
				// ihr (`Format::datetime_de()`).
				'created_at'  => self::berlin_label( (string) $lauf['previous']['created_at'] ),
				'source'      => array(
					'order_count'     => (int) $lauf['previous']['source_order_count'],
					'refund_count'    => (int) $lauf['previous']['source_refund_count'],
					'sum_total_cents' => (int) $lauf['previous']['source_sum_cents'],
				),
			),
		);
	}

	/**
	 * Compute the preview for a period: checklist findings plus summary
	 * numbers (Blaupause 3.5 zones 1+2) - from the month state (Paket 2,
	 * Bauplan 3.7, DECISIONS [755]).
	 *
	 * Der Monat wird nicht bei jedem Ansehen neu gerechnet: Es gilt der
	 * fertige Lauf, solange sein Abdruck stimmt (`Monatsstand::lauf()`).
	 * Fehlt einer, rechnet diese Anfrage so weit, wie ihr Schrittbudget
	 * reicht - fuer tausend Bestellungen gemessen gut drei Sekunden, so lange
	 * wie die Vorschau vor dem Monatsstand. Reicht es nicht, sagt die Vorschau,
	 * wie weit der Monat ist (`rechnet`), und die naechste Anfrage rechnet
	 * weiter; der Speicher waechst dabei nicht mit dem Monat (LGP-5158-004). Auf der Kommandozeile rechnet sie zu Ende.
	 *
	 * Befund A1-08 gilt weiter: Eine Bestellung, deren Betrag sich nicht lesen
	 * laesst, haelt den Monat mit einem Satz und einem Link an (F-P16), statt
	 * den Reiter mit einem schweren Fehler zu beenden - und F-S09, G11 und die
	 * Freigaben stehen dort, wo die Vorschau sie immer hatte
	 * (`preview_from_state()`).
	 *
	 * @param string $period YYYY-MM.
	 * @return array<string, mixed>
	 */
	public static function preview( string $period ): array {
		// Im Budget nur, wo ein Browser wartet: Auf der Kommandozeile (WP-CLI) gibt es weder eine Zeitgrenze noch einen
		// Wartenden, und die Vorschau rechnet zu Ende wie vor dem Monatsstand.
		$im_budget = 'cli' !== PHP_SAPI;
		try {
			$stand = \Saldofest\Monatsstand\Monatsstand::fertig( $period, $im_budget );
		} catch ( \RuntimeException $unruhig ) {
			Log::warn( 'monatsstand_unruhig', $unruhig->getMessage(), array( 'period' => $period ) );
			return self::restless_preview( $period );
		}
		if ( null === $stand ) {
			// Bauplan 3.8: Rechnet der Monat laenger, als eine Anfrage darf, rechnet er auch weiter, wenn der Haendler die
			// Seite verlaesst - ein Ereignis uebernimmt in einer Minute, solange die Seite nicht schneller ist.
			\Saldofest\Monatsstand\Antrieb::einplanen( $period );
			return self::computing_preview( $period );
		}
		\Saldofest\Monatsstand\Monatsstand::aufraeumen( $period, $stand['lauf_id'] );
		if ( 'X' === (string) $stand['lauf']['phase'] ) {
			$fehler = \Saldofest\Monatsstand\Lauf::fehler( $stand['lauf_id'] );
			if ( null === $fehler ) {
				return self::restless_preview( $period );
			}
			// Wie vor dem Monatsstand: Eine unlesbare Bestellung haelt den Monat an, mit Satz und Link.
			Log::error( 'preview_failed', $fehler->getMessage(), array( 'period' => $period ) );
			return self::blocked_preview( $period, $fehler );
		}
		return self::preview_from_state(
			$period,
			$stand['e'],
			ExportsRepo::drift_since_export( $period, (array) $stand['e']['source'] ),
			new \Saldofest\Monatsstand\TeilFolge( $stand['lauf_id'], 'R', 'unassignable' )
		);
	}

	/**
	 * Eine Vorschau, solange der Monat noch gerechnet wird (Paket 2, Bauplan 3.7): nichts gezaehlt, nichts gesperrt -
	 * und `rechnet` sagt, wie weit der Lauf ist. Der Reiter zeigt dann die Zone „rechnen“ mit „Weiter berechnen“.
	 *
	 * @param string $period YYYY-MM.
	 * @return array<string, mixed>
	 */
	private static function computing_preview( string $period ): array {
		return array(
			'period'         => $period,
			'findings'       => array(),
			'blocked'        => false,
			'order_count'    => 0,
			'refund_count'   => 0,
			'line_count'     => 0,
			'sum_gross'      => 0,
			'refund_sum'     => 0,
			'per_rate'       => array(),
			'unassignable'   => array(),
			'nicht_gebucht'  => 0,
			'datenfehler'    => array(),
			'steuer_je_satz' => array(),
			'leer'           => false,
			'rechnet'        => \Saldofest\Monatsstand\Monatsstand::fortschritt( $period ),
		);
	}

	/**
	 * Die Vorschau aus dem Ergebnis eines fertigen Laufs (Teil E) - der Teil von `preview()` nach dem Rechnen.
	 *
	 * Drei Dinge fragt sie beim Lesen, nicht beim Rechnen: die Drift seit dem letzten Export (G11 haengt an der
	 * Exporttabelle und steht als erster gelber Befund, `Checklist::mit_drift()`), die Freigaben (`blocked()`), und die
	 * Zeilenstoerung wird F-S09 - am Ende der Liste und mit demselben Satz und demselben Protokolleintrag wie vor dem
	 * Monatsstand.
	 *
	 * @param string                    $period       YYYY-MM.
	 * @param array<string, mixed>      $e            Teil E des Laufs.
	 * @param array<string, mixed>|null $drift        `ExportsRepo::drift_since_export()` mit dem Abdruck aus E.
	 * @param iterable                  $unassignable Nicht zuordenbare Erstattungen des Monats.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param array{run_number: int, changed: bool, before: array<string, int>}|null $drift
	 * @phpstan-param iterable<int, array<string, mixed>> $unassignable
	 */
	public static function preview_from_state( string $period, array $e, ?array $drift, iterable $unassignable ): array {
		$findings   = Checklist::mit_drift( (array) $e['findings'], $drift, (int) $e['source']['order_count'] );
		$line_count = 0;
		if ( ! self::blocked( $period, $findings ) && true !== $e['leer'] ) {
			if ( null === $e['stoerung'] ) {
				$line_count = (int) $e['zeilen'];
			} else {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- die gespeicherte Stoerung als genau die Ausnahme, die die Zeilenbildung (LinePipeline) wirft; sie wird nicht geworfen, nur in den Satz uebersetzt (PipelineMessages::for_error) und protokolliert.
				$fehler = new \Saldofest\Extf\PipelineException( (string) $e['stoerung']['message'], (string) $e['stoerung']['code'], (array) $e['stoerung']['context'] );
				Log::error( 'preview_failed', $fehler->getMessage(), array( 'period' => $period ) );
				$findings[] = array(
					'code'     => 'F-S09',
					'severity' => 'red',
					'text'     => \Saldofest\Checks\PipelineMessages::for_error( $fehler ),
					'fix_url'  => null,
				);
			}
		}
		return array(
			'period'         => $period,
			'findings'       => $findings,
			'blocked'        => self::blocked( $period, $findings ),
			'order_count'    => (int) $e['bestellungen'],
			'refund_count'   => (int) $e['erstattungen'],
			'line_count'     => $line_count,
			'sum_gross'      => (int) $e['summe_brutto'],
			'refund_sum'     => (int) $e['erstattungssumme'],
			'per_rate'       => (array) $e['je_satz'],
			'unassignable'   => \Saldofest\Folgen::feld( $unassignable ),
			'nicht_gebucht'  => self::nicht_gebucht( $e ),
			// Paket 3 ([812]): welche Bestellungen und Erstattungen die Freigabe der Datenfehler ohne Buchung laesst.
			'datenfehler'    => array_merge(
				(array) ( $e['datenfehler_bestellungen'] ?? array() ),
				(array) ( $e['datenfehler_erstattungen'] ?? array() )
			),
			// Die Umsatzsteuer je Satz, wie DATEV sie aus den Zeilen rechnet, neben der der Bestellungen - die Vorschau zeigt
			// den Unterschied, bevor der Haendler exportiert, wie das Begleitblatt danach.
			'steuer_je_satz' => (array) ( $e['steuer_je_satz'] ?? array() ),
			// LGP-5156-002 ([818]): die Antwort des Monatsstands - Bestellungen ueber 0,00 € zaehlen dort nicht.
			'leer'           => (bool) $e['leer'],
		);
	}

	/**
	 * Eine Vorschau fuer einen Monat, der sich schneller aenderte, als er gerechnet wurde (Paket 2, Bauplan 3.7).
	 *
	 * Das gibt es nur seit dem Monatsstand: Ein Lauf beginnt neu, wenn sich der Monat waehrend des Rechnens aendert, und
	 * gibt nach drei Neustarts auf. Gesperrt, mit einem Satz statt eines Fehlers; der naechste Blick rechnet neu.
	 *
	 * @param string $period YYYY-MM.
	 * @return array<string, mixed>
	 */
	private static function restless_preview( string $period ): array {
		return array(
			'period'         => $period,
			'findings'       => array(
				array(
					'code'     => 'F-P18',
					'severity' => 'red',
					'text'     => __( 'Dieser Monat hat sich während der Berechnung mehrmals geändert – zum Beispiel, weil gerade viele Bestellungen eintreffen oder ein anderes Plugin sie überarbeitet. Laden Sie die Seite in ein paar Minuten neu; dann rechnet Saldofest den Monat noch einmal.', 'saldofest' ),
					'fix_url'  => null,
				),
			),
			'blocked'        => true,
			'order_count'    => 0,
			'refund_count'   => 0,
			'line_count'     => 0,
			'sum_gross'      => 0,
			'refund_sum'     => 0,
			'per_rate'       => array(),
			'unassignable'   => array(),
			'nicht_gebucht'  => 0,
			'datenfehler'    => array(),
			'steuer_je_satz' => array(),
			'leer'           => false,
		);
	}

	/**
	 * A preview that consists of one blocking finding, because the month
	 * could not even be read (Befund A1-08).
	 *
	 * The screen shows what it can: the finding, the block, and zeros for
	 * everything that was never computed. A zero here is honest - nothing
	 * was counted - and it is what the tab renders anyway when a month is
	 * empty.
	 *
	 * @param string        $period YYYY-MM.
	 * @param ExtfException $error  What the adapter refused.
	 * @return array<string, mixed>
	 */
	private static function blocked_preview( string $period, ExtfException $error ): array {
		$woo_order_id = (int) ( $error->sf_context['woo_order_id'] ?? 0 );
		return array(
			'period'         => $period,
			'findings'       => array(
				array(
					'code'     => 'F-P16',
					'severity' => 'red',
					'text'     => \Saldofest\Checks\PipelineMessages::for_error( $error ),
					'fix_url'  => 0 !== $woo_order_id ? \Saldofest\Admin\OrderLinks::edit_url( $woo_order_id ) : null,
				),
			),
			'blocked'        => true,
			'order_count'    => 0,
			'refund_count'   => 0,
			'line_count'     => 0,
			'sum_gross'      => 0,
			'refund_sum'     => 0,
			'per_rate'       => array(),
			'unassignable'   => array(),
			'nicht_gebucht'  => 0,
			'datenfehler'    => array(),
			'steuer_je_satz' => array(),
			'leer'           => false,
		);
	}

	/**
	 * Execute the export for a period. Returns the row id with file name,
	 * line count, sums, warnings and the seconds spent on the image package
	 * (Paket 3, LGP-0223-011: hier stand „Returns the row id“ - zurueck kommt
	 * seit Langem das Feld unten).
	 *
	 * Seit Paket 2 (Bauplan 3.7, DECISIONS [757]) aus dem Monatsstand: der fertige Lauf des Monats - frisch geprueft und,
	 * wenn er fehlt, im Budget dieser Anfrage gerechnet (Bauplan 3.8; auf der Kommandozeile zu Ende) -, veroeffentlicht
	 * von `publish()`.
	 *
	 * Paket 3 (LGP-0421-011, [829]): Hat der Monat schon einen Lauf, traegt der neue dessen Berater- und Mandantennummer
	 * (`Kopfvergleich`) - mit `$kopf_heute` die von heute.
	 *
	 * @param string $period     YYYY-MM.
	 * @param bool   $kopf_heute Ob der Haendler die Nummern von heute statt der des letzten Laufs gewaehlt hat.
	 * @return array{id: int, file_name: string, line_count: int, sum_cents: int, warnings: array<int, string>, package_seconds: float}
	 *
	 * Befund P-8-019: `@throws` nannte nur die `\RuntimeException`. Ein
	 * statischer Pruefer liest genau diese Zeile und hielt deshalb den
	 * `catch ( ExtfException )` in `Admin\ExportActions::run()` fuer tot -
	 * obwohl er der Zweig ist, der jede einzelne Zeilenregel des
	 * EXTF-Aufbaus in einen deutschen Satz uebersetzt (Befund A1-12). Die
	 * Heilung ist der fehlende Eintrag, niemals der `catch`: Wer dem
	 * fehlenden Eintrag geglaubt und den Zweig geloescht haette, haette dem
	 * Export seine Fehlerbehandlung genommen, und die Analyse waere dazu
	 * gruen gewesen. Geworfen wird sie, wenn der Lauf an einer unlesbaren
	 * Bestellung scheiterte, aus seiner gespeicherten Zeilenstoerung und aus
	 * dem Schreiber.
	 *
	 * @throws \RuntimeException With a user-mappable code when blocked
	 *                           (memory_limit_too_low, export_running,
	 *                           checklist_blocked, no_orders, month_unchanged,
	 *                           month_state_unsteady, month_state_changed,
	 *                           month_state_computing - der Monat rechnet noch;
	 *                           from the storage uploads_dir_error,
	 *                           uploads_not_writable, package_io; from the
	 *                           row export_not_recorded - LGP-0223-011: bis
	 *                           Paket 3 fehlten fuenf davon).
	 * @throws \Saldofest\Extf\ExtfException A typed rejection from the EXTF
	 *                           pipeline, carrying the order it belongs to.
	 */
	public static function run( string $period, bool $kopf_heute = false ): array {
		// Befund A1-06: before anything is produced, not somewhere in the
		// middle. The caller has already asked WordPress to raise the ceiling
		// (ExportActions); if the host refused and left it under the floor,
		// this run would die with a fatal error and leave the merchant with a
		// blank page. It says so instead (F-P15).
		$ceiling = self::memory_ceiling_bytes();
		$in_use  = memory_get_usage( true );
		if ( self::refuses_for_memory( $ceiling, $in_use ) ) {
			Log::warn(
				'F-P15',
				'Export refused: not enough room left under the PHP memory limit.',
				array(
					'period'   => $period,
					'ceiling'  => $ceiling,
					'in_use'   => $in_use,
					'headroom' => self::MEMORY_HEADROOM_BYTES,
				)
			);
			throw new \RuntimeException( 'memory_limit_too_low' );
		}

		// Befund A1-04: one run of a period at a time. Without this the run
		// number was drawn at the start and written at the end, and two
		// parallel runs both became "Lauf N".
		if ( ! ExportsRepo::lock( $period ) ) {
			Log::warn( 'F-P13', 'A second export of this period was refused while one was running.', array( 'period' => $period ) );
			throw new \RuntimeException( 'export_running' );
		}
		try {
			return self::run_locked( $period, $kopf_heute );
		} finally {
			ExportsRepo::unlock( $period );
		}
	}

	/**
	 * Der Teil von `run()` unter der Sperre: der fertige Monatsstand (Teil E) entscheidet, was vor dem Veroeffentlichen
	 * gefragt wird - Sperre der Pruefliste, leerer Monat, die Freigabe fremder Waehrungen -, und `publish()` schreibt.
	 *
	 * @param string $period     YYYY-MM.
	 * @param bool   $kopf_heute Die Nummern von heute statt der des letzten Laufs (`run()`).
	 * @return array{id: int, file_name: string, line_count: int, sum_cents: int, warnings: array<int, string>, package_seconds: float}
	 *
	 * @throws \RuntimeException Siehe `run()`.
	 * @throws \Saldofest\Extf\ExtfException Die Ausnahme, an der der Lauf scheiterte, oder seine Zeilenstoerung.
	 */
	private static function run_locked( string $period, bool $kopf_heute = false ): array {
		// Bauplan 3.8 (3a): Der Knopf rechnet im Budget einer Anfrage wie die Vorschau. Hat sich der Monat seit der
		// Pruefliste geaendert, rechnete er ihn sonst in dieser einen Anfrage zu Ende - gemessen 30 s fuer 10 000
		// Bestellungen, fuer einen Shop mit hunderttausend zu lang fuer jeden Proxy davor. Reicht das Budget nicht, rechnet
		// der Monat im Hintergrund weiter, und der Reiter zeigt den Fortschritt (`month_state_computing`, kein Fehler).
		// Auf der Kommandozeile rechnet er zu Ende.
		$im_budget = 'cli' !== PHP_SAPI;
		$stand     = \Saldofest\Monatsstand\Monatsstand::fertig( $period, $im_budget );
		if ( null === $stand ) {
			\Saldofest\Monatsstand\Antrieb::einplanen( $period );
			throw new \RuntimeException( 'month_state_computing' );
		}
		$lauf_id = $stand['lauf_id'];
		$e       = $stand['e'];
		if ( 'X' === (string) $stand['lauf']['phase'] ) {
			// Wie vor dem Monatsstand, als der Export an einer unlesbaren Bestellung mit genau dieser Ausnahme abbrach.
			$fehler = \Saldofest\Monatsstand\Lauf::fehler( $lauf_id );
			if ( null === $fehler ) {
				throw new \RuntimeException( 'month_state_unsteady' );
			}
			throw $fehler;
		}
		$findings = (array) $e['findings'];
		if ( self::blocked( $period, $findings ) ) {
			throw new \RuntimeException( 'checklist_blocked' );
		}
		// Paket 3 ([821], LGP-1007-016, LGP-5151-011): Ein exportierter Monat, der sich geleert hat, bekommt seinen
		// ersetzenden Lauf - gefragt wird dieselbe Drift, die G11 in der Pruefliste nennt.
		$drift = ExportsRepo::drift_since_export( $period, (array) $e['source'] );
		$leer  = self::leer_veroeffentlichen( $e, null !== $drift && true === $drift['changed'] );
		if ( true === $e['leer'] && ! $leer ) {
			throw new \RuntimeException( 'no_orders' );
		}
		// Gebucht wird nur Euro (Schritt 6.1, [773]) und keine Bestellung mit Datenfehler ([812]): die Bestellungen und
		// Erstattungen, mit denen der Monatsstand Zahlen und Zeilen rechnete - dieselbe Frage wie dort.
		$orders  = new \Saldofest\Monatsstand\TeilFolge( $lauf_id, 'O', 'snapshots', static fn( array $o ): bool => \Saldofest\Checks\Datenfehler::bucht( $o ) );
		$refunds = \Saldofest\Monatsstand\Zusammenfuehrung::erstattungen( $lauf_id );
		try {
			return self::publish_aus_stand( $period, $lauf_id, $e, $orders, $refunds, $findings, $leer, $kopf_heute );
		} catch ( \Saldofest\Extf\InvalidBookingLine $abgewiesen ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- dieselbe typisierte Ausnahme mit ihrer Herkunft; ExportActions uebersetzt sie ueber PipelineMessages in escapten deutschen Text (Befund 6-6, A1-12).
			throw self::mit_herkunft( $abgewiesen, static fn( int $stelle ): ?array => \Saldofest\Monatsstand\Lauf::herkunft_an( $lauf_id, $stelle ) );
		}
	}

	/**
	 * Eine abgewiesene Zeile mit ihrer Herkunft (Paket 3, LGP-0221-008).
	 *
	 * Der Schreiber nennt Feld und Stelle, keine Bestellung - er kennt keine (Blaupause 5.7). Bis zum 17.10.2026 bekam
	 * der Support deshalb „Zeile 2“ auf dem Bildschirm und keine Bestellnummer, und er musste den Monat nachbauen. Die
	 * Herkunft steht an der Zeile in der Zeilentabelle; hier kommt sie in Kontext und Meldung - die Meldung geht ins
	 * Ereignisprotokoll und damit in die Diagnosedatei, der Kontext in den Satz an den Haendler.
	 *
	 * @param \Saldofest\Extf\InvalidBookingLine $abgewiesen  Was der Schreiber warf.
	 * @param callable                           $herkunft_an fn( int $stelle ): ?array - die Herkunft der Zeile an
	 *                                                        einer null-basierten Stelle (`Lauf::herkunft_an()`).
	 */
	public static function mit_herkunft( \Saldofest\Extf\InvalidBookingLine $abgewiesen, callable $herkunft_an ): \Saldofest\Extf\InvalidBookingLine {
		$zeile    = (int) ( $abgewiesen->sf_context['line'] ?? 0 );
		$herkunft = $zeile >= 1 ? $herkunft_an( $zeile - 1 ) : null;
		if ( null === $herkunft ) {
			return $abgewiesen;
		}
		$nummer = (string) ( $herkunft['nummer'] ?? '' );
		$art    = (string) ( $herkunft['art'] ?? '' );
		$wer    = 'erstattung' === $art ? 'refund ' . (int) ( $herkunft['kennung'] ?? 0 ) . ' of order ' . $nummer : 'order ' . $nummer;
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- dieselbe Ausnahme mit der Bestellnummer: fuer das Ereignisprotokoll, der Satz an den Haendler entsteht escapt in PipelineMessages (Befund 6-6, A1-12).
		return new \Saldofest\Extf\InvalidBookingLine(
			$abgewiesen->getMessage() . " ({$wer})",
			$abgewiesen->sf_code,
			$abgewiesen->sf_context + array(
				'bestellung' => $nummer,
				'herkunft'   => $art,
			)
		);
	}

	/**
	 * Der Monatsstand an `publish()` - der Rest von `run_locked()`, damit eine abgewiesene Zeile ihre Herkunft bekommt.
	 *
	 * @param string                           $period   YYYY-MM.
	 * @param string                           $lauf_id  Der Lauf.
	 * @param array<string, mixed>             $e        Teil E.
	 * @param iterable                         $orders   Die gebuchten Bestellungen.
	 * @param array<string, mixed>             $refunds  Die Erstattungslisten.
	 * @param array<int, array<string, mixed>> $findings Die Pruefliste.
	 * @param bool                             $leer     Ein Stapel ohne Buchung ist gewollt (`leer_veroeffentlichen()`, [821]).
	 * @param bool                             $kopf_heute Die Nummern von heute statt der des letzten Laufs (`run()`).
	 * @return array{id: int, file_name: string, line_count: int, sum_cents: int, warnings: array<int, string>, package_seconds: float}
	 *
	 * @throws \RuntimeException Siehe `run()`.
	 * @throws \Saldofest\Extf\ExtfException Die Zeilenstoerung oder eine Zeile, die der Schreiber abweist.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	private static function publish_aus_stand( string $period, string $lauf_id, array $e, iterable $orders, array $refunds, array $findings, bool $leer, bool $kopf_heute = false ): array {
		return self::publish(
			$period,
			// Paket 3 (LGP-0421-011, [829]): ein neuer Lauf eines Monats, der schon einen hat, mit dessen Berater- und
			// Mandantennummer - Kopf, Dateiname, Blatt und Abdruck lesen dieselben Einstellungen. Ein unveraenderter Monat
			// ergibt so denselben Abdruck und keinen neuen Lauf (`month_unchanged`).
			Kopfvergleich::einstellungen_fuer_lauf( Settings::all(), Kopfvergleich::des_laufs( ExportsRepo::newest_for_period( $period ) ), $kopf_heute ),
			$orders,
			$refunds,
			$findings,
			(array) $e['ausgenommen'],
			(array) ( $e['fremde_erstattungen'] ?? array() ),
			static function ( array $guids ) use ( $e, $lauf_id ): array {
				if ( null !== $e['stoerung'] ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- die gespeicherte frueheste Stoerung, als genau die Ausnahme, die die Zeilenbildung vor dem Monatsstand an dieser Stelle warf; ExportActions uebersetzt ihren Code in escapten deutschen Text, die Meldung erreicht nur das Ereignisprotokoll (Befund 6-6, A1-12).
					throw new \Saldofest\Extf\PipelineException( (string) $e['stoerung']['message'], (string) $e['stoerung']['code'], (array) $e['stoerung']['context'] );
				}
				return array( new \Saldofest\Monatsstand\Bildzeilen( new \Saldofest\Monatsstand\ZeilenFolge( $lauf_id ), $guids ), (array) $e['refs'] );
			},
			(array) $e['source'],
			static function ( int $zeilen, int $summe, int $summe_alle ) use ( $e ): void {
				// Gegenlesung 3.7, Punkt 9: Fehlte unterwegs eine Zeile, waere der Stapel still kuerzer - er wird nie gezeigt.
				// Ein leerer Monat hat keine Zeilen gerechnet (Schritt 6.1) - dann ist null die Zahl, gegen die geprueft wird.
				if ( (int) ( $e['zeilen'] ?? 0 ) !== $zeilen || (int) ( $e['summe'] ?? 0 ) !== $summe || (int) ( $e['summe_alle'] ?? 0 ) !== $summe_alle ) {
					throw new \RuntimeException( 'month_state_changed' );
				}
			},
			$leer,
			iterator_to_array( \Saldofest\Monatsstand\Draht::fremde( $lauf_id, $period ), false ),
			// Paket 3 ([797] 2, [811]): je Satz die Steuer laut DATEV und laut Bestellungen - aus dem Stand, wie der Dienst sie liest.
			(array) ( $e['steuer_je_satz'] ?? array() ),
			iterator_to_array( \Saldofest\Monatsstand\Draht::datenfehler( $lauf_id, $period ), false ),
			// Paket 3 (LGP-0298-004): die Bilder, auf die eine Zeile zeigt - wie `belegbilder.ts` im Dienst.
			\Saldofest\Monatsstand\Lauf::bild_bestellungen( $lauf_id ),
			// Paket 3 ([824]): je Erloeskonto Umsatz, Erstattungen und Steuer - aus dem Stand, wie der Dienst sie liest.
			(array) ( $e['erloese_je_konto'] ?? array() )
		);
	}

	/**
	 * Der Abdruck eines Laufs (Paket 2, Schritt 6.8; [773] F2): Kopfwerte und Buchungszeilen ohne Erstellzeit,
	 * Laufnummer und GUIDs - ob eine Zeile ein Belegbild traegt, zaehlt mit. Gleicher Abdruck, gleiche Datei.
	 *
	 * Dieselbe Idee wie `lauf_digest` im Dienst (`saas/lib/close/run.ts`); die beiden Abdruecke werden nie miteinander
	 * verglichen, jede Seite nur mit ihren eigenen Laeufen.
	 *
	 * @param array<string, mixed> $settings Einstellungen des Laufs.
	 * @param string               $period   JJJJ-MM.
	 * @param iterable             $lines    Die Buchungszeilen.
	 *
	 * @phpstan-param iterable<int, \Saldofest\Extf\BookingLine> $lines
	 */
	public static function lauf_abdruck( array $settings, string $period, iterable $lines ): string {
		$hash = hash_init( 'sha256' );
		hash_update(
			$hash,
			(string) wp_json_encode(
				array(
					'consultant_number' => $settings['consultant_number'] ?? null,
					'client_number'     => $settings['client_number'] ?? null,
					'skr'               => $settings['skr'] ?? null,
					'fiscal_year_start' => $settings['fiscal_year_start'] ?? '01-01',
					'account_length'    => $settings['account_length'] ?? null,
					'lock_flag'         => $settings['lock_flag'] ?? null,
					'period'            => $period,
				)
			) . "\n"
		);
		foreach ( $lines as $line ) {
			hash_update(
				$hash,
				(string) wp_json_encode(
					array(
						$line->amount_cents,
						$line->debit_credit,
						$line->account,
						$line->contra_account,
						$line->bu_key,
						$line->document_day,
						$line->document_month,
						$line->belegfeld1,
						$line->text,
						$line->eu_country,
						null === $line->eu_rate ? null : number_format( $line->eu_rate, 2, '.', '' ),
						null !== $line->beleglink_guid,
					)
				) . "\n"
			);
		}
		return hash_final( $hash );
	}

	/**
	 * Was nach den bewussten Freigaben dieses Monats noch sperrt
	 * (Befund A22b-02).
	 *
	 * Eine Stelle, drei Leser: die Vorschau (ob sie Zeilen rechnet), der
	 * Knopf (ob er offen ist) und der Lauf selbst. Drei Fassungen derselben
	 * Frage waren genau die Bauart, aus der dieser Befund entstanden ist.
	 *
	 * @param string                                                                                                    $period   YYYY-MM.
	 * @param array<int, array{code: string, severity: string, text: string, fix_url: string|null, fix_label?: string}> $findings Findings.
	 */
	private static function blocked( string $period, array $findings ): bool {
		return array() !== ExportWaivers::still_blocking( $findings, ExportWaivers::of( $period ) );
	}

	/**
	 * Einen gerechneten Monat veroeffentlichen - die zweite Haelfte jedes Laufs (Paket 2, Bauplan 3.7).
	 *
	 * Bis zum 11.10.2026 stand das in `run_locked()`, zwischen dem Rechnen und dem Schreiben. Seit dem Umschalten
	 * (Bauplan 3.7) rechnet der Monatsstand; hier wird nur veroeffentlicht: Laufnummer, Kopf, Belegbilder (die GUIDs
	 * entstehen hier, je Lauf neu), die Grenzen des Pakets, der Stapel als Strom in die Wartedatei, das Paket aus genau
	 * dieser Datei, der Rueckfall ohne GUIDs, das Begleitblatt, die Zeile in `saldofest_exports` und die Endnamen.
	 *
	 * @param string                           $period     YYYY-MM.
	 * @param array<string, mixed>             $settings   Settings JSON.
	 * @param iterable                         $orders     Die gebuchten Bestellungen nach der Freigabe - ein Feld oder eine
	 *                                                     Folge, die sich mehrfach lesen laesst.
	 * @param array<string, mixed>             $refunds    Die fuenf Erstattungslisten, wie `OrderSnapshots::refunds()` sie
	 *                                                     liefert (nach der Freigabe); jede darf eine Folge sein.
	 * @param array<int, array<string, mixed>> $findings   Die Pruefliste.
	 * @param array<int, string>               $excluded   Die Nummern der Bestellungen in fremder Waehrung.
	 * @param array<int, string>               $excluded_refunds Je Erstattung einer Bestellung in fremder Waehrung die
	 *                                                     Nummer ihrer Bestellung (Schritt 6.1).
	 * @param callable                         $zeilen     fn( array<int, string> $guids ): array{0: iterable, 1: array} -
	 *                                                     die Zeilen mit diesen Belegbildern und die bereinigten
	 *                                                     Belegnummern; wirft die Zeilenstoerung.
	 * @param array<string, int>               $source_now Der Abdruck, aus dem der Stapel entsteht (G11).
	 * @param callable|null                    $pruefen    fn( int $zeilen, int $summe, int $summe_alle ): void - prueft
	 *                                                     die geschriebenen Zeilen gegen das, was der Lauf gerechnet hat.
	 * @param bool                             $leer       Der Monat bucht nichts, sein Blatt nennt aber Fremdwaehrung oder
	 *                                                     Datenfehler - ein Stapel aus Kopf und Spaltenzeile ist gewollt
	 *                                                     (Schritt 6.1, [812]).
	 * @param array<int, array<string, mixed>> $waived_details Jeder Vorgang in fremder Waehrung mit Waehrung, Betrag und
	 *                                                     Datum (`Draht::fremde()`, Schritt 7.7).
	 * @param array<int, array<string, mixed>> $steuer_je_satz Je Satz Brutto, Steuer laut DATEV und laut Bestellungen
	 *                                                     (`SteuerJeSatz::rechnen()`, Teil E; Paket 3, [811]).
	 * @param array<int, array<string, mixed>> $datenfehler Jeder Vorgang mit Datenfehler im Shop mit Regel, Betrag und
	 *                                                     Datum (`Draht::datenfehler()`, Paket 3, [812]).
	 * @param array<int, bool>|null            $bild_bestellungen Die Bestellungen, auf deren Bild eine Buchungszeile zeigt
	 *                                                     (`Lauf::bild_bestellungen()`, LGP-0298-004); null fragt nicht.
	 * @param array<int, array<string, mixed>> $erloese_je_konto Je Erloeskonto Umsatz, Erstattungen und Steuer
	 *                                                     (`ErloeseJeKonto`, Teil E; Paket 3, [824]).
	 * @return array{id: int, file_name: string, line_count: int, sum_cents: int, warnings: array<int, string>, package_seconds: float}
	 *
	 * @throws \RuntimeException `package_io`, wenn das Paket nicht unter seinen Endnamen kommt; was das Einfuegen der Zeile
	 *                           oder `$pruefen` wirft - nach dem Zurueckrollen und Wegraeumen der Dateien.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	private static function publish( string $period, array $settings, iterable $orders, array $refunds, array $findings, array $excluded, array $excluded_refunds, callable $zeilen, array $source_now, ?callable $pruefen, bool $leer = false, array $waived_details = array(), array $steuer_je_satz = array(), array $datenfehler = array(), ?array $bild_bestellungen = null, array $erloese_je_konto = array() ): array {
		[ $year, $month ] = array_map( 'intval', explode( '-', $period ) );
		$run_number       = ExportsRepo::next_run_number( $period );
		// Befund A1-03: the run this one replaces, read BEFORE the new row
		// exists - 4.7 wants the sheet to name the difference, not the number.
		$previous = ExportsRepo::newest_for_period( $period );
		$header   = new HeaderSettings(
			$settings['consultant_number'],
			$settings['client_number'],
			'skr04' === $settings['skr'] ? '04' : '03',
			(int) $settings['account_length'],
			(int) $settings['lock_flag'],
			$year,
			$month,
			$run_number,
			new \DateTimeImmutable( 'now' ),
			(string) ( $settings['fiscal_year_start'] ?? '01-01' ),
			// Paket 3 (LGP-0423-002, [829]): Feld 31 nennt die Fassung, die den Stapel schrieb - dieselbe, die
			// `saldofest_exports.plugin_version` seit [827] haelt. Der Abdruck des Laufs (`lauf_abdruck()`) kennt sie nicht:
			// Eine neue Fassung allein macht aus einem exportierten Monat keinen geaenderten.
			HeaderSettings::fassungsangabe( 'Plugin', (string) ExportsRepo::fassung() ),
			// Feld 17 nennt den Shop - zwei Shops beim selben Mandanten schrieben sonst gleich benannte Stapel.
			Dateinamen::shop()
		);

		// Belegbilder package preparation (Blaupause 5.12): orders with an
		// issued invoice get their package GUID BEFORE the lines are built,
		// so the Beleglink field and document.xml stay triple-consistent.
		$images = array();
		$guids  = array();
		// LGP-0334-006: Bilder auch, wenn die Rechnungsstellung heute aus ist - die Rechnungen sind ausgestellt.
		// Paket 3 ([821], LGP-0223-012): Rechnungsbilder, die nicht ins Paket gehen, weil sie seit der Ausstellung veraendert
		// wurden oder im Archiv fehlen - mit Nummer, fuer den Erfolgsbildschirm und das Blatt.
		$bild_fehler = array();
		if ( \Saldofest\Invoice\InvoiceSettings::active() || \Saldofest\Invoice\InvoicesRepo::gibt_es_welche() ) {
			foreach ( $orders as $order ) {
				$number = (string) ( $order['invoice_number'] ?? '' );
				if ( '' === $number ) {
					continue;
				}
				// LGP-0298-004 (Blaupause 5.12 „Eine Menge, nicht zwei“): ein Bild nur fuer eine Bestellung, auf die
				// eine Buchungszeile zeigt. Eine 0-€-Bestellung mit Rechnung bucht keine Zeile - ihr Bild stand trotzdem
				// in document.xml und im Bildzaehler des Blatts, und der Dienst packte es fuer denselben Monat nicht.
				if ( null !== $bild_bestellungen && ! isset( $bild_bestellungen[ (int) $order['woo_order_id'] ] ) ) {
					continue;
				}
				$bild     = self::invoice_image( (int) $order['woo_order_id'] );
				$pdf_path = $bild['path'];
				if ( 'changed' === $bild['zustand'] || 'missing' === $bild['zustand'] ) {
					$bild_fehler[] = array(
						'nummer'  => $number,
						'zustand' => $bild['zustand'],
					);
				}
				if ( null === $pdf_path ) {
					continue; // No readable image: row keeps an empty Beleglink field.
				}
				$guid                                  = \Saldofest\Belegbilder\PackageBuilder::new_guid();
				$guids[ (int) $order['woo_order_id'] ] = $guid;
				// Befund I-4: the path, not the bytes - every invoice PDF of
				// the month used to sit in memory before the ZIP was written.
				$images[] = array(
					'guid'           => $guid,
					'invoice_number' => $number,
					'path'           => $pdf_path,
					// Paket 2, Schritt 7.3 (LGP-0423-009): die Notiz am Beleg in Belege online.
					'keywords'       => \Saldofest\Belegbilder\PackageBuilder::beleg_notiz( $period, $run_number, (string) $number ),
				);
			}

			// Paket 4 (LGP-0423-005): die Stornorechnungen, unter denen Erstattungen dieses Laufs buchen - negative
			// Schluessel sind Belegzeilen (`Bildzeilen::platzhalter_beleg()`).
			foreach ( array_keys( (array) $bild_bestellungen ) as $schluessel ) {
				if ( (int) $schluessel >= 0 ) {
					continue;
				}
				$beleg = \Saldofest\Invoice\InvoicesRepo::find( - (int) $schluessel );
				if ( null === $beleg || \Saldofest\Invoice\InvoicesRepo::TYPE_CANCELLATION !== (string) $beleg['type'] ) {
					continue;
				}
				$bild = self::beleg_bild( $beleg );
				if ( 'changed' === $bild['zustand'] || 'missing' === $bild['zustand'] ) {
					$bild_fehler[] = array(
						'nummer'  => (string) $beleg['number'],
						'zustand' => $bild['zustand'],
					);
				}
				if ( null === $bild['path'] ) {
					continue;
				}
				$guid                       = \Saldofest\Belegbilder\PackageBuilder::new_guid();
				$guids[ (int) $schluessel ] = $guid;
				$images[]                   = array(
					'guid'           => $guid,
					'invoice_number' => (string) $beleg['number'],
					'path'           => $bild['path'],
					'keywords'       => \Saldofest\Belegbilder\PackageBuilder::beleg_notiz( $period, $run_number, (string) $beleg['number'] ),
				);
			}

			// Befund A22a-14: Die Namen werden EINMAL ueber den ganzen Stapel
			// vergeben - ein Zusammenfall zeigt sich nur an der Menge.
			$namen = \Saldofest\Belegbilder\PackageBuilder::image_filenames(
				array_map( static fn( array $bild ): string => (string) $bild['invoice_number'], $images )
			);
			foreach ( $images as $i => $bild ) {
				$images[ $i ]['filename'] = $namen[ $i ];
			}
		}

		/*
		 * BEFUND B-18: DIE DREI GRENZEN VOR DEM STAPEL, NICHT NACH IHM.
		 *
		 * Doppelnamen, Dateizahl und Bytes fielen bisher erst in `build_zip()`
		 * - also NACHDEM der komplette Buchungsstapel gebaut, geschrieben und
		 * mit GUIDs versehen war -, und danach wurde der Stapel ein zweites
		 * Mal geschrieben. Bei einem Monat ueber der Grenze jedes Mal: Der
		 * Haendler wartet den vollen Lauf ab (Budget 8.2: bis zu zehn Sekunden
		 * plus zwanzig fuer das Paket), bekommt dann die Meldung, und der Lauf
		 * faengt innerlich von vorn an.
		 *
		 * Faellt die Vorabpruefung, entsteht der Stapel von vornherein ohne
		 * GUIDs - kein zweites Schreiben, keine verworfene erste Fassung, und
		 * die Meldung steht sofort.
		 */

		/*
		 * BEFUND P-8-035 (Restliste R-112): Die Vorabpruefung kannte den
		 * Namen und gab nur den Code zurueck.
		 *
		 * Der Satz zu `package_file_too_large` sagt „Uebertragen Sie die
		 * betroffene Rechnung" - und ein Haendler mit dreihundert
		 * Rechnungen wusste nicht, welche das ist. Die Angabe lag an der
		 * Wurfstelle seit P-9-020 vor (`name`, `bytes`, `grenze`) und wurde
		 * in `plugin/src` nirgends gelesen. Sie reist jetzt bis ins
		 * Ereignisprotokoll und damit in die Diagnosedatei; der sichtbare
		 * Satz bleibt unveraendert, weil ihn der Dienst mitfuehrt
		 * (`saas/lib/datei-gruende.ts`) und eine einseitige Aenderung zwei
		 * verschiedene Erklaerungen derselben Sache ergaebe.
		 */
		$package_breach = \Saldofest\Belegbilder\PackageBuilder::limits_breach( $images );
		$package_lost   = null === $package_breach ? null : (string) $package_breach['code'];
		$package_detail = null === $package_breach ? array() : (array) $package_breach['detail'];
		if ( null !== $package_lost ) {
			$guids  = array();
			$images = array();
		}
		// Ob die Zeilen mit GUIDs entstanden sind - davon haengt ab, ob ein
		// spaeteres Scheitern des Paketbaus den Stapel neu schreiben muss.
		$with_guids = array() !== $images;

		// Befund A3-1/A1-17: the sanitised references come from the pipeline,
		// which is the only place that knows which reference it actually
		// wrote. This used to be re-derived here from $orders alone - while
		// the pipeline is also handed the previous month's parents, so a
		// refund line could carry a sanitised number that never reached the
		// sheet. Two producers of one fact, and the narrower one was the one
		// the merchant got to read.
		[ $lines, $cleaned ] = $zeilen( $guids );
		// Paket 2, Schritt 6.8 ([773] F2; LGP-0300-002): Ergaebe dieser Lauf dieselbe Datei wie der letzte lokale, entsteht
		// keiner. Bis dahin oeffnete ein unveraenderter Monat den Knopf, und jeder Klick legte einen neuen Lauf an, der
		// den vorigen „ersetzte“ - waehrend der Dienst denselben Fall ablehnte. Jetzt entscheidet auf beiden Seiten der
		// Inhalt.
		$lauf_digest = self::lauf_abdruck( $settings, $period, $lines );
		if ( null !== $previous && ( $previous['lauf_digest'] ?? null ) === $lauf_digest ) {
			throw new \RuntimeException( 'month_unchanged' );
		}
		$writer   = new ExtfWriter();
		$warnings = array();
		// Paket 3 ([821], LGP-0224-020): was der Lauf dem HAENDLER sagt - das gescheiterte Paket, die Rechnungsbilder, die
		// nicht hineingingen. Es steht in der Laufzeile und auf dem Erfolgsbildschirm; das Blatt an die Kanzlei sagt es in
		// ihrer Stimme (`package_lost`, `bild_fehler`). `$warnings` traegt nur, was der Schreiber ersetzen musste.
		$haendler  = array();
		$dir       = Storage::dir( 'exports' );
		$file_name = Dateinamen::stapel( $year, $month, $run_number, $settings );
		$stored    = Dateinamen::abgelegt( $file_name, Storage::random_suffix() );

		// F-P07: "eine Temp-Datei ... die beim naechsten Aufruf geloescht wird" (Befund A1-16). This call sweeps -
		// but only what is older than six hours (`Storage::STALE_TEMP_SECONDS`), so a parallel run keeps its file
		// (Paket 3, LGP-0223-011: hier stand „This is that next call“, als loesche er alles).
		Storage::sweep_temp( $dir );

		// Befund A1-06: the batch is STREAMED into a staged file instead of
		// being built as one string, encoded character by character and then
		// held a third time for the ZIP. Blaupause 8.2 asks for exactly this
		// ("Streaming-Write, keine Voll-Materialisierung im RAM; Speicher
		// <= 64 MB zusaetzlich"); the measured peak was 182 MB, on hosts that
		// commonly cap PHP at 128M.
		$staged = self::stage_batch( $dir, $stored, $writer, $header, $lines, $warnings, $leer );

		[ $line_count, $sum_cents, $sum_total_cents ] = self::line_sums( $lines, $pruefen );

		// Befund A1-05: the ZIP is built BEFORE the CSV is published. The
		// other way round, a failed package left a delivered batch whose
		// every invoice row carried `BEDI "{GUID}"` pointing at an image that
		// was never packaged - against 5.12, which says a row without an
		// image carries an EMPTY Beleglink field - and the merchant was told
		// nothing at all. The package is built from the very FILE that will
		// be published, so what the ZIP contains and what the Kanzlei
		// receives cannot differ.
		// `$package_lost` kann seit Befund B-18 schon gesetzt sein - dann hat
		// die Vorabpruefung die Grenze gefunden, und `$images` ist leer.
		$package_path   = null;
		$package_wartet = '';

		/*
		 * Befund C9b-7: Wie lange der Paketbau gedauert hat - getrennt vom
		 * uebrigen Lauf.
		 *
		 * Blaupause 8.2 nennt ZWEI Zusagen: der lokale Export unter zehn
		 * Sekunden, das Belegbilder-Paket unter zwanzig. Die Messung fuhr
		 * beides in EINEM Lauf und verglich die Gesamtzeit mit dem hoeheren
		 * der beiden Budgets. Der eingecheckte Beleg trug deshalb
		 * `export_seconds: 10.239` neben `result: "ok"` - eine Zahl ueber der
		 * Zehn-Sekunden-Zusage, geprueft gegen zwanzig.
		 *
		 * Zwei Laeufe waeren die naheliegende Antwort und die teure: Die Saat
		 * von 1.000 Bestellungen kostet 740 Sekunden, und ein zweiter Lauf
		 * ohne Bilder braeuchte eine zweite Saat. Also misst der Lauf beides
		 * an derselben Stelle - die Zeit, die IM Paketbau vergeht, ist die
		 * eine Zusage, und der Rest ist die andere.
		 */
		$package_seconds = 0.0;
		// Befund G9-20/G9-21: Der Name, unter dem die Kanzlei das Paket in der
		// Hand haelt, und seine Groesse - beides gehoert aufs Begleitblatt.
		$package_name  = Dateinamen::paket( $year, $month, $run_number, $settings );
		$package_bytes = 0;
		if ( array() !== $images ) {
			$package_started = microtime( true );
			$package_stored  = Dateinamen::abgelegt( $package_name, Storage::random_suffix() );
			$package_path    = $dir . '/' . $package_stored;
			// Paket 3 ([821], LGP-0224-001): der Wartestand mit der Marke, die der Kehrlauf kennt - auch fuer die
			// Zwischendatei, die libzip daneben legt. Hier stand `<Endname>.tmp`.
			$package_wartet = Storage::wartename( $package_path );
			try {
				// Atomic like every other artifact: build under a temp name,
				// rename into place (F-P07).
				\Saldofest\Belegbilder\PackageBuilder::build_zip(
					$package_wartet,
					$file_name,
					$staged['temp'],
					$images,
					'Saldofest ' . SALDOFEST_VERSION,
					( new \DateTimeImmutable( 'now', new \DateTimeZone( OrderSnapshots::BUCHUNGSZEITZONE ) ) )->format( 'Y-m-d\TH:i:s' ),
					// Paket 2, Schritt 7.3 (LGP-0423-009): Beschreibung und - nur wenn echt - die Nummern im Kopf.
					array(
						'beschreibung' => \Saldofest\Belegbilder\PackageBuilder::paket_beschreibung( \Saldofest\Format::seitentitel(), $period, $run_number ),
						'berater'      => $settings['consultant_number'],
						'mandant'      => $settings['client_number'],
					)
				);
				// BEFUND B-4: Der Umzug auf den Endnamen stand HIER. Er steht
				// jetzt unten, NACH der Zeile in saldofest_exports. Gebaut wird
				// unveraendert aus der Datei, die veroeffentlicht wird
				// (A1-05) - sichtbar wird das Paket erst, wenn es eine Zeile
				// gibt, die es nennt.
				if ( ! is_readable( $package_wartet ) ) {
					throw new \RuntimeException( 'package_io' );
				}
				// Der Wartestandsname, unter dem der Bauer gerade geschrieben
				// hat. Ein eigener Name, weil `ArchivePathTest` jede Stelle
				// findet, die Bytes aus einem DATENBANKWEG liest, ohne ihn
				// gegen den Dokumentenstamm zu pruefen (Befund A11-01) - und
				// der Waechter urteilt am Namen. Dieser Weg kommt nicht aus
				// der Datenbank: Er ist acht Zeilen weiter oben aus `$dir`
				// und einem Streuzusatz entstanden, und die Datei, die hier
				// gemessen wird, hat derselbe Aufruf eben erst erzeugt.
				$package_staged = $package_wartet;
				$package_bytes  = (int) filesize( $package_staged );
			} catch ( \RuntimeException $package_error ) {
				// Befund A1-16: this branch left the half-built ZIP on disk
				// under its `.tmp` name - reproducibly, on the one path that
				// is meant to be the safe one. F-P03/F-P07 say nothing half
				// is left behind; the very builder that failed is the reason
				// this is the likeliest leftover in the whole plugin.
				if ( file_exists( $package_wartet ) ) {
					wp_delete_file( $package_wartet );
				}
				$package_lost = $package_error->getMessage();
				// Befund P-8-035: auch hier die Einzelheiten, wo der Wurf sie
				// traegt - `PackageException` ist die einzige Bauart, die sie
				// hat, und `detail()` wurde bis heute nirgends gelesen.
				$package_detail = $package_error instanceof \Saldofest\Belegbilder\PackageException
					? $package_error->detail()
					: array();
				$package_path   = null;
				$package_bytes  = 0;
			}
			$package_seconds = microtime( true ) - $package_started;
		}

		if ( null !== $package_lost && ! $with_guids ) {
			// Befund B-18: Die Vorabpruefung hat die Grenze gefunden; die
			// Zeilen sind nie mit GUIDs entstanden. Es gibt also nichts neu
			// zu schreiben - nur zu sagen.
			Log::warn(
				'F-P14',
				// LGP-0331-016: die Datei steht im Ereignistext, nicht nur im Kontext, den die Ereignisliste nicht zeigt.
				$package_lost . self::package_failed_detail( $package_lost, $package_detail ),
				array(
					'period' => $period,
					'detail' => $package_detail,
				)
			);
			$haendler[] = self::package_failed_hint( $package_lost ) . self::package_failed_detail( $package_lost, $package_detail );
		} elseif ( null !== $package_lost ) {
			// The batch stays valid - a month must not fail over a ZIP - but
			// it must not CLAIM images either. The lines are rebuilt without
			// the GUIDs, and that file is the one that gets written.
			Log::warn(
				'F-P14',
				// LGP-0331-016: die Datei steht im Ereignistext, nicht nur im Kontext, den die Ereignisliste nicht zeigt.
				$package_lost . self::package_failed_detail( $package_lost, $package_detail ),
				array(
					'period' => $period,
					'detail' => $package_detail,
				)
			);
			[ $lines, $cleaned ] = $zeilen( array() );
			// The batch that claimed images never reaches the disk: its
			// staged file is thrown away before the honest one is written.
			Storage::discard( array( $staged ) );
			$warnings   = array();
			$staged     = self::stage_batch( $dir, $stored, $writer, $header, $lines, $warnings, $leer );
			$haendler[] = self::package_failed_hint( $package_lost ) . self::package_failed_detail( $package_lost, $package_detail );

			[ $line_count, $sum_cents, $sum_total_cents ] = self::line_sums( $lines, $pruefen );
		}

		$bild_satz = self::bild_warnung( $bild_fehler );
		if ( '' !== $bild_satz ) {
			$haendler[] = $bild_satz;
		}
		// Paket 3 ([821], LGP-0227-007): was dieser Stapel nach einer Freigabe NICHT enthaelt. Die Erfolgsflaeche sagte
		// „alle Erloese nach Steuersaetzen getrennt“ - genau in dem einen Lauf, in dem es nicht stimmt.
		$ausgenommen = self::ausgenommen_satz( count( $excluded ) + count( $excluded_refunds ), count( $datenfehler ) );
		if ( '' !== $ausgenommen ) {
			$haendler[] = $ausgenommen;
		}

		// Until here nothing exists under a final name, so a failed package can
		// never leave a batch behind (A1-05) - und seit Befund B-4 gilt das bis
		// zum Ende des Laufs: Die Endnamen werden erst vergeben, wenn die Zeile
		// in `saldofest_exports` steht.
		$sha256 = (string) hash_file( 'sha256', $staged['temp'] );

		$companion_bytes  = Companion::render(
			self::companion_input(
				array(
					'period'            => $period,
					'run_number'        => $run_number,
					'sha256'            => $sha256,
					'batch_file_name'   => $file_name,
					'package_file_name' => null === $package_path ? '' : $package_name,
					'package_bytes'     => $package_bytes,
					'file_replaced'     => $writer->replaced_characters(),
					'sum_cents'         => $sum_cents,
					'sum_total_cents'   => $sum_total_cents,
					'placeholders'      => $header->uses_placeholders(),
					'image_count'       => null === $package_path ? 0 : count( $images ),
					'warnings'          => $warnings,
					// Paket 3 ([821], LGP-0224-020, LGP-0223-012): der Grund eines gescheiterten Pakets und die Rechnungsbilder,
					// die nicht hineingingen - das Blatt sagt beides in der Stimme an die Kanzlei.
					'package_lost'      => $package_lost,
					'bild_fehler'       => $bild_fehler,
					'has_package'       => null !== $package_path,
					'source'            => $source_now,
					'previous'          => $previous,
					// Paket 2, Schritt 6.8: der Abdruck dieses Laufs und was die App fuer den Monat hat.
					'lauf_digest'       => $lauf_digest,
					'dienst'            => \Saldofest\Sync\Rueckkanal::dienst( $period ),
					// Paket 3 ([797] 2, [811]): die Steuer je Satz aus dem Monatsstand.
					'steuer_je_satz'    => $steuer_je_satz,
					// Paket 3 ([824]): die Erloese je Konto aus dem Monatsstand.
					'erloese_je_konto'  => $erloese_je_konto,
					// Paket 3 ([821], LGP-0227-027): wer wann warum freigegeben hat, was dieser Lauf nicht bucht.
					'freigaben'         => ExportWaivers::wirksame( $period, $findings ),
				),
				$settings,
				$orders,
				$refunds,
				$lines,
				$findings,
				$excluded,
				$cleaned,
				$excluded_refunds,
				$waived_details,
				$datenfehler
			)
		);
		$companion_stored = Dateinamen::abgelegt( Dateinamen::blatt( $year, $month, $run_number, $settings ), Storage::random_suffix() );
		$companion_staged = Storage::stage( $dir, $companion_stored, $companion_bytes );
		$file_path        = $staged['target'];
		$companion_path   = $companion_staged['target'];

		/*
		 * BEFUND B-4: die Zeile zuerst, dann die Endnamen.
		 *
		 * Bis hierher war die Reihenfolge umgekehrt - ZIP, CSV und
		 * Begleitblatt bekamen ihre Endnamen, und erst danach entstand die
		 * Zeile in `saldofest_exports`. Stirbt der Vorgang dazwischen (Zeitlimit des
		 * Hosters, erschoepfter Speicher beim Rendern des Begleitblatts,
		 * Serverneustart) oder scheitert der Einsatz selbst, liegen bis zu
		 * DREI fertige Dateien im Archiv, zu denen es keine Zeile gibt. Der
		 * Kehrlauf raeumt sie nie - er nimmt nur Wartestandsdateien, und das
		 * ist Absicht (`Storage::is_stale_temp()`). Fuer § 147 AO ist das der
		 * Zustand, den man nicht haben will: ein Beleg ohne Nachweis, wer ihn
		 * wann erzeugt hat. Und weil die Laufnummer als `MAX(run_number)+1`
		 * aus der Tabelle kommt, traegt der naechste Lauf DIESELBE Nummer.
		 *
		 * Gemessen am 21.09.2026: zwei Abbrueche, sechs verwaiste Dateien,
		 * alle unter der Laufnummer 4.
		 *
		 * Es ist dasselbe Muster, das der Nummernkreis seit D-8 faehrt: Die
		 * Zeile entsteht in der Transaktion, die Dateien nehmen ihre Endnamen
		 * danach, und ein Wurf rollt die Zeile zurueck UND raeumt die Dateien
		 * weg. `saldofest_exports` laeuft ausdruecklich auf InnoDB (`Install.php`),
		 * die Transaktion traegt also.
		 *
		 * Was bleibt: das Fenster zwischen dem ersten `rename()` und dem
		 * COMMIT. Es ist Mikrosekunden lang und enthaelt keine Arbeit mehr -
		 * vorher waren es Sekunden, und das Rendern des Begleitblatts lag
		 * mitten darin.
		 */
		global $wpdb;
		$veroeffentlicht = array();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own tables inside an explicit transaction.
		$wpdb->query( 'START TRANSACTION' );
		try {
			$id = ExportsRepo::insert(
				array(
					'period'          => $period,
					'run_number'      => $run_number,
					'line_count'      => $line_count,
					'sum_cents'       => $sum_cents,
					'sum_total_cents' => $sum_total_cents,
					'sha256'          => $sha256,
					'file_path'       => $file_path,
					'companion_path'  => $companion_path,
					'package_path'    => $package_path,
					'warnings_json'   => array() === array_merge( $warnings, $haendler ) ? null : wp_json_encode( array_merge( $warnings, $haendler ) ),
					// Befund A1-03: the three numbers this file was made from. The
					// export list and the checklist compare them with the month as
					// it stands now, so an order paid after the export stops being
					// invisible.
					'source'          => $source_now,
					// Paket 2, Schritt 6.8: woran der naechste Export erkennt, ob er dieselbe Datei ergaebe.
					'lauf_digest'     => $lauf_digest,
				)
			);
			$veroeffentlicht[] = Storage::publish( $staged );
			$veroeffentlicht[] = Storage::publish( $companion_staged );
			if ( null !== $package_path ) {
				if ( ! rename( $package_wartet, $package_path ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic move inside uploads.
					throw new \RuntimeException( 'package_io' );
				}
				$veroeffentlicht[] = $package_path;
			}
			$wpdb->query( 'COMMIT' );
		} catch ( \Throwable $abbruch ) {
			$wpdb->query( 'ROLLBACK' );
			// Der Wartestand geht weg, und was in diesem Lauf schon seinen
			// Endnamen bekommen hat, auch: Es gehoert zu einer Zeile, die es
			// nach dem ROLLBACK nicht mehr gibt.
			Storage::discard( array( $staged, $companion_staged ) );
			if ( null !== $package_path && file_exists( $package_wartet ) ) {
				wp_delete_file( $package_wartet );
			}
			foreach ( $veroeffentlicht as $pfad ) {
				if ( file_exists( $pfad ) ) {
					wp_delete_file( $pfad );
				}
			}
			throw $abbruch;
		}
		// phpcs:enable

		Log::info(
			'export_created',
			sprintf( 'Export %s run %d created: %d lines.', $period, $run_number, $line_count ),
			array(
				'sha256' => $sha256,
				'period' => $period,
				'run'    => $run_number,
				'lines'  => $line_count,
			)
		);

		/*
		 * Befund P-10-001: Die Monatserinnerung ist jetzt beantwortet.
		 *
		 * Ohne diese Zeile stuende sie noch bis zu einem Tag da - der
		 * Haendler hat den Stapel gerade erzeugt und wird trotzdem daran
		 * erinnert. Genau die Sorte Hinweis, wegen der Plugins gehasst
		 * werden (§2.5). Ein Hinweis, der nicht verschwindet, wenn seine
		 * Frage beantwortet ist, ist keiner.
		 */
		delete_transient( \Saldofest\Plugin::reminder_key( $period ) );
		// Paket 3 ([821], LGP-0222-006): und die Frage, welche exportierten Monate sich seither geaendert haben.
		GeaenderteMonate::vergessen();

		return array(
			'id'              => $id,
			'file_name'       => $file_name,
			'line_count'      => $line_count,
			'sum_cents'       => $sum_cents,
			'warnings'        => array_merge( $warnings, $haendler ),
			// Befund C9b-7: die Zeit, die IM Paketbau vergangen ist. Der
			// Messlauf zieht sie ab und kann die Zusage "lokaler Export unter
			// zehn Sekunden" damit endlich an sich selbst pruefen, ohne eine
			// zweite Saat von 1.000 Bestellungen. Null, wenn kein Paket
			// entstanden ist.
			'package_seconds' => round( $package_seconds, 3 ),
		);
	}

	/**
	 * Der Lauf der Saldofest-App, den dieser lokale Export ersetzt - oder null (Paket 2, Schritt 6.8; [773] F12).
	 *
	 * Hat die App fuer den Monat einen hoeheren Lauf geschrieben als der letzte lokale, ist er der Vorgaenger. Sein Datum
	 * kennt das Plugin nur, wenn er zugestellt ist.
	 *
	 * @param array<string, mixed> $lauf Was nur der Lauf weiss.
	 * @return array{lauf: int, am: string}|null
	 */
	private static function dienst_vorher( array $lauf ): ?array {
		$dienst = $lauf['dienst'] ?? null;
		if ( ! is_array( $dienst ) || ! is_int( $dienst['hoechster_lauf'] ?? null ) ) {
			return null;
		}
		$hoechster = $dienst['hoechster_lauf'];
		$lokal     = is_array( $lauf['previous'] ?? null ) ? (int) $lauf['previous']['run_number'] : 0;
		if ( $hoechster <= $lokal || $hoechster >= (int) $lauf['run_number'] ) {
			return null;
		}
		$zugestellt = is_array( $dienst['zugestellt'] ?? null ) && $hoechster === (int) $dienst['zugestellt']['lauf'];
		return array(
			'lauf' => $hoechster,
			'am'   => $zugestellt ? self::berlin_label( substr( str_replace( 'T', ' ', (string) $dienst['zugestellt']['am'] ), 0, 19 ) ) : '',
		);
	}

	/**
	 * A stored UTC timestamp as the sheet says it: Europe/Berlin (C3-6) - „01.07.2026, 12:00 Uhr“.
	 *
	 * Paket 3 ([821], LGP-0224-006): Hier stand 'd.m.Y H:i' - der Satz des Wiederholungslaufs nannte „vom 01.07.2026
	 * 12:00“, zwei Zeilen unter dem Kopf desselben Blattes („Erstellt am 02.07.2026, 09:05 Uhr“) und anders als derselbe
	 * Vertragssatz im Dienst (`datumZeit()`). Die Umrechnung teilt das Blatt mit den Bildschirmen (`Format::berlin()`);
	 * das „Uhr“ steht fest, weil das Blatt immer deutsch ist.
	 *
	 * @param string $gmt Timestamp as stored, 'Y-m-d H:i:s' in UTC.
	 */
	private static function berlin_label( string $gmt ): string {
		$berlin = \Saldofest\Format::berlin( $gmt );
		return '' === $berlin ? '' : $berlin . ' Uhr';
	}

	/**
	 * Booking lines that carry a document link (Befund C2-15).
	 *
	 * @param iterable $lines The batch.
	 *
	 * @phpstan-param iterable<\Saldofest\Extf\BookingLine> $lines
	 */
	private static function lines_with_image( iterable $lines ): int {
		$count = 0;
		foreach ( $lines as $line ) {
			if ( null !== $line->beleglink_guid && '' !== $line->beleglink_guid ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Was Stripe und PayPal selbst als Gebuehr in die Bestellungen des Stapels schrieben - je Anbieter und Waehrung
	 * (Paket 5, LGP-0317-004, [838]). Nur Auskunft fuer das Blatt des lokalen Stapels; gebucht wird nichts.
	 *
	 * @param iterable $orders Die Bestellungen des Stapels.
	 * @return list<array{anbieter: string, currency: string, cents: int, bestellungen: int}>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function gebuehren_laut_shop( iterable $orders ): array {
		$summen = array();
		foreach ( $orders as $order ) {
			$gebuehr = $order['gebuehr_laut_shop'] ?? null;
			if ( ! is_array( $gebuehr ) ) {
				continue;
			}
			$schluessel = (string) $gebuehr['anbieter'] . '|' . (string) $gebuehr['currency'];
			if ( ! isset( $summen[ $schluessel ] ) ) {
				$summen[ $schluessel ] = array(
					'anbieter'     => \Saldofest\Extf\PaymentGateways::label( (string) $gebuehr['anbieter'] ),
					'currency'     => (string) $gebuehr['currency'],
					'cents'        => 0,
					'bestellungen' => 0,
				);
			}
			$summen[ $schluessel ]['cents']        += (int) $gebuehr['cents'];
			$summen[ $schluessel ]['bestellungen'] += 1;
		}
		ksort( $summen );
		return array_values( $summen );
	}

	/**
	 * Welche fremden Abrechner die Bestellungen des Monats nennen - Kustom, Mollie, WooPayments, Amazon Pay (Paket 5,
	 * LGP-7050-018). Das Blatt des Dienstes nannte sie seit [838] 14; das des lokalen Stapels schwieg.
	 *
	 * @param iterable $orders Order snapshots.
	 * @return list<string>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function fremde_abrechner( iterable $orders ): array {
		$namen = array();
		foreach ( $orders as $order ) {
			$name = \Saldofest\Extf\PaymentGateways::fremder_abrechner( (string) ( $order['payment_method'] ?? '' ) );
			if ( null !== $name ) {
				$namen[ $name ] = true;
			}
		}
		$out = array_keys( $namen );
		sort( $out );
		return $out;
	}

	/**
	 * Die Zahlungsdienste, deren Bestellungen ein Stapel bucht, in der Folge der Anbieterliste (LGP-0221-007, [818]).
	 *
	 * Das Blatt des Plugins sagt fuer sie, dass Gebuehren und Auszahlungen fehlen.
	 *
	 * @param iterable $orders Die Bestellungen des Stapels.
	 * @return array<int, string> Die Namen, z. B. „PayPal“.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function psp_anbieter( iterable $orders ): array {
		$arten = array();
		foreach ( $orders as $order ) {
			$art = \Saldofest\Extf\PaymentGateways::kind( (string) ( $order['payment_method'] ?? '' ) );
			if ( \Saldofest\Extf\PaymentGateways::is_psp( $art ) ) {
				$arten[ $art ] = true;
			}
		}
		$out = array();
		foreach ( \Saldofest\Extf\PaymentGateways::PSP_KINDS as $art ) {
			if ( isset( $arten[ $art ] ) ) {
				$out[] = \Saldofest\Extf\PaymentGateways::label( $art );
			}
		}
		return $out;
	}

	/**
	 * The accounts a batch books on - account and contra account of every line (LGP-0206-020, Paket 2, Schritt 6.7).
	 *
	 * @param iterable $lines The batch.
	 * @return array<int, int>
	 *
	 * @phpstan-param iterable<\Saldofest\Extf\BookingLine> $lines
	 */
	private static function used_accounts( iterable $lines ): array {
		$used = array();
		foreach ( $lines as $line ) {
			$used[ $line->account ]        = true;
			$used[ $line->contra_account ] = true;
		}
		return array_keys( $used );
	}

	/**
	 * Booking lines whose contra account is the given one (Befund C2-07).
	 *
	 * The sheet says WHETHER a batch contains such lines, not which - the
	 * two sentences of 5.5/5.8 are about the kind of business, not about a
	 * single order.
	 *
	 * @param iterable $lines   The batch.
	 * @param mixed    $account The configured account, or null.
	 *
	 * @phpstan-param iterable<\Saldofest\Extf\BookingLine> $lines
	 */
	private static function lines_on_account( iterable $lines, $account ): int {
		if ( null === $account || '' === (string) $account ) {
			return 0;
		}
		$count = 0;
		foreach ( $lines as $line ) {
			if ( (int) $account === $line->contra_account ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Lines that carry a given BU key (field 9) - the OSS lines are the ones
	 * with 240, whatever account they book onto ([577], O-1-009).
	 *
	 * @param iterable $lines Booking lines.
	 * @param string   $key   BU key.
	 *
	 * @phpstan-param iterable<int, \Saldofest\Extf\BookingLine> $lines
	 */
	private static function lines_with_bu_key( iterable $lines, string $key ): int {
		$count = 0;
		foreach ( $lines as $line ) {
			if ( $key === $line->bu_key ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Bestellungen mit einem Nullsatz in ein bestimmtes Lieferland
	 * (Befund R-033, D-2-017).
	 *
	 * Gefragt wird nach dem LIEFERLAND, nicht nach der Rechnungsanschrift -
	 * dieselbe Frage, die `LinePipeline` ueber `EuCountries::destination()`
	 * stellt, wenn sie ueber das Erloeskonto entscheidet. Eine zweite Regel
	 * waere hier ein zweites Ergebnis: Das Blatt zaehlte dann Faelle, die der
	 * Stapel anders gebucht hat.
	 *
	 * @param iterable $orders  Order snapshots.
	 * @param string   $country Laenderkennzeichen.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function orders_zero_rated_to( iterable $orders, string $country ): int {
		$count = 0;
		foreach ( $orders as $order ) {
			if ( \Saldofest\Extf\EuCountries::destination( $order ) !== $country ) {
				continue;
			}
			foreach ( (array) $order['tax_lines'] as $line ) {
				if ( abs( (float) $line['rate_percent'] ) < 0.00001 ) {
					++$count;
					break;
				}
			}
		}
		return $count;
	}

	/**
	 * Erstattungszeilen im OSS (Paket 3, LGP-0286-006): Haben mit Buchungsschluessel 240 oder 250.
	 *
	 * @param iterable $lines Die Zeilen des Stapels.
	 *
	 * @phpstan-param iterable<int, \Saldofest\Extf\BookingLine> $lines
	 */
	public static function oss_refund_lines( iterable $lines ): int {
		$count = 0;
		foreach ( $lines as $line ) {
			// Die Schluessel des Schreibers, nicht ein zweites Paar von Hand.
			if ( 'H' === $line->debit_credit && in_array( $line->bu_key, ExtfWriter::OSS_BU_KEYS, true ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Bestellungen ohne Liefer- und Rechnungsland (Paket 3, LGP-0222-017).
	 *
	 * Dieselbe Frage wie `LinePipeline`: `EuCountries::destination()` ist leer. Gebucht werden sie als Inland; nur das
	 * Land entscheidet, ob das stimmt.
	 *
	 * @param iterable $orders Order snapshots.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function orders_without_country( iterable $orders ): int {
		$count = 0;
		foreach ( $orders as $order ) {
			if ( '' === \Saldofest\Extf\EuCountries::destination( $order ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Gebuchte Bestellungen, die keine Waehrungsangabe trugen und in der Waehrung des Shops gebucht sind (Paket 3,
	 * LGP-0435-004, DECISIONS [829]) - `OrderSnapshots::waehrung()`.
	 *
	 * @param iterable $orders Order snapshots.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function orders_without_currency( iterable $orders ): int {
		$count = 0;
		foreach ( $orders as $order ) {
			if ( true === ( $order['waehrung_aus_shop'] ?? false ) && \Saldofest\Extf\LinePipeline::books_any_line( $order ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Bestellungen, die WooCommerce ohne Zahlart fuehrt (Befund R-033,
	 * D-2-020).
	 *
	 * Dieselbe Frage wie in `LinePipeline::payment_account()`, wo aus einer
	 * leeren Kennung `NO_GATEWAY_TITLE` wird: im Bestellbereich angelegte
	 * Bestellungen und ganz mit einer Geschenkkarte bezahlte.
	 *
	 * Paket 3 (LGP-6007-033): Hier stand „und solche, die ein Gutschein
	 * vollstaendig deckt“, und gezaehlt wurde jede Bestellung ohne Zahlart. Eine
	 * Bestellung ueber 0,00 € bucht keine Zeile - das Blatt meldete der Kanzlei
	 * „gebucht über das Konto“, und auf dem Konto stand nichts. Gezaehlt wird,
	 * was eine Zeile bucht, mit derselben Frage wie Schreiber und Pruefliste.
	 *
	 * @param iterable $orders Order snapshots.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function orders_without_gateway( iterable $orders ): int {
		$count = 0;
		foreach ( $orders as $order ) {
			if ( '' === trim( (string) ( $order['payment_method'] ?? '' ) ) && \Saldofest\Extf\LinePipeline::books_any_line( $order ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The issued (non-cancelled) invoice PDF of an order - its path, and whether it is still the file that was issued.
	 *
	 * Paket 3 ([821], LGP-0223-012): Hier stand nur, ob der Weg im Stamm liegt und die Datei lesbar ist. `sf_invoices`
	 * kennt die SHA-256 jeder ausgestellten PDF, und `InvoicesRepo::verify_files()` vergleicht genau das - gefragt wurde
	 * es nur von der taeglichen Archivpruefung und im Reiter E-Rechnung, nicht an der Stelle, an der der Beleg das Haus
	 * verlaesst. Eine nachtraeglich veraenderte Datei ging mit Beleglink an die Kanzlei, eine fehlende fiel still aus dem
	 * Paket. Jetzt sagt der Zustand, was mit dem Bild geschieht: `ok` und `unknown` (ausgestellt, bevor die Pruefsumme
	 * die Datei deckte) gehen ins Paket, `changed` und `missing` nicht - und beide werden genannt.
	 *
	 * @param int $woo_order_id Order id.
	 * @return array{path: string|null, zustand: string}
	 */
	private static function invoice_image( int $woo_order_id ): array {
		// Befund A1-18: the docblock said "non-cancelled" and the loop took
		// the newest `invoice` row, cancelled or not - so the package carried
		// the PDF of a withdrawn document, and its `BEDI` pointed the Kanzlei
		// at a receipt the merchant had already cancelled.
		// Paket 4 (LGP-0423-005): dieselbe Regel wie Belegfeld 1 - in Kraft, sonst die stornierte Rechnung des Verkaufs.
		$rows = \Saldofest\Invoice\InvoicesRepo::for_order( $woo_order_id );
		$row  = \Saldofest\Invoice\InvoicesRepo::in_force( $rows ) ?? OrderSnapshots::stornierte_rechnung( $rows );
		if ( null === $row ) {
			return array(
				'path'    => null,
				'zustand' => 'none',
			);
		}
		return self::beleg_bild( $row );
	}

	/**
	 * Das Bild eines Belegs, geprueft gegen seine Pruefsumme - fuer Rechnung und Stornorechnung gleich (Paket 4,
	 * LGP-0423-005).
	 *
	 * @param array<string, mixed> $row Die Belegzeile.
	 * @return array{path: string|null, zustand: string}
	 */
	private static function beleg_bild( array $row ): array {
		// Befund A11-01: Die Datei wandert in das Paket, das die Kanzlei
		// bekommt - der Stamm wird geprueft, bevor sie gelesen wird.
		$path = Storage::open( is_string( $row['pdf_path'] ?? null ) ? (string) $row['pdf_path'] : null );
		if ( null === $path ) {
			return array(
				'path'    => null,
				'zustand' => 'missing',
			);
		}
		$zustand = \Saldofest\Invoice\InvoicesRepo::verify_files( array_merge( $row, array( 'pdf_path' => $path ) ) )['pdf'];
		return array(
			'path'    => 'changed' === $zustand ? null : $path,
			'zustand' => $zustand,
		);
	}

	/**
	 * Der Satz an den Haendler zu Rechnungsbildern, die nicht ins Paket gingen (Paket 3, [821]; LGP-0223-012) - oder ''.
	 *
	 * Rein, damit eine Probe ihn liest. Der Erfolgsbildschirm erkennt ihn am Anfang (`bild_warnung_kern()`).
	 *
	 * @param array<int, array{nummer: string, zustand: string}> $fehler Rechnungsnummer und Zustand je Bild.
	 */
	public static function bild_warnung( array $fehler ): string {
		$fehlt      = array();
		$veraendert = array();
		foreach ( $fehler as $eintrag ) {
			if ( 'changed' === $eintrag['zustand'] ) {
				$veraendert[] = (string) $eintrag['nummer'];
			} elseif ( 'missing' === $eintrag['zustand'] ) {
				$fehlt[] = (string) $eintrag['nummer'];
			}
		}
		$saetze = array();
		if ( array() !== $veraendert ) {
			$saetze[] = sprintf(
				/* translators: %s: invoice numbers, comma separated */
				__( 'Geändert seit der Ausstellung: %s. Die Datei stimmt nicht mehr mit der Prüfsumme der ausgestellten Rechnung überein; Saldofest legt sie deshalb nicht ins Paket.', 'saldofest' ),
				implode( ', ', $veraendert )
			);
		}
		if ( array() !== $fehlt ) {
			$saetze[] = sprintf(
				/* translators: %s: invoice numbers, comma separated */
				__( 'Im Archiv nicht mehr vorhanden: %s.', 'saldofest' ),
				implode( ', ', $fehlt )
			);
		}
		if ( array() === $saetze ) {
			return '';
		}
		return self::bild_warnung_kern() . ' ' . implode( ' ', $saetze ) . ' ' . __( 'Die Buchungszeilen dieser Rechnungen tragen keinen Belegverweis; das Begleitblatt nennt sie Ihrer Kanzlei. Der Bereich „E-Rechnung“ zeigt die Archivprüfung dieser Rechnungen.', 'saldofest' );
	}

	/**
	 * Woran der Erfolgsbildschirm den Satz zu den Rechnungsbildern erkennt (Paket 3, [821]; wie `package_failed_core()`).
	 */
	public static function bild_warnung_kern(): string {
		return __( 'Nicht jedes Rechnungsbild ist im Belegbilder-Paket.', 'saldofest' );
	}

	/**
	 * Der Satz, was ein Stapel nach einer Freigabe nicht enthaelt - oder '' (Paket 3, [821]; LGP-0227-007). Er steht in
	 * der Laufzeile und auf dem Erfolgsbildschirm; die Kanzlei liest dasselbe auf dem Blatt in ihrer Stimme.
	 *
	 * @param int $fremd       Bestellungen und Erstattungen in fremder Waehrung, die der Lauf nicht bucht.
	 * @param int $datenfehler Vorgaenge mit einem Datenfehler im Shop, die der Lauf nicht bucht.
	 */
	public static function ausgenommen_satz( int $fremd, int $datenfehler ): string {
		$teile = array();
		if ( $fremd > 0 ) {
			$teile[] = sprintf(
				/* translators: %s: number of orders and refunds */
				_n( '%s Vorgang in fremder Währung', '%s Vorgänge in fremder Währung', $fremd, 'saldofest' ),
				\Saldofest\Format::count( $fremd )
			);
		}
		if ( $datenfehler > 0 ) {
			$teile[] = sprintf(
				/* translators: %s: number of orders and refunds */
				_n( '%s Vorgang mit einem Datenfehler im Shop', '%s Vorgänge mit einem Datenfehler im Shop', $datenfehler, 'saldofest' ),
				\Saldofest\Format::count( $datenfehler )
			);
		}
		if ( array() === $teile ) {
			return '';
		}
		return sprintf(
			/* translators: 1: the sentence core "Nicht in diesem Buchungsstapel:", 2: what is missing, e.g. "2 Vorgänge in fremder Währung" */
			__( '%1$s %2$s. Sie stehen auf dem Begleitblatt – geben Sie es mit dem Stapel an Ihre Kanzlei, damit sie diese Vorgänge einzeln bucht; ohne das Blatt fehlt ihr Umsatz in der Buchführung.', 'saldofest' ),
			self::ausgenommen_kern(),
			implode( ' ' . __( 'und', 'saldofest' ) . ' ', $teile )
		);
	}

	/**
	 * Woran der Erfolgsbildschirm den Satz zu den ausgenommenen Vorgaengen erkennt (Paket 3, [821]).
	 */
	public static function ausgenommen_kern(): string {
		return __( 'Nicht in diesem Buchungsstapel:', 'saldofest' );
	}

	/**
	 * Order numbers whose invoice was cancelled (Befund A1-18).
	 *
	 * @param iterable $orders Order snapshots.
	 * @return array<int, string>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	private static function cancelled_invoice_orders( iterable $orders ): array {
		$numbers = array();
		foreach ( $orders as $order ) {
			if ( true === ( $order['invoice_cancelled'] ?? false ) ) {
				$numbers[] = (string) $order['order_number'];
			}
		}
		return $numbers;
	}

	/**
	 * Gross sums per tax rate for the companion sheet.
	 *
	 * Befund R-091: Diese Rechnung stand ZWEIMAL in dieser Datei - hier fuer
	 * das Begleitblatt, und noch einmal als eigene Schleife in `preview()`
	 * fuer den Bildschirm des Haendlers. Solange beide dasselbe rechneten, sah
	 * man nichts; wer eine anfasste, bekam einen Bildschirm, der andere Zahlen
	 * zeigt als das Blatt in der Hand der Kanzlei. Zweimal ist genau das
	 * passiert und beide Male einzeln geheilt: Befund 19-1 (die Vorschau
	 * schluesselte auf '19.00', das Blatt auf '19,00 %') und Befund G9-19 (das
	 * Blatt sortierte, die Vorschau nicht).
	 *
	 * Oeffentlich, weil eine Rechnung, ueber die zwei Flaechen urteilen, eine
	 * Probe verdient, die sie liest - `ExportSummenEinmalTest`.
	 *
	 * @param iterable $orders Order snapshots.
	 * @return array<string, int>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 */
	public static function per_rate_sums( iterable $orders ): array {
		$per_rate = array();
		foreach ( $orders as $order ) {
			foreach ( $order['tax_lines'] as $line ) {
				$key              = CompanionSheet::format_rate( (float) $line['rate_percent'] ) . ' %';
				$per_rate[ $key ] = ( $per_rate[ $key ] ?? 0 )
					+ (int) $line['taxable_net_cents'] + (int) $line['tax_total_cents'];
			}
		}
		return self::per_rate_sorted( $per_rate );
	}

	/**
	 * Die Umsatzzeilen nach dem Steuersatz, absteigend (Befund G9-19).
	 *
	 * HIER STAND `krsort()`, UND DER SCHLUESSEL IST TEXT. Das ist ein
	 * Zeichenketten-Vergleich: `krsort( ['19,00 %','7,00 %','16,00 %','5,00 %'] )`
	 * ergibt gemessen
	 *
	 *     7,00 % | 5,00 % | 19,00 % | 16,00 %
	 *
	 * - weder auf- noch absteigend nach Satz. Auf dem Summenblock stand damit
	 * 7 % ueber 19 %, und bei vier Saetzen war die Ordnung vollends beliebig;
	 * die Kontenliste darueber steht in einer ANDEREN Reihenfolge (der der
	 * Einstellungen). Zwei Listen derselben Saetze auf einem Blatt, zweimal
	 * anders sortiert - und die Kanzlei sucht in beiden.
	 *
	 * Sortiert wird nach der ZAHL, die im Schluessel steht. Der Schluessel
	 * bleibt Text, weil ihn das Blatt druckt und weil `CompanionSheet::format_rate()`
	 * die eine Stelle ist, die entscheidet, wie ein Satz aussieht.
	 *
	 * @param array<string, int> $per_rate Umsatz je formatiertem Steuersatz.
	 * @return array<string, int>
	 */
	public static function per_rate_sorted( array $per_rate ): array {
		uksort(
			$per_rate,
			static function ( string $a, string $b ): int {
				return self::rate_of( $b ) <=> self::rate_of( $a );
			}
		);
		return $per_rate;
	}

	/**
	 * Der Zahlwert eines formatierten Steuersatzes („19,00 %" -> 19.0).
	 *
	 * @param string $label Formatierter Satz.
	 */
	private static function rate_of( string $label ): float {
		return (float) str_replace( ',', '.', trim( str_replace( '%', '', $label ) ) );
	}

	/**
	 * Sum of refund amounts.
	 *
	 * Befund R-091: auch diese Summe stand zweimal da - hier und als eigene
	 * Schleife in `preview()`. Oeffentlich aus demselben Grund wie
	 * `per_rate_sums()`.
	 *
	 * @param iterable $refunds Refund snapshots.
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $refunds
	 */
	public static function refund_sum( iterable $refunds ): int {
		$sum = 0;
		foreach ( $refunds as $refund ) {
			$sum += (int) $refund['amount_cents'];
		}
		return $sum;
	}

	/**
	 * Orders and refunds whose per-rate reconciliation needed a cent delta
	 * (disclosed in the companion sheet, DECISIONS #13).
	 *
	 * Befund A1-11: only the order half was ever collected. The refund split
	 * computed exactly the same delta, assigned it to its largest entry and
	 * then dropped it - so the merchant saw half of what happened to his
	 * figures, and [13] promises the disclosure without distinguishing.
	 *
	 * Oeffentlich seit Paket 2, Schritt 5.5: Der Monatsstand rechnet sie in der Zusammenfuehrung mit, fuer den Erloesteil
	 * des Blatts auf dem Draht - eine Stelle, zwei Leser.
	 *
	 * Paket 3 ([821], LGP-2363-003): nur, was wirklich ausgeglichen wurde. `buckets_from()` gibt `delta` auch jenseits
	 * der Rundungsgrenze zurueck - dort gleicht es nicht aus, die Bestellung ist kaputt, nicht gerundet, und R15 nennt sie
	 * (G4 und R15 lesen den Wert dafuer weiter). Hier stand jeder Wert ungleich null, und das Blatt haette „um 500 Cent
	 * ausgeglichen“ gedruckt, sobald R15 freigegeben ist ([812]). Und jeder Eintrag nennt den Satz, dessen Anteil den Cent
	 * bekam (`satz`, LGP-0224-007) - oder null, wo er sich nicht eindeutig ablesen laesst.
	 *
	 * @param iterable $orders        Order snapshots.
	 * @param iterable $refund_deltas Refund reconciliation deltas.
	 * @return array<int, array{order_number: string, delta: int, source: string, satz: float|null}>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $orders
	 * @phpstan-param iterable<int, array{order_number: string, delta: int, satz?: float|null}> $refund_deltas
	 */
	public static function tax_deltas( iterable $orders, iterable $refund_deltas = array() ): array {
		$out = array();
		foreach ( $orders as $order ) {
			$delta  = (int) ( $order['tax_reconcile_delta'] ?? 0 );
			$zeilen = array_values( (array) ( $order['tax_lines'] ?? array() ) );
			if ( 0 === $delta || abs( $delta ) > OrderSnapshots::rounding_bound( count( $zeilen ) ) ) {
				continue;
			}
			$out[] = array(
				'order_number' => (string) $order['order_number'],
				'delta'        => $delta,
				'source'       => 'order',
				'satz'         => OrderSnapshots::ausgleich_satz( $zeilen, $delta, OrderSnapshots::AUSGLEICH_BESTELLUNG ),
			);
		}
		foreach ( $refund_deltas as $entry ) {
			$out[] = array(
				'order_number' => (string) $entry['order_number'],
				'delta'        => (int) $entry['delta'],
				'source'       => 'refund',
				'satz'         => isset( $entry['satz'] ) ? (float) $entry['satz'] : null,
			);
		}
		return $out;
	}

	/**
	 * Die Bestellnummern der Erstattungen, deren Beleg im Shop keine Steuer ausweist, obwohl sie eine besteuerte Position
	 * mindern (Paket 3, [821]; LGP-5156-006).
	 *
	 * Laesst der Haendler im Erstattungsdialog das Steuerfeld leer, speichert WooCommerce eine Erstattung mit 0,00 € Steuer,
	 * und die Gutschrift an den Kunden weist keine aus. Saldofest bucht den Betrag zum Satz der Position - im Betrag
	 * richtig, DATEV rechnet die Steuer daraus -, aber ein Geschaeftskunde berichtigt seine Vorsteuer nur nach einer
	 * Rechnungskorrektur, die sie ausweist (§ 17 Abs. 1 Satz 2 UStG). Erkannt am gespeicherten Teil: Satz ueber null,
	 * Steuer null, und nicht nach dem Verhaeltnis der Entgelte gerechnet (dort entsteht die Steuer aus dem Betrag). Unter
	 * einem halben Cent rechnerischer Steuer ist null keine Auslassung, sondern Rundung.
	 *
	 * @param iterable $refunds Die gebuchten Erstattungsteile.
	 * @return array<int, string>
	 *
	 * @phpstan-param iterable<int, array<string, mixed>> $refunds
	 */
	public static function erstattungen_ohne_steuer( iterable $refunds ): array {
		$nummern = array();
		foreach ( $refunds as $teil ) {
			$satz   = (float) ( $teil['rate_percent'] ?? 0.0 );
			$betrag = abs( (int) ( $teil['amount_cents'] ?? 0 ) );
			if ( $satz <= 0.0 || 0 !== (int) ( $teil['tax_cents'] ?? 0 ) || true === ( $teil['nach_verhaeltnis'] ?? false ) || true === ( $teil['gutschein'] ?? false ) ) {
				continue;
			}
			if ( $betrag * $satz / ( 100 + $satz ) < 0.5 ) {
				continue;
			}
			$nummern[] = (string) ( $teil['order_number'] ?? '' );
		}
		return array_values( array_unique( $nummern ) );
	}

	/**
	 * Wie weit die Monatsauswahl zurueckreicht (Paket 3, [821]; LGP-5151-018). Bis dahin stand die 24 als Ziffer in der
	 * Schleife unten und nirgends sonst - kein Bildschirm, keine Beschreibung nannte die Grenze.
	 */
	public const AUSWAHL_MONATE = 24;

	/**
	 * Selectable months: the last 24 closed calendar months (Berlin), newest
	 * first. Open months are not offered (R5 first line of defense).
	 *
	 * @param \DateTimeImmutable|null $jetzt The moment to count from; the clock when omitted (a probe passes one).
	 * @return string[] Periods as YYYY-MM.
	 */
	public static function selectable_months( ?\DateTimeImmutable $jetzt = null ): array {
		$berlin = new \DateTimeZone( OrderSnapshots::BUCHUNGSZEITZONE );
		$cursor = null === $jetzt
			? new \DateTimeImmutable( 'first day of last month', $berlin )
			: $jetzt->setTimezone( $berlin )->modify( 'first day of last month' );
		$months = array();
		for ( $i = 0; $i < self::AUSWAHL_MONATE; $i++ ) {
			$months[] = $cursor->format( 'Y-m' );
			$cursor   = $cursor->modify( 'first day of last month' );
		}
		return $months;
	}
}
