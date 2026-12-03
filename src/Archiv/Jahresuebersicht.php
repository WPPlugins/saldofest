<?php
/**
 * Die Jahresuebersicht fuer die Kanzlei: je Monat der gueltige Lauf und seine Summen, als PDF und CSV (Paket 3,
 * LGP-0423-011).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Archiv;

use Saldofest\Extf\ExtfWriter;

defined( 'ABSPATH' ) || exit;

/**
 * Die eine Seite, gegen die eine Kanzlei im Januar zwoelf Voranmeldungen und die Jahreserklaerung abstimmt.
 *
 * WARUM ES DIESE KLASSE GIBT. Die Zahlen stehen auf zwoelf Begleitblaettern (oder mehr - je Lauf eines), und welcher
 * Lauf eines Monats gilt, stand nur in der Liste „Frühere Exporte“ des Shops. Diese Seite nennt je Monat den gueltigen
 * Lauf, wann er entstand, mit welcher Fassung, seine Buchungszeilen, Soll und Haben, die Kontrollzahl, den Saldo je
 * Gegenkonto, OSS je Land und Satz und die SHA-256 des Stapels.
 *
 * WOHER DIE ZAHLEN KOMMEN. Aus den Stapeln selbst, Zeile fuer Zeile (`summen()`) - nicht aus einer zweiten Rechnung und
 * nicht aus der Kontenzuordnung von heute. Der Saldo je Gegenkonto ist das, was DATEV nach dem Import auf dem Konto
 * zeigt; die Beschriftung daneben kommt aus der Zuordnung von heute und sagt das.
 *
 * Rein bis auf `pdf()`: kein WordPress, keine Datenbank.
 */
final class Jahresuebersicht {

	/** Spalten einer Buchungszeile, null-basiert (DATEV-Format, Buchungsstapel 700/13). */
	private const UMSATZ     = 0;
	private const SOLL_HABEN = 1;
	private const GEGENKONTO = 7;
	private const BU         = 8;
	private const EU_LAND    = 39;
	private const EU_SATZ    = 40;

	/**
	 * Die BU-Schluessel des OSS: Lieferungen (240) und sonstige Leistungen (250), Blaupause 5.5 - die des Schreibers,
	 * der sie prueft.
	 */
	private const OSS_SCHLUESSEL = ExtfWriter::OSS_BU_KEYS;

	/** Wie viele Konten eine Tabelle nebeneinander traegt, bevor die naechste beginnt. */
	private const KONTEN_JE_TABELLE = 7;

	/**
	 * Rein: die Summen eines Buchungsstapels aus seinen Zeilen, in Cent. Kopf und Spaltennamen zaehlen nicht.
	 *
	 * @param iterable $zeilen Die Zeilen der Datei (CP1252, mit oder ohne Zeilenende).
	 * @return array{zeilen: int, soll: int, haben: int, konten: array<int, int>, oss: array<string, int>}
	 *
	 * @phpstan-param iterable<int, string> $zeilen
	 */
	public static function summen( iterable $zeilen ): array {
		$aus    = array(
			'zeilen' => 0,
			'soll'   => 0,
			'haben'  => 0,
			'konten' => array(),
			'oss'    => array(),
		);
		$stelle = 0;
		foreach ( $zeilen as $zeile ) {
			$zeile = rtrim( (string) $zeile, "\r\n" );
			if ( ++$stelle <= 2 || '' === $zeile ) {
				continue;
			}
			$felder = str_getcsv( $zeile, ';', '"', '' );
			$betrag = self::cent( (string) ( $felder[ self::UMSATZ ] ?? '' ) );
			if ( null === $betrag ) {
				continue;
			}
			$soll = 'S' === (string) ( $felder[ self::SOLL_HABEN ] ?? '' );
			// Durchsicht Paket 3 (17.10.2026): Soll und Haben in Feld 2 gelten dem Konto in Feld 7; das Gegenkonto steht auf
			// der anderen Seite. „119,00 S“ an 8400 schreibt 8400 im Haben gut - sein Saldo (Soll minus Haben) ist -119,00,
			// wie DATEV ihn nach dem Import zeigt. Bis hierher stand +119,00 da.
			$wert  = $soll ? -$betrag : $betrag;
			$konto = (int) ( $felder[ self::GEGENKONTO ] ?? 0 );
			++$aus['zeilen'];
			$aus[ $soll ? 'soll' : 'haben' ] += $betrag;
			$aus['konten'][ $konto ]          = ( $aus['konten'][ $konto ] ?? 0 ) + $wert;
			if ( in_array( (string) ( $felder[ self::BU ] ?? '' ), self::OSS_SCHLUESSEL, true ) ) {
				$land                      = strtoupper( substr( (string) ( $felder[ self::EU_LAND ] ?? '' ), 0, 2 ) );
				$satz                      = (string) ( $felder[ self::EU_SATZ ] ?? '' );
				$schluessel                = trim( $land . ' ' . ( '' === $satz ? '' : $satz . ' %' ) );
				$aus['oss'][ $schluessel ] = ( $aus['oss'][ $schluessel ] ?? 0 ) + $wert;
			}
		}
		ksort( $aus['konten'] );
		ksort( $aus['oss'] );
		return $aus;
	}

