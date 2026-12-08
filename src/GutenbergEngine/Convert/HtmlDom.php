<?php
/**
 * A small element tree of an HTML document or fragment, built on WordPress's HTML API (D3: our own
 * converter on WP_HTML_Processor / WP_HTML_Tag_Processor; nothing copied from Automattic Blocks Engine).
 *
 * - WP_HTML_Processor (wp-includes/html-api/class-wp-html-processor.php, full HTML5 tree building since
 *   6.7): `create_full_parser()` for a whole document (doctype, `<html>` or `<body>` present), else
 *   `create_fragment()` in a `<body>` context. Each opener at depth D (get_current_depth()) is a child of
 *   the element open at depth D-1; text tokens likewise (get_modifiable_text() is decoded text).
 * - When the processor bails (get_last_error(), unsupported markup), a fallback builds the tree from
 *   WP_HTML_Tag_Processor tokens with a plain open-element stack (void elements; `p`, `li`, `dt`, `dd`,
 *   `tr`, `td`, `th`, `option` close an open sibling of their kind). `fallback` is then true.
 * - `<style>` contents are collected into `css` (in document order) and dropped from the tree; comments,
 *   `<head>` metadata (`title`, `meta`, `link`, `base`) are dropped. `<script>`, `<noscript>` and
 *   `<template>` stay as nodes so the converter can report them.
 *
 * Node: ['tag' => lower-case name or '#text', 'attrs' => [name => string|true], 'children' => [ids],
 * 'parent' => id, 'text' => string (text nodes, and the raw text of script-like elements)]. Id 0 is the
 * root (the body).
 *
 * Owner: GB-HTML. Spec: 03 §9.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class HtmlDom
{
    public const ROOT = 0;

    /** HTML void elements (HTML Standard §13.1.2). */
    public const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /** Elements whose content is raw text the HTML API returns as the element's modifiable text. */
    private const RAW_TEXT = ['script', 'style', 'textarea', 'title', 'noscript', 'xmp', 'iframe', 'noembed', 'noframes'];

    /** Dropped silently. */
    private const DROP = ['title', 'meta', 'link', 'base', 'head', '#comment'];

    /** Fallback builder: an opener of the key closes an open element of the listed names first. */
    private const AUTO_CLOSE = [
        'p' => ['p'], 'li' => ['li'], 'dt' => ['dt', 'dd'], 'dd' => ['dt', 'dd'], 'tr' => ['tr', 'td', 'th'],
        'td' => ['td', 'th'], 'th' => ['td', 'th'], 'option' => ['option'],
    ];

    /** Block-level openers that close an open `p` (fallback builder). */
    private const CLOSES_P = ['address', 'article', 'aside', 'blockquote', 'details', 'div', 'dl', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul'];

    /** @var array<int, array<string,mixed>> */
    public array $nodes = [];

    /** CSS of every `<style>` element, in document order. */
    public string $css = '';

    /** The processor bailed and the tag-processor fallback built the tree. */
    public bool $fallback = false;

    private function __construct()
    {
        $this->nodes[self::ROOT] = ['tag' => '#root', 'attrs' => [], 'children' => [], 'parent' => null];
    }

    /**
     * The tree of $html.
     *
     * @throws EngineError gb_unsupported_feature when this WordPress has no HTML API
     */
    public static function parse(string $html): self
    {
        if (!class_exists('\WP_HTML_Tag_Processor')) {
            // wp-includes/html-api/class-wp-html-tag-processor.php (6.2+).
            throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => 'the HTML API (WP_HTML_Tag_Processor)']);
        }
        $dom = new self();
        if (class_exists('\WP_HTML_Processor') && $dom->withProcessor($html)) {
            return $dom;
        }
        $dom = new self();
        $dom->fallback = true;
        $dom->withTagProcessor($html);
        return $dom;
    }

    /** @return list<int> */
    public function children(int $id): array
    {
        return $this->nodes[$id]['children'] ?? [];
    }

    public function tag(int $id): string
    {
        return (string) ($this->nodes[$id]['tag'] ?? '');
    }

    /** @return string|true|null */
    public function attr(int $id, string $name)
    {
        return $this->nodes[$id]['attrs'][$name] ?? null;
    }

    public function parent(int $id): ?int
    {
        return $this->nodes[$id]['parent'] ?? null;
    }

    /** @return list<string> the element's classes */
    public function classes(int $id): array
    {
        $c = $this->attr($id, 'class');
        return is_string($c) ? array_values(array_filter(preg_split('/\s+/', trim($c)) ?: [], 'strlen')) : [];
    }

    /** @return list<int> element (non-text) children */
    public function elementChildren(int $id): array
    {
        return array_values(array_filter($this->children($id), fn (int $c): bool => $this->tag($c) !== '#text'));
    }

    /** All text of a subtree (decoded), script-like elements excluded. */
    public function textOf(int $id): string
    {
        $n = $this->nodes[$id];
        if ($n['tag'] === '#text') {
            return (string) $n['text'];
        }
        if (in_array($n['tag'], ['script', 'style', 'template', 'noscript'], true)) {
            return '';
        }
        $out = '';
        foreach ($n['children'] as $c) {
            $out .= $this->textOf($c);
        }
        return $out;
    }

    /**
     * The subtree as HTML; $style(id): ?string replaces each element's `style` attribute (null keeps it).
     */
    public function outerHtml(int $id, ?\Closure $style = null): string
    {
        $n = $this->nodes[$id];
        if ($n['tag'] === '#text') {
            return htmlspecialchars((string) $n['text'], ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
        }
        $inner = '';
        foreach ($n['children'] as $c) {
            $inner .= $this->outerHtml($c, $style);
        }
        if ($n['tag'] === '#root') {
            return $inner;
        }
        if (isset($n['text']) && $n['text'] !== '') {
            $inner .= in_array($n['tag'], ['script', 'style'], true) ? (string) $n['text'] : htmlspecialchars((string) $n['text'], ENT_NOQUOTES | ENT_HTML5, 'UTF-8');
        }
        $attrs = $n['attrs'];
        if ($style !== null) {
            $s = $style($id);
            if ($s !== null) {
                unset($attrs['style']);
                if ($s !== '') {
                    $attrs['style'] = $s;
                }
            }
        }
        $a = '';
        foreach ($attrs as $k => $v) {
            $a .= $v === true ? ' ' . $k : ' ' . $k . '="' . htmlspecialchars((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
        }
        if (in_array($n['tag'], self::VOID, true)) {
            return '<' . $n['tag'] . $a . '>';
        }
        return '<' . $n['tag'] . $a . '>' . $inner . '</' . $n['tag'] . '>';
    }

    // ------------------------------------------------------------------

    private function add(string $tag, array $attrs, int $parent, ?string $text = null): int
    {
        $id = count($this->nodes);
        $node = ['tag' => $tag, 'attrs' => $attrs, 'children' => [], 'parent' => $parent];
        if ($text !== null) {
            $node['text'] = $text;
        }
        $this->nodes[$id] = $node;
        $this->nodes[$parent]['children'][] = $id;
        return $id;
    }

    private function addText(string $text, int $parent): void
    {
        if ($text === '') {
            return;
        }
        $kids = $this->nodes[$parent]['children'];
        $last = $kids === [] ? null : $kids[count($kids) - 1];
        if ($last !== null && $this->nodes[$last]['tag'] === '#text') {
            $this->nodes[$last]['text'] .= $text;
            return;
        }
        $this->add('#text', [], $parent, $text);
    }

    /**
     * @param \WP_HTML_Tag_Processor $p
     * @return array<string,string|true>
     */
    private static function attributes($p): array
    {
        $out = [];
        foreach ((array) $p->get_attribute_names_with_prefix('') as $name) {
            $v = $p->get_attribute($name);
            $out[strtolower((string) $name)] = $v === true ? true : (string) $v;
        }
        return $out;
    }

    /** WP_HTML_Processor path; false when it bailed. */
    private function withProcessor(string $html): bool
    {
        $full = preg_match('/<!doctype|<html[\s>]|<body[\s>]|<head[\s>]/i', $html) === 1 && method_exists('\WP_HTML_Processor', 'create_full_parser');
        // create_full_parser() (6.7) / create_fragment() (6.4), wp-includes/html-api/class-wp-html-processor.php.
        $p = $full ? \WP_HTML_Processor::create_full_parser($html) : \WP_HTML_Processor::create_fragment($html);
        if ($p === null) {
            return false;
        }
        /** @var array<int,int> $stack depth => node id */
        $stack = [0 => self::ROOT, 1 => self::ROOT, 2 => self::ROOT];
        while ($p->next_token()) {
            $type = $p->get_token_type();
            $depth = (int) $p->get_current_depth();
            if ($type === '#tag') {
                if ($p->is_tag_closer()) {
                    continue;
                }
                $tag = strtolower((string) $p->get_tag());
                $parent = $stack[$depth - 1] ?? self::ROOT;
                if ($full && ($tag === 'html' || $tag === 'body')) {
                    // The document element and body are the root itself.
                    $stack[$depth] = self::ROOT;
                    continue;
                }
                if ($tag === 'head') {
                    $stack[$depth] = self::ROOT;
                    continue;
                }
                if ($tag === 'style') {
                    $this->css .= "\n" . (string) $p->get_modifiable_text();
                    continue;
                }
                if (in_array($tag, self::DROP, true)) {
                    continue;
                }
                $text = in_array($tag, self::RAW_TEXT, true) ? (string) $p->get_modifiable_text() : null;
                $id = $this->add($tag, self::attributes($p), $parent, $text);
                $stack[$depth] = $id;
                continue;
            }
            if ($type === '#text') {
                $parent = $stack[$depth - 1] ?? self::ROOT;
                $this->addText((string) $p->get_modifiable_text(), $parent);
            }
        }
        return $p->get_last_error() === null;
    }

    /** WP_HTML_Tag_Processor fallback (no tree building, a plain stack). */
    private function withTagProcessor(string $html): void
    {
        $p = new \WP_HTML_Tag_Processor($html);
        $stack = [self::ROOT];
        while ($p->next_token()) {
            $type = $p->get_token_type();
            if ($type === '#text') {
                $this->addText((string) $p->get_modifiable_text(), $stack[count($stack) - 1]);
                continue;
            }
            if ($type !== '#tag') {
                continue;
            }
            $tag = strtolower((string) $p->get_tag());
            if ($p->is_tag_closer()) {
                for ($i = count($stack) - 1; $i > 0; $i--) {
                    if ($this->tag($stack[$i]) === $tag) {
                        $stack = array_slice($stack, 0, $i);
                        break;
                    }
                }
                continue;
            }
            if (in_array($tag, ['html', 'body', 'head'], true)) {
                continue;
            }
            if ($tag === 'style') {
                $this->css .= "\n" . (string) $p->get_modifiable_text();
                continue;
            }
            if (in_array($tag, self::DROP, true)) {
                continue;
            }
            $closes = self::AUTO_CLOSE[$tag] ?? [];
            if (in_array($tag, self::CLOSES_P, true)) {
                $closes[] = 'p';
            }
            if ($closes !== []) {
                for ($i = count($stack) - 1; $i > 0; $i--) {
                    $open = $this->tag($stack[$i]);
                    if (in_array($open, $closes, true)) {
                        $stack = array_slice($stack, 0, $i);
                        break;
                    }
                    if (!in_array($open, ['b', 'i', 'em', 'strong', 'span', 'a', 'small', 'u', 'font'], true)) {
                        break;
                    }
                }
            }
            $text = in_array($tag, self::RAW_TEXT, true) ? (string) $p->get_modifiable_text() : null;
            $id = $this->add($tag, self::attributes($p), $stack[count($stack) - 1], $text);
            if (!in_array($tag, self::VOID, true) && $text === null && !$p->has_self_closing_flag()) {
                $stack[] = $id;
            }
        }
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
