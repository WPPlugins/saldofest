<?php
/**
 * A single EXTF booking line (Blaupause 5.2).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- pure layer without WordPress: typed developer-facing errors; the WP layer maps their codes to escaped German UI copy.

/**
 * Value object of one booking row. Only the fields emitted by Saldofest
 * exist; everything else stays empty per the serialization template.
 */
final class BookingLine {

	/**
	 * Construct an immutable booking line.
	 *
	 * @param int         $amount_cents   Positive amount in cents (field 1).
	 * @param string      $debit_credit   'S' or 'H' (field 2, refers to field 7).
	 * @param int         $account        Konto (field 7).
	 * @param int         $contra_account Gegenkonto (field 8).
	 * @param string|null $bu_key         BU-Schluessel (field 9) or null.
	 * @param int         $document_day   Day of the Belegdatum (field 10, TTMM).
	 * @param int         $document_month Month of the Belegdatum (field 10, TTMM).
	 * @param string      $belegfeld1     Cleaned document reference (field 11).
	 * @param string      $text           Buchungstext (field 14, <= 60 chars).
	 * @param string|null $eu_country     EU destination country (field 40) for OSS lines.
	 * @param float|null  $eu_rate        EU destination tax rate (field 41) for OSS lines.
	 * @param string|null $beleglink_guid GUID for field 20 (only in Belegbilder batches).
	 * @param string|null $eu_vat_id      USt-IdNr. des Abnehmers (Feld 40) auf einer Zeile fuer die Zusammenfassende
	 *                                    Meldung - innergemeinschaftliche Lieferung, sonstige Leistung an ein
	 *                                    EU-Unternehmen und ihre Erstattungen (LGP-0286-008, [824]). Nie zusammen mit
	 *                                    `eu_country`: Feld 40 traegt das eine oder das andere.
	 * @param string|null $order_ref      Beleginfo „Bestellnummer“ - die Nummer, wie der Shop sie zeigt, wenn Belegfeld 1
	 *                                    sie nicht traegt (LGP-0221-011, [824]).
	 * @param string|null $invoice_date   Beleginfo „Rechnungsdatum“ (JJJJ-MM-TT), wenn Belegfeld 1 die Rechnungsnummer
	 *                                    traegt (LGP-0400-002, [824]).
	 * @param string|null $transaction_id Beleginfo „Transaktions-ID“ - die Kennung der Zahlung beim Zahlungsdienst
	 *                                    (LGP-0221-011, [824]).
	 */
	public function __construct(
		public readonly int $amount_cents,
		public readonly string $debit_credit,
		public readonly int $account,
		public readonly int $contra_account,
		public readonly ?string $bu_key,
		public readonly int $document_day,
		public readonly int $document_month,
		public readonly string $belegfeld1,
		public readonly string $text,
		public readonly ?string $eu_country = null,
		public readonly ?float $eu_rate = null,
		public readonly ?string $beleglink_guid = null,
		public readonly ?string $eu_vat_id = null,
		public readonly ?string $order_ref = null,
		public readonly ?string $invoice_date = null,
		public readonly ?string $transaction_id = null
	) {
	}

	/**
	 * The same line with another Beleglink (package 2, build step 3.7).
	 *
	 * The month state stores its lines with a placeholder for the document image; the GUID is drawn per export run and
	 * only when the image is readable and the package within its limits (`Monatsstand\Bildzeilen`).
	 *
	 * @param string|null $beleglink_guid GUID for field 20, or null for a line without image.
	 */
	public function mit_beleglink( ?string $beleglink_guid ): self {
		return new self(
			$this->amount_cents,
			$this->debit_credit,
			$this->account,
			$this->contra_account,
			$this->bu_key,
			$this->document_day,
			$this->document_month,
			$this->belegfeld1,
			$this->text,
			$this->eu_country,
			$this->eu_rate,
			$beleglink_guid,
			$this->eu_vat_id,
			$this->order_ref,
			$this->invoice_date,
			$this->transaction_id
		);
	}

	/**
	 * Build a line from an associative array (fixture schema, pipeline output).
	 *
	 * @param array<string, mixed> $data Line data using the fixture field names.
	 */
	public static function from_array( array $data ): self {
		return new self(
			self::whole( $data, 'amount_cents' ),
			(string) $data['debit_credit'],
			self::whole( $data, 'account' ),
			self::whole( $data, 'contra_account' ),
			isset( $data['bu_key'] ) ? (string) $data['bu_key'] : null,
			self::whole( $data, 'document_day' ),
			self::whole( $data, 'document_month' ),
			(string) $data['belegfeld1'],
			(string) $data['text'],
			isset( $data['eu_country'] ) ? (string) $data['eu_country'] : null,
			isset( $data['eu_rate'] ) ? (float) $data['eu_rate'] : null,
			isset( $data['beleglink_guid'] ) ? (string) $data['beleglink_guid'] : null,
			isset( $data['eu_vat_id'] ) ? (string) $data['eu_vat_id'] : null,
			isset( $data['order_ref'] ) ? (string) $data['order_ref'] : null,
			isset( $data['invoice_date'] ) ? (string) $data['invoice_date'] : null,
			isset( $data['transaction_id'] ) ? (string) $data['transaction_id'] : null
		);
	}

	/**
	 * A whole number, or a hard stop (Befund A3-8).
	 *
	 * `(int) 5.5` is 5, silently - so a fractional day arrived here as a
	 * plausible-looking date and was written into the file. The typed
	 * constructor parameter cannot see it, because the cast happens first.
	 * The TypeScript twin had the opposite defect: no check at all, so
	 * pad2(5.5) produced "5.5" and field 10 read "5.506". Both doors are
	 * shut now, with the same code and the same sentence.
	 *
	 * @param array<string, mixed> $data  Line data.
	 * @param string               $field Field name.
	 * @throws InvalidBookingLine When the value is not a whole number.
	 */
	private static function whole( array $data, string $field ): int {
		$value = $data[ $field ] ?? null;
		if ( is_int( $value ) ) {
			return $value;
		}
		// Befund A03a-07: Hier stand `is_numeric( $value )` - und damit nahm
		// diese Stelle JEDE numerische Zeichenkette an: „119.00" wurde 119,
		// „1e2" wurde 100, „ 119" wurde 119. `LinePipeline::cents()`, zwanzig
		// Zeilen weiter in derselben Sprache, verlangt `^-?\d+$`. Zwei
		// Regeln fuer dieselbe Frage.
		//
		// Und der Zwilling im Dienst nimmt gar keine Zeichenkette an
		// (`Number.isInteger` auf einem als `number` getippten Wert). Das ist
		// die richtige Grenze, und sie gilt jetzt hier auch: Die Umwandlung
		// geschieht EINMAL, an der Ladenkante in `cents()`. Was eine
		// BookingLine erreicht, ist eine Zahl.
		if ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value && abs( $value ) <= 1.0e15 ) {
			return (int) $value;
		}
		$shown = is_scalar( $value ) ? (string) $value : gettype( $value );
		throw new InvalidBookingLine( "{$field} must be a whole number, got {$shown}." );
	}
}
