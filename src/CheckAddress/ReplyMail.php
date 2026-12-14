<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\CheckAddress;

use Itdatex\Mailguard\Antiphish\ReasonLabels;

/**
 * Antwortmails der Pruefadresse im MailGuard-Design (dunkel, monochrom, Farbe nur
 * fuer Zustaende). Inhalte der geprueften Mail werden nie verlinkt: Domains und
 * Adressen werden entschaerft ("[.]"), URLs gar nicht ausgegeben.
 */
final class ReplyMail {

	private const C_BG = '#0d1117', C_SURFACE = '#161b22', C_RAISED = '#1c2128', C_BORDER = '#30363d';
	private const C_FG = '#e6edf3', C_MUTED = '#8b949e', C_SUBTLE = '#6e7681';
	private const C_ERR = '#f85149', C_WARN = '#d29922', C_OK = '#3fb950';
	private const F_MONO    = "'JetBrains Mono', ui-monospace, Menlo, Consolas, monospace";
	private const F_DISPLAY = "'Bebas Neue', 'Arial Narrow', 'Impact', sans-serif";
	private const F_BODY    = "'IBM Plex Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif";
	private const SITE      = 'https://guard.itdatex.support/';

	/** Macht Domains, Adressen und URLs in fremdem Text unklickbar. */
	public static function defang( string $s ) : string {
		$s = (string) preg_replace( '~\bhttps?://~i', 'hxxp[://]', $s );
		return (string) preg_replace( '~(?<=[a-z0-9-])\.(?=[a-z]{2,24}\b)~i', '[.]', $s );
	}

	/** @return array<int,array{label:string,text:string,score:int}> */
	public static function top_reasons( array $reasons, int $max = 6 ) : array {
		$out = [];
		foreach ( $reasons as $r ) {
			if ( ! is_array( $r ) ) { continue; }
			$score = (int) ( $r['score'] ?? 0 );
			if ( $score <= 0 ) { continue; }
			$rule = (string) ( $r['rule'] ?? $r['code'] ?? '' );
			$text = '';
			foreach ( [ 'description', 'label' ] as $k ) {
				if ( isset( $r[ $k ] ) && is_string( $r[ $k ] ) && $r[ $k ] !== '' ) { $text = $r[ $k ]; break; }
			}
			// URL-Regeln stellen die URL in eckigen Klammern voran: weglassen.
			$text  = trim( (string) preg_replace( '~^\[https?://[^\]]*\]\s*~', '', $text ) );
			$label = ReasonLabels::label( $rule );
			if ( $label === '' && $text === '' ) { continue; }
			$out[] = [ 'label' => $label !== '' ? $label : 'Auffälligkeit', 'text' => self::defang( mb_substr( $text, 0, 260 ) ), 'score' => $score ];
		}
		usort( $out, static fn( $a, $b ) => $b['score'] <=> $a['score'] );
		// gleiche Ueberschrift nur einmal (z.B. derselbe Link-Befund fuer mehrere Links)
		$seen = []; $uniq = [];
		foreach ( $out as $o ) { if ( isset( $seen[ $o['label'] ] ) ) { continue; } $seen[ $o['label'] ] = true; $uniq[] = $o; }
		return array_slice( $uniq, 0, $max );
	}

