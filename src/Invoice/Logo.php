<?php
/**
 * Das Logo des Händlers auf der Rechnung (Paket 4, LGP-0295-010, LGP-0326-005).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Export\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Jede Saldofest-Rechnung sah gleich aus: Text, Linien, kein Zeichen des Absenders. Jedes Rechnungs-Plugin, von dem ein
 * Händler wechselt, kann ein Logo. Jetzt kann es Saldofest auch - oben rechts im Briefkopf, höchstens 60 × 20 mm.
 *
 * Das hochgeladene Bild wird nicht so eingebettet, wie es kommt (LGP-0326-005). FPDF bettet ohne Farbumwandlung ein:
 * Ein CMYK-JPEG stünde als DeviceCMYK in einer Datei, deren PDF/A-Ausgabebedingung sRGB ist (veraPDF 6.2.4.3), und ein
 * PNG mit 16 Bit oder Zeilensprung ließe die Rechnung gar nicht entstehen. Deshalb rechnet `aufbereiten()` jedes Bild
 * einmal beim Hochladen über den Bildbearbeiter von WordPress in ein PNG um - RGB, 8 Bit, ohne Zeilensprung, höchstens
 * 800 × 400 Pixel - und `pruefen()` liest danach den Kopf der fertigen Datei: Was dort nicht steht, wird nicht
 * gespeichert. So kostet das Logo jede Rechnung ein paar Kilobyte, nicht die Megabytes eines Fotos (Belegbilder-Paket,
 * LGP-0425-010).
 *
 * Die Datei liegt unter `uploads/saldofest/logo/` mit einem neuen Namen je Hochladen. Eine Rechnung merkt sich den
 * Namen in ihren Daten (`OrderInvoiceData`); ein späteres Logo ändert keine ausgestellte Rechnung.
 */
final class Logo {

	/** Der Ordner unter dem Ablagestamm. */
	public const ORDNER = 'logo';

	/** Größer nimmt das Formular nicht an. */
	public const MAX_BYTES = 5 * 1024 * 1024;

	/** Größer wird nicht gespeichert - bei 60 mm Breite sind das gut 300 dpi. */
	public const MAX_BREITE_PX = 800;

	/** Siehe `MAX_BREITE_PX`. */
	public const MAX_HOEHE_PX = 400;

	/** Wie breit das Logo auf dem Blatt höchstens ist. */
	public const BREITE_MM = 60.0;

	/** Wie hoch das Logo auf dem Blatt höchstens ist - es endet über der Vermerkzone (DIN 5008, Form B). */
	public const HOEHE_MM = 20.0;

	/** Was der Bildbearbeiter öffnen darf. */
	public const ARTEN = array( 'image/png', 'image/jpeg', 'image/gif', 'image/webp' );

