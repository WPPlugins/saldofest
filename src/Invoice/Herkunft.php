<?php
/**
 * Woher eine Bestellung kommt - und ob sie deshalb keine automatische Rechnung bekommt (Paket 4, LGP-0230-016,
 * LGP-0418-015).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Typografie;

defined( 'ABSPATH' ) || exit;

/**
 * Der Ausloeser fragte nur „Modul an? Status passt? Schon eine Rechnung?“. Wer beim Umzug von einem anderen System
 * seine Altbestellungen einspielt (WP All Import, `POST /wc/v3/orders` mit `status: completed`), loeste fuer jede eine
 * neue Rechnung mit heutiger Nummer aus - und das Zustellnetz schickte sie den frueheren Kunden. Dasselbe fuer
 * Kassenbestellungen (die Kasse hat ihren Beleg gegeben) und Marktplatzbestellungen (der Marktplatz stellt aus).
 *
 * Die Gruende sind Merkmale, die WooCommerce selbst traegt: `created_via`, die Elternbestellung, das Datum der
 * Bestellung gegen den Tag, an dem die Rechnungsstellung eingeschaltet wurde. Ueber die Schnittstelle eingespielte
 * Bestellungen tragen das Datum des Einspielens und gleichen neuen Verkaeufen einer App - fuer sie entscheidet eine
 * Einstellung des Haendlers (`kanal()`). Von Hand bleibt jede Rechnung moeglich.
 */
final class Herkunft {

	/** Meta an der Bestellung: der Grund, aus dem keine automatische Rechnung kam - einmal vermerkt. */
	public const META = '_saldofest_invoice_herkunft';

	/** `created_via` der verbreiteten Kassen-Plugins (WooCommerce POS u. a.) - auch fuer die Pruefliste (G48). */
	public const KASSE = array( 'pos-rest-api', 'woocommerce-pos', 'pos' );

	/** Meta-Schluessel von Marktplatz-Importen (WP-Lister for Amazon u. a.) - auch fuer die Pruefliste (G48). */
	public const MARKTPLATZ_META = array( '_wpla_amazon_order_id' );

	/** `created_via` einer Bestellung, die die WooCommerce-Schnittstelle (REST-API) angelegt hat. */
	public const SCHNITTSTELLE = 'rest-api';

	/**
	 * Der Grund, aus dem diese Bestellung keine automatische Rechnung bekommt - oder null.
	 *
	 * @param \WC_Order $order      Die Bestellung.
	 * @param int       $aktiv_seit Zeitpunkt, seit dem die Rechnungsstellung eingeschaltet ist (0: unbekannt).
	 * @return string|null 'unterbestellung', 'kasse', 'marktplatz', 'schnittstelle', 'vor_einschalten', 'eingespielt' oder null.
	 */
	public static function grund( \WC_Order $order, int $aktiv_seit ): ?string {
		if ( 0 !== (int) $order->get_parent_id() ) {
			return 'unterbestellung';
		}
		$marktplatz = false;
		foreach ( self::MARKTPLATZ_META as $schluessel ) {
			if ( '' !== (string) $order->get_meta( $schluessel ) ) {
				$marktplatz = true;
			}
		}
		$kanal = self::kanal( (string) $order->get_created_via(), $marktplatz, InvoiceSettings::schnittstelle_ohne_rechnung() );
		if ( null !== $kanal ) {
			return $kanal;
		}
		$zeit = static fn( $datum ): ?int => null === $datum ? null : (int) $datum->getTimestamp();
		return self::bestandsgrund( $zeit( $order->get_date_paid() ), $zeit( $order->get_date_created() ), (int) $order->get_id(), $aktiv_seit, InvoiceSettings::bestand_bis() );
	}

