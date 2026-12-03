<?php
/**
 * The things this plugin prints that are not just digits (Befund 6-19, in
 * der Sprachfrage korrigiert am 07.09.2026).
 *
 * BEFUND P-8-027: DIE BEGRUENDUNG STEHT JETZT AM KLASSENKOPF - Wort fuer Wort
 * dieselbe. Der amtliche Pruefer des Verzeichnisses sucht den Riegel
 * `defined( 'ABSPATH' )` nur in den ERSTEN 50 ZEILEN einer Datei und zaehlt
 * Kommentarzeilen mit. Der Dateikopf war 55 Zeilen lang und schob den Riegel
 * auf Zeile 61 - also meldete der Pruefer eine fehlende Sperre an einer Datei,
 * die sie hat, und zwar als FEHLER. `PackageContractTest` haelt seither jede
 * ausgelieferte Datei bei hoechstens Zeile 45.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Rendering of the values the admin screens show - in the plugin's own
 * language, not the site's. (Geldbetraege schreibt `Money::format_de()`.)
 *
 * Month names stood twice in the tree as hard-coded German arrays - once in
 * ExportPage::render_success(), once in AbgleichTab::period_label() - and a
 * third German name for the same month would have been nobody's fault in
 * particular. Counts were printed with `(string)`, so a shop with 1.200
 * orders read "1200". And one delivery timestamp went to the screen exactly
 * as it stands in the database: UTC, ISO, with a T in the middle.
 *
 * DIE ERSTE ANTWORT DARAUF WAR HALB RICHTIG. Sie lautete: `wp_date()`,
 * `number_format_i18n()` und `wp_sprintf_l()` - was WordPress kann. Die drei
 * schreiben aber in der Sprache DER WEBSITE, und jede andere Zeichenkette
 * dieses Plugins kommt aus SEINER Textdomain. Auf einem englischen
 * WordPress - und deutsche Haendler installieren WordPress verbreitet auf
 * Englisch - stand danach woertlich dies auf dem Bildschirm:
 *
 *     June 2026   |   Ausstehend   |   In der App ansehen
 *
 * Ein deutscher Satz mit einem englischen Monat darin. Beim Geldbetrag wurde
 * daraus mehr als eine Unschoenheit: `number_format_i18n()` schreibt auf
 * einem en_US-System "1,234.56 €" - dieselbe Zahl, deren Komma in einem
 * deutschen Satz tausend Mal weniger bedeutet.
 *
 * GEFUNDEN HAT DAS DIE PLUGIN-REISE, NICHT DIE UNIT-TESTS - und der Grund
 * dafuer steht in `plugin/tests/wp-state-functions.php`: Der Nachbau von
 * `wp_date()` trug einen deutschen Monatsnamen mit dem Kommentar "was
 * `wp_date` fuer eine de_DE-Seite zurueckgibt". Die Annahme war nie
 * abgesichert. Ein Nachbau ist kein Zeuge - der neunte Wiederholungstaeter
 * dieses Repositoriums, hier in eigener Sache.
 *
 * DIE REGEL AB HIER: Was dieses Plugin schreibt, schreibt es in SEINER
 * Sprache. Monatsname, Trennzeichen und Aufzaehlung kommen aus der eigenen
 * Textdomain, genau wie jede andere Zeichenkette. Das bleibt uebersetzbar -
 * wer das Plugin uebersetzt, uebersetzt sie mit, und dann ist der ganze
 * Bildschirm in einer Sprache statt in eineinhalb.
 *
 * Die Zeitzone ist seit Paket 3 ([821]) KEINE Tatsache der Website mehr: Jeder
 * Zeitpunkt steht in Europe/Berlin, der Uhr von Buchungsmonat, Rechnung und
 * Begleitblatt (`datetime_de()`).
 *
 * UND GELDBETRAEGE STEHEN NICHT HIER. Sie schreibt `Money::format_de()`, und
 * zwar in fest deutscher Schreibweise - an zehn Stellen schon vorher, und
 * seit dem 07.09.2026 auch in `RefundNotice`, der einzigen, die
 * `number_format_i18n()` benutzt hatte. Das ist kein Widerspruch zu allem
 * darueber, sondern die zweite Haelfte derselben Trennung: Ein Betrag dieses
 * Produkts ist eine Groesse der deutschen Buchhaltung - er steht so im
 * Buchungsstapel, auf dem Begleitblatt und auf der Rechnung. Anzahl, Monat
 * und Aufzaehlung sind dagegen Oberflaechentext und folgen der Sprache des
 * Plugins. Was nicht sein darf, ist ein DRITTER Weg - deshalb pruefen
 * `OwnLanguageTest` und `plugin-i18n.test.ts` beide Richtungen.
 */
