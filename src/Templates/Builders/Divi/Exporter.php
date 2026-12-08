<?php
/**
 * Builds a Divi template snapshot: a zip (see Plan) of this site's published, Divi-built pages, the Divi Library items they use, the design
 * (global colours the layouts use, a short list of theme options), and the media those use. Manifest format 2, builder "divi".
 *
 * The layout is exported exactly as Divi stores it (shortcodes or blocks): never parsed into another shape and never converted between
 * Divi 4 and 5. Published, public, password-free pages only; allowlisted meta only; nothing about users, options beyond the design
 * allowlist, comments or orders is read.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Divi;

use WPOS\Chat\Transfer\Archive;
use WPOS\Templates\Builders\Gutenberg\Blocks;
use WPOS\Templates\Builders\ManifestValidator;
use WPOS\Templates\SnapshotBuilder;
use WPOS\Templates\SnapshotPlan;

if (!defined('ABSPATH')) {
    exit;
}

final class Exporter {

    /** @return array<string,mixed>|\WP_Error */
    public static function build() {
        if (!class_exists('ZipArchive')) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_NO_ZIP, __('This site cannot build zip files (the PHP zip extension is missing).', 'ai-agent-for-wpos'), ['status' => 501]);
        }
        if (!Detect::active()) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_NO_BUILDER, __('Divi is not active on this site.', 'ai-agent-for-wpos'), ['status' => 409]);
        }
        $dir = Archive::workDir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        foreach ((array) glob($dir . '/template-*.zip') as $old) {
            if (is_file($old) && filemtime($old) < time() - SnapshotBuilder::JOB_TTL) {
                wp_delete_file($old);
            }
        }
        $pages = self::pages();
        if (is_wp_error($pages)) {
            return $pages;
        }
        if (!$pages) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_EMPTY, __('No published page on this site is built with Divi, so there is nothing to make a template from.', 'ai-agent-for-wpos'), ['status' => 422]);
        }
        $up         = wp_upload_dir();
        $uploadsUrl = rtrim((string) $up['baseurl'], '/');
        $layouts    = self::layouts(array_column($pages, 'content'));
        $contents   = array_merge(array_column($pages, 'content'), array_column($layouts, 'content'));
        $global     = self::globalDesign($contents);

        $urls = [];
        foreach ($contents as $c) {
            foreach (Content::uploadUrls($c, $uploadsUrl) as $u) {
                $urls[$u] = true;
            }
        }
        foreach ($pages as $p) {
            foreach (Content::uploadUrls((string) ($p['meta']['_et_pb_custom_css'] ?? ''), $uploadsUrl) as $u) {
                $urls[$u] = true;
            }
        }
        [$mediaIndex, $mediaFiles, $mediaBytes] = self::collectMedia(array_keys($urls), $uploadsUrl);

        $flavor = 'divi-4';
        foreach ($contents as $c) {
            if (Content::flavor($c) === 'divi-5' && Content::uses($c)) {
                $flavor = 'divi-5';
                break;
            }
        }
        $globals = ['content/pages.json'];
        if ($layouts) {
            $globals[] = 'content/layouts.json';
        }
        if ($global['colors'] || $global['options']) {
            $globals[] = 'content/global.json';
        }
        $theme    = wp_get_theme();
        $plugins  = [];
        $active   = array_flip((array) get_option('active_plugins', []));
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach (get_plugins() as $file => $data) {
            if (isset($active[$file]) && strtok((string) $file, '/') === 'divi-builder') {
                $plugins[] = ['slug' => 'divi-builder', 'name' => mb_substr((string) ($data['Name'] ?? 'Divi Builder'), 0, 80), 'min_version' => mb_substr((string) ($data['Version'] ?? ''), 0, 20)];
            }
        }
        $manifest = [
            'format'           => Plan::FORMAT,
            'builder'          => Plan::BUILDER,
            'builder_version'  => mb_substr(Detect::version(), 0, 40),
            'flavor'           => $flavor,
            'wp_version'       => (string) get_bloginfo('version'),
            'plugin_version'   => defined('WPOS_VERSION') ? (string) WPOS_VERSION : '',
            'required_plugins' => $plugins,
            'globals'          => $globals,
            'counts'           => ['pages' => count($pages), 'media' => count($mediaFiles), 'widgets' => 0, 'design' => count($global['colors']) + count($global['options']), 'layouts' => count($layouts)],
            'media_bytes'      => $mediaBytes,
            'theme'            => ['stylesheet' => mb_substr((string) get_stylesheet(), 0, 80), 'name' => mb_substr((string) $theme->get('Name'), 0, 80), 'version' => mb_substr((string) $theme->get('Version'), 0, 20)],
        ];
        if (Detect::themeSlug() !== '') {
            $manifest['required_theme'] = Detect::themeSlug();
        }
        $problems = ManifestValidator::problems($manifest);
        if ($problems) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_MANIFEST, __('The snapshot could not be described.', 'ai-agent-for-wpos'), ['status' => 500, 'problems' => $problems]);
        }

        $job  = bin2hex(random_bytes(16));
        $path = $dir . '/template-' . $job . '.zip';
        $zip  = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            return new \WP_Error('wpos_template_zip', __('Could not create the snapshot file.', 'ai-agent-for-wpos'), ['status' => 500]);
        }
        $enc = static fn($v) => wp_json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $zip->addFromString('manifest.json', $enc($manifest));
        $zip->addFromString('content/pages.json', $enc(array_values($pages)));
        if ($layouts) {
            $zip->addFromString('content/layouts.json', $enc(array_values($layouts)));
        }
        if ($global['colors'] || $global['options']) {
            $zip->addFromString('content/global.json', $enc($global));
        }
        $zip->addFromString('media/index.json', $enc($mediaIndex));
        foreach ($mediaFiles as $entry => $file) {
            if (SnapshotPlan::entryNameSafe($entry)) {
                $zip->addFile($file, $entry);
            }
        }
        if (!$zip->close()) {
            wp_delete_file($path);
            return new \WP_Error('wpos_template_zip', __('Could not write the snapshot file.', 'ai-agent-for-wpos'), ['status' => 500]);
        }
        $size = (int) filesize($path);
        if ($size <= 0 || $size > SnapshotPlan::MAX_ARCHIVE) {
            wp_delete_file($path);
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_TOO_LARGE, __('This site is too large to make a template from.', 'ai-agent-for-wpos'), ['status' => 413]);
        }
        $sha = (string) hash_file('sha256', $path);
        set_transient(SnapshotBuilder::TRANSIENT . $job, ['path' => $path, 'sha256' => $sha, 'size' => $size], SnapshotBuilder::JOB_TTL);
        return ['job' => $job, 'size' => $size, 'sha256' => $sha, 'manifest' => $manifest];
    }

    /** Published, public, password-free pages whose content is a Divi layout (and not another builder's). @return list<array<string,mixed>>|\WP_Error */
    private static function pages() {
        $ids = get_posts([
            'post_type' => 'page', 'post_status' => 'publish', 'has_password' => false, 'posts_per_page' => SnapshotPlan::MAX_POSTS + 1,
            'orderby' => ['menu_order' => 'ASC', 'ID' => 'ASC'], 'fields' => 'ids', 'no_found_rows' => true,
        ]);
        if (count($ids) > SnapshotPlan::MAX_POSTS) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_TOO_MANY, sprintf(
                /* translators: %d: the limit */
                __('This site has more than %d pages to include. Templates are limited to that many.', 'ai-agent-for-wpos'),
                SnapshotPlan::MAX_POSTS
            ), ['status' => 413]);
        }
        $out = [];
        foreach ($ids as $id) {
            $post = get_post($id);
            if (!$post || (string) $post->post_status !== 'publish' || (string) $post->post_password !== '') {
                continue;
            }
            $content = (string) $post->post_content;
            if (!Content::uses($content) && get_post_meta($id, '_et_pb_use_builder', true) !== 'on') {
                continue;
            }
            if (get_post_meta($id, '_elementor_edit_mode', true) === 'builder' || get_post_meta($id, '_bricks_page_content_2', true)) {
                continue;
            }
            $meta = [];
            foreach (array_merge(Plan::FLAGS, ['_et_pb_page_layout', '_et_pb_built_for_post_type', '_wp_page_template', '_et_pb_custom_css']) as $key) {
                $v = get_post_meta($id, $key, true);
                if (is_string($v) && $v !== '' && $v !== 'default') {
                    $meta[$key] = $v;
                }
            }
            $out[] = [
                'id' => (int) $id, 'type' => 'page', 'title' => (string) $post->post_title, 'slug' => (string) $post->post_name,
                'parent' => (int) $post->post_parent, 'menu_order' => (int) $post->menu_order, 'excerpt' => (string) $post->post_excerpt,
                'content' => $content, 'meta' => $meta,
            ];
        }
        return $out;
    }

    /** The Divi Library items (global modules) the content points at, and the ones those use. @param string[] $contents @return list<array<string,mixed>> */
    private static function layouts(array $contents): array {
        $out  = [];
        $seen = [];
        $wave = $contents;
        for ($depth = 0; $depth < 3 && $wave; $depth++) {
            $next = [];
            foreach ($wave as $content) {
                foreach (Content::refs($content) as $ref) {
                    if (isset($seen[$ref]) || count($out) >= Plan::MAX_LAYOUTS) {
                        continue;
                    }
                    $seen[$ref] = true;
                    $p = get_post($ref);
                    if (!$p || $p->post_type !== 'et_pb_layout' || $p->post_status !== 'publish') {
                        continue;
                    }
                    $terms = [];
                    foreach (Plan::TAXONOMIES as $tax) {
                        if (taxonomy_exists($tax)) {
                            $names = wp_get_post_terms($ref, $tax, ['fields' => 'names']);
                            if (is_array($names) && $names) {
                                $terms[$tax] = array_values(array_map('strval', $names));
                            }
                        }
                    }
                    $out[]  = ['id' => (int) $ref, 'title' => (string) $p->post_title, 'content' => (string) $p->post_content, 'terms' => $terms];
                    $next[] = (string) $p->post_content;
                }
            }
            $wave = $next;
        }
        return $out;
    }

    /** The design: the global colours the layouts use, and the theme-option allowlist. @param string[] $contents @return array{colors:array,options:array} */
    private static function globalDesign(array $contents): array {
        $used = [];
        foreach ($contents as $c) {
            if (preg_match_all('/\bgcid-[a-z0-9-]{1,40}\b/', $c, $m)) {
                foreach ($m[0] as $id) {
                    $used[$id] = true;
                }
            }
        }
        $colors = [];
        $data   = get_option('et_global_data', []);
        $all    = is_array($data) && isset($data['global_colors']) && is_array($data['global_colors']) ? $data['global_colors'] : [];
        foreach ($all as $id => $entry) {
            if (isset($used[$id]) && is_array($entry)) {
                $colors[(string) $id] = $entry;
            }
        }
        $options = [];
        $theme   = get_option('et_divi', []);
        if (is_array($theme)) {
            foreach (Plan::THEME_OPTIONS as $k) {
                if (isset($theme[$k]) && (is_string($theme[$k]) || is_int($theme[$k])) && $theme[$k] !== '') {
                    $options[$k] = (string) $theme[$k];
                }
            }
        }
        return Plan::importableGlobal(['colors' => $colors, 'options' => $options]);
    }

    /**
     * The media the layouts use, within the limits.
     *
     * @param string[] $urls
     * @return array{0:list<array<string,mixed>>,1:array<string,string>,2:int}
     */
    private static function collectMedia(array $urls, string $uploadsUrl): array {
        $byId = [];
        foreach ($urls as $u) {
            $id = (int) attachment_url_to_postid(Blocks::onThisSite($u, $uploadsUrl));
            if ($id > 0) {
                $byId[$id][] = $u;
            }
        }
        $index = [];
        $files = [];
        $total = 0;
        foreach ($byId as $id => $found) {
            if (count($files) >= SnapshotPlan::MAX_MEDIA_FILES) {
                break;
            }
            $file = get_attached_file($id);
            $mime = (string) get_post_mime_type($id);
            if (!$file || !is_file($file)) {
                continue;
            }
            $bytes = (int) filesize($file);
            if (!SnapshotPlan::mediaAllowed($mime, $bytes) || $total + $bytes > SnapshotPlan::MAX_MEDIA_TOTAL) {
                continue;
            }
            $name  = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($file));
            $entry = 'media/' . $id . '-' . $name;
            $files[$entry] = $file;
            $total += $bytes;
            $main    = (string) wp_get_attachment_url($id);
            $index[] = [
                'id' => $id, 'file' => $entry, 'mime' => $mime, 'bytes' => $bytes, 'alt' => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
                'url' => $main, 'urls' => array_slice(array_values(array_unique(array_filter(array_merge([$main], $found)))), 0, 12),
            ];
        }
        return [$index, $files, $total];
    }
}
