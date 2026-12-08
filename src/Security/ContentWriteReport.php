<?php
/**
 * Tells the caller when WordPress changed post content on the way in.
 *
 * A page written by a caller without the `unfiltered_html` capability (every
 * API-key request: it has no WordPress user) goes through wp_kses_post(), which
 * silently deletes tags outside the `post` allowlist: <form>, <input>,
 * <select>, <textarea>, <button>, <iframe>, <script>, <style> and more. The
 * write still returns 200, so an agent that asked for a sign-up form reported a
 * working form while the page held none.
 *
 * The capability gate is a security control and stays as it is. What this adds
 * is the truth: after the write, the stored content is compared with what was
 * sent and the response carries `content_modified_by_sanitizer` plus exactly
 * what was removed, and the human-readable `message` says so.
 *
 * Comparison is structural (element and attribute names), not byte-wise, so
 * kses's harmless normalisation (attribute quoting, entity forms, whitespace)
 * never raises a false alarm.
 *
 * Block delimiters are compared too. kses can HTML-escape a whole block
 * comment (`&lt;!-- wp:…`, PG-056); the block is then gone while its HTML
 * shows up as live tags, so the tag comparison alone sees nothing lost.
 *
 * HTML inside block attribute values is compared as well. For a caller without
 * unfiltered_html, core runs wp_kses on every string attribute value
 * (filter_block_kses_value()); a `<script>` or `onclick` dropped there never
 * shows in the tag comparison, which ignores comments.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

use WPOS\Content\BlockMarkup;

final class ContentWriteReport
{
    /**
     * Element name => count, for every opening tag in $html. Comments (including
     * block-delimiter comments) and CDATA are not elements.
     *
     * @return array<string,int>
     */
    public static function tagCounts(string $html): array
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
        $counts = [];
        if (preg_match_all('/<([a-zA-Z][a-zA-Z0-9:-]*)\b/', $html, $m)) {
            foreach ($m[1] as $tag) {
                $tag = strtolower($tag);
                $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            }
        }
        ksort($counts);
        return $counts;
    }

    /**
     * "tag.attribute" => count, for every attribute on every opening tag.
     *
     * @return array<string,int>
     */
    public static function attributeCounts(string $html): array
    {
        $html = (string) preg_replace('/<!--.*?-->/s', '', $html);
        $counts = [];
        if (!preg_match_all('/<([a-zA-Z][a-zA-Z0-9:-]*)\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/', $html, $tags, PREG_SET_ORDER)) {
            return $counts;
        }
        foreach ($tags as $t) {
            $tag = strtolower($t[1]);
            if (preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:.]*)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?/', $t[2], $a)) {
                foreach ($a[1] as $name) {
                    $key = $tag . '.' . strtolower($name);
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }
        }
        ksort($counts);
        return $counts;
    }

    /**
     * What $stored lost relative to $intended; null when nothing structural
     * was lost.
     *
     * block_attribute_markup_stripped: tags ("<script>") and attributes
     * ("a.onclick") kses removed from HTML inside block attribute values. Only
     * computed when the block parser is loaded and no delimiter was damaged
     * (a damaged block has no attributes left to compare).
     *
     * @return array{stripped_tags:array<string,int>,stripped_attributes:array<string,int>,block_delimiters_damaged:array<string,int>,block_attribute_markup_stripped:array<string,int>}|null
     */
    public static function diff(string $intended, string $stored): ?array
    {
        // A delimiter counts as damaged when it is missing from the stored copy
        // AND shows up there escaped as text, the signature of kses's
        // wp_pre_kses_less_than(). A filter that merely drops comments is not this.
        $lostBlocks = [];
        $escaped = BlockMarkup::escapedDelimiterCounts($stored);
        foreach (self::lost(BlockMarkup::delimiterCounts($intended), BlockMarkup::delimiterCounts($stored)) as $key => $n) {
            if (isset($escaped[$key])) {
                $lostBlocks[$key] = min($n, $escaped[$key]);
            }
        }
        $lostTags = self::lost(self::tagCounts($intended), self::tagCounts($stored));
        $lostAttrs = self::lost(self::attributeCounts($intended), self::attributeCounts($stored));
        // An attribute on a tag that was itself stripped is already reported by the tag.
        foreach (array_keys($lostAttrs) as $key) {
            $tag = substr($key, 0, (int) strpos($key, '.'));
            if (isset($lostTags[$tag])) {
                unset($lostAttrs[$key]);
            }
        }
        $lostInAttrs = [];
        if ($lostBlocks === []) {
            $intendedAttrHtml = BlockMarkup::attributeMarkup($intended);
            if ($intendedAttrHtml !== '') {
                $lostInAttrs = self::lostMarkup($intendedAttrHtml, BlockMarkup::attributeMarkup($stored));
            }
        }
        if ($lostTags === [] && $lostAttrs === [] && $lostBlocks === [] && $lostInAttrs === []) {
            return null;
        }
        return [
            'stripped_tags' => $lostTags,
            'stripped_attributes' => $lostAttrs,
            'block_delimiters_damaged' => $lostBlocks,
            'block_attribute_markup_stripped' => $lostInAttrs,
        ];
    }

    /**
     * Tags ("<tag>") and attributes ("tag.attr") $stored lost against $intended,
     * an attribute on a lost tag folded into the tag.
     *
     * @return array<string,int>
     */
    private static function lostMarkup(string $intended, string $stored): array
    {
        $tags = self::lost(self::tagCounts($intended), self::tagCounts($stored));
        $attrs = self::lost(self::attributeCounts($intended), self::attributeCounts($stored));
        $out = [];
        foreach ($tags as $tag => $n) {
            $out["<{$tag}>"] = $n;
        }
        foreach ($attrs as $key => $n) {
            if (!isset($tags[explode('.', $key, 2)[0]])) {
                $out[$key] = $n;
            }
        }
        return $out;
    }

    /**
     * @param array<string,int> $before
     * @param array<string,int> $after
     * @return array<string,int>
     */
    private static function lost(array $before, array $after): array
    {
        $out = [];
        foreach ($before as $k => $n) {
            $d = $n - ($after[$k] ?? 0);
            if ($d > 0) {
                $out[$k] = $d;
            }
        }
        return $out;
    }

    /**
     * Add the sanitizer verdict to a write response. $intended is the content
     * as the caller sent it; the stored post is read back.
     *
     * Always sets `content_modified_by_sanitizer` (false when clean) so a
     * caller can rely on the field being present on a content write.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function annotate(array $payload, int $postId, string $intended): array
    {
        $stored = (string) get_post_field('post_content', $postId, 'raw');
        $diff = self::diff($intended, $stored);
        $payload['content_modified_by_sanitizer'] = $diff !== null;
        if ($diff === null) {
            return $payload;
        }

        $reason = function_exists('current_user_can') && !current_user_can('unfiltered_html')
            ? 'wp_kses_post: this request has no WordPress user with the unfiltered_html capability'
            : 'a content_save_pre / wp_insert_post_data filter on this site';
        $parts = [];
        foreach ($diff['stripped_tags'] as $tag => $n) {
            $parts[] = "<{$tag}> x{$n}";
        }
        foreach ($diff['stripped_attributes'] as $attr => $n) {
            $parts[] = "{$attr} x{$n}";
        }
        $warnings = [];
        if ($parts !== []) {
            $warnings[] = 'WordPress removed markup from the saved content: ' . implode(', ', $parts)
                . '. The page does NOT contain what was sent. Do not tell the user this content works; '
                . 'build it with an Elementor widget (HTML/Form widget) or a form plugin shortcode instead, '
                . 'or tell the user it needs a site administrator.';
        }
        if ($diff['block_delimiters_damaged'] !== []) {
            $blocks = [];
            foreach ($diff['block_delimiters_damaged'] as $delimiter => $n) {
                $blocks[] = "<!-- {$delimiter} --> x{$n}";
            }
            $warnings[] = 'WordPress escaped block comments in the saved content: ' . implode(', ', $blocks)
                . '. Those blocks no longer exist on the page and their markup shows as text. '
                . 'Encode <, >, & and " inside block attribute JSON as \\u003c, \\u003e, \\u0026 and \\u0022 '
                . '(as Gutenberg does), or write the blocks with the Gutenberg block tools.';
        }
        if ($diff['block_attribute_markup_stripped'] !== []) {
            $inAttrs = [];
            foreach ($diff['block_attribute_markup_stripped'] as $what => $n) {
                $inAttrs[] = "{$what} x{$n}";
            }
            $warnings[] = 'WordPress removed markup from HTML inside block attributes: ' . implode(', ', $inAttrs)
                . '. Those blocks do NOT contain what was sent; scripts and event handlers in block settings '
                . 'need a site administrator.';
        }
        $warning = implode(' ', $warnings);

        $payload['stripped_tags'] = $diff['stripped_tags'];
        $payload['stripped_attributes'] = $diff['stripped_attributes'];
        if ($diff['block_delimiters_damaged'] !== []) {
            $payload['block_delimiters_damaged'] = $diff['block_delimiters_damaged'];
        }
        if ($diff['block_attribute_markup_stripped'] !== []) {
            $payload['block_attribute_markup_stripped'] = $diff['block_attribute_markup_stripped'];
        }
        $payload['sanitizer_reason'] = $reason;
        $payload['warning'] = $warning;
        $payload['message'] = trim((string) ($payload['message'] ?? '') . ' WARNING: ' . $warning);
        return $payload;
    }
}
