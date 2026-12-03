<?php
/**
 * Access to the saldofest_settings option (Blaupause 4.5 schema).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Single source of truth for the plugin-side settings JSON. The structure is
 * identical to sites.settings on the server (Blaupause 4.5); wizard progress
 * lives alongside under the "wizard" key.
 */
final class Settings {

	private const OPTION = 'saldofest_settings';

	/**
	 * Marker option that survives the render which quarantined the
	 * settings (Befund 6-20).
	 */
	private const QUARANTINED = 'saldofest_settings_quarantined_at';

	/**
	 * Corrupt-settings marker (F-P08): when JSON decoding fails, the raw
	 * value is preserved under a timestamped backup option.
	 *
	 * Befund 6-20: an EMPTY value is not damage. `json_decode( '' )`
	 * answers `null`, and so does `json_decode( 'null' )` - both counted
	 * as "beschädigt", quarantined a shop that had simply never been set
	 * up, and told its owner that his settings were broken by a database
	 * migration. The question is whether the stored value is UNREADABLE,
	 * not whether it is empty.
	 */
	public static function is_corrupt(): bool {
		return self::looks_corrupt( get_option( self::OPTION, null ) );
	}

	/**
	 * The same question without WordPress, so it can be tested (6-20).
	 *
	 * @param mixed $raw The stored option value.
	 */
	public static function looks_corrupt( $raw ): bool {
		if ( null === $raw || is_array( $raw ) ) {
			return false;
		}
		if ( ! is_string( $raw ) && ! is_numeric( $raw ) ) {
			return true;
		}
		$text = trim( (string) $raw );
		if ( '' === $text || 'null' === $text ) {
			return false;
		}
		// Paket 3 ([821], LGP-0220-003, zweite Seite): gueltiges JSON, das kein Objekt ist („0“, „1“, „false“, eine Zahl,
		// eine Zeichenkette), verwirft `all()` still und rechnet mit Werkseinstellungen - es ist so beschaedigt wie ein
		// abgeschnittener Wert, und hier galt es als heil.
		return ! is_array( json_decode( $text, true ) );
	}

	/** Wo die Sicherung der beschaedigten Rohdaten liegt - oder '', wenn sie misslang (Paket 3, [821]; LGP-0220-003). */
	public const QUARANTINE_COPY = 'saldofest_settings_quarantine_copy';

	/**
	 * Handle F-P08: back up the broken raw value, reset, log - and leave
	 * a marker, because the notice is the only thing that says what
	 * happened and it used to live for exactly one page view (6-20).
	 *
	 * Paket 3 ([821], LGP-0220-003): Hier wurde gesichert, was `get_option()` lieferte, und danach das Original
	 * geloescht. `sf_settings` liegt als PHP-Array in der Datenbank, also serialisiert; ist die
	 * Serialisierung zerbrochen (Zeichensatz-Umstellung, Suchen-Ersetzen im SQL-Abzug, Handaenderung), liefert
	 * `get_option()` `false` - WordPress verwirft einen neuen Wert `false` als „unveraendert“ -, und geloescht wurde die
	 * einzige Kopie, waehrend der Hinweis sagte, die Rohdaten seien gesichert. Jetzt wird die Rohzeile selbst gelesen,
	 * als Zeichenkette gesichert, die Sicherung zurueckgelesen - und nur, wenn sie stimmt, das Original entfernt. Misslingt
	 * sie, bleibt das Original, und der Hinweis sagt das.
	 */
	public static function quarantine_corrupt(): void {
		$roh       = self::rohzeile();
		$kopie     = 'saldofest_settings_corrupt_' . time();
		$gesichert = null !== $roh && add_option( $kopie, $roh, '', false ) && get_option( $kopie, null ) === $roh;
		if ( $gesichert ) {
			delete_option( self::OPTION );
		}
		update_option( self::QUARANTINE_COPY, $gesichert ? $kopie : '', false );
		update_option( self::QUARANTINED, gmdate( 'c' ), false );
		Log::error(
			'F-P08',
			$gesichert
				? 'Settings were corrupt; raw value backed up, wizard reset.'
				: 'Settings were corrupt; the raw value could not be backed up and stays where it was.'
		);
	}

