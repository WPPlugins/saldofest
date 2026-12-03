<?php
/**
 * Die eine Fehlerseite des Plugins: WordPress' Seite fuer eine verweigerte oder gescheiterte Aktion, mit dem Satz des
 * Plugins, einem Titel und dem Weg zurueck.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Bis zum 23.11.2026 rief jede Tuer `wp_die()` selbst - mit HTML aus maskierten Teilen und einem Rueckweg, den eine
 * Hilfsfunktion vorher maskiert hatte. Sicher war das, aber die Maskierung geschah vor der Ausgabe, und die Vorpruefung
 * des Plugin-Verzeichnisses verlangt sie beim Ausgeben. Jetzt maskiert diese eine Stelle, dort, wo `wp_die()` druckt:
 * den Satz mit `esc_html()`, das fertige HTML zusaetzlich durch `wp_kses_post()`, Titel und Linktext mit `esc_html()`,
 * die Adresse mit `esc_url()`.
 *
 * `wp_die()` zeichnet eine eigene Seite, deren `<html>` die Sprache der Verwaltung traegt, oft en_US; der deutsche Satz
 * und der Rueckweg tragen ihre eigene (WCAG 3.1.2).
 */
final class Fehlerseite {

	/**
	 * Ein Satz als Seite.
	 *
	 * @param string $satz         Was der Haendler oder Kunde liest, Klartext.
	 * @param string $titel        Fenstertitel, Klartext; leer: der von WordPress.
	 * @param int    $status       HTTP-Status der Seite.
	 * @param string $zurueck_url  Wohin der Link zurueck fuehrt; leer: der Zurueck-Link von WordPress (zur Seite davor).
	 * @param string $zurueck_text Was auf dem Link steht, Klartext.
	 * @return never
	 */
	public static function satz( string $satz, string $titel, int $status, string $zurueck_url = '', string $zurueck_text = '' ): void {
		self::html( '<div lang="de">' . esc_html( $satz ) . '</div>', $titel, $status, $zurueck_url, $zurueck_text );
	}

	/**
	 * HTML als Seite - fuer eine Seite mit eigenen Knoepfen. Aus maskierten Teilen gebaut; es geht beim Ausgeben noch
	 * einmal durch `wp_kses_post()`.
	 *
	 * @param string $html         Der Inhalt.
	 * @param string $titel        Fenstertitel, Klartext; leer: der von WordPress.
	 * @param int    $status       HTTP-Status der Seite.
	 * @param string $zurueck_url  Wohin der Link zurueck fuehrt; leer: der Zurueck-Link von WordPress.
	 * @param string $zurueck_text Was auf dem Link steht, Klartext.
	 * @return never
	 */
	public static function html( string $html, string $titel, int $status, string $zurueck_url = '', string $zurueck_text = '' ): void {
		if ( '' === $zurueck_url ) {
			wp_die(
				wp_kses_post( Typografie::html( $html ) ),
				esc_html( $titel ),
				array(
					'response'  => (int) $status,
					'back_link' => true,
				)
			);
		}
		wp_die(
			wp_kses_post( Typografie::html( $html ) ),
			esc_html( $titel ),
			array(
				'response'  => (int) $status,
				'link_url'  => esc_url( $zurueck_url ),
				'link_text' => '<span lang="de">' . esc_html( $zurueck_text ) . '</span>',
			)
		);
	}
}