	/** @return array{subject:string,html:string,text:string} */
	public static function verdict( array $scan, array $target, bool $is_customer ) : array {
		$v = (string) $scan['verdict'];
		[ $word, $color, $advice ] = match ( $v ) {
			'dangerous'  => [ 'Gefährlich', self::C_ERR, 'Nicht antworten, keine Links oder Anhänge öffnen und nichts eingeben. Am besten löschen. Falls du schon Daten eingegeben hast: Passwort sofort beim echten Anbieter ändern, direkt über dessen Website.' ],
			'suspicious' => [ 'Verdächtig', self::C_WARN, 'Vorsicht: keine Links aus dieser Mail öffnen. Wenn du unsicher bist, rufe die Website des Anbieters selbst im Browser auf oder frag über einen dir bekannten Kontaktweg nach.' ],
			default      => [ 'Unauffällig', self::C_OK, 'Wir haben nichts Auffälliges gefunden. Das ist keine Garantie: Wenn dir die Mail trotzdem komisch vorkommt, öffne keine Links und frag beim Absender über einen bekannten Kontaktweg nach.' ],
		};
		$score   = (int) $scan['score'];
		$subj    = trim( (string) ( $target['subject'] ?? '' ) );
		$fname   = trim( (string) ( $target['from_name'] ?? '' ) );
		$faddr   = trim( (string) ( $target['from_addr'] ?? '' ) );
		$who     = $faddr !== '' ? ( $fname !== '' ? $fname . ' <' . $faddr . '>' : $faddr ) : 'Absender nicht erkennbar';
		$reasons = self::top_reasons( (array) $scan['reasons'] );
		$notes   = [];
		if ( ( $target['mode'] ?? '' ) === 'inline' ) {
			$notes[] = 'Die Mail wurde normal weitergeleitet. Dabei gehen die technischen Kopfzeilen verloren, deshalb konnten wir die Echtheit des Absenders (SPF/DKIM) nicht prüfen. Genauer wird es, wenn du die Mail „als Anhang weiterleitest“.';
		}
		if ( $faddr === '' ) { $notes[] = 'Wir konnten den ursprünglichen Absender nicht aus der Weiterleitung lesen; geprüft wurden nur Betreff und Text.'; }
		if ( empty( $scan['scan_ok'] ) ) { $notes[] = 'Ein Teil der Inhaltsprüfung war gerade nicht erreichbar; das Ergebnis beruht auf den übrigen Prüfungen.'; }

		$h  = self::kicker( 'Prüfergebnis' );
		$h .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:28px 0 0;"><tr>'
			. '<td width="6" style="background:' . $color . ';border-radius:3px;font-size:0;line-height:0;">&nbsp;</td>'
			. '<td style="padding:2px 0 2px 16px;">'
			. '<div style="font-family:' . self::F_DISPLAY . ';font-size:46px;line-height:1.02;letter-spacing:0.02em;color:' . $color . ';">' . esc_html( $word ) . '</div>'
			. '<div style="margin-top:6px;font-family:' . self::F_MONO . ';font-size:12px;letter-spacing:0.08em;color:' . self::C_MUTED . ';">RISIKO ' . $score . '/100</div>'
			. '</td></tr></table>';
		$h .= '<p style="margin:22px 0 0;font-family:' . self::F_BODY . ';font-size:15px;line-height:1.6;color:' . self::C_FG . ';">' . esc_html( $advice ) . '</p>';
		$h .= self::section( 'Geprüfte Mail' )
			. '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background:' . self::C_RAISED . ';border:1px solid ' . self::C_BORDER . ';border-radius:8px;"><tr><td style="padding:14px 16px;">'
			. '<div style="font-family:' . self::F_BODY . ';font-size:15px;font-weight:600;line-height:1.35;color:' . self::C_FG . ';">' . esc_html( self::defang( mb_substr( $subj !== '' ? $subj : '(ohne Betreff)', 0, 120 ) ) ) . '</div>'
			. '<div style="margin-top:5px;font-family:' . self::F_MONO . ';font-size:11px;line-height:1.5;color:' . self::C_MUTED . ';word-break:break-all;">' . esc_html( self::defang( mb_substr( $who, 0, 120 ) ) ) . '</div>'
			. '</td></tr></table>';
		if ( $reasons ) {
			$h .= self::section( 'Was uns aufgefallen ist' ) . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="border-top:1px solid ' . self::C_BORDER . ';">';
			foreach ( $reasons as $r ) {
				$c  = $r['score'] >= 40 ? self::C_ERR : ( $r['score'] >= 15 ? self::C_WARN : self::C_MUTED );
				$h .= '<tr><td style="padding:12px 0;border-bottom:1px solid ' . self::C_BORDER . ';">'
					. '<div style="font-family:' . self::F_BODY . ';font-size:14px;font-weight:600;color:' . self::C_FG . ';">' . esc_html( $r['label'] ) . '</div>'
					. ( $r['text'] !== '' ? '<div style="margin-top:4px;font-family:' . self::F_BODY . ';font-size:13px;line-height:1.55;color:' . self::C_MUTED . ';">' . esc_html( $r['text'] ) . '</div>' : '' )
					. '</td><td align="right" valign="top" style="padding:12px 0 12px 12px;border-bottom:1px solid ' . self::C_BORDER . ';font-family:' . self::F_MONO . ';font-size:12px;font-weight:700;color:' . $c . ';white-space:nowrap;">+' . (int) $r['score'] . '</td></tr>';
			}
			$h .= '</table>';
		}
		foreach ( $notes as $n ) {
			$h .= '<p style="margin:18px 0 0;font-family:' . self::F_BODY . ';font-size:13px;line-height:1.55;color:' . self::C_MUTED . ';">' . esc_html( $n ) . '</p>';
		}
		$h .= self::footer( $is_customer );

		$t = [ 'MailGuard · Prüfergebnis', '', strtoupper( $word ) . ' · Risiko ' . $score . '/100', '', $advice, '', 'Geprüfte Mail:', '  ' . self::defang( $subj !== '' ? $subj : '(ohne Betreff)' ), '  ' . self::defang( $who ) ];
		if ( $reasons ) {
			$t[] = ''; $t[] = 'Was uns aufgefallen ist:';
			foreach ( $reasons as $r ) { $t[] = '  - ' . $r['label'] . ' (+' . $r['score'] . ')' . ( $r['text'] !== '' ? ': ' . $r['text'] : '' ); }
		}
		foreach ( $notes as $n ) { $t[] = ''; $t[] = $n; }
		$t[] = ''; $t[] = self::footer_text( $is_customer );

		return [
			'subject' => sprintf( 'MailGuard-Prüfung: %s (%d/100)%s', $word, $score, $subj !== '' ? ' – ' . self::defang( mb_substr( $subj, 0, 70 ) ) : '' ),
			'html'    => self::shell( 'MailGuard-Prüfung: ' . $word, $word . ' · Risiko ' . $score . '/100', $h ),
			'text'    => implode( "\n", $t ),
		];
	}

