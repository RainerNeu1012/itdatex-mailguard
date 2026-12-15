<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Admin;

use Itdatex\Mailguard\CheckAddress\Service;
use Itdatex\Mailguard\Installer;

/**
 * Betreiber-Statistik der Pruefadresse (check@…). Liest nur das Protokoll
 * mg_check_log: keine Adressen, keine Inhalte — Einsender erscheinen als
 * gekuerzter Hash.
 */
final class CheckStats {

	public const PAGE_SLUG = 'itdatex-mailguard-check';

	private const ANSWERED = "'replied','replied_help','send_failed'";

	private const OUTCOME_LABELS = [
		'replied'               => 'Einschätzung verschickt',
		'replied_help'          => 'Hilfe-Antwort (keine weitergeleitete Mail erkannt)',
		'send_failed'           => 'Antwort konnte nicht verschickt werden',
		'limit_notice'          => 'Hinweis auf Tageslimit verschickt',
		'drop_sender_limit'     => 'Verworfen: Tageslimit des Einsenders erreicht',
		'drop_global_limit'     => 'Verworfen: Gesamtlimit erreicht',
		'drop_unauthenticated'  => 'Verworfen: Absender nicht authentifiziert (SPF/DKIM)',
		'drop_bounce'           => 'Verworfen: Rückläufer (leerer Envelope-Absender)',
		'drop_automatic'        => 'Verworfen: automatische Mail',
		'drop_role_address'     => 'Verworfen: Funktionsadresse (noreply, postmaster …)',
		'drop_own_domain'       => 'Verworfen: eigene Domain',
		'drop_no_from'          => 'Verworfen: kein gültiger Absender',
	];

	private const VERDICT_LABELS = [
		'clean'      => 'Unauffällig',
		'suspicious' => 'Verdächtig',
		'dangerous'  => 'Gefährlich',
	];

	public static function add_menu() : void {
		add_submenu_page(
			Customers::PAGE_SLUG,
			__( 'Prüfadresse', 'itdatex-mailguard' ),
			__( 'Prüfadresse', 'itdatex-mailguard' ),
			'manage_options',
			self::PAGE_SLUG,
			[ __CLASS__, 'render' ]
		);
	}

	public static function outcome_label( string $outcome ) : string {
		return self::OUTCOME_LABELS[ $outcome ] ?? $outcome;
	}

