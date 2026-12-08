<?php

declare(strict_types=1);

namespace WposSeo\Adapter\RankMath;

defined('ABSPATH') || exit;

/**
 * Production RankMathEnvironment backed by the live Rank Math runtime + WP hooks.
 *
 * Detection reads the `RANK_MATH_VERSION` constant Rank Math defines on load.
 * Head suppression removes Rank Math's frontend head emitter and forces its
 * per-tag frontend filters to empty, so WPOS SEO (or M6) can own the <head>:
 *
 *   - remove_action('rank_math/head', …)             — stop the head block
 *   - add_filter('rank_math/frontend/robots', '__return_empty_array', PHP_INT_MAX)
 *   - add_filter('rank_math/frontend/title|description|canonical|…',
 *                '__return_empty_string', PHP_INT_MAX)
 *
 * Rank Math registers its head output from `RankMath\Frontend\Frontend`; the
 * exact callback/priority is resolved defensively (the action is removed by
 * tag, and the filters short-circuit any remaining output), mirroring the Yoast
 * `call_wpseo_head` removal pattern in CONTRACT §7.
 *
 * @codeCoverageIgnore Runs only inside WordPress with Rank Math active.
 */
final class WpRankMathEnvironment implements RankMathEnvironment
{
    private bool $suppressed = false;

    public function isActive(): bool
    {
        return defined('RANK_MATH_VERSION') || class_exists('RankMath\\RankMath', false);
    }

    public function version(): ?string
    {
        if (defined('RANK_MATH_VERSION')) {
            /** @var string $v */
            $v = constant('RANK_MATH_VERSION');

            return (string) $v;
        }

        return null;
    }

    public function suppressHead(): void
    {
        if ($this->suppressed) {
            return;
        }

        // Stop Rank Math's head block from running. Rank Math hangs its output on
        // the `rank_math/head` action and (re)emits via wp_head; removing the
        // action plus zeroing the frontend filters neutralises both paths.
        \remove_all_actions('rank_math/head');

        // Short-circuit the per-tag frontend filters so any straggling emitter
        // produces nothing.
        \add_filter('rank_math/frontend/robots', '__return_empty_array', PHP_INT_MAX);
        \add_filter('rank_math/frontend/advanced_robots', '__return_empty_array', PHP_INT_MAX);
        foreach (['title', 'description', 'canonical', 'breadcrumb/settings'] as $tag) {
            \add_filter('rank_math/frontend/' . $tag, '__return_empty_string', PHP_INT_MAX);
        }
        // Suppress Rank Math's JSON-LD / OpenGraph emission on the head.
        \add_filter('rank_math/json_ld', '__return_empty_array', PHP_INT_MAX);
        \add_filter('rank_math/opengraph/facebook', '__return_false', PHP_INT_MAX);
        \add_filter('rank_math/opengraph/twitter', '__return_false', PHP_INT_MAX);

        $this->suppressed = true;
    }

    public function headSuppressed(): bool
    {
        return $this->suppressed;
    }
}
