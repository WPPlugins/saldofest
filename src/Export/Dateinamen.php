<?php
/**
 * Die Namen der drei Dateien, die den Shop verlassen (Befund P-9-072).
 *
 * WARUM ES DIESE DATEI GIBT. Bis zum 22.09.2026 wurden die drei Namen an
 * **neun** Stellen unabhaengig mit `sprintf()` gebaut - im Export, im
 * Download, auf der Exportseite und im Abgleich-Reiter. Drei davon schrieben
 * den Monat als `%s%s`, drei als `%04d%02d`, eine liess den Bindestrich aus
 * einer ISO-Periode heraus. Neun Bauplaetze fuer drei Namen sind acht zu
 * viel: Wer einen aendert, aendert die anderen nicht.
 *
 * UND SIE TRUGEN KEIN MANDANTENMERKMAL (Befunde R-106 und R-113). Eine
 * Kanzlei mit dreissig Mandanten bekommt dreissig Dateien namens
 * `EXTF_Saldofest_202606_L1.csv` - im selben Posteingang, im selben Ordner,
 * am selben Tag. DATEV benennt seine eigenen Dateien nach Berater und
 * Mandant. Das Merkmal steht HINTER `EXTF_Saldofest_`, nie davor: Die
 * DATEV-Formatbeschreibung verlangt das feste Dateinamens-Praefix „EXTF_“
 * ([787]). Paket 3 (LGP-2110-001, [818]): Hier stand, der Import lese
 * ohnehin den Inhalt, ein Praefix sei also gefahrlos - genau die Stelle,
 * an der ein Merkmal den Import bricht.
 *
 * DAS PRAEFIX STEHT NUR DA, WO ES ETWAS UNTERSCHEIDET. Solange der Haendler
 * die Platzhalter 99999/1 fuehrt - und das tut er, bis seine Kanzlei ihm die
 * echten Nummern nennt -, unterscheidet es nichts: Dreissig Mandanten mit
 * 99999/1 haetten wieder dreissig gleiche Namen, nur laenger. Bis dahin
 * steht seit Paket 2, Schritt 7.1 der Titel der Website da - wie im Dienst
 * (`fixtures/dateinamen-faelle.json`); ohne ihn bleibt der Name der alte.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

use Saldofest\Settings;

/**
 * Die drei Namen, unter denen eine Datei den Shop verlaesst.
 *
 * Ein Bauplatz statt neun, und ein Mandantenmerkmal dort, wo es
 * unterscheidet. Der Kopf dieser Datei sagt, warum.
 */
final class Dateinamen {

	/**
	 * Die Berater-/Mandantennummer, die DATEV als Platzhalter vorsieht.
	 *
	 * Sie steht im Kopf jeder Datei, die noch keine echten Nummern hat
	 * (Blaupause 5.1), und das Begleitblatt sagt es dort ausdruecklich dazu.
	 */
	private const PLATZHALTER_BERATER = 99999;
	private const PLATZHALTER_MANDANT = 1;

	/**
	 * Zerlegbare Buchstaben mit Zeichen und ihr Grundbuchstabe - der Rueckfall ohne `intl`, gleichwertig zu „NFD und die
	 * Zeichen weg“ im Dienst. Umlaute und ß stehen nicht hier; sie werden vorher ausgeschrieben.
	 *
	 * @var array<string, string>
	 */
	private const AKZENTE = array(
		'à' => 'a',
		'á' => 'a',
		'â' => 'a',
		'ã' => 'a',
		'å' => 'a',
		'ā' => 'a',
		'ă' => 'a',
		'ą' => 'a',
		'À' => 'A',
		'Á' => 'A',
		'Â' => 'A',
		'Ã' => 'A',
		'Å' => 'A',
		'ç' => 'c',
		'ć' => 'c',
		'č' => 'c',
		'Ç' => 'C',
		'Ć' => 'C',
		'Č' => 'C',
		'ď' => 'd',
		'Ď' => 'D',
		'è' => 'e',
		'é' => 'e',
		'ê' => 'e',
		'ë' => 'e',
		'ē' => 'e',
		'ė' => 'e',
		'ę' => 'e',
		'ě' => 'e',
		'È' => 'E',
		'É' => 'E',
		'Ê' => 'E',
		'Ë' => 'E',
		'Ě' => 'E',
		'ğ' => 'g',
		'Ğ' => 'G',
		'ì' => 'i',
		'í' => 'i',
		'î' => 'i',
		'ï' => 'i',
		'ī' => 'i',
		'Ì' => 'I',
		'Í' => 'I',
		'Î' => 'I',
		'Ï' => 'I',
		'İ' => 'I',
		'ñ' => 'n',
		'ń' => 'n',
		'ň' => 'n',
		'Ñ' => 'N',
		'Ń' => 'N',
		'Ň' => 'N',
		'ò' => 'o',
		'ó' => 'o',
		'ô' => 'o',
		'õ' => 'o',
		'ő' => 'o',
		'ō' => 'o',
		'Ò' => 'O',
		'Ó' => 'O',
		'Ô' => 'O',
		'Õ' => 'O',
		'Ő' => 'O',
		'ř' => 'r',
		'Ř' => 'R',
		'ś' => 's',
		'š' => 's',
		'ş' => 's',
		'Ś' => 'S',
		'Š' => 'S',
		'Ş' => 'S',
		'ť' => 't',
		'ţ' => 't',
		'Ť' => 'T',
		'ù' => 'u',
		'ú' => 'u',
		'û' => 'u',
		'ū' => 'u',
		'ů' => 'u',
		'ű' => 'u',
		'Ù' => 'U',
		'Ú' => 'U',
		'Û' => 'U',
		'Ů' => 'U',
		'Ű' => 'U',
		'ý' => 'y',
		'ÿ' => 'y',
		'Ý' => 'Y',
		'ź' => 'z',
		'ż' => 'z',
		'ž' => 'z',
		'Ź' => 'Z',
		'Ż' => 'Z',
		'Ž' => 'Z',
	);

