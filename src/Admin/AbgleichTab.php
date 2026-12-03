<?php
/**
 * Tab "Abgleich" (Blaupause 3.6): value teaser, connect flow, months list.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Extf\PaymentGateways;
use Saldofest\Export\OrderSnapshots;
use Saldofest\Invoice\InvoiceSettings;
use Saldofest\Money;
use Saldofest\Plugin;
use Saldofest\Settings;
use Saldofest\Sync\Client;
use Saldofest\Sync\DailySync;
use Saldofest\Sync\Connection;
use Saldofest\Sync\Leitung;
use Saldofest\Sync\Leitungsbild;
use Saldofest\Sync\WireConnect;

defined( 'ABSPATH' ) || exit;

/**
 * State A (no account): locally computed teaser - only providers with
 * actual previous-month payments are named, never estimated amounts.
 * State B (connected): months list with status pills, deep link into the
 * app, trial line.
 */
final class AbgleichTab {

	/** Flash-Flaeche: das Ergebnis des Trennens, `ok` oder `local` (Paket 4, LGP-0313-005). */
	public const FLASH_TRENNEN = 'abgleich_trennen';

	/** Flash-Flaeche: das Ergebnis von „Jetzt abgleichen“, ein `DailySync::RESULT_*` (Paket 4, LGP-0313-005). */
	public const FLASH_LAUF = 'abgleich_lauf';

	/**
	 * How many pages of 100 orders the provider count reads at most.
	 *
	 * The number is a sales argument, not evidence, and it is counted before
	 * the first pixel of the tab. "Mindestens 500 Zahlungen" sells as well as
	 * "5.132", without fifty order queries in front of the screen.
	 */
	private const TEASER_SEITEN = 5;

	/** Daily cache of the provider count, one entry per month. */
	private const TEASER_SPEICHER = 'saldofest_teaser_psp_';

	/** Flash surface: the app page a refused connect points to (`VerbindenActions::app_ziel()`). */
	public const FLASH_APP_ZIEL = 'abgleich_app_ziel';

	/** Die ausgelieferte Adresse der Saldofest-App - dieselbe, die `saldofest.php` als `SALDOFEST_APP_URL` setzt. */
	public const APP_AUSGELIEFERT = 'https://app.saldofest.de';


	/**
	 * App origin for deep links (wp-config may override for development).
	 *
	 * Mit Rückfall wie `Client::base_url()`: Die Sätze der Leitung bauen ihre Knöpfe auch dort, wo die Hauptdatei nicht
	 * gelaufen ist (Deinstallation, reine Proben). Seit dem 12.10.2026 geprüft wie die Dienstadresse (`AppAdresse`,
	 * LGP-0422-012).
	 */
	public static function app_url(): string {
		return AppAdresse::url();
	}

	/**
	 * Was „Verbindung trennen“ NICHT tut (Paket 6, LGP-0227-011).
	 *
	 * Der Kasten vor dem Klick, die Bestätigung danach und der Hinweis eines nicht bestätigten Trennens sagten, was im
	 * Shop und in der Saldofest-App geschieht - und nie, dass Konto und Abo weiterlaufen. Wer trennt, um aufzuhören,
	 * zahlte weiter, bis er es auf dem Kontoauszug sah. Ein Satz, an allen drei Stellen derselbe, dazu der Weg.
	 */
	public static function abo_satz(): string {
		return __( 'Ihr Saldofest-Konto und ein laufendes Abo laufen weiter und werden weiter abgerechnet – Trennen ist keine Kündigung. Kündigen können Sie in der Saldofest-App unter Einstellungen · Abo.', 'saldofest' );
	}

	/** The way to the subscription in the app - a link that opens next to the WordPress window. */
	public static function abo_link(): string {
		return self::app_link( '/einstellungen#abo', __( 'Abo in der Saldofest-App öffnen', 'saldofest' ) );
	}

	/**
	 * A link to one page of the app, opening next to the WordPress window.
	 *
	 * Every sentence that asks for a step in the app carries this link, so the
	 * merchant does not have to look for the page it names. Returns finished,
	 * escaped HTML.
	 *
	 * @param string $pfad Path in the app, starting with a slash.
	 * @param string $wort Link text.
	 */
	public static function app_link( string $pfad, string $wort ): string {
		return '<a target="_blank" rel="noopener" href="' . esc_url( self::app_url() . $pfad ) . '">' . esc_html( $wort ) . '</a>';
	}

	/**
	 * Render the tab.
	 */
	public static function render(): void {
		// Befund 6-11: this ran a full checksum scan of four months plus a
		// signed request IN FRONT of the screen. It happens after the page
		// has been sent now - same request, same work, no waiting.
		\Saldofest\Sync\DailySync::schedule_catchup_after_output();
		self::render_flash();
		// Bauplan „Richtiger Shop“ (LGP-0422-005): Weicht die Installation von
		// ihrer Heimat ab, steht die Frage vor jedem anderen Zustand - auch vor
		// „Sicherheitsschlüssel geändert“, das in einer Kopie falsch wäre.
		$lage = \Saldofest\Installation::lage();
		if ( \Saldofest\Installation::HEIMISCH !== $lage ) {
			InstallationHinweis::kasten( $lage );
			return;
		}
		if ( Connection::connected() ) {
			self::render_connected();
			return;
		}
		// Befund A7-9: a shop whose token was revoked is not a shop that never
		// signed up, and showing it the sales teaser was the plugin's way of
		// pretending the last months had not happened. It gets its own state.
		if ( Connection::disconnected() ) {
			self::render_disconnected();
			return;
		}
		// Befund A10-02: der dritte Zustand, den niemand benannt hatte. Ein
		// Shop, dessen WordPress-Schluessel rotiert wurden, ist weder
		// "verbunden" noch "getrennt" - und fiel deshalb hierher durch, auf
		// die Verkaufsseite, als waere nie etwas eingerichtet worden.
		if ( Connection::token_unreadable() ) {
			// Die Logzeile schreibt NICHT dieser Pfad: Befund 6-11 verbietet
			// jeden Zustandsschreiber vor dem Bildschirm, und `PackageContract`
			// haelt das fest. Sie entsteht im Nachlauf
			// (`DailySync::schedule_catchup_after_output()`) und in den
			// Cron-Pfaden.
			self::render_key_unreadable();
			return;
		}
		self::wartet_seit_dem_trennen();
		self::render_teaser();
	}

	/**
	 * Nach „Verbindung trennen“ wartet Arbeit für die zuletzt verbundene Site weiter (Paket 2, Schritt 5.8a): Bestellungen
	 * und Löschungen gehen hinaus, wenn derselbe Shop wieder verbunden wird. Über der Verkaufsseite steht das jetzt -
	 * vorher verschwieg sie es, als wäre nie etwas eingerichtet worden.
	 */
	public static function wartet_seit_dem_trennen(): void {
		if ( null === Connection::letzte_site() ) {
			return;
		}
		$pending = \Saldofest\Sync\PushQueue::transfer_progress();
		if ( $pending['outstanding'] <= 0 && $pending['geloescht'] <= 0 ) {
			return;
		}
		echo '<div class="notice notice-info inline">';
		echo '<p>' . esc_html__( 'Aus der früheren Verbindung dieses Shops wartet noch Arbeit. Sie geht hinaus, wenn Sie denselben Shop wieder mit Ihrem Saldofest-Konto verbinden; verbinden Sie einen anderen, beginnt die Übertragung neu.', 'saldofest' ) . '</p>';
		self::wartende_bestellungen( $pending['outstanding'] );
		self::wartende_loeschungen( $pending['geloescht'] );
		echo '</div>';
	}

