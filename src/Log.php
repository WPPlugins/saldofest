<?php
/**
 * Plugin event log (Blaupause 4.3, 9.5).
 *
 * Every event carries a stable code, a developer message and a small context.
 * The context holds pseudonymous identifiers only - order and invoice numbers,
 * the numeric id of the logged-in user, a month - never names, postal
 * addresses or e-mail addresses. Surfaces that show events (the event log
 * under "Hilfe & Diagnose" and the diagnose file) never print the message or
 * the raw context; `LogText` turns the code into a sentence and shows only
 * the context keys on its allow list.
 *
 * The table is bounded twice: by class and by age. Notes (`info`) and
 * problems (`warn`, `error`) each keep their newest `MAX_ROWS_PER_CLASS`
 * rows, so a busy day of routine notes can never push a warning out of the
 * log; and no row is kept longer than `RETENTION_DAYS`.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Structured logging into the saldofest_log table. Every error path of the
 * plugin records an event here; nothing is caught silently (Verbote 11.5).
 */
final class Log {

	/**
	 * Rows kept per class (notes, problems).
	 */
	public const MAX_ROWS_PER_CLASS = 500;

	/**
	 * Oldest row kept, in days.
	 */
	public const RETENTION_DAYS = 365;

	/**
	 * Record an info event.
	 *
	 * @param string               $code    Stable event code; LogText turns it into the sentence a merchant reads.
	 * @param string               $message Developer detail. Never rendered.
	 * @param array<string, mixed> $context Extra data: pseudonymous identifiers only, no names or addresses.
	 */
	public static function info( string $code, string $message, array $context = array() ): void {
		self::write( 'info', $code, $message, $context );
	}

	/**
	 * Record a warning event.
	 *
	 * @param string               $code    Stable event code; LogText turns it into the sentence a merchant reads.
	 * @param string               $message Developer detail. Never rendered.
	 * @param array<string, mixed> $context Extra data: pseudonymous identifiers only, no names or addresses.
	 */
	public static function warn( string $code, string $message, array $context = array() ): void {
		self::write( 'warn', $code, $message, $context );
	}

	/**
	 * Record an error event.
	 *
	 * @param string               $code    Stable event code; LogText turns it into the sentence a merchant reads.
	 * @param string               $message Developer detail. Never rendered.
	 * @param array<string, mixed> $context Extra data: pseudonymous identifiers only, no names or addresses.
	 */
	public static function error( string $code, string $message, array $context = array() ): void {
		self::write( 'error', $code, $message, $context );
	}

