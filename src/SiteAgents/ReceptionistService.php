<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Chat\Settings;

/**
 * Everything an owner (or an AI acting for the owner) can do with this site's
 * site agent. One implementation, three doors:
 *
 *   - the Site Agents panel           (AdminApi, REST wpcursor/v1/site-agent*)
 *   - WordPress abilities              (Abilities, wpos-site-agents/*), which the
 *                                       WPOS chat agent, the site MCP endpoint
 *                                       and owners' own agents all call
 *   - WP-CLI                           (Cli, wp wpos-agents …)
 *
 * Methods return plain arrays or a WP_Error with a short code and a sentence a
 * person (or a model) can act on.
 */
final class ReceptionistService
{
    public const LEAD_STATUSES = ['new', 'contacted', 'won', 'lost'];
    public const TEMPLATES = ['receptionist', 'tutor', 'faq', 'leads', 'custom'];
    private const TEST_PAGE = 'wpos://owner-test';
    private const MAX_AGENTS = 5;

    /** The agent the next calls act on; null = the site's primary agent. */
    private static ?string $using = null;

    /** Act on a specific agent (abilities and REST pass `agent`). Unknown ids are refused by requireAgent(). */
    public static function using(?string $agentId): void
    {
        self::$using = is_string($agentId) && $agentId !== '' ? $agentId : null;
    }

    private static function currentId(): string
    {
        return self::$using ?? SiteAgents::settings()['agent_id'];
    }

    // ---- Read ------------------------------------------------------------------

    /** The whole picture: agent, live state, AI supply, this month, knowledge, keys, recent leads. */
    public static function state(): array
    {
        $siteId = BackendClient::siteId();
        $settings = SiteAgents::settings();
        $current = SiteAgents::agentLocal(self::currentId());
        $out = [
            'connected'    => self::connected(),
            'show_on_site' => $current ? $current['enabled'] : false,
            'agents'       => [],
            'skills'       => Skills::catalog(),
            // For "where it shows" and "who can chat".
            'post_types'   => array_values(array_map(static fn($t) => ['name' => $t->name, 'label' => $t->labels->name], array_filter(get_post_types(['public' => true], 'objects'), static fn($t) => !in_array($t->name, array_merge(['attachment', SiteAgents::LEAD_POST_TYPE], SiteAgents::NEVER_INDEX), true)))),
            'roles'        => array_map(static fn($k, $r) => ['id' => 'role:' . $k, 'label' => translate_user_role($r['name'])], array_keys(wp_roles()->roles), wp_roles()->roles),
            'lead_email'   => $settings['notify_email'],
            'admin_email'  => (string) get_option('admin_email'),
            'site_name'    => wp_specialchars_decode((string) get_bloginfo('name'), ENT_QUOTES),
            'agent'        => null,
            'usage'        => null,
            'keys'         => null,
            'leads'        => self::leads(['limit' => 8])['leads'],
            'lead_counts'  => self::leadCounts(),
            // Leads stored this month, from the same source as lead_counts, so the Overview card and its "new" line can never disagree.
            'lead_month'   => self::leads(['since' => wp_date('Y-m-01 00:00:00'), 'limit' => 1])['total'],
            // Did the last per-lead notification email go out? null until one has been tried.
            'lead_mail'    => SiteAgents::leadMailStatus(),
            'leads_url'    => admin_url('edit.php?post_type=' . SiteAgents::LEAD_POST_TYPE),
            'site_url'     => home_url('/'),
            'shop'         => ProductFinder::available(),
            'routing'      => LeadRouting::publicView(),
            // Hosts the chat may link to (site-wide); [] = any https host.
            'link_domains' => SiteAgents::linkDomains(),
            'error'        => '',
        ];
        if (!$out['connected']) {
            return $out;
        }
        $list = self::agents();
        if (is_wp_error($list)) {
            $out['error'] = $list->get_error_code();
            return $out;
        }
        $out['agents'] = $list;
        $agent = self::agent();
        if (is_wp_error($agent)) {
            $out['error'] = $agent->get_error_code();
            return $out;
        }
        $out['agent'] = $agent;
        $keys = BackendClient::request('GET', "/manage/sites/{$siteId}/keys");
        if ($keys['ok']) {
            $out['keys'] = $keys['data'];
        }
        if ($agent) {
            $usage = BackendClient::request('GET', "/manage/agents/{$agent['id']}/usage");
            if ($usage['ok']) {
                $out['usage'] = $usage['data'];
                if (isset($out['usage']['knowledge']) && is_array($out['usage']['knowledge'])) {
                    $out['usage']['knowledge']['lastSync'] = SiteAgents::mergeLastRead($out['usage']['knowledge']['lastSync'] ?? null, SiteAgents::lastRead());
                }
            }
        }
        return $out;
    }

    /** @return array|null|\WP_Error the agent view, null when there is none yet */
    public static function agent()
    {
        $id = self::currentId();
        if ($id === '' || !SiteAgents::agentLocal($id)) {
            return null;
        }
        $list = BackendClient::request('GET', '/manage/sites/' . BackendClient::siteId() . '/agents');
        if (!$list['ok']) {
            return self::backendError($list);
        }
        foreach ($list['data']['agents'] ?? [] as $agent) {
            if ($agent['id'] === $id) {
                $view = self::agentView($agent);
                self::cacheAppearance($view);
                return $view;
            }
        }
        return null;
    }

