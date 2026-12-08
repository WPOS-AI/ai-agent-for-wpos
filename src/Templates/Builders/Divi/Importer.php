<?php
/**
 * Applies a Divi template snapshot to this site: a preview (nothing written) or an import. The counterpart of Gutenberg\Importer for
 * manifest format 2, builder "divi". The same rules:
 *   - pages come in as NEW DRAFTS, never over an existing page; a slug the site has gets -2, -3
 *   - media comes in as NEW attachments; upload addresses in the layouts are swapped for the new ones, nothing else is touched
 *   - Divi Library items come in as new items; a layout's reference is pointed at the new one, and a reference to one that did not come
 *     is removed (it would otherwise name some other post here)
 *   - what changes the LIVE design (global colours, theme options) is opt-in and backed up
 *   - a layout with a script, a javascript: address, an inline event handler or an embedded object (in a code module too, base64 or not)
 *     is never written
 *   - one apply at a time, and the same idempotency key answers with the same result
 * Divi's layout is never converted: a Divi 5 template is not applied to a Divi 4 site, and the reverse only with a warning.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Divi;

use WPOS\Chat\Transfer\Archive;
use WPOS\Templates\ApplyPlan;
use WPOS\Templates\ApplyRunner;
use WPOS\Templates\Builders\Gutenberg\Blocks;
use WPOS\Templates\Builders\ManifestValidator;
use WPOS\Templates\SnapshotPlan;

if (!defined('ABSPATH')) {
    exit;
}

final class Importer {

    /** @return array<string,mixed>|\WP_Error */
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
            'manifest' => $manifest,
            'pages'    => Plan::importablePages($pages),
            'layouts'  => Plan::importableLayouts($json('content/layouts.json')),
            'global'   => Plan::importableGlobal($json('content/global.json')),
            'media'    => self::mediaEntries($json('media/index.json'), $sizes),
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

    /** Is a layout (content and its custom CSS) safe to write? */
    private static function unsafe(array $item): bool {
        if (Guard::problems((string) $item['content'])) {
            return true;
        }
        return isset($item['meta']['_et_pb_custom_css']) && Guard::cssProblems((string) $item['meta']['_et_pb_custom_css']) !== [];
    }

    /** @return array<string,mixed> */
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
            $previewPages[] = ['id' => $p['id'], 'type' => 'page', 'title' => $p['title'], 'wantedSlug' => $s['wanted'], 'finalSlug' => $s['final'], 'renamed' => $s['renamed'], 'titleExists' => ApplyRunner::titleExists($p['title'], 'page'), 'elementor' => false];
        }

        // Divi itself, and its generation
        $active = Detect::active();
        $flavor = (string) ($manifest['flavor'] ?? '');
        $site5  = Detect::isDivi5();
        $built  = (string) ($manifest['builder_version'] ?? '');
        if (!$active) {
            $add('builder', 'block', __('Divi is not active on this site. Activate the Divi theme or the Divi Builder plugin to apply this template.', 'ai-agent-for-wpos'));
        } elseif ($flavor === 'divi-5' && !$site5) {
            $add('builder', 'block', __('This template was made with Divi 5, and this site runs an older Divi. Update Divi, then try again.', 'ai-agent-for-wpos'));
        } elseif ($flavor === 'divi-4' && $site5) {
            $add('builder', 'warn', __('This template was made with Divi 4 and this site runs Divi 5. The layouts are imported as they are; open them in Divi to check them.', 'ai-agent-for-wpos'));
        } else {
            $add('builder', 'ok', __('Divi is active.', 'ai-agent-for-wpos'));
        }
        $tm        = is_array($manifest['theme'] ?? null) ? $manifest['theme'] : [];
        $wantTheme = (string) ($manifest['required_theme'] ?? '');
        if ($wantTheme !== '' && Detect::themeSlug() !== $wantTheme) {
            /* translators: %s: a theme name */
            $add('theme', 'warn', sprintf(__('The template was made with the %s theme, and this site does not use it. The layouts are imported, but the page frame may look different.', 'ai-agent-for-wpos'), (string) ($tm['name'] ?? $wantTheme)));
        } else {
            $add('theme', 'ok', __('The theme matches.', 'ai-agent-for-wpos'));
        }
        $installed = array_key_exists('divi', array_change_key_case(wp_get_themes(), CASE_LOWER)) || $wantTheme === '';
        $plugins   = [];
        $activeP   = self::activePlugins();
        foreach ((array) ($manifest['required_plugins'] ?? []) as $req) {
            if (!is_array($req) || !isset($req['slug']) || !is_string($req['slug'])) {
                continue;
            }
            $on = isset($activeP[$req['slug']]);
            $plugins[] = ['slug' => $req['slug'], 'name' => (string) ($req['name'] ?? $req['slug']), 'active' => $on, 'version' => $activeP[$req['slug']] ?? '', 'minVersion' => (string) ($req['min_version'] ?? '')];
            if (!$on && !Detect::active()) {
                /* translators: %s: a plugin's name */
                $add('plugin_' . $req['slug'], 'warn', sprintf(__('%s is not active.', 'ai-agent-for-wpos'), (string) ($req['name'] ?? $req['slug'])));
            }
        }

        // layouts that must not be written
        $unsafe = 0;
        foreach (['pages', 'layouts'] as $group) {
            foreach ($snapshot[$group] as $item) {
                if (self::unsafe($item)) {
                    $unsafe++;
                }
            }
        }
        if ($unsafe > 0) {
            /* translators: %d: a number of items */
            $add('unsafe_markup', 'warn', sprintf(_n('%d item holds a script or other unsafe markup and will not be imported.', '%d items hold a script or other unsafe markup and will not be imported.', $unsafe, 'ai-agent-for-wpos'), $unsafe));
        }

        // the design
        $g         = $snapshot['global'];
        $styleKeys = count($g['colors']) + count($g['options']);
        $would     = 0;
        if ($styleKeys > 0) {
            $data = get_option('et_global_data', []);
            $cur  = is_array($data) && is_array($data['global_colors'] ?? null) ? $data['global_colors'] : [];
            foreach ($g['colors'] as $id => $entry) {
                if (!isset($cur[$id]) || $cur[$id] !== $entry) {
                    $would++;
                }
            }
            $theme = get_option('et_divi', []);
            foreach ($g['options'] as $k => $v) {
                if (!is_array($theme) || !isset($theme[$k]) || (string) $theme[$k] !== $v) {
                    $would++;
                }
            }
        }
        $uploads = wp_upload_dir();
        if (!empty($uploads['error']) && $snapshot['media'] && !empty($options['importMedia'])) {
            $add('uploads', 'block', __('This site cannot write to its media folder, so the template images cannot be imported.', 'ai-agent-for-wpos'));
        }
        if (!$snapshot['pages'] && !$snapshot['layouts'] && $styleKeys === 0) {
            $add('empty', 'block', __('The template has nothing to import.', 'ai-agent-for-wpos'));
        } elseif (!(($snapshot['pages'] && !empty($options['importPages'])) || ($snapshot['layouts'] && !empty($options['importLayouts'])) || ($styleKeys > 0 && !empty($options['applyStyles'])))) {
            $add('nothing_selected', 'warn', __('Nothing is selected to import.', 'ai-agent-for-wpos'));
        }
        return [
            'ok'       => true,
            'canApply' => !array_filter($checks, static fn($c) => $c['status'] === 'block'),
            'pages'    => $previewPages,
            'media'    => ['count' => count($snapshot['media']), 'bytes' => (int) array_sum(array_column($snapshot['media'], 'bytes'))],
            'design'   => ['tokens' => count($g['colors']), 'fontLinks' => 0, 'fontFiles' => 0, 'families' => []],
            'widgets'  => ['count' => 0, 'new' => 0, 'reused' => 0, 'renamed' => 0, 'list' => [], 'unavailable' => []],
            'layouts'  => ['count' => count($snapshot['layouts'])],
            'styles'   => ['kitKeys' => $styleKeys, 'kitWouldChange' => $would, 'themeKeys' => 0, 'themeWouldChange' => 0, 'themeApplicable' => $active],
            'theme'    => ['stylesheet' => (string) ($tm['stylesheet'] ?? ''), 'name' => (string) ($tm['name'] ?? ''), 'version' => (string) ($tm['version'] ?? ''), 'installed' => $installed, 'active' => $wantTheme === '' || Detect::themeSlug() === $wantTheme],
            'plugins'  => $plugins,
            'builder'  => ['active' => $active, 'version' => Detect::version(), 'builtWith' => $built],
            'checks'   => $checks,
            'existing' => ['pages' => (int) (wp_count_posts('page')->publish ?? 0)],
        ];
    }

    /** @return array<string,mixed>|\WP_Error */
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

    private static function bytesMatch(string $bytes, string $mime): bool {
        if (!function_exists('finfo_open')) {
            return false;
        }
        $f    = finfo_open(FILEINFO_MIME_TYPE);
        $seen = $f ? (string) finfo_buffer($f, $bytes) : '';
        if ($seen === $mime) {
            return true;
        }
        $family = ['video/mp4' => ['video/mp4', 'video/x-m4v'], 'video/webm' => ['video/webm', 'application/octet-stream'], 'image/avif' => ['image/avif', 'application/octet-stream']];
        return isset($family[$mime]) && in_array($seen, $family[$mime], true);
    }

    private static function newUrlFor(string $old, int $attachmentId, string $full): string {
        if (preg_match('/-(\d{1,4})x(\d{1,4})\.[A-Za-z0-9]{2,5}$/', $old, $m) === 1) {
            $size = image_get_intermediate_size($attachmentId, [(int) $m[1], (int) $m[2]]);
            if (is_array($size) && !empty($size['url'])) {
                return (string) $size['url'];
            }
        }
        return $full;
    }

    /** @return array<string,mixed> */
    private static function importAll(array $snapshot, \ZipArchive $zip, array $options, string $jobKey): array {
        $jobId  = substr($jobKey, 0, 16);
        $errors = [];

        // 1. media: new attachments only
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
                foreach ($m['urls'] as $old) {
                    $urlMap[$old] = self::newUrlFor($old, (int) $att, $full);
                }
                $mediaDone++;
            }
        }
        $prepare = static function (string $content, array $refMap) use (&$urlMap): ?string {
            if (Guard::problems($content)) {
                return null;
            }
            return Content::swapUrls(Content::remapRefs($content, $refMap), $urlMap);
        };

        // 2. Library items: new ones; a reference between them is pointed at the new one in a second pass
        $refMap = [];
        $layoutStats = ['imported' => 0, 'skipped' => 0];
        $created = [];
        if (!empty($options['importLayouts'])) {
            foreach ($snapshot['layouts'] as $l) {
                $content = $prepare($l['content'], []);
                if ($content === null) {
                    $layoutStats['skipped']++;
                    $errors[] = ['where' => 'layout ' . $l['title'], 'message' => 'not imported: unsafe markup'];
                    continue;
                }
                $pid = wp_insert_post(wp_slash(['post_type' => 'et_pb_layout', 'post_status' => 'publish', 'post_title' => $l['title'], 'post_content' => $content]), true);
                if (is_wp_error($pid) || !$pid) {
                    $layoutStats['skipped']++;
                    $errors[] = ['where' => 'layout ' . $l['title'], 'message' => is_wp_error($pid) ? $pid->get_error_message() : 'not created'];
                    continue;
                }
                foreach ($l['terms'] as $tax => $names) {
                    if (taxonomy_exists($tax)) {
                        wp_set_object_terms($pid, $names, $tax);
                    }
                }
                update_post_meta($pid, '_wpos_tpl_job', $jobId);
                $refMap[$l['id']] = (int) $pid;
                $created[]        = ['new' => (int) $pid, 'content' => $l['content']];
                $layoutStats['imported']++;
            }
            foreach ($created as $c) {
                if (Content::refs($c['content'])) {
                    $fixed = $prepare($c['content'], $refMap);
                    if ($fixed !== null) {
                        wp_update_post(wp_slash(['ID' => $c['new'], 'post_content' => $fixed]));
                    }
                }
            }
        }

        // 3. pages: new drafts, parents first
        $pagesDone = [];
        $pageIds   = [];
        if (!empty($options['importPages'])) {
            $slugs = array_column(ApplyPlan::planSlugs($snapshot['pages'], [ApplyRunner::class, 'slugExists']), null, 'id');
            $themeTemplates = array_keys((array) wp_get_theme()->get_page_templates());
            foreach ($snapshot['pages'] as $p) {
                if (isset($p['meta']['_et_pb_custom_css']) && Guard::cssProblems((string) $p['meta']['_et_pb_custom_css'])) {
                    $errors[] = ['where' => 'page ' . $p['title'], 'message' => 'not imported: unsafe markup'];
                    continue;
                }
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
                $meta = $p['meta'];
                if (!isset($meta['_et_pb_use_builder']) && Content::uses($p['content'])) {
                    $meta['_et_pb_use_builder'] = 'on';
                }
                foreach ($meta as $k => $v) {
                    if ($k === '_wp_page_template' && !in_array($v, $themeTemplates, true)) {
                        continue;
                    }
                    if ($k === '_et_pb_custom_css') {
                        $v = Content::swapUrls($v, $urlMap);
                    }
                    update_post_meta($pid, $k, wp_slash($v));
                }
                update_post_meta($pid, '_wpos_tpl_job', $jobId);
                $pageIds[$p['id']] = (int) $pid;
                $pagesDone[] = [
                    'id' => (int) $pid, 'type' => 'page', 'title' => $p['title'], 'slug' => (string) get_post_field('post_name', $pid),
                    'requestedSlug' => $slugs[$p['id']]['wanted'], 'renamed' => $slugs[$p['id']]['renamed'], 'status' => 'draft',
                    'editUrl' => admin_url('post.php?post=' . $pid . '&action=edit'), 'builderUrl' => admin_url('post.php?post=' . $pid . '&action=edit'),
                ];
            }
        }

        // 4. the design (opt-in, backed up): global colours and theme options
        $styles = ['applied' => false, 'kitChanged' => 0, 'themeChanged' => 0, 'backupKey' => null, 'note' => null];
        $g = $snapshot['global'];
        if (!empty($options['applyStyles']) && ($g['colors'] || $g['options'])) {
            $backup = [];
            if ($g['colors']) {
                $data = get_option('et_global_data', []);
                $data = is_array($data) ? $data : [];
                $cur  = is_array($data['global_colors'] ?? null) ? $data['global_colors'] : [];
                $prev = [];
                foreach ($g['colors'] as $id => $entry) {
                    if (!isset($cur[$id]) || $cur[$id] !== $entry) {
                        $prev[$id] = $cur[$id] ?? null;
                        $cur[$id]  = $entry;
                    }
                }
                if ($prev) {
                    $data['global_colors'] = $cur;
                    update_option('et_global_data', $data);
                    $backup['colors'] = $prev;
                    $styles['kitChanged'] += count($prev);
                }
            }
            if ($g['options']) {
                $theme = get_option('et_divi', []);
                $theme = is_array($theme) ? $theme : [];
                $merge = ApplyPlan::mergeSettings($theme, $g['options']);
                if ($merge['changed'] > 0) {
                    update_option('et_divi', $merge['merged']);
                    $backup['options'] = $merge['backup'];
                    $styles['themeChanged'] = $merge['changed'];
                }
            }
            if ($backup) {
                $backup['createdAt'] = gmdate('c');
                update_option(ApplyRunner::BACKUP_PREFIX . $jobId, $backup, false);
                $styles['backupKey'] = ApplyRunner::BACKUP_PREFIX . $jobId;
            }
            $styles['applied'] = $styles['kitChanged'] + $styles['themeChanged'] > 0;
        }

        $failed = count($errors);
        $did    = $pagesDone || $mediaDone || $layoutStats['imported'] || $styles['applied'];
        return [
            'ok'      => true,
            'status'  => $failed === 0 ? 'done' : ($did ? 'partial' : 'failed'),
            'job'     => $jobId,
            'pages'   => $pagesDone,
            'media'   => ['imported' => $mediaDone, 'skipped' => $mediaSkipped],
            'widgets' => ['imported' => 0, 'reused' => 0, 'renamed' => 0, 'skipped' => 0],
            'design'  => ['tokens' => count($g['colors']), 'fontFiles' => 0, 'fontLinks' => 0, 'fontFilesSkipped' => 0],
            'layouts' => $layoutStats,
            'styles'  => $styles,
            'errors'  => array_slice($errors, 0, 20),
            'untouched' => true,
        ];
    }
}
