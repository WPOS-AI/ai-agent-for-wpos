<?php
/**
 * Builds a Gutenberg template snapshot: a zip (see Plan) of this site's published, block-built pages, the reusable blocks they use, a
 * block theme's customised templates and Styles, and the media and fonts those use. The same kind of file as Templates\SnapshotBuilder
 * makes for Elementor, written in manifest format 2. It is read by the WPOS backend, which scans it again before anything is listed.
 *
 * What leaves the site is chosen by Plan and the lists here: published, public, password-free pages; allowlisted meta; media under the
 * size and type limits. Nothing about users, options, comments or orders is read.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Gutenberg;

use WPOS\Chat\Transfer\Archive;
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
        if (!function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_NO_BUILDER, __('Gutenberg is not available on this site.', 'ai-agent-for-wpos'), ['status' => 409]);
        }
        $dir = Archive::workDir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        self::sweep($dir);

        $pages = self::pages();
        if (is_wp_error($pages)) {
            return $pages;
        }
        if (!$pages) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_EMPTY, __('No published page on this site is built with Gutenberg, so there is nothing to make a template from.', 'ai-agent-for-wpos'), ['status' => 422]);
        }
        $up        = wp_upload_dir();
        $uploadsUrl = rtrim((string) $up['baseurl'], '/');
        $templates = self::templates();
        $styles    = self::stylesData();
        $blocks    = self::reusableBlocks(array_merge(array_column($pages, 'content'), array_column($templates, 'content')));

        $all = array_merge(array_column($pages, 'content'), array_column($blocks, 'content'), array_column($templates, 'content'));
        $names = [];
        $ids   = [];
        $urls  = [];
        foreach ($all as $content) {
            $parsed = parse_blocks($content);
            foreach (Blocks::names($parsed) as $n => $c) {
                $names[$n] = ($names[$n] ?? 0) + $c;
            }
            foreach (Blocks::mediaIds($parsed, $uploadsUrl) as $id) {
                $ids[$id] = true;
            }
            foreach (Blocks::uploadUrls($parsed, $uploadsUrl) as $u) {
                $urls[$u] = true;
            }
        }
        foreach (self::styleUrls($styles, $uploadsUrl) as $u) {
            $urls[$u] = true;
        }
        $logoId = (int) get_theme_mod('custom_logo', 0);
        if ($logoId > 0) {
            $ids[$logoId] = true;
        }
        [$mediaIndex, $mediaFiles, $mediaBytes, $fonts, $fontFiles] = self::collectMedia(array_keys($ids), array_keys($urls), $uploadsUrl, (string) $up['basedir']);
        $stylesOut = ['version' => 3, 'settings' => $styles['settings'], 'styles' => $styles['styles'], 'fonts' => $fonts];

        $theme      = wp_get_theme();
        $stylesheet = (string) get_stylesheet();
        $globals    = ['content/pages.json'];
        if ($blocks) {
            $globals[] = 'content/blocks.json';
        }
        if ($templates) {
            $globals[] = 'content/templates.json';
        }
        if ($styles['settings'] || $styles['styles']) {
            $globals[] = 'content/global-styles.json';
        }
        $manifest = [
            'format'           => Plan::FORMAT,
            'builder'          => Plan::BUILDER,
            'builder_version'  => (string) get_bloginfo('version'),
            'flavor'           => self::isBlockTheme() ? 'block-theme' : 'classic-theme',
            'wp_version'       => (string) get_bloginfo('version'),
            'plugin_version'   => defined('WPOS_VERSION') ? (string) WPOS_VERSION : '',
            'required_plugins' => self::requiredPlugins(Blocks::nonCore($names)),
            'globals'          => $globals,
            'counts'           => ['pages' => count($pages), 'media' => count($mediaFiles), 'widgets' => 0, 'design' => 0, 'blocks' => count($blocks), 'templates' => count($templates), 'styles' => ($styles['settings'] || $styles['styles']) ? 1 : 0, 'fonts' => count($fontFiles)],
            'media_bytes'      => $mediaBytes,
            'blocks_used'      => array_slice(array_map(static fn($n) => mb_substr((string) $n, 0, 80), Blocks::nonCore($names)), 0, 60),
            'theme'            => ['stylesheet' => mb_substr($stylesheet, 0, 80), 'name' => mb_substr((string) $theme->get('Name'), 0, 80), 'version' => mb_substr((string) $theme->get('Version'), 0, 20)],
        ];
        if (preg_match(ManifestValidator::SLUG, $stylesheet) === 1) {
            $manifest['required_theme'] = $stylesheet;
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
        if ($blocks) {
            $zip->addFromString('content/blocks.json', $enc(array_values($blocks)));
        }
        if ($templates) {
            $zip->addFromString('content/templates.json', $enc(array_values($templates)));
        }
        if ($styles['settings'] || $styles['styles']) {
            $zip->addFromString('content/global-styles.json', $enc($stylesOut));
        }
        $zip->addFromString('media/index.json', $enc($mediaIndex));
        foreach ($mediaFiles + $fontFiles as $entry => $file) {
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

    private static function isBlockTheme(): bool {
        return function_exists('wp_is_block_theme') && wp_is_block_theme();
    }

    /** Snapshots the backend never collected are removed after an hour. */
    private static function sweep(string $dir): void {
        foreach ((array) glob($dir . '/template-*.zip') as $file) {
            if (is_file($file) && filemtime($file) < time() - SnapshotBuilder::JOB_TTL) {
                wp_delete_file($file);
            }
        }
    }

    /**
     * Published, public, password-free pages built with the block editor (not with another builder).
     *
     * @return list<array<string,mixed>>|\WP_Error
     */
    private static function pages() {
        $ids = get_posts([
            'post_type'      => 'page',
            'post_status'    => 'publish',
            'has_password'   => false,
            'posts_per_page' => SnapshotPlan::MAX_POSTS + 1,
            'orderby'        => ['menu_order' => 'ASC', 'ID' => 'ASC'],
            'fields'         => 'ids',
            'no_found_rows'  => true,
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
            if (!$post || (string) $post->post_status !== 'publish' || (string) $post->post_password !== '' || !has_blocks((string) $post->post_content)) {
                continue;
            }
            // a page another builder owns is that builder's to share
            if (get_post_meta($id, '_elementor_edit_mode', true) === 'builder' || get_post_meta($id, '_et_pb_use_builder', true) === 'on' || get_post_meta($id, '_bricks_page_content_2', true)) {
                continue;
            }
            $meta = [];
            $tpl  = get_post_meta($id, '_wp_page_template', true);
            if (is_string($tpl) && $tpl !== '' && $tpl !== 'default') {
                $meta['_wp_page_template'] = $tpl;
            }
            $out[] = [
                'id'         => (int) $id,
                'type'       => 'page',
                'title'      => (string) $post->post_title,
                'slug'       => (string) $post->post_name,
                'parent'     => (int) $post->post_parent,
                'menu_order' => (int) $post->menu_order,
                'excerpt'    => (string) $post->post_excerpt,
                'content'    => (string) $post->post_content,
                'meta'       => $meta,
            ];
        }
        return $out;
    }

    /**
     * The reusable blocks the given markup uses, and the ones those use (three levels).
     *
     * @param string[] $contents
     * @return list<array<string,mixed>>
     */
    private static function reusableBlocks(array $contents): array {
        $out  = [];
        $seen = [];
        $wave = $contents;
        for ($depth = 0; $depth < 3 && $wave; $depth++) {
            $next = [];
            foreach ($wave as $content) {
                foreach (Blocks::refs(parse_blocks($content)) as $ref) {
                    if (isset($seen[$ref]) || count($out) >= Plan::MAX_BLOCKS) {
                        continue;
                    }
                    $seen[$ref] = true;
                    $p = get_post($ref);
                    if (!$p || $p->post_type !== 'wp_block' || $p->post_status !== 'publish') {
                        continue;
                    }
                    $meta = [];
                    $sync = get_post_meta($ref, 'wp_pattern_sync_status', true);
                    if ($sync === 'unsynced') {
                        $meta['wp_pattern_sync_status'] = 'unsynced';
                    }
                    $out[]  = ['id' => (int) $ref, 'title' => (string) $p->post_title, 'slug' => (string) $p->post_name, 'content' => (string) $p->post_content, 'meta' => $meta];
                    $next[] = (string) $p->post_content;
                }
            }
            $wave = $next;
        }
        return $out;
    }

    /** A block theme's customised templates and template parts (the ones saved in the database for the active theme). @return list<array<string,mixed>> */
    private static function templates(): array {
        if (!self::isBlockTheme()) {
            return [];
        }
        $out = [];
        foreach (Plan::TEMPLATE_TYPES as $type) {
            $ids = get_posts([
                'post_type'      => $type,
                'post_status'    => 'publish',
                'posts_per_page' => Plan::MAX_TEMPLATES,
                'fields'         => 'ids',
                'no_found_rows'  => true,
                'tax_query'      => [['taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => (string) get_stylesheet()]],
            ]);
            foreach ($ids as $id) {
                $p = get_post($id);
                if (!$p || count($out) >= Plan::MAX_TEMPLATES) {
                    continue;
                }
                $area = '';
                if ($type === 'wp_template_part') {
                    $terms = wp_get_post_terms($id, 'wp_template_part_area', ['fields' => 'names']);
                    $area  = is_array($terms) && $terms ? strtolower((string) $terms[0]) : '';
                }
                $out[] = ['id' => (int) $id, 'type' => $type, 'slug' => (string) $p->post_name, 'title' => (string) $p->post_title, 'content' => (string) $p->post_content, 'area' => $area];
            }
        }
        return $out;
    }

    /** The site's Styles customisations for the active theme (what the Site Editor saved). @return array{settings:array,styles:array} */
    public static function stylesData(): array {
        $none = ['settings' => [], 'styles' => []];
        $ids  = get_posts([
            'post_type'      => 'wp_global_styles',
            'post_status'    => 'publish',
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'tax_query'      => [['taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => (string) get_stylesheet()]],
        ]);
        if (!$ids) {
            return $none;
        }
        $data = json_decode((string) get_post_field('post_content', $ids[0]), true);
        if (!is_array($data)) {
            return $none;
        }
        return [
            'settings' => isset($data['settings']) && is_array($data['settings']) ? $data['settings'] : [],
            'styles'   => isset($data['styles']) && is_array($data['styles']) ? $data['styles'] : [],
        ];
    }

    /** Addresses under the uploads address inside the Styles (a background image, a font file). @return string[] */
    private static function styleUrls(array $styles, string $uploadsUrl): array {
        $found = [];
        $path  = Blocks::uploadsPath($uploadsUrl);
        $walk  = static function ($node) use (&$walk, &$found, $path): void {
            if (is_string($node)) {
                if ($path !== '' && strpos($node, $path . '/') !== false && preg_match_all('#https?://[^/\s"\'<>)\\\\,]+' . preg_quote($path, '#') . '/[^\s"\'<>)\\\\,]+#', $node, $m)) {
                    foreach ($m[0] as $u) {
                        $found[$u] = true;
                    }
                }
            } elseif (is_array($node)) {
                foreach ($node as $v) {
                    $walk($v);
                }
            }
        };
        $walk($styles);
        return array_keys($found);
    }

    /**
     * The media and the fonts the markup and the Styles use, within the limits.
     *
     * @param int[]    $ids
     * @param string[] $urls
     * @return array{0:list<array<string,mixed>>,1:array<string,string>,2:int,3:list<array<string,string>>,4:array<string,string>}
     *         media index, media entry => file, media bytes, fonts (entry/url/ext), font entry => file
     */
    private static function collectMedia(array $ids, array $urls, string $uploadsUrl, string $basedir): array {
        $byId = [];
        foreach ($ids as $id) {
            if ((int) $id > 0) {
                $byId[(int) $id] = [];
            }
        }
        $fontUrls = [];
        foreach ($urls as $u) {
            $ext = strtolower((string) pathinfo((string) wp_parse_url($u, PHP_URL_PATH), PATHINFO_EXTENSION));
            if (in_array($ext, ['woff', 'woff2', 'ttf', 'otf'], true)) {
                $fontUrls[$u] = $ext;
                continue;
            }
            // the library knows an address by this site's own uploads address, so ask with that (the content may have been written with another host)
            $id = (int) attachment_url_to_postid(Blocks::onThisSite($u, $uploadsUrl));
            if ($id > 0) {
                $byId[$id][] = $u;
            }
        }
        $index = [];
        $files = [];
        $total = 0;
        foreach ($byId as $id => $sizedUrls) {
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
                'id'    => $id,
                'file'  => $entry,
                'mime'  => $mime,
                'bytes' => $bytes,
                'alt'   => (string) get_post_meta($id, '_wp_attachment_image_alt', true),
                'url'   => $main,
                'urls'  => array_slice(array_values(array_unique(array_filter(array_merge([$main], $sizedUrls)))), 0, 12),
            ];
        }
        $fonts     = [];
        $fontFiles = [];
        $n         = 0;
        foreach ($fontUrls as $url => $ext) {
            if ($n >= Plan::MAX_FONTS) {
                break;
            }
            $rel  = ltrim(substr(Blocks::onThisSite($url, $uploadsUrl), strlen($uploadsUrl)), '/');
            $path = realpath($basedir . '/' . rawurldecode(strtok($rel, '?#') ?: ''));
            $base = realpath($basedir);
            if ($path === false || $base === false || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
                continue;
            }
            $bytes = (int) filesize($path);
            $head  = (string) file_get_contents($path, false, null, 0, 4);
            if ($bytes <= 0 || $bytes > SnapshotPlan::MAX_FONT_BYTES || !SnapshotPlan::fontSignatureOk($head, $ext)) {
                continue;
            }
            $n++;
            $entry = 'fonts/' . $n . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($path));
            $fontFiles[$entry] = $path;
            $fonts[] = ['file' => $entry, 'url' => $url, 'ext' => $ext];
        }
        return [$index, $files, $total, $fonts, $fontFiles];
    }

    /**
     * The active plugins the non-core blocks used come from: a plugin whose folder is the block's namespace or starts with it.
     *
     * @param string[] $nonCore block names
     * @return list<array{slug:string,name:string,min_version:string}>
     */
    private static function requiredPlugins(array $nonCore): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $active = array_flip((array) get_option('active_plugins', []));
        $out    = [];
        foreach (get_plugins() as $file => $data) {
            if (!isset($active[$file])) {
                continue;
            }
            $slug = (string) strtok((string) $file, '/');
            foreach ($nonCore as $block) {
                $ns = (string) strtok($block, '/');
                if ($ns !== '' && ($slug === $ns || strpos($slug, $ns . '-') === 0) && preg_match(ManifestValidator::SLUG, $slug) === 1) {
                    $out[$slug] = ['slug' => $slug, 'name' => mb_substr((string) ($data['Name'] ?? $slug), 0, 80), 'min_version' => mb_substr((string) ($data['Version'] ?? ''), 0, 20)];
                    break;
                }
            }
        }
        return array_slice(array_values($out), 0, 20);
    }
}
