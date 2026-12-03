<?php
/**
 * The saldofest_invoice_settings option (Blaupause 4.13, normative schema).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

defined( 'ABSPATH' ) || exit;

/**
 * Access to the plugin-local invoice settings.
 *
 * Paket 4 (LGP-0231-006): Hier stand „Never synced to the server (Blaupause 4.5)“. Seit DECISIONS [37] und [253]
 * (C2-10) gehen drei Werte daraus an den Dienst - der Kleinunternehmer-Schalter, sein „seit“ und ob die Rechnungsstellung
 * an ist (`Sync\SettingsPush::wire_settings()`); die Liste aller uebertragenen Felder steht in
 * `fixtures/claims/transmitted-fields.json`. Alles andere bleibt im Shop.
 */
final class InvoiceSettings {

	private const OPTION = 'saldofest_invoice_settings';

	/** Der Werkssatz der Zahlungsbedingung - EINE Stelle fuer Vorgabe, Formular und Assistent (Paket 4, LGP-0231-007). */
	public const ZAHLUNGSSATZ = 'Zahlung erfolgte über {Zahlart}.';

	/**
	 * Saetze, deren Werkswert mit Saldofest besser werden darf (Paket 4, LGP-0231-007).
	 *
	 * `update()` schrieb `merge( all(), patch )` - also jeden Werkswert mit, beim ersten Speichern fuer immer. Eine
	 * spaetere Berichtigung eines Werkssatzes (LGP-5150-007) erreichte keinen Shop, der je gespeichert hatte. Ein Satz,
	 * der dem Werkssatz gleicht, wird deshalb nicht gespeichert; wer ihn aendert, behaelt seinen eigenen.
	 * Verhaltensschalter (Ausloeser, Nummernkreis, Formate) stehen bewusst NICHT hier: Was ein Haendler dort gewaehlt
	 * hat, darf sich nicht mit einer neuen Vorgabe mitaendern.
	 */
	private const WERKSSAETZE = array( array( 'issuer', 'payment_terms_text' ) );

