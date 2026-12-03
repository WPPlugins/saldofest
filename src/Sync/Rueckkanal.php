<?php
/**
 * Der Rueckkanal (Paket 2, Schritt 5.7, Bauplan „Weg zum Dienst“ E3, E5, E7, E10, DECISIONS [768]): Stuendlich meldet
 * das Plugin dem Dienst, was es ist und was es haelt - und erfaehrt je Monat, was der Dienst braucht.
 *
 * Gemeldet werden die Fassungen von Plugin, WooCommerce, WordPress und PHP, die Rechenfassung, die Adresse der
 * Verwaltung (der Dienst setzt sie vor die relativen Verweise der Pruefliste, LGP-6011-005), die Stapel, die das Plugin
 * selbst erzeugt hat (LGP-0417-023), der Stand der Bildfreigabe - ein Widerruf wirkt so auch ohne Abo (LGP-6007-025) -,
 * die Namen der Bestellstatus, die nicht von WooCommerce stammen, und je Monat der Digest des Laufs, dessen Abdruck in DIESER Anfrage noch zum Shop passt (`Monatsstand::steht()`),
 * sonst null. Kein Abdruck geht an den Dienst.
 *
 * Die Antwort nennt je beobachtetem Monat, was der Dienst braucht: Bei `fehlt`, `veraltet` und `angefordert` laedt der
 * Hochlader den Monat hoch, auch ausserhalb seines Fensters; bei `rechenfassung` rechnet das Plugin den Monat neu, und
 * die naechste Meldung bestaetigt ihn. Haelt der Dienst einen Stand und das Plugin keinen aktuellen Lauf, rechnet es den
 * Monat ebenso neu - sonst bliebe eine Aenderung an einem alten Monat unbemerkt.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

use Saldofest\Export\ExportService;
use Saldofest\Export\ExportsRepo;
use Saldofest\Monatsstand\Antrieb;
use Saldofest\Monatsstand\Draht;
use Saldofest\Monatsstand\Hochlader;
use Saldofest\Monatsstand\Lauf;
use Saldofest\Monatsstand\Monatsstand;

/**
 * Melden, lesen, anfordern.
 */
final class Rueckkanal {

	/** Die stuendliche Meldung. */
	public const HOOK = 'saldofest_rueckkanal';

	/** Die letzte Antwort des Dienstes - welche Monate er beobachtet, die Fassungen, eine Vorwarnung. */
	public const OPTION = 'saldofest_rueckkanal';

	/** So viele Monate meldet das Plugin hoechstens (`STATUS_MONATE_HOECHSTENS` im Dienst). */
	private const MONATE_HOECHSTENS = 36;

	/** So viele eigene Stapel je Monat, die juengsten. */
	private const STAPEL_JE_MONAT = 3;

	/** So viele eigene Bestellstatus nennt die Meldung hoechstens (`STATUS_NAMEN_HOECHSTENS` im Dienst). */
	private const STATUS_NAMEN_HOECHSTENS = 50;

	/** So lang darf der Code eines Bestellstatus sein (WooCommerce selbst laesst 20 Zeichen zu). */
	private const STATUS_CODE_HOECHSTENS = 40;

	/** So lang darf sein Name sein. */
	private const STATUS_NAME_HOECHSTENS = 100;

	/** Was der Dienst je Monat brauchen kann - und was davon ein Hochladen ist. */
	private const HOCHLADEN = array( 'fehlt', 'veraltet', 'angefordert' );

	/**
	 * Den Haken anmelden.
	 */
	public static function register(): void {
		add_action( self::HOOK, array( self::class, 'melden' ) );
	}

	/**
	 * Die stuendliche Wiederkehr planen (`Plugin::ensure_schedules()`).
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	/**
	 * Die Wiederkehr abbestellen - ohne Konto gibt es niemanden, dem das Plugin sich meldet.
	 */
	public static function unschedule(): void {
		wp_unschedule_hook( self::HOOK );
	}

