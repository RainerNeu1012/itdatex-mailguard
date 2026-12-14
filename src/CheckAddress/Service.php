<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\CheckAddress;

use Itdatex\Mailguard\Installer;
use Itdatex\Mailguard\Antiphish\Client as AntiphishClient;
use Itdatex\Mailguard\Antiphish\Signals;
use Itdatex\Mailguard\Customer\Account;
use Itdatex\Mailguard\Outbound\ResendClient;

/**
 * Pruefadresse: wer eine verdaechtige Mail an check@… weiterleitet, bekommt eine
 * Einschaetzung mit Begruendung zurueck. Offen auch fuer Nicht-Kunden.
 *
 * Ablauf: Postfix -> Intake-Skript (MIME-Parsing, SPF/DKIM des Einsenders) ->
 * POST /check/intake mit Shared Secret -> handle().
 *
 * Schutzregeln:
 *  - Antwort NUR an authentifizierte Einsender (DKIM oder SPF passend zur From-
 *    Domain). Sonst koennte jeder mit gefaelschtem Absender Dritte von uns
 *    anschreiben lassen (Backscatter).
 *  - Keine Antwort auf automatische Mails, Listen, Bounces, eigene Domains.
 *  - Limit pro Einsender und gesamt pro Tag.
 *  - Der Inhalt wird nicht gespeichert; das Log haelt nur einen HMAC der
 *    Einsender-Adresse, Urteil und Zeitpunkt (90 Tage).
 *  - Kein Cloud-LLM: Nicht-Kunden haben nicht eingewilligt.
 */
final class Service {

	public const OPTION_SECRET   = 'itdatex_mailguard_check_secret';
	public const LIMIT_GUEST     = 5;
	public const LIMIT_CUSTOMER  = 30;
	public const LIMIT_GLOBAL    = 300;
	public const RETENTION_DAYS  = 90;
	private const OWN_DOMAINS    = [ 'itdatex.support' ];

	public static function register_routes() : void {
		register_rest_route( 'itdatex-mailguard/v1', '/check/intake', [
			'methods'             => 'POST',
			'permission_callback' => [ __CLASS__, 'permit' ],
			'callback'            => [ __CLASS__, 'rest_intake' ],
		] );
	}

	public static function permit( \WP_REST_Request $req ) : bool {
		$secret = (string) get_option( self::OPTION_SECRET, '' );
		$given  = (string) $req->get_header( 'x-mg-intake-secret' );
		return strlen( $secret ) >= 32 && $given !== '' && hash_equals( $secret, $given );
	}

	public static function rest_intake( \WP_REST_Request $req ) : \WP_REST_Response {
		$in  = (array) $req->get_json_params();
		$res = self::handle( $in );
		return new \WP_REST_Response( $res, 200 );
	}

	public static function address() : string {
		return (string) \Itdatex\Mailguard\Admin\Settings::get( 'check_address', 'check@itdatex.support' );
	}

	/**
	 * Reine Entscheidung ohne Seiteneffekte: antworten, Hilfe schicken oder verwerfen.
	 *
	 * @return array{action:string,why:string,to:string}
	 */
	public static function decide( array $in ) : array {
		$fwd  = (array) ( $in['fwd'] ?? [] );
		$from = strtolower( trim( (string) ( $fwd['from_addr'] ?? '' ) ) );
		$env  = strtolower( trim( (string) ( $in['sender'] ?? '' ) ) );
		$drop = static fn( string $why ) => [ 'action' => 'drop', 'why' => $why, 'to' => '' ];

		if ( $env === '' ) { return $drop( 'bounce' ); }
		if ( ! is_email( $from ) ) { return $drop( 'no_from' ); }
		if ( ! empty( $fwd['auto'] ) ) { return $drop( 'automatic' ); }
		$local = (string) strstr( $from, '@', true );
		if ( preg_match( '/^(mailer-daemon|postmaster|no-?reply|do-?not-?reply|bounces?|abuse|noc|root)([+._-]|$)/', $local ) ) { return $drop( 'role_address' ); }
		$from_reg = Signals\SenderContentMismatch::registrable( (string) substr( strrchr( $from, '@' ), 1 ) );
		if ( $from_reg === '' ) { return $drop( 'no_from' ); }
		if ( in_array( $from_reg, self::OWN_DOMAINS, true ) ) { return $drop( 'own_domain' ); }

		// Authentifizierung des Einsenders, an die From-Domain gebunden (wie DMARC).
		$ok = false;
		foreach ( (array) ( $in['dkim_domains'] ?? [] ) as $d ) {
			if ( is_string( $d ) && Signals\SenderContentMismatch::registrable( strtolower( $d ) ) === $from_reg ) { $ok = true; break; }
		}
		if ( ! $ok && ( $in['spf'] ?? '' ) === 'pass' ) {
			$spf_reg = Signals\SenderContentMismatch::registrable( strtolower( (string) ( $in['spf_domain'] ?? '' ) ) );
			$ok      = $spf_reg !== '' && $spf_reg === $from_reg;
		}
		if ( ! $ok ) { return $drop( 'unauthenticated' ); }

		$mode = (string) ( ( $in['target'] ?? [] )['mode'] ?? 'none' );
		return [ 'action' => $mode === 'none' ? 'reply_help' : 'reply_verdict', 'why' => 'ok', 'to' => $from ];
	}

