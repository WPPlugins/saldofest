<?php
/**
 * Capability-checked file delivery (Blaupause 7.7): files are never served
 * by URL. This is the door for exports and their packages; invoices, the
 * reconciliation batch, the buyer's link and mail attachments have doors of
 * their own, each with its own check (Paket 3, LGP-0224-011: hier stand
 * „only through this endpoint“).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

use Saldofest\Admin\Guard;
use Saldofest\Export\ExportsRepo;
use Saldofest\Export\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Streams stored export files to authorized users.
 */
final class Download {

	/**
	 * The Content-Type of a booking batch (DECISIONS [117], Befund A1-13).
	 *
	 * NOT `text/csv`. The file is CP1252, because that is how DATEV reads it
	 * (5.2), and a browser that RENDERS it instead of saving it puts the
	 * merchant one "Speichern unter" away from a UTF-8 file that DATEV
	 * refuses. `Content-Disposition: attachment` is enough by the
	 * specification and was not enough in practice - WebKit on Linux showed
	 * the CSV in the page, in CI, on 03.09.2026. A type that CANNOT be
	 * rendered leaves the browser no decision. The character set is not lost
	 * with it: it belongs to the file, not to the response.
	 *
	 * [117] fixed this in the service and named the plugin nowhere. Both
	 * places that hand a batch to a browser use this constant.
	 */
	public const CSV_CONTENT_TYPE = 'application/octet-stream';

	/**
	 * Die Namensangaben einer `Content-Disposition`-Kopfzeile (RFC 6266),
	 * rein und ohne WordPress (Befund A09-09).
	 *
	 * Die Admin-Tür baute ihren Dateinamen aus der RECHNUNGSNUMMER und
	 * ersetzte darin nur `/` und `\`. Das Nummernmuster gehört dem Händler
	 * (5.9.2). Ein Anführungszeichen darin beendete den Wert mitten in der
	 * Kopfzeile, und was danach kam, las der Browser als weitere Angaben —
	 * aus „Rechnung" wurde ein Dateiname, den niemand gewollt hat. Die
	 * Kundentür machte es seit jeher richtig; die Admin-Tür nicht.
	 *
	 * Deshalb steht die Regel hier, hinter allen Türen: Wer eine Kopfzeile
	 * baut, kann sie nicht mehr zerbrechen.
	 *
	 * Zwei Angaben, wie es die Vorschrift vorsieht:
	 *
	 * * `filename="…"` — reines ASCII, für jeden Browser lesbar.
	 * * `filename*=UTF-8''…` — nur, wenn der Name mehr kann als ASCII;
	 *   dann sieht die Kundin „Rechnung-Müller.pdf" statt
	 *   „Rechnung-M_ller.pdf".
	 *
	 * Steuerzeichen fallen vorher weg: Ein Zeilenumbruch in einem
	 * Dateinamen wäre eine zweite Kopfzeile.
	 *
	 * @param string $file_name Gewünschter Dateiname.
	 */
	public static function disposition_params( string $file_name ): string {
		$clean = (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $file_name );
		$ascii = trim( (string) preg_replace( '/[^A-Za-z0-9._-]+/', '_', $clean ), '_' );
		if ( '' === $ascii ) {
			// Ein Name, von dem nichts übrig bleibt, ist kein Name.
			$ascii = 'datei';
		}
		$params = 'filename="' . $ascii . '"';
		if ( $clean !== $ascii && '' !== $clean && mb_check_encoding( $clean, 'UTF-8' ) ) {
			$params .= "; filename*=UTF-8''" . rawurlencode( $clean );
		}
		return $params;
	}

	/**
	 * Open a byte stream: discard every output buffer, then the headers
	 * (Befund 6-23).
	 *
	 * Five places in this plugin hand bytes to a browser, and not one of
	 * them emptied the output buffers first. Anything another plugin, a
	 * theme or a stray warning had already written sits IN FRONT of the
	 * bytes - and a CSV with a warning glued to its first line is not a
	 * CSV any more, a PDF with one is not a PDF, and the merchant sees a
	 * file DATEV refuses without any hint why. WordPress' own file
	 * endpoints do exactly this; the plugin simply did not.
	 *
	 * @param string      $mime      Content type.
	 * @param string|null $file_name Attachment name, or null for inline.
	 * @param int|null    $length    Content length in bytes, when known.
	 */
	public static function begin_stream( string $mime, ?string $file_name = null, ?int $length = null ): void {
		while ( ob_get_level() > 0 ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a buffer opened with a callback refuses to be cleaned; the throw-away is the point.
			if ( ! @ob_end_clean() ) {
				break;
			}
		}
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		if ( null !== $file_name ) {
			header( 'Content-Disposition: attachment; ' . self::disposition_params( $file_name ) );
		}
		if ( null !== $length ) {
			header( 'Content-Length: ' . (string) $length );
		}
	}

