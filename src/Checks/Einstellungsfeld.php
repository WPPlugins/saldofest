<?php
/**
 * Der Name eines Einstellungsfeldes, wie der Händler es kennt (Paket 2, Schritt 5.3).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Checks;

use Saldofest\Export\CompanionSheet;

defined( 'ABSPATH' ) || exit;

/**
 * Aus dem Pfad, den die Saldofest-App bei einer Ablehnung nennt (`details.feld`), den Namen machen, unter dem der
 * Händler das Feld in den Einstellungen findet (LGP-0225-004, LGP-2002-002).
 *
 * Bis zum 12.10.2026 sagte die Ablehnung der Einstellungen „Kennung für den Support: invalid_settings“ und das
 * Verbinden „Aktualisieren Sie das Saldofest-Plugin“ - für eine leere Erlöszeile, die kein Update füllt. Der Dienst
 * nennt seither das Feld; der Satz gehört dem Plugin (Zustandsliste G3), und er nennt es so, wie es auf dem Bildschirm
 * heißt.
 *
 * Die Tafel wohnt bei den Feldregeln (`FieldRules`, `PipelineMessages`), nicht in `Sync` und nicht bei den
 * Bildschirmen: Sie spricht von Sachkonten - in `Sync` hieße „Konto“ das Saldofest-Konto (`KontoHeisstEinesTest`) -,
 * und sie ist kein Eingabefeld, das die Offenlegung in `Admin` sucht (`wire-fields-drift.test.ts`).
 */
final class Einstellungsfeld {

	/**
	 * Der Name des Feldes - oder null, wenn die Saldofest-App keines nannte.
	 *
	 * @param string|null               $pfad     `details.feld`, beim Verbinden mit `settings.` davor.
	 * @param array<string, mixed>|null $gesendet Was gesendet wurde - für den Steuersatz und den Namen der Zahlart.
	 */
	public static function name( ?string $pfad, ?array $gesendet = null ): ?string {
		if ( null === $pfad || '' === $pfad ) {
			return null;
		}
		$teile = explode( '.', str_starts_with( $pfad, 'settings.' ) ? substr( $pfad, 9 ) : $pfad );
		$kopf  = $teile[0];
		$index = isset( $teile[1] ) && ctype_digit( $teile[1] ) ? (int) $teile[1] : null;
		if ( 'revenue_accounts' === $kopf ) {
			$satz = null === $index ? null : ( $gesendet['revenue_accounts'][ $index ]['rate'] ?? null );
			// Paket 3 (LGP-5158-002, [829]): das Erloesschmaelerungskonto der Zeile, wie R28 es nennt.
			if ( 'refund_account' === ( $teile[2] ?? '' ) ) {
				return is_numeric( $satz )
					? sprintf( /* translators: %s: tax rate */ __( 'Erlösschmälerungskonto %s %%', 'saldofest' ), CompanionSheet::format_rate( (float) $satz ) )
					: __( 'Erlösschmälerungskonto', 'saldofest' );
			}
			return is_numeric( $satz )
				? sprintf( /* translators: %s: tax rate */ __( 'Erlöskonto %s %%', 'saldofest' ), CompanionSheet::format_rate( (float) $satz ) )
				: __( 'Erlöskonto', 'saldofest' );
		}
		if ( 'payment_accounts' === $kopf ) {
			$zeile = null === $index ? null : ( $gesendet['payment_accounts'][ $index ] ?? null );
			$name  = is_array( $zeile ) ? trim( (string) ( $zeile['title'] ?? $zeile['gateway_id'] ?? '' ) ) : '';
			return '' === $name
				? __( 'Konto einer Zahlart', 'saldofest' )
				: sprintf( /* translators: %s: name of the payment method */ __( 'Konto der Zahlart „%s“', 'saldofest' ), $name );
		}
		$namen = array(
			'skr'                                     => __( 'Kontenrahmen', 'saldofest' ),
			'accounts_skr'                            => __( 'Kontenrahmen der Kontenzuordnung', 'saldofest' ),
			'consultant_number'                       => __( 'Beraternummer', 'saldofest' ),
			'client_number'                           => __( 'Mandantennummer', 'saldofest' ),
			'account_length'                          => __( 'Sachkontenlänge', 'saldofest' ),
			'fiscal_year_start'                       => __( 'Wirtschaftsjahresbeginn', 'saldofest' ),
			'lock_flag'                               => __( 'Festschreibungs-Kennzeichen', 'saldofest' ),
			'zero_rate_eu_b2b_account'                => __( 'Konto für innergemeinschaftliche Lieferungen', 'saldofest' ),
			'zero_rate_export_account'                => __( 'Konto für steuerfreie Ausfuhren', 'saldofest' ),
			'zero_rate_domestic_account'              => __( 'Konto für den inländischen Nullsatz', 'saldofest' ),
			'oss_revenue_account'                     => __( 'OSS-Erlöskonto', 'saldofest' ),
			'zero_rate_eu_service_account'            => __( 'Konto für sonstige Leistungen an EU-Unternehmen', 'saldofest' ),
			'zero_rate_third_country_service_account' => __( 'Konto für sonstige Leistungen ins Drittland', 'saldofest' ),
			'oss_service_account'                     => __( 'OSS-Erlöskonto für elektronische Dienstleistungen', 'saldofest' ),
			'voucher_account'                         => __( 'Gutscheinkonto', 'saldofest' ),
			'foreign_tax_account'                     => __( 'Konto für ausländische Umsatzsteuer', 'saldofest' ),
			'transit_account'                         => __( 'Geldtransitkonto', 'saldofest' ),
			'fee_account'                             => __( 'Gebührenkonto', 'saldofest' ),
			'fee_bu_key'                              => __( 'Buchungsschlüssel der Gebühren', 'saldofest' ),
			'outgoing_images_upload'                  => __( 'Rechnungsbilder übertragen', 'saldofest' ),
			'small_business'                          => __( 'Kleinunternehmer nach § 19 UStG', 'saldofest' ),
			'small_business_since'                    => __( 'Kleinunternehmer seit', 'saldofest' ),
			'invoice_module_active'                   => __( 'Rechnungsstellung', 'saldofest' ),
			'shop_name'                               => __( 'Titel der Website (Einstellungen → Allgemein)', 'saldofest' ),
		);
		return $namen[ $kopf ] ?? sprintf( /* translators: %s: technical name of the field, like revenue_accounts.2.rate */ __( 'Angabe „%s“', 'saldofest' ), $pfad );
	}
}
