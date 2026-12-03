<?php
/**
 * Die Frage „Ist das hier Ihr echter Shop?“ und ihre Antworten (Bauplan
 * „Richtiger Shop“, E3 und E4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Installation;
use Saldofest\Invoice\Haltestelle;
use Saldofest\Invoice\InvoicesRepo;
use Saldofest\Plugin;
use Saldofest\Sync\Connection;
use Saldofest\Sync\WireConnect;

defined( 'ABSPATH' ) || exit;

/**
 * Was der Händler sieht, wenn eine Installation von ihrer Heimat abweicht -
 * und die drei Handgriffe, mit denen er antwortet.
 *
 * BEFUND LGP-0422-005: Eine Staging-Kopie mit neuen Salzen zeigte auf jeder
 * Übersicht einen roten, nicht abweisbaren Kasten „Die Sicherheitsschlüssel …
 * haben sich geändert … Neu verbinden“ - und der einzige Ausweg verband die
 * Testumgebung als weiteren Shop oder schickte den Starter-Händler dazu,
 * „einen Shop in der Saldofest-App zu entfernen“: den echten.
 *
 * Jetzt steht vor jedem anderen Hinweis die Frage, die wirklich zu beantworten
 * ist. Eine Kopie, die sich als solche zu erkennen gibt (andere Adresse in
 * einer Testumgebung, oder erklärt), bekommt einen ruhigen Satz nur auf den
 * eigenen Seiten; eine offene Frage steht auf jeder Seite, die uns angeht, denn
 * dahinter warten vielleicht Rechnungen echter Käufer.
 */
final class InstallationHinweis {

	/**
	 * Hinweis und Handgriffe anmelden.
	 */
	public static function register(): void {
		Plugin::notice( array( self::class, 'hinweis' ) );
		Guard::post( 'saldofest_installation_echt', array( self::class, 'echt' ), 'abgleich' );
		Guard::post( 'saldofest_installation_kopie', array( self::class, 'kopie' ), 'abgleich' );
		Guard::post( 'saldofest_installation_vorher', array( self::class, 'vorher' ), 'abgleich' );
	}

