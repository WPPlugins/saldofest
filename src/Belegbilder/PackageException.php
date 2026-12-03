<?php
/**
 * Ein Paketfehler, der die Zahl mitbringt, an der es lag (Befund P-9-020).
 *
 * WARUM ES DIESE KLASSE GIBT. `build_zip()` warf einen **nackten Code**:
 * `throw new \RuntimeException( 'package_file_too_large' )`. An der Wurfstelle
 * liegt alles vor, was der Haendler wissen muesste - der Dateiname, die
 * gemessene Groesse, die Anzahl -, und nichts davon kam je bei ihm an. Der
 * Bildschirm sagte fuenfmal denselben Satz: *„Erstellen Sie den Export spaeter
 * erneut, wenn Sie das Paket brauchen."*
 *
 * Bei den drei **Grenzen** aendert derselbe Lauf auf denselben Daten nichts.
 * Ein Haendler mit 300 gescannten Rechnungen à 2 MB liest „spaeter erneut",
 * tut es, wartet den vollen Lauf noch einmal ab - und bekommt denselben Satz.
 * Niemand hat ihm gesagt, dass er das Paket monatsweise **nie** bekommen wird.
 *
 * DIE FORM IST DIE DES DIENSTES. Dort gibt es sie laengst:
 * `BelegbilderError( code, detail )` in `saas/lib/close/belegbilder.ts`. Zwei
 * Spuren, eine Gestalt.
 *
 * UND `getMessage()` BLEIBT GENAU DER CODE. Das ist die eine Entscheidung, an
 * der alles haengt: `ExportService`, `ExportActions`, `Fixture09PackageTest`
 * und `BelegbildPaketTest` lesen die Nachricht heute als Code, und sie sollen
 * es weiter tun duerfen. Die Einzelheiten reisen daneben, nicht darin.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Belegbilder;

defined( 'ABSPATH' ) || exit;

/**
 * Ein getippter Paketfehler mit Einzelheiten.
 */
final class PackageException extends \RuntimeException {

	/**
	 * Was zu diesem Fehler zu sagen ist - roh, unuebersetzt, zum Einsetzen.
	 *
	 * @var array<string, string|int|float>
	 */
	private array $detail;

	/**
	 * Ein Paketfehler mit seinem Code und seinen Einzelheiten.
	 *
	 * @param string                          $code   Der getippte Grund; er IST die Nachricht.
	 * @param array<string, string|int|float> $detail Zahlen und Namen zum Einsetzen.
	 */
	public function __construct( string $code, array $detail = array() ) {
		parent::__construct( $code );
		$this->detail = $detail;
	}

	/**
	 * Die Einzelheiten.
	 *
	 * @return array<string, string|int|float>
	 */
	public function detail(): array {
		return $this->detail;
	}

	/**
	 * Eine einzelne Einzelheit, oder der Rueckfall.
	 *
	 * @param string           $schluessel Name der Angabe.
	 * @param string|int|float $rueckfall  Was gilt, wenn sie fehlt.
	 * @return string|int|float
	 */
	public function wert( string $schluessel, $rueckfall = '' ) {
		return $this->detail[ $schluessel ] ?? $rueckfall;
	}
}
