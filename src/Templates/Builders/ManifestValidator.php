<?php
/**
 * The shape of a format-2 manifest (every builder but Elementor): a pure function of the data, no WordPress, no files.
 * Format 1 (Elementor) is not checked here: its own code has always read it.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders;

if (!defined('ABSPATH')) {
    exit;
}

final class ManifestValidator {

    const FORMAT = 2;

    /** The files a manifest may name under `globals`: inside content/, plain names, JSON only. */
    const GLOBAL_FILE = '#^content/[a-z0-9][a-z0-9._-]{0,60}\.json$#';

    const SLUG = '#^[a-z0-9][a-z0-9_-]{0,80}$#';

    /**
     * @param mixed $manifest
     * @return list<string> What is wrong, as short codes; empty when the manifest is well formed.
     */
    public static function problems($manifest): array {
        if (!is_array($manifest)) {
            return ['not_an_object'];
        }
        $p = [];
        if (($manifest['format'] ?? null) !== self::FORMAT) {
            $p[] = 'format';
        }
        $builder = $manifest['builder'] ?? null;
        if (!is_string($builder) || $builder === BuilderRegistry::ELEMENTOR || !in_array($builder, BuilderRegistry::KNOWN, true)) {
            $p[] = 'builder';
        }
        foreach (['builder_version', 'flavor', 'wp_version', 'plugin_version'] as $k) {
            if (!isset($manifest[$k]) || !is_string($manifest[$k]) || strlen($manifest[$k]) > 40) {
                $p[] = $k;
            }
        }
        $plugins = $manifest['required_plugins'] ?? null;
        if (!is_array($plugins) || !array_is_list($plugins) || count($plugins) > 20) {
            $p[] = 'required_plugins';
        } else {
            foreach ($plugins as $r) {
                if (!is_array($r) || !isset($r['slug']) || !is_string($r['slug']) || preg_match(self::SLUG, $r['slug']) !== 1) {
                    $p[] = 'required_plugins';
                    break;
                }
            }
        }
        if (isset($manifest['required_theme']) && (!is_string($manifest['required_theme']) || preg_match(self::SLUG, $manifest['required_theme']) !== 1)) {
            $p[] = 'required_theme';
        }
        $globals = $manifest['globals'] ?? [];
        if (!is_array($globals) || !array_is_list($globals) || count($globals) > 20) {
            $p[] = 'globals';
        } else {
            foreach ($globals as $g) {
                if (!is_string($g) || preg_match(self::GLOBAL_FILE, $g) !== 1 || strpos($g, '..') !== false) {
                    $p[] = 'globals';
                    break;
                }
            }
        }
        return array_values(array_unique($p));
    }
}
