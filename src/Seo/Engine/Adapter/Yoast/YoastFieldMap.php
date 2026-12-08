<?php

declare(strict_types=1);

namespace WposSeo\Adapter\Yoast;

defined('ABSPATH') || exit;

use WposSeo\Contracts\FieldId;

/**
 * The canonical-FieldId ⇄ Yoast `_yoast_wpseo_*` post-meta-key map
 * (CONTRACT §7; verified against Yoast 27.9 `inc/class-wpseo-meta.php`).
 *
 * Only the "simple" scalar fields are mapped here. `robots` is encoded across
 * three keys (`meta-robots-noindex` tri-state int, `meta-robots-nofollow`,
 * `meta-robots-adv` CSV) and is handled by {@see YoastRobotsCodec}. Fields
 * that have NO per-post Yoast key (twitter_card_type, noindex_rss, eeat_*,
 * additional_keyphrases, schema_type_options, change_freq) are NOT in this map
 * and are reported as lossy.
 */
final class YoastFieldMap
{
    /** Yoast per-post meta prefix (WPSEO_Meta::$meta_prefix). */
    public const PREFIX = '_yoast_wpseo_';

    public const KEY_ROBOTS_NOINDEX = self::PREFIX . 'meta-robots-noindex';
    public const KEY_ROBOTS_NOFOLLOW = self::PREFIX . 'meta-robots-nofollow';
    public const KEY_ROBOTS_ADV = self::PREFIX . 'meta-robots-adv';

    /** Global Yoast options carrying fields with no per-post key. */
    public const OPTION_TITLES = 'wpseo_titles';
    public const OPTION_SOCIAL = 'wpseo_social';

    /**
     * field_id (wire) => Yoast meta-key suffix (without the prefix). The full
     * meta key is self::PREFIX . suffix.
     *
     * @var array<string, string>
     */
    private const SUFFIX_MAP = [
        'title' => 'title',
        'description' => 'metadesc',
        'focus_keyphrase' => 'focuskw',
        'canonical' => 'canonical',
        'og_title' => 'opengraph-title',
        'og_description' => 'opengraph-description',
        'og_image' => 'opengraph-image',
        'twitter_title' => 'twitter-title',
        'twitter_description' => 'twitter-description',
        'twitter_image' => 'twitter-image',
        'breadcrumb_title' => 'bctitle',
        'schema_type' => 'schema_page_type',
        'priority' => 'sitemap-prio',
    ];

    /**
     * The canonical fields Yoast cannot represent with a per-post key (verified
     * against the cross-check refutations): twitter card type & noindex_rss are
     * GLOBAL options; eeat_* / additional_keyphrases are Premium/derived;
     * schema_type_options & change_freq have no clean per-post home.
     *
     * @var list<string>
     */
    private const LOSSY = [
        'additional_keyphrases',
        'twitter_card_type',
        'schema_type_options',
        'change_freq',
        'noindex_rss',
        'eeat_author',
        'eeat_updated',
    ];

    /**
     * The full per-post meta key for a directly-mapped scalar field, or null
     * when the field has no single per-post meta key (robots, lossy fields).
     */
    public static function metaKeyFor(FieldId $field): ?string
    {
        $suffix = self::SUFFIX_MAP[$field->value] ?? null;

        return $suffix === null ? null : self::PREFIX . $suffix;
    }

    /**
     * Whether the field is a directly-mapped scalar (single meta key).
     */
    public static function isDirectScalar(FieldId $field): bool
    {
        return isset(self::SUFFIX_MAP[$field->value]);
    }

    /**
     * Whether Yoast loses information for this canonical field.
     */
    public static function isLossy(FieldId $field): bool
    {
        return in_array($field->value, self::LOSSY, true);
    }

    /**
     * The full set of canonical fields Yoast cannot store losslessly.
     *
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
