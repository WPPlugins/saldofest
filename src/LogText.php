<?php
/**
 * German sentence for every event code the plugin records.
 *
 * `Log::write()` takes two things that look alike and are not: a stable
 * code, and a developer message. The message is written for whoever reads a
 * stack trace: English, untranslatable, and it may interpolate an order
 * number. The two surfaces that show events - the event log under "Hilfe &
 * Diagnose" and the diagnose file - promise not to show order numbers.
 *
 * A promise about what a surface shows is kept by not handing it the
 * string. The code is the fact; this file turns it into the sentence, and
 * the allow list below decides which context values may appear in it.
 * Anything not listed is not printed, so a new context key cannot leak by
 * being forgotten, only by being added here on purpose.
 *
 * The developer message stays in `saldofest_log.message` for whoever has
 * database access to the shop; it never reaches a screen or a download.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Code -> German sentence, plus the context values that may be shown.
 */
final class LogText {

	/**
	 * Context keys that may appear in a rendered sentence.
	 *
	 * Deliberately an allow list. `order`, `orders`, `invoice`, `invoices`,
	 * `numbers`, `id`, `key`, `sha256` and `plugins` are absent on purpose:
	 * they identify a customer's order, a document or the shop's other
	 * software, and the two surfaces promise not to carry them. `user` is the
	 * numeric id of the account, never a name; `regeln` are the rules an
	 * invoice check broke - check and field name, never a value.
	 *
	 * @var array<int, string>
	 */
	private const SHOWN = array(
		'period',
		'run',
		'months',
		'removed',
		'seconds',
		'table',
		'was',
		'count',
		'total',
		'rejected',
		'failures',
		'ceiling',
		'http',
		'reason',
		'code',
		'year',
		'sent',
		'lines',
		'user',
		'changed',
		'regeln',
	);

	/**
	 * Keys whose value is an identifier, printed as it is - no thousands
	 * separator in a user id, a run number, a year or an HTTP status.
	 *
	 * @var array<int, string>
	 */
	private const KENNUNGEN = array( 'run', 'year', 'http', 'code', 'user', 'table', 'was' );

	/**
	 * The label of each shown key, in the plugin's language.
	 *
	 * @return array<string, string>
	 */
	private static function etiketten(): array {
		return array(
			'period'   => __( 'Monat', 'saldofest' ),
			'run'      => __( 'Lauf', 'saldofest' ),
			'months'   => __( 'Monate', 'saldofest' ),
			'removed'  => __( 'entfernt', 'saldofest' ),
			'seconds'  => __( 'Sekunden', 'saldofest' ),
			'table'    => __( 'Tabelle', 'saldofest' ),
			'was'      => __( 'vorher', 'saldofest' ),
			'count'    => __( 'Anzahl', 'saldofest' ),
			'total'    => __( 'gesamt', 'saldofest' ),
			'rejected' => __( 'abgewiesen', 'saldofest' ),
			'failures' => __( 'Fehlversuche', 'saldofest' ),
			'ceiling'  => __( 'Grenze', 'saldofest' ),
			'http'     => __( 'HTTP', 'saldofest' ),
			'reason'   => __( 'Grund', 'saldofest' ),
			'code'     => __( 'Code', 'saldofest' ),
			'year'     => __( 'Jahr', 'saldofest' ),
			'sent'     => __( 'zugestellt', 'saldofest' ),
			'lines'    => __( 'Zeilen', 'saldofest' ),
			'user'     => __( 'Benutzerkennung', 'saldofest' ),
			'changed'  => __( 'geänderte Einstellungen', 'saldofest' ),
			'regeln'   => __( 'Regeln', 'saldofest' ),
		);
	}

	/**
	 * The sentence a merchant reads for one recorded event.
	 *
	 * @param string               $code    Event code as stored.
	 * @param array<string, mixed> $context Decoded context of the row.
	 */
	public static function sentence( string $code, array $context = array() ): string {
		$text = self::base( $code, $context );
		$tail = self::details( $context );
		return '' === $tail ? $text : $text . ' ' . $tail;
	}

	/**
	 * Whether this code has its own sentence. The guard in `LogTextTest`
	 * walks every `Log::` call site of the tree and requires it: the fallback
	 * is for codes that arrive from an older version, not for ones we write.
	 *
	 * @param string $code Event code.
	 */
	public static function knows( string $code ): bool {
		return '' !== self::lookup( $code );
	}

