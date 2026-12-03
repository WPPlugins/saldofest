<?php
/**
 * Die Testrechnung des Rechnungs-Assistenten: aus welcher Bestellung sie
 * entsteht, was sie ergab, und ob die Freischaltung darauf bauen darf
 * (Paket 4, LGP-5056-002, LGP-5152-015, LGP-0232-005, LGP-0232-025,
 * LGP-0416-013, LGP-6011-018).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Invoice\Cii\CiiBuilder;
use Saldofest\Invoice\Cii\PdfRenderer;
use Saldofest\Invoice\Cii\RuntimeChecks;
use Saldofest\Invoice\Cii\XRechnungRules;
use Saldofest\Invoice\InvoiceSettings;
use Saldofest\Invoice\Issuer;
use Saldofest\Invoice\Numbering;
use Saldofest\Invoice\OrderInvoiceData;

defined( 'ABSPATH' ) || exit;

/**
 * Paket 4 (LGP-0232-005): Bis hierher lebte das Ergebnis der Testrechnung in
 * der Adresse (`sf_sample=ok`) und ihr PDF 15 Minuten in einem Transient. Ein
 * Lesezeichen genuegte fuer „hat alle Pruefungen bestanden“ samt Freischalt-
 * Knopf, `activate()` fragte nichts, und ohne bezahlte Bestellung gab es gar
 * keine Pruefung. Das Ergebnis steht jetzt auf dem Server - je Benutzer, mit
 * dem Stand der Rechnungseinstellungen, zu dem es gehoert -, und die
 * Freischaltung verlangt ein bestandenes zum heutigen Stand.
 */
final class Testrechnung {

	/** Option: Ergebnis der letzten Testrechnung je Benutzer. */
	public const OPTION = 'saldofest_invoice_sample';

	/** Transient-Praefix des PDF (je Benutzer). */
	public const PDF_TRANSIENT = 'saldofest_inv_sample_pdf_';

	/**
	 * Paket 4 (LGP-5152-015): Wie viele Bestellungen die Testrechnung hoechstens versucht. Scheitert die juengste nur an
	 * sich selbst (keine Anschrift, Download-Kauf), ist eine aeltere vollstaendige genauso gut - der Zweck ist der Beweis
	 * des Erzeugungswegs, nicht diese eine Bestellung. Drei, weil jeder Versuch ein ganzes Dokument baut.
	 */
	public const KANDIDATEN = 3;

	/**
	 * Wie lange das PDF der Testrechnung haelt. Es traegt die Daten einer echten Kundin; laenger als eine Sitzung
	 * soll es nicht liegen. Das ERGEBNIS bleibt - das PDF wird bei Bedarf neu gebaut (LGP-0416-013).
	 */
	private const PDF_TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Die Abfrage nach Bestellungen, die eine Testrechnung tragen koennen (Paket 4, LGP-5056-002).
	 *
	 * Ohne `type` sucht `wc_get_orders()` ueber `wc_get_order_types( 'view-orders' )`, und das sind Bestellungen UND
	 * Erstattungen - eine Erstattung traegt den Status „abgeschlossen“ und ist juenger als ihre Bestellung. Sie kam als
	 * „juengste bezahlte Bestellung“ an `Issuer::sample( \WC_Order )` und endete im TypeError (F-P17, „nichts halb
	 * erledigt“), bei jedem Versuch wieder. Und eine Bestellung in Franken kann der Haendler nicht in Euro umbauen.
	 *
	 * @return array<string, mixed>
	 */
	public static function abfrage(): array {
		return array(
			'type'     => 'shop_order',
			'status'   => \Saldofest\Extf\OrderStatuses::PAID,
			'currency' => 'EUR',
			'limit'    => self::KANDIDATEN,
			// Die Id bricht den Gleichstand, damit „die juengste“ eine Bestellung ist und nicht irgendeine.
			'orderby'  => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
		);
	}

	/**
	 * Die Bestellungen, aus denen die Testrechnung entstehen kann - juengste zuerst.
	 *
	 * @return array<int, \WC_Order>
	 */
	public static function bestellungen(): array {
		$gefunden = wc_get_orders( self::abfrage() );
		$taugt    = array();
		foreach ( is_array( $gefunden ) ? $gefunden : array() as $bestellung ) {
			// Eine Erstattung ist `WC_Order_Refund` und damit kein `WC_Order` - die Abfrage schliesst sie aus, diese
			// Zeile haelt es fest, falls ein anderes Plugin die Abfrage umbiegt.
			if ( $bestellung instanceof \WC_Order && 'EUR' === strtoupper( (string) $bestellung->get_currency() ) ) {
				$taugt[] = $bestellung;
			}
		}
		return $taugt;
	}

