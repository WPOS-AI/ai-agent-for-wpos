<?php
/**
 * Applies a template snapshot to this site: a preview (nothing written) or an import (new DRAFT pages, new media).
 *
 * What it never does: delete, replace or edit any page, media file, option or user that was already here. Pages are created new,
 * as drafts, with new ids and slugs that are unique against the site; media is added as new attachments (a file name that exists
 * gets another name); the global styles and theme settings are opt-in, change only the keys the template carries, and the values
 * they replace are kept in a backup option. The decisions live in ApplyPlan (pure, tested); this class does the WordPress calls.
 *
 * Asked for by the WPOS backend only (the site's MCP key), with the zip it read from its own storage and checked.
 *
 * @package WPOS
 */

namespace WPOS\Templates;

use WPOS\Chat\Transfer\Archive;
use WPOS\Elementor\DocumentCss;

if (!defined('ABSPATH')) {
    exit;
}

final class ApplyRunner {

    const LOCK         = 'wpos_tpl_apply_lock';
    const RESULT_PREFIX = 'wpos_tpl_apply_';
    const BACKUP_PREFIX = 'wpos_tpl_backup_';
    const LOCK_SECONDS = 600;

    /**
     * @param string               $body    the zip
     * @param string               $mode    'preview' | 'apply'
     * @param array<string,bool>   $options ApplyPlan::options()
     * @param string               $jobKey  ApplyPlan::jobKey() ('' for a preview)
     * @return array<string,mixed>|\WP_Error
     */
    public static function handle(string $body, string $mode, array $options, string $jobKey) {
        if (!class_exists('ZipArchive')) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_NO_ZIP, __('This site cannot read zip files (the PHP zip extension is missing).', 'ai-agent-for-wpos'), ['status' => 501]);
        }
        if ($body === '' || strlen($body) > ApplyPlan::MAX_ARCHIVE) {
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
            $opened = true;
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

    /** Reads and checks the archive's listing and its JSON parts. @return array<string,mixed>|\WP_Error */
    private static function read(\ZipArchive $zip) {
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $s = $zip->statIndex($i);
            if ($s === false) {
                return new \WP_Error('wpos_apply_unreadable', __('The template file could not be read.', 'ai-agent-for-wpos'), ['status' => 422]);
            }
            $entries[] = ['name' => (string) $s['name'], 'size' => (int) $s['size'], 'comp' => (int) $s['comp_size']];
        }
        $problem = ApplyPlan::archiveProblem($entries);
        if ($problem !== null) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_ARCHIVE_PREFIX . $problem, __('The template file is not in the expected format, so nothing was applied.', 'ai-agent-for-wpos'), ['status' => 422]);
        }
        $json = static function (string $name) use ($zip) {
            $text = $zip->getFromName($name);
            return $text === false ? null : json_decode($text, true);
        };
        $manifest = $json('manifest.json');
        $pages    = $json('content/pages.json');
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== SnapshotPlan::FORMAT || ($manifest['builder'] ?? '') !== SnapshotPlan::BUILDER || !is_array($pages)) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_FORMAT, __('The template was made in a format this plugin does not know. Update the WPOS plugin and try again.', 'ai-agent-for-wpos'), ['status' => 422]);
        }
        $kit   = $json('content/kit.json');
        $theme = $json('content/theme.json');
        $index = $json('media/index.json');
        $widgets = ApplyPlan::importableWidgets($json('content/widgets.json'));
        $sizes = [];
        foreach ($entries as $e) {
            $sizes[$e['name']] = $e['size'];
        }
        $design = ApplyPlan::importableDesign($json('content/design.json'), $sizes);
        return [
            'manifest' => $manifest,
            'pages'    => ApplyPlan::importablePages($pages),
            'kit'      => is_array($kit) && isset($kit['settings']) && is_array($kit['settings']) ? $kit['settings'] : [],
            'theme'    => is_array($theme) ? $theme : [],
            'media'    => self::mediaEntries($index, $entries),
            'widgets'  => $widgets['widgets'],
            'widgetsMissing' => $widgets['missing'],
            'design'   => $design,
        ];
    }

    /**
     * The media the snapshot lists, only those whose file is really in the archive, with a type and size the export allows.
     *
     * @param mixed $index
     * @param list<array{name:string,size:int,comp:int}> $entries
     * @return list<array{id:int,file:string,mime:string,bytes:int,alt:string}>
     */
    private static function mediaEntries($index, array $entries): array {
        if (!is_array($index)) {
            return [];
        }
        $sizes = [];
        foreach ($entries as $e) {
            $sizes[$e['name']] = $e['size'];
        }
        $out = [];
        foreach ($index as $m) {
            if (!is_array($m) || !isset($m['id'], $m['file'], $m['mime']) || !is_int($m['id']) || !is_string($m['file']) || !is_string($m['mime'])) {
                continue;
            }
            if (!isset($sizes[$m['file']]) || !ApplyPlan::entryAllowed($m['file']) || strpos($m['file'], 'media/') !== 0) {
                continue;
            }
            if (!SnapshotPlan::mediaAllowed($m['mime'], $sizes[$m['file']])) {
                continue;
            }
            $out[] = ['id' => $m['id'], 'file' => $m['file'], 'mime' => $m['mime'], 'bytes' => $sizes[$m['file']], 'alt' => mb_substr((string) ($m['alt'] ?? ''), 0, 300), 'urls' => self::mediaUrls($m)];
        }
        return $out;
    }

    public static function slugExists(string $slug, string $type): bool {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status NOT IN ('auto-draft', 'inherit') LIMIT 1",
            $slug,
            $type
        ));
    }

    public static function titleExists(string $title, string $type): bool {
        global $wpdb;
        return $title !== '' && (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts} WHERE post_title = %s AND post_type = %s AND post_status IN ('publish', 'draft', 'pending', 'private', 'future') LIMIT 1",
            $title,
            $type
        ));
    }

    /** @return array<string,string> slug => version of the active plugins */
    private static function activePlugins(): array {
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
        return $active;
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
        $slugs    = ApplyPlan::planSlugs($pages, [self::class, 'slugExists']);
        $byId     = array_column($slugs, null, 'id');

        $previewPages = [];
        foreach ($pages as $p) {
            $s = $byId[$p['id']];
            $previewPages[] = [
                'id'          => $p['id'],
                'type'        => $p['type'],
                'title'       => $p['title'],
                'wantedSlug'  => $s['wanted'],
                'finalSlug'   => $s['final'],
                'renamed'     => $s['renamed'],
                'titleExists' => self::titleExists($p['title'], $p['type']),
                'elementor'   => isset($p['meta']['_elementor_data']),
            ];
        }

        $elementor = defined('ELEMENTOR_VERSION');
        if (!$elementor) {
            $add('builder', 'block', __('Elementor is not active on this site. Activate it to apply this template.', 'ai-agent-for-wpos'));
        } else {
            $built = (string) ($manifest['builder_version'] ?? '');
            if ($built !== '' && version_compare((string) ELEMENTOR_VERSION, $built, '<')) {
                $add('builder', 'warn', sprintf(
                    /* translators: 1: this site's Elementor version, 2: the version the template was made with */
                    __('This site runs Elementor %1$s; the template was made with %2$s. Some widgets may not look the same.', 'ai-agent-for-wpos'),
                    (string) ELEMENTOR_VERSION,
                    $built
                ));
            } else {
                $add('builder', 'ok', __('Elementor is active.', 'ai-agent-for-wpos'));
            }
        }

        $active   = self::activePlugins();
        $plugins  = [];
        foreach ((array) ($manifest['required_plugins'] ?? []) as $req) {
            if (!is_array($req) || !isset($req['slug']) || !is_string($req['slug'])) {
                continue;
            }
            $slug    = $req['slug'];
            $isOn    = isset($active[$slug]);
            $plugins[] = ['slug' => $slug, 'name' => (string) ($req['name'] ?? $slug), 'active' => $isOn, 'version' => $isOn ? $active[$slug] : '', 'minVersion' => (string) ($req['min_version'] ?? '')];
            if (!$isOn && $slug !== 'elementor') {
                $add('plugin_' . $slug, 'warn', sprintf(
                    /* translators: %s: plugin name */
                    __('%s is not active. The pages are imported as drafts but may not display properly until it is installed.', 'ai-agent-for-wpos'),
                    (string) ($req['name'] ?? $slug)
                ));
            }
        }

        $themeInfo = (array) ($snapshot['theme'] ?? []);
        $stylesheet = (string) ($themeInfo['stylesheet'] ?? '');
        $themeState = ['stylesheet' => $stylesheet, 'name' => (string) ($themeInfo['name'] ?? ''), 'version' => (string) ($themeInfo['version'] ?? ''), 'installed' => false, 'active' => false];
        if ($stylesheet !== '') {
            $themeState['installed'] = wp_get_theme($stylesheet)->exists();
            $themeState['active']    = get_stylesheet() === $stylesheet;
            if (!$themeState['active']) {
                $add('theme', 'warn', $themeState['installed']
                    ? __('The template was made with a different theme than the one active here. Its theme settings are not applied.', 'ai-agent-for-wpos')
                    : __('The theme the template was made with is not installed. Its theme settings are not applied.', 'ai-agent-for-wpos'));
            }
        }

        $kitKeys   = count($snapshot['kit']);
        $themeMods = isset($themeInfo['mods']) && is_array($themeInfo['mods']) ? SnapshotPlan::themeMods($themeInfo['mods']) : [];
        $kitChange = 0;
        if ($kitKeys > 0) {
            $kitId   = (int) get_option('elementor_active_kit', 0);
            $current = $kitId > 0 ? get_post_meta($kitId, '_elementor_page_settings', true) : [];
            $kitChange = ApplyPlan::mergeSettings(is_array($current) ? $current : [], $snapshot['kit'])['changed'];
        }
        $themeChange = 0;
        if ($themeState['active'] && $themeMods) {
            $cur = get_theme_mods();
            $themeChange = ApplyPlan::mergeSettings(is_array($cur) ? $cur : [], $themeMods)['changed'];
        }

        // Custom widgets: what each would be here (new, the same one already here, or installed under another name), and what is missing.
        $widgetPlan = self::planWidgets($snapshot['widgets']);
        $widgetRows = array_map(static fn($w) => ['name' => $w['name'], 'title' => $w['title'], 'status' => $w['status'], 'finalName' => $w['final'], 'hasDataSource' => $w['has_data_source']], $widgetPlan);
        $usedHere   = [];
        foreach ($pages as $p) {
            if (isset($p['meta']['_elementor_data']) && is_string($p['meta']['_elementor_data'])) {
                SnapshotPlan::widgetNames(json_decode($p['meta']['_elementor_data'], true), $usedHere);
            }
        }
        $unavailable = [];
        $carried     = array_column($snapshot['widgets'], null, 'name');
        foreach (array_keys($usedHere) as $name) {
            if (!isset($carried[$name]) && !self::widgetRegistered($name)) {
                $unavailable[] = $name;
            }
        }
        if ($unavailable) {
            // The pages would come out with empty sections: not applied. (An up-to-date template always carries its widgets.)
            $add('widgets_missing', 'block', sprintf(
                /* translators: %s: widget names */
                __('This template is incomplete: its pages need custom widgets that it does not contain (%s).', 'ai-agent-for-wpos'),
                implode(', ', array_slice($unavailable, 0, 8))
            ));
        }
        if ($widgetPlan && empty($options['importWidgets'])) {
            $add('widgets_off', 'warn', __('The template\'s custom widgets are not being imported, so the pages that use them will show empty.', 'ai-agent-for-wpos'));
        }

        // Pages that point at the template's GLOBAL colours or fonts (Elementor's __globals__) draw them from the kit. Without the template's
        // global styles those references find nothing here and fall back to this site's defaults (a white text on a white page, say).
        if ($kitKeys > 0 && empty($options['applyStyles'])) {
            foreach ($pages as $p) {
                if (isset($p['meta']['_elementor_data']) && is_string($p['meta']['_elementor_data']) && preg_match('/"__globals__"\s*:\s*\{\s*"/', $p['meta']['_elementor_data']) === 1) {
                    $add('globals', 'warn', __('Some pages use the global colours or fonts of the template. Tick "Also apply the global styles and theme settings" or they may look different here.', 'ai-agent-for-wpos'));
                    break;
                }
            }
        }

        $uploads = wp_upload_dir();
        if (!empty($uploads['error']) && count($snapshot['media']) > 0 && !empty($options['importMedia'])) {
            $add('uploads', 'block', __('This site cannot write to its media folder, so the template images cannot be imported.', 'ai-agent-for-wpos'));
        }
        if (!$pages && empty($snapshot['media'])) {
            $add('empty', 'block', __('The template has nothing to import.', 'ai-agent-for-wpos'));
        }

        $blocked = false;
        foreach ($checks as $c) {
            if ($c['status'] === 'block') {
                $blocked = true;
            }
        }
        $counts = wp_count_posts('page');
        return [
            'ok'        => true,
            'canApply'  => !$blocked,
            'pages'     => $previewPages,
            'media'     => ['count' => count($snapshot['media']), 'bytes' => array_sum(array_column($snapshot['media'], 'bytes'))],
            'design'    => ['tokens' => count($snapshot['design']['tokens']), 'families' => array_slice($snapshot['design']['families'], 0, 12), 'fontLinks' => count($snapshot['design']['links']), 'fontFiles' => count($snapshot['design']['faces'])],
            'widgets'   => ['count' => count($widgetRows), 'new' => count(array_filter($widgetRows, static fn($w) => $w['status'] === 'new')), 'reused' => count(array_filter($widgetRows, static fn($w) => $w['status'] === 'same')), 'renamed' => count(array_filter($widgetRows, static fn($w) => $w['status'] === 'renamed')), 'list' => array_slice($widgetRows, 0, 60), 'unavailable' => array_slice($unavailable, 0, 20)],
            'styles'    => ['kitKeys' => $kitKeys, 'kitWouldChange' => $kitChange, 'themeKeys' => count($themeMods), 'themeWouldChange' => $themeChange, 'themeApplicable' => $themeState['active']],
            'theme'     => $themeState,
            'plugins'   => $plugins,
            'builder'   => ['active' => $elementor, 'version' => $elementor ? (string) ELEMENTOR_VERSION : '', 'builtWith' => (string) ($manifest['builder_version'] ?? '')],
            'checks'    => $checks,
            'existing'  => ['pages' => (int) ($counts->publish ?? 0) + (int) ($counts->draft ?? 0) + (int) ($counts->private ?? 0)],
            'willChange' => 'nothing_existing',
        ];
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
        $previous = get_option(self::RESULT_PREFIX . $jobKey, null);
        if (is_array($previous)) {
            $previous['replayed'] = true;
            return $previous;
        }
        if (empty($preview['canApply'])) {
            return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_BLOCKED, __('This template cannot be applied to this site yet. See the checks for what to fix.', 'ai-agent-for-wpos'), ['status' => 409, 'checks' => $preview['checks']]);
        }
        if (empty($options['importPages']) && empty($options['importMedia']) && empty($options['applyStyles']) && empty($options['importWidgets']) && empty($options['importDesign'])) {
            return new \WP_Error('wpos_apply_nothing', __('Nothing was selected to import.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        // Raise the limit, never lower it: 0 means unlimited (the CLI default, and what a test run uses), and a 300 second cap
        // would then kill the rest of that process once it is hit.
        $limit = (int) ini_get('max_execution_time');
        if (function_exists('set_time_limit') && $limit !== 0 && $limit < 300) {
            @set_time_limit(300);
        }
        if (!add_option(self::LOCK, (string) time(), '', 'no')) {
            if (time() - (int) get_option(self::LOCK, 0) < self::LOCK_SECONDS) {
                return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_APPLY_BUSY, __('Another template is being applied to this site right now. Try again in a few minutes.', 'ai-agent-for-wpos'), ['status' => 409]);
            }
            update_option(self::LOCK, (string) time(), false);
        }
        try {
            $result = self::importAll($snapshot, $zip, $options, $jobKey);
            if (!is_wp_error($result)) {
                update_option(self::RESULT_PREFIX . $jobKey, $result, false);
            }
            return $result;
        } finally {
            delete_option(self::LOCK);
        }
    }

    /**
     * @param array<string,mixed> $snapshot
     * @param array<string,bool>  $options
     * @return array<string,mixed>
     */
    private static function importAll(array $snapshot, \ZipArchive $zip, array $options, string $jobKey): array {
        $jobId = substr($jobKey, 0, 16);
        $errors = [];

        // 1. media: new attachments only
        $map = [];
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
                $att = wp_insert_attachment([
                    'post_mime_type' => $m['mime'],
                    'post_title'     => preg_replace('/\.[^.]+$/', '', $name),
                    'post_status'    => 'inherit',
                    'post_content'   => '',
                ], $upload['file'], 0, true);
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
                $url = wp_get_attachment_url($att);
                $map[$m['id']] = ['id' => (int) $att, 'url' => $url ? (string) $url : $upload['url']];
                $mediaDone++;
            }
        }

        // 1b. custom widgets: new ones only (never an edit of one that is here); one that is the same is reused, one that differs is
        //     installed under another name and the pages are pointed at that name
        $widgetNames = [];
        $widgetStats = ['imported' => 0, 'reused' => 0, 'renamed' => 0, 'skipped' => 0];
        // the addresses media had where the template came from, for the ones that were imported here
        $swap = [];
        foreach ($snapshot['media'] as $m) {
            if (isset($map[$m['id']])) {
                foreach ($m['urls'] as $old) {
                    // an address written without a host (/wp-content/uploads/...) stays without one: the path of the new file
                    $new = $map[$m['id']]['url'];
                    $swap[$old] = $old[0] === '/' ? (string) (wp_parse_url($new, PHP_URL_PATH) ?: $new) : $new;
                }
            }
        }
        if (!empty($options['importWidgets']) && $snapshot['widgets']) {
            $repo = new \WPOS\Database\WidgetRepository();
            foreach (self::planWidgets($snapshot['widgets']) as $w) {
                if ($w['status'] === 'same') {
                    $widgetStats['reused']++;
                    continue;
                }
                $t = $w['templates'];
                foreach (['html', 'css', 'js'] as $k) {
                    $t[$k] = $swap ? strtr((string) $t[$k], $swap) : (string) $t[$k];
                }
                $id = $repo->create([
                    'name'      => $w['final'],
                    'title'     => $w['title'],
                    'icon'      => $w['icon'],
                    'templates' => $t,
                    'config'    => ['controls' => ApplyPlan::swapUrls($w['config']['controls'], $swap), 'data_source' => null, 'options' => ApplyPlan::swapUrls($w['config']['options'], $swap)],
                    'is_active' => 1,
                ]);
                if (!$id) {
                    $widgetStats['skipped']++;
                    $errors[] = ['where' => 'widget ' . $w['name'], 'message' => 'not created'];
                    continue;
                }
                $widgetStats['imported']++;
                if ($w['final'] !== $w['name']) {
                    $widgetNames[$w['name']] = $w['final'];
                    $widgetStats['renamed']++;
                }
            }
        }

        // 2. styles and theme settings: only when asked, only the keys the template carries, the old values kept
        $styles = ['applied' => false, 'kitChanged' => 0, 'themeChanged' => 0, 'backupKey' => null, 'note' => null];
        if (!empty($options['applyStyles'])) {
            $backup = [];
            $kitId  = (int) get_option('elementor_active_kit', 0);
            if ($snapshot['kit'] && $kitId > 0) {
                $current = get_post_meta($kitId, '_elementor_page_settings', true);
                $merge   = ApplyPlan::mergeSettings(is_array($current) ? $current : [], ApplyPlan::remapMedia($snapshot['kit'], $map));
                if ($merge['changed'] > 0) {
                    $backup['kit'] = ['id' => $kitId, 'previous' => $merge['backup']];
                    update_post_meta($kitId, '_elementor_page_settings', $merge['merged']);
                    $styles['kitChanged'] = $merge['changed'];
                }
            }
            $theme = (array) ($snapshot['theme'] ?? []);
            $mods  = isset($theme['mods']) && is_array($theme['mods']) ? SnapshotPlan::themeMods($theme['mods']) : [];
            if ($mods && ($theme['stylesheet'] ?? '') === get_stylesheet()) {
                if (isset($mods['custom_logo']) && isset($map[(int) $mods['custom_logo']])) {
                    $mods['custom_logo'] = $map[(int) $mods['custom_logo']]['id'];
                } elseif (isset($mods['custom_logo'])) {
                    unset($mods['custom_logo']); // a logo that was not imported must not point at some other file here
                }
                $cur   = get_theme_mods();
                $merge = ApplyPlan::mergeSettings(is_array($cur) ? $cur : [], $mods);
                if ($merge['changed'] > 0) {
                    $backup['theme'] = ['stylesheet' => get_stylesheet(), 'previous' => $merge['backup']];
                    foreach (array_keys($merge['backup']) as $key) {
                        set_theme_mod($key, $merge['merged'][$key]);
                    }
                    $styles['themeChanged'] = $merge['changed'];
                }
            } elseif ($mods) {
                $styles['note'] = 'theme_settings_not_applied_other_theme';
            }
            if ($backup) {
                $backup['createdAt'] = gmdate('c');
                update_option(self::BACKUP_PREFIX . $jobId, $backup, false);
                $styles['backupKey'] = self::BACKUP_PREFIX . $jobId;
            }
            $styles['applied'] = $styles['kitChanged'] + $styles['themeChanged'] > 0;
        }

        // 3. pages: new drafts, in an order where a parent exists before its child
        $created = [];
        $idMap   = [];
        if (!empty($options['importPages'])) {
            $oldUrls = [];
            foreach ($snapshot['pages'] as $p) {
                if (isset($p['meta']['_elementor_data']) && is_string($p['meta']['_elementor_data'])) {
                    ApplyPlan::collectMediaUrls(json_decode($p['meta']['_elementor_data'], true), $oldUrls);
                }
            }
            $slugs = array_column(ApplyPlan::planSlugs($snapshot['pages'], [self::class, 'slugExists']), null, 'id');
            foreach ($snapshot['pages'] as $p) {
                $meta = $p['meta'];
                if (isset($meta['_elementor_data']) && is_string($meta['_elementor_data'])) {
                    $data = json_decode($meta['_elementor_data'], true);
                    if (is_array($data)) {
                        $meta['_elementor_data'] = wp_json_encode(ApplyPlan::renameWidgetTypes(ApplyPlan::swapUrls(ApplyPlan::remapMedia($data, $map), $swap), $widgetNames), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    }
                }
                if (isset($meta['_elementor_page_settings']) && is_array($meta['_elementor_page_settings'])) {
                    $meta['_elementor_page_settings'] = ApplyPlan::remapMedia($meta['_elementor_page_settings'], $map);
                }
                $parent = $p['parent'] > 0 && isset($idMap[$p['parent']]) ? $idMap[$p['parent']] : 0;
                $pid = wp_insert_post(wp_slash([
                    'post_type'    => $p['type'],
                    'post_status'  => 'draft',
                    'post_title'   => $p['title'],
                    'post_name'    => $slugs[$p['id']]['final'],
                    'post_content' => ApplyPlan::remapContent($p['content'], $map, $oldUrls),
                    'post_excerpt' => $p['excerpt'],
                    'menu_order'   => $p['menu_order'],
                    'post_parent'  => $parent,
                ]), true);
                if (is_wp_error($pid) || !$pid) {
                    $errors[] = ['where' => 'page ' . $p['title'], 'message' => is_wp_error($pid) ? $pid->get_error_message() : 'not created'];
                    continue;
                }
                foreach ($meta as $key => $value) {
                    update_post_meta($pid, $key, is_string($value) ? wp_slash($value) : $value);
                }
                update_post_meta($pid, '_wpos_tpl_job', $jobId);
                $idMap[$p['id']] = (int) $pid;
                $created[] = [
                    'id'            => (int) $pid,
                    'type'          => $p['type'],
                    'title'         => $p['title'],
                    'slug'          => (string) get_post_field('post_name', $pid),
                    'requestedSlug' => $slugs[$p['id']]['wanted'],
                    'renamed'       => $slugs[$p['id']]['renamed'],
                    'status'        => 'draft',
                    'editUrl'       => admin_url('post.php?post=' . $pid . '&action=edit'),
                    'builderUrl'    => isset($meta['_elementor_data']) ? admin_url('post.php?post=' . $pid . '&action=elementor') : null,
                ];
            }
        }

        // 4. design: the creator's colours and fonts, kept WITH the pages that were created (post meta) and printed on those pages only
        $designStats = ['tokens' => 0, 'fontFiles' => 0, 'fontLinks' => 0, 'fontFilesSkipped' => 0];
        $design      = $snapshot['design'];
        if (!empty($options['importDesign']) && $created && ($design['tokens'] || $design['links'] || $design['faces'])) {
            $faces = [];
            $up    = wp_upload_dir();
            if ($design['faces'] && empty($up['error'])) {
                $dir = rtrim((string) $up['basedir'], '/\\') . '/wpos-tpl-fonts/' . $jobId;
                if (wp_mkdir_p($dir)) {
                    foreach ($design['faces'] as $i => $face) {
                        $bytes = $zip->getFromName($face['file']);
                        if ($bytes === false || strlen($bytes) <= 0 || strlen($bytes) > SnapshotPlan::MAX_FONT_BYTES || !SnapshotPlan::fontSignatureOk(substr($bytes, 0, 4), $face['format'])) {
                            $designStats['fontFilesSkipped']++;
                            continue;
                        }
                        $name = sanitize_file_name(($i + 1) . '-' . preg_replace('/^\d+-/', '', basename($face['file'])));
                        if ($name === '' || file_put_contents($dir . '/' . $name, $bytes) === false) {
                            $designStats['fontFilesSkipped']++;
                            continue;
                        }
                        $faces[] = ['family' => $face['family'], 'style' => $face['style'], 'weight' => $face['weight'], 'format' => $face['format'], 'url' => rtrim((string) $up['baseurl'], '/') . '/wpos-tpl-fonts/' . $jobId . '/' . rawurlencode($name)];
                        $designStats['fontFiles']++;
                    }
                } else {
                    $designStats['fontFilesSkipped'] = count($design['faces']);
                }
            }
            $blob = wp_json_encode(['tokens' => $design['tokens'], 'links' => $design['links'], 'faces' => $faces], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            foreach ($created as $c) {
                if (!empty($c['builderUrl'])) {
                    update_post_meta($c['id'], DesignPrint::META, wp_slash((string) $blob));
                }
            }
            $designStats['tokens']    = count($design['tokens']);
            $designStats['fontLinks'] = count($design['links']);
        }

        // Clear the Elementor caches of the documents this import wrote, and only those: the pages it created and, when the
        // template's global styles changed it, the active kit (its post-<kit>.css carries the --e-global-* variables the pages
        // read). files_manager->clear_cache() (elementor/core/files/manager.php, Elementor 3.x to 4.3.5) would have deleted
        // every page's CSS on the site, so every page regenerated on its next view.
        $touched = array_map(static function (array $c): int {
            return (int) $c['id'];
        }, $created);
        if ($styles['kitChanged'] > 0) {
            $touched[] = (int) get_option('elementor_active_kit', 0);
        }
        self::clearDocumentCss($touched);

        $failed = count($errors);
        return [
            'ok'      => true,
            'status'  => $failed === 0 ? 'done' : ($created || $mediaDone ? 'partial' : 'failed'),
            'job'     => $jobId,
            'pages'   => $created,
            'media'   => ['imported' => $mediaDone, 'skipped' => $mediaSkipped],
            'widgets' => $widgetStats,
            'design'  => $designStats,
            'styles'  => $styles,
            'errors'  => array_slice($errors, 0, 20),
            'untouched' => true,
        ];
    }

    /**
     * Per-document Elementor cache clear for each id (DocumentCss), never throwing: the cache is rebuilt on the next view,
     * which is not worth failing a finished import for.
     *
     * @param list<int> $postIds
     */
    private static function clearDocumentCss(array $postIds): void {
        foreach (array_unique(array_filter($postIds)) as $postId) {
            try {
                DocumentCss::clear((int) $postId);
            } catch (\Throwable $e) {
                // see above
            }
        }
    }

    /** The addresses a media entry was known by on the site it came from (at most 12, each a plain string). @param array<string,mixed> $m @return list<string> */
    private static function mediaUrls(array $m): array {
        $out = [];
        foreach ((array) ($m['urls'] ?? []) as $u) {
            if (is_string($u) && $u !== '' && strlen($u) <= 2048 && count($out) < 12) {
                $out[] = $u;
            }
        }
        if (is_string($m['url'] ?? null) && $m['url'] !== '' && strlen($m['url']) <= 2048 && !in_array($m['url'], $out, true)) {
            $out[] = $m['url'];
        }
        return $out;
    }

    /** Is a widget by this name registered with Elementor here (database or code)? */
    private static function widgetRegistered(string $name): bool {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->widgets_manager)) {
            return false;
        }
        return \Elementor\Plugin::$instance->widgets_manager->get_widget_types('ewb_' . $name) !== null;
    }

    /**
     * What each custom widget of the snapshot would be on this site: 'new' (no widget by that name), 'same' (the very same widget is
     * already here: reused), or 'renamed' (a DIFFERENT widget has the name: this one is installed as name_2, name_3, ... so nothing
     * here is overwritten). The names it hands out are decided here, once, so a preview and the apply that follows agree.
     *
     * @param list<array<string,mixed>> $widgets
     * @return list<array<string,mixed>> each widget plus 'status' and 'final'
     */
    private static function planWidgets(array $widgets): array {
        $repo = new \WPOS\Database\WidgetRepository();
        $taken = [];
        $out   = [];
        foreach ($widgets as $w) {
            $name     = (string) $w['name'];
            // The table is asked, not a cache: a widget is 'here' only if its row is.
            $existing = $repo->nameExists($name) ? $repo->findByName($name) : null;
            $status   = 'new';
            $final    = $name;
            if ($existing !== null || $repo->nameExists($name) || self::widgetRegistered($name)) {
                $mine = $existing !== null ? $repo->export($existing->getId()) : null;
                if ($mine !== null && ApplyPlan::widgetFingerprint(['templates' => $mine['templates'], 'config' => $mine['config']]) === ApplyPlan::widgetFingerprint($w)) {
                    $status = 'same';
                } else {
                    $status = 'renamed';
                    $n = 2;
                    do {
                        $final = substr($name, 0, 54) . '_' . $n++;
                    } while ($n < 500 && (isset($taken[$final]) || $repo->nameExists($final) || self::widgetRegistered($final)));
                }
            }
            $taken[$final] = true;
            $out[] = $w + ['status' => $status, 'final' => $final];
        }
        return $out;
    }

    /** Does a file's content match the type it is declared to be? (the extension and the index are not trusted) */
    private static function bytesMatch(string $bytes, string $mime): bool {
        if (!function_exists('finfo_open')) {
            return false;
        }
        $f = finfo_open(FILEINFO_MIME_TYPE);
        $seen = $f ? (string) finfo_buffer($f, $bytes) : '';
        if ($seen === $mime) {
            return true;
        }
        // fonts and mp4 are reported differently by different libmagic builds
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
}
