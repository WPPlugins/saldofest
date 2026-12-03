<?php
/**
 * The EXTF batch writer (Blaupause 5.1/5.2/5.7).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- pure layer without WordPress: typed developer-facing errors; the WP layer maps their codes to escaped German UI copy.

/**
 * Writes a complete EXTF Buchungsstapel file: 31-field header, official
 * 125-column caption row, booking rows. Knows neither WooCommerce nor PSPs
 * (Blaupause 5.7). Output is CP1252 bytes with CRLF line endings, no BOM.
 */
final class ExtfWriter {

	/**
	 * Der BU-Schluessel einer OSS-Zeile (5.5, DATEV-Dok. 1020263).
	 *
	 * Steht hier UND in `LinePipeline` - absichtlich: Die Pipeline SETZT
	 * ihn, der Schreiber PRUEFT ihn. Ein Pruefer, der seinen Sollwert vom
	 * Erzeuger holt, prueft nichts (Muster P06).
	 *
	 * Wer weder setzt noch prueft, sondern nur ZAEHLT (Begleitblatt,
	 * Jahresuebersicht), liest den Wert hier.
	 */
	public const OSS_BU_KEY = '240';

	/** Der BU-Schluessel einer elektronischen Dienstleistung im OSS - Zwilling in `LinePipeline` (P06). */
	public const OSS_SERVICE_BU_KEY = '250';

	/**
	 * Die beiden BU-Schluessel, die eine OSS-Zeile tragen darf (LGP-0295-001): 240 fuer Waren, 250 fuer eine
	 * elektronische Dienstleistung. Beide verlangen Land und Satz in den Feldern 40 und 41 - und keine Zeile ohne
	 * einen von beiden traegt diese Felder.
	 *
	 * @var string[]
	 */
	public const OSS_BU_KEYS = array( self::OSS_BU_KEY, self::OSS_SERVICE_BU_KEY );

	/**
	 * Die Zeichen, die der letzte geschriebene Stapel ersetzen musste.
	 *
	 * Entdoppelt und in der Reihenfolge ihres Auftretens, so wie `Cp1252`
	 * sie sammelt. Gebraucht vom Begleitblatt, das sagen muss, in WELCHER
	 * Datei ersetzt wurde (Befund G9-22).
	 *
	 * @var string[]
	 */
	private array $replaced = array();

	/**
	 * Was der letzte Lauf ersetzen musste.
	 *
	 * @return string[]
	 */
	public function replaced_characters(): array {
		return $this->replaced;
	}

	/** Columns of the official Buchungsstapel row. */
	private const COLUMN_COUNT = 125;

	/**
	 * Emitted COLUMN numbers (1-based), not DATEV FieldIds (Befund A3-13).
	 *
	 * The two diverge from column 40 on: the official XML numbers the EU
	 * country field 42, the official documentation table calls it 40, and the
	 * file has it in column 40. Everything here counts columns, and the names
	 * say so.
	 */
	private const COL_AMOUNT     = 1;
	private const COL_DC         = 2;
	private const COL_ACCOUNT    = 7;
	private const COL_CONTRA     = 8;
	private const COL_BU         = 9;
	private const COL_DOC_DATE   = 10;
	private const COL_BELEGFELD1 = 11;
	private const COL_TEXT       = 14;
	private const COL_BELEGLINK  = 20;
	private const COL_BELEGINFO  = 21;
	private const COL_EU_COUNTRY = 40;
	private const COL_EU_RATE    = 41;
	private const COL_LOCK       = 114;

	private const TEXT_MAX = 60;

	/**
	 * Die Beleginfo-Paare, die Saldofest schreibt, in ihrer Reihenfolge: Eigenschaft der Zeile => Art (Paket 3,
	 * LGP-0221-011, LGP-0400-002, DECISIONS [824]).
	 *
	 * DATEV fuehrt acht Paare „Beleginfo - Art/Inhalt“ (Felder 21 bis 36; Art hoechstens 20, Inhalt hoechstens 210
	 * Zeichen) und verlangt: „Wenn Sie die Beleginfo nutzen möchten, füllen Sie bitte immer beide Felder.“ Geschrieben
	 * werden nur Paare mit Inhalt, luekenlos ab Feld 21 - eine Zeile ohne Rechnung beginnt mit der Transaktions-ID.
	 * Die Arten stehen hier UND in der unabhaengigen Herleitung der Golden-Dateien (`scripts/generate-expected-csv.mjs`).
	 *
	 * @var array<string, string>
	 */
	public const BELEGINFO_ARTEN = array(
		'order_ref'      => 'Bestellnummer',
		'invoice_date'   => 'Rechnungsdatum',
		'transaction_id' => 'Transaktions-ID',
	);

