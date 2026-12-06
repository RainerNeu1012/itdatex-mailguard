<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Antiphish;

use Itdatex\Mailguard\Admin\Settings;
use Itdatex\Mailguard\Installer;

/**
 * Kontoübergreifendes Domain-Signal aus Blacklist-Regeln.
 *
 * Gespeichert wird nur (Domain, Kunden-ID) — keine Adresse, kein Mail-Inhalt.
 * Ein Signal greift erst ab MIN_CUSTOMERS verschiedenen Kunden und nur wenn
 * crowd_domains_enabled = 1. Freemail- und Provider-Domains sind ausgeschlossen,
 * sonst würde eine Blockade von gmail.com alle Gmail-Nutzer treffen.
 */
final class CrowdDomains {

	public const MIN_CUSTOMERS = 3;
	public const SCORE         = 15;

	private const EXCLUDED_DOMAINS = [
		'gmail.com', 'googlemail.com', 'outlook.com', 'outlook.de', 'hotmail.com', 'hotmail.de',
		'live.com', 'live.de', 'msn.com', 'yahoo.com', 'yahoo.de', 'gmx.de', 'gmx.net', 'gmx.at',
		'gmx.ch', 'gmx.com', 'web.de', 't-online.de', 'freenet.de', 'mail.de', 'protonmail.com',
		'proton.me', 'posteo.de', 'posteo.net', 'yandex.com', 'icloud.com', 'me.com', 'aol.com',
		'bluewin.ch', 'online.de', 'arcor.de', 'vodafone.de', 'kabelmail.de', 'zoho.com',
	];

	public static function table() : string {
		global $wpdb;
		return $wpdb->prefix . Installer::TABLE_CROWD_DOMAINS;
	}

	public static function enabled() : bool {
		return (int) Settings::get( 'crowd_domains_enabled', 0 ) === 1;
	}

	public static function domain_of( string $value ) : string {
		$value = strtolower( trim( $value ) );
		$at    = strrpos( $value, '@' );
		$domain = $at === false ? $value : substr( $value, $at + 1 );
		return ltrim( $domain, '.' );
	}

	private static function is_usable( string $domain ) : bool {
		return preg_match( '/^(?=.{4,190}$)([a-z0-9-]+\.)+[a-z]{2,63}$/', $domain ) === 1
			&& ! in_array( $domain, self::EXCLUDED_DOMAINS, true );
	}

	public static function record_blacklist( int $customer_id, string $pattern ) : void {
		if ( ! self::enabled() ) { return; }
		$domain = self::domain_of( $pattern );
		if ( ! self::is_usable( $domain ) ) { return; }
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			'INSERT IGNORE INTO ' . self::table() . ' (domain, customer_id, created_at) VALUES (%s, %d, %s)',
			$domain,
			$customer_id,
			current_time( 'mysql', true )
		) );
	}

	public static function forget( int $customer_id, string $pattern ) : void {
		$domain = self::domain_of( $pattern );
		if ( ! self::is_usable( $domain ) ) { return; }
		global $wpdb;
		$still_listed = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . \Itdatex\Mailguard\Rules\Rule::table() . '
			 WHERE customer_id = %d AND kind = %s AND (LOWER(pattern) IN (%s, %s) OR LOWER(pattern) LIKE %s)',
			$customer_id,
			'blacklist',
			$domain,
			'.' . $domain,
			'%@' . $wpdb->esc_like( $domain )
		) );
		if ( $still_listed > 0 ) { return; }
		$wpdb->delete( self::table(), [ 'domain' => $domain, 'customer_id' => $customer_id ] );
	}

	public static function signal_for( string $from_addr ) : ?array {
		if ( ! self::enabled() ) { return null; }
		$domain = self::domain_of( $from_addr );
		if ( ! self::is_usable( $domain ) ) { return null; }
		global $wpdb;
		$customers = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . self::table() . ' WHERE domain = %s',
			$domain
		) );
		if ( $customers < self::MIN_CUSTOMERS ) { return null; }
		return [
			'rule'        => 'crowd_domain',
			'description' => 'Absender-Domain wird von mehreren MailGuard-Nutzern blockiert.',
			'score'       => self::SCORE,
		];
	}

	public static function purge_customer( int $customer_id ) : void {
		global $wpdb;
		$wpdb->delete( self::table(), [ 'customer_id' => $customer_id ] );
	}
}
