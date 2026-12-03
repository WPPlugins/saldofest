<?php
/**
 * Closed months that have something to book and no batch yet - the question behind the month reminder and the marks
 * in the month selection of the export tab.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Export;

defined( 'ABSPATH' ) || exit;

/**
 * Which closed months still lack a batch.
 *
 * The reminder used to ask about one month only, the latest closed one. A merchant who skipped August and exported
 * September afterwards was never told about August again - not by the notice, not by the selection, not by the list of
 * earlier exports, which only lists runs that exist. This asks about every closed month since the first batch.
 *
 * Why from the first batch on: before it, which month the Kanzlei takes over first is an agreement with her (the
 * export tab says so), and a month before that start is not a gap. Until the first batch, only the latest closed
 * month is asked about, as before.
 *
 * What it costs: one query for the runs inside the selection window, one for the first month ever exported, and per
 * candidate month one answer kept in a transient (`Plugin::reminder_key()`), which a new batch of that month deletes.
 * "Something to book" is kept for a day, "nothing to book" for an hour: an order of the month that is paid a few days
 * late or a refund must bring the reminder back without anyone deleting anything, and an hour catches every way a
 * month changes - including imports that bypass the hooks of WooCommerce, which a hook on the order would miss.
 */
final class MonateOhneStapel {

	/**
	 * The closed months without a batch that have something to book - oldest first.
	 *
	 * @param string $nach Only months after this one (YYYY-MM): the month the merchant dismissed the reminder up to.
	 * @return array<int, string>
	 */
	public static function liste( string $nach = '' ): array {
		$monate = ExportService::selectable_months();
		$laeufe = ExportsRepo::neueste_laeufe_seit( (string) end( $monate ) );
		return self::aus(
			$monate,
			array_map( static fn( array $lauf ): string => (string) $lauf['period'], $laeufe ),
			ExportsRepo::erster_monat(),
			$nach,
			array( self::class, 'gemerkt' )
		);
	}

	/**
	 * Pure: which of the selectable months lack a batch and have something to book.
	 *
	 * @param array<int, string> $monate   `ExportService::selectable_months()`, newest first.
	 * @param array<int, string> $mit_lauf Months that have a run.
	 * @param string|null        $erster   The oldest month that ever got a run, or null before the first one.
	 * @param string             $nach     Only months after this one; '' for all.
	 * @param callable           $faellig  Whether a month has something to book: `fn( string $period ): bool`.
	 * @return array<int, string> YYYY-MM, oldest first.
	 */
	public static function aus( array $monate, array $mit_lauf, ?string $erster, string $nach, callable $faellig ): array {
		$kandidaten = null === $erster
			? array_slice( $monate, 0, 1 )
			: array_filter( $monate, static fn( string $monat ): bool => $monat >= $erster );
		$offen      = array();
		foreach ( $kandidaten as $monat ) {
			if ( in_array( $monat, $mit_lauf, true ) || ( '' !== $nach && $monat <= $nach ) ) {
				continue;
			}
			if ( (bool) $faellig( $monat ) ) {
				$offen[] = $monat;
			}
		}
		sort( $offen );
		return $offen;
	}

	/**
	 * Whether a month has something to book, kept per month - see the class comment for how long and why.
	 *
	 * @param string        $period YYYY-MM.
	 * @param callable|null $frage  The question when nothing is kept: `fn( string $period ): bool`; `faellig()` when
	 *                              omitted (a probe passes its own).
	 */
	public static function gemerkt( string $period, ?callable $frage = null ): bool {
		$key   = \Saldofest\Plugin::reminder_key( $period );
		$known = get_transient( $key );
		if ( false !== $known ) {
			return '1' === (string) $known;
		}
		$faellig = (bool) ( null === $frage ? self::faellig( $period ) : $frage( $period ) );
		set_transient( $key, $faellig ? '1' : '0', self::merkdauer( $faellig ) );
		return $faellig;
	}

	/**
	 * How long an answer is kept: a day for "something to book" (a batch of the month deletes it), an hour for
	 * "nothing to book" (a late payment or a refund shows up within it).
	 *
	 * @param bool $faellig The answer.
	 */
	public static function merkdauer( bool $faellig ): int {
		return $faellig ? DAY_IN_SECONDS : HOUR_IN_SECONDS;
	}

	/**
	 * Whether a month has something to book - the same question as the export button.
	 *
	 * @param string $period YYYY-MM.
	 */
	public static function faellig( string $period ): bool {
		return self::faellig_aus(
			\Saldofest\Monatsstand\Monatsstand::stehendes_e( $period ),
			static fn(): array => array(
				'bestellungen' => OrderSnapshots::bookable_count( $period ),
				'erstattungen' => OrderSnapshots::erstattungen_anzahl( $period ),
			)
		);
	}

	/**
	 * Pure: the computed month state when one stands - it counts what really books, so a month of free orders is
	 * empty -, otherwise the counts of orders AND refunds: a month with only refunds has something to book, or the
	 * refunded revenue stays in the books.
	 *
	 * @param array<string, mixed>|null $stand    Part E of the standing month state, or null.
	 * @param callable                  $zaehlung `fn(): array{bestellungen: int, erstattungen: int}`, asked only without a state.
	 */
	public static function faellig_aus( ?array $stand, callable $zaehlung ): bool {
		if ( null !== $stand && array_key_exists( 'leer', $stand ) ) {
			return ! (bool) $stand['leer'];
		}
		$zahlen = (array) $zaehlung();
		return ! ExportService::nothing_to_book( (int) ( $zahlen['bestellungen'] ?? 0 ), (int) ( $zahlen['erstattungen'] ?? 0 ) );
	}
}
