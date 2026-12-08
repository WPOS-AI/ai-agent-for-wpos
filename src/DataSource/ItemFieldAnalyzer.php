<?php
/**
 * Decides which expensive item fields a widget's templates can actually read.
 *
 * The posts data source builds `content` (the full `the_content` filter chain,
 * shortcodes and blocks included) and `excerpt` for every listed post. A grid
 * or a sitemap that prints only title and URL pays for all of it. This static
 * pass over the Twig source tells the data source when it may skip them.
 *
 * It is deliberately conservative. A field is skipped only when every use of
 * the item variables is one of a short list of provably safe forms:
 * `item.name`, `item['name']`, `items|length`, `x is defined`, a bare item in
 * an `if` condition, and `for x in items` (x then counts as an item too).
 * Anything else that could hand a whole item to code that reads it by key
 * (`{{ item }}`, `component('c', {post: item})`, `put_items()`, `debug()`,
 * `{% for v in item %}`, any use of `loop` beyond its counters (index, first, ...) or `_parent`, `item|join`, `{% set x = item %}`, dynamic subscripts,
 * pluck/where with a variable key, includes, macros, unknown functions or
 * tags, an unterminated tag) means "needed", so the output stays identical
 * whenever a template might read the field.
 *
 * @package WPOS
 */

namespace WPOS\DataSource;

defined('ABSPATH') || exit;

final class ItemFieldAnalyzer
{
    /** Fields that cost real work to build. */
    public const HEAVY_FIELDS = ['content', 'excerpt'];

    /** Context variables that are the item list. */
    private const LIST_VARS = ['items'];

    /** Context variables that are a single item (loop variables are added per template). */
    private const ITEM_VARS = ['item', 'first_item', 'last_item'];

    /** Twig tags that cannot move an item anywhere but a variable the analysis tracks. */
    private const SAFE_TAGS = ['if', 'elseif', 'else', 'endif', 'for', 'endfor', 'set', 'endset'];

    /** Functions that take no whole item and read nothing from the template context. */
    private const SAFE_FUNCTIONS = [
        'range', 'min', 'max', 'date',
        'get_permalink', 'get_the_title', 'get_the_excerpt', 'get_the_content',
        'get_post_thumbnail', 'wp_get_attachment_image', 'wp_get_attachment_url',
        'home_url', 'site_url', 'admin_url', 'plugins_url',
        'get_avatar', 'get_avatar_url', 'is_user_logged_in', 'current_user_can',
        'date_i18n', 'human_time_diff', 'current_time',
        'icon', 'image', 'render_attr',
    ];

    /** Words that look like calls (`and (x)`) but are operators. */
    private const OPERATOR_WORDS = [
        'and', 'or', 'not', 'in', 'is', 'if', 'elseif', 'for', 'set', 'xor', 'matches', 'by', 'as', 'with',
    ];

    /**
     * Heavy fields the given Twig sources may read.
     *
     * @param list<string> $templates html/css/js template sources, as they will be rendered
     * @return list<string> subset of HEAVY_FIELDS
     */
    public static function heavyFieldsNeeded(array $templates): array
    {
        if (trim(implode('', $templates)) === '') {
            return self::HEAVY_FIELDS; // nothing to analyse: unknown means all
        }
        $tags = [];
        foreach ($templates as $tpl) {
            $found = self::tags((string) $tpl);
            if ($found === null) {
                return self::HEAVY_FIELDS; // a tag the pass cannot delimit
            }
            array_push($tags, ...$found);
        }
        if (self::isOpaque($tags)) {
            return self::HEAVY_FIELDS;
        }
        $code = implode(' ', array_column($tags, 'body'));
        $needed = [];
        foreach (self::HEAVY_FIELDS as $field) {
            if (preg_match('/\b' . $field . '\b/i', $code)) {
                $needed[] = $field;
            }
        }
        return $needed;
    }

