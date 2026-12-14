<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Customer;

use Itdatex\Mailguard\Installer;

/**
 * Persistenz-Layer fuer mg_customers.
 * Keine HTTP-Logik hier, nur DB-Operationen.
 */
final class Account {

	public const CONSENT_DECLINED = 'declined';

	public static function table() : string {
		global $wpdb;
		return $wpdb->prefix . Installer::TABLE_CUSTOMERS;
	}

	public static function find_by_email( string $email ) : ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE email = %s LIMIT 1',
			strtolower( trim( $email ) )
		), ARRAY_A );
		return $row ?: null;
	}

	public static function find_by_id( int $id ) : ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE id = %d LIMIT 1',
			$id
		), ARRAY_A );
		return $row ?: null;
	}

	public static function has_cloud_consent( int $id ) : bool {
		$row = self::find_by_id( $id );
		return $row !== null && ! empty( $row['cloud_consent_at'] );
	}

	public static function find_by_verification_token( string $token ) : ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE verification_token = %s LIMIT 1',
			$token
		), ARRAY_A );
		return $row ?: null;
	}

	public static function find_by_reset_token( string $token ) : ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE password_reset_token = %s LIMIT 1',
			self::reset_token_hash( $token )
		), ARRAY_A );
		return $row ?: null;
	}

	public static function create( string $email, string $password_hash, ?string $verification_token, int $verification_ttl_minutes = 1440 ) : int {
		global $wpdb;
		$expires = $verification_token ? gmdate( 'Y-m-d H:i:s', time() + $verification_ttl_minutes * 60 ) : null;
		$ok = $wpdb->insert( self::table(), [
			'email'                => strtolower( trim( $email ) ),
			'password_hash'        => $password_hash,
			'status'               => $verification_token ? 'pending' : 'active',
			'email_verified'       => $verification_token ? 0 : 1,
			'verification_token'   => $verification_token,
			'verification_expires' => $expires,
			// Wochenbericht ist Standard; abschaltbar unter Plan & Lizenz. Ohne Postfach wird nichts gesendet.
			'digest_frequency'     => 'weekly',
			'created_at'           => current_time( 'mysql', true ),
		], [ '%s', '%s', '%s', '%d', '%s', '%s', '%s' ] );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function mark_email_verified( int $id ) : void {
		global $wpdb;
		$wpdb->update( self::table(), [
			'email_verified'       => 1,
			'status'               => 'active',
			'verification_token'   => null,
			'verification_expires' => null,
		], [ 'id' => $id ], [ '%d', '%s', '%s', '%s' ], [ '%d' ] );
	}

	private static function reset_token_hash( string $token ) : string {
		return hash( 'sha256', 'itdatex-mailguard|reset|' . $token );
	}

	public static function set_password_reset_token( int $id, string $token, int $ttl_minutes = 60 ) : void {
		global $wpdb;
		$wpdb->update( self::table(), [
			'password_reset_token'   => self::reset_token_hash( $token ),
			'password_reset_expires' => gmdate( 'Y-m-d H:i:s', time() + $ttl_minutes * 60 ),
		], [ 'id' => $id ], [ '%s', '%s' ], [ '%d' ] );
	}

	public static function update_password( int $id, string $password_hash ) : void {
		global $wpdb;
		$wpdb->update( self::table(), [
			'password_hash'          => $password_hash,
			'password_reset_token'   => null,
			'password_reset_expires' => null,
		], [ 'id' => $id ], [ '%s', '%s', '%s' ], [ '%d' ] );
	}

	public static function touch_login( int $id ) : void {
		global $wpdb;
		$wpdb->update( self::table(), [ 'last_login_at' => current_time( 'mysql', true ) ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
	}

	public static function set_status( int $id, string $status ) : void {
		global $wpdb;
		$wpdb->update( self::table(), [ 'status' => $status ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
	}

	/**
	 * Manuelle Plan-Zuweisung durch den Site-Owner — ohne Stripe. Fuer
	 * Comp-Konten, Rechnungskunden oder Fixes nach verpassten Webhooks.
	 *
	 * plan_status wird auf 'active' gesetzt. imap_quota kommt aus dem
	 * Plan. llm_enabled respektiert den bestehenden Cloud-Consent — ohne
	 * Consent bleibt LLM off, selbst wenn der Plan es erlauben wuerde
	 * (siehe Webhook::update_customer_plan fuer denselben Guard).
	 *
	 * $grace_until_ts: Unix-Timestamp, ab dem der Plan als „auslaufend"
	 * gilt. null = unbegrenzt. Fuer befristete Freischaltungen oder
	 * Ratenzahlungen. Stripe-IDs werden bewusst NICHT gesetzt, damit ein
	 * spaeteres Stripe-Onboarding sauber bleibt.
	 */
	public static function set_plan_manual( int $id, array $plan, ?int $grace_until_ts = null ) : void {
		global $wpdb;
		$consent_at    = (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT cloud_consent_at FROM ' . self::table() . ' WHERE id = %d',
			$id
		) );
		$llm_effective = ! empty( $plan['llm_enabled'] ) && $consent_at !== '' && $consent_at !== '0' ? 1 : 0;
		$data = [
			'plan_slug'        => (string) $plan['slug'],
			'plan_status'      => 'active',
			'imap_quota'       => (int) $plan['imap_quota'],
			'llm_enabled'      => $llm_effective,
			'plan_grace_until' => $grace_until_ts ? gmdate( 'Y-m-d H:i:s', $grace_until_ts ) : null,
		];
		$wpdb->update( self::table(), $data, [ 'id' => $id ],
			[ '%s', '%s', '%d', '%d', '%s' ], [ '%d' ] );
	}

	/**
	 * Erteilt die Cloud-LLM-Einwilligung gem. Art. 6 Abs. 1 lit. a DSGVO.
	 * Speichert Zeitstempel + die Version des Consent-Wortlauts, der zum
	 * Zeitpunkt der Erteilung galt — damit bei späteren Text-Änderungen
	 * jederzeit beweisbar bleibt, welcher Wortlaut Grundlage war.
	 */
	public static function set_cloud_consent( int $id, string $text_version ) : void {
		global $wpdb;
		$wpdb->update( self::table(), [
			'cloud_consent_at'           => current_time( 'mysql', true ),
			'cloud_consent_text_version' => $text_version,
		], [ 'id' => $id ], [ '%s', '%s' ], [ '%d' ] );
	}

	/**
	 * Widerruft die Cloud-LLM-Einwilligung mit Wirkung für die Zukunft.
	 * llm_enabled wird automatisch auf 0 gesetzt — sonst würde der nächste
	 * Scan trotz Widerruf noch in die Cloud gehen. Die Version wird auf
	 * CONSENT_DECLINED gesetzt, damit die Abfrage nicht sofort wieder erscheint.
	 */
	public static function revoke_cloud_consent( int $id ) : void {
		global $wpdb;
		$wpdb->update( self::table(), [
			'cloud_consent_at'           => null,
			'cloud_consent_text_version' => self::CONSENT_DECLINED,
			'llm_enabled'                => 0,
		], [ 'id' => $id ], [ '%s', '%s', '%d' ], [ '%d' ] );
	}

	/**
	 * Admin-Listing mit Pagination + LIKE-Suche auf E-Mail.
	 */
	public static function list_paginated( int $page, int $per_page, string $search = '' ) : array {
		global $wpdb;
		$per_page = max( 1, min( 100, $per_page ) );
		$page     = max( 1, $page );
		$offset   = ( $page - 1 ) * $per_page;
		$where    = '1=1';
		$args     = [];
		if ( $search !== '' ) {
			$where  = 'email LIKE %s';
			$args[] = '%' . $wpdb->esc_like( strtolower( $search ) ) . '%';
		}
		$args[] = $per_page;
		$args[] = $offset;

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM " . self::table() . " WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d",
			$args
		), ARRAY_A );

		$total_args = $search !== '' ? [ '%' . $wpdb->esc_like( strtolower( $search ) ) . '%' ] : [];
		$total = (int) ( $search !== ''
			? $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM " . self::table() . " WHERE email LIKE %s", $total_args ) )
			: $wpdb->get_var( "SELECT COUNT(*) FROM " . self::table() ) );

		return [ 'items' => $rows ?: [], 'total' => $total ];
	}

	public static function counts_by_status() : array {
		global $wpdb;
		$t = self::table();
		return [
			'total'     => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ),
			'active'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status='active'" ),
			'pending'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status='pending'" ),
			'suspended' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status='suspended'" ),
		];
	}

	/**
	 * Komplett-Loeschung eines Customer-Datasets (kaskadiert).
	 * Aufrufer muss Berechtigung pruefen.
	 */
	private const CUSTOMER_SCOPED_TABLES = [
		\Itdatex\Mailguard\Installer::TABLE_RULES,
		\Itdatex\Mailguard\Installer::TABLE_UNSUBS,
		\Itdatex\Mailguard\Installer::TABLE_MESSAGES,
		\Itdatex\Mailguard\Installer::TABLE_IMAP_ACCOUNTS,
		\Itdatex\Mailguard\Installer::TABLE_IMAP_FOLDERS,
		\Itdatex\Mailguard\Installer::TABLE_ACTIONS,
		\Itdatex\Mailguard\Installer::TABLE_API_TOKENS,
		\Itdatex\Mailguard\Installer::TABLE_PUSH_DEVICES,
		\Itdatex\Mailguard\Installer::TABLE_WEB_SESSIONS,
		\Itdatex\Mailguard\Installer::TABLE_ATTACHMENTS,
		\Itdatex\Mailguard\Installer::TABLE_NOTIFICATIONS,
		\Itdatex\Mailguard\Installer::TABLE_BREACH_ALERTS,
		\Itdatex\Mailguard\Installer::TABLE_ERADICATE_DOMAINS,
		\Itdatex\Mailguard\Installer::TABLE_BLOCKED_TLDS,
		\Itdatex\Mailguard\Installer::TABLE_LLM_FEEDBACK,
		\Itdatex\Mailguard\Installer::TABLE_SENDER_TRUST,
		\Itdatex\Mailguard\Installer::TABLE_CONTENT_BLOCKS,
		\Itdatex\Mailguard\Installer::TABLE_POSTBOX_RULES,
		\Itdatex\Mailguard\Installer::TABLE_SHARED_RULE_OPTOUTS,
		\Itdatex\Mailguard\Installer::TABLE_TRUSTED_DEVICES,
		\Itdatex\Mailguard\Installer::TABLE_WEBAUTHN_CREDENTIALS,
	];

	/**
	 * Komplett-Loeschung eines Customer-Datasets. Audit-Log bleibt erhalten,
	 * die Zuordnung zum Kunden wird aber entfernt.
	 * Aufrufer muss Berechtigung pruefen.
	 */
	public static function purge( int $id ) : void {
		global $wpdb;
		foreach ( self::CUSTOMER_SCOPED_TABLES as $table ) {
			$wpdb->delete( $wpdb->prefix . $table, [ 'customer_id' => $id ] );
		}
		\Itdatex\Mailguard\Antiphish\CrowdDomains::purge_customer( $id );
		$audit = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_AUDIT_LOG;
		$wpdb->query( $wpdb->prepare( "UPDATE {$audit} SET customer_id = NULL WHERE customer_id = %d", $id ) );
		$wpdb->delete( self::table(), [ 'id' => $id ] );
		delete_transient( 'itdatex_mg_quota_' . $id );
		delete_transient( 'mg_2fa_pending_' . $id );
		delete_transient( 'mg_2fa_reset_' . $id );
	}
}
