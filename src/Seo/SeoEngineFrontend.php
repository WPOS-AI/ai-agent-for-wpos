<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WposSeo\Contracts\SubjectUrn;

/**
 * Phase 3 of the WPOS SEO migration: render the site `<head>` from the engine's
 * frozen render (`wp_wpos_seo_render`) instead of the legacy {@see SeoFrontend}.
 *
 * This is the plugin-side equivalent of WposSeo\Plugin::onWpHead — we do NOT
 * boot the engine's own WordPress surface (see SeoEngineProvider), so the wp_head
 * emission is wired here, behind the `wpos_seo_engine` flag. Registered by
 * Core\Plugin::initSeoEngine ONLY when the flag is 'wpos_seo'; in that case the
 * legacy SeoFrontend is NOT registered, so the page carries exactly one tag set
 * (no duplicates).
 *
 * Standalone sites: WPOS SEO owns the head. With an incumbent (Yoast / Rank Math /
 * AIOSEO) active it YIELDS (see {@see Incumbent}); it no longer takes the head over.
 * The frozen render is produced on every engine apply (import + live edits), so a
 * migrated subject always has one to emit.
 */
final class SeoEngineFrontend
{
    public function __construct(
        private readonly SeoEngineProvider $engine = new SeoEngineProvider(),
    ) {
    }

    public function register(): void
    {
        // Yield to an incumbent (Yoast / Rank Math / AIOSEO): it owns the <head>.
        // (Replaces the old "take over the incumbent's head" policy; writes still
        // flow to the incumbent through the engine adapter.)
        if (Incumbent::detect() !== null) {
            return;
        }

        // Drop WordPress' own canonical emitter (priority 10) so WPOS SEO's
        // canonical is the single source (mirrors the legacy SeoFrontend).
        // wp_robots (priority 1) is suppressed conditionally in onWpHead() —
        // only when our render actually carries a robots tag — so a default
        // (index,follow) subject keeps WP's useful max-image-preview:large.
        \remove_action('wp_head', 'rel_canonical');

        // PG-031: noindex rules by post type / taxonomy / author / date.
        ArchiveSeo::registerRobotsRules();

        // Emit at priority 0 — before WP core's title-tag (priority 1) so we can
        // suppress it and keep exactly one <title>.
        \add_action('wp_head', [$this, 'onWpHead'], 0);
    }

    public function onWpHead(): void
    {
        // Defensive: an incumbent that loaded after register() ran still owns the head.
        // We emit nothing and never suppress it (no takeover) — see register().
        if (Incumbent::detect() !== null) {
            return;
        }

        $subject = $this->currentSubject();
        if ($subject === null) {
            // Non-singular page (front page, archive, search, 404). The engine
            // models per-post subjects only, but legacy SeoFrontend derived a
            // canonical + website OG for these — and register() removed WP's
            // rel_canonical (which only ever fired on singular anyway) — so
            // without this they lose their canonical entirely under wpos_seo.
            $this->renderNonSingular();
            return;
        }

        try {
            $head = $this->engine->container()->renderStore()->get($subject);
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] engine render read failed: ' . $e->getMessage());
            return;
        }
        if ($head === null) {
            // No frozen render — an un-migrated singular page (no explicit SEO).
            // The legacy SeoFrontend DERIVED a canonical + description + OG +
            // JSON-LD for EVERY singular page, and register() has already removed
            // WP's rel_canonical — so if we emit nothing the page LOSES its
            // canonical/description/OG/schema after the flip (found on demo-trw's
            // Woo system pages). Derive the same tags from the post here. We do
            // NOT suppress WP's <title>, so WP renders the default title.
            $post = \get_post((int) \get_queried_object_id());
            if ($post instanceof \WP_Post) {
                $meta = $this->metaFor($post);
                // <title>: a stored meta_title wins (covers a legacy row whose
                // frozen render is missing — a failed/stale mirror), else the
                // legacy template. Legacy templated EVERY singular page even with no
                // SEO row (the majority case on a fresh install); without this WP's
                // theme default renders and the canary can't catch it (head-null
                // posts aren't in wp_wpos_seo_render). (Battalion HIGH + fresh-install.)
                $title = $this->firstNonEmpty([$meta['meta_title'] ?? '', $this->deriveTitle($post)]);
                if ($title !== '') {
                    echo '<title>' . \esc_html($title) . "</title>\n"; // phpcs:ignore
                    if (\function_exists('remove_action')) {
                        \remove_action('wp_head', '_wp_render_title_tag', 1);
                        \remove_action('wp_head', '_block_template_render_title_tag', 1);
                    }
                }
                // Robots from a stored directive (legacy outputRobots), suppressing
                // WP's wp_robots so there is exactly one robots meta.
                if (!empty($meta['robots_directives'])) {
                    echo '<meta name="robots" content="' . \esc_attr((string) $meta['robots_directives']) . '" />' . "\n"; // phpcs:ignore
                    if (\function_exists('remove_action')) {
                        \remove_action('wp_head', 'wp_robots', 1);
                    }
                }
                // canonical + description + og:title/description + structural OG +
                // twitter — all via emitDerivedTags (render='' → every fallback fires).
                $this->emitDerivedTags($post, '');
                $this->emitLegacyJsonLd($post, '');
            }
            return;
        }

