<?php
/**
 * SEO for archive pages (PG-030) and the site-wide noindex rules (PG-031).
 *
 * Archive rows live in the same metadata table as posts, keyed by object type:
 *  - category, tag and custom taxonomy archives: object_type 'term', the term ID;
 *  - author archives: object_type 'user', the user ID;
 *  - post-type archives: object_type 'archive', {@see postTypeArchiveId()} of the
 *    post type name (the REST/MCP tools take `archive_post_type` and derive it).
 * update_seo_metadata could already store these rows; nothing rendered them.
 * On engine sites the rows are also kept in the SeoSideStore under the engine
 * subject URN (term/{id}, user/{id}, archive:post_type/{slug}); once the legacy
 * table is retired that is their only store ({@see metaFor()}).
 * Both head renderers (legacy {@see SeoFrontend} and {@see SeoEngineFrontend})
 * now print them through {@see emitHead()}, so the two stay identical.
 *
 * Defaults when a field is not stored: WordPress's own archive title, the term /
 * author / post-type description as meta description, the paged archive link as
 * canonical, the archive name as og:title, the archive canonical as og:url and the
 * site's default og:image.
 *
 * Noindex rules (`noindex_post_types`, `noindex_taxonomies`,
 * `noindex_author_archives`, `noindex_date_archives` in wpos_seo_settings) are
 * applied to WordPress's robots meta via the wp_robots filter. All default to off,
 * so a site that never set them renders exactly as before.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\SeoRepository;

final class ArchiveSeo
{
    /** Words kept from a term/author/post-type description used as meta description. */
    private const DESCRIPTION_WORDS = 30;

    /**
     * The object_id of a post-type archive row (object_type 'archive'). The table
     * keys rows by a number and a post type has none, so a stable hash of its name
     * stands in; never 0.
     */
    public static function postTypeArchiveId(string $postType): int
    {
        $id = (int) \sprintf('%u', \crc32('post_type_archive:' . $postType));

        return $id > 0 ? $id : 1;
    }

    /**
     * Hook the noindex rules into WordPress's robots meta. Called by whichever
     * head renderer is active (each yields to an incumbent SEO plugin first).
     */
    public static function registerRobotsRules(): void
    {
        // Before the legacy renderer's own wp_robots filter (99), which clears WP's
        // directives when a stored robots_directives value is printed instead.
        \add_filter('wp_robots', [self::class, 'filterWpRobots'], 98);
    }

    /** @param array<string, mixed> $robots */
    public static function filterWpRobots(array $robots): array
    {
        try {
            if (!self::ruleNoindex(SeoSettings::get(), self::requestShape())) {
                return $robots;
            }
        } catch (\Throwable $e) {
            return $robots;
        }

        return self::applyNoindex($robots);
    }

    /**
     * Add noindex to a wp_robots directive map, keeping follow unless nofollow is
     * already set, and dropping directives that only make sense when indexed.
     *
     * @param array<string, mixed> $robots
     * @return array<string, mixed>
     */
    public static function applyNoindex(array $robots): array
    {
        unset($robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview']);
        $robots['noindex'] = true;
        if (empty($robots['nofollow'])) {
            $robots['follow'] = true;
        }

        return $robots;
    }

    /**
     * Whether the site's rules noindex a request of this shape.
     *
     * @param array<string, mixed>                     $settings wpos_seo_settings merged over defaults
     * @param array{kind: string, subtype?: string, front?: bool} $shape    {@see requestShape()}
     */
    public static function ruleNoindex(array $settings, array $shape): bool
    {
        $kind = (string) ($shape['kind'] ?? '');
        $subtype = (string) ($shape['subtype'] ?? '');

        switch ($kind) {
            case 'singular':
            case 'post_type':
                // Never the home page: a post-type rule on "page" must not noindex
                // a static front page.
                return empty($shape['front'])
                    && $subtype !== ''
                    && \in_array($subtype, self::stringList($settings['noindex_post_types'] ?? []), true);
            case 'taxonomy':
                return $subtype !== ''
                    && \in_array($subtype, self::stringList($settings['noindex_taxonomies'] ?? []), true);
            case 'author':
                return !empty($settings['noindex_author_archives']);
            case 'date':
                return !empty($settings['noindex_date_archives']);
        }

        return false;
    }

    /**
     * What the current request shows, for the noindex rules.
     *
     * @return array{kind: string, subtype: string, front: bool}
     */
    public static function requestShape(): array
    {
        $front = \function_exists('is_front_page') && \is_front_page();
        if (\is_singular()) {
            return ['kind' => 'singular', 'subtype' => (string) \get_post_type((int) \get_queried_object_id()), 'front' => $front];
        }
        $ctx = self::current();
        if ($ctx !== null) {
            return ['kind' => $ctx['kind'], 'subtype' => $ctx['subtype'], 'front' => $front];
        }
        if (\function_exists('is_date') && \is_date()) {
            return ['kind' => 'date', 'subtype' => '', 'front' => $front];
        }

        return ['kind' => 'other', 'subtype' => '', 'front' => $front];
    }

    /**
     * The term, author or post-type archive the current request shows, or null
     * (singular, date archive, home, search, 404).
     *
     * @return array{object_type: string, object_id: int, kind: string, subtype: string, name: string, description: string}|null
     */
    public static function current(): ?array
    {
        if (!\function_exists('is_archive') || !\is_archive()) {
            return null;
        }
        $queried = \get_queried_object();

        if ((\is_category() || \is_tag() || \is_tax()) && $queried instanceof \WP_Term) {
            return self::context('term', (int) $queried->term_id, 'taxonomy', (string) $queried->taxonomy, (string) $queried->name, (string) $queried->description);
        }
        if (\is_author() && $queried instanceof \WP_User) {
            return self::context('user', (int) $queried->ID, 'author', '', (string) $queried->display_name, (string) \get_the_author_meta('description', (int) $queried->ID));
        }
        if (\is_post_type_archive()) {
            $type = $queried instanceof \WP_Post_Type ? $queried : null;
            if ($type === null) {
                $var = \get_query_var('post_type');
                $name = \is_array($var) ? (string) \reset($var) : (string) $var;
                $type = $name !== '' ? \get_post_type_object($name) : null;
            }
            if ($type instanceof \WP_Post_Type) {
                return self::context('archive', self::postTypeArchiveId($type->name), 'post_type', $type->name, (string) ($type->labels->name ?? $type->label), (string) $type->description);
            }
        }

        return null;
    }

    /** @return array{object_type: string, object_id: int, kind: string, subtype: string, name: string, description: string} */
    public static function context(string $objectType, int $objectId, string $kind, string $subtype, string $name, string $description): array
    {
        return [
            'object_type' => $objectType,
            'object_id' => $objectId,
            'kind' => $kind,
            'subtype' => $subtype,
            'name' => $name,
            'description' => $description,
        ];
    }

    /**
     * The engine subject URN of an archive row (term/{id}, user/{id} or
     * archive:post_type/{slug}); null when it cannot be named (a post-type
     * archive addressed only by its derived id, or an invalid id).
     */
    public static function subjectFor(string $objectType, int $objectId, string $postType = ''): ?string
    {
        $body = match ($objectType) {
            'term' => $objectId > 0 ? 'term/' . $objectId : null,
            'user' => $objectId > 0 ? 'user/' . $objectId : null,
            'archive' => $postType !== '' ? 'archive:post_type/' . $postType : null,
            default => null,
        };
        if ($body === null) {
            return null;
        }
        $urn = \WposSeo\Contracts\SubjectUrn::PREFIX . $body;

        return \WposSeo\Contracts\SubjectUrn::isValid($urn) ? $urn : null;
    }

    /**
     * The post type whose archive row has this derived id ('' when no registered
     * post type matches). Lets importer and backfill name legacy archive rows.
     */
    public static function postTypeForArchiveId(int $objectId): string
    {
        if (!\function_exists('get_post_types')) {
            return '';
        }
        foreach ((array) \get_post_types([], 'names') as $name) {
            if (self::postTypeArchiveId((string) $name) === $objectId) {
                return (string) $name;
            }
        }

        return '';
    }

    /**
     * The stored row for an archive context ([] when none). The legacy table is
     * read until it is retired; after that (and as a fallback when the legacy row
     * is missing on an engine site) the row comes from the SeoSideStore, where
     * engine sites mirror archive writes.
     *
     * @param array{object_type: string, object_id: int, subtype?: string} $ctx
     * @return array<string, mixed>
     */
    public static function metaFor(array $ctx): array
    {
        $type = (string) $ctx['object_type'];
        $id = (int) $ctx['object_id'];
        try {
            $engine = new SeoEngineProvider();
            if (!$engine->isLegacyRetired()) {
                $row = (new SeoRepository())->getMetadata($id, $type) ?: [];
                if ($row !== [] || !$engine->isEnabled()) {
                    return $row;
                }
            }
            $urn = self::subjectFor($type, $id, $type === 'archive' ? (string) ($ctx['subtype'] ?? '') : '');

            return $urn !== null ? (new SeoSideStore())->getArchive($urn) : [];
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] archive SEO read failed: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Resolve the head values for an archive: stored fields first, then defaults.
     * Pure, apart from the attachment lookup for og_image_id.
     *
     * @param array{name: string, description: string} $ctx
     * @param array<string, mixed>                       $meta     stored row ([] when none)
     * @param array<string, mixed>                       $settings wpos_seo_settings merged over defaults
     * @return array<string, mixed>
     */
    public static function resolve(array $ctx, array $meta, array $settings, string $archiveUrl, string $siteName, string $tagline): array
    {
        $title = self::str($meta['meta_title'] ?? '');
        $description = self::first([$meta['meta_description'] ?? '', self::trimDescription((string) ($ctx['description'] ?? ''))]);
        $canonical = self::first([$meta['canonical_url'] ?? '', $archiveUrl]);
        $name = self::first([$ctx['name'] ?? '', $siteName]);

        $ogTitle = self::first([$meta['og_title'] ?? '', $title, $name]);
        $ogDescription = self::first([$meta['og_description'] ?? '', $description, $tagline]);
        $ogImageId = (int) ($meta['og_image_id'] ?? 0);
        $ogImage = self::str($meta['og_image'] ?? '');
        if ($ogImage === '' && $ogImageId > 0) {
            $ogImage = OgImageMeta::urlForId($ogImageId);
        }
        if ($ogImage === '') {
            $ogImage = self::str($settings['default_og_image'] ?? '');
            $ogImageId = 0;
        }

        return [
            'title' => $title,
            'description' => $description,
            'canonical' => $canonical,
            'robots' => self::str($meta['robots_directives'] ?? ''),
            'og_title' => $ogTitle,
            'og_description' => $ogDescription,
            'og_url' => $canonical,
            'og_image' => $ogImage,
            'og_image_id' => $ogImageId,
            'twitter_card' => self::first([$settings['twitter_card_type'] ?? '', 'summary_large_image']),
            'twitter_title' => self::first([$meta['twitter_title'] ?? '', $ogTitle]),
            'twitter_description' => self::first([$meta['twitter_description'] ?? '', $ogDescription]),
            'twitter_image' => self::first([$meta['twitter_image'] ?? '', $ogImage]),
        ];
    }

    /**
     * The tags for resolved archive values (no <title>, no JSON-LD, no og:image
     * attachment properties). Honours enable_og / enable_twitter like the
     * singular renderers.
     *
     * @param array<string, mixed> $r        {@see resolve()}
     * @param array<string, mixed> $settings
     */
    public static function headHtml(array $r, array $settings, string $siteName, string $locale): string
    {
        $out = '';
        if ($r['description'] !== '') {
            $out .= '<meta name="description" content="' . \esc_attr($r['description']) . '" />' . "\n";
        }
        if ($r['canonical'] !== '') {
            $out .= '<link rel="canonical" href="' . \esc_url($r['canonical']) . '" />' . "\n";
        }
        if ($r['robots'] !== '') {
            $out .= '<meta name="robots" content="' . \esc_attr($r['robots']) . '" />' . "\n";
        }
        if (!empty($settings['enable_og'])) {
            $out .= '<meta property="og:title" content="' . \esc_attr($r['og_title']) . '" />' . "\n";
            if ($r['og_description'] !== '') {
                $out .= '<meta property="og:description" content="' . \esc_attr($r['og_description']) . '" />' . "\n";
            }
            $out .= '<meta property="og:url" content="' . \esc_url($r['og_url']) . '" />' . "\n";
            $out .= '<meta property="og:type" content="website" />' . "\n";
            $out .= '<meta property="og:site_name" content="' . \esc_attr($siteName) . '" />' . "\n";
            $out .= '<meta property="og:locale" content="' . \esc_attr($locale) . '" />' . "\n";
            if ($r['og_image'] !== '') {
                $out .= '<meta property="og:image" content="' . \esc_url($r['og_image']) . '" />' . "\n";
            }
        }
        if (!empty($settings['enable_twitter'])) {
            $out .= '<meta name="twitter:card" content="' . \esc_attr($r['twitter_card']) . '" />' . "\n";
            $out .= '<meta name="twitter:title" content="' . \esc_attr($r['twitter_title']) . '" />' . "\n";
            if ($r['twitter_description'] !== '') {
                $out .= '<meta name="twitter:description" content="' . \esc_attr($r['twitter_description']) . '" />' . "\n";
            }
            if ($r['twitter_image'] !== '') {
                $out .= '<meta name="twitter:image" content="' . \esc_url($r['twitter_image']) . '" />' . "\n";
            }
        }

        return $out;
    }

    /**
     * Print the archive head. $printTitle: the engine renderer prints its own
     * <title>; the legacy renderer sets it through pre_get_document_title instead.
     *
     * @param array<string, mixed>      $ctx  {@see current()}
     * @param array<string, mixed>|null $meta the stored row when the caller already read it
     */
    public static function emitHead(array $ctx, bool $printTitle, ?array $meta = null): void
    {
        $settings = SeoSettings::get();
        $siteName = (string) \get_bloginfo('name');
        $r = self::resolve($ctx, $meta ?? self::metaFor($ctx), $settings, (string) \get_pagenum_link(), $siteName, (string) \get_bloginfo('description'));

        if ($printTitle && $r['title'] !== '') {
            echo '<title>' . \esc_html($r['title']) . "</title>\n"; // phpcs:ignore
            \remove_action('wp_head', '_wp_render_title_tag', 1);
            \remove_action('wp_head', '_block_template_render_title_tag', 1);
        }
        if ($r['robots'] !== '') {
            // Exactly one robots meta: ours replaces WordPress's.
            \remove_action('wp_head', 'wp_robots', 1);
        }

        echo self::headHtml($r, $settings, $siteName, (string) \get_locale()); // phpcs:ignore -- escaped in headHtml
        if (!empty($settings['enable_og']) && $r['og_image'] !== '') {
            echo OgImageMeta::tags($r['og_image'], (int) $r['og_image_id']); // phpcs:ignore -- escaped in OgImageMeta
        }

        if (!empty($settings['enable_schema'])) {
            try {
                $jsonLd = (new SchemaGenerator())->getJsonLdForContext('CollectionPage', [
                    'url' => $r['canonical'],
                    'name' => $r['title'] !== '' ? $r['title'] : (string) \wp_get_document_title(),
                    'description' => $r['description'],
                ]);
                if ($jsonLd !== '') {
                    echo '<script type="application/ld+json">' . $jsonLd . "</script>\n"; // phpcs:ignore
                }
            } catch (\Throwable $e) {
                \error_log('[wpos-seo] archive JSON-LD failed: ' . $e->getMessage());
            }
        }
    }

    /** Plain-text description cut to DESCRIPTION_WORDS words. */
    public static function trimDescription(string $html): string
    {
        $text = \trim((string) \preg_replace('/\s+/u', ' ', \html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($text === '') {
            return '';
        }
        $words = \explode(' ', $text);
        if (\count($words) <= self::DESCRIPTION_WORDS) {
            return $text;
        }

        return \implode(' ', \array_slice($words, 0, self::DESCRIPTION_WORDS)) . '...';
    }

    /**
     * A settings value as a list of non-empty strings.
     *
     * @return list<string>
     */
    public static function stringList(mixed $value): array
    {
        if (!\is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $v) {
            if (\is_string($v) && $v !== '') {
                $out[] = $v;
            }
        }

        return $out;
    }

    private static function str(mixed $v): string
    {
        return \is_scalar($v) ? \trim((string) $v) : '';
    }

    /** @param list<mixed> $values */
    private static function first(array $values): string
    {
        foreach ($values as $v) {
            $v = self::str($v);
            if ($v !== '') {
                return $v;
            }
        }

        return '';
    }
}