final class Format {

	/**
	 * "Juni 2026" for "2026-06", in the language of the PLUGIN.
	 *
	 * There is no timestamp in here any more, and that removes the trap the
	 * old implementation had to work around: a month rendered from a
	 * timestamp can slip into the month before when a time zone is applied.
	 * A month is a number between 1 and 12; it needs no clock.
	 *
	 * @param string $period YYYY-MM.
	 */
	public static function month_label( string $period ): string {
		$parts = explode( '-', $period );
		if ( 2 !== count( $parts ) ) {
			return $period;
		}
		$year  = (int) $parts[0];
		$month = (int) $parts[1];
		if ( $year < 1970 || $month < 1 || $month > 12 ) {
			return $period;
		}
		$names = self::month_names();
		return sprintf(
			/* translators: 1: month name, 2: four-digit year */
			_x( '%1$s %2$d', 'Monat und Jahr auf den Bildschirmen', 'saldofest' ),
			$names[ $month ],
			$year
		);
	}

	/**
	 * The twelve month names, as translatable strings of this plugin.
	 *
	 * @return array<int, string>
	 */
	private static function month_names(): array {
		return array(
			1  => __( 'Januar', 'saldofest' ),
			2  => __( 'Februar', 'saldofest' ),
			3  => __( 'März', 'saldofest' ),
			4  => __( 'April', 'saldofest' ),
			5  => __( 'Mai', 'saldofest' ),
			6  => __( 'Juni', 'saldofest' ),
			7  => __( 'Juli', 'saldofest' ),
			8  => __( 'August', 'saldofest' ),
			9  => __( 'September', 'saldofest' ),
			10 => __( 'Oktober', 'saldofest' ),
			11 => __( 'November', 'saldofest' ),
			12 => __( 'Dezember', 'saldofest' ),
		);
	}

	/**
	 * A count with the thousands separator of THIS PLUGIN.
	 *
	 * @param int $number The count.
	 */
	public static function count( int $number ): string {
		return number_format( (float) $number, 0, self::decimal_point(), self::thousands_separator() );
	}

	/**
	 * The decimal point of this plugin's language.
	 */
	private static function decimal_point(): string {
		return _x( ',', 'Dezimaltrennzeichen', 'saldofest' );
	}

	/**
	 * The thousands separator of this plugin's language.
	 */
	private static function thousands_separator(): string {
		return _x( '.', 'Tausendertrennzeichen', 'saldofest' );
	}

	/**
	 * Ein reines Datum in deutscher Schreibweise (12.06.2026).
	 *
	 * BEFUND P-10-008: Diese vier Zeilen standen **zweimal**, wortgleich und
	 * beide Male `private`: einmal in `Admin\InvoiceTab` fuer den Bildschirm
	 * und einmal in `Invoice\Cii\PdfRenderer` fuer die Rechnung. Wuerde die
	 * Schreibweise einmal neu entschieden - ausgeschriebener Monat, ISO,
	 * Punkte oder Schraegstriche -, folgte das Blatt dem Bildschirm nicht.
	 *
	 * OHNE WordPress, und das ist der Grund, warum sie hier steht und nicht
	 * bei {@see datetime_de()}: `PdfRenderer` ist die reine Schicht und laeuft
	 * in Proben ohne WordPress. Ein Datum, das schon als `Y-m-d` vorliegt,
	 * braucht weder Zeitzone noch `wp_date()` - es wird umgestellt, nicht
	 * umgerechnet. Was NICHT wie ein ISO-Datum aussieht, kommt unveraendert
	 * zurueck: Lieber die Rohform auf dem Beleg als eine erfundene.
	 *
	 * @param string $iso Datum als `YYYY-MM-DD`.
	 */
	public static function date_de( string $iso ): string {
		$parts = explode( '-', $iso );
		return 3 === count( $parts ) ? "{$parts[2]}.{$parts[1]}.{$parts[0]}" : $iso;
	}

