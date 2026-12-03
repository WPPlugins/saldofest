<?php
/**
 * Admin-post handlers of the invoice tab (assistant, sample, downloads,
 * resend, storno).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Log;
use Saldofest\Checks\FieldRules;
use Saldofest\Invoice\Delivery;
use Saldofest\Invoice\InvoiceSettings;
use Saldofest\Invoice\InvoicesRepo;
use Saldofest\Invoice\Issuer;
use Saldofest\Invoice\Numbering;
use Saldofest\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * All invoice-tab side effects run through here: capability + nonce first,
 * then the domain call, then a redirect carrying the outcome.
 */
final class InvoiceActions {

	/**
	 * Every field the three steps of the invoice assistant may send.
	 *
	 * `assistant_save()` reads exactly these from the request, each by its name, after the nonce and the capability
	 * check, unslashed and sanitised as text. The readers of the steps work on that selection and never see the
	 * request itself. A field that is missing here does not reach a reader, so a test holds the list against every
	 * field the assistant draws and against every key the readers ask for.
	 *
	 * @var array<int, string>
	 */
	public const ASSISTENT_FELDER = array(
		// Step 1: who issues the invoices.
		'conflict_decision',
		'conflict_confirmed',
		// Step 2: the issuer.
		'company',
		'street',
		'postcode',
		'city',
		'country',
		'vat_id',
		'tax_number',
		'small_business',
		'ist_versteuerung',
		'iban',
		'bic',
		'account_holder',
		'payment_terms_text',
		'footer_text',
		'email',
		'phone',
		'contact_name',
		'xrechnung',
		// Step 3: numbering, trigger, format and delivery.
		'pattern',
		'next',
		'issue_trigger',
		'attach_email',
		'vat_checkout_field',
		'eu_b2b_zero_rate',
		'reset_yearly',
		'schnittstelle',
		'start_number_confirmed',
	);

	/**
	 * Hook the handlers.
	 */
	public static function register(): void {
		Guard::post( 'saldofest_inv_assistant_save', array( self::class, 'assistant_save' ), 'erechnung' );
		Guard::post( 'saldofest_inv_assistant_cancel', array( self::class, 'assistant_cancel' ), 'erechnung' );
		Guard::post( 'saldofest_inv_sample_view', array( self::class, 'sample_view' ), 'erechnung' );
		Guard::post( 'saldofest_inv_sample', array( self::class, 'sample' ), 'erechnung' );
		Guard::post( 'saldofest_inv_activate', array( self::class, 'activate' ), 'erechnung' );
		Guard::post( 'saldofest_inv_dismiss_c8', array( self::class, 'dismiss_c8' ), 'erechnung' );
		// Paket 4 (LGP-0422-002): den Hinweis zur Pause schliessen.
		Guard::post( 'saldofest_inv_pause_vergessen', array( self::class, 'pause_vergessen' ), 'erechnung' );
		Guard::post( 'saldofest_inv_download', array( self::class, 'download' ), 'erechnung' );
		Guard::post( 'saldofest_inv_resend', array( self::class, 'resend' ), 'erechnung' );
		Guard::post( 'saldofest_inv_cancel', array( self::class, 'cancel' ), 'erechnung' );
		Guard::post( 'saldofest_inv_settings_save', array( self::class, 'settings_save' ), 'erechnung' );
		Guard::post( 'saldofest_inv_retry', array( self::class, 'retry' ), 'erechnung' );
		Guard::post( 'saldofest_inv_verify', array( self::class, 'verify' ), 'erechnung' );
		Guard::post( 'saldofest_inv_hint_dismiss', array( self::class, 'hint_dismiss' ), 'erechnung' );
		Guard::post( 'saldofest_inv_pruefbuch', array( self::class, 'pruefbuch' ), 'erechnung' );
		Guard::post( 'saldofest_inv_zeichen_ok', array( self::class, 'zeichen_ok' ), 'erechnung' );
		Guard::post( 'saldofest_inv_extern', array( self::class, 'extern' ), 'erechnung' );
		Guard::post( 'saldofest_inv_retry_all', array( self::class, 'retry_all' ), 'erechnung' );
		Guard::post( 'saldofest_inv_ausgangsbuch', array( self::class, 'ausgangsbuch' ), 'erechnung' );
	}

