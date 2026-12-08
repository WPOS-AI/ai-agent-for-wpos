<?php
/**
 * Re-encodes block-comment attributes before content is saved.
 *
 * A request without `unfiltered_html` (every API-key call: there is no
 * WordPress user) runs post content through kses. Core's pre_kses filter
 * wp_pre_kses_less_than() HTML-escapes any `<…` run that meets another `<`
 * before a `>`, so a block comment whose attribute JSON holds a raw `<`
 * (`<!-- wp:x {"body":"<p>Hi</p>"} /-->`) is stored as
 * `&lt;!-- wp:x {&quot;body&quot;:…` — the block is gone and its HTML
 * renders as text. Gutenberg never writes that: serialize_block_attributes()
 * encodes `<` as `\u003c`. Hand-written markup (an agent, or a tool layer that
 * decoded the \u escapes in transit) does.
 *
 * normalise() runs such content through parse_blocks() + serialize_blocks(),
 * which re-encodes every attribute the way core does, so kses leaves the
 * delimiters alone. Content with no raw `<` inside any block's attributes is
 * returned byte for byte, so well-formed markup is never churned.
 *
 * When one attribute does hold a raw `<`, the WHOLE document is re-serialised,
 * not just that delimiter: serialize_blocks() drops the default `core/`
 * namespace, normalises delimiter whitespace and re-encodes every block's
 * attributes the core way (`--` becomes `\u002d\u002d`, `<` becomes `\u003c`, …).
 * The values are identical; expect that diff noise in the revision.
 *
 * Callers: the plugin's create/update page and post routes, and (through
 * registerRestInsertFilters()) core /wp/v2 post writes dispatched by the site
 * MCP bridge or made with no user, when kses is going to filter the content.
 *
 * @package WPOS\Content
 */

namespace WPOS\Content;

defined('ABSPATH') || exit;

final class BlockMarkup
{
    /**
     * A block delimiter, as WP_Block_Parser::next_token() matches it.
     */
    private const DELIMITER = '/<!--[ \t\f\r\n]+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)[ \t\f\r\n]+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}[ \t\f\r\n]+\/?-->).)*+)?}[ \t\f\r\n]+)?(?P<void>\/)?-->/s';

    /**
     * $content with block attributes core-encoded when (and only when) one of
     * them holds a raw `<` that kses would turn into a broken delimiter.
     * Anything that is not a string is returned as it came.
     *
     * @param mixed $content
     * @return mixed
     */
    public static function normalise($content)
    {
        if (!is_string($content) || !self::needsNormalising($content)
            || !function_exists('parse_blocks') || !function_exists('serialize_blocks')) {
            return $content;
        }
        $blocks = parse_blocks($content);
        // An attribute string the parser does not decode parses to null and would be serialised without its
        // attributes: never serialise those.
        if (self::attributesAllDecoded($blocks)) {
            $serialized = serialize_blocks($blocks);
            if (!self::needsNormalising($serialized)) {
                return $serialized;
            }
        }
        // From WordPress 7.2 the block parser (WP_Block_Processor) ends a delimiter at the first `-->`, as HTML
        // does, so a delimiter whose attribute JSON holds a raw HTML comment (`"body":"<!-- note -->"`) is not
        // a block to it (freeform text, kept raw by serialize_blocks()) while it was one up to 7.1. Re-encode
        // each delimiter's attributes in place instead, read as the 7.1 parser reads them (DELIMITER); unless
        // that gives content every block of which parses with its attributes, leave it as it was sent.
        $fixed = self::reencodeDelimiters($content);
        return $fixed !== null && !self::needsNormalising($fixed) && self::attributesAllDecoded(parse_blocks($fixed)) ? $fixed : $content;
    }

    /**
     * $content with every delimiter's attribute JSON re-encoded the way serialize_block() writes it
     * (serialize_block_attributes()), everything else byte for byte; null when an attribute string is not a
     * JSON object or core's serializer is not loaded.
     */
    private static function reencodeDelimiters(string $content): ?string
    {
        if (!function_exists('serialize_block_attributes')) {
            return null;
        }
        $failed = false;
        $out = preg_replace_callback(self::DELIMITER, static function (array $m) use (&$failed): string {
            $json = trim((string) ($m['attrs'] ?? ''));
            if ($json === '' || ($m['closer'] ?? '') === '/') {
                return $m[0];
            }
            $attrs = json_decode($json, true);
            if (!is_array($attrs)) {
                $failed = true;
                return $m[0];
            }
            return '<!-- wp:' . ($m['namespace'] ?? '') . $m['name'] . ' '
                . ($attrs !== [] ? serialize_block_attributes($attrs) . ' ' : '')
                . (($m['void'] ?? '') === '/' ? '/' : '') . '-->';
        }, $content);
        return $failed || !is_string($out) ? null : $out;
    }

    /**
     * Hook normaliseRestInsert() onto rest_pre_insert_{post_type} for every
     * REST-exposed post type (core posts/pages/CPTs and templates). Call on
     * rest_api_init, when every post type is registered. Idempotent.
     */
    public static function registerRestInsertFilters(): void
    {
        if (!function_exists('get_post_types')) {
            return;
        }
        foreach (get_post_types(['show_in_rest' => true]) as $postType) {
            $hook = 'rest_pre_insert_' . $postType;
            if (!has_filter($hook, [self::class, 'normaliseRestInsert'])) {
                add_filter($hook, [self::class, 'normaliseRestInsert'], 10, 2);
            }
        }
    }

