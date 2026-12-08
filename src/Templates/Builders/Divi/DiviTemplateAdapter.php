<?php
/**
 * The Divi adapter for the Template Library: the builder contract (TemplateBuilderAdapter) over the Divi pieces. The export, the import and
 * the rules live in Exporter, Importer, Content, Guard and Plan; this class is how the registry and the router reach them. (Not the same
 * as BuilderBridge\Builders\DiviAdapter, which reads and writes a single page for the chat tools.)
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Divi;

use WPOS\Templates\Builders\Gutenberg\Blocks;
use WPOS\Templates\Builders\ManifestValidator;
use WPOS\Templates\Builders\TemplateBuilderAdapter;

if (!defined('ABSPATH')) {
    exit;
}

final class DiviTemplateAdapter implements TemplateBuilderAdapter {

    public function slug(): string {
        return Plan::BUILDER;
    }

    public function formats(): array {
        return [Plan::FORMAT];
    }

    public function detect(): array {
        return ['active' => Detect::active(), 'version' => Detect::version(), 'flavor' => Detect::isDivi5() ? 'divi-5' : 'divi-4'];
    }

    public function postTypes(): array {
        return ['page', 'et_pb_layout'];
    }

    public function metaAllowlist(): array {
        return array_merge(Plan::FLAGS, ['_et_pb_page_layout', '_et_pb_built_for_post_type', '_wp_page_template', '_et_pb_custom_css']);
    }

    public function requirements(): array {
        return ['plugins' => [], 'theme' => Detect::themeSlug()];
    }

    public function exportGlobals(): array {
        return [];
    }

    public function mediaRefs(array $post): array {
        $up   = wp_upload_dir();
        $base = rtrim((string) $up['baseurl'], '/');
        $out  = [];
        foreach (Content::uploadUrls((string) ($post['content'] ?? ''), $base) as $u) {
            $id = (int) attachment_url_to_postid(Blocks::onThisSite($u, $base));
            if ($id > 0) {
                $out[$id] = (string) wp_get_attachment_url($id);
            }
        }
        return $out;
    }

    public function remapMedia(array $post, array $idMap, array $urlMap): array {
        $post['content'] = Content::swapUrls((string) ($post['content'] ?? ''), $urlMap);
        return $post;
    }

    public function validateForApply(array $manifest): array {
        $out = [];
        foreach (ManifestValidator::problems($manifest) as $problem) {
            $out[] = ['code' => 'manifest_' . $problem, 'level' => 'block', 'message' => 'The template description is not valid.'];
        }
        if (!Detect::active()) {
            $out[] = ['code' => 'builder', 'level' => 'block', 'message' => 'Divi is not active on this site.'];
        } elseif (($manifest['flavor'] ?? '') === 'divi-5' && !Detect::isDivi5()) {
            $out[] = ['code' => 'divi_version', 'level' => 'block', 'message' => 'This template was made with Divi 5.'];
        }
        return $out ?: [['code' => 'ok', 'level' => 'ok', 'message' => 'Divi is active.']];
    }

    public function editUrl(int $postId): string {
        return admin_url('post.php?post=' . $postId . '&action=edit');
    }
}
