<?php
/**
 * Invoice delivery via wp_mail (Blaupause 5.9.9, F-E03).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Export\Storage;
use Saldofest\Log;
use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Two delivery ways: attached to the WooCommerce order confirmation
 * (default) or as a separate mail. A cancellation always takes the second
 * way, because the order mails have long been sent by the time it exists.
 * A failed dispatch never invalidates the invoice - the number stays
 * consumed, the send is repeatable.
 */
final class Delivery {

	/**
	 * Die Kundenmails von WooCommerce und verbreiteten Erweiterungen, die eine Rechnung tragen duerfen (Paket 4,
	 * LGP-0231-004, LGP-0418-007).
	 *
	 * Bis Paket 4 waren es drei Kennungen. WooCommerce Subscriptions nimmt fuer Verlaengerungen und Wechsel genau diese
	 * Kernmails aus dem Spiel und schickt eigene; Germanized schickt zum Zahlungseingang „Zahlung erhalten“ statt der
	 * zweiten „In Bearbeitung“-Mail. Keine davon trug die Rechnung - sie kam Minuten spaeter als zweite Mail, und ohne
	 * laufenden WP-Cron nie. Weitere Kennungen meldet ein Shop ueber den Filter `saldofest_rechnungs_mails` an.
	 *
	 * @var array<int, string>
	 */
	public const RECHNUNGS_MAILS = array(
		'customer_processing_order',
		'customer_completed_order',
		'customer_invoice',
		'customer_paid_for_order',
		'customer_processing_renewal_order',
		'customer_completed_renewal_order',
		'customer_completed_switch_order',
	);

	/** Die eine Mail, die der Haendler selbst ausloest („Rechnung/Bestelldetails an Kunden senden“) - sie traegt immer. */
	private const VOM_HAENDLER = 'customer_invoice';

	/** Unterordner des Archivs fuer Anhaenge mit sauberem Namen (Paket 4, LGP-0231-003). */
	private const VERSAND = 'versand';

	/** Wie lange eine Versandkopie liegen bleibt: lang genug fuer jede Warteschlange eines Mail-Plugins. */
	private const VERSAND_HALTEN_S = 24 * 3600;

	/**
	 * F-E03 - der Satz, solange die Leiter aus Blaupause 6.1 noch laeuft.
	 *
	 * BEFUND R-018/R-072 / P-5-036: Die drei Zustellungssaetze dieser Klasse
	 * standen als rohe Zeichenketten - zwei als `const`, eine mitten im
	 * Aufruf. Eine `const` kann `__()` nicht aufrufen, also waren sie aus dem
	 * Uebersetzer heraus unerreichbar. Alle sind Methoden.
	 *
	 * Paket 4 (LGP-6011-020): Hier stand „Danach finden Sie ihn hier als Aufgabe“. Eine Aufgabe entstand nirgends; die
	 * Rechnung stand nach der letzten Sprosse nur mit „Zustellung fehlgeschlagen“ in der Liste. Was nach der Leiter gilt,
	 * sagt `failed_final_sentence()`.
	 */
	public static function failed_sentence(): string {
		return __( 'Der E-Mail-Versand wurde vom Server abgelehnt. Die Rechnung bleibt gültig — Saldofest wiederholt den Versand automatisch (nach 15 Minuten und nach 2 Stunden). Sie können die Datei jederzeit herunterladen.', 'saldofest' );
	}

	/**
	 * F-E03 nach der letzten Sprosse: Jetzt ist der Haendler dran - und der Satz sagt womit (Paket 4, LGP-6011-020).
	 */
	public static function failed_final_sentence(): string {
		return __( 'Der E-Mail-Versand wurde vom Server abgelehnt, auch bei den automatischen Wiederholungen. Die Rechnung bleibt gültig, und Saldofest versucht es nicht mehr von selbst. Prüfen Sie die E-Mail-Adresse der Bestellung und den Mailversand Ihres Shops und wählen Sie danach „Erneut senden“ – die Datei können Sie jederzeit herunterladen.', 'saldofest' );
	}

	/**
	 * Befund G9-10 - der Satz für den Händler, wenn die Datei fehlt.
	 *
	 * Nicht auf die F-E03-Leiter: Eine Datei, die nicht im Archiv liegt,
	 * liegt auch in 15 Minuten nicht dort. Wiederholen hiesse hier, dem
	 * Händler zweimal dasselbe zu verschweigen.
	 *
	 * Paket 4 (LGP-6011-020): Hier stand „Erzeugen Sie das Dokument zu dieser Bestellung neu“. Diese Handlung gibt es
	 * nicht - eine ausgestellte Rechnung entsteht nicht ein zweites Mal. Den Weg nennt die Downloadtuer des Haendlers
	 * seit jeher: die Sicherung des Rechnungsverzeichnisses.
	 */
	public static function missing_file_sentence(): string {
		return __( 'Die Rechnungsdatei ist im Rechnungsarchiv des Shops nicht auffindbar, deshalb wurde keine Mail verschickt. Die Rechnung bleibt gültig und ihre Nummer vergeben — nur Ihr Kunde hat sie nicht erhalten. Holen Sie die Datei aus der Sicherung Ihres Rechnungsarchivs zurück und wählen Sie danach „Erneut senden“.', 'saldofest' );
	}

	/**
	 * Befund R-018/R-072 - keine Empfaengeradresse an der Bestellung.
	 *
	 * Der alte Satz war „Die Bestellung enthält keine E-Mail-Adresse." und
	 * damit zu Ende. Er beantwortete genau eine der drei Fragen: WAS ist
	 * passiert. Offen blieb das, was den Haendler in diesem Moment wirklich
	 * beschaeftigt - ob die Rechnungsnummer verbrannt ist und ob er etwas tun
	 * kann. Beides steht jetzt da, und der Handgriff ist derselbe Knopf, den
	 * die Rechnungsliste daneben traegt.
	 *
	 * Paket 4 (LGP-0407-002): Hier stand „erstellt“ - eine Rechnung mit Nummer wird ausgestellt (Wortschatz).
	 */
	public static function no_recipient_sentence(): string {
		return __( 'Die Bestellung enthält keine E-Mail-Adresse. Die Rechnung ist ausgestellt und gültig — nur zustellen lässt sie sich nicht, und Saldofest versucht es nicht von selbst erneut. Tragen Sie die Adresse in der Bestellung nach; danach geht sie mit „Erneut senden“ hinaus.', 'saldofest' );
	}

