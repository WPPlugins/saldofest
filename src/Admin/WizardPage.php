<?php
/**
 * Onboarding wizard, 5 steps (Blaupause 3.4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Export\CompanionSheet;
use Saldofest\Prefill;
use Saldofest\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the wizard card with stepper. Budget: <= 14 user actions across
 * all five steps when every proposal is accepted (Blaupause 3.4).
 *
 * Befund I-1: a rejected step comes back with the SUBMITTED values and every
 * finding next to its field. The draft lives in FormState; where it is
 * absent the stored settings fill in, and the banner says so.
 */
final class WizardPage {

	/**
	 * Render the active wizard step with stepper and form shell.
	 */
	public static function render(): void {
		$completed = Settings::wizard_step();
		$requested = isset( $_GET['step'] ) ? absint( $_GET['step'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		$step      = min( max( 1, 0 === $requested ? $completed + 1 : $requested ), 5 );
		// Completed steps may be revisited; future steps not (Blaupause 3.2 Stepper).
		if ( $step > $completed + 1 ) {
			$step = $completed + 1;
		}
		$settings = Settings::all();
		$invalid  = isset( $_GET['sf_invalid'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.

		/*
		 * BEFUND B-C2 (Gang 2): HIER STAND `$invalid ? FormState::draft(…)`.
		 * Der Entwurf wurde also nur gelesen, wenn `sf_invalid` in der
		 * Adresszeile stand - und `FormState::take()` loeschte ihn dabei. Wer
		 * mit einem Befund zurueckblaettert und spaeter wiederkommt, kommt
		 * ohne diese Flagge und faende sonst ein leeres Formular vor. Gelesen
		 * wird jetzt immer; die Flagge entscheidet nur noch, ob der
		 * Fehlerkasten darueber erscheint.
		 */
		// Paket 3 (LGP-0228-001): ... aber nur, solange er zum Stand der Konten
		// gehoert. Ein Entwurf von Schritt 3, liegen geblieben vor einem
		// Wechsel des Kontenrahmens in Schritt 2, trug die Konten des alten
		// Rahmens - und wurde danach unter dem neuen gespeichert.
		$draft = FormState::draft( 'wizard-' . $step, WizardActions::stand_der_konten( $settings ) );

		echo '<div class="card" style="max-width:860px;padding:24px;margin-top:16px">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_wizard_step_' . $step );
		echo '<input type="hidden" name="action" value="saldofest_wizard_save" />';
		echo '<input type="hidden" name="step" value="' . esc_attr( (string) $step ) . '" />';
		if ( 3 === $step || 4 === $step ) {
			// LGP-0228-029: die Seite sagt, zu welchem Stand ihre Konten gehoeren.
			WizardActions::stand_feld( $settings );
		}
		// The Enter key in a field sends the form with its first submit button. The stepper's jumps are submit
		// buttons too, and the first of them leads back to step 1 - so the first button of the form is an
		// invisible "Weiter" without a target.
		echo '<button type="submit" class="screen-reader-text" tabindex="-1" aria-hidden="true">' . esc_html__( 'Weiter', 'saldofest' ) . '</button>';
		// The stepper sits inside the form: its jumps are submit buttons and take along what was typed.
		self::stepper( $step, $completed );
		FormRender::summary( $draft['errors'], $draft['restored'], $invalid );
		if ( $draft['veraltet'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Ihre Eingaben von vorhin auf diesem Schritt gehörten zu einem anderen Kontenrahmen oder einer anderen Sachkontenlänge. Seitdem haben Sie in einem früheren Schritt umgestellt — hier stehen deshalb die Konten für Ihren jetzigen Stand.', 'saldofest' ) . '</p></div>';
		}

		switch ( $step ) {
			case 1:
				self::step_kanzleidaten( $settings, $draft['values'], $draft['errors'] );
				break;
			case 2:
				self::step_kontenrahmen( $settings, $draft['values'], $draft['errors'] );
				break;
			case 3:
				self::step_erloeskonten( $settings, $draft['values'], $draft['errors'] );
				break;
			case 4:
				self::step_zahlarten( $settings, $draft['values'], $draft['errors'] );
				break;
			case 5:
				self::step_zusammenfassung( $settings );
				break;
		}

		echo '<p style="margin-top:24px">';
		if ( $step > 1 ) {
			/*
			 * BEFUND B-C1 (Gang 2): HIER STAND EIN `<a class="button" href="…">`.
			 * Ein Link IM Formular schickt nichts ab: Wer auf Schritt 4 acht
			 * Zahlarten eingetragen hat und in Schritt 2 nachsehen will,
			 * welchen Kontenrahmen er gewaehlt hat, kam in ein leeres Formular
			 * zurueck - ohne Warnung, ohne Zwischenspeicher. Das ist die
			 * Stelle, an der Menschen einen Assistenten verlassen.
			 *
			 * „Zurueck" ist jetzt ein Speichern mit einem anderen Ziel.
			 */
			echo '<button type="submit" name="sf_ziel" value="' . esc_attr( (string) ( $step - 1 ) ) . '" class="button">' . esc_html__( 'Zurück', 'saldofest' ) . '</button> ';
		}
		if ( 5 === $step ) {
			// Befund I-4: the button used to promise an export and opened a
			// form. It says what it does now; the confirmation waits in the
			// export tab (sf_wizard=done).
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Einrichtung abschließen', 'saldofest' ) . '</button>';
		} else {
			echo '<button type="submit" class="button button-primary">' . esc_html(
				sprintf(
					/* translators: %d: next step number */
					__( 'Weiter zu Schritt %d', 'saldofest' ),
					$step + 1
				)
			) . '</button>';
		}
		echo '</p>';
		// Befund B-C5: das Assistentenformular war das einzige ohne
		// Doppelklick-Sperre - ausgerechnet die Flaeche, auf der ein Neuling
		// steht, der noch nicht weiss, ob er richtig geklickt hat.
		FormRender::submit_guard( __( 'Wird gespeichert …', 'saldofest' ) );
		echo '</form></div>';
	}

	/**
	 * Progress stepper. Every step keeps its number, so "how many are left?" stays answered; a done step gets a
	 * tick and is a submit button of the surrounding form with a target (`sf_ziel`) - a jump keeps what was typed
	 * on the current step as a draft. All steps sit on one baseline at a height of 32 px (the `sf-schritte`
	 * block of the stylesheet), which is also the touch target of the buttons.
	 *
	 * @param int $current   Step being shown.
	 * @param int $completed Highest completed step.
	 */
	private static function stepper( int $current, int $completed ): void {
		$labels = array(
			1 => __( 'Kanzleidaten', 'saldofest' ),
			2 => __( 'Kontenrahmen', 'saldofest' ),
			3 => __( 'Erlöskonten', 'saldofest' ),
			4 => __( 'Zahlarten', 'saldofest' ),
			5 => __( 'Zusammenfassung', 'saldofest' ),
		);
		echo '<ol class="sf-schritte" aria-label="' . esc_attr__( 'Einrichtungsschritte', 'saldofest' ) . '">';
		foreach ( $labels as $number => $label ) {
			$done   = $number <= $completed;
			$active = $number === $current;
			echo '<li' . ( $active ? ' aria-current="step"' : '' ) . '>';
			$text = ( $done ? '✓ ' : '' ) . $number . ' · ' . $label;
			if ( $done && ! $active ) {
				echo '<button type="submit" name="sf_ziel" value="' . esc_attr( (string) $number ) . '" class="button-link">' . esc_html( $text ) . '</button>';
			} else {
				echo esc_html( $text );
			}
			echo '</li>';
		}
		echo '</ol>';
	}

	/**
	 * Step 1: consultant/client number and account length.
	 *
	 * @param array<string, mixed>  $settings Current settings.
	 * @param array<string, mixed>  $values   Submitted values (Befund I-1).
	 * @param array<string, string> $errors   Findings per field.
	 */
	private static function step_kanzleidaten( array $settings, array $values, array $errors ): void {
		echo '<h2>' . esc_html__( 'Schritt 1 · Kanzleidaten', 'saldofest' ) . '</h2>';
		echo '<p>' . esc_html__( 'Diese Angaben stehen im Kopf jedes Buchungsstapels. Ihr Steuerberater kennt sie — Sie können sie auch später eintragen.', 'saldofest' ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="sf-consultant">' . esc_html__( 'Beraternummer', 'saldofest' ) . '</label></th><td>';
		echo '<input type="text" id="sf-consultant" name="consultant_number" inputmode="numeric" class="regular-text" placeholder="z. B. 12345" value="' . esc_attr( FormRender::value( $values, 'consultant_number', null === $settings['consultant_number'] ? '' : (string) $settings['consultant_number'] ) ) . '"';
		FormRender::attrs_drucken( $errors, 'consultant_number', 'sf-consultant', 'sf-consultant-hint' );
		echo ' />';
		FormRender::message( $errors, 'consultant_number', 'sf-consultant' );
		echo '<p class="description" id="sf-consultant-hint">' . esc_html__( 'Optional; 4–7 Ziffern (1001–9999999). Leer = Platzhalter 99999 — tragen Sie die echte Nummer vor dem ersten Export an Ihre Kanzlei ein; sie nennt sie Ihnen.', 'saldofest' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="sf-client">' . esc_html__( 'Mandantennummer', 'saldofest' ) . '</label></th><td>';
		echo '<input type="text" id="sf-client" name="client_number" inputmode="numeric" class="regular-text" placeholder="z. B. 10001" value="' . esc_attr( FormRender::value( $values, 'client_number', null === $settings['client_number'] ? '' : (string) $settings['client_number'] ) ) . '"';
		FormRender::attrs_drucken( $errors, 'client_number', 'sf-client', 'sf-client-hint' );
		echo ' />';
		FormRender::message( $errors, 'client_number', 'sf-client' );
		echo '<p class="description" id="sf-client-hint">' . esc_html__( 'Optional; 1–5 Ziffern (1–99999). Leer = Platzhalter 1.', 'saldofest' ) . '</p></td></tr>';
		self::account_length_row(
			'sf-account-length',
			(int) FormRender::value( $values, 'account_length', (string) $settings['account_length'] ),
			(int) $settings['account_length'],
			$errors,
			$settings,
			true
		);
		echo '<tr><th scope="row">' . esc_html__( 'Wirtschaftsjahresbeginn', 'saldofest' ) . '</th><td>';
		echo '<strong>01.01.</strong>';
		// LGP-0426-004: Hier stand „sprechen Sie uns vorher an“ - eine Lösung
		// nach dem Gespräch gibt es nicht; die Grenze ist „nie“.
		echo '<p class="description">' . esc_html__( 'Saldofest rechnet mit dem Kalenderjahr als Wirtschaftsjahr — das ist bei Einzelunternehmen und kleinen Kapitalgesellschaften der Regelfall. Ein abweichendes Wirtschaftsjahr unterstützt Saldofest nicht: Buchungsstapel entstehen dann keine. Rechnungen stellt das Plugin trotzdem aus.', 'saldofest' ) . '</p></td></tr>';
		echo '</table>';
		self::waehrungsgrenze();
		self::sitzgrenze();
	}

	/**
	 * Die Grenze der Währung, gesagt, bevor jemand fünf Schritte einrichtet
	 * (Paket 3, LGP-0416-021).
	 *
	 * Saldofest verarbeitet nur Euro. Ein Shop in Franken oder Dollar erfuhr das erst
	 * beim ersten Export - an jeder Bestellung R6. Schritt 1 nannte eine andere
	 * Produktgrenze ausdrücklich (das Wirtschaftsjahr), diese nicht, obwohl
	 * WooCommerce die Grundwährung in einer Option führt.
	 */
	private static function waehrungsgrenze(): void {
		$waehrung = Prefill::shop_waehrung();
		if ( 'EUR' === $waehrung ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html(
			sprintf(
				/* translators: 1: ISO currency code of the shop, e.g. CHF, 2: the same code */
				__( 'Ihr Shop rechnet in %1$s ab. Saldofest verarbeitet nur Euro: Jede Bestellung in einer anderen Währung hält die Prüfliste beim Export an, und es entsteht kein Buchungsstapel für sie. Verkaufen Sie nur in %2$s, ist Saldofest für Ihre Buchhaltung nicht das richtige Werkzeug.', 'saldofest' ),
				$waehrung,
				$waehrung
			)
		) . '</p></div>';
	}

	/**
	 * Saldofest bucht fuer Unternehmen mit Sitz in Deutschland; fuehrt WooCommerce ein anderes Shopland, sagt es Schritt 1
	 * (Paket 3, LGP-0433-004) - Vorschlaege und Buchung folgen derselben Definition von „Inland“ (`Prefill::base_country()`).
	 */
	private static function sitzgrenze(): void {
		$sitz = Prefill::woo_sitzland();
		if ( '' === $sitz || \Saldofest\Extf\EuCountries::HOME === $sitz ) {
			return;
		}
		echo '<div class="notice notice-warning inline"><p>' . esc_html(
			sprintf(
				/* translators: %s: country code of the shop address in WooCommerce */
				__( 'In WooCommerce steht als Shop-Adresse ein Sitz in %s. Saldofest ist für Unternehmen mit Sitz in Deutschland gebaut: Inlandsumsatz ist deutscher Umsatz, und die Vorschläge folgen den deutschen Sätzen. Liegt Ihr Unternehmen nicht in Deutschland, passt Saldofest nicht.', 'saldofest' ),
				$sitz
			)
		) . '</p></div>';
	}

	/**
	 * The Sachkontenlaenge control, shared by the wizard and the settings form - the control that decides whether
	 * every prefilled account validates, so it explains itself.
	 *
	 * The examples come from the chosen chart of accounts. Changing the length moves the stored accounts; the
	 * confirmation box for that exists only once accounts are stored, because before that there is nothing to
	 * move and the server asks for nothing. The box carries the class `sf-bestaetigung`: without JavaScript it
	 * stays open, with it it appears when the selection leaves the stored length.
	 *
	 * @param string                $id             Input id.
	 * @param int                   $selected       Selected length.
	 * @param int                   $stored         Length the stored accounts have.
	 * @param array<string, string> $errors         Findings per field.
	 * @param array<string, mixed>  $settings       Current settings.
	 * @param bool                  $im_assistenten Whether the row stands in the wizard (proposals follow on the
	 *                                              next pages) or in the settings form.
	 */
	public static function account_length_row( string $id, int $selected, int $stored, array $errors, array $settings, bool $im_assistenten ): void {
		$vorgabe = Prefill::defaults_for_skr( (string) ( $settings['skr'] ?? 'skr03' ) );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Sachkontenlänge', 'saldofest' ) . '</label></th><td>';
		echo '<select id="' . esc_attr( $id ) . '" name="account_length" class="sf-length"';
		FormRender::attrs_drucken( $errors, 'account_length', $id, $id . '-hint' );
		echo '>';
		foreach ( range( 4, 8 ) as $len ) {
			echo '<option value="' . esc_attr( (string) $len ) . '"' . selected( $selected, $len, false ) . '>' . esc_html( (string) $len ) . '</option>';
		}
		echo '</select>';
		FormRender::message( $errors, 'account_length', $id );
		echo '<p class="description" id="' . esc_attr( $id ) . '-hint">' . esc_html( self::laenge_hinweis( (int) $vorgabe['revenue_19'], (int) $vorgabe['transit'], $im_assistenten ) ) . '</p>';
		if ( Prefill::has_stored_accounts( $settings ) ) {
			$beispiel = (int) $vorgabe['revenue_19'];
			echo '<div id="' . esc_attr( $id ) . '-confirm-box" class="notice notice-warning inline sf-bestaetigung" style="margin:8px 0;padding:8px 12px"';
			FormRender::zeige_wenn_drucken( 'account_length', (string) $stored );
			echo '>';
			echo '<p style="margin:0 0 6px"><strong>' . esc_html__( 'Sachkontenlänge ändern', 'saldofest' ) . '</strong></p>';
			echo '<p style="margin:0 0 6px">' . esc_html(
				sprintf(
					/* translators: 1: an account, e.g. 4400, 2: the same account with one more digit, e.g. 44000 */
					__( 'Ihre hinterlegten Konten werden dabei auf die neue Länge umgestellt. DATEV erweitert Sachkonten mit Nullen am Ende — aus %1$s wird %2$s; beim Kürzen fallen die Nullen am Ende weg, aus %2$s wird %1$s. Ein Konto, das dabei eine andere Ziffer verlöre, hält die Umstellung an.', 'saldofest' ),
					(string) $beispiel,
					(string) Prefill::at_length( $beispiel, 5 )
				)
			) . '</p>';
			// The account for other revenue lives in the Saldofest app; this change does not reach it.
			echo '<p style="margin:0 0 6px">' . esc_html__( 'Das Konto für sonstige Erlöse führt die Saldofest-App; seine Länge stellen Sie dort um, unter Einstellungen · Automatik.', 'saldofest' ) . '</p>';
			echo '<label><input type="checkbox" name="sf_length_confirm" value="1" /> ' . esc_html__( 'Ja, meine Konten auf die neue Länge umstellen.', 'saldofest' ) . '</label>';
			echo '</div>';
		}
		echo '</td></tr>';
	}

	/**
	 * The hint under the length: examples from the chosen chart, and what follows from it where the row stands.
	 *
	 * @param int  $erloese        The chart's revenue account for 19 %, at four digits.
	 * @param int  $transit        The chart's money-in-transit account, at four digits.
	 * @param bool $im_assistenten Whether the row stands in the wizard.
	 */
	public static function laenge_hinweis( int $erloese, int $transit, bool $im_assistenten ): string {
		$satz = sprintf(
			/* translators: 1: revenue account of the chart, 2: money-in-transit account of the chart */
			__( 'Wie viele Stellen Ihre Sachkonten haben. Standard ist 4 (etwa %1$s und %2$s); manche Kanzleien arbeiten mit 5 oder mehr. Ihre Kanzlei nennt Ihnen den Wert — im Zweifel bleibt es bei 4.', 'saldofest' ),
			(string) $erloese,
			(string) $transit
		);
		return $satz . ' ' . ( $im_assistenten
			? __( 'Die Vorschläge auf den nächsten Seiten richten sich danach.', 'saldofest' )
			: __( 'Alle eingetragenen Konten müssen diese Länge haben.', 'saldofest' ) );
	}

	/**
	 * Step 2: SKR03/SKR04 choice.
	 *
	 * @param array<string, mixed>  $settings Current settings.
	 * @param array<string, mixed>  $values   Submitted values (Befund I-1).
	 * @param array<string, string> $errors   Findings per field.
	 */
	private static function step_kontenrahmen( array $settings, array $values, array $errors = array() ): void {
		$chosen = FormRender::value( $values, 'skr', (string) $settings['skr'] );
		echo '<h2>' . esc_html__( 'Schritt 2 · Kontenrahmen', 'saldofest' ) . '</h2>';
		echo '<fieldset id="sf-w-skr">';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Kontenrahmen wählen', 'saldofest' ) . '</legend>';
		// A finding on the choice is tied to both radios, and so is the sentence about other charts.
		echo '<p><label><input type="radio" name="skr" value="skr03" class="sf-skr"' . checked( $chosen, 'skr03', false );
		FormRender::attrs_drucken( $errors, 'skr', 'sf-w-skr', 'sf-w-skr-hint' );
		echo ' /> <strong>SKR03</strong> — ';
		echo esc_html__( 'Prozessgliederung — der häufigste Rahmen bei kleinen Unternehmen. Im Zweifel fragen Sie Ihre Kanzlei; die Wahl lässt sich später ändern, wirkt aber nur auf künftige Exporte.', 'saldofest' ) . '</label></p>';
		echo '<p><label><input type="radio" name="skr" value="skr04" class="sf-skr"' . checked( $chosen, 'skr04', false );
		FormRender::attrs_drucken( $errors, 'skr', 'sf-w-skr', 'sf-w-skr-hint' );
		echo ' /> <strong>SKR04</strong> — ';
		echo esc_html__( 'Abschlussgliederung — verbreitet bei Kapitalgesellschaften und größeren Betrieben.', 'saldofest' ) . '</label></p>';
		echo '</fieldset>';
		echo '<p class="description" id="sf-w-skr-hint">' . esc_html( self::andere_rahmen_satz() ) . '</p>';
		// Befund 6-2: coming BACK to this step after step 3 or 4 used to
		// switch the chart while the accounts stayed where they were.
		FormRender::message( $errors, 'skr', 'sf-w-skr' );
		self::skr_confirm_box( $settings );
	}

	/**
	 * Der Satz unter „0 % — Inland“, im Assistenten und in den Einstellungen
	 * (Paket 3, LGP-5156-011).
	 *
	 * @param int|null $ku Vorschlag für einen Kleinunternehmer, oder null.
	 */
	public static function inland_null_hinweis( ?int $ku ): string {
		if ( null !== $ku ) {
			return sprintf(
				/* translators: %s: suggested account */
				__( 'Sie sind als Kleinunternehmer nach § 19 UStG eingetragen; Ihre Umsätze buchen hierher. Vorschlag nach DATEV-Standard („Steuerfreie Erlöse Kleinunternehmer“): %s; mit Ihrer Kanzlei abstimmen. Verkaufen Sie daneben Photovoltaikmodule nach § 12 Abs. 3 UStG, nennt Ihre Kanzlei das passende Konto.', 'saldofest' ),
				(string) $ku
			);
		}
		return __( 'Optional — nötig, wenn Sie inländisch mit 0 % verkaufen: Photovoltaikmodule nach § 12 Abs. 3 UStG, oder als Kleinunternehmer nach § 19 UStG. Ohne den Schalter „Kleinunternehmer“ unter E-Rechnung kein Standardwert; mit Ihrer Kanzlei abstimmen.', 'saldofest' );
	}

	/**
	 * Die Grenze „Montagelieferung“ am OSS-Konto, im Assistenten und in den Einstellungen (Paket 3, LGP-2413-001, [829]).
	 *
	 * Die Hilfe beschrieb OSS als das Verfahren für „Privatkunden im EU-Ausland“ - ohne Ausnahme. Eine Lieferung, die der
	 * Händler beim Kunden montiert oder einbaut, ist kein Fernverkauf (§ 3c Abs. 5 Satz 1 Nr. 2 UStG) und gehört nicht in
	 * das OSS-Verfahren (§ 18j Abs. 1 UStG); Saldofest erkennt sie nicht und bucht sie mit dem Satz des Ziellands auf das
	 * OSS-Konto. Die Grenze `montagelieferung` steht seit [823] auf der Website; hier steht sie dort, wo der Händler das
	 * Konto einträgt. Der Wortlaut folgt `fixtures/claims/scope-limits.json`.
	 */
	public static function oss_montage_satz(): string {
		return __( 'Nicht ins OSS gehören Lieferungen, die Sie beim Kunden im EU-Ausland montieren oder einbauen, etwa eine Sauna, eine Küche oder eine Wärmepumpe: Sie werden im Land der Montage erklärt. Saldofest erkennt eine Montage nicht; auch solche Bestellungen stehen im Buchungsstapel auf diesem Konto — sprechen Sie sie mit Ihrer Kanzlei ab.', 'saldofest' );
	}

	/**
	 * Der Satz zu den übrigen DATEV-Kontenrahmen (Paket 3, LGP-0228-025).
	 *
	 * Saldofest kennt nur SKR03 und SKR04. Ein Hofladen mit SKR 14 oder ein
	 * Verein mit seinem Kontenrahmen fand keine Wahl und keinen Satz, wählte einen der
	 * beiden und bekam einen Stapel, der im Kopf einen Rahmen meldet, den sein
	 * Mandant nicht hat. Assistent und Einstellungen sagen es jetzt an der
	 * Auswahl; die Grenzliste der Website (`kontenrahmen`) ebenso.
	 *
	 * Durchsicht D5 (27.10.2026, Übergabe aus D2, LGP-0235-008): Der Vereinskontenrahmen heißt SKR 42. DATEV hat das
	 * Branchenpaket auf Basis SKR 49 abgekündigt (Jahresübernahmen letztmals 2024; datev.de, abgerufen am 27.10.2026);
	 * die Grenzliste sagt es seit Durchsicht D2 so.
	 */
	public static function andere_rahmen_satz(): string {
		return __( 'Saldofest kennt nur diese beiden Kontenrahmen. Führt Ihre Kanzlei Sie in einem anderen DATEV-Kontenrahmen — etwa SKR 14 (Land- und Forstwirtschaft) oder SKR 42 (Vereine, Stiftungen und gGmbH) —, passt Saldofest nicht: Der Buchungsstapel meldet im Kopf SKR03 oder SKR04, und alle Vorschläge gehören zu diesen beiden.', 'saldofest' );
	}

	/**
	 * Woraus die Umsatzsteuer der Inlandsumsätze entsteht (Paket 3, LGP-0416-017, [805]).
	 *
	 * Die Erlöse je Steuersatz buchen ohne Steuerschlüssel; DATEV rechnet die Steuer aus dem Konto heraus. Assistent und
	 * Einstellungen nannten jede Zeile „überschreibbar“ und die Automatik nur beim OSS-Konto, dort als Verbot - ein
	 * Händler konnte daraus kaum schließen, dass sie für die übrigen Zeilen Pflicht ist. Ein Konto ohne Automatik bucht
	 * brutto als Erlös, ohne Umsatzsteuer. Begleitblatt und Seite für Steuerberater sagen es seit [805] der Kanzlei.
	 */
	public static function automatik_satz(): string {
		return __( 'Diese Erlöse buchen ohne Steuerschlüssel: Die Umsatzsteuer rechnet DATEV aus dem Konto heraus. Ein eigenes Konto für 19 % oder 7 % muss deshalb ein Automatikkonto genau dieses Satzes sein — ohne Automatik bucht DATEV den ganzen Bruttobetrag als Erlös, ohne Umsatzsteuer.', 'saldofest' );
	}

	/**
	 * The chart-switch confirmation, rendered wherever the chart can be
	 * switched (Befund A-5 for the settings form, Befund 6-2 for step 2 of
	 * the wizard, which could switch it with no warning at all).
	 *
	 * The save is refused server-side without this box; the script only
	 * reveals it at the moment it becomes relevant. Shown only once accounts
	 * exist - during the first pass of the wizard there is nothing to carry,
	 * and apply_skr_switch() lets that switch through freely.
	 *
	 * @param array<string, mixed> $settings Current settings.
	 */
	public static function skr_confirm_box( array $settings ): void {
		if ( ! Prefill::has_stored_accounts( $settings ) ) {
			return;
		}
		$accounts_skr = (string) ( $settings['accounts_skr'] ?? $settings['skr'] );
		// Befund P-4-002, zweite Haelfte - siehe die Begruendung bei der
		// Sachkontenlaenge oben: ohne JavaScript bleibt der Kasten stehen.
		echo '<div id="sf-skr-confirm-box" class="notice notice-warning inline sf-bestaetigung" style="margin:8px 0;padding:8px 12px"';
		FormRender::zeige_wenn_drucken( 'skr', $accounts_skr );
		echo '>';
		echo '<p style="margin:0 0 6px"><strong>' . esc_html__( 'Kontenrahmen wechseln', 'saldofest' ) . '</strong></p>';

		/*
		 * Paket 3 (LGP-0220-001, LGP-0228-002): Hier stand „Für das Ausfuhr-,
		 * das OSS- und das Sonstige-Erlöse-Konto gibt es keine Standardwerte —
		 * diese behalten ihren Wert“. Der amtliche Kontenrahmen führt für
		 * Ausfuhr, OSS und 0 % feste Gegenstücke; „behalten“ hieß, dass ein
		 * SKR04-Stapel Konten der Klasse 8 buchte. Das 0-%-Inlandskonto, das
		 * ebenso stehen blieb, nannte der Kasten gar nicht, und die Zeile
		 * „Ohne Zahlart“ bekam still das Geldtransitkonto. Die Sätze sagen jetzt,
		 * was `Prefill::remap_accounts_to_skr()` tut.
		 */
		echo '<p style="margin:0 0 6px">' . esc_html__( 'Jedes Konto wechselt dabei in den neuen Kontenrahmen. Führt DATEV dort ein festes Gegenstück, steht danach dieses — etwa 4400 statt 8400 (Erlöse 19 %), 4120 statt 8120 (Ausfuhr), 1600 statt 1000 (Kasse), und umgekehrt. Hat ein Konto keines, bekommt es den Vorschlag des neuen Kontenrahmens; eigene Änderungen gehen dabei verloren.', 'saldofest' ) . '</p>';
		echo '<p style="margin:0 0 6px">' . esc_html__( 'Konten ohne Gegenstück und ohne Vorschlag — etwa ein eigenes Ausfuhr-, OSS- oder 0-%-Konto, ein Erlöskonto für einen anderen Satz als 19 % und 7 % oder das Konto für Bestellungen ohne Zahlart — werden geleert. Tragen Sie sie danach neu ein; die Prüfliste nennt jedes, das ein Monat braucht. Das Konto für sonstige Erlöse stellen Sie in der Saldofest-App um.', 'saldofest' ) . '</p>';
		// Paket 3 (LGP-0421-011, [829]): Der Wechsel hat kein „ab Monat“ - er gilt fuer jeden Lauf ab jetzt, auch fuer den neuen
		// Lauf eines Monats, der schon bei der Kanzlei liegt. Der Kasten nannte bis dahin nur das Umstellen der Konten.
		echo '<p style="margin:0 0 6px">' . esc_html__( 'Der Wechsel gilt für jeden Export ab jetzt – auch für einen neuen Lauf eines Monats, der schon bei Ihrer Kanzlei liegt: Er bucht dann mit den neuen Konten, und der Bereich „Export“ fragt vorher nach. Wechseln Sie den Kontenrahmen am besten zum Beginn eines Wirtschaftsjahres und in Absprache mit Ihrer Kanzlei.', 'saldofest' ) . '</p>';
		echo '<label><input type="checkbox" name="sf_skr_confirm" value="1" /> ' . esc_html__( 'Ja, meine Konten in den neuen Kontenrahmen umstellen.', 'saldofest' ) . '</label>';
		echo '</div>';
	}

	/**
	 * Step 3: revenue account per tax rate, prefilled (Blaupause 5.4).
	 *
	 * @param array<string, mixed>  $settings Current settings.
	 * @param array<string, mixed>  $values   Submitted values (Befund I-1).
	 * @param array<string, string> $errors   Findings per field.
	 */
	private static function step_erloeskonten( array $settings, array $values, array $errors ): void {
		$skr      = (string) $settings['skr'];
		$length   = (int) $settings['account_length'];
		$defaults = Prefill::defaults_for_skr( $skr, $length );
		// K-3: the same union the settings page shows, so the two never
		// disagree about which rates exist.
		$observed_rates = \Saldofest\Observed::tax_rates();
		$rows           = SettingsRows::revenue_rows(
			(array) $settings['revenue_accounts'],
			$observed_rates['configured'],
			$observed_rates['observed'],
			$skr,
			$length
		);
		// A rejected submission wins over both: the merchant must see what
		// they typed, not what was stored before they typed it.
		$draft_rates = FormRender::list_value( $values, 'revenue_rate', array() );
		if ( array() !== $draft_rates ) {
			// Befund 6-13: the draft has to keep the requirement of each row,
			// or a rejected submission would turn every optional row back
			// into a mandatory one on the very screen that explains why it
			// is not.
			$rows = SettingsRows::aus_entwurf(
				$rows,
				$draft_rates,
				FormRender::list_value( $values, 'revenue_account', array() ),
				// Paket 3 (LGP-5158-002, [829]): und die eingetippten Erlösschmälerungskonten.
				array_key_exists( 'revenue_refund_account', $values ) ? FormRender::list_value( $values, 'revenue_refund_account', array() ) : null
			);
		}

		echo '<h2>' . esc_html__( 'Schritt 3 · Erlöskonten', 'saldofest' ) . '</h2>';
		echo '<p>' . esc_html__( 'Jeder in WooCommerce eingerichtete Steuersatz erhält ein Erlöskonto. Die Vorschläge folgen dem DATEV-Standard; jede Zeile ist überschreibbar. Pflicht ist eine Zeile erst, wenn Bestellungen diesen Satz wirklich buchen — ein alter Satz aus Ihrer Steuertabelle hält die Einrichtung nicht auf.', 'saldofest' ) . ' ' . esc_html( self::automatik_satz() ) . '</p>';
		echo '<table class="widefat striped sf-stapel" style="max-width:640px"><thead><tr><th scope="col">' . esc_html__( 'Steuersatz', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Erlöskonto', 'saldofest' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $i => $row ) {
			$rate    = CompanionSheet::format_rate( (float) $row['rate'] );
			$account = $row['account'] ?? null;
			$id      = 'sf-rev-' . (string) $i;
			echo '<tr><td><label for="' . esc_attr( $id ) . '">' . esc_html( $rate . ' %' ) . '</label>';
			// Befund A22b-03: `(string) (float)` folgt der ini-Direktive
			// `precision` des Wirts - unter `precision=6` wird aus 19.0 die
			// Zeichenkette "19" und aus einem krummen Satz eine
			// Exponentialschreibweise, die `floatval` beim Zurueckschicken
			// nicht mehr trifft. Der Satz hat vier Nachkommastellen
			// (`numeric(7,4)`), und die stehen jetzt da.
			echo '<input type="hidden" name="revenue_rate[]" value="' . esc_attr( CompanionSheet::rate_value( (float) $row['rate'] ) ) . '" /></td>';
			echo '<td><input type="text" inputmode="numeric" id="' . esc_attr( $id ) . '" name="revenue_account[]" value="' . esc_attr( null === $account ? '' : (string) $account ) . '"';
			FormRender::attrs_drucken( $errors, 'revenue_account.' . $i, $id );
			echo ' />';
			// Befund 6-13: a row without a proposal used to be an empty field
			// with no explanation and a hard requirement behind it.
			if ( '' === (string) $account ) {
				echo '<p class="description">' . esc_html(
					SettingsRows::no_standard_account_hint( true === ( $row['required'] ?? true ), (string) ( $row['source'] ?? 'shop' ) )
				) . '</p>';
			}
			FormRender::message( $errors, 'revenue_account.' . $i, $id );
			echo '</td></tr>';
		}
		// Befund B-07 (Gang 5): „B2B" stand an der Eingabestelle, das deutsche
		// Wort in der Fehlermeldung zu genau diesem Feld - der Haendler kann
		// nicht sicher sein, dass es dasselbe Konto ist.
		$felder = SettingsPage::named_account_labels();
		echo '<tr><td><label for="sf-igl">' . esc_html( $felder['zero_rate_eu_b2b_account']['label'] ) . '</label></td>';
		echo '<td><input type="text" inputmode="numeric" id="sf-igl" name="zero_rate_eu_b2b_account" value="' . esc_attr( FormRender::value( $values, 'zero_rate_eu_b2b_account', null === $settings['zero_rate_eu_b2b_account'] ? (string) $defaults['igl'] : (string) $settings['zero_rate_eu_b2b_account'] ) ) . '"';
		FormRender::attrs_drucken( $errors, 'zero_rate_eu_b2b_account', 'sf-igl' );
		echo ' />';
		FormRender::message( $errors, 'zero_rate_eu_b2b_account', 'sf-igl' );
		echo '</td></tr>';
		// K-3: the domestic zero rate had no field anywhere, while R1 blocked
		// every export that met one - and a Kleinunternehmer shop meets one
		// on every single order.
		// LGP-5156-011: Ist der Shop Kleinunternehmer, steht der Vorschlag im
		// Feld - sonst endete sein erster Export mit R1.
		$ku         = Prefill::kleinunternehmer_konto( $skr, $length );
		$inland     = $settings['zero_rate_domestic_account'] ?? null;
		$inland_neu = null === $ku ? '' : (string) $ku;
		echo '<tr><td><label for="sf-zero-domestic">' . esc_html( $felder['zero_rate_domestic_account']['label'] ) . '</label>';
		echo '<p class="description" id="sf-zero-domestic-hint">' . esc_html( self::inland_null_hinweis( $ku ) ) . '</p></td>';
		echo '<td><input type="text" inputmode="numeric" id="sf-zero-domestic" name="zero_rate_domestic_account" value="' . esc_attr( FormRender::value( $values, 'zero_rate_domestic_account', null === $inland ? $inland_neu : (string) $inland ) ) . '"';
		FormRender::attrs_drucken( $errors, 'zero_rate_domestic_account', 'sf-zero-domestic', 'sf-zero-domestic-hint' );
		echo ' />';
		FormRender::message( $errors, 'zero_rate_domestic_account', 'sf-zero-domestic' );
		echo '</td></tr>';
		echo '<tr><td><label for="sf-export0">' . esc_html( $felder['zero_rate_export_account']['label'] ) . '</label>';
		echo '<p class="description" id="sf-export0-hint">' . esc_html( $felder['zero_rate_export_account']['hint'] ) . '</p></td>';
		echo '<td><input type="text" inputmode="numeric" id="sf-export0" name="zero_rate_export_account" value="' . esc_attr( FormRender::value( $values, 'zero_rate_export_account', null === $settings['zero_rate_export_account'] ? '' : (string) $settings['zero_rate_export_account'] ) ) . '"';
		FormRender::attrs_drucken( $errors, 'zero_rate_export_account', 'sf-export0', 'sf-export0-hint' );
		echo ' />';
		FormRender::message( $errors, 'zero_rate_export_account', 'sf-export0' );
		echo '</td></tr>';
		// Befund I-4: the OSS account was only mentioned here and lived on the
		// settings page - while every foreign EU rate was demanded as its own
		// mandatory row. Now the rates that book through it are named, and the
		// account itself is right here.
		$oss_rates = Prefill::woo_tax_rates_split()['foreign'];
		echo '<tr><td><label for="sf-oss">' . esc_html( $felder['oss_revenue_account']['label'] ) . '</label>';
		echo '<p class="description" id="sf-oss-hint">' . esc_html( $felder['oss_revenue_account']['hint'] ) . '</p></td>';
		echo '<td><input type="text" inputmode="numeric" id="sf-oss" name="oss_revenue_account" value="' . esc_attr( FormRender::value( $values, 'oss_revenue_account', null === $settings['oss_revenue_account'] ? '' : (string) $settings['oss_revenue_account'] ) ) . '"';
		FormRender::attrs_drucken( $errors, 'oss_revenue_account', 'sf-oss', 'sf-oss-hint' );
		echo ' />';
		FormRender::message( $errors, 'oss_revenue_account', 'sf-oss' );
		echo '</td></tr>';
		self::service_rows( $settings, $values, $errors, $defaults );

		/*
		 * Saetze aus dem Drittland (britische VAT, Schweizer MWST, norwegische MVA) standen unten als „EU-Steuersaetze …
		 * ueber das OSS-Konto“ - sie buchen aber netto als Ausfuhr und mit
		 * der Steuer auf das Konto fuer auslaendische Umsatzsteuer, und das bot der Assistent nicht an. Es steht hier,
		 * sobald der Shop einen solchen Satz fuehrt oder ein Konto eingetragen ist. Ohne Vorschlag: Kein DATEV-Rahmen hat
		 * dafuer ein Standardkonto.
		 */
		$drittland_saetze  = Prefill::woo_tax_rates_split()['drittland'];
		$fremd_gespeichert = null === ( $settings['foreign_tax_account'] ?? null ) ? '' : (string) $settings['foreign_tax_account'];
		if ( array() !== $drittland_saetze || '' !== $fremd_gespeichert ) {
			echo '<tr><td><label for="sf-foreign-tax">' . esc_html( $felder['foreign_tax_account']['label'] ) . '</label>';
			echo '<p class="description" id="sf-foreign-tax-hint">' . esc_html( $felder['foreign_tax_account']['hint'] ) . '</p></td>';
			echo '<td><input type="text" inputmode="numeric" id="sf-foreign-tax" name="foreign_tax_account" value="' . esc_attr( FormRender::value( $values, 'foreign_tax_account', $fremd_gespeichert ) ) . '"';
			FormRender::attrs_drucken( $errors, 'foreign_tax_account', 'sf-foreign-tax', 'sf-foreign-tax-hint' );
			echo ' />';
			FormRender::message( $errors, 'foreign_tax_account', 'sf-foreign-tax' );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		if ( array() !== $drittland_saetze ) {
			echo '<details style="margin-top:12px;max-width:640px"><summary>' . esc_html(
				sprintf(
					/* translators: %s: number of tax rates of countries outside the EU */
					_n(
						'%s Steuersatz eines Lands außerhalb der EU — bucht auf das Konto für ausländische Umsatzsteuer',
						'%s Steuersätze von Ländern außerhalb der EU — buchen auf das Konto für ausländische Umsatzsteuer',
						count( $drittland_saetze ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $drittland_saetze ) )
				)
			) . '</summary><ul style="margin-top:8px">';
			foreach ( $drittland_saetze as $entry ) {
				echo '<li>' . esc_html( CompanionSheet::format_rate( (float) $entry['rate'] ) . ' % · ' . (string) $entry['country'] ) . '</li>';
			}
			echo '</ul><p class="description">' . esc_html__( 'Aus deutscher Sicht bleibt eine Lieferung in diese Länder eine steuerfreie Ausfuhr: Der Umsatz bucht netto auf das Ausfuhrkonto, die Steuer des Ziellands auf das Konto oben. Ein Erlöskonto je Satz ist hier nicht nötig.', 'saldofest' ) . '</p></details>';
		}
		if ( array() !== $oss_rates ) {
			// Befund B-31 (Gang 5): Der Block erscheint ab EINEM Lieferland -
			// dem Normalfall eines kleinen Shops -, und dort stand „1
			// EU-Steuersätze anderer Lieferländer".
			echo '<details style="margin-top:12px;max-width:640px"><summary>' . esc_html(
				sprintf(
					/* translators: %s: number of foreign EU tax rates */
					_n(
						'%s EU-Steuersatz eines anderen Lieferlandes — hier ist nichts einzutragen',
						'%s EU-Steuersätze anderer Lieferländer — hier ist nichts einzutragen',
						count( $oss_rates ),
						'saldofest'
					),
					\Saldofest\Format::count( count( $oss_rates ) )
				)
			) . '</summary><ul style="margin-top:8px">';
			foreach ( $oss_rates as $entry ) {
				echo '<li>' . esc_html( CompanionSheet::format_rate( (float) $entry['rate'] ) . ' % · ' . (string) $entry['country'] ) . '</li>';
			}
			echo '</ul><p class="description">' . esc_html__( 'Diese Sätze gehören zu EU-Fernverkaufsklassen. Sie buchen über das OSS-Konto oben — ein eigenes Erlöskonto je Satz wäre falsch und würde die OSS-Behandlung abschalten.', 'saldofest' ) . '</p></details>';
		}
		echo '<p class="description">' . esc_html__( 'Versanderlöse fließen in das Erlöskonto des jeweiligen Steuersatzes ein.', 'saldofest' ) . '<br />';
		// Paket 3 (LGP-5158-002, [829]): Hier stand „Erstattungen buchen automatisch gegen dasselbe Erlöskonto.“ - seit es
		// das Erlösschmälerungskonto gibt, nur noch, wenn darunter keines steht.
		echo esc_html__( 'Erstattungen buchen gegen dasselbe Erlöskonto — es sei denn, Sie tragen darunter ein eigenes Konto für Erstattungen ein.', 'saldofest' ) . '</p>';
		self::erstattung_tabelle( $rows, $skr, $length, $errors, 'sf' );
	}

	/**
	 * Die wahlweisen Erlösschmälerungskonten je Steuersatz - im Assistenten und in den Einstellungen dieselbe Tabelle
	 * (Paket 3, LGP-5158-002, DECISIONS [829]).
	 *
	 * Erstattungen buchten immer gegen das Erlöskonto ihres Satzes. Das ist zulässig, aber viele Kanzleien trennen
	 * Rücksendungen und Erstattungen für die Auswertung auf einem Erlösschmälerungskonto (SKR03 8720/8710, SKR04
	 * 4720/4710) und buchten jede Zeile von Hand um. Die Tabelle steht eingeklappt unter den Erlöskonten - wer nichts
	 * einträgt, bucht wie bisher -, und offen, sobald ein Konto darin steht oder ein Feld eine Meldung hat. Ihre Zeilen
	 * folgen den Erlöszeilen darüber in derselben Reihenfolge; der Vorschlag steht unter dem Feld, nicht darin.
	 *
	 * @param array<int, array<string, mixed>> $rows   Erlöszeilen (`SettingsRows::revenue_rows()`, `aus_entwurf()`).
	 * @param string                           $skr    Kontenrahmen der Konten.
	 * @param int                              $length Sachkontenlänge.
	 * @param array<string, string>            $errors Meldungen je Feld.
	 * @param string                           $prefix Kennungsvorsilbe der Seite (`sf` im Assistenten, `sf-s` in den Einstellungen).
	 */
	public static function erstattung_tabelle( array $rows, string $skr, int $length, array $errors, string $prefix ): void {
		if ( array() === $rows ) {
			return;
		}
		$offen = false;
		foreach ( $rows as $i => $row ) {
			if ( '' !== trim( (string) ( $row['refund_account'] ?? '' ) ) || isset( $errors[ 'revenue_refund_account.' . $i ] ) ) {
				$offen = true;
			}
		}
		echo '<details class="sf-erstattungen" style="margin-top:12px;max-width:640px"' . ( $offen ? ' open' : '' ) . '>';
		echo '<summary>' . esc_html__( 'Erstattungen auf ein eigenes Konto buchen (Erlösschmälerung)', 'saldofest' ) . '</summary>';
		echo '<p class="description">' . esc_html( SettingsRows::erstattung_hinweis() ) . '</p>';
		echo '<table class="widefat striped sf-stapel" style="max-width:640px"><thead><tr><th scope="col">' . esc_html__( 'Steuersatz', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Erlösschmälerungskonto', 'saldofest' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $i => $row ) {
			$satz = (float) $row['rate'];
			$id   = $prefix . '-erst-' . (string) $i;
			echo '<tr id="' . esc_attr( \Saldofest\Checks\FixTargets::zeile_erstattung( $satz ) ) . '"><td><label for="' . esc_attr( $id ) . '">' . esc_html(
				sprintf(
					/* translators: %s: tax rate like "19,00" */
					__( 'Erstattungen zu %s %%', 'saldofest' ),
					CompanionSheet::format_rate( $satz )
				)
			) . '</label>';
			echo '<p class="description">' . esc_html( SettingsRows::erstattung_vorschlag_satz( $skr, $satz, $length ) ) . '</p></td>';
			echo '<td><input type="text" inputmode="numeric" id="' . esc_attr( $id ) . '" name="revenue_refund_account[]" value="' . esc_attr( (string) ( $row['refund_account'] ?? '' ) ) . '"';
			FormRender::attrs_drucken( $errors, 'revenue_refund_account.' . $i, $id );
			echo ' />';
			FormRender::message( $errors, 'revenue_refund_account.' . $i, $id );
			echo '</td></tr>';
		}
		echo '</tbody></table></details>';
	}

	/**
	 * Die drei Konten der sonstigen Leistungen und das Gutscheinkonto in Schritt 3, mit Vorschlag (LGP-0295-001, [801]).
	 *
	 * Anders als Ausfuhr und OSS-Waren gibt es für sie in beiden Kontenrahmen ein Standardkonto - also steht es im Feld,
	 * wie beim igL-Konto, und der Satz darunter sagt, dass es ein Vorschlag ist ([728]).
	 *
	 * @param array<string, mixed>  $settings Current settings.
	 * @param array<string, mixed>  $values   Submitted values (Befund I-1).
	 * @param array<string, string> $errors   Findings per field.
	 * @param array<string, int>    $defaults SKR defaults at the configured length.
	 */
	private static function service_rows( array $settings, array $values, array $errors, array $defaults ): void {
		/* translators: %s: suggested account */
		$leistung = __( 'Nur für Bestellungen, in denen jeder Artikel virtuell oder herunterladbar ist — Downloads, Lizenzen, Online-Kurse. Vorschlag nach DATEV-Standard: %s; mit Ihrer Kanzlei abstimmen.', 'saldofest' );
		/* translators: %s: suggested account */
		$gutschein = __( 'Für Geschenkgutscheine, die im ganzen Sortiment einlösbar sind: Ihr Verkauf ist kein Umsatz und bucht ohne Steuerschlüssel hierher. Vorschlag nach DATEV-Standard („Ausgegebene Geschenkgutscheine“): %s; mit Ihrer Kanzlei abstimmen.', 'saldofest' );
		$rows      = array(
			'zero_rate_eu_service_account'            => array(
				'id'    => 'sf-eu-service',
				'label' => __( '0 % — sonstige Leistung an EU-Unternehmen (nicht steuerbar, Kz 21)', 'saldofest' ),
				'hint'  => $leistung,
			),
			'zero_rate_third_country_service_account' => array(
				'id'    => 'sf-third-service',
				'label' => __( '0 % — sonstige Leistung ins Drittland (nicht steuerbar, Kz 45)', 'saldofest' ),
				'hint'  => $leistung,
			),
			'oss_service_account'                     => array(
				'id'    => 'sf-oss-service',
				'label' => __( 'OSS — elektronische Dienstleistungen (BU 250)', 'saldofest' ),
				'hint'  => $leistung,
			),
			// Paket 3 ([801], LGP-5156-009): kein Erloeskonto - der Verkauf eines Mehrzweck-Gutscheins ist kein Umsatz.
			'voucher_account'                         => array(
				'id'    => 'sf-voucher',
				'label' => __( 'Konto für ausgegebene Mehrzweck-Gutscheine', 'saldofest' ),
				'hint'  => $gutschein,
			),
		);
		foreach ( $rows as $field => $row ) {
			$vorschlag = (string) $defaults[ \Saldofest\Prefill::SUGGESTED_ACCOUNT_FIELDS[ $field ] ];
			$stored    = $settings[ $field ] ?? null;
			echo '<tr><td><label for="' . esc_attr( $row['id'] ) . '">' . esc_html( $row['label'] ) . '</label>';
			echo '<p class="description">' . esc_html( sprintf( $row['hint'], $vorschlag ) ) . '</p></td>';
			echo '<td><input type="text" inputmode="numeric" id="' . esc_attr( $row['id'] ) . '" name="' . esc_attr( $field ) . '" value="' . esc_attr( FormRender::value( $values, $field, null === $stored ? $vorschlag : (string) $stored ) ) . '"';
			FormRender::attrs_drucken( $errors, $field, $row['id'] );
			echo ' />';
			FormRender::message( $errors, $field, $row['id'] );
			echo '</td></tr>';
		}
	}

	/**
	 * Step 4: payment account per active gateway, prefilled (Blaupause 5.4).
	 *
	 * @param array<string, mixed>  $settings Current settings.
	 * @param array<string, mixed>  $values   Submitted values (Befund I-1).
	 * @param array<string, string> $errors   Findings per field.
	 */
	private static function step_zahlarten( array $settings, array $values, array $errors ): void {
		$skr    = (string) $settings['skr'];
		$length = (int) $settings['account_length'];
		// K-3: registered gateways and gateways seen in orders, not only the
		// ones "available" for the current (empty) cart.
		$observed_gateways = \Saldofest\Observed::gateways();
		$rows              = SettingsRows::payment_rows(
			(array) $settings['payment_accounts'],
			$observed_gateways['registered'],
			$observed_gateways['observed'],
			$skr,
			$length,
			// LGP-2367-001: vorgeschlagen wird das Geldtransitkonto, das hier steht.
			null === $settings['transit_account'] ? null : (int) $settings['transit_account']
		);
		// LGP-0228-021: Hier stand `defaults_for_skr( $skr )` - ohne Länge.
		// Bei fünf Stellen schlug der Schritt Geldtransit und Gebühren
		// vierstellig vor, direkt neben der richtig verlängerten Zahlart, und
		// wies die eigenen Vorschläge ab.
		$defaults       = Prefill::defaults_for_skr( $skr, $length );
		$draft_gateways = FormRender::list_value( $values, 'payment_gateway', array() );
		if ( array() !== $draft_gateways ) {
			$abgeschaltet = array();
			foreach ( $rows as $row ) {
				$abgeschaltet[ (string) $row['gateway_id'] ] = true === ( $row['abgeschaltet'] ?? false );
			}
			$draft_titles   = FormRender::list_value( $values, 'payment_title', array() );
			$draft_accounts = FormRender::list_value( $values, 'payment_account', array() );
			$rows           = array();
			foreach ( $draft_gateways as $index => $gateway_id ) {
				$rows[] = array(
					'gateway_id'   => (string) $gateway_id,
					'title'        => (string) ( $draft_titles[ $index ] ?? $gateway_id ),
					'account'      => (string) ( $draft_accounts[ $index ] ?? '' ),
					'abgeschaltet' => $abgeschaltet[ (string) $gateway_id ] ?? false,
				);
			}
		}

		/*
		 * LGP-0220-019: Hier standen JEDE registrierte Zahlart als Pflichtzeile
		 * - auch abgeschaltete - und darunter ein Block „Weitere (inaktive)
		 * Zahlarten“, gemessen an `get_available_payment_gateways()` ohne
		 * Warenkorb: Nachnahme oder Klarna erschienen dort als inaktiv, obwohl
		 * der Shop sie anbietet, und jede Zahlart im Block stand zugleich oben.
		 * Der Satz darunter versprach ein Konto „automatisch beim Aktivieren“,
		 * das es nicht gab. Jetzt misst der Schalter in WooCommerce (`enabled`),
		 * jede Zahlart steht genau einmal, und die abgeschalteten bekommen ihr
		 * Konto wirklich - es wird mit gespeichert.
		 */
		$aktiv = array();
		$aus   = array();
		foreach ( $rows as $row ) {
			if ( true === ( $row['abgeschaltet'] ?? false ) ) {
				$aus[] = $row;
				continue;
			}
			$aktiv[] = $row;
		}

		echo '<h2>' . esc_html__( 'Schritt 4 · Zahlarten', 'saldofest' ) . '</h2>';

		/*
		 * LGP-0228-016, LGP-2367-001, LGP-0220-016: Hier stand „alles Übrige
		 * läuft über das Geldtransitkonto“ - und darunter am Feld, das
		 * Geldtransitkonto sei für Auszahlungen der Zahlungsdienstleister. Jede
		 * Zahlart bucht auf das Konto ihrer Zeile; das Geldtransitkonto ist für
		 * die übrigen nur der Vorschlag. Und der Vorschlag für PayPal ist im
		 * DATEV-Rahmen ein echtes Bankkonto („Bank 1“) - das stand nirgends.
		 */
		// Paket 5 (LGP-0428-001): Nachnahme und Kauf auf Rechnung sind eine offene Forderung, kein Geld unterwegs.
		// Paket 5 (LGP-7050-020): das Forderungskonto aus den Vorgaben - in Rahmen und Laenge dieses Shops, nicht als feste Zahl.
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: suggested receivable account */
				__( 'Jede Zahlart bucht gegen das Finanz- oder Verrechnungskonto in ihrer Zeile. Für PayPal, Stripe und Klarna schlägt Saldofest je ein eigenes Konto vor, für Nachnahme und Kauf auf Rechnung das Forderungskonto %s: Bis die Zahlung eingeht, ist der Betrag eine offene Forderung, kein Geld unterwegs. Für alle übrigen, etwa die Überweisung, schlägt es das Geldtransitkonto unten vor: das Zwischenkonto für Geld, das unterwegs ist und noch nicht auf dem Bankkonto liegt. Ihre Kanzlei entscheidet; jedes Konto lässt sich ändern.', 'saldofest' ),
				(string) $defaults['receivable']
			)
		) . '</p>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: suggested PayPal account */
				__( 'Der Vorschlag für PayPal, %s, heißt im DATEV-Kontenrahmen „Bank 1“. Führt Ihre Kanzlei darauf schon ein Bankkonto, tragen Sie ein anderes ein.', 'saldofest' ),
				(string) $defaults['paypal']
			)
		) . '</p>';
		echo '<table class="widefat striped sf-stapel" style="max-width:640px"><thead><tr><th scope="col">' . esc_html__( 'Zahlart', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Konto', 'saldofest' ) . '</th></tr></thead><tbody>';
		$i = 0;
		foreach ( $aktiv as $row ) {
			self::payment_row( $row, $i++, $errors );
		}
		echo '</tbody></table>';
		if ( array() !== $aus ) {
			// Steht ein Befund in einer abgeschalteten Zahlart, ist der Block offen.
			$offen = false;
			$bis   = $i + count( $aus );
			for ( $n = $i; $n < $bis; $n++ ) {
				$offen = $offen || isset( $errors[ 'payment_account.' . $n ] );
			}
			echo '<details style="margin-top:12px;max-width:640px"' . ( $offen ? ' open' : '' ) . '><summary>' . esc_html(
				sprintf(
					/* translators: %s: number of disabled payment methods */
					_n( '%s in WooCommerce abgeschaltete Zahlart', '%s in WooCommerce abgeschaltete Zahlarten', count( $aus ), 'saldofest' ),
					\Saldofest\Format::count( count( $aus ) )
				)
			) . '</summary>';
			echo '<p class="description">' . esc_html__( 'Eine abgeschaltete Zahlart bucht nichts. Ihr Konto wird trotzdem mit gespeichert, damit sie gleich buchen kann, sobald Sie sie einschalten; ändern lässt es sich hier oder unter Einstellungen · Zahlarten.', 'saldofest' ) . '</p>';
			echo '<table class="widefat striped sf-stapel"><thead><tr><th scope="col">' . esc_html__( 'Zahlart', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Konto', 'saldofest' ) . '</th></tr></thead><tbody>';
			foreach ( $aus as $row ) {
				self::payment_row( $row, $i++, $errors );
			}
			echo '</tbody></table></details>';
		}
		self::role_account_fields(
			array(
				'transit_account' => FormRender::value( $values, 'transit_account', (string) ( $settings['transit_account'] ?? $defaults['transit'] ) ),
				'fee_account'     => FormRender::value( $values, 'fee_account', (string) ( $settings['fee_account'] ?? $defaults['fee_account'] ) ),
			),
			$errors,
			'sf-w'
		);
	}

	/**
	 * Eine Zeile der Zahlarten-Tabelle von Schritt 4.
	 *
	 * @param array<string, mixed>  $row    Zeile aus `SettingsRows::payment_rows()` oder dem Entwurf.
	 * @param int                   $i      Stelle im abgeschickten Formular.
	 * @param array<string, string> $errors Findings per field.
	 */
	private static function payment_row( array $row, int $i, array $errors ): void {
		$gateway_id = (string) $row['gateway_id'];
		$title      = FormRender::gateway_label( $gateway_id, (string) ( $row['title'] ?? '' ) );
		$hint       = FormRender::gateway_hint( $gateway_id );
		$id         = 'sf-pay-' . (string) $i;
		// Befund P-3-005: Der technische Bezeichner steht in einem
		// grauen Kasten - und die Zeile „Ohne Zahlart" hat keinen.
		// Bis zum 21.09.2026 stand dort ein LEERER Kasten von 10 x 20
		// Pixeln, der sich wie ein Darstellungsfehler liest. Was es
		// nicht gibt, bekommt keine Schachtel.
		echo '<tr><td><label for="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</label>';
		if ( '' !== trim( $gateway_id ) ) {
			echo ' <code>' . esc_html( $gateway_id ) . '</code>';
		}
		if ( '' !== $hint ) {
			echo '<p class="description">' . esc_html( $hint ) . '</p>';
		}
		echo '<input type="hidden" name="payment_gateway[]" value="' . esc_attr( $gateway_id ) . '" />';
		echo '<input type="hidden" name="payment_title[]" value="' . esc_attr( $title ) . '" /></td>';
		echo '<td><input type="text" inputmode="numeric" id="' . esc_attr( $id ) . '" name="payment_account[]" value="' . esc_attr( (string) ( $row['account'] ?? '' ) ) . '"';
		FormRender::attrs_drucken( $errors, 'payment_account.' . $i, $id );
		echo ' />';
		FormRender::message( $errors, 'payment_account.' . $i, $id );
		echo '</td></tr>';
	}

	/**
	 * Geldtransit and Gebuehrenkonto as real inputs.
	 *
	 * Befund I-2: they were hidden fields here and did not exist at all in
	 * the settings form - so R4 and R10 could block the export on an account
	 * the merchant had never seen and could not reach.
	 *
	 * @param array<string, string> $current Field key => current value.
	 * @param array<string, string> $errors  Findings per field.
	 * @param string                $prefix  Id prefix (the two forms coexist).
	 */
	public static function role_account_fields( array $current, array $errors, string $prefix ): void {
		$fields = array(
			// LGP-0228-016: Hier stand „Zwischenkonto für Auszahlungen der
			// Zahlungsdienstleister — es gleicht sich mit jedem Bankeingang
			// wieder aus“ - die Rolle im Dienst. Im Stapel des Plugins bucht
			// das Feld selbst nichts; es ist der Vorschlag für die Zahlarten
			// ohne Zahlungsdienstleister, und ausgleichen tut es sich nur, wenn
			// die Kanzlei den Bankeingang dagegen bucht.
			'transit_account' => array(
				__( 'Geldtransitkonto', 'saldofest' ),
				__( 'Zwischenkonto für Geld, das unterwegs ist. Saldofest schlägt es den Zahlarten ohne Zahlungsdienstleister vor — gebucht wird auf das Konto in deren Zeile oben. In den Buchungsstapeln der Saldofest-App stehen hier außerdem die Auszahlungen von PayPal, Stripe und Klarna. Es gleicht sich aus, wenn Ihre Kanzlei die Bankeingänge dagegen bucht.', 'saldofest' ),
			),
			'fee_account'     => array(
				__( 'Gebührenkonto', 'saldofest' ),
				WizardActions::rolle_ist_pflicht( 'fee_account' )
					? __( 'Aufwandskonto für die Gebühren von PayPal, Stripe und Klarna.', 'saldofest' )
					: __( 'Aufwandskonto für die Gebühren von PayPal, Stripe und Klarna. Gebraucht wird es erst mit dem Abgleich der Saldofest-App – der Buchungsstapel dieses Plugins enthält keine Gebühren. Der Vorschlag passt zu Ihrem Kontenrahmen.', 'saldofest' ),
			),
		);
		echo '<table class="form-table" role="presentation" style="max-width:640px">';
		foreach ( $fields as $key => $labels ) {
			$id = $prefix . '-' . str_replace( '_', '-', $key );
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $labels[0] ) . '</label></th><td>';
			echo '<input type="text" inputmode="numeric" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" value="' . esc_attr( $current[ $key ] ?? '' ) . '"';
			FormRender::attrs_drucken( $errors, $key, $id, $id . '-hint' );
			echo ' />';
			FormRender::message( $errors, $key, $id );
			echo '<p class="description" id="' . esc_attr( $id ) . '-hint">' . esc_html( $labels[1] ) . '</p>';
			echo '</td></tr>';
		}
		echo '</table>';
	}

	/**
	 * Step 5: read-only summary before the first export.
	 *
	 * @param array<string, mixed> $settings Current settings.
	 */
	private static function step_zusammenfassung( array $settings ): void {
		echo '<h2>' . esc_html__( 'Schritt 5 · Zusammenfassung', 'saldofest' ) . '</h2>';
		echo '<table class="widefat sf-paar sf-paar-breit" style="max-width:640px"><tbody>';
		self::summary_row( __( 'Beraternummer', 'saldofest' ), null === $settings['consultant_number'] ? __( 'Platzhalter 99999', 'saldofest' ) : (string) $settings['consultant_number'] );
		self::summary_row( __( 'Mandantennummer', 'saldofest' ), null === $settings['client_number'] ? __( 'Platzhalter 1', 'saldofest' ) : (string) $settings['client_number'] );
		self::summary_row( __( 'Sachkontenlänge', 'saldofest' ), (string) $settings['account_length'] );
		self::summary_row( __( 'Kontenrahmen', 'saldofest' ), 'skr04' === $settings['skr'] ? 'SKR04' : 'SKR03' );
		self::summary_row( __( 'Wirtschaftsjahr', 'saldofest' ), __( 'Kalenderjahr (01.01.)', 'saldofest' ) );
		foreach ( (array) $settings['revenue_accounts'] as $row ) {
			self::summary_row(
				sprintf( /* translators: %s: tax rate */ __( 'Erlöskonto %s %%', 'saldofest' ), CompanionSheet::format_rate( (float) $row['rate'] ) ),
				(string) ( $row['account'] ?? '—' )
			);
			// Paket 3 (LGP-5158-002, [829]): ein eingetragenes Erlösschmälerungskonto steht darunter; ohne eines bleibt es
			// bei der Zeile darüber.
			if ( null !== ( $row['refund_account'] ?? null ) ) {
				self::summary_row(
					sprintf( /* translators: %s: tax rate */ __( 'Erlösschmälerungskonto %s %% (Erstattungen)', 'saldofest' ), CompanionSheet::format_rate( (float) $row['rate'] ) ),
					(string) $row['refund_account']
				);
			}
		}
		// Befund B-06 (Gang 5): Hier stand „Konto igL (0 %, EU B2B)" - die
		// Abkuerzung stand in den 741 Zeichenketten genau einmal, und
		// ausgerechnet auf dem Bildschirm, auf dem der Haendler seine eigenen
		// Eingaben vor dem Abschluss gegenliest. Auf der Seite, wo er den
		// Wert eingetragen hat, hat er sie nie gesehen.
		self::summary_row( __( 'Konto innergemeinschaftliche Lieferung (0 %, EU)', 'saldofest' ), (string) ( $settings['zero_rate_eu_b2b_account'] ?? '—' ) );
		// LGP-0416-002: Schritt 3 fragt diese Konten ab, die Zusammenfassung
		// verschwieg sie - auch die leeren. „—“ heißt: nicht eingetragen.
		foreach (
			array(
				'zero_rate_domestic_account'              => __( 'Konto 0 % Inland', 'saldofest' ),
				'zero_rate_export_account'                => __( 'Konto Ausfuhr Drittland (0 %)', 'saldofest' ),
				'oss_revenue_account'                     => __( 'OSS-Erlöskonto', 'saldofest' ),
				'zero_rate_eu_service_account'            => __( 'Konto sonstige Leistung an EU-Unternehmen', 'saldofest' ),
				'zero_rate_third_country_service_account' => __( 'Konto sonstige Leistung ins Drittland', 'saldofest' ),
				'oss_service_account'                     => __( 'OSS-Konto elektronische Dienstleistungen', 'saldofest' ),
				'voucher_account'                         => __( 'Konto für ausgegebene Mehrzweck-Gutscheine', 'saldofest' ),
			) as $feld => $beschriftung
		) {
			$wert = $settings[ $feld ] ?? null;
			self::summary_row( $beschriftung, null === $wert ? '—' : (string) $wert );
		}
		foreach ( (array) $settings['payment_accounts'] as $row ) {
			$gateway_id = (string) $row['gateway_id'];
			// Befund 6-12: this said "Zahlart bacs", because the title was
			// dropped when the row was saved.
			$title = trim( (string) ( $row['title'] ?? '' ) );
			self::summary_row(
				'' === trim( $gateway_id )
					? __( 'Bestellungen ohne Zahlart', 'saldofest' )
					: sprintf( /* translators: %s: payment method name */ __( 'Zahlart %s', 'saldofest' ), '' !== $title ? $title : $gateway_id ),
				(string) ( $row['account'] ?? '—' )
			);
		}
		self::summary_row( __( 'Geldtransitkonto', 'saldofest' ), (string) ( $settings['transit_account'] ?? '—' ) );
		self::summary_row( __( 'Gebührenkonto', 'saldofest' ), (string) ( $settings['fee_account'] ?? '—' ) );
		// LGP-0416-002: Jeder Stapel trägt die Festschreibung im Kopf, und DATEV
		// schreibt die Buchungen beim Import fest - der Assistent sagte es nirgends.
		// Unter 80 Zeichen: Ein Satz in der Wertspalte neben den langen Kontennamen
		// stand am Telefon in einer 287-px-Spalte (Plugin-Reise, `schmaleTextspalten`).
		self::summary_row(
			__( 'Festschreibung', 'saldofest' ),
			1 === (int) $settings['lock_flag']
				? __( 'Ja — in DATEV danach nur per Gegenbuchung änderbar (Einstellungen · Export)', 'saldofest' )
				: __( 'Nein', 'saldofest' )
		);
		echo '</tbody></table>';
		// Paket 3 (LGP-0228-018): Hier stand „Senden Sie den ersten Buchungsstapel zur Kontrolle an Ihre Kanzlei, bevor Sie
		// ihn produktiv verwenden“ - die Kanzlei pruefte die Zuordnung an einem Stapel, der beim Import festgeschrieben wird,
		// und eine Korrektur kostete einen Wiederholungslauf. Jetzt bekommt sie die Zuordnung vorher, als Blatt.
		echo '<div class="notice notice-info inline" style="margin-top:16px"><p>';
		echo esc_html__( 'Empfehlung: Geben Sie Ihrer Kanzlei diese Zuordnung als Blatt, bevor Sie den ersten Buchungsstapel erstellen. Was sie ändern möchte, tragen Sie danach unter Einstellungen ein – eine Korrektur kostet dann keinen Wiederholungslauf.', 'saldofest' );
		echo '</p>';
		Zuordnungsblatt::knopf();
		echo '</div>';
	}

	/**
	 * One summary table row.
	 *
	 * @param string $label Row label.
	 * @param string $value Row value.
	 */
	private static function summary_row( string $label, string $value ): void {
		echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( $value ) . '</td></tr>';
	}
}