        // Our head carries a <title> → suppress WP core's title-tag (classic theme
        // _wp_render_title_tag + block theme _block_template_render_title_tag, both
        // at wp_head:1; we run at 0 so neither has fired).
        if (\function_exists('remove_action') && str_contains($head->renderHtml, '<title')) {
            \remove_action('wp_head', '_wp_render_title_tag', 1);
            \remove_action('wp_head', '_block_template_render_title_tag', 1);
        }

        // When our head carries a robots directive, suppress WP core's wp_robots
        // (hooked at wp_head PRIORITY 1) so the page has exactly one robots meta.
        if (str_contains($head->renderHtml, 'name="robots"')) {
            \remove_action('wp_head', 'wp_robots', 1);
        }

        // Sentinel-fenced HTML is pre-escaped by the engine renderer; emit verbatim.
        echo "\n" . $head->renderHtml . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput

        // Only emit the standalone JSON-LD block when it is not already fenced in
        // the render HTML, else the page carries duplicate JSON-LD.
        if ($head->jsonLd !== null && $head->jsonLd !== '' && !str_contains($head->renderHtml, 'application/ld+json')) {
            echo '<script type="application/ld+json">' . $head->jsonLd . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
        }

        // Fill the derived / contextual tags the engine's field model does not
        // cover, so the migrated head matches the legacy SeoFrontend losslessly:
        //  - structural OpenGraph (og:url/type/site_name/locale + article:*)
        //  - og:image fallback (post thumbnail / default) when not journaled
        //  - JSON-LD from ewb's SchemaGenerator when the engine carries no schema
        $post = \get_post((int) \get_queried_object_id());
        if ($post instanceof \WP_Post) {
            // Derived templated title when the engine journaled none (post has no
            // explicit meta_title): legacy always rendered "%title% | %site_name%";
            // without this WP's theme default renders instead (wrong format), and
            // the parity gate — which skips empty-baseline rows — never catches it.
            if (!str_contains($head->renderHtml, '<title')) {
                $derivedTitle = $this->deriveTitle($post);
                if ($derivedTitle !== '') {
                    echo '<title>' . \esc_html($derivedTitle) . "</title>\n"; // phpcs:ignore
                    if (\function_exists('remove_action')) {
                        \remove_action('wp_head', '_wp_render_title_tag', 1);
                        \remove_action('wp_head', '_block_template_render_title_tag', 1);
                    }
                }
            }
            $this->emitDerivedTags($post, $head->renderHtml);
            if ($head->jsonLd === null || $head->jsonLd === '') {
                $this->emitLegacyJsonLd($post, $head->renderHtml);
            }
        }
    }

    /**
     * Derive the templated <title> the way legacy SeoFrontend did — post/page
     * title template with the site name — for posts that journaled no meta_title.
     */
    private function deriveTitle(\WP_Post $post): string
    {
        // Legacy filterDocumentTitle checks is_front_page FIRST (a static front
        // page is also is_singular), using site_title_template — not the page
        // template. Mirror that ordering or the homepage <title> is wrong and the
        // canary auto-rolls-back every static-front-page site. (Battalion HIGH.)
        if (\is_front_page()) {
            $tmpl = (string) ($this->seoOption('site_title_template', '%site_name% - %tagline%') ?: '%site_name% - %tagline%');
        } else {
            $isPage = ($post->post_type === 'page');
            $tmpl = (string) ($this->seoOption($isPage ? 'page_title_template' : 'post_title_template', '%title% | %site_name%')
                ?: '%title% | %site_name%');
        }
        $sep = (string) ($this->seoOption('separator', '|') ?: '|');

        return trim(str_replace(
            ['%title%', '%site_name%', '%tagline%', '%separator%', '%page_number%'],
            [
                (string) $post->post_title,
                (string) \get_bloginfo('name'),
                (string) \get_bloginfo('description'),
                $sep,
                (string) (\get_query_var('paged') ?: ''),
            ],
            $tmpl
        ));
    }

    /**
     * Emit the tags derived from WP context rather than journaled SEO fields, so
     * the migrated head matches the legacy SeoFrontend exactly: the permalink
     * canonical (when none is journaled) and the structural OpenGraph the engine
     * renderer does not model (og:url/type/site_name/locale + article:*).
     */
    private function emitDerivedTags(\WP_Post $post, string $renderHtml): void
    {
        $meta = $this->metaFor($post);

        // Derived canonical: a stored canonical_url wins (legacy outputCanonical),
        // else the permalink. Reading $meta also makes this correct when a legacy
        // row exists but its frozen render is missing (a failed/stale mirror).
        if (!str_contains($renderHtml, 'rel="canonical"')) {
            $canonical = $this->firstNonEmpty([$meta['canonical_url'] ?? '', (string) \get_permalink($post)]);
            echo '<link rel="canonical" href="' . \esc_url($canonical) . '" />' . "\n";
        }

        // Description (legacy outputMetaTags: meta_description -> excerpt ->
        // trimmed content). A migrated post with a custom title but no custom
        // description, and every un-journaled post, would otherwise lose it.
        // (Battalion HIGH.)
        if (!str_contains($renderHtml, 'name="description"')) {
            $desc = $this->firstNonEmpty([$meta['meta_description'] ?? '', $this->deriveDescription($post)]);
            if ($desc !== '') {
                echo '<meta name="description" content="' . \esc_attr($desc) . '" />' . "\n"; // phpcs:ignore
            }
        }

        $isArticle = !\is_page();

        // OpenGraph — gated on enable_og, exactly like legacy outputOpenGraph
        // (returns early when off); the engine must not add OG a site disabled.
        if (!empty($this->seoOption('enable_og', true))) {
            // og:title / og:description via legacy's chains, when the render omits them.
            if (!str_contains($renderHtml, 'property="og:title"')) {
                $ogTitle = $this->firstNonEmpty([$meta['og_title'] ?? '', $meta['meta_title'] ?? '', (string) $post->post_title]);
                echo '<meta property="og:title" content="' . \esc_attr($ogTitle) . '" />' . "\n"; // phpcs:ignore
            }
            if (!str_contains($renderHtml, 'property="og:description"')) {
                // Legacy: og_description ?? meta_description ?? bloginfo — NO excerpt/
                // content fallback here (that's only for name=description).
                $ogDesc = $this->firstNonEmpty([$meta['og_description'] ?? '', $meta['meta_description'] ?? '', (string) \get_bloginfo('description')]);
                if ($ogDesc !== '') {
                    echo '<meta property="og:description" content="' . \esc_attr($ogDesc) . '" />' . "\n"; // phpcs:ignore
                }
            }

            echo '<meta property="og:url" content="' . \esc_url(\get_permalink($post)) . '" />' . "\n"; // phpcs:ignore
            echo '<meta property="og:type" content="' . ($isArticle ? 'article' : 'website') . '" />' . "\n"; // phpcs:ignore
            echo '<meta property="og:site_name" content="' . \esc_attr(\get_bloginfo('name')) . '" />' . "\n"; // phpcs:ignore
            echo '<meta property="og:locale" content="' . \esc_attr(\get_locale()) . '" />' . "\n"; // phpcs:ignore

            // og:image fallback only when the engine did not already journal one.
            // Same chain as legacy outputOpenGraph: og_image_id → thumbnail → default.
            $ogImageId = (int) ($meta['og_image_id'] ?? 0);
            if (!str_contains($renderHtml, 'property="og:image"')) {
                $image = OgImageMeta::urlForId($ogImageId);
                if ($image === '' && \has_post_thumbnail($post)) {
                    $image = (string) \get_the_post_thumbnail_url($post, 'large');
                    $ogImageId = (int) \get_post_thumbnail_id($post);
                }
                if ($image === '') {
                    $settings = \get_option('wpos_seo_settings', []);
                    $image = \is_array($settings) ? (string) ($settings['default_og_image'] ?? '') : '';
                    $ogImageId = 0;
                }
                if ($image !== '') {
                    echo '<meta property="og:image" content="' . \esc_url($image) . '" />' . "\n"; // phpcs:ignore
                    echo OgImageMeta::tags($image, $ogImageId); // phpcs:ignore -- escaped in OgImageMeta
                }
            } elseif (!str_contains($renderHtml, 'property="og:image:')) {
                // The engine renderer is pure (no WP lookups), so it prints only the
                // journaled og:image URL; add the attachment properties here.
                $image = self::renderedOgImage($renderHtml);
                if ($image !== '') {
                    echo OgImageMeta::tags($image, $ogImageId); // phpcs:ignore -- escaped in OgImageMeta
                }
            }

            if ($isArticle) {
                echo '<meta property="article:published_time" content="' . \esc_attr(\get_the_date('c', $post)) . '" />' . "\n"; // phpcs:ignore
                echo '<meta property="article:modified_time" content="' . \esc_attr(\get_the_modified_date('c', $post)) . '" />' . "\n"; // phpcs:ignore
                $author = \get_userdata((int) $post->post_author);
                if ($author) {
                    echo '<meta property="article:author" content="' . \esc_attr($author->display_name) . '" />' . "\n"; // phpcs:ignore
                }
            }
        }

        // Twitter Card. The engine renderer emits twitter:title/description/image
        // when journaled, but NEVER the twitter:card TYPE meta (which Twitter/X
        // requires to render a card at all) and nothing when a post has no twitter
        // fields. Replicate legacy SeoFrontend::outputTwitterCard, filling gaps,
        // gated on enable_twitter (default on) so it matches legacy exactly.
        if (!empty($this->seoOption('enable_twitter', true))) {
            if (!str_contains($renderHtml, 'twitter:card')) {
                $cardType = (string) ($this->seoOption('twitter_card_type', 'summary_large_image') ?: 'summary_large_image');
                echo '<meta name="twitter:card" content="' . \esc_attr($cardType) . '" />' . "\n";
            }
            // Same fallback CHAIN as legacy outputTwitterCard: twitter -> og ->
            // meta -> post/site. Deriving from post_title/content (as before)
            // diverged from the legacy render — the canary caught it.
            if (!str_contains($renderHtml, 'twitter:title')) {
                $twTitle = $this->firstNonEmpty([
                    $meta['twitter_title'] ?? '', $meta['og_title'] ?? '', $meta['meta_title'] ?? '', (string) $post->post_title,
                ]);
                echo '<meta name="twitter:title" content="' . \esc_attr($twTitle) . '" />' . "\n";
            }
            if (!str_contains($renderHtml, 'twitter:description')) {
                $twDesc = $this->firstNonEmpty([
                    $meta['twitter_description'] ?? '', $meta['og_description'] ?? '', $meta['meta_description'] ?? '', (string) \get_bloginfo('description'),
                ]);
                if ($twDesc !== '') {
                    echo '<meta name="twitter:description" content="' . \esc_attr($twDesc) . '" />' . "\n";
                }
            }
            if (!str_contains($renderHtml, 'twitter:image')) {
                // Replicate legacy's `?? ... else empty→thumbnail→default` EXACTLY:
                // a present empty-string twitter_image STOPS the chain (does not fall
                // to og_image) — firstNonEmpty would skip '' and wrongly use og_image,
                // diverging from legacy and auto-rolling-back a valid flip.
                $twImg = $meta['twitter_image'] ?? $meta['og_image'] ?? '';
                if ($twImg === '') {
                    $twImg = OgImageMeta::urlForId((int) ($meta['og_image_id'] ?? 0));
                }
                if ($twImg === '') {
                    $twImg = \has_post_thumbnail($post) ? (string) \get_the_post_thumbnail_url($post, 'large') : '';
                }
                if ($twImg === '') {
                    $twImg = (string) ($this->seoOption('default_og_image', '') ?: '');
                }
                if ($twImg !== '') {
                    echo '<meta name="twitter:image" content="' . \esc_url($twImg) . '" />' . "\n";
                }
            }
        }
    }

    /** The og:image URL the engine renderer printed, decoded; '' when none. */
    public static function renderedOgImage(string $renderHtml): string
    {
        if (preg_match('/<meta\s+property="og:image"\s+content="([^"]*)"/i', $renderHtml, $m) !== 1) {
            return '';
        }

        return trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** The SEO row for a post (legacy columns), read once per request. */
    private ?array $metaCache = null;
    private int $metaCacheId = 0;

    private function metaFor(\WP_Post $post): array
    {
        if ($this->metaCacheId === $post->ID && $this->metaCache !== null) {
            return $this->metaCache;
        }
        $this->metaCacheId = $post->ID;
        // Legacy-deprecation D-B1: this runs ONLY in the flipped (wpos_seo) render
        // path, where the engine journal + SeoSideStore are a proven-complete authority
        // (a site reaches wpos_seo only by passing the render canary, which diffs the
        // engine head byte-for-byte against legacy). So read the ENGINE SIDE first
        // (readLegacyShape → journal + side store, no legacy table).
        $provider = new SeoEngineProvider();
        $engineSide = $provider->readLegacyShape($post->ID, 'post', []);
        if ($engineSide) {
            $this->metaCache = $engineSide;
        } elseif ($provider->isLegacyRetired()) {
            // D1: legacy metadata table is retired/dropped — the engine is the SOLE
            // authority, so "nothing journaled" genuinely means empty. Never read the
            // legacy table here (it would error on the missing table every pageview).
            $this->metaCache = [];
        } else {
            // Pre-retirement transitional fallback: the engine returned nothing for a
            // subject not yet journaled, so read the still-authoritative legacy row.
            $this->metaCache = (new \WPOS\Database\SeoRepository())->getMetadata($post->ID, 'post') ?: [];
        }
        return $this->metaCache;
    }

    /** First trimmed non-empty string in the list (legacy ?? fallback chains). */
    private function firstNonEmpty(array $values): string
    {
        foreach ($values as $v) {
            $v = trim((string) $v);
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /**
     * Read a wpos_seo_settings value with a default (mirrors the legacy
     * SeoFrontend::getSettings defaults so gates line up: enable_* default true).
     */
    private function seoOption(string $key, mixed $default): mixed
    {
        $s = \get_option('wpos_seo_settings', []);
        if (!\is_array($s) || !\array_key_exists($key, $s)) {
            return $default;
        }
        return $s[$key];
    }

    /**
     * Emit JSON-LD by reusing ewb's SchemaGenerator (reads the stored
     * schema_graph or builds it) — identical output to the legacy frontend. Used
     * when the engine has no typed schema for the subject, which is the case for
     * every ewb-migrated site (the engine's typed SchemaNode model is not the
     * import target; see the Phase-2.5 schema translation note).
     */
    private function emitLegacyJsonLd(\WP_Post $post, string $renderHtml): void
    {
        if (str_contains($renderHtml, 'application/ld+json')) {
            return;
        }
        // Respect the enable_schema off-switch, exactly like legacy outputJsonLd —
        // a site with schema disabled must NOT start emitting JSON-LD on flip.
        if (empty($this->seoOption('enable_schema', true))) {
            return;
        }
        try {
            $jsonLd = (new SchemaGenerator())->getJsonLd($post);
        } catch (\Throwable $e) {
            \error_log('[wpos-seo] JSON-LD generation failed: ' . $e->getMessage());
            return;
        }
        if (\is_string($jsonLd) && $jsonLd !== '') {
            echo '<script type="application/ld+json">' . $jsonLd . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput
        }
    }

    /**
     * Emit SEO for a non-singular page (front page / archive / search / 404),
     * mirroring the legacy SeoFrontend so wpos_seo doesn't strip these bare:
     * a derived canonical (front → home, archive → paged archive link) plus a
     * minimal website OG. WP's <title> and wp_robots are left to render.
     */
    private function renderNonSingular(): void
    {
        // Term, author and post-type archives (PG-030): their own stored SEO and
        // archive defaults, the same output as the legacy renderer.
        $archive = ArchiveSeo::current();
        if ($archive !== null) {
            ArchiveSeo::emitHead($archive, true);
            return;
        }

        // Canonical (legacy outputCanonical non-singular branches).
        $canonical = '';
        if (\is_front_page()) {
            $canonical = \home_url('/');
        } elseif (\function_exists('is_home') && \is_home()) {
            $postsPage = (int) \get_option('page_for_posts');
            $canonical = ($postsPage > 0 ? (string) \get_permalink($postsPage) : '') ?: \home_url('/');
        } elseif (\is_archive()) {
            $canonical = (string) \get_pagenum_link();
        }
        // front/home/archive get a canonical (legacy outputCanonical only branches
        // those); search/404 do NOT — but legacy STILL emits site-level OG/Twitter
        // on search/404 (outputOpenGraph/outputTwitterCard are unconditional), so
        // we must too or those pages go bare on flip.
        if ($canonical !== '') {
            echo '<link rel="canonical" href="' . \esc_url($canonical) . '" />' . "\n"; // phpcs:ignore
        }

        $siteName = (string) \get_bloginfo('name');
        $tagline = (string) \get_bloginfo('description');
        $defaultImg = (string) ($this->seoOption('default_og_image', '') ?: '');

        // Front-page templated title (legacy filterDocumentTitle front branch:
        // site_title_template). Archives keep WP's default title — legacy did too.
        if (\is_front_page()) {
            $tmpl = (string) ($this->seoOption('site_title_template', '%site_name% - %tagline%') ?: '%site_name% - %tagline%');
            $sep = (string) ($this->seoOption('separator', '|') ?: '|');
            $title = SeoFrontend::tidyTitle(str_replace(
                ['%site_name%', '%tagline%', '%separator%', '%title%', '%page_number%'],
                [$siteName, $tagline, $sep, '', ''],
                $tmpl
            ));
            if ($title !== '') {
                echo '<title>' . \esc_html($title) . "</title>\n"; // phpcs:ignore
                if (\function_exists('remove_action')) {
                    \remove_action('wp_head', '_wp_render_title_tag', 1);
                    \remove_action('wp_head', '_block_template_render_title_tag', 1);
                }
            }
        }

        // OpenGraph (legacy outputOpenGraph with post=null → site-level values).
        if (!empty($this->seoOption('enable_og', true))) {
            echo '<meta property="og:title" content="' . \esc_attr($siteName) . '" />' . "\n"; // phpcs:ignore
            if ($tagline !== '') {
                echo '<meta property="og:description" content="' . \esc_attr($tagline) . '" />' . "\n"; // phpcs:ignore
            }
            echo '<meta property="og:url" content="' . \esc_url(\home_url('/')) . '" />' . "\n"; // phpcs:ignore
            echo '<meta property="og:type" content="website" />' . "\n"; // phpcs:ignore
            echo '<meta property="og:site_name" content="' . \esc_attr($siteName) . '" />' . "\n"; // phpcs:ignore
            echo '<meta property="og:locale" content="' . \esc_attr(\get_locale()) . '" />' . "\n"; // phpcs:ignore
            if ($defaultImg !== '') {
                echo '<meta property="og:image" content="' . \esc_url($defaultImg) . '" />' . "\n"; // phpcs:ignore
                echo OgImageMeta::tags($defaultImg); // phpcs:ignore -- escaped in OgImageMeta
            }
        }

        // Twitter (legacy outputTwitterCard with post=null → site-level values).
        if (!empty($this->seoOption('enable_twitter', true))) {
            $cardType = (string) ($this->seoOption('twitter_card_type', 'summary_large_image') ?: 'summary_large_image');
            echo '<meta name="twitter:card" content="' . \esc_attr($cardType) . '" />' . "\n"; // phpcs:ignore
            echo '<meta name="twitter:title" content="' . \esc_attr($siteName) . '" />' . "\n"; // phpcs:ignore
            if ($tagline !== '') {
                echo '<meta name="twitter:description" content="' . \esc_attr($tagline) . '" />' . "\n"; // phpcs:ignore
            }
            if ($defaultImg !== '') {
                echo '<meta name="twitter:image" content="' . \esc_url($defaultImg) . '" />' . "\n"; // phpcs:ignore
            }
        }

        // JSON-LD (legacy outputJsonLd: archive→CollectionPage, front/home→WebPage;
        // NOT search/404) — gated to the contexts that have a canonical.
        if ($canonical !== '' && !empty($this->seoOption('enable_schema', true))) {
            try {
                $ctx = \is_archive() ? 'CollectionPage' : 'WebPage';
                $jsonLd = (new SchemaGenerator())->getJsonLdForContext($ctx);
                if (\is_string($jsonLd) && $jsonLd !== '') {
                    echo '<script type="application/ld+json">' . $jsonLd . "</script>\n"; // phpcs:ignore
                }
            } catch (\Throwable $e) {
                \error_log('[wpos-seo] non-singular JSON-LD failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Derive a meta description for an un-migrated page (no explicit SEO), the
     * way the legacy frontend did: the post excerpt, else the trimmed content.
     */
    private function deriveDescription(\WP_Post $post): string
    {
        // Byte-match legacy outputMetaTags: it reads the RAW post_excerpt column
        // (NOT the filtered get_the_excerpt, which runs the_excerpt filters +
        // adds a protected/private sentinel) and does not trim it; else it trims
        // the content to 30 words with '...'. Both read ContentFacts::plainText so
        // page-builder shortcodes never reach the description.
        return $post->post_excerpt !== ''
            ? (string) $post->post_excerpt
            : \wp_trim_words(ContentFacts::plainText((string) $post->post_content), 30, '...');
    }

    private function currentSubject(): ?SubjectUrn
    {
        if (\function_exists('is_singular') && \is_singular() && \function_exists('get_queried_object_id')) {
            $id = (int) \get_queried_object_id();
            if ($id > 0) {
                return SubjectUrn::forPost($id);
            }
        }

        return null;
    }
}
