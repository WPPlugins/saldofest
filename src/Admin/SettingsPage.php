<?php
/**
 * Tab "Einstellungen" (Blaupause 3.7).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Checks\Checklist;
use Saldofest\Export\CompanionSheet;
use Saldofest\Money;
use Saldofest\Observed;
use Saldofest\Plugin;
use Saldofest\Prefill;
use Saldofest\Settings;
use Saldofest\Sync\Connection;
use Saldofest\Sync\SettingsPush;

defined( 'ABSPATH' ) || exit;

/**
 * The wizard contents as a settings form plus the export options.
 *
 * Befund I-1: a rejected save comes back with the submitted values and one
 * message per field. Nothing is stored while a finding stands - a settings
 * form that saves eighteen of twenty fields is worse than one that saves none.
 */
final class SettingsPage {

	/**
	 * Render the settings tab (wizard fields as a single form).
	 */
	public static function render(): void {
		$settings = Settings::all();
		$saved    = isset( $_GET['sf_saved'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		$invalid  = isset( $_GET['sf_invalid'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.

		if ( ! Settings::wizard_done() ) {
			echo '<div style="margin-top:24px;padding:24px;background:#fff;border:1px solid #dcdcde;max-width:640px">';
			echo '<p><strong>' . esc_html(
				sprintf(
					/* translators: %d: step number */
					__( 'Einrichtung fortsetzen (Schritt %d von 5)', 'saldofest' ),
					min( Settings::wizard_step() + 1, 5 )
				)
			) . '</strong></p>';
			echo '<p>' . esc_html__( 'Die Einstellungen stehen zur Verfügung, sobald die Einrichtung abgeschlossen ist.', 'saldofest' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( AdminPage::url( 'export' ) ) . '">' . esc_html__( 'Einrichtung fortsetzen', 'saldofest' ) . '</a></p>';
			echo '</div>';
			return;
		}

		// Paket 3 (LGP-0228-001): ein Entwurf nur, solange er zum Stand der Konten gehoert - und zu dem der Werte:
		// Hat ein anderer Verwalter inzwischen gespeichert, kommt der Entwurf nicht zurueck, und die
		// Seite sagt, warum, statt seine Werte ueber die neueren zu legen.
		$draft = $invalid ? FormState::draft( 'settings', WizardActions::stand_des_entwurfs( $settings ) ) : array(
			'values'      => array(),
			'errors'      => array(),
			'restored'    => false,
			'veraltet'    => false,
			'alter_stand' => '',
		);
		if ( $draft['veraltet'] ) {
			$draft['errors']   = array( WizardActions::FORM_ERROR => WizardActions::ueberholt_satz( $settings, $draft['alter_stand'] ) );
			$draft['restored'] = true;
		}
		$values = $draft['values'];
		$errors = $draft['errors'];
		// Befund I-2: the proposals follow the CONFIGURED length, and a
		// rejected submission keeps the length the merchant just picked.
		$length = (int) FormRender::value( $values, 'account_length', (string) $settings['account_length'] );

		/*
		 * Paket 3 (LGP-0222-021): Wer aus der Prüfliste eines Monats über
		 * „Beheben“ kommt, bringt den Monat mit (`sf_zurueck`). Bis dahin stand
		 * nach dem Speichern nur „Gespeichert“ - der Monat war vergessen, und
		 * der Reiter Export öffnete wieder den jüngsten. Und die Durchsicht der
		 * Bestellungen wird dann frisch gelesen (LGP-0228-023): Die Prüfliste
		 * kann eine Zahlart verlangen, die erst seit Minuten in einer
		 * Bestellung steht.
		 */
		$zurueck = self::zurueck_monat( isset( $_GET['sf_zurueck'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_zurueck'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only, validated as YYYY-MM.
		if ( '' !== $zurueck && ! $saved && ! $invalid ) {
			Observed::flush();
		}

		echo '<div style="margin-top:16px;max-width:860px">';
		if ( $saved ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html( self::gespeichert_satz( sanitize_key( wp_unslash( (string) $_GET['sf_saved'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag, mapped to a fixed sentence.
			if ( '' !== $zurueck ) {
				echo ' <a href="' . esc_url( AdminPage::url( 'export', array( 'sf_period' => $zurueck ) ) ) . '">' . esc_html(
					sprintf(
						/* translators: %s: month label like "März 2026" */
						__( 'Zurück zur Prüfliste für %s', 'saldofest' ),
						\Saldofest\Format::month_label( $zurueck )
					)
				) . '</a>';
			}
			echo '</p></div>';
		}
		// Befund 6-4: the receipt used to hang next to the images switch
		// alone, although the accounts, the chart and the export options
		// travel in the very same payload (Route 28). The save message says
		// "Gespeichert", which is true of this shop and says nothing about
		// the app; this says the rest.
		echo '<p class="description">' . esc_html__( 'Übertragung an die Saldofest-App:', 'saldofest' ) . ' ' . esc_html( self::settings_delivery_line() ) . '</p>';
		FormRender::summary( $errors, $draft['restored'], $invalid );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_settings_save' );
		echo '<input type="hidden" name="action" value="saldofest_settings_save" />';
		// Paket 3 (LGP-0228-029): Wird diese Seite ein zweites Mal abgeschickt,
		// nachdem ein Wechsel von Kontenrahmen oder Sachkontenlaenge die Konten
		// umgestellt hat, erkennt der Server ihre alten Konten daran.
		WizardActions::stand_feld( $settings );
		// Paket 3 (LGP-0421-015): und der Stand der Werte, die diese Seite zeigt.
		echo '<input type="hidden" name="sf_wertestand" value="' . esc_attr( WizardActions::stand_der_werte( $settings ) ) . '" />';
		if ( '' !== $zurueck ) {
			echo '<input type="hidden" name="sf_zurueck" value="' . esc_attr( $zurueck ) . '" />';
		}

		echo '<h2>' . esc_html__( 'Kanzleidaten', 'saldofest' ) . '</h2>';
		// Paket 3 (LGP-0411-005): Die Angaben zur Kanzlei lagen auf zwei Flächen
		// ohne Verweis aufeinander - Berater- und Mandantennummer hier, die
		// E-Mail-Adresse der Kanzlei nur in der Saldofest-App. Wer hier
		// „Kanzlei“ sucht, erfährt jetzt, wo die Adresse hingehört.
		echo '<p class="description">' . wp_kses_post(
			sprintf(
				/* translators: %s: link to the Saldofest app */
				__( 'Die E-Mail-Adresse Ihrer Kanzlei, an die der Monat zugestellt wird, hinterlegen Sie in der %s unter Einstellungen · Automatik.', 'saldofest' ),
				'<a href="' . esc_url( AppAdresse::url() . '/einstellungen' ) . '">' . esc_html__( 'Saldofest-App', 'saldofest' ) . '</a>'
			)
		) . '</p>';
		// Paket 3 (LGP-0228-018): die Zuordnung als Blatt fuer die Kanzlei - nicht erst mit dem ersten Stapel.
		Zuordnungsblatt::knopf();
		echo '<p class="description">' . esc_html__( 'Das Blatt zeigt die gespeicherte Zuordnung mit Kontenrahmen, Sachkontenlänge und Festschreibung – dieselben Zeilen wie das Begleitblatt. Was Sie auf dieser Seite noch nicht gespeichert haben, steht nicht darin.', 'saldofest' ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="sf-s-consultant">' . esc_html__( 'Beraternummer', 'saldofest' ) . '</label></th><td>';
		echo '<input type="text" id="sf-s-consultant" name="consultant_number" inputmode="numeric" class="regular-text" placeholder="z. B. 12345" value="' . esc_attr( FormRender::value( $values, 'consultant_number', null === $settings['consultant_number'] ? '' : (string) $settings['consultant_number'] ) ) . '"';
		FormRender::attrs_drucken( $errors, 'consultant_number', 'sf-s-consultant', 'sf-s-consultant-hint' );
		echo ' />';
		FormRender::message( $errors, 'consultant_number', 'sf-s-consultant' );
		// An example in the field, the placeholder value in the sentence below: a placeholder in the field looked
		// like an entered number.
		echo '<p class="description" id="sf-s-consultant-hint">' . esc_html__( 'Optional, 4 bis 7 Ziffern (1001 bis 9999999). Lassen Sie das Feld leer, trägt der Buchungsstapel den Platzhalter 99999 — tragen Sie die echte Nummer ein, bevor Ihre Kanzlei importiert; sie nennt sie Ihnen.', 'saldofest' ) . '</p>';
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="sf-s-client">' . esc_html__( 'Mandantennummer', 'saldofest' ) . '</label></th><td>';
		echo '<input type="text" id="sf-s-client" name="client_number" inputmode="numeric" class="regular-text" placeholder="z. B. 10001" value="' . esc_attr( FormRender::value( $values, 'client_number', null === $settings['client_number'] ? '' : (string) $settings['client_number'] ) ) . '"';
		FormRender::attrs_drucken( $errors, 'client_number', 'sf-s-client', 'sf-s-client-hint' );
		echo ' />';
		FormRender::message( $errors, 'client_number', 'sf-s-client' );
		echo '<p class="description" id="sf-s-client-hint">' . esc_html__( 'Optional, 1 bis 5 Ziffern (1 bis 99999). Lassen Sie das Feld leer, trägt der Buchungsstapel den Platzhalter 1.', 'saldofest' ) . '</p>';
		// Paket 3 (LGP-0421-011, [829]): Neue Nummern haben kein „ab Monat“; was ein neuer Lauf eines alten Monats traegt, sagt dies.
		echo '<p class="description">' . esc_html__( 'Neue Nummern gelten für jeden Monat ohne Lauf. Ein neuer Lauf eines Monats, der schon einen hat, trägt dessen Nummern, damit die Berichtigung beim selben Mandanten ankommt; beim Export können Sie stattdessen die von heute wählen.', 'saldofest' ) . '</p>';
		echo '</td></tr>';
		WizardPage::account_length_row( 'sf-s-length', $length, (int) $settings['account_length'], $errors, $settings, false );
		echo '<tr><th scope="row" id="sf-s-skr-kopf">' . esc_html__( 'Kontenrahmen', 'saldofest' ) . '</th><td>';
		$chosen_skr = FormRender::value( $values, 'skr', (string) $settings['skr'] );
		// The two radios are one group with a name; a finding on it is tied to both radios.
		echo '<fieldset id="sf-s-skr"><legend class="screen-reader-text">' . esc_html__( 'Kontenrahmen', 'saldofest' ) . '</legend>';
		echo '<label style="margin-right:16px"><input type="radio" name="skr" value="skr03" class="sf-skr"' . checked( $chosen_skr, 'skr03', false );
		FormRender::attrs_drucken( $errors, 'skr', 'sf-s-skr', 'sf-s-skr-hint' );
		echo ' /> SKR03</label>';
		echo '<label><input type="radio" name="skr" value="skr04" class="sf-skr"' . checked( $chosen_skr, 'skr04', false );
		FormRender::attrs_drucken( $errors, 'skr', 'sf-s-skr', 'sf-s-skr-hint' );
		echo ' /> SKR04</label>';
		echo '</fieldset>';
		FormRender::message( $errors, 'skr', 'sf-s-skr' );
		echo '<p class="description" id="sf-s-skr-hint">' . esc_html__( 'Wirkt auf künftige Exporte. Bereits erstellte Exporte bleiben unverändert.', 'saldofest' ) . ' ' . esc_html( WizardPage::andere_rahmen_satz() ) . '</p>';
		// Befund A-5: a switch without carrying the accounts along used to
		// change only the header line while every booking kept the old
		// accounts. One box for both screens - the wizard's step 2 could
		// switch the chart with no warning at all (Befund 6-2).
		WizardPage::skr_confirm_box( $settings );
		echo '</td></tr>';
		echo '</table>';

		echo '<h2>' . esc_html__( 'Erlöskonten', 'saldofest' ) . '</h2>';
		// Paket 3 (LGP-0416-017): derselbe Satz wie in Schritt 3 des Assistenten.
		echo '<p class="description">' . esc_html( WizardPage::automatik_satz() ) . '</p>';
		echo '<table class="widefat striped sf-stapel" style="max-width:640px"><thead><tr><th scope="col">' . esc_html__( 'Steuersatz', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Erlöskonto', 'saldofest' ) . '</th></tr></thead><tbody>';
		// Befund K-3: this used to be a snapshot - the stored rows, and the
		// WooCommerce prefill ONLY while nothing was stored yet, which after
		// the wizard is never again. A rate added later had no row, and the
		// checklist blocked the export demanding an account for it with a
		// "Beheben" link to this very page. The union closes that.
		$observed_rates = Observed::tax_rates();
		$rows           = SettingsRows::revenue_rows(
			(array) $settings['revenue_accounts'],
			$observed_rates['configured'],
			$observed_rates['observed'],
			(string) $settings['skr'],
			$length
		);
		$draft_rates    = FormRender::list_value( $values, 'revenue_rate', array() );
		if ( array() !== $draft_rates ) {
			// Befund G3-11, zweite Haelfte: Der Entwurf muss die Pflicht der
			// Zeile MITNEHMEN. Ohne das machte eine abgelehnte Eingabe jede
			// optionale Zeile auf genau dem Bildschirm wieder zur Pflicht,
			// der gerade erklaert, dass sie keine ist — derselbe Griff wie im
			// Assistenten, seit Paket 3 an einer Stelle.
			$rows = SettingsRows::aus_entwurf(
				$rows,
				$draft_rates,
				FormRender::list_value( $values, 'revenue_account', array() ),
				// Paket 3 (LGP-5158-002, [829]): und die eingetippten Erlösschmälerungskonten.
				array_key_exists( 'revenue_refund_account', $values ) ? FormRender::list_value( $values, 'revenue_refund_account', array() ) : null
			);
		}
		foreach ( $rows as $i => $row ) {
			$id = 'sf-s-rev-' . (string) $i;
			// LGP-6011-009: die Zeile traegt die Kennung, auf die „Beheben“ eines fehlenden Satzes zeigt.
			echo '<tr id="' . esc_attr( \Saldofest\Checks\FixTargets::zeile_satz( (float) $row['rate'] ) ) . '"><td><label for="' . esc_attr( $id ) . '">' . esc_html( CompanionSheet::format_rate( (float) $row['rate'] ) . ' %' ) . '</label>';

			/*
			 * K-3: a row the merchant never entered must say where it came
			 * from. An empty required field that appears out of nowhere is
			 * only marginally better than the missing field it replaces.
			 *
			 * BEFUND G3-11: HIER STAND EIN EIGENER, UNBEDINGTER SATZ.
			 *
			 * Er nannte jede leere Zeile eine Pflicht — auch die, die es
			 * nicht ist. Seit Befund 6-13 traegt jede Zeile ihr `required`,
			 * und Pflicht ist ein Steuersatz erst, wenn eine Bestellung ihn
			 * wirklich bucht: Ein Shop, der den 16 % von 2020 oder eine
			 * ungenutzte 5-%-Klasse in seiner WooCommerce-Steuertabelle
			 * stehen hat, las hier „braucht ein Erloeskonto" und im
			 * Assistenten daneben „Optional". Zwei Bildschirme, eine Zeile,
			 * zwei Antworten — und die Kanzlei bekam einen Anruf wegen eines
			 * Kontos, das kein Export je braucht.
			 *
			 * Die beiden richtigen Saetze gab es die ganze Zeit, eine Datei
			 * weiter: `SettingsRows::no_standard_account_hint()`. Sie hatte
			 * genau einen Aufrufer — den Assistenten. Jetzt zwei, und damit
			 * kann die Antwort nicht mehr davon abhaengen, auf welchem
			 * Bildschirm sie gelesen wird.
			 *
			 * Die Bedingung ist dieselbe wie im Assistenten: gefragt wird
			 * nach dem leeren FELD, nicht nach der Herkunft der Zeile. Eine
			 * gespeicherte Zeile ohne Nummer ist genauso erklaerungsbeduerftig
			 * wie eine neu dazugekommene.
			 */
			if ( '' === (string) ( $row['account'] ?? '' ) ) {
				echo '<p class="description">' . esc_html(
					SettingsRows::no_standard_account_hint( true === ( $row['required'] ?? true ), (string) ( $row['source'] ?? 'shop' ) )
				) . '</p>';
			}
			// Befund A22b-03: `(string) (float)` folgt der ini-Direktive
			// `precision` des Wirts - unter `precision=6` wird aus 19.0 die
			// Zeichenkette "19" und aus einem krummen Satz eine
			// Exponentialschreibweise, die `floatval` beim Zurueckschicken
			// nicht mehr trifft. Der Satz hat vier Nachkommastellen
			// (`numeric(7,4)`), und die stehen jetzt da.
			echo '<input type="hidden" name="revenue_rate[]" value="' . esc_attr( CompanionSheet::rate_value( (float) $row['rate'] ) ) . '" /></td>';
			echo '<td><input type="text" inputmode="numeric" id="' . esc_attr( $id ) . '" name="revenue_account[]" value="' . esc_attr( (string) ( $row['account'] ?? '' ) ) . '"';
			FormRender::attrs_drucken( $errors, 'revenue_account.' . $i, $id );
			echo ' />';
			FormRender::message( $errors, 'revenue_account.' . $i, $id );
			echo '</td></tr>';
		}
		// Befund K-3: rendered from ONE list, so what the form offers and
		// what a "Beheben" link may point at cannot drift apart. FixTargets
		// names the same ids, and a test holds the two against each other.
		$labels = self::named_account_labels();
		// LGP-5156-011: der Vorschlag für einen Kleinunternehmer, wie im Assistenten.
		$ku = Prefill::kleinunternehmer_konto( (string) ( $settings['accounts_skr'] ?? $settings['skr'] ), $length );
		foreach ( self::named_account_rows() as $row ) {
			$hint      = $labels[ $row['name'] ]['hint'];
			$vorschlag = '';
			if ( isset( Prefill::SUGGESTED_ACCOUNT_FIELDS[ $row['name'] ] ) ) {
				$hint = trim( $hint . ' ' . self::service_hint( $row['name'], (string) ( $settings['accounts_skr'] ?? $settings['skr'] ), $length ) );
			}
			if ( 'zero_rate_domestic_account' === $row['name'] ) {
				$hint      = WizardPage::inland_null_hinweis( $ku );
				$vorschlag = null === $ku ? '' : (string) $ku;
			}
			$gespeichert = $settings[ $row['name'] ] ?? null;
			self::account_row(
				$row['id'],
				$row['name'],
				$labels[ $row['name'] ]['label'],
				$hint,
				FormRender::value( $values, $row['name'], null === $gespeichert ? $vorschlag : (string) $gespeichert ),
				$errors
			);
		}
		echo '</tbody></table>';
		// Paket 3 (LGP-5158-002, [829]): die wahlweisen Erlösschmälerungskonten, wie in Schritt 3 des Assistenten.
		WizardPage::erstattung_tabelle( $rows, (string) ( $settings['accounts_skr'] ?? $settings['skr'] ), $length, $errors, 'sf-s' );

		echo '<h2>' . esc_html__( 'Zahlarten', 'saldofest' ) . '</h2>';
		echo '<table class="widefat striped sf-stapel" style="max-width:640px"><thead><tr><th scope="col">' . esc_html__( 'Zahlart', 'saldofest' ) . '</th><th scope="col">' . esc_html__( 'Konto', 'saldofest' ) . '</th></tr></thead><tbody>';
		// Befund K-3, second half: the prefill read
		// get_available_payment_gateways(), which answers for the CURRENT
		// cart and only for installed plugins - so Nachnahme was missing
		// (empty cart) and two Klarna ids were missing (plugin uninstalled,
		// orders still there), while the checklist demanded an account for
		// all three.
		$observed_gateways = Observed::gateways();
		$pay_rows          = SettingsRows::payment_rows(
			(array) $settings['payment_accounts'],
			$observed_gateways['registered'],
			$observed_gateways['observed'],
			(string) $settings['skr'],
			$length,
			// LGP-2367-001: vorgeschlagen wird das Geldtransitkonto, das hier steht.
			null === $settings['transit_account'] ? null : (int) $settings['transit_account']
		);
		$draft_gateways = FormRender::list_value( $values, 'payment_gateway', array() );
		$draft_titles   = FormRender::list_value( $values, 'payment_title', array() );
		$draft_payments = FormRender::list_value( $values, 'payment_account', array() );
		if ( array() !== $draft_gateways ) {
			$pay_rows = array();
			foreach ( $draft_gateways as $index => $gateway_id ) {
				$pay_rows[] = array(
					'gateway_id' => (string) $gateway_id,
					'title'      => (string) ( $draft_titles[ $index ] ?? $gateway_id ),
					'account'    => (string) ( $draft_payments[ $index ] ?? '' ),
				);
			}
		}
		foreach ( $pay_rows as $i => $row ) {
			$gateway_id = (string) $row['gateway_id'];
			$title      = FormRender::gateway_label( $gateway_id, (string) ( $row['title'] ?? '' ) );
			$hint       = FormRender::gateway_hint( $gateway_id );
			$id         = 'sf-s-pay-' . (string) $i;
			// Befund P-3-005: Der technische Bezeichner steht in einem
			// grauen Kasten - und die Zeile „Ohne Zahlart" hat keinen.
			// Bis zum 21.09.2026 stand dort ein LEERER Kasten von 10 x 20
			// Pixeln, der sich wie ein Darstellungsfehler liest. Was es
			// nicht gibt, bekommt keine Schachtel.
			// LGP-6011-009, LGP-0411-006: die Zeile traegt die Kennung, auf die „Beheben“ von R2 und R10 zeigt.
			echo '<tr id="' . esc_attr( \Saldofest\Checks\FixTargets::zeile_zahlart( $gateway_id ) ) . '"><td><label for="' . esc_attr( $id ) . '">' . esc_html( $title ) . '</label>';
			if ( '' !== trim( $gateway_id ) ) {
				echo ' <code>' . esc_html( $gateway_id ) . '</code>';
			}
			if ( '' !== $hint ) {
				echo '<p class="description">' . esc_html( $hint ) . '</p>';
			}
			// K-3: a gateway that turns up from the orders - typically one
			// whose plugin is long gone - is worth a sentence, or it looks
			// like a mistake.
			if ( '' !== $gateway_id && 'orders' === ( $row['source'] ?? '' ) ) {
				echo '<p class="description">' . esc_html__( 'Diese Zahlart kommt in Ihren Bestellungen vor, ist im Shop aber nicht mehr installiert. Ihre Buchungen brauchen trotzdem ein Konto dafür.', 'saldofest' ) . '</p>';
			}
			// LGP-0220-019: eine abgeschaltete Zahlart bucht nichts - ihr Konto
			// steht bereit, falls sie eingeschaltet wird.
			if ( true === ( $row['abgeschaltet'] ?? false ) ) {
				echo '<p class="description">' . esc_html__( 'In WooCommerce abgeschaltet. Das Konto gilt, sobald Sie die Zahlart einschalten.', 'saldofest' ) . '</p>';
			}
			echo '<input type="hidden" name="payment_gateway[]" value="' . esc_attr( (string) $row['gateway_id'] ) . '" />';
			echo '<input type="hidden" name="payment_title[]" value="' . esc_attr( $title ) . '" /></td>';
			echo '<td><input type="text" inputmode="numeric" id="' . esc_attr( $id ) . '" name="payment_account[]" value="' . esc_attr( (string) ( $row['account'] ?? '' ) ) . '"';
			FormRender::attrs_drucken( $errors, 'payment_account.' . $i, $id );
			echo ' />';
			FormRender::message( $errors, 'payment_account.' . $i, $id );
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		// Befund I-2: these two never existed on this page, while R4 and R10
		// can block every export on exactly them - and their "Beheben" link
		// pointed here.
		$defaults = Prefill::defaults_for_skr( (string) $settings['skr'], $length );
		WizardPage::role_account_fields(
			array(
				'transit_account' => FormRender::value( $values, 'transit_account', (string) ( $settings['transit_account'] ?? $defaults['transit'] ) ),
				'fee_account'     => FormRender::value( $values, 'fee_account', (string) ( $settings['fee_account'] ?? $defaults['fee_account'] ) ),
			),
			$errors,
			'sf-s'
		);

		echo '<h2>' . esc_html__( 'Export', 'saldofest' ) . '</h2>';
		echo '<table class="form-table" role="presentation">';
		// The booking texts come from the patterns the export uses (DATEV field 14, "Buchungstext").
		echo '<tr><th scope="row">' . esc_html__( 'Buchungstext', 'saldofest' ) . '</th><td><ul style="margin:0">';
		foreach ( \Saldofest\Extf\BookingText::muster_anzeige() as $muster ) {
			echo '<li><code>' . esc_html( $muster ) . '</code></li>';
		}
		echo '</ul>';
		echo '<p class="description">' . esc_html__( 'Fest vorgegeben: DATEV kürzt den Buchungstext auf 60 Zeichen und nimmt nur einen eingeschränkten Zeichensatz an. Ein frei geschriebener Text würde im Import abgeschnitten oder abgewiesen — deshalb setzt Saldofest ihn selbst zusammen.', 'saldofest' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="sf-s-lock">' . esc_html__( 'Festschreibungs-Kennzeichen', 'saldofest' ) . '</label></th><td>';
		$lock = (int) FormRender::value( $values, 'lock_flag', (string) $settings['lock_flag'] );
		// Paket 3 ([797] 8, LGP-0228-019): Festschreibung und Löschschalter
		// binden das Unternehmen - nur ein Administrator ändert sie.
		$gebunden = ! current_user_can( Plugin::CAPABILITY_ACCOUNT );
		echo '<select id="sf-s-lock" name="lock_flag"';
		FormRender::gesperrt_drucken( $gebunden );
		echo '>';
		echo '<option value="1"' . selected( $lock, 1, false ) . '>1 — ' . esc_html__( 'Festschreibung (Standard)', 'saldofest' ) . '</option>';
		echo '<option value="0"' . selected( $lock, 0, false ) . '>0 — ' . esc_html__( 'keine Festschreibung', 'saldofest' ) . '</option>';
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'Festgeschrieben heißt: Nach dem Import lassen sich die Buchungen in DATEV nicht mehr ändern, sondern nur noch durch eine Gegenbuchung berichtigen. Das ist der Normalfall. Stimmen Sie die Wahl mit Ihrer Kanzlei ab.', 'saldofest' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Beim Entfernen des Plugins', 'saldofest' ) . '</th><td>';
		$remove = (bool) FormRender::value( $values, 'remove_data_on_uninstall', $settings['remove_data_on_uninstall'] ? '1' : '' );
		echo '<label><input type="checkbox" name="sf_remove_data_on_uninstall" value="1"' . checked( $remove, true, false );
		FormRender::gesperrt_drucken( $gebunden );
		echo ' /> ';
		echo esc_html__( 'Einstellungen und Ereignisprotokoll mit entfernen.', 'saldofest' ) . '</label>';
		echo '<p class="description">' . esc_html__( 'Standard: aus. Ohne diesen Haken bleibt Ihre Kontenzuordnung erhalten, wenn Sie Saldofest entfernen und später erneut installieren. Das Entfernen trennt in jedem Fall die Verbindung zur Saldofest-App; nach einer Neuinstallation verbinden Sie den Shop im Bereich „Abgleich“ neu. Ausgestellte Rechnungen und erzeugte Buchungsstapel bleiben in jedem Fall erhalten — auch mit Haken: Rechnungen sind Belege, Buchungsstapel Aufzeichnungen im Sinne des § 147 AO, und ihre Löschung wäre für Sie ein Buchführungsmangel.', 'saldofest' ) . '</p>';
		if ( $gebunden ) {
			echo '<p class="description">' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann die Festschreibung und diesen Schalter ändern — beide binden das Unternehmen.', 'saldofest' ) . '</p>';
		}
		echo '</td></tr>';
		echo '</table>';

		// Paket 3 ([821], LGP-5150-002): mit den Feldbefunden - der Satz zum fehlenden Haekchen erreichte bis dahin niemanden.
		self::images_upload_section( $settings, $values, $errors );

		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Einstellungen speichern', 'saldofest' ) . '</button></p>';
		// Paket 3 (LGP-0228-029): Assistent und „Zugangsschlüssel erneuern“
		// hatten eine Doppelklick-Sperre, das Formular, das Kontenrahmen und
		// alle Konten traegt, keine.
		FormRender::submit_guard( __( 'Wird gespeichert …', 'saldofest' ) );
		echo '</form>';

		self::connection_section();
		echo '</div>';
	}

	/**
	 * Der Satz nach dem Speichern (Paket 3, [821]; LGP-5150-010) - je Schalter mit Wirkung nach aussen ein eigener.
	 *
	 * @param string $art `WizardActions::gespeichert_als()`.
	 */
	public static function gespeichert_satz( string $art ): string {
		if ( 'bilder_an' === $art ) {
			return __( 'Gespeichert. Die Freigabe der Rechnungsbilder gilt: Saldofest überträgt die Rechnungsbilder des laufenden Monats und der drei Monate davor und jede neue Rechnung an die Saldofest-App. Wie weit die Übertragung ist, steht im Bereich „Abgleich“.', 'saldofest' );
		}
		if ( 'bilder_aus' === $art ) {
			return __( 'Gespeichert. Die Freigabe der Rechnungsbilder ist widerrufen: Saldofest überträgt keine Rechnung mehr. Die bereits übertragenen Bilder löscht die Saldofest-App binnen 24 Stunden, nachdem sie den Widerruf bestätigt hat – die Zeile „Übertragung an die Saldofest-App“ oben zeigt, ob das geschehen ist.', 'saldofest' );
		}
		if ( 'entfernen_an' === $art ) {
			return __( 'Gespeichert. Beim Entfernen des Plugins gehen jetzt auch Einstellungen und Ereignisprotokoll; Rechnungen und Buchungsstapel bleiben in jedem Fall erhalten.', 'saldofest' );
		}
		return __( 'Gespeichert. Wirkt auf künftige Exporte. Bereits erstellte Exporte bleiben unverändert.', 'saldofest' );
	}

	/**
	 * The month whose checklist the merchant came from (`sf_zurueck`), or empty. Only `YYYY-MM` - anything else is no
	 * month and no way back.
	 *
	 * @param mixed $wert The value of `sf_zurueck` as the caller read it from the address or the form, sanitised.
	 */
	public static function zurueck_monat( $wert ): string {
		$wert = is_scalar( $wert ) ? trim( (string) $wert ) : '';
		return 1 === preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $wert ) ? $wert : '';
	}

	/**
	 * The named revenue accounts this form offers, as data.
	 *
	 * Befund K-3: four blocking rules pointed at fields that were not on the
	 * page (and one at a field that existed nowhere at all). Keeping the list
	 * as data - rendered from here, asserted against Checks\FixTargets in the
	 * test suite - is what makes "every finding reaches its field" a property
	 * the build checks rather than a claim in a comment.
	 *
	 * @return array<int, array{id: string, name: string}>
	 */
	public static function named_account_rows(): array {
		// Ids and field names only - no translation call, so the test suite
		// can read this list without a WordPress runtime. The German labels
		// live in named_account_labels() and are used only for rendering.
		return array(
			array(
				'id'   => 'sf-s-igl',
				'name' => 'zero_rate_eu_b2b_account',
			),
			array(
				'id'   => 'sf-s-export0',
				'name' => 'zero_rate_export_account',
			),
			array(
				'id'   => 'sf-s-zero-domestic',
				'name' => 'zero_rate_domestic_account',
			),
			array(
				'id'   => 'sf-s-oss',
				'name' => 'oss_revenue_account',
			),
			// LGP-0295-001: die drei Konten der sonstigen Leistungen.
			array(
				'id'   => 'sf-s-eu-service',
				'name' => 'zero_rate_eu_service_account',
			),
			array(
				'id'   => 'sf-s-third-service',
				'name' => 'zero_rate_third_country_service_account',
			),
			array(
				'id'   => 'sf-s-oss-service',
				'name' => 'oss_service_account',
			),
			// Paket 3 ([801]): das Konto fuer ausgegebene Mehrzweck-Gutscheine.
			array(
				'id'   => 'sf-s-voucher',
				'name' => 'voucher_account',
			),
			// Paket 3 ([805], LGP-0301-002): auslaendische Umsatzsteuer bei Lieferungen ins Drittland.
			array(
				'id'   => 'sf-s-foreign-tax',
				'name' => 'foreign_tax_account',
			),
		);
	}

	/**
	 * Label and hint for each named account row - the one source for the settings form and the wizard, so the
	 * same account is called the same and explained the same on both screens.
	 *
	 * @return array<string, array{label: string, hint: string}>
	 */
	public static function named_account_labels(): array {
		return array(
			// Befund B-07 (Gang 5): „B2B" war das einzige englische Kuerzel
			// auf den Bildschirmen - und die Fehlermeldung zu genau diesem
			// Feld sagt seit jeher „EU-Geschäftskunden"
			// (`PipelineMessages`), ebenso die Ueberschrift im
			// E-Rechnungs-Abschnitt. Das Plugin hatte das bessere Wort
			// bereits und benutzte es ueberall ausser an der Eingabestelle.
			'zero_rate_eu_b2b_account'                => array(
				'label' => __( '0 % — innergemeinschaftliche Lieferung (EU-Geschäftskunden)', 'saldofest' ),
				'hint'  => '',
			),
			'zero_rate_export_account'                => array(
				'label' => __( '0 % — Ausfuhr Drittland', 'saldofest' ),
				'hint'  => __( 'Optional — Pflicht erst, wenn solche Bestellungen im Export auftauchen. Konto für steuerfreie Ausfuhren nennt Ihnen Ihre Kanzlei.', 'saldofest' ),
			),
			'zero_rate_domestic_account'              => array(
				'label' => __( '0 % — Inland', 'saldofest' ),
				// Paket 3 (LGP-5156-011): der Satz kommt aus `WizardPage::inland_null_hinweis()`, mit dem Vorschlag für Kleinunternehmer.
				'hint'  => '',
			),
			'oss_revenue_account'                     => array(
				'label' => __( 'OSS-Erlöskonto (ausländischer EU-Steuersatz)', 'saldofest' ),
				// With the limit for installed goods.
				'hint'  => __( 'Optional — Pflicht erst, wenn Bestellungen mit ausländischem EU-Steuersatz auftreten. OSS steht für One-Stop-Shop: das Verfahren, über das Sie die Umsatzsteuer für Privatkunden im EU-Ausland zentral anmelden. Das Konto muss ohne Automatik-Funktion sein — DATEV soll die Steuer hier nicht selbst errechnen, weil der Satz aus dem Lieferland kommt. Ihre Kanzlei nennt Ihnen ein passendes.', 'saldofest' ) . ' ' . WizardPage::oss_montage_satz(),
			),

			/*
			 * LGP-0295-001: Ein Download, eine Lizenz, ein Online-Kurs ist keine
			 * Lieferung, sondern eine sonstige Leistung. Saldofest erkennt sie
			 * daran, dass JEDER Artikel der Bestellung virtuell oder
			 * herunterladbar ist - dieselbe Regel wie die E-Rechnung. Der
			 * Vorschlag steht unter dem Feld (`service_hint()`), damit er als
			 * Vorschlag erkennbar ist und nicht als Feststellung ([728]).
			 */
			'zero_rate_eu_service_account'            => array(
				'label' => __( '0 % — sonstige Leistung an EU-Unternehmen (nicht steuerbar, Kz 21)', 'saldofest' ),
				'hint'  => __( 'Für Bestellungen, in denen jeder Artikel virtuell oder herunterladbar ist (Downloads, Lizenzen, Online-Kurse), an Unternehmen im EU-Ausland mit USt-IdNr. Sie gehören als sonstige Leistung in die Zusammenfassende Meldung, nicht als innergemeinschaftliche Lieferung.', 'saldofest' ),
			),
			'zero_rate_third_country_service_account' => array(
				'label' => __( '0 % — sonstige Leistung ins Drittland (nicht steuerbar, Kz 45)', 'saldofest' ),
				'hint'  => __( 'Für Bestellungen, in denen jeder Artikel virtuell oder herunterladbar ist, an Kunden außerhalb der EU. Das ist keine Ausfuhr: Es verlässt kein Gegenstand das Land.', 'saldofest' ),
			),
			'oss_service_account'                     => array(
				'label' => __( 'OSS — elektronische Dienstleistungen (BU 250)', 'saldofest' ),
				'hint'  => __( 'Für Bestellungen, in denen jeder Artikel virtuell oder herunterladbar ist, an Privatkunden im EU-Ausland mit deren Steuersatz. DATEV bucht sie mit Buchungsschlüssel 250 statt 240; das Konto muss ohne Automatik-Funktion sein.', 'saldofest' ),
			),

			/*
			 * Paket 3 ([801], LGP-5156-009): kein Erloeskonto. Der Verkauf eines
			 * Mehrzweck-Gutscheins ist kein Umsatz und bucht ohne Steuerschluessel
			 * hierher; eine eingeloeste Geschenkkarte bucht dagegen. Der Vorschlag
			 * steht wie bei den Leistungskonten als Vorschlag darunter.
			 */
			'voucher_account'                         => array(
				'label' => __( 'Konto für ausgegebene Mehrzweck-Gutscheine', 'saldofest' ),
				'hint'  => __( 'Für Geschenkgutscheine, die im ganzen Sortiment einlösbar sind. Ihr Verkauf ist kein Umsatz und bucht ohne Steuerschlüssel auf dieses Konto; wird eine Geschenkkarte eingelöst, bucht der eingelöste Betrag dagegen. Welche Produkte Gutscheine sind, steht am Produkt unter „Gutschein (Saldofest)“.', 'saldofest' ),
			),

			/*
			 * Paket 3 ([797] 6, [805], LGP-0301-002): Wer nach Grossbritannien, in die Schweiz oder nach Norwegen
			 * verkauft und dort registriert ist, erhebt deren Steuer. Aus deutscher Sicht bleibt die Lieferung eine
			 * steuerfreie Ausfuhr; die fremde Steuer bucht auf dieses Konto. Ohne Vorschlag: Kein DATEV-Rahmen hat dafuer
			 * ein Standardkonto, und bei einer Einnahmen-Ueberschuss-Rechnung ist sie Betriebseinnahme (U4108).
			 */
			'foreign_tax_account'                     => array(
				'label' => __( 'Konto für ausländische Umsatzsteuer (Drittland)', 'saldofest' ),
				'hint'  => __( 'Nur nötig, wenn Ihre Bestellungen ins Drittland die Steuer des Ziellands tragen — britische VAT, Schweizer MWST, norwegische MVA. Im Buchungsstapel steht der Umsatz dann netto als steuerfreie Ausfuhr und die fremde Steuer ohne Steuerschlüssel auf diesem Konto. Kein Standardwert: Ihre Kanzlei nennt Ihnen das Konto.', 'saldofest' ),
			),
		);
	}

	/**
	 * Der Satz unter einem der drei Leistungskonten und dem Gutscheinkonto: der Vorschlag, als Vorschlag (LGP-0295-001,
	 * [801], [728]).
	 *
	 * @param string $field  Einstellungsfeld.
	 * @param string $skr    Kontenrahmen der Konten (`accounts_skr`).
	 * @param int    $length Sachkontenlänge.
	 */
	private static function service_hint( string $field, string $skr, int $length ): string {
		$vorschlag = Prefill::suggested_accounts( $skr, $length )[ $field ] ?? null;
		if ( null === $vorschlag ) {
			return '';
		}
		return sprintf(
			/* translators: 1: chart of accounts (SKR03/SKR04), 2: suggested account */
			__( 'Vorschlag nach dem DATEV-Standardkontenrahmen %1$s: %2$s. Stimmen Sie das Konto mit Ihrer Kanzlei ab.', 'saldofest' ),
			strtoupper( $skr ),
			(string) $vorschlag
		);
	}

	/**
	 * Every field name the account part of this form posts - the named rows
	 * above plus the two row fields of the rate and gateway tables.
	 *
	 * @return array<int, string>
	 */
	public static function account_field_names(): array {
		$names = array( 'revenue_account[]', 'payment_account[]' );
		foreach ( self::named_account_rows() as $row ) {
			$names[] = $row['name'];
		}
		return $names;
	}

	/**
	 * The input id a field carries, so a "Beheben" anchor can be checked
	 * against the page rather than against a comment.
	 *
	 * @return array<string, string>
	 */
	public static function account_field_anchors(): array {
		$anchors = array(
			'revenue_account[]' => 'sf-s-rev-0',
			'payment_account[]' => 'sf-s-pay-0',
		);
		foreach ( self::named_account_rows() as $row ) {
			$anchors[ $row['name'] ] = $row['id'];
		}
		return $anchors;
	}

	/**
	 * One named account row of the revenue table.
	 *
	 * @param string                $id     Input id.
	 * @param string                $name   Field name.
	 * @param string                $label  Row label.
	 * @param string                $hint   Optional description.
	 * @param string                $value  Current value.
	 * @param array<string, string> $errors Findings per field.
	 */
	private static function account_row( string $id, string $name, string $label, string $hint, string $value, array $errors ): void {
		echo '<tr><td><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		if ( '' !== $hint ) {
			echo '<p class="description" id="' . esc_attr( $id ) . '-hint">' . esc_html( $hint ) . '</p>';
		}
		echo '</td><td><input type="text" inputmode="numeric" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"';
		FormRender::attrs_drucken( $errors, $name, $id, '' !== $hint ? $id . '-hint' : '' );
		echo ' />';
		FormRender::message( $errors, $name, $id );
		echo '</td></tr>';
	}

	/**
	 * "Abgleich" consent (Blaupause 4.12): the outgoing-images switch with
	 * the verbatim confirmation modal; default off, revocable any time
	 * (revocation deletes transferred images within 24 hours).
	 *
	 * @param array<string, mixed>  $settings Current settings.
	 * @param array<string, mixed>  $values   Submitted values (Befund I-1).
	 * @param array<string, string> $errors   Feldbefunde (Paket 3, [821]; LGP-5150-002).
	 */
	public static function images_upload_section( array $settings, array $values, array $errors = array() ): void {
		$enabled = array_key_exists( 'outgoing_images_upload', $values )
			? (bool) $values['outgoing_images_upload']
			: true === $settings['outgoing_images_upload'];
		// Paket 3 ([821], LGP-6005-015): Die Freigabe der Rechnungsbilder gibt Namen, Anschriften und Kaeufe der Kundschaft
		// an einen Auftragsverarbeiter - sie bindet das Unternehmen wie die Rechnungsstellung und die Festschreibung, und
		// aendert sie nur, wer `manage_options` hat (B-9). Ein Shop-Manager sieht den Stand, gesperrt, mit dem Grund.
		$gebunden = ! current_user_can( Plugin::CAPABILITY_ACCOUNT );
		// Paket 3 (LGP-0226-017): mit Dauer und Empfaengerin. „bewahrt sie dort unverändert auf“ stand ohne Ende da; dass die
		// Bilder bis zum Widerruf (dann binnen 24 Stunden geloescht) oder bis 90 Tage nach dem Ende des Kontos liegen und
		// die Kanzlei sie mit der Zustellung abholt, stand nur im AVV - der Haendler muss beides seinen Kaeufern nennen
		// (Art. 13 Abs. 1 lit. e, Abs. 2 lit. a DSGVO) und findet es hier, wo er entscheidet.
		$modal = __( 'Wenn Sie das einschalten, überträgt Saldofest Ihre Rechnungsbilder (die PDF-Dateien Ihrer Rechnungen) an unsere Server in Deutschland und bewahrt sie dort unverändert auf, bis Sie die Freigabe widerrufen (solange der Shop verbunden ist, löscht die Saldofest-App sie dann binnen 24 Stunden; ist er getrennt, löschen Sie sie dort unter Einstellungen · Shops · „Rechnungsbilder löschen“), sonst bis 90 Tage nach dem Ende Ihres Saldofest-Kontos. Übertragen werden auch die bereits ausgestellten Rechnungen des laufenden Monats und der drei Monate davor, nicht nur künftige; Stornobelege nicht. Diese Dateien enthalten Namen, Anschrift und die gekauften Positionen Ihrer Kunden und, im eingebetteten Rechnungsdatensatz, deren E-Mail-Adresse sowie eine erfasste Umsatzsteuer-Identifikationsnummer — anders als alle übrigen Daten, die Saldofest überträgt. Nur dann kann die automatische Monatszustellung die Rechnungsbilder mitschicken: Ihre Kanzlei holt sie mit jeder Monatszustellung als Belegbilder-Paket ab. Ohne diese Einstellung verlassen Ihre Rechnungen den Shop nicht; das Belegbilder-Paket erzeugen Sie dann hier im Plugin und senden es selbst an Ihre Kanzlei. Verkaufen Sie Arznei- oder Hilfsmittel, Nahrungsergänzung, Erotikartikel oder andere Waren, die auf Gesundheit oder Sexualleben schließen lassen, können Ihre Rechnungen besondere Kategorien personenbezogener Daten enthalten (Art. 9 Datenschutz-Grundverordnung). Prüfen Sie vor der Freigabe, ob Sie dafür eine Rechtsgrundlage haben (AVV Klausel 7.5).', 'saldofest' );
		// Befund B-34 (Gang 3): Hier stand „Abgleich" - der Name des Reiters
		// nebenan. Wer die Seite ueberfliegt, liest die Ueberschrift und
		// glaubt, er sei im falschen Reiter. Der Abschnitt handelt nicht vom
		// Abgleich, sondern von EINER Freigabe: der datenschutzrechtlich
		// schwersten Einstellung des ganzen Plugins.
		//
		// Bis zum 29.10.2026 blieb das Wort „Abgleich" vorn, weil die
		// Datenschutzerklaerung den Weg „Einstellungen · Abgleich" nannte. Sie
		// nennt inzwischen diesen Abschnitt („Einstellungen · Freigabe der
		// Rechnungsbilder"), und die Ueberschrift heisst jetzt so; readme, Hilfe
		// und Startseite nennen denselben Weg, eine Probe des Dienstes haelt das.
		// Die Zeile darunter behaelt den Namen
		// des Schalters - Befund A17-05: ein Schalter, ein Name, und die Website
		// haelt `promises-drift` genau darauf.
		// Paket 3 ([821], LGP-1014-001): „Freigabe“, nicht „Einwilligung“. Eine Einwilligung nach Art. 7 DSGVO gibt die
		// betroffene Person - hier die Kaeufer, nicht der Haendler. Der Haendler bleibt Verantwortlicher, Saldofest
		// Auftragsverarbeiter (AVV, Datenschutzerklaerung § 5); das Einschalten ist seine dokumentierte Weisung nach Art. 28
		// Abs. 3 Satz 2 lit. a DSGVO, und so heisst es jetzt ueberall: im Plugin, in der Datenschutzerklaerung, in der Auskunft des
		// Vollexports und in der Begruendung des Loeschlaufs.
		echo '<h2>' . esc_html__( 'Freigabe der Rechnungsbilder', 'saldofest' ) . '</h2>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Rechnungsbilder übertragen', 'saldofest' ) . '</th><td>';
		echo '<label><input type="checkbox" id="sf-s-images-upload" name="sf_images_upload" value="1"' . checked( $enabled, true, false );
		FormRender::gesperrt_drucken( $gebunden );
		echo ' /> ';
		echo esc_html__( 'Rechnungsbilder an die Saldofest-App übertragen, damit die Monatszustellung das Belegbilder-Paket mitschicken kann.', 'saldofest' ) . '</label>';
		// Paket 8 (Bauplan Entscheidung 3, LGP-0298-002): Die Positionen einer Rechnung koennen besondere Kategorien nach
		// Art. 9 DSGVO verraten. Zugelassen, aber gesagt - hier, wo der Haendler freigibt, nicht erst im AVV.
		echo '<p class="description">' . esc_html__( 'Verkaufen Sie Arznei- oder Hilfsmittel, Nahrungsergänzung, Erotikartikel oder andere Waren, die auf Gesundheit oder Sexualleben schließen lassen, können Ihre Rechnungen besondere Kategorien personenbezogener Daten enthalten (Art. 9 Datenschutz-Grundverordnung). Prüfen Sie vor der Freigabe, ob Sie dafür eine Rechtsgrundlage haben (AVV Klausel 7.5).', 'saldofest' ) . '</p>';
		// Befund B-33 (Gang 5): „Tab" ist das einzige englische Wort fuer ein
		// Bedienelement dieses Plugins; die Navigation heisst fuer einen
		// Bildschirmleser „Saldofest-Bereiche", siehe AdminPage.
		echo '<p class="description">' . esc_html__( 'Standard: aus. Ein Widerruf löscht bereits übertragene Bilder binnen 24 Stunden auf dem Server, solange der Shop verbunden ist; ist er getrennt, löschen Sie sie in der Saldofest-App unter Einstellungen · Shops · „Rechnungsbilder löschen“. Das lokale Belegbilder-Paket im Bereich „Export“ bleibt davon unberührt.', 'saldofest' ) . '</p>';
		// Befund A7-7: the sentence above promises a deletion that happens on
		// the SERVER, and the server only learns of the revocation through
		// route 28. Until that request is confirmed, the promise is not kept -
		// and the merchant is the one who should know that, not the log.
		//
		// Befund B-33 (Gang 3): Hier stand derselbe Satz wie oben unter der
		// Speichermeldung - zweimal dieselbe Auskunft auf einem Bildschirm,
		// einmal mit Vorspann und einmal ohne. Der Kern von A7-7 ist ein
		// ANDERER Satz als „ist es angekommen?", und der steht jetzt hier.
		echo '<p class="description">' . esc_html__( 'Ein Widerruf wirkt erst, wenn die Saldofest-App ihn bestätigt hat; bis dahin liegen die Bilder dort weiter.', 'saldofest' ) . '</p>';
		if ( $gebunden ) {
			echo '<p class="description">' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann diese Freigabe ändern — sie gibt Daten Ihrer Kundschaft an die Saldofest-App und bindet das Unternehmen.', 'saldofest' ) . '</p>';
		}

		/*
		 * Befund P-3-004: Die Einwilligung stand NUR im Skript.
		 *
		 * Bis zum 21.09.2026 lebte der Satz oben ausschliesslich als JSON in
		 * einem `window.confirm()` - auf der Seite selbst stand er nirgends,
		 * und `WizardActions` nahm `isset( $_POST['sf_images_upload'] )`
		 * **ohne jedes Bestaetigungsfeld** entgegen. Der Kommentar dort sagte
		 * es woertlich: „the confirmation modal runs client-side before the
		 * checkbox can be set."
		 *
		 * Das ist genau die Bauart aus P-4-002, hier aber an der schwersten
		 * Stelle des ganzen Plugins: Es geht um Namen, Anschriften, gekaufte
		 * Positionen, E-Mail-Adressen und Umsatzsteuer-Identifikationsnummern
		 * der KUNDINNEN UND KUNDEN eines Haendlers. Und der Unterschied ist
		 * schlimmer als dort: Beim Kontenrahmen wies der Server ab, es endete
		 * also in einer Sackgasse. Hier nahm er an - es endete still.
		 *
		 * Jetzt steht der Satz auf der Seite, das Haekchen ist echt, und der
		 * Server verlangt es beim EINSCHALTEN (nicht beim Bestehenlassen und
		 * nicht beim Ausschalten). Ohne JavaScript steht der Kasten offen;
		 * die Regel `body.js .sf-bestaetigung` blendet ihn nur dort aus, wo
		 * ein Skript ihn wieder zeigen kann.
		 */
		// Paket 3 ([821], LGP-5150-002): Lehnte der Server ab, steht der Kasten offen, der Satz darin und das Haekchen als
		// ungueltig markiert - bis dahin stand oben nur „Ein Feld muss noch korrigiert werden“, kein Feld war markiert, und
		// der Schalter war wieder aus.
		$offen = isset( $errors['images_upload'] ) ? ';display:block' : '';
		echo '<div id="sf-s-images-confirm-box" class="notice notice-warning inline sf-bestaetigung" style="margin:8px 0;padding:8px 12px;max-width:640px' . esc_attr( $offen ) . '"';
		FormRender::zeige_wenn_drucken( 'sf_images_upload', true === $settings['outgoing_images_upload'] ? '1' : '0', '1' );
		echo '>';
		echo '<p style="margin:0 0 6px"><strong>' . esc_html__( 'Was Sie damit freigeben', 'saldofest' ) . '</strong></p>';
		echo '<p style="margin:0 0 6px">' . esc_html( $modal ) . '</p>';
		echo '<label><input type="checkbox" id="sf-s-images-confirm" name="sf_images_upload_confirm" value="1"';
		FormRender::attrs_drucken( $errors, 'images_upload', 'sf-s-images-confirm' );
		echo ' /> ';
		echo esc_html__( 'Ja, Rechnungsbilder mit diesen Daten an die Saldofest-App übertragen.', 'saldofest' ) . '</label>';
		FormRender::message( $errors, 'images_upload', 'sf-s-images-confirm' );
		echo '</div>';
		echo '</td></tr></table>';
	}

	/**
	 * One sentence about whether the app has the settings this screen shows
	 * (Befund A7-7). Deliberately plain: three states, three sentences.
	 */
	private static function settings_delivery_line(): string {
		if ( ! Connection::connected() ) {
			return __( 'Dieser Shop ist mit keinem Saldofest-Konto verbunden; es wird nichts übertragen.', 'saldofest' );
		}
		$state = SettingsPush::state();
		if ( SettingsPush::is_confirmed() && null !== $state['confirmed_at'] ) {
			return sprintf(
				/* translators: %s: date and time like "12.10.2026, 14:05 Uhr" */
				__( 'Von der Saldofest-App bestätigt am %s.', 'saldofest' ),
				// Paket 3 ([821], LGP-0220-006): eine Uhr fuer das ganze Plugin, Europe/Berlin.
				\Saldofest\Format::zeitpunkt_de( (int) $state['confirmed_at'] )
			);
		}
		if ( $state['blocked'] ) {
			return __( 'Die Saldofest-App hat diesen Stand abgelehnt und rechnet weiter mit dem vorherigen. Der Hinweis oben auf dieser Seite nennt die Antwort.', 'saldofest' );
		}
		return __( 'Noch nicht von der Saldofest-App bestätigt — die Übertragung wird automatisch wiederholt.', 'saldofest' );
	}

	/**
	 * "Verbindung" (Blaupause 3.7): token status, rotation (exclusively
	 * here in the plugin), disconnect.
	 */
	private static function connection_section(): void {
		echo '<hr style="margin:32px 0" />';
		echo '<h2>' . esc_html__( 'Verbindung', 'saldofest' ) . '</h2>';
		if ( isset( $_GET['sf_token_rotated'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			// Zustandsliste §2.4: wann der alte Schlüssel endet, was er nicht mehr kann, und wie man alle alten sofort sperrt.
			$erneuert = \Saldofest\Sync\Connection::token_created_at();
			echo '<div class="notice notice-success inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: until when the old key stays valid (date and time) */
					__( 'Der Zugangsschlüssel wurde erneuert. Der alte gilt noch bis %s, damit keine Übertragung verloren geht, kann aber keinen neuen Schlüssel mehr ausstellen. Kennt jemand den alten Schlüssel, entfernen Sie den Shop in der Saldofest-App und verbinden Sie ihn neu – das sperrt alle alten Schlüssel sofort.', 'saldofest' ),
					\Saldofest\Format::zeitpunkt_de( ( null === $erneuert ? time() : $erneuert ) + \Saldofest\Sync\Leitungsbild::ERNEUERUNG_FRIST_S )
				)
			) . '</p></div>';
		}

		/*
		 * BEFUND G3-15: UND DIE ABSAGE ZUM SELBEN KNOPF STAND AUF EINEM
		 * ANDEREN REITER.
		 *
		 * „Zugangsschlüssel erneuern" steht hier. Gelang die Erneuerung,
		 * landete der Haendler hier; scheiterte sie, warf ihn
		 * `AbgleichActions::back_with_error()` auf den Reiter Abgleich - mit
		 * einem sehr guten Satz (er unterscheidet „Antwort nicht angekommen"
		 * von „Erneuerung abgelehnt", A7-13) an einer Stelle, an der der
		 * Haendler nichts angefasst hatte und der genannte Knopf gar nicht
		 * steht. Seither bekommt die Rueckreise ihr Ziel vom Aufrufer; hier
		 * steht die Stelle, die den Satz dann auch wirklich druckt.
		 *
		 * Wie auf dem Abgleich-Reiter: Die Adresszeile traegt eine Flagge,
		 * der SATZ kommt aus dem serverseitigen Speicher (Befund 6-16), und
		 * nennt er „Hilfe & Diagnose", wird daraus ein Weg (Befund B-35).
		 */
		if ( isset( $_GET['sf_sync_error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			$sf_absage = Flash::take( 'einstellungen' );
			if ( '' !== $sf_absage ) {
				echo '<div class="notice notice-error inline" role="alert"><p>' . wp_kses_post( HelpPage::weg( $sf_absage ) ) . '</p></div>';
			}
		}
		// Bauplan „Richtiger Shop“: Eine angehaltene Installation ist weder
		// verbunden noch getrennt - sie wartet auf eine Antwort, und die steht
		// in einem einzigen Kasten (`InstallationHinweis`).
		if ( Connection::enrolled() && \Saldofest\Installation::angehalten() ) {
			echo '<p>' . esc_html( \Saldofest\Installation::pause_satz() ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( AdminPage::url( 'abgleich' ) ) . '">' . esc_html__( 'Zur Frage im Abgleich', 'saldofest' ) . '</a></p>';
			return;
		}
		if ( ! Connection::connected() ) {
			// Befund A7-9: "kein Konto verbunden" was also what a shop saw
			// after its token had been revoked - the one sentence that made
			// the real state invisible.
			// Befund A10-02: derselbe Satz verdeckte einen zweiten Zustand -
			// ein Shop, dessen WordPress-Schluessel rotiert wurden, ist
			// eingerichtet und liest sein Token nur nicht mehr (F-P18). Seit dem
			// 12.10.2026 steht der Satz jedes solchen Zustands im Hinweis oben
			// (Zustandsliste §2.3 E), samt Knopf „Neu verbinden“; hier steht
			// nur, welcher es ist. Ein zweiter Knopf gleichen Namens, der etwas
			// anderes tut, war genau LGP-0227-028 - eine Seite weiter.
			$zustand = Leitungshinweis::statuszeile();
			if ( null !== $zustand ) {
				echo '<p style="color:#646970">' . esc_html( $zustand ) . '</p>';
				return;
			}
			echo '<p>' . esc_html__( 'Kein Saldofest-Konto verbunden. Der Abgleich mit PayPal, Stripe und Klarna sowie der Rechnungsempfang laufen über die Saldofest-App.', 'saldofest' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( AdminPage::url( 'abgleich' ) ) . '">' . esc_html__( 'Zum Abgleich', 'saldofest' ) . '</a></p>';
			return;
		}
		// Paket 2, Schritt 5.2 (Zustandsliste §2.3 E): Der Satz des Zustands steht im Hinweis oben auf derselben Seite;
		// hier steht nur, welcher es ist. Bis zum 12.10.2026 stand er hier ein zweites Mal (LGP-5153-011).
		$zustand = Leitungshinweis::statuszeile();
		if ( null !== $zustand ) {
			echo '<p style="color:#646970">' . esc_html( $zustand ) . '</p>';
		}
		$created = \Saldofest\Sync\Connection::token_created_at();
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Zugangsschlüssel', 'saldofest' ) . '</th><td>';
		echo esc_html(
			null === $created
				? __( 'Verbunden.', 'saldofest' )
				: sprintf(
					/* translators: %s: date */
					__( 'Verbunden. Zugangsschlüssel erstellt am %s.', 'saldofest' ),
					// One clock for the whole plugin: the day in Europe/Berlin.
					\Saldofest\Format::tag_de( (int) $created )
				)
		);
		echo '</td></tr>';
		echo '</table>';
		// Renewing the key and disconnecting both reach into the Saldofest account - disconnecting revokes the
		// shop's key there; nothing is deleted - so they are account actions, not shop work.
		if ( ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			echo '<p style="color:#646970">' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann Zugangsschlüssel und Verbindung verwalten.', 'saldofest' ) . '</p>';
			return;
		}
		// Renewing the key only while the line is free: in any other state it would need an answer that does not come -
		// with an unknown key, a valid signature that does not exist.
		$frei = null === \Saldofest\Sync\Leitungsbild::haupt();
		if ( $frei ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:8px">';
			wp_nonce_field( 'saldofest_rotate_token' );
			echo '<input type="hidden" name="action" value="saldofest_rotate_token" />';
			echo '<button type="submit" class="button">' . esc_html__( 'Zugangsschlüssel erneuern', 'saldofest' ) . '</button>';
			// A second click would ask the service for a second rotation; it answers each nonce once, so the second
			// one fails - and the failure would look like the first one had failed.
			FormRender::submit_guard( __( 'Wird erneuert …', 'saldofest' ) );
			echo '</form>';
		}

		// The question about disconnecting stands on the page: without JavaScript the box is open, with it the box
		// appears on the first click, and the handler refuses the request without the tick.
		$sf_trennen_offen = isset( $_GET['sf_trennen'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ( $sf_trennen_offen ) {
			echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html__( 'Die Verbindung wurde nicht getrennt: Die Bestätigung fehlte. Setzen Sie das Häkchen im Kasten unten, wenn Sie den Shop wirklich trennen möchten.', 'saldofest' ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_disconnect' );
		echo '<input type="hidden" name="action" value="saldofest_disconnect" />';
		echo '<div id="sf-s-trennen-box" class="notice notice-warning inline sf-bestaetigung" style="margin:8px 0;padding:8px 12px;max-width:640px' . esc_attr( $sf_trennen_offen ? ';display:block' : '' ) . '">';
		echo '<p style="margin:0 0 6px"><strong>' . esc_html__( 'Was beim Trennen geschieht', 'saldofest' ) . '</strong></p>';
		// The same words as "Shop entfernen" in the app: the key is revoked, nothing is deleted, closing and delivery end.
		echo '<p style="margin:0 0 6px">' . esc_html__( 'Der Shop überträgt danach keine Bestellungen mehr. Saldofest widerruft seinen Zugangsschlüssel; gelöscht wird nichts. Die Saldofest-App schließt für ihn keinen Monat mehr ab und stellt Ihrer Kanzlei nichts mehr zu – die Buchungsstapel geben Sie ihr ab jetzt aus diesem Plugin. Der Abruf bei Stripe, PayPal und Klarna und die Empfangsadresse für Eingangsrechnungen laufen weiter. Lokale Funktionen – Buchungsstapel, Prüfliste, E-Rechnung – laufen unverändert, und Sie können den Shop jederzeit neu verbinden.', 'saldofest' ) . '</p>';
		// The most expensive consequence: account and subscription keep running.
		echo '<p style="margin:0 0 6px"><strong>' . esc_html( AbgleichTab::abo_satz() ) . '</strong> ' . wp_kses_post( AbgleichTab::abo_link() ) . '</p>';
		echo '<label><input type="checkbox" id="sf-s-trennen-ok" name="sf_disconnect_confirm" value="1" /> ' . esc_html__( 'Ja, die Verbindung dieses Shops trennen.', 'saldofest' ) . '</label>';
		echo '</div>';
		echo '<button type="submit" class="button">' . esc_html__( 'Verbindung trennen', 'saldofest' ) . '</button>';
		FormRender::confirm_guard( 'sf-s-trennen-box', 'sf-s-trennen-ok' );
		FormRender::submit_guard( __( 'Wird getrennt …', 'saldofest' ) );
		echo '</form>';
	}

	/**
	 * Invoice-module settings (own form; only when the assistant ran).
	 * "Einstellungen ändern" in the invoice tab lands here (Blaupause 3.16).
	 */
	public static function invoice_section(): void {
		$invoice = \Saldofest\Invoice\InvoiceSettings::all();
		if ( null === ( $invoice['conflict_ack']['decision'] ?? null ) && ! \Saldofest\Invoice\InvoiceSettings::active() ) {
			return;
		}
		$invalid = isset( $_GET['sf_inv_invalid'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		// Ein Entwurf nur, solange er zum Stand der Angaben gehoert - wie auf der Einstellungsseite.
		$sf_stand = InvoiceActions::stand_der_angaben( $invoice );
		$draft    = $invalid ? FormState::draft( 'inv-settings', $sf_stand ) : array(
			'values'      => array(),
			'errors'      => array(),
			'restored'    => false,
			'veraltet'    => false,
			'alter_stand' => '',
		);
		if ( $draft['veraltet'] ) {
			$draft['errors']   = array( WizardActions::FORM_ERROR => InvoiceActions::angaben_geaendert_satz() );
			$draft['restored'] = true;
		}
		$values = $draft['values'];
		$errors = $draft['errors'];

		$issuer    = (array) $invoice['issuer'];
		$numbering = (array) $invoice['numbering'];

		// [579] (O-1-042): Dieses Formular stand mit eigenem Speicherknopf
		// UNTER dem Einstellungsformular - wer hier aenderte und oben
		// speicherte, verlor die Aenderung. Es wohnt jetzt im Reiter
		// E-Rechnung, bei den Rechnungen, die es betrifft.
		echo '<hr style="margin:32px 0" />';
		echo '<h2 id="' . esc_attr( InvoiceTab::ANGABEN_ANKER ) . '">' . esc_html__( 'Rechnungsangaben', 'saldofest' ) . '</h2>';
		FormRender::summary( $errors, $draft['restored'], $invalid );
		// Paket 4 (LGP-0295-010): `multipart/form-data` fuer das Logo.
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_inv_settings_save' );
		echo '<input type="hidden" name="action" value="saldofest_inv_settings_save" />';
		// Der Stand der Angaben, die diese Seite zeigt - ein aelteres Fenster speichert nicht darueber.
		echo '<input type="hidden" name="inv_wertestand" value="' . esc_attr( $sf_stand ) . '" />';
		echo '<table class="form-table" role="presentation">';
		echo '<tr id="sf-inv-aktiv"><th scope="row">' . esc_html__( 'Rechnungsstellung', 'saldofest' ) . '</th><td>';
		$active = array_key_exists( 'inv_active', $values ) ? (bool) $values['inv_active'] : (bool) $invoice['active'];
		if ( current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			echo '<label><input type="checkbox" name="inv_active" value="1"' . checked( true, $active, false ) . ' /> ' . esc_html__( 'aktiv', 'saldofest' ) . '</label>';
		} else {
			// No control at all rather than a disabled one: an unchecked box
			// would submit "off" and quietly switch invoicing off on save.
			// The handler keeps the stored value for this user (B-9).
			echo esc_html( $active ? __( 'aktiv', 'saldofest' ) : __( 'nicht aktiv', 'saldofest' ) );
			echo '<p class="description">' . esc_html__( 'Nur ein Benutzerkonto mit Administratorrechten kann diese Einstellung ändern — ab der Freigabe gehen echte Rechnungen an Ihre Kundschaft. Alle übrigen Angaben hier können Sie speichern.', 'saldofest' ) . '</p>';
		}
		echo '</td></tr>';
		self::inv_text_row( 'inv_company', FormRender::value( $values, 'inv_company', (string) $issuer['company'] ), $errors );
		self::inv_text_row( 'inv_street', FormRender::value( $values, 'inv_street', (string) $issuer['street'] ), $errors );
		self::inv_text_row( 'inv_postcode', FormRender::value( $values, 'inv_postcode', (string) $issuer['postcode'] ), $errors );
		self::inv_text_row( 'inv_city', FormRender::value( $values, 'inv_city', (string) $issuer['city'] ), $errors );

		/*
		 * BEFUND B-31: FUENF ANGABEN WAREN NACH DER AKTIVIERUNG UNERREICHBAR.
		 *
		 * Der Assistent fragt fuenfzehn Werte ueber den Aussteller ab; diese
		 * Seite rendert zehn davon. Land, BIC, Kontoinhaber, Zahlungsbedingung
		 * und Rechnungs-Fusstext standen auf keinem Bildschirm mehr - und der
		 * Assistent selbst ist nach `InvoiceSettings::active()` gesperrt
		 * (`InvoiceTab::render_active()`). Wer beim Einrichten einen
		 * Buchstaben vertippt hat oder die Bank wechselt, kam an den Wert
		 * nicht mehr heran; er steht auf jeder weiteren Rechnung.
		 *
		 * Das Land bekommt DIESELBE Zeile wie der Assistent
		 * (`InvoiceAssistant::land_row()`) und kein Textfeld: Ein Feld, das
		 * „Land" heisst, laedt dazu ein, „Deutschland" zu schreiben - daraus
		 * wird `DEUTSCHLAND`, und das Schema weist die Rechnung ab (P-3-015).
		 * Seit Paket 4 (LGP-6017-010) steht dort fest „Deutschland“; ein
		 * frueher gespeichertes anderes Land wird genannt.
		 */
		InvoiceAssistant::land_row(
			FormRender::value( $values, 'inv_country', (string) ( $issuer['country'] ?? 'DE' ) ),
			$errors,
			'inv_country',
			'sf-inv_country'
		);
		self::inv_text_row( 'inv_vat_id', FormRender::value( $values, 'inv_vat_id', (string) ( $issuer['vat_id'] ?? '' ) ), $errors );
		self::inv_text_row( 'inv_tax_number', FormRender::value( $values, 'inv_tax_number', (string) ( $issuer['tax_number'] ?? '' ) ), $errors );
		echo '<tr><th scope="row">' . esc_html( Rechnungsfelder::label( 'small_business' ) ) . '</th><td>';
		$small = array_key_exists( 'inv_small_business', $values ) ? (bool) $values['inv_small_business'] : (bool) $issuer['small_business'];
		echo '<label><input type="checkbox" name="inv_small_business" value="1"' . checked( true, $small, false ) . ' /> ' . esc_html( Rechnungsfelder::hinweis( 'small_business' ) ) . '</label>';
		// Paket 4 (LGP-4103-002): die Ist-Versteuerung, wie im Assistenten.
		$ist = array_key_exists( 'inv_ist_versteuerung', $values ) ? (bool) $values['inv_ist_versteuerung'] : true === ( $issuer['ist_versteuerung'] ?? false );
		echo '<p style="margin:8px 0 0"><label><input type="checkbox" name="inv_ist_versteuerung" value="1" aria-describedby="sf-inv-ist-hint"' . checked( true, $ist, false ) . ' /> ' . esc_html__( 'Ich versteuere nach vereinnahmten Entgelten (Ist-Versteuerung, § 20 UStG)', 'saldofest' ) . '</label></p>';
		echo '<p class="description" id="sf-inv-ist-hint">' . esc_html( Rechnungsfelder::hinweis( 'ist_versteuerung' ) ) . '</p>';
		// A5-18: seit wann. Ohne dieses Feld verglich R7 eine Einstellung
		// von heute mit Bestellungen von damals und blockierte jeden Monat
		// davor dauerhaft - obwohl die Rechnungen dazu ausgestellt und
		// nummeriert sind.
		$since = FormRender::value( $values, 'inv_small_business_since', (string) ( $issuer['small_business_since'] ?? '' ) );
		echo '<p style="margin:8px 0 0"><label for="inv_small_business_since">' . esc_html__( 'Kleinunternehmer seit', 'saldofest' ) . '</label> ';
		echo '<input type="date" id="inv_small_business_since" name="inv_small_business_since" value="' . esc_attr( $since ) . '" /></p>';
		echo '<p class="description">' . esc_html__( 'Optional. Bestellungen vor diesem Tag haben zu Recht Steuer ausgewiesen — sie bleiben buchbar. Ohne Datum gilt die Regelung für alle Monate.', 'saldofest' ) . '</p>';
		// Paket 3 (LGP-0425-002, LGP-0428-009, [805]): der Weg aus der Regelung, und was Saldofest nicht prueft.
		$until = FormRender::value( $values, 'inv_small_business_until', (string) ( $issuer['small_business_until'] ?? '' ) );
		echo '<p style="margin:8px 0 0"><label for="inv_small_business_until">' . esc_html__( 'Regelbesteuerung ab', 'saldofest' ) . '</label> ';
		echo '<input type="date" id="inv_small_business_until" name="inv_small_business_until" value="' . esc_attr( $until ) . '" /></p>';
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: 1: the limit of the previous year, e.g. "25.000 €", 2: the limit of the current year, e.g. "100.000 €" */
				__( 'Nur wenn Sie die Regelung verlassen haben: Bestellungen bis zum Tag davor behandelt Saldofest weiter als Kleinunternehmer-Umsätze, ab diesem Tag als regelbesteuert. Schalten Sie dann den Haken oben aus. Saldofest prüft die Umsatzgrenzen nicht (%1$s im Vorjahr, %2$s im laufenden Jahr, § 19 Abs. 1 UStG) — es kennt nur die Umsätze dieses Shops. Wird die Grenze im laufenden Jahr überschritten, ist schon der Umsatz steuerpflichtig, mit dem das geschieht; sprechen Sie dann mit Ihrer Kanzlei.', 'saldofest' ),
				Money::format_eur_ganz( Checklist::KLEINUNTERNEHMER_VORJAHR_CENTS ),
				Money::format_eur_ganz( Checklist::KLEINUNTERNEHMER_GRENZE_CENTS )
			)
		) . '</p></td></tr>';
		self::inv_text_row( 'inv_iban', FormRender::value( $values, 'inv_iban', (string) ( $issuer['iban'] ?? '' ) ), $errors );
		// Befund B-31: die drei uebrigen Angaben der Bankverbindung und der
		// Texte. Sie stehen hier in derselben Reihenfolge wie im Assistenten,
		// damit ein Haendler, der beides kennt, nicht zweimal suchen muss.
		self::inv_text_row( 'inv_bic', FormRender::value( $values, 'inv_bic', (string) ( $issuer['bic'] ?? '' ) ), $errors );
		self::inv_text_row( 'inv_account_holder', FormRender::value( $values, 'inv_account_holder', (string) ( $issuer['account_holder'] ?? '' ) ), $errors );
		self::inv_text_row( 'inv_payment_terms_text', FormRender::value( $values, 'inv_payment_terms_text', (string) ( $issuer['payment_terms_text'] ?? '' ) ), $errors );
		self::inv_text_row( 'inv_footer_text', FormRender::value( $values, 'inv_footer_text', (string) ( $issuer['footer_text'] ?? '' ) ), $errors );
		self::logo_row( 'inv_logo', (string) ( $issuer['logo'] ?? '' ), $errors );
		// Contact data: optional for ZUGFeRD, mandatory for XRechnung
		// (BR-DE-2/5/6/7). The assistant asked for it, this page did not even
		// show the fields - so switching XRechnung on here produced exactly
		// the findings the assistant exists to prevent (Befund D-8).
		// Paket 4 (LGP-0232-018): derselbe Satz ueber dem Kontaktblock wie im Assistenten.
		echo '<tr><td colspan="2" style="padding-left:0"><p class="description">' . esc_html( InvoiceAssistant::kontakt_satz() ) . '</p></td></tr>';
		self::inv_text_row( 'inv_email', FormRender::value( $values, 'inv_email', (string) ( $issuer['email'] ?? '' ) ), $errors );
		self::inv_text_row( 'inv_phone', FormRender::value( $values, 'inv_phone', (string) ( $issuer['phone'] ?? '' ) ), $errors );
		self::inv_text_row( 'inv_contact_name', FormRender::value( $values, 'inv_contact_name', (string) ( $issuer['contact_name'] ?? '' ) ), $errors );
		// Paket 4 (LGP-0232-018, LGP-0232-040): dieselbe Vorschau und dieselbe Erklaerung der Platzhalter wie im Assistenten.
		$sf_vorschau = \Saldofest\Invoice\Numbering::render( (string) $numbering['pattern'], new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ), \Saldofest\Invoice\Numbering::next_number( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) ) );
		self::inv_text_row( 'inv_pattern', FormRender::value( $values, 'inv_pattern', (string) $numbering['pattern'] ), $errors, InvoiceAssistant::vorschau_satz( $sf_vorschau ) . ' ' . InvoiceAssistant::mehrere_shops_satz() );
		// A5-4: the start number used to be reachable only by switching the
		// whole module off, which dropped the merchant back into assistant
		// step 3. It shows the LIVE counter, not the stored seed.
		// Paket 4 (LGP-1007-014, LGP-2237-001, LGP-2307-002): Das Feld traegt den Zaehlerstand vom Oeffnen der Seite. Ein
		// Speichern ohne Aenderung daran ist keine Aenderung - der Ausgangswert und sein Jahr reisen mit, und nur ein
		// anderer Wert stellt den Zaehler. Sonst setzte eine Seite, die waehrend einer Ausstellung offen war, ihn zurueck.
		$sf_heute = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) );
		$sf_live  = (string) \Saldofest\Invoice\Numbering::next_number( $sf_heute );
		// Paket 4 (LGP-0232-002, LGP-0418-011): „Naechste Rechnungsnummer“ hiess das Feld wie die Kopfzeile, die daneben
		// die VOLLE Nummer zeigt - wer sie eintrug, las „Gespeichert.“, und nichts hatte sich geaendert. Es heisst jetzt wie
		// im Assistenten und sagt, was ein Sprung bedeutet.
		self::inv_text_row( 'inv_next', FormRender::value( $values, 'inv_next', $sf_live ), $errors );
		// Paket 4 (LGP-0418-008): wie im Assistenten.
		echo '<tr><th scope="row">' . esc_html( Rechnungsfelder::label( 'reset_yearly' ) ) . '</th><td>';
		InvoiceAssistant::jahreswechsel_feld( 'inv_reset_yearly', array_key_exists( 'inv_reset_yearly', $values ) ? (bool) $values['inv_reset_yearly'] : false !== ( $numbering['reset_yearly'] ?? true ) );
		echo '</td></tr>';
		echo '<tr hidden><td colspan="2"><input type="hidden" name="inv_next_ausgang" value="' . esc_attr( FormRender::value( $values, 'inv_next_ausgang', $sf_live . '|' . $sf_heute->format( 'Y' ) ) ) . '" /></td></tr>';
		echo '<tr><th scope="row"><label for="sf-inv-trigger">' . esc_html( Rechnungsfelder::label( 'issue_trigger' ) ) . '</label></th><td>';
		$trigger = FormRender::value( $values, 'inv_trigger', (string) $invoice['issue_trigger'] );
		echo '<select id="sf-inv-trigger" name="inv_trigger">';
		foreach ( array(
			'on_payment'   => __( 'bei Zahlungseingang', 'saldofest' ),
			'on_completed' => __( 'bei Abschluss der Bestellung', 'saldofest' ),
			'manual'       => __( 'nur manuell', 'saldofest' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $trigger, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		InvoiceAssistant::ausloeser_hinweis();
		echo '</td></tr>';
		// Wie im Assistenten - vor dem Einspielen alter Bestellungen.
		InvoiceAssistant::schnittstelle_zeile( 'inv_schnittstelle', array_key_exists( 'inv_schnittstelle', $values ) ? (bool) $values['inv_schnittstelle'] : true === ( $invoice['format']['schnittstelle_ohne_rechnung'] ?? false ) );
		// Weitere Zahlarten, bei denen die Kundschaft nach der Rechnung zahlt. Nach einem Formularfehler gilt, was angehakt
		// war.
		$sf_offen = array_key_exists( 'inv_offene_zahlarten', $values )
			? \Saldofest\Invoice\InvoiceSettings::offene_zahlarten( (array) $values['inv_offene_zahlarten'] )
			: \Saldofest\Invoice\InvoiceSettings::offene_zahlarten( (array) ( $invoice['format']['offene_zahlarten'] ?? array() ) );
		OffeneZahlartenFeld::render( OffeneZahlartenFeld::zur_wahl( \Saldofest\Observed::registered_gateways(), $sf_offen ), $sf_offen );
		echo '<tr><th scope="row">' . esc_html( Rechnungsfelder::label( 'xrechnung' ) ) . '</th><td>';
		$xrech = array_key_exists( 'inv_xrechnung', $values )
			? (bool) $values['inv_xrechnung']
			: (bool) $invoice['format']['xrechnung_for_public_buyers'];
		// Paket 4 (LGP-0232-018): dieselbe Frage wie im Assistenten, derselbe Satz darunter.
		echo '<label><input type="checkbox" id="sf-inv-xrechnung" name="inv_xrechnung" value="1"' . checked( true, $xrech, false );
		FormRender::attrs_drucken( $errors, 'inv_xrechnung', 'sf-inv-xrechnung' );
		echo ' /> ' . esc_html__( 'Ich stelle Rechnungen an Behörden oder öffentliche Auftraggeber.', 'saldofest' ) . '</label>';
		FormRender::message( $errors, 'inv_xrechnung', 'sf-inv-xrechnung' );
		echo '<p class="description">' . esc_html( Rechnungsfelder::hinweis( 'xrechnung' ) ) . ' ' . esc_html__( 'Bei Zahlung per Überweisung verlangen die Prüfregeln zusätzlich Ihre IBAN.', 'saldofest' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Steuerfreie EU-Geschäftskunden', 'saldofest' ) . '</th><td>';
		InvoiceAssistant::eu_zero_rate_field( FormRender::value( $values, 'eu_b2b_zero_rate', (string) ( $invoice['format']['eu_b2b_zero_rate'] ?? 'auto' ) ) );
		echo '</td></tr>';
		// Paket 4 (LGP-6007-032, LGP-0302-001, [833]): wofuer ein Nullsatz im Inland steht.
		NullsatzFeld::render( (array) ( $invoice['format']['nullsatz'] ?? array() ), $values, $errors );
		// Paket 4 (LGP-0287-004, [835]): nur in einem Shop mit differenzbesteuerten Artikeln - oder wenn der Haken steht.
		$verzicht = array_key_exists( 'inv_differenz_verzicht', $values )
			? (bool) $values['inv_differenz_verzicht']
			: true === ( $invoice['format']['differenz_verzicht'] ?? false );
		if ( $verzicht || \Saldofest\Checks\Shopfakten::gibt_differenzbesteuerte() ) {
			echo '<tr><th scope="row">' . esc_html__( 'Differenzbesteuerung', 'saldofest' ) . '</th><td>';
			echo '<label><input type="checkbox" name="inv_differenz_verzicht" value="1"' . checked( true, $verzicht, false ) . ' /> ';
			echo esc_html__( 'Ich verzichte auf die Differenzbesteuerung, wo mein Shop Umsatzsteuer ausweist.', 'saldofest' ) . '</label>';
			echo '<p class="description">' . esc_html__( 'Weist Ihr Shop auf einen differenzbesteuerten Artikel Umsatzsteuer aus, ist das ein Verzicht auf die Differenzbesteuerung: Es gilt die Regelbesteuerung auf den vollen Preis (§ 25a Abs. 8 UStG). Ohne diesen Haken stellt Saldofest für solche Bestellungen keine Rechnung aus und sagt warum. Klären Sie den Verzicht mit Ihrer Kanzlei.', 'saldofest' ) . '</p></td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html( Rechnungsfelder::label( 'vat_checkout_field' ) ) . '</th><td>';
		$vat_field = array_key_exists( 'inv_vat_checkout_field', $values )
			? (bool) $values['inv_vat_checkout_field']
			: false !== ( $invoice['format']['vat_checkout_field'] ?? true );
		echo '<label><input type="checkbox" name="inv_vat_checkout_field" value="1"' . checked( true, $vat_field, false ) . ' /> ';
		echo esc_html__( 'Feld „USt-IdNr.“ für Firmenkunden in Ihrer Kasse anzeigen', 'saldofest' ) . '</label>';
		// Befund B-05 (Gang 5): Hier stand „Prüfregel R8". Der Regel-Kode lebt
		// in der Datenstruktur der Pruefliste und wird auf KEINEM Bildschirm
		// gedruckt - nicht im Begleitblatt, nicht im Ereignisprotokoll. Wer
		// ihn suchte, suchte vergebens; genannt wird jetzt die Wirkung, die
		// der Haendler wirklich sieht. Anders die Kennungen der europaeischen
		// Norm - BR-DE-2, BR-CO-09 -, die ein Empfaenger im
		// Ablehnungsschreiben zitiert: die bleiben.
		// Paket 4 (LGP-0232-018): Hier fehlte der Satz, dass Saldofest sein Feld ausblendet, wenn ein anderes Plugin eins
		// mitbringt - im Assistenten stand er.
		echo '<p class="description">' . esc_html( Rechnungsfelder::hinweis( 'vat_checkout_field' ) ) . '</p>';
		// Paket 4 (LGP-5055-002): und wessen Feld gerade gilt.
		$sf_fremdes_feld = Rechnungsfelder::fremdes_ust_feld_satz( \Saldofest\Invoice\OrderInvoiceData::ust_id_plugins() );
		if ( '' !== $sf_fremdes_feld ) {
			echo '<p class="description"><strong>' . esc_html( $sf_fremdes_feld ) . '</strong></p>';
		}
		// Paket 4 (LGP-0220-002): und dass die Block-Kasse unter WooCommerce 8.9 keine Felder bekommt.
		InvoiceAssistant::blockkasse_hinweis();
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Versand', 'saldofest' ) . '</th><td>';
		$attach = array_key_exists( 'inv_attach_email', $values )
			? (bool) $values['inv_attach_email']
			: (bool) $invoice['delivery']['attach_to_order_email'];
		echo '<label><input type="checkbox" name="inv_attach_email" value="1" aria-describedby="sf-inv-versand-hinweis"' . checked( true, $attach, false ) . ' /> ' . esc_html__( 'Rechnung der Bestellbestätigungs-Mail anhängen', 'saldofest' ) . '</label>';
		// P-9-046 / P-9-055: was mit und was ohne den Haken geschieht - derselbe Satz wie im Assistenten.
		echo '<p class="description" id="sf-inv-versand-hinweis">' . esc_html( SettingsRows::versand_hinweis() ) . '</p></td></tr>';
		echo '</table>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Rechnungsangaben speichern', 'saldofest' ) . '</button></p>';
		FormRender::submit_guard( __( 'Wird gespeichert …', 'saldofest' ) );
		echo '</form>';
	}

	/**
	 * Das Logo auf der Rechnung (Paket 4, LGP-0295-010): das heutige als Vorschau, ein Feld fuer ein neues, und
	 * „entfernen“.
	 *
	 * Die Vorschau steht als `data:`-Adresse im Formular: Die Datei liegt in der gesperrten Ablage und hat keine Adresse,
	 * und sie ist nach dem Hochladen hoechstens 800 x 400 Pixel klein.
	 *
	 * @param string                $name        Field name.
	 * @param string                $gespeichert Der gespeicherte Weg, oder ''.
	 * @param array<string, string> $errors      Findings per field.
	 */
	private static function logo_row( string $name, string $gespeichert, array $errors ): void {
		$id = 'sf-' . $name;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Logo auf der Rechnung', 'saldofest' ) . '</label></th><td>';
		$weg = \Saldofest\Invoice\Logo::datei( $gespeichert );
		if ( null !== $weg ) {
			$bytes = (string) file_get_contents( $weg ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file under uploads/saldofest, checked by Logo::datei().
			echo '<p><img src="data:image/png;base64,' . esc_attr( base64_encode( $bytes ) ) . '" alt="' . esc_attr__( 'Ihr Logo, wie es auf der Rechnung steht', 'saldofest' ) . '" style="max-width:240px;max-height:80px;border:1px solid #dcdcde;padding:4px;background:#fff" /></p>'; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the preview of an image file, not obfuscation.
			echo '<p><label><input type="checkbox" name="' . esc_attr( $name . '_entfernen' ) . '" value="1" /> ' . esc_html__( 'Logo entfernen', 'saldofest' ) . '</label></p>';
		}
		echo '<input type="file" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" accept="image/png,image/jpeg,image/gif,image/webp"';
		FormRender::attrs_drucken( $errors, $name, $id, $id . '-hint' );
		echo ' />';
		FormRender::message( $errors, $name, $id );
		echo '<p class="description" id="' . esc_attr( $id . '-hint' ) . '">' . esc_html__( 'PNG, JPEG, GIF oder WebP. Das Logo steht oben rechts auf jeder neuen Rechnung, höchstens 6 × 2 cm groß; Saldofest verkleinert es dafür und speichert eine eigene Kopie. Ausgestellte Rechnungen behalten ihr Logo.', 'saldofest' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * One invoice-section text row - Beschriftung und Hinweis aus `Rechnungsfelder`, wie im Assistenten (Paket 4,
	 * LGP-0232-018).
	 *
	 * @param string                $name   Field name (`inv_` plus der Schluessel aus `Rechnungsfelder`).
	 * @param string                $value  Current value.
	 * @param array<string, string> $errors Findings per field.
	 * @param string                $zusatz Ein Satz nur fuer diesen Bildschirm, oder leer.
	 */
	private static function inv_text_row( string $name, string $value, array $errors = array(), string $zusatz = '' ): void {
		$id      = 'sf-' . $name;
		$feld    = substr( $name, 4 );
		$hinweis = trim( Rechnungsfelder::hinweis( $feld ) . ' ' . $zusatz );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( Rechnungsfelder::label( $feld ) ) . '</label></th><td>';
		echo '<input';
		Rechnungsfelder::eingabe_drucken( $feld );
		echo ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" class="regular-text" value="' . esc_attr( $value ) . '"';
		FormRender::attrs_drucken( $errors, $name, $id, '' !== $hinweis ? $id . '-hint' : '' );
		echo ' />';
		FormRender::message( $errors, $name, $id );
		if ( '' !== $hinweis ) {
			echo '<p class="description" id="' . esc_attr( $id . '-hint' ) . '">' . esc_html( $hinweis ) . '</p>';
		}
		echo '</td></tr>';
	}
}