    /**
     * rest_pre_insert_{post_type}: core-encode block attributes in the prepared
     * post's content, but only for writes this plugin is answerable for and only
     * when kses is about to run:
     *  - the request is a site-MCP bridge dispatch (wp_api_write, wp_rest_call,
     *    the dedicated tools) or has no WordPress user at all (API key), and
     *  - content_save_pre still carries wp_filter_post_kses, i.e. the acting
     *    user lacks unfiltered_html (kses_init re-evaluates on every
     *    wp_set_current_user, so this follows the bridge's run-as user).
     * Block-editor saves by people are never touched; the editor already
     * encodes attributes, so there would be nothing to change anyway.
     *
     * @param mixed $prepared stdClass from prepare_item_for_database(), or WP_Error
     * @param mixed $request
     * @return mixed
     */
    public static function normaliseRestInsert($prepared, $request = null)
    {
        if (!is_object($prepared) || !isset($prepared->post_content) || !is_string($prepared->post_content)) {
            return $prepared;
        }
        if (!self::isApiWrite() || !self::ksesFiltersContent()) {
            return $prepared;
        }
        $prepared->post_content = self::normalise($prepared->post_content);
        return $prepared;
    }

    private static function isApiWrite(): bool
    {
        if (class_exists(\WPOS\SiteMcp\RestBridge::class) && \WPOS\SiteMcp\RestBridge::inBridgeCall()) {
            return true;
        }
        return function_exists('get_current_user_id') && get_current_user_id() === 0;
    }

    private static function ksesFiltersContent(): bool
    {
        return function_exists('has_filter') && has_filter('content_save_pre', 'wp_filter_post_kses') !== false;
    }

    /**
     * Every string value in every block's attributes (recursively) that holds
     * a `<`, joined by newlines: the HTML kses filters inside attribute JSON
     * (filter_block_kses_value()) for a user without unfiltered_html. '' when
     * there are none or the block parser is not loaded.
     */
    public static function attributeMarkup(string $content): string
    {
        if (strpos($content, '<!-- wp:') === false || !function_exists('parse_blocks')) {
            return '';
        }
        $out = [];
        $collect = static function ($value) use (&$collect, &$out): void {
            if (is_string($value)) {
                if (strpos($value, '<') !== false) {
                    $out[] = $value;
                }
            } elseif (is_array($value)) {
                foreach ($value as $v) {
                    $collect($v);
                }
            }
        };
        $walk = static function (array $blocks) use (&$walk, $collect): void {
            foreach ($blocks as $block) {
                if (is_array($block['attrs'] ?? null)) {
                    $collect($block['attrs']);
                }
                if (!empty($block['innerBlocks'])) {
                    $walk($block['innerBlocks']);
                }
            }
        };
        $walk(parse_blocks($content));
        return implode("\n", $out);
    }

    /**
     * True when $content has block markup and at least one delimiter's
     * attribute JSON contains a raw `<`.
     */
    public static function needsNormalising(string $content): bool
    {
        // Same test as has_blocks(), without needing WordPress loaded.
        if (strpos($content, '<!-- wp:') === false) {
            return false;
        }
        if (!preg_match_all(self::DELIMITER, $content, $m)) {
            return false;
        }
        foreach ($m['attrs'] as $attrs) {
            if ($attrs !== '' && strpos($attrs, '<') !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Opening/void delimiters ("wp:name") and closers ("/wp:name") => count.
     * The default "core/" namespace is dropped, as serialize_blocks() does.
     *
     * @return array<string,int>
     */
    public static function delimiterCounts(string $content): array
    {
        $counts = [];
        if (strpos($content, 'wp:') === false || !preg_match_all(self::DELIMITER, $content, $m, PREG_SET_ORDER)) {
            return $counts;
        }
        foreach ($m as $d) {
            $ns = ($d['namespace'] ?? '') === 'core/' ? '' : ($d['namespace'] ?? '');
            $key = (($d['closer'] ?? '') === '/' ? '/wp:' : 'wp:') . $ns . $d['name'];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }

    /**
     * Delimiters that kses turned into text (`&lt;!-- wp:name …`), keyed like
     * delimiterCounts().
     *
     * @return array<string,int>
     */
    public static function escapedDelimiterCounts(string $content): array
    {
        $counts = [];
        if (strpos($content, '&lt;!--') === false
            || !preg_match_all('/&lt;!--[ \t\f\r\n]+(\/)?wp:([a-z][a-z0-9_-]*\/)?([a-z][a-z0-9_-]*)/', $content, $m, PREG_SET_ORDER)) {
            return $counts;
        }
        foreach ($m as $d) {
            $ns = ($d[2] ?? '') === 'core/' ? '' : ($d[2] ?? '');
            $key = (($d[1] ?? '') === '/' ? '/wp:' : 'wp:') . $ns . $d[3];
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }

    /**
     * @param array<int,array<string,mixed>> $blocks
     */
    private static function attributesAllDecoded(array $blocks): bool
    {
        foreach ($blocks as $block) {
            if (($block['blockName'] ?? null) !== null && !is_array($block['attrs'] ?? null)) {
                return false;
            }
            if (!empty($block['innerBlocks']) && !self::attributesAllDecoded($block['innerBlocks'])) {
                return false;
            }
        }
        return true;
    }
}
