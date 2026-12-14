<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Notifications;

use Itdatex\Mailguard\Installer;
use Itdatex\Mailguard\Outbound\ResendClient;

/**
 * Taeglicher/woechentlicher Zusammenfassungs-Mailer.
 *
 * Fuer jeden Customer mit digest_frequency != 'off' und ablauf des Intervals
 * seit digest_last_sent_at: Aggregat-SQL ueber letzte Periode + Resend-Call.
 *
 * Cron-Hook: itdatex_mailguard_digest — laeuft hourly, checkt pro Customer
 * ob jetzt-faellig. Daily + weekly share denselben Hook, Logik via
 * digest_frequency + Zeitstempel-Diff.
 */
final class DigestService {

	public static function run_cron() : void {
		global $wpdb;
		$t_cust = $wpdb->prefix . Installer::TABLE_CUSTOMERS;
		$customers = $wpdb->get_results(
			"SELECT id, email, digest_frequency, digest_last_sent_at
			 FROM {$t_cust}
			 WHERE status = 'active' AND digest_frequency IN ('daily','weekly')
			   AND email_verified = 1",
			ARRAY_A
		);
		if ( ! $customers ) { return; }
		$now = time();
		foreach ( $customers as $c ) {
			$interval = $c['digest_frequency'] === 'daily' ? DAY_IN_SECONDS : 7 * DAY_IN_SECONDS;
			$last_ts  = $c['digest_last_sent_at'] ? strtotime( $c['digest_last_sent_at'] . ' UTC' ) : 0;
			if ( $last_ts && ( $now - $last_ts ) < ( $interval - 60 ) ) { continue; }
			try {
				self::send_for_customer( (int) $c['id'], (string) $c['email'], (string) $c['digest_frequency'] );
			} catch ( \Throwable $e ) {
				// Fehler loggen aber Cron weiterlaufen
				error_log( '[MailGuard digest] customer=' . $c['id'] . ' error=' . $e->getMessage() );
			}
		}
	}

	public static function send_for_customer( int $customer_id, string $email, string $frequency ) : array {
		if ( $email === '' ) { return [ 'ok' => false, 'error' => 'no_email' ]; }
		$period_days = $frequency === 'weekly' ? 7 : 1;
		$agg = self::aggregate( $customer_id, $period_days );

		// Keine Aktivitaet UND keine marginalen Faelle? Daily skippen.
		// Weekly wird trotzdem gesendet (System-Lebenszeichen).
		if ( $frequency === 'daily' && $agg['total_actions'] === 0 && empty( $agg['marginal'] ) ) {
			self::mark_sent( $customer_id );
			return [ 'ok' => true, 'skipped' => 'no_activity' ];
		}

		// Nichts geprueft (kein Postfach verbunden oder keine Post): kein leerer Bericht.
		if ( (int) ( $agg['checked'] ?? 0 ) === 0 && $agg['total_actions'] === 0 ) {
			self::mark_sent( $customer_id );
			return [ 'ok' => true, 'skipped' => 'nothing_checked' ];
		}

		$subject = $frequency === 'weekly'
			? sprintf( 'MailGuard Wochen-Report — %d Mails abgefangen', $agg['caught'] )
			: sprintf( 'MailGuard Tages-Report — %d Mails abgefangen', $agg['caught'] );
		$html = self::render_html( $agg, $frequency );
		$text = self::render_text( $agg, $frequency );

		$res = ResendClient::send( [
			'to'        => $email,
			'subject'   => $subject,
			'body_html' => $html,
			'body_text' => $text,
			'from_name' => 'MailGuard',
			'list_unsubscribe' => 'https://wp.itdatex.support/portal/plan',
		] );
		if ( ! empty( $res['ok'] ) ) {
			self::mark_sent( $customer_id );
		}
		return $res;
	}

