<?php
/**
 * Veraltet-Hinweise aus mitgeliefertem Fremdcode erreichen die Ausgabe nicht
 * (LGP-0326-003, 10.10.2026).
 *
 * Gemessen auf PHP 8.6.0 RC3: Die mitgelieferte FPDI ruft beim Einbetten der
 * Rechnung `spl_object_hash()`, und PHP 8.6 kündigt die Funktion ab. Auf einem
 * Server, der Fehlermeldungen anzeigt (`display_errors` - auf Shared Hosting
 * nicht selten), steht die Zeile „Deprecated: …“ dann in der Antwort, bevor die
 * PDF-Bytes kommen: Eine Rechnung, die der Händler herunterlädt, ist kaputt,
 * obwohl an ihr nichts falsch ist. Seit FPDI 2.6.9 (13.10.2026) steht dort
 * `spl_object_id()`; mitgeliefert ist seit dem 18.11.2026 die 2.6.10, und seit
 * dem 27.11.2026 ist 8.6 eine Spur der Prüfstrecke. Die Klammer bleibt für die
 * nächste Abkündigung in fremdem Code.
 *
 * Diese Klasse fängt während einer Arbeit genau die Veraltet-Hinweise ab
 * (E_DEPRECATED, E_USER_DEPRECATED), die in den mitgelieferten Bibliotheken
 * entstehen (`vendor-prefixed/`), und merkt sich den ersten. Alles andere -
 * Warnungen, Fehler, Ausnahmen und JEDER Hinweis aus Saldofests eigenem Code -
 * geht seinen gewöhnlichen Weg. Sobald eine Bibliothek den Aufruf ändert, ist
 * hier nichts mehr zu fangen; die Probe auf der neuesten PHP-Fassung zeigt es.
 *
 * Bis zum 10.10.2026 fing sie jeden Veraltet-Hinweis während der Arbeit, auch
 * die aus dem eigenen PDF-Code (Durchsicht Paket 1). Die PHP-Proben werden bei
 * einem Veraltet-Hinweis rot - nur nicht innerhalb dieser Klammer: Eine
 * Abkündigung im EIGENEN Code wäre auf einer neuen PHP-Fassung unsichtbar
 * geblieben, statt behoben zu werden.
 *
 * Rein und ohne WordPress, wie die beiden Erzeuger, die sie benutzen
 * (`Invoice\Cii\PdfRenderer` fuer die Rechnung, `Export\Companion` fuer das
 * Begleitblatt).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest;

defined( 'ABSPATH' ) || exit;

/**
 * Runs work with library deprecations kept out of the output.
 */
final class VendorNotices {

	/**
	 * The first deprecation caught in this request, for diagnosis.
	 *
	 * @var array{message: string, file: string, line: int}|null
	 */
	private static ?array $erste = null;

	/**
	 * Run the work; deprecations raised meanwhile do not reach the output.
	 *
	 * @template T
	 * @param callable(): T $work The work.
	 * @return T What the work returns.
	 */
	public static function shielded( callable $work ) {
		/*
		 * Every error type, not only the two deprecations: a handler registered
		 * for some types hands the OTHER types to PHP's standard handler, not to
		 * the handler before it - a warning in the PDF code would then bypass
		 * whatever the site had installed (seen in VendorNoticesTest). So this
		 * handler takes all and passes everything but the deprecations on.
		 */
		$vorher = null;
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- kein Fehlersuche-Code: haelt Veraltet-Hinweise fremder Bibliotheken fuer die Dauer einer PDF-Erzeugung aus der Ausgabe und reicht alles andere an den vorigen Behandler weiter (LGP-0326-003).
		$vorher = set_error_handler(
			static function ( int $art, string $text, string $datei = '', int $zeile = 0 ) use ( &$vorher ): bool {
				if ( ( E_DEPRECATED === $art || E_USER_DEPRECATED === $art ) && self::aus_fremdcode( $datei ) ) {
					if ( null === self::$erste ) {
						self::$erste = array(
							'message' => $text,
							'file'    => basename( $datei ),
							'line'    => $zeile,
						);
					}
					return true;
				}
				return is_callable( $vorher ) ? (bool) $vorher( $art, $text, $datei, $zeile ) : false;
			}
		);
		try {
			return $work();
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * The first deprecation caught in this request, or null.
	 *
	 * @return array{message: string, file: string, line: int}|null
	 */
	public static function first(): ?array {
		return self::$erste;
	}

	/** Forget what was caught (tests). */
	public static function reset(): void {
		self::$erste = null;
	}

	/**
	 * Was the notice raised inside the bundled libraries?
	 *
	 * They live under `vendor-prefixed/` in every build of the plugin - the ZIP,
	 * the development tree and the test runs alike.
	 *
	 * @param string $datei The file PHP names for the notice.
	 */
	private static function aus_fremdcode( string $datei ): bool {
		return str_contains( str_replace( '\\', '/', $datei ), '/vendor-prefixed/' );
	}
}
