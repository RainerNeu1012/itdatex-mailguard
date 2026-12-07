<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Customer;

use Itdatex\Mailguard\Admin\Settings;

/**
 * Cookie-basierte Customer-Session. Signiertes Token (HMAC) — kein DB-Lookup pro Request.
 * Trennscharf von WP-Cookies, damit Site-Owner-Logins und Customer-Logins kollisionsfrei laufen.
 */
final class Session {

	public const COOKIE = 'itdatex_mg_session';

	/** Cache fuer den JTI des aktuellen Cookie-Requests (verify_session-Ergebnis). */
	private static ?string $current_jti = null;

	public static function start( int $customer_id ) : string {
		$ttl_days = max( 1, (int) Settings::get( 'session_ttl_days', 14 ) );
		$expires  = time() + $ttl_days * DAY_IN_SECONDS;
		$token    = Token::sign_session( $customer_id, $expires );
		self::write_cookie( $token, $expires );

		// Session-Tracking-Row anlegen. Fehler ignorieren — der Cookie-Login
		// funktioniert auch ohne Tabelle (fresh Install vor Migration).
		$payload = Token::verify_session( $token );
		if ( $payload && isset( $payload['jti'] ) ) {
			WebSession::insert( $customer_id, (string) $payload['jti'], $expires );
		}
		return $token;
	}

	/**
	 * Alle Sessions (Web + API-Tokens) eines Customers invalidieren.
	 * Wird nach Passwort-Change, 2FA-Enable/Disable/Reset gerufen.
	 */
	public static function destroy_all_for_customer( int $customer_id ) : int {
		$web = WebSession::revoke_all_for_customer( $customer_id );
		$api = ApiToken::revoke_all_for_customer( $customer_id );
		return $web + $api;
	}

	/**
	 * Alle Sessions ausser der aktuellen invalidieren. Die aktuelle erkennt
	 * sich am Cookie-JTI (Web) bzw. am Bearer-Token (App).
	 *
	 * @return array{web:int, api:int}
	 */
	public static function destroy_others_for_customer( int $customer_id ) : array {
		global $wpdb;
		$current_jti = self::current_jti();
		$hdr         = self::authorization_header();
		$access_hash = stripos( $hdr, 'Bearer ' ) === 0 ? hash( 'sha256', trim( substr( $hdr, 7 ) ) ) : '';

		$t    = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_WEB_SESSIONS;
		$now  = gmdate( 'Y-m-d H:i:s' );
		$web  = 0;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT jti, expires_at FROM {$t}
			 WHERE customer_id = %d AND revoked_at IS NULL AND jti != %s AND expires_at > %s",
			$customer_id, $current_jti, $now
		), ARRAY_A );
		foreach ( $rows ?: [] as $r ) {
			$exp = strtotime( (string) $r['expires_at'] . ' UTC' );
			if ( $exp > time() ) {
				Token::blacklist_jti( (string) $r['jti'], $exp );
				$web++;
			}
		}
		if ( $web > 0 ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$t} SET revoked_at = %s
				 WHERE customer_id = %d AND revoked_at IS NULL AND jti != %s",
				$now, $customer_id, $current_jti
			) );
		}
		$api = ApiToken::revoke_all_for_customer( $customer_id, $access_hash );
		return [ 'web' => $web, 'api' => $api ];
	}

	public static function destroy() : void {
		// Aktuellen JTI aus dem Cookie ziehen — wenn wir hier stehen, ist er
		// (noch) im $_COOKIE — bevor wir ihn überschreiben.
		$token = (string) ( $_COOKIE[ self::COOKIE ] ?? '' );
		if ( $token !== '' ) {
			$payload = Token::verify_session( $token );
			if ( $payload && ! empty( $payload['jti'] ) ) {
				$jti = (string) $payload['jti'];
				Token::blacklist_jti( $jti, (int) $payload['expires_at'] );
				WebSession::revoke_by_jti( $jti );
			}
		}
		self::write_cookie( '', time() - 3600 );
	}

	public static function current_customer_id() : int {
		// 1) Bearer-Header hat Vorrang — App-Traffic laeuft immer per Authorization,
		//    nie via Cookie. Damit die Web-SPA und die App gleichzeitig funktionieren,
		//    fallen wir bei fehlendem Header auf den Cookie zurueck.
		$hdr = self::authorization_header();
		if ( $hdr !== '' && stripos( $hdr, 'Bearer ' ) === 0 ) {
			$token = trim( substr( $hdr, 7 ) );
			if ( $token !== '' ) {
				$cid = ApiToken::verify_access( $token );
				if ( $cid ) { return $cid; }
			}
		}

		// 2) Cookie-Session (Web-SPA)
		$token = $_COOKIE[ self::COOKIE ] ?? '';
		if ( ! is_string( $token ) || $token === '' ) {
			return 0;
		}
		$payload = Token::verify_session( $token );
		if ( ! $payload ) { return 0; }
		$cid = (int) $payload['customer_id'];
		$jti = (string) ( $payload['jti'] ?? '' );
		self::$current_jti = $jti;
		if ( $jti !== '' ) {
			WebSession::touch( $jti );
		}
		return $cid;
	}

	/** JTI der aktuellen Cookie-Session, falls verifiziert — sonst leerer String. */
	public static function current_jti() : string {
		if ( self::$current_jti !== null ) {
			return self::$current_jti;
		}
		self::current_customer_id();
		return (string) self::$current_jti;
	}

	private static function authorization_header() : string {
		// PHP-FPM/Apache/Nginx-Kombinationen liefern den Header unterschiedlich.
		if ( isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
			return (string) $_SERVER['HTTP_AUTHORIZATION'];
		}
		if ( isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
			return (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
		}
		if ( function_exists( 'apache_request_headers' ) ) {
			$hdrs = apache_request_headers();
			foreach ( $hdrs as $k => $v ) {
				if ( strcasecmp( $k, 'Authorization' ) === 0 ) {
					return (string) $v;
				}
			}
		}
		return '';
	}

	private static function write_cookie( string $value, int $expires ) : void {
		$secure = is_ssl();
		$args = [
			'expires'  => $expires,
			'path'     => '/',
			'domain'   => '',
			'secure'   => $secure,
			'httponly' => true,
			'samesite' => 'Lax',
		];
		// Sicher: setcookie mit Array-Optionen (PHP 7.3+).
		if ( ! headers_sent() ) {
			setcookie( self::COOKIE, $value, $args );
		}
		// Damit der aktuelle Request den neuen Wert sieht.
		$_COOKIE[ self::COOKIE ] = $value;
	}
}
