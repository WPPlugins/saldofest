<?php
/**
 * Stored plugin<->SaaS connection (Blaupause 4.4, secret storage 7.4).
 *
 * @package Saldofest
 */

declare(strict_types=1);

namespace Saldofest\Sync;

use Saldofest\Log;

defined( 'ABSPATH' ) || exit;

/**
 * Option saldofest_connection: site_id plus the site token encrypted at rest.
 * Key = HKDF-SHA256 from wp_salt('auth') with info "saldofest/v1",
 * cipher AES-256-GCM, fresh nonce per write (Blaupause 7.4). Honest
 * protection class (LGP-0313-002): it guards a dump of the DATABASE ALONE, and
 * only while AUTH_KEY and AUTH_SALT stand as own values in wp-config.php.
 * Without them WordPress keeps the salts in the database itself, and a full
 * backup carries the files too - in both cases the key travels with the
 * dump. A host or backup in the wrong hands can recover the token. It is not
 * limited to push and fetch: with the same signature it replaces the booking
 * settings of this shop in the service (accounts, chart, consultant and
 * client number), rotates the token - the real shop is locked out 24 h later -
 * and disconnects the shop (Paket 2, Schritt 7.7, LGP-0225-010). After a lost
 * or leaked backup, revoke the token in the app (Einstellungen -> Shops).
 */
final class Connection {

	private const OPTION = 'saldofest_connection';
	/**
	 * Die zuletzt verbundene Site - bleibt nach „Verbindung trennen“ stehen (Paket 2, Schritt 5.8a; LGP-5153-014).
	 * Für sie merkt das Plugin weiter vor, was es schuldet; verbindet dieselbe Site wieder, geht es los.
	 */
	public const OPTION_LETZTE_SITE = 'saldofest_letzte_site';
	private const HKDF_INFO         = 'saldofest/v1';
	private const CIPHER            = 'aes-256-gcm';
	private const NONCE_BYTES       = 12;

	/** Wann der Schlüssel zuletzt unlesbar wurde - die letzten beiden Male (§5.4). */
	private const SCHLUESSEL_VERLOREN = 'saldofest_schluessel_verloren';

	public const STATUS_CONNECTED    = 'connected';
	public const STATUS_DISCONNECTED = 'disconnected';

	/**
	 * Der Grund im Datensatz, wenn ein bestätigter Umzug die Verbindung dieser
	 * Installation beendet hat (Bauplan „Richtiger Shop“, E6).
	 */
	public const REASON_MOVED = 'site_moved';

	/*
	 * Bis Schema 16 (Paket 2, Schritt 5.2) standen hier vier weitere Werte - Signatur abgelehnt, Plugin veraltet,
	 * angehalten, Dienst älter -, die das Token und die Warteschlange behielten. Sie sind Zustände der LEITUNG, nicht
	 * des Zugangs, und wohnen seither in `Leitung`, mit dem Urteil, das sie erzeugt hat, und dem ersten Auftreten als
	 * „seit“; ihre Sätze stehen in `Leitungsbild`, und die Zustandsmatrix der Oberflächen-Batterie zählt sie dort
	 * (`fixtures/claims/zustandsmatrix.json`, Phase E). Die Umwanderung alter Zeilen liest ihre Wörter selbst
	 * (`Leitung::umwandern()`).
	 */

	/**
	 * Whether a usable connection exists: a token that decrypts and a service
	 * that has not revoked it. A refused SIGNATURE does not make the token
	 * unusable - the shop clock does not invalidate a secret - so that state
	 * stays connected and keeps queueing and retrying (Befund A7-9).
	 *
	 * Und nur daheim (Bauplan „Richtiger Shop“, E3): Weicht die Installation
	 * von ihrer Heimat ab, ist sie nicht verbunden, bis ein Mensch gesagt hat,
	 * ob sie der echte Shop ist. Jeder, der sendet - Warteschlange,
	 * Tagesabgleich, Einstellungen, Bilder, Trennen, Deinstallation -, fragt
	 * genau hier; so hält die Pause auch einen Sender an, den es heute noch
	 * nicht gibt.
	 */
	public static function connected(): bool {
		$row = self::row();
		return null !== $row && self::STATUS_DISCONNECTED !== $row['status'] && null !== self::token()
			&& ! \Saldofest\Installation::angehalten();
	}

