<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Imap\Autoconfig;

/**
 * Orchestriert die 5 Autodiscover-Quellen mit Confidence + Source-Tagging.
 *
 * Reihenfolge:
 *   1. ProviderRegistry        (offline, high)    — Top-Provider hardcoded
 *   2. MozillaAutoconfig       (HTTP, high)       — Thunderbird ISPDB
 *   3. AppleIcloudDetector     (DNS-MX, high)     — iCloud+ Custom-Domains
 *   4. MicrosoftAutodiscover   (HTTP+XML, medium) — Custom-Domains auf MS 365
 *   5. SrvDiscovery            (DNS, medium)      — RFC 6186 SRV-Records
 *   6. LlmDiscovery            (HTTPS, low)       — KI in der Cloud, nur mit Einwilligung
 *
 * Erstes nicht-leeres Match gewinnt. Wenn alles fehlschlägt → null.
 *
 * Sondertyp: ProviderRegistry kann ein `no_imap`-Flag setzen
 * (ProtonMail, Tuta, Apple-Relay) — das returnen wir 1:1 weiter,
 * damit das Frontend einen klaren "kein IMAP verfügbar"-Hinweis zeigt.
 *
 * Stufe 6 übermittelt nur die Domain an die LLM-Cloud, nie Mailadresse
 * oder Mail-Inhalt. Sie läuft nur, wenn der Kunde in die Cloud-Analyse
 * eingewilligt hat (`$allow_llm`).
 */
final class Resolver {

	/**
	 * @return array{host?:string,port?:int,encryption?:string,oauth_provider?:string,note?:string,no_imap?:bool,domain?:string,source?:string,confidence?:string}|null
	 */
	public static function for_email( string $email, bool $allow_llm ) : ?array {
		$pos = strrpos( $email, '@' );
		if ( $pos === false ) { return null; }
		$domain = strtolower( substr( $email, $pos + 1 ) );

		// 1. Static
		$hit = ProviderRegistry::lookup_by_domain( $domain );
		if ( $hit ) { return $hit; }

		// 2. Mozilla
		$hit = MozillaAutoconfig::lookup( $domain );
		if ( $hit ) { return $hit; }

		// 3. Apple iCloud+ Custom Domain (DNS-MX)
		$hit = AppleIcloudDetector::lookup( $domain );
		if ( $hit ) { return $hit; }

		// 4. Microsoft Autodiscover (mit echter Email — manche Endpoints verlangen das)
		$hit = MicrosoftAutodiscover::lookup( $email );
		if ( $hit ) { return $hit; }

		// 5. DNS SRV
		$hit = SrvDiscovery::lookup( $domain );
		if ( $hit ) { return $hit; }

		if ( $allow_llm ) {
			$hit = LlmDiscovery::lookup( $domain );
			if ( $hit ) { return $hit; }
		}

		return null;
	}
}