	/**
	 * Das Mandantenmerkmal, oder ein leerer String.
	 *
	 * Paket 2, Schritt 7.1 (Bauplan Zustellung Z1; `fixtures/dateinamen-faelle.json`): Ohne echte Nummern steht der Shop
	 * da - dieselbe Regel wie `namensMerkmal()` im Dienst. Bis hierher hiess derselbe Monat im Plugin
	 * `EXTF_Saldofest_202606_L1.csv` und aus der App `<Shop>_EXTF_Saldofest_202606_L1.csv`; dreissig Mandanten mit den
	 * Platzhaltern bekamen im Plugin dreissig gleiche Namen.
	 *
	 * Paket 3 (LGP-0421-011, [829]): mit den Einstellungen des Laufs, wenn der Aufrufer sie hat - ein neuer Lauf eines
	 * Monats traegt die Nummern seines Vorgaengers (`Kopfvergleich`), und sein Name die Nummern seines Kopfes.
	 *
	 * Mit echten Nummern stand frueher NUR die Nummer da - zwei Shops eines Unternehmens beim selben Mandanten (ein Konto
	 * ist genau das) lieferten denselben Monat zweimal als
	 * `EXTF_Saldofest_12345-6789_202606_L1.csv`, und das Blatt sagt „gueltig ist der hoechste Lauf“: Die Kanzlei hielt den
	 * zweiten fuer eine Wiederholung, oder er ueberschrieb den ersten. Hinter den Nummern steht jetzt immer der Shop - die
	 * Liste sortiert weiter nach Mandant, und kein Teil muss wissen, wie viele Shops es gibt.
	 *
	 * @param array<string, mixed>|null $einstellungen Die Einstellungen des Laufs, oder null fuer die von heute.
	 * @return string `'12345-6789_Gartenbedarf-Nord_'`, `'Gartenbedarf-Nord_'`, `'Shop-6f1d2c3b_'` oder `''`.
	 */
	public static function merkmal( ?array $einstellungen = null ): string {
		$einstellungen = $einstellungen ?? Settings::all();
		$berater       = (int) ( $einstellungen['consultant_number'] ?? 0 );
		$mandant       = (int) ( $einstellungen['client_number'] ?? 0 );
		$shop          = self::shop();
		$nach          = '' === $shop ? '' : $shop . '_';
		if ( $berater > 0 && $mandant > 0 && ! ( self::PLATZHALTER_BERATER === $berater && self::PLATZHALTER_MANDANT === $mandant ) ) {
			return $berater . '-' . $mandant . '_' . $nach;
		}
		return $nach;
	}

	/**
	 * Der Shop, wie ihn Dateiname und Feld 17 nennen: sein Name nach `teil()`, sonst die Kurzkennung, sonst nichts.
	 *
	 * Durchsicht von Schritt 7 (Bauplan Z1): Bleibt vom Namen nichts (ganz ohne lateinische Buchstaben), unterscheidet
	 * die Kurzkennung wie im Dienst - sonst hiessen zwei solche Shops einer Kanzlei gleich. Ohne Verbindung kennt das
	 * Plugin keine Kennung; dann bleibt es leer. Zwilling: `shopTeil()` im Dienst.
	 */
	public static function shop(): string {
		$shop = self::teil( \Saldofest\Format::seitentitel() );
		if ( '' !== $shop ) {
			return $shop;
		}
		$kennung = (string) \Saldofest\Sync\Connection::site_id();
		return '' === $kennung ? '' : 'Shop-' . substr( $kennung, 0, 8 );
	}