	/**
	 * Normative defaults (Blaupause 4.13, verbatim).
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'active'        => false,
			'issuer'        => array(
				'company'              => '',
				'street'               => '',
				'postcode'             => '',
				'city'                 => '',

				/*
				 * BEFUND P-8-043 (Restliste R-150): Fuer dieses Feld fehlt
				 * eine Pruefregel in `Checks\FieldRules` - und es braucht
				 * keine.
				 *
				 * Zwei Bildschirme schreiben es, und beide nur ueber eine
				 * Auswahl aus den Laendern, die WooCommerce kennt: der
				 * Rechnungs-Assistent (`InvoiceAssistant::land_row()`, P-3-015)
				 * und seit P-3-074 die Einstellungsseite - mit DERSELBEN
				 * Auswahl, keinem Freitext. Ein Wert, den die Auswahl nicht
				 * kennt, kommt ueber die Oberflaeche nicht hinein.
				 *
				 * Und leer kann er auch nicht werden: `Cii\RuntimeChecks`
				 * lehnt eine Rechnung ohne Land ab, BEVOR eine Nummer gezogen
				 * wird (F-E01, `issuer.country`).
				 *
				 * `DE` ist der Vorgabewert, weil Saldofest fuer deutsche Shops
				 * rechnet (DATEV-EXTF, § 14 UStG, SKR03/04).
				 *
				 * P-10-035: Hier stand bis zum 23.09.2026, es gebe keinen
				 * Bildschirm, der das Feld schreibt, und `DE` statt einer
				 * Auswahl sei der Umfang des Produkts - seit P-3-015 und
				 * P-3-074 falsch. Die Entscheidung hielt; ihr Grund nicht mehr.
				 *
				 * Paket 4 (LGP-6017-010): Und die Auswahl aller Laender war selbst
				 * der Fehler - die Steuerlogik kennt nur Deutschland als Inland.
				 * Ein anderes Land haelt das Speichern und jede Ausstellung an
				 * (`Checks\FieldRules::issuer_country()`).
				 */
				'country'              => 'DE',
				'vat_id'               => null,
				'tax_number'           => null,
				'small_business'       => false,
				// A5-18: seit wann. R7 verglich eine Einstellung von HEUTE mit
				// Bestellungen von damals und blockierte jeden Monat davor -
				// dauerhaft, obwohl die Rechnungen dazu ausgestellt und
				// nummeriert sind. Leer heisst 'seit jeher' und verhaelt sich
				// wie bisher; ein Datum (JJJJ-MM-TT) begrenzt die Regel.
				'small_business_since' => null,
				// Paket 3 (LGP-0425-002, [797] 4, [805]): „Regelbesteuerung ab“ - der Tag, ab dem die Regelung nicht
				// mehr gilt. Wer die Grenze ueberschreitet und den Schalter ausschaltet, verlor sonst rueckwirkend die
				// Kleinunternehmer-Behandlung aller frueheren Monate (`Checks\Checklist::kleinunternehmer_am()`).
				'small_business_until' => null,
				// Paket 4 (LGP-4103-002): versteuert der Haendler nach vereinnahmten Entgelten (§ 20 UStG)? Ab Rechnungen
				// vom 01.01.2028 steht dann die Angabe „Istversteuerung“ darauf (`OrderInvoiceData::IST_SENTENCE`).
				'ist_versteuerung'     => false,
				'iban'                 => null,
				'bic'                  => null,
				'account_holder'       => null,
				'payment_terms_text'   => self::ZAHLUNGSSATZ,
				'footer_text'          => null,
				// Paket 4 (LGP-0295-010): das Logo auf der Rechnung - ein Weg unter dem Ablagestamm (`Logo`), oder ''.
				'logo'                 => '',
				// XRechnung-mandatory contact data (BR-DE-2/5/6/7, BT-34);
				// schema extension over Blaupause 4.13 per DECISIONS 17.
				'email'                => null,
				'phone'                => null,
				'contact_name'         => null,
			),
			'numbering'     => array(
				'pattern'      => 'RE-{JJJJ}-{00001}',
				'next'         => 1,
				'reset_yearly' => true,
			),
			'issue_trigger' => 'on_payment',
			'format'        => array(
				'profile'                     => 'en16931',
				'xrechnung_for_public_buyers' => false,
				// How tax-free EU B2B turnover is treated: 'auto' decides by
				// product type (virtual/downloadable = service = AE, otherwise
				// goods = K), 'goods' and 'services' pin one letter.
				// DECISIONS 44.
				'eu_b2b_zero_rate'            => 'auto',
				// Befund I-4: the module used to add a "USt-IdNr." field to
				// the public checkout without a word of warning, while the
				// Leitweg-ID field right next to it was announced. Announced
				// AND revocable now; the default keeps the old behaviour,
				// because without the number a tax-free intra-community
				// supply cannot be documented at all.
				'vat_checkout_field'          => true,
				// Paket 4 (LGP-6007-032, [833]): Steuerklasse => array{lage: 'z'|'befreit'|'13b', grund: string}. Ohne
				// Eintrag gilt der Vorschlag: ein echter Nullsatz (Z), wie bisher.
				'nullsatz'                    => array(),
				// Paket 4 (LGP-0287-004, [835]): Weist der Shop auf einen differenzbesteuerten Artikel Steuer aus, ist das
				// ein Verzicht auf die Differenzbesteuerung (§ 25a Abs. 8 UStG). Ohne ausdrueckliches Ja haelt die Rechnung an.
				'differenz_verzicht'          => false,
				// Weitere Zahlarten, bei denen die Kundin erst nach der
				// Rechnung zahlt - neben der festen Liste `OrderInvoiceData::OFFENE_ZAHLARTEN`. Kennungen der Zahlarten.
				'offene_zahlarten'            => array(),
				// Bestellungen, die die WooCommerce-Schnittstelle (REST-API) anlegt, bekommen keine
				// Rechnung von selbst - fuer das Einspielen alter Bestellungen. Aus: Eine eigene App oder ein angebundener
				// Verkaufskanal legt dort auch neue Verkaeufe an.
				'schnittstelle_ohne_rechnung' => false,
			),
			// P-9-046: Hier stand zusaetzlich `separate_email`. Keine Oberflaeche
			// setzte ihn, und auf `true` haette er einen dritten Zustand erzeugt,
			// den niemand wollte: Anhang UND eigene Mail. Die Wahl aus Blaupause
			// 5.9.9 - Anhang der Bestellbestaetigung oder eigene Mail - traegt
			// dieser eine Haken allein ([722]).
			'delivery'      => array(
				'attach_to_order_email' => true,
			),
			'conflict_ack'  => array(
				'detected_plugin' => null,
				'decision'        => null,
				'decided_at'      => null,
			),
		);
	}

	/**
	 * Full settings with defaults merged in (deep, defaults win only for
	 * missing keys).
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return self::merge( self::defaults(), $stored );
	}

	/**
	 * Die weiteren Zahlarten, die nach der Rechnung zahlen, als saubere Liste: Kennungen aus Kleinbuchstaben, Ziffern,
	 * `_` und `-`, ohne Leerraum, jede einmal. Was keine Kennung ist,
	 * faellt weg - es wird nicht umgeschrieben.
	 *
	 * @param array<int|string, mixed> $roh Die Eingabe (Formular oder gespeicherte Einstellung).
	 * @return array<int, string>
	 */
	public static function offene_zahlarten( array $roh ): array {
		$aus = array();
		foreach ( $roh as $wert ) {
			if ( ! is_string( $wert ) ) {
				continue;
			}
			$kennung = strtolower( trim( $wert ) );
			if ( 1 === preg_match( '/^[a-z0-9_-]{1,100}$/', $kennung ) && ! in_array( $kennung, $aus, true ) ) {
				$aus[] = $kennung;
			}
		}
		return $aus;
	}

	/**
	 * Ob Bestellungen aus der WooCommerce-Schnittstelle keine Rechnung von selbst bekommen.
	 */
	public static function schnittstelle_ohne_rechnung(): bool {
		return true === ( self::all()['format']['schnittstelle_ohne_rechnung'] ?? false );
	}

	/**
	 * Merge a partial patch into the stored settings.
	 *
	 * @param array<string, mixed> $patch Keys to overwrite.
	 */
	public static function update( array $patch ): void {
		$vorher = self::all();
		update_option( self::OPTION, self::ohne_werkssaetze( self::merge( $vorher, $patch ) ), false );
		self::protokolliere( $vorher, self::all() );
		// Paket 4 (LGP-0230-016): seit wann die Rechnungsstellung an ist - eine Bestellung von davor bekommt keine
		// Rechnung von selbst (`Herkunft::grund()`).
		if ( true !== ( $vorher['active'] ?? false ) && self::active() ) {
			update_option( self::AKTIV_SEIT, time(), false );
			$bis = self::hoechste_bestellung();
			if ( null !== $bis ) {
				update_option( self::BESTAND_BIS, $bis, false );
			}
		}
	}

	/**
	 * Die gespeicherten Einstellungen ohne Werkssaetze - einmal beim Update auf Schema 19 (Paket 4, LGP-0231-007).
	 */
	public static function werkssaetze_entfernen(): void {
		$gespeichert = get_option( self::OPTION, null );
		if ( is_array( $gespeichert ) ) {
			update_option( self::OPTION, self::ohne_werkssaetze( $gespeichert ), false );
		}
	}

	/**
	 * Entfernt Werkssaetze, die dem heutigen Werkswert gleichen. Rein.
	 *
	 * @param array<string, mixed> $werte Einstellungen.
	 * @return array<string, mixed>
	 */
	public static function ohne_werkssaetze( array $werte ): array {
		$werks = self::defaults();
		foreach ( self::WERKSSAETZE as $pfad ) {
			list( $gruppe, $schluessel ) = $pfad;
			if ( isset( $werte[ $gruppe ] ) && is_array( $werte[ $gruppe ] ) && array_key_exists( $schluessel, $werte[ $gruppe ] )
				&& $werte[ $gruppe ][ $schluessel ] === $werks[ $gruppe ][ $schluessel ] ) {
				unset( $werte[ $gruppe ][ $schluessel ] );
			}
		}
		return $werte;
	}

	/** Option: Zeitpunkt, an dem die Rechnungsstellung zuletzt eingeschaltet wurde (Paket 4, LGP-0230-016). */
	public const AKTIV_SEIT = 'saldofest_invoice_active_since';

	/**
	 * Seit wann die Rechnungsstellung eingeschaltet ist.
	 *
	 * Ein Shop, der sie eingeschaltet hat, bevor es diesen Zeitstempel gab, stellt seit seiner ersten Rechnung aus - ab
	 * dann gilt sie (Durchsicht Paket 4, [836]). Hier stand der erste Blick nach dem Update: Eine Bestellung von gestern,
	 * die morgen bezahlt wird, bekam dann keine Rechnung mehr von selbst, waehrend sie vor dem Update eine bekommen
	 * haette. Ohne Rechnung im Archiv beginnt es beim ersten Blick.
	 */
	public static function aktiv_seit(): int {
		$seit = (int) get_option( self::AKTIV_SEIT, 0 );
		if ( 0 === $seit && self::active() ) {
			$seit = self::aktiv_seit_fuer_bestand( InvoicesRepo::aeltester_beleg(), time() );
			update_option( self::AKTIV_SEIT, $seit, false );
		}
		return $seit;
	}

	/** Option: die hoechste Bestellkennung beim Einschalten der Rechnungsstellung (LGP-7040-034, `Herkunft::vor_einschalten()`). */
	public const BESTAND_BIS = 'saldofest_invoice_bestand_bis';

	/**
	 * Bis zu welcher Bestellkennung der Shop beim Einschalten reichte. Eine Bestellung mit hoeherer Kennung kam danach in
	 * den Shop - traegt sie ein Datum von davor, ist sie eingespielt.
	 *
	 * Ein Shop, der vor dieser Option eingeschaltet hat, bekommt den heutigen Stand: Was jetzt da ist, gilt als laufend
	 * und bekommt seine Rechnung - wie vor der Option.
	 */
	public static function bestand_bis(): ?int {
		$bis = get_option( self::BESTAND_BIS, null );
		if ( null === $bis || false === $bis ) {
			if ( ! self::active() ) {
				return null;
			}
			// 0 heisst „beim Einschalten keine Bestellung“ - dann ist jede mit altem Datum eingespielt.
			$bis = self::hoechste_bestellung();
			if ( null === $bis ) {
				return null;
			}
			update_option( self::BESTAND_BIS, $bis, false );
		}
		return (int) $bis;
	}

	/**
	 * Die hoechste Bestellkennung im Shop, Entwuerfe und Papierkorb eingeschlossen - Kennungen wachsen nur; null ohne
	 * WooCommerce. `auto-draft` ist die Bestellung, die gerade in der Verwaltung angelegt wird (Durchsicht, LGP-7040-034):
	 * Ihr Datum stammt vom Oeffnen der Seite, und ohne sie galt sie nach dem Speichern als eingespielt.
	 */
	private static function hoechste_bestellung(): ?int {
		if ( ! function_exists( 'wc_get_orders' ) || ! function_exists( 'wc_get_order_statuses' ) ) {
			return null;
		}
		$ids   = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'status'  => array_merge( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', 'auto-draft', 'trash' ) ),
				'limit'   => 1,
				'orderby' => 'ID',
				'order'   => 'DESC',
				'return'  => 'ids',
			)
		);
		$erste = is_array( $ids ) ? reset( $ids ) : false;
		return is_numeric( $erste ) ? (int) $erste : 0;
	}

	/**
	 * Rein: der Beginn fuer einen Shop ohne Zeitstempel - die erste Rechnung, sonst jetzt.
	 *
	 * @param int|null $erste_rechnung Wann die aelteste Rechnung entstand (`InvoicesRepo::aeltester_beleg()`).
	 * @param int      $jetzt          Unix-Sekunden.
	 */
	public static function aktiv_seit_fuer_bestand( ?int $erste_rechnung, int $jetzt ): int {
		return null === $erste_rechnung ? $jetzt : min( $erste_rechnung, $jetzt );
	}

	/**
	 * Was sich an den Rechnungseinstellungen geaendert hat - die SCHLUESSEL, nicht die Werte (Paket 3, LGP-0426-005).
	 *
	 * Bankverbindung, Anschrift und Steuernummer stehen auf jeder Rechnung; wer sie wann geaendert hat, gehoert ins
	 * Protokoll. Die Werte selbst nicht: eine IBAN in einem Protokoll, das ins Support-Paket wandert, waere eine Kopie
	 * mehr. Den Benutzer setzt `Log`.
	 *
	 * @param array<string, mixed> $vorher  Die Einstellungen davor.
	 * @param array<string, mixed> $nachher Die Einstellungen danach.
	 */
	public static function protokolliere( array $vorher, array $nachher ): void {
		$geaendert = array();
		foreach ( array( 'issuer', 'numbering', 'format' ) as $gruppe ) {
			$alt = (array) ( $vorher[ $gruppe ] ?? array() );
			$neu = (array) ( $nachher[ $gruppe ] ?? array() );
			foreach ( array_unique( array_merge( array_keys( $alt ), array_keys( $neu ) ) ) as $schluessel ) {
				if ( wp_json_encode( $alt[ $schluessel ] ?? null ) !== wp_json_encode( $neu[ $schluessel ] ?? null ) ) {
					$geaendert[] = $gruppe . '.' . $schluessel;
				}
			}
		}
		foreach ( array( 'active', 'issue_trigger' ) as $schluessel ) {
			if ( wp_json_encode( $vorher[ $schluessel ] ?? null ) !== wp_json_encode( $nachher[ $schluessel ] ?? null ) ) {
				$geaendert[] = $schluessel;
			}
		}
		if ( array() === $geaendert ) {
			return;
		}
		sort( $geaendert );
		\Saldofest\Log::info( 'invoice_settings_changed', 'Invoice settings changed: ' . implode( ', ', $geaendert ), array( 'changed' => $geaendert ) );
	}

	/**
	 * Whether the invoice module issues documents (assistant completed with
	 * the "saldofest" decision and active flag set).
	 */
	public static function active(): bool {
		return true === self::all()['active'];
	}

	/**
	 * Recursive merge where the patch wins; lists (integer-keyed arrays)
	 * are replaced wholesale.
	 *
	 * @param array<string, mixed> $base  Base values.
	 * @param array<string, mixed> $patch Overrides.
	 * @return array<string, mixed>
	 */
	private static function merge( array $base, array $patch ): array {
		foreach ( $patch as $key => $value ) {
			if (
				is_array( $value )
				&& isset( $base[ $key ] )
				&& is_array( $base[ $key ] )
				&& ! array_is_list( $value )
			) {
				$base[ $key ] = self::merge( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}
}
