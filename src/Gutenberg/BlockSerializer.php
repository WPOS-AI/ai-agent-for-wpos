<?php
/**
 * Gutenberg Block Serializer
 *
 * Parses and serializes Gutenberg blocks for AI-first page building.
 * Works with native WordPress blocks (core/paragraph, core/heading, etc.)
 *
 * @package WPOS
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

/**
 * Helper class for parsing and serializing Gutenberg blocks
 */
class BlockSerializer {

    /** Classic content between blocks, as the editor names it. */
    public const FREEFORM = 'core/freeform';

    /**
     * Parse post_content into structured block array
     *
     * @param string $content Post content with Gutenberg blocks
     * @return array Array of block objects
     */
    public static function parse(string $content): array {
        if (empty($content)) {
            return [];
        }

        // Use WordPress core function
        $blocks = parse_blocks($content);

        // Clean up and add indices
        $result = [];
        $index = 0;

        foreach ($blocks as $block) {
            if (empty($block['blockName'])) {
                // Whitespace between blocks is not a block.
                $html = trim((string) ($block['innerHTML'] ?? ''));
                if ($html === '') {
                    continue;
                }
                /* Classic (freeform) content is. It used to be skipped here,
                   so a read → write round trip — and every add/remove, which
                   re-serialise the whole page — silently deleted it. Name it
                   the way the editor does; serializeBlock() writes it back
                   raw, without delimiters, exactly as core does. */
                $block = [
                    'blockName' => self::FREEFORM,
                    'attrs' => [],
                    'innerHTML' => $html,
                    'innerBlocks' => [],
                    'innerContent' => [$html],
                ];
            }

            $result[] = self::normalizeBlock($block, $index);
            $index++;
        }

        return $result;
    }

    /**
     * Normalize a block for consistent output
     *
     * @param array $block Raw parsed block
     * @param int   $index Block index
     * @return array Normalized block
     */
    private static function normalizeBlock(array $block, int $index): array {
        $normalized = [
            'index' => $index,
            'blockName' => $block['blockName'],
            'attrs' => $block['attrs'] ?? [],
            'innerHTML' => trim($block['innerHTML'] ?? ''),
            /* Where each inner block sits inside this block's HTML: strings
               interleaved with one null per inner block, as parse_blocks()
               returns it. innerHTML alone cannot say — a group's innerHTML is
               just `<div class="wp-block-group"></div>` — so without this a
               write put the children after the closed wrapper. */
            'innerContent' => $block['innerContent'] ?? [],
        ];

        // Process inner blocks recursively
        if (!empty($block['innerBlocks'])) {
            $normalized['innerBlocks'] = [];
            $innerIndex = 0;
            foreach ($block['innerBlocks'] as $innerBlock) {
                if (!empty($innerBlock['blockName'])) {
                    $normalized['innerBlocks'][] = self::normalizeBlock($innerBlock, $innerIndex);
                    $innerIndex++;
                }
            }
        } else {
            $normalized['innerBlocks'] = [];
        }

        return $normalized;
    }

    /**
     * Serialize block array to post_content
     *
     * @param array $blocks Array of block objects
     * @return string Serialized post content
     */
    public static function serialize(array $blocks): string {
        $content = '';

        foreach ($blocks as $block) {
            $content .= self::serializeBlock($block);
        }

        return $content;
    }