	/**
	 * Ein Shopname, wie ein Dateisystem ihn vertraegt - dieselbe Regel wie `dateinamenTeil()` im Dienst.
	 *
	 * Zuerst die zusammengesetzte Form (ein zerlegt gespeichertes „u“ mit Trema wurde sonst „u“ statt „ue“, LGP-0434-002),
	 * Umlaute und ß ausgeschrieben, uebrige Akzente entfernt, alles andere ein Bindestrich; hoechstens 40 Zeichen, am
	 * letzten Bindestrich davor gekuerzt.
	 *
	 * @param string $roh Der Name, wie er gespeichert ist.
	 */
	public static function teil( string $roh ): string {
		return self::kuerzen( trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', self::umschrift( $roh ) ), '-' ), 40 );
	}

	/**
	 * Ein Teil aus `teil()` auf hoechstens `$laenge` Zeichen - am letzten Bindestrich davor gekuerzt, ohne Bindestrich am
	 * Ende. Zwilling: `kuerze()` im Dienst; Feld 17 kuerzt den Shop mit derselben Regel.
	 *
	 * @param string $teil   Ein Teil aus `teil()`.
	 * @param int    $laenge Hoechstlaenge.
	 */
	public static function kuerzen( string $teil, int $laenge ): string {
		if ( strlen( $teil ) <= $laenge ) {
			return $teil;
		}
		$schnitt = substr( $teil, 0, $laenge );
		$strich  = strrpos( $schnitt, '-' );
		if ( '-' !== $teil[ $laenge ] && false !== $strich && $strich > 0 ) {
			$schnitt = substr( $schnitt, 0, $strich );
		}
		return rtrim( $schnitt, '-' );
	}

	/**
	 * Die Umschrift eines Namens fuer eine Datei: zusammengesetzt, Umlaute und ß ausgeschrieben, uebrige Akzente
	 * entfernt (Paket 2, Schritt 7.1; seit Schritt 7.3 auch fuer die Belegbilder - LGP-0208-009). Zwilling:
	 * `umschrift()` in `saas/lib/close/export-keys.ts`.
	 *
	 * @param string $roh Der Name, wie er gespeichert ist.
	 */
	public static function umschrift( string $roh ): string {
		$trema = "\xCC\x88";
		$roh   = str_replace(
			array( 'a' . $trema, 'o' . $trema, 'u' . $trema, 'A' . $trema, 'O' . $trema, 'U' . $trema ),
			array( 'ä', 'ö', 'ü', 'Ä', 'Ö', 'Ü' ),
			$roh
		);
		if ( class_exists( '\Normalizer' ) ) {
			$nfc = \Normalizer::normalize( $roh, \Normalizer::FORM_C );
			$roh = is_string( $nfc ) ? $nfc : $roh;
		}
		$roh = strtr(
			$roh,
			array(
				'ä' => 'ae',
				'ö' => 'oe',
				'ü' => 'ue',
				'Ä' => 'Ae',
				'Ö' => 'Oe',
				'Ü' => 'Ue',
				'ß' => 'ss',
			)
		);
		if ( class_exists( '\Normalizer' ) ) {
			$nfd = \Normalizer::normalize( $roh, \Normalizer::FORM_D );
			$roh = is_string( $nfd ) ? $nfd : $roh;
		} else {
			// Ohne `intl` dieselbe Wirkung fuer die Buchstaben, die sich zerlegen lassen: Grundbuchstabe ohne Zeichen. Nicht
			// `remove_accents()` - das macht aus „ø“ ein „o“ und aus „æ“ ein „ae“, der Dienst aber Bindestriche.
			$roh = strtr( $roh, self::AKZENTE );
		}
		$ohne = preg_replace( '/\p{Mn}+/u', '', $roh );
		return null === $ohne ? $roh : $ohne;
	}

	/**
	 * Die Periode als `JJJJMM`, aus welcher Schreibweise auch immer.
	 *
	 * Die neun alten Bauplaetze kannten drei: `%s%s` aus zwei Teilen,
	 * `%04d%02d` aus zwei Zahlen und ein `str_replace( '-', '', $period )`
	 * aus `JJJJ-MM`. Eine davon reicht.
	 *
	 * @param string|int $jahr  `2026` oder `'2026'` oder `'2026-06'`.
	 * @param string|int $monat `6`, `'06'` - bei einer ISO-Periode oben leer.
	 */
	public static function periode( $jahr, $monat = '' ): string {
		$roh = (string) $jahr;
		if ( '' === (string) $monat && 1 === preg_match( '/^(\d{4})-(\d{2})$/', $roh, $teile ) ) {
			return $teile[1] . $teile[2];
		}
		return sprintf( '%04d%02d', (int) $roh, (int) $monat );
	}

	/**
	 * Der Buchungsstapel.
	 *
	 * @param string|int                $jahr          Jahr oder ISO-Periode.
	 * @param string|int                $monat         Monat, oder leer bei einer ISO-Periode.
	 * @param int                       $lauf          Laufnummer.
	 * @param array<string, mixed>|null $einstellungen Die Einstellungen des Laufs (`merkmal()`), oder null.
	 */
	public static function stapel( $jahr, $monat, int $lauf, ?array $einstellungen = null ): string {
		return sprintf( 'EXTF_Saldofest_%s%s_L%d.csv', self::merkmal( $einstellungen ), self::periode( $jahr, $monat ), $lauf );
	}

	/**
	 * Das Begleitblatt.
	 *
	 * @param string|int                $jahr          Jahr oder ISO-Periode.
	 * @param string|int                $monat         Monat, oder leer bei einer ISO-Periode.
	 * @param int                       $lauf          Laufnummer.
	 * @param array<string, mixed>|null $einstellungen Die Einstellungen des Laufs (`merkmal()`), oder null.
	 */
	public static function blatt( $jahr, $monat, int $lauf, ?array $einstellungen = null ): string {
		return sprintf( 'Begleitblatt_%s%s_L%d.pdf', self::merkmal( $einstellungen ), self::periode( $jahr, $monat ), $lauf );
	}

	/**
	 * Das Belegbilder-Paket.
	 *
	 * @param string|int                $jahr          Jahr oder ISO-Periode.
	 * @param string|int                $monat         Monat, oder leer bei einer ISO-Periode.
	 * @param int                       $lauf          Laufnummer.
	 * @param array<string, mixed>|null $einstellungen Die Einstellungen des Laufs (`merkmal()`), oder null.
	 */
	public static function paket( $jahr, $monat, int $lauf, ?array $einstellungen = null ): string {
		return sprintf( 'Belegbilder_%s%s_L%d.zip', self::merkmal( $einstellungen ), self::periode( $jahr, $monat ), $lauf );
	}

	/**
	 * Der Name, unter dem eine Datei in der Ablage liegt.
	 *
	 * Er traegt zusaetzlich eine Zufallsendung, damit eine Datei nicht ueber
	 * ihren Namen erraten werden kann (Blaupause 7.4); der Haendler sieht ihn
	 * nie - er bekommt beim Download den Namen von oben.
	 *
	 * @param string $name   Der Name aus `stapel()`, `blatt()` oder `paket()`.
	 * @param string $endung Die Zufallsendung.
	 */
	public static function abgelegt( string $name, string $endung ): string {
		$punkt = strrpos( $name, '.' );
		if ( false === $punkt ) {
			return $name . '-' . $endung;
		}
		return substr( $name, 0, $punkt ) . '-' . $endung . substr( $name, $punkt );
	}

	/**
	 * Der Name, unter dem eine abgelegte Datei ausgeliefert wird: ihr eigener, ohne die Zufallsendung (Paket 3,
	 * LGP-6004-021) - `abgelegt()` rueckwaerts.
	 *
	 * Bis hierher baute der Download den Namen neu, aus den Einstellungen von HEUTE. Ein Juni-Lauf mit den Platzhaltern
	 * hiess nach dem Eintragen der echten Nummern `EXTF_Saldofest_12345-6789_202606_L1.csv`, waehrend im Kopf der Datei
	 * weiter 99999/1 stand; nach einem Kanzleiwechsel trugen alte Laeufe den Namen der neuen Kanzlei. Was eine Datei ueber
	 * sich sagt, gilt nach dem Stand, mit dem sie geschrieben wurde - die Regel des Dienstes (`deliver.ts`).
	 *
	 * @param string|null $gespeichert Der gespeicherte Weg.
	 * @param string      $sonst       Der Name, wenn der Weg keinen abgelegten Namen traegt.
	 */
	public static function ausgeliefert( ?string $gespeichert, string $sonst ): string {
		$name = basename( str_replace( '\\', '/', (string) $gespeichert ) );
		// `Storage::random_suffix()`: seit [821] 16 Hexzeichen, davor zehn Zeichen, klein geschrieben, direkt vor der
		// Dateiendung. Paket 3 (LGP-6004-021): Hier stand nur die alte Laenge - jede seither abgelegte Datei bekam wieder den
		// Namen aus den Einstellungen von heute.
		if ( 1 === preg_match( '/^(.+)-(?:[a-f0-9]{16}|[a-z0-9]{10})(\.[a-z0-9]+)$/', $name, $teile ) ) {
			return $teile[1] . $teile[2];
		}
		return $sonst;
	}
}
