<?php
/**
 * Activation assistant of the invoice tab, 3 steps (Blaupause 3.16).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Invoice\ConflictDetection;
use Saldofest\Invoice\InvoiceSettings;
use Saldofest\Invoice\Numbering;
use Saldofest\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the three assistant steps. Budget: <= 9 user actions when every
 * proposal is accepted. Step 1 is the only place in the product without a
 * default (conflict decision, Blaupause 3.16).
 */
final class InvoiceAssistant {

	public const STEP_OPTION = 'saldofest_invoice_assistant_step';

	/**
	 * Current assistant step (1-3; 0 = not started).
	 */
	public static function step(): int {
		return (int) get_option( self::STEP_OPTION, 0 );
	}

	/**
	 * Welche Schritte dieser Shop wirklich zu sehen bekommt.
	 *
	 * BEFUND P-3-012: SCHRITT 1 FRAGTE BEI FAST JEDEM HAENDLER NICHTS.
	 *
	 * Fand `ConflictDetection::detect()` kein zweites Rechnungs-Plugin - der
	 * grosse Normalfall -, zeigte der Assistent trotzdem einen ganzen
	 * Bildschirm: Schrittleiste, ein Feststellungssatz („Kein anderes
	 * Rechnungs-Plugin aktiv.") und ein Knopf „Weiter zu Schritt 2". Der
	 * Klassenkommentar setzt sich ein Budget von hoechstens neun Klicks; einer
	 * davon bestaetigte, dass nichts zu entscheiden war.
	 *
	 * Findet sich ein fremdes Plugin, bleibt alles wie zuvor - dann ist die
	 * Frage echt und der Schritt verdient seinen Platz.
	 *
	 * Rein, damit die Regel ohne WordPress gegen den Zustand gehalten werden
	 * kann.
	 *
	 * @param bool $konflikt Ob ein fremdes Rechnungs-Plugin gefunden wurde.
	 * @return list<int> Die internen Schrittnummern, in Reihenfolge.
	 */
	public static function schritte( bool $konflikt ): array {
		return $konflikt ? array( 1, 2, 3 ) : array( 2, 3 );
	}

	/**
	 * Die Nummer, die auf dem Bildschirm steht.
	 *
	 * Die internen Nummern bleiben, wo sie sind - `sf_step`, die gespeicherte
	 * Fortschrittszahl und der Speicher-Handler rechnen weiter mit 1 bis 3.
	 * Gezaehlt wird, was der Haendler sieht: Sonst laese er „Schritt 2 von 3"
	 * als ersten Bildschirm und suchte den ersten.
	 *
	 * @param int  $step     Interne Schrittnummer.
	 * @param bool $konflikt Ob ein fremdes Rechnungs-Plugin gefunden wurde.
	 */
	public static function anzeige_nummer( int $step, bool $konflikt ): int {
		$stelle = array_search( $step, self::schritte( $konflikt ), true );
		return false === $stelle ? 1 : (int) $stelle + 1;
	}

	/**
	 * Der Schritt, mit dem dieser Shop anfaengt (Befund P-3-012).
	 */
	public static function erster_schritt(): int {
		return (int) self::schritte( array() !== ConflictDetection::detect() )[0];
	}

	/**
	 * Das Land des Shops als Laendercode (Befund P-3-015).
	 *
	 * WooCommerce speichert Land und Bundesland in einem Feld („DE:BE"). Bis
	 * zum 21.09.2026 waren Strasse, PLZ und Ort aus dem Shop vorbelegt und
	 * das vierte Adressfeld fiel auf eine Konstante zurueck - obwohl die
	 * Auskunft danebenlag.
	 *
	 * Rein, und bewusst streng: Was kein Code der Norm ist, wird nicht
	 * geraten, sondern faellt auf `DE` zurueck.
	 *
	 * @param string $option Wert von `woocommerce_default_country`.
	 */
	public static function land_aus_shop( string $option ): string {
		$teile = explode( ':', trim( $option ) );
		$code  = strtoupper( trim( (string) $teile[0] ) );
		return 1 === preg_match( '/^[A-Z]{2}$/', $code ) ? $code : 'DE';
	}

	/**
	 * Die Bankverbindung, die der Shop schon kennt (Befund G3-22).
	 *
	 * IBAN, BIC UND KONTOINHABER STANDEN LEER DA, obwohl jeder Shop, der
	 * Vorkasse oder Kauf auf Rechnung anbietet, sie unter *WooCommerce →
	 * Einstellungen → Zahlungen → Überweisung* hinterlegt hat. Strasse, PLZ,
	 * Ort und Land kommen aus dem Shop; ausgerechnet die drei Felder, bei
	 * denen ein Tippfehler teuer ist, mussten abgetippt werden - eine
	 * falsche IBAN steht danach auf jeder Rechnung, und das Geld kommt nicht
	 * an.
	 *
	 * Rein wie `land_aus_shop()` darueber: Der rohe Optionswert geht hinein,
	 * die drei Werte kommen heraus. Die Option gehoert einem fremden Plugin
	 * und kann alles enthalten - deshalb wird jeder Eintrag geprueft, statt
	 * ihm zu glauben.
	 *
	 * Genommen wird der ERSTE Eintrag mit einer gefuellten IBAN: Ein Konto
	 * ohne IBAN ist fuer eine E-Rechnung keine Bankverbindung (der Zahlweg
	 * traegt sie), und WooCommerce erlaubt mehrere Zeilen, von denen die
	 * ersten leer angelegt sein koennen. Die Leerzeichen fallen weg, weil
	 * der Assistent die IBAN beim Speichern ohnehin so ablegt.
	 *
	 * @param array<mixed> $konten Rohwert von `woocommerce_bacs_accounts`.
	 * @return array{iban: string, bic: string, account_holder: string}
	 */
	public static function bank_aus_shop( array $konten ): array {
		$leer = array(
			'iban'           => '',
			'bic'            => '',
			'account_holder' => '',
		);
		foreach ( $konten as $konto ) {
			if ( ! is_array( $konto ) ) {
				continue;
			}
			$iban = str_replace( ' ', '', trim( (string) ( $konto['iban'] ?? '' ) ) );
			if ( '' === $iban ) {
				continue;
			}
			return array(
				'iban'           => $iban,
				'bic'            => trim( (string) ( $konto['bic'] ?? '' ) ),
				// WooCommerce nennt den Kontoinhaber `account_name`.
				'account_holder' => trim( (string) ( $konto['account_name'] ?? '' ) ),
			);
		}
		return $leer;
	}

	/**
	 * Was das bisherige Rechnungs-Plugin zuletzt vergeben hat - oder '' (Paket 4, LGP-0425-008). Rein bis auf die
	 * Uebersetzung.
	 *
	 * @param array{nummer: string, plugin: string}|null $letzte `ConflictDetection::letzte_fremde_nummer()`.
	 */
	public static function fremde_nummer_satz( ?array $letzte ): string {
		if ( null === $letzte ) {
			return '';
		}
		return sprintf(
			/* translators: 1: name of the other invoicing plugin, 2: its last invoice number */
			__( '%1$s hat zuletzt die Nummer %2$s vergeben. Wählen Sie eine Startnummer darüber oder ein eigenes Präfix – keine Rechnungsnummer darf es zweimal geben.', 'saldofest' ),
			$letzte['plugin'],
			$letzte['nummer']
		);
	}

	/**
	 * Der Satz, wenn die Block-Kasse die Felder nicht bekommen kann (Paket 4, LGP-0220-002) - im Assistenten und in den
	 * Einstellungen unter dem Schalter, den er betrifft.
	 */
	public static function blockkasse_hinweis(): void {
		$satz = \Saldofest\Invoice\Triggers::blockkasse_ohne_felder();
		if ( null !== $satz ) {
			echo '<div class="notice notice-warning inline" style="margin:8px 0;padding:4px 12px"><p>' . esc_html( $satz ) . '</p></div>';
		}
	}