    /**
     * Adds the derived `fields` option to a posts data source config when the
     * widget's templates provably skip content and/or excerpt. An explicit
     * `fields` in the config always wins; unknown leaves the config untouched.
     *
     * The templates analysed are the ones TemplateRenderer renders: the output of
     * the `wpos/template/{html,css,js}` filters, so a listener that
     * injects `item.content` is seen. (Those filters run once more here, at
     * fetch time; they are pure string filters by contract.)
     *
     * Filter `wpos/data_source/posts_fields` (array|null, WidgetDefinition):
     * receives the heavy fields the templates need (a subset of `content`,
     * `excerpt`); return null, or an array naming both, to force "build everything".
     *
     * Contract for listeners: when this narrows the field set, the `content` /
     * `excerpt` of every item is '' unless the templates read it. That is what
     * `wpos/data_source/items` and `wpos/render/output` /
     * `wpos/render/params` listeners receive. A listener that reads those
     * fields must return null here (or add them to the array it returns).
     */
    public static function withTemplateFields(string $type, array $config, \WPOS\Widget\WidgetDefinition $definition): array
    {
        if ($type !== 'posts' || array_key_exists('fields', $config)) {
            return $config;
        }
        $name = $definition->getName();
        $templates = [];
        foreach ($definition->getTemplates() as $kind => $tpl) {
            $templates[] = (string) apply_filters('wpos/template/' . $kind, $tpl, $name);
        }
        $fields = self::heavyFieldsNeeded($templates);
        $fields = apply_filters('wpos/data_source/posts_fields', $fields, $definition);
        if (is_array($fields) && count(array_intersect(self::HEAVY_FIELDS, $fields)) < count(self::HEAVY_FIELDS)) {
            $config['fields'] = array_values($fields);
        }
        return $config;
    }

    /**
     * Every {{ }} and {% %} of a template as ['tag' => first word or '', 'body' => source].
     * Comments ({# #}) are dropped. Null when a delimiter is left over (unterminated tag).
     *
     * @return list<array{tag:string,body:string}>|null
     */
    private static function tags(string $tpl): ?array
    {
        $tpl = (string) preg_replace('/\{#.*?#\}/s', '', $tpl);
        $tags = [];
        $rest = (string) preg_replace_callback(
            '/\{\{[-~]?(.*?)[-~]?\}\}|\{%[-~]?(.*?)[-~]?%\}/s',
            static function (array $m) use (&$tags): string {
                if (isset($m[2]) && $m[2] !== '') {
                    $first = preg_match('/^\s*([A-Za-z_]+)/', $m[2], $w) ? strtolower($w[1]) : '?';
                    $tags[] = ['tag' => $first, 'body' => $m[2]];
                } elseif ($m[1] !== '') {
                    $tags[] = ['tag' => '', 'body' => $m[1]];
                }
                return '';
            },
            $tpl
        );
        if (strpos($rest, '{{') !== false || strpos($rest, '{%') !== false || strpos($rest, '{#') !== false) {
            return null;
        }
        return $tags;
    }

    /** String literal contents replaced by S so words and brackets inside them read as nothing. */
    private static function mask(string $code): string
    {
        return (string) preg_replace_callback(
            '/\'(?:\\\\.|[^\'\\\\])*\'|"(?:\\\\.|[^"\\\\])*"/s',
            static fn (array $m): string => $m[0][0] . 'S' . $m[0][0],
            $code
        );
    }

    /**
     * Constructs that can reach a field without naming it.
     *
     * @param list<array{tag:string,body:string}> $tags
     */
    private static function isOpaque(array $tags): bool
    {
        $masked = [];
        foreach ($tags as $t) {
            if ($t['tag'] !== '' && !in_array($t['tag'], self::SAFE_TAGS, true)) {
                return true; // include, embed, macro, import, block, extends, apply, with, do, ...
            }
            if (strpos($t['body'], '#{') !== false) {
                return true; // string interpolation can embed a whole item
            }
            $masked[] = ['tag' => $t['tag'], 'body' => self::mask($t['body'])];
        }
        $code = implode(' ', array_column($masked, 'body'));

        $patterns = [
            '/\[\s*[^\'"\s\d\]]/',                                  // variable subscript: item[field]
            '/\battribute\s*\(/i',
            '/\|\s*(?:json_encode|keys|merge|join|map|reduce|filter|sort|batch|column|find)\b/i',
            '/\|\s*(?:pluck|where)\b(?!\s*\(\s*([\'"])S\1)/i',      // pluck/where with a non-literal key
            '/\b(?:dump|debug|put_items|get_items|component|include|embed|source|import|from|use|macro|_context|_self|_parent|_key|_seq)\b/i',
            '/\bfor\s+\w+\s*,\s*\w+\s+in\b/i',                      // key => value loop
            // `loop` is a whole context object (loop.parent is the outer context): only its
            // counters are safe. Anything else (`set l = loop`, loop['parent'], loop|x,
            // loop.parent, a bare loop) is opaque.
            '/(?<![.\w$])loop\b(?!\s*\.\s*(?:index0?|revindex0?|first|last|length)(?![\w(]))/i',
        ];
        foreach ($patterns as $p) {
            if (preg_match($p, $code)) {
                return true;
            }
        }
        foreach ($masked as $t) {
            if (preg_match('/^\s*(?:items?|first_item|last_item)\s*$/i', $t['body'])) {
                return true;
            }
        }

        // Any function we do not know receives whatever its arguments say.
        $noFilters = (string) preg_replace('/\|\s*[A-Za-z_]\w*/', '|', $code);
        if (preg_match_all('/(?<![.\w$])([A-Za-z_]\w*)\s*\(/', $noFilters, $m)) {
            foreach ($m[1] as $fn) {
                $fn = strtolower($fn);
                if (!in_array($fn, self::SAFE_FUNCTIONS, true) && !in_array($fn, self::OPERATOR_WORDS, true)) {
                    return true;
                }
            }
        }

        return self::itemEscapes($masked);
    }