    /**
     * Serialize a single block to HTML comment format
     *
     * @param array $block Block object
     * @return string Serialized block
     */
    public static function serializeBlock(array $block): string {
        $blockName = $block['blockName'] ?? '';

        if (empty($blockName)) {
            return '';
        }

        // Remove 'core/' prefix for comment if present (Gutenberg convention)
        $commentName = $blockName;

        // Build attributes JSON (empty object becomes empty string in comment).
        // Match WordPress core's serialize_block_attributes() so inner quotes,
        // angle brackets, ampersands, and double-hyphens cannot break the
        // block-comment delimiter or terminate the HTML comment prematurely.
        $attrs = $block['attrs'] ?? [];
        if (!empty($attrs)) {
            $encoded = wp_json_encode(
                $attrs,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            );
            $encoded = preg_replace('/--/', '\\u002d\\u002d', $encoded);
            $attrsJson = ' ' . $encoded;
        } else {
            $attrsJson = '';
        }

        $innerHTML = $block['innerHTML'] ?? '';
        $innerBlocks = $block['innerBlocks'] ?? [];

        // Classic content is stored raw, without block delimiters (core's
        // serialize_block() does the same for a block with no name).
        if ($blockName === self::FREEFORM && empty($innerBlocks)) {
            return $innerHTML === '' ? '' : $innerHTML . "\n\n";
        }

        // Self-closing for dynamic blocks without content
        if (empty($innerHTML) && empty($innerBlocks)) {
            return "<!-- wp:{$commentName}{$attrsJson} /-->\n\n";
        }

        // Build inner content
        $innerContent = '';

        if (!empty($innerBlocks)) {
            // For container blocks, serialize inner blocks
            foreach ($innerBlocks as $innerBlock) {
                $innerContent .= self::serializeBlock($innerBlock);
            }
        }

        // Use innerHTML if provided, otherwise use serialized inner blocks
        $finalContent = !empty($innerHTML) ? $innerHTML : $innerContent;

        // If we have both innerHTML and innerBlocks, we need to handle it specially
        // This is the case for container blocks like columns
        if (!empty($innerHTML) && !empty($innerBlocks)) {
            // A container with its own markup: put the children where they
            // belong inside it (see mergeInnerContent).
            $innerContent = isset($block['innerContent']) && is_array($block['innerContent']) ? $block['innerContent'] : null;
            $finalContent = self::mergeInnerContent($innerHTML, $innerBlocks, $innerContent);
        }

        /* A container sent as attrs + innerBlocks with NO innerHTML used to
           serialize to its children alone — the wrapper element was simply
           never written. Static core blocks render from their saved markup, so
           with no <div> there is nowhere for the block's own background, text
           colour, padding or radius to live, and every one of them was dropped
           silently. Worse, WordPress's layout support then attached its
           generated is-layout-* / wp-container-* classes to whichever child
           element it found first, which is why built pages showed group classes
           smeared onto an <h2> and rendered flat. Callers writing a block TREE
           (the REST/MCP path) never send innerHTML, so this was every
           agent-built page. Synthesize the wrapper here. */
        if (empty($innerHTML) && !empty($innerBlocks)) {
            $wrapper = self::containerWrapper($blockName, $attrs);
            if ($wrapper !== null) {
                $finalContent = $wrapper['open'] . "\n" . $innerContent . $wrapper['close'] . "\n";
            }
        }

        return "<!-- wp:{$commentName}{$attrsJson} -->\n{$finalContent}<!-- /wp:{$commentName} -->\n\n";
    }

    /**
     * Opening/closing markup for a core container block, carrying the
     * presentation attributes WordPress expects to find in saved content.
     *
     * Only blocks whose save output is a single wrapper element belong here.
     * core/cover is deliberately absent: its saved form nests a background
     * span and an __inner-container, so it needs its own builder rather than
     * a generic wrapper (tracked separately).
     *
     * @param string $blockName Fully-qualified block name
     * @param array  $attrs     Block attributes
     * @return array|null {open: string, close: string}, or null if not a known container
     */
    private static function containerWrapper(string $blockName, array $attrs): ?array {
        $containers = [
            'core/group'   => 'wp-block-group',
            'core/columns' => 'wp-block-columns',
            'core/column'  => 'wp-block-column',
            'core/buttons' => 'wp-block-buttons',
            'core/row'     => 'wp-block-group',
        ];

        if (!isset($containers[$blockName])) {
            return null;
        }

        $presentation = self::presentationAttributes($attrs);
        $classes      = array_merge([$containers[$blockName]], $presentation['classes']);
        $styles       = $presentation['styles'];

        // core/column carries its width as flex-basis, matching core's save().
        if ($blockName === 'core/column' && isset($attrs['width'])) {
            $styles[] = 'flex-basis:' . $attrs['width'];
        }

        // A group may render as something other than a div (section/header/etc).
        $tag = 'div';
        if ($blockName === 'core/group' && !empty($attrs['tagName'])) {
            $candidate = strtolower((string) $attrs['tagName']);
            if (in_array($candidate, ['div', 'header', 'main', 'section', 'article', 'aside', 'footer'], true)) {
                $tag = $candidate;
            }
        }

        $attrString = ' class="' . esc_attr(implode(' ', array_filter($classes))) . '"';
        if (!empty($attrs['anchor'])) {
            $attrString .= ' id="' . esc_attr((string) $attrs['anchor']) . '"';
        }
        if (!empty($styles)) {
            $attrString .= ' style="' . esc_attr(implode(';', $styles)) . '"';
        }

        return [
            'open'  => "<{$tag}{$attrString}>",
            'close' => "</{$tag}>",
        ];
    }