	/**
	 * Alle Zahlen der Seite. Zeiten im Protokoll sind UTC.
	 *
	 * @return array<string,mixed>
	 */
	public static function stats( ?int $now = null ) : array {
		global $wpdb;
		$t   = $wpdb->prefix . Installer::TABLE_CHECK_LOG;
		$now = $now ?? time();
		$at  = static fn( int $days ) : string => gmdate( 'Y-m-d H:i:s', $now - $days * DAY_IN_SECONDS );
		$ans = self::ANSWERED;

		$window = static function ( int $days ) use ( $wpdb, $t, $at, $ans ) : array {
			$r = (array) $wpdb->get_row( $wpdb->prepare(
				"SELECT COUNT(*) AS received,
				        COALESCE(SUM(outcome IN ({$ans})),0) AS answered,
				        COALESCE(SUM(outcome = 'replied'),0) AS verdicts,
				        COALESCE(SUM(outcome = 'send_failed'),0) AS failed,
				        COALESCE(SUM(outcome LIKE 'drop\\_%%'),0) AS dropped,
				        COALESCE(SUM(outcome IN ('limit_notice','drop_sender_limit','drop_global_limit')),0) AS limited,
				        COUNT(DISTINCT NULLIF(sender_hash,'')) AS senders,
				        COUNT(DISTINCT CASE WHEN is_customer = 1 THEN sender_hash END) AS customer_senders
				 FROM {$t} WHERE created_at >= %s",
				$at( $days )
			), ARRAY_A );
			return array_map( 'intval', $r );
		};

		$group = static function ( string $col, string $where, int $days ) use ( $wpdb, $t, $at ) : array {
			$rows = (array) $wpdb->get_results( $wpdb->prepare(
				"SELECT {$col} AS k, COUNT(*) AS c FROM {$t} WHERE created_at >= %s {$where} GROUP BY {$col} ORDER BY c DESC",
				$at( $days )
			), ARRAY_A );
			$out = [];
			foreach ( $rows as $r ) { $out[ (string) $r['k'] ] = (int) $r['c']; }
			return $out;
		};

		$days = [];
		for ( $i = 0; $i < 14; $i++ ) {
			$days[ gmdate( 'Y-m-d', $now - $i * DAY_IN_SECONDS ) ] = [ 'received' => 0, 'answered' => 0, 'dropped' => 0, 'flagged' => 0 ];
		}
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(created_at) AS d, COUNT(*) AS received,
			        COALESCE(SUM(outcome IN ({$ans})),0) AS answered,
			        COALESCE(SUM(outcome LIKE 'drop\\_%%'),0) AS dropped,
			        COALESCE(SUM(verdict IN ('suspicious','dangerous')),0) AS flagged
			 FROM {$t} WHERE created_at >= %s GROUP BY DATE(created_at)",
			gmdate( 'Y-m-d 00:00:00', $now - 13 * DAY_IN_SECONDS )
		), ARRAY_A );
		foreach ( $rows as $r ) {
			if ( isset( $days[ $r['d'] ] ) ) {
				$days[ $r['d'] ] = [ 'received' => (int) $r['received'], 'answered' => (int) $r['answered'], 'dropped' => (int) $r['dropped'], 'flagged' => (int) $r['flagged'] ];
			}
		}

		// Aktivste Einsender der letzten 24h — zeigt, wer am Limit kratzt.
		$top = [];
		$rows = (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT sender_hash, MAX(is_customer) AS is_customer, COUNT(*) AS received,
			        COALESCE(SUM(outcome IN ({$ans})),0) AS answered,
			        COALESCE(SUM(outcome IN ('limit_notice','drop_sender_limit')),0) AS limited,
			        MAX(created_at) AS last_at
			 FROM {$t} WHERE created_at >= %s AND sender_hash <> ''
			 GROUP BY sender_hash ORDER BY received DESC, last_at DESC LIMIT 10",
			$at( 1 )
		), ARRAY_A );
		foreach ( $rows as $r ) {
			$cust  = (int) $r['is_customer'] === 1;
			$top[] = [
				'id'       => substr( (string) $r['sender_hash'], 0, 8 ),
				'customer' => $cust,
				'received' => (int) $r['received'],
				'answered' => (int) $r['answered'],
				'limit'    => $cust ? Service::LIMIT_CUSTOMER : Service::LIMIT_GUEST,
				'limited'  => (int) $r['limited'],
				'last_at'  => (string) $r['last_at'],
			];
		}

		return [
			'address'  => Service::address(),
			'active'   => (string) get_option( Service::OPTION_SECRET, '' ) !== '',
			'limits'   => [ 'guest' => Service::LIMIT_GUEST, 'customer' => Service::LIMIT_CUSTOMER, 'global' => Service::LIMIT_GLOBAL ],
			'd1'       => $window( 1 ),
			'd7'       => $window( 7 ),
			'd30'      => $window( 30 ),
			'verdicts' => $group( 'verdict', "AND outcome = 'replied'", 30 ),
			'outcomes' => $group( 'outcome', '', 30 ),
			'modes'    => $group( 'mode', "AND outcome = 'replied'", 30 ),
			'days'     => $days,
			'top'      => $top,
			'total'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" ),
			'retention_days' => Service::RETENTION_DAYS,
		];
	}

	public static function render() : void {
		if ( ! current_user_can( 'manage_options' ) ) { wp_die( 'nope' ); }
		$s   = self::stats();
		$d1  = $s['d1']; $d7 = $s['d7']; $d30 = $s['d30'];
		$pct = (int) round( 100 * $d1['answered'] / max( 1, $s['limits']['global'] ) );
		$num = static fn( int $n ) : string => number_format( $n, 0, ',', '.' );
		?>
		<div class="wrap">
			<h1>MailGuard · Prüfadresse</h1>
			<p style="color:#666;margin-top:-6px">
				<code><?php echo esc_html( $s['address'] ); ?></code> ·
				<?php echo $s['active'] ? 'aktiv' : '<strong style="color:#d94848">abgeschaltet (kein Intake-Secret gesetzt)</strong>'; ?> ·
				Limits pro 24 h: <?php echo (int) $s['limits']['guest']; ?> Gast / <?php echo (int) $s['limits']['customer']; ?> Kunde / <?php echo (int) $s['limits']['global']; ?> gesamt ·
				Protokoll <?php echo (int) $s['retention_days']; ?> Tage, ohne Adressen und Inhalte (<?php echo esc_html( $num( $s['total'] ) ); ?> Einträge)
			</p>

			<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:20px 0">
				<?php
				self::stat_card( 'Antworten 24 h', $d1['answered'] . ' / ' . $s['limits']['global'], $pct >= 80 ? 'err' : ( $pct >= 50 ? 'warn' : '' ) );
				self::stat_card( 'Eingänge 7 Tage', $num( $d7['received'] ) );
				self::stat_card( 'Einschätzungen 7 Tage', $num( $d7['verdicts'] ), 'ok' );
				self::stat_card( 'Einsender 7 Tage', $num( $d7['senders'] ) );
				self::stat_card( 'davon Kunden', $num( $d7['customer_senders'] ) );
				self::stat_card( 'Verworfen 7 Tage', $num( $d7['dropped'] ), $d7['dropped'] > $d7['answered'] && $d7['dropped'] >= 20 ? 'warn' : '' );
				self::stat_card( 'Limit erreicht 7 Tage', $num( $d7['limited'] ), $d7['limited'] > 0 ? 'warn' : '' );
				self::stat_card( 'Versandfehler 7 Tage', $num( $d7['failed'] ), $d7['failed'] > 0 ? 'err' : '' );
				?>
			</div>

			<h2>Ergebnis der Prüfungen (30 Tage)</h2>
			<?php if ( ! $s['verdicts'] ) : ?>
				<p>Noch keine Einschätzung verschickt.</p>
			<?php else : $sum = array_sum( $s['verdicts'] ); ?>
			<table class="wp-list-table widefat striped" style="max-width:640px">
				<thead><tr><th>Ergebnis</th><th>Anzahl</th><th>Anteil</th></tr></thead>
				<tbody>
					<?php foreach ( $s['verdicts'] as $k => $c ) : ?>
					<tr>
						<td><?php echo esc_html( self::VERDICT_LABELS[ $k ] ?? ( $k === '' ? '—' : $k ) ); ?></td>
						<td><?php echo esc_html( $num( $c ) ); ?></td>
						<td><?php echo (int) round( 100 * $c / max( 1, $sum ) ); ?> %</td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p style="color:#666">
				Eingesandt als:
				<?php
				$parts = [];
				foreach ( $s['modes'] as $k => $c ) {
					$parts[] = esc_html( ( [ 'inline' => 'Weiterleitung im Text', 'attachment' => 'Anhang (.eml)', 'none' => 'ohne erkennbare Mail' ][ $k ] ?? $k ) . ': ' . $num( $c ) );
				}
				echo implode( ' · ', $parts );
				?>
			</p>
			<?php endif; ?>

			<h2>Was mit den Eingängen passiert ist (30 Tage · <?php echo esc_html( $num( $d30['received'] ) ); ?>)</h2>
			<table class="wp-list-table widefat striped" style="max-width:640px">
				<thead><tr><th>Ausgang</th><th>Anzahl</th></tr></thead>
				<tbody>
					<?php if ( ! $s['outcomes'] ) : ?><tr><td colspan="2">Keine Eingänge.</td></tr><?php endif; ?>
					<?php foreach ( $s['outcomes'] as $k => $c ) : ?>
					<tr><td><?php echo esc_html( self::outcome_label( $k ) ); ?></td><td><?php echo esc_html( $num( $c ) ); ?></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2>Verlauf (14 Tage, UTC)</h2>
			<table class="wp-list-table widefat striped" style="max-width:640px">
				<thead><tr><th>Tag</th><th>Eingänge</th><th>Beantwortet</th><th>Verworfen</th><th>Verdächtig / gefährlich</th></tr></thead>
				<tbody>
					<?php foreach ( $s['days'] as $d => $r ) : ?>
					<tr<?php echo $r['received'] === 0 ? ' style="color:#999"' : ''; ?>>
						<td><?php echo esc_html( $d ); ?></td>
						<td><?php echo (int) $r['received']; ?></td>
						<td><?php echo (int) $r['answered']; ?></td>
						<td><?php echo (int) $r['dropped']; ?></td>
						<td><?php echo (int) $r['flagged']; ?></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2>Aktivste Einsender (24 h)</h2>
			<p style="color:#666;margin-top:-6px">Adressen werden nicht gespeichert; die Kennung ist der Anfang eines Hashwerts und dient nur dazu, Häufungen zu erkennen.</p>
			<table class="wp-list-table widefat striped" style="max-width:760px">
				<thead><tr><th>Kennung</th><th>Art</th><th>Eingänge</th><th>Beantwortet / Limit</th><th>Am Limit abgewiesen</th><th>Zuletzt (UTC)</th></tr></thead>
				<tbody>
					<?php if ( ! $s['top'] ) : ?><tr><td colspan="6">In den letzten 24 Stunden keine authentifizierten Einsender.</td></tr><?php endif; ?>
					<?php foreach ( $s['top'] as $r ) : ?>
					<tr>
						<td><code><?php echo esc_html( $r['id'] ); ?></code></td>
						<td><?php echo $r['customer'] ? 'Kunde' : 'Gast'; ?></td>
						<td><?php echo (int) $r['received']; ?></td>
						<td<?php echo $r['answered'] >= $r['limit'] ? ' style="color:#d29922;font-weight:600"' : ''; ?>><?php echo (int) $r['answered']; ?> / <?php echo (int) $r['limit']; ?></td>
						<td><?php echo (int) $r['limited']; ?></td>
						<td><?php echo esc_html( $r['last_at'] ); ?></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function stat_card( string $label, $value, string $tone = '' ) : void {
		$color = $tone === 'warn' ? '#d29922' : ( $tone === 'err' ? '#d94848' : ( $tone === 'ok' ? '#3fb950' : '#111' ) );
		echo '<div style="border:1px solid #ddd;padding:12px 16px;border-radius:6px;background:#fff">';
		echo '<div style="font-size:11px;letter-spacing:.08em;text-transform:uppercase;color:#888">' . esc_html( $label ) . '</div>';
		echo '<div style="font-size:1.8rem;font-weight:700;color:' . $color . ';margin-top:2px">' . esc_html( (string) $value ) . '</div>';
		echo '</div>';
	}
}
