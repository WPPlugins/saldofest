<?php
/**
 * Exact decimal-to-cents parsing (Blaupause 5.6.1: never via float).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Money helpers. All plugin amounts are integer cents (Blaupause 11.2).
 */
final class Money {

	/**
	 * The scale of a sub-cent amount: micro-euro, six decimals (R3-07).
	 *
	 * WooCommerce holds an item total with as many decimals as the shop
	 * configures, and with `woocommerce_tax_round_at_subtotal` it holds the
	 * item TAX unrounded. Anything that has to be summed before it is
	 * rounded is parsed at this scale; six decimals is what WooCommerce's own
	 * rounding precision uses, and a hundredth of a cent per item is far
	 * below the cent that any bookkeeping rule can see.
	 */
	public const SUBCENT_SCALE = 6;

	/**
	 * U+00A0 NO-BREAK SPACE, written as bytes so no editor can turn it into
	 * an ordinary space.
	 */
	public const NBSP = "\xC2\xA0";

	/**
	 * Parse a decimal string (or numeric) into integer cents without float
	 * arithmetic on the value itself. More than two decimals are rounded on
	 * the third decimal, AWAY FROM ZERO (WooCommerce item precision).
	 *
	 * Befund A22a-04: Hier stand "half-up", und das ist ein anderes
	 * Verfahren. Half-up rundet zur groesseren Zahl hin, also -12,345 auf
	 * -12,34; dieser Code rundet den BETRAG auf und gibt ihm das Vorzeichen
	 * zurueck, also -12,35. Auf der positiven Seite sind die beiden dasselbe,
	 * und genau deshalb faellt der Unterschied nie auf. Der Code bleibt - er
	 * ist der, den der Dienst spiegelt (R3-04,
	 * `TextRules::round_half_away_from_zero`) - der Satz wird wahr.
	 *
	 * An empty string is a legitimate zero: WooCommerce returns '' for a
	 * field that is simply not set. `null` is not - it means the caller had
	 * no value at all, and answering 0 would turn a missing amount into a
	 * booked one (Befund A1-08).
	 *
	 * @param string|int|float $value Decimal value, e.g. "119.00" or "-3.31".
	 *
	 * @throws \InvalidArgumentException When the value is null or not a decimal amount.
	 */
	public static function to_cents( $value ): int {
		return self::to_scaled( $value, 2 );
	}

