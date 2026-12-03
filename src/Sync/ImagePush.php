<?php
/**
 * Invoice-image upload (Blaupause 4.12, route 34).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Export\Storage;
use Saldofest\Invoice\InvoicesRepo;
use Saldofest\Log;
use Saldofest\Settings;

use Saldofest\Admin\Guard;

defined( 'ABSPATH' ) || exit;

/**
 * Pushes issued invoice PDFs to the service - ONLY while the explicit
 * consent (outgoing_images_upload) is on and the site is connected.
 *
 * Befund A7-8: this queue was a simplified copy of the order queue that never
 * received the K-1 correction - a conflict on one file counted as success for
 * the whole call, a 413 was a network blip forever, and nothing told the
 * merchant. One classification, a parked list that names what is missing, and
 * a notice that says so came then.
 *
 * PAKET 2, SCHRITT 5.4 (Bauplan „Weg zum Dienst“, E11): Die Rückfüllung hat
 * einen Zeiger. Bis zum 12.10.2026 war sie eine Liste von höchstens 500
 * Kennungen - die ältesten 500 Rechnungen, und danach nichts mehr
 * (LGP-1007-004, LGP-6009-008, LGP-6005-016). Neue Rechnungen kamen in
 * dieselbe Liste, und ein Lauf schrieb nach dem Hochladen die Liste von vor
 * dem Lauf zurück: Eine Rechnung, die währenddessen entstand, verlor ihr Bild
 * (LGP-6003-014). In einer Störung oder getrennt wurde gar nichts vorgemerkt
 * (LGP-0422-006). Und ein `images_upload_disabled` löschte die ganze Liste
 * (LGP-6009-007).
 *
 * Jetzt geht der Weg aufsteigend nach Rechnungskennung hinter einem
 * gespeicherten Zeiger, der für eine Site gilt: Neue Rechnungen liegen hinter
 * ihm und kommen von selbst mit, auch nach einer Störung; eine neue Freigabe
 * oder eine andere Site beginnt vorn (LGP-0226-028). Nur einzelne Rechnungen,
 * die neu gesendet werden sollen („Erneut versuchen“), stehen in einer kleinen
 * Liste; läuft sie über, beginnt der Zeiger vorn - der Dienst nimmt doppelte
 * Schlüssel ohne Schaden. Gesendet werden nur Rechnungen in Kraft ab dem
 * ersten Monat, den der Dienst beobachtet (LGP-0316-011, LGP-0226-022).
 */
final class ImagePush {

	/** Die einzelnen Rechnungen, die neu gesendet werden sollen (E11) - nicht mehr die Rückfüllung. */
	public const OPTION_QUEUE = 'saldofest_image_push_queue';
	/** Der Zeiger der Rückfüllung: {site, nach, ab, fertig}. */
	public const OPTION_ZEIGER = 'saldofest_image_push_zeiger';
	public const OPTION_STATE  = 'saldofest_image_push_state';
	/** Invoices the service refused for good: [{id, number, reason, code, at, meldung}]. */
	public const OPTION_BLOCKED = 'saldofest_image_push_blocked';
	/** Fehlschläge in Folge: {failures, first_failed_at, gemeldet}. */
	public const OPTION_FAILURES = 'saldofest_image_push_failures';
	public const CRON_HOOK       = 'saldofest_image_push_cron';
	public const BATCH_LIMIT     = 20;

	/**
	 * Höchstens 8 MiB je Aufruf (E11; LGP-0225-011). Bis zum 12.10.2026 waren es 30 MB in derselben Zeitgrenze von 15
	 * Sekunden wie ein kleiner JSON-Aufruf - ein Stapel, der das nicht schaffte, scheiterte bei jedem Versuch gleich.
	 * Eine einzelne größere Datei reist trotzdem, allein: Die Grenze je Datei setzt der Dienst.
	 */
	public const BATCH_BYTES = 8 * 1024 * 1024;

	/** Der Dienst beobachtet den laufenden Monat und drei davor (Anfangsabgleich; LGP-0316-011). */
	public const RUECKBLICK_MONATE = 3;

	/** Ab wann ein Stillstand der Bilder auf jeder Seite steht (LGP-2290-002) - wie bei Bestellungen und Einstellungen. */
	public const STOERUNG_MELDEN_S = 86400;

	/** Wie viele Rechnungen ein Lauf hinter dem Zeiger ansieht. */
	private const VORRAT = 60;

	/**
	 * Ab so vielen geparkten Bildern hält die Übertragung an (LGP-0422-017): Ein Lauf kann bis zu VORRAT unlesbare und
	 * BATCH_LIMIT abgelehnte Bilder parken, und die Liste fasst MAX_BLOCKED. Bis zum 12.10.2026 verwarf `park()` darüber
	 * still - mit dem Zeiger wäre ein solches Bild endgültig weg gewesen.
	 */
	public const PARKLISTE_HALT = QueuePolicy::MAX_BLOCKED - self::VORRAT - self::BATCH_LIMIT;

	/**
	 * Wire the hooks.
	 */
	public static function register(): void {
		add_action( 'saldofest_invoice_issued', array( self::class, 'nach_ausstellung' ) );
		add_action( 'saldofest_settings_updated', array( self::class, 'on_settings_updated' ) );
		add_action( self::CRON_HOOK, array( self::class, 'run' ) );
		\Saldofest\Plugin::notice( array( self::class, 'maybe_notice' ) );
		Guard::post( 'saldofest_retry_images', array( self::class, 'retry_blocked' ), 'abgleich' );
	}

	/**
	 * Whether uploads may happen at all.
	 */
	private static function active(): bool {
		return true === Settings::all()['outgoing_images_upload'] && Connection::connected();
	}

