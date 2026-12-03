<?php
/**
 * The XRechnung-specific rules (BR-DE-*) that Saldofest can actually
 * violate, checked before a number is drawn (Befund D-2).
 *
 * Why in PHP and not with the official Schematron: the compiled rule set the
 * library ships is XSLT 2.0 and needs Saxon; libxslt, the only XSLT engine a
 * WordPress host has, is 1.0. The build-time gate runs the official KoSIT
 * validator over every XRechnung fixture, so these hand-written rules are
 * proved against the real ones on every CI run.
 *
 * Pure and free of WordPress, so it can be tested directly.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice\Cii;

defined( 'ABSPATH' ) || exit;

/**
 * Findings in the shape RuntimeChecks uses: code, field, German message.
 */
final class XRechnungRules {

	/**
	 * Eine Skonto-Angabe nach BR-DE-18, wie sie die Pruefkonfiguration annimmt (Paket 4, LGP-2225-001).
	 */
	private const SKONTO_GRUPPE = '/#SKONTO#TAGE=[0-9]+#PROZENT=[0-9]+\.[0-9]{2}(?:#BASISBETRAG=-?[0-9]+\.[0-9]{2})?#/';

	/**
	 * Run every rule over the neutral invoice data.
	 *
	 * @param array<string, mixed> $data Neutral invoice data (CiiBuilder schema).
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function run( array $data ): array {
		return array_merge(
			self::check_buyer_reference( $data ),
			self::check_seller_contact( $data ),
			self::check_addresses( $data ),
			self::check_payment( $data )
		);
	}

	/**
	 * The subset of rules that is about the SHOP rather than about one
	 * order: seller contact data, IBAN, discount format. The activation
	 * assistant runs these over its sample so a merchant who switches
	 * XRechnung on learns about a missing telephone number before the first
	 * public buyer does (Befund D-8).
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function configuration_findings( array $data ): array {
		$findings = array();
		foreach ( array_merge( self::check_seller_contact( $data ), self::check_payment( $data ) ) as $finding ) {
			// Buyer-side gaps belong to the order, not to the configuration.
			if ( str_starts_with( $finding['field'], 'buyer.' ) ) {
				continue;
			}
			$findings[] = $finding;
		}
		return $findings;
	}

	/**
	 * BR-DE-15: the buyer reference (BT-10) is mandatory. For a public buyer
	 * it is the Leitweg-ID; in B2B any reference the buyer agreed on is
	 * allowed - which is what makes an XRechnung reachable outside public
	 * procurement at all.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_buyer_reference( array $data ): array {
		$reference = trim( (string) ( $data['buyer_reference'] ?? '' ) );
		if ( '' === $reference ) {
			// Paket 4 (LGP-0229-019): Eine Innenregel. Die XRechnung entsteht nur zu einer Bestellung mit Kaeuferreferenz
			// (`Issuer`), und eine leere Referenz wird schon in `OrderInvoiceData` zu null. Die Regel bleibt, damit ein
			// kuenftiger Weg ohne Referenz nicht still eine ungueltige Datei baut. Durchsicht Paket 4: Erscheint sie doch,
			// liest der Haendler sie an der Bestellung - auf Deutsch und mit dem einen Handgriff, der dann bleibt.
			return array(
				array(
					'code'    => 'xrechnung',
					'field'   => 'buyer_reference',
					'message' => self::innenfehler( 'BT-10, BR-DE-15' ),
				),
			);
		}
		// Only a value that IS shaped like a Leitweg-ID is checked against
		// the official check-digit procedure. Anything else is a perfectly
		// good B2B reference and must not be second-guessed.
		if ( LeitwegId::looks_like( $reference ) && ! LeitwegId::is_valid( $reference ) ) {
			return array(
				array(
					'code'    => 'xrechnung',
					'field'   => 'buyer_reference',
					'message' => sprintf(
						/* translators: %s: the entered Leitweg-ID */
						__( 'Die Leitweg-ID %s hat eine falsche Prüfziffer. Die Behörde würde die Rechnung zurückweisen. Bitte korrigieren Sie die Nummer in der Bestellung und stellen Sie die Rechnung danach erneut aus.', 'saldofest' ),
						$reference
					),
				),
			);
		}
		return array();
	}

	/**
	 * BR-DE-2/5/6/7: the seller contact group with name, telephone and e-mail,
	 * plus the buyer's electronic address (BT-49, mandatory in XRechnung 3.0.2 - as since 3.0).
	 *
	 * Paket 4 (LGP-1010-007): BR-DE-27 (Telefon mit mindestens drei Ziffern) und BR-DE-28 (E-Mail mit genau einem @) sind
	 * in der Pruefkonfiguration WARNUNGEN, keine Fehler - der Empfaenger nimmt die Rechnung an. Hier hielten sie sie an.
	 * Gesperrt wird, was die Regel sperrt: das fehlende Feld.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_seller_contact( array $data ): array {
		$seller   = (array) ( $data['seller'] ?? array() );
		$buyer    = (array) ( $data['buyer'] ?? array() );
		$findings = array();
		$add      = static function ( string $field, string $message ) use ( &$findings ): void {
			$findings[] = array(
				'code'    => 'xrechnung',
				'field'   => $field,
				'message' => $message,
			);
		};

		$email = trim( (string) ( $seller['email'] ?? '' ) );
		$phone = trim( (string) ( $seller['phone'] ?? '' ) );
		// Befund P-5-005: Diese vier Sätze sprachen vom „Aussteller" — dem
		// Wort der Norm. Gemeint ist der Händler, der sie liest, und seine
		// Felder heißen „Rechnungs-E-Mail-Adresse" und „Telefonnummer".
		if ( '' === $email ) {
			$add( 'issuer.email', __( 'Für eine XRechnung fehlt Ihre Rechnungs-E-Mail-Adresse.', 'saldofest' ) );
		}
		if ( '' === $phone ) {
			$add( 'issuer.phone', __( 'Für eine XRechnung fehlt Ihre Telefonnummer.', 'saldofest' ) );
		}

		$buyer_email = trim( (string) ( $buyer['email'] ?? '' ) );
		if ( '' === $buyer_email ) {
			$add( 'buyer.email', __( 'Eine XRechnung verlangt die elektronische Adresse des Empfängers. Die Bestellung enthält keine E-Mail-Adresse — ergänzen Sie sie dort.', 'saldofest' ) );
		}
		return $findings;
	}

	/**
	 * BR-DE-8/9 (buyer) and BR-DE-10/11 (deliver-to): city and post code.
	 *
	 * Paket 4 (LGP-0295-013): Hier standen die Regelnummern falsch zugeordnet (die zweite Gruppe galt als die des Kaeufers). Richtig ist:
	 * BR-DE-3/4 sind Ort und PLZ des Verkaeufers (die allgemeine Pruefung verlangt beide schon), BR-DE-8/9 die des
	 * Kaeufers, BR-DE-10/11 die der Lieferanschrift - und die fehlte ganz. Eine Lieferanschrift ohne Ort ging durch und
	 * fiel beim Empfaenger durch. Geprueft wird die Lieferanschrift, die `CiiBuilder::written_ship_to()` wirklich
	 * schreibt: Eine Anschrift, die nur ein Land traegt, laesst die XRechnung weg, statt an ihr anzuhalten.
	 *
	 * Paket 4 (LGP-1010-007): Die Strasse verlangt keine BR-DE-Regel. Ueber 250 € verlangt sie das Gesetz, und das meldet
	 * die allgemeine Pruefung - zwei Saetze fuer eine Luecke waren einer zu viel.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_addresses( array $data ): array {
		$buyer    = (array) ( $data['buyer'] ?? array() );
		$findings = array();
		foreach ( array(
			'postcode' => __( 'Für eine XRechnung fehlt die Postleitzahl der Rechnungsadresse des Kunden. Behörden verlangen sie; ohne sie wird die Rechnung zurückgewiesen. Ergänzen Sie sie in der Bestellung.', 'saldofest' ),
			'city'     => __( 'Für eine XRechnung fehlt der Ort der Rechnungsadresse des Kunden. Behörden verlangen die vollständige Anschrift; ohne ihn wird die Rechnung zurückgewiesen. Ergänzen Sie ihn in der Bestellung.', 'saldofest' ),
		) as $key => $message ) {
			if ( '' === trim( (string) ( $buyer[ $key ] ?? '' ) ) ) {
				$findings[] = array(
					'code'    => 'xrechnung',
					'field'   => "buyer.{$key}",
					'message' => $message,
				);
			}
		}
		$liefer = CiiBuilder::written_ship_to( $data, CiiBuilder::PROFILE_XRECHNUNG );
		if ( null !== $liefer ) {
			foreach ( array(
				'postcode' => __( 'Für eine XRechnung fehlt die Postleitzahl der Lieferadresse. Ergänzen Sie sie in der Bestellung; danach lässt sich die Rechnung ausstellen.', 'saldofest' ),
				'city'     => __( 'Für eine XRechnung fehlt der Ort der Lieferadresse. Ergänzen Sie ihn in der Bestellung; danach lässt sich die Rechnung ausstellen.', 'saldofest' ),
			) as $key => $message ) {
				if ( '' === trim( (string) ( $liefer[ $key ] ?? '' ) ) ) {
					$findings[] = array(
						'code'    => 'xrechnung',
						'field'   => "ship_to.{$key}",
						'message' => $message,
					);
				}
			}
		}
		return $findings;
	}

	/**
	 * BR-DE-1 (payment instructions present), BR-DE-23-a with BR-61 (a credit
	 * transfer needs the account, BT-84) and BR-DE-18 (the structured discount
	 * format).
	 *
	 * Paket 4 (LGP-0229-014): Fuer die IBAN stand hier eine Regelnummer, die von etwas anderem handelt.
	 *
	 * @param array<string, mixed> $data Neutral invoice data.
	 * @return array<int, array{code: string, field: string, message: string}>
	 */
	public static function check_payment( array $data ): array {
		$payment  = (array) ( $data['payment'] ?? array() );
		$means    = trim( (string) ( $payment['means_code'] ?? '' ) );
		$findings = array();
		$add      = static function ( string $field, string $message ) use ( &$findings ): void {
			$findings[] = array(
				'code'    => 'xrechnung',
				'field'   => $field,
				'message' => $message,
			);
		};

		if ( '' === $means ) {
			// Paket 4 (LGP-0229-019): eine Innenregel - `OrderInvoiceData::payment()` setzt immer 68, 58 oder 1.
			$add( 'payment.means_code', self::innenfehler( 'BT-81, BR-DE-1' ) );
		}
		if ( '58' === $means && '' === trim( (string) ( $payment['iban'] ?? '' ) ) ) {
			$add( 'issuer.iban', __( 'Bei Zahlung per Überweisung verlangt eine XRechnung Ihre IBAN. Tragen Sie sie in Ihren Rechnungsangaben nach.', 'saldofest' ) );
		}

		// Paket 4 (LGP-2225-001): Geprueft wird der Text, den `CiiBuilder` schreibt - mit jeder Skonto-Angabe in ihrer
		// eigenen Zeile und dem Umbruch danach. Das Einstellungsfeld ist einzeilig und kuerzt beim Speichern jeden
		// Umbruch weg; die Schreibweise, die die Meldung verlangte, liess sich dort nie speichern.
		$terms = self::skonto_text( (string) ( $payment['terms_text'] ?? '' ) );
		if ( ! self::skonto_format_is_valid( $terms ) ) {
			$add(
				'issuer.payment_terms_text',
				__( 'Ihre Zahlungsbedingung enthält eine Skonto-Angabe, die eine XRechnung nur in einer festen Schreibweise akzeptiert: #SKONTO#TAGE=14#PROZENT=2.00# – Tage als ganze Zahl, Prozent mit Punkt und zwei Nachkommastellen. Korrigieren Sie die Angabe in Ihren Rechnungsangaben.', 'saldofest' )
			);
		}
		return $findings;
	}

	/**
	 * Die Zahlungsbedingung in der Form, die BR-DE-18 verlangt (Paket 4, LGP-2225-001).
	 *
	 * Jede gueltige Skonto-Angabe steht in ihrer eigenen Zeile, nach dem uebrigen Text, und nach der letzten folgt ein
	 * Zeilenumbruch - so wie Referenzfall 23, den die Pruefkonfiguration angenommen hat. Ein Text ohne „#SKONTO#“ bleibt,
	 * wie er ist; eine Angabe, die die Schreibweise verfehlt, ebenfalls - dann meldet `skonto_format_is_valid()` sie.
	 * `CiiBuilder` schreibt genau diesen Text, und `check_payment()` prueft genau ihn: eine Regel, ein Ort.
	 *
	 * @param string $terms Zahlungsbedingung, wie gespeichert.
	 */
	public static function skonto_text( string $terms ): string {
		if ( ! str_contains( $terms, '#SKONTO#' ) || false === preg_match_all( self::SKONTO_GRUPPE, $terms, $gruppen ) || array() === $gruppen[0] ) {
			return $terms;
		}
		$rest = trim( (string) preg_replace( self::SKONTO_GRUPPE, '', $terms ) );
		if ( str_contains( $rest, '#SKONTO' ) ) {
			// Eine zweite Angabe verfehlt die Schreibweise - nichts umstellen, die Pruefung meldet sie.
			return $terms;
		}
		$zeilen = array_values( array_filter( array_map( 'trim', (array) preg_split( '/\r?\n/', $rest ) ), static fn( string $z ): bool => '' !== $z ) );
		return ( array() === $zeilen ? '' : implode( "\n", $zeilen ) . "\n" ) . implode( "\n", $gruppen[0] ) . "\n";
	}

	/**
	 * BR-DE-18, transcribed from the official rule rather than guessed at.
	 * The KoSIT configuration checks two things at once, and the second one
	 * is easy to miss - the gate caught exactly that:
	 *
	 *   1. every line of BT-20 that starts with "#" must END with
	 *      #SKONTO#TAGE=n#PROZENT=n.nn# and an optional #BASISBETRAG=n.nn#;
	 *   2. what follows the LAST "#...#" group must begin with a line break.
	 *
	 * With no such line the rule is vacuously satisfied - which is why an
	 * ordinary payment sentence passes.
	 *
	 * Source: validator-configuration-xrechnung 3.0.2 (v2026-08-31, XRechnung-Schematron 2.6.0) - the configuration
	 * `scripts/einvoice-validate.mjs` pins, common.sch, variable XR-SKONTO-REGEX:
	 * `(^|\r?\n)#(SKONTO)#TAGE=…#$` - the line STARTS with „#SKONTO“ (Paket 4, LGP-6010-006). „#FOO#SKONTO#TAGE=…#“
	 * passed this copy and failed the configuration.
	 *
	 * @param string $terms Payment terms text (BT-20).
	 */
	public static function skonto_format_is_valid( string $terms ): bool {
		$lines = preg_split( '/\r?\n/', $terms );
		if ( ! is_array( $lines ) ) {
			return false;
		}
		$structured = 0;
		foreach ( $lines as $line ) {
			$line = trim( (string) $line );
			if ( ! str_starts_with( $line, '#' ) ) {
				continue;
			}
			++$structured;
			if ( 1 !== preg_match( '/^#SKONTO#TAGE=[0-9]+#PROZENT=[0-9]+\\.[0-9]{2}(#BASISBETRAG=-?[0-9]+\\.[0-9]{2})?#$/', $line ) ) {
				return false;
			}
		}
		if ( 0 === $structured ) {
			return true;
		}
		// Everything after the last group has to start on a new line.
		$last = strrpos( $terms, '#' );
		return false !== $last && 1 === preg_match( '/^\s*\n/', substr( $terms, $last + 1 ) );
	}

	/**
	 * Der Satz einer Innenregel, die nie greifen duerfte - auf Deutsch, mit dem Handgriff, der dann bleibt (Durchsicht
	 * Paket 4, [836]). Hier stand ein englischer Satz an der Bestellung.
	 *
	 * @param string $regel Die verletzte Regel, z. B. „BT-10, BR-DE-15“.
	 */
	private static function innenfehler( string $regel ): string {
		return sprintf(
			/* translators: %s: the violated rule, e.g. "BT-10, BR-DE-15" */
			__( 'Saldofest hat eine XRechnung ohne eine Pflichtangabe gebaut (%s) und sie deshalb nicht ausgestellt. Das ist ein Fehler in Saldofest, nicht in Ihren Angaben. Senden Sie uns bitte die Diagnosedatei aus Hilfe & Diagnose.', 'saldofest' ),
			$regel
		);
	}
}
