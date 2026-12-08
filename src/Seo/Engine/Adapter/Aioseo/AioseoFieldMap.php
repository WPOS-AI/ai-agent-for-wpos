<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Aioseo;

defined('ABSPATH') || exit;

use WposSeo\Contracts\FieldId;

/**
 * Translation table between canonical {@see FieldId}s and AIOSEO's
 * `{prefix}aioseo_posts` columns (CONTRACT §7, AIOSEO 4.9.9).
 *
 * Notable AIOSEO-specific facts encoded here:
 *  - og_image maps to `og_image_url` (NOT `og_image`).
 *  - twitter_card_type maps to `twitter_card`; AIOSEO additionally has
 *    `twitter_use_og` which, when truthy, makes the Twitter card mirror the
 *    OpenGraph card and IGNORE `twitter_card` / per-field twitter columns. So
 *    writing any twitter field MUST also set `twitter_use_og = 0`.
 *  - focus_keyphrase / additional_keyphrases live inside the single JSON
 *    `keyphrases` column ({ focus: {...}, additional: [...] }), not their own
 *    columns — handled specially in {@see AioseoAdapter}, not via SIMPLE_COLUMNS.
 *  - robots maps to many columns + the `robots_default` gate — handled by
 *    {@see AioseoRobotsEncoder}.
 *  - breadcrumb_title has NO column in aioseo_posts ⇒ LOSSY (cannot persist).
 *  - twitter_card_type is partially lossy: AIOSEO supports only
 *    'summary' | 'summary_large_image'; other canonical card types down-encode.
 */
final class AioseoFieldMap
{
    /**
     * Canonical field => single aioseo_posts column, for the straightforward
     * 1:1 string fields. Fields needing custom logic (robots, keyphrases,
     * twitter card) are intentionally absent.
     *
     * @var array<string, string> field_id wire value => column name
     */
    public const SIMPLE_COLUMNS = [
        'title' => 'title',
        'description' => 'description',
        'canonical' => 'canonical_url',
        'og_title' => 'og_title',
        'og_description' => 'og_description',
        'og_image' => 'og_image_url',
        'twitter_title' => 'twitter_title',
        'twitter_description' => 'twitter_description',
        'twitter_image' => 'twitter_image_url',
    ];

    public const TWITTER_CARD_COLUMN = 'twitter_card';
    public const TWITTER_USE_OG_COLUMN = 'twitter_use_og';
    public const KEYPHRASES_COLUMN = 'keyphrases';

    /** AIOSEO-supported twitter card values. */
    public const TWITTER_CARD_SUMMARY = 'summary';
    public const TWITTER_CARD_LARGE = 'summary_large_image';

    /** @var list<string> */
    public const TWITTER_CARD_VALUES = [self::TWITTER_CARD_SUMMARY, self::TWITTER_CARD_LARGE];

    /**
     * Fields AIOSEO cannot represent losslessly per-post.
     *
     *  - breadcrumb_title: no column at all.
     *  - schema_type / schema_type_options / eeat_author / eeat_updated:
     *    refused by the free ability (can_schema = false); listed lossy so the
     *    write surfaces a warning rather than silently dropping.
     *  - noindex_rss: no per-post column (global option only).
     *
     * @return list<FieldId>
     */
    public static function lossyFields(): array
    {
        return [
            FieldId::BreadcrumbTitle,
            FieldId::SchemaType,
            FieldId::SchemaTypeOptions,
            FieldId::EeatAuthor,
            FieldId::EeatUpdated,
            FieldId::NoindexRss,
        ];
    }

    /**
     * Down-encode a canonical twitter_card_type to an AIOSEO-supported value.
     * Anything that is not exactly 'summary' collapses to 'summary_large_image'
     * (AIOSEO's richer default); returns null for an empty value.
     */
    public static function encodeTwitterCard(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $value = (string) $value;

        return $value === self::TWITTER_CARD_SUMMARY
            ? self::TWITTER_CARD_SUMMARY
            : self::TWITTER_CARD_LARGE;
    }
}
