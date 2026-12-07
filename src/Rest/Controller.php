<?php
declare( strict_types = 1 );

namespace Itdatex\Mailguard\Rest;

use Itdatex\Mailguard\Customer\ApiToken;
use Itdatex\Mailguard\Customer\Auth;
use Itdatex\Mailguard\Customer\Session;
use Itdatex\Mailguard\Customer\WebSession;
use Itdatex\Mailguard\Notify\Device as PushDevice;
use Itdatex\Mailguard\Notify\Notification;
use Itdatex\Mailguard\Imap\Account as ImapAccount;
use Itdatex\Mailguard\Imap\Action as ImapAction;
use Itdatex\Mailguard\Imap\Attachment as ImapAttachment;
use Itdatex\Mailguard\Imap\ClientFactory;
use Itdatex\Mailguard\Imap\Crypto as ImapCrypto;
use Itdatex\Mailguard\Imap\Folder as ImapFolder;
use Itdatex\Mailguard\Imap\ImapClient;
use Itdatex\Mailguard\Imap\Message as ImapMessage;
use Itdatex\Mailguard\Imap\PullService;
use Itdatex\Mailguard\Imap\SenderIndex;
use Itdatex\Mailguard\Imap\QuarantineService;
use Itdatex\Mailguard\Oauth\GoogleClient;
use Itdatex\Mailguard\Oauth\MicrosoftClient;
use Itdatex\Mailguard\Oauth\StateToken;
use Itdatex\Mailguard\Antiphish\Client as AntiphishClient;
use Itdatex\Mailguard\Antiphish\EradicateDomains;
use Itdatex\Mailguard\Outbound\ResendClient;
use Itdatex\Mailguard\Outbound\SentFolderMirror;
use Itdatex\Mailguard\Antiphish\AutoDestroySuggestions;
use Itdatex\Mailguard\Antiphish\PatternSuggestions;
use Itdatex\Mailguard\Antiphish\PurgeService;
use Itdatex\Mailguard\Antiphish\ScanService;
use Itdatex\Mailguard\Antiphish\Unsub;
use Itdatex\Mailguard\Antiphish\Subscriptions;
use Itdatex\Mailguard\Antiphish\UnsubService;
use Itdatex\Mailguard\Rules\PostboxRule;
use Itdatex\Mailguard\Rules\Rule;
use Itdatex\Mailguard\Rules\SharedRule;
use Itdatex\Mailguard\Rules\SharedRuleOptout;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

final class Controller {

	public const NAMESPACE = 'itdatex-mailguard/v1';