	/** @return array{subject:string,html:string,text:string} */
	public static function help( string $address ) : array {
		$steps = [
			'Öffne die verdächtige Mail in deinem Mailprogramm.',
			'Wähle „Weiterleiten“, am besten „Als Anhang weiterleiten“. Dann können wir auch die Echtheit des Absenders prüfen.',
			'Schicke sie an ' . $address . '. Die Einschätzung kommt meist innerhalb einer Minute zurück.',
		];
		$h  = self::kicker( 'Prüfadresse' );
		$h .= '<h1 style="margin:28px 0 10px;font-family:' . self::F_DISPLAY . ';font-weight:400;font-size:40px;line-height:1.05;letter-spacing:0.02em;color:' . self::C_FG . ';">Keine Mail zum Prüfen gefunden</h1>';
		$h .= '<p style="margin:0;font-family:' . self::F_BODY . ';font-size:15px;line-height:1.6;color:' . self::C_MUTED . ';">In deiner Nachricht war keine weitergeleitete Mail enthalten. So funktioniert es:</p>';
		$h .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:22px 0 0;border-top:1px solid ' . self::C_BORDER . ';">';
		foreach ( $steps as $i => $s ) {
			$h .= '<tr><td width="34" valign="top" style="padding:12px 0;border-bottom:1px solid ' . self::C_BORDER . ';font-family:' . self::F_DISPLAY . ';font-size:22px;color:' . self::C_MUTED . ';">' . ( $i + 1 ) . '</td>'
				. '<td style="padding:12px 0;border-bottom:1px solid ' . self::C_BORDER . ';font-family:' . self::F_BODY . ';font-size:14px;line-height:1.55;color:' . self::C_FG . ';">' . esc_html( $s ) . '</td></tr>';
		}
		$h .= '</table>' . self::footer( false );
		$t = array_merge( [ 'MailGuard · Prüfadresse', '', 'In deiner Nachricht war keine weitergeleitete Mail enthalten. So funktioniert es:', '' ], array_map( static fn( $s, $i ) => ( $i + 1 ) . '. ' . $s, $steps, array_keys( $steps ) ), [ '', self::footer_text( false ) ] );
		return [ 'subject' => 'MailGuard-Prüfung: keine weitergeleitete Mail gefunden', 'html' => self::shell( 'MailGuard-Prüfadresse', 'So leitest du eine verdächtige Mail zur Prüfung weiter.', $h ), 'text' => implode( "\n", $t ) ];
	}