	/**
	 * State D: enrolled, and the stored token cannot be decrypted (F-P18).
	 *
	 * The way back is the same door as state C, in login mode: the account
	 * exists, only this shop's token has to be issued again.
	 */
	private static function render_key_unreadable(): void {
		echo '<div style="margin-top:24px;padding:24px;background:#fff;border:1px solid #dcdcde;max-width:640px">';
		echo '<h2 style="margin-top:0">' . esc_html__( 'Verbindung unterbrochen', 'saldofest' ) . '</h2>';
		echo '<p>' . esc_html( Connection::key_unreadable_sentence() ) . '</p>';
		$since = Connection::unreadable_since();
		if ( null !== $since ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'Aufgefallen am %s.', 'saldofest' ),
					\Saldofest\Format::zeitpunkt_de( $since )
				)
			) . '</p>';
		}
		$progress = \Saldofest\Sync\PushQueue::transfer_progress();
		if ( $progress['outstanding'] > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: number of orders */
					_n(
						'%s Bestellung wartet lokal auf die Übertragung. Sie wird nach dem Neuverbinden nachgereicht.',
						'%s Bestellungen warten lokal auf die Übertragung. Sie werden nach dem Neuverbinden nachgereicht.',
						$progress['outstanding'],
						'saldofest'
					),
					\Saldofest\Format::count( $progress['outstanding'] )
				)
			) . '</p>';
		}
		// A deletion marked for the service is work waiting locally too.
		self::wartende_loeschungen( $progress['geloescht'] );
		if ( current_user_can( \Saldofest\Plugin::CAPABILITY_ACCOUNT ) ) {
			self::verbinden_formular( array( array( WireConnect::MODUS_ANMELDEN, __( 'Neu verbinden', 'saldofest' ), true ) ) );
			echo '</div>';
			return;
		}
		echo '<p>' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann den Shop neu verbinden.', 'saldofest' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Die Rückmeldung auf „Jetzt abgleichen“ - aus dem, was der Abgleich gefunden hat (LGP-5153-010).
	 *
	 * @param array<string, mixed> $ergebnis `DailySync::OPTION_ERGEBNIS`.
	 */
	public static function abgleich_satz( array $ergebnis ): string {
		$monate       = (int) ( $ergebnis['monate'] ?? 0 );
		$nachgereicht = (int) ( $ergebnis['nachgereicht'] ?? 0 );
		$fehlt        = (int) ( $ergebnis['fehlt'] ?? 0 );
		if ( 0 === $monate ) {
			return __( 'Abgleich ausgeführt: Ihr Shop und die Saldofest-App stimmen überein.', 'saldofest' );
		}
		$satz = sprintf(
			/* translators: %s: number of months */
			_n( 'Abgleich ausgeführt: In %s Monat wichen die Bestellungen ab.', 'Abgleich ausgeführt: In %s Monaten wichen die Bestellungen ab.', $monate, 'saldofest' ),
			\Saldofest\Format::count( $monate )
		);
		if ( $nachgereicht > 0 ) {
			$satz .= ' ' . sprintf(
				/* translators: %s: number of orders */
				_n( '%s Bestellung wird jetzt übertragen.', '%s Bestellungen werden jetzt übertragen.', $nachgereicht, 'saldofest' ),
				\Saldofest\Format::count( $nachgereicht )
			);
		}
		if ( $fehlt > 0 ) {
			$satz .= ' ' . sprintf(
				/* translators: %s: number of orders */
				_n( '%s Bestellung gibt es in Ihrem Shop nicht mehr; die Saldofest-App nimmt sie in keinen Buchungsstapel auf und nennt sie im Monatsabschluss.', '%s Bestellungen gibt es in Ihrem Shop nicht mehr; die Saldofest-App nimmt sie in keinen Buchungsstapel auf und nennt sie im Monatsabschluss.', $fehlt, 'saldofest' ),
				\Saldofest\Format::count( $fehlt )
			);
		}
		return $satz;
	}

	/**
	 * Die Zeile für Bestellungen, die lokal auf die Übertragung warten.
	 *
	 * @param int $anzahl Wie viele Bestellungen warten.
	 */
	private static function wartende_bestellungen( int $anzahl ): void {
		if ( $anzahl <= 0 ) {
			return;
		}
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: number of orders */
				_n(
					'%s Bestellung wartet lokal auf die Übertragung und geht nach dem Neuverbinden hinaus.',
					'%s Bestellungen warten lokal auf die Übertragung und gehen nach dem Neuverbinden hinaus.',
					$anzahl,
					'saldofest'
				),
				\Saldofest\Format::count( $anzahl )
			)
		) . '</p>';
	}

	/**
	 * The line for deletions that wait to be reported to the service.
	 *
	 * @param int $anzahl How many deleted orders wait for the service.
	 */
	private static function wartende_loeschungen( int $anzahl ): void {
		if ( $anzahl <= 0 ) {
			return;
		}
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: number of deleted orders */
				_n(
					'%s gelöschte Bestellung wartet lokal und wird der Saldofest-App nach dem Neuverbinden gemeldet.',
					'%s gelöschte Bestellungen warten lokal und werden der Saldofest-App nach dem Neuverbinden gemeldet.',
					$anzahl,
					'saldofest'
				),
				\Saldofest\Format::count( $anzahl )
			)
		) . '</p>';
	}

	/**
	 * State C: connected once, token revoked (F-P05).
	 *
	 * Reconnecting is an account action. A user without the account
	 * capability reads who can do it instead of a button whose click would
	 * only be refused.
	 */
	private static function render_disconnected(): void {
		$state = Connection::state();
		echo '<div style="margin-top:24px;padding:24px;background:#fff;border:1px solid #dcdcde;max-width:640px">';
		echo '<h2 style="margin-top:0">' . esc_html__( 'Verbindung getrennt', 'saldofest' ) . '</h2>';
		// The F-P05 sentence exists once, in Connection, and is read from there.
		echo '<p>' . esc_html( Connection::disconnected_sentence() ) . '</p>';
		if ( null !== $state['hint'] ) {
			echo '<p>' . esc_html( $state['hint'] ) . '</p>';
		}
		if ( null !== $state['since'] ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'Getrennt seit %s.', 'saldofest' ),
					\Saldofest\Format::zeitpunkt_de( $state['since'] )
				)
			) . '</p>';
		}
		$pending = \Saldofest\Sync\PushQueue::transfer_progress();
		self::wartende_bestellungen( $pending['outstanding'] );
		self::wartende_loeschungen( $pending['geloescht'] );
		if ( current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			self::verbinden_formular( array( array( WireConnect::MODUS_ANMELDEN, __( 'Neu verbinden', 'saldofest' ), true ) ) );
		} else {
			echo '<p>' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann den Shop neu verbinden.', 'saldofest' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * One-shot result notices from the connect, disconnect and sync actions.
	 *
	 * The address only says that a result is waiting; which one stands on the
	 * server (`Flash`), so a crafted or reopened link cannot show an outcome
	 * that never happened. Every notice carries `inline`: it belongs to this
	 * tab, and WordPress must not move it above the tab bar.
	 */
	private static function render_flash(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only flash display after redirect.
		// "Connected" only while the shop is connected: the flag in the address alone proves nothing.
		if ( isset( $_GET['sf_connected'] ) && Connection::connected() ) {
			echo '<div class="notice notice-success inline"><p>';
			// The button leads to the next step - the merchant is signed in to
			// the app since connecting.
			echo esc_html__( 'Shop verbunden. Verbinden Sie jetzt Stripe, PayPal oder Klarna in der Saldofest-App – damit beginnt Ihre kostenlose Testphase. Ihre Zugangsdaten bleiben dort, nie in WordPress.', 'saldofest' );
			echo ' <a class="button" target="_blank" rel="noreferrer" href="' . esc_url( self::app_url() . '/verbindungen' ) . '">' . esc_html__( 'Zahlungsanbieter verbinden', 'saldofest' ) . '</a>';
			echo '</p></div>';
		}
		// The connect was cancelled in the app - nothing happened.
		if ( isset( $_GET['sf_verbinden'] ) ) {
			$satz = Flash::take( 'abgleich' );
			if ( '' !== $satz ) {
				echo '<div class="notice notice-info inline"><p>' . esc_html( $satz ) . '</p></div>';
			}
		}
		// The sentence after an answer to the "is this the right shop" question.
		if ( isset( $_GET['sf_installation'] ) ) {
			$satz = Flash::take( 'abgleich' );
			if ( '' !== $satz ) {
				$gut = 'ok' === sanitize_key( wp_unslash( (string) $_GET['sf_installation'] ) );
				echo '<div class="notice notice-' . esc_attr( $gut ? 'success' : 'error' ) . ' inline"><p>' . esc_html( $satz ) . '</p></div>';
			}
		}
		if ( isset( $_GET['sf_sync_error'] ) ) {
			$message = Flash::take( 'abgleich' );
			if ( '' !== $message ) {
				// A sentence that names "Hilfe & Diagnose" links there; one that
				// asks for a step in the app links to that page of the app.
				echo '<div class="notice notice-error inline"><p>' . wp_kses_post( HelpPage::weg( $message ) );
				$ziel = VerbindenActions::app_ziel_link( Flash::take( self::FLASH_APP_ZIEL ) );
				if ( '' !== $ziel ) {
					echo '</p><p>' . wp_kses_post( $ziel );
				}
				echo '</p></div>';
			}
		}
		$getrennt = isset( $_GET['sf_disconnected'] ) ? Flash::take( self::FLASH_TRENNEN ) : '';
		if ( '' !== $getrennt ) {
			$confirmed = 'local' !== $getrennt;
			echo '<div class="notice notice-' . esc_attr( $confirmed ? 'success' : 'warning' ) . ' inline"><p>';
			if ( $confirmed ) {
				echo esc_html__( 'Die Verbindung wurde getrennt. Lokale Funktionen laufen unverändert.', 'saldofest' );
			} else {
				// The sentence names the button the app really has: "Shop entfernen".
				echo esc_html__( 'Die Verbindung wurde in diesem Shop getrennt. Die Saldofest-App hat das nicht bestätigt – dort gilt der Zugang dieses Shops noch. Entfernen Sie den Shop deshalb auch in der Saldofest-App unter Einstellungen · Shops („Shop entfernen“).', 'saldofest' );
				echo '</p><p><a class="button" target="_blank" rel="noopener" href="' . esc_url( self::app_url() . '/einstellungen#shops' ) . '">' . esc_html__( 'Saldofest-App öffnen', 'saldofest' ) . '</a>';
			}
			// Disconnecting is no cancellation - said in both cases, with the way to the subscription.
			echo '</p><p>' . esc_html( self::abo_satz() ) . ' ' . wp_kses_post( self::abo_link() );
			echo '</p></div>';
		}
		$outcome = isset( $_GET['sf_synced'] ) ? Flash::take( self::FLASH_LAUF ) : '';
		if ( '' !== $outcome ) {
			if ( DailySync::RESULT_OK === $outcome ) {
				echo '<div class="notice notice-success inline"><p>';
				// The sentence says what the run found.
				echo esc_html( self::abgleich_satz( (array) get_option( DailySync::OPTION_ERGEBNIS, array() ) ) );
			} elseif ( DailySync::RESULT_LAEUFT === $outcome ) {
				// A second click starts no second run - and says so.
				echo '<div class="notice notice-info inline"><p>';
				echo esc_html__( 'Der Abgleich läuft bereits. Laden Sie die Seite in einer Minute neu, dann steht sein Ergebnis unten.', 'saldofest' );
			} elseif ( DailySync::RESULT_NOT_CONNECTED === $outcome ) {
				echo '<div class="notice notice-warning inline"><p>';
				echo esc_html__( 'Es wurde nichts abgeglichen: Dieser Shop ist gerade nicht mit der Saldofest-App verbunden.', 'saldofest' );
			} elseif ( DailySync::RESULT_KEY_UNREADABLE === $outcome ) {
				// Neither "not connected" nor "no answer": the service was never asked.
				echo '<div class="notice notice-error inline"><p>';
				echo esc_html( Connection::key_unreadable_sentence() );
			} else {
				// When the line holds, the reason stands on the card below and is
				// not repeated here.
				$haupt = Leitungsbild::haupt();
				echo '<div class="notice notice-warning inline"><p>';
				echo wp_kses_post(
					HelpPage::weg(
						self::dienst_weist_ab( $haupt )
							? __( 'Es wurde nichts abgeglichen – der Grund steht im Kasten darunter.', 'saldofest' )
							: __( 'Der Abgleich konnte nicht laufen: Die Saldofest-App hat nicht geantwortet. Er wird von selbst wiederholt; Einzelheiten stehen unter Hilfe & Diagnose.', 'saldofest' )
					)
				);
			}
			echo '</p></div>';
		}
		// phpcs:enable
	}

	/**
	 * State A: the value teaser (verbatim structure, providers filtered to
	 * those actually present in the previous month).
	 */
	private static function render_teaser(): void {
		$zaehlung  = self::previous_month_psp();
		$counts    = $zaehlung['counts'];
		$providers = array_keys( $counts );
		$total     = array_sum( $counts );
		$named     = array_map(
			static fn( string $provider ): string => PaymentGateways::label( $provider ),
			$providers
		);

		echo '<div class="card" style="max-width:720px;margin-top:16px;padding:8px 24px 24px">';
		echo '<h2>' . esc_html__( 'Zahlungsabgleich und Eingangsrechnungen', 'saldofest' ) . '</h2>';
		if ( $total > 0 ) {
			// Befund 6-19: a hard-coded " und " is German, not translatable.
			$list = count( $named ) > 1
				? \Saldofest\Format::enumerate( $named )
				: (string) $named[0];
			echo '<p>' . esc_html( self::teaser_einleitung( self::previous_month_label(), $list, $total, $zaehlung['capped'] ) ) . '</p>';
		} else {
			echo '<p>' . esc_html( self::teaser_ohne_anbieter( self::previous_month_label() ) ) . '</p>';
		}
		// Befund B-26 (Gang 3): Hier stand ein Satzende mit zwei „und"
		// hintereinander - drei Leistungen, aneinandergehaengt. Das ist der
		// Absatz, der aus einem Nutzer einen Kunden macht; der Haendler am
		// Kuechentisch liest ihn einmal und verliert beim zweiten „und" den
		// Faden. Drei Zeilen sagen dasselbe und lassen sich ueberfliegen.
		echo '<p>' . esc_html__( 'Saldofest übernimmt das:', 'saldofest' ) . '</p>';
		echo '<ul style="list-style:disc;margin:0 0 12px 20px">';
		foreach ( self::teaser_leistungen() as $leistung ) {
			echo '<li>' . esc_html( $leistung ) . '</li>';
		}
		echo '</ul>';

		/*
		 * Befund 12-8: Hier stand „19 €/Monat" - ohne „netto", ohne den
		 * zweiten Tarif, und ausserhalb jeder Pruefung. Die Website und die
		 * App halten ihre beiden Zahlen seit Befund G-9 gegen
		 * `saas/lib/prices.ts`; dieser Satz stand daneben und haette bei der
		 * naechsten Preisaenderung als einziger stehen bleiben koennen -
		 * eine falsche Preisangabe nach PAngV, ausgeliefert an jede
		 * Installation.
		 *
		 * Paket 8 (27.10.2026, LGP-0256-009, LGP-5053-017, LGP-6007-008):
		 * Auch vollstaendig blieben die beiden Zahlen ein Fehler - jede
		 * installierte Fassung behielt ihren Preis, auch nach einer
		 * Preisaenderung, und nur ein Plugin-Update haette ihn geheilt. Die
		 * Zeile nennt deshalb keinen Betrag, sondern die Preisseite; das
		 * readme, das sich im Verzeichnis ohne neue Fassung nachziehen laesst,
		 * nennt die Preise (`website/tests/prices-drift.test.ts`).
		 */
		// Befund B-27 (Gang 3): Diese Zeile stand im blassesten Grau des
		// Bildschirms - als einzige des Kastens, waehrend der Werbetext
		// darueber in normalem Schwarz steht. Auf einer Verkaufsseite ist der
		// Preis die zweitwichtigste Angabe nach dem Nutzen und die einzige,
		// die der Haendler garantiert sucht; ein Kleingedrucktes beim Preis
		// erzeugt genau das Misstrauen, das ein Produkt mit dem Versprechen
		// „Das ist kostenlos?" sich nicht leisten kann.
		echo '<p>' . esc_html( self::preiszeile() ) . ' <a href="https://saldofest.de/preise/" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Preise ansehen', 'saldofest' ) . '</a></p>';

		if ( ! Settings::wizard_done() ) {
			echo '<p>' . esc_html__( 'Schließen Sie zuerst die Einrichtung ab — die Kontenzuordnung aus dem Assistenten ist die Grundlage des Abgleichs.', 'saldofest' ) . '</p>';
			echo '<a class="button button-primary" href="' . esc_url( AdminPage::url( 'export' ) ) . '">' . esc_html__( 'Einrichtung fortsetzen', 'saldofest' ) . '</a>';
			echo '</div>';
			return;
		}

		// Connecting accepts the terms of use in the operator's name and ties
		// the shop to a Saldofest account - an account action. It books no
		// subscription; that happens only in the app. Someone who may not do
		// it is told so here instead of meeting a refusal behind a button that
		// looked available.
		if ( ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			echo '<p style="color:#646970">' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann den Abgleich freischalten – dabei werden die Nutzungsbedingungen angenommen. Kosten entstehen erst mit einem Abo, das Sie in der Saldofest-App ausdrücklich buchen.', 'saldofest' ) . '</p>';
			echo '</div>';
			return;
		}

		self::verbinden_formular(
			array(
				// Paket 8 (LGP-0417-025): Ohne Anbieterzahlungen im Vormonat gibt es nichts abzugleichen, was der Knopf testen könnte.
				array( WireConnect::MODUS_REGISTRIEREN, 0 === $total ? __( 'Saldofest-Konto erstellen', 'saldofest' ) : __( 'Saldofest-Konto erstellen und Abgleich testen', 'saldofest' ), true ),
				array( WireConnect::MODUS_ANMELDEN, __( 'Mit bestehendem Saldofest-Konto anmelden', 'saldofest' ), false ),
			)
		);
		echo '</div>';
	}

	/**
	 * Die Knöpfe des Verbindens (Bauplan „Richtiger Shop“, E5; DECISIONS [761]).
	 *
	 * Bis zum 11.10.2026 öffneten sie einen Dialog mit E-Mail-Adresse und
	 * Kontopasswort - das Passwort reiste durch das WordPress des Shops
	 * (LGP-0312-007), und sogar Konten entstanden hier. Jetzt ist es ein
	 * gewöhnliches Formular: Der Klick legt die Anfrage beim Dienst an und
	 * führt in die Saldofest-App; Anmeldung oder Registrierung geschehen dort.
	 * Es braucht kein JavaScript mehr, und es gibt nichts mehr, was eine
	 * Ablehnung zurückgeben müsste.
	 *
	 * @param array<int, array{0: string, 1: string, 2: bool}> $knoepfe Je Knopf: Modus, Beschriftung, Hauptknopf.
	 */
	public static function verbinden_formular( array $knoepfe ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_verbinden' );
		echo '<input type="hidden" name="action" value="saldofest_verbinden" />';
		echo '<p class="description">' . esc_html__( 'Sie melden sich dafür in der Saldofest-App an oder erstellen dort ein Saldofest-Konto – Ihr Passwort geben Sie nie hier im Shop ein. Danach geht es von selbst hierher zurück.', 'saldofest' ) . '</p>';
		echo '<p>';
		foreach ( $knoepfe as $knopf ) {
			echo '<button type="submit" name="sf_modus" value="' . esc_attr( $knopf[0] ) . '" class="' . esc_attr( $knopf[2] ? 'button button-primary' : 'button' ) . '">' . esc_html( $knopf[1] ) . '</button> ';
		}
		echo '</p>';
		// Befund 6-22: Ein zweiter Klick legte eine zweite Anfrage an und
		// überschrieb den Merker der ersten.
		FormRender::submit_guard( __( 'Saldofest-App wird geöffnet …', 'saldofest' ) );
		echo '</form>';
	}

	/**
	 * State B: months list with status pills, app deep link, trial line.
	 */
	private static function render_connected(): void {
		// Signed calls in front of the screen use the render budget and a
		// one-minute cache.
		$status = Client::get_for_render( '/v1/plugin/status' );
		// The service sends the newest batch of every month with the status
		// answer; only an older service, which lacks the field, needs the
		// second request.
		$stapel_aus_status = self::batches_aus_status( $status );
		$exports           = null === $stapel_aus_status ? Client::get_for_render( '/v1/exports' ) : null;
		// The tab judges its own requests and shows at once what they say; the
		// state is stored only after the output (`Leitung::nach_ausgabe()`).
		$konto     = is_array( $status['body'] ) && is_string( $status['body']['account_status'] ?? null ) ? $status['body']['account_status'] : null;
		$antworten = array( array( $status, 'status', Leitung::TUER_STATUS, $konto ) );
		if ( null !== $exports ) {
			$antworten[] = array( $exports, 'stapel', Leitung::TUER_LESEN, null );
		}
		Leitung::nach_ausgabe( $antworten );
		$haupt = Leitungsbild::haupt( null, Leitung::vorschau( $antworten ) );
		echo '<div class="card" style="max-width:720px;margin-top:16px;padding:8px 24px 24px">';
		echo '<h2>' . esc_html__( 'Abgleich', 'saldofest' ) . '</h2>';

		// One main state with sentence and button; the accompanying lines below.
		Leitungshinweis::karte( $haupt );

		// Invoice images are what the Kanzlei sees as the receipt behind a
		// booking; one that could not be sent is named here.
		$blocked_images = \Saldofest\Sync\ImagePush::blocked();
		if ( array() !== $blocked_images ) {
			echo '<p class="notice notice-error inline" style="padding:8px 12px">' . esc_html(
				sprintf(
					/* translators: %s: number of invoice images */
					_n(
						'%s Rechnungsbild konnte nicht übertragen werden und fehlt im Belegbilder-Paket. Der Hinweis oben auf dieser Seite nennt den Grund.',
						'%s Rechnungsbilder konnten nicht übertragen werden und fehlen im Belegbilder-Paket. Der Hinweis oben auf dieser Seite nennt den Grund.',
						count( $blocked_images ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $blocked_images ) )
				)
			) . '</p>';
		}
		// The backfill of invoice images says how far it has come.
		$bilder = \Saldofest\Sync\ImagePush::fortschritt();
		if ( null !== $bilder && $bilder['gesendet'] < $bilder['gesamt'] ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: invoice images transmitted, 2: invoice images in total */
					__( 'Rechnungsbilder: %1$s von %2$s an die Saldofest-App übertragen.', 'saldofest' ),
					\Saldofest\Format::count( $bilder['gesendet'] ),
					\Saldofest\Format::count( $bilder['gesamt'] )
				)
			) . '</p>';
		}

		// The first sync of a grown shop takes a while. What is still on its
		// way is a progress line, not a warning - and under a state that holds
		// the line, it names only the number.
		$fortschritt = \Saldofest\Sync\PushQueue::transfer_progress();
		$zeile       = self::fortschritt_zeile( $fortschritt, self::dienst_weist_ab( $haupt ), \Saldofest\Sync\PushQueue::restdauer_minuten( $fortschritt['outstanding'], time() ) );
		if ( null !== $zeile ) {
			echo '<p style="color:#646970">' . esc_html( $zeile ) . '</p>';
		}

		// A single timeout does not take the whole overview with it: what the
		// answer cannot say is missing, and the card above names the reason.
		$erreichbar = 200 === $status['code'] && is_array( $status['body'] );
		$body       = $erreichbar ? (array) $status['body'] : array();

		// Without a payment provider the orders flow already, but Saldofest
		// cannot close a month.
		if ( 'none' === $konto ) {
			echo '<p style="color:#646970">' . esc_html( Leitungsbild::kein_anbieter_satz() ) . ' ';
			echo '<a target="_blank" rel="noopener" href="' . esc_url( self::app_url() . '/verbindungen' ) . '">' . esc_html__( 'Zahlungsanbieter verbinden', 'saldofest' ) . '</a></p>';
		}
		// An unconfirmed address locks the account after a while; the tab says
		// so while the merchant can still act.
		if ( false === ( $body['email_bestaetigt'] ?? null ) ) {
			echo '<div class="notice notice-warning inline" style="margin:8px 0 16px"><p>' . esc_html( Leitungsbild::adresse_unbestaetigt_satz() ) . '</p></div>';
		}

		// The remaining trial days come from the service, counted in Berlin
		// calendar days. Only against an older service, which does not send
		// them, does the tab compute them itself.
		$trial_ends = isset( $body['trial_ends_at'] ) && is_string( $body['trial_ends_at'] ) ? strtotime( $body['trial_ends_at'] ) : false;
		if ( 'trialing' === ( $body['account_status'] ?? '' ) && is_int( $body['testphase_resttage'] ?? null ) ) {
			echo '<p style="color:#646970">' . esc_html( self::testphase_zeile( (int) $body['testphase_resttage'], is_string( $body['testphase_bis'] ?? null ) ? $body['testphase_bis'] : null ) ) . '</p>';
		} elseif ( false !== $trial_ends && 'trialing' === ( $body['account_status'] ?? '' ) ) {
			$days = max( 0, (int) ceil( ( $trial_ends - time() ) / DAY_IN_SECONDS ) );
			echo '<p style="color:#646970">' . esc_html( self::testphase_satz( $days ) ) . '</p>';
		}

		// A failed subscription payment is named while the merchant can still
		// act, with the day the dunning ends and the way into the app.
		if ( 'past_due' === $konto ) {
			echo '<div class="notice notice-warning inline" style="margin:8px 0 16px"><p>' . esc_html( self::zahlung_offen_satz( is_string( $body['zahlung_offen_bis'] ?? null ) ? $body['zahlung_offen_bis'] : null ) ) . ' ';
			echo '<a target="_blank" rel="noopener" href="' . esc_url( self::app_url() . '/einstellungen#abo' ) . '">' . esc_html__( 'Zahlungsmethode erneuern', 'saldofest' ) . '</a></p></div>';
		}
		$tarif_zeile = ( 'active' === $konto || 'past_due' === $konto ) && is_string( $body['tarif'] ?? null ) ? self::tarif_satz( $body['tarif'] ) : null;
		if ( null !== $tarif_zeile ) {
			echo '<p style="color:#646970">' . esc_html( $tarif_zeile ) . '</p>';
		}

		// Every month gets its download of the extended batch. If the list
		// cannot be read, the table still stands, only without the links.
		$batches = null !== $stapel_aus_status ? $stapel_aus_status : self::batches_by_period( (array) $exports );
		$months  = is_array( $body['months_overview'] ?? null ) ? $body['months_overview'] : array();
		if ( array() === $months && $erreichbar ) {
			// Said only when the app answered: when it stayed silent, nobody
			// knows whether a month has been reconciled.
			echo '<p>' . esc_html__( 'Noch kein Monat abgeglichen. Neue und geänderte Bestellungen werden automatisch übertragen.', 'saldofest' ) . '</p>';
		} elseif ( array() !== $months ) {
			// The fee sum stands next to the orders of the same month - where
			// the merchant compares it with what his providers kept. On a
			// narrow screen every row becomes a block with its labels
			// (`sf-stapel`, `data-label`).
			$k_monat   = __( 'Monat', 'saldofest' );
			$k_best    = __( 'Bestellungen', 'saldofest' );
			$k_gebuehr = __( 'Gebühren', 'saldofest' );
			$k_status  = __( 'Status', 'saldofest' );
			$k_stapel  = __( 'Buchungsstapel', 'saldofest' );
			echo '<table class="widefat striped sf-stapel" style="max-width:720px"><thead><tr>';
			echo '<th scope="col">' . esc_html( $k_monat ) . '</th>';
			echo '<th scope="col" class="sf-zahl">' . esc_html( $k_best ) . '</th>';
			echo '<th scope="col" class="sf-zahl">' . esc_html( $k_gebuehr ) . '</th>';
			echo '<th scope="col">' . esc_html( $k_status ) . '</th>';
			echo '<th scope="col">' . esc_html( $k_stapel ) . '</th>';
			echo '<th scope="col"><span class="screen-reader-text">' . esc_html__( 'Aktion', 'saldofest' ) . '</span></th>';
			echo '</tr></thead><tbody>';
			foreach ( array_reverse( $months ) as $month ) {
				$period = (string) ( $month['period'] ?? '' );
				$monat  = self::period_label( $period );
				echo '<tr>';
				echo '<td data-label="' . esc_attr( $k_monat ) . '">' . esc_html( $monat ) . '</td>';
				echo '<td class="sf-zahl" data-label="' . esc_attr( $k_best ) . '">' . esc_html( \Saldofest\Format::count( (int) ( $month['order_count'] ?? 0 ) ) ) . '</td>';
				// `fees_cents` comes from the same computation the file writes
				// its fee line from. A missing field (an older service) or
				// `null` (no provider, no fee) shows a dash, not an invented
				// zero: "zero euros" is a statement, "unknown" is another.
				echo '<td class="sf-zahl" data-label="' . esc_attr( $k_gebuehr ) . '">' . (
					isset( $month['fees_cents'] ) && is_numeric( $month['fees_cents'] )
						? esc_html( Money::format_eur( (int) $month['fees_cents'] ) )
						: '<span style="color:#646970">—</span>'
				) . '</td>';
				echo '<td data-label="' . esc_attr( $k_status ) . '">' . wp_kses_post( self::status_pill( (string) ( $month['close_status'] ?? 'none' ), is_string( $month['zustand'] ?? null ) ? $month['zustand'] : null ) );
				// A month that changed after its close: the file is with the
				// Kanzlei, and the orders behind it have moved.
				if ( true === ( $month['changed_since_close'] ?? false ) ) {
					echo '<br />' . wp_kses_post( Zustand::pille( 'warn', __( 'Seit dem Abschluss geändert', 'saldofest' ) ) );
				}
				echo '</td>';
				echo '<td data-label="' . esc_attr( $k_stapel ) . '">';
				self::render_batch_cell( $period, null === $batches ? false : ( $batches[ $period ] ?? null ) );
				echo '</td>';
				// The visible word stays short; the accessible name carries the
				// month, so a list of links reads as twelve different links.
				echo '<td><a target="_blank" rel="noreferrer" href="' . esc_url( self::monat_in_der_app( $period ) ) . '">' . esc_html__( 'In der Saldofest-App ansehen', 'saldofest' )
					. '<span class="screen-reader-text">: ' . esc_html( $monat ) . '</span></a></td>';
				echo '</tr>';
			}
			echo '</tbody></table>';
		}
		echo '<p style="margin-top:16px">';
		// The app is where the work happens; the plugin is the window to it.
		// So the app button is the primary one.
		echo '<a class="button button-primary" target="_blank" rel="noreferrer" href="' . esc_url( self::app_url() ) . '">' . esc_html__( 'In der Saldofest-App öffnen', 'saldofest' ) . '</a> ';
		// The daily reconciliation runs on WP-Cron, with a catch-up when the
		// tab is opened after 26 quiet hours. This is the deliberate lever
		// for anyone who does not want to wait for either - offered only when
		// a run can happen (the line is free or merely disturbed). In a state
		// a person has to end, the button would only fetch the same refusal.
		if ( null === $haupt || \Saldofest\Sync\Leitung::N3_STOERUNG === $haupt['zustand'] ) {
			echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_sync_now' ), 'saldofest_sync_now' ) ) . '">' . esc_html__( 'Jetzt abgleichen', 'saldofest' ) . '</a>';
		}
		echo '</p>';
		echo '</div>';
	}

	/**
	 * Der Monat in der App (Paket 2, Schritt 6.11; LGP-6001-005, LGP-6009-011).
	 *
	 * Bis zum 14.10.2026 `/?periode=JJJJ-MM` - eine Adresse, die keine Seite des Dienstes las: Der Link landete auf dem
	 * Dashboard. Jetzt die Monatsliste mit Monat und Shop; sie fuehrt auf die Seite des Abschlusses, wenn es einen gibt.
	 *
	 * @param string $period YYYY-MM.
	 */
	public static function monat_in_der_app( string $period ): string {
		$args = array( 'periode' => $period );
		$site = \Saldofest\Sync\Connection::site_id();
		if ( null !== $site && '' !== $site ) {
			$args['shop'] = $site;
		}
		return self::app_url() . '/monatsabschluesse?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Der neueste Stapel je Monat aus der Statusantwort (Paket 2, Schritt 6.11; LGP-0227-020) - oder null, wenn die
	 * Antwort ihn nicht traegt (ein aelterer Dienst, oder sie kam nicht): Dann fragt der Reiter `/v1/exports` wie bisher.
	 * Gilt nur, wenn JEDER Monat das Feld hat - eine halbe Antwort ist keine.
	 *
	 * @param array<string, mixed> $status The answer of `GET /v1/plugin/status`.
	 * @return array<string, array<string, mixed>|null>|null
	 */
	private static function batches_aus_status( array $status ): ?array {
		$months = is_array( $status['body']['months_overview'] ?? null ) ? $status['body']['months_overview'] : null;
		if ( 200 !== ( $status['code'] ?? 0 ) || null === $months || array() === $months ) {
			return null;
		}
		$batches = array();
		foreach ( $months as $month ) {
			if ( ! is_array( $month ) || ! array_key_exists( 'stapel', $month ) ) {
				return null;
			}
			$batches[ (string) ( $month['period'] ?? '' ) ] = is_array( $month['stapel'] ) ? $month['stapel'] : null;
		}
		return $batches;
	}

	/**
	 * The newest export batch per period - or null when the list could not
	 * be fetched: then nobody knows, and the cell says "—" instead of "noch
	 * keiner" (LGP-1007-006).
	 *
	 * Route 10 sorts by period and run number, both descending - so the
	 * first entry seen for a period is its newest run.
	 *
	 * @param array<string, mixed> $result The answer of `GET /v1/exports`.
	 * @return array<string, array<string, mixed>>|null
	 */
	private static function batches_by_period( array $result ): ?array {
		if ( 200 !== $result['code'] || ! is_array( $result['body']['exports'] ?? null ) ) {
			return null;
		}
		$newest = array();
		foreach ( $result['body']['exports'] as $batch ) {
			$period = (string) ( $batch['period'] ?? '' );
			if ( '' !== $period && ! isset( $newest[ $period ] ) ) {
				$newest[ $period ] = $batch;
			}
		}
		return $newest;
	}

	/**
	 * The download cell of one month.
	 *
	 * @param string                          $period YYYY-MM.
	 * @param array<string, mixed>|null|false $batch  Newest batch of that period; false when the list was not readable.
	 */
	private static function render_batch_cell( string $period, $batch ): void {
		if ( false === $batch ) {
			echo '<span style="color:#646970" title="' . esc_attr__( 'Die Liste der Buchungsstapel war gerade nicht abrufbar.', 'saldofest' ) . '">—</span>';
			return;
		}
		if ( null === $batch ) {
			echo '<span style="color:#646970">' . esc_html__( 'noch keiner', 'saldofest' ) . '</span>';
			return;
		}
		$url = wp_nonce_url(
			admin_url( 'admin-post.php?action=saldofest_download_batch&period=' . rawurlencode( $period ) ),
			'saldofest_download_batch'
		);
		// The run details stand on their own line under the link, so the link
		// is not told apart from grey text by its colour alone (WCAG 1.4.1).
		// Its accessible name carries the month, so twelve rows read as twelve
		// different links.
		echo '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Herunterladen', 'saldofest' )
			. '<span class="screen-reader-text">: ' . esc_html(
				sprintf(
					/* translators: %s: month like "August 2026" */
					__( 'Buchungsstapel %s', 'saldofest' ),
					self::period_label( $period )
				)
			) . '</span></a>';
		$zeilen = (int) ( $batch['line_count'] ?? 0 );
		echo '<span style="display:block;color:#646970">' . esc_html(
			sprintf(
				/* translators: 1: run number, 2: number of booking lines */
				_n( '(Lauf %1$d, %2$s Zeile)', '(Lauf %1$d, %2$s Zeilen)', $zeilen, 'saldofest' ),
				max( 1, (int) ( $batch['run_number'] ?? 1 ) ),
				\Saldofest\Format::count( $zeilen )
			)
		) . '</span>';
	}

	/**
	 * The state pill of one month, with the word the app uses.
	 *
	 * The service sends the state as the app names it: a held month (a red
	 * checklist the merchant can fix) is not an aborted one (a technical
	 * failure), and a waiting one is not a running one. Without the field (an
	 * older service) the close status decides. Word and colour come from the
	 * one state table both products share (`Zustand`), so the same word wears
	 * the same colour in the plugin and in the app.
	 *
	 * The completed state reads "Abgeschlossen", not "Abgeglichen": the tab is
	 * called Abgleich, and the word describes the close of the month.
	 *
	 * @param string      $close_status Server close status.
	 * @param string|null $zustand      Derived state of the service (`zustand`), when sent.
	 */
	private static function status_pill( string $close_status, ?string $zustand = null ): string {
		switch ( $zustand ) {
			case 'abgeschlossen':
				return Zustand::pille( 'ok', __( 'Abgeschlossen', 'saldofest' ) );
			case 'differenz':
				return Zustand::pille( 'warn', __( 'Differenz', 'saldofest' ) );
			case 'angehalten':
				return Zustand::pille( 'warn', __( 'Angehalten', 'saldofest' ) );
			case 'abgebrochen':
				return Zustand::pille( 'err', __( 'Abgebrochen', 'saldofest' ) );
			case 'wartet':
				return Zustand::pille( 'neutral', __( 'Wartet', 'saldofest' ) );
			case 'laeuft':
				return Zustand::pille( 'accent', __( 'Läuft', 'saldofest' ) );
			case 'ausstehend':
				return Zustand::pille( 'neutral', __( 'Ausstehend', 'saldofest' ) );
		}
		switch ( $close_status ) {
			case 'completed':
				return Zustand::pille( 'ok', __( 'Abgeschlossen', 'saldofest' ) );
			case 'needs_decision':
				return Zustand::pille( 'warn', __( 'Differenz', 'saldofest' ) );
			case 'failed':
				return Zustand::pille( 'err', __( 'Fehler', 'saldofest' ) );
			case 'running':
			case 'pending':
				return Zustand::pille( 'accent', __( 'Läuft', 'saldofest' ) );
			default:
				return Zustand::pille( 'neutral', __( 'Ausstehend', 'saldofest' ) );
		}
	}

	/**
	 * The opening sentence of the sales card.
	 *
	 * A function of its own because it knows three cases that must read
	 * differently: a counted number, a lower bound ("mindestens", when the
	 * count stopped at its limit and more orders exist) and the singular.
	 *
	 * @param string $monat      Previous month, written out.
	 * @param string $anbieter   List of providers.
	 * @param int    $zahlungen  Payments counted.
	 * @param bool   $gedeckelt  The count stopped at its limit while more orders exist.
	 */
	public static function teaser_einleitung( string $monat, string $anbieter, int $zahlungen, bool $gedeckelt ): string {
		if ( $gedeckelt ) {
			return sprintf(
				/* translators: 1: previous month label, 2: provider list, 3: number of payments counted before the limit, a lower bound */
				_n(
					'Im %1$s ist über %2$s mindestens %3$s Zahlung eingegangen. Die dabei einbehaltenen Gebühren erscheinen nicht in Ihrem Export — Ihre Kanzlei bucht sie bisher aus den Abrechnungen der Anbieter; Saldofest liefert sie als Buchungszeilen im Buchungsstapel.',
					'Im %1$s sind über %2$s mindestens %3$s Zahlungen eingegangen. Die dabei einbehaltenen Gebühren erscheinen nicht in Ihrem Export — Ihre Kanzlei bucht sie bisher aus den Abrechnungen der Anbieter; Saldofest liefert sie als Buchungszeilen im Buchungsstapel.',
					$zahlungen,
					'saldofest'
				),
				$monat,
				$anbieter,
				\Saldofest\Format::count( $zahlungen )
			);
		}
		return sprintf(
			/* translators: 1: previous month label, 2: provider list, 3: payment count */
			_n(
				'Im %1$s ist über %2$s %3$s Zahlung eingegangen. Die dabei einbehaltene Gebühr erscheint nicht in Ihrem Export — Ihre Kanzlei bucht sie bisher aus den Abrechnungen der Anbieter; Saldofest liefert sie als fertige Buchung.',
				'Im %1$s sind über %2$s %3$s Zahlungen eingegangen. Die dabei einbehaltenen Gebühren erscheinen nicht in Ihrem Export — Ihre Kanzlei bucht sie bisher aus den Abrechnungen der Anbieter; Saldofest liefert sie als Buchungszeilen im Buchungsstapel.',
				$zahlungen,
				'saldofest'
			),
			$monat,
			$anbieter,
			\Saldofest\Format::count( $zahlungen )
		);
	}

	/**
	 * Der Einleitungssatz, wenn im Vormonat keine Zahlung über PayPal, Stripe oder Klarna einging (Paket 8,
	 * LGP-0417-025).
	 *
	 * Hier stand derselbe Satz wie bei einem Shop mit Anbieterzahlungen: „Die dabei einbehaltenen Gebühren erscheinen
	 * nicht in Ihrem Export“ - für einen Shop, der über Vorkasse oder Mollie kassiert, Gebühren, die es bei ihm nicht
	 * gab. Gezählt werden nur die drei Anbieter (`count_previous_month_psp()` lässt alles andere aus); also sagt der Satz
	 * genau das.
	 *
	 * @param string $monat Ausgeschriebener Vormonat.
	 */
	public static function teaser_ohne_anbieter( string $monat ): string {
		return sprintf(
			/* translators: %s: previous month label like "Juli 2026" */
			__( 'Saldofest gleicht Auszahlungen von PayPal, Stripe und Klarna automatisch ab und liefert die Gebühren, die diese Anbieter einbehalten, als Buchungszeilen im Buchungsstapel. Im %s sind in Ihrem Shop keine Zahlungen über diese drei Anbieter eingegangen; für andere Zahlarten bucht Ihre Kanzlei die Gebühren wie bisher vom Kontoauszug.', 'saldofest' ),
			$monat
		);
	}

	/**
	 * Die Zeile zu Preis und Testphase - ohne Betrag (Paket 8, LGP-0256-009, LGP-0227-010).
	 *
	 * Ein Betrag im ausgelieferten Plugin bleibt in jeder installierten Fassung stehen, auch nach einer Preisänderung.
	 * Die Zeile verweist deshalb auf die Preisseite und sagt, was readme und AGB zur Testphase sagen: ohne
	 * Zahlungsdaten, Beginn per Knopf in der Saldofest-App oder mit der ersten Verbindung (Paket 6, LGP-0202-006), Ende
	 * von selbst.
	 *
	 * Durchsicht D3 (LGP-7080-554): auch ohne ihre Länge - „14 Tage“ ist eine Zahl des Dienstes (`saas/lib/testphase.ts`)
	 * und alterte hier wie ein Preis. Die Preisseite nennt sie; der Reiter nennt die Resttage, sobald sie läuft.
	 */
	public static function preiszeile(): string {
		return __( 'Tarife und Preise stehen auf saldofest.de/preise – monatlich kündbar. Testen können Sie kostenlos und ohne Zahlungsdaten: Die Testphase beginnt mit dem Knopf in der Saldofest-App oder mit Ihrer ersten Verbindung zu PayPal, Stripe oder Klarna und endet von selbst; ein Abo schließen Sie ausdrücklich in der Saldofest-App ab.', 'saldofest' );
	}

	/**
	 * Was der bezahlte Dienst uebernimmt - drei Zeilen, kein Satzende
	 * (Befund B-26, Gang 3).
	 *
	 * @return array<int, string>
	 */
	public static function teaser_leistungen(): array {
		return array(
			// Paket 8 (Übergabe R5, LGP-0299-011): nicht „jede Auszahlung“ - zugeordnet wird, was sich zuordnen lässt.
			__( 'ordnet die Auszahlungen von PayPal, Stripe und Klarna Ihren Bestellungen zu – was sich nicht zuordnen lässt, zeigt die Saldofest-App,', 'saldofest' ),
			__( 'liefert die einbehaltenen Gebühren als Buchungszeilen im Buchungsstapel,', 'saldofest' ),
			// Durchsicht D5 (Rest von LGP-0297-010, LGP-0296-012): was ankommt und wie lange - wie Hilfe, Startseite und /e-rechnung/.
			__( 'nimmt Ihre Eingangsrechnungen als PDF- oder XML-Anhang unter einer eigenen Adresse entgegen und bewahrt das Original unverändert auf, solange Ihr Abo läuft.', 'saldofest' ),
		);
	}

	/**
	 * The trial line, computed by the tab itself (only against an older
	 * service). Singular and plural are told apart, and zero days is not a
	 * number but "abgelaufen".
	 *
	 * @param int $tage Remaining days.
	 */
	public static function testphase_satz( int $tage ): string {
		if ( $tage < 1 ) {
			return __( 'Die Testphase ist abgelaufen.', 'saldofest' );
		}
		return sprintf(
			/* translators: %s: remaining trial days */
			_n( 'Testphase: noch %s Tag', 'Testphase: noch %s Tage', $tage, 'saldofest' ),
			\Saldofest\Format::count( $tage )
		);
	}

	/**
	 * The trial line from the number the service sends.
	 *
	 * The service counts Berlin calendar days up to the last day of the
	 * trial; on that last day the number is 0, which reads "endet heute", not
	 * "abgelaufen". Dashboard and tab say the same number.
	 *
	 * @param int         $tage Verbleibende Tage nach heute.
	 * @param string|null $bis  Der letzte Tag der Testphase (JJJJ-MM-TT) oder null.
	 */
	public static function testphase_zeile( int $tage, ?string $bis ): string {
		$datum = null !== $bis && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $bis ) ? \Saldofest\Format::date_de( $bis ) : null;
		if ( $tage < 0 ) {
			return __( 'Die Testphase ist abgelaufen.', 'saldofest' );
		}
		if ( 0 === $tage ) {
			return null === $datum
				? __( 'Testphase: endet heute.', 'saldofest' )
				/* translators: %s: last day of the trial, like "05.11.2026" */
				: sprintf( __( 'Testphase: endet heute (%s).', 'saldofest' ), $datum );
		}
		if ( null === $datum ) {
			return self::testphase_satz( $tage );
		}
		return sprintf(
			/* translators: 1: remaining trial days, 2: last day of the trial, like "05.11.2026" */
			_n( 'Testphase: noch %1$s Tag (bis %2$s).', 'Testphase: noch %1$s Tage (bis %2$s).', $tage, 'saldofest' ),
			\Saldofest\Format::count( $tage ),
			$datum
		);
	}

	/**
	 * Die Zeile zu einer fehlgeschlagenen Abo-Zahlung (Paket 6, LGP-0227-019).
	 *
	 * @param string|null $bis Der Tag, an dem Paddles Mahnstrecke ausläuft (JJJJ-MM-TT), oder null.
	 */
	public static function zahlung_offen_satz( ?string $bis ): string {
		$datum = null !== $bis && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $bis ) ? \Saldofest\Format::date_de( $bis ) : null;
		if ( null === $datum ) {
			return __( 'Die letzte Zahlung für Ihr Saldofest-Abo ist fehlgeschlagen. Paddle versucht es automatisch erneut; Abgleich und Abschlüsse laufen bis dahin weiter. Damit das Abo nicht endet, erneuern Sie Ihre Zahlungsmethode in der Saldofest-App.', 'saldofest' );
		}
		return sprintf(
			/* translators: %s: day the dunning period ends, like "19.11.2026" */
			__( 'Die letzte Zahlung für Ihr Saldofest-Abo ist fehlgeschlagen. Paddle versucht es automatisch erneut; Abgleich und Abschlüsse laufen bis dahin weiter. Kommt bis zum %s keine Zahlung zustande, endet das Abo – erneuern Sie Ihre Zahlungsmethode in der Saldofest-App.', 'saldofest' ),
			$datum
		);
	}

	/**
	 * Der gebuchte Tarif als graue Zeile (Paket 6, LGP-0227-019) - oder null, wo keiner gebucht ist.
	 *
	 * Durchsicht D3 (LGP-7080-554): ohne Shopzahl. „Starter (ein Shop)“ und „Business (bis zu fünf Shops)“ standen
	 * hier fest und wären nach einer Änderung der Tarife in jeder installierten Fassung falsch geblieben; die Zahl
	 * steht in der Saldofest-App unter Einstellungen · Abo.
	 *
	 * @param string $tarif `starter`, `business` oder `none`.
	 */
	public static function tarif_satz( string $tarif ): ?string {
		if ( 'starter' === $tarif ) {
			return __( 'Saldofest-Tarif: Starter.', 'saldofest' );
		}
		if ( 'business' === $tarif ) {
			return __( 'Saldofest-Tarif: Business.', 'saldofest' );
		}
		return null;
	}

	/**
	 * The grey line under the notices: what is still on its way.
	 *
	 * Under a state that holds the line (a notice asking for a step), the
	 * line names only the number. "Sie müssen nichts tun" under "nothing is
	 * transmitted until you act" would be believed, because it is the more
	 * comfortable of the two sentences.
	 *
	 * For a large shop it adds the expected duration, from the measured
	 * throughput of the last run (`PushQueue::restdauer_minuten()`).
	 *
	 * The plural follows the total: "0 von 1 Bestellung ist", "5 von 25
	 * Bestellungen sind".
	 *
	 * @param array{outstanding: int, total: int} $progress   From `PushQueue::transfer_progress()`.
	 * @param bool                                $abgewiesen Whether the app refuses right now (`dienst_weist_ab()`).
	 * @param int|null                            $minuten    Expected remaining minutes, or null.
	 */
	public static function fortschritt_zeile( array $progress, bool $abgewiesen, ?int $minuten = null ): ?string {
		if ( $progress['outstanding'] < 1 ) {
			return null;
		}
		if ( $abgewiesen ) {
			return sprintf(
				/* translators: %s: number of orders waiting to be transmitted */
				_n( '%s Bestellung wartet auf die Übertragung.', '%s Bestellungen warten auf die Übertragung.', $progress['outstanding'], 'saldofest' ),
				\Saldofest\Format::count( $progress['outstanding'] )
			);
		}
		return sprintf(
			/* translators: 1: orders already transmitted, 2: orders in total */
			_n(
				'Übertragung läuft: %1$s von %2$s Bestellung ist bei Saldofest angekommen. Der Rest folgt automatisch; Sie müssen nichts tun.',
				'Übertragung läuft: %1$s von %2$s Bestellungen sind bei Saldofest angekommen. Der Rest folgt automatisch; Sie müssen nichts tun.',
				$progress['total'],
				'saldofest'
			),
			\Saldofest\Format::count( max( 0, $progress['total'] - $progress['outstanding'] ) ),
			\Saldofest\Format::count( $progress['total'] )
		) . ( null !== $minuten && $minuten > 1 ? ' ' . sprintf(
			/* translators: %s: minutes, always two or more */
			_n( 'Voraussichtlich dauert es noch etwa %s Minute.', 'Voraussichtlich dauert es noch etwa %s Minuten.', $minuten, 'saldofest' ),
			\Saldofest\Format::count( $minuten )
		) : '' );
	}

	/**
	 * Ob die Leitung gerade hält - und „Sie müssen nichts tun“ deshalb unwahr wäre (Befund P-10-040).
	 *
	 * Seit dem 12.10.2026 jeder Hauptzustand außer der Störung, die von selbst vergeht: Sie alle stehen auf der Karte
	 * darüber, und die Fortschrittszeile nennt unter ihnen nur noch die Zahl.
	 *
	 * @param array{zustand: string}|null $haupt Der Hauptzustand (`Leitungsbild::haupt()`).
	 */
	public static function dienst_weist_ab( ?array $haupt ): bool {
		return null !== $haupt && \Saldofest\Sync\Leitung::N3_STOERUNG !== $haupt['zustand'];
	}

	/**
	 * PayPal, Stripe and Klarna payment counts of the previous Berlin month.
	 *
	 * @return array{counts: array<string, int>, capped: bool}
	 */
	private static function previous_month_psp(): array {
		return self::psp_zahlungen( self::previous_month_period() );
	}

	/**
	 * PayPal, Stripe and Klarna payment counts of one month, keyed by
	 * provider - for the sales card and for the success screen of an export.
	 *
	 * The count runs in front of the screen, so it has two limits: at most
	 * `TEASER_SEITEN` pages, and a daily cache per month. The cache is derived
	 * data, not a state the request decides.
	 *
	 * @param string $period YYYY-MM.
	 * @return array{counts: array<string, int>, capped: bool}
	 */
	public static function psp_zahlungen( string $period ): array {
		$schluessel = self::TEASER_SPEICHER . $period;
		$liegt      = get_transient( $schluessel );
		if ( is_array( $liegt ) && isset( $liegt['counts'], $liegt['capped'] ) ) {
			return array(
				'counts' => array_map( 'intval', (array) $liegt['counts'] ),
				'capped' => (bool) $liegt['capped'],
			);
		}
		$ergebnis = self::count_psp( $period );
		set_transient( $schluessel, $ergebnis, DAY_IN_SECONDS );
		return $ergebnis;
	}

	/**
	 * The count over the orders of one month.
	 *
	 * Paging uses the total order of every paged query: paging over the date
	 * alone counts one order twice and another not at all.
	 *
	 * @param string $period YYYY-MM.
	 * @return array{counts: array<string, int>, capped: bool}
	 */
	private static function count_psp( string $period ): array {
		$bounds = OrderSnapshots::month_bounds_utc( $period );
		return self::zaehle_anbieter(
			static function ( int $paged, int $limit ) use ( $bounds ): array {
				$orders = wc_get_orders(
					array(
						'type'         => 'shop_order',
						'status'       => \Saldofest\Extf\OrderStatuses::BOOKABLE,
						'date_created' => $bounds['start']->getTimestamp() . '...' . ( $bounds['end']->getTimestamp() - 1 ),
						'limit'        => $limit,
						'paged'        => $paged,
						'orderby'      => OrderSnapshots::PAGING_ORDER,
					)
				);
				return array_map(
					static fn( $order ): string => (string) $order->get_payment_method(),
					is_array( $orders ) ? $orders : array()
				);
			}
		);
	}

	/**
	 * Count payments per provider over pages of payment method ids - pure, so
	 * the limit can be tested without a shop.
	 *
	 * After `TEASER_SEITEN` full pages one more order is asked for. Only when
	 * it exists is the count a lower bound ("mindestens"); a month with
	 * exactly the limit of orders is counted completely.
	 *
	 * @param callable $seite Takes page number and page size, returns the payment method ids of that page.
	 * @return array{counts: array<string, int>, capped: bool}
	 */
	public static function zaehle_anbieter( callable $seite ): array {
		$counts = array();
		$capped = false;
		$page   = 1;
		do {
			$methoden = $seite( $page, 100 );
			foreach ( $methoden as $methode ) {
				$kind = PaymentGateways::kind( (string) $methode );
				if ( 'transit' !== $kind ) {
					$counts[ $kind ] = ( $counts[ $kind ] ?? 0 ) + 1;
				}
			}
			$weiter = 100 === count( $methoden );
			if ( $weiter && self::TEASER_SEITEN <= $page ) {
				$weiter = false;
				// Page size 1: page number n is the n-th order.
				$capped = array() !== $seite( self::TEASER_SEITEN * 100 + 1, 1 );
			}
			++$page;
		} while ( $weiter );
		return array(
			'counts' => $counts,
			'capped' => $capped,
		);
	}

	/**
	 * Previous Berlin month as YYYY-MM.
	 */
	private static function previous_month_period(): string {
		$berlin = new \DateTimeZone( 'Europe/Berlin' );
		$now    = new \DateTimeImmutable( 'now', $berlin );
		return $now->modify( 'first day of last month' )->format( 'Y-m' );
	}

	/**
	 * German label of the previous month ("Juli 2026").
	 *
	 * @param string|null $period Optional YYYY-MM (defaults to the previous month).
	 */
	private static function previous_month_label( ?string $period = null ): string {
		return self::period_label( $period ?? self::previous_month_period() );
	}

	/**
	 * German month label of a period.
	 *
	 * @param string $period YYYY-MM.
	 */
	private static function period_label( string $period ): string {
		// Befund 6-19: the German month names stood here as an array and a
		// second time in ExportPage. WordPress writes them in the language
		// of the site.
		return \Saldofest\Format::month_label( $period );
	}
}
