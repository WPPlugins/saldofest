<?php
/**
 * Belegbilder package: flat ZIP with the EXTF batch, the document.xml
 * mapping file and the invoice PDFs (Blaupause 5.12; flat layout per
 * DECISIONS 8 - the live Belegtransfer documentation 1005516 wins over
 * the blueprint's belege/ subfolder sketch).
 *
 * Pure layer: no WordPress. The frozen template fixtures define the
 * document.xml structure; without them no package is built (5.12).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Belegbilder;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the ZIP and the document.xml. GUIDs are UUID v4, uppercase (the
 * official samples are uppercase), and must be identical in the booking
 * row's Beleglink field, in document.xml and in the file mapping.
 */
final class PackageBuilder {

	// Paket 3 (LGP-7030-019, wie [817]): DATEV nennt 20 MB je Datei - dezimal gelesen, die strengere Lesart; 20 MiB liessen
	// Dateien bis 20 971 520 Byte durch.
	public const MAX_FILE_BYTES = 20 * 1000 * 1000;
	public const MAX_FILES      = 5000;

	/**
	 * Paket 3, LGP-0266-011 ([817]): DATEVs Entwicklerportal nennt 465 MB, die Hilfe 1005516 476 MB. Hier stand
	 * 476 MiB (499 122 176 Byte) - mehr, als jede der beiden Aussagen zulaesst. Eine harte Grenze nimmt die strengere
	 * Zahl in der strengeren Lesart: 465 000 000 Byte, wie im Dienst (`saas/lib/zip.ts`).
	 */
	public const MAX_TOTAL_BYTES = 465 * 1000 * 1000;

	/**
	 * Wie lang der Grundname eines Belegbildes hoechstens wird (Befund G9-26).
	 *
	 * Die Kanzlei entpackt das Paket unter Windows, und dort endet ein Pfad
	 * bei 260 Zeichen. Eine 200-stellige Rechnungsnummer ergab bis zum
	 * 21.09.2026 einen 204-stelligen Eintrag; zusammen mit dem Entpackpfad
	 * reisst das die Grenze, und der Explorer sagt nicht, warum. 80 Zeichen
	 * lassen jeder Nummer, die ein Mensch vergibt, reichlich Raum und dem
	 * Entpackpfad 176.
	 *
	 * Die Eindeutigkeit kostet die Kappung nichts: sie stellt
	 * image_filenames() ueber den Zaehler her, ueber den ganzen Stapel.
	 */
	public const MAX_BASENAME = 80;

	/**
	 * Ob die Zip-Erweiterung da ist - einmal je Anfrage nachgesehen; die Probe setzt den Wert selbst (Paket 4,
	 * LGP-0226-023).
	 *
	 * @var bool|null
	 */
	private static ?bool $zip_vorhanden = null;

	/**
	 * Was Windows als GERAET liest, nicht als Datei (Befund G9-26).
	 *
	 * `CON`, `PRN`, `AUX`, `NUL`, `COM0`-`COM9`, `LPT0`-`LPT9` - ohne
	 * Ruecksicht auf Gross-/Kleinschreibung und unabhaengig von der Endung:
	 * `CON.pdf` ist dasselbe Geraet wie `CON`. Deshalb wird der Teil VOR dem
	 * ersten Punkt geprueft, nicht der ganze Name.
	 *
	 * Die hochgestellten Varianten (`COM¹`, `LPT²`), die Microsoft ebenfalls
	 * nennt, koennen hier gar nicht entstehen: sie liegen ausserhalb
	 * [A-Za-z0-9._-] und sind eine Zeile vorher schon zu '-' geworden.
	 */
	private const WINDOWS_GERAET = '/^(CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])$/i';

	/**
	 * A new uppercase UUID v4.
	 */
	public static function new_guid(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = strtoupper( bin2hex( $bytes ) );
		return sprintf(
			'%s-%s-%s-%s-%s',
			substr( $hex, 0, 8 ),
			substr( $hex, 8, 4 ),
			substr( $hex, 12, 4 ),
			substr( $hex, 16, 4 ),
			substr( $hex, 20, 12 )
		);
	}