	/**
	 * All codes this file answers for (test helper).
	 *
	 * @return array<int, string>
	 */
	public static function codes(): array {
		return array_keys( self::table() );
	}

	/**
	 * The sentence without the detail tail. A code whose sentence depends on
	 * a count picks singular or plural by the context's `count`.
	 *
	 * @param string               $code    Event code.
	 * @param array<string, mixed> $context Decoded context.
	 */
	private static function base( string $code, array $context = array() ): string {
		if ( 'sync_push' === $code && isset( $context['count'] ) && is_numeric( $context['count'] ) ) {
			return _n(
				'Eine Bestellung aus der Warteschlange gibt es im Shop nicht mehr; sie wurde aus der Übertragung genommen.',
				'Bestellungen aus der Warteschlange gibt es im Shop nicht mehr; sie wurden aus der Übertragung genommen.',
				(int) $context['count'],
				'saldofest'
			);
		}
		$found = self::lookup( $code );
		if ( '' !== $found ) {
			return $found;
		}
		return sprintf(
			/* translators: %s: technical event code, e.g. F-P10 */
			__( 'Ereignis %s — zu dieser Kennung kennt diese Fassung des Plugins keinen Satz; sie stammt aus einer früheren. Hat der Eintrag Sie hierhergeführt, nennen Sie dem Support die Kennung — er kann sie zuordnen.', 'saldofest' ),
			$code
		);
	}

	/**
	 * Table lookup without the fallback.
	 *
	 * @param string $code Event code.
	 */
	private static function lookup( string $code ): string {
		$table = self::table();
		return isset( $table[ $code ] ) ? $table[ $code ] : '';
	}

