<?php
/**
 * "Download im Kundenkonto" - the half of A9 that was never built (Befund 19-9).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Export\Storage;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Function list A9 promises delivery "per E-Mail und Download im
 * Kundenkonto". The mail half exists (Delivery). The account half did not:
 * `Download::handle()` - the only download endpoint in the plugin - asks for
 * `manage_woocommerce`, which is the SHOPKEEPER's capability. A customer who
 * lost the mail, or whose mail provider stripped the attachment, had no way
 * to reach their own invoice at all.
 *
 * The rules, and each of them is the reason the endpoint is separate from
 * the merchant one rather than a flag on it:
 *
 *   - the caller must own the order: logged in as its customer - or, for a
 *     guest order, holding the link WooCommerce's own order confirmation
 *     showed them (LGP-5055-015, below). An invoice carries a name, an
 *     address and possibly a tax number.
 *   - a document is handed over as what it is. Until Paket 4 the door gave
 *     out only the invoice IN FORCE (A1-18), because the order mail had sent
 *     a withdrawn invoice as "Ihre Rechnung". In the account every document
 *     of the order now stands under its own name - "Rechnung … (storniert)",
 *     "Stornorechnung …" (LGP-5152-003): a business customer needs both for
 *     his books, and the cancellation mail promised them there.
 *   - the media type says what the file is: `application/pdf`, an XRechnung
 *     `application/xml` - as at the merchant's door. Until Paket 4 it was
 *     `application/octet-stream` with the reason of [117]/A1-13, which belongs
 *     to the CP1252 booking file; a PDF changes no byte when saved, and a
 *     phone opens it in its viewer instead of a downloads folder
 *     (LGP-6004-029).
 *
 * Paket 4 (LGP-0313-007, LGP-0418-017, LGP-6005-002): Die Tuer liegt im Shop, nicht unter `/wp-admin/`. Der Link zeigte
 * auf `admin-post.php`; jede Sperre vor dem Adminbereich - ein Schnipsel, das Kunden aus `is_admin()` umleitet, eine
 * HTTP-Anmeldung, eine Firewall-Regel - sperrte damit auch die Kaeuferin aus, und abgemeldet endete der Aufruf ohne
 * `admin_post_nopriv_` in einer leeren Seite mit Status 400: Der Anmeldesatz unten war toter Code. Jetzt bedient
 * `tuer_im_shop()` den Link an `template_redirect` auf der Bestellseite von „Mein Konto“; der alte Weg bleibt fuer
 * Links aus offenen Seiten erreichbar, angemeldet und abgemeldet.
 *
 * Paket 4 (LGP-2242-001, LGP-5152-002): ohne Nonce. Eine Nonce gilt fuer einen Benutzer, eine Sitzung und hoechstens
 * einen Tag; der Kaeufer, der seine Rechnung morgen aus dem offenen Tab, auf dem Telefon oder nach einer neuen Anmeldung
 * holen wollte, bekam WordPress' englische Seite „The link you followed has expired.“ - und kein Aufruf erreichte je die
 * Saetze unten. Geschuetzt hat sie nichts: Der Abruf aendert nichts, und wer ihn untergeschoben bekommt, laedt seine
 * eigene Rechnung. Der Schutz liegt im Eigentum.
 */
final class CustomerDownload {

	/** Der alte Weg ueber admin-post.php - nur noch fuer Links aus Seiten, die vor Paket 4 gerendert wurden. */
	private const ACTION = 'saldofest_invoice_customer';

	/** Abfragewert im Shop: die Kennung des Dokuments. */
	public const PARAM = 'saldofest-beleg';

	/** Abfragewert im Shop: `pdf` oder `xml`. */
	public const ART = 'saldofest-art';

	/** Abfragewerte fuer Gaeste: Zeichen und Ablauf des Links (LGP-5055-015). */
	public const GAST = 'saldofest-gast';
	public const BIS  = 'saldofest-bis';

	/** Wie lange der Link eines Gasts gilt - die Bestellbestaetigung erneuert ihn bei jedem Aufruf. */
	private const GAST_GUELTIG_S = 2 * 24 * 3600;