	/**
	 * Ein Zeitpunkt, wie ihn ein Satz nennt: „12.10.2026, 14:05 Uhr“ - unabhängig von der Sprache der Verwaltung
	 * (LGP-5157-004) und seit Paket 3 ([821]) in derselben Uhr wie jede andere Angabe des Plugins, Europe/Berlin.
	 *
	 * Bis zum 12.10.2026 sagten die Hinweise der Leitung „seit 3 Stunden“ über `human_time_diff()`: in der Sprache des
	 * Benutzerkontos („since 3 hours“ mitten im deutschen Satz) und jedes Mal anders, auch wenn sich nichts geändert
	 * hatte. Ein Zeitpunkt bleibt wahr; eine Dauer veraltet beim Lesen.
	 *
	 * @param int $zeitstempel Unix-Sekunden.
	 */
	public static function zeitpunkt_de( int $zeitstempel ): string {
		return self::datetime_de( gmdate( 'Y-m-d H:i:s', $zeitstempel ) );
	}

	/**
	 * Eine Dauer, wie ein Satz sie nennt: „eine Minute“, „7 Minuten“, „2 Stunden“ - gerundet, weil eine Uhrabweichung
	 * keine Sekunden-Genauigkeit verträgt (Paket 2, Schritt 5.2; LGP-0225-017). Unter zwei Stunden in Minuten, darüber in
	 * ganzen Stunden.
	 *
	 * @param int $sekunden Die Dauer, nicht negativ.
	 */
	public static function dauer_de( int $sekunden ): string {
		// Halbe aufwärts, in ganzen Zahlen - eine Dauer ist kein Geldbetrag, braucht aber auch kein `round()`.
		$minuten = max( 1, intdiv( max( 0, $sekunden ) + 30, 60 ) );
		if ( 1 === $minuten ) {
			return __( 'eine Minute', 'saldofest' );
		}
		if ( $minuten < 120 ) {
			return sprintf(
				/* translators: %s: number of minutes */
				_n( '%s Minute', '%s Minuten', $minuten, 'saldofest' ),
				self::count( $minuten )
			);
		}
		$stunden = intdiv( $minuten + 30, 60 );
		return sprintf(
			/* translators: %s: number of hours */
			_n( '%s Stunde', '%s Stunden', $stunden, 'saldofest' ),
			self::count( $stunden )
		);
	}

	/**
	 * Ein gespeicherter UTC-Zeitpunkt, wie ihn ein Bildschirm nennt: „12.06.2026, 10:30 Uhr“ - in der Zeit der
	 * Buchhaltung, Europe/Berlin (Paket 3, [821]; LGP-0220-006, LGP-0227-013).
	 *
	 * Bis zum 17.10.2026 rechnete diese Funktion in die Zeitzone der WEBSITE (`get_date_from_gmt()`), waehrend Monat,
	 * Rechnungsdatum, Nummernkreis und Begleitblatt in Berliner Zeit stehen (Blaupause 4.9, C3-6). Eine englisch
	 * eingerichtete WordPress-Seite steht ab Werk auf UTC: Die Rechnungsansicht nannte dann eine Zustellung am Tag VOR
	 * dem Rechnungsdatum, und „Frühere Exporte“ einen Lauf zwei Stunden frueher als sein eigenes Begleitblatt. Ein
	 * Produkt, eine Uhr - und dieselbe Schreibweise wie das Blatt und der Dienst („…, 10:30 Uhr“, O-1-007).
	 *
	 * @param string $gmt Timestamp as stored, 'Y-m-d H:i:s' in UTC.
	 */
	public static function datetime_de( string $gmt ): string {
		$berlin = self::berlin( $gmt );
		if ( '' === $berlin ) {
			return '';
		}
		return sprintf(
			/* translators: %s: date and time like "12.10.2026, 14:05" */
			__( '%s Uhr', 'saldofest' ),
			$berlin
		);
	}

