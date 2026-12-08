<?php

declare(strict_types=1);

namespace WposSeo\Adapter\RankMath;

defined('ABSPATH') || exit;

use WposSeo\Contracts\FieldId;

/**
 * The canonical FieldId => Rank Math post-meta-key mapping (Rank Math 1.0.272).
 *
 * Only the "simple scalar/string" fields live here. Fields with special
 * encoding are handled out-of-band by the adapter and are intentionally absent
 * from SIMPLE:
 *   - robots                -> rank_math_robots + rank_math_advanced_robots
 *                              (RankMathRobotsCodec)
 *   - focus_keyphrase       -> rank_math_focus_keyword (CSV, 1st = primary)
 *   - additional_keyphrases -> rank_math_focus_keyword (CSV, entries 2..n)
 *   - schema_type/options   -> rank_math_rich_snippet + rank_math_schema_*
 *                              (update_metadata_by_mid)
 *
 * Fields Rank Math has no per-post key for are listed in LOSSY and reported via
 * AdapterCaps::lossyFields: noindex_rss (a feed-wide global, no per-post key),
 * priority + change_freq (Rank Math derives sitemap priority/frequency globally,
 * not per post), and the EEAT fields (no native per-post storage in 1.0.272).
 */
final class RankMathFieldMap
{
    public const META_FOCUS_KEYWORD = 'rank_math_focus_keyword';
    public const META_RICH_SNIPPET = 'rank_math_rich_snippet';
    public const META_SCHEMA_PREFIX = 'rank_math_schema_';

    /**
     * Simple string/scalar fields stored 1:1 in a single meta key.
     *
     * @var array<string, string> FieldId->value => meta key
     */
    public const SIMPLE = [
        'title' => 'rank_math_title',
        'description' => 'rank_math_description',
        'canonical' => 'rank_math_canonical_url',
        'og_title' => 'rank_math_facebook_title',
        'og_description' => 'rank_math_facebook_description',
        'og_image' => 'rank_math_facebook_image',
        'twitter_title' => 'rank_math_twitter_title',
        'twitter_description' => 'rank_math_twitter_description',
        'twitter_image' => 'rank_math_twitter_image',
        'twitter_card_type' => 'rank_math_twitter_card_type',
        'breadcrumb_title' => 'rank_math_breadcrumb_title',
    ];

    /**
     * Canonical fields Rank Math 1.0.272 cannot store losslessly per post.
     *
     * @var list<string> FieldId->value
     */
    public const LOSSY = [
        'noindex_rss',
        'priority',
        'change_freq',
        'eeat_author',
        'eeat_updated',
    ];

    public static function metaKeyFor(FieldId $field): ?string
    {
        return self::SIMPLE[$field->value] ?? null;
    }

    public static function isSimple(FieldId $field): bool
    {
        return isset(self::SIMPLE[$field->value]);
    }

    public static function isLossy(FieldId $field): bool
    {
        return in_array($field->value, self::LOSSY, true);
    }

    /**
     * @return list<FieldId>
     */
    public static function lossyFields(): array
    {
        $out = [];
        foreach (self::LOSSY as $wire) {
            $field = FieldId::tryFromWire($wire);
            if ($field !== null) {
                $out[] = $field;
            }
        }

        return $out;
    }
}