	/** Option: Rechnungen, deren Datei eine Kundin vergeblich gesucht hat - id => Nummer (LGP-5152-012). */
	private const OHNE_DATEI = 'saldofest_kundentuer_ohne_datei';

	/**
	 * Hook the customer endpoint and the link on the order page.
	 */
	public static function register(): void {
		// Paket 4: die Tuer im Shop.
		add_action( 'template_redirect', array( self::class, 'tuer_im_shop' ), 1 );
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'render_link' ) );
		// Paket 4 (LGP-5152-016): ein Knopf „Rechnung“ je Zeile der Bestellliste in „Mein Konto“.
		add_filter( 'woocommerce_my_account_my_orders_actions', array( self::class, 'kontoliste' ), 10, 2 );
		// Paket 4 (LGP-6101-004, LGP-5152-012): Der Satz an die Kundin sagt, der Shop sehe die fehlende Datei - hier sieht
		// er sie, bis sie wieder da ist.
		\Saldofest\Plugin::notice( array( self::class, 'fehlende_dateien_hinweis' ) );
		// Befund 6-10: the only admin-post handler that does NOT go through
		// Admin\Guard, and on purpose - it belongs to a customer in "Mein
		// Konto", not to a merchant in wp-admin, so its way back is the
		// shop and not a plugin tab. Paket 4 (LGP-6005-002): auch abgemeldet erreichbar. Als Huelle angemeldet, nicht als
		// Methode, und als Letztes: Sie ist die eine Tuer ohne Nonce und ohne Recht des Haendlers, und `PackageContractTest`
		// liest jede `admin_post_`-Anmeldung mit der Methode, die ihr folgt.
		$alte_tuer = static function (): void {
			self::alte_tuer();
		};
		add_action( 'admin_post_' . self::ACTION, $alte_tuer );
		add_action( 'admin_post_nopriv_' . self::ACTION, $alte_tuer );
	}

	/**
	 * Die Tuer im Shop: `?saldofest-beleg=<Dokument>` auf der Bestellseite oder der Bestellbestaetigung.
	 */
	public static function tuer_im_shop(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- a download guarded by ownership, not by a nonce (see the class docblock); for the owner it stores nothing but the note that a file is missing.
		if ( ! isset( $_GET[ self::PARAM ] ) ) {
			return;
		}
		$beleg = absint( $_GET[ self::PARAM ] );
		$art   = isset( $_GET[ self::ART ] ) ? sanitize_key( wp_unslash( $_GET[ self::ART ] ) ) : 'pdf';
		$gast  = isset( $_GET[ self::GAST ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::GAST ] ) ) : '';
		$bis   = isset( $_GET[ self::BIS ] ) ? absint( $_GET[ self::BIS ] ) : 0;
		// phpcs:enable
		self::mit_fang(
			static function () use ( $beleg, $art, $gast, $bis ): void {
				$row   = 0 < $beleg ? InvoicesRepo::find( $beleg ) : null;
				$order = null !== $row ? wc_get_order( (int) $row['woo_order_id'] ) : false;
				self::antworte( $order instanceof \WC_Order ? $order : null, $beleg, $art, $gast, $bis );
			}
		);
	}

	/**
	 * Der alte Weg (`admin-post.php?action=saldofest_invoice_customer&order=…`): die Rechnung in Kraft.
	 */
	public static function alte_tuer(): void {
		self::mit_fang( array( self::class, 'handle' ) );
	}

	/**
	 * Was hier scheitert, endet in einem Satz an die Kundin - nicht in WordPress' Fehlerseite (Befund 6-10).
	 *
	 * @param callable $tuer Was die Tuer tut.
	 */
	private static function mit_fang( callable $tuer ): void {
		try {
			$tuer();
		} catch ( \Throwable $error ) {
			\Saldofest\Log::error(
				'admin_action_failed',
				get_class( $error ) . ': ' . $error->getMessage(),
				array(
					'reason' => self::ACTION,
					'code'   => 'F-P17',
				)
			);
			self::seite( __( 'Ihre Rechnung konnte gerade nicht bereitgestellt werden. Versuchen Sie es in ein paar Minuten noch einmal — oder wenden Sie sich an den Shop.', 'saldofest' ), __( 'Rechnung nicht abrufbar', 'saldofest' ), 500 );
		}
	}

	/**
	 * Die Links unter der Bestelltabelle - in „Mein Konto“ und auf der Bestellbestaetigung.
	 *
	 * Paket 4 (LGP-5152-003, LGP-6004-027): jedes Dokument der Bestellung, eine XRechnung zusaetzlich als XML - die
	 * maschinenlesbare Datei ist fuer eine Behoerde die Rechnung. Paket 4 (LGP-5055-015): auch fuer einen Gast, auf der
	 * Bestellbestaetigung, die WooCommerce ihm gerade gezeigt hat - dieselbe Schwelle, hinter der dort Name und Anschrift
	 * stehen. Paket 4 (LGP-5152-012): Fehlt eine Datei, steht das da, und der Shop erfaehrt es sofort - bis hierher
	 * verschwand der Link still, und niemand wusste, dass es eine Rechnung gab.
	 *
	 * @param mixed $order The WC_Order WooCommerce passes.
	 */
	public static function render_link( $order ): void {
		Typografie::drucken( static fn() => self::render_link_inhalt( $order ) );
	}

	/**
	 * What `render_link()` prints; it binds the output (`Typografie::drucken()`).
	 *
	 * @param mixed $order The WC_Order WooCommerce passes.
	 */
	private static function render_link_inhalt( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$gast = self::gast_der_seite( $order );
		if ( ! $gast && ! self::besitzer_angemeldet( $order ) ) {
			return;
		}
		$rows    = InvoicesRepo::for_order( $order->get_id() );
		$geltend = InvoicesRepo::in_force( $rows );
		$zeilen  = array();
		foreach ( $rows as $row ) {
			// Eine Bestellung hat hoechstens eine Rechnung in Kraft; jede andere Rechnung an ihr ist storniert.
			$name = self::beleg_name( $row, null === $geltend || (int) $geltend['id'] !== (int) $row['id'] );
			if ( null === Storage::open( is_string( $row['pdf_path'] ?? null ) ? $row['pdf_path'] : null ) ) {
				self::datei_fehlt( $row );
				$zeilen[] = esc_html(
					sprintf(
						/* translators: %s: document name, e.g. "Rechnung RE-2026-00007" */
						__( '%s ist gerade nicht abrufbar – der Shop sieht das in seiner Verwaltung und schickt sie Ihnen auf Nachfrage per E-Mail.', 'saldofest' ),
						$name
					)
				);
				continue;
			}
			$zeile = '<a href="' . esc_url( self::url( $order, (int) $row['id'], 'pdf', $gast ) ) . '">' . esc_html(
				sprintf(
					/* translators: %s: document name, e.g. "Rechnung RE-2026-00007" */
					__( '%s herunterladen', 'saldofest' ),
					$name
				)
			) . '</a>';
			if ( InvoicesRepo::FORMAT_XRECHNUNG === (string) ( $row['format'] ?? '' ) && null !== Storage::open( is_string( $row['xml_path'] ?? null ) ? $row['xml_path'] : null ) ) {
				$zeile .= ' · <a href="' . esc_url( self::url( $order, (int) $row['id'], 'xml', $gast ) ) . '">' . esc_html__( 'als XRechnung (XML)', 'saldofest' ) . '</a>';
			}
			$zeilen[] = $zeile;
		}
		if ( array() === $zeilen ) {
			return;
		}
		echo '<p class="saldofest-invoice-download">' . wp_kses_post( implode( '<br />', $zeilen ) ) . '</p>';
	}

	/**
	 * Der Knopf „Rechnung“ in der Bestellliste von „Mein Konto“ (Paket 4, LGP-5152-016).
	 *
	 * Die Rechnungsmail schickt die Kundschaft unter „Bestellungen“; dort stand je Zeile nur „Ansehen“, und der Link lag
	 * eine Ebene tiefer.
	 *
	 * @param mixed $actions Die Knoepfe der Zeile.
	 * @param mixed $order   Die Bestellung der Zeile.
	 * @return mixed
	 */
	public static function kontoliste( $actions, $order = null ) {
		if ( ! is_array( $actions ) || ! $order instanceof \WC_Order || ! self::besitzer_angemeldet( $order ) ) {
			return $actions;
		}
		$geltend = InvoicesRepo::in_force( InvoicesRepo::for_order( $order->get_id() ) );
		if ( null === $geltend || null === Storage::open( is_string( $geltend['pdf_path'] ?? null ) ? $geltend['pdf_path'] : null ) ) {
			return $actions;
		}
		$actions['saldofest-rechnung'] = array(
			'url'  => self::url( $order, (int) $geltend['id'], 'pdf', false ),
			'name' => Typografie::text( __( 'Rechnung', 'saldofest' ) ),
		);
		return $actions;
	}

	/**
	 * „Rechnung RE-2026-00007“, „Rechnung RE-2026-00007 (storniert)“, „Stornorechnung ST-2026-00001“.
	 *
	 * @param array<string, mixed> $row       Zeile aus `saldofest_invoices`.
	 * @param bool                 $storniert Ob die Rechnung nicht mehr in Kraft ist (fuer eine Stornorechnung ohne Belang).
	 */
	public static function beleg_name( array $row, bool $storniert ): string {
		if ( InvoicesRepo::TYPE_CANCELLATION === (string) ( $row['type'] ?? '' ) ) {
			/* translators: %s: cancellation number */
			return sprintf( __( 'Stornorechnung %s', 'saldofest' ), (string) $row['number'] );
		}
		return $storniert
			/* translators: %s: invoice number */
			? sprintf( __( 'Rechnung %s (storniert)', 'saldofest' ), (string) $row['number'] )
			/* translators: %s: invoice number */
			: sprintf( __( 'Rechnung %s', 'saldofest' ), (string) $row['number'] );
	}

	/**
	 * Die Adresse eines Dokuments: die Bestellseite in „Mein Konto“ - oder, fuer einen Gast, seine Bestellbestaetigung
	 * mit einem Zeichen, das zwei Tage gilt.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 * @param int       $beleg Kennung des Dokuments.
	 * @param string    $art   `pdf` oder `xml`.
	 * @param bool      $gast  Ob der Link fuer einen Gast ist.
	 */
	private static function url( \WC_Order $order, int $beleg, string $art, bool $gast ): string {
		$werte = array(
			self::PARAM => $beleg,
			self::ART   => $art,
		);
		if ( ! $gast ) {
			return add_query_arg( $werte, $order->get_view_order_url() );
		}
		$bis                 = time() + self::GAST_GUELTIG_S;
		$werte[ self::BIS ]  = $bis;
		$werte[ self::GAST ] = self::gast_zeichen( $order->get_id(), (string) $order->get_order_key(), $bis );
		return add_query_arg( $werte, $order->get_checkout_order_received_url() );
	}

	/**
	 * Ist der angemeldete Benutzer der Besitzer dieser Bestellung?
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function besitzer_angemeldet( \WC_Order $order ): bool {
		$benutzer = get_current_user_id();
		return $benutzer > 0 && (int) $order->get_customer_id() === $benutzer;
	}

	/**
	 * Zeigt WooCommerce diese Gastbestellung gerade auf ihrer Bestellbestaetigung? (Paket 4, LGP-5055-015)
	 *
	 * Die Bestaetigung einer Gastbestellung oeffnet nur, wer ihren Schluessel hat - und ab WooCommerce 8.4 nach einer
	 * Weile nur, wer dazu die E-Mail-Adresse der Bestellung nennt. Erscheint die Bestelltabelle, hat WooCommerce beides
	 * geprueft; der Rechnungslink steht dann hinter derselben Schwelle wie Name und Anschrift darueber.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function gast_der_seite( \WC_Order $order ): bool {
		if ( 0 !== (int) $order->get_customer_id() || ! function_exists( 'is_order_received_page' ) || ! is_order_received_page() ) {
			return false;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce's own order key, compared, never stored.
		$schluessel = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		return '' !== $schluessel && hash_equals( (string) $order->get_order_key(), $schluessel );
	}

	/**
	 * Das Zeichen eines Gast-Links: an die Bestellung, ihren Schluessel und den Ablauf gebunden.
	 *
	 * @param int    $order_id  Bestellung.
	 * @param string $order_key WooCommerces Bestellschluessel.
	 * @param int    $bis       Ablauf (Unix-Sekunden).
	 */
	public static function gast_zeichen( int $order_id, string $order_key, int $bis ): string {
		return hash_hmac( 'sha256', $order_id . '|' . $bis, wp_salt( 'auth' ) . '|' . $order_key );
	}

	/**
	 * Gilt dieses Zeichen fuer diese Bestellung - jetzt noch?
	 *
	 * @param int    $order_id  Bestellung.
	 * @param string $order_key WooCommerces Bestellschluessel.
	 * @param string $zeichen   Was der Link traegt.
	 * @param int    $bis       Ablauf aus dem Link.
	 * @param int    $jetzt     Uhr.
	 */
	public static function gast_zeichen_gilt( int $order_id, string $order_key, string $zeichen, int $bis, int $jetzt ): bool {
		if ( '' === $zeichen || '' === $order_key || $bis < $jetzt ) {
			return false;
		}
		return hash_equals( self::gast_zeichen( $order_id, $order_key, $bis ), $zeichen );
	}

	/**
	 * Wer darf was - rein, ohne WordPress und WooCommerce (Paket 4).
	 *
	 * @param int                              $besitzer Kundennummer der Bestellung; 0 fuer einen Gast, -1 fuer eine Bestellung, die es nicht gibt.
	 * @param int                              $benutzer Angemeldeter Benutzer, 0 fuer niemanden.
	 * @param bool                             $gast_ok  Ob ein gueltiger Gast-Link vorliegt.
	 * @param array<int, array<string, mixed>> $rows     Alle Dokumente der Bestellung.
	 * @param array<string, mixed>|null        $geltend  Die Rechnung in Kraft, oder null.
	 * @param int                              $beleg    Gewuenschtes Dokument; 0 heisst „die Rechnung in Kraft“ (alter Weg).
	 * @param string                           $art      `pdf` oder `xml`.
	 * @return array{code: string, row?: array<string, mixed>, spalte?: string}
	 */
	public static function entscheidung( int $besitzer, int $benutzer, bool $gast_ok, array $rows, ?array $geltend, int $beleg, string $art ): array {
		if ( ! $gast_ok ) {
			if ( 0 === $benutzer ) {
				return array( 'code' => 'anmelden' );
			}
			// Eine Antwort fuer „gibt es nicht“ und „gehoert jemand anderem“: Sonst verriete der Unterschied, welche
			// Bestellnummern es gibt.
			if ( $besitzer <= 0 || $besitzer !== $benutzer ) {
				return array( 'code' => 'fremd' );
			}
		}
		$row = null;
		if ( $beleg > 0 ) {
			foreach ( $rows as $kandidat ) {
				if ( (int) ( $kandidat['id'] ?? 0 ) === $beleg ) {
					$row = $kandidat;
					break;
				}
			}
		} else {
			$row = $geltend;
		}
		if ( null === $row ) {
			return array( 'code' => 'keine' );
		}
		// Die XML gibt es fuer die Kundschaft nur dort, wo sie die Rechnung IST: bei einer XRechnung (LGP-6004-027).
		$spalte = 'xml' === $art && InvoicesRepo::FORMAT_XRECHNUNG === (string) ( $row['format'] ?? '' ) ? 'xml_path' : 'pdf_path';
		return array(
			'code'   => 'liefern',
			'row'    => $row,
			'spalte' => $spalte,
		);
	}

	/**
	 * Validate ownership, then stream the customer's own invoice (alter Weg: die Rechnung in Kraft).
	 *
	 * BEFUND R-023: DIE SAETZE, DIE DIE KUNDSCHAFT LIEST.
	 *
	 * Es sind die EINZIGEN Saetze dieses Produkts, die ein Endkunde zu Gesicht bekommt. Jeder beantwortet die drei
	 * Fragen - was passiert ist, ob die Rechnung noch da ist, was er jetzt tun kann. Sonst schreibt er dem Haendler, und
	 * der Haendler schreibt dem Support.
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only, guarded by ownership (class docblock).
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$order    = 0 < $order_id ? wc_get_order( $order_id ) : false;
		self::antworte( $order instanceof \WC_Order ? $order : null, 0, 'pdf', '', 0 );
	}

	/**
	 * Die Antwort beider Tueren.
	 *
	 * @param \WC_Order|null $order Die Bestellung, oder null.
	 * @param int            $beleg Gewuenschtes Dokument, 0 fuer die Rechnung in Kraft.
	 * @param string         $art   `pdf` oder `xml`.
	 * @param string         $gast  Zeichen eines Gast-Links, oder ''.
	 * @param int            $bis   Ablauf des Gast-Links.
	 */
	private static function antworte( ?\WC_Order $order, int $beleg, string $art, string $gast, int $bis ): void {
		$benutzer = get_current_user_id();
		$gast_ok  = null !== $order && 0 === (int) $order->get_customer_id()
			&& self::gast_zeichen_gilt( $order->get_id(), (string) $order->get_order_key(), $gast, $bis, time() );
		if ( '' !== $gast && ! $gast_ok && 0 === $benutzer ) {
			self::seite( __( 'Dieser Link zu Ihrer Rechnung gilt nicht mehr – er ist nur zwei Tage gültig. Die Rechnung ist weiterhin da. Öffnen Sie die Bestellbestätigung erneut über den Link in Ihrer Rechnungsmail; dort steht ein neuer, oder der Shop schickt sie Ihnen per E-Mail.', 'saldofest' ), __( 'Link abgelaufen', 'saldofest' ), 403 );
		}
		$rows    = null === $order ? array() : InvoicesRepo::for_order( $order->get_id() );
		$geltend = InvoicesRepo::in_force( $rows );
		$antwort = self::entscheidung( null === $order ? -1 : (int) $order->get_customer_id(), $benutzer, $gast_ok, $rows, $geltend, $beleg, $art );

		if ( 'anmelden' === $antwort['code'] ) {
			// Ziel der Anmeldung ist das Kundenkonto - dort steht die Anmeldung des Shops, nicht die von WordPress.
			$konto = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : '';
			\Saldofest\Fehlerseite::satz(
				__( 'Diese Rechnung liegt in Ihrem Kundenkonto, und Sie sind gerade nicht angemeldet — deshalb konnte sie nicht geöffnet werden. Die Rechnung ist weiterhin da. Melden Sie sich an; danach finden Sie sie bei der Bestellung unter „Bestellungen“.', 'saldofest' ),
				__( 'Nicht angemeldet', 'saldofest' ),
				403,
				'' !== $konto ? $konto : wp_login_url(),
				__( 'Zur Anmeldung', 'saldofest' )
			);
		}
		if ( 'fremd' === $antwort['code'] ) {
			// Paket 4 (LGP-6011-036): „Bestellungen“ - so heisst der Menuepunkt in „Mein Konto“, und so sagt es die
			// Rechnungsmail. Hier stand „Meine Bestellungen“.
			self::seite( __( 'Zu dieser Bestellung wurde in Ihrem Kundenkonto keine Rechnung gefunden. Entweder gibt es die Bestellung nicht, oder sie gehört zu einem anderen Konto — beides sieht von hier gleich aus. Sehen Sie unter „Bestellungen“ nach, ob Sie mit dem richtigen Konto angemeldet sind; sonst hilft Ihnen der Shop weiter.', 'saldofest' ), __( 'Bestellung nicht gefunden', 'saldofest' ), 404 );
		}
		if ( 'keine' === $antwort['code'] ) {
			self::noch_keine_rechnung( (string) InvoiceSettings::all()['issue_trigger'] );
		}

		$row = (array) ( $antwort['row'] ?? array() );
		// Befund A11-01: Die Tuer prueft den Stamm, nicht nur die Lesbarkeit.
		$stored = $row[ (string) ( $antwort['spalte'] ?? 'pdf_path' ) ] ?? null;
		$path   = Storage::open( is_string( $stored ) ? $stored : null );
		if ( null === $path ) {
			self::datei_fehlt( $row );
			// Paket 4 (LGP-6101-004): Hier stand „der Shop wurde darüber benachrichtigt“ - benachrichtigt war niemand, und
			// die Protokollzeile sprach von einer Rechnungsmail. Jetzt steht die Rechnung oben in seiner Verwaltung
			// (`fehlende_dateien_hinweis()`), bis die Datei wieder da ist.
			self::seite( __( 'Ihre Rechnung ist gerade nicht abrufbar — die Datei liegt nicht dort, wo der Shop sie erwartet. Die Rechnung bleibt gültig, und der Shop sieht diese Meldung in seiner Verwaltung. Bitte wenden Sie sich an den Shop; von dort bekommen Sie die Rechnung auch per E-Mail.', 'saldofest' ), __( 'Rechnung nicht abrufbar', 'saldofest' ), 404 );
		}
		$endung = 'xml_path' === ( $antwort['spalte'] ?? '' ) ? '.xml' : '.pdf';
		\Saldofest\Download::begin_stream(
			'.xml' === $endung ? 'application/xml' : 'application/pdf',
			sanitize_file_name( (string) $row['number'] ) . $endung,
			(int) filesize( $path )
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a stored PDF to the browser; WP_Filesystem reads the whole file into memory first, which is the wrong shape for a file download.
		readfile( $path );
		exit;
	}

	/**
	 * Der Weg zurueck von einer Fehlerseite (Paket 4, LGP-0418-016): angemeldet zu „Bestellungen“ in „Mein Konto“, sonst
	 * zur Startseite des Shops. WordPress' Fehlerseite hat keinen Kopf und kein Menue - ohne Link blieb nur die
	 * Zurueck-Taste, und auf dem Telefon aus einer Mail heraus nicht einmal die. Gezeichnet und maskiert wird in
	 * `Fehlerseite`.
	 *
	 * @param string $satz   Was die Kundin oder der Kunde liest.
	 * @param string $titel  Fenstertitel.
	 * @param int    $status HTTP-Status.
	 * @return never
	 */
	private static function seite( string $satz, string $titel, int $status ): void {
		if ( 0 !== get_current_user_id() && function_exists( 'wc_get_account_endpoint_url' ) ) {
			\Saldofest\Fehlerseite::satz( $satz, $titel, $status, (string) wc_get_account_endpoint_url( 'orders' ), __( 'Zu Ihren Bestellungen', 'saldofest' ) );
		}
		\Saldofest\Fehlerseite::satz( $satz, $titel, $status, home_url( '/' ), __( 'Zum Shop', 'saldofest' ) );
	}

	/**
	 * „Noch keine Rechnung“ - und wann sie kommt, nach dem Ausloeser dieses Shops (Paket 4, LGP-6004-028).
	 *
	 * Bis hierher stand fest „Eine Rechnung entsteht, sobald die Bestellung bezahlt ist“ - auch in einem Shop, der erst
	 * beim Abschluss oder nur von Hand ausstellt. Die Kundin hatte bezahlt und wartete auf eine Rechnung, die so nicht kam.
	 *
	 * @param string $ausloeser `on_payment`, `on_completed` oder `manual`.
	 */
	private static function noch_keine_rechnung( string $ausloeser ): void {
		if ( 'on_completed' === $ausloeser ) {
			self::seite( __( 'Zu dieser Bestellung gibt es noch keine Rechnung. An der Bestellung selbst ändert das nichts. Eine Rechnung entsteht, sobald der Shop die Bestellung abgeschlossen hat, meist mit dem Versand — sehen Sie dann noch einmal nach, oder fragen Sie im Shop nach.', 'saldofest' ), __( 'Noch keine Rechnung', 'saldofest' ), 404 );
		}
		if ( 'manual' === $ausloeser ) {
			self::seite( __( 'Zu dieser Bestellung gibt es noch keine Rechnung. An der Bestellung selbst ändert das nichts. Der Shop stellt seine Rechnungen selbst aus — fragen Sie dort nach, wenn Sie sie brauchen.', 'saldofest' ), __( 'Noch keine Rechnung', 'saldofest' ), 404 );
		}
		self::seite( __( 'Zu dieser Bestellung gibt es noch keine Rechnung. An der Bestellung selbst ändert das nichts. Eine Rechnung entsteht, sobald die Bestellung bezahlt ist — sehen Sie später noch einmal nach, oder fragen Sie im Shop nach.', 'saldofest' ), __( 'Noch keine Rechnung', 'saldofest' ), 404 );
	}

	/**
	 * Eine Kundin hat eine Rechnung gesucht, deren Datei im Archiv fehlt: Protokoll und Hinweis, sofort (LGP-5152-012).
	 *
	 * Die Pruefsummen-Runde findet das erst im Tageslauf; die Frage „liegt die Datei da?“ stellt diese Tuer ohnehin bei
	 * jedem Aufruf - die Antwort wurde nur weggeworfen. Einmal je Rechnung und Tag eine Zeile der Stufe `error` (sie
	 * geht in die Diagnosedatei), und die Nummer steht im Hinweis oben in der Verwaltung, bis die Datei wieder da ist.
	 *
	 * @param array<string, mixed> $row Zeile aus `saldofest_invoices`.
	 */
	private static function datei_fehlt( array $row ): void {
		$id = (int) ( $row['id'] ?? 0 );
		if ( 0 === $id ) {
			return;
		}
		$liste = get_option( self::OHNE_DATEI, array() );
		$liste = is_array( $liste ) ? $liste : array();
		if ( ! isset( $liste[ $id ] ) ) {
			$liste[ $id ] = (string) ( $row['number'] ?? '' );
			update_option( self::OHNE_DATEI, array_slice( $liste, -20, null, true ), false );
		}
		if ( false === get_transient( 'saldofest_kundentuer_fehlt_' . $id ) ) {
			set_transient( 'saldofest_kundentuer_fehlt_' . $id, 1, DAY_IN_SECONDS );
			\Saldofest\Log::error( 'invoice_customer_no_file', 'A customer asked for an invoice whose file is not in the archive.', array( 'invoice' => $id ) );
		}
	}

	/**
	 * Der Hinweis in der Verwaltung: welche Rechnungen eine Kundin vergeblich gesucht hat (LGP-6101-004, LGP-5152-012).
	 *
	 * Er raeumt sich selbst: Liegt eine Datei wieder im Archiv (die Sicherung ist zurueckgespielt), faellt ihre Nummer
	 * heraus - ohne Tageslauf.
	 */
	public static function fehlende_dateien_hinweis(): void {
		if ( ! current_user_can( \Saldofest\Plugin::CAPABILITY ) ) {
			return;
		}
		$liste = get_option( self::OHNE_DATEI, array() );
		if ( ! is_array( $liste ) || array() === $liste ) {
			return;
		}
		$offen = array();
		foreach ( array_keys( $liste ) as $id ) {
			$row = InvoicesRepo::find( (int) $id );
			if ( null !== $row && null === Storage::open( is_string( $row['pdf_path'] ?? null ) ? $row['pdf_path'] : null ) ) {
				$offen[ (int) $id ] = (string) $row['number'];
			}
		}
		if ( count( $offen ) !== count( $liste ) ) {
			if ( array() === $offen ) {
				delete_option( self::OHNE_DATEI );
			} else {
				update_option( self::OHNE_DATEI, $offen, false );
			}
		}
		if ( array() === $offen ) {
			return;
		}
		echo '<div class="notice notice-warning" lang="de"><p>' . esc_html(
			sprintf(
				/* translators: %s: comma separated invoice numbers */
				_n(
					'Ein Kunde hat im Kundenkonto die Rechnung %s gesucht, aber ihre Datei fehlt im Rechnungsarchiv. Die Rechnung bleibt gültig und gebucht – fehlt die Datei dauerhaft, ist das ein Buchführungsmangel. Holen Sie die Datei aus der Sicherung Ihres Rechnungsarchivs zurück; dieser Hinweis verschwindet, sobald die Datei wieder da ist.',
					'Kunden haben im Kundenkonto die Rechnungen %s gesucht, aber ihre Dateien fehlen im Rechnungsarchiv. Die Rechnungen bleiben gültig und gebucht – fehlen die Dateien dauerhaft, ist das ein Buchführungsmangel. Holen Sie die Dateien aus der Sicherung Ihres Rechnungsarchivs zurück; dieser Hinweis verschwindet, sobald die Dateien wieder da sind.',
					count( $offen ),
					'saldofest'
				),
				implode( ', ', $offen )
			)
		) . '</p></div>';
	}
}