    /**
     * True when an item variable is used in a way that is not provably a field read.
     *
     * @param list<array{tag:string,body:string}> $tags masked
     */
    private static function itemEscapes(array $tags): bool
    {
        $lists = self::LIST_VARS;
        $items = self::ITEM_VARS;
        $skip = [];
        // Pass 1: `for x in items` makes x an item (any order, any scope: conservative).
        foreach ($tags as $i => $t) {
            if ($t['tag'] !== 'for') {
                continue;
            }
            if (!preg_match('/^\s*for\s+(\w+)\s+in\s+(.+?)\s*$/is', $t['body'], $m)) {
                return true;
            }
            $iter = '/^(?:' . implode('|', $lists) . ')(?:\s*\|\s*(?:slice|reverse)\s*(?:\([^()]*\))?)*$/i';
            if (preg_match($iter, $m[2])) {
                $items[] = $m[1];
                $skip[$i] = true;
            }
        }
        $names = implode('|', array_map('preg_quote', array_merge($lists, $items)));
        $isList = static fn (string $n): bool => in_array(strtolower($n), $lists, true);

        // Pass 2: every remaining use.
        foreach ($tags as $i => $t) {
            if (isset($skip[$i])) {
                continue;
            }
            $cond = $t['tag'] === 'if' || $t['tag'] === 'elseif';
            if (!preg_match_all('/(?<![\w.$])(' . $names . ')\b/', $t['body'], $m, PREG_OFFSET_CAPTURE)) {
                continue;
            }
            foreach ($m[1] as [$name, $off]) {
                // `'x' in item` tests the item's values: not a field read we can name.
                if ($cond && preg_match('/\bin\s*$/i', substr($t['body'], 0, $off))) {
                    return true;
                }
                if (!self::useIsSafe(substr($t['body'], $off + strlen($name)), $isList($name), $cond)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Whether what follows an item variable is one of the provably safe forms. */
    private static function useIsSafe(string $rest, bool $isList, bool $inCondition): bool
    {
        $rest = ltrim($rest);
        if ($isList && preg_match('/^\[\s*\d+\s*\]/', $rest, $m)) {
            // items[0] is one item: keep classifying what follows it.
            return self::useIsSafe(substr($rest, strlen($m[0])), false, $inCondition);
        }
        if (preg_match('/^\.\s*[A-Za-z_]\w*+(?!\s*\()/', $rest)) {
            return !$isList; // item.name; items.name is not a field read
        }
        if (!$isList && preg_match('/^\[\s*([\'"])S\1\s*\]/', $rest)) {
            return true;     // item['name']
        }
        if (preg_match('/^\|\s*length\b/i', $rest)) {
            return true;
        }
        if ($isList && preg_match('/^\|\s*pluck\s*\(\s*([\'"])S\1\s*\)/i', $rest)) {
            return true;
        }
        if (preg_match('/^is\s/i', $rest)) {
            return true;     // item is defined, items is empty
        }
        return $inCondition && ($rest === '' || !in_array($rest[0], ['|', '[', '.', '('], true));
    }
}