	/**
	 * Eine Rechnung ist ausgestellt: Sie liegt hinter dem Zeiger und geht mit dem nächsten Lauf (E11).
	 *
	 * Vorgemerkt wird nichts mehr - auch nicht in einer Störung oder getrennt (LGP-0422-006): Nach der Erholung holt der
	 * Zeiger sie nach. Gemerkt wird nur, dass es wieder etwas zu tun gibt.
	 */
	public static function nach_ausstellung(): void {
		$zeiger = self::zeiger();
		if ( $zeiger['fertig'] ) {
			$zeiger['fertig'] = false;
			update_option( self::OPTION_ZEIGER, $zeiger, false );
		}
		if ( self::active() ) {
			self::schedule( 60 );
		}
	}

	/**
	 * Ob Bilder warten (Befund A10-05/HP-02) - ohne eine Zeile der Datenbank zu lesen: Die Heilung fragt das bei jedem
	 * Seitenaufruf, an dem nichts geplant ist.
	 */
	public static function has_work(): bool {
		return self::active() && ( array() !== self::queue() || ! self::zeiger()['fertig'] );
	}

	/**
	 * Der Zeiger der Rückfüllung - für die Site, mit der dieser Shop verbunden ist. Eine andere Site beginnt vorn
	 * (LGP-0226-028).
	 *
	 * @return array{site: string, nach: int, ab: string, fertig: bool}
	 */
	public static function zeiger(): array {
		$roh  = get_option( self::OPTION_ZEIGER, null );
		$site = (string) Connection::site_id();
		if ( ! is_array( $roh ) || ( '' !== $site && (string) ( $roh['site'] ?? '' ) !== $site ) ) {
			return self::vorn( $site, time() );
		}
		return array(
			'site'   => (string) ( $roh['site'] ?? '' ),
			'nach'   => (int) ( $roh['nach'] ?? 0 ),
			'ab'     => is_string( $roh['ab'] ?? null ) && 1 === preg_match( '/^\d{4}-\d{2}$/', $roh['ab'] ) ? $roh['ab'] : self::ab_monat( time() ),
			'fertig' => true === ( $roh['fertig'] ?? false ),
		);
	}

	/**
	 * Ein Zeiger, der vorn beginnt - rein.
	 *
	 * @param string $site  Die Site.
	 * @param int    $jetzt Unix-Sekunden.
	 * @return array{site: string, nach: int, ab: string, fertig: bool}
	 */
	public static function vorn( string $site, int $jetzt ): array {
		return array(
			'site'   => $site,
			'nach'   => 0,
			'ab'     => self::ab_monat( $jetzt ),
			'fertig' => false,
		);
	}

	/**
	 * Der erste Monat, den der Dienst beobachtet: der laufende und drei davor - rein (LGP-0316-011).
	 *
	 * Die Zusage „auch alle bereits ausgestellten Rechnungen“ hätte Jahre an Käuferdaten zu einem Auftragsverarbeiter
	 * geladen, der sie nie zustellen kann. Weitere Monate meldet ab Schritt 5.7 die Status-Abfrage.
	 *
	 * @param int $jetzt Unix-Sekunden.
	 */
	public static function ab_monat( int $jetzt ): string {
		// Ein Kalendermonat steht in Europe/Berlin, nicht in UTC - wie jeder Monat dieses Plugins.
		return ( new \DateTimeImmutable( '@' . $jetzt ) )
			->setTimezone( new \DateTimeZone( 'Europe/Berlin' ) )
			->modify( 'first day of this month' )
			->modify( '-' . self::RUECKBLICK_MONATE . ' months' )
			->format( 'Y-m' );
	}

	/**
	 * Consent transitions: enabling starts the backfill at the front, disabling
	 * forgets it (the revocation itself travels via the settings push, route 28;
	 * the server handles the 24-h deletion).
	 */
	public static function on_settings_updated(): void {
		$enabled = true === Settings::all()['outgoing_images_upload'];
		$known   = '1' === (string) get_option( self::OPTION_STATE, '0' );
		if ( $enabled === $known ) {
			return;
		}
		update_option( self::OPTION_STATE, $enabled ? '1' : '0', false );
		delete_option( self::OPTION_QUEUE );
		delete_option( self::OPTION_BLOCKED );
		delete_option( self::OPTION_FAILURES );
		if ( ! $enabled ) {
			delete_option( self::OPTION_ZEIGER );
			wp_clear_scheduled_hook( self::CRON_HOOK );
			return;
		}
		// Eine neue Freigabe beginnt vorn (E11).
		update_option( self::OPTION_ZEIGER, self::vorn( (string) Connection::site_id(), time() ), false );
		self::schedule( 30 );
	}

	/**
	 * Den nächsten Lauf planen - der frühere Termin gewinnt (C9a-8; LGP-5153-015). Bis zum 12.10.2026 fragte diese
	 * Stelle nur, OB etwas ansteht: Nach einer Fehlerserie lag es bis zu sechs Stunden entfernt, und eine neue Rechnung
	 * oder das Einschalten der Freigabe wartete so lange.
	 *
	 * @param int $delay Seconds from now.
	 */
	private static function schedule( int $delay ): void {
		QueuePolicy::schedule_soonest( self::CRON_HOOK, $delay );
	}

