# Plugin abilities

Use when a task touches another plugin (ACF, WooCommerce, forms, SEO, LMS, backups, CRM…) or when
the owner asks "can you do X with plugin Y". Plugins describe what they can do through the
WordPress Abilities API (WordPress 6.9+); WPOS runs those abilities in-process, under your token's
scope, and they are usually a better path than REST guesswork because the plugin's own validation
and permissions apply.

## Find what the site can do

- `wp_list_abilities(search)` lists registered abilities with the scope each needs. Add
  `with_schemas:true` for input schemas.
- Every exposed, enabled ability outside Elementor is also its own tool:
  `ability_<namespace>_<name>`, arguments inside `input`. Elementor has typed `elementor_*` tools
  (see `elementor-native`).
- `wp_run_ability(name, input)` runs any of them. Scope: read-only abilities and resources need `read`;
  Elementor's document edits (`build-composition`, `manage-elements`, `create-preview-link`,
  `publish-document`, `update-page-settings`) need `write`; any other mutating ability, Elementor's
  kit-level ones included, needs `admin`.
- An owner can switch abilities or whole groups off on the WPOS Abilities page. A refused call
  says so (`wpos_ability_disabled`); do not work around it, tell the owner.

## When a plugin's abilities are missing

First check `wp_list_abilities`: if the ability is listed with `exposed: true` and `enabled: true`, it
is callable now and nothing below applies. `wp_abilities_gates` reports gates, not permission;
its `owner_exposed_overrides` list is empty on almost every site and does not mean "nothing is
callable". Many plugins ship abilities but keep them off. Call `wp_abilities_gates`:

1. **providers**: plugins WPOS knows. Each row says what the gate is (`gate`), whether it is
   closed (`gated`), and whether WPOS can open it (`openable`). Open one with
   `wp_abilities_open_gate(provider: "<id>")` (admin scope). Known today: ACF, Jetpack and Jetpack
   Boost, Elementor's Atomic Editor, WooCommerce Stripe and PayPal, Fluent Forms, Ultimate Addons
   and Premium Addons for Elementor, SpeedyCache, GoSMTP, Burst Statistics, SiteSEO, SureRank,
   Simple History, SureCart, Yoast (indexables). Akismet needs an API key only the owner has.
2. **dormant**: plugins WPOS does not know whose source calls `wp_register_ability` yet
   registered nothing. Research them:
   - Read the listed `ability_files` with `wp_fs_read` (they are relative to `plugin_dir`).
   - Find what guards `add_action('wp_abilities_api_init', …)`. It is almost always one of:
     `get_option('…')` with a flag inside, `apply_filters('…_enabled', false)`, a constant, a
     feature or experiment flag, a licence or API key, or a plugin-settings helper.
   - Open it with a rule:
     `wp_abilities_open_gate(rule: {type:"filter_true", hook:"…", label:"…", plugin:"dir/file.php"})`,
     or `{type:"option", option:"…", value:…}`, `{type:"constant", name:"…", value:…}`, or
     `{type:"php", code:"…"}` when the switch needs the plugin's own API. Rules run at
     `plugins_loaded` priority 0, before the plugin reads its switch.
   - For an option whose value is an array, read the current value first (`wp_get_option`) and send
     the whole array with your flag added; a rule writes the option as given.
   - Verify with `wp_list_abilities(search:"<namespace>")`. If nothing registered, delete the rule
     (`wp_abilities_open_gate(rule_id:"…", delete:true)`) and read further; do not leave dead rules.
   - A licence, a connection or an API key is not a gate you can open. Say what the owner must do.
3. **not exposed**: an ability whose author left `show_in_rest` and `mcp.public` off cannot run.
   With the owner's say-so, `wp_abilities_open_gate(expose:"ns/name")` flips `show_in_rest` at
   registration (and `mcp.public` only when the setting below is on). Ask first: the author hid it
   for a reason.

## WordPress's official MCP adapter

WPOS's own abilities (`wpos/*`, `wpos-site-agents/*`) are **not** offered to WordPress's official
MCP adapter (the `mcp-adapter` plugin's default server) unless the owner opts in. Calls through that
adapter skip WPOS credits, token scopes and the WPOS audit trail; only WordPress capability checks
apply. This changes nothing for you: this MCP server, the WPOS agent and REST `/wp-abilities/v1`
are unaffected.

- See the state in `wp_abilities_gates` → `official_mcp_adapter` (`public`, `stored`,
  `forced_by_filter`).
- Switch it with `wp_abilities_open_gate(mcp_public: true|false)` (admin scope), or the owner sends
  `PATCH wpcursor/v1/abilities {"mcp_public": true}`. Only on the owner's explicit request, and say
  what it bypasses. It applies from the next request.
- Stored in the option `wpos_abilities_mcp_public` (default off; the generic option tools refuse
  it). Site code can force it either way with the `wpos_abilities_mcp_public` filter; when
  `forced_by_filter` is true the switch has no effect, tell the owner.

Tell the owner what you turned on and why. Every gate, rule and exposure is visible and
reversible on the WPOS Abilities page.

## Using an ability well

- Read its schema before calling; send only documented keys. Invalid input comes back as
  `wpos_ability_invalid_input` with the plugin's own message.
- Prefer read abilities to orient, then write. Many plugins make writes opt-in a second time
  (Fluent Forms and FluentCart want a dry run first; WPForms and SureCart have a separate
  "allow edits" switch). A refusal that names such a switch is an owner decision, not a bug.
- Abilities run as the site's first administrator. The plugin's permission callback still
  decides, so a refusal there is final.
- A 409 from an Elementor ability means someone has the page open with unsaved changes.
