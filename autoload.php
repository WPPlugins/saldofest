<?php
/**
 * PSR-4-Autolader für den eigenen Namensraum des Plugins.
 *
 * Er stand in `saldofest.php`, und `uninstall.php` hatte ihn nicht — dort
 * wurde eine einzelne Datei von Hand nachgeladen. Seit das Deinstallieren
 * auch die Verbindung zum Dienst löst, braucht es dafür mehr als eine
 * Klasse. Eine von Hand gepflegte `require`-Liste wäre genau die
 * Bauart, an der die Cron-Haken schon einmal gerissen sind: Sie stimmt, bis
 * jemand eine Datei vergisst.
 *
 * @package Saldofest
 */

defined( 'ABSPATH' ) || exit;

spl_autoload_register(
	static function ( string $class_name ): void {
		if ( ! str_starts_with( $class_name, 'Saldofest\\' ) ) {
			return;
		}
		$relative = substr( $class_name, strlen( 'Saldofest\\' ) );
		$path     = __DIR__ . '/src/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);
