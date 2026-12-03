<?php
/**
 * When the visible page and the embedded XML stop agreeing (Befund A5-17).
 *
 * The hybrid invoice is ONE document in two layers: a page a human reads and
 * an XML a machine reads. The page is drawn with an embedded font in
 * CP1252; the XML is UTF-8. A Greek, Cyrillic or Turkish buyer name has
 * bytes in the second layer and no bytes in the first - it comes out as
 * `?????`.
 *
 * `Cp1252::encode()` has offered a collector for exactly this since A3-1,
 * and the DATEV path uses it: an unmappable character becomes the companion
 * sheet's `cp1252_replacement` sentence. `PdfRenderer::t()` called the same
 * encoder WITHOUT the collector, so the array that knew was thrown away 41
 * times per invoice. The two layers disagreed and nobody was told.
 *
 * Paket 4 (LGP-5152-013, [836]): The page is drawn with tFPDF and the whole
 * face since then - Polish, Greek, Turkish and Cyrillic names print as they
 * are. What still becomes `?` is what the face has no glyph for (CJK,
 * emoji), and the sentence names that cause instead of "the official
 * format", which never set the limit. A similar letter replaces nothing any
 * more; the second sentence remains for invoices issued before.
 *
 * The state lives on the order, in the shape `RefundNotice` established: one
 * meta key, one bounded admin query - never a walk over the invoice list,
 * which is the cost DECISIONS [242] removed from this screen.
 *
 * Unlike the refund hint it needs no separate way out: every issuing run
 * writes the answer for the document it just produced, and an empty result
 * removes the note. A cancelled invoice is not in force, so the tab passes
 * over it either way.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Marks invoices whose visible page could not carry every character.
 */
final class CharacterNotice {

	/** Order meta carrying the replaced characters, separated by U+001F. */
	public const META = '_saldofest_invoice_unmappable';

	/** Separator - a control character no invoice text can contain. */
	private const SEP = "\x1F";

	/**
	 * Trenner zwischen den ZWEI Listen (Befund A09-07).
	 *
	 * Ein Wert ohne diesen Trenner ist eine Zeile von vor dem 14.09.2026:
	 * damals gab es nur die ersetzten Zeichen, und genau als die wird sie
	 * gelesen.
	 */
	private const GROUP = "\x1E";

	/**
	 * Record what the page could not carry.
	 *
	 * Called after the number is drawn and the transaction has committed:
	 * the notice describes a document that exists, never one that was rolled
	 * back.
	 *
	 * An empty list CLEARS the hint. That is the case where the merchant did
	 * what the sentence asks - corrected the spelling and issued again after
	 * a cancellation. Leaving the old meta would put a stale complaint on a
	 * document that no longer has the problem.
	 *
	 * Mutates the order and does NOT save it: the issuing path saves in the
	 * same breath, and a second write in the checkout request is exactly the
	 * cost Befund A5-10 took out of it.
	 *
	 * @param \WC_Order $order          Order the invoice belongs to.
	 * @param string[]  $characters     Characters replaced by '?' (deduplicated).
	 * @param string[]  $transliterated Characters a similar letter replaced (A09-07).
	 */
	public static function record( \WC_Order $order, array $characters, array $transliterated = array() ): void {
		if ( array() === $characters && array() === $transliterated ) {
			$order->delete_meta_data( self::META );
			return;
		}
		$order->update_meta_data(
			self::META,
			implode( self::SEP, $characters ) . self::GROUP . implode( self::SEP, $transliterated )
		);
	}

	/**
	 * The characters recorded for an order, in the order they were found.
	 *
	 * @param \WC_Order $order Order.
	 * @return string[]
	 */
	public static function characters( \WC_Order $order ): array {
		return self::group( $order, 0 );
	}

	/**
	 * Die Zeichen, die ein ÄHNLICHER Buchstabe ersetzt hat (Befund A09-07).
	 *
	 * @param \WC_Order $order Order.
	 * @return string[]
	 */
	public static function transliterated( \WC_Order $order ): array {
		return self::group( $order, 1 );
	}