	/**
	 * Aus den Kandidaten den nächsten Stapel schneiden - rein (E11).
	 *
	 * Eine Periode je Aufruf, höchstens BATCH_LIMIT Dateien und BATCH_BYTES; eine einzelne größere Datei reist allein -
	 * die Grenze je Datei setzt der Dienst. Der Zeiger rückt nur über eine lückenlose Folge vor: Geschnitten wird an der
	 * ersten Rechnung, die nicht mehr hineinpasst. Bis Schritt 5.4 sammelte `batches()` alle Rechnungen eines Monats
	 * ein, gleich wo sie standen - mit einem Zeiger hätte das eine noch nicht gesendete Rechnung übersprungen.
	 *
	 * @param array<int, array{id: int, period: string, bytes: int|null, aus_liste: bool}> $kandidaten Zuerst die Liste, dann hinter dem Zeiger aufsteigend. `bytes` null: Das PDF ist nicht lesbar.
	 * @param int                                                                          $nach       Der Zeiger vor diesem Stapel.
	 * @return array{period: string, ids: array<int, int>, bis: int, neu: array<int, int>, unlesbar: array<int, int>}
	 */
	public static function schneide( array $kandidaten, int $nach ): array {
		$period   = null;
		$ids      = array();
		$bytes    = 0;
		$bis      = $nach;
		$neu      = array();
		$unlesbar = array();
		foreach ( $kandidaten as $kandidat ) {
			$id = (int) $kandidat['id'];
			if ( null === $kandidat['bytes'] ) {
				$unlesbar[] = $id;
			} else {
				$period = null === $period ? (string) $kandidat['period'] : $period;
				$voll   = count( $ids ) >= self::BATCH_LIMIT
					|| ( array() !== $ids && $bytes + $kandidat['bytes'] > self::BATCH_BYTES );
				if ( (string) $kandidat['period'] !== $period || $voll ) {
					break;
				}
				$ids[]  = $id;
				$bytes += $kandidat['bytes'];
			}
			if ( $kandidat['aus_liste'] ) {
				$neu[] = $id;
			} else {
				$bis = max( $bis, $id );
			}
		}
		return array(
			'period'   => (string) $period,
			'ids'      => $ids,
			'bis'      => $bis,
			'neu'      => $neu,
			'unlesbar' => $unlesbar,
		);
	}

	/**
	 * Die Leitung ist wieder frei (`Leitung::FREI`): Warten Bilder, gehen sie bald hinaus - der frühere Termin gewinnt.
	 */
	public static function nach_freigabe(): void {
		if ( self::has_work() ) {
			self::schedule( 30 );
		}
	}

	/**
	 * Cron: bis zu drei Stapel hinaus, dann der nächste Lauf.
	 */
	public static function run(): void {
		if ( ! self::active() ) {
			return;
		}
		// G5 (Paket 2, Schritt 5.2): In einem Haltezustand gehen keine Bilder hinaus - Megabytes an eine Tür, die zu ist.
		// Die Bilder warten hinter dem Zeiger; die Leitung probt stündlich ohne Rumpf.
		if ( ! Leitung::darf_senden( 'bilder' ) ) {
			Leitung::probe();
			if ( ! Leitung::darf_senden( 'bilder' ) ) {
				self::schedule( Leitung::PROBE_ABSTAND_S );
				return;
			}
		}
		for ( $runde = 0; $runde < 3; ++$runde ) {
			// LGP-0226-012: Ein Widerruf zwischen zwei Stapeln gilt sofort - nicht erst im nächsten Lauf, nach bis zu
			// zwei weiteren Stapeln mit Käuferdaten.
			if ( ! self::active() ) {
				return;
			}
			if ( count( self::blocked() ) >= self::PARKLISTE_HALT ) {
				// LGP-0422-017: Eine volle Parkliste hält an, statt Bilder still zu verwerfen - wie bei den Bestellungen.
				// Weiter geht es, wenn der Händler die Liste mit „Erneut versuchen“ leert.
				return;
			}
			$stapel = self::naechster_stapel();
			if ( null === $stapel ) {
				self::fertig();
				return;
			}
			$ausgang = array() === $stapel['ids'] ? 'ok' : self::push_batch( $stapel['period'], $stapel['ids'] );
			if ( 'ok' !== $ausgang ) {
				self::nach_fehlschlag( $ausgang );
				return;
			}
			self::erledigt( $stapel );
		}
		self::schedule( 60 );
	}

	/**
	 * Was ein Ausgang außer „ok“ für den nächsten Lauf heißt.
	 *
	 * @param string $ausgang 'retry'|'held'|'stop'|'aus'.
	 */
	private static function nach_fehlschlag( string $ausgang ): void {
		if ( 'held' === $ausgang ) {
			// Die Leitung hält (G5): nichts geparkt, keine Sprosse der Leiter - die nächste Probe in einer Stunde.
			self::schedule( Leitung::PROBE_ABSTAND_S );
			return;
		}
		if ( 'aus' === $ausgang ) {
			// LGP-6009-007: Der Dienst kennt die Freigabe dieses Shops nicht (mehr) - meist, weil die Einstellungen noch
			// nicht angekommen sind. Bis zum 12.10.2026 löschte diese Antwort die ganze Warteschlange; jetzt geht die
			// Freigabe noch einmal hinaus, und die Bilder warten hinter dem Zeiger.
			SettingsPush::schedule( 5 );
			self::schedule( 300 );
			return;
		}
		if ( 'retry' === $ausgang ) {
			self::fehlschlag( time() );
		}
	}

