<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Antiphish;

use Itdatex\Mailguard\Installer;

/**
 * Sender-Trust-Score: pro (customer_id, from_addr) akkumuliert MailGuard
 * jedes verwertbare Nutzer-Signal (Received-Count, Whitelist/Blacklist-
 * Klicks, Auto-Quarantaenen-Undo/Purge). ScanService liest daraus einen
 * negativen Score und laesst bekannte Absender selbst bei
 * suspicious-Verdict des LLM nicht mehr auto-quarantaenisieren.
 *
 * Design:
 *  - Signale werden idempotent hochgezaehlt; jede record_*-Methode ist
 *    ein reines INSERT ... ON DUPLICATE KEY UPDATE, also aus jedem
 *    Aufrufpfad heraus sicher (Pull, Rules, Quarantine).
 *  - Domain-Aggregate werden zur Read-Zeit berechnet (kein Denormalize),
 *    damit neue Sub-Absender einer bekannten Domain sofort Basis-Trust
 *    erben, ohne dass ein Cron neue Aggregate schreiben muss.
 *  - Score-Formel bewusst konservativ: max -60 aus reiner Historie —
 *    ein echter Phishing-Sender ohne Historie kann nicht ueber Trust
 *    "durchrutschen". ScanService clippt zusaetzlich, wenn hard signals
 *    (DNS-Fail/AV-Hit/Blacklist) da sind → dann greift Trust gar nicht.
 */
final class SenderTrust {

	public static function table() : string {
		global $wpdb;
		return $wpdb->prefix . Installer::TABLE_SENDER_TRUST;
	}

	private static function normalize_addr( string $addr ) : string {
		return mb_strtolower( trim( $addr ) );
	}

	private static function domain_of( string $addr ) : string {
		$pos = strrpos( $addr, '@' );
		return $pos === false ? '' : substr( $addr, $pos + 1 );
	}

	/**
	 * Zaehlt eine empfangene Mail hoch. Aufrufer: PullService beim Insert.
	 * $received_at optional — wir bevorzugen den Header-Zeitstempel, damit
	 * first_seen/last_seen realistisch bleiben und nicht am Fetch-Zeitpunkt
	 * kleben (Backfill wuerde sonst alle first_seen auf "heute" setzen).
	 */
	public static function record_received( int $customer_id, string $from_addr, ?string $received_at = null ) : void {
		$addr = self::normalize_addr( $from_addr );
		if ( $addr === '' ) { return; }
		$dom  = self::domain_of( $addr );
		$ts   = $received_at ?: current_time( 'mysql', true );
		self::upsert_delta( $customer_id, $addr, $dom, [
			'received_count' => 1,
		], $ts );
	}

	public static function record_whitelist( int $customer_id, string $from_addr ) : void {
		$addr = self::normalize_addr( $from_addr );
		if ( $addr === '' ) { return; }
		$dom  = self::domain_of( $addr );
		self::upsert_delta( $customer_id, $addr, $dom, [
			'whitelist_count' => 1,
		] );
	}

	/**
	 * Gegenstueck zu record_whitelist/record_blacklist: wird die Regel geloescht,
	 * darf ihr Vertrauens- bzw. Misstrauens-Bonus nicht fuer immer stehen bleiben.
	 */
	public static function forget_rule( int $customer_id, string $from_addr, string $kind ) : void {
		global $wpdb;
		$addr = self::normalize_addr( $from_addr );
		$col  = $kind === 'whitelist' ? 'whitelist_count' : ( $kind === 'blacklist' ? 'blacklist_count' : '' );
		if ( $addr === '' || $col === '' ) { return; }
		$wpdb->query( $wpdb->prepare(
			'UPDATE ' . self::table() . " SET {$col} = CASE WHEN {$col} > 0 THEN {$col} - 1 ELSE 0 END, updated_at = %s
			 WHERE customer_id = %d AND from_addr = %s",
			current_time( 'mysql', true ), $customer_id, $addr
		) );
	}

