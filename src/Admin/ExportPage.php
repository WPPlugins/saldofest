<?php
/**
 * Tab "Export" (Blaupause 3.5).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Export\CompanionSheet;
use Saldofest\Export\ExportsRepo;
use Saldofest\Export\ExportService;
use Saldofest\Money;
use Saldofest\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the export tab: month select, checklist zone, preview zone,
 * result zone and the list of earlier exports.
 */
final class ExportPage {

	/**
	 * Wie viele Läufe die Ansicht eines Jahres in „Frühere Exporte“ höchstens zeigt (Befund P-7-028; Paket 3,
	 * LGP-0297-003).
	 *
	 * Bis Paket 3 die Grenze von „Alle anzeigen“ über ALLE Läufe - begründet mit „zwölf Monate mal zehn Jahre sind 120
	 * Läufe, selbst wer jeden Monat dreimal exportiert, bleibt darunter“. Die Rechnung übersah, dass die Frist erst mit
	 * dem Jahresende beginnt und bei offener Festsetzung länger läuft (§ 147 Abs. 3 und 4 AO), und hinter der Grenze
	 * führte kein Weg weiter. Jetzt gilt sie je Jahr, und hinter ihr steht der Weg über die Monate - eine Obergrenze bleibt
	 * es, weil eine Abfrage ohne LIMIT über eine Tabelle, die nur wächst, der Fehler ist, den man nicht kommen sieht.
	 */
	private const ALLE_LAEUFE = 500;

	/**
	 * The sentence under a capped list - or `null`.
	 *
	 * A pure rule, so it can be tested without a database: the screen hands
	 * it what it shows and what exists.
	 *
	 * @param int $gezeigt Rows the list really carries.
	 * @param int $gesamt  Runs in the store.
	 */
	public static function kappungssatz( int $gezeigt, int $gesamt ): ?string {
		if ( $gesamt <= $gezeigt ) {
			// A notice that always stands is not read.
			return null;
		}
		return sprintf(
			/* translators: 1: number of runs shown, 2: number of runs in total */
			__( 'Gezeigt werden die %1$s jüngsten von %2$s Läufen.', 'saldofest' ),
			\Saldofest\Format::count( $gezeigt ),
			\Saldofest\Format::count( $gesamt )
		);
	}

	/**
	 * Der Satz unter „Die Einrichtung ist abgeschlossen.“ (Paket 3, LGP-0227-022).
	 *
	 * Hier stand fest „Ihre Kanzleidaten, der Kontenrahmen und alle Konten sind
	 * hinterlegt“ - auch wenn Berater- und Mandantennummer leer blieben, was
	 * der Assistent ausdrücklich erlaubt. Zwei Zonen tiefer meldete dieselbe
	 * Seite dann gelb die Platzhalter 99999/1.
	 *
	 * @param array<string, mixed> $settings Gespeicherte Einstellungen.
	 */
	public static function abschluss_satz( array $settings ): string {
		if ( null === ( $settings['consultant_number'] ?? null ) || null === ( $settings['client_number'] ?? null ) ) {
			return __( 'Der Kontenrahmen und alle Konten sind hinterlegt. Berater- und Mandantennummer fehlen noch: Bis Sie sie unter Einstellungen · Kanzleidaten eintragen, trägt jeder Buchungsstapel die Platzhalter 99999 und 1. Ihre Kanzlei nennt Ihnen die Nummern.', 'saldofest' );
		}
		return __( 'Ihre Kanzleidaten, der Kontenrahmen und alle Konten sind hinterlegt. Sie können sie jederzeit unter Einstellungen ändern — das wirkt auf künftige Exporte.', 'saldofest' );
	}

	/**
	 * Der Wegweiser zum zweiten Assistenten unter „Die Einrichtung ist abgeschlossen.“.
	 *
	 * Das Plugin hat zwei Assistenten; nach dem ersten nannte die Seite nur die Prüfliste als nächsten Schritt, und
	 * dass die E-Rechnung einen eigenen Assistenten im Reiter E-Rechnung hat, sagte kein Weg. Stellt Saldofest schon
	 * Rechnungen aus, gibt es nichts zu weisen.
	 *
	 * @param bool   $rechnungen_aktiv Ob das Rechnungsmodul schon ausstellt.
	 * @param string $ziel             Adresse des Reiters E-Rechnung.
	 * @return string|null HTML-Absatz, schon maskiert, oder null.
	 */
	public static function erechnung_wegweiser( bool $rechnungen_aktiv, string $ziel ): ?string {
		if ( $rechnungen_aktiv ) {
			return null;
		}
		return '<p>' . esc_html__( 'Optional: Ihre Rechnungen als E-Rechnung ausstellen. Dafür führt ein zweiter Assistent im Bereich „E-Rechnung“ durch die Einrichtung – wer in Ihrem Shop die Rechnungen ausstellt, Ihre Rechnungsangaben und eine Testrechnung.', 'saldofest' )
			. ' <a href="' . esc_url( $ziel ) . '">' . esc_html__( 'E-Rechnung einrichten', 'saldofest' ) . '</a></p>';
	}