	/**
	 * Der nächste Stapel: zuerst, was neu gesendet werden soll, dann hinter dem Zeiger - eine Periode, höchstens
	 * BATCH_LIMIT Dateien und BATCH_BYTES. Ein unlesbares PDF wird geparkt, nie still übergangen (A7-8).
	 *
	 * @return array{period: string, ids: array<int, int>, nach: int, bis: int, neu: array<int, int>}|null Null, wenn nichts mehr wartet.
	 */
	private static function naechster_stapel(): ?array {
		$zeiger     = self::zeiger();
		$kandidaten = array();
		foreach ( self::queue() as $id ) {
			$row = InvoicesRepo::find( $id );
			if ( null === $row ) {
				// Die Rechnung gibt es nicht mehr - dann gibt es auch kein Bild zu senden.
				self::aus_liste( array( $id ) );
				continue;
			}
			$kandidaten[] = array( $row, true );
		}
		foreach ( InvoicesRepo::bilder_nach( $zeiger['nach'], $zeiger['ab'], self::VORRAT ) as $row ) {
			$kandidaten[] = array( $row, false );
		}
		if ( array() === $kandidaten ) {
			return null;
		}
		$zeilen = array();
		$folge  = array();
		foreach ( $kandidaten as list( $row, $aus_liste ) ) {
			$pdf                        = Storage::open( is_string( $row['pdf_path'] ) ? $row['pdf_path'] : null );
			$size                       = null === $pdf ? false : filesize( $pdf );
			$zeilen[ (int) $row['id'] ] = $row;
			$folge[]                    = array(
				'id'        => (int) $row['id'],
				'period'    => (string) $row['period'],
				'bytes'     => null === $pdf ? null : ( false === $size ? 0 : (int) $size ),
				'aus_liste' => $aus_liste,
			);
		}
		$stapel = self::schneide( $folge, $zeiger['nach'] );
		if ( array() !== $stapel['unlesbar'] ) {
			$geparkt = array();
			foreach ( $stapel['unlesbar'] as $id ) {
				$geparkt[] = array(
					'id'      => $id,
					'number'  => (string) $zeilen[ $id ]['number'],
					'reason'  => 'pdf_unreadable',
					'code'    => 0,
					'at'      => time(),
					'meldung' => '',
				);
			}
			self::park( $geparkt );
			Log::error(
				'image_pdf_unlesbar',
				count( $geparkt ) . ' invoice images have no readable PDF and were parked.',
				array(
					'invoices' => $stapel['unlesbar'],
					'count'    => count( $geparkt ),
				)
			);
		}
		return array(
			'period' => $stapel['period'],
			'ids'    => $stapel['ids'],
			'nach'   => $zeiger['nach'],
			'bis'    => $stapel['bis'],
			'neu'    => $stapel['neu'],
		);
	}

	/**
	 * Ein Stapel ist erledigt - angekommen, ein Duplikat oder beim Namen geparkt: Der Zeiger rückt vor, die Liste
	 * verliert die gesendeten Rechnungen.
	 *
	 * LGP-6003-014: Geschrieben wird über den Stand von JETZT, nicht über den vor dem Hochladen. Bis zum 12.10.2026 schrieb
	 * der Lauf die Liste zurück, die er vor dem Senden gelesen hatte, und eine Rechnung, die währenddessen entstand,
	 * verlor ihr Bild. Und rückte der Zeiger inzwischen nach vorn (eine neue Freigabe), bleibt er dort.
	 *
	 * @param array{nach: int, bis: int, neu: array<int, int>} $stapel Der Stapel.
	 */
	private static function erledigt( array $stapel ): void {
		delete_option( self::OPTION_FAILURES );
		if ( array() !== $stapel['neu'] ) {
			self::aus_liste( $stapel['neu'] );
		}
		$zeiger = self::zeiger();
		if ( $zeiger['nach'] === $stapel['nach'] && $stapel['bis'] > $zeiger['nach'] ) {
			$zeiger['nach'] = $stapel['bis'];
			update_option( self::OPTION_ZEIGER, $zeiger, false );
		}
	}

	/**
	 * Nichts wartet mehr: Bis zur nächsten Rechnung fragt die Heilung nicht mehr nach (`has_work()`).
	 */
	private static function fertig(): void {
		$zeiger = self::zeiger();
		if ( ! $zeiger['fertig'] ) {
			$zeiger['fertig'] = true;
			update_option( self::OPTION_ZEIGER, $zeiger, false );
		}
		delete_option( self::OPTION_FAILURES );
	}

	/**
	 * Ein vorübergehender Fehlschlag: dieselbe Leiter wie bei Bestellungen, und nach 24 Stunden eine Zeile der Stufe
	 * „Fehler“ (LGP-2308-001) und ein Hinweis (LGP-2290-002).
	 *
	 * @param int $jetzt Unix-Sekunden.
	 */
	private static function fehlschlag( int $jetzt ): void {
		$stand = self::fehlschlaege();
		++$stand['failures'];
		$stand['first_failed_at'] = $stand['first_failed_at'] ?? $jetzt;
		if ( ! $stand['gemeldet'] && $jetzt - $stand['first_failed_at'] >= self::STOERUNG_MELDEN_S ) {
			$stand['gemeldet'] = true;
			Log::error(
				'image_push_stoerung',
				'Invoice images have not been transmitted for more than a day.',
				array( 'failures' => $stand['failures'] )
			);
		}
		update_option( self::OPTION_FAILURES, $stand, false );
		// The same ladder as the order queue instead of a flat five minutes: a service that is down for an hour should
		// not be asked twelve times a minute.
		self::schedule( QueuePolicy::retry_delay( $stand['failures'] ) );
	}

	/**
	 * Fehlschläge in Folge.
	 *
	 * @return array{failures: int, first_failed_at: int|null, gemeldet: bool}
	 */
	public static function fehlschlaege(): array {
		$roh = get_option( self::OPTION_FAILURES, array() );
		if ( ! is_array( $roh ) ) {
			// Bis Schritt 5.4 stand hier nur die Zahl.
			$roh = array( 'failures' => (int) $roh );
		}
		return array(
			'failures'        => (int) ( $roh['failures'] ?? 0 ),
			'first_failed_at' => isset( $roh['first_failed_at'] ) ? (int) $roh['first_failed_at'] : null,
			'gemeldet'        => true === ( $roh['gemeldet'] ?? false ),
		);
	}

