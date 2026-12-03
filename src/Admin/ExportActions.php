<?php
/**
 * Export run handler (Blaupause 3.5).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Export\ExportService;
use Saldofest\Export\ExportWaivers;
use Saldofest\Log;
use Saldofest\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Admin-post handler that runs the export synchronously (single request,
 * atomic files - F-P07) and redirects to the success state.
 */
final class ExportActions {

	/**
	 * Hook the admin-post handler.
	 */
	public static function register(): void {
		Guard::post( 'saldofest_run_export', array( self::class, 'run' ), 'export' );
		// Befund A22b-02: der Ausweg, den der R6-Satz seit jeher zusagt und
		// den nur der Dienst hatte.
		Guard::post( 'saldofest_waive_r6', array( self::class, 'waive_r6' ), 'export' );
		// Befund G3-09: und der Weg zurueck. `ExportWaivers::remove()` stand
		// seit A22b-02 da und wurde im ganzen Produkt von keiner Stelle
		// gerufen - eine Entscheidung ohne Ruecknahme ist eine
		// Einbahnstrasse.
		Guard::post( 'saldofest_unwaive_r6', array( self::class, 'unwaive_r6' ), 'export' );
		// Paket 3 ([812], LGP-5151-009): der Ausweg aus den vier Datenfehlern, die bis dahin in eine gesperrte
		// Bestellung fuehrten - und sein Rueckweg.
		Guard::post( 'saldofest_waive_datenfehler', array( self::class, 'waive_datenfehler' ), 'export' );
		Guard::post( 'saldofest_unwaive_datenfehler', array( self::class, 'unwaive_datenfehler' ), 'export' );
	}