    /**
     * Translate a block's presentation attributes into the classes and inline
     * styles WordPress core writes into saved block markup.
     *
     * Mirrors core's save-side conventions: preset colours become
     * has-{slug}-background-color / has-{slug}-color classes and custom values
     * become inline styles, with has-background / has-text-color present in
     * both cases. Layout classes (is-layout-*) are intentionally NOT emitted —
     * WordPress adds those at render time from the layout attribute.
     *
     * @param array $attrs Block attributes
     * @return array {classes: string[], styles: string[]}
     */
    private static function presentationAttributes(array $attrs): array {
        $classes = [];
        $styles  = [];

        if (!empty($attrs['align'])) {
            $classes[] = 'align' . $attrs['align'];
        }
        if (!empty($attrs['className'])) {
            $classes[] = (string) $attrs['className'];
        }

        // Preset colours (named) — class only, the theme supplies the value.
        if (!empty($attrs['backgroundColor'])) {
            $classes[] = 'has-' . $attrs['backgroundColor'] . '-background-color';
            $classes[] = 'has-background';
        }
        if (!empty($attrs['textColor'])) {
            $classes[] = 'has-' . $attrs['textColor'] . '-color';
            $classes[] = 'has-text-color';
        }

        $style = $attrs['style'] ?? [];

        // Custom colours — inline style plus the same marker classes core uses.
        if (!empty($style['color']['background'])) {
            $styles[]  = 'background-color:' . $style['color']['background'];
            $classes[] = 'has-background';
        }
        if (!empty($style['color']['text'])) {
            $styles[]  = 'color:' . $style['color']['text'];
            $classes[] = 'has-text-color';
        }
        if (!empty($style['color']['gradient'])) {
            $styles[]  = 'background:' . $style['color']['gradient'];
            $classes[] = 'has-background';
        }

        foreach (['padding', 'margin'] as $box) {
            if (empty($style['spacing'][$box]) || !is_array($style['spacing'][$box])) {
                continue;
            }
            foreach (['top', 'right', 'bottom', 'left'] as $side) {
                if (!empty($style['spacing'][$box][$side])) {
                    $styles[] = "{$box}-{$side}:" . $style['spacing'][$box][$side];
                }
            }
        }

        if (!empty($style['border']['radius'])) {
            $radius = $style['border']['radius'];
            if (is_array($radius)) {
                $map = [
                    'topLeft'     => 'border-top-left-radius',
                    'topRight'    => 'border-top-right-radius',
                    'bottomLeft'  => 'border-bottom-left-radius',
                    'bottomRight' => 'border-bottom-right-radius',
                ];
                foreach ($map as $key => $prop) {
                    if (!empty($radius[$key])) {
                        $styles[] = "{$prop}:" . $radius[$key];
                    }
                }
            } else {
                $styles[] = 'border-radius:' . $radius;
            }
        }
        if (!empty($style['border']['width'])) {
            $styles[] = 'border-width:' . $style['border']['width'];
            $styles[] = 'border-style:' . ($style['border']['style'] ?? 'solid');
        }
        if (!empty($style['border']['color'])) {
            $styles[] = 'border-color:' . $style['border']['color'];
        }

        if (!empty($style['typography']['fontSize'])) {
            $styles[] = 'font-size:' . $style['typography']['fontSize'];
        }
        if (!empty($style['typography']['textAlign'])) {
            $styles[] = 'text-align:' . $style['typography']['textAlign'];
        }

        // De-duplicate: has-background can be added by both the preset and
        // custom paths when a block carries each for different properties.
        return [
            'classes' => array_values(array_unique($classes)),
            'styles'  => array_values(array_unique($styles)),
        ];
    }

