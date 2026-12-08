<?php
/**
 * "Does the site look the same?" for gb_theme (spec/gutenberg-engine 01 §9.6): a snapshot taken before and
 * after a theme switch or a save, in the same request, then compared check by check.
 *
 * A snapshot holds:
 *  - `settings`: wp_get_global_settings() with every preset list reduced to slug => entry (name left out, the
 *    origins merged in core's order, a later origin winning), so a custom colour that became a theme colour
 *    with the same value counts as the same;
 *  - `styles`: wp_get_global_styles() (custom CSS included, styles.css);
 *  - `customizer_css`: wp_get_custom_css() (the Customizer's Additional CSS, keyed by theme);
 *  - `template:<slug>` / `template_part:<slug>`: the content the active theme resolves for each slug
 *    (get_block_template), with the `theme` attribute of template-part blocks taken out (core injects the
 *    active stylesheet, which is the point of the switch);
 *  - `render:<slug>`: the front-page, page and single templates rendered in context with the engine's L3
 *    render (Validate\RenderCheck, 04 §8), normalised: the verify stamps go, and numbers core counts up per
 *    request (wp-container-…-is-layout-N, modal-N, …) become N.
 *
 * Caches are dropped before each snapshot (UndoState::cleanThemeCaches) so the second one sees the new theme.
 *
 * Owner: GB-THEME. Spec: 01 §9.6.
 *
 * @package WPOS\GutenbergEngine\Theme
 */

namespace WPOS\GutenbergEngine\Theme;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Validate\RenderCheck;
use WPOS\Undo\UndoState;

final class LookCheck
{
    /** Templates rendered (the first of the front group that exists, then page and single). */
    public const RENDERED = [['front-page', 'home', 'index'], ['page', 'singular', 'index'], ['single', 'singular', 'index']];