	/**
	 * Die Rohzeile der Einstellungen, so wie sie in der Datenbank steht - oder null, wenn es keine gibt.
	 *
	 * Nicht `get_option()`: Das packt einen serialisierten Wert aus und antwortet auf einen zerbrochenen mit `false` -
	 * genau den Wert, der gesichert werden soll.
	 */
	private static function rohzeile(): ?string {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			$wert = get_option( self::OPTION, null );
			return is_string( $wert ) ? $wert : null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- die Rohzeile, ausdruecklich am Optionszwischenspeicher vorbei.
		$wert = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION ) );
		return is_string( $wert ) ? $wert : null;
	}

	/**
	 * Unter welchem Namen die Rohdaten nach der Quarantaene liegen - oder '', wenn die Sicherung misslang und das Original
	 * stehen blieb (Paket 3, [821]; LGP-0220-003).
	 */
	public static function quarantine_copy(): string {
		return (string) get_option( self::QUARANTINE_COPY, '' );
	}

	/**
	 * Whether a quarantine happened and the setup has not been walked
	 * again since (Befund 6-20).
	 */
	public static function was_quarantined(): bool {
		return '' !== (string) get_option( self::QUARANTINED, '' );
	}

	/**
	 * The way back: the merchant walked the setup again, so the notice has
	 * done its work. Called from the wizard's save handler - not from a
	 * render, and not by a link (Befund B-9).
	 */
	public static function clear_quarantine(): void {
		delete_option( self::QUARANTINED );
	}

	/**
	 * Full settings array with defaults merged (Blaupause 4.5 structure).
	 *
	 * @return array<string, mixed>
	 */
	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$decoded = json_decode( (string) $stored, true );
			$stored  = is_array( $decoded ) ? $decoded : array();
		}
		$merged = array_replace_recursive( self::defaults(), $stored );
		// LGP-1011-013 ([829]): Ein gespeicherter Wert von vorher faellt weg - sonst truege ihn jedes Speichern weiter.
		unset( $merged['misc_revenue_account'] );
		if ( null === ( $merged['accounts_skr'] ?? null ) ) {
			// Written before the key existed. Which chart those accounts were
			// meant for is not knowable, so nothing is claimed: they count as
			// belonging to the configured one, and the next save through the
			// settings form records the truth (Befund A-5, R9).
			$merged['accounts_skr'] = $merged['skr'];
		}
		// LGP-0295-001: the three accounts of the sonstige Leistungen came
		// after many shops were set up. Those get the standard suggestion of
		// their chart instead of a red month - see Prefill::fill_new_accounts().
		// Paket 3 ([801]): the account for issued vouchers too.
		return Prefill::fill_new_accounts( $stored, $merged );
	}

	/**
	 * Persist a partial update (deep-merged over the stored value).
	 *
	 * @param array<string, mixed> $patch Keys to update.
	 */
	public static function update( array $patch ): void {
		$current = self::all();
		$merged  = array_replace_recursive( $current, $patch );
		// Lists must replace, not merge by index.
		foreach ( array( 'revenue_accounts', 'payment_accounts' ) as $list_key ) {
			if ( array_key_exists( $list_key, $patch ) ) {
				$merged[ $list_key ] = $patch[ $list_key ];
			}
		}
		update_option( self::OPTION, $merged, false );
		// Befund 6-20: writing settings IS the way back out of the F-P08
		// notice. Clearing it here rather than in the wizard handler means
		// no second path can forget it.
		self::clear_quarantine();
		// Paket 3 (LGP-0228-023): Hier stand `Observed::flush()` mit der
		// Begruendung „a merchant who just saved must not have to wait for the
		// cache to expire to see the effect“. Die Durchsicht liest Bestellungen
		// und die Steuertabelle, keine Einstellung - ein Speichern aendert an
		// ihr nichts. Geleert wurde sie trotzdem bei jedem Speichern, also bei
		// jedem Schritt des Assistenten zweimal, und der naechste Aufruf las den
		// Shop neu. Veralten kann sie nur gegenueber neuen Bestellungen; dafuer
		// leert die Einstellungsseite sie, wenn der Haendler aus der Pruefliste
		// kommt (`SettingsPage::render()`, `sf_zurueck`).
		// Route-28 push listens here (Blaupause 4.5: push after every save).
		do_action( 'saldofest_settings_updated' );
	}

	/**
	 * Wizard progress: 0 = not started, 1-5 = last completed step,
	 * -1 = completed.
	 */
	public static function wizard_step(): int {
		return (int) ( self::all()['wizard']['completed_step'] ?? 0 );
	}

	/**
	 * Whether the onboarding wizard has been completed.
	 */
	public static function wizard_done(): bool {
		return -1 === self::wizard_step();
	}

	/**
	 * Persist wizard progress (-1 = completed).
	 *
	 * @param int $step Last completed step, or -1 once finished.
	 */
	public static function set_wizard_step( int $step ): void {
		self::update( array( 'wizard' => array( 'completed_step' => $step ) ) );
	}

	/**
	 * Default settings (Blaupause 4.5 JSON with null accounts; concrete
	 * defaults come from the wizard prefill, Blaupause 5.4).
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'skr'                                     => 'skr03',
			// Befund A-5: which chart the stored accounts were last prefilled
			// or confirmed for. Diverges from 'skr' only after a switch that
			// did not carry the accounts along - R9 blocks the export then.
			// The default is null on purpose: a stored setting written before
			// this key existed must NOT inherit 'skr03' here, or every SKR04
			// shop would be blocked by R9 the moment it updates. all() heals
			// it to the configured chart instead - see there.
			'accounts_skr'                            => null,
			'consultant_number'                       => null,
			'client_number'                           => null,
			'account_length'                          => 4,
			'fiscal_year_start'                       => '01-01',
			'lock_flag'                               => 1,
			'revenue_accounts'                        => array(),
			'zero_rate_eu_b2b_account'                => null,
			'zero_rate_export_account'                => null,
			// K-3: the domestic zero rate (Photovoltaik nach Paragraf 12 Absatz 3
			// UStG, and every Kleinunternehmer shop that calculates no tax at
			// all). R1 blocked on it and there was no field to fill. null here:
			// it means four different legal situations. Paket 3
			// (LGP-5156-011): a Kleinunternehmer gets the suggestion 8192/4184
			// in the wizard and on the settings page
			// (`Prefill::kleinunternehmer_konto()`), as a suggestion.
			'zero_rate_domestic_account'              => null,
			'oss_revenue_account'                     => null,
			// LGP-0295-001: a download, a licence, an online course is a
			// sonstige Leistung, not a supply of goods. Abroad it is not taxable
			// in Germany (Paragraf 3a UStG) and books on its own account - to an
			// EU business (Kz 21), to a third country (Kz 45), and at a foreign
			// EU rate in the OSS with DATEV key 250. null here; the suggestion
			// comes from the wizard, or for a shop set up before, from all().
			'zero_rate_eu_service_account'            => null,
			'zero_rate_third_country_service_account' => null,
			'oss_service_account'                     => null,
			// Paket 3 (DECISIONS [801], LGP-5156-009): a sold multi-purpose
			// voucher (Mehrzweck-Gutschein) is no revenue - its sale is not
			// subject to VAT (Paragraf 3 Absatz 15 UStG) and books without a
			// BU key on this account; a redeemed gift card books against it.
			// A liability for a balance-sheet merchant, "Erhaltene Anzahlungen"
			// in DATEV's EUeR assignment. null here; the suggestion (1796 /
			// 3786, "Ausgegebene Geschenkgutscheine") comes from the wizard, or
			// for a shop set up before, from all().
			'voucher_account'                         => null,
			// Paket 3 (DECISIONS [797] 6, [805], LGP-0301-002): foreign VAT
			// on a delivery to a third country - British VAT up to 135 GBP,
			// Swiss MWST, Norwegian MVA. From the German side the supply stays
			// a tax-free export; the foreign tax books on this account. No
			// suggestion: neither DATEV chart has a standard account for it,
			// and the Kanzlei assigns it so that it is income for a merchant
			// with an Einnahmen-Ueberschuss-Rechnung (Berichtigung U4108).
			'foreign_tax_account'                     => null,
			'payment_accounts'                        => array(),
			'transit_account'                         => null,
			'fee_account'                             => null,
			'fee_bu_key'                              => null,
			// Paket 3 (LGP-1011-013, LGP-7030-012, [829]): Hier stand `misc_revenue_account` => null - ein lokales Feld fuer das
			// Konto der sonstigen Erloese, das keine Oberflaeche des Plugins setzte und das nie aus der App zurueckkam. Das
			// Konto gehoert der Saldofest-App (APP_OWNED_KEYS, Blaupause 4.5), und nur sie bucht darauf. Das Plugin pruefte
			// R4 und R10 gegen ein immer leeres Feld, der Dienst gegen das echte - zwei Seiten, nie dasselbe Konto.
			'difference_policy'                       => 'report_only',
			'outgoing_images_upload'                  => false,
			// Blaupause 7.7 (Befund H-4): the uninstall routine removes
			// configuration only when this was switched on. Default off,
			// because deleting bookkeeping metadata by accident is worse
			// than leaving a few rows behind. Invoices and exports are
			// exempt from it either way - see uninstall.php.
			'remove_data_on_uninstall'                => false,
			'automation'                              => array(
				'enabled'                 => false,
				'day_of_month'            => 5,
				'extra_recipient'         => null,
				'attach_inbound_invoices' => true,
				'attach_outgoing_images'  => false,
			),
			'wizard'                                  => array(
				'completed_step' => 0,
			),
		);
	}
}