	/** Ein Beleginfo-Inhalt haelt hoechstens 210 Zeichen (`buchungsstapel-fields.json`, Felder 22 … 36). */
	private const BELEGINFO_MAX = 210;

	/**
	 * Field bounds the official description sets and neither writer enforced
	 * (Befund A3-12). Derived from fixtures/datev/buchungsstapel-fields.json;
	 * FieldRulesTest holds these numbers against that file.
	 */
	private const MAX_AMOUNT_DIGITS  = 10;
	private const MAX_ACCOUNT_DIGITS = 9;

	/**
	 * Write a batch to CP1252 bytes.
	 *
	 * Any InvalidBookingLine of Blaupause 5.2 comes out of write_batch_to
	 * and travels through unchanged; ExportActions catches it and turns its
	 * code into the merchant's sentence (PipelineMessages, LGP-0221-005).
	 *
	 * @param HeaderSettings $header   Validated header settings.
	 * @param BookingLine[]  $lines    Booking lines in final order.
	 * @param string[]       $warnings Collects encoding warnings (characters replaced by '?').
	 * @return string Raw file bytes (CP1252, CRLF).
	 *
	 * @throws \RuntimeException When the memory stream cannot be opened or read.
	 */
	public function write_batch( HeaderSettings $header, array $lines, array &$warnings = array() ): string {
		// Kept for the golden tests and every caller that really wants the
		// bytes; it is the streaming writer with a memory stream underneath,
		// so the two cannot drift apart. php://temp spills to disk past a
		// couple of megabytes, which is the point of Befund A1-06.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- php://temp is a MEMORY stream, not a file: WP_Filesystem has no stream API and cannot open one. Its put_contents() takes the finished string, which is exactly the whole-file buffering Befund A1-06 removed.
		$handle = fopen( 'php://temp', 'r+b' );
		if ( false === $handle ) {
			// LGP-0221-003: ein Speicherstrom ist nicht das Uploads-Verzeichnis - sein Scheitern ist keine Frage der Rechte.
			throw new \RuntimeException( Schreibfehler::TEMP );
		}
		try {
			$this->write_batch_to( $handle, $header, $lines, $warnings );
			rewind( $handle );
			$bytes = stream_get_contents( $handle );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- closes the memory stream opened above; WP_Filesystem never held it.
			fclose( $handle );
		}
		if ( false === $bytes ) {
			throw new \RuntimeException( Schreibfehler::TEMP );
		}
		return $bytes;
	}

	/**
	 * Write a batch row by row into an open stream.
	 *
	 * Befund A1-06: the batch used to be built as ONE string of every row,
	 * then handed to an encoder that split it into one PHP string per
	 * character, and the result was held a third time while the ZIP was
	 * built. Blaupause 8.2 asks for the opposite in so many words:
	 * "Streaming-Write, keine Voll-Materialisierung im RAM; Speicher <= 64 MB
	 * zusaetzlich". The measured peak was 182 MB.
	 *
	 * A row that violates 5.2 still stops the run - the rows before it are
	 * already in the stream, but that stream is a temporary file that is
	 * discarded, never published (F-P07). Nothing reaches the final path
	 * before the whole batch is written.
	 *
	 * Paket 2, Monatsstand: `$lines` may be a sequence instead of an array -
	 * the lines of a month come out of the line table one by one, and 18 000
	 * of them do not belong in memory at once. An empty sequence is only
	 * noticed after the header; the stream is a temporary file and is
	 * discarded, exactly like the stream of a batch that fails half way.
	 *
	 * Paket 2, Schritt 6.1 (DECISIONS [773]): A month that books nothing but
	 * still owes the Kanzlei its sheet - foreign currency, waived - gets a
	 * batch of header and caption row. The DATEV check program reads it
	 * without a message (design 13, row 7, measured 10.10.2026). Only the
	 * caller that knows the month is empty may ask for it; every other
	 * empty batch is still a mistake and stops here.
	 *
	 * @param resource       $handle   Open, writable stream.
	 * @param HeaderSettings $header   Validated header settings.
	 * @param iterable       $lines    Booking lines in final order.
	 * @param string[]       $warnings Collects encoding warnings (characters replaced by '?').
	 * @param bool           $leer     The month is known to book nothing - an empty batch is wanted.
	 * @return int Bytes written.
	 *
	 * @throws InvalidBookingLine On any line violating Blaupause 5.2.
	 *
	 * @phpstan-param iterable<BookingLine> $lines
	 */
	public function write_batch_to( $handle, HeaderSettings $header, iterable $lines, array &$warnings = array(), bool $leer = false ): int {
		if ( ! $leer && array() === $lines ) {
			throw new InvalidBookingLine( 'A batch must contain at least one booking line.' );
		}
		$unmappable = array();
		$written    = $this->write_row( $handle, $this->header_row( $header ), $unmappable );
		$written   += $this->write_row( $handle, CaptionRow::ROW, $unmappable );
		// The index counts rows, not keys: a sequence from the line table is
		// keyed by its sort key, and "line 2026-01-05|0|…" tells nobody where.
		$index = 0;
		foreach ( $lines as $line ) {
			$written += $this->write_row( $handle, $this->booking_row( $line, $header, $index ), $unmappable );
			++$index;
		}
		if ( 0 === $index && ! $leer ) {
			throw new InvalidBookingLine( 'A batch must contain at least one booking line.' );
		}
		// Befund G9-22: Die Zeichen selbst, nicht nur ihr Satz. Das
		// Begleitblatt hat bis zum 21.09.2026 nur den fertigen Satz bekommen -
		// als gewoehnliche Warnung unter „Hinweise", im selben Wortlaut wie
		// der Abschnitt „Zeichen", der ueber das BLATT spricht. Wer beide
		// Mengen trennen will, braucht die Menge, nicht den Text.
		$this->replaced = $unmappable;
		foreach ( $unmappable as $ch ) {
			// Befund A22a-05: hier stand der Satz ausgeschrieben, obwohl es ihn
			// als geteilte, driftgepruefte Konstante gibt - und dasselbe galt
			// im TypeScript-Zwilling. Die zwei Begleitblaetter riefen die
			// Konstante seit jeher; ausgerechnet die zwei PRODUKTIONSSTELLEN,
			// deren Satz der Kunde auf dem Blatt liest, schrieben ihn selbst.
			// Eine Konstante, die an der Stelle nicht gilt, um derentwillen es
			// sie gibt, ist keine.
			$warnings[] = \Saldofest\Export\CompanionText::say(
				'cp1252_replacement',
				// Befund A03b-01: der Codepunkt, nicht das Zeichen selbst - sonst
				// traegt der Hinweis das Zeichen, das er meldet, durch den
				// Kodierer des Begleitblatts und meldet sich dort ein zweites
				// Mal als nicht darstellbares Zeichen der DATEN.
				array( 'char' => Cp1252::codepoint( $ch ) )
			);
		}
		return $written;
	}

