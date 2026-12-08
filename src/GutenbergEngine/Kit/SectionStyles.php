<?php
/**
 * Section styles (block style variations, 02 §6.6): the engine's registrations in option wpos_gb_block_styles,
 * registered with register_block_style() on init; their styles live in the user layer at
 * styles.blocks.<type>.variations.<name> and stage, preview and publish with the kit (D8).
 *
 * Row: {name, label, block_types, state: "live"|"staged", deleted?: true, live?: {label, block_types}}. One row per
 * name. A staged change of a live style keeps the live version in `live`, so the live set stays registered (and
 * discard can restore it); a staged delete is `deleted: true` until publish.
 *
 * Why registration is needed: the user layer keeps a variation only when it is registered for that block
 * (WP_Theme_JSON::get_valid_block_style_variations reads `styleVariations` from get_blocks_metadata(), which picks up
 * new WP_Block_Styles_Registry entries in the same request; class-wp-theme-json.php:1091 constructor, 7.1.5). The
 * user layer is sanitized again on every read (WP_Theme_JSON_Resolver::get_user_data), so live styles are registered
 * on every request, staged ones in preview requests (Preview::appliedOverlay() with a kit) and while gb_kit and
 * gb_publish check or save the layer. A name another theme or plugin registered for the block is never re-registered.
 *
 * register_block_style( $block_name, ['name', 'label'] ) (wp-includes/blocks.php:2706). The `style_data` form
 * (class-wp-block-styles-registry.php:60, injected into the theme origin by
 * WP_Theme_JSON_Resolver::inject_variations_from_block_styles_registry, :988) is not used: the styles are user-layer
 * data so that they stage and publish with the kit (02 §6.6).
 *
 * Owner: GB-KIT. Spec: 02 §6.6.
 *
 * @package WPOS\GutenbergEngine\Kit
 */

namespace WPOS\GutenbergEngine\Kit;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Preview;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class SectionStyles
{
    public const OPTION = GlobalStyles::BLOCK_STYLES_OPTION;

    public const SOURCES = ['live', 'staged'];

    /** A section style name: what is-style-<name> and the registry accept (lowercase slug). */
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/';

    /** @var array<string,true> "type|name" this process registered (so a later register() does not skip them) */
    private static array $ours = [];

    /**
     * Register the live section styles (init); in a preview request with the staged kit, the staged versions.
     * Hooks `init` when it has not fired yet; idempotent.
     */
    public function register(): void
    {
        if (!function_exists('register_block_style')) {
            return;
        }
        if (function_exists('did_action') && function_exists('add_action') && !did_action('init')) {
            add_action('init', function (): void {
                $this->registerNow();
            }, 20);
            return;
        }
        $this->registerNow();
    }