	/**
	 * Hook the download endpoint.
	 */
	public static function register(): void {
		Guard::post( 'saldofest_download', array( self::class, 'handle' ), 'export' );
		// Paket 3 (LGP-0423-011): ein Download je Jahr, mit Uebersicht fuer die Kanzlei.
		\Saldofest\Archiv\Jahrespaket::register();
	}

	/**
	 * Validate nonce + capability, then stream the requested file.
	 */
	public static function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- die Nonce haengt an genau diesen Werten und wird gleich darunter geprueft.
		$id    = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$kind  = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
		$datei = isset( $_GET['datei'] ) ? basename( sanitize_text_field( wp_unslash( (string) $_GET['datei'] ) ) ) : '';
		// phpcs:enable
		check_admin_referer( self::nonce_aktion( $kind, 'datei' === $kind ? $datei : (string) $id ) );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'download' );
		}
		if ( 'datei' === $kind ) {
			self::waise( $datei );
		}

		$row = ExportsRepo::find( $id );
		if ( null === $row ) {
			Fehlerseite::satz( self::fehlt_satz( $kind ), '', 404 );
		}

		// Paket 3, LGP-6004-021: der Name, den die Datei beim Export bekam - nicht einer aus den Einstellungen von heute.
		[ $year, $month ] = explode( '-', (string) $row['period'] );
		if ( 'companion' === $kind ) {
			$path      = (string) $row['companion_path'];
			$file_name = \Saldofest\Export\Dateinamen::ausgeliefert( $path, \Saldofest\Export\Dateinamen::blatt( $year, $month, (int) $row['run_number'] ) );
			$mime      = 'application/pdf';
		} elseif ( 'package' === $kind ) {
			$path      = (string) ( $row['package_path'] ?? '' );
			$file_name = \Saldofest\Export\Dateinamen::ausgeliefert( $path, \Saldofest\Export\Dateinamen::paket( $year, $month, (int) $row['run_number'] ) );
			$mime      = 'application/zip';
		} else {
			$path      = (string) $row['file_path'];
			$file_name = \Saldofest\Export\Dateinamen::ausgeliefert( $path, \Saldofest\Export\Dateinamen::stapel( $year, $month, (int) $row['run_number'] ) );
			$mime      = self::CSV_CONTENT_TYPE;
		}

		// Befund A11-01: Hier stand `is_readable( $path )` auf einem Wert,
		// der woertlich aus der Datenbank kam. Dass er heute serverseitig
		// entsteht, ist richtig - und trotzdem die falsche Begruendung: Eine
		// Dateituer, die ihren Stamm nicht prueft, haengt an der
		// Unversehrtheit einer Datenbankspalte.
		$real = Storage::open( $path );
		if ( null === $real ) {
			// Befund 6-23: a run without a Belegbilder package is not a run
			// whose file was lost. The old sentence sent the merchant to
			// repeat an export that would produce the same nothing - the
			// package is missing because the month had no invoices, or
			// because F-P14 said so at the time, and "erneut erstellen"
			// changes neither.
			if ( 'package' === $kind && '' === $path ) {
				Fehlerseite::satz( __( 'Für diesen Lauf gibt es kein Belegbilder-Paket. Entweder lagen im Monat keine ausgestellten Rechnungen vor, oder das Paket ließ sich beim Lauf nicht bauen — das Begleitblatt sagt es. Der Buchungsstapel ist davon unberührt und vollständig.', 'saldofest' ), '', 404 );
			}
			// Paket 4 (LGP-0298-019): Das Paket eines ueberholten Laufs ist nicht verloren, sondern geraeumt - der Satz sagt es.
			$geraeumt = 'package' === $kind ? \Saldofest\Export\StorageSweep::paket_entfernt_satz( $id ) : null;
			if ( null !== $geraeumt ) {
				Fehlerseite::satz( $geraeumt, '', 410 );
			}
			Log::error( 'download_missing', 'Export file missing on disk.', array( 'id' => $id ) );
			// Paket 3, LGP-5151-012: Hier stand der Rat, den Export neu zu erstellen - der erzeugt einen ANDEREN Stapel
			// mit neuer Nummer, waehrend die Kanzlei nach DIESER Datei fragt. Und die Seite hatte keinen Rueckweg.
			Fehlerseite::satz( __( 'Die Datei liegt nicht mehr auf dem Server. Der Lauf steht weiter in der Liste, seine Datei nicht mehr – etwa nach einem Umzug ohne den Upload-Ordner. Ein neuer Export stellt sie nicht wieder her: Er wird ein neuer Lauf mit neuer Nummer. Spielen Sie die Sicherung des Upload-Ordners zurück, oder fragen Sie Ihre Kanzlei, ob ihr die Datei noch vorliegt.', 'saldofest' ), '', 410 );
		}

		self::begin_stream( $mime, $file_name, (int) filesize( $real ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a file that Storage::open() proved to lie inside the archive.
		readfile( $real );
		exit;
	}

	/**
	 * Eine Datei im Exportordner, die keine Zeile der Liste kennt (Paket 3, LGP-0422-014).
	 *
	 * Nach einer zurueckgespielten Datenbanksicherung liegt ein Lauf nur noch als Datei da - und die Kanzlei hat ihn. Der
	 * Haendler braucht ihn, um mit ihr abzugleichen, welcher Stapel gebucht ist. Ausgeliefert wird nur ein Name, den
	 * `Waisen::finden()` selbst nennt; jeder andere bekommt dieselbe Seite wie ein unbekannter Lauf.
	 *
	 * @param string $name Der Dateiname aus der Anfrage.
	 */
	private static function waise( string $name ): void {
		$real = \Saldofest\Archiv\Waisen::pfad( $name );
		if ( null === $real ) {
			Fehlerseite::satz( __( 'Diese Datei liegt nicht mehr im Exportordner, oder sie gehört zu einem Lauf der Liste – dann laden Sie sie dort herunter. Die übrigen Buchungsstapel stehen im Bereich „Export“ unter „Frühere Exporte“.', 'saldofest' ), '', 404 );
		}
		$mime = self::CSV_CONTENT_TYPE;
		if ( str_ends_with( $name, '.pdf' ) ) {
			$mime = 'application/pdf';
		} elseif ( str_ends_with( $name, '.zip' ) ) {
			$mime = 'application/zip';
		}
		self::begin_stream( $mime, \Saldofest\Export\Dateinamen::ausgeliefert( $name, $name ), (int) filesize( (string) $real ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a file that Storage::open() proved to lie inside the archive.
		readfile( (string) $real );
		exit;
	}

	/**
	 * Die Adresse des Downloads einer Datei ohne Lauf, mit Einmal-Token (Paket 3, LGP-0422-014).
	 *
	 * @param string $name Dateiname im Exportordner.
	 */
	public static function waisen_url( string $name ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=saldofest_download&kind=datei&datei=' . rawurlencode( $name ) ),
			self::nonce_aktion( 'datei', $name )
		);
	}

	/**
	 * Die Nonce eines Downloads - je Lauf und Art, je Datei (Paket 4, LGP-6005-011).
	 *
	 * Eine Nonce fuer alle Downloads hiess: Wer einen Link sah (Verlauf, Weiterleitung, Bildschirmfoto), hatte die
	 * Nonce jedes anderen Stapels derselben Sitzung - nur die Kennung in der Adresse war zu tauschen. Die Rechnungstueren
	 * binden ihre Nonce seit Paket 4 an die Rechnung; die Export-Tuer zieht nach.
	 *
	 * @param string $kind Art (`csv`, `companion`, `package`, `datei`).
	 * @param string $was  Kennung des Laufs oder Name der Datei.
	 */
	public static function nonce_aktion( string $kind, string $was ): string {
		return 'saldofest_download_' . $kind . '_' . $was;
	}

	/**
	 * The answer to a run id the shop does not know - per kind of file, with
	 * the real cause: a run that is gone from this shop, usually after a
	 * backup was restored. A reload of the page is not a cause.
	 *
	 * @param string $kind csv, companion or package.
	 */
	public static function fehlt_satz( string $kind ): string {
		if ( 'companion' === $kind ) {
			return __( 'Zu dieser Kennung gibt es in diesem Shop kein Begleitblatt – etwa nach dem Zurückspielen einer Sicherung. Die übrigen Läufe stehen im Bereich „Export“ unter „Frühere Exporte“.', 'saldofest' );
		}
		if ( 'package' === $kind ) {
			return __( 'Zu dieser Kennung gibt es in diesem Shop kein Belegbilder-Paket – etwa nach dem Zurückspielen einer Sicherung. Die übrigen Läufe stehen im Bereich „Export“ unter „Frühere Exporte“.', 'saldofest' );
		}
		return __( 'Zu dieser Kennung gibt es in diesem Shop keinen Buchungsstapel – etwa nach dem Zurückspielen einer Sicherung. Die übrigen Läufe stehen im Bereich „Export“ unter „Frühere Exporte“.', 'saldofest' );
	}
}