	/**
	 * Melden und verarbeiten, was der Dienst antwortet. Nur verbunden und in der Lage „heimisch“ ([761]): Eine Kopie
	 * meldet nichts.
	 */
	public static function melden(): void {
		if ( ! Connection::connected() || \Saldofest\Installation::HEIMISCH !== \Saldofest\Installation::lage() ) {
			return;
		}
		// Paket 2, Schritt 5.8b-1 ([770]): Die Meldung ist die einzige Anfrage, deren Antwort einen neuen Staffelstab tragen
		// kann - gesendet und gespeichert unter EINEM Riegel. Ist er belegt, meldet gerade eine andere Anfrage dieser
		// Installation; zwei, die sich überholen, ließen sonst einen ersetzten Wert stehen.
		$result = Stab::unter_riegel(
			static function (): array {
				$antwort = Client::send( 'POST', '/v1/plugin/status', self::meldung() );
				if ( 200 === (int) ( $antwort['code'] ?? 0 ) && is_array( $antwort['body'] ?? null ) ) {
					Stab::speichern( $antwort['body']['stab_neu'] ?? null );
				}
				return $antwort;
			}
		);
		if ( null === $result ) {
			return;
		}
		// Die Tuer der Status-Abfrage: offen fuer jedes Abo und jede Fassung, also hebt sie weder ein Abo-Ende noch eine
		// Fassungssperre auf - wohl aber eine Stoerung der Leitung.
		$urteil = Leitung::antwort( $result, 'rueckkanal', Leitung::TUER_STATUS );
		if ( Leitung::ART_OK !== $urteil['art'] || ! is_array( $result['body'] ?? null ) ) {
			return;
		}
		self::verarbeiten( $result['body'] );
	}

	/**
	 * Die Meldung (Route 21, `POST /v1/plugin/status`; `fixtures/sync/status-wire-cases.json`).
	 *
	 * @return array<string, mixed>
	 */
	public static function meldung(): array {
		$umgebung = Draht::umgebung_daten();
		$monate   = array();
		foreach ( self::zu_melden() as $period ) {
			$monate[] = self::monat( $period );
		}
		return array(
			'fassungen'     => array(
				'plugin'      => (string) $umgebung['plugin'],
				'woocommerce' => '' === (string) $umgebung['woocommerce'] ? null : (string) $umgebung['woocommerce'],
				'wordpress'   => (string) $umgebung['wordpress'],
				'php'         => (string) $umgebung['php'],
			),
			'rechenfassung' => (int) $umgebung['rechenfassung'],
			'verwaltung'    => admin_url(),
			// Paket 2, Schritt 5.8b-1 ([770]): Melden sich zwei Stände des Shops, zeigt die App ihn je Stand - eine
			// Testumgebung erkennt der Kontoinhaber daran am leichtesten.
			'umgebung'      => \Saldofest\Installation::umgebung(),
			'monate'        => $monate,
			'bildfreigabe'  => array( 'an' => true === ( \Saldofest\Settings::all()['outgoing_images_upload'] ?? false ) ),
			'exporte'       => self::exporte( array_column( $monate, 'monat' ) ),
			'status_namen'  => self::status_namen(),
		);
	}

	/**
	 * Die Namen der Bestellstatus, die der Shop selbst oder eine Erweiterung angelegt hat - Code ohne „wc-“ und der Name,
	 * den der Shop zeigt (`wc_get_order_statuses()`). Die Status von WooCommerce selbst gehen nicht mit: Ihre Namen kennt
	 * der Dienst aus derselben Liste wie das Plugin. Mit den Namen nennt die Konfliktseite der Saldofest-App einen solchen
	 * Status so, wie der Haendler ihn in WooCommerce sieht („Versendet“), statt mit seinem Code.
	 *
	 * @return array<int, array{code: string, name: string}>
	 */
	public static function status_namen(): array {
		$namen = array();
		foreach ( wc_get_order_statuses() as $slug => $name ) {
			$code = str_starts_with( (string) $slug, 'wc-' ) ? substr( (string) $slug, 3 ) : (string) $slug;
			$name = sanitize_text_field( (string) $name );
			if ( '' === $code || '' === $name || array_key_exists( $code, \Saldofest\Extf\OrderStatuses::LABELS_DE ) ) {
				continue;
			}
			$namen[] = array(
				'code' => substr( $code, 0, self::STATUS_CODE_HOECHSTENS ),
				'name' => mb_substr( $name, 0, self::STATUS_NAME_HOECHSTENS ),
			);
		}
		return array_slice( $namen, 0, self::STATUS_NAMEN_HOECHSTENS );
	}

	/**
	 * Die Monate dieser Meldung: das Fenster des Hochladers und jeder, den der Dienst zuletzt beobachtet hat - soweit der
	 * Export-Reiter sie anbietet.
	 *
	 * @return array<int, string>
	 */
	private static function zu_melden(): array {
		$monate = Hochlader::monate();
		foreach ( (array) ( self::letzte()['monate'] ?? array() ) as $monat ) {
			if ( is_array( $monat ) && is_string( $monat['monat'] ?? null ) ) {
				$monate[] = $monat['monat'];
			}
		}
		$monate = array_values( array_intersect( array_unique( $monate ), ExportService::selectable_months() ) );
		sort( $monate );
		return array_slice( $monate, -self::MONATE_HOECHSTENS );
	}

