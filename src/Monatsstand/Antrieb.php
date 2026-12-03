<?php
/**
 * Der Monatsstand im Hintergrund (Paket 2, Bauplan 3.8).
 *
 * Der Monatsstand ist richtig, gleich wer ihn rechnet; die Antriebe entscheiden nur, wann er fertig ist. Zwei laufen
 * ueber WP-Cron und die Ereignisliste des Plugins (`Saldofest\Cron`), damit Aufraeumen und Ueberfaellig-Erkennung fuer
 * sie gelten wie fuer jedes andere Ereignis:
 *
 * - `saldofest_monatsstand_weiter` (Monat als Argument) rechnet so viele Schritte, wie das Budget einer Anfrage
 *   erlaubt (`Lauf::weiterrechnen()`), und plant sich neu, bis der Lauf fertig ist - hoechstens ein Ereignis je Monat.
 *   Geplant wird, wenn die Vorschau einen Monat im Budget nicht fertig bekommt, und vom Nachtbau.
 * - `saldofest_monatsstand_nacht` (taeglich, nachts) plant den zuletzt abgeschlossenen Monat, wenn sein Stand fehlt
 *   oder veraltet ist - am ersten Tag eines Monats ist der Vormonat dann fertig, bevor jemand den Export-Reiter
 *   oeffnet -, und jeden Monat, dessen Lauf rechnet und kein Ereignis mehr hat.
 *
 * Kein Finder bei jeder Anfrage (`Cron::heal_queues()`): Er kostete eine Datenbankabfrage auf jeder Seite des Shops.
 * Geht ein Ereignis verloren, holt der Nachtbau den Monat nach, und jeder Blick auf einen Monat rechnet ihn weiter.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

/**
 * Weiterrechnen und Nachtbau.
 */
final class Antrieb {

	/** Ein Monat rechnet weiter. */
	public const WEITER = 'saldofest_monatsstand_weiter';

	/** Der Nachtbau. */
	public const NACHT = 'saldofest_monatsstand_nacht';

	/**
	 * Die Haken anmelden.
	 */
	public static function register(): void {
		add_action( self::WEITER, array( self::class, 'weiter' ) );
		add_action( self::NACHT, array( self::class, 'nacht' ) );
	}

	/**
	 * Den Nachtbau planen, wenn er fehlt - um halb vier Ortszeit, wenn der Shop schlaeft (ueber
	 * `Plugin::ensure_schedules()` bei `init`, [584]).
	 */
	public static function ensure_scheduled(): void {
		if ( false !== wp_next_scheduled( self::NACHT ) ) {
			return;
		}
		$nacht = ( new \DateTimeImmutable( 'tomorrow', wp_timezone() ) )->setTime( 3, 30 );
		wp_schedule_event( $nacht->getTimestamp(), 'daily', self::NACHT );
	}

	/**
	 * Ein Ereignis fuer den Monat planen - wenn es keins gibt.
	 *
	 * @param string $period JJJJ-MM.
	 * @param int    $in     Sekunden bis dahin. Eine Minute, wenn eine Seite gerade selbst rechnet: Sie rechnet weiter,
	 *                       solange der Haendler zusieht, und das Ereignis uebernimmt erst, wenn er gegangen ist.
	 */
	public static function einplanen( string $period, int $in = MINUTE_IN_SECONDS ): void {
		if ( false !== wp_next_scheduled( self::WEITER, array( $period ) ) ) {
			return;
		}
		wp_schedule_single_event( time() + max( 0, $in ), self::WEITER, array( $period ) );
	}

	/**
	 * So viele Schritte, wie das Budget dieser Anfrage erlaubt - und das naechste Ereignis, solange der Lauf rechnet.
	 *
	 * @param string $period JJJJ-MM.
	 */
	public static function weiter( string $period ): void {
		if ( ! in_array( $period, \Saldofest\Export\ExportService::selectable_months(), true ) ) {
			return; // Ein Monat, den der Reiter nicht mehr anbietet, braucht keinen Stand.
		}
		try {
			$lauf_id = Monatsstand::lauf( $period );
			$reihe   = Lauf::weiterrechnen( $lauf_id );
		} catch ( \Throwable $fehler ) {
			// Nicht neu planen: Ein Fehler, der jede Minute wiederkehrt, waere Laerm. Der naechste Blick auf den Monat
			// oder der Nachtbau versuchen es wieder.
			\Saldofest\Log::warn(
				'monatsstand_antrieb',
				get_class( $fehler ) . ': ' . $fehler->getMessage(),
				array( 'period' => $period )
			);
			return;
		}
		if ( true === $reihe['fertig'] ) {
			Monatsstand::aufraeumen( $period, $lauf_id );
			// Paket 3 ([821], LGP-0222-006): Ein neuer Stand kann einen exportierten Monat als geaendert zeigen - oder nicht mehr.
			\Saldofest\Export\GeaenderteMonate::vergessen();
			// Schritt 5.6 ([767]): Ein fertiger Monat, den der Dienst abschliesst, geht hinaus.
			Hochlader::nach_lauf( $period );
			return;
		}
		self::einplanen( $period, 0 );
	}

	/**
	 * Der Nachtbau: der zuletzt abgeschlossene Monat, wenn sein Stand fehlt oder veraltet ist, und jeder Monat, dessen
	 * Lauf rechnet und kein Ereignis mehr hat.
	 */
	public static function nacht(): void {
		$monate  = self::rechnende_monate();
		$letzter = \Saldofest\Export\ExportService::selectable_months()[0];
		if ( ! Monatsstand::steht( $letzter ) ) {
			$monate[] = $letzter;
		}
		foreach ( array_unique( $monate ) as $period ) {
			self::einplanen( (string) $period, 0 );
		}
		// Paket 3 ([821], LGP-0222-006): und die exportierten Monate, deren Stand veraltet ist - damit die Frage „seit dem
		// Export geaendert?“ morgen eine Antwort hat, auch wenn niemand den Monat ansieht (`GeaenderteMonate::liste()` plant
		// sie ein; ohne Konto).
		\Saldofest\Export\GeaenderteMonate::vergessen();
		\Saldofest\Export\GeaenderteMonate::liste();
		// Schritt 5.6 ([767]): und jeder Monat, den der Dienst abschliesst, dessen Stand er noch nicht hat.
		Hochlader::nachts();
	}

	/**
	 * Die Monate, deren neuester Lauf noch rechnet.
	 *
	 * @return array<int, string>
	 */
	public static function rechnende_monate(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- eigene Arbeitstabelle, einmal je Nacht.
		$monate = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT period FROM %i WHERE phase NOT IN ('F', 'X')", Tabellen::name( Tabellen::LAUF ) ) );
		return array_values( array_map( 'strval', is_array( $monate ) ? $monate : array() ) );
	}
}