	/**
	 * Push one period batch.
	 *
	 * @param string          $period Period JJJJ-MM.
	 * @param array<int, int> $ids    Invoice ids.
	 * @return string 'ok'|'retry'|'held'|'stop'|'aus'
	 */
	private static function push_batch( string $period, array $ids ): string {
		$items     = array();
		$files     = array();
		$by_number = array();
		foreach ( $ids as $id ) {
			$row = InvoicesRepo::find( $id );
			// Befund A11-01: der Weg wird gegen den Dokumentenstamm geprueft,
			// bevor Bytes gelesen werden.
			$file = null === $row ? null : Storage::open( is_string( $row['pdf_path'] ) ? $row['pdf_path'] : null );
			if ( null === $file ) {
				continue;
			}
			$pdf = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local invoice file below wp-uploads, not a remote fetch.
			if ( false === $pdf ) {
				continue;
			}
			$number               = (string) $row['number'];
			$by_number[ $number ] = (int) $id;
			// Befund 13-1: the manifest position is what route 34 validates,
			// so it is built in one pure place instead of here.
			$items[] = WireImages::item( $number, (int) $row['woo_order_id'], hash( 'sha256', $pdf ) );
			$files[] = array(
				'field'    => 'files[]',
				'filename' => WireImages::filename( $number ),
				'type'     => 'application/pdf',
				'content'  => $pdf,
			);
		}
		if ( array() === $items ) {
			return 'ok';
		}
		$result = Client::send_multipart(
			'/v1/invoice-images',
			array(
				'period' => $period,
				'items'  => (string) wp_json_encode( $items ),
			),
			$files
		);
		$code   = Client::error_code( $result );
		if ( 'images_upload_disabled' === $code ) {
			// Eine Aussage über die Freigabe dieses Shops, nicht über die Leitung.
			Log::warn( 'image_push', 'Server reports upload disabled; the consent goes out again, the images wait.' );
			return 'aus';
		}
		// Paket 2, Schritt 5.2: dasselbe Urteil wie jeder Weg (`Leitung::antwort()`).
		$urteil = Leitung::antwort( $result, 'bilder' );
		if ( Leitung::ART_OK === $urteil['art'] ) {
			// The service takes what it can and names what it will not take
			// (A7-8). Parking exactly those keeps the rest of the batch out
			// of the fire.
			self::park_rejected( $result['body'] ?? null, $by_number );
			return 'ok';
		}
		if ( Leitung::ART_TOKEN_WEG === $urteil['art'] ) {
			return 'stop';
		}
		if ( in_array( $urteil['art'], array( Leitung::ART_PROBE, Leitung::ART_HALTEN, Leitung::ART_LOKAL ), true ) ) {
			return 'held';
		}
		if ( Leitung::ART_PARKEN === $urteil['art'] ) {
			// The whole call is refused - a malformed items list, more than
			// twenty entries, a body the proxy will not carry. Repeating it
			// changes nothing, so the batch is parked by name and the queue
			// carries on. LGP-0226-010: mit dem Satz des Dienstes, der sonst verworfen wurde.
			$meldung = is_array( $result['body'] ?? null ) ? (string) ( $result['body']['error']['message'] ?? '' ) : '';
			$parked  = array();
			foreach ( $by_number as $number => $id ) {
				$parked[] = array(
					'id'      => $id,
					'number'  => (string) $number,
					'reason'  => null !== $code ? $code : 'refused',
					'code'    => (int) $result['code'],
					'at'      => time(),
					'meldung' => $meldung,
				);
			}
			self::park( $parked );
			Log::error(
				'F-P10',
				'Image upload permanently refused; images parked.',
				array(
					'invoices' => array_values( $by_number ),
					'http'     => (int) $result['code'],
					'code'     => $code,
					'count'    => count( $parked ),
				)
			);
			return 'ok';
		}
		Log::warn( 'image_push', 'Upload failed; retrying with backoff.', array( 'http' => (int) $result['code'] ) );
		return 'retry';
	}

	/**
	 * Park the per-item rejections the service reported in a 200 answer.
	 *
	 * @param mixed              $body      Decoded response body.
	 * @param array<string, int> $by_number Invoice number => local id.
	 */
	private static function park_rejected( $body, array $by_number ): void {
		$parked = self::rejected_entries( $body, $by_number, time() );
		if ( array() === $parked ) {
			return;
		}
		self::park( $parked );
		Log::error(
			'F-P10',
			count( $parked ) . ' invoice images were refused individually; the rest of the batch arrived.',
			array(
				'numbers' => array_column( $parked, 'number' ),
				'count'   => count( $parked ),
			)
		);
	}

	/**
	 * Turn the service's per-item rejections into parked entries (pure).
	 *
	 * Split out so the shape of this answer is unit-testable at all: the run
	 * loop needs WordPress, and the defect A7-8 describes lives exactly here -
	 * in what the plugin does with a partial answer.
	 *
	 * @param mixed              $body      Decoded response body.
	 * @param array<string, int> $by_number Invoice number => local id.
	 * @param int                $now       Unix seconds.
	 * @return array<int, array{id: int, number: string, reason: string, code: int, at: int, meldung: string}>
	 */
	public static function rejected_entries( $body, array $by_number, int $now ): array {
		$rejected = is_array( $body ) && isset( $body['rejected'] ) && is_array( $body['rejected'] ) ? $body['rejected'] : array();
		$parked   = array();
		foreach ( $rejected as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$number   = (string) ( $entry['invoice_number'] ?? '' );
			$parked[] = array(
				// An unknown number yields id 0: it is still worth showing
				// that something was refused, and a retry simply cannot bring
				// that one back - which is better than pretending it arrived.
				'id'      => (int) ( $by_number[ $number ] ?? 0 ),
				'number'  => $number,
				'reason'  => (string) ( $entry['reason'] ?? 'refused' ),
				'code'    => 200,
				'at'      => $now,
				// LGP-0226-010: den deutschen Satz des Dienstes behalten - für einen Grund, den das Plugin nicht kennt.
				'meldung' => (string) ( $entry['message'] ?? '' ),
			);
		}
		return $parked;
	}

