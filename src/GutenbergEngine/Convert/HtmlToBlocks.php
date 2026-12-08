<?php
/**
 * HTML (with CSS) → native blocks on WP_HTML_Processor, own converter (D3) (03 §9).
 *
 * Usable as a library (Convert\Classic and Convert\Markdown may call it for their HTML): `convert()` answers
 * `{blocks, unmapped, fidelity, warnings}` where `blocks` are **node_input nodes** (common.json: `name`,
 * `attrs` with sourced attributes such as `content` included, `inner`), the shape gb_build's `tree` format
 * and Ops\Convert take; the writer makes their markup (generators, else the materializer, 02 §1).
 *
 * Pipeline: Convert\HtmlDom (the element tree, WordPress's HTML API) → Convert\CssCascade (`<style>` + `css`
 * + inline styles, per element) → the mapping below → Convert\CssMapper (supports, snapped to the kit's
 * presets) filtered by each block's supports (the generator tables, Markup\Core\*Tables, WordPress 7.1.5).
 *
 * Mapping (first rule that applies):
 *
 * | Source | Blocks |
 * |---|---|
 * | `h1`–`h6` | core/heading {level, content} |
 * | `p`, and runs of text/inline elements in a container | core/paragraph {content} (only button-like links → core/buttons) |
 * | `ul`/`ol` (`start`, `reversed`), `li`, nested lists | core/list > core/list-item (> core/list) |
 * | `nav` holding a list of links | core/navigation > core/navigation-link {label, url} |
 * | `blockquote` (+ `cite`, `footer`, `figcaption`) | core/quote {citation} > blocks |
 * | `img`, `picture`, `figure` > `img` + `figcaption`, `a` > `img` | core/image {url, alt, caption, href} |
 * | `figure` > `blockquote` / `table` | core/quote / core/table with caption |
 * | `table` (thead/tbody/tfoot, th/td, colspan/rowspan, caption) | core/table {head, body, foot, caption} |
 * | `pre` > `code` / `pre` | core/code / core/preformatted |
 * | `hr` | core/separator |
 * | `details` > `summary` | core/details {summary} > blocks |
 * | `a`/`button` styled as a button (class btn/button/cta, role=button, a background, or padding with a border or radius) | core/buttons > core/button {text, url}; `is-style-outline` when only bordered |
 * | `iframe` YouTube / Vimeo; `video`; `audio` | core/embed {url, providerNameSlug}; core/video; core/audio |
 * | container with a background `url()` (gradient layer or overlay child/`::before` = overlay), or an absolutely positioned `img`/`video` behind content | core/cover {url, dimRatio, overlay colour, minHeight} > blocks |
 * | `display:grid`: `repeat(auto-fit|auto-fill, minmax(X, …))` / N equal tracks / unequal `fr` tracks | group `layout: grid` {minimumColumnWidth} / {columnCount}; core/columns with widths; only images → core/gallery {columns} |
 * | `display:flex` row: image + text | core/media-text {mediaPosition, mediaWidth} |
 * | `display:flex` row: ≥ 2 content boxes (≤ 6) | core/columns > core/column {width}; a top-level styled or semantic one inside a full-width constrained group (its box styles), the columns `align: wide` |
 * | other `display:flex` | group `layout: flex` {orientation, justifyContent, verticalAlignment, flexWrap}; gap → blockGap |
 * | `max-width` + auto side margins (also an unstyled inner wrapper, merged into its parent) | group `layout: constrained` {contentSize} (left out when it is the theme's) |
 * | `section`, `header`, `footer`, `main`, `article`, `aside`, or a styled `div` | core/group {tagName}; top-level styled sections `align: full` with `layout: constrained` (not when the section holds only one image/video/iframe) |
 * | unstyled `div`/`span` wrappers | unwrapped |
 * | an empty element with a height | core/spacer {height} |
 * | `form` and form controls, `svg`, `canvas`, `object`, other `iframe`s | not convertible: core/html only with `allow_html`, otherwise left out; both listed in `unmapped` |
 * | `script` | core/html with allow_html and the unfiltered_html capability (03 §5.4 floor 7), else left out; listed; an embed wrapper with its scripts is one core/html |
 * | `noscript`, `template` | always left out and listed |
 *
 * Styles: CssMapper per element (colours, gradients, background images, typography, spacing, border, radius,
 * shadow, min-height, aspect-ratio), filtered by the block's supports; `text-align` is inherited onto text
 * blocks where the site keeps it (Convert\TextAlign: `style.typography.textAlign` on 7.x, heading `textAlign` /
 * paragraph `align` on 6.9; quote `textAlign`; buttons justify); `position: sticky` → group
 * `style.position`; `grid-column: span N` → `style.layout.columnSpan`. Declarations no support expresses
 * (transform, transition, animation, filter, backdrop-filter, opacity, text-shadow, …) and `:hover`/`:focus`/
 * `::before`/`::after` rules become the block's `style.css` (`&:hover{…}`) when the site has per-block custom
 * CSS (`wp_render_custom_css_support_styles`, wp-includes/block-supports/custom-css.php, 7.0; feature-detected)
 * and the block supports `customCSS`, with gb_custom_css; otherwise they are listed in `unmapped` with a
 * `css:` reason and 0 bytes. `@media` rules that do not apply to a 1440px desktop are listed the same way
 * (`css: responsive rules`).
 *
 * Fidelity (03 §9): the share of the source's text bytes (whitespace collapsed) and media URL bytes (plus one
 * byte per form control, svg, canvas, object, script, plus a script's src) that reached native blocks: 1 − (bytes of unmapped regions, also
 * those kept as core/html) / total.
 *
 * Paragraphs follow the editor's raw transforms as Convert\BasicHtml does: only shortcodes → core/shortcode,
 * one https URL → core/embed.
 *
 * Owner: GB-HTML. Spec: 03 §9.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Markup\Core\LayoutTables;
use WPOS\GutenbergEngine\Markup\Core\MediaTables;
use WPOS\GutenbergEngine\Markup\Core\TextTables;
use WPOS\GutenbergEngine\Markup\RichText;
use WPOS\GutenbergEngine\Result;

final class HtmlToBlocks
{
    /** Phrasing elements (HTML Standard §3.2.5.2.5) that stay inside rich text. */
    private const INLINE = ['a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'dfn', 'em', 'i', 'kbd', 'mark', 'q', 's', 'samp', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr', 'del', 'ins', 'font', 'strike', 'big', 'label', 'svg'];

    /** Inline tags kept in rich text, with the tag written. */
    private const FORMATS = ['strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em', 'code' => 'code', 'kbd' => 'kbd', 'sub' => 'sub', 'sup' => 'sup', 's' => 's', 'del' => 's', 'strike' => 's', 'mark' => 'mark'];

    /** core/group tagName values (group/block.json). */
    private const GROUP_TAGS = ['header', 'main', 'section', 'article', 'aside', 'footer'];

    /** Never converted; never kept as HTML except `script` (allow_html and unfiltered_html, 03 §5.4 floor 7). */
    private const DROP = ['script', 'noscript', 'template'];

    /** Not convertible (core has no block): core/html with allow_html, else left out. */
    private const UNCONVERTIBLE = ['form' => 'form', 'input' => 'form_control', 'select' => 'form_control', 'textarea' => 'form_control', 'button' => null, 'svg' => 'svg', 'canvas' => 'canvas', 'object' => 'object', 'embed' => 'object', 'math' => 'math', 'map' => 'map', 'dialog' => 'dialog', 'fieldset' => 'form'];

    /** Declarations that make a container visible (so it is a group, not unwrapped). */
    private const VISUAL = ['background-color', 'background-image', 'color', 'box-shadow', 'min-height', 'font-size', 'font-family', 'font-weight', 'line-height', 'letter-spacing', 'text-transform'];

    /** CSS property => support path (below `supports`), to keep only what the block supports. */
    private const PROP_SUPPORT = [
        'color' => 'color.text', 'background-color' => 'color.background',
        'font-size' => 'typography.fontSize', 'font-family' => 'typography.fontFamily', 'font-weight' => 'typography.fontWeight',
        'font-style' => 'typography.fontStyle', 'line-height' => 'typography.lineHeight', 'letter-spacing' => 'typography.letterSpacing',
        'text-transform' => 'typography.textTransform', 'text-decoration' => 'typography.textDecoration', 'text-decoration-line' => 'typography.textDecoration',
        'row-gap' => 'spacing.blockGap', 'column-gap' => 'spacing.blockGap', 'box-shadow' => 'shadow',
        'min-height' => 'dimensions.minHeight', 'aspect-ratio' => 'dimensions.aspectRatio',
    ];

    private const EMBEDS = [
        '~^(?:https?:)?//(?:www\.)?(?:youtube(?:-nocookie)?\.com/embed/|youtu\.be/)([\w-]{6,})~i' => ['youtube', 'https://www.youtube.com/watch?v=%s', 'video'],
        '~^(?:https?:)?//player\.vimeo\.com/video/(\d+)~i' => ['vimeo', 'https://vimeo.com/%s', 'video'],
        '~^(?:https?:)?//open\.spotify\.com/embed/(\w+/\w+)~i' => ['spotify', 'https://open.spotify.com/%s', 'rich'],
    ];

    private HtmlDom $dom;
    private CssCascade $css;
    /** @var array<string,mixed> */
    private array $tokenRows = [];
    private bool $snap = true;
    private bool $allowHtml = false;
    /** @var list<array{selector:string,reason:string,bytes:int}> */
    private array $unmapped = [];
    /** @var list<array<string,mixed>> */
    private array $warnings = [];
    private int $lost = 0;

    /**
     * @param array<string,mixed>|null $tokens GlobalStyles::tokensOf() of the merged kit; null reads the site's
     * @param bool|null $customCss per-block custom CSS available; null detects (7.0+)
     * @param bool|null $unfilteredHtml the acting user may save scripts (current_user_can( 'unfiltered_html' ),
     *                                  wp-includes/capabilities.php); null detects, false without WordPress
     */
    public function __construct(
        private readonly ?array $tokens = null,
        private readonly ?bool $customCss = null,
        private readonly ?bool $unfilteredHtml = null,
    ) {
    }

    /**
     * {blocks, unmapped, fidelity}: parse_blocks()-shaped blocks for $html.
     *
     * The blocks are node_input nodes (name, attrs, inner), see the class comment; plus `warnings`.
     */
    public function convert(string $html, string $css = '', bool $snapTokens = true, bool $allowHtml = false): array
    {
        $this->dom = HtmlDom::parse($html);
        $this->css = new CssCascade($this->dom, $this->dom->css . "\n" . $css);
        $this->tokenRows = $this->tokens ?? CssMapper::siteTokens();
        $this->snap = $snapTokens;
        $this->allowHtml = $allowHtml;
        $this->unmapped = [];
        $this->warnings = [];
        $this->lost = 0;

        $blocks = $this->children(HtmlDom::ROOT, ['top' => true]);

        foreach (array_unique($this->css->responsive) as $q) {
            $this->unmapped[] = ['selector' => $q, 'reason' => 'css: responsive rules (converted for a 1440px desktop)', 'bytes' => 0];
        }
        foreach (array_slice(array_unique($this->css->skipped), 0, 20) as $s) {
            $this->unmapped[] = ['selector' => $s, 'reason' => 'css: selector outside the supported subset', 'bytes' => 0];
        }

        $total = $this->bytes(HtmlDom::ROOT);
        $fidelity = $total > 0 ? max(0.0, min(1.0, ($total - $this->lost) / $total)) : ($blocks === [] ? 0.0 : 1.0);

        return [
            'blocks' => $blocks,
            'unmapped' => $this->unmapped,
            'fidelity' => round($fidelity, 4),
            'warnings' => Result::dedupe($this->warnings),
        ];
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /**
     * Whether a block's supports (the generator tables, 7.1.5) allow a style path (`color.text`,
     * `typography.fontSize`, `spacing.margin.top`, `border.radius`, `shadow`, ...).
     */
    public static function supports(string $block, string $path): bool
    {
        $s = TextTables::SUPPORTS[$block] ?? LayoutTables::SUPPORTS[$block] ?? MediaTables::SUPPORTS[$block] ?? null;
        if (!is_array($s)) {
            return false;
        }
        $parts = explode('.', $path);
        switch ($parts[0]) {
            case 'color':
                $c = $s['color'] ?? null;
                if (!is_array($c) && $c !== true) {
                    return false;
                }
                $c = is_array($c) ? $c : [];
                return match ($parts[1] ?? '') {
                    'text' => ($c['text'] ?? true) !== false,
                    'background' => ($c['background'] ?? true) !== false,
                    'gradient' => !empty($c['gradients']),
                    default => false,
                };
            case 'typography':
                $t = is_array($s['typography'] ?? null) ? $s['typography'] : [];
                $k = $parts[1] ?? '';
                $keys = [$k, '__experimental' . ucfirst($k)];
                foreach ($keys as $key) {
                    if (!empty($t[$key])) {
                        return true;
                    }
                }
                return false;
            case 'spacing':
                $sp = is_array($s['spacing'] ?? null) ? $s['spacing'] : [];
                $v = $sp[$parts[1] ?? ''] ?? null;
                if (is_array($v) && isset($parts[2])) {
                    return in_array($parts[2], $v, true) || (in_array($parts[2], ['top', 'bottom'], true) && in_array('vertical', $v, true)) || (in_array($parts[2], ['left', 'right'], true) && in_array('horizontal', $v, true));
                }
                return !empty($v);
            case 'border':
                $b = $s['__experimentalBorder'] ?? $s['border'] ?? null;
                if ($b === true) {
                    return true;
                }
                return is_array($b) && !empty($b[$parts[1] ?? '']);
            case 'shadow':
                return !empty($s['shadow']);
            case 'dimensions':
                $d = is_array($s['dimensions'] ?? null) ? $s['dimensions'] : [];
                return !empty($d[$parts[1] ?? '']);
            case 'background':
                $bg = is_array($s['background'] ?? null) ? $s['background'] : [];
                return !empty($bg[$parts[1] ?? '']);
            case 'customCSS':
                return ($s['customCSS'] ?? true) !== false;
            case 'anchor':
                return !empty($s['anchor']);
            case 'align':
                return !empty($s['align']);
        }
        return false;
    }

    /** A rich-text value as the editor would store it (Markup\RichText), else the value as built. */
    public static function rich(string $html, bool $preserveWhiteSpace = false): string
    {
        return RichText::normalize($html, $preserveWhiteSpace) ?? $html;
    }

    // ------------------------------------------------------------------
    // Tree walk
    // ------------------------------------------------------------------

    /**
     * Blocks of an element's children: block-level children convert one by one, runs of text and inline
     * elements become paragraphs (or buttons); adjacent core/buttons merge.
     *
     * @param array<string,mixed> $ctx
     * @param list<int>|null $only these children instead of all
     * @return list<array<string,mixed>>
     */
    private function children(int $id, array $ctx, ?array $only = null): array
    {
        $out = [];
        $run = [];
        foreach ($only ?? $this->dom->children($id) as $c) {
            if ($this->isInline($c)) {
                $run[] = $c;
                continue;
            }
            array_push($out, ...$this->run($run, $id));
            $run = [];
            array_push($out, ...$this->block($c, $ctx));
        }
        array_push($out, ...$this->run($run, $id));
        return self::mergeButtons($out);
    }

    /**
     * @param list<array<string,mixed>> $blocks
     * @return list<array<string,mixed>>
     */
    private static function mergeButtons(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $b) {
            $last = $out === [] ? null : count($out) - 1;
            if ($last !== null && $b['name'] === 'core/buttons' && $out[$last]['name'] === 'core/buttons' && ($b['attrs'] ?? []) == ($out[$last]['attrs'] ?? [])) {
                array_push($out[$last]['inner'], ...$b['inner']);
                continue;
            }
            $out[] = $b;
        }
        return $out;
    }

    private function isInline(int $id): bool
    {
        $tag = $this->dom->tag($id);
        if ($tag === '#text') {
            return true;
        }
        if ($tag === 'svg') {
            return true; // an icon inside text; alone it is reported (run())
        }
        if (!in_array($tag, self::INLINE, true)) {
            return false;
        }
        $display = strtolower($this->css->computed($id)['display'] ?? '');
        if (in_array($display, ['block', 'flex', 'grid', 'list-item', 'table'], true) && !$this->isButton($id) && $tag !== 'svg') {
            return false;
        }
        return !$this->hasBlockDescendant($id);
    }

    private function hasBlockDescendant(int $id): bool
    {
        foreach ($this->dom->children($id) as $c) {
            $tag = $this->dom->tag($c);
            if ($tag === '#text' || $tag === 'svg') {
                continue;
            }
            if (!in_array($tag, self::INLINE, true) || $this->hasBlockDescendant($c)) {
                return true;
            }
        }
        return false;
    }

    private function hasBlockChild(int $id): bool
    {
        foreach ($this->dom->children($id) as $c) {
            if (!$this->isInline($c)) {
                return true;
            }
        }
        return false;
    }

    /** Non-whitespace text or element children. @return list<int> */
    private function meaningful(int $id): array
    {
        return array_values(array_filter($this->dom->children($id), fn (int $c): bool => $this->dom->tag($c) !== '#text' || trim((string) $this->dom->nodes[$c]['text']) !== ''));
    }

    /**
     * A run of inline nodes: nothing (whitespace), buttons (only button-like links), unmapped (only
     * svg), else one paragraph.
     *
     * @param list<int> $run
     * @return list<array<string,mixed>>
     */
    private function run(array $run, int $parent): array
    {
        $real = array_values(array_filter($run, fn (int $c): bool => $this->dom->tag($c) !== '#text' || trim((string) $this->dom->nodes[$c]['text']) !== ''));
        if ($real === []) {
            return [];
        }
        $buttons = array_filter($real, fn (int $c): bool => $this->isButton($c));
        if (count($buttons) === count($real)) {
            return [$this->buttons($real, $parent)];
        }
        $svgs = array_filter($real, fn (int $c): bool => $this->dom->tag($c) === 'svg');
        if (count($svgs) === count($real)) {
            $out = [];
            foreach ($real as $s) {
                array_push($out, ...$this->unconvertible($s, 'svg'));
            }
            return $out;
        }
        $content = $this->inline($run);
        if (trim(strip_tags($content)) === '' && !str_contains($content, '<img')) { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
            return [];
        }
        $attrs = ['content' => $content];
        if (count($real) === 1 && $this->dom->tag($real[0]) !== '#text' && $this->dom->tag($real[0]) !== 'a') {
            // One styled inline element alone (an eyebrow, a price): its styles are the paragraph's.
            $attrs = $this->styled('core/paragraph', $attrs, $real[0]);
        }
        $attrs = $this->withTextAlign('core/paragraph', $attrs, $parent);
        return [self::paragraphNode($attrs)];
    }

    /**
     * A paragraph, or what the editor's raw handling makes of its text (the blocks' `raw` transforms, shared with
     * Convert\BasicHtml): only shortcodes → core/shortcode, one https URL → core/embed.
     *
     * @param array<string,mixed> $attrs
     * @return array<string,mixed>
     */
    private static function paragraphNode(array $attrs): array
    {
        $html = (string) ($attrs['content'] ?? '');
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
        if (BasicHtml::isShortcodesOnly($text) && !str_contains($html, '<a ')) {
            $code = trim($text);
            $node = self::node('core/shortcode', ['text' => $code]);
            $node['html'] = $code;
            return $node;
        }
        if (BasicHtml::isLoneUrl($text) && str_starts_with(strtolower(trim($text)), 'https')) {
            return self::node('core/embed', BasicHtml::embedAttrs(trim($text)));
        }
        return self::node('core/paragraph', $attrs);
    }

    /**
     * Blocks for one block-level element.
     *
     * @param array<string,mixed> $ctx
     * @return list<array<string,mixed>>
     */
    private function block(int $id, array $ctx): array
    {
        $tag = $this->dom->tag($id);
        if ($tag !== 'script' && $this->keepsScripts() && $this->isEmbedWrapper($id)) {
            // EVAL2 (brief 18): an embed is its wrapper plus its scripts (`<div class="hs-form"><script src>…
            // <script>create()</script></div>`: the loader renders into the wrapper). One core/html block keeps
            // them together; split into bare scripts the wrapper was lost.
            $this->report($id, 'embed with scripts', true);
            $html = $this->dom->outerHtml($id);
            $node = self::node('core/html', ['content' => $html]);
            $node['html'] = $html;
            return [$node];
        }
        if ($tag === 'script' && $this->keepsScripts()) {
            // 03 §5.4 floor 7: a script is kept as core/html only with allow_html and when the acting user may
            // save it (unfiltered_html; kses would strip it otherwise, wp-includes/kses.php kses_init_filters).
            $this->report($id, 'script', true);
            $html = $this->dom->outerHtml($id);
            $node = self::node('core/html', ['content' => $html]);
            $node['html'] = $html;
            return [$node];
        }
        if (in_array($tag, self::DROP, true)) {
            $this->report($id, $tag === 'script' && $this->allowHtml ? 'script (needs the unfiltered_html capability)' : $tag, false);
            return [];
        }
        if ($tag === 'button' || ($tag === 'a' && $this->isButton($id))) {
            if ($tag === 'button' && $this->insideForm($id)) {
                return [];
            }
            return [$this->buttons([$id], (int) $this->dom->parent($id))];
        }
        if (array_key_exists($tag, self::UNCONVERTIBLE) && self::UNCONVERTIBLE[$tag] !== null) {
            return $this->unconvertible($id, (string) self::UNCONVERTIBLE[$tag]);
        }
        switch ($tag) {
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                return $this->heading($id, (int) $tag[1]);
            case 'p':
                return $this->paragraph($id);
            case 'ul':
            case 'ol':
            case 'menu':
                return [$this->listBlock($id)];
            case 'nav':
                $nav = $this->navigation($id);
                return $nav !== null ? [$nav] : $this->container($id, $ctx);
            case 'blockquote':
                return [$this->quote($id, null)];
            case 'img':
                $img = $this->image($id, null, null);
                return $img !== null ? [$img] : [];
            case 'picture':
                $img = $this->firstImg($id);
                return $img !== null ? array_values(array_filter([$this->image($img, null, null)])) : [];
            case 'figure':
                return $this->figure($id, $ctx);
            case 'table':
                return [$this->table($id, null)];
            case 'pre':
                return [$this->pre($id)];
            case 'hr':
                return [self::node('core/separator', [])];
            case 'br':
                return [];
            case 'details':
                return [$this->details($id)];
            case 'iframe':
                return $this->iframe($id);
            case 'video':
                return $this->video($id);
            case 'audio':
                $src = $this->mediaSrc($id);
                return $src !== null ? [self::node('core/audio', array_filter(['src' => $src, 'autoplay' => $this->dom->attr($id, 'autoplay') !== null ?: null, 'loop' => $this->dom->attr($id, 'loop') !== null ?: null]))] : [];
            case 'dl':
                return $this->definitionList($id);
        }
        return $this->container($id, $ctx);
    }

    // ------------------------------------------------------------------
    // Text blocks
    // ------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function heading(int $id, int $level): array
    {
        $content = $this->inline($this->dom->children($id));
        if (trim(strip_tags($content)) === '') { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
            return [];
        }
        $attrs = ['content' => $content, 'level' => $level];
        $attrs = $this->styled('core/heading', $attrs, $id);
        return [self::node('core/heading', $this->withTextAlign('core/heading', $attrs, $id))];
    }

    /** @return list<array<string,mixed>> */
    private function paragraph(int $id): array
    {
        $kids = $this->meaningful($id);
        if ($kids === []) {
            return [];
        }
        if ($this->hasBlockChild($id)) {
            return $this->children($id, ['top' => false]);
        }
        if (count(array_filter($kids, fn (int $c): bool => $this->isButton($c))) === count($kids)) {
            return [$this->buttons($kids, $id)];
        }
        if (count($kids) === 1 && in_array($this->dom->tag($kids[0]), ['img', 'picture'], true)) {
            return $this->block($kids[0], ['top' => false]);
        }
        $attrs = $this->styled('core/paragraph', ['content' => $this->inline($this->dom->children($id))], $id);
        return [self::paragraphNode($this->withTextAlign('core/paragraph', $attrs, $id))];
    }

    /** @return array<string,mixed> */
    private function listBlock(int $id): array
    {
        $attrs = [];
        if ($this->dom->tag($id) === 'ol') {
            $attrs['ordered'] = true;
            $start = $this->dom->attr($id, 'start');
            if (is_string($start) && is_numeric($start)) {
                $attrs['start'] = (int) $start;
            }
            if ($this->dom->attr($id, 'reversed') !== null) {
                $attrs['reversed'] = true;
            }
        }
        $items = [];
        foreach ($this->dom->elementChildren($id) as $li) {
            if ($this->dom->tag($li) !== 'li') {
                array_push($items, ...array_map(static fn (array $b): array => self::node('core/list-item', ['content' => self::plain($b)]), $this->block($li, ['top' => false])));
                continue;
            }
            $inline = [];
            $nested = [];
            foreach ($this->dom->children($li) as $c) {
                $t = $this->dom->tag($c);
                if ($t === 'ul' || $t === 'ol') {
                    $nested[] = $this->listBlock($c);
                } elseif ($this->isInline($c)) {
                    $inline[] = $c;
                } else {
                    // Block content inside an item: its text, joined by line breaks.
                    $inline[] = $c;
                }
            }
            $content = $this->inline($inline, true);
            $item = self::node('core/list-item', $this->styled('core/list-item', ['content' => $content], $li), $nested);
            $items[] = $item;
        }
        return self::node('core/list', $this->styled('core/list', $attrs, $id), $items);
    }

    /** A navigation from `nav` with a list of links, else null. */
    private function navigation(int $id): ?array
    {
        $lists = [];
        $other = false;
        foreach ($this->meaningful($id) as $c) {
            $t = $this->dom->tag($c);
            if ($t === 'ul' || $t === 'ol') {
                $lists[] = $c;
            } else {
                $other = true;
            }
        }
        if (count($lists) !== 1 || $other) {
            // nav > a, a, a (no list): links directly.
            $links = $this->meaningful($id);
            if ($links === [] || array_filter($links, fn (int $c): bool => $this->dom->tag($c) !== 'a') !== []) {
                return null;
            }
            return self::node('core/navigation', [], array_map(fn (int $a): array => $this->navLink($a), $links));
        }
        $links = [];
        foreach ($this->dom->elementChildren($lists[0]) as $li) {
            $as = array_values(array_filter($this->meaningful($li), fn (int $c): bool => $this->dom->tag($c) === 'a'));
            if (count($as) !== 1 || count($this->meaningful($li)) !== 1) {
                return null;
            }
            $links[] = $this->navLink($as[0]);
        }
        return $links === [] ? null : self::node('core/navigation', [], $links);
    }

    /** @return array<string,mixed> */
    private function navLink(int $a): array
    {
        $attrs = ['label' => trim(self::collapse($this->dom->textOf($a))), 'url' => (string) ($this->dom->attr($a, 'href') ?: '#'), 'kind' => 'custom', 'isTopLevelLink' => true];
        if ($this->dom->attr($a, 'target') === '_blank') {
            $attrs['opensInNewTab'] = true;
        }
        return self::node('core/navigation-link', $attrs);
    }

    /** @return array<string,mixed> */
    private function quote(int $id, ?string $caption): array
    {
        $citation = $caption;
        $kids = [];
        foreach ($this->dom->children($id) as $c) {
            $t = $this->dom->tag($c);
            if (($t === 'cite' || $t === 'footer') && $citation === null) {
                $citation = $this->inline($this->dom->children($c));
                continue;
            }
            $kids[] = $c;
        }
        $inner = $this->children($id, ['top' => false], $kids);
        if ($inner === []) {
            $inner = [self::node('core/paragraph', ['content' => ''])];
        }
        $attrs = [];
        if ($citation !== null && trim(strip_tags($citation)) !== '') { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
            $attrs['citation'] = $citation;
        }
        $attrs = $this->styled('core/quote', $attrs, $id);
        $align = $this->textAlign($id);
        if ($align !== null) {
            $attrs = TextAlign::apply('core/quote', $attrs, $align);
        }
        return self::node('core/quote', $attrs, $inner);
    }

    /** @return array<string,mixed> */
    private function pre(int $id): array
    {
        $kids = $this->dom->elementChildren($id);
        $isCode = count($kids) === 1 && $this->dom->tag($kids[0]) === 'code';
        $text = $this->dom->textOf($id);
        $text = (string) preg_replace('/^\n/', '', $text);
        $html = str_replace(['&', '<'], ['&amp;', '&lt;'], rtrim($text, "\n"));
        $name = $isCode ? 'core/code' : 'core/preformatted';
        return self::node($name, $this->styled($name, ['content' => self::rich($html, true)], $id));
    }

    /** @return array<string,mixed> */
    private function details(int $id): array
    {
        $summary = '';
        $kids = [];
        foreach ($this->dom->children($id) as $c) {
            if ($this->dom->tag($c) === 'summary' && $summary === '') {
                $summary = $this->inline($this->dom->children($c));
                continue;
            }
            $kids[] = $c;
        }
        $inner = $this->children($id, ['top' => false], $kids);
        return self::node('core/details', $this->styled('core/details', ['summary' => $summary] + ($this->dom->attr($id, 'open') !== null ? ['showContent' => true] : []), $id), $inner);
    }

    /** dt/dd pairs as paragraphs (term bold). @return list<array<string,mixed>> */
    private function definitionList(int $id): array
    {
        $out = [];
        foreach ($this->dom->elementChildren($id) as $c) {
            $content = $this->inline($this->dom->children($c));
            if (trim(strip_tags($content)) === '') { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
                continue;
            }
            $out[] = self::node('core/paragraph', ['content' => $this->dom->tag($c) === 'dt' ? self::rich('<strong>' . $content . '</strong>') : $content]);
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private function table(int $id, ?string $caption): array
    {
        $sections = ['head' => [], 'body' => [], 'foot' => []];
        $rows = function (int $parent, string $section) use (&$rows, &$sections, &$caption): void {
            foreach ($this->dom->elementChildren($parent) as $c) {
                $t = $this->dom->tag($c);
                if ($t === 'thead') {
                    $rows($c, 'head');
                } elseif ($t === 'tbody') {
                    $rows($c, 'body');
                } elseif ($t === 'tfoot') {
                    $rows($c, 'foot');
                } elseif ($t === 'caption') {
                    $caption ??= $this->inline($this->dom->children($c));
                } elseif ($t === 'tr') {
                    $cells = [];
                    foreach ($this->dom->elementChildren($c) as $cell) {
                        $ct = $this->dom->tag($cell);
                        if ($ct !== 'td' && $ct !== 'th') {
                            continue;
                        }
                        $row = ['content' => $this->inline($this->dom->children($cell), true), 'tag' => $ct];
                        foreach (['colspan', 'rowspan'] as $span) {
                            $v = $this->dom->attr($cell, $span);
                            if (is_string($v) && ctype_digit($v) && (int) $v > 1) {
                                $row[$span] = $v;
                            }
                        }
                        $cells[] = $row;
                    }
                    $sections[$section][] = ['cells' => $cells];
                }
            }
        };
        $rows($id, 'body');
        $attrs = ['hasFixedLayout' => false];
        foreach ($sections as $k => $v) {
            if ($v !== []) {
                $attrs[$k] = $v;
            }
        }
        if ($caption !== null && trim(strip_tags($caption)) !== '') { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
            $attrs['caption'] = $caption;
        }
        return self::node('core/table', $this->styled('core/table', $attrs, $id));
    }

    // ------------------------------------------------------------------
    // Media
    // ------------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function figure(int $id, array $ctx): array
    {
        $caption = null;
        $kids = [];
        foreach ($this->meaningful($id) as $c) {
            if ($this->dom->tag($c) === 'figcaption') {
                $caption = $this->inline($this->dom->children($c));
                continue;
            }
            $kids[] = $c;
        }
        if (count($kids) === 1) {
            $k = $kids[0];
            $t = $this->dom->tag($k);
            if ($t === 'blockquote') {
                return [$this->quote($k, $caption)];
            }
            if ($t === 'table') {
                return [$this->table($k, $caption)];
            }
            $img = $t === 'img' ? $k : (in_array($t, ['picture', 'a'], true) ? $this->firstImg($k) : null);
            if ($img !== null) {
                $href = $t === 'a' ? $this->dom->attr($k, 'href') : null;
                $node = $this->image($img, $caption, is_string($href) ? $href : null, $id);
                return $node !== null ? [$node] : [];
            }
            if ($t === 'video') {
                return $this->video($k, $caption);
            }
            if ($t === 'iframe') {
                return $this->iframe($k, $caption);
            }
        }
        return $this->container($id, $ctx);
    }

    /** First img in a subtree. */
    private function firstImg(int $id): ?int
    {
        foreach ($this->dom->children($id) as $c) {
            if ($this->dom->tag($c) === 'img') {
                return $c;
            }
            $f = $this->firstImg($c);
            if ($f !== null) {
                return $f;
            }
        }
        return null;
    }

    private function imgSrc(int $img): ?string
    {
        foreach (['src', 'data-src', 'data-lazy-src'] as $a) {
            $v = $this->dom->attr($img, $a);
            if (is_string($v) && trim($v) !== '' && !str_starts_with(trim($v), 'data:image/gif')) {
                return trim($v);
            }
        }
        $srcset = $this->dom->attr($img, 'srcset');
        if (is_string($srcset) && trim($srcset) !== '') {
            return trim(explode(' ', trim(explode(',', $srcset)[0]))[0]);
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function image(int $img, ?string $caption, ?string $href, ?int $styleFrom = null): ?array
    {
        $src = $this->imgSrc($img);
        if ($src === null) {
            return null;
        }
        $attrs = ['url' => $src, 'alt' => (string) ($this->dom->attr($img, 'alt') === true ? '' : ($this->dom->attr($img, 'alt') ?? ''))];
        if ($caption !== null && trim(strip_tags($caption)) !== '') { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
            $attrs['caption'] = $caption;
        }
        $parent = $this->dom->parent($img);
        if ($href === null && $parent !== null && $this->dom->tag($parent) === 'a' && is_string($this->dom->attr($parent, 'href'))) {
            $href = (string) $this->dom->attr($parent, 'href');
        }
        if ($href !== null && $href !== '') {
            $attrs['href'] = $href;
            $attrs['linkDestination'] = 'custom';
        }
        $d = $this->css->computed($img);
        if (isset($d['aspect-ratio']) && preg_match('~^\s*([0-9.]+)\s*(?:/\s*([0-9.]+))?\s*$~', $d['aspect-ratio'], $ar) === 1) {
            // image/block.json aspectRatio + scale (6.3+).
            $attrs['aspectRatio'] = isset($ar[2]) ? $ar[1] . '/' . $ar[2] : $ar[1];
            if (in_array(strtolower($d['object-fit'] ?? ''), ['cover', 'contain'], true)) {
                $attrs['scale'] = strtolower($d['object-fit']);
            }
        }
        unset($d['aspect-ratio']);
        foreach (['width', 'height'] as $dim) {
            // A fixed CSS size (an avatar, a logo) is the image's size; % and auto are the layout's.
            if (isset($d[$dim]) && preg_match('/^[0-9.]+px$/', trim($d[$dim])) === 1) {
                $attrs[$dim] = trim($d[$dim]);
            }
        }
        $attrs = $this->styled('core/image', $attrs, $img, array_diff_key($d, ['width' => 1, 'height' => 1]));
        if ($styleFrom !== null) {
            $attrs = $this->styled('core/image', $attrs, $styleFrom);
        }
        return self::node('core/image', $attrs);
    }

    private function mediaSrc(int $id): ?string
    {
        $src = $this->dom->attr($id, 'src');
        if (is_string($src) && trim($src) !== '') {
            return trim($src);
        }
        foreach ($this->dom->elementChildren($id) as $c) {
            if ($this->dom->tag($c) === 'source' && is_string($this->dom->attr($c, 'src'))) {
                return trim((string) $this->dom->attr($c, 'src'));
            }
        }
        return null;
    }

    /** @return list<array<string,mixed>> */
    private function video(int $id, ?string $caption = null): array
    {
        $src = $this->mediaSrc($id);
        if ($src === null) {
            return $this->unconvertible($id, 'video without a source');
        }
        $attrs = ['src' => $src];
        foreach (['autoplay', 'loop', 'muted'] as $flag) {
            if ($this->dom->attr($id, $flag) !== null) {
                $attrs[$flag] = true;
            }
        }
        if ($this->dom->attr($id, 'playsinline') !== null) {
            $attrs['playsInline'] = true;
        }
        if ($this->dom->attr($id, 'controls') === null) {
            $attrs['controls'] = false;
        }
        $poster = $this->dom->attr($id, 'poster');
        if (is_string($poster) && $poster !== '') {
            $attrs['poster'] = $poster;
        }
        if ($caption !== null && trim(strip_tags($caption)) !== '') { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
            $attrs['caption'] = $caption;
        }
        return [self::node('core/video', $attrs)];
    }

    /** @return list<array<string,mixed>> */
    private function iframe(int $id, ?string $caption = null): array
    {
        $src = (string) ($this->dom->attr($id, 'src') ?? '');
        foreach (self::EMBEDS as $re => [$provider, $format, $type]) {
            if (preg_match($re, $src, $m) === 1) {
                $attrs = ['url' => sprintf($format, $m[1]), 'type' => $type, 'providerNameSlug' => $provider, 'responsive' => true];
                if ($type === 'video') {
                    $attrs['className'] = 'wp-embed-aspect-16-9 wp-has-aspect-ratio';
                }
                if ($caption !== null && trim(strip_tags($caption)) !== '') { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
                    $attrs['caption'] = $caption;
                }
                return [self::node('core/embed', $attrs)];
            }
        }
        return $this->unconvertible($id, 'iframe');
    }

    // ------------------------------------------------------------------
    // Buttons
    // ------------------------------------------------------------------

    /** A link or button styled as a button. */
    private function isButton(int $id): bool
    {
        $tag = $this->dom->tag($id);
        if ($tag !== 'a' && $tag !== 'button') {
            return false;
        }
        if ($tag === 'button' && $this->insideForm($id)) {
            return false;
        }
        if ($this->hasBlockDescendant($id) || trim($this->dom->textOf($id)) === '') {
            return false;
        }
        if ($tag === 'button' || $this->dom->attr($id, 'role') === 'button') {
            return true;
        }
        foreach ($this->dom->classes($id) as $c) {
            if (preg_match('/(^|[-_])(btn|button|cta)([-_]|$)/i', $c) === 1) {
                return true;
            }
        }
        $d = $this->css->computed($id);
        $bg = $d['background-color'] ?? null;
        if (($bg !== null && !CssMapper::isNone($bg)) || (isset($d['background-image']) && stripos($d['background-image'], 'gradient') !== false)) {
            return true;
        }
        $padded = false;
        foreach (['padding-top', 'padding-left'] as $p) {
            if (isset($d[$p]) && !CssMapper::isZero($d[$p])) {
                $padded = true;
            }
        }
        $bordered = isset($d['border-top-style']) && strtolower($d['border-top-style']) !== 'none';
        $rounded = isset($d['border-top-left-radius']) && !CssMapper::isZero($d['border-top-left-radius']);
        return $padded && ($bordered || $rounded || in_array(strtolower($d['display'] ?? ''), ['inline-block', 'inline-flex', 'block'], true));
    }

    private function insideForm(int $id): bool
    {
        for ($p = $this->dom->parent($id); $p !== null; $p = $this->dom->parent($p)) {
            if ($this->dom->tag($p) === 'form') {
                return true;
            }
        }
        return false;
    }

    /**
     * core/buttons for button-like elements; justification from the container's text-align or
     * justify-content, gap from its gap.
     *
     * @param list<int> $ids
     * @return array<string,mixed>
     */
    private function buttons(array $ids, int $container): array
    {
        $inner = [];
        foreach ($ids as $id) {
            if ($this->dom->tag($id) === '#text') {
                continue;
            }
            $attrs = ['text' => $this->inline($this->dom->children($id))];
            $href = $this->dom->attr($id, 'href');
            if ($this->dom->tag($id) === 'a' && is_string($href) && $href !== '') {
                $attrs['url'] = $href;
                if ($this->dom->attr($id, 'target') === '_blank') {
                    $attrs['linkTarget'] = '_blank';
                    $attrs['rel'] = is_string($this->dom->attr($id, 'rel')) ? (string) $this->dom->attr($id, 'rel') : 'noreferrer noopener';
                }
            } elseif ($this->dom->tag($id) === 'button') {
                $attrs['tagName'] = 'button';
            }
            $d = $this->css->computed($id);
            $bg = $d['background-color'] ?? null;
            $outline = ($bg === null || CssMapper::isNone($bg)) && isset($d['border-top-style']) && strtolower($d['border-top-style']) !== 'none';
            $attrs = $this->styled('core/button', $attrs, $id);
            if ($outline) {
                $attrs['className'] = 'is-style-outline';
            }
            $inner[] = self::node('core/button', $attrs);
        }
        $attrs = [];
        $d = $this->css->computed($container);
        $justify = null;
        $display = strtolower($d['display'] ?? '');
        // The container's own justification counts only when the buttons are all it holds.
        $only = $container !== HtmlDom::ROOT && count(array_filter($this->meaningful($container), fn (int $c): bool => !$this->isButton($c))) === 0;
        if ($only && in_array($display, ['flex', 'inline-flex'], true)) {
            $justify = self::justify($d['justify-content'] ?? null);
        }
        $justify ??= match ($this->textAlign($container)) {
            'center' => 'center',
            'right' => 'right',
            default => null,
        };
        if ($justify !== null) {
            $attrs['layout'] = ['type' => 'flex', 'justifyContent' => $justify];
        }
        if ($only && isset($d['column-gap']) && in_array($display, ['flex', 'inline-flex', 'grid'], true)) {
            $gap = CssMapper::mapWith(['column-gap' => $d['column-gap']], $this->tokenRows, $this->snap)['attrs']['style']['spacing']['blockGap'] ?? null;
            if ($gap !== null) {
                $attrs['style']['spacing']['blockGap'] = is_array($gap) ? ($gap['left'] ?? reset($gap)) : $gap;
            }
        }
        return self::node('core/buttons', $attrs, $inner);
    }

    private static function justify(?string $v): ?string
    {
        return match (strtolower(trim((string) $v))) {
            'center' => 'center',
            'flex-end', 'end', 'right' => 'right',
            'space-between', 'space-around', 'space-evenly' => 'space-between',
            'flex-start', 'start', 'left' => 'left',
            default => null,
        };
    }

    private static function vertical(?string $v): ?string
    {
        return match (strtolower(trim((string) $v))) {
            'center' => 'center',
            'flex-start', 'start' => 'top',
            'flex-end', 'end' => 'bottom',
            'stretch' => 'stretch',
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Containers
    // ------------------------------------------------------------------

    /**
     * @param array<string,mixed> $ctx
     * @return list<array<string,mixed>>
     */
    private function container(int $id, array $ctx): array
    {
        $d = $this->css->computed($id);
        $kids = $this->meaningful($id);
        if ($kids === []) {
            $height = $d['height'] ?? $d['min-height'] ?? null;
            if ($height !== null && CssMapper::sizePx($height) !== null && CssMapper::sizePx($height) > 0) {
                return [self::node('core/spacer', ['height' => $height])];
            }
            return [];
        }
        if (!$this->hasBlockChild($id)) {
            if (count(array_filter($kids, fn (int $c): bool => $this->isButton($c))) === count($kids)) {
                return [$this->buttons($kids, $id)];
            }
            if ($this->dom->tag($id) === 'a' || !in_array($this->dom->tag($id), self::GROUP_TAGS, true) || !$this->isVisual($d)) {
                $content = $this->inline($this->dom->children($id));
                if (trim(strip_tags($content)) === '' && !str_contains($content, '<img')) { // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- plain text/emptiness test; wp_strip_all_tags() would also drop script/style text and trim, changing conversion results.
                    return $this->run($kids, $id);
                }
                $attrs = $this->styled('core/paragraph', ['content' => $content], $id);
                return [self::paragraphNode($this->withTextAlign('core/paragraph', $attrs, $id))];
            }
        }
        $cover = $this->cover($id, $d, $ctx);
        if ($cover !== null) {
            return [$cover];
        }
        $display = strtolower($d['display'] ?? '');
        if ($display === 'grid' || $display === 'inline-grid') {
            return $this->grid($id, $d, $ctx);
        }
        if ($display === 'flex' || $display === 'inline-flex') {
            return $this->flex($id, $d, $ctx);
        }
        return $this->group($id, $d, $ctx);
    }

    /** @param array<string,string> $d */
    private function isVisual(array $d): bool
    {
        foreach (self::VISUAL as $p) {
            if (isset($d[$p]) && !CssMapper::isNone($d[$p])) {
                return true;
            }
        }
        foreach ($d as $p => $v) {
            if ((str_starts_with($p, 'padding-') || str_starts_with($p, 'border-')) && !CssMapper::isZero($v) && !CssMapper::isNone($v) && !str_ends_with($p, '-color')) {
                return true;
            }
        }
        return false;
    }

    /**
     * An inner wrapper that only centres and pads ("container"): its max-width, padding and children.
     *
     * @return array{0:?string,1:array<string,string>,2:int}|null [contentSize, padding longhands, wrapper id]
     */
    private function wrapperOf(int $id): ?array
    {
        $kids = $this->meaningful($id);
        if (count($kids) !== 1 || $this->dom->tag($kids[0]) === '#text' || !in_array($this->dom->tag($kids[0]), ['div', 'section', 'main', 'article'], true)) {
            return null;
        }
        $w = $kids[0];
        $d = $this->css->computed($w);
        $allowed = ['max-width', 'width', 'margin-left', 'margin-right', 'margin-top', 'margin-bottom', 'padding-left', 'padding-right', 'padding-top', 'padding-bottom', 'box-sizing', 'position', 'z-index', 'text-align'];
        if (array_diff(array_keys($d), $allowed) !== [] || $this->dom->attr($w, 'id') !== null) {
            return null;
        }
        $size = isset($d['max-width']) && !CssMapper::isNone($d['max-width']) ? trim($d['max-width']) : null;
        $pad = array_intersect_key($d, array_flip(['padding-left', 'padding-right', 'padding-top', 'padding-bottom']));
        return [$size, $pad, $w];
    }

    /** Whether a constrained layout applies: max-width with auto side margins. */
    private static function centred(array $d): bool
    {
        return isset($d['max-width']) && !CssMapper::isNone($d['max-width']) && strtolower(trim($d['margin-left'] ?? '')) === 'auto' && strtolower(trim($d['margin-right'] ?? '')) === 'auto';
    }

    /** @return array<string,string> constrained layout, without the theme's own content size */
    private function constrained(?string $size): array
    {
        $layout = ['type' => 'constrained'];
        $theme = (array) ($this->tokenRows['layout'] ?? []);
        if ($size !== null && $size !== ($theme['contentSize'] ?? null)) {
            $layout['contentSize'] = $size;
            if (($theme['wideSize'] ?? null) === $size) {
                $layout['contentSize'] = $size;
            }
        }
        return $layout;
    }

    /**
     * @param array<string,string> $d
     * @param array<string,mixed> $ctx
     * @param array<string,mixed>|null $layout
     * @param list<array<string,mixed>>|null $inner
     * @return list<array<string,mixed>>
     */
    private function group(int $id, array $d, array $ctx, ?array $layout = null, ?array $inner = null): array
    {
        $tag = $this->dom->tag($id);
        $semantic = in_array($tag, self::GROUP_TAGS, true);
        $visual = $this->isVisual($d);
        $centred = self::centred($d);
        $wrapper = $layout === null && $inner === null ? $this->wrapperOf($id) : null;

        if ($layout === null && $centred) {
            $layout = $this->constrained(trim($d['max-width']));
        }
        if ($wrapper !== null && ($visual || $semantic || $ctx['top'])) {
            [$size, $pad, $w] = $wrapper;
            $layout = $this->constrained($size);
            foreach ($pad as $p => $v) {
                $d[$p] ??= $v;
            }
            $inner = $this->children($w, ['top' => false]);
        } elseif ($layout === null && $inner === null && ($visual || $semantic || $ctx['top'])) {
            // A single centred child (a grid or flex "container"): this group constrains it to its max-width.
            $kids = $this->meaningful($id);
            if (count($kids) === 1 && $this->dom->tag($kids[0]) !== '#text') {
                $cd = $this->css->computed($kids[0]);
                if (self::centred($cd)) {
                    $layout = $this->constrained(trim($cd['max-width']));
                }
            }
        }
        $anchor = $this->dom->attr($id, 'id');
        $sticky = strtolower($d['position'] ?? '') === 'sticky';
        if (!$visual && !$semantic && $layout === null && !is_string($anchor) && !$sticky) {
            // An unstyled wrapper: its children take its place.
            return $inner ?? $this->children($id, $ctx);
        }
        $inner ??= $this->children($id, ['top' => false]);
        if ($inner === []) {
            return [];
        }
        $attrs = [];
        if ($semantic) {
            $attrs['tagName'] = $tag;
        }
        if ($ctx['top'] && ($visual || $semantic || $layout !== null)) {
            $attrs['align'] = 'full';
            // A full-width section keeps its content at the theme's content width (as the editor's own
            // section patterns do), unless it only holds a full-bleed media element.
            if ($layout === null && !$this->fullBleed($id)) {
                $layout = ['type' => 'constrained'];
            }
        }
        if ($layout !== null) {
            $attrs['layout'] = $layout;
        }
        $attrs = $this->styled('core/group', $attrs, $id, $d);
        if ($sticky) {
            $attrs['style']['position'] = ['type' => 'sticky', 'top' => trim($d['top'] ?? '0px') ?: '0px'];
        }
        return [self::node('core/group', $attrs, $inner)];
    }

    /** A section whose only content is one image, picture, video or iframe (a banner): no constrained layout. */
    private function fullBleed(int $id): bool
    {
        $kids = $this->meaningful($id);
        if (count($kids) !== 1) {
            return false;
        }
        $tag = $this->dom->tag($kids[0]);
        if ($tag === 'figure') {
            $inner = $this->dom->elementChildren($kids[0]);
            $tag = count($inner) >= 1 ? $this->dom->tag($inner[0]) : $tag;
        }
        return in_array($tag, ['img', 'picture', 'video', 'iframe'], true);
    }

    /**
     * Grid containers: images only → gallery; minmax → grid minimumColumnWidth; equal tracks → grid
     * columnCount; unequal fr tracks matching the items → columns with widths; image + text → media-text.
     *
     * @param array<string,string> $d
     * @param array<string,mixed> $ctx
     * @return list<array<string,mixed>>
     */
    private function grid(int $id, array $d, array $ctx): array
    {
        $items = $this->meaningful($id);
        $template = trim($d['grid-template-columns'] ?? '');
        $tracks = self::tracks($template);

        if (count($items) >= 2 && $this->allImages($items)) {
            return [$this->gallery($id, $items, $d, $tracks, $ctx)];
        }
        if (count($items) === 2 && $tracks !== null && count($tracks['sizes']) === 2) {
            $mt = $this->mediaText($id, $d, $items, $tracks['sizes']);
            if ($mt !== null) {
                return [$mt];
            }
        }
        if ($tracks !== null && $tracks['min'] === null && !$tracks['equal'] && count($tracks['sizes']) === count($items) && count($items) <= 6) {
            return [$this->columns($id, $d, $items, self::frWidths($tracks['sizes']), $ctx)];
        }
        $layout = ['type' => 'grid'];
        if ($tracks !== null && $tracks['min'] !== null) {
            $layout['minimumColumnWidth'] = $tracks['min'];
        } elseif ($tracks !== null) {
            $layout['columnCount'] = count($tracks['sizes']);
        }
        $inner = [];
        foreach ($items as $item) {
            $blocks = $this->dom->tag($item) === '#text' ? $this->run([$item], $id) : $this->block($item, ['top' => false]);
            $span = $this->dom->tag($item) === '#text' ? null : $this->css->computed($item)['grid-column'] ?? null;
            if ($span !== null && preg_match('/span\s+(\d+)/', $span, $m) === 1 && count($blocks) === 1) {
                $blocks[0]['attrs']['style']['layout']['columnSpan'] = (int) $m[1];
            }
            if (count($blocks) > 1) {
                // One grid cell keeps its blocks together.
                $blocks = [self::node('core/group', [], $blocks)];
            }
            array_push($inner, ...$blocks);
        }
        return $this->group($id, $d, $ctx, $layout, self::mergeButtons($inner));
    }

    /**
     * Blocks of a flex row's items: an element item that gives several blocks stays one item (a group).
     *
     * @return list<array<string,mixed>>
     */
    private function items(int $id): array
    {
        $out = [];
        $run = [];
        foreach ($this->dom->children($id) as $c) {
            if ($this->isInline($c)) {
                $run[] = $c;
                continue;
            }
            array_push($out, ...$this->run($run, $id));
            $run = [];
            $blocks = $this->block($c, ['top' => false]);
            if (count($blocks) > 1) {
                $blocks = [self::node('core/group', [], $blocks)];
            }
            array_push($out, ...$blocks);
        }
        array_push($out, ...$this->run($run, $id));
        return self::mergeButtons($out);
    }

    /**
     * Track list of grid-template-columns: sizes, whether equal, and the minmax() minimum of auto-fit/fill.
     *
     * @return array{sizes:list<string>,equal:bool,min:?string}|null
     */
    public static function tracks(string $template): ?array
    {
        $template = trim($template);
        if ($template === '' || CssMapper::isNone($template)) {
            return null;
        }
        if (preg_match('/^repeat\(\s*(auto-fit|auto-fill)\s*,\s*minmax\(\s*(.+?)\s*,\s*[^,]+\)\s*\)$/i', $template, $m) === 1) {
            $min = $m[2];
            if (preg_match('/^min\(\s*[^,]+,\s*([^)]+)\)$/i', $min, $mm) === 1) {
                $min = trim($mm[1]);
            }
            return ['sizes' => [], 'equal' => true, 'min' => $min];
        }
        $sizes = [];
        foreach (CssCascade::splitTop($template, ' ') as $t) {
            if (preg_match('/^repeat\(\s*(\d+)\s*,\s*(.+)\)$/i', $t, $m) === 1) {
                for ($i = 0; $i < (int) $m[1]; $i++) {
                    array_push($sizes, ...CssCascade::splitTop($m[2], ' '));
                }
                continue;
            }
            $sizes[] = $t;
        }
        if ($sizes === []) {
            return null;
        }
        $norm = array_map(static fn (string $s): string => preg_match('/^minmax\(\s*0\s*,\s*(.+)\)$/', $s, $mm) === 1 ? trim($mm[1]) : $s, $sizes);
        return ['sizes' => $norm, 'equal' => count(array_unique($norm)) === 1, 'min' => null];
    }

    /** @param list<string> $sizes @return list<?string> percentage widths of fr tracks (null when not fr) */
    private static function frWidths(array $sizes): array
    {
        $fr = [];
        foreach ($sizes as $s) {
            if (preg_match('/^([0-9.]+)fr$/', $s, $m) !== 1) {
                return array_fill(0, count($sizes), null);
            }
            $fr[] = (float) $m[1];
        }
        $sum = array_sum($fr);
        return array_map(static fn (float $f): string => self::pct($f / $sum * 100), $fr);
    }

    private static function pct(float $v): string
    {
        $s = rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        return $s . '%';
    }

    /** @param list<int> $items */
    private function allImages(array $items): bool
    {
        foreach ($items as $i) {
            if ($this->imageOnly($i) === null) {
                return false;
            }
        }
        return true;
    }

    /** The img of an item that is only an image (img, picture, a > img, figure > img [+ caption], div > img). */
    private function imageOnly(int $id): ?int
    {
        $tag = $this->dom->tag($id);
        if ($tag === 'img') {
            return $id;
        }
        if (!in_array($tag, ['picture', 'a', 'figure', 'div', 'span'], true)) {
            return null;
        }
        $kids = array_values(array_filter($this->meaningful($id), fn (int $c): bool => $this->dom->tag($c) !== 'figcaption' && $this->dom->tag($c) !== 'source'));
        if (count($kids) !== 1 || $this->dom->tag($kids[0]) === '#text') {
            return null;
        }
        return $this->imageOnly($kids[0]);
    }

    /**
     * @param list<int> $items
     * @param array{sizes:list<string>,equal:bool,min:?string}|null $tracks
     * @return array<string,mixed>
     */
    private function gallery(int $id, array $items, array $d, ?array $tracks, array $ctx): array
    {
        $images = [];
        foreach ($items as $i) {
            $img = (int) $this->imageOnly($i);
            $caption = null;
            foreach ($this->dom->elementChildren($i) as $c) {
                if ($this->dom->tag($c) === 'figcaption') {
                    $caption = $this->inline($this->dom->children($c));
                }
            }
            $node = $this->image($img, $caption, null);
            if ($node !== null) {
                $images[] = $node;
            }
        }
        $columns = $tracks !== null && $tracks['sizes'] !== [] ? count($tracks['sizes']) : null;
        if ($columns === null && $tracks !== null && $tracks['min'] !== null) {
            $px = CssMapper::sizePx($tracks['min']);
            $columns = $px !== null && $px > 0 ? max(1, min(8, (int) floor(1200 / $px))) : 3;
        }
        $attrs = ['linkTo' => 'none'];
        if ($columns !== null) {
            $attrs['columns'] = min(8, $columns);
        }
        $attrs = $this->styled('core/gallery', $attrs, $id, $d);
        if ($ctx['top']) {
            $attrs['align'] = 'wide';
        }
        return self::node('core/gallery', $attrs, $images);
    }

    /**
     * @param array<string,string> $d
     * @param array<string,mixed> $ctx
     * @return list<array<string,mixed>>
     */
    private function flex(int $id, array $d, array $ctx): array
    {
        $direction = strtolower($d['flex-direction'] ?? 'row');
        $items = $this->meaningful($id);
        if (str_starts_with($direction, 'column')) {
            $layout = ['type' => 'flex', 'orientation' => 'vertical'];
            $j = self::justify($d['align-items'] ?? null);
            if ($j !== null && $j !== 'space-between') {
                $layout['justifyContent'] = $j;
            } elseif (strtolower($d['align-items'] ?? '') === 'stretch') {
                $layout['justifyContent'] = 'stretch';
            }
            return $this->group($id, $d, $ctx, $layout);
        }
        $elements = array_values(array_filter($items, fn (int $c): bool => $this->dom->tag($c) !== '#text'));
        if (count($items) === 2 && count($elements) === 2) {
            $mt = $this->mediaText($id, $d, $elements, null);
            if ($mt !== null) {
                return [$mt];
            }
        }
        $boxes = count(array_filter($elements, fn (int $c): bool => $this->isBox($c)));
        $wrap = strtolower($d['flex-wrap'] ?? 'nowrap');
        if (count($items) === count($elements) && count($elements) >= 2 && count($elements) <= 6 && $boxes >= 2) {
            return [$this->columns($id, $d, $elements, $this->flexWidths($elements), $ctx)];
        }
        $layout = ['type' => 'flex', 'flexWrap' => $wrap === 'wrap' || $wrap === 'wrap-reverse' ? 'wrap' : 'nowrap'];
        $j = self::justify($d['justify-content'] ?? null);
        if ($j !== null) {
            $layout['justifyContent'] = $j;
        }
        $v = self::vertical($d['align-items'] ?? null);
        if ($v !== null && $v !== 'stretch') {
            $layout['verticalAlignment'] = $v;
        }
        return $this->group($id, $d, $ctx, $layout, $this->items($id));
    }

    /** An item with block content of its own: at least two block children, or a styled one with any. */
    private function isBox(int $id): bool
    {
        if ($this->isInline($id) || $this->imageOnly($id) !== null) {
            return false;
        }
        $blocks = count(array_filter($this->meaningful($id), fn (int $c): bool => !$this->isInline($c)));
        return $blocks >= 2 || ($blocks >= 1 && $this->isVisual($this->css->computed($id)));
    }

    /** @param list<int> $items @return list<?string> column widths from flex-basis / width / flex-grow */
    private function flexWidths(array $items): array
    {
        $out = [];
        $grow = [];
        foreach ($items as $i) {
            $d = $this->css->computed($i);
            $w = null;
            foreach (['flex-basis', 'width'] as $p) {
                if (isset($d[$p]) && preg_match('/^([0-9.]+)%$/', trim($d[$p]), $m) === 1 && (float) $m[1] > 0) {
                    $w = self::pct((float) $m[1]);
                    break;
                }
            }
            $out[] = $w;
            $grow[] = isset($d['flex-grow']) && is_numeric($d['flex-grow']) ? (float) $d['flex-grow'] : null;
        }
        $fixed = array_filter($out, static fn (?string $w): bool => $w !== null);
        if ($fixed !== [] && count($fixed) < count($out)) {
            // The items without a percentage share what is left.
            $left = max(0.0, 100 - array_sum(array_map('floatval', $fixed)));
            $share = self::pct($left / (count($out) - count($fixed)));
            return array_map(static fn (?string $w): string => $w ?? $share, $out);
        }
        if ($fixed === [] && !in_array(null, $grow, true) && count(array_unique($grow)) > 1 && array_sum($grow) > 0) {
            $sum = array_sum($grow);
            return array_map(static fn (float $g): string => self::pct($g / $sum * 100), $grow);
        }
        if (count(array_unique(array_map('strval', $out))) === 1) {
            return array_fill(0, count($items), null);
        }
        return $out;
    }

    /**
     * @param list<int> $items
     * @param list<?string> $widths
     * @return array<string,mixed>
     */
    private function columns(int $id, array $d, array $items, array $widths, array $ctx): array
    {
        $cols = [];
        foreach ($items as $k => $item) {
            $cd = $this->css->computed($item);
            $attrs = [];
            if (($widths[$k] ?? null) !== null && count(array_unique(array_map('strval', $widths))) > 1) {
                $attrs['width'] = $widths[$k];
            }
            $display = strtolower($cd['display'] ?? '');
            $special = $this->cover($item, $cd, ['top' => false]) !== null || in_array($display, ['grid', 'inline-grid'], true) || ($display === 'flex' && !str_starts_with(strtolower($cd['flex-direction'] ?? 'row'), 'column'));
            if ($this->isBox($item) && !$special && !in_array($this->dom->tag($item), ['ul', 'ol', 'table', 'blockquote', 'figure', 'nav'], true)) {
                $inner = $this->children($item, ['top' => false]);
                $attrs = $this->styled('core/column', $attrs, $item, $cd);
                $anchor = $this->dom->attr($item, 'id');
                if (is_string($anchor) && $anchor !== '') {
                    $attrs['anchor'] = $anchor;
                }
            } else {
                $inner = $this->dom->tag($item) === '#text' ? $this->run([$item], $id) : $this->block($item, ['top' => false]);
            }
            $cols[] = self::node('core/column', $attrs, $inner);
        }
        $attrs = [];
        $v = self::vertical($d['align-items'] ?? null);
        if ($v !== null && $v !== 'stretch') {
            $attrs['verticalAlignment'] = $v;
        }
        $attrs = $this->styled('core/columns', $attrs, $id, $d);
        if (isset($attrs['style']['spacing']['blockGap']) && is_string($attrs['style']['spacing']['blockGap'])) {
            $g = $attrs['style']['spacing']['blockGap'];
            $attrs['style']['spacing']['blockGap'] = ['top' => $g, 'left' => $g];
        }
        if ($ctx['top'] && ($this->isVisual($d) || in_array($this->dom->tag($id), self::GROUP_TAGS, true))) {
            return $this->fullWidthSection($id, $attrs, $cols);
        }
        return self::node('core/columns', $attrs, $cols);
    }

    /**
     * A top-level section laid out as columns: a full-width core/group (constrained, so the theme's root padding
     * applies: has-global-padding) holding the columns at the wide size. The section's box (colours,
     * background, padding, border, anchor) goes to the group; the columns keep their gap and alignment.
     *
     * @param array<string,mixed> $attrs the columns' attributes
     * @param list<array<string,mixed>> $cols
     * @return array<string,mixed>
     */
    private function fullWidthSection(int $id, array $attrs, array $cols): array
    {
        $group = [];
        $tag = $this->dom->tag($id);
        if (in_array($tag, self::GROUP_TAGS, true)) {
            $group['tagName'] = $tag;
        }
        $group['align'] = 'full';
        $group['layout'] = ['type' => 'constrained'];
        foreach (['backgroundColor', 'textColor', 'gradient', 'borderColor', 'anchor', 'className'] as $k) {
            if (array_key_exists($k, $attrs)) {
                $group[$k] = $attrs[$k];
                unset($attrs[$k]);
            }
        }
        $style = is_array($attrs['style'] ?? null) ? $attrs['style'] : [];
        foreach (['color', 'background', 'border', 'dimensions', 'shadow', 'css'] as $k) {
            if (isset($style[$k])) {
                $group['style'][$k] = $style[$k];
                unset($style[$k]);
            }
        }
        if (isset($style['spacing']['padding'])) {
            $group['style']['spacing']['padding'] = $style['spacing']['padding'];
            unset($style['spacing']['padding']);
            if ($style['spacing'] === []) {
                unset($style['spacing']);
            }
        }
        if ($style !== []) {
            $attrs['style'] = $style;
        } else {
            unset($attrs['style']);
        }
        $attrs['align'] = 'wide';
        return self::node('core/group', $group, [self::node('core/columns', $attrs, $cols)]);
    }

    /**
     * core/media-text for an image beside text (the image not an avatar: wider than 120px when sized).
     *
     * @param list<int> $items exactly two elements
     * @param list<string>|null $tracks grid track sizes
     * @return array<string,mixed>|null
     */
    private function mediaText(int $id, array $d, array $items, ?array $tracks): ?array
    {
        $imgAt = null;
        foreach ($items as $k => $i) {
            if ($this->imageOnly($i) !== null) {
                $imgAt = $imgAt === null ? $k : -1;
            }
        }
        if ($imgAt === null || $imgAt === -1) {
            return null;
        }
        $mediaItem = $items[$imgAt];
        $textItem = $items[1 - $imgAt];
        if (trim($this->dom->textOf($textItem)) === '') {
            return null;
        }
        $img = (int) $this->imageOnly($mediaItem);
        foreach ([$img, $mediaItem] as $n) {
            $nd = $this->css->computed($n);
            foreach (['width', 'max-width', 'height'] as $p) {
                $px = isset($nd[$p]) ? CssMapper::sizePx($nd[$p]) : null;
                if ($px !== null && $px <= 120) {
                    return null;
                }
            }
            $w = $this->dom->attr($n, 'width');
            if (is_string($w) && ctype_digit($w) && (int) $w <= 120) {
                return null;
            }
        }
        $src = $this->imgSrc($img);
        if ($src === null) {
            return null;
        }
        $attrs = ['mediaUrl' => $src, 'mediaType' => 'image', 'mediaAlt' => (string) ($this->dom->attr($img, 'alt') === true ? '' : ($this->dom->attr($img, 'alt') ?? ''))];
        if ($imgAt === 1) {
            $attrs['mediaPosition'] = 'right';
        }
        $width = null;
        if ($tracks !== null) {
            $w = self::frWidths($tracks)[$imgAt] ?? null;
            $width = $w !== null ? (float) $w : null;
        } else {
            $md = $this->css->computed($mediaItem);
            foreach (['flex-basis', 'width'] as $p) {
                if (isset($md[$p]) && preg_match('/^([0-9.]+)%$/', trim($md[$p]), $m) === 1) {
                    $width = (float) $m[1];
                    break;
                }
            }
        }
        if ($width !== null && (int) round($width) !== 50) {
            $attrs['mediaWidth'] = (int) round($width);
        }
        $v = self::vertical($d['align-items'] ?? null);
        if ($v !== null && in_array($v, ['top', 'bottom'], true)) {
            $attrs['verticalAlignment'] = $v;
        }
        if (strtolower($this->css->computed($img)['object-fit'] ?? '') === 'cover') {
            $attrs['imageFill'] = true;
        }
        $inner = $this->dom->tag($textItem) === '#text' ? $this->run([$textItem], $id) : (in_array($this->dom->tag($textItem), ['div', 'section', 'article', 'span'], true) ? $this->children($textItem, ['top' => false]) : $this->block($textItem, ['top' => false]));
        if ($inner === []) {
            return null;
        }
        unset($d['row-gap'], $d['column-gap']);
        $attrs = $this->styled('core/media-text', $attrs, $id, $d);
        if ($this->dom->parent($id) === HtmlDom::ROOT && $this->isVisual($d)) {
            $attrs['align'] = 'full';
        }
        return self::node('core/media-text', $attrs, $inner);
    }

    /**
     * core/cover for a background image (url layer; a solid gradient layer, an overlay child or a
     * ::before/::after background is the overlay) or an absolutely positioned img/video behind content.
     *
     * @param array<string,string> $d
     * @return array<string,mixed>|null
     */
    private function cover(int $id, array $d, array $ctx): ?array
    {
        $url = null;
        $type = 'image';
        $alt = null;
        $skip = [];
        $overlay = null; // [rgba, gradient?]
        $bgImage = $d['background-image'] ?? '';
        foreach (CssCascade::splitTop($bgImage, ',') as $layer) {
            $u = CssMapper::url($layer);
            if ($u !== null) {
                $url ??= $u;
                continue;
            }
            if (stripos($layer, 'gradient(') !== false && $url === null) {
                $overlay = self::solidGradient($layer) ?? ['gradient' => $layer];
            }
        }
        foreach ($this->dom->elementChildren($id) as $c) {
            $cd = $this->css->computed($c);
            $abs = in_array(strtolower($cd['position'] ?? ''), ['absolute', 'fixed'], true);
            $t = $this->dom->tag($c);
            if ($url === null && $abs && in_array($t, ['img', 'picture', 'video'], true)) {
                $src = $t === 'video' ? $this->mediaSrc($c) : $this->imgSrc($t === 'img' ? $c : (int) $this->firstImg($c));
                if ($src !== null) {
                    $url = $src;
                    $type = $t === 'video' ? 'video' : 'image';
                    $alt = $t === 'video' ? null : (string) ($this->dom->attr($t === 'img' ? $c : (int) $this->firstImg($c), 'alt') ?? '');
                    $skip[] = $c;
                    continue;
                }
            }
            if ($abs && $this->meaningful($c) === [] && isset($cd['background-color']) && !CssMapper::isNone($cd['background-color'])) {
                $rgba = CssMapper::rgba($cd['background-color']);
                if ($rgba !== null) {
                    $alpha = $rgba[3] * (isset($cd['opacity']) && is_numeric($cd['opacity']) ? (float) $cd['opacity'] : 1.0);
                    $overlay = ['rgba' => [$rgba[0], $rgba[1], $rgba[2], $alpha]];
                    $skip[] = $c;
                }
            } elseif ($abs && $this->meaningful($c) === [] && isset($cd['background-image']) && stripos($cd['background-image'], 'gradient(') !== false) {
                $overlay = self::solidGradient($cd['background-image']) ?? ['gradient' => $cd['background-image']];
                $skip[] = $c;
            }
        }
        if ($url === null) {
            return null;
        }
        foreach (['::before', '::after'] as $pe) {
            $s = $this->css->states($id)[$pe] ?? null;
            if ($overlay === null && is_array($s) && isset($s['background-color'])) {
                $rgba = CssMapper::rgba($s['background-color']);
                if ($rgba !== null) {
                    $alpha = $rgba[3] * (isset($s['opacity']) && is_numeric($s['opacity']) ? (float) $s['opacity'] : 1.0);
                    $overlay = ['rgba' => [$rgba[0], $rgba[1], $rgba[2], $alpha]];
                }
            }
        }
        $attrs = ['url' => $url];
        if ($type === 'video') {
            $attrs['backgroundType'] = 'video';
        }
        if ($alt !== null && $alt !== '') {
            $attrs['alt'] = $alt;
        }
        if ($overlay === null) {
            $attrs['dimRatio'] = 0;
            $attrs['isDark'] = false;
        } elseif (isset($overlay['rgba'])) {
            [$r, $g, $b, $a] = $overlay['rgba'];
            $attrs['dimRatio'] = (int) (round($a * 10) * 10);
            [$slug] = CssMapper::snapColor(CssMapper::hex([$r, $g, $b]), $this->tokenRows, $this->snap);
            if ($slug !== null) {
                $attrs['overlayColor'] = $slug;
            } else {
                $attrs['customOverlayColor'] = CssMapper::hex([$r, $g, $b]);
            }
            $lum = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
            if ($lum > 0.5 && $a >= 0.5) {
                $attrs['isDark'] = false;
            }
        } else {
            $slug = $this->snap ? CssMapper::presetByText($overlay['gradient'], (array) ($this->tokenRows['gradients'] ?? [])) : null;
            if ($slug !== null) {
                $attrs['gradient'] = $slug;
            } else {
                $attrs['customGradient'] = $overlay['gradient'];
            }
            $attrs['dimRatio'] = 100;
        }
        $h = $d['min-height'] ?? $d['height'] ?? null;
        if ($h !== null && preg_match('/^([0-9.]+)(px|vh|rem|em|vw|%)$/', trim($h), $m) === 1) {
            $attrs['minHeight'] = (float) $m[1] == (int) $m[1] ? (int) $m[1] : (float) $m[1];
            if ($m[2] !== 'px') {
                $attrs['minHeightUnit'] = $m[2];
            }
        }
        $pos = $this->contentPosition($d);
        if ($pos !== null) {
            $attrs['contentPosition'] = $pos;
        }
        $kids = array_values(array_filter($this->dom->children($id), static fn (int $c): bool => !in_array($c, $skip, true)));
        $wrap = null;
        $real = array_values(array_filter($kids, fn (int $c): bool => $this->dom->tag($c) !== '#text' || trim((string) $this->dom->nodes[$c]['text']) !== ''));
        if (count($real) === 1 && $this->dom->tag($real[0]) !== '#text') {
            $wd = $this->css->computed($real[0]);
            if (self::centred($wd) && !in_array(strtolower($wd['display'] ?? ''), ['flex', 'grid'], true)) {
                $wrap = $real[0];
                $attrs['layout'] = $this->constrained(trim($wd['max-width']));
            }
        }
        $inner = $wrap !== null ? $this->children($wrap, ['top' => false]) : $this->children($id, ['top' => false], $kids);
        if ($inner === []) {
            $inner = [self::node('core/paragraph', ['content' => ''])];
        }
        unset($d['background-image'], $d['background-color'], $d['background-size'], $d['background-position'], $d['background-repeat'], $d['min-height'], $d['height']);
        $attrs = $this->styled('core/cover', $attrs, $id, $d);
        if ($ctx['top']) {
            $attrs['align'] = 'full';
        }
        $anchor = $this->dom->attr($id, 'id');
        if (is_string($anchor) && $anchor !== '') {
            $attrs['anchor'] = $anchor;
        }
        return self::node('core/cover', $attrs, $inner);
    }

    /** A gradient layer whose stops are one colour: that colour (the overlay). @return array{rgba:array}|null */
    private static function solidGradient(string $layer): ?array
    {
        if (preg_match('/^\s*linear-gradient\((.*)\)\s*$/is', $layer, $m) !== 1) {
            return null;
        }
        $colors = [];
        foreach (CssCascade::splitTop($m[1], ',') as $stop) {
            $parts = CssCascade::splitTop(trim($stop), ' ');
            $c = CssMapper::rgba($parts[0] ?? '');
            if ($c === null) {
                if (preg_match('/^(to\s|[0-9.]+deg)/', trim($stop)) === 1) {
                    continue;
                }
                return null;
            }
            $colors[] = array_map(static fn (float $v): float => round($v, 2), $c);
        }
        if ($colors === [] || count(array_unique(array_map('json_encode', $colors))) !== 1) {
            return null;
        }
        return ['rgba' => $colors[0]];
    }

    /** @param array<string,string> $d */
    private function contentPosition(array $d): ?string
    {
        if (!in_array(strtolower($d['display'] ?? ''), ['flex', 'grid'], true)) {
            return null;
        }
        $column = str_starts_with(strtolower($d['flex-direction'] ?? 'row'), 'column');
        $main = strtolower($d['justify-content'] ?? 'flex-start');
        $cross = strtolower($d['align-items'] ?? 'stretch');
        $h = $column ? $cross : $main;
        $v = $column ? $main : $cross;
        $hx = match (true) {
            str_contains($h, 'center') => 'center',
            str_contains($h, 'end') || $h === 'right' => 'right',
            default => 'left',
        };
        $vy = match (true) {
            str_contains($v, 'center') => 'center',
            str_contains($v, 'end') => 'bottom',
            default => 'top',
        };
        $pos = "{$vy} {$hx}";
        return $pos === 'center center' ? null : $pos;
    }

    // ------------------------------------------------------------------
    // Inline content
    // ------------------------------------------------------------------

    /**
     * Rich text of inline nodes; block-level nodes (with $flatten) give their text, joined with line breaks.
     *
     * @param list<int> $ids
     */
    private function inline(array $ids, bool $flatten = false): string
    {
        $html = '';
        foreach ($ids as $id) {
            $html .= $this->inlineNode($id, $flatten);
        }
        $html = (string) preg_replace('/[ \t\n\r\f\x0B]+/', ' ', $html);
        $html = (string) preg_replace('/\s*<br>\s*/', '<br>', $html);
        $html = trim($html);
        $html = (string) preg_replace('/^(<br>)+|(<br>)+$/', '', $html);
        return self::rich($html);
    }

    private function inlineNode(int $id, bool $flatten): string
    {
        $tag = $this->dom->tag($id);
        if ($tag === '#text') {
            return str_replace(['&', '<'], ['&amp;', '&lt;'], (string) $this->dom->nodes[$id]['text']);
        }
        if (in_array($tag, ['svg', 'script', 'style', 'template', 'noscript', 'img', 'picture', 'input', 'select', 'textarea', 'video', 'audio', 'iframe', 'canvas', 'button'], true) && $tag !== 'button') {
            if ($tag === 'script') {
                // A script inside rich text is left out, never silently.
                $this->report($id, 'script', false);
            }
            if ($tag === 'img' && $this->imgSrc($id) !== null) {
                // An image inside rich text: lost (only standalone images become blocks).
                $this->lost += strlen((string) $this->imgSrc($id));
                $this->unmapped[] = ['selector' => $this->label($id), 'reason' => 'inline image', 'bytes' => strlen($this->dom->outerHtml($id))];
            }
            return '';
        }
        $inner = '';
        foreach ($this->dom->children($id) as $c) {
            $inner .= $this->inlineNode($c, $flatten);
        }
        if ($tag === 'br') {
            return '<br>';
        }
        if (!in_array($tag, self::INLINE, true) && $tag !== 'button') {
            return $flatten ? '<br>' . $inner . '<br>' : $inner;
        }
        if (trim($inner) === '') {
            return $inner;
        }
        if ($tag === 'a') {
            $href = $this->dom->attr($id, 'href');
            if (!is_string($href) || $href === '') {
                return $inner;
            }
            $a = '<a href="' . htmlspecialchars($href, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
            if ($this->dom->attr($id, 'target') === '_blank') {
                $a .= ' target="_blank" rel="' . htmlspecialchars(is_string($this->dom->attr($id, 'rel')) ? (string) $this->dom->attr($id, 'rel') : 'noreferrer noopener', ENT_QUOTES | ENT_HTML5, 'UTF-8') . '"';
            }
            return $a . '>' . $inner . '</a>';
        }
        if (isset(self::FORMATS[$tag])) {
            $t = self::FORMATS[$tag];
            return "<{$t}>{$inner}</{$t}>";
        }
        $color = $this->css->computed($id)['color'] ?? null;
        if ($color !== null && in_array($tag, ['span', 'font', 'small', 'big', 'u'], true)) {
            [, , $value] = CssMapper::snapColor($color, $this->tokenRows, false);
            if ($value !== null) {
                // The format library's inline colour (format-library/src/text-color).
                return '<mark style="background-color:rgba(0, 0, 0, 0);color:' . $value . '" class="has-inline-color">' . $inner . '</mark>';
            }
        }
        return $inner;
    }

    /** Plain text of a converted node (list items built from stray elements). */
    private static function plain(array $node): string
    {
        return (string) ($node['attrs']['content'] ?? $node['attrs']['text'] ?? '');
    }

    private static function collapse(string $s): string
    {
        return (string) preg_replace('/[ \t\n\r\f\x0B]+/', ' ', $s);
    }

    // ------------------------------------------------------------------
    // Styles
    // ------------------------------------------------------------------

    /** The inherited text-align of an element, when not the start. */
    private function textAlign(int $id): ?string
    {
        if ($id === HtmlDom::ROOT) {
            return null;
        }
        $v = strtolower(trim((string) $this->css->inherited($id, 'text-align')));
        return in_array($v, ['center', 'right', 'justify'], true) ? $v : null;
    }

    /** @param array<string,mixed> $attrs */
    private function withTextAlign(string $block, array $attrs, int $id): array
    {
        $align = $this->textAlign($id);
        // Feature-detected per site (Convert\TextAlign): style.typography.textAlign on 7.x, the legacy attribute on 6.9.
        return $align !== null ? TextAlign::apply($block, $attrs, $align) : $attrs;
    }

    /**
     * $attrs plus the element's styles the block supports (CssMapper), its anchor; the rest as custom CSS
     * or reported.
     *
     * @param array<string,mixed> $attrs
     * @param array<string,string>|null $d the declarations (default: the element's computed ones)
     * @return array<string,mixed>
     */
    private function styled(string $block, array $attrs, int $id, ?array $d = null): array
    {
        $d ??= $this->css->computed($id);
        $keep = [];
        $unsupported = [];
        foreach ($d as $p => $v) {
            $path = self::PROP_SUPPORT[$p] ?? null;
            if ($p === 'background-image') {
                $path = stripos($v, 'url(') !== false ? 'background.backgroundImage' : 'color.gradient';
            } elseif (str_starts_with($p, 'padding-')) {
                $path = 'spacing.padding';
            } elseif ($p === 'margin-top' || $p === 'margin-bottom') {
                $path = 'spacing.margin.' . substr($p, 7);
            } elseif (preg_match('/^border-(top|right|bottom|left)-(width|style|color)$/', $p, $m) === 1) {
                $path = 'border.' . $m[2];
            } elseif (str_ends_with($p, '-radius') && str_starts_with($p, 'border-')) {
                $path = 'border.radius';
            }
            if ($path === null || self::supports($block, $path)) {
                $keep[$p] = $v;
                continue;
            }
            if (in_array($p, ['margin-top', 'margin-bottom'], true) || CssMapper::isZero($v) || CssMapper::isNone($v)) {
                continue; // vertical rhythm the theme gives; zero/none means nothing
            }
            $unsupported[$p] = $v;
        }
        $mapped = CssMapper::mapWith($keep, $this->tokenRows, $this->snap, $this->label($id));
        array_push($this->warnings, ...$mapped['warnings']);
        foreach ($mapped['attrs'] as $k => $v) {
            if ($k === 'style') {
                $attrs['style'] = array_replace_recursive($attrs['style'] ?? [], $v);
            } else {
                $attrs[$k] = $v;
            }
        }
        $leftover = $mapped['leftover'] + $unsupported;
        if ($block === 'core/group' && strtolower($leftover['position'] ?? '') === 'sticky') {
            unset($leftover['position']);
        }
        $anchor = $this->dom->attr($id, 'id');
        if (is_string($anchor) && $anchor !== '' && self::supports($block, 'anchor') && !isset($attrs['anchor'])) {
            $attrs['anchor'] = $anchor;
        }
        $states = $this->css->states($id);
        if ($block === 'core/cover') {
            unset($states['::before'], $states['::after']);
        }
        return $this->customCss($block, $attrs, $leftover, $states, $id);
    }

    /**
     * Leftover declarations and state rules as the block's style.css (7.0+), else reported.
     *
     * @param array<string,mixed> $attrs
     * @param array<string,string> $leftover
     * @param array<string, array<string,string>> $states
     * @return array<string,mixed>
     */
    private function customCss(string $block, array $attrs, array $leftover, array $states, int $id): array
    {
        if ($leftover === [] && $states === []) {
            return $attrs;
        }
        $available = ($this->customCss ?? function_exists('wp_render_custom_css_support_styles')) && self::supports($block, 'customCSS') !== false && (TextTables::SUPPORTS[$block] ?? LayoutTables::SUPPORTS[$block] ?? MediaTables::SUPPORTS[$block] ?? null) !== null;
        $decl = static function (array $d): string {
            $out = '';
            foreach ($d as $p => $v) {
                if (preg_match('/[<>{}]/', $v) === 1) {
                    continue;
                }
                $out .= "{$p}: {$v}; ";
            }
            return trim($out);
        };
        if (!$available) {
            $what = array_keys($leftover);
            foreach (array_keys($states) as $s) {
                $what[] = $s;
            }
            $this->unmapped[] = ['selector' => $this->label($id), 'reason' => 'css: ' . implode(', ', array_slice($what, 0, 8)) . ' (no block support' . ($this->customCss === false || !function_exists('wp_render_custom_css_support_styles') ? ', no per-block custom CSS' : '') . ')', 'bytes' => 0];
            return $attrs;
        }
        $css = $decl($leftover);
        foreach ($states as $state => $d) {
            $body = $decl($d);
            if ($body !== '') {
                $css .= ($css === '' ? '' : ' ') . '&' . $state . '{' . $body . '}';
            }
        }
        if ($css === '') {
            return $attrs;
        }
        $attrs['style']['css'] = $css;
        $this->warnings[] = Result::blockWarning(ErrorCodes::GB_CUSTOM_CSS, ['where' => $block . ' (' . $this->label($id) . ')']);
        return $attrs;
    }

    // ------------------------------------------------------------------
    // Unmapped regions and fidelity
    // ------------------------------------------------------------------

    /**
     * A region core cannot express: core/html with allow_html (styles inlined), else left out; listed in
     * `unmapped` either way.
     *
     * @return list<array<string,mixed>>
     */
    private function unconvertible(int $id, string $reason): array
    {
        $this->report($id, $reason, $this->allowHtml);
        if (!$this->allowHtml) {
            return [];
        }
        $html = $this->dom->outerHtml($id, function (int $n): ?string {
            $d = $this->css->computed($n);
            if ($d === []) {
                return null;
            }
            $s = '';
            foreach ($d as $p => $v) {
                if (preg_match('/[<>"]/', $v) !== 1) {
                    $s .= "{$p}:{$v};";
                }
            }
            return $s;
        });
        // core/html's `content` is sourced `raw` (html/block.json): the caller markup is the content itself.
        $node = self::node('core/html', ['content' => $html]);
        $node['html'] = $html;
        return [$node];
    }

    /** Elements an embed wrapper may hold besides its scripts (targets the loader renders into, fallbacks). */
    private const EMBED_PARTS = ['div', 'span', 'noscript', 'template', 'style', 'script'];

    /**
     * An embed's wrapper: a div / span / section / aside / figure holding at least one script and otherwise only
     * empty targets (div, span), noscript fallbacks and whitespace, no text of its own.
     */
    private function isEmbedWrapper(int $id): bool
    {
        if (!in_array($this->dom->tag($id), ['div', 'span', 'section', 'aside', 'figure'], true) || trim($this->dom->textOf($id)) !== '') {
            return false;
        }
        $scripts = 0;
        $walk = function (int $n) use (&$walk, &$scripts): bool {
            foreach ($this->dom->children($n) as $c) {
                $tag = $this->dom->tag($c);
                if ($tag === '#text') {
                    continue;
                }
                if (!in_array($tag, self::EMBED_PARTS, true)) {
                    return false;
                }
                if ($tag === 'script') {
                    $scripts++;
                } elseif (!in_array($tag, ['noscript', 'template', 'style'], true) && !$walk($c)) {
                    return false;
                }
            }
            return true;
        };
        return $walk($id) && $scripts > 0;
    }

    /** Scripts become core/html: allow_html and the unfiltered_html capability (03 §5.4 floor 7). */
    private function keepsScripts(): bool
    {
        if (!$this->allowHtml) {
            return false;
        }
        return $this->unfilteredHtml ?? (function_exists('current_user_can') && current_user_can('unfiltered_html'));
    }

    private function report(int $id, string $reason, bool $keptAsHtml): void
    {
        $this->lost += $this->bytes($id);
        $this->unmapped[] = ['selector' => $this->label($id), 'reason' => $reason . ($keptAsHtml ? ' (kept as core/html)' : ''), 'bytes' => strlen($this->dom->outerHtml($id))];
    }

    /** Text (whitespace collapsed) and media URL bytes of a subtree. */
    private function bytes(int $id): int
    {
        $tag = $this->dom->tag($id);
        if ($tag === '#text') {
            return strlen(trim(self::collapse((string) $this->dom->nodes[$id]['text'])));
        }
        if ($tag === 'script') {
            // A script region (an embed loader) weighs one byte plus its src URL, so leaving it out lowers fidelity.
            return 1 + strlen(trim((string) ($this->dom->attr($id, 'src') ?? '')));
        }
        if (in_array($tag, ['style', 'template', 'noscript'], true)) {
            return 0;
        }
        // Replaced and interactive elements weigh one byte each besides their media URL, so a region of form
        // controls or graphics without text still counts as lost.
        $n = in_array($tag, ['input', 'select', 'textarea', 'svg', 'canvas', 'object', 'embed', 'math'], true) ? 1 : 0;
        if (in_array($tag, ['img', 'video', 'audio', 'iframe', 'source'], true)) {
            $n += strlen((string) ($tag === 'img' ? $this->imgSrc($id) : ($this->dom->attr($id, 'src') ?? '')));
        }
        foreach ($this->dom->children($id) as $c) {
            $n += $this->bytes($c);
        }
        return $n;
    }

    /** A selector-like label: parent > tag#id.class.class. */
    private function label(int $id): string
    {
        $one = function (int $n): string {
            $s = $this->dom->tag($n);
            $i = $this->dom->attr($n, 'id');
            if (is_string($i) && $i !== '') {
                $s .= '#' . $i;
            }
            foreach (array_slice($this->dom->classes($n), 0, 2) as $c) {
                $s .= '.' . $c;
            }
            return $s;
        };
        $p = $this->dom->parent($id);
        $self = $one($id);
        return $p !== null && $p !== HtmlDom::ROOT ? $one($p) . ' > ' . $self : $self;
    }

    /**
     * @param array<string,mixed> $attrs
     * @param list<array<string,mixed>> $inner
     * @return array<string,mixed>
     */
    private static function node(string $name, array $attrs, array $inner = []): array
    {
        $n = ['name' => $name];
        if ($attrs !== []) {
            $n['attrs'] = $attrs;
        }
        if ($inner !== []) {
            $n['inner'] = array_values($inner);
        }
        return $n;
    }
}
