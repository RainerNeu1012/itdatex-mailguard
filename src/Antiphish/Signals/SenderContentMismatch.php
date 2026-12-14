<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Antiphish\Signals;

/**
 * Absender passt nicht zum Inhalt: der Absender-Name nennt einen Dienst
 * ("1Password"), dessen Domain im Mailtext vorkommt (1password.com) oder von
 * der dieser Kunde frueher schon echte Mails unter demselben Namen bekam —
 * die Mail selbst kommt aber von einer ganz anderen Domain.
 *
 * Ergaenzt DisplayNameSpoof, das nur eine feste Markenliste kennt. Hier gibt
 * es keine Liste: die "behauptete" Domain ergibt sich aus Inhalt und Historie.
 *
 * Die Klasse ist bis auf history_for() rein (keine DB, kein Netz) und damit
 * gegen den Mailbestand rueckwaerts testbar.
 */
final class SenderContentMismatch {

	/** Voller Score bei Konto-/Login-Bezug, sonst nur ein schwacher Hinweis. */
	public const SCORE      = 40;
	public const SCORE_WEAK = 20;

	/** Woerter im Absender-Namen, die keine Marke bezeichnen. */
	private const STOP_WORDS = [
		'team', 'service', 'support', 'info', 'mail', 'news', 'newsletter', 'noreply', 'reply',
		'kundenservice', 'kundendienst', 'kundencenter', 'sicherheit', 'security', 'account', 'konto',
		'online', 'shop', 'store', 'deutschland', 'germany', 'gmbh', 'home', 'your', 'ihre', 'mein',
		'meine', 'notification', 'notifications', 'alert', 'alerts', 'update', 'updates', 'billing',
		'rechnung', 'customer', 'care', 'help', 'hilfe', 'admin', 'office', 'group', 'best', 'post',
		'bank', 'pay', 'direct', 'club', 'plus', 'live', 'media', 'world', 'web', 'app', 'apps',
	];

	/** Zweitlevel-Labels zusammengesetzter Endungen (co.uk, com.au, co.id, ...). */
	private const SECOND_LEVEL = [ 'co', 'com', 'net', 'org', 'ac', 'gov', 'edu', 'ne', 'or', 'gv' ];

	/**
	 * Plattformen, die im Namen ihrer Kunden versenden (Absender-Name = Haendler/Projekt,
	 * Adresse = Plattform). Nur fuer den Erstkontakt noetig; danach greift die Historie.
	 */
	private const ON_BEHALF_PLATFORMS = [
		'github.com', 'gitlab.com', 'stripe.com', 'zendesk.com', 'shopifyemail.com', 'shopify.com',
		'trustedshops.com', 'trustpilot.com', 'paypal.com', 'paypal.de', 'freshdesk.com', 'helpscout.net',
		'intercom-mail.com', 'mailchimpapp.net', 'mcsv.net', 'sendgrid.net', 'amazonses.com',
		'substack.com', 'eventbrite.com', 'docusign.net', 'calendly.com', 'atlassian.net',
	];

	/** Woerter, die auf Konto-/Sicherheits-Inhalt hindeuten (Deutsch + Englisch). */
	private const RISK_WORDS = '/\b(account|konto|sign[- ]?in|log[- ]?in|anmeld|passwor[dt]|kennwort|passkey|verif|best(ae|ä)tig|confirm|security|sicherheit|suspend|gesperrt|locked|device|ger(ae|ä)t|unusual|ungew(oe|ö)hnlich|action re(quired|quested)|handlungsbedarf|zahlung|payment|shared|vault|zugang|zugriff|access)/iu';

	/** Pfad-/Host-Bestandteile, die auf eine Login-Seite hindeuten. */
	private const LOGIN_URL = '~https?://([a-z0-9.-]+)/[^\s"\'<>)]*(login|signin|sign-in|verify|auth|secure|account|password|confirm|update)~i';

	/** Ab so vielen Tagen gilt eine Absender-Domain fuer diesen Namen als eingefuehrt. */
	private const ESTABLISHED_DAYS = 30;