	/**
	 * Whether this shop was connected once and had its token revoked. The
	 * difference between this and "never connected" is the whole of Befund
	 * A7-9: the screen used to show the marketing teaser to a shop whose
	 * token had just been destroyed, as though it had never been set up.
	 */
	public static function disconnected(): bool {
		$row = self::row();
		return null !== $row && self::STATUS_DISCONNECTED === $row['status'];
	}

	/**
	 * Whether this shop is ENROLLED: a connection record exists and was not
	 * severed. Says nothing about whether the token can be read right now.
	 *
	 * Befund A10-02, und der Fund M3 aus [512] dahinter. `connected()` was
	 * the only question eleven places asked, and it is false when the token
	 * cannot be decrypted - so a rotation of the WordPress salts did not
	 * merely show the wrong screen, it switched off the queue, the daily
	 * comparison, the settings push, the image push AND the tombstone of a
	 * deleted order. The tombstone is the one that cannot be repaired later:
	 * an order that no longer exists cannot be looked up again.
	 *
	 * So the eleven places are split by what they actually mean. Whoever
	 * QUEUES asks this one - the data is local, it costs nothing to keep,
	 * and the daily comparison heals it after the reconnect. Whoever SENDS
	 * keeps asking `connected()`, because sending without a readable token
	 * is not possible.
	 */
	public static function enrolled(): bool {
		$row = self::row();
		return null !== $row && self::STATUS_DISCONNECTED !== $row['status'];
	}

	/**
	 * The third, nameless state (Befund A10-02): enrolled, not severed - and
	 * the stored token cannot be decrypted.
	 *
	 * Derived, never stored. It is a property of the ENVIRONMENT (the
	 * WordPress salts), not of the row: put the same database on a host
	 * whose salts are intact and the connection works again. A stored flag
	 * would outlive its own cause.
	 */
	public static function token_unreadable(): bool {
		// Nur daheim und an der eigenen Adresse (Bauplan „Richtiger Shop“):
		// Eine Kopie unter anderer Adresse bekommt ihr Token absichtlich nicht,
		// und der Satz „die Sicherheitsschlüssel haben sich geändert“ wäre
		// dort falsch - sie hat ihren eigenen Hinweis (LGP-0422-005).
		return self::enrolled() && ! \Saldofest\Installation::angehalten() && ! self::an_anderer_adresse() && null === self::token();
	}

	/**
	 * Ob das gespeicherte Token an einer anderen Adresse hängt als der, unter
	 * der diese Installation läuft (Bauplan „Richtiger Shop“, E2).
	 *
	 * Eine Zeile ohne Adresse (gespeichert vor dem 11.10.2026) hängt an
	 * keiner; über sie entscheidet allein die Entschlüsselung.
	 */
	public static function an_anderer_adresse(): bool {
		$row  = self::row();
		$hier = \Saldofest\Installation::schluessel();
		return null !== $row && '' !== $row['adresse'] && $hier !== $row['adresse'];
	}

