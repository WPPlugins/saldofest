<?php
/**
 * Die vier Tabellen des Monatsstands (Paket 2, DECISIONS [753], Entwurf `docs/entwurf-ein-rechner.md` Abschnitt 3).
 *
 * Ein Lauf rechnet einen Monat in Seiten, jede Seite in einer eigenen Anfrage. Was er weiss, steht hier: der Lauf
 * selbst (Zeiger, Generation, Stichzeit, Abdruck), die Teilergebnisse jeder Seite und die Buchungszeilen unter ihrem
 * Schluessel. Alles ist aus dem Shop neu rechenbar - es sind Arbeitsdaten, keine Buchhaltungsdaten, und die
 * Deinstallation loescht sie immer.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

/**
 * Namen und Aufbau.
 */
final class Tabellen {

	/** Der Lauf: Zeiger, Generation, Zustand, Stichzeit, Abdruck. */
	public const LAUF = 'saldofest_monatsstand';

	/** Teilergebnisse je Phase und Seite. */
	public const TEIL = 'saldofest_monatsstand_teil';

	/** Buchungszeilen unter ihrem Sortierschluessel. */
	public const ZEILE = 'saldofest_monatsstand_zeile';

	/** Der Aenderungszaehler je Bestellung und Erstattung (Bauplan 3.7, `Aenderungen`, DECISIONS [756]). */
	public const AENDERUNG = 'saldofest_monatsstand_aenderungen';

	/**
	 * Voller Name mit dem Praefix der Site.
	 *
	 * @param string $tabelle Eine der vier Konstanten.
	 */
	public static function name( string $tabelle ): string {
		global $wpdb;
		return $wpdb->prefix . $tabelle;
	}

	/**
	 * Die vier vollen Namen - fuer die Umstellung auf InnoDB und die Deinstallation.
	 *
	 * @return array<int, string>
	 */
	public static function alle(): array {
		return array( self::name( self::LAUF ), self::name( self::TEIL ), self::name( self::ZEILE ), self::name( self::AENDERUNG ) );
	}

	/**
	 * Der Aufbau fuer `dbDelta()`.
	 *
	 * InnoDB ist Pflicht: Der Riegel schreibt jeden Schritt in einer Transaktion und sperrt die Zeile des Laufs (Probe
	 * Zeile 2, zurueckkehrender alter Prozess) - unter MyISAM taete beides nichts. `inhalt` und `werte` sind Bytes
	 * (`serialize()`): Bestellnummern mit ungueltigem UTF-8 ueberleben JSON nicht. Der Schluessel einer Zeile ist binaer,
	 * damit die Reihenfolge der Bytes gilt und keine Sortierung einer Sprache.
	 *
	 * @param string $charset `$wpdb->get_charset_collate()`.
	 * @return array<int, string>
	 */
	public static function aufbau( string $charset ): array {
		$lauf      = self::name( self::LAUF );
		$teil      = self::name( self::TEIL );
		$zeile     = self::name( self::ZEILE );
		$aenderung = self::name( self::AENDERUNG );
		return array(
			"CREATE TABLE {$lauf} (
				lauf_id char(36) NOT NULL,
				period char(7) NOT NULL,
				groesse int(11) NOT NULL,
				phase varchar(4) NOT NULL,
				seite int(11) NOT NULL,
				generation int(11) NOT NULL DEFAULT 0,
				zustand varchar(16) NOT NULL,
				t0 datetime NOT NULL,
				herzschlag datetime NULL,
				stand longblob NULL,
				angelegt datetime NOT NULL,
				PRIMARY KEY  (lauf_id),
				KEY period (period, zustand)
			) ENGINE=InnoDB {$charset};",
			"CREATE TABLE {$teil} (
				lauf_id char(36) NOT NULL,
				phase varchar(4) NOT NULL,
				seite int(11) NOT NULL,
				inhalt longblob NOT NULL,
				PRIMARY KEY  (lauf_id,phase,seite)
			) ENGINE=InnoDB {$charset};",
			"CREATE TABLE {$zeile} (
				lauf_id char(36) NOT NULL,
				schluessel varbinary(64) NOT NULL,
				werte longblob NOT NULL,
				PRIMARY KEY  (lauf_id,schluessel)
			) ENGINE=InnoDB {$charset};",
			"CREATE TABLE {$aenderung} (
				vorgang bigint(20) unsigned NOT NULL,
				zaehler bigint(20) unsigned NOT NULL DEFAULT 0,
				geaendert datetime NOT NULL,
				PRIMARY KEY  (vorgang)
			) ENGINE=InnoDB {$charset};",
		);
	}
}
