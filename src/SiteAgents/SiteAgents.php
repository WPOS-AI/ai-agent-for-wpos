<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

use WPOS\Cache\PageCachePurge;
use WPOS\Chat\Security;
use WPOS\Chat\Settings;

/**
 * Site Agents — visitor-facing AI agents (receptionist, FAQ, lead capture).
 *
 * The agent itself runs on the WPOS backend. This module is the site's half:
 *
 *  - Session issuer   POST /wpcursor-ewb/v1/site-agents/session (public)
 *                     Mints a short-lived visitor token for the configured
 *                     agent. Signed with a key derived from the site's MCP
 *                     key, so the backend can verify it without a round trip.
 *                     Identity (a random visitor id, the WP user id when logged
 *                     in) comes only from here, never from the model.
 *  - Tool executor    POST /wpcursor-ewb/v1/site-agents/tool (backend only)
 *                     HMAC-signed calls from the backend. Runs a short,
 *                     fixed list of visitor-safe tools; nothing admin-level is
 *                     reachable from here.
 *  - Content sync     Published content is pushed to the backend's search
 *                     index when it changes (batched through WP-Cron).
 *  - Widget           Floating launcher (footer script) and [wpos_agent].
 *
 * Settings live in the option wpos_site_agents. Backend design:
 * backend docs/site-agents.md.
 */
final class SiteAgents
{
    public const OPTION = 'wpos_site_agents';
    /** Set once this site has had an agent (its conversations may outlive it). */
    public const EVER_OPTION = 'wpos_site_agents_ever';
    /**
     * Owner allowlist of external domains the visitor chat may link to (PG-088):
     * a list (or comma/newline-separated string) of hostnames; each also covers
     * its subdomains. Empty, the default, allows any https link. Filterable
     * via `wpos_site_agents_link_domains`.
     */
    public const LINK_DOMAINS_OPTION = 'wpos_site_agents_link_domains';
    public const REST_NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V1;
    public const LEAD_POST_TYPE = 'wpos_agent_lead';
    private const SYNC_QUEUE_OPTION = 'wpos_site_agents_sync_queue';
    /** When a full re-read last finished, whether or not it found anything new (the backend's own "last sync" moves only when a page changed). */
    private const LAST_READ_OPTION = 'wpos_site_agents_last_read';
    private const SYNC_HOOK = 'wpos_site_agents_sync';
    private const TOKEN_TTL = 1800;
    /** Most pages one widget change queues for re-reading (the queue flushes 40 per run). */
    public const WIDGET_RESYNC_CAP = 200;

    /** Visitor-safe core tools. Skill tools (Skills) run only when switched on for the agent. */
    private const TOOLS = ['search_content', 'submit_contact', 'search_products'];

    /** Builder internals that are public post types but never pages a visitor reads. */
    public const NEVER_INDEX = ['elementor_library', 'e-floating-buttons', 'wp_block', 'wp_navigation'];

    /** The agent this page shows (placement/audience, or an embed's choice). */
    private static ?string $pageAgent = null;

    /**
     * Whether the connected backend runs Site Agents (SITE_AGENTS_ENABLED).
     * Unknown (never reported, e.g. an older backend) counts as available, so
     * nothing disappears on a network blip; only an explicit "off" hides it.
     * Local agent settings are never touched, so switching it back on restores all.
     */
    public static function backendEnabled(): bool
    {
        self::refreshBackendFlagIfStale();
        return get_option(Security::BACKEND_SITE_AGENTS, '1') !== '0';
    }

    /** How long the stored backend switch is trusted before it is read again. */
    private const BACKEND_FLAG_TTL = 60;

    private static bool $flagChecked = false;

    /**
     * Keep the stored backend switch close to PostHog.
     *
     * The plugin used to learn it only from a licence validate, which an activated
     * site rarely runs, so turning the `site-agents-enabled` flag off hid the
     * dashboard entry within seconds and left this one showing indefinitely.
     *
     * At most once a minute, and only when a WPOS admin screen loads: it re-reads the switch
     * inline with a short timeout, so an unreachable backend costs one wait per
     * minute, not per page. Visitors, REST and cron never make the call (no
     * visitor waits on a remote request, and no new cron hook is added); they use
     * the value an admin load last stored. Nothing here can turn the module off
     * except an explicit "off" from the backend, so a network error keeps the last
     * value, like before.
     */
    private static function refreshBackendFlagIfStale(): void
    {
        if (self::$flagChecked) {
            return;
        }
        self::$flagChecked = true;

        $at = (int) get_option(Security::BACKEND_SITE_AGENTS_AT, 0);
        if ($at > 0 && (time() - $at) < self::BACKEND_FLAG_TTL) {
            return;
        }
        if (is_admin() && !wp_doing_ajax() && !wp_doing_cron() && self::onWposAdminPage()) {
            self::refreshBackendFlag();
        }
    }

