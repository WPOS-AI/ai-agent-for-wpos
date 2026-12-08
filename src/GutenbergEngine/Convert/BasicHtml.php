<?php
/**
 * The shared HTML step of the classic, Markdown and Elementor converters (03 §9).
 *
 * html(): the HTML parts go to Convert\HtmlToBlocks (GB-HTML) when it is built; until then, and whenever it is
 * not implemented, to this class's own mapping of the common elements, which follows the block editor's raw
 * handling (@wordpress/blocks api/raw-handling, the core blocks' `raw` transforms) for:
 *
 *   p → paragraph (a paragraph holding only shortcodes → core/shortcode, only one URL → core/embed, only an
 *   image → core/image), h1-h6 → heading, ul/ol → list (nested lists in list items), blockquote → quote
 *   (cite / footer → citation), pre → code (pre > code) or preformatted, table → table (thead/tbody/tfoot,
 *   caption), figure > img → image with caption, img → image, hr → separator, iframe of a known provider →
 *   embed, video/audio → video/audio, details → details; div, section, article, header, footer, main, aside,
 *   nav and span wrappers are unwrapped (divNormaliser); anything else (script, style, form, object, svg, …)
 *   is unmapped, or core/html with allow_html.
 *
 * Output is `node_input` nodes (common.json: name, attrs, inner, html) like Convert\Gbx, so gb_build and
 * gb_convert take them as a tree. Rich text keeps phrasing content only (raw-handling phrasing-content.js:
 * strong, em, a, code, …; b → strong, i → em; other wrappers unwrapped, their text kept).
 *
 * Fidelity (03 §9): the share of source bytes, text and media URLs, that reached native blocks: 1 − (bytes of
 * unmapped regions and core/html blocks) / (all bytes).
 *
 * Owner: GB-CLASSIC (shared with GB-MD, GB-FROM-EL). Spec: 03 §9.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\EngineError;

final class BasicHtml
{
    /** Phrasing tags kept in rich text, with the attributes each keeps (raw-handling phrasing-content.js). */
    public const PHRASING = [
        'strong' => [], 'em' => [], 'a' => ['href', 'target', 'rel', 'title'], 'code' => [], 'br' => [],
        'mark' => ['class', 'style'], 's' => [], 'del' => [], 'ins' => [], 'sub' => [], 'sup' => [], 'kbd' => [],
        'abbr' => ['title'], 'small' => [], 'q' => [], 'cite' => [], 'u' => [], 'img' => ['src', 'alt', 'class', 'width', 'height'],
    ];

    /** Tags renamed in rich text. */
    private const RENAME = ['b' => 'strong', 'i' => 'em', 'strike' => 's'];

    /** Wrappers whose children are converted in their place (divNormaliser). */
    private const UNWRAP = ['div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'nav', 'span', 'center', 'font', 'body', 'html', 'hgroup', 'address'];

    /** Elements never converted (their bytes are unmapped; core/html with allow_html). */
    private const OPAQUE = ['script', 'style', 'form', 'object', 'embed', 'svg', 'canvas', 'noscript', 'template', 'select', 'input', 'textarea', 'button', 'map', 'math', 'dl', 'fieldset', 'iframe'];

    /** Phrasing-level element names (inline runs at block level become one paragraph). */
    private const INLINE = ['a', 'abbr', 'b', 'br', 'cite', 'code', 'del', 'em', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'u', 'font', 'time', 'var', 'samp', 'dfn', 'bdi', 'bdo', 'wbr', 'label'];

    /** oEmbed providers the editor's embed variations know (block-library/src/embed/variations.js), by URL. */
    private const PROVIDERS = [
        'youtube' => ['~^https?://((m|www)\.)?youtube\.com/.+|^https?://youtu\.be/.+~i', 'video'],
        'vimeo' => ['~^https?://(www\.)?vimeo\.com/.+~i', 'video'],
        'twitter' => ['~^https?://(www\.)?(twitter|x)\.com/.+~i', 'rich'],
        'spotify' => ['~^https?://(open|play)\.spotify\.com/.+~i', 'rich'],
        'soundcloud' => ['~^https?://(www\.)?soundcloud\.com/.+~i', 'rich'],
        'flickr' => ['~^https?://(www\.)?flickr\.com/.+|^https?://flic\.kr/.+~i', 'photo'],
        'dailymotion' => ['~^https?://(www\.)?dailymotion\.com/.+~i', 'video'],
        'tiktok' => ['~^https?://(www\.)?tiktok\.com/.+~i', 'video'],
        'reddit' => ['~^https?://(www\.)?reddit\.com/.+~i', 'rich'],
        'ted' => ['~^https?://(www\.|embed\.)?ted\.com/.+~i', 'video'],
        'wordpress-tv' => ['~^https?://wordpress\.tv/.+~i', 'video'],
        'pinterest' => ['~^https?://(www\.)?pinterest\.[a-z.]+/.+~i', 'rich'],
    ];

    /** @var list<array{selector:string,reason:string,bytes:int}> */
    private array $unmapped = [];

    private int $lost = 0;

    /** null until known; false once Convert\HtmlToBlocks answered "not implemented" in this process. */
    private static ?bool $htmlToBlocksBuilt = null;

    /** @var array<string,list<array<string,mixed>>> placeholder comment → nodes (Classic) */
    private array $pieces = [];

    /**
     * @param \Closure|null $htmlToBlocks fn(string $html, bool $allowHtml): array the GB-HTML converter; default
     *                                    Convert\HtmlToBlocks, falling back to this class while it is not built
     */
    public function __construct(private readonly ?\Closure $htmlToBlocks = null)
    {
    }

    /**
     * {blocks, unmapped, fidelity, lost, total} for an HTML fragment: Convert\HtmlToBlocks when it is built,
     * else map(). $pieces are placeholder comments (`<!--wpos:piece:N-->`) to replace with ready nodes.
     *
     * @param array<string,list<array<string,mixed>>> $pieces
     * @return array{blocks:list<array<string,mixed>>,unmapped:list<array<string,mixed>>,fidelity:float,lost:int,total:int}
     */
    public function html(string $html, bool $allowHtml = false, array $pieces = []): array
    {
        if ($pieces === []) {
            return $this->delegate($html, $allowHtml) ?? $this->map($html, $allowHtml);
        }
        // Ready pieces stand alone (`<p><!--wpos:piece:N--></p>`): the HTML between them goes to the HTML step.
        $parts = preg_split('~(?:<p>\s*)?<!--(wpos:piece:\d+)-->(?:\s*</p>)?~', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        $out = ['blocks' => [], 'unmapped' => [], 'lost' => 0, 'total' => 0];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $nodes = $pieces[$part] ?? [];
                array_push($out['blocks'], ...$nodes);
                $out['total'] += BasicHtml::nodeBytes($nodes);
                continue;
            }
            if (trim($part) === '') {
                continue;
            }
            $r = $this->delegate($part, $allowHtml) ?? $this->map($part, $allowHtml);
            array_push($out['blocks'], ...$r['blocks']);
            array_push($out['unmapped'], ...$r['unmapped']);
            $out['lost'] += $r['lost'];
            $out['total'] += $r['total'];
        }
        $out['fidelity'] = self::fidelity($out['lost'], $out['total']);
        return $out;
    }

    /**
     * This class's own mapping (see the file comment).
     *
     * @param array<string,list<array<string,mixed>>> $pieces
     * @return array{blocks:list<array<string,mixed>>,unmapped:list<array<string,mixed>>,fidelity:float,lost:int,total:int}
     */
    public function map(string $html, bool $allowHtml = false, array $pieces = []): array
    {
        $this->unmapped = [];
        $this->lost = 0;
        $this->pieces = $pieces;
        $root = self::load($html);
        $total = self::bytesOf($root);
        foreach ($pieces as $nodes) {
            $total += self::nodeBytes($nodes);
        }
        $blocks = $root === null ? [] : $this->children($root, $allowHtml);
        return [
            'blocks' => $blocks,
            'unmapped' => $this->unmapped,
            'fidelity' => self::fidelity($this->lost, $total),
            'lost' => $this->lost,
            'total' => $total,
        ];
    }

    /**
     * Rich-text HTML of an HTML fragment: phrasing content only (b → strong, i → em; other tags unwrapped).
     */
    public static function inline(string $html): string
    {
        $root = self::load($html);
        return $root === null ? '' : self::trimRich(self::phrasing($root));
    }

    // ------------------------------------------------------------------
    // Pure static helpers (shared by the converters)
    // ------------------------------------------------------------------

    /** fidelity = 1 − lost / total, rounded to 3 places; 1 for an empty source. */
    public static function fidelity(int $lost, int $total): float
    {
        if ($total <= 0) {
            return 1.0;
        }
        return round(max(0.0, min(1.0, 1 - $lost / $total)), 3);
    }

    /** An `unmapped` row (gb_convert output). */
    public static function unmappedRow(string $selector, string $reason, int $bytes): array
    {
        return ['selector' => $selector, 'reason' => $reason, 'bytes' => max(0, $bytes)];
    }

    /** Source bytes of a text: its text without tags, trimmed and white space collapsed. */
    public static function textBytes(string $html): int
    {
        $text = html_entity_decode(strip_tags(preg_replace('~<(script|style)\b.*?</\1>~is', '', $html) ?? $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
        $text = trim(preg_replace('~\s+~u', ' ', $text) ?? $text);
        $media = 0;
        if (preg_match_all('~<(?:img|video|audio|source|iframe)\b[^>]*\bsrc\s*=\s*["\']([^"\']+)~i', $html, $m)) {
            foreach ($m[1] as $url) {
                $media += strlen($url);
            }
        }
        return strlen($text) + $media;
    }

    /** Bytes of the text and media URLs held by node_input nodes. */
    public static function nodeBytes(array $nodes): int
    {
        $n = 0;
        foreach ($nodes as $node) {
            foreach ((array) ($node['attrs'] ?? []) as $k => $v) {
                if (is_string($v) && in_array($k, ['content', 'text', 'value', 'citation', 'caption', 'summary', 'alt'], true)) {
                    $n += self::textBytes($v);
                } elseif (is_string($v) && in_array($k, ['url', 'src', 'mediaUrl'], true)) {
                    $n += strlen($v);
                } elseif (in_array($k, ['head', 'body', 'foot'], true) && is_array($v)) {
                    foreach ($v as $row) {
                        foreach ((array) ($row['cells'] ?? []) as $cell) {
                            $n += self::textBytes((string) ($cell['content'] ?? ''));
                        }
                    }
                }
            }
            $n += self::nodeBytes((array) ($node['inner'] ?? []));
        }
        return $n;
    }

    /**
     * core/embed attributes for $url: type and providerNameSlug from the editor's variations, responsive, and
     * the aspect-ratio class the editor adds for video providers.
     *
     * @return array<string,mixed>
     */
    public static function embedAttrs(string $url): array
    {
        $attrs = ['url' => $url];
        foreach (self::PROVIDERS as $slug => [$re, $type]) {
            if (preg_match($re, $url) === 1) {
                $attrs['type'] = $type;
                $attrs['providerNameSlug'] = $slug;
                $attrs['responsive'] = true;
                if ($type === 'video') {
                    $attrs['className'] = 'wp-embed-aspect-16-9 wp-has-aspect-ratio';
                }
                return $attrs;
            }
        }
        return $attrs;
    }

    /** True when $text is one http(s) URL and nothing else (the embed block's raw transform). */
    public static function isLoneUrl(string $text): bool
    {
        return preg_match('~^\s*(https?://[^\s<>"]+)\s*$~i', $text) === 1;
    }

    /** True when $text holds only shortcodes (the shortcode block's raw transform). */
    public static function isShortcodesOnly(string $text): bool
    {
        return preg_match('~^\s*(\[[^\]]+\]\s*)+$~', $text) === 1;
    }

    /**
     * The result of Convert\HtmlToBlocks (or a parse_blocks()-shaped list) as node_input nodes.
     *
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    public static function asNodes(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $b) {
            if (!is_array($b)) {
                continue;
            }
            if (isset($b['name'])) {
                $out[] = $b;
                continue;
            }
            if (!array_key_exists('blockName', $b)) {
                continue;
            }
            if ($b['blockName'] === null) {
                $html = trim((string) ($b['innerHTML'] ?? ''));
                if ($html !== '') {
                    $out[] = ['name' => 'core/freeform', 'html' => $html];
                }
                continue;
            }
            $node = ['name' => (string) $b['blockName']];
            if (!empty($b['attrs'])) {
                $node['attrs'] = (array) $b['attrs'];
            }
            $inner = self::asNodes((array) ($b['innerBlocks'] ?? []));
            if ($inner !== []) {
                $node['inner'] = $inner;
            }
            $out[] = $node;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Mapping
    // ------------------------------------------------------------------

    /** @return array{blocks:list<array<string,mixed>>,unmapped:list<array<string,mixed>>,fidelity:float,lost:int,total:int}|null */
    private function delegate(string $html, bool $allowHtml): ?array
    {
        if ($this->htmlToBlocks === null && self::$htmlToBlocksBuilt === false) {
            return null;
        }
        try {
            $r = $this->htmlToBlocks !== null
                ? ($this->htmlToBlocks)($html, $allowHtml)
                : (new HtmlToBlocks())->convert($html, '', true, $allowHtml);
        } catch (EngineError $e) {
            if ($e->isNotImplemented()) {
                if ($this->htmlToBlocks === null) {
                    self::$htmlToBlocksBuilt = false;
                }
                return null;
            }
            throw $e;
        }
        if (!is_array($r)) {
            return null;
        }
        $total = self::textBytes($html);
        $fidelity = is_numeric($r['fidelity'] ?? null) ? (float) $r['fidelity'] : 1.0;
        return [
            'blocks' => self::asNodes((array) ($r['blocks'] ?? [])),
            'unmapped' => array_values((array) ($r['unmapped'] ?? [])),
            'fidelity' => $fidelity,
            'lost' => (int) round($total * (1 - $fidelity)),
            'total' => $total,
        ];
    }

    /** The parsed fragment's container, or null for an empty one. */
    private static function load(string $html): ?\DOMElement
    {
        if (trim($html) === '') {
            return null;
        }
        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        // The XML declaration makes libxml read the fragment as UTF-8 (it assumes ISO-8859-1 otherwise).
        $dom->loadHTML('<?xml encoding="UTF-8"?><html><body><div id="wpos-convert-root">' . $html . '</div></body></html>', LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $dom->getElementById('wpos-convert-root');
        if ($root === null) {
            $xp = new \DOMXPath($dom);
            $found = $xp->query('//*[@id="wpos-convert-root"]');
            $root = $found !== false && $found->length > 0 ? $found->item(0) : null;
        }
        return $root instanceof \DOMElement ? $root : null;
    }

    private static function bytesOf(?\DOMNode $node): int
    {
        if ($node === null) {
            return 0;
        }
        $html = '';
        foreach ($node->childNodes as $c) {
            $html .= $node->ownerDocument->saveHTML($c);
        }
        return self::textBytes($html);
    }

    /**
     * Blocks for the children of $parent, inline runs gathered into paragraphs.
     *
     * @return list<array<string,mixed>>
     */
    private function children(\DOMNode $parent, bool $allowHtml): array
    {
        $out = [];
        $run = [];
        $flush = function () use (&$run, &$out): void {
            if ($run === []) {
                return;
            }
            $html = '';
            foreach ($run as $n) {
                $html .= self::phrasing($n, true);
            }
            $html = self::trimRich($html);
            $run = [];
            if ($html !== '' && preg_replace('~(<br>|\s|&nbsp;)+~', '', $html) !== '') {
                array_push($out, ...$this->paragraph($html));
            }
        };
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMComment) {
                $key = trim((string) $node->data);
                if (isset($this->pieces[$key])) {
                    $flush();
                    array_push($out, ...$this->pieces[$key]);
                }
                continue;
            }
            if ($node instanceof \DOMText) {
                $run[] = $node;
                continue;
            }
            if (!$node instanceof \DOMElement) {
                continue;
            }
            $tag = strtolower($node->tagName);
            if (in_array($tag, self::INLINE, true) && !($tag === 'span' && self::hasBlockChild($node)) && !($tag === 'a' && self::hasBlockChild($node))) {
                if ($tag === 'img' || (($tag === 'a') && self::loneImage($node) !== null)) {
                    $flush();
                    $out[] = $this->image($node, null);
                    continue;
                }
                $run[] = $node;
                continue;
            }
            $flush();
            array_push($out, ...$this->element($node, $allowHtml));
        }
        $flush();
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function element(\DOMElement $el, bool $allowHtml): array
    {
        $tag = strtolower($el->tagName);
        switch ($tag) {
            case 'p':
                foreach ($el->childNodes as $c) {
                    if ($c instanceof \DOMComment && isset($this->pieces[trim((string) $c->data)])) {
                        return $this->children($el, $allowHtml);
                    }
                }
                $img = self::loneImage($el);
                if ($img !== null) {
                    return [$this->image($img, null)];
                }
                if (self::hasBlockChild($el)) {
                    return $this->children($el, $allowHtml);
                }
                $html = self::trimRich(self::phrasing($el));
                return $html === '' ? [] : $this->paragraph($html, self::alignOf($el));
            case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
                $content = self::trimRich(self::phrasing($el));
                if ($content === '') {
                    return [];
                }
                $attrs = ['level' => (int) $tag[1], 'content' => $content];
                $align = self::alignOf($el);
                if ($align !== null) {
                    $attrs = TextAlign::apply('core/heading', $attrs, $align);
                }
                return [['name' => 'core/heading', 'attrs' => $attrs]];
            case 'ul':
            case 'ol':
                return [$this->listBlock($el, $allowHtml)];
            case 'blockquote':
                return [$this->quote($el, $allowHtml)];
            case 'pre':
                return [$this->pre($el)];
            case 'table':
                return [$this->table($el, null)];
            case 'figure':
                return $this->figure($el, $allowHtml);
            case 'hr':
                return [['name' => 'core/separator']];
            case 'video':
            case 'audio':
                $src = self::mediaSrc($el);
                if ($src === null) {
                    return $this->opaque($el, $allowHtml, "<{$tag}> without a source");
                }
                return [['name' => 'core/' . $tag, 'attrs' => ['src' => $src]]];
            case 'iframe':
                $src = (string) $el->getAttribute('src');
                $url = self::embedUrlOfIframe($src);
                if ($url !== null) {
                    return [['name' => 'core/embed', 'attrs' => self::embedAttrs($url)]];
                }
                return $this->opaque($el, $allowHtml, 'iframe of an unknown provider');
            case 'details':
                return [$this->details($el, $allowHtml)];
            case 'li':
                return $this->children($el, $allowHtml);
        }
        if (in_array($tag, self::UNWRAP, true) || in_array($tag, self::INLINE, true)) {
            return $this->children($el, $allowHtml);
        }
        if (in_array($tag, self::OPAQUE, true)) {
            return $this->opaque($el, $allowHtml, "<{$tag}> has no core block");
        }
        // Unknown elements (custom tags, dd/dt outside dl, …): their content, as the editor's raw handler does.
        return $this->children($el, $allowHtml);
    }

    /** @return list<array<string,mixed>> */
    private function paragraph(string $html, ?string $align = null): array
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
        if (self::isShortcodesOnly($text) && !str_contains($html, '<a ')) {
            $code = trim($text);
            return [['name' => 'core/shortcode', 'attrs' => ['text' => $code], 'html' => $code]];
        }
        if (self::isLoneUrl($text) && str_starts_with(strtolower(trim($text)), 'https')) {
            return [['name' => 'core/embed', 'attrs' => self::embedAttrs(trim($text))]];
        }
        $attrs = ['content' => $html];
        if ($align !== null) {
            $attrs = TextAlign::apply('core/paragraph', $attrs, $align);
        }
        return [['name' => 'core/paragraph', 'attrs' => $attrs]];
    }

    /** @return array<string,mixed> */
    private function listBlock(\DOMElement $el, bool $allowHtml): array
    {
        $attrs = [];
        if (strtolower($el->tagName) === 'ol') {
            $attrs['ordered'] = true;
            if ($el->hasAttribute('start') && is_numeric($el->getAttribute('start'))) {
                $attrs['start'] = (int) $el->getAttribute('start');
            }
            if ($el->hasAttribute('reversed')) {
                $attrs['reversed'] = true;
            }
        }
        $items = [];
        foreach ($el->childNodes as $li) {
            if ($li instanceof \DOMElement && strtolower($li->tagName) === 'li') {
                $items[] = $this->listItem($li, $allowHtml);
            } elseif ($li instanceof \DOMElement && in_array(strtolower($li->tagName), ['ul', 'ol'], true) && $items !== []) {
                // A list directly inside a list (invalid HTML the editor still nests under the previous item).
                $items[count($items) - 1]['inner'][] = $this->listBlock($li, $allowHtml);
            }
        }
        $node = ['name' => 'core/list'];
        if ($attrs !== []) {
            $node['attrs'] = $attrs;
        }
        if ($items !== []) {
            $node['inner'] = $items;
        }
        return $node;
    }

    /** @return array<string,mixed> */
    private function listItem(\DOMElement $li, bool $allowHtml): array
    {
        $html = '';
        $inner = [];
        foreach ($li->childNodes as $c) {
            if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['ul', 'ol'], true)) {
                $inner[] = $this->listBlock($c, $allowHtml);
                continue;
            }
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'p') {
                $html .= ($html !== '' ? '<br>' : '') . self::phrasing($c);
                continue;
            }
            $html .= self::phrasing($c, true);
        }
        $node = ['name' => 'core/list-item', 'attrs' => ['content' => self::trimRich($html)]];
        if ($inner !== []) {
            $node['inner'] = $inner;
        }
        return $node;
    }

    /** @return array<string,mixed> */
    private function quote(\DOMElement $el, bool $allowHtml): array
    {
        $citation = null;
        $copy = $el->cloneNode(true);
        // The last <cite> or <footer> anywhere in the quote (wpautop puts a trailing <cite> inside the <p>).
        $cites = [];
        foreach (['cite', 'footer'] as $t) {
            foreach ($copy->getElementsByTagName($t) as $c) {
                $cites[] = $c;
            }
        }
        if ($cites !== []) {
            $c = end($cites);
            $citation = self::trimRich(self::phrasing($c));
            $c->parentNode->removeChild($c);
        }
        $inner = $this->children($copy, $allowHtml);
        $node = ['name' => 'core/quote'];
        if ($citation !== null && $citation !== '') {
            $node['attrs'] = ['citation' => $citation];
        }
        if ($inner === []) {
            $inner = [['name' => 'core/paragraph', 'attrs' => ['content' => '']]];
        }
        $node['inner'] = $inner;
        return $node;
    }

    /** @return array<string,mixed> */
    private function pre(\DOMElement $el): array
    {
        $codes = [];
        $other = false;
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'code') {
                $codes[] = $c;
            } elseif (!($c instanceof \DOMText && trim($c->data) === '')) {
                $other = true;
            }
        }
        if (count($codes) === 1 && !$other) {
            $content = htmlspecialchars($codes[0]->textContent, ENT_NOQUOTES, 'UTF-8');
            return ['name' => 'core/code', 'attrs' => ['content' => rtrim($content, "\n")]];
        }
        $content = self::phrasing($el, false, true);
        return ['name' => 'core/preformatted', 'attrs' => ['content' => rtrim($content, "\n")]];
    }

    /** @return array<string,mixed> */
    private function table(\DOMElement $el, ?string $caption): array
    {
        $attrs = [];
        $sections = ['head' => [], 'body' => [], 'foot' => []];
        $rowsOf = static function (\DOMElement $section): array {
            $rows = [];
            foreach ($section->childNodes as $tr) {
                if (!$tr instanceof \DOMElement || strtolower($tr->tagName) !== 'tr') {
                    continue;
                }
                $cells = [];
                foreach ($tr->childNodes as $td) {
                    if (!$td instanceof \DOMElement || !in_array(strtolower($td->tagName), ['td', 'th'], true)) {
                        continue;
                    }
                    $cell = ['content' => self::trimRich(self::phrasing($td)), 'tag' => strtolower($td->tagName)];
                    foreach (['colspan', 'rowspan', 'scope'] as $a) {
                        if ($td->hasAttribute($a)) {
                            $cell[$a] = $td->getAttribute($a);
                        }
                    }
                    $align = self::alignOf($td);
                    if ($align !== null) {
                        $cell['align'] = $align;
                    }
                    $cells[] = $cell;
                }
                $rows[] = ['cells' => $cells];
            }
            return $rows;
        };
        foreach ($el->childNodes as $c) {
            if (!$c instanceof \DOMElement) {
                continue;
            }
            $t = strtolower($c->tagName);
            if ($t === 'thead') {
                $sections['head'] = array_merge($sections['head'], $rowsOf($c));
            } elseif ($t === 'tfoot') {
                $sections['foot'] = array_merge($sections['foot'], $rowsOf($c));
            } elseif ($t === 'tbody') {
                $sections['body'] = array_merge($sections['body'], $rowsOf($c));
            } elseif ($t === 'caption') {
                $caption ??= self::trimRich(self::phrasing($c));
            }
        }
        // <tr> directly in <table> (libxml adds tbody only for some input).
        $direct = $rowsOf($el);
        if ($direct !== []) {
            $sections['body'] = array_merge($sections['body'], $direct);
        }
        foreach ($sections as $k => $rows) {
            if ($rows !== []) {
                $attrs[$k] = $rows;
            }
        }
        if ($caption !== null && $caption !== '') {
            $attrs['caption'] = $caption;
        }
        return ['name' => 'core/table', 'attrs' => $attrs];
    }

    /** @return list<array<string,mixed>> */
    private function figure(\DOMElement $el, bool $allowHtml): array
    {
        $caption = null;
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'figcaption') {
                $caption = self::trimRich(self::phrasing($c));
            }
        }
        foreach ($el->childNodes as $c) {
            if (!$c instanceof \DOMElement) {
                continue;
            }
            $t = strtolower($c->tagName);
            if ($t === 'img' || ($t === 'a' && self::loneImage($c) !== null)) {
                return [$this->image($c, $caption, self::alignFromClass((string) $el->getAttribute('class')))];
            }
            if ($t === 'table') {
                return [$this->table($c, $caption)];
            }
            if ($t === 'video' || $t === 'audio') {
                $src = self::mediaSrc($c);
                if ($src !== null) {
                    $attrs = ['src' => $src];
                    if ($caption !== null && $caption !== '') {
                        $attrs['caption'] = $caption;
                    }
                    return [['name' => 'core/' . $t, 'attrs' => $attrs]];
                }
            }
            if ($t === 'blockquote') {
                return [$this->quote($c, $allowHtml)];
            }
        }
        $copy = $el->cloneNode(true);
        foreach (iterator_to_array($copy->childNodes) as $c) {
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'figcaption') {
                $copy->removeChild($c);
            }
        }
        $out = $this->children($copy, $allowHtml);
        if ($caption !== null && $caption !== '') {
            $out[] = ['name' => 'core/paragraph', 'attrs' => ['content' => $caption]];
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function image(\DOMElement $el, ?string $caption, ?string $align = null): array
    {
        $href = null;
        $img = $el;
        if (strtolower($el->tagName) === 'a') {
            $href = (string) $el->getAttribute('href');
            $img = self::loneImage($el) ?? $el;
        }
        $attrs = ['url' => (string) $img->getAttribute('src')];
        if ($img->hasAttribute('alt') && $img->getAttribute('alt') !== '') {
            $attrs['alt'] = (string) $img->getAttribute('alt');
        }
        $class = (string) $img->getAttribute('class');
        if (preg_match('~\bwp-image-(\d+)\b~', $class, $m) === 1) {
            $attrs['id'] = (int) $m[1];
        }
        if (preg_match('~\bsize-([a-z0-9_-]+)\b~', $class, $m) === 1) {
            $attrs['sizeSlug'] = $m[1];
        }
        $align ??= self::alignFromClass($class);
        if ($align !== null) {
            $attrs['align'] = $align;
        }
        if ($href !== null && $href !== '') {
            $attrs['href'] = $href;
            // The full-size file of the image (src minus WordPress's "-WxH" size suffix) is a media link.
            $full = preg_replace('~-\d+x\d+(\.[a-z0-9]+)$~i', '$1', $attrs['url']);
            $attrs['linkDestination'] = $href === $attrs['url'] || $href === $full ? 'media' : 'custom';
        }
        if ($caption !== null && $caption !== '') {
            $attrs['caption'] = $caption;
        }
        return ['name' => 'core/image', 'attrs' => $attrs];
    }

    /** @return array<string,mixed> */
    private function details(\DOMElement $el, bool $allowHtml): array
    {
        $summary = '';
        $copy = $el->cloneNode(true);
        foreach (iterator_to_array($copy->childNodes) as $c) {
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'summary') {
                $summary = self::trimRich(self::phrasing($c));
                $copy->removeChild($c);
            }
        }
        $inner = $this->children($copy, $allowHtml);
        $node = ['name' => 'core/details', 'attrs' => ['summary' => $summary]];
        if ($inner !== []) {
            $node['inner'] = $inner;
        }
        return $node;
    }

    /** @return list<array<string,mixed>> */
    private function opaque(\DOMElement $el, bool $allowHtml, string $reason): array
    {
        $html = (string) $el->ownerDocument->saveHTML($el);
        $bytes = max(1, self::textBytes($html));
        $this->lost += $bytes;
        if ($allowHtml) {
            return [['name' => 'core/html', 'attrs' => ['content' => $html]]];
        }
        $this->unmapped[] = self::unmappedRow(self::selector($el), $reason, $bytes);
        return [];
    }

    // ------------------------------------------------------------------
    // Rich text
    // ------------------------------------------------------------------

    /**
     * Rich-text HTML of $node's content ($self: include $node itself when it is phrasing or text).
     */
    private static function phrasing(\DOMNode $node, bool $self = false, bool $keepWhite = false): string
    {
        if ($self) {
            if ($node instanceof \DOMText) {
                return self::text($node->data, $keepWhite);
            }
            if ($node instanceof \DOMElement) {
                return self::phrasingElement($node, $keepWhite);
            }
            return '';
        }
        $out = '';
        foreach ($node->childNodes as $c) {
            if ($c instanceof \DOMText) {
                $out .= self::text($c->data, $keepWhite);
            } elseif ($c instanceof \DOMElement) {
                $out .= self::phrasingElement($c, $keepWhite);
            }
        }
        return $out;
    }

    private static function phrasingElement(\DOMElement $el, bool $keepWhite): string
    {
        $tag = strtolower($el->tagName);
        $tag = self::RENAME[$tag] ?? $tag;
        if (in_array($tag, ['script', 'style', 'template', 'noscript'], true)) {
            return '';
        }
        if (!isset(self::PHRASING[$tag])) {
            $inner = self::phrasing($el, false, $keepWhite);
            // Block-level wrappers inside rich text break the line, as the editor's rich text does.
            return in_array($tag, ['p', 'div', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) && trim($inner) !== '' ? $inner . '<br>' : $inner;
        }
        if ($tag === 'br') {
            return '<br>';
        }
        $attrs = '';
        foreach (self::PHRASING[$tag] as $a) {
            if ($el->hasAttribute($a)) {
                $attrs .= ' ' . $a . '="' . htmlspecialchars((string) $el->getAttribute($a), ENT_QUOTES | ENT_HTML5, 'UTF-8', false) . '"';
            }
        }
        if ($tag === 'img') {
            return '<img' . $attrs . '>';
        }
        if ($tag === 'a' && !$el->hasAttribute('href')) {
            return self::phrasing($el, false, $keepWhite);
        }
        return '<' . $tag . $attrs . '>' . self::phrasing($el, false, $keepWhite) . '</' . $tag . '>';
    }

    private static function text(string $text, bool $keepWhite): string
    {
        if (!$keepWhite) {
            $text = preg_replace('~[ \t\r\n]+~', ' ', $text) ?? $text;
        }
        return str_replace("\u{00A0}", '&nbsp;', htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8'));
    }

    /** Trim white space and leading/trailing <br> of a rich-text value. */
    public static function trimRich(string $html): string
    {
        // wpautop's "<br />\n": the newline after a line break is not a space.
        $html = preg_replace('~<br>\s+~', '<br>', $html) ?? $html;
        $prev = null;
        while ($prev !== $html) {
            $prev = $html;
            $html = preg_replace('~^(\s|<br>)+|(\s|<br>)+$~', '', $html) ?? $html;
        }
        return $html;
    }

    // ------------------------------------------------------------------
    // DOM helpers
    // ------------------------------------------------------------------

    /** The only image inside $el (optionally inside one link), with nothing but white space around it. */
    private static function loneImage(\DOMElement $el): ?\DOMElement
    {
        $found = null;
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMText && trim(str_replace("\u{00A0}", ' ', $c->data)) === '') {
                continue;
            }
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'br') {
                continue;
            }
            if ($found !== null || !$c instanceof \DOMElement) {
                return null;
            }
            $t = strtolower($c->tagName);
            if ($t === 'img') {
                $found = $el->tagName === 'a' || strtolower($el->tagName) === 'a' ? $c : $c;
                continue;
            }
            if ($t === 'a' && strtolower($el->tagName) !== 'a' && self::loneImage($c) !== null) {
                $found = $c;
                continue;
            }
            return null;
        }
        return $found;
    }

    private static function hasBlockChild(\DOMElement $el): bool
    {
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement) {
                $t = strtolower($c->tagName);
                if (!in_array($t, self::INLINE, true) || (($t === 'span' || $t === 'a') && self::hasBlockChild($c))) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function alignOf(\DOMElement $el): ?string
    {
        $style = strtolower((string) $el->getAttribute('style'));
        if (preg_match('~text-align\s*:\s*(left|center|right)~', $style, $m) === 1) {
            return $m[1];
        }
        $align = strtolower((string) $el->getAttribute('align'));
        if (in_array($align, ['left', 'center', 'right'], true)) {
            return $align;
        }
        return self::alignFromClass((string) $el->getAttribute('class'), 'has-text-align-');
    }

    private static function alignFromClass(string $class, string $prefix = 'align'): ?string
    {
        if (preg_match('~\b' . preg_quote($prefix, '~') . '(left|center|right|wide|full)\b~', $class, $m) === 1) {
            return $m[1];
        }
        return null;
    }

    private static function mediaSrc(\DOMElement $el): ?string
    {
        if ($el->getAttribute('src') !== '') {
            return (string) $el->getAttribute('src');
        }
        foreach ($el->childNodes as $c) {
            if ($c instanceof \DOMElement && strtolower($c->tagName) === 'source' && $c->getAttribute('src') !== '') {
                return (string) $c->getAttribute('src');
            }
        }
        return null;
    }

    /** The watch URL of an embedded YouTube/Vimeo player, or null. */
    private static function embedUrlOfIframe(string $src): ?string
    {
        if (preg_match('~youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{6,})~', $src, $m) === 1) {
            return 'https://www.youtube.com/watch?v=' . $m[1];
        }
        if (preg_match('~player\.vimeo\.com/video/(\d+)~', $src, $m) === 1) {
            return 'https://vimeo.com/' . $m[1];
        }
        return null;
    }

    /** A short CSS selector for an unmapped region (tag, id or first class, up to two ancestors). */
    private static function selector(\DOMElement $el): string
    {
        $parts = [];
        $n = $el;
        for ($i = 0; $i < 3 && $n instanceof \DOMElement && $n->getAttribute('id') !== 'wpos-convert-root'; $i++) {
            $s = strtolower($n->tagName);
            if ($n->getAttribute('id') !== '') {
                $s .= '#' . $n->getAttribute('id');
            } elseif (trim((string) $n->getAttribute('class')) !== '') {
                $s .= '.' . (preg_split('~\s+~', trim((string) $n->getAttribute('class')))[0] ?? '');
            }
            array_unshift($parts, $s);
            $n = $n->parentNode;
        }
        return implode(' > ', $parts);
    }
}
