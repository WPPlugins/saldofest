<?php
/**
 * Diagnose file, review state and problem report (Blaupause 3.7, 3.9).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

use Saldofest\Export\ExportsRepo;
use Saldofest\Log;
use Saldofest\Plugin;
use Saldofest\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin-post handlers for the help tab and the review callout.
 */
final class SupportActions {

	public const REVIEW_OPTION = 'saldofest_review_state';

	/**
	 * Form id of the problem report for `FormState`: the handler stores the
	 * draft under it and the help tab reads it back.
	 */
	public const MELDEN = 'melden';

	/**
	 * Flash surface that carries the case id of a sent report to the help tab.
	 */
	public const MELDUNG_FLASH = 'hilfe-meldung';

	/**
	 * Query flag: the report was handed to the shop's mail. A result, shown once - WordPress removes it from the
	 * address after the load (`AdminPage::ergebnis_parameter()`). The states that keep the text in the form
	 * (`empty`, `adresse`, `failed`) travel in `saldofest_feedback` and stay.
	 */
	public const GEMELDET = 'sf_gemeldet';

	/**
	 * Longest report text that is mailed, in characters.
	 */
	public const MELDUNG_MAX_ZEICHEN = 20000;

	/**
	 * How long an identical report from the same user is treated as a
	 * double click instead of a second report, in seconds.
	 */
	private const MELDUNG_RIEGEL_S = 120;

	/**
	 * Hook the handlers.
	 */
	public static function register(): void {
		Guard::post( 'saldofest_diagnose', array( self::class, 'diagnose' ), 'hilfe', array( 'satz' => array( Guard::class, 'diagnose_satz' ) ) );
		Guard::post( 'saldofest_feedback', array( self::class, 'feedback' ), 'hilfe' );
		// The review callout stands on the export tab, and both of its
		// buttons return there - so does the failure path.
		Guard::post( 'saldofest_review_later', array( self::class, 'review_later' ), 'export' );
		Guard::post( 'saldofest_review_optout', array( self::class, 'review_optout' ), 'export' );
	}

	/**
	 * Whether the review callout may show (Blaupause 3.9 trigger rules).
	 *
	 * Only once the plugin is listed in the directory: before that, the page
	 * the callout leads to does not exist.
	 */
	public static function review_due(): bool {
		if ( ! self::im_verzeichnis() ) {
			return false;
		}
		$recent_error = self::fehler_der_woche( time() )['anzahl'] > 0;
		return self::review_decision( self::review_state(), ExportsRepo::count_periods(), $recent_error );
	}

	/**
	 * Whether the plugin is listed in the WordPress directory.
	 *
	 * WordPress' update check asks WordPress.org about every installed plugin
	 * and stores the answer; a plugin the directory knows is in it.
	 */
	public static function im_verzeichnis(): bool {
		return self::im_verzeichnis_aus( get_site_transient( 'update_plugins' ), plugin_basename( SALDOFEST_FILE ) );
	}