    /**
     * @param list<string> $templates template slugs to compare beyond the rendered ones
     * @param list<string> $parts part slugs to compare
     * @return array<string,string> check => fingerprint text
     */
    public function snapshot(array $templates, array $parts): array
    {
        UndoState::cleanThemeCaches();
        $out = [];
        $out['settings'] = self::canonical(self::flattenPresets((array) wp_get_global_settings()));
        $out['styles'] = self::canonical((array) wp_get_global_styles());
        $out['customizer_css'] = function_exists('wp_get_custom_css') ? (string) wp_get_custom_css() : '';
        $stylesheet = get_stylesheet();
        foreach (array_unique($templates) as $slug) {
            $out['template:' . $slug] = self::content($stylesheet, $slug, 'wp_template');
        }
        foreach (array_unique($parts) as $slug) {
            $out['template_part:' . $slug] = self::content($stylesheet, $slug, 'wp_template_part');
        }
        $done = [];
        foreach (self::RENDERED as $group) {
            foreach ($group as $slug) {
                if (isset($done[$slug])) {
                    break;
                }
                $t = get_block_template($stylesheet . '//' . $slug, 'wp_template');
                if ($t instanceof \WP_Block_Template) {
                    $done[$slug] = true;
                    $out['render:' . $group[0]] = $this->render($stylesheet, $slug, (string) $t->content);
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * @param array<string,string> $before
     * @param array<string,string> $after
     * @return array{same:bool,checks:list<array{what:string,same:bool,detail?:string}>}
     */
    public static function compare(array $before, array $after): array
    {
        $checks = [];
        $same = true;
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $what) {
            $a = $before[$what] ?? null;
            $b = $after[$what] ?? null;
            $row = ['what' => $what, 'same' => $a === $b];
            if ($a !== $b) {
                $same = false;
                $row['detail'] = $a === null ? 'only after' : ($b === null ? 'only before' : self::firstDifference($a, $b));
            }
            $checks[] = $row;
        }
        return ['same' => $same, 'checks' => $checks];
    }

    /** "at <offset>: …before… | …after…" around the first differing byte. */
    public static function firstDifference(string $a, string $b): string
    {
        $n = min(strlen($a), strlen($b));
        $i = 0;
        while ($i < $n && $a[$i] === $b[$i]) {
            $i++;
        }
        $from = max(0, $i - 30);
        return "at {$i}: …" . substr($a, $from, 90) . '… | …' . substr($b, $from, 90) . '…';
    }

    /** Template content with template-part `theme` attributes taken out (any theme: compared across a switch). */
    public static function content(string $stylesheet, string $slug, string $type): string
    {
        $t = get_block_template($stylesheet . '//' . $slug, $type);
        if (!$t instanceof \WP_Block_Template) {
            return '(none)';
        }
        return trim(ChildTheme::withoutThemeAttribute((string) $t->content, null));
    }

    private function render(string $stylesheet, string $slug, string $content): string
    {
        $doc = new DocumentRef(
            doc: "template:{$stylesheet}//{$slug}",
            kind: DocumentRef::KIND_TEMPLATE,
            id: "{$stylesheet}//{$slug}",
            postId: null,
            postType: 'wp_template',
            status: 'publish',
            title: $slug,
            source: DocumentRef::SOURCE_LIVE,
            targetId: null,
            slug: $slug,
        );
        // Comment walkers count rows across renders (even/odd, thread-alt): start each render at zero.
        $GLOBALS['comment_alt'] = 0;
        $GLOBALS['comment_thread_alt'] = 0;
        $GLOBALS['comment_depth'] = 1;
        $html = '';
        (new RenderCheck(null, null, static function (string $h) use (&$html): void {
            $html = $h;
        }))->check($doc, Tree::parse($content));
        return self::normalize($html);
    }

    /** Rendered HTML without the verify stamps, and digits in the attributes core numbers per request made N. */
    public static function normalize(string $html): string
    {
        $html = (string) preg_replace('/ ' . preg_quote(RenderCheck::ATTRIBUTE, '/') . '="[^"]*"/', '', $html);
        // Attributes core fills from per-request counters (ids, labels of untitled menus, container classes).
        $html = (string) preg_replace_callback(
            '/\b(id|for|class|aria-[a-z-]+|data-wp-[a-z-]+)=("[^"]*"|\'[^\']*\')/',
            static fn (array $m): string => $m[1] . '=' . preg_replace('/\d+/', 'N', $m[2]),
            $html
        );
        // core/navigation numbers a repeated menu name in its aria-label (" 2", "Menu 2"): a second render repeats it.
        $html = (string) preg_replace('/ aria-label="\s*N"/', '', $html);
        return (string) preg_replace('/ aria-label="([^"]*?) N"/', ' aria-label="$1"', $html);
    }

    /**
     * Settings with each preset list as slug => entry without its name, origins merged in core's order.
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public static function flattenPresets(array $settings): array
    {
        $paths = class_exists('\WP_Theme_JSON') ? array_map(static fn (array $m): array => $m['path'], \WP_Theme_JSON::PRESETS_METADATA) : ThemeJson::PRESET_PATHS;
        $nodes = [[]];
        foreach (array_keys((array) ($settings['blocks'] ?? [])) as $block) {
            $nodes[] = ['blocks', (string) $block];
        }
        foreach ($nodes as $node) {
            foreach ($paths as $path) {
                $full = array_merge($node, $path);
                $value = ThemeJson::get($settings, $full);
                if (!is_array($value)) {
                    continue;
                }
                $lists = array_is_list($value) ? [$value] : array_values(array_intersect_key($value, array_flip(ThemeJson::ORIGINS)));
                $flat = [];
                foreach ($lists as $list) {
                    foreach ((array) $list as $entry) {
                        if (is_array($entry) && is_string($entry['slug'] ?? null)) {
                            unset($entry['name']);
                            ksort($entry);
                            $flat[$entry['slug']] = $entry;
                        }
                    }
                }
                ksort($flat);
                $settings = self::set($settings, $full, $flat);
            }
        }
        return $settings;
    }

    /** @param list<string> $path */
    private static function set(array $data, array $path, mixed $value): array
    {
        $ref = &$data;
        foreach ($path as $p) {
            if (!isset($ref[$p]) || !is_array($ref[$p])) {
                $ref[$p] = [];
            }
            $ref = &$ref[$p];
        }
        $ref = $value;
        return $data;
    }

    private static function canonical(mixed $v): string
    {
        $sort = static function ($x) use (&$sort) {
            if (!is_array($x)) {
                return $x;
            }
            if (!array_is_list($x)) {
                ksort($x);
            }
            return array_map($sort, $x);
        };
        return (string) json_encode($sort($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