	/**
	 * Der Hinweis, wenn der Shop in einer anderen Waehrung als Euro rechnet (Paket 4, LGP-0426-006). Rein bis auf die
	 * Uebersetzung.
	 *
	 * @param string $waehrung ISO-Kuerzel der Shopwaehrung.
	 */
	public static function waehrung_satz( string $waehrung ): string {
		return sprintf(
			/* translators: %s: ISO currency code of the shop */
			__( 'Ihr Shop rechnet in %1$s ab. Saldofest stellt Rechnungen nur in Euro aus: Bestellungen in %1$s bekommen keine Rechnung von Saldofest und stehen danach unter „Ohne Rechnung geblieben“ – mit dem Weg, sie außerhalb abzurechnen. Verkaufen Sie auch in Euro, gilt das nur für die übrigen Bestellungen.', 'saldofest' ),
			$waehrung
		);
	}

	/**
	 * Render one step.
	 *
	 * Which step is on screen is display state and comes from the caller
	 * (Befund B-9): before Paket 12a a plain GET with ?sf_step= wrote the
	 * stored progress, so opening a link changed something. Progress is
	 * written where it is earned - in the save handler.
	 *
	 * @param int $step Step to show, 1-3.
	 */
	public static function render( int $step ): void {
		$konflikt = array() !== ConflictDetection::detect();
		$schritte = self::schritte( $konflikt );
		$step     = max( 1, min( 3, $step ) );
		// Befund P-3-012: Wer einen Schritt aufruft, den dieser Shop gar nicht
		// hat, landet auf dem ersten, den er hat - statt auf einem Bildschirm
		// mit nichts darauf.
		if ( ! in_array( $step, $schritte, true ) ) {
			$step = (int) $schritte[0];
		}
		$anzeige = self::anzeige_nummer( $step, $konflikt );
		$invalid = isset( $_GET['sf_invalid'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		// Paket 4 (LGP-5150-008): Der Entwurf wird IMMER gelesen - wie im Einrichtungsassistenten seit B-C2. Bisher nur mit
		// `sf_invalid`: Wer zurueckblaetterte oder kurz in einen anderen Reiter sah, fand die gespeicherten Werte vor, ohne
		// Hinweis, dass seine Eingaben verworfen waren. Die Befunde gehoeren nur zur Seite direkt nach der Ablehnung.
		$draft = FormState::draft( 'inv-assistant-' . $step );
		if ( ! $invalid ) {
			$draft['errors'] = array();
		}

		echo '<div class="card" style="max-width:860px;padding:24px;margin-top:16px">';
		// Paket 4 (LGP-0426-006): Rechnet der Shop selbst nicht in Euro, bekaeme keine Bestellung eine Rechnung - das steht
		// vor dem ersten Schritt, nicht erst unter „Ohne Rechnung geblieben“.
		$waehrung = function_exists( 'get_woocommerce_currency' ) ? strtoupper( (string) get_woocommerce_currency() ) : 'EUR';
		if ( '' !== $waehrung && 'EUR' !== $waehrung ) {
			echo '<div class="notice notice-warning inline" style="margin:0 0 16px;padding:8px 12px"><p style="margin:0">' . esc_html( self::waehrung_satz( $waehrung ) ) . '</p></div>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'saldofest_inv_assistant_' . $step );
		echo '<input type="hidden" name="action" value="saldofest_inv_assistant_save" />';
		echo '<input type="hidden" name="step" value="' . esc_attr( (string) $step ) . '" />';
		// Die Eingabetaste in einem Textfeld drueckt den ERSTEN Absenden-Knopf des Formulars. Seit Leiste und „Zurueck“
		// Knoepfe sind, waere das ein Schritt zurueck - der unsichtbare „Weiter“ hier vorn nimmt ihn auf.
		echo '<button type="submit" class="screen-reader-text" tabindex="-1" aria-hidden="true">' . esc_html__( 'Weiter', 'saldofest' ) . '</button>';
		// Gang 4: wie die Schrittleiste des Einrichtungsassistenten ([579]) -
		// bricht am Telefon um und sagt dem Vorleser, wo Markus steht.
		echo '<ol class="sf-schritte" aria-label="' . esc_attr__( 'Schritte der Einrichtung', 'saldofest' ) . '">';
		$labels = array(
			1 => __( 'Zuständigkeit', 'saldofest' ),
			2 => __( 'Rechnungsangaben', 'saldofest' ),
			3 => __( 'Ausstellung', 'saldofest' ),
		);
		// Befund 6-21: the stepper was three pieces of text. A step already
		// behind you is reachable in one click now - forward is not, because
		// forward is where the input still has to be checked.
		//
		// Paket 4 (LGP-5150-008): Die Spruenge waren Links - ein Klick warf alles weg, was auf dem Schritt stand. Sie sind
		// jetzt Absenden-Knoepfe mit Ziel (`sf_ziel`), wie im Einrichtungsassistenten seit B-C1: Das Getippte bleibt als
		// Entwurf liegen, gespeichert wird nichts.
		foreach ( $schritte as $number ) {
			$nummer = self::anzeige_nummer( $number, $konflikt );
			$titel  = $nummer . ' · ' . $labels[ $number ];
			echo '<li' . ( $number === $step ? ' aria-current="step"' : '' ) . '>';
			if ( $number < $step ) {
				echo '<button type="submit" name="sf_ziel" value="' . esc_attr( (string) $number ) . '" class="button-link">' . esc_html( $titel ) . '</button>';
			} else {
				echo esc_html( $titel );
			}
			echo '</li>';
		}
		echo '</ol>';
		FormRender::summary( $draft['errors'], $draft['restored'], $invalid );

		switch ( $step ) {
			case 1:
				self::step_zustaendigkeit( $draft['values'], $draft['errors'] );
				break;
			case 2:
				self::step_rechnungsangaben( $anzeige, $draft['values'], $draft['errors'] );
				break;
			case 3:
				self::step_ausstellung( $anzeige, $draft['values'], $draft['errors'] );
				break;
		}

		echo '<p style="margin-top:24px">';
		$stelle = (int) array_search( $step, $schritte, true );
		if ( $stelle > 0 ) {
			// Paket 4 (LGP-5150-008): „Zurueck“ war ein Link im Formular - ein Klick, und die IBAN, die USt-IdNr. und die
			// Kontaktangaben, die gerade getippt waren, waren weg.
			echo '<button type="submit" name="sf_ziel" value="' . esc_attr( (string) $schritte[ $stelle - 1 ] ) . '" class="button">' . esc_html__( 'Zurück', 'saldofest' ) . '</button> ';
		}
		if ( 3 === $step ) {
			echo '<button type="submit" class="button button-primary">' . esc_html__( 'Testrechnung erzeugen', 'saldofest' ) . '</button>';
		} else {
			echo '<button type="submit" class="button button-primary">' . esc_html(
				sprintf(
					/* translators: %d: next step number */
					__( 'Weiter zu Schritt %d', 'saldofest' ),
					$anzeige + 1
				)
			) . '</button>';
		}
		echo '</p>';
		// Befund 6-21: Schritt 3 baut die Testrechnung - ein zweiter Klick war ein zweiter, paralleler Bau (ohne Nummer;
		// eine Nummer zieht erst die echte Rechnung).
		//
		// Paket 4 (LGP-2113-001): Das Skript stand INNERHALB des Absatzes mit den Knoepfen. Es nimmt sein Formular aus
		// dem Elternknoten des Skripts - das war das `<p>`, und das `submit`-Ereignis erreicht ein Kind des
		// Formulars nie. Die Sperre war also nie wirksam. Sie steht jetzt direkt im Formular.
		FormRender::submit_guard(
			3 === $step
				? __( 'Wird erzeugt …', 'saldofest' )
				: __( 'Wird gespeichert …', 'saldofest' )
		);
		echo '</form>';
		self::abbrechen_formular();
		echo '</div>';
	}

	/**
	 * Der Ausgang aus dem Assistenten (Paket 4, LGP-0232-026).
	 *
	 * Nach dem ersten gespeicherten Schritt zeigte der Reiter nur noch den Assistenten - ohne „Abbrechen“, ohne Weg in
	 * den Leerzustand. Wer die E-Rechnung nur ansehen wollte, sah dauerhaft ein halbes Formular, und was schon
	 * gespeichert war (etwa der Haken „Kleinunternehmer“), wirkte weiter. Hier endet die Einrichtung bewusst - auf Wunsch
	 * samt den bis dahin gespeicherten Rechnungsangaben, solange es keine ausgestellte Rechnung gibt.
	 */
	private static function abbrechen_formular(): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:16px;padding-top:12px;border-top:1px solid #dcdcde">';
		wp_nonce_field( 'saldofest_inv_assistant_cancel' );
		echo '<input type="hidden" name="action" value="saldofest_inv_assistant_cancel" />';
		if ( ! \Saldofest\Invoice\InvoicesRepo::gibt_es_welche() ) {
			echo '<p style="margin:0 0 8px"><label><input type="checkbox" name="sf_angaben_verwerfen" value="1" /> ' . esc_html__( 'Auch die bisher gespeicherten Rechnungsangaben verwerfen', 'saldofest' ) . '</label></p>';
		}
		echo '<button type="submit" class="button-link">' . esc_html__( 'Einrichtung abbrechen', 'saldofest' ) . '</button>';
		echo '<p class="description" style="margin:4px 0 0">' . esc_html__( 'Saldofest stellt dann keine Rechnungen aus; Export und Prüfliste arbeiten unverändert weiter. Sie können die Einrichtung jederzeit neu beginnen.', 'saldofest' ) . '</p>';
		FormRender::submit_guard( __( 'Wird abgebrochen …', 'saldofest' ) );
		echo '</form>';
	}

	/**
	 * Step 1: wer die Rechnungen des Shops kuenftig ausstellt - die einzige Frage des Produkts ohne Vorgabe
	 * (Blaupause 3.16).
	 *
	 * Paket 4 (LGP-0232-003): Hier stand `$dir = array_key_first( $found )` - Satz, Optionen, Haken und das versteckte
	 * Feld nannten nur das ERSTE erkannte Plugin. Die haeufigste Kombination deutscher Shops ist Germanized (Rechtstexte)
	 * plus „PDF Invoices & Packing Slips“ (Rechnungen); alphabetisch kommt Germanized zuerst, und das Plugin, das
	 * wirklich Rechnungen schrieb, wurde mit keinem Wort erwaehnt. Jetzt nennt der Schritt jedes erkannte Plugin, und
	 * jedes bekommt seinen eigenen Haken.
	 *
	 * Paket 4 (LGP-0232-023): Der Zweig „Kein anderes Rechnungs-Plugin aktiv.“ ist entfallen - ohne fremdes Plugin
	 * lenkt `render()` Schritt 1 auf den ersten vorhandenen um, er lief nie.
	 *
	 * @param array<string, mixed>  $values Submitted values (Befund I-1).
	 * @param array<string, string> $errors Findings per field.
	 */
	private static function step_zustaendigkeit( array $values, array $errors ): void {
		echo '<h2>' . esc_html__( 'Schritt 1 · Zuständigkeit', 'saldofest' ) . '</h2>';
		$found = ConflictDetection::detect();
		$namen = \Saldofest\Format::enumerate( array_values( $found ) );
		echo '<div class="notice notice-warning inline" style="padding:12px"><p>' . esc_html( self::zustaendigkeit_satz( $found ) ) . '</p></div>';
		// Paket 4 (LGP-5150-008): Wer zurueckblaettert, findet seine Entscheidung wieder - der Entwurf zuerst, dann das
		// Gespeicherte. Bisher stand hier nichts gewaehlt, und „Weiter“ wurde abgewiesen.
		$ack         = (array) ( InvoiceSettings::all()['conflict_ack'] ?? array() );
		$gespeichert = (string) ( $ack['decision'] ?? '' );
		$decision    = FormRender::value( $values, 'conflict_decision', $gespeichert );
		// Vorbelegt sind nur die Haken, die schon einmal bestaetigt wurden - ein seither neu erkanntes Plugin nicht.
		$frueher    = 'saldofest' === $gespeichert ? array_map( 'strval', (array) ( $ack['detected_plugins'] ?? array( (string) ( $ack['detected_plugin'] ?? '' ) ) ) ) : array();
		$bestaetigt = array_map( 'strval', (array) ( $values['conflict_confirmed'] ?? $frueher ) );
		// Paket 4 (LGP-0232-019): Eine Gruppe von Optionsfeldern bekommt ihre Frage als `legend` - ein Bildschirmleser las
		// sonst nur „… Optionsfeld, 1 von 2“. Der Fehlersatz haengt an jedem Feld der Gruppe (`aria-describedby`).
		echo '<fieldset style="margin:12px 0">';
		echo '<legend style="font-weight:600;margin-bottom:8px">' . esc_html__( 'Wer stellt die Rechnungen Ihres Shops künftig aus?', 'saldofest' ) . '</legend>';
		FormRender::message( $errors, 'conflict_decision', 'sf-conflict' );
		echo '<p><label><input type="radio" name="conflict_decision" id="sf-conflict" value="foreign_plugin"' . checked( $decision, 'foreign_plugin', false );
		FormRender::attrs_drucken( $errors, 'conflict_decision', 'sf-conflict' );
		echo ' /> <strong>' . esc_html(
			sprintf(
				/* translators: %s: plugin display name(s) */
				_n( '%s stellt weiterhin die Rechnungen aus', '%s stellen weiterhin die Rechnungen aus', count( $found ), 'saldofest' ),
				$namen
			)
		) . '</strong></label></p>';
		echo '<p><label><input type="radio" name="conflict_decision" value="saldofest"' . checked( $decision, 'saldofest', false );
		FormRender::attrs_drucken( $errors, 'conflict_decision', 'sf-conflict' );
		echo ' /> <strong>' . esc_html__( 'Saldofest übernimmt die Rechnungsstellung', 'saldofest' ) . '</strong></label></p>';
		echo '</fieldset>';
		echo '<fieldset style="margin:0 0 0 24px">';
		echo '<legend>' . esc_html__( 'Wenn Saldofest übernimmt:', 'saldofest' ) . '</legend>';
		foreach ( $found as $dir => $name ) {
			echo '<p><label><input type="checkbox" name="conflict_confirmed[]" value="' . esc_attr( (string) $dir ) . '"' . checked( in_array( (string) $dir, $bestaetigt, true ), true, false );
			FormRender::attrs_drucken( $errors, 'conflict_confirmed', 'sf-conflict-confirm' );
			echo ' /> ' . esc_html(
				sprintf(
					/* translators: %s: plugin display name */
					__( 'Ich habe die Rechnungsstellung in %s deaktiviert.', 'saldofest' ),
					$name
				)
			) . '</label></p>';
		}
		FormRender::message( $errors, 'conflict_confirmed', 'sf-conflict-confirm' );
		// Paket 4 (LGP-0295-014): Der Haken oben schaltet nur die Rechnungen des anderen Plugins ab - was es weiter liefert.
		echo '<p class="description">' . esc_html( self::weitere_dokumente_satz() ) . '</p>';
		echo '</fieldset>';
	}

	/**
	 * Was Saldofest nicht ausstellt - und wer es weiter liefert (Paket 4, LGP-0295-014). Rein.
	 *
	 * Wer von einem Rechnungs-Plugin wechselt, vermisste am ersten Tag Lieferschein, Proforma-Rechnung und
	 * Zahlungserinnerung: Kein Satz hatte gesagt, dass das bisherige Plugin sie weiter liefert, und wer es ganz
	 * abschaltete, merkte es im Lager. Dieselbe Grenze steht in `fixtures/claims/scope-limits.json`
	 * (`weitere-dokumente`).
	 */
	public static function weitere_dokumente_satz(): string {
		return __( 'Saldofest stellt Rechnungen und Stornorechnungen aus, keine weiteren Dokumente. Lieferscheine, Packzettel, Proforma-Rechnungen für Vorkasse und Zahlungserinnerungen liefert Ihr bisheriges Rechnungs-Plugin weiter: Lassen Sie es dafür aktiv und schalten Sie dort nur die Rechnungen ab.', 'saldofest' );
	}

	/**
	 * Der Satz ueber den erkannten Plugins in Schritt 1. Rein.
	 *
	 * Paket 4 (LGP-0302-020): Hier stand „zwei Systeme mit eigenen Nummernkreisen beschaedigen Ihre Buchfuehrung“. Das
	 * Recht sagt etwas anderes: Mehrere Nummernkreise sind erlaubt, wenn jede Nummer einmalig bleibt (UStAE 14.5 Abs. 10
	 * und 11). Was wirklich schadet, sind zwei Rechnungen zur selben Bestellung und derselbe Nummernkreis in zwei
	 * Systemen - das sagt der Satz jetzt.
	 *
	 * @param array<string, string> $found Verzeichnis => Name der aktiven Rechnungs-Plugins.
	 */
	public static function zustaendigkeit_satz( array $found ): string {
		return sprintf(
			/* translators: %s: plugin display name(s) */
			_n( '%s ist aktiv und kann Rechnungen ausstellen.', '%s sind aktiv und können Rechnungen ausstellen.', count( $found ), 'saldofest' ),
			\Saldofest\Format::enumerate( array_values( $found ) )
		) . ' ' . __( 'Entscheiden Sie, wer künftig die Rechnungen Ihres Shops ausstellt. Stellen zwei Systeme zur selben Bestellung je eine Rechnung aus, bekommt Ihre Kundschaft zwei Rechnungen; zählen beide im selben Nummernkreis, entstehen doppelte Nummern. Getrennte Nummernkreise mit eigenem Kürzel — etwa für Rechnungen außerhalb des Shops — sind erlaubt.', 'saldofest' );
	}

	/**
	 * Die Rechnungs-Plugins, deren Nummern Saldofest nicht kennt - Verzeichnis => Name (Paket 4, LGP-0232-003,
	 * LGP-0425-008).
	 *
	 * Bis hierher warnte Schritt 3 nur vor dem EINEN Plugin, das Schritt 1 gespeichert hatte - und gar nicht, wenn der
	 * Haendler ordentlich vorgegangen war: altes Plugin erst abschalten, dann Saldofest einrichten. Dann stellte
	 * niemand die Frage, und der Vorschlag hiess RE-2026-00001, auch wenn das alte Plugin im selben Jahr mit demselben
	 * Muster gezaehlt hatte. Gezaehlt werden jetzt die in Schritt 1 genannten und die installierten, aber abgeschalteten.
	 *
	 * @param array<string, mixed> $settings `InvoiceSettings::all()`.
	 * @return array<string, string>
	 */
	public static function vorgaenger( array $settings ): array {
		$known   = ConflictDetection::known_plugins();
		$liste   = array_map( 'strval', (array) ( $settings['conflict_ack']['detected_plugins'] ?? array() ) );
		$liste[] = (string) ( $settings['conflict_ack']['detected_plugin'] ?? '' );
		$out     = array();
		foreach ( array_filter( $liste ) as $dir ) {
			$out[ $dir ] = $known[ $dir ] ?? $dir;
		}
		if ( ! function_exists( 'get_plugins' ) && is_readable( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$installiert = function_exists( 'get_plugins' ) ? array_keys( (array) get_plugins() ) : array();
		return $out + self::installierte( $known, $installiert );
	}

	/**
	 * Welche der bekannten Rechnungs-Plugins installiert sind - aktiv oder nicht. Rein.
	 *
	 * @param array<string, string> $known       Verzeichnis => Name (`ConflictDetection::known_plugins()`).
	 * @param array<int, string>    $installiert Plugin-Dateien, wie `get_plugins()` sie als Schluessel fuehrt.
	 * @return array<string, string>
	 */
	public static function installierte( array $known, array $installiert ): array {
		$out = array();
		foreach ( $installiert as $datei ) {
			$dir = explode( '/', (string) $datei )[0];
			if ( isset( $known[ $dir ] ) ) {
				$out[ $dir ] = $known[ $dir ];
			}
		}
		return $out;
	}

	/**
	 * Step 2: paragraph-14 issuer data, prefilled from the shop settings.
	 *
	 * BEFUND P-3-015: FUENFZEHN FELDER OHNE GLIEDERUNG, UND ZWEI DAVON MIT
	 * EINER PFLICHT, UEBER DIE ERST SCHRITT 3 ENTSCHIED.
	 *
	 * „Telefon — Für XRechnung Pflicht" und „Rechnungs-E-Mail-Adresse — …
	 * für XRechnung Pflicht" standen hier, und ob XRechnung ueberhaupt
	 * gebraucht wird, entschied ein Haken im NAECHSTEN Schritt. Wer keine
	 * Behoerdenkunden hat, fuellte Felder aus Vorsicht; wer welche hat, erfuhr
	 * es erst spaeter und musste zurueck. Die Frage steht jetzt hier, ganz
	 * oben, und die abhaengigen Felder stehen unter ihrer eigenen
	 * Zwischenzeile.
	 *
	 * Dazu drei Zwischenzeilen statt einer flachen Liste: Fuenfzehn Zeilen
	 * bleiben fuenfzehn, aber sie werden zu vier Fragen statt fuenfzehn.
	 *
	 * @param int                   $anzeige Die Nummer, die auf dem Bildschirm steht.
	 * @param array<string, mixed>  $values  Submitted values (Befund I-1).
	 * @param array<string, string> $errors  Findings per field.
	 */
	private static function step_rechnungsangaben( int $anzeige, array $values, array $errors ): void {
		$settings = InvoiceSettings::all();
		$issuer   = (array) $settings['issuer'];
		// Paket 4 (LGP-0232-006): Hier stand der Seitentitel der Website als Firmenname - „Seifenliebe“ statt
		// „Seifenliebe Anna Muster e. K.“. Strasse, PLZ, Ort, Land und Bank kommen aus Angaben ueber das Unternehmen; der
		// Seitentitel ist eine Marke. Wer jeden Vorschlag uebernahm, schrieb ihn als Aussteller (BT-27) auf jede Rechnung.
		// Das Feld bleibt leer, und sein Hinweis sagt, was hineingehoert.
		if ( '' === (string) $issuer['street'] ) {
			$issuer['street'] = trim( (string) get_option( 'woocommerce_store_address', '' ) . ' ' . (string) get_option( 'woocommerce_store_address_2', '' ) );
		}
		if ( '' === (string) $issuer['postcode'] ) {
			$issuer['postcode'] = (string) get_option( 'woocommerce_store_postcode', '' );
		}
		if ( '' === (string) $issuer['city'] ) {
			$issuer['city'] = (string) get_option( 'woocommerce_store_city', '' );
		}
		if ( '' === (string) $issuer['country'] ) {
			$issuer['country'] = self::land_aus_shop( (string) get_option( 'woocommerce_default_country', '' ) );
		}
		// Befund G3-22: Was der Shop unter „Überweisung" hinterlegt hat,
		// tippt niemand ein zweites Mal ab. Gespeicherte Werte gewinnen; der
		// Vorschlag fuellt nur, was noch leer ist.
		$bank = self::bank_aus_shop( (array) get_option( 'woocommerce_bacs_accounts', array() ) );
		foreach ( $bank as $sf_feld => $sf_wert ) {
			if ( '' === (string) ( $issuer[ $sf_feld ] ?? '' ) ) {
				$issuer[ $sf_feld ] = $sf_wert;
			}
		}

		echo '<h2>' . esc_html(
			sprintf(
				/* translators: %d: step number as shown on screen */
				__( 'Schritt %d · Rechnungsangaben (§ 14 UStG)', 'saldofest' ),
				$anzeige
			)
		) . '</h2>';
		// Paket 4 (LGP-0232-016): Hier stand „Das Gesetz verlangt sie vollstaendig.“ - ueber einer BIC, einem Fusstext und
		// einem Kontaktblock, die sich selbst „optional“ und „freiwillig“ nennen.
		echo '<p>' . esc_html__( 'Diese Angaben stehen auf Ihren Rechnungen. Name, Anschrift und Steuernummer oder USt-IdNr. verlangt das Gesetz auf jeder Rechnung (§ 14 Abs. 4 UStG); die übrigen sind freiwillig oder nur in den genannten Fällen nötig.', 'saldofest' ) . '</p>';

		$xrech = array_key_exists( 'xrechnung', $values )
			? (bool) $values['xrechnung']
			: (bool) $settings['format']['xrechnung_for_public_buyers'];
		echo '<h3>' . esc_html__( 'Behördenkunden', 'saldofest' ) . '</h3>';
		echo '<p><label><input type="checkbox" id="sf-xrechnung" name="xrechnung" value="1"' . checked( true, $xrech, false );
		FormRender::attrs_drucken( $errors, 'xrechnung', 'sf-xrechnung' );
		echo ' /> ';
		echo esc_html__( 'Ich stelle Rechnungen an Behörden oder öffentliche Auftraggeber.', 'saldofest' ) . '</label></p>';
		FormRender::message( $errors, 'xrechnung', 'sf-xrechnung' );
		// Paket 4 (LGP-0232-018, LGP-6015-001): derselbe Satz wie in den Einstellungen - fuer wen die XRechnung entsteht,
		// und dass sie zu einer Behoerde ueber deren Portal kommt, nicht per E-Mail.
		echo '<p class="description">' . esc_html( Rechnungsfelder::hinweis( 'xrechnung' ) ) . '</p>';

		echo '<h3>' . esc_html__( 'Anschrift', 'saldofest' ) . '</h3>';
		echo '<table class="form-table" role="presentation">';
		self::text_row( 'company', FormRender::value( $values, 'company', (string) $issuer['company'] ), $errors );
		self::text_row( 'street', FormRender::value( $values, 'street', (string) $issuer['street'] ), $errors );
		self::text_row( 'postcode', FormRender::value( $values, 'postcode', (string) $issuer['postcode'] ), $errors );
		self::text_row( 'city', FormRender::value( $values, 'city', (string) $issuer['city'] ), $errors );
		self::land_row( FormRender::value( $values, 'country', (string) $issuer['country'] ), $errors );
		echo '</table>';

		echo '<h3>' . esc_html__( 'Steuer', 'saldofest' ) . '</h3>';
		echo '<table class="form-table" role="presentation">';
		self::text_row( 'vat_id', FormRender::value( $values, 'vat_id', (string) ( $issuer['vat_id'] ?? '' ) ), $errors );
		self::text_row( 'tax_number', FormRender::value( $values, 'tax_number', (string) ( $issuer['tax_number'] ?? '' ) ), $errors );
		echo '<tr><th scope="row">' . esc_html( Rechnungsfelder::label( 'small_business' ) ) . '</th><td>';
		$small = array_key_exists( 'small_business', $values ) ? (bool) $values['small_business'] : (bool) $issuer['small_business'];
		echo '<label><input type="checkbox" id="sf-small-business" name="small_business" value="1"' . checked( true, $small, false ) . ' /> ';
		echo esc_html( Rechnungsfelder::hinweis( 'small_business' ) ) . '</label></td></tr>';
		// Paket 4 (LGP-4103-002): die Ist-Versteuerung, die ab 2028 auf der Rechnung steht.
		$ist = array_key_exists( 'ist_versteuerung', $values ) ? (bool) $values['ist_versteuerung'] : true === ( $issuer['ist_versteuerung'] ?? false );
		echo '<tr><th scope="row">' . esc_html( Rechnungsfelder::label( 'ist_versteuerung' ) ) . '</th><td>';
		echo '<label><input type="checkbox" name="ist_versteuerung" value="1" aria-describedby="sf-inv-ist-hint"' . checked( true, $ist, false ) . ' /> ';
		echo esc_html__( 'Ich versteuere nach vereinnahmten Entgelten (Ist-Versteuerung, § 20 UStG)', 'saldofest' ) . '</label>';
		echo '<p class="description" id="sf-inv-ist-hint">' . esc_html( Rechnungsfelder::hinweis( 'ist_versteuerung' ) ) . '</p></td></tr>';
		echo '</table>';

		echo '<h3>' . esc_html__( 'Kontakt', 'saldofest' ) . '</h3>';
		// Paket 4 (LGP-0232-016): ein Satz, der nicht vom gespeicherten Haken abhaengt (er galt bisher bis zum naechsten
		// Absenden falsch herum) und nur verlangt, was die Pruefung verlangt: E-Mail und Telefon.
		echo '<p class="description">' . esc_html( self::kontakt_satz() ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		// Paket 4 (LGP-0316-009): Hier stand die Verwaltungsadresse der Website als Vorschlag (`admin_email`) - oft die der
		// Agentur oder eine private, und sie stand danach unter „Rueckfragen“ auf jeder Rechnung. Das Feld bleibt leer.
		self::text_row( 'email', FormRender::value( $values, 'email', (string) ( $issuer['email'] ?? '' ) ), $errors );
		self::text_row( 'phone', FormRender::value( $values, 'phone', (string) ( $issuer['phone'] ?? '' ) ), $errors );
		self::text_row( 'contact_name', FormRender::value( $values, 'contact_name', (string) ( $issuer['contact_name'] ?? '' ) ), $errors );
		echo '</table>';

		echo '<h3>' . esc_html__( 'Bankverbindung und Texte', 'saldofest' ) . '</h3>';
		echo '<table class="form-table" role="presentation">';
		// Befund G3-22: Die drei Felder tragen den Vorschlag aus dem Shop -
		// und sagen, woher er kommt. Ein Wert, der ohne ein Wort im Feld
		// steht, sieht aus wie eine Eingabe, die jemand vergessen hat.
		$sf_woher = '' !== $bank['iban']
			? __( 'Aus Ihrer WooCommerce-Zahlart „Überweisung“ übernommen. Ändern Sie sie hier, wenn die Rechnung ein anderes Konto nennen soll.', 'saldofest' )
			: '';
		self::text_row( 'iban', FormRender::value( $values, 'iban', (string) ( $issuer['iban'] ?? '' ) ), $errors, $sf_woher );
		self::text_row( 'bic', FormRender::value( $values, 'bic', (string) ( $issuer['bic'] ?? '' ) ), $errors );
		self::text_row( 'account_holder', FormRender::value( $values, 'account_holder', (string) ( $issuer['account_holder'] ?? '' ) ), $errors );
		self::text_row( 'payment_terms_text', FormRender::value( $values, 'payment_terms_text', (string) $issuer['payment_terms_text'] ), $errors );
		self::text_row( 'footer_text', FormRender::value( $values, 'footer_text', (string) ( $issuer['footer_text'] ?? '' ) ), $errors );
		echo '</table>';
	}

	/**
	 * Das Land als Auswahl statt als Freitext (Befund P-3-015).
	 *
	 * Der Wert geht unveraendert als Laendercode in die E-Rechnung. Ein Feld,
	 * das „Land" heisst, laedt dazu ein, „Deutschland" zu schreiben - daraus
	 * wurde `DEUTSCHLAND`, das Schema wies es ab, und der Haendler sah danach
	 * keinen Satz ueber sein Land, sondern eine XML-Zeile unter „Technische
	 * Einzelheiten".
	 *
	 * Die Liste kommt aus WooCommerce, weil sie dort schon uebersetzt,
	 * vollstaendig und gepflegt ist. Fehlt sie (Aufruf ausserhalb der
	 * WooCommerce-Laufzeit), bleibt eine kleine Auswahl aus Deutschland und
	 * den Nachbarlaendern - ein leeres Feld waere schlimmer. Paket 4
	 * (LGP-0232-022): Hier stand „die drei Laender, die dieses Produkt wirklich
	 * bedient“ - bedient werden Haendler mit Sitz in Deutschland (LGP-6017-010).
	 *
	 * BEFUND B-31: SIE IST SEIT DEM 22.09.2026 OEFFENTLICH, UND ZWAR AUS
	 * DEMSELBEN GRUND, AUS DEM ES SIE GIBT. Das Land war eine der fuenf
	 * Angaben, die nach der Aktivierung auf keinem Bildschirm mehr standen -
	 * und der Assistent, der sie abgefragt hat, ist dann gesperrt. Die
	 * Einstellungsseite bekommt deshalb DIESE Auswahl, nicht eine zweite:
	 * Ein Freitextfeld dort haette genau die Tuer wieder geoeffnet, die
	 * P-3-015 geschlossen hat.
	 *
	 * @param string                $current Gewaehlter Code.
	 * @param array<string, string> $errors  Findings per field.
	 * @param string                $name    Feldname im Formular.
	 * @param string                $id      Kennung des Auswahlfeldes.
	 */
	public static function land_row( string $current, array $errors, string $name = 'country', string $id = 'sf-inv-country' ): void {
		// Paket 4 (LGP-6017-010): Saldofest stellt Rechnungen fuer Unternehmen mit Sitz in Deutschland aus (deutsche
		// USt-IdNr., § 14 UStG, DATEV); der Datenteil lehnt jedes andere Land ab. Eine Auswahl aus 249 Laendern bot also 248
		// an, die danach abgewiesen worden waeren. Das Land steht jetzt fest da - und ein frueher gespeichertes anderes
		// wird genannt, statt still ueberschrieben zu werden.
		$current = '' !== $current ? strtoupper( $current ) : 'DE';
		echo '<tr><th scope="row">' . esc_html__( 'Land', 'saldofest' ) . '</th><td>';
		echo '<strong id="' . esc_attr( $id ) . '">' . esc_html__( 'Deutschland', 'saldofest' ) . '</strong>';
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="DE" />';
		FormRender::message( $errors, $name, $id );
		echo '<p class="description">' . esc_html( self::land_satz( $current ) ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Der Satz unter dem Land (Paket 4, LGP-6017-010). Rein.
	 *
	 * @param string $gespeichert Der gespeicherte oder aus dem Shop gelesene Laendercode.
	 */
	public static function land_satz( string $gespeichert ): string {
		if ( 'DE' === $gespeichert ) {
			return __( 'Saldofest stellt Rechnungen für Unternehmen mit Sitz in Deutschland aus.', 'saldofest' );
		}
		return sprintf(
			/* translators: %s: ISO country code */
			__( 'Saldofest stellt Rechnungen für Unternehmen mit Sitz in Deutschland aus. Bisher stand hier „%s“ — mit dem nächsten Speichern steht dort Deutschland. Sitzt Ihr Unternehmen nicht in Deutschland, stellen Sie mit Saldofest keine Rechnungen aus.', 'saldofest' ),
			$gespeichert
		);
	}

	/**
	 * Step 3: numbering, trigger, format, delivery.
	 *
	 * @param int                   $anzeige Die Nummer, die auf dem Bildschirm steht.
	 * @param array<string, mixed>  $values  Submitted values (Befund I-1).
	 * @param array<string, string> $errors  Findings per field.
	 */
	private static function step_ausstellung( int $anzeige, array $values, array $errors ): void {
		$settings  = InvoiceSettings::all();
		$numbering = (array) $settings['numbering'];
		$pattern   = FormRender::value( $values, 'pattern', (string) $numbering['pattern'] );
		// The counter row is the authority, not the stored seed: after the
		// first draw the seed stands still, and showing it here was half of
		// Befund A5-4.
		$today   = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) );
		$live    = Numbering::next_number( $today );
		$next    = FormRender::value( $values, 'next', (string) $live );
		$preview = Numbering::render( (string) $numbering['pattern'], $today, $live );

		echo '<h2>' . esc_html(
			sprintf(
				/* translators: %d: step number as shown on screen */
				__( 'Schritt %d · Ausstellung', 'saldofest' ),
				$anzeige
			)
		) . '</h2>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="sf-pattern">' . esc_html( Rechnungsfelder::label( 'pattern' ) ) . '</label></th><td>';
		echo '<input type="text" id="sf-pattern" name="pattern" class="regular-text" value="' . esc_attr( $pattern ) . '"';
		FormRender::attrs_drucken( $errors, 'pattern', 'sf-pattern', 'sf-pattern-hint' );
		echo ' />';
		FormRender::message( $errors, 'pattern', 'sf-pattern' );
		echo '<p class="description">' . esc_html( self::vorschau_satz( $preview ) ) . '</p>';
		// Paket 4 (LGP-0232-040): was die Platzhalter bedeuten - bisher stand das nur im Code.
		echo '<p class="description" id="sf-pattern-hint">' . esc_html( Rechnungsfelder::hinweis( 'pattern' ) ) . '</p>';
		// Paket 4 (LGP-0436-001, LGP-0302-011): Einmalig ist die Nummer je Unternehmer, nicht je Installation (§ 14 Abs. 4
		// Satz 1 Nr. 4 UStG, UStAE 14.5 Abs. 10) - zwei Shops mit der Vorgabe vergaeben dieselben Nummern.
		echo '<p class="description">' . esc_html( self::mehrere_shops_satz() ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="sf-next">' . esc_html( Rechnungsfelder::label( 'next' ) ) . '</label></th><td>';
		echo '<input type="text" id="sf-next" name="next" inputmode="numeric" value="' . esc_attr( $next ) . '"';
		FormRender::attrs_drucken( $errors, 'next', 'sf-next', 'sf-next-hint' );
		echo ' />';
		FormRender::message( $errors, 'next', 'sf-next' );
		echo '<p class="description" id="sf-next-hint">' . esc_html( Rechnungsfelder::hinweis( 'next' ) ) . '</p>';
		// Paket 4 (LGP-0425-008): die Nummer, die das bisherige Rechnungs-Plugin zuletzt vergeben hat - wer wechselt,
		// waehlt eine Startnummer darueber oder einen eigenen Praefix.
		$fremd = self::fremde_nummer_satz( \Saldofest\Invoice\ConflictDetection::letzte_fremde_nummer() );
		if ( '' !== $fremd ) {
			echo '<p class="description">' . esc_html( $fremd ) . '</p>';
		}
		self::jahreswechsel_feld( 'reset_yearly', array_key_exists( 'reset_yearly', $values ) ? (bool) $values['reset_yearly'] : false !== ( $numbering['reset_yearly'] ?? true ) );
		// Befund I-4: step 1 warns emphatically about two systems drawing
		// numbers, and step 3 then checked the start number only against
		// Saldofest's OWN counter - zero on a fresh install. So the assistant
		// permitted exactly the duplicate it had warned about.
		// Paket 4 (LGP-0232-003, LGP-0425-008): jedes Plugin, dessen Nummern Saldofest nicht kennt - auch ein abgeschaltetes.
		$previous = self::vorgaenger( $settings );
		if ( array() !== $previous ) {
			echo '<div class="notice notice-warning inline" style="margin:8px 0;padding:8px 12px">';
			echo '<p style="margin:0 0 6px">' . esc_html( self::vorgaenger_satz( $previous ) ) . '</p>';
			echo '<label><input type="checkbox" id="sf-next-confirm" name="start_number_confirmed" value="1"' . checked( true, true === ( $values['start_number_confirmed'] ?? false ), false );
			FormRender::attrs_drucken( $errors, 'start_number_confirmed', 'sf-next-confirm' );
			echo ' /> ';
			echo esc_html__( 'Ich habe geprüft, dass diese Startnummer über allen bereits vergebenen Nummern liegt.', 'saldofest' ) . '</label>';
			FormRender::message( $errors, 'start_number_confirmed', 'sf-next-confirm' );
			echo '</div>';
		}
		echo '</td></tr>';
		echo '<tr><th scope="row"><label for="sf-trigger">' . esc_html( Rechnungsfelder::label( 'issue_trigger' ) ) . '</label></th><td>';
		echo '<select id="sf-trigger" name="issue_trigger">';
		foreach ( array(
			'on_payment'   => __( 'bei Zahlungseingang', 'saldofest' ),
			'on_completed' => __( 'bei Abschluss der Bestellung', 'saldofest' ),
			'manual'       => __( 'nur manuell', 'saldofest' ),
		) as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( FormRender::value( $values, 'issue_trigger', (string) $settings['issue_trigger'] ), $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
		self::ausloeser_hinweis();
		echo '</td></tr>';
		// Wer gleich alte Bestellungen ueber die Schnittstelle einspielt, sagt es hier - bevor die erste Rechnung entsteht.
		self::schnittstelle_zeile( 'schnittstelle', array_key_exists( 'schnittstelle', $values ) ? (bool) $values['schnittstelle'] : true === ( $settings['format']['schnittstelle_ohne_rechnung'] ?? false ) );

		/*
		 * BEFUND P-3-012: HIER STAND EIN AUSWAHLKNOPF MIT GENAU EINER
		 * MOEGLICHKEIT.
		 *
		 *     <input type="radio" name="format_profile" value="en16931" checked />
		 *
		 * Ohne zweite Option irgendwo im Formular, und der Server wertete den
		 * Wert nie aus. Ein Bedienelement, das aussieht wie eine Entscheidung
		 * und keine ist, kostet Aufmerksamkeit genau dort, wo die zwei echten
		 * Haken darunter sie verdienen. Also steht hier, was gilt.
		 *
		 * Die XRechnung-Entscheidung ist seit Befund P-3-015 in Schritt 2 -
		 * bei den Feldern, deren Pflicht an ihr haengt. Hier steht nur noch,
		 * was daraus folgt.
		 */
		$xrech = true === ( $settings['format']['xrechnung_for_public_buyers'] ?? false );
		echo '<tr><th scope="row">' . esc_html__( 'Format', 'saldofest' ) . '</th><td>';
		echo '<p><strong>ZUGFeRD 2.5, Profil EN 16931</strong> — ' . esc_html__( 'ein Format nach der europäischen Norm, das als E-Rechnung gilt.', 'saldofest' ) . '</p>';
		if ( $xrech ) {
			echo '<p class="description">' . esc_html__( 'Bestellungen mit Käuferreferenz – bei Behörden die Leitweg-ID – bekommen ihre Rechnung stattdessen als XRechnung. Ändern lässt sich das im vorigen Schritt.', 'saldofest' ) . '</p>';
		}
		echo '</td></tr>';
		// Befund I-4: this field was added to the public checkout without a
		// word. The Leitweg-ID field one line above was announced - the same
		// courtesy, and a way out.
		$vat_field = array_key_exists( 'vat_checkout_field', $values )
			? (bool) $values['vat_checkout_field']
			: false !== ( $settings['format']['vat_checkout_field'] ?? true );
		echo '<tr><th scope="row">' . esc_html( Rechnungsfelder::label( 'vat_checkout_field' ) ) . '</th><td>';
		echo '<label><input type="checkbox" name="vat_checkout_field" value="1"' . checked( true, $vat_field, false ) . ' /> ';
		echo esc_html__( 'Feld „USt-IdNr.“ für Firmenkunden in Ihrer Kasse anzeigen', 'saldofest' ) . '</label>';
		// BEFUND P-3-013: Hier stand „Prüfregel R8". Der Regel-Kode lebt in der
		// Datenstruktur der Pruefliste und wird auf KEINEM Bildschirm
		// gedruckt - nicht im Begleitblatt, nicht im Ereignisprotokoll. Wer
		// ihn suchte, suchte vergebens; genannt wird jetzt die Wirkung, die
		// der Haendler wirklich sieht. Anders die Kennungen der europaeischen
		// Norm - BR-DE-2, BR-CO-09 -, die ein Empfaenger im
		// Ablehnungsschreiben zitiert: die bleiben.
		echo '<p class="description">' . esc_html( Rechnungsfelder::hinweis( 'vat_checkout_field' ) ) . '</p>';
		self::blockkasse_hinweis();
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Steuerfreie EU-Geschäftskunden', 'saldofest' ) . '</th><td>';
		self::eu_zero_rate_field( FormRender::value( $values, 'eu_b2b_zero_rate', (string) ( $settings['format']['eu_b2b_zero_rate'] ?? 'auto' ) ) );
		echo '</td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Versand', 'saldofest' ) . '</th><td>';
		$attach = array_key_exists( 'attach_email', $values ) ? (bool) $values['attach_email'] : (bool) $settings['delivery']['attach_to_order_email'];
		echo '<label><input type="checkbox" name="attach_email" value="1" aria-describedby="sf-versand-hinweis"' . checked( true, $attach, false ) . ' /> ';
		echo esc_html__( 'Rechnung der Bestellbestätigungs-Mail anhängen', 'saldofest' ) . '</label>';
		// P-9-046 / P-9-055: was mit und was ohne den Haken geschieht - derselbe Satz wie in den Einstellungen.
		echo '<p class="description" id="sf-versand-hinweis">' . esc_html( SettingsRows::versand_hinweis() ) . '</p></td></tr>';
		echo '</table>';
		// Paket 4 (LGP-5056-002, LGP-0232-005): woraus die Testrechnung entsteht - und dass es sie auch ohne Bestellung gibt.
		echo '<p class="description">' . esc_html__( 'Die Testrechnung entsteht aus der jüngsten bezahlten Bestellung in Euro — ohne Nummernvergabe und ohne Versand, aber auf demselben Weg wie eine echte Rechnung. Scheitert sie nur an den Angaben dieser Bestellung, versucht Saldofest zwei ältere; gibt es keine, prüft Saldofest Ihre Angaben mit einer Beispielbestellung. Freischalten lässt sich die Rechnungsstellung erst mit einer bestandenen Testrechnung.', 'saldofest' ) . '</p>';
	}

	/**
	 * Der Satz ueber den Nummern frueherer Rechnungs-Plugins in Schritt 3 (Paket 4, LGP-0232-003, LGP-0425-008). Rein.
	 *
	 * @param array<string, string> $previous Verzeichnis => Name (`vorgaenger()`).
	 */
	public static function vorgaenger_satz( array $previous ): string {
		return sprintf(
			/* translators: %s: plugin display name(s) */
			_n(
				'In diesem Shop ist %s installiert oder war zuständig. Saldofest kennt dessen Rechnungsnummern nicht — liegt die Startnummer nicht über der höchsten dort vergebenen, entsteht eine doppelte Rechnungsnummer, wenn beide im selben Nummernkreis zählen. Schauen Sie dort nach, oder wählen Sie oben ein eigenes Kürzel im Muster.',
				'In diesem Shop sind %s installiert oder waren zuständig. Saldofest kennt deren Rechnungsnummern nicht — liegt die Startnummer nicht über der höchsten dort vergebenen, entsteht eine doppelte Rechnungsnummer, wenn sie im selben Nummernkreis zählen. Schauen Sie dort nach, oder wählen Sie oben ein eigenes Kürzel im Muster.',
				count( $previous ),
				'saldofest'
			),
			\Saldofest\Format::enumerate( array_values( $previous ) )
		);
	}

	/**
	 * Der Schalter „Zaehler jedes Jahr neu beginnen“ - im Assistenten und in den Einstellungen (Paket 4, LGP-0418-008).
	 *
	 * `numbering.reset_yearly` stand fest auf „an“; wer seinen Nummernkreis ueber die Jahre weiterzaehlen wollte (etwa
	 * wie im bisherigen Programm), konnte es nicht, und das Muster verlangte `{JJJJ}` ohne Wahl.
	 *
	 * @param string $name Feldname.
	 * @param bool   $an   Ob angehakt.
	 */
	public static function jahreswechsel_feld( string $name, bool $an ): void {
		echo '<p style="margin:8px 0 0"><label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" aria-describedby="' . esc_attr( 'sf-' . $name . '-hint' ) . '"' . checked( true, $an, false ) . ' /> ';
		echo esc_html__( 'Zähler jedes Jahr neu beginnen', 'saldofest' ) . '</label></p>';
		echo '<p class="description" id="' . esc_attr( 'sf-' . $name . '-hint' ) . '">' . esc_html( Rechnungsfelder::hinweis( 'reset_yearly' ) ) . '</p>';
	}

	/**
	 * Die Zeile „Bestellungen aus der WooCommerce-Schnittstelle bekommen keine Rechnung von selbst“ - im Assistenten und in
	 * den Einstellungen.
	 *
	 * Ueber die Schnittstelle (REST-API) eingespielte Altbestellungen traegt WooCommerce mit dem Tag des Einspielens; die
	 * Zeitgrenze fuer den Bestand von vor dem Einschalten erkennt sie deshalb nicht, und von einem neuen Verkauf einer eigenen App unterscheidet sie
	 * kein Merkmal. Entscheiden kann es nur der Haendler - und zwar bevor er einspielt.
	 *
	 * @param string $name Feldname.
	 * @param bool   $an   Ob angehakt.
	 */
	public static function schnittstelle_zeile( string $name, bool $an ): void {
		echo '<tr><th scope="row">' . esc_html( Rechnungsfelder::label( 'schnittstelle' ) ) . '</th><td>';
		echo '<label><input type="checkbox" name="' . esc_attr( $name ) . '" value="1" aria-describedby="' . esc_attr( 'sf-' . $name . '-hint' ) . '"' . checked( true, $an, false ) . ' /> ';
		echo esc_html__( 'Bestellungen, die über die WooCommerce-Schnittstelle (REST-API) angelegt werden, bekommen keine Rechnung von selbst', 'saldofest' ) . '</label>';
		echo '<p class="description" id="' . esc_attr( 'sf-' . $name . '-hint' ) . '">' . esc_html( Rechnungsfelder::hinweis( 'schnittstelle' ) ) . '</p></td></tr>';
	}

	/**
	 * Der Satz zu mehreren Shops eines Unternehmens am Nummernkreis-Muster - im Assistenten und in den Einstellungen
	 * (Paket 4, LGP-0436-001, LGP-0302-011).
	 */
	public static function mehrere_shops_satz(): string {
		return __( 'Betreiben Sie mehrere Shops, geben Sie jedem ein eigenes Kürzel im Muster, etwa RE-A-{JJJJ}-{00001} und RE-B-{JJJJ}-{00001}. Eine Rechnungsnummer darf in Ihrem Unternehmen nur einmal vorkommen, über alle Shops hinweg.', 'saldofest' );
	}

	/**
	 * Was der Ausloeser fuer das Leistungsdatum heisst - im Assistenten und in den Einstellungen (Paket 4).
	 */
	public static function ausloeser_hinweis(): void {
		// Paket 4 (LGP-4107-001, LGP-0418-018, [833] 19): was der Ausloeser fuer das Leistungsdatum heisst.
		echo '<p class="description">' . esc_html__( 'Das Leistungsdatum auf der Rechnung ist bei „bei Abschluss der Bestellung“ der Tag des Abschlusses – richtig für Ware, die Sie nach der Zahlung versenden. Bei „bei Zahlungseingang“ ist es der Tag der Zahlung – richtig für Downloads und sofort erbrachte Leistungen.', 'saldofest' ) . '</p>';
	}

	/**
	 * The three choices for tax-free EU B2B turnover, shared by the assistant
	 * and the settings page: a supply of goods is an intra-community supply
	 * (category K), a service moves the tax to the buyer (category AE). Both
	 * exist in real shops and they carry different mandatory fields, so the
	 * merchant may pin it - the default derives it from the product type,
	 * since [833] per position.
	 *
	 * @param string $current Stored value ('auto', 'goods' or 'services').
	 */
	public static function eu_zero_rate_field( string $current ): void {
		// Paket 4 (LGP-0232-019): Drei Optionsfelder ohne Gruppe - ein Bildschirmleser las „nach Produktart entscheiden
		// (empfohlen) …, Optionsfeld, 1 von 3“ und nicht, worum es geht. Die Frage steht jetzt als `legend` daran.
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Wie Saldofest steuerfreie Bestellungen von Geschäftskunden in der EU einordnet', 'saldofest' ) . '</legend>';
		foreach ( array(
			'auto'     => __( 'nach Produktart entscheiden (empfohlen) — herunterladbare und virtuelle Artikel werden als Dienstleistung mit Ort beim Kunden behandelt', 'saldofest' ),
			'goods'    => __( 'immer Warenlieferungen (innergemeinschaftliche Lieferung)', 'saldofest' ),
			'services' => __( 'immer Dienstleistungen (Steuerschuldnerschaft des Leistungsempfängers)', 'saldofest' ),
		) as $value => $label ) {
			echo '<p><label><input type="radio" name="eu_b2b_zero_rate" value="' . esc_attr( $value ) . '"';
			echo checked( $current, $value, false ) . ' /> ' . esc_html( $label ) . '</label></p>';
		}
		echo '</fieldset>';
		echo '<p class="description">' . esc_html__( 'Betrifft nur Bestellungen ohne Umsatzsteuer an Geschäftskunden in der EU. Ohne USt-IdNr. des Käufers stellt Saldofest keine solche Rechnung aus.', 'saldofest' ) . '</p>';
		// Paket 4 (LGP-0232-032, [833]): die Grenze der Automatik - Leistungen mit festem Ort in Deutschland.
		echo '<p class="description">' . esc_html__( 'Das gilt nicht für Leistungen vor Ort in Deutschland – Eintrittskarten, Seminare mit Anwesenheit, Übernachtungen, Bewirtung, Fahrzeugmiete, Fahrkarten. Dafür muss Ihr Shop deutsche Umsatzsteuer berechnen.', 'saldofest' ) . '</p>';
	}

	/**
	 * One text input row - Beschriftung und Hinweis aus `Rechnungsfelder`, wie in den Einstellungen (Paket 4,
	 * LGP-0232-018).
	 *
	 * @param string                $key    Field key (issuer scope).
	 * @param string                $value  Current value.
	 * @param array<string, string> $errors Findings per field (Befund I-1).
	 * @param string                $zusatz Ein Satz nur fuer diesen Bildschirm (die Herkunft eines Vorschlags), oder leer.
	 */
	private static function text_row( string $key, string $value, array $errors = array(), string $zusatz = '' ): void {
		$id   = 'sf-inv-' . $key;
		$hint = trim( Rechnungsfelder::hinweis( $key ) . ' ' . $zusatz );
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( Rechnungsfelder::label( $key ) ) . '</label></th><td>';
		echo '<input';
		Rechnungsfelder::eingabe_drucken( $key );
		echo ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" class="regular-text" value="' . esc_attr( $value ) . '"';
		FormRender::attrs_drucken( $errors, $key, $id, '' !== $hint ? $id . '-hint' : '' );
		echo ' />';
		FormRender::message( $errors, $key, $id );
		if ( '' !== $hint ) {
			echo '<p class="description" id="' . esc_attr( $id . '-hint' ) . '">' . esc_html( $hint ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Der Satz ueber dem Kontaktblock - in beiden Formularen gleich (Paket 4, LGP-0232-016, LGP-0232-018). Rein.
	 */
	public static function kontakt_satz(): string {
		return __( 'Freiwillig — mit einer Ausnahme: Für eine XRechnung an Behörden verlangen die amtlichen Prüfregeln Rechnungs-E-Mail-Adresse und Telefon (BR-DE-2). Ohne Ansprechpartner steht dort Ihr Firmenname.', 'saldofest' );
	}

	/**
	 * Die Vorschau unter dem Nummernkreis-Muster - in beiden Formularen gleich (Paket 4, LGP-0232-018). Rein.
	 *
	 * @param string $nummer Die naechste Nummer nach dem gespeicherten Muster.
	 */
	public static function vorschau_satz( string $nummer ): string {
		return sprintf(
			/* translators: %s: next invoice number preview */
			__( 'Nächste Nummer: %s', 'saldofest' ),
			$nummer
		);
	}
}