	/**
	 * @param array<int,array{domain:string,first_seen:int}> $history Domains, die diesem Kunden
	 *        frueher unter demselben Absender-Namen geschrieben haben (registrierbare Domain).
	 * @param int $now Zeitpunkt der Mail (Unix), fuer die Einfuehrungs-Frist.
	 * @return array|null reason-struct oder null
	 */
	public static function check( string $from_name, string $from_addr, string $subject, string $body, string $auth_headers, array $history, int $now, int $address_first_seen = 0, bool $own_address = false ) : ?array {
		if ( $own_address ) { return null; } // eigene Mails (Gesendet-Ordner, Selbstversand)
		$tokens = self::name_tokens( $from_name );
		if ( ! $tokens ) { return null; }

		$from_addr = strtolower( trim( $from_addr ) );
		$at = strrpos( $from_addr, '@' );
		if ( $at === false ) { return null; }
		$sender_reg = self::registrable( substr( $from_addr, $at + 1 ) );
		if ( $sender_reg === '' ) { return null; }
		$legit_tokens = self::name_tokens( $from_name, 3 );
		if ( self::domain_matches_tokens( $sender_reg, $legit_tokens ) ) { return null; }
		if ( in_array( $sender_reg, self::ON_BEHALF_PLATFORMS, true ) ) { return null; }

		// Apple "E-Mail-Adresse verbergen": die echte Adresse steckt im Local-Part
		// (noreply_at_shop_de_ab12cd@privaterelay.appleid.com).
		if ( str_ends_with( $from_addr, '@privaterelay.appleid.com' ) ) {
			$local = self::fold( substr( $from_addr, 0, $at ) );
			foreach ( $legit_tokens as $t ) {
				if ( str_contains( $local, $t ) ) { return null; }
			}
		}

		// Genau diese Adresse schreibt dem Kunden schon laenger: kein Alarm.
		if ( $address_first_seen > 0 && ( $now - $address_first_seen ) >= self::ESTABLISHED_DAYS * DAY_IN_SECONDS ) {
			return null;
		}

		// Versand ueber Dienstleister: DKIM-Signatur der Marke selbst zaehlt als Absender.
		if ( preg_match_all( '/header\.d=([a-z0-9.-]+)/i', $auth_headers, $m ) ) {
			foreach ( $m[1] as $d ) {
				if ( self::domain_matches_tokens( self::registrable( strtolower( $d ) ), $legit_tokens ) ) { return null; }
			}
		}

		// Diese Domain schreibt dem Kunden schon laenger unter diesem Namen: kein Alarm.
		foreach ( $history as $h ) {
			if ( $h['domain'] === $sender_reg && ( $now - (int) $h['first_seen'] ) >= self::ESTABLISHED_DAYS * DAY_IN_SECONDS ) {
				return null;
			}
		}

		$claimed = '';
		$via     = '';
		foreach ( self::domains_in_text( $subject . ' ' . $body ) as $d ) {
			$reg = self::registrable( $d );
			if ( $reg !== $sender_reg && in_array( self::label( $reg ), $tokens, true ) ) {
				$claimed = $reg;
				$via     = 'content';
				break;
			}
		}
		if ( $claimed === '' ) {
			foreach ( $history as $h ) {
				if ( $h['domain'] !== $sender_reg && in_array( self::label( $h['domain'] ), $tokens, true ) ) {
					$claimed = $h['domain'];
					$via     = 'history';
					break;
				}
			}
		}
		if ( $claimed === '' ) { return null; }

		// Voller Score nur mit Konto-/Login-Bezug: Sicherheits-Vokabular oder ein Login-Link,
		// der weder zum Absender noch zur behaupteten Marke fuehrt.
		$strong = (bool) preg_match( self::RISK_WORDS, $subject . ' ' . mb_substr( wp_strip_all_tags( $body ), 0, 1500 ) );
		if ( ! $strong && preg_match_all( self::LOGIN_URL, $body, $lm ) ) {
			foreach ( $lm[1] as $host ) {
				$reg = self::registrable( strtolower( $host ) );
				if ( $reg !== $sender_reg && $reg !== $claimed ) { $strong = true; break; }
			}
		}

		$why = $via === 'content'
			? sprintf( 'im Text wird auf %s verwiesen', $claimed )
			: sprintf( 'echte Mails unter diesem Namen kamen bisher von %s', $claimed );
		return [
			'rule'        => 'sender_content_mismatch',
			'description' => sprintf(
				'Absender-Name "%s" und Inhalt passen nicht zur Absender-Adresse: %s, die Mail kommt aber von %s.',
				trim( $from_name ), $why, $sender_reg
			),
			'score'       => $strong ? self::SCORE : self::SCORE_WEAK,
			'detail'      => [ 'claimed' => $claimed, 'sender' => $sender_reg, 'via' => $via, 'strong' => $strong ],
		];
	}

