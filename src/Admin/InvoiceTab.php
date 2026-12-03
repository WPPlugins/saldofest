<?php
/**
 * Tab "E-Rechnung": empty state, assistant routing, invoice list and
 * detail (Blaupause 3.16).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Format;
use Saldofest\Invoice\Cii\RuntimeChecks;
use Saldofest\Invoice\InvoiceSettings;
use Saldofest\Invoice\InvoicesRepo;
use Saldofest\Invoice\Issuer;
use Saldofest\Invoice\Numbering;
use Saldofest\Invoice\CharacterNotice;
use Saldofest\Invoice\RefundNotice;
use Saldofest\Money;
use Saldofest\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the invoice tab in its three states (Blaupause 3.16).
 */
final class InvoiceTab {

	/**
	 * How many invoices one page of the list holds.
	 */
	private const PAGE_SIZE = 50;

	/**
	 * Up to this many cases a group of notices stays open; with more it folds into one disclosure.
	 */
	private const GRUPPE_OFFEN_BIS = 3;

	/**
	 * Query value of the sub-tab with the invoice details of the shop (`sf_ansicht`).
	 */
	public const ANGABEN = 'angaben';

	/**
	 * Id of the heading of the form with the invoice details - where the sub-tab opens.
	 */
	public const ANGABEN_ANKER = 'sf-inv-einstellungen';

