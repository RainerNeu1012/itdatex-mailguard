<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Imap;

use Itdatex\Mailguard\Installer;
use Itdatex\Mailguard\Saas\Plans;

/**
 * Audit-Log für reversible IMAP-Server-Aktionen (Quarantäne-MOVE, Undo).
 * ALLE Queries tenant-scoped via customer_id.
 *
 * Aktionen sind absichtlich nicht in mg_messages eingebaut — sie sind
 * eigenständige Events, die auch dann sinnvoll bleiben, wenn die zugehörige
 * Mail-Row später gelöscht wird (z.B. nach Folder-Removal).
 */
final class Action {

	public const ACTION_QUARANTINE      = 'quarantine';
	public const ACTION_UNDO_QUARANTINE = 'undo_quarantine';
	public const ACTION_PURGE           = 'purge';

	public const STATUS_DONE   = 'done';
	public const STATUS_UNDONE = 'undone';
	public const STATUS_FAILED = 'failed';

	public const ACTOR_USER = 'user';
	public const ACTOR_AUTO = 'auto';

	public static function table() : string {
		global $wpdb;
		return $wpdb->prefix . Installer::TABLE_ACTIONS;
	}

	public static function find_for_customer( int $id, int $customer_id ) : ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE id = %d AND customer_id = %d LIMIT 1',
			$id, $customer_id
		), ARRAY_A );
		return $row ?: null;
	}

	public static function list_for_customer( int $customer_id, int $page = 1, int $per_page = 50, int $account_id = 0 ) : array {
		global $wpdb;
		$per_page = max( 1, min( 100, $per_page ) );
		$page     = max( 1, $page );
		$offset   = ( $page - 1 ) * $per_page;

		// Plan-Retention: Free-Plan sieht nur die letzten N Tage. Kostenpflichtige
		// Plans haben retention_days=0 → keine Filterung.
		$retention_days = Plans::customer_limit( $customer_id, 'actions_retention_days' );
		$retention_where = '';
		$retention_args  = [];
		if ( $retention_days > 0 ) {
			$retention_where = ' AND created_at >= %s';
			$retention_args[] = gmdate( 'Y-m-d H:i:s', time() - $retention_days * DAY_IN_SECONDS );
		}

		$scope    = $account_id > 0 ? ' AND account_id = %d' : '';
		$account_args = $account_id > 0 ? [ $account_id ] : [];

		$rows_args  = array_merge( [ $customer_id ], $account_args, $retention_args, [ $per_page, $offset ] );
		$count_args = array_merge( [ $customer_id ], $account_args, $retention_args );

		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE customer_id = %d' . $scope . $retention_where . ' ORDER BY id DESC LIMIT %d OFFSET %d',
			$rows_args
		), ARRAY_A );
		$total = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . self::table() . ' WHERE customer_id = %d' . $scope . $retention_where,
			$count_args
		) );
		return [
			'items'          => self::enrich_items( $customer_id, array_map( [ __CLASS__, 'public_view' ], $rows ?: [] ) ),
			'total'          => $total,
			'page'           => $page,
			'per_page'       => $per_page,
			'retention_days' => $retention_days > 0 ? $retention_days : null,
		];
	}

	public static function domain_of( string $addr ) : string {
		$pos = strrpos( $addr, '@' );
		return $pos === false ? '' : strtolower( substr( $addr, $pos + 1 ) );
	}

	/**
	 * Anzahl Quarantäne-Aktionen je Absender-Domain (inkl. wiederhergestellter, ohne fehlgeschlagene).
	 *
	 * @param string[] $domains
	 * @return array<string,int>
	 */
	public static function quarantine_domain_counts( int $customer_id, array $domains ) : array {
		global $wpdb;
		$domains = array_values( array_unique( array_filter( $domains, static fn( $d ) => $d !== '' ) ) );
		if ( ! $domains ) {
			return [];
		}
		$ph   = implode( ',', array_fill( 0, count( $domains ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT LOWER(SUBSTRING_INDEX(from_addr_snap, \'@\', -1)) AS d, COUNT(*) AS c FROM ' . self::table()
			. " WHERE customer_id = %d AND action = %s AND status IN ('done','undone')"
			. " AND LOWER(SUBSTRING_INDEX(from_addr_snap, '@', -1)) IN ({$ph}) GROUP BY d",
			array_merge( [ $customer_id, self::ACTION_QUARANTINE ], $domains )
		), ARRAY_A );
		$counts = [];
		foreach ( $rows ?: [] as $r ) {
			$counts[ (string) $r['d'] ] = (int) $r['c'];
		}
		return $counts;
	}

	private static function enrich_items( int $customer_id, array $items ) : array {
		global $wpdb;
		if ( ! $items ) {
			return $items;
		}

		$message_ids = array_values( array_unique( array_filter( array_map( static fn( $i ) => (int) $i['message_id'], $items ) ) ) );
		$messages    = [];
		if ( $message_ids ) {
			$ph   = implode( ',', array_fill( 0, count( $message_ids ), '%d' ) );
			$rows = $wpdb->get_results( $wpdb->prepare(
				'SELECT id, scan_reasons, body_preview FROM ' . Message::table() . " WHERE customer_id = %d AND id IN ({$ph})",
				array_merge( [ $customer_id ], $message_ids )
			), ARRAY_A );
			foreach ( $rows ?: [] as $r ) {
				$messages[ (int) $r['id'] ] = $r;
			}
		}

		$counts = self::quarantine_domain_counts( $customer_id, array_map( static fn( $i ) => self::domain_of( $i['from_addr_snap'] ), $items ) );

		foreach ( $items as $idx => $item ) {
			$msg     = $messages[ $item['message_id'] ] ?? null;
			$reasons = $msg && $msg['scan_reasons'] ? json_decode( (string) $msg['scan_reasons'], true ) : null;
			$domain  = self::domain_of( $item['from_addr_snap'] );

			$items[ $idx ]['scan_reasons']           = is_array( $reasons ) ? $reasons : [];
			$items[ $idx ]['body_preview']           = $msg ? (string) $msg['body_preview'] : '';
			$items[ $idx ]['from_domain']            = $domain;
			$items[ $idx ]['quarantine_domain_count'] = $counts[ $domain ] ?? 0;
		}
		return $items;
	}

	public static function create( array $data ) : int {
		global $wpdb;
		$ok = $wpdb->insert( self::table(), array_merge( [
			'status'     => self::STATUS_DONE,
			'created_at' => current_time( 'mysql', true ),
		], $data ) );
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	public static function mark_undone( int $id, int $customer_id ) : bool {
		global $wpdb;
		return (bool) $wpdb->update( self::table(),
			[ 'status' => self::STATUS_UNDONE, 'undone_at' => current_time( 'mysql', true ) ],
			[ 'id' => $id, 'customer_id' => $customer_id ]
		);
	}

	public static function mark_failed( int $id, int $customer_id, string $detail ) : bool {
		global $wpdb;
		return (bool) $wpdb->update( self::table(),
			[ 'status' => self::STATUS_FAILED, 'error_detail' => mb_substr( $detail, 0, 500 ) ],
			[ 'id' => $id, 'customer_id' => $customer_id ]
		);
	}

	public static function public_view( array $row ) : array {
		return [
			'id'                  => (int) $row['id'],
			'account_id'          => (int) $row['account_id'],
			'message_id'          => (int) $row['message_id'],
			'action'              => (string) $row['action'],
			'source_folder'       => (string) $row['source_folder'],
			'source_uid'          => (int) $row['source_uid'],
			'target_folder'       => (string) $row['target_folder'],
			'target_uid'          => (int) $row['target_uid'],
			'verdict_snap'        => (string) $row['verdict_snap'],
			'verdict_score_snap'  => $row['verdict_score_snap'] !== null ? (int) $row['verdict_score_snap'] : null,
			'subject_snap'        => (string) $row['subject_snap'],
			'from_addr_snap'      => (string) $row['from_addr_snap'],
			'status'              => (string) $row['status'],
			'actor'               => (string) ( $row['actor'] ?? self::ACTOR_USER ),
			'error_detail'        => $row['error_detail'] ?: null,
			'undo_until'          => $row['undo_until'] ?: null,
			'undone_at'           => $row['undone_at']  ?: null,
			'created_at'          => (string) $row['created_at'],
			'undo_available'      => self::is_undo_available( $row ),
		];
	}

	private static function is_undo_available( array $row ) : bool {
		if ( (string) $row['action'] !== self::ACTION_QUARANTINE ) {
			return false;
		}
		if ( (string) $row['status'] !== self::STATUS_DONE ) {
			return false;
		}
		$until = (string) ( $row['undo_until'] ?? '' );
		if ( $until === '' ) { return true; }
		return strtotime( $until . ' UTC' ) > time();
	}
}
