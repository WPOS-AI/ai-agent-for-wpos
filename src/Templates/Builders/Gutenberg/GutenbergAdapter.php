<?php
/**
 * The Gutenberg (block editor) adapter for the Template Library: the builder contract (TemplateBuilderAdapter) over the Gutenberg
 * pieces. The export, the import and the rules live in Exporter, Importer, Blocks, Guard and Plan; this class is how the registry
 * and the router reach them.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Gutenberg;

use WPOS\Templates\Builders\ManifestValidator;
use WPOS\Templates\Builders\TemplateBuilderAdapter;

if (!defined('ABSPATH')) {
    exit;
}

final class GutenbergAdapter implements TemplateBuilderAdapter {

    public function slug(): string {
        return Plan::BUILDER;
    }

    public function formats(): array {
        return [Plan::FORMAT];
    }

    public function detect(): array {
        $ready = function_exists('parse_blocks') && function_exists('serialize_blocks');
        return [
            'active'  => $ready,
            'version' => (string) get_bloginfo('version'),
            'flavor'  => function_exists('wp_is_block_theme') && wp_is_block_theme() ? 'block-theme' : 'classic-theme',
        ];
    }

    public function postTypes(): array {
        return ['page', 'wp_block', 'wp_template', 'wp_template_part'];
    }

    public function metaAllowlist(): array {
        return ['_wp_page_template', 'wp_pattern_sync_status'];
    }

    public function requirements(): array {
        return ['plugins' => [], 'theme' => (string) get_stylesheet()];
    }

    public function exportGlobals(): array {
        return ['content/global-styles.json' => Exporter::stylesData()];
    }

    public function mediaRefs(array $post): array {
        $up      = wp_upload_dir();
        $base    = rtrim((string) $up['baseurl'], '/');
        $blocks  = parse_blocks((string) ($post['content'] ?? ''));
        $out     = [];
        foreach (Blocks::mediaIds($blocks, $base) as $id) {
            $out[$id] = (string) wp_get_attachment_url($id);
        }
        return $out;
    }

    public function remapMedia(array $post, array $idMap, array $urlMap): array {
        $post['content'] = serialize_blocks(Blocks::remap(parse_blocks((string) ($post['content'] ?? '')), $idMap, $urlMap, []));
        return $post;
    }

    public function validateForApply(array $manifest): array {
        $out = [];
        foreach (ManifestValidator::problems($manifest) as $problem) {
            $out[] = ['code' => 'manifest_' . $problem, 'level' => 'block', 'message' => 'The template description is not valid.'];
        }
        if (!$this->detect()['active']) {
            $out[] = ['code' => 'builder', 'level' => 'block', 'message' => 'Gutenberg is not available on this site.'];
        }
        $want = (string) ($manifest['required_theme'] ?? '');
        if ($want !== '' && $want !== (string) get_stylesheet()) {
            $out[] = ['code' => 'theme', 'level' => 'warn', 'message' => 'The template was made with a different theme.'];
        }
        return $out ?: [['code' => 'ok', 'level' => 'ok', 'message' => 'Gutenberg is active.']];
    }

    public function editUrl(int $postId): string {
        return admin_url('post.php?post=' . $postId . '&action=edit');
    }
}