    /** Every assistant on this site, briefly. @return array|\WP_Error */
    public static function agents()
    {
        $local = SiteAgents::agents();
        if (!$local) {
            return [];
        }
        $list = BackendClient::request('GET', '/manage/sites/' . BackendClient::siteId() . '/agents');
        if (!$list['ok']) {
            return self::backendError($list);
        }
        $primary = SiteAgents::settings()['agent_id'];
        $out = [];
        foreach ($list['data']['agents'] ?? [] as $a) {
            if (!isset($local[$a['id']])) {
                continue;
            }
            $l = $local[$a['id']];
            $out[] = [
                'id'       => $a['id'],
                'name'     => (string) $a['name'],
                'template' => (string) $a['template'],
                'status'   => (string) $a['status'],
                'primary'  => $a['id'] === $primary,
                'shown'    => $l['enabled'],
                'skills'   => $l['skills'],
                'where'    => $l['show_on'] === 'selected' ? ['post_types' => $l['post_types'], 'post_ids' => $l['post_ids']] : 'everywhere',
                'audience' => $l['audience'],
            ];
        }
        return $out;
    }

    /**
     * Archive an assistant: it stops answering everywhere and disappears from the
     * site; its conversations and usage stay on record.
     */
    public static function deleteAgent()
    {
        $agent = self::requireAgent();
        if (is_wp_error($agent)) {
            return $agent;
        }
        $res = BackendClient::request('DELETE', "/manage/agents/{$agent['id']}");
        if (!$res['ok']) {
            return self::backendError($res);
        }
        SiteAgents::forgetAgent($agent['id']);
        self::using(null);
        return ['deleted' => $agent['id'], 'state' => self::state()];
    }

