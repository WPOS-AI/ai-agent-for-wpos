<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * Experiences: visitor-facing AI experiences built from ExperienceKit blocks
 * (a quiz, an AI search bar, a shopping concierge page, a guided enquiry, or
 * any shape WPOS composes), rendered by assets/site-agents/experience.js.
 *
 * Stored in the option wpos_site_agents_experiences:
 *   id => { id, name, agent_id, spec, enabled, show_on, post_types, post_ids, updated_at }
 *
 * Placed with [wpos_experience id="…"], the wpos/receptionist block or the
 * Elementor widget (pick an experience), or by placement floating/sidebar/modal
 * on the pages chosen with show_on/post_types/post_ids. A floating experience
 * replaces the plain chat bubble on the pages where it shows.
 */
final class Experiences
{
    private const OPTION = 'wpos_site_agents_experiences';
    private const HANDLE = 'wpos-experience';

    /** Experiences on the current page (inline ones register while the content renders). */
    private static array $onPage = [];

    public static function init(): void
    {
        add_shortcode('wpos_experience', static fn($atts = []) => self::markup((string) (shortcode_atts(['id' => ''], (array) $atts)['id'])));
        add_action('wp_footer', [self::class, 'printConfig'], 2);
        add_action('template_redirect', [self::class, 'maybePreview'], 0);
    }

    /** @return array<string,array> */
    public static function all(): array
    {
        $all = get_option(self::OPTION, []);
        return is_array($all) ? $all : [];
    }

    public static function get(string $id): ?array
    {
        return self::all()[$id] ?? null;
    }

    /** Tool names an experience of this agent may call: its switched-on skills' tools. */
    public static function toolsFor(string $agentId): array
    {
        $local = SiteAgents::agentLocal($agentId);
        if (!$local) {
            return [];
        }
        return array_values(array_map(static fn($t) => $t['name'], array_filter(Skills::manifest(), static fn($t) => in_array($t['skill'], $local['skills'], true))));
    }

