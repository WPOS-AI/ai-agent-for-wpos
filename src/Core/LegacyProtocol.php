<?php
/**
 * Wire names shared with the WPOS backend (and with older copies of this
 * plugin on other sites) that must stay exactly as they are.
 *
 * Everything this plugin stores or shows is named WPOS. The names below are
 * the exception: they are the protocol between the plugin and the WPOS
 * backend, which still uses its original names. Changing one here, on its
 * own, breaks every site the moment it updates: the backend calls these REST
 * namespaces, sends and reads these headers, matches these error codes and
 * these JSON keys, and talks to these hosts. They will be renamed together
 * with the backend, in one coordinated release, and nowhere else.
 *
 * Rule: no other file in the plugin spells these strings. Reference the
 * constant instead, so the remaining legacy names all live in this one file.
 *
 * @package WPOS\Core
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

final class LegacyProtocol
{
    /* ------------------------------------------------------------------
     * REST namespaces. The backend, its MCP servers and the chat app call
     * these routes by name. (Legacy wire names: renamed with the backend.)
     * ---------------------------------------------------------------- */

    /** Main chat / licence / settings namespace. */
    public const NS_V1 = 'wpcursor/v1';

    /** Plugin core v1 namespace: MCP endpoint, health, OAuth, undo, site agents. */
    public const NS_EWB_V1 = 'wpcursor-ewb/v1';

    /** Plugin core v2 namespace: widgets, snippets, pages, engines. */
    public const NS_EWB_V2 = 'wpcursor-ewb/v2';

    /** Builder bridge namespace (Divi / page-builder bridge). */
    public const NS_BRIDGE_V1 = 'wpcursor-bridge/v1';

    /** First path segment of the namespaces above (route-prefix matchers). */
    public const ROOT_V1 = 'wpcursor';
    public const ROOT_EWB = 'wpcursor-ewb';
    public const ROOT_BRIDGE = 'wpcursor-bridge';

    /** Every root above. */
    public const ROOTS = [self::ROOT_V1, self::ROOT_EWB, self::ROOT_BRIDGE];

    /** Every namespace above, in the order route matchers should try them. */
    public const NAMESPACES = [self::NS_EWB_V2, self::NS_EWB_V1, self::NS_BRIDGE_V1, self::NS_V1];

    /* ------------------------------------------------------------------
     * MCP endpoint paths (under /wp-json/), as the backend registers them.
     * ---------------------------------------------------------------- */

    /** Site MCP endpoint the backend connects to. */
    public const MCP_PATH = '/' . self::NS_EWB_V1 . '/mcp';

    /** ACF MCP endpoint. */
    public const ACF_MCP_PATH = '/' . self::NS_EWB_V1 . '/acf-mcp';

    /** MCP server ids the backend names its servers with (tool names are mcp__<id>__<tool>). */
    public const MCP_SERVER_EWB = 'wpcursor-ewb';
    public const MCP_SERVER_WP = 'wpcursor-wp-mcp';
    public const MCP_SERVER_ACF = 'wpcursor-acf';

    /** Prefix of the backend's MCP tool names for the servers above. */
    public const MCP_TOOL_PREFIX = 'mcp__wpcursor';

    /**
     * File-name prefix of the mu-plugins the backend writes into a sandbox
     * site (mu-plugins/<prefix>*.php). Introspect keeps them unreadable.
     */
    public const SANDBOX_MU_PLUGIN_PREFIX = 'wpcursor-';

    /** Backend Builder Bridge tool that lists this plugin's widgets as Divi modules. */
    public const TOOL_DIVI_LIST_WIDGETS = 'divi_list_wpcursor_widgets';

    /* ------------------------------------------------------------------
     * HTTP headers sent to, or received from, the backend.
     * ---------------------------------------------------------------- */

    public const HEADER_SITE = 'X-WPCursor-Site';
    public const HEADER_VERSION = 'X-WPCursor-Version';
    public const HEADER_SITE_ID = 'X-WPCursor-Site-ID';
    public const HEADER_REQUEST_TOKEN = 'X-WPCursor-Request-Token';
    public const HEADER_ACTING_USER_ID = 'X-WPCursor-Acting-User-Id';
    public const HEADER_SESSION = 'X-WPCursor-Session';

    /** $_SERVER key PHP gives HEADER_SESSION. */
    public const SERVER_SESSION = 'HTTP_X_WPCURSOR_SESSION';

    /* ------------------------------------------------------------------
     * Hosts. Settings::getApiUrl() prefers the stored API URL option; these
     * are only the defaults (owner decision: the API host stays as is).
     * ---------------------------------------------------------------- */

    public const API_HOST = 'https://api.wpcursor.com';
    public const WS_HOST = 'wss://api.wpcursor.com/ws';
    public const DEV_API_HOST = 'https://dev.api.wpcursor.com';

    /** Bare host names, for allow-lists that compare hosts rather than URLs. */
    public const API_HOSTNAME = 'api.wpcursor.com';
    public const DEV_API_HOSTNAME = 'dev.api.wpcursor.com';

    /** Suffix of backend-provisioned trial site hosts. */
    public const TRIAL_HOST_SUFFIX = '.try.wpcursor.com';

    /* ------------------------------------------------------------------
     * Callbacks the backend points a browser at.
     * ---------------------------------------------------------------- */

    /** admin-post.php action the backend's hosting OAuth flow returns to. */
    public const HOSTING_OAUTH_ACTION = 'wpcursor_ewb_hosting_oauth_complete';

    /** postMessage type the hosting OAuth popup posts back. */
    public const HOSTING_OAUTH_MESSAGE = 'wpcursor-hosting-oauth';

    /** postMessage source the Composio OAuth popup posts back. */
    public const COMPOSIO_OAUTH_SOURCE = 'wpcursor-composio';

    /* ------------------------------------------------------------------
     * JSON keys. The backend reads these from plugin responses, or another
     * site's copy of the plugin (possibly an older version) sends them.
     * ---------------------------------------------------------------- */

    /** Introspect diagnostics: the block describing this plugin. */
    public const JSON_PLUGIN_BLOCK = 'wpcursor';

    /** Site-to-site migration: marks a file batch report. */
    public const JSON_BATCH_MARKER = 'wpcursor_batch';

    /* ------------------------------------------------------------------
     * Error codes the backend matches on (WP_Error / REST `code`).
     * ---------------------------------------------------------------- */

    public const ERR_CAPABILITY_DENIED = 'wpcursor_capability_denied';
    public const ERR_MIGRATION_FORBIDDEN = 'wpcursor_migration_forbidden';
    public const ERR_INTROSPECT_NOT_FOUND = 'wpcursor_introspect_not_found';
    public const ERR_INTROSPECT_ERROR = 'wpcursor_introspect_error';
    public const ERR_INTROSPECT_DENIED = 'wpcursor_introspect_denied';
    public const ERR_API_UNAVAILABLE = 'wpcursor_api_unavailable';
    public const ERR_ABILITY_NOT_FOUND = 'wpcursor_ability_not_found';
    public const ERR_ABILITY_NOT_RUNNABLE = 'wpcursor_ability_not_runnable';
    public const ERR_WOO_INACTIVE = 'wpcursor_woo_inactive';
    public const ERR_HANDOFF_ACTIVE = 'wpcursor_handoff_active';
    public const ERR_TEMPLATE_EMPTY = 'wpcursor_template_empty';
    public const ERR_TEMPLATE_TOO_MANY = 'wpcursor_template_too_many';
    public const ERR_TEMPLATE_TOO_LARGE = 'wpcursor_template_too_large';
    public const ERR_TEMPLATE_NO_BUILDER = 'wpcursor_template_no_builder';
    public const ERR_TEMPLATE_BUILDER_UNAVAILABLE = 'wpcursor_template_builder_unavailable';
    public const ERR_TEMPLATE_NO_ZIP = 'wpcursor_template_no_zip';
    public const ERR_TEMPLATE_MANIFEST = 'wpcursor_template_manifest';
    public const ERR_APPLY_BUSY = 'wpcursor_apply_busy';
    public const ERR_APPLY_SIZE = 'wpcursor_apply_size';
    public const ERR_APPLY_FORMAT = 'wpcursor_apply_format';
    public const ERR_APPLY_CHECKSUM = 'wpcursor_apply_checksum';
    public const ERR_APPLY_BLOCKED = 'wpcursor_apply_blocked';
    public const ERR_APPLY_NO_ZIP = 'wpcursor_apply_no_zip';

    /** Prefix: the archive problem is appended (e.g. ..._entry_not_allowed). */
    public const ERR_APPLY_ARCHIVE_PREFIX = 'wpcursor_apply_archive_';

    /* ------------------------------------------------------------------
     * FROZEN key-derivation labels. Not backend protocol, but just as fixed:
     * each one is mixed into a key, used as AAD, or hashed into a value that
     * is already stored. Changing one makes every stored secret (licence key,
     * tokens, API keys) undecryptable or every stored signature invalid.
     * Never rename these, not even together with the backend.
     * ---------------------------------------------------------------- */

    /** HMAC label deriving the v2 encryption key (Security::deriveV2Key). */
    public const ENCRYPTION_CONTEXT_V2 = 'wpcursor-encryption-v2';

    /** Additional authenticated data of every v2 ciphertext (Security::V2_AAD). */
    public const ENCRYPTION_AAD_V2 = 'wpcursor-ewb';

    /** HMAC label of the stored key-check fingerprint (detects a changed key). */
    public const KEY_CHECK_LABEL = 'wpcursor-key-check';

    /** Fallback secret of the stored domain-lock signature when no salt exists. */
    public const DOMAIN_LOCK_FALLBACK_SECRET = 'wpcursor-domain-lock';

    /** Label hashed into the site-migration work-dir suffix (a running job finds its dir by it). */
    public const MIGRATION_DIR_LABEL = 'wpcursor-migration|';

    private function __construct()
    {
    }
}