	/**
	 * Rein und ohne WordPress: ein gespeicherter UTC-Zeitpunkt als „12.06.2026, 10:30“ in Europe/Berlin - die eine
	 * Umrechnung, die Bildschirm und Begleitblatt teilen (Paket 3, [821]; LGP-0224-006). Leer bleibt leer; was sich nicht
	 * lesen laesst, kommt unveraendert zurueck - lieber die Rohform als ein erfundener Zeitpunkt.
	 *
	 * @param string $gmt Timestamp as stored, 'Y-m-d H:i:s' (oder mit T) in UTC.
	 */
	public static function berlin( string $gmt ): string {
		$clean = trim( str_replace( 'T', ' ', $gmt ) );
		if ( '' === $clean ) {
			return '';
		}
		// `date_create()` statt `new`: Eine unlesbare Angabe ist hier kein Fehler, sie kommt unveraendert zurueck - ohne
		// einen Fang, der sie verschwiege (Verbote 11.5).
		$zeit = date_create_immutable( $clean, new \DateTimeZone( 'UTC' ) );
		if ( false === $zeit ) {
			return $gmt;
		}
		return $zeit->setTimezone( new \DateTimeZone( \Saldofest\Export\OrderSnapshots::BUCHUNGSZEITZONE ) )->format( 'd.m.Y, H:i' );
	}

	/**
	 * Der Kalendertag eines Zeitpunkts in Europe/Berlin, „17.10.2026“ (Paket 3, [821]; LGP-0220-006) - umgerechnet,
	 * nicht aus einem UTC-Stempel geschnitten.
	 *
	 * @param int $zeitstempel Unix-Sekunden.
	 */
	public static function tag_de( int $zeitstempel ): string {
		return ( new \DateTimeImmutable( '@' . $zeitstempel ) )
			->setTimezone( new \DateTimeZone( \Saldofest\Export\OrderSnapshots::BUCHUNGSZEITZONE ) )
			->format( 'd.m.Y' );
	}

	/**
	 * "Stripe, PayPal und Klarna" - the enumeration in this plugin's own
	 * language, instead of a hard-coded " und " AND instead of the site's.
	 *
	 * @param array<int, string> $items Already translated labels.
	 */
	public static function enumerate( array $items ): string {
		$items = array_values( array_filter( $items, static fn( string $item ): bool => '' !== $item ) );
		if ( array() === $items ) {
			return '';
		}
		if ( 1 === count( $items ) ) {
			return $items[0];
		}
		$last = (string) array_pop( $items );
		return sprintf(
			/* translators: 1: all items but the last, comma-separated; 2: the last item */
			_x( '%1$s und %2$s', 'Aufzaehlung, letztes Glied', 'saldofest' ),
			implode( _x( ', ', 'Aufzaehlung, Trennzeichen', 'saldofest' ), $items ),
			$last
		);
	}

	/**
	 * Der Titel der Website, wie der Haendler ihn geschrieben hat - fuer jede Stelle ausserhalb von HTML.
	 *
	 * WordPress speichert `blogname` HTML-maskiert (`sanitize_option()` ruft `esc_html()`): Aus „Müller & Söhne“ wird
	 * „Müller &amp; Söhne“. In einer Mail, einem PDF, einem Dateinamen oder der Beschreibung eines Belegpakets ist die
	 * Maskierung ein Fehler, den der Leser sieht. Einmal entschluesselt, nicht zweimal: Wer „&amp;“ wirklich tippt, steht
	 * als „&amp;amp;“ in der Datenbank und bekommt seine vier Zeichen zurueck. Die Leitung zum Dienst entschluesselt
	 * denselben Wert in `Sync\WireConnect::shop_name()`.
	 *
	 * @param string|null $gespeichert Der gespeicherte Titel; null liest `blogname`.
	 */
	public static function seitentitel( ?string $gespeichert = null ): string {
		$roh = $gespeichert ?? (string) get_option( 'blogname', '' );
		return trim( html_entity_decode( $roh, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}
}