	/**
	 * The F-P05 sentence, verbatim from Blaupause 6.1 - Zustand Z1, nach einem
	 * bestätigten Umzug Z2 (Zustandsliste §1.3).
	 *
	 * Befund 6-4: three surfaces show connection states - the global notice,
	 * the Abgleich tab and the settings form - and each carried its own
	 * wording or none at all. 6.1 calls this column the "Kernsatz, woertlich";
	 * a sentence that exists three times is three sentences. Since the
	 * 12.10.2026 every surface shows it through `Leitungsbild::satz()`.
	 */
	public static function disconnected_sentence(): string {
		// E6: nach einem bestätigten Umzug sagt der Satz, was geschah - und wie
		// es zurückgeht, falls diese Installation der echte Shop ist.
		$nach = self::umgezogen_nach();
		if ( null !== $nach ) {
			return '' === $nach
				? __( 'In Ihrem Saldofest-Konto wurde ein Umzug dieses Shops an eine neue Adresse bestätigt. Diese Installation überträgt deshalb nichts mehr. Ist das hier Ihr echter Shop, verbinden Sie ihn unter Abgleich neu – dann gilt wieder diese Adresse.', 'saldofest' )
				: sprintf(
					/* translators: %s: the shop's new address */
					__( 'In Ihrem Saldofest-Konto wurde ein Umzug dieses Shops bestätigt: Er ist jetzt unter %s verbunden. Diese Installation überträgt deshalb nichts mehr. Ist das hier Ihr echter Shop – war die neue Adresse etwa eine Testumgebung –, verbinden Sie ihn unter Abgleich neu; dann gilt wieder diese Adresse.', 'saldofest' ),
					$nach
				);
		}
		// Paket 2, Schritt 5.2 (Z1, LGP-0421-018): Der Satz nennt, was wirklich geschah. Hat vorher eine Erneuerung den
		// Shop nicht erreicht, ist sie der Grund - der alte Schlüssel lief nach 24 Stunden ab (Zustandsliste Z1, Z6).
		$marke = Leitung::erneuerung();
		if ( null !== $marke ) {
			return sprintf(
				/* translators: %s: date and time of the renewal attempt */
				__( 'Die Verbindung zu Ihrem Saldofest-Konto ist getrennt: Die Erneuerung des Zugangsschlüssels vom %s hat diesen Shop nicht erreicht, und der alte Schlüssel ist inzwischen abgelaufen. Alles im Shop funktioniert weiter. Verbinden Sie den Shop neu, um die Übertragung fortzusetzen.', 'saldofest' ),
				\Saldofest\Format::zeitpunkt_de( $marke['versucht_am'] )
			);
		}
		return __( 'Die Verbindung zu Ihrem Saldofest-Konto ist getrennt – zum Beispiel, weil der Shop in der Saldofest-App entfernt wurde. Saldofest überträgt nichts mehr; alles im Shop funktioniert weiter. Verbinden Sie den Shop neu, um die Übertragung fortzusetzen.', 'saldofest' );
	}

	/**
	 * The F-P11 sentence, verbatim from Blaupause 6.1 - Zustand Z4, die Uhr,
	 * solange sie nicht gemessen ist (Zustandsliste §1.3).
	 *
	 * Bis zum 12.10.2026 sagte er „Ihre Zugangsdaten bleiben gültig“ - auch
	 * für einen Schlüssel, den der Dienst gar nicht mehr kannte
	 * (LGP-5153-007); der hat seither seinen eigenen Satz (Z3).
	 */
	public static function signature_rejected_sentence(): string {
		return __( 'Die Saldofest-App hat Anfragen dieses Shops wegen der Uhrzeit abgelehnt: Die Uhr Ihres Servers weicht vermutlich mehr als fünf Minuten ab. Es wird nichts übertragen; Ihre Bestellungen bleiben vorgemerkt. Bitten Sie Ihren Hoster, die Uhr des Servers per NTP zu stellen; danach läuft die Übertragung von selbst weiter.', 'saldofest' );
	}

