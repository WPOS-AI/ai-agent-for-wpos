<?php
/**
 * The plugins and themes a transfer did NOT install, listed for the user.
 *
 * Used when this build does not install code during a transfer: the
 * WordPress.org edition (feature `transfer_code_install` is off), or a full
 * build on a site that forbids file changes (DISALLOW_FILE_MODS, or a
 * `file_mod_allowed` filter refusing the 'wpos_transfer' context).
 *
 * Nothing here touches the filesystem, installs, activates or switches
 * anything. It reads the source's catalogue from the payload, compares it with
 * what this site already has, and returns the gaps so the screen and the agent
 * can tell the user what to install and activate by hand.
 *
 * The summaries keep the shape of CodeInstaller's (installed / activated /
 * skipped / failed, plus active_installed for themes) so every reader of
 * `summary.plugins` and `summary.themes` keeps working, and add
 * `manual_install_required`: one entry per item, each with
 * {slug, name, version, status, active}.
 *
 *   status 'manual_install_required'     not on this site, or older here
 *   status 'manual_activation_required'  here, but inactive and active on the source
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

if (!defined('ABSPATH')) {
    exit;
}

class ManualInstall {

    const STATUS_INSTALL  = 'manual_install_required';
    const STATUS_ACTIVATE = 'manual_activation_required';

    /**
     * The source's plugins this site still needs.
     *
     * @return array{installed:int, activated:int, skipped:int, failed:array, manual_install_required:array}
     */
    public static function plugins(array $payload, array &$result): array {
        $summary = ['installed' => 0, 'activated' => 0, 'skipped' => 0, 'failed' => [], 'manual_install_required' => []];

        $catalogue = $payload['plugins'] ?? null;
        if (!is_array($catalogue) || empty($catalogue['items'])) {
            return $summary;
        }

        if (!function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $installed = get_plugins();
        $selfSlug  = defined('WPOS_BASENAME') ? dirname(WPOS_BASENAME) : '';

        foreach (Triage::orderPlugins((array) $catalogue['items']) as $item) {
            $slug = (string) ($item['slug'] ?? '');
            $file = (string) ($item['file'] ?? '');
            $name = (string) ($item['name'] ?? $slug);
            if ($slug === '' || $file === '' || $slug === $selfSlug) {
                continue;
            }
            $version = (string) ($item['version'] ?? '');
            $active  = !empty($item['active']);
            $have    = $installed[$file]['Version'] ?? null;

            if ($have !== null && version_compare((string) $have, $version !== '' ? $version : '0', '>=')) {
                if ($active && !is_plugin_active($file)) {
                    $summary['manual_install_required'][] = self::entry($slug, $name, $version, self::STATUS_ACTIVATE, true);
                } else {
                    $summary['skipped']++;
                }
                continue;
            }
            $summary['manual_install_required'][] = self::entry($slug, $name, $version, self::STATUS_INSTALL, $active);
        }

        $names = self::names($summary['manual_install_required']);
        if ($names) {
            $result['errors'][] = sprintf(
                /* translators: %s: a comma-separated list of plugin names. */
                __('Plugins are not copied by this edition. Install and activate these on this site to match the source: %s.', 'ai-agent-for-wpos'),
                implode(', ', $names)
            );
        }

        return $summary;
    }

    /**
     * The source's themes this site still needs. Never switches theme: the
     * site stays on the theme it has until the user installs and activates
     * the source's one.
     *
     * @return array{installed:int, activated:string, skipped:int, failed:array, active_installed:bool, manual_install_required:array}
     */
    public static function themes(array $payload, array &$result): array {
        $summary = [
            'installed'               => 0,
            'activated'               => '',
            'skipped'                 => 0,
            'failed'                  => [],
            'active_installed'        => false,
            'manual_install_required' => [],
        ];

        $themes = $payload['themes'] ?? null;
        if (!is_array($themes) || empty($themes['items'])) {
            return $summary;
        }

        $stylesheet = (string) ($themes['stylesheet'] ?? '');
        $renders    = array_filter([(string) ($themes['template'] ?? ''), $stylesheet]);

        foreach ((array) $themes['items'] as $item) {
            $item = (array) $item;
            $slug = (string) ($item['slug'] ?? '');
            if ($slug === '') {
                continue;
            }
            $name    = (string) ($item['name'] ?? $slug);
            $version = (string) ($item['version'] ?? '');
            $have    = wp_get_theme($slug);

            if ($have->exists()
                && version_compare((string) $have->get('Version'), $version !== '' ? $version : '0', '>=')) {
                if ($slug === $stylesheet && get_stylesheet() !== $stylesheet) {
                    $summary['manual_install_required'][] = self::entry($slug, $name, $version, self::STATUS_ACTIVATE, true);
                } else {
                    $summary['skipped']++;
                }
                continue;
            }
            /* Only the theme the source renders with (and its parent) is worth
               naming; the rest of the wardrobe is listed but not announced. */
            $summary['manual_install_required'][] = self::entry($slug, $name, $version, self::STATUS_INSTALL, in_array($slug, $renders, true));
        }

        if ($stylesheet !== '' && get_stylesheet() === $stylesheet) {
            $summary['activated'] = $stylesheet;
        }

        $needed = array_filter($summary['manual_install_required'], static function ($e) {
            return !empty($e['active']);
        });
        $names = self::names($needed);
        if ($names) {
            $result['errors'][] = sprintf(
                /* translators: %s: a theme name, or a parent and child theme. */
                __('Themes are not copied by this edition, so this site is still on its own theme. To match the source, install and activate: %s.', 'ai-agent-for-wpos'),
                implode(', ', $names)
            );
        }

        return $summary;
    }

    private static function entry(string $slug, string $name, string $version, string $status, bool $active): array {
        return [
            'slug'    => $slug,
            'name'    => $name,
            'version' => $version,
            'status'  => $status,
            'active'  => $active,
        ];
    }

    /** @return string[] */
    private static function names(array $entries): array {
        return array_values(array_map(static function ($e) {
            $label = (string) ($e['name'] ?: $e['slug']);
            return $e['status'] === self::STATUS_ACTIVATE
                /* translators: %s: plugin or theme name. */
                ? sprintf(__('%s (installed, needs activating)', 'ai-agent-for-wpos'), $label)
                : $label;
        }, $entries));
    }
}