	/**
	 * Die Zeilen einer Datei, eine nach der anderen - ein Stapel kann 30 MB haben (auch fuer `StornoNachExport`).
	 *
	 * @param string $pfad Lesbarer Weg (`Storage::open()`).
	 * @return \Generator<int, string>
	 */
	public static function zeilen( string $pfad ): \Generator {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reading a file Storage::open() proved to lie inside the archive.
		$datei = fopen( $pfad, 'rb' );
		if ( false === $datei ) {
			return;
		}
		try {
			for ( $zeile = fgets( $datei ); false !== $zeile; $zeile = fgets( $datei ) ) {
				yield $zeile;
			}
		} finally {
			fclose( $datei ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		}
	}

	/**
	 * Rein: die Jahresuebersicht als CSV - Semikolon, Dezimalkomma, UTF-8 mit BOM und CRLF, wie Excel in Deutschland
	 * sie oeffnet. Je Monat eine Zeile, je Gegenkonto und OSS-Land eine Spalte.
	 *
	 * @param array<string, mixed> $inhalt `Jahrespaket::inhalt()`.
	 */
	public static function csv( array $inhalt ): string {
		$konten = self::spalten( (array) $inhalt['monate'], 'konten' );
		$oss    = self::spalten( (array) $inhalt['monate'], 'oss' );
		$kopf   = array( 'Monat', 'Gültiger Lauf', 'Herkunft', 'Erstellt am', 'Fassung', 'Buchungszeilen', 'Soll', 'Haben', 'Summe Soll = Summe Haben', 'SHA-256', 'Datei', 'Ersetzte Läufe', 'Hinweis' );
		foreach ( $konten as $konto ) {
			$kopf[] = 'Saldo Gegenkonto ' . $konto;
		}
		foreach ( $oss as $land ) {
			$kopf[] = 'OSS ' . $land;
		}
		$zeilen = array( $kopf );
		foreach ( (array) $inhalt['monate'] as $monat ) {
			$zeile = array(
				\Saldofest\Format::month_label( (string) $monat['period'] ),
				(string) $monat['gilt'],
				null === $monat['app_lauf'] ? 'Plugin' : 'Saldofest-App',
				(string) $monat['erstellt'],
				(string) $monat['fassung'],
				null === $monat['zeilen'] ? '' : (string) $monat['zeilen'],
				self::betrag_oder_leer( $monat['soll'] ),
				self::betrag_oder_leer( $monat['haben'] ),
				self::betrag_oder_leer( $monat['summe'] ),
				(string) $monat['sha256'],
				(string) $monat['datei'],
				implode( ', ', array_map( 'strval', (array) $monat['ersetzt'] ) ),
				implode( ' ', (array) $monat['hinweise'] ),
			);
			foreach ( $konten as $konto ) {
				$zeile[] = self::betrag_oder_leer( $monat['konten'][ $konto ] ?? null );
			}
			foreach ( $oss as $land ) {
				$zeile[] = self::betrag_oder_leer( $monat['oss'][ $land ] ?? null );
			}
			$zeilen[] = $zeile;
		}
		$text = '';
		foreach ( $zeilen as $zeile ) {
			$text .= implode( ';', array_map( array( self::class, 'csv_feld' ), $zeile ) ) . "\r\n";
		}
		return "\xEF\xBB\xBF" . $text;
	}

	/**
	 * Rein: die Liesmich-Datei des Jahrespakets, mit Windows-Zeilenenden.
	 *
	 * @param array<string, mixed> $inhalt `Jahrespaket::inhalt()`.
	 */
	public static function liesmich( array $inhalt ): string {
		$zeilen = array(
			sprintf( 'Saldofest - Jahrespaket %s', (string) $inhalt['jahr'] ),
			sprintf( 'Shop: %s', (string) $inhalt['shop'] ),
			'',
			'Gültig ist je Monat der höchste Lauf. Er liegt im Ordner des Monats, zusammen mit seinem Begleitblatt. Die Jahresübersicht (PDF und CSV) nennt je Monat den gültigen Lauf, seine Summen und die Prüfsumme des Stapels.',
			'',
			sprintf( 'Die Ordner unter „ersetzt“ enthalten frühere Läufe, nur zum Nachvollziehen. Importieren Sie sie nicht: Ihre Dateinamen beginnen mit „%s“, damit DATEV sie nicht als Buchungsstapel anbietet. Ist ein ersetzter Lauf schon gebucht, löschen Sie ihn in DATEV, bevor Sie den gültigen importieren; ist er festgeschrieben, stornieren Sie ihn per Generalumkehr.', Jahrespaket::ERSETZT ),
			'',
			'Belegbilder-Pakete liegen nicht in diesem Paket: Sie gehören je Monat zu DATEV Belegtransfer und bleiben im Shop unter „Frühere Exporte“ herunterladbar.',
			'',
		);
		foreach ( (array) $inhalt['monate'] as $monat ) {
			$zeilen[] = \Saldofest\Format::month_label( (string) $monat['period'] ) . ': ' . self::gueltig_satz( $monat );
		}
		$zeilen[] = '';
		return implode( "\r\n", $zeilen );
	}

	/**
	 * Die Jahresuebersicht als PDF - quer, damit die Monate in einer Zeile stehen.
	 *
	 * @param array<string, mixed> $inhalt `Jahrespaket::inhalt()`.
	 */
	public static function pdf( array $inhalt ): string {
		$jahr  = (string) $inhalt['jahr'];
		$blatt = new Blatt(
			'L',
			sprintf( 'Jahresübersicht %s · %s', $jahr, (string) $inhalt['shop'] ),
			sprintf( 'Jahresübersicht %s · %s ·', $jahr, (string) $inhalt['shop'] )
		);
		$blatt->titel( sprintf( 'Saldofest — Jahresübersicht %s für Ihre Kanzlei', $jahr ) );
		$blatt->kopfzeile( 'Shop', (string) $inhalt['shop'] );
		$blatt->kopfzeile( 'Beraternummer / Mandantennummer', (string) $inhalt['nummern'] );
		$blatt->kopfzeile( 'Erstellt am', (string) $inhalt['erstellt'] . ' mit Saldofest ' . (string) $inhalt['fassung'] );
		$blatt->absatz( 'Je Monat steht hier der gültige Buchungsstapel – der höchste Lauf – mit den Zahlen, gegen die Sie die Voranmeldungen und die Jahreserklärung abstimmen. Gerechnet ist jede Zahl aus den Zeilen des Stapels selbst; „Summe Soll = Summe Haben“ ist die Kontrollzahl beim Import.', 'I', 8.0 );

		$blatt->ueberschrift( 'Gültige Läufe' );
		$zeilen = array();
		foreach ( (array) $inhalt['monate'] as $monat ) {
			$zeilen[] = array(
				\Saldofest\Format::month_label( (string) $monat['period'] ),
				null === $monat['app_lauf'] ? sprintf( 'Lauf %d', (int) $monat['gilt'] ) : sprintf( 'Lauf %d (App)', (int) $monat['gilt'] ),
				(string) $monat['erstellt'],
				(string) $monat['fassung'],
				null === $monat['zeilen'] ? '—' : self::zahl( (int) $monat['zeilen'] ),
				self::betrag_oder_strich( $monat['soll'] ),
				self::betrag_oder_strich( $monat['haben'] ),
				self::betrag_oder_strich( $monat['summe'] ),
				implode( ', ', array_map( 'strval', (array) $monat['ersetzt'] ) ),
			);
		}
		$zeilen[] = array(
			sprintf( 'Jahr %s', $jahr ),
			'',
			'',
			'',
			self::zahl( self::summe( (array) $inhalt['monate'], 'zeilen' ) ),
			self::betrag( self::summe( (array) $inhalt['monate'], 'soll' ) ),
			self::betrag( self::summe( (array) $inhalt['monate'], 'haben' ) ),
			self::betrag( self::summe( (array) $inhalt['monate'], 'summe' ) ),
			'',
		);
		$blatt->tabelle(
			array( 30.0, 26.0, 36.0, 18.0, 22.0, 32.0, 32.0, 40.0, 31.0 ),
			array( 'Monat', 'Gültig', 'Erstellt am', 'Fassung', 'Zeilen', 'Soll', 'Haben', 'Summe Soll = Haben', 'Ersetzt (Lauf)' ),
			$zeilen,
			array( 4, 5, 6, 7 ),
			count( $zeilen ) - 1
		);
		$hinweise = array();
		foreach ( (array) $inhalt['monate'] as $monat ) {
			foreach ( (array) $monat['hinweise'] as $hinweis ) {
				$hinweise[] = \Saldofest\Format::month_label( (string) $monat['period'] ) . ': ' . $hinweis;
			}
		}
		foreach ( $hinweise as $hinweis ) {
			$blatt->absatz( '• ' . $hinweis, '', 8.0 );
		}

		self::matrix( $blatt, $inhalt, 'konten', 'Saldo je Gegenkonto (Soll − Haben, brutto)', 'Gegenkonto' );
		$namen = array();
		foreach ( self::spalten( (array) $inhalt['monate'], 'konten' ) as $konto ) {
			$namen[] = $konto . ( isset( $inhalt['kontennamen'][ $konto ] ) ? ' ' . (string) $inhalt['kontennamen'][ $konto ] : '' );
		}
		if ( array() !== $namen ) {
			$blatt->absatz( 'Bezeichnungen nach der Kontenzuordnung von heute: ' . implode( ' · ', $namen ) . '. Ein Konto ohne Bezeichnung steht heute in keiner Zeile der Zuordnung.', 'I', 8.0 );
		}
		if ( array() !== self::spalten( (array) $inhalt['monate'], 'oss' ) ) {
			self::matrix( $blatt, $inhalt, 'oss', 'OSS je Land und Steuersatz (Soll − Haben, brutto)', 'OSS' );
		}

		$blatt->ueberschrift( 'Prüfsummen der Buchungsstapel' );
		$pruef = array();
		foreach ( (array) $inhalt['monate'] as $monat ) {
			if ( '' === (string) $monat['sha256'] ) {
				continue;
			}
			$pruef[] = array( \Saldofest\Format::month_label( (string) $monat['period'] ), (string) $monat['datei'], (string) $monat['sha256'] );
		}
		$blatt->tabelle( array( 30.0, 103.0, $blatt->breite() - 133.0 ), array( 'Monat', 'Datei', 'SHA-256' ), $pruef, array(), null, 'Courier' );
		$blatt->absatz( 'Belegbilder-Pakete liegen nicht in diesem Jahrespaket: Sie gehören je Monat zu DATEV Belegtransfer und bleiben im Shop unter „Frühere Exporte“ herunterladbar. Frühere Läufe eines Monats liegen im Ordner „ersetzt“ und tragen „' . Jahrespaket::ERSETZT . '“ vor dem Namen – importieren Sie sie nicht.', 'I', 8.0 );
		return $blatt->bytes();
	}

	/**
	 * Rein: die Hinweise eines Monats auf Blatt und in der CSV, an die Kanzlei gerichtet.
	 *
	 * @param int|null        $app_lauf   Der hoehere Lauf der Saldofest-App, der gilt - oder null.
	 * @param string          $zugestellt Wann die App ihn zustellte, oder ''.
	 * @param int|null        $fehlt      Der gueltige Lauf, dessen Datei nicht mehr im Shop liegt - oder null.
	 * @param array<int, int> $hoehere    Hoehere Laeufe, die nur noch als Datei im Exportordner liegen.
	 * @return array<int, string>
	 */
	public static function hinweise( ?int $app_lauf, string $zugestellt, ?int $fehlt, array $hoehere ): array {
		$hinweise = array();
		if ( null !== $app_lauf ) {
			$hinweise[] = '' === $zugestellt
				? sprintf( 'Gültig ist Lauf %d aus der Saldofest-App; er liegt nicht in diesem Paket.', $app_lauf )
				: sprintf( 'Gültig ist Lauf %1$d aus der Saldofest-App, zugestellt am %2$s; er liegt nicht in diesem Paket.', $app_lauf, $zugestellt );
		}
		if ( null !== $fehlt ) {
			$hinweise[] = sprintf( 'Die Datei von Lauf %d liegt nicht mehr im Shop – die Zahlen stammen aus der Liste der Läufe.', $fehlt );
		}
		if ( array() !== $hoehere ) {
			$hinweise[] = sprintf( 'Im Exportordner liegt außerdem ein Stapel zu Lauf %s, den die Liste der Läufe nicht kennt (etwa nach dem Zurückspielen einer Datenbanksicherung). Ist er bei Ihnen gebucht, gilt er.', implode( ', ', $hoehere ) );
		}
		return $hinweise;
	}

	/**
	 * Der Satz, welcher Lauf eines Monats gilt - fuer Liesmich und Hinweise.
	 *
	 * @param array<string, mixed> $monat Ein Monat aus `Jahrespaket::inhalt()`.
	 */
	public static function gueltig_satz( array $monat ): string {
		$ersetzt = array_map( static fn( $n ): string => 'Lauf ' . (int) $n, (array) $monat['ersetzt'] );
		$satz    = null === $monat['app_lauf']
			? sprintf( 'gültig ist Lauf %d (Ordner %s)', (int) $monat['gilt'], (string) $monat['period'] )
			: sprintf( 'gültig ist Lauf %d aus der Saldofest-App – er liegt nicht in diesem Paket', (int) $monat['gilt'] );
		return $satz . ( array() === $ersetzt ? '.' : '; ersetzt: ' . implode( ', ', $ersetzt ) . '.' );
	}

	/**
	 * Eine Tabelle Monat × Spalte (Gegenkonto oder OSS-Land), mit Jahreszeile - zu breit fuer eine Seite, in Bloecken.
	 *
	 * @param Blatt                $blatt     Das Blatt.
	 * @param array<string, mixed> $inhalt    `Jahrespaket::inhalt()`.
	 * @param string               $feld      'konten' oder 'oss'.
	 * @param string               $titel     Ueberschrift.
	 * @param string               $vorsilbe  Was ueber jeder Spalte vor dem Schluessel steht.
	 */
	private static function matrix( Blatt $blatt, array $inhalt, string $feld, string $titel, string $vorsilbe ): void {
		$spalten = self::spalten( (array) $inhalt['monate'], $feld );
		if ( array() === $spalten ) {
			return;
		}
		$blatt->ueberschrift( $titel );
		foreach ( array_chunk( $spalten, self::KONTEN_JE_TABELLE ) as $block ) {
			$breite = ( $blatt->breite() - 30.0 ) / self::KONTEN_JE_TABELLE;
			$kopf   = array( 'Monat' );
			foreach ( $block as $schluessel ) {
				$kopf[] = $vorsilbe . ' ' . $schluessel;
			}
			$zeilen = array();
			$jahr   = array_fill_keys( $block, 0 );
			foreach ( (array) $inhalt['monate'] as $monat ) {
				$zeile = array( \Saldofest\Format::month_label( (string) $monat['period'] ) );
				foreach ( $block as $schluessel ) {
					$wert                 = null === $monat[ $feld ] ? null : ( $monat[ $feld ][ $schluessel ] ?? null );
					$zeile[]              = null === $monat[ $feld ] ? '—' : ( null === $wert ? '' : self::betrag( (int) $wert ) );
					$jahr[ $schluessel ] += (int) $wert;
				}
				$zeilen[] = $zeile;
			}
			$summe = array( sprintf( 'Jahr %s', (string) $inhalt['jahr'] ) );
			foreach ( $block as $schluessel ) {
				$summe[] = self::betrag( $jahr[ $schluessel ] );
			}
			$zeilen[] = $summe;
			$blatt->tabelle( array_merge( array( 30.0 ), array_fill( 0, count( $block ), $breite ) ), $kopf, $zeilen, range( 1, count( $block ) ), count( $zeilen ) - 1 );
		}
	}

	/**
	 * Die Schluessel einer Spalte ueber alle Monate, sortiert.
	 *
	 * @param array<int, array<string, mixed>> $monate Monate.
	 * @param string                           $feld   'konten' oder 'oss'.
	 * @return array<int, int|string>
	 */
	private static function spalten( array $monate, string $feld ): array {
		$alle = array();
		foreach ( $monate as $monat ) {
			foreach ( array_keys( (array) ( $monat[ $feld ] ?? array() ) ) as $schluessel ) {
				$alle[ $schluessel ] = true;
			}
		}
		$alle = array_keys( $alle );
		sort( $alle );
		return $alle;
	}

	/**
	 * Die Summe eines Feldes ueber die Monate; ein unbekannter Wert zaehlt null.
	 *
	 * @param array<int, array<string, mixed>> $monate Monate.
	 * @param string                           $feld   Feld.
	 */
	private static function summe( array $monate, string $feld ): int {
		$summe = 0;
		foreach ( $monate as $monat ) {
			$summe += (int) ( $monat[ $feld ] ?? 0 );
		}
		return $summe;
	}

	/**
	 * „119,00“ als 11900, oder null fuer etwas anderes als einen DATEV-Betrag.
	 *
	 * @param string $text Feld 1 einer Buchungszeile.
	 */
	private static function cent( string $text ): ?int {
		if ( 1 !== preg_match( '/^(\d+),(\d{2})$/', $text, $teile ) ) {
			return null;
		}
		return (int) $teile[1] * 100 + (int) $teile[2];
	}

	/**
	 * Cent als „1.234,56 €“ - mit geschuetztem Leerzeichen, damit eine schmale Spalte das Zeichen nicht allein in die
	 * naechste Zeile stellt.
	 *
	 * @param int $cent Betrag.
	 */
	private static function betrag( int $cent ): string {
		return \Saldofest\Money::format_eur( $cent );
	}

	/**
	 * Cent als Betrag, oder ein Strich fuer „nicht bekannt“.
	 *
	 * @param mixed $cent Betrag oder null.
	 */
	private static function betrag_oder_strich( $cent ): string {
		return null === $cent ? '—' : self::betrag( (int) $cent );
	}

	/**
	 * Cent als „1234,56“ fuer die CSV, oder leer.
	 *
	 * @param mixed $cent Betrag oder null.
	 */
	private static function betrag_oder_leer( $cent ): string {
		if ( null === $cent ) {
			return '';
		}
		$cent = (int) $cent;
		return ( $cent < 0 ? '-' : '' ) . intdiv( abs( $cent ), 100 ) . ',' . str_pad( (string) ( abs( $cent ) % 100 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Eine Anzahl mit Tausenderpunkt - das Blatt ist ein deutsches Dokument.
	 *
	 * @param int $n Anzahl.
	 */
	private static function zahl( int $n ): string {
		return number_format( (float) $n, 0, ',', '.' );
	}

	/**
	 * Ein CSV-Feld: in Anfuehrungszeichen, wenn es Semikolon, Anfuehrungszeichen oder Zeilenumbruch traegt - und ein
	 * Feld, das Excel als Formel lesen wuerde, mit einem Apostroph davor.
	 *
	 * @param string $feld Wert.
	 */
	private static function csv_feld( string $feld ): string {
		if ( '' !== $feld && in_array( $feld[0], array( '=', '+', '@' ), true ) ) {
			$feld = "'" . $feld;
		}
		if ( false !== strpbrk( $feld, ";\"\r\n" ) ) {
			return '"' . str_replace( '"', '""', $feld ) . '"';
		}
		return $feld;
	}
}