	/**
	 * Historie dieses Kunden fuer Absender-Name und Adresse.
	 *
	 * @return array{domains:array<int,array{domain:string,first_seen:int}>, address_first_seen:int}
	 */
	public static function history_for( int $customer_id, string $from_name, string $from_addr, int $exclude_id = 0 ) : array {
		global $wpdb;
		$from_name = trim( $from_name );
		$out       = [ 'domains' => [], 'address_first_seen' => 0 ];
		if ( $customer_id <= 0 ) { return $out; }
		$t = $wpdb->prefix . 'mg_messages';
		if ( $from_name !== '' ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT SUBSTRING_INDEX(from_addr, '@', -1) AS d, MIN(COALESCE(date_hdr, fetched_at)) AS first_seen
				 FROM {$t} WHERE customer_id = %d AND from_name = %s AND id != %d GROUP BY d LIMIT 50",
				$customer_id, $from_name, $exclude_id
			), ARRAY_A );
			$doms = [];
			foreach ( $rows ?: [] as $r ) {
				$reg = self::registrable( strtolower( (string) $r['d'] ) );
				$ts  = (int) strtotime( (string) $r['first_seen'] . ' UTC' );
				if ( $reg === '' ) { continue; }
				if ( ! isset( $doms[ $reg ] ) || $ts < $doms[ $reg ]['first_seen'] ) {
					$doms[ $reg ] = [ 'domain' => $reg, 'first_seen' => $ts ];
				}
			}
			$out['domains'] = array_values( $doms );
		}
		if ( $from_addr !== '' ) {
			$first = $wpdb->get_var( $wpdb->prepare(
				"SELECT MIN(COALESCE(date_hdr, fetched_at)) FROM {$t} WHERE customer_id = %d AND from_addr = %s AND id != %d",
				$customer_id, $from_addr, $exclude_id
			) );
			$out['address_first_seen'] = $first ? (int) strtotime( $first . ' UTC' ) : 0;
		}
		return $out;
	}

	/**
	 * Kandidaten fuer den Markennamen: der ganze Name und seine einzelnen Woerter,
	 * jeweils klein und ohne Sonderzeichen, mindestens 4 Zeichen.
	 *
	 * @return string[]
	 */
	public static function name_tokens( string $from_name, int $min_len = 4 ) : array {
		$name = mb_strtolower( trim( $from_name ) );
		if ( $name === '' || str_contains( $name, '@' ) ) { return []; }
		$words = preg_split( '/[^a-z0-9äöüß]+/u', $name, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
		if ( ! $words || count( $words ) > 4 ) { return []; }
		$tokens = [ implode( '', $words ) ];
		foreach ( $words as $w ) { $tokens[] = $w; }
		$out = [];
		foreach ( $tokens as $t ) {
			$t = self::fold( $t );
			if ( strlen( $t ) >= $min_len && ! in_array( $t, self::STOP_WORDS, true ) && ! ctype_digit( $t ) ) {
				$out[ $t ] = true;
			}
		}
		return array_keys( $out );
	}

	/** mail.example.co.uk → example.co.uk */
	public static function registrable( string $fqdn ) : string {
		$fqdn  = trim( $fqdn, " .\t\n\r" );
		$parts = explode( '.', $fqdn );
		$n     = count( $parts );
		if ( $n < 2 ) { return ''; }
		if ( $n >= 3 && strlen( $parts[ $n - 1 ] ) === 2 && in_array( $parts[ $n - 2 ], self::SECOND_LEVEL, true ) ) {
			return $parts[ $n - 3 ] . '.' . $parts[ $n - 2 ] . '.' . $parts[ $n - 1 ];
		}
		return $parts[ $n - 2 ] . '.' . $parts[ $n - 1 ];
	}

	/** example.co.uk → example (ohne Bindestriche) */
	private static function label( string $registrable ) : string {
		$p = strpos( $registrable, '.' );
		return self::fold( $p === false ? $registrable : substr( $registrable, 0, $p ) );
	}

	private static function fold( string $s ) : string {
		$s = strtr( $s, [ 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss' ] );
		return (string) preg_replace( '/[^a-z0-9]/', '', $s );
	}

	/** Gehoert die Domain erkennbar zum Namen? (Label enthaelt Token oder umgekehrt) */
	private static function domain_matches_tokens( string $registrable, array $tokens ) : bool {
		$label = self::label( $registrable );
		if ( $label === '' ) { return false; }
		foreach ( $tokens as $t ) {
			if ( str_contains( $label, $t ) || ( strlen( $label ) >= 3 && str_contains( $t, $label ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return string[] Hostnamen aus URLs und blanken Domain-Nennungen
	 */
	private static function domains_in_text( string $text ) : array {
		$text = strtolower( $text );
		$out  = [];
		// URLs und www.-Nennungen: jede Endung
		if ( preg_match_all( '~(?:https?://|www\.)((?:[a-z0-9-]+\.)+[a-z]{2,24})~', $text, $m ) ) {
			foreach ( $m[1] as $h ) { $out[ $h ] = true; }
		}
		// Blanke Nennungen ("made by 1password.com"): nur gaengige Endungen, damit
		// "international.please" (fehlendes Leerzeichen nach Satzende) nicht zaehlt.
		if ( preg_match_all( '~(?<![a-z0-9@.-])((?:[a-z0-9-]+\.)+(?:de|com|net|org|eu|io|app|info|biz|at|ch|uk|fr|nl|it|es|us|me|tv|shop|online|cloud|ai))(?![a-z0-9-])~', $text, $m ) ) {
			foreach ( $m[1] as $h ) { $out[ $h ] = true; }
		}
		return array_slice( array_keys( $out ), 0, 60 );
	}
}