	/** @return array{subject:string,html:string,text:string} */
	public static function limit( int $limit, bool $is_customer ) : array {
		$msg = sprintf( 'Du hast heute bereits %d Mails prüfen lassen. Das ist die Tagesgrenze der kostenlosen Prüfadresse; morgen geht es weiter.', $limit );
		$h   = self::kicker( 'Prüfadresse' )
			. '<h1 style="margin:28px 0 10px;font-family:' . self::F_DISPLAY . ';font-weight:400;font-size:40px;line-height:1.05;letter-spacing:0.02em;color:' . self::C_FG . ';">Tagesgrenze erreicht</h1>'
			. '<p style="margin:0;font-family:' . self::F_BODY . ';font-size:15px;line-height:1.6;color:' . self::C_MUTED . ';">' . esc_html( $msg ) . ' Weitere Mails von heute beantworten wir nicht.</p>'
			. self::footer( $is_customer );
		return [ 'subject' => 'MailGuard-Prüfung: Tagesgrenze erreicht', 'html' => self::shell( 'MailGuard-Prüfadresse', $msg, $h ), 'text' => "MailGuard · Prüfadresse\n\n" . $msg . " Weitere Mails von heute beantworten wir nicht.\n\n" . self::footer_text( $is_customer ) ];
	}

	// ---- Bausteine

	private static function kicker( string $what ) : string {
		return '<div style="font-family:' . self::F_MONO . ';font-size:12px;letter-spacing:0.14em;text-transform:uppercase;color:' . self::C_MUTED . ';"><span style="color:' . self::C_FG . ';font-weight:700;">MAILGUARD</span> &middot; ' . esc_html( $what ) . '</div>';
	}

	private static function section( string $t ) : string {
		return '<p style="margin:34px 0 12px;font-family:' . self::F_MONO . ';font-size:11px;letter-spacing:0.14em;text-transform:uppercase;color:' . self::C_MUTED . ';">' . esc_html( $t ) . '</p>';
	}

	private static function footer( bool $is_customer ) : string {
		$out = '';
		if ( ! $is_customer ) {
			$out .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:34px 0 0;border:1px solid ' . self::C_BORDER . ';border-radius:8px;"><tr><td style="padding:16px 18px;">'
				. '<div style="font-family:' . self::F_BODY . ';font-size:14px;line-height:1.55;color:' . self::C_FG . ';">MailGuard prüft dein Postfach automatisch und fängt solche Mails ab, bevor du sie öffnest. Funktioniert mit GMX, WEB.DE, iCloud, Outlook und jedem anderen Postfach.</div>'
				. '<div style="margin-top:10px;"><a href="' . self::SITE . '" target="_blank" style="font-family:' . self::F_BODY . ';font-size:14px;font-weight:600;color:' . self::C_FG . ';text-decoration:underline;">Mehr erfahren</a></div>'
				. '</td></tr></table>';
		}
		return $out . '<p style="margin:28px 0 0;font-family:' . self::F_BODY . ';font-size:12px;line-height:1.6;color:' . self::C_SUBTLE . ';">Automatische Einschätzung ohne Gewähr. Die weitergeleitete Mail wird für die Prüfung verarbeitet und danach nicht gespeichert. Du bekommst diese Antwort einmalig, weil du eine Mail an die Prüfadresse geschickt hast.</p>';
	}

	private static function footer_text( bool $is_customer ) : string {
		return ( $is_customer ? '' : "MailGuard prüft dein Postfach automatisch und fängt solche Mails ab, bevor du sie öffnest: " . self::SITE . "\n\n" )
			. 'Automatische Einschätzung ohne Gewähr. Die weitergeleitete Mail wird für die Prüfung verarbeitet und danach nicht gespeichert.';
	}

	private static function shell( string $title, string $preheader, string $inner ) : string {
		return '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml"><head>
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="dark"><meta name="supported-color-schemes" content="dark">
<title>' . esc_html( $title ) . '</title></head>
<body style="margin:0;padding:0;background:' . self::C_BG . ';color:' . self::C_FG . ';font-family:' . self::F_BODY . ';">
<span style="display:none !important;visibility:hidden;mso-hide:all;font-size:0;line-height:0;max-height:0;max-width:0;opacity:0;overflow:hidden;">' . esc_html( mb_substr( $preheader, 0, 110 ) ) . '</span>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background:' . self::C_BG . ';padding:32px 16px;"><tr><td align="center">
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="560" style="max-width:560px;width:100%;background:' . self::C_SURFACE . ';border:1px solid ' . self::C_BORDER . ';border-radius:12px;">
<tr><td style="padding:40px 36px;">' . $inner . '</td></tr></table>
<p style="margin:20px 0 0;font-family:' . self::F_MONO . ';font-size:11px;color:' . self::C_MUTED . ';letter-spacing:0.1em;text-transform:uppercase;text-align:center;">itdatex &middot; MAILGUARD</p>
</td></tr></table></body></html>';
	}
}
