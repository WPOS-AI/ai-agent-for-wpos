/**
 * Wire names shared with the WPOS backend that must stay exactly as they are.
 *
 * Mirror of src/Core/LegacyProtocol.php. Everything the app stores or shows is
 * named WPOS; these are the exception because the backend (and the plugin's
 * REST routes it calls) still use the original names. They are renamed
 * together with the backend, in one coordinated release. No other file in
 * chat-react spells these strings: import them from here.
 */

/** REST namespaces (legacy wire names, renamed with the backend). */
export const REST_NS_V1 = 'wpcursor/v1';
export const REST_NS_EWB_V1 = 'wpcursor-ewb/v1';
export const REST_NS_EWB_V2 = 'wpcursor-ewb/v2';
export const REST_NS_BRIDGE_V1 = 'wpcursor-bridge/v1';

/** MCP server ids the backend names its servers with (tools are mcp__<id>__<tool>). */
export const MCP_SERVER_EWB = 'wpcursor-ewb';
export const MCP_SERVER_WP = 'wpcursor-wp-mcp';
export const MCP_SERVER_ACF = 'wpcursor-acf';

/**
 * The legacy word inside the MCP ids above. UI-only keys derived from an id
 * (i18n keys) swap it for "wpos" so the app's own names read as WPOS.
 */
export const LEGACY_ID_WORD = 'wpcursor';

/** Default API host (owner decision: stays as is until the backend moves). */
export const API_HOST = 'https://api.wpcursor.com';

/** Backend Builder Bridge tool that lists this plugin's widgets as Divi modules. */
export const TOOL_DIVI_LIST_WIDGETS = 'divi_list_wpcursor_widgets';

/** postMessage markers the backend-served OAuth popups post back. */
export const HOSTING_OAUTH_MESSAGE = 'wpcursor-hosting-oauth';
export const COMPOSIO_OAUTH_SOURCE = 'wpcursor-composio';

/** Error codes the plugin returns that the backend also matches on. */
export const ERR_ABILITY_NOT_FOUND = 'wpcursor_ability_not_found';
export const ERR_ABILITY_NOT_RUNNABLE = 'wpcursor_ability_not_runnable';

/** Matches the v1 namespace at the end of config.restUrl, to swap it for another namespace. */
export const REST_NS_V1_SUFFIX_RE = /wpcursor\/v1\/?$/;

/** REST_NS_EWB_V2 escaped for use inside a RegExp source. */
export const REST_NS_EWB_V2_RE_SOURCE = 'wpcursor-ewb\\/v2';