	/**
	 * Aus einer hochgeladenen Datei das PNG machen, das die Rechnung trägt.
	 *
	 * @param string $quelle Weg der hochgeladenen Datei.
	 * @param string $art    Ihr geprüfter MIME-Typ.
	 * @return array{0: string|null, 1: string|null} Gespeicherter Weg (relativ zum Ablagestamm) oder ein Satz, was fehlt.
	 */
	public static function aufbereiten( string $quelle, string $art ): array {
		if ( ! in_array( $art, self::ARTEN, true ) ) {
			return array( null, __( 'Das Logo muss ein Bild im Format PNG, JPEG, GIF oder WebP sein.', 'saldofest' ) );
		}
		if ( ! function_exists( 'wp_get_image_editor' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		$bild = wp_get_image_editor( $quelle );
		if ( is_wp_error( $bild ) ) {
			return array( null, __( 'Das Bild ließ sich auf diesem Server nicht öffnen. Speichern Sie es bitte als PNG oder JPEG und laden Sie es noch einmal hoch.', 'saldofest' ) );
		}
		$groesse = $bild->get_size();
		if ( (int) $groesse['width'] > self::MAX_BREITE_PX || (int) $groesse['height'] > self::MAX_HOEHE_PX ) {
			$bild->resize( self::MAX_BREITE_PX, self::MAX_HOEHE_PX, false );
		}
		try {
			$ordner = Storage::dir( self::ORDNER );
		} catch ( \RuntimeException $e ) {
			// Ein Ordner, den PHP nicht beschreiben darf, betrifft mehr als das Logo - er gehoert ins Protokoll.
			\Saldofest\Log::error( 'invoice_logo_not_stored', 'The logo could not be stored: ' . $e->getMessage() . '.' );
			return array( null, __( 'Das Logo konnte nicht gespeichert werden: Der Ordner für Saldofest-Dateien ist nicht beschreibbar.', 'saldofest' ) );
		}
		$gespeichert = $bild->save( $ordner . '/logo-' . Storage::random_suffix() . '.png', 'image/png' );
		if ( is_wp_error( $gespeichert ) || ! is_array( $gespeichert ) ) {
			return array( null, __( 'Das Logo konnte nicht gespeichert werden. Versuchen Sie es bitte mit einer anderen Datei.', 'saldofest' ) );
		}
		$weg    = (string) $gespeichert['path'];
		$fehler = self::pruefen( $weg );
		if ( null !== $fehler ) {
			wp_delete_file( $weg );
			return array( null, $fehler );
		}
		return array( Storage::relative( $weg ), null );
	}

	/**
	 * Trägt die Datei, was FPDF und PDF/A tragen? Ein PNG mit höchstens 8 Bit je Kanal, ohne Zeilensprung.
	 *
	 * Gelesen wird der Kopf (IHDR), nicht die Endung: Was der Bildbearbeiter geschrieben hat, steht dort.
	 *
	 * @param string $weg Weg der Datei.
	 * @return string|null Null, wenn ja; sonst der Satz für das Formular.
	 */
	public static function pruefen( string $weg ): ?string {
		$kopf = is_readable( $weg ) ? (string) file_get_contents( $weg, false, null, 0, 29 ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file under uploads/saldofest.
		$satz = __( 'Dieses Bild kann die Rechnung nicht tragen (Farbtiefe oder Speicherart). Speichern Sie es bitte als gewöhnliches PNG oder JPEG in RGB und laden Sie es noch einmal hoch.', 'saldofest' );
		if ( 29 !== strlen( $kopf ) || "\x89PNG\r\n\x1a\n" !== substr( $kopf, 0, 8 ) || 'IHDR' !== substr( $kopf, 12, 4 ) ) {
			return $satz;
		}
		$tiefe        = ord( $kopf[24] );
		$farbe        = ord( $kopf[25] );
		$zeilensprung = ord( $kopf[28] );
		return $tiefe <= 8 && 0 === $zeilensprung && in_array( $farbe, array( 0, 2, 3, 4, 6 ), true ) ? null : $satz;
	}

	/**
	 * Wie groß das Logo auf dem Blatt steht: so groß wie möglich in 60 × 20 mm, im Seitenverhältnis des Bildes.
	 *
	 * @param int $breite_px Breite in Pixeln.
	 * @param int $hoehe_px  Höhe in Pixeln.
	 * @return array{0: float, 1: float} Breite und Höhe in mm.
	 */
	public static function masse( int $breite_px, int $hoehe_px ): array {
		if ( $breite_px <= 0 || $hoehe_px <= 0 ) {
			return array( 0.0, 0.0 );
		}
		// Die volle Breite, wenn die Breite begrenzt - sonst die volle Höhe. FPDF schreibt die Zahl selbst; ein eigenes
		// Runden hier wäre eine zweite Meinung über denselben Wert (`TextRulesTest`).
		if ( self::BREITE_MM / $breite_px <= self::HOEHE_MM / $hoehe_px ) {
			return array( self::BREITE_MM, $hoehe_px * self::BREITE_MM / $breite_px );
		}
		return array( $breite_px * self::HOEHE_MM / $hoehe_px, self::HOEHE_MM );
	}

	/**
	 * Die Datei zu einem gespeicherten Weg - nur unter dem Ablagestamm, nur lesbar, nur ein PNG, das `pruefen()` besteht.
	 *
	 * @param string $gespeichert Der Weg aus den Rechnungsdaten.
	 * @return string|null Der absolute Weg, oder null.
	 */
	public static function datei( string $gespeichert ): ?string {
		if ( '' === trim( $gespeichert ) ) {
			return null;
		}
		$weg = Storage::open( $gespeichert );
		return null !== $weg && null === self::pruefen( $weg ) ? $weg : null;
	}

	/**
	 * Ein aufbereitetes Logo wieder entfernen, dessen Speichern nicht stattfand (Paket 4, Durchsicht, [836]) - nur unter
	 * dem Ablagestamm.
	 *
	 * @param string $gespeichert Der Weg aus `aufbereiten()`.
	 */
	public static function verwerfen( string $gespeichert ): void {
		$weg = '' === trim( $gespeichert ) ? null : Storage::open( $gespeichert );
		if ( null !== $weg ) {
			wp_delete_file( $weg );
		}
	}
}
