<?php
/**
 * Die Flächen der Leitung: der eine Hinweis oben, die Karte auf dem Abgleich-Reiter, die Statuszeile der Einstellungen
 * (Paket 2, Schritt 5.2, Phase C; Zustandsliste §2.3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Plugin;
use Saldofest\Sync\Leitung;
use Saldofest\Sync\Leitungsbild;
use Saldofest\Sync\PushQueue;
use Saldofest\Zeitplan;

defined( 'ABSPATH' ) || exit;

/**
 * Zeichnet den Hauptzustand und seine Begleitzeilen - jeder Bildschirm höchstens einen Satz je Lage (G4).
 *
 * Bis zum 12.10.2026 zeichneten drei Flächen vier Zustände je selbst: Der Abgleich-Reiter zeigte unter dem globalen
 * Hinweis dieselbe Lage noch einmal, in drei Kästen untereinander, und dazu „Die Saldofest-App ist gerade nicht
 * erreichbar“ (LGP-5153-011, LGP-0227-028). Jetzt fragt jede Fläche hier, und hier steht jeder Satz einmal.
 */
final class Leitungshinweis {

	/**
	 * Die Option, die eine ausgeblendete Lage bis zu ihrem Ende stumm hält (F-P04): ihr Zustand und ihr erster Zeitpunkt
	 * (`schluessel()`). Eine neue Lage hat einen anderen Vermerk und steht wieder da.
	 */
	public const WEGGEKLICKT = 'saldofest_pushfail_notice_dismissed';

