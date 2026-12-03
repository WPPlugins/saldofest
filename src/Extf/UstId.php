<?php
/**
 * Die USt-IdNr. des Abnehmers fuer DATEV-Feld 40 (Paket 3, LGP-0286-008, DECISIONS [824]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Bis zum 17.10.2026 trug eine innergemeinschaftliche Lieferung im Stapel keine USt-IdNr. - Feld 40 stand nur auf
 * OSS-Zeilen, und das Begleitblatt sagte „Saldofest überträgt keine USt-IdNrn.“. DATEV bildet die Zusammenfassende
 * Meldung aus genau diesem Feld („Die Erfassung von EU-Informationen ist erforderlich“, Steuerschluessel-Tabelle zu
 * Konto 8125/4125), und die amtlichen Beispielzeilen, die das Repository eingefroren hat, tragen es so: „DE133546770“
 * auf 8125, Feld 41 leer. Die Kanzlei musste jede Zeile von Hand ergaenzen; fehlte eine, war die ZM unvollstaendig und
 * die Steuerfreiheit nach § 4 Nr. 1 Buchst. b UStG in Gefahr.
 *
 * Feld 40 haelt hoechstens 15 Zeichen: zwei Buchstaben Laenderkuerzel (Griechenland „EL“, Nordirland „XI“) und
 * hoechstens 13 Stellen Nummer, Buchstaben erlaubt („ATU12345678“). Shops fuehren die Nummer in jeder Schreibweise -
 * mit Leerzeichen, Punkten, klein, ohne Laenderkuerzel. Diese Klasse macht daraus die eine Form, oder sagt null:
 * Eine Zeichenkette, die keine Nummer eines anderen EU-Staats sein kann, steht nicht in einer Datei, aus der DATEV eine
 * Meldung an das Bundeszentralamt bildet. Geraten wird nicht: Ein fehlendes Kuerzel ergaenzt nur das Lieferland, und
 * nur, wenn die Nummer mit einer Ziffer oder einem einzelnen Buchstaben vor einer Ziffer beginnt - so beginnt keine
 * Nummer, die schon ein Kuerzel traegt.
 *
 * Rein: kein WordPress. Der Dienst rechnet keine Zeilen ([774]); er prueft nur die Form, die hier entsteht
 * (`saas/lib/extf/writer.ts`).
 */
final class UstId {

	/** DATEV-Feld 40: hoechstens 15 Zeichen. */
	public const MAX_LAENGE = 15;

	/** Die Form in Feld 40: Kuerzel, dann 2 bis 13 Stellen. */
	public const MUSTER = '/^[A-Z]{2}[A-Z0-9+*]{2,13}$/D';

	/**
	 * Was zwischen den Stellen einer Nummer stehen darf und wegfaellt: Leerraum, Punkt, Bindestrich, Schraegstrich,
	 * Unterstrich, Komma - so schreiben Kunden und Plugins sie.
	 */
	private const TRENNER = '/[\s\x{00A0}\x{202F}.\-\/_,]+/u';

	/**
	 * Die Nummer, wie sie in Feld 40 steht - oder null.
	 *
	 * @param string|null $roh  Die USt-IdNr. an der Bestellung (`OrderInvoiceData::buyer_vat_id()`), wie sie dort steht.
	 * @param string      $ziel Das Steuergebiet der Lieferung (`EuCountries::destination()`), fuer ein fehlendes Kuerzel.
	 */
	public static function feld40( ?string $roh, string $ziel ): ?string {
		$text = strtoupper( (string) preg_replace( self::TRENNER, '', (string) $roh ) );
		if ( '' === $text || 1 !== preg_match( '/^[A-Z0-9+*]+$/D', $text ) ) {
			return null;
		}
		$kuerzel = substr( $text, 0, 2 );
		if ( 'GR' === $kuerzel ) {
			// Die amtliche Ausnahme vom ISO-Code (Feld 40: „Griechenland = EL“).
			$text = 'EL' . substr( $text, 2 );
		} elseif ( ! self::ist_kuerzel( $kuerzel ) ) {
			if ( 1 !== preg_match( '/^[A-Z]?[0-9]/', $text ) || ! EuCountries::is_eu_foreign( $ziel ) ) {
				return null;
			}
			$text = EuCountries::datev_code( $ziel ) . $text;
		}
		return strlen( $text ) <= self::MAX_LAENGE && 1 === preg_match( self::MUSTER, $text ) ? $text : null;
	}

	/**
	 * Ob zwei Buchstaben das Kuerzel eines anderen EU-Staats in Feld 40 sind - Griechenland als „EL“, Nordirland als
	 * „XI“. Deutschland nicht: Eine deutsche Nummer belegt keine innergemeinschaftliche Lieferung.
	 *
	 * @param string $kuerzel Zwei Grossbuchstaben.
	 */
	public static function ist_kuerzel( string $kuerzel ): bool {
		foreach ( array_merge( EuCountries::CODES, EuCountries::GEMEINSCHAFTSGEBIETE ) as $land ) {
			if ( EuCountries::datev_code( $land ) === $kuerzel ) {
				return true;
			}
		}
		return false;
	}
}