	public static function record_blacklist( int $customer_id, string $from_addr ) : void {
		$addr = self::normalize_addr( $from_addr );
		if ( $addr === '' ) { return; }
		$dom  = self::domain_of( $addr );
		self::upsert_delta( $customer_id, $addr, $dom, [
			'blacklist_count' => 1,
		] );
	}

	public static function record_quarantine_undo( int $customer_id, string $from_addr ) : void {
		$addr = self::normalize_addr( $from_addr );
		if ( $addr === '' ) { return; }
		$dom  = self::domain_of( $addr );
		self::upsert_delta( $customer_id, $addr, $dom, [
			'quarantine_undo_count' => 1,
		] );
	}

	public static function record_quarantine_kept( int $customer_id, string $from_addr ) : void {
		$addr = self::normalize_addr( $from_addr );
		if ( $addr === '' ) { return; }
		$dom  = self::domain_of( $addr );
		self::upsert_delta( $customer_id, $addr, $dom, [
			'quarantine_kept_count' => 1,
		] );
	}

	/**
	 * Zentraler Upsert: legt die Row bei Bedarf neu an (dann received=0 etc.),
	 * addiert die uebergebenen Delta-Werte, und aktualisiert last_seen/updated.
	 * Statt raw-SQL zu bauen benutzen wir wpdb->query() mit einer expliziten
	 * Column-Liste, damit nur die im $delta enthaltenen Counter erhoeht werden.
	 */
	private static function upsert_delta( int $customer_id, string $addr, string $dom, array $delta, ?string $seen_at = null ) : void {
		global $wpdb;
		$t = self::table();
		$seen_at = $seen_at ?: current_time( 'mysql', true );

		$col_names = [ 'customer_id', 'from_addr', 'from_domain',
			'received_count', 'whitelist_count', 'blacklist_count',
			'quarantine_undo_count', 'quarantine_kept_count',
			'first_seen_at', 'last_seen_at', 'updated_at' ];
		$now  = current_time( 'mysql', true );
		$values = [
			$customer_id,
			$addr,
			$dom,
			(int) ( $delta['received_count']        ?? 0 ),
			(int) ( $delta['whitelist_count']       ?? 0 ),
			(int) ( $delta['blacklist_count']       ?? 0 ),
			(int) ( $delta['quarantine_undo_count'] ?? 0 ),
			(int) ( $delta['quarantine_kept_count'] ?? 0 ),
			$seen_at,
			$seen_at,
			$now,
		];

		$update_parts = [];
		foreach ( [ 'received_count', 'whitelist_count', 'blacklist_count',
					'quarantine_undo_count', 'quarantine_kept_count' ] as $col ) {
			$inc = (int) ( $delta[ $col ] ?? 0 );
			if ( $inc !== 0 ) {
				$update_parts[] = "{$col} = {$col} + {$inc}";
			}
		}
		$update_parts[] = 'last_seen_at = GREATEST(last_seen_at, %s)';
		$values[]       = $seen_at;
		$update_parts[] = 'updated_at = %s';
		$values[]       = $now;

		$sql = $wpdb->prepare(
			"INSERT INTO {$t} (" . implode( ',', $col_names ) . ") "
			. 'VALUES (%d, %s, %s, %d, %d, %d, %d, %d, %s, %s, %s) '
			. 'ON DUPLICATE KEY UPDATE ' . implode( ', ', $update_parts ),
			...$values
		);
		$wpdb->query( $sql );
	}