	/**
	 * Aus welchem Kanal ausserhalb des Bestellvorgangs des Shops eine Bestellung kommt - rein; dieselbe Antwort fuer den
	 * Ausloeser der Rechnung und fuer die Pruefliste, die solche Bestellungen im Stapel nennt (G48).
	 *
	 * Fuer den Ausloeser zaehlt eine Bestellung aus der WooCommerce-Schnittstelle nur, wenn der Haendler es so eingestellt
	 * hat (`format.schnittstelle_ohne_rechnung`): Ueber die Schnittstelle legen auch ein eigenes Bestellprogramm oder ein
	 * angebundener Verkaufskanal neue Verkaeufe an, und WooCommerce fuehrt eingespielte Bestellungen dort mit dem Tag des
	 * Einspielens - kein Datum trennt sie. Die Pruefliste fragt mit `true`: Gebucht wird eine solche Bestellung in jedem
	 * Fall, und das soll sie nennen.
	 *
	 * @param string $created_via                 `created_via` der Bestellung.
	 * @param bool   $marktplatz_meta             Ob sie ein Merkmal eines Marktplatz-Imports traegt (`MARKTPLATZ_META`).
	 * @param bool   $schnittstelle_ohne_rechnung Die Einstellung - fuer die Pruefliste immer `true`.
	 * @return string|null 'kasse', 'marktplatz', 'schnittstelle' oder null.
	 */
	public static function kanal( string $created_via, bool $marktplatz_meta, bool $schnittstelle_ohne_rechnung ): ?string {
		$via = strtolower( trim( $created_via ) );
		if ( in_array( $via, self::KASSE, true ) ) {
			return 'kasse';
		}
		if ( $marktplatz_meta ) {
			return 'marktplatz';
		}
		return $schnittstelle_ohne_rechnung && self::SCHNITTSTELLE === $via ? 'schnittstelle' : null;
	}

	/**
	 * Gehoert die Bestellung zum Bestand von vor dem Einschalten? - rein (Neufunde der Plugin-Reise, LGP-7040-030 und
	 * LGP-7040-034).
	 *
	 * Hier stand zuerst nur die Anlage. Eine Vorkasse-Bestellung von gestern, die heute nach dem Einschalten bezahlt
	 * wird, ist aber keine Altbestellung - sie bekam keine Rechnung (LGP-7040-030). Danach entschied beim Ausloeser „bei
	 * Abschluss“ der Tag des Abschlusses, und damit bekam jede Altbestellung wieder eine Rechnung: WooCommerce schreibt
	 * beim Einspielen und beim spaeten Abschliessen „heute abgeschlossen“ (LGP-7040-034).
	 *
	 * Jetzt gilt:
	 *
	 * - Bezahlt vor dem Einschalten: Bestand. Die Rechnung hat das fruehere System geschrieben, auch wenn die Bestellung
	 *   erst heute abgeschlossen wird.
	 * - Angelegt vor dem Einschalten, aber nicht davor bezahlt: Lag sie beim Einschalten schon im Shop (`$bestand_bis`,
	 *   die hoechste Bestellnummer in diesem Augenblick), ist sie ein laufender Verkauf und bekommt ihre Rechnung. Kam
	 *   sie erst danach mit altem Datum in den Shop, ist sie eingespielt - WooCommerce stempelt einer abgeschlossen
	 *   eingespielten Bestellung ohne Zahlungstag „heute bezahlt“.
	 * - Sonst: keine Altbestellung.
	 *
	 * @param int|null $bezahlt     Zahlungstag (Unix-Sekunden).
	 * @param int|null $angelegt    Anlage.
	 * @param int      $bestellung  Kennung der Bestellung.
	 * @param int      $aktiv_seit  Zeitpunkt des Einschaltens (0: unbekannt).
	 * @param int|null $bestand_bis Hoechste Kennung beim Einschalten, 0 ohne Bestellung (null: unbekannt - dann gilt sie als laufend).
	 */
	public static function vor_einschalten( ?int $bezahlt, ?int $angelegt, int $bestellung, int $aktiv_seit, ?int $bestand_bis ): bool {
		return null !== self::bestandsgrund( $bezahlt, $angelegt, $bestellung, $aktiv_seit, $bestand_bis );
	}

