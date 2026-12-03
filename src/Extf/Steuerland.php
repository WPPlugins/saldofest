<?php
/**
 * Wessen Steuer ein Steuersatz ist - aus dem Steuersatz von WooCommerce gelesen (Paket 3, LGP-0205-001, DECISIONS [805]).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Extf;

defined( 'ABSPATH' ) || exit;

/**
 * Bis zum 16.10.2026 waren die Erlöskonten nur nach der Zahl des Satzes geschlüsselt. 19 % nach Zypern, 19 % in die
 * Slowakei (ermäßigt), 7 % nach Malta: Die Zahl fiel mit einem deutschen Satz zusammen, also gewann die eingetragene
 * deutsche Erlöszeile - eine OSS-Lieferung landete auf dem Inlandskonto und in der deutschen Voranmeldung, und kein
 * Handgriff in den Einstellungen änderte das (LGP-0205-001). Dieselbe Blindheit sperrte einen Shop mit britischer oder
 * Schweizer Steuer (LGP-0301-002) und ließ eine nach der Rechnungsanschrift berechnete österreichische Steuer auf einer
 * Lieferung nach Deutschland als Inlandsumsatz durch (LGP-0205-017).
 *
 * Dabei weiß WooCommerce, wessen Satz es ist: Jeder Steuersatz trägt ein Land, und die Steuerzeile einer Bestellung
 * hält es im Kürzel fest (`rate_code`, gebildet von `WC_Tax::get_rate_code()` aus Land, Provinz, Name und Priorität,
 * in Großbuchstaben mit Bindestrichen, leere Teile weggelassen). Ein Satz ohne Land gilt für alle - dann ist das
 * Steuerland unbekannt (''), und es bleibt bei der Zahl wie bisher.
 *
 * Rein bis auf nichts: Die Zeile aus der Steuertabelle liest `Export\OrderSnapshots`.
 */
final class Steuerland {

	/**
	 * Das Land eines Steuersatzes einer Bestellung - oder '' wenn es nicht sicher feststeht.
	 *
	 * Erst die Zeile der Steuertabelle, wenn es sie noch gibt UND sie noch dasselbe Kürzel ergäbe: Dann ist ihr Land
	 * sicher. Sonst das gespeicherte Kürzel selbst - sein erster Teil ist das Land, wenn er ein Land IST und das Kürzel
	 * mindestens drei Teile hat (Land, Name, Priorität). Ein Satz ohne Land hat nur Name und Priorität; ein Name, der
	 * zufällig wie ein Land beginnt („AT-MwSt“ ohne Land), ergäbe ebenfalls drei Teile - genau dafür wird zuerst die
	 * Tabelle gefragt.
	 *
	 * @param string                                                                  $gespeichert Das Kürzel an der Steuerzeile der Bestellung.
	 * @param array{country: string, state: string, name: string, priority: int}|null $zeile     Die Zeile der Steuertabelle zum Satz, null wenn es sie nicht mehr gibt.
	 * @param array<int, string>                                                      $laender     Die Länder, die WooCommerce kennt.
	 */
	public static function bestimmen( string $gespeichert, ?array $zeile, array $laender ): string {
		$kuerzel = strtoupper( trim( $gespeichert ) );
		// Ohne gespeichertes Kuerzel (eine von Hand oder von einem Plugin angelegte Steuerzeile, die nur die Kennung des
		// Satzes traegt) ist die Zeile der Tabelle die einzige Auskunft.
		if ( null !== $zeile && ( '' === $kuerzel || self::kuerzel( $zeile ) === $kuerzel ) ) {
			return strtoupper( trim( $zeile['country'] ) );
		}
		$teile = explode( '-', $kuerzel );
		if ( count( $teile ) >= 3 && 1 === preg_match( '/^[A-Z]{2}$/', $teile[0] ) && in_array( $teile[0], $laender, true ) ) {
			return $teile[0];
		}
		return '';
	}

	/**
	 * Das Kürzel, das WooCommerce aus einer Zeile der Steuertabelle bildet (`WC_Tax::get_rate_code()`, WooCommerce
	 * 8.2 bis 11.2 unverändert): Land, Provinz, Name (sonst „TAX“), Priorität - leere Teile fallen weg.
	 *
	 * @param array{country: string, state: string, name: string, priority: int} $zeile Die Zeile.
	 */
	public static function kuerzel( array $zeile ): string {
		$teile = array_filter(
			array(
				(string) $zeile['country'],
				(string) $zeile['state'],
				// WooCommerce fragt „wahr“, nicht „nicht leer“: Auch der Name „0“ wird zu TAX.
				'' !== (string) $zeile['name'] && '0' !== (string) $zeile['name'] ? (string) $zeile['name'] : 'TAX',
				(string) abs( (int) $zeile['priority'] ),
			),
			static fn( string $teil ): bool => '' !== $teil && '0' !== $teil
		);
		return strtoupper( implode( '-', $teile ) );
	}

	/**
	 * Ob ein Steuerland zu einem Steuergebiet passt: dasselbe Gebiet, oder das Land, zu dem das Gebiet gehört - ein
	 * britischer Satz an einer Anschrift in Nordirland, ein spanischer auf den Kanarischen Inseln.
	 *
	 * @param string $steuerland Land des Satzes (`bestimmen()`), nicht leer.
	 * @param string $gebiet     Steuergebiet der Lieferung (`EuCountries::destination()`).
	 */
	public static function gehoert_zu( string $steuerland, string $gebiet ): bool {
		if ( EuCountries::gebiet( $steuerland ) === $gebiet ) {
			return true;
		}
		foreach ( EuCountries::GEBIETE as $regel ) {
			if ( $regel['gebiet'] === $gebiet && $regel['land'] === $steuerland ) {
				return true;
			}
		}
		return false;
	}
}