    /** @return array{leads: array, total: int} */
    public static function leads(array $args = []): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 20)));
        $meta = [];
        if (!empty($args['status']) && in_array($args['status'], self::LEAD_STATUSES, true)) {
            $meta[] = $args['status'] === 'new'
                ? ['relation' => 'OR', ['key' => '_wpos_lead_status', 'value' => 'new'], ['key' => '_wpos_lead_status', 'compare' => 'NOT EXISTS']]
                : ['key' => '_wpos_lead_status', 'value' => $args['status']];
        }
        if (!empty($args['kind'])) {
            $meta[] = ['key' => '_wpos_lead_kind', 'value' => sanitize_key((string) $args['kind'])];
        }
        $query = new \WP_Query([
            'post_type'      => SiteAgents::LEAD_POST_TYPE,
            'post_status'    => 'private',
            'posts_per_page' => $limit,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'meta_query'     => $meta ?: null,
            'date_query'     => !empty($args['since']) ? [['after' => (string) $args['since']]] : null,
        ]);
        return ['leads' => array_map([self::class, 'leadView'], $query->posts), 'total' => (int) $query->found_posts];
    }

    /** @return array<string,int> */
    public static function leadCounts(): array
    {
        $counts = array_fill_keys(self::LEAD_STATUSES, 0);
        foreach (self::LEAD_STATUSES as $status) {
            $counts[$status] = self::leads(['status' => $status, 'limit' => 1])['total'];
        }
        return $counts;
    }

    /** @return array|\WP_Error */
    public static function conversations(int $limit = 30, ?string $before = null)
    {
        $agent = self::requireAgent();
        if (is_wp_error($agent)) {
            return $agent;
        }
        $query = '?limit=' . max(1, min(100, $limit)) . ($before ? '&before=' . rawurlencode($before) : '');
        $res = BackendClient::request('GET', "/manage/agents/{$agent['id']}/conversations{$query}");
        if (!$res['ok']) {
            return self::backendError($res);
        }
        $rows = array_map(static function (array $c): array {
            $c['is_test'] = ($c['page_url'] ?? '') === self::TEST_PAGE;
            return $c;
        }, $res['data']['conversations'] ?? []);
        return ['conversations' => $rows];
    }

    /** @return array|\WP_Error */
    public static function conversation(string $id)
    {
        $agent = self::requireAgent();
        if (is_wp_error($agent)) {
            return $agent;
        }
        if (!preg_match('/^saconv_[0-9a-f-]{36}$/', $id)) {
            return new \WP_Error('not_found', 'No conversation with that id.', ['status' => 404]);
        }
        $res = BackendClient::request('GET', "/manage/agents/{$agent['id']}/conversations/{$id}");
        return $res['ok'] ? $res['data'] : self::backendError($res);
    }

    /** Questions the site had no answer for this month: the content to-do list. */
    public static function unanswered()
    {
        $agent = self::requireAgent();
        if (is_wp_error($agent)) {
            return $agent;
        }
        $res = BackendClient::request('GET', "/manage/agents/{$agent['id']}/usage");
        return $res['ok'] ? ['questions' => $res['data']['unanswered'] ?? []] : self::backendError($res);
    }

    // ---- Write ---------------------------------------------------------------------

    /**
     * Create the agent, apply any settings given, show it on the site and
     * read the site's pages. If one exists already, the settings are applied to it.
     *
     * @return array|\WP_Error state()
     */
    public static function setup(array $in)
    {
        if (!self::connected()) {
            return new \WP_Error('not_connected', 'Connect this site to WPOS first.', ['status' => 409]);
        }
        // new=true adds another assistant (a tutor next to the agent, …);
        // otherwise the current one is set up or updated.
        $current = !empty($in['new']) ? null : self::agent();
        if (is_wp_error($current)) {
            return $current;
        }
        if (!$current && count(SiteAgents::agents()) >= self::MAX_AGENTS) {
            return new \WP_Error('agent_limit', 'A site can have up to 5 assistants. Delete one first.', ['status' => 409]);
        }
        if (!$current) {
            $template = in_array($in['template'] ?? '', self::TEMPLATES, true) ? $in['template'] : 'receptionist';
            $res = BackendClient::request('POST', '/manage/sites/' . BackendClient::siteId() . '/agents', [
                'template' => $template,
                'name'     => isset($in['name']) ? sanitize_text_field((string) $in['name']) : null,
                'config'   => (object) ['business_name' => sanitize_text_field((string) ($in['business_name'] ?? get_bloginfo('name')))],
            ]);
            if (!$res['ok'] || empty($res['data']['agent']['id'])) {
                return self::backendError($res);
            }
            $newId = $res['data']['agent']['id'];
            $isFirst = !SiteAgents::agents();
            SiteAgents::saveAgentLocal($newId, ['enabled' => false]);
            if ($isFirst) {
                SiteAgents::saveSettings(['agent_id' => $newId]);
            }
            self::using($newId);
            // A tutor talks to signed-in learners and explains at length; where it
            // appears and what it can read are connected per site (skills).
            if ($template === 'tutor') {
                $in += ['audience' => 'logged_in', 'take_leads' => false, 'reply_length' => 'normal'];
            }
        }
        // A shop gets the live product finder unless the caller says otherwise.
        $defaults = ['show_on_site' => true, 'status' => 'live'];
        if (ProductFinder::available() && !array_key_exists('product_finder', $in) && ($in['template'] ?? 'receptionist') !== 'tutor') {
            $defaults['product_finder'] = true;
        }
        $updated = self::update(array_diff_key(array_merge($defaults, $in), ['new' => 1, 'template' => 1]));
        if (is_wp_error($updated)) {
            return $updated;
        }
        $sync = SiteAgents::syncAll();
        if (!$sync['ok']) {
            return new \WP_Error('sync_failed', 'The agent was created but could not read the site yet. Try "Re-read site" in a minute.', ['status' => 502]);
        }
        return self::state();
    }

    /** Would two assistants answer the same visitor on the same page? */
    private static function placementsOverlap(array $a, array $b): bool
    {
        if (($a['audience'] ?? 'everyone') !== ($b['audience'] ?? 'everyone')) {
            return false;
        }
        $aAll = ($a['show_on'] ?? 'everywhere') !== 'selected';
        $bAll = ($b['show_on'] ?? 'everywhere') !== 'selected';
        if ($aAll || $bAll) {
            return true;
        }
        return (bool) array_intersect((array) ($a['post_types'] ?? []), (array) ($b['post_types'] ?? []))
            || (bool) array_intersect((array) ($a['post_ids'] ?? []), (array) ($b['post_ids'] ?? []));
    }

    /**
     * Change the agent. Every field is optional:
     * name, business_name, greeting, instructions, accent_color, take_leads,
     * pass_to_team, lead_email, show_on_site, supply_mode, monthly_cap_usd,
     * fallback_to_credits, status (live|paused), theme (look and feel, merged;
     * null clears a field), custom_css (scoped to the widget), link_domains
     * (site-wide chat link allowlist).
     *
     * @return array|\WP_Error state()
     */
    public static function update(array $in)
    {
        $agent = self::requireAgent();
        if (is_wp_error($agent)) {
            return $agent;
        }

        if (array_intersect_key($in, array_flip(['lead_webhook_url', 'weekly_digest', 'rotate_webhook_secret']))) {
            $saved = LeadRouting::save($in);
            if (is_wp_error($saved)) {
                return $saved;
            }
        }

        $local = [];
        $agentLocal = [];
        if (array_key_exists('show_on_site', $in)) {
            $agentLocal['enabled'] = (bool) $in['show_on_site'];
        }
        if (array_key_exists('show_on', $in)) {
            if (!in_array($in['show_on'], ['everywhere', 'selected'], true)) {
                return new \WP_Error('invalid_show_on', 'show_on is everywhere or selected (then give post_types and/or post_ids).', ['status' => 400]);
            }
            $agentLocal['show_on'] = $in['show_on'];
        }
        if (array_key_exists('post_types', $in)) {
            $bad = array_diff((array) $in['post_types'], get_post_types(['public' => true]));
            if ($bad) {
                return new \WP_Error('invalid_post_types', 'Not public post types on this site: ' . implode(', ', $bad), ['status' => 400]);
            }
            $agentLocal['post_types'] = (array) $in['post_types'];
        }
        if (array_key_exists('post_ids', $in)) {
            $agentLocal['post_ids'] = array_map('intval', (array) $in['post_ids']);
        }
        if (array_key_exists('audience', $in)) {
            $roles = array_map(static fn($r) => 'role:' . $r, array_keys(wp_roles()->roles));
            $valid = array_merge(['everyone', 'logged_in'], $roles, array_merge(...array_map(static fn($s) => array_column($s['audiences'], 'id'), Skills::catalog() ?: [['audiences' => []]])));
            if (!in_array($in['audience'], $valid, true)) {
                return new \WP_Error('invalid_audience', 'audience is one of: ' . implode(', ', $valid), ['status' => 400]);
            }
            $agentLocal['audience'] = $in['audience'];
        }
        $skillsChanged = false;
        if (array_key_exists('skills', $in)) {
            $available = array_keys(Skills::available());
            $unknown = array_diff((array) $in['skills'], $available);
            if ($unknown) {
                return new \WP_Error('unknown_skill', 'Not available on this site: ' . implode(', ', $unknown) . '. Available: ' . (implode(', ', $available) ?: 'none yet (connect one with save-skill)') . '.', ['status' => 400]);
            }
            $agentLocal['skills'] = array_values(array_unique((array) $in['skills']));
            $skillsChanged = true;
        }
        if (array_key_exists('lead_email', $in)) {
            $raw = trim((string) $in['lead_email']);
            $email = sanitize_email($raw);
            if ($raw !== '' && !is_email($email)) {
                return new \WP_Error('invalid_email', 'The lead email address is not valid.', ['status' => 400]);
            }
            $local['notify_email'] = $email;
        }
        // PG-097: the hosts the chat may turn into links. Site-wide (one option
        // for every assistant); [] = any https host.
        $linkDomains = null;
        if (array_key_exists('link_domains', $in)) {
            if (!is_array($in['link_domains']) && !is_string($in['link_domains'])) {
                return new \WP_Error('invalid_link_domains', 'link_domains is a list of hostnames, e.g. ["cal.com", "app.example.com"]; [] allows any https link.', ['status' => 400]);
            }
            $norm = SiteAgents::normaliseLinkDomains($in['link_domains']);
            if ($norm['rejected']) {
                return new \WP_Error('invalid_link_domains', 'Not hostnames: ' . implode(', ', array_map(static fn($r) => mb_substr(sanitize_text_field($r), 0, 80), array_slice($norm['rejected'], 0, 5))) . '. Use bare hostnames like cal.com (subdomains are included).', ['status' => 400]);
            }
            if (count($norm['domains']) > 50) {
                return new \WP_Error('invalid_link_domains', 'At most 50 link domains.', ['status' => 400]);
            }
            $linkDomains = $norm['domains'];
        }

        $config = [];
        foreach (['business_name' => 120, 'greeting' => 300, 'instructions' => 4000] as $field => $max) {
            if (array_key_exists($field, $in)) {
                $config[$field] = mb_substr(sanitize_textarea_field((string) $in[$field]), 0, $max);
            }
        }
        // Voice (docs/site-agents-voice.md): settings only; the ElevenLabs key is the owner's, in AI provider.
        if (isset($in['voice']) && is_array($in['voice'])) {
            $v = $in['voice'];
            $voice = [];
            if (array_key_exists('enabled', $v)) {
                $voice['enabled'] = (bool) $v['enabled'];
            }
            foreach (['voice_id' => 40, 'voice_name' => 60, 'button_label' => 30, 'spoken_greeting' => 240, 'language' => 3] as $field => $max) {
                if (isset($v[$field]) && is_scalar($v[$field])) {
                    $voice[$field] = mb_substr(sanitize_text_field((string) $v[$field]), 0, $max);
                }
            }
            // Same rules as the abilities schema (the backend checks again).
            if (isset($voice['voice_id']) && !preg_match('/^[A-Za-z0-9]{8,40}$/', $voice['voice_id'])) {
                unset($voice['voice_id']);
            }
            if (isset($voice['language']) && !preg_match('/^([a-z]{2,3})?$/', $voice['language'])) {
                unset($voice['language']);
            }
            if (isset($v['quality']) && in_array($v['quality'], ['fast', 'expressive'], true)) {
                $voice['quality'] = $v['quality'];
            }
            foreach (['speed', 'stability'] as $field) {
                if (isset($v[$field]) && is_numeric($v[$field])) {
                    $voice[$field] = $field === 'speed' ? max(0.7, min(1.2, (float) $v[$field])) : max(0.0, min(1.0, (float) $v[$field]));
                }
            }
            $config['voice'] = $voice; // the backend merges it over the current voice settings
        }
        if (array_key_exists('reply_length', $in)) {
            if (!in_array($in['reply_length'], ['short', 'normal', 'long'], true)) {
                return new \WP_Error('invalid_reply_length', 'reply_length is short, normal or long.', ['status' => 400]);
            }
            $config['reply_length'] = $in['reply_length'];
        }
        if ($linkDomains !== null) {
            // So the model only offers links the widget will show as links.
            $config['link_domains'] = $linkDomains;
        }
        if ($skillsChanged) {
            $config['skills'] = $agentLocal['skills'];
            $config['site_tools'] = Skills::manifest();
        }
        if (array_key_exists('retention_days', $in)) {
            $days = (int) $in['retention_days'];
            if ($days < 1 || $days > 365) {
                return new \WP_Error('invalid_retention', 'Keep conversations for 1 to 365 days.', ['status' => 400]);
            }
            $config['retention_days'] = $days;
        }
        if (array_key_exists('disclosure', $in)) {
            $text = trim(sanitize_text_field((string) $in['disclosure']));
            if (mb_strlen($text) < 12) {
                return new \WP_Error('invalid_disclosure', 'The AI disclosure can be reworded but not removed: visitors must be told they are talking to an AI.', ['status' => 400]);
            }
            $config['disclosure'] = mb_substr($text, 0, 240);
        }
        if (array_key_exists('checks', $in)) {
            if (!is_array($in['checks']) || count($in['checks']) > 20) {
                return new \WP_Error('invalid_checks', 'checks is a list of up to 20 {question, must_include[], must_not_include[]}.', ['status' => 400]);
            }
            $config['checks'] = array_values(array_map(static fn($c) => [
                'question'         => sanitize_text_field((string) ($c['question'] ?? '')),
                'must_include'     => array_values(array_map('sanitize_text_field', array_map('strval', (array) ($c['must_include'] ?? [])))),
                'must_not_include' => array_values(array_map('sanitize_text_field', array_map('strval', (array) ($c['must_not_include'] ?? [])))),
            ], $in['checks']));
        }
        if (array_key_exists('accent_color', $in)) {
            $color = sanitize_hex_color((string) $in['accent_color']);
            if (!$color || strlen($color) !== 7) {
                return new \WP_Error('invalid_color', 'Use a colour like #3b5bdb.', ['status' => 400]);
            }
            $config['accent_color'] = $color;
        }
        if (array_key_exists('theme', $in)) {
            if (!is_array($in['theme'])) {
                return new \WP_Error('invalid_theme', 'theme is an object of look-and-feel fields (see the ability schema).', ['status' => 400]);
            }
            // Merged over the current theme by the backend, which validates every field; null clears one.
            $config['theme'] = $in['theme'];
        }
        if (array_key_exists('custom_css', $in)) {
            if ($in['custom_css'] !== null && !is_string($in['custom_css'])) {
                return new \WP_Error('invalid_css', 'custom_css is a string of CSS.', ['status' => 400]);
            }
            // Scoped to the widget's Shadow DOM; the backend strips imports, external urls and scripts.
            $config['custom_css'] = $in['custom_css'];
        }
        if (array_key_exists('take_leads', $in) || array_key_exists('pass_to_team', $in) || array_key_exists('product_finder', $in)) {
            if (!empty($in['product_finder']) && !ProductFinder::available()) {
                return new \WP_Error('no_shop', 'The product finder needs WooCommerce, which is not active on this site.', ['status' => 400]);
            }
            $config['tools'] = [
                'leads'    => array_key_exists('take_leads', $in) ? (bool) $in['take_leads'] : $agent['take_leads'],
                'handoff'  => array_key_exists('pass_to_team', $in) ? (bool) $in['pass_to_team'] : $agent['pass_to_team'],
                'products' => array_key_exists('product_finder', $in) ? (bool) $in['product_finder'] : $agent['product_finder'],
            ];
        }

        // Every change also refreshes the site's language (searches use it).
        $config['site_language'] = str_replace('_', '-', (string) get_bloginfo('language'));
        $patch = [];
        if ($config) {
            $patch['config'] = $config;
        }
        if (isset($in['name']) && trim((string) $in['name']) !== '') {
            $patch['name'] = mb_substr(sanitize_text_field((string) $in['name']), 0, 80);
        }
        if (isset($in['supply_mode'])) {
            if (!in_array($in['supply_mode'], ['auto', 'wpos', 'byok'], true)) {
                return new \WP_Error('invalid_supply_mode', 'supply_mode is auto, wpos or byok.', ['status' => 400]);
            }
            $patch['supply_mode'] = $in['supply_mode'];
        }
        if (isset($in['monthly_cap_usd'])) {
            $cap = (float) $in['monthly_cap_usd'];
            if ($cap < 0 || $cap > 10000) {
                return new \WP_Error('invalid_cap', 'The monthly limit is between $0 and $10,000.', ['status' => 400]);
            }
            $patch['monthly_cap_usd'] = $cap;
        }
        if (array_key_exists('fallback_to_credits', $in)) {
            $patch['fallback_to_credits'] = (bool) $in['fallback_to_credits'];
        }
        if (isset($in['status']) && in_array($in['status'], ['live', 'paused'], true)) {
            $patch['status'] = $in['status'];
        }

        if ($patch) {
            $res = BackendClient::request('PATCH', "/manage/agents/{$agent['id']}", $patch);
            if (!$res['ok']) {
                return self::backendError($res);
            }
        }
        if ($local) {
            SiteAgents::saveSettings($local);
        }
        if ($agentLocal) {
            SiteAgents::saveAgentLocal($agent['id'], $agentLocal);
            // Two assistants must not answer the same visitors on the same pages: turning this one on turns
            // off any other that overlaps it (same audience, and both everywhere or sharing a page/post type).
            // A tutor for signed-in learners on chosen pages can still sit beside a receptionist.
            if (!empty($agentLocal['enabled'])) {
                $mine = SiteAgents::agentLocal($agent['id']) ?? [];
                foreach (SiteAgents::agents() as $otherId => $other) {
                    if ($otherId !== $agent['id'] && !empty($other['enabled']) && self::placementsOverlap($mine, $other)) {
                        SiteAgents::saveAgentLocal($otherId, ['enabled' => false]);
                    }
                }
            }
        }
        if ($linkDomains !== null) {
            update_option(SiteAgents::LINK_DOMAINS_OPTION, $linkDomains);
            // The list is site-wide: the other assistants' models hear it too.
            foreach (array_keys(SiteAgents::agents()) as $id) {
                if ($id !== $agent['id']) {
                    BackendClient::request('PATCH', "/manage/agents/{$id}", ['config' => ['link_domains' => $linkDomains]]);
                }
            }
        }
        return self::state();
    }

    /**
     * Re-send the skill manifest (what each skill's tools are) to every assistant
     * that uses skills. Run after a skill is saved or deleted, or a plugin that
     * provides one is switched on or off.
     */
    public static function syncSkills(): void
    {
        if (!self::connected()) {
            return;
        }
        $manifest = Skills::manifest();
        $available = array_keys(Skills::available());
        foreach (SiteAgents::agents() as $id => $local) {
            // Also when the list is now empty: the backend must drop removed tools.
            $skills = array_values(array_intersect($local['skills'], $available));
            BackendClient::request('PATCH', "/manage/agents/{$id}", ['config' => ['skills' => $skills, 'site_tools' => $manifest]]);
        }
    }

    /** @return array|\WP_Error */
    public static function saveSkill(array $in)
    {
        $privateBefore = Skills::privatePostTypes();
        $def = CustomSkills::save($in);
        if (is_wp_error($def)) {
            return $def;
        }
        // A type this skill now marks private (lessons, member content) leaves the
        // public index at once, not only for edits made from now on.
        $newlyPrivate = array_values(array_diff(Skills::privatePostTypes(), $privateBefore));
        if ($newlyPrivate) {
            $ids = get_posts(['post_type' => $newlyPrivate, 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true]);
            foreach (array_chunk($ids, 50) as $chunk) {
                SiteAgents::pushDocuments(array_map(static fn($id) => ['ref' => (get_post_type($id) === 'product' ? 'product:' : 'post:') . $id, 'deleted' => true], $chunk));
            }
        }
        self::syncSkills();
        return ['skill' => $def, 'next' => 'Test each tool with try-skill-tool (logged out, and as a real user), then switch the skill on for an assistant with update {skills: [...]}.'];
    }

    public static function deleteSkill(string $id)
    {
        if (!CustomSkills::delete($id)) {
            return new \WP_Error('not_found', 'No saved skill with that id (built-in skills cannot be deleted).', ['status' => 404]);
        }
        foreach (SiteAgents::agents() as $agentId => $local) {
            if (in_array($id, $local['skills'], true)) {
                SiteAgents::saveAgentLocal($agentId, ['skills' => array_values(array_diff($local['skills'], [$id]))]);
            }
        }
        self::syncSkills();
        return ['deleted' => $id];
    }

    /** The ElevenLabs voices this agent can use (needs an ElevenLabs key, or WPOS voice). */
    public static function voices()
    {
        $agent = self::requireAgent();
        if (is_wp_error($agent)) {
            return $agent;
        }
        $res = BackendClient::request('GET', '/manage/agents/' . $agent['id'] . '/voices');
        if (!$res['ok']) {
            $reason = (string) ($res['data']['reason'] ?? $res['data']['error'] ?? '');
            $msg = in_array($reason, ['voice_key_missing', 'voice_unconfigured'], true)
                ? 'Add an ElevenLabs key in AI provider to use voice.'
                : ($reason === 'voice_key_failing' ? 'The ElevenLabs key stopped working. Replace it in AI provider.' : 'Could not load voices. Try again.');
            return new \WP_Error($reason ?: 'voices_failed', $msg, ['status' => (int) ($res['status'] ?: 502)]);
        }
        return ['supply' => $res['data']['supply'] ?? null, 'voices' => $res['data']['voices'] ?? []];
    }

    /**
     * Who the owner may test as: a member of this site who holds no capability
     * the owner lacks (so never a network super admin unless the owner is one).
     */
    public static function checkTestUser(int $userId): ?\WP_Error
    {
        if ($userId <= 0) {
            return null;
        }
        $user = get_userdata($userId);
        if (!$user || (is_multisite() && !is_user_member_of_blog($userId))) {
            return new \WP_Error('not_found', 'No user with that id on this site.', ['status' => 404]);
        }
        if ($userId === get_current_user_id()) {
            return null;
        }
        if (is_super_admin($userId) && !is_super_admin()) {
            return new \WP_Error('forbidden', 'You cannot test as a network administrator.', ['status' => 403]);
        }
        foreach (array_keys(array_filter((array) $user->allcaps)) as $cap) {
            // allcaps also lists role names (subscriber, student…): not rights.
            if (wp_roles()->is_role($cap)) {
                continue;
            }
            if (!current_user_can($cap)) {
                return new \WP_Error('forbidden', 'You cannot test as someone with more rights than you.', ['status' => 403]);
            }
        }
        return null;
    }

    /**
     * Run one skill tool exactly as a visitor would trigger it: logged out
     * (user_id 0) or as a given user, so the owner sees what that person gets.
     */
    public static function trySkillTool(string $tool, array $args, int $asUserId = 0, bool $execute = false)
    {
        $bad = self::checkTestUser($asUserId);
        if ($bad) {
            return $bad;
        }
        if ($execute && $asUserId > 0 && $asUserId !== get_current_user_id()) {
            return new \WP_Error('dry_run_only', 'Running a tool for real as someone else is not allowed. Leave execute off for a dry run, or use as_user_id 0 or your own id.', ['status' => 403]);
        }
        $pageUrl = (string) ($args['_page_url'] ?? '');
        unset($args['_page_url']);
        // Tools that change things are dry runs unless the owner explicitly asks
        // to execute (which really acts on that user's account).
        $ctx = ['user_id' => $asUserId, 'page_url' => $pageUrl, 'conversation_id' => '', 'agent_id' => '', 'dry_run' => !$execute, 'confirmed_action' => $execute ? 'saact_00000000-0000-0000-0000-000000000000' : ''];
        $result = Skills::run($tool, $args, $ctx, array_keys(Skills::available()));
        if ($result === null) {
            return new \WP_Error('not_found', "No tool called {$tool} in the available skills.", ['status' => 404]);
        }
        return ['as' => $asUserId ? 'user ' . $asUserId : 'logged-out visitor', 'result' => $result];
    }

    /** @return array|\WP_Error */
    public static function resync()
    {
        if (!self::connected()) {
            return new \WP_Error('not_connected', 'Connect this site to WPOS first.', ['status' => 409]);
        }
        $res = SiteAgents::syncAll();
        if (!$res['ok']) {
            return new \WP_Error('sync_failed', 'Could not read the site right now. Try again in a minute.', ['status' => 502]);
        }
        return ['pages_sent' => $res['sent'], 'queued' => $res['queued'], 'index' => $res['stats']];
    }

    /** @return array|\WP_Error the lead */
    public static function updateLead(int $id, array $in)
    {
        $post = get_post($id);
        if (!$post || $post->post_type !== SiteAgents::LEAD_POST_TYPE) {
            return new \WP_Error('not_found', 'No lead with that id.', ['status' => 404]);
        }
        if (isset($in['status'])) {
            if (!in_array($in['status'], self::LEAD_STATUSES, true)) {
                return new \WP_Error('invalid_status', 'Lead status is new, contacted, won or lost.', ['status' => 400]);
            }
            update_post_meta($id, '_wpos_lead_status', $in['status']);
        }
        if (isset($in['note']) && trim((string) $in['note']) !== '') {
            $notes = get_post_meta($id, '_wpos_lead_notes', true);
            $notes = is_array($notes) ? $notes : [];
            $notes[] = ['at' => time(), 'by' => get_current_user_id(), 'text' => mb_substr(sanitize_textarea_field((string) $in['note']), 0, 2000)];
            update_post_meta($id, '_wpos_lead_notes', array_slice($notes, -50));
        }
        return self::leadView(get_post($id));
    }

    /**
     * Ask the agent a question exactly as a visitor would and return its
     * answer, sources and any action it proposed. Works while the widget is
     * hidden. Pass conversation_id to continue a test conversation.
     *
     * @return array|\WP_Error
     */
    public static function test(string $message, ?string $conversationId = null, ?int $asUserId = null, string $viewing = '')
    {
        $bad = self::checkTestUser((int) $asUserId);
        if ($bad) {
            return $bad;
        }
        if ($viewing !== '' && str_starts_with($viewing, '/')) {
            $viewing = home_url($viewing);
        }
        $agent = self::requireAgent();
        if (is_wp_error($agent)) {
            return $agent;
        }
        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 2000) {
            return new \WP_Error('invalid_message', 'Give a message of up to 2,000 characters.', ['status' => 400]);
        }
        // Continuing a test needs the same visitor id the conversation began with.
        $vidKey = static fn(string $conv) => 'wpos_sa_tv_' . md5($conv . '|' . (int) $asUserId . '|' . get_current_user_id());
        $vid = $conversationId ? get_transient($vidKey($conversationId)) : false;
        $vid = is_string($vid) && $vid !== '' ? $vid : rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
        $token = SiteAgents::mintToken($agent['id'], null, $asUserId, true, $vid);
        if ($token === '') {
            return new \WP_Error('not_connected', 'This site has no WPOS key yet. Reconnect it.', ['status' => 409]);
        }
        $response = wp_remote_post(untrailingslashit(Settings::getApiUrl()) . '/api/site-agents/v1/chat', [
            'timeout' => 60,
            'headers' => ['Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $token],
            'body'    => wp_json_encode([
                'agent_id'        => $agent['id'],
                'message'         => $message,
                'conversation_id' => $conversationId,
                'page'            => array_filter(['url' => self::TEST_PAGE, 'title' => 'Owner test', 'viewing' => $viewing ?: null]),
            ]),
        ]);
        if (is_wp_error($response)) {
            return new \WP_Error('backend_unreachable', 'Could not reach WPOS. Try again in a moment.', ['status' => 502]);
        }
        if ((int) wp_remote_retrieve_response_code($response) !== 200) {
            return self::backendError(['status' => (int) wp_remote_retrieve_response_code($response), 'data' => json_decode(wp_remote_retrieve_body($response), true) ?: [], 'error' => '']);
        }

        $out = ['answer' => '', 'sources' => [], 'proposed_action' => null, 'fallback' => null, 'conversation_id' => null, 'ai' => null];
        foreach (preg_split("/\n\n/", (string) wp_remote_retrieve_body($response)) as $chunk) {
            if (!preg_match('/^event: (.+)$/m', $chunk, $ev) || !preg_match('/^data: (.*)$/m', $chunk, $dt)) {
                continue;
            }
            $data = json_decode($dt[1], true);
            switch (trim($ev[1])) {
                case 'meta':
                    $out['conversation_id'] = $data['conversation_id'] ?? null;
                    if (is_string($out['conversation_id'])) {
                        set_transient($vidKey($out['conversation_id']), $vid, 2 * HOUR_IN_SECONDS);
                    }
                    break;
                case 'delta':     $out['answer'] .= (string) ($data['text'] ?? ''); break;
                case 'citations': $out['sources'] = $data['items'] ?? []; break;
                case 'action':    $out['proposed_action'] = ['fields' => $data['fields'] ?? [], 'note' => 'In a real chat the visitor confirms these details before anything is sent. Tests never send leads.']; break;
                case 'fallback':  $out['fallback'] = $data['reason'] ?? 'unavailable'; break;
                case 'done':      $out['ai'] = ['supply' => $data['supply'] ?? null, 'model' => $data['model'] ?? null, 'first_token_ms' => $data['first_token_ms'] ?? null]; break;
            }
        }
        $out['as'] = $asUserId === null ? 'you (the owner)' : ($asUserId > 0 ? 'user ' . $asUserId : 'a logged-out visitor');
        return $out;
    }

    /** Run the agent's quality checks now (each is a real, owner-test conversation). */
    public static function runChecks()
    {
        $agent = self::requireAgent();
        if (is_wp_error($agent)) {
            return $agent;
        }
        if (!$agent['checks']) {
            return new \WP_Error('no_checks', 'There are no quality checks yet. Add some first (update with checks).', ['status' => 400]);
        }
        $res = BackendClient::request('POST', "/manage/agents/{$agent['id']}/checks/run", [], 300);
        return $res['ok'] ? $res['data'] : self::backendError($res);
    }

    /** Panel only: an AI key is never accepted through an agent (it would land in a chat transcript). */
    public static function saveKey(array $in)
    {
        $res = BackendClient::request('PUT', '/manage/sites/' . BackendClient::siteId() . '/keys', [
            'provider'    => (string) ($in['provider'] ?? ''),
            'api_key'     => trim((string) ($in['api_key'] ?? '')),
            'fast_model'  => trim((string) ($in['fast_model'] ?? '')),
            'smart_model' => trim((string) ($in['smart_model'] ?? '')) ?: null,
            'scope'       => ($in['scope'] ?? '') === 'account' ? 'account' : 'site',
        ], 45);
        if (!$res['ok']) {
            $messages = [
                'key_check_failed'        => 'That key did not work with this model. Check the key and the model name.',
                'model_cannot_call_tools' => 'This model cannot use the tools the agent needs. Pick another model.',
                'byok_requires_paid_plan' => 'Using your own AI key is available on paid plans.',
                'invalid_key'             => 'That does not look like an API key.',
                'invalid_model'           => 'Enter a model name.',
                'unknown_provider'        => 'Pick a provider.',
                'slow_down'               => 'Too many key checks. Try again in a few minutes.',
            ];
            $code = $res['error'] ?: 'request_failed';
            if (($in['provider'] ?? '') === 'elevenlabs' && $code === 'key_check_failed') {
                $messages[$code] = 'ElevenLabs did not accept that key. Copy it again from elevenlabs.io → Developers → API keys.';
            }
            return new \WP_Error($code, $messages[$code] ?? 'The key could not be saved. Try again in a moment.', ['status' => $res['status'] ?: 502]);
        }
        return ['warning' => $res['data']['custom_model_warning'] ?? null, 'check' => $res['data']['check'] ?? null];
    }

    public static function deleteKey(string $keyId)
    {
        if (!preg_match('/^sakey_[0-9a-f-]{36}$/', $keyId)) {
            return new \WP_Error('not_found', 'No key with that id.', ['status' => 404]);
        }
        $res = BackendClient::request('DELETE', '/manage/sites/' . BackendClient::siteId() . '/keys/' . $keyId);
        return $res['ok'] ? self::state() : self::backendError($res);
    }

    // ---- Helpers ---------------------------------------------------------------------

    public static function connected(): bool
    {
        return BackendClient::siteId() !== '' && (Security::getSiteLicenseKey() ?: Security::getLicenseKey()) !== '';
    }

    /** @return array|\WP_Error */
    private static function requireAgent()
    {
        if (!self::connected()) {
            return new \WP_Error('not_connected', 'Connect this site to WPOS first.', ['status' => 409]);
        }
        $agent = self::agent();
        if ($agent === null) {
            return self::$using !== null && self::$using !== SiteAgents::settings()['agent_id']
                ? new \WP_Error('no_agent', 'No assistant with that id on this site. See list-agents.', ['status' => 404])
                : new \WP_Error('no_receptionist', 'This site has no AI assistant yet. Set one up first (wpos-site-agents/setup).', ['status' => 404]);
        }
        return $agent;
    }

    private static function agentView(array $agent): array
    {
        $c = is_array($agent['config'] ?? null) ? $agent['config'] : [];
        return [
            'id'                  => $agent['id'],
            'name'                => (string) $agent['name'],
            'status'              => (string) $agent['status'],
            'template'            => (string) $agent['template'],
            'business_name'       => (string) ($c['business_name'] ?? ''),
            'greeting'            => (string) ($c['greeting'] ?? ''),
            'instructions'        => (string) ($c['instructions'] ?? ''),
            'accent_color'        => (string) ($c['accent_color'] ?? '#3b5bdb'),
            'take_leads'          => !empty($c['tools']['leads']),
            'pass_to_team'        => !empty($c['tools']['handoff']),
            'product_finder'      => !empty($c['tools']['products']),
            'supply_mode'         => (string) $agent['supply_mode'],
            'monthly_cap_usd'     => (float) $agent['monthly_cap_usd'],
            'fallback_to_credits' => (bool) $agent['fallback_to_credits'],
            'checks'              => is_array($c['checks'] ?? null) ? $c['checks'] : [],
            'checks_last'         => is_array($c['checks_last'] ?? null) ? $c['checks_last'] : null,
            'retention_days'      => (int) ($c['retention_days'] ?? 30),
            'disclosure'          => (string) ($c['disclosure'] ?? 'You are chatting with an AI assistant. It can make mistakes; the team can follow up.'),
            'theme'               => is_array($c['theme'] ?? null) ? $c['theme'] : (object) [],
            'custom_css'          => (string) ($c['custom_css'] ?? ''),
            'reply_length'        => (string) ($c['reply_length'] ?? 'short'),
            'voice'               => is_array($c['voice'] ?? null) ? $c['voice'] : ['enabled' => false],
        ] + self::localView((string) $agent['id']);
    }

    private static function localView(string $id): array
    {
        $l = SiteAgents::agentLocal($id) ?? [];
        return [
            'primary'    => $id === SiteAgents::settings()['agent_id'],
            'skills'     => $l['skills'] ?? [],
            'show_on'    => $l['show_on'] ?? 'everywhere',
            'post_types' => $l['post_types'] ?? [],
            'post_ids'   => $l['post_ids'] ?? [],
            'audience'   => $l['audience'] ?? 'everyone',
        ];
    }

    /** Keep the plugin's copy of the widget's look in step with the backend. */
    private static function cacheAppearance(array $view): void
    {
        $appearance = [
            'name'         => $view['name'],
            'accent_color' => $view['accent_color'],
            'theme'        => (array) $view['theme'],
            'custom_css'   => $view['custom_css'],
        ];
        if ((SiteAgents::agentLocal($view['id'])['appearance'] ?? null) !== $appearance) {
            SiteAgents::saveAgentLocal($view['id'], ['appearance' => $appearance]);
        }
    }

    private static function leadView(\WP_Post $p): array
    {
        $notes = get_post_meta($p->ID, '_wpos_lead_notes', true);
        return [
            'id'              => $p->ID,
            'title'           => html_entity_decode($p->post_title, ENT_QUOTES), // not get_the_title(): it prefixes "Private:"
            'kind'            => (string) get_post_meta($p->ID, '_wpos_lead_kind', true) ?: 'message',
            'status'          => (string) get_post_meta($p->ID, '_wpos_lead_status', true) ?: 'new',
            'email'           => (string) get_post_meta($p->ID, '_wpos_lead_email', true),
            'phone'           => (string) get_post_meta($p->ID, '_wpos_lead_phone', true),
            'message'         => wp_strip_all_tags($p->post_content),
            'conversation_id' => (string) get_post_meta($p->ID, '_wpos_lead_conversation', true),
            'notes'           => is_array($notes) ? array_values(array_filter($notes, static fn($n) => is_array($n) && !empty($n['text']))) : [],
            'created_at'      => (int) get_post_time('U', true, $p),
            'edit_url'        => get_edit_post_link($p->ID, 'raw'),
        ];
    }

    /** A backend failure as a WP_Error with a sentence instead of a code. */
    private static function backendError(array $res): \WP_Error
    {
        $code = (string) ($res['error'] ?? '') ?: (string) ($res['data']['error'] ?? '') ?: 'backend_error';
        $messages = [
            'backend_unreachable'     => 'Could not reach WPOS. Try again in a moment.',
            'not_licensed'            => 'This site has no WPOS licence.',
            'invalid_license'         => 'The WPOS licence on this site is not active.',
            'site_not_on_account'     => 'This site is not on the WPOS account it is licensed to. Reconnect it.',
            'agent_limit'             => 'This site already has the maximum number of assistants.',
            'byok_requires_paid_plan' => 'Using your own AI key is available on paid plans.',
            'http_404'                => 'The WPOS service does not have Site Agents set up for this site yet. Reconnect the site, or contact support if it persists.',
            'not_found'               => 'The WPOS service could not find this site or assistant. Reconnect the site and try again.',
        ];
        $status = (int) ($res['status'] ?? 0) ?: 502;
        // Any 404 from the service (e.g. Site Agents not switched on there, whatever
        // body the router answers with) reads as "not set up", not a generic retry.
        $fallback = $status === 404 ? $messages['http_404'] : 'WPOS could not complete that. Try again in a moment.';
        return new \WP_Error($code, $messages[$code] ?? $fallback, ['status' => $status]);
    }
}
