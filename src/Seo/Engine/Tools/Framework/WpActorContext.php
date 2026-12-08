<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\Capability;
use WposSeo\Contracts\Provenance;

/**
 * Builds an ActorContext from the WordPress runtime (CONTRACT §8). App-Password
 * Basic auth inherits the user's FULL caps; WPOS SEO narrows them per-actor via
 * the `wpos_seo_actor_capabilities` filter.
 *
 * Capability mapping (default): a logged-in user with `manage_options` is
 * granted the full capability set; an `edit_posts` user gets the read +
 * SEO-edit-ish caps; others get wpos_seo_read only when they can read. The filter
 * lets a site override this for fine-grained per-actor scoping.
 */
final class WpActorContext
{
    /**
     * @return list<Capability>
     */
    public static function defaultCapabilitiesForCurrentUser(): array
    {
        // Outside WordPress (CLI/unit) there is no current user; grant nothing.
        // Unreachable in a real-WP integration test (current_user_can defined).
        // @codeCoverageIgnoreStart
        if (!function_exists('current_user_can')) {
            return [];
        }
        // @codeCoverageIgnoreEnd

        $caps = [];
        if (\current_user_can('read')) {
            $caps[] = Capability::Read;
        }
        if (\current_user_can('edit_posts')) {
            $caps[] = Capability::Plan;
            $caps[] = Capability::EditSeo;
            $caps[] = Capability::ManageLinks;
        }
        if (\current_user_can('manage_options')) {
            // Site admin: full set.
            $caps = Capability::cases();
        }

        return self::applyFilter(self::dedupe($caps));
    }

    public static function current(?string $tool = null): ActorContext
    {
        $actorId = self::currentActorId();

        // The WPOS SEO tool surface (MCP / Abilities / REST / CLI) is agent-native:
        // a call arriving through it is an agent acting on the operator's behalf,
        // so provenance is recorded as KIND_AGENT — consistent with the engine's
        // own write provenance and the Application-Password authenticator. This
        // keeps actor attribution uniform across every write tool (previously
        // redirects recorded `human` while seo writes recorded `agent`).
        return new ActorContext(
            actorKind: Provenance::KIND_AGENT,
            actorId: $actorId,
            capabilities: self::defaultCapabilitiesForCurrentUser(),
            tool: $tool,
            runId: null,
            attributes: ['transport' => 'wp'],
        );
    }

    private static function currentActorId(): string
    {
        if (function_exists('get_current_user_id')) {
            $id = (int) \get_current_user_id();
            if ($id > 0) {
                return 'wp-user:' . $id;
            }
        }

        return 'anonymous';
    }

    /**
     * Dedupe a list of Capability enum cases (enums are singletons, so identity
     * dedupe via the backing value is exact).
     *
     * @param list<Capability> $caps
     *
     * @return list<Capability>
     */
    private static function dedupe(array $caps): array
    {
        $seen = [];
        $out = [];
        foreach ($caps as $cap) {
            if (!isset($seen[$cap->value])) {
                $seen[$cap->value] = true;
                $out[] = $cap;
            }
        }

        return $out;
    }

    /**
     * @param list<Capability> $caps
     *
     * @return list<Capability>
     */
    private static function applyFilter(array $caps): array
    {
        // apply_filters is always defined in a real-WP request; the no-WP
        // fallback is unreachable in an integration test.
        // @codeCoverageIgnoreStart
        if (!function_exists('apply_filters')) {
            return $caps;
        }
        // @codeCoverageIgnoreEnd
        $wire = array_map(static fn (Capability $c): string => $c->value, $caps);
        /** @var array<int, string> $filtered */
        $filtered = \apply_filters('wpos_seo_actor_capabilities', $wire);
        $out = [];
        foreach ((array) $filtered as $value) {
            if (is_string($value)) {
                $cap = Capability::tryFromWire($value);
                if ($cap !== null) {
                    $out[] = $cap;
                }
            }
        }

        return $out;
    }
}