	/**
	 * The same parser at a freely chosen scale (Befund R3-07).
	 *
	 * `to_cents()` is this function at scale 2. It exists because rounding
	 * EVERY item to a cent and then comparing the sum against the order is a
	 * different arithmetic than summing first and rounding once: ten items of
	 * 0,105 EUR are 1,05 EUR, but ten times 11 cents are 1,10 EUR. The
	 * reconciliation of the tax buckets sums at SUBCENT_SCALE and rounds once
	 * per bucket, so the rounding bound of DECISIONS [209] - one cent per
	 * independently rounded value - is true again by construction.
	 *
	 * @param mixed $value Decimal value - string, int or float; anything else is refused (LGP-0402-004).
	 * @param int   $scale Number of decimals to keep.
	 *
	 * @throws \InvalidArgumentException When the value is null, not a decimal amount, or too large for this machine.
	 */
	public static function to_scaled( $value, int $scale ): int {
		if ( $scale < 0 ) {
			throw new \InvalidArgumentException( 'Scale must not be negative' );
		}
		if ( is_int( $value ) ) {
			return $value * ( 10 ** $scale );
		}
		// Befund A1-08: `null` used to become 0 through `(string) null`.
		// An empty WooCommerce field is a legitimate zero - `get_shipping_tax()`
		// returns '' on an order without shipping tax, and that IS nothing.
		// `null` is different: it means the caller had no value at all, and
		// answering 0 turns a missing amount into a booked one.
		if ( null === $value ) {
			throw new \InvalidArgumentException( 'Amount is null, not an empty field' );
		}
		// Paket 3 (LGP-0402-004): `(string) true` ist „1“ - ein Wahrheitswert wurde zu 100 Cent, ein Array zu einer Warnung.
		// Der Dienst lehnt das ab (`parseDecimalToCents`); dasselbe hier.
		if ( is_bool( $value ) || is_array( $value ) || is_object( $value ) ) {
			throw new \InvalidArgumentException( 'A ' . gettype( $value ) . ' is not an amount' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- developer-facing, never echoed as HTML.
		}
		// Befund C1-7: `number_format( $value, 4 )` was a FIRST rounding, and
		// the digit rule below is a second - 1,23495 became 124 cents as a
		// number and 123 as the string it came from. A float is turned into
		// its decimal notation and nothing else; the one rounding is the one
		// below, at the digit the scale decides on. (A float still has to be
		// accepted: JSON has no integer type, so 119 arrives as 119.0 over
		// the wire).

		/*
		 * Befund A22a-04: Die Wandlung war `(string) $value`, und die folgt
		 * der ini-Direktive `precision`. Die setzt der WIRT, nicht dieses
		 * Plugin. Im eigenen Bild gemessen:
		 *
		 *   precision=14 (Vorgabe)  (string) 2.675        -> "2.675"
		 *   precision=17            (string) 2.675        -> "2.6749999999999998"
		 *   precision=6             (string) 99999999.99  -> "1.0E+8"
		 *
		 * Die erste Zeile ergibt 268 Cent, die zweite 267 - und die dritte
		 * ist gar keine Dezimalzahl mehr, also eine Ausnahme mitten im
		 * Export. Zwei Shops mit demselben Warenkorb buchen verschieden, und
		 * der Unterschied steht in keiner Datei dieses Projekts. Dieselbe
		 * Klasse von Abhaengigkeit, die `d13e9d6` aus der Satznormalisierung
		 * entfernt hat: die Regel gehoert dem Code, nicht dem Interpreter.
		 */
		$str = is_float( $value ) ? self::shortest_decimal( $value ) : trim( (string) $value );
		if ( '' === $str ) {
			return 0;
		}
		if ( 1 !== preg_match( '/^(-?)(\d+)(?:\.(\d+))?$/', $str, $m ) ) {
			// Non-numeric input is a data error; surface it loudly. The
			// message is developer-facing and never echoed as HTML.
			throw new \InvalidArgumentException( "Not a decimal amount: '{$str}'" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- developer-facing, never echoed as HTML.
		}
		$sign     = '-' === $m[1] ? -1 : 1;
		$whole    = self::whole_within_reach( $m[2], $scale, $str );
		$fraction = $m[3] ?? '';
		// One digit more than the scale, so the last one decides - and it
		// decides on the MAGNITUDE, which is what makes it away from zero.
		$fraction = substr( $fraction . str_repeat( '0', $scale + 1 ), 0, $scale + 1 );
		$units    = $whole * ( 10 ** $scale ) + intdiv( (int) $fraction, 10 );
		if ( ( (int) $fraction ) % 10 >= 5 ) {
			++$units;
		}
		return $sign * $units;
	}

	/**
	 * Die kuerzeste Dezimalschreibweise, die diesen Float wieder ergibt
	 * (Befund A22a-04).
	 *
	 * `sprintf` mit AUSGESCHRIEBENER Stellenzahl beachtet die ini-Direktive
	 * `precision` nicht - das ist der ganze Punkt. Gesucht wird die kuerzeste
	 * Fassung, die beim Zurueckwandeln wieder genau diesen Float ergibt: Fuer
	 * 2.675 ist das "2.675" und nicht "2.6749999999999998", denn beide
	 * Zeichenketten werden zu demselben Float, und die kuerzere ist die, die
	 * jemand eingegeben hat.
	 *
	 * Sie ist damit dieselbe Antwort, die PHP unter `precision=-1` von sich
	 * aus gaebe - nur eben unter JEDER Einstellung.
	 *
	 * `%F` schreibt nie in Exponentialschreibweise. Ein Wert, der sich so
	 * nicht darstellen laesst (INF, NAN), kommt als "INF"/"NAN" zurueck und
	 * faellt am Muster des Aufrufers auf - laut, wie es sich gehoert.
	 *
	 * @param float $value The value.
	 *
	 * @throws \InvalidArgumentException When the value is not finite.
	 */
	private static function shortest_decimal( float $value ): string {
		if ( ! is_finite( $value ) ) {
			// `sprintf` gaebe "INF"/"NAN" zurueck, und das Muster des
			// Aufrufers wiese es ab. Hier zu enden ist nur deutlicher.
			throw new \InvalidArgumentException( 'Amount is not a finite number' );
		}
		// 17 signifikante Stellen stellen jeden Double eindeutig dar; mehr
		// Nachkommastellen koennen die Antwort nicht mehr aendern.
		for ( $digits = 0; $digits < 17; $digits++ ) {
			$candidate = sprintf( '%.' . $digits . 'F', $value );
			if ( (float) $candidate === $value ) {
				return $candidate;
			}
		}
		return sprintf( '%.17F', $value );
	}

	/**
	 * Der ganzzahlige Teil - oder eine Ausnahme, wenn er auf dieser Maschine
	 * nicht mehr genau darstellbar ist (Befund A22a-04).
	 *
	 * Diese Schranke stand vorher nirgends, und das war auf dem
	 * Zeichenketten-Weg schon immer eine Luecke: `(int) "99999999999999999999"`
	 * ist stumm `PHP_INT_MAX`. Seit ein Float in Dezimalschreibweise gelesen
	 * wird, erreicht ihn auch 1e20 - frueher wurde daraus "1.0E+20" und damit
	 * eine Ausnahme.
	 *
	 * Verglichen wird als ZEICHENKETTE, denn die Zahl in einen Integer zu
	 * wandeln, um zu pruefen, ob sie hineinpasst, waere die Frage mit sich
	 * selbst beantwortet.
	 *
	 * @param string $digits The whole part, digits only.
	 * @param int    $scale  The scale it will be multiplied by.
	 * @param string $str    The original string, for the message.
	 *
	 * @throws \InvalidArgumentException When the value does not fit.
	 */
	private static function whole_within_reach( string $digits, int $scale, string $str ): int {
		$max   = (string) intdiv( PHP_INT_MAX, 10 ** $scale );
		$value = ltrim( $digits, '0' );
		if ( '' === $value ) {
			return 0;
		}
		if ( strlen( $value ) > strlen( $max ) || ( strlen( $value ) === strlen( $max ) && $value > $max ) ) {
			throw new \InvalidArgumentException( "Amount is too large for this machine: '{$str}'" ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- developer-facing, never echoed as HTML.
		}
		return (int) $value;
	}

	/**
	 * Eine Differenz, die eine Rundung erklaeren kann - oder `null`.
	 *
	 * Befund D-2-032 (21.09.2026). Diese Regel stand bis dahin als private
	 * Methode in `OrderInvoiceData` und gab **eine Null mit zwei Bedeutungen**
	 * zurueck: "keine Rundung noetig" und "zu gross fuer Rundung". Der einzige
	 * Aufrufer verrechnete beide gleich, und das war richtig - eine
	 * Kundenrechnung hat keinen Ort, an dem sie eine Korrektur offenlegen
	 * koennte, also bleibt im zweiten Fall der Zahlbetrag stehen und F-E01
	 * faellt. Falsch gebucht wurde nie etwas.
	 *
	 * **Die Falle war der naechste Aufrufer**: Wer die Null als "geprueft und
	 * in Ordnung" liest, liegt in der Haelfte der Faelle falsch. Deshalb
	 * antwortet die Regel jetzt `null`, wenn eine Differenz keine Rundung ist,
	 * und `0` nur, wenn es wirklich nichts zu runden gibt - und sie steht bei
	 * den anderen Geldregeln, nicht in der Abbildung einer Bestellung.
	 *
	 * Die Schranke ist ein halber Cent je unabhaengig gerundetem Wert, also
	 * hoechstens `intdiv($rounded_values, 2)` ganze Cent.
	 *
	 * Paket 3 (LGP-0256-002, [829]): Hier stand `intdiv($rounded_values, 2) + 1`
	 * mit demselben Satz davor - ein fester Zusatzcent, den der Satz nicht
	 * erklaerte und den keine Rundung erklaert. Er deckte etwas anderes zu:
	 * Der Aufrufer zaehlte je Steuersatz EINEN Wert, obwohl er zwei je
	 * Steuerzeile umrechnet (Steuer und Versandsteuer), und die Bestellsumme
	 * selbst, die WooCommerce einmal rundet, zaehlte er gar nicht. Jetzt
	 * zaehlt der Aufrufer jeden Wert, den er wirklich umrechnet, und die Regel
	 * traegt genau, was ihr Satz sagt. Fuer eine Bestellung mit einem
	 * Steuersatz ist das Ergebnis dasselbe wie vorher; ohne einen einzigen
	 * gerundeten Wert gibt es nichts zu runden.
	 *
	 * @param int $delta          Die Differenz in Cent.
	 * @param int $rounded_values Wie viele Werte unabhaengig gerundet wurden - jeder, den der Aufrufer in Cent umrechnet,
	 *                            und die Summe, gegen die er vergleicht.
	 * @return int|null Der Rundungsbetrag, oder `null`, wenn die Differenz
	 *                  keine Rundung mehr ist.
	 */
	public static function rounding_within_reach( int $delta, int $rounded_values ): ?int {
		if ( 0 === $delta ) {
			return 0;
		}
		$reach = intdiv( max( 0, $rounded_values ), 2 );
		if ( abs( $delta ) > $reach ) {
			return null;
		}
		return $delta;
	}

	/**
	 * A sub-cent amount rounded to cents, away from zero (Befund R3-07).
	 *
	 * Befund A22a-04: Hier stand "half-up". `intdiv( $abs + intdiv( $factor,
	 * 2 ), $factor )` rechnet auf dem BETRAG und gibt ihm das Vorzeichen
	 * zurueck - das ist dasselbe Verfahren wie in `to_scaled`, und es heisst
	 * anders, als es hiess.
	 *
	 * @param int $units A value in `10 ** -$scale` euros.
	 * @param int $scale The scale `$units` is expressed in, at least 2.
	 *
	 * @throws \InvalidArgumentException When the scale is finer than cents.
	 */
	public static function scaled_to_cents( int $units, int $scale ): int {
		if ( $scale < 2 ) {
			throw new \InvalidArgumentException( 'Scale is coarser than cents' );
		}
		$factor = 10 ** ( $scale - 2 );
		$sign   = $units < 0 ? -1 : 1;
		$abs    = abs( $units );
		return $sign * intdiv( $abs + intdiv( $factor, 2 ), $factor );
	}

	/**
	 * Ein Betrag als Dezimalzeichenkette - unabhaengig vom Interpreter
	 * (Befund A22b-03).
	 *
	 * Die eine Art, einen Geldwert zu Text zu machen. Wer `(string) $wert`
	 * schreibt, bekommt die Schreibweise, die die ini-Direktive `precision`
	 * des WIRTS bestimmt: Aus 2.675 wird unter `precision=17`
	 * "2.6749999999999998" und unter `precision=6` aus 99999999.99 die
	 * Exponentialschreibweise "1.0E+8".
	 *
	 * Fuer eine Zeichenkette ist das die Zeichenkette selbst - sie hat schon
	 * eine Schreibweise, und eine zweite daraufzulegen waere die Rundung, die
	 * 5.6.1 ausschliesst.
	 *
	 * @param string|int|float $value Decimal value.
	 *
	 * @throws \InvalidArgumentException When the value is not a finite number.
	 */
	public static function decimal( $value ): string {
		if ( is_float( $value ) ) {
			return self::shortest_decimal( $value );
		}
		return trim( (string) $value );
	}

	/**
	 * Cents to a German-formatted amount for UI output (1.234,56).
	 *
	 * @param int $cents Amount in integer cents.
	 */
	public static function format_de( int $cents ): string {
		return number_format( $cents / 100, 2, ',', '.' );
	}

	/**
	 * Cents to an amount with its currency sign for UI output (1.234,56 €).
	 *
	 * The space before the sign is a no-break space, so a narrow column or a
	 * phone screen never puts the sign on a line of its own.
	 *
	 * @param int $cents Amount in integer cents.
	 */
	public static function format_eur( int $cents ): string {
		return self::format_de( $cents ) . self::NBSP . '€';
	}

	/**
	 * Cents to an amount in whole euros for a limit or an example in a sentence (100.000 €, 250 €).
	 *
	 * A limit of the law reads as the law writes it, without ",00". An amount
	 * with cents keeps them - nothing is rounded. Joined like `format_eur()`,
	 * by a no-break space.
	 *
	 * @param int $cents Amount in integer cents.
	 */
	public static function format_eur_ganz( int $cents ): string {
		if ( 0 !== $cents % 100 ) {
			return self::format_eur( $cents );
		}
		return number_format( intdiv( $cents, 100 ), 0, ',', '.' ) . self::NBSP . '€';
	}

	/**
	 * Cents to an amount in the currency of the document (1.234,56 € or 1.234,56 CHF).
	 *
	 * Euro takes its sign, any other currency its ISO code - joined, like
	 * `format_eur()`, by a no-break space.
	 *
	 * @param int    $cents    Amount in integer cents.
	 * @param string $currency ISO 4217 code; empty means euro.
	 */
	public static function format_currency( int $cents, string $currency ): string {
		$code = strtoupper( trim( $currency ) );
		return '' === $code || 'EUR' === $code ? self::format_eur( $cents ) : self::format_de( $cents ) . self::NBSP . $code;
	}
}
