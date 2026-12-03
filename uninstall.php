<?php
/**
 * Uninstall routine (Blaupause 7.7).
 *
 * Three rules, in this order.
 *
 * 1. Saldofest never deletes invoices - not even on uninstall, and not even
 *    when the setting below is switched on. Issued invoices, export files,
 *    their metadata tables and the number counter stay untouched: they are
 *    records under section 147 AO, deleting them would be a bookkeeping
 *    defect for the merchant, and a reinstall would restart the gapless
 *    numbering.
 *
 * 2. The connection to the service is released ALWAYS: the
 *    service is asked to revoke, then the site id, the encrypted token, all
 *    four queues, the tombstones and the sync bookmarks go. The switch is
 *    called "Einstellungen und Ereignisprotokoll mit entfernen", and a live
 *    access token plus other people's order data are neither.
 *
 * 3. Everything else - configuration, UI state, the event log - is removed
 *    ONLY when the merchant switched on "Beim Entfernen des Plugins:
 *    Einstellungen und Ereignisprotokoll mit entfernen" (Einstellungen ->
 *    Export). Default off, because losing a chart of accounts to a
 *    deactivate/reactivate cycle is worse than leaving a few option rows
 *    behind. With the switch, every option under the plugin's prefix
 *    `saldofest_` goes.
 *
 * The scheduled hooks and the plugin's transients are cleared either way:
 * the hooks point at code that no longer exists, and a cache is not data.
 *
 * @package Saldofest
 */

// Die zweite Zeile hat gefehlt (P-8-025). `WP_UNINSTALL_PLUGIN` ist die Tuer,
// durch die WordPress selbst hereinkommt - aber nur diese eine Tuer.
// Wer die Datei direkt im Browser aufruft, kommt an ihr vorbei, sobald die
// Konstante aus irgendeinem Grund gesetzt ist, und der amtliche Pruefer des
// Verzeichnisses fuehrt das Fehlen von `ABSPATH` als FEHLER. Beide Riegel
// kosten eine Zeile; jede der 104 Klassen unter `src/` traegt ihn laengst.
defined( 'ABSPATH' ) || exit;
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// BEFUND P-8-025: WARUM DIESE DATEI SEIT DEM 21.09.2026 IN EINER HUELLE STEHT.
//
// Alles unterhalb stand im GLOBALEN Gueltigkeitsbereich: `$sf_uninstall_site`,
// `$sf_offset`, `$sf_batch`, `$sf_ids`, `$sf_blog_id`. WordPress bindet
// `uninstall.php` innerhalb von `uninstall_plugin()` ein, die fuenf Namen
// landeten also im Gueltigkeitsbereich einer fremden Kernfunktion - und der
// amtliche Pruefer meldete sie als nicht praefixiert (er kennt nur den Slug
// `saldofest` - seit LGP-0422-015 das einzige Praefix des Plugins; das
// damalige Produktpraefix `sf_` der Blaupause gibt es nicht mehr).
//
// Umbenennen waere die falsche Antwort gewesen: Es haette den Namen geaendert
// und die Ursache gelassen. Die Huelle loest beides - es gibt keine globale
// Variable mehr, ueber die jemand urteilen koennte. Die Namen bleiben, weil
// `LifecycleTest` sie liest.
//
// Der Autolader bleibt bewusst DAVOR: Er definiert keine Variable, also
// erzeugt er auch keine - und er ist damit die einzige Zeile dieser Datei,
// die noch im globalen Bereich steht (Befund A10-06: Statt einer von Hand
// gepflegten `require`-Liste derselbe Autolader, den auch die Hauptdatei
// benutzt).
//
// LGP-5051-001 (10.10.2026): Fehlt er - das ausgelieferte ZIP hatte ihn vom
// 14.09. bis zum 10.10.2026 nicht -, endete hier jedes Loeschen ueber die
// Verwaltung mit einem fatalen Fehler, BEVOR WordPress die Dateien entfernt:
// Das kaputte Plugin liess sich nur noch per FTP loswerden. Ohne Autolader
// gibt es nichts, was diese Datei sicher tun koennte; also tut sie nichts,
// und WordPress raeumt die Dateien weg. Die Daten bleiben - wie immer, wenn
// der Schalter aus ist.
if ( ! is_readable( __DIR__ . '/autoload.php' ) ) {
	return;
}
// LGP-5054-008: WordPress reads this file when a merchant deletes the plugin
// - also on a server whose PHP has been moved below Saldofest's minimum since
// it was installed. There, the code below cannot run (it needs PHP 8.1), and
// the file must not even fail to parse: it says nothing and does nothing, and
// WordPress removes the files. The data stays, as it does whenever the
// switch is off. Same number as SALDOFEST_MIN_PHP in saldofest.php
// (`PhpSchrankeTest`).
if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	return;
}
require_once __DIR__ . '/autoload.php';

