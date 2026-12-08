<?php
/**
 * Classic post content → blocks (03 §9), as the block editor's "Convert to blocks" does for a classic block:
 * the editor autop's freeform content when it parses it (@wordpress/blocks api/parser: `autop()` of a
 * nameless block's HTML) and runs the raw handler on it (api/raw-handling: shortcodeConverter, then the
 * special-comment converter and the core blocks' raw transforms).
 *
 *  1. Block markup already in the content (`<!-- wp:`) is kept: its blocks are taken as they are, only the
 *     freeform runs between them are converted.
 *  2. Shortcodes the editor converts (shortcode transforms of core blocks) become blocks before autop:
 *       [caption]  → core/image with its caption, alignment, link and attachment id;
 *       [gallery]  → core/gallery of core/image (ids resolved with wp_get_attachment_image_src when
 *                    WordPress is loaded, columns, link, size); ids that cannot be resolved are reported;
 *       [embed]    → core/embed; [video] / [audio] → core/video / core/audio.
 *     `<!--more-->` (custom text, `<!--noteaser-->`) → core/more and `<!--nextpage-->` → core/nextpage
 *     (specialCommentConverter), with their exact saved markup as caller html.
 *  3. wpautop (wp-includes/formatting.php; a port of it when WordPress is not loaded).
 *  4. The HTML step (Convert\BasicHtml::html: Convert\HtmlToBlocks when built): a paragraph holding only
 *     shortcodes is core/shortcode (the shortcode block's raw transform, the shortcode kept verbatim), a
 *     paragraph holding only an https URL is core/embed (the embed block's raw transform).
 *
 * Owner: GB-CLASSIC. Spec: 03 §9.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Ops\ApplyExecutor;
use WPOS\GutenbergEngine\Tree\Tree;

final class Classic
{
    /** Shortcodes converted to blocks (the editor's shortcode transforms). */
    public const CONVERTED_SHORTCODES = ['caption', 'wp_caption', 'gallery', 'embed', 'video', 'audio'];

    /** @var array<string,list<array<string,mixed>>> */
    private array $pieces = [];

    /** @var list<array<string,mixed>> */
    private array $unmapped = [];

    private int $lost = 0;

    /**
     * @param \Closure|null $attachment fn(int $id): ?array{url:string,alt?:string} (tests); default the media library
     * @param BasicHtml|null $html the HTML step
     */
    public function __construct(
        private readonly ?\Closure $attachment = null,
        private readonly ?BasicHtml $html = null,
    ) {
    }

    /**
     * {blocks, unmapped, fidelity} for classic $content.
     */
    public function convert(string $content, bool $allowHtml = false): array
    {
        $this->pieces = [];
        $this->unmapped = [];
        $this->lost = 0;
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        $blocks = [];
        $lost = 0;
        $total = 0;
        $unmapped = [];
        foreach (self::segments($content) as [$kind, $part]) {
            if ($kind === 'blocks') {
                array_push($blocks, ...$part);
                $total += BasicHtml::nodeBytes($part);
                continue;
            }
            $r = $this->freeform((string) $part, $allowHtml);
            array_push($blocks, ...$r['blocks']);
            array_push($unmapped, ...$r['unmapped']);
            $lost += $r['lost'];
            $total += $r['total'];
        }
        return ['blocks' => $blocks, 'unmapped' => $unmapped, 'fidelity' => BasicHtml::fidelity($lost, $total)];
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * The content split into freeform runs and runs of block markup (kept as node_input nodes).
     *
     * @return list<array{0:string,1:string|list<array<string,mixed>>}>
     */
    public static function segments(string $content): array
    {
        if (!str_contains($content, '<!-- wp:') || !class_exists('\WP_Block_Parser')) {
            return [['html', $content]];
        }
        $out = [];
        $blocks = [];
        // parse_blocks() (wp-includes/blocks.php) through Tree::parse: nameless blocks are the freeform runs.
        foreach (Tree::parse($content)->blocks() as $block) {
            if (($block['blockName'] ?? null) === null) {
                if ($blocks !== []) {
                    $out[] = ['blocks', $blocks];
                    $blocks = [];
                }
                if (trim((string) ($block['innerHTML'] ?? '')) !== '') {
                    $out[] = ['html', (string) $block['innerHTML']];
                }
                continue;
            }
            array_push($blocks, ...ApplyExecutor::nodesOfBlocks([$block]));
        }
        if ($blocks !== []) {
            $out[] = ['blocks', $blocks];
        }
        return $out;
    }

    /**
     * wpautop() (wp-includes/formatting.php); a port of it when WordPress is not loaded (unit tests, the CLI).
     */
    public static function autop(string $text): string
    {
        if (function_exists('wpautop')) {
            return wpautop($text);
        }
        return self::autopPort($text);
    }

    /** The port of wpautop( $text, true ) (wp-includes/formatting.php, WordPress 6.9-7.1). */
    public static function autopPort(string $text): string
    {
        $preTags = [];
        if (trim($text) === '') {
            return '';
        }
        $text .= "\n";
        if (str_contains($text, '<pre')) {
            $parts = explode('</pre>', $text);
            $last = array_pop($parts);
            $text = '';
            $i = 0;
            foreach ($parts as $part) {
                $start = strpos($part, '<pre');
                if ($start === false) {
                    $text .= $part;
                    continue;
                }
                $name = "<pre wp-pre-tag-{$i}></pre>";
                $preTags[$name] = substr($part, $start) . '</pre>';
                $text .= substr($part, 0, $start) . $name;
                $i++;
            }
            $text .= $last;
        }
        $text = (string) preg_replace('|<br\s*/?>\s*<br\s*/?>|', "\n\n", $text);
        $all = '(?:table|thead|tfoot|caption|col|colgroup|tbody|tr|td|th|div|dl|dd|dt|ul|ol|li|pre|form|map|area|blockquote|address|style|p|h[1-6]|hr|fieldset|legend|section|article|aside|hgroup|header|footer|nav|figure|figcaption|details|menu|summary)';
        $text = (string) preg_replace('!(<' . $all . '[\s/>])!', "\n\n$1", $text);
        $text = (string) preg_replace('!(</' . $all . '>)!', "$1\n\n", $text);
        $text = (string) preg_replace('!(<hr\s*?/?>)!', "$1\n\n", $text);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // wp_replace_in_html_tags( $text, ["\n" => ' <!-- wpnl --> '] ): newlines inside tags and comments.
        $text = (string) preg_replace_callback('~<!--.*?-->|<[^>]*>~s', static fn ($m) => str_replace("\n", ' <!-- wpnl --> ', $m[0]), $text);
        if (str_contains($text, '<option')) {
            $text = (string) preg_replace('|\s*<option|', '<option', $text);
            $text = (string) preg_replace('|</option>\s*|', '</option>', $text);
        }
        if (str_contains($text, '</object>')) {
            $text = (string) preg_replace('|(<object[^>]*>)\s*|', '$1', $text);
            $text = (string) preg_replace('|\s*</object>|', '</object>', $text);
            $text = (string) preg_replace('%\s*(</?(?:param|embed)[^>]*>)\s*%', '$1', $text);
        }
        if (str_contains($text, '<source') || str_contains($text, '<track')) {
            $text = (string) preg_replace('%([<\[](?:audio|video)[^>\]]*[>\]])\s*%', '$1', $text);
            $text = (string) preg_replace('%\s*([<\[]/(?:audio|video)[>\]])%', '$1', $text);
            $text = (string) preg_replace('%\s*(<(?:source|track)[^>]*>)\s*%', '$1', $text);
        }
        if (str_contains($text, '<figcaption')) {
            $text = (string) preg_replace('|\s*(<figcaption[^>]*>)|', '$1', $text);
            $text = (string) preg_replace('|</figcaption>\s*|', '</figcaption>', $text);
        }
        $text = (string) preg_replace("/\n\n+/", "\n\n", $text);
        $paragraphs = preg_split('/\n\s*\n/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $text = '';
        foreach ($paragraphs as $p) {
            $text .= '<p>' . trim($p, "\n") . "</p>\n";
        }
        $text = (string) preg_replace('|<p>\s*</p>|', '', $text);
        $text = (string) preg_replace('!<p>([^<]+)</(div|address|form)>!', '<p>$1</p></$2>', $text);
        $text = (string) preg_replace('!<p>\s*(</?' . $all . '[^>]*>)\s*</p>!', '$1', $text);
        $text = (string) preg_replace('|<p>(<li.+?)</p>|', '$1', $text);
        $text = (string) preg_replace('|<p><blockquote([^>]*)>|i', '<blockquote$1><p>', $text);
        $text = str_replace('</blockquote></p>', '</p></blockquote>', $text);
        $text = (string) preg_replace('!<p>\s*(</?' . $all . '[^>]*>)!', '$1', $text);
        $text = (string) preg_replace('!(</?' . $all . '[^>]*>)\s*</p>!', '$1', $text);
        $text = (string) preg_replace_callback('/<(script|style|svg|math).*?<\/\\1>/s', static fn ($m) => str_replace("\n", '<WPPreserveNewline />', $m[0]), $text);
        $text = str_replace(['<br>', '<br/>'], '<br />', $text);
        $text = (string) preg_replace('|(?<!<br />)\s*\n|', "<br />\n", $text);
        $text = str_replace('<WPPreserveNewline />', "\n", $text);
        $text = (string) preg_replace('!(</?' . $all . '[^>]*>)\s*<br />!', '$1', $text);
        $text = (string) preg_replace('!<br />(\s*</?(?:p|li|div|dl|dd|dt|th|pre|td|ul|ol)[^>]*>)!', '$1', $text);
        $text = (string) preg_replace("|\n</p>$|", '</p>', $text);
        if ($preTags !== []) {
            $text = str_replace(array_keys($preTags), array_values($preTags), $text);
        }
        if (str_contains($text, '<!-- wpnl -->')) {
            $text = str_replace([' <!-- wpnl --> ', '<!-- wpnl -->'], "\n", $text);
        }
        return $text;
    }

    /**
     * Shortcode attributes (shortcode_parse_atts, wp-includes/shortcodes.php, when loaded; a port otherwise).
     *
     * @return array<string,string>
     */
    public static function shortcodeAtts(string $text): array
    {
        $out = [];
        $pattern = '/([\w-]+)\s*=\s*"([^"]*)"(?:\s|$)|([\w-]+)\s*=\s*\'([^\']*)\'(?:\s|$)|([\w-]+)\s*=\s*([^\s\'"]+)(?:\s|$)|"([^"]*)"(?:\s|$)|\'([^\']*)\'(?:\s|$)|(\S+)(?:\s|$)/';
        $text = (string) preg_replace("/[\x{00a0}\x{200b}]+/u", ' ', $text);
        if (preg_match_all($pattern, $text, $match, PREG_SET_ORDER)) {
            $n = 0;
            foreach ($match as $m) {
                if (!empty($m[1])) {
                    $out[strtolower($m[1])] = stripcslashes($m[2]);
                } elseif (!empty($m[3])) {
                    $out[strtolower($m[3])] = stripcslashes($m[4]);
                } elseif (!empty($m[5])) {
                    $out[strtolower($m[5])] = stripcslashes($m[6]);
                } elseif (isset($m[7]) && $m[7] !== '') {
                    $out[(string) $n++] = stripcslashes($m[7]);
                } elseif (isset($m[8]) && $m[8] !== '') {
                    $out[(string) $n++] = stripcslashes($m[8]);
                } elseif (isset($m[9])) {
                    $out[(string) $n++] = stripcslashes($m[9]);
                }
            }
        }
        return $out;
    }

    /** core/more's saved markup (block-library/src/more/save.js). */
    public static function moreHtml(?string $customText, bool $noTeaser): string
    {
        $tag = $customText !== null && $customText !== '' ? "<!--more {$customText}-->" : '<!--more-->';
        return $noTeaser ? $tag . "\n<!--noteaser-->" : $tag;
    }

    // ------------------------------------------------------------------
    // Conversion
    // ------------------------------------------------------------------

    /** @return array{blocks:list<array<string,mixed>>,unmapped:list<array<string,mixed>>,lost:int,total:int} */
    private function freeform(string $html, bool $allowHtml): array
    {
        $this->pieces = [];
        $this->unmapped = [];
        $this->lost = 0;
        $html = $this->specialComments($html);
        $html = $this->shortcodes($html);
        $r = ($this->html ?? new BasicHtml())->html(self::autop($html), $allowHtml, $this->pieces);
        return [
            'blocks' => $r['blocks'],
            'unmapped' => array_merge($this->unmapped, $r['unmapped']),
            'lost' => $r['lost'] + $this->lost,
            'total' => $r['total'] + $this->lost,
        ];
    }

    /** `<!--more-->` / `<!--nextpage-->` → placeholders standing alone (specialCommentConverter). */
    private function specialComments(string $html): string
    {
        $html = (string) preg_replace_callback('~<!--more(.*?)?-->(\s*<!--noteaser-->)?~', function (array $m): string {
            $custom = trim((string) ($m[1] ?? ''));
            $attrs = [];
            if ($custom !== '') {
                $attrs['customText'] = $custom;
            }
            $noTeaser = isset($m[2]) && $m[2] !== '';
            if ($noTeaser) {
                $attrs['noTeaser'] = true;
            }
            $node = ['name' => 'core/more'];
            if ($attrs !== []) {
                $node['attrs'] = $attrs;
            }
            $node['html'] = self::moreHtml($custom, $noTeaser);
            return $this->piece([$node]);
        }, $html);
        return (string) preg_replace_callback('~<!--nextpage-->~', fn (): string => $this->piece([['name' => 'core/nextpage', 'html' => '<!--nextpage-->']]), $html);
    }

    /** The converted shortcodes → placeholders standing alone. */
    private function shortcodes(string $html): string
    {
        $names = implode('|', array_map('preg_quote', self::CONVERTED_SHORTCODES));
        // [name atts]…[/name] or [name atts] (self-closing); [[name]] is an escaped shortcode and stays text.
        $re = '~(?<!\[)\[(' . $names . ')\b([^\]]*?)(?:/\]|\](?:(.*?)\[/\1\])?)(?!\])~s';
        return (string) preg_replace_callback($re, function (array $m): string {
            $name = $m[1];
            $atts = self::shortcodeAtts(trim($m[2]));
            $inner = $m[3] ?? '';
            $nodes = match ($name) {
                'caption', 'wp_caption' => $this->caption($atts, $inner, $m[0]),
                'gallery' => $this->gallery($atts, $m[0]),
                'embed' => BasicHtml::isLoneUrl(trim($inner)) ? [['name' => 'core/embed', 'attrs' => BasicHtml::embedAttrs(trim($inner))]] : null,
                'video', 'audio' => $this->media($name, $atts),
                default => null,
            };
            if ($nodes === null) {
                return $m[0];
            }
            return $this->piece($nodes);
        }, $html);
    }

    /**
     * [caption id="attachment_N" align="alignX" width="W"]<a><img/></a> text[/caption] → core/image
     * (block-library/src/image/transforms.js shortcode transform).
     *
     * @param array<string,string> $atts
     * @return list<array<string,mixed>>|null
     */
    private function caption(array $atts, string $inner, string $whole): ?array
    {
        if (preg_match('~(<a\b[^>]*>\s*)?<img\b[^>]*>(\s*</a>)?~is', $inner, $m) !== 1) {
            return null;
        }
        $captionHtml = trim(str_replace($m[0], '', $inner));
        if ($captionHtml === '' && isset($atts['caption'])) {
            $captionHtml = $atts['caption'];
        }
        $r = (new BasicHtml(static fn () => null))->map('<figure>' . $m[0] . '</figure>');
        $node = $r['blocks'][0] ?? null;
        if (!is_array($node) || ($node['name'] ?? null) !== 'core/image') {
            return null;
        }
        $attrs = (array) ($node['attrs'] ?? []);
        $caption = BasicHtml::inline($captionHtml);
        if ($caption !== '') {
            $attrs['caption'] = $caption;
        }
        if (isset($atts['id']) && preg_match('~(\d+)$~', $atts['id'], $id) === 1 && !isset($attrs['id'])) {
            $attrs['id'] = (int) $id[1];
        }
        if (isset($atts['align']) && preg_match('~^align(left|center|right)$~', $atts['align'], $a) === 1) {
            $attrs['align'] = $a[1];
        }
        if (isset($atts['width']) && is_numeric($atts['width'])) {
            $attrs['width'] = $atts['width'] . 'px';
        }
        return [['name' => 'core/image', 'attrs' => $attrs]];
    }

    /**
     * [gallery ids="…" columns="N" link="file|none" size="…"] → core/gallery of core/image
     * (block-library/src/gallery/transforms.js shortcode transform).
     *
     * @param array<string,string> $atts
     * @return list<array<string,mixed>>|null
     */
    private function gallery(array $atts, string $whole): ?array
    {
        $ids = array_values(array_filter(array_map('intval', preg_split('~\s*,\s*~', (string) ($atts['ids'] ?? $atts['include'] ?? '')) ?: []), static fn (int $i) => $i > 0));
        if ($ids === []) {
            return null;
        }
        $images = [];
        $missing = [];
        foreach ($ids as $id) {
            $a = $this->attachment($id, (string) ($atts['size'] ?? 'large'));
            if ($a === null) {
                $missing[] = $id;
                continue;
            }
            $img = ['id' => $id, 'url' => $a['url']];
            if (($a['alt'] ?? '') !== '') {
                $img['alt'] = $a['alt'];
            }
            if (isset($atts['size'])) {
                $img['sizeSlug'] = $atts['size'];
            }
            if (($atts['link'] ?? '') === 'file') {
                $img['linkDestination'] = 'media';
                $img['href'] = $a['full'] ?? $a['url'];
            }
            $images[] = ['name' => 'core/image', 'attrs' => $img];
        }
        if ($missing !== []) {
            $bytes = strlen(implode(',', $missing));
            $this->unmapped[] = BasicHtml::unmappedRow('[gallery]', 'attachments not found: ' . implode(', ', $missing), $bytes);
            $this->lost += $bytes;
        }
        if ($images === []) {
            return [['name' => 'core/shortcode', 'attrs' => ['text' => $whole], 'html' => $whole]];
        }
        $attrs = ['linkTo' => match ($atts['link'] ?? '') {
            'file' => 'media',
            'none' => 'none',
            default => 'attachment',
        }];
        if (isset($atts['columns']) && is_numeric($atts['columns'])) {
            $attrs['columns'] = (int) $atts['columns'];
        }
        if (isset($atts['size'])) {
            $attrs['sizeSlug'] = $atts['size'];
        }
        return [['name' => 'core/gallery', 'attrs' => $attrs, 'inner' => $images]];
    }

    /**
     * @param array<string,string> $atts
     * @return list<array<string,mixed>>|null
     */
    private function media(string $name, array $atts): ?array
    {
        $keys = $name === 'video' ? ['src', 'mp4', 'm4v', 'webm', 'ogv', 'flv'] : ['src', 'mp3', 'ogg', 'm4a', 'wav'];
        foreach ($keys as $k) {
            if (isset($atts[$k]) && $atts[$k] !== '') {
                return [['name' => 'core/' . $name, 'attrs' => ['src' => $atts[$k]]]];
            }
        }
        return null;
    }

    /** @return array{url:string,alt?:string,full?:string}|null */
    private function attachment(int $id, string $size): ?array
    {
        if ($this->attachment !== null) {
            return ($this->attachment)($id);
        }
        if (!function_exists('wp_get_attachment_image_src')) {
            return null;
        }
        // wp-includes/media.php wp_get_attachment_image_src(), wp_get_attachment_url() (post.php).
        $src = wp_get_attachment_image_src($id, $size);
        if (!is_array($src) || !is_string($src[0] ?? null)) {
            return null;
        }
        $out = ['url' => $src[0], 'full' => (string) (wp_get_attachment_url($id) ?: $src[0])];
        $alt = get_post_meta($id, '_wp_attachment_image_alt', true);
        if (is_string($alt) && $alt !== '') {
            $out['alt'] = $alt;
        }
        return $out;
    }

    /** A placeholder comment for ready nodes, on its own paragraph. */
    private function piece(array $nodes): string
    {
        $key = 'wpos:piece:' . count($this->pieces);
        $this->pieces[$key] = $nodes;
        return "\n\n<!--{$key}-->\n\n";
    }
}
