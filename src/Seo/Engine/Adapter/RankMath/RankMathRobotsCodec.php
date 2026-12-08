<?php

declare(strict_types=1);

namespace WposSeo\Adapter\RankMath;

defined('ABSPATH') || exit;

use WposSeo\Contracts\RobotsDirective;

/**
 * Down-encodes the canonical RobotsDirective to Rank Math's native encoding and
 * back (CONTRACT §7, Rank Math 1.0.272).
 *
 * Rank Math stores robots as a serialized PHP list under `rank_math_robots`,
 * e.g. ['index','nofollow','noarchive']. It separately stores
 * `rank_math_advanced_robots` as an associative array of the max-* directives:
 *   [ 'max-snippet' => -1, 'max-video-preview' => -1, 'max-image-preview' => 'large' ].
 *
 * Mapping rules:
 *  - index:  true  => 'index',  false => 'noindex',  null => omit (inherit)
 *  - follow: true  => 'follow', false => 'nofollow', null => omit (inherit)
 *  - advanced directives map 1:1 by token name (noarchive, nosnippet, …).
 *    Rank Math has no 'nositelinkssearchbox' token; it is the only lossy member.
 *  - max_snippet / max_video_preview / max_image_preview go into the separate
 *    advanced-robots array (null => omitted).
 *
 * encodeRobots() returns BOTH halves as a structured array so the adapter can
 * persist them into their two distinct meta keys without re-deriving anything.
 */
final class RankMathRobotsCodec
{
    public const META_ROBOTS = 'rank_math_robots';
    public const META_ADVANCED_ROBOTS = 'rank_math_advanced_robots';

    /**
     * The one advanced directive Rank Math cannot represent in its robots list.
     */
    public const UNSUPPORTED_ADVANCED = ['nositelinkssearchbox'];

    /**
     * Down-encode to Rank Math's native split representation.
     *
     * @return array{
     *     robots: list<string>,
     *     advanced_robots: array<string, int|string>,
     *     lossy: list<string>
     * }
     */
    public function encode(RobotsDirective $robots): array
    {
        $list = [];
        $lossy = [];

        if ($robots->index === true) {
            $list[] = 'index';
        } elseif ($robots->index === false) {
            $list[] = 'noindex';
        }

        if ($robots->follow === true) {
            $list[] = 'follow';
        } elseif ($robots->follow === false) {
            $list[] = 'nofollow';
        }

        foreach ($robots->advanced as $directive) {
            if (in_array($directive, self::UNSUPPORTED_ADVANCED, true)) {
                $lossy[] = $directive;
                continue;
            }
            $list[] = $directive;
        }

        $advanced = [];
        if ($robots->maxSnippet !== null) {
            $advanced['max-snippet'] = $robots->maxSnippet;
        }
        if ($robots->maxVideoPreview !== null) {
            $advanced['max-video-preview'] = $robots->maxVideoPreview;
        }
        if ($robots->maxImagePreview !== null) {
            $advanced['max-image-preview'] = $robots->maxImagePreview;
        }

        return [
            'robots' => array_values($list),
            'advanced_robots' => $advanced,
            'lossy' => array_values($lossy),
        ];
    }

    /**
     * Reconstruct a canonical RobotsDirective from Rank Math's two native meta
     * values (either may be null/missing).
     *
     * @param mixed $robotsList     value of rank_math_robots (list<string>|null)
     * @param mixed $advancedRobots value of rank_math_advanced_robots (array|null)
     */
    public function decode(mixed $robotsList, mixed $advancedRobots): RobotsDirective
    {
        $list = is_array($robotsList) ? array_values(array_map('strval', $robotsList)) : [];

        $index = null;
        if (in_array('noindex', $list, true)) {
            $index = false;
        } elseif (in_array('index', $list, true)) {
            $index = true;
        }

        $follow = null;
        if (in_array('nofollow', $list, true)) {
            $follow = false;
        } elseif (in_array('follow', $list, true)) {
            $follow = true;
        }

        $advanced = [];
        foreach ($list as $token) {
            if (in_array($token, RobotsDirective::ADVANCED, true)) {
                $advanced[] = $token;
            }
        }

        $adv = is_array($advancedRobots) ? $advancedRobots : [];
        $maxSnippet = isset($adv['max-snippet']) ? (int) $adv['max-snippet'] : null;
        $maxVideoPreview = isset($adv['max-video-preview']) ? (int) $adv['max-video-preview'] : null;
        $maxImagePreview = null;
        if (isset($adv['max-image-preview'])) {
            $candidate = (string) $adv['max-image-preview'];
            if (in_array($candidate, RobotsDirective::IMAGE_PREVIEWS, true)) {
                $maxImagePreview = $candidate;
            }
        }

        return new RobotsDirective(
            index: $index,
            follow: $follow,
            advanced: array_values(array_unique($advanced)),
            maxSnippet: $maxSnippet,
            maxImagePreview: $maxImagePreview,
            maxVideoPreview: $maxVideoPreview,
        );
    }
}
