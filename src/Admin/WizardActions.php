<?php
/**
 * Wizard and settings form handlers (validation per Blaupause 3.4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Export\CompanionSheet;
use Saldofest\Checks\FieldRules;
use Saldofest\Admin\SettingsRows;
use Saldofest\Plugin;
use Saldofest\Prefill;
use Saldofest\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin-post handlers for wizard steps and the settings form.
 *
 * Befund I-1: validation COLLECTS. Every field is checked, every finding is
 * reported, and the submitted values survive the redirect in a draft
 * (FormState) so the form comes back filled in. The old code threw on the
 * first bad value and rebuilt the form from the stored settings - one typo
 * in one of twenty fields discarded the other nineteen.
 *
 * Nothing is saved while a finding stands: a half-saved account mapping is
 * worse than a rejected form (Verfassung: Datenkorrektheit vor Bequemlichkeit).
 */
final class WizardActions {

	/**
	 * Form-level findings (not attached to a single input) live under this
	 * key in the error map.
	 */
	public const FORM_ERROR = '_form';

	/**
	 * Hook the admin-post handlers.
	 */
	public static function register(): void {
		// BEFUND B-C4 (Gang 2): HIER STAND 'einstellungen' ALS RUECKFALLFLAECHE.
		// Der Einstellungs-Reiter zeigt waehrend einer laufenden Einrichtung gar
		// kein Formular, sondern nur den Hinweis, dass es die Einstellungen
		// spaeter gibt (SettingsPage::render). Nach einem technischen Fehler
		// stand der Haendler damit auf einer fremden Seite und wusste nicht, wo
		// sein Schritt geblieben ist. Der Assistent lebt unter 'export'.
		// An expired page keeps nothing of what it sent: its token failed (`Guard::abgelaufen_ziel()`).
		Guard::post( 'saldofest_wizard_save', array( self::class, 'save_step' ), 'export' );
		Guard::post( 'saldofest_settings_save', array( self::class, 'save_settings' ), 'einstellungen' );
		// Paket 3 (LGP-0228-018): die Zuordnung als Blatt fuer die Kanzlei, aus Schritt 5 und den Einstellungen.
		Zuordnungsblatt::register();
	}

	/**
	 * The fields of the wizard and of the settings form that are no account fields.
	 *
	 * @var array<int, string>
	 */
	private const FELDER = array(
		'sf_ziel',
		'sf_kontenstand',
		'sf_wertestand',
		'sf_zurueck',
		'consultant_number',
		'client_number',
		'account_length',
		'skr',
		'sf_skr_confirm',
		'sf_length_confirm',
		'revenue_rate',
		'revenue_account',
		'revenue_refund_account',
		'payment_gateway',
		'payment_title',
		'payment_account',
		'lock_flag',
		'sf_images_upload',
		'sf_images_upload_confirm',
		'sf_remove_data_on_uninstall',
	);

	/**
	 * Every field the wizard and the settings form may send.
	 *
	 * The two handlers read exactly these from the request, each by its name, after the nonce and the capability
	 * check, unslashed and sanitised as text. The readers below work on that selection and never see the request
	 * itself. A field that is missing here does not reach a reader, so a test holds the list against every field
	 * the pages draw and against every key the readers ask for.
	 *
	 * @return array<int, string>
	 */
	public static function feldnamen(): array {
		return array_values( array_unique( array_merge( self::FELDER, self::zero_rate_fields(), array( 'transit_account', 'fee_account' ), Prefill::account_keys() ) ) );
	}

	/**
	 * Wohin der Haendler nach diesem Schritt will.
	 *
	 * BEFUND B-C1 (Gang 2): „Zurueck“ und die Spruenge der Schrittleiste waren
	 * GET-Links IM Formular. Ein Klick schickte nichts ab - alles, was auf dem
	 * Schritt stand, war weg, ohne Warnung. Jetzt ist jeder Weg ein Absenden,
	 * und das Ziel reist als `sf_ziel` mit.
	 *
	 * Die Rechnung steht hier und nicht in `save_step()`, damit sie ohne
	 * WordPress pruefbar ist. Die gefaehrlichste Lage ist die letzte:
	 * `save_step()` beendete die Einrichtung an `5 === $step`, ohne die
	 * Richtung anzusehen - ein Zurueck-Knopf auf der Zusammenfassung haette
	 * damit abgeschlossen statt zurueckgeblaettert. Deshalb entscheidet ab
	 * hier das ZIEL: Nur `> 5` schliesst ab.
	 *
	 * @param int                  $step Der Schritt, der abgeschickt wurde.
	 * @param array<string, mixed> $post Die gelesenen Felder des Formulars (`feldnamen()`).
	 * @return int Ziel-Schritt; groesser als 5 heisst „Einrichtung fertig“.
	 */
	public static function ziel_schritt( int $step, array $post ): int {
		if ( ! isset( $post['sf_ziel'] ) ) {
			return $step + 1;
		}
		// Ohne WordPress gerechnet, damit diese Regel ohne WordPress pruefbar
		// bleibt. Ein gebasteltes POST darf nicht ueber das Ende
		// hinausspringen; nach unten faengt WizardPage::render() ohnehin bei 1
		// an, und weiter als bis zum naechsten offenen Schritt kommt niemand.
		$ziel = is_scalar( $post['sf_ziel'] ) ? (int) $post['sf_ziel'] : 0;
		return max( 1, min( $ziel, 5 ) );
	}