	/**
	 * Eine der beiden Listen aus dem gespeicherten Wert.
	 *
	 * Rein bis auf das Lesen: Eine Zeile von vor dem 14.09.2026 hat keinen
	 * Gruppentrenner und ist damit genau die erste Liste - so, wie sie
	 * damals gemeint war.
	 *
	 * @param \WC_Order $order Order.
	 * @param int       $index 0 = ersetzt durch '?', 1 = ersetzt durch einen ähnlichen Buchstaben.
	 * @return string[]
	 */
	private static function group( \WC_Order $order, int $index ): array {
		$raw    = (string) $order->get_meta( self::META );
		$groups = explode( self::GROUP, $raw );
		$part   = (string) ( $groups[ $index ] ?? '' );
		return '' === $part ? array() : explode( self::SEP, $part );
	}

	/**
	 * The sentence the tab prints (11.3: what, what it means, what next).
	 *
	 * Deliberately says that the invoice is VALID. It is: EN 16931 reads the
	 * XML, and the XML is complete. What differs is the printed page, and
	 * that is worth one sentence rather than a red finding.
	 *
	 * Seit Befund A09-07 sagt er auch den ZWEITEN Fall: Ein Zeichen, für
	 * das CP1252 keinen Platz hat, wird nicht immer zum Fragezeichen —
	 * manchmal ersetzt es die geteilte Tabelle durch einen ähnlichen
	 * Buchstaben (`Ł` → `L`, `ź` → `z`). Das sieht man **nicht**: Auf der
	 * gedruckten Rechnung steht dann ein Name in anderer Schreibweise, und
	 * bis dahin erfuhr das niemand. Für eine Rechnung, die ein Mensch
	 * liest und eine Kanzlei ablegt, ist das eine Auskunft wert.
	 *
	 * @param string   $invoice_number Invoice number as issued.
	 * @param string[] $characters     Characters replaced by '?'.
	 * @param string[] $transliterated Characters a similar letter replaced.
	 */
	public static function sentence( string $invoice_number, array $characters, array $transliterated = array() ): string {
		$saetze = array();
		if ( array() !== $characters ) {
			$saetze[] = self::replaced_sentence( $invoice_number, $characters );
		}
		if ( array() !== $transliterated ) {
			$saetze[] = self::transliterated_sentence( $invoice_number, $transliterated );
		}
		return implode( ' ', $saetze );
	}

	/**
	 * Der Satz zum Fragezeichen.
	 *
	 * @param string   $invoice_number Invoice number as issued.
	 * @param string[] $characters     Characters replaced by '?'.
	 */
	private static function replaced_sentence( string $invoice_number, array $characters ): string {
		return sprintf(
			/* translators: 1: invoice number, 2: the characters, quoted and comma separated */
			__( 'Auf Rechnung %1$s ließen sich die Zeichen %2$s nicht drucken, weil die Schrift der Rechnung sie nicht enthält (etwa chinesische Schriftzeichen oder Emoji); im sichtbaren PDF stehen dort Fragezeichen. Das eingebettete XML trägt sie vollständig — die Rechnung ist gültig, und Ihre Kanzlei liest den richtigen Namen. Nur der Ausdruck weicht ab. Soll auch er stimmen, schreiben Sie den Namen in der Bestellung ohne diese Zeichen, stornieren Sie die Rechnung im Bereich E-Rechnung und stellen Sie über die Bestellaktion eine neue aus.', 'saldofest' ),
			$invoice_number,
			self::listed( $characters )
		);
	}