	/**
	 * Ein Monat der Meldung: der Digest nur, wenn der Abdruck des Laufs in dieser Anfrage noch zum Shop passt.
	 *
	 * @param string $period JJJJ-MM.
	 * @return array{monat: string, stand_digest: string|null, lauf: string}
	 */
	public static function monat( string $period ): array {
		$aus      = array(
			'monat'        => $period,
			'stand_digest' => null,
			'lauf'         => 'fehlt',
		);
		$neuester = Lauf::neuester( $period );
		if ( null === $neuester ) {
			return $aus;
		}
		$phase = (string) $neuester['phase'];
		if ( 'F' !== $phase && 'X' !== $phase ) {
			$aus['lauf'] = 'rechnet';
			return $aus;
		}
		if ( 'X' === $phase ) {
			$aus['lauf'] = null === Lauf::fehler( (string) $neuester['lauf_id'] ) ? 'veraltet' : 'stoerung';
			return $aus;
		}
		if ( ! Monatsstand::steht( $period ) ) {
			$aus['lauf'] = 'veraltet';
			return $aus;
		}
		try {
			$aus['stand_digest'] = (string) Draht::stand( (string) $neuester['lauf_id'] )['stand_digest'];
			$aus['lauf']         = 'fertig';
		} catch ( \Throwable $fehler ) {
			// Der Lauf verschwand oder aenderte sich unter der Hand: diesmal kein Digest, die naechste Meldung sieht neu.
			\Saldofest\Log::warn( 'monatsstand_melden', get_class( $fehler ) . ': ' . $fehler->getMessage(), array( 'period' => $period ) );
			$aus['lauf'] = 'veraltet';
		}
		return $aus;
	}

	/**
	 * Die eigenen Stapel dieser Monate, je Monat die juengsten.
	 *
	 * @param array<int, string> $monate JJJJ-MM.
	 * @return array<int, array{monat: string, lauf: int, zeilen: int, sha256: string, erstellt: string}>
	 */
	private static function exporte( array $monate ): array {
		$aus = array();
		foreach ( $monate as $period ) {
			foreach ( ExportsRepo::newest_runs( $period, self::STAPEL_JE_MONAT ) as $lauf ) {
				$erstellt = strtotime( (string) ( $lauf['created_at'] ?? '' ) . ' UTC' );
				if ( false === $erstellt || 1 !== preg_match( '/^[0-9a-f]{64}$/', (string) ( $lauf['sha256'] ?? '' ) ) ) {
					continue;
				}
				$aus[] = array(
					'monat'    => $period,
					'lauf'     => (int) $lauf['run_number'],
					'zeilen'   => (int) $lauf['line_count'],
					'sha256'   => (string) $lauf['sha256'],
					'erstellt' => gmdate( 'Y-m-d\TH:i:s\Z', $erstellt ),
				);
			}
		}
		return $aus;
	}