	/**
	 * Warum die Bestellung zum Bestand gehoert - rein; dieselbe Regel wie `vor_einschalten()`, mit dem Grund, den die
	 * Notiz nennt (Durchsicht nach der Plugin-Reise, LGP-7040-034): Eine eingespielte Bestellung traegt den Zahlungstag
	 * des Einspielens, und „bezahlt, bevor …“ stand dann neben einem Zahlungstag danach.
	 *
	 * @param int|null $bezahlt     Zahlungstag (Unix-Sekunden).
	 * @param int|null $angelegt    Anlage.
	 * @param int      $bestellung  Kennung der Bestellung.
	 * @param int      $aktiv_seit  Zeitpunkt des Einschaltens (0: unbekannt).
	 * @param int|null $bestand_bis Hoechste Kennung beim Einschalten (null: unbekannt).
	 * @return string|null 'vor_einschalten' (davor bezahlt), 'eingespielt' (danach mit altem Datum in den Shop) oder null.
	 */
	public static function bestandsgrund( ?int $bezahlt, ?int $angelegt, int $bestellung, int $aktiv_seit, ?int $bestand_bis ): ?string {
		if ( $aktiv_seit <= 0 ) {
			return null;
		}
		if ( null !== $bezahlt && $bezahlt < $aktiv_seit ) {
			return 'vor_einschalten';
		}
		if ( null === $angelegt || $angelegt >= $aktiv_seit ) {
			return null;
		}
		return null !== $bestand_bis && $bestellung > $bestand_bis ? 'eingespielt' : null;
	}

	/**
	 * Den Grund einmal an der Bestellung vermerken - als Notiz, die der Haendler liest.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 * @param string    $grund Der Grund aus `grund()`.
	 */
	public static function vermerke( \WC_Order $order, string $grund ): void {
		if ( '' !== (string) $order->get_meta( self::META ) ) {
			return;
		}
		$order->update_meta_data( self::META, $grund );
		$order->add_order_note( Typografie::text( self::satz( $grund ) ) );
		$order->save();
	}

	/**
	 * Der Satz zum Grund.
	 *
	 * @param string $grund Der Grund aus `grund()`.
	 */
	public static function satz( string $grund ): string {
		switch ( $grund ) {
			case 'unterbestellung':
				$warum = __( 'Sie ist eine Unterbestellung eines Marktplatz-Plugins; die Rechnung gehört zur Hauptbestellung.', 'saldofest' );
				break;
			case 'kasse':
				$warum = __( 'Sie kommt aus einer Kasse, die ihren eigenen Beleg ausgibt.', 'saldofest' );
				break;
			case 'marktplatz':
				$warum = __( 'Sie kommt von einem Marktplatz, der selbst die Rechnung stellt.', 'saldofest' );
				break;
			case 'eingespielt':
				$warum = __( 'Sie trägt ein Datum von vor dem Einschalten der Rechnungsstellung, kam aber erst danach in den Shop – eine eingespielte alte Bestellung, die ihre Rechnung schon hat.', 'saldofest' );
				break;
			case 'schnittstelle':
				// Die Einstellung fuer eingespielte Altbestellungen.
				$warum = __( 'Sie wurde über die WooCommerce-Schnittstelle angelegt, und unter E-Rechnung · Rechnungsangaben ist eingestellt, dass solche Bestellungen keine Rechnung von selbst bekommen – etwa alte Bestellungen, die aus einem früheren Shop eingespielt werden.', 'saldofest' );
				break;
			default:
				$warum = __( 'Sie wurde bezahlt, bevor die Rechnungsstellung eingeschaltet war – etwa eine eingespielte alte Bestellung, die ihre Rechnung schon hat.', 'saldofest' );
		}
		return sprintf(
			/* translators: %s: reason */
			__( 'Saldofest: Für diese Bestellung wurde keine Rechnung automatisch ausgestellt. %s Braucht sie trotzdem eine, wählen Sie bei den Bestellaktionen „Rechnung ausstellen (Saldofest)“.', 'saldofest' ),
			$warum
		);
	}
}