	/**
	 * Hook the attachment filter for the order-confirmation way.
	 */
	public static function register(): void {
		add_filter( 'woocommerce_email_attachments', array( self::class, 'attach_to_order_email' ), 10, 3 );
		// Befund A5-7: WordPress sagt selbst, ob eine Mail hinausging.
		// Paket 4 (LGP-0231-009): `wp_mail_failed` gibt es seit WordPress 4.4, `wp_mail_succeeded` seit 5.9 - hier
		// stand, beide gebe es ab 5.4. Die Untergrenze der Matrix ist 6.5; beide sind also da.
		add_action( 'wp_mail_succeeded', array( self::class, 'on_mail_succeeded' ) );
		add_action( 'wp_mail_failed', array( self::class, 'on_mail_failed' ) );
		// Befund C9a-5: ... und der dritte Fall, in dem WordPress schweigt.
		// Siehe `on_pre_wp_mail()`.
		add_filter( 'pre_wp_mail', array( self::class, 'on_pre_wp_mail' ), PHP_INT_MAX, 2 );
		// Paket 4 (LGP-0231-002): ... und der vierte, in dem WordPress gar nicht gefragt wird. Siehe `on_wc_mail_sent()`.
		add_action( 'woocommerce_email_sent', array( self::class, 'on_wc_mail_sent' ), 10, 3 );
		// Paket 4 (LGP-0427-008): Die Bestellmail sagt, dass die Rechnung beiliegt.
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'hinweis_in_bestellmail' ), 20, 4 );
		// Paket 4 (LGP-0231-003): Die Versandkopien raeumt Saldofest selbst - mit dem stuendlichen Zustellnetz.
		add_action( DeliverySweep::CRON_HOOK, array( self::class, 'versandkopien_lauf' ) );
	}

	/**
	 * Invoices whose files were just handed to a mail that is still
	 * being assembled: id => attached path (Befund A5-7).
	 *
	 * @var array<int, string>
	 */
	private static array $awaiting = array();

	/**
	 * Zu welcher Bestellung eine erwartete Rechnung gehoert: id => Bestellung (Paket 4, LGP-0231-002).
	 *
	 * @var array<int, int>
	 */
	private static array $awaiting_order = array();

	/**
	 * Die Kundenmails, die eine Rechnung tragen duerfen - mit den Ergaenzungen des Shops.
	 *
	 * @return array<int, string>
	 */
	private static function rechnungs_mails(): array {
		$liste = self::RECHNUNGS_MAILS;
		if ( function_exists( 'apply_filters' ) ) {
			$liste = apply_filters( 'saldofest_rechnungs_mails', $liste );
		}
		return array_values( array_map( 'strval', is_array( $liste ) ? $liste : self::RECHNUNGS_MAILS ) );
	}

	/**
	 * Darf diese Mail die Rechnung tragen? (Paket 4, LGP-5152-001, LGP-5159-006)
	 *
	 * Eine Bestellung, die den gewoehnlichen Weg „in Bearbeitung → abgeschlossen“ geht, bekam dieselbe Rechnung zweimal -
	 * und der Rechnungseingang eines Geschaeftskunden las sie zweimal ein. Die Rechnung haengt jetzt an der ERSTEN
	 * Kundenmail nach der Ausstellung; die Mail, die der Haendler selbst ausloest, traegt sie immer.
	 *
	 * @param string             $email_id Kennung der WooCommerce-Mail.
	 * @param string             $status   Versandstand der Rechnung (`not_sent`, `sent`, `failed`).
	 * @param array<int, string> $mails Kennungen, die eine Rechnung tragen duerfen.
	 */
	public static function anhang_erlaubt( string $email_id, string $status, array $mails ): bool {
		if ( ! in_array( $email_id, $mails, true ) ) {
			return false;
		}
		return self::VOM_HAENDLER === $email_id || 'sent' !== $status;
	}

	/**
	 * Welche Rechnung diese Mail zu dieser Bestellung tragen wuerde - oder null.
	 *
	 * Eine Antwort fuer zwei Fragen: den Anhang selbst (`attach_to_order_email()`) und den Satz im Text der Mail
	 * (`hinweis_in_bestellmail()`), der VOR dem Anhang entsteht - WooCommerce baut erst den Text, dann den Umschlag.
	 *
	 * @param string    $email_id Kennung der WooCommerce-Mail.
	 * @param \WC_Order $order    Die Bestellung.
	 * @return array{row: array<string, mixed>, pdf: string, xml: string|null}|null
	 */
	private static function anhang_fuer( string $email_id, \WC_Order $order ): ?array {
		// Bauplan „Richtiger Shop“, E3: Eine Kopie hängt keine Rechnung des
		// echten Shops an eine Mail an dessen Käufer. Die Zeile bleibt
		// unbeansprucht, und nach der Bestätigung holt der Feger sie nach.
		if ( \Saldofest\Installation::angehalten() ) {
			return null;
		}
		if ( ! in_array( $email_id, self::rechnungs_mails(), true ) ) {
			return null;
		}
		$settings = InvoiceSettings::all();
		if ( ! InvoiceSettings::active() || true !== ( $settings['delivery']['attach_to_order_email'] ?? true ) ) {
			return null;
		}
		// Paket 4 (LGP-0295-011): Hat die Kundschaft eine eigene Rechnungsadresse, geht die Rechnung als eigene Mail
		// dorthin - nicht an die Bestellmail, die an die Person geht, die bestellt hat.
		if ( '' !== self::rechnungsadresse( $order ) ) {
			return null;
		}
		// Befund A1-18, one branch further than the export: this used to take
		// the newest `invoice` row without looking for the cancellation next
		// to it, so a customer whose invoice had been withdrawn received it
		// again, from the shop, headed "Ihre Rechnung". The cancellation
		// document has its own dispatch (`send()` below).
		$row = InvoicesRepo::in_force( InvoicesRepo::for_order( $order->get_id() ) );
		if ( null === $row || ! self::anhang_erlaubt( $email_id, (string) $row['delivery_status'], self::rechnungs_mails() ) ) {
			return null;
		}
		// Befund A11-01: Ein Anhang verlaesst den Server. Was angehaengt wird,
		// liegt nachweislich im Archiv.
		$pdf = Storage::open( is_string( $row['pdf_path'] ?? null ) ? (string) $row['pdf_path'] : null );
		if ( null === $pdf ) {
			return null;
		}
		// XRechnung ships PDF and XML together (5.9.9).
		//
		// Befund G9-10: ... zusammen, oder gar nicht. Die XML ist der
		// Begleiter des lesbaren Dokuments, nicht sein Ersatz - ohne PDF
		// bekaeme der Kunde eine Datei, die er nicht oeffnen kann, und die
		// Zeile bliebe trotzdem unbeansprucht.
		$xml = Storage::open( is_string( $row['xml_path'] ?? null ) ? (string) $row['xml_path'] : null );
		return array(
			'row' => $row,
			'pdf' => $pdf,
			'xml' => InvoicesRepo::FORMAT_XRECHNUNG === $row['format'] ? $xml : null,
		);
	}

	/**
	 * Append invoice files to the customer order mails (default way).
	 *
	 * Die Liste trägt gemischte Schlüssel: was andere Erweiterungen
	 * angehängt haben, oft mit Zahlenschlüsseln - und unsere beiden Dateien
	 * unter dem Namen, den der Kunde lesen soll (Befund G9-09).
	 *
	 * @param array<int|string, string> $attachments Existing attachments.
	 * @param string                    $email_id    WooCommerce email id.
	 * @param mixed                     $order       The order object (or other context).
	 * @return array<int|string, string>
	 */
	public static function attach_to_order_email( $attachments, $email_id, $order ) {
		if ( ! is_array( $attachments ) ) {
			$attachments = array();
		}
		if ( ! $order instanceof \WC_Order ) {
			return $attachments;
		}
		$anhang = self::anhang_fuer( (string) $email_id, $order );
		if ( null === $anhang ) {
			return $attachments;
		}
		$row      = $anhang['row'];
		$pdf_name = self::attachment_name( (string) $row['number'], 'pdf' );
		$pdf      = self::versandkopie( $anhang['pdf'], $pdf_name );

		$attachments[ $pdf_name ] = $pdf;
		if ( null !== $anhang['xml'] ) {
			$xml_name                 = self::attachment_name( (string) $row['number'], 'xml' );
			$attachments[ $xml_name ] = self::versandkopie( $anhang['xml'], $xml_name );
		}
		// Befund A5-7: Hier stand `delivery_status = 'sent'`. Dieser
		// Filter laeuft, waehrend WooCommerce die Mail ZUSAMMENBAUT -
		// sie ist noch nicht abgeschickt, und ob `wp_mail` sie annimmt,
		// steht erst danach fest. Ein spaeteres `false` korrigierte
		// nichts: Die Rechnung galt als zugestellt, und die Haendlerin
		// hatte keinen Grund nachzusehen.
		//
		// Gemerkt wird deshalb nur die Absicht; entschieden wird in
		// `on_mail_succeeded`, `on_mail_failed`, `on_pre_wp_mail` oder
		// `on_wc_mail_sent` - je nachdem, welcher Weg diesmal genommen wird.
		//
		// Derselbe Wert, den der Anhang traegt: `claim()` vergleicht ihn
		// Zeichen fuer Zeichen gegen die Anhangsliste.
		self::$awaiting[ (int) $row['id'] ]       = $pdf;
		self::$awaiting_order[ (int) $row['id'] ] = $order->get_id();
		return $attachments;
	}

	/**
	 * Der Name, den der Kunde im Postfach liest (Befund G9-09).
	 *
	 * Im Archiv trägt jede Datei seit Blaupause 4.3 einen Zufallsblock,
	 * damit ihr Weg nicht erratbar ist (`Storage::random_suffix()`).
	 * Angehängt wurde bis hierher der PFAD, und PHPMailer nimmt davon
	 * `basename()`: Im Postfach des Kunden - und in dem Ordner, den seine
	 * Kanzlei später durchsieht - lag `RE-2026-0001-k3n8fq2wzp.pdf`. Das ist
	 * der meistgesehene Gegenstand dieses Produkts, und er trug einen
	 * sinnlosen Zeichenblock.
	 *
	 * Gereinigt wird mit `sanitize_file_name()` - dieselbe Regel, die die
	 * beiden Downloadtüren seit A09-09 benutzen, damit dieselbe Rechnung an
	 * allen drei Türen denselben Namen trägt.
	 *
	 * @param string $number    Rechnungsnummer.
	 * @param string $extension Dateiendung ohne Punkt.
	 */
	public static function attachment_name( string $number, string $extension ): string {
		$safe = sanitize_file_name( $number );
		// Eine Nummer, von der nichts übrig bleibt, ergäbe `.pdf` - unter
		// Unix eine versteckte Datei ohne Namen.
		return ( '' === $safe ? 'Rechnung' : $safe ) . '.' . $extension;
	}

	/**
	 * Eine Kopie unter dem Namen, den der Kunde lesen soll - fuer jeden Mailer (Paket 4, LGP-0231-003).
	 *
	 * Bis Paket 4 trug den sauberen Namen nur der SCHLUESSEL der Anhangsliste. Den liest der Kern von WordPress seit 6.2
	 * (Paket 4, LGP-0231-009: hier stand die Fassung 5.6) und wer ihn nachbaut; Mailgun im API-Modus und WP Offload SES nehmen
	 * `basename()` des Pfads - und im Postfach lag wieder `RE-2026-00001-k3n8fq2wzp.pdf`. Jetzt traegt auch der Pfad den
	 * Namen: eine Kopie in einem Ordner mit Zufallsnamen unter dem geschuetzten Archiv, die `versandkopien_raeumen()`
	 * nach einem Tag wieder entfernt - lang genug fuer die Warteschlange eines Mail-Plugins.
	 *
	 * Gelingt die Kopie nicht (voller Speicher, ein Recht), geht das Original - unter seinem Schluessel wie bisher.
	 *
	 * @param string $quelle Gepruefter Pfad im Archiv (`Storage::open()`).
	 * @param string $name   Gewuenschter Dateiname.
	 */
	private static function versandkopie( string $quelle, string $name ): string {
		try {
			$ordner = Storage::dir( self::VERSAND . '/' . strtolower( Storage::random_suffix() ) );
		} catch ( \RuntimeException $error ) {
			Log::warn( 'invoice_delivery_copy_failed', 'No clean-named copy for the attachment: ' . $error->getMessage() );
			return $quelle;
		}
		$ziel = $ordner . '/' . $name;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- a local copy inside the protected archive; WP_Filesystem adds nothing on the mail path.
		if ( ! @copy( $quelle, $ziel ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the failure is answered below.
			Log::warn( 'invoice_delivery_copy_failed', 'The clean-named copy of an attachment could not be written.' );
			return $quelle;
		}
		return $ziel;
	}

	/**
	 * Der stuendliche Lauf des Zustellnetzes raeumt die Versandkopien (eine Aktion gibt nichts zurueck).
	 */
	public static function versandkopien_lauf(): void {
		self::versandkopien_raeumen();
	}

	/**
	 * Versandkopien, die aelter als einen Tag sind, entfernen - eine Heilung ohne fremde Hand (CLAUDE.md §10).
	 *
	 * @param int|null $now Uhr, fuer Proben einstellbar.
	 * @return int Wie viele Ordner entfernt wurden.
	 */
	public static function versandkopien_raeumen( $now = null ): int {
		$root = Storage::root();
		if ( null === $root ) {
			return 0;
		}
		$basis = $root . '/' . self::VERSAND;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_dir -- WP_Filesystem is not available on the cron path.
		if ( ! is_dir( $basis ) ) {
			return 0;
		}
		$grenze   = ( is_int( $now ) ? $now : time() ) - self::VERSAND_HALTEN_S;
		$entfernt = 0;
		// `scandir()` statt `glob()`: GLOB_BRACE fehlt auf manchen Systemen (musl), und Schutzdateien beginnen mit einem Punkt.
		foreach ( self::eintraege_in( $basis ) as $name ) {
			$pfad = $basis . '/' . $name;
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_dir -- see above.
			if ( ! is_dir( $pfad ) || ! Storage::is_inside( $pfad, array( $basis ) ) ) {
				continue;
			}
			$zeit = @filemtime( $pfad ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a folder that vanished meanwhile is no error.
			if ( false === $zeit || $zeit > $grenze ) {
				continue;
			}
			foreach ( self::eintraege_in( $pfad ) as $datei ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_file -- see above.
				if ( is_file( $pfad . '/' . $datei ) ) {
					wp_delete_file( $pfad . '/' . $datei );
				}
			}
			// Der Ordner, den dieses Plugin angelegt hat, jetzt leer; einer, der es noch nicht ist, bleibt fuer den naechsten Lauf.
			if ( @rmdir( $pfad ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- see above.
				++$entfernt;
			}
		}
		return $entfernt;
	}

	/**
	 * Die Namen in einem Ordner, ohne `.` und `..`.
	 *
	 * @param string $ordner Pfad.
	 * @return array<int, string>
	 */
	private static function eintraege_in( string $ordner ): array {
		$namen = @scandir( $ordner ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions -- an unreadable folder is answered with an empty list; WP_Filesystem is not available on the cron path.
		return false === $namen ? array() : array_values( array_diff( $namen, array( '.', '..' ) ) );
	}

	/**
	 * The F-E03 ladder from Blaupause 6.1: 15 minutes, then 2 hours, then
	 * it is the merchant's turn (Befund A5-7).
	 *
	 * Pure, so the rule that did not exist at all can be tested by value.
	 * Returns the seconds until the next attempt, or null when the ladder is
	 * done.
	 *
	 * @param int $attempts How many sends have been refused so far, this one included.
	 */
	public static function retry_delay( int $attempts ): ?int {
		// Woertlich die zwei Sprossen aus 6.1: 15 Minuten, dann 2 Stunden.
		// Als Zahlen, nicht als WordPress-Konstanten - die Regel soll ohne
		// WordPress-Laufzeit pruefbar sein, so wie jede andere reine Regel
		// dieses Plugins.
		$rungs = array( 15 * 60, 2 * 3600 );
		return $rungs[ $attempts - 1 ] ?? null;
	}

	/**
	 * Was ein abgelehnter Versand an der Zeile aendert - oder null fuer „nichts“ (Paket 4, LGP-5152-004).
	 *
	 * Bis Paket 4 zaehlte „Erneut senden“ in dieselbe Spalte wie die automatische Leiter. Zwei Klicks bei einer Stoerung
	 * des Mailanbieters - der natuerliche Reflex - beendeten die Selbstheilung, und die Meldung sagte im selben Augenblick
	 * „Saldofest versucht es außerdem selbst weiter“. Jetzt zaehlen nur die automatischen Versuche:
	 *
	 *   - automatisch (Bestellmail, Zustellnetz): die naechste Sprosse;
	 *   - von Hand, waehrend die Leiter laeuft: Zaehler und Termin bleiben;
	 *   - von Hand, bevor sie lief: sie beginnt mit der ersten Sprosse;
	 *   - von Hand an eine schon versendete Rechnung: nichts - sie WURDE zugestellt, und die Liste darf nicht
	 *     „fehlgeschlagen“ zeigen, weil eine Wiederholung scheiterte.
	 *
	 * @param array<string, mixed> $row         Die Zeile vor dem Versuch.
	 * @param bool                 $automatisch Ob der Versuch von der Leiter selbst kam.
	 * @param string               $grund       Der Satz fuer den Haendler, wenn die Leiter weiterlaeuft.
	 * @param int                  $now         Uhr.
	 * @return array<string, mixed>|null
	 */
	public static function nach_fehlschlag( array $row, bool $automatisch, string $grund, int $now ): ?array {
		$status   = (string) ( $row['delivery_status'] ?? 'not_sent' );
		$versuche = (int) ( $row['delivery_attempts'] ?? 0 );
		$termin   = $row['delivery_next_attempt_at'] ?? null;
		if ( ! $automatisch && 'sent' === $status ) {
			return null;
		}
		if ( $automatisch ) {
			++$versuche;
			$abstand = self::retry_delay( $versuche );
			$termin  = null === $abstand ? null : gmdate( 'Y-m-d H:i:s', $now + $abstand );
		} elseif ( 0 === $versuche ) {
			$termin = gmdate( 'Y-m-d H:i:s', $now + (int) self::retry_delay( 1 ) );
		}
		return array(
			'delivery_status'          => 'failed',
			'delivery_error'           => null === $termin ? self::failed_final_sentence() : $grund,
			'delivery_attempts'        => $versuche,
			'delivery_next_attempt_at' => null === $termin ? null : (string) $termin,
		);
	}

	/**
	 * Record a refused send (F-E03).
	 *
	 * @param int  $invoice_id  Invoice row id.
	 * @param bool $automatisch Ob der Versuch von der Leiter selbst kam.
	 */
	private static function mark_failed( int $invoice_id, bool $automatisch ): void {
		$row = InvoicesRepo::find( $invoice_id );
		if ( null === $row ) {
			return;
		}
		$felder = self::nach_fehlschlag( $row, $automatisch, self::failed_sentence(), time() );
		if ( null !== $felder ) {
			InvoicesRepo::update_delivery( $invoice_id, $felder );
		}
	}

	/**
	 * Die Rechnung ist versendet - mit Zeitpunkt und Empfaenger.
	 *
	 * Paket 4 (LGP-0231-014): Der Empfaenger geht mit. Die Detailansicht nannte bis hierher die Adresse, die die
	 * Bestellung HEUTE traegt - nach einer berichtigten Adresse die falsche. Die Spalte dafuer legt Schema 20 an.
	 *
	 * @param int    $invoice_id Invoice row id.
	 * @param string $empfaenger Adresse, an die die Mail ging, oder ''.
	 */
	private static function mark_sent( int $invoice_id, string $empfaenger ): void {
		InvoicesRepo::update_delivery(
			$invoice_id,
			array(
				'delivery_status' => 'sent',
				'delivered_at'    => gmdate( 'Y-m-d H:i:s' ),
				'delivered_to'    => $empfaenger,
			)
		);
	}

	/**
	 * Die Adresse(n) einer Mail als Text - aus dem, was `wp_mail()` bekam.
	 *
	 * @param mixed $to Ein String oder eine Liste.
	 */
	private static function empfaenger_aus( $to ): string {
		$liste = is_array( $to ) ? $to : explode( ',', (string) $to );
		return implode( ', ', array_filter( array_map( 'trim', array_map( 'strval', $liste ) ) ) );
	}

	/**
	 * WordPress accepted the mail: everything it carried is delivered.
	 *
	 * @param array<string, mixed> $mail_data What wp_mail() was called with.
	 */
	public static function on_mail_succeeded( $mail_data ): void {
		$mail_data = is_array( $mail_data ) ? $mail_data : array();
		foreach ( self::claim( $mail_data ) as $invoice_id ) {
			self::mark_sent( $invoice_id, self::empfaenger_aus( $mail_data['to'] ?? '' ) );
		}
	}

	/**
	 * WordPress refused the mail: F-E03 for everything it carried.
	 *
	 * Paket 4 (LGP-5152-004): mit der Antwort des Mailers im Protokoll. Die Meldung nach „Erneut senden“ schickt den
	 * Haendler dorthin, und dort stand bis hierher nur „Eine Rechnungsmail wurde vom Mailversand abgelehnt“ - ohne den
	 * einen Satz, der die Ursache nennt (Zugangsdaten, SPF, Groesse des Anhangs).
	 *
	 * @param mixed $error WP_Error carrying the mail data.
	 */
	public static function on_mail_failed( $error ): void {
		$data = is_object( $error ) && method_exists( $error, 'get_error_data' ) ? $error->get_error_data() : array();
		foreach ( self::claim( is_array( $data ) ? $data : array() ) as $invoice_id ) {
			self::mark_failed( $invoice_id, true );
			Log::warn(
				'invoice_delivery_failed',
				'The order mail carrying the invoice was refused (F-E03).',
				array(
					'invoice' => $invoice_id,
					'reason'  => self::mailer_grund( $error ),
				)
			);
		}
	}

	/**
	 * Die Antwort des Mailers - ohne Adressen, ohne Ueberlaenge (Paket 4, LGP-5152-004).
	 *
	 * Das Protokoll traegt keine Kundendaten; eine SMTP-Antwort nennt aber oft die Adresse („Invalid address: (to):
	 * max@…“). Die wird ersetzt, bevor der Satz gespeichert wird.
	 *
	 * @param mixed $error WP_Error oder etwas anderes.
	 */
	public static function mailer_grund( $error ): string {
		$text = is_object( $error ) && method_exists( $error, 'get_error_message' ) ? (string) $error->get_error_message() : '';
		$text = (string) preg_replace( '/[^\s<>()"\',;:]+@[^\s<>()"\',;:]+/u', '<Adresse>', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 200, 'UTF-8' ) : substr( $text, 0, 200 );
	}

	/**
	 * Ein Mailer hat fuer `wp_mail()` geantwortet (Befund C9a-5).
	 *
	 * `wp_mail()` fragt zuerst `pre_wp_mail`. Gibt dort irgendwer etwas
	 * anderes als `null` zurueck, kehrt die Funktion SOFORT mit diesem Wert
	 * zurueck - ohne `wp_mail_succeeded` und ohne `wp_mail_failed`
	 * (wp-includes/pluggable.php).
	 *
	 * Bis hierher hiess das fuer eine Rechnung: Der Anhangsweg legte sie der
	 * Bestellbestaetigung bei, die ging hinaus, aber keiner der beiden Haken
	 * meldete sich - die Zeile blieb `not_sent`, und der Zustellfeger schickte
	 * sie nach der Schonfrist ein zweites Mal als eigene Mail.
	 *
	 * Den Ausgang gibt es: Er steht in genau diesem Rueckgabewert. Dieser
	 * Filter haengt sich als LETZTER an (`PHP_INT_MAX`), liest, was der Mailer
	 * geantwortet hat, und gibt ihn unveraendert weiter. Er entscheidet
	 * nichts, er sieht nur zu.
	 *
	 * Bleibt `$short_circuit` null, hat niemand geantwortet: Dann sendet
	 * WordPress selbst, und die beiden Haken sind zustaendig.
	 *
	 * @param mixed                $short_circuit Was ein frueherer Filter geantwortet hat, oder null.
	 * @param array<string, mixed> $atts          Die Argumente von wp_mail().
	 * @return mixed Unveraendert `$short_circuit`.
	 */
	public static function on_pre_wp_mail( $short_circuit, $atts = array() ) {
		if ( null === $short_circuit ) {
			return $short_circuit;
		}
		$atts    = is_array( $atts ) ? $atts : array();
		$carried = self::claim( $atts );
		if ( array() === $carried ) {
			return $short_circuit;
		}
		// Ein Mailer meldet `false`, wenn er die Mail nicht losbekommt. Alles
		// andere als false ist die Zusage, sie uebernommen zu haben - dieselbe
		// Lesart, die `wp_mail()` seinem eigenen Aufrufer weitergibt.
		if ( false === $short_circuit ) {
			foreach ( $carried as $invoice_id ) {
				self::mark_failed( $invoice_id, true );
				Log::warn( 'invoice_delivery_failed', 'The mail plugin handling wp_mail refused the invoice mail (F-E03).', array( 'invoice' => $invoice_id ) );
			}
			return $short_circuit;
		}
		foreach ( $carried as $invoice_id ) {
			self::mark_sent( $invoice_id, self::empfaenger_aus( $atts['to'] ?? '' ) );
		}
		return $short_circuit;
	}

	/**
	 * WooCommerce meldet, dass seine Mail hinaus ist - auch wenn `wp_mail()` nicht der Kern war (Paket 4, LGP-0231-002).
	 *
	 * Die drei Haken oben gehoeren dem Kern-`wp_mail()`. Ein Mail-Plugin, das `wp_mail()` ERSETZT und selbst einreiht (WP
	 * Offload SES), loest keinen davon aus: Die Rechnung blieb `not_sent`, und sechs Minuten spaeter schickte das
	 * Zustellnetz sie ein zweites Mal - bei jeder Bestellung. WooCommerce selbst sagt nach jedem Versand, wie er ausging
	 * (`WC_Email::send()` → `woocommerce_email_sent`). Was die Kernhaken schon beansprucht haben, ist hier nicht mehr
	 * offen; dieser Haken nimmt nur, was niemand gemeldet hat.
	 *
	 * Ein Mail-Plugin, das erst spaeter in einer anderen Anfrage versendet, meldet hier „angenommen“ - mehr weiss kein
	 * Programm in diesem Augenblick; die Liste sagt deshalb „versendet“, nicht „zugestellt“ (LGP-0418-014).
	 *
	 * @param mixed $erfolg   Was `WC_Email::send()` zurueckgab.
	 * @param mixed $email_id Kennung der Mail.
	 * @param mixed $email    Das WC_Email-Objekt.
	 */
	public static function on_wc_mail_sent( $erfolg, $email_id = '', $email = null ): void {
		unset( $email_id );
		if ( ! is_object( $email ) || ! isset( $email->object ) || ! $email->object instanceof \WC_Order ) {
			return;
		}
		$order_id = $email->object->get_id();
		foreach ( self::$awaiting_order as $invoice_id => $bestellung ) {
			if ( $bestellung !== $order_id ) {
				continue;
			}
			unset( self::$awaiting[ $invoice_id ], self::$awaiting_order[ $invoice_id ] );
			if ( false === (bool) $erfolg ) {
				self::mark_failed( (int) $invoice_id, true );
				Log::warn( 'invoice_delivery_failed', 'WooCommerce reports the order mail carrying the invoice as not sent (F-E03).', array( 'invoice' => (int) $invoice_id ) );
				continue;
			}
			$empfaenger = method_exists( $email, 'get_recipient' ) ? (string) $email->get_recipient() : (string) $email->object->get_billing_email();
			self::mark_sent( (int) $invoice_id, $empfaenger );
		}
	}

	/**
	 * Which awaited invoices this mail carried - and they are awaited no more.
	 *
	 * Matched on the attached path, because that is the one thing the filter
	 * put into the mail and the hook hands back. All hooks fire for EVERY
	 * mail the site sends, so without this a newsletter would mark invoices.
	 *
	 * @param array<string, mixed> $mail_data Mail data from the hook.
	 * @return array<int, int> Invoice ids.
	 */
	private static function claim( array $mail_data ): array {
		$attachments = $mail_data['attachments'] ?? array();
		if ( is_string( $attachments ) ) {
			$attachments = array( $attachments );
		}
		if ( ! is_array( $attachments ) || array() === self::$awaiting ) {
			return array();
		}
		$claimed = array();
		foreach ( self::$awaiting as $invoice_id => $pdf_path ) {
			if ( in_array( $pdf_path, $attachments, true ) ) {
				$claimed[] = (int) $invoice_id;
				unset( self::$awaiting[ $invoice_id ], self::$awaiting_order[ $invoice_id ] );
			}
		}
		return $claimed;
	}

	/**
	 * Der Satz im Text der WooCommerce-Mail, die die Rechnung traegt (Paket 4, LGP-0427-008).
	 *
	 * Die Rechnung hing an der Bestellmail, ihr Text schwieg darueber: keine Nummer, kein Wort zur `.xml`, die viele
	 * Mailprogramme als verdaechtig einstufen, kein Weg ins Kundenkonto. Die Saetze, die `body()` dafuer hat, erreichten
	 * nur die eigene Mail. Jetzt stehen sie auch hier - nach der Bestelltabelle, in derselben Mail wie der Anhang.
	 *
	 * @param mixed $order         Die Bestellung.
	 * @param mixed $sent_to_admin Ob die Mail an den Shop geht.
	 * @param mixed $plain_text    Ob die Mail reiner Text ist.
	 * @param mixed $email         Das WC_Email-Objekt.
	 */
	public static function hinweis_in_bestellmail( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		Typografie::drucken( static fn() => self::hinweis_in_bestellmail_inhalt( $order, $sent_to_admin, $plain_text, $email ) );
	}

	/**
	 * What `hinweis_in_bestellmail()` prints; it binds the output (`Typografie::drucken()`).
	 *
	 * @param mixed $order         Die Bestellung.
	 * @param mixed $sent_to_admin Ob die Mail an den Shop geht.
	 * @param mixed $plain_text    Ob die Mail reiner Text ist.
	 * @param mixed $email         Das WC_Email-Objekt.
	 */
	private static function hinweis_in_bestellmail_inhalt( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( true === $sent_to_admin || ! $order instanceof \WC_Order || ! is_object( $email ) || ! isset( $email->id ) ) {
			return;
		}
		$anhang = self::anhang_fuer( (string) $email->id, $order );
		if ( null === $anhang ) {
			return;
		}
		$satz = self::bestellmail_satz(
			(string) $anhang['row']['number'],
			null !== $anhang['xml'],
			self::kontoweg( $order ),
			self::geschaeftlich( $order )
		);
		if ( true === $plain_text ) {
			// Reiner Text: kein HTML, also auch keine HTML-Maskierung - ein „&“ bliebe sonst als „&amp;“ stehen.
			echo "\n" . wp_strip_all_tags( $satz ) . "\n\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plain-text mail body, tags stripped.
			return;
		}
		echo '<p>' . esc_html( $satz ) . '</p>';
	}

	/**
	 * Der Satz fuer die Bestellmail, rein.
	 *
	 * @param string $number        Rechnungsnummer.
	 * @param bool   $with_xml      Ob die XML mitgeht.
	 * @param string $account_url   Weg zur Rechnung im Kundenkonto oder auf der Bestellbestaetigung, oder ''.
	 * @param bool   $geschaeftlich Ob die Kundschaft als Firma bestellt hat.
	 */
	public static function bestellmail_satz( string $number, bool $with_xml, string $account_url, bool $geschaeftlich ): string {
		$teile   = array(
			sprintf(
				/* translators: %s: invoice number */
				__( 'Ihre Rechnung %s liegt dieser E-Mail als PDF bei.', 'saldofest' ),
				$number
			),
		);
		$dateien = self::dateien_satz( $with_xml, $geschaeftlich );
		if ( '' !== $dateien ) {
			$teile[] = $dateien;
		}
		if ( '' !== trim( $account_url ) ) {
			$teile[] = sprintf(
				/* translators: %s: URL of the order in the customer account */
				__( 'Sie finden sie jederzeit auch bei Ihrer Bestellung: %s', 'saldofest' ),
				trim( $account_url )
			);
		}
		return implode( ' ', $teile );
	}

	/**
	 * The lines after "Freundliche Gruesse" (Befund I-6).
	 *
	 * The footer text is the field the merchant already fills in for exactly
	 * this purpose; the company name falls back to the shop title.
	 *
	 * Paket 4 (LGP-0231-019): Ist er leer, steht der Fusszeilentext der WooCommerce-Mails darunter - dort fuehren viele
	 * Shops ihre Pflichtangaben (§ 35a GmbHG, § 37a HGB), und die Bestellbestaetigung daneben traegt sie. Die eigene
	 * Rechnungsmail, jede Stornorechnung, jeder Nachversand gingen bis hierher ohne.
	 */
	private static function signature(): string {
		$issuer  = (array) InvoiceSettings::all()['issuer'];
		$company = trim( (string) ( $issuer['company'] ?? '' ) );
		if ( '' === $company ) {
			$company = \Saldofest\Format::seitentitel();
		}
		$footer = trim( (string) ( $issuer['footer_text'] ?? '' ) );
		if ( '' === $footer ) {
			$footer = self::woo_fusstext( self::woo_fuss_roh() );
		}
		return self::sign_off( $company, $footer );
	}

	/**
	 * Der Fusszeilentext der WooCommerce-Mails, mit aufgeloesten Platzhaltern - oder ''.
	 */
	private static function woo_fuss_roh(): string {
		$roh = (string) get_option( 'woocommerce_email_footer_text', '' );
		if ( '' === trim( $roh ) || self::WOO_FUSS_VORGABE === trim( $roh ) ) {
			return '';
		}
		if ( function_exists( 'WC' ) ) {
			$mailer = WC()->mailer();
			if ( is_object( $mailer ) && method_exists( $mailer, 'replace_placeholders' ) ) {
				return (string) $mailer->replace_placeholders( $roh );
			}
		}
		return $roh;
	}

	/** Der Werkswert des Fusszeilentexts von WooCommerce - ein Hinweis auf WooCommerce, keine Pflichtangabe. */
	private const WOO_FUSS_VORGABE = '{site_title} &mdash; Built with {WooCommerce}';

	/**
	 * Der Fusszeilentext als reiner Text, wie ihn diese Mail braucht (rein, ohne WordPress).
	 *
	 * Die WooCommerce-Mail ist HTML; diese hier ist reiner Text (G9-14). Uebrig bleibt der Wortlaut, ohne Auszeichnung und
	 * mit lesbaren Zeichen statt `&mdash;`. Was nach dem Werkswert aussieht („… Built with WooCommerce“), steht nicht unter
	 * einer Rechnung.
	 *
	 * @param string $text Fusszeilentext mit aufgeloesten Platzhaltern.
	 */
	public static function woo_fusstext( string $text ): string {
		// `strip_tags()` statt `wp_strip_all_tags()`: Die Regel ist rein und laeuft in Proben ohne WordPress; ein Fusszeilentext
		// enthaelt weder Skripte noch Stile, die die WordPress-Fassung zusaetzlich entfernt.
		$text = html_entity_decode( strip_tags( str_ireplace( array( '<br>', '<br/>', '<br />' ), "\n", $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- see above.
		$text = trim( (string) preg_replace( "/[ \t]+/u", ' ', $text ) );
		if ( '' === $text || 1 === preg_match( '/\bBuilt with\b/i', $text ) ) {
			return '';
		}
		return $text;
	}

	/**
	 * Unterschrift und Brieffuss - als zwei verschiedene Dinge (Befund G9-14).
	 *
	 * Der Fusstext ist fuer den FUSS EINES RECHNUNGSBOGENS geschrieben: HRB,
	 * Geschäftsführer, USt-IdNr., Bankverbindung. Unmittelbar unter
	 * „Freundliche Grüße" gesetzt, las er sich wie ein Fremdkörper - als
	 * gehörte die Handelsregisternummer zur Grußformel.
	 *
	 * Der Firmenname bleibt deshalb, wo er hingehört: als Unterschrift unter
	 * dem Gruß. Der Fusstext bekommt davor die Zeile „-- ", den Trenner, den
	 * jedes Mailprogramm seit Jahrzehnten als Signatur liest und einklappt.
	 * Der Text bleibt dabei in der Mail - eingeklappt ist nicht entfernt.
	 *
	 * Rein, damit der Wortlaut ohne WordPress fallen kann.
	 *
	 * @param string $company Firmenname (oder Shop-Titel als Rückfall).
	 * @param string $footer  Rechnungs-Fusstext des Händlers.
	 */
	public static function sign_off( string $company, string $footer ): string {
		$company = trim( $company );
		$footer  = trim( $footer );

		/*
		 * BEFUND B-16a: DER FIRMENNAME STAND ZWEIMAL UNTEREINANDER.
		 *
		 * Der Fusstext IST die Pflichtangabenzeile nach § 35a GmbHG, und die
		 * beginnt fast immer mit der Firma. Der Kunde las:
		 *
		 *     Freundliche Gruesse
		 *     Musterhandel GmbH
		 *     --
		 *     Musterhandel GmbH · Musterstr. 1 · … · HRB 12345 · GF: …
		 *
		 * Faengt der Fusstext mit dem Firmennamen an, traegt er die
		 * Unterschrift bereits; dann faellt die eigene Zeile weg. Faengt er
		 * anders an - „Inhaber: Max Mustermann · USt-IdNr. …" -, bleibt sie
		 * stehen, denn dann unterschreibt niemand.
		 */
		$doppelt = '' !== $company && 0 === stripos( $footer, $company );
		$out     = '' === $company || $doppelt ? '' : "\n" . $company;
		if ( '' !== $footer ) {
			$out .= ( '' === $out ? "\n" : "\n\n-- \n" ) . $footer;
		}
		return $out;
	}

	/**
	 * Der Satz ueber die Dateien im Umschlag - nach dem, was beiliegt, und nach dem, wer liest (Paket 4, LGP-6004-040).
	 *
	 * „Ihre Buchhaltung kann sie ohne Abtippen übernehmen“ ist ein Satz fuer eine Firma. Die meisten Kaeufer eines
	 * WooCommerce-Shops sind Verbraucher - sie haben keine Buchhaltung, und „ZUGFeRD“ ist fuer sie ein Fremdwort in der
	 * Mail ihres Haendlers. Eine Verbraucherin liest deshalb nur, was ihr Umschlag traegt; der Satz zur Maschinenlesbarkeit
	 * geht an Firmenkunden.
	 *
	 * @param bool $with_xml      Ob wirklich eine XML-Datei mitgeht.
	 * @param bool $geschaeftlich Ob die Kundschaft als Firma bestellt hat (Firma oder USt-IdNr. an der Bestellung).
	 */
	private static function dateien_satz( bool $with_xml, bool $geschaeftlich ): string {
		if ( $with_xml ) {
			// „Sie liegt zweimal bei" hiesse es beinahe - nur steht im
			// Stornosatz davor eine zweite Rechnung, und das Fürwort zeigte
			// dann auf die falsche. Ein Satz, der in beiden Fällen gilt,
			// nennt seinen Gegenstand.
			return $geschaeftlich
				// Paket 4 (LGP-0427-001): Seit das PDF dieselbe XRechnung eingebettet traegt, ist es EINE E-Rechnung in zwei
				// Formen - der Satz sagt, dass sie nur einmal eingelesen wird.
				? __( 'Das Dokument liegt zweimal bei: als PDF zum Lesen und Aufbewahren und als XML-Datei im Format XRechnung, die Ihre Buchhaltung ohne Abtippen einlesen kann. Das PDF trägt dieselbe XRechnung eingebettet – lesen Sie nur eine der beiden Dateien ein, sonst erfasst Ihre Buchhaltung die Rechnung doppelt.', 'saldofest' )
				: __( 'Das Dokument liegt zweimal bei: als PDF zum Lesen und Aufbewahren und als XML-Datei im Format XRechnung. Beide Dateien haben denselben Inhalt.', 'saldofest' );
		}
		return $geschaeftlich
			? __( 'Die Rechnungsdaten sind im PDF zusätzlich maschinenlesbar hinterlegt (ZUGFeRD); Ihre Buchhaltung kann sie ohne Abtippen übernehmen.', 'saldofest' )
			: '';
	}

	/**
	 * Der Rumpf der Kundenmail - und er nennt, was wirklich im Umschlag
	 * liegt (Befunde G9-12 und G9-13).
	 *
	 * ZWEI FEHLER IN EINEM SATZ. Er nannte fest „ZUGFeRD", obwohl ein Shop
	 * im XRechnung-Format ein ganz anderes Dokument verschickt - ein
	 * Standardname, der nicht der seine war. Und er sprach von EINER Datei,
	 * während zwei anhingen: Der Empfänger sah eine `.xml`, über die die
	 * Mail schwieg.
	 *
	 * Deshalb ist `$with_xml` kein Format, sondern eine Tatsache über den
	 * Umschlag: Der Aufrufer sagt, was er wirklich angehängt hat.
	 *
	 * DIE LÜCKE IM STORNOSATZ. Ist die stornierte Nummer nicht zu ermitteln
	 * (fehlendes `cancels_invoice_id`, oder die Zeile ist fort), stand dort
	 * „Sie hebt die Rechnung  in voller Höhe auf" - ein Beleg mit einem Loch
	 * mitten im Satz, beim Kunden. Was nicht bekannt ist, bekommt einen
	 * anderen Satz, keinen leeren Platzhalter.
	 *
	 * DER ZWEITE WEG ZUR RECHNUNG (Befund B-15). Der Kunde, dessen Anbieter
	 * PDF-Anhaenge filtert - in Unternehmensnetzen die Regel -, erfuhr nur aus
	 * der Mail, dass es seine Rechnung auch im Kundenkonto gibt.
	 *
	 * `$account_url` ist deshalb kein Schalter, sondern eine Tatsache: Der
	 * Aufrufer setzt sie nur, wenn es den Weg gibt. Seit Paket 4 (LGP-5152-003, LGP-5055-015) ist das die Bestellung im
	 * Kundenkonto - dort steht jedes Dokument der Bestellung, auch die Stornorechnung - oder, fuer einen Gast, die
	 * Bestellbestaetigung.
	 *
	 * @param bool        $is_cancellation  Stornorechnung statt Rechnung.
	 * @param string      $number           Nummer dieses Dokuments.
	 * @param string|null $cancelled_number Nummer der aufgehobenen Rechnung, falls bekannt.
	 * @param bool        $with_xml         Ob wirklich eine XML-Datei mitgeht.
	 * @param string      $signature        Was nach „Freundliche Grüße" folgt.
	 * @param string      $account_url      Weg zur Rechnung im Kundenkonto oder auf der Bestellbestaetigung, oder ''.
	 * @param string      $first_name       Vorname der Kundschaft, oder ''.
	 * @param bool        $geschaeftlich    Ob die Kundschaft als Firma bestellt hat.
	 * @param string      $land             Land der Rechnungsadresse - im Ausland ein englischer Satz (LGP-0427-007).
	 */
	public static function body( bool $is_cancellation, string $number, ?string $cancelled_number, bool $with_xml, string $signature, string $account_url = '', string $first_name = '', bool $geschaeftlich = false, string $land = '' ): string {
		$cancelled = null === $cancelled_number ? '' : trim( $cancelled_number );
		if ( $is_cancellation && '' !== $cancelled ) {
			$opening = sprintf(
				/* translators: 1: cancellation number, 2: number of the cancelled invoice */
				__( 'im Anhang finden Sie die Stornorechnung %1$s. Sie hebt die Rechnung %2$s in voller Höhe auf — die dort ausgewiesenen Beträge werden damit vollständig gemindert.', 'saldofest' ),
				$number,
				$cancelled
			);
		} elseif ( $is_cancellation ) {
			$opening = sprintf(
				/* translators: %s: cancellation number */
				__( 'im Anhang finden Sie die Stornorechnung %s. Welche Rechnung sie aufhebt, steht auf dem Beleg; die dort ausgewiesenen Beträge werden vollständig gemindert.', 'saldofest' ),
				$number
			);
		} else {
			$opening = sprintf(
				/* translators: %s: invoice number */
				__( 'im Anhang finden Sie Ihre Rechnung %s.', 'saldofest' ),
				$number
			);
		}
		$files = self::dateien_satz( $with_xml, $geschaeftlich );

		// BEFUND B-16b: Die Mail gruesst mit Namen, wenn sie einen hat.
		// Paket 4 (LGP-0231-013): „Hallo %s,“ - wie die Sie-Fassung der WooCommerce-Mail, die Sekunden vorher im selben
		// Postfach liegt. „Guten Tag Max,“ las sich mit dem blossen Vornamen und zugleich „Sie“ wie ein Serienbrief.
		// Ohne Namen bleibt „Guten Tag,“ - „Hallo ,“ waere schlimmer als gar keine Anrede.
		$first_name = trim( $first_name );
		$greeting   = '' === $first_name
			? __( 'Guten Tag,', 'saldofest' )
			: sprintf(
				/* translators: %s: the customer's first name */
				__( 'Hallo %s,', 'saldofest' ),
				$first_name
			);

		// Befund B-15: der zweite Weg - nur, wenn es ihn gibt. Paket 4 (Durchsicht, [836]): ohne „Kundenkonto“ - ein Gast
		// hat keins, sein Weg ist die Bestellbestaetigung; beide haben die Bestellung (wie `bestellmail_satz()`).
		$account_url = trim( $account_url );
		$second_way  = '' === $account_url
			? ''
			: "\n\n" . sprintf(
				/* translators: %s: URL of the order in the customer account or of the order confirmation */
				__( 'Sie finden diese Rechnung jederzeit auch bei Ihrer Bestellung: %s', 'saldofest' ),
				$account_url
			);

		return sprintf(
			/* translators: 1: greeting line, 2: opening sentence, 3: sentence about the attached files, 4: sentence about the customer account, 5: closing signature */
			__( "%1\$s\n\n%2\$s%3\$s%4\$s\n\nFreundliche Grüße%5\$s", 'saldofest' ),
			$greeting,
			$opening,
			'' === $files ? '' : ' ' . $files,
			$second_way,
			$signature
		) . self::englisch( $is_cancellation, $number, $cancelled, $land );
	}

	/** Die Laender, in denen eine deutsche Rechnungsmail ohne Uebersetzung gelesen wird. */
	private const DEUTSCH_GELESEN = array( 'DE', 'AT', 'CH', 'LI' );

	/**
	 * Ein fester englischer Absatz fuer Kaeufer im Ausland - oder '' (Paket 4, LGP-0427-007).
	 *
	 * Wie der englische Schluessel auf dem Blatt (`PdfRenderer::english_key()`): Uebersetzt wird nicht die Mail - es gibt
	 * kein Sprachpaket, und die Sprache des Ausloesers waere die falsche -, sondern sie sagt in einem Satz auf Englisch,
	 * was beiliegt. Eine Kundin in Frankreich bekam bis hierher eine Mail, die sie nicht lesen konnte.
	 *
	 * @param bool   $is_cancellation Ob es eine Stornorechnung ist.
	 * @param string $number          Nummer des Belegs.
	 * @param string $cancelled       Nummer der aufgehobenen Rechnung, oder ''.
	 * @param string $land            Land der Rechnungsadresse.
	 */
	private static function englisch( bool $is_cancellation, string $number, string $cancelled, string $land ): string {
		$land = strtoupper( trim( $land ) );
		if ( '' === $land || in_array( $land, self::DEUTSCH_GELESEN, true ) ) {
			return '';
		}
		if ( $is_cancellation ) {
			return "\n\n---\n" . ( '' !== $cancelled
				? sprintf( 'Please find attached cancellation invoice %1$s. It cancels invoice %2$s in full.', $number, $cancelled )
				: sprintf( 'Please find attached cancellation invoice %s.', $number ) );
		}
		return "\n\n---\n" . sprintf( 'Please find attached your invoice %s. The PDF is the invoice; it also carries the invoice data in machine-readable form (ZUGFeRD/Factur-X).', $number );
	}

	/**
	 * Die Rechnungsmail kommt vom Shop, nicht von „WordPress" (Befund G9-11).
	 *
	 * Der vierte Parameter von `wp_mail()` war eine leere Liste. Damit gilt
	 * WordPress' Vorgabe: `wordpress@<domain>` mit dem Anzeigenamen
	 * „WordPress". WooCommerce setzt seinen Absender nur für SEINE Mails;
	 * diese ist keine davon. Nebenwirkung: eine andere Absenderadresse als
	 * die eingerichtete bedeutet schlechtere Zustellbarkeit, weil SPF und
	 * DKIM auf die andere ausgerichtet sind.
	 *
	 * Und bewusst KEIN `Content-Type` (G9-14, festgehalten in P-10-039): Die
	 * Mail ist reiner Text.
	 *
	 * Paket 4 (LGP-0427-011): Die Antwortadresse ist die Rechnungs-E-Mail, die der Haendler im Assistenten eigens fuer
	 * Rueckfragen eingetragen hat - dieselbe, die die Rechnung unter „Rückfragen“ nennt. Viele Shops versenden von einer
	 * `noreply@`-Adresse; die Antwort der Kundschaft auf ihre Rechnung ging dorthin verloren. Absender bleibt die
	 * WooCommerce-Adresse, damit SPF und DKIM passen; eine Antwortadresse darf auf eine andere Domain zeigen.
	 *
	 * Rein, damit die Zerlegung ohne WordPress fallen kann.
	 *
	 * @param string $from_name    Anzeigename des Shops.
	 * @param string $from_address Absenderadresse des Shops.
	 * @param string $reply_to     Rechnungs-E-Mail des Haendlers, oder ''.
	 * @return array<int, string> Kopfzeilen für `wp_mail()`.
	 */
	public static function mail_headers( string $from_name, string $from_address, string $reply_to = '' ): array {
		$address = trim( $from_address );
		if ( false === filter_var( $address, FILTER_VALIDATE_EMAIL ) ) {
			// Ohne brauchbare Adresse bleibt es bei WordPress' Vorgabe. Die
			// ist der falsche Name - eine zerbrochene From-Zeile aber eine
			// Mail, die gar nicht ankommt.
			return array();
		}
		$antwort = trim( $reply_to );
		if ( false === filter_var( $antwort, FILTER_VALIDATE_EMAIL ) ) {
			$antwort = $address;
		}
		$name = self::header_text( $from_name );
		return array(
			'' === $name ? 'From: ' . $address : 'From: ' . $name . ' <' . $address . '>',
			// Antwortet der Kunde auf seine Rechnung, landet die Antwort beim
			// Händler und nicht in einem Postfach, das niemand liest.
			'Reply-To: ' . $antwort,
		);
	}

	/**
	 * Ein Anzeigename, der eine Kopfzeile nicht zerbricht.
	 *
	 * `wp_mail()` zerlegt jede Kopfzeile an „:" und liest den Namen bis zum
	 * ersten „<". Ein Zeilenumbruch darin wäre eine zweite, fremde Kopfzeile
	 * - der klassische Weg, einer Mail ein Bcc unterzuschieben.
	 *
	 * @param string $value Roher Anzeigename.
	 */
	private static function header_text( string $value ): string {
		$clean = (string) preg_replace( '/[\r\n<>":]+/u', ' ', $value );
		return trim( (string) preg_replace( '/\s+/u', ' ', $clean ) );
	}

	/**
	 * Absendername und -adresse, so wie der Händler sie eingestellt hat.
	 *
	 * Nicht erfunden und nicht aus der Domain gebaut: Es sind genau die
	 * beiden Werte, mit denen WooCommerce seine eigenen Kundenmails
	 * verschickt. Damit trägt die Rechnungsmail denselben Absender wie die
	 * Bestellbestätigung daneben - und SPF und DKIM passen zu derselben
	 * Adresse.
	 *
	 * @return array{0: string, 1: string} Name und Adresse, beides ggf. leer.
	 */
	private static function shop_sender(): array {
		if ( ! function_exists( 'WC' ) ) {
			return array( '', '' );
		}
		$mailer = WC()->mailer();
		if ( ! is_object( $mailer ) || ! method_exists( $mailer, 'get_from_address' ) || ! method_exists( $mailer, 'get_from_name' ) ) {
			return array( '', '' );
		}
		return array( (string) $mailer->get_from_name(), (string) $mailer->get_from_address() );
	}

	/**
	 * Die eigene Rechnungsadresse der Kundschaft, wenn sie eine angegeben hat (Paket 4, LGP-0295-011) - oder ''.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function rechnungsadresse( \WC_Order $order ): string {
		$adresse = trim( (string) $order->get_meta( Triggers::RECHNUNGS_EMAIL ) );
		return false === filter_var( $adresse, FILTER_VALIDATE_EMAIL ) ? '' : $adresse;
	}

	/**
	 * Bestellt die Kundschaft als Firma? Firmenname oder USt-IdNr. an der Bestellung (Paket 4, LGP-6004-040).
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function geschaeftlich( \WC_Order $order ): bool {
		return '' !== trim( (string) $order->get_billing_company() )
			|| null !== OrderInvoiceData::buyer_vat_id( $order );
	}

	/**
	 * Wo die Kundschaft ihre Rechnung wiederfindet: die Bestellung im Kundenkonto - oder ''.
	 *
	 * Paket 4 (LGP-5152-003, LGP-5152-016): die Bestellung selbst, nicht die Liste aller Bestellungen - dort steht jedes
	 * Dokument dieser Bestellung zum Herunterladen, auch die Stornorechnung. Ein Gast hat kein Konto; sein Weg ist die
	 * Bestellbestaetigung, hinter derselben Pruefung, mit der WooCommerce sie zeigt (LGP-5055-015).
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	private static function kontoweg( \WC_Order $order ): string {
		if ( (int) $order->get_customer_id() > 0 ) {
			return (string) $order->get_view_order_url();
		}
		return (string) $order->get_checkout_order_received_url();
	}

	/**
	 * Kommt dieser Versuch von der Leiter selbst - dem Zustellnetz im Zeitplan?
	 *
	 * Das Zustellnetz ruft `send()` mit `$force = true`, genau wie der Knopf „Erneut senden“ - am Aufruf sind beide nicht
	 * zu unterscheiden, an ihrem Haken schon.
	 */
	private static function vom_zustellnetz(): bool {
		return function_exists( 'doing_action' )
			&& ( doing_action( DeliverySweep::CRON_HOOK ) || doing_action( DeliverySweep::SOON_HOOK ) );
	}

	/**
	 * Send (or resend) one invoice; used by the separate-mail way and the
	 * "Erneut senden" action.
	 *
	 * Paket 4 (LGP-0313-006): `Issuer::issue()` ruft diese Methode nach dem COMMIT, innerhalb seines Fangs. Ein Wurf hier
	 * hiess dort „technisch nicht erzeugt … keine Nummer verbraucht“ - fuer eine Rechnung, die ausgestellt war. Was hier
	 * scheitert, ist ein Versandfehler und bleibt einer.
	 *
	 * @param int       $invoice_id saldofest_invoices row id.
	 * @param \WC_Order $order      The order (recipient).
	 * @param bool      $force      True for manual resends and the sweep (always mails).
	 * @return bool Whether the mail was accepted.
	 */
	public static function send( int $invoice_id, \WC_Order $order, bool $force = false ): bool {
		try {
			return self::versenden( $invoice_id, $order, $force );
		} catch ( \Throwable $error ) {
			Log::error( 'invoice_delivery_failed', 'Sending the invoice mail threw: ' . get_class( $error ) . ': ' . $error->getMessage(), array( 'invoice' => $invoice_id ) );
			unset( self::$awaiting[ $invoice_id ], self::$awaiting_order[ $invoice_id ] );
			self::mark_failed( $invoice_id, self::vom_zustellnetz() );
			return false;
		}
	}

	/**
	 * Der Versand selbst.
	 *
	 * @param int       $invoice_id saldofest_invoices row id.
	 * @param \WC_Order $order      The order (recipient).
	 * @param bool      $force      True for manual resends and the sweep.
	 */
	private static function versenden( int $invoice_id, \WC_Order $order, bool $force ): bool {
		// Bauplan „Richtiger Shop“, E3: Eine angehaltene Installation schickt
		// keinem Käufer eine Rechnung - auch nicht auf Knopfdruck. Die Zeile
		// bleibt, wie sie ist.
		if ( \Saldofest\Installation::angehalten() ) {
			return false;
		}
		$settings = InvoiceSettings::all();
		$row      = InvoicesRepo::find( $invoice_id );
		if ( null === $row ) {
			return false;
		}
		$is_cancellation = InvoicesRepo::TYPE_CANCELLATION === $row['type'];
		// Paket 4 (Zweig oberflaeche, Durchsicht): Eine aufgehobene Rechnung geht nicht mehr als gueltige hinaus - weder
		// ueber „Erneut senden“ noch ueber einen Termin von vorher. Gilt eine Folgerechnung, ist die alte ebenso aufgehoben.
		if ( ! $is_cancellation ) {
			$geltend = InvoicesRepo::in_force( InvoicesRepo::for_order( (int) $row['woo_order_id'] ) );
			if ( null === $geltend || (int) $geltend['id'] !== (int) $row['id'] ) {
				return false;
			}
		}
		$eigene_adresse = self::rechnungsadresse( $order );

		// Default way: the order-confirmation attachment filter delivers;
		// nothing to send actively here. A cancellation is never covered by
		// that filter - the confirmation mail went out long before it exists,
		// and the filter only ever attaches the regular invoice - so it always
		// goes out as its own mail (Blaupause 3.16: the cancellation is
		// delivered the same way as the original). Paket 4 (LGP-0295-011): Und
		// eine Rechnung an eine eigene Rechnungsadresse geht ebenfalls als
		// eigene Mail - die Bestellmail geht an jemand anderen.
		if ( ! $force
			&& ! $is_cancellation
			&& '' === $eigene_adresse
			&& true === ( $settings['delivery']['attach_to_order_email'] ?? true )
			&& 'not_sent' === $row['delivery_status'] ) {
			return true;
		}

		$recipient = '' !== $eigene_adresse ? $eigene_adresse : (string) $order->get_billing_email();
		if ( '' === $recipient ) {
			InvoicesRepo::update_delivery(
				$invoice_id,
				array(
					'delivery_status' => 'failed',
					'delivery_error'  => self::no_recipient_sentence(),
				)
			);
			// Paket 4 (LGP-6011-020): Die Meldung nach „Erneut senden“ schickt den Haendler ins Protokoll - hier stand
			// bis Paket 4 keine Zeile.
			Log::warn( 'invoice_delivery_no_recipient', 'The order has no e-mail address; the invoice was not sent.', array( 'invoice' => $invoice_id ) );
			return false;
		}

		// Befund G9-12: Erst der Umschlag, dann der Text darüber. Wer zuerst
		// schreibt „im Anhang finden Sie ..." und danach packt, behauptet
		// etwas, das er noch gar nicht weiss.
		$attachments = array();
		// Befund A11-01: Ein Anhang verlaesst den Server. Was angehaengt wird,
		// liegt nachweislich im Archiv.
		$pdf = Storage::open( is_string( $row['pdf_path'] ?? null ) ? (string) $row['pdf_path'] : null );
		if ( null !== $pdf ) {
			$pdf_name                 = self::attachment_name( (string) $row['number'], 'pdf' );
			$attachments[ $pdf_name ] = self::versandkopie( $pdf, $pdf_name );
		}
		$xml = Storage::open( is_string( $row['xml_path'] ?? null ) ? (string) $row['xml_path'] : null );
		// Ohne das lesbare Dokument geht auch sein maschinenlesbarer
		// Begleiter nicht hinaus (G9-10).
		$with_xml = array() !== $attachments && InvoicesRepo::FORMAT_XRECHNUNG === $row['format'] && null !== $xml;
		if ( $with_xml ) {
			$xml_name                 = self::attachment_name( (string) $row['number'], 'xml' );
			$attachments[ $xml_name ] = self::versandkopie( (string) $xml, $xml_name );
		}

		// BEFUND G9-10: Eine Mail, die „im Anhang" sagt, hat einen Anhang.
		//
		// `Storage::open()` antwortet mit null, wenn die Datei fehlt oder
		// ausserhalb des Archivs liegt. Bis hierher lief `wp_mail()`
		// trotzdem: Der Kunde bekam eine leere Rechnungsmail, und weil der
		// Server sie annahm, stand in der Liste des Händlers ein Häkchen.
		if ( array() === $attachments ) {
			InvoicesRepo::update_delivery(
				$invoice_id,
				array(
					'delivery_status' => 'failed',
					'delivery_error'  => self::missing_file_sentence(),
				)
			);
			// Paket 4 (LGP-1007-003): eine Dauerstoerung, keine Warnung - die Datei kommt nicht von selbst zurueck. Stufe
			// error, damit sie in der Diagnosedatei steht.
			Log::error(
				'invoice_delivery_no_file',
				'The invoice file was not in the archive; no mail was sent (G9-10).',
				array( 'invoice' => $invoice_id )
			);
			return false;
		}

		$cancelled = $is_cancellation && null !== $row['cancels_invoice_id']
			? InvoicesRepo::find( (int) $row['cancels_invoice_id'] )
			: null;
		if ( $is_cancellation ) {
			$subject = sprintf(
				/* translators: 1: cancellation number, 2: order number */
				__( 'Stornorechnung %1$s zu Bestellung %2$s', 'saldofest' ),
				(string) $row['number'],
				(string) $order->get_order_number()
			);
		} else {
			$subject = sprintf(
				/* translators: 1: invoice number, 2: order number */
				__( 'Ihre Rechnung %1$s zu Bestellung %2$s', 'saldofest' ),
				(string) $row['number'],
				(string) $order->get_order_number()
			);
		}
		$body = self::body(
			$is_cancellation,
			(string) $row['number'],
			null === $cancelled ? null : (string) $cancelled['number'],
			$with_xml,
			self::signature(),
			self::kontoweg( $order ),
			(string) $order->get_billing_first_name(),
			self::geschaeftlich( $order ),
			(string) $order->get_billing_country()
		);

		// Befund G9-11: unter dem Namen des Shops, nicht unter dem von
		// WordPress - und mit einer Adresse, an die der Kunde antworten kann.
		$sender  = self::shop_sender();
		$headers = self::mail_headers( $sender[0], $sender[1], (string) ( $settings['issuer']['email'] ?? '' ) );

		// This send is its own; a pending attachment claim must not swallow
		// its outcome (A5-7).
		unset( self::$awaiting[ $invoice_id ], self::$awaiting_order[ $invoice_id ] );
		$sent = wp_mail( $recipient, Typografie::text( $subject ), Typografie::text( $body ), $headers, $attachments );
		if ( $sent ) {
			self::mark_sent( $invoice_id, $recipient );
			return true;
		}
		// F-E03: invoice stays valid, only the send is marked failed - and
		// since A5-7 it is retried on the ladder 6.1 promises (15 min, 2 h).
		// Paket 4 (LGP-5152-004): Ein Versuch von Hand verbraucht keine Sprosse.
		self::mark_failed( $invoice_id, self::vom_zustellnetz() );
		Log::warn( 'invoice_delivery_failed', 'wp_mail rejected the invoice mail (F-E03).', array( 'invoice' => $invoice_id ) );
		return false;
	}
}
