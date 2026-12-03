<?php
/**
 * Die zwei Digests eines Monatsstands, seine Summen und seine Teilgrenzen - in einem Durchgang (Paket 2, Schritt 5.5,
 * Bauplan E2 und E4, DECISIONS [766]).
 *
 * - `stand_digest`: SHA-256 ueber die rohen Bytes aller Zeilen von `kopf` bis vor `schluss`, je mit `\n`. Er entscheidet
 *   ueber ein neues Hochladen.
 * - `buchungs_digest`: SHA-256 ueber die Buchungswerte aller `zeile` in Dateireihenfolge - je Zeile die Felder von `b` in
 *   der Reihenfolge von `Draht::FELDER`, als Text, getrennt durch U+001F, die Zeile mit U+001E abgeschlossen, null als
 *   U+0000. Eindeutig, weil kein Feld ein Steuerzeichen tragen darf. Er entscheidet ueber eine neue Zustellung: Ein
 *   Rechnungsbild, das spaeter kommt, aendert nur den ersten.
 * - die Zeilenzahl und die Summen je Konto (Soll, Haben), die der Dienst nachrechnet;
 * - SHA-256 und Laenge der ganzen Datei, und wo ihre Teile beginnen: an Zeilengrenzen, je hoechstens `TEIL_ZIEL`, damit
 *   ein Teil ab seiner ersten Zeile entsteht und nichts davor noch einmal gerechnet wird.
 *
 * Rein: kein WordPress, keine Datenbank. Der Dienst rechnet dasselbe in `saas/lib/monatsstand/draht.ts`; gemeinsame Faelle
 * in `fixtures/sync/monatsstand-digests.json`.
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Monatsstand;

defined( 'ABSPATH' ) || exit;

/**
 * Ein Durchgang ueber die Zeilen eines Monatsstands, in Dateireihenfolge.
 */
final class Pruefsumme {

	/**
	 * Ueber `kopf` bis `blatt`.
	 *
	 * @var \HashContext
	 */
	private \HashContext $stand;

	/**
	 * Ueber die Buchungswerte.
	 *
	 * @var \HashContext
	 */
	private \HashContext $buchung;

	/**
	 * Ueber die ganze Datei.
	 *
	 * @var \HashContext|null
	 */
	private ?\HashContext $alles;

	/**
	 * Bytes bis hierher.
	 *
	 * @var int
	 */
	private int $bytes = 0;

	/**
	 * Zeilen der Datei bis hierher.
	 *
	 * @var int
	 */
	private int $nummer = 0;

	/**
	 * Buchungszeilen (`zeile`) bis hierher.
	 *
	 * @var int
	 */
	private int $buchungen = 0;

	/**
	 * Bytes des laufenden Teils.
	 *
	 * @var int
	 */
	private int $teil_bytes = 0;

	/**
	 * Soll je Konto.
	 *
	 * @var array<int, int>
	 */
	private array $soll = array();

	/**
	 * Haben je Konto.
	 *
	 * @var array<int, int>
	 */
	private array $haben = array();

	/**
	 * Wo jeder Teil beginnt.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $teile = array();

	/**
	 * Die Digests, sobald `schluss` sie braucht.
	 *
	 * @var array{stand_digest: string, buchungs_digest: string, zeilen: int, summen: array<int, array{konto: int, soll: int, haben: int}>}|null
	 */
	private ?array $digests = null;

	/**
	 * Ein neuer Durchgang.
	 *
	 * @param int $teil_ziel Bytes, bis zu denen ein Teil waechst (eine einzelne Zeile ueberschreitet ihn nie, `Draht`).
	 */
	public function __construct( private int $teil_ziel = Draht::TEIL_ZIEL ) {
		$this->stand   = hash_init( 'sha256' );
		$this->buchung = hash_init( 'sha256' );
		$this->alles   = hash_init( 'sha256' );
	}