	/**
	 * Render the export tab for the selected month.
	 */
	public static function render(): void {
		$months    = ExportService::selectable_months();
		$angefragt = isset( $_GET['sf_period'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_period'] ) ) : $months[0]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		// A month outside the selection is replaced by the last closed one,
		// and the page says so, with the limit.
		$fremd  = self::fremder_monat_satz( $angefragt, $months );
		$period = '' === $fremd ? $angefragt : $months[0];
		// The preview computes a month once and shows it at once afterwards,
		// as long as it does not change (`Monatsstand::steht()`, one query).
		// Only before a large month is computed for the first time does the
		// page ask first. When it computes longer than one request may, the
		// preview comes back with `rechnet` - how far it got - and the next
		// request continues there.
		$order_count = \Saldofest\Export\OrderSnapshots::bookable_count( $period );
		$asked       = isset( $_GET['sf_check'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		$heavy       = $order_count > ExportService::PREVIEW_LIMIT && ! $asked && ! \Saldofest\Monatsstand\Monatsstand::steht( $period );
		$preview     = $heavy
			? array(
				'findings'       => array(),
				'blocked'        => false,
				'order_count'    => $order_count,
				'refund_count'   => 0,
				'line_count'     => 0,
				'sum_gross'      => 0,
				'refund_sum'     => 0,
				'per_rate'       => array(),
				'unassignable'   => array(),
				'steuer_je_satz' => array(),
			)
			: ExportService::preview( $period );
		$rechnet     = isset( $preview['rechnet'] ) ? (array) $preview['rechnet'] : null;
		if ( null !== $rechnet ) {
			// The month is counted already (one query), not yet computed.
			$preview['order_count'] = $order_count;
		}
		// No checklist yet: not asked for, or not finished computing.
		$offen      = $heavy || null !== $rechnet;
		$created_id = isset( $_GET['sf_created'] ) ? absint( $_GET['sf_created'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
		// The rules this month deliberately passes over: a released row reads
		// "Freigegeben", not "Blockiert".
		$waived = \Saldofest\Export\ExportWaivers::of( $period );
		// The flag says a notice is due; the sentence comes from the
		// server-side store, so a link cannot put any text into the plugin's
		// own error box.
		$error = isset( $_GET['sf_error'] ) ? Flash::take( 'export' ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.

		// Every notice of this tab carries `inline`: it belongs here, next to
		// what it is about, and WordPress must not move it above the tab bar.
		echo '<div style="margin-top:16px">';
		// A wizard page from an older window was refused; nothing was saved.
		// The sentence stands on the tab the wizard lives on.
		if ( isset( $_GET['sf_einrichtung_fertig'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Die Einrichtung ist bereits abgeschlossen. Die Seite des Assistenten, die Sie abgeschickt haben, stammt aus einem älteren Fenster; gespeichert wurde nichts. Ändern Sie Werte unter Einstellungen.', 'saldofest' ) . '</p></div>';
		}
		// The end of the setup is said, with the next step.
		if ( isset( $_GET['sf_wizard'] ) && 'done' === sanitize_key( wp_unslash( $_GET['sf_wizard'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			echo '<div class="notice notice-success inline" style="padding:16px">';
			echo '<h2 style="margin-top:0">' . esc_html__( 'Die Einrichtung ist abgeschlossen.', 'saldofest' ) . '</h2>';
			echo '<p>' . esc_html( self::abschluss_satz( Settings::all() ) ) . '</p>';
			// Not the order count alone: a month with refunds has something to book.
			if ( ExportService::nothing_to_book( (int) $preview['order_count'], (int) $preview['refund_count'] ) ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: %s: month label like "Juli 2026" */
						__( 'Im zuletzt abgeschlossenen Monat (%s) gibt es keine buchbaren Bestellungen – also keine mit dem Status „In Bearbeitung“, „Abgeschlossen“ oder „Erstattet“. Sobald ein Monat mit Bestellungen vorliegt, erstellen Sie hier den Buchungsstapel — wählen Sie oben einen Monat.', 'saldofest' ),
						\Saldofest\Format::month_label( $period )
					)
				) . '</p>';
			} else {
				// Which month the Kanzlei takes over first is an agreement with her.
				echo '<p>' . esc_html__( 'Nächster Schritt: Prüfliste unten ansehen und den Buchungsstapel erstellen. Ab welchem Monat Ihre Kanzlei ihn übernimmt, sprechen Sie mit ihr ab — einen schon gebuchten Monat importiert sie nicht noch einmal.', 'saldofest' ) . '</p>';
			}
			$wegweiser = self::erechnung_wegweiser( \Saldofest\Invoice\InvoiceSettings::active(), AdminPage::url( 'erechnung', array( 'sf_step' => InvoiceAssistant::erster_schritt() ) ) );
			if ( null !== $wegweiser ) {
				echo wp_kses_post( $wegweiser );
			}
			echo '</div>';
		}
		if ( '' !== $error ) {
			// Plain sentences from ExportActions. One that names
			// "Hilfe & Diagnose" links there.
			echo '<div class="notice notice-error inline" role="alert"><p>' . wp_kses_post( HelpPage::weg( $error ) ) . '</p></div>';
		}
		if ( '' !== $fremd ) {
			echo '<div class="notice notice-warning inline" role="status"><p>' . esc_html( $fremd ) . '</p></div>';
		}
		// The export button met another month than the selection: no batch was
		// created, and the page now shows the selected one.
		$abweichung = isset( $_GET['sf_abweichung'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['sf_abweichung'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ( in_array( $abweichung, $months, true ) && $abweichung !== $period ) {
			echo '<div class="notice notice-warning inline" role="alert"><p>' . esc_html( self::abweichung_satz( $period, $abweichung ) ) . '</p></div>';
		}
		if ( $created_id > 0 ) {
			self::render_success( $created_id );
			self::render_review_callout();
		}
		// Exported months that changed since their run - whichever month is
		// selected, because the checklist of that month is rarely opened again.
		$geaendert = \Saldofest\Export\GeaenderteMonate::liste();
		self::render_geaenderte( $geaendert );
		// And invoices cancelled after the export: count and sum of the month
		// stay the same, so the list above does not see them.
		$stornos = \Saldofest\Archiv\StornoNachExport::liste();
		self::render_stornos( $stornos );

		// --- Header: month selection and primary button -------------------

		/*
		 * ONE form. Selection, "Monat anzeigen" and the export button sit in
		 * it together, so the selection and the exported month cannot differ:
		 * the button names the month the page shows, `period` carries it,
		 * `sf_period` the selection, and when the two differ the server creates
		 * nothing (`ExportActions::absicht()`). The selection does not submit
		 * itself on change (WCAG 2.2 SC 3.2.2). "Monat anzeigen" comes first,
		 * so the Enter key in the selection shows a month and does not export.
		 * `autocomplete="off"` keeps the browser from restoring an old choice
		 * on the way back.
		 */
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_run_export' );
		echo '<input type="hidden" name="action" value="saldofest_run_export" />';
		echo '<input type="hidden" name="period" value="' . esc_attr( $period ) . '" />';
		echo '<label for="sf-period" class="screen-reader-text">' . esc_html__( 'Monat wählen', 'saldofest' ) . '</label>';

		/*
		 * When the selected month has nothing to book, the page says "Wählen
		 * Sie einen anderen Monat" further down, and the focus is on the
		 * selection - declared with `autofocus`, so it works without
		 * JavaScript and under a strict CSP.
		 */
		$zone = self::pruefzone( $offen, (int) $preview['order_count'], (array) $preview['findings'], (int) $preview['refund_count'] );
		$leer = 'leer' === $zone;
		// The answer of the month state, which counts what books - not the number of orders.
		$nichts = isset( $preview['leer'] ) ? (bool) $preview['leer'] : ExportService::nothing_to_book( (int) $preview['order_count'], (int) $preview['refund_count'] );
		echo '<select id="sf-period" name="sf_period" autocomplete="off" aria-describedby="sf-period-hinweis"' . ( $leer ? ' autofocus' : '' ) . '>';
		// A month is written out everywhere ("August 2026"), as in the app, the mails and the sheet. A closed month
		// that has something to book and no batch carries a mark, so a skipped month shows here too - not for a
		// connected shop, whose months the Saldofest-App closes and delivers.
		$ohne_stapel = \Saldofest\Sync\Connection::connected() ? array() : \Saldofest\Export\MonateOhneStapel::liste();
		foreach ( $months as $month ) {
			echo '<option value="' . esc_attr( $month ) . '"' . selected( $period, $month, false ) . '>' . esc_html( self::monat_in_auswahl( $month, in_array( $month, $ohne_stapel, true ) ) ) . '</option>';
		}
		// `formnovalidate`: a required tick in the box below does not stop a look at another month.
		echo '</select> <button type="submit" class="button" name="sf_zeigen" value="1" formnovalidate>' . esc_html__( 'Monat anzeigen', 'saldofest' ) . '</button> ';
		// A disabled button cannot be clicked, so no message could explain it:
		// whatever disables it has a reason, and the reason stands next to it.
		// An exported month that has emptied may get its replacing run - the
		// same question as G11 and the run (`ExportService::leer_veroeffentlichen()`).
		$ersetzt = $nichts && in_array( 'G11', array_column( (array) $preview['findings'], 'code' ), true );
		$grund   = self::sperrgrund( (bool) $preview['blocked'], $offen, (int) $preview['order_count'], (int) $preview['refund_count'], (int) ( $preview['nicht_gebucht'] ?? 0 ), $ersetzt, isset( $preview['leer'] ) ? (bool) $preview['leer'] : null );
		// When the app has delivered the month or is delivering it, the export
		// asks back with what the Kanzlei already has. The box stands open; the
		// server requires the tick.
		$kanzlei_hat = '' === $grund ? self::kanzlei_hat( $period, \Saldofest\Sync\Rueckkanal::dienst( $period ), ExportsRepo::next_run_number( $period ) ) : '';
		if ( '' !== $kanzlei_hat ) {
			if ( isset( $_GET['sf_kanzlei_bestaetigen'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
				echo '<p class="notice notice-error inline" role="alert">' . esc_html__( 'Der Buchungsstapel wurde nicht erstellt: Die Bestätigung fehlte. Setzen Sie das Häkchen unten, wenn Ihre Kanzlei Bescheid weiß.', 'saldofest' ) . '</p>';
			}
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $kanzlei_hat ) . '</p>';
			echo '<p><label><input type="checkbox" name="sf_kanzlei_weiss" value="1" required /> ' . esc_html__( 'Meine Kanzlei weiß Bescheid – diesen Monat trotzdem hier exportieren.', 'saldofest' ) . '</label></p></div>';
		}
		// When the month has a run already, the tab says which header a new one
		// carries - the numbers of the last run or today's - and a different
		// chart of accounts asks for an agreement with the Kanzlei.
		$kopf = '' === $grund ? self::kopf_saetze( \Saldofest\Export\Kopfvergleich::vergleich( \Saldofest\Export\Kopfvergleich::des_laufs( ExportsRepo::newest_for_period( $period ) ), \Saldofest\Settings::all() ) ) : array(
			'nummern' => '',
			'rahmen'  => '',
		);
		if ( '' !== $kopf['nummern'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $kopf['nummern'] ) . '</p>';
			echo '<p><label><input type="checkbox" name="sf_kopf_heute" value="1" /> ' . esc_html__( 'Stattdessen die Nummern von heute verwenden – etwa, weil eine neue Kanzlei diesen Monat übernimmt. Stimmen Sie das mit beiden Kanzleien ab.', 'saldofest' ) . '</label></p></div>';
		}
		if ( '' !== $kopf['rahmen'] ) {
			if ( isset( $_GET['sf_rahmen_bestaetigen'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
				echo '<p class="notice notice-error inline" role="alert">' . esc_html__( 'Der Buchungsstapel wurde nicht erstellt: Die Bestätigung fehlte. Setzen Sie das Häkchen unten, wenn Ihre Kanzlei Bescheid weiß.', 'saldofest' ) . '</p>';
			}
			echo '<div class="notice notice-warning inline"><p>' . esc_html( $kopf['rahmen'] ) . '</p>';
			echo '<p><label><input type="checkbox" name="sf_rahmen_weiss" value="1" required /> ' . esc_html__( 'Meine Kanzlei weiß Bescheid – den neuen Lauf mit den Konten von heute erstellen.', 'saldofest' ) . '</label></p></div>';
		}
		$disabled = '' !== $grund ? ' disabled' : '';
		echo '<button type="submit" class="button button-primary" name="sf_erstellen" value="1"' . esc_attr( $disabled ) . '>' . esc_html( self::knopf_text( $period ) ) . '</button>';
		// A synchronous run must not be startable twice by an impatient second
		// click - only the export button is guarded; "Monat anzeigen" in the
		// same form creates nothing.
		FormRender::submit_guard( __( 'Wird erstellt …', 'saldofest' ), 'sf_erstellen' );
		echo '<p id="sf-period-hinweis" class="description">' . esc_html( trim( self::auswahl_satz() . ' ' . self::ohne_stapel_satz( $ohne_stapel ) ) ) . '</p>';
		echo '</form>';
		if ( '' !== $grund ) {
			// F-P06: a red checklist blocks the export.
			echo '<p' . ( $preview['blocked'] ? ' style="color:#b32d2e"' : ' class="description"' ) . '>' . esc_html( $grund ) . '</p>';
		}
		// The value says which release it was - foreign currency (R6) or data errors.
		$sf_waived   = isset( $_GET['sf_waived'] ) ? sanitize_key( wp_unslash( (string) $_GET['sf_waived'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		$sf_unwaived = isset( $_GET['sf_unwaived'] ) ? sanitize_key( wp_unslash( (string) $_GET['sf_unwaived'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		// A release creates no batch - the sentence says so and names the next step.
		if ( 'datenfehler' === $sf_waived ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: label of the export button, e.g. "Buchungsstapel für Juli 2026 erstellen" */
					__( 'Der Monat ist freigegeben. Erstellt ist damit noch nichts: Drücken Sie jetzt „%s“. Die Bestellungen mit Datenfehlern bleiben darin ungebucht und stehen mit Betrag und Grund auf dem Begleitblatt.', 'saldofest' ),
					self::knopf_text( $period )
				)
			) . '</p></div>';
		} elseif ( null !== $sf_waived ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: label of the export button, e.g. "Buchungsstapel für Juli 2026 erstellen" */
					__( 'Der Monat ist freigegeben. Erstellt ist damit noch nichts: Drücken Sie jetzt „%s“. Die Fremdwährungsbestellungen bleiben darin ungebucht und stehen mit ihrer Nummer auf dem Begleitblatt.', 'saldofest' ),
					self::knopf_text( $period )
				)
			) . '</p></div>';
		}
		if ( 'datenfehler' === $sf_unwaived ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Die Freigabe ist zurückgenommen. Der Monat ist wieder blockiert, bis Sie ihn ohne die Bestellungen mit Datenfehlern freigeben.', 'saldofest' ) . '</p></div>';
		} elseif ( null !== $sf_unwaived ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Die Freigabe ist zurückgenommen. Der Monat ist wieder blockiert; die Fremdwährungsbestellungen zählen wieder mit.', 'saldofest' ) . '</p></div>';
		}
		// An export that would produce the same file writes no run - not an error.
		if ( isset( $_GET['sf_unveraendert'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			$neuester = ExportsRepo::newest_for_period( $period );
			if ( null !== $neuester ) {
				echo '<div class="notice notice-info inline"><p>' . esc_html(
					sprintf(
						/* translators: 1: run number. 2: date and time of that run. */
						__( 'Es ist kein neuer Lauf entstanden: Ein neuer Buchungsstapel ergäbe dieselbe Datei wie Lauf %1$d vom %2$s. Brauchen Sie ihn noch einmal, laden Sie ihn unten unter „Frühere Exporte“ herunter.', 'saldofest' ),
						(int) $neuester['run_number'],
						\Saldofest\Format::datetime_de( (string) $neuester['created_at'] )
					)
				) . '</p></div>';
			}
		}
		// The button met a month that is still computing - not an error, so no red box.
		if ( isset( $_GET['sf_rechnet'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			$satz = $offen
				? __( 'Der Buchungsstapel wurde noch nicht erstellt: Der Monat hat sich seit der Prüfliste geändert und wird neu gerechnet. Sobald die Prüfliste wieder erscheint, erstellen Sie ihn – was schon gerechnet ist, bleibt erhalten.', 'saldofest' )
				: __( 'Der Buchungsstapel wurde noch nicht erstellt: Der Monat hatte sich seit der Prüfliste geändert und ist neu gerechnet. Prüfen Sie die Prüfliste unten und erstellen Sie den Buchungsstapel.', 'saldofest' );
			echo '<div class="notice notice-info inline"><p>' . esc_html( $satz ) . '</p></div>';
		}
		self::render_freigabe_r6( $period, (array) $preview['findings'], $waived );
		self::render_freigabe_datenfehler( $period, (array) $preview['findings'], $waived, (array) ( $preview['datenfehler'] ?? array() ) );

		// --- Zone 1: checklist ---------------------------------------------
		// The heading names the month it judges: the selection that names it
		// is out of view once the page scrolls.
		if ( 'leer' !== $zone ) {
			echo '<h2>' . esc_html(
				sprintf(
					/* translators: %s: month label like "Juli 2026" */
					__( 'Prüfliste für %s', 'saldofest' ),
					\Saldofest\Format::month_label( $period )
				)
			) . '</h2>';
		}
		if ( 'rechnen' === $zone && null !== $rechnet ) {
			// The month computes in sections; what is computed stays. With
			// JavaScript the page continues by itself and reloads when it is
			// done (`js/monatsstand.js`); without, the button remains.
			echo '<div style="padding:16px;background:#fff;border:1px solid #dcdcde;max-width:640px" role="status"';
			self::monatsstand_attribute_drucken( $period, true );
			echo '>';
			echo '<p><strong>' . esc_html__( 'Die Prüfliste wird berechnet.', 'saldofest' ) . '</strong></p>';
			echo '<p><span data-sf-monatsstand-satz>' . esc_html( self::fortschritt_satz( $rechnet, $order_count ) ) . '</span> ' . esc_html__( 'Saldofest rechnet einen großen Monat in Abschnitten, damit Ihr Server nicht überlastet wird; was schon gerechnet ist, bleibt erhalten.', 'saldofest' ) . '</p>';
			echo '<p><a class="button button-primary" data-sf-monatsstand-start href="' . esc_url(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_check'  => '1',
					)
				)
			) . '">' . esc_html__( 'Weiter berechnen', 'saldofest' ) . '</a></p>';
			echo '</div>';
		} elseif ( 'rechnen' === $zone ) {
			// With JavaScript the button computes in place, with progress;
			// without, it reloads the page, which computes within the budget of
			// one request.
			echo '<div style="padding:16px;background:#fff;border:1px solid #dcdcde;max-width:640px" role="status"';
			self::monatsstand_attribute_drucken( $period, false );
			echo '>';
			echo '<p><strong>' . esc_html(
				sprintf(
					/* translators: %s: number of orders */
					_n( 'Dieser Monat enthält %s buchbare Bestellung.', 'Dieser Monat enthält %s buchbare Bestellungen.', $order_count, 'saldofest' ),
					\Saldofest\Format::count( $order_count )
				)
			) . '</strong></p>';
			echo '<p data-sf-monatsstand-satz>' . esc_html__( 'Prüfliste und Vorschau werden deshalb nicht automatisch berechnet — das dauert bei dieser Menge spürbar. Starten Sie die Prüfung, wenn Sie den Export vorbereiten. Sie können die Seite dabei verlassen: Was gerechnet ist, bleibt erhalten.', 'saldofest' ) . '</p>';
			echo '<p><a class="button button-primary" data-sf-monatsstand-start href="' . esc_url(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_check'  => '1',
					)
				)
			) . '">' . esc_html__( 'Prüfliste jetzt berechnen', 'saldofest' ) . '</a></p>';
			echo '</div>';
		} elseif ( 'ohne-befund' === $zone ) {
			echo '<p>' . wp_kses_post( Zustand::pille( 'ok', __( 'Keine Befunde', 'saldofest' ) ) ) . ' ';
			// With a run already, the month is not "ready" but exported - and a
			// new export writes a run only when the file would differ.
			$letzter = ExportsRepo::newest_for_period( $period );
			echo esc_html(
				null === $letzter
					? __( 'Der Monat ist bereit für den Export.', 'saldofest' )
					: sprintf(
						/* translators: 1: run number. 2: date and time of that run. */
						__( 'Exportiert als Lauf %1$d am %2$s – ein neuer Export schreibt nur dann einen Lauf, wenn die Datei eine andere wäre.', 'saldofest' ),
						(int) $letzter['run_number'],
						\Saldofest\Format::datetime_de( (string) $letzter['created_at'] )
					)
			) . '</p>';
		} elseif ( 'befunde' === $zone ) {
			echo '<table class="widefat striped sf-stapel" style="max-width:900px"><thead><tr>';
			echo '<th scope="col" style="width:80px">' . esc_html__( 'Status', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Befund', 'saldofest' ) . '</th><th scope="col" style="width:120px"><span class="screen-reader-text">' . esc_html__( 'Aktion', 'saldofest' ) . '</span></th>';
			echo '</tr></thead><tbody>';
			foreach ( $preview['findings'] as $finding ) {
				// Which of the four states a row is in is decided in one place.
				$stand = self::zeilenstand( (array) $finding, $waived );
				echo '<tr><td>';
				echo wp_kses_post( Zustand::pille( $stand['zustand'], $stand['wort'] ) );
				// A sentence that names "Hilfe & Diagnose" links there.
				echo '</td><td>' . wp_kses_post( HelpPage::weg( (string) $finding['text'] ) );
				// The summary row behind five orders unfolds the rest, each with
				// its way - a hundred orders with the same cause need the list.
				self::weitere_bestellungen( (array) ( $finding['weitere'] ?? array() ) );
				// After a release the finding stays, and its state stands next to
				// it. The word is "freigeben" - not "abschließen" (the close of
				// the month in the app) and not "exportieren" (the button does that).
				if ( 'freigegeben' === $stand['lage'] ) {
					echo ' <em>' . esc_html__( 'Sie haben diesen Monat ohne diese Bestellungen freigegeben — der Export ist deshalb nicht mehr blockiert.', 'saldofest' ) . '</em>';
				}
				echo '</td><td>';
				if ( null !== $finding['fix_url'] ) {
					// The month state stores the way relative to wp-admin; the
					// address is added when shown. The accessible name says what
					// the link is about, so a list of links does not read
					// "Beheben" nine times.
					echo '<a href="' . esc_url( (string) Verweis::absolut( (string) $finding['fix_url'] ) ) . '">' . esc_html( self::handlungswort( (array) $finding, $waived ) )
						. '<span class="screen-reader-text">: ' . esc_html( self::kurzfassung( (string) $finding['text'] ) ) . '</span></a>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		// --- Zone 2: preview -----------------------------------------------
		// Nothing to preview until the checklist has run - a table of zeroes
		// would be a claim, not a preview. The empty-month boxes stand only
		// when the month really has nothing to book and nothing blocks it.
		if ( $nichts && ! $offen && ! $preview['blocked'] && $ersetzt ) {
			// The month was exported and is empty now. "Choose another month"
			// would be wrong here: the Kanzlei still books the old run.
			echo '<div style="margin-top:16px;padding:24px;background:#fff;border:1px solid #dcdcde;max-width:640px">';
			echo '<p><strong>' . esc_html__( 'Im gewählten Monat gibt es keine buchbaren Bestellungen mehr.', 'saldofest' ) . '</strong></p>';
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %s: label of the export button */
					__( 'Ihre Kanzlei hat für diesen Monat aber einen Buchungsstapel mit Umsatz (siehe Prüfliste). War das richtig so – etwa weil eine Bestellung storniert wurde, die weder geliefert noch bezahlt war –, ersetzt „%s“ ihn durch einen Stapel ohne Buchung; das Begleitblatt nennt den Lauf, den er ersetzt. Stimmt die Änderung nicht, korrigieren Sie zuerst die Bestellung in WooCommerce.', 'saldofest' ),
					self::knopf_text( $period )
				)
			) . '</p>';
			echo '</div>';
		} elseif ( $nichts && ! $offen && ! $preview['blocked'] && (int) $preview['order_count'] > 0 ) {
			// Free samples, prizes: orders, but no booking line.
			echo '<div style="margin-top:16px;padding:24px;background:#fff;border:1px solid #dcdcde;max-width:640px">';
			echo '<p><strong>' . esc_html(
				sprintf(
					/* translators: %s: zero as an amount with its currency sign, "0,00 €" */
					__( 'Im gewählten Monat gibt es nichts zu buchen: Die Bestellungen kosten %s und erzeugen keine Buchungszeile.', 'saldofest' ),
					Money::format_eur( 0 )
				)
			) . '</strong></p>';
			echo '</div>';
		} elseif ( $nichts && ! $offen && ! $preview['blocked'] ) {
			echo '<div style="margin-top:16px;padding:24px;background:#fff;border:1px solid #dcdcde;max-width:640px">';
			echo '<p><strong>' . esc_html__( 'Im gewählten Monat gibt es keine buchbaren Bestellungen.', 'saldofest' ) . '</strong></p>';
			// The most common case is the right month with orders still waiting
			// in another status. The three booked statuses stand here, with the
			// German names WooCommerce shows. The focus is on the selection
			// (`autofocus` above).
			echo '<p>' . esc_html__( 'In den Buchungsstapel kommen Bestellungen mit den Status „In Bearbeitung“, „Abgeschlossen“ und „Erstattet“. Wählen Sie oben einen anderen Monat — oder prüfen Sie in WooCommerce, ob die Bestellungen dieses Monats noch offen sind.', 'saldofest' ) . '</p>';
			echo '</div>';
		} elseif ( ! $offen && ! $preview['blocked'] ) {
			echo '<h2>' . esc_html(
				sprintf(
					/* translators: %s: month label like "Juli 2026" */
					__( 'Vorschau für %s', 'saldofest' ),
					\Saldofest\Format::month_label( $period )
				)
			) . '</h2>';
			// The heading carries the month; the table does not repeat it.
			echo '<table class="widefat sf-paar sf-paar-breit" style="max-width:640px"><tbody>';
			self::row( __( 'Bestellungen', 'saldofest' ), \Saldofest\Format::count( (int) $preview['order_count'] ) );
			self::row( __( 'Erstattungen', 'saldofest' ), \Saldofest\Format::count( (int) $preview['refund_count'] ) );
			// Whoever checks a month looks at the sum, not the count of refunds.
			self::row( __( 'Erstattungen (Summe)', 'saldofest' ), Money::format_eur( (int) $preview['refund_sum'] ) );
			self::row( __( 'Buchungszeilen', 'saldofest' ), \Saldofest\Format::count( (int) $preview['line_count'] ) );
			// Named for what it adds up: the order totals, refunds not deducted.
			// The archive below shows another sum (all booking lines); the two
			// labels keep them apart.
			self::row( __( 'Bestellwert brutto (vor Erstattungen)', 'saldofest' ), Money::format_eur( (int) $preview['sum_gross'] ) );
			foreach ( $preview['per_rate'] as $rate => $cents ) {
				// The key carries its percent sign already. The row names the
				// revenue AT this tax rate, so it does not read like a sum that
				// fails to add up.
				self::row(
					sprintf( /* translators: %s: tax rate, already carrying its percent sign */ __( 'davon mit %s Steuer', 'saldofest' ), (string) $rate ),
					Money::format_eur( (int) $cents )
				);
			}
			echo '</tbody></table>';
			self::render_steuer_je_satz( (array) ( $preview['steuer_je_satz'] ?? array() ) );
		}

		// --- Zone 3: earlier exports ---------------------------------------
		// By year and month, with files that exist only in the folder, and one
		// package per year for the Kanzlei.
		self::render_fruehere_exporte( $months, $geaendert, $stornos );
		self::render_waisen( \Saldofest\Archiv\Waisen::finden() );
		echo '</div>';
	}

	/**
	 * "Frühere Exporte": the runs of the chosen view, the ways to all others and the yearly package.
	 *
	 * A capped list says so, with both numbers. Every run stays reachable through year and month, because its files
	 * are in the shop while the retention period runs (§ 147 Abs. 2 and 3 AO, GoBD Rz. 118); the view shown stands as
	 * text, not as a link (`archiv_wege()`).
	 *
	 * Every number cell and its heading are right-aligned with tabular figures (`sf-zahl`); on a narrow screen every
	 * row becomes a block with its labels (`sf-stapel`, `data-label`), so the file links stay in view without
	 * scrolling sideways. Every link names its month and run to a screen reader.
	 *
	 * @param array<int, string>                                 $months    `ExportService::selectable_months()`.
	 * @param array<int, array{period: string, run_number: int}> $geaendert `GeaenderteMonate::liste()`.
	 * @param array<int, array<string, mixed>>                   $stornos   `StornoNachExport::liste()`.
	 */
	private static function render_fruehere_exporte( array $months, array $geaendert, array $stornos ): void {
		$jahre = ExportsRepo::jahre();
		if ( array() === $jahre ) {
			return;
		}
		// Like `sf_period` above: unslash, sanitise, compare. Choosing a view
		// writes nothing and needs no nonce - it is never read raw, though.
		$ansicht = self::archiv_ansicht(
			isset( $_GET['sf_exports_jahr'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['sf_exports_jahr'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
			isset( $_GET['sf_exports_monat'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['sf_exports_monat'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
			$jahre
		);
		$monate  = 'neueste' === $ansicht['art'] ? array() : ExportsRepo::monate_im_jahr( substr( $ansicht['zeitraum'], 0, 4 ) );
		if ( 'monat' === $ansicht['art'] ) {
			// A month shows every one of its runs - their number is fixed, and identical runs are not written.
			$gesamt  = (int) ( $monate[ $ansicht['zeitraum'] ] ?? 0 );
			$exports = ExportsRepo::im_zeitraum( $ansicht['zeitraum'], max( 1, $gesamt ) );
		} elseif ( 'jahr' === $ansicht['art'] ) {
			$gesamt  = (int) $jahre[ $ansicht['zeitraum'] ];
			$exports = ExportsRepo::im_zeitraum( $ansicht['zeitraum'], self::ALLE_LAEUFE );
		} else {
			$gesamt  = array_sum( $jahre );
			$exports = ExportsRepo::all();
		}
		echo '<h2>' . esc_html( self::archiv_titel( $ansicht ) ) . '</h2>';
		// The sum column carries what the Kanzlei sees on import in DATEV and
		// on the companion sheet: "Summe Soll = Summe Haben", the sum of all
		// booking lines of the run - revenue and refund counter-bookings
		// together. The sentence under the table says what it adds up.
		$k_zeitraum = __( 'Zeitraum', 'saldofest' );
		$k_lauf     = __( 'Lauf', 'saldofest' );
		$k_zeilen   = __( 'Zeilen', 'saldofest' );
		$k_summe    = __( 'Summe Soll = Summe Haben', 'saldofest' );
		$k_erstellt = __( 'Erstellt', 'saldofest' );
		$k_stand    = __( 'Stand', 'saldofest' );
		$k_dateien  = __( 'Dateien', 'saldofest' );
		echo '<table class="widefat striped sf-stapel" style="max-width:900px" aria-describedby="sf-exporte-summe"><thead><tr>';
		echo '<th scope="col">' . esc_html( $k_zeitraum ) . '</th><th scope="col" class="sf-zahl">' . esc_html( $k_lauf ) . '</th><th scope="col" class="sf-zahl">' . esc_html( $k_zeilen ) . '</th><th scope="col" class="sf-zahl">' . esc_html( $k_summe ) . '</th><th scope="col">' . esc_html( $k_erstellt ) . '</th><th scope="col">' . esc_html( $k_stand ) . '</th><th scope="col">' . esc_html( $k_dateien ) . '</th>';
		echo '</tr></thead><tbody>';
		// The highest run of a period supersedes the ones below it (4.7);
		// that follows from the rows themselves - no query, no claim. A month
		// that changed since its run says so in its row
		// (`GeaenderteMonate::liste()`), like the head of the tab.
		$newest      = array();
		$fehlt_etwas = false;
		foreach ( $exports as $row ) {
			$period_key            = (string) $row['period'];
			$newest[ $period_key ] = max( (int) ( $newest[ $period_key ] ?? 0 ), (int) $row['run_number'] );
		}
		foreach ( $exports as $row ) {
			// In the clock the companion sheet of the same run names its time in.
			$created = \Saldofest\Format::datetime_de( (string) $row['created_at'] );
			// And with which plugin version - after a fault in the writer this
			// tells which runs it hit. Runs from before schema 18 do not know it.
			$fassung = (string) ( $row['plugin_version'] ?? '' );
			$monat   = \Saldofest\Format::month_label( (string) $row['period'] );
			$run     = (int) $row['run_number'];
			// One month, one spelling: "August 2026", as everywhere.
			echo '<tr><td data-label="' . esc_attr( $k_zeitraum ) . '">' . esc_html( $monat ) . '</td>';
			self::num_cell( \Saldofest\Format::count( $run ), $k_lauf );
			self::num_cell( \Saldofest\Format::count( (int) $row['line_count'] ), $k_zeilen );
			$sum_total = $row['sum_total_cents'] ?? null;
			self::num_cell( null === $sum_total ? '—' : Money::format_eur( (int) $sum_total ), $k_summe );
			// What a screen reader adds to every link of this row.
			$fuer = sprintf(
				/* translators: 1: month like "Juni 2026", 2: run number */
				__( '%1$s, Lauf %2$d', 'saldofest' ),
				$monat,
				$run
			);
			echo '<td data-label="' . esc_attr( $k_erstellt ) . '">' . esc_html( $created );
			if ( '' !== $fassung ) {
				echo '<br /><span class="description">' . esc_html(
					sprintf(
						/* translators: %s: plugin version like 1.0.0 */
						__( 'mit Saldofest %s', 'saldofest' ),
						$fassung
					)
				) . '</span>';
			}
			echo '</td><td data-label="' . esc_attr( $k_stand ) . '">';
			$top_here = (int) $newest[ (string) $row['period'] ];
			$pruefen  = '<a href="' . esc_url( AdminPage::url( 'export', array( 'sf_period' => (string) $row['period'] ) ) ) . '">'
				. esc_html__( 'Stand prüfen', 'saldofest' ) . '<span class="screen-reader-text">: ' . esc_html( $monat ) . '</span></a>';
			if ( $run < $top_here ) {
				echo esc_html(
					sprintf(
						/* translators: %d: run number that replaced this one */
						__( 'überholt durch Lauf %d', 'saldofest' ),
						$top_here
					)
				);
			} elseif ( ! in_array( (string) $row['period'], $months, true ) ) {
				// A run older than the selection has no state to check; its files stay downloadable.
				echo esc_html(
					sprintf(
						/* translators: %s: number of months the selection reaches back */
						__( 'älter als %s Monate', 'saldofest' ),
						\Saldofest\Format::count( ExportService::AUSWAHL_MONATE )
					)
				);
			} elseif ( in_array( (string) $row['period'], array_column( $geaendert, 'period' ), true ) ) {
				echo '<strong>' . esc_html__( 'seit dem Export geändert', 'saldofest' ) . '</strong> · ' . wp_kses_post( $pruefen );
			} elseif ( in_array( (string) $row['period'], array_column( $stornos, 'period' ), true ) ) {
				// An invoice of this run was cancelled since - count and sum stay the same.
				echo '<strong>' . esc_html__( 'Rechnung nach dem Export storniert', 'saldofest' ) . '</strong> · ' . wp_kses_post( $pruefen );
			} else {
				echo wp_kses_post( $pruefen );
			}
			echo '</td><td data-label="' . esc_attr( $k_dateien ) . '">';
			// What is gone is named, not linked.
			$sr = '<span class="screen-reader-text">: ' . esc_html( $fuer ) . '</span>';
			if ( self::vorhanden( $row, 'file_path' ) ) {
				echo '<a href="' . esc_url( self::download_url( (int) $row['id'], 'csv' ) ) . '">' . esc_html__( 'CSV', 'saldofest' ) . wp_kses_post( $sr ) . '</a> · ';
			} else {
				$fehlt_etwas = true;
				echo esc_html__( 'CSV fehlt', 'saldofest' ) . ' · ';
			}
			if ( self::vorhanden( $row, 'companion_path' ) ) {
				echo '<a href="' . esc_url( self::download_url( (int) $row['id'], 'companion' ) ) . '">' . esc_html__( 'Begleitblatt', 'saldofest' ) . wp_kses_post( $sr ) . '</a>';
			} else {
				$fehlt_etwas = true;
				echo esc_html__( 'Begleitblatt fehlt', 'saldofest' );
			}
			// The package is offered here as well as on the success screen: a
			// Kanzlei asking for the images a week later is the ordinary case.
			if ( self::has_package( $row ) ) {
				echo ' · <a href="' . esc_url( self::download_url( (int) $row['id'], 'package' ) ) . '">' . esc_html__( 'Belegbilder-Paket', 'saldofest' ) . wp_kses_post( $sr ) . '</a>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<p id="sf-exporte-summe" class="description">' . esc_html__( '„Summe Soll = Summe Haben“ ist die Kontrollsumme aller Buchungszeilen eines Laufs – Umsätze und Erstattungen zusammen. Dieselbe Zahl sieht Ihre Kanzlei beim Import in DATEV und auf dem Begleitblatt.', 'saldofest' ) . '</p>';
		if ( $fehlt_etwas ) {
			echo '<p class="description">' . esc_html__( '„fehlt“ heißt: Der Lauf steht in der Liste, seine Datei liegt nicht mehr auf dem Server – etwa nach einem Umzug ohne den Upload-Ordner. Ein neuer Export stellt sie nicht wieder her, er wird ein neuer Lauf mit neuer Nummer. Spielen Sie die Sicherung des Upload-Ordners zurück, oder fragen Sie Ihre Kanzlei, ob ihr die Datei noch vorliegt.', 'saldofest' ) . '</p>';
		}
		// The numbers come from the table, not from the limit, so the sentence
		// stays true when the limit changes.
		$kappung = self::kappungssatz( count( $exports ), $gesamt );
		if ( null !== $kappung ) {
			echo '<p class="description">' . esc_html( $kappung . ' ' . self::weiter_satz( $ansicht ) ) . '</p>';
		}
		self::render_archiv_wege( self::archiv_wege( $ansicht, $jahre, $monate ) );
		self::render_jahrespaket( array_keys( $jahre ) );
	}

	/**
	 * Welche Ansicht „Frühere Exporte“ zeigt: die neuesten Laeufe, ein Jahr oder ein Monat (Paket 3, LGP-0297-003).
	 *
	 * Rein. Ein Jahr oder Monat, in dem es keinen Lauf gibt, ist keine Ansicht - die Liste zeigt dann die neuesten.
	 *
	 * @param string             $jahr  Wert von `sf_exports_jahr`, '' ohne.
	 * @param string             $monat Wert von `sf_exports_monat`, '' ohne.
	 * @param array<string, int> $jahre `ExportsRepo::jahre()`.
	 * @return array{art: string, zeitraum: string} `art`: 'neueste', 'jahr' oder 'monat'.
	 */
	public static function archiv_ansicht( string $jahr, string $monat, array $jahre ): array {
		if ( 1 === preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/', $monat, $teile ) && isset( $jahre[ $teile[1] ] ) ) {
			return array(
				'art'      => 'monat',
				'zeitraum' => $monat,
			);
		}
		if ( 1 === preg_match( '/^\d{4}$/', $jahr ) && isset( $jahre[ $jahr ] ) ) {
			return array(
				'art'      => 'jahr',
				'zeitraum' => $jahr,
			);
		}
		return array(
			'art'      => 'neueste',
			'zeitraum' => '',
		);
	}

	/**
	 * Die Wege zu allen Laeufen: je Jahr, und im gewaehlten Jahr je Monat - jede Ansicht, die es gibt, ausser der
	 * gezeigten (Paket 3, LGP-0297-003). Die gezeigte steht ohne Ziel da (`args` null): ein Link auf die Liste, die man
	 * gerade liest, ist eine Sackgasse.
	 *
	 * Rein. Jeder Lauf ist so erreichbar: Ein Jahr zeigt bis zu `ALLE_LAEUFE`, ein Monat jeden seiner Laeufe, und jeder
	 * Monat mit einem Lauf steht in der Monatszeile seines Jahres.
	 *
	 * @param array{art: string, zeitraum: string} $ansicht `archiv_ansicht()`.
	 * @param array<string, int>                   $jahre   `ExportsRepo::jahre()`.
	 * @param array<string, int>                   $monate  `ExportsRepo::monate_im_jahr()` des gezeigten Jahres - leer bei 'neueste'.
	 * @return array{jahre: array<int, array{text: string, args: array<string, string>|null}>, monate: array<int, array{text: string, args: array<string, string>|null}>}
	 */
	public static function archiv_wege( array $ansicht, array $jahre, array $monate ): array {
		$wege = array(
			'jahre'  => array(
				array(
					'text' => __( 'Neueste', 'saldofest' ),
					'args' => 'neueste' === $ansicht['art'] ? null : array(),
				),
			),
			'monate' => array(),
		);
		foreach ( $jahre as $jahr => $zahl ) {
			$wege['jahre'][] = array(
				'text' => self::mit_zahl( (string) $jahr, (int) $zahl ),
				'args' => 'jahr' === $ansicht['art'] && (string) $jahr === $ansicht['zeitraum'] ? null : array( 'sf_exports_jahr' => (string) $jahr ),
			);
		}
		foreach ( $monate as $monat => $zahl ) {
			$wege['monate'][] = array(
				'text' => self::mit_zahl( \Saldofest\Format::month_label( (string) $monat ), (int) $zahl ),
				'args' => 'monat' === $ansicht['art'] && (string) $monat === $ansicht['zeitraum'] ? null : array( 'sf_exports_monat' => (string) $monat ),
			);
		}
		return $wege;
	}

	/**
	 * Die Ueberschrift der Liste - mit der Ansicht, wenn es nicht die neuesten sind.
	 *
	 * @param array{art: string, zeitraum: string} $ansicht `archiv_ansicht()`.
	 */
	public static function archiv_titel( array $ansicht ): string {
		if ( 'neueste' === $ansicht['art'] ) {
			return __( 'Frühere Exporte', 'saldofest' );
		}
		return sprintf(
			/* translators: %s: the year ("2025") or the month ("März 2025") the list shows */
			__( 'Frühere Exporte – %s', 'saldofest' ),
			'monat' === $ansicht['art'] ? \Saldofest\Format::month_label( $ansicht['zeitraum'] ) : $ansicht['zeitraum']
		);
	}

	/**
	 * Der Satz hinter einer gekappten Liste: wo die uebrigen Laeufe stehen.
	 *
	 * @param array{art: string, zeitraum: string} $ansicht `archiv_ansicht()`.
	 */
	public static function weiter_satz( array $ansicht ): string {
		return 'jahr' === $ansicht['art']
			? __( 'Die übrigen finden Sie über die Monate darunter.', 'saldofest' )
			: __( 'Ältere finden Sie über die Jahre darunter.', 'saldofest' );
	}

	/**
	 * „2025 (40 Läufe)“.
	 *
	 * @param string $text Jahr oder Monat.
	 * @param int    $zahl Laeufe.
	 */
	private static function mit_zahl( string $text, int $zahl ): string {
		return sprintf(
			/* translators: 1: year or month, 2: number of runs */
			_n( '%1$s (%2$s Lauf)', '%1$s (%2$s Läufe)', $zahl, 'saldofest' ),
			$text,
			\Saldofest\Format::count( $zahl )
		);
	}

	/**
	 * Die Wege als Navigation: die gezeigte Ansicht als Text mit `aria-current`, alle anderen als Link.
	 *
	 * @param array{jahre: array<int, array{text: string, args: array<string, string>|null}>, monate: array<int, array{text: string, args: array<string, string>|null}>} $wege `archiv_wege()`.
	 */
	private static function render_archiv_wege( array $wege ): void {
		echo '<nav class="sf-archiv-wege" aria-label="' . esc_attr__( 'Frühere Exporte nach Zeitraum', 'saldofest' ) . '">';
		foreach ( array(
			'jahre'  => __( 'Nach Jahr:', 'saldofest' ),
			'monate' => __( 'Nach Monat:', 'saldofest' ),
		) as $gruppe => $wort ) {
			if ( array() === $wege[ $gruppe ] ) {
				continue;
			}
			$teile = array();
			foreach ( $wege[ $gruppe ] as $weg ) {
				$teile[] = null === $weg['args']
					? '<strong aria-current="page">' . esc_html( $weg['text'] ) . '</strong>'
					: '<a href="' . esc_url( AdminPage::url( 'export', $weg['args'] ) ) . '">' . esc_html( $weg['text'] ) . '</a>';
			}
			echo '<p>' . esc_html( $wort ) . ' ' . wp_kses_post( implode( ' · ', $teile ) ) . '</p>';
		}
		echo '</nav>';
	}

	/**
	 * Das Jahrespaket fuer die Kanzlei - ein Download je Jahr (Paket 3, LGP-0423-011).
	 *
	 * @param array<int, string|int> $jahre Die Jahre mit Laeufen, neueste zuerst.
	 */
	private static function render_jahrespaket( array $jahre ): void {
		$links = array();
		foreach ( $jahre as $jahr ) {
			$links[] = '<a href="' . esc_url( \Saldofest\Archiv\Jahrespaket::url( (string) $jahr ) ) . '">' . esc_html(
				sprintf(
					/* translators: %s: year */
					__( 'Jahrespaket %s (ZIP)', 'saldofest' ),
					(string) $jahr
				)
			) . '</a>';
		}
		echo '<h3>' . esc_html__( 'Jahrespaket für Ihre Kanzlei', 'saldofest' ) . '</h3>';
		echo '<p>' . wp_kses_post( implode( ' · ', $links ) ) . '</p>';
		echo '<p class="description" style="max-width:900px">' . esc_html__( 'Für die Jahresabstimmung im Januar: je Monat der gültige Buchungsstapel mit seinem Begleitblatt, frühere Läufe in einem eigenen Ordner, und eine Jahresübersicht (PDF und CSV) mit dem gültigen Lauf, Soll und Haben, dem Saldo je Gegenkonto, OSS je Land und der Prüfsumme jedes Monats. Belegbilder-Pakete liegen nicht darin – sie bleiben oben je Lauf herunterladbar.', 'saldofest' ) . '</p>';
	}

	/**
	 * Dateien im Exportordner, die keine Zeile der Liste kennt (Paket 3, LGP-0422-014).
	 *
	 * Nach einer zurueckgespielten Datenbanksicherung vergass die Liste jeden Lauf, der danach entstand - seine Dateien
	 * lagen weiter im Ordner, und die Kanzlei hatte sie. Seit der naechste Lauf diese Dateien mitzaehlt, sprang die Liste
	 * von Lauf 1 auf Lauf 3, ohne zu sagen, wo Lauf 2 ist. Hier steht er, mit Download.
	 *
	 * @param array<int, array{name: string, art: string, period: string, run_number: int}> $waisen `Waisen::finden()`.
	 */
	public static function render_waisen( array $waisen ): void {
		if ( array() === $waisen ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Dateien ohne Eintrag in der Liste', 'saldofest' ) . '</h3>';
		echo '<p class="description" style="max-width:900px">' . esc_html__( 'Im Exportordner liegen Dateien zu Läufen, die die Liste oben nicht kennt – meist nach dem Zurückspielen einer Datenbanksicherung. Ihre Kanzlei hat diese Läufe womöglich schon. Ein neuer Lauf desselben Monats bekommt deshalb eine höhere Nummer, nie dieselbe. Gleichen Sie mit Ihrer Kanzlei ab, welcher Stapel bei ihr gebucht ist.', 'saldofest' ) . '</p>';
		echo '<table class="widefat striped sf-waisen" style="max-width:900px"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Zeitraum', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Lauf', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Art', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Datei', 'saldofest' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $waisen as $waise ) {
			$name = \Saldofest\Export\Dateinamen::ausgeliefert( $waise['name'], $waise['name'] );
			echo '<tr><td>' . esc_html( \Saldofest\Format::month_label( $waise['period'] ) ) . '</td><td>' . esc_html( (string) $waise['run_number'] ) . '</td><td>' . esc_html( \Saldofest\Archiv\Waisen::art_wort( $waise['art'] ) ) . '</td>';
			echo '<td><a href="' . esc_url( \Saldofest\Download::waisen_url( $waise['name'] ) ) . '">' . esc_html( $name ) . '</a></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Rechnungen, die in einem exportierten Stapel stehen und danach storniert wurden - oder nichts (Paket 3, LGP-5152-018).
	 *
	 * Ein Storno aendert weder die Zahl der Bestellungen noch die Summe eines Monats; der Hinweis auf geaenderte Monate
	 * schwieg deshalb. Paket 4 (LGP-0423-005, [833]): Gemeldet wird nur noch eine Erstattung, die im Stapel unter der
	 * Rechnung steht - ein neuer Lauf bucht sie unter der Stornorechnung, mit ihrem Bild; der Verkauf behaelt seine
	 * Rechnung als Beleg.
	 *
	 * @param array<int, array{period: string, run_number: int, rechnung: string, storno: string}> $stornos `StornoNachExport::liste()`.
	 */
	public static function render_stornos( array $stornos ): void {
		if ( array() === $stornos ) {
			return;
		}
		echo '<div class="notice notice-warning inline" data-sf-storno-nach-export style="padding:8px 12px">';
		foreach ( $stornos as $storno ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: invoice number, 2: number of the cancellation, 3: month label, 4: run number */
					__( 'Rechnung %1$s ist nach dem Export storniert (Stornorechnung %2$s). Im Buchungsstapel für %3$s, Lauf %4$d, den Ihre Kanzlei hat, steht die Erstattung noch unter der Rechnung – in einem neuen Lauf steht sie unter der Stornorechnung, und deren Bild liegt im Paket.', 'saldofest' ),
					$storno['rechnung'],
					$storno['storno'],
					\Saldofest\Format::month_label( $storno['period'] ),
					$storno['run_number']
				)
			) . ' <a href="' . esc_url( AdminPage::url( 'export', array( 'sf_period' => $storno['period'] ) ) ) . '">' . esc_html__( 'Was ein neuer Lauf ändert, steht in der Prüfliste des Monats.', 'saldofest' ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Der Hinweis auf exportierte Monate, die sich seit ihrem Lauf geaendert haben - oder nichts (Paket 3, [821];
	 * LGP-0222-006).
	 *
	 * Er sagt nicht „neu exportieren“: Was zu tun ist, haengt am Fall - eine Stornierung, eine Korrektur, eine
	 * nachgetragene Bestellung -, und genau das erklaert G11 in der Pruefliste des Monats. Der Hinweis fuehrt dorthin.
	 *
	 * @param array<int, array{period: string, run_number: int}> $geaendert `GeaenderteMonate::liste()`.
	 */
	public static function render_geaenderte( array $geaendert ): void {
		if ( array() === $geaendert ) {
			return;
		}
		$links = array();
		foreach ( $geaendert as $monat ) {
			$links[] = '<a href="' . esc_url( AdminPage::url( 'export', array( 'sf_period' => (string) $monat['period'] ) ) ) . '">'
				. esc_html(
					sprintf(
						/* translators: 1: month label like "Juni 2026", 2: run number */
						__( '%1$s (Lauf %2$d)', 'saldofest' ),
						\Saldofest\Format::month_label( (string) $monat['period'] ),
						(int) $monat['run_number']
					)
				) . '</a>';
		}
		echo '<div class="notice notice-warning inline" data-sf-geaendert style="padding:8px 12px"><p>';
		$satz = esc_html(
			/* translators: %s: linked months with their run numbers */
			_n(
				'Seit seinem Export geändert: %s. Der Buchungsstapel bei Ihrer Kanzlei passt nicht mehr zu den Bestellungen dieses Monats. Was sich geändert hat und was zu tun ist, steht in seiner Prüfliste.',
				'Seit ihrem Export geändert: %s. Die Buchungsstapel bei Ihrer Kanzlei passen nicht mehr zu den Bestellungen dieser Monate. Was sich geändert hat und was zu tun ist, steht in der Prüfliste des jeweiligen Monats.',
				count( $geaendert ),
				'saldofest'
			)
		);
		// Der Satz ist escapt, jeder Link oben auch - zusammengesetzt wird erst danach.
		echo wp_kses_post( sprintf( $satz, \Saldofest\Format::enumerate( $links ) ) );
		echo '</p></div>';
	}

	/**
	 * Ob ein Stapel der erste des Shops ist - nur dann gilt Copy C1 (Blaupause 3.14, DECISIONS [15]).
	 *
	 * LGP-6007-015: Die Laufnummer allein sagt das nicht; sie zählt je Monat. Erster ist der erste Lauf, wenn es außer ihm
	 * keinen Stapel gibt.
	 *
	 * @param int $run     Laufnummer des Stapels in seinem Monat.
	 * @param int $exporte Zahl aller Stapel des Shops (`ExportsRepo::count()`), diesen eingeschlossen.
	 */
	public static function erster_stapel( int $run, int $exporte ): bool {
		return 1 === $run && 1 === $exporte;
	}

	/**
	 * Success area with copy C1 (Blaupause 3.14) and download rows.
	 *
	 * The first batch gets the first-time wording and the advice to agree the
	 * first month with the Kanzlei; any later batch states its run instead.
	 * When the month had payments through PayPal, Stripe or Klarna, one more
	 * sentence says what the batch does not contain and who delivers it
	 * (`gebuehren_satz()`).
	 *
	 * @param int $export_id Row id in saldofest_exports.
	 */
	private static function render_success( int $export_id ): void {
		$row = ExportsRepo::find( $export_id );
		if ( null === $row ) {
			return;
		}
		[ $y, $m ]   = explode( '-', (string) $row['period'] );
		$month_label = \Saldofest\Format::month_label( (string) $row['period'] );
		$run         = (int) $row['run_number'];
		// The run number counts per month, so it alone does not tell the
		// first batch: first is the run next to which no other batch exists.
		$erster = self::erster_stapel( $run, ExportsRepo::count() );
		echo '<div class="notice notice-success inline" style="padding:16px">';
		if ( $erster ) {
			echo '<h2 style="margin-top:0">' . esc_html__( 'Ihr erster Buchungsstapel ist fertig.', 'saldofest' ) . '</h2>';
		} else {
			echo '<h2 style="margin-top:0">' . esc_html__( 'Ihr Buchungsstapel ist fertig.', 'saldofest' ) . '</h2>';
		}
		$warnings    = json_decode( (string) ( $row['warnings_json'] ?? '' ), true );
		$warnings    = is_array( $warnings ) ? $warnings : array();
		$ausgenommen = array() !== array_filter( $warnings, static fn( $w ): bool => is_string( $w ) && str_starts_with( $w, ExportService::ausgenommen_kern() ) );
		echo '<p>' . esc_html( self::erfolg_satz( (int) $row['line_count'], $month_label, $ausgenommen ) ) . '</p>';
		if ( $run > 1 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: run number, 2: number of the run it replaces */
					__( 'Wiederholungslauf Nr. %1$d — er ersetzt Lauf %2$d, und das Begleitblatt sagt es. Geben Sie ihn Ihrer Kanzlei mit diesem Hinweis: Den Stapel aus Lauf %2$d vor dem Import löschen oder, wenn er schon festgeschrieben ist, per Generalumkehr stornieren – sonst steht jeder Umsatz zweimal in der Buchhaltung. Frühere Läufe bleiben unverändert unter „Frühere Exporte“ verfügbar.', 'saldofest' ),
					$run,
					$run - 1
				)
			) . '</p>';
		}
		echo '<p><strong>' . esc_html__( 'So geben Sie den Buchungsstapel weiter:', 'saldofest' ) . '</strong> ';
		if ( $erster ) {
			// Only on the first batch: the account mapping is the merchant's
			// decision, and the Kanzlei should see it once; and the first month
			// is an agreement - a month she booked another way would stand twice.
			echo esc_html__( 'Senden Sie die CSV-Datei zusammen mit dem Begleitblatt an Ihre Kanzlei — sie importiert den Stapel in DATEV. Beim ersten Mal empfiehlt sich ein kurzer Kontrollblick der Kanzlei auf die Kontenzuordnung (steht im Begleitblatt). Sprechen Sie dabei ab, ab welchem Monat sie den Stapel übernimmt: Einen Monat, den sie schon auf anderem Weg gebucht hat, importiert sie nicht noch einmal.', 'saldofest' ) . '</p>';
		} else {
			echo esc_html__( 'Senden Sie die CSV-Datei zusammen mit dem Begleitblatt an Ihre Kanzlei — sie importiert den Stapel in DATEV.', 'saldofest' ) . '</p>';
		}
		// Opening and saving the file in Excel changes date fields; the file
		// goes to the Kanzlei unchanged.
		echo '<p>' . esc_html__( 'Die CSV-Datei geht unverändert an die Kanzlei. Öffnen und speichern Sie sie nicht in Excel: Excel verändert dabei Datumsfelder, und DATEV liest die Datei danach anders.', 'saldofest' ) . '</p>';
		$gebuehren = self::gebuehren_satz(
			array_keys( AbgleichTab::psp_zahlungen( (string) $row['period'] )['counts'] ),
			$month_label,
			\Saldofest\Sync\Connection::connected()
		);
		if ( null !== $gebuehren ) {
			echo '<p>' . esc_html( $gebuehren ) . ' <a href="' . esc_url( AdminPage::url( 'abgleich' ) ) . '">' . esc_html__( 'Zum Abgleich', 'saldofest' ) . '</a></p>';
		}
		echo '<p>';
		echo '<a class="button button-primary" href="' . esc_url( self::download_url( $export_id, 'csv' ) ) . '">';
		echo esc_html(
			sprintf(
				/* translators: %s: file name of the booking batch */
				__( '%s herunterladen', 'saldofest' ),
				\Saldofest\Export\Dateinamen::ausgeliefert( (string) ( $row['file_path'] ?? '' ), \Saldofest\Export\Dateinamen::stapel( $y, $m, (int) $row['run_number'] ) )
			)
		) . '</a> ';
		echo '<a class="button" href="' . esc_url( self::download_url( $export_id, 'companion' ) ) . '">' . esc_html__( 'Begleitblatt (PDF)', 'saldofest' ) . '</a>';
		if ( self::has_package( $row ) ) {
			echo ' <a class="button" href="' . esc_url( self::download_url( $export_id, 'package' ) ) . '">';
			echo esc_html(
				sprintf(
					/* translators: %s: file name of the receipt image package */
					__( '%s herunterladen', 'saldofest' ),
					\Saldofest\Export\Dateinamen::ausgeliefert( (string) ( $row['package_path'] ?? '' ), \Saldofest\Export\Dateinamen::paket( $y, $m, (int) $row['run_number'] ) )
				)
			) . '</a>';
			echo '</p><p class="description">' . esc_html__( 'Die ZIP-Datei wird unentpackt über DATEV Belegtransfer verarbeitet, aus einem Verzeichnis, das dort als XML-Schnittstelle eingerichtet ist. Sie enthält denselben Buchungsstapel wie die CSV-Datei; importiert wird er nur einmal. Alternativ importiert Ihre Kanzlei weiterhin nur die CSV-Datei — das Paket ist ein Angebot, keine Voraussetzung.', 'saldofest' );
		}
		echo '</p>';
		// What the run left out or could not do: a failed image package
		// (F-P14), invoice images that changed or vanished, and what a released
		// month does not contain. Recognised by the core of the sentence,
		// printed in the stored version, which carries the cause of this run.
		if ( array() !== $warnings ) {
			$kerne = array( ExportService::ausgenommen_kern(), ExportService::package_failed_core(), ExportService::bild_warnung_kern() );
			foreach ( $kerne as $core ) {
				foreach ( $warnings as $warning ) {
					if ( is_string( $warning ) && str_starts_with( $warning, $core ) ) {
						echo '<p class="notice notice-warning inline" style="margin:8px 0;padding:8px 12px">';
						echo esc_html( $warning ) . '</p>';
						break;
					}
				}
			}
		}
		echo '</div>';
	}

	/**
	 * The sentence about fees and payouts on the success screen - or null
	 * when the month had no payment through PayPal, Stripe or Klarna.
	 *
	 * The batch books the revenue of the orders; the fees the providers kept
	 * and their payouts are not in it. A merchant who reads "fertig" at this
	 * moment would believe the Kanzlei now has everything. The sentence says
	 * what is missing and who delivers it: the Kanzlei from the providers'
	 * statements, or the Abgleich as finished booking lines.
	 *
	 * @param array<int, string> $anbieter    Provider kinds with payments in the month (`paypal`, `stripe`, `klarna`).
	 * @param string             $monat       Month label like "Juli 2026".
	 * @param bool               $verbunden   Whether the shop is connected to the app.
	 */
	public static function gebuehren_satz( array $anbieter, string $monat, bool $verbunden ): ?string {
		$namen = array();
		foreach ( \Saldofest\Extf\PaymentGateways::PSP_KINDS as $art ) {
			if ( in_array( $art, $anbieter, true ) ) {
				$namen[] = \Saldofest\Extf\PaymentGateways::label( $art );
			}
		}
		if ( array() === $namen ) {
			return null;
		}
		$liste = \Saldofest\Format::enumerate( $namen );
		if ( $verbunden ) {
			return sprintf(
				/* translators: 1: month label like "Juli 2026", 2: provider list like "PayPal und Stripe" */
				__( 'Im %1$s gingen Zahlungen über %2$s ein. Deren Gebühren und Auszahlungen stehen nicht in diesem Buchungsstapel – sie kommen mit dem Abgleich: im Buchungsstapel aus der Saldofest-App, sobald der Monat dort abgeschlossen ist.', 'saldofest' ),
				$monat,
				$liste
			);
		}
		return sprintf(
			/* translators: 1: month label like "Juli 2026", 2: provider list like "PayPal und Stripe" */
			__( 'Im %1$s gingen Zahlungen über %2$s ein. Deren Gebühren und Auszahlungen stehen nicht in diesem Buchungsstapel – Ihre Kanzlei bucht sie aus den Abrechnungen der Anbieter, oder der Abgleich liefert sie als fertige Buchungszeilen.', 'saldofest' ),
			$monat,
			$liste
		);
	}

	/**
	 * Review callout under the success surface (Blaupause 3.9: second
	 * successful export, no red event for 7 days, max 3 lifetime displays,
	 * never a modal).
	 *
	 * The sentence carries its condition ("Haben Sie es aus dem
	 * WordPress-Verzeichnis installiert"), because the review page exists only
	 * for a plugin listed there.
	 */
	private static function render_review_callout(): void {
		if ( ! SupportActions::review_armed() ) {
			return;
		}
		$later  = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_review_later' ), 'saldofest_review_later' );
		$optout = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_review_optout' ), 'saldofest_review_optout' );
		echo '<div class="notice notice-info inline" style="padding:12px;margin-top:12px"><p>';
		echo esc_html( self::bewertung_satz( ExportsRepo::count_periods() ) ) . ' ';
		echo '<a class="button" href="https://wordpress.org/support/plugin/saldofest/reviews/#new-post" target="_blank" rel="noopener">' . esc_html__( 'Bewertung schreiben', 'saldofest' ) . '</a> ';
		echo '<a href="' . esc_url( $later ) . '">' . esc_html__( 'Später', 'saldofest' ) . '</a> · ';
		echo '<a href="' . esc_url( $optout ) . '">' . esc_html__( 'Nicht mehr fragen', 'saldofest' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * The sentence of the review callout: one batch per month, so the count
	 * is of months, each with its own batch.
	 *
	 * @param int $monate Distinct months exported so far, two or more when the callout shows.
	 */
	public static function bewertung_satz( int $monate ): string {
		return sprintf(
			/* translators: %s: number of distinct months exported so far, always two or more */
			_n(
				'Saldofest hat jetzt für %s Monat einen Buchungsstapel erstellt. Wenn Saldofest Ihnen Arbeit erspart, freut uns das. Haben Sie es aus dem WordPress-Verzeichnis installiert, hilft eine Bewertung dort anderen Händlern, es zu finden.',
				'Saldofest hat jetzt für %s Monate je einen Buchungsstapel erstellt. Wenn Saldofest Ihnen Arbeit erspart, freut uns das. Haben Sie es aus dem WordPress-Verzeichnis installiert, hilft eine Bewertung dort anderen Händlern, es zu finden.',
				$monate,
				'saldofest'
			),
			\Saldofest\Format::count( $monate )
		);
	}

	/**
	 * Nonce-protected download URL (Blaupause 7.7).
	 *
	 * @param int    $id   Export id.
	 * @param string $kind File kind: csv, companion or package.
	 */
	private static function download_url( int $id, string $kind ): string {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=saldofest_download&id=' . $id . '&kind=' . $kind ),
			\Saldofest\Download::nonce_aktion( $kind, (string) $id )
		);
	}

	/**
	 * Does this export row still have a Belegbilder package on disk?
	 *
	 * Befund A1-14: the success screen and the list of earlier exports asked
	 * different questions - the list asked none at all. One question, one
	 * place: a path that is set and a file that is readable.
	 *
	 * Die zweite Haelfte zaehlt, weil eine Datei verschwinden kann, waehrend
	 * die Zeile bleibt - ein Handgriff des Haendlers, ein Umzug, ein
	 * Sicherungslauf, der das Verzeichnis nicht mitnimmt. `Download::handle()`
	 * antwortet auf eine fehlende Datei mit 410, und die Liste soll sie gar
	 * nicht erst anbieten.
	 *
	 * Befund C5-15: hier stand "retention deletes the images while the row
	 * stays (4.11)". Einen solchen Lauf gibt es im Plugin nicht, und 4.11
	 * beschreibt den E-Rechnungs-EMPFANG des Dienstes, nicht die lokalen
	 * Belegbilder-Pakete. Der Grund fuer diese Pruefung ist richtig, seine
	 * Begruendung war es nicht.
	 *
	 * @param array<string, mixed> $row Row from saldofest_exports.
	 */
	private static function has_package( array $row ): bool {
		return self::vorhanden( $row, 'package_path' );
	}

	/**
	 * Liegt die Datei einer Spalte noch lesbar in der Ablage (Paket 3, LGP-5151-012)?
	 *
	 * Gefragt wird dieselbe Tuer, durch die der Download geht (`Storage::open()`): Was sie nicht oeffnet, bietet die Liste
	 * nicht an. Bis hierher galt das nur fuer das Paket, und das mit `is_readable()` auf dem Wert der Datenbank.
	 *
	 * @param array<string, mixed> $row    Zeile aus saldofest_exports.
	 * @param string               $spalte `file_path`, `companion_path` oder `package_path`.
	 */
	private static function vorhanden( array $row, string $spalte ): bool {
		$path = (string) ( $row[ $spalte ] ?? '' );
		return '' !== $path && null !== \Saldofest\Export\Storage::open( $path );
	}

	/**
	 * One preview table row.
	 *
	 * @param string $label Row label.
	 * @param string $value Right-aligned value.
	 */
	private static function row( string $label, string $value ): void {
		echo '<tr><td>' . esc_html( $label ) . '</td><td class="sf-zahl">' . esc_html( $value ) . '</td></tr>';
	}

	/**
	 * Die Umsatzsteuer je Steuersatz in der Vorschau - dieselbe Tabelle wie auf dem Begleitblatt, vor dem Export.
	 *
	 * Der Stapel bucht je Bestellung und Satz das Brutto auf ein Automatikkonto, und DATEV rechnet die Steuer aus jeder
	 * Zeile; WooCommerce rundet sie je Position. Bei Nettopreisen mit vielen Positionen weist die Rechnung deshalb einige
	 * Cent mehr Steuer aus, als DATEV bucht. Der Monatsstand rechnet den Unterschied je Satz (`Export\SteuerJeSatz`);
	 * hier wird er nur gedruckt, mit denselben Zeilen (`Companion::steuer_zeilen()`, ab 1,00 € je Satz) und denselben
	 * Spalten wie auf dem Blatt. Der Satz darunter spricht den Haendler an - ueber § 14c UStG urteilt seine Kanzlei,
	 * das Blatt sagt es ihr. Ohne Zeile keine Tabelle.
	 *
	 * @param array<int, array<string, mixed>> $je_satz Je Satz `satz`, `brutto`, `steuer_datev`, `steuer_shop` (Cent).
	 */
	public static function render_steuer_je_satz( array $je_satz ): void {
		$zeilen = \Saldofest\Export\Companion::steuer_zeilen( $je_satz );
		if ( array() === $zeilen ) {
			return;
		}
		$koepfe = array(
			__( 'Steuersatz', 'saldofest' ),
			__( 'Brutto der Zeilen', 'saldofest' ),
			__( 'Steuer laut DATEV', 'saldofest' ),
			__( 'Steuer laut Bestellungen', 'saldofest' ),
			__( 'Differenz', 'saldofest' ),
		);
		echo '<h3>' . esc_html__( 'Umsatzsteuer je Steuersatz', 'saldofest' ) . '</h3>';
		echo '<table class="widefat striped sf-stapel" style="max-width:860px" aria-describedby="sf-steuer-je-satz"><thead><tr>';
		foreach ( $koepfe as $i => $kopf ) {
			echo '<th scope="col"' . ( 0 === $i ? '' : ' class="sf-zahl"' ) . '>' . esc_html( $kopf ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $zeilen as $zellen ) {
			echo '<tr><td data-label="' . esc_attr( $koepfe[0] ) . '">' . esc_html( (string) $zellen[0] ) . '</td>';
			foreach ( array_slice( $koepfe, 1, null, true ) as $i => $kopf ) {
				self::num_cell( (string) ( $zellen[ $i ] ?? '' ), $kopf );
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description" id="sf-steuer-je-satz">' . esc_html(
			sprintf(
				/* translators: %s: the difference per tax rate from which a line is shown, e.g. "1,00 €" */
				__( 'Eine Zeile steht je Steuersatz, sobald die Steuer, die DATEV aus den Buchungszeilen rechnet, um %s oder mehr von der Steuer Ihrer Bestellungen abweicht; die Differenz ist DATEV minus Bestellungen. WooCommerce rundet die Steuer je Position, DATEV je Buchungszeile. Ob ein Unterschied nach § 14c UStG geschuldet ist, beurteilt Ihre Kanzlei – dieselbe Tabelle steht auf dem Begleitblatt.', 'saldofest' ),
				Money::format_eur( CompanionSheet::TAX_PER_RATE_THRESHOLD_CENTS )
			)
		) . '</p>';
	}

	/**
	 * A cell holding a number or an amount: right-aligned, tabular figures, no
	 * line break inside (`sf-zahl`, like the heading of its column), so the
	 * units of 84, 1.203 and 17 stand under each other. One function, so no
	 * further column can go its own way.
	 *
	 * @param string $value Already formatted number.
	 * @param string $label Column heading, shown before the value when the table stacks on a narrow screen.
	 */
	private static function num_cell( string $value, string $label = '' ): void {
		echo '<td class="sf-zahl"' . ( '' !== $label ? ' data-label="' . esc_attr( $label ) . '"' : '' ) . '>' . esc_html( $value ) . '</td>';
	}

	/**
	 * The way out of R6 - an area of its own with an id a finding can point at.
	 *
	 * R6 is a red rule whose cause the merchant cannot fix: the currency of an order is fixed. The release lets him
	 * export the month without those orders, for free; both states stand in one place - before the release the box
	 * that asks back, after it the state, who released it and the way back. A decision that cannot be taken back
	 * would leave orders out of the batch for good.
	 *
	 * @param string                   $period   Gewaehlter Monat.
	 * @param array<int, array<mixed>> $findings Befunde der Vorschau.
	 * @param array<int, string>       $waived   Regeln, die dieser Monat uebergeht.
	 */
	private static function render_freigabe_r6( string $period, array $findings, array $waived ): void {
		$sf_r6 = false;
		foreach ( $findings as $sf_finding ) {
			if ( 'R6' === ( $sf_finding['code'] ?? '' ) && 'red' === ( $sf_finding['severity'] ?? '' ) ) {
				$sf_r6 = true;
			}
		}
		if ( ! $sf_r6 ) {
			return;
		}
		// The id belongs to the area, not to the button: the R6 row points at
		// it (`fix_url => '#sf-freigabe-r6'`) in both states.
		// `JederAnkerHatEinZielTest` holds both sides together.
		echo '<div id="sf-freigabe-r6" style="margin:12px 0;max-width:640px">';
		if ( in_array( 'R6', $waived, true ) ) {
			echo '<p><strong>' . esc_html__( 'Dieser Monat ist freigegeben.', 'saldofest' ) . '</strong> ';
			echo esc_html__( 'Die Fremdwährungsbestellungen bleiben ungebucht und stehen mit ihrer Nummer auf dem Begleitblatt — Ihre Kanzlei bucht sie einzeln.', 'saldofest' ) . '</p>';
			echo '<p class="description">' . esc_html( self::herkunft_satz( \Saldofest\Export\ExportWaivers::herkunft( $period, 'R6' ) ) ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'saldofest_unwaive_r6' );
			echo '<input type="hidden" name="action" value="saldofest_unwaive_r6" />';
			echo '<input type="hidden" name="period" value="' . esc_attr( $period ) . '" />';
			echo '<button type="submit" class="button">' . esc_html__( 'Freigabe zurücknehmen', 'saldofest' ) . '</button>';
			FormRender::submit_guard( __( 'Wird zurückgenommen …', 'saldofest' ) );
			echo '</form>';
			echo '<p class="description">' . esc_html__( 'Danach zählen die Bestellungen wieder mit, und der Monat ist wieder blockiert. Bereits erstellte Buchungsstapel bleiben unverändert.', 'saldofest' ) . '</p>';
			echo '</div>';
			return;
		}
		$offen = isset( $_GET['sf_waive_bestaetigen'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ( $offen ) {
			echo '<div class="notice notice-error inline" role="alert" style="margin:0 0 8px"><p>' . esc_html__( 'Der Monat wurde nicht freigegeben: Die Bestätigung fehlte. Setzen Sie das Häkchen im Kasten unten, wenn Sie ihn wirklich ohne die Fremdwährungsbestellungen freigeben möchten.', 'saldofest' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_waive_r6' );
		echo '<input type="hidden" name="action" value="saldofest_waive_r6" />';
		echo '<input type="hidden" name="period" value="' . esc_attr( $period ) . '" />';

		/*
		 * The release leaves orders out of the batch for good, so it asks back
		 * like the chart of accounts, the account length and the disconnect
		 * (`sf-bestaetigung`): without JavaScript the box stands open, with
		 * JavaScript it appears on the first click, and the server requires the
		 * tick. No `window.confirm()`, whose sentence lives only in the script.
		 */
		echo '<div id="sf-freigabe-r6-box" class="notice notice-warning inline sf-bestaetigung" style="margin:8px 0;padding:8px 12px' . esc_attr( $offen ? ';display:block' : '' ) . '">';
		echo '<p style="margin:0 0 6px"><strong>' . esc_html__( 'Was die Freigabe bedeutet', 'saldofest' ) . '</strong></p>';
		echo '<p style="margin:0 0 6px">' . esc_html__( 'Die Fremdwährungsbestellungen dieses Monats werden nicht gebucht. Sie stehen mit ihrer Nummer auf dem Begleitblatt, damit Ihre Kanzlei sie einzeln bucht — ohne diesen Schritt fehlt ihr Umsatz in der Buchführung. Den Buchungsstapel erstellen Sie danach wie gewohnt; die Freigabe können Sie hier jederzeit zurücknehmen.', 'saldofest' ) . '</p>';
		self::grund_feld( 'sf-freigabe-r6-grund', __( 'z. B. Zwei Bestellungen in CHF, die Kanzlei bucht sie einzeln', 'saldofest' ), $offen ? 'freigabe-r6' : '' );
		echo '<label><input type="checkbox" id="sf-freigabe-r6-ok" name="sf_waive_confirm" value="1" /> ' . esc_html__( 'Ja, diesen Monat ohne die Fremdwährungsbestellungen freigeben.', 'saldofest' ) . '</label>';
		echo '</div>';
		// The button says what it does: it stores the release; the export button above creates the batch.
		echo '<button type="submit" class="button">' . esc_html__( 'Monat ohne die Fremdwährungsbestellungen freigeben', 'saldofest' ) . '</button>';
		FormRender::confirm_guard( 'sf-freigabe-r6-box', 'sf-freigabe-r6-ok' );
		FormRender::submit_guard( __( 'Wird freigegeben …', 'saldofest' ) );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * The way out of the data-error rules R14, R15, R16 and R19 - an area of its own their rows point at.
	 *
	 * Those rows lead to completed orders WooCommerce no longer lets anyone edit. Here stands the same decision as for
	 * R6, with the same question back and the same way back, and the orders are listed with a link to LOOK at them -
	 * no sentence promises an edit. One release per rule (`ExportWaivers`), one button for all that hold the month:
	 * the merchant decides about orders, not about rule numbers.
	 *
	 * @param string                           $period      Gewaehlter Monat.
	 * @param array<int, array<mixed>>         $findings    Befunde der Vorschau.
	 * @param array<int, string>               $waived      Regeln, die dieser Monat uebergeht.
	 * @param array<int, array<string, mixed>> $datenfehler Die betroffenen Bestellungen und Erstattungen (Teil E).
	 */
	private static function render_freigabe_datenfehler( string $period, array $findings, array $waived, array $datenfehler ): void {
		$offen = array();
		$frei  = array();
		foreach ( \Saldofest\Checks\Datenfehler::REGELN as $regel ) {
			if ( ! \Saldofest\Export\ExportWaivers::freigebbar( $regel, $findings ) ) {
				continue;
			}
			if ( in_array( $regel, $waived, true ) ) {
				$frei[] = $regel;
			} else {
				$offen[] = $regel;
			}
		}
		if ( array() === $offen && array() === $frei ) {
			return;
		}
		echo '<div id="sf-freigabe-datenfehler" style="margin:12px 0;max-width:640px">';
		if ( array() === $offen ) {
			echo '<p><strong>' . esc_html__( 'Dieser Monat ist ohne die Bestellungen mit Datenfehlern freigegeben.', 'saldofest' ) . '</strong> ';
			echo esc_html__( 'Sie bleiben ungebucht und stehen mit Betrag und Grund auf dem Begleitblatt — Ihre Kanzlei bucht sie einzeln.', 'saldofest' ) . '</p>';
			echo '<p class="description">' . esc_html( self::herkunft_satz( \Saldofest\Export\ExportWaivers::herkunft( $period, (string) $frei[0] ) ) ) . '</p>';
			self::liste_datenfehler( $datenfehler );
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'saldofest_unwaive_datenfehler' );
			echo '<input type="hidden" name="action" value="saldofest_unwaive_datenfehler" />';
			echo '<input type="hidden" name="period" value="' . esc_attr( $period ) . '" />';
			echo '<button type="submit" class="button">' . esc_html__( 'Freigabe zurücknehmen', 'saldofest' ) . '</button>';
			FormRender::submit_guard( __( 'Wird zurückgenommen …', 'saldofest' ) );
			echo '</form>';
			echo '<p class="description">' . esc_html__( 'Danach ist der Monat wieder blockiert. Bereits erstellte Buchungsstapel bleiben unverändert.', 'saldofest' ) . '</p>';
			echo '</div>';
			return;
		}
		if ( isset( $_GET['sf_datenfehler_bestaetigen'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			echo '<div class="notice notice-error inline" role="alert" style="margin:0 0 8px"><p>' . esc_html__( 'Der Monat wurde nicht freigegeben: Die Bestätigung fehlte. Setzen Sie das Häkchen im Kasten unten, wenn Sie ihn wirklich ohne die Bestellungen mit Datenfehlern freigeben möchten.', 'saldofest' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_waive_datenfehler' );
		echo '<input type="hidden" name="action" value="saldofest_waive_datenfehler" />';
		echo '<input type="hidden" name="period" value="' . esc_attr( $period ) . '" />';
		// The same confirmation box as for R6: open without JavaScript, shown on the first click with it, and the server
		// requires the tick.
		echo '<div id="sf-freigabe-datenfehler-box" class="notice notice-warning inline sf-bestaetigung" style="margin:8px 0;padding:8px 12px' . esc_attr( isset( $_GET['sf_datenfehler_bestaetigen'] ) ? ';display:block' : '' ) . '">'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		echo '<p style="margin:0 0 6px"><strong>' . esc_html__( 'Was die Freigabe bedeutet', 'saldofest' ) . '</strong></p>';
		echo '<p style="margin:0 0 6px">' . esc_html__( 'Diese Bestellungen haben einen Datenfehler im Shop und werden nicht gebucht. Sie stehen mit Betrag und Grund auf dem Begleitblatt, damit Ihre Kanzlei sie einzeln aus Rechnung oder Bestellung bucht — ohne diesen Schritt fehlt ihr Umsatz in der Buchführung. Die Bestellungen selbst bleiben unverändert. Den Buchungsstapel erstellen Sie danach wie gewohnt; die Freigabe können Sie hier jederzeit zurücknehmen.', 'saldofest' ) . '</p>';
		self::liste_datenfehler( $datenfehler );
		self::grund_feld( 'sf-freigabe-datenfehler-grund', __( 'z. B. Steuerzeile fehlt, die Kanzlei bucht aus der Rechnung', 'saldofest' ), isset( $_GET['sf_datenfehler_bestaetigen'] ) ? 'freigabe-datenfehler' : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		echo '<label><input type="checkbox" id="sf-freigabe-datenfehler-ok" name="sf_waive_confirm" value="1" /> ' . esc_html__( 'Ja, diesen Monat ohne die Bestellungen mit Datenfehlern freigeben.', 'saldofest' ) . '</label>';
		echo '</div>';
		echo '<button type="submit" class="button">' . esc_html__( 'Monat ohne die Bestellungen mit Datenfehlern freigeben', 'saldofest' ) . '</button>';
		FormRender::confirm_guard( 'sf-freigabe-datenfehler-box', 'sf-freigabe-datenfehler-ok' );
		FormRender::submit_guard( __( 'Wird freigegeben …', 'saldofest' ) );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * The orders and refunds with data errors - each with a link to look at it, at most ten; the rest is counted.
	 *
	 * @param array<int, array<string, mixed>> $datenfehler The entries of part E.
	 */
	private static function liste_datenfehler( array $datenfehler ): void {
		if ( array() === $datenfehler ) {
			return;
		}
		echo '<ul style="margin:0 0 6px 18px;list-style:disc">';
		foreach ( array_slice( $datenfehler, 0, 10 ) as $eintrag ) {
			$bestellung = (int) ( $eintrag['bestellung'] ?? $eintrag['kennung'] ?? 0 );
			if ( isset( $eintrag['bestellung'] ) ) {
				$wort = sprintf(
					/* translators: %s: order number */
					__( 'Erstattung zu Bestellung %s', 'saldofest' ),
					(string) $eintrag['nummer']
				);
			} else {
				$wort = sprintf(
					/* translators: %s: order number */
					__( 'Bestellung %s', 'saldofest' ),
					(string) $eintrag['nummer']
				);
			}
			$url = OrderLinks::edit_url( $bestellung );
			echo '<li>' . esc_html( $wort ) . ' — ' . esc_html( \Saldofest\Checks\Datenfehler::kurz( (string) ( $eintrag['regel'] ?? '' ) ) );
			if ( null !== $url ) {
				echo ' (<a href="' . esc_url( $url ) . '">' . esc_html__( 'ansehen', 'saldofest' ) . '</a>)';
			}
			echo '</li>';
		}
		if ( count( $datenfehler ) > 10 ) {
			echo '<li>' . esc_html(
				sprintf(
					/* translators: %s: number of further entries */
					__( 'und %s weitere – alle stehen auf dem Begleitblatt', 'saldofest' ),
					\Saldofest\Format::count( count( $datenfehler ) - 10 )
				)
			) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Was die Kanzlei fuer diesen Monat schon aus der Saldofest-App hat - der Satz vor einem lokalen Export, oder ''
	 * (Paket 2, Schritt 6.8; [773] F12, Entwurf §7; LGP-0417-023).
	 *
	 * Bis dahin exportierte das Plugin einen Monat, den die App schon zugestellt hatte, ohne ein Wort - die Kanzlei hielt
	 * zwei Stapel desselben Monats in der Hand und buchte jeden Umsatz zweimal. Rein, damit eine Probe ihn liest.
	 *
	 * @param string                                                                                                                     $period      JJJJ-MM.
	 * @param array{zustellung: string, hoechster_lauf: int|null, zugestellt: array{lauf: int, am: string, an_kanzlei?: bool}|null}|null $dienst `Rueckkanal::dienst()`.
	 * @param int                                                                                                                        $neue_nummer Die Nummer, die dieser Export bekaeme.
	 */
	public static function kanzlei_hat( string $period, ?array $dienst, int $neue_nummer ): string {
		if ( null === $dienst ) {
			return '';
		}
		$monat = \Saldofest\Format::month_label( $period );
		if ( null !== $dienst['zugestellt'] && false === ( $dienst['zugestellt']['an_kanzlei'] ?? true ) ) {
			// Paket 2, Schritt 7.5 (Bauplan Z9): Der Lauf ging nur an Sie - dann sagt der Satz nicht „Ihre Kanzlei hat“.
			return sprintf(
				/* translators: 1: month, e.g. Juli 2026. 2: run number delivered by the app. 3: date and time of that delivery. 4: run number of this export. */
				__( 'Sie haben %1$s schon aus der Saldofest-App erhalten: Lauf %2$d, zugestellt am %3$s. Dieser Export wird Lauf %4$d und ersetzt ihn – geben Sie Ihrer Kanzlei nur einen der beiden Stapel.', 'saldofest' ),
				$monat,
				(int) $dienst['zugestellt']['lauf'],
				\Saldofest\Format::datetime_de( substr( str_replace( 'T', ' ', (string) $dienst['zugestellt']['am'] ), 0, 19 ) ),
				$neue_nummer
			);
		}
		if ( null !== $dienst['zugestellt'] ) {
			return sprintf(
				/* translators: 1: month, e.g. Juli 2026. 2: run number delivered by the app. 3: date and time of that delivery. 4: run number of this export. */
				__( 'Ihre Kanzlei hat %1$s schon aus der Saldofest-App erhalten: Lauf %2$d, zugestellt am %3$s. Dieser Export wird Lauf %4$d und ersetzt ihn – geben Sie ihn nur weiter, wenn Ihre Kanzlei Bescheid weiß. Den alten Stapel löscht sie in DATEV oder storniert ihn per Generalumkehr, wenn er schon festgeschrieben ist.', 'saldofest' ),
				$monat,
				(int) $dienst['zugestellt']['lauf'],
				\Saldofest\Format::datetime_de( substr( str_replace( 'T', ' ', (string) $dienst['zugestellt']['am'] ), 0, 19 ) ),
				$neue_nummer
			);
		}
		if ( 'geplant' === $dienst['zustellung'] ) {
			return sprintf(
				/* translators: 1: month, e.g. Juli 2026. 2: run number of this export. */
				__( 'Die Saldofest-App schließt %1$s gerade ab oder stellt ihn Ihrer Kanzlei zu. Dieser Export wird ein eigener Lauf %2$d – geben Sie ihn nur weiter, wenn Ihre Kanzlei weiß, welcher Lauf gilt.', 'saldofest' ),
				$monat,
				$neue_nummer
			);
		}
		return '';
	}

	/**
	 * The state of a checklist row: its word and its state pill.
	 *
	 * Four states, four words. A released red row is not the wall it was
	 * before, and a sentence that says itself nothing is to do ("Auskunft")
	 * does not stand next to a warning. No state differs from another by its
	 * colour alone (§4.6): every one has its own word. The pill is the one
	 * form of a state in the plugin (`Zustand`), with the colours both
	 * products share. `ExportWaiverTest` checks this function rather than the
	 * rendering.
	 *
	 * @param array<string, mixed> $finding A checklist row.
	 * @param array<int, string>   $waived  Rules this month passes over.
	 * @return array{lage: string, wort: string, zustand: string}
	 */
	public static function zeilenstand( array $finding, array $waived ): array {
		$rot = 'red' === (string) ( $finding['severity'] ?? '' );
		if ( $rot && in_array( (string) ( $finding['code'] ?? '' ), $waived, true ) ) {
			return array(
				'lage'    => 'freigegeben',
				'wort'    => __( 'Freigegeben', 'saldofest' ),
				'zustand' => 'neutral',
			);
		}
		if ( $rot ) {
			return array(
				'lage'    => 'blockiert',
				'wort'    => __( 'Blockiert', 'saldofest' ),
				'zustand' => 'err',
			);
		}
		if ( \Saldofest\Checks\Checklist::ist_auskunft( $finding ) ) {
			return array(
				'lage'    => 'auskunft',
				'wort'    => __( 'Auskunft', 'saldofest' ),
				'zustand' => 'neutral',
			);
		}
		return array(
			'lage'    => 'hinweis',
			'wort'    => __( 'Hinweis', 'saldofest' ),
			'zustand' => 'warn',
		);
	}

	/**
	 * A short form of a checklist sentence for the accessible name of its
	 * link: the first sentence, cut at a word boundary after about 80
	 * characters.
	 *
	 * @param string $text The finding's sentence, plain text.
	 */
	public static function kurzfassung( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( 1 === preg_match( '/^(.+?[.!?])(?:\s|$)/u', $text, $satz ) ) {
			$text = $satz[1];
		}
		if ( strlen( $text ) <= 80 ) {
			return $text;
		}
		return 1 === preg_match( '/^(.{1,80})\s/u', $text, $kurz ) ? $kurz[1] . ' …' : $text;
	}

	/**
	 * Das Wort in der Handlungsspalte (Befund B-05).
	 *
	 * „Beheben" verspricht ein Feld, das man ausfüllt. Für R6 stimmt das
	 * nicht: Die Währung einer Bestellung lässt sich nicht beheben, der Klick
	 * führt zu einer **Entscheidung**. Ein Befund, der so etwas meint, bringt
	 * deshalb sein eigenes Wort mit (`fix_label`) — und eine bereits
	 * getroffene Entscheidung bietet den Weg zurück an.
	 *
	 * Es entsteht an genau einer Stelle, damit eine zweite Fassung nicht
	 * altern kann.
	 *
	 * @param array<string, mixed> $finding Eine Zeile der Prüfliste.
	 * @param array<int, string>   $waived  Regeln, die dieser Monat übergeht.
	 */
	public static function handlungswort( array $finding, array $waived ): string {
		if ( 'freigegeben' === self::zeilenstand( $finding, $waived )['lage'] ) {
			return __( 'Freigabe zurücknehmen', 'saldofest' );
		}
		$eigen = (string) ( $finding['fix_label'] ?? '' );
		return '' !== $eigen ? $eigen : __( 'Beheben', 'saldofest' );
	}

	/**
	 * The remaining orders of a summary row, folded and each with its way.
	 *
	 * `Checklist::gedeckelt()` names five orders and sums up the rest in one line; a shop with a hundred cases of the
	 * same cause needs the list, not the next five. A `<details>` needs no script and is one block on a phone.
	 *
	 * @param array<int, mixed> $weitere Per order `nummer` and `kennung`.
	 */
	public static function weitere_bestellungen( array $weitere ): void {
		if ( array() === $weitere ) {
			return;
		}
		$links = array();
		foreach ( $weitere as $vorgang ) {
			$nummer  = (string) ( is_array( $vorgang ) ? ( $vorgang['nummer'] ?? '' ) : '' );
			$weg     = \Saldofest\Admin\OrderLinks::edit_path( (int) ( is_array( $vorgang ) ? ( $vorgang['kennung'] ?? 0 ) : 0 ) );
			$links[] = null === $weg
				? esc_html( $nummer )
				: '<a href="' . esc_url( (string) Verweis::absolut( $weg ) ) . '">' . esc_html( $nummer ) . '</a>';
		}
		echo '<details style="margin-top:6px"><summary>' . esc_html(
			sprintf(
				/* translators: %s: number of further orders */
				_n( 'Die %s weitere Bestellung zeigen', 'Alle %s weiteren Bestellungen zeigen', count( $links ), 'saldofest' ),
				\Saldofest\Format::count( count( $links ) )
			)
		) . '</summary><p style="margin:6px 0 0">' . wp_kses_post( implode( ', ', $links ) ) . '</p></details>';
	}

	/**
	 * Welche Antwort die Pruefzone gibt (Befund B-02, Gang 3).
	 *
	 * Vier Lagen, EINE Entscheidung: Bis zum 21.09.2026 fragte die Pruefzone
	 * allein die Befundliste, und ein Monat ohne Bestellungen hat eine leere -
	 * er bekam deshalb den gruenen Haken „bereit fuer den Export", waehrend
	 * der Knopf daneben gesperrt war und der Kasten darunter sagte, dass es
	 * nichts gibt.
	 *
	 * Die Entscheidung steht hier, damit beide Zonen derselben Seite dieselbe
	 * Lage lesen statt jede ihre eigene zu rechnen.
	 *
	 * Befund M-1: „leer" hiess hier `0 === $order_count`. Ein Monat mit
	 * Erstattungen zu Bestellungen frueherer Monate - Betriebsferien, ein
	 * Saisonshop, ein Shop, der den Verkauf einstellt - hat null Bestellungen
	 * und trotzdem Buchungen. Er bekam den Kasten „keine abgeschlossenen
	 * Bestellungen", und seine Erstattungen standen auf dem ganzen Bildschirm
	 * nirgends: Die Vorschautabelle mit der Zeile „Erstattungen" wird in
	 * dieser Zone gar nicht gerendert. Die Frage stellt seither
	 * `ExportService::nothing_to_book()` - dieselbe, die auch der Lauf
	 * stellt.
	 *
	 * @param bool                     $heavy        Die Pruefliste steht noch nicht: zu viele Bestellungen fuer die
	 *                                               Rechnung ohne Nachfrage, oder der Monat rechnet noch (Paket 2).
	 * @param int                      $order_count  Buchbare Bestellungen des Monats.
	 * @param array<int, array<mixed>> $findings     Befunde der Vorschau.
	 * @param int                      $refund_count Erstattungen des Monats.
	 * @return string 'rechnen' | 'leer' | 'ohne-befund' | 'befunde'
	 */
	public static function pruefzone( bool $heavy, int $order_count, array $findings, int $refund_count = 0 ): string {
		if ( $heavy ) {
			return 'rechnen';
		}
		// Befund LGP-0223-008: „leer“ verschluckte jede berechnete Zeile - den
		// roten Satz eines Monats, der sich nicht lesen laesst (A1-08), G15 zu
		// bezahlten Bestellungen in einem eigenen Status, G2 zu offenen. Leer
		// ist ein Monat nur, wenn er auch nichts zu sagen hat.
		if ( ExportService::nothing_to_book( $order_count, $refund_count ) && array() === $findings ) {
			return 'leer';
		}
		return array() === $findings ? 'ohne-befund' : 'befunde';
	}

	/**
	 * Wie weit ein Monat gerechnet ist - der Satz der Zone „rechnen“, solange der Monatsstand rechnet (Paket 2,
	 * Bauplan 3.7). Rein, damit eine Probe ihn ohne WordPress lesen kann.
	 *
	 * Der Lauf zaehlt zuerst die Vorgaenge des Monats (Phasen I und J), rechnet dann die Bestellungen Seite fuer Seite
	 * (O) und die Erstattungen (R) und stellt zuletzt Pruefliste und Summen zusammen (Z).
	 *
	 * @param array<string, mixed> $rechnet     `Monatsstand::fortschritt()`: phase, seite, groesse.
	 * @param int                  $order_count Buchbare Bestellungen des Monats.
	 */
	public static function fortschritt_satz( array $rechnet, int $order_count ): string {
		$phase = (string) ( $rechnet['phase'] ?? '' );
		if ( 'O' === $phase ) {
			$gerechnet = min( $order_count, (int) ( $rechnet['seite'] ?? 0 ) * max( 1, (int) ( $rechnet['groesse'] ?? 1 ) ) );
			return sprintf(
				/* translators: 1: orders computed so far, 2: all orders of the month */
				__( 'Bisher sind %1$s von %2$s Bestellungen gerechnet.', 'saldofest' ),
				\Saldofest\Format::count( $gerechnet ),
				\Saldofest\Format::count( $order_count )
			);
		}
		if ( 'R' === $phase ) {
			return __( 'Alle Bestellungen sind gerechnet; jetzt folgen die Erstattungen.', 'saldofest' );
		}
		if ( 'Z' === $phase ) {
			return __( 'Fast fertig: Prüfliste und Summen werden zusammengestellt.', 'saldofest' );
		}
		return __( 'Die Bestellungen und Erstattungen des Monats werden gezählt.', 'saldofest' );
	}

	/**
	 * Was das Skript des Reiters braucht, als data-Attribute an der Zone „rechnen“ (Paket 2, Bauplan 3.8).
	 *
	 * Nicht `wp_localize_script()`: Das waere ein eingebettetes Skript, und eine strenge CSP verwirft es; der Reiter
	 * haelt die Zahl seiner eingebetteten Skripte ausserdem klein (`sweeps.spec.ts`). Jeder Wert ist escapt.
	 *
	 * @param string $period     JJJJ-MM.
	 * @param bool   $von_selbst Rechnet der Monat schon - dann rechnet das Skript ohne Klick weiter.
	 */
	public static function monatsstand_attribute_drucken( string $period, bool $von_selbst ): void {
		foreach ( self::monatsstand_werte( $period, $von_selbst ) as $name => $wert ) {
			echo ' ' . esc_attr( $name ) . '="' . esc_attr( $wert ) . '"';
		}
	}

	/**
	 * Die Werte der data-Attribute.
	 *
	 * @param string $period     JJJJ-MM.
	 * @param bool   $von_selbst Rechnet der Monat schon.
	 * @return array<string, string>
	 */
	private static function monatsstand_werte( string $period, bool $von_selbst ): array {
		return array(
			'data-sf-monatsstand' => '1',
			'data-sf-ajax'        => admin_url( 'admin-ajax.php' ),
			'data-sf-aktion'      => ExportFortschritt::AKTION,
			'data-sf-nonce'       => wp_create_nonce( ExportFortschritt::AKTION ),
			'data-sf-monat'       => $period,
			'data-sf-ziel'        => AdminPage::url( 'export', array( 'sf_period' => $period ) ),
			'data-sf-von-selbst'  => $von_selbst ? '1' : '0',
			'data-sf-beginn'      => __( 'Die Prüfliste wird berechnet. Sie können die Seite dabei verlassen: Was gerechnet ist, bleibt erhalten.', 'saldofest' ),
			'data-sf-fehler'      => __( 'Die Berechnung ist hier stehen geblieben. Laden Sie die Seite neu – sie rechnet dort weiter, wo sie war.', 'saldofest' ),
		);
	}

	/**
	 * Warum der Primaerknopf gesperrt ist - oder '', wenn er es nicht ist
	 * (Befund B-06, Gang 3).
	 *
	 * Drei Lagen sperren den Knopf, und nur eine trug einen Satz. Bei einem
	 * grossen Shop war das der erste Eindruck: ein ausgegrauter Primaerknopf
	 * ohne Erklaerung, waehrend die Erklaerung eine Bildschirmhoehe tiefer im
	 * Prueflistenkasten stand.
	 *
	 * Gesperrt ist seither, was einen Grund hat: Die Sperre liest diese
	 * Funktion, statt ihre Faelle ein zweites Mal auszurechnen - ein vierter
	 * Fall kann damit nicht wieder ohne Satz dazukommen.
	 *
	 * @param bool      $blocked       Rote Befunde stehen.
	 * @param bool      $heavy         Pruefliste wurde noch nicht (fertig) gerechnet.
	 * @param int       $order_count   Buchbare Bestellungen des Monats.
	 * @param int       $refund_count  Erstattungen des Monats (Befund M-1).
	 * @param int       $nicht_gebucht Vorgaenge in fremder Waehrung oder mit Datenfehler, die der Monat nicht bucht (Schritt
	 *                                 6.1, [812]) - dann bekommt auch ein Monat ohne Buchung seinen Stapel und das Blatt mit
	 *                                 der Liste.
	 * @param bool      $ersetzt       Der Monat war exportiert und hat sich seither geleert (G11) - dann bekommt er seinen
	 *                                 ersetzenden Lauf ohne Buchung (Paket 3, [821]; LGP-1007-016, LGP-5151-011).
	 * @param bool|null $leer          Die Antwort des Monatsstands (Paket 3, LGP-5156-002): Er zaehlt, was bucht - eine
	 *                                 0-€-Bestellung ist eine Bestellung, aber keine Buchung. Ohne sie zaehlen die Zahlen.
	 */
	public static function sperrgrund( bool $blocked, bool $heavy, int $order_count, int $refund_count = 0, int $nicht_gebucht = 0, bool $ersetzt = false, ?bool $leer = null ): string {
		if ( $blocked ) {
			// Fehlerkatalog F-P06: rote Pruefliste blockiert den Export. Der
			// Kode stand bis zum 11.09.2026 nur in einer Probe und nirgends
			// dort, wo die Reaktion wirklich passiert (Befund M32).
			//
			// BEFUND G3-08: HIER STAND „die rot markierten Punkte".
			//
			// Die Pruefliste zwei Zeilen tiefer haelt §4.6 vorbildlich ein -
			// jede Zeile traegt Symbol UND Wort, „Blockiert" oder „Hinweis".
			// Ausgerechnet der Satz, der zum Handeln auffordert, benannte den
			// Zustand dann allein ueber seine Farbe. Fuer rund jeden
			// zwoelften Mann ist „die rot markierten Punkte" woertlich nicht
			// aufloesbar: Auf diesem Bildschirm steht nichts, was so heisst.
			// Genannt wird deshalb das Wort, das die Statusspalte wirklich
			// druckt - und gleich dazu, wo es steht.
			return __( 'Der Export ist blockiert, bis die in der Prüfliste als „Blockiert“ gekennzeichneten Punkte behoben sind — so vermeiden Sie fehlerhafte Buchungen.', 'saldofest' );
		}
		if ( $heavy ) {
			return __( 'Berechnen Sie zuerst die Prüfliste — bei dieser Menge dauert das spürbar.', 'saldofest' );
		}
		if ( ( $leer ?? ExportService::nothing_to_book( $order_count, $refund_count ) ) && $nicht_gebucht < 1 && ! $ersetzt ) {
			return __( 'In diesem Monat gibt es nichts zu buchen.', 'saldofest' );
		}
		return '';
	}

	/**
	 * Was der Reiter vor einem neuen Lauf eines Monats sagt, der schon einen hat (Paket 3, LGP-0421-011, DECISIONS [829]).
	 *
	 * - `nummern`: Der letzte Lauf trug andere Berater- oder Mandantennummern als die Einstellungen heute. Der neue trägt
	 *   die des letzten Laufs - so erreicht die Berichtigung den Mandanten, in den der Monat gebucht ist -, ausser der
	 *   Händler wählt die von heute.
	 * - `rahmen`: Der letzte Lauf buchte in einem anderen Kontenrahmen oder einer anderen Sachkontenlänge. Behalten lässt
	 *   sich das nicht - die Zeilen rechnen mit den Konten von heute -, also sagt der Satz die Folge und verlangt die
	 *   Absprache.
	 *
	 * Leer, wenn nichts davon zutrifft. Rein, damit eine Probe die Sätze liest.
	 *
	 * @param array<string, mixed> $vergleich `Kopfvergleich::vergleich()`.
	 * @return array{nummern: string, rahmen: string}
	 */
	public static function kopf_saetze( array $vergleich ): array {
		$vorher = $vergleich['vorher'] ?? null;
		$aus    = array(
			'nummern' => '',
			'rahmen'  => '',
		);
		if ( ! is_array( $vorher ) ) {
			return $aus;
		}
		$heute = (array) $vergleich['heute'];
		$lauf  = (int) $vorher['run_number'];
		if ( true === $vergleich['nummern_anders'] ) {
			$aus['nummern'] = sprintf(
				/* translators: 1: run number, 2: consultant number of that run, 3: client number of that run, 4: consultant number today, 5: client number today */
				__( 'Lauf %1$d dieses Monats trug die Beraternummer %2$s und die Mandantennummer %3$s; in den Einstellungen stehen heute %4$s und %5$s. Ein neuer Lauf trägt die Nummern von Lauf %1$d – so erreicht die Berichtigung den Mandanten, in den der Monat gebucht ist.', 'saldofest' ),
				$lauf,
				(string) $vorher['consultant_number'],
				(string) $vorher['client_number'],
				(string) $heute['consultant_number'],
				(string) $heute['client_number']
			);
		}
		if ( true === $vergleich['rahmen_anders'] ) {
			$aus['rahmen'] = sprintf(
				/* translators: 1: run number, 2: chart of accounts of that run, 3: account length of that run, 4: chart today, 5: account length today */
				__( 'Lauf %1$d dieses Monats entstand im Kontenrahmen %2$s mit %3$d-stelligen Konten; heute gilt %4$s mit %5$d Stellen. Ein neuer Lauf entsteht mit den Konten von heute und meldet %4$s im Kopf. Für einen Mandanten, der diesen Monat in %2$s gebucht hat, ist das keine Berichtigung, sondern eine andere Buchführung – erstellen Sie den neuen Lauf nur in Absprache mit Ihrer Kanzlei.', 'saldofest' ),
				$lauf,
				strtoupper( (string) $vorher['skr'] ),
				(int) $vorher['account_length'],
				strtoupper( (string) $heute['skr'] ),
				(int) $heute['account_length']
			);
		}
		return $aus;
	}

	/**
	 * Was der Exportknopf sagt: den Monat, den die Seite zeigt (Paket 3, [797] 10, [821]; LGP-0227-023).
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function knopf_text( string $period ): string {
		return sprintf(
			/* translators: %s: month label like "Juli 2026" */
			__( 'Buchungsstapel für %s erstellen', 'saldofest' ),
			\Saldofest\Format::month_label( $period )
		);
	}

	/**
	 * A month as the selection names it: "August 2026", and "August 2026 – noch kein Buchungsstapel" for a closed
	 * month with something to book and no batch (`Export\MonateOhneStapel`).
	 *
	 * @param string $month       YYYY-MM.
	 * @param bool   $ohne_stapel Whether the month still lacks its batch.
	 */
	public static function monat_in_auswahl( string $month, bool $ohne_stapel ): string {
		if ( ! $ohne_stapel ) {
			return \Saldofest\Format::month_label( $month );
		}
		return sprintf(
			/* translators: %s: month label like "August 2026" */
			__( '%s – noch kein Buchungsstapel', 'saldofest' ),
			\Saldofest\Format::month_label( $month )
		);
	}

	/**
	 * Which closed months still lack their batch, said under the selection - the export tab's own form of the month
	 * reminder, which stays off on this tab. '' when there is none.
	 *
	 * @param array<int, string> $ohne_stapel `Export\MonateOhneStapel::liste()`, oldest first.
	 */
	public static function ohne_stapel_satz( array $ohne_stapel ): string {
		$ohne_stapel = array_values( $ohne_stapel );
		if ( array() === $ohne_stapel ) {
			return '';
		}
		if ( count( $ohne_stapel ) <= 3 ) {
			return sprintf(
				/* translators: %s: one to three month labels, e.g. "August 2026 und September 2026" */
				__( 'Noch ohne Buchungsstapel: %s.', 'saldofest' ),
				\Saldofest\Format::enumerate( array_map( array( \Saldofest\Format::class, 'month_label' ), $ohne_stapel ) )
			);
		}
		return sprintf(
			/* translators: 1: number of months (more than three), 2: label of the oldest of them */
			__( 'Noch ohne Buchungsstapel: %1$s Monate, der älteste %2$s – in der Auswahl gekennzeichnet.', 'saldofest' ),
			\Saldofest\Format::count( count( $ohne_stapel ) ),
			\Saldofest\Format::month_label( (string) $ohne_stapel[0] )
		);
	}

	/**
	 * The limit of the month selection, shown under the selection.
	 */
	public static function auswahl_satz(): string {
		return sprintf(
			/* translators: %s: number of months */
			__( 'Zur Auswahl stehen die letzten %s abgeschlossenen Monate. Der laufende Monat lässt sich erst nach seinem Ende exportieren.', 'saldofest' ),
			\Saldofest\Format::count( ExportService::AUSWAHL_MONATE )
		);
	}

	/**
	 * Why the page shows another month than the one asked for - or '' for a month of the selection. Pure, so a probe
	 * can read it; the run uses the same sentence.
	 *
	 * @param string             $angefragt Der Monat aus der Adresse oder dem Formular.
	 * @param array<int, string> $months    `ExportService::selectable_months()`, neuester zuerst.
	 */
	public static function fremder_monat_satz( string $angefragt, array $months ): string {
		if ( in_array( $angefragt, $months, true ) || array() === $months ) {
			return '';
		}
		$gezeigt = \Saldofest\Format::month_label( (string) $months[0] );
		if ( 1 !== preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $angefragt ) ) {
			return sprintf(
				/* translators: %s: month label of the month shown instead */
				__( 'Die Adresse nannte keinen gültigen Monat. Angezeigt wird %s, der zuletzt abgeschlossene Monat.', 'saldofest' ),
				$gezeigt
			);
		}
		$monat = \Saldofest\Format::month_label( $angefragt );
		if ( $angefragt > (string) $months[0] ) {
			return sprintf(
				/* translators: 1: requested month, 2: month shown instead */
				__( '%1$s ist noch nicht abgeschlossen – einen Buchungsstapel gibt es erst nach dem Monatsende. Angezeigt wird %2$s, der zuletzt abgeschlossene Monat.', 'saldofest' ),
				$monat,
				$gezeigt
			);
		}
		return sprintf(
			/* translators: 1: requested month, 2: number of months, 3: oldest selectable month, 4: month shown instead */
			__( '%1$s liegt vor dem Zeitraum, den der Export anbietet: die letzten %2$s abgeschlossenen Monate, zurück bis %3$s. Angezeigt wird %4$s. Buchungsstapel aus früheren Monaten bleiben unten unter „Frühere Exporte“ herunterladbar.', 'saldofest' ),
			$monat,
			\Saldofest\Format::count( ExportService::AUSWAHL_MONATE ),
			\Saldofest\Format::month_label( (string) end( $months ) ),
			$gezeigt
		);
	}

	/**
	 * Der Satz, wenn der Exportknopf einen anderen Monat traf als die Auswahl (Paket 3, [821]; LGP-0227-023,
	 * LGP-2362-002).
	 *
	 * @param string $gewaehlt Der Monat aus der Auswahl - die Seite zeigt jetzt ihn.
	 * @param string $gezeigt  Der Monat, den die Seite beim Klick zeigte.
	 */
	public static function abweichung_satz( string $gewaehlt, string $gezeigt ): string {
		return sprintf(
			/* translators: 1: month selected in the dropdown, 2: month the page showed */
			__( 'Es wurde kein Buchungsstapel erstellt: In der Auswahl stand %1$s, die Seite zeigte aber noch %2$s. Jetzt sehen Sie %1$s – prüfen Sie die Prüfliste und erstellen Sie dann den Buchungsstapel.', 'saldofest' ),
			\Saldofest\Format::month_label( $gewaehlt ),
			\Saldofest\Format::month_label( $gezeigt )
		);
	}

	/**
	 * The first sentence of the success screen (Blaupause 3.14 C1).
	 *
	 * Three cases: a batch without a booking (a month that emptied after its export), a run that leaves orders out
	 * after a release ("alle Erlöse" would be false there), and the ordinary run. The count goes through
	 * `Format::count()`, so 102000 reads "102.000".
	 *
	 * @param int    $zeilen      Booking lines of the run.
	 * @param string $monat       Month label like "Juli 2026".
	 * @param bool   $ausgenommen The run leaves orders out after a release.
	 */
	public static function erfolg_satz( int $zeilen, string $monat, bool $ausgenommen ): string {
		if ( $zeilen < 1 ) {
			return sprintf(
				/* translators: %s: month label */
				__( 'Der Buchungsstapel für %s enthält keine Buchung.', 'saldofest' ),
				$monat
			);
		}
		if ( $ausgenommen ) {
			return sprintf(
				/* translators: 1: number of bookings, 2: month label */
				_n(
					'Der Buchungsstapel enthält %1$s Buchung für %2$s: die Erlöse in Euro nach Steuersätzen getrennt, Erstattungen als Gegenbuchungen, im Belegfeld die Rechnungsnummer, wo Saldofest die Rechnung ausgestellt hat, sonst die Bestellnummer. Was er nicht enthält, steht darunter.',
					'Der Buchungsstapel enthält %1$s Buchungen für %2$s: die Erlöse in Euro nach Steuersätzen getrennt, Erstattungen als Gegenbuchungen, im Belegfeld die Rechnungsnummer, wo Saldofest die Rechnung ausgestellt hat, sonst die Bestellnummer. Was er nicht enthält, steht darunter.',
					$zeilen,
					'saldofest'
				),
				\Saldofest\Format::count( $zeilen ),
				$monat
			);
		}
		return sprintf(
			/* translators: 1: number of bookings, 2: month label */
			_n(
				'Der Buchungsstapel enthält %1$s Buchung für %2$s: alle Erlöse nach Steuersätzen getrennt, Erstattungen als Gegenbuchungen, im Belegfeld die Rechnungsnummer, wo Saldofest die Rechnung ausgestellt hat, sonst die Bestellnummer.',
				'Der Buchungsstapel enthält %1$s Buchungen für %2$s: alle Erlöse nach Steuersätzen getrennt, Erstattungen als Gegenbuchungen, im Belegfeld die Rechnungsnummer, wo Saldofest die Rechnung ausgestellt hat, sonst die Bestellnummer.',
				$zeilen,
				'saldofest'
			),
			\Saldofest\Format::count( $zeilen ),
			$monat
		);
	}

	/**
	 * Wer eine Freigabe wann und warum erteilt hat, fuer den Bereich der Freigabe (Paket 3, [821]; LGP-0227-027).
	 *
	 * @param array{user: int, name: string, am: string, grund: string}|null $herkunft `ExportWaivers::herkunft()`.
	 */
	public static function herkunft_satz( ?array $herkunft ): string {
		if ( null === $herkunft || '' === $herkunft['am'] ) {
			return __( 'Wer diese Freigabe wann erteilt hat, ist nicht festgehalten – sie stammt aus einer früheren Fassung des Plugins.', 'saldofest' );
		}
		$name = '' !== $herkunft['name'] ? $herkunft['name'] : sprintf(
			/* translators: %d: WordPress user id */
			__( 'Benutzerkonto %d', 'saldofest' ),
			$herkunft['user']
		);
		$satz = sprintf(
			/* translators: 1: date and time like "12.10.2026, 14:05 Uhr", 2: name of the WordPress user */
			__( 'Freigegeben am %1$s von %2$s.', 'saldofest' ),
			\Saldofest\Format::datetime_de( $herkunft['am'] ),
			$name
		);
		if ( '' !== $herkunft['grund'] ) {
			$satz .= ' ' . sprintf(
				/* translators: %s: the reason the merchant gave */
				__( 'Grund: „%s“.', 'saldofest' ),
				$herkunft['grund']
			);
		}
		return $satz;
	}

	/**
	 * Das freiwillige Feld fuer den Grund einer Freigabe (Paket 3, [821]; LGP-0227-027) - wie im Dienst, „Grund
	 * (optional)“.
	 *
	 * @param string $id       Id des Felds.
	 * @param string $beispiel Platzhalter.
	 * @param string $entwurf  Der Entwurf, aus dem ein abgewiesener Grund zurueckkommt (`FormState`), oder ''.
	 */
	private static function grund_feld( string $id, string $beispiel, string $entwurf = '' ): void {
		$wert = '';
		if ( '' !== $entwurf ) {
			$gemerkt = FormState::take( $entwurf );
			$wert    = null === $gemerkt ? '' : (string) ( $gemerkt['values']['grund'] ?? '' );
		}
		echo '<p style="margin:0 0 6px"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Grund (optional, steht auf dem Begleitblatt)', 'saldofest' ) . '</label><br />';
		echo '<input type="text" id="' . esc_attr( $id ) . '" name="sf_waive_grund" class="regular-text" maxlength="' . esc_attr( (string) \Saldofest\Export\ExportWaivers::GRUND_LAENGE ) . '" placeholder="' . esc_attr( $beispiel ) . '" value="' . esc_attr( $wert ) . '" /></p>';
	}
}