	/**
	 * Der Satz zum ähnlichen Buchstaben (Befund A09-07).
	 *
	 * Er nennt die Ersetzung als PAAR. Ohne das Ziel steht dort eine
	 * Beschwerde über ein Zeichen, das auf dem Ausdruck gar nicht mehr
	 * vorkommt — die Händlerin sucht dann nach etwas, das sie nicht findet.
	 *
	 * @param string   $invoice_number Invoice number as issued.
	 * @param string[] $transliterated Characters a similar letter replaced.
	 */
	private static function transliterated_sentence( string $invoice_number, array $transliterated ): string {
		return sprintf(
			/* translators: 1: invoice number, 2: the replacements, e.g. "Ł" wurde "L" */
			__( 'Auf Rechnung %1$s wurden Zeichen durch ähnliche Buchstaben ersetzt: %2$s. Im sichtbaren PDF steht deshalb eine andere Schreibweise; das eingebettete XML trägt den Namen unverändert, und die Rechnung ist gültig. Seit dieser Fassung druckt Saldofest solche Zeichen. Soll auch der Ausdruck den Namen genau so tragen, stornieren Sie die Rechnung im Bereich E-Rechnung und stellen Sie über die Bestellaktion eine neue aus.', 'saldofest' ),
			$invoice_number,
			self::pairs( $transliterated )
		);
	}

	/**
	 * Die Ersetzungen als lesbare Paare: „Ł" wurde „L".
	 *
	 * Paket 4 (LGP-0231-009): Das Uebersetzer-Beispiel nannte „Ω“ wurde „O“ und „ß“ wurde „ss“ - beides geschieht nie.
	 * „Ω“ steht nicht in der Tabelle (es wird zum Fragezeichen), „ß“ hat in CP1252 seinen Platz. Die Beispiele kommen
	 * jetzt aus `TranslitMap::CP1252_FALLBACK`.
	 *
	 * Das Ziel kommt aus der geteilten Tabelle und wird nicht mitgespeichert
	 * — eine zweite Ablage desselben Wissens wäre eine zweite Wahrheit.
	 *
	 * @param string[] $transliterated Characters.
	 */
	private static function pairs( array $transliterated ): string {
		$parts = array();
		foreach ( $transliterated as $character ) {
			$target = \Saldofest\Extf\TranslitMap::CP1252_FALLBACK[ $character ] ?? '';
			if ( '' === $target ) {
				continue;
			}
			$parts[] = sprintf(
				/* translators: 1: original character, 2: the replacement. One member of a list: „Ł“ wurde „L“, „č“ wurde „c“ und „ő“ wurde „o“. */
				_x( '„%1$s“ wurde „%2$s“', 'Glied einer Aufzaehlung: aus welchem Zeichen welcher Buchstabe wurde', 'saldofest' ),
				$character,
				$target
			);
		}
		// Befund R-145: Hier stand `implode( ', ', … )`. Bei drei Zeichen las
		// die Haendlerin „A, B, C" statt „A, B und C" - und in einer Sprache,
		// die anders verbindet, waere das Komma schlicht falsch.
		// `Format::enumerate()` setzt Trennzeichen UND Bindewort mit `_x()`.
		return \Saldofest\Format::enumerate( $parts );
	}

	/**
	 * The characters as a readable list: „Ω“ und „Ж“.
	 *
	 * Paket 4 (LGP-0231-009): Hier stand „ß“ als Beispiel - das hat in CP1252 seinen Platz und wird nie zum Fragezeichen.
	 *
	 * @param string[] $characters Characters.
	 */
	private static function listed( array $characters ): string {
		$quoted = array();
		foreach ( $characters as $character ) {
			// Befund G9-23: Hier stand ein deutsches Anfuehrungszeichen unten
			// und ein ASCII-Zoll oben. Die Schwesterfunktion `pairs()` direkt
			// darueber macht es richtig - zwei Zeilen desselben Satzes, zwei
			// Typografien.
			$quoted[] = '„' . $character . '“';
		}
		// Befund R-145, dieselbe Stelle ein zweites Mal - siehe `pairs()`.
		return \Saldofest\Format::enumerate( $quoted );
	}
}
