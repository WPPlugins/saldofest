<?php
/**
 * The route-34 image manifest, built without WordPress (Blaupause 4.12).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Belegbilder\PackageBuilder;

defined( 'ABSPATH' ) || exit;

/**
 * The positions of the invoice-image upload - the third payload DECISIONS
 * [126] meant to cover.
 *
 * What it got was `ImagePushTest::test_multipart_body_layout()`, which pins
 * the multipart FRAMING against a hand-written item literal inside the test
 * itself. That test is right and stays; it is simply not a contract. The
 * item shape had no reader on the service side either: route 34 declares its
 * schema as a module-private `const itemsSchema`, so no test could import it.
 *
 *   plugin/tests/Sync/WireImagesTest.php        builds items and must hit `expected`
 *   saas/tests/image-items-wire-contract.test.ts parses `expected` with itemsSchema
 */
final class WireImages {

	/**
	 * One manifest position.
	 *
	 * @param string $invoice_number Invoice number as issued.
	 * @param int    $woo_order_id   Order the invoice belongs to.
	 * @param string $sha256         Lowercase hex digest of the PDF bytes.
	 * @return array<string, mixed>
	 */
	public static function item( string $invoice_number, int $woo_order_id, string $sha256 ): array {
		return array(
			'invoice_number' => $invoice_number,
			'woo_order_id'   => $woo_order_id,
			'sha256'         => $sha256,
		);
	}

	/**
	 * The file name a position travels under.
	 *
	 * BEFUND B-22. Hier stand `$invoice_number . '.pdf'` - die Rechnungsnummer
	 * roh. Das Nummernmuster gehoert dem Haendler (5.9.2) und wird beim
	 * Speichern nur durch `sanitize_text_field()` gereicht; das entfernt
	 * Zeilenumbrueche, aber weder `"` noch `/`. Aus diesem Namen baut
	 * `Client::multipart_body()` eine `Content-Disposition`-Kopfzeile:
	 *
	 *   Muster `2026/{00001}` - in Deutschland die REGEL, nicht die Ausnahme -
	 *   ergab `filename="2026/00001.pdf"`, einen Namen mit Pfadtrenner.
	 *   Muster `RE"{00001}` ergab `filename="RE"00001.pdf"`; der Wert endete
	 *   nach `RE`, und der Rest wurde als weitere Angaben gelesen.
	 *
	 * Das ist genau der Befund, den A09-09 fuer die Download-Tueren behoben
	 * hat - mit der Regel, die `Download::disposition_params()` aufschreibt:
	 * „Wer eine Kopfzeile baut, kann sie nicht mehr zerbrechen." Sie gilt
	 * hinter allen Tueren; diese war die letzte ohne sie.
	 *
	 * Die Namensregel wird nicht hier noch einmal geschrieben, sondern von
	 * dort geholt, wo dasselbe Bild spaeter ohnehin landet: im
	 * Belegbilder-Paket der Kanzlei. Damit heisst dieselbe Datei auf beiden
	 * Wegen gleich, und es gibt eine Regel statt zweier, die auseinanderlaufen
	 * koennen. Route 34 ordnet Eintrag und Datei ueber die POSITION zu (4.12),
	 * nicht ueber den Namen - der Wechsel kostet den Vertrag nichts.
	 *
	 * @param string $invoice_number Invoice number as issued.
	 */
	public static function filename( string $invoice_number ): string {
		return PackageBuilder::image_filename( $invoice_number );
	}
}