	/**
	 * Route between empty state, assistant and the active main view.
	 */
	public static function render(): void {
		// Paket 4 (LGP-0232-024): Hier stand ein gruener Kasten allein aus `sf_foreign` in der Adresse, gedruckt VOR der
		// Weiche - „Saldofest stellt keine Rechnungen aus“ auch ueber der Liste einer spaeter freigeschalteten
		// Rechnungsstellung, und daneben derselbe Satz noch einmal in Zustand 0b. Die Bestaetigung reist jetzt als
		// einmalige Meldung (`Flash`), Zustand 0b bleibt die dauerhafte.
		if ( InvoiceSettings::active() ) {
			self::render_active();
			return;
		}
		// Paket 4 (LGP-0232-039): Ab hier fragt jeder Zweig die mitgelieferte Erkennungsliste der Rechnungs-Plugins
		// (Knopf „E-Rechnung einrichten“, Zustand 0b, Assistent). Fehlt sie, wirft `known_plugins()` mit Absicht
		// (C6-16: keine Liste ist nicht „kein Konflikt“) - und der Reiter endete in WordPress' „kritischem Fehler“
		// samt Wiederherstellungsmail. Der Wurf wird hier gefangen und als Satz mit Ausweg gezeigt.
		try {
			\Saldofest\Invoice\ConflictDetection::known_plugins();
		} catch ( \RuntimeException $fehler ) {
			\Saldofest\Log::error( 'invoice_conflict_g7', 'The bundled list of invoicing plugins is missing; the invoice tab cannot offer the setup.', array( 'reason' => $fehler->getMessage() ) );
			echo '<div class="notice notice-error inline" style="margin-top:16px;padding:12px"><p>' . esc_html( self::erkennungsliste_fehlt_satz() ) . '</p></div>';
			return;
		}
		// The step on screen comes from the address, the stored progress from
		// the save handler - a GET no longer writes anything (Befund B-9).
		// Someone who opens step 1 and walks away has configured nothing, so
		// the empty state is what they see next time; that is more honest
		// than the old behaviour, which counted the click as progress.
		$requested = isset( $_GET['sf_step'] ) ? max( 1, min( 3, absint( wp_unslash( $_GET['sf_step'] ) ) ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only routing.
		$step      = $requested > 0 ? $requested : InvoiceAssistant::step();
		if ( $step > 0 ) {
			self::render_flash();
			// Paket 4 (LGP-0232-005): Der Ergebniskasten gehoert zu Schritt 3, wo die Testrechnung entsteht.
			if ( 3 === $step ) {
				self::render_sample_result();
			}
			InvoiceAssistant::render( $step );
			return;
		}
		// Paket 4 (LGP-5154-003): Ausgeschaltet heisst „keine neuen Rechnungen“, nicht „kein Archiv“. Bis hierher zeigte
		// der Reiter nach dem Abwaehlen von „aktiv“ nur noch „Saldofest stellt noch keine Rechnungen aus.“ - ueber 38
		// ausgestellten Rechnungen, ohne Download, Storno, Erneut senden und ohne die offenen Erstattungshinweise. Wer
		// eine Rechnung vom Dezember stornieren wollte, musste die Rechnungsstellung wieder einschalten.
		if ( InvoicesRepo::gibt_es_welche() ) {
			self::render_active( false );
			return;
		}
		self::render_flash();
		self::render_empty_state();
	}

	/**
	 * Was „Rechnungsstellung aus“ ueber einem Archiv heisst (Paket 4, LGP-5154-003). Rein.
	 */
	public static function aus_satz(): string {
		return __( 'Neue Bestellungen bekommen keine Rechnung. Ihre ausgestellten Rechnungen bleiben hier: herunterladen, erneut senden, stornieren.', 'saldofest' );
	}

	/**
	 * Was statt „Erneut versuchen“ steht, solange die Rechnungsstellung aus ist (Paket 4, LGP-0232-014). Rein.
	 */
	public static function erneut_erst_wenn_an_satz(): string {
		return __( 'Erneut versuchen lässt sich das, sobald die Rechnungsstellung wieder eingeschaltet ist.', 'saldofest' );
	}

	/**
	 * Der Satz, wenn die Erkennungsliste der Rechnungs-Plugins fehlt (Paket 4, LGP-0232-039).
	 */
	public static function erkennungsliste_fehlt_satz(): string {
		return __( 'In dieser Saldofest-Installation fehlt eine mitgelieferte Datei: die Liste der Rechnungs-Plugins, gegen die Saldofest vor der Einrichtung prüft, ob schon ein anderes Plugin Rechnungen ausstellt. Ohne diese Prüfung richtet Saldofest die E-Rechnung nicht ein. Laden Sie Saldofest erneut hoch: unter Plugins → Neues Plugin hinzufügen → Plugin hochladen, dann „Aktuelle Version durch hochgeladene ersetzen“ – löschen Sie das Plugin vorher nicht, das trennt die Verbindung zur Saldofest-App. Ihre Einstellungen und Rechnungen bleiben beim Ersetzen erhalten.', 'saldofest' );
	}

	/**
	 * Zustand 0: not set up - one primary button. Paket 4 (LGP-0232-022): Hier stand „verbatim copy“; der Satz ist seit
	 * LGP-5053-024 nicht mehr der der Blaupause, er sagt, fuer wen die Pflicht gilt.
	 */
	private static function render_empty_state(): void {
		// BEFUND P-3-064 (R-137): Wer in Schritt 1 sein bisheriges
		// Rechnungs-Plugin zustaendig gelassen hatte, las die Bestaetigung
		// genau einmal - beim naechsten Besuch lud der Reiter wieder zum
		// Einrichten ein, als waere nichts entschieden. Die Antwort steht seit
		// jeher in `conflict_ack`; gelesen hat sie hier niemand.
		$plugins = self::fremd_plugins();
		if ( null !== $plugins ) {
			self::render_fremd_zustaendig( $plugins );
			return;
		}
		echo '<div class="card" style="max-width:640px;padding:32px;margin-top:16px;text-align:center">';
		echo '<h2>' . esc_html__( 'Saldofest stellt noch keine Rechnungen aus.', 'saldofest' ) . '</h2>';
		// Paket 4 (LGP-5053-024, LGP-6007-001): „gesetzlich verlangt“ las auch, wer an Privatkunden verkauft oder
		// Kleinunternehmer ist. Die Pflicht gilt fuer Rechnungen an Unternehmen im Inland.
		echo '<p>' . esc_html__( 'Ausgehende E-Rechnungen im Format ZUGFeRD 2.5, im kostenlosen Plugin enthalten.', 'saldofest' ) . '</p>';
		echo '<p class="description">' . esc_html( self::pflicht_satz() ) . '</p>';
		// Befund P-3-012: Wo der Assistent anfaengt, entscheidet der Shop -
		// ohne fremdes Rechnungs-Plugin gibt es in Schritt 1 nichts zu
		// entscheiden, und dann faengt er beim zweiten an.
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( AdminPage::url( 'erechnung', array( 'sf_step' => InvoiceAssistant::erster_schritt() ) ) ) . '">';
		echo esc_html__( 'E-Rechnung einrichten', 'saldofest' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Die Plugins, die nach der Entscheidung bei der Einrichtung die Rechnungen ausstellen - oder null, wenn so nicht
	 * entschieden wurde (P-3-064). Paket 4 (LGP-0232-003): alle, ueber die entschieden wurde - aeltere Eintraege kennen
	 * nur das eine.
	 *
	 * @return array<int, string>|null Verzeichnisnamen, leer, wenn keines bekannt ist.
	 */
	private static function fremd_plugins(): ?array {
		$konflikt = (array) ( InvoiceSettings::all()['conflict_ack'] ?? array() );
		if ( 'foreign_plugin' !== ( $konflikt['decision'] ?? null ) ) {
			return null;
		}
		$plugins = array_map( 'strval', (array) ( $konflikt['detected_plugins'] ?? array() ) );
		if ( array() === $plugins && '' !== (string) ( $konflikt['detected_plugin'] ?? '' ) ) {
			$plugins = array( (string) $konflikt['detected_plugin'] );
		}
		return $plugins;
	}

	/**
	 * Wer die Rechnungen ausstellt, als Satz.
	 *
	 * Wie Schritt 3 des Assistenten: Die mitgelieferte Liste nennt den Namen; fehlt sie, scheitert das laut (Verbote
	 * 11.5 - kein stiller catch), und ein unbekannter Eintrag zeigt seinen Verzeichnisnamen.
	 *
	 * @param array<int, string> $plugins Verzeichnisnamen der erkannten Plugins, oder leer.
	 */
	private static function fremd_titel( array $plugins ): string {
		if ( array() === $plugins ) {
			return __( 'Ihr bisheriges Rechnungs-Plugin stellt die Rechnungen aus.', 'saldofest' );
		}
		$known = \Saldofest\Invoice\ConflictDetection::known_plugins();
		return sprintf(
			/* translators: %s: name(s) of the other invoicing plugin(s), e.g. Germanized */
			_n( '%s stellt die Rechnungen aus.', '%s stellen die Rechnungen aus.', count( $plugins ), 'saldofest' ),
			Format::enumerate( array_map( static fn( string $dir ): string => (string) ( $known[ $dir ] ?? $dir ), $plugins ) )
		);
	}

	/**
	 * Der Satz ueber dem Archiv, wenn ein anderes Plugin ausstellt (LGP-7040-036). Rein.
	 */
	public static function fremd_archiv_satz(): string {
		return __( 'So haben Sie es bei der Einrichtung entschieden. Die Rechnungen, die Saldofest ausgestellt hat, bleiben hier: herunterladen, erneut senden, stornieren.', 'saldofest' );
	}

	/**
	 * Zustand 0b: bewusst nicht eingerichtet - ein anderes Plugin stellt die
	 * Rechnungen aus (P-3-064). Kein Primaerknopf: Hier ist nichts zu tun,
	 * nur ein Weg zurueck, falls sich die Entscheidung aendert.
	 *
	 * @param array<int, string> $plugins Verzeichnisnamen der erkannten Plugins, oder leer.
	 */
	private static function render_fremd_zustaendig( array $plugins ): void {
		echo '<div class="card" style="max-width:640px;padding:32px;margin-top:16px;text-align:center">';
		echo '<h2>' . esc_html( self::fremd_titel( $plugins ) ) . '</h2>';
		echo '<p>' . esc_html__( 'So haben Sie es bei der Einrichtung entschieden. Saldofest stellt keine Rechnungen aus; Export und Prüfliste arbeiten unverändert weiter.', 'saldofest' ) . '</p>';
		echo '<p><a class="button" href="' . esc_url( AdminPage::url( 'erechnung', array( 'sf_step' => InvoiceAssistant::erster_schritt() ) ) ) . '">';
		echo esc_html__( 'Einrichtung erneut starten', 'saldofest' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Der Ergebniskasten der Testrechnung ueber Schritt 3 des Assistenten.
	 *
	 * Paket 4 (LGP-0232-005, LGP-0232-025, LGP-0416-013, LGP-6011-018): Hier entschied `sf_sample` in der Adresse ueber
	 * „hat alle Pruefungen bestanden“ samt Freischalt-Knopf - ein Lesezeichen genuegte; „nicht bestanden“ las seine
	 * Punkte aus einem 15-Minuten-Transient und stand nach der Mittagspause ohne einen da („Beheben Sie die genannten
	 * Punkte …“); und „Testrechnung ansehen (PDF)“ blieb, als das PDF laengst verfallen war. Der Kasten liest jetzt das
	 * auf dem Server festgehaltene Ergebnis (`Testrechnung`), nennt die Bestellung, aus der es entstand, und bietet nur
	 * Knoepfe an, die etwas tun. Oeffentlich, damit eine Probe den Kasten ohne den Assistenten zeichnen kann.
	 */
	public static function render_sample_result(): void {
		$ergebnis = Testrechnung::ergebnis();
		echo '<div id="sf-testrechnung">';
		if ( null === $ergebnis ) {
			// Ohne festgehaltenes Ergebnis kein Kasten - auch nicht ueber eine alte Adresse mit `sf_sample`, die niemand
			// mehr schickt. Der Knopf „Testrechnung erzeugen“ steht darunter im Schritt.
			echo '</div>';
			return;
		}
		$quelle = self::sample_quelle( $ergebnis );
		if ( $ergebnis['ok'] && ! Testrechnung::freigegeben( $ergebnis, InvoiceSettings::all() ) ) {
			echo '<div class="notice notice-warning inline" style="padding:12px 16px;margin-top:16px"><p><strong>' . esc_html__( 'Seit der letzten Testrechnung haben sich Ihre Rechnungsangaben geändert.', 'saldofest' ) . '</strong> ';
			echo esc_html__( 'Erzeugen Sie die Testrechnung erneut — freigeschaltet wird nur, was geprüft ist.', 'saldofest' ) . '</p>';
			self::sample_form( __( 'Testrechnung neu erzeugen', 'saldofest' ), false );
			echo '</div></div>';
			return;
		}
		if ( $ergebnis['ok'] ) {
			echo '<div class="notice notice-success inline" style="padding:12px 16px;margin-top:16px"><p><strong>' . esc_html__( 'Die Testrechnung hat alle Prüfungen bestanden.', 'saldofest' ) . '</strong> ';
			echo esc_html( $quelle ) . ' ' . esc_html__( 'Es wurde keine Nummer vergeben und nichts versendet.', 'saldofest' ) . '</p><p>';
			// Das PDF baut sich neu, wenn es verfallen ist (`InvoiceActions::sample_view()`), der Knopf fuehrt also nie
			// ins Leere.
			$view = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_inv_sample_view' ), 'saldofest_inv_sample_view' );
			echo '<a class="button" href="' . esc_url( $view ) . '">' . esc_html__( 'Testrechnung ansehen (PDF)', 'saldofest' ) . '</a> ';
			self::activate_control();
			echo '</p></div></div>';
			return;
		}
		// BEFUND P-5-005, zweite Fläche: Hier standen alle Befunde in
		// einer Liste unter „Ergänzen Sie die fehlenden Angaben in
		// Schritt 2". Für die Aussteller-Angaben stimmt das - die
		// Testrechnung entsteht aber aus einer echten Bestellung, und
		// „Der Name des Rechnungsempfängers fehlt." steht nicht in
		// Schritt 2. Beide Bildschirme teilen dieselbe Trennung.
		$summary = self::draft_summary( $ergebnis['befunde'] );
		$punkte  = array() !== $summary['plain'] || array() !== $summary['settings'] || array() !== $summary['technical'];
		echo '<div class="notice notice-error inline" style="padding:12px 16px;margin-top:16px"><p><strong>' . esc_html__( 'Die Testrechnung hat die Prüfung nicht bestanden.', 'saldofest' ) . '</strong> ' . esc_html( $quelle ) . '</p>';
		if ( ! $punkte ) {
			// LGP-0232-025: kein „Beheben Sie die genannten Punkte“ ohne Punkte.
			echo '<p>' . esc_html__( 'Welche Punkte es waren, liegt nicht mehr vor. Erzeugen Sie die Testrechnung erneut.', 'saldofest' ) . '</p>';
		}
		self::draft_group( $summary['settings'], __( 'In Schritt „Rechnungsangaben“ zu ergänzen:', 'saldofest' ) );
		if ( $ergebnis['bestellung'] > 0 ) {
			// Paket 4 (LGP-5152-015): welche Bestellung - mit Nummer und Weg dorthin, statt „die Bestellung, aus der die
			// Testrechnung gebildet wurde“, die der Haendler erraten musste.
			self::draft_group(
				$summary['plain'],
				sprintf(
					/* translators: %s: order number */
					__( 'In Bestellung %s zu beheben:', 'saldofest' ),
					$ergebnis['nummer']
				)
			);
		} else {
			self::draft_group( $summary['plain'], __( 'In den Beispieldaten:', 'saldofest' ) );
		}
		if ( array() !== $summary['technical'] ) {
			echo '<details style="margin-bottom:8px"><summary>' . esc_html__( 'Technische Einzelheiten (Schemaprüfung)', 'saldofest' ) . '</summary>';
			echo '<ul style="list-style:disc;margin:8px 0 0 20px;font-family:monospace;font-size:12px">';
			foreach ( $summary['technical'] as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ul></details>';
		}
		if ( $punkte ) {
			echo '<p>' . esc_html__( 'Beheben Sie die genannten Punkte und erzeugen Sie die Testrechnung erneut.', 'saldofest' ) . '</p>';
		}
		$link = $ergebnis['bestellung'] > 0 ? OrderLinks::edit_url( $ergebnis['bestellung'] ) : null;
		if ( null !== $link && array() !== $summary['plain'] ) {
			echo '<p><a class="button" href="' . esc_url( $link ) . '">' . esc_html__( 'Bestellung öffnen', 'saldofest' ) . '</a></p>';
		}
		self::sample_form( __( 'Testrechnung erneut erzeugen', 'saldofest' ), false );
		// Paket 4 (LGP-5152-015): Scheitert die Testrechnung nur an den Bestellungen (keine Anschrift bei Download-Kaeufen,
		// Express-Kasse), prueft dieser Weg Ihre eigenen Angaben ohne sie - statt dass der Haendler eine Kundenbestellung
		// umschreibt, nur um den Test zu bestehen.
		if ( $ergebnis['bestellung'] > 0 && Testrechnung::nur_die_bestellung( $ergebnis['befunde'] ) ) {
			echo '<p class="description">' . esc_html__( 'Die Punkte liegen nur in der Bestellung, nicht in Ihren Rechnungsangaben. Sie müssen keine Kundenbestellung ändern: Prüfen Sie Ihre Angaben stattdessen mit einer Beispielbestellung.', 'saldofest' ) . '</p>';
			self::sample_form( __( 'Mit Beispieldaten prüfen', 'saldofest' ), true );
		}
		echo '</div></div>';
	}

	/**
	 * Woraus die Testrechnung entstand, in einem Satz (Paket 4, LGP-5152-015). Rein.
	 *
	 * @param array{bestellung: int, nummer: string} $ergebnis `Testrechnung::ergebnis()`.
	 */
	public static function sample_quelle( array $ergebnis ): string {
		if ( (int) $ergebnis['bestellung'] > 0 ) {
			return sprintf(
				/* translators: %s: order number */
				__( 'Gebildet aus Bestellung %s, der jüngsten passenden bezahlten Bestellung.', 'saldofest' ),
				(string) $ergebnis['nummer']
			);
		}
		return __( 'Gebildet aus Beispieldaten mit Ihren Rechnungsangaben — die Angaben Ihrer Kundschaft prüft erst die erste echte Bestellung.', 'saldofest' );
	}

	/**
	 * Ein Knopf, der die Testrechnung neu baut - ein eigenes kleines Formular ueber dem Assistenten (Paket 4,
	 * LGP-0232-025).
	 *
	 * @param string $knopf    Beschriftung.
	 * @param bool   $beispiel Mit Beispieldaten.
	 */
	private static function sample_form( string $knopf, bool $beispiel ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 8px">';
		wp_nonce_field( 'saldofest_inv_sample' );
		echo '<input type="hidden" name="action" value="saldofest_inv_sample" />';
		if ( $beispiel ) {
			echo '<input type="hidden" name="sf_beispiel" value="1" />';
		}
		echo '<button type="submit" class="button">' . esc_html( $knopf ) . '</button>';
		FormRender::submit_guard( __( 'Wird erzeugt …', 'saldofest' ) );
		echo '</form>';
	}

	/**
	 * The activation control, or the reason it is not there.
	 *
	 * Switching invoicing on is an account action (Befund B-9): from that
	 * moment real invoices go to real customers. Someone who may not do it
	 * reads why, instead of meeting a 403 behind a button that looked
	 * available.
	 */
	private static function activate_control(): void {
		if ( ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			echo '<span style="color:#646970">' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann die Rechnungsstellung freischalten.', 'saldofest' ) . '</span>';
			return;
		}
		$activate = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_inv_activate' ), 'saldofest_inv_activate' );
		echo '<a class="button button-primary" href="' . esc_url( $activate ) . '">' . esc_html__( 'Rechnungsstellung aktivieren', 'saldofest' ) . '</a>';
	}

	/**
	 * Was die Kopfzeile ueber den Ausloeser sagt (Befund P-3-016).
	 *
	 * Rein, damit die Behauptung ohne Datenbank gegen die Einstellung
	 * gehalten werden kann.
	 *
	 * @param string $trigger Gespeicherter Ausloeser.
	 */
	public static function ausloeser_satz( string $trigger ): string {
		if ( 'manual' === $trigger ) {
			return __( 'Auslöser: nur manuell', 'saldofest' );
		}
		if ( 'on_completed' === $trigger ) {
			return __( 'Auslöser: bei Abschluss der Bestellung', 'saldofest' );
		}
		return __( 'Auslöser: bei Zahlungseingang', 'saldofest' );
	}

	/**
	 * Der Satz der leeren Rechnungsliste - je Ausloeser einer.
	 *
	 * BEFUND P-3-016: Hier stand EIN Satz fuer drei Ausloeser: „Die naechste
	 * bezahlte Bestellung erzeugt automatisch Rechnung SF-2026-0042." Wer
	 * „nur manuell" gewaehlt hatte, las damit eine Automatik, die er selbst
	 * abgeschaltet hat - auf einem Bildschirm, der dann fuer immer leer
	 * bleibt. Der Weg, der in dieser Stellung offen steht, stand nirgends.
	 *
	 * Der Eintrag der WooCommerce-Auswahlliste heisst woertlich „Rechnung
	 * ausstellen (Saldofest)" (`Invoice\Triggers::order_action`). Er wird hier
	 * so zitiert, wie der Haendler ihn dort findet. Bis zum 23.09.2026 hiess
	 * er „Rechnung erzeugen", und dieser Satz zitierte ihn treu - neben
	 * einem Reiter, der „ausgestellt" sagt (P-10-038). Jetzt tragen beide das
	 * Verb des Gesetzes.
	 *
	 * @param string $trigger Gespeicherter Ausloeser.
	 * @param string $nummer  Die naechste Rechnungsnummer.
	 */
	public static function leerer_satz( string $trigger, string $nummer ): string {
		if ( 'manual' === $trigger ) {
			return sprintf(
				/* translators: %s: next invoice number */
				__( 'Noch keine Rechnung ausgestellt. Sie stellen Rechnungen von Hand aus: in WooCommerce die Bestellung öffnen und unter „Bestellaktionen“ den Eintrag „Rechnung ausstellen (Saldofest)“ wählen. Die erste wird Rechnung %s.', 'saldofest' ),
				$nummer
			);
		}
		if ( 'on_completed' === $trigger ) {
			return sprintf(
				/* translators: %s: next invoice number */
				__( 'Noch keine Rechnung ausgestellt. Die nächste abgeschlossene Bestellung bekommt automatisch Rechnung %s.', 'saldofest' ),
				$nummer
			);
		}
		return sprintf(
			/* translators: %s: next invoice number */
			__( 'Noch keine Rechnung ausgestellt. Die nächste bezahlte Bestellung bekommt automatisch Rechnung %s.', 'saldofest' ),
			$nummer
		);
	}

	/**
	 * Die Spalte „Format" erscheint, wenn sie zwei Werte zeigen kann ([693]).
	 *
	 * Bei einem Haendler ohne Behoerdenkunden - dem Normalfall - stand in
	 * jeder Zeile dasselbe Wort, in einer Tabelle mit acht Spalten. Eine
	 * Spalte, die nie zwei Werte zeigt, traegt nichts bei und kostet Breite,
	 * die „Empfaenger" und „Betrag" brauchen. Gefragt wird die EINSTELLUNG und
	 * nicht nur die Seite: Sonst waere die Spalte je nach Blaetterung mal da
	 * und mal weg. Der Nachlauf (XRechnung war einmal an, ist es nicht mehr)
	 * ist der Grund fuer das zweite Oder.
	 *
	 * Eine eigene Funktion, damit eine Probe die Regel haelt (P-10-039) -
	 * vorher stand sie im Rendern, und niemand pruefte sie.
	 *
	 * @param array<string, mixed>             $settings Die Rechnungseinstellungen.
	 * @param array<int, array<string, mixed>> $rows     Die Zeilen dieser Seite.
	 */
	public static function zeigt_format_spalte( array $settings, array $rows ): bool {
		$format = is_array( $settings['format'] ?? null ) ? $settings['format'] : array();
		if ( true === ( $format['xrechnung_for_public_buyers'] ?? false ) ) {
			return true;
		}
		foreach ( $rows as $geprueft ) {
			if ( InvoicesRepo::FORMAT_XRECHNUNG === ( $geprueft['format'] ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Die Monate der Filterliste: die, in denen es Rechnungen gibt, neueste
	 * zuerst (P-10-038).
	 *
	 * Hier standen bis zum 23.09.2026 die letzten vierundzwanzig
	 * Kalendermonate, wie der Export-Reiter sie anbietet (P-3-018).
	 * Rechnungen aber bewahrt der Haendler acht bis zehn Jahre auf: Wer in
	 * vier Jahren fuer die Betriebspruefung eine Rechnung aus dem ersten Jahr
	 * sucht, fand ihren Monat nur noch ueber eine gespeicherte Adresse - und
	 * Monate ohne eine einzige Rechnung standen trotzdem da. Die Liste kommt
	 * jetzt aus den Rechnungen selbst (`InvoicesRepo::periods()`).
	 *
	 * Ein gewaehlter Monat ohne Rechnung (ein Lesezeichen, ein
	 * weitergereichter Link) faellt nicht aus der Liste: Er wird ergaenzt,
	 * statt still auf „Alle Monate" zurueckzufallen.
	 *
	 * @param string             $gewaehlt  Der Monat aus der Adresse, `YYYY-MM` oder leer.
	 * @param array<int, string> $vorhanden Die Monate, in denen es Rechnungen gibt.
	 * @return list<string> Perioden als `YYYY-MM`, neueste zuerst.
	 */
	public static function filter_monate( string $gewaehlt, array $vorhanden ): array {
		$monate = array();
		foreach ( array_merge( $vorhanden, array( $gewaehlt ) ) as $monat ) {
			if ( 1 === preg_match( '/^\d{4}-\d{2}$/', (string) $monat ) ) {
				$monate[ (string) $monat ] = true;
			}
		}
		$monate = array_keys( $monate );
		rsort( $monate );
		return $monate;
	}

	/**
	 * A collected notice: ONE notice with the number and a jump, below it a section with the cases.
	 *
	 * A notice per case would stack up above the tab bar. With more than GRUPPE_OFFEN_BIS cases the section
	 * folds into one disclosure, so the cases cost one keyboard stop until the merchant opens them. Nothing to
	 * report: nothing is printed, not even a heading.
	 *
	 * @param string $id      Anchor of the section.
	 * @param string $klasse  `warning` or `info`.
	 * @param int    $anzahl  How many entries follow.
	 * @param string $satz    The notice sentence, with `%s` for the number.
	 * @param string $titel   The heading of the section.
	 * @param int    $gesamt  How many there are in total - 0: as many as follow.
	 */
	private static function gruppe_kopf( string $id, string $klasse, int $anzahl, string $satz, string $titel, int $gesamt = 0 ): void {
		if ( 0 === $anzahl ) {
			return;
		}
		// The number is the total, and the sentence says when only the newest follow.
		echo '<div class="notice notice-' . esc_attr( $klasse ) . ' inline"><p><strong>'
			. esc_html( trim( sprintf( $satz, Format::count( max( $anzahl, $gesamt ) ) ) . ' ' . self::kappung_satz( $anzahl, $gesamt ) ) ) . '</strong> ';
		// The group's title for screen readers: three notices led "Zu den Einzelheiten" to three sections.
		echo '<a href="#' . esc_attr( $id ) . '">' . esc_html__( 'Zu den Einzelheiten', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( $titel ) . '</span></a></p></div>';
		echo '<section id="' . esc_attr( $id ) . '" style="margin-top:24px">';
		if ( $anzahl > self::GRUPPE_OFFEN_BIS ) {
			echo '<details class="sf-gruppe"><summary><h2>' . esc_html( $titel ) . '</h2></summary>';
			return;
		}
		echo '<h2>' . esc_html( $titel ) . '</h2>';
	}

	/**
	 * Was ein Sammelkasten sagt, wenn er nicht alle Faelle zeigt (Paket 4, LGP-1007-018, LGP-5152-020). Rein.
	 *
	 * Dieselbe Regel wie „Fruehere Exporte“ (P-7-028): Eine Zahl stimmt, oder sie sagt, dass sie gekappt ist.
	 *
	 * @param int $gezeigt Wie viele Eintraege folgen.
	 * @param int $gesamt  Wie viele es insgesamt sind.
	 */
	public static function kappung_satz( int $gezeigt, int $gesamt ): string {
		if ( $gesamt <= $gezeigt ) {
			return '';
		}
		return sprintf(
			/* translators: 1: number shown, 2: total number */
			__( 'Gezeigt werden die %1$s neuesten von %2$s – ältere rücken nach, sobald diese erledigt sind.', 'saldofest' ),
			Format::count( $gezeigt ),
			Format::count( $gesamt )
		);
	}

	/**
	 * Bestellungen und Gesamtzahl aus einer `wc_get_orders( … 'paginate' => true )`-Antwort (Paket 4, LGP-1007-018).
	 *
	 * @param mixed $antwort Die Antwort von `wc_get_orders()`.
	 * @return array{0: array<int, \WC_Order>, 1: int}
	 */
	private static function seite_und_gesamt( $antwort ): array {
		if ( is_object( $antwort ) && isset( $antwort->orders ) ) {
			$liste = (array) $antwort->orders;
			return array( $liste, max( count( $liste ), (int) ( $antwort->total ?? 0 ) ) );
		}
		$liste = is_array( $antwort ) ? $antwort : array();
		return array( $liste, count( $liste ) );
	}

	/**
	 * Close the section {@see gruppe_kopf()} opened.
	 *
	 * @param int $anzahl The same number as when opening - zero opened nothing, so nothing is closed.
	 */
	private static function gruppe_zu( int $anzahl ): void {
		if ( 0 === $anzahl ) {
			return;
		}
		echo $anzahl > self::GRUPPE_OFFEN_BIS ? '</details></section>' : '</section>';
	}

	/**
	 * Zustand 1: active main view with list, filters and detail.
	 *
	 * @param bool $aktiv Ob die Rechnungsstellung an ist - aus, mit Archiv, zeigt dieselbe Liste unter „Rechnungsstellung
	 *                    aus“ (Paket 4, LGP-5154-003).
	 */
	private static function render_active( bool $aktiv = true ): void {
		$settings = InvoiceSettings::all();
		$today    = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) );
		$preview  = Numbering::render(
			(string) $settings['numbering']['pattern'],
			$today,
			Numbering::next_number( $today )
		);

		// C8 after the first issued invoice: dismissed on purpose through a nonce-checked action, gone by itself
		// with the second invoice.
		if ( $aktiv ) {
			self::render_c8( $settings );
			// Orders paid during a pause of the plugin that have no invoice.
			self::render_pause();
		}

		// One screen at a time: the detail view has a named way back to the list.

		// The detail view comes first: the header block belongs to the list, and its link into the invoice
		// details would lead nowhere from the detail view.
		$detail_id = isset( $_GET['sf_invoice'] ) ? absint( $_GET['sf_invoice'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		if ( $detail_id > 0 && null !== InvoicesRepo::find( $detail_id ) ) {
			echo '<p style="margin-top:16px"><a href="' . esc_url( AdminPage::url( 'erechnung' ) ) . '">&larr; ' . esc_html__( 'Zurück zur Rechnungsliste', 'saldofest' ) . '</a></p>';
			self::render_flash();
			self::render_detail( $detail_id );
			return;
		}

		echo '<div style="margin-top:16px;display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px">';
		// A data attribute tells the journey which "Rechnungsstellung aktiv" is meant.
		if ( $aktiv ) {
			echo '<span data-sf="status-aktiv">' . wp_kses_post( Zustand::pille( 'ok', __( 'Rechnungsstellung aktiv', 'saldofest' ) ) ) . '</span>';
			echo '<span>' . esc_html(
				sprintf(
					/* translators: %s: next invoice number */
					__( 'Nächste Rechnungsnummer: %s', 'saldofest' ),
					$preview
				)
			) . '</span>';
			// The trigger says WHEN the next number is drawn - the setting a merchant most easily forgets.
			echo '<span style="color:#50575e">' . esc_html( self::ausloeser_satz( (string) $settings['issue_trigger'] ) ) . '</span>';
		} else {
			// Switched off with an archive: the pill says what that means.
			echo '<span data-sf="status-aus">' . wp_kses_post( Zustand::pille( 'neutral', __( 'Rechnungsstellung aus', 'saldofest' ) ) ) . '</span>';
			// When another plugin issues the invoices, the decision stands here.
			$fremd = self::fremd_plugins();
			echo '<span>' . esc_html( null === $fremd ? self::aus_satz() : self::fremd_titel( $fremd ) . ' ' . self::fremd_archiv_satz() ) . '</span>';
		}
		if ( $aktiv || null !== ( $settings['conflict_ack']['decision'] ?? null ) ) {
			echo '<a href="' . esc_url( self::angaben_url() ) . '" style="display:inline-block;padding:4px 0">' . esc_html__( 'Rechnungsangaben ändern', 'saldofest' ) . '</a>';
		} else {
			// Without a stored setup there is no settings form - the way to switch on is the assistant.
			echo '<a class="button" href="' . esc_url( AdminPage::url( 'erechnung', array( 'sf_step' => InvoiceAssistant::erster_schritt() ) ) ) . '">' . esc_html__( 'E-Rechnung einrichten', 'saldofest' ) . '</a>';
		}
		echo '</div>';

		// Two sub-tabs: the list with everything that needs a decision, and the shop's invoice details. They used
		// to be one page of several screens, and the cards that ask for a fix in the details sent the merchant to
		// its very end.
		$ansicht = isset( $_GET['sf_ansicht'] ) && self::ANGABEN === sanitize_key( wp_unslash( $_GET['sf_ansicht'] ) ) ? self::ANGABEN : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		self::unterreiter( $ansicht );
		self::render_flash();
		if ( self::ANGABEN === $ansicht ) {
			SettingsPage::invoice_section();
			return;
		}

		// Filters: month, status, full text (3.16).
		$f_period = isset( $_GET['sf_period'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_period'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		$f_search = isset( $_GET['sf_search'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		$f_status = isset( $_GET['sf_status'] ) ? sanitize_key( wp_unslash( $_GET['sf_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		$f_beleg  = isset( $_GET['sf_beleg'] ) ? sanitize_key( wp_unslash( $_GET['sf_beleg'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin:16px 0">';
		echo '<input type="hidden" name="page" value="saldofest" /><input type="hidden" name="tab" value="erechnung" />';
		echo '<label for="sf-inv-period" class="screen-reader-text">' . esc_html__( 'Monat', 'saldofest' ) . '</label>';

		// A month is chosen from written-out months, as on the export tab - never typed as "2026-06".
		echo '<select id="sf-inv-period" name="sf_period">';
		echo '<option value="">' . esc_html__( 'Alle Monate', 'saldofest' ) . '</option>';
		foreach ( self::filter_monate( $f_period, InvoicesRepo::periods() ) as $monat ) {
			echo '<option value="' . esc_attr( $monat ) . '"' . selected( $f_period, $monat, false ) . '>' . esc_html( Format::month_label( $monat ) ) . '</option>';
		}
		echo '</select> ';
		// The kind of document: the column shows "Storniert", and it can be chosen.
		echo '<label for="sf-inv-beleg" class="screen-reader-text">' . esc_html__( 'Belegart', 'saldofest' ) . '</label>';
		echo '<select id="sf-inv-beleg" name="sf_beleg">';
		foreach ( self::belegarten() as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $f_beleg, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';
		// This filter filters the delivery; the kind of document has its own selection before it.
		echo '<label for="sf-inv-status" class="screen-reader-text">' . esc_html__( 'Zustellung', 'saldofest' ) . '</label>';
		echo '<select id="sf-inv-status" name="sf_status">';
		foreach ( array(
			''         => __( 'Alle Zustellstände', 'saldofest' ),
			'sent'     => __( 'Versendet', 'saldofest' ),
			'not_sent' => __( 'Ausgestellt — noch nicht versendet', 'saldofest' ),
			'failed'   => __( 'Zustellung fehlgeschlagen', 'saldofest' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $f_status, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> ';
		echo '<label for="sf-inv-search" class="screen-reader-text">' . esc_html__( 'Suche', 'saldofest' ) . '</label>';
		echo '<input type="search" id="sf-inv-search" name="sf_search" placeholder="' . esc_attr__( 'Nummer oder Bestellnummer', 'saldofest' ) . '" value="' . esc_attr( $f_search ) . '" /> ';
		echo '<button class="button">' . esc_html__( 'Filtern', 'saldofest' ) . '</button>';
		// A filter with hits can be reset in one click.
		if ( '' !== $f_period || '' !== $f_search || '' !== $f_status || '' !== $f_beleg ) {
			echo ' <a href="' . esc_url( AdminPage::url( 'erechnung' ) ) . '" style="display:inline-block;padding:4px 0">' . esc_html__( 'Auswahl aufheben', 'saldofest' ) . '</a>';
		}
		echo '</form>';

		// F-E07: orders that get no invoice at all - and no retry that would issue one anyway.
		list( $blocked_orders, $blocked_gesamt ) = self::seite_und_gesamt(
			wc_get_orders(
				array(
					'limit'        => 20,
					'meta_key'     => '_saldofest_invoice_blocked', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded admin query.
					'meta_compare' => 'EXISTS',
					// The total comes with the same query.
					'paginate'     => true,
				)
			)
		);

		// ONE notice with the number and a jump, and a section with the cases below it: WordPress lifts every
		// `.notice` without `inline` to the top of the page.
		self::gruppe_kopf(
			'sf-inv-blockiert',
			'warning',
			count( $blocked_orders ),
			/* translators: %s: number of orders */
			_n( '%s Bestellung hat keine Rechnung bekommen.', '%s Bestellungen haben keine Rechnung bekommen.', max( count( $blocked_orders ), $blocked_gesamt ), 'saldofest' ),
			__( 'Ohne Rechnung geblieben', 'saldofest' ),
			$blocked_gesamt
		);
		if ( $aktiv && array() !== $blocked_orders ) {
			self::alle_erneut_formular();
		}
		foreach ( $blocked_orders as $blocked_order ) {
			// The reason may name a place ("Hilfe & Diagnose"); it is printed with the way there.
			echo '<div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #dba617;padding:12px 16px;margin-bottom:8px"><p style="margin:0 0 8px"><strong>' . wp_kses_post(
				HelpPage::weg(
					sprintf(
						/* translators: 1: order number, 2: reason */
						__( 'Für Bestellung %1$s ist keine Rechnung entstanden — %2$s', 'saldofest' ),
						(string) $blocked_order->get_order_number(),
						(string) $blocked_order->get_meta( '_saldofest_invoice_blocked' )
					)
				)
			) . '</strong></p>';
			// The F-E07 sentence belongs to its own reason, not under every block.
			if ( 'F-E07' === (string) $blocked_order->get_meta( '_saldofest_invoice_blocked_code' ) ) {
				echo '<p>' . esc_html( Issuer::not_billable_sentence() ) . '</p>';
			} else {
				// Whether a number was used and whether the customer got something - both no.
				echo '<p>' . esc_html__( 'Es wurde keine Rechnungsnummer verbraucht und nichts an Ihre Kundschaft gesendet. Die Bestellung bleibt unverändert.', 'saldofest' ) . '</p>';
			}
			echo '<p>';
			// A retry only where it can help: never for an order that cannot be billed (F-E07).
			if ( ! $aktiv ) {
				// Switched off, a retry would issue nothing and be refused.
				echo esc_html( self::erneut_erst_wenn_an_satz() ) . ' ';
			} elseif ( Issuer::FREMDWAEHRUNG === (string) $blocked_order->get_meta( '_saldofest_invoice_blocked_code' ) ) {
				// Another currency fails the same way every time: no retry, but "settled elsewhere".
				$extern = wp_nonce_url(
					admin_url( 'admin-post.php?action=saldofest_inv_extern&order=' . $blocked_order->get_id() ),
					'saldofest_inv_extern_' . $blocked_order->get_id()
				);
				echo '<a class="button" href="' . esc_url( $extern ) . '">' . esc_html__( 'Außerhalb abgerechnet', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $blocked_order ) ) . '</span></a> ';
			} elseif ( 'F-E07' !== (string) $blocked_order->get_meta( '_saldofest_invoice_blocked_code' ) ) {
				$blocked_retry = wp_nonce_url(
					admin_url( 'admin-post.php?action=saldofest_inv_retry&order=' . $blocked_order->get_id() ),
					'saldofest_inv_retry_' . $blocked_order->get_id()
				);
				echo '<a class="button button-primary" href="' . esc_url( $blocked_retry ) . '">' . esc_html__( 'Erneut versuchen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $blocked_order ) ) . '</span></a> ';
			}
			echo '<a class="button" href="' . esc_url( \Saldofest\Admin\OrderLinks::edit_url( $blocked_order->get_id() ) ) . '">' . esc_html__( 'Bestellung öffnen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $blocked_order ) ) . '</span></a></p></div>';
		}
		self::gruppe_zu( count( $blocked_orders ) );

		// The refund notice. Asked is the order, not the invoice list - one pass through all invoices with their
		// orders is exactly the cost this screen cannot carry.
		list( $erstattet_geladen, $erstattet_gesamt ) = self::seite_und_gesamt(
			wc_get_orders(
				array(
					'limit'        => 20,
					'meta_key'     => RefundNotice::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded admin query.
					'meta_compare' => 'EXISTS',
					'paginate'     => true,
				)
			)
		);
		// Read against the order: a deleted or rolled-back refund leaves no notice with an old amount.
		$erstattet_geladen = array_values( array_filter( $erstattet_geladen, array( RefundNotice::class, 'nachziehen' ) ) );
		// Counted are the entries that appear - not those skipped below.
		$refunded = array();
		foreach ( $erstattet_geladen as $refunded_order ) {
			$in_force = InvoicesRepo::in_force( InvoicesRepo::for_order( $refunded_order->get_id() ) );
			if ( null !== $in_force ) {
				$refunded[] = array( $refunded_order, $in_force );
			}
		}
		$erstattet_gesamt = $erstattet_gesamt > count( $erstattet_geladen ) ? $erstattet_gesamt : 0;
		self::gruppe_kopf(
			'sf-inv-erstattet',
			'info',
			count( $refunded ),
			/* translators: %s: number of orders */
			_n( '%s erstattete oder stornierte Bestellung wartet auf Ihre Entscheidung.', '%s erstattete oder stornierte Bestellungen warten auf Ihre Entscheidung.', max( count( $refunded ), $erstattet_gesamt ), 'saldofest' ),
			__( 'Erstattet oder storniert, Rechnung noch in Kraft', 'saldofest' ),
			$erstattet_gesamt
		);
		foreach ( $refunded as list( $refunded_order, $in_force ) ) {
			echo '<div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #72aee6;padding:12px 16px;margin-bottom:8px"><p style="margin:0 0 8px"><strong>' . esc_html(
				RefundNotice::sentence(
					(string) $refunded_order->get_order_number(),
					(int) $refunded_order->get_meta( RefundNotice::META ),
					(string) $refunded_order->get_status()
				)
			) . '</strong></p>';
			// The question about the storno stands in the detail view, not in a script.
			$cancel = self::frage_url( (int) $in_force['id'], 'storno' );
			echo '<p><a class="button button-primary" href="' . esc_url( $cancel ) . '">' . esc_html__( 'Stornorechnung ausstellen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $refunded_order ) ) . '</span></a> ';
			echo '<a class="button" href="' . esc_url( \Saldofest\Admin\OrderLinks::edit_url( $refunded_order->get_id() ) ) . '">' . esc_html__( 'Bestellung öffnen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $refunded_order ) ) . '</span></a> ';
			// Not every refund corrects an invoice; the notice can be closed without a storno.
			$schliessen = wp_nonce_url(
				admin_url( 'admin-post.php?action=saldofest_inv_hint_dismiss&order=' . $refunded_order->get_id() ),
				'saldofest_inv_hint_dismiss_' . $refunded_order->get_id()
			);
			echo '<a class="button" href="' . esc_url( $schliessen ) . '">' . esc_html__( 'Hinweis schließen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $refunded_order ) ) . '</span></a></p></div>';
		}
		self::gruppe_zu( count( $refunded ) );

		// Invoices in force whose order is in the trash or deleted: the invoice is valid, the booking is missing.
		$ohne_bestellung = RefundNotice::ohne_bestellung();
		self::gruppe_kopf(
			'sf-inv-ohne-bestellung',
			'warning',
			count( $ohne_bestellung ),
			/* translators: %s: number of invoices */
			_n( '%s Rechnung gilt weiter, obwohl ihre Bestellung entfernt wurde.', '%s Rechnungen gelten weiter, obwohl ihre Bestellungen entfernt wurden.', count( $ohne_bestellung ), 'saldofest' ),
			__( 'Rechnung in Kraft, Bestellung entfernt', 'saldofest' )
		);
		foreach ( $ohne_bestellung as $invoice_id => $eintrag ) {
			echo '<div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #dba617;padding:12px 16px;margin-bottom:8px"><p style="margin:0 0 8px"><strong>'
				. esc_html( RefundNotice::ohne_bestellung_satz( (string) $eintrag['number'], (string) $eintrag['order_number'], ! wc_get_order( (int) $eintrag['order'] ) instanceof \WC_Order ) )
				. '</strong></p>';
			echo '<p><a class="button button-primary" href="' . esc_url( self::frage_url( (int) $invoice_id, 'storno' ) ) . '">' . esc_html__( 'Stornorechnung ausstellen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_rechnung( (string) $eintrag['number'] ) ) . '</span></a></p></div>';
		}
		self::gruppe_zu( count( $ohne_bestellung ) );

		// Which document shows something other than its embedded XML.
		list( $zeichen_geladen, $zeichen_gesamt ) = self::seite_und_gesamt(
			wc_get_orders(
				array(
					'limit'        => 20,
					'meta_key'     => CharacterNotice::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded admin query.
					'meta_compare' => 'EXISTS',
					'paginate'     => true,
				)
			)
		);
		// Counted is what appears: invoices that are cancelled are skipped below.
		$unmappable = array();
		foreach ( $zeichen_geladen as $unmappable_order ) {
			$in_force = InvoicesRepo::in_force( InvoicesRepo::for_order( $unmappable_order->get_id() ) );
			if ( null !== $in_force ) {
				$unmappable[] = array( $unmappable_order, $in_force );
			}
		}
		$zeichen_gesamt = $zeichen_gesamt > count( $zeichen_geladen ) ? $zeichen_gesamt : 0;
		self::gruppe_kopf(
			'sf-inv-zeichen',
			'info',
			count( $unmappable ),
			/* translators: %s: number of invoices */
			_n( 'Auf %s Rechnung steht sichtbar etwas anderes als im eingebetteten Datensatz.', 'Auf %s Rechnungen steht sichtbar etwas anderes als im eingebetteten Datensatz.', max( count( $unmappable ), $zeichen_gesamt ), 'saldofest' ),
			__( 'Zeichen, die das Blatt nicht tragen konnte', 'saldofest' ),
			$zeichen_gesamt
		);
		foreach ( $unmappable as list( $unmappable_order, $in_force ) ) {
			echo '<div style="background:#fff;border:1px solid #dcdcde;border-left:4px solid #72aee6;padding:12px 16px;margin-bottom:8px"><p style="margin:0 0 8px">' . esc_html(
				CharacterNotice::sentence(
					(string) $in_force['number'],
					CharacterNotice::characters( $unmappable_order ),
					CharacterNotice::transliterated( $unmappable_order )
				)
			) . '</p>';
			// No new invoice can clear this notice, and nothing can be done about the similar letter: whoever read
			// it acknowledges it.
			$kenntnis = wp_nonce_url(
				admin_url( 'admin-post.php?action=saldofest_inv_zeichen_ok&order=' . $unmappable_order->get_id() ),
				'saldofest_inv_zeichen_ok_' . $unmappable_order->get_id()
			);
			echo '<p style="margin:0"><a class="button" href="' . esc_url( \Saldofest\Admin\OrderLinks::edit_url( $unmappable_order->get_id() ) ) . '">' . esc_html__( 'Bestellung öffnen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $unmappable_order ) ) . '</span></a> ';
			echo '<a class="button" href="' . esc_url( $kenntnis ) . '">' . esc_html__( 'Zur Kenntnis genommen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $unmappable_order ) ) . '</span></a></p></div>';
		}
		self::gruppe_zu( count( $unmappable ) );

		// The filters run in the query, and the list is paged.
		$filter = array(
			'period' => $f_period,
			'search' => $f_search,
			'status' => $f_status,
			'beleg'  => $f_beleg,
		);
		$total  = InvoicesRepo::count_matching( $filter );
		$pages  = max( 1, (int) ceil( $total / self::PAGE_SIZE ) );
		$page   = isset( $_GET['sf_page'] ) ? max( 1, absint( wp_unslash( $_GET['sf_page'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		$page   = min( $page, $pages );
		$rows   = InvoicesRepo::query( $filter, self::PAGE_SIZE, ( $page - 1 ) * self::PAGE_SIZE );

		// The list may be empty while orders fail the check or the search finds nothing - the sections below and
		// the sentence for an empty list follow in every case.
		// The archive check: every drawn number present, every file still hashing to what was recorded. It runs
		// before the empty list - after a restored database the list is empty and the archive full, and the
		// warning that the counter would issue a number twice belongs exactly there.
		$integrity = \Saldofest\Invoice\ArchiveIntegrity::check();
		$warning   = \Saldofest\Invoice\ArchiveIntegrity::sentence( $integrity );
		if ( null !== $warning ) {
			echo '<p class="notice notice-error" style="padding:8px 12px">' . esc_html( $warning ) . '</p>';
		}
		if ( array() === $rows ) {
			$gefiltert = '' !== $f_period || '' !== $f_search || '' !== $f_status;
			echo '<div class="card" style="max-width:640px;padding:24px"><p>';
			if ( $gefiltert ) {
				echo esc_html__( 'Zu dieser Auswahl gibt es keine Rechnung.', 'saldofest' ) . ' ';
				echo '<a href="' . esc_url( AdminPage::url( 'erechnung' ) ) . '">'
					. esc_html__( 'Auswahl aufheben', 'saldofest' ) . '</a>';
			} else {
				// The empty list names the way that is open with the chosen trigger - with "manual only" no order
				// issues an invoice by itself.
				echo esc_html( self::leerer_satz( (string) $settings['issue_trigger'], $preview ) );
			}
			echo '</p></div>';
			// The form lives in its own sub-tab; the navigation above and every card of the failed checks lead there.
			self::render_drafts( $aktiv );
			return;
		}

		// Which invoices a storno withdraws comes from one rule, read from the whole stock of their orders - a
		// storno on another page, in another month or outside the search counts too.
		$cancelled = self::stornostand( $rows, 1 === $page && '' === $f_period && '' === $f_search && '' === $f_status );

		// The daily check rolls through the whole archive and says so once a round needs more than one run - a
		// check that sees a part must not look like a complete one.
		$coverage = $integrity['coverage'];
		// "Never ran" is not "intact": the tab names the last run, and a check that is overdue as a warning.
		if ( $coverage['at'] > 0 ) {
			// And every run before it, as a file.
			printf(
				'<p class="description">%s <a href="%s">%s</a></p>',
				esc_html(
					sprintf(
						/* translators: %s: date and time of the last check */
						__( 'Die Dateien des Rechnungsarchivs wurden zuletzt am %s gegen ihre Prüfsummen geprüft.', 'saldofest' ),
						\Saldofest\Format::zeitpunkt_de( $coverage['at'] )
					)
				),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_inv_pruefbuch' ), 'saldofest_inv_pruefbuch' ) ),
				esc_html__( 'Prüfbuch aller Läufe herunterladen (CSV)', 'saldofest' )
			);
		} elseif ( \Saldofest\Invoice\ArchiveIntegrity::ungeprueft( $integrity, $integrity['documents'] > 0 ? InvoicesRepo::aeltester_beleg() : null, time() ) ) {
			echo '<p class="notice notice-warning" style="padding:8px 12px">' . esc_html( \Saldofest\Invoice\ArchiveIntegrity::ungeprueft_satz() ) . '</p>';
		}
		if ( $coverage['rounds'] > 1 ) {
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: number of documents, 2: number of daily runs */
						__( 'Die tägliche Prüfung der Dateien geht rollierend durch das Archiv: %1$s Belege, eine vollständige Runde dauert %2$s Tage.', 'saldofest' ),
						Format::count( (int) $coverage['total'] ),
						Format::count( (int) $coverage['rounds'] )
					)
				)
			);
		}

		$zeigt_format = self::zeigt_format_spalte( $settings, $rows );
		$kopfzeilen   = array( __( 'Nummer', 'saldofest' ), __( 'Datum', 'saldofest' ), __( 'Bestellung', 'saldofest' ), __( 'Empfänger', 'saldofest' ), __( 'Betrag', 'saldofest' ) );
		if ( $zeigt_format ) {
			$kopfzeilen[] = __( 'Format', 'saldofest' );
		}
		$kopfzeilen[] = __( 'Status', 'saldofest' );
		$kopfzeilen[] = __( 'Aktionen', 'saldofest' );
		// On a phone the list becomes one block per invoice, each value with its column name (sf-stapel).
		echo '<table class="widefat striped sf-stapel"><thead><tr>';
		foreach ( $kopfzeilen as $head ) {
			// The head of the amount column is aligned like its numbers.
			echo '<th scope="col"' . ( __( 'Betrag', 'saldofest' ) === $head ? ' class="sf-zahl"' : '' ) . '>' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		/*
		 * Every row needs its order for the order number and the recipient, and one page holds up to 50.
		 * Loading them one by one is an N+1 (measured: 600 queries and 266 ms for 200 rows, against 5 queries and
		 * 59 ms batched). The batch read is `OrderSnapshots::load_existing()` (`post__in`, honoured by both
		 * storages, capped at the number of ids asked for). `wc_get_orders( array( 'include' => $ids ) )` is no
		 * alternative: on HPOS it ignored the filter and returned every order of the shop.
		 */
		$order_ids = array_values(
			array_unique( array_map( static fn( array $r ): int => (int) $r['woo_order_id'], $rows ) )
		);
		$orders    = array();
		if ( array() !== $order_ids ) {
			// The order factory throws for an order that no longer exists with the legacy storage (its
			// `$skip_invalid` does not help there), so one deleted order would end the whole tab. `load_existing()`
			// asks `wc_get_orders()` with `post__in` and returns only what exists; the row below then falls back to
			// the stored order id.
			foreach ( \Saldofest\Export\OrderSnapshots::load_existing( 'shop_order', $order_ids ) as $loaded ) {
				if ( $loaded instanceof \WC_Order ) {
					$orders[ $loaded->get_id() ] = $loaded;
				}
			}
		}

		foreach ( $rows as $row ) {
			// The fallback covers a deleted order: the invoice row survives
			// it (that is the point of the archive), and the table then
			// shows the stored order id instead of the order number.
			$order = $orders[ (int) $row['woo_order_id'] ] ?? wc_get_order( (int) $row['woo_order_id'] );
			echo '<tr>';
			// The number leads into the invoice, like the order number in the WooCommerce list.
			echo '<td data-label="' . esc_attr__( 'Nummer', 'saldofest' ) . '"><strong><a href="' . esc_url( AdminPage::url( 'erechnung', array( 'sf_invoice' => (int) $row['id'] ) ) ) . '">' . esc_html( (string) $row['number'] ) . '</a></strong>';
			if ( InvoicesRepo::TYPE_CANCELLATION === $row['type'] ) {
				echo ' <span style="color:#996800">(' . esc_html__( 'Storno', 'saldofest' ) . ')</span>';
			}
			echo '</td>';
			echo '<td data-label="' . esc_attr__( 'Datum', 'saldofest' ) . '">' . esc_html( Format::date_de( (string) $row['issue_date'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Bestellung', 'saldofest' ) . '">' . esc_html( $order instanceof \WC_Order ? (string) $order->get_order_number() : (string) $row['woo_order_id'] ) . '</td>';
			echo '<td data-label="' . esc_attr__( 'Empfänger', 'saldofest' ) . '">' . esc_html( self::recipient( $order ) ) . '</td>';
			echo '<td class="sf-zahl" data-label="' . esc_attr__( 'Betrag', 'saldofest' ) . '">' . esc_html( self::signed_amount( $row ) ) . '</td>';
			if ( $zeigt_format ) {
				echo '<td data-label="' . esc_attr__( 'Format', 'saldofest' ) . '">' . esc_html( InvoicesRepo::FORMAT_XRECHNUNG === $row['format'] ? 'XRechnung' : 'ZUGFeRD' ) . '</td>';
			}
			echo '<td data-label="' . esc_attr__( 'Status', 'saldofest' ) . '">' . esc_html( self::status_label( $row, isset( $cancelled[ (int) $row['id'] ] ) ) ) . '</td>';
			echo '<td>' . wp_kses_post( self::actions( $row, isset( $cancelled[ (int) $row['id'] ] ) ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		self::render_pager( $page, $pages, $total, $filter );
		self::ausgangsbuch_links( $filter );
		self::render_drafts( $aktiv );
	}

	/**
	 * The sub-tabs of the active invoice tab, as WordPress draws sub-views (`subsubsub`).
	 *
	 * @param string $ansicht The open sub-tab: '' for the list, ANGABEN for the invoice details.
	 */
	private static function unterreiter( string $ansicht ): void {
		$eintraege = array(
			''            => array( __( 'Rechnungen', 'saldofest' ), AdminPage::url( 'erechnung' ) ),
			self::ANGABEN => array( __( 'Rechnungsangaben', 'saldofest' ), self::angaben_url() ),
		);
		echo '<nav class="sf-unterreiter" aria-label="' . esc_attr__( 'Bereich E-Rechnung', 'saldofest' ) . '"><ul class="subsubsub">';
		$teile = array();
		foreach ( $eintraege as $schluessel => list( $wort, $ziel ) ) {
			$teile[] = '<li><a href="' . esc_url( $ziel ) . '"' . ( $schluessel === $ansicht ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $wort ) . '</a>';
		}
		echo wp_kses_post( implode( ' |</li>', $teile ) ) . '</li></ul></nav><br class="clear" />';
	}

	/**
	 * The address of the sub-tab with the invoice details, optionally at one field and with further query values -
	 * the one way every link, redirect and checklist entry reaches the form, so parameter and anchor cannot drift
	 * apart between them.
	 *
	 * @param string                $anker Id of the field to jump to; empty: the heading of the form.
	 * @param array<string, string> $args  Further query values, e.g. the result flag after saving.
	 */
	public static function angaben_url( string $anker = '', array $args = array() ): string {
		return admin_url( self::angaben_pfad( $anker, $args ) );
	}

	/**
	 * The same address relative to `wp-admin/`, as a checklist link carries it (`FixTargets::einvoice_url()`).
	 *
	 * @param string                $anker Id of the field to jump to; empty: the heading of the form.
	 * @param array<string, string> $args  Further query values.
	 */
	public static function angaben_pfad( string $anker = '', array $args = array() ): string {
		return AdminPage::pfad( 'erechnung', array( 'sf_ansicht' => self::ANGABEN ) + $args ) . '#' . ( '' !== $anker ? $anker : self::ANGABEN_ANKER );
	}

	/**
	 * The address of the invoice list relative to `wp-admin/`, with its filters - e.g. one invoice number in the search
	 * (`sf_search`), so a checklist entry about one invoice lands on its row with the storno action (G47).
	 *
	 * @param array<string, string> $args Filter values of the list.
	 */
	public static function rechnungen_pfad( array $args = array() ): string {
		return AdminPage::pfad( 'erechnung', $args );
	}

	/**
	 * Orders the runtime check refused (F-E01): ONE notice above the list, the cases in a section below it.
	 * The German sentences stay on screen; the schema validator's line folds away under "Technische
	 * Einzelheiten".
	 *
	 * @param bool $aktiv Whether invoicing is switched on - switched off, nobody offers "Erneut versuchen".
	 */
	private static function render_drafts( bool $aktiv = true ): void {
		list( $draft_orders, $gesamt ) = self::seite_und_gesamt(
			wc_get_orders(
				array(
					'limit'        => 20,
					'meta_key'     => '_saldofest_invoice_findings', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded admin query.
					'meta_compare' => 'EXISTS',
				// The total comes with the same query.
					'paginate'     => true,
				)
			)
		);
		if ( array() === $draft_orders ) {
			return;
		}
		echo '<div class="notice notice-error inline"><p><strong>' . esc_html( self::draft_headline( count( $draft_orders ), $gesamt ) ) . '</strong> ';
		echo '<a href="#sf-inv-drafts">' . esc_html__( 'Zur Liste der betroffenen Bestellungen', 'saldofest' ) . '</a></p></div>';
		echo '<section id="sf-inv-drafts" style="margin-top:24px">';
		// Like the other groups: with many cases the cards fold into one disclosure.
		$zugeklappt = count( $draft_orders ) > self::GRUPPE_OFFEN_BIS;
		echo $zugeklappt ? '<details class="sf-gruppe"><summary>' : '';
		echo '<h2>' . esc_html__( 'Prüfung fehlgeschlagen', 'saldofest' ) . '</h2>';
		echo $zugeklappt ? '</summary>' : '';
		echo '<p>' . esc_html__( 'Für diese Bestellungen wurde keine Rechnung ausgestellt und keine Nummer verbraucht. Beheben Sie die genannten Punkte und versuchen Sie es erneut.', 'saldofest' ) . '</p>';
		if ( $aktiv ) {
			// After fixing a cause in the invoice details, often all of them failed - one button retries all.
			self::alle_erneut_formular();
		}
		foreach ( $draft_orders as $draft_order ) {
			$findings = json_decode( (string) $draft_order->get_meta( '_saldofest_invoice_findings' ), true );
			$summary  = self::draft_summary( (array) $findings );
			// A failed storno keeps its findings under the same key as a failed invoice. The order then HAS an
			// invoice: it gets "issue the storno again", not "no invoice" and a retry of the invoice.
			$in_kraft = InvoicesRepo::in_force( InvoicesRepo::for_order( $draft_order->get_id() ) );
			echo '<div style="background:#fff;border:1px solid #dcdcde;padding:12px 16px;margin-bottom:8px">';
			echo '<p style="margin:0 0 8px"><strong>' . esc_html(
				null === $in_kraft
					? sprintf(
						/* translators: %s: order number */
						__( 'Bestellung %s', 'saldofest' ),
						(string) $draft_order->get_order_number()
					)
					: sprintf(
						/* translators: 1: order number, 2: invoice number */
						__( 'Bestellung %1$s — die Stornorechnung zu Rechnung %2$s ist nicht entstanden; die Rechnung gilt weiter.', 'saldofest' ),
						(string) $draft_order->get_order_number(),
						(string) $in_kraft['number']
					)
			) . '</strong></p>';
			// Two groups, each with its heading: what to fix in the order, what to fix in the invoice details.
			self::draft_group( $summary['plain'], __( 'In der Bestellung zu beheben:', 'saldofest' ) );
			self::draft_group( $summary['settings'], __( 'In Ihren Rechnungsangaben zu beheben:', 'saldofest' ) );
			if ( array() !== $summary['technical'] ) {
				echo '<details style="margin-bottom:8px"><summary>' . esc_html__( 'Technische Einzelheiten (Schemaprüfung)', 'saldofest' ) . '</summary>';
				echo '<ul style="list-style:disc;margin:8px 0 0 20px;font-family:monospace;font-size:12px">';
				foreach ( $summary['technical'] as $line ) {
					echo '<li>' . esc_html( $line ) . '</li>';
				}
				echo '</ul></details>';
			}
			echo '<p style="margin:0">';
			if ( null !== $in_kraft ) {
				echo '<a class="button" href="' . esc_url( self::frage_url( (int) $in_kraft['id'], 'storno' ) ) . '">' . esc_html__( 'Stornorechnung erneut ausstellen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $draft_order ) ) . '</span></a> ';
			} elseif ( $aktiv ) {
				$retry = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_inv_retry&order=' . $draft_order->get_id() ), 'saldofest_inv_retry_' . $draft_order->get_id() );
				echo '<a class="button" href="' . esc_url( $retry ) . '">' . esc_html__( 'Erneut versuchen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $draft_order ) ) . '</span></a> ';
			} else {
				// Switched off, a retry would be refused.
				echo esc_html( self::erneut_erst_wenn_an_satz() ) . ' ';
			}
			// The button to the order stays while there is something to do there - and also when both lists are
			// empty: a card without any way out would be a dead end.
			if ( array() !== $summary['plain'] || array() === $summary['settings'] ) {
				echo '<a class="button" href="' . esc_url( \Saldofest\Admin\OrderLinks::edit_url( $draft_order->get_id() ) ) . '">' . esc_html__( 'Bestellung öffnen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( self::fall_bestellung( $draft_order ) ) . '</span></a> ';
			}
			if ( array() !== $summary['settings'] ) {
				echo '<a class="button" href="' . esc_url( self::angaben_url() ) . '">' . esc_html__( 'Rechnungsangaben öffnen', 'saldofest' ) . '</a>';
			}
			echo '</p></div>';
		}
		echo $zugeklappt ? '</details></section>' : '</section>';
	}

	/**
	 * Which order a button of a case card belongs to, as hidden text for screen readers. Every card carries the same
	 * buttons; in a screen reader's list of links "Erneut versuchen" or "Bestellung öffnen" stood once per card, each
	 * time with another target and no way to tell them apart.
	 *
	 * @param \WC_Order $order The order of the card.
	 */
	private static function fall_bestellung( \WC_Order $order ): string {
		return sprintf(
			/* translators: %s: order number */
			__( 'Bestellung %s', 'saldofest' ),
			(string) $order->get_order_number()
		);
	}

	/**
	 * The same for a card about an invoice whose order is gone.
	 *
	 * @param string $nummer The invoice number.
	 */
	private static function fall_rechnung( string $nummer ): string {
		return sprintf(
			/* translators: %s: invoice number */
			__( 'Rechnung %s', 'saldofest' ),
			$nummer
		);
	}

	/**
	 * One button for all: "Alle erneut versuchen". A POST with a nonce; the invoices are issued in the
	 * background (`RetryQueue::schedule_cold()`), not in this request.
	 */
	private static function alle_erneut_formular(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 12px">';
		wp_nonce_field( 'saldofest_inv_retry_all' );
		echo '<input type="hidden" name="action" value="saldofest_inv_retry_all" />';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Alle erneut versuchen', 'saldofest' ) . '</button> ';
		echo '<span class="description">' . esc_html__( 'Nachdem Sie die Ursache behoben haben: Saldofest versucht jede betroffene Bestellung in den nächsten Minuten noch einmal.', 'saldofest' ) . '</span>';
		FormRender::submit_guard( __( 'Wird eingeplant …', 'saldofest' ) );
		echo '</form>';
	}

	/**
	 * Eine Gruppe der Befundliste: Zwischenzeile und Punkte, oder nichts.
	 *
	 * @param array<int, string> $lines    Die Sätze dieser Gruppe.
	 * @param string             $headline Die Zwischenzeile darüber.
	 */
	private static function draft_group( array $lines, string $headline ): void {
		if ( array() === $lines ) {
			return;
		}
		echo '<p style="margin:0 0 4px"><strong>' . esc_html( $headline ) . '</strong></p>';
		echo '<ul style="list-style:disc;margin:0 0 8px 20px">';
		foreach ( $lines as $line ) {
			// Befund R-090: Der F-E02-Satz endet auf „…senden Sie uns bitte
			// die Diagnosedatei aus Hilfe & Diagnose." Er steht in der Meta
			// der Bestellung und kam hier als flacher Text heraus.
			echo '<li>' . wp_kses_post( HelpPage::weg( $line ) ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * The one sentence above the tab when runtime checks refused orders
	 * ([579], O-1-039): how many, and what did NOT happen.
	 *
	 * Paket 4 (LGP-1007-018, LGP-5152-020): mit der Gesamtzahl - die Liste darunter zeigt hoechstens 20.
	 *
	 * @param int $count  Orders shown below.
	 * @param int $gesamt Orders with a findings report in total; 0 = as many as shown.
	 */
	public static function draft_headline( int $count, int $gesamt = 0 ): string {
		$alle = max( $count, $gesamt );
		if ( 1 === $alle ) {
			return __( '1 Bestellung hat die Rechnungsprüfung nicht bestanden — es wurde keine Rechnung ausgestellt und keine Nummer verbraucht.', 'saldofest' );
		}
		return trim(
			sprintf(
				/* translators: %s: number of orders */
				__( '%s Bestellungen haben die Rechnungsprüfung nicht bestanden — es wurde keine Rechnung ausgestellt und keine Nummer verbraucht.', 'saldofest' ),
				Format::count( $alle )
			) . ' ' . self::kappung_satz( $count, $gesamt )
		);
	}

	/**
	 * Splits a findings report into what a merchant reads and what a
	 * support case needs ([579], O-1-040).
	 *
	 * The schema validator speaks XML ("Element '{urn:un:unece:…}Buyer…':
	 * This element is not expected."); the content checks speak German
	 * ("Der Name des Rechnungsempfängers fehlt."). On the screen come the
	 * German sentences; the schema lines fold away under "Technische
	 * Einzelheiten". A report that consists of schema lines only still gets
	 * one German sentence, so nobody reads XML as the first line.
	 *
	 * BEFUND P-5-005, die dritte Gruppe: `plain` hiess bis zum 21.09.2026
	 * "alles, was ein Haendler liest" - und darin lagen sechzehn Befunde, die
	 * in KEINER Bestellung stehen, sondern in den Einstellungen zur
	 * E-Rechnung. Der Satz ueber der Liste schickte ihn trotzdem in die
	 * Bestellung, und der einzige Knopf darunter auch. Die Auskunft war die
	 * ganze Zeit da: Jeder Befund traegt ein `field`, und `issuer.street` ist
	 * etwas anderes als `buyer.street`. Sie wurde hier weggeworfen.
	 *
	 * `plain` sind jetzt die Punkte der BESTELLUNG, `settings` die Punkte der
	 * eigenen Rechnungsangaben. Ein Befund ohne `field` bleibt bei der
	 * Bestellung: Das ist die Gruppe, die den Knopf ohnehin bekommt.
	 *
	 * @param array<int, array<string, mixed>> $findings Stored findings.
	 * @return array{plain: array<int, string>, settings: array<int, string>, technical: array<int, string>}
	 */
	public static function draft_summary( array $findings ): array {
		$plain     = array();
		$settings  = array();
		$technical = array();
		foreach ( $findings as $finding ) {
			$message = trim( (string) ( $finding['message'] ?? '' ) );
			if ( '' === $message ) {
				continue;
			}
			$is_schema = 'xsd' === ( $finding['code'] ?? '' )
				|| 0 === strpos( $message, 'Schemaprüfung:' )
				|| false !== strpos( $message, 'urn:' )
				|| false !== strpos( $message, 'This element' );
			if ( $is_schema ) {
				$technical[] = $message;
				continue;
			}
			// P-10-039: `number` gehoert zu den Rechnungsangaben - dort steht
			// das Nummernkreis-Muster, und der Satz selbst schickt dorthin.
			$feld = (string) ( $finding['field'] ?? '' );
			if ( 0 === strpos( $feld, 'issuer.' ) || 'number' === $feld ) {
				$settings[] = $message;
				continue;
			}
			$plain[] = $message;
		}
		if ( array() === $plain && array() === $settings && array() !== $technical ) {
			$plain[] = __( 'Die Rechnungsdaten entsprechen nicht dem Schema der E-Rechnung. Es wurde keine Rechnungsnummer verbraucht und nichts an Ihre Kundschaft gesendet; die Bestellung bleibt unverändert. Die technischen Einzelheiten stehen unten — senden Sie sie uns, dann sehen wir sie uns an.', 'saldofest' );
		}
		return array(
			'plain'     => array_values( array_unique( $plain ) ),
			'settings'  => array_values( array_unique( $settings ) ),
			'technical' => array_values( array_unique( $technical ) ),
		);
	}

	/**
	 * Page count, the total, and the way through the pages (Befund 6-21).
	 *
	 * Paket 4 (LGP-0232-028): Hier standen nur „← Neuere“ und „Ältere →“. Bei 1.000 Rechnungen im Monat war eine
	 * Rechnung vom Vorjahr Dutzende Klicks entfernt - „Seite 1 von 600“ stand da, anwaehlen liess sich keine. Jetzt wie
	 * in den WordPress-Listen: erste und letzte Seite, und ein Feld fuer die Seitenzahl.
	 *
	 * @param int                   $page   Current page, 1-based.
	 * @param int                   $pages  Total pages.
	 * @param int                   $total  Total matching rows.
	 * @param array<string, string> $filter Active filter, kept in the links.
	 */
	private static function render_pager( int $page, int $pages, int $total, array $filter ): void {
		$args = self::filter_args( $filter );
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" style="margin-top:12px;display:flex;flex-wrap:wrap;align-items:center;gap:4px 8px">';
		echo '<input type="hidden" name="page" value="saldofest" /><input type="hidden" name="tab" value="erechnung" />';
		foreach ( $args as $name => $wert ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $wert ) . '" />';
		}
		echo '<span>' . esc_html(
			sprintf(
				/* translators: 1: number of invoices, 2: current page, 3: total pages */
				_n( '%1$s Rechnung — Seite %2$d von %3$d', '%1$s Rechnungen — Seite %2$d von %3$d', $total, 'saldofest' ),
				\Saldofest\Format::count( $total ),
				$page,
				$pages
			)
		) . '</span>';
		$link = static function ( int $target, string $label ) use ( $args ): void {
			echo '<a href="' . esc_url( AdminPage::url( 'erechnung', $args + array( 'sf_page' => (string) $target ) ) ) . '" style="display:inline-block;padding:4px 2px">' . esc_html( $label ) . '</a>';
		};
		if ( $page > 1 ) {
			$link( 1, __( '« Erste', 'saldofest' ) );
			$link( $page - 1, __( '← Neuere', 'saldofest' ) );
		}
		if ( $pages > 1 ) {
			echo '<label for="sf-inv-seite">' . esc_html__( 'Gehe zu Seite', 'saldofest' ) . '</label>';
			echo '<input type="number" id="sf-inv-seite" name="sf_page" min="1" max="' . esc_attr( (string) $pages ) . '" value="' . esc_attr( (string) $page ) . '" style="width:5em" />';
			echo '<button class="button">' . esc_html__( 'Anzeigen', 'saldofest' ) . '</button>';
		}
		if ( $page < $pages ) {
			$link( $page + 1, __( 'Ältere →', 'saldofest' ) );
			$link( $pages, __( 'Letzte »', 'saldofest' ) );
		}
		echo '</form>';
	}

	/**
	 * Die Abfragewerte eines Filters, ohne leere (Paket 4, LGP-0232-028).
	 *
	 * @param array<string, string> $filter Der Filter.
	 * @return array<string, string>
	 */
	private static function filter_args( array $filter ): array {
		return array_filter(
			array(
				'sf_period' => (string) ( $filter['period'] ?? '' ),
				'sf_search' => (string) ( $filter['search'] ?? '' ),
				'sf_status' => (string) ( $filter['status'] ?? '' ),
				'sf_beleg'  => (string) ( $filter['beleg'] ?? '' ),
			),
			static fn( string $value ): bool => '' !== $value
		);
	}

	/**
	 * Die Auswahl der Belegart (Paket 4, LGP-0418-013).
	 *
	 * @return array<string, string>
	 */
	public static function belegarten(): array {
		return array(
			''          => __( 'Alle Belege', 'saldofest' ),
			'gueltig'   => __( 'Gültige Rechnungen', 'saldofest' ),
			'storniert' => __( 'Stornierte Rechnungen', 'saldofest' ),
			'storno'    => __( 'Stornorechnungen', 'saldofest' ),
		);
	}

	/**
	 * Das Rechnungsausgangsbuch zur Auswahl: die Liste als CSV, die Dateien eines Monats als ZIP (Paket 4,
	 * LGP-0295-012).
	 *
	 * Herausnehmen liess sich jede Rechnung nur einzeln. Fuer die Frage jeder Kanzlei („sind alle Nummern gebucht?“) und
	 * fuer eine Betriebspruefung (§ 147 Abs. 6 AO) blieb der Weg ueber FTP und Datenbank.
	 *
	 * @param array<string, string> $filter Der Filter der Liste.
	 */
	private static function ausgangsbuch_links( array $filter ): void {
		$args = self::filter_args( $filter );
		$csv  = wp_nonce_url( add_query_arg( $args + array( 'art' => 'csv' ), admin_url( 'admin-post.php?action=saldofest_inv_ausgangsbuch' ) ), 'saldofest_inv_ausgangsbuch' );
		echo '<p style="margin-top:8px">' . esc_html__( 'Rechnungsausgangsbuch zu dieser Auswahl:', 'saldofest' ) . ' ';
		echo '<a href="' . esc_url( $csv ) . '">' . esc_html__( 'Liste als CSV', 'saldofest' ) . '</a>';
		if ( isset( $args['sf_period'] ) ) {
			$zip = wp_nonce_url( add_query_arg( $args + array( 'art' => 'zip' ), admin_url( 'admin-post.php?action=saldofest_inv_ausgangsbuch' ) ), 'saldofest_inv_ausgangsbuch' );
			echo ' · <a href="' . esc_url( $zip ) . '">' . esc_html__( 'PDF- und XML-Dateien als ZIP', 'saldofest' ) . '</a>';
		} else {
			echo ' · <span class="description">' . esc_html__( 'Die Dateien als ZIP gibt es je Monat — wählen Sie oben einen.', 'saldofest' ) . '</span>';
		}
		echo '</p>';
		// Paket 4 (LGP-0421-008): das ganze Archiv eines Jahres - fuer die Aufbewahrung ausserhalb des Shops.
		$jahre = array_values( array_unique( array_map( static fn( string $p ): string => substr( $p, 0, 4 ), InvoicesRepo::periods() ) ) );
		if ( array() !== $jahre ) {
			echo '<p>' . esc_html__( 'Rechnungsarchiv zum Mitnehmen — alle Rechnungen und Stornorechnungen eines Jahres als PDF und XML, mit Ausgangsbuch und Nummernkreis:', 'saldofest' ) . ' ';
			$links = array();
			foreach ( $jahre as $jahr ) {
				$links[] = '<a href="' . esc_url( wp_nonce_url( add_query_arg( array( 'sf_jahr' => $jahr ), admin_url( 'admin-post.php?action=saldofest_inv_ausgangsbuch' ) ), 'saldofest_inv_ausgangsbuch' ) ) . '">' . esc_html( $jahr ) . '</a>';
			}
			echo wp_kses_post( implode( ' · ', $links ) );
			echo '</p>';
		}
	}

	/**
	 * Welche Rechnungen dieser Seite storniert sind - aus dem ganzen Bestand (Paket 4, LGP-5157-003).
	 *
	 * Eine Stornorechnung ist juenger als ihre Rechnung, steht also in der ungefilterten ersten Seite immer mit ihr
	 * zusammen; dort genuegen die Zeilen der Seite. Auf jeder anderen Seite und mit Filter wird je Bestellung einer
	 * noch nicht stornierten Rechnung ihr ganzer Bestand gelesen - hoechstens so viele Abfragen, wie die Seite
	 * Bestellungen traegt.
	 *
	 * @param array<int, array<string, mixed>> $rows        Die Zeilen der Seite.
	 * @param bool                             $vollstaendig Ob die Seite alle Stornos ihrer Rechnungen enthaelt.
	 * @return array<int, bool>
	 */
	public static function stornostand( array $rows, bool $vollstaendig ): array {
		$cancelled = InvoicesRepo::cancelled_ids( $rows );
		if ( $vollstaendig ) {
			return $cancelled;
		}
		// Je Bestellung einmal gefragt, welcher Beleg in Kraft ist (`in_force()`, Befund A1-18): Eine Rechnung, die es nicht
		// ist, ist storniert - je Bestellung ist hoechstens eine regulaere Rechnung ungestorniert (Doppelschluessel).
		$in_kraft = array();
		foreach ( $rows as $row ) {
			if ( InvoicesRepo::TYPE_INVOICE !== ( $row['type'] ?? '' ) || isset( $cancelled[ (int) $row['id'] ] ) ) {
				continue;
			}
			$bestellung = (int) $row['woo_order_id'];
			if ( ! array_key_exists( $bestellung, $in_kraft ) ) {
				$in_kraft[ $bestellung ] = InvoicesRepo::in_force( InvoicesRepo::for_order( $bestellung ) );
			}
			if ( null === $in_kraft[ $bestellung ] || (int) $in_kraft[ $bestellung ]['id'] !== (int) $row['id'] ) {
				$cancelled[ (int) $row['id'] ] = true;
			}
		}
		return $cancelled;
	}

	/**
	 * Das Ergebnis der letzten Handlung auf diesem Reiter (Befund 6-9).
	 *
	 * Der Knopf „Erneut senden" warf frueher die Antwort von `Delivery::send()`
	 * weg und leitete auf einen Bildschirm, der genauso aussah wie vorher -
	 * Erfolg und Misserfolg ergaben dasselbe Bild.
	 *
	 * DIE FLAGGE HIESS BIS ZUM 21.09.2026 `sf_resent` und wurde laengst von
	 * drei Handlungen benutzt, die nichts mit dem Versand zu tun haben. Ein
	 * Name, der etwas anderes behauptet als der Code tut, ist ein Befund
	 * (Ebene V) - sie heisst jetzt `sf_ergebnis`, und genau das ist sie.
	 */
	private static function render_flash(): void {
		if ( ! isset( $_GET['sf_ergebnis'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			return;
		}
		$message = Flash::take( 'erechnung' );
		if ( '' === $message ) {
			return;
		}
		$ok = 'ok' === sanitize_key( wp_unslash( (string) $_GET['sf_ergebnis'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		// Befund R-090: `InvoiceActions` legt hier unter anderem „Rechnung %s
		// konnte nicht versendet werden. Der Grund steht im Ereignisprotokoll
		// unter Hilfe & Diagnose…" ab - und gedruckt wurde der Name als
		// flacher Text.
		echo '<div class="notice notice-' . esc_attr( $ok ? 'success' : 'error' ) . ' inline" style="margin-top:16px"><p>' . wp_kses_post( HelpPage::weg( $message ) ) . '</p></div>';
	}

	/**
	 * Bestellungen, die in einer Pause des Plugins bezahlt wurden und keine Rechnung haben (Paket 4, LGP-0422-002).
	 *
	 * Der Hinweis geht von selbst, wenn keine mehr fehlt oder die Pause sechs Monate vorbei ist, oder wenn der Haendler
	 * ihn schliesst.
	 */
	private static function render_pause(): void {
		$pause = \Saldofest\Invoice\Pause::letzte( time() );
		if ( null === $pause ) {
			return;
		}
		$ohne = \Saldofest\Invoice\Pause::ohne_rechnung( $pause );
		if ( array() === $ohne ) {
			// Nichts fehlt (mehr) - kein Hinweis. Geschrieben wird hier nichts: Die Seite wird nur gezeigt.
			return;
		}
		echo '<div class="notice notice-warning inline" style="padding:12px 16px;margin-top:16px">';
		echo '<p>' . esc_html( \Saldofest\Invoice\Pause::satz( $pause, $ohne ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0 0 8px">';
		wp_nonce_field( 'saldofest_inv_pause_vergessen' );
		echo '<input type="hidden" name="action" value="saldofest_inv_pause_vergessen" />';
		echo '<a class="button button-primary" href="' . esc_url( admin_url( 'edit.php?post_type=shop_order' ) ) . '">' . esc_html__( 'Zur Bestellliste', 'saldofest' ) . '</a> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Hinweis schließen', 'saldofest' ) . '</button>';
		FormRender::submit_guard( __( 'Wird geschlossen …', 'saldofest' ) );
		echo '</form></div>';
	}

	/**
	 * C8 - die Erfolgsflaeche nach der ersten echten Rechnung (Blaupause 3.14).
	 *
	 * Paket 4 (LGP-0232-004): Sie hing an `InvoicesRepo::count() === 1` und an EINER Option fuer den ganzen Shop. In einem
	 * Shop mit laufendem Verkauf stand sie nur zwischen erster und zweiter bezahlter Bestellung da - bei 5.000
	 * Bestellungen im Monat ein paar Minuten -, und ein Storno der ersten Rechnung liess sie ganz verschwinden. Wer sie als
	 * Mitarbeiter wegklickte, nahm sie der Inhaberin. Jetzt gilt sie der ERSTEN Rechnung, bis jeder Benutzer selbst
	 * „Verstanden“ sagt - und laenger als dreissig Tage nach dieser Rechnung ist sie keine Neuigkeit mehr.
	 *
	 * @param array<string, mixed> $settings Die Rechnungseinstellungen.
	 */
	private static function render_c8( array $settings ): void {
		$erste = InvoicesRepo::batch_after( 0, 1 );
		if ( array() === $erste || ! self::c8_steht_an( $erste[0], get_current_user_id(), get_option( self::C8_OPTION, array() ), (string) get_option( 'saldofest_c8_shown', '0' ), time() ) ) {
			return;
		}
		$row   = $erste[0];
		$order = wc_get_order( (int) $row['woo_order_id'] );
		$email = $order instanceof \WC_Order ? (string) $order->get_billing_email() : '';
		$where = $order instanceof \WC_Order ? (string) $order->get_order_number() : (string) $row['woo_order_id'];
		echo '<div class="notice notice-success inline" style="padding:16px;margin-top:16px">';
		echo '<h2 style="margin-top:0">' . esc_html__( 'Ihre erste E-Rechnung ist ausgestellt.', 'saldofest' ) . '</h2>';
		echo '<p>' . esc_html( self::c8_sentence( (string) $row['delivery_status'], (string) $row['number'], $where, $email, (string) $settings['issue_trigger'] ) ) . '</p>';
		$dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_inv_dismiss_c8' ), 'saldofest_inv_dismiss_c8' );
		echo '<p><a class="button" href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Verstanden', 'saldofest' ) . '</a></p></div>';
	}

	/** Option: die Benutzer, die C8 weggeklickt haben (Paket 4, LGP-0232-004). */
	public const C8_OPTION = 'saldofest_c8_verstanden';

	/**
	 * Steht C8 fuer diesen Benutzer an? Rein (Paket 4, LGP-0232-004).
	 *
	 * @param array<string, mixed> $erste       Die erste Rechnung des Archivs.
	 * @param int                  $benutzer    Der angemeldete Benutzer.
	 * @param mixed                $verstanden  Die Benutzer, die „Verstanden“ gesagt haben (`C8_OPTION`).
	 * @param string               $alt         Die fruehere Option fuer den ganzen Shop ('1' = schon gesehen).
	 * @param int                  $jetzt       Unix-Sekunden.
	 */
	public static function c8_steht_an( array $erste, int $benutzer, $verstanden, string $alt, int $jetzt ): bool {
		// Wer C8 nach der alten Regel schon gesehen und weggeklickt hat, bekommt sie nicht noch einmal.
		if ( '1' === $alt ) {
			return false;
		}
		if ( InvoicesRepo::TYPE_INVOICE !== ( $erste['type'] ?? '' ) ) {
			return false;
		}
		if ( in_array( $benutzer, array_map( 'intval', is_array( $verstanden ) ? $verstanden : array() ), true ) ) {
			return false;
		}
		$am = strtotime( (string) ( $erste['issue_date'] ?? '' ) . ' 12:00:00 UTC' );
		return false !== $am && $jetzt - $am <= 30 * DAY_IN_SECONDS;
	}

	/**
	 * The C8 sentence for one delivery state (Befund 6-9).
	 *
	 * Blaupause 3.14 prescribed C8 word for word. Paket 4 (LGP-0232-022): Der Satz ist laengst nicht mehr woertlich -
	 * Format 2.3.2, „1.1.2027 bzw. 1.1.2028“, „Bereich“ statt „Tab“, und seit LGP-0407-002 „ausgestellt“: das Verb des
	 * Gesetzes fuer die Rechnung mit Nummer; „erzeugt“ klang nach der Testrechnung. Er beschreibt jetzt den Zustand der
	 * Zustellung, den eingestellten Ausloeser (LGP-6011-016) und fuer wen die Pflicht gilt (LGP-6007-001).
	 *
	 * Pure, so the claim can be held against the state without a database.
	 *
	 * @param string $delivery_status sent|failed|not_sent.
	 * @param string $number          Invoice number.
	 * @param string $order_ref       Order number, or the stored order id.
	 * @param string $email           Recipient address.
	 * @param string $trigger         Der eingestellte Ausloeser.
	 */
	public static function c8_sentence( string $delivery_status, string $number, string $order_ref, string $email, string $trigger = 'on_payment' ): string {
		// Befund C8-13 und P-3-013 (Tab -> Bereich) wie bisher.
		// Paket 4 (LGP-6007-001, LGP-5053-024): „genau das verlangt das Gesetz“ las auch, wer an Privatkunden verkauft
		// oder Kleinunternehmer ist - die Pflicht gilt fuer Rechnungen an Unternehmen im Inland.
		$pflicht = self::pflicht_satz();
		// Paket 4 (LGP-6011-016): „Ab jetzt geschieht das automatisch bei jedem Zahlungseingang“ las auch, wer „nur
		// manuell“ eingestellt hatte - und stellte danach keine Rechnung mehr von Hand aus.
		if ( 'manual' === $trigger ) {
			$weiter = __( 'Weitere Rechnungen stellen Sie wie diese von Hand aus: in der Bestellung unter „Bestellaktionen“ mit „Rechnung ausstellen (Saldofest)“.', 'saldofest' );
		} elseif ( 'on_completed' === $trigger ) {
			$weiter = __( 'Ab jetzt geschieht das automatisch, sobald eine Bestellung abgeschlossen ist.', 'saldofest' );
		} else {
			$weiter = __( 'Ab jetzt geschieht das automatisch bei jedem Zahlungseingang.', 'saldofest' );
		}
		$tail = __( 'Die Datei ist eine ganz normale PDF-Rechnung — die Rechnungsdaten stecken zusätzlich maschinenlesbar darin.', 'saldofest' ) . ' ' . $pflicht . ' ' . $weiter . ' ' . __( 'Ihre Kanzlei bekommt die Rechnungsbilder auf Wunsch zusammen mit dem Buchungsstapel — das Belegbilder-Paket finden Sie im Bereich „Export“.', 'saldofest' );
		if ( 'sent' === $delivery_status ) {
			/* translators: 1: invoice number, 2: order number, 3: recipient email */
			$first = __( 'Rechnung %1$s zu Bestellung %2$s wurde als ZUGFeRD 2.5 ausgestellt, geprüft und an %3$s gesendet.', 'saldofest' );
		} elseif ( 'failed' === $delivery_status ) {
			/* translators: 1: invoice number, 2: order number, 3: recipient email */
			$first = __( 'Rechnung %1$s zu Bestellung %2$s wurde als ZUGFeRD 2.5 ausgestellt und geprüft. Die Zustellung an %3$s ist bisher fehlgeschlagen — in der Liste unten lösen Sie sie mit „Erneut senden“ aus.', 'saldofest' );
		} else {
			// Paket 4 (LGP-0418-007): „mit der nächsten Bestellbestätigung“ - mit Germanized ging die schon vor der Zahlung.
			/* translators: 1: invoice number, 2: order number, 3: recipient email */
			$first = __( 'Rechnung %1$s zu Bestellung %2$s wurde als ZUGFeRD 2.5 ausgestellt und geprüft. Sie liegt der nächsten Bestellmail Ihres Shops an %3$s bei; bleibt die aus, versendet Saldofest sie von sich aus, frühestens sechs Minuten nach der Ausstellung, beim nächsten Lauf des Zeitplans von WordPress.', 'saldofest' );
		}
		return sprintf( $first, $number, $order_ref, $email ) . ' ' . $tail;
	}

	/**
	 * Der Gesamtumsatz des Vorjahres, ueber dem ein Unternehmen schon fuer Umsaetze ab 2027 E-Rechnungen ausstellen muss;
	 * alle uebrigen ab 2028 (Uebergang § 27 Abs. 38 UStG). Hilfe-Reiter und dieser Reiter nennen sie.
	 */
	public const PFLICHT_2027_VORJAHR_CENTS = 80000000;

	/**
	 * Fuer wen die E-Rechnungspflicht gilt - ein Satz fuer Leerzustand und C8 (Paket 4, LGP-6007-001, LGP-5053-024). Rein.
	 *
	 * § 14 Abs. 2 UStG i. d. F. des Wachstumschancengesetzes, Uebergang § 27 Abs. 38 UStG; ausgenommen sind Rechnungen an
	 * Verbraucher, Kleinbetragsrechnungen (§ 33 UStDV) und Kleinunternehmer (§ 34a UStDV). Die Betraege kommen aus den
	 * Konstanten, die auch die Pruefung der Rechnung nimmt.
	 *
	 * Fuer die Pflicht zaehlt zuerst das Jahr der Lieferung oder Leistung. Die herkoemmliche Rechnung ueber einen Umsatz
	 * aus 2026 hat dazu eine eigene Frist: nach § 27 Abs. 38 Nr. 1 UStG uebermittelt bis 31.12.2026, nach den Fragen und
	 * Antworten des BMF zur E-Rechnung (Frage 11) ausgestellt und uebermittelt bis 30.06.2027. Der Hilfe-Reiter sagt
	 * denselben Satz.
	 */
	public static function pflicht_satz(): string {
		return sprintf(
			/* translators: 1: turnover of the previous year above which the duty starts with 2027, e.g. "800.000 €", 2: the limit of a small-amount invoice, e.g. "250 €" */
			__( 'Verlangt ist die E-Rechnung für Rechnungen an Unternehmen im Inland: für Umsätze ab 2027 bei mehr als %1$s Vorjahresumsatz, für Umsätze ab 2028 für alle; nicht für Rechnungen an Privatkunden, nicht für Kleinbeträge bis %2$s und nicht für Kleinunternehmer.', 'saldofest' ),
			Money::format_eur_ganz( self::PFLICHT_2027_VORJAHR_CENTS ),
			Money::format_eur_ganz( RuntimeChecks::KLEINBETRAG_CENTS )
		) . ' ' . __( 'Maßgeblich für das Ausstellen ist zuerst das Jahr der Lieferung oder Leistung. Dazu kommt eine Frist für die Rechnung selbst: Nach dem Gesetz muss eine herkömmliche Rechnung über eine Lieferung oder Leistung aus 2026 bis zum 31.12.2026 übermittelt sein (§ 27 Abs. 38 Nr. 1 UStG). Das Bundesfinanzministerium lässt sie noch gelten, wenn sie bis zum 30.06.2027 ausgestellt und übermittelt ist (Fragen und Antworten zur E-Rechnung, Frage 11).', 'saldofest' );
	}

	/**
	 * Detail view of one invoice: definition list, check result, delivery state, the relation to its cancellation and
	 * the handgrips its sentences name (Blaupause 3.16 Rechnungs-Detail).
	 *
	 * Paket 4 (LGP-0232-022): Hier stand „delivery log“ - es gibt einen Satz zur Zustellung, kein Protokoll.
	 *
	 * @param int $id Invoice id.
	 */
	private static function render_detail( int $id ): void {
		$row = InvoicesRepo::find( $id );
		if ( null === $row ) {
			return;
		}
		$order     = wc_get_order( (int) $row['woo_order_id'] );
		$beziehung = self::beziehung( $row );
		echo '<div class="card" style="max-width:720px;padding:20px;margin-top:16px">';
		echo '<h2 style="margin-top:0">' . esc_html(
			sprintf(
				/* translators: %s: invoice number */
				InvoicesRepo::TYPE_CANCELLATION === $row['type'] ? __( 'Stornorechnung %s', 'saldofest' ) : __( 'Rechnung %s', 'saldofest' ),
				(string) $row['number']
			)
		) . '</h2>';
		self::rueckfrage( $row, $order, $beziehung );
		echo '<table class="widefat sf-paar" style="max-width:680px"><tbody>';
		// Befund R-090: Eine dieser Zeilen schickt den Haendler nach „Hilfe & Diagnose“ - `HelpPage::weg()` maskiert
		// alles, was kein Reitername ist; jede andere Zeile geht dadurch unveraendert hindurch.
		$detail_row = static function ( string $label, string $value ): void {
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . wp_kses_post( HelpPage::weg( $value ) ) . '</td></tr>';
		};
		// Eine Zeile mit einem Weg darin - der Text maskiert, der Link gebaut.
		$link_row = static function ( string $label, string $text, ?string $ziel ): void {
			$wert = null === $ziel ? esc_html( $text ) : '<a href="' . esc_url( $ziel ) . '">' . esc_html( $text ) . '</a>';
			echo '<tr><td>' . esc_html( $label ) . '</td><td>' . wp_kses_post( $wert ) . '</td></tr>';
		};
		$detail_row( __( 'Art', 'saldofest' ), InvoicesRepo::TYPE_CANCELLATION === $row['type'] ? __( 'Stornorechnung', 'saldofest' ) : __( 'Rechnung', 'saldofest' ) );
		// Paket 4 (LGP-5053-025): Die Liste zeigte „Storniert“, die Karte derselben Rechnung nichts - und eine
		// Stornorechnung nannte nicht, was sie aufhebt.
		if ( null !== $beziehung['storniert_durch'] ) {
			$link_row(
				__( 'Status', 'saldofest' ),
				sprintf(
					/* translators: %s: number of the cancellation */
					__( 'Storniert durch Stornorechnung %s', 'saldofest' ),
					(string) $beziehung['storniert_durch']['number']
				),
				AdminPage::url( 'erechnung', array( 'sf_invoice' => (string) (int) $beziehung['storniert_durch']['id'] ) )
			);
		}
		if ( null !== $beziehung['hebt_auf'] ) {
			$link_row(
				__( 'Hebt auf', 'saldofest' ),
				sprintf(
					/* translators: %s: number of the cancelled invoice */
					__( 'Rechnung %s, in voller Höhe', 'saldofest' ),
					(string) $beziehung['hebt_auf']['number']
				),
				AdminPage::url( 'erechnung', array( 'sf_invoice' => (string) (int) $beziehung['hebt_auf']['id'] ) )
			);
		}
		$detail_row( __( 'Rechnungsdatum', 'saldofest' ), Format::date_de( (string) $row['issue_date'] ) );
		// Paket 4 (LGP-6011-017): Die Bestellung war Text - die Saetze darunter schicken aber in sie hinein.
		$link_row(
			__( 'Bestellung', 'saldofest' ),
			$order instanceof \WC_Order ? (string) $order->get_order_number() : (string) $row['woo_order_id'],
			$order instanceof \WC_Order ? OrderLinks::edit_url( (int) $row['woo_order_id'] ) : null
		);
		$detail_row( __( 'Empfänger', 'saldofest' ), self::recipient( $order ) );
		// Paket 4 (LGP-0232-029): Netto und die Steuer je Satz, aus den Daten, aus denen die Rechnung gebaut ist. Wer
		// eine Rechnung mit 7 % und 19 % oder eine steuerfreie EU-Lieferung beurteilen wollte, musste die Datei oeffnen.
		$aufteilung = self::aufteilung( $row );
		if ( null !== $aufteilung ) {
			$detail_row( __( 'Nettobetrag', 'saldofest' ), Money::format_eur( $aufteilung['netto'] ) );
			foreach ( $aufteilung['saetze'] as $satz ) {
				$detail_row( __( 'Umsatzsteuer', 'saldofest' ), self::satz_zeile( $satz ) );
			}
		} else {
			// Paket 4 (LGP-0232-008): dieselbe Richtung wie der Bruttobetrag - bei einer Stornorechnung negativ.
			$detail_row( __( 'Umsatzsteuer', 'saldofest' ), self::signed_amount( $row, 'total_tax_cents' ) );
		}
		$detail_row( __( 'Bruttobetrag', 'saldofest' ), self::signed_amount( $row ) );
		if ( null !== $aufteilung && '' !== $aufteilung['zahlweg'] ) {
			$detail_row( __( 'Zahlweg', 'saldofest' ), $aufteilung['zahlweg'] );
		}
		$detail_row( __( 'Format', 'saldofest' ), InvoicesRepo::FORMAT_XRECHNUNG === $row['format'] ? __( 'XRechnung 3.0.2 (zusätzlich zum ZUGFeRD-PDF)', 'saldofest' ) : __( 'ZUGFeRD 2.5, Profil EN 16931', 'saldofest' ) );
		if ( null !== $row['leitweg_id'] ) {
			// Paket 4 (LGP-0232-020): Die Spalte traegt jede Kaeuferreferenz (BT-10), auch die Bestellnummer eines
			// Firmenkunden. „Leitweg-ID“ steht nur dabei, wenn der Wert wie eine aussieht.
			$detail_row( self::referenz_label( (string) $row['leitweg_id'] ), (string) $row['leitweg_id'] );
		}
		// Paket 4 (LGP-0232-023): Die Spalte schreibt einzig `Issuer::issue_document()`, und zwar `passed` - eine
		// Rechnung, die die Pruefung nicht besteht, bekommt gar keine Nummer.
		$detail_row( __( 'Prüfergebnis', 'saldofest' ), __( 'Bestanden — Schema, Pflichtangaben, Summen (0 Cent Toleranz) und Kategorien geprüft.', 'saldofest' ) );
		$detail_row( __( 'Zustellung', 'saldofest' ), self::zustellung_satz( $row, $order instanceof \WC_Order ? (string) $order->get_billing_email() : '' ) );

		// Paket 4 (LGP-0313-005): Das Ergebnis der Dateipruefung kam aus der Adresse (`sf_verify_pdf=ok`) - ohne
		// Zeitpunkt, und von jedem Link beliebig zu setzen, auch der rote Kasten „Buchfuehrungsmangel“. Es kommt jetzt
		// aus dem gespeicherten Lauf, mit Zeitpunkt.
		$pruefung = InvoiceActions::dateipruefung( (int) $row['id'] );
		if ( null !== $pruefung ) {
			$detail_row(
				__( 'Dateiprüfung', 'saldofest' ),
				sprintf(
					/* translators: 1: date and time of the check, 2: result for the PDF, 3: result for the XML */
					__( 'am %1$s — PDF: %2$s · XML: %3$s', 'saldofest' ),
					Format::zeitpunkt_de( $pruefung['zeit'] ),
					self::verify_label( $pruefung['pdf'] ),
					self::verify_label( $pruefung['xml'] )
				)
			);
		}
		echo '</tbody></table>';

		// Paket 4 (Zweig kundentuer, Durchsicht): Die Bestellung wurde nach dieser Rechnung geaendert - die Box an der
		// Bestellung und die Pruefliste (G44) sagten es, die Rechnung selbst nicht.
		$abweichung = $order instanceof \WC_Order
			? self::abweichung_hinweis( $row, InvoicesRepo::in_force( InvoicesRepo::for_order( $order->get_id() ) ), (string) $order->get_meta( \Saldofest\Invoice\Triggers::ABWEICHUNG ) )
			: null;
		if ( null !== $abweichung ) {
			echo '<div class="notice notice-warning inline" style="margin:12px 0;padding:8px 12px"><p style="margin:0"><strong>' . esc_html__( 'Bestellung nach der Rechnung geändert', 'saldofest' ) . '</strong> ' . esc_html( $abweichung ) . '</p></div>';
		}

		/*
		 * BEFUND P-3-014: DER ERNSTFALL STAND ALS GRAUE TABELLENZEILE - jetzt verlaesst die Auskunft die Tabelle.
		 *
		 * Paket 4 (LGP-0232-009): Ein Kasten fuer zwei Ernstfaelle. Fuer eine FEHLENDE Datei war jeder Satzteil falsch
		 * oder unausfuehrbar: Nichts „stimmt nicht mehr ueberein“, es fehlt; „Laden Sie die Datei herunter“ endete auf der
		 * 410-Seite. Jeder Ernstfall hat jetzt seinen Kasten und seinen Rat.
		 */
		$ernstfaelle = null !== $pruefung && self::dateipruefung_ernst( $pruefung['pdf'], $pruefung['xml'] )
			? self::dateipruefung_kaesten( $pruefung['pdf'], $pruefung['xml'] )
			: array();
		foreach ( $ernstfaelle as $ernstfall ) {
			echo '<div class="notice notice-error inline" style="margin:12px 0;padding:8px 12px"><p style="margin:0">';
			if ( 'missing' === $ernstfall ) {
				echo '<strong>' . esc_html__( 'Eine Datei dieser Rechnung fehlt im Archiv.', 'saldofest' ) . '</strong> ' . esc_html( InvoiceActions::datei_fehlt_satz() );
			} else {
				echo '<strong>' . esc_html__( 'Diese Rechnung stimmt nicht mehr mit ihrer gespeicherten Prüfsumme überein.', 'saldofest' ) . '</strong> ';
				// Befund R-090: Der schwerste Satz des ganzen Reiters - und der Weg, den er nennt, war keiner.
				echo wp_kses_post( HelpPage::weg( __( 'Die Rechnung ist ein Beleg nach § 147 AO; eine nachträgliche Änderung ist ein Buchführungsmangel. Laden Sie die Datei herunter, vergleichen Sie sie mit der Fassung, die Ihr Kunde bekommen hat, und legen Sie den Vorgang Ihrer Kanzlei vor. Finden Sie die Ursache nicht, senden Sie uns die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' ) ) );
			}
			echo '</p></div>';
		}

		/*
		 * BEFUND P-3-019: ZWEI PRUEFSUMMEN SPRENGTEN DIE KARTE - sie stehen weggeklappt; der Haendler braucht sie nie,
		 * Kanzlei und Support einmal.
		 */
		echo '<details style="margin:12px 0"><summary>' . esc_html__( 'Prüfsummen der Dateien', 'saldofest' ) . '</summary>';
		echo '<table class="widefat sf-paar" style="max-width:680px;margin-top:8px"><tbody>';
		$hash_row = static function ( string $label, string $value ): void {
			echo '<tr><td>' . esc_html( $label ) . '</td><td style="overflow-wrap:anywhere;font-family:monospace;font-size:12px">' . esc_html( $value ) . '</td></tr>';
		};
		$hash_row( __( 'SHA-256 der PDF', 'saldofest' ), (string) $row['sha256'] );
		$hash_row( __( 'SHA-256 der XML', 'saldofest' ), '' !== (string) ( $row['sha256_xml'] ?? '' ) ? (string) $row['sha256_xml'] : __( 'vor dieser Version ausgestellt — nicht erfasst', 'saldofest' ) );
		echo '</tbody></table></details>';
		// Paket 4 (LGP-5053-025, LGP-6011-017): Die Karte hatte zwei Knoepfe - „Dateien pruefen“ und „Zurueck zur Liste“.
		// PDF, XML, „Erneut senden“ und die Bestellung, die ihre Saetze nennen, gab es nur in der Liste.
		$storniert = null !== $beziehung['storniert_durch'];
		echo '<p style="display:flex;flex-wrap:wrap;gap:8px">';
		echo '<a class="button" href="' . esc_url( self::action_url( 'saldofest_inv_download', (int) $row['id'], array( 'kind' => 'pdf' ) ) ) . '">' . esc_html__( 'PDF', 'saldofest' ) . '</a>';
		echo '<a class="button" href="' . esc_url( self::action_url( 'saldofest_inv_download', (int) $row['id'], array( 'kind' => 'xml' ) ) ) . '">' . esc_html__( 'XML', 'saldofest' ) . '</a>';
		if ( ! $storniert && $order instanceof \WC_Order ) {
			echo '<a class="button" href="' . esc_url( self::frage_url( (int) $row['id'], 'versand' ) ) . '">' . esc_html__( 'Erneut senden', 'saldofest' ) . '</a>';
		}
		if ( ! $storniert && InvoicesRepo::TYPE_INVOICE === $row['type'] && $order instanceof \WC_Order ) {
			echo '<a class="button" href="' . esc_url( self::frage_url( (int) $row['id'], 'storno' ) ) . '">' . esc_html__( 'Stornorechnung ausstellen', 'saldofest' ) . '</a>';
		}
		if ( $order instanceof \WC_Order ) {
			echo '<a class="button" href="' . esc_url( (string) OrderLinks::edit_url( (int) $row['woo_order_id'] ) ) . '">' . esc_html__( 'Bestellung öffnen', 'saldofest' ) . '</a>';
		}
		echo '<a class="button" href="' . esc_url( self::action_url( 'saldofest_inv_verify', (int) $row['id'] ) ) . '">' . esc_html__( 'Dateien prüfen', 'saldofest' ) . '</a>';
		echo '<a class="button" href="' . esc_url( AdminPage::url( 'erechnung' ) ) . '">' . esc_html__( 'Zurück zur Liste', 'saldofest' ) . '</a></p>';
		echo '</div>';
	}

	/**
	 * Wie diese Rechnung zu einer Stornorechnung steht - aus dem ganzen Bestand ihrer Bestellung, nicht aus einer
	 * gefilterten Seite (Paket 4, LGP-5053-025, LGP-5157-003).
	 *
	 * @param array<string, mixed> $row Die Rechnungszeile.
	 * @return array{storniert_durch: array<string, mixed>|null, hebt_auf: array<string, mixed>|null}
	 */
	private static function beziehung( array $row ): array {
		$storniert_durch = self::stornorechnung_von( $row );
		$hebt_auf        = InvoicesRepo::TYPE_CANCELLATION === $row['type'] && null !== ( $row['cancels_invoice_id'] ?? null )
			? InvoicesRepo::find( (int) $row['cancels_invoice_id'] )
			: null;
		return array(
			'storniert_durch' => $storniert_durch,
			'hebt_auf'        => $hebt_auf,
		);
	}

	/**
	 * Die Stornorechnung, die diese Rechnung aufhebt - aus dem ganzen Bestand ihrer Bestellung, oder null (Paket 4,
	 * LGP-5053-025, LGP-5152-005).
	 *
	 * Gefragt wird zuerst die Regel (`InvoicesRepo::in_force()`): Ist die Rechnung in Kraft, gibt es kein Storno; sonst
	 * wird es gesucht.
	 *
	 * @param array<string, mixed> $row Die Rechnungszeile.
	 * @return array<string, mixed>|null
	 */
	public static function stornorechnung_von( array $row ): ?array {
		if ( InvoicesRepo::TYPE_INVOICE !== ( $row['type'] ?? '' ) ) {
			return null;
		}
		$zeilen   = InvoicesRepo::for_order( (int) $row['woo_order_id'] );
		$in_kraft = InvoicesRepo::in_force( $zeilen );
		return null !== $in_kraft && (int) $in_kraft['id'] === (int) $row['id'] ? null : self::storno_zu( (int) $row['id'], $zeilen );
	}

	/**
	 * Die Stornorechnung, die eine Rechnung aufhebt, aus den Zeilen ihrer Bestellung - oder null. Rein.
	 *
	 * @param int                              $id    Die Rechnung.
	 * @param array<int, array<string, mixed>> $zeilen Alle Zeilen ihrer Bestellung.
	 * @return array<string, mixed>|null
	 */
	public static function storno_zu( int $id, array $zeilen ): ?array {
		foreach ( $zeilen as $zeile ) {
			if ( InvoicesRepo::TYPE_CANCELLATION === ( $zeile['type'] ?? '' ) && (int) ( $zeile['cancels_invoice_id'] ?? 0 ) === $id ) {
				return $zeile;
			}
		}
		return null;
	}

	/**
	 * Netto, Steuer je Satz und Zahlweg aus den Daten, aus denen die Rechnung gebaut ist (Paket 4, LGP-0232-029). Rein.
	 *
	 * Zeilen vor Schema 19 tragen keine Daten - dann null, und die Karte zeigt die Summen wie bisher. Eine Stornorechnung
	 * traegt positive Betraege (die Belegart 381 ist die Umkehr, DECISIONS 42); gezeigt werden sie mit Richtung.
	 *
	 * @param array<string, mixed> $row Die Rechnungszeile.
	 * @return array{netto: int, saetze: list<array{kategorie: string, satz: float, basis: int, steuer: int, grund: string|null}>, zahlweg: string}|null
	 */
	public static function aufteilung( array $row ): ?array {
		$daten = json_decode( (string) ( $row['invoice_data'] ?? '' ), true );
		if ( ! is_array( $daten ) || ! isset( $daten['taxes'], $daten['totals'] ) || ! is_array( $daten['taxes'] ) ) {
			return null;
		}
		$richtung = InvoicesRepo::TYPE_CANCELLATION === ( $row['type'] ?? '' ) ? -1 : 1;
		$saetze   = array();
		foreach ( $daten['taxes'] as $gruppe ) {
			$saetze[] = array(
				'kategorie' => (string) ( $gruppe['category'] ?? '' ),
				'satz'      => (float) ( $gruppe['rate'] ?? 0 ),
				'basis'     => $richtung * abs( (int) ( $gruppe['basis_cents'] ?? 0 ) ),
				'steuer'    => $richtung * abs( (int) ( $gruppe['tax_cents'] ?? 0 ) ),
				'grund'     => isset( $gruppe['exemption_reason'] ) && '' !== (string) $gruppe['exemption_reason'] ? (string) $gruppe['exemption_reason'] : null,
			);
		}
		return array(
			'netto'   => $richtung * abs( (int) ( $daten['totals']['net_cents'] ?? 0 ) ),
			'saetze'  => $saetze,
			'zahlweg' => trim( (string) ( $daten['payment']['terms_text'] ?? '' ) ),
		);
	}

	/**
	 * Eine Steuergruppe als Zeile der Karte. Rein (Paket 4, LGP-0232-029).
	 *
	 * @param array{kategorie: string, satz: float, basis: int, steuer: int, grund: string|null} $satz Eine Gruppe aus `aufteilung()`.
	 */
	public static function satz_zeile( array $satz ): string {
		$prozent = str_replace( '.', ',', rtrim( rtrim( number_format( $satz['satz'], 2, '.', '' ), '0' ), '.' ) ) . ' %';
		if ( 'S' === $satz['kategorie'] ) {
			return sprintf(
				/* translators: 1: tax rate, 2: tax amount, 3: net amount it is computed on */
				__( '%1$s: %2$s auf %3$s', 'saldofest' ),
				$prozent,
				Money::format_eur( $satz['steuer'] ),
				Money::format_eur( $satz['basis'] )
			);
		}
		$art = array(
			'K'  => __( 'steuerfreie innergemeinschaftliche Lieferung', 'saldofest' ),
			'AE' => __( 'Steuerschuld beim Leistungsempfänger', 'saldofest' ),
			'E'  => __( 'steuerbefreit', 'saldofest' ),
			'Z'  => __( 'Nullsatz', 'saldofest' ),
			'G'  => __( 'Ausfuhr, steuerfrei', 'saldofest' ),
			'O'  => __( 'nicht steuerbar', 'saldofest' ),
		);
		return sprintf(
			/* translators: 1: kind of the tax-free amount, 2: net amount */
			__( 'keine — %1$s, %2$s', 'saldofest' ),
			$art[ $satz['kategorie'] ] ?? $satz['kategorie'],
			Money::format_eur( $satz['basis'] )
		) . ( null !== $satz['grund'] ? ' (' . $satz['grund'] . ')' : '' );
	}

	/**
	 * Die Beschriftung der Kaeuferreferenz (Paket 4, LGP-0232-020). Rein.
	 *
	 * @param string $referenz Der gespeicherte Wert (BT-10).
	 */
	public static function referenz_label( string $referenz ): string {
		return \Saldofest\Invoice\Cii\LeitwegId::looks_like( $referenz )
			? __( 'Käuferreferenz (Leitweg-ID)', 'saldofest' )
			: __( 'Käuferreferenz', 'saldofest' );
	}

	/**
	 * Geht diese Rechnung an eine Behoerde - eine XRechnung mit Leitweg-ID? Rein (Paket 4, LGP-6015-001).
	 *
	 * Eine Behoerde des Bundes nimmt E-Rechnungen nur ueber ihr Portal an (§ 4 Abs. 3 ERechV, OZG-RE) und muss eine per
	 * E-Mail geschickte ablehnen (§ 4 Abs. 4); Laender und Kommunen haben eigene Portale. Die Mail an die Bestelladresse
	 * ist dort keine Zustellung.
	 *
	 * @param array<string, mixed> $row Die Rechnungszeile.
	 */
	public static function an_behoerde( array $row ): bool {
		return InvoicesRepo::FORMAT_XRECHNUNG === ( $row['format'] ?? '' )
			&& null !== ( $row['leitweg_id'] ?? null )
			&& \Saldofest\Invoice\Cii\LeitwegId::looks_like( (string) $row['leitweg_id'] );
	}

	/**
	 * Der Satz, wenn die Bestellung nach dieser Rechnung geaendert wurde - nur an der Rechnung, die fuer sie gilt. Rein.
	 *
	 * @param array<string, mixed>      $row        Die Rechnungszeile.
	 * @param array<string, mixed>|null $geltend    Die Rechnung, die fuer die Bestellung gilt.
	 * @param string                    $abweichung Der Satz an der Bestellung (`Triggers::ABWEICHUNG`), oder leer.
	 */
	public static function abweichung_hinweis( array $row, ?array $geltend, string $abweichung ): ?string {
		if ( '' === trim( $abweichung ) || null === $geltend || (int) $geltend['id'] !== (int) $row['id'] ) {
			return null;
		}
		return $abweichung;
	}

	/**
	 * Der Satz zur Zustellung auf der Karte. Rein bis auf die Uebersetzung.
	 *
	 * Paket 4 (LGP-0231-014, Zweig kundentuer): „Versendet“, nicht „Zugestellt“ - WordPress hat die Mail abgegeben, ob
	 * sie ankam, weiss niemand; die Box an der Bestellung sagt es schon so. Genannt ist die Adresse, an die die Mail
	 * ging (Schema 20); nur aeltere Zeilen nennen noch die der Bestellung von heute.
	 *
	 * @param array<string, mixed> $row   Die Rechnungszeile.
	 * @param string               $email Die E-Mail-Adresse der Bestellung, oder leer.
	 */
	public static function zustellung_satz( array $row, string $email ): string {
		if ( 'failed' === $row['delivery_status'] ) {
			$satz = self::zustellung_fehlgeschlagen( (string) $row['delivery_error'] );
		} elseif ( 'sent' === $row['delivery_status'] ) {
			$an   = trim( (string) ( $row['delivered_to'] ?? '' ) );
			$an   = '' !== $an ? $an : $email;
			$satz = sprintf(
				/* translators: 1: timestamp, 2: recipient email */
				__( 'Versendet am %1$s an %2$s.', 'saldofest' ),
				Format::datetime_de( (string) $row['delivered_at'] ),
				'' !== $an ? $an : '—'
			);
			// Paket 4 (LGP-0418-014): „Versendet“ heisst angenommen, nicht angekommen - und wo ein Ruecklaeufer landet,
			// sagte niemand. Mit ihm findet der Haendler einen Tippfehler in der Adresse selbst.
			if ( ! self::an_behoerde( $row ) ) {
				$satz .= ' ' . __( 'Ob sie angekommen ist, erfährt Saldofest nicht. Kam sie nicht an, geht meist eine Unzustellbarkeitsnachricht an die Absenderadresse Ihres Shops; prüfen Sie dann die E-Mail-Adresse in der Bestellung und wählen Sie „Erneut senden“.', 'saldofest' );
			}
		} else {
			// Paket 4 (LGP-0418-007): die naechste Bestellmail - mit Germanized ist das „Zahlung erhalten“.
			$satz = __( 'Noch nicht versendet. Saldofest hängt die Rechnung an die nächste Bestellmail Ihres Shops an; bleibt die aus, versendet Saldofest sie von sich aus als eigene Mail, frühestens sechs Minuten nach der Ausstellung, beim nächsten Lauf des Zeitplans von WordPress. Mit „Erneut senden“ lösen Sie den Versand sofort aus.', 'saldofest' );
		}
		if ( self::an_behoerde( $row ) ) {
			// Paket 4 (LGP-6015-001): der Weg, der bei einer Behoerde wirklich zaehlt.
			$satz .= ' ' . __( 'Diese XRechnung trägt eine Leitweg-ID: Eine Behörde nimmt sie nur über ihr Rechnungsportal an (Bund: OZG-RE, Länder und Kommunen: eigene Portale) — die E-Mail genügt dort nicht. Laden Sie die XML-Datei mit dem Knopf „XML“ herunter und reichen Sie sie im Portal ein.', 'saldofest' );
		}
		return $satz;
	}

	/**
	 * Ist das Ergebnis der Dateipruefung ein Buchfuehrungsmangel?
	 *
	 * Rein, damit die Karte den Ernstfall von der Routine trennen kann, ohne
	 * dass eine Datenbank dafuer laufen muss. `unknown` ist KEIN Ernstfall:
	 * Belege aus einer aelteren Fassung tragen keine XML-Pruefsumme, und
	 * fehlende Kenntnis ist etwas anderes als eine Abweichung.
	 *
	 * @param string $pdf Ergebnis fuer die PDF.
	 * @param string $xml Ergebnis fuer die XML.
	 */
	public static function dateipruefung_ernst( string $pdf, string $xml ): bool {
		return array() !== self::dateipruefung_kaesten( $pdf, $xml );
	}

	/**
	 * Welche Ernstfaelle die Dateipruefung fand - `changed` und `missing` getrennt, jeder mit seinem Kasten (Paket 4,
	 * LGP-0232-009). Rein.
	 *
	 * @param string $pdf Ergebnis fuer die PDF.
	 * @param string $xml Ergebnis fuer die XML.
	 * @return list<string>
	 */
	public static function dateipruefung_kaesten( string $pdf, string $xml ): array {
		$kaesten = array();
		foreach ( array( 'changed', 'missing' ) as $ernstfall ) {
			if ( $ernstfall === $pdf || $ernstfall === $xml ) {
				$kaesten[] = $ernstfall;
			}
		}
		return $kaesten;
	}

	/**
	 * Plain sentence for one file-check outcome.
	 *
	 * BEFUND P-3-013: Hier stand „ABWEICHUNG" - die einzige Versal-Schreibung
	 * in 741 Zeichenketten, neben drei Geschwisterzustaenden, die alle klein
	 * und alle ruhig sind. Und die gespeicherte Zahl heisst an vier von fuenf
	 * Stellen des Produkts „Pruefsumme"; hier hiess sie als einzige
	 * „Pruefwert", in einem Satz mit demselben Bau.
	 *
	 * @param string $result 'ok' | 'changed' | 'missing' | 'unknown'.
	 */
	private static function verify_label( string $result ): string {
		switch ( $result ) {
			case 'ok':
				return __( 'unverändert', 'saldofest' );
			case 'changed':
				return __( 'Abweichung — die Datei stimmt nicht mehr mit ihrer gespeicherten Prüfsumme überein', 'saldofest' );
			case 'missing':
				return __( 'Datei nicht auffindbar', 'saldofest' );
			default:
				return __( 'keine Prüfsumme gespeichert', 'saldofest' );
		}
	}

	/**
	 * Der Zustellungssatz fuer einen fehlgeschlagenen Versand.
	 *
	 * BEFUND P-3-014, vierte Stelle: Der gespeicherte Grund ist der genauere - er
	 * nennt die Leiter und sagt, wann der Knopf wirklich an der Reihe ist. Also
	 * fuehrt er, und der Knopf wird nur dort genannt, wo kein Grund gespeichert
	 * ist.
	 *
	 * @param string $grund Gespeicherter `delivery_error`.
	 */
	public static function zustellung_fehlgeschlagen( string $grund ): string {
		$grund = trim( $grund );
		if ( '' === $grund ) {
			return __( 'Fehlgeschlagen. Ein Grund wurde nicht festgehalten — lösen Sie den Versand mit „Erneut senden“ erneut aus.', 'saldofest' );
		}
		return __( 'Fehlgeschlagen.', 'saldofest' ) . ' ' . $grund;
	}

	/**
	 * Status pill text (Blaupause 3.16 states). Rein und oeffentlich, damit eine Probe ihn haelt.
	 *
	 * @param array<string, mixed> $row          Invoice row.
	 * @param bool                 $is_cancelled Whether a storno references it - aus dem ganzen Bestand (LGP-5157-003).
	 */
	public static function status_label( array $row, bool $is_cancelled ): string {
		if ( $is_cancelled ) {
			return __( 'Storniert', 'saldofest' );
		}
		if ( 'failed' === $row['delivery_status'] ) {
			return __( 'Zustellung fehlgeschlagen', 'saldofest' );
		}
		// Paket 4 (LGP-6015-001): Bei einer Behoerde ist die Mail keine Zustellung - „Zugestellt“ hiess dort „erledigt“.
		if ( self::an_behoerde( $row ) ) {
			return __( 'Im Behördenportal einreichen', 'saldofest' );
		}
		if ( 'sent' === $row['delivery_status'] ) {
			return __( 'Versendet', 'saldofest' );
		}
		// K-4: "Erzeugt" alone said nothing about the one thing that matters - whether the customer has it.
		// Paket 4 (LGP-0232-011): und „erzeugt“ ist das Wort fuer eine Datei; eine Rechnung mit Nummer ist ausgestellt.
		return __( 'Ausgestellt — noch nicht versendet', 'saldofest' );
	}

	/**
	 * Row actions: downloads, resend, storno - in one menu per row. The invoice number in the first column leads
	 * to the detail view. Folded, the menu is one keyboard stop, so a page of fifty invoices stays walkable with
	 * the keyboard; its name carries the invoice number for screen readers.
	 *
	 * Resend and storno lead to the detail view, which asks the question on the page with a real checkbox and a
	 * POST. A cancelled invoice offers neither: resending it would send it as "your invoice" without a word about
	 * the cancellation.
	 *
	 * @param array<string, mixed> $row          Invoice row.
	 * @param bool                 $is_cancelled Whether a storno references it.
	 */
	public static function actions( array $row, bool $is_cancelled ): string {
		$id   = (int) $row['id'];
		$name = sprintf(
			/* translators: %s: invoice number */
			__( 'zu Rechnung %s', 'saldofest' ),
			(string) $row['number']
		);
		// Each entry names its invoice for screen readers: a list of fifty rows otherwise read "PDF" fifty times, each
		// with another target.
		$zu    = '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span>';
		$links = array(
			'<a href="' . esc_url( self::action_url( 'saldofest_inv_download', $id, array( 'kind' => 'pdf' ) ) ) . '">' . esc_html__( 'PDF', 'saldofest' ) . $zu . '</a>',
			'<a href="' . esc_url( self::action_url( 'saldofest_inv_download', $id, array( 'kind' => 'xml' ) ) ) . '">' . esc_html__( 'XML', 'saldofest' ) . $zu . '</a>',
		);
		if ( ! $is_cancelled ) {
			$links[] = '<a href="' . esc_url( self::frage_url( $id, 'versand' ) ) . '">' . esc_html__( 'Erneut senden', 'saldofest' ) . $zu . '</a>';
		}
		if ( InvoicesRepo::TYPE_INVOICE === $row['type'] && ! $is_cancelled ) {
			$links[] = '<a href="' . esc_url( self::frage_url( $id, 'storno' ) ) . '">' . esc_html__( 'Stornorechnung ausstellen', 'saldofest' ) . $zu . '</a>';
		}
		return '<details class="sf-aktionen"><summary>' . esc_html__( 'Aktionen', 'saldofest' ) . '<span class="screen-reader-text"> ' . esc_html( $name ) . '</span></summary>'
			. '<ul><li>' . implode( '</li><li>', $links ) . '</li></ul></details>';
	}

	/**
	 * Der Weg zur Rueckfrage: die Detailansicht dieser Rechnung, mit der
	 * offenen Frage darin (Befund P-3-010).
	 *
	 * @param int    $id    Rechnungs-Id.
	 * @param string $frage `storno` oder `versand`.
	 */
	public static function frage_url( int $id, string $frage ): string {
		return AdminPage::url(
			'erechnung',
			array(
				'sf_invoice' => (string) $id,
				'sf_frage'   => $frage,
			)
		);
	}

	/**
	 * Was die Rueckfrage vor dem Storno sagt (Paket 4, LGP-0232-007). Rein.
	 *
	 * Bis hierher: „Es entsteht eine Stornorechnung mit eigener Nummer …“ - und kein Wort davon, dass sie sofort als
	 * eigene Mail an die Kundin geht und deren Rechnung „in voller Hoehe aufhebt“. Wer aus internen Gruenden stornierte,
	 * erfuhr es von der Kundin.
	 *
	 * @param string $nummer Die Rechnungsnummer.
	 * @param string $email  Die E-Mail-Adresse der Bestellung, oder leer.
	 */
	public static function storno_rueckfrage_satz( string $nummer, string $email ): string {
		$satz = sprintf(
			/* translators: %s: invoice number */
			__( 'Es entsteht eine Stornorechnung mit eigener Nummer, die Rechnung %s in voller Höhe aufhebt; die Rechnung selbst bleibt unverändert erhalten. Zurücknehmen lässt sich das nicht.', 'saldofest' ),
			$nummer
		);
		if ( '' === $email ) {
			return $satz . ' ' . __( 'Die Bestellung hat keine E-Mail-Adresse — die Stornorechnung wird nicht versendet. Laden Sie sie danach herunter und senden Sie sie selbst.', 'saldofest' );
		}
		return $satz . ' ' . sprintf(
			/* translators: %s: recipient email */
			__( 'Die Stornorechnung geht sofort als eigene E-Mail an %s.', 'saldofest' ),
			$email
		);
	}

	/**
	 * Was die Rueckfrage vor dem erneuten Versand sagt (Paket 4, LGP-0232-010). Rein.
	 *
	 * „Die Rechnung wird erneut an die Rechnungsadresse der Bestellung gesendet“ nannte weder die Adresse (der haeufigste
	 * Anlass fuer einen Nachversand ist eine vertippte) noch passte es zu einer Stornorechnung.
	 *
	 * @param string $typ   Belegart (`invoice` | `cancellation`).
	 * @param string $email Die E-Mail-Adresse der Bestellung.
	 */
	public static function versand_rueckfrage_satz( string $typ, string $email ): string {
		$vorlage = InvoicesRepo::TYPE_CANCELLATION === $typ
			/* translators: %s: recipient email */
			? __( 'Die Stornorechnung geht noch einmal an %s, die E-Mail-Adresse der Bestellung. Stimmt die Adresse nicht, korrigieren Sie sie zuerst in der Bestellung.', 'saldofest' )
			/* translators: %s: recipient email */
			: __( 'Die Rechnung geht noch einmal an %s, die E-Mail-Adresse der Bestellung — Ihr Kunde bekommt dieselbe Rechnung ein weiteres Mal. Stimmt die Adresse nicht, korrigieren Sie sie zuerst in der Bestellung.', 'saldofest' );
		return sprintf( $vorlage, $email );
	}

	/**
	 * Die offene Frage ueber der Detailkarte, oder nichts (Befund P-3-010).
	 *
	 * Der Satz steht auf der Seite, der Haken ist echt, der Weg zurueck steht
	 * daneben - und `InvoiceActions` weist ohne das Feld ab. Ohne JavaScript
	 * ist der Weg vollstaendig begehbar.
	 *
	 * Paket 4 (LGP-5053-025, LGP-0232-013): Eine Frage, die der Server nur abweisen kann, wird nicht gestellt - fuer eine
	 * stornierte Rechnung kein Storno und kein Versand, ohne Bestellung kein Versand und kein Storno. Statt des Formulars
	 * steht dann der Satz, warum nicht, und was stattdessen geht.
	 *
	 * @param array<string, mixed>                                                                   $row       Die Rechnungszeile.
	 * @param mixed                                                                                  $order     WC_Order oder false.
	 * @param array{storniert_durch: array<string, mixed>|null, hebt_auf: array<string, mixed>|null} $beziehung `beziehung()`.
	 */
	private static function rueckfrage( array $row, $order, array $beziehung ): void {
		$frage = isset( $_GET['sf_frage'] ) ? sanitize_key( wp_unslash( $_GET['sf_frage'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only view state; the form below carries the nonce.
		if ( 'storno' !== $frage && 'versand' !== $frage ) {
			return;
		}
		$nummer = (string) $row['number'];
		$absage = null;
		if ( null !== $beziehung['storniert_durch'] ) {
			$vorlage = 'storno' === $frage
				/* translators: 1: invoice number, 2: number of its cancellation */
				? __( 'Rechnung %1$s ist bereits durch Stornorechnung %2$s aufgehoben — eine zweite Stornorechnung gibt es nicht.', 'saldofest' )
				/* translators: 1: invoice number, 2: number of its cancellation */
				: __( 'Rechnung %1$s ist durch Stornorechnung %2$s aufgehoben und wird nicht mehr als gültige Rechnung versendet. Senden Sie bei Bedarf die Stornorechnung.', 'saldofest' );
			$absage = sprintf( $vorlage, $nummer, (string) $beziehung['storniert_durch']['number'] );
		} elseif ( 'storno' === $frage && InvoicesRepo::TYPE_INVOICE !== $row['type'] ) {
			$absage = __( 'Eine Stornorechnung lässt sich nicht stornieren.', 'saldofest' );
		} elseif ( ! $order instanceof \WC_Order && ( 'storno' !== $frage || '' === (string) ( $row['invoice_data'] ?? '' ) ) ) {
			// Paket 4 (LGP-0422-003): Ein Storno ohne Bestellung geht, wenn die Rechnung ihre Daten traegt (Schema 19).
			$absage = InvoiceActions::ohne_bestellung_satz( $nummer, $frage );
		}
		if ( null !== $absage ) {
			echo '<div class="notice notice-info inline" style="margin:0 0 16px;padding:12px"><p style="margin:0">' . esc_html( $absage ) . '</p></div>';
			return;
		}
		$email = $order instanceof \WC_Order ? (string) $order->get_billing_email() : '';
		if ( 'storno' === $frage ) {
			$titel = __( 'Stornorechnung ausstellen', 'saldofest' );
			$satz  = $order instanceof \WC_Order
				? self::storno_rueckfrage_satz( $nummer, $email )
				: sprintf(
					/* translators: %s: invoice number */
					__( 'Die Bestellung zu Rechnung %s ist gelöscht. Es entsteht eine Stornorechnung mit eigener Nummer aus der gespeicherten Rechnung, die sie in voller Höhe aufhebt; versendet wird sie nicht. Zurücknehmen lässt sich das nicht.', 'saldofest' ),
					$nummer
				);
			$aktion = 'saldofest_inv_cancel';
			$feld   = 'sf_storno_confirmed';
			// Paket 4 (LGP-0232-011): ein Verb fuer die Handlung, die eine Nummer zieht - ausstellen.
			/* translators: %s: invoice number */
			$haken = sprintf( __( 'Ja, Stornorechnung zu Rechnung %s ausstellen.', 'saldofest' ), $nummer );
			$warte = __( 'Wird ausgestellt …', 'saldofest' );
		} else {
			$titel  = __( 'Erneut senden', 'saldofest' );
			$satz   = self::versand_rueckfrage_satz( (string) $row['type'], $email );
			$aktion = 'saldofest_inv_resend';
			$feld   = 'sf_versand_confirmed';
			$haken  = sprintf(
				InvoicesRepo::TYPE_CANCELLATION === $row['type']
					/* translators: 1: cancellation number, 2: recipient email */
					? __( 'Ja, Stornorechnung %1$s erneut an %2$s senden.', 'saldofest' )
					/* translators: 1: invoice number, 2: recipient email */
					: __( 'Ja, Rechnung %1$s erneut an %2$s senden.', 'saldofest' ),
				$nummer,
				$email
			);
			$warte = __( 'Wird gesendet …', 'saldofest' );
		}
		echo '<div class="notice notice-warning inline" style="margin:0 0 16px;padding:12px">';
		echo '<p style="margin:0 0 6px"><strong>' . esc_html( $titel ) . '</strong></p>';
		echo '<p style="margin:0 0 8px">' . esc_html( $satz );
		if ( 'versand' === $frage ) {
			echo ' <a href="' . esc_url( (string) OrderLinks::edit_url( (int) $row['woo_order_id'] ) ) . '">' . esc_html__( 'Bestellung öffnen', 'saldofest' ) . '</a>';
		}
		echo '</p>';
		// Paket 3 (LGP-5152-018): Steht die Rechnung schon in einem Stapel bei der Kanzlei, sagt die Rueckfrage es.
		$lauf = 'storno' === $frage ? self::exportiert_in( $row ) : null;
		if ( null !== $lauf ) {
			echo '<p style="margin:0 0 8px">' . esc_html( self::storno_export_satz( $nummer, $lauf ) ) . '</p>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		// Paket 4 (LGP-6005-011): Die Nonce traegt die Rechnung - wie „Erneut versuchen“ seit M-4 die Bestellung.
		wp_nonce_field( $aktion . '_' . (int) $row['id'] );
		echo '<input type="hidden" name="action" value="' . esc_attr( $aktion ) . '" />';
		echo '<input type="hidden" name="id" value="' . esc_attr( (string) (int) $row['id'] ) . '" />';
		echo '<p style="margin:0 0 8px"><label><input type="checkbox" name="' . esc_attr( $feld ) . '" value="1" /> ' . esc_html( $haken ) . '</label></p>';
		echo '<button type="submit" class="button button-primary">' . esc_html( $titel ) . '</button> ';
		echo '<a class="button" href="' . esc_url( AdminPage::url( 'erechnung', array( 'sf_invoice' => (string) (int) $row['id'] ) ) ) . '">' . esc_html__( 'Abbrechen', 'saldofest' ) . '</a>';
		FormRender::submit_guard( $warte );
		echo '</form></div>';
	}

	/**
	 * Der neueste Lauf, in dessen Stapel diese Rechnung steht - oder null (Paket 3, LGP-5152-018).
	 *
	 * Gesucht wird in den Monaten, in denen die Rechnung gebucht sein kann: dem Monat ihrer Ausstellung und dem
	 * Buchungsmonat ihrer Bestellung (Tag der Zahlung, [800]).
	 *
	 * @param array<string, mixed> $row Die Rechnungszeile.
	 * @return array{period: string, run_number: int}|null
	 */
	public static function exportiert_in( array $row ): ?array {
		$perioden = array( (string) ( $row['period'] ?? '' ) );
		$order    = function_exists( 'wc_get_order' ) ? wc_get_order( (int) ( $row['woo_order_id'] ?? 0 ) ) : false;
		$tag      = $order instanceof \WC_Order ? \Saldofest\Extf\Buchungstag::von( $order ) : null;
		if ( null !== $tag ) {
			$perioden[] = ( clone $tag )->setTimezone( new \DateTimeZone( \Saldofest\Export\OrderSnapshots::BUCHUNGSZEITZONE ) )->format( 'Y-m' );
		}
		return \Saldofest\Archiv\StornoNachExport::lauf_mit_rechnung( (string) $row['number'], array_values( array_filter( $perioden ) ) );
	}

	/**
	 * Was ein Storno einer exportierten Rechnung fuer die Kanzlei bedeutet - in der Rueckfrage und danach (Paket 3,
	 * LGP-5152-018).
	 *
	 * Paket 4 (LGP-0423-005, [833]): Der exportierte Verkauf behaelt seine Rechnung als Beleg; die Stornorechnung ist der
	 * Beleg der Erstattung und geht mit ihr in den Stapel ihres Monats. Bis hierher hiess es, ein neuer Lauf buche die
	 * Bestellung ohne Bild, und der Haendler solle die Stornorechnung selbst schicken.
	 *
	 * @param string                                 $nummer Die Rechnungsnummer.
	 * @param array{period: string, run_number: int} $lauf   `exportiert_in()`.
	 */
	public static function storno_export_satz( string $nummer, array $lauf ): string {
		return sprintf(
			/* translators: 1: invoice number, 2: month label, 3: run number */
			__( 'Rechnung %1$s steht im Buchungsstapel für %2$s (Lauf %3$d), den Ihre Kanzlei hat. Dort bleibt sie der Beleg des Verkaufs. Die Stornorechnung ist der Beleg der Erstattung und geht mit ihr in den Stapel des Monats, in dem Sie erstatten – mit ihrem Bild.', 'saldofest' ),
			$nummer,
			Format::month_label( $lauf['period'] ),
			$lauf['run_number']
		);
	}

	/**
	 * Nonce-protected admin-post URL for one invoice action.
	 *
	 * Paket 4 (LGP-6005-011): Die Nonce traegt die Rechnung (`$action . '_' . $id`). Eine Nonce von Rechnung 1 oeffnet
	 * Rechnung 2 nicht mehr - dieselbe Antwort wie M-4 fuer „Erneut versuchen“.
	 *
	 * @param string               $action Action name.
	 * @param int                  $id     Invoice id.
	 * @param array<string, mixed> $args   Extra query args.
	 */
	public static function action_url( string $action, int $id, array $args = array() ): string {
		$url = admin_url( 'admin-post.php?action=' . $action . '&id=' . $id );
		if ( array() !== $args ) {
			$url = add_query_arg( $args, $url );
		}
		return wp_nonce_url( $url, $action . '_' . $id );
	}

	/**
	 * Recipient column: company, or the full name.
	 *
	 * Paket 4 (LGP-5152-021): Hier stand ohne Firma nur der Nachname - „Müller“ statt „Anna Müller“.
	 *
	 * @param mixed $order WC_Order or false.
	 */
	private static function recipient( $order ): string {
		if ( ! $order instanceof \WC_Order ) {
			return '—';
		}
		$company = (string) $order->get_billing_company();
		return '' !== $company ? $company : self::empfaenger_name( (string) $order->get_billing_first_name(), (string) $order->get_billing_last_name() );
	}

	/**
	 * Vor- und Nachname, wie WooCommerce `get_formatted_billing_full_name()` sie fuegt. Rein (LGP-5152-021).
	 *
	 * @param string $vorname  Vorname.
	 * @param string $nachname Nachname.
	 */
	public static function empfaenger_name( string $vorname, string $nachname ): string {
		$name = trim( $vorname . ' ' . $nachname );
		return '' !== $name ? $name : '—';
	}

	/**
	 * Document amount for the UI. The row stores what the document itself
	 * carries, which is positive even for a cancellation (type code 381 is
	 * the reversal, DECISIONS 42). A reader expects to see the direction,
	 * so cancellations are rendered with a minus sign.
	 *
	 * Paket 4 (LGP-0232-008): fuer jeden Betrag des Belegs dieselbe Regel - die Karte zeigte „-119,00 €“ brutto neben
	 * „19,00 €“ Steuer.
	 *
	 * @param array<string, mixed> $row    saldofest_invoices row.
	 * @param string               $spalte Die Betragsspalte.
	 */
	public static function signed_amount( array $row, string $spalte = 'total_gross_cents' ): string {
		$cents = abs( (int) ( $row[ $spalte ] ?? 0 ) );
		if ( InvoicesRepo::TYPE_CANCELLATION === $row['type'] ) {
			$cents = -$cents;
		}
		return Money::format_eur( $cents );
	}
}
