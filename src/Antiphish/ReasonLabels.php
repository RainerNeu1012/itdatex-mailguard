<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Antiphish;

/**
 * Lesbare Namen fuer Scan-Gruende (scan_reasons[].rule) in Mails an Kunden.
 * Gegenstueck zu assets/portal/reasonLabels.js und src/reasonLabels.js der App.
 */
final class ReasonLabels {

	private const MAP = [
		'sender_content_mismatch'            => 'Absender passt nicht zum Inhalt',
		'display_name_spoof'                 => 'Markenname im Absender gefälscht',
		'llm_second_opinion'                 => 'KI-Zweitmeinung',
		'llm_analysis'                       => 'Inhaltsanalyse',
		'crowd_domain'                       => 'Von mehreren Kunden gesperrt',
		'customer_blacklist'                 => 'Deine Sperrliste',
		'unresolvable_sender_domain'         => 'Absender-Domain existiert nicht',
		'unresolvable_link_domain'           => 'Link-Domain existiert nicht',
		'lookalike_domain'                   => 'Nachgeahmte Domain',
		'punycode_domain'                    => 'Sonderzeichen-Domain',
		'mixed_script_domain'                => 'Gemischte Schriftzeichen in Domain',
		'young_domain'                       => 'Sehr junge Domain',
		'reply_to_mismatch'                  => 'Antwort-Adresse weicht ab',
		'auth_spf_fail'                      => 'SPF fehlgeschlagen',
		'auth_dkim_fail'                     => 'DKIM fehlgeschlagen',
		'auth_dmarc_fail'                    => 'DMARC fehlgeschlagen',
		'urlhaus_hit'                        => 'Gemeldete Schad-URL',
		'url_reputation'                     => 'Von Google als gefährlich gemeldet',
		'url_shortener'                      => 'Kurzlink',
		'qrcode_in_mail'                     => 'QR-Code in der Mail',
		'quishing_suspicion'                 => 'QR-Code-Phishing-Verdacht',
		'cold_outreach'                      => 'Kaltakquise-Muster',
		'bec_heuristic'                      => 'Chef-Betrug-Muster',
		'email.url::url.long'                => 'Ungewöhnlich langer Link',
		'email.url::url.credential_keywords' => 'Login-Wörter im Link',
		'email.url::url.suspicious_tld'      => 'Link mit auffälliger Endung',
		'email.url::url.nonstandard_port'    => 'Link mit ungewöhnlichem Port',
		'email.url::url.shortener'           => 'Kurzlink',
		'email.url::url.many_subdomains'     => 'Link mit vielen Subdomains',
		'email.url::url.ip_host'             => 'Link auf IP-Adresse',
		'email.money_keywords'               => 'Geld-Wortfeld',
		'email.urgency_keywords'             => 'Zeitdruck-Formulierung',
		'email.shouting_subject'             => 'Betreff in Großbuchstaben',
		'attachment.malware_found'           => 'Schadsoftware im Anhang',
	];

	public static function label( string $rule ) : string {
		return self::MAP[ $rule ] ?? '';
	}
}