	/**
	 * Die naechste Zeile der Datei.
	 *
	 * @param string                    $json   Die Zeile ohne `\n`.
	 * @param string                    $art    `lauf`, `kopf`, `zeile`, `pruefliste`, `blatt` oder `schluss`.
	 * @param array<string, mixed>|null $b      Die Buchungswerte einer `zeile`, sonst null.
	 * @param array<string, mixed>      $stelle Wo die Zeile in ihrer Quelle steht - der Anfang eines Teils merkt sie sich.
	 *
	 * @throws \LogicException Wenn nach `schluss` noch eine Zeile kommt, oder `schluss` vor den Digests.
	 */
	public function zeile( string $json, string $art, ?array $b, array $stelle ): void {
		if ( null === $this->alles_offen() ) {
			throw new \LogicException( 'Month state: a line after the end.' );
		}
		$laenge = strlen( $json ) + 1;
		if ( array() === $this->teile || $this->teil_bytes + $laenge > $this->teil_ziel ) {
			$this->teile[]    = array(
				'zeile'   => $this->nummer,
				'versatz' => $this->bytes,
			) + $stelle;
			$this->teil_bytes = 0;
		}
		hash_update( $this->alles, $json . "\n" );
		$this->bytes      += $laenge;
		$this->teil_bytes += $laenge;
		++$this->nummer;
		if ( 'lauf' === $art ) {
			return;
		}
		if ( 'schluss' === $art ) {
			if ( null === $this->digests ) {
				throw new \LogicException( 'Month state: the end before its digests.' );
			}
			return;
		}
		if ( null !== $this->digests ) {
			throw new \LogicException( 'Month state: content after the digests.' );
		}
		hash_update( $this->stand, $json . "\n" );
		if ( null !== $b ) {
			$this->buchung_dazu( $b );
		}
	}

	/**
	 * Die Digests, die Zahl der Buchungszeilen und die Summen je Konto - nach der letzten Zeile vor `schluss`.
	 *
	 * @return array{stand_digest: string, buchungs_digest: string, zeilen: int, summen: array<int, array{konto: int, soll: int, haben: int}>}
	 */
	public function digests(): array {
		if ( null === $this->digests ) {
			$konten = array_unique( array_merge( array_keys( $this->soll ), array_keys( $this->haben ) ) );
			sort( $konten );
			$summen = array();
			foreach ( $konten as $konto ) {
				$summen[] = array(
					'konto' => (int) $konto,
					'soll'  => $this->soll[ $konto ] ?? 0,
					'haben' => $this->haben[ $konto ] ?? 0,
				);
			}
			$this->digests = array(
				'stand_digest'    => hash_final( $this->stand ),
				'buchungs_digest' => hash_final( $this->buchung ),
				'zeilen'          => $this->buchungen,
				'summen'          => $summen,
			);
		}
		return $this->digests;
	}

	/**
	 * Das Ende der Datei: ihr SHA-256, ihre Laenge, ihre Zeilen und wo ihre Teile beginnen.
	 *
	 * @return array{sha256: string, bytes: int, zeilen_gesamt: int, teile: array<int, array<string, mixed>>}
	 *
	 * @throws \LogicException Wenn die Datei schon zu Ende ist.
	 */
	public function ende(): array {
		$alles = $this->alles_offen();
		if ( null === $alles ) {
			throw new \LogicException( 'Month state: ended twice.' );
		}
		$this->alles = null;
		return array(
			'sha256'        => hash_final( $alles ),
			'bytes'         => $this->bytes,
			'zeilen_gesamt' => $this->nummer,
			'teile'         => $this->teile,
		);
	}

	/**
	 * Der Text, ueber den der Buchungs-Digest einer Zeile geht.
	 *
	 * @param array<string, mixed> $b Die Buchungswerte, wie `Draht::b()` sie baut.
	 */
	public static function buchungstext( array $b ): string {
		$teile = array();
		foreach ( Draht::FELDER as $feld ) {
			$wert    = $b[ $feld ] ?? null;
			$teile[] = null === $wert ? "\u{0000}" : (string) $wert;
		}
		return implode( "\u{001F}", $teile ) . "\u{001E}";
	}

	/**
	 * Eine Buchungszeile in Digest und Summen.
	 *
	 * @param array<string, mixed> $b Die Buchungswerte.
	 */
	private function buchung_dazu( array $b ): void {
		hash_update( $this->buchung, self::buchungstext( $b ) );
		++$this->buchungen;
		$betrag = (int) $b['amount_cents'];
		$konto  = (int) $b['account'];
		$gegen  = (int) $b['contra_account'];
		if ( 'S' === $b['debit_credit'] ) {
			$this->soll[ $konto ]  = ( $this->soll[ $konto ] ?? 0 ) + $betrag;
			$this->haben[ $gegen ] = ( $this->haben[ $gegen ] ?? 0 ) + $betrag;
			return;
		}
		$this->haben[ $konto ] = ( $this->haben[ $konto ] ?? 0 ) + $betrag;
		$this->soll[ $gegen ]  = ( $this->soll[ $gegen ] ?? 0 ) + $betrag;
	}

	/**
	 * Der Gesamt-Digest, solange die Datei offen ist.
	 */
	private function alles_offen(): ?\HashContext {
		return $this->alles;
	}
}
