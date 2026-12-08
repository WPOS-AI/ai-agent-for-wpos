<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Aioseo;

defined('ABSPATH') || exit;

use WposSeo\Contracts\RobotsDirective;

/**
 * Down-encodes a canonical {@see RobotsDirective} into AIOSEO's native
 * per-post robots column shape (CONTRACT §7, AIOSEO 4.9.9).
 *
 * AIOSEO stores robots as a set of boolean-ish integer columns on
 * `{prefix}aioseo_posts` plus a GATE column `robots_default`:
 *
 *   robots_default = 1  ⇒ INHERIT site defaults (the per-post columns are
 *                         ignored, even if set). This is the NOT-NULL default.
 *   robots_default = 0  ⇒ APPLY the per-post columns below.
 *
 * Therefore: to apply ANY per-post robots directive the adapter MUST set
 * `robots_default = 0`. A bare write to `robots_noindex` with
 * `robots_default = 1` is a silent no-op on the render path.
 *
 * Per-post columns (all `0|1` except the preview/snippet sizing columns):
 *   robots_noindex, robots_nofollow, robots_noarchive, robots_nosnippet,
 *   robots_noimageindex, robots_notranslate, robots_noodp,
 *   robots_max_snippet (int), robots_max_videopreview (int),
 *   robots_max_imagepreview (enum string: none|standard|large).
 *
 * Mapping from the canonical superset:
 *   index  : true  → robots_noindex = 0
 *            false → robots_noindex = 1
 *            null  → leave site default (we still must un-gate to apply the
 *                    rest, but we leave robots_noindex = 0 = "indexable")
 *   follow : symmetric on robots_nofollow.
 *   advanced[] subset → the matching robots_* boolean column.
 *   max_snippet / max_image_preview / max_video_preview → the sizing columns.
 *
 * `nositelinkssearchbox` has no AIOSEO per-post column — it is reported as a
 * lossy field by {@see AioseoFieldMap}/{@see AioseoAdapter}, not here.
 */
final class AioseoRobotsEncoder
{
    public const GATE_INHERIT = 1;
    public const GATE_APPLY = 0;

    /**
     * Encode to the native AIOSEO column map. ALWAYS includes
     * `robots_default => 0` so the per-post directive actually applies.
     *
     * @return array<string, int|string|null>
     */
    public function encode(RobotsDirective $robots): array
    {
        $columns = [
            // Un-gate: per-post robots only apply when robots_default = 0.
            'robots_default' => self::GATE_APPLY,
            // index/follow: null (inherit) collapses to the "allow" column value
            // since AIOSEO has no per-column tri-state; the gate stays applied so
            // any explicit advanced/sizing directive in the same write takes effect.
            'robots_noindex' => $robots->index === false ? 1 : 0,
            'robots_nofollow' => $robots->follow === false ? 1 : 0,
            'robots_noarchive' => in_array('noarchive', $robots->advanced, true) ? 1 : 0,
            'robots_nosnippet' => in_array('nosnippet', $robots->advanced, true) ? 1 : 0,
            'robots_noimageindex' => in_array('noimageindex', $robots->advanced, true) ? 1 : 0,
            'robots_notranslate' => in_array('notranslate', $robots->advanced, true) ? 1 : 0,
            'robots_noodp' => in_array('noodp', $robots->advanced, true) ? 1 : 0,
        ];

        if ($robots->maxSnippet !== null) {
            $columns['robots_max_snippet'] = $robots->maxSnippet;
        }
        if ($robots->maxVideoPreview !== null) {
            $columns['robots_max_videopreview'] = $robots->maxVideoPreview;
        }
        if ($robots->maxImagePreview !== null) {
            $columns['robots_max_imagepreview'] = $robots->maxImagePreview;
        }

        return $columns;
    }

    /**
     * Re-decode AIOSEO native robots columns back into a canonical directive.
     * When `robots_default` is 1 (inherit), there is no per-post directive and
     * this returns null so the field reads as "unset / inheriting".
     *
     * @param array<string, mixed> $columns raw aioseo_posts columns
     */
    public function decode(array $columns): ?RobotsDirective
    {
        $gate = $columns['robots_default'] ?? self::GATE_INHERIT;
        if ((int) $gate === self::GATE_INHERIT) {
            return null;
        }

        $advanced = [];
        foreach (
            [
                'robots_noarchive' => 'noarchive',
                'robots_nosnippet' => 'nosnippet',
                'robots_noimageindex' => 'noimageindex',
                'robots_notranslate' => 'notranslate',
                'robots_noodp' => 'noodp',
            ] as $column => $directive
        ) {
            if (!empty($columns[$column])) {
                $advanced[] = $directive;
            }
        }

        $imagePreview = $columns['robots_max_imagepreview'] ?? null;
        if ($imagePreview !== null && !in_array($imagePreview, RobotsDirective::IMAGE_PREVIEWS, true)) {
            $imagePreview = null;
        }

        return new RobotsDirective(
            index: empty($columns['robots_noindex']),
            follow: empty($columns['robots_nofollow']),
            advanced: $advanced,
            maxSnippet: isset($columns['robots_max_snippet']) ? (int) $columns['robots_max_snippet'] : null,
            maxImagePreview: $imagePreview !== null ? (string) $imagePreview : null,
            maxVideoPreview: isset($columns['robots_max_videopreview']) ? (int) $columns['robots_max_videopreview'] : null,
        );
    }
}
