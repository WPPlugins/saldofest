<?php
/**
 * Die Kontenzuordnung als Blatt fuer die Kanzlei - bevor der erste Stapel entsteht (Paket 3, LGP-0228-018).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

use Saldofest\Archiv\Zuordnung;
use Saldofest\Download;
use Saldofest\Plugin;
use Saldofest\Settings;

/**
 * Der Weg zum Blatt mit der Zuordnung (`Archiv\Zuordnung`) - fuer den Schritt, bevor gebucht wird.
 *
 * WARUM ES DIESE KLASSE GIBT. Die Zuordnung entsteht im Assistenten; die Kanzlei, die sie verantwortet, sah sie zum
 * ersten Mal auf dem Begleitblatt des ersten Stapels. Die Empfehlung am Ende des Assistenten lautete „Senden Sie den
 * ersten Buchungsstapel zur Kontrolle an Ihre Kanzlei“ - die Kanzlei pruefte also einen Stapel, der ab Werk beim Import
 * festgeschrieben wird, und eine falsche Zuordnung kostete einen Wiederholungslauf. Jetzt gibt es die Zuordnung als
 * Blatt, in Schritt 5 und in den Einstellungen: dieselben Zeilen wie auf dem Begleitblatt (`CompanionSheet`), dazu was
 * nicht eingetragen ist und die Kopfwerte, mit denen der Stapel in den Mandanten passt.
 */
final class Zuordnungsblatt {

	/**
	 * Den Download anmelden.
	 */
	public static function register(): void {
		Guard::post( 'saldofest_zuordnungsblatt', array( self::class, 'handle' ), 'einstellungen' );
	}

	/**
	 * Die Adresse des Blattes, mit Einmal-Token.
	 */
	public static function url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_zuordnungsblatt' ), 'saldofest_zuordnungsblatt' );
	}

	/**
	 * Rechte und Token pruefen, das Blatt ausliefern.
	 */
	public static function handle(): void {
		check_admin_referer( 'saldofest_zuordnungsblatt' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'einstellungen' );
		}
		$bytes = Zuordnung::pdf( Settings::all(), \Saldofest\Format::seitentitel(), time() );
		Download::begin_stream( 'application/pdf', Zuordnung::name( time() ), strlen( $bytes ) );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PDF bytes, delivered as an attachment.
		exit;
	}

	/**
	 * Der Knopf zum Blatt - fuer Schritt 5 und die Einstellungen.
	 */
	public static function knopf(): void {
		echo '<p><a class="button" href="' . esc_url( self::url() ) . '">' . esc_html__( 'Kontenzuordnung für Ihre Kanzlei (PDF)', 'saldofest' ) . '</a></p>';
	}
}