    /**
     * Create or replace an experience. Give a full "spec", or a "preset" with
     * "params" (see ExperienceKit::presets()). Returns the saved experience.
     *
     * @return array|\WP_Error
     */
    public static function save(array $in)
    {
        $id = (string) ($in['id'] ?? '');
        if ($id === '') {
            $id = sanitize_key(mb_substr((string) ($in['name'] ?? 'experience'), 0, 30)) . '-' . substr(md5(uniqid('', true)), 0, 6);
        }
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,47}$/', $id)) {
            return new \WP_Error('invalid_experience', 'id: lowercase letters, digits, - and _ (2-48).', ['status' => 400]);
        }
        $existing = self::get($id);
        $agentId = (string) ($in['agent'] ?? ($existing['agent_id'] ?? SiteAgents::settings()['agent_id']));
        if (!SiteAgents::agentLocal($agentId)) {
            return new \WP_Error('invalid_experience', 'agent: no assistant with that id on this site (see list-agents).', ['status' => 400]);
        }
        if (!empty($in['preset'])) {
            $spec = ExperienceKit::preset((string) $in['preset'], (array) ($in['params'] ?? []));
            if (!$spec) {
                return new \WP_Error('invalid_experience', 'preset: one of ' . implode(', ', array_keys(ExperienceKit::presets())) . '.', ['status' => 400]);
            }
        } else {
            $spec = is_array($in['spec'] ?? null) ? $in['spec'] : ($existing['spec'] ?? null);
        }
        if (!is_array($spec)) {
            return new \WP_Error('invalid_experience', 'Give a "spec" (blocks) or a "preset".', ['status' => 400]);
        }
        $clean = ExperienceKit::validate($spec, self::toolsFor($agentId));
        if (is_wp_error($clean)) {
            return $clean;
        }
        $pick = static fn(string $k, $default) => array_key_exists($k, $in) ? $in[$k] : ($existing[$k] ?? $default);
        $exp = [
            'id'         => $id,
            'name'       => mb_substr(sanitize_text_field((string) ($in['name'] ?? ($existing['name'] ?? $id))), 0, 80),
            'agent_id'   => $agentId,
            'spec'       => $clean,
            'enabled'    => (bool) $pick('enabled', true),
            'show_on'    => $pick('show_on', 'everywhere') === 'selected' ? 'selected' : 'everywhere',
            'post_types' => array_values(array_filter(array_map('sanitize_key', (array) $pick('post_types', [])), 'post_type_exists')),
            'post_ids'   => array_values(array_filter(array_map('intval', (array) $pick('post_ids', [])))),
            'updated_at' => time(),
        ];
        $all = self::all();
        $all[$id] = $exp;
        update_option(self::OPTION, $all, false);
        return $exp;
    }

    public static function delete(string $id): bool
    {
        $all = self::all();
        if (!isset($all[$id])) {
            return false;
        }
        unset($all[$id]);
        update_option(self::OPTION, $all, false);
        return true;
    }

    /** Is an enabled experience using this agent? (Its chat sessions are then allowed.) */
    public static function agentInUse(string $agentId): bool
    {
        foreach (self::all() as $e) {
            if ($e['enabled'] && $e['agent_id'] === $agentId) {
                return true;
            }
        }
        return false;
    }

    /** A page on the site with the experience in it (draft unless asked). @return array|\WP_Error */
    public static function createPage(string $id, string $title, string $status = 'draft')
    {
        if (!self::get($id)) {
            return new \WP_Error('not_found', 'No experience with that id.', ['status' => 404]);
        }
        $postId = wp_insert_post([
            'post_type'    => 'page',
            'post_status'  => in_array($status, ['draft', 'publish'], true) ? $status : 'draft',
            'post_title'   => sanitize_text_field($title),
            'post_content' => '<!-- wp:shortcode -->[wpos_experience id="' . esc_attr($id) . '"]<!-- /wp:shortcode -->',
        ], true);
        return is_wp_error($postId) ? $postId : ['page_id' => $postId, 'url' => get_permalink($postId), 'status' => get_post_status($postId)];
    }

    /** @var array<string,bool>|null ids of experiences whose shortcode sits in published content, found once per request */
    private static ?array $placedInContent = null;

    /**
     * Which experiences are placed by shortcode, in ONE pass over the site's published content (not one
     * scan per experience). Looks in post_content and in Elementor's data (page builders keep their
     * content in post meta, and a shortcode widget there is still a placement). Tolerates the usual
     * variations: other attributes first, single or double quotes, no quotes, JSON-escaped quotes.
     *
     * @return array<string,bool>
     */
    private static function placedInContent(): array
    {
        if (self::$placedInContent !== null) {
            return self::$placedInContent;
        }
        global $wpdb;
        $needle = '%' . $wpdb->esc_like('[wpos_experience') . '%';
        $sources = [
            $wpdb->get_col($wpdb->prepare("SELECT post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_content LIKE %s", $needle)),
            $wpdb->get_col($wpdb->prepare(
                "SELECT m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_status = 'publish' AND m.meta_key = '_elementor_data' AND m.meta_value LIKE %s",
                $needle
            )),
        ];
        $found = [];
        foreach ($sources as $rows) {
            foreach ((array) $rows as $text) {
                if (preg_match_all('/\[wpos_experience\b[^\]]*?\bid\s*=\s*\\\\?["\']?([a-z0-9][a-z0-9_-]{1,47})/i', (string) $text, $m)) {
                    foreach ($m[1] as $id) {
                        $found[strtolower($id)] = true;
                    }
                }
            }
        }
        return self::$placedInContent = $found;
    }

    /**
     * Is it live anywhere? Floating, sidebar and modal experiences show themselves on the pages
     * chosen in "show on" while enabled. Inline and full-page ones only appear where their
     * shortcode sits in a published post (a draft page does not count).
     */
    public static function isPlaced(array $e): bool
    {
        if (empty($e['enabled'])) {
            return false;
        }
        if (in_array($e['spec']['placement'] ?? '', ['floating', 'sidebar', 'modal'], true)) {
            return true;
        }
        return isset(self::placedInContent()[strtolower((string) $e['id'])]);
    }

    /**
     * An admin-only preview link. Signed with a site token valid for a day, not
     * a session nonce: WPOS creates these from its own (non-browser) session and
     * the owner opens them in theirs. Opening still needs an administrator login.
     */
    public static function previewUrl(string $id): string
    {
        $exp = time() + DAY_IN_SECONDS;
        return add_query_arg(['wpos_experience_preview' => $id, 'exp' => $exp, 'sig' => self::previewSig($id, $exp)], home_url('/'));
    }

    private static function previewSig(string $id, int $exp): string
    {
        return substr(hash_hmac('sha256', $id . '|' . $exp, wp_salt('auth') . 'wpos-experience-preview'), 0, 32);
    }

    // ---- Front end -----------------------------------------------------------------------

    /** Inline markup for an experience; the runtime mounts it. */
    public static function markup(string $id): string
    {
        $exp = self::get($id);
        if (!$exp || (!$exp['enabled'] && !current_user_can('manage_options'))) {
            return current_user_can('edit_posts') ? '<div style="border:1px dashed #b6bcc6;padding:12px;border-radius:10px;color:#5b616b">' . esc_html__('WPOS experience not found or switched off.', 'ai-agent-for-wpos') . '</div>' : '';
        }
        $local = SiteAgents::agentLocal($exp['agent_id']);
        if (!$local || !Skills::inAudience($local['audience'], get_current_user_id(), ['post_id' => (int) get_queried_object_id()])) {
            return '';
        }
        self::$onPage[$id] = true;
        self::enqueue();
        $mode = $exp['spec']['placement'];
        if (in_array($mode, ['modal', 'floating', 'sidebar'], true)) {
            return ''; // mounted by the runtime outside the content
        }
        return sprintf('<div class="wpos-experience%s" data-wpos-experience="%s"></div>', $mode === 'page' ? ' wpos-experience-page' : '', esc_attr($id));
    }

    /** Floating/sidebar/modal experiences that belong on this page. */
    public static function floatingForPage(): array
    {
        if (is_admin()) {
            return [];
        }
        $postId = (int) get_queried_object_id();
        $out = [];
        foreach (self::all() as $id => $e) {
            if (!$e['enabled'] || !in_array($e['spec']['placement'], ['floating', 'sidebar', 'modal'], true)) {
                continue;
            }
            $local = SiteAgents::agentLocal($e['agent_id']);
            if (!$local || !Skills::inAudience($local['audience'], get_current_user_id(), ['post_id' => $postId])) {
                continue;
            }
            $placed = $e['show_on'] !== 'selected'
                || ($postId && in_array($postId, $e['post_ids'], true))
                || ($postId && is_singular() && in_array(get_post_type($postId), $e['post_types'], true));
            if ($placed) {
                $out[] = $id;
            }
        }
        return $out;
    }

    public static function enqueue(): void
    {
        $version = defined('WPOS_VERSION') ? WPOS_VERSION : '1';
        wp_enqueue_script(self::HANDLE, plugins_url('assets/site-agents/experience.js', WPOS_FILE), [], $version . '.' . filemtime(dirname(__DIR__, 2) . '/assets/site-agents/experience.js'), ['in_footer' => true, 'strategy' => 'defer']);
    }

    /** The specs of every experience on this page, printed before the runtime. */
    public static function printConfig(): void
    {
        if (!empty($_SERVER['HTTP_X_WPOS_AGENT_READ'])) {
            return;
        }
        foreach (self::floatingForPage() as $id) {
            self::$onPage[$id] = true;
        }
        if (!self::$onPage) {
            return;
        }
        self::enqueue();
        wp_localize_script(self::HANDLE, 'WPOS_EXPERIENCES', self::config(array_keys(self::$onPage), false));
    }

    private static function config(array $ids, bool $preview): array
    {
        $items = [];
        foreach ($ids as $id) {
            $e = self::get($id);
            if (!$e) {
                continue;
            }
            $local = SiteAgents::agentLocal($e['agent_id']) ?? [];
            $items[$id] = ['agent' => $e['agent_id'], 'spec' => $e['spec'], 'appearance' => $local['appearance'] ?? []];
        }
        return [
            'apiBase'    => SiteAgents::widgetApiUrl(),
            'sessionUrl' => rest_url(SiteAgents::REST_NAMESPACE . '/site-agents/session'),
            'restNonce'  => is_user_logged_in() ? wp_create_nonce('wp_rest') : '',
            'restBase'   => untrailingslashit(rest_url()),
            'previewSessionUrl' => rest_url(\WPOS\Core\LegacyProtocol::NS_V1 . '/site-agent/preview-session'),
            'voiceScript' => SiteAgents::voiceScriptUrl(),
            'botCheck'   => BotGuard::clientConfig(),
            'postId'     => (int) get_queried_object_id(),
            // Owner preview: chats and tools are owner tests (never counted, never send or confirm).
            'preview'    => $preview,
            // Shown with prices when a tool returns a bare number.
            'currency'   => function_exists('get_woocommerce_currency_symbol') ? html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES) : '',
            'items'      => $items,
        ];
    }

    /** Admin-only preview page: the experience alone, as visitors will see it. */
    public static function maybePreview(): void
    {
        $id = isset($_GET['wpos_experience_preview']) ? sanitize_text_field(wp_unslash((string) $_GET['wpos_experience_preview'])) : '';
        if ($id === '') {
            return;
        }
        $exp = (int) ($_GET['exp'] ?? 0);
        $sig = (string) ($_GET['sig'] ?? '');
        if (!current_user_can('manage_options') || $exp < time() || !hash_equals(self::previewSig($id, $exp), $sig) || !self::get($id)) {
            wp_die(esc_html__('Preview not available.', 'ai-agent-for-wpos'), 403);
        }
        $config = self::config([$id], true);
        $src = plugins_url('assets/site-agents/experience.js', WPOS_FILE) . '?v=' . filemtime(dirname(__DIR__, 2) . '/assets/site-agents/experience.js');
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . esc_html(self::get($id)['name']) . '</title>';
        echo '<style>body{margin:0;background:#f6f7f9;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}.wrap{max-width:1100px;margin:0 auto;padding:32px 20px}.note{font-size:12px;color:#6b7280;margin-bottom:14px}</style></head><body><div class="wrap">';
        echo '<div class="note">' . esc_html__('Preview: chats are tests, and nothing is sent, confirmed or counted. Cart changes are real: they use your own cart.', 'ai-agent-for-wpos') . '</div>';
        echo '<div class="wpos-experience" data-wpos-experience="' . esc_attr($id) . '"></div></div>';
        // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Standalone experience document (no wp_head/wp_footer); script URL is esc_url()-escaped.
        echo '<script>window.WPOS_EXPERIENCES=' . wp_json_encode($config) . ';</script><script src="' . esc_url($src) . '" defer></script></body></html>';
        exit;
    }
}