	/**
	 * The F-P18 sentence, verbatim from Blaupause 6.1 - Zustand L4.
	 *
	 * It has to name the cause, because the cause is invisible: nothing in
	 * the shop looks different, and the merchant has no reason to connect
	 * "my security plugin rotated the keys last night" with "the Abgleich
	 * tab is showing me the sales page again".
	 */
	public static function key_unreadable_sentence(): string {
		// Bauplan „Richtiger Shop“: Umzug und Kopie haben jetzt ihre eigene
		// Frage (`InstallationHinweis`) - dieser Satz gilt nur noch für
		// dieselbe Adresse mit neuen Salzen, und Neuverbinden ist dort
		// derselbe Shop.
		$satz = __( 'Die Sicherheitsschlüssel dieser WordPress-Installation haben sich geändert – zum Beispiel durch ein Sicherheits-Plugin oder eine neu eingespielte wp-config.php. Saldofest kann seinen Zugangsschlüssel deshalb nicht mehr lesen und überträgt nichts; Ihre Bestellungen werden weiter vorgemerkt. Verbinden Sie den Shop neu – es bleibt derselbe Shop in Ihrem Saldofest-Konto.', 'saldofest' );
		return self::schluessel_oft_verloren() && ! defined( 'SALDOFEST_SCHLUESSEL' )
			? $satz . ' ' . sprintf(
				/* translators: %s: a line of PHP code for wp-config.php (do not translate) */
				__( 'Das ist binnen 30 Tagen schon das zweite Mal. Wechselt ein Sicherheits-Plugin die Schlüssel regelmäßig, kann die Person, die Ihren Server betreut, in der wp-config.php einen eigenen Saldofest-Schlüssel festlegen – %s mit einem langen Zufallswert statt der Pünktchen. Er bleibt, wenn die WordPress-Schlüssel wechseln.', 'saldofest' ),
				"define( 'SALDOFEST_SCHLUESSEL', '…' );"
			)
			: $satz;
	}

	/**
	 * Ob der Schlüssel binnen 30 Tagen zum zweiten Mal unlesbar wurde (§5.4).
	 */
	private static function schluessel_oft_verloren(): bool {
		$liste = get_option( self::SCHLUESSEL_VERLOREN, array() );
		if ( ! is_array( $liste ) || count( $liste ) < 2 ) {
			return false;
		}
		$zeiten = array_map( 'intval', array_slice( array_values( $liste ), -2 ) );
		return $zeiten[1] - $zeiten[0] <= 30 * DAY_IN_SECONDS;
	}

	/**
	 * Write the F-P18 line ONCE, not on every page view.
	 *
	 * The marker sits in the row, next to the state it describes, and it is
	 * cleared by `store()` - a shop that reconnects starts a new story.
	 */
	public static function note_token_unreadable(): void {
		$row = self::row();
		if ( null === $row || '' !== $row['unreadable_at'] ) {
			return;
		}
		$row['unreadable_at'] = (string) time();
		update_option( self::OPTION, $row, false );
		// §5.4: Wie oft es geschah, überlebt das Neuverbinden - beim zweiten Mal binnen 30 Tagen nennt der Satz die
		// Konstante, die es beendet.
		$vorher  = get_option( self::SCHLUESSEL_VERLOREN, array() );
		$liste   = is_array( $vorher ) ? array_values( array_filter( $vorher, 'is_numeric' ) ) : array();
		$liste[] = time();
		update_option( self::SCHLUESSEL_VERLOREN, array_slice( $liste, -2 ), false );
		Log::error(
			'F-P18',
			'The stored site token cannot be decrypted; the WordPress salts have changed.',
			array( 'reason' => 'salt_rotation' )
		);
	}

	/**
	 * When the unreadable token was first noticed, or null.
	 */
	public static function unreadable_since(): ?int {
		$row = self::row();
		return null === $row || '' === $row['unreadable_at'] ? null : (int) $row['unreadable_at'];
	}

	/**
	 * The stored state of the ACCESS: connected or disconnected, and for a
	 * disconnection its reason, the service's hint and since when. The state
	 * of the line - clock, version, account - is `Leitung::stand()` since
	 * schema 16.
	 *
	 * @return array{status: string, reason: string|null, hint: string|null, since: int|null}
	 */
	public static function state(): array {
		$row = self::row();
		return array(
			'status' => null === $row ? '' : $row['status'],
			'reason' => null === $row || '' === $row['reason'] ? null : $row['reason'],
			'hint'   => null === $row || '' === $row['hint'] ? null : $row['hint'],
			'since'  => null === $row || 0 === $row['stopped_at'] ? null : $row['stopped_at'],
		);
	}

