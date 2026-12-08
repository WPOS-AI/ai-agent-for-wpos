<?php
/**
 * SEO Frontend Output
 *
 * Hooks into wp_head to output meta tags, OG, Twitter, JSON-LD, canonical, robots.
 * Removes WordPress defaults to avoid duplicates.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\SeoRepository;

class SeoFrontend
{
    private SeoRepository $repository;
    private SchemaGenerator $schemaGenerator;
    private ?array $currentMeta = null;
    private ?array $settings = null;
    /** @var array<string, mixed>|false|null the archive being shown; false = none, null = not looked up */
    private array|false|null $archive = null;

    public function __construct()
    {
        $this->repository = new SeoRepository();
        $this->schemaGenerator = new SchemaGenerator();
    }

    /**
     * Register all frontend hooks.
     */
    public function register(): void
    {
        if (is_admin()) {
            return;
        }

        // An incumbent (Yoast / Rank Math / AIOSEO) owns the <head>: emit nothing so the
        // page never carries two title / canonical / meta / JSON-LD sets.
        if (Incumbent::detect() !== null) {
            return;
        }

        // Remove WordPress defaults that we'll replace
        remove_action('wp_head', 'rel_canonical');
        remove_action('wp_head', 'wp_no_robots');       // Pre-WP 5.7
        remove_action('wp_head', 'noindex', 1);          // Pre-WP 5.7
        add_filter('wp_robots', [$this, 'filterWpRobots'], 99); // WP 5.7+ robots API
        ArchiveSeo::registerRobotsRules(); // PG-031 noindex by post type / taxonomy / author / date
        add_filter('pre_get_document_title', [$this, 'filterDocumentTitle'], 10);

        // Output our SEO tags at high priority
        add_action('wp_head', [$this, 'outputMetaTags'], 1);
        add_action('wp_head', [$this, 'outputCanonical'], 1);
        add_action('wp_head', [$this, 'outputRobots'], 1);
        add_action('wp_head', [$this, 'outputOpenGraph'], 2);
        add_action('wp_head', [$this, 'outputTwitterCard'], 2);
        add_action('wp_head', [$this, 'outputJsonLd'], 3);
    }

    /**
     * Filter the document title.
     */
    public function filterDocumentTitle(string $title): string
    {
        $meta = $this->getCurrentMeta();
        $settings = $this->getSettings();

        if ($meta && !empty($meta['meta_title'])) {
            return $meta['meta_title'];
        }

        // Apply template — check front page first (static front page is also is_singular())
        if (is_front_page()) {
            $template = $settings['site_title_template'] ?? '%site_name% - %tagline%';
            return $this->applyTitleTemplate($template);
        }

        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof \WP_Post) {
                $template = $post->post_type === 'page'
                    ? ($settings['page_title_template'] ?? '%title% | %site_name%')
                    : ($settings['post_title_template'] ?? '%title% | %site_name%');

                return $this->applyTitleTemplate($template, $post);
            }
        }

        return $title;
    }

    /**
     * Output meta description tag.
     */
    public function outputMetaTags(): void
    {
        // Term, author and post-type archives (PG-030): their own stored SEO and
        // archive defaults, printed in one place shared with the engine renderer.
        $archive = $this->currentArchive();
        if ($archive !== null) {
            ArchiveSeo::emitHead($archive, false, $this->getCurrentMeta() ?? []);
            return;
        }

        $meta = $this->getCurrentMeta();

        $description = $meta['meta_description'] ?? '';

        // Fallback to excerpt or auto-generated from content
        if (empty($description) && is_singular()) {
            $post = get_queried_object();
            if ($post instanceof \WP_Post) {
                $description = $post->post_excerpt;
                if (empty($description)) {
                    $description = wp_trim_words(ContentFacts::plainText((string) $post->post_content), 30, '...');
                }
            }
        }

        if (!empty($description)) {
            echo '<meta name="description" content="' . esc_attr($description) . '" />' . "\n";
        }
    }

    /**
     * Output canonical URL.
     */
    public function outputCanonical(): void
    {
        if ($this->currentArchive() !== null) {
            return; // printed by outputMetaTags (ArchiveSeo)
        }
        $meta = $this->getCurrentMeta();
        $canonical = $meta['canonical_url'] ?? '';

        if (empty($canonical)) {
            if (is_singular()) {
                $canonical = get_permalink();
            } elseif (is_front_page()) {
                $canonical = home_url('/');
            } elseif (is_archive()) {
                $canonical = get_pagenum_link();
            }
        }

        if (!empty($canonical)) {
            echo '<link rel="canonical" href="' . esc_url($canonical) . '" />' . "\n";
        }
    }

    /**
     * Output robots meta tag.
     */
    public function outputRobots(): void
    {
        if ($this->currentArchive() !== null) {
            return; // printed by outputMetaTags (ArchiveSeo)
        }
        $meta = $this->getCurrentMeta();
        $directives = $meta['robots_directives'] ?? '';

        if (!empty($directives)) {
            echo '<meta name="robots" content="' . esc_attr($directives) . '" />' . "\n";
        }
    }

    /**
     * Filter WordPress 5.7+ wp_robots output.
     * Only clear WP core's directives when we have custom robots directives set.
     * Otherwise, preserve WP defaults (max-image-preview:large, noindex for search, etc.)
     */
    public function filterWpRobots(array $robots): array
    {
        $meta = $this->getCurrentMeta();
        $directives = $meta['robots_directives'] ?? '';

        if (!empty($directives)) {
            // We're outputting our own robots meta tag, so clear WP core's
            return [];
        }

        // No custom directives — let WordPress handle robots normally
        return $robots;
    }

    /**
     * Output Open Graph tags.
     */
    public function outputOpenGraph(): void
    {
        if ($this->currentArchive() !== null) {
            return; // printed by outputMetaTags (ArchiveSeo)
        }
        $settings = $this->getSettings();
        if (empty($settings['enable_og'])) {
            return;
        }

        $meta = $this->getCurrentMeta();
        $post = is_singular() ? get_queried_object() : null;

        $ogTitle = $meta['og_title'] ?? $meta['meta_title'] ?? ($post ? $post->post_title : get_bloginfo('name'));
        $ogDesc = $meta['og_description'] ?? $meta['meta_description'] ?? get_bloginfo('description');
        $ogImage = $meta['og_image'] ?? '';
        $ogUrl = is_singular() ? get_permalink() : home_url('/');
        $ogType = is_singular() && !is_page() ? 'article' : 'website';

        // Attachment behind the image (PG-033): the stored og_image_id, else the
        // thumbnail when that is the fallback; OgImageMeta also looks the URL up.
        $ogImageId = (int) ($meta['og_image_id'] ?? 0);
        if (empty($ogImage) && $ogImageId > 0) {
            $ogImage = OgImageMeta::urlForId($ogImageId);
        }

        // Fallback image
        if (empty($ogImage) && $post && has_post_thumbnail($post)) {
            $ogImage = get_the_post_thumbnail_url($post, 'large');
            $ogImageId = (int) get_post_thumbnail_id($post);
        }
        if (empty($ogImage) && !empty($settings['default_og_image'])) {
            $ogImage = $settings['default_og_image'];
            $ogImageId = 0;
        }

        echo '<meta property="og:title" content="' . esc_attr($ogTitle) . '" />' . "\n";
        if ((string) $ogDesc !== '') {
            echo '<meta property="og:description" content="' . esc_attr($ogDesc) . '" />' . "\n";
        }
        echo '<meta property="og:url" content="' . esc_url($ogUrl) . '" />' . "\n";
        echo '<meta property="og:type" content="' . esc_attr($ogType) . '" />' . "\n";
        echo '<meta property="og:site_name" content="' . esc_attr(get_bloginfo('name')) . '" />' . "\n";
        echo '<meta property="og:locale" content="' . esc_attr(get_locale()) . '" />' . "\n";

        if (!empty($ogImage)) {
            echo '<meta property="og:image" content="' . esc_url($ogImage) . '" />' . "\n";
            echo OgImageMeta::tags((string) $ogImage, $ogImageId); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped in OgImageMeta
        }

        // Article-specific OG tags
        if ($ogType === 'article' && $post) {
            echo '<meta property="article:published_time" content="' . esc_attr(get_the_date('c', $post)) . '" />' . "\n";
            echo '<meta property="article:modified_time" content="' . esc_attr(get_the_modified_date('c', $post)) . '" />' . "\n";

            $author = get_userdata($post->post_author);
            if ($author) {
                echo '<meta property="article:author" content="' . esc_attr($author->display_name) . '" />' . "\n";
            }
        }
    }

    /**
     * Output Twitter Card tags.
     */
    public function outputTwitterCard(): void
    {
        if ($this->currentArchive() !== null) {
            return; // printed by outputMetaTags (ArchiveSeo)
        }
        $settings = $this->getSettings();
        if (empty($settings['enable_twitter'])) {
            return;
        }

        $meta = $this->getCurrentMeta();
        $post = is_singular() ? get_queried_object() : null;

        $cardType = $settings['twitter_card_type'] ?? 'summary_large_image';
        $title = $meta['twitter_title'] ?? $meta['og_title'] ?? $meta['meta_title'] ?? ($post ? $post->post_title : get_bloginfo('name'));
        $desc = $meta['twitter_description'] ?? $meta['og_description'] ?? $meta['meta_description'] ?? get_bloginfo('description');
        $image = $meta['twitter_image'] ?? $meta['og_image'] ?? '';

        if (empty($image) && !empty($meta['og_image_id'])) {
            $image = OgImageMeta::urlForId((int) $meta['og_image_id']);
        }
        if (empty($image) && $post && has_post_thumbnail($post)) {
            $image = get_the_post_thumbnail_url($post, 'large');
        }
        if (empty($image) && !empty($settings['default_og_image'])) {
            $image = $settings['default_og_image'];
        }

        echo '<meta name="twitter:card" content="' . esc_attr($cardType) . '" />' . "\n";
        echo '<meta name="twitter:title" content="' . esc_attr($title) . '" />' . "\n";
        if ((string) $desc !== '') {
            echo '<meta name="twitter:description" content="' . esc_attr($desc) . '" />' . "\n";
        }

        if (!empty($image)) {
            echo '<meta name="twitter:image" content="' . esc_url($image) . '" />' . "\n";
        }
    }

    /**
     * Output JSON-LD schema markup.
     */
    public function outputJsonLd(): void
    {
        if ($this->currentArchive() !== null) {
            return; // printed by outputMetaTags (ArchiveSeo)
        }
        $settings = $this->getSettings();
        if (empty($settings['enable_schema'])) {
            return;
        }

        $jsonLd = '';

        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof \WP_Post) {
                $jsonLd = $this->schemaGenerator->getJsonLd($post);
            }
        } elseif (is_archive()) {
            $jsonLd = $this->schemaGenerator->getJsonLdForContext('CollectionPage');
        } elseif (is_front_page() || is_home()) {
            $jsonLd = $this->schemaGenerator->getJsonLdForContext('WebPage');
        }

        if (!empty($jsonLd)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-LD from SchemaGenerator (wp_json_encode); HTML-escaping would corrupt the JSON.
            echo '<script type="application/ld+json">' . $jsonLd . '</script>' . "\n";
        }
    }

    // ========================================================================
    // Helpers
    // ========================================================================

    private function getCurrentMeta(): ?array
    {
        if ($this->currentMeta !== null) {
            return $this->currentMeta;
        }

        if (is_singular()) {
            $post = get_queried_object();
            if ($post instanceof \WP_Post) {
                $this->currentMeta = $this->repository->getMetadata($post->ID, 'post');
                return $this->currentMeta;
            }
        }

        // Term / author / post-type archive row (title and robots filters read it).
        $archive = $this->currentArchive();
        $this->currentMeta = $archive !== null ? ArchiveSeo::metaFor($archive) : [];
        return $this->currentMeta;
    }

    /** @return array<string, mixed>|null */
    private function currentArchive(): ?array
    {
        if ($this->archive === null) {
            $this->archive = is_singular() ? false : (ArchiveSeo::current() ?? false);
        }

        return $this->archive === false ? null : $this->archive;
    }

    private function getSettings(): array
    {
        if ($this->settings !== null) {
            return $this->settings;
        }

        $defaults = [
            'site_title_template' => '%site_name% - %tagline%',
            'post_title_template' => '%title% | %site_name%',
            'page_title_template' => '%title% | %site_name%',
            'separator' => '|',
            'enable_schema' => true,
            'enable_og' => true,
            'enable_twitter' => true,
            'default_og_image' => '',
            'twitter_card_type' => 'summary_large_image',
        ];

        $stored = get_option('wpos_seo_settings', []);
        $this->settings = wp_parse_args($stored, $defaults);

        return $this->settings;
    }

    private function applyTitleTemplate(string $template, ?\WP_Post $post = null): string
    {
        $settings = $this->getSettings();
        $sep = $settings['separator'] ?? '|';

        $replacements = [
            '%site_name%' => get_bloginfo('name'),
            '%tagline%' => get_bloginfo('description'),
            '%separator%' => $sep,
            '%title%' => $post ? $post->post_title : '',
            '%page_number%' => get_query_var('paged') ?: '',
        ];

        return self::tidyTitle(str_replace(array_keys($replacements), array_values($replacements), $template));
    }

    /**
     * Drop separators left dangling by an empty token, e.g. "%site_name% -
     * %tagline%" with no tagline rendering "Site -" (QA ST-05).
     */
    public static function tidyTitle(string $title): string
    {
        return (string) preg_replace('/^[\s\-–—|·•:]+|[\s\-–—|·•:]+$/u', '', $title);
    }
}
