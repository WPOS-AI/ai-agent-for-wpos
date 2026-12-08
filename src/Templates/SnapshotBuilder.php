<?php
/**
 * Builds a template snapshot: a zip of this site's published pages, the builder's global styles and the media they use.
 *
 * What goes in is decided by SnapshotPlan (a list, never a copy of the site with the sensitive parts taken out). The archive
 * is built to disk in the protected transfer work directory and streamed from there, never held in a REST body: the same
 * rule, for the same reason, as every other archive this plugin makes (Chat\Transfer\Archive).
 *
 *   manifest.json          what it is: format, builder and its version, required plugins, counts
 *   content/pages.json     the pages: title, slug, order, content, and the whitelisted builder meta
 *   content/kit.json       the builder's global styles (colours, typography)
 *   content/theme.json     the active theme, its customizer settings (filtered), the home page, the logo and site icon ids
 *   media/index.json       the media the pages use: id, file, type, alt text
 *   media/<id>-<name>      those files
 *
 * It never reads users, options, comments, orders or credentials. It is asked for by the WPOS backend only (the site's MCP
 * key), and the backend scans what it receives before anything is listed.
 *
 * @package WPOS
 */

namespace WPOS\Templates;

use WPOS\Chat\Transfer\Archive;

if (!defined('ABSPATH')) {
    exit;
}

final class SnapshotBuilder {

    const JOB_TTL = HOUR_IN_SECONDS;
    const TRANSIENT = 'wpos_tpl_snap_';