( static function () {

	// Befund 6-18: everything below runs PER SITE. On a network installation
	// WordPress calls this file exactly once, with the main site switched in, so
	// a network of twenty shops lost the scheduled hooks and the options of one
	// of them and kept nineteen sets of orphans. The loop is batched, because
	// `get_sites()` is unbounded by default and an uninstall request has the
	// same memory limit as any other.
	$sf_uninstall_site = static function () {
		// BEFUND P-8-026: `global $wpdb;` STAND 33 ZEILEN ZU SPAET.
		//
		// Die Zeile stand bis zum 21.09.2026 erst bei den quarantaenisierten
		// Einstellungen, waehrend die Monatserinnerung `$wpdb` schon vorher
		// las. `global` ist eine ANWEISUNG, keine Deklaration: Sie bindet den
		// Namen an die globale Variable an der Stelle, an der sie laeuft -
		// davor ist `$wpdb` in dieser Huelle schlicht undefiniert. Gemessen:
		// `Error: Call to a member function get_col() on null`. Jede
		// Deinstallation, bei der die Haendlerin „Einstellungen und
		// Ereignisprotokoll mit entfernen" angehakt hatte, brach dort ab -
		// die Protokolltabelle und rund zwanzig Optionen ueberlebten genau
		// das Entfernen, um das sie ausdruecklich gebeten hatte.
		global $wpdb;

		// Scheduled checks - always, they are not data. The list of hooks
		// stands once, in `Cron::HOOKS`, held against the tree in both
		// directions; the autoloader above loads the class.
		\Saldofest\Cron::clear_all();

		// --- Immer, ohne Schalter: die Verbindung wird gelöst (Befund A10-06). ---
		//
		// Hier stand bis zum 14.09.2026 gar nichts. Ein Händler, der das Plugin
		// entfernte, ohne den Schalter anzuhaken, ließ zurück: die Site-Kennung
		// und das verschlüsselte Zugangstoken (`saldofest_connection`), alle vier
		// Warteschlangen, die GRABSTEINE mit 22 Bestellfeldern je gelöschter
		// Bestellung — und der Dienst erfuhr nie etwas davon. Der Kommentar an
		// dieser Stelle behauptete, die Serverseite widerrufe „beim nächsten
		// fehlgeschlagenen Signieren". Das tut sie nicht: Eine falsche Signatur
		// ist `401 invalid_signature`, kein Widerruf. Das Token blieb gültig,
		// bis jemand es in der App zurückzog.
		//
		// Die Entscheidung dahinter, ausgesprochen: Der Schalter heißt
		// „Einstellungen und Ereignisprotokoll mit entfernen". Ein lebendes
		// Zugangstoken und die Bestelldaten fremder Kundschaft sind keine
		// Einstellungen. Was der Schalter schützt, ist der Kontenrahmen, den
		// niemand durch ein versehentliches Entfernen verlieren soll — nicht
		// ein Zugang, der ohne dieses Plugin ohnehin nichts mehr tut.
		//
		// Das Rechnungs- und Exportarchiv bleibt unberührt, mit oder ohne
		// Schalter: §147 AO, siehe unten.
		$sf_site_id = \Saldofest\Sync\Connection::site_id();
		if ( null !== $sf_site_id && \Saldofest\Sync\Connection::connected() ) {
			$sf_revoke = \Saldofest\Sync\Client::delete( '/v1/sites/' . $sf_site_id );
			if ( ! in_array( (int) $sf_revoke['code'], array( 200, 204, 404 ), true ) ) {
				// Dieselbe Zeile wie beim Trennen von Hand: Wenn der Dienst es
				// nicht bestätigt hat, gilt das Token drüben weiter, und das
				// gehört ins Protokoll, solange es das Protokoll noch gibt.
				\Saldofest\Log::warn(
					'disconnect_unconfirmed',
					'The service did not confirm the revoke during uninstall.',
					array( 'http' => (int) $sf_revoke['code'] )
				);
			}
		}
		\Saldofest\Sync\Connection::clear();

		// Verbindungszustand, Warteschlangen, Grabsteine, Zwischenstände.
		delete_option( 'saldofest_connection' );
		// Paket 2, Schritt 5.2: der Zustand der Leitung (`Sync\Leitung`).
		delete_option( 'saldofest_leitung' );
		delete_option( 'saldofest_push_queue' );
		delete_option( 'saldofest_push_state' );
		delete_option( 'saldofest_push_blocked' );
		delete_option( 'saldofest_push_blocked_tombstones' );
		delete_option( 'saldofest_push_tombstones' );
		delete_option( 'saldofest_push_grabstein_marken' );
		delete_option( 'saldofest_push_zaehler' );
		delete_option( 'saldofest_letzte_site' );
		delete_option( 'saldofest_hoechste_gesendet' );
		delete_option( 'saldofest_stab' );
		delete_option( 'saldofest_marken_schluessel' );
		delete_option( 'saldofest_sync_nachpruefen' );
		delete_option( 'saldofest_letzter_abgleich' );
		delete_option( 'saldofest_push_pending' );
		// Paket 2, Schritt 7.7 (LGP-0226-021): der Zeiger der Ausgetretenen je Monat.
		delete_option( 'saldofest_push_departed' );
		// Befund A10-07, seit Schritt 5.9 für jede geplante Arbeit: der Verdacht und der protokollierte Stillstand.
		delete_option( 'saldofest_zeitplan_verdacht' );
		delete_option( 'saldofest_zeitplan_gemeldet' );
		// Paket 2, Schritt 5.9 (LGP-0425-011): der gemessene Durchsatz der Übertragung.
		delete_option( 'saldofest_push_durchsatz' );
		// Befund A10-04: die Marke der vollen Warteschlange.
		delete_option( 'saldofest_push_full_at' );
		delete_option( 'saldofest_last_daily_sync' );
		delete_option( 'saldofest_last_sync_attempt' );
		delete_option( 'saldofest_sync_extra_periods' );
		delete_option( 'saldofest_pushfail_notice_dismissed' );
		// A7-8: the image queue survived uninstall entirely - queue, consent marker
		// and the parked list.
		delete_option( 'saldofest_image_push_queue' );
		delete_option( 'saldofest_image_push_state' );
		delete_option( 'saldofest_image_push_blocked' );
		delete_option( 'saldofest_image_push_failures' );
		delete_option( 'saldofest_image_push_zeiger' );
		// Paket 2, Schritt 5.6: was der Hochlader je Monat vom Dienst gehoert hat.
		delete_option( 'saldofest_monatsstand_hochladen' );
		// Paket 2, Schritt 5.7: die Monate, die der Dienst angefordert hat, und seine letzte Antwort auf die Meldung.
		delete_option( 'saldofest_monatsstand_angefordert' );
		delete_option( 'saldofest_rueckkanal' );
		delete_option( 'saldofest_settings_push_state' );
		// Befund A11-02: die Marke, die eine abweichende Dienstadresse einmal
		// protokolliert hat. Sie gehoert zur Verbindung, nicht zu den
		// Einstellungen - `LifecycleTest` verlangt jede Option aus `src/Sync/`
		// in diesem Abschnitt (LGP-0422-015).
		delete_option( 'saldofest_api_origin_noted' );
		// Paket 2, Schritt 5.2: die Generation der gemerkten Render-Antworten (LGP-6005-009).
		delete_option( 'saldofest_render_generation' );
		// Paket 2, Schritt 5.2: der Ausgleich einer falsch gehenden Server-Uhr (`Sync\Uhr`, LGP-0225-017).
		delete_option( 'saldofest_uhr_versatz' );
		// LGP-0422-012: die Marke einer einmal protokollierten abweichenden App-Adresse.
		delete_option( 'saldofest_app_origin_noted' );
		// LGP-0422-009: welche Plugin-Fassung zuletzt lief.
		delete_option( 'saldofest_plugin_fassung' );
		// §5.4: wann der Zugangsschlüssel zuletzt unlesbar wurde.
		delete_option( 'saldofest_schluessel_verloren' );

		// --- Immer, ohne Schalter: die Zwischenspeicher (LGP-6005-014). ---
		//
		// Bis zum 10.10.2026 raeumte die Deinstallation von sieben Familien
		// eine weg (`sf_reminder_*`), und die nur mit Schalter. Liegen blieben
		// abgewiesene Formulareingaben des Rechnungsassistenten (Firma,
		// Anschrift, IBAN, Steuernummer), ein Muster-PDF aus der juengsten
		// bezahlten Bestellung - also mit Name und Anschrift eines Kaeufers -
		// und Antworten des Dienstes. Kein Zwischenspeicher ist eine
		// Einstellung, die der Schalter schuetzen koennte; deshalb gehen sie
		// immer. Und am Praefix, nicht an einer Liste: Ihre Namen entstehen zur
		// Laufzeit (Monat, Benutzer, Pruefsumme), kein Quelltextscan zaehlt sie.
		//
		// Mit einem dauerhaften Objekt-Cache liegen sie nicht hier, sondern im
		// Cache; dort laufen sie ab (laengste Frist: ein Tag). Aufzaehlen kann
		// sie dort niemand.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deinstallation, eigene Zwischenspeicher, Namen zur Laufzeit gebildet.
		$sf_transients = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_saldofest_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_saldofest_' ) . '%'
			)
		);
		foreach ( (array) $sf_transients as $sf_name ) {
			delete_option( (string) $sf_name );
		}

		// Der Monatsstand (Paket 2, DECISIONS [753]) geht immer, mit oder ohne Schalter: Lauf, Teilergebnisse und Zeilen
		// sind Arbeitsdaten, aus dem Shop jederzeit neu rechenbar - keine Buchhaltungsdaten, die ein Haendler behalten muss.
		foreach ( \Saldofest\Monatsstand\Tabellen::alle() as $sf_tabelle ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- Deinstallation, eigene Tabellen.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $sf_tabelle ) );
		}

		// Read the switch BEFORE anything is deleted - it lives in saldofest_settings.
		$sf_settings = get_option( 'saldofest_settings', array() );
		if ( ! is_array( $sf_settings ) ) {
			$sf_decoded  = json_decode( (string) $sf_settings, true );
			$sf_settings = is_array( $sf_decoded ) ? $sf_decoded : array();
		}
		if ( true !== ( $sf_settings['remove_data_on_uninstall'] ?? false ) ) {
			return;
		}

		// --- Mit Schalter: jede eigene Option, am Praefix (LGP-0422-015). ---
		//
		// Hier stand bis zum 10.10.2026 eine Liste von Hand, Option fuer
		// Option, und jede Einstellung, die dazukam, musste jemand daran
		// denken. Sechs haben es nicht getan (Befund R.7) und ueberlebten eine
		// Deinstallation, bei der die Haendlerin das Entfernen ausdruecklich
		// angehakt hatte. Die Liste trug zugleich das Gegenrisiko: Unter dem
		// Praefix `sf_` haette sie die gleichnamige Option eines fremden
		// Plugins mitgenommen.
		//
		// Seit jeder Name `saldofest_` traegt, IST das Praefix die Liste: Was
		// das Plugin anlegt, traegt es (`saas/tests/plugin-praefix.test.ts`),
		// und was es traegt, gehoert dem Plugin. Darunter fallen auch die
		// Kopien beschaedigter Einstellungen (`saldofest_settings_corrupt_<Zeit>`,
		// F-P08), deren Namen zur Laufzeit entstehen.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Deinstallation, eigene Optionen am eigenen Praefix.
		$sf_options = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( 'saldofest_' ) . '%'
			)
		);
		foreach ( (array) $sf_options as $sf_name ) {
			delete_option( (string) $sf_name );
		}

		// The event log holds no accounting records.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall cleanup of the plugin's own log table.
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}saldofest_log" );

		/*
		 * Kept deliberately, with or without the switch (invoice protection, 7.7):
		 *  - {$wpdb->prefix}saldofest_invoices and all invoice files under
		 *    wp-content/uploads/saldofest/rechnungen/
		 *  - {$wpdb->prefix}saldofest_invoice_counter (no number is issued twice across reinstalls)
		 *  - {$wpdb->prefix}saldofest_exports and the export files (bookkeeping artifacts)
		 *
		 * Not touched here: the serializer compile cache, which lives in the system
		 * temp directory since Paket 12a. It holds no data, carries the plugin
		 * version in its name, and the operating system clears it.
		 */
	};

	if ( is_multisite() ) {
		$sf_offset = 0;
		$sf_batch  = 100;
		while ( true ) {
			$sf_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => $sf_batch,
					'offset' => $sf_offset,
				)
			);
			if ( ! is_array( $sf_ids ) || array() === $sf_ids ) {
				break;
			}
			foreach ( $sf_ids as $sf_blog_id ) {
				switch_to_blog( (int) $sf_blog_id );
				$sf_uninstall_site();
				restore_current_blog();
			}
			if ( count( $sf_ids ) < $sf_batch ) {
				break;
			}
			$sf_offset += $sf_batch;
		}
	} else {
		$sf_uninstall_site();
	}
} )();