	/**
	 * Der Hinweis über jeder Seite, die uns angeht (`Plugin::notice`).
	 */
	public static function hinweis(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			return;
		}
		$lage = Installation::lage();
		if ( Installation::HEIMISCH === $lage ) {
			self::vorher_kasten();
			return;
		}
		if ( self::als_hinweis( $lage, Installation::wirkt_nach_aussen(), self::eigene_seite(), AdminPage::current_tab() ) ) {
			self::kasten( $lage );
		}
	}

	/**
	 * Ob der Kasten einer abweichenden Installation als Hinweis oben steht.
	 *
	 * Wo nichts nach außen wirkt, hält die Pause nichts zurück - die Frage wäre Lärm (§2.5); die Lage bleibt
	 * trotzdem, und wer das Rechnungsmodul einschaltet, sieht sie sofort. Eine Kopie ist gewollt: kein Kasten auf
	 * Übersicht und Plugin-Liste. Und auf dem Reiter Abgleich steht derselbe Kasten im Reiter selbst, vor jedem
	 * anderen Zustand - als Hinweis darüber stand er dort ein zweites Mal.
	 *
	 * @param string $lage         `Installation::lage()`, nicht heimisch.
	 * @param bool   $wirkt        `Installation::wirkt_nach_aussen()`.
	 * @param bool   $eigene_seite Ob der Bildschirm eine Seite von Saldofest ist.
	 * @param string $reiter       Der Reiter dieser Seite (`AdminPage::current_tab()`).
	 */
	public static function als_hinweis( string $lage, bool $wirkt, bool $eigene_seite, string $reiter ): bool {
		if ( ! $wirkt ) {
			return false;
		}
		if ( Installation::KOPIE === $lage && ! $eigene_seite ) {
			return false;
		}
		return ! ( $eigene_seite && 'abgleich' === $reiter );
	}

	/**
	 * Der Kasten zur Lage - als Hinweis und auf dem Abgleich-Reiter.
	 *
	 * @param string $lage `Installation::lage()`.
	 */
	public static function kasten( string $lage ): void {
		$akte   = Installation::akte();
		$bisher = null === $akte ? '' : $akte['adresse'];
		$jetzt  = Installation::adresse();
		if ( Installation::UNBEKANNT === $lage ) {
			echo '<div class="notice notice-error" lang="de"><p><strong>' . esc_html__( 'Saldofest hat angehalten: Die Website-Adresse dieser Installation ist leer oder ungültig.', 'saldofest' ) . '</strong> ';
			echo esc_html__( 'Sie steht unter Einstellungen → Allgemein → Website-Adresse (URL). Bis sie stimmt, vergibt Saldofest keine Rechnungsnummern, verschickt keine Rechnungen und überträgt nichts.', 'saldofest' ) . '</p></div>';
			return;
		}
		if ( Installation::GESPERRT === $lage ) {
			// Paket 2, Schritt 5.8b-1 ([770]): Die Entscheidung fiel in der App - hier steht nur, was sie bewirkt, und der eine
			// Weg zurück: neu verbinden, mit der Bestätigung in der App.
			echo '<div class="notice notice-error" lang="de"><p><strong>' . esc_html__( 'Diese Installation ist in Ihrem Saldofest-Konto als Kopie Ihres Shops gekennzeichnet.', 'saldofest' ) . '</strong> ';
			echo esc_html__( 'Saldofest vergibt hier keine Rechnungsnummern, verschickt keine Rechnungen und überträgt nichts. Ist das hier Ihr echter Shop – etwa weil eine Testumgebung auf den Live-Shop übertragen wurde –, verbinden Sie ihn neu.', 'saldofest' ) . '</p>';
			self::antwort_echt( $jetzt );
			echo '</div>';
			return;
		}
		if ( Installation::KOPIE === $lage ) {
			echo '<div class="notice notice-info" lang="de"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: address of the real shop */
					__( 'Diese Installation ist eine Kopie Ihres Shops (%s). Saldofest vergibt hier keine Rechnungsnummern, verschickt keine Rechnungen und überträgt nichts. Sie müssen nichts tun – am einfachsten deaktivieren Sie Saldofest hier.', 'saldofest' ),
					$bisher
				)
			) . '</p>';
			echo '<details><summary>' . esc_html__( 'Das stimmt nicht – das hier ist mein echter Shop', 'saldofest' ) . '</summary>';
			self::antwort_echt( $jetzt );
			echo '</details></div>';
			return;
		}
		echo '<div class="notice notice-error" lang="de"><p><strong>' . esc_html__( 'Saldofest hat angehalten: Ist das hier Ihr echter Shop?', 'saldofest' ) . '</strong></p>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: previous address and environment, 2: current address and environment */
				__( 'Diese WordPress-Installation läuft anders als bisher – bisher: %1$s, jetzt: %2$s. Das passiert bei einem Umzug, oder wenn eine Kopie des Shops entsteht, etwa eine Testumgebung.', 'saldofest' ),
				$bisher . ( null === $akte ? '' : ' (' . $akte['umgebung'] . ')' ),
				$jetzt . ' (' . Installation::umgebung() . ')'
			)
		) . '</p>';
		echo '<p>' . esc_html__( 'Bis Sie antworten, vergibt Saldofest hier keine Rechnungsnummern, verschickt keine Rechnungen an Käufer und überträgt nichts an Ihr Saldofest-Konto. Es geht nichts verloren.', 'saldofest' ) . '</p>';
		self::antwort_echt( $jetzt );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 12px">';
		wp_nonce_field( 'saldofest_installation_kopie' );
		echo '<input type="hidden" name="action" value="saldofest_installation_kopie" />';
		echo '<button type="submit" class="button">' . esc_html__( 'Nein, das ist eine Kopie oder Testumgebung', 'saldofest' ) . '</button>';
		FormRender::submit_guard( __( 'Wird gespeichert …', 'saldofest' ) );
		echo '</form></div>';
	}

	/**
	 * Die Antwort „echter Shop“ - im Shop nur ohne Verbindung (E4).
	 *
	 * @param string $jetzt Die Adresse, unter der diese Installation läuft.
	 */
	private static function antwort_echt( string $jetzt ): void {
		if ( Connection::enrolled() ) {
			// Ein verbundener Shop bestätigt in der App (E4): Dort sieht der
			// Kontoinhaber beide Adressen und wann sich der Shop unter der alten
			// zuletzt gemeldet hat. Der Knopf ist der Weg des Verbindens - mit
			// der alten Kennung, also als Umzug (E5/E6).
			echo '<p>' . esc_html__( 'Ist das Ihr echter Shop, zum Beispiel nach einem Umzug? Dann bestätigen Sie den Umzug in Ihrem Saldofest-Konto – erst danach laufen Rechnungen und Übertragung weiter.', 'saldofest' ) . '</p>';
			if ( current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 8px">';
				wp_nonce_field( 'saldofest_verbinden' );
				echo '<input type="hidden" name="action" value="saldofest_verbinden" />';
				echo '<input type="hidden" name="sf_modus" value="' . esc_attr( WireConnect::MODUS_ANMELDEN ) . '" />';
				echo '<button type="submit" class="button button-primary">' . esc_html__( 'Ja, das ist mein echter Shop – in Saldofest bestätigen', 'saldofest' ) . '</button>';
				FormRender::submit_guard( __( 'Wird gespeichert …', 'saldofest' ) );
				echo '</form>';
			}
			return;
		}
		if ( ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			echo '<p>' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann das bestätigen.', 'saldofest' ) . '</p>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 8px">';
		wp_nonce_field( 'saldofest_installation_echt' );
		echo '<input type="hidden" name="action" value="saldofest_installation_echt" />';
		echo '<p><label><input type="checkbox" name="sf_echt_bestaetigt" value="1" required /> ';
		echo esc_html(
			sprintf(
				/* translators: %s: current shop address */
				__( 'Ich bestätige: Unter %s läuft ab jetzt mein echter Shop. Ist das in Wahrheit eine Kopie, entstehen doppelte Rechnungsnummern.', 'saldofest' ),
				$jetzt
			)
		) . '</label></p>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Ja, das ist mein echter Shop', 'saldofest' ) . '</button>';
		FormRender::submit_guard( __( 'Wird gespeichert …', 'saldofest' ) );
		echo '</form>';
	}

	/**
	 * Nach einem Umzug: was aus der Zeit davor offen ist (E4).
	 *
	 * Nur solange die Entscheidung aussteht und es etwas zu entscheiden gibt.
	 */
	private static function vorher_kasten(): void {
		$vorher = Installation::vorher();
		if ( null === $vorher || Installation::VORHER_OFFEN !== $vorher['entscheidung'] || ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			return;
		}
		$rechnungen   = InvoicesRepo::offen_vor( gmdate( 'Y-m-d H:i:s', $vorher['grenze'] ) );
		$bestellungen = count( Haltestelle::wartende() );
		if ( 0 === $rechnungen + $bestellungen ) {
			return;
		}
		echo '<div class="notice notice-warning" lang="de"><p>' . esc_html(
			sprintf(
				/* translators: 1: number of unsent invoices, 2: number of orders without invoice */
				__( 'Aus der Zeit vor dem Umzug sind %1$s Rechnungen nicht verschickt und %2$s Bestellungen ohne Rechnung. Möglicherweise hat der bisherige Server sie schon erledigt. Saldofest holt sie erst nach, wenn Sie es sagen.', 'saldofest' ),
				\Saldofest\Format::count( (int) $rechnungen ),
				\Saldofest\Format::count( (int) $bestellungen )
			)
		) . '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 12px">';
		wp_nonce_field( 'saldofest_installation_vorher' );
		echo '<input type="hidden" name="action" value="saldofest_installation_vorher" />';
		echo '<button type="submit" class="button button-primary" name="sf_vorher" value="' . esc_attr( Installation::VORHER_NACHHOLEN ) . '">' . esc_html__( 'Jetzt nachholen', 'saldofest' ) . '</button> ';
		echo '<button type="submit" class="button" name="sf_vorher" value="' . esc_attr( Installation::VORHER_VERWORFEN ) . '">' . esc_html__( 'Nicht nachholen – der bisherige Server hat sie erledigt', 'saldofest' ) . '</button>';
		FormRender::submit_guard( __( 'Wird gespeichert …', 'saldofest' ) );
		echo '</form></div>';
	}

	/**
	 * Handgriff „Ja, das ist mein echter Shop“.
	 */
	public static function echt(): void {
		check_admin_referer( 'saldofest_installation_echt' );
		self::recht( Plugin::CAPABILITY_ACCOUNT );
		if ( empty( $_POST['sf_echt_bestaetigt'] ) ) {
			self::zurueck( __( 'Bitte setzen Sie das Häkchen, wenn hier Ihr echter Shop läuft. Es wurde nichts geändert.', 'saldofest' ), false );
		}
		if ( ! Installation::bestaetige_echt() ) {
			self::zurueck( __( 'Dieser Shop ist mit einem Saldofest-Konto verbunden; den Umzug bestätigen Sie dort. Es wurde nichts geändert.', 'saldofest' ), false );
		}
		self::zurueck( __( 'Bestätigt: Hier läuft Ihr echter Shop. Zurückgehaltene Rechnungen entstehen jetzt und gehen hinaus.', 'saldofest' ), true );
	}

	/**
	 * Handgriff „Nein, das ist eine Kopie“.
	 */
	public static function kopie(): void {
		check_admin_referer( 'saldofest_installation_kopie' );
		self::recht( Plugin::CAPABILITY );
		Installation::erklaere_kopie();
		self::zurueck( __( 'Vermerkt: Diese Installation ist eine Kopie. Saldofest vergibt hier keine Rechnungsnummern, verschickt keine Rechnungen und überträgt nichts.', 'saldofest' ), true );
	}

	/**
	 * Handgriff „nachholen“ oder „nicht nachholen“ nach einem Umzug.
	 */
	public static function vorher(): void {
		check_admin_referer( 'saldofest_installation_vorher' );
		self::recht( Plugin::CAPABILITY_ACCOUNT );
		$vorher = Installation::vorher();
		$wahl   = isset( $_POST['sf_vorher'] ) ? sanitize_key( wp_unslash( $_POST['sf_vorher'] ) ) : '';
		if ( null === $vorher || ! in_array( $wahl, array( Installation::VORHER_NACHHOLEN, Installation::VORHER_VERWORFEN ), true ) ) {
			self::zurueck( __( 'Es gibt nichts zu entscheiden. Es wurde nichts geändert.', 'saldofest' ), false );
		}
		Installation::entscheide_vorher( $wahl );
		if ( Installation::VORHER_VERWORFEN === $wahl ) {
			InvoicesRepo::vorher_uebergehen( gmdate( 'Y-m-d H:i:s', $vorher['grenze'] ) );
		}
		Haltestelle::wartende_entscheiden( Installation::VORHER_NACHHOLEN === $wahl );
		self::zurueck(
			Installation::VORHER_NACHHOLEN === $wahl
				? __( 'Saldofest holt die Rechnungen aus der Zeit vor dem Umzug jetzt nach.', 'saldofest' )
				: __( 'Vermerkt: Die Rechnungen aus der Zeit vor dem Umzug hat der bisherige Server erledigt. Saldofest holt sie nicht nach; jede einzelne lässt sich im Bereich „E-Rechnung“ trotzdem noch versenden.', 'saldofest' ),
			true
		);
	}

	/**
	 * Ob wir auf einer unserer eigenen Seiten sind (nicht Übersicht oder Plugin-Liste).
	 */
	private static function eigene_seite(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && false !== strpos( (string) $screen->id, Plugin::PAGE_SLUG );
	}

	/**
	 * Das Recht, oder die Absage auf dem gemeinsamen Weg (`Guard::deny()`):
	 * nichts geändert, Weg zurück, Zeile im Ereignisprotokoll.
	 *
	 * @param string $recht Benötigte Berechtigung.
	 */
	private static function recht( string $recht ): void {
		if ( ! current_user_can( $recht ) ) {
			Guard::deny( 'installation_antwort' );
		}
	}

	/**
	 * Zurück auf den Abgleich-Reiter, mit dem Satz.
	 *
	 * @param string $satz Was geschah.
	 * @param bool   $ok   Ob es geglückt ist.
	 */
	private static function zurueck( string $satz, bool $ok ): void {
		Flash::set( 'abgleich', $satz );
		wp_safe_redirect( AdminPage::url( 'abgleich', array( 'sf_installation' => $ok ? 'ok' : 'fehler' ) ) );
		exit;
	}
}