	/** @return array{ok:bool,outcome:string,verdict?:string,score?:int} */
	public static function handle( array $in ) : array {
		$d = self::decide( $in );
		if ( $d['action'] === 'drop' ) {
			self::log( '', false, 'none', 'drop_' . $d['why'], '', 0 );
			return [ 'ok' => true, 'outcome' => 'drop_' . $d['why'] ];
		}
		$to          = $d['to'];
		$hash        = self::sender_hash( $to );
		$is_customer = self::is_customer_address( $to );
		$fwd         = (array) ( $in['fwd'] ?? [] );
		$target      = (array) ( $in['target'] ?? [] );
		$mode        = (string) ( $target['mode'] ?? 'none' );
		$thread      = [ 'in_reply_to' => (string) ( $fwd['message_id'] ?? '' ), 'references' => (string) ( $fwd['message_id'] ?? '' ) ];

		// Limits
		$limit = $is_customer ? self::LIMIT_CUSTOMER : self::LIMIT_GUEST;
		if ( self::count_recent( '' ) >= self::LIMIT_GLOBAL ) {
			self::log( $hash, $is_customer, $mode, 'drop_global_limit', '', 0 );
			return [ 'ok' => true, 'outcome' => 'drop_global_limit' ];
		}
		if ( self::count_recent( $hash ) >= $limit ) {
			if ( self::count_recent( $hash, 'limit_notice' ) === 0 ) {
				$m = ReplyMail::limit( $limit, $is_customer );
				ResendClient::send( array_merge( $thread, [ 'to' => $to, 'subject' => $m['subject'], 'body_html' => $m['html'], 'body_text' => $m['text'], 'from_name' => 'MailGuard' ] ) );
				self::log( $hash, $is_customer, $mode, 'limit_notice', '', 0 );
				return [ 'ok' => true, 'outcome' => 'limit_notice' ];
			}
			self::log( $hash, $is_customer, $mode, 'drop_sender_limit', '', 0 );
			return [ 'ok' => true, 'outcome' => 'drop_sender_limit' ];
		}

		if ( $d['action'] === 'reply_help' ) {
			$m   = ReplyMail::help( self::address() );
			$res = ResendClient::send( array_merge( $thread, [ 'to' => $to, 'subject' => $m['subject'], 'body_html' => $m['html'], 'body_text' => $m['text'], 'from_name' => 'MailGuard' ] ) );
			self::log( $hash, $is_customer, $mode, ! empty( $res['ok'] ) ? 'replied_help' : 'send_failed', '', 0 );
			return [ 'ok' => true, 'outcome' => ! empty( $res['ok'] ) ? 'replied_help' : 'send_failed' ];
		}

		$scan = self::scan( $target );
		$m    = ReplyMail::verdict( $scan, $target, $is_customer );
		$res  = ResendClient::send( array_merge( $thread, [ 'to' => $to, 'subject' => $m['subject'], 'body_html' => $m['html'], 'body_text' => $m['text'], 'from_name' => 'MailGuard' ] ) );
		$out  = ! empty( $res['ok'] ) ? 'replied' : 'send_failed';
		self::log( $hash, $is_customer, $mode, $out, $scan['verdict'], $scan['score'] );
		return [ 'ok' => true, 'outcome' => $out, 'verdict' => $scan['verdict'], 'score' => $scan['score'] ];
	}