	private static function mark_sent( int $customer_id ) : void {
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . Installer::TABLE_CUSTOMERS,
			[ 'digest_last_sent_at' => gmdate( 'Y-m-d H:i:s' ) ],
			[ 'id' => $customer_id ]
		);
	}

	/**
	 * @return array{
	 *   purges:int, quarantines:int, unsubs:int, undone:int,
	 *   total_actions:int, top_senders:array<int,array{from:string,count:int}>,
	 *   total_scanned:int, clean:int, suspicious:int, dangerous:int,
	 *   period_days:int
	 * }
	 */
	public static function aggregate( int $customer_id, int $period_days ) : array {
		global $wpdb;
		$t_act = $wpdb->prefix . Installer::TABLE_ACTIONS;
		$t_msg = $wpdb->prefix . Installer::TABLE_MESSAGES;
		$t_uns = $wpdb->prefix . Installer::TABLE_UNSUBS;
		$since = gmdate( 'Y-m-d H:i:s', time() - $period_days * DAY_IN_SECONDS );

		$actions = $wpdb->get_results( $wpdb->prepare(
			"SELECT action, COUNT(*) AS cnt FROM {$t_act}
			 WHERE customer_id = %d AND created_at >= %s AND status = 'done'
			 GROUP BY action",
			$customer_id, $since
		), ARRAY_A );
		$by_action = [];
		foreach ( $actions as $a ) { $by_action[ (string) $a['action'] ] = (int) $a['cnt']; }
		$purges      = (int) ( $by_action['purge']      ?? 0 );
		$quarantines = (int) ( $by_action['quarantine'] ?? 0 );
		$undone      = (int) ( $by_action['undo_quarantine'] ?? 0 );

		$unsubs = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t_uns} WHERE customer_id = %d AND created_at >= %s AND api_status = 'unsubscribed'",
			$customer_id, $since
		) );

		$top = $wpdb->get_results( $wpdb->prepare(
			"SELECT from_addr_snap AS fa, COUNT(*) AS cnt FROM {$t_act}
			 WHERE customer_id = %d AND created_at >= %s
			   AND action IN ('purge','quarantine') AND status = 'done'
			   AND from_addr_snap != ''
			 GROUP BY from_addr_snap ORDER BY cnt DESC LIMIT 10",
			$customer_id, $since
		), ARRAY_A );

		$scan = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS total,
			        SUM(scan_verdict='clean') AS clean,
			        SUM(scan_verdict='suspicious') AS susp,
			        SUM(scan_verdict='dangerous') AS danger
			 FROM {$t_msg}
			 WHERE customer_id = %d AND fetched_at >= %s AND scan_status='done'",
			$customer_id, $since
		), ARRAY_A );

		// Grauzone: Mails mit Score 30-49 aus der Periode. Das sind die
		// Faelle wo die Heuristik sich am meisten vertan haben koennte —
		// User sollte die kurz checken. Max 5, damit die Mail lesbar bleibt.
		$marginal = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, subject, from_addr, scan_score, scan_verdict, fetched_at
			 FROM {$t_msg}
			 WHERE customer_id = %d AND fetched_at >= %s AND scan_status='done'
			   AND scan_score BETWEEN 30 AND 49
			 ORDER BY ABS(scan_score - 40), fetched_at DESC
			 LIMIT 5",
			$customer_id, $since
		), ARRAY_A );

		// Die auffaelligsten abgefangenen Mails der Periode, mit dem staerksten
		// Grund in Klartext: der Report soll zeigen, WAS abgefangen wurde und WARUM.
		$hl_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT a.action, a.subject_snap, a.from_addr_snap, a.verdict_score_snap AS score, m.from_name, m.scan_reasons
			 FROM {$t_act} a LEFT JOIN {$t_msg} m ON m.id = a.message_id AND m.customer_id = a.customer_id
			 WHERE a.customer_id = %d AND a.created_at >= %s AND a.status = 'done'
			   AND a.action IN ('purge','quarantine') AND a.undone_at IS NULL
			   AND a.verdict_score_snap >= 30
			 ORDER BY (m.id IS NOT NULL) DESC, a.verdict_score_snap DESC, a.id DESC LIMIT 60",
			$customer_id, $since
		), ARRAY_A );
		$highlights = []; $seen = [];
		foreach ( $hl_rows ?: [] as $r ) {
			$key = strtolower( (string) $r['from_addr_snap'] ) . '|' . (string) $r['subject_snap'];
			if ( isset( $seen[ $key ] ) ) { continue; }
			$seen[ $key ] = true;
			$highlights[] = [
				'subject'   => (string) $r['subject_snap'],
				'from_addr' => (string) $r['from_addr_snap'],
				'from_name' => (string) ( $r['from_name'] ?? '' ),
				'score'     => (int) $r['score'],
				'action'    => (string) $r['action'],
				'why'       => self::main_reason( (string) ( $r['scan_reasons'] ?? '' ) ),
			];
		}
		// Erklaerbare Treffer zuerst: der Report soll das Warum zeigen. Geloeschte Mails
		// (meist eigene Sperr-Regeln) haben keine Zeile mehr und damit keinen Grund.
		usort( $highlights, static fn( $x, $y ) => [ $y['why'] !== '', $y['score'] ] <=> [ $x['why'] !== '', $x['score'] ] );
		$highlights = array_slice( $highlights, 0, 5 );
		foreach ( $highlights as &$h ) {
			if ( $h['why'] === '' && $h['action'] === 'purge' ) { $h['why'] = 'Von einer deiner Sperr- oder Auto-Vernichten-Regeln erfasst.'; }
		}
		unset( $h );

		return [
			'caught'        => $purges + $quarantines,
			'checked'       => (int) ( $scan['total'] ?? 0 ) + $purges,
			'highlights'    => $highlights,
			'purges'        => $purges,
			'quarantines'   => $quarantines,
			'undone'        => $undone,
			'unsubs'        => $unsubs,
			'total_actions' => $purges + $quarantines + $unsubs,
			'top_senders'   => array_map( static fn( $r ) => [ 'from' => (string) $r['fa'], 'count' => (int) $r['cnt'] ], $top ?: [] ),
			'total_scanned' => (int) ( $scan['total']  ?? 0 ),
			'clean'         => (int) ( $scan['clean']  ?? 0 ),
			'suspicious'    => (int) ( $scan['susp']   ?? 0 ),
			'dangerous'     => (int) ( $scan['danger'] ?? 0 ),
			'period_days'   => $period_days,
			'marginal'      => array_map( static fn( $r ) => [
				'id'         => (int) $r['id'],
				'subject'    => (string) $r['subject'],
				'from_addr'  => (string) $r['from_addr'],
				'score'      => (int) $r['scan_score'],
				'verdict'    => (string) $r['scan_verdict'],
				'fetched_at' => (string) $r['fetched_at'],
			], $marginal ?: [] ),
		];
	}

	/** Staerkster Grund eines Scans als kurzer Klartext-Satz ('' wenn keiner). */
	public static function main_reason( string $reasons_json ) : string {
		$best = null;
		foreach ( (array) json_decode( $reasons_json, true ) as $r ) {
			if ( ! is_array( $r ) ) { continue; }
			$rule = (string) ( $r['rule'] ?? $r['code'] ?? '' );
			if ( in_array( $rule, [ 'auto_destroy_skipped', 'llm_cache_hit', 'customer_whitelist', 'sender_trust' ], true ) ) { continue; }
			$text = '';
			foreach ( [ 'description', 'label' ] as $k ) {
				if ( isset( $r[ $k ] ) && is_string( $r[ $k ] ) && $r[ $k ] !== '' ) { $text = $r[ $k ]; break; }
			}
			if ( $rule === 'llm_second_opinion' ) {
				$sub  = array_filter( (array) ( $r['detail']['reasons'] ?? [] ), 'is_string' );
				$text = 'KI-Zweitmeinung' . ( $sub ? ': ' . implode( '; ', $sub ) : '' );
			}
			if ( $text === '' ) { continue; }
			$sc = (int) ( $r['score'] ?? 0 );
			// Eigene Sperrliste ist immer der eigentliche Grund.
			if ( $rule === 'customer_blacklist' ) { $sc += 1000; }
			if ( $best === null || $sc > $best[0] ) { $best = [ $sc, $text ]; }
		}
		if ( ! $best ) { return ''; }
		// Fuehrende "[https://…]"-Klammer der URL-Regeln kuerzen: im Report zaehlt der Satz.
		$t = trim( (string) preg_replace( '~^\\[https?://[^\\]]*\\]\\s*~', '', $best[1] ) );
		return mb_strlen( $t ) > 240 ? mb_substr( $t, 0, 237 ) . '…' : $t;
	}

	// ---- Report-Design: gleiche Sprache wie die uebrigen MailGuard-Mails
	// (MailTemplate: dunkel, monochrom, Mono-Caps-Kicker, Display-Titel).
	// Farbe nur fuer Zustaende (ok/warn/err). Tabellen + Inline-CSS, mail-client-sicher.
	private const C_BG = '#0d1117', C_SURFACE = '#161b22', C_RAISED = '#1c2128', C_BORDER = '#30363d';
	private const C_FG = '#e6edf3', C_MUTED = '#8b949e', C_SUBTLE = '#6e7681';
	private const C_ERR = '#f85149', C_WARN = '#d29922', C_OK = '#3fb950';
	private const F_MONO    = "'JetBrains Mono', ui-monospace, Menlo, Consolas, monospace";
	private const F_DISPLAY = "'Bebas Neue', 'Arial Narrow', 'Impact', sans-serif";
	private const F_BODY    = "'IBM Plex Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif";

	private static function section_title( string $t ) : string {
		return '<p style="margin:36px 0 12px;font-family:' . self::F_MONO . ';font-size:11px;letter-spacing:0.14em;text-transform:uppercase;color:' . self::C_MUTED . ';">' . esc_html( $t ) . '</p>';
	}

	private static function stat_cell( string $value, string $label, string $color, bool $last = false ) : string {
		return '<td width="33%" valign="top" style="padding:16px 14px;' . ( $last ? '' : 'border-right:1px solid ' . self::C_BORDER . ';' ) . '">'
			. '<div style="font-family:' . self::F_DISPLAY . ';font-size:34px;line-height:1;letter-spacing:0.02em;color:' . $color . ';">' . esc_html( $value ) . '</div>'
			. '<div style="margin-top:6px;font-family:' . self::F_MONO . ';font-size:10px;letter-spacing:0.12em;text-transform:uppercase;color:' . self::C_MUTED . ';">' . esc_html( $label ) . '</div>'
			. '</td>';
	}

	private static function render_highlights_html( array $items ) : string {
		if ( ! $items ) { return ''; }
		$out = self::section_title( 'Das haben wir abgefangen' );
		foreach ( $items as $h ) {
			$bar = $h['score'] >= 70 ? self::C_ERR : self::C_WARN;
			$who = $h['from_name'] !== '' ? $h['from_name'] . ' <' . $h['from_addr'] . '>' : $h['from_addr'];
			$out .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 10px;background:' . self::C_RAISED . ';border:1px solid ' . self::C_BORDER . ';border-radius:8px;">'
				. '<tr><td width="4" style="background:' . $bar . ';border-radius:8px 0 0 8px;font-size:0;line-height:0;">&nbsp;</td>'
				. '<td style="padding:14px 16px;">'
				. '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%"><tr>'
				. '<td style="font-family:' . self::F_BODY . ';font-size:15px;font-weight:600;line-height:1.35;color:' . self::C_FG . ';">' . esc_html( mb_substr( $h['subject'] !== '' ? $h['subject'] : '(ohne Betreff)', 0, 90 ) ) . '</td>'
				. '<td align="right" valign="top" style="padding-left:12px;white-space:nowrap;font-family:' . self::F_MONO . ';font-size:12px;font-weight:700;color:' . $bar . ';">' . (int) $h['score'] . '<span style="color:' . self::C_SUBTLE . ';font-weight:400;">/100</span></td>'
				. '</tr></table>'
				. '<div style="margin-top:4px;font-family:' . self::F_MONO . ';font-size:11px;line-height:1.5;color:' . self::C_MUTED . ';word-break:break-all;">' . esc_html( mb_substr( $who, 0, 80 ) ) . '</div>'
				. ( $h['why'] !== '' ? '<div style="margin-top:10px;font-family:' . self::F_BODY . ';font-size:13px;line-height:1.55;color:' . self::C_FG . ';"><span style="color:' . self::C_MUTED . ';">Warum:</span> ' . esc_html( $h['why'] ) . '</div>' : '' )
				. '<div style="margin-top:10px;font-family:' . self::F_MONO . ';font-size:10px;letter-spacing:0.12em;text-transform:uppercase;color:' . self::C_SUBTLE . ';">' . ( $h['action'] === 'purge' ? 'Gelöscht' : 'In Quarantäne · ' . (int) Installer::ACTION_UNDO_TTL_DAYS . ' Tage widerrufbar' ) . '</div>'
				. '</td></tr></table>';
		}
		return $out;
	}

	private static function render_html( array $a, string $freq ) : string {
		$weekly  = $freq === 'weekly';
		$days    = (int) ( $a['period_days'] ?? ( $weekly ? 7 : 1 ) );
		$range   = wp_date( 'j.n.', time() - $days * DAY_IN_SECONDS ) . ' – ' . wp_date( 'j.n.Y' );
		$caught  = (int) ( $a['caught'] ?? 0 );
		$scanned = (int) ( $a['checked'] ?? $a['total_scanned'] );
		$title   = $caught === 0 ? 'Alles ruhig' : ( $caught === 1 ? '1 Mail abgefangen' : $caught . ' Mails abgefangen' );
		$intro   = $caught === 0
			? sprintf( 'Wir haben %d Mails geprüft und nichts Auffälliges gefunden.', $scanned )
			: sprintf( 'Wir haben %d Mails geprüft. %d davon haben deinen Posteingang nicht erreicht.', $scanned, $caught );
		$pre     = $caught === 0 ? $intro : $title . ' — ' . ( $a['highlights'][0]['subject'] ?? $intro );

		$top_html = '';
		if ( $a['top_senders'] ) {
			$top_html = self::section_title( 'Häufigste abgefangene Absender' ) . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-top:1px solid ' . self::C_BORDER . ';">';
			foreach ( array_slice( $a['top_senders'], 0, 5 ) as $t ) {
				$top_html .= '<tr><td style="padding:9px 0;border-bottom:1px solid ' . self::C_BORDER . ';font-family:' . self::F_MONO . ';font-size:12px;color:' . self::C_FG . ';word-break:break-all;">' . esc_html( $t['from'] ) . '</td>'
					. '<td align="right" style="padding:9px 0 9px 12px;border-bottom:1px solid ' . self::C_BORDER . ';font-family:' . self::F_MONO . ';font-size:12px;color:' . self::C_MUTED . ';white-space:nowrap;">' . (int) $t['count'] . '×</td></tr>';
			}
			$top_html .= '</table>';
		}
		$extra = [];
		if ( (int) $a['unsubs'] > 0 ) { $extra[] = (int) $a['unsubs'] . ' Newsletter abgemeldet'; }
		if ( (int) $a['undone'] > 0 ) { $extra[] = (int) $a['undone'] . '× Quarantäne von dir zurückgenommen'; }
		$extra_html = $extra ? '<p style="margin:14px 0 0;font-family:' . self::F_MONO . ';font-size:11px;letter-spacing:0.05em;color:' . self::C_MUTED . ';">' . esc_html( implode( ' · ', $extra ) ) . '</p>' : '';

		return '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml"><head>
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark"><meta name="supported-color-schemes" content="dark">
<title>MailGuard ' . ( $weekly ? 'Wochenbericht' : 'Tagesbericht' ) . '</title></head>
<body style="margin:0;padding:0;background:' . self::C_BG . ';color:' . self::C_FG . ';font-family:' . self::F_BODY . ';">
<span style="display:none !important;visibility:hidden;mso-hide:all;font-size:0;line-height:0;max-height:0;max-width:0;opacity:0;overflow:hidden;">' . esc_html( mb_substr( $pre, 0, 110 ) ) . '</span>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background:' . self::C_BG . ';padding:32px 16px;"><tr><td align="center">
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="560" style="max-width:560px;width:100%;background:' . self::C_SURFACE . ';border:1px solid ' . self::C_BORDER . ';border-radius:12px;">
<tr><td style="padding:40px 36px;">
	<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%"><tr>
		<td style="font-family:' . self::F_MONO . ';font-size:12px;letter-spacing:0.14em;text-transform:uppercase;color:' . self::C_MUTED . ';"><span style="color:' . self::C_FG . ';font-weight:700;">MAILGUARD</span> &middot; ' . ( $weekly ? 'Wochenbericht' : 'Tagesbericht' ) . '</td>
		<td align="right" style="font-family:' . self::F_MONO . ';font-size:11px;letter-spacing:0.08em;color:' . self::C_SUBTLE . ';white-space:nowrap;">' . esc_html( $range ) . '</td>
	</tr></table>
	<h1 style="margin:28px 0 10px;font-family:' . self::F_DISPLAY . ';font-weight:400;font-size:46px;line-height:1.02;letter-spacing:0.02em;color:' . self::C_FG . ';">' . esc_html( $title ) . '</h1>
	<p style="margin:0;font-family:' . self::F_BODY . ';font-size:15px;line-height:1.6;color:' . self::C_MUTED . ';">' . esc_html( $intro ) . '</p>
	<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:26px 0 0;border:1px solid ' . self::C_BORDER . ';border-radius:8px;"><tr>'
		. self::stat_cell( (string) max( 0, $scanned - $caught ), 'Zugestellt', self::C_OK )
		. self::stat_cell( (string) (int) $a['quarantines'], 'Quarantäne', self::C_WARN )
		. self::stat_cell( (string) (int) $a['purges'], 'Gelöscht', self::C_ERR, true )
	. '</tr></table>'
	. $extra_html
	. self::render_highlights_html( $a['highlights'] ?? [] )
	. self::render_marginal_html( $a['marginal'] ?? [] )
	. $top_html . '
	<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:36px 0 0;"><tr><td style="border-radius:7px;background:#f0f6fc;">
		<a href="https://wp.itdatex.support/portal/actions" target="_blank" style="display:inline-block;padding:14px 32px;font-family:' . self::F_BODY . ';font-size:14px;font-weight:600;letter-spacing:0.02em;color:#0d1117;background:#f0f6fc;border:1px solid #f0f6fc;border-radius:7px;text-decoration:none;">Im Portal ansehen</a>
	</td></tr></table>
	<p style="margin:28px 0 0;font-family:' . self::F_BODY . ';font-size:12px;line-height:1.6;color:' . self::C_SUBTLE . ';">Dieser Bericht kommt ' . ( $weekly ? 'wöchentlich' : 'täglich' ) . '. Häufigkeit ändern oder abschalten: <a href="https://wp.itdatex.support/portal/plan" style="color:' . self::C_MUTED . ';text-decoration:underline;">Portal → Plan &amp; Lizenz</a>.</p>
</td></tr></table>
<p style="margin:20px 0 0;font-family:' . self::F_MONO . ';font-size:11px;color:' . self::C_MUTED . ';letter-spacing:0.1em;text-transform:uppercase;text-align:center;">itdatex &middot; MAILGUARD &middot; wp.itdatex.support</p>
</td></tr></table></body></html>';
	}

	private static function render_marginal_html( array $cases ) : string {
		if ( ! $cases ) { return ''; }
		$out  = self::section_title( 'Bitte kurz ansehen' );
		$out .= '<p style="margin:-4px 0 10px;font-family:' . self::F_BODY . ';font-size:13px;line-height:1.55;color:' . self::C_MUTED . ';">Bei diesen Mails waren wir unsicher. Sie liegen weiter in deinem Posteingang.</p>';
		$out .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-top:1px solid ' . self::C_BORDER . ';">';
		foreach ( $cases as $c ) {
			$url  = 'https://wp.itdatex.support/portal/inbox?msg_id=' . (int) $c['id'];
			$out .= '<tr><td style="padding:10px 0;border-bottom:1px solid ' . self::C_BORDER . ';">'
				. '<a href="' . esc_url( $url ) . '" style="font-family:' . self::F_BODY . ';font-size:14px;line-height:1.4;color:' . self::C_FG . ';text-decoration:none;">' . esc_html( mb_substr( (string) $c['subject'], 0, 70 ) ) . '</a>'
				. '<div style="margin-top:3px;font-family:' . self::F_MONO . ';font-size:11px;color:' . self::C_MUTED . ';word-break:break-all;">' . esc_html( mb_substr( (string) $c['from_addr'], 0, 48 ) ) . '</div></td>'
				. '<td align="right" valign="top" style="padding:10px 0 10px 12px;border-bottom:1px solid ' . self::C_BORDER . ';font-family:' . self::F_MONO . ';font-size:12px;font-weight:700;color:' . self::C_WARN . ';white-space:nowrap;">' . (int) $c['score'] . '<span style="color:' . self::C_SUBTLE . ';font-weight:400;">/100</span></td></tr>';
		}
		return $out . '</table>';
	}

	private static function render_text( array $a, string $freq ) : string {
		$label = $freq === 'weekly' ? 'WOCHEN-REPORT' : 'TAGES-REPORT';
		$lines = [
			'MailGuard · ' . $label,
			'',
			sprintf( '%d Mails geprüft, %d davon abgefangen.', (int) ( $a['checked'] ?? $a['total_scanned'] ), (int) ( $a['caught'] ?? 0 ) ),
			'',
			'  In Quarantäne verschoben: ' . $a['quarantines'],
			'  Endgültig gelöscht:        ' . $a['purges'],
			'  Newsletter abgemeldet:     ' . $a['unsubs'],
			'  Davon rückgängig gemacht:  ' . $a['undone'],
			'',
			'Scan-Verteilung (' . $a['total_scanned'] . ' Mails):',
			'  Sauber:      ' . $a['clean'],
			'  Verdächtig:  ' . $a['suspicious'],
			'  Gefährlich:  ' . $a['dangerous'],
		];
		if ( ! empty( $a['highlights'] ) ) {
			$lines[] = '';
			$lines[] = 'Das haben wir abgefangen:';
			foreach ( $a['highlights'] as $h ) {
				$lines[] = sprintf( '  - %s (von %s, %s, Risiko %d/100)', mb_substr( $h['subject'], 0, 70 ), $h['from_addr'], $h['action'] === 'purge' ? 'gelöscht' : 'in Quarantäne', $h['score'] );
				if ( $h['why'] !== '' ) { $lines[] = '    Warum: ' . $h['why']; }
			}
		}
		if ( $a['top_senders'] ) {
			$lines[] = '';
			$lines[] = 'Häufigste abgefangene Absender:';
			foreach ( $a['top_senders'] as $t ) {
				$lines[] = sprintf( '  %-40s %dx', $t['from'], $t['count'] );
			}
		}
		if ( ! empty( $a['marginal'] ) ) {
			$lines[] = '';
			$lines[] = 'Bitte kurz ansehen (wir waren unsicher):';
			foreach ( $a['marginal'] as $c ) {
				$lines[] = sprintf( '  [%d] %s · von %s', $c['score'], mb_substr( $c['subject'], 0, 50 ), mb_substr( $c['from_addr'], 0, 30 ) );
				$lines[] = '      https://wp.itdatex.support/portal/inbox?msg_id=' . $c['id'];
			}
		}
		$lines[] = '';
		$lines[] = 'Frequenz ändern: https://wp.itdatex.support/portal/plan';
		return implode( "\n", $lines );
	}
}
