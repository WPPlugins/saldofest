<?php
/**
 * Detection of foreign invoicing plugins (Blaupause 5.9.7).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Invoice;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Checks active plugins against the bundled data list. Asked by the
 * invoice assistant and the settings, after every plugin activation and
 * once a day; a plugin appearing while Saldofest issues invoices raises
 * the yellow finding G7.
 *
 * Paket 4 (LGP-0231-009): Hier stand, die Erkennung laufe bei der Aktivierung und taeglich. Bei der
 * Aktivierung von Saldofest lief keine Erkennung; sie lief, wenn der Assistent
 * oder die Einstellungen geoeffnet wurden, und im Tageslauf. Seit Paket 4
 * laeuft sie zusaetzlich, sobald irgendein Plugin aktiviert wird.
 *
 * Paket 4 (LGP-5055-006): Hier stand ausserdem „it blocks nothing". Ein
 * erkanntes Plugin, das seine eigene Rechnung an die Kundenmails haengt oder
 * schon eine Rechnungsnummer an die Bestellung geschrieben hat, haelt jetzt
 * Saldofests Rechnung fuer diese Bestellung an (F-E05, `fremde_rechnung()`) -
 * sonst bekaeme die Kundschaft zwei Rechnungen mit zwei Nummern.
 *
 * Im Fehlerkatalog ist das F-E05. Der Kode stand bis zum 11.09.2026
 * nirgends im Baum: Wer im Katalog nachschlug, was bei einem fremden
 * Rechnungs-Plugin geschieht, fand die Zeile - und von dort aus keinen Weg
 * hierher, weil diese Reaktion nur ihren eigenen Namen G7 trug (Befund M32).
 */
final class ConflictDetection {

	private const CRON_HOOK = 'saldofest_daily_conflict_check';

	/** C6-16: gesetzt, solange die mitgelieferte Liste nicht lesbar ist. */
	private const OPTION_UNAVAILABLE = 'saldofest_invoice_conflict_unavailable';

	/**
	 * Der Filter, ueber den ein Shop ein fehlendes Rechnungs-Plugin meldet (Paket 4, LGP-6007-021).
	 *
	 * Die Liste liegt im Plugin-Ordner; eine Ergaenzung kommt mit der naechsten Fassung. Bis dahin traegt eine Agentur
	 * einen Eintrag in derselben Form wie die Datendatei nach - und die Plugin-Reise meldet ihre Attrappe auf demselben
	 * Weg an, statt unter dem Namen eines echten Plugins aufzutreten (LGP-5055-017).
	 */
	public const FILTER = 'saldofest_rechnungs_plugins';

	/**
	 * Die gelesene Liste, je Anfrage einmal (Paket 4): `fremde_rechnung()` laeuft im Statushaken der Kasse.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private static ?array $eintraege = null;

	/**
	 * Hook the daily check - and the moment a plugin is switched on.
	 */
	public static function register(): void {
		add_action( self::CRON_HOOK, array( self::class, 'daily_check' ) );
		// Paket 4 (LGP-5055-008): Bis hierher erneuerte nur der Tageslauf den Befund G7; mit abgeschaltetem WP-Cron
		// nie. Ein gerade aktiviertes Rechnungs-Plugin meldet sich jetzt sofort. Das Gegenstueck - ein entferntes
		// Plugin - fragt `g7_findings()` beim Lesen selbst.
		add_action( 'activated_plugin', array( self::class, 'daily_check' ) );
	}