	/**
	 * Add entries to the parked list, deduplicated. Ohne Obergrenze, die still verwirft: `run()` hält vorher an
	 * (`PARKLISTE_HALT`), und was hier ankommt, hat höchstens einen Lauf Platz gebraucht.
	 *
	 * @param array<int, array{id: int, number: string, reason: string, code: int, at: int, meldung: string}> $entries New entries.
	 */
	private static function park( array $entries ): void {
		$blocked = self::blocked();
		$known   = array();
		foreach ( $blocked as $row ) {
			$known[ (int) $row['id'] ] = true;
		}
		foreach ( $entries as $entry ) {
			if ( isset( $known[ (int) $entry['id'] ] ) ) {
				continue;
			}
			$blocked[]                   = $entry;
			$known[ (int) $entry['id'] ] = true;
		}
		update_option( self::OPTION_BLOCKED, array_values( $blocked ), false );
	}

	/**
	 * Die einzelnen Rechnungen, die neu gesendet werden sollen.
	 *
	 * @return array<int, int>
	 */
	public static function queue(): array {
		$queue = get_option( self::OPTION_QUEUE, array() );
		return is_array( $queue ) ? array_map( 'intval', $queue ) : array();
	}

	/**
	 * Rechnungen aus der Liste nehmen - über ihren Stand von jetzt (LGP-6003-014).
	 *
	 * @param array<int, int> $ids Die Rechnungen.
	 */
	private static function aus_liste( array $ids ): void {
		update_option( self::OPTION_QUEUE, array_values( array_diff( self::queue(), $ids ) ), false );
	}

