<?php
/**
 * Tab "Hilfe & Diagnose" (Blaupause 3.7): the way through a problem, the
 * diagnose file, the problem report and the frequent questions.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Invoice\Cii\RuntimeChecks;
use Saldofest\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the help tab. Whoever opens it usually comes from a message that
 * sent them here, so the tools come first and the reading matter after them.
 */
final class HelpPage {

	/**
	 * Where the privacy policy explains the support route: the address goes through IONOS to a mailbox
	 * at Google; the policy names recipients, legal basis and how long support mail is kept.
	 */
	public const DATENSCHUTZ_SUPPORT = 'https://saldofest.de/datenschutz/#support';

	/**
	 * Turn the name "Hilfe & Diagnose" inside a finished sentence into a link
	 * to the diagnose section.
	 *
	 * The sentence itself stays plain text - it also stands in the event log,
	 * the diagnose file and mails, where an anchor has no place. It is linked
	 * when it is printed, in one place for every sentence.
	 *
	 * Returns finished HTML: everything escaped, with exactly one `<a>` in
	 * between. The caller prints it with `wp_kses_post()`.
	 *
	 * @param string $satz Finished German sentence.
	 */
	public static function weg( string $satz ): string {
		$ziel = AdminPage::url( 'hilfe' ) . '#sf-diagnose';
		// The translated tab name first, the German one as fallback.
		foreach ( array_unique( array( __( 'Hilfe & Diagnose', 'saldofest' ), 'Hilfe & Diagnose' ) ) as $name ) {
			if ( ! str_contains( $satz, (string) $name ) ) {
				continue;
			}
			$teile = array_map( 'esc_html', explode( (string) $name, $satz ) );
			return implode(
				'<a href="' . esc_url( $ziel ) . '">' . esc_html( (string) $name ) . '</a>',
				$teile
			);
		}
		return esc_html( $satz );
	}