    /**
     * Put a container's serialised children where they belong inside its HTML.
     *
     * The children used to be appended AFTER the container's innerHTML. A
     * parsed container's innerHTML is its wrapper with nothing inside
     * (`<div class="wp-block-group"></div>`), so every read → write round trip,
     * and every add/remove (both re-serialise the whole page), moved the
     * children of every group, column and cover outside their wrapper.
     *
     * In order of preference:
     *  1. innerContent from parse_blocks(), if it still describes this
     *     innerHTML: interleave exactly — or, when the caller added or removed
     *     children, put them all between the markup before the first slot and
     *     the markup after the last one;
     *  2. otherwise (the caller dropped innerContent or wrote its own HTML),
     *     see insertionPoint().
     *
     * @param string     $innerHTML    The container's own markup
     * @param array      $innerBlocks  Inner blocks to place
     * @param array|null $innerContent parse_blocks() innerContent, if the caller kept it
     * @return string Merged content
     */
    private static function mergeInnerContent(string $innerHTML, array $innerBlocks, ?array $innerContent = null): string {
        $children = [];
        foreach ($innerBlocks as $innerBlock) {
            $children[] = rtrim(self::serializeBlock($innerBlock), "\n");
        }

        if ($innerContent !== null && self::innerContentDescribes($innerContent, $innerHTML)) {
            $slots = array_keys($innerContent, null, true);
            if (count($slots) === count($children)) {
                $out = '';
                $child = 0;
                foreach ($innerContent as $chunk) {
                    $out .= $chunk === null ? $children[$child++] : $chunk;
                }
                return $out . "\n";
            }
            if ($slots !== []) {
                $before = implode('', array_slice($innerContent, 0, $slots[0]));
                $after = implode('', array_slice($innerContent, end($slots) + 1));
                return $before . implode("\n\n", $children) . $after . "\n";
            }
        }

        $at = self::insertionPoint($innerHTML);
        if ($at === null) {
            // Nothing to anchor to (no closing tag at all): the old behaviour.
            return $innerHTML . "\n" . implode("\n\n", $children) . "\n";
        }

        return substr($innerHTML, 0, $at) . implode("\n\n", $children) . substr($innerHTML, $at) . "\n";
    }

    /**
     * True when innerContent's markup is exactly this innerHTML — i.e. the
     * caller did not edit the container's own HTML after reading it. If it did,
     * innerContent is stale and must not be used.
     */
    private static function innerContentDescribes(array $innerContent, string $innerHTML): bool {
        $markup = '';
        foreach ($innerContent as $chunk) {
            if ($chunk !== null && !is_string($chunk)) {
                return false;
            }
            $markup .= (string) $chunk;
        }

        return trim($markup) === trim($innerHTML);
    }

    /**
     * Where children go in container markup that carries no innerContent.
     *
     * A parsed container's markup has an element left empty where its children
     * were: the group or column div, a cover's __inner-container, a media-text's
     * __content. The last empty element is that place (a cover's background
     * span is empty too, but comes first). Failing that — a gallery or quote
     * whose markup after the children (figcaption, cite) is not empty — the
     * children come right after the opening tag.
     *
     * @return int|null byte offset, or null when the markup has no element
     */
    public static function insertionPoint(string $html): ?int {
        if (preg_match_all('/<([a-zA-Z][a-zA-Z0-9-]*)(?:\s[^>]*)?>(\s*)<\/\1\s*>/', $html, $m, PREG_OFFSET_CAPTURE) > 0) {
            $last = count($m[0]) - 1;
            // Inside the element, after its leading whitespace.
            return $m[2][$last][1] + strlen($m[2][$last][0]);
        }
        if (preg_match('/^\s*<[a-zA-Z][a-zA-Z0-9-]*(?:\s[^>]*)?>/', $html, $open) === 1) {
            return strlen($open[0]);
        }

        return null;
    }

    /**
     * Why $content would not parse back to the blocks it was serialised from,
     * or null when it would. Run before saving, so a write that would change
     * the page's block structure — a delimiter smuggled into some innerHTML,
     * a serialiser bug — is refused instead of stored.
     *
     * Compared: block names in order at every level. A block sent with no
     * innerBlocks is not checked below itself (its innerHTML may legitimately
     * carry nested block markup). Classic content compares as core/freeform,
     * and adjacent classic chunks as one, as the parser merges them.
     */
    public static function structureMismatch(array $blocks, string $content): ?string {
        return self::compareStructure(
            self::intendedStructure($blocks),
            self::parsedStructure(parse_blocks($content)),
            ''
        );
    }

    private static function intendedStructure(array $blocks): array {
        $out = [];
        foreach ($blocks as $block) {
            $name = (string) ($block['blockName'] ?? '');
            if ($name === '' || ($name === self::FREEFORM && trim((string) ($block['innerHTML'] ?? '')) === '')) {
                continue; // serialises to nothing
            }
            $inner = $block['innerBlocks'] ?? [];
            $out[] = [
                'name' => strpos($name, '/') === false ? 'core/' . $name : $name,
                'children' => empty($inner) ? null : self::intendedStructure($inner),
            ];
        }

        return self::mergeFreeform($out);
    }