	/**
	 * Ob dieser Server den Zugangsschlüssel verschlüsseln und lesen kann: OpenSSL mit AES-256-GCM (Zustandsliste L2).
	 *
	 * Ohne die Erweiterung endete `token()` bis zum 12.10.2026 mit einem fatalen Fehler - auf jeder Seite, die nach der
	 * Verbindung fragt. Geprüft wird sie seit [763] vor dem Verbinden (`VerbindenActions`) und hier.
	 */
	public static function kann_verschluesseln(): bool {
		return function_exists( 'openssl_encrypt' ) && function_exists( 'openssl_get_cipher_methods' )
			&& in_array( self::CIPHER, openssl_get_cipher_methods(), true );
	}

	/**
	 * Stored site UUID, or null.
	 */
	public static function site_id(): ?string {
		$row = self::row();
		return null === $row ? null : (string) $row['site_id'];
	}

	/**
	 * Decrypted plaintext token, or null when absent/undecryptable.
	 *
	 * Und null an jeder anderen Adresse als der, an der es gespeichert wurde
	 * (Bauplan „Richtiger Shop“, E2; LGP-6009-022): Eine Staging-Kopie mit
	 * derselben `wp-config.php` las es bis zum 11.10.2026 und signierte als
	 * der echte Shop. Jeder Sender braucht diese Methode - deshalb hält die
	 * Bindung auch einen Pfad an, der die Pause verfehlt. Ehrlich gesagt ist
	 * das Disziplin an einer Stelle, keine Kryptographie: Wer das Plugin
	 * absichtlich ändert, liest das Token auch in einer Kopie.
	 */
	public static function token(): ?string {
		$row = self::row();
		if ( null === $row || self::an_anderer_adresse() ) {
			return null;
		}
		if ( ! self::kann_verschluesseln() ) {
			return null; // L2: ohne OpenSSL kein Schlüssel - und kein fataler Fehler (LGP-0225-009).
		}
		$offen = self::oeffne( (string) $row['token_enc'] );
		return null === $offen ? null : $offen['plain'];
	}