	/**
	 * One row plus its CRLF, encoded and written.
	 *
	 * Encoding per row rather than per file is what keeps the memory flat.
	 * The bytes are identical: a row is a complete UTF-8 string, so no
	 * multi-byte character can be split across the boundary.
	 *
	 * @param resource $handle     Open, writable stream.
	 * @param string   $row        One serialized row without a line ending.
	 * @param string[] $unmappable Collector for replaced characters.
	 * @return int Bytes written.
	 *
	 * LGP-0221-003: Der Code sagt die Ursache. Hier stand fuer jedes Scheitern `uploads_not_writable`, und der Haendler
	 * bat seinen Hoster um Schreibrechte, wenn das Kontingent voll war. PHP nennt beim Scheitern die Fehlernummer;
	 * `Schreibfehler` liest sie: `disk_full` fuer einen vollen Datentraeger, sonst die Rechte - oder, beim Speicherstrom
	 * von `write_batch()`, der temporaere Speicher des Servers.
	 *
	 * @throws \RuntimeException When the stream refuses a write (F-P03).
	 */
	private function write_row( $handle, string $row, array &$unmappable ): int {
		$bytes   = Cp1252::encode( $row . "\r\n", $unmappable );
		$meldung = null;
		$written = Schreibfehler::mit_meldung(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- writes ONE row into a stream the caller owns and keeps open; WP_Filesystem can only write a whole file at once, which would hold the entire Buchungsstapel in memory (Befund A1-06) and would make the partial-write check below impossible.
			static fn() => fwrite( $handle, $bytes ),
			$meldung
		);
		if ( false === $written || strlen( $bytes ) !== $written ) {
			$uri = (string) ( stream_get_meta_data( $handle )['uri'] ?? '' );
			throw new \RuntimeException( Schreibfehler::code( $meldung, str_starts_with( $uri, 'php://' ) ? Schreibfehler::TEMP : Schreibfehler::UPLOADS ) );
		}
		return $written;
	}