    private static function parsedStructure(array $blocks): array {
        $out = [];
        foreach ($blocks as $block) {
            if (empty($block['blockName'])) {
                if (trim((string) ($block['innerHTML'] ?? '')) === '') {
                    continue;
                }
                $out[] = ['name' => self::FREEFORM, 'children' => []];
                continue;
            }
            $out[] = [
                'name' => $block['blockName'],
                'children' => self::parsedStructure($block['innerBlocks'] ?? []),
            ];
        }

        return self::mergeFreeform($out);
    }

    private static function mergeFreeform(array $nodes): array {
        $out = [];
        foreach ($nodes as $node) {
            $prev = end($out);
            if ($node['name'] === self::FREEFORM && $prev !== false && $prev['name'] === self::FREEFORM) {
                continue;
            }
            $out[] = $node;
        }

        return $out;
    }

    private static function compareStructure(array $intended, array $parsed, string $path): ?string {
        $where = $path === '' ? 'at the top level' : "inside block {$path}";
        $names = static fn(array $nodes): string => implode(', ', array_column($nodes, 'name'));
        if (count($intended) !== count($parsed)) {
            return sprintf('%s the blocks sent were [%s] but the saved markup would read back as [%s]', $where, $names($intended), $names($parsed));
        }
        foreach ($intended as $i => $node) {
            $at = $path === '' ? (string) $i : "{$path}.{$i}";
            if ($node['name'] !== $parsed[$i]['name']) {
                return sprintf('block %s was sent as %s but would read back as %s', $at, $node['name'], $parsed[$i]['name']);
            }
            if ($node['children'] !== null) {
                $mismatch = self::compareStructure($node['children'], $parsed[$i]['children'], $at);
                if ($mismatch !== null) {
                    return $mismatch;
                }
            }
        }

        return null;
    }

    /**
     * Create a block object from parameters
     *
     * @param string $blockName  Block name (e.g., 'core/paragraph')
     * @param array  $attrs      Block attributes
     * @param string $innerHTML  Inner HTML content
     * @param array  $innerBlocks Nested blocks
     * @return array Block object
     */
    public static function createBlock(
        string $blockName,
        array $attrs = [],
        string $innerHTML = '',
        array $innerBlocks = []
    ): array {
        return [
            'blockName' => $blockName,
            'attrs' => $attrs,
            'innerHTML' => $innerHTML,
            'innerBlocks' => $innerBlocks,
        ];
    }

    /**
     * Generate innerHTML for common block types
     *
     * @param string $blockName Block name
     * @param array  $attrs     Block attributes
     * @param string $content   Text content (for text blocks)
     * @return string Generated innerHTML
     */
    public static function generateInnerHTML(string $blockName, array $attrs = [], string $content = ''): string {
        switch ($blockName) {
            case 'core/paragraph':
                $align = isset($attrs['align']) ? ' class="has-text-align-' . esc_attr($attrs['align']) . '"' : '';
                return "<p{$align}>" . wp_kses_post($content) . "</p>\n";

            case 'core/heading':
                $level = $attrs['level'] ?? 2;
                $align = isset($attrs['textAlign']) ? ' class="has-text-align-' . esc_attr($attrs['textAlign']) . '"' : '';
                return "<h{$level}{$align}>" . wp_kses_post($content) . "</h{$level}>\n";

            case 'core/image':
                $id = $attrs['id'] ?? 0;
                $url = $attrs['url'] ?? '';
                $alt = $attrs['alt'] ?? '';
                $sizeSlug = $attrs['sizeSlug'] ?? 'large';
                $classes = ['wp-block-image'];
                if ($sizeSlug) {
                    $classes[] = 'size-' . $sizeSlug;
                }
                $classStr = implode(' ', $classes);
                $imgClass = $id ? ' class="wp-image-' . $id . '"' : '';
                return "<figure class=\"{$classStr}\"><img src=\"" . esc_url($url) . "\" alt=\"" . esc_attr($alt) . "\"{$imgClass}/></figure>\n";

            case 'core/button':
                $text = $content ?: ($attrs['text'] ?? 'Button');
                $url = $attrs['url'] ?? '#';
                return "<div class=\"wp-block-button\"><a class=\"wp-block-button__link wp-element-button\" href=\"" . esc_url($url) . "\">" . esc_html($text) . "</a></div>\n";

            /* Containers are returned CLOSED and empty. They used to be
               bare opening tags, so a container saved without children left
               an unclosed <div> in the page; the empty element is also where
               mergeInnerContent() puts children (insertionPoint()). */
            case 'core/buttons':
                return "<div class=\"wp-block-buttons\"></div>\n";

            case 'core/columns':
                return "<div class=\"wp-block-columns\"></div>\n";

            case 'core/column':
                $width = isset($attrs['width']) ? ' style="flex-basis:' . esc_attr($attrs['width']) . '"' : '';
                return "<div class=\"wp-block-column\"{$width}></div>\n";

            case 'core/group':
                return "<div class=\"wp-block-group\"></div>\n";

            case 'core/cover':
                $url = $attrs['url'] ?? '';
                $dimRatio = $attrs['dimRatio'] ?? 50;
                $minHeight = isset($attrs['minHeight']) ? ' style="min-height:' . intval($attrs['minHeight']) . 'px"' : '';
                return "<div class=\"wp-block-cover\"{$minHeight}>\n<span class=\"wp-block-cover__background has-background-dim-{$dimRatio} has-background-dim\"></span>\n" .
                       ($url ? "<img class=\"wp-block-cover__image-background\" src=\"" . esc_url($url) . "\" alt=\"\"/>\n" : '') .
                       "<div class=\"wp-block-cover__inner-container\"></div></div>\n";

            case 'core/list':
                $ordered = !empty($attrs['ordered']);
                $tag = $ordered ? 'ol' : 'ul';
                return "<{$tag}>" . wp_kses_post($content) . "</{$tag}>\n";

            case 'core/quote':
                return "<blockquote class=\"wp-block-quote\">" . wp_kses_post($content) . "</blockquote>\n";

            case 'core/code':
                return "<pre class=\"wp-block-code\"><code>" . esc_html($content) . "</code></pre>\n";

            case 'core/separator':
                return "<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n";

            case 'core/spacer':
                $height = $attrs['height'] ?? '100px';
                return "<div style=\"height:{$height}\" class=\"wp-block-spacer\"></div>\n";

            default:
                // For unknown blocks, return content as-is
                return $content;
        }
    }