	/**
	 * Das Token öffnen - mit jedem Schlüssel, den es gibt (Paket 2, Schritt 5.2; §5.4, LGP-0225-016): dem eigenen aus
	 * `SALDOFEST_SCHLUESSEL` und dem aus den Salzen.
	 *
	 * @param string $versiegelt Das gespeicherte, versiegelte Token.
	 * @return array{plain: string, stelle: int}|null Das Token und welcher Schlüssel es öffnete, oder null.
	 */
	private static function oeffne( string $versiegelt ): ?array {
		$sealed = base64_decode( $versiegelt, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary AES-GCM payload stored in a text option; nothing is executed.
		if ( false === $sealed || strlen( $sealed ) <= self::NONCE_BYTES + 16 ) {
			return null;
		}
		$nonce  = substr( $sealed, 0, self::NONCE_BYTES );
		$tag    = substr( $sealed, self::NONCE_BYTES, 16 );
		$cipher = substr( $sealed, self::NONCE_BYTES + 16 );
		foreach ( self::keys() as $stelle => $key ) {
			$plain = openssl_decrypt( $cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag );
			if ( false !== $plain ) {
				return array(
					'plain'  => $plain,
					'stelle' => $stelle,
				);
			}
		}
		return null;
	}

	/**
	 * Ein Token, das nur der Schlüssel aus den Salzen öffnet, mit dem eigenen neu versiegeln (§5.4) - danach überlebt es
	 * einen Wechsel der Salze. Nicht in `token()`: Das liest auch auf jeder Seite, und eine Seite schreibt beim Anzeigen
	 * nichts (`PackageContractTest`). Gerufen am Anfang jeder Verwaltungsseite und jedes Sendelaufs.
	 */
	public static function versiegelung_auffrischen(): void {
		if ( count( self::keys() ) < 2 || ! self::kann_verschluesseln() || self::an_anderer_adresse() ) {
			return;
		}
		$row = self::row();
		if ( null === $row ) {
			return;
		}
		$offen = self::oeffne( (string) $row['token_enc'] );
		if ( null !== $offen && 0 !== $offen['stelle'] ) {
			self::neu_versiegeln( $row, $offen['plain'] );
		}
	}

	/**
	 * Ein Token, das nur der Schlüssel aus den Salzen öffnete, mit dem eigenen Schlüssel neu versiegeln.
	 *
	 * @param array<string, mixed> $row   Der Datensatz.
	 * @param string               $plain Das Token.
	 */
	private static function neu_versiegeln( array $row, string $plain ): void {
		$nonce  = random_bytes( self::NONCE_BYTES );
		$tag    = '';
		$cipher = openssl_encrypt( $plain, self::CIPHER, self::keys()[0], OPENSSL_RAW_DATA, $nonce, $tag );
		if ( false === $cipher ) {
			return;
		}
		$row['token_enc'] = base64_encode( $nonce . $tag . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary AES-GCM payload stored in a text option (Blaupause 7.4).
		update_option( self::OPTION, $row, false );
	}

	/**
	 * Persist a fresh connection (connect or rotation).
	 *
	 * @param string $site_id Site UUID from the server.
	 * @param string $token   Plaintext token (stored encrypted).
	 */
	public static function store( string $site_id, string $token ): void {
		// Bauplan „Richtiger Shop“, E2: Das Token hängt an der Adresse, an der
		// es gespeichert wird. Ohne lesbare Adresse wird es nicht gespeichert -
		// ein Token, das an keiner hängt, gälte in jeder Kopie. Eine
		// Installation ohne Akte hält ihre Heimat spätestens jetzt fest:
		// Verbinden ist der Augenblick, in dem sie zählt.
		\Saldofest\Installation::beobachten();
		$adresse = \Saldofest\Installation::schluessel();
		if ( null === $adresse ) {
			Log::error( 'sync_store', 'The stored shop address is not an address; connection not stored.' );
			return;
		}
		if ( ! self::kann_verschluesseln() ) {
			Log::error( 'sync_store', 'OpenSSL is missing; connection not stored.' );
			return;
		}
		$nonce  = random_bytes( self::NONCE_BYTES );
		$tag    = '';
		$cipher = openssl_encrypt( $token, self::CIPHER, self::keys()[0], OPENSSL_RAW_DATA, $nonce, $tag );
		if ( false === $cipher ) {
			Log::error( 'sync_store', 'Token encryption failed; connection not stored.' );
			return;
		}
		update_option(
			self::OPTION,
			array(
				'site_id'    => $site_id,
				'token_enc'  => base64_encode( $nonce . $tag . $cipher ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary AES-GCM payload stored in a text option (Blaupause 7.4).
				'status'     => self::STATUS_CONNECTED,
				'created_at' => time(),
				'adresse'    => $adresse,
			),
			false
		);
		update_option( self::OPTION_LETZTE_SITE, $site_id, false );
		// Ein neuer Zugang beginnt eine neue Geschichte - auch eine offene Erneuerung (Z6) endet hier.
		Leitung::vergiss();
	}

	/**
	 * Die Site, für die dieses Plugin Arbeit vormerkt: die verbundene, sonst die zuletzt verbundene - oder null, wenn
	 * es nie verbunden war (Paket 2, Schritt 5.8a; LGP-5153-014).
	 *
	 * Bis zum 12.10.2026 hielt jedes Vormerken an `enrolled()` an: Nach „Verbindung trennen“ oder einem Widerruf
	 * entstand für eine gelöschte Bestellung kein Grabstein, und der Dienst buchte sie für immer weiter.
	 */
	public static function letzte_site(): ?string {
		$site = self::site_id();
		if ( null !== $site && '' !== $site ) {
			return $site;
		}
		$letzte = get_option( self::OPTION_LETZTE_SITE, '' );
		return is_string( $letzte ) && '' !== $letzte ? $letzte : null;
	}

	/**
	 * Unix timestamp the current token was stored, or null.
	 */
	public static function token_created_at(): ?int {
		$row = self::row();
		return null === $row ? null : (int) $row['created_at'];
	}

	/**
	 * F-P05: keep the record (site_id aids reconnect UX) but mark it dead.
	 * The token is destroyed here because the service says it is worthless.
	 *
	 * Bauplan „Richtiger Shop“, E6: Hat ein bestätigter Umzug das Token
	 * widerrufen, antwortet der Dienst `site_moved` mit der neuen Adresse. Der
	 * Zustand ist derselbe - getrennt, nichts wird mehr gesendet -, aber der
	 * Satz ein anderer: Er nennt den Umzug und den Weg zurück, falls DIESE
	 * Installation der echte Shop ist. Die alte Kennung bleibt, damit ein
	 * Neuverbinden von hier der Umzug zurück ist.
	 *
	 * @param string|null $hint           The service's own next step, if it sent one.
	 * @param string|null $umgezogen_nach The shop's new address after a confirmed move.
	 */
	public static function mark_disconnected( ?string $hint = null, ?string $umgezogen_nach = null ): void {
		$row = self::row();
		if ( null === $row ) {
			return;
		}
		$row['status']         = self::STATUS_DISCONNECTED;
		$row['token_enc']      = '';
		$row['reason']         = null === $umgezogen_nach ? 'token_revoked' : self::REASON_MOVED;
		$row['hint']           = null === $hint ? '' : $hint;
		$row['umgezogen_nach'] = null === $umgezogen_nach ? '' : $umgezogen_nach;
		$row['stopped_at']     = time();
		update_option( self::OPTION, $row, false );
		// Ohne Token gibt es keinen Dienstzustand mehr; die Marke einer Erneuerung bleibt für den Satz der Trennung.
		Leitung::frei();
	}

	/**
	 * Die Trennung, die eine Ablehnung des Dienstes bedeutet - `token_revoked`
	 * oder, nach einem bestätigten Umzug, `site_moved` mit der neuen Adresse.
	 * Ein Ort für alle Wege, die senden (Push, Abgleich, Einstellungen).
	 *
	 * @param array{code: int, body: mixed} $result Die Antwort des Dienstes.
	 */
	public static function mark_revoked_by( array $result ): void {
		$umzug = 'site_moved' === Client::error_code( $result );
		self::mark_disconnected(
			Client::error_hint( $result ),
			$umzug ? ( Client::error_detail( $result, 'adresse' ) ?? '' ) : null
		);
	}

	/**
	 * Wohin der Shop nach einem bestätigten Umzug verbunden ist - oder null.
	 */
	public static function umgezogen_nach(): ?string {
		$row = self::row();
		if ( null === $row || self::STATUS_DISCONNECTED !== $row['status'] || self::REASON_MOVED !== $row['reason'] ) {
			return null;
		}
		return $row['umgezogen_nach'];
	}

	/*
	 * Bis zum 12.10.2026 standen hier fünf Setter - `mark_signature_rejected()`, `mark_outdated()`, `mark_ahead()`,
	 * `mark_stopped()`, `mark_recovered()` -, und jeder Sender rief sie nach seiner eigenen Einordnung der Antwort. Seit
	 * Paket 2, Schritt 5.2 urteilt EINE Stelle über jede Antwort und hält den Zustand: `Leitung::antwort()`. Das Token
	 * bleibt in all diesen Zuständen, wie zuvor - die Leitung fasst die Zugangszeile nur bei einem Widerruf an
	 * (`mark_revoked_by()`).
	 */

	/**
	 * Remove the stored connection entirely (user-initiated disconnect). Die zuletzt verbundene Site bleibt
	 * (`letzte_site()`, Paket 2, Schritt 5.8a).
	 */
	public static function clear(): void {
		delete_option( self::OPTION );
		Leitung::vergiss();
	}

	/**
	 * Raw option row.
	 *
	 * Bis Schema 16 trug die Zeile auch die Dienstzustände (`signature_rejected`, `plugin_outdated`,
	 * `service_stopped`, `service_behind`) mit `cause`; die hält seither `Leitung`. Hier bleiben Zugang und
	 * Trennung: `reason`, `hint` und `stopped_at` beschreiben nur noch „getrennt“.
	 *
	 * @return array{site_id: string, token_enc: string, status: string, created_at: int, reason: string, hint: string, stopped_at: int, unreadable_at: string, adresse: string, umgezogen_nach: string}|null
	 */
	private static function row(): ?array {
		$row = get_option( self::OPTION, null );
		if ( ! is_array( $row ) || ! isset( $row['site_id'], $row['token_enc'], $row['status'] ) ) {
			return null;
		}
		return array(
			'site_id'        => (string) $row['site_id'],
			'token_enc'      => (string) $row['token_enc'],
			'status'         => (string) $row['status'],
			'created_at'     => (int) ( $row['created_at'] ?? 0 ),
			'reason'         => (string) ( $row['reason'] ?? '' ),
			'hint'           => (string) ( $row['hint'] ?? '' ),
			'stopped_at'     => (int) ( $row['stopped_at'] ?? 0 ),
			// Befund A10-02: der Zeitpunkt, an dem das unlesbare Token zum
			// ersten Mal auffiel. Eine Zeichenkette, damit "" fuer "noch nie"
			// steht und nicht mit dem Zeitstempel 0 verwechselt werden kann.
			'unreadable_at'  => (string) ( $row['unreadable_at'] ?? '' ),
			// Bauplan „Richtiger Shop“, E2: der Adressschlüssel, an dem das
			// Token hängt; leer bei einer Zeile von vor dem 11.10.2026.
			'adresse'        => (string) ( $row['adresse'] ?? '' ),
			// E6: wohin der Shop umgezogen ist, wenn ein Umzug die Verbindung
			// dieser Installation beendet hat; sonst leer.
			'umgezogen_nach' => (string) ( $row['umgezogen_nach'] ?? '' ),
		);
	}

	/**
	 * Die Schlüssel, in der Reihenfolge, in der sie gelten: zuerst der eigene, dann der aus den Salzen (7.4).
	 *
	 * Paket 2, Schritt 5.2 (§5.4, LGP-0225-016): Bis zum 12.10.2026 hing das Token allein an den WordPress-Salzen. Das
	 * schützt einen reinen Datenbank-Auszug - und machte Saldofest unvereinbar mit jedem Werkzeug, das die Salze
	 * planmäßig wechselt („Salt Shaker“: täglich, wöchentlich, monatlich): Nach jedem Wechsel stand die Übertragung, bis
	 * der Händler neu verband. Die Salze bleiben Schlüsselquelle und die Schutzklasse dieselbe; dazu kommt eine optionale
	 * Konstante in der wp-config.php - dieselbe Datei, dieselbe Schutzklasse -, die ein Wechsel der Salze nicht berührt.
	 *
	 * @return array<int, string>
	 */
	private static function keys(): array {
		$salze = hash_hkdf( 'sha256', wp_salt( 'auth' ), 32, self::HKDF_INFO );
		$eigen = defined( 'SALDOFEST_SCHLUESSEL' ) ? (string) SALDOFEST_SCHLUESSEL : '';
		return '' === $eigen ? array( $salze ) : array( hash_hkdf( 'sha256', $eigen, 32, self::HKDF_INFO ), $salze );
	}
}