	/**
	 * Lohnt sich ein Versuch mit der naechsten Bestellung? Nur, wenn ALLE Befunde in der Bestellung liegen - ein Befund
	 * in den eigenen Rechnungsangaben scheitert an jeder Bestellung gleich (Paket 4, LGP-5152-015).
	 *
	 * Rein; dieselbe Trennung wie `InvoiceTab::draft_summary()`.
	 *
	 * @param array<int, array<string, mixed>> $befunde Befunde einer Testrechnung.
	 */
	public static function nur_die_bestellung( array $befunde ): bool {
		if ( array() === $befunde ) {
			return false;
		}
		$summe = InvoiceTab::draft_summary( $befunde );
		return array() === $summe['settings'] && array() === $summe['technical'];
	}

	/**
	 * Der Stand der Rechnungseinstellungen, zu dem ein Ergebnis gehoert - als Pruefsumme.
	 *
	 * Gehoert dazu, was auf dem Beleg steht: Aussteller, Nummernkreis-Muster, Format und Steuerlagen. Nicht dazu: der
	 * Schalter, die Zustaendigkeit, der Versandweg und die naechste Nummer - die aendern das Dokument nicht. Wer nach einer
	 * bestandenen Testrechnung seine Angaben aendert, muss neu pruefen (LGP-0232-005, zweiter Fall).
	 *
	 * @param array<string, mixed> $settings `InvoiceSettings::all()`.
	 */
	public static function stand( array $settings ): string {
		$teile = array(
			'issuer'  => (array) ( $settings['issuer'] ?? array() ),
			'pattern' => (string) ( $settings['numbering']['pattern'] ?? '' ),
			'format'  => (array) ( $settings['format'] ?? array() ),
		);
		return md5( (string) wp_json_encode( $teile ) );
	}

	/**
	 * Das Ergebnis der letzten Testrechnung dieses Benutzers festhalten.
	 *
	 * @param array<string, mixed> $ergebnis Ergebnis: `ok`, `befunde`, `bestellung`, `nummer`.
	 */
	public static function merke( array $ergebnis ): void {
		$alle = get_option( self::OPTION, array() );
		$alle = is_array( $alle ) ? $alle : array();
		// Ein Eintrag je Benutzer, nie mehr: die Option waechst nicht mit der Zeit.
		$alle[ (string) get_current_user_id() ] = array(
			'ok'         => true === ( $ergebnis['ok'] ?? false ),
			'befunde'    => array_values( (array) ( $ergebnis['befunde'] ?? array() ) ),
			'bestellung' => (int) ( $ergebnis['bestellung'] ?? 0 ),
			'nummer'     => (string) ( $ergebnis['nummer'] ?? '' ),
			'stand'      => self::stand( InvoiceSettings::all() ),
			'zeit'       => time(),
		);
		update_option( self::OPTION, $alle, false );
	}

	/**
	 * Das Ergebnis der letzten Testrechnung dieses Benutzers, oder null.
	 *
	 * @return array{ok: bool, befunde: array<int, array<string, mixed>>, bestellung: int, nummer: string, stand: string, zeit: int}|null
	 */
	public static function ergebnis(): ?array {
		$alle   = get_option( self::OPTION, array() );
		$eigene = is_array( $alle ) ? ( $alle[ (string) get_current_user_id() ] ?? null ) : null;
		if ( ! is_array( $eigene ) || ! isset( $eigene['ok'], $eigene['stand'] ) ) {
			return null;
		}
		return array(
			'ok'         => true === $eigene['ok'],
			'befunde'    => array_values( (array) ( $eigene['befunde'] ?? array() ) ),
			'bestellung' => (int) ( $eigene['bestellung'] ?? 0 ),
			'nummer'     => (string) ( $eigene['nummer'] ?? '' ),
			'stand'      => (string) $eigene['stand'],
			'zeit'       => (int) ( $eigene['zeit'] ?? 0 ),
		);
	}