	/**
	 * Liest Score fuer eine From-Adresse. Returns:
	 *  [
	 *    'score'   => int          negative Werte = trusted, positive = misstrauisch,
	 *    'signals' => string[],    Kurztexte fuer scan_reasons.description,
	 *    'row'     => array|null,  raw DB-Row wenn vorhanden, sonst null,
	 *  ]
	 *
	 * Formel:
	 *  - Adress-Trust:
	 *      received >= 10 → -10, >= 50 → -20 (kumulativ nicht)
	 *      whitelist_count >= 1 → -30
	 *      quarantine_undo_count → -20 pro Undo, max -40
	 *      quarantine_kept_count >= 2 → +30 (User bestaetigte Verdict)
	 *  - Domain-Trust (nur wenn Adress-Trust > -20, sonst wirkt eh schon):
	 *      SUM(received_count) fuer Domain >= 20 → -10 extra
	 *  - Untergrenze -60, damit LLM-dangerous nicht komplett kompensiert wird.
	 */
	public static function get_score( int $customer_id, string $from_addr ) : array {
		$addr = self::normalize_addr( $from_addr );
		if ( $addr === '' ) {
			return [ 'score' => 0, 'signals' => [], 'row' => null ];
		}
		$dom = self::domain_of( $addr );

		global $wpdb;
		$t = self::table();
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE customer_id = %d AND from_addr = %s LIMIT 1",
			$customer_id, $addr
		), ARRAY_A );

		$score   = 0;
		$signals = [];

		if ( $row ) {
			$received  = (int) $row['received_count'];
			$whitelist = (int) $row['whitelist_count'];
			$undo      = (int) $row['quarantine_undo_count'];
			$kept      = (int) $row['quarantine_kept_count'];

			if ( $received >= 50 ) {
				$score -= 20;
				$signals[] = sprintf( 'Stammabsender (%d fruehere Mails)', $received );
			} elseif ( $received >= 10 ) {
				$score -= 10;
				$signals[] = sprintf( 'Regelmaessiger Absender (%d fruehere Mails)', $received );
			}
			if ( $whitelist >= 1 ) {
				$score -= 30;
				$signals[] = 'als sicher markiert';
			}
			if ( $undo >= 1 ) {
				$boost = min( 40, 20 * $undo );
				$score -= $boost;
				$signals[] = sprintf( 'Auto-Quarantaene %s zurueckgeholt', $undo === 1 ? 'einmal' : $undo . 'x' );
			}
			if ( $kept >= 2 ) {
				$score += 30;
				$signals[] = sprintf( 'Auto-Quarantaene %dx bestaetigt (endgueltig geloescht)', $kept );
			}
		}

		if ( $dom !== '' && $score > -20 ) {
			$dom_received = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COALESCE(SUM(received_count),0) FROM {$t}
				 WHERE customer_id = %d AND from_domain = %s",
				$customer_id, $dom
			) );
			if ( $dom_received >= 20 ) {
				$score -= 10;
				$signals[] = sprintf( 'Bekannte Domain @%s (%d fruehere Mails)', $dom, $dom_received );
			}
		}

		// LLM-Feedback des Users zurueckfuehren. Semantik haengt vom damaligen
		// Verdict ab, nicht vom Thumbs allein:
		//   👍 auf "dangerous"/"suspicious"  = User bestaetigt: Absender ist bad
		//   👎 auf "dangerous"/"suspicious"  = User widerspricht: Absender ist OK
		//   👍 auf "clean"                   = User bestaetigt: Absender ist OK
		//   👎 auf "clean"                   = User widerspricht: Absender ist bad
		// Fenster: 90 Tage, damit ein alter Vote nicht ewig regiert. Gewichtung
		// bewusst konservativ (unter whitelist_count), damit zwei Faehl-Klicks
		// das Modell nicht komplett umdrehen koennen.
		$t_fb = $wpdb->prefix . Installer::TABLE_LLM_FEEDBACK;
		$fb   = $wpdb->get_row( $wpdb->prepare(
			"SELECT
				SUM(CASE WHEN (thumbs = 'up'   AND verdict_snap IN ('dangerous','suspicious'))
					   OR (thumbs = 'down' AND verdict_snap = 'clean')
					THEN 1 ELSE 0 END) AS confirms_bad,
				SUM(CASE WHEN (thumbs = 'down' AND verdict_snap IN ('dangerous','suspicious'))
					   OR (thumbs = 'up'   AND verdict_snap = 'clean')
					THEN 1 ELSE 0 END) AS confirms_ok
			 FROM {$t_fb}
			 WHERE customer_id = %d
			   AND LOWER(from_addr_snap) = %s
			   AND created_at >= (UTC_TIMESTAMP() - INTERVAL 90 DAY)",
			$customer_id, $addr
		), ARRAY_A );
		$confirms_bad = (int) ( $fb['confirms_bad'] ?? 0 );
		$confirms_ok  = (int) ( $fb['confirms_ok']  ?? 0 );
		if ( $confirms_ok > 0 ) {
			$boost = min( 30, 15 * $confirms_ok );
			$score -= $boost;
			$signals[] = sprintf( 'User-Feedback: %dx als sicher bestaetigt', $confirms_ok );
		}
		if ( $confirms_bad > 0 ) {
			$boost = min( 50, 25 * $confirms_bad );
			$score += $boost;
			$signals[] = sprintf( 'User-Feedback: %dx als gefaehrlich bestaetigt', $confirms_bad );
		}

		if ( $score < -60 ) { $score = -60; }

		return [
			'score'   => $score,
			'signals' => $signals,
			'row'     => $row ?: null,
		];
	}

	/**
	 * Liefert einen Regel-Vorschlag, wenn der User sich wiederholt ueber
	 * dasselbe Absender-Verhalten geaergert hat und keine passende Regel
	 * angelegt ist:
	 *  - `whitelist`  wenn quarantine_undo_count >= 2 UND keine
	 *                 from_addr-Whitelist fuer den Absender existiert.
	 *  - `blacklist`  wenn quarantine_kept_count >= 3 UND keine
	 *                 from_addr-Blacklist existiert.
	 *
	 * Die App / das Portal ruft danach den bestehenden POST /rules-Endpoint —
	 * kein neuer Endpoint noetig. Der Nutzer kann den Vorschlag im Client
	 * per X-Klick verwerfen (Client-State, kein Persist in v1).
	 *
	 * @return array{kind:string,from_addr:string,reason_text:string,counts:array}|null
	 */
	public static function get_suggestion( int $customer_id, string $from_addr ) : ?array {
		$addr = self::normalize_addr( $from_addr );
		if ( $addr === '' ) { return null; }

		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare(
			'SELECT * FROM ' . self::table() . ' WHERE customer_id = %d AND from_addr = %s LIMIT 1',
			$customer_id, $addr
		), ARRAY_A );
		if ( ! $row ) { return null; }

		$undo = (int) $row['quarantine_undo_count'];
		$kept = (int) $row['quarantine_kept_count'];
		$recv = (int) $row['received_count'];

		$t_rul  = $wpdb->prefix . Installer::TABLE_RULES;
		$has_wl = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t_rul}
			 WHERE customer_id = %d AND kind = 'whitelist'
			   AND match_type = 'from_addr' AND LOWER(pattern) = %s",
			$customer_id, $addr
		) ) > 0;
		$has_bl = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t_rul}
			 WHERE customer_id = %d AND kind = 'blacklist'
			   AND match_type = 'from_addr' AND LOWER(pattern) = %s",
			$customer_id, $addr
		) ) > 0;

		// Sobald ueberhaupt eine from_addr-Regel (whitelist ODER blacklist)
		// existiert, hat der User sich schon fuer eine Richtung entschieden —
		// wir schweigen. Sonst kaeme z.B. bei einem historisch geblacklisteten
		// Absender trotzdem noch ein Whitelist-Vorschlag, das wirkt paradox.
		if ( $has_wl || $has_bl ) { return null; }

		// Blacklist geht vor Whitelist: wenn beide Kriterien greifen, gewinnt
		// das haeufigere Signal.
		if ( $kept >= 3 && $kept >= $undo ) {
			return [
				'kind'        => 'blacklist',
				'from_addr'   => $addr,
				'reason_text' => sprintf(
					'Du hast %d Auto-Quarantaenen dieses Absenders endgueltig geloescht. Willst du ihn generell blockieren?',
					$kept
				),
				'counts'      => [ 'undo' => $undo, 'kept' => $kept, 'received' => $recv ],
			];
		}
		if ( $undo >= 2 ) {
			return [
				'kind'        => 'whitelist',
				'from_addr'   => $addr,
				'reason_text' => sprintf(
					'Du hast Auto-Quarantaenen dieses Absenders schon %dx zurueckgeholt. Als sicher merken?',
					$undo
				),
				'counts'      => [ 'undo' => $undo, 'kept' => $kept, 'received' => $recv ],
			];
		}
		return null;
	}
}