	/**
	 * H: der Hinweis oben - auf der Übersicht, der Plugin-Liste und allen Saldofest-Reitern außer „Abgleich“; dort steht
	 * die Karte (Zustandsliste §2.3).
	 */
	public static function hinweis(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) || self::auf_dem_abgleich() ) {
			return;
		}
		$haupt = Leitungsbild::haupt();
		if ( null !== $haupt && Plugin::auf_fremder_seite() && ! self::auf_fremden_seiten( $haupt ) ) {
			$haupt = null;
		}
		if ( null !== $haupt && Leitung::L1_ANGEHALTEN !== $haupt['zustand'] && self::global_sichtbar( $haupt ) ) {
			$satz = Leitungsbild::satz( $haupt );
			echo '<div class="notice notice-' . esc_attr( self::klasse( $satz['ton'] ) ) . '" lang="de" data-sf-weg="abgleich"><p>' . esc_html( $satz['text'] ) . '</p>';
			self::begleitzeilen( $haupt );
			self::knopf_oder_satz( $satz['knopf'] );
			if ( self::ausblendbar( $haupt ) ) {
				$weg = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_dismiss_pushfail' ), 'saldofest_dismiss_pushfail' );
				echo '<p><a href="' . esc_url( $weg ) . '">' . esc_html__( 'Nicht mehr anzeigen', 'saldofest' ) . '</a></p>';
			}
			echo '</div>';
		} else {
			// A stalled scheduler holds not only the transmission but also invoices, their delivery and the archive
			// check - in a shop without a connection too.
			$zeitplan = Zeitplan::lage();
			if ( null !== $zeitplan ) {
				echo '<div class="notice notice-error" lang="de" data-sf-weg="abgleich"><p>' . esc_html( Zeitplan::satz( $zeitplan ) ) . '</p></div>';
			}
			if ( PushQueue::full() ) {
				echo '<div class="notice notice-info" lang="de" data-sf-weg="abgleich"><p>' . esc_html( Leitungsbild::voll_satz( false ) ) . '</p></div>';
			}
			// If the plugin compensates a wrong server clock, it says so - yellow, because the merchant should have it
			// set; a wrong clock of the app shows only on the tab.
			$uhr = Leitungsbild::uhr_zeile();
			if ( null !== $uhr && 'warning' === $uhr['ton'] ) {
				echo '<div class="notice notice-warning" lang="de" data-sf-weg="abgleich"><p>' . esc_html( $uhr['text'] ) . '</p></div>';
			}
		}
		self::parkliste( true );
	}

	/**
	 * A: die Karte oben auf dem Abgleich-Reiter - Hauptzustand mit Satz und Knopf, dann die Begleitzeilen.
	 *
	 * @param array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null}|null $haupt Der Hauptzustand, wie ihn der Reiter mit seinen eigenen Abrufen sieht.
	 */
	public static function karte( ?array $haupt ): void {
		if ( null === $haupt ) {
			$zeitplan = Zeitplan::lage();
			if ( null !== $zeitplan ) {
				echo '<div class="notice notice-error inline" style="margin:8px 0 16px"><p>' . esc_html( Zeitplan::satz( $zeitplan ) ) . '</p></div>';
			}
			if ( PushQueue::full() ) {
				echo '<p style="color:#646970">' . esc_html( Leitungsbild::voll_satz( false ) ) . '</p>';
			}
			$uhr = Leitungsbild::uhr_zeile();
			if ( null !== $uhr ) {
				echo 'warning' === $uhr['ton']
					? '<div class="notice notice-warning inline" style="margin:8px 0 16px"><p>' . esc_html( $uhr['text'] ) . '</p></div>'
					: '<p style="color:#646970">' . esc_html( $uhr['text'] ) . '</p>';
			}
			self::parkliste( false );
			return;
		}
		$satz = Leitungsbild::satz( $haupt );
		if ( 'info' === $satz['ton'] ) {
			echo '<p style="color:#646970">' . esc_html( $satz['text'] ) . '</p>';
		} else {
			echo '<div class="notice notice-' . esc_attr( self::klasse( $satz['ton'] ) ) . ' inline" style="margin:8px 0 16px"><p>' . esc_html( $satz['text'] ) . '</p>';
			self::begleitzeilen( $haupt );
			self::knopf_oder_satz( $satz['knopf'] );
			echo '</div>';
		}
		self::parkliste( false );
	}

	/**
	 * E: die Statuszeile der Einstellungen - den Satz trägt der Hinweis oben auf derselben Seite.
	 */
	public static function statuszeile(): ?string {
		$haupt = Leitungsbild::haupt();
		if ( null === $haupt || ( Leitung::N3_STOERUNG === $haupt['zustand'] && ! Leitungsbild::stoerung_lange( $haupt ) ) ) {
			return null;
		}
		if ( self::ausgeblendet( $haupt ) ) {
			// The notice above is dismissed; the card on the Abgleich screen still says what is and offers the way back.
			return sprintf(
				/* translators: %s: short name of the connection state */
				__( 'Zustand: %s – Einzelheiten im Bereich „Abgleich“.', 'saldofest' ),
				Leitungsbild::kurzname( $haupt['zustand'] )
			);
		}
		return sprintf(
			/* translators: %s: short name of the connection state */
			__( 'Zustand: %s – Einzelheiten im Hinweis oben auf dieser Seite.', 'saldofest' ),
			Leitungsbild::kurzname( $haupt['zustand'] )
		);
	}

	/**
	 * Ob ein Hauptzustand auch auf der Übersicht und der Plugin-Liste stehen darf (Richtlinie 11 des
	 * Plugin-Verzeichnisses). Dort steht nur eine Störung, die verschwindet, sobald sie behoben ist.
	 *
	 * Nicht dort, sondern nur auf den Seiten des Plugins:
	 * - eine Bitte um ein Abo - Testphase oder Abo zu Ende, mit „Tarif wählen“ oder „Abo abschließen“;
	 * - jede Lage, aus der nur „Neu verbinden“ führt - getrennt, umgezogen, als Kopie gekennzeichnet, der Schlüssel
	 *   unlesbar, unbekannt oder ersetzt. Wer den Shop selbst aus der Saldofest-App entfernt hat, hat nichts zu beheben;
	 *   auf einer Seite, die er für etwas anderes geöffnet hat, wäre der Satz eine Aufforderung, zurückzukommen. Welche
	 *   Lagen das sind, sagt ihr Knopf - eine neue folgt der Regel von selbst.
	 *
	 * Auf den Seiten des Plugins lässt sich der Hinweis zu beidem ausblenden (`ausblendbar()`).
	 *
	 * @param array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null} $haupt Der Hauptzustand.
	 */
	public static function auf_fremden_seiten( array $haupt ): bool {
		if ( in_array( $haupt['zustand'], array( Leitung::K3_TESTPHASE_ENDE, Leitung::K4_ABO_ENDE ), true ) ) {
			return false;
		}
		$knopf = Leitungsbild::satz( $haupt )['knopf'];
		return null === $knopf || 'verbinden' !== $knopf['art'];
	}

	/**
	 * Ob sich der Hinweis oben zu dieser Lage ausblenden lässt: die Störung - und alles, was nur auf den Seiten des Plugins
	 * steht, also die Bitte um ein Abo und jede Lage, aus der nur „Neu verbinden“ führt. Wer den Dienst verlassen hat und
	 * das Plugin für Export und E-Rechnung behält, soll den Kasten nicht bei jedem Export wieder lesen. Was eine laufende
	 * Übertragung anhält und sich beheben lässt, bleibt stehen, bis es behoben ist.
	 *
	 * @param array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null} $haupt Der Hauptzustand.
	 */
	public static function ausblendbar( array $haupt ): bool {
		return Leitung::N3_STOERUNG === $haupt['zustand'] || ! self::auf_fremden_seiten( $haupt );
	}

	/**
	 * Der Vermerk einer ausgeblendeten Lage: ihr Zustand und ihr erster Zeitpunkt.
	 *
	 * @param array{zustand: string, seit: int|null} $haupt Der Hauptzustand.
	 */
	public static function schluessel( array $haupt ): string {
		return $haupt['zustand'] . ':' . ( null === $haupt['seit'] ? '' : (string) $haupt['seit'] );
	}

	/**
	 * Ob der Händler den Hinweis zu genau dieser Lage ausgeblendet hat.
	 *
	 * @param array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null} $haupt Der Hauptzustand.
	 */
	public static function ausgeblendet( array $haupt ): bool {
		if ( ! self::ausblendbar( $haupt ) ) {
			return false;
		}
		$vermerk = (string) get_option( self::WEGGEKLICKT, '' );
		if ( '' === $vermerk ) {
			return false;
		}
		// An older version noted only the time of a disturbance; such a note keeps its effect.
		return self::schluessel( $haupt ) === $vermerk
			|| ( Leitung::N3_STOERUNG === $haupt['zustand'] && null !== $haupt['seit'] && (string) $haupt['seit'] === $vermerk );
	}

	/**
	 * Ob der Hauptzustand auch außerhalb des Reiters steht: Eine Störung erst nach 24 Stunden, eine Störung beim Dienst
	 * sofort - und keine Lage, die der Händler ausgeblendet hat.
	 *
	 * @param array{zustand: string, seit: int|null, code: string|null, ursache: string|null, details: array<string, mixed>, hinweis: string|null} $haupt Der Hauptzustand.
	 */
	private static function global_sichtbar( array $haupt ): bool {
		if ( Leitung::N3_STOERUNG === $haupt['zustand'] && 'service_unavailable' !== $haupt['code'] && ! Leitungsbild::stoerung_lange( $haupt ) ) {
			return false;
		}
		return ! self::ausgeblendet( $haupt );
	}

	/**
	 * Die Begleitzeilen unter einem Hauptzustand (§2.2): der stehende Zeitplan, die volle Warteschlange und eine
	 * ausgeglichene Uhr.
	 *
	 * @param array{zustand: string} $haupt Der Hauptzustand.
	 */
	private static function begleitzeilen( array $haupt ): void {
		$zeitplan = Leitungsbild::L5_ZEITPLAN === $haupt['zustand'] ? null : Zeitplan::lage();
		if ( null !== $zeitplan ) {
			echo '<p>' . esc_html( Zeitplan::zeile( $zeitplan ) ) . '</p>';
		}
		if ( PushQueue::full() ) {
			echo '<p>' . esc_html( Leitungsbild::voll_satz( true ) ) . '</p>';
		}
		$uhr = Leitungsbild::uhr_zeile();
		if ( null !== $uhr ) {
			echo '<p>' . esc_html( $uhr['text'] ) . '</p>';
		}
	}

	/**
	 * D1: die zurückgewiesenen Bestellungen, mit Nummer, Link und Feld (LGP-0226-003).
	 *
	 * @param bool $als_hinweis Als eigener Kasten oben (H) oder als Zeile auf der Karte (A).
	 */
	private static function parkliste( bool $als_hinweis ): void {
		// The answer to "Erneut versuchen" stands where the red notice stood.
		if ( $als_hinweis && isset( $_GET['sf_queue_retry'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			$rueckmeldung = Flash::take( 'warteschlange' );
			if ( '' !== $rueckmeldung ) {
				echo '<div class="notice notice-info" lang="de" data-sf-weg="abgleich"><p>' . esc_html( $rueckmeldung ) . '</p></div>';
			}
		}
		$geparkt = PushQueue::blocked();
		if ( array() === $geparkt ) {
			return;
		}
		$teile = Leitungsbild::parkliste( $geparkt );
		echo $als_hinweis ? '<div class="notice notice-error" data-sf-weg="abgleich"><p>' : '<div class="notice notice-error inline" style="margin:8px 0 16px"><p>';
		echo esc_html( $teile['anfang'] ) . ' ';
		$namen = array();
		foreach ( $teile['eintraege'] as $eintrag ) {
			$order   = wc_get_order( $eintrag['id'] );
			$name    = esc_html( $eintrag['name'] );
			$namen[] = $order instanceof \WC_Order
				? '<a href="' . esc_url( $order->get_edit_order_url() ) . '">' . $name . '</a>' . esc_html( $eintrag['zusatz'] )
				: $name . esc_html( $eintrag['zusatz'] );
		}
		echo wp_kses_post( implode( ', ', $namen ) );
		if ( '' !== $teile['weitere'] ) {
			echo ' ' . esc_html( $teile['weitere'] );
		}
		echo '. ' . esc_html( $teile['rat'] ) . '</p>';
		$retry = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_retry_blocked' ), 'saldofest_retry_blocked' );
		echo '<p><a class="button" href="' . esc_url( $retry ) . '">' . esc_html__( 'Erneut versuchen', 'saldofest' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Der Knopf eines Zustands - oder, ohne das Recht dazu, der Satz, wer ihn drücken kann.
	 *
	 * @param array{text: string, ziel: string, art: string, recht: string}|null $knopf Der Knopf.
	 */
	private static function knopf_oder_satz( ?array $knopf ): void {
		if ( null === $knopf ) {
			return;
		}
		if ( ! current_user_can( $knopf['recht'] ) ) {
			echo '<p>' . esc_html( self::ohne_recht( $knopf ) ) . '</p>';
			return;
		}
		switch ( $knopf['art'] ) {
			case 'verbinden':
				AbgleichTab::verbinden_formular( array( array( \Saldofest\Sync\WireConnect::MODUS_ANMELDEN, $knopf['text'], true ) ) );
				return;
			case 'post':
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>';
				wp_nonce_field( $knopf['ziel'] );
				echo '<input type="hidden" name="action" value="' . esc_attr( $knopf['ziel'] ) . '" />';
				echo '<button type="submit" class="button button-primary">' . esc_html( $knopf['text'] ) . '</button>';
				FormRender::submit_guard( __( 'Wird geprüft …', 'saldofest' ) );
				echo '</p></form>';
				return;
			case 'app':
				echo '<p><a class="button button-primary" target="_blank" rel="noopener" href="' . esc_url( $knopf['ziel'] ) . '">' . esc_html( $knopf['text'] ) . '</a></p>';
				return;
			default:
				echo '<p><a class="button" href="' . esc_url( $knopf['ziel'] ) . '">' . esc_html( $knopf['text'] ) . '</a></p>';
		}
	}

	/**
	 * Wer den Knopf drücken kann, wenn es dieses Benutzerkonto nicht kann.
	 *
	 * @param array{art: string, recht: string} $knopf Der Knopf.
	 */
	private static function ohne_recht( array $knopf ): string {
		if ( 'update_plugins' === $knopf['recht'] ) {
			return __( 'Nur ein Benutzerkonto, das Plugins aktualisieren darf, kann Saldofest aktualisieren.', 'saldofest' );
		}
		if ( 'verbinden' === $knopf['art'] ) {
			return __( 'Nur ein Benutzerkonto mit Administratorrechten kann den Shop neu verbinden.', 'saldofest' );
		}
		if ( 'post' === $knopf['art'] ) {
			return __( 'Nur ein Benutzerkonto mit Administratorrechten kann die Erneuerung prüfen.', 'saldofest' );
		}
		return __( 'Nur ein Benutzerkonto mit Administratorrechten kann das erledigen.', 'saldofest' );
	}

	/**
	 * Die Klasse des WordPress-Hinweises zu einem Ton.
	 *
	 * @param string $ton `error`, `warning` oder `info`.
	 */
	private static function klasse( string $ton ): string {
		return in_array( $ton, array( 'error', 'warning', 'info' ), true ) ? $ton : 'error';
	}

	/**
	 * Ob gerade der Abgleich-Reiter gezeichnet wird - dort steht die Karte statt des Hinweises.
	 */
	private static function auf_dem_abgleich(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return null !== $screen && false !== strpos( (string) $screen->id, Plugin::PAGE_SLUG ) && 'abgleich' === AdminPage::current_tab();
	}
}
