<?php
/**
 * Benannte MySQL-Riegel laufen über die Schreibverbindung (Paket 2, Schritt 5.8a; LGP-2386-001).
 *
 * Unter den Replikations-Aufsätzen HyperDB und LudicrousDB gilt jedes `SELECT` als Lesen und geht an ein Replikat - auch
 * `SELECT GET_LOCK(…)` und das frische Lesen unter dem Riegel. Ein Riegel auf einem Replikat schützt nichts: Zwei Anfragen
 * landen auf verschiedenen Servern, und jede bekommt „ihren“. Beide Aufsätze kennen dafür `send_reads_to_masters()`;
 * danach liest diese Anfrage vom Schreiber. Ohne Aufsatz gibt es die Methode nicht, und es ändert sich nichts.
 *
 * Wer einen benannten Riegel nimmt, ruft vorher `zum_schreiber()`: die Warteschlange, die Exportsperre, die Sperre des
 * Monatsstands und die der Migration.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Die Schreibverbindung für Riegel.
 */
final class Riegel {

	/**
	 * Ab jetzt liest diese Anfrage vom Schreiber - wo ein Replikations-Aufsatz das unterscheidet.
	 */
	public static function zum_schreiber(): void {
		global $wpdb;
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'send_reads_to_masters' ) ) {
			$wpdb->send_reads_to_masters();
		}
	}

	/**
	 * Der Name eines Riegels: die Art, und ein Abdruck aus Datenbank, Tabellenpraefix und Teil (Paket 3, [821];
	 * LGP-5055-013).
	 *
	 * `GET_LOCK` gilt serverweit (MySQL 8.4 Reference Manual, „Locking Functions“: „Names are locked on a server-wide
	 * basis“; MariaDB ebenso). Sieben Riegel bildeten ihren Namen nur aus dem Praefix - und ihre Kommentare versprachen,
	 * zwei Installationen auf einem Server hielten einander nicht auf. Auf Shared Hosting teilen sich viele Kunden einen
	 * Datenbankserver, jeder in seiner Datenbank und fast alle mit `wp_`; eine Staging-Kopie ebenso. Dort bekam ein Shop
	 * „Für diesen Monat läuft bereits ein Export“ fuer einen Export im Nachbarshop, und seine Schemawanderung wartete.
	 * Jetzt gehoert die Datenbank zum Namen. MySQL begrenzt Namen auf 64 Zeichen; die Art ist kurz, der Abdruck 32.
	 *
	 * @param string $art  Was der Riegel schuetzt, mit Unterstrich am Ende (`saldofest_export_`).
	 * @param string $teil Was ihn innerhalb der Installation unterscheidet (der Monat), oder ''.
	 */
	public static function name( string $art, string $teil = '' ): string {
		global $wpdb;
		$datenbank = defined( 'DB_NAME' ) ? (string) constant( 'DB_NAME' ) : ( is_object( $wpdb ) ? (string) ( $wpdb->dbname ?? '' ) : '' );
		$praefix   = is_object( $wpdb ) ? (string) ( $wpdb->prefix ?? '' ) : '';
		return $art . md5( $datenbank . '|' . $praefix . '|' . $teil );
	}

	/**
	 * Ob `SELECT GET_LOCK(…)` den Riegel gegeben hat (Paket 3, [821]; LGP-5154-005).
	 *
	 * MySQL und MariaDB antworten `1`. Das offizielle Feature-Plugin „SQLite Database Integration“ - die Grundlage von
	 * WordPress Playground und Studio - bildet `GET_LOCK` als eigene Funktion nach und antwortet immer `'1=1'`. Bis hierher
	 * galt nur `'1'` als Erfolg: Unter SQLite endete jeder Export mit „Für diesen Monat läuft bereits ein Export“, und die
	 * Schemawanderung nach einem Update lief nie. Einen echten Riegel gibt die Nachbildung nicht - zwei gleichzeitige
	 * Laeufe haelt sie nicht auseinander; das readme nennt deshalb MySQL oder MariaDB als Voraussetzung.
	 *
	 * @param mixed $antwort Was `$wpdb->get_var()` zurueckgab.
	 */
	public static function genommen( $antwort ): bool {
		$text = trim( (string) $antwort );
		return '1' === $text || '1=1' === $text;
	}
}
