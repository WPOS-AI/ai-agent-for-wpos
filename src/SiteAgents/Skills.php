<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * Skills: what an agent can do on THIS site beyond reading public pages.
 *
 * Usually written by WPOS itself (CustomSkills: abilities, REST routes, content
 * queries and pages read as the visitor, connected with no code). Plugins can
 * also ship their own with the filter below.
 *
 * A skill is supplied by the site (usually because a plugin is active) and is
 * switched on per agent. Each skill declares tools; the backend shows them to
 * the model and calls them back through the signed /site-agents/tool route,
 * where they run here with the verified visitor's user id. The model never
 * chooses whose data it sees.
 *
 * Other plugins add skills with the `wpos_site_agents_skills` filter:
 *
 *   add_filter('wpos_site_agents_skills', function (array $skills) {
 *       $skills['bookings'] = [
 *           'label'       => 'Bookings',
 *           'description' => 'Check free appointment slots.',
 *           'available'   => fn() => class_exists('My_Bookings'),
 *           'prompt'      => 'Offer only slots that free_slots returned.',
 *           'tools'       => [
 *               'free_slots' => [
 *                   'description'  => 'Free appointment slots for a date.',
 *                   'input_schema' => ['type' => 'object', 'properties' => ['date' => ['type' => 'string']], 'required' => ['date']],
 *                   'run'          => fn(array $args, array $ctx) => ['ok' => true, 'slots' => [...]],
 *               ],
 *           ],
 *       ];
 *       return $skills;
 *   });
 *
 * Tool rules: read-only or scoped to the visitor; return ['ok' => false,
 * 'code' => 'login_required'|…, 'message' => …] when they cannot help; put
 * pages used in 'sources' => [['title', 'url']]. Nothing admin-level, ever.
 * A skill can also keep content out of the public search index
 * ('private_post_types', 'is_public') and offer audiences ('audiences').
 */