	/**
	 * Vergessen - nach der Freischaltung oder wenn der Assistent abgebrochen wird.
	 */
	public static function vergiss(): void {
		$alle = get_option( self::OPTION, array() );
		$alle = is_array( $alle ) ? $alle : array();
		unset( $alle[ (string) get_current_user_id() ] );
		if ( array() === $alle ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $alle, false );
		}
		delete_transient( self::PDF_TRANSIENT . get_current_user_id() );
	}

	/**
	 * Wurde dieses Ergebnis aus Beispieldaten gebaut? Rein (`mit_beispieldaten()` traegt Bestellung 0).
	 *
	 * @param array<string, mixed>|null $ergebnis `ergebnis()`.
	 */
	public static function mit_beispiel_gebaut( ?array $ergebnis ): bool {
		return null !== $ergebnis && 0 === (int) ( $ergebnis['bestellung'] ?? -1 );
	}

	/**
	 * Darf die Freischaltung auf dieses Ergebnis bauen? Rein (LGP-0232-005).
	 *
	 * @param array<string, mixed>|null $ergebnis `ergebnis()`.
	 * @param array<string, mixed>      $settings `InvoiceSettings::all()` von heute.
	 */
	public static function freigegeben( ?array $ergebnis, array $settings ): bool {
		return null !== $ergebnis
			&& true === ( $ergebnis['ok'] ?? false )
			&& self::stand( $settings ) === (string) ( $ergebnis['stand'] ?? '' );
	}

	/**
	 * Das PDF der letzten bestandenen Testrechnung festhalten.
	 *
	 * @param string $pdf Die Bytes.
	 */
	public static function merke_pdf( string $pdf ): void {
		set_transient( self::PDF_TRANSIENT . get_current_user_id(), base64_encode( $pdf ), self::PDF_TTL ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary-safe transient storage.
	}

	/**
	 * Die Testrechnung bauen: aus einer passenden Bestellung, sonst mit Beispieldaten (LGP-5056-002).
	 *
	 * @param bool $beispiel Ausdruecklich mit Beispieldaten pruefen (der Ausweg aus LGP-5152-015).
	 * @return array{ok: bool, befunde: array<int, array<string, mixed>>, bestellung: int, nummer: string, pdf: string}
	 */
	public static function erzeuge( bool $beispiel = false ): array {
		$letzte = null;
		if ( ! $beispiel ) {
			foreach ( self::bestellungen() as $bestellung ) {
				$antwort = Issuer::sample( $bestellung );
				$letzte  = array(
					'ok'         => true === $antwort['ok'],
					'befunde'    => (array) $antwort['findings'],
					'bestellung' => (int) $bestellung->get_id(),
					'nummer'     => (string) $bestellung->get_order_number(),
					'pdf'        => (string) ( $antwort['pdf'] ?? '' ),
				);
				if ( $letzte['ok'] || ! self::nur_die_bestellung( $letzte['befunde'] ) ) {
					return $letzte;
				}
			}
			if ( null !== $letzte ) {
				// Jede versuchte Bestellung scheiterte nur an sich selbst: der Ausgang mit Bestellnummer und Link, und
				// daneben der Weg ueber die Beispieldaten.
				return $letzte;
			}
		}
		return self::mit_beispieldaten();
	}

	/**
	 * Dieselbe Pruefung mit einer Beispielbestellung - fuer den Shop ohne bezahlte Euro-Bestellung (LGP-0232-005) und
	 * als Ausweg, wenn nur die Bestellungen scheitern (LGP-5152-015).
	 *
	 * Gebaut wird aus `OrderInvoiceData::warmup_sample()` - der Form einer echten Position und Steuerzeile -, aber mit
	 * den Ausstellerangaben, wie `from_order()` sie setzt: ohne die Ersatzwerte des Vorlaufs. Ein leerer Firmenname
	 * faellt hier also auf. Die Steuerkategorie kommt aus derselben Regel wie auf jeder Rechnung
	 * (`OrderInvoiceData::category()`), die Nummer aus dem Muster.
	 *
	 * @return array{ok: bool, befunde: array<int, array<string, mixed>>, bestellung: int, nummer: string, pdf: string}
	 */
	public static function mit_beispieldaten(): array {
		Issuer::prepare_cache();
		$settings = InvoiceSettings::all();
		$heute    = new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) );
		$daten    = self::beispiel_daten( $settings, $heute->format( 'Y-m-d' ), Numbering::next_number( $heute ) );
		$xml      = CiiBuilder::build( $daten, CiiBuilder::PROFILE_ZUGFERD );
		$befunde  = RuntimeChecks::run( $daten, $xml, CiiBuilder::PROFILE_ZUGFERD );
		if ( true === ( $settings['format']['xrechnung_for_public_buyers'] ?? false ) ) {
			$befunde = array_merge( $befunde, XRechnungRules::configuration_findings( $daten ) );
		}
		return array(
			'ok'         => array() === $befunde,
			'befunde'    => $befunde,
			'bestellung' => 0,
			'nummer'     => '',
			'pdf'        => array() === $befunde ? PdfRenderer::render( $daten, CiiBuilder::PROFILE_ZUGFERD, true ) : '',
		);
	}

	/**
	 * Die Daten der Beispielrechnung. Rein - die Probe haelt sie ohne Datenbank gegen die Einstellungen.
	 *
	 * @param array<string, mixed> $settings `InvoiceSettings::all()`.
	 * @param string               $datum    Heute, `YYYY-MM-DD`.
	 * @param int                  $folge    Die naechste laufende Nummer.
	 * @return array<string, mixed>
	 */
	public static function beispiel_daten( array $settings, string $datum, int $folge ): array {
		$issuer = (array) ( $settings['issuer'] ?? array() );
		$daten  = OrderInvoiceData::warmup_sample( $datum );

		$daten['number']               = Numbering::render( (string) ( $settings['numbering']['pattern'] ?? '' ), new \DateTimeImmutable( $datum, new \DateTimeZone( 'Europe/Berlin' ) ), max( 1, $folge ) );
		$daten['order_number']         = __( 'Beispiel', 'saldofest' );
		$daten['seller']               = array(
			'company'      => (string) ( $issuer['company'] ?? '' ),
			'street'       => (string) ( $issuer['street'] ?? '' ),
			'postcode'     => (string) ( $issuer['postcode'] ?? '' ),
			'city'         => (string) ( $issuer['city'] ?? '' ),
			'country'      => (string) ( $issuer['country'] ?? '' ),
			'vat_id'       => $issuer['vat_id'] ?? null,
			'tax_number'   => $issuer['tax_number'] ?? null,
			'email'        => $issuer['email'] ?? null,
			'phone'        => $issuer['phone'] ?? null,
			'contact_name' => $issuer['contact_name'] ?? null,
		);
		$daten['buyer']                = array(
			'name'     => __( 'Erika Mustermann (Beispiel)', 'saldofest' ),
			'street'   => __( 'Musterstraße 1', 'saldofest' ),
			'postcode' => '10115',
			'city'     => 'Berlin',
			'country'  => 'DE',
			'vat_id'   => null,
			'email'    => null,
		);
		$daten['footer_text']          = $issuer['footer_text'] ?? null;
		$daten['positions'][0]['name'] = __( 'Beispielartikel', 'saldofest' );

		// Dieselbe Regel wie auf jeder Rechnung: Kleinunternehmer heute -> E ohne Steuer, mit dem Pflichtsatz.
		$klein = \Saldofest\Checks\Checklist::kleinunternehmer_am( $datum . ' 12:00:00', $issuer );
		$lage  = OrderInvoiceData::category( 19.0, $klein, 'DE', null, (string) ( $settings['format']['eu_b2b_zero_rate'] ?? 'auto' ) );
		if ( 0.0 === (float) $lage['rate'] ) {
			$netto                                 = (int) $daten['positions'][0]['net_cents'];
			$daten['positions'][0]['tax_category'] = (string) $lage['category'];
			$daten['positions'][0]['tax_rate']     = 0.0;
			$daten['taxes']                        = array(
				array(
					'category'              => (string) $lage['category'],
					'rate'                  => 0.0,
					'basis_cents'           => $netto,
					'tax_cents'             => 0,
					'exemption_reason'      => $lage['reason'],
					'exemption_reason_code' => $lage['code'] ?? null,
				),
			);
			$daten['totals']['tax_cents']          = 0;
			$daten['totals']['gross_cents']        = $netto;
			$daten['totals']['payable_cents']      = $netto;
			if ( $klein ) {
				$daten['notes'][] = OrderInvoiceData::SMALL_BUSINESS_SENTENCE;
			}
		}

		// Der Zahlweg: mit IBAN die Ueberweisung, wie eine Vorkasse-Bestellung sie traegt - dann prueft die Beispielrechnung
		// auch das Konto (BR-61, BR-DE-19); sonst eine Online-Zahlung.
		$iban             = $issuer['iban'] ?? null;
		$text             = (string) ( $issuer['payment_terms_text'] ?? '' );
		$daten['payment'] = null !== $iban && '' !== (string) $iban
			? array(
				'means_code'     => '58',
				'iban'           => (string) $iban,
				'account_holder' => $issuer['account_holder'] ?? null,
				'terms_text'     => str_replace( '{Zahlart}', __( 'Überweisung', 'saldofest' ), $text ),
			)
			: array(
				'means_code'     => '68',
				'iban'           => null,
				'account_holder' => null,
				'terms_text'     => str_replace( '{Zahlart}', __( 'Online-Zahlung', 'saldofest' ), $text ),
			);
		return $daten;
	}
}
