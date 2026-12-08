<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Closed enum of the 21 canonical SEO fields (CONTRACT §3).
 *
 * Implementations MUST NOT invent FieldIds without a spec revision. The backing
 * string is the wire `field_id` value (snake_case) and the value stored in the
 * `field_id` column of `wpos_seo_facts` / `wpos_seo_state`.
 */
enum FieldId: string
{
    case Title = 'title';
    case Description = 'description';
    case FocusKeyphrase = 'focus_keyphrase';
    case AdditionalKeyphrases = 'additional_keyphrases';
    case Canonical = 'canonical';
    case Robots = 'robots';
    case OgTitle = 'og_title';
    case OgDescription = 'og_description';
    case OgImage = 'og_image';
    case TwitterTitle = 'twitter_title';
    case TwitterDescription = 'twitter_description';
    case TwitterImage = 'twitter_image';
    case TwitterCardType = 'twitter_card_type';
    case SchemaType = 'schema_type';
    case SchemaTypeOptions = 'schema_type_options';
    case BreadcrumbTitle = 'breadcrumb_title';
    case Priority = 'priority';
    case ChangeFreq = 'change_freq';
    case NoindexRss = 'noindex_rss';
    case EeatAuthor = 'eeat_author';
    case EeatUpdated = 'eeat_updated';

    /**
     * Post-content body edits (link.apply / content.optimize). NOT one of the
     * 21 canonical SEO meta fields of CONTRACT §3 — an WPOS SEO-layer addition
     * (integration v0.2) so content rewrites are journalled and reversible
     * through the same fact/rollback machinery as meta fields, rather than
     * overloading SchemaTypeOptions. Excluded from the canonical SEO field set
     * by {@see seoFields()} so renderer/score/diff over meta is unaffected.
     */
    case Content = 'content';

    /**
     * Parse a wire string into a FieldId, returning null when unknown rather
     * than throwing — callers translate null into a `FIELD_INVALID` AgentError.
     */
    public static function tryFromWire(string $value): ?self
    {
        return self::tryFrom($value);
    }

    /**
     * @return list<string> all canonical field ids in wire form
     */
    public static function allWire(): array
    {
        return array_map(static fn (self $f): string => $f->value, self::cases());
    }

    /**
     * The canonical SEO meta fields (CONTRACT §3) — i.e. every case EXCEPT
     * {@see self::Content}, which is an integration-layer body-edit field. Use
     * this where iteration must cover only SEO meta (adapter field maps, seo.get
     * projection, render/score over meta).
     *
     * @return list<self>
     */
    public static function seoFields(): array
    {
        return array_values(array_filter(
            self::cases(),
            static fn (self $f): bool => $f !== self::Content,
        ));
    }

    /**
     * @return list<string> canonical SEO meta field ids in wire form (excludes content)
     */
    public static function seoWire(): array
    {
        return array_map(static fn (self $f): string => $f->value, self::seoFields());
    }
}