	/**
	 * Was der Dienst geantwortet hat: festhalten, und je Monat tun, was er braucht.
	 *
	 * @param array<string, mixed> $antwort Rumpf der Antwort.
	 */
	public static function verarbeiten( array $antwort ): void {
		$monate = array();
		foreach ( (array) ( $antwort['monate'] ?? array() ) as $monat ) {
			if ( ! is_array( $monat ) || ! is_string( $monat['monat'] ?? null ) || 1 !== preg_match( '/^\d{4}-\d{2}$/', $monat['monat'] ) ) {
				continue;
			}
			$monate[] = $monat;
			self::braucht( $monat, (int) ( $antwort['rechenfassung_mindest'] ?? 1 ) );
		}
		// Paket 2, Schritt 5.8b-1 ([770]): einmal nach einer Entscheidung „Kopie“ - die Bilder, die ein Konflikt mit dem Bild
		// der Kopie geparkt hat, gehen wieder in die Warteschlange.
		// Schritt 5.8b-2 ([771]): der Schlüssel der Schlüsselmarken - für einen Shop, der ihn noch nicht hat.
		Schluesselmarke::speichern( $antwort['marken_schluessel'] ?? null );
		if ( true === ( $antwort['bilder_erneut'] ?? false ) ) {
			ImagePush::erneut_einreihen( 'image_conflict' );
		}
		// Was der Dienst nicht mehr nennt, braucht er nicht mehr.
		$genannt = array_column( $monate, 'anforderung', 'monat' );
		foreach ( array_keys( Hochlader::angefordert() ) as $period ) {
			if ( ! in_array( $genannt[ $period ] ?? null, self::HOCHLADEN, true ) ) {
				Hochlader::nicht_mehr_angefordert( $period );
			}
		}
		$fassung = is_array( $antwort['fassung'] ?? null ) ? $antwort['fassung'] : array();
		update_option(
			self::OPTION,
			array(
				'am'               => time(),
				'monate'           => array_map(
					static fn( array $m ): array => array(
						'monat'          => (string) $m['monat'],
						'zustellung'     => (string) ( $m['zustellung'] ?? '' ),
						// Paket 2, Schritt 6.8 ([773] F12): die Laeufe des Dienstes - fuer die Laufnummer und fuer den Satz,
						// der vor einem lokalen Export nennt, was die Kanzlei schon hat.
						'hoechster_lauf' => is_int( $m['hoechster_lauf'] ?? null ) ? $m['hoechster_lauf'] : null,
						'zugestellt'     => is_array( $m['zugestellt'] ?? null ) && is_int( $m['zugestellt']['lauf'] ?? null ) ? array(
							'lauf'       => (int) $m['zugestellt']['lauf'],
							'am'         => (string) ( $m['zugestellt']['am'] ?? '' ),
							// Paket 2, Schritt 7.5: Ein Dienst von vorher schickt das Feld nicht - dann wie bisher „Ihre Kanzlei“.
							'an_kanzlei' => false !== ( $m['zugestellt']['an_kanzlei'] ?? true ),
						) : null,
						'anforderung'    => is_string( $m['anforderung'] ?? null ) ? $m['anforderung'] : null,
						'bestaetigt'     => true === ( $m['gehalten']['bestaetigt'] ?? false ),
					),
					$monate
				),
				// Schritt 5.8b-2 ([771]): Bestellungen, die Saldofest zurückhält, bis in der App entschieden ist.
				'bestellkonflikte' => max( 0, (int) ( $antwort['bestellkonflikte'] ?? 0 ) ),
				// Neue Fassungen meldet WordPress selbst; gemerkt wird nur, was der Dienst verlangt.
				'fassung'          => array(
					'mindest'    => (string) ( $fassung['mindest'] ?? '' ),
					'vorwarnung' => is_array( $fassung['vorwarnung'] ?? null ) ? array(
						'mindest' => (string) ( $fassung['vorwarnung']['mindest'] ?? '' ),
						'ab'      => (string) ( $fassung['vorwarnung']['ab'] ?? '' ),
					) : null,
				),
			),
			false
		);
	}

	/**
	 * Was der Dienst fuer einen Monat braucht - tun.
	 *
	 * @param array<string, mixed> $monat               Ein Monat der Antwort.
	 * @param int                  $rechenfassung_min   `rechenfassung_mindest` der Antwort.
	 */
	private static function braucht( array $monat, int $rechenfassung_min ): void {
		$period      = (string) $monat['monat'];
		$anforderung = $monat['anforderung'] ?? null;
		if ( in_array( $anforderung, self::HOCHLADEN, true ) ) {
			$am = is_string( $monat['angefordert_am'] ?? null ) ? strtotime( $monat['angefordert_am'] ) : false;
			Hochlader::anfordern( $period, (string) $anforderung, false === $am ? null : $am );
			return;
		}
		$gehalten = is_array( $monat['gehalten'] ?? null );
		$neu      = 'rechenfassung' === $anforderung && Monatsstand::RECHENFASSUNG >= $rechenfassung_min;
		if ( ( $gehalten || $neu ) && ! Monatsstand::steht( $period ) ) {
			// Ohne aktuellen Lauf kann das Plugin nichts bestaetigen und keine Aenderung bemerken: neu rechnen, die naechste
			// Meldung traegt den Digest.
			Antrieb::einplanen( $period );
		}
	}

	/**
	 * Was der Dienst zuletzt ueber einen Monat sagte - Zustellstand und seine Laeufe (Paket 2, Schritt 6.8; [773] F12).
	 *
	 * @param string $period JJJJ-MM.
	 * @return array{zustellung: string, hoechster_lauf: int|null, zugestellt: array{lauf: int, am: string, an_kanzlei: bool}|null}|null
	 */
	public static function dienst( string $period ): ?array {
		foreach ( (array) ( self::letzte()['monate'] ?? array() ) as $monat ) {
			if ( is_array( $monat ) && ( $monat['monat'] ?? null ) === $period ) {
				return array(
					'zustellung'     => (string) ( $monat['zustellung'] ?? '' ),
					'hoechster_lauf' => is_int( $monat['hoechster_lauf'] ?? null ) ? $monat['hoechster_lauf'] : null,
					'zugestellt'     => is_array( $monat['zugestellt'] ?? null ) ? array(
						'lauf'       => (int) $monat['zugestellt']['lauf'],
						'am'         => (string) $monat['zugestellt']['am'],
						'an_kanzlei' => false !== ( $monat['zugestellt']['an_kanzlei'] ?? true ),
					) : null,
				);
			}
		}
		return null;
	}

