<?php
/**
 * Der Staffelstab im Plugin (Paket 2, Schritt 5.8b-1; Feinentwurf 5.8b, Fassung 3; DECISIONS [770]).
 *
 * Der Dienst gibt einen Wert aus - beim Verbinden und danach nur in der Antwort auf die stündliche Meldung -, und das
 * Plugin zeigt ihn mit jeder signierten Anfrage vor (`X-SF-Stab`). Zeigt eine Installation einen Wert, den der Dienst
 * schon ersetzt hat, sprechen zwei Fassungen derselben Datenbank: eine Kopie oder eine zurückgespielte Sicherung.
 *
 * Darum darf kein alter Lesestand den Wert liefern (Gegenlesung 5.8b, Fassung 2, B2): eine eigene Option ohne
 * `autoload`, vor jeder Anfrage frisch vom Schreiber gelesen, und geschrieben nur unter einem eigenen benannten Riegel.
 * Sie steht nicht in der Akte von `Installation` - die wird als Ganzes gelesen und zurückgeschrieben, und ein
 * gleichzeitiges Schreiben setzte den Stab zurück.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

defined( 'ABSPATH' ) || exit;

/**
 * Lesen, speichern und der Riegel des Staffelstabs.
 */
final class Stab {

	/** Die Option - ohne `autoload`, damit kein Zwischenspeicher aller Optionen einen alten Wert hält. */
	public const OPTION = 'saldofest_stab';

	/** Die Form auf dem Draht (`saas/lib/stab.ts`). */
	private const FORM = '/^\d{1,12}\.\d{10}\.[0-9a-f]{16}$/';

	/**
	 * Der aktuelle Wert - frisch vom Schreiber, nie aus einem Zwischenspeicher. `null`: noch keiner.
	 */
	public static function aktuell(): ?string {
		\Saldofest\Riegel::zum_schreiber();
		wp_cache_delete( self::OPTION, 'options' );
		$wert = get_option( self::OPTION, '' );
		return self::gueltig( $wert ) ? (string) $wert : null;
	}

	/**
	 * Ob ein Wert die Form eines Staffelstabs hat.
	 *
	 * @param mixed $wert Der Wert.
	 */
	public static function gueltig( $wert ): bool {
		return is_string( $wert ) && 1 === preg_match( self::FORM, $wert );
	}

	/**
	 * Einen neuen Wert speichern - nur unter dem Riegel aufrufen (`unter_riegel()`).
	 *
	 * @param mixed $wert Der Wert aus der Antwort des Dienstes.
	 * @return bool Ob er gespeichert wurde.
	 */
	public static function speichern( $wert ): bool {
		if ( ! self::gueltig( $wert ) ) {
			return false;
		}
		update_option( self::OPTION, $wert, false );
		return true;
	}

	/**
	 * Arbeit unter dem Riegel des Staffelstabs - ohne zu warten. Bekommt sie ihn nicht, meldet gerade eine andere Anfrage
	 * derselben Installation; dann tut diese nichts, und die andere bekommt den neuen Wert. Zwei Meldungen, die sich
	 * überholen, ließen sonst eine Installation einen ersetzten Wert speichern - und der Dienst meldete beim echten Shop
	 * eine Gabelung. Rest: Auf Galera gilt der Riegel je Knoten (Betriebshandbuch).
	 *
	 * @template T
	 * @param callable(): T $arbeit Was unter dem Riegel geschieht.
	 * @return T|null `null`, wenn der Riegel belegt war.
	 */
	public static function unter_riegel( callable $arbeit ) {
		global $wpdb;
		\Saldofest\Riegel::zum_schreiber();
		// Paket 3 ([821], LGP-5055-013, LGP-5154-005): mit der Datenbank im Namen, und auch die Antwort der SQLite-Nachbildung.
		$name = \Saldofest\Riegel::name( 'saldofest_stab_' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock, not a query result.
		if ( ! \Saldofest\Riegel::genommen( $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) ) ) {
			return null;
		}
		try {
			return $arbeit();
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- see above.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		}
	}

	/**
	 * Die Kopfzeile für eine signierte Anfrage - leer, solange es keinen Wert gibt.
	 *
	 * @return array<string, string>
	 */
	public static function kopf(): array {
		$wert = self::aktuell();
		return null === $wert ? array() : array( 'X-SF-Stab' => $wert );
	}
}
