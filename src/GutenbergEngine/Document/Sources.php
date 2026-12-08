<?php
/**
 * What a resolved document's source holds: its stored content, its settings (01 §7) and base_hash; the
 * autosave and override-draft storage (01 §5.2-§5.3) and pending settings (01 §5.5).
 *
 * The source is the post DocumentRef::$targetId names (the acting user's autosave, the override draft or
 * the main post), or, for a template or part whose source is its theme file (targetId null), the file as
 * core reads it: get_block_file_template(), whose content already carries the `theme` attribute core
 * injects into template-part blocks and the hooked blocks (wp-includes/block-template-utils.php
 * _build_block_template_result_from_file) (01 §7).
 *
 * Stored post content is the raw post_content, never the_content or a filtered value: base_hash hashes the
 * bytes WordPress stores.
 *
 * Owner: GB-DOC. Spec: 01 §5, §7.
 *
 * @package WPOS\GutenbergEngine\Document
 */

namespace WPOS\GutenbergEngine\Document;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Sources
{
    /** @var array<string,\WP_Block_Template> theme-file templates read in this request, by type and id */
    private array $files = [];

    public function __construct(private readonly BaseHash $hash = new BaseHash())
    {
    }

    /**
     * The stored content of the source (post_content of the autosave, override, post, or the theme file).
     *
     * @throws EngineError gb_not_found when the source vanished since the document was resolved
     */
    public function content(DocumentRef $doc): string
    {
        if ($doc->readsThemeFile()) {
            return (string) $this->themeFile($doc)->content;
        }

        return (string) $this->targetPost($doc)->post_content;
    }

    /**
     * The settings base_hash covers (BaseHash::SETTINGS_KEYS), without null values.
     *
     * - title and excerpt come from the source (an autosave keeps them, `_wp_post_revision_fields`);
     * - slug, page template and featured image from the main post (an autosave cannot hold them; a draft's
     *   changes to them are `pending`, 01 §5.5);
     * - templates and parts: title, slug, description (post_excerpt, as WP_REST_Templates_Controller
     *   stores it) and a part's area; patterns: sync (meta wp_pattern_sync_status, wp-includes/post.php).
     *
     * @return array<string,mixed>
     */
    public function settings(DocumentRef $doc): array
    {
        $out = ['title' => null, 'slug' => $doc->slug];
        if ($doc->isTemplateKind()) {
            if ($doc->readsThemeFile()) {
                $file = $this->themeFile($doc);
                $out['title'] = (string) $file->title;
                $out['description'] = (string) $file->description;
            } else {
                $post = $this->targetPost($doc);
                $out['title'] = (string) $post->post_title;
                $out['description'] = (string) $post->post_excerpt;
            }
            if ($doc->kind === DocumentRef::KIND_TEMPLATE_PART) {
                $out['area'] = $doc->area;
            }
        } else {
            $post = $this->targetPost($doc);
            $mainId = (int) $doc->postId;
            $out['title'] = (string) $post->post_title;
            if ($doc->kind === DocumentRef::KIND_POST) {
                $out['excerpt'] = (string) $post->post_excerpt;
                // wp-includes/post-template.php get_page_template_slug() reads _wp_page_template.
                $template = get_post_meta($mainId, '_wp_page_template', true);
                $out['template'] = is_string($template) && $template !== '' ? $template : null;
                // wp-includes/post-thumbnail-template.php get_post_thumbnail_id().
                $thumb = (int) get_post_thumbnail_id($mainId);
                $out['featured_image'] = $thumb > 0 ? $thumb : null;
            } elseif ($doc->kind === DocumentRef::KIND_PATTERN) {
                // Empty or missing meta is a synced pattern (wp-includes/post.php register_post_meta for wp_block).
                $out['sync'] = get_post_meta($mainId, 'wp_pattern_sync_status', true) === 'unsynced' ? 'unsynced' : 'synced';
            }
        }
        if ($doc->pendingSettings !== []) {
            $out['pending'] = $doc->pendingSettings;
        }

        return array_filter($out, static fn ($v): bool => $v !== null);
    }

    /**
     * base_hash of the source (01 §7, BaseHash::document).
     */
    public function baseHash(DocumentRef $doc): string
    {
        return $this->hash->document($doc->kind, $doc->id, $doc->source, $doc->status, $this->content($doc), $this->settings($doc));
    }

    private function targetPost(DocumentRef $doc): \WP_Post
    {
        $post = $doc->targetId !== null ? get_post($doc->targetId) : null;
        if (!$post instanceof \WP_Post) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Document', 'id' => $doc->doc, 'doc' => $doc->doc, 'reason' => 'source_missing']);
        }

        return $post;
    }

    private function themeFile(DocumentRef $doc): \WP_Block_Template
    {
        $key = $doc->postType . ' ' . $doc->id;
        if (!isset($this->files[$key])) {
            // The theme file (or plugin registration) core falls back to (wp-includes/block-template-utils.php).
            $file = get_block_file_template($doc->id, $doc->postType);
            if (!$file instanceof \WP_Block_Template) {
                throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Document', 'id' => $doc->doc, 'doc' => $doc->doc, 'reason' => 'theme_file_missing']);
            }
            $this->files[$key] = $file;
        }

        return $this->files[$key];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