	/**
	 * Serialize the 31-field header along DATEV's format description: every
	 * field matches its rule there, and every field is written the way DATEV's
	 * own example header writes it (quoted, bare, or empty).
	 *
	 * @param HeaderSettings $h Validated header settings.
	 */
	private function header_row( HeaderSettings $h ): string {
		return implode(
			';',
			array(
				'"EXTF"',
				'700',
				'21',
				'"Buchungsstapel"',
				'13',
				$h->timestamp17(),
				'',
				// Field 8 "Herkunft": a free mark of up to two characters (DATEV's rule allows any two word
				// characters, its example reads "RE"; the description offers no list to choose from). "BB" is
				// the mark of the product's first name. It stays: every batch since the first one and every
				// golden carries it, and the TypeScript writer writes the same.
				'"BB"',
				'"Saldofest"',
				'""',
				(string) $h->consultant_number,
				(string) $h->client_number,
				$h->fiscal_year_start_field(),
				(string) $h->account_length,
				$h->period_start(),
				$h->period_end(),
				'"' . $h->label() . '"',
				'""',
				'1',
				'0',
				(string) $h->lock_flag,
				'"EUR"',
				'',
				'""',
				'',
				'',
				'"' . $h->skr . '"',
				'',
				'',
				'""',
				// Feld 31 „Anwendungsinformation“: die Fassung, die den Stapel schrieb (Paket 3, LGP-0423-002, [829]).
				'"' . $h->application_info . '"',
			)
		);
	}

	/**
	 * Serialize one booking row with all 125 fields.
	 *
	 * @param BookingLine    $line   The line to serialize.
	 * @param HeaderSettings $header Batch header (period validation).
	 * @param int            $index  Zero-based line index for error messages.
	 */
	private function booking_row( BookingLine $line, HeaderSettings $header, int $index ): string {
		$this->validate_line( $line, $header, $index );

		$set = array(
			self::COL_AMOUNT     => $this->format_amount( $line->amount_cents ),
			self::COL_DC         => self::quote( $line->debit_credit ),
			self::COL_ACCOUNT    => (string) $line->account,
			self::COL_CONTRA     => (string) $line->contra_account,
			self::COL_DOC_DATE   => sprintf( '%02d%02d', $line->document_day, $line->document_month ),
			self::COL_BELEGFELD1 => self::quote( $line->belegfeld1 ),
			self::COL_TEXT       => self::quote( $line->text ),
			// Befund A3-7: column 114 was left empty, and the official
			// description says empty means "nicht definiert; wird automatisch
			// festgeschrieben". A merchant who chose "keine Festschreibung"
			// got his batch locked anyway - and locking is not reversible.
			// The row follows the header flag he set, so the file states what
			// he asked for instead of leaving it to a default that overrides
			// him.
			self::COL_LOCK       => (string) $header->lock_flag,
		);
		if ( null !== $line->bu_key ) {
			$set[ self::COL_BU ] = self::quote( $line->bu_key );
		}
		if ( null !== $line->beleglink_guid ) {
			$set[ self::COL_BELEGLINK ] = self::quote( 'BEDI "' . $line->beleglink_guid . '"' );
		}
		if ( null !== $line->eu_country ) {
			// Befund A3-2: field 40 carries the VAT country code, and the
			// official description names the exceptions to ISO outright -
			// "Griechenland = EL". An OSS line to Greece wrote "GR" into a
			// field that wants "EL", and no check in the tree could see it:
			// the field register gives field 40 a length and no value list.
			$set[ self::COL_EU_COUNTRY ] = self::quote( EuCountries::datev_code( $line->eu_country ) );
		}
		if ( null !== $line->eu_vat_id ) {
			// LGP-0286-008 ([824]): auf einer Zeile fuer die Zusammenfassende Meldung traegt Feld 40 Kuerzel UND Nummer des
			// Abnehmers - „DE133546770“ in den amtlichen Beispielzeilen auf 8125 -, Feld 41 bleibt leer.
			$set[ self::COL_EU_COUNTRY ] = self::quote( $line->eu_vat_id );
		}
		if ( null !== $line->eu_rate ) {
			$set[ self::COL_EU_RATE ] = $this->format_rate( $line->eu_rate );
		}
		$paar = 0;
		foreach ( self::beleginfo( $line ) as $art => $inhalt ) {
			$set[ self::COL_BELEGINFO + 2 * $paar ]     = self::quote( $art );
			$set[ self::COL_BELEGINFO + 2 * $paar + 1 ] = self::quote( $inhalt );
			++$paar;
		}

		$fields = array();
		for ( $n = 1; $n <= self::COLUMN_COUNT; $n++ ) {
			if ( isset( $set[ $n ] ) ) {
				$fields[] = $set[ $n ];
			} else {
				$fields[] = 'Q' === CaptionRow::EMPTY_TEMPLATE[ $n - 1 ] ? '""' : '';
			}
		}
		return implode( ';', $fields );
	}