	/**
	 * Persist one wizard step and advance (or finish after step 5).
	 */
	public static function save_step(): void {
		$step = isset( $_POST['step'] ) ? absint( $_POST['step'] ) : 0;
		check_admin_referer( 'saldofest_wizard_step_' . $step );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'assistent' );
		}
		// Paket 3 (LGP-0416-014): Ist die Einrichtung abgeschlossen, kommt eine Seite des Assistenten nur noch aus einem
		// aelteren Tab oder dem Verlauf. Bis dahin speicherte sie ihre Werte ueber die von heute und setzte „fertig“ (-1)
		// mit `max()` auf ihren Schritt zurueck - der Export-Reiter zeigte wieder den Assistenten. Jetzt bleibt alles, wie es
		// ist, und die Einstellungen sagen, warum.
		if ( Settings::wizard_done() ) {
			wp_safe_redirect( AdminPage::url( 'export', array( 'sf_einrichtung_fertig' => '1' ) ) );
			exit;
		}

		// Only the fields of this form are read, each by its name, unslashed and sanitised as text.
		$post = array();
		foreach ( self::feldnamen() as $feld ) {
			if ( isset( $_POST[ $feld ] ) ) {
				$post[ $feld ] = map_deep( wp_unslash( $_POST[ $feld ] ), 'sanitize_text_field' );
			}
		}

		$settings = Settings::all();
		$patch    = array();
		$values   = array();
		$errors   = array();

		switch ( $step ) {
			case 1:
				self::read_kanzleidaten( $post, $patch, $values, $errors );
				// The length is picked here; steps 3 and 4 propose against it.
				// Revisiting step 1 later must not strand the accounts. This
				// form posts no accounts at all, so a change of the length is
				// always a pure one.
				$patch = self::apply_length_change( $post, $settings, $patch, true, $errors );
				break;
			case 2:
				$patch['skr']  = self::read_skr( $post );
				$values['skr'] = $patch['skr'];
				// Befund 6-2: the wizard used to change the chart here and let
				// steps 3 and 4 stamp the OLD accounts as belonging to the NEW
				// one - the file then announced SKR04 and booked SKR03
				// accounts, and R9 could not see it because it compares the
				// stamp. One act, one lock: the same switch the settings form
				// uses. Nothing to carry yet (first pass) makes it free.
				$patch = self::apply_skr_switch( $post, $settings, $patch, $errors );
				break;
			case 3:
			case 4:
				// Paket 3 (LGP-0228-029): Eine Seite, die vor einem Wechsel von
				// Kontenrahmen oder Sachkontenlaenge gezeichnet wurde - per
				// Zurueck-Knopf oder aus einem zweiten Fenster wieder
				// abgeschickt -, traegt die Konten des alten Standes. Sie
				// speichert nichts.
				if ( self::seite_veraltet( $post, $settings ) ) {
					FormState::remember( 'wizard-' . $step, array(), array( self::FORM_ERROR => self::veraltet_satz( $settings ) ), self::stand_der_konten( $settings ) );
					wp_safe_redirect(
						AdminPage::url(
							'export',
							array(
								'step'       => $step,
								'sf_invalid' => '1',
							)
						)
					);
					exit;
				}
				if ( 3 === $step ) {
					self::read_revenue( $post, (int) $settings['account_length'], $patch, $values, $errors );
				} else {
					self::read_payments( $post, (int) $settings['account_length'], $patch, $values, $errors );
				}
				self::kollisionen_am_feld( $settings, $patch, $errors );
				// Befund 6-2: this used to stamp $settings['skr'] onto the
				// accounts - and $settings carries the chart chosen in step 2,
				// while these two forms render and post back the accounts of
				// the OLD one. The stamp therefore forged the very fact R9
				// compares. Step 2 owns the stamp now, because it is the only
				// step that knows whether the accounts were carried along.
				break;
			case 5:
				break;
		}

		$ziel = self::ziel_schritt( $step, $post );

		if ( array() !== $errors ) {
			/*
			 * BEFUND B-C1, zweite Haelfte: Ein Befund darf den Haendler nicht
			 * EINSPERREN. Wer auf Schritt 4 einen Tippfehler hat und in
			 * Schritt 2 nachsehen will, welchen Kontenrahmen er gewaehlt hat,
			 * kommt sonst nirgendwo hin. Gespeichert wird trotzdem nichts -
			 * der Entwurf bleibt liegen, und der Schritt zeigt beim
			 * Wiederkommen genau das, was eingetippt war, samt Befund.
			 */
			// Paket 3 (LGP-0228-001): mit dem Stand, zu dem diese Konten gehoeren.
			FormState::remember( 'wizard-' . $step, $values, $errors, self::stand_der_konten( $settings ) );
			if ( $ziel > $step ) {
				$zurueck = array(
					'step'       => $step,
					'sf_invalid' => '1',
				);
				wp_safe_redirect( AdminPage::url( 'export', $zurueck ) );
				exit;
			}
			wp_safe_redirect( AdminPage::url( 'export', array( 'step' => $ziel ) ) );
			exit;
		}

		if ( array() !== $patch ) {
			Settings::update( $patch );
			// Paket 3 ([797] 8): auch die Einrichtung ist eine Aenderung - mit Benutzer, altem und neuem Wert.
			self::protokolliere( $settings, Settings::all() );
		}
		// Gespeichert heisst: der Entwurf dieses Schrittes ist Geschichte.
		FormState::forget( 'wizard-' . $step );

		Settings::set_wizard_step( max( Settings::wizard_step(), $step ) );

		if ( $ziel > 5 ) {
			Settings::set_wizard_step( -1 );
			// Straight into the export tab with the previous month preselected (J4).
			wp_safe_redirect( AdminPage::url( 'export', array( 'sf_wizard' => 'done' ) ) );
			exit;
		}

		wp_safe_redirect( AdminPage::url( 'export', array( 'step' => $ziel ) ) );
		exit;
	}

	/**
	 * Persist the settings-tab form (all wizard fields plus export options).
	 */
	public static function save_settings(): void {
		check_admin_referer( 'saldofest_settings_save' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'einstellungen_speichern' );
		}

		// Only the fields of this form are read, each by its name, unslashed and sanitised as text.
		$post = array();
		foreach ( self::feldnamen() as $feld ) {
			if ( isset( $_POST[ $feld ] ) ) {
				$post[ $feld ] = map_deep( wp_unslash( $_POST[ $feld ] ), 'sanitize_text_field' );
			}
		}

		$current = Settings::all();
		// The month whose checklist the merchant came from travels along, so the page can lead back to it.
		$zurueck  = SettingsPage::zurueck_monat( $post['sf_zurueck'] ?? '' );
		$rueckweg = '' === $zurueck ? array() : array( 'sf_zurueck' => $zurueck );

		/*
		 * Paket 3 (LGP-0228-029): DASSELBE FORMULAR ZWEIMAL ABGESCHICKT DREHTE
		 * EINEN BESTAETIGTEN KONTENRAHMENWECHSEL STILL ZURUECK.
		 *
		 * Das erste Absenden stellte SKR03 auf SKR04 um, mit Haekchen, und
		 * setzte die Konten um. Das zweite - ein Doppelklick, der Zurueck-
		 * Knopf, ein zweites Fenster - trug dieselben Felder: SKR04 und die
		 * SKR03-Konten der Seite von vorher. Der Stempel stand jetzt auf SKR04,
		 * also verlangte `apply_skr_switch()` kein Haekchen mehr, und gespeichert
		 * wurde der Mischstand, den A-5 unerreichbar machen sollte. Die Seite
		 * traegt deshalb den Stand ihrer Konten mit; weicht er vom
		 * gespeicherten ab, wird nichts gespeichert.
		 */
		if ( self::seite_veraltet( $post, $current ) ) {
			self::reject( 'settings', array(), array( self::FORM_ERROR => self::veraltet_satz( $current ) ), 'einstellungen', self::stand_des_entwurfs( $current ), $rueckweg );
		}
		// Paket 3 (LGP-0421-015): und bei gleichem Kontenstand die Werte selbst. Eine Seite ohne den Stand (aus der Zeit
		// davor) speichert wie bisher.
		if ( self::werte_veraltet( $post, $current ) ) {
			self::reject( 'settings', array(), array( self::FORM_ERROR => self::geaendert_satz() ), 'einstellungen', self::stand_des_entwurfs( $current ), $rueckweg );
		}

		$gelesen   = self::lies_einstellungen( $post, $current );
		$patch     = $gelesen['patch'];
		$values    = $gelesen['values'];
		$errors    = $gelesen['errors'];
		$migrating = $gelesen['migrating'];

		// Befund A-5: applied LAST, because it has to overwrite the account
		// fields that the form posted with their old values.
		$patch = self::apply_skr_switch( $post, $current, $patch, $errors );
		$patch = self::apply_length_change( $post, $current, $patch, $migrating, $errors );
		self::kollisionen_am_feld( $current, $patch, $errors );

		if ( array() !== $errors ) {
			self::reject( 'settings', $values, $errors, 'einstellungen', self::stand_des_entwurfs( $current ), $rueckweg );
		}

		Settings::update( $patch );
		self::protokolliere( $current, Settings::all() );
		FormState::forget( 'settings' );
		// Paket 3 ([821], LGP-5150-010): Die zwei Schalter mit Wirkung nach aussen bekommen ihren eigenen Satz - „Wirkt auf
		// künftige Exporte“ stimmte fuer keinen von beiden.
		wp_safe_redirect( AdminPage::url( 'einstellungen', array( 'sf_saved' => self::gespeichert_als( $current, $patch ) ) + $rueckweg ) );
		exit;
	}

	/**
	 * What the settings form posted, read the way a save reads it: the patch it would store, the values the form
	 * shows again, the findings per field, and whether the submission is a pure change of the account length.
	 *
	 * A submission that a finding refuses comes back as a draft, and the draft holds what saving would have read: an
	 * unticked box as unticked, a switch under its own key, and for an account without the right to change them the
	 * stored binding switches. A page that was open too long is not read at all.
	 *
	 * @param array<string, mixed> $post    The fields the handler read (`feldnamen()`), unslashed and sanitised as text.
	 * @param array<string, mixed> $current Stored settings.
	 * @return array{patch: array<string, mixed>, values: array<string, mixed>, errors: array<string, string>, migrating: bool}
	 */
	private static function lies_einstellungen( array $post, array $current ): array {
		$patch  = array();
		$values = array();
		$errors = array();
		self::read_kanzleidaten( $post, $patch, $values, $errors );
		$patch['skr']  = self::read_skr( $post );
		$values['skr'] = $patch['skr'];
		// Befund I-2: the accounts used to be checked against the length that
		// was stored BEFORE this submission, so the form said "Gespeichert."
		// and R4 blocked every export afterwards. Checked against the length
		// being saved - unless this submission is nothing but a length change,
		// in which case the accounts on screen still carry the old one and the
		// confirmation below moves them.
		$old_length = (int) $current['account_length'];
		$new_length = (int) $patch['account_length'];
		$migrating  = $new_length !== $old_length && self::posted_accounts_all_at( $post, $old_length );
		$check      = $migrating ? $old_length : $new_length;
		self::read_revenue( $post, $check, $patch, $values, $errors );
		self::read_payments( $post, $check, $patch, $values, $errors );
		$patch = array_merge(
			$patch,
			self::read_export_options( $post ),
			// 4.12: explicit consent, default off.
			//
			// Befund P-3-004: Hier stand „the confirmation modal runs
			// client-side before the checkbox can be set" - und genau so war
			// es: Der Satz, der erklaert, WAS freigegeben wird (Namen,
			// Anschriften, gekaufte Positionen, E-Mail-Adressen und
			// Umsatzsteuer-Identifikationsnummern der Kundschaft des
			// Haendlers), lebte ausschliesslich in einem `window.confirm()`.
			// Ohne JavaScript sah ihn niemand, und diese Zeile nahm den
			// Schalter trotzdem an. Eine Einwilligung, die an einem Skript
			// haengt, ist keine.
			self::read_images_consent( $post, $current, $errors ),
			// 7.7 (H-4): what the uninstall routine may remove. Default off.
			array( 'remove_data_on_uninstall' => isset( $post['sf_remove_data_on_uninstall'] ) )
		);

		/*
		 * Paket 3 ([797] 8, LGP-0228-019): Festschreibung und Löschschalter
		 * ändert nur, wer das Unternehmen bindet - `manage_options`, dieselbe
		 * Tür wie „Rechnungsstellung aktiv“ und die Verbindung (B-9). Bis dahin
		 * konnte ein Shop-Manager den Löschschalter setzen, und beim nächsten
		 * Entfernen durch einen Administrator waren Kontenzuordnung und
		 * Rechnungseinstellungen weg. Die Seite zeigt beide Felder einem
		 * Shop-Manager gesperrt; der Server nimmt sie von ihm nicht an.
		 */
		if ( ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			unset( $patch['lock_flag'] );
			$patch['remove_data_on_uninstall'] = true === ( $current['remove_data_on_uninstall'] ?? false );
			// Paket 3 ([821], LGP-6005-015): und die Freigabe der Rechnungsbilder - sie gibt Daten der Kundschaft an einen
			// Auftragsverarbeiter. Der Shop-Manager sieht den Schalter gesperrt; was er schickt, zaehlt nicht.
			$patch['outgoing_images_upload'] = true === ( $current['outgoing_images_upload'] ?? false );
			unset( $errors['images_upload'] );
		}
		$values['lock_flag'] = (string) ( $patch['lock_flag'] ?? $current['lock_flag'] );
		// Paket 3 ([821], LGP-5150-002): Lehnt der Server das Einschalten ab, bleibt der Schalter so, wie der Haendler ihn
		// gesetzt hat - angehakt, mit offenem Kasten und dem Satz darin. Bis dahin kam er ausgeschaltet zurueck, und der
		// Kasten, der erklaert, was fehlt, war unsichtbar.
		$values['outgoing_images_upload']   = isset( $errors['images_upload'] ) ? true : $patch['outgoing_images_upload'];
		$values['remove_data_on_uninstall'] = $patch['remove_data_on_uninstall'];
		return array(
			'patch'     => $patch,
			'values'    => $values,
			'errors'    => $errors,
			'migrating' => $migrating,
		);
	}

	/**
	 * Whether a settings page shows other values than the stored ones. A page without the field - drawn before it
	 * existed - is not stale; the field is missing, it does not lie.
	 *
	 * @param array<string, mixed> $post     The fields the handler read (`feldnamen()`).
	 * @param array<string, mixed> $settings Stored settings.
	 */
	private static function werte_veraltet( array $post, array $settings ): bool {
		$gesendet = isset( $post['sf_wertestand'] ) && is_scalar( $post['sf_wertestand'] ) ? trim( sanitize_text_field( (string) $post['sf_wertestand'] ) ) : '';
		return '' !== $gesendet && ! hash_equals( self::stand_der_werte( $settings ), $gesendet );
	}

	/**
	 * The sentence for a settings page that someone else's save overtook.
	 */
	private static function geaendert_satz(): string {
		return __( 'Die Einstellungen wurden inzwischen geändert — in einem anderen Fenster oder von einem anderen Verwalter. Gespeichert wurde nichts, damit diese Änderung nicht verloren geht. Die Seite zeigt jetzt den aktuellen Stand; tragen Sie Ihre Änderung dort erneut ein.', 'saldofest' );
	}

	/**
	 * Welche Meldung nach dem Speichern steht (Paket 3, [821]; LGP-5150-010): `bilder_an`, `bilder_aus`, `entfernen_an`
	 * oder `1` - die gewoehnliche. Rein, damit eine Probe sie liest.
	 *
	 * Die Seite sagte nach jeder Aenderung „Gespeichert. Wirkt auf künftige Exporte“ - auch nachdem die Freigabe der
	 * Rechnungsbilder alle bereits ausgestellten Rechnungen der letzten Monate zur Uebertragung angestossen hatte, und
	 * nach einem Widerruf, der erst mit der Bestaetigung der App wirkt.
	 *
	 * @param array<string, mixed> $vorher Der gespeicherte Stand vor dem Speichern.
	 * @param array<string, mixed> $patch  Was gespeichert wurde.
	 */
	public static function gespeichert_als( array $vorher, array $patch ): string {
		$bilder_vorher = true === ( $vorher['outgoing_images_upload'] ?? false );
		$bilder_jetzt  = true === ( $patch['outgoing_images_upload'] ?? $bilder_vorher );
		if ( $bilder_jetzt && ! $bilder_vorher ) {
			return 'bilder_an';
		}
		if ( $bilder_vorher && ! $bilder_jetzt ) {
			return 'bilder_aus';
		}
		if ( true === ( $patch['remove_data_on_uninstall'] ?? false ) && true !== ( $vorher['remove_data_on_uninstall'] ?? false ) ) {
			return 'entfernen_an';
		}
		return '1';
	}

	/**
	 * Was sich an Kanzleidaten, Kontenrahmen, Konten und Export-Schaltern
	 * geändert hat, mit Benutzer, altem und neuem Wert ins Ereignisprotokoll
	 * (Paket 3, [797] 8, LGP-0228-019 mit LGP-0426-005).
	 *
	 * Kanzleidaten und Konten bleiben beim Shop-Manager - eine eigene Rolle
	 * dafür kennt WooCommerce nicht. Dafür hält das Protokoll fest, wer was
	 * geändert hat: die Benutzerkennung, nie ein Name; Kundendaten stehen in
	 * keinem dieser Werte.
	 *
	 * @param array<string, mixed> $vorher  Einstellungen vor dem Speichern.
	 * @param array<string, mixed> $nachher Einstellungen danach.
	 */
	private static function protokolliere( array $vorher, array $nachher ): void {
		// Durchsicht Paket 3 (17.10.2026): dieselbe Liste wie das Formular - die eigene kannte die Freigabe der
		// Rechnungsbilder nicht, und die gibt Daten der Kundschaft an einen Auftragsverarbeiter.
		$schluessel  = array_merge( self::FORMULARWERTE, Prefill::account_keys() );
		$aenderungen = array();
		foreach ( $schluessel as $key ) {
			$alt = $vorher[ $key ] ?? null;
			$neu = $nachher[ $key ] ?? null;
			if ( wp_json_encode( $alt ) !== wp_json_encode( $neu ) ) {
				$aenderungen[ $key ] = array(
					'alt' => $alt,
					'neu' => $neu,
				);
			}
		}
		if ( array() === $aenderungen ) {
			return;
		}
		\Saldofest\Log::info(
			'settings_changed',
			'Settings changed: ' . implode( ', ', array_keys( $aenderungen ) ),
			array(
				'user'        => get_current_user_id(),
				'changed'     => array_keys( $aenderungen ),
				'aenderungen' => $aenderungen,
			)
		);
	}

	/**
	 * Keep the submission, then send the browser back to the form.
	 *
	 * @param string                $form   Draft id (FormState).
	 * @param array<string, mixed>  $values Submitted values for redisplay.
	 * @param array<string, string> $errors Field key => German message.
	 * @param string                $tab    Target tab.
	 * @param string                $stand  Stand der Konten, zu dem die Werte gehoeren (LGP-0228-001).
	 * @param array<string, string> $args   Weitere Abfragewerte - der Rueckweg zur Pruefliste (LGP-0222-021).
	 */
	private static function reject( string $form, array $values, array $errors, string $tab, string $stand, array $args = array() ): void {
		FormState::remember( $form, $values, $errors, $stand );
		wp_safe_redirect( AdminPage::url( $tab, array( 'sf_invalid' => '1' ) + $args ) );
		exit;
	}

	/**
	 * R10 am Feld statt im naechsten Export (Paket 3, LGP-0228-010).
	 *
	 * Zahlart = Erloeskonto, PayPal = Geldtransit: Die Seite sagte
	 * „Gespeichert“, und erst die Pruefliste des naechsten Monats hielt mit R10
	 * an - mit einem Link auf genau diese Seite. Die Regel lag die ganze Zeit
	 * als reine Funktion bereit (`AccountRoles::collisions()`). Jetzt steht
	 * derselbe Satz wie in R10 an dem Feld dieser Uebermittlung, das die Nummer
	 * traegt; eine Kollision zwischen Werten, die diese Seite gar nicht
	 * schickt, laesst sie in Ruhe - die meldet die Pruefliste.
	 *
	 * @param array<string, mixed>  $current Gespeicherte Einstellungen.
	 * @param array<string, mixed>  $patch   Was diese Uebermittlung speichern wuerde.
	 * @param array<string, string> $errors  Befunde, ergaenzt.
	 */
	private static function kollisionen_am_feld( array $current, array $patch, array &$errors ): void {
		$wirksam     = array_replace( $current, $patch );
		$kollisionen = \Saldofest\Checks\AccountRoles::collisions( $wirksam );
		$saetze      = \Saldofest\Checks\Checklist::kollisionsbefunde( $wirksam, '' );
		$einzeln     = array(
			'transit' => 'transit_account',
			'fee'     => 'fee_account',
			'voucher' => 'voucher_account',
		);
		foreach ( $kollisionen as $n => $kollision ) {
			$konto  = (int) $kollision['account'];
			$felder = array();
			foreach ( (array) ( $patch['payment_accounts'] ?? array() ) as $i => $row ) {
				$felder[ 'payment_account.' . $i ] = $row['account'] ?? null;
			}
			if ( 'revenue' === $kollision['other'] ) {
				foreach ( (array) ( $patch['revenue_accounts'] ?? array() ) as $i => $row ) {
					$felder[ 'revenue_account.' . $i ] = $row['account'] ?? null;
					// Paket 3 (LGP-5158-002, [829]): das Erloesschmaelerungskonto steht der Zahlart ebenso gegenueber.
					$felder[ 'revenue_refund_account.' . $i ] = $row['refund_account'] ?? null;
				}
				foreach ( self::zero_rate_fields() as $feld ) {
					if ( array_key_exists( $feld, $patch ) && 'voucher_account' !== $feld ) {
						$felder[ $feld ] = $patch[ $feld ];
					}
				}
			}
			if ( isset( $einzeln[ $kollision['other'] ] ) && array_key_exists( $einzeln[ $kollision['other'] ], $patch ) ) {
				$felder[ $einzeln[ $kollision['other'] ] ] = $patch[ $einzeln[ $kollision['other'] ] ];
			}
			foreach ( $felder as $feld => $wert ) {
				if ( null !== $wert && (int) $wert === $konto && ! isset( $errors[ $feld ] ) ) {
					$errors[ $feld ] = (string) ( $saetze[ $n ]['text'] ?? '' );
					break;
				}
			}
		}
		// R28 (Paket 3, [819]): zwei Erloesrollen auf einem Konto - an dem Feld dieser Uebermittlung, das die Nummer traegt.
		$erloes = \Saldofest\Checks\Checklist::erloeskollisionsbefunde( $wirksam, '' );
		foreach ( \Saldofest\Checks\AccountRoles::erloeskollisionen( $wirksam ) as $n => $kollision ) {
			foreach ( array_reverse( $kollision['felder'] ) as $pfad ) {
				$teile = explode( '.', $pfad );
				$im    = 'revenue_accounts' === $teile[0]
					? isset( $patch['revenue_accounts'][ (int) ( $teile[1] ?? -1 ) ] )
					: array_key_exists( $pfad, $patch );
				// Paket 3 (LGP-5158-002, [829]): `revenue_accounts.N.refund_account` steht im Feld der Erstattungen.
				$feld = 'revenue_accounts' === $teile[0]
					? ( 'refund_account' === ( $teile[2] ?? '' ) ? 'revenue_refund_account.' : 'revenue_account.' ) . ( $teile[1] ?? '0' )
					: $pfad;
				if ( $im && ! isset( $errors[ $feld ] ) ) {
					$errors[ $feld ] = (string) ( $erloes[ $n ]['text'] ?? '' );
					break;
				}
			}
		}
	}

	/**
	 * Der Stand, zu dem die Konten einer Seite gehoeren: der Kontenrahmen, fuer
	 * den sie bestaetigt wurden, und die Sachkontenlaenge (Paket 3,
	 * LGP-0228-001, LGP-0228-029).
	 *
	 * Beides aendert jede Kontonummer auf der Seite - ein Wechsel setzt die
	 * gespeicherten Konten um (`apply_skr_switch()`, `apply_length_change()`),
	 * aber nicht die, die schon in einem Browserfenster oder einem Entwurf
	 * stehen. Deshalb tragen Seite und Entwurf diesen Stand mit, und wer ihn
	 * vergleicht, erkennt die Konten von vorher.
	 *
	 * @param array<string, mixed> $settings Gespeicherte Einstellungen.
	 */
	public static function stand_der_konten( array $settings ): string {
		$skr = 'skr04' === (string) ( $settings['accounts_skr'] ?? $settings['skr'] ?? 'skr03' ) ? 'skr04' : 'skr03';
		return $skr . '|' . (int) ( $settings['account_length'] ?? 4 );
	}

	/**
	 * Die Werte, die das Einstellungsformular zeigt und speichert (Paket 3, LGP-0421-015).
	 *
	 * @var array<int, string>
	 */
	private const FORMULARWERTE = array( 'consultant_number', 'client_number', 'account_length', 'skr', 'accounts_skr', 'revenue_accounts', 'payment_accounts', 'lock_flag', 'remove_data_on_uninstall', 'outgoing_images_upload' );

	/**
	 * Der Stand der Werte einer Einstellungsseite: ein Abdruck dessen, was sie zeigt (Paket 3, LGP-0421-015).
	 *
	 * Der Stand der Konten (`stand_der_konten()`) faengt nur einen Wechsel von Kontenrahmen oder Laenge. Bei gleichem
	 * Rahmen ueberschrieb ein aelteres Fenster - ein zweiter Tab, ein zweiter Verwalter - still alles, was inzwischen
	 * gespeichert wurde: Konten, Berater- und Mandantennummer, Festschreibung, den Loeschschalter und die Freigabe der
	 * Rechnungsbilder. Gezaehlt werden nur die Werte des Formulars, damit ein Hintergrundlauf, der etwas anderes
	 * schreibt, kein Fenster entwertet.
	 *
	 * @param array<string, mixed> $settings Gespeicherte Einstellungen.
	 */
	public static function stand_der_werte( array $settings ): string {
		$werte = array();
		foreach ( array_merge( self::FORMULARWERTE, Prefill::account_keys() ) as $schluessel ) {
			$werte[ $schluessel ] = $settings[ $schluessel ] ?? null;
		}
		ksort( $werte );
		return substr( hash( 'sha256', (string) wp_json_encode( $werte ) ), 0, 16 );
	}

	/**
	 * Der Stand, zu dem ein Entwurf der Einstellungsseite gehoert: Konten und Werte.
	 *
	 * Bis hierher merkte sich der Entwurf nur den Stand der Konten. Speicherte in seinen 15 Minuten ein anderer Verwalter
	 * etwas bei gleichem Kontenrahmen (ein Gebuehrenkonto), kam der Entwurf beim Neuladen zurueck - die Seite trug aber
	 * den neuen Wertestand und speicherte die alten Werte ueber die neuen - wie ein zweites Fenster, nur ueber den
	 * Entwurf.
	 *
	 * @param array<string, mixed> $settings Gespeicherte Einstellungen.
	 */
	public static function stand_des_entwurfs( array $settings ): string {
		return self::stand_der_konten( $settings ) . '#' . self::stand_der_werte( $settings );
	}

	/**
	 * Der Satz zu einem Entwurf der Einstellungsseite, den ein anderer Stand ueberholt hat: der Kontenrahmen, wenn er es
	 * war, sonst die Werte. Derselbe Satz wie zu einer Seite, die beim Absenden ueberholt war.
	 *
	 * @param array<string, mixed> $settings    Gespeicherte Einstellungen.
	 * @param string               $alter_stand Der Stand des verworfenen Entwurfs (`FormState::draft()`).
	 */
	public static function ueberholt_satz( array $settings, string $alter_stand ): string {
		$konten = explode( '#', $alter_stand )[0];
		return self::stand_der_konten( $settings ) !== $konten ? self::veraltet_satz( $settings ) : self::geaendert_satz();
	}

	/**
	 * Das versteckte Feld, mit dem eine Seite ihren Stand mitschickt.
	 *
	 * @param array<string, mixed> $settings Die Einstellungen, aus denen die Seite gezeichnet wird.
	 */
	public static function stand_feld( array $settings ): void {
		echo '<input type="hidden" name="sf_kontenstand" value="' . esc_attr( self::stand_der_konten( $settings ) ) . '" />';
	}

	/**
	 * Ob eine abgeschickte Seite zu einem anderen Stand gehoert als dem
	 * gespeicherten. Eine Seite ohne das Feld - vor dieser Fassung gezeichnet -
	 * gilt nicht als veraltet; das Feld fehlt dann, es luegt nicht.
	 *
	 * @param array<string, mixed> $post     Die gelesenen Felder des Formulars (`feldnamen()`).
	 * @param array<string, mixed> $settings Gespeicherte Einstellungen.
	 */
	public static function seite_veraltet( array $post, array $settings ): bool {
		$gesendet = isset( $post['sf_kontenstand'] ) && is_scalar( $post['sf_kontenstand'] )
			? trim( (string) $post['sf_kontenstand'] )
			: '';
		return '' !== $gesendet && self::stand_der_konten( $settings ) !== $gesendet;
	}

	/**
	 * Der Satz zu einer veralteten Seite.
	 *
	 * @param array<string, mixed> $settings Gespeicherte Einstellungen.
	 */
	private static function veraltet_satz( array $settings ): string {
		list( $skr, $laenge ) = explode( '|', self::stand_der_konten( $settings ) );
		return sprintf(
			/* translators: 1: chart of accounts (SKR03/SKR04), 2: account length */
			__( 'Diese Seite zeigte noch einen älteren Stand. Inzwischen gehören Ihre Konten zum Kontenrahmen %1$s mit %2$d Stellen — gespeichert durch ein anderes Absenden, etwa einen Doppelklick oder ein zweites Fenster. Damit die Konten von vorher diesen Stand nicht überschreiben, wurde nichts gespeichert. Unten steht der aktuelle Stand; tragen Sie Ihre Änderung bitte noch einmal ein.', 'saldofest' ),
			strtoupper( $skr ),
			(int) $laenge
		);
	}

	/**
	 * Step 1 / settings header fields (value ranges per Blaupause 3.4/5.1).
	 *
	 * @param array<string, mixed>  $post   The fields the handler read (`feldnamen()`), unslashed and sanitised as text.
	 * @param array<string, mixed>  $patch  Settings patch, extended in place.
	 * @param array<string, mixed>  $values Redisplay values, extended in place.
	 * @param array<string, string> $errors Findings, extended in place.
	 */
	private static function read_kanzleidaten( array $post, array &$patch, array &$values, array &$errors ): void {
		$consultant_raw = trim( sanitize_text_field( $post['consultant_number'] ?? '' ) );
		$client_raw     = trim( sanitize_text_field( $post['client_number'] ?? '' ) );
		$length_raw     = sanitize_text_field( $post['account_length'] ?? '' );

		$values['consultant_number'] = $consultant_raw;
		$values['client_number']     = $client_raw;

		$consultant = FieldRules::consultant( $consultant_raw );
		if ( null !== $consultant['error'] ) {
			$errors['consultant_number'] = self::message_for( $consultant['error'] );
		}
		$client = FieldRules::client( $client_raw );
		if ( null !== $client['error'] ) {
			$errors['client_number'] = self::message_for( $client['error'] );
		}

		$length                   = FieldRules::account_length( $length_raw );
		$values['account_length'] = $length;

		$patch['consultant_number'] = $consultant['value'];
		$patch['client_number']     = $client['value'];
		$patch['account_length']    = $length;
	}

	/**
	 * Step 2 / settings: SKR selection.
	 *
	 * @param array<string, mixed> $post The fields the handler read (`feldnamen()`).
	 */
	private static function read_skr( array $post ): string {
		$skr = sanitize_key( $post['skr'] ?? 'skr03' );
		return 'skr04' === $skr ? 'skr04' : 'skr03';
	}

	/**
	 * Step 3 / settings: revenue account rows plus the fixed 0 % rows.
	 *
	 * @param array<string, mixed>  $post   The fields the handler read (`feldnamen()`), unslashed and sanitised as text.
	 * @param int                   $length Sachkontenlaenge to validate against.
	 * @param array<string, mixed>  $patch  Settings patch, extended in place.
	 * @param array<string, mixed>  $values Redisplay values, extended in place.
	 * @param array<string, string> $errors Findings, extended in place.
	 */
	private static function read_revenue( array $post, int $length, array &$patch, array &$values, array &$errors ): void {
		if ( ! isset( $post['revenue_rate'] ) ) {
			return;
		}
		$rates = array_map( 'floatval', (array) $post['revenue_rate'] );
		$accts = array_map( 'sanitize_text_field', (array) ( $post['revenue_account'] ?? array() ) );
		// Paket 3 (LGP-5158-002, [829]): die wahlweisen Erloesschmaelerungskonten - nur, wenn das Formular sie anbot.
		$erst = isset( $post['revenue_refund_account'] ) ? array_map( 'sanitize_text_field', (array) $post['revenue_refund_account'] ) : null;

		$values['revenue_rate']    = $rates;
		$values['revenue_account'] = array_map( 'trim', $accts );
		if ( null !== $erst ) {
			$values['revenue_refund_account'] = array_map( 'trim', $erst );
		}

		// Befund 6-13: which rows are mandatory is recomputed here from the
		// same sources the form was built from. It is deliberately not a
		// posted value: "diese Zeile ist optional" must not be something
		// the browser can claim.
		$observed_rates = \Saldofest\Observed::tax_rates();
		$settings_now   = Settings::all();
		$required       = SettingsRows::required_rate_keys(
			SettingsRows::revenue_rows(
				(array) $settings_now['revenue_accounts'],
				$observed_rates['configured'],
				$observed_rates['observed'],
				(string) $settings_now['skr'],
				(int) $settings_now['account_length']
			)
		);
		$collected      = FieldRules::collect_revenue( $rates, $accts, $length, $required, $erst );
		foreach ( $collected['errors'] as $field => $error ) {
			$errors[ $field ] = self::message_for( $error );
		}
		$patch['revenue_accounts'] = null === $erst
			? self::erstattungen_behalten( $collected['rows'], (array) $settings_now['revenue_accounts'] )
			: $collected['rows'];

		foreach ( self::zero_rate_fields() as $field ) {
			// A field this form does not offer must not be cleared by
			// submitting it. That used to be spelled out for the OSS account
			// alone; as a general rule it also protects every field a future
			// form leaves out - silently emptying a booking account is
			// exactly the class of defect K-3 is about.
			if ( ! isset( $post[ $field ] ) ) {
				continue;
			}
			$raw              = trim( sanitize_text_field( $post[ $field ] ?? '' ) );
			$values[ $field ] = $raw;
			$check            = FieldRules::named_account( $raw, $length, false, '' );
			if ( null !== $check['error'] ) {
				$errors[ $field ] = self::message_for( $check['error'] );
			}
			$patch[ $field ] = $check['value'];
		}
	}

	/**
	 * Ein Formular ohne Erloesschmaelerungsfelder loescht keine (Paket 3, LGP-5158-002, [829]) - dieselbe Regel wie fuer
	 * jedes Feld, das ein Formular nicht anbietet (K-3): Die gespeicherten bleiben an ihrem Satz.
	 *
	 * @param array<int, array<string, mixed>> $zeilen      Die neuen Erloeszeilen.
	 * @param array<int, array<string, mixed>> $gespeichert Die gespeicherten.
	 * @return array<int, array<string, mixed>>
	 */
	public static function erstattungen_behalten( array $zeilen, array $gespeichert ): array {
		$je_satz = array();
		foreach ( $gespeichert as $zeile ) {
			if ( null !== ( $zeile['refund_account'] ?? null ) && '' !== $zeile['refund_account'] ) {
				$je_satz[ FieldRules::rate_key( (float) $zeile['rate'] ) ] ??= (int) $zeile['refund_account'];
			}
		}
		foreach ( $zeilen as $i => $zeile ) {
			$konto = $je_satz[ FieldRules::rate_key( (float) $zeile['rate'] ) ] ?? null;
			if ( null !== $konto ) {
				$zeilen[ $i ]['refund_account'] = $konto;
			}
		}
		return $zeilen;
	}

	/**
	 * Step 4 / settings: payment account rows plus transit and fee account.
	 *
	 * @param array<string, mixed>  $post   The fields the handler read (`feldnamen()`), unslashed and sanitised as text.
	 * @param int                   $length Sachkontenlaenge to validate against.
	 * @param array<string, mixed>  $patch  Settings patch, extended in place.
	 * @param array<string, mixed>  $values Redisplay values, extended in place.
	 * @param array<string, string> $errors Findings, extended in place.
	 */
	private static function read_payments( array $post, int $length, array &$patch, array &$values, array &$errors ): void {
		// Paket 3: Hier stand `return`, wenn keine Zahlartzeile kam - und damit
		// wurden auch Geldtransit- und Gebuehrenkonto nie gelesen. Ein Formular
		// ohne Zahlartzeilen schickt beide trotzdem; die Schleife unten fragt
		// jedes Feld einzeln, ob es kam.
		if ( isset( $post['payment_gateway'] ) ) {
			$gateways = array_map( 'sanitize_text_field', (array) $post['payment_gateway'] );
			$titles   = array_map( 'sanitize_text_field', (array) ( $post['payment_title'] ?? array() ) );
			$accts    = array_map( 'sanitize_text_field', (array) ( $post['payment_account'] ?? array() ) );

			$values['payment_gateway'] = $gateways;
			$values['payment_title']   = $titles;
			$values['payment_account'] = array_map( 'trim', $accts );

			$collected = FieldRules::collect_payments( $gateways, $titles, $accts, $length );
			foreach ( $collected['errors'] as $field => $error ) {
				$errors[ $field ] = self::message_for( $error );
			}
			$patch['payment_accounts'] = $collected['rows'];
		}

		foreach ( self::role_accounts() as $field => $role ) {
			if ( ! isset( $post[ $field ] ) ) {
				continue;
			}
			$raw              = trim( sanitize_text_field( $post[ $field ] ) );
			$values[ $field ] = $raw;
			$check            = FieldRules::named_account( $raw, $length, self::rolle_ist_pflicht( $field ), $role );
			if ( null !== $check['error'] ) {
				// LGP-0228-016: der Satz haengt an der Rolle, nicht nur am Namen.
				$check['error']['params']['field'] = $field;
				$errors[ $field ]                  = self::message_for( $check['error'] );
			}
			$patch[ $field ] = $check['value'];
		}
	}

	/**
	 * The optional single accounts of the revenue step.
	 *
	 * LGP-0228-027: Hier stand je Feld ein uebersetzter Rollenname „for the
	 * message“. Die Felder sind optional, also entsteht nie der einzige Satz,
	 * der die Rolle nennt (ACCOUNT_MISSING_ROLE); acht Zeichenketten gingen in
	 * die Uebersetzungsvorlage und erschienen nirgends. Die Meldung steht
	 * unter dem Feld, dessen Beschriftung die Rolle nennt.
	 *
	 * @return array<int, string>
	 */
	private static function zero_rate_fields(): array {
		return array(
			'zero_rate_eu_b2b_account',
			'zero_rate_export_account',
			'zero_rate_domestic_account',
			'oss_revenue_account',
			// LGP-0295-001: die drei Konten der sonstigen Leistungen.
			'zero_rate_eu_service_account',
			'zero_rate_third_country_service_account',
			'oss_service_account',
			// Paket 3 ([801]): das Konto fuer ausgegebene Mehrzweck-Gutscheine.
			'voucher_account',
			// Paket 3 ([805]): auslaendische Umsatzsteuer bei Lieferungen ins Drittland.
			'foreign_tax_account',
		);
	}

	/**
	 * The two mandatory role accounts of the payment step.
	 *
	 * @return array<string, string>
	 */
	public static function role_accounts(): array {
		return array(
			'transit_account' => __( 'Geldtransitkonto', 'saldofest' ),
			'fee_account'     => __( 'Gebührenkonto', 'saldofest' ),
		);
	}

	/**
	 * Whether a role account must be filled in now. The money-in-transit account is the proposal for every
	 * payment method without a payment service, so the local booking batch needs it. The fee account is read
	 * only by the reconciliation of the Saldofest app: it is required once the shop is connected, and the
	 * connection asks for it before it starts.
	 *
	 * @param string $field Field name of the role account.
	 */
	public static function rolle_ist_pflicht( string $field ): bool {
		return 'fee_account' !== $field || \Saldofest\Sync\Connection::connected();
	}

	/**
	 * Carry the accounts along when the chart of accounts changes (Befund
	 * A-5).
	 *
	 * The switch SKR03 <-> SKR04 used to change header field 27 and nothing
	 * else: the prefill only ever applied while the stored list was EMPTY,
	 * and after the wizard it never is again. The file announced SKR04 while
	 * every booking still carried SKR03 accounts, and R4 cannot notice
	 * because the digit count is identical.
	 *
	 * Now the accounts are prefilled again on a switch - but only after an
	 * explicit confirmation, because that overwrites the merchant's own
	 * account numbers. Without the confirmation the save is refused; a silent
	 * mixed state is no longer reachable. `accounts_skr` records what the
	 * accounts were confirmed for, which is what R9 compares against.
	 *
	 * @param array<string, mixed>  $post    The fields the handler read (`feldnamen()`).
	 * @param array<string, mixed>  $current Stored settings.
	 * @param array<string, mixed>  $patch   Patch built from the form.
	 * @param array<string, string> $errors  Findings, extended in place.
	 * @return array<string, mixed>
	 */
	private static function apply_skr_switch( array $post, array $current, array $patch, array &$errors ): array {
		$new_skr = (string) ( $patch['skr'] ?? 'skr03' );
		$old_skr = (string) ( $current['accounts_skr'] ?? $current['skr'] ?? 'skr03' );
		// Nothing to move: either the chart is unchanged - which also heals
		// data written before this key existed - or no account has been
		// chosen yet. The latter is the first pass of the wizard, where steps
		// 3 and 4 prefill from the chart that now stands; asking the merchant
		// to confirm the migration of accounts that do not exist would be a
		// question without a subject (Blaupause 3.4: step 2 carries no
		// validation for exactly that reason).
		if ( $new_skr === $old_skr || ! Prefill::has_stored_accounts( $current ) ) {
			$patch['accounts_skr'] = $new_skr;
			return $patch;
		}

		if ( empty( $post['sf_skr_confirm'] ) ) {
			$errors['skr'] = __( 'Sie haben den Kontenrahmen gewechselt, ohne die Umstellung der Konten zu bestätigen. Ohne sie würde der Buchungsstapel den neuen Kontenrahmen melden und weiterhin die alten Konten buchen — jede einzelne Zeile auf dem falschen Konto. Setzen Sie das Häkchen unter der Auswahl oder stellen Sie den Kontenrahmen zurück.', 'saldofest' );
			return $patch;
		}

		// Paket 3 (LGP-0220-001): Hier stand „Ausfuhr, OSS and sonstige
		// Erloese have no standard value in any chart, so they keep what the
		// merchant entered“ - und dann buchte ein SKR04-Stapel auf 8120. Jedes
		// Konto wandert jetzt auf sein Gegenstueck, den Vorschlag des neuen
		// Rahmens oder ins Leere (`Prefill::remap_accounts_to_skr()`), und
		// der Bestaetigungskasten sagt genau das.
		// Befund 6-2: the accounts to carry are the ones THIS submission
		// posted; a form that posts none - the wizard's step 2, and a
		// settings submission whose account lists never reached PHP - carries
		// the stored ones. Handing the bare patch to the remapper would
		// answer with two EMPTY lists, and Settings::update() replaces lists
		// wholesale: the switch would delete the mapping.
		$accounts = array_key_exists( 'revenue_accounts', $patch ) || array_key_exists( 'payment_accounts', $patch )
			? $patch
			: $current;
		return array_merge(
			$patch,
			Prefill::remap_patch( $accounts, $new_skr, (int) ( $patch['account_length'] ?? $current['account_length'] ) )
		);
	}

	/**
	 * Whether every posted account has exactly the given number of digits.
	 *
	 * Used to tell a pure Sachkontenlaenge change (the accounts on screen are
	 * still the stored ones) from a submission that also edits accounts.
	 *
	 * @param array<string, mixed> $post   The fields the handler read (`feldnamen()`), unslashed and sanitised as text.
	 * @param int                  $length Length to test against.
	 */
	private static function posted_accounts_all_at( array $post, int $length ): bool {
		$raw = array();
		// Paket 3 (LGP-5158-002, [829]): die Erloesschmaelerungskonten zaehlen wie die uebrigen.
		foreach ( array( 'revenue_account', 'payment_account', 'revenue_refund_account' ) as $list_key ) {
			foreach ( (array) ( $post[ $list_key ] ?? array() ) as $value ) {
				$raw[] = trim( sanitize_text_field( $value ) );
			}
		}
		foreach ( Prefill::account_keys() as $key ) {
			if ( isset( $post[ $key ] ) ) {
				$raw[] = trim( sanitize_text_field( $post[ $key ] ) );
			}
		}
		$seen = false;
		foreach ( $raw as $value ) {
			if ( '' === $value ) {
				continue; // Optional fields say nothing about the length.
			}
			if ( 1 !== preg_match( '/^\d{' . $length . '}$/', $value ) ) {
				return false;
			}
			$seen = true;
		}
		return $seen;
	}

	/**
	 * Carry the accounts along when the Sachkontenlaenge changes (Befund I-2).
	 *
	 * The old code saved the new length and left the accounts alone, answered
	 * "Gespeichert." - and from that moment R4 blocked every export with eight
	 * to ten findings while the "Beheben" link led to a page that looked
	 * perfectly fine. There was no way out without help.
	 *
	 * The same shape as the chart-of-accounts switch above: an explicit
	 * confirmation, or no save at all. DATEV extends Sachkonten with zeros on
	 * the right, so the example in the message is exact, not a guess.
	 *
	 * @param array<string, mixed>  $post    The fields the handler read (`feldnamen()`).
	 * @param array<string, mixed>  $current Stored settings.
	 * @param array<string, mixed>  $patch   Patch built from the form.
	 * @param bool                  $pure    Whether this submission is nothing
	 *                                       but a length change. If the
	 *                                       merchant is editing accounts at the
	 *                                       same time, the per-field findings
	 *                                       already say what to do, and the
	 *                                       bulk offer below could not be taken
	 *                                       up anyway.
	 * @param array<string, string> $errors  Findings, extended in place.
	 * @return array<string, mixed>
	 */
	private static function apply_length_change( array $post, array $current, array $patch, bool $pure, array &$errors ): array {
		$new = (int) ( $patch['account_length'] ?? $current['account_length'] );
		$old = (int) $current['account_length'];
		if ( $new === $old || ! $pure ) {
			return $patch;
		}
		$effective = array_replace( $current, $patch );
		$stale     = array();
		foreach ( \Saldofest\Checks\AccountRoles::all_accounts( $effective ) as $account ) {
			if ( strlen( (string) $account ) !== $new ) {
				$stale[] = (int) $account;
			}
		}
		if ( array() === $stale ) {
			// Nothing configured yet (wizard before step 3), or the merchant
			// already entered the accounts at the new length.
			return $patch;
		}
		// Paket 3 (LGP-5150-001): Gekuerzt wird nur um Nullen. Bis dahin schnitt die Umstellung jedes laengere Konto rechts
		// ab - aus dem Gebuehrenkonto 49701 wurde still 4970, 84001 und 84002 fielen auf 8400 zusammen -, auch mit Haekchen.
		$verlust = array_values( array_filter( $stale, static fn( int $konto ): bool => ! Prefill::kuerzbar( $konto, $new ) ) );
		if ( array() !== $verlust ) {
			$errors['account_length'] = sprintf(
				/* translators: 1: old length, 2: new length, 3: accounts that would lose a digit, 4: one of them, 5: what it would become */
				__( 'Sie stellen die Sachkontenlänge von %1$d auf %2$d. Die Konten %3$s haben hinter der %2$d. Stelle Ziffern, die nicht 0 sind — gekürzt würden daraus andere Konten (aus %4$s würde %5$s). Tragen Sie zuerst %2$d-stellige Konten ein oder lassen Sie die Länge bei %1$d.', 'saldofest' ),
				$old,
				$new,
				\Saldofest\Format::enumerate( array_map( 'strval', array_slice( $verlust, 0, 5 ) ) ),
				(string) $verlust[0],
				(string) Prefill::at_length( $verlust[0], $new )
			);
			return $patch;
		}
		if ( empty( $post['sf_length_confirm'] ) ) {
			$example = $stale[0];
			if ( $new > $old ) {
				/* translators: 1: old length, 2: new length, 3: number of accounts, 4: an example account, 5: the same account at the new length */
				$satz = __( 'Sie stellen die Sachkontenlänge von %1$d auf %2$d um. Ihre %3$s hinterlegten Konten haben noch %1$d Stellen — ohne Umstellung würde danach jeder Export blockiert. DATEV erweitert Sachkonten mit Nullen am Ende: aus %4$s wird %5$s. Setzen Sie das Häkchen, um alle Konten umzustellen, oder stellen Sie die Länge zurück.', 'saldofest' );
			} else {
				/* translators: 1: old length, 2: new length, 3: number of accounts, 4: an example account, 5: the same account at the new length */
				$satz = __( 'Sie stellen die Sachkontenlänge von %1$d auf %2$d um. Ihre %3$s hinterlegten Konten haben noch %1$d Stellen — ohne Umstellung würde danach jeder Export blockiert. Gekürzt wird um die Nullen am Ende: aus %4$s wird %5$s. Setzen Sie das Häkchen, um alle Konten umzustellen, oder stellen Sie die Länge zurück.', 'saldofest' );
			}
			$errors['account_length'] = sprintf(
				$satz,
				$old,
				$new,
				\Saldofest\Format::count( count( $stale ) ),
				(string) $example,
				(string) Prefill::at_length( $example, $new )
			);
			return $patch;
		}
		$migrated = Prefill::accounts_at_length( $effective, $new );
		foreach ( array_merge( array( 'revenue_accounts', 'payment_accounts' ), Prefill::account_keys() ) as $key ) {
			if ( array_key_exists( $key, $migrated ) ) {
				$patch[ $key ] = $migrated[ $key ];
			}
		}
		return $patch;
	}

	/**
	 * Die Freigabe der Rechnungsbilder — mit einer Bestaetigung, die auf der
	 * Seite steht (Befund P-3-004). Paket 3 ([821], LGP-1014-001): Es ist die
	 * Weisung des Haendlers als Verantwortlicher (Art. 28 Abs. 3 Satz 2 lit. a DSGVO),
	 * keine Einwilligung nach Art. 7 - die gaebe die betroffene Person.
	 *
	 * Verlangt wird das Häkchen **nur beim Einschalten**. Wer die Freigabe
	 * schon erteilt hat und die Seite aus einem anderen Grund speichert, wird
	 * nicht noch einmal gefragt — das wäre die Sorte Rückfrage, die man
	 * wegklickt, ohne sie zu lesen. Und wer ausschaltet, braucht gar keine:
	 * Ein Widerruf ist nie bestätigungspflichtig.
	 *
	 * @param array<string, mixed>  $post    Die gelesenen Felder des Formulars (`feldnamen()`).
	 * @param array<string, mixed>  $current Der gespeicherte Stand.
	 * @param array<string, string> $errors  Fehler, nach Feld (wird ergänzt).
	 * @return array{outgoing_images_upload: bool}
	 */
	private static function read_images_consent( array $post, array $current, array &$errors ): array {
		$gewollt = isset( $post['sf_images_upload'] );
		$vorher  = true === ( $current['outgoing_images_upload'] ?? false );
		if ( ! $gewollt || $vorher ) {
			return array( 'outgoing_images_upload' => $gewollt );
		}
		if ( empty( $post['sf_images_upload_confirm'] ) ) {
			// Befund G3-08, dritter Fund: Hier stand „im gelben Kasten unter
			// dem Schalter". Der Kasten traegt eine fette Ueberschrift - „Was
			// Sie damit freigeben" -, und die steht fuer jeden da, auch fuer
			// den, der Gelb nicht von Weiss unterscheidet. Genannt wird
			// deshalb die Ueberschrift; die Lage („unter dem Schalter")
			// bleibt daneben stehen.
			$errors['images_upload'] = __( 'Sie haben die Übertragung der Rechnungsbilder eingeschaltet, ohne zu bestätigen, was damit freigegeben wird. Diese Dateien enthalten Namen, Anschrift und die gekauften Positionen Ihrer Kunden — die Freigabe ist deshalb eine eigene Entscheidung und kein Nebeneffekt des Speicherns. Setzen Sie das Häkchen im Kasten „Was Sie damit freigeben“ unter dem Schalter, oder lassen Sie die Übertragung aus.', 'saldofest' );
			return array( 'outgoing_images_upload' => false );
		}
		return array( 'outgoing_images_upload' => true );
	}

	/**
	 * Settings-tab-only fields (Blaupause 3.7 "Export").
	 *
	 * @param array<string, mixed> $post The fields the handler read (`feldnamen()`).
	 * @return array<string, mixed>
	 */
	private static function read_export_options( array $post ): array {
		$patch = array();
		if ( isset( $post['lock_flag'] ) ) {
			$patch['lock_flag'] = '0' === (string) $post['lock_flag'] ? 0 : 1;
		}
		return $patch;
	}

	/**
	 * The sentence for an account whose length does not match the configured length - with the way out that
	 * fits this case. Filling up with zeros is advised only when the entered account could itself be a
	 * shorter account length (4 to 8 digits); changing the length only when the entered length is one.
	 *
	 * @param string $konto         The entered account.
	 * @param int    $stellen       Its digits.
	 * @param int    $erwartet      The configured length.
	 * @param string $aufgefuellt   The account filled up with zeros to the configured length.
	 * @param bool   $personenkonto Whether it is exactly one digit longer, the length of a personal account.
	 */
	public static function laengen_satz( string $konto, int $stellen, int $erwartet, string $aufgefuellt, bool $personenkonto ): string {
		/* translators: %s: number of digits */
		$hat = sprintf( _n( '%s Stelle', '%s Stellen', $stellen, 'saldofest' ), (string) $stellen );
		if ( $stellen < $erwartet && $stellen < 4 ) {
			return sprintf(
				/* translators: 1: entered account, 2: its digits, e.g. "3 Stellen", 3: configured length */
				__( 'Das Konto %1$s hat nur %2$s; Sachkonten haben in DATEV mindestens 4 Stellen, eingestellt sind %3$s. Prüfen Sie die Nummer – vermutlich fehlt eine Ziffer.', 'saldofest' ),
				$konto,
				$hat,
				(string) $erwartet
			);
		}
		if ( $stellen < $erwartet ) {
			return sprintf(
				/* translators: 1: entered account, 2: its digits, e.g. "4 Stellen", 3: configured length, 4: the same account filled up with zeros, 5: its digit count */
				__( 'Das Konto %1$s hat %2$s, eingestellt sind %3$s. DATEV erweitert Sachkonten mit Nullen am Ende — tragen Sie also %4$s ein. Arbeitet Ihre Kanzlei mit %5$s-stelligen Konten, stellen Sie stattdessen die Sachkontenlänge auf %5$s.', 'saldofest' ),
				$konto,
				$hat,
				(string) $erwartet,
				$aufgefuellt,
				(string) $stellen
			);
		}
		if ( $personenkonto ) {
			return sprintf(
				/* translators: 1: entered account, 2: its digits, e.g. "5 Stellen", 3: configured length */
				__( 'Das Konto %1$s hat %2$s, eine mehr als Ihre Sachkonten (%3$s). So lang sind in DATEV Personenkonten — Debitoren wie ein Sammeldebitor oder Kreditoren —, und die führt der Buchungsstapel nicht: Jede Zahlart läuft gegen ein Sachkonto. Tragen Sie ein %3$s-stelliges Sachkonto ein; bucht Ihre Kanzlei Shopumsätze sonst über einen Sammeldebitor, sprechen Sie das Verrechnungskonto mit ihr ab.', 'saldofest' ),
				$konto,
				$hat,
				(string) $erwartet
			);
		}
		if ( $stellen > 8 ) {
			return sprintf(
				/* translators: 1: entered account, 2: its digits, e.g. "10 Stellen", 3: configured length */
				__( 'Das Konto %1$s hat %2$s, eingestellt sind %3$s. Sachkonten haben in DATEV höchstens 8 Stellen. Tragen Sie ein %3$s-stelliges Konto ein.', 'saldofest' ),
				$konto,
				$hat,
				(string) $erwartet
			);
		}
		return sprintf(
			/* translators: 1: entered account, 2: its digits, e.g. "6 Stellen", 3: configured length, 4: the entered digit count */
			__( 'Das Konto %1$s hat %2$s, eingestellt sind %3$s. Tragen Sie ein %3$s-stelliges Konto ein, oder stellen Sie die Sachkontenlänge auf %4$s, wenn Ihre Kanzlei mit %4$s-stelligen Konten arbeitet.', 'saldofest' ),
			$konto,
			$hat,
			(string) $erwartet,
			(string) $stellen
		);
	}

	/**
	 * The German sentence for one finding of the pure rule layer.
	 *
	 * Kept here rather than in FieldRules so the rules stay testable without
	 * a WordPress runtime - the same split Checklist uses for
	 * PipelineException.
	 *
	 * @param array{key: string, params: array<string, mixed>} $error Finding.
	 */
	public static function message_for( array $error ): string {
		$params = $error['params'];
		switch ( $error['key'] ) {
			case FieldRules::CONSULTANT_RANGE:
				return __( 'Die Beraternummer besteht aus 4 bis 7 Ziffern im Bereich 1001 bis 9999999. Lassen Sie das Feld leer, wenn Sie die Nummer noch nicht kennen.', 'saldofest' );
			case FieldRules::CLIENT_RANGE:
				return __( 'Die Mandantennummer besteht aus 1 bis 5 Ziffern im Bereich 1 bis 99999. Lassen Sie das Feld leer, wenn Sie die Nummer noch nicht kennen.', 'saldofest' );
			case FieldRules::ACCOUNT_NOT_NUMERIC:
				return sprintf(
					/* translators: %s: entered value */
					__( '„%s“ ist keine Kontonummer. Bitte nur Ziffern eingeben.', 'saldofest' ),
					(string) $params['entered']
				);
			case FieldRules::ACCOUNT_LEADING_ZERO:
				return sprintf(
					/* translators: %s: entered value */
					__( '„%s“ beginnt mit einer 0. Erlös-, Zahlungs-, Transit-, Gebühren- und Gutscheinkonten liegen in SKR03 und SKR04 nie im Bereich 0…, und gespeichert würde ein kürzeres Konto. Bitte prüfen Sie die Nummer mit Ihrer Kanzlei.', 'saldofest' ),
					(string) $params['entered']
				);
			case FieldRules::ACCOUNT_LENGTH:
				return self::laengen_satz(
					(string) $params['entered'],
					(int) $params['digits'],
					(int) $params['expected'],
					// Only a too short account has a padded form (FieldRules::account()).
					(string) ( $params['padded'] ?? '' ),
					! empty( $params['personenkonto'] )
				);
			case FieldRules::ACCOUNT_MISSING_RATE:
				return sprintf(
					/* translators: %s: tax rate */
					__( 'Für den Steuersatz %s %% fehlt ein Erlöskonto.', 'saldofest' ),
					CompanionSheet::format_rate( (float) $params['rate'] )
				);
			case FieldRules::ACCOUNT_MISSING_GATEWAY:
				return sprintf(
					/* translators: %s: payment method title */
					__( 'Für die Zahlart %s fehlt ein Konto.', 'saldofest' ),
					(string) $params['title']
				);
			case FieldRules::ACCOUNT_MISSING_ROLE:
				// LGP-0228-016: Hier stand fuer beide Rollen „Ohne es lässt sich
				// keine Auszahlung buchen“. Das stimmt fuer das Geldtransitkonto
				// im Dienst und nie fuer das Gebuehrenkonto.
				if ( 'fee_account' === ( $params['field'] ?? '' ) ) {
					return __( 'Das Gebührenkonto fehlt. Ohne dieses Konto lassen sich die Gebühren von PayPal, Stripe und Klarna nicht buchen.', 'saldofest' );
				}
				return sprintf(
					/* translators: %s: account role, e.g. "Geldtransitkonto" */
					__( 'Das %s fehlt. Saldofest schlägt es den Zahlarten ohne Zahlungsdienstleister vor, und in den Buchungsstapeln der Saldofest-App stehen darauf die Auszahlungen von PayPal, Stripe und Klarna.', 'saldofest' ),
					(string) $params['role']
				);
			case FieldRules::START_NUMBER_TOO_LOW:
				return sprintf(
					/* translators: %d: highest consumed sequential number */
					__( 'Die Startnummer muss über der höchsten bereits vergebenen Nummer liegen (aktuell %d).', 'saldofest' ),
					(int) $params['highest']
				);
			case FieldRules::TAX_ID_MISSING:
				return __( 'Eine Rechnung braucht entweder Ihre Umsatzsteuer-Identifikationsnummer oder Ihre Steuernummer.', 'saldofest' );
			case FieldRules::ISSUER_NOT_GERMANY:
				return __( 'Saldofest stellt Rechnungen für Händler mit Sitz in Deutschland aus: Steuersätze, Konten und Meldungen folgen dem deutschen Umsatzsteuerrecht. Mit Sitz in einem anderen Land wären die Rechnungen falsch – wählen Sie dort ein Rechnungsprogramm für Ihr Land.', 'saldofest' );
			case FieldRules::VAT_ID_INVALID:
				// LGP-0222-002: Hier stand stets „beginnt nicht mit einem
				// Länderkürzel“ und die Liste von 28 Präfixen - auch für „DE1“,
				// dessen Präfix stimmt. Das Feld gehört dem deutschen Aussteller;
				// es gibt genau eine Form.
				if ( true === ( $params['wirtschafts_id'] ?? false ) ) {
					return __( 'Das ist die Wirtschafts-Identifikationsnummer (mit fünf Ziffern am Ende). Auf die Rechnung gehört Ihre Umsatzsteuer-Identifikationsnummer: DE und neun Ziffern, etwa DE123456789 — ohne den Zusatz.', 'saldofest' );
				}
				return __( 'Ihre Umsatzsteuer-Identifikationsnummer hat die Form DE und neun Ziffern, etwa DE123456789; das Bundeszentralamt für Steuern hat sie Ihnen so mitgeteilt. Sie steht auf jeder Rechnung, die Sie schreiben. Haben Sie keine, lassen Sie das Feld leer und tragen Sie Ihre Steuernummer ein.', 'saldofest' );
			case FieldRules::TAX_NUMBER_INVALID:
				// Paket 3 (LGP-0222-003): „folgt“ oder „-“ stand bis dahin als Steuernummer auf jeder Rechnung.
				return __( 'Eine Steuernummer hat 10 bis 13 Ziffern, etwa 12/345/67890 — so steht sie auf Ihrem Steuerbescheid. Sie steht auf jeder Rechnung, die Sie schreiben. Haben Sie noch keine, lassen Sie das Feld leer und tragen Sie Ihre Umsatzsteuer-Identifikationsnummer ein.', 'saldofest' );
			case FieldRules::IBAN_INVALID:
				// Paket 4 (LGP-0229-019): „Ihre Prüfziffer“ las sich als die des Haendlers - gemeint ist die der IBAN.
				return __( 'Diese IBAN stimmt nicht: Die Prüfziffer der IBAN geht nicht auf. Vergleichen Sie sie mit Ihrem Kontoauszug — sie steht auf jeder Rechnung, die Sie schreiben, und Ihre Kunden überweisen darauf.', 'saldofest' );
			default:
				return __( 'Diese Eingabe lässt sich nicht verwenden. Prüfen Sie die markierte Zeile — gespeichert wurde nichts, Ihre übrigen Angaben stehen noch da.', 'saldofest' );
		}
	}
}