	/**
	 * Den Zeichenhinweis einer Rechnung zur Kenntnis nehmen (Paket 4, LGP-0418-006).
	 *
	 * Der Hinweis verschwand nur mit einer neuen Ausstellung - und die gibt es zu einer Bestellung mit Rechnung nicht.
	 * Fuer den aehnlichen Buchstaben („ş“ -> „s“) sagt der Satz selbst, dass sich nichts tun laesst; jede betroffene
	 * Rechnung stand fuer immer im Kasten. Die Nonce traegt die Bestellung wie bei „Hinweis schliessen“.
	 */
	public static function zeichen_ok(): void {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		check_admin_referer( 'saldofest_inv_zeichen_ok_' . $order_id );
		self::require_capability();
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			$order->delete_meta_data( \Saldofest\Invoice\CharacterNotice::META );
			$order->save();
			Flash::set(
				'erechnung',
				sprintf(
					/* translators: %s: order number */
					__( 'Der Zeichenhinweis zu Bestellung %s ist geschlossen. Die Rechnung bleibt, wie sie ist.', 'saldofest' ),
					(string) $order->get_order_number()
				)
			);
		}
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'ok' ) ) );
		exit;
	}

	/**
	 * Eine Bestellung in fremder Waehrung als „ausserhalb abgerechnet“ ablegen (Paket 4, LGP-0426-006).
	 *
	 * Die Liste „Ohne Rechnung geblieben“ wuchs mit jeder solchen Bestellung, und der Kasten blieb fuer immer. Der
	 * Vermerk bleibt an der Bestellung; Saldofest stellt ihr weiter keine Rechnung aus und nennt sie nicht mehr.
	 */
	public static function extern(): void {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		check_admin_referer( 'saldofest_inv_extern_' . $order_id );
		self::require_capability();
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order && \Saldofest\Invoice\Issuer::FREMDWAEHRUNG === (string) $order->get_meta( '_saldofest_invoice_blocked_code' ) ) {
			$order->update_meta_data( \Saldofest\Invoice\Issuer::EXTERN, 'yes' );
			$order->delete_meta_data( '_saldofest_invoice_blocked' );
			$order->delete_meta_data( '_saldofest_invoice_blocked_code' );
			$order->save();
			Flash::set(
				'erechnung',
				sprintf(
					/* translators: %s: order number */
					__( 'Bestellung %s ist als außerhalb von Saldofest abgerechnet vermerkt und erscheint nicht mehr in der Liste.', 'saldofest' ),
					(string) $order->get_order_number()
				)
			);
		}
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'ok' ) ) );
		exit;
	}

	/** Wie viele Bestellungen „Alle erneut versuchen“ hoechstens auf einmal einplant (Paket 4, LGP-1007-018). */
	public const ALLE_ERNEUT_HOECHSTENS = 100;

	/**
	 * Alle gescheiterten Bestellungen noch einmal versuchen - im Hintergrund (Paket 4, LGP-1007-018).
	 *
	 * Nach dem Beheben einer Ursache in den eigenen Rechnungsangaben (ein geleerter Ort) scheiterte JEDE Bestellung, und
	 * jede hatte ihren eigenen Knopf - 300 Klicks, in Portionen zu 20. Hier werden bis zu hundert auf einmal eingeplant;
	 * ausgestellt wird nicht in dieser Anfrage, sondern ueber `RetryQueue::schedule_cold()` - derselbe Weg, der eine
	 * Ausstellung aus dem Bezahlvorgang nimmt, ohne die Sperrleiter anzufassen. Ausgelassen werden Bestellungen, die
	 * keine Rechnung bekommen koennen (F-E07), und gescheiterte Stornos - deren Weg ist die Rueckfrage.
	 */
	public static function retry_all(): void {
		check_admin_referer( 'saldofest_inv_retry_all' );
		self::require_capability();
		if ( ! InvoiceSettings::active() ) {
			Flash::set( 'erechnung', __( 'Es wurde nichts eingeplant: Die Rechnungsstellung ist ausgeschaltet.', 'saldofest' ) );
			wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'fehler' ) ) );
			exit;
		}
		$auswahl = self::alle_erneut_auswahl(
			static function ( string $schluessel, int $seite ): array {
				$ids = wc_get_orders(
					array(
						'limit'        => self::ALLE_ERNEUT_HOECHSTENS,
						'paged'        => $seite,
						'return'       => 'ids',
						'orderby'      => \Saldofest\Export\OrderSnapshots::PAGING_ORDER,
						'meta_key'     => $schluessel, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- bounded admin action.
						'meta_compare' => 'EXISTS',
					)
				);
				// `return => ids` liefert Kennungen - wie in `Sync\Rueckfrage`.
				return is_array( $ids ) ? array_map( static fn( $roh ): int => is_scalar( $roh ) ? (int) $roh : 0, $ids ) : array();
			},
			static function ( int $id ): bool {
				$order = wc_get_order( $id );
				return $order instanceof \WC_Order
					&& 'F-E07' !== (string) $order->get_meta( '_saldofest_invoice_blocked_code' )
					&& null === InvoicesRepo::in_force( InvoicesRepo::for_order( $id ) );
			}
		);
		foreach ( $auswahl as $id ) {
			\Saldofest\Invoice\RetryQueue::schedule_cold( $id );
		}
		$eingeplant = count( $auswahl );
		Flash::set( 'erechnung', self::alle_erneut_satz( $eingeplant ) );
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => $eingeplant > 0 ? 'ok' : 'fehler' ) ) );
		exit;
	}

	/** Wie viele Seiten je Merkmal „Alle erneut versuchen“ hoechstens liest. */
	private const ALLE_ERNEUT_SEITEN = 20;

	/**
	 * Welche Bestellungen „Alle erneut versuchen“ einplant - jede einmal, bis zur Obergrenze, an Uebersprungenen vorbei.
	 * Rein (Paket 4, Durchsicht, [836]).
	 *
	 * Hier stand je Merkmal EINE Seite von hundert: Eine Bestellung mit Befund UND Sperre zaehlte doppelt, und hundert
	 * Bestellungen, die nichts mehr brauchen (F-E07, oder die Rechnung gibt es inzwischen), verdeckten jede weitere -
	 * der Knopf sagte „nichts eingeplant“, waehrend dahinter Bestellungen ohne Rechnung warteten.
	 *
	 * @param callable $seite    Kennungen einer Seite: Merkmal, Seitennummer ab 1.
	 * @param callable $tauglich Ob die Bestellung einen neuen Versuch bekommt.
	 * @return array<int, int>
	 *
	 * @phpstan-param callable(string, int): array<int, int> $seite
	 * @phpstan-param callable(int): bool $tauglich
	 */
	public static function alle_erneut_auswahl( callable $seite, callable $tauglich ): array {
		$auswahl = array();
		$gesehen = array();
		$voll    = false;
		foreach ( array( '_saldofest_invoice_findings', '_saldofest_invoice_blocked' ) as $schluessel ) {
			for ( $nummer = 1; $nummer <= self::ALLE_ERNEUT_SEITEN && ! $voll; $nummer++ ) {
				$ids = $seite( $schluessel, $nummer );
				foreach ( $ids as $id ) {
					if ( $voll || isset( $gesehen[ $id ] ) ) {
						continue;
					}
					$gesehen[ $id ] = true;
					if ( $tauglich( $id ) ) {
						$auswahl[] = $id;
						$voll      = count( $auswahl ) >= self::ALLE_ERNEUT_HOECHSTENS;
					}
				}
				if ( count( $ids ) < self::ALLE_ERNEUT_HOECHSTENS ) {
					break;
				}
			}
		}
		return $auswahl;
	}

	/**
	 * Was „Alle erneut versuchen“ sagt (Paket 4, LGP-1007-018). Rein.
	 *
	 * @param int $eingeplant Wie viele Bestellungen eingeplant wurden.
	 */
	public static function alle_erneut_satz( int $eingeplant ): string {
		if ( 0 === $eingeplant ) {
			return __( 'Es wurde nichts eingeplant: Keine der Bestellungen kann mit einem neuen Versuch eine Rechnung bekommen.', 'saldofest' );
		}
		$satz = sprintf(
			/* translators: %s: number of orders */
			_n(
				'Für %s Bestellung ist ein neuer Versuch eingeplant. Die Rechnung entsteht in den nächsten Minuten im Hintergrund; laden Sie diese Seite danach neu — was dann noch hier steht, braucht Ihre Hand.',
				'Für %s Bestellungen ist ein neuer Versuch eingeplant. Die Rechnungen entstehen in den nächsten Minuten im Hintergrund; laden Sie diese Seite danach neu — was dann noch hier steht, braucht Ihre Hand.',
				$eingeplant,
				'saldofest'
			),
			\Saldofest\Format::count( $eingeplant )
		);
		if ( $eingeplant >= self::ALLE_ERNEUT_HOECHSTENS ) {
			$satz .= ' ' . __( 'Mehr als hundert auf einmal plant Saldofest nicht ein — drücken Sie danach noch einmal „Alle erneut versuchen“.', 'saldofest' );
		}
		return $satz;
	}

	/**
	 * Das Rechnungsausgangsbuch: die Liste einer Auswahl als CSV, die Dateien eines Monats als ZIP (Paket 4,
	 * LGP-0295-012).
	 *
	 * Herausnehmen liess sich jede Rechnung nur einzeln; fuer die Vollstaendigkeitsfrage der Kanzlei und den Datenzugriff
	 * einer Betriebspruefung (§ 147 Abs. 6 AO) blieb FTP. Die Liste fuehrt Stornorechnungen mit dem Beleg, den sie
	 * aufheben, und die Steuer je Satz, soweit die Rechnung ihre Daten traegt (Schema 19).
	 */
	public static function ausgangsbuch(): void {
		check_admin_referer( 'saldofest_inv_ausgangsbuch' );
		self::require_capability();
		$filter = array(
			'period' => isset( $_GET['sf_period'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_period'] ) ) : '',
			'search' => isset( $_GET['sf_search'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_search'] ) ) : '',
			'status' => isset( $_GET['sf_status'] ) ? sanitize_key( wp_unslash( $_GET['sf_status'] ) ) : '',
			'beleg'  => isset( $_GET['sf_beleg'] ) ? sanitize_key( wp_unslash( $_GET['sf_beleg'] ) ) : '',
			// Paket 4 (LGP-0421-008): ein ganzes Jahr, nur als ZIP.
			'jahr'   => isset( $_GET['sf_jahr'] ) ? sanitize_key( wp_unslash( $_GET['sf_jahr'] ) ) : '',
		);
		$art    = isset( $_GET['art'] ) ? sanitize_key( wp_unslash( $_GET['art'] ) ) : 'csv';
		$zeilen = array();
		for ( $offset = 0; ; $offset += 500 ) {
			$stapel = InvoicesRepo::query( $filter, 500, $offset );
			$zeilen = array_merge( $zeilen, $stapel );
			if ( count( $stapel ) < 500 ) {
				break;
			}
		}
		// Der Kalendertag in Europe/Berlin - `gmdate()` schreibt Zeitstempel, keine Kalender (ZeitgrenzenTest).
		$jahr = 1 === preg_match( '/^\d{4}$/', $filter['jahr'] ) ? $filter['jahr'] : '';
		$name = '' !== $jahr
			? 'Rechnungsarchiv-' . $jahr
			: 'Rechnungsausgangsbuch-' . ( 1 === preg_match( '/^\d{4}-\d{2}$/', $filter['period'] ) ? $filter['period'] : ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )->format( 'Y-m-d' ) );
		$csv  = self::ausgangsbuch_aus( $zeilen );
		if ( 'zip' === $art || '' !== $jahr ) {
			self::ausgangsbuch_zip( $zeilen, $name, '' !== $jahr ? $jahr : $filter['period'], $csv );
		}
		\Saldofest\Download::begin_stream( 'text/csv; charset=utf-8', $name . '.csv', strlen( $csv ) );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download, every field quoted by ausgangsbuch_csv().
		exit;
	}

	/**
	 * Bestellnummer und Empfaenger je Bestellung, in Stapeln gelesen (wie die Rechnungsliste, LGP-7020-002).
	 *
	 * @param array<int, array<string, mixed>> $zeilen Rechnungszeilen.
	 * @return array<int, array{nummer: string, empfaenger: string}>
	 */
	private static function bestellungen_zu( array $zeilen ): array {
		$ids = array_values( array_unique( array_map( static fn( array $zeile ): int => (int) $zeile['woo_order_id'], $zeilen ) ) );
		$out = array();
		foreach ( array_chunk( $ids, 200 ) as $stapel ) {
			foreach ( \Saldofest\Export\OrderSnapshots::load_existing( 'shop_order', $stapel ) as $order ) {
				if ( $order instanceof \WC_Order ) {
					$firma                   = (string) $order->get_billing_company();
					$out[ $order->get_id() ] = array(
						'nummer'     => (string) $order->get_order_number(),
						'empfaenger' => '' !== $firma ? $firma : InvoiceTab::empfaenger_name( (string) $order->get_billing_first_name(), (string) $order->get_billing_last_name() ),
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Die Liste als CSV - Semikolon, deutsche Betraege, UTF-8 mit BOM fuer Excel (Paket 4, LGP-0295-012). Rein.
	 *
	 * Ein Textfeld, das mit =, +, - oder @ beginnt, bekommt ein Hochkomma davor: Ein Kundenname wird in einer
	 * Tabellenkalkulation sonst zur Formel.
	 *
	 * @param array<int, array<string, mixed>>                      $zeilen      Rechnungszeilen.
	 * @param array<int, array{nummer: string, empfaenger: string}> $bestellungen `bestellungen_zu()`.
	 * @param array<int, string>                                    $nummern     Rechnungs-Id => Nummer.
	 */
	public static function ausgangsbuch_csv( array $zeilen, array $bestellungen, array $nummern ): string {
		$storniert_durch = array();
		foreach ( $zeilen as $zeile ) {
			if ( InvoicesRepo::TYPE_CANCELLATION === ( $zeile['type'] ?? '' ) && null !== ( $zeile['cancels_invoice_id'] ?? null ) ) {
				$storniert_durch[ (int) $zeile['cancels_invoice_id'] ] = (string) $zeile['number'];
			}
		}
		$feld       = static function ( string $wert, bool $text = true ): string {
			if ( $text && 1 === preg_match( '/^[=+\-@]/', $wert ) ) {
				$wert = "'" . $wert;
			}
			return '"' . str_replace( '"', '""', $wert ) . '"';
		};
		$kopf       = array( __( 'Rechnungsnummer', 'saldofest' ), __( 'Rechnungsdatum', 'saldofest' ), __( 'Art', 'saldofest' ), __( 'Hebt auf', 'saldofest' ), __( 'Storniert durch', 'saldofest' ), __( 'Bestellung', 'saldofest' ), __( 'Empfänger', 'saldofest' ), __( 'Netto', 'saldofest' ), __( 'Umsatzsteuer', 'saldofest' ), __( 'Brutto', 'saldofest' ), __( 'Steuer je Satz', 'saldofest' ), __( 'Format', 'saldofest' ), __( 'Käuferreferenz', 'saldofest' ), __( 'Zustellung', 'saldofest' ) );
		$zeilen_csv = array( implode( ';', array_map( $feld, $kopf ) ) );
		foreach ( $zeilen as $zeile ) {
			$storno       = InvoicesRepo::TYPE_CANCELLATION === ( $zeile['type'] ?? '' );
			$richtung     = $storno ? -1 : 1;
			$aufteilung   = InvoiceTab::aufteilung( $zeile );
			$bestellung   = $bestellungen[ (int) $zeile['woo_order_id'] ] ?? null;
			$auf          = (int) ( $zeile['cancels_invoice_id'] ?? 0 );
			$durch        = $storniert_durch[ (int) $zeile['id'] ] ?? '';
			$saetze       = null === $aufteilung ? '' : implode( ' | ', array_map( array( InvoiceTab::class, 'satz_zeile' ), $aufteilung['saetze'] ) );
			$brutto       = $richtung * abs( (int) $zeile['total_gross_cents'] );
			$steuer       = $richtung * abs( (int) $zeile['total_tax_cents'] );
			$zeilen_csv[] = implode(
				';',
				array(
					$feld( (string) $zeile['number'] ),
					$feld( (string) $zeile['issue_date'], false ),
					$feld( $storno ? __( 'Stornorechnung', 'saldofest' ) : __( 'Rechnung', 'saldofest' ) ),
					$feld( $auf > 0 ? (string) ( $nummern[ $auf ] ?? '' ) : '' ),
					$feld( $durch ),
					$feld( null !== $bestellung ? $bestellung['nummer'] : (string) $zeile['woo_order_id'] ),
					$feld( null !== $bestellung ? $bestellung['empfaenger'] : '' ),
					$feld( null !== $aufteilung ? \Saldofest\Money::format_de( $aufteilung['netto'] ) : \Saldofest\Money::format_de( $brutto - $steuer ), false ),
					$feld( \Saldofest\Money::format_de( $steuer ), false ),
					$feld( \Saldofest\Money::format_de( $brutto ), false ),
					$feld( $saetze ),
					$feld( InvoicesRepo::FORMAT_XRECHNUNG === ( $zeile['format'] ?? '' ) ? 'XRechnung' : 'ZUGFeRD' ),
					$feld( (string) ( $zeile['leitweg_id'] ?? '' ) ),
					$feld( InvoiceTab::status_label( $zeile, '' !== $durch ) ),
				)
			);
		}
		return "\xEF\xBB\xBF" . implode( "\r\n", $zeilen_csv ) . "\r\n";
	}

	/**
	 * Die PDF- und XML-Dateien eines Monats oder Jahres als ZIP, mit Ausgangsbuch (Paket 4, LGP-0295-012, LGP-0421-008).
	 * Endet mit der Datei oder einer Fehlerseite.
	 *
	 * @param array<int, array<string, mixed>> $zeilen Rechnungszeilen der Auswahl.
	 * @param string                           $name   Dateiname ohne Endung.
	 * @param string                           $monat  Der Monat `YYYY-MM`, das Jahr `YYYY`, oder leer.
	 * @param string                           $csv    Das Ausgangsbuch der Auswahl.
	 */
	private static function ausgangsbuch_zip( array $zeilen, string $name, string $monat, string $csv ): void {
		if ( 1 !== preg_match( '/^\d{4}(-\d{2})?$/', $monat ) ) {
			self::seite( __( 'Die Dateien als ZIP gibt es je Monat oder je Jahr. Wählen Sie über der Rechnungsliste einen Monat, oder nehmen Sie darunter ein Jahr.', 'saldofest' ), __( 'Kein Monat gewählt', 'saldofest' ), 400, AdminPage::url( 'erechnung' ) );
		}
		if ( ! class_exists( '\ZipArchive' ) ) {
			self::seite( __( 'Die Dateien lassen sich auf diesem Server nicht packen: Die PHP-Erweiterung zip fehlt. Bitten Sie Ihren Hoster, sie einzuschalten — bis dahin laden Sie die Rechnungen in der Liste einzeln.', 'saldofest' ), __( 'ZIP nicht möglich', 'saldofest' ), 500, AdminPage::url( 'erechnung', array( 'sf_period' => $monat ) ) );
		}
		$ziel = (string) tempnam( get_temp_dir(), 'sf-rechnungen' );
		$zip  = new \ZipArchive();
		if ( true !== $zip->open( $ziel, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
			self::seite( __( 'Das ZIP ließ sich nicht anlegen; es wurde nichts verändert. Versuchen Sie es erneut.', 'saldofest' ), __( 'ZIP nicht möglich', 'saldofest' ), 500, AdminPage::url( 'erechnung', array( 'sf_period' => $monat ) ) );
		}
		$fehlt = array();
		foreach ( $zeilen as $zeile ) {
			foreach ( array(
				'pdf' => $zeile['pdf_path'] ?? null,
				'xml' => $zeile['xml_path'] ?? null,
			) as $endung => $gespeichert ) {
				if ( 'xml' === $endung && null === $gespeichert ) {
					continue;
				}
				$pfad = \Saldofest\Export\Storage::open( is_string( $gespeichert ) ? $gespeichert : null );
				if ( null === $pfad ) {
					$fehlt[] = (string) $zeile['number'] . '.' . $endung;
					continue;
				}
				$zip->addFile( $pfad, sanitize_file_name( (string) $zeile['number'] ) . '.' . $endung );
			}
		}
		if ( array() !== $fehlt ) {
			// Ehrlich im Paket selbst: Was fehlt, steht darin - die Kanzlei sieht es, ohne zu zaehlen.
			$zip->addFromString( 'FEHLENDE-DATEIEN.txt', __( 'Diese Dateien fehlen im Rechnungsarchiv und sind deshalb nicht im Paket:', 'saldofest' ) . "\r\n" . implode( "\r\n", $fehlt ) . "\r\n" );
		}
		// Paket 4 (LGP-0421-008): Das Paket traegt sein Ausgangsbuch - und ein Jahr dazu den Nummernkreis. So ist es auch
		// ohne den Shop vollstaendig, nach einer Geschaeftsaufgabe oder einem Wechsel des Shopsystems.
		$zip->addFromString( $name . '.csv', $csv );
		if ( 1 === preg_match( '/^\d{4}$/', $monat ) ) {
			$luecken = \Saldofest\Invoice\ArchiveIntegrity::completeness( null )[ $monat ] ?? array();
			$zip->addFromString( 'Nummernkreis-' . $monat . '.txt', self::nummernkreis_text( $monat, $zeilen, $luecken ) );
		}
		$zip->close();
		\Saldofest\Download::begin_stream( 'application/zip', $name . '.zip', (int) filesize( $ziel ) );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming the ZIP this request just wrote to the temp directory.
		readfile( $ziel );
		wp_delete_file( $ziel );
		exit;
	}

	/**
	 * Das Ausgangsbuch einer Auswahl als CSV - mit den Nummern der aufgehobenen Rechnungen, auch wenn sie ausserhalb der
	 * Auswahl liegen.
	 *
	 * @param array<int, array<string, mixed>> $zeilen Die Belege.
	 */
	private static function ausgangsbuch_aus( array $zeilen ): string {
		$nummern = array();
		foreach ( $zeilen as $zeile ) {
			$nummern[ (int) $zeile['id'] ] = (string) $zeile['number'];
		}
		foreach ( $zeilen as $zeile ) {
			$auf = (int) ( $zeile['cancels_invoice_id'] ?? 0 );
			if ( $auf > 0 && ! isset( $nummern[ $auf ] ) ) {
				$original        = InvoicesRepo::find( $auf );
				$nummern[ $auf ] = null !== $original ? (string) $original['number'] : '';
			}
		}
		return self::ausgangsbuch_csv( $zeilen, self::bestellungen_zu( $zeilen ), $nummern );
	}

	/**
	 * Der Nummernkreis eines Jahres, als Text fuer das Archiv zum Mitnehmen (Paket 4, LGP-0421-008). Rein.
	 *
	 * Wie viele Belege, von welcher bis zu welcher Nummer, und welche laufenden Nummern im Archiv fehlen - dieselbe Frage,
	 * die die Archivpruefung im Reiter beantwortet.
	 *
	 * @param string                           $jahr    Das Jahr.
	 * @param array<int, array<string, mixed>> $zeilen  Die Belege des Jahres.
	 * @param array<int, int>                  $luecken Fehlende laufende Nummern (`ArchiveIntegrity::completeness()`).
	 */
	public static function nummernkreis_text( string $jahr, array $zeilen, array $luecken ): string {
		$nummern = array_map( static fn( array $z ): string => (string) $z['number'], $zeilen );
		natsort( $nummern );
		$nummern     = array_values( $nummern );
		$zeilen_text = array(
			sprintf(
				/* translators: %s: year */
				__( 'Nummernkreis %s', 'saldofest' ),
				$jahr
			),
			sprintf(
				/* translators: %s: number of documents */
				_n( '%s Beleg (Rechnungen und Stornorechnungen)', '%s Belege (Rechnungen und Stornorechnungen)', count( $nummern ), 'saldofest' ),
				\Saldofest\Format::count( count( $nummern ) )
			),
		);
		if ( array() !== $nummern ) {
			$zeilen_text[] = sprintf(
				/* translators: 1: first number, 2: last number */
				__( 'von %1$s bis %2$s', 'saldofest' ),
				$nummern[0],
				$nummern[ count( $nummern ) - 1 ]
			);
		}
		$zeilen_text[] = array() === $luecken
			? __( 'Lücken: keine – jede laufende Nummer bis zur letzten ist vergeben und im Archiv.', 'saldofest' )
			: sprintf(
				/* translators: %s: missing running numbers */
				__( 'Lücken: Diese laufenden Nummern fehlen im Archiv: %s. Ein bewusster Sprung des Zählers steht im Ereignisprotokoll.', 'saldofest' ),
				implode( ', ', array_map( 'strval', $luecken ) )
			);
		return implode( "\r\n", $zeilen_text ) . "\r\n";
	}

	/**
	 * Den Hinweis „Rechnung noch in Kraft“ schliessen, ohne Storno (Paket 4, LGP-0418-005, LGP-1007-012).
	 *
	 * Die Nonce traegt die Bestellung wie bei „Erneut versuchen“ (Befund M-4).
	 */
	public static function hint_dismiss(): void {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		check_admin_referer( 'saldofest_inv_hint_dismiss_' . $order_id );
		self::require_capability();
		$order = wc_get_order( $order_id );
		if ( $order instanceof \WC_Order ) {
			\Saldofest\Invoice\RefundNotice::schliessen( $order, (string) wp_get_current_user()->display_name );
			Flash::set(
				'erechnung',
				sprintf(
					/* translators: %s: order number */
					__( 'Hinweis zu Bestellung %s geschlossen. Ihre Rechnung gilt weiter; die Entscheidung steht als Notiz an der Bestellung.', 'saldofest' ),
					(string) $order->get_order_number()
				)
			);
		}
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'ok' ) ) );
		exit;
	}

	/**
	 * Das Pruefbuch der Archivpruefung als CSV (Paket 4, LGP-0231-011): jeder Lauf mit Zeitpunkt, Bereich, Zahl der
	 * Belege und Befunden - der Nachweis, DASS geprueft wurde, fuer die Kanzlei oder den Betriebspruefer.
	 */
	public static function pruefbuch(): void {
		check_admin_referer( 'saldofest_inv_pruefbuch' );
		self::require_capability();
		\Saldofest\Download::begin_stream( \Saldofest\Download::CSV_CONTENT_TYPE, 'Saldofest-Pruefbuch-Rechnungsarchiv.csv' );
		// UTF-8 mit Kennung, damit Excel die Umlaute liest.
		echo "\xEF\xBB\xBF" . \Saldofest\Invoice\ArchiveIntegrity::pruefbuch_csv( \Saldofest\Invoice\ArchiveIntegrity::pruefbuch() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- eine CSV-Datei, kein HTML.
		exit;
	}

	/**
	 * Retry issuing after a fixed draft (F-E01) or a refusal that a new attempt can solve (F-E02, F-E04 - „Ohne Rechnung
	 * geblieben“).
	 *
	 * The nonce carries the order id (Befund M-4): a single `saldofest_inv_retry`
	 * token was valid for every order on the screen, so one link could be
	 * pointed at any order in the shop.
	 */
	public static function retry(): void {
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		check_admin_referer( 'saldofest_inv_retry_' . $order_id );
		self::require_capability();
		// Paket 4 (LGP-0232-014): Der Link bleibt in offenen Tabs, im Verlauf und in Lesezeichen gueltig - nach dem
		// Ausschalten stellte ein Klick darauf trotzdem eine Rechnung mit echter Nummer aus und stiess die Zustellung an.
		// Aus heisst: keine neue Rechnung, auch nicht von hier.
		if ( ! InvoiceSettings::active() ) {
			Flash::set(
				'erechnung',
				__( 'Es wurde keine Rechnung ausgestellt: Die Rechnungsstellung ist ausgeschaltet. Schalten Sie sie unter „E-Rechnung · Rechnungsangaben“ wieder ein, wenn Saldofest diese Bestellung abrechnen soll.', 'saldofest' )
			);
			wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'fehler' ) ) );
			exit;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			// Befund R-013: Hier stand `sf_inv_gone`, und diese Flagge las im
			// ganzen Baum niemand. Der Haendler kam auf einen Bildschirm
			// zurueck, der genauso aussah wie vorher.
			Flash::set(
				'erechnung',
				__( 'Diese Bestellung gibt es nicht mehr — sie wurde gelöscht oder in den Papierkorb verschoben. Es wurde keine Rechnung ausgestellt und keine Nummer verbraucht.', 'saldofest' )
			);
			wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'fehler' ) ) );
			exit;
		}
		$ausgang = self::retry_ausgang( Issuer::issue( $order ), (string) $order->get_order_number() );
		Flash::set( 'erechnung', $ausgang['satz'] );
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => $ausgang['ok'] ? 'ok' : 'fehler' ) ) );
		exit;
	}

	/**
	 * Was „Erneut versuchen“ dem Händler sagt - je Ausgang ein Satz
	 * (LGP-0418-003).
	 *
	 * Bis zum 11.10.2026 stand hier „blockiert, sonst ausgestellt“: Grün
	 * hiess es auch, wenn die Prüfung wieder scheiterte (F-E01), die Technik
	 * versagte (F-E02) oder der Nummernkreis gesperrt war (F-E04). Rein, damit
	 * eine Probe jeden Ausgang gegen seinen Satz halten kann.
	 *
	 * @param array<string, mixed> $ergebnis Antwort von `Issuer::issue()`.
	 * @param string               $nummer   Bestellnummer.
	 * @return array{ok: bool, satz: string}
	 */
	public static function retry_ausgang( array $ergebnis, string $nummer ): array {
		if ( true === ( $ergebnis['ok'] ?? false ) ) {
			return array(
				'ok'   => true,
				'satz' => sprintf( /* translators: %s: order number */ __( 'Für Bestellung %s ist die Rechnung ausgestellt.', 'saldofest' ), $nummer ),
			);
		}
		$grund = (string) ( $ergebnis['reason'] ?? '' );
		if ( Issuer::AUS === $grund ) {
			$satz = sprintf( /* translators: %s: order number */ __( 'Für Bestellung %s ist keine Rechnung entstanden: Die Rechnungsstellung ist ausgeschaltet. Schalten Sie sie im Bereich „E-Rechnung“ ein; eine Nummer wurde nicht verbraucht.', 'saldofest' ), $nummer );
		} elseif ( Issuer::ANGEHALTEN === $grund ) {
			$satz = sprintf( /* translators: 1: order number, 2: why this installation is paused */ __( 'Für Bestellung %1$s ist die Rechnung zurückgehalten. %2$s Eine Nummer wurde nicht verbraucht.', 'saldofest' ), $nummer, \Saldofest\Installation::pause_satz() );
		} elseif ( \Saldofest\Invoice\RetryQueue::LOCK_OUTCOME === $grund && true === ( $ergebnis['retried'] ?? false ) ) {
			// Paket 4 (Durchsicht, [836]): der Abstand, den die Leiter wirklich nimmt - nach ihrem Ende gilt `blocked` unten.
			$satz = sprintf(
				/* translators: 1: order number, 2: time until the next attempt, e.g. "30 Sekunden" */
				__( 'Der Rechnungsnummernkreis war gerade belegt. Für Bestellung %1$s wird die Rechnung in %2$s noch einmal versucht; eine Nummer wurde nicht verbraucht.', 'saldofest' ),
				$nummer,
				\Saldofest\Invoice\RetryQueue::abstand_in_worten( (int) ( $ergebnis['retry_in'] ?? \Saldofest\Invoice\RetryQueue::verzoegerung( 1 ) ) )
			);
		} elseif ( isset( $ergebnis['blocked'] ) ) {
			// F-E07: an order that gets no invoice must say so, rather than
			// bouncing back to an unchanged screen.
			$satz = sprintf( /* translators: %s: order number */ __( 'Für Bestellung %s ist weiterhin keine Rechnung entstanden. Den Grund nennt die Zeile zur Bestellung in der Liste unten; eine Nummer wurde nicht verbraucht.', 'saldofest' ), $nummer );
		} elseif ( 'F-E02' === (string) ( $ergebnis['findings'][0]['code'] ?? '' ) ) {
			$satz = sprintf( /* translators: %s: order number */ __( 'Für Bestellung %s konnte die Rechnung technisch nicht erzeugt werden; eine Nummer wurde nicht verbraucht. Was zu tun ist, steht in der Zeile zur Bestellung in der Liste unten.', 'saldofest' ), $nummer );
		} else {
			$satz = sprintf( /* translators: %s: order number */ __( 'Für Bestellung %s ist die Rechnung weiterhin nicht entstanden: Die Prüfung vor der Nummernvergabe hat etwas gefunden. Was zu tun ist, steht in der Zeile zur Bestellung in der Liste unten; eine Nummer wurde nicht verbraucht.', 'saldofest' ), $nummer );
		}
		return array(
			'ok'   => false,
			'satz' => $satz,
		);
	}

	/**
	 * Save the form „Einstellungen zur E-Rechnung“ - it lives in the invoice tab since [579]; „Einstellungen ändern“
	 * in the tab head jumps to it.
	 */
	public static function settings_save(): void {
		check_admin_referer( 'saldofest_inv_settings_save' );
		self::require_capability();

		/*
		 * EIN AELTERES FENSTER SPEICHERT NICHT UEBER EINE NEUERE AENDERUNG - wie auf der Einstellungsseite.
		 *
		 * Ein zweites, aelteres Fenster - oder ein zweiter Verwalter - schrieb beim Speichern jedes Feld zurueck, auch die,
		 * die inzwischen jemand anders geaendert hatte: Bankverbindung, Ausloeser, Nummernkreis-Muster, die Schalter. Die
		 * Seite traegt jetzt den Stand der Angaben, die sie zeigt; weicht er vom gespeicherten ab, wird nichts gespeichert.
		 * Eine Seite ohne den Stand (aus der Zeit davor) speichert wie bisher.
		 */
		$sf_gesendet = isset( $_POST['inv_wertestand'] ) && is_scalar( $_POST['inv_wertestand'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['inv_wertestand'] ) ) ) : '';
		if ( '' !== $sf_gesendet && ! hash_equals( self::stand_der_angaben( InvoiceSettings::all() ), $sf_gesendet ) ) {
			self::einstellungen_abgelehnt( array(), array( WizardActions::FORM_ERROR => self::angaben_geaendert_satz() ), true );
		}
		$field   = static fn( string $key ): string => isset( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';
		$pattern = $field( 'inv_pattern' );
		// Paket 4 (LGP-1007-014): Nur ein GEAENDERTES Feld stellt den Zaehler - der Ausgangswert vom Oeffnen der Seite
		// reist versteckt mit („<Nummer>|<Jahr>“).
		$ausgang = explode( '|', $field( 'inv_next_ausgang' ) . '|' );
		// Paket 4 (LGP-0232-002): `absint()` las aus „1.000“ eine 1 und aus „RE-2026-01000“ eine 0 - und 0 heisst hier
		// „nicht anfassen“, also „Gespeichert.“ ueber einer verworfenen Eingabe. Gelesen wird jetzt die laufende Zahl in
		// deutscher Schreibweise, und was keine ist, wird ein Feldfehler (unten).
		$geaendert                  = '' !== $field( 'inv_next' ) && $field( 'inv_next' ) !== $ausgang[0];
		list( $next, $next_fehler ) = $geaendert ? Rechnungsfelder::laufende_nummer( $field( 'inv_next' ) ) : array( 0, null );
		$next                       = (int) $next;
		$trigger                    = sanitize_key( $field( 'inv_trigger' ) );
		// The invoicing switch carries the same weight as the activation
		// button and takes the same gate (Befund B-9). A shop manager may
		// still edit every other field here; for them the stored value
		// simply stays put, rather than the whole save failing on a control
		// they were never shown.
		$active  = current_user_can( Plugin::CAPABILITY_ACCOUNT )
			? isset( $_POST['inv_active'] )
			: InvoiceSettings::active();
		$xrech   = isset( $_POST['inv_xrechnung'] );
		$attach  = isset( $_POST['inv_attach_email'] );
		$vat_fld = isset( $_POST['inv_vat_checkout_field'] );
		// Paket 4 (LGP-0287-004, [835]): der Verzicht auf die Differenzbesteuerung, ausdruecklich.
		$verzicht = isset( $_POST['inv_differenz_verzicht'] );
		// Bestellungen aus der WooCommerce-Schnittstelle ohne Rechnung von selbst - fuer eingespielte Altbestellungen.
		$schnittstelle = isset( $_POST['inv_schnittstelle'] );
		// Weitere Zahlarten, die nach der Rechnung zahlen - nur Kennungen.
		$offen   = \Saldofest\Invoice\InvoiceSettings::offene_zahlarten(
			isset( $_POST['inv_offene_zahlarten'] ) && is_array( $_POST['inv_offene_zahlarten'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['inv_offene_zahlarten'] ) )
				: array()
		);
		$small   = isset( $_POST['inv_small_business'] );
		$ist     = isset( $_POST['inv_ist_versteuerung'] );
		$reset   = isset( $_POST['inv_reset_yearly'] );
		$eu_zero = isset( $_POST['eu_b2b_zero_rate'] ) ? sanitize_key( wp_unslash( $_POST['eu_b2b_zero_rate'] ) ) : 'auto';
		// Paket 4 (LGP-6007-032): wofuer ein Nullsatz im Inland steht - `NullsatzFeld::lesen()` entschaerft jedes Feld.
		list( $nullsatz, $nullsatz_fehler ) = NullsatzFeld::lesen(
			isset( $_POST['inv_nullsatz'] ) && is_array( $_POST['inv_nullsatz'] )
				? array( 'inv_nullsatz' => map_deep( wp_unslash( $_POST['inv_nullsatz'] ), 'sanitize_text_field' ) )
				: array()
		);

		// Befund I-1: collect, keep the submission, never save half of it.
		$values = array(
			'inv_active'               => $active,
			'inv_company'              => $field( 'inv_company' ),
			'inv_street'               => $field( 'inv_street' ),
			'inv_postcode'             => $field( 'inv_postcode' ),
			'inv_city'                 => $field( 'inv_city' ),
			// Befund B-31: die fuenf Angaben, die nach der Aktivierung auf
			// keinem Bildschirm mehr standen.
			'inv_country'              => $field( 'inv_country' ),
			'inv_bic'                  => $field( 'inv_bic' ),
			'inv_account_holder'       => $field( 'inv_account_holder' ),
			'inv_payment_terms_text'   => $field( 'inv_payment_terms_text' ),
			'inv_footer_text'          => $field( 'inv_footer_text' ),
			'inv_vat_id'               => $field( 'inv_vat_id' ),
			'inv_tax_number'           => $field( 'inv_tax_number' ),
			'inv_small_business'       => $small,
			'inv_ist_versteuerung'     => $ist,
			'inv_reset_yearly'         => $reset,
			// Befund I-1, hier fuer den neuen Stichtag: Was die Haendlerin
			// getippt hat, ueberlebt einen Formularfehler an anderer Stelle.
			'inv_small_business_since' => $field( 'inv_small_business_since' ),
			// Paket 3 (LGP-0425-002, [805]): „Regelbesteuerung ab“ - ebenso.
			'inv_small_business_until' => $field( 'inv_small_business_until' ),
			'inv_iban'                 => $field( 'inv_iban' ),
			'inv_email'                => $field( 'inv_email' ),
			'inv_phone'                => $field( 'inv_phone' ),
			'inv_contact_name'         => $field( 'inv_contact_name' ),
			'inv_pattern'              => $pattern,
			'inv_next'                 => '' !== $field( 'inv_next' ) ? $field( 'inv_next' ) : '',
			'inv_next_ausgang'         => $field( 'inv_next_ausgang' ),
			'inv_trigger'              => $trigger,
			'inv_xrechnung'            => $xrech,
			'inv_attach_email'         => $attach,
			'inv_vat_checkout_field'   => $vat_fld,
			'eu_b2b_zero_rate'         => $eu_zero,
			'nullsatz'                 => $nullsatz,
			'inv_differenz_verzicht'   => $verzicht,
			'inv_offene_zahlarten'     => $offen,
			'inv_schnittstelle'        => $schnittstelle,
		);
		// Paket 4 (LGP-6007-032): eine Befreiung ohne Grund ist ein Formularfehler wie jeder andere.
		$errors = $nullsatz_fehler;

		// Paket 4 (LGP-0418-008): mit der gewaehlten Regel fuer den Jahreswechsel - `{JJJJ}` ist nur Pflicht, wenn der
		// Zaehler jedes Jahr neu beginnt.
		$pattern_error = Numbering::validate_pattern( $pattern, $reset );
		if ( null !== $pattern_error ) {
			$errors['inv_pattern'] = $pattern_error;
		}
		if ( null !== $next_fehler ) {
			$errors['inv_next'] = $next_fehler;
		}
		// A5-4: same rule as assistant step 3 - the counter never moves
		// backwards. An empty field means "leave it alone".
		$number_finding = 0 === $next ? null : FieldRules::start_number( $next, Numbering::highest_drawn( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) ) );
		if ( null !== $number_finding ) {
			$errors['inv_next'] = WizardActions::message_for( $number_finding );
		}
		// Paket 4 (LGP-2307-002): Hat seit dem Oeffnen ein neues Jahr begonnen, meint die Zahl im Feld das alte.
		if ( 0 !== $next && '' !== $ausgang[1] && ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )->format( 'Y' ) !== $ausgang[1] ) {
			$errors['inv_next'] = __( 'Seit Sie diese Seite geöffnet haben, hat ein neues Jahr begonnen, und der Zähler steht jetzt anders. Laden Sie die Seite neu und tragen Sie die Nummer dann ein.', 'saldofest' );
		}
		// The same guard the assistant has (BR-DE-2/5/6/7): without contact
		// data an XRechnung fails the official rules, and this page used to
		// let the switch through without even showing the fields.
		// Paket 4 (LGP-0416-019): geprueft und gespeichert wird dieselbe Form - nicht der Rohtext hier und das Ergebnis
		// von `sanitize_email()` dort.
		list( $email, $email_fehler ) = Rechnungsfelder::rechnungs_email( $field( 'inv_email' ) );
		if ( null !== $email_fehler ) {
			$errors['inv_email'] = $email_fehler;
		}
		if ( $xrech && null === $email_fehler && ( null === $email || '' === $field( 'inv_phone' ) ) ) {
			$errors['inv_xrechnung'] = __( 'Für XRechnung verlangen die amtlichen Prüfregeln eine Rechnungs-E-Mail-Adresse und eine Telefonnummer. Tragen Sie beide oben ein.', 'saldofest' );
		}
		// Paragraph 14 UStG, the same rule assistant step 2 enforces. This
		// page could empty both fields, and every invoice issued afterwards
		// was missing a mandatory statement. Only while the module issues:
		// a shop that has it switched off is not writing invoices.
		$tax_finding = FieldRules::tax_identification( $field( 'inv_vat_id' ), $field( 'inv_tax_number' ) );
		if ( $active && null !== $tax_finding ) {
			$errors['inv_vat_id'] = WizardActions::message_for( $tax_finding );
		}
		// Paket 4 (LGP-1007-019): Firmenname, Strasse, PLZ und Ort verlangt die Pruefung vor jeder Nummer. Leer gespeichert
		// hiess das „Gespeichert.“ - und ab der naechsten bezahlten Bestellung keine Rechnung mehr. Dieselbe Bedingung wie
		// darueber: nur, solange das Modul ausstellt.
		if ( $active ) {
			$errors += Rechnungsfelder::anschrift_fehlt( $values, 'inv_' );
		}
		// A5-8: Und was drinsteht, muss eine Kennung sein. Beides zaehlt
		// auch bei abgeschaltetem Modul nicht - eine falsche IBAN in den
		// Einstellungen wird zur falschen IBAN auf der ersten Rechnung.
		$vat_finding = FieldRules::vat_identification( $field( 'inv_vat_id' ) );
		if ( null !== $vat_finding ) {
			$errors['inv_vat_id'] = WizardActions::message_for( $vat_finding );
		}
		// Paket 3 (LGP-0222-003): und die Steuernummer muss eine sein.
		$steuernummer = FieldRules::tax_number_form( $field( 'inv_tax_number' ) );
		if ( null !== $steuernummer ) {
			$errors['inv_tax_number'] = WizardActions::message_for( $steuernummer );
		}
		$iban_finding = FieldRules::iban( $field( 'inv_iban' ) );
		if ( null !== $iban_finding ) {
			$errors['inv_iban'] = WizardActions::message_for( $iban_finding );
		}
		// Paket 4 (LGP-0232-022): `iso_date()` versprach, ein ungueltiges Datum „abzuweisen“, und gab still null zurueck -
		// gespeichert wurde „kein Stichtag“, und die Kleinunternehmerregel galt „seit jeher“, genau der Zustand, den A5-18
		// abgestellt hat. Jetzt ist es ein Feldfehler.
		foreach ( array( 'inv_small_business_since', 'inv_small_business_until' ) as $stichtag ) {
			$fehler = self::stichtag_fehler( $field( $stichtag ) );
			if ( null !== $fehler ) {
				$errors[ $stichtag ] = $fehler;
			}
		}

		// Paket 4 (LGP-0295-010, LGP-0326-005): das Logo - neu hochgeladen, entfernt oder wie es war. Zuletzt, damit ein
		// Bild nur dann aufbereitet wird, wenn das Formular sonst gespeichert wird.
		// Gelesen wird hier, nach der Marke oben: jeder Teil der hochgeladenen Datei fuer sich - Fehlercode und Groesse als
		// Zahl, der Name gesaeubert, die temporaere Datei nur, wenn PHP sie selbst angelegt hat (`is_uploaded_file()` in
		// `logo_aus_formular()`).
		$hochgeladen = array();
		if ( isset( $_FILES['inv_logo'] ) && is_array( $_FILES['inv_logo'] ) ) {
			$hochgeladen = array(
				'error'    => isset( $_FILES['inv_logo']['error'] ) ? (int) $_FILES['inv_logo']['error'] : UPLOAD_ERR_NO_FILE,
				'size'     => isset( $_FILES['inv_logo']['size'] ) ? (int) $_FILES['inv_logo']['size'] : 0,
				'tmp_name' => isset( $_FILES['inv_logo']['tmp_name'] ) ? sanitize_text_field( $_FILES['inv_logo']['tmp_name'] ) : '',
				'name'     => isset( $_FILES['inv_logo']['name'] ) ? sanitize_file_name( $_FILES['inv_logo']['name'] ) : '',
			);
		}
		list( $logo, $logo_fehler ) = self::logo_aus_formular( $hochgeladen, isset( $_POST['inv_logo_entfernen'] ), array() === $errors );
		if ( null !== $logo_fehler ) {
			$errors['inv_logo'] = $logo_fehler;
		}

		if ( array() !== $errors ) {
			self::einstellungen_abgelehnt( $values, $errors );
		}

		/**
		 * Befund C9b-3: der Rueckgabewert wurde verworfen, und die Seite
		 * meldete "Gespeichert." - auch wenn der Zaehler die Nummer gar nicht
		 * angenommen hatte. Die Vorpruefung oben (`FieldRules::start_number`)
		 * laeuft ohne Sperre und deckt den technischen Zweig ueberhaupt nicht
		 * ab: ein Sperrablauf, ein Deadlock oder ein fehlendes Recht beim
		 * Speichern hiess ebenfalls "Gespeichert.".
		 */
		if ( 0 !== $next ) {
			$outcome = Numbering::set_next( $next, new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) );
			if ( 'ok' !== $outcome ) {
				// Paket 4 (Durchsicht, [836]): Ein eben aufbereitetes Logo gehoert zu einem Speichern, das nicht stattfindet -
				// es lag sonst ohne Verweis in der Ablage, und der Haendler laedt es ohnehin noch einmal hoch.
				if ( null !== $logo && '' !== $logo ) {
					\Saldofest\Invoice\Logo::verwerfen( $logo );
				}
				$errors['inv_next'] = self::numbering_message( $outcome );
				self::einstellungen_abgelehnt( $values, $errors );
			}
			// Paket 4 (LGP-0418-011): Ein gewollter Sprung ist erlaubt (UStAE 14.5 Abs. 10), muss sich aber spaeter einem
			// Pruefer erklaeren lassen - die einzige Stelle, die ihn kennt, hielt ihn bisher nirgends fest. Jetzt steht er
			// mit Zeitpunkt und Benutzer im Ereignisprotokoll (die Werte selbst, wie bei jeder Einstellung, nicht).
			Log::info( 'invoice_settings_changed', 'The invoice counter was moved by hand.', array( 'changed' => array( 'numbering.next' ) ) );
		}
		InvoiceSettings::update(
			array(
				'active'        => $active,
				'issuer'        => array(
					'company'              => $field( 'inv_company' ),
					'street'               => $field( 'inv_street' ),
					'postcode'             => $field( 'inv_postcode' ),
					'city'                 => $field( 'inv_city' ),
					// Paket 4 (LGP-6017-010): Saldofest stellt Rechnungen fuer Unternehmen mit Sitz in Deutschland aus - das Land
					// ist kein Feld mehr, sondern steht fest (`InvoiceAssistant::land_row()`).
					'country'              => 'DE',
					'bic'                  => '' !== $field( 'inv_bic' ) ? $field( 'inv_bic' ) : null,
					'account_holder'       => '' !== $field( 'inv_account_holder' ) ? $field( 'inv_account_holder' ) : null,
					// Und auch hier wortgleich mit dem Assistenten: Ein
					// leeres Feld heisst nicht „kein Zahlungssatz", sondern
					// „der uebliche" - sonst verschwaende ein Speichern auf
					// dieser Seite den Satz von jeder weiteren Rechnung.
					'payment_terms_text'   => '' !== $field( 'inv_payment_terms_text' ) ? $field( 'inv_payment_terms_text' ) : InvoiceSettings::ZAHLUNGSSATZ,
					'footer_text'          => '' !== $field( 'inv_footer_text' ) ? $field( 'inv_footer_text' ) : null,
					// Paket 4 (LGP-0416-020): gespeichert wird die gepruefte Form, nicht der Rohtext.
					'vat_id'               => Rechnungsfelder::kennung( $field( 'inv_vat_id' ) ),
					'tax_number'           => '' !== $field( 'inv_tax_number' ) ? $field( 'inv_tax_number' ) : null,
					'small_business'       => $small,
					'ist_versteuerung'     => $ist,
					'small_business_since' => self::iso_date( $field( 'inv_small_business_since' ) ),
					'small_business_until' => self::iso_date( $field( 'inv_small_business_until' ) ),
					'iban'                 => Rechnungsfelder::kennung( $field( 'inv_iban' ) ),
					'email'                => $email,
					'phone'                => '' !== $field( 'inv_phone' ) ? $field( 'inv_phone' ) : null,
					'contact_name'         => '' !== $field( 'inv_contact_name' ) ? $field( 'inv_contact_name' ) : null,
					'logo'                 => $logo ?? (string) ( InvoiceSettings::all()['issuer']['logo'] ?? '' ),
				),
				'numbering'     => array(
					'pattern'      => $pattern,
					'reset_yearly' => $reset,
				),
				'issue_trigger' => in_array( $trigger, array( 'on_payment', 'on_completed', 'manual' ), true ) ? $trigger : 'on_payment',
				'format'        => array(
					'xrechnung_for_public_buyers' => $xrech,
					'eu_b2b_zero_rate'            => self::eu_zero_rate( $eu_zero ),
					'vat_checkout_field'          => $vat_fld,
					'nullsatz'                    => $nullsatz,
					'differenz_verzicht'          => $verzicht,
					'offene_zahlarten'            => $offen,
					'schnittstelle_ohne_rechnung' => $schnittstelle,
				),
				'delivery'      => array( 'attach_to_order_email' => $attach ),
			)
		);
		// Saved: the draft of this form is history. The confirmation travels as a one-time message, so a reload or
		// a bookmarked address cannot show it again.
		FormState::forget( 'inv-settings' );
		Flash::set( 'erechnung', __( 'Gespeichert. Wirkt auf künftige Rechnungen; ausgestellte Rechnungen bleiben unverändert.', 'saldofest' ) );
		wp_safe_redirect( InvoiceTab::angaben_url( '', array( 'sf_ergebnis' => 'ok' ) ) );
		exit;
	}

	/**
	 * Das Logo aus dem Formular (Paket 4, LGP-0295-010): ein neues Bild, „entfernen“, oder nichts davon.
	 *
	 * Ein neues Bild wird nur verarbeitet, wenn das uebrige Formular gespeichert wird - sonst laege eine Kopie in der
	 * Ablage, die keine Einstellung nennt, und der Haendler erfuehre nicht, dass er die Datei noch einmal waehlen muss.
	 *
	 * @param array{error?: int, size?: int, tmp_name?: string, name?: string} $datei            Die Teile der hochgeladenen Datei, wie `settings_save()` sie las.
	 * @param bool                                                             $entfernen        Ob „Logo entfernen“ angehakt war.
	 * @param bool                                                             $sonst_fehlerfrei Ob das uebrige Formular gespeichert wird.
	 * @return array{0: string|null, 1: string|null} Der neue Weg ('' = entfernt, null = wie bisher) und ein Feldfehler.
	 */
	private static function logo_aus_formular( array $datei, bool $entfernen, bool $sonst_fehlerfrei ): array {
		$status = (int) ( $datei['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_NO_FILE === $status ) {
			return array( $entfernen ? '' : null, null );
		}
		if ( ! $sonst_fehlerfrei ) {
			return array( null, __( 'Das Logo wurde noch nicht übernommen, weil im Formular etwas zu korrigieren ist. Wählen Sie die Datei danach bitte noch einmal.', 'saldofest' ) );
		}
		if ( UPLOAD_ERR_OK !== $status || (int) ( $datei['size'] ?? 0 ) > \Saldofest\Invoice\Logo::MAX_BYTES ) {
			return array(
				null,
				sprintf(
					/* translators: %s: size limit in megabytes */
					__( 'Das Logo kam nicht an: Die Datei ist zu groß, oder die Übertragung brach ab. Erlaubt sind bis zu %s MB.', 'saldofest' ),
					\Saldofest\Format::count( (int) ( \Saldofest\Invoice\Logo::MAX_BYTES / 1048576 ) )
				),
			);
		}
		$tmp = (string) ( $datei['tmp_name'] ?? '' );
		if ( '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return array( null, __( 'Das Logo kam nicht an. Wählen Sie die Datei bitte noch einmal.', 'saldofest' ) );
		}
		// Die Art aus dem Inhalt, nicht aus dem Namen: `wp_check_filetype_and_ext()` liest das Bild selbst.
		$art = wp_check_filetype_and_ext(
			$tmp,
			sanitize_file_name( (string) ( $datei['name'] ?? '' ) ),
			array(
				'png'      => 'image/png',
				'jpg|jpeg' => 'image/jpeg',
				'gif'      => 'image/gif',
				'webp'     => 'image/webp',
			)
		);
		return \Saldofest\Invoice\Logo::aufbereiten( $tmp, (string) ( $art['type'] ?? '' ) );
	}

	/**
	 * Der Stand der Rechnungsangaben, die das Formular zeigt und speichert - ein Abdruck.
	 *
	 * Gezaehlt wird, was das Formular schreibt: der Schalter, die Angaben des Ausstellers, Muster und Jahreswechsel des
	 * Nummernkreises, der Ausloeser, das Format und die Zustellung. Die Zahl des Zaehlers (`numbering.next`) und die
	 * Entscheidung ueber ein fremdes Rechnungs-Plugin (`conflict_ack`) zaehlen nicht - sonst entwertete jede Rechnung, die
	 * waehrenddessen ausgestellt wird, die offene Seite.
	 *
	 * @param array<string, mixed> $angaben `InvoiceSettings::all()`.
	 */
	public static function stand_der_angaben( array $angaben ): string {
		$numbering = (array) ( $angaben['numbering'] ?? array() );
		$werte     = array(
			'active'        => $angaben['active'] ?? null,
			'issuer'        => $angaben['issuer'] ?? null,
			'pattern'       => $numbering['pattern'] ?? null,
			'reset_yearly'  => $numbering['reset_yearly'] ?? null,
			'issue_trigger' => $angaben['issue_trigger'] ?? null,
			'format'        => $angaben['format'] ?? null,
			'delivery'      => $angaben['delivery'] ?? null,
		);
		return substr( hash( 'sha256', (string) wp_json_encode( $werte ) ), 0, 16 );
	}

	/**
	 * Der Satz zu Rechnungsangaben, die ein anderes Speichern ueberholt hat.
	 */
	public static function angaben_geaendert_satz(): string {
		return __( 'Die Rechnungsangaben wurden inzwischen geändert — in einem anderen Fenster oder von einem anderen Verwalter. Gespeichert wurde nichts, damit diese Änderung nicht verloren geht. Die Seite zeigt jetzt den aktuellen Stand; tragen Sie Ihre Änderung dort erneut ein.', 'saldofest' );
	}

	/**
	 * Zurueck zum Formular der Rechnungsangaben, mit dem Entwurf und einem Satz oben.
	 *
	 * Die Adresse ist die des Unterreiters samt Sprungmarke am Formular: Die Zusammenfassung der Befunde ist ein
	 * `notice … inline`, den WordPress nicht nach oben hebt, und ohne den Sprung saehe der Haendler nur den Kopf der
	 * Seite - ohne Erfolg und ohne Fehler - und hielte eine vertippte IBAN fuer gespeichert. Der Satz oben zeigt
	 * dorthin, wo die Felder stehen.
	 *
	 * Der Entwurf traegt den Stand der Rechnungsangaben, zu dem er gehoert (`stand_der_angaben()`).
	 *
	 * @param array<string, mixed>  $values  Die Eingaben.
	 * @param array<string, string> $errors  Die Befunde.
	 * @param bool                  $ueberholt Die Seite war von einem anderen Speichern ueberholt - nichts von ihr kommt zurueck.
	 */
	private static function einstellungen_abgelehnt( array $values, array $errors, bool $ueberholt = false ): void {
		FormState::remember( 'inv-settings', $values, $errors, self::stand_der_angaben( InvoiceSettings::all() ) );
		Flash::set(
			'erechnung',
			$ueberholt
				? __( 'Nicht gespeichert: Die Rechnungsangaben wurden inzwischen geändert. Unten steht der aktuelle Stand.', 'saldofest' )
				: __( 'Nicht gespeichert: In Ihren Rechnungsangaben ist etwas zu korrigieren. Ihre Eingaben stehen unten unverändert.', 'saldofest' )
		);
		wp_safe_redirect(
			InvoiceTab::angaben_url(
				'',
				array(
					'sf_inv_invalid' => '1',
					'sf_ergebnis'    => 'fehler',
				)
			)
		);
		exit;
	}

	/**
	 * Was der Nummernkreis gesagt hat, in einem Satz (Befund C9b-3).
	 *
	 * Zwei sehr verschiedene Ablehnungen, und bis hierher sagte die Seite zu
	 * beiden "Gespeichert.". Der Satz zur zu niedrigen Zahl ist der, den
	 * `FieldRules::START_NUMBER_TOO_LOW` ohnehin traegt - eine zweite Fassung
	 * daneben waere die naechste Quelle von Drift.
	 *
	 * @param string $outcome Rueckgabe von `Numbering::set_next()`.
	 * @return string Der Satz fuer das Feld.
	 */
	private static function numbering_message( string $outcome ): string {
		if ( 'too_low' === $outcome ) {
			return WizardActions::message_for(
				array(
					'key'    => FieldRules::START_NUMBER_TOO_LOW,
					'params' => array(
						'highest' => Numbering::highest_drawn( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) ),
					),
				)
			);
		}
		return __( 'Die Startnummer konnte gerade nicht gesetzt werden — ein anderer Vorgang hat den Nummernkreis in diesem Moment benutzt. Es wurde nichts geändert. Bitte versuchen Sie es gleich noch einmal.', 'saldofest' );
	}

	/**
	 * Assistant step submit (steps 1-3; step 3 also builds the sample).
	 *
	 * Befund I-1: validate first and COLLECT, then apply. A rejected step
	 * keeps its fifteen master-data fields instead of discarding them.
	 */
	public static function assistant_save(): void {
		$step = isset( $_POST['step'] ) ? absint( $_POST['step'] ) : 0;
		check_admin_referer( 'saldofest_inv_assistant_' . $step );
		self::require_capability();

		// Only the fields of the assistant are read, each by its name, unslashed and sanitised as text.
		$post = array();
		foreach ( self::ASSISTENT_FELDER as $feld ) {
			if ( isset( $_POST[ $feld ] ) ) {
				$post[ $feld ] = map_deep( wp_unslash( $_POST[ $feld ] ), 'sanitize_text_field' );
			}
		}

		$values   = array();
		$errors   = array();
		$conflict = null;
		$angaben  = null;
		$issuing  = null;

		switch ( $step ) {
			case 1:
				$conflict = self::read_step_1( $post, $values, $errors );
				break;
			case 2:
				$angaben = self::read_step_2( $post, $values, $errors );
				break;
			case 3:
				$issuing = self::read_step_3( $post, $values, $errors );
				break;
		}

		// Paket 4 (LGP-5150-008): „Zurueck“ und die Leiste schicken das Formular mit einem Ziel davor. Dann bleibt das
		// Getippte als Entwurf liegen - ungeprueft, ungespeichert: Wer zurueckblaettert, will nachsehen, nicht fertig sein.
		$ziel = isset( $_POST['sf_ziel'] ) ? max( 1, min( 3, absint( $_POST['sf_ziel'] ) ) ) : $step + 1;
		if ( $ziel < $step ) {
			FormState::remember( 'inv-assistant-' . $step, $values, array() );
			wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_step' => $ziel ) ) );
			exit;
		}

		if ( array() !== $errors ) {
			FormState::remember( 'inv-assistant-' . $step, $values, $errors );
			wp_safe_redirect(
				AdminPage::url(
					'erechnung',
					array(
						'sf_step'    => $step,
						'sf_invalid' => '1',
					)
				)
			);
			exit;
		}

		if ( null !== $conflict ) {
			self::apply_step_1( $conflict );
		}
		if ( null !== $angaben ) {
			InvoiceSettings::update( $angaben );

			/*
			 * BEFUND P-3-012: Wird Schritt 1 uebersprungen, weil es nichts zu
			 * entscheiden gibt, wird die Zustaendigkeit hier festgehalten -
			 * `SettingsPage` fragt danach (`conflict_ack.decision`), und ohne
			 * den Eintrag saehe sie eine offene Entscheidung, die es nie gab.
			 * Abgeleitet wird sie aus `ConflictDetection`, nicht aus einem
			 * versteckten Formularfeld: Was der Server selbst wissen kann,
			 * laesst er sich nicht zuschicken.
			 */
			// Paket 4 (LGP-0232-015): nicht nur, wenn noch nichts entschieden ist. Wer sich frueher fuer sein altes Plugin
			// entschieden, es dann abgeschaltet und die Einrichtung neu gestartet hat, behielt „foreign_plugin“ mit dem
			// alten Datum - und nach einem spaeteren Ausschalten behauptete der Reiter, Germanized stelle die Rechnungen aus.
			$entschieden = InvoiceSettings::all()['conflict_ack']['decision'] ?? null;
			if ( 'saldofest' !== $entschieden && array() === \Saldofest\Invoice\ConflictDetection::detect() ) {
				self::apply_step_1(
					array(
						'decision' => 'saldofest',
						'plugins'  => array(),
					)
				);
			}
		}
		if ( null !== $issuing ) {
			/**
			 * Befund C9b-3: hier stand die Option zuerst und der Zaehler
			 * danach, mit verworfener Antwort. Der Assistent zeigte deshalb
			 * eine Nummer, die der Zaehler abgelehnt hatte, und baute eine
			 * Musterrechnung dazu. Jetzt entscheidet der Zaehler, und was er
			 * nicht annimmt, wird nirgends angezeigt.
			 */
			$outcome = Numbering::set_next(
				(int) $issuing['numbering']['next'],
				new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) )
			);
			if ( 'ok' !== $outcome ) {
				$errors['next'] = self::numbering_message( $outcome );
				FormState::remember( 'inv-assistant-3', $values, $errors );
				wp_safe_redirect(
					AdminPage::url(
						'erechnung',
						array(
							'sf_step'    => 3,
							'sf_invalid' => '1',
						)
					)
				);
				exit;
			}
			self::apply_step_3( $issuing );
			return; // apply_step_3 redirects itself (sample outcome).
		}

		// Paket 4 (LGP-6011-019): `FormState` verspricht, den Entwurf zu verwerfen, sobald dasselbe Formular gespeichert
		// ist - gerufen hat das hier niemand, und eine Rueckkehr zeigte bis zu 15 Minuten lang die alten Werte.
		FormState::forget( 'inv-assistant-' . $step );
		update_option( InvoiceAssistant::STEP_OPTION, $step + 1, false );
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_step' => $step + 1 ) ) );
		exit;
	}

	/**
	 * Die Einrichtung abbrechen (Paket 4, LGP-0232-026).
	 *
	 * Geloescht werden der Fortschritt, die Entwuerfe und das Ergebnis der Testrechnung; auf Wunsch auch die bis dahin
	 * gespeicherten Rechnungsangaben - aber nur, solange keine Rechnung ausgestellt ist: Danach gehoeren sie zu Belegen.
	 */
	public static function assistant_cancel(): void {
		check_admin_referer( 'saldofest_inv_assistant_cancel' );
		self::require_capability();
		delete_option( InvoiceAssistant::STEP_OPTION );
		foreach ( array( 1, 2, 3 ) as $schritt ) {
			FormState::forget( 'inv-assistant-' . $schritt );
		}
		Testrechnung::vergiss();
		$verwerfen = isset( $_POST['sf_angaben_verwerfen'] ) && ! InvoicesRepo::gibt_es_welche();
		if ( $verwerfen ) {
			// Paket 4 (LGP-0232-026): auch die Zaehlerzeile, die Schritt 3 angelegt hat - unter der Sperre der Ziehung
			// nachgesehen, dass keine Rechnung im Archiv steht.
			\Saldofest\Invoice\Numbering::zaehler_verwerfen();
			$werk = InvoiceSettings::defaults();
			InvoiceSettings::update(
				array(
					'issuer'       => $werk['issuer'],
					'format'       => $werk['format'],
					'conflict_ack' => $werk['conflict_ack'],
				)
			);
		}
		Flash::set(
			'erechnung',
			$verwerfen
				? __( 'Die Einrichtung ist abgebrochen, und die bisher gespeicherten Rechnungsangaben sind verworfen. Saldofest stellt keine Rechnungen aus.', 'saldofest' )
				: __( 'Die Einrichtung ist abgebrochen. Saldofest stellt keine Rechnungen aus; Ihre bisher gespeicherten Rechnungsangaben bleiben für den nächsten Versuch erhalten.', 'saldofest' )
		);
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'ok' ) ) );
		exit;
	}

	/**
	 * Step 1: conflict decision (the only defaultless choice).
	 *
	 * Paket 4 (LGP-0232-003): ueber ALLE erkannten Plugins, und abgeleitet aus `ConflictDetection` statt aus einem
	 * versteckten Feld - was der Server selbst wissen kann, laesst er sich nicht zuschicken. Jedes Plugin braucht seinen
	 * Haken, wenn Saldofest uebernimmt.
	 *
	 * @param array<string, mixed>  $post   The fields the handler read (`ASSISTENT_FELDER`), unslashed and sanitised as text.
	 * @param array<string, mixed>  $values Redisplay values, extended in place.
	 * @param array<string, string> $errors Findings, extended in place.
	 * @return array{decision: string, plugins: list<string>}|null
	 */
	private static function read_step_1( array $post, array &$values, array &$errors ): ?array {
		$decision   = sanitize_key( $post['conflict_decision'] ?? '' );
		$found      = \Saldofest\Invoice\ConflictDetection::detect();
		$bestaetigt = array();
		foreach ( (array) ( $post['conflict_confirmed'] ?? array() ) as $dir ) {
			$bestaetigt[] = sanitize_text_field( (string) $dir );
		}

		$values['conflict_decision']  = $decision;
		$values['conflict_confirmed'] = $bestaetigt;

		if ( array() !== $found && '' === $decision ) {
			$errors['conflict_decision'] = __( 'Bitte wählen Sie, wer künftig die Rechnungen ausstellt.', 'saldofest' );
		}
		$offen = array_diff_key( $found, array_flip( $bestaetigt ) );
		if ( 'saldofest' === $decision && array() !== $offen ) {
			$errors['conflict_confirmed'] = sprintf(
				/* translators: %s: plugin display name(s) */
				__( 'Bitte deaktivieren Sie zuerst die Rechnungsstellung in %s und bestätigen Sie es hier — sonst stellen zwei Systeme Rechnungen zu denselben Bestellungen aus.', 'saldofest' ),
				\Saldofest\Format::enumerate( array_values( $offen ) )
			);
		}
		if ( array() !== $errors ) {
			return null;
		}
		return array(
			'decision' => 'foreign_plugin' === $decision ? 'foreign_plugin' : 'saldofest',
			'plugins'  => array_map( 'strval', array_keys( $found ) ),
		);
	}

	/**
	 * Record the conflict decision; a foreign plugin ends the assistant.
	 *
	 * @param array{decision: string, plugins: list<string>} $conflict Validated choice.
	 */
	private static function apply_step_1( array $conflict ): void {
		InvoiceSettings::update(
			array(
				'conflict_ack' => array(
					// Das erste bleibt im alten Feld - der taegliche Abgleich (`ConflictDetection::daily_check()`) liest es.
					'detected_plugin'  => $conflict['plugins'][0] ?? null,
					// Paket 4 (LGP-0232-003): und alle, ueber die entschieden wurde.
					'detected_plugins' => $conflict['plugins'],
					'decision'         => $conflict['decision'],
					'decided_at'       => gmdate( 'c' ),
				),
			)
		);
		FormState::forget( 'inv-assistant-1' );
		if ( 'foreign_plugin' === $conflict['decision'] ) {
			// The module stays inactive; the assistant ends with a
			// confirmation (Blaupause 3.16 step 1).
			delete_option( InvoiceAssistant::STEP_OPTION );
			// Paket 4 (LGP-0232-024): Die Bestaetigung ist eine einmalige Meldung, kein Adressparameter - sonst steht sie
			// nach jedem Neuladen wieder da, auch ueber einer spaeter freigeschalteten Rechnungsliste.
			Flash::set( 'erechnung', __( 'Verstanden — Ihr bisheriges Rechnungs-Plugin bleibt zuständig.', 'saldofest' ) );
			wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'ok' ) ) );
			exit;
		}
	}

	/**
	 * Step 2: issuer master data (paragraph 14 UStG).
	 *
	 * @param array<string, mixed>  $post   The fields the handler read (`ASSISTENT_FELDER`), unslashed and sanitised as text.
	 * @param array<string, mixed>  $values Redisplay values, extended in place.
	 * @param array<string, string> $errors Findings, extended in place.
	 * @return array<string, mixed>|null
	 */
	private static function read_step_2( array $post, array &$values, array &$errors ): ?array {
		$field  = static fn( string $key ): string => isset( $post[ $key ] ) ? trim( sanitize_text_field( $post[ $key ] ) ) : '';
		$issuer = array(
			'company'            => $field( 'company' ),
			'street'             => $field( 'street' ),
			'postcode'           => $field( 'postcode' ),
			'city'               => $field( 'city' ),
			// Paket 4 (LGP-6017-010): Saldofest stellt Rechnungen fuer Unternehmen mit Sitz in Deutschland aus.
			'country'            => 'DE',
			// Paket 4 (LGP-0416-020): die gepruefte Form, nicht der Rohtext - sonst steht „de123456789“ in BT-31.
			'vat_id'             => Rechnungsfelder::kennung( $field( 'vat_id' ) ),
			'tax_number'         => '' !== $field( 'tax_number' ) ? $field( 'tax_number' ) : null,
			'small_business'     => isset( $post['small_business'] ),
			// Paket 4 (LGP-4103-002): die Ist-Versteuerung, die ab 2028 auf der Rechnung steht.
			'ist_versteuerung'   => isset( $post['ist_versteuerung'] ),
			'iban'               => Rechnungsfelder::kennung( $field( 'iban' ) ),
			'bic'                => '' !== $field( 'bic' ) ? $field( 'bic' ) : null,
			'account_holder'     => '' !== $field( 'account_holder' ) ? $field( 'account_holder' ) : null,
			'payment_terms_text' => '' !== $field( 'payment_terms_text' ) ? $field( 'payment_terms_text' ) : InvoiceSettings::ZAHLUNGSSATZ,
			'footer_text'        => '' !== $field( 'footer_text' ) ? $field( 'footer_text' ) : null,
			'email'              => Rechnungsfelder::rechnungs_email( $field( 'email' ) )[0],
			'phone'              => '' !== $field( 'phone' ) ? $field( 'phone' ) : null,
			'contact_name'       => '' !== $field( 'contact_name' ) ? $field( 'contact_name' ) : null,
		);

		// Every field goes into the draft under its own form name, so a
		// rejected step 2 comes back complete (Befund I-1).
		foreach ( array( 'company', 'street', 'postcode', 'city', 'country', 'vat_id', 'tax_number', 'iban', 'bic', 'account_holder', 'payment_terms_text', 'footer_text', 'email', 'phone', 'contact_name' ) as $key ) {
			$values[ $key ] = $field( $key );
		}
		$values['small_business']   = isset( $post['small_business'] );
		$values['ist_versteuerung'] = isset( $post['ist_versteuerung'] );

		/*
		 * BEFUND P-3-015: DIE XRECHNUNG-ENTSCHEIDUNG STAND IN SCHRITT 3.
		 *
		 * Schritt 2 nannte an zwei Feldern „Fuer XRechnung Pflicht", und ob
		 * XRechnung ueberhaupt gebraucht wird, entschied ein Haken im
		 * naechsten Schritt. Jetzt steht die Frage bei den Feldern, deren
		 * Pflicht an ihr haengt - und die Pruefung sieht damit, was der
		 * Haendler GERADE getippt hat, statt den gespeicherten Stand von
		 * vorher.
		 */
		$xrech               = isset( $post['xrechnung'] );
		$values['xrechnung'] = $xrech;
		// Paket 4 (LGP-0416-019): die gespeicherte Form ist die gepruefte - eine Adresse, aus der `sanitize_email()` frueher
		// still nichts machte, ist jetzt ein Feldfehler, und die XRechnung-Pflicht sieht denselben Wert.
		$email_fehler = Rechnungsfelder::rechnungs_email( $field( 'email' ) )[1];
		if ( null !== $email_fehler ) {
			$errors['email'] = $email_fehler;
		}
		if ( $xrech && null === $email_fehler && ( null === $issuer['email'] || '' === $field( 'phone' ) ) ) {
			// BR-DE-2/5/6/7: XRechnung requires the seller contact group and
			// an electronic address (DECISIONS 17).
			$errors['xrechnung'] = __( 'Für XRechnung verlangen die amtlichen Prüfregeln eine Rechnungs-E-Mail-Adresse und eine Telefonnummer. Tragen Sie beide unter „Kontakt“ ein — oder nehmen Sie den Haken oben heraus, wenn Sie keine Behördenkunden haben.', 'saldofest' );
		}

		$tax_finding = FieldRules::tax_identification( $field( 'vat_id' ), $field( 'tax_number' ) );
		if ( null !== $tax_finding ) {
			$errors['vat_id'] = WizardActions::message_for( $tax_finding );
		}
		// Paket 4 (LGP-1007-019): dieselben vier Pflichtangaben wie in den Einstellungen - hier zu schweigen und sie bei
		// der Testrechnung zu beanstanden waere die Reihenfolge verkehrt herum.
		$errors += Rechnungsfelder::anschrift_fehlt( $values );
		// A5-8: dieselben beiden Regeln wie im Einstellungsformular. Der
		// Assistent ist fuer die meisten Shops die ERSTE Eingabe dieser
		// Werte - hier zu schweigen und sie spaeter zu beanstanden waere
		// die Reihenfolge verkehrt herum.
		$vat_finding = FieldRules::vat_identification( $field( 'vat_id' ) );
		if ( null !== $vat_finding ) {
			$errors['vat_id'] = WizardActions::message_for( $vat_finding );
		}
		// Paket 3 (LGP-0222-003): dieselbe Regel wie im Einstellungsformular.
		$steuernummer = FieldRules::tax_number_form( $field( 'tax_number' ) );
		if ( null !== $steuernummer ) {
			$errors['tax_number'] = WizardActions::message_for( $steuernummer );
		}
		$iban_finding = FieldRules::iban( $field( 'iban' ) );
		if ( null !== $iban_finding ) {
			$errors['iban'] = WizardActions::message_for( $iban_finding );
		}
		if ( array() !== $errors ) {
			return null;
		}
		return array(
			'issuer' => $issuer,
			'format' => array( 'xrechnung_for_public_buyers' => $xrech ),
		);
	}

	/**
	 * Step 3: numbering, trigger, format and delivery.
	 *
	 * @param array<string, mixed>  $post   The fields the handler read (`ASSISTENT_FELDER`), unslashed and sanitised as text.
	 * @param array<string, mixed>  $values Redisplay values, extended in place.
	 * @param array<string, string> $errors Findings, extended in place.
	 * @return array<string, mixed>|null
	 */
	private static function read_step_3( array $post, array &$values, array &$errors ): ?array {
		$pattern = isset( $post['pattern'] ) ? trim( sanitize_text_field( $post['pattern'] ) ) : '';
		// Paket 4 (LGP-0232-002): „1.001“ startete bei 1 - auch nach der Warnung vor den Nummern des Vorgaengers.
		list( $next, $next_fehler ) = Rechnungsfelder::laufende_nummer( isset( $post['next'] ) ? sanitize_text_field( $post['next'] ) : '1' );
		$next                       = (int) $next;
		$trigger                    = isset( $post['issue_trigger'] ) ? sanitize_key( $post['issue_trigger'] ) : 'on_payment';
		// BEFUND P-3-015: Die XRechnung-Entscheidung faellt seit diesem Befund
		// in Schritt 2, bei den Feldern, deren Pflicht an ihr haengt. Sie wird
		// hier GELESEN und nicht neu entgegengenommen - ein fehlender Haken in
		// diesem Formular haette sonst die Entscheidung des vorigen Schritts
		// still zurueckgenommen.
		$xrech   = true === ( InvoiceSettings::all()['format']['xrechnung_for_public_buyers'] ?? false );
		$attach  = isset( $post['attach_email'] );
		$vat_fld = isset( $post['vat_checkout_field'] );
		$eu_zero = isset( $post['eu_b2b_zero_rate'] ) ? sanitize_key( $post['eu_b2b_zero_rate'] ) : 'auto';

		$reset                        = isset( $post['reset_yearly'] );
		$values['reset_yearly']       = $reset;
		$values['vat_checkout_field'] = $vat_fld;
		$values['pattern']            = $pattern;
		$values['next']               = isset( $post['next'] ) ? sanitize_text_field( $post['next'] ) : '';
		$values['issue_trigger']      = $trigger;
		$values['attach_email']       = $attach;
		$values['eu_b2b_zero_rate']   = $eu_zero;
		// Bestellungen aus der WooCommerce-Schnittstelle ohne Rechnung von selbst - fuer eingespielte Altbestellungen.
		$values['schnittstelle'] = isset( $post['schnittstelle'] );

		// Paket 4 (LGP-0418-008): mit der gewaehlten Regel fuer den Jahreswechsel.
		$pattern_error = Numbering::validate_pattern( $pattern, $reset );
		if ( null !== $pattern_error ) {
			$errors['pattern'] = $pattern_error;
		}
		$number_finding = null === $next_fehler ? FieldRules::start_number( $next, Numbering::highest_drawn( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) ) ) : null;
		if ( null !== $next_fehler ) {
			$errors['next'] = $next_fehler;
		} elseif ( null !== $number_finding ) {
			$errors['next'] = WizardActions::message_for( $number_finding );
		}
		// Befund I-4: highest_drawn() is Saldofest's own counter - zero on a
		// fresh install. Where step 1 found another invoicing plugin, only
		// the merchant knows its numbers, so the check is theirs to make.
		$values['start_number_confirmed'] = isset( $post['start_number_confirmed'] );
		// Paket 4 (LGP-0232-003, LGP-0425-008): dieselbe Liste, die der Schritt zeigt - auch ein abgeschaltetes Plugin.
		$previous = InvoiceAssistant::vorgaenger( InvoiceSettings::all() );
		if ( array() !== $previous && ! isset( $post['start_number_confirmed'] ) ) {
			$errors['start_number_confirmed'] = __( 'Bitte bestätigen Sie, dass die Startnummer über den bereits vergebenen Nummern des anderen Rechnungs-Plugins liegt — eine doppelte Rechnungsnummer lässt sich nachträglich nicht heilen.', 'saldofest' );
		}
		if ( array() !== $errors ) {
			return null;
		}
		return array(
			'numbering'     => array(
				'pattern'      => $pattern,
				'next'         => max( 1, $next ),
				'reset_yearly' => $reset,
			),
			'issue_trigger' => in_array( $trigger, array( 'on_payment', 'on_completed', 'manual' ), true ) ? $trigger : 'on_payment',
			'format'        => array(
				'xrechnung_for_public_buyers' => $xrech,
				'eu_b2b_zero_rate'            => self::eu_zero_rate( $eu_zero ),
				'vat_checkout_field'          => $vat_fld,
				'schnittstelle_ohne_rechnung' => (bool) $values['schnittstelle'],
			),
			'delivery'      => array( 'attach_to_order_email' => $attach ),
		);
	}

	/**
	 * Persist step 3 and build the sample invoice; redirects with the outcome.
	 *
	 * @param array<string, mixed> $patch Validated settings patch.
	 */
	private static function apply_step_3( array $patch ): void {
		// A5-4: the counter row is what draws numbers. Writing only the option
		// meant a changed start number was shown everywhere and used nowhere.
		//
		// C9b-3: der Zaehler wird VOR dieser Stelle gezogen, in
		// `assistant_save` - erst wenn er die Nummer angenommen hat, wird sie
		// gespeichert und angezeigt. Blaupause 5.9.3 nennt die Reihenfolge:
		// pruefen, Nummer ziehen, Dateien schreiben, Datensatz committen.
		InvoiceSettings::update( $patch );
		// Paket 4 (LGP-6011-019): Was gespeichert ist, ist kein Entwurf mehr.
		FormState::forget( 'inv-assistant-3' );
		self::testrechnung_bauen( false );
	}

	/**
	 * Die Testrechnung bauen, ihr Ergebnis festhalten und zu Schritt 3 zurueckkehren (Paket 4, LGP-5056-002,
	 * LGP-0232-005).
	 *
	 * Bis hierher nahm der Assistent `wc_get_orders( status PAID, limit 1 )` - ohne Typ, also auch eine Erstattung, die
	 * an `Issuer::sample( \WC_Order )` im TypeError endete -, legte Ergebnis und PDF 15 Minuten in Transienten und
	 * reichte „bestanden“ als Adressparameter weiter. Ohne bezahlte Bestellung gab es gar keine Pruefung, nur den
	 * Freischalt-Knopf. `Testrechnung` waehlt jetzt eine passende Bestellung, weicht auf aeltere oder auf Beispieldaten
	 * aus und haelt das Ergebnis auf dem Server fest; die Seite liest es dort.
	 *
	 * @param bool $beispiel Ausdruecklich mit Beispieldaten pruefen.
	 */
	private static function testrechnung_bauen( bool $beispiel ): void {
		$ergebnis = Testrechnung::erzeuge( $beispiel );
		Testrechnung::merke( $ergebnis );
		if ( $ergebnis['ok'] ) {
			Testrechnung::merke_pdf( $ergebnis['pdf'] );
		}
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_step' => 3 ) ) . '#sf-testrechnung' );
		exit;
	}

	/**
	 * Die Testrechnung erneut bauen - aus dem Ergebniskasten heraus, ohne Schritt 3 noch einmal abzusenden (Paket 4,
	 * LGP-0232-025, LGP-0416-013), oder ausdruecklich mit Beispieldaten (LGP-5152-015).
	 */
	public static function sample(): void {
		check_admin_referer( 'saldofest_inv_sample' );
		self::require_capability();
		self::testrechnung_bauen( isset( $_POST['sf_beispiel'] ) );
	}

	/**
	 * Das PDF der Testrechnung zeigen - und es neu bauen, wenn es nicht mehr vorliegt (Paket 4, LGP-0416-013,
	 * LGP-6011-018).
	 *
	 * Hier stand `wp_die( 'Die Testrechnung ist abgelaufen. Erzeugen Sie sie erneut.', '', 410 )`: eine weisse Seite ohne
	 * Titel und ohne Weg zurueck, hinter einem Knopf, der unbegrenzt angeboten wurde - und nach der Freischaltung gab es
	 * gar keinen Weg mehr zu einem Muster. Jetzt baut der Knopf das Muster neu, wenn es abgelaufen ist; gelingt das
	 * nicht, sagt die Seite warum und fuehrt zurueck.
	 */
	public static function sample_view(): void {
		check_admin_referer( 'saldofest_inv_sample_view' );
		self::require_capability();
		$encoded = get_transient( Testrechnung::PDF_TRANSIENT . get_current_user_id() );
		if ( ! is_string( $encoded ) || '' === $encoded ) {
			// Paket 4 (Durchsicht, [836]): neu gebaut wird, wie zuletzt gebaut wurde. Hier stand `erzeuge()` ohne den
			// Schalter - ein Muster aus Beispieldaten (Bestellung 0, LGP-5152-015) wurde nach 15 Minuten aus einer echten
			// Bestellung neu gebaut, scheiterte an ihr, und `merke()` ueberschrieb das bestandene Ergebnis: Der Knopf zum
			// Freischalten verschwand.
			$ergebnis = Testrechnung::erzeuge( Testrechnung::mit_beispiel_gebaut( Testrechnung::ergebnis() ) );
			Testrechnung::merke( $ergebnis );
			if ( ! $ergebnis['ok'] ) {
				self::seite( __( 'Die Testrechnung konnte gerade nicht gebildet werden: Die Prüfung hat etwas gefunden. Was zu tun ist, steht im Bereich „E-Rechnung“ über dem Assistenten bzw. unter „Rechnungsangaben“.', 'saldofest' ), __( 'Testrechnung nicht gebildet', 'saldofest' ), 422, InvoiceSettings::active() ? InvoiceTab::angaben_url() : AdminPage::url( 'erechnung', array( 'sf_step' => 3 ) ) . '#sf-testrechnung' );
			}
			Testrechnung::merke_pdf( $ergebnis['pdf'] );
			$encoded = base64_encode( $ergebnis['pdf'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the same binary-safe form as the stored copy.
		}
		$pdf = base64_decode( $encoded, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary-safe transient storage.
		// Befund 6-23: no byte stream of this plugin emptied the output
		// buffers first.
		\Saldofest\Download::begin_stream( 'application/pdf' );
		// A09-09: auch die feste Angabe geht durch die eine Regel - damit
		// keine Kopfzeile dieses Plugins an ihr vorbei entsteht.
		header( 'Content-Disposition: inline; ' . \Saldofest\Download::disposition_params( 'Testrechnung-MUSTER.pdf' ) );
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF stream.
		exit;
	}

	/**
	 * Activation after the successful sample (assistant end).
	 */
	public static function activate(): void {
		check_admin_referer( 'saldofest_inv_activate' );
		// From here on real invoices go to real customers - an account
		// action, not shop work (Befund B-9).
		self::require_account_capability();
		// Paket 4 (LGP-0232-005): Der Docblock versprach „after the successful sample“, geprueft wurde nichts - ein
		// Lesezeichen mit `sf_sample=ok` oder ein Shop ohne bezahlte Bestellung schaltete ungeprueft frei. Jetzt nur mit
		// einer bestandenen Testrechnung zu genau den Angaben, die heute gespeichert sind.
		if ( ! Testrechnung::freigegeben( Testrechnung::ergebnis(), InvoiceSettings::all() ) ) {
			Flash::set(
				'erechnung',
				__( 'Die Rechnungsstellung ist nicht freigeschaltet: Zu Ihren heutigen Rechnungsangaben gibt es keine bestandene Testrechnung. Erzeugen Sie sie unten; danach erscheint der Knopf wieder.', 'saldofest' )
			);
			wp_safe_redirect(
				AdminPage::url(
					'erechnung',
					array(
						'sf_step'     => 3,
						'sf_ergebnis' => 'fehler',
					)
				) . '#sf-testrechnung'
			);
			exit;
		}
		InvoiceSettings::update( array( 'active' => true ) );
		delete_option( InvoiceAssistant::STEP_OPTION );
		Testrechnung::vergiss();
		// Befund R-013: Der folgenreichste Schalter des Plugins leitete ohne
		// ein Wort zurueck. Ab hier gehen echte Rechnungen an echte Kundschaft
		// - das ist der Augenblick, in dem der Haendler eine Bestaetigung
		// braucht und keine stille Seite.
		// Paket 4 (LGP-0232-027): ein Satz je Ausloeser, und was mit den Bestellungen geschieht, die schon da sind.
		Flash::set( 'erechnung', self::freischalt_satz( (string) InvoiceSettings::all()['issue_trigger'] ) );
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'ok' ) ) );
		exit;
	}

	/**
	 * Was die Freischaltung sagt - je Ausloeser (Paket 4, LGP-0232-027). Rein.
	 *
	 * Bis hierher: „Ab der naechsten Bestellung, die den eingestellten Ausloeser erreicht …“ - auch fuer „nur manuell“,
	 * den keine Bestellung je erreicht. Und kein Wort zu den Bestellungen, die schon da sind: Was vor dem Einschalten
	 * angelegt wurde, bekommt keine Rechnung von selbst ([833] 14) - von Hand bleibt sie moeglich.
	 *
	 * @param string $trigger Der eingestellte Ausloeser.
	 */
	public static function freischalt_satz( string $trigger ): string {
		if ( 'manual' === $trigger ) {
			$satz = __( 'Die Rechnungsstellung ist aktiv. Sie stellen Rechnungen von Hand aus: in WooCommerce die Bestellung öffnen und unter „Bestellaktionen“ den Eintrag „Rechnung ausstellen (Saldofest)“ wählen. Dann geht eine echte Rechnung an Ihre Kundschaft.', 'saldofest' );
		} elseif ( 'on_completed' === $trigger ) {
			$satz = __( 'Die Rechnungsstellung ist aktiv. Jede Bestellung, die Sie ab jetzt abschließen, bekommt eine echte Rechnung an Ihre Kundschaft.', 'saldofest' );
		} else {
			$satz = __( 'Die Rechnungsstellung ist aktiv. Jede Bestellung, deren Zahlung ab jetzt eingeht, bekommt eine echte Rechnung an Ihre Kundschaft.', 'saldofest' );
		}
		return $satz . ' ' . __( 'Bestellungen, die vor dem Einschalten angelegt wurden, bekommen keine Rechnung von selbst — braucht eine davon eine, stellen Sie sie über die Bestellaktion „Rechnung ausstellen (Saldofest)“ aus.', 'saldofest' );
	}

	/**
	 * Den Hinweis zur Pause schliessen (Paket 4, LGP-0422-002).
	 */
	public static function pause_vergessen(): void {
		check_admin_referer( 'saldofest_inv_pause_vergessen' );
		self::require_capability();
		\Saldofest\Invoice\Pause::vergessen();
		wp_safe_redirect( AdminPage::url( 'erechnung' ) );
		exit;
	}

	/**
	 * Dismiss the first-invoice success callout (Befund B-9).
	 *
	 * Paket 4 (LGP-0232-004): je Benutzer - bisher eine Option fuer den ganzen Shop; klickte der Mitarbeiter C8 weg, sah
	 * die Inhaberin sie nie.
	 */
	public static function dismiss_c8(): void {
		check_admin_referer( 'saldofest_inv_dismiss_c8' );
		self::require_capability();
		$verstanden   = get_option( InvoiceTab::C8_OPTION, array() );
		$verstanden   = is_array( $verstanden ) ? array_map( 'intval', $verstanden ) : array();
		$verstanden[] = get_current_user_id();
		update_option( InvoiceTab::C8_OPTION, array_values( array_unique( $verstanden ) ), false );
		wp_safe_redirect( AdminPage::url( 'erechnung' ) );
		exit;
	}

	/**
	 * Stream an invoice file (capability-checked path, 7.7).
	 */
	public static function download(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		// Paket 4 (LGP-6005-011): Die Nonce traegt die Rechnung - eine Nonce von Rechnung 1 oeffnet Rechnung 2 nicht.
		check_admin_referer( 'saldofest_inv_download_' . $id );
		self::require_capability();
		$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : 'pdf';
		$row  = InvoicesRepo::find( $id );
		if ( null === $row ) {
			self::seite( self::nicht_in_der_liste(), __( 'Rechnung nicht gefunden', 'saldofest' ), 404, AdminPage::url( 'erechnung' ) );
		}
		// Befund A11-01: Der Weg wird gegen den Dokumentenstamm geprueft,
		// nicht nur auf Lesbarkeit.
		$stored = 'xml' === $kind ? $row['xml_path'] : $row['pdf_path'];
		$path   = \Saldofest\Export\Storage::open( is_string( $stored ) ? $stored : null );
		if ( null === $path ) {
			/*
			 * BEFUND P-3-014, zweite Stelle: HIER STAND EIN PUNKT. Eine fehlende Rechnung ist nach § 147 AO ein
			 * Buchfuehrungsmangel, und das Plugin weiss das - wer ueber den Herunterladen-Knopf darauf stiess, bekam den
			 * Satz nie zu sehen.
			 *
			 * Paket 4 (LGP-0232-033): Hier stand „ist gebucht“ - ob die Kanzlei sie gebucht hat, weiss das Plugin nicht.
			 * Fest steht, dass sie ausgestellt und im Nummernkreis festgehalten ist. Und die Seite fuehrt jetzt zurueck
			 * (LGP-0418-016): Sie hatte weder Titel noch Weg.
			 */
			self::seite( self::datei_fehlt_satz(), __( 'Rechnungsdatei fehlt', 'saldofest' ), 410, AdminPage::url( 'erechnung', array( 'sf_invoice' => (string) (int) $row['id'] ) ) );
		}
		// Befund A09-09: Hier ersetzte die Admin-Tuer nur `/` und Backslash,
		// waehrend die Kundentuer seit jeher `sanitize_file_name()` benutzt.
		$name = sanitize_file_name( (string) $row['number'] ) . ( 'xml' === $kind ? '.xml' : '.pdf' );
		\Saldofest\Download::begin_stream(
			'xml' === $kind ? 'application/xml' : 'application/pdf',
			$name,
			(int) filesize( $path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a file that Storage::open() proved to lie inside the archive.
		readfile( $path );
		exit;
	}

	/**
	 * Repeat a failed or additional delivery (F-E03 path).
	 */
	public static function resend(): void {
		$id = self::gefragte_id();
		// Paket 4 (LGP-6005-011): die Nonce der Rueckfrage traegt die Rechnung.
		check_admin_referer( 'saldofest_inv_resend_' . $id );
		self::require_capability();
		// BEFUND P-3-010: Die Rueckfrage stand allein in einem `onclick` am Link. Der Haken steht jetzt auf der Seite,
		// und dies ist die Stelle, die ihn verlangt.
		$methode = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $methode || ! isset( $_POST['sf_versand_confirmed'] ) ) {
			self::zurueck_zur_frage( $id, 'versand', __( 'Der erneute Versand geht an Ihren Kunden. Bitte bestätigen Sie ihn hier.', 'saldofest' ) );
		}
		$row = InvoicesRepo::find( $id );
		// Bauplan „Richtiger Shop“, E3: Eine angehaltene Installation schickt
		// keinem Käufer eine Rechnung - auch nicht auf Knopfdruck, und sie sagt
		// warum, statt „konnte nicht versendet werden“.
		if ( null !== $row && \Saldofest\Installation::angehalten() ) {
			Flash::set(
				'erechnung',
				sprintf( /* translators: 1: invoice number, 2: why this installation is paused */ __( 'Rechnung %1$s wurde nicht versendet. %2$s', 'saldofest' ), (string) $row['number'], \Saldofest\Installation::pause_satz() )
			);
			wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'fehler' ) ) );
			exit;
		}
		// Befund 6-9: the answer of Delivery::send() was thrown away. A button that sends a mail to a customer has to
		// say whether it did - especially this one, because the ordinary reason for pressing it is that the first
		// attempt failed.
		$sent    = false;
		$nachher = null;
		$order   = null !== $row ? wc_get_order( (int) $row['woo_order_id'] ) : false;
		$storno  = null !== $row ? InvoiceTab::stornorechnung_von( $row ) : null;
		if ( null !== $row && null === $storno && $order instanceof \WC_Order ) {
			$sent    = Delivery::send( $id, $order, true );
			$nachher = InvoicesRepo::find( $id );
			if ( $sent ) {
				// Paket 3 (LGP-0426-005): ein Versand an die Kundschaft, ausgeloest von Hand - mit dem Benutzer (Log).
				Log::info( 'invoice_resent', 'An invoice was sent again by hand.', array( 'id' => $id ) );
			}
		}
		if ( null === $row ) {
			// BEFUND P-3-014, dritte Stelle: ein Satz fuer denselben Zustand an jeder Tuer.
			Flash::set( 'erechnung', self::nicht_in_der_liste() );
		} elseif ( null !== $storno ) {
			// Paket 4 (LGP-5152-005): Eine aufgehobene Rechnung ging als „Ihre Rechnung“ an die Kaeuferin, ohne ein Wort
			// zum Storno - fuer einen Geschaeftskunden eine Rechnung mit Steuerausweis, die der Haendler als storniert
			// fuehrt. Sie geht nicht mehr hinaus.
			Flash::set(
				'erechnung',
				sprintf(
					/* translators: 1: invoice number, 2: number of its cancellation */
					__( 'Rechnung %1$s wurde nicht versendet: Sie ist durch Stornorechnung %2$s aufgehoben. Senden Sie bei Bedarf die Stornorechnung.', 'saldofest' ),
					(string) $row['number'],
					(string) $storno['number']
				)
			);
		} elseif ( ! $order instanceof \WC_Order ) {
			// Paket 4 (LGP-0232-013): Hier stand der Satz fuer eine abgelehnte Mail - „Der Grund steht im
			// Ereignisprotokoll …; Saldofest versucht es außerdem selbst weiter.“ Ohne Bestellung gibt es weder Eintrag
			// noch Wiederholung, nur keinen Empfaenger.
			Flash::set( 'erechnung', self::ohne_bestellung_satz( (string) $row['number'], 'versand' ) );
		} else {
			Flash::set( 'erechnung', self::versand_ergebnis( $sent, $row, $nachher ?? $row, (string) $order->get_billing_email() ) );
		}
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => $sent ? 'ok' : 'fehler' ) ) );
		exit;
	}

	/**
	 * Was „Erneut senden“ meldet - je Ausgang ein Satz (Paket 4, Zweig kundentuer, Durchsicht). Rein bis auf die
	 * Uebersetzung.
	 *
	 * Bis hierher nannte der Erfolg die Adresse der Bestellung, auch wenn die Mail an die eigene Rechnungsadresse der
	 * Kundschaft ging; und jeder Fehlschlag sagte „Saldofest versucht es außerdem selbst weiter“ - auch ohne Adresse,
	 * ohne Datei und an einer Rechnung, die schon versendet war und es bleibt. Jetzt spricht, was an der Zeile steht:
	 * die Adresse, an die die Mail ging, und der Satz, den der Versand selbst hinterlassen hat.
	 *
	 * @param bool                 $gesendet      Ob WordPress die Mail angenommen hat.
	 * @param array<string, mixed> $vorher        Die Zeile vor dem Versuch.
	 * @param array<string, mixed> $nachher       Die Zeile danach.
	 * @param string               $an_bestellung Die Adresse der Bestellung (fuer aeltere Zeilen ohne `delivered_to`).
	 */
	public static function versand_ergebnis( bool $gesendet, array $vorher, array $nachher, string $an_bestellung ): string {
		$nummer = (string) $vorher['number'];
		if ( $gesendet ) {
			$an = trim( (string) ( $nachher['delivered_to'] ?? '' ) );
			return sprintf(
				/* translators: 1: invoice number, 2: recipient email */
				__( 'Rechnung %1$s wurde erneut an %2$s versendet.', 'saldofest' ),
				$nummer,
				'' !== $an ? $an : $an_bestellung
			);
		}
		$grund = trim( (string) ( $nachher['delivery_error'] ?? '' ) );
		if ( 'failed' === (string) ( $nachher['delivery_status'] ?? '' ) && '' !== $grund ) {
			return sprintf(
				/* translators: 1: invoice number, 2: the reason as the invoice list shows it */
				__( 'Rechnung %1$s wurde nicht versendet. %2$s', 'saldofest' ),
				$nummer,
				$grund
			);
		}
		if ( 'sent' === (string) ( $vorher['delivery_status'] ?? '' ) ) {
			return sprintf(
				/* translators: %s: invoice number */
				__( 'Rechnung %s wurde nicht erneut versendet – der Mailversand hat die Mail abgelehnt. Die erste Mail ist hinausgegangen, die Rechnung bleibt „Versendet“, und Saldofest wiederholt den erneuten Versand nicht von selbst. Der Grund steht im Ereignisprotokoll unter Hilfe & Diagnose.', 'saldofest' ),
				$nummer
			);
		}
		return sprintf(
			/* translators: %s: invoice number */
			__( 'Rechnung %s wurde nicht versendet. Der Grund steht im Ereignisprotokoll unter Hilfe & Diagnose.', 'saldofest' ),
			$nummer
		);
	}

	/**
	 * Was ein Handgriff an einer Rechnung sagt, deren Bestellung es nicht mehr gibt (Paket 4, LGP-0232-013). Rein.
	 *
	 * Rechnungszeilen ueberleben das endgueltige Loeschen ihrer Bestellung (§ 147 AO). Zustellen und stornieren kann
	 * Saldofest sie dann nicht mehr - der Empfaenger und die Daten, aus denen ein Storno entsteht, haengen an der
	 * Bestellung. Was stattdessen geht, sagt der Satz.
	 *
	 * @param string $nummer Die Rechnungsnummer.
	 * @param string $frage  `versand` oder `storno`.
	 */
	public static function ohne_bestellung_satz( string $nummer, string $frage ): string {
		if ( 'storno' === $frage ) {
			return sprintf(
				/* translators: %s: invoice number */
				__( 'Die Bestellung zu Rechnung %s gibt es nicht mehr — Saldofest kann deshalb keine Stornorechnung zu ihr ausstellen. Die Rechnung bleibt gültig. Laden Sie sie als PDF herunter und klären Sie die Berichtigung mit Ihrer Kanzlei.', 'saldofest' ),
				$nummer
			);
		}
		return sprintf(
			/* translators: %s: invoice number */
			__( 'Die Bestellung zu Rechnung %s gibt es nicht mehr — Saldofest kennt damit keinen Empfänger und kann die Rechnung nicht zustellen. Laden Sie sie als PDF herunter und senden Sie sie selbst.', 'saldofest' ),
			$nummer
		);
	}

	/** Option: die letzten Dateipruefungen je Rechnung (Paket 4, LGP-0313-005). */
	private const DATEIPRUEFUNG_OPTION = 'saldofest_invoice_file_checks';

	/**
	 * Re-check the stored hashes against the files on disk (Befund D-8: the
	 * value was written once and only ever displayed).
	 *
	 * Paket 4 (LGP-0313-005): Das Ergebnis reiste als `sf_verify_pdf`/`sf_verify_xml` in der Adresse - ohne Zeitpunkt,
	 * und jeder Link konnte jedes Ergebnis zeigen, auch den roten Kasten „Buchfuehrungsmangel“ fuer eine unversehrte
	 * Rechnung. Es wird jetzt mit Zeitpunkt gespeichert und von dort gelesen. Paket 4 (LGP-0232-012): Und eine Rechnung,
	 * die es nicht gibt, sagt das, statt still zur Liste zu fuehren.
	 */
	public static function verify(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'saldofest_inv_verify_' . $id );
		self::require_capability();
		$row = InvoicesRepo::find( $id );
		if ( null === $row ) {
			Flash::set( 'erechnung', self::nicht_in_der_liste() );
			wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'fehler' ) ) );
			exit;
		}
		self::dateipruefung_merken( $id, InvoicesRepo::verify_files( $row ), time() );
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_invoice' => $id ) ) );
		exit;
	}

	/**
	 * Das Ergebnis einer Dateipruefung festhalten - die letzten hundert, aelteste zuerst verworfen (LGP-0313-005).
	 *
	 * @param int                             $id       Die Rechnung.
	 * @param array{pdf: string, xml: string} $ergebnis `InvoicesRepo::verify_files()`.
	 * @param int                             $zeit     Unix-Sekunden.
	 */
	public static function dateipruefung_merken( int $id, array $ergebnis, int $zeit ): void {
		$alle = get_option( self::DATEIPRUEFUNG_OPTION, array() );
		$alle = is_array( $alle ) ? $alle : array();
		unset( $alle[ $id ] );
		$alle[ $id ] = array(
			'pdf'  => sanitize_key( (string) ( $ergebnis['pdf'] ?? '' ) ),
			'xml'  => sanitize_key( (string) ( $ergebnis['xml'] ?? '' ) ),
			'zeit' => $zeit,
		);
		update_option( self::DATEIPRUEFUNG_OPTION, array_slice( $alle, -100, null, true ), false );
	}

	/**
	 * Die letzte gespeicherte Dateipruefung einer Rechnung, oder null (LGP-0313-005).
	 *
	 * @param int $id Die Rechnung.
	 * @return array{pdf: string, xml: string, zeit: int}|null
	 */
	public static function dateipruefung( int $id ): ?array {
		$alle   = get_option( self::DATEIPRUEFUNG_OPTION, array() );
		$eigene = is_array( $alle ) ? ( $alle[ $id ] ?? null ) : null;
		if ( ! is_array( $eigene ) || ! isset( $eigene['pdf'], $eigene['xml'], $eigene['zeit'] ) ) {
			return null;
		}
		return array(
			'pdf'  => (string) $eigene['pdf'],
			'xml'  => (string) $eigene['xml'],
			'zeit' => (int) $eigene['zeit'],
		);
	}

	/**
	 * Create the cancellation document (5.9.6).
	 *
	 * Paket 4 (LGP-0232-022): Hier stand „confirmation happened in the UI“ - seit P-3-010 verlangt der SERVER `POST` und
	 * den Haken (unten).
	 */
	public static function cancel(): void {
		$id = self::gefragte_id();
		// Paket 4 (LGP-6005-011): die Nonce der Rueckfrage traegt die Rechnung.
		check_admin_referer( 'saldofest_inv_cancel_' . $id );
		self::require_capability();

		/*
		 * BEFUND P-3-010: HIER STAND NICHTS ZWISCHEN KLICK UND NUMMER - der Satz gehoert auf die Seite, der Haken muss
		 * echt sein, und der Server muss ihn verlangen.
		 */
		$methode = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : '';
		if ( 'POST' !== $methode || ! isset( $_POST['sf_storno_confirmed'] ) ) {
			self::zurueck_zur_frage( $id, 'storno', __( 'Eine Stornorechnung zieht eine eigene Nummer und geht sofort an Ihren Kunden; sie lässt sich nicht zurücknehmen. Bitte bestätigen Sie sie hier.', 'saldofest' ) );
		}
		$row = InvoicesRepo::find( $id );
		// Bauplan „Richtiger Shop“, E3: In einer angehaltenen Installation entsteht keine Stornorechnung - und der
		// Erstattungshinweis bleibt stehen, denn die Frage ist nicht beantwortet.
		if ( null !== $row && \Saldofest\Installation::angehalten() ) {
			Flash::set(
				'erechnung',
				sprintf( /* translators: 1: invoice number, 2: why this installation is paused */ __( 'Zu Rechnung %1$s ist keine Stornorechnung entstanden. %2$s Lösen Sie den Storno danach erneut aus; eine Nummer wurde nicht verbraucht.', 'saldofest' ), (string) $row['number'], \Saldofest\Installation::pause_satz() )
			);
			wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => 'fehler' ) ) );
			exit;
		}

		/*
		 * BEFUND P-3-011: UND HINTERHER SAGTE SIE NICHTS - ob die Stornorechnung entstanden ist, welche Nummer sie hat.
		 *
		 * Paket 4 (LGP-0418-002): Und der Fall, in dem sie NICHT entstand, kannte nur einen Satz - „sie ist bereits
		 * storniert, oder die zugehörige Bestellung gibt es nicht mehr“ -, auch wenn die Pruefung sie abwies (F-E01), die
		 * Technik versagte (F-E02) oder der Nummernkreis belegt war (F-E04). Dann stimmte keiner der beiden Gruende. Und
		 * der Erstattungshinweis verschwand bei JEDEM Ausgang, obwohl nur ein ausgestelltes Storno die Frage beantwortet.
		 * Jeder Ausgang hat jetzt seinen Satz (`storno_ausgang()`), und der Hinweis geht nur mit der Stornorechnung.
		 */
		$satz = null;
		$ok   = false;
		if ( null === $row ) {
			$satz = self::nicht_in_der_liste();
		} elseif ( InvoicesRepo::TYPE_INVOICE !== $row['type'] ) {
			$satz = __( 'Eine Stornorechnung lässt sich nicht stornieren. Es wurde keine Nummer verbraucht.', 'saldofest' );
		} else {
			$schon = InvoiceTab::stornorechnung_von( $row );
			$order = wc_get_order( (int) $row['woo_order_id'] );
			if ( null !== $schon ) {
				$satz = sprintf(
					/* translators: 1: invoice number, 2: number of its cancellation */
					__( 'Rechnung %1$s ist bereits durch Stornorechnung %2$s aufgehoben. Es ist keine weitere entstanden und keine Nummer verbraucht.', 'saldofest' ),
					(string) $row['number'],
					(string) $schon['number']
				);
			} elseif ( ! $order instanceof \WC_Order ) {
				// Paket 4 (LGP-0422-003): Die Bestellung ist endgueltig geloescht - der Storno spiegelt die gespeicherte
				// Rechnung und braucht sie nicht; versendet wird er nicht. Nur eine Rechnung ohne gespeicherte Daten (aelter
				// als Schema 19) bleibt beim Satz von LGP-0232-013.
				$ergebnis = Issuer::cancel_ohne_bestellung( $row );
				$storno   = true === ( $ergebnis['ok'] ?? false ) && isset( $ergebnis['id'] ) ? InvoicesRepo::find( (int) $ergebnis['id'] ) : null;
				if ( null !== $storno ) {
					$ok   = true;
					$lauf = InvoiceTab::exportiert_in( $row );
					$satz = sprintf(
						/* translators: 1: number of the cancellation, 2: number of the cancelled invoice */
						__( 'Stornorechnung %1$s zu Rechnung %2$s ist ausgestellt. Die ursprüngliche Rechnung bleibt unverändert erhalten.', 'saldofest' ),
						(string) $storno['number'],
						(string) $row['number']
					) . ' ' . __( 'Weil die Bestellung gelöscht ist, hat Saldofest den Storno nicht an den Käufer geschickt. Laden Sie ihn in der Liste herunter und senden Sie ihn selbst, wenn der Käufer die Rechnung erhalten hatte.', 'saldofest' )
						. ( null === $lauf ? '' : ' ' . InvoiceTab::storno_export_satz( (string) $row['number'], $lauf ) );
				} elseif ( 'no_invoice_data' === ( $ergebnis['reason'] ?? '' ) ) {
					$satz = self::ohne_bestellung_satz( (string) $row['number'], 'storno' );
				} else {
					$satz = self::storno_ausgang( $ergebnis, (string) $row['number'] );
				}
			} else {
				$ergebnis = Issuer::cancel( $order, $row );
				$storno   = true === ( $ergebnis['ok'] ?? false ) && isset( $ergebnis['id'] ) ? InvoicesRepo::find( (int) $ergebnis['id'] ) : null;
				if ( null !== $storno ) {
					// A5-9: die Frage ist beantwortet, der Hinweis geht - jetzt nur noch, wenn sie wirklich beantwortet ist.
					\Saldofest\Invoice\RefundNotice::clear( $order );
					$ok   = true;
					$lauf = InvoiceTab::exportiert_in( $row );
					$satz = self::storno_erfolg_satz( (string) $storno['number'], (string) $row['number'], (string) $storno['delivery_status'], (string) $order->get_billing_email() )
						// Paket 3 (LGP-5152-018): und ob die aufgehobene Rechnung schon bei der Kanzlei liegt.
						. ( null === $lauf ? '' : ' ' . InvoiceTab::storno_export_satz( (string) $row['number'], $lauf ) );
				} else {
					$satz = self::storno_ausgang( $ergebnis, (string) $row['number'] );
				}
			}
		}
		Flash::set( 'erechnung', (string) $satz );
		wp_safe_redirect( AdminPage::url( 'erechnung', array( 'sf_ergebnis' => $ok ? 'ok' : 'fehler' ) ) );
		exit;
	}

	/**
	 * Was nach einer ausgestellten Stornorechnung zu lesen ist - mit dem Ausgang der Zustellung (Paket 4,
	 * LGP-0232-007). Rein.
	 *
	 * Die Stornorechnung geht sofort als eigene Mail an die Kundin (`Delivery::send()`). Die Meldung sagte das nicht und
	 * nannte das Ergebnis nicht.
	 *
	 * @param string $storno          Nummer der Stornorechnung.
	 * @param string $rechnung        Nummer der aufgehobenen Rechnung.
	 * @param string $delivery_status Zustellstand der Stornorechnung.
	 * @param string $email           Die E-Mail-Adresse der Bestellung.
	 */
	public static function storno_erfolg_satz( string $storno, string $rechnung, string $delivery_status, string $email ): string {
		$satz = sprintf(
			/* translators: 1: number of the cancellation, 2: number of the cancelled invoice */
			__( 'Stornorechnung %1$s zu Rechnung %2$s ist ausgestellt. Die ursprüngliche Rechnung bleibt unverändert erhalten.', 'saldofest' ),
			$storno,
			$rechnung
		);
		if ( 'sent' === $delivery_status ) {
			return $satz . ' ' . sprintf(
				/* translators: %s: recipient email */
				__( 'Sie wurde an %s versendet.', 'saldofest' ),
				$email
			);
		}
		if ( 'failed' === $delivery_status ) {
			return $satz . ' ' . sprintf(
				/* translators: %s: recipient email */
				__( 'Die Zustellung an %s ist fehlgeschlagen — in ihrer Zeile der Liste lösen Sie sie mit „Erneut senden“ aus.', 'saldofest' ),
				'' !== $email ? $email : '—'
			);
		}
		return $satz . ' ' . __( 'Sie ist noch nicht versendet; Saldofest versendet sie in den nächsten Minuten von sich aus.', 'saldofest' );
	}

	/**
	 * Was „Stornorechnung ausstellen“ sagt, wenn keine entstand - je Ausgang ein Satz (Paket 4, LGP-0418-002). Rein.
	 *
	 * @param array<string, mixed> $ergebnis Antwort von `Issuer::cancel()`.
	 * @param string               $nummer   Nummer der Rechnung, die storniert werden sollte.
	 */
	public static function storno_ausgang( array $ergebnis, string $nummer ): string {
		$grund = (string) ( $ergebnis['reason'] ?? '' );
		if ( Issuer::ANGEHALTEN === $grund ) {
			/* translators: 1: invoice number, 2: why this installation is paused */
			return sprintf( __( 'Zu Rechnung %1$s ist keine Stornorechnung entstanden. %2$s Lösen Sie den Storno danach erneut aus; eine Nummer wurde nicht verbraucht.', 'saldofest' ), $nummer, \Saldofest\Installation::pause_satz() );
		}
		if ( \Saldofest\Invoice\RetryQueue::LOCK_OUTCOME === $grund ) {
			/* translators: %s: invoice number */
			return sprintf( __( 'Zu Rechnung %s ist keine Stornorechnung entstanden: Der Rechnungsnummernkreis war gerade belegt. Es wurde keine Nummer verbraucht, die Rechnung gilt weiter. Lösen Sie den Storno in einer Minute erneut aus.', 'saldofest' ), $nummer );
		}
		$befunde = (array) ( $ergebnis['findings'] ?? array() );
		if ( 'F-E02' === (string) ( $befunde[0]['code'] ?? '' ) ) {
			/* translators: %s: invoice number */
			return sprintf( __( 'Zu Rechnung %s konnte die Stornorechnung technisch nicht erzeugt werden. Es wurde keine Nummer verbraucht, die Rechnung gilt weiter. Versuchen Sie es erneut — bleibt der Fehler bestehen, senden Sie uns bitte die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' ), $nummer );
		}
		$saetze = array();
		foreach ( $befunde as $befund ) {
			$text = trim( (string) ( $befund['message'] ?? '' ) );
			if ( '' !== $text && ! str_starts_with( $text, 'Schemaprüfung:' ) && ! str_contains( $text, 'urn:' ) ) {
				$saetze[] = $text;
			}
		}
		return sprintf(
			/* translators: %s: invoice number */
			__( 'Zu Rechnung %s ist keine Stornorechnung entstanden: Die Prüfung vor der Nummernvergabe hat etwas gefunden. Es wurde keine Nummer verbraucht, die Rechnung gilt weiter.', 'saldofest' ),
			$nummer
		) . ( array() !== $saetze ? ' ' . implode( ' ', array_unique( $saetze ) ) : '' );
	}

	/**
	 * Die Rechnungs-Id aus der Anfrage - aus `POST` wie aus `GET`.
	 *
	 * Die folgenreichen Handlungen kommen seit Befund P-3-010 als `POST` aus
	 * dem Bestaetigungsformular; die Weiche davor muss die Id aber auch dann
	 * kennen, wenn jemand den alten Weg geht.
	 */
	private static function gefragte_id(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the id the nonce is bound to: both callers check the nonce with it right after.
		return isset( $_REQUEST['id'] ) ? absint( wp_unslash( $_REQUEST['id'] ) ) : 0;
	}

	/**
	 * Zurueck zur offenen Frage, mit dem Grund (Befund P-3-010).
	 *
	 * Eine Ablehnung ohne Weg waere die Sackgasse, die P-4-002 beschreibt:
	 * Der Haendler landet dort, wo der Haken steht, und liest, warum er
	 * gebraucht wird.
	 *
	 * @param int    $id    Rechnungs-Id.
	 * @param string $frage `storno` oder `versand`.
	 * @param string $grund Was fehlt.
	 */
	private static function zurueck_zur_frage( int $id, string $frage, string $grund ): void {
		Flash::set( 'erechnung', $grund );
		wp_safe_redirect(
			$id > 0
				? add_query_arg( 'sf_ergebnis', 'fehler', InvoiceTab::frage_url( $id, $frage ) )
				: AdminPage::url( 'erechnung' )
		);
		exit;
	}

	/**
	 * Der eine Satz fuer „diese Rechnung steht nicht mehr in der Liste".
	 *
	 * BEFUND P-3-014: Zwei Knoepfe desselben Reiters hatten fuer denselben
	 * Zustand zwei Saetze - „Die Rechnung wurde nicht gefunden." klingt nach
	 * einem Fehler beim Suchen, „Diese Rechnung gibt es nicht mehr." nach
	 * einer Loeschung. Beide beantworteten nur die erste Frage.
	 *
	 * Paket 4 (LGP-0232-012): Hier stand „vermutlich wurde die Seite zwischenzeitlich neu geladen“. Rechnungszeilen
	 * verschwinden aber nicht durch Neuladen - das Plugin loescht keine (§ 147 AO). Eine Zeile fehlt, wenn der Link nie
	 * zu einer Rechnung dieses Shops gehoerte, oder wenn sie mit einer zurueckgespielten Datenbank verloren ging. Den
	 * zweiten Fall verharmloste der Satz; er nennt ihn jetzt und den Weg, ihn zu erkennen.
	 */
	public static function nicht_in_der_liste(): string {
		return __( 'Zu diesem Link gibt es in diesem Shop keine Rechnung. Entweder gehört er nicht zu dieser Rechnungsliste (ein alter oder weitergereichter Link), oder die Rechnung ist mit einer zurückgespielten Datenbanksicherung verloren gegangen. Im zweiten Fall meldet die Archivprüfung über der Rechnungsliste Dateien ohne Rechnung; folgen Sie dem Rat dort.', 'saldofest' );
	}

	/**
	 * Was die Seite sagt, wenn die Datei einer Rechnung im Archiv fehlt - beim Herunterladen und in der Dateipruefung
	 * der Detailkarte (Paket 4, LGP-0232-033, LGP-0232-009).
	 */
	public static function datei_fehlt_satz(): string {
		return __( 'Diese Rechnungsdatei liegt nicht mehr im Archiv. Die Rechnung selbst bleibt gültig: Sie ist ausgestellt und im Nummernkreis festgehalten. Fehlt die Datei dauerhaft, ist das ein Buchführungsmangel. Holen Sie die Datei aus der Sicherung Ihres Rechnungsarchivs zurück (die Dateien, nicht die Datenbank); hilft das nicht, melden Sie sich bei uns, bevor Sie weitere Rechnungen ausstellen.', 'saldofest' );
	}

	/**
	 * Eine Fehlerseite dieser Datei, mit dem Weg zurueck in den Bereich „E-Rechnung“ - die eine Fassung fuer jede Tuer.
	 *
	 * `wp_die()` zeichnet eine weisse Seite ohne Menue; einen Weg zurueck hat sie nur mit `link_url` oder `back_link`.
	 * Der Status steht am Aufruf, der Weg kommt von hier; gezeichnet und maskiert wird in `Fehlerseite`.
	 *
	 * @param string $satz    Was der Haendler liest.
	 * @param string $titel   Fenstertitel.
	 * @param int    $status  HTTP-Status.
	 * @param string $zurueck Wohin der Weg zurueck fuehrt.
	 * @return never
	 */
	private static function seite( string $satz, string $titel, int $status, string $zurueck ): void {
		\Saldofest\Fehlerseite::satz( $satz, $titel, $status, $zurueck, __( 'Zurück zum Bereich „E-Rechnung“', 'saldofest' ) );
	}

	/**
	 * Sanitize the EU zero-rate choice; anything unknown falls back to the
	 * automatic derivation rather than to one of the two hard settings.
	 *
	 * @param string $value Raw posted value.
	 */
	private static function eu_zero_rate( string $value ): string {
		return in_array( $value, array( 'auto', 'goods', 'services' ), true ) ? $value : 'auto';
	}

	/**
	 * A date the merchant typed, or null (Befund A5-18).
	 *
	 * Only a real calendar day survives - `2026-02-31` becomes null here rather than being rolled forward. Paket 4
	 * (LGP-0232-022): Hier stand „is refused“ - abgewiesen wird es von `settings_save()`, das einen ungueltigen Tag als
	 * Feldfehler meldet (`stichtag_fehler()`); sonst galt die Kleinunternehmerregel still „seit jeher“.
	 *
	 * @param string $raw Field value.
	 */
	private static function iso_date( string $raw ): ?string {
		return null === self::stichtag_fehler( $raw ) && '' !== trim( $raw ) ? trim( $raw ) : null;
	}

	/**
	 * Warum ein getippter Stichtag keiner ist, oder null (Paket 4, LGP-0232-022). Rein.
	 *
	 * @param string $raw Field value; leer ist erlaubt.
	 */
	public static function stichtag_fehler( string $raw ): ?string {
		$value = trim( $raw );
		if ( '' === $value ) {
			return null;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, new \DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $value ) {
			return sprintf(
				/* translators: %s: what was typed */
				__( '„%s“ ist kein Kalendertag. Wählen Sie den Tag im Kalender des Feldes, oder lassen Sie das Feld leer.', 'saldofest' ),
				$value
			);
		}
		return null;
	}

	/**
	 * Shared capability gate for the invoice actions - shop work.
	 */
	private static function require_capability(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			// BEFUND P-3-014, fuenfte Stelle: Hier stand „Keine Berechtigung."
			// - zwei Woerter auf einer weissen Seite. Wer sie sieht (ein
			// Mitarbeiter mit Shop-Manager-Rolle, dem ein Rollen-Plugin
			// `manage_woocommerce` genommen hat, oder wer einen
			// weitergereichten Link oeffnet), erfuhr weder, WELCHE
			// Berechtigung fehlt, noch WEN er fragen soll. Die Methode
			// darunter kann beides seit jeher.
			Guard::deny(
				'rechnung',
				__( 'Diese Aktion wurde nicht ausgeführt: Dafür braucht Ihr Benutzerkonto die Rolle „Shop-Manager“ oder „Administrator“.', 'saldofest' )
			);
		}
	}

	/**
	 * The stronger gate, for switching customer invoicing on (B-9).
	 */
	private static function require_account_capability(): void {
		if ( ! current_user_can( Plugin::CAPABILITY_ACCOUNT ) ) {
			Guard::deny(
				'rechnungsstellung_freischalten',
				__( 'Nur ein Benutzerkonto mit Administratorrechten kann die Rechnungsstellung freischalten — ab dann gehen echte Rechnungen an Ihre Kundschaft.', 'saldofest' )
			);
		}
	}
}