	/**
	 * Reject lines that violate Blaupause 5.2 with typed errors.
	 *
	 * @param BookingLine    $line   The line to validate.
	 * @param HeaderSettings $header Batch header (period validation).
	 * @param int            $index  Zero-based line index for error messages.
	 *
	 * @throws InvalidBookingLine On any field rule violation.
	 */
	private function validate_line( BookingLine $line, HeaderSettings $header, int $index ): void {
		$at = self::stelle( $index );
		if ( $line->amount_cents <= 0 ) {
			throw new InvalidBookingLine(
				"Amount must be positive, got {$line->amount_cents} at {$at} (Nullbetraege erzeugen keine Zeile).",
				null,
				array(
					'field' => 'Umsatz',
					'line'  => $index + 1,
				)
			);
		}
		if ( 'S' !== $line->debit_credit && 'H' !== $line->debit_credit ) {
			throw new InvalidBookingLine(
				"Soll/Haben-Kennzeichen must be 'S' or 'H' at {$at}.",
				null,
				array(
					'field' => 'Soll/Haben-Kennzeichen',
					'line'  => $index + 1,
				)
			);
		}
		// A booking moves value between two accounts; account == contra is not
		// a booking. Reachable only through a settings mix-up, which R10
		// catches with an actionable message - this is the last line of
		// defence.
		if ( $line->account === $line->contra_account ) {
			throw new InvalidBookingLine(
				"Konto and Gegenkonto are both {$line->account} at {$at}; that is not a booking.",
				null,
				array(
					'field' => 'Konto und Gegenkonto',
					'line'  => $index + 1,
				)
			);
		}
		if ( $line->document_month !== $header->month ) {
			throw new InvalidBookingLine(
				"Belegdatum month {$line->document_month} is outside the batch period {$header->year}-{$header->month} at {$at} (strictly one calendar month per file).",
				null,
				array(
					'field' => 'Belegdatum',
					'line'  => $index + 1,
				)
			);
		}
		$days_in_month = (int) ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $header->year, $header->month ) ) )
			->modify( 'last day of this month' )->format( 'd' );
		if ( $line->document_day < 1 || $line->document_day > $days_in_month ) {
			throw new InvalidBookingLine(
				"Belegdatum day {$line->document_day} is invalid for {$header->year}-{$header->month} at {$at}.",
				null,
				array(
					'field' => 'Belegdatum',
					'line'  => $index + 1,
				)
			);
		}
		// Befund A-12: \w would also allow '_', which the shared rule table and
		// the cleaner (underscore becomes '-', DECISIONS 11) both forbid. The
		// public validator on the website rejected what the writer accepted.
		if ( 1 !== preg_match( '/^[A-Za-z0-9$&%*+\-\/]{1,36}$/D', $line->belegfeld1 ) ) {
			throw new InvalidBookingLine(
				"Belegfeld 1 violates the official charset/length rule at {$at}: '{$line->belegfeld1}'.",
				null,
				array(
					'field' => 'Belegfeld 1',
					'line'  => $index + 1,
				)
			);
		}
		// LGP-0221-004: gemessen wird, was in Feld 14 steht - ẞ wird dort „SS“.
		if ( Cp1252::breite( $line->text ) > self::TEXT_MAX ) {
			throw new InvalidBookingLine(
				"Buchungstext exceeds 60 characters at {$at}.",
				null,
				array(
					'field' => 'Buchungstext',
					'line'  => $index + 1,
				)
			);
		}
		// Befund A-10: a CR or LF here would split the row into two physical
		// lines and ruin the file from that point on. The pipeline cleans, so
		// nothing can reach this - which is exactly why it must stay.
		// preg_match returns FALSE - not 0 - when the subject is not valid
		// UTF-8, and `1 === ` then read that as "no control characters".
		// The run passed this gate and died further down in Cp1252::encode
		// with a TypeError from chr(false). A three-way test refuses the
		// input here, with a name.
		//
		// Befund A3-6 is closed (LGP-0221-005): BookingText::clean repairs
		// invalid UTF-8 once, at the boundary (Cp1252::scrub), the same way as
		// its TypeScript twin; the byte-level fallback is gone. This check
		// stays as the last line of defence.
		$probe = preg_match( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $line->text );
		if ( 1 === $probe ) {
			throw new InvalidBookingLine(
				"Buchungstext contains control characters at {$at}.",
				null,
				array(
					'field' => 'Buchungstext',
					'line'  => $index + 1,
				)
			);
		}
		if ( false === $probe ) {
			throw new InvalidBookingLine(
				"Buchungstext is not valid UTF-8 at {$at}.",
				'invalid_utf8',
				array(
					'field' => 'Buchungstext',
					'line'  => $index + 1,
				)
			);
		}
		if ( null !== $line->bu_key && 1 !== preg_match( '/^\d{1,4}$/D', $line->bu_key ) ) {
			throw new InvalidBookingLine(
				"BU-Schluessel must be 1-4 digits at {$at}: '{$line->bu_key}'.",
				null,
				array(
					'field' => 'BU-Schluessel',
					'line'  => $index + 1,
				)
			);
		}
		if ( null !== $line->eu_country && 1 !== preg_match( '/^[A-Z]{2}$/D', $line->eu_country ) ) {
			throw new InvalidBookingLine(
				"EU country must be a two-letter code at {$at}: '{$line->eu_country}'.",
				null,
				array(
					'field' => 'EU-Land (Feld 40)',
					'line'  => $index + 1,
				)
			);
		}
		// Befund A-12: the range check let 99,995 % through, and formatting
		// rounded it to "100,00" - six characters in a five-character field.
		// Validate what will actually be written, against the official pattern.
		if ( null !== $line->eu_rate ) {
			if ( $line->eu_rate <= 0 || $line->eu_rate >= 100 ) {
				throw new InvalidBookingLine(
					"EU tax rate out of range at {$at}.",
					null,
					array(
						'field' => 'EU-Steuersatz (Feld 41)',
						'line'  => $index + 1,
					)
				);
			}
			$formatted = $this->format_rate( $line->eu_rate );
			if ( 1 !== preg_match( '/^\d{2},\d{2}$/D', $formatted ) ) {
				throw new InvalidBookingLine(
					"EU tax rate {$line->eu_rate} does not fit the official dd,dd field at {$at}.",
					null,
					array(
						'field' => 'EU-Steuersatz (Feld 41)',
						'line'  => $index + 1,
					)
				);
			}
			// Befund A2-21: the upper edge was guarded (99,995 rounds to
			// "100,00", six characters in a five-character field), the lower
			// one was not. A rate above zero but below half a hundredth
			// formats to "00,00" and passes the pattern - an OSS line whose
			// field 41 announces a zero rate to the Kanzlei. Validate what
			// will be WRITTEN, at both ends.
			if ( '00,00' === $formatted ) {
				throw new InvalidBookingLine(
					"EU tax rate {$line->eu_rate} formats to 00,00 at {$at}; the field would claim a zero rate.",
					null,
					array(
						'field' => 'EU-Steuersatz (Feld 41)',
						'line'  => $index + 1,
					)
				);
			}
		}
		if ( null !== $line->beleglink_guid
			&& 1 !== preg_match( '/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}$/D', $line->beleglink_guid ) ) {
			throw new InvalidBookingLine(
				"Beleglink GUID has an invalid format at {$at}.",
				null,
				array(
					'field' => 'Beleglink',
					'line'  => $index + 1,
				)
			);
		}
		$this->check_field_bounds( $line, $header, $index );
		// Befund A03a-09: Die drei OSS-Felder gehören zusammen — und der
		// Schreiber prüfte jedes für sich.
		//
		// 5.5 und 5.6 sagen es als EINE Regel: Eine OSS-Zeile trägt Feld 9
		// „240", Feld 40 das Lieferland und Feld 41 den ausländischen
		// Steuersatz. Die Garantie dafür lag allein in der Pipeline, die sie
		// gemeinsam setzt. Der Schreiber nahm auch ein Land ohne Satz an,
		// einen Satz ohne Land, und eine 240 ohne beides — drei Dateien, die
		// DATEV auf drei verschiedene Arten falsch liest.
		//
		// Die letzte Verteidigungslinie prüft jetzt, was die Regel sagt:
		// alle drei oder keins.
		$hat_land   = null !== $line->eu_country;
		$hat_satz   = null !== $line->eu_rate;
		$ist_oss_bu = in_array( $line->bu_key, self::OSS_BU_KEYS, true );
		if ( $hat_land !== $hat_satz ) {
			throw new InvalidBookingLine(
				"EU country and EU tax rate must appear together at {$at}: " . ( $hat_land ? 'rate missing' : 'country missing' ) . '.',
				null,
				array(
					'field' => 'EU-Felder (40/41)',
					'line'  => $index + 1,
				)
			);
		}
		if ( $hat_land !== $ist_oss_bu ) {
			throw new InvalidBookingLine(
				'An OSS line carries BU key ' . implode( ' or ', self::OSS_BU_KEYS ) . " together with the EU fields at {$at}: " . ( $ist_oss_bu ? 'EU fields missing' : 'BU key missing' ) . '.',
				null,
				array(
					'field' => 'BU-Schluessel (Feld 9)',
					'line'  => $index + 1,
				)
			);
		}
		$this->validate_zm_und_beleginfo( $line, $index );
	}

	/**
	 * Feld 40 mit USt-IdNr. und die Beleginfo (Paket 3, LGP-0286-008, LGP-0221-011, LGP-0400-002, DECISIONS [824]).
	 *
	 * Feld 40 traegt auf einer OSS-Zeile das Land, auf einer Zeile fuer die Zusammenfassende Meldung Land und Nummer des
	 * Abnehmers - nie beides, und nie eine Nummer auf einer OSS-Zeile: Feld 41 und der Schluessel 240/250 gehoeren zur
	 * OSS-Zeile, die ZM-Zeile bucht ohne Schluessel auf das Automatikkonto. Die Nummer hat die Form der amtlichen
	 * Beschreibung - zwei Buchstaben eines anderen EU-Staats (Griechenland EL, Nordirland XI) und hoechstens 13 Stellen.
	 * Geprueft wird hier gegen die Laenderliste selbst, nicht gegen `UstId`, das die Nummer bildet (Muster P06).
	 *
	 * @param BookingLine $line  Die Zeile.
	 * @param int         $index Null-basierte Stelle.
	 *
	 * @throws InvalidBookingLine Wenn Feld 40 oder eine Beleginfo nicht passt.
	 */
	private function validate_zm_und_beleginfo( BookingLine $line, int $index ): void {
		$at = self::stelle( $index );
		if ( null !== $line->eu_vat_id ) {
			$kuerzel = array_map( array( EuCountries::class, 'datev_code' ), array_merge( EuCountries::CODES, EuCountries::GEMEINSCHAFTSGEBIETE ) );
			if ( strlen( $line->eu_vat_id ) > 15
				|| 1 !== preg_match( '/^[A-Z]{2}[A-Z0-9+*]{2,13}$/D', $line->eu_vat_id )
				|| ! in_array( substr( $line->eu_vat_id, 0, 2 ), $kuerzel, true ) ) {
				throw new InvalidBookingLine(
					"Field 40 must carry the country code of another EU state and at most 13 characters of VAT id at {$at}: '{$line->eu_vat_id}'.",
					null,
					array(
						'field' => 'EU-Land u. UStID (Feld 40)',
						'line'  => $index + 1,
					)
				);
			}
			if ( null !== $line->eu_country || null !== $line->eu_rate || in_array( $line->bu_key, self::OSS_BU_KEYS, true ) ) {
				throw new InvalidBookingLine(
					"A VAT id in field 40 belongs to a line for the recapitulative statement, not to an OSS line, at {$at}.",
					null,
					array(
						'field' => 'EU-Land u. UStID (Feld 40)',
						'line'  => $index + 1,
					)
				);
			}
		}
		if ( null !== $line->invoice_date
			&& ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $line->invoice_date, $teile ) || ! checkdate( (int) $teile[2], (int) $teile[3], (int) $teile[1] ) ) ) {
			throw new InvalidBookingLine(
				"Beleginfo Rechnungsdatum is not a calendar day at {$at}: '{$line->invoice_date}'.",
				null,
				array(
					'field' => 'Beleginfo',
					'line'  => $index + 1,
				)
			);
		}
		foreach ( array( $line->order_ref, $line->transaction_id ) as $inhalt ) {
			if ( null === $inhalt ) {
				continue;
			}
			// DATEV: beide Felder eines Paars oder keines - ein leerer Inhalt waere eine Art ohne Inhalt.
			$probe = preg_match( '/[\x{0000}-\x{001F}\x{007F}-\x{009F}]/u', $inhalt );
			if ( '' === $inhalt || 0 !== $probe || Cp1252::breite( $inhalt ) > self::BELEGINFO_MAX ) {
				throw new InvalidBookingLine(
					"Beleginfo must be 1 to 210 characters without control characters at {$at}.",
					null,
					array(
						'field' => 'Beleginfo',
						'line'  => $index + 1,
					)
				);
			}
		}
	}

	/**
	 * Die Beleginfo-Paare einer Zeile, die geschrieben werden - Art => Inhalt, in der Reihenfolge von `BELEGINFO_ARTEN`.
	 *
	 * Das Rechnungsdatum steht in der Datei, wie ein Mensch es liest: TT.MM.JJJJ.
	 *
	 * @param BookingLine $line Die Zeile.
	 * @return array<string, string>
	 */
	private static function beleginfo( BookingLine $line ): array {
		$werte = array(
			'order_ref'      => $line->order_ref,
			'invoice_date'   => $line->invoice_date,
			'transaction_id' => $line->transaction_id,
		);
		$paare = array();
		foreach ( self::BELEGINFO_ARTEN as $feld => $art ) {
			$wert = $werte[ $feld ];
			if ( null === $wert ) {
				continue;
			}
			$paare[ $art ] = 'invoice_date' === $feld
				? substr( $wert, 8, 2 ) . '.' . substr( $wert, 5, 2 ) . '.' . substr( $wert, 0, 4 )
				: $wert;
		}
		return $paare;
	}

	/**
	 * Wo eine Zeile steht, in beiden Zaehlweisen (LGP-0221-008).
	 *
	 * Bis zum 17.10.2026 nannte der Text „line 0“ fuer die erste Buchungszeile, der Kontext `line: 1` - der Bildschirm
	 * sagte „Zeile 1“, die Diagnosedatei „line 0“, fuer dieselbe Zeile. Jetzt zaehlen beide ab eins, und der Text nennt
	 * die Zeile der Datei dazu: Vor den Buchungen stehen Kopf und Spaltenzeile.
	 *
	 * @param int $index Null-basierte Stelle unter den Buchungszeilen.
	 */
	private static function stelle( int $index ): string {
		return 'booking line ' . ( $index + 1 ) . ', file line ' . ( $index + 3 );
	}

	/**
	 * The bounds the official description sets and neither writer checked
	 * (Befund A3-12, A3-5).
	 *
	 * Four of them: the digits before the comma of the amount, and for both
	 * accounts the sign, the nine digits of the field and the length the
	 * header announces. The account length against header column 14 is the
	 * only CROSS-FIELD rule in the format we produce: one digit more than the
	 * header announces is a personal account (debtor or creditor) and allowed;
	 * two more are not a long account, they are a wrong one (LGP-0221-005).
	 *
	 * LGP-0207-009: Hier standen sechs, und „every one is a value that would
	 * reach a filed DATEV file“. Zwei konnten nie anschlagen: Die Laenge des
	 * Beleglinks (210) und des EU-Landes (15) legt die Formregel davor fest -
	 * eine GUID ergibt immer `BEDI "…"` mit 43 Zeichen, ein Land immer zwei
	 * Grossbuchstaben. Beide Zweige sind weg; dass die Form die Grenze haelt,
	 * haelt `FieldBoundsTest::test_the_rule_in_front_keeps_both_bounds_out_of_reach`
	 * gegen das eingefrorene Register.
	 *
	 * @param BookingLine    $line   The line to validate.
	 * @param HeaderSettings $header Batch header.
	 * @param int            $index  Zero-based line index.
	 *
	 * @throws InvalidBookingLine When a field would exceed its official size.
	 */
	private function check_field_bounds( BookingLine $line, HeaderSettings $header, int $index ): void {
		$at     = self::stelle( $index );
		$parts  = explode( ',', $this->format_amount( $line->amount_cents ) );
		$digits = strlen( (string) $parts[0] );
		if ( $digits > self::MAX_AMOUNT_DIGITS ) {
			throw new InvalidBookingLine(
				"Umsatz has {$digits} digits before the comma at {$at}, the field holds " . self::MAX_AMOUNT_DIGITS . '.',
				null,
				array(
					'field' => 'Umsatz',
					'line'  => $index + 1,
				)
			);
		}
		$accounts = array(
			'Konto'      => $line->account,
			'Gegenkonto' => $line->contra_account,
		);
		foreach ( $accounts as $name => $account ) {
			if ( $account <= 0 ) {
				throw new InvalidBookingLine(
					"{$name} must be positive at {$at}, got {$account}.",
					null,
					array(
						'field' => $name,
						'line'  => $index + 1,
					)
				);
			}
			$length = strlen( (string) $account );
			if ( $length > self::MAX_ACCOUNT_DIGITS ) {
				throw new InvalidBookingLine(
					"{$name} has {$length} digits at {$at}, the field holds " . self::MAX_ACCOUNT_DIGITS . '.',
					null,
					array(
						'field' => $name,
						'line'  => $index + 1,
					)
				);
			}
			if ( $length > $header->account_length + 1 ) {
				throw new InvalidBookingLine(
					"{$name} {$account} has {$length} digits at {$at}, but the header announces {$header->account_length}-digit accounts.",
					null,
					array(
						'field' => $name,
						'line'  => $index + 1,
					)
				);
			}
		}
	}

	/**
	 * Cents to the DATEV amount format: comma decimal, two places, no
	 * thousands separators, always positive.
	 *
	 * @param int $cents Amount in cents.
	 */
	private function format_amount( int $cents ): string {
		return intdiv( $cents, 100 ) . ',' . sprintf( '%02d', $cents % 100 );
	}

	/**
	 * EU rate as dd,dd (official regex ^\d{2}[,]\d{2}$).
	 *
	 * @param float $rate Tax rate in percent.
	 */
	private function format_rate( float $rate ): string {
		// Befund A3-9: the TypeScript twin used Math.round, which neither
		// pre-rounds to 15 significant digits nor rounds away from zero. For
		// 19,995 the two wrote "20,00" and "19,99" into the same field of the
		// same shop. One rule, generated for both.
		$cents = TextRules::round_half_away_from_zero( $rate * 100 );
		return sprintf( '%02d,%02d', intdiv( $cents, 100 ), $cents % 100 );
	}

	/**
	 * Quote a text field, doubling inner quotation marks.
	 *
	 * @param string $value Field content without surrounding quotes.
	 */
	private static function quote( string $value ): string {
		return '"' . str_replace( '"', '""', $value ) . '"';
	}
}
