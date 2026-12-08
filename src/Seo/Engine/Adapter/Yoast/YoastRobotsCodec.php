<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Yoast;

defined('ABSPATH') || exit;

use WposSeo\Contracts\RobotsDirective;

/**
 * Down-encodes a canonical {@see RobotsDirective} to Yoast's three-key native
 * encoding and decodes the three keys back (CONTRACT §7; SPEC §2.4.4/2.4.5,
 * verified against Yoast 27.9).
 *
 * Native encoding:
 *  - `_yoast_wpseo_meta-robots-noindex`  tri-state int: 0=inherit, 1=noindex,
 *    2=explicit index. **0 equals the Yoast default ⇒ the meta row is DELETED**
 *    (so `index: null` deletes the row).
 *  - `_yoast_wpseo_meta-robots-nofollow` int: 0=follow (default ⇒ deleted),
 *    1=nofollow. `follow: null` deletes the row.
 *  - `_yoast_wpseo_meta-robots-adv` single CSV holding the advanced directives
 *    AND the colon-token forms of max_snippet / max_image_preview /
 *    max_video_preview, e.g. `noarchive,max-image-preview:large,max-snippet:100`.
 *    Empty ⇒ row deleted. There is NO dedicated per-directive meta key.
 *
 * The encode result is a structured array of per-key intents the adapter
 * fans out to update/delete-post-meta; this keeps the codec pure (no WP).
 */
final class YoastRobotsCodec
{
    public const NOINDEX_INHERIT = 0;
    public const NOINDEX_NOINDEX = 1;
    public const NOINDEX_INDEX = 2;

    public const NOFOLLOW_FOLLOW = 0;
    public const NOFOLLOW_NOFOLLOW = 1;

    /**
     * The per-key write plan for a directive. Each value is either:
     *  - ['op' => 'set', 'value' => mixed] — update_post_meta, or
     *  - ['op' => 'delete']                — delete_post_meta (== Yoast default).
     *
     * @return array{
     *     noindex: array{op: 'set', value: int}|array{op: 'delete'},
     *     nofollow: array{op: 'set', value: int}|array{op: 'delete'},
     *     adv: array{op: 'set', value: string}|array{op: 'delete'}
     * }
     */
    public static function encode(RobotsDirective $robots): array
    {
        return [
            'noindex' => self::encodeNoindex($robots->index),
            'nofollow' => self::encodeNofollow($robots->follow),
            'adv' => self::encodeAdvanced($robots),
        ];
    }

    /**
     * @return array{op: 'set', value: int}|array{op: 'delete'}
     */
    private static function encodeNoindex(?bool $index): array
    {
        // null = inherit = default = delete the row.
        if ($index === null) {
            return ['op' => 'delete'];
        }

        return ['op' => 'set', 'value' => $index ? self::NOINDEX_INDEX : self::NOINDEX_NOINDEX];
    }

    /**
     * @return array{op: 'set', value: int}|array{op: 'delete'}
     */
    private static function encodeNofollow(?bool $follow): array
    {
        // null = inherit, OR follow=true (==0==default) ⇒ delete the row.
        if ($follow === null || $follow === true) {
            return ['op' => 'delete'];
        }

        return ['op' => 'set', 'value' => self::NOFOLLOW_NOFOLLOW];
    }

    /**
     * @return array{op: 'set', value: string}|array{op: 'delete'}
     */
    private static function encodeAdvanced(RobotsDirective $robots): array
    {
        $tokens = [];
        foreach ($robots->advanced as $directive) {
            $tokens[] = $directive;
        }
        if ($robots->maxSnippet !== null) {
            $tokens[] = 'max-snippet:' . $robots->maxSnippet;
        }
        if ($robots->maxImagePreview !== null) {
            $tokens[] = 'max-image-preview:' . $robots->maxImagePreview;
        }
        if ($robots->maxVideoPreview !== null) {
            $tokens[] = 'max-video-preview:' . $robots->maxVideoPreview;
        }

        if ($tokens === []) {
            return ['op' => 'delete'];
        }

        return ['op' => 'set', 'value' => implode(',', $tokens)];
    }

    /**
     * Decode the three raw native meta values back into a canonical directive.
     * Absent rows are passed as null/'' and decode to inherit (null).
     *
     * @param int|string|null $noindexRaw  raw meta-robots-noindex value ('' absent)
     * @param int|string|null $nofollowRaw raw meta-robots-nofollow value ('' absent)
     * @param string|null     $advRaw      raw meta-robots-adv CSV ('' absent)
     */
    public static function decode(
        int|string|null $noindexRaw,
        int|string|null $nofollowRaw,
        ?string $advRaw,
    ): RobotsDirective {
        $index = self::decodeNoindex($noindexRaw);
        $follow = self::decodeNofollow($nofollowRaw);

        $advanced = [];
        $maxSnippet = null;
        $maxImagePreview = null;
        $maxVideoPreview = null;

        if ($advRaw !== null && $advRaw !== '') {
            foreach (explode(',', $advRaw) as $token) {
                $token = trim($token);
                if ($token === '') {
                    continue;
                }
                if (str_starts_with($token, 'max-snippet:')) {
                    $maxSnippet = (int) substr($token, strlen('max-snippet:'));
                } elseif (str_starts_with($token, 'max-image-preview:')) {
                    $maxImagePreview = substr($token, strlen('max-image-preview:'));
                } elseif (str_starts_with($token, 'max-video-preview:')) {
                    $maxVideoPreview = (int) substr($token, strlen('max-video-preview:'));
                } elseif (in_array($token, RobotsDirective::ADVANCED, true)) {
                    $advanced[] = $token;
                }
            }
        }

        return new RobotsDirective(
            index: $index,
            follow: $follow,
            advanced: $advanced,
            maxSnippet: $maxSnippet,
            maxImagePreview: $maxImagePreview,
            maxVideoPreview: $maxVideoPreview,
        );
    }

    private static function decodeNoindex(int|string|null $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $value = (int) $raw;

        return match ($value) {
            self::NOINDEX_NOINDEX => false,
            self::NOINDEX_INDEX => true,
            default => null,
        };
    }

    private static function decodeNofollow(int|string|null $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        return ((int) $raw) === self::NOFOLLOW_NOFOLLOW ? false : true;
    }
}