	/**
	 * Prueft die weitergeleitete Mail ohne Kundenbezug: Scan-API plus die Signale,
	 * die ohne Postfach-Historie auskommen.
	 *
	 * @return array{verdict:string,score:int,reasons:array<int,array>,scan_ok:bool}
	 */
	public static function scan( array $target ) : array {
		$from_addr = strtolower( trim( (string) ( $target['from_addr'] ?? '' ) ) );
		$from_name = (string) ( $target['from_name'] ?? '' );
		$subject   = mb_substr( (string) ( $target['subject'] ?? '' ), 0, 500 );
		$body      = mb_substr( (string) ( $target['body'] ?? '' ), 0, 20000 );
		$reasons   = [];
		$score     = 0;
		$scan_ok   = false;

		$res = AntiphishClient::scan_email( [
			'subject'   => $subject,
			'body'      => $body,
			'from_addr' => $from_addr !== '' ? $from_addr : null,
			'allow_llm' => false,
		] );
		if ( ! is_wp_error( $res ) && (int) ( $res['status'] ?? 500 ) < 400 && is_array( $res['body'] ?? null ) ) {
			$scan_ok = true;
			$score   = (int) ( $res['body']['score'] ?? 0 );
			$reasons = is_array( $res['body']['reasons'] ?? null ) ? $res['body']['reasons'] : [];
		}
		$add = static function ( ?array $r ) use ( &$reasons, &$score ) : void {
			if ( $r ) { $reasons[] = $r; $score += (int) ( $r['score'] ?? 0 ); }
		};

		if ( $from_addr !== '' ) {
			$dom = (string) substr( (string) strrchr( $from_addr, '@' ), 1 );
			if ( $dom !== '' ) {
				$mx = @dns_get_record( $dom, DNS_MX );
				$a  = @dns_get_record( $dom, DNS_A );
				if ( is_array( $mx ) && is_array( $a ) && ! $mx && ! $a ) {
					$add( [ 'rule' => 'unresolvable_sender_domain', 'description' => sprintf( 'Die Absender-Domain "%s" existiert im DNS nicht und kann keine Antwort empfangen.', $dom ), 'score' => 40 ] );
				}
			}
			$spoof = Signals\DisplayNameSpoof::check( $from_name, $from_addr );
			$add( $spoof );
			if ( ! $spoof ) {
				$add( Signals\SenderContentMismatch::check( $from_name, $from_addr, $subject, $body, '', [], time() ) );
			}
			$add( Signals\HomographDomain::check( $from_addr ) );
			$add( Signals\YoungDomain::check( $from_addr ) );
			$auth = (array) ( $target['auth'] ?? [] );
			if ( $auth ) {
				foreach ( Signals\AuthHeaders::check( (string) wp_json_encode( $auth ), $from_addr ) as $r ) { $add( $r ); }
			}
		}
		$add( Signals\UrlShortener::check( $body ) );
		foreach ( Signals\UrlhausCheck::reasons_for_body( $body ) as $r ) { $add( $r ); }

		$score   = max( 0, min( 100, $score ) );
		$verdict = $score >= 70 ? 'dangerous' : ( $score >= 30 ? 'suspicious' : 'clean' );
		return [ 'verdict' => $verdict, 'score' => $score, 'reasons' => $reasons, 'scan_ok' => $scan_ok ];
	}

	/** Kunde = Login-Adresse oder Adresse eines verbundenen Postfachs. */
	public static function is_customer_address( string $addr ) : bool {
		global $wpdb;
		if ( Account::find_by_email( $addr ) ) { return true; }
		return (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . $wpdb->prefix . Installer::TABLE_IMAP_ACCOUNTS . ' WHERE LOWER(username) = %s',
			strtolower( $addr )
		) ) > 0;
	}

	// ---- Log / Limits

	public static function sender_hash( string $addr ) : string {
		return hash_hmac( 'sha256', strtolower( trim( $addr ) ), wp_salt( 'auth' ) );
	}

	/** Antworten der letzten 24h: fuer einen Einsender ('' = alle), optional nur ein Outcome. */
	private static function count_recent( string $hash, string $outcome = '' ) : int {
		global $wpdb;
		$t     = $wpdb->prefix . Installer::TABLE_CHECK_LOG;
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$sql   = "SELECT COUNT(*) FROM {$t} WHERE created_at >= %s";
		$args  = [ $since ];
		if ( $outcome !== '' ) { $sql .= ' AND outcome = %s'; $args[] = $outcome; }
		else { $sql .= " AND outcome IN ('replied','replied_help','send_failed')"; }
		if ( $hash !== '' ) { $sql .= ' AND sender_hash = %s'; $args[] = $hash; }
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $args ) );
	}

	private static function log( string $hash, bool $is_customer, string $mode, string $outcome, string $verdict, int $score ) : void {
		global $wpdb;
		$t = $wpdb->prefix . Installer::TABLE_CHECK_LOG;
		$wpdb->insert( $t, [
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			'sender_hash' => $hash,
			'is_customer' => $is_customer ? 1 : 0,
			'mode'        => mb_substr( $mode, 0, 12 ),
			'outcome'     => mb_substr( $outcome, 0, 32 ),
			'verdict'     => mb_substr( $verdict, 0, 12 ),
			'score'       => max( 0, min( 100, $score ) ),
		] );
		if ( random_int( 1, 50 ) === 1 ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS ) ) );
		}
	}
}
