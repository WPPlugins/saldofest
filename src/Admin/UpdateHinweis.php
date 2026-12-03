<?php
/**
 * Der Hinweis einer neuen Fassung in der Plugin-Liste.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Zeigt unter „Es ist eine neue Version verfügbar“ den Satz, den die neue Fassung im Abschnitt „Upgrade Notice“ ihres
 * readme mitbringt.
 *
 * Warum: Wer das kostenlose Plugin ohne Konto nutzt, hat Saldofest keine Adresse gegeben. Enthält eine Fassung einen
 * Fehler, der Rechnungen oder Buchungsstapel betrifft, ist die Aktualisierung der einzige Weg, auf dem diese Shops
 * davon erfahren - und WordPress zeigt den Satz aus dem readme in der Plugin-Liste nur, wenn das Plugin ihn ausgibt.
 * Was der Satz sagen muss (was falsch war, welche Monate, was zu tun ist), steht im Betriebshandbuch (RB5, RB23).
 * Shops, die das Plugin vor dem Listing als ZIP installiert haben, erreicht auch dieser Weg nicht.
 */
final class UpdateHinweis {

	/**
	 * Den Hinweis für genau dieses Plugin anmelden - die Aktion trägt den Dateinamen im Namen.
	 */
	public static function register(): void {
		if ( ! function_exists( 'plugin_basename' ) || ! defined( 'SALDOFEST_FILE' ) ) {
			return;
		}
		add_action( 'in_plugin_update_message-' . plugin_basename( SALDOFEST_FILE ), array( self::class, 'zeigen' ), 10, 2 );
	}

	/**
	 * Gibt den Satz der neuen Fassung aus, wenn sie einen mitbringt.
	 *
	 * @param array<string, mixed>              $plugin_data Die Angaben des installierten Plugins (unbenutzt).
	 * @param object|array<string, mixed>|mixed $antwort     Die Antwort des Verzeichnisses zu dieser Aktualisierung.
	 */
	public static function zeigen( $plugin_data, $antwort ): void {
		Typografie::drucken( static fn() => self::zeigen_inhalt( $plugin_data, $antwort ) );
	}

	/**
	 * What `zeigen()` prints; it binds the output (`Typografie::drucken()`).
	 *
	 * @param array<string, mixed>              $plugin_data Die Angaben des installierten Plugins (unbenutzt).
	 * @param object|array<string, mixed>|mixed $antwort     Die Antwort des Verzeichnisses zu dieser Aktualisierung.
	 */
	private static function zeigen_inhalt( $plugin_data, $antwort ): void {
		unset( $plugin_data );
		$satz = self::satz( $antwort );
		if ( '' === $satz ) {
			return;
		}
		echo '<br /><strong>' . esc_html__( 'Hinweis zu dieser Fassung:', 'saldofest' ) . '</strong> ' . esc_html( $satz );
	}

	/**
	 * Der Satz aus `upgrade_notice` als reiner Text - ohne Auszeichnung, auf eine Zeile gebracht.
	 *
	 * @param object|array<string, mixed>|mixed $antwort Die Antwort des Verzeichnisses.
	 */
	public static function satz( $antwort ): string {
		$roh = '';
		if ( is_object( $antwort ) && isset( $antwort->upgrade_notice ) ) {
			$roh = $antwort->upgrade_notice;
		} elseif ( is_array( $antwort ) && isset( $antwort['upgrade_notice'] ) ) {
			$roh = $antwort['upgrade_notice'];
		}
		if ( ! is_string( $roh ) ) {
			return '';
		}
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $roh ) : strip_tags( $roh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- ohne WordPress (Proben) dieselbe Regel.
		$text = preg_replace( '/\s+/u', ' ', $text );
		return trim( is_string( $text ) ? $text : '' );
	}
}