    /**
     * Build a snapshot. Returns the job (to download it by), its size and checksum, and its manifest; or a WP_Error that the
     * backend shows the creator in words.
     *
     * @return array{job:string,size:int,sha256:string,manifest:array<string,mixed>}|\WP_Error
     */
    public static function build() {
        if (!class_exists('ZipArchive')) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_NO_ZIP, __('This site cannot build zip files (the PHP zip extension is missing).', 'ai-agent-for-wpos'), ['status' => 501]);
        }
        if (!defined('ELEMENTOR_VERSION')) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_NO_BUILDER, __('Elementor is not active on this site. Templates are made from Elementor sites for now.', 'ai-agent-for-wpos'), ['status' => 409]);
        }
        $dir = Archive::workDir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        self::sweep($dir);

        $posts = self::collectPosts();
        if (is_wp_error($posts)) {
            return $posts;
        }
        $built = array_filter($posts, static fn($p) => isset($p['meta']['_elementor_data']));
        if (!$built) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_TEMPLATE_EMPTY, __('No published page on this site is built with Elementor, so there is nothing to make a template from.', 'ai-agent-for-wpos'), ['status' => 422]);
        }

        $kit   = self::kit();
        $theme = self::theme($posts);
        // The custom widgets the pages use travel with them (a page only names its widgets), and so do the images they point at.
        [$widgets, $widgetsMissing, $widgetMedia] = self::collectWidgets($built);
        // The design the widgets read from this site (colours, fonts), as plain values: the creator's own look travels with the template.
        [$design, $fontFiles] = self::collectDesign($built, $widgets);
        [$mediaIndex, $mediaFiles, $mediaBytes] = self::collectMedia($posts, $kit, array_merge(array_filter([(int) $theme['logo'], (int) $theme['site_icon']]), array_keys($widgetMedia)), $widgetMedia);

        $active = [];
        foreach ((array) get_option('active_plugins', []) as $file) {
            $slug = strtok((string) $file, '/');
            if ($slug !== false && $slug !== '') {
                $active[$slug] = '';
            }
        }
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        foreach (get_plugins() as $file => $data) {
            $slug = strtok((string) $file, '/');
            if ($slug !== false && isset($active[$slug])) {
                $active[$slug] = (string) ($data['Version'] ?? '');
            }
        }
        $manifest = SnapshotPlan::manifest(
            (string) get_bloginfo('version'),
            (string) ELEMENTOR_VERSION,
            defined('WPOS_VERSION') ? (string) WPOS_VERSION : '',
            SnapshotPlan::requiredPlugins($active, self::usesWoo($posts)),
            count($posts),
            count($mediaFiles),
            $mediaBytes,
            $theme,
            count($widgets),
            count($design['tokens'])
        );

        $job  = bin2hex(random_bytes(16));
        $path = $dir . '/template-' . $job . '.zip';
        $zip  = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            return new \WP_Error('wpos_template_zip', __('Could not create the snapshot file.', 'ai-agent-for-wpos'), ['status' => 500]);
        }
        $zip->addFromString('manifest.json', wp_json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->addFromString('content/pages.json', wp_json_encode(array_values($posts), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->addFromString('content/kit.json', wp_json_encode(['settings' => $kit], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->addFromString('content/theme.json', wp_json_encode($theme, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->addFromString('content/design.json', wp_json_encode($design, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        foreach ($fontFiles as $entry => $file) {
            if (SnapshotPlan::entryNameSafe($entry)) {
                $zip->addFile($file, $entry);
            }
        }
        $zip->addFromString('content/widgets.json', wp_json_encode(['widgets' => $widgets, 'missing' => $widgetsMissing], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->addFromString('media/index.json', wp_json_encode($mediaIndex, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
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
        set_transient(self::TRANSIENT . $job, ['path' => $path, 'sha256' => $sha, 'size' => $size], self::JOB_TTL);

        return ['job' => $job, 'size' => $size, 'sha256' => $sha, 'manifest' => $manifest];
    }

    /** The file for a job, or null (unknown, expired, or already discarded). */
    public static function pathFor(string $job): ?string {
        if (!SnapshotPlan::jobIdValid($job)) {
            return null;
        }
        $meta = get_transient(self::TRANSIENT . $job);
        if (!is_array($meta) || empty($meta['path']) || !is_string($meta['path'])) {
            return null;
        }
        $dir = Archive::workDir();
        if (is_wp_error($dir)) {
            return null;
        }
        // Only a file this class made, in the work directory, ever leaves.
        $real = realpath($meta['path']);
        if ($real === false || strpos($real, realpath($dir) . DIRECTORY_SEPARATOR) !== 0 || basename($real) !== 'template-' . $job . '.zip') {
            return null;
        }
        return $real;
    }

    /** Delete a job's file. True when there was one. */
    public static function discard(string $job): bool {
        $path = self::pathFor($job);
        delete_transient(self::TRANSIENT . $job);
        return $path !== null && \WPOS\Support\Files::delete($path);
    }

    /** Snapshots the backend never collected are removed after an hour. */
    private static function sweep(string $dir): void {
        foreach ((array) glob($dir . '/template-*.zip') as $file) {
            if (is_file($file) && filemtime($file) < time() - self::JOB_TTL) {
                wp_delete_file($file);
            }
        }
    }

    /**
     * The pages, as arrays: only what SnapshotPlan allows.
     *
     * @return list<array<string,mixed>>|\WP_Error
     */
    private static function collectPosts() {
        $ids = get_posts([
            'post_type'      => SnapshotPlan::POST_TYPES,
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
            if (!$post) {
                continue;
            }
            $facts = ['status' => (string) $post->post_status, 'password' => (string) $post->post_password, 'type' => (string) $post->post_type];
            if (!SnapshotPlan::postAllowed($facts)) {
                continue;
            }
            $meta = [];
            foreach (SnapshotPlan::META_KEYS as $key) {
                $value = get_post_meta($id, $key, true);
                if ($value !== '' && $value !== null && $value !== false) {
                    $meta[$key] = $value;
                }
            }
            $out[] = [
                'id'         => (int) $id,
                'type'       => (string) $post->post_type,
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

    /** The builder's global styles: the active kit's page settings, and nothing else of it. @return array<string,mixed> */
    private static function kit(): array {
        $id = (int) get_option('elementor_active_kit', 0);
        if ($id <= 0) {
            return [];
        }
        $settings = get_post_meta($id, '_elementor_page_settings', true);
        return is_array($settings) ? $settings : [];
    }

    /**
     * The theme part: the active theme, its customizer settings (filtered by SnapshotPlan), and which page is the home page.
     *
     * @param list<array<string,mixed>> $posts the pages going into the snapshot (the home page is named by its slug only if it is one of them)
     * @return array<string,mixed>
     */
    private static function theme(array $posts): array {
        $theme  = wp_get_theme();
        $mods   = SnapshotPlan::themeMods(get_theme_mods());
        $front  = (string) get_option('show_on_front', 'posts');
        $slug   = '';
        $frontId = (int) get_option('page_on_front', 0);
        if ($front === 'page' && $frontId > 0) {
            foreach ($posts as $p) {
                if ((int) $p['id'] === $frontId) {
                    $slug = (string) $p['slug'];
                    break;
                }
            }
        }
        return SnapshotPlan::theme(
            (string) $theme->get_stylesheet(),
            (string) $theme->get_template(),
            (string) $theme->get('Name'),
            (string) $theme->get('Version'),
            $mods,
            $front,
            $slug,
            (int) ($mods['custom_logo'] ?? 0),
            (int) get_option('site_icon', 0)
        );
    }

    /**
     * The media the pages, the kit and the theme (logo, site icon) use, within the limits.
     *
     * @param list<array<string,mixed>> $posts
     * @param array<string,mixed>       $kit
     * @param int[]                     $extraIds attachments the theme and the widgets name
     * @param array<int,list<string>>   $urlsById the addresses a widget's markup uses for an attachment (they can differ from its own: another host, a resized copy)
     * @return array{0:list<array<string,mixed>>,1:array<string,string>,2:int} index, entry => file on disk, total bytes
     */
    private static function collectMedia(array $posts, array $kit, array $extraIds = [], array $urlsById = []): array {
        $ids = [];
        foreach ($posts as $p) {
            $data = isset($p['meta']['_elementor_data']) ? json_decode((string) $p['meta']['_elementor_data'], true) : null;
            foreach (SnapshotPlan::mediaIds($data, (string) $p['content']) as $id) {
                $ids[$id] = true;
            }
        }
        foreach (SnapshotPlan::mediaIds($kit) as $id) {
            $ids[$id] = true;
        }
        foreach ($extraIds as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = true;
            }
        }
        $index = [];
        $files = [];
        $total = 0;
        foreach (array_keys($ids) as $id) {
            if (count($files) >= SnapshotPlan::MAX_MEDIA_FILES) {
                break;
            }
            $file = get_attached_file((int) $id);
            $mime = (string) get_post_mime_type((int) $id);
            if (!$file || !is_file($file)) {
                continue;
            }
            $bytes = (int) filesize($file);
            if (!SnapshotPlan::mediaAllowed($mime, $bytes) || $total + $bytes > SnapshotPlan::MAX_MEDIA_TOTAL) {
                continue;
            }
            $name  = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($file));
            $entry = 'media/' . (int) $id . '-' . $name;
            $files[$entry] = $file;
            $total += $bytes;
            $index[] = [
                'id'    => (int) $id,
                'file'  => $entry,
                'mime'  => $mime,
                'bytes' => $bytes,
                'alt'   => (string) get_post_meta((int) $id, '_wp_attachment_image_alt', true),
                // where it lived here: a custom widget names its images by address, and the importer swaps these for the new ones
                'url'   => (string) wp_get_attachment_url((int) $id),
                'urls'  => array_slice(array_values(array_unique(array_filter(array_merge([(string) wp_get_attachment_url((int) $id)], $urlsById[(int) $id] ?? [])))), 0, 12),
            ];
        }
        return [$index, $files, $total];
    }

    /**
     * The custom widgets the Elementor pages use, as they travel; the names that could not be sent (not found here, or too large); and, for
     * each attachment the widgets' own markup points at, the addresses the markup uses for it.
     *
     * @param array<int,array<string,mixed>> $pages
     * @return array{0:list<array<string,mixed>>,1:list<string>,2:array<int,list<string>>}
     */
    private static function collectWidgets(array $pages): array {
        $names = [];
        foreach ($pages as $p) {
            $data = isset($p['meta']['_elementor_data']) ? json_decode((string) $p['meta']['_elementor_data'], true) : null;
            SnapshotPlan::widgetNames($data, $names);
        }
        $out     = [];
        $missing = [];
        $media   = [];
        $repo    = new \WPOS\Database\WidgetRepository();
        foreach (array_keys($names) as $name) {
            if (count($out) >= SnapshotPlan::MAX_WIDGETS) {
                $missing[] = $name;
                continue;
            }
            // the table is asked first, so a widget deleted behind a cache is not exported
            $def = $repo->nameExists($name) ? $repo->findByName($name) : null;
            if ($def === null || !$def->isActive()) {
                $missing[] = $name;
                continue;
            }
            $entry = SnapshotPlan::widgetEntry([
                'name'            => $def->getName(),
                'title'           => $def->getTitle(),
                'icon'            => $def->getIcon(),
                'html'            => $def->getHtmlTemplate(),
                'css'             => $def->getCssTemplate(),
                'js'              => $def->getJsTemplate(),
                'controls'        => $def->getControls(),
                'options'         => $def->getOptions(),
                'has_data_source' => !empty($def->getDataSourceConfig()),
            ]);
            if ($entry === null) {
                $missing[] = $name;
                continue;
            }
            $out[] = $entry;
            // The images the markup points at, by address. The host in an address may not be this site's present one (a tunnel, an old
            // domain), so the file is found by its path under uploads, in THIS site's media library: an address is never fetched.
            $text = $entry['templates']['html'] . "\n" . $entry['templates']['css'] . "\n" . $entry['templates']['js'];
            if (preg_match_all('~(?:https?://[^\s"\'()<>\\\\]+?)?/wp-content/uploads/([^\s"\'()<>\\\\?#]+)~', $text, $hits, PREG_SET_ORDER)) {
                foreach ($hits as $hit) {
                    // a resized copy (photo-300x200.jpg) names the original
                    $rel = preg_replace('/-\d{1,5}x\d{1,5}(\.[A-Za-z0-9]+)$/', '$1', rawurldecode($hit[1]));
                    $id  = self::attachmentByPath((string) $rel);
                    if ($id > 0) {
                        $media[$id][] = $hit[0];
                    }
                }
            }
        }
        return [$out, $missing, array_map(static fn($urls) => array_values(array_unique($urls)), $media)];
    }

    /**
     * The design tokens the widgets and pages read, with their values on THIS site, and the fonts they name. The values are read from what
     * the site prints in its own <head> (what a visitor's browser gets), as plain text: nothing here runs a snippet that was not
     * already running on every page view, and nothing of it is copied but plain values, Google Fonts addresses and font files.
     *
     * @param array<int,array<string,mixed>> $pages
     * @param list<array<string,mixed>>      $widgets
     * @return array{0:array<string,mixed>,1:array<string,string>} design, font file entry => file on disk
     */
    private static function collectDesign(array $pages, array $widgets): array {
        $design = ['tokens' => [], 'fonts' => ['families' => [], 'links' => [], 'faces' => []]];
        $refs   = [];
        foreach ($widgets as $w) {
            $t = $w['templates'];
            foreach (SnapshotPlan::varNames($t['html'] . "\n" . $t['css'] . "\n" . $t['js']) as $n) {
                $refs[$n] = true;
            }
        }
        foreach ($pages as $p) {
            foreach (SnapshotPlan::varNames((string) ($p['meta']['_elementor_data'] ?? '') . "\n" . (string) $p['content']) as $n) {
                $refs[$n] = true;
            }
        }
        if (!$refs) {
            return [$design, []];
        }
        $head = self::headMarkup();
        $css  = preg_match_all('~<style[^>]*>(.*?)</style>~is', $head, $styles) ? implode("\n", $styles[1]) : '';
        $tokens = SnapshotPlan::rootTokens($css, array_keys($refs));
        // a token can be built from other tokens: take those too (twice over is plenty)
        for ($i = 0; $i < 2; $i++) {
            $more = [];
            foreach ($tokens as $v) {
                foreach (SnapshotPlan::varNames($v) as $n) {
                    if (!isset($tokens[$n])) {
                        $more[$n] = true;
                    }
                }
            }
            if (!$more) {
                break;
            }
            $tokens += SnapshotPlan::rootTokens($css, array_keys($more));
        }
        $tokens   = array_slice($tokens, 0, SnapshotPlan::MAX_TOKENS, true);
        $families = [];
        foreach ($tokens as $name => $value) {
            if (preg_match('/font|family/i', $name) === 1) {
                foreach (SnapshotPlan::fontFamilies($value) as $f) {
                    $families[$f] = true;
                }
            }
        }
        // and the families a widget's own CSS names outright (Elementor loads those for the creator's site by itself; here nothing would)
        foreach ($widgets as $w) {
            foreach (SnapshotPlan::cssFontFamilies($w['templates']['css'] . "
" . $w['templates']['html']) as $f) {
                $families[$f] = true;
            }
        }
        $families = array_slice(array_keys($families), 0, 24);

        // fonts served by Google Fonts: the stylesheet address the site itself links or imports
        $links = [];
        if ($families) {
            $urls = [];
            if (preg_match_all('~<link[^>]+href=["\']([^"\']+)["\'][^>]*>~i', $head, $lm)) {
                $urls = array_merge($urls, $lm[1]);
            }
            if (preg_match_all('~@import\s+(?:url\()?["\']?(https://fonts\.googleapis\.com[^"\')\s;]+)~i', $css, $im)) {
                $urls = array_merge($urls, $im[1]);
            }
            foreach ($urls as $u) {
                $link = SnapshotPlan::googleFontLink($u, $families);
                if ($link !== null) {
                    $links[$link] = true;
                }
            }
            // A family no <link> in the head covers (Elementor prints its own only while it renders a page): if Elementor knows it as a
            // Google font, the standard stylesheet address for it. The older css API, which skips a weight the family does not have.
            foreach ($families as $family) {
                $covered = false;
                foreach (array_keys($links) as $l) {
                    $covered = $covered || SnapshotPlan::googleFontLink($l, [$family]) !== null;
                }
                if (!$covered && class_exists('\Elementor\Fonts') && method_exists('\Elementor\Fonts', 'get_font_type') && \Elementor\Fonts::get_font_type($family) === \Elementor\Fonts::GOOGLE) {
                    $link = SnapshotPlan::googleFontLink('https://fonts.googleapis.com/css?family=' . str_replace(' ', '+', $family) . ':300,400,500,600,700,800');
                    if ($link !== null) {
                        $links[$link] = true;
                    }
                }
            }
        }

        // fonts served from this site's own uploads: the files themselves travel
        $faces = [];
        $files = [];
        $uploads = wp_upload_dir();
        $base    = !empty($uploads['basedir']) ? realpath((string) $uploads['basedir']) : false;
        if ($base !== false) {
            foreach (SnapshotPlan::fontFaces($css, $families) as $face) {
                $file = realpath($base . '/' . $face['path']);
                if ($file === false || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
                    continue;
                }
                $bytes = (int) filesize($file);
                if ($bytes <= 0 || $bytes > SnapshotPlan::MAX_FONT_BYTES || !SnapshotPlan::fontSignatureOk((string) file_get_contents($file, false, null, 0, 4), $face['ext'])) {
                    continue;
                }
                $entry = 'fonts/' . (count($files) + 1) . '-' . preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($file));
                $files[$entry] = $file;
                $faces[] = ['family' => $face['family'], 'style' => $face['style'], 'weight' => $face['weight'], 'file' => $entry, 'format' => $face['ext']];
            }
        }
        return [[
            'tokens' => $tokens,
            'fonts'  => ['families' => $families, 'links' => array_slice(array_keys($links), 0, SnapshotPlan::MAX_FONT_LINKS), 'faces' => $faces],
        ], $files];
    }

    /** What this site prints in its <head> (its tokens, its font links), as text. A snippet that fails here would fail on every page view too. */
    private static function headMarkup(): string {
        $level = ob_get_level();
        ob_start();
        try {
            do_action('wp_head');
        } catch (\Throwable $e) {
            // keep what was printed
        }
        while (ob_get_level() > $level + 1) {
            ob_end_clean();
        }
        $html = (string) ob_get_clean();
        return strlen($html) > 3000000 ? substr($html, 0, 3000000) : $html;
    }

    /** The attachment whose file is this path under uploads (2026/11/photo.jpg), or 0. */
    private static function attachmentByPath(string $relative): int {
        if ($relative === '' || strpos($relative, '..') !== false || strlen($relative) > 300) {
            return 0;
        }
        global $wpdb;
        $id = $wpdb->get_var($wpdb->prepare("SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1", $relative));
        return $id ? (int) $id : 0;
    }

    /** Does any page use WooCommerce (its shortcodes or widgets)? @param list<array<string,mixed>> $posts */
    private static function usesWoo(array $posts): bool {
        foreach ($posts as $p) {
            $hay = (string) $p['content'] . (string) ($p['meta']['_elementor_data'] ?? '');
            if (stripos($hay, 'woocommerce') !== false || stripos($hay, '[products') !== false) {
                return true;
            }
        }
        return false;
    }
}