	/**
	 * "Einzelheiten: Monat Juni 2026, Anzahl 1.200" - only from the allow
	 * list, in the plugin's formats: a month by its name, a count with
	 * thousands separator, a fraction with decimal comma, a list by its
	 * length, a known reason as words. An unknown reason is an id for
	 * support and is labelled as one.
	 *
	 * @param array<string, mixed> $context Decoded context.
	 */
	public static function details( array $context ): string {
		$parts     = array();
		$etiketten = self::etiketten();
		$gruende   = self::gruende();
		foreach ( self::SHOWN as $key ) {
			if ( ! array_key_exists( $key, $context ) ) {
				continue;
			}
			$value = $context[ $key ];
			$label = $etiketten[ $key ];
			if ( is_array( $value ) ) {
				$value = Format::count( count( $value ) );
			} elseif ( is_bool( $value ) ) {
				$value = $value ? __( 'ja', 'saldofest' ) : __( 'nein', 'saldofest' );
			} elseif ( 'period' === $key && is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}$/', $value ) ) {
				$value = Format::month_label( $value );
			} elseif ( 'reason' === $key && is_string( $value ) ) {
				if ( isset( $gruende[ $value ] ) ) {
					$value = $gruende[ $value ];
				} else {
					$label = __( 'Kennung für den Support', 'saldofest' );
				}
			} elseif ( is_int( $value ) && ! in_array( $key, self::KENNUNGEN, true ) ) {
				$value = Format::count( $value );
			} elseif ( is_float( $value ) ) {
				$value = self::dezimal( $value );
			} elseif ( is_scalar( $value ) ) {
				$value = (string) $value;
			} else {
				continue;
			}
			if ( '' === $value ) {
				continue;
			}
			$parts[] = $label . ' ' . $value;
		}
		if ( array() === $parts ) {
			return '';
		}
		return sprintf(
			/* translators: %s: comma separated list of technical details, e.g. "Monat Juni 2026, Anzahl 3" */
			__( 'Einzelheiten: %s.', 'saldofest' ),
			implode( ', ', $parts )
		);
	}

	/**
	 * A fraction in the plugin's format, without trailing zeros: 0.004 -> "0,004".
	 *
	 * @param float $wert Value.
	 */
	private static function dezimal( float $wert ): string {
		$text = number_format( $wert, 3, _x( ',', 'Dezimaltrennzeichen', 'saldofest' ), _x( '.', 'Tausendertrennzeichen', 'saldofest' ) );
		return rtrim( rtrim( $text, '0' ), _x( ',', 'Dezimaltrennzeichen', 'saldofest' ) );
	}

	/**
	 * The reasons that have words of their own.
	 *
	 * @return array<string, string>
	 */
	private static function gruende(): array {
		return array(
			'salt_rotation'            => __( 'die Sicherheitsschlüssel von WordPress haben sich geändert', 'saldofest' ),
			'key_unreadable'           => __( 'der Zugangsschlüssel ist nicht lesbar', 'saldofest' ),
			'wp_mail'                  => __( 'der Mailversand des Shops hat die Mail nicht angenommen', 'saldofest' ),
			'pdf_unreadable'           => __( 'im Shop liegt kein lesbares PDF', 'saldofest' ),
			'refused'                  => __( 'von der Saldofest-App abgelehnt', 'saldofest' ),
			'open_basedir'             => __( 'eine Verzeichnissperre des Servers', 'saldofest' ),
			'no_temp_dir'              => __( 'kein temporäres Verzeichnis', 'saldofest' ),
			'temp_dir_not_writable'    => __( 'das temporäre Verzeichnis ist nicht beschreibbar', 'saldofest' ),
			'temp_dir_inside_web_root' => __( 'das temporäre Verzeichnis liegt im öffentlichen Webverzeichnis', 'saldofest' ),
			'not_ours'                 => __( 'das Verzeichnis gehört nicht zu Saldofest', 'saldofest' ),
			'no_invoice_data'          => __( 'zur Bestellung fehlen die Rechnungsangaben', 'saldofest' ),
			'memory_limit_too_low'     => __( 'zu wenig Arbeitsspeicher', 'saldofest' ),
			'disk_full'                => __( 'kein Speicherplatz frei', 'saldofest' ),
			'temp_not_writable'        => __( 'kein temporärer Speicher', 'saldofest' ),
			'uploads_not_writable'     => __( 'das Uploads-Verzeichnis ist nicht beschreibbar', 'saldofest' ),
			'uploads_dir_error'        => __( 'das Uploads-Verzeichnis ist nicht beschreibbar', 'saldofest' ),
			'no_orders'                => __( 'im Monat gibt es nichts zu buchen', 'saldofest' ),
			'export_running'           => __( 'für den Monat lief bereits ein Export', 'saldofest' ),
			'checklist_blocked'        => __( 'die Prüfliste sperrt den Monat', 'saldofest' ),
			'fpdf_missing'             => __( 'die PDF-Bibliothek des Plugins fehlt', 'saldofest' ),
			'month_state_unsteady'     => __( 'der Monat änderte sich während der Berechnung', 'saldofest' ),
			'month_state_changed'      => __( 'der Monat änderte sich, während der Stapel geschrieben wurde', 'saldofest' ),
		);
	}

	/**
	 * One sentence per code. A code is a stable fact, so the sentence is
	 * the general meaning of that fact - what differs between two uses of
	 * the same code belongs in the context, not in a second sentence.
	 *
	 * @return array<string, string>
	 */
	private static function table(): array {
		return array(
			// Error catalogue (Blaupause 6.1) - the codes that also appear on
			// other surfaces. The wording here is the log wording, deliberately
			// shorter than the notice: whoever reads this list is looking for a
			// pattern, not for instructions. F-P10 is a final rejection by the
			// service and nothing else.
			'F-P04'                              => __( 'Die Übertragung an Saldofest ist vorübergehend fehlgeschlagen; sie wird automatisch wiederholt.', 'saldofest' ),
			'F-P05'                              => __( 'Die Saldofest-App hat den Zugangsschlüssel zurückgezogen. Die Warteschlange steht, bis die Verbindung erneuert ist.', 'saldofest' ),
			'F-P08'                              => __( 'Die gespeicherten Einstellungen waren unlesbar. Der ursprüngliche Wert wurde beiseitegelegt und der Assistent zurückgesetzt.', 'saldofest' ),
			'F-P10'                              => __( 'Eine Übertragung wurde endgültig abgelehnt. Die betroffenen Einträge liegen beiseite und werden nicht noch einmal versucht; alles andere läuft weiter.', 'saldofest' ),
			'F-P11'                              => __( 'Die Saldofest-App hat die Signatur abgelehnt. Der Zugangsschlüssel bleibt bestehen, die Warteschlange versucht es weiter.', 'saldofest' ),
			'F-P12'                              => __( 'Die Einstellungen konnten nicht übertragen werden; der Versuch wird wiederholt.', 'saldofest' ),
			'F-P13'                              => __( 'Für diesen Monat lief bereits ein Export; der zweite wurde abgewiesen.', 'saldofest' ),
			'F-P14'                              => __( 'Das Belegbilder-Paket konnte nicht gebaut werden. Der Buchungsstapel wurde ohne Bildverweise geschrieben.', 'saldofest' ),
			'F-P15'                              => __( 'Der Export wurde nicht gestartet, weil unter dem PHP-Speicherlimit zu wenig frei war.', 'saldofest' ),
			'F-P18'                              => __( 'Der gespeicherte Zugangsschlüssel lässt sich nicht mehr entschlüsseln — die Sicherheitsschlüssel dieser WordPress-Installation haben sich geändert.', 'saldofest' ),
			'F-P19'                              => __( 'Die Übertragung steht: Der Zeitplan von WordPress hat sie seit Stunden nicht gestartet.', 'saldofest' ),
			'F-S11'                              => __( 'Die Saldofest-App verlangt eine neuere Plugin-Version. Die Warteschlange bleibt stehen und wartet auf die Aktualisierung.', 'saldofest' ),
			'F-S16'                              => __( 'Die Saldofest-App hat die Übertragung angehalten. Die Warteschlange bleibt vollständig stehen, bis der Zustand im Saldofest-Konto behoben ist.', 'saldofest' ),
			'F-S18'                              => __( 'Die Saldofest-App kennt diese Plugin-Fassung noch nicht. Die Übertragung wartet vollständig im Shop und läuft weiter, sobald die Saldofest-App aktualisiert ist.', 'saldofest' ),
			'F-P29'                              => __( 'Zwei Stände dieses Shops melden sich bei Saldofest – eine zurückgespielte Sicherung oder eine Kopie unter derselben Adresse. Bis in der Saldofest-App entschieden ist, welcher der Shop ist, wird nichts übertragen.', 'saldofest' ),
			'F-P30'                              => __( 'Diese Installation ist in der Saldofest-App als Kopie gekennzeichnet und überträgt nichts.', 'saldofest' ),
			'F-E02'                              => __( 'Eine Rechnung konnte technisch nicht erzeugt werden. Es wurde keine Nummer verbraucht und nichts versendet.', 'saldofest' ),
			'F-E04'                              => __( 'Der Nummernkreis war gesperrt, als eine Rechnung ausgestellt werden sollte.', 'saldofest' ),

			// Internal codes. They never appear on another surface, so they
			// carry the longer sentence.
			'api_url_diverted'                   => __( 'Dieser Shop überträgt an eine andere Adresse als die ausgelieferte. Das wird in der wp-config.php eingestellt.', 'saldofest' ),
			'app_url_diverted'                   => __( 'Die Knöpfe zur Saldofest-App führen zu einer anderen Adresse als der ausgelieferten. Das wird in der wp-config.php eingestellt.', 'saldofest' ),
			'admin_action_failed'                => __( 'Eine Verwaltungsaktion wurde durch einen unerwarteten Fehler abgebrochen; ob sie vorher schon etwas geändert hat, ist nicht sicher.', 'saldofest' ),
			// The state holds today's archive check; the log is the one place
			// that still says something was wrong yesterday.
			'archive_orphan_files'               => __( 'Die tägliche Archivprüfung hat Dateien im Rechnungsarchiv gefunden, zu denen keine Rechnung gespeichert ist. Der Bereich „E-Rechnung“ nennt sie; meist fehlen die Zeilen nach einer zurückgespielten Datenbank.', 'saldofest' ),
			'archive_integrity'                  => __( 'Die tägliche Archivprüfung hat Belege gefunden, die nicht mehr zu ihrer gespeicherten Prüfsumme passen. Der Bereich „E-Rechnung“ nennt sie mit Nummer.', 'saldofest' ),
			// Not a user's mistake but information for the operator: if these
			// lines pile up for one person, that person lacks a role.
			'permission_denied'                  => __( 'Eine Aktion wurde abgelehnt, weil dem Benutzerkonto die nötigen Rechte fehlen. Es wurde nichts geändert.', 'saldofest' ),
			// Shop managers may change firm data and accounts too; who changed
			// what stands here, with old and new value in the stored entry.
			'settings_changed'                   => __( 'Kanzleidaten, Kontenrahmen, Konten oder Export-Einstellungen wurden geändert. Benutzerkennung, alter und neuer Wert stehen im Eintrag.', 'saldofest' ),
			'disconnect_unconfirmed'             => __( 'Beim Trennen der Verbindung hat die Saldofest-App nicht bestätigt. Hier im Shop ist die Verbindung gelöst.', 'saldofest' ),
			'download_missing'                   => __( 'Eine angeforderte Datei liegt nicht mehr auf dem Server.', 'saldofest' ),
			'export_waiver'                      => __( 'Ein Monat wurde freigegeben, obwohl eine Prüflisten-Regel ihn blockierte.', 'saldofest' ),
			'export_waiver_withdrawn'            => __( 'Die Freigabe eines blockierten Monats wurde zurückgenommen; der Monat ist wieder blockiert, bis die Prüflisten-Regel erfüllt ist.', 'saldofest' ),
			'steuerbefreiung_geaendert'          => __( 'Das Kennzeichen „steuerfreie innergemeinschaftliche Lieferung“ einer Bestellung wurde im Bestellbildschirm gesetzt oder entfernt; die Bestellung trägt dazu eine Notiz.', 'saldofest' ),
			'export_created'                     => __( 'Ein Export wurde erstellt.', 'saldofest' ),
			'cache_dir_unlesbar'                 => __( 'Das Verzeichnis des Zwischenspeichers für die E-Rechnung ließ sich nicht lesen und wird nicht benutzt; Rechnungen entstehen dann langsamer, aber richtig.', 'saldofest' ),
			'invoice_resent'                     => __( 'Eine Rechnung wurde von Hand erneut an die Kundschaft geschickt; die Benutzerkennung steht im Eintrag.', 'saldofest' ),
			'invoice_settings_changed'           => __( 'Rechnungseinstellungen wurden geändert – Aussteller-, Bank- oder Formatangaben. Welche Felder, und die Benutzerkennung, stehen im Eintrag; die Werte selbst nicht.', 'saldofest' ),
			'export_failed'                      => __( 'Ein Export wurde abgebrochen; es ist bewusst keine Datei entstanden.', 'saldofest' ),
			'monatsstand_gescheitert'            => __( 'Ein Monat ließ sich nicht rechnen: Ein Vorgang des Monats ist nicht lesbar. Der Monat steht, bis der Vorgang in WooCommerce korrigiert ist.', 'saldofest' ),
			'monatsstand_zahlung_fehlt'          => __( 'Der Betrag einer Bestellung, zu der im Monat eine Erstattung kam, ließ sich nicht lesen. Der Monat wird trotzdem gerechnet; nur ihre Zahlung fehlt im Monatsstand, und die Saldofest-App ordnet die Rückzahlung dann nicht zu.', 'saldofest' ),
			'monatsstand_stoerung'               => __( 'Aus einem Monat konnten keine Buchungszeilen entstehen – derselbe Grund, den der Export als Störung nennt.', 'saldofest' ),
			'monatsstand_unruhig'                => __( 'Ein Monat änderte sich während der Berechnung so oft, dass Saldofest sie abgebrochen hat. Beim nächsten Aufruf der Exportseite rechnet es neu.', 'saldofest' ),
			'monatsstand_antrieb'                => __( 'Die Berechnung eines Monats im Hintergrund ist stehen geblieben. Beim nächsten Aufruf der Exportseite oder in der folgenden Nacht rechnet Saldofest weiter.', 'saldofest' ),
			'monatsstand_hochladen'              => __( 'Ein Monatsstand konnte nicht für die Saldofest-App vorbereitet werden. In der folgenden Nacht versucht Saldofest es wieder.', 'saldofest' ),
			'monatsstand_angenommen'             => __( 'Die Saldofest-App hat den Monatsstand eines Monats angenommen.', 'saldofest' ),
			'monatsstand_abgelehnt'              => __( 'Die Saldofest-App hat den Monatsstand eines Monats nicht angenommen. Saldofest versucht es wieder, sobald sich der Monat ändert; der Grund steht in der Diagnosedatei.', 'saldofest' ),
			'monatsstand_melden'                 => __( 'Für die stündliche Meldung an die Saldofest-App ließ sich der Stand eines Monats nicht lesen. Die nächste Meldung versucht es wieder.', 'saldofest' ),
			'invoice_gehalten'                   => __( 'Eine Rechnung wurde zurückgehalten, weil diese WordPress-Installation unter einer anderen Adresse oder Umgebung läuft als bisher. Eine Nummer wurde nicht verbraucht; die Rechnung entsteht, sobald bestätigt ist, dass hier der echte Shop läuft.', 'saldofest' ),
			'invoice_gehalten_frei'              => __( 'Die zurückgehaltenen Rechnungen wurden ausgestellt, nachdem bestätigt war, dass hier der echte Shop läuft.', 'saldofest' ),
			'verbinden_fremd'                    => __( 'Eine Rückkehr aus der Saldofest-App passte zu keinem Verbinden, das in diesem Shop begonnen wurde. Es wurde nichts verbunden; das Verbinden lässt sich jederzeit neu starten.', 'saldofest' ),
			'installation_mail'                  => __( 'Die Nachricht, dass Saldofest in dieser Installation angehalten hat, konnte nicht per E-Mail verschickt werden. Der Hinweis in der WordPress-Verwaltung steht trotzdem.', 'saldofest' ),
			'image_pdf_unlesbar'                 => __( 'Zu einigen Rechnungen liegt im Shop kein lesbares PDF. Ihre Bilder werden nicht übertragen und stehen im Hinweis zu den Rechnungsbildern, bis die Datei wieder da ist.', 'saldofest' ),
			'image_push_stoerung'                => __( 'Rechnungsbilder werden seit mehr als einem Tag nicht übertragen; jeder Versuch ist bisher gescheitert. Die Rechnungen bleiben im Shop, und Saldofest versucht es weiter.', 'saldofest' ),
			'image_push'                         => __( 'Nicht jedes Rechnungsbild ist bei der Saldofest-App angekommen. Die fehlenden fehlen auch im Belegbilder-Paket, das Ihre Kanzlei bekommt; der Buchungsstapel ist davon unberührt.', 'saldofest' ),
			'invoice_cache_unavailable'          => __( 'Für die E-Rechnung steht kein Zwischenspeicher zur Verfügung; die Rechnungen entstehen vollständig, aber langsamer.', 'saldofest' ),
			'invoice_cache_warm'                 => __( 'Saldofest hat das Ausstellen von Rechnungen im Hintergrund vorbereitet — nicht während einer Bestellung, damit niemand darauf wartet.', 'saldofest' ),
			'invoice_check_failed'               => __( 'Eine Rechnung hat die Prüfung vor der Nummernvergabe nicht bestanden; es wurde keine Nummer verbraucht.', 'saldofest' ),
			'invoice_conflict_g7'                => __( 'Ein weiteres Rechnungs-Plugin ist aktiv, während Saldofest Rechnungen ausstellt.', 'saldofest' ),
			'invoice_delivery_failed'            => __( 'Eine Rechnungsmail wurde vom Mailversand abgelehnt.', 'saldofest' ),
			'invoice_delivery_no_file'           => __( 'Eine Rechnungsmail wurde nicht verschickt, weil die Rechnungsdatei im Rechnungsarchiv fehlt.', 'saldofest' ),
			'invoice_delivery_sweep'             => __( 'Saldofest hat Rechnungen als eigene Mail nachgereicht, weil sie der Bestellbestätigung nicht beilagen.', 'saldofest' ),
			'invoice_duplicate_ignored'          => __( 'Diesen Beleg gab es bereits – eine zweite Rechnung zur Bestellung oder einen zweiten Storno zur selben Rechnung. Der zweite wurde abgelehnt; es wurde keine Rechnungsnummer verbraucht.', 'saldofest' ),
			'invoice_issued'                     => __( 'Eine Rechnung wurde ausgestellt.', 'saldofest' ),
			'invoice_not_billable'               => __( 'Für eine Bestellung, die keine Rechnung bekommt, wurde die Ausstellung abgelehnt.', 'saldofest' ),
			'invoice_draw_aborted'               => __( 'Eine Ausstellung brach ab, bevor eine Rechnungsnummer gezogen war – meist war der Nummernkreis gerade belegt. Verbraucht wurde nichts.', 'saldofest' ),
			'invoice_number_rollback'            => __( 'Eine bereits gezogene Rechnungsnummer wurde zurückgegeben, weil das Dokument nicht zustande kam.', 'saldofest' ),
			'preview_failed'                     => __( 'Die Vorschau eines Monats konnte nicht berechnet werden.', 'saldofest' ),
			'storage_sweep'                      => __( 'Halbfertige Dateien aus abgebrochenen Läufen wurden aufgeräumt. Fertige Exporte sind davon nie betroffen.', 'saldofest' ),
			'invoice_order_removed'              => __( 'Eine Bestellung mit gültiger Rechnung wurde in den Papierkorb gelegt oder gelöscht; die Rechnung steht im Bereich „E-Rechnung“ unter den Hinweisen.', 'saldofest' ),
			'invoice_year_rolled_over'           => __( 'Zwischen Vorschau und Ziehung der Rechnungsnummer hat das Jahr gewechselt. Eine Nummer wurde nicht verbraucht; der nächste Versuch nimmt das neue Datum.', 'saldofest' ),
			'site_deleted_archive_moved'         => __( 'Eine Website des Netzwerks wurde gelöscht; ihre Rechnungen und Buchungsstapel liegen jetzt im Ordner „geloeschte-websites“ der Haupt-Website.', 'saldofest' ),
			'site_deleted_archive_kept_failed'   => __( 'Eine Website des Netzwerks wurde gelöscht, und ihre Rechnungsdateien ließen sich vorher nicht in Sicherheit bringen. Spielen Sie die Sicherung des Upload-Ordners dieser Website zurück.', 'saldofest' ),
			'eu_rates_unreadable'                => __( 'Die mitgelieferte Liste der EU-Steuersätze ließ sich nicht lesen. Die Prüfliste vergleicht OSS-Sätze bis zur nächsten Aktualisierung nicht mit ihr – installieren Sie das Plugin neu, wenn der Eintrag bleibt.', 'saldofest' ),
			'vatid_list_unreadable'              => __( 'Die mitgelieferte Liste der USt-IdNr.-Felder anderer Plugins ließ sich nicht lesen. Saldofest liest bis zur nächsten Aktualisierung nur sein eigenes Kassenfeld – installieren Sie das Plugin neu, wenn der Eintrag bleibt.', 'saldofest' ),
			'invoice_conflict_check_unavailable' => __( 'Die mitgelieferte Liste der Rechnungs-Plugins ließ sich nicht lesen. Ob ein anderes Plugin Rechnungen schreibt, prüft Saldofest bis zur nächsten Aktualisierung nicht – installieren Sie das Plugin neu, wenn der Eintrag bleibt.', 'saldofest' ),
			'invoice_customer_no_file'           => __( 'Ein Kunde wollte seine Rechnung im Kundenkonto laden, aber die Datei fehlt im Rechnungsarchiv. Spielen Sie die Sicherung des Rechnungsarchivs zurück.', 'saldofest' ),
			'invoice_delivery_copy_failed'       => __( 'Die Kopie einer Rechnungsmail an Ihre eigene Adresse ließ sich nicht senden. Die Mail an den Kunden ist davon unberührt.', 'saldofest' ),
			'invoice_delivery_no_recipient'      => __( 'Eine Rechnungsmail wurde nicht verschickt, weil die Bestellung keine E-Mail-Adresse trägt. Laden Sie die Rechnung herunter und senden Sie sie selbst.', 'saldofest' ),
			'F-E05'                              => __( 'Saldofest hat eine Rechnung angehalten, weil ein anderes Plugin für diese Bestellung schon eine Rechnung geschrieben hat oder seine Rechnung an die Kundenmails hängt. Entscheiden Sie im Bereich „E-Rechnung“, welches Plugin die Rechnungen schreibt.', 'saldofest' ),
			'invoice_abgleich_unmoeglich'        => __( 'Saldofest konnte den Stand einer Bestellung nicht mit ihrer Rechnung vergleichen. Die Rechnung gilt unverändert; ob sich die Bestellung danach geändert hat, ist für diese Bestellung nicht geprüft.', 'saldofest' ),
			'refund_notice_failed'               => __( 'Der Hinweis „Rechnung noch in Kraft“ zu einer Erstattung konnte nicht gesetzt werden. Die Erstattung selbst ist gebucht; sehen Sie im Bereich „E-Rechnung“ nach, ob zu der Bestellung eine Stornorechnung gehört.', 'saldofest' ),
			'invoice_number_jump'                => __( 'Die nächste Rechnungsnummer wurde bewusst nach vorn gesetzt; die übersprungenen Nummern zählt die Archivprüfung nicht als fehlend.', 'saldofest' ),
			'invoice_logo_not_stored'            => __( 'Ein Logo für die Rechnung ließ sich nicht speichern, weil der Ordner für Saldofest-Dateien nicht beschreibbar ist. Dort liegen auch Rechnungen und Exporte – prüfen Sie im Bereich „Hilfe & Diagnose“ den Ablageort.', 'saldofest' ),
			'storage_restored'                   => __( 'Eine ausgestellte Rechnung hat ihre Datei zurückbekommen: Ihre Ablage war nach der Ausstellung gescheitert, die Kopie in Wartestellung trägt jetzt ihren Namen.', 'saldofest' ),
			'invoice_file_missing'               => __( 'Eine Rechnung ist ausgestellt, aber ihre Datei konnte nicht abgelegt werden. Die Nummer ist vergeben; die Datei holt der nächtliche Lauf aus ihrer Kopie nach.', 'saldofest' ),
			'sync_delta'                         => __( 'Beim täglichen Abgleich mit der Saldofest-App stimmten die Zahlen nicht überein oder die Anfrage kam nicht durch. Der nächste Lauf holt es nach; es geht nichts verloren.', 'saldofest' ),
			'sync_http'                          => __( 'Eine Anfrage an Saldofest ist nicht durchgekommen.', 'saldofest' ),
			'sync_initial'                       => __( 'Der erste vollständige Abgleich ist vorgemerkt und läuft im Hintergrund an.', 'saldofest' ),
			'sync_leitung'                       => __( 'Die Verbindung zur Saldofest-App ist angehalten, bis die Ursache behoben ist – etwa ein Zertifikatsfehler, eine Weiterleitung oder eine Ablehnung jeder Sendung. Ihre Bestellungen bleiben im Shop vorgemerkt; Saldofest prüft stündlich, ob es weitergeht.', 'saldofest' ),
			'sync_queue'                         => __( 'Die Warteschlange hat Bestellungen nicht aufgenommen, weil sie voll war. Der tägliche Abgleich mit der Saldofest-App holt sie nach.', 'saldofest' ),
			'sync_grabsteine_voll'               => __( 'Die Liste gelöschter Bestellungen war voll; eine Löschung wird stattdessen beim Vergleich des Monats mit der Saldofest-App erkannt.', 'saldofest' ),
			'sync_unlesbar'                      => __( 'Eine Bestellung ließ sich für die Übertragung nicht lesen – meist ein Betrag. Sie ist geparkt und steht in der Liste im Bereich „Abgleich“; die übrigen Bestellungen gehen weiter hinaus.', 'saldofest' ),
			'sync_push_ausnahme'                 => __( 'Die Übertragung ist an einem unerwarteten Fehler stehen geblieben; sie wird wiederholt wie nach einer Störung.', 'saldofest' ),
			'sync_push'                          => __( 'Eine Bestellung aus der Warteschlange gibt es im Shop nicht mehr; sie wurde aus der Übertragung genommen.', 'saldofest' ),
			'sync_settings'                      => __( 'Die Einstellungen sind noch nicht in der Saldofest-App angekommen, weil die Einrichtung nicht vollständig ist. Sie gehen mit, sobald Sie sie abgeschlossen haben.', 'saldofest' ),
			'sync_store'                         => __( 'Der Zugangsschlüssel konnte nicht verschlüsselt abgelegt werden; die Verbindung wurde nicht gespeichert.', 'saldofest' ),
			'table_engine_converted'             => __( 'Eine Tabelle des Plugins lag in einer älteren Speicherform, die keine sicheren Transaktionen kennt (MyISAM statt InnoDB); sie wurde umgestellt. Das ist die Voraussetzung dafür, dass eine Rechnungsnummer nie halb vergeben werden kann.', 'saldofest' ),
			'table_engine_failed'                => __( 'Eine Tabelle des Plugins liegt in einer älteren Speicherform, die keine sicheren Transaktionen kennt (MyISAM statt InnoDB), und die Umstellung ist gescheitert. Die Saldofest-Seiten zeigen dazu einen Hinweis, bis Ihr Hoster die Tabelle umgestellt hat.', 'saldofest' ),
		);
	}
}