    /**
     * Whether this admin request is for one of the plugin's own screens
     * (?page=wpos…). The switch is re-read only there: other wp-admin screens
     * must not wait on, or send anything to, the WPOS service.
     */
    private static function onWposAdminPage(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing check, no state change.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash((string) $_GET['page'])) : '';
        return $page !== '' && strpos($page, 'wpos') === 0;
    }

    /** Read the switch from the backend's licence status. */
    private static function refreshBackendFlag(): void
    {
        // Stamped first: a down backend must not be retried on every page load.
        update_option(Security::BACKEND_SITE_AGENTS_AT, time(), false);

        $licenseKey = Security::getLicenseKey();
        $apiUrl = \WPOS\Chat\Settings::getApiUrl();
        if (empty($licenseKey) || empty($apiUrl)) {
            return;
        }

        $response = wp_remote_get(
            rtrim($apiUrl, '/') . '/api/license/status/' . rawurlencode($licenseKey)
                . '?' . http_build_query(['siteUrl' => home_url()]),
            ['timeout' => 3, 'headers' => ['Accept' => 'application/json']]
        );
        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return;
        }
        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (is_array($body) && !empty($body['valid'])) {
            Security::rememberBackendFeatures($body);
        }
    }

    public static function init(): void
    {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
        add_action('init', [self::class, 'registerLeadType']);

        // Data-side modules stay registered so existing settings and experiences survive.
        AdminApi::init();
        Abilities::init();
        CustomSkills::init();
        Conversions::init();
        LeadRouting::init();
        Privacy::init();

        if (!self::backendEnabled()) {
            // Backend has Site Agents off: no menu, widget, embed, launcher, sync or
            // skills cron. Just tell admins why.
            add_action('admin_notices', [self::class, 'unavailableNotice']);
            if (defined('WP_CLI') && WP_CLI) {
                \WP_CLI::add_command('wpos-agents', Cli::class);
            }
            return;
        }

        add_action('wp_enqueue_scripts', [self::class, 'enqueueWidget']);
        add_action('wp_footer', [self::class, 'printWidgetConfig'], 1);
        add_shortcode('wpos_agent', [self::class, 'shortcode']);
        VisitorView::init();

        add_action('transition_post_status', [self::class, 'onStatusChange'], 10, 3);
        add_action('deleted_post', [self::class, 'onDeleted'], 10, 2);
        add_action(self::SYNC_HOOK, [self::class, 'flushSyncQueue']);
        // A widget edit leaves the page rows untouched but changes what visitors read.
        add_action('wpos_widget_dependents_refreshed', [self::class, 'onWidgetDependentsRefreshed'], 10, 3);

        Experiences::init();
        // Plugins switched on/off can add or remove skills: re-send the manifest.
        add_action('activated_plugin', [self::class, 'scheduleSkillSync']);
        add_action('deactivated_plugin', [self::class, 'scheduleSkillSync']);
        add_action('wpos_site_agents_skills_sync', [ReceptionistService::class, 'syncSkills']);
        Embed::init();
        add_action('admin_menu', [self::class, 'adminMenu'], 20);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('wpos-agents', Cli::class);
        }
    }

    /** Shown to admins on WPOS pages while the backend has Site Agents switched off. */
    public static function unavailableNotice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!current_user_can('manage_options') || !$screen || strpos((string) $screen->id, 'page_wpos') === false || Security::isHandoffMode()) {
            return;
        }
        echo '<div class="notice notice-info"><p>Site Agents is unavailable on this WPOS plan/backend, so it is hidden. Your agent settings are kept.</p></div>';
    }

    public static function scheduleSkillSync(): void
    {
        if (!wp_next_scheduled('wpos_site_agents_skills_sync')) {
            wp_schedule_single_event(time() + 10, 'wpos_site_agents_skills_sync');
        }
    }

    // ---- Settings ------------------------------------------------------------

    /** @return array{agent_id:string,enabled:bool,widget_api_url:string,notify_email:string} */
    public static function settings(): array
    {
        $s = get_option(self::OPTION, []);
        $s = is_array($s) ? $s : [];
        return [
            'agent_id'       => isset($s['agent_id']) && is_string($s['agent_id']) ? $s['agent_id'] : '',
            'enabled'        => !empty($s['enabled']),
            // The browser talks to the backend directly. Usually the same as the
            // plugin's API URL; differs in local Docker setups.
            'widget_api_url' => isset($s['widget_api_url']) && is_string($s['widget_api_url']) ? $s['widget_api_url'] : '',
            'notify_email'   => isset($s['notify_email']) && is_email($s['notify_email']) ? $s['notify_email'] : '',
            // Last known look of the widget (name, colour, theme, custom CSS), so the
            // launcher renders correctly before the first click. The backend copy is
            // the source of truth; ReceptionistService refreshes this one.
            'appearance'     => isset($s['appearance']) && is_array($s['appearance']) ? $s['appearance'] : [],
            // Every agent on this site: id => local settings (see agentLocal()).
            // agent_id above is the primary one (the agent); its
            // enabled/appearance mirror its entry here for older code.
            'agents'         => isset($s['agents']) && is_array($s['agents']) ? $s['agents'] : [],
        ];
    }

    /**
     * Local settings of each agent on this site:
     *   enabled     shown to visitors
     *   appearance  cached look for the first paint
     *   skills      skill ids switched on (Skills)
     *   show_on     'everywhere' | 'selected'
     *   post_types  with show_on=selected: e.g. ['course','lesson']
     *   post_ids    with show_on=selected: specific pages
     *   audience    'everyone' | 'logged_in' | '<skill>:<audience>'
     *
     * @return array<string,array>
     */
    public static function agents(): array
    {
        $s = self::settings();
        $agents = [];
        foreach ($s['agents'] as $id => $a) {
            if (is_string($id) && is_array($a)) {
                $agents[$id] = self::normaliseAgent($a);
            }
        }
        if ($s['agent_id'] !== '' && !isset($agents[$s['agent_id']])) {
            $agents = [$s['agent_id'] => self::normaliseAgent(['enabled' => $s['enabled'], 'appearance' => $s['appearance']])] + $agents;
        }
        if ($s['agent_id'] !== '' && isset($agents[$s['agent_id']])) {
            $agents[$s['agent_id']]['enabled'] = $s['enabled'];
            $agents[$s['agent_id']]['appearance'] = $s['appearance'];
        }
        return $agents;
    }

    public static function agentLocal(string $id): ?array
    {
        return self::agents()[$id] ?? null;
    }

    public static function saveAgentLocal(string $id, array $patch): array
    {
        update_option(self::EVER_OPTION, 1, false);
        $s = self::settings();
        $all = self::agents();
        $all[$id] = self::normaliseAgent(array_merge($all[$id] ?? [], $patch));
        $top = ['agents' => $all];
        if ($id === $s['agent_id'] || $s['agent_id'] === '') {
            $top['agent_id'] = $id;
            $top['enabled'] = $all[$id]['enabled'];
            $top['appearance'] = $all[$id]['appearance'];
        }
        self::saveSettings($top);
        return $all[$id];
    }

    public static function forgetAgent(string $id): void
    {
        $s = self::settings();
        $all = self::agents();
        unset($all[$id]);
        $top = ['agents' => $all];
        if ($s['agent_id'] === $id) {
            $next = array_key_first($all);
            $top += ['agent_id' => $next ?? '', 'enabled' => $next ? $all[$next]['enabled'] : false, 'appearance' => $next ? $all[$next]['appearance'] : []];
        }
        self::saveSettings($top);
    }

    private static function normaliseAgent(array $a): array
    {
        return [
            'enabled'    => !empty($a['enabled']),
            'appearance' => is_array($a['appearance'] ?? null) ? $a['appearance'] : [],
            'skills'     => array_values(array_filter((array) ($a['skills'] ?? []), 'is_string')),
            'show_on'    => ($a['show_on'] ?? '') === 'selected' ? 'selected' : 'everywhere',
            'post_types' => array_values(array_filter(array_map('sanitize_key', (array) ($a['post_types'] ?? [])))),
            'post_ids'   => array_values(array_filter(array_map('intval', (array) ($a['post_ids'] ?? [])))),
            'audience'   => is_string($a['audience'] ?? null) && $a['audience'] !== '' ? $a['audience'] : 'everyone',
        ];
    }

    public static function saveSettings(array $patch): array
    {
        $s = array_merge(self::settings(), $patch);
        update_option(self::OPTION, $s, false);
        return self::settings();
    }

    public static function widgetApiUrl(): string
    {
        $url = self::settings()['widget_api_url'] ?: Settings::getApiUrl();
        return untrailingslashit($url) . '/api/site-agents/v1';
    }

    /** HMAC key shared with the backend, derived from the site MCP key (never the key itself). */
    private static function agentKey(): string
    {
        $mcpKey = Security::getMcpApiKey();
        return $mcpKey === '' ? '' : hash_hmac('sha256', 'wpos-site-agents/v1', $mcpKey, true);
    }

    public static function siteHost(): string
    {
        $parts = wp_parse_url(home_url());
        $host = strtolower($parts['host'] ?? '');
        return isset($parts['port']) ? $host . ':' . $parts['port'] : $host;
    }

    // ---- REST ----------------------------------------------------------------

    public static function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, '/site-agents/session', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'createSession'],
            // Public by design: any visitor may open the chat. Abuse is bounded by
            // the per-IP limit here and the backend's per-visitor/IP/agent limits.
            'permission_callback' => '__return_true',
            'args'                => ['agent_id' => ['required' => true, 'type' => 'string']],
        ]);
        register_rest_route(self::REST_NAMESPACE, '/site-agents/tool', [
            'methods'             => 'POST',
            'callback'            => [self::class, 'runTool'],
            // Authenticated inside the callback by the backend's HMAC signature.
            'permission_callback' => '__return_true',
        ]);
    }

    public static function createSession(\WP_REST_Request $request)
    {
        $agentId = (string) $request->get_param('agent_id');
        $local = $agentId !== '' ? self::agentLocal($agentId) : null;
        // Shown as the chat bubble, or powering an experience that is switched on.
        if (!$local || (!$local['enabled'] && !Experiences::agentInUse($agentId))) {
            return new \WP_Error('agent_unavailable', 'Agent unavailable', ['status' => 404]);
        }
        // Who may chat is checked here, with the real logged-in user. What each
        // tool returns is checked again on every call.
        if (!Skills::inAudience($local['audience'], get_current_user_id(), ['post_id' => (int) $request->get_param('post_id')])) {
            return new \WP_Error('agent_unavailable', 'Agent unavailable', ['status' => 403]);
        }
        $key = self::agentKey();
        if ($key === '') {
            return new \WP_Error('agent_unavailable', 'Agent unavailable', ['status' => 503]);
        }
        // Renewing: keep the same visitor (and so their conversation and any
        // pending confirm card) when the old token is ours, for this agent and
        // this same logged-in user. A renewal needs no new bot check.
        // Tokens are cheap (the backend limits real use per visitor and IP); many visitors
        // can share one address (offices, mobile networks), so this only stops floods.
        // Before the bot check, so a flood cannot make the site call Turnstile per request
        // (a visitor usually needs two calls: the challenge, then the token).
        if (!self::rateLimit('session', 240, HOUR_IN_SECONDS)) {
            return new \WP_Error('slow_down', 'Too many requests', ['status' => 429]);
        }
        $prev = self::previousVisitor((string) $request->get_param('previous'), $agentId, $key, get_current_user_id());
        $guard = BotGuard::check($request, $prev !== null);
        if ($guard !== null) {
            return $guard;
        }

        $response = new \WP_REST_Response(['token' => self::mintToken($agentId, $key, null, false, $prev['vid'] ?? null, $prev['since'] ?? null), 'expires_in' => self::TOKEN_TTL]);
        $response->header('Cache-Control', 'no-store');
        return $response;
    }

    /**
     * A visitor token for this site's agent. The visitor id is random; the WP
     * user id is whoever is logged in. Also used for the owner's test chat,
     * which is why it does not depend on the widget being shown.
     */
    public static function mintToken(string $agentId, ?string $key = null, ?int $asUserId = null, bool $test = false, ?string $vid = null, ?int $since = null): string
    {
        $key = $key ?? self::agentKey();
        if ($key === '') {
            return '';
        }
        $payload = [
            'v'     => 1,
            'agent' => $agentId,
            'host'  => self::siteHost(),
            'vid'   => $vid !== null && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $vid) ? $vid : self::b64url(random_bytes(18)),
            // $asUserId: owner tests "as this user" (callers check the owner is an admin).
            'uid'   => ($asUserId ?? get_current_user_id()) ?: null,
            // Owner test chats: the backend never carries out actions for these.
            'test'  => $test ?: null,
            'iat'   => time(),
            // When this visitor's first token was issued: renewals keep it, and stop after a day.
            'since' => $since ?? time(),
            'exp'   => time() + self::TOKEN_TTL,
        ];
        $body = self::b64url((string) wp_json_encode($payload));
        return $body . '.' . self::b64url(hash_hmac('sha256', $body, $key, true));
    }

    /**
     * The visitor of an earlier token we minted (up to a day after it expired, and
     * at most a day after their first token), or null.
     *
     * @return array{vid:string,since:int}|null
     */
    public static function previousVisitor(string $token, string $agentId, string $key, int $userId, bool $test = false): ?array
    {
        if ($token === '' || strlen($token) > 2048 || !str_contains($token, '.') || $key === '') {
            return null;
        }
        [$body, $sig] = explode('.', $token, 2);
        if (!hash_equals(self::b64url(hash_hmac('sha256', $body, $key, true)), $sig)) {
            return null;
        }
        $p = json_decode((string) base64_decode(strtr($body, '-_', '+/')), true);
        if (!is_array($p) || ($p['agent'] ?? '') !== $agentId || (int) ($p['uid'] ?? 0) !== $userId
            || !empty($p['test']) !== $test || (int) ($p['exp'] ?? 0) < time() - DAY_IN_SECONDS) {
            return null;
        }
        $since = (int) ($p['since'] ?? $p['iat'] ?? 0);
        if (!is_string($p['vid'] ?? null) || $since < time() - DAY_IN_SECONDS) {
            return null; // one solved check does not last forever
        }
        return ['vid' => $p['vid'], 'since' => $since];
    }

    public static function runTool(\WP_REST_Request $request)
    {
        $raw = (string) $request->get_body();
        if (!self::verifyBackendSignature($request, $raw)) {
            return new \WP_Error('invalid_signature', 'Invalid signature', ['status' => 401]);
        }
        $data = json_decode($raw, true);
        // The agent must be one of this site's agents. Whether the widget is shown
        // to visitors is a separate switch: the owner's test chat still works.
        $local = is_array($data) ? self::agentLocal((string) ($data['agent_id'] ?? '')) : null;
        if (!$local) {
            return new \WP_Error('agent_unavailable', 'Agent unavailable', ['status' => 404]);
        }
        $tool = (string) ($data['tool'] ?? '');
        $args = is_array($data['args'] ?? null) ? $data['args'] : [];
        $context = is_array($data['context'] ?? null) ? $data['context'] : [];
        if (!in_array($tool, self::TOOLS, true)) {
            // The user id is the one the backend verified in the visitor token.
            $result = Skills::run($tool, $args, [
                'user_id'         => max(0, (int) ($context['wp_user_id'] ?? 0)),
                'page_url'        => (string) ($context['page_url'] ?? ''),
                'conversation_id' => (string) ($context['conversation_id'] ?? ''),
                'agent_id'        => (string) $data['agent_id'],
                // Set only when the backend runs an action the visitor confirmed.
                'confirmed_action' => preg_match('/^saact_[0-9a-f-]{36}$/', (string) ($context['confirmed_action'] ?? '')) ? (string) $context['confirmed_action'] : '',
            ], $local['skills']);
            return $result === null
                ? new \WP_Error('tool_not_allowed', 'Tool not allowed', ['status' => 403])
                : new \WP_REST_Response($result);
        }

        switch ($tool) {
            case 'search_content':
                return new \WP_REST_Response(self::searchContent((string) ($args['query'] ?? '')));
            case 'search_products':
                return new \WP_REST_Response(ProductFinder::search($args));
            case 'submit_contact':
                return new \WP_REST_Response(self::submitContact($args, $context));
        }
        return new \WP_Error('tool_not_allowed', 'Tool not allowed', ['status' => 403]);
    }

    private static function verifyBackendSignature(\WP_REST_Request $request, string $raw): bool
    {
        $key = self::agentKey();
        $ts = (int) $request->get_header('x_wpos_agent_ts');
        $nonce = (string) $request->get_header('x_wpos_agent_nonce');
        $sig = (string) $request->get_header('x_wpos_agent_sig');
        if ($key === '' || $ts <= 0 || abs(time() - $ts) > 300 || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) || !preg_match('/^[a-f0-9]{64}$/', $sig)) {
            return false;
        }
        $expected = hash_hmac('sha256', $ts . '.' . $nonce . '.' . $raw, $key);
        if (!hash_equals($expected, $sig)) {
            return false;
        }
        // Replay guard: each nonce once within the timestamp window.
        $nonceKey = 'wpos_sa_n_' . md5($nonce);
        if (get_transient($nonceKey)) {
            return false;
        }
        set_transient($nonceKey, 1, 600);
        return true;
    }

    // ---- Tools -----------------------------------------------------------------

    /** Live search of published, public content. Used when the backend index has nothing. */
    private static function searchContent(string $query): array
    {
        $query = trim(wp_strip_all_tags($query));
        if ($query === '' || mb_strlen($query) > 200) {
            return ['ok' => true, 'results' => []];
        }
        $q = new \WP_Query([
            's'                   => $query,
            'post_type'           => self::syncPostTypes(),
            'post_status'         => 'publish',
            'has_password'        => false,
            'posts_per_page'      => 5,
            'no_found_rows'       => true,
            'ignore_sticky_posts' => true,
        ]);
        $results = [];
        foreach ($q->posts as $post) {
            // Same rule as the index: only what a logged-out visitor sees on the
            // page (members-only and lesson text are hidden by their plugins).
            $doc = self::documentFor((int) $post->ID);
            if ($doc === null || !empty($doc['deleted'])) {
                continue;
            }
            $results[] = [
                'title'   => (string) $doc['title'],
                'url'     => (string) $doc['url'],
                'excerpt' => mb_substr((string) $doc['content'], 0, 1500),
            ];
        }
        return ['ok' => true, 'results' => $results];
    }

    private const LEAD_MAIL_OPTION = 'wpos_site_agents_lead_mail';

    /** @return array{ok:bool,at:int,error:string}|null the outcome of the last lead notification email */
    public static function leadMailStatus(): ?array
    {
        $m = get_option(self::LEAD_MAIL_OPTION);
        return is_array($m) && isset($m['ok']) ? ['ok' => (bool) $m['ok'], 'at' => (int) ($m['at'] ?? 0), 'error' => (string) ($m['error'] ?? '')] : null;
    }

    /** A lead / callback / handoff / fallback message, confirmed by the visitor. */
    private static function submitContact(array $args, array $context): array
    {
        // Per visitor (the backend also limits confirms per visitor and IP), with a
        // high site-wide ceiling so one sender cannot block everyone's enquiries.
        $visitor = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($context['visitor_id'] ?? ''));
        if (($visitor !== '' && !self::rateLimit('contact_' . md5($visitor), 5, HOUR_IN_SECONDS, 'site')) || !self::rateLimit('contact', 200, HOUR_IN_SECONDS, 'site')) {
            return ['ok' => false, 'code' => 'slow_down'];
        }
        $kind = in_array($args['kind'] ?? '', ['lead', 'callback', 'handoff', 'message'], true) ? $args['kind'] : 'message';
        $name = sanitize_text_field((string) ($args['name'] ?? ''));
        $email = sanitize_email((string) ($args['email'] ?? ''));
        $phone = preg_replace('/[^0-9+()\-\s.]/', '', (string) ($args['phone'] ?? ''));
        $message = sanitize_textarea_field((string) ($args['message'] ?? ''));
        if ($name === '' || $message === '' || ($email === '' && trim((string) $phone) === '')) {
            return ['ok' => false, 'code' => 'invalid_fields'];
        }

        $labels = ['lead' => 'New lead', 'callback' => 'Callback request', 'handoff' => 'Question for the team', 'message' => 'Message'];
        $postId = wp_insert_post([
            'post_type'    => self::LEAD_POST_TYPE,
            'post_status'  => 'private',
            'post_title'   => sprintf('%s: %s', $labels[$kind], $name),
            'post_content' => $message,
            'meta_input'   => [
                '_wpos_lead_kind'         => $kind,
                '_wpos_lead_status'       => 'new',
                '_wpos_lead_email'        => $email,
                '_wpos_lead_phone'        => $phone,
                '_wpos_lead_conversation' => sanitize_text_field((string) ($context['conversation_id'] ?? '')),
            ],
        ], true);
        if (is_wp_error($postId)) {
            return ['ok' => false, 'code' => 'store_failed'];
        }
        /** A lead was stored: webhooks, CRM sync and anything else hook in here. */
        do_action('wpos_site_agents_lead_created', (int) $postId, ['kind' => $kind, 'name' => $name, 'email' => $email, 'phone' => $phone, 'message' => $message]);

        $to = self::settings()['notify_email'] ?: get_option('admin_email');
        $lines = [
            sprintf('%s from the AI assistant on %s', $labels[$kind], wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)),
            '',
            'Name: ' . $name,
            'Email: ' . ($email ?: '-'),
            'Phone: ' . ($phone ?: '-'),
            '',
            $message,
        ];
        $headers = $email ? ['Reply-To: ' . $name . ' <' . $email . '>'] : [];
        // The lead is already saved; the email is only the notification. Remember whether it
        // left, so the owner is told when it did not instead of finding out from a quiet inbox.
        $mailError = '';
        $onFail = static function ($err) use (&$mailError): void {
            $mailError = $err instanceof \WP_Error ? $err->get_error_message() : 'unknown';
        };
        add_action('wp_mail_failed', $onFail);
        $sent = wp_mail($to, sprintf('[%s] %s: %s', wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES), $labels[$kind], $name), implode("\n", $lines), $headers);
        remove_action('wp_mail_failed', $onFail);
        update_option(self::LEAD_MAIL_OPTION, ['ok' => (bool) $sent, 'at' => time(), 'error' => mb_substr($mailError, 0, 200)], false);

        return ['ok' => true, 'id' => $postId];
    }

    public static function registerLeadType(): void
    {
        register_post_type(self::LEAD_POST_TYPE, [
            'labels'          => ['name' => 'Agent leads', 'singular_name' => 'Agent lead'],
            'public'          => false,
            // Only owners see leads (contact details), only once there is an agent,
            // and never on a site handed over to a client.
            'show_ui'         => self::agents() !== [] && !Security::isHandoffMode(),
            'show_in_menu'    => 'tools.php',
            'show_in_rest'    => false,
            'capabilities'    => [
                'edit_post' => 'manage_options', 'read_post' => 'manage_options', 'delete_post' => 'manage_options',
                'edit_posts' => 'manage_options', 'edit_others_posts' => 'manage_options', 'delete_posts' => 'manage_options',
                'publish_posts' => 'manage_options', 'read_private_posts' => 'manage_options', 'create_posts' => 'do_not_allow',
            ],
            'map_meta_cap'    => false,
            'supports'        => ['title', 'editor', 'custom-fields'],
        ]);
    }

    // ---- Content sync ------------------------------------------------------------

    /** @return string[] */
    public static function syncPostTypes(): array
    {
        // Only what an anonymous visitor can read: no builder internals, and nothing
        // a skill keeps private (lessons, quizzes, certificates, member-only types).
        $types = array_values(array_diff(get_post_types(['public' => true]), ['attachment', self::LEAD_POST_TYPE], self::NEVER_INDEX, Skills::privatePostTypes()));
        return apply_filters('wpos_site_agents_post_types', $types);
    }

    public static function onStatusChange(string $new, string $old, \WP_Post $post): void
    {
        if (wp_is_post_revision($post)) {
            return;
        }
        if ($new === 'publish' || $old === 'publish') {
            self::queue($post->ID);
        }
    }

    public static function onDeleted(int $postId, $post = null): void
    {
        // Gone by the time the queue runs: remember which document it was.
        self::queue($postId, $post instanceof \WP_Post && $post->post_type === 'product' ? 'product' : 'post');
    }

    /**
     * A widget changed and the pages that place it were refreshed (WidgetDependents):
     * queue those pages for re-indexing in the same debounced single-event queue
     * a page edit uses, so the agent stops quoting the old widget text.
     *
     * Published, public, indexable pages only, deduped, capped. A widget that is placed nowhere
     * (every new widget, every edit before it is placed) has nothing to re-read and queues nothing.
     * Only a blind refresh (WidgetDependents could not say which pages: a deleted widget, an unknown
     * usage scan, or more pages than it lists) queues the most recently modified ones as well; a
     * full re-read stays the explicit resync.
     *
     * @param int[]       $pages Post ids the widget is placed on (empty when none or unknown).
     * @param string|null $name  Widget name, when known.
     * @param bool|null   $blind True when the pages could not be determined. Null (an older caller):
     *                           blind only when the widget name is unknown.
     */
    public static function onWidgetDependentsRefreshed($pages = [], $name = null, $blind = null): void
    {
        if (!self::agents()) {
            return;
        }
        $types = self::syncPostTypes();
        $ids = array_values(array_unique(array_map('intval', is_array($pages) ? $pages : [])));
        if ($blind === null) {
            $blind = $name === null || $name === '';
        }
        if (!$ids && !$blind) {
            return; // placed nowhere: nothing to re-read
        }
        if ($blind) {
            $ids = array_values(array_unique(array_merge($ids, get_posts([
                'post_type'      => $types,
                'post_status'    => 'publish',
                'posts_per_page' => self::WIDGET_RESYNC_CAP,
                'fields'         => 'ids',
                'has_password'   => false,
                'orderby'        => 'modified',
                'order'          => 'DESC',
                'no_found_rows'  => true,
            ]))));
        }
        $keep = [];
        foreach ($ids as $id) {
            $post = get_post($id);
            if ($post && $post->post_status === 'publish' && $post->post_password === '' && in_array($post->post_type, $types, true)) {
                $keep[] = (int) $id;
            }
            if (count($keep) >= self::WIDGET_RESYNC_CAP) {
                break;
            }
        }
        if ($keep) {
            self::queueMany($keep);
        }
    }

    /** Queue posts for (re)indexing. $type is set for deleted posts (their type is gone with them). */
    private static function queue(int $postId, string $type = ''): void
    {
        self::queueMany([$postId], $type);
    }

    /**
     * $changed: the page changed (an edit, publish, unpublish or a widget it places),
     * so its host/CDN cache copy is purged before the re-read (PG-099).
     */
    private static function queueMany(array $ids, string $type = '', bool $changed = true): void
    {
        if (!$ids || !self::agents()) {
            return;
        }
        $queue = get_option(self::SYNC_QUEUE_OPTION, []);
        $queue = is_array($queue) ? $queue : [];
        foreach ($ids as $id) {
            $queue[(int) $id] = [
                'type'    => $type ?: ($queue[(int) $id]['type'] ?? ''),
                'tries'   => 0,
                'changed' => $changed || !empty($queue[(int) $id]['changed']),
            ];
        }
        update_option(self::SYNC_QUEUE_OPTION, $queue, false);
        if (!wp_next_scheduled(self::SYNC_HOOK)) {
            wp_schedule_single_event(time() + 15, self::SYNC_HOOK);
        }
    }

    public static function flushSyncQueue(): void
    {
        $queue = get_option(self::SYNC_QUEUE_OPTION, []);
        delete_option(self::SYNC_QUEUE_OPTION);
        if (!is_array($queue) || !$queue) {
            return;
        }
        // Each document is a page render, so a run takes a bounded batch and
        // leaves the rest for the next one.
        $now = array_slice($queue, 0, 40, true);
        $rest = array_slice($queue, 40, null, true);
        $retry = [];
        $docs = [];
        self::purgeBeforeReread($now);
        foreach ($now as $id => $entry) {
            $entry = is_array($entry) ? $entry : ['type' => '', 'tries' => 0];
            $made = self::documentsFor((int) $id, (string) ($entry['type'] ?? ''));
            if ($made === null) {
                // Could not read it as a visitor right now: try again a few times,
                // never index unverified content.
                if ((int) $entry['tries'] < 4) {
                    $retry[$id] = ['type' => $entry['type'] ?? '', 'tries' => (int) $entry['tries'] + 1];
                }
                continue;
            }
            foreach ($made as $doc) {
                $docs[] = [$id, $entry, $doc];
            }
        }
        foreach (array_chunk($docs, 20) as $batch) {
            $res = self::pushDocuments(array_column($batch, 2));
            if (!$res['ok']) {
                // The backend did not take them: keep them for the next run.
                foreach ($batch as [$id, $entry]) {
                    if ((int) ($entry['tries'] ?? 0) < 4) {
                        $retry[$id] = ['type' => $entry['type'] ?? '', 'tries' => (int) ($entry['tries'] ?? 0) + 1];
                    }
                }
            }
        }
        $left = $rest + $retry;
        if ($left) {
            $current = get_option(self::SYNC_QUEUE_OPTION, []); // edits made while this ran
            update_option(self::SYNC_QUEUE_OPTION, (is_array($current) ? $current : []) + $left, false);
            wp_schedule_single_event(time() + ($retry && !$rest ? 120 : 20), self::SYNC_HOOK);
        }
    }

    /**
     * Clear the host and CDN cache copy of the changed pages about to be re-read
     * (PG-099), through every host cache PageCachePurge knows. The read itself
     * already goes past the caches (VisitorView::READ_ARG); this makes visitors see
     * the new copy too, instead of whatever the cache had until it expired.
     * Retries were purged on their first run, a full re-sync changed nothing, and
     * deleted posts have no page left to purge. The site's opt-out of automatic
     * purges (wpos_page_cache_auto_purge) is respected; a host that refuses
     * never stops the re-read.
     *
     * @param array<int,mixed> $entries Queue entries by post id.
     * @return int[] The post ids purged.
     */
    public static function purgeBeforeReread(array $entries): array
    {
        $ids = [];
        foreach ($entries as $id => $entry) {
            if (is_array($entry) && !empty($entry['changed']) && (int) ($entry['tries'] ?? 0) === 0 && get_post((int) $id)) {
                $ids[] = (int) $id;
            }
        }
        if (!$ids || !class_exists(PageCachePurge::class) || !apply_filters('wpos_page_cache_auto_purge', true)) {
            return [];
        }
        try {
            PageCachePurge::purge('posts', $ids, ['site_agent_reread']);
        } catch (\Throwable $e) {
            return [];
        }
        return $ids;
    }

    /**
     * The sync documents for one post id, or null when it cannot be verified now.
     * A post that no longer exists is removed under both references it may have had.
     *
     * @return array<int,array>|null
     */
    private static function documentsFor(int $postId, string $type = ''): ?array
    {
        if (!get_post($postId)) {
            return $type !== '' ? [['ref' => $type . ':' . $postId, 'deleted' => true]] : [['ref' => 'post:' . $postId, 'deleted' => true], ['ref' => 'product:' . $postId, 'deleted' => true]];
        }
        $doc = self::documentFor($postId);
        return $doc === null ? null : [$doc];
    }

    /**
     * Index every published page/post/product. Reads up to 30 now (each is a
     * page render) and queues the rest for WP-Cron, so a big site cannot time
     * out the admin screen.
     *
     * @return array{ok:bool,sent:int,queued:int,stats:array}
     */
    /** The time the last full re-read finished (ISO 8601, UTC), or null if none has run. */
    public static function lastRead(): ?string
    {
        $v = get_option(self::LAST_READ_OPTION, '');
        return is_string($v) && $v !== '' ? $v : null;
    }

    /**
     * The "last read" shown under "What it knows": the later of the index's own last change and the last finished re-read.
     * The index only moves when a page is new or edited, so a re-read that found nothing new left the old time showing.
     */
    public static function mergeLastRead(?string $indexLastSync, ?string $lastRead): ?string
    {
        $a = $indexLastSync ? strtotime($indexLastSync) : false;
        $b = $lastRead ? strtotime($lastRead) : false;
        if ($b === false) {
            return $indexLastSync;
        }
        if ($a === false || $b > $a) {
            return gmdate('c', $b);
        }
        return $indexLastSync;
    }

    public static function syncAll(): array
    {
        $ids = get_posts([
            'post_type'      => self::syncPostTypes(),
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'has_password'   => false,
            'orderby'        => 'modified',
            'order'          => 'DESC',
        ]);
        $now = array_slice($ids, 0, 30);
        $stats = [];
        $later = array_slice($ids, 30);
        foreach (array_chunk($now, 15) as $chunk) {
            $docs = [];
            foreach ($chunk as $id) {
                $doc = self::documentFor((int) $id);
                if ($doc === null) {
                    $later[] = $id; // not readable as a visitor right now: retried from the queue
                } else {
                    $docs[] = $doc;
                }
            }
            if (!$docs) {
                continue;
            }
            $res = self::pushDocuments($docs);
            if (!$res['ok']) {
                return ['ok' => false, 'sent' => 0, 'queued' => 0, 'stats' => []];
            }
            $stats = is_array($res['body']['stats'] ?? null) ? $res['body']['stats'] : $stats;
        }
        self::queueMany(array_map('intval', $later), '', false); // a full re-read: nothing changed, purge nothing
        update_option(self::LAST_READ_OPTION, gmdate('c'), false);
        return ['ok' => true, 'sent' => count($now), 'queued' => max(0, count($ids) - 30), 'stats' => $stats];
    }

    /**
     * One post as a sync document; anything a logged-out visitor cannot read is
     * sent as a deletion.
     *
     * The text is the page as a logged-out visitor sees it (VisitorView), so
     * whatever any plugin restricts (courses, memberships, drip, "log in to
     * read more") stays out of the index without knowing that plugin. When the
     * site cannot read its own page, the answer is null ("not now"): nothing is
     * indexed from stored content, which would skip those restrictions.
     */
    public static function documentFor(int $postId): ?array
    {
        $post = get_post($postId);
        $ref = ($post && $post->post_type === 'product' ? 'product:' : 'post:') . $postId;
        if (!$post || $post->post_status !== 'publish' || post_password_required($post) || !in_array($post->post_type, self::syncPostTypes(), true) || !Skills::isPublic($post)) {
            return ['ref' => $ref, 'deleted' => true];
        }
        $title = html_entity_decode(get_the_title($post), ENT_QUOTES);
        // Only what a logged-out visitor is actually shown. When the site cannot
        // read its own page (loopback blocked or timing out) nothing is indexed:
        // stored content would skip membership plugins' restrictions.
        if (!VisitorView::works()) {
            return null;
        }
        $view = VisitorView::fetch((string) get_permalink($post), 0);
        if (!$view['ok']) {
            return null;
        }
        if (!$view['locked'] && trim((string) $view['text']) !== '') {
            return ['ref' => $ref, 'url' => get_permalink($post), 'title' => $title, 'content' => mb_substr((string) $view['text'], 0, 60000)];
        }
        return ['ref' => $ref, 'deleted' => true]; // redirected, refused or empty for a logged-out visitor
    }

    /** Plain text of a post as a visitor would read it, incl. Woo price/stock. */
    public static function plainText(\WP_Post $post): string
    {
        $content = $post->post_content;
        // Elementor stores the visible text in its own data; render it when present.
        if (class_exists('\Elementor\Plugin') && get_post_meta($post->ID, '_elementor_edit_mode', true) === 'builder') {
            $rendered = \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($post->ID);
            if (is_string($rendered) && $rendered !== '') {
                $content = $rendered;
            }
        } else {
            $content = do_blocks($content);
            // Builder tags first (text kept): see ContentFacts::stripBuilderShortcodes.
            $content = strip_shortcodes(\WPOS\Seo\ContentFacts::stripBuilderShortcodes($content));
        }
        $text = $post->post_excerpt . "\n" . $content;
        if ($post->post_type === 'product' && function_exists('wc_get_product')) {
            $product = wc_get_product($post->ID);
            if ($product) {
                $text .= sprintf("\nPrice: %s\nIn stock: %s", wp_strip_all_tags(wc_price((float) $product->get_price())), $product->is_in_stock() ? 'yes' : 'no');
            }
        }
        $text = wp_strip_all_tags(preg_replace('#<(script|style)[^>]*>.*?</\1>#si', ' ', $text));
        $text = html_entity_decode($text, ENT_QUOTES);
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** @return array{ok:bool,status:int,body:mixed} */
    public static function pushDocuments(array $docs): array
    {
        return $docs ? self::signedPost('/sync', ['docs' => array_values($docs)], 20) : ['ok' => false, 'status' => 0, 'body' => 'nothing to send'];
    }

    /**
     * POST to the backend's site routes (/sync, /conversion), signed with the
     * site's derived agent key.
     *
     * @return array{ok:bool,status:int,body:mixed}
     */
    public static function signedPost(string $path, array $payload, int $timeout = 10): array
    {
        $key = self::agentKey();
        $siteId = (string) get_option('wpos_site_id', '');
        if ($key === '' || $siteId === '') {
            return ['ok' => false, 'status' => 0, 'body' => 'not connected'];
        }
        $body = (string) wp_json_encode($payload);
        $ts = (string) time();
        $nonce = self::b64url(random_bytes(16));
        $response = wp_remote_post(untrailingslashit(Settings::getApiUrl()) . '/api/site-agents/v1' . $path, [
            'timeout' => $timeout,
            'headers' => [
                'Content-Type'       => 'application/json',
                'X-WPOS-Site-Id'     => $siteId,
                'X-WPOS-Agent-Ts'    => $ts,
                'X-WPOS-Agent-Nonce' => $nonce,
                'X-WPOS-Agent-Sig'   => hash_hmac('sha256', $ts . '.' . $nonce . '.' . $body, $key),
            ],
            'body'    => $body,
        ]);
        if (is_wp_error($response)) {
            return ['ok' => false, 'status' => 0, 'body' => $response->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        return ['ok' => $code === 200, 'status' => $code, 'body' => json_decode(wp_remote_retrieve_body($response), true)];
    }

    /** WPOS AI → Site Agents: opens the agent panel in the WPOS app. */
    public static function adminMenu(): void
    {
        global $admin_page_hooks;
        // Not for a client behind a handover: the agent is the operator's to run.
        if (!isset($admin_page_hooks['wpos']) || !current_user_can('manage_options') || Security::isHandoffMode()) {
            return;
        }
        add_submenu_page('wpos', 'Site Agents', 'Site Agents', 'manage_options', 'admin.php?page=wpos&panel=receptionist');
    }

    // ---- Widget --------------------------------------------------------------------

    /**
     * Load the widget for this page's agent. An embed may name an agent (it wins);
     * otherwise the first agent whose placement and audience fit this page and
     * visitor, agents placed on selected pages before site-wide ones.
     */
    public static function enqueueWidget(?string $agentId = null): void
    {
        if (is_admin() || !empty($_SERVER['HTTP_X_WPOS_AGENT_READ'])) {
            return;
        }
        // A floating experience on this page takes the bubble's corner. A sidebar
        // (a tab on the side edge) or pop-up does not, so the chat stays.
        // (As a hook callback this gets '' rather than null.)
        if ($agentId === null || $agentId === '') {
            foreach (Experiences::floatingForPage() as $expId) {
                if ((Experiences::get($expId)['spec']['placement'] ?? '') === 'floating') {
                    return;
                }
            }
        }
        $agents = self::agents();
        $postId = (int) get_queried_object_id();
        $fits = static fn(string $id): bool => isset($agents[$id]) && $agents[$id]['enabled']
            && Skills::inAudience($agents[$id]['audience'], get_current_user_id(), ['post_id' => $postId]);
        if ($agentId !== null && $agentId !== '' && $fits($agentId)) {
            self::$pageAgent = $agentId;
        } elseif (self::$pageAgent === null) {
            $ordered = $agents;
            uasort($ordered, static fn($a, $b) => ($a['show_on'] === 'selected' ? 0 : 1) <=> ($b['show_on'] === 'selected' ? 0 : 1));
            foreach ($ordered as $id => $a) {
                if ($fits($id) && self::placedHere($a, $postId)) {
                    self::$pageAgent = $id;
                    break;
                }
            }
        }
        if (self::$pageAgent === null) {
            return;
        }
        $file = dirname(__DIR__, 2) . '/assets/site-agents/widget.js';
        $version = (defined('WPOS_VERSION') ? WPOS_VERSION : '1') . (is_readable($file) ? '.' . filemtime($file) : '');
        $url = plugins_url('assets/site-agents/widget.js', WPOS_FILE);
        wp_enqueue_script('wpos-site-agent', $url, [], $version, ['in_footer' => true, 'strategy' => 'defer']);
    }

    /** Config printed in the footer, after any embed in the content had its say. */
    public static function printWidgetConfig(): void
    {
        if (self::$pageAgent === null || !wp_script_is('wpos-site-agent', 'enqueued')) {
            return;
        }
        $local = self::agentLocal(self::$pageAgent);
        wp_localize_script('wpos-site-agent', 'WPOS_SITE_AGENT', [
            'agentId'    => self::$pageAgent,
            'postId'     => (int) get_queried_object_id(),
            'apiBase'    => self::widgetApiUrl(),
            'sessionUrl' => rest_url(self::REST_NAMESPACE . '/site-agents/session'),
            'restNonce'  => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            // For skills that act in the visitor's browser (cart, coupons): this site's REST root.
            'restBase'   => untrailingslashit(rest_url()),
            // Loaded only when the agent offers voice (assets/site-agents/voice.js).
            'voiceScript' => self::voiceScriptUrl(),
            'botCheck'   => BotGuard::clientConfig(),
            'appearance' => $local['appearance'] ?? [],
            // Off-site link allowlist for the chat; [] = any https host.
            'linkDomains' => self::linkDomains(),
        ]);
    }

    /**
     * The chat's external link allowlist (LINK_DOMAINS_OPTION), normalised to
     * unique lower-case hostnames: schemes, paths, ports, "*." and leading dots
     * are stripped; anything that is not a dotted hostname is dropped.
     *
     * @return list<string>
     */
    public static function linkDomains(): array
    {
        return self::normaliseLinkDomains(apply_filters('wpos_site_agents_link_domains', get_option(self::LINK_DOMAINS_OPTION, [])))['domains'];
    }

    /**
     * Normalise an allowlist (a list, or a comma/space/newline separated
     * string) as linkDomains() describes. `rejected` holds the non-empty
     * entries that are not hostnames, so a caller can refuse them instead of
     * silently dropping them.
     *
     * @param mixed $raw
     * @return array{domains: list<string>, rejected: list<string>}
     */
    public static function normaliseLinkDomains($raw): array
    {
        $items = is_string($raw) ? preg_split('/[\s,]+/', $raw) : (is_array($raw) ? $raw : []);
        $out = [];
        $rejected = [];
        foreach ($items as $item) {
            if (!is_string($item)) {
                if (is_scalar($item)) {
                    $rejected[] = (string) $item;
                }
                continue;
            }
            $d = strtolower(trim($item));
            $d = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $d);
            $d = (string) preg_replace('#[/?\#:].*$#', '', $d);
            $d = ltrim((string) preg_replace('#^\*\.#', '', $d), '.');
            if ($d !== '' && preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $d)) {
                $out[$d] = true;
            } elseif (trim($item) !== '') {
                $rejected[] = trim($item);
            }
        }
        return ['domains' => array_keys($out), 'rejected' => $rejected];
    }

    private static function placedHere(array $a, int $postId): bool
    {
        if ($a['show_on'] !== 'selected') {
            return true;
        }
        if ($postId && in_array($postId, $a['post_ids'], true)) {
            return true;
        }
        return $postId > 0 && is_singular() && in_array(get_post_type($postId), $a['post_types'], true);
    }

    /** [wpos_agent mode="inline|button" height="520" label="Chat with us" agent="agent_…"] — see Embed. */
    public static function shortcode($atts = []): string
    {
        return Embed::markup(shortcode_atts(['mode' => 'inline', 'height' => 520, 'label' => '', 'agent' => ''], (array) $atts, 'wpos_agent'));
    }

    // ---- Helpers -------------------------------------------------------------------

    private static function rateLimit(string $bucket, int $max, int $window, string $scope = 'ip'): bool
    {
        // Behind a proxy that does not restore the visitor's address, hosts can
        // supply it (e.g. from a header only their proxy sets).
        $ip = (string) apply_filters('wpos_site_agents_client_ip', (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $who = $scope === 'ip' ? md5($ip) : 'site';
        $key = 'wpos_sa_rl_' . $bucket . '_' . $who;
        $count = (int) get_transient($key);
        if ($count >= $max) {
            return false;
        }
        set_transient($key, $count + 1, $window);
        return true;
    }

    /** URL of the shared voice runtime, versioned by its file time. */
    public static function voiceScriptUrl(): string
    {
        $file = dirname(__DIR__, 2) . '/assets/site-agents/voice.js';
        return plugins_url('assets/site-agents/voice.js', WPOS_FILE) . '?v=' . (file_exists($file) ? filemtime($file) : '1');
    }

    private static function b64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