	/**
	 * The rule behind `im_verzeichnis()`, pure: an entry of this plugin in the
	 * stored answer, with a WordPress.org id.
	 *
	 * @param mixed  $stand Value of `update_plugins` (an object, or false before the first check).
	 * @param string $datei Main file of the plugin as `plugin_basename()` names it.
	 */
	public static function im_verzeichnis_aus( $stand, string $datei ): bool {
		if ( ! is_object( $stand ) ) {
			return false;
		}
		foreach ( array( 'response', 'no_update' ) as $liste ) {
			$eintraege = isset( $stand->{$liste} ) && is_array( $stand->{$liste} ) ? $stand->{$liste} : array();
			$eintrag   = $eintraege[ $datei ] ?? null;
			if ( is_object( $eintrag ) && str_starts_with( (string) ( $eintrag->id ?? '' ), 'w.org/plugins/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * How many errors the last seven days carried, and when the newest was.
	 *
	 * One place for the help tab's status line and for the review rule, so
	 * the two cannot disagree. Counted in the database over the time span -
	 * not over the newest rows of the log, which notes can fill.
	 *
	 * @param int $jetzt Now, as Unix time.
	 * @return array{anzahl: int, letzter: string} Count and newest timestamp (GMT), '' when none.
	 */
	public static function fehler_der_woche( int $jetzt ): array {
		return Log::fehler_seit( $jetzt - 7 * DAY_IN_SECONDS );
	}

	/**
	 * The rule of Blaupause 3.9 as a pure function.
	 *
	 * @param array{shown_count: int, opted_out: bool, later_period_count: int, armed_at_periods: int} $state        Persisted state.
	 * @param int                                                                                      $periods      Distinct months exported so far.
	 * @param bool                                                                                     $recent_error Error within the last seven days.
	 */
	public static function review_decision( array $state, int $periods, bool $recent_error ): bool {
		if ( true === $state['opted_out'] || (int) $state['shown_count'] >= 3 ) {
			return false;
		}
		if ( $periods < 2 ) {
			return false;
		}
		if ( (int) $state['later_period_count'] > 0 && $periods < (int) $state['later_period_count'] + 2 ) {
			return false;
		}
		return ! $recent_error;
	}

	/**
	 * Whether an export may arm the callout: only when a month has been
	 * exported that was not exported at the last arming.
	 *
	 * The cap of three counts offers, and a repeat run of the same month -
	 * the usual step after fixing a checklist point - is not a new offer.
	 *
	 * @param array{armed_at_periods: int} $state   Persisted state.
	 * @param int                          $periods Distinct months exported so far.
	 */
	public static function arm_decision( array $state, int $periods ): bool {
		return $periods > (int) $state['armed_at_periods'];
	}

	/**
	 * Arm the callout for the export that was just written.
	 *
	 * Called from the export handler, which is nonce-checked, never while a
	 * page renders: opening a tab must not use up one of the three offers.
	 */
	public static function arm_review(): void {
		$state   = self::review_state();
		$periods = ExportsRepo::count_periods();
		if ( ! self::arm_decision( $state, $periods ) || ! self::review_due() ) {
			return;
		}
		$state['shown_count']      = (int) $state['shown_count'] + 1;
		$state['armed_at_periods'] = $periods;
		update_option( self::REVIEW_OPTION, $state, false );
	}

	/**
	 * Whether the callout belongs on screen right now: the export it was
	 * armed for is still the newest month. Pure read.
	 */
	public static function review_armed(): bool {
		$periods = ExportsRepo::count_periods();
		return self::im_verzeichnis() && self::armed_decision( self::review_state(), $periods );
	}

	/**
	 * The display rule, pure. It honours both answers ("Später", "Nicht mehr
	 * fragen") with the same fields `review_decision()` reads, so a button
	 * that says "do not ask again" ends the callout at once.
	 *
	 * @param array{shown_count: int, opted_out: bool, later_period_count: int, armed_at_periods: int} $state   Persisted state.
	 * @param int                                                                                      $periods Distinct months exported so far.
	 */
	public static function armed_decision( array $state, int $periods ): bool {
		if ( true === $state['opted_out'] ) {
			return false;
		}
		if ( (int) $state['later_period_count'] > 0 && $periods < (int) $state['later_period_count'] + 2 ) {
			return false;
		}
		return $periods > 0 && (int) $state['armed_at_periods'] === $periods;
	}

	/**
	 * The persisted review state with defaults. Both counters hold months,
	 * not runs.
	 *
	 * @return array{shown_count: int, opted_out: bool, later_period_count: int, armed_at_periods: int}
	 */
	public static function review_state(): array {
		$stored = get_option( self::REVIEW_OPTION, array() );
		return array_merge(
			array(
				'shown_count'        => 0,
				'opted_out'          => false,
				'later_period_count' => 0,
				'armed_at_periods'   => 0,
			),
			is_array( $stored ) ? $stored : array()
		);
	}

	/**
	 * "Später": ask again two more months later at the earliest.
	 */
	public static function review_later(): void {
		check_admin_referer( 'saldofest_review_later' );
		self::require_capability();
		$state                       = self::review_state();
		$state['later_period_count'] = ExportsRepo::count_periods();
		update_option( self::REVIEW_OPTION, $state, false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : AdminPage::url( 'export' ) );
		exit;
	}

	/**
	 * "Nicht mehr fragen": permanent opt-out.
	 */
	public static function review_optout(): void {
		check_admin_referer( 'saldofest_review_optout' );
		self::require_capability();
		$state              = self::review_state();
		$state['opted_out'] = true;
		update_option( self::REVIEW_OPTION, $state, false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : AdminPage::url( 'export' ) );
		exit;
	}

	/**
	 * Stream the diagnose JSON.
	 *
	 * Asked for right after a problem report, the file carries the report's
	 * case id in its name, so support can match the two.
	 */
	public static function diagnose(): void {
		check_admin_referer( 'saldofest_diagnose' );
		self::require_capability();
		$kennung = isset( $_GET['sf_kennung'] ) ? sanitize_text_field( wp_unslash( $_GET['sf_kennung'] ) ) : '';
		\Saldofest\Download::begin_stream(
			'application/json; charset=utf-8',
			self::diagnose_dateiname( $kennung, new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )
		);
		echo self::diagnose_json(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download stream.
		exit;
	}

	/**
	 * The file name of the diagnose download: with a valid case id, named
	 * after it; otherwise after the merchant's calendar day (not UTC's).
	 *
	 * @param string             $kennung Case id from the report, or ''.
	 * @param \DateTimeImmutable $jetzt   Now, in Berlin time.
	 */
	public static function diagnose_dateiname( string $kennung, \DateTimeImmutable $jetzt ): string {
		if ( self::ist_kennung( $kennung ) ) {
			return 'saldofest-diagnose-' . $kennung . '.json';
		}
		return 'saldofest-diagnose-' . $jetzt->format( 'Y-m-d' ) . '.json';
	}

	/**
	 * Whether a string is a case id as `meldung_kennung()` builds it.
	 *
	 * @param string $kennung Candidate.
	 */
	public static function ist_kennung( string $kennung ): bool {
		return 1 === preg_match( '/^SF-\d{6}-[A-Z0-9]{4}$/', $kennung );
	}

	/**
	 * The diagnose file as JSON text.
	 */
	public static function diagnose_json(): string {
		return (string) wp_json_encode( self::diagnose_payload(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * What the diagnose file contains (Blaupause 3.7).
	 *
	 * No personal data: no customer, no order number, no name or address,
	 * and no Berater- or Mandantennummer - only whether they are still the
	 * placeholder. Every top-level key is described in words on the contact
	 * page and on the help tab; adding one means describing it there too.
	 *
	 * @return array<string, mixed>
	 */
	public static function diagnose_payload(): array {
		global $wp_version;
		$settings = Settings::all();

		// The order window starts on the first of the month three months
		// back, in Berlin time: a start on a month boundary is comparable
		// between two diagnose files of the same shop, and "first day of"
		// cannot overflow the way "-3 months" does on the 31st.
		$fensterbeginn = ( new \DateTimeImmutable( 'now', new \DateTimeZone( 'Europe/Berlin' ) ) )
			->modify( 'first day of -3 months' )
			->setTime( 0, 0 );

		// One row per kind of error and warning, from the whole log: twenty
		// identical sentences would push out the two that explain the case.
		$ereignisse = self::ereignisse_zusammengefasst( Log::latest( 2 * Log::MAX_ROWS_PER_CLASS, array( 'error', 'warn' ) ) );

		$mapping = array(
			'revenue_accounts'                        => array_map(
				static fn( array $row ): array => array(
					'satz'       => isset( $row['rate'] ) ? (float) $row['rate'] : null,
					'konto'      => $row['account'] ?? null,
					'erstattung' => $row['refund_account'] ?? null,
				),
				(array) $settings['revenue_accounts']
			),
			'zero_rate_eu_b2b_account'                => $settings['zero_rate_eu_b2b_account'],
			'zero_rate_export_account'                => $settings['zero_rate_export_account'],
			'zero_rate_domestic_account'              => $settings['zero_rate_domestic_account'] ?? null,
			'oss_revenue_account'                     => $settings['oss_revenue_account'],
			'zero_rate_eu_service_account'            => $settings['zero_rate_eu_service_account'] ?? null,
			'zero_rate_third_country_service_account' => $settings['zero_rate_third_country_service_account'] ?? null,
			'oss_service_account'                     => $settings['oss_service_account'] ?? null,
			'voucher_account'                         => $settings['voucher_account'] ?? null,
			'foreign_tax_account'                     => $settings['foreign_tax_account'] ?? null,
			// The gateway id, not its title - a title is free text.
			'payment_accounts'                        => array_map(
				static fn( array $row ): array => array(
					'zahlart' => isset( $row['gateway_id'] ) ? (string) $row['gateway_id'] : null,
					'konto'   => $row['account'] ?? null,
				),
				(array) $settings['payment_accounts']
			),
			'transit_account'                         => $settings['transit_account'],
			'fee_account'                             => $settings['fee_account'],
		);

		$payload = array(
			'plugin_version'       => SALDOFEST_VERSION,
			'wp_version'           => (string) $wp_version,
			'wc_version'           => defined( 'WC_VERSION' ) ? WC_VERSION : null,
			'php_version'          => PHP_VERSION,
			'active_gateways'      => self::zahlarten(),
			'skr'                  => $settings['skr'],
			'kanzleidaten'         => self::kanzleidaten( $settings ),
			// The times below are UTC (`Z`); the merchant writes "at noon" in shop time.
			'erstellt'             => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'zeitzone_des_shops'   => wp_timezone()->getName(),
			'mapping_accounts'     => $mapping,
			'bestellungen'         => array(
				'ab'     => $fensterbeginn->format( 'Y-m-d' ),
				'anzahl' => self::bestellungen_seit( $fensterbeginn->getTimestamp() ),
				'status' => 'alle',
			),
			'shop'                 => self::shop_lage(),
			// The host states that explain a silent stop: the cache directory,
			// the storage root and the scheduler. No paths, no user names.
			'cache_dir'            => \Saldofest\Export\Storage::cache_state(),
			'uploads_writable'     => self::uploads_writable(),
			'cron'                 => self::cron_state(),
			'tabellen_ohne_innodb' => \Saldofest\Install::ohne_innodb(),
			'leitung'              => self::leitung(),
			'monatsstand'          => self::monatsstand(),
			'ereignisse'           => $ereignisse,
		);
		return $payload;
	}

	/**
	 * The payment methods of the shop: every gateway WooCommerce has
	 * registered, with its switch, and every gateway id the orders carry -
	 * including one whose plugin is gone. `get_available_payment_gateways()`
	 * would answer for the current cart only, which is empty in the admin.
	 *
	 * @return array<int, array{id: string, eingeschaltet: bool|null, in_bestellungen: bool}>
	 */
	private static function zahlarten(): array {
		$quelle = \Saldofest\Observed::gateways();
		$aus    = array();
		foreach ( $quelle['registered'] as $zahlart ) {
			$aus[ (string) $zahlart['gateway_id'] ] = array(
				'id'              => (string) $zahlart['gateway_id'],
				'eingeschaltet'   => (bool) $zahlart['enabled'],
				'in_bestellungen' => false,
			);
		}
		foreach ( $quelle['observed'] as $zahlart ) {
			$id = (string) $zahlart['gateway_id'];
			if ( ! isset( $aus[ $id ] ) ) {
				$aus[ $id ] = array(
					'id'              => $id,
					'eingeschaltet'   => null,
					'in_bestellungen' => true,
				);
				continue;
			}
			$aus[ $id ]['in_bestellungen'] = true;
		}
		ksort( $aus );
		return array_values( $aus );
	}

	/**
	 * The firm settings support asks about first, without the numbers
	 * themselves: account length, the lock flag of the batch header, and
	 * whether the Berater- and Mandantennummer are still placeholders.
	 *
	 * @param array<string, mixed> $settings Plugin settings.
	 * @return array{kontenlaenge: int, festschreibung: int, beraternummer_platzhalter: bool, mandantennummer_platzhalter: bool}
	 */
	public static function kanzleidaten( array $settings ): array {
		$berater     = $settings['consultant_number'] ?? null;
		$mandant     = $settings['client_number'] ?? null;
		$platzhalter = \Saldofest\Extf\HeaderSettings::platzhalter(
			null === $berater ? null : (int) $berater,
			null === $mandant ? null : (int) $mandant
		);
		return array(
			'kontenlaenge'                => (int) ( $settings['account_length'] ?? 4 ),
			'festschreibung'              => (int) ( $settings['lock_flag'] ?? 1 ),
			'beraternummer_platzhalter'   => $platzhalter['berater'],
			'mandantennummer_platzhalter' => $platzhalter['mandant'],
		);
	}

	/**
	 * Orders created since a point in time, counted without loading them:
	 * one id is fetched, the total comes from the pagination.
	 *
	 * @param int $seit Unix time.
	 */
	private static function bestellungen_seit( int $seit ): int {
		$ergebnis = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => 'any',
				'date_created' => '>' . $seit,
				'limit'        => 1,
				'paginate'     => true,
				'return'       => 'ids',
			)
		);
		return is_object( $ergebnis ) && isset( $ergebnis->total ) ? (int) $ergebnis->total : 0;
	}

	/**
	 * Problem report: a mail to the support address (Blaupause 3.9).
	 *
	 * The text goes as the merchant wrote it - plain text, so markup such as
	 * an XML element name from an invoice error stays readable. The mail
	 * leaves under the sender address WooCommerce uses for customer mails
	 * and carries a case id; the confirmation names it and offers the
	 * diagnose file with the same id in its name.
	 */
	public static function feedback(): void {
		check_admin_referer( 'saldofest_feedback' );
		self::require_capability();
		$category = isset( $_POST['sf_category'] ) ? sanitize_text_field( wp_unslash( $_POST['sf_category'] ) ) : '';
		// Not `sanitize_textarea_field()`: it removes "<ram:BuyerReference>" from an e-invoice error and "%2D" from a
		// pasted link. The mail is plain text; `meldung_text()` keeps valid UTF-8 without control characters, bounded.
		$text      = isset( $_POST['sf_text'] ) ? self::meldung_text( (string) wp_unslash( $_POST['sf_text'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by meldung_text() for a plain-text mail: valid UTF-8, no control characters, bounded; HTML cleaning would remove what the merchant reports.
		$roh_reply = isset( $_POST['sf_reply'] ) ? sanitize_text_field( wp_unslash( $_POST['sf_reply'] ) ) : '';
		// Checked, not cleaned: `sanitize_email()` would silently turn an
		// address with umlauts into a different one.
		list( $reply_to, $reply_fehler ) = Rechnungsfelder::rechnungs_email( $roh_reply );
		$reply_to                        = (string) $reply_to;
		// The draft survives the redirect on the server, never in the address
		// bar: it is free text about the merchant's problem.
		$entwurf = array(
			'sf_category' => $category,
			'sf_text'     => $text,
			'sf_reply'    => null === $reply_fehler ? $reply_to : $roh_reply,
		);
		if ( null !== $reply_fehler ) {
			FormState::remember( self::MELDEN, $entwurf, array( 'sf_reply' => $reply_fehler ) );
			wp_safe_redirect( AdminPage::url( 'hilfe', array( 'saldofest_feedback' => 'adresse' ) ) . '#sf-melden' );
			exit;
		}
		if ( '' === trim( $text ) ) {
			FormState::remember( self::MELDEN, $entwurf, array( 'sf_text' => __( 'Bitte schreiben Sie, worum es geht.', 'saldofest' ) ) );
			wp_safe_redirect( AdminPage::url( 'hilfe', array( 'saldofest_feedback' => 'empty' ) ) . '#sf-melden' );
			exit;
		}

		// A second click on the same report is the same report.
		$riegel  = 'saldofest_meldung_' . md5( get_current_user_id() . '|' . $category . '|' . $text );
		$kennung = get_transient( $riegel );
		if ( is_string( $kennung ) && self::ist_kennung( $kennung ) ) {
			FormState::forget( self::MELDEN );
			Flash::set( self::MELDUNG_FLASH, $kennung );
			wp_safe_redirect( AdminPage::url( 'hilfe', array( self::GEMELDET => '1' ) ) . '#sf-melden' );
			exit;
		}

		$kennung = self::meldung_kennung( time(), wp_generate_password( 4, false, false ) );

		list( $name, $adresse ) = self::shop_absender();

		$mail = self::meldung_mail(
			$kennung,
			$category,
			$text,
			$reply_to,
			$name,
			$adresse,
			SALDOFEST_VERSION,
			(string) get_bloginfo( 'version' )
		);
		$sent = wp_mail( SALDOFEST_SUPPORT_MAIL, $mail['subject'], $mail['body'], $mail['headers'] );
		if ( ! $sent ) {
			// Usually a host without a working mail route: the text must not
			// disappear then.
			FormState::remember( self::MELDEN, $entwurf, array() );
		} else {
			FormState::forget( self::MELDEN );
			set_transient( $riegel, $kennung, self::MELDUNG_RIEGEL_S );
			Flash::set( self::MELDUNG_FLASH, $kennung );
		}
		wp_safe_redirect( AdminPage::url( 'hilfe', $sent ? array( self::GEMELDET => '1' ) : array( 'saldofest_feedback' => 'failed' ) ) . '#sf-melden' );
		exit;
	}

	/**
	 * The report text as it is mailed: valid UTF-8, line breaks and tabs
	 * kept, other control characters removed, bounded in length - and
	 * otherwise exactly what the merchant typed, angle brackets and percent
	 * signs included. The mail is plain text, so nothing in it is markup.
	 *
	 * @param string $roh Raw form value, already unslashed.
	 */
	public static function meldung_text( string $roh ): string {
		// The help tab must work where mbstring is missing; only the export needs it.
		$text = function_exists( 'mb_scrub' ) ? mb_scrub( $roh, 'UTF-8' ) : wp_check_invalid_utf8( $roh, true );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text );
		if ( 1 === preg_match( '/^.{' . self::MELDUNG_MAX_ZEICHEN . '}/us', $text, $kopf ) ) {
			$text = $kopf[0];
		}
		return trim( $text );
	}

	/**
	 * A case id the merchant and support both see: date and four random
	 * characters, e.g. "SF-261028-K7QD". Not a counter - nothing about the
	 * shop can be read from it.
	 *
	 * @param int    $jetzt  Unix time.
	 * @param string $zufall Random characters.
	 */
	public static function meldung_kennung( int $jetzt, string $zufall ): string {
		$zufall = substr( strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $zufall ) ) . 'XXXX', 0, 4 );
		return 'SF-' . gmdate( 'ymd', $jetzt ) . '-' . $zufall;
	}

	/**
	 * The report mail to the support address, pure: subject, body and headers.
	 *
	 * The body is the text, the case id and the versions of Saldofest and
	 * WordPress - nothing from the shop's orders or customers. The sender is
	 * the shop's own mail sender, so SPF and DKIM match the address the mail
	 * claims; a reply address goes into Reply-To only if the merchant gave one.
	 *
	 * @param string $kennung       Case id.
	 * @param string $kategorie     Chosen category.
	 * @param string $text          Cleaned report text.
	 * @param string $reply_to      Checked reply address, or ''.
	 * @param string $absender_name Sender name WooCommerce uses for customer mails.
	 * @param string $absender      Sender address WooCommerce uses for customer mails.
	 * @param string $plugin        Plugin version.
	 * @param string $wp            WordPress version.
	 * @return array{subject: string, body: string, headers: array<int, string>}
	 */
	public static function meldung_mail( string $kennung, string $kategorie, string $text, string $reply_to, string $absender_name, string $absender, string $plugin, string $wp ): array {
		$headers = array_values(
			array_filter(
				\Saldofest\Invoice\Delivery::mail_headers( $absender_name, $absender, $reply_to ),
				static fn( string $zeile ): bool => ! str_starts_with( $zeile, 'Reply-To:' )
			)
		);
		if ( '' !== $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}
		// Plain text even when another plugin switches `wp_mail_content_type` to HTML: the report keeps what was typed, and
		// the angle brackets of an e-invoice message must stay text in the support inbox.
		$headers[] = 'Content-Type: text/plain; charset=UTF-8';
		return array(
			'subject' => '[Saldofest Meldung ' . $kennung . '] ' . ( '' !== $kategorie ? $kategorie : 'Allgemein' ),
			'body'    => $text . "\n\n--\n" . $kennung . "\nPlugin " . $plugin . ' · WP ' . $wp,
			'headers' => $headers,
		);
	}

	/**
	 * Sender name and address as the merchant set them for WooCommerce's own
	 * customer mails.
	 *
	 * @return array{0: string, 1: string} Name and address, either may be ''.
	 */
	private static function shop_absender(): array {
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
	 * The log's errors and warnings, one row per kind: how often, when last
	 * (UTC, with `Z`) and the sentence of the newest. Errors first, then by
	 * frequency; thirty kinds at most. Notes stay out.
	 *
	 * @param array<int, array<string, mixed>> $events Log rows with `ts`, `level`, `code`, `text`, newest first.
	 * @return array<int, array{stufe: string, code: string, anzahl: int, zuletzt: ?string, text: string}>
	 */
	public static function ereignisse_zusammengefasst( array $events ): array {
		$gruppen = array();
		foreach ( $events as $event ) {
			$stufe = (string) ( $event['level'] ?? '' );
			if ( 'error' !== $stufe && 'warn' !== $stufe ) {
				continue;
			}
			$code       = (string) ( $event['code'] ?? '' );
			$schluessel = $stufe . '|' . $code;
			if ( ! isset( $gruppen[ $schluessel ] ) ) {
				$ts                     = (string) ( $event['ts'] ?? '' );
				$gruppen[ $schluessel ] = array(
					'stufe'   => $stufe,
					'code'    => $code,
					'anzahl'  => 0,
					'zuletzt' => 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $ts ) ? str_replace( ' ', 'T', $ts ) . 'Z' : null,
					'text'    => (string) ( $event['text'] ?? '' ),
				);
			}
			++$gruppen[ $schluessel ]['anzahl'];
		}
		$liste = array_values( $gruppen );
		usort(
			$liste,
			static fn( array $a, array $b ): int => array( 'error' === $a['stufe'] ? 0 : 1, -$a['anzahl'], $a['code'] )
				<=> array( 'error' === $b['stufe'] ? 0 : 1, -$b['anzahl'], $b['code'] )
		);
		return array_slice( $liste, 0, 30 );
	}

	/**
	 * What support asks first and is no personal data.
	 *
	 * @return array<string, mixed>
	 */
	private static function shop_lage(): array {
		$rechnung = \Saldofest\Invoice\InvoiceSettings::all();
		return array(
			'hpos'             => class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled(),
			'rechnungsmodul'   => \Saldofest\Invoice\InvoiceSettings::active(),
			// Who issues the shop's invoices when another invoice plugin is present - the merchant's decision.
			'rechnungs_plugin' => $rechnung['conflict_ack']['detected_plugin'] ?? null,
			'entscheidung'     => $rechnung['conflict_ack']['decision'] ?? null,
			'kleinunternehmer' => true === ( $rechnung['issuer']['small_business'] ?? false ),
			'wp_cron_aus'      => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'cron_verspaetet'  => SiteHealth::verspaetete_zeitplaene( time() ),
			'sprache'          => function_exists( 'get_locale' ) ? (string) get_locale() : null,
		);
	}

	/**
	 * Whether the storage root can be written. With `SALDOFEST_STORAGE_DIR`
	 * it lies outside uploads; if it does not exist yet, what counts is
	 * whether it can be created in the folder above.
	 */
	private static function uploads_writable(): bool {
		$base = (string) \Saldofest\Export\Storage::root();
		$da   = '' !== $base && is_dir( $base ) ? $base : dirname( $base );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- a yes/no for the diagnostics file; WP_Filesystem would need credentials.
		return '' !== $base && is_dir( $da ) && is_writable( $da );
	}

	/**
	 * What the connection to the service knows: main state, stored state with
	 * cause and network message, the queue - without token and without
	 * personal data.
	 *
	 * @return array<string, mixed>
	 */
	private static function leitung(): array {
		$haupt   = \Saldofest\Sync\Leitungsbild::haupt();
		$stand   = \Saldofest\Sync\Leitung::stand();
		$state   = \Saldofest\Sync\PushQueue::state();
		$details = null === $stand ? array() : $stand['details'];
		unset( $details['adresse'] ); // The address of a move belongs to the merchant, not to the diagnose file.
		return array(
			'hauptzustand'  => null === $haupt ? null : $haupt['zustand'],
			'katalog'       => null === $haupt ? null : ( \Saldofest\Sync\Leitungsbild::KATALOG[ $haupt['zustand'] ] ?? null ),
			'gespeichert'   => null === $stand ? null : array(
				'zustand'  => $stand['zustand'],
				'code'     => $stand['code'],
				'ursache'  => $stand['ursache'],
				'http'     => $stand['http'],
				'weg'      => $stand['weg'],
				'seit'     => gmdate( 'c', $stand['seit'] ),
				'zuletzt'  => gmdate( 'c', $stand['zuletzt'] ),
				'probe_am' => gmdate( 'c', $stand['probe_am'] ),
				'details'  => $details,
			),
			'erneuerung'    => \Saldofest\Sync\Leitung::erneuerung(),
			'warteschlange' => array(
				'anzahl'         => count( \Saldofest\Sync\PushQueue::queue() ),
				'grabsteine'     => count( \Saldofest\Sync\PushQueue::tombstones() ),
				'geparkt'        => count( \Saldofest\Sync\PushQueue::blocked() ),
				'fehlschlaege'   => $state['failures'],
				'erster_fehler'  => null === $state['first_failed_at'] ? null : gmdate( 'c', $state['first_failed_at'] ),
				'angehalten'     => $state['paused'],
				'perioden_offen' => count( \Saldofest\Sync\PushQueue::pending() ),
			),
		);
	}

	/**
	 * Per month: what the uploader heard from the service, how many parts,
	 * and the reason of a rejection (code, line).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function monatsstand(): array {
		$aus = array();
		foreach ( \Saldofest\Monatsstand\Hochlader::alle() as $period => $zustand ) {
			if ( ! is_array( $zustand ) ) {
				continue;
			}
			$grund                   = is_array( $zustand['grund'] ?? null ) ? $zustand['grund'] : array();
			$aus[ (string) $period ] = array(
				'zustand'  => (string) ( $zustand['zustand'] ?? '' ),
				'gesendet' => count( (array) ( $zustand['gesendet'] ?? array() ) ),
				'seit'     => (int) ( $zustand['seit'] ?? 0 ),
				'grund'    => array_intersect_key( $grund, array_flip( array( 'code', 'zeile', 'grund', 'http' ) ) ),
			);
		}
		return $aus;
	}

	/**
	 * Every scheduled hook, in seconds from now until its earliest event,
	 * whatever the event's arguments. Negative means overdue - a shop whose
	 * events are all hours in the past has no working WP-Cron.
	 *
	 * @return array<string, int|null>
	 */
	public static function cron_state(): array {
		$now = time();
		$out = array();
		foreach ( \Saldofest\Cron::HOOKS as $hook ) {
			$next         = \Saldofest\Cron::naechster( $hook );
			$out[ $hook ] = null === $next ? null : $next - $now;
		}
		return $out;
	}

	/**
	 * The diagnose and the report need the same right as the rest of the plugin.
	 */
	private static function require_capability(): void {
		if ( ! current_user_can( Plugin::CAPABILITY ) ) {
			Guard::deny( 'diagnose' );
		}
	}
}
