<?php
/**
 * Applies a Gutenberg template snapshot to this site: a preview (nothing written) or an import. The counterpart of Templates\ApplyRunner
 * for manifest format 2, builder "gutenberg". The rules it keeps are the same ones:
 *   - pages come in as NEW DRAFTS, never over an existing page; a slug the site has gets -2, -3
 *   - media comes in as NEW attachments; ids and upload addresses in the block markup are pointed at them, nothing else is touched
 *   - reusable blocks come in as new blocks; a page's reference is pointed at the new one, and a reference to one that did not come
 *     is removed (it would otherwise name some other post here)
 *   - what changes the LIVE site is opt-in and backed up: the block theme's customised templates, and the Styles
 *   - markup that holds a script, a javascript: address, an inline event handler or an embedded object is never written
 *   - one apply at a time, and the same idempotency key answers with the same result
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Gutenberg;

use WPOS\Chat\Transfer\Archive;
use WPOS\Templates\ApplyPlan;
use WPOS\Templates\ApplyRunner;
use WPOS\Templates\Builders\ManifestValidator;
use WPOS\Templates\SnapshotPlan;

if (!defined('ABSPATH')) {
    exit;
}

final class Importer {

    /**
     * @param string             $body    the zip
     * @param string             $mode    'preview' | 'apply'
     * @param array<string,bool> $options Plan::options()
     * @param string             $jobKey  ApplyPlan::jobKey() ('' for a preview)
     * @return array<string,mixed>|\WP_Error
     */
    public static function handle(string $body, string $mode, array $options, string $jobKey) {
        if (!class_exists('ZipArchive')) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_NO_ZIP, __('This site cannot read zip files (the PHP zip extension is missing).', 'ai-agent-for-wpos'), ['status' => 501]);
        }
        if ($body === '' || strlen($body) > Plan::MAX_ARCHIVE) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_SIZE, __('The template file is empty or too large to apply.', 'ai-agent-for-wpos'), ['status' => 413]);
        }
        $dir = Archive::workDir();
        if (is_wp_error($dir)) {
            return $dir;
        }
        $path = $dir . '/apply-' . bin2hex(random_bytes(12)) . '.zip';
        if (file_put_contents($path, $body) === false) {
            return new \WP_Error('wpos_apply_write', __('Could not store the template file to read it.', 'ai-agent-for-wpos'), ['status' => 500]);
        }
        $zip    = new \ZipArchive();
        $opened = false;
        try {
            if ($zip->open($path) !== true) {
                return new \WP_Error('wpos_apply_unreadable', __('The template file is not a valid archive.', 'ai-agent-for-wpos'), ['status' => 422]);
            }
            $opened   = true;
            $snapshot = self::read($zip);
            if (is_wp_error($snapshot)) {
                return $snapshot;
            }
            $preview = self::preview($snapshot, $options);
            if ($mode === 'preview') {
                return $preview;
            }
            return self::apply($snapshot, $zip, $options, $jobKey, $preview);
        } finally {
            if ($opened) {
                $zip->close();
            }
            wp_delete_file($path);
        }
    }

    /** @return array<string,mixed>|\WP_Error */
    private static function read(\ZipArchive $zip) {
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $s = $zip->statIndex($i);
            if ($s === false) {
                return new \WP_Error('wpos_apply_unreadable', __('The template file could not be read.', 'ai-agent-for-wpos'), ['status' => 422]);
            }
            $entries[] = ['name' => (string) $s['name'], 'size' => (int) $s['size'], 'comp' => (int) $s['comp_size']];
        }
        $problem = Plan::archiveProblem($entries);
        if ($problem !== null) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_ARCHIVE_PREFIX . $problem, __('The template file is not in the expected format, so nothing was applied.', 'ai-agent-for-wpos'), ['status' => 422]);
        }
        $json = static function (string $name) use ($zip) {
            $text = $zip->getFromName($name);
            return $text === false ? null : json_decode($text, true);
        };
        $manifest = $json('manifest.json');
        $pages    = $json('content/pages.json');
        if (!is_array($manifest) || ManifestValidator::problems($manifest) || ($manifest['builder'] ?? '') !== Plan::BUILDER || !is_array($pages)) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_FORMAT, __('The template was made in a format this plugin does not know. Update the WPOS plugin and try again.', 'ai-agent-for-wpos'), ['status' => 422]);
        }
        $sizes = [];
        foreach ($entries as $e) {
            $sizes[$e['name']] = $e['size'];
        }
        return [
            'manifest'  => $manifest,
            'pages'     => Plan::importablePages($pages),
            'blocks'    => Plan::importableBlocks($json('content/blocks.json')),
            'templates' => Plan::importableTemplates($json('content/templates.json')),
            'styles'    => Plan::importableStyles($json('content/global-styles.json'), $sizes),
            'media'     => self::mediaEntries($json('media/index.json'), $sizes),
        ];
    }

    /** @param mixed $index @param array<string,int> $sizes @return list<array<string,mixed>> */
    private static function mediaEntries($index, array $sizes): array {
        $out = [];
        foreach (is_array($index) ? $index : [] as $m) {
            if (!is_array($m) || !isset($m['id'], $m['file'], $m['mime']) || !is_int($m['id']) || !is_string($m['file']) || !is_string($m['mime'])) {
                continue;
            }
            if (!isset($sizes[$m['file']]) || !Plan::entryAllowed($m['file']) || strpos($m['file'], 'media/') !== 0 || !SnapshotPlan::mediaAllowed($m['mime'], $sizes[$m['file']])) {
                continue;
            }
            $urls = [];
            foreach ((array) ($m['urls'] ?? []) as $u) {
                if (is_string($u) && $u !== '' && strlen($u) <= 2048 && count($urls) < 12) {
                    $urls[] = $u;
                }
            }
            $main = is_string($m['url'] ?? null) && strlen($m['url']) <= 2048 ? $m['url'] : '';
            if ($main !== '' && !in_array($main, $urls, true)) {
                $urls[] = $main;
            }
            $out[] = ['id' => $m['id'], 'file' => $m['file'], 'mime' => $m['mime'], 'bytes' => $sizes[$m['file']], 'alt' => mb_substr((string) ($m['alt'] ?? ''), 0, 300), 'url' => $main, 'urls' => $urls];
            if (count($out) >= SnapshotPlan::MAX_MEDIA_FILES) {
                break;
            }
        }
        return $out;
    }

    private static function isBlockTheme(): bool {
        return function_exists('wp_is_block_theme') && wp_is_block_theme();
    }

    /** @return array<string,string> slug => version of the active plugins */
    private static function activePlugins(): array {
        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $active = array_flip((array) get_option('active_plugins', []));
        $out    = [];
        foreach (get_plugins() as $file => $data) {
            if (isset($active[$file])) {
                $out[(string) strtok((string) $file, '/')] = (string) ($data['Version'] ?? '');
            }
        }
        return $out;
    }

    /** Is the Styles update possible on this site? */
    private static function stylesPossible(): bool {
        return function_exists('wp_filter_global_styles_post') && function_exists('wp_theme_has_theme_json') && wp_theme_has_theme_json();
    }

    /**
     * What applying would do, with nothing written.
     *
     * @param array<string,mixed> $snapshot
     * @param array<string,bool>  $options
     * @return array<string,mixed>
     */
    public static function preview(array $snapshot, array $options): array {
        $checks = [];
        $add = static function (string $id, string $status, string $message) use (&$checks): void {
            $checks[] = ['id' => $id, 'status' => $status, 'message' => $message];
        };
        $manifest = $snapshot['manifest'];
        $pages    = $snapshot['pages'];
        $slugs    = ApplyPlan::planSlugs($pages, [ApplyRunner::class, 'slugExists']);
        $byId     = array_column($slugs, null, 'id');

        $previewPages = [];
        foreach ($pages as $p) {
            $s = $byId[$p['id']];
            $previewPages[] = [
                'id' => $p['id'], 'type' => 'page', 'title' => $p['title'], 'wantedSlug' => $s['wanted'], 'finalSlug' => $s['final'],
                'renamed' => $s['renamed'], 'titleExists' => ApplyRunner::titleExists($p['title'], 'page'), 'elementor' => false,
            ];
        }

        // the block editor, and the version the template was made with
        $blocksReady = function_exists('parse_blocks') && function_exists('serialize_blocks');
        $wp          = (string) get_bloginfo('version');
        $built       = (string) ($manifest['wp_version'] ?? '');
        if (!$blocksReady) {
            $add('builder', 'block', __('Gutenberg is not available on this site.', 'ai-agent-for-wpos'));
        } elseif ($built !== '' && version_compare($wp, $built, '<')) {
            /* translators: 1: this site's WordPress version, 2: the version the template was made with */
            $add('builder', 'warn', sprintf(__('This site runs WordPress %1$s; the template was made with %2$s. Some blocks may not look the same.', 'ai-agent-for-wpos'), $wp, $built));
        } else {
            $add('builder', 'ok', __('Gutenberg is active.', 'ai-agent-for-wpos'));
        }

        // the theme
        $tm         = is_array($manifest['theme'] ?? null) ? $manifest['theme'] : [];
        $wantTheme  = (string) ($tm['stylesheet'] ?? ($manifest['required_theme'] ?? ''));
        $themeObj   = $wantTheme !== '' ? wp_get_theme($wantTheme) : null;
        $installed  = $themeObj !== null && $themeObj->exists();
        $activeSame = $wantTheme !== '' && $wantTheme === (string) get_stylesheet();
        $blockTheme = self::isBlockTheme();
        $flavor     = (string) ($manifest['flavor'] ?? '');
        if ($wantTheme !== '' && !$activeSame) {
            /* translators: 1: the theme the template was made with, 2: this site's theme */
            $add('theme', 'warn', sprintf(__('The template was made with the theme "%1$s"; this site runs "%2$s". Pages are imported, but the layout may look different.', 'ai-agent-for-wpos'), (string) ($tm['name'] ?? $wantTheme), (string) wp_get_theme()->get('Name')));
        } else {
            $add('theme', 'ok', __('The theme matches.', 'ai-agent-for-wpos'));
        }
        $needsBlockTheme = $snapshot['templates'] || $snapshot['styles']['settings'] || $snapshot['styles']['styles'];
        if ($flavor === 'block-theme' && !$blockTheme && $needsBlockTheme) {
            $add('block_theme', 'warn', __('The template was made with a block theme, and this site does not use one. Its templates and Styles cannot be applied; the pages and blocks can.', 'ai-agent-for-wpos'));
        }

        // plugins and blocks the markup needs
        $active  = self::activePlugins();
        $plugins = [];
        foreach ((array) ($manifest['required_plugins'] ?? []) as $req) {
            if (!is_array($req) || !isset($req['slug']) || !is_string($req['slug'])) {
                continue;
            }
            $on = isset($active[$req['slug']]);
            $plugins[] = ['slug' => $req['slug'], 'name' => (string) ($req['name'] ?? $req['slug']), 'active' => $on, 'version' => $active[$req['slug']] ?? '', 'minVersion' => (string) ($req['min_version'] ?? '')];
            if (!$on) {
                /* translators: %s: a plugin's name */
                $add('plugin_' . $req['slug'], 'warn', sprintf(__('%s is not active. The pages are imported as drafts but may not display properly until it is installed.', 'ai-agent-for-wpos'), (string) ($req['name'] ?? $req['slug'])));
            }
        }
        $unavailable = [];
        $unsafe      = 0;
        $contents    = [];
        foreach (['pages', 'blocks', 'templates'] as $group) {
            foreach ($snapshot[$group] as $item) {
                if (Guard::deepProblems($item['content'])) {
                    $unsafe++;
                    continue;
                }
                $contents[] = $item['content'];
            }
        }
        if ($blocksReady) {
            $registry = \WP_Block_Type_Registry::get_instance();
            foreach ($contents as $c) {
                foreach (array_keys(Blocks::names(parse_blocks($c))) as $name) {
                    if (!$registry->is_registered($name)) {
                        $unavailable[$name] = true;
                    }
                }
            }
        }
        $unavailable = array_slice(array_keys($unavailable), 0, 30);
        if ($unavailable) {
            /* translators: %s: block names */
            $add('blocks_missing', 'warn', sprintf(__('These blocks are not available on this site, so they will show as unsupported until their plugin is installed: %s.', 'ai-agent-for-wpos'), implode(', ', array_slice($unavailable, 0, 6)) . (count($unavailable) > 6 ? ' …' : '')));
        }
        if ($unsafe > 0) {
            /* translators: %d: a number of items */
            $add('unsafe_markup', 'warn', sprintf(_n('%d item holds a script or other unsafe markup and will not be imported.', '%d items hold a script or other unsafe markup and will not be imported.', $unsafe, 'ai-agent-for-wpos'), $unsafe));
        }

        // what the live site would change
        $replacing = 0;
        if (!empty($options['importTemplates']) && $snapshot['templates']) {
            if (!$blockTheme) {
                $add('templates_need_block_theme', 'warn', __('This site does not use a block theme, so the template\'s templates and template parts will not be imported.', 'ai-agent-for-wpos'));
            } else {
                foreach ($snapshot['templates'] as $t) {
                    if (self::existingTemplate($t['type'], $t['slug'])) {
                        $replacing++;
                    }
                }
                if ($replacing > 0) {
                    /* translators: %d: a number of templates */
                    $add('templates_replace', 'warn', sprintf(_n('%d template of this site will be replaced. The previous version is kept so it can be put back.', '%d templates of this site will be replaced. The previous versions are kept so they can be put back.', $replacing, 'ai-agent-for-wpos'), $replacing));
                }
            }
        }
        $styleKeys = (int) !empty($snapshot['styles']['settings']) + (int) !empty($snapshot['styles']['styles']);
        if (!empty($options['applyStyles']) && $styleKeys > 0 && !self::stylesPossible()) {
            $add('styles_unavailable', 'warn', __('This site\'s theme has no Styles (theme.json), so the template\'s styles will not be applied.', 'ai-agent-for-wpos'));
        }

        $uploads = wp_upload_dir();
        if (!empty($uploads['error']) && $snapshot['media'] && !empty($options['importMedia'])) {
            $add('uploads', 'block', __('This site cannot write to its media folder, so the template images cannot be imported.', 'ai-agent-for-wpos'));
        }
        $anything = ($snapshot['pages'] && !empty($options['importPages'])) || ($snapshot['blocks'] && !empty($options['importBlocks'])) || ($snapshot['templates'] && !empty($options['importTemplates'])) || ($styleKeys > 0 && !empty($options['applyStyles']));
        if (!$snapshot['pages'] && !$snapshot['blocks'] && !$snapshot['templates'] && $styleKeys === 0) {
            $add('empty', 'block', __('The template has nothing to import.', 'ai-agent-for-wpos'));
        } elseif (!$anything) {
            $add('nothing_selected', 'warn', __('Nothing is selected to import.', 'ai-agent-for-wpos'));
        }

        $existing = (int) (wp_count_posts('page')->publish ?? 0);
        $mediaBytes = array_sum(array_column($snapshot['media'], 'bytes'));
        return [
            'ok'        => true,
            'canApply'  => !array_filter($checks, static fn($c) => $c['status'] === 'block'),
            'pages'     => $previewPages,
            'media'     => ['count' => count($snapshot['media']), 'bytes' => (int) $mediaBytes],
            'design'    => ['tokens' => 0, 'fontLinks' => 0, 'fontFiles' => count($snapshot['styles']['fonts']), 'families' => []],
            'widgets'   => ['count' => 0, 'new' => 0, 'reused' => 0, 'renamed' => 0, 'list' => [], 'unavailable' => []],
            'blocks'    => ['count' => count($snapshot['blocks']), 'unavailable' => $unavailable],
            'templates' => ['count' => count(array_filter($snapshot['templates'], static fn($t) => $t['type'] === 'wp_template')), 'parts' => count(array_filter($snapshot['templates'], static fn($t) => $t['type'] === 'wp_template_part')), 'replacing' => $replacing],
            'styles'    => ['kitKeys' => $styleKeys, 'kitWouldChange' => $styleKeys, 'themeKeys' => 0, 'themeWouldChange' => 0, 'themeApplicable' => $blockTheme],
            'theme'     => ['stylesheet' => $wantTheme, 'name' => (string) ($tm['name'] ?? ''), 'version' => (string) ($tm['version'] ?? ''), 'installed' => $installed, 'active' => $activeSame],
            'plugins'   => $plugins,
            'builder'   => ['active' => $blocksReady, 'version' => $wp, 'builtWith' => $built],
            'checks'    => $checks,
            'existing'  => ['pages' => $existing],
        ];
    }

    /** The customised template or part of this theme with this slug, as a post id, or 0. */
    private static function existingTemplate(string $type, string $slug): int {
        $ids = get_posts([
            'post_type'      => $type,
            'name'           => $slug,
            'post_status'    => ['publish', 'draft'],
            'posts_per_page' => 1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'tax_query'      => [['taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => (string) get_stylesheet()]],
        ]);
        return $ids ? (int) $ids[0] : 0;
    }

    /**
     * @param array<string,mixed> $snapshot
     * @param array<string,bool>  $options
     * @param array<string,mixed> $preview
     * @return array<string,mixed>|\WP_Error
     */
    private static function apply(array $snapshot, \ZipArchive $zip, array $options, string $jobKey, array $preview) {
        if ($jobKey === '') {
            return new \WP_Error('wpos_apply_key', __('The request could not be read.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        $previous = get_option(ApplyRunner::RESULT_PREFIX . $jobKey, null);
        if (is_array($previous)) {
            $previous['replayed'] = true;
            return $previous;
        }
        if (empty($preview['canApply'])) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_BLOCKED, __('This template cannot be applied to this site yet. See the checks for what to fix.', 'ai-agent-for-wpos'), ['status' => 409, 'checks' => $preview['checks']]);
        }
        if (!array_filter($options)) {
            return new \WP_Error('wpos_apply_nothing', __('Nothing was selected to import.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        $limit = (int) ini_get('max_execution_time');
        if (function_exists('set_time_limit') && $limit !== 0 && $limit < 300) {
            @set_time_limit(300);
        }
        if (!add_option(ApplyRunner::LOCK, (string) time(), '', 'no')) {
            if (time() - (int) get_option(ApplyRunner::LOCK, 0) < ApplyRunner::LOCK_SECONDS) {
                return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_BUSY, __('Another template is being applied to this site right now. Try again in a few minutes.', 'ai-agent-for-wpos'), ['status' => 409]);
            }
            update_option(ApplyRunner::LOCK, (string) time(), false);
        }
        try {
            $result = self::importAll($snapshot, $zip, $options, $jobKey);
            if (!is_wp_error($result)) {
                update_option(ApplyRunner::RESULT_PREFIX . $jobKey, $result, false);
            }
            return $result;
        } finally {
            delete_option(ApplyRunner::LOCK);
        }
    }

    /** Does a file's content match the type it is declared to be? (the extension and the index are not trusted) */
    private static function bytesMatch(string $bytes, string $mime): bool {
        if (!function_exists('finfo_open')) {
            return false;
        }
        $f    = finfo_open(FILEINFO_MIME_TYPE);
        $seen = $f ? (string) finfo_buffer($f, $bytes) : '';
        if ($seen === $mime) {
            return true;
        }
        $family = [
            'font/woff'  => ['application/font-woff', 'font/woff', 'application/octet-stream'],
            'font/woff2' => ['application/font-woff2', 'font/woff2', 'application/octet-stream'],
            'font/ttf'   => ['application/x-font-ttf', 'font/sfnt', 'application/octet-stream', 'font/ttf'],
            'font/otf'   => ['application/vnd.ms-opentype', 'font/sfnt', 'application/octet-stream', 'font/otf'],
            'video/mp4'  => ['video/mp4', 'video/x-m4v'],
            'video/webm' => ['video/webm', 'application/octet-stream'],
            'image/avif' => ['image/avif', 'application/octet-stream'],
        ];
        return isset($family[$mime]) && in_array($seen, $family[$mime], true);
    }

    /** The new address for an old one: a sized copy maps to the new attachment's copy of that size, else to the new full address. */
    private static function newUrlFor(string $old, int $attachmentId, string $full): string {
        if (preg_match('/-(\d{1,4})x(\d{1,4})\.[A-Za-z0-9]{2,5}$/', $old, $m) === 1) {
            $size = image_get_intermediate_size($attachmentId, [(int) $m[1], (int) $m[2]]);
            if (is_array($size) && !empty($size['url'])) {
                return (string) $size['url'];
            }
        }
        return $full;
    }

    /**
     * @param array<string,mixed> $snapshot
     * @param array<string,bool>  $options
     * @return array<string,mixed>
     */
    private static function importAll(array $snapshot, \ZipArchive $zip, array $options, string $jobKey): array {
        $jobId  = substr($jobKey, 0, 16);
        $errors = [];

        // 1. media: new attachments only
        $idMap = [];
        $urlMap = [];
        $mediaDone = 0;
        $mediaSkipped = 0;
        if (!empty($options['importMedia'])) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            foreach ($snapshot['media'] as $m) {
                $bytes = $zip->getFromName($m['file']);
                if ($bytes === false || strlen($bytes) !== $m['bytes'] || !self::bytesMatch($bytes, $m['mime'])) {
                    $mediaSkipped++;
                    continue;
                }
                $name   = sanitize_file_name(preg_replace('/^\d+-/', '', basename($m['file'])));
                $upload = wp_upload_bits($name, null, $bytes);
                if (!empty($upload['error'])) {
                    $mediaSkipped++;
                    $errors[] = ['where' => 'media ' . $name, 'message' => (string) $upload['error']];
                    continue;
                }
                $att = wp_insert_attachment(['post_mime_type' => $m['mime'], 'post_title' => preg_replace('/\.[^.]+$/', '', $name), 'post_status' => 'inherit', 'post_content' => ''], $upload['file'], 0, true);
                if (is_wp_error($att)) {
                    wp_delete_file($upload['file']);
                    $mediaSkipped++;
                    $errors[] = ['where' => 'media ' . $name, 'message' => $att->get_error_message()];
                    continue;
                }
                wp_update_attachment_metadata($att, wp_generate_attachment_metadata($att, $upload['file']));
                if ($m['alt'] !== '') {
                    update_post_meta($att, '_wp_attachment_image_alt', $m['alt']);
                }
                update_post_meta($att, '_wpos_tpl_job', $jobId);
                $full = (string) (wp_get_attachment_url($att) ?: $upload['url']);
                $idMap[$m['id']] = ['id' => (int) $att, 'url' => $full];
                foreach ($m['urls'] as $old) {
                    $urlMap[$old] = self::newUrlFor($old, (int) $att, $full);
                }
                $mediaDone++;
            }
        }

        // 2. fonts the Styles name: files into a folder of this import, addresses swapped in the Styles
        $fontsDone = 0;
        $fontsSkipped = 0;
        $fontUrlMap = [];
        if (!empty($options['applyStyles']) && $snapshot['styles']['fonts']) {
            $up = wp_upload_dir();
            $dir = rtrim((string) $up['basedir'], '/\\') . '/wpos-tpl-fonts/' . $jobId;
            if (empty($up['error']) && wp_mkdir_p($dir)) {
                foreach ($snapshot['styles']['fonts'] as $i => $font) {
                    $bytes = $zip->getFromName($font['file']);
                    if ($bytes === false || $bytes === '' || strlen($bytes) > SnapshotPlan::MAX_FONT_BYTES || !SnapshotPlan::fontSignatureOk(substr($bytes, 0, 4), $font['ext'])) {
                        $fontsSkipped++;
                        continue;
                    }
                    $name = sanitize_file_name(($i + 1) . '-' . preg_replace('/^\d+-/', '', basename($font['file'])));
                    if ($name === '' || file_put_contents($dir . '/' . $name, $bytes) === false) {
                        $fontsSkipped++;
                        continue;
                    }
                    $fontUrlMap[$font['url']] = rtrim((string) $up['baseurl'], '/') . '/wpos-tpl-fonts/' . $jobId . '/' . rawurlencode($name);
                    $fontsDone++;
                }
            } else {
                $fontsSkipped = count($snapshot['styles']['fonts']);
            }
        }

        // the markup of one item, written only if it is safe: media and references pointed at what came
        $prepare = static function (string $content, array $refMap) use (&$idMap, &$urlMap): ?string {
            if (Guard::deepProblems($content)) {
                return null;
            }
            return serialize_blocks(Blocks::remap(parse_blocks($content), $idMap, $urlMap, $refMap, true));
        };

        // 3. reusable blocks: new ones; a reference between them is pointed at the new one in a second pass
        $refMap = [];
        $blockStats = ['imported' => 0, 'skipped' => 0];
        $createdBlocks = [];
        if (!empty($options['importBlocks'])) {
            foreach ($snapshot['blocks'] as $b) {
                $content = $prepare($b['content'], []);
                if ($content === null) {
                    $blockStats['skipped']++;
                    $errors[] = ['where' => 'block ' . $b['title'], 'message' => 'not imported: unsafe markup'];
                    continue;
                }
                $pid = wp_insert_post(wp_slash(['post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => $b['title'], 'post_content' => $content]), true);
                if (is_wp_error($pid) || !$pid) {
                    $blockStats['skipped']++;
                    $errors[] = ['where' => 'block ' . $b['title'], 'message' => is_wp_error($pid) ? $pid->get_error_message() : 'not created'];
                    continue;
                }
                foreach ($b['meta'] as $k => $v) {
                    update_post_meta($pid, $k, $v);
                }
                update_post_meta($pid, '_wpos_tpl_job', $jobId);
                $refMap[$b['id']] = (int) $pid;
                $createdBlocks[]  = ['new' => (int) $pid, 'content' => $b['content']];
                $blockStats['imported']++;
            }
            foreach ($createdBlocks as $cb) {
                if (Blocks::refs(parse_blocks($cb['content']))) {
                    $fixed = $prepare($cb['content'], $refMap);
                    if ($fixed !== null) {
                        wp_update_post(wp_slash(['ID' => $cb['new'], 'post_content' => $fixed]));
                    }
                }
            }
        }

        // 4. pages: new drafts, parents first
        $created = [];
        $pageIds = [];
        if (!empty($options['importPages'])) {
            $slugs = array_column(ApplyPlan::planSlugs($snapshot['pages'], [ApplyRunner::class, 'slugExists']), null, 'id');
            $themeTemplates = array_keys((array) wp_get_theme()->get_page_templates());
            foreach ($snapshot['pages'] as $p) {
                $content = $prepare($p['content'], $refMap);
                if ($content === null) {
                    $errors[] = ['where' => 'page ' . $p['title'], 'message' => 'not imported: unsafe markup'];
                    continue;
                }
                $parent = $p['parent'] > 0 && isset($pageIds[$p['parent']]) ? $pageIds[$p['parent']] : 0;
                $pid = wp_insert_post(wp_slash([
                    'post_type' => 'page', 'post_status' => 'draft', 'post_title' => $p['title'], 'post_name' => $slugs[$p['id']]['final'],
                    'post_content' => $content, 'post_excerpt' => $p['excerpt'], 'menu_order' => $p['menu_order'], 'post_parent' => $parent,
                ]), true);
                if (is_wp_error($pid) || !$pid) {
                    $errors[] = ['where' => 'page ' . $p['title'], 'message' => is_wp_error($pid) ? $pid->get_error_message() : 'not created'];
                    continue;
                }
                $tpl = $p['meta']['_wp_page_template'] ?? '';
                if ($tpl !== '' && in_array($tpl, $themeTemplates, true)) {
                    update_post_meta($pid, '_wp_page_template', $tpl);
                }
                update_post_meta($pid, '_wpos_tpl_job', $jobId);
                $pageIds[$p['id']] = (int) $pid;
                $created[] = [
                    'id' => (int) $pid, 'type' => 'page', 'title' => $p['title'], 'slug' => (string) get_post_field('post_name', $pid),
                    'requestedSlug' => $slugs[$p['id']]['wanted'], 'renamed' => $slugs[$p['id']]['renamed'], 'status' => 'draft',
                    'editUrl' => admin_url('post.php?post=' . $pid . '&action=edit'), 'builderUrl' => admin_url('post.php?post=' . $pid . '&action=edit'),
                ];
            }
        }

        // 5. what changes the live site (opt-in, backed up): templates and template parts, then the Styles
        $backup = [];
        $templateStats = ['imported' => 0, 'updated' => 0, 'skipped' => 0];
        if (!empty($options['importTemplates']) && $snapshot['templates'] && self::isBlockTheme()) {
            $stylesheet = (string) get_stylesheet();
            foreach ($snapshot['templates'] as $t) {
                $content = $prepare($t['content'], $refMap);
                if ($content === null) {
                    $templateStats['skipped']++;
                    $errors[] = ['where' => $t['type'] . ' ' . $t['slug'], 'message' => 'not imported: unsafe markup'];
                    continue;
                }
                $existing = self::existingTemplate($t['type'], $t['slug']);
                if ($existing > 0) {
                    $backup['templates'][] = ['id' => $existing, 'type' => $t['type'], 'content' => (string) get_post_field('post_content', $existing), 'title' => (string) get_post_field('post_title', $existing)];
                    $res = wp_update_post(wp_slash(['ID' => $existing, 'post_content' => $content, 'post_title' => $t['title'] !== '' ? $t['title'] : get_post_field('post_title', $existing)]), true);
                    if (is_wp_error($res) || !$res) {
                        $templateStats['skipped']++;
                        $errors[] = ['where' => $t['type'] . ' ' . $t['slug'], 'message' => is_wp_error($res) ? $res->get_error_message() : 'not updated'];
                        continue;
                    }
                    $templateStats['updated']++;
                    continue;
                }
                $pid = wp_insert_post(wp_slash(['post_type' => $t['type'], 'post_status' => 'publish', 'post_title' => $t['title'] !== '' ? $t['title'] : $t['slug'], 'post_name' => $t['slug'], 'post_content' => $content]), true);
                if (is_wp_error($pid) || !$pid) {
                    $templateStats['skipped']++;
                    $errors[] = ['where' => $t['type'] . ' ' . $t['slug'], 'message' => is_wp_error($pid) ? $pid->get_error_message() : 'not created'];
                    continue;
                }
                if ((string) get_post_field('post_name', $pid) !== $t['slug']) {
                    wp_delete_post($pid, true); // the slug belongs to another theme's template: never an almost-right name
                    $templateStats['skipped']++;
                    $errors[] = ['where' => $t['type'] . ' ' . $t['slug'], 'message' => 'not imported: the name is taken'];
                    continue;
                }
                wp_set_object_terms($pid, $stylesheet, 'wp_theme');
                if ($t['type'] === 'wp_template_part' && $t['area'] !== '') {
                    wp_set_object_terms($pid, $t['area'], 'wp_template_part_area');
                }
                update_post_meta($pid, '_wpos_tpl_job', $jobId);
                $templateStats['imported']++;
            }
        }
        $styles = ['applied' => false, 'kitChanged' => 0, 'themeChanged' => 0, 'backupKey' => null, 'note' => null];
        $styleData = $snapshot['styles'];
        if (!empty($options['applyStyles']) && ($styleData['settings'] || $styleData['styles'])) {
            if (!self::stylesPossible()) {
                $styles['note'] = 'styles_not_applied_no_theme_json';
            } else {
                $swap = $urlMap + $fontUrlMap;
                $incoming = ['settings' => self::swapStyles($styleData['settings'], $idMap, $swap), 'styles' => self::swapStyles($styleData['styles'], $idMap, $swap)];
                $post = self::stylesPost();
                if ($post > 0) {
                    $current = json_decode((string) get_post_field('post_content', $post), true);
                    $current = is_array($current) ? $current : [];
                    $merge = ApplyPlan::mergeSettings($current, array_filter($incoming));
                    if ($merge['changed'] > 0) {
                        $merged = $merge['merged'];
                        $merged['version'] = $merged['version'] ?? 3;
                        $merged['isGlobalStylesUserThemeJSON'] = true;
                        $filtered = wp_filter_global_styles_post(wp_slash((string) wp_json_encode($merged, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                        $backup['styles'] = ['id' => $post, 'previous' => $merge['backup']];
                        wp_update_post(['ID' => $post, 'post_content' => $filtered]);
                        if (class_exists('\WP_Theme_JSON_Resolver') && method_exists('\WP_Theme_JSON_Resolver', 'clean_cached_data')) {
                            \WP_Theme_JSON_Resolver::clean_cached_data();
                        }
                        $styles['kitChanged'] = $merge['changed'];
                        $styles['applied']    = true;
                    }
                }
            }
        }
        if ($backup) {
            $backup['createdAt'] = gmdate('c');
            update_option(ApplyRunner::BACKUP_PREFIX . $jobId, $backup, false);
            $styles['backupKey'] = ApplyRunner::BACKUP_PREFIX . $jobId;
        }

        $failed = count($errors);
        $did    = $created || $mediaDone || $blockStats['imported'] || $templateStats['imported'] || $templateStats['updated'] || $styles['applied'];
        return [
            'ok'        => true,
            'status'    => $failed === 0 ? 'done' : ($did ? 'partial' : 'failed'),
            'job'       => $jobId,
            'pages'     => $created,
            'media'     => ['imported' => $mediaDone, 'skipped' => $mediaSkipped],
            'widgets'   => ['imported' => 0, 'reused' => 0, 'renamed' => 0, 'skipped' => 0],
            'design'    => ['tokens' => 0, 'fontFiles' => $fontsDone, 'fontLinks' => 0, 'fontFilesSkipped' => $fontsSkipped],
            'blocks'    => $blockStats,
            'templates' => $templateStats,
            'styles'    => $styles,
            'errors'    => array_slice($errors, 0, 20),
            'untouched' => true,
        ];
    }

    /** Strings in the Styles with their addresses swapped (an image, a font file). @param mixed $node @return mixed */
    private static function swapStyles($node, array $idMap, array $urlMap, int $depth = 0) {
        if ($depth > 40) {
            return $node;
        }
        if (is_string($node)) {
            return $urlMap ? strtr($node, $urlMap) : $node;
        }
        if (is_array($node)) {
            if (isset($node['id'], $node['url']) && is_int($node['id']) && isset($idMap[$node['id']])) {
                $node['id'] = $idMap[$node['id']]['id'];
            }
            foreach ($node as $k => $v) {
                $node[$k] = self::swapStyles($v, $idMap, $urlMap, $depth + 1);
            }
        }
        return $node;
    }

    /** The post that holds this site's Styles customisations for the active theme (made if the site has none yet), or 0. */
    private static function stylesPost(): int {
        $ids = get_posts([
            'post_type' => 'wp_global_styles', 'post_status' => 'publish', 'posts_per_page' => 1, 'fields' => 'ids', 'no_found_rows' => true,
            'tax_query' => [['taxonomy' => 'wp_theme', 'field' => 'name', 'terms' => (string) get_stylesheet()]],
        ]);
        if ($ids) {
            return (int) $ids[0];
        }
        $stylesheet = (string) get_stylesheet();
        $pid = wp_insert_post(wp_slash([
            'post_type' => 'wp_global_styles', 'post_status' => 'publish', 'post_title' => 'Custom Styles',
            'post_name' => 'wp-global-styles-' . rawurlencode($stylesheet),
            'post_content' => (string) wp_json_encode(['version' => 3, 'isGlobalStylesUserThemeJSON' => true]),
        ]), true);
        if (is_wp_error($pid) || !$pid) {
            return 0;
        }
        wp_set_object_terms($pid, $stylesheet, 'wp_theme');
        return (int) $pid;
    }
}