    /**
     * Insert a block at a specific position
     *
     * @param array  $blocks   Current blocks array
     * @param array  $newBlock Block to insert
     * @param string $position 'start', 'end', or numeric index
     * @return array Updated blocks array
     */
    public static function insertBlock(array $blocks, array $newBlock, $position = 'end'): array {
        if ($position === 'start') {
            array_unshift($blocks, $newBlock);
        } elseif ($position === 'end') {
            $blocks[] = $newBlock;
        } elseif (is_numeric($position)) {
            $index = intval($position);
            array_splice($blocks, $index, 0, [$newBlock]);
        } else {
            $blocks[] = $newBlock; // Default to end
        }

        // Re-index
        foreach ($blocks as $i => &$block) {
            $block['index'] = $i;
        }

        return $blocks;
    }

    /**
     * Remove a block by index
     *
     * @param array $blocks Current blocks array
     * @param int   $index  Index to remove
     * @return array Updated blocks array
     */
    public static function removeBlock(array $blocks, int $index): array {
        if (isset($blocks[$index])) {
            array_splice($blocks, $index, 1);
        }

        // Re-index
        foreach ($blocks as $i => &$block) {
            $block['index'] = $i;
        }

        return $blocks;
    }

    /**
     * The server registry's block types (layer L1 of Gutenberg\BlockSchema, EWB #668). The
     * gutenberg_list_block_types route answers BlockSchema::listBlockTypes(), which merges these with the
     * block.json/JS scan and the editor snapshot; this stays for callers that want the registry alone.
     *
     * @param string|null $category Filter by category
     * @param string|null $search   Search by name or title
     * @return array Array of block type info, sorted by title
     */
    public static function getBlockTypes(?string $category = null, ?string $search = null): array {
        $result = [];
        $searchLower = strtolower((string) $search);
        foreach (BlockSchema::serverRows() as $name => $row) {
            if ($category && $row['category'] !== $category) {
                continue;
            }
            if ($searchLower !== '' && strpos(strtolower($name . ' ' . $row['title']), $searchLower) === false) {
                continue;
            }
            $result[] = $row;
        }
        usort($result, static fn (array $a, array $b): int => strcmp($a['title'], $b['title']));
        return $result;
    }

    /**
     * Attributes as the agent needs them: type, enum, default, and where the value lives
     * (source/selector/attribute/query/role/items). See BlockSchema::simplifyAttributes().
     *
     * @param array $attributes Full attributes schema
     * @return array Simplified attributes
     */
    public static function simplifyAttributes(array $attributes): array {
        return BlockSchema::simplifyAttributes($attributes);
    }
}