	/**
	 * Ensure the daily recurrence exists - at `init`, via
	 * `Plugin::ensure_schedules()` ([584], O-4-017).
	 */
	public static function ensure_scheduled(): void {
		if ( false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Die Gegenrichtung (Befund P-10-006).
	 *
	 * `daily_check()` steigt ohne Rechnungsmodul sofort wieder aus - die
	 * Bedingung war also laengst bekannt, nur nicht dem Planer. Ein Shop mit
	 * abgeschaltetem Modul plant den Lauf jetzt gar nicht erst.
	 */
	public static function unschedule(): void {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( false !== $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * The bundled detection list: Kennung => display name.
	 *
	 * Befund C6-16: this read the file without asking whether it was there.
	 * A missing or broken `data/invoice-plugins.json` - a build that forgot
	 * the directory, a half-unpacked ZIP - produced an EMPTY list, and an
	 * empty list means "no conflict": `detect()` found nothing, the daily
	 * check overwrote the stored G7 finding with nothing, and the plugin
	 * reported "kein Konflikt" for good. A check whose foundation is gone
	 * must not answer with the all-clear.
	 *
	 * @return array<string, string>
	 * @throws \RuntimeException When the bundled list is missing or unusable.
	 */
	public static function known_plugins(): array {
		$namen = array();
		foreach ( self::eintraege() as $kennung => $eintrag ) {
			$namen[ $kennung ] = (string) $eintrag['name'];
		}
		return $namen;
	}

	/**
	 * Die Eintraege der Liste mit allen Merkmalen, Kennung => Eintrag (Paket 4, LGP-0425-007, LGP-0231-008).
	 *
	 * Bis Paket 4 war ein Eintrag ein Verzeichnisname und sonst nichts. Erkannt wurde damit nur, was genau unter diesem
	 * Namen entpackt war - die Bezahlfassung von YITH in ihrem eigenen Verzeichnis, ein ZIP „…-main“ von GitHub und jedes
	 * Plugin, das schlicht fehlte, blieben unsichtbar, und der Shop bekam zwei Nummernkreise.
	 *
	 * @return array<string, array{name: string, verzeichnisse: array<int, string>, klassen: array<int, string>, konstanten: array<int, string>, option: array{name: string, soll: string}|null, nummer_meta: array<int, array{meta: string, teil: string|null}>, anhang: array{option: string, schluessel: string, aktiv: string}|null}>
	 * @throws \RuntimeException When the bundled list is missing or unusable.
	 */
	private static function eintraege(): array {
		if ( null === self::$eintraege ) {
			$liste = self::known_plugins_at( SALDOFEST_DIR );
			// Ein Shop meldet ein fehlendes Plugin in derselben Form an (LGP-6007-021).
			$extra = function_exists( 'apply_filters' ) ? apply_filters( self::FILTER, array() ) : array(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- self::FILTER is `saldofest_rechnungs_plugins`.
			foreach ( is_array( $extra ) ? $extra : array() as $kennung => $roh ) {
				$eintrag = self::normalisiere( (string) $kennung, $roh );
				if ( null !== $eintrag && ! isset( $liste[ (string) $kennung ] ) ) {
					$liste[ (string) $kennung ] = $eintrag;
				}
			}
			self::$eintraege = $liste;
		}
		return self::$eintraege;
	}

	/**
	 * The same list with all its features, read from a given installation directory - without the filter.
	 *
	 * The directory is a parameter so the failure paths are reachable in a
	 * test - SALDOFEST_DIR is a constant, and a constant cannot be missing.
	 *
	 * @param string $root Installation directory.
	 * @return array<string, array<string, mixed>> Kennung => Eintrag.
	 * @throws \RuntimeException When the bundled list is missing or unusable.
	 */
	public static function known_plugins_at( string $root ): array {
		$file = $root . '/data/invoice-plugins.json';
		if ( ! is_readable( $file ) ) {
			throw new \RuntimeException( 'invoice-plugins.json is missing from this installation' );
		}
		$raw = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled data file.
		if ( false === $raw ) {
			throw new \RuntimeException( 'invoice-plugins.json could not be read' );
		}
		$list = json_decode( $raw, true );
		if ( ! is_array( $list ) || ! isset( $list['plugins'] ) || ! is_array( $list['plugins'] ) || array() === $list['plugins'] ) {
			throw new \RuntimeException( 'invoice-plugins.json holds no usable plugin list' );
		}
		$eintraege = array();
		foreach ( $list['plugins'] as $kennung => $roh ) {
			$eintrag = self::normalisiere( (string) $kennung, $roh );
			if ( null !== $eintrag ) {
				$eintraege[ (string) $kennung ] = $eintrag;
			}
		}
		if ( array() === $eintraege ) {
			throw new \RuntimeException( 'invoice-plugins.json holds no usable plugin list' );
		}
		return $eintraege;
	}

	/**
	 * Ein Eintrag in seiner vollen Form - oder null, wenn er keinen Namen traegt.
	 *
	 * Die alte Form (Verzeichnis => Name) bleibt lesbar: Sie ist ein Eintrag, dessen einziges Merkmal sein Verzeichnis ist.
	 *
	 * @param string $kennung Schluessel der Liste.
	 * @param mixed  $roh     Name oder Merkmalsliste.
	 * @return array<string, mixed>|null
	 */
	private static function normalisiere( string $kennung, $roh ): ?array {
		if ( '' === $kennung || str_contains( $kennung, '/' ) ) {
			return null;
		}
		if ( is_string( $roh ) ) {
			$roh = array( 'name' => $roh );
		}
		if ( ! is_array( $roh ) || '' === trim( (string) ( $roh['name'] ?? '' ) ) ) {
			return null;
		}
		$liste         = static function ( $wert ): array {
			return array_values( array_filter( array_map( 'strval', is_array( $wert ) ? $wert : array() ), static fn( string $s ): bool => '' !== $s ) );
		};
		$option        = is_array( $roh['option'] ?? null ) && '' !== (string) ( $roh['option']['name'] ?? '' )
			? array(
				'name' => (string) $roh['option']['name'],
				'soll' => (string) ( $roh['option']['soll'] ?? '' ),
			)
			: null;
		$anhang        = is_array( $roh['anhang'] ?? null ) && '' !== (string) ( $roh['anhang']['option'] ?? '' )
			? array(
				'option'     => (string) $roh['anhang']['option'],
				'schluessel' => (string) ( $roh['anhang']['schluessel'] ?? '' ),
				'aktiv'      => (string) ( $roh['anhang']['aktiv'] ?? '' ),
			)
			: null;
		$verzeichnisse = $liste( $roh['verzeichnisse'] ?? array() );
		return array(
			'name'          => trim( (string) $roh['name'] ),
			'verzeichnisse' => array() === $verzeichnisse ? array( $kennung ) : $verzeichnisse,
			'klassen'       => $liste( $roh['klassen'] ?? array() ),
			'konstanten'    => $liste( $roh['konstanten'] ?? array() ),
			'option'        => $option,
			'nummer_meta'   => self::nummer_felder( $roh['nummer_meta'] ?? array() ),
			'anhang'        => $anhang,
		);
	}

	/**
	 * Die Felder, in denen ein Plugin seine Rechnungsnummer ablegt - je Feld Name und, wo die Nummer ein Teil ist, der
	 * Schluessel darin (Paket 4: eine Liste statt zweier).
	 *
	 * @param mixed $roh Was in der Liste steht: Namen oder `{meta, teil}`.
	 * @return array<int, array{meta: string, teil: string|null}>
	 */
	private static function nummer_felder( $roh ): array {
		$aus = array();
		foreach ( is_array( $roh ) ? $roh : array() as $feld ) {
			$meta = is_array( $feld ) ? (string) ( $feld['meta'] ?? '' ) : ( is_string( $feld ) ? $feld : '' );
			$teil = is_array( $feld ) && '' !== (string) ( $feld['teil'] ?? '' ) ? (string) $feld['teil'] : null;
			if ( '' !== $meta ) {
				$aus[] = array(
					'meta' => $meta,
					'teil' => $teil,
				);
			}
		}
		return $aus;
	}

	/**
	 * Alle Felder aller bekannten Rechnungs-Plugins, in der Reihenfolge der Liste - fuer die Buchung unter der fremden
	 * Nummer (`Export\FremdeRechnung`). Ohne lesbare Liste keine Felder: Dann bleibt es bei der Bestellnummer.
	 *
	 * @return array<int, array{meta: string, teil: string|null}>
	 */
	public static function alle_nummer_felder(): array {
		try {
			$eintraege = self::eintraege();
		} catch ( \RuntimeException $error ) {
			self::nicht_pruefbar( $error );
			return array();
		}
		$aus = array();
		foreach ( $eintraege as $eintrag ) {
			foreach ( $eintrag['nummer_meta'] as $feld ) {
				$aus[] = $feld;
			}
		}
		return $aus;
	}

	/**
	 * Die Rechnungsnummer, die ein aktives fremdes Plugin zuletzt vergeben hat - an der juengsten Bestellung, die eine
	 * traegt (Paket 4, LGP-0425-008). Der Assistent nennt sie neben der Startnummer: Wer von dort wechselt, waehlt eine
	 * Nummer, die es noch nicht gibt, oder einen eigenen Praefix.
	 *
	 * @return array{nummer: string, plugin: string}|null
	 */
	public static function letzte_fremde_nummer(): ?array {
		try {
			$eintraege = self::eintraege();
		} catch ( \RuntimeException $error ) {
			self::nicht_pruefbar( $error );
			return null;
		}
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}
		foreach ( array_keys( self::erkenne( $eintraege ) ) as $kennung ) {
			foreach ( $eintraege[ $kennung ]['nummer_meta'] as $feld ) {
				$gefunden = wc_get_orders(
					array(
						'limit'        => 1,
						// Eine totale Ordnung (Befund vom 03.09.2026, `SnapshotPagingTest`): zwei Bestellungen derselben
						// Sekunde entscheidet die Kennung.
						'orderby'      => array(
							'date' => 'DESC',
							'ID'   => 'DESC',
						),
						'meta_key'     => $feld['meta'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- eine Bestellung, im Assistenten.
						'meta_compare' => 'EXISTS',
					)
				);
				$order    = is_array( $gefunden ) ? ( $gefunden[0] ?? null ) : null;
				if ( ! $order instanceof \WC_Order ) {
					continue;
				}
				$nummer = \Saldofest\Export\FremdeRechnung::aus_feld( $order->get_meta( $feld['meta'] ), $feld['teil'] );
				if ( null !== $nummer ) {
					return array(
						'nummer' => $nummer,
						'plugin' => (string) $eintraege[ $kennung ]['name'],
					);
				}
			}
		}
		return null;
	}

	/**
	 * Currently active foreign invoicing plugins.
	 *
	 * @return array<string, string> Kennung => display name.
	 * @throws \RuntimeException When the bundled list is missing or unusable.
	 */
	public static function detect(): array {
		return self::erkenne( self::eintraege() );
	}

	/**
	 * Welche dieser Eintraege in diesem Shop laufen - an jedem Merkmal, nicht nur am Verzeichnis (Paket 4, LGP-0231-008).
	 *
	 * Gefragt wird nur, was nichts kostet: die Liste der aktiven Plugins, `class_exists()` ohne Autoloader und
	 * `defined()`. Keine Datei eines fremden Plugins wird gelesen - `get_plugins()` waere im Bezahlvorgang zu teuer.
	 *
	 * @param array<string, array<string, mixed>> $eintraege Kennung => Eintrag wie aus `eintraege()`.
	 * @return array<string, string> Kennung => Anzeigename.
	 */
	public static function erkenne( array $eintraege ): array {
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$verzeichnisse = array();
		foreach ( $active as $plugin_file ) {
			$verzeichnisse[] = explode( '/', (string) $plugin_file )[0];
		}
		$found = array();
		foreach ( $eintraege as $kennung => $eintrag ) {
			if ( ! self::laeuft( $eintrag, $verzeichnisse ) ) {
				continue;
			}
			// Rechnungen sind bei manchen Plugins ein abschaltbarer Teil (Booster): Nur eingeschaltet zaehlen sie.
			$option = $eintrag['option'] ?? null;
			if ( is_array( $option ) && (string) get_option( (string) $option['name'], '' ) !== (string) $option['soll'] ) {
				continue;
			}
			$found[ (string) $kennung ] = (string) $eintrag['name'];
		}
		return $found;
	}

	/**
	 * Laeuft dieses Plugin? Ein Merkmal genuegt.
	 *
	 * @param array<string, mixed> $eintrag       Eintrag der Liste.
	 * @param array<int, string>   $verzeichnisse Verzeichnisse der aktiven Plugins.
	 */
	private static function laeuft( array $eintrag, array $verzeichnisse ): bool {
		foreach ( (array) ( $eintrag['verzeichnisse'] ?? array() ) as $soll ) {
			foreach ( $verzeichnisse as $ist ) {
				if ( self::dasselbe_verzeichnis( (string) $soll, $ist ) ) {
					return true;
				}
			}
		}
		foreach ( (array) ( $eintrag['klassen'] ?? array() ) as $klasse ) {
			if ( class_exists( (string) $klasse, false ) ) {
				return true;
			}
		}
		foreach ( (array) ( $eintrag['konstanten'] ?? array() ) as $konstante ) {
			if ( defined( (string) $konstante ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Ist `$ist` das Verzeichnis `$soll` - auch so, wie ein ZIP es entpackt?
	 *
	 * Ein Archiv von GitHub heisst „…-main“ oder „…-master“, eine Versionsdatei „…-3.9.2“ (LGP-0231-008). Mehr nicht:
	 * „woocommerce-pdf-invoices-packing-slips“ ist ein anderes Plugin als „woocommerce-pdf-invoices“.
	 *
	 * @param string $soll Verzeichnis aus der Liste.
	 * @param string $ist  Verzeichnis eines aktiven Plugins.
	 */
	public static function dasselbe_verzeichnis( string $soll, string $ist ): bool {
		if ( '' === $soll ) {
			return false;
		}
		if ( $soll === $ist ) {
			return true;
		}
		return 1 === preg_match( '/^' . preg_quote( $soll, '/' ) . '-(?:main|master|trunk|develop|v?\d+(?:\.\d+)*)$/i', $ist );
	}

	/**
	 * Haengt dieses Plugin seine Rechnung selbst an Kundenmails? (Paket 4, LGP-5055-006)
	 *
	 * Gelesen wird nur, was der Eintrag als Ort nennt (bei „PDF Invoices & Packing Slips“ die Liste der Mails, an die
	 * die Rechnung haengt). Ohne Angabe bleibt die Antwort nein - das ist das Verhalten bis Paket 4.
	 *
	 * @param array<string, mixed> $eintrag Eintrag der Liste.
	 */
	private static function haengt_an( array $eintrag ): bool {
		$anhang = $eintrag['anhang'] ?? null;
		if ( ! is_array( $anhang ) ) {
			return false;
		}
		$einstellung = get_option( (string) $anhang['option'], array() );
		return self::anhang_an_kundenmails( is_array( $einstellung ) ? $einstellung : array(), (string) $anhang['schluessel'], (string) $anhang['aktiv'] );
	}

	/**
	 * Die Regel dahinter, rein: Traegt diese Einstellung eine Kundenmail als Ziel des Anhangs?
	 *
	 * Eine Mail an den Shop („new_order“) ist keine Kundenmail - zwei Rechnungen bei der Kundschaft entstehen nur ueber
	 * Mails an die Kundschaft (`customer_…`).
	 *
	 * @param array<string, mixed> $einstellung Die gespeicherte Einstellung des Plugins.
	 * @param string               $schluessel  Wo darin die Mails stehen.
	 * @param string               $aktiv       Schluessel, der das Dokument ueberhaupt einschaltet, oder ''.
	 */
	public static function anhang_an_kundenmails( array $einstellung, string $schluessel, string $aktiv ): bool {
		if ( '' !== $aktiv && empty( $einstellung[ $aktiv ] ) ) {
			return false;
		}
		$ziele = $einstellung[ $schluessel ] ?? array();
		if ( ! is_array( $ziele ) ) {
			return false;
		}
		foreach ( $ziele as $mail => $an ) {
			// Beide Formen kommen vor: Kennung => 1 und eine Liste von Kennungen.
			$kennung = is_int( $mail ) ? (string) $an : (string) $mail;
			$gesetzt = is_int( $mail ) || ! empty( $an );
			if ( $gesetzt && str_starts_with( $kennung, 'customer_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Warum Saldofest fuer diese Bestellung keine Rechnung ausstellen darf - oder null (Paket 4, LGP-5055-006, F-E05).
	 *
	 * Zwei Lagen, beide erkennbar, beide bis Paket 4 nur ein gelber Hinweis in der Pruefliste:
	 *
	 *   (a) an der Bestellung steht schon die Rechnungsnummer eines anderen Plugins - es HAT ausgestellt;
	 *   (b) ein aktives Rechnungs-Plugin haengt seine Rechnung selbst an die Kundenmails - es WIRD ausstellen, in
	 *       derselben Mail, an die Saldofest seine haengt.
	 *
	 * In beiden bekam die Kundschaft zwei Rechnungen mit zwei Nummern fuer denselben Kauf; bei Geschaeftskunden mit
	 * gesondert ausgewiesener Steuer (UStAE 14c.1 Abs. 4 Satz 5). Die Quittung im Assistenten („Ich habe die
	 * Rechnungsstellung dort deaktiviert“) zaehlt dabei nicht: Ob angehaengt wird, steht in der Einstellung, nicht im
	 * Haken.
	 *
	 * Die Frage wirft nie: Sie laeuft im Statushaken der Kasse. Fehlt die Liste, ist sie nicht beantwortbar - das meldet
	 * der Tageslauf als „Prüfung nicht möglich“, und die Rechnung entsteht wie bisher.
	 *
	 * @param \WC_Order $order Die Bestellung.
	 */
	public static function fremde_rechnung( \WC_Order $order ): ?string {
		try {
			$eintraege = self::eintraege();
		} catch ( \RuntimeException $error ) {
			self::nicht_pruefbar( $error );
			return null;
		}
		return self::fremder_grund(
			$eintraege,
			static function ( string $schluessel ) use ( $order ) {
				return $order->get_meta( $schluessel );
			}
		);
	}

	/**
	 * Die Regel hinter `fremde_rechnung()`, ohne WooCommerce-Bestellung - die Bestellung kommt als Leser ihrer Felder.
	 *
	 * @param array<string, array<string, mixed>> $eintraege Kennung => Eintrag wie aus der Liste.
	 * @param callable                            $meta      Metafeld der Bestellung => gespeicherter Wert.
	 */
	public static function fremder_grund( array $eintraege, callable $meta ): ?string {
		foreach ( $eintraege as $eintrag ) {
			foreach ( (array) ( $eintrag['nummer_meta'] ?? array() ) as $feld ) {
				// Die alte Form (nur ein Name) bleibt lesbar - der Filter `saldofest_rechnungs_plugins` kann sie liefern.
				$feld   = is_array( $feld ) ? $feld : array(
					'meta' => (string) $feld,
					'teil' => null,
				);
				$nummer = \Saldofest\Export\FremdeRechnung::aus_feld( $meta( (string) $feld['meta'] ), $feld['teil'] ?? null );
				if ( null === $nummer ) {
					continue;
				}
				return sprintf(
					/* translators: 1: foreign invoice number, 2: name of the other invoicing plugin */
					__( 'an der Bestellung steht schon die Rechnung %1$s aus %2$s. Saldofest stellt keine zweite aus – sonst hätte Ihre Kundschaft für denselben Kauf zwei Rechnungen mit zwei Nummern. Soll Saldofest die Rechnung stellen, stornieren oder löschen Sie die Rechnung in %2$s und wählen Sie danach „Erneut versuchen“.', 'saldofest' ),
					$nummer,
					(string) $eintrag['name']
				);
			}
		}
		foreach ( array_keys( self::erkenne( $eintraege ) ) as $kennung ) {
			if ( self::haengt_an( $eintraege[ $kennung ] ) ) {
				return sprintf(
					/* translators: %s: name of the other invoicing plugin */
					__( '%s hängt selbst Rechnungen an Ihre Kundenmails. Saldofest hat deshalb keine Rechnung ausgestellt – sonst bekäme Ihre Kundschaft zwei. Schalten Sie dort die Rechnung als Mailanhang ab und wählen Sie danach „Erneut versuchen“. Soll das andere Plugin weiter Ihre Rechnungen stellen, schalten Sie die Rechnungsstellung in Saldofest aus.', 'saldofest' ),
					(string) $eintraege[ $kennung ]['name']
				);
			}
		}
		return null;
	}

	/**
	 * Die aktiven Rechnungs-Plugins, die ihre Rechnung selbst an Kundenmails haengen - Kennung => Name (Paket 4).
	 *
	 * @return array<string, string>
	 */
	public static function anhaengende(): array {
		try {
			$eintraege = self::eintraege();
		} catch ( \RuntimeException $error ) {
			self::nicht_pruefbar( $error );
			return array();
		}
		$aus = array();
		foreach ( array_keys( self::erkenne( $eintraege ) ) as $kennung ) {
			if ( self::haengt_an( $eintraege[ $kennung ] ) ) {
				$aus[ (string) $kennung ] = (string) $eintraege[ $kennung ]['name'];
			}
		}
		return $aus;
	}

	/**
	 * Daily check: a newly appearing plugin while Saldofest issues
	 * invoices becomes the stored G7 finding (checklist surfaces it).
	 */
	public static function daily_check(): void {
		if ( ! InvoiceSettings::active() ) {
			return;
		}
		// C6-16: Ist die mitgelieferte Liste weg, ist die Frage nicht
		// beantwortbar - und "nicht beantwortbar" darf nicht als "kein
		// Konflikt" enden. Der letzte bekannte Befund bleibt stehen, statt
		// von einer leeren Liste ueberschrieben zu werden.
		try {
			$found = self::detect();
		} catch ( \RuntimeException $error ) {
			// Paket 4 (LGP-0228-011): Hier stand derselbe Code wie fuer „ein weiteres Rechnungs-Plugin ist aktiv“ - die
			// Zeile im Protokoll erklaerte eine beschaedigte Installation als ihr Gegenteil, mit dem englischen Grund als
			// „Grund“ dahinter. Zwei Tatsachen, zwei Codes; der Grund bleibt in der Nachricht fuer den Support.
			Log::error(
				'invoice_conflict_check_unavailable',
				'The bundled list of invoicing plugins is missing or unusable; the conflict check could not run: ' . $error->getMessage()
			);
			update_option( self::OPTION_UNAVAILABLE, 1, false );
			return;
		}
		delete_option( self::OPTION_UNAVAILABLE );
		// Paket 4 (Zweig oberflaeche, Durchsicht): Schritt 1 quittiert seit Paket 4 jedes erkannte Plugin einzeln
		// (`detected_plugins`); gelesen wurde nur das eine aeltere Feld - das zweite quittierte stand jeden Tag als G7 da.
		$ack          = (array) ( InvoiceSettings::all()['conflict_ack'] ?? array() );
		$acknowledged = array_filter( array_map( 'strval', array_merge( (array) ( $ack['detected_plugins'] ?? array() ), array( (string) ( $ack['detected_plugin'] ?? '' ) ) ) ) );
		$eintraege    = self::eintraege();
		$new_ones     = array();
		foreach ( $found as $kennung => $name ) {
			// Paket 4 (LGP-5055-006): Die Quittung im Assistenten nahm das Plugin fuer immer aus. Haengt es trotzdem
			// Rechnungen an die Kundenmails, war der Haken falsch gesetzt oder der Anhang ist wieder an - dann bleibt es
			// ein Befund.
			if ( ! in_array( (string) $kennung, $acknowledged, true ) || self::haengt_an( $eintraege[ $kennung ] ?? array() ) ) {
				$new_ones[ $kennung ] = $name;
			}
		}
		update_option( 'saldofest_invoice_conflict_g7', $new_ones, false );
		if ( array() !== $new_ones ) {
			Log::warn(
				'invoice_conflict_g7',
				'Another invoicing plugin is active while Saldofest issues invoices.',
				array( 'plugins' => array_keys( $new_ones ) )
			);
		}
	}

	/**
	 * Whether the conflict check itself could not run (C6-16).
	 *
	 * The checklist prints "Pruefung nicht moeglich" for this, and it is
	 * deliberately NOT the same thing as "no conflict": one is an answer, the
	 * other is the absence of one.
	 */
	public static function unavailable(): bool {
		return 1 === (int) get_option( self::OPTION_UNAVAILABLE, 0 );
	}

	/**
	 * Ob diese Anfrage die fehlende Liste schon gemeldet hat.
	 *
	 * @var bool
	 */
	private static bool $gemeldet = false;

	/**
	 * Die Liste fehlt, wo nach ihr gefragt wird, ohne dass die Antwort warten kann (Kasse, Pruefliste).
	 *
	 * Kein stiller Fang (Blaupause 11.5) - aber eine Zeile je Anfrage, nicht je Bestellung: Die Kasse fragt bei jeder.
	 *
	 * @param \RuntimeException $error Warum die Liste nicht lesbar ist.
	 */
	private static function nicht_pruefbar( \RuntimeException $error ): void {
		if ( self::$gemeldet ) {
			return;
		}
		self::$gemeldet = true;
		Log::warn( 'invoice_conflict_check_unavailable', 'The bundled list of invoicing plugins is missing or unusable: ' . $error->getMessage() );
	}

	/**
	 * The current G7 finding set (for the checklist).
	 *
	 * Paket 4 (LGP-5055-008): Gelesen wurde nur, was der letzte Tageslauf gespeichert hatte. Ein Plugin, das der Haendler
	 * eben entfernt hat - genau der Handgriff, den G7 verlangt -, stand bis zum naechsten Lauf weiter da, mit
	 * abgeschaltetem WP-Cron fuer immer. Jetzt bleibt nur, was gerade noch laeuft.
	 *
	 * @return array<string, string>
	 */
	public static function g7_findings(): array {
		$stored = (array) get_option( 'saldofest_invoice_conflict_g7', array() );
		if ( array() === $stored ) {
			return array();
		}
		try {
			$aktiv = self::detect();
		} catch ( \RuntimeException $error ) {
			// Nicht beantwortbar: Der letzte bekannte Befund bleibt (C6-16), daneben steht „Prüfung nicht möglich“.
			self::nicht_pruefbar( $error );
			return $stored;
		}
		return array_intersect_key( $stored, $aktiv );
	}
}