	/**
	 * Latest events, newest first.
	 *
	 * Each row carries `text`, the German sentence LogText derives from the
	 * code, and not the developer message: the message is English and may
	 * interpolate an order number, and both surfaces that show these rows
	 * promise not to show order numbers.
	 *
	 * @param int                $limit  Maximum number of rows.
	 * @param array<int, string> $levels Only these levels (info, warn, error); empty for all.
	 * @return array<int, array<string, mixed>>
	 */
	public static function latest( int $limit = 20, array $levels = array() ): array {
		global $wpdb;
		$table  = $wpdb->prefix . 'saldofest_log';
		$levels = array_values( array_intersect( array( 'info', 'warn', 'error' ), $levels ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own plugin table; the level list is a fixed allow list.
		if ( array() === $levels ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare( 'SELECT ts, level, code, context_json FROM %i ORDER BY id DESC LIMIT %d', $table, $limit ),
				ARRAY_A
			);
		} else {
			$platzhalter = implode( ', ', array_fill( 0, count( $levels ), '%s' ) );
			$rows        = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ts, level, code, context_json FROM %i WHERE level IN ({$platzhalter}) ORDER BY id DESC LIMIT %d",
					$table,
					...array_merge( $levels, array( $limit ) )
				),
				ARRAY_A
			);
		}
		// phpcs:enable
		if ( ! is_array( $rows ) ) {
			return array();
		}
		foreach ( $rows as &$row ) {
			$context     = json_decode( (string) ( $row['context_json'] ?? '' ), true );
			$row['text'] = LogText::sentence(
				(string) ( $row['code'] ?? '' ),
				is_array( $context ) ? $context : array()
			);
		}
		unset( $row );
		return $rows;
	}

	/**
	 * Errors recorded since a point in time, counted in the database.
	 *
	 * Counting over the newest N rows of all levels would miss errors as soon
	 * as enough notes follow them; the question is about a time span, so the
	 * time span is the filter.
	 *
	 * @param int $seit Unix time; only errors at or after it count.
	 * @return array{anzahl: int, letzter: string} Count and newest timestamp (GMT, `Y-m-d H:i:s`), '' when none.
	 */
	public static function fehler_seit( int $seit ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'saldofest_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own plugin table.
		$row    = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS anzahl, MAX(ts) AS letzter FROM %i WHERE level = 'error' AND ts >= %s", // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder
				$table,
				gmdate( 'Y-m-d H:i:s', $seit )
			),
			ARRAY_A
		);
		$anzahl = is_array( $row ) ? (int) ( $row['anzahl'] ?? 0 ) : 0;
		return array(
			'anzahl'  => $anzahl,
			'letzter' => $anzahl > 0 ? (string) ( $row['letzter'] ?? '' ) : '',
		);
	}

	/**
	 * The class a level belongs to for the per-class bound.
	 *
	 * @param string $level info|warn|error.
	 * @return string `hinweis` for notes, `problem` for warnings and errors.
	 */
	public static function klasse( string $level ): string {
		return 'info' === $level ? 'hinweis' : 'problem';
	}

	/**
	 * How many of the oldest rows of one class must go.
	 *
	 * @param int $anzahl Rows of the class, after the insert.
	 */
	public static function ueberhang( int $anzahl ): int {
		return max( 0, $anzahl - self::MAX_ROWS_PER_CLASS );
	}

	/**
	 * Insert one event and keep both bounds.
	 *
	 * @param string               $level   info|warn|error.
	 * @param string               $code    Stable event code.
	 * @param string               $message Developer detail. Never rendered.
	 * @param array<string, mixed> $context Extra data.
	 */
	private static function write( string $level, string $code, string $message, array $context ): void {
		global $wpdb;
		// Who did it: an event that comes from a logged-in request carries the
		// numeric user id - a number, never a name. Background runs have none.
		if ( ! array_key_exists( 'user', $context ) && function_exists( 'get_current_user_id' ) ) {
			$benutzer = (int) get_current_user_id();
			if ( $benutzer > 0 ) {
				$context['user'] = $benutzer;
			}
		}
		$table = $wpdb->prefix . 'saldofest_log';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- own plugin table.
		$wpdb->insert(
			$table,
			array(
				'ts'           => gmdate( 'Y-m-d H:i:s' ),
				'level'        => $level,
				'code'         => $code,
				'message'      => $message,
				'context_json' => array() === $context ? null : wp_json_encode( $context ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnsupportedIdentifierPlaceholder -- own plugin table, bounded maintenance queries.
		// Each class has its own fixed statements: the official Plugin Check cannot read a condition held in a variable as safe.
		$hinweis = 'hinweis' === self::klasse( $level );
		$anzahl  = $hinweis
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE level = 'info'", $table ) )
			: $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE level <> 'info'", $table ) );
		$ueber   = self::ueberhang( (int) $anzahl );
		if ( $ueber > 0 && $hinweis ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE level = 'info' ORDER BY id ASC LIMIT %d", $table, $ueber ) );
		} elseif ( $ueber > 0 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE level <> 'info' ORDER BY id ASC LIMIT %d", $table, $ueber ) );
		}
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE ts < %s',
				$table,
				gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * 86400 )
			)
		);
		// phpcs:enable
	}
}