	/**
	 * Render document.xml from the frozen template semantics.
	 *
	 * BEFUND P-8-037 (Restliste R-173): `<repository>` bleibt mit Absicht
	 * ungeschrieben, und das ist eine Entscheidung und kein Vergessen.
	 *
	 * Das Element ist im Schema optional (`Document_v060.xsd`, `minOccurs=0`)
	 * und legt die ABLAGESTRUKTUR in Belege online fest: bis zu drei Ebenen
	 * (Kategorie, Ordner, Register). Wer es schreibt, entscheidet fuer die
	 * Kanzlei, in welchen Ordnern ihre Belege liegen - und laesst die
	 * genannten Ebenen bei ihr automatisch ANLEGEN, wenn es sie noch nicht
	 * gibt. Drei Gruende, es zu lassen:
	 *
	 *   1. Es gibt keine Messung dazu. Welche Ablage eine Kanzlei will, weiss
	 *      weder das Plugin noch diese Sitzung; die Standardtabelle des
	 *      Schemas gilt ohnehin nur fuer die vier STRUKTURIERTEN Ausbauten
	 *      (`invoice`, `cashLedger`, …), und dieses Paket fuehrt `File`.
	 *   2. Der Dienst baut dieselbe Datei (`saas/lib/close/belegbilder.ts`,
	 *      `documentXml()`). Eine einseitige Ergaenzung ergaebe zwei
	 *      verschiedene `document.xml` fuer denselben Monat - genau die
	 *      Bauart, gegen die „zwei Spuren, eine Gestalt" steht.
	 *   3. Ohne das Element ist das Paket gueltig, und die Kanzlei behaelt
	 *      ihre eigene Ablage. Ein Vorschlag, den niemand widerrufen kann,
	 *      ist schlechter als keiner.
	 *
	 * Wer es kuenftig schreibt, tut es auf BEIDEN Spuren und mit einer
	 * Kanzlei, die gesagt hat, wie sie ablegt.
	 *
	 * BEFUND P-8-042 (Restliste R-104): Aus demselben Grund liegt KEINE
	 * `liesmich.txt` in der ZIP. Der Gedanke ist gut - ein Paket, das sagt,
	 * was es ist - und der Bericht, der ihn aufgeschrieben hat, sagte
	 * daneben „ohne Messung nicht bauen". Das traegt: Eine dritte Datei im
	 * Paket steht in KEINEM `document.xml` (dafuer gibt es keinen
	 * `extension`-Typ), sie zaehlt gegen `MAX_FILES`, und ob DATEVs
	 * Belegtransfer ein unbekanntes Textdokument neben CSV und
	 * `document.xml` annimmt, sagen die eingefrorenen Regeln (Dok. 1005516)
	 * nicht. Eine Beigabe, die im schlimmsten Fall den ganzen Import kostet,
	 * baut man nicht auf Verdacht. Was das Paket erklaert, erklaert bis
	 * dahin das Begleitblatt - es liegt als PDF daneben und wird gelesen.
	 *
	 * Paket 2, Schritt 7.3 (LGP-0423-009): Der Kopf traegt jetzt die Beschreibung und - nur wenn sie echt sind - die
	 * Berater- und Mandantennummer; DATEV lehnt damit das Einspielen in den falschen Mandanten selbst ab. Jeder Beleg
	 * traegt eine Notiz mit Monat, Lauf und Rechnungsnummer. Die Ablage oben bleibt leer, aus dem Grund dort.
	 *
	 * @param array<int, array{guid: string, filename: string, keywords?: string}> $images            One entry per invoice image.
	 * @param string                                                               $generating_system e.g. "Saldofest 1.0.0".
	 * @param string                                                               $header_date       ISO 8601 local date-time.
	 * @param array{beschreibung?: string, berater?: mixed, mandant?: mixed}       $kopf              Beschreibung und Nummern des Laufs.
	 */
	public static function document_xml( array $images, string $generating_system, string $header_date, array $kopf = array() ): string {
		$documents = '';
		foreach ( $images as $image ) {
			$notiz      = self::bemerkung( (string) ( $image['keywords'] ?? '' ) );
			$documents .= sprintf( "    <document guid=\"%s\" type=\"2\">\n", htmlspecialchars( $image['guid'], ENT_XML1 | ENT_QUOTES, 'UTF-8' ) )
				. ( '' === $notiz ? '' : '      <keywords>' . htmlspecialchars( $notiz, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . "</keywords>\n" )
				. sprintf( "      <extension xsi:type=\"File\" name=\"%s\"/>\n    </document>\n", htmlspecialchars( $image['filename'], ENT_XML1 | ENT_QUOTES, 'UTF-8' ) );
		}
		$beschreibung = self::bemerkung( (string) ( $kopf['beschreibung'] ?? '' ) );
		$nummern      = self::echte_nummern( $kopf['berater'] ?? null, $kopf['mandant'] ?? null );
		return '<?xml version="1.0" encoding="utf-8"?>' . "\n"
			. '<archive xmlns="http://xml.datev.de/bedi/tps/document/v06.0"' . "\n"
			. '         xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"' . "\n"
			. '         xsi:schemaLocation="http://xml.datev.de/bedi/tps/document/v06.0 Document_v060.xsd"' . "\n"
			. '         version="6.0"' . "\n"
			. '         generatingSystem="' . htmlspecialchars( $generating_system, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '">' . "\n"
			. "  <header>\n"
			. '    <date>' . htmlspecialchars( $header_date, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . '</date>' . "\n"
			. ( '' === $beschreibung ? '' : '    <description>' . htmlspecialchars( $beschreibung, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . "</description>\n" )
			. ( null === $nummern ? '' : '    <consultantNumber>' . $nummern[0] . "</consultantNumber>\n" . '    <clientNumber>' . $nummern[1] . "</clientNumber>\n" )
			. "  </header>\n"
			. "  <content>\n"
			. $documents
			. "  </content>\n"
			. "</archive>\n";
	}

	/**
	 * Die Platzhalter aus Blaupause 5.1 - dieselben Werte wie in `Dateinamen`.
	 */
	private const PLATZHALTER_BERATER = 99999;
	private const PLATZHALTER_MANDANT = 1;

	/**
	 * Die Nummern, wenn beide echt sind und das Schema sie annimmt (Paket 2, Schritt 7.3; LGP-0423-009).
	 *
	 * Beraternummer 1000-9999999, Mandantennummer 1-99999, nicht die Platzhalter 99999/1 - mit denen lehnte DATEV
	 * jedes Paket ab, denn es vergleicht sie mit dem Bestand. Eine allein hilft nicht, also beide oder keine. Derselbe
	 * Gedanke wie `echteNummern()` in `saas/lib/close/belegbilder.ts`.
	 *
	 * @param mixed $berater Die Beraternummer aus den Einstellungen des Laufs.
	 * @param mixed $mandant Die Mandantennummer aus den Einstellungen des Laufs.
	 * @return array{0: int, 1: int}|null
	 */
	public static function echte_nummern( $berater, $mandant ): ?array {
		foreach ( array( $berater, $mandant ) as $nummer ) {
			if ( ! is_int( $nummer ) && ! ( is_string( $nummer ) && ctype_digit( $nummer ) ) ) {
				return null;
			}
		}
		$b = (int) $berater;
		$m = (int) $mandant;
		if ( $b < 1000 || $b > 9999999 || $m < 1 || $m > 99999 ) {
			return null;
		}
		if ( self::PLATZHALTER_BERATER === $b && self::PLATZHALTER_MANDANT === $m ) {
			return null;
		}
		return array( $b, $m );
	}

	/**
	 * Eine Bemerkung, wie das Schema sie annimmt (Typ p10051: 1 bis 255 Zeichen) - Steuerzeichen werden Leerzeichen,
	 * gezaehlt wird nach Zeichen wie im Dienst.
	 *
	 * @param string $text Der Text.
	 */
	private static function bemerkung( string $text ): string {
		return mb_substr( (string) preg_replace( '/[\x00-\x1F\x7F]/', ' ', $text ), 0, 255, 'UTF-8' );
	}

	/**
	 * Die Beschreibung des Pakets im Kopf der `document.xml` - der Shop zuletzt, damit die Kappung ihn trifft und nicht
	 * den Monat.
	 *
	 * @param string $shop   Der Name des Shops.
	 * @param string $period `JJJJ-MM`.
	 * @param int    $lauf   Die Laufnummer.
	 */
	public static function paket_beschreibung( string $shop, string $period, int $lauf ): string {
		$shop = trim( $shop );
		return 'Saldofest: Rechnungsbilder ' . self::monat( $period ) . ', Lauf ' . $lauf . ( '' === $shop ? '' : ' – ' . $shop );
	}

	/**
	 * Die Notiz an einem Beleg (`keywords`): DATEV stellt sie in Belege online am Dokument ein. Sie sagt, aus welchem
	 * Lauf ein Beleg kam - nach einem zweiten Lauf liegen dort sonst zwei gleiche Belege ohne Herkunft.
	 *
	 * @param string $period `JJJJ-MM`.
	 * @param int    $lauf   Die Laufnummer.
	 * @param string $nummer Die Rechnungsnummer.
	 */
	public static function beleg_notiz( string $period, int $lauf, string $nummer ): string {
		return 'Saldofest ' . self::monat( $period ) . ', Lauf ' . $lauf . ', Rechnung ' . $nummer;
	}

	/**
	 * `2026-06` wird `Juni 2026` - aus der einen Monatstabelle des Plugins (`Format`), wie der Dienst aus
	 * `saas/lib/monatsname.ts`.
	 *
	 * @param string $period `JJJJ-MM`.
	 */
	private static function monat( string $period ): string {
		return \Saldofest\Format::month_label( $period );
	}

	/**
	 * Build the flat package ZIP on disk.
	 *
	 * Befund I-4: the images used to arrive as STRINGS - every invoice PDF
	 * of the month in memory at once, and a second copy inside
	 * addFromString(). At the Belegtransfer ceiling of 465 MB that is half a
	 * gigabyte in a PHP process with a 128 MB limit. They arrive as paths
	 * now and ZipArchive streams them from disk; the size check reads the
	 * file system instead of a string length.
	 *
	 * Befund A1-06: the batch itself was the last member still handed over as
	 * a string, so the argument of I-4 applied to it too - one copy in the
	 * caller, a second inside addFromString(). It arrives as a path now and
	 * is streamed like everything else.
	 *
	 * @param string                                                          $zip_path          Target path (created/overwritten).
	 * @param string                                                          $csv_name          EXTF file name inside the ZIP.
	 * @param string                                                          $csv_path          Path of the staged EXTF CSV (CP1252).
	 * @param array<int, array{guid: string, filename: string, path: string}> $images            Invoice images, by path.
	 * @param string                                                          $generating_system Generating system string.
	 * @param string                                                          $header_date       ISO 8601 local date-time.
	 * @param array{beschreibung?: string, berater?: mixed, mandant?: mixed}  $kopf              Beschreibung und Nummern (LGP-0423-009).
	 *
	 * @throws \RuntimeException With a stable code when the ZIP cannot be
	 *                           written ('package_io', 'no_images_available',
	 *                           'zip_extension_missing').
	 * @throws PackageException  Befund P-9-020: mit der ZAHL, an der es lag -
	 *                           'package_too_large', 'package_file_too_large',
	 *                           'package_too_many_files',
	 *                           'package_duplicate_name'. Die Nachricht IST
	 *                           weiterhin der Code; die Einzelheiten reisen
	 *                           daneben.
	 */
	public static function build_zip( string $zip_path, string $csv_name, string $csv_path, array $images, string $generating_system, string $header_date, array $kopf = array() ): void {
		// Befund HP-06, gemessen am amtlichen Schema: `content` verlangt
		// MINDESTENS ein `document`. Ein Paket ohne Bilder waere also eine
		// ZIP, deren document.xml DATEV zurueckweist - und die Regel dagegen
		// stand bis zum 14.09.2026 nur in den AUFRUFERN (`ExportService`
		// fragt `array() !== $images`, der Dienst wirft `no_images_available`).
		// Der Erbauer selbst sagte Ja. Dieselbe Bauart, die dieses Paket
		// schon dreimal gefunden hat: eine Regel an der Tuer, an die jemand
		// gedacht hat, und keine an der Sache.
		// Befund A22a-14, zweite Haelfte: Zwei Bilder mit demselben Namen
		// ergeben EINEN Eintrag in der ZIP, waehrend document.xml zwei GUIDs
		// darauf zeigen laesst. Wer die Namen ueber image_filenames() vergibt,
		// kommt hier nie an - und genau deshalb steht die Pruefung an der
		// Sache statt an der Tuer.
		if ( array() === $images ) {
			throw new \RuntimeException( 'no_images_available' );
		}
		// Befund B-21a: Das Verzeichnis zaehlt beim Byte-Deckel mit. Es
		// entsteht deshalb HIER, vor der Pruefung, und wird unten
		// weiterverwendet - der Dateizaehler rechnet es seit jeher mit
		// (`count( $images ) + 2`), der Byte-Deckel liess es aus.
		$xml = self::document_xml(
			array_map(
				static fn( array $image ): array => array(
					'guid'     => $image['guid'],
					'filename' => $image['filename'],
					'keywords' => (string) ( $image['keywords'] ?? '' ),
				),
				$images
			),
			$generating_system,
			$header_date,
			$kopf
		);
		if ( ! is_readable( $csv_path ) ) {
			throw new \RuntimeException( 'package_io' );
		}
		$bruch = self::limit_breach( $images, (int) filesize( $csv_path ) + strlen( $xml ) );
		if ( null !== $bruch ) {
			// `package_io` ist kein Grenzfall, sondern eine unlesbare Datei -
			// und die traegt seit jeher den nackten Laufzeitfehler.
			if ( 'package_io' === $bruch['code'] ) {
				throw new \RuntimeException( 'package_io' );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- neither argument is display copy: the first is the typed code that PackageException keeps verbatim (its getMessage() IS the code, compared with === and mapped to escaped German by ExportActions::message_for), the second is an ARRAY of numbers - esc_html() on it would be a TypeError, not an escape.
			throw new PackageException( (string) $bruch['code'], (array) $bruch['detail'] );
		}
		// LGP-0208-016 (Paket 2, Schritt 7.3): Die 20 MB je Einzeldatei gelten fuer JEDE Datei im ZIP - auch fuer den
		// Buchungsstapel, der darin liegt. Geprueft wurden nur die Bilder; ein Monat mit sehr vielen Zeilen ergab ein
		// Paket, das DATEV nach seinen eigenen Regeln nicht annimmt. Der Stapel wird dann ohne Beleglinks geschrieben
		// (F-P14) wie bei jeder anderen Grenze. Der Dienst legt ihn in diesem Fall neben die Teile.
		$stapel_bytes = (int) filesize( $csv_path );
		if ( $stapel_bytes > self::MAX_FILE_BYTES ) {
			$detail = array(
				'name'   => $csv_name,
				'bytes'  => $stapel_bytes,
				'grenze' => self::MAX_FILE_BYTES,
			);
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the same two arguments as above: the typed code PackageException keeps verbatim, and an array of details that reaches the event log, never a screen.
			throw new PackageException( 'package_file_too_large', $detail );
		}

		// Befund C8-8, zweite Haelfte: Ohne die Zip-Erweiterung wirft `new
		// \ZipArchive()` einen `\Error` ("Class not found"), und der einzige
		// Fang in ExportActions nimmt nur \RuntimeException und ExtfException.
		// Der Export brach damit MITTEN IM LAUF ab - nach dem CSV-Teil, mit
		// einer weissen Seite statt einer Meldung.
		//
		// Ein getippter Fehlercode statt eines Absturzes: Die Meldung dazu
		// steht in ExportService::package_failed_hint() und nennt die
		// Erweiterung beim Namen, wie es das readme zusagt (Paket 3,
		// LGP-0223-011: hier stand ExportActions::message_for(), wohin der
		// Code nie kam).
		if ( ! self::zip_vorhanden() ) {
			throw new \RuntimeException( 'zip_extension_missing' );
		}
		$zip    = new \ZipArchive();
		$opened = $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
		if ( true !== $opened ) {
			throw new \RuntimeException( 'package_io' );
		}
		if ( ! $zip->addFile( $csv_path, $csv_name ) ) {
			$zip->close();
			throw new \RuntimeException( 'package_io' );
		}
		// Befund A22a-14: Jeder andere Schreibvorgang in dieser Methode wird
		// auf seinen Rueckgabewert geprueft - die CSV, jedes Bild, das
		// Schliessen. Nur dieser nicht. Und document.xml ist genau die Datei,
		// ohne die DATEV die Bilder KEINER Buchung zuordnen kann: Der eine
		// ungepruefte Schreibvorgang war der tragende.
		$geschrieben = $zip->addFromString( 'document.xml', $xml );
		if ( ! $geschrieben ) {
			$zip->close();
			throw new \RuntimeException( 'package_io' );
		}
		foreach ( $images as $image ) {
			/*
			 * Paket 4 (LGP-0226-020): Die Rechnungsbilder werden GESPEICHERT, nicht gepackt. Eine PDF ist schon
			 * komprimiert; libzip packte sie mit Deflate ein zweites Mal - Rechenzeit fuer ein Prozent, im Lauf mit dem
			 * groessten Paket. Buchungsstapel und document.xml sind Text und bleiben gepackt.
			 */
			if ( ! $zip->addFile( $image['path'], $image['filename'] ) || ! $zip->setCompressionName( $image['filename'], \ZipArchive::CM_STORE ) ) {
				// Befund G9-25 / B-19: Von den vier Fehlerwegen hinter dem
				// Oeffnen schlossen drei das Archiv, dieser nicht. Zu sehen
				// war davon nichts - der Aufrufer loescht die .tmp im catch,
				// und PHP schliesst das Objekt beim Abraeumen. Es ist die
				// Art Zeile, die beim naechsten Umbau falsch abgeschrieben
				// wird, und deshalb prueft BelegbildPaketTest jetzt die
				// Regel statt die Zeile.
				$zip->close();
				throw new \RuntimeException( 'package_io' );
			}
		}
		if ( true !== $zip->close() ) {
			throw new \RuntimeException( 'package_io' );
		}
	}

	/**
	 * Die drei Grenzen - bevor irgendetwas gebaut ist (Befund B-18).
	 *
	 * BIS ZUM 21.09.2026 FIELEN SIE ERST BEIM ZUSCHLAGEN. `build_zip()` prueft
	 * Doppelnamen, Dateizahl und Bytes - **nachdem** `ExportService` den
	 * kompletten Buchungsstapel gebaut, geschrieben und mit GUIDs versehen
	 * hat. Schlaegt die Pruefung fehl, wird der ganze Stapel ein **zweites
	 * Mal** geschrieben, diesmal ohne GUIDs.
	 *
	 * Der Haendler wartete dafuer den vollen Export ab - bei 1.000
	 * Bestellungen laut Budget 8.2 bis zu zehn Sekunden plus zwanzig fuer das
	 * Paket -, bekam danach die Meldung, und der Stapel wurde neu geschrieben.
	 * Bei einem Monat ueber der Grenze **jedes Mal**.
	 *
	 * Die Groesse steht aber fest, sobald die Bildpfade feststehen - rund
	 * hundert Zeilen frueher, und dort kostet die Auskunft eine Schleife ueber
	 * `filesize()`. `build_zip()` behaelt seine Pruefung: Sie ist die Regel an
	 * der SACHE, und die bleibt (derselbe Grund, aus dem `no_images_available`
	 * und `package_duplicate_name` dort stehen).
	 *
	 * Ein Lauf OHNE Bilder ist hier keine Grenzverletzung, sondern ein Monat
	 * ohne ausgestellte Rechnungen - `no_images_available` gehoert an die Tuer
	 * des Bauers, nicht in eine Vorschau.
	 *
	 * @param array<int, array{guid: string, filename: string, path: string}> $images Die Bilder des Laufs.
	 * @param int|null                                                        $max_file  Abweichende Einzeldatei-Grenze (nur fuer Proben).
	 * @param int|null                                                        $max_total Abweichende Gesamtgrenze (nur fuer Proben).
	 * @return string|null Der Fehlercode, oder null - dann traegt das Paket.
	 */
	public static function limits_finding( array $images, ?int $max_file = null, ?int $max_total = null ): ?string {
		$bruch = self::limits_breach( $images, $max_file, $max_total );
		return null === $bruch ? null : (string) $bruch['code'];
	}

	/**
	 * Dieselbe Vorabpruefung, aber mit dem, was sie weiss (Befund P-8-035).
	 *
	 * `limits_finding()` gab nur den Code zurueck - und damit verschwand
	 * genau die Angabe, die der Haendler braucht: WELCHE Rechnung zu gross
	 * ist. Die Regel darunter kennt sie seit P-9-020 (`name`, `bytes`,
	 * `grenze`), `PackageException` traegt sie, und gelesen wurde sie in
	 * `plugin/src` nirgends. Seit B-18 faellt eine Grenze fast immer HIER
	 * und nicht mehr in `build_zip()` - also war die Angabe auf dem einen
	 * Weg, den es noch gibt, gar nicht mehr zu bekommen.
	 *
	 * Der Dienst reicht dieselbe Angabe laengst weiter
	 * (`BelegbilderError( 'package_file_too_large', [image.invoice_number] )`
	 * in `saas/lib/close/belegbilder.ts`). Zwei Spuren, eine Gestalt.
	 *
	 * @param array<int, array{guid: string, filename: string, path: string}> $images    Die Bilder des Laufs.
	 * @param int|null                                                        $max_file  Abweichende Einzeldatei-Grenze (nur fuer Proben).
	 * @param int|null                                                        $max_total Abweichende Gesamtgrenze (nur fuer Proben).
	 * @return array{code: string, detail: array<string, mixed>}|null Der Bruch samt Einzelheiten, oder null.
	 */
	public static function limits_breach( array $images, ?int $max_file = null, ?int $max_total = null ): ?array {
		if ( array() === $images ) {
			return null;
		}
		// Die CSV ist hier noch nicht geschrieben; das Verzeichnis laesst sich
		// aber bereits erzeugen, und sein Beitrag zum Deckel ist genau der,
		// den `build_zip()` spaeter zaehlt. Was fehlt, ist allein die CSV -
		// ein Buchungsstapel von 1.000 Bestellungen misst rund ein Megabyte
		// gegen 476.
		$xml = self::document_xml(
			array_map(
				static fn( array $image ): array => array(
					'guid'     => (string) ( $image['guid'] ?? '' ),
					'filename' => (string) ( $image['filename'] ?? '' ),
					'keywords' => (string) ( $image['keywords'] ?? '' ),
				),
				$images
			),
			'Saldofest',
			'2000-01-01T00:00:00'
		);
		return self::limit_breach( $images, strlen( $xml ), $max_file, $max_total );
	}

	/**
	 * Die Regel selbst - einmal geschrieben, von beiden Pruefern gerufen.
	 *
	 * Sie GIBT den Bruch zurueck, statt ihn zu werfen. Der Grund ist nicht
	 * Geschmack: Der eine Rufer will werfen (`build_zip()`, die Regel an der
	 * Sache), der andere will antworten (`limits_finding()`, die Vorschau).
	 * Ein `try`/`catch` in der Vorschau waere ein stiller Fang gewesen - und
	 * `PromisesTest` verbietet den zu Recht, weil niemand von aussen sieht,
	 * ob ein Fang spricht oder schweigt.
	 *
	 * @param array<int, array{guid: string, filename: string, path: string}> $images    Die Bilder des Laufs.
	 * @param int                                                             $extra     Bytes, die nicht aus den Bildern kommen (CSV, document.xml).
	 * @param int|null                                                        $max_file  Abweichende Einzeldatei-Grenze (nur fuer Proben).
	 * @param int|null                                                        $max_total Abweichende Gesamtgrenze (nur fuer Proben).
	 * @return array{code: string, detail: array<string, mixed>}|null Der Bruch, oder null.
	 */
	private static function limit_breach( array $images, int $extra, ?int $max_file = null, ?int $max_total = null ): ?array {
		$file_limit  = null === $max_file ? self::MAX_FILE_BYTES : $max_file;
		$total_limit = null === $max_total ? self::MAX_TOTAL_BYTES : $max_total;

		/*
		 * Paket 4 (LGP-0226-023): Ohne die Zip-Erweiterung entsteht kein Paket - und das steht fest, bevor irgendetwas
		 * gebaut ist. Die Frage stand erst in `build_zip()`, NACH dem ganzen Buchungsstapel mit GUIDs; der wurde dann ein
		 * zweites Mal geschrieben, ohne. Als erster Bruch der Vorabpruefung entstehen die Zeilen gleich ohne GUIDs, und
		 * der Satz an der Tuer nennt die Erweiterung (`ExportService::package_failed_hint()`). `build_zip()` behaelt die
		 * Pruefung an der Sache.
		 */
		if ( ! self::zip_vorhanden() ) {
			return array(
				'code'   => 'zip_extension_missing',
				'detail' => array(),
			);
		}

		// Befund A22a-14, zweite Haelfte: Zwei Bilder mit demselben Namen
		// ergeben EINEN Eintrag in der ZIP, waehrend document.xml zwei GUIDs
		// darauf zeigen laesst.
		$gesehen = array();
		foreach ( $images as $bild ) {
			$schluessel = strtolower( (string) ( $bild['filename'] ?? '' ) );
			if ( isset( $gesehen[ $schluessel ] ) ) {
				return array(
					'code'   => 'package_duplicate_name',
					'detail' => array( 'name' => (string) ( $bild['filename'] ?? '' ) ),
				);
			}
			$gesehen[ $schluessel ] = true;
		}
		// Belegtransfer limits (frozen rules, Dok. 1005516).
		if ( count( $images ) + 2 > self::MAX_FILES ) {
			return array(
				'code'   => 'package_too_many_files',
				'detail' => array(
					'anzahl' => count( $images ),
					'grenze' => self::MAX_FILES - 2,
				),
			);
		}

		/*
		 * Paket 4 (LGP-2331-001): ALLE zu grossen Dateien, nicht die erste. Die Pruefung brach beim ersten Treffer ab;
		 * ein Haendler mit drei gescannten Rechnungen ueber 20 MB erfuhr von einer, behob sie und lief in die zweite. Der
		 * Dienst nennt laengst alle. `name`, `bytes` und `grenze` bleiben die der ersten, wie bisher gelesen; `dateien`
		 * traegt jede mit Name und Groesse.
		 */
		$total    = $extra;
		$zu_gross = array();
		foreach ( $images as $image ) {
			$size = is_readable( $image['path'] ) ? (int) filesize( $image['path'] ) : -1;
			if ( $size < 0 ) {
				return array(
					'code'   => 'package_io',
					'detail' => array( 'name' => (string) ( $image['filename'] ?? basename( (string) $image['path'] ) ) ),
				);
			}
			if ( $size > $file_limit ) {
				$zu_gross[] = array(
					'name'  => (string) ( $image['filename'] ?? basename( (string) $image['path'] ) ),
					'bytes' => $size,
				);
			}
			$total += $size;
		}
		if ( array() !== $zu_gross ) {
			return array(
				'code'   => 'package_file_too_large',
				'detail' => array(
					'name'    => $zu_gross[0]['name'],
					'bytes'   => $zu_gross[0]['bytes'],
					'grenze'  => $file_limit,
					'dateien' => $zu_gross,
				),
			);
		}
		if ( $total > $total_limit ) {
			return array(
				'code'   => 'package_too_large',
				'detail' => array(
					'bytes'  => $total,
					'grenze' => $total_limit,
					'anzahl' => count( $images ),
				),
			);
		}
		return null;
	}

	/**
	 * Ob die Zip-Erweiterung geladen ist (Paket 4, LGP-0226-023).
	 */
	private static function zip_vorhanden(): bool {
		self::$zip_vorhanden ??= class_exists( '\ZipArchive' );
		return self::$zip_vorhanden;
	}

	/**
	 * File name of an invoice image inside the package: cleaned invoice
	 * number plus .pdf (flat, no folder).
	 *
	 * Diese Abbildung ist NICHT injektiv - siehe image_filenames(). Sie
	 * allein darf ein Paket nicht benennen.
	 *
	 * DER EMPFAENGER IST WINDOWS (Befund G9-26). Das Paket wird von einer
	 * Kanzlei entpackt, und dort ist ein Dateiname mehr als eine Zeichenkette:
	 * `CON.pdf` ist ein Geraet, ein fuehrender Punkt versteckt die Datei, ein
	 * abschliessender faellt weg, und der Pfad endet bei 260 Zeichen. Die drei
	 * Regeln unten heilen genau das - und zwar an der SACHE, nicht an der Tuer:
	 * jeder, der einen Namen fuer ein Belegbild braucht, bekommt ihn hier. Der
	 * Sync-Upload (`WireImages::filename()`) holt ihn seit Befund B-22 ebenso
	 * hier, damit dasselbe Bild auf beiden Wegen gleich heisst.
	 *
	 * Die eingefrorene Fallsammlung `fixtures/datev/belegbild-dateinamen.json`
	 * fuehrt die drei Regeln seit P-10-037 als Saetze 2 bis 4, mit eigenen
	 * Faellen, und der Dienst (`saas/lib/close/belegbilder.ts`) wendet sie in
	 * derselben Reihenfolge an. Beide Spuren fahren dieselbe Sammlung; bis zum
	 * 23.09.2026 kannten weder sie noch der Dienst die Regeln, und dieselbe
	 * Rechnung hiess auf den beiden Wegen verschieden.
	 *
	 * @param string $invoice_number Invoice number.
	 */
	public static function image_filename( string $invoice_number ): string {
		/*
		 * BEFUND B-23c: EIN ZEICHEN, EIN STRICH - NICHT EIN BYTE, EIN STRICH.
		 *
		 * Hier stand dieselbe Zeile ohne `/u`, also byteweise: `ü` ist in
		 * UTF-8 zwei Bytes und wurde zu ZWEI Strichen -
		 * `Rechnung-f--r-M--ller.pdf`. Der Dienst
		 * (`saas/lib/close/belegbilder.ts`) arbeitet auf einer
		 * JavaScript-Zeichenkette und damit zeichenweise; dieselbe
		 * Rechnungsnummer ergab auf den beiden Wegen VERSCHIEDENE Dateinamen -
		 * genau die Art Abweichung, gegen die es die gemeinsame Fixture gibt.
		 *
		 * Entschieden ist „ein Strich je Zeichen": Das ist, was ein Mensch
		 * erwartet, und es ist die Antwort, die der Dienst ohnehin gibt.
		 *
		 * Der Rueckfall ist kein Zierrat: Mit `/u` gibt `preg_replace()` bei
		 * ungueltigem UTF-8 `null` zurueck, und `(string) null` waere ein
		 * leerer Name. Eine Rechnungsnummer kommt aus der Datenbank; dass sie
		 * gueltiges UTF-8 IST, ist eine Annahme, keine Zusicherung.
		 */
		// Paket 2, Schritt 7.3 (LGP-0208-009): zuerst die Umschrift wie bei den Shopnamen - 'Ärger-1' wird 'Aerger-1', nicht
		// '-rger-1'.
		$umschrift = \Saldofest\Export\Dateinamen::umschrift( $invoice_number );
		$clean     = preg_replace( '/[^A-Za-z0-9._-]/u', '-', $umschrift );
		if ( null === $clean ) {
			$clean = (string) preg_replace( '/[^A-Za-z0-9._-]/', '-', $umschrift );
		}
		// Befund G9-26: Ein fuehrender Punkt versteckt die Datei auf jedem
		// Unix-Rechner, und ein abschliessender ergaebe mit der Endung zwei
		// Punkte ('RE-1..pdf') - einen Namen, den niemand so schreibt und
		// niemand wiederfindet. Ein Name aus lauter Punkten ('...pdf') ist gar
		// keiner.
		$clean = trim( $clean, '.' );
		$clean = self::gekappt( $clean );
		// Geprueft wird der Geraetename am GETRIMMTEN Namen: '.NUL' wird erst
		// durch das Entfernen des Randpunkts zu 'NUL'. Ob vor oder nach der
		// ersten Kappung, ist gleich - sie kuerzt nur hinten, der Stamm vor dem
		// ersten Punkt bleibt. Hier stand, erst die Kappung mache aus einer
		// langen Nummer einen Geraetestamm; gemessen an 20.901 Zufallsnummern
		// stimmte das nie (P-10-037). Was zaehlt, sind das Trimmen davor und
		// die zweite Kappung danach: Der Unterstrich darf die 80 Zeichen nicht
		// ueberschreiten.
		$stamm = explode( '.', $clean )[0];
		if ( 1 === preg_match( self::WINDOWS_GERAET, $stamm ) ) {
			// Ein Unterstrich statt einer Umbenennung: Die Rechnung bleibt am
			// Namen erkennbar, und die Kanzlei sieht, dass etwas angehaengt
			// wurde - nicht, dass etwas fehlt.
			$clean = self::gekappt( $stamm . '_' . substr( $clean, strlen( $stamm ) ) );
		}
		// Eine Nummer ganz ohne erlaubte Zeichen ergaebe '.pdf' - ein Name,
		// den ein Empfaenger nicht zuordnen kann.
		return ( '' === $clean ? 'beleg' : $clean ) . '.pdf';
	}

	/**
	 * Der Grundname, auf MAX_BASENAME gekuerzt - und nie mit einem Punkt am
	 * Ende, den die Kuerzung selbst freigelegt haben koennte.
	 *
	 * @param string $name Grundname ohne Endung.
	 * @param int    $max  Hoechstlaenge; kleiner, wenn ein Zusatz wie `-2` noch hineinpassen muss (LGP-0208-009).
	 */
	private static function gekappt( string $name, int $max = self::MAX_BASENAME ): string {
		if ( strlen( $name ) <= $max ) {
			return $name;
		}
		return rtrim( substr( $name, 0, $max ), '.' );
	}

	/**
	 * Die Dateinamen des GANZEN Pakets (Befund A22a-14).
	 *
	 * Die Einzelregel image_filename() ersetzt jedes Zeichen ausserhalb [A-Za-z0-9._-]
	 * durch '-'. Damit ergeben 'RE 2026/1', 'RE-2026-1' und 'RE+2026#1'
	 * DENSELBEN Namen - gemessen am 15.09.2026: fuenf verschiedene
	 * Rechnungsnummern, drei Dateinamen. Der Schraegstrich ist in
	 * deutschen Rechnungsnummern die Regel, nicht die Ausnahme.
	 *
	 * Was daraus folgt, ist kein Schoenheitsfehler: Im ZIP bleibt ein
	 * Eintrag uebrig, document.xml verweist mit MEHREREN GUIDs auf
	 * dieselbe Datei, und in DATEV haengt ein Belegbild an der falschen
	 * Buchung - oder fehlt.
	 *
	 * Ein Zusammenfall zeigt sich nur an der MENGE. Deshalb werden die
	 * Namen ueber den ganzen Stapel vergeben, in der Reihenfolge, in der der
	 * Aufrufer die Bilder uebergibt (LGP-0208-009). Verglichen wird OHNE
	 * Ruecksicht auf Gross-/Kleinschreibung: Der Empfaenger entpackt die ZIP
	 * unter Windows.
	 *
	 * Die Regel steht in fixtures/datev/belegbild-dateinamen.json und gilt
	 * wortgleich im Dienst (saas/lib/close/belegbilder.ts, benenne()).
	 *
	 * @param string[] $invoice_numbers Rechnungsnummern in Stapelreihenfolge.
	 * @return string[] Dateinamen in derselben Reihenfolge.
	 */
	public static function image_filenames( array $invoice_numbers ): array {
		$vergeben = array();
		$namen    = array();
		foreach ( $invoice_numbers as $nummer ) {
			$basis   = self::image_filename( (string) $nummer );
			$stamm   = substr( $basis, 0, -4 );
			$name    = $basis;
			$zaehler = 1;
			while ( isset( $vergeben[ strtolower( $name ) ] ) ) {
				++$zaehler;
				// LGP-0208-009: Der Zusatz zaehlt in die 80 Zeichen - vorher hing er NACH der Kappung und machte 82 daraus.
				$zusatz = '-' . $zaehler;
				$name   = self::gekappt( $stamm, self::MAX_BASENAME - strlen( $zusatz ) ) . $zusatz . '.pdf';
			}
			$vergeben[ strtolower( $name ) ] = true;
			$namen[]                         = $name;
		}
		return $namen;
	}
}
