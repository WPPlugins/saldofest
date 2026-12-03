<?php
/**
 * Short-lived draft of a rejected form submission (Befund I-1).
 *
 * Every admin-post handler of this plugin validates and then redirects, so
 * the form is rebuilt by a fresh GET request. Until now that request rebuilt
 * the form from the STORED settings - which meant a single typo in one of
 * twenty fields discarded the other nineteen.
 *
 * The submitted values therefore have to survive the redirect. They do NOT
 * travel in the query string: the invoice assistant carries company name,
 * address, tax number and IBAN, and a redirect URL ends up in the browser
 * history, in referrer headers and in the web server's access log. A
 * user-scoped transient keeps them server-side instead - the same mechanism
 * InvoiceActions already uses for the sample invoice.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Stores one rejected submission per form and user, for one redirect.
 */
final class FormState {

	/**
	 * Long enough to survive the redirect and a slow page load, short enough
	 * that a forgotten draft cannot resurface in a later session.
	 */
	private const TTL = 15 * MINUTE_IN_SECONDS;

	/**
	 * Keep the submitted values and the per-field messages for the next
	 * render of this form.
	 *
	 * Paket 3 (LGP-0228-001): Ein Entwurf merkt sich den Stand, zu dem seine
	 * Konten gehoeren - Kontenrahmen und Sachkontenlaenge (`$stand`, siehe
	 * `WizardActions::stand_der_konten()`). Bis zum 16.10.2026 trug er ihn
	 * nicht: Ein abgewiesener Schritt 3 lag 15 Minuten, der Haendler wechselte
	 * in Schritt 2 auf SKR04, und Schritt 3 zeigte und speicherte danach die
	 * SKR03-Konten des Entwurfs unter dem neuen Stempel. R9 vergleicht den
	 * Stempel und schwieg.
	 *
	 * @param string                $form   Form id, e.g. 'wizard-3' or 'settings'.
	 * @param array<string, mixed>  $values Submitted values, already sanitized.
	 * @param array<string, string> $errors Field key => German message.
	 * @param string                $stand  Stand der Konten, zu dem die Werte gehoeren; leer = keiner.
	 */
	public static function remember( string $form, array $values, array $errors, string $stand = '' ): void {
		set_transient(
			self::key( $form ),
			array(
				'values' => $values,
				'errors' => $errors,
				'stand'  => $stand,
			),
			self::TTL
		);
	}

	/**
	 * Read the draft. It stays until the form is saved, or until the TTL.
	 *
	 * BEFUND B-C2 (Gang 2): HIER STAND `delete_transient()`, mit der
	 * Begruendung „a draft belongs to exactly one render". Das galt fuer genau
	 * einen Weg - und der haeufigste ist ein anderer: `sf_invalid=1` bleibt in
	 * der Adresszeile stehen, und wer auf einer Fehlerseite F5 drueckt (die
	 * natuerlichste Geste der Welt, wenn eine Seite falsch aussieht), las
	 * danach „Ihre Eingaben konnten nicht wiederhergestellt werden (die
	 * Sitzung war zu lange offen)." Die Sitzung war zwei Sekunden offen, und
	 * die Eingaben waren trotzdem weg.
	 *
	 * Vor einem Wiederauftauchen in einer spaeteren Sitzung schuetzt die
	 * Frist (15 Minuten) genauso gut wie das Loeschen beim Lesen - und
	 * `forget()` raeumt ihn weg, sobald dasselbe Formular erfolgreich
	 * gespeichert wurde. Damit ueberlebt der Entwurf genau das, was er
	 * ueberleben soll: ein Neuladen und ein Zurueckblaettern.
	 *
	 * @param string $form Form id used in remember().
	 * @return array{values: array<string, mixed>, errors: array<string, string>, stand: string}|null
	 */
	public static function take( string $form ): ?array {
		$stored = get_transient( self::key( $form ) );
		if ( ! is_array( $stored ) || ! isset( $stored['values'], $stored['errors'] ) ) {
			return null;
		}
		return array(
			'values' => (array) $stored['values'],
			'errors' => array_map( 'strval', (array) $stored['errors'] ),
			'stand'  => (string) ( $stored['stand'] ?? '' ),
		);
	}

	/**
	 * Throw the draft away - after the same form has been saved without a
	 * finding. Then, and only then, is it stale.
	 *
	 * @param string $form Form id used in remember().
	 */
	public static function forget( string $form ): void {
		delete_transient( self::key( $form ) );
	}

	/**
	 * The draft of a form, or an empty one - so callers can render without
	 * branching. `restored` tells the page whether values came back at all:
	 * an expired or evicted transient must be admitted, never faked.
	 *
	 * Paket 3 (LGP-0228-001): Gehoert der Entwurf zu einem anderen Stand der
	 * Konten als dem, den die Seite jetzt zeigt, ist er Geschichte - seine
	 * Kontonummern gehoeren zu einem anderen Kontenrahmen oder einer anderen
	 * Laenge. Er wird verworfen, und `veraltet` sagt der Seite, dass sie es
	 * sagen muss. Ein Entwurf ohne Stand (vor dieser Fassung geschrieben)
	 * gilt wie bisher. `alter_stand` nennt dann den Stand des verworfenen
	 * Entwurfs, damit die Seite sagen kann, WAS sich geaendert hat: Die
	 * Einstellungsseite traegt zum Stand der Konten auch den ihrer Werte.
	 *
	 * @param string $form  Form id used in remember().
	 * @param string $stand Stand, den die Seite zeigt; leer = nicht vergleichen.
	 * @return array{values: array<string, mixed>, errors: array<string, string>, restored: bool, veraltet: bool, alter_stand: string}
	 */
	public static function draft( string $form, string $stand = '' ): array {
		$taken = self::take( $form );
		$leer  = array(
			'values'      => array(),
			'errors'      => array(),
			'restored'    => false,
			'veraltet'    => false,
			'alter_stand' => '',
		);
		if ( null === $taken ) {
			return $leer;
		}
		if ( '' !== $stand && '' !== $taken['stand'] && $stand !== $taken['stand'] ) {
			self::forget( $form );
			$leer['veraltet']    = true;
			$leer['alter_stand'] = $taken['stand'];
			return $leer;
		}
		return array(
			'values'      => $taken['values'],
			'errors'      => $taken['errors'],
			'restored'    => true,
			'veraltet'    => false,
			'alter_stand' => '',
		);
	}

	/**
	 * Transient key: per form and per user, because two administrators may
	 * edit the same settings at the same time.
	 *
	 * @param string $form Form id.
	 */
	private static function key( string $form ): string {
		return 'saldofest_draft_' . md5( $form . '|' . get_current_user_id() );
	}
}
