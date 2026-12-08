<?php
/**
 * SEO Meta Box Renderer
 *
 * Adds SEO meta box to the post editor (Gutenberg and Classic).
 * Fields: SEO Title, Meta Description, Focus Entity, Canonical URL,
 * Robots directives, OG/Twitter overrides, scores.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\SeoRepository;

class MetaBoxRenderer
{
    private SeoRepository $repository;

    public function __construct()
    {
        $this->repository = new SeoRepository();
    }

    /**
     * Register hooks.
     */
    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
        add_action('save_post', [$this, 'saveMetaBox'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    /**
     * Add meta box to all public post types.
     */
    public function addMetaBox(): void
    {
        $postTypes = get_post_types(['public' => true], 'names');

        foreach ($postTypes as $postType) {
            add_meta_box(
                'wpos-seo-meta-box',
                __('WPOS SEO', 'ai-agent-for-wpos'),
                [$this, 'render'],
                $postType,
                'normal',
                'high'
            );
        }
    }

    /**
     * Render the meta box.
     */
    public function render(\WP_Post $post): void
    {
        // C2.3: read from the journal when WPOS SEO is authoritative (side fields
        // from SeoSideStore, engine fields from the journal), so the admin editor
        // reflects the engine's data and doesn't depend on the legacy table.
        // Falls back to the legacy row when nothing is journaled — UNLESS legacy is
        // retired (D1), where the legacy table is gone and SeoSideStore is the sole
        // side-field source, so we never touch the legacy repository.
        $engine = new SeoEngineProvider();
        $retired = $engine->isLegacyRetired();
        $meta = null;
        if ($engine->isEnabled()) {
            $sideFields = [];
            if (!$retired) {
                $legacy = $this->repository->getMetadata($post->ID, 'post') ?: [];
                $sideFields = array_intersect_key($legacy, array_flip(LegacySeoMapper::SIDE_FIELDS));
            }
            $meta = $engine->readLegacyShape($post->ID, 'post', $sideFields);
        }
        if ($meta === null) {
            $meta = $retired ? [] : ($this->repository->getMetadata($post->ID, 'post') ?: []);
        }

        wp_nonce_field('wpos_seo_meta_box', 'wpos_seo_nonce');

        include WPOS_PATH . 'views/seo/meta-box.php';
    }

    /**
     * Save meta box data on post save.
     */
    public function saveMetaBox(int $postId, \WP_Post $post): void
    {
        // Verify nonce
        if (!isset($_POST['wpos_seo_nonce']) || !wp_verify_nonce($_POST['wpos_seo_nonce'], 'wpos_seo_meta_box')) {
            return;
        }

        // Check permissions
        if (!current_user_can('edit_post', $postId)) {
            return;
        }

        // Skip autosaves
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Skip revisions
        if (wp_is_post_revision($postId)) {
            return;
        }

        $data = [];
        $textFields = ['meta_title', 'canonical_url', 'robots_directives', 'og_title', 'og_image', 'twitter_title', 'twitter_image'];
        $textareaFields = ['meta_description', 'og_description', 'twitter_description'];

        foreach ($textFields as $field) {
            $key = 'wpos_seo_' . $field;
            if (isset($_POST[$key])) {
                $data[$field] = sanitize_text_field(wp_unslash($_POST[$key]));
            }
        }

        foreach ($textareaFields as $field) {
            $key = 'wpos_seo_' . $field;
            if (isset($_POST[$key])) {
                $data[$field] = sanitize_textarea_field(wp_unslash($_POST[$key]));
            }
        }

        // Handle focus_entities separately — preserve JSON structure
        $feKey = 'wpos_seo_focus_entities';
        if (isset($_POST[$feKey])) {
            $raw = wp_unslash($_POST[$feKey]);
            $decoded = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $data['focus_entities'] = $decoded;
            } else {
                // Plain text — store as simple entity name
                $data['focus_entities'] = sanitize_text_field($raw);
            }
        }

        if (!empty($data)) {
            $engine = new SeoEngineProvider();
            // Legacy-retirement gate (D1): skip the legacy table write once retired.
            if (!$engine->isLegacyRetired()) {
                $this->repository->saveMetadata($postId, 'post', $data);
            }
            // Journal the edit into the engine so a metabox save under wpos_seo
            // produces a frozen render — the SOLE write once legacy is retired, and
            // without it the first user SEO edit is silently dropped from the head
            // (the REST path already mirrors; the classic metabox did not).
            if ($engine->isEnabled()) {
                (new \WPOS\Rest\SeoEndpoints())->mirrorWrite($postId, 'post', $data);
            }
        }
    }

    /**
     * Enqueue meta box CSS/JS on post edit screens.
     */
    public function enqueueAssets(string $hook): void
    {
        if (!in_array($hook, ['post.php', 'post-new.php'], true)) {
            return;
        }

        wp_enqueue_style(
            'wpos-seo-meta-box',
            WPOS_URL . 'assets/admin/css/seo-meta-box.css',
            [],
            WPOS_VERSION
        );

        wp_enqueue_script(
            'wpos-seo-meta-box',
            WPOS_URL . 'assets/admin/js/seo-meta-box.js',
            ['jquery'],
            WPOS_VERSION,
            true
        );

        wp_localize_script('wpos-seo-meta-box', 'wposSeo', [
            'restUrl' => untrailingslashit(rest_url(\WPOS\Core\LegacyProtocol::NS_EWB_V2)),
            'nonce' => wp_create_nonce('wp_rest'),
            'postId' => get_the_ID(),
        ]);
    }
}