	/**
	 * Images the service would not take.
	 *
	 * @return array<int, array{id: int, number: string, reason: string, code: int, at: int, meldung: string}>
	 */
	public static function blocked(): array {
		$rows = get_option( self::OPTION_BLOCKED, array() );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) ) {
				$out[] = array(
					'id'      => (int) $row['id'],
					'number'  => (string) ( $row['number'] ?? '' ),
					'reason'  => (string) ( $row['reason'] ?? 'refused' ),
					'code'    => (int) ( $row['code'] ?? 0 ),
					'at'      => (int) ( $row['at'] ?? 0 ),
					'meldung' => (string) ( $row['meldung'] ?? '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Ids of the parked images.
	 *
	 * @return array<int, int>
	 */
	public static function blocked_ids(): array {
		return array_map( static fn( array $row ): int => $row['id'], self::blocked() );
	}

	/**
	 * Der Fortschritt der Rückfüllung für den Abgleich-Reiter (E11): „Rechnungsbilder: 1 240 von 3 000 übertragen“ -
	 * oder null, wenn es nichts zu zeigen gibt (Freigabe aus, nicht verbunden, keine Rechnung im Fenster).
	 *
	 * @return array{gesendet: int, gesamt: int}|null
	 */
	public static function fortschritt(): ?array {
		if ( ! self::active() ) {
			return null;
		}
		$zeiger = self::zeiger();
		$stand  = InvoicesRepo::bilder_stand( $zeiger['nach'], $zeiger['ab'] );
		if ( 0 === $stand['gesamt'] ) {
			return null;
		}
		return array(
			'gesendet' => $stand['gesamt'] - $stand['offen'],
			'gesamt'   => $stand['gesamt'],
		);
	}

	/**
	 * Die Gründe der geparkten Bilder, gezählt - rein (LGP-5155-012).
	 *
	 * Der Hinweis nannte für alle Bilder den Grund des ersten: „3 Rechnungsbilder … (gleiche Rechnungsnummer, anderer
	 * Inhalt)“, obwohl drei verschiedene Gründe vorlagen. Ein Grund, den das Plugin nicht kennt, steht mit dem Satz des
	 * Dienstes da, nicht roh (LGP-0226-010).
	 *
	 * @param array<int, array{reason: string, meldung?: string}> $blocked Die geparkten Bilder.
	 * @return array<int, string> Je Grund ein Satzteil, z. B. „2 × gleiche Rechnungsnummer, anderer Inhalt“.
	 */
	public static function gruende( array $blocked ): array {
		$zaehler = array();
		$texte   = array();
		foreach ( $blocked as $row ) {
			$text = self::reason_text( (string) $row['reason'], (string) ( $row['meldung'] ?? '' ) );
			if ( ! isset( $zaehler[ $text ] ) ) {
				$zaehler[ $text ] = 0;
				$texte[]          = $text;
			}
			++$zaehler[ $text ];
		}
		$aus = array();
		foreach ( $texte as $text ) {
			$aus[] = sprintf(
				/* translators: 1: number of invoice images, 2: reason */
				__( '%1$s × %2$s', 'saldofest' ),
				\Saldofest\Format::count( $zaehler[ $text ] ),
				$text
			);
		}
		return $aus;
	}

	/**
	 * The notice: not dismissible, because it reports a gap in what the
	 * Steuerberater receives (Befund A7-8).
	 */
	public static function maybe_notice(): void {
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			return;
		}

		// The answer to "Erneut versuchen" stands where the red notice stood. The sentence waits on the server; the
		// address carries only a flag.
		if ( isset( $_GET['sf_images_retry'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
			$sf_satz = \Saldofest\Admin\Flash::take( 'bilder' );
			if ( '' !== $sf_satz ) {
				echo '<div class="notice notice-info" lang="de" data-sf-weg="abgleich"><p>' . esc_html( $sf_satz ) . '</p></div>';
			}
		}
		$stoerung = self::fehlschlaege();
		if ( self::active() && null !== $stoerung['first_failed_at'] && time() - $stoerung['first_failed_at'] >= self::STOERUNG_MELDEN_S ) {
			// A batch that keeps failing with a temporary code holds every later one; the merchant hears it here.
			echo '<div class="notice notice-warning" lang="de" data-sf-weg="abgleich"><p>' . esc_html(
				sprintf(
					/* translators: %s: date and time */
					__( 'Saldofest überträgt seit %s keine Rechnungsbilder mehr an die Saldofest-App; jeder Versuch ist bisher gescheitert. Ihre Rechnungen bleiben im Shop, und Saldofest versucht es weiter. Hält das an, senden Sie uns bitte die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' ),
					\Saldofest\Format::zeitpunkt_de( $stoerung['first_failed_at'] )
				)
			) . '</p></div>';
		}
		$blocked = self::blocked();
		if ( array() === $blocked ) {
			return;
		}
		$retry = wp_nonce_url( admin_url( 'admin-post.php?action=saldofest_retry_images' ), 'saldofest_retry_images' );
		echo '<div class="notice notice-error" lang="de" data-sf-weg="abgleich"><p>';
		echo esc_html( self::parkhinweis( $blocked ) );
		if ( count( $blocked ) >= self::PARKLISTE_HALT ) {
			echo ' ' . esc_html__( 'Solange so viele Rechnungsbilder hier stehen, überträgt Saldofest keine weiteren – damit keines unbemerkt verloren geht.', 'saldofest' );
		}
		echo ' <a href="' . esc_url( $retry ) . '">' . esc_html__( 'Erneut versuchen', 'saldofest' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Der Satz über die geparkten Bilder - rein (LGP-0298-012).
	 *
	 * Er sagte für jedes geparkte Bild „Es fehlt im Belegbilder-Paket“. Bei `image_conflict` stimmt das nicht: Im Paket
	 * liegt dann das zuerst übertragene Bild mit derselben Nummer - womöglich das einer anderen Bestellung. Der Satz sagt
	 * jetzt, was die Kanzlei bekommt, und dass „Erneut versuchen“ hilft, sobald die Bestellung übertragen ist (die
	 * Saldofest-App ersetzt dann ein Bild, das eine andere Bestellung nannte).
	 *
	 * @param array<int, array{reason: string, meldung?: string}> $blocked Die geparkten Bilder.
	 */
	public static function parkhinweis( array $blocked ): string {
		$konflikte = 0;
		foreach ( $blocked as $row ) {
			if ( 'image_conflict' === (string) $row['reason'] ) {
				++$konflikte;
			}
		}
		$satz = sprintf(
			/* translators: 1: number of invoices, 2: reasons, each with its count */
			_n(
				'%1$s Rechnungsbild konnte nicht an die Saldofest-App übertragen werden (%2$s).',
				'%1$s Rechnungsbilder konnten nicht an die Saldofest-App übertragen werden (%2$s).',
				count( $blocked ),
				'saldofest'
			),
			\Saldofest\Format::count( count( $blocked ) ),
			implode( '; ', self::gruende( $blocked ) )
		);
		if ( $konflikte < count( $blocked ) ) {
			$satz .= ' ' . _n(
				'Es fehlt im Belegbilder-Paket, das Ihre Kanzlei bekommt.',
				'Sie fehlen im Belegbilder-Paket, das Ihre Kanzlei bekommt.',
				count( $blocked ) - $konflikte,
				'saldofest'
			);
		}
		if ( $konflikte > 0 ) {
			$satz .= ' ' . __( 'Bei gleicher Rechnungsnummer liegt im Belegbilder-Paket das zuerst übertragene Bild – prüfen Sie, ob es zur Bestellung gehört; „Erneut versuchen“ ersetzt es, sobald die Bestellung in der Saldofest-App ist.', 'saldofest' );
		}
		return $satz;
	}

	/**
	 * A German sentence for a machine reason.
	 *
	 * @param string $reason  Reason code from the service or from this queue.
	 * @param string $meldung Der Satz des Dienstes, falls er einen schickte.
	 */
	private static function reason_text( string $reason, string $meldung = '' ): string {
		switch ( $reason ) {
			case 'image_conflict':
				return __( 'gleiche Rechnungsnummer, anderer Inhalt', 'saldofest' );
			case 'file_too_large':
				return __( 'die Datei ist größer als 20 MB', 'saldofest' );
			case 'checksum_mismatch':
				return __( 'die Datei hat sich zwischen Prüfsumme und Übertragung geändert', 'saldofest' );
			case 'pdf_unreadable':
				return __( 'die PDF-Datei ist im Shop nicht lesbar', 'saldofest' );
			case 'payload_too_large':
				return __( 'die Übertragung war zu groß', 'saldofest' );
			default:
				return '' !== $meldung
					? rtrim( $meldung, '.' )
					: sprintf(
						/* translators: %s: technical code for the support */
						__( 'Kennung für den Support: %s', 'saldofest' ),
						$reason
					);
		}
	}

	/**
	 * Was „Erneut versuchen“ mit der Parkliste der Bilder tut (LGP-0226-019): Einträge mit Kennung gehen zurück in die
	 * Warteschlange, und nur sie verlassen die Parkliste. Ein Eintrag ohne Kennung - die Saldofest-App nannte eine
	 * Rechnungsnummer, die der Shop nicht zuordnen konnte - lässt sich nicht erneut senden und bleibt stehen, statt still
	 * zu verschwinden. Passt die Warteschlange nicht, wird sie geleert, und die Rückfüllung beginnt vorn (`queue` null).
	 *
	 * @param array<int, array{id: int, number: string, reason: string, code: int, at: int, meldung: string}> $blocked Die Parkliste.
	 * @param array<int, int>                                                                                 $queue   Die Warteschlange.
	 * @param int                                                                                             $max     Ihr Deckel.
	 * @return array{queue: array<int, int>|null, blocked: array<int, array{id: int, number: string, reason: string, code: int, at: int, meldung: string}>, genommen: int, bleiben: int}
	 */
	public static function erneut_plan( array $blocked, array $queue, int $max ): array {
		$bleiben  = array();
		$genommen = 0;
		foreach ( $blocked as $eintrag ) {
			if ( 0 === (int) $eintrag['id'] ) {
				$bleiben[] = $eintrag;
				continue;
			}
			if ( ! in_array( (int) $eintrag['id'], $queue, true ) ) {
				$queue[] = (int) $eintrag['id'];
				++$genommen;
			}
		}
		return array(
			'queue'    => count( $queue ) > $max ? null : array_values( $queue ),
			'blocked'  => $bleiben,
			'genommen' => $genommen,
			'bleiben'  => count( $bleiben ),
		);
	}

	/**
	 * Der Satz nach „Erneut versuchen“: was wieder eingereiht ist, und was sich nicht erneut senden lässt.
	 *
	 * @param int $genommen Wieder eingereiht.
	 * @param int $bleiben  Geparkt ohne Kennung.
	 */
	public static function erneut_satz( int $genommen, int $bleiben ): string {
		$saetze = array();
		if ( $genommen > 0 ) {
			$saetze[] = sprintf(
				/* translators: %s: number of invoice images */
				_n(
					'Die Übertragung wurde erneut angestoßen: %s Rechnungsbild steht wieder in der Warteschlange.',
					'Die Übertragung wurde erneut angestoßen: %s Rechnungsbilder stehen wieder in der Warteschlange.',
					$genommen,
					'saldofest'
				),
				\Saldofest\Format::count( $genommen )
			) . ' ' . __( 'Der nächste Versuch läuft im Hintergrund, sobald Ihr Shop das nächste Mal aufgerufen wird; bleibt er erfolglos, erscheint hier wieder eine Meldung.', 'saldofest' );
		}
		if ( $bleiben > 0 ) {
			$saetze[] = sprintf(
				/* translators: %s: number of invoice images */
				_n(
					'%s Rechnungsbild lässt sich nicht erneut senden: Die Saldofest-App nannte dazu eine Rechnungsnummer, die Saldofest in Ihrem Shop nicht findet. Es bleibt in der Liste; die Diagnosedatei nennt die Nummer.',
					'%s Rechnungsbilder lassen sich nicht erneut senden: Die Saldofest-App nannte dazu Rechnungsnummern, die Saldofest in Ihrem Shop nicht findet. Sie bleiben in der Liste; die Diagnosedatei nennt die Nummern.',
					$bleiben,
					'saldofest'
				),
				\Saldofest\Format::count( $bleiben )
			);
		}
		return array() === $saetze
			? __( 'Es stand kein Rechnungsbild mehr zur erneuten Übertragung bereit — es wurde nichts geändert.', 'saldofest' )
			: implode( ' ', $saetze );
	}

	/**
	 * Geparkte Bilder wieder einreihen - alle (der Knopf „Erneut versuchen“) oder nur die eines Grundes: Nach einer
	 * Entscheidung „Kopie“ in der Saldofest-App stößt der Dienst einmal an, die wegen `image_conflict` geparkten neu zu
	 * senden (Paket 2, Schritt 5.8b-1; DECISIONS [770]) - das Bild der Kopie ist dort jetzt überschreibbar.
	 *
	 * LGP-0226-019: erst einreihen, dann aus der Parkliste nur, was eingereiht ist (`erneut_plan()`).
	 *
	 * @param string|null $nur_grund Nur Einträge mit diesem Grund; null: alle.
	 * @return array{genommen: int, bleiben: int}
	 */
	public static function erneut_einreihen( ?string $nur_grund = null ): array {
		$alle   = self::blocked();
		$teil   = array();
		$andere = array();
		foreach ( $alle as $eintrag ) {
			if ( null === $nur_grund || $nur_grund === $eintrag['reason'] ) {
				$teil[] = $eintrag;
			} else {
				$andere[] = $eintrag;
			}
		}
		if ( array() === $teil ) {
			return array(
				'genommen' => 0,
				'bleiben'  => 0,
			);
		}
		$plan = self::erneut_plan( $teil, self::queue(), QueuePolicy::MAX_ENTRIES );
		if ( null === $plan['queue'] ) {
			delete_option( self::OPTION_QUEUE );
			update_option( self::OPTION_ZEIGER, self::vorn( (string) Connection::site_id(), time() ), false );
		} else {
			update_option( self::OPTION_QUEUE, $plan['queue'], false );
		}
		$blocked = array_merge( $andere, $plan['blocked'] );
		if ( array() === $blocked ) {
			delete_option( self::OPTION_BLOCKED );
		} else {
			update_option( self::OPTION_BLOCKED, $blocked, false );
		}
		if ( null !== $nur_grund && $plan['genommen'] > 0 ) {
			self::schedule( 5 );
		}
		return array(
			'genommen' => $plan['genommen'],
			'bleiben'  => $plan['bleiben'],
		);
	}

	/**
	 * Release the parked images and try them again.
	 *
	 * Sie gehen in die kleine Liste der Rechnungen, die neu gesendet werden sollen (E11). Läuft sie über, beginnt der
	 * Zeiger vorn: Der Dienst nimmt doppelte Schlüssel ohne Schaden, und nichts wird still verworfen.
	 */
	public static function retry_blocked(): void {
		check_admin_referer( 'saldofest_retry_images' );
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			Guard::deny( 'belegbilder' );
		}
		$plan = self::erneut_einreihen();
		delete_option( self::OPTION_FAILURES );
		self::schedule( 5 );
		// Befund G3-19: Der Klick sagt jetzt, was er getan hat. Gezaehlt wird,
		// was wirklich in die Warteschlange kam - ein zweiter Klick auf
		// denselben Knopf findet nichts mehr vor und sagt auch das.
		\Saldofest\Admin\Flash::set( 'bilder', self::erneut_satz( $plan['genommen'], $plan['bleiben'] ) );
		$ziel = wp_get_referer() ? wp_get_referer() : admin_url();
		wp_safe_redirect( add_query_arg( 'sf_images_retry', '1', $ziel ) );
		exit;
	}
}