    /**
     * The registrations of $source: `live` (what is live now, a staged change shown as its live version) or
     * `staged` (the rows with a staged change, `deleted: true` for a staged delete).
     *
     * @return list<array<string,mixed>>
     */
    public function registrations(string $source): array
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw EngineError::invalidInput("unknown section style source \"{$source}\"", ['source' => $source]);
        }
        $rows = $this->rows();
        return $source === 'live' ? array_values(self::liveOf($rows)) : array_values(self::stagedOf($rows));
    }

    // -----------------------------------------------------------------
    // Added by GB-KIT (not in the GB-FOUND interface table)
    // -----------------------------------------------------------------

    /** @return list<array<string,mixed>> the stored rows (bad rows dropped) */
    public function rows(): array
    {
        $raw = function_exists('get_option') ? get_option(self::OPTION, []) : [];
        $raw = is_string($raw) ? json_decode($raw, true) : $raw;
        return self::clean(is_array($raw) ? $raw : []);
    }

    /** Store $rows (only when they changed). */
    public function save(array $rows): void
    {
        $rows = self::clean($rows);
        if ($rows === $this->rows()) {
            return;
        }
        if ($rows === []) {
            delete_option(self::OPTION);
            return;
        }
        update_option(self::OPTION, $rows);
    }

    /**
     * Register $rows' versions for this request: `staged` registers every staged (not deleted) row as well as
     * the live set (gb_kit's sanitize check, gb_publish before its save, preview). $rows: rows not saved yet.
     */
    public function registerSet(string $which, ?array $rows = null): void
    {
        $rows ??= $this->rows();
        $set = $which === 'staged' ? self::effectiveOf($rows) : self::liveOf($rows);
        foreach ($set as $row) {
            self::registerRow($row);
        }
    }

    /**
     * gb_publish of the kit (04 §3.3 step 2): staged rows become live (deleted ones go) and the new live set is
     * registered in this request before the user layer is saved; deleted rows are unregistered.
     */
    public function publish(): void
    {
        $rows = $this->rows();
        foreach (self::stagedOf($rows) as $row) {
            if (!empty($row['deleted'])) {
                self::unregisterRow($row);
            }
        }
        $published = self::published($rows);
        $this->save($published);
        foreach (self::liveOf($published) as $row) {
            self::registerRow($row);
        }
    }

    /** gb_discard of the kit (04 §4.1): staged changes are dropped, live versions restored. */
    public function discard(): bool
    {
        $rows = $this->rows();
        if (self::stagedOf($rows) === []) {
            return false;
        }
        $this->save(self::discarded($rows));
        return true;
    }

    // -----------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------

    /** @return list<array<string,mixed>> rows with a name, label, block types and state, one per name */
    public static function clean(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['name']) || !is_string($row['name']) || $row['name'] === '') {
                continue;
            }
            $r = [
                'name' => $row['name'],
                'label' => (string) ($row['label'] ?? $row['name']),
                'block_types' => array_values(array_unique(array_map('strval', (array) ($row['block_types'] ?? [])))),
                'state' => ($row['state'] ?? 'live') === 'staged' ? 'staged' : 'live',
            ];
            if ($r['state'] === 'staged') {
                if (!empty($row['deleted'])) {
                    $r['deleted'] = true;
                }
                if (is_array($row['live'] ?? null)) {
                    $r['live'] = [
                        'label' => (string) ($row['live']['label'] ?? $r['label']),
                        'block_types' => array_values(array_map('strval', (array) ($row['live']['block_types'] ?? []))),
                    ];
                }
            }
            $out[$r['name']] = $r;
        }
        return array_values($out);
    }

    /** @return array<string,array<string,mixed>> name => the live version {name, label, block_types, state: live} */
    public static function liveOf(array $rows): array
    {
        $out = [];
        foreach (self::clean($rows) as $r) {
            if ($r['state'] === 'live') {
                $out[$r['name']] = ['name' => $r['name'], 'label' => $r['label'], 'block_types' => $r['block_types'], 'state' => 'live'];
            } elseif (isset($r['live'])) {
                $out[$r['name']] = ['name' => $r['name'], 'label' => $r['live']['label'], 'block_types' => $r['live']['block_types'], 'state' => 'live'];
            }
        }
        return $out;
    }

    /** @return array<string,array<string,mixed>> name => the staged row (without its live copy) */
    public static function stagedOf(array $rows): array
    {
        $out = [];
        foreach (self::clean($rows) as $r) {
            if ($r['state'] === 'staged') {
                unset($r['live']);
                $out[$r['name']] = $r;
            }
        }
        return $out;
    }

    /** @return array<string,array<string,mixed>> name => what is live once the staged kit is published */
    public static function effectiveOf(array $rows): array
    {
        $out = self::liveOf($rows);
        foreach (self::stagedOf($rows) as $name => $r) {
            if (!empty($r['deleted'])) {
                unset($out[$name]);
                continue;
            }
            $out[$name] = ['name' => $name, 'label' => $r['label'], 'block_types' => $r['block_types'], 'state' => 'live'];
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /** section_style.set: a staged registration (a live one keeps its live version in `live`). */
    public static function upsertStaged(array $rows, string $name, string $label, array $types): array
    {
        $rows = self::byName(self::clean($rows));
        $old = $rows[$name] ?? null;
        $row = ['name' => $name, 'label' => $label, 'block_types' => array_values(array_unique(array_map('strval', $types))), 'state' => 'staged'];
        if ($old !== null) {
            if ($old['state'] === 'live') {
                $row['live'] = ['label' => $old['label'], 'block_types' => $old['block_types']];
            } elseif (isset($old['live'])) {
                $row['live'] = $old['live'];
            }
        }
        $rows[$name] = $row;
        return array_values($rows);
    }

    /** section_style.delete: a staged-only row goes, a live one is marked deleted until publish. */
    public static function deleteStaged(array $rows, string $name): array
    {
        $rows = self::byName(self::clean($rows));
        $old = $rows[$name] ?? null;
        if ($old === null) {
            return array_values($rows);
        }
        if ($old['state'] === 'staged' && !isset($old['live'])) {
            unset($rows[$name]);
            return array_values($rows);
        }
        $live = $old['state'] === 'live' ? ['label' => $old['label'], 'block_types' => $old['block_types']] : $old['live'];
        $rows[$name] = ['name' => $name, 'label' => $live['label'], 'block_types' => $live['block_types'], 'state' => 'staged', 'deleted' => true, 'live' => $live];
        return array_values($rows);
    }

    /** The rows after a publish: staged changes applied, deleted rows gone. */
    public static function published(array $rows): array
    {
        $out = [];
        foreach (self::clean($rows) as $r) {
            if ($r['state'] === 'staged' && !empty($r['deleted'])) {
                continue;
            }
            $out[] = ['name' => $r['name'], 'label' => $r['label'], 'block_types' => $r['block_types'], 'state' => 'live'];
        }
        return $out;
    }

    /** The rows after a discard: staged changes dropped, live versions back. */
    public static function discarded(array $rows): array
    {
        return array_values(self::liveOf($rows));
    }

    // -----------------------------------------------------------------

    private function registerNow(): void
    {
        $staged = false;
        if (class_exists(Preview::class)) {
            $overlay = Preview::appliedOverlay();
            $staged = is_array($overlay) && is_string($overlay['kit'] ?? null) && $overlay['kit'] !== '';
        }
        try {
            $this->registerSet($staged ? 'staged' : 'live');
        } catch (\Throwable $e) {
            // Never break a page load over a bad option.
            if (function_exists('error_log')) {
                error_log('[wpos] gb section styles: ' . $e->getMessage()); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- records a swallowed failure so a page load is never broken.
            }
        }
    }

    /** Register one row for each of its block types, unless another theme or plugin owns that name there. */
    private static function registerRow(array $row): void
    {
        if (!class_exists('\WP_Block_Styles_Registry') || !function_exists('register_block_style')) {
            return;
        }
        $registry = \WP_Block_Styles_Registry::get_instance();
        foreach ((array) $row['block_types'] as $type) {
            $key = $type . '|' . $row['name'];
            if ($registry->is_registered($type, $row['name']) && !isset(self::$ours[$key])) {
                continue;
            }
            // wp-includes/blocks.php:2706 register_block_style( $block_name, $style_properties ).
            register_block_style($type, ['name' => $row['name'], 'label' => $row['label']]);
            self::$ours[$key] = true;
        }
    }

    private static function unregisterRow(array $row): void
    {
        if (!function_exists('unregister_block_style')) {
            return;
        }
        foreach ((array) $row['block_types'] as $type) {
            $key = $type . '|' . $row['name'];
            if (isset(self::$ours[$key])) {
                unregister_block_style($type, $row['name']);
                unset(self::$ours[$key]);
            }
        }
    }

    /** @return array<string,array<string,mixed>> */
    private static function byName(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            $out[$r['name']] = $r;
        }
        return $out;
    }

    /** True when $name was registered for $type by this engine in this process (tests, KitOps). */
    public static function isOurs(string $type, string $name): bool
    {
        return isset(self::$ours[$type . '|' . $name]);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