	/**
	 * Render the help tab: status line, diagnose, event log, contact,
	 * problem report, frequent questions and what the plugin transmits.
	 */
	public static function render(): void {
		$feedback = isset( $_GET['saldofest_feedback'] ) ? sanitize_key( wp_unslash( $_GET['saldofest_feedback'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only.
		echo '<div style="margin-top:16px;max-width:860px">';
		if ( isset( $_GET[ SupportActions::GEMELDET ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only result flag.
			$kennung = Flash::take( SupportActions::MELDUNG_FLASH );
			echo '<div class="notice notice-success inline"><p>';
			if ( ! SupportActions::ist_kennung( $kennung ) ) {
				echo esc_html__( 'Danke – Ihre Meldung ist an den Mailversand Ihres Shops übergeben. Haben Sie eine E-Mail-Adresse angegeben, antworten wir Ihnen dorthin.', 'saldofest' ) . '</p></div>';
			} else {
				echo esc_html(
					sprintf(
						/* translators: %s: case id of the report, e.g. SF-261028-K7QD */
						__( 'Danke – Ihre Meldung %s ist an den Mailversand Ihres Shops übergeben. Haben Sie eine E-Mail-Adresse angegeben, antworten wir Ihnen dorthin. Die Diagnosedatei mit dieser Kennung im Namen erstellen Sie hier; senden Sie sie an support@saldofest.de, dann ordnen wir sie Ihrer Meldung zu.', 'saldofest' ),
						$kennung
					)
				) . '</p>';
				$link = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_diagnose&sf_kennung=' . rawurlencode( $kennung ) ), 'saldofest_diagnose' );
				echo '<p><a class="button" href="' . esc_url( $link ) . '">' . esc_html(
					sprintf(
						/* translators: %s: case id of the report */
						__( 'Diagnosedatei zur Meldung %s erstellen', 'saldofest' ),
						$kennung
					)
				) . '</a></p></div>';
			}
		} elseif ( 'failed' === $feedback ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Der Versand ist fehlgeschlagen – der Mailversand Ihres Shops hat die Meldung nicht angenommen. Ihr Text steht unten noch im Formular; schreiben Sie uns direkt an support@saldofest.de.', 'saldofest' ) . '</p></div>';
		}

		// The way for whoever comes from an error message: one click to each
		// tool instead of scrolling past the questions.
		echo '<p style="margin:0 0 4px"><strong>' . esc_html__( 'Sie sind hier, weil etwas nicht funktioniert?', 'saldofest' ) . '</strong> ';
		echo '<a href="#sf-diagnose">' . esc_html__( 'Zur Diagnosedatei', 'saldofest' ) . '</a> · ';
		echo '<a href="#sf-protokoll">' . esc_html__( 'Ereignisprotokoll ansehen', 'saldofest' ) . '</a> · ';
		echo '<a href="#sf-melden">' . esc_html__( 'Problem melden', 'saldofest' ) . '</a> · ';
		echo '<a href="#sf-fragen">' . esc_html__( 'Häufige Fragen lesen', 'saldofest' ) . '</a></p>';

		// The state first: did anything go wrong in this shop lately? The same
		// count decides whether the review callout may appear.
		$sf_stand = SupportActions::fehler_der_woche( time() );
		echo '<p style="margin:0 0 16px" class="description">';
		if ( 0 === $sf_stand['anzahl'] ) {
			echo esc_html__( 'Stand: In den letzten 7 Tagen hat Saldofest keinen Fehler aufgezeichnet.', 'saldofest' );
		} else {
			echo esc_html(
				sprintf(
					/* translators: 1: number of errors, 2: date and time like "20.09.2026, 14:12 Uhr" */
					_n( 'Stand: In den letzten 7 Tagen hat Saldofest %1$s Fehler aufgezeichnet, am %2$s.', 'Stand: In den letzten 7 Tagen hat Saldofest %1$s Fehler aufgezeichnet, den letzten am %2$s.', (int) $sf_stand['anzahl'], 'saldofest' ),
					\Saldofest\Format::count( (int) $sf_stand['anzahl'] ),
					// In the bookkeeping's clock, not the site's time zone.
					\Saldofest\Format::datetime_de( (string) $sf_stand['letzter'] )
				)
			);
		}
		echo '</p>';

		// A host state that makes every invoice slower: information, nothing to do.
		$sf_cache = \Saldofest\Export\Storage::cache_state();
		if ( ! $sf_cache['ok'] ) {
			echo '<p class="notice notice-info inline" style="padding:8px 12px">'
				. esc_html( \Saldofest\Export\Storage::missing_cache_sentence( (string) $sf_cache['reason'] ) ) . '</p>';
		}

		// Whether the storage lock holds on this server (on nginx it does not).
		// The tab asks at most once a day and speaks only if the storage is
		// reachable from the web.
		$sf_schutz = \Saldofest\Export\Storage::schutz_state();
		if ( true === $sf_schutz['erreichbar'] ) {
			echo '<div class="notice notice-warning inline" style="padding:8px 12px"><p>'
				. esc_html( \Saldofest\Export\Storage::schutz_satz() ) . '</p><p><code>'
				. esc_html( \Saldofest\Export\Storage::nginx_regel( $sf_schutz['pfad'] ) ) . '</code></p></div>';
		}

		echo '<h2 id="sf-diagnose">' . esc_html__( 'Diagnose', 'saldofest' ) . '</h2>';
		// What the file holds comes from the same list as the contact page.
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: enumeration of what the diagnose file contains */
				__( 'Die Diagnosedatei enthält %s. Sie enthält keine Kundendaten, keine Bestellnummern und keine Rechnungsinhalte; eine Fehlermeldung nennt ihren Ereigniscode, einen deutschen Satz dazu und ausgewählte technische Angaben wie den betroffenen Monat oder eine Anzahl. Senden Sie die Datei mit Ihrer Anfrage an support@saldofest.de – das beschleunigt die Antwort erheblich.', 'saldofest' ),
				\Saldofest\Format::enumerate( DiagnoseInhalt::teile() )
			)
		) . '</p>';
		echo '<p><a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_diagnose' ), 'saldofest_diagnose' ) ) . '">';
		echo esc_html__( 'Diagnosedatei erstellen', 'saldofest' ) . '</a></p>';

		// Error messages point at "das Ereignisprotokoll unter Hilfe &
		// Diagnose", so it stands here: errors and warnings first, notes
		// folded away, because a day of routine notes must not hide a problem.
		echo '<h2 id="sf-protokoll">' . esc_html__( 'Ereignisprotokoll', 'saldofest' ) . '</h2>';
		$probleme = \Saldofest\Log::latest( 20, array( 'error', 'warn' ) );
		$hinweise = \Saldofest\Log::latest( 20, array( 'info' ) );
		if ( array() === $probleme && array() === $hinweise ) {
			echo '<p>' . esc_html__( 'Noch keine Ereignisse aufgezeichnet.', 'saldofest' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Die jüngsten Fehler und Warnungen, darunter die jüngsten Hinweise. Die Einträge enthalten keine Kundendaten und keine Bestellnummern. Fehler und Warnungen stehen, je Art zusammengefasst, auch in der Diagnosedatei; Hinweise nicht.', 'saldofest' ) . '</p>';
			if ( array() === $probleme ) {
				echo '<p>' . esc_html__( 'Keine Fehler und keine Warnungen aufgezeichnet.', 'saldofest' ) . '</p>';
			} else {
				self::protokoll_tabelle( $probleme );
			}
			if ( array() !== $hinweise ) {
				echo '<details style="margin-top:8px"><summary>' . esc_html__( 'Die jüngsten Hinweise', 'saldofest' ) . '</summary>';
				self::protokoll_tabelle( $hinweise );
				echo '</details>';
			}
		}

		// The free plugin's way comes first and promises no response time;
		// the response times belong to the paid plans and stand on the
		// contact page. The support forum exists only once the plugin is
		// listed in the directory.
		echo '<h2>' . esc_html__( 'Kontakt', 'saldofest' ) . '</h2>';
		echo '<p>' . esc_html__( 'E-Mail:', 'saldofest' ) . ' <a href="mailto:support@saldofest.de">support@saldofest.de</a> — ';
		echo esc_html__( 'der Weg für das kostenlose Plugin; er steht Ihnen jederzeit offen, eine Antwortzeit ist dafür nicht zugesagt. Zugesagte Antwortzeiten gehören zu den Abo-Tarifen; sie stehen auf saldofest.de/kontakt.', 'saldofest' ) . '<br />';
		if ( SupportActions::im_verzeichnis() ) {
			echo esc_html__( 'Support-Forum:', 'saldofest' ) . ' ';
			echo esc_html__( 'Haben Sie das Plugin aus dem WordPress-Verzeichnis installiert, können Sie auch dort fragen:', 'saldofest' ) . ' <a href="https://wordpress.org/support/plugin/saldofest/" target="_blank" rel="noopener noreferrer">wordpress.org/support/plugin/saldofest</a>.';
		}
		echo '</p>';

		echo '<h2 id="sf-melden">' . esc_html__( 'Problem melden', 'saldofest' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="background:#fff;border:1px solid #dcdcde;padding:16px;max-width:640px">';
		wp_nonce_field( 'saldofest_feedback' );
		echo '<input type="hidden" name="action" value="saldofest_feedback" />';
		// The form sends free text to a foreign server; it says what it sends.
		echo '<p class="description" style="margin-top:0">' . esc_html__( 'Gesendet werden Ihr Text, die gewählte Kategorie, eine Kennung für Rückfragen und die Versionen von Saldofest und WordPress – keine Bestell- und keine Kundendaten. Die Meldung geht über den Mailversand Ihres Shops, mit der Absenderadresse, die in WooCommerce für Kundenmails eingestellt ist. Ihre E-Mail-Adresse geben Sie nur an, wenn Sie eine Antwort möchten; wir verwenden sie ausschließlich dafür.', 'saldofest' ) . '</p>';
		// Who receives it and where it goes, before it is sent (Art. 13 GDPR) - with the policy's section.
		echo '<p class="description">' . esc_html__( 'Empfänger ist support@saldofest.de. Die Adresse wird über die IONOS SE an unser Postfach bei Google weitergeleitet; dabei kann eine Übermittlung in die USA stattfinden. Rechtsgrundlage und wie lange wir Supportpost aufbewahren, steht in der Datenschutzerklärung:', 'saldofest' )
			. ' <a href="' . esc_url( self::DATENSCHUTZ_SUPPORT ) . '" target="_blank" rel="noopener">' . esc_html__( 'Abschnitt „Support-Kontakt“', 'saldofest' ) . '</a>.</p>';
		// The draft of a rejected or failed attempt. Its field messages show
		// only on the answer to that attempt, not on every later visit.
		$entwurf = FormState::draft( SupportActions::MELDEN );
		$wert    = static fn( string $feld ): string => (string) ( $entwurf['values'][ $feld ] ?? '' );
		$fehler  = ( 'empty' === $feedback || 'adresse' === $feedback ) ? $entwurf['errors'] : array();
		FormRender::summary( $fehler, $entwurf['restored'], array() !== $fehler );
		echo '<p><label for="sf-fb-cat">' . esc_html__( 'Kategorie', 'saldofest' ) . '</label><br />';
		echo '<select id="sf-fb-cat" name="sf_category">';
		foreach ( array(
			__( 'Fehler', 'saldofest' ),
			__( 'Frage zur Bedienung', 'saldofest' ),
			__( 'Kontenzuordnung / Buchhaltung', 'saldofest' ),
			__( 'E-Rechnung', 'saldofest' ),
			__( 'Sonstiges', 'saldofest' ),
		) as $category ) {
			echo '<option' . selected( $wert( 'sf_category' ), $category, false ) . '>' . esc_html( $category ) . '</option>';
		}
		echo '</select></p>';
		echo '<p><label for="sf-fb-text">' . esc_html__( 'Ihr Anliegen', 'saldofest' ) . '</label><br />';
		echo '<textarea id="sf-fb-text" name="sf_text" rows="5" style="width:100%"';
		FormRender::attrs_drucken( $fehler, 'sf_text', 'sf-fb-text' );
		echo '>' . esc_textarea( $wert( 'sf_text' ) ) . '</textarea></p>';
		FormRender::message( $fehler, 'sf_text', 'sf-fb-text' );
		echo '<p><label for="sf-fb-reply">' . esc_html__( 'E-Mail für Rückfragen (optional)', 'saldofest' ) . '</label><br />';
		echo '<input type="email" id="sf-fb-reply" name="sf_reply" class="regular-text" autocomplete="email" value="' . esc_attr( $wert( 'sf_reply' ) ) . '"';
		FormRender::attrs_drucken( $fehler, 'sf_reply', 'sf-fb-reply' );
		echo ' /></p>';
		FormRender::message( $fehler, 'sf_reply', 'sf-fb-reply' );
		echo '<p class="description">' . esc_html__( 'Die Diagnosedatei geht mit diesem Formular nicht mit. Nach dem Absenden nennt Ihnen die Seite eine Kennung und erstellt die Diagnosedatei mit dieser Kennung im Namen; senden Sie sie an support@saldofest.de, dann ordnen wir sie Ihrer Meldung zu.', 'saldofest' ) . '</p>';
		echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Absenden', 'saldofest' ) . '</button></p>';
		FormRender::submit_guard( __( 'Wird gesendet …', 'saldofest' ) );
		echo '</form>';

		// The questions stand where one reads, not where one acts; the way
		// above reaches them in one click.
		echo '<h2 id="sf-fragen">' . esc_html__( 'Häufige Fragen', 'saldofest' ) . '</h2>';
		$gruppe = '';
		foreach ( self::faq() as $entry ) {
			if ( $entry[0] !== $gruppe ) {
				$gruppe = $entry[0];
				echo '<h3 style="margin:20px 0 8px">' . esc_html( $gruppe ) . '</h3>';
			}
			echo '<details style="background:#fff;border:1px solid #dcdcde;padding:12px 16px;margin-bottom:8px">';
			echo '<summary style="cursor:pointer;font-weight:600">' . esc_html( $entry[1] ) . '</summary>';
			foreach ( $entry[2] as $absatz ) {
				echo '<p style="margin-bottom:0">' . esc_html( $absatz ) . '</p>';
			}
			echo '</details>';
		}

		// The full disclosure, occasion by occasion, in the merchant's language;
		// the English readme summarises it. The addresses come from the
		// constants wp-config.php may override, so the sentence stays true.
		echo '<h2 id="sf-uebertragung">' . esc_html__( 'Was Saldofest an die Saldofest-App überträgt', 'saldofest' ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: API address, 2: app address */
				__( 'Ohne ein verbundenes Konto sendet das Plugin nichts von selbst an Saldofest. Verbinden Sie den kostenpflichtigen Dienst, spricht das Plugin mit %1$s – das ist der einzige Server, an den das Plugin Daten sendet – und verlinkt die Saldofest-App unter %2$s. Jede Anfrage trägt Kopfzeilen: Shop-Kennung, Zeitpunkt und Signatur, die Vertragsfassung und einen Kontrollwert, an dem die Saldofest-App eine Kopie oder zurückgespielte Sicherung Ihres Shops erkennt. Hier steht jede Angabe, Anlass für Anlass.', 'saldofest' ),
				SALDOFEST_API_URL,
				SALDOFEST_APP_URL
			)
		) . '</p>';
		// Every other way out of the shop: each `wp_mail()` call and the fetch
		// of the probe file. A probe takes them from the code and requires each here.
		echo '<p>' . esc_html__( 'Neben der Saldofest-App geht das Plugin nur diese Wege, alle über Ihren eigenen Shop: Rechnungen an Ihre Kundschaft per E-Mail, sobald das Rechnungsmodul eingeschaltet ist; ein Hinweis an die Admin-Adresse Ihrer Website, wenn Saldofest anhält, weil die Installation unter einer anderen Adresse oder Umgebung läuft (höchstens einmal am Tag); eine Meldung über „Problem melden“ an support@saldofest.de, wenn Sie sie selbst absenden. Dazu ruft das Plugin beim Öffnen dieses Bereichs höchstens einmal am Tag eine Probedatei aus seiner Ablage über die eigene Adresse Ihres Shops ab, um zu prüfen, dass die Ablage aus dem Netz nicht lesbar ist; dabei geht nichts an einen anderen Server.', 'saldofest' ) . '</p>';
		foreach ( self::uebertragung() as $anlass ) {
			echo '<details style="background:#fff;border:1px solid #dcdcde;padding:12px 16px;margin-bottom:8px">';
			echo '<summary style="cursor:pointer;font-weight:600">' . esc_html( $anlass[0] ) . '</summary>';
			foreach ( $anlass[1] as $absatz ) {
				echo '<p style="margin-bottom:0">' . esc_html( $absatz ) . '</p>';
			}
			if ( array() !== $anlass[2] ) {
				echo '<ul style="list-style:disc;margin:8px 0 0 20px">';
				foreach ( $anlass[2] as $punkt ) {
					echo '<li>' . esc_html( $punkt ) . '</li>';
				}
				echo '</ul>';
			}
			foreach ( $anlass[3] as $absatz ) {
				echo '<p style="margin-bottom:0">' . esc_html( $absatz ) . '</p>';
			}
			echo '</details>';
		}
		echo '</div>';
	}

	/**
	 * One table of the event log. The sentence is the event; the code is the
	 * technical detail and stands on the right, where support looks for it.
	 * An error and a warning show their level as a state pill, so an error does
	 * not look like a note.
	 *
	 * @param array<int, array<string, mixed>> $events Log rows with `ts`, `level`, `code`, `text`.
	 */
	private static function protokoll_tabelle( array $events ): void {
		// On a phone every row becomes a block; each value carries its column name in front (`data-label`), or
		// four columns would stand there as four unnamed lines.
		$k_zeit = __( 'Zeitpunkt', 'saldofest' );
		$k_art  = __( 'Art', 'saldofest' );
		$k_text = __( 'Ereignis', 'saldofest' );
		$k_code = __( 'Ereigniscode', 'saldofest' );
		echo '<table class="widefat striped sf-stapel"><thead><tr>';
		echo '<th scope="col" style="width:150px">' . esc_html( $k_zeit ) . '</th>';
		echo '<th scope="col" style="width:110px">' . esc_html( $k_art ) . '</th>';
		echo '<th scope="col">' . esc_html( $k_text ) . '</th>';
		echo '<th scope="col" style="width:130px">' . esc_html( $k_code ) . '</th>';
		echo '</tr></thead><tbody>';
		// An error and a warning carry the one state shape of the plugin - the pill, in the colours of the state table -
		// so a red line in twenty looks like the red "Fehler" everywhere else; a routine note stays plain text.
		$levels = array(
			'info'  => esc_html__( 'Hinweis', 'saldofest' ),
			'warn'  => Zustand::pille( 'warn', __( 'Warnung', 'saldofest' ) ),
			'error' => Zustand::pille( 'err', __( 'Fehler', 'saldofest' ) ),
		);
		foreach ( $events as $event ) {
			$level = (string) $event['level'];
			echo '<tr><td data-label="' . esc_attr( $k_zeit ) . '">' . esc_html( \Saldofest\Format::datetime_de( (string) $event['ts'] ) ) . '</td>';
			echo '<td data-label="' . esc_attr( $k_art ) . '">' . wp_kses_post( $levels[ $level ] ?? esc_html( $level ) ) . '</td>';
			echo '<td data-label="' . esc_attr( $k_text ) . '">' . esc_html( (string) $event['text'] ) . '</td>';
			echo '<td data-label="' . esc_attr( $k_code ) . '"><code>' . esc_html( (string) $event['code'] ) . '</code></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * What the plugin transmits to the Saldofest app - every item, occasion
	 * by occasion. The full list belongs to the merchant in his language, in
	 * the plugin he installed; the English readme summarises it. A probe
	 * requires every transmitted field here.
	 *
	 * Per occasion: heading, paragraphs before, list, paragraphs after.
	 *
	 * @return array<int, array{0: string, 1: array<int, string>, 2: array<int, string>, 3: array<int, string>}>
	 */
	public static function uebertragung(): array {
		return array(
			array(
				__( '1. Beim Verbinden', 'saldofest' ),
				array(
					__( 'Einmalig, wenn Sie im Bereich „Abgleich“ auf einen der Knöpfe zum Verbinden klicken (nur dort; der Einrichtungsassistent verbindet nichts). Ihr Passwort geben Sie dabei nicht im Shop ein: Sie melden sich in der Saldofest-App an oder erstellen dort ein Konto, und das Plugin erhält danach nur einen Einmalcode. Gesendet wird zweimal. Zuerst die Verbindungsanfrage:', 'saldofest' ),
				),
				array(
					__( 'die in WordPress gespeicherte Website-Adresse und die Adresse Ihres Shops, wie WordPress sie anzeigt', 'saldofest' ),
					__( 'die Rücksprungadresse in Ihre WordPress-Verwaltung und der Hash eines Zufallswerts (PKCE)', 'saldofest' ),
					__( 'die bisherige Shop-Kennung in der Saldofest-App (nur wenn der Shop schon einmal verbunden war)', 'saldofest' ),
					__( 'der Name Ihres Shops, der Umgebungstyp der WordPress-Installation (etwa „production“ oder „staging“) und die Plugin-Version', 'saldofest' ),
					__( 'ob Sie sich anmelden oder ein Konto neu erstellen möchten', 'saldofest' ),
				),
				array(
					// The service asks back while the merchant approves; a blocked address is the usual reason for "nicht nachgewiesen".
					__( 'Während Sie in der Saldofest-App freigeben, fragt die Saldofest-App Ihren Shop einmal zurück, ob er diese Anfrage gestellt hat – über die REST-API von WordPress, unter der Adresse Ihres Shops mit dem Zusatz „?rest_route=/saldofest/v1/nachweis/“ und der Kennung der Anfrage. Das Plugin antwortet nur mit der Kennung und dem Hash aus der Verbindungsanfrage, die es sich allein für diese Rückfrage merkt. Sperrt ein Sicherheits-Plugin, ein Passwortschutz oder ein Bot-Schutz diese Adresse für Abrufe von außen, wird trotzdem verbunden; die Saldofest-App führt den Shop dann unter Einstellungen · Shops als „nicht nachgewiesen“, und eine Zustellung an Ihre Kanzlei sagt, dass Saldofest nicht nachprüfen konnte, ob der Shop zu Ihrem Saldofest-Konto gehört. Geben Sie die Adresse dann frei, wählen Sie im Plugin unter Einstellungen „Verbindung trennen“ und verbinden Sie den Shop im Bereich „Abgleich“ mit „Neu verbinden“ erneut.', 'saldofest' ),
					__( 'Nach Ihrer Freigabe in der Saldofest-App dann: die Kennung der Verbindungsanfrage, der Einmalcode der Freigabe, der Zufallswert selbst, die WooCommerce-Version, die Plugin-Version sowie die unter Punkt 3 aufgeführten Einstellungen.', 'saldofest' ),
					__( 'Unmittelbar nach dem Verbinden eines neuen Shops überträgt das Plugin einmalig die Bestellungen der vier zuletzt begonnenen Monate — dieselben Angaben wie unter Punkt 2, ohne Rückfrage.', 'saldofest' ),
				),
			),
			array(
				__( '2. Sobald sich eine Bestellung ändert, und täglich zur Kontrolle', 'saldofest' ),
				array(
					__( 'Ein Statuswechsel, eine Erstattung, eine Korrektur, ein Verschieben in den Papierkorb oder ein endgültiges Löschen wird sofort zur Übertragung vorgemerkt, unabhängig vom Alter der Bestellung: Bearbeiten Sie eine drei Jahre alte Bestellung, geht auch sie hinaus. Übertragen wird beim nächsten Lauf des Zeitplans von WordPress (WP-Cron), den Seitenaufrufe anstoßen — meist binnen Minuten, in einem ruhigen Shop auch später.', 'saldofest' ),
					__( 'Einmal am Tag kommt die vollständige Kontrolle dazu; sie sieht sich die vier zuletzt begonnenen Monate an, dazu ältere Monate, solange die Saldofest-App sie noch nennt (Punkt 4). Ist der Zeitplan in der wp-config.php abgeschaltet (DISABLE_WP_CRON) und kein Serverauftrag an seine Stelle getreten, wird nichts übertragen — das Plugin sagt es im Bereich „Abgleich“, und nichts geht verloren. Übertragen werden je Bestellung:', 'saldofest' ),
				),
				array(
					__( 'Bestellkennung und Bestellnummer, dazu Rechnungsnummer und Rechnungsdatum, sofern eine Rechnung vorliegt', 'saldofest' ),
					__( 'Bestellstatus, ob der Status in den Buchungsstapel führt, Währung, Erstellzeitpunkt und Änderungszeitpunkt', 'saldofest' ),
					__( 'die Schlüsselmarke der Bestellung — eine Prüfmarke aus ihrem Bestellschlüssel, nicht der Schlüssel selbst', 'saldofest' ),
					__( 'Gesamtbetrag, Steuerbetrag, Versandbetrag und Versandsteuer', 'saldofest' ),
					__( 'Zahlart, Anzeigename der Zahlart, Transaktionskennung und weitere Zahlungsreferenzen des Zahlungsdienstleisters', 'saldofest' ),
					__( 'Länderkürzel der Rechnungsanschrift und Länderkürzel der Lieferanschrift', 'saldofest' ),
					__( 'zwei steuerliche Merkmale: ob die Bestellung umsatzsteuerbefreit ist, und ob eine Umsatzsteuer-Identifikationsnummer des Käufers vorliegt — die Nummer selbst nur im Monatsstand', 'saldofest' ),
					__( 'je Erstattung: Erstattungskennung, Zeitpunkt der Erstattung, Betrag der Erstattung und Steueranteil der Erstattung', 'saldofest' ),
				),
				array(
					__( 'Für eine endgültig gelöschte Bestellung gehen nur ihre Bestellkennung und ihre Schlüsselmarke hinaus — und nur, wenn sie zuvor übertragen war; ein abgebrochener Kassenvorgang hinterlässt nichts. Wird eine Bestellung gelöscht, während der Shop getrennt ist, merkt das Plugin die Löschung vor und meldet sie nach dem Neuverbinden derselben Saldofest-App.', 'saldofest' ),
					__( 'Nicht übertragen werden: Produktnamen sowie Namen, Anschriften und E-Mail-Adressen Ihrer Endkunden.', 'saldofest' ),
				),
			),
			array(
				__( '3. Wenn Sie die Einstellungen speichern', 'saldofest' ),
				array(
					__( 'Ihre Buchhaltungs-Einrichtung:', 'saldofest' ),
				),
				array(
					__( 'Kontenrahmen (SKR03 oder SKR04) sowie, falls davon abweichend, der Kontenrahmen der Kontenzuordnung — also der, für den Ihre Kontonummern zuletzt bestätigt wurden', 'saldofest' ),
					__( 'Beraternummer und Mandantennummer Ihrer Kanzlei', 'saldofest' ),
					__( 'die Sachkontenlänge, der Wirtschaftsjahresbeginn und das Festschreibungs-Kennzeichen', 'saldofest' ),
					__( 'Erlöskonten je Steuersatz — je Erlöskonto der Steuersatz und die Kontonummer —, Konto für innergemeinschaftliche Lieferungen, Konto für Ausfuhrlieferungen („0 % — Ausfuhr Drittland“), Konto für inländische Umsätze mit 0 % („0 % — Inland“) und das OSS-Erlöskonto', 'saldofest' ),
					__( 'die Konten für sonstige Leistungen an EU-Unternehmen, für sonstige Leistungen ins Drittland, für OSS-Leistungen, ausgegebene Mehrzweck-Gutscheine und ausländische Steuer', 'saldofest' ),
					__( 'je Zahlart die Kennung der Zahlart, ihre Bezeichnung und ihr Konto; dazu das Geldtransitkonto, das Gebührenkonto und der Buchungsschlüssel der Gebühren. Für den Buchungsschlüssel gibt es kein Feld im Plugin: Er bleibt auf dem Werkswert.', 'saldofest' ),
					__( 'ob Sie die Kleinunternehmerregelung nutzen und seit wann (Kleinunternehmerregelung seit), ob das Rechnungsmodul eingeschaltet ist und die Freigabe der Rechnungsbilder', 'saldofest' ),
				),
				array(),
			),
			array(
				__( '4. Einmal täglich zur Vollständigkeitskontrolle', 'saldofest' ),
				array(
					__( 'Je Monat der vier zuletzt begonnenen Monate: der Zeitraum, die Anzahl der Bestellungen, die Anzahl der Erstattungen, die Summe der Bruttobeträge in Cent und eine Prüfsumme über Bestellkennungen und Änderungszeitpunkte des Monats (eine Einwegzahl; aus ihr lässt sich keine Bestellung zurückrechnen). Weichen die Zahlen eines Monats voneinander ab, nennt die Saldofest-App diesen Monat in ihrer Antwort; das Plugin vergleicht ihn dann weiter mit — auch wenn er länger als vier Monate zurückliegt —, bis beide Seiten wieder übereinstimmen.', 'saldofest' ),
					__( 'Weicht ein Monat ab, fragt das Plugin gezielt nach: Es überträgt für diesen Monat je gebuchter Bestellung die Bestellkennung, den Änderungszeitpunkt, den Gesamtbetrag in Cent und die Schlüsselmarke, dazu je Erstattung des Monats die Erstattungskennung und die Bestellkennung, in Kennungsbereichen (Kennungsbereich der Rückfrage). Die Saldofest-App nennt die Bestellungen, die sie anders hält; was es im Shop gibt, überträgt das Plugin neu, und für eine Bestellung, die es nicht mehr gibt, meldet es nur ihre Bestellkennung, dazu die höchste Bestellkennung des Shops.', 'saldofest' ),
				),
				array(),
				array(),
			),
			array(
				__( '5. Nur nach Ihrer ausdrücklichen Freigabe: Rechnungsbilder', 'saldofest' ),
				array(
					__( 'Der Schalter „Rechnungsbilder übertragen“ (Einstellungen · Freigabe der Rechnungsbilder) ist ab Werk aus. Schalten Sie ihn ein, überträgt das Plugin stapelweise — mit der Angabe des Monats, zu dem der Stapel gehört — je Rechnung die Rechnungsnummer, die Bestellkennung, die SHA-256-Prüfsumme der Datei und die Rechnungs-PDF selbst, und zwar auch für die bereits ausgestellten Rechnungen des laufenden Monats und der drei Monate davor, nicht nur für künftige; Stornobelege und stornierte Rechnungen nicht.', 'saldofest' ),
					__( 'Diese Dateien enthalten Namen und Anschrift Ihrer Kunden, die gekauften Positionen und, im eingebetteten Rechnungsdatensatz, deren E-Mail-Adresse sowie eine erfasste Umsatzsteuer-Identifikationsnummer. Solange der Shop verbunden ist, löscht ein Widerruf des Schalters die übertragenen Bilder binnen 24 Stunden auf dem Server — auch nach dem Ende eines Abos, denn er reist mit der stündlichen Meldung (Punkt 7). Ist der Shop schon getrennt, löschen Sie die Bilder in der Saldofest-App unter Einstellungen · Shops · „Rechnungsbilder löschen“.', 'saldofest' ),
				),
				array(),
				array(),
			),
			array(
				__( '6. Für jeden abgeschlossenen Monat: der Monatsstand', 'saldofest' ),
				array(
					__( 'Sobald ein Monat abgeschlossen ist (ab 0:00 Uhr am Ersten des Folgemonats, deutsche Zeit), rechnet das Plugin ihn im Hintergrund und überträgt ihn — für die drei Monate vor dem laufenden und für jeden weiteren Monat, den die Saldofest-App anfordert (Punkt 7). Zuerst kündigt es den Stand an: Monat und Prüfsumme des Monatsstands, Prüfsumme der Buchungen, Länge der Datei, SHA-256-Prüfsumme der Datei, Zahl der Teile, Stichzeit der Berechnung und Rechenfassung des Plugins. Dann folgt die Datei in Teilen, jede Zeile mit Satzart. Sie enthält:', 'saldofest' ),
				),
				array(
					__( 'zur Berechnung: Kennung der Berechnung, Stichzeit der Berechnung, Erstellzeitpunkt der Datei, Shop-Kennung in der Saldofest-App, Adressschlüssel der Installation, Plugin-Version, WooCommerce-Version, WordPress-Version, PHP-Version und Rechenfassung des Plugins', 'saldofest' ),
					__( 'die Einstellungen, mit denen gerechnet wurde — dieselben wie unter Punkt 3 —, dazu die Schema-Fassung der Datei, den Monat des Monatsstands und Ihre Freigaben des Monats', 'saldofest' ),
					__( 'je Buchungszeile genau die Werte des DATEV-Stapels: Betrag in Cent, Soll-/Haben-Kennzeichen, Konto, Gegenkonto, BU-Schlüssel, Tag des Belegdatums, Monat des Belegdatums, Belegnummer (Rechnungs- oder Bestellnummer), Buchungstext („Bestellung“ mit der Bestellnummer), EU-Bestimmungsland, EU-Steuersatz, Rechnungsdatum, Transaktionskennung und bei EU-Geschäftskunden die USt-IdNr. des Käufers', 'saldofest' ),
					__( 'zu jeder Buchungszeile außerdem: Art des Vorgangs (Bestellung oder Erstattung), Kennung des Vorgangs, Bestellkennung, Bestellnummer, Sortierschlüssel der Buchungszeile und die Rechnungsnummer als Schlüssel des Rechnungsbilds', 'saldofest' ),
					__( 'je Bestellung des Monats und je Bestellung mit Erstattung im Monat ihre Zahlungsangaben aus Punkt 2 und ob die Bestellung in diesem Monat angelegt wurde', 'saldofest' ),
					__( 'je Vorgang, der nicht gebucht wird (fremde Währung oder Datenfehler im Shop): Art und Kennung des Vorgangs, Bestellkennung, Bestellnummer, Währung und Betrag in fremder Währung oder Art des Datenfehlers und Betrag in Euro, Zeitpunkt des Vorgangs und Monat der Bestellung', 'saldofest' ),
					__( 'je Prüfpunkt der Prüfliste: Code des Prüfpunkts, Schwere des Prüfpunkts, Satz des Prüfpunkts (er kann Bestellnummern nennen), weitere Bestellnummern und Zahl weiterer Bestellungen, Verweis in Ihre WordPress-Verwaltung und Beschriftung des Verweises', 'saldofest' ),
					__( 'den Erlösteil des Begleitblatts: Anzahl der Bestellungen im Buchungsstapel, Bruttosumme des Monats, Bruttosumme je Steuersatz mit Steuer laut DATEV und Steuer laut Bestellungen, Bruttosumme je Gegenkonto mit Erstattungen und Steuer, Anzahl der Erstattungen im Buchungsstapel, Summe der Erstattungen, Rundungsausgleich in Cent mit Bestellnummer und Herkunft des Rundungsausgleichs', 'saldofest' ),
					__( 'aus dem Erlösteil außerdem: die Bestellnummern, die eine Freigabe ausgenommen hat, die Zahl der Erstattungen außerhalb des Buchungsstapels, die Zahl der Bestellungen nach Großbritannien ohne Steuer und die der Bestellungen ohne Land', 'saldofest' ),
					__( 'zum Schluss: Ergebnis des Monats, Code einer Störung, Zahl der Buchungszeilen, je Konto das Konto, die Summe im Soll je Konto und die Summe im Haben je Konto, die Prüfsumme der Buchungen und die Prüfsumme des Monatsstands', 'saldofest' ),
				),
				array(
					__( 'Nicht übertragen werden auch hier Produktnamen sowie Namen, Anschriften und E-Mail-Adressen Ihrer Endkunden. Ändert sich eine Bestellung, geht der neu gerechnete Stand hinaus; einen abgelösten Stand, der nie an Ihre Kanzlei ging, löscht die Saldofest-App nach 30 Tagen. Änderungen direkt in der Datenbank bemerkt das Plugin nicht; speichern Sie jede betroffene Bestellung danach einmal in WooCommerce.', 'saldofest' ),
				),
			),
			array(
				__( '7. Stündlich: die Meldung an die Saldofest-App', 'saldofest' ),
				array(
					__( 'Solange ein Konto verbunden ist, meldet sich das Plugin einmal in der Stunde. Es überträgt Plugin-Version, WooCommerce-Version, WordPress-Version, PHP-Version und Rechenfassung des Plugins, die Adresse Ihrer WordPress-Verwaltung (für die Verweise der Prüfliste), den Umgebungstyp der WordPress-Installation, die Freigabe der Rechnungsbilder (ein Widerruf wirkt so auch nach dem Ende eines Abos) und', 'saldofest' ),
				),
				array(
					__( 'je Monat, den die Saldofest-App beobachtet: Monat des Monatsstands, Prüfsumme des Monatsstands (nur, wenn das Plugin sie eben gegen Ihren Shop geprüft hat) und Zustand der Berechnung', 'saldofest' ),
					__( 'je Buchungsstapel, den das Plugin selbst erzeugt hat: Monat eines eigenen Buchungsstapels, Laufnummer des Buchungsstapels, Zeilenzahl des Buchungsstapels, SHA-256-Prüfsumme des Buchungsstapels und Erstellzeitpunkt des Buchungsstapels — damit die Saldofest-App weiß, welcher Monat schon als Stapel an Ihre Kanzlei gegangen sein kann', 'saldofest' ),
					__( 'je Bestellstatus, den Ihr Shop oder eine Erweiterung angelegt hat (nicht die von WooCommerce selbst): Kennung des eigenen Bestellstatus und Name des eigenen Bestellstatus — damit die Saldofest-App ihn so nennt, wie Ihr Shop ihn zeigt', 'saldofest' ),
				),
				array(),
			),
			array(
				__( '8. Anfragen ohne Bestelldaten', 'saldofest' ),
				array(
					__( 'Diese Anfragen tragen nur die Kopfzeilen, die jede Anfrage trägt: Shop-Kennung, Zeitpunkt und Signatur, die Vertragsfassung und den Kontrollwert, an dem die Saldofest-App eine Kopie oder zurückgespielte Sicherung Ihres Shops erkennt.', 'saldofest' ),
				),
				array(
					__( 'wenn Sie den Bereich „Abgleich“ öffnen, und als Verbindungsprobe, solange die Verbindung gestört ist: den Stand Ihres Kontos und die Liste der Buchungsstapel der Saldofest-App abfragen', 'saldofest' ),
					__( 'wenn Sie im Bereich „Abgleich“ einen Buchungsstapel der Saldofest-App laden: die Datei selbst abrufen', 'saldofest' ),
					__( 'wenn Sie den Zugang erneuern: einen neuen Zugangsschlüssel anfordern', 'saldofest' ),
					__( 'wenn Sie „Verbindung trennen“ wählen, und wenn Sie das Plugin löschen, solange es verbunden ist: den Zugang des Shops in der Saldofest-App widerrufen', 'saldofest' ),
				),
				array(),
			),
		);
	}

	/**
	 * The answers (base set Blaupause 3.15), in groups. Each answer is a list
	 * of paragraphs with the sentence that says what to do first, and each
	 * entry names its group, so the reader finds a question by its heading.
	 * The readme and the website ask only questions answered here.
	 *
	 * @return array<int, array{0: string, 1: string, 2: array<int, string>}>
	 */
	private static function faq(): array {
		$export   = __( 'Export und DATEV', 'saldofest' );
		$rechnung = __( 'E-Rechnung', 'saldofest' );
		$abgleich = __( 'Abgleich und Daten', 'saldofest' );
		$technik  = __( 'Technik und Recht', 'saldofest' );
		return array(
			array(
				$export,
				__( 'Verändert Saldofest meinen Shop?', 'saldofest' ),
				array(
					__( 'Der Buchungsexport liest Ihre Bestellungen, Steuersätze und Zahlarten nur; er ändert keine davon. Saldofest führt eigene Datenbanktabellen und den Ordner wp-content/uploads/saldofest. Erst das Rechnungsmodul wirkt, sobald Sie es einschalten, gegenüber Ihrer Kundschaft: Es hängt Rechnungen an Bestellmails. Ohne ein verbundenes Konto sendet das Plugin nichts von selbst an Saldofest; nur eine Meldung über „Problem melden“, die Sie selbst absenden, geht an support@saldofest.de.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Nimmt meine Kanzlei die Datei an?', 'saldofest' ),
				array(
					__( 'Ihre Kanzlei importiert sie wie jeden Buchungsstapel im DATEV-Format, und das Begleitblatt zeigt, welche Konten verwendet wurden. Jede Zuordnung ist unter Einstellungen änderbar. Sprechen Sie vor dem ersten Monat mit Ihrer Kanzlei: Sie entscheidet, auf welche Konten gebucht wird und ab welchem Monat sie den Stapel übernimmt. Beispieldateien – ein Buchungsstapel und sein Begleitblatt – stehen auf saldofest.de/fuer-steuerberater/#beispiele.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Bucht Saldofest direkt in DATEV?', 'saldofest' ),
				array(
					__( 'Nein; es erzeugt eine Datei im DATEV-Format, die Ihre Kanzlei importiert. Das ist bewusst so: kein Zugriff auf Kanzleisysteme, keine Partnerschaft nötig, volle Kontrolle bei Ihrer Kanzlei.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Welche Konten verwendet der Export?', 'saldofest' ),
				array(
					__( 'Standardkonten nach SKR03/04 (Tabelle im Begleitblatt); jede Zuordnung ist unter Einstellungen änderbar und Ihre Kanzlei kann sie prüfen.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Warum weicht der Umsatz vom WooCommerce-Bericht ab?', 'saldofest' ),
				array(
					__( 'Der Export zählt nach Buchungslogik (Tag der Zahlung nach deutscher Zeit, ohne vermerkte Zahlung der Tag der Bestellung; Erstattungen als eigene Buchungen); die Berichte von WooCommerce zählen teils anders (Bestelldatum, Zeitzone, Status). Das Begleitblatt weist die Zählweise aus.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Gegen welches Konto bucht eine Erstattung?', 'saldofest' ),
				array(
					__( 'Gegen das Konto der Zahlart ihrer Bestellung — so, als wäre das Geld auf demselben Weg zurückgegangen. Ob Sie über den Zahlungsdienst, per Überweisung oder als Guthaben erstattet haben, sagt WooCommerce nicht verlässlich.', 'saldofest' ),
					__( 'Haben Sie per Überweisung, bar oder als Guthaben oder Gutschein erstattet, sagen Sie es Ihrer Kanzlei: Sie bucht diese Erstattung auf das richtige Konto um. Sonst stimmt das Konto Ihres Zahlungsdienstes nicht mehr mit dessen Auszug, und die Rücküberweisung auf dem Bankauszug mindert den Umsatz ein zweites Mal. Das Begleitblatt nennt die Regel unter „Zählweise“.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Ich versteuere nach vereinnahmten Entgelten (Ist-Versteuerung, § 20 UStG). Passt das?', 'saldofest' ),
				array(
					__( 'Ja. Der Buchungsstapel datiert jede Bestellung auf den Tag ihrer Zahlung, den WooCommerce vermerkt — bei Karte und PayPal der Tag der Bestellung, bei Vorkasse der Tag, an dem Sie den Zahlungseingang bestätigen. Wird vor der Lieferung bezahlt, entsteht die Umsatzsteuer mit der Zahlung, bei Ist- wie bei Soll-Versteuerung. Ohne vermerkte Zahlung gilt der Tag der Bestellung.', 'saldofest' ),
					__( 'Eine Grenze bleibt: Bei Kauf auf Rechnung, Ratenkauf und Nachnahme vermerkt WooCommerce die Zahlung meist schon, wenn die Bestellung in Bearbeitung geht. Die Umsatzsteuer entsteht dann erst mit der Lieferung (Soll-Versteuerung) oder dem Zahlungseingang (Ist-Versteuerung nach § 20 UStG). Liegt dazwischen ein Monatswechsel, besprechen Sie die Abgrenzung mit Ihrer Kanzlei — das Begleitblatt nennt die Zählweise des Stapels, nicht aber, welche Bestellungen auf Rechnung, in Raten oder per Nachnahme liefen.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Kann ich den Buchungsstapel erneut erstellen oder ändern?', 'saldofest' ),
				array(
					__( 'Ein erstellter Export wird nie überschrieben (Absicht: Nachvollziehbarkeit). Sie können jederzeit einen neuen Export desselben Monats erzeugen; er erhält eine neue laufende Nummer und das Begleitblatt kennzeichnet ihn als Wiederholungslauf. Er ersetzt den früheren Lauf: Ihre Kanzlei löscht den früheren Stapel vor dem Import oder storniert ihn per Generalumkehr, wenn er schon festgeschrieben ist — sonst bucht sie jeden Umsatz zweimal.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Der Import in DATEV meldet einen Fehler — was nun?', 'saldofest' ),
				array(
					__( 'Senden Sie uns bitte die Diagnosedatei (Hilfe & Diagnose) und die Fehlermeldung von DATEV an support@saldofest.de. Häufigste Ursache: Berater- oder Mandantennummer stehen noch auf dem Platzhalter (Einstellungen · Kanzleidaten).', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Die Konten waren falsch, und die Monate liegen schon bei meiner Kanzlei. Was nun?', 'saldofest' ),
				array(
					__( 'Berichtigen Sie die Zuordnung unter Einstellungen und erstellen Sie für jeden betroffenen Monat einen neuen Buchungsstapel. Er erhält eine neue laufende Nummer, und das Begleitblatt kennzeichnet ihn als Wiederholungslauf.', 'saldofest' ),
					__( 'Der neue Stapel ersetzt den früheren: Ihre Kanzlei löscht den früheren vor dem Import oder storniert ihn per Generalumkehr, wenn er schon festgeschrieben ist. Ist mit den falschen Zahlen schon eine Umsatzsteuer-Voranmeldung abgegeben, sprechen Sie mit Ihrer Kanzlei über die Berichtigung (§ 153 AO).', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Mein Steuerberater will Einzeldebitoren je Kunde — geht das?', 'saldofest' ),
				array(
					__( 'Der Buchungsstapel arbeitet bewusst ohne Einzeldebitoren: Jede Buchung läuft gegen das Konto der Zahlart; die Nummer im Belegfeld erhält die Nachvollziehbarkeit je Beleg (bei hunderten Endkunden gängige Praxis für Shop-Schnittstellen). Einzeldebitoren sind nicht geplant; die Seite für Steuerberater (saldofest.de/fuer-steuerberater/) beschreibt das Modell für Ihre Kanzlei, mit Beispielstapeln.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Was ist das Belegbilder-Paket und wie importiert meine Kanzlei es?', 'saldofest' ),
				array(
					__( 'Eine ZIP-Datei, die den Buchungsstapel, die Rechnungsbilder und eine Zuordnungsdatei enthält. Ihre Kanzlei überträgt die ZIP-Datei unentpackt über DATEV Belegtransfer, in ein Verzeichnis, das dort als XML-Schnittstelle eingerichtet ist, und importiert den Buchungsstapel wie gewohnt; sobald sie die Buchungsinformationen zurückschreibt, hängen die Rechnungsbilder an den passenden Buchungen. Die CSV-Datei im Paket und die einzelne sind derselbe Stapel, importiert wird er nur einmal. Wenn Ihre Kanzlei lieber nur den Stapel möchte, laden Sie weiterhin die einzelne CSV-Datei herunter — beide Wege stehen dauerhaft nebeneinander.', 'saldofest' ),
					__( 'Das Paket entsteht nur aus Rechnungen, die Saldofest ausgestellt hat (Bereich „E-Rechnung“); stellt ein anderes Plugin Ihre Rechnungen aus, gibt es keins. Und es setzt voraus, dass Ihre Kanzlei für Sie einen Bestand in DATEV Unternehmen online (Belege online) führt; ohne ihn importiert sie nur den Buchungsstapel.', 'saldofest' ),
				),
			),
			array(
				$export,
				__( 'Was kann Saldofest nicht?', 'saldofest' ),
				array(
					// Every limit of the kind "never" from the shared scope list, with its heading; a probe keeps both directions.
					__( 'Keine Buchhaltungssoftware: Saldofest führt keine Konten. Keine Steuerberatung: Was steuerlich richtig ist, entscheidet Ihre Kanzlei. Kein Zugriff auf Kanzleisysteme: Sie geben Ihrer Kanzlei eine Datei, die sie importiert. Keine Umsatzsteuer-Voranmeldung: Saldofest meldet nichts ans Finanzamt. Kein Peppol-Zugang: E-Rechnungen gehen per E-Mail hinaus. Keine Lieferscheine, Proforma-Rechnungen oder Zahlungserinnerungen: Saldofest stellt Rechnungen und Stornorechnungen aus. Keine Ladenkasse, keine Bareinnahmen.', 'saldofest' ),
					__( 'Marktplätze: Bestellungen, die nur auf Amazon, eBay oder einem anderen Marktplatz stehen, liest Saldofest nicht, und ein Shop, der selbst Marktplatz mehrerer Anbieter ist, passt nicht. Andere Shopsysteme: Saldofest ist für WooCommerce. Fremdwährung: Ihr Shop muss in Euro abrechnen. Abweichendes Wirtschaftsjahr: Ihr Geschäftsjahr muss das Kalenderjahr sein. Sehr große Monate: Ergibt ein Monat mehr als 99.997 Buchungszeilen, hält Saldofest ihn an.', 'saldofest' ),
					__( 'Andere Kontenrahmen: Saldofest kennt SKR03 und SKR04. Einzeldebitoren: Gebucht wird gegen das Konto der Zahlart. Sammeldebitor: Auch ein gemeinsames Kundenkonto für alle Shopkäufe führt der Buchungsstapel nicht. Neue Fahrzeuge an Kunden im EU-Ausland: Diese Sonderregeln bildet Saldofest nicht ab.', 'saldofest' ),
					__( 'Im kostenpflichtigen Abgleich: Ein Zahlungskonto für mehrere Shops gleicht Saldofest nicht ab — ein PayPal-, Stripe- oder Klarna-Konto gehört zu genau einem Shop. Zahlungsdaten aus der Zeit vor dem Verbinden holt es nur ab dem Beginn des dritten vollen Monats davor. WooPayments und Zahlarten anderer Abrechner (etwa Mollie, Unzer, Payone) stehen im Buchungsstapel, abgeglichen werden sie nicht; ebenso Kustom Checkout (früher Klarna Checkout). Beim Rechnungseingang: Eingangsrechnungen nur als PDF- oder XML-Anhang — eine Rechnung im Text der Mail, hinter einem Download-Link oder in einem ZIP-Archiv kommt an der Empfangsadresse nicht an, und über Peppol kommt nichts an.', 'saldofest' ),
					__( 'Was jede Grenze für Sie und Ihre Kanzlei bedeutet, steht auf saldofest.de/fuer-wen/.', 'saldofest' ),
				),
			),
			array(
				$rechnung,
				__( 'Stellt Saldofest E-Rechnungen aus (ZUGFeRD/XRechnung)?', 'saldofest' ),
				array(
					__( 'Ja, und zwar im kostenlosen Plugin. Ausgehend stellt Saldofest ZUGFeRD 2.5 im Profil EN 16931 aus (PDF/A-3 mit eingebetteten Rechnungsdaten) und auf Wunsch XRechnung 3.0.2 für Bestellungen mit Käuferreferenz — bei Behörden die Leitweg-ID; vor dem Versand wird jede Rechnung gegen das XML-Schema ihres Profils und gegen Saldofests eigene Regeln (Pflichtangaben, Summen, Steuerkategorien) geprüft.', 'saldofest' ),
					__( 'Behörden des Bundes nehmen Rechnungen nur über ihr Rechnungsportal an (OZG-RE), Länder und Kommunen über eigene Portale — eine E-Mail an die Behörde genügt dort nicht. Die XRechnung dafür laden Sie im Bereich „E-Rechnung“ in der Rechnung mit dem Knopf „XML“ herunter und reichen sie im Portal ein.', 'saldofest' ),
					sprintf(
						/* translators: 1: turnover of the previous year above which the duty starts with 2027, e.g. "800.000 €", 2: the limit of a small-amount invoice, e.g. "250 €" */
						__( 'Eingehende E-Rechnungen nimmt der kostenpflichtige Dienst unter einer eigenen Empfangsadresse entgegen und bewahrt das Original unverändert auf, solange Ihr Abo läuft; nach dem Vertragsende bleiben 90 Tage für den Vollexport, die gesetzliche Aufbewahrung liegt bei Ihnen. Die Pflicht gilt nur zwischen Unternehmen im Inland: Empfangen können muss E-Rechnungen jedes Unternehmen seit 1.1.2025, auch ein Kleinunternehmer; ausstellen müssen sie für Umsätze ab 2027 Unternehmen mit mehr als %1$s Gesamtumsatz im Vorjahr, für Umsätze ab 2028 alle übrigen. Nicht verlangt ist die E-Rechnung bei Rechnungen an Privatkunden, bei Kleinbeträgen bis %2$s und von Kleinunternehmern.', 'saldofest' ),
						Money::format_eur_ganz( InvoiceTab::PFLICHT_2027_VORJAHR_CENTS ),
						Money::format_eur_ganz( RuntimeChecks::KLEINBETRAG_CENTS )
					),
					__( 'Maßgeblich für das Ausstellen ist zuerst das Jahr der Lieferung oder Leistung. Dazu kommt eine Frist für die Rechnung selbst: Nach dem Gesetz muss eine herkömmliche Rechnung über eine Lieferung oder Leistung aus 2026 bis zum 31.12.2026 übermittelt sein (§ 27 Abs. 38 Nr. 1 UStG). Das Bundesfinanzministerium lässt sie noch gelten, wenn sie bis zum 30.06.2027 ausgestellt und übermittelt ist (Fragen und Antworten zur E-Rechnung, Frage 11).', 'saldofest' ),
				),
			),
			array(
				$rechnung,
				__( 'Eine falsche Rechnung ist schon bei meiner Kundschaft. Was tue ich?', 'saldofest' ),
				array(
					__( 'Eine ausgestellte Rechnung lässt sich nicht ändern; sie gilt, wie sie ist. Stellen Sie im Bereich „E-Rechnung“ zu ihr eine Stornorechnung aus: Sie hebt die Rechnung in voller Höhe auf, und Saldofest schickt sie an die E-Mail-Adresse der Bestellung; die Meldung danach sagt, ob der Versand geklappt hat.', 'saldofest' ),
					__( 'Korrigieren Sie danach die Bestellung und wählen Sie an ihr die Bestellaktion „Rechnung ausstellen (Saldofest)“: Die neue Rechnung trägt eine neue Nummer und ersetzt die stornierte. Was die Korrektur für Ihre Umsatzsteuer bedeutet, klärt Ihre Kanzlei.', 'saldofest' ),
				),
			),
			array(
				$rechnung,
				__( 'Wie nehme ich meine Rechnungen mit, wenn ich den Shop aufgebe oder wechsle?', 'saldofest' ),
				array(
					__( 'Im Bereich „E-Rechnung“ unter der Rechnungsliste steht für jedes Jahr ein ZIP: alle Rechnungen und Stornorechnungen als PDF und XML, das Rechnungsausgangsbuch als CSV und der Nummernkreis mit seinen Lücken. Laden Sie jedes Jahr herunter, bevor Sie den Shop abschalten, und bewahren Sie die ZIPs acht Jahre auf (§ 14b UStG) — maßgeblich sind die XML-Dateien. Solange der Shop läuft, liegen die Originale im Rechnungsarchiv des Shops.', 'saldofest' ),
				),
			),
			array(
				$rechnung,
				__( 'Wie bekommt meine Kundschaft die Rechnung?', 'saldofest' ),
				array(
					__( 'Sie hängt an der ersten Mail, die Ihr Shop der Kundschaft nach der Ausstellung zur Bestellung schickt — meist an der Bestellbestätigung, in Shops mit Germanized an der Mail „Zahlung erhalten“. Spätere Statusmails, etwa zu „Abgeschlossen“, tragen sie nicht noch einmal; so liest der Rechnungseingang eines Geschäftskunden sie nicht doppelt ein. Folgt keine solche Mail, versendet Saldofest die Rechnung als eigene E-Mail, frühestens sechs Minuten nach der Ausstellung, beim nächsten Lauf des Zeitplans von WordPress.', 'saldofest' ),
					__( 'Wer die Rechnung lieber getrennt von den Bestellmails verschickt, nimmt unter „E-Rechnung · Rechnungsangaben“ bei „Versand“ den Haken heraus: Dann schickt Saldofest die Rechnung einmal als eigene E-Mail an die E-Mail-Adresse der Bestellung.', 'saldofest' ),
				),
			),
			array(
				$rechnung,
				__( 'Sind die Teile, die meine Kundschaft sieht, barrierefrei?', 'saldofest' ),
				array(
					__( 'Was Saldofest Ihrer Kundschaft zeigt, je nach Ihren Einstellungen: in der Kasse die Felder „USt-IdNr.“, „Leitweg-ID / Käuferreferenz“ und „E-Mail für Rechnungen“, dazu „Firmenname“, wenn Ihr Shop das Firmenfeld ausblendet, samt den Meldungen zu diesen Feldern; in der Bestellbestätigung und bei der Bestellung im Kundenkonto den Link „Rechnung … herunterladen“, bei einer XRechnung dazu „als XRechnung (XML)“; in der Bestellliste des Kundenkontos den Knopf „Rechnung“; in der Bestellmail einen Satz zur Rechnung und die Rechnung als Anhang, sonst eine eigene Rechnungsmail; eine Fehlerseite, wenn ein Rechnungslink nicht mehr gilt; und die PDF-Rechnung selbst.', 'saldofest' ),
					__( 'Die Kassenfelder sind beschriftete Felder von WooCommerce, ihre Hinweise sind mit dem Feld verbunden. Die PDF-Rechnung ist ein PDF/A-3b mit Dokumentsprache und Titel, aber ohne Struktur-Tags: Ein Vorleseprogramm liest sie als Text ohne Tabellenstruktur; die vollständigen Rechnungsdaten stehen maschinenlesbar in der eingebetteten XML-Datei.', 'saldofest' ),
					__( 'Ob das Barrierefreiheitsstärkungsgesetz für Ihren Shop gilt, hängt an Ihrem Unternehmen – Kleinstunternehmen mit weniger als zehn Beschäftigten und höchstens zwei Millionen Euro Jahresumsatz oder Jahresbilanzsumme sind ausgenommen (§ 2 Nr. 17, § 3 Abs. 3 BFSG). Gilt es, prüfen Sie Ihren Shop als Ganzes, diese Teile eingeschlossen.', 'saldofest' ),
				),
			),
			array(
				$rechnung,
				__( 'Ich habe schon ein Rechnungs-Plugin (Germanized Pro, PDF Invoices …). Was passiert mit den Nummern?', 'saldofest' ),
				array(
					__( 'Jede Bestellung bekommt genau eine Rechnung, und keine Rechnungsnummer darf es zweimal geben. Saldofest erkennt die bekannten Rechnungs-Plugins und fragt beim Einrichten genau einmal, wer die Rechnungen des Shops ausstellt; hängt das andere Plugin selbst Rechnungen an Kundenmails, hält Saldofest seine an, damit niemand zwei bekommt. Bleibt das andere Plugin zuständig, stellt Saldofest keine Rechnungen aus und nutzt weiterhin die Bestellnummer im Belegfeld — Buchungsexport und Abgleich funktionieren unverändert; ein Belegbilder-Paket entsteht dann nicht, denn es entsteht nur aus Rechnungen, die Saldofest ausgestellt hat. Rechnungen außerhalb des Shops schreiben Sie weiter in Ihrem Buchhaltungsprogramm – mit einem eigenen Nummernkreis, etwa einem anderen Präfix.', 'saldofest' ),
				),
			),
			array(
				$abgleich,
				__( 'Was passiert mit meinen Daten beim Abgleich?', 'saldofest' ),
				array(
					__( 'Übertragen werden Bestell-Basisdaten, Ihre Kanzlei-Einstellungen und für jeden abgeschlossenen Monat der Monatsstand — die Buchungszeilen, wie sie im DATEV-Stapel stehen — an Server in Deutschland; keine Produktnamen, keine Namen und keine Anschriften Ihrer Endkunden. Dazu meldet sich das Plugin stündlich mit seinen Fassungen, und jede Bestellung trägt eine Prüfmarke ihres Bestellschlüssels.', 'saldofest' ),
					__( 'Von PayPal, Stripe und Klarna holt die Saldofest-App Zahlungen, Gebühren und Auszahlungen; Stripe liefert zu einer Zahlung auch Name, E-Mail-Adresse und Kartenmerkmale des Käufers mit, die Saldofest-App liest daraus nur die Kennungen der Zahlung und speichert die übrigen Angaben nicht.', 'saldofest' ),
					__( 'Rechnungsbilder gehen nur mit, wenn Sie unter Einstellungen · Freigabe der Rechnungsbilder den Schalter „Rechnungsbilder übertragen“ einschalten — ab Werk ist er aus. Ein Widerruf löscht sie binnen 24 Stunden, solange der Shop verbunden ist; ist er getrennt, löschen Sie sie in der Saldofest-App unter Einstellungen · Shops · „Rechnungsbilder löschen“.', 'saldofest' ),
					__( '„Verbindung trennen“ im Bereich „Einstellungen“ beendet jede Übertragung. Jede Adresse, die das Plugin anspricht, und jede übertragene Angabe nennt das Plugin unter „Hilfe & Diagnose“ im Abschnitt „Was Saldofest an die Saldofest-App überträgt“. Details: Datenschutzerklärung und AVV.', 'saldofest' ),
				),
			),
			array(
				$abgleich,
				__( 'Wie kommen meine Eingangsrechnungen in Saldofest?', 'saldofest' ),
				array(
					__( 'Im kostenpflichtigen Dienst bekommt Ihr Shop eine eigene Empfangsadresse. Geben Sie sie Lieferanten als E-Mail-Adresse für Rechnungen an oder leiten Sie Rechnungen aus Ihrem Postfach dorthin weiter. Die Saldofest-App liest die strukturierten Daten aus und bewahrt das Original unverändert auf, solange Ihr Abo läuft; nach dem Vertragsende bleiben 90 Tage für den Vollexport, die gesetzliche Aufbewahrung liegt bei Ihnen. Ist in der Saldofest-App „Eingangsrechnungen der Periode beilegen“ eingeschaltet, legt sie die Rechnungen dem Monatsabschluss für Ihre Kanzlei bei. Gebucht werden sie nicht — das bleibt Aufgabe Ihrer Kanzlei.', 'saldofest' ),
				),
			),
			array(
				$abgleich,
				__( 'Ich nutze eine seltene Zahlart — wird sie unterstützt?', 'saldofest' ),
				array(
					__( 'Der Buchungsexport ja: Jede Zahlart, die in Ihren Bestellungen vorkommt, wird zugeordnet und gebucht — auch eine, deren Plugin längst deinstalliert ist, und auch Bestellungen, die WooCommerce ganz ohne Zahlart führt (im Bestellbereich angelegte etwa).', 'saldofest' ),
					__( 'Der automatische Gebühren-Abgleich greift auf die Auszahlungsdaten von Stripe, PayPal und Klarna zu — das sind die Anbieter mit einer dafür geeigneten Schnittstelle. Zahlungen über andere Anbieter erscheinen vollständig im Stapel; nur deren Gebühren bucht Ihre Kanzlei wie bisher vom Kontoauszug.', 'saldofest' ),
				),
			),
			array(
				$technik,
				__( 'Ich habe eine Testumgebung (Kopie) meines Shops. Was muss ich dort tun?', 'saldofest' ),
				array(
					__( 'Meist nichts: Eine Kopie unter einer anderen Adresse erkennt Saldofest selbst. Dort vergibt es keine Rechnungsnummern, verschickt keine Rechnungen und überträgt nichts an Ihr Saldofest-Konto; ein Hinweis in der WordPress-Verwaltung sagt es.', 'saldofest' ),
					__( 'Am einfachsten deaktivieren Sie Saldofest in der Kopie – deaktivieren, nicht löschen. Läuft eine Kopie unter derselben Adresse wie der echte Shop, etwa eine lokale Kopie mit umgeleiteter Adresse, kann Saldofest sie vom echten Shop nicht unterscheiden; dort würde „Löschen“ den Zugang des echten Shops in Ihrem Saldofest-Konto widerrufen.', 'saldofest' ),
				),
			),
			array(
				$technik,
				__( 'Ist das GoBD-konform?', 'saldofest' ),
				array(
					__( 'Saldofest erzeugt nachvollziehbare Exporte: Das Begleitblatt nennt die SHA-256-Prüfsumme des Buchungsstapels; damit kann Ihre Kanzlei prüfen, ob die Datei, die sie importiert, unverändert ist. Verantwortlich für die Ordnungsmäßigkeit der Buchführung bleibt allein Ihr Unternehmen, auch wenn Ihre Kanzlei bucht (GoBD Rz. 21); das Begleitblatt dokumentiert Kontenzuordnung, Summen und Zählweise eines Stapels und ersetzt keine Verfahrensdokumentation (GoBD Rz. 151 ff.).', 'saldofest' ),
					__( 'Rechnungen und Buchungsstapel legt Saldofest auf dem Webspace Ihres Shops ab. Aufbewahren müssen Sie sie im Inland oder in einem anderen EU-Staat, in einem Drittstaat nur mit Bewilligung des Finanzamts (§ 14b Abs. 2 und 5 UStG, § 146 Abs. 2a und 2b AO). Steht der Server Ihres Hosters außerhalb der EU, bewahren Sie deshalb eine Kopie im Inland auf oder klären die Bewilligung mit Ihrer Kanzlei.', 'saldofest' ),
				),
			),
			array(
				$technik,
				__( 'Wie lange muss ich Rechnungen und Exporte aufbewahren – und darf ich sie danach löschen?', 'saldofest' ),
				array(
					__( 'Rechnungen und Buchungsbelege acht Jahre, Bücher und Aufzeichnungen zehn Jahre (§ 147 AO, § 14b UStG). Die Frist beginnt mit dem Ende des Jahres, in dem das Dokument entstand, und kann länger laufen, solange das Finanzamt den Steuerbescheid noch ändern darf – im Zweifel fragt Ihre Kanzlei. Saldofest löscht nichts davon, auch nicht beim Deinstallieren. Ist eine Frist abgelaufen, müssen Sie Rechnungen mit Namen und Anschriften Ihrer Kundschaft löschen (Art. 17 Datenschutz-Grundverordnung). Die ersten Fristen für Belege aus Saldofest enden Ende 2034; bevor es so weit ist, bekommt das Plugin einen Weg, abgelaufene Jahrgänge geordnet zu löschen. Wer vorher von Hand löscht, bekommt von der täglichen Archivprüfung die Warnung, dass Belege fehlen – nach einer abgelaufenen Frist ist das erwartet.', 'saldofest' ),
				),
			),
			array(
				$technik,
				__( 'Funktioniert das mit Germanized oder German Market?', 'saldofest' ),
				array(
					__( 'Ja. Saldofest liest Bestellungen und Steuersätze, wie WooCommerce sie führt. Bieten Germanized Pro oder German Market an der Kasse ein Feld für die USt-IdNr. an, zeigt Saldofest kein zweites und liest die Nummer aus der Bestellung. Stellt eines dieser Plugins Ihre Rechnungen aus, erkennt Saldofest das und fragt beim Einrichten, wer die Rechnungen des Shops ausstellt. Folgt die Steuer auf Versand und Gebühren nicht den Steuersätzen der Waren, nennt die Prüfliste die Bestellungen — Germanized und German Market können sie anteilig besteuern. Mit einer echten Installation von German Market ist Saldofest noch nicht geprüft.', 'saldofest' ),
				),
			),
			array(
				$technik,
				__( 'Welche PHP-Version sollte mein Shop haben?', 'saldofest' ),
				array(
					__( 'Saldofest läuft ab PHP 8.1 mit 64 Bit und wird an beiden Enden der Spanne geprüft, die es zusagt, 8.1 und 8.6, und an der empfohlenen 8.4: Die vollständige Testsuite läuft bei jeder Änderung auf allen dreien, byteweise gegen dieselben Vergleichsdateien, und vor jeder Auslieferung wird das fertige Paket geladen und erzeugt ein Dokument. Die Fassungen dazwischen (8.2, 8.3, 8.5) laufen nicht durch die Prüfstrecke; sie liegen zwischen geprüften Fassungen. Fassungen nach PHP 8.6 sind noch nicht geprüft.', 'saldofest' ),
					__( 'Empfohlen ist 8.4 oder 8.6 — nicht aus Geschmack, sondern wegen einer Frist: Von den geprüften Fassungen bekommen nur diese beiden noch Sicherheitskorrekturen, 8.4 bis zum 31.12.2028 und 8.6 bis zum 31.12.2030. PHP 8.1 bekommt seit dem 31.12.2025 keine mehr, 8.2 nur noch bis zum 31.12.2026 und das ungeprüfte 8.3 bis zum 31.12.2027 (Quelle: php.net/supported-versions.php, abgerufen am 27.11.2026). Ein Shop, der Buchhaltungsdaten verarbeitet, sollte auf einer Fassung stehen, die noch Korrekturen erhält.', 'saldofest' ),
					__( 'Die Untergrenze bleibt trotzdem 8.1, weil verbreitete deutsche Hoster sie ausliefern — Sie müssen den Hoster nicht wechseln, um exportieren zu können. Welche Version bei Ihnen läuft, zeigt WordPress unter „Werkzeuge → Website-Zustand → Bericht“; umstellen lässt sie sich fast überall im Kundenmenü des Hosters.', 'saldofest' ),
				),
			),
			// The one way that keeps the connection - deleting runs uninstall.php and revokes the shop's access.
			array(
				$technik,
				__( 'Wie spiele ich eine neue Fassung ein?', 'saldofest' ),
				array(
					__( 'Neue Fassungen bietet WordPress unter Dashboard → Aktualisierungen und unter Plugins → Installierte Plugins an; aktualisieren Sie dort. Spielen Sie eine Datei einmal von Hand ein, dann wie die erste: unter Plugins → Neues Plugin hinzufügen → Plugin hochladen wählen, dann „Aktuelle Version durch hochgeladene ersetzen“. Beim Ersetzen bleiben Einstellungen, Rechnungen und Exporte erhalten.', 'saldofest' ),
					__( 'Bitte löschen Sie das Plugin vorher nicht, das trennt die Verbindung zur Saldofest-App: Löschen widerruft den Zugang des Shops, und ist unter Einstellungen „Einstellungen und Ereignisprotokoll mit entfernen.“ angehakt, gehen auch Ihre Einstellungen samt Kontenzuordnung und Rechnungsangaben verloren. Ausgestellte Rechnungen und Buchungsstapel bleiben in jedem Fall.', 'saldofest' ),
				),
			),
			// The liability wording comes from a shared list; a probe keeps the two equal.
			array(
				$technik,
				__( 'Wer haftet, wenn das Plugin einen Fehler macht?', 'saldofest' ),
				array(
					__( 'Saldofest überlässt Ihnen das Plugin unentgeltlich. Für Schäden aus seiner Nutzung haften wir nur bei Vorsatz und grober Fahrlässigkeit, für Sach- und Rechtsmängel nur, wenn wir einen Mangel arglistig verschwiegen haben (§§ 521, 523, 524 BGB). Nutzen Sie das Plugin im Zusammenhang mit dem kostenpflichtigen Dienst (Übertragung von Bestellungen, Einstellungen, Kontenzuordnung und Belegen an den Dienst) oder läuft für Ihr Konto ein Abonnement des Dienstes, gilt für Schäden aus der Nutzung des Plugins statt des vorigen Satzes § 13 der Nutzungsbedingungen des Dienstes entsprechend; so bestimmt es deren § 2 Abs. 5. Unberührt bleiben die Haftung für Schäden aus der Verletzung des Lebens, des Körpers oder der Gesundheit und die Haftung nach dem Produkthaftungsgesetz.', 'saldofest' ),
					__( 'Prüfen Sie Buchungsstapel und Rechnungen, bevor Sie sie an Ihre Kanzlei oder Ihre Kundschaft weitergeben.', 'saldofest' ),
				),
			),
		);
	}
}