	/**
	 * Die letzte Antwort, wie `verarbeiten()` sie festhielt.
	 *
	 * @return array<string, mixed>
	 */
	public static function letzte(): array {
		$roh = get_option( self::OPTION, array() );
		return is_array( $roh ) ? $roh : array();
	}

	/**
	 * Der Hinweis auf den Saldofest-Seiten: Der Dienst hat angekuendigt, ab wann er eine neuere Fassung verlangt (E7).
	 *
	 * Dass es eine neuere Fassung gibt, sagt WordPress selbst, unter Aktualisierungen; das Plugin zeigt dafuer keinen
	 * eigenen Hinweis und keinen Weg zum Herunterladen.
	 */
	public static function hinweis(): void {
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			return;
		}
		self::konflikt_hinweis( (int) ( self::letzte()['bestellkonflikte'] ?? 0 ) );
		self::vorwarnung_hinweis();
	}

	/**
	 * Die angekuendigte Mindestfassung - ein Hinweis mit Frist (E7), mit dem Weg ueber die Aktualisierungen von WordPress.
	 */
	private static function vorwarnung_hinweis(): void {
		$vorwarnung = self::letzte()['fassung']['vorwarnung'] ?? null;
		$fassung    = defined( 'SALDOFEST_VERSION' ) ? (string) constant( 'SALDOFEST_VERSION' ) : '';
		if ( ! is_array( $vorwarnung ) || '' === (string) ( $vorwarnung['mindest'] ?? '' ) || '' === $fassung
			|| version_compare( $fassung, (string) $vorwarnung['mindest'], '>=' ) ) {
			return;
		}
		$ab = \DateTimeImmutable::createFromFormat( '!Y-m-d', (string) ( $vorwarnung['ab'] ?? '' ), new \DateTimeZone( 'Europe/Berlin' ) );
		echo '<div class="notice notice-warning" lang="de" data-sf-weg="abgleich"><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: date like "01.12.2026", 2: minimum plugin version like "1.2.0" */
				__( 'Ab dem %1$s nimmt die Saldofest-App nur noch Daten von Saldofest ab Fassung %2$s an.', 'saldofest' ),
				false === $ab ? (string) ( $vorwarnung['ab'] ?? '' ) : $ab->format( 'd.m.Y' ),
				(string) $vorwarnung['mindest']
			) . ' ' . Leitungsbild::aktualisieren_satz()
		);
		echo '</p></div>';
	}

	/**
	 * The line about orders Saldofest holds back: under their number it already knows another order. The decision is
	 * made in the app - the shop has no button for it.
	 *
	 * @param int $anzahl Wie viele.
	 */
	private static function konflikt_hinweis( int $anzahl ): void {
		if ( $anzahl <= 0 ) {
			return;
		}
		echo '<div class="notice notice-warning" lang="de" data-sf-weg="abgleich"><p>';
		echo esc_html(
			sprintf(
				/* translators: %s: number of orders */
				_n(
					'Saldofest hält %s Bestellung Ihres Shops zurück: Unter ihrer Nummer kennt Saldofest schon eine andere Bestellung – etwa nach einer zurückgespielten Sicherung. Entscheiden Sie in der Saldofest-App, ob beide echte Verkäufe sind; bis dahin lässt sich ihr Monat nicht abschließen.',
					'Saldofest hält %s Bestellungen Ihres Shops zurück: Unter ihren Nummern kennt Saldofest schon andere Bestellungen – etwa nach einer zurückgespielten Sicherung. Entscheiden Sie in der Saldofest-App, ob beide jeweils echte Verkäufe sind; bis dahin lassen sich ihre Monate nicht abschließen.',
					$anzahl,
					'saldofest'
				),
				\Saldofest\Format::count( $anzahl )
			)
		);
		echo ' <a href="' . esc_url( \Saldofest\Admin\AbgleichTab::app_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Saldofest-App öffnen', 'saldofest' ) . '</a>';
		echo '</p></div>';
	}
}