final class Skills
{
    /** @return array<string,array> every registered skill, available or not */
    public static function all(): array
    {
        // Nothing is built in: skills come from WPOS (CustomSkills, saved with the
        // save-skill ability) and from plugins that register their own.
        $skills = apply_filters('wpos_site_agents_skills', []);
        $out = [];
        foreach ((array) $skills as $id => $skill) {
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_-]{1,39}$/', $id) || !is_array($skill)) {
                continue;
            }
            $skill['id'] = $id;
            $skill['tools'] = array_filter((array) ($skill['tools'] ?? []), static fn($t, $name) => is_array($t) && is_callable($t['run'] ?? null) && preg_match('/^[a-z][a-z0-9_]{2,47}$/', (string) $name), ARRAY_FILTER_USE_BOTH);
            $out[$id] = $skill;
        }
        return $out;
    }

    /** @return array<string,array> skills whose plugin is active */
    public static function available(): array
    {
        return array_filter(self::all(), static fn($s) => !isset($s['available']) || (is_callable($s['available']) && call_user_func($s['available'])));
    }

    /** What the owner sees: id, label, description, tools, audiences, suggested templates. */
    public static function catalog(): array
    {
        $out = [];
        foreach (self::all() as $id => $s) {
            $isAvailable = isset(self::available()[$id]);
            $out[] = [
                'id'          => $id,
                'label'       => (string) ($s['label'] ?? $id),
                'description' => (string) ($s['description'] ?? ''),
                'available'   => $isAvailable,
                'needs'       => (string) ($s['needs'] ?? ''),
                'templates'   => array_values((array) ($s['templates'] ?? [])),
                'tools'       => array_map(static fn($name, $t) => ['name' => $name, 'description' => (string) ($t['description'] ?? '')], array_keys($s['tools']), $s['tools']),
                'audiences'   => array_map(static fn($k, $a) => ['id' => $id . ':' . $k, 'label' => (string) ($a['label'] ?? $k)], array_keys((array) ($s['audiences'] ?? [])), (array) ($s['audiences'] ?? [])),
            ];
        }
        return $out;
    }

    /** The manifest sent to the backend: every tool of every available skill. */
    public static function manifest(): array
    {
        $tools = [];
        foreach (self::available() as $id => $s) {
            foreach ($s['tools'] as $name => $t) {
                $tools[] = [
                    'skill'        => $id,
                    'name'         => $name,
                    'description'  => (string) ($t['description'] ?? ''),
                    'input_schema' => is_array($t['input_schema'] ?? null) ? $t['input_schema'] : ['type' => 'object', 'properties' => new \stdClass()],
                    'prompt'       => isset($s['prompt']) ? (string) $s['prompt'] : null,
                    // Changes something: the assistant only proposes, the visitor confirms.
                    'confirm'       => !empty($t['confirm']),
                    'confirm_title' => (string) ($t['confirm_title'] ?? ''),
                    'arg_labels'    => array_filter((array) ($t['arg_labels'] ?? []), 'strlen'),
                    // browser/navigate tools: carried out by the widget, never on the server.
                    'client'        => is_array($t['client'] ?? null) ? $t['client'] : null,
                ];
            }
        }
        return $tools;
    }

    /**
     * Run a skill tool for an agent. The skill must be available AND switched on
     * for that agent; the user id comes from the backend's verified visitor token.
     */
    public static function run(string $tool, array $args, array $ctx, array $enabledSkills)
    {
        foreach (self::available() as $id => $s) {
            if (isset($s['tools'][$tool])) {
                if (!in_array($id, $enabledSkills, true)) {
                    return null;
                }
                // Defence in depth for plugin-provided skills too: a confirm tool
                // never runs without the visitor's confirmed action.
                if (!empty($s['tools'][$tool]['confirm']) && empty($ctx['confirmed_action']) && empty($ctx['dry_run'])) {
                    return ['ok' => false, 'code' => 'needs_confirmation'];
                }
                $result = call_user_func($s['tools'][$tool]['run'], $args, $ctx);
                return is_array($result) ? $result : ['ok' => false, 'code' => 'tool_failed'];
            }
        }
        return null;
    }

    /**
     * May this post go into the public search index, by what skills declare? The
     * index also only ever stores what a logged-out visitor sees (VisitorView),
     * so this is a second, explicit fence.
     */
    public static function isPublic(\WP_Post $post): bool
    {
        foreach (self::available() as $s) {
            if (in_array($post->post_type, (array) ($s['private_post_types'] ?? []), true)) {
                return false;
            }
            if (is_callable($s['is_public'] ?? null) && !call_user_func($s['is_public'], $post)) {
                return false;
            }
        }
        return true;
    }

    /** Post types no skill wants indexed. */
    public static function privatePostTypes(): array
    {
        $types = [];
        foreach (self::available() as $s) {
            $types = array_merge($types, (array) ($s['private_post_types'] ?? []));
        }
        return array_values(array_unique($types));
    }

    /**
     * Is this user in the audience? "everyone", "logged_in", "role:<role>" (e.g.
     * role:student), or an audience a plugin's skill defines ("<skill>:<key>").
     * Context: post_id of the page being viewed.
     */
    public static function inAudience(string $audience, int $userId, array $ctx = []): bool
    {
        if ($audience === '' || $audience === 'everyone') {
            return true;
        }
        if ($audience === 'logged_in') {
            return $userId > 0;
        }
        if (str_starts_with($audience, 'role:')) {
            $user = $userId > 0 ? get_userdata($userId) : false;
            return $user && in_array(substr($audience, 5), (array) $user->roles, true);
        }
        [$skillId, $key] = array_pad(explode(':', $audience, 2), 2, '');
        $skill = self::available()[$skillId] ?? null;
        $check = $skill['audiences'][$key]['check'] ?? null;
        return is_callable($check) && $userId > 0 && (bool) call_user_func($check, $userId, $ctx);
    }
}