	/**
	 * Den Monat bewusst ohne die Bestellungen mit Datenfehler abschliessen (Paket 3, [812]; LGP-5151-009).
	 *
	 * R14, R15, R16 und R19 stehen in einer bezahlten, abgeschlossenen Bestellung, die WooCommerce nicht mehr bearbeiten
	 * laesst. Bis zum 16.10.2026 hatte der Monat keinen Ausweg; der einzige Umweg - neu berechnen - aenderte einen
	 * abgerechneten Beleg mit den heutigen Steuersaetzen. Die Bestellungen buchen ohnehin nie (`Checks\Datenfehler`);
	 * die Freigabe oeffnet nur die Sperre und gilt fuer jede der vier Regeln, die den Monat gerade anhaelt - eine
	 * Entscheidung, wie der Kasten sie beschreibt.
	 */
	public static function waive_datenfehler(): void {
		check_admin_referer( 'saldofest_waive_datenfehler' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'export' );
		}
		$period = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['period'] ) ) : '';
		// The reason of the waiver: optional, one line. It is stored with the user and the time and printed on the cover sheet.
		$grund = ExportWaivers::grund( isset( $_POST['sf_waive_grund'] ) ? sanitize_text_field( wp_unslash( $_POST['sf_waive_grund'] ) ) : '' );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			Flash::set( 'export', self::unvollstaendiger_monat() );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_error'  => '1',
					)
				)
			);
			exit;
		}
		// Dieselbe Rueckfrage wie bei R6 (Befund G3-09): Ohne Haekchen gibt der Server nichts frei.
		if ( empty( $_POST['sf_waive_confirm'] ) ) {
			// Paket 3 ([821], LGP-0227-027): Der getippte Grund geht nicht verloren, nur weil das Haekchen fehlte.
			FormState::remember( 'freigabe-datenfehler', array( 'grund' => $grund ), array() );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period'                  => $period,
						'sf_datenfehler_bestaetigen' => '1',
					)
				)
			);
			exit;
		}
		// Freigegeben wird nur, was den Export gerade anhaelt ([773] F1) - keine Freigabe auf Vorrat fuer eine Bestellung,
		// die erst spaeter einen Datenfehler bekommt.
		$findings = (array) ( ExportService::preview( $period )['findings'] ?? array() );
		$regeln   = array_values(
			array_filter(
				\Saldofest\Checks\Datenfehler::REGELN,
				static fn( string $regel ): bool => ExportWaivers::freigebbar( $regel, $findings )
			)
		);
		if ( array() === $regeln ) {
			Flash::set( 'export', __( 'Für diesen Monat hält keine Bestellung mit einem Datenfehler den Export an – es gibt nichts freizugeben. Es wurde nichts geändert.', 'saldofest' ) );
			wp_safe_redirect( AdminPage::url( 'export', array( 'sf_period' => $period ) ) );
			exit;
		}
		foreach ( $regeln as $regel ) {
			ExportWaivers::add( $period, $regel, $grund );
		}
		FormState::forget( 'freigabe-datenfehler' );
		wp_safe_redirect(
			AdminPage::url(
				'export',
				array(
					'sf_period' => $period,
					'sf_waived' => 'datenfehler',
				)
			)
		);
		exit;
	}

	/**
	 * Und der Weg zurueck (Paket 3, [812]) - ohne Rueckfrage, wie bei R6: Er fuehrt in den vorsichtigeren Zustand.
	 */
	public static function unwaive_datenfehler(): void {
		check_admin_referer( 'saldofest_unwaive_datenfehler' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'export' );
		}
		$period = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['period'] ) ) : '';
		if ( 1 !== preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			Flash::set( 'export', self::unvollstaendiger_monat() );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_error'  => '1',
					)
				)
			);
			exit;
		}
		foreach ( \Saldofest\Checks\Datenfehler::REGELN as $regel ) {
			if ( ExportWaivers::has( $period, $regel ) ) {
				ExportWaivers::remove( $period, $regel );
				Log::info(
					'export_waiver_withdrawn',
					'The merchant took back the waiver for a blocking checklist rule.',
					array(
						'period' => $period,
						'code'   => $regel,
					)
				);
			}
		}
		wp_safe_redirect(
			AdminPage::url(
				'export',
				array(
					'sf_period'   => $period,
					'sf_unwaived' => 'datenfehler',
				)
			)
		);
		exit;
	}

	/**
	 * Take the foreign-currency orders of one month out of the run, on the
	 * merchant's explicit say-so (Befund A22b-02, C8-17).
	 *
	 * Die Waehrung einer Bestellung ist in WooCommerce eingefroren; ein
	 * erneuter Lauf liest denselben Wert. Ohne diesen Weg bliebe der Monat
	 * fuer immer gesperrt - und der R6-Satz verspricht ihn auf beiden Seiten.
	 */
	public static function waive_r6(): void {
		check_admin_referer( 'saldofest_waive_r6' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'export' );
		}
		$period = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['period'] ) ) : '';
		// The reason of the waiver: optional, one line. It is stored with the user and the time and printed on the cover sheet.
		$grund = ExportWaivers::grund( isset( $_POST['sf_waive_grund'] ) ? sanitize_text_field( wp_unslash( $_POST['sf_waive_grund'] ) ) : '' );

		/*
		 * BEFUND G3-09: DIE FREIGABE IST EINE RUECKFRAGE WERT.
		 *
		 * Sie laesst Bestellungen dauerhaft aus dem Buchungsstapel heraus -
		 * schwerer als die Sachkontenlaenge (I-2) und der Kontenrahmen
		 * (P-4-002), vor denen das Plugin zurueckfragt. Der Kasten steht auf
		 * der Seite (`sf-bestaetigung`), und hier wird er verlangt: Ohne
		 * Haekchen hilft ein Skript nicht weiter, das jemand abgeschaltet
		 * hat.
		 */
		if ( empty( $_POST['sf_waive_confirm'] ) ) {
			// Paket 3 ([821], LGP-0227-027): Der getippte Grund geht nicht verloren, nur weil das Haekchen fehlte.
			FormState::remember( 'freigabe-r6', array( 'grund' => $grund ), array() );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period'            => $period,
						'sf_waive_bestaetigen' => '1',
					)
				)
			);
			exit;
		}

		/*
		 * Paket 2, Schritt 6.5 ([773] F1): Freigegeben wird nur, was den Export gerade anhaelt. Ein Monat ohne rote R6
		 * bekommt keine Freigabe auf Vorrat, die spaeter still jede neue Bestellung in fremder Waehrung deckte.
		 */
		if ( 1 === preg_match( '/^\d{4}-\d{2}$/', $period ) && ! ExportWaivers::freigebbar( 'R6', (array) ( ExportService::preview( $period )['findings'] ?? array() ) ) ) {
			Flash::set( 'export', __( 'Für diesen Monat hält keine Bestellung in fremder Währung den Export an – es gibt nichts freizugeben. Es wurde nichts geändert.', 'saldofest' ) );
			wp_safe_redirect( AdminPage::url( 'export', array( 'sf_period' => $period ) ) );
			exit;
		}
		FormState::forget( 'freigabe-r6' );
		if ( ! ExportWaivers::add( $period, 'R6', $grund ) ) {
			/*
			 * BEFUND G3-09, ZWEITE HAELFTE: HIER STAND EIN NACKTES
			 * `AdminPage::url( 'export' )`.
			 *
			 * Ohne Satz und ohne `sf_period`: Der Haendler landete im
			 * zuletzt abgeschlossenen Monat statt in dem, ueber den er
			 * gerade entschieden hatte, sah eine unveraenderte Seite und
			 * wusste nicht, ob sein Klick etwas getan hat. Genau die
			 * Sackgasse, gegen die es `Flash` gibt (6-16).
			 */
			Flash::set( 'export', self::unvollstaendiger_monat() );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_error'  => '1',
					)
				)
			);
			exit;
		}
		wp_safe_redirect(
			AdminPage::url(
				'export',
				array(
					'sf_period' => $period,
					'sf_waived' => 'R6',
				)
			)
		);
		exit;
	}

	/**
	 * What a submission of the month form wants. Pure, so a test can read it.
	 *
	 * Selection and export button are one form: the selection sends `sf_period`, the button "Monat anzeigen" sends
	 * `sf_zeigen`, and `period` is the month the page shows - checklist, preview and the name on the export button.
	 * With two forms, a merchant who set the selection to September without pressing "Monat anzeigen" - without
	 * JavaScript, or after "back", when the browser restored the selection - saw September and exported August.
	 *
	 * @param array<string, mixed> $post   The three fields of the month form, as `run()` read them: unslashed and
	 *                                     sanitised.
	 * @param array<int, string>   $months `ExportService::selectable_months()`.
	 * @return array{tun: string, monat: string, gezeigt: string} `tun`: zeigen, ungueltig, abweichung, fremd oder erstellen.
	 */
	public static function absicht( array $post, array $months ): array {
		$gezeigt  = isset( $post['period'] ) ? sanitize_text_field( (string) $post['period'] ) : '';
		$gewaehlt = isset( $post['sf_period'] ) ? sanitize_text_field( (string) $post['sf_period'] ) : $gezeigt;
		$antwort  = static fn( string $tun, string $monat ): array => array(
			'tun'     => $tun,
			'monat'   => $monat,
			'gezeigt' => $gezeigt,
		);
		if ( isset( $post['sf_zeigen'] ) ) {
			return $antwort( 'zeigen', $gewaehlt );
		}
		if ( 1 !== preg_match( '/^\d{4}-\d{2}$/', $gezeigt ) ) {
			return $antwort( 'ungueltig', $gezeigt );
		}
		if ( $gewaehlt !== $gezeigt ) {
			return $antwort( 'abweichung', $gewaehlt );
		}
		if ( ! in_array( $gezeigt, $months, true ) ) {
			return $antwort( 'fremd', $gezeigt );
		}
		return $antwort( 'erstellen', $gezeigt );
	}

	/**
	 * Der Satz fuer einen Monat, den das Formular nicht mitgebracht hat
	 * (Befund G3-09).
	 *
	 * Fuenf Rueckwege dieses Reiters kommen hier an - der Lauf, die beiden
	 * Freigaben und ihre Ruecknahmen (Paket 3, [812]). Fuenf Fassungen
	 * desselben Satzes waeren die naechste Quelle von Drift, also steht er
	 * einmal da. Er beantwortet die
	 * drei Fragen: was passiert ist, dass nichts geaendert wurde, und was zu
	 * tun ist.
	 */
	private static function unvollstaendiger_monat(): string {
		return __( 'Die Aktion wurde nicht ausgeführt: Die Seite hat keinen gültigen Monat mitgeschickt. Es wurde nichts geändert und kein Buchungsstapel erzeugt. Wählen Sie oben den Monat noch einmal und versuchen Sie es erneut.', 'saldofest' );
	}

	/**
	 * Und der Weg zurueck (Befund G3-09).
	 *
	 * Eine Freigabe, die sich nicht zuruecknehmen laesst, ist keine
	 * Entscheidung, sondern eine Einbahnstrasse - und `ExportWaivers::remove()`
	 * stand seit A22b-02 da, ohne dass das Produkt sie je gerufen haette.
	 *
	 * Ohne Rueckfrage, mit Absicht: Das Zuruecknehmen fuehrt in den
	 * VORSICHTIGEREN Zustand zurueck (der Monat ist danach wieder blockiert),
	 * und ein Klick, der nichts verliert, braucht keine zweite Frage.
	 */
	public static function unwaive_r6(): void {
		check_admin_referer( 'saldofest_unwaive_r6' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'export' );
		}
		$period = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['period'] ) ) : '';
		if ( 1 !== preg_match( '/^\d{4}-\d{2}$/', $period ) ) {
			Flash::set( 'export', self::unvollstaendiger_monat() );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_error'  => '1',
					)
				)
			);
			exit;
		}
		ExportWaivers::remove( $period, 'R6' );
		Log::info(
			'export_waiver_withdrawn',
			'The merchant took back the waiver for a blocking checklist rule.',
			array(
				'period' => $period,
				'code'   => 'R6',
			)
		);
		wp_safe_redirect(
			AdminPage::url(
				'export',
				array(
					'sf_period'   => $period,
					'sf_unwaived' => 'R6',
				)
			)
		);
		exit;
	}

	/**
	 * Run the export for the posted period and redirect with the outcome.
	 */
	public static function run(): void {
		// Nonce and capability first, for every button of the month form - also for "Monat anzeigen", which only shows
		// another month. A page that was open too long is sent back to the tab with a sentence (`Guard::nonce_geprueft()`).
		check_admin_referer( 'saldofest_run_export' );
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'export_erstellen' );
		}
		$months = ExportService::selectable_months();
		// Only the three fields of the month form are read here: the selection, the month the page shows, and the button
		// "Monat anzeigen". None of them is typed.
		$felder = array();
		foreach ( array( 'period', 'sf_period', 'sf_zeigen' ) as $feld ) {
			if ( isset( $_POST[ $feld ] ) ) {
				$felder[ $feld ] = sanitize_text_field( wp_unslash( $_POST[ $feld ] ) );
			}
		}
		$absicht = self::absicht( $felder, $months );
		if ( 'zeigen' === $absicht['tun'] ) {
			// "Monat anzeigen" changes nothing: it leads to the chosen month, and a month outside the selection says so there.
			wp_safe_redirect( AdminPage::url( 'export', array( 'sf_period' => $absicht['monat'] ) ) );
			exit;
		}
		$period = $absicht['gezeigt'];
		if ( 'abweichung' === $absicht['tun'] ) {
			// Paket 3 ([821], LGP-0227-023, LGP-2362-002): In der Auswahl stand ein anderer Monat als der, den die Seite
			// zeigte. Kein Stapel - der Haendler sieht den gewaehlten Monat mit seiner Pruefliste und entscheidet dort.
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period'     => $absicht['monat'],
						'sf_abweichung' => $period,
					)
				)
			);
			exit;
		}
		if ( 'fremd' === $absicht['tun'] ) {
			// Paket 3 ([821], LGP-5151-018): ein Monat ausserhalb der Auswahl - aus einem Tab, der ueber den Monatswechsel
			// offen stand, oder einem Lesezeichen. Der Lauf sagte bis dahin „blockiert“ neben der Pruefliste eines anderen
			// Monats.
			Flash::set( 'export', __( 'Es wurde kein Buchungsstapel erstellt.', 'saldofest' ) . ' ' . ExportPage::fremder_monat_satz( $period, $months ) );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $months[0],
						'sf_error'  => '1',
					)
				)
			);
			exit;
		}
		if ( 'ungueltig' === $absicht['tun'] ) {
			// Befund G3-09, dieselbe Bauart wie in `waive_r6()`: Hier stand
			// ein nacktes `AdminPage::url( 'export' )` - ohne Satz und ohne
			// Monat. Der Haendler landete im zuletzt abgeschlossenen Monat,
			// sah eine unveraenderte Seite und wusste nicht, ob sein Klick
			// etwas getan hat.
			Flash::set( 'export', self::unvollstaendiger_monat() );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_error'  => '1',
					)
				)
			);
			exit;
		}

		// Paket 2, Schritt 6.8 (LGP-0417-023): Hat die App den Monat zugestellt oder stellt ihn zu, braucht der Export das
		// Haekchen aus dem Kasten - der Satz dort sagt, was die Kanzlei schon hat.
		$kanzlei_hat = ExportPage::kanzlei_hat( $period, \Saldofest\Sync\Rueckkanal::dienst( $period ), \Saldofest\Export\ExportsRepo::next_run_number( $period ) );
		if ( '' !== $kanzlei_hat && empty( $_POST['sf_kanzlei_weiss'] ) ) {
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period'              => $period,
						'sf_kanzlei_bestaetigen' => '1',
					)
				)
			);
			exit;
		}

		// Paket 3 (LGP-0421-011, [829]): Buchte der letzte Lauf dieses Monats in einem anderen Kontenrahmen oder einer anderen
		// Sachkontenlaenge, braucht ein neuer das Haekchen aus dem Kasten - er bucht mit den Konten von heute, und fuer den
		// Mandanten, der den Monat gebucht hat, ist das eine andere Buchfuehrung.
		$kopf = \Saldofest\Export\Kopfvergleich::vergleich(
			\Saldofest\Export\Kopfvergleich::des_laufs( \Saldofest\Export\ExportsRepo::newest_for_period( $period ) ),
			\Saldofest\Settings::all()
		);
		if ( true === $kopf['rahmen_anders'] && empty( $_POST['sf_rahmen_weiss'] ) ) {
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period'             => $period,
						'sf_rahmen_bestaetigen' => '1',
					)
				)
			);
			exit;
		}

		// Befund I-4: a month with thousands of orders builds thousands of
		// booking lines in one request. WordPress' own admin ceiling is the
		// right one to ask for; a host that refuses it stays refused.
		wp_raise_memory_limit( 'admin' );

		// Befund A1-06: and the same for time. The export had memory
		// protection and none at all for the clock - a host with
		// max_execution_time = 30 kills a thousand-order run in the middle,
		// with nothing on the screen to say why. A host that refuses this
		// stays refused. What carries the month then is the step budget: the
		// month state is computed in steps of at most half the host's
		// max_execution_time (`Monatsstand\Schrittbudget`, [759]), so the export
		// itself only writes lines that are already computed. Paket 3
		// (LGP-5053-007, [818]): hier stand, ExportService sage die Weigerung
		// VOR dem Start (F-P15) - F-P15 prueft nur den Speicher.
		if ( function_exists( 'set_time_limit' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- safe_mode hosts raise a warning here; the refusal is handled below, not by the notice.
			@set_time_limit( 0 );
		}

		try {
			// Paket 3 (LGP-0421-011, [829]): die Nummern von heute nur, wenn der Haendler sie im Kasten gewaehlt hat.
			$result = ExportService::run( $period, ! empty( $_POST['sf_kopf_heute'] ) );
		} catch ( \RuntimeException $e ) {
			if ( 'month_unchanged' === $e->getMessage() ) {
				// Paket 2, Schritt 6.8 (LGP-0300-002): kein Fehler - derselbe Inhalt schreibt keinen zweiten Lauf.
				wp_safe_redirect(
					AdminPage::url(
						'export',
						array(
							'sf_period'       => $period,
							'sf_unveraendert' => '1',
						)
					)
				);
				exit;
			}
			if ( 'month_state_computing' === $e->getMessage() ) {
				// Bauplan 3.8 (3a): kein Fehler. Der Monat hatte sich seit der Pruefliste geaendert (oder war noch nicht
				// fertig) und rechnet im Budget weiter; der Reiter zeigt den Fortschritt, und der Stapel entsteht mit dem
				// naechsten Klick - nie von selbst.
				wp_safe_redirect(
					AdminPage::url(
						'export',
						array(
							'sf_period'  => $period,
							'sf_check'   => '1',
							'sf_rechnet' => '1',
						)
					)
				);
				exit;
			}
			$message = self::message_for( $e->getMessage() );
			// The message of THIS branch is a stable code, not free text, so
			// it may travel into the context and onto the surface (6-6). The
			// ExtfException branch below deliberately does not: its message
			// carries the order number.
			Log::error(
				'export_failed',
				$e->getMessage(),
				array(
					'period' => $period,
					'reason' => $e->getMessage(),
				)
			);
			// Befund 6-16: the sentence stays on the server; the address bar
			// carries a flag, not a text somebody else could write.
			Flash::set( 'export', $message );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_error'  => '1',
					)
				)
			);
			exit;
		} catch ( \Saldofest\Extf\ExtfException $e ) {
			Log::error( 'export_failed', $e->getMessage(), array( 'period' => $period ) );
			// One sentence per CAUSE (Befund A1-12). This used to be
			// invariant_text() for every rejection the EXTF layer raises -
			// sixteen line rules and nine header rules, all answered with
			// "eine interne Kontrollrechnung ist nicht aufgegangen", and none
			// of them is one.
			Flash::set( 'export', \Saldofest\Checks\PipelineMessages::for_error( $e ) );
			wp_safe_redirect(
				AdminPage::url(
					'export',
					array(
						'sf_period' => $period,
						'sf_error'  => '1',
					)
				)
			);
			exit;
		}

		// The review callout is armed here, in a nonce-checked handler, and
		// not by the page that shows it (Befund B-9).
		SupportActions::arm_review();

		wp_safe_redirect(
			AdminPage::url(
				'export',
				array(
					'sf_period'  => $period,
					'sf_created' => $result['id'],
				)
			)
		);
		exit;
	}

	/**
	 * User-facing messages for the typed failure codes (Fehlerkatalog 6.1).
	 *
	 * @param string $code Failure code from ExportService.
	 */
	private static function message_for( string $code ): string {
		switch ( $code ) {
			case 'disk_full':
				// LGP-0221-003: Ein volles Kontingent ist keine Frage der Rechte. Bis zum 17.10.2026 stand dafuer der Satz
				// darunter, und der Hoster fand die Rechte in Ordnung. Den Platz nimmt vor allem das Belegbilder-Paket je
				// Lauf ein - der Satz nennt den Ort, an dem der Haendler selbst Platz schaffen kann.
				return __( 'Der Buchungsstapel konnte nicht gespeichert werden, weil auf dem Server kein Speicherplatz mehr frei ist. Es wurde nichts erzeugt, und an Ihren Bestellungen hat sich nichts geändert. Geben Sie Speicherplatz frei — zum Beispiel alte Sicherungen oder nicht mehr benötigte Medien — oder bitten Sie Ihren Hoster, das Kontingent zu erhöhen. Danach erstellen Sie den Stapel erneut.', 'saldofest' );
			case 'temp_not_writable':
				// LGP-0221-003: der Speicherstrom des Schreibers (`php://temp`) - er liegt im temporaeren Verzeichnis
				// des Servers, nicht unter wp-content/uploads. Schreibrechte dort waeren der falsche Rat.
				return __( 'Der Buchungsstapel konnte nicht erstellt werden, weil der Server keinen temporären Speicher bereitstellt. Es wurde nichts erzeugt. Bitten Sie Ihren Hoster zu prüfen, ob das temporäre Verzeichnis von PHP (upload_tmp_dir bzw. sys_temp_dir) beschreibbar ist und Platz hat.', 'saldofest' );
			case 'uploads_not_writable':
			case 'uploads_dir_error':
				// Befund R-028: Hier stand „Die Exportdatei". Der Wortschatz
				// kennt fuer diese Datei EIN Wort - „Buchungsstapel" -, und
				// „Export" ist die Handlung und der Reiter. Drei Woerter fuer
				// eine Sache waren es, bis auf diesen Satz.
				return __( 'Der Buchungsstapel konnte nicht gespeichert werden, weil das Uploads-Verzeichnis nicht beschreibbar ist. Es wurde nichts erzeugt. Bitten Sie Ihren Hoster, Schreibrechte für wp-content/uploads zu prüfen.', 'saldofest' );
			case 'no_orders':
				// LGP-5156-002 ([818]): auch ein Monat nur aus 0-€-Bestellungen - er hat Bestellungen, aber keine Buchung.
				return __( 'Im gewählten Monat gibt es nichts zu buchen: Keine Bestellung und keine Erstattung erzeugt eine Buchungszeile. Wählen Sie einen anderen Monat.', 'saldofest' );
			case 'memory_limit_too_low':
				// Named before anything is produced (F-P15), so the merchant
				// gets a sentence instead of a blank page halfway through. The
				// limit is the one in force after WordPress raised it for the
				// admin, in the form a host recognises ("64 MB", not "64M").
				return sprintf(
					/* translators: 1: total memory PHP may use here, e.g. "128 MB". 2: required free memory, e.g. "32 MB". */
					__( 'Der Export wurde nicht gestartet: PHP darf auf diesem Server insgesamt %1$s Arbeitsspeicher nutzen, und davon ist zu wenig frei. Ein Export braucht bis zu %2$s — auch in einem Monat mit 10.000 Bestellungen, weil Saldofest den Monat in Abschnitten rechnet. Bitten Sie Ihren Hoster, memory_limit zu erhöhen; danach läuft der Export ohne weitere Änderung.', 'saldofest' ),
					self::speicher_text( (string) ini_get( 'memory_limit' ) ),
					self::speicher_text( (string) \Saldofest\Export\ExportService::MEMORY_HEADROOM_BYTES )
				);
			case 'export_running':
				// F-P13: not silence. A second click that appears to do
				// nothing is the state this pass exists to remove.
				return __( 'Für diesen Monat läuft bereits ein Export. Warten Sie einen Moment und laden Sie die Seite neu — die fertige Datei erscheint dann unter „Frühere Exporte“.', 'saldofest' );
			case 'checklist_blocked':
				// Befund G3-08: Wortgleich mit `ExportPage::sperrgrund()` -
				// derselbe Fehlerkatalog-Kode (F-P06), derselbe Satz. Hier
				// stand „die rot markierten Punkte"; die Statusspalte der
				// Pruefliste druckt „Blockiert", und ein Satz, der auf eine
				// Farbe zeigt, ist fuer einen farbenblinden Haendler
				// woertlich nicht aufloesbar.
				return __( 'Der Export ist blockiert, bis die in der Prüfliste als „Blockiert“ gekennzeichneten Punkte behoben sind — so vermeiden Sie fehlerhafte Buchungen.', 'saldofest' );
			case 'fpdf_missing':
				return __( 'Die PDF-Bibliothek des Plugins fehlt — die Auslieferung ist unvollständig, das passiert bei einem abgebrochenen Upload. Es wurde nichts geändert und kein Stapel erzeugt. Spielen Sie das Original-Paket erneut ein: unter Plugins → Neues Plugin hinzufügen → Plugin hochladen, dann „Aktuelle Version durch hochgeladene ersetzen“ – löschen Sie das Plugin vorher nicht, das trennt die Verbindung zur Saldofest-App. Beim Ersetzen bleiben Ihre Einstellungen erhalten.', 'saldofest' );

			// Paket 3 (LGP-0223-011, [818]): Hier stand ein Satz zu `zip_extension_missing` (Befund C8-8). Den Code
			// faengt `ExportService` beim Paketbau selbst und macht daraus die Warnung `package_failed_hint()` - hierher
			// kam er nie, und der Satz behauptete einen fertigen Stapel, wo er im erreichbaren Fall gar nicht stimmte.
			case 'month_state_unsteady':
				// Paket 2, Bauplan 3.7: Der Monat aenderte sich schneller, als er gerechnet wurde (DECISIONS [755]).
				return __( 'Dieser Monat hat sich während der Berechnung mehrmals geändert – zum Beispiel, weil gerade viele Bestellungen eintreffen oder ein anderes Plugin sie überarbeitet. Es wurde nichts erzeugt. Versuchen Sie es in ein paar Minuten erneut.', 'saldofest' );
			case 'month_state_changed':
				// Paket 2, Bauplan 3.7: Die geschriebenen Zeilen waren nicht die gerechneten - der Stapel wird nie gezeigt.
				return __( 'Während der Buchungsstapel geschrieben wurde, hat sich der Monat geändert. Es ist keine Datei entstanden. Laden Sie die Seite neu und erstellen Sie den Stapel erneut.', 'saldofest' );
			default:
				return __( 'Der Buchungsstapel konnte nicht erstellt werden. Es ist keine halbfertige Datei entstanden, und an Ihren Bestellungen hat sich nichts geändert — Sie können es erneut versuchen. Bleibt es dabei, stehen die Einzelheiten im Ereignisprotokoll unter Hilfe & Diagnose.', 'saldofest' );
		}
	}

	/**
	 * A memory size in megabytes, as a host writes it: "64M" -> "64 MB",
	 * "1G" -> "1.024 MB", "268435456" -> "256 MB"; "-1" means no limit.
	 *
	 * @param string $wert Value of memory_limit, or a byte count.
	 */
	public static function speicher_text( string $wert ): string {
		$wert = trim( $wert );
		if ( '-1' === $wert ) {
			return __( 'unbegrenzt viel', 'saldofest' );
		}
		if ( 1 !== preg_match( '/^(\d+)\s*([kmg]?)/i', $wert, $teile ) ) {
			return $wert;
		}
		$faktor = array(
			''  => 1,
			'k' => 1024,
			'm' => 1048576,
			'g' => 1073741824,
		);
		$bytes  = (int) $teile[1] * $faktor[ strtolower( $teile[2] ) ];
		return \Saldofest\Format::count( (int) round( $bytes / 1048576 ) ) . ' MB';
	}
}