	public static function register() : void {
		register_rest_route( self::NAMESPACE, '/register', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'register_customer' ],
		] );

		register_rest_route( self::NAMESPACE, '/login', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'login' ],
		] );

		register_rest_route( self::NAMESPACE, '/logout', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'logout' ],
		] );

		register_rest_route( self::NAMESPACE, '/verify-email', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'verify_email' ],
		] );

		register_rest_route( self::NAMESPACE, '/forgot-password', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'forgot_password' ],
		] );

		register_rest_route( self::NAMESPACE, '/reset-password', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'reset_password' ],
		] );

		register_rest_route( self::NAMESPACE, '/me', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/cloud-consent', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_cloud_consent' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/digest', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_digest' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/health', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_health' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/activity', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_activity' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/trusted-devices', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_trusted_devices_list' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/trusted-devices/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_trusted_devices_revoke' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/sessions/revoke-all-others', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_revoke_all_other_sessions' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/breaches', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_breaches' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/breaches/mark-read', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_breaches_mark_read' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/2fa/setup', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_2fa_setup' ],
		] );
		register_rest_route( self::NAMESPACE, '/me/2fa/activate', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_2fa_activate' ],
		] );
		register_rest_route( self::NAMESPACE, '/me/webauthn/register-options', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_webauthn_register_options' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/webauthn/register', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_webauthn_register' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/webauthn/credentials', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_webauthn_list' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/webauthn/credentials/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_webauthn_revoke' ],
		] );

		register_rest_route( self::NAMESPACE, '/webauthn/login-options', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'webauthn_login_options' ],
		] );

		register_rest_route( self::NAMESPACE, '/2fa/reset-request', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'two_fa_reset_request' ],
		] );

		register_rest_route( self::NAMESPACE, '/2fa/reset-confirm', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'two_fa_reset_confirm' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/2fa/disable', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_2fa_disable' ],
		] );

		register_rest_route( self::NAMESPACE, '/mobile/login', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'mobile_login' ],
		] );

		register_rest_route( self::NAMESPACE, '/mobile/refresh', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'mobile_refresh' ],
		] );

		register_rest_route( self::NAMESPACE, '/mobile/logout', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'mobile_logout' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/tokens', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_tokens_list' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/tokens/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_tokens_revoke' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/push-devices', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'me_push_devices_list' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'me_push_devices_upsert' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/me/push-devices/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_push_devices_delete' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/web-sessions', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_web_sessions_list' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/web-sessions/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_web_sessions_revoke' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/notifications', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_notifications_list' ],
			'args'                => [
				'since_id'    => [ 'type' => 'integer', 'default' => 0 ],
				'limit'       => [ 'type' => 'integer', 'default' => 50 ],
				'unread_only' => [ 'type' => 'integer', 'default' => 0 ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/me/notifications/unread-count', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_notifications_unread_count' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/notifications/mark-seen', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'me_notifications_mark_seen' ],
		] );

		register_rest_route( self::NAMESPACE, '/accounts', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'accounts_list' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'accounts_create' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/accounts/(?P<id>\d+)', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'accounts_get' ],
			],
			[
				'methods'             => 'PATCH',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'accounts_update' ],
			],
			[
				'methods'             => 'DELETE',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'accounts_delete' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/accounts/(?P<id>\d+)/test', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'accounts_test' ],
		] );

		register_rest_route( self::NAMESPACE, '/accounts/(?P<id>\d+)/pull', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'accounts_pull' ],
		] );

		register_rest_route( self::NAMESPACE, '/accounts/(?P<id>\d+)/folders', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'folders_list' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'folders_create' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/accounts/(?P<id>\d+)/folders/discover', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'folders_discover' ],
		] );

		register_rest_route( self::NAMESPACE, '/folders/(?P<id>\d+)', [
			[
				'methods'             => 'PATCH',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'folders_patch' ],
			],
			[
				'methods'             => 'DELETE',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'folders_delete' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/folders/(?P<id>\d+)/test', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'folders_test' ],
		] );

		register_rest_route( self::NAMESPACE, '/folders/(?P<id>\d+)/pull', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'folders_pull' ],
		] );

		register_rest_route( self::NAMESPACE, '/oauth/microsoft/start', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'oauth_microsoft_start' ],
		] );

		register_rest_route( self::NAMESPACE, '/oauth/microsoft/callback', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'oauth_microsoft_callback' ],
		] );

		register_rest_route( self::NAMESPACE, '/oauth/google/start', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'oauth_google_start' ],
		] );

		register_rest_route( self::NAMESPACE, '/oauth/google/callback', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'oauth_google_callback' ],
		] );

		register_rest_route( self::NAMESPACE, '/accounts/(?P<id>\d+)/oauth/disconnect', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'oauth_disconnect' ],
		] );

		register_rest_route( self::NAMESPACE, '/imap/discover', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'imap_discover' ],
			'args'                => [
				'email' => [ 'type' => 'string', 'required' => true ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/imap/discover-public', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'imap_discover_public' ],
			'args'                => [
				'email' => [ 'type' => 'string', 'required' => true ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_list' ],
			'args'                => [
				'account_id'  => [ 'type' => 'integer' ],
				'unsub_only'  => [ 'type' => 'integer' ],
				'q'           => [ 'type' => 'string' ],
				'from_addr'   => [ 'type' => 'string' ],
				'fingerprint' => [ 'type' => 'string' ],
				'page'        => [ 'type' => 'integer', 'default' => 1 ],
				'per_page'    => [ 'type' => 'integer', 'default' => 25 ],
			],
		] );

		// Newsletter-Kampagnen-Gruppierung ueber body_fingerprint. Ein Klick
		// laesst den User alle Mails einer Kampagne mit einer Aktion abarbeiten,
		// statt jede einzeln.
		register_rest_route( self::NAMESPACE, '/inbox/campaigns', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_campaigns_list' ],
			'args'                => [
				'min_count' => [ 'type' => 'integer', 'default' => 3 ],
				'limit'     => [ 'type' => 'integer', 'default' => 100 ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/inbox/campaigns/(?P<fp>[a-f0-9]{16})/action', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_campaigns_action' ],
			'args'                => [
				'action' => [ 'type' => 'string', 'required' => true ],
			],
		] );

		// Alle offenen Regel-Vorschlaege des Customers in einem Rutsch —
		// spart Round-Trips in der Inbox, die pro Row entscheiden muss ob
		// ein Suggestion-Chip anzuzeigen ist.
		register_rest_route( self::NAMESPACE, '/senders/suggestions', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'sender_suggestions' ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/senders/purge', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_senders_purge' ],
			'args'                => [
				'from_addr' => [ 'type' => 'string', 'required' => true ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/senders/block', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_senders_block' ],
			'args'                => [
				'from_addr' => [ 'type' => 'string', 'required' => true ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/senders', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_senders' ],
			'args'                => [
				'account_id' => [ 'type' => 'integer' ],
				'unsub_only' => [ 'type' => 'integer' ],
				'verdict'    => [ 'type' => 'string' ],
				'q'          => [ 'type' => 'string' ],
				'page'       => [ 'type' => 'integer', 'default' => 1 ],
				'per_page'   => [ 'type' => 'integer', 'default' => 50 ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/stats', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_stats' ],
			'args'                => [
				'account_id' => [ 'type' => 'integer' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/dashboard', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'dashboard_summary' ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'inbox_get' ],
			],
			[
				'methods'             => 'DELETE',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'inbox_delete' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/body', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_message_body' ],
			'args'                => [ 'format' => [ 'type' => 'string' ] ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/attachments/(?P<aid>\d+)/content', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_attachment_content' ],
		] );

		// Outbound: Reply auf existierende Mail + Compose neu. Beide via
		// Resend (noreply@itdatex.support), Reply-To auf User's echte Adresse.
		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/reply', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_message_reply' ],
			'args'                => [
				'body' => [ 'type' => 'string', 'required' => true ],
				'subject_override' => [ 'type' => 'string' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/outbound/send', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'outbound_send' ],
			'args'                => [
				'to'         => [ 'type' => 'string', 'required' => true ],
				'subject'    => [ 'type' => 'string', 'required' => true ],
				'body'       => [ 'type' => 'string', 'required' => true ],
				'account_id' => [ 'type' => 'integer' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/outbound/config', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'outbound_config' ],
		] );

		// Operator-Settings: read-only Settings-View (Key wird als "gesetzt/leer"
		// zurueckgegeben, nicht als Klartext) plus write-only Update-Endpoint.
		register_rest_route( self::NAMESPACE, '/admin/settings', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'admin_settings_get' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'admin_settings_update' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/folders', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_folders' ],
			'args'                => [ 'account_id' => [ 'type' => 'integer' ] ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/seen', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_message_mark_seen' ],
			'args'                => [ 'seen' => [ 'type' => 'boolean', 'default' => true ] ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/rescan', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_rescan' ],
		] );

		// LLM-Feedback pro Mail: 👍/👎 auf das Modell-Verdict. Wird als
		// Snapshot gespeichert, damit spaeteres Feintuning die
		// urspruengliche Ground-Truth kennt (nicht das aktuelle
		// Rescan-Ergebnis).
		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/llm-feedback', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'llm_feedback_post' ],
			'args'                => [
				'thumbs' => [ 'type' => 'string', 'required' => true ],
				'note'   => [ 'type' => 'string' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/llm-feedback/recent', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'llm_feedback_recent' ],
			'args'                => [
				'limit'      => [ 'type' => 'integer', 'default' => 50 ],
				'filter'     => [ 'type' => 'string' ], // 'unrated' | 'up' | 'down' | ''
			],
		] );

		// Pattern-Vorschlaege: clustert verdaechtige Mails der letzten N Stunden
		// nach Domain / Anzeigename / Body-Fingerprint und schlaegt eine einzelne
		// Blacklist-Regel vor, die den ganzen Cluster wegraeumt. Read-only —
		// der User legt die Regel danach ueber den bestehenden /rules-POST an.
		register_rest_route( self::NAMESPACE, '/inbox/pattern-suggestions', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'pattern_suggestions' ],
			'args'                => [
				'window_hours' => [ 'type' => 'integer', 'default' => 72 ],
			],
		] );

		// Auto-Vernichten-Vorschlaege: ermittelt Domains, die der User
		// konsistent purge-t und nie zurueckholt — Kandidaten fuer die
		// Eradicate-Liste (Pre-Ingest-Filter, siehe EradicateDomains).
		register_rest_route( self::NAMESPACE, '/inbox/auto-destroy-suggestions', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'auto_destroy_suggestions' ],
			'args'                => [
				'window_days' => [ 'type' => 'integer', 'default' => 90 ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/attachments', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_attachments' ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/unsub-options', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_unsub_options' ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/unsubscribe', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_unsubscribe' ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/quarantine', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_quarantine' ],
		] );

		register_rest_route( self::NAMESPACE, '/inbox/messages/(?P<id>\d+)/purge', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'inbox_purge' ],
		] );

		register_rest_route( self::NAMESPACE, '/actions', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'actions_list' ],
			'args'                => [
				'page'       => [ 'type' => 'integer', 'default' => 1 ],
				'per_page'   => [ 'type' => 'integer', 'default' => 50 ],
				'account_id' => [ 'type' => 'integer' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/actions/(?P<id>\d+)/undo', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'actions_undo' ],
		] );

		register_rest_route( self::NAMESPACE, '/actions/(?P<id>\d+)/purge', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'actions_purge' ],
		] );

		register_rest_route( self::NAMESPACE, '/unsubs', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'unsubs_list' ],
			'args'                => [
				'page'       => [ 'type' => 'integer', 'default' => 1 ],
				'per_page'   => [ 'type' => 'integer', 'default' => 25 ],
				'account_id' => [ 'type' => 'integer' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/unsubs/(?P<id>\d+)/status', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'unsubs_status' ],
		] );

		register_rest_route( self::NAMESPACE, '/subscriptions', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'subscriptions_list' ],
			'args'                => [
				'page'       => [ 'type' => 'integer', 'default' => 1 ],
				'per_page'   => [ 'type' => 'integer', 'default' => 50 ],
				'account_id' => [ 'type' => 'integer' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/subscriptions/unsubscribe', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'subscriptions_unsubscribe' ],
		] );

		register_rest_route( self::NAMESPACE, '/subscriptions/purge', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'subscriptions_purge' ],
		] );

		register_rest_route( self::NAMESPACE, '/subscriptions/eradicate', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'subscriptions_eradicate' ],
		] );

		register_rest_route( self::NAMESPACE, '/scan/url', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'manual_scan_url' ],
		] );

		register_rest_route( self::NAMESPACE, '/scan/email', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'manual_scan_email' ],
		] );

		register_rest_route( self::NAMESPACE, '/scan/quota', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'scan_quota' ],
		] );

		register_rest_route( self::NAMESPACE, '/rules', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'rules_list' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'rules_create' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/rules/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'rules_delete' ],
		] );

		// Postfach-Regeln: multi-condition Filter, die nach dem Scan aber
		// vor Auto-Quarantaene greifen. Actions: move/delete/flag.
		register_rest_route( self::NAMESPACE, '/postbox-rules', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'postbox_rules_list' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'postbox_rules_create' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/postbox-rules/(?P<id>\d+)', [
			[
				'methods'             => 'PUT',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'postbox_rules_update' ],
			],
			[
				'methods'             => 'DELETE',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'postbox_rules_delete' ],
			],
		] );

		// Shared Rules (globale Spam-DB): read-only + opt-out fuer alle Kunden,
		// create/update/delete nur fuer Operator (require_operator).
		register_rest_route( self::NAMESPACE, '/shared-rules', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'shared_rules_list' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/shared-rules/(?P<id>\d+)/opt-out', [
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'shared_rules_opt_out_set' ],
			],
			[
				'methods'             => 'DELETE',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'shared_rules_opt_out_remove' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/admin/shared-rules', [
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'admin_shared_rules_create' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/admin/shared-rules/(?P<id>\d+)', [
			[
				'methods'             => 'PUT',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'admin_shared_rules_update' ],
			],
			[
				'methods'             => 'DELETE',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'admin_shared_rules_delete' ],
			],
		] );

		// Auto-Vernichten-Domains: persistente Liste, gegen die PullService
		// jede eingehende Mail prueft und Treffer sofort per EXPUNGE verwirft.
		register_rest_route( self::NAMESPACE, '/me/eradicate-domains', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'eradicate_domains_list' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'eradicate_domains_create' ],
			],
		] );

		register_rest_route( self::NAMESPACE, '/me/eradicate-domains/(?P<id>\d+)/purge-history', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'eradicate_domains_purge_history' ],
		] );

		register_rest_route( self::NAMESPACE, '/me/eradicate-domains/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'eradicate_domains_delete' ],
		] );

		// TLD-Block: gleiche Semantik wie EradicateDomains, aber matched
		// auf Absender-Domain-Endung (Geo-/TLD-Filter, z.B. `.tm`, `.icu`).
		register_rest_route( self::NAMESPACE, '/me/blocked-tlds', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'blocked_tlds_list' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'blocked_tlds_create' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/me/blocked-tlds/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'blocked_tlds_delete' ],
		] );

		// Content-Blocklist: Substring-Matches auf Subject/Body loeschen
		// Mails direkt beim Ingest per EXPUNGE. Scope subject|body|both,
		// case-sensitive und whole-word optional.
		register_rest_route( self::NAMESPACE, '/me/content-blocks', [
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'content_blocks_list' ],
			],
			[
				'methods'             => 'POST',
				'permission_callback' => '__return_true',
				'callback'            => [ __CLASS__, 'content_blocks_create' ],
			],
		] );
		register_rest_route( self::NAMESPACE, '/me/content-blocks/(?P<id>\d+)', [
			'methods'             => 'DELETE',
			'permission_callback' => '__return_true',
			'callback'            => [ __CLASS__, 'content_blocks_delete' ],
		] );
	}

	/**
	 * Cookie-basierter Customer-Auth-Check. Liefert customer_id oder WP_Error 401.
	 */
	private static function require_customer() {
		$me = Auth::current();
		if ( ! $me ) {
			return new WP_Error( 'not_authenticated', __( 'Anmeldung erforderlich.', 'itdatex-mailguard' ), [ 'status' => 401 ] );
		}
		return (int) $me['customer_id'];
	}

	/**
	 * In-process Rate-Limiter fuer Auth-Endpoints (login/forgot/reset/mobile_login/
	 * mobile_refresh/verify_email). Zaehlt Versuche pro IP in einem rolling window
	 * via WP-Transients und blockt bei Ueberschreitung mit HTTP 429 + Retry-After.
	 *
	 * Fail2ban deckt /wp-login.php ab, aber nicht REST — ohne Rate-Limit koennten
	 * Angreifer /wp-json/itdatex-mailguard/v1/login beliebig brute-forcen.
	 *
	 * $bucket: freier Bezeichner (login, forgot, …) — eigene Zaehler pro Endpoint,
	 *          damit ein stabiler Login nicht die Forgot-Retries verbraucht.
	 * $limit:  max. Versuche in $window Sekunden pro IP.
	 *
	 * @return WP_Error|null null wenn OK, WP_Error mit status=429 wenn geblockt.
	 */
	private static function throttle_auth( string $bucket, int $limit = 10, int $window = 300 ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : 'unknown';
		// Normalisieren damit IPv4-mapped IPv6 nicht als separater Bucket zaehlt.
		$ip  = preg_replace( '/^::ffff:/', '', $ip );
		$key = 'mg_auth_rl_' . $bucket . '_' . md5( $ip );
		$now = time();
		$ts  = (array) get_transient( $key );
		$ts  = array_values( array_filter( $ts, static fn( $t ) => is_int( $t ) && ( $now - $t ) < $window ) );
		if ( count( $ts ) >= $limit ) {
			$oldest = (int) $ts[0];
			$retry  = max( 1, $window - ( $now - $oldest ) );
			$resp   = new WP_Error( 'rate_limited', __( 'Zu viele Versuche. Bitte spaeter erneut probieren.', 'itdatex-mailguard' ), [ 'status' => 429, 'retry_after' => $retry ] );
			return $resp;
		}
		$ts[] = $now;
		set_transient( $key, $ts, $window );
		return null;
	}

	public static function accounts_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [
			'ok'    => true,
			'items' => ImapAccount::list_for_customer( $cid ),
		], 200 );
	}

	public static function accounts_get( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$row = ImapAccount::find_for_customer( (int) $req['id'], $cid );
		if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		return new WP_REST_Response( [ 'ok' => true, 'item' => ImapAccount::public_view( $row ) ], 200 );
	}

	public static function accounts_create( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }

		$quota_err = self::check_imap_quota( $cid );
		if ( $quota_err ) { return $quota_err; }

		$json = (array) $req->get_json_params();
		$err = self::validate_account_payload( $json, true );
		if ( $err ) { return $err; }
		$id = ImapAccount::create( $cid, $json );
		if ( ! $id ) { return new WP_Error( 'create_failed', __( 'Anlegen fehlgeschlagen.', 'itdatex-mailguard' ), [ 'status' => 500 ] ); }

		$row = ImapAccount::find_for_customer( $id, $cid );

		// Alle vorhandenen IMAP-Folder als aktive Pull-Folder mit uebernehmen.
		// Fallback: wenn die IMAP-LIST fehlschlaegt (z.B. bei OAuth-Refresh-Delay),
		// legen wir mindestens den vom User angegebenen Default-Folder / INBOX an,
		// damit der User nicht mit einem leeren Folder-Set daneben steht.
		$sync = ImapFolder::sync_from_imap( $row, $cid );
		if ( empty( $sync['ok'] ) || (int) ( $sync['added'] ?? 0 ) === 0 && ImapFolder::list_for_account( $id, $cid ) === [] ) {
			$default_folder = trim( (string) ( $json['folder'] ?? '' ) ) ?: 'INBOX';
			ImapFolder::create( $id, $cid, $default_folder );
		}

		return new WP_REST_Response( [ 'ok' => true, 'item' => ImapAccount::public_view( $row ), 'folder_sync' => $sync ], 201 );
	}

	/**
	 * Prüft, ob der Customer noch ein weiteres IMAP-Postfach anlegen darf.
	 * Pro-Gated nach Plan-Quota.
	 * Bei past_due wird noch erlaubt (Grace), bei canceled+abgelaufenem grace blockiert.
	 */
	private static function check_imap_quota( int $cid ) : ?WP_Error {
		global $wpdb;
		$cust = $wpdb->get_row( $wpdb->prepare(
			'SELECT plan_slug, plan_status, imap_quota, plan_grace_until FROM ' . $wpdb->prefix . 'mg_customers WHERE id = %d',
			$cid
		), ARRAY_A );
		if ( ! $cust ) { return new WP_Error( 'unknown_customer', '', [ 'status' => 401 ] ); }

		$status = (string) $cust['plan_status'];
		if ( $status === 'canceled' ) {
			$grace = (string) ( $cust['plan_grace_until'] ?? '' );
			if ( $grace === '' || strtotime( $grace . ' UTC' ) < time() ) {
				return new WP_Error( 'plan_canceled', __( 'Abo gekündigt. Postfach-Anlage ist deaktiviert. Bitte reaktivieren.', 'itdatex-mailguard' ), [ 'status' => 402 ] );
			}
		}

		$quota = (int) $cust['imap_quota'];
		if ( $quota <= 0 ) { $quota = 1; }

		$active = (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . $wpdb->prefix . "mg_imap_accounts WHERE customer_id = %d AND status != 'deleted'",
			$cid
		) );
		if ( $active >= $quota ) {
			return new WP_Error(
				'quota_exceeded',
				sprintf(
					__( 'Plan-Limit erreicht: %d von %d Postfächern in Nutzung. Bitte Plan upgraden.', 'itdatex-mailguard' ),
					$active, $quota
				),
				[ 'status' => 402, 'plan_slug' => $cust['plan_slug'], 'quota' => $quota, 'in_use' => $active ]
			);
		}
		return null;
	}

	public static function accounts_update( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id  = (int) $req['id'];
		$row = ImapAccount::find_for_customer( $id, $cid );
		if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		$json = (array) $req->get_json_params();
		$err = self::validate_account_payload( $json, false );
		if ( $err ) { return $err; }
		ImapAccount::update( $id, $cid, $json );
		$row = ImapAccount::find_for_customer( $id, $cid );
		return new WP_REST_Response( [ 'ok' => true, 'item' => ImapAccount::public_view( $row ) ], 200 );
	}

	public static function accounts_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id  = (int) $req['id'];
		if ( ! ImapAccount::find_for_customer( $id, $cid ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		ImapAccount::delete( $id, $cid );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function accounts_test( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id  = (int) $req['id'];
		$row = ImapAccount::find_for_customer( $id, $cid );
		if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		try {
			$client = \Itdatex\Mailguard\Imap\ClientFactory::connect_with_retry( $row );
			$probe = $client->probe();
			ImapAccount::record_test( $id, $cid, true, 'ok · messages=' . (int) $probe['messages'] );
			return new WP_REST_Response( [ 'ok' => true, 'probe' => $probe ], 200 );
		} catch ( \Throwable $e ) {
			ImapAccount::record_test( $id, $cid, false, $e->getMessage() );
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'connect_failed', 'detail' => $e->getMessage() ], 200 );
		}
	}

	public static function accounts_pull( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id  = (int) $req['id'];
		$res = PullService::pull_account( $id, $cid );
		$status = ! empty( $res['ok'] ) ? 200 : ( ( $res['error'] ?? '' ) === 'not_found' ? 404 : 502 );
		return new WP_REST_Response( $res, $status );
	}

	public static function inbox_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$filter = [
			'account_id' => (int) $req->get_param( 'account_id' ),
			'unsub_only' => (int) $req->get_param( 'unsub_only' ),
			'verdict'    => trim( (string) $req->get_param( 'verdict' ) ),
			'q'          => trim( (string) $req->get_param( 'q' ) ),
			'from_addr'  => trim( (string) $req->get_param( 'from_addr' ) ),
			'fingerprint'=> trim( (string) $req->get_param( 'fingerprint' ) ),
			'folder'     => trim( (string) $req->get_param( 'folder' ) ),
		];
		$page     = (int) $req->get_param( 'page' );
		$per_page = (int) $req->get_param( 'per_page' );
		$data = ImapMessage::list_for_customer( $cid, $filter, $page, $per_page );
		$data['ok'] = true;
		return new WP_REST_Response( $data, 200 );
	}

	public static function inbox_campaigns_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		global $wpdb;
		$min   = max( 2, min( 100, (int) $req['min_count'] ) );
		$limit = max( 1, min( 500, (int) $req['limit'] ) );
		$t     = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_MESSAGES;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT body_fingerprint,
					COUNT(*) AS message_count,
					MIN(from_addr) AS from_addr,
					MIN(from_name) AS from_name,
					SUM(quarantine_action_id IS NOT NULL) AS quarantined_count,
					SUM(has_unsub) AS unsub_count,
					SUBSTRING_INDEX(GROUP_CONCAT(subject ORDER BY id DESC SEPARATOR '\\n'), '\\n', 1) AS sample_subject,
					MIN(COALESCE(date_hdr, fetched_at)) AS first_seen,
					MAX(COALESCE(date_hdr, fetched_at)) AS last_seen,
					MAX(scan_verdict) AS max_verdict,
					MAX(scan_score) AS max_score
			 FROM {$t}
			 WHERE customer_id = %d AND body_fingerprint IS NOT NULL AND body_fingerprint <> ''
			 GROUP BY body_fingerprint
			 HAVING message_count >= %d
			 ORDER BY message_count DESC, last_seen DESC
			 LIMIT %d",
			$cid, $min, $limit
		), ARRAY_A ) ?: [];
		return new WP_REST_Response( [ 'ok' => true, 'items' => $rows ], 200 );
	}

	public static function inbox_campaigns_action( WP_REST_Request $req ) {
		$cid    = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$fp     = (string) $req['fp'];
		$json   = (array) $req->get_json_params();
		$action = strtolower( (string) ( $json['action'] ?? '' ) );
		if ( ! in_array( $action, [ 'quarantine', 'purge', 'whitelist', 'blacklist' ], true ) ) {
			return new WP_Error( 'bad_action', 'action muss quarantine|purge|whitelist|blacklist sein', [ 'status' => 400 ] );
		}
		global $wpdb;
		$t = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_MESSAGES;

		if ( $action === 'whitelist' || $action === 'blacklist' ) {
			// Absender aus der Kampagne holen (kann bei sehr generischen Kampagnen
			// mehrere sein — dann Regel pro Absender). LOWER dedupliziert.
			$addrs = $wpdb->get_col( $wpdb->prepare(
				"SELECT DISTINCT LOWER(from_addr) FROM {$t}
				 WHERE customer_id = %d AND body_fingerprint = %s AND from_addr <> ''",
				$cid, $fp
			) ) ?: [];
			$created = 0;
			foreach ( $addrs as $addr ) {
				$res = \Itdatex\Mailguard\Rules\Rule::create( $cid, [
					'kind'       => $action,
					'match_type' => 'from_addr',
					'pattern'    => $addr,
					'note'       => 'Kampagne ' . substr( $fp, 0, 8 ),
				] );
				if ( ! empty( $res['ok'] ) ) { $created++; }
			}
			return new WP_REST_Response( [ 'ok' => true, 'rules_created' => $created, 'senders' => $addrs ], 200 );
		}

		// quarantine / purge: iteriere alle IDs, wende Aktion an.
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$t} WHERE customer_id = %d AND body_fingerprint = %s ORDER BY id ASC",
			$cid, $fp
		) ) ?: [];
		$done = 0; $skipped = 0; $errors = 0;
		foreach ( $ids as $mid ) {
			if ( $action === 'quarantine' ) {
				$res = \Itdatex\Mailguard\Imap\QuarantineService::quarantine( (int) $mid, $cid, \Itdatex\Mailguard\Imap\Action::ACTOR_USER );
			} else {
				$res = \Itdatex\Mailguard\Imap\QuarantineService::purge_message( (int) $mid, $cid );
			}
			if ( ! empty( $res['ok'] ) ) { $done++; }
			elseif ( ( $res['error'] ?? '' ) === 'already_quarantined' ) { $skipped++; }
			else { $errors++; }
		}
		return new WP_REST_Response( [
			'ok' => true, 'action' => $action,
			'total' => count( $ids ), 'done' => $done, 'skipped' => $skipped, 'errors' => $errors,
		], 200 );
	}

	public static function inbox_senders_purge( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json      = (array) $req->get_json_params();
		$from_addr = trim( (string) ( $json['from_addr'] ?? '' ) );
		if ( $from_addr === '' ) {
			return new WP_Error( 'missing_from_addr', __( 'from_addr fehlt.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$res = PurgeService::hard_purge_sender( $cid, $from_addr );
		if ( ! empty( $res['ok'] ) && ! empty( $json['create_purge_rule'] ) ) {
			$res['rule'] = PurgeService::ensure_blacklist_rule(
				$cid, strtolower( $from_addr ), 'Auto: nach Vernichten angelegt', 'purge'
			);
		}
		$status = ! empty( $res['ok'] ) ? 200 : ( ( $res['error'] ?? '' ) === 'bad_from_addr' ? 400 : 502 );
		return new WP_REST_Response( $res, $status );
	}

	public static function inbox_senders_block( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json      = (array) $req->get_json_params();
		$from_addr = trim( (string) ( $json['from_addr'] ?? '' ) );
		if ( $from_addr === '' ) {
			return new WP_Error( 'missing_from_addr', __( 'from_addr fehlt.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$action = strtolower( trim( (string) ( $json['action'] ?? 'quarantine' ) ) );
		if ( ! in_array( $action, [ 'quarantine', 'purge' ], true ) ) {
			$action = 'quarantine';
		}
		$default_note = $action === 'purge' ? 'Auto-Vernichten aus Portal' : 'Blockiert aus Portal';
		$note = sanitize_text_field( (string) ( $json['note'] ?? $default_note ) );
		$res  = PurgeService::block_sender( $cid, $from_addr, $note, $action );
		$res['from_addr'] = strtolower( $from_addr );
		$status = ! empty( $res['ok'] ) ? 200 : ( ( $res['error'] ?? '' ) === 'bad_from_addr' ? 400 : 502 );
		return new WP_REST_Response( $res, $status );
	}

	public static function inbox_senders( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$filter = [
			'account_id' => (int) $req->get_param( 'account_id' ),
			'unsub_only' => (int) $req->get_param( 'unsub_only' ),
			'verdict'    => trim( (string) $req->get_param( 'verdict' ) ),
			'q'          => trim( (string) $req->get_param( 'q' ) ),
		];
		$page     = (int) $req->get_param( 'page' );
		$per_page = (int) $req->get_param( 'per_page' );
		$data = SenderIndex::list_for_customer( $cid, $filter, $page, $per_page );
		$data['ok'] = true;
		return new WP_REST_Response( $data, 200 );
	}

	public static function inbox_stats( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$aid = (int) $req->get_param( 'account_id' );
		return new WP_REST_Response( [ 'ok' => true, 'stats' => ImapMessage::stats_for_customer( $cid, $aid ) ], 200 );
	}

	/**
	 * Dashboard-Summary: alles was die Dashboard-View in einem Request braucht.
	 * Separater Endpoint damit die View nicht 5 Requests feuert.
	 */
	public static function dashboard_summary( WP_REST_Request $req ) {
		global $wpdb;
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }

		$stats = ImapMessage::stats_for_customer( $cid, 0 );

		$t_msg = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_MESSAGES;
		$t_act = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_ACTIONS;
		$t_imap = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_IMAP_ACCOUNTS;
		$t_rules = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_POSTBOX_RULES;
		$t_shared = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_SHARED_RULES;

		$today_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t_msg} WHERE customer_id = %d AND fetched_at >= UTC_DATE()",
			$cid
		) );
		$last_24h = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t_msg} WHERE customer_id = %d AND fetched_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)",
			$cid
		) );
		$purges_24h = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t_act} WHERE customer_id = %d AND action = 'purge' AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 24 HOUR)",
			$cid
		) );
		$quarantined_open = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t_act} WHERE customer_id = %d AND action = 'quarantine' AND status = 'done' AND undo_until IS NOT NULL AND undo_until > UTC_TIMESTAMP()",
			$cid
		) );

		$accounts = $wpdb->get_results( $wpdb->prepare(
			"SELECT a.id, a.label, a.username, a.status, a.last_test_ok, a.last_test_at,
			 (SELECT COUNT(*) FROM {$t_msg} m WHERE m.account_id = a.id AND m.customer_id = %d) AS mail_count
			 FROM {$t_imap} a
			 WHERE a.customer_id = %d
			 ORDER BY a.id ASC",
			$cid, $cid
		), ARRAY_A ) ?: [];

		$recent_actions = $wpdb->get_results( $wpdb->prepare(
			"SELECT action, from_addr_snap, subject_snap, verdict_snap, verdict_score_snap, source_folder, created_at
			 FROM {$t_act}
			 WHERE customer_id = %d
			 ORDER BY id DESC
			 LIMIT 12",
			$cid
		), ARRAY_A ) ?: [];

		$customer_rules_total = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$t_rules} WHERE customer_id = %d AND enabled = 1",
			$cid
		) );
		$shared_rules_total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t_shared} WHERE enabled = 1" );
		$shared_rules_top = $wpdb->get_results(
			"SELECT id, name, priority, hit_count, last_hit_at FROM {$t_shared} WHERE enabled = 1 ORDER BY priority ASC, id ASC LIMIT 8",
			ARRAY_A
		) ?: [];

		$operators = (array) \Itdatex\Mailguard\Admin\Settings::get( 'operator_customer_ids', [] );
		$is_operator = in_array( (int) $cid, array_map( 'intval', $operators ), true );

		return new WP_REST_Response( [
			'ok'              => true,
			'stats'           => $stats,
			'today'           => $today_count,
			'last_24h'        => $last_24h,
			'purges_24h'      => $purges_24h,
			'quarantined_open'=> $quarantined_open,
			'accounts'        => array_map( static function ( $a ) {
				return [
					'id'            => (int) $a['id'],
					'label'         => (string) ( $a['label'] ?: $a['username'] ),
					'username'      => (string) $a['username'],
					'status'        => (string) $a['status'],
					'last_test_ok'  => $a['last_test_ok'] === null ? null : (int) $a['last_test_ok'] === 1,
					'last_test_at'  => $a['last_test_at'],
					'mail_count'    => (int) $a['mail_count'],
				];
			}, $accounts ),
			'recent_actions'  => array_map( static function ( $a ) {
				return [
					'action'      => (string) $a['action'],
					'from_addr'   => (string) $a['from_addr_snap'],
					'subject'     => (string) $a['subject_snap'],
					'verdict'     => (string) $a['verdict_snap'],
					'score'       => $a['verdict_score_snap'] === null ? null : (int) $a['verdict_score_snap'],
					'folder'      => (string) $a['source_folder'],
					'created_at'  => (string) $a['created_at'],
				];
			}, $recent_actions ),
			'rules'           => [
				'customer_active' => $customer_rules_total,
				'shared_active'   => $shared_rules_total,
				'shared_top'      => array_map( static function ( $r ) {
					return [
						'id'          => (int) $r['id'],
						'name'        => (string) $r['name'],
						'priority'    => (int) $r['priority'],
						'hit_count'   => (int) $r['hit_count'],
						'last_hit_at' => $r['last_hit_at'],
					];
				}, $shared_rules_top ),
			],
			'is_operator'     => $is_operator,
		], 200 );
	}

	public static function inbox_get( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		global $wpdb;
		$row = ImapMessage::find_for_customer( (int) $req['id'], $cid );
		if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		$item = ImapMessage::public_view( $row );
		// Regel-Vorschlag aus Trust-Historie mitschicken — App/Portal rendert
		// den Banner in MessageDetail und ruft POST /rules an, wenn der User
		// zustimmt. Kein neuer Endpoint noetig.
		$suggestion = \Itdatex\Mailguard\Antiphish\SenderTrust::get_suggestion(
			$cid, (string) ( $row['from_addr'] ?? '' )
		);
		if ( $suggestion !== null ) {
			$item['sender_suggestion'] = $suggestion;
		}
		// Bereits abgegebenes LLM-Feedback, damit die App die 👍/👎-Buttons
		// beim erneuten Oeffnen vorbelegt.
		$t_fb = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_LLM_FEEDBACK;
		$fb = $wpdb->get_row( $wpdb->prepare(
			"SELECT thumbs, note FROM {$t_fb} WHERE customer_id = %d AND message_id = %d LIMIT 1",
			$cid, (int) $row['id']
		), ARRAY_A );
		if ( $fb ) {
			$item['llm_feedback'] = [
				'thumbs' => (string) $fb['thumbs'],
				'note'   => (string) $fb['note'],
			];
		}
		// Kampagnen-Groesse fuer den Chip in MessageDetail — 1 Query, indexiert.
		$fp = (string) ( $row['body_fingerprint'] ?? '' );
		if ( $fp !== '' ) {
			$t_msg = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_MESSAGES;
			$item['campaign_count'] = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$t_msg}
				 WHERE customer_id = %d AND body_fingerprint = %s",
				$cid, $fp
			) );
		}
		return new WP_REST_Response( [ 'ok' => true, 'item' => $item ], 200 );
	}

	public static function sender_suggestions( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		global $wpdb;
		$t = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_SENDER_TRUST;
		// Nur Rows die potenziell einen Vorschlag ausloesen — die eigentliche
		// Regel-Existence-Pruefung macht get_suggestion() selbst.
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT from_addr FROM {$t}
			 WHERE customer_id = %d
			   AND (quarantine_undo_count >= 2 OR quarantine_kept_count >= 3)",
			$cid
		), ARRAY_A ) ?: [];
		$out = [];
		foreach ( $rows as $r ) {
			$s = \Itdatex\Mailguard\Antiphish\SenderTrust::get_suggestion( $cid, (string) $r['from_addr'] );
			if ( $s !== null ) { $out[] = $s; }
		}
		return new WP_REST_Response( [ 'ok' => true, 'items' => $out, 'count' => count( $out ) ], 200 );
	}

	public static function inbox_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		ImapMessage::delete( (int) $req['id'], $cid );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function llm_feedback_post( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$mid  = (int) $req['id'];
		$body = (array) $req->get_json_params();
		$thumbs = strtolower( (string) ( $body['thumbs'] ?? '' ) );
		if ( ! in_array( $thumbs, [ 'up', 'down' ], true ) ) {
			return new WP_Error( 'bad_thumbs', 'thumbs muss up oder down sein', [ 'status' => 400 ] );
		}
		$note = mb_substr( (string) ( $body['note'] ?? '' ), 0, 500 );

		$msg = ImapMessage::find_for_customer( $mid, $cid );
		if ( ! $msg ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }

		// LLM-Reasoning aus scan_reasons ziehen — genau das was der User beim
		// Klicken vor Augen hatte, damit die Trainingsdaten dazu passen.
		$reasons = json_decode( (string) ( $msg['scan_reasons'] ?? '[]' ), true );
		$llm_txt = '';
		if ( is_array( $reasons ) ) {
			foreach ( $reasons as $r ) {
				if ( ( $r['rule'] ?? '' ) === 'llm_analysis' ) {
					$llm_txt = (string) ( $r['description'] ?? '' );
					break;
				}
			}
		}

		global $wpdb;
		$t = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_LLM_FEEDBACK;
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$t}
				(customer_id, message_id, from_addr_snap, verdict_snap, score_snap,
				 llm_reasoning_snap, thumbs, note, created_at)
			 VALUES (%d, %d, %s, %s, %s, %s, %s, %s, UTC_TIMESTAMP())
			 ON DUPLICATE KEY UPDATE
				thumbs             = VALUES(thumbs),
				note               = VALUES(note),
				verdict_snap       = VALUES(verdict_snap),
				score_snap         = VALUES(score_snap),
				llm_reasoning_snap = VALUES(llm_reasoning_snap),
				created_at         = UTC_TIMESTAMP()",
			$cid, $mid,
			(string) ( $msg['from_addr'] ?? '' ),
			(string) ( $msg['scan_verdict'] ?? '' ),
			$msg['scan_score'] !== null ? (int) $msg['scan_score'] : null,
			$llm_txt,
			$thumbs, $note
		) );
		return new WP_REST_Response( [ 'ok' => true, 'thumbs' => $thumbs ], 200 );
	}

	public static function llm_feedback_recent( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		global $wpdb;
		$limit  = max( 1, min( 200, (int) ( $req['limit'] ?? 50 ) ) );
		$filter = (string) ( $req['filter'] ?? '' );
		$t_msg  = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_MESSAGES;
		$t_fb   = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_LLM_FEEDBACK;

		// LEFT JOIN, damit bereits bewertete Mails den bisherigen thumbs-Status
		// mitliefern — die Batch-View markiert sie dann farblich.
		$where = "m.customer_id = %d AND m.scan_reasons LIKE '%%llm_analysis%%'";
		$args  = [ $cid ];
		if ( $filter === 'unrated' ) {
			$where .= ' AND f.id IS NULL';
		} elseif ( $filter === 'up' || $filter === 'down' ) {
			$where .= ' AND f.thumbs = %s';
			$args[] = $filter;
		}
		$args[] = $limit;

		$sql = "SELECT m.id, m.from_addr, m.from_name, m.subject, m.scan_verdict, m.scan_score,
				m.scan_reasons, m.date_hdr, m.fetched_at,
				f.thumbs AS feedback_thumbs, f.note AS feedback_note
			FROM {$t_msg} m
			LEFT JOIN {$t_fb} f ON f.message_id = m.id AND f.customer_id = m.customer_id
			WHERE {$where}
			ORDER BY m.id DESC
			LIMIT %d";
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ) ?: [];

		$out = [];
		foreach ( $rows as $r ) {
			$reasons = json_decode( (string) ( $r['scan_reasons'] ?? '[]' ), true );
			$llm_txt = '';
			if ( is_array( $reasons ) ) {
				foreach ( $reasons as $rr ) {
					if ( ( $rr['rule'] ?? '' ) === 'llm_analysis' ) {
						$llm_txt = (string) ( $rr['description'] ?? '' );
						break;
					}
				}
			}
			$out[] = [
				'id'              => (int) $r['id'],
				'from_addr'       => (string) $r['from_addr'],
				'from_name'       => (string) $r['from_name'],
				'subject'         => (string) $r['subject'],
				'scan_verdict'    => (string) $r['scan_verdict'],
				'scan_score'      => $r['scan_score'] !== null ? (int) $r['scan_score'] : null,
				'llm_reasoning'   => $llm_txt,
				'date_hdr'        => $r['date_hdr'],
				'feedback_thumbs' => $r['feedback_thumbs'] ?: null,
				'feedback_note'   => (string) ( $r['feedback_note'] ?? '' ),
			];
		}
		return new WP_REST_Response( [ 'ok' => true, 'items' => $out ], 200 );
	}

	public static function pattern_suggestions( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$window = (int) ( $req['window_hours'] ?? 72 );
		$items  = PatternSuggestions::for_customer( $cid, $window );
		return new WP_REST_Response( [
			'ok'           => true,
			'window_hours' => $window,
			'items'        => $items,
		], 200 );
	}

	public static function auto_destroy_suggestions( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$window = (int) ( $req['window_days'] ?? 90 );
		$items  = AutoDestroySuggestions::for_customer( $cid, $window );
		return new WP_REST_Response( [
			'ok'          => true,
			'window_days' => $window,
			'items'       => $items,
		], 200 );
	}

	public static function manual_scan_url( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$url  = trim( (string) ( $json['url'] ?? '' ) );
		if ( $url === '' || ! preg_match( '#^https?://#i', $url ) || strlen( $url ) > 4096 ) {
			return new WP_Error( 'bad_url', __( 'Ungueltige URL.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$q = ScanService::consume_manual_quota( $cid );
		if ( ! $q['allowed'] ) {
			$resp = new WP_REST_Response( [ 'ok' => false, 'error' => 'rate_limited', 'retry_after' => $q['retry_after'], 'limit' => $q['limit'] ], 429 );
			$resp->header( 'Retry-After', (string) $q['retry_after'] );
			return $resp;
		}
		$res = AntiphishClient::scan_url( $url );
		return self::scan_response( $res, $q );
	}

	public static function manual_scan_email( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json      = (array) $req->get_json_params();
		$cloud_ok  = ScanService::cloud_ok( $cid );
		$payload = [
			'subject'   => (string) ( $json['subject'] ?? '' ),
			'body'      => (string) ( $json['body'] ?? '' ),
			'from_addr' => isset( $json['from_addr'] ) && $json['from_addr'] !== '' ? (string) $json['from_addr'] : null,
			'allow_llm' => $cloud_ok,
		];
		if ( isset( $json['headers'] ) && is_array( $json['headers'] ) ) {
			$h = [];
			foreach ( $json['headers'] as $k => $v ) {
				if ( is_string( $k ) && is_scalar( $v ) ) {
					$h[ $k ] = (string) $v;
				}
			}
			$payload['headers'] = $h;
		}
		if ( $payload['subject'] === '' && $payload['body'] === '' ) {
			return new WP_Error( 'bad_input', __( 'Subject oder Body angeben.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$q = ScanService::consume_manual_quota( $cid );
		if ( ! $q['allowed'] ) {
			$resp = new WP_REST_Response( [ 'ok' => false, 'error' => 'rate_limited', 'retry_after' => $q['retry_after'], 'limit' => $q['limit'] ], 429 );
			$resp->header( 'Retry-After', (string) $q['retry_after'] );
			return $resp;
		}
		$res = AntiphishClient::scan_email( $payload );
		return self::scan_response( $res, $q );
	}

	public static function scan_quota( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		global $wpdb;
		$rate = max( 1, (int) \Itdatex\Mailguard\Admin\Settings::get( 'manual_scan_quota', 50 ) );
		$entries = (array) get_transient( 'itdatex_mg_quota_' . $cid );
		$now = time();
		$active = array_filter( $entries, static fn( $t ) => is_int( $t ) && ( $now - $t ) < DAY_IN_SECONDS );
		return new WP_REST_Response( [
			'ok' => true,
			'limit'     => $rate,
			'used'      => count( $active ),
			'remaining' => max( 0, $rate - count( $active ) ),
		], 200 );
	}

	private static function scan_response( $res, array $quota ) : WP_REST_Response {
		if ( is_wp_error( $res ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => $res->get_error_code(), 'detail' => $res->get_error_message() ], 502 );
		}
		$status = (int) ( $res['status'] ?? 500 );
		$resp = new WP_REST_Response( [
			'ok'        => $status < 400,
			'result'    => $res['body'],
			'remaining' => $quota['remaining'] ?? null,
			'limit'     => $quota['limit'] ?? null,
		], $status );
		return $resp;
	}

	public static function rules_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [ 'ok' => true, 'items' => Rule::list_for_customer( $cid ) ], 200 );
	}

	public static function rules_create( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$res = Rule::create( $cid, $json );
		if ( empty( $res['ok'] ) ) {
			$status = ( $res['error'] ?? '' ) === 'plan_limit_reached' ? 402 : 400;
			return new WP_REST_Response( $res, $status );
		}
		$row = Rule::find_for_customer( (int) $res['id'], $cid );
		return new WP_REST_Response( [ 'ok' => true, 'item' => Rule::public_view( $row ) ], 201 );
	}

	public static function rules_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( ! Rule::find_for_customer( $id, $cid ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		Rule::delete( $id, $cid );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function postbox_rules_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [ 'ok' => true, 'items' => PostboxRule::list_for_customer( $cid ) ], 200 );
	}

	public static function postbox_rules_create( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$res = PostboxRule::create( $cid, $json );
		if ( empty( $res['ok'] ) ) {
			return new WP_REST_Response( $res, 400 );
		}
		$row = PostboxRule::find_for_customer( (int) $res['id'], $cid );
		return new WP_REST_Response( [ 'ok' => true, 'item' => PostboxRule::public_view( $row ) ], 201 );
	}

	public static function postbox_rules_update( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		$json = (array) $req->get_json_params();
		$res = PostboxRule::update( $id, $cid, $json );
		if ( empty( $res['ok'] ) ) {
			$status = ( $res['error'] ?? '' ) === 'not_found' ? 404 : 400;
			return new WP_REST_Response( $res, $status );
		}
		$row = PostboxRule::find_for_customer( $id, $cid );
		return new WP_REST_Response( [ 'ok' => true, 'item' => PostboxRule::public_view( $row ) ], 200 );
	}

	public static function postbox_rules_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( ! PostboxRule::find_for_customer( $id, $cid ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		PostboxRule::delete( $id, $cid );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function shared_rules_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT * FROM ' . SharedRule::table() . ' ORDER BY priority ASC, id ASC', ARRAY_A ) ?: [];
		$items = array_map( static fn( $r ) => SharedRule::public_view( $r, $cid ), $rows );
		$operators = (array) \Itdatex\Mailguard\Admin\Settings::get( 'operator_customer_ids', [] );
		$is_operator = in_array( (int) $cid, array_map( 'intval', $operators ), true );
		return new WP_REST_Response( [ 'ok' => true, 'items' => $items, 'is_operator' => $is_operator ], 200 );
	}

	public static function shared_rules_opt_out_set( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( ! SharedRule::find( $id ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		SharedRuleOptout::set( $cid, $id );
		return new WP_REST_Response( [ 'ok' => true, 'opted_out' => true ], 200 );
	}

	public static function shared_rules_opt_out_remove( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		SharedRuleOptout::remove( $cid, $id );
		return new WP_REST_Response( [ 'ok' => true, 'opted_out' => false ], 200 );
	}

	public static function admin_shared_rules_create( WP_REST_Request $req ) {
		$cid = self::require_operator();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$res = SharedRule::create( $json );
		if ( empty( $res['ok'] ) ) {
			return new WP_REST_Response( $res, 400 );
		}
		$row = SharedRule::find( (int) $res['id'] );
		return new WP_REST_Response( [ 'ok' => true, 'item' => SharedRule::public_view( $row, $cid ) ], 201 );
	}

	public static function admin_shared_rules_update( WP_REST_Request $req ) {
		$cid = self::require_operator();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		$json = (array) $req->get_json_params();
		$res = SharedRule::update( $id, $json );
		if ( empty( $res['ok'] ) ) {
			$status = ( $res['error'] ?? '' ) === 'not_found' ? 404 : 400;
			return new WP_REST_Response( $res, $status );
		}
		$row = SharedRule::find( $id );
		return new WP_REST_Response( [ 'ok' => true, 'item' => SharedRule::public_view( $row, $cid ) ], 200 );
	}

	public static function admin_shared_rules_delete( WP_REST_Request $req ) {
		$cid = self::require_operator();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( ! SharedRule::find( $id ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		SharedRule::delete( $id );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function inbox_unsub_options( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$res = UnsubService::extract_for_message( (int) $req['id'], $cid );
		$status = ! empty( $res['ok'] ) ? 200 : ( ( $res['error'] ?? '' ) === 'not_found' ? 404 : 502 );
		return new WP_REST_Response( $res, $status );
	}

	public static function inbox_unsubscribe( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$idx  = isset( $json['option_idx'] ) ? (int) $json['option_idx'] : null;
		$res  = UnsubService::execute_for_message( (int) $req['id'], $cid, $idx );
		return new WP_REST_Response( $res, self::unsub_http_code( $res ) );
	}

	/**
	 * Mapping Unsub-Ergebnis → HTTP-Status.
	 *
	 * 200 = klarer Ausgang, den das UI anzeigen soll:
	 *       • ok (erfolgreich abgemeldet)
	 *       • needs_manual (User muss im Browser klicken)
	 *       • already (schon zuvor abgemeldet)
	 *       • endpoints_dead (Provider hat Abmelde-URL stillgelegt — echtes Ergebnis, kein Serverfehler)
	 * 404 = Ziel-Mail existiert nicht mehr
	 * 409 = parallele Abmeldung läuft bereits (Doppelklick-Lock)
	 * 422 = kein List-Unsubscribe-Header vorhanden (Client-seitig unlösbar)
	 * 502 = Backend-Fehler (API down, Timeout, unerwarteter Provider-Fehler)
	 *
	 * Trennt "unser Server hat gerade ein Problem" von "der Newsletter-Absender
	 * spielt nicht mit" — das UI kann darauf unterschiedlich reagieren, statt
	 * überall dieselbe rote 502-Fehlermeldung zu zeigen.
	 */
	private static function unsub_http_code( array $res ) : int {
		if ( ! empty( $res['ok'] ) )           return 200;
		if ( ! empty( $res['needs_manual'] ) ) return 200;
		if ( ( $res['reason'] ?? '' ) === 'endpoints_dead' ) return 200;
		return match ( (string) ( $res['error'] ?? '' ) ) {
			'plan_limit_reached' => 402,
			'not_found'      => 404,
			'in_progress'    => 409,
			'no_options',
			'no_option_picked' => 422,
			default          => 502,
		};
	}

	public static function inbox_quarantine( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$res = QuarantineService::quarantine( (int) $req['id'], $cid );
		$status = ! empty( $res['ok'] )
			? 200
			: match ( $res['error'] ?? '' ) {
				'not_found', 'account_gone', 'source_mail_gone' => 404,
				'already_quarantined'       => 409,
				'connect_failed', 'create_folder_failed', 'move_failed' => 502,
				default                     => 500,
			};
		return new WP_REST_Response( $res, $status );
	}

	public static function inbox_purge( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$mid  = (int) $req['id'];
		$json = (array) $req->get_json_params();
		// From-Adresse VOR dem Purge einfrieren — nach purge_message ist die
		// mg_messages-Row weg und wir koennen den Absender nicht mehr auslesen.
		$from_addr = '';
		if ( ! empty( $json['create_purge_rule'] ) ) {
			$msg = ImapMessage::find_for_customer( $mid, $cid );
			if ( $msg ) { $from_addr = strtolower( (string) ( $msg['from_addr'] ?? '' ) ); }
		}
		$res = QuarantineService::purge_message( $mid, $cid );
		if ( ! empty( $res['ok'] ) && $from_addr !== '' && str_contains( $from_addr, '@' ) ) {
			$res['rule'] = PurgeService::ensure_blacklist_rule(
				$cid, $from_addr, 'Auto: nach Vernichten angelegt', 'purge'
			);
		}
		$status = ! empty( $res['ok'] )
			? 200
			: match ( $res['error'] ?? '' ) {
				'not_found', 'account_gone'                                    => 404,
				'connect_failed', 'find_target_failed', 'expunge_failed',
				'target_uid_unknown'                                           => 502,
				default                                                        => 500,
			};
		return new WP_REST_Response( $res, $status );
	}

	public static function actions_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$page     = max( 1, (int) $req->get_param( 'page' ) );
		$per_page = max( 1, min( 100, (int) $req->get_param( 'per_page' ) ) );
		$aid      = (int) $req->get_param( 'account_id' );
		$data = ImapAction::list_for_customer( $cid, $page, $per_page, $aid );
		$data['ok'] = true;
		return new WP_REST_Response( $data, 200 );
	}

	public static function actions_undo( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$res = QuarantineService::undo( (int) $req['id'], $cid );
		$status = ! empty( $res['ok'] )
			? 200
			: match ( $res['error'] ?? '' ) {
				'not_found', 'account_gone'                                   => 404,
				'not_undoable', 'already_undone_or_failed', 'undo_expired'    => 409,
				'connect_failed', 'find_target_failed', 'move_failed',
				'target_uid_unknown'                                          => 502,
				default                                                       => 500,
			};
		return new WP_REST_Response( $res, $status );
	}

	public static function actions_purge( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$aid  = (int) $req['id'];
		$json = (array) $req->get_json_params();
		// Absender-Snapshot aus mg_actions ziehen bevor die Purge laeuft — der
		// Quarantine-Action-Row selbst bleibt zwar erhalten, aber wir wollen
		// den from_addr auch dann, wenn purge intern noch scheitert (dann
		// keine Regel; siehe Check auf $res['ok']).
		$from_addr = '';
		if ( ! empty( $json['create_purge_rule'] ) ) {
			$row = ImapAction::find_for_customer( $aid, $cid );
			if ( $row ) { $from_addr = strtolower( (string) ( $row['from_addr_snap'] ?? '' ) ); }
		}
		$res = QuarantineService::purge( $aid, $cid );
		if ( ! empty( $res['ok'] ) && $from_addr !== '' && str_contains( $from_addr, '@' ) ) {
			$res['rule'] = PurgeService::ensure_blacklist_rule(
				$cid, $from_addr, 'Auto: nach Vernichten angelegt', 'purge'
			);
		}
		$status = ! empty( $res['ok'] )
			? 200
			: match ( $res['error'] ?? '' ) {
				'not_found', 'account_gone'                => 404,
				'not_quarantine_action', 'not_purgeable'   => 409,
				'connect_failed', 'find_target_failed',
				'expunge_failed', 'target_uid_unknown'     => 502,
				default                                    => 500,
			};
		return new WP_REST_Response( $res, $status );
	}

	public static function unsubs_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$page     = (int) $req->get_param( 'page' );
		$per_page = (int) $req->get_param( 'per_page' );
		$aid      = (int) $req->get_param( 'account_id' );
		$data = Unsub::list_for_customer( $cid, $page ?: 1, $per_page ?: 25, $aid );
		$data['ok'] = true;
		return new WP_REST_Response( $data, 200 );
	}

	public static function folders_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$aid = (int) $req['id'];
		if ( ! ImapAccount::find_for_customer( $aid, $cid ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		return new WP_REST_Response( [ 'ok' => true, 'items' => ImapFolder::list_for_account( $aid, $cid ) ], 200 );
	}

	public static function folders_create( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$aid = (int) $req['id'];
		$account = ImapAccount::find_for_customer( $aid, $cid );
		if ( ! $account ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		$json = (array) $req->get_json_params();
		$names = $json['folders'] ?? null;
		if ( ! is_array( $names ) ) {
			$names = isset( $json['folder_name'] ) ? [ (string) $json['folder_name'] ] : [];
		}
		$quarantine = QuarantineService::quarantine_folder_for_account( $account );
		$created = []; $skipped = [];
		foreach ( $names as $n ) {
			$nm = trim( (string) $n );
			if ( $nm === '' ) { continue; }
			if ( $nm === $quarantine ) {
				$skipped[] = $nm;
				continue;
			}
			$id = ImapFolder::create( $aid, $cid, $nm );
			if ( $id ) { $created[] = $id; }
		}
		return new WP_REST_Response( [
			'ok'      => true,
			'created' => $created,
			'skipped' => $skipped,
			'items'   => ImapFolder::list_for_account( $aid, $cid ),
		], 201 );
	}

	public static function folders_discover( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$aid = (int) $req['id'];
		$row = ImapAccount::find_for_customer( $aid, $cid );
		if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		try {
			$client = ClientFactory::for_account( $row );
			$client->connect();
			$folders = $client->list_folders();
			$client->close();
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'connect_failed', 'detail' => $e->getMessage() ], 502 );
		}
		// Bereits konfigurierte Folder markieren + Quarantäne-Folder kennzeichnen,
		// damit das UI ihn nicht versehentlich als Pull-Ordner anbietet (sonst
		// würde der nächste Pull die quarantänisierten Mails wieder als neue Mails
		// einfangen).
		$configured = array_column( ImapFolder::list_for_account( $aid, $cid ), 'folder_name' );
		$cfg_set   = array_flip( $configured );
		$quar_name = QuarantineService::quarantine_folder_for_account( $row );
		foreach ( $folders as &$f ) {
			$f['configured']    = isset( $cfg_set[ $f['name'] ] );
			$f['is_quarantine'] = $f['name'] === $quar_name;
		}
		unset( $f );
		return new WP_REST_Response( [ 'ok' => true, 'items' => $folders ], 200 );
	}

	public static function folders_patch( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$fid = (int) $req['id'];
		if ( ! ImapFolder::find_for_customer( $fid, $cid ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		$json = (array) $req->get_json_params();
		if ( isset( $json['status'] ) ) {
			ImapFolder::update_status( $fid, $cid, (string) $json['status'] );
		}
		$row = ImapFolder::find_for_customer( $fid, $cid );
		return new WP_REST_Response( [ 'ok' => true, 'item' => ImapFolder::public_view( $row ) ], 200 );
	}

	public static function folders_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$fid = (int) $req['id'];
		if ( ! ImapFolder::find_for_customer( $fid, $cid ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		ImapFolder::delete( $fid, $cid );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function folders_test( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$fid = (int) $req['id'];
		$f   = ImapFolder::find_for_customer( $fid, $cid );
		if ( ! $f ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		$acc = ImapAccount::find_for_customer( (int) $f['account_id'], $cid );
		if ( ! $acc ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		try {
			$client = ClientFactory::for_account_folder( $acc, (string) $f['folder_name'] );
			$probe = $client->probe();
			ImapFolder::record_test( $fid, $cid, true, 'ok · messages=' . (int) $probe['messages'] );
			return new WP_REST_Response( [ 'ok' => true, 'probe' => $probe ], 200 );
		} catch ( \Throwable $e ) {
			ImapFolder::record_test( $fid, $cid, false, $e->getMessage() );
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'connect_failed', 'detail' => $e->getMessage() ], 200 );
		}
	}

	public static function folders_pull( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$fid = (int) $req['id'];
		$res = PullService::pull_folder( $fid, $cid );
		$status = ! empty( $res['ok'] ) ? 200 : ( ( $res['error'] ?? '' ) === 'not_found' ? 404 : 502 );
		return new WP_REST_Response( $res, $status );
	}

	public static function subscriptions_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$page     = max( 1, (int) $req->get_param( 'page' ) );
		$per_page = max( 1, min( 100, (int) $req->get_param( 'per_page' ) ) );
		$aid      = (int) $req->get_param( 'account_id' );
		$data = Subscriptions::list_for_customer( $cid, $page, $per_page, $aid );
		$data['ok']       = true;
		$data['page']     = $page;
		$data['per_page'] = $per_page;
		return new WP_REST_Response( $data, 200 );
	}

	public static function subscriptions_unsubscribe( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json      = (array) $req->get_json_params();
		$from_addr = strtolower( trim( (string) ( $json['from_addr'] ?? '' ) ) );
		if ( $from_addr === '' || ! str_contains( $from_addr, '@' ) ) {
			return new WP_Error( 'bad_input', __( 'from_addr fehlt.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$res = UnsubService::execute_for_sender( $cid, $from_addr );
		$res['from_addr'] = $from_addr;
		return new WP_REST_Response( $res, self::unsub_http_code( $res ) );
	}

	public static function subscriptions_purge( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json      = (array) $req->get_json_params();
		$from_addr = strtolower( trim( (string) ( $json['from_addr'] ?? '' ) ) );
		if ( $from_addr === '' || ! str_contains( $from_addr, '@' ) ) {
			return new WP_Error( 'bad_input', __( 'from_addr fehlt.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$auto_rule = ! empty( $json['auto_rule'] );
		$res = PurgeService::purge_sender( $cid, $from_addr, $auto_rule );
		$res['from_addr'] = $from_addr;
		return new WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 502 );
	}

	/**
	 * "Sender vernichten" — kombiniert Abmelde-Versuch + Blockieren + Hard-Purge
	 * in einem atomaren Aufruf. Server-seitig confirmieren, damit weder DevTools-
	 * Nutzer noch böse Curls das Nur-Frontend-Confirm umgehen können: das UI muss
	 * `confirm: 'VERNICHTEN'` mitschicken, sonst 422.
	 */
	public static function subscriptions_eradicate( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json      = (array) $req->get_json_params();
		$from_addr = strtolower( trim( (string) ( $json['from_addr'] ?? '' ) ) );
		$confirm   = trim( (string) ( $json['confirm'] ?? '' ) );
		if ( $from_addr === '' || ! str_contains( $from_addr, '@' ) ) {
			return new WP_Error( 'bad_input', __( 'from_addr fehlt.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		if ( strtoupper( $confirm ) !== 'VERNICHTEN' ) {
			return new WP_Error(
				'confirm_missing',
				__( 'Bestätigung fehlt — bitte "VERNICHTEN" eintippen, damit diese endgültige Aktion ausgeführt wird.', 'itdatex-mailguard' ),
				[ 'status' => 422 ]
			);
		}
		$res = UnsubService::eradicate_sender( $cid, $from_addr );
		if ( ! empty( $res['ok'] ) && ! empty( $json['create_purge_rule'] ) ) {
			// eradicate_sender legt via block_sender bereits eine Blacklist-Regel
			// mit action=quarantine an. Wir heben sie auf purge an, damit kuenftige
			// Mails direkt beim Scan expunget werden.
			$res['rule'] = PurgeService::ensure_blacklist_rule(
				$cid, $from_addr, 'Auto: nach Vernichten angelegt', 'purge'
			);
		}
		return new WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 502 );
	}

	/**
	 * GET /me/eradicate-domains — Liste der aktivierten Auto-Vernichten-Domains
	 * fuer den eingeloggten Kunden. Payload enthaelt Hit-Stats fuer die UI.
	 */
	public static function eradicate_domains_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [
			'ok'    => true,
			'items' => EradicateDomains::list_for_customer( $cid ),
		], 200 );
	}

	/**
	 * POST /me/eradicate-domains — Neue Domain in die Auto-Vernichten-Liste
	 * aufnehmen. Body: { domain: "example.com", purge_history?: bool }.
	 *
	 * Mit `purge_history: true` (default: false) laeuft direkt einmalig
	 * PurgeService::hard_purge_domain gegen alle bereits eingegangenen Mails
	 * der Domain — sinnvoll wenn der User "und Altbestand loeschen" will.
	 * Ohne purge_history greift der Filter nur fuer zukuenftige Pulls.
	 *
	 * Confirm-Guard analog zu subscriptions_eradicate: nur mit
	 * `confirm: "VERNICHTEN"` schreiben wir. So kann kein versehentlich
	 * durchgereichter POST eine ganze Domain sperren.
	 */
	public static function eradicate_domains_create( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json          = (array) $req->get_json_params();
		$domain        = strtolower( trim( (string) ( $json['domain'] ?? '' ) ) );
		$purge_history = ! empty( $json['purge_history'] );
		$confirm       = trim( (string) ( $json['confirm'] ?? '' ) );
		if ( $domain === '' ) {
			return new WP_Error( 'bad_input', __( 'domain fehlt.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		if ( strtoupper( $confirm ) !== 'VERNICHTEN' ) {
			return new WP_Error(
				'confirm_missing',
				__( 'Bestätigung fehlt — bitte "VERNICHTEN" eintippen, damit diese endgültige Aktion ausgeführt wird.', 'itdatex-mailguard' ),
				[ 'status' => 422 ]
			);
		}

		$added = EradicateDomains::add( $cid, $domain );
		if ( empty( $added['ok'] ) ) {
			return new WP_Error(
				(string) ( $added['error'] ?? 'insert_failed' ),
				__( 'Domain konnte nicht angelegt werden.', 'itdatex-mailguard' ),
				[ 'status' => 422 ]
			);
		}

		$out = [
			'ok'      => true,
			'id'      => (int) $added['id'],
			'domain'  => (string) $added['domain'],
			'existed' => ! empty( $added['existed'] ),
		];
		if ( $purge_history ) {
			$purge = PurgeService::hard_purge_domain( $cid, (string) $added['domain'] );
			$out['purge'] = $purge;
		}
		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * POST /me/eradicate-domains/{id}/purge-history — nachtraeglich alle
	 * bereits eingegangenen Mails der Domain per IMAP EXPUNGE loeschen.
	 * Confirm-Guard analog zum add-Flow.
	 */
	public static function eradicate_domains_purge_history( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		global $wpdb;
		$t = $wpdb->prefix . Installer::TABLE_ERADICATE_DOMAINS;
		$row = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, domain FROM {$t} WHERE id = %d AND customer_id = %d LIMIT 1",
			$id, $cid
		), ARRAY_A );
		if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		$json = (array) $req->get_json_params();
		$confirm = trim( (string) ( $json['confirm'] ?? '' ) );
		if ( strtoupper( $confirm ) !== 'VERNICHTEN' ) {
			return new WP_Error(
				'confirm_missing',
				__( 'Bestätigung fehlt — bitte "VERNICHTEN" eintippen, damit diese endgültige Aktion ausgeführt wird.', 'itdatex-mailguard' ),
				[ 'status' => 422 ]
			);
		}
		$res = \Itdatex\Mailguard\Antiphish\PurgeService::hard_purge_domain( $cid, (string) $row['domain'] );
		return new WP_REST_Response( [
			'ok'     => true,
			'domain' => (string) $row['domain'],
			'purge'  => $res,
		], 200 );
	}

	/**
	 * DELETE /me/eradicate-domains/{id} — Domain wieder freigeben. Zukuenftige
	 * Mails der Domain landen ab dem naechsten Pull wieder ganz normal in
	 * der Inbox.
	 */
	public static function eradicate_domains_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( $id <= 0 ) {
			return new WP_Error( 'bad_input', __( 'id fehlt.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$removed = EradicateDomains::remove( $cid, $id );
		if ( ! $removed ) {
			return new WP_Error( 'not_found', __( 'Domain nicht gefunden.', 'itdatex-mailguard' ), [ 'status' => 404 ] );
		}
		return new WP_REST_Response( [ 'ok' => true, 'id' => $id ], 200 );
	}

	public static function blocked_tlds_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [
			'ok'    => true,
			'items' => \Itdatex\Mailguard\Antiphish\BlockedTlds::list_for_customer( $cid ),
		], 200 );
	}

	public static function blocked_tlds_create( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$tld  = trim( (string) ( $json['tld'] ?? '' ) );
		if ( $tld === '' ) {
			return new WP_Error( 'missing_tld', 'tld fehlt', [ 'status' => 400 ] );
		}
		$res = \Itdatex\Mailguard\Antiphish\BlockedTlds::add( $cid, $tld );
		$status = ! empty( $res['ok'] ) ? 200 : ( ( $res['error'] ?? '' ) === 'bad_tld' ? 400 : 500 );
		return new WP_REST_Response( $res, $status );
	}

	public static function blocked_tlds_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( $id <= 0 ) {
			return new WP_Error( 'bad_input', 'id fehlt', [ 'status' => 400 ] );
		}
		$removed = \Itdatex\Mailguard\Antiphish\BlockedTlds::remove( $cid, $id );
		if ( ! $removed ) {
			return new WP_Error( 'not_found', 'Eintrag nicht gefunden', [ 'status' => 404 ] );
		}
		return new WP_REST_Response( [ 'ok' => true, 'id' => $id ], 200 );
	}

	public static function content_blocks_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [
			'ok'    => true,
			'items' => \Itdatex\Mailguard\Antiphish\ContentBlocks::list_for_customer( $cid ),
		], 200 );
	}

	public static function content_blocks_create( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json           = (array) $req->get_json_params();
		$pattern        = (string) ( $json['pattern'] ?? '' );
		$scope          = (string) ( $json['scope'] ?? 'both' );
		$case_sensitive = ! empty( $json['case_sensitive'] );
		$whole_word     = ! empty( $json['whole_word'] );
		if ( trim( $pattern ) === '' ) {
			return new WP_Error( 'missing_pattern', 'pattern fehlt', [ 'status' => 400 ] );
		}
		$res = \Itdatex\Mailguard\Antiphish\ContentBlocks::add( $cid, $pattern, $scope, $case_sensitive, $whole_word );
		$status = ! empty( $res['ok'] ) ? 200 : ( ( $res['error'] ?? '' ) === 'bad_pattern' ? 400 : 500 );
		return new WP_REST_Response( $res, $status );
	}

	public static function content_blocks_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( $id <= 0 ) {
			return new WP_Error( 'bad_input', 'id fehlt', [ 'status' => 400 ] );
		}
		$removed = \Itdatex\Mailguard\Antiphish\ContentBlocks::remove( $cid, $id );
		if ( ! $removed ) {
			return new WP_Error( 'not_found', 'Eintrag nicht gefunden', [ 'status' => 404 ] );
		}
		return new WP_REST_Response( [ 'ok' => true, 'id' => $id ], 200 );
	}

	public static function unsubs_status( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$res = UnsubService::status_refresh( (int) $req['id'], $cid );
		return new WP_REST_Response( $res, ! empty( $res['ok'] ) ? 200 : 502 );
	}

	/**
	 * Listet alle Ordner mit Message-Count pro Account. Wird von der App
	 * fuer die Ordner-Navigation genutzt. Ohne account_id: aggregiert
	 * ueber alle Accounts. Der Count kommt aus mg_messages (was wir
	 * tatsaechlich gefetched haben), nicht aus IMAP live — snappy UI.
	 */
	public static function inbox_folders( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$account_id = (int) $req->get_param( 'account_id' );

		global $wpdb;
		$t = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_MESSAGES;
		$where = 'customer_id = %d';
		$args = [ $cid ];
		if ( $account_id > 0 ) {
			$where .= ' AND account_id = %d';
			$args[] = $account_id;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT folder, account_id, COUNT(*) AS total,
				SUM(scan_verdict IN ('suspicious','dangerous')) AS risky,
				SUM(quarantine_action_id IS NOT NULL) AS quarantined
			 FROM {$t}
			 WHERE {$where} AND folder <> ''
			 GROUP BY folder, account_id
			 ORDER BY total DESC",
			$args
		), ARRAY_A ) ?: [];

		return new WP_REST_Response( [
			'ok'    => true,
			'items' => array_map( static fn( $r ) => [
				'folder'      => (string) $r['folder'],
				'account_id'  => (int) $r['account_id'],
				'total'       => (int) $r['total'],
				'risky'       => (int) $r['risky'],
				'quarantined' => (int) $r['quarantined'],
			], $rows ),
		], 200 );
	}

	/**
	 * Setzt / entfernt \\Seen IMAP-Flag auf der Server-Mail. Wird von der
	 * App aufgerufen sobald der User die Mail im Detail-View oeffnet —
	 * damit Outlook/iCloud auf dem Handy dieselbe Mail auch als gelesen
	 * anzeigen. Fehler swallowen — MailGuard bleibt funktionsfaehig auch
	 * wenn IMAP kurz nicht mag.
	 */
	public static function inbox_message_mark_seen( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$mid = (int) $req['id'];
		$msg = ImapMessage::find_for_customer( $mid, $cid );
		if ( ! $msg ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }

		$seen = (bool) ( $req['seen'] ?? true );
		$account_id = (int) ( $msg['account_id'] ?? 0 );
		$folder     = (string) ( $msg['folder']  ?? '' );
		$uid        = (int) ( $msg['imap_uid']   ?? 0 );
		if ( $account_id === 0 || $folder === '' || $uid === 0 ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_imap_ref' ], 200 );
		}
		$acct = ImapAccount::find_for_customer( $account_id, $cid );
		if ( ! $acct ) { return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_account' ], 200 ); }

		try {
			$client = ClientFactory::for_account( $acct );
			$client->connect();
			$client->select_folder( $folder );
			$ok = $seen ? $client->set_flag( $uid, '\\Seen' ) : $client->clear_flag( $uid, '\\Seen' );
			$client->close();
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'imap_error', 'message' => $e->getMessage() ], 200 );
		}
		return new WP_REST_Response( [ 'ok' => (bool) $ok, 'seen' => $seen ], 200 );
	}

	public static function inbox_rescan( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( ! ImapMessage::find_for_customer( $id, $cid ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		ScanService::reset_to_pending( $id, $cid );
		$res = ScanService::scan_message( $id );
		$row = ImapMessage::find_for_customer( $id, $cid );
		return new WP_REST_Response( [ 'ok' => $res['ok'] ?? false, 'item' => $row ? ImapMessage::public_view( $row ) : null ], 200 );
	}

	/**
	 * On-demand Full-Body-Fetch fuer die Read-View. Wir speichern in der
	 * DB nur den ~500-Zeichen-Preview; wenn der User die Mail wirklich
	 * oeffnen will, ziehen wir den Body live per IMAP nach.
	 *
	 * Query-Param `format=html`: liefert (leicht ge-strippten) HTML-Body,
	 * damit die App ihn in einem sandboxed iframe rendern kann. Standard
	 * ohne Param: Plain-Text (Rueckwaerts-Kompatibel v0.40.0).
	 */
	public static function inbox_message_body( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id  = (int) $req['id'];
		$msg = ImapMessage::find_for_customer( $id, $cid );
		if ( ! $msg ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }

		$account_id = (int) ( $msg['account_id'] ?? 0 );
		$folder     = (string) ( $msg['folder']  ?? '' );
		$uid        = (int) ( $msg['imap_uid']   ?? 0 );
		if ( $account_id === 0 || $folder === '' || $uid === 0 ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_imap_ref' ], 200 );
		}

		$acct = ImapAccount::find_for_customer( $account_id, $cid );
		if ( ! $acct ) { return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_account' ], 200 ); }

		$want_html = ( (string) ( $req['format'] ?? '' ) ) === 'html';

		try {
			$client = ClientFactory::for_account( $acct );
			$client->connect();
			$client->select_folder( $folder );
			if ( $want_html ) {
				$result = $client->fetch_body_html( $uid, 500000 );
				// Auto-Fallback: wenn kein HTML-Part existiert, probiere text
				// damit DMARC-Reports / plain-text-only-Mails nicht leer bleiben.
				if ( empty( $result['body'] ) ) {
					$text = $client->fetch_body_text( $uid, 100000 );
					if ( $text !== '' ) {
						$result = [ 'format' => 'text', 'body' => $text ];
					}
				}
			} else {
				$result = [ 'format' => 'text', 'body' => $client->fetch_body_text( $uid, 100000 ) ];
			}
			$client->close();
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( [
				'ok'    => false,
				'error' => 'fetch_failed',
				'message' => $e->getMessage(),
			], 200 );
		}

		// Fallback: wenn Live-Fetch leer blieb (Microsoft-OAuth-Session-Issue,
		// Mail hat echt keinen Body-Part etc.) nutze den beim Pull extrahierten
		// body_preview aus mg_messages. Der ist zwar auf 500 Zeichen gecappt,
		// gibt dem User aber wenigstens den Mail-Inhalt statt leerer Fläche.
		$body_out   = (string) $result['body'];
		$format_out = (string) $result['format'];
		$source     = 'live';
		if ( $body_out === '' ) {
			$preview = (string) ( $msg['body_preview'] ?? '' );
			if ( $preview !== '' ) {
				$body_out   = $preview;
				$format_out = 'text';
				$source     = 'db_preview';
			}
		}

		return new WP_REST_Response( [
			'ok'        => true,
			'format'    => $format_out,
			'body'      => $body_out,
			// Legacy Rueckwaerts-Kompatibilitaet fuer v0.40.0-Clients:
			'body_text' => $format_out === 'text' ? $body_out : '',
			'length'    => mb_strlen( $body_out ),
			'truncated' => $source === 'live' && mb_strlen( $body_out ) >= ( $want_html ? 500000 : 100000 ),
			'source'    => $source,
		], 200 );
	}

	/**
	 * Attachment-Content-Fetch on demand. IMAP-live-Zugriff auf die durch
	 * mg_attachments referenzierte part_num. Groessen-Cap konservativ:
	 * 20 MB max, damit ein Multi-GB-Video keinen PHP-Prozess sprengt.
	 * Response ist base64-kodiert im JSON — vermeidet Content-Type-Fragen
	 * und laesst den Client den Download-Blob selbst bauen.
	 */
	public static function inbox_attachment_content( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$mid = (int) $req['id'];
		$aid = (int) $req['aid'];
		$msg = ImapMessage::find_for_customer( $mid, $cid );
		if ( ! $msg ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }

		global $wpdb;
		$t = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_ATTACHMENTS;
		$att = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$t} WHERE id = %d AND customer_id = %d AND message_id = %d LIMIT 1",
			$aid, $cid, $mid
		), ARRAY_A );
		if ( ! $att ) { return new WP_Error( 'attach_not_found', '', [ 'status' => 404 ] ); }

		$account_id = (int) ( $msg['account_id'] ?? 0 );
		$folder     = (string) ( $msg['folder']  ?? '' );
		$uid        = (int) ( $msg['imap_uid']   ?? 0 );
		$part_num   = (string) ( $att['part_num'] ?? '' );
		$encoding   = (string) ( $att['encoding'] ?? '' );
		$size_hint  = (int) ( $att['size_bytes'] ?? 0 );
		if ( $account_id === 0 || $folder === '' || $uid === 0 || $part_num === '' ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_imap_ref' ], 200 );
		}

		$acct = ImapAccount::find_for_customer( $account_id, $cid );
		if ( ! $acct ) { return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_account' ], 200 ); }

		$max_bytes = 20 * 1024 * 1024; // 20 MB
		try {
			$client = ClientFactory::for_account( $acct );
			$client->connect();
			$client->select_folder( $folder );
			$content = $client->fetch_attachment_body( $uid, $part_num, $encoding, $max_bytes, $size_hint );
			$client->close();
		} catch ( \Throwable $e ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'fetch_failed', 'message' => $e->getMessage() ], 200 );
		}
		if ( $content === null ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'too_large_or_missing', 'size_hint' => $size_hint, 'max_bytes' => $max_bytes ], 200 );
		}

		return new WP_REST_Response( [
			'ok'         => true,
			'filename'   => (string) $att['filename'],
			'mime_type'  => (string) $att['mime_type'],
			'size_bytes' => strlen( $content ),
			'content_b64' => base64_encode( $content ),
		], 200 );
	}

	/**
	 * Zeigt der App/Portal ob Outbound-Send verfuegbar ist. Read-only —
	 * gibt keinen API-Key zurueck, nur ob er gesetzt ist.
	 */
	public static function outbound_config( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$key = trim( (string) \Itdatex\Mailguard\Admin\Settings::get( 'resend_api_key', '' ) );
		return new WP_REST_Response( [
			'ok'           => true,
			'available'    => $key !== '',
			'from_address' => (string) \Itdatex\Mailguard\Admin\Settings::get( 'resend_from_address', 'noreply@itdatex.support' ),
		], 200 );
	}

	/**
	 * Reply auf eine bestehende Mail. Nutzt die msg-Row als Basis
	 * (To=from_addr des Originals, In-Reply-To=msg_id_hdr, Subject=Re:...).
	 * Reply-To wird auf den IMAP-User des Original-Accounts gesetzt.
	 */
	public static function inbox_message_reply( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$mid  = (int) $req['id'];
		$msg  = ImapMessage::find_for_customer( $mid, $cid );
		if ( ! $msg ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }

		$to = trim( (string) ( $msg['from_addr'] ?? '' ) );
		if ( $to === '' ) { return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_original_from' ], 200 ); }

		$acct = ImapAccount::find_for_customer( (int) ( $msg['account_id'] ?? 0 ), $cid );
		$reply_to = $acct ? (string) ( $acct['username'] ?? '' ) : '';

		$json = (array) $req->get_json_params();
		$body = trim( (string) ( $json['body'] ?? '' ) );
		if ( $body === '' ) { return new WP_REST_Response( [ 'ok' => false, 'error' => 'empty_body' ], 200 ); }

		$original_subject = trim( (string) ( $msg['subject'] ?? '' ) );
		$subject = trim( (string) ( $json['subject_override'] ?? '' ) );
		if ( $subject === '' ) {
			$subject = stripos( $original_subject, 're:' ) === 0
				? $original_subject
				: 'Re: ' . $original_subject;
		}

		$msg_id_hdr = (string) ( $msg['msg_id_hdr'] ?? '' );
		$in_reply_to = $msg_id_hdr !== '' ? ( '<' . trim( $msg_id_hdr, '<>' ) . '>' ) : '';

		$res = ResendClient::send( [
			'to'          => $to,
			'subject'     => $subject,
			'reply_to'    => $reply_to,
			'body_text'   => $body,
			'in_reply_to' => $in_reply_to,
			'references'  => $in_reply_to,
		] );

		if ( ! empty( $res['ok'] ) ) {
			self::log_outbound_action( $cid, $mid, $to, $subject, 'reply', $res['id'] ?? '' );
			// Kopie im Sent-Ordner des User-Postfachs ablegen — fire-and-forget.
			$mirror = SentFolderMirror::mirror( $cid, (int) ( $msg['account_id'] ?? 0 ), [
				'to'          => $to,
				'subject'     => $subject,
				'body_text'   => $body,
				'in_reply_to' => $in_reply_to,
				'references'  => $in_reply_to,
			] );
			$res['sent_folder_mirror'] = $mirror;
		}
		return new WP_REST_Response( $res, 200 );
	}

	/**
	 * Compose neuer Mail (nicht als Reply). To/Subject/Body vom User.
	 * Reply-To = username des angegebenen account_id, oder Fallback des
	 * ersten Accounts wenn nicht gesetzt.
	 */
	public static function outbound_send( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$to      = trim( (string) ( $json['to']      ?? '' ) );
		$subject = trim( (string) ( $json['subject'] ?? '' ) );
		$body    = trim( (string) ( $json['body']    ?? '' ) );
		if ( $to === '' || $subject === '' || $body === '' ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'missing_fields' ], 200 );
		}
		if ( ! is_email( $to ) || strlen( $subject ) > 255 || strlen( $body ) > 100000 || preg_match( '/[\r\n]/', $subject ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'invalid_fields' ], 200 );
		}

		$acct_id = (int) ( $json['account_id'] ?? 0 );
		$acct = $acct_id > 0 ? ImapAccount::find_for_customer( $acct_id, $cid ) : null;
		if ( ! $acct ) {
			$all = ImapAccount::list_for_customer( $cid );
			$acct = $all[0] ?? null;
		}
		$reply_to = $acct ? (string) ( $acct['username'] ?? '' ) : '';

		$res = ResendClient::send( [
			'to'        => $to,
			'subject'   => $subject,
			'reply_to'  => $reply_to,
			'body_text' => $body,
		] );

		if ( ! empty( $res['ok'] ) ) {
			self::log_outbound_action( $cid, 0, $to, $subject, 'compose', $res['id'] ?? '' );
			if ( $acct ) {
				$mirror = SentFolderMirror::mirror( $cid, (int) $acct['id'], [
					'to'        => $to,
					'subject'   => $subject,
					'body_text' => $body,
				] );
				$res['sent_folder_mirror'] = $mirror;
			}
		}
		return new WP_REST_Response( $res, 200 );
	}

	private static function require_operator() {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$operators = (array) \Itdatex\Mailguard\Admin\Settings::get( 'operator_customer_ids', [] );
		if ( ! in_array( (int) $cid, array_map( 'intval', $operators ), true ) ) {
			return new WP_Error( 'not_operator', __( 'Site-Operator-Rechte erforderlich.', 'itdatex-mailguard' ), [ 'status' => 403 ] );
		}
		return (int) $cid;
	}

	public static function admin_settings_get( WP_REST_Request $req ) {
		$cid = self::require_operator();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$key = trim( (string) \Itdatex\Mailguard\Admin\Settings::get( 'resend_api_key', '' ) );
		return new WP_REST_Response( [
			'ok'                => true,
			'resend_key_set'    => $key !== '',
			'resend_key_masked' => $key !== '' ? ( substr( $key, 0, 4 ) . '…' . substr( $key, -4 ) ) : '',
			'resend_from_address' => (string) \Itdatex\Mailguard\Admin\Settings::get( 'resend_from_address', 'noreply@itdatex.support' ),
			'resend_from_name'    => (string) \Itdatex\Mailguard\Admin\Settings::get( 'resend_from_name', 'MailGuard User' ),
		], 200 );
	}

	public static function admin_settings_update( WP_REST_Request $req ) {
		$cid = self::require_operator();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$patch = [];
		if ( array_key_exists( 'resend_api_key', $json ) ) {
			$patch['resend_api_key'] = trim( (string) $json['resend_api_key'] );
		}
		if ( array_key_exists( 'resend_from_address', $json ) ) {
			$patch['resend_from_address'] = trim( (string) $json['resend_from_address'] );
		}
		if ( array_key_exists( 'resend_from_name', $json ) ) {
			$patch['resend_from_name'] = trim( (string) $json['resend_from_name'] );
		}
		if ( empty( $patch ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_changes' ], 200 );
		}
		$existing = (array) get_option( \Itdatex\Mailguard\Installer::OPTION_SETTINGS, [] );
		update_option( \Itdatex\Mailguard\Installer::OPTION_SETTINGS, array_merge( $existing, $patch ), false );
		return self::admin_settings_get( $req );
	}

	/**
	 * Persist Outbound-Sends in mg_actions als Audit-Trail.
	 * action='outbound_reply' oder 'outbound_compose'. Kein IMAP-Move —
	 * die gesendete Mail landet nicht automatisch im Sent-Folder (die
	 * Resend-API sendet nur — wenn der User die Mail im Sent-Folder haben
	 * will, muesste MailGuard sie via IMAP APPEND dort ablegen. Feature-TODO.)
	 */
	private static function log_outbound_action( int $cid, int $mid, string $to, string $subject, string $kind, string $resend_id ) : void {
		global $wpdb;
		$t = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_ACTIONS;
		$wpdb->insert( $t, [
			'customer_id'   => $cid,
			'account_id'    => 0,
			'message_id'    => $mid,
			'action'        => 'outbound_' . $kind,
			'subject_snap'  => mb_substr( $subject, 0, 500 ),
			'from_addr_snap' => mb_substr( $to, 0, 320 ),
			'status'        => 'done',
			'actor'         => 'user',
			'created_at'    => current_time( 'mysql', true ),
		] );
	}

	public static function inbox_attachments( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req['id'];
		if ( ! ImapMessage::find_for_customer( $id, $cid ) ) {
			return new WP_Error( 'not_found', '', [ 'status' => 404 ] );
		}
		return new WP_REST_Response( [ 'ok' => true, 'items' => ImapAttachment::list_for_message( $id, $cid ) ], 200 );
	}

	private static function validate_account_payload( array $json, bool $is_create ) {
		if ( $is_create ) {
			$is_oauth = isset( $json['auth_type'] ) && str_starts_with( (string) $json['auth_type'], 'oauth_' );
			$required = $is_oauth ? [ 'host', 'username' ] : [ 'host', 'username', 'password' ];
			foreach ( $required as $k ) {
				if ( empty( $json[ $k ] ) ) {
					return new WP_Error( 'bad_input', sprintf( __( 'Feld %s ist erforderlich.', 'itdatex-mailguard' ), $k ), [ 'status' => 400 ] );
				}
			}
		}
		if ( isset( $json['encryption'] ) && ! in_array( $json['encryption'], [ 'ssl', 'tls', 'none' ], true ) ) {
			return new WP_Error( 'bad_input', __( 'Ungueltige Encryption.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		if ( isset( $json['port'] ) ) {
			$p = (int) $json['port'];
			if ( $p < 1 || $p > 65535 ) {
				return new WP_Error( 'bad_input', __( 'Ungueltiger Port.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
			}
		}
		if ( array_key_exists( 'auto_quarantine_min_score', $json ) ) {
			$raw = $json['auto_quarantine_min_score'];
			if ( $raw !== null && $raw !== '' && $raw !== 0 && $raw !== '0' ) {
				$v   = (int) $raw;
				$min = \Itdatex\Mailguard\Installer::AUTO_QUARANTINE_MIN_SCORE;
				if ( $v < $min || $v > 100 ) {
					return new WP_Error( 'bad_input', sprintf(
						__( 'Auto-Quarantäne-Schwelle muss zwischen %d und 100 liegen.', 'itdatex-mailguard' ),
						$min
					), [ 'status' => 400 ] );
				}
			}
		}
		return null;
	}

	public static function register_customer( WP_REST_Request $req ) {
		// Register ist teurer (DB-Write + Email). Striktere Limitierung als Login.
		if ( $err = self::throttle_auth( 'register', 5, 900 ) ) { return $err; }
		$json     = (array) $req->get_json_params();
		$email    = (string) ( $json['email'] ?? '' );
		$password = (string) ( $json['password'] ?? '' );
		$res = Auth::register( $email, $password );
		return self::respond( $res );
	}

	public static function me_trusted_devices_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [ 'ok' => true, 'items' => \Itdatex\Mailguard\Customer\TrustDevice::list_for_customer( $cid ) ], 200 );
	}

	public static function me_trusted_devices_revoke( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req->get_param( 'id' );
		$ok = \Itdatex\Mailguard\Customer\TrustDevice::revoke( $id, $cid );
		return new WP_REST_Response( [ 'ok' => $ok ], $ok ? 200 : 404 );
	}

	public static function login( WP_REST_Request $req ) {
		if ( $err = self::throttle_auth( 'login', 10, 300 ) ) { return $err; }
		$json     = (array) $req->get_json_params();
		$email    = (string) ( $json['email'] ?? '' );
		$password = (string) ( $json['password'] ?? '' );
		$two_fa   = (string) ( $json['two_fa_code'] ?? '' );
		$remember = ! empty( $json['remember_device'] );
		$webauthn = is_array( $json['webauthn'] ?? null ) ? $json['webauthn'] : null;
		$res = Auth::login( $email, $password, $two_fa, $remember, $webauthn );
		return self::respond( $res );
	}

	public static function logout( WP_REST_Request $req ) {
		return self::respond( Auth::logout() );
	}

	public static function verify_email( WP_REST_Request $req ) {
		if ( $err = self::throttle_auth( 'verify', 20, 600 ) ) { return $err; }
		$json     = (array) $req->get_json_params();
		$token    = (string) ( $json['token'] ?? '' );
		$platform = trim( (string) ( $json['platform'] ?? '' ) );
		$name     = trim( (string) ( $json['device_name'] ?? '' ) );

		$res = Auth::verify_email( $token );

		// Nur bei erfolgreichem Verify + explizit angegebener platform
		// zusaetzlich Access/Refresh-Token ausgeben (fuer Auto-Login in der
		// Desktop-/Mobile-App via mailguard://verify?token=…). Der klassische
		// Browser-Flow ohne platform aendert sich nicht — er nutzt weiter
		// Cookie/Session und leitet dann zum Login weiter.
		if ( empty( $res['ok'] ) || $platform === '' ) {
			return self::respond( $res );
		}

		$cid = (int) $res['customer_id'];
		Session::start( $cid );
		$pair = ApiToken::issue( $cid, $platform, $name );
		$me   = Auth::current();

		return new WP_REST_Response( [
			'ok'                 => true,
			'customer_id'        => $cid,
			'email'              => (string) ( $res['email'] ?? '' ),
			'token_id'           => $pair['token_id'],
			'access_token'       => $pair['access_token'],
			'refresh_token'      => $pair['refresh_token'],
			'access_expires_at'  => gmdate( 'c', $pair['access_expires_at'] ),
			'refresh_expires_at' => gmdate( 'c', $pair['refresh_expires_at'] ),
			'customer'           => $me,
		], 200 );
	}

	public static function forgot_password( WP_REST_Request $req ) {
		if ( $err = self::throttle_auth( 'forgot', 5, 600 ) ) { return $err; }
		$json  = (array) $req->get_json_params();
		$email = (string) ( $json['email'] ?? '' );
		return self::respond( Auth::forgot_password( $email ) );
	}

	public static function reset_password( WP_REST_Request $req ) {
		if ( $err = self::throttle_auth( 'reset', 20, 600 ) ) { return $err; }
		$json     = (array) $req->get_json_params();
		$token    = (string) ( $json['token'] ?? '' );
		$password = (string) ( $json['password'] ?? '' );
		return self::respond( Auth::reset_password( $token, $password ) );
	}

	public static function me( WP_REST_Request $req ) {
		$me = Auth::current();
		if ( ! $me ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'not_authenticated' ], 401 );
		}
		return new WP_REST_Response( [ 'ok' => true, 'customer' => $me ], 200 );
	}

	/**
	 * Bearer-Token-Login fuer die mobile App. Verwendet dieselbe Passwort-
	 * Validierung wie Auth::login(); zusaetzlich zur Cookie-Session (harmlos
	 * fuer Nicht-Browser-Clients) wird ein DB-Backed Access/Refresh-Token-Paar
	 * ausgegeben. Client speichert die Tokens in Preferences/Keychain.
	 */
	public static function mobile_login( WP_REST_Request $req ) {
		if ( $err = self::throttle_auth( 'mobile_login', 10, 300 ) ) { return $err; }
		$json     = (array) $req->get_json_params();
		$email    = (string) ( $json['email'] ?? '' );
		$password = (string) ( $json['password'] ?? '' );
		$two_fa   = (string) ( $json['two_fa_code'] ?? '' );
		$platform = (string) ( $json['platform'] ?? 'unknown' );
		$name     = (string) ( $json['device_name'] ?? '' );

		$res = Auth::login( $email, $password, $two_fa );
		if ( empty( $res['ok'] ) ) {
			return self::respond( $res );
		}
		$cid  = (int) $res['customer_id'];
		$pair = ApiToken::issue( $cid, $platform, $name );
		$me   = Auth::current();

		return new WP_REST_Response( [
			'ok'                 => true,
			'token_id'           => $pair['token_id'],
			'access_token'       => $pair['access_token'],
			'refresh_token'      => $pair['refresh_token'],
			'access_expires_at'  => gmdate( 'c', $pair['access_expires_at'] ),
			'refresh_expires_at' => gmdate( 'c', $pair['refresh_expires_at'] ),
			'customer'           => $me,
		], 200 );
	}

	public static function mobile_refresh( WP_REST_Request $req ) {
		// Grosszuegig damit normal rotierende Clients nicht blockiert werden,
		// aber trotzdem Schutz gegen Enum von refresh_token.
		if ( $err = self::throttle_auth( 'mobile_refresh', 60, 300 ) ) { return $err; }
		$json  = (array) $req->get_json_params();
		$token = (string) ( $json['refresh_token'] ?? '' );
		if ( $token === '' ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'missing_refresh_token' ], 400 );
		}
		$pair = ApiToken::refresh( $token );
		if ( ! $pair ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'invalid_refresh_token' ], 401 );
		}
		return new WP_REST_Response( [
			'ok'                 => true,
			'token_id'           => $pair['token_id'],
			'access_token'       => $pair['access_token'],
			'refresh_token'      => $pair['refresh_token'],
			'access_expires_at'  => gmdate( 'c', $pair['access_expires_at'] ),
			'refresh_expires_at' => gmdate( 'c', $pair['refresh_expires_at'] ),
		], 200 );
	}

	public static function mobile_logout( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		// Der Bearer-Token in der aktuellen Request-Header wird revoked.
		$hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? ( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '' );
		if ( stripos( (string) $hdr, 'Bearer ' ) === 0 ) {
			ApiToken::revoke_by_hash( trim( substr( (string) $hdr, 7 ) ), $cid );
		}
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function me_tokens_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [ 'ok' => true, 'items' => ApiToken::list_for_customer( $cid ) ], 200 );
	}

	public static function me_tokens_revoke( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		ApiToken::revoke( (int) $req['id'], $cid );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function me_push_devices_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [ 'ok' => true, 'items' => PushDevice::list_for_customer( $cid ) ], 200 );
	}

	public static function me_push_devices_upsert( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$id   = PushDevice::upsert( $cid, [
			'fcm_token'    => (string) ( $json['fcm_token'] ?? '' ),
			'platform'     => (string) ( $json['platform'] ?? 'unknown' ),
			'device_label' => (string) ( $json['device_label'] ?? '' ),
			'events_mask'  => isset( $json['events_mask'] ) ? (int) $json['events_mask'] : 15,
		] );
		if ( ! $id ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'missing_fcm_token' ], 400 );
		}
		return new WP_REST_Response( [ 'ok' => true, 'id' => $id ], 200 );
	}

	public static function me_push_devices_delete( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		PushDevice::delete( (int) $req['id'], $cid );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function me_web_sessions_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [
			'ok'    => true,
			'items' => WebSession::list_for_customer( $cid, Session::current_jti() ),
		], 200 );
	}

	public static function me_web_sessions_revoke( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$res = WebSession::revoke_by_id( (int) $req['id'], $cid, Session::current_jti() );
		if ( empty( $res['ok'] ) ) {
			$status = ( $res['error'] ?? '' ) === 'not_found' ? 404 : 400;
			return new WP_REST_Response( $res, $status );
		}
		return new WP_REST_Response( $res, 200 );
	}

	public static function me_notifications_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$since_id    = max( 0, (int) $req->get_param( 'since_id' ) );
		$limit       = max( 1, min( 200, (int) $req->get_param( 'limit' ) ?: 50 ) );
		$unread_only = (int) $req->get_param( 'unread_only' ) === 1;
		$items = Notification::list_for_customer( $cid, $since_id, $limit, $unread_only );
		return new WP_REST_Response( [
			'ok'           => true,
			'items'        => $items,
			// Highest returned id → Client speichert das lokal als lastSeenId und
			// schickt es beim nächsten Poll als since_id, damit er nur wirklich
			// Neues bekommt.
			'max_id'       => $items ? max( array_column( $items, 'id' ) ) : $since_id,
			'unread_count' => Notification::unread_count( $cid ),
		], 200 );
	}

	public static function me_notifications_unread_count( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [
			'ok'           => true,
			'unread_count' => Notification::unread_count( $cid ),
		], 200 );
	}

	public static function me_notifications_mark_seen( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json     = (array) $req->get_json_params();
		$up_to_id = isset( $json['up_to_id'] ) ? (int) $json['up_to_id'] : 0;
		$marked   = Notification::mark_seen( $cid, $up_to_id );
		return new WP_REST_Response( [
			'ok'     => true,
			'marked' => $marked,
		], 200 );
	}

	/**
	 * Cloud-LLM-Einwilligung erteilen oder widerrufen.
	 * Body: {accept: true|false}
	 * - accept=true:  cloud_consent_at = now, llm_enabled = 1 falls Plan llm_enabled
	 * - accept=false: cloud_consent_at = NULL, llm_enabled = 0
	 */
	public static function me_cloud_consent( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json   = (array) $req->get_json_params();
		$accept = ! empty( $json['accept'] );

		if ( $accept ) {
			\Itdatex\Mailguard\Customer\Account::set_cloud_consent(
				$cid,
				\Itdatex\Mailguard\Installer::CURRENT_CLOUD_CONSENT_VERSION
			);
			// llm_enabled wieder spiegeln zum Plan — set_cloud_consent allein
			// reaktiviert es nicht, weil revoke es zuvor explizit auf 0 gesetzt
			// hat. Plus/Pro-Customer erwarten aber sofortige Re-Aktivierung
			// nach Re-Consent.
			$row = \Itdatex\Mailguard\Customer\Account::find_by_id( $cid );
			if ( $row && Auth::plan_has_llm( (string) ( $row['plan_slug'] ?? 'free' ) ) ) {
				global $wpdb;
				$wpdb->update( \Itdatex\Mailguard\Customer\Account::table(),
					[ 'llm_enabled' => 1 ],
					[ 'id' => $cid ], [ '%d' ], [ '%d' ]
				);
			}
		} else {
			\Itdatex\Mailguard\Customer\Account::revoke_cloud_consent( $cid );
		}
		return new WP_REST_Response( [ 'ok' => true, 'customer' => Auth::current() ], 200 );
	}

	public static function oauth_microsoft_start( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		if ( ! MicrosoftClient::is_configured() ) {
			return new WP_Error( 'oauth_not_configured', __( 'Microsoft-OAuth ist im Site-Setup nicht konfiguriert.', 'itdatex-mailguard' ), [ 'status' => 503 ] );
		}
		$json       = (array) $req->get_json_params();
		$aid        = isset( $json['account_id'] ) ? (int) $json['account_id'] : null;
		$login_hint = trim( (string) ( $json['login_hint'] ?? '' ) );
		if ( $aid ) {
			$row = ImapAccount::find_for_customer( $aid, $cid );
			if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		} else {
			// Quota nur beim Neuanlegen pruefen
			$quota_err = self::check_imap_quota( $cid );
			if ( $quota_err ) { return $quota_err; }
		}
		$state = StateToken::create( $cid, $aid );
		$url   = MicrosoftClient::authorize_url( $state, $login_hint );
		return new WP_REST_Response( [ 'ok' => true, 'authorize_url' => $url ], 200 );
	}

	public static function oauth_microsoft_callback( WP_REST_Request $req ) {
		$state = (string) $req->get_param( 'state' );
		$code  = (string) $req->get_param( 'code' );
		$err   = (string) $req->get_param( 'error' );

		if ( $err !== '' ) {
			return self::oauth_html( false, sprintf( '%s: %s', $err, (string) $req->get_param( 'error_description' ) ) );
		}
		$claims = StateToken::verify( $state );
		if ( ! $claims ) {
			return self::oauth_html( false, 'state_invalid_or_expired' );
		}
		if ( $code === '' ) {
			return self::oauth_html( false, 'no_code' );
		}
		$tok = MicrosoftClient::exchange_code( $code );
		if ( empty( $tok['ok'] ) ) {
			return self::oauth_html( false, ( $tok['error'] ?? 'token_error' ) . ': ' . ( $tok['detail'] ?? '' ) );
		}
		$email = (string) ( $tok['email'] ?? '' );
		if ( $email === '' ) {
			return self::oauth_html( false, 'no_email_in_token' );
		}

		$cid = (int) $claims['cid'];
		$aid = $claims['aid'];

		if ( $aid ) {
			$row = ImapAccount::find_for_customer( $aid, $cid );
			if ( ! $row ) { return self::oauth_html( false, 'account_gone' ); }
			ImapAccount::store_oauth_tokens( $aid, $cid, $tok );
			ImapAccount::record_test( $aid, $cid, true, 'oauth reconnected ' . $email );
			return self::oauth_html( true, 'Verbindung erneuert: ' . $email );
		}

		// Existierendes Konto fuer gleichen User+Provider wiederverwenden, sonst neu
		$existing = ImapAccount::find_oauth_by_username( $cid, 'microsoft', $email );
		if ( $existing ) {
			ImapAccount::store_oauth_tokens( (int) $existing['id'], $cid, $tok );
			ImapAccount::record_test( (int) $existing['id'], $cid, true, 'oauth reauth ' . $email );
			return self::oauth_html( true, 'Bestehende Verbindung erneuert: ' . $email );
		}

		$new_id = ImapAccount::create( $cid, [
			'label'         => 'Microsoft · ' . $email,
			'host'          => 'outlook.office365.com',
			'port'          => 993,
			'encryption'    => 'ssl',
			'username'      => $email,
			'folder'        => 'INBOX',
			'status'        => 'active',
			'auth_type'     => 'oauth_microsoft',
		] );
		if ( ! $new_id ) {
			return self::oauth_html( false, 'account_create_failed' );
		}
		// oauth_provider + Tokens patchen
		global $wpdb;
		$wpdb->update(
			ImapAccount::table(),
			[ 'oauth_provider' => 'microsoft' ],
			[ 'id' => $new_id, 'customer_id' => $cid ]
		);
		ImapAccount::store_oauth_tokens( $new_id, $cid, $tok );
		ImapAccount::record_test( $new_id, $cid, true, 'oauth verbunden ' . $email );
		ImapFolder::create( $new_id, $cid, 'INBOX' );

		return self::oauth_html( true, 'Postfach verbunden: ' . $email );
	}

	public static function imap_discover( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }

		// Rate-Limit: 10/min/Customer — generös für Autocomplete-Debounce, sperrt aber Loop-Bombing.
		$bucket  = 'mg_disc_' . $cid;
		$counts  = (array) get_transient( $bucket );
		$now     = time();
		$counts  = array_values( array_filter( $counts, static fn( $t ) => is_int( $t ) && $now - $t < 60 ) );
		if ( count( $counts ) >= 10 ) {
			return new WP_Error( 'rate_limited', '', [ 'status' => 429 ] );
		}
		$counts[] = $now;
		set_transient( $bucket, $counts, 60 );

		$email = trim( (string) $req->get_param( 'email' ) );
		if ( $email === '' || ! is_email( $email ) ) {
			return new WP_Error( 'bad_input', __( 'Ungueltige Email.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$hit = \Itdatex\Mailguard\Imap\Autoconfig\Resolver::for_email(
			$email,
			\Itdatex\Mailguard\Customer\Account::has_cloud_consent( $cid )
		);
		if ( ! $hit ) {
			return new WP_REST_Response( [ 'ok' => true, 'found' => false ], 200 );
		}
		return new WP_REST_Response( [ 'ok' => true, 'found' => true, 'config' => $hit ], 200 );
	}

	/**
	 * Public-Variante des Discover-Endpoints — fuer Register-Page nutzbar,
	 * BEVOR ein Customer-Account existiert. Rate-Limit pro Client-IP
	 * (10/min) statt pro Customer. Nur ProviderRegistry + Mozilla werden
	 * konsultiert, KEIN MS-Autodiscover und KEIN LLM (DSGVO-Schutz —
	 * keine Domain-Uebermittlung an Dritte bevor User einwilligen kann).
	 */
	public static function imap_discover_public( WP_REST_Request $req ) {
		$ip = self::client_ip();
		$bucket = 'mg_disc_pub_' . md5( $ip );
		$counts = (array) get_transient( $bucket );
		$now    = time();
		$counts = array_values( array_filter( $counts, static fn( $t ) => is_int( $t ) && $now - $t < 60 ) );
		if ( count( $counts ) >= 10 ) {
			return new WP_Error( 'rate_limited', '', [ 'status' => 429 ] );
		}
		$counts[] = $now;
		set_transient( $bucket, $counts, 60 );

		$email = trim( (string) $req->get_param( 'email' ) );
		if ( $email === '' || ! is_email( $email ) ) {
			return new WP_Error( 'bad_input', __( 'Ungueltige Email.', 'itdatex-mailguard' ), [ 'status' => 400 ] );
		}
		$pos = strrpos( $email, '@' );
		$domain = $pos !== false ? strtolower( substr( $email, $pos + 1 ) ) : '';

		// Nur datenschutzfreundliche Quellen vor Account-Anlage: Static + Mozilla.
		$hit = \Itdatex\Mailguard\Imap\Autoconfig\ProviderRegistry::lookup_by_domain( $domain )
			?? \Itdatex\Mailguard\Imap\Autoconfig\MozillaAutoconfig::lookup( $domain );
		if ( ! $hit ) {
			return new WP_REST_Response( [ 'ok' => true, 'found' => false ], 200 );
		}
		return new WP_REST_Response( [ 'ok' => true, 'found' => true, 'config' => $hit ], 200 );
	}

	private static function client_ip() : string {
		$ip = (string) ( $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0' );
		// Vertraue nur eigenen Reverse-Proxy-Headern (nginx auf 127.0.0.1)
		if ( $ip === '127.0.0.1' && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
			$fwd = explode( ',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'] );
			$ip  = trim( $fwd[0] );
		}
		return $ip;
	}

	public static function oauth_google_start( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		if ( ! GoogleClient::is_configured() ) {
			return new WP_Error( 'oauth_not_configured', __( 'Google-OAuth ist im Site-Setup nicht konfiguriert.', 'itdatex-mailguard' ), [ 'status' => 503 ] );
		}
		$json       = (array) $req->get_json_params();
		$aid        = isset( $json['account_id'] ) ? (int) $json['account_id'] : null;
		$login_hint = trim( (string) ( $json['login_hint'] ?? '' ) );
		if ( $aid ) {
			$row = ImapAccount::find_for_customer( $aid, $cid );
			if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		} else {
			$quota_err = self::check_imap_quota( $cid );
			if ( $quota_err ) { return $quota_err; }
		}
		$state = StateToken::create( $cid, $aid );
		$url   = GoogleClient::authorize_url( $state, $login_hint );
		return new WP_REST_Response( [ 'ok' => true, 'authorize_url' => $url ], 200 );
	}

	public static function oauth_google_callback( WP_REST_Request $req ) {
		$state = (string) $req->get_param( 'state' );
		$code  = (string) $req->get_param( 'code' );
		$err   = (string) $req->get_param( 'error' );

		if ( $err !== '' ) {
			return self::oauth_html( false, sprintf( '%s: %s', $err, (string) $req->get_param( 'error_description' ) ) );
		}
		$claims = StateToken::verify( $state );
		if ( ! $claims ) {
			return self::oauth_html( false, 'state_invalid_or_expired' );
		}
		if ( $code === '' ) {
			return self::oauth_html( false, 'no_code' );
		}
		$tok = GoogleClient::exchange_code( $code );
		if ( empty( $tok['ok'] ) ) {
			return self::oauth_html( false, ( $tok['error'] ?? 'token_error' ) . ': ' . ( $tok['detail'] ?? '' ) );
		}
		$email = (string) ( $tok['email'] ?? '' );
		if ( $email === '' ) {
			return self::oauth_html( false, 'no_email_in_token' );
		}

		$cid = (int) $claims['cid'];
		$aid = $claims['aid'];

		if ( $aid ) {
			$row = ImapAccount::find_for_customer( $aid, $cid );
			if ( ! $row ) { return self::oauth_html( false, 'account_gone' ); }
			ImapAccount::store_oauth_tokens( $aid, $cid, $tok );
			ImapAccount::record_test( $aid, $cid, true, 'google oauth reconnected ' . $email );
			return self::oauth_html( true, 'Verbindung erneuert: ' . $email );
		}

		$existing = ImapAccount::find_oauth_by_username( $cid, 'google', $email );
		if ( $existing ) {
			ImapAccount::store_oauth_tokens( (int) $existing['id'], $cid, $tok );
			ImapAccount::record_test( (int) $existing['id'], $cid, true, 'google oauth reauth ' . $email );
			return self::oauth_html( true, 'Bestehende Verbindung erneuert: ' . $email );
		}

		$new_id = ImapAccount::create( $cid, [
			'label'         => 'Google · ' . $email,
			'host'          => 'imap.gmail.com',
			'port'          => 993,
			'encryption'    => 'ssl',
			'username'      => $email,
			'folder'        => 'INBOX',
			'status'        => 'active',
			'auth_type'     => 'oauth_google',
		] );
		if ( ! $new_id ) {
			return self::oauth_html( false, 'account_create_failed' );
		}
		global $wpdb;
		$wpdb->update(
			ImapAccount::table(),
			[ 'oauth_provider' => 'google' ],
			[ 'id' => $new_id, 'customer_id' => $cid ]
		);
		ImapAccount::store_oauth_tokens( $new_id, $cid, $tok );
		ImapAccount::record_test( $new_id, $cid, true, 'google oauth verbunden ' . $email );
		ImapFolder::create( $new_id, $cid, 'INBOX' );

		return self::oauth_html( true, 'Gmail-Postfach verbunden: ' . $email );
	}

	public static function oauth_disconnect( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id  = (int) $req['id'];
		$row = ImapAccount::find_for_customer( $id, $cid );
		if ( ! $row ) { return new WP_Error( 'not_found', '', [ 'status' => 404 ] ); }
		global $wpdb;
		$wpdb->update( ImapAccount::table(), [
			'oauth_access_token_enc'  => '',
			'oauth_refresh_token_enc' => '',
			'oauth_token_expires_at'  => null,
			'status'                  => 'disabled',
		], [ 'id' => $id, 'customer_id' => $cid ] );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	/**
	 * Schlanker HTML-Response fuer den Popup-Callback. Sendet Header + Body
	 * direkt und beendet PHP, weil WP_REST_Response nur JSON/Data sauber
	 * serialisiert. Das Popup macht postMessage zum Opener + window.close.
	 */
	private static function oauth_html( bool $ok, string $msg ) : void {
		$color   = $ok ? '#1f883d' : '#cf222e';
		$title   = $ok ? 'Erfolgreich verbunden' : 'Verbindung fehlgeschlagen';
		$detail  = esc_html( $msg );
		$ok_js   = $ok ? 'true' : 'false';
		$body    = <<<HTML
<!doctype html>
<html lang="de"><head><meta charset="utf-8"><title>{$title}</title>
<style>body{margin:0;font:14px/1.5 system-ui,sans-serif;background:#0d1117;color:#e6edf3;display:flex;align-items:center;justify-content:center;min-height:100vh}
.card{background:#161b22;border:1px solid #30363d;border-radius:8px;padding:32px;max-width:480px;text-align:center}
h1{margin:0 0 8px;color:{$color};font-size:1.4em}
.msg{color:#8b949e;margin:0 0 16px;word-break:break-word}
button{background:#2f81f7;color:#fff;border:0;border-radius:6px;padding:8px 18px;font-weight:600;cursor:pointer}</style>
</head><body><div class="card"><h1>{$title}</h1><p class="msg">{$detail}</p>
<button onclick="notifyAndClose()">Fenster schliessen</button>
<script>
function notifyAndClose(){try{window.opener&&window.opener.postMessage({type:'mg-oauth',ok:{$ok_js}},'*');}catch(e){}window.close();}
setTimeout(notifyAndClose,800);
</script>
</div></body></html>
HTML;
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		echo $body;
		exit;
	}

	private static function respond( array $res ) : WP_REST_Response {
		$status = self::status_for( $res );
		$resp = new WP_REST_Response( $res, $status );
		if ( $status === 429 && isset( $res['retry_after'] ) ) {
			$resp->header( 'Retry-After', (string) (int) $res['retry_after'] );
		}
		return $resp;
	}

	private static function status_for( array $res ) : int {
		if ( ! empty( $res['ok'] ) ) {
			return 200;
		}
		return match ( $res['error'] ?? '' ) {
			Auth::ERR_RATE                                 => 429,
			Auth::ERR_DUPLICATE                            => 409,
			Auth::ERR_INVALID_CREDS, Auth::ERR_UNVERIFIED  => 401,
			Auth::ERR_SUSPENDED                            => 403,
			Auth::ERR_TOKEN                                => 410,
			'license_required'                             => 402,
			Auth::ERR_BAD_INPUT, 'registration_disabled', 'create_failed' => 400,
			default                                        => 500,
		};
	}

	/**
	 * Postfach-Health-Score + 30-Tage-Trend. Aggregiert mg_messages + mg_actions
	 * fuer ein visuelles Dashboard-Hero.
	 */
	public static function me_health( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }

		global $wpdb;
		$t_msg = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_MESSAGES;
		$t_act = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_ACTIONS;

		// Overall 30d totals
		$totals = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS total,
			        SUM(scan_verdict='clean') AS clean,
			        SUM(scan_verdict='suspicious') AS susp,
			        SUM(scan_verdict='dangerous') AS danger
			 FROM {$t_msg}
			 WHERE customer_id = %d AND fetched_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
			   AND scan_status = 'done'",
			$cid
		), ARRAY_A );
		$total = (int) ( $totals['total'] ?? 0 );
		$clean = (int) ( $totals['clean'] ?? 0 );
		$susp  = (int) ( $totals['susp']  ?? 0 );
		$danger = (int) ( $totals['danger'] ?? 0 );

		$act_30d = $wpdb->get_row( $wpdb->prepare(
			"SELECT SUM(action='purge') AS purges,
			        SUM(action='quarantine') AS quarantines
			 FROM {$t_act}
			 WHERE customer_id = %d AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
			   AND status = 'done'",
			$cid
		), ARRAY_A );

		// Health-Score: 100 - penalty wenn susp+danger steigt, Boost fuer purges
		// (Scanner greift aktiv), gecappt 0-100.
		$threats = $susp + $danger;
		$score = $total > 0 ? 100 - (int) round( ( $threats / $total ) * 100 ) : 100;
		$score = max( 0, min( 100, $score ) );

		// Trend: pro Tag der letzten 30 Tage total/clean/susp/danger
		$trend_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(fetched_at) AS d,
			        COUNT(*) AS total,
			        SUM(scan_verdict='clean') AS clean,
			        SUM(scan_verdict='suspicious') AS susp,
			        SUM(scan_verdict='dangerous') AS danger
			 FROM {$t_msg}
			 WHERE customer_id = %d AND fetched_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
			   AND scan_status = 'done'
			 GROUP BY DATE(fetched_at)
			 ORDER BY d ASC",
			$cid
		), ARRAY_A );

		$by_date = [];
		foreach ( $trend_rows as $r ) {
			$by_date[ (string) $r['d'] ] = [
				'total'  => (int) $r['total'],
				'clean'  => (int) $r['clean'],
				'susp'   => (int) $r['susp'],
				'danger' => (int) $r['danger'],
			];
		}
		// Fuellen mit Zero-Days damit Chart durchgehend ist
		$trend = [];
		for ( $i = 29; $i >= 0; $i-- ) {
			$d = gmdate( 'Y-m-d', time() - $i * DAY_IN_SECONDS );
			$trend[] = array_merge(
				[ 'date' => $d ],
				$by_date[ $d ] ?? [ 'total' => 0, 'clean' => 0, 'susp' => 0, 'danger' => 0 ]
			);
		}

		return new WP_REST_Response( [
			'ok'          => true,
			'score'       => $score,
			'period_days' => 30,
			'totals'      => [
				'scanned'     => $total,
				'clean'       => $clean,
				'suspicious'  => $susp,
				'dangerous'   => $danger,
				'threats'     => $threats,
				'purges'      => (int) ( $act_30d['purges'] ?? 0 ),
				'quarantines' => (int) ( $act_30d['quarantines'] ?? 0 ),
			],
			'trend'       => $trend,
		], 200 );
	}

	/**
	 * Breach-Alerts (Dark-Web-Monitoring) fuer den aktuellen Customer.
	 */
	public static function me_breaches( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [
			'ok'         => true,
			'items'      => \Itdatex\Mailguard\Notifications\BreachMonitor::list_for_customer( $cid ),
			'unread_cnt' => \Itdatex\Mailguard\Notifications\BreachMonitor::count_unread( $cid ),
		], 200 );
	}

	public static function me_breaches_mark_read( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$n = \Itdatex\Mailguard\Notifications\BreachMonitor::mark_all_read( $cid );
		return new WP_REST_Response( [ 'ok' => true, 'marked' => $n ], 200 );
	}

	/**
	 * 2FA-Setup: generiert Secret + QR-URL, speichert noch nicht.
	 * User scant QR, dann /me/2fa/activate {code}.
	 */
	public static function me_activity( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$items = \Itdatex\Mailguard\Customer\AuditLog::list_for_customer( $cid, 100 );
		return new WP_REST_Response( [ 'ok' => true, 'items' => $items ], 200 );
	}

	public static function me_revoke_all_other_sessions( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		// Aktuelle Session-Identitaet erhalten: current JTI (Cookie) oder aktueller Bearer-Hash (Mobile).
		$current_jti = \Itdatex\Mailguard\Customer\Session::current_jti();
		$hdr = (string) ( $_SERVER['HTTP_AUTHORIZATION'] ?? '' );
		$current_access_hash = '';
		if ( stripos( $hdr, 'Bearer ' ) === 0 ) {
			$current_access_hash = hash( 'sha256', trim( substr( $hdr, 7 ) ) );
		}
		// Web-Sessions ausser aktueller
		global $wpdb;
		$t = $wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_WEB_SESSIONS;
		$web_count = 0;
		$web_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT jti, expires_at FROM {$t}
			 WHERE customer_id = %d AND revoked_at IS NULL AND jti != %s AND expires_at > %s",
			$cid, $current_jti, gmdate( 'Y-m-d H:i:s' )
		), ARRAY_A );
		foreach ( $web_rows ?: [] as $r ) {
			$exp = strtotime( (string) $r['expires_at'] . ' UTC' );
			if ( $exp > time() ) {
				\Itdatex\Mailguard\Customer\Token::blacklist_jti( (string) $r['jti'], $exp );
				$web_count++;
			}
		}
		if ( $web_count > 0 ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$t} SET revoked_at = %s
				 WHERE customer_id = %d AND revoked_at IS NULL AND jti != %s",
				gmdate( 'Y-m-d H:i:s' ), $cid, $current_jti
			) );
		}
		// API-Tokens ausser aktuellem
		$api_count = \Itdatex\Mailguard\Customer\ApiToken::revoke_all_for_customer( $cid, $current_access_hash );

		\Itdatex\Mailguard\Customer\AuditLog::emit( $cid, 'sessions.revoked_others', \Itdatex\Mailguard\Customer\AuditLog::SEV_WARN, [ 'web' => $web_count, 'api' => $api_count ] );
		return new WP_REST_Response( [ 'ok' => true, 'web_revoked' => $web_count, 'api_revoked' => $api_count ], 200 );
	}

	public static function me_webauthn_register_options( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$me = Auth::current();
		if ( ! $me ) { return new WP_Error( 'not_authenticated', '', [ 'status' => 401 ] ); }
		$opts = \Itdatex\Mailguard\Customer\WebAuthnService::register_options( $cid, (string) $me['email'] );
		return new WP_REST_Response( [ 'ok' => true, 'options' => $opts ], 200 );
	}

	public static function me_webauthn_register( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		try {
			$r = \Itdatex\Mailguard\Customer\WebAuthnService::register_verify(
				$cid,
				(string) ( $json['client_data_json']   ?? '' ),
				(string) ( $json['attestation_object'] ?? '' ),
				(string) ( $json['name'] ?? '' )
			);
			return new WP_REST_Response( [ 'ok' => true, 'credential' => $r ], 200 );
		} catch ( \Throwable $e ) {
			return new WP_Error( 'webauthn_register_failed', $e->getMessage(), [ 'status' => 400 ] );
		}
	}

	public static function me_webauthn_list( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		return new WP_REST_Response( [ 'ok' => true, 'items' => \Itdatex\Mailguard\Customer\WebAuthnService::list_for_customer( $cid ) ], 200 );
	}

	public static function me_webauthn_revoke( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$id = (int) $req->get_param( 'id' );
		$ok = \Itdatex\Mailguard\Customer\WebAuthnService::revoke( $id, $cid );
		return new WP_REST_Response( [ 'ok' => $ok ], $ok ? 200 : 404 );
	}

	public static function webauthn_login_options( WP_REST_Request $req ) {
		if ( $err = self::throttle_auth( 'webauthn_login', 20, 300 ) ) { return $err; }
		$json  = (array) $req->get_json_params();
		$email = (string) ( $json['email'] ?? '' );
		$opts = \Itdatex\Mailguard\Customer\WebAuthnService::login_options( $email );
		if ( ! $opts ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'no_credentials' ], 200 );
		}
		return new WP_REST_Response( [ 'ok' => true, 'options' => $opts ], 200 );
	}

	public static function me_2fa_setup( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$me = Auth::current();
		if ( ! $me ) { return new WP_Error( 'not_authenticated', '', [ 'status' => 401 ] ); }

		// Pending-Secret im Transient, nicht in DB — User muss activate aufrufen
		$secret = \Itdatex\Mailguard\Customer\TwoFA::generate_secret();
		set_transient( 'mg_2fa_pending_' . $cid, $secret, 10 * MINUTE_IN_SECONDS );
		$otpauth = \Itdatex\Mailguard\Customer\TwoFA::otpauth_uri( $me['email'], $secret );
		return new WP_REST_Response( [
			'ok'      => true,
			'secret'  => $secret,
			'otpauth' => $otpauth,
			'qr_url'  => \Itdatex\Mailguard\Customer\TwoFA::qr_url( $otpauth ),
		], 200 );
	}

	public static function me_2fa_activate( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$code = (string) ( $json['code'] ?? '' );
		$pending = (string) get_transient( 'mg_2fa_pending_' . $cid );
		if ( $pending === '' ) {
			return new WP_Error( 'no_pending', 'Setup erst starten', [ 'status' => 400 ] );
		}
		if ( ! \Itdatex\Mailguard\Customer\TwoFA::verify_code( $pending, $code ) ) {
			return new WP_Error( 'bad_code', 'Code ungueltig oder abgelaufen', [ 'status' => 400 ] );
		}
		delete_transient( 'mg_2fa_pending_' . $cid );
		$backup = \Itdatex\Mailguard\Customer\TwoFA::enable_for_customer( $cid, $pending );
		return new WP_REST_Response( [ 'ok' => true, 'backup_codes' => $backup ], 200 );
	}

	/**
	 * "2FA verloren" — Schritt 1: Code an die hinterlegte Mail senden. Immer OK-Response
	 * (keine Enumeration). Rate-Limit: 5 Versuche / Stunde pro IP.
	 */
	public static function two_fa_reset_request( WP_REST_Request $req ) {
		if ( $err = self::throttle_auth( 'twofa_reset_req', 5, 3600 ) ) { return $err; }
		$json  = (array) $req->get_json_params();
		$email = (string) ( $json['email'] ?? '' );
		\Itdatex\Mailguard\Customer\TwoFA::request_reset( $email );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	/**
	 * "2FA verloren" — Schritt 2: Code + Email → 2FA entfernen.
	 * Rate-Limit: 10 Versuche / 10 Minuten pro IP (verhindert 6-Digit-Brute-Force).
	 */
	public static function two_fa_reset_confirm( WP_REST_Request $req ) {
		if ( $err = self::throttle_auth( 'twofa_reset_conf', 10, 600 ) ) { return $err; }
		$json  = (array) $req->get_json_params();
		$email = (string) ( $json['email'] ?? '' );
		$code  = (string) ( $json['code'] ?? '' );
		$ok = \Itdatex\Mailguard\Customer\TwoFA::confirm_reset( $email, $code );
		if ( ! $ok ) {
			return new WP_REST_Response( [ 'ok' => false, 'error' => 'invalid_or_expired' ], 400 );
		}
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	public static function me_2fa_disable( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json     = (array) $req->get_json_params();
		$code     = (string) ( $json['code'] ?? '' );
		$password = (string) ( $json['password'] ?? '' );
		$row      = \Itdatex\Mailguard\Customer\Account::find_by_id( $cid );
		if ( ! $row || $password === '' || ! password_verify( $password, (string) $row['password_hash'] ) ) {
			return new WP_Error( 'bad_password', 'Passwort falsch', [ 'status' => 403 ] );
		}
		if ( ! \Itdatex\Mailguard\Customer\TwoFA::verify_login_code( $cid, $code ) ) {
			return new WP_Error( 'bad_code', 'Code falsch', [ 'status' => 400 ] );
		}
		\Itdatex\Mailguard\Customer\TwoFA::disable_for_customer( $cid );
		return new WP_REST_Response( [ 'ok' => true ], 200 );
	}

	/**
	 * Digest-Email-Frequenz setzen. Body: {frequency: 'off'|'daily'|'weekly'}
	 */
	public static function me_digest( WP_REST_Request $req ) {
		$cid = self::require_customer();
		if ( is_wp_error( $cid ) ) { return $cid; }
		$json = (array) $req->get_json_params();
		$freq = (string) ( $json['frequency'] ?? 'off' );
		if ( ! in_array( $freq, [ 'off', 'daily', 'weekly' ], true ) ) {
			return new WP_Error( 'bad_frequency', 'frequency muss off/daily/weekly sein', [ 'status' => 400 ] );
		}
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . \Itdatex\Mailguard\Installer::TABLE_CUSTOMERS,
			[ 'digest_frequency' => $freq ],
			[ 'id' => $cid ]
		);
		return new WP_REST_Response( [ 'ok' => true, 'digest_frequency' => $freq ], 200 );
	}
}
