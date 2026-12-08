<?php
/**
 * Markdown → blocks (03 §9): CommonMark block and inline structure plus the GFM table, task-list,
 * strikethrough and autolink extensions. Own parser (no Markdown library is vendored, composer.json); the
 * subset is pinned by tests/fixtures/gutenberg-engine/convert/markdown.
 *
 * Blocks:
 *   ATX and setext headings → core/heading; paragraphs → core/paragraph (a paragraph that is one image,
 *   optionally linked → core/image); thematic breaks → core/separator; fenced and indented code →
 *   core/code; block quotes → core/quote (nested blocks inside); bullet and ordered lists → core/list of
 *   core/list-item (start, nesting; loose and tight read the same); GFM tables → core/table (header row,
 *   column alignment); GFM task items keep their state as "☐ " / "☑ " before the text (core has no
 *   checkbox list); HTML blocks → the HTML step (Convert\BasicHtml::html, i.e. Convert\HtmlToBlocks when
 *   built), whose unmapped regions are reported.
 * Inline: code spans, emphasis and strong emphasis (`*`, `_`), `~~strikethrough~~`, inline and reference
 *   links and images, `<autolinks>`, GFM bare URLs, hard line breaks (two trailing spaces or a backslash),
 *   backslash escapes, entity references, and inline HTML of the phrasing tags rich text keeps (others are
 *   shown as text).
 *
 * Owner: GB-MD. Spec: 03 §9.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

final class Markdown
{
    /** HTML block start tags (CommonMark §4.6 types 1 and 6). */
    private const HTML_BLOCK_TAGS = 'address|article|aside|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|ol|optgroup|option|p|param|pre|script|section|source|style|summary|table|tbody|td|textarea|tfoot|th|thead|title|tr|track|ul|video|audio|canvas|svg|picture|img';

    /** @var array<string,array{0:string,1:?string}> reference label → [url, title] */
    private array $refs = [];

    /** @var list<string> */
    private array $tokens = [];

    /** @var list<array<string,mixed>> */
    private array $unmapped = [];

    private int $lost = 0;

    public function __construct(private readonly ?BasicHtml $html = null)
    {
    }

    /**
     * {blocks, unmapped, fidelity} for $markdown.
     */
    public function convert(string $markdown): array
    {
        $this->refs = [];
        $this->unmapped = [];
        $this->lost = 0;
        $text = str_replace(["\r\n", "\r", "\0"], ["\n", "\n", "\u{FFFD}"], $markdown);
        $lines = explode("\n", self::expandTabs($text));
        $lines = $this->collectReferences($lines);
        $blocks = $this->blocks($lines);
        $total = BasicHtml::nodeBytes($blocks) + $this->lost;
        return ['blocks' => $blocks, 'unmapped' => $this->unmapped, 'fidelity' => BasicHtml::fidelity($this->lost, $total)];
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    /** Leading tabs as spaces (tab stops of 4), the rest of the line untouched. */
    public static function expandTabs(string $text): string
    {
        return (string) preg_replace_callback('~^[ \t]+~m', static function (array $m): string {
            $out = '';
            foreach (str_split($m[0]) as $ch) {
                $out .= $ch === "\t" ? str_repeat(' ', 4 - (strlen($out) % 4)) : ' ';
            }
            return $out;
        }, $text);
    }

    /** Width of the leading spaces of $line. */
    public static function indent(string $line): int
    {
        return strlen($line) - strlen(ltrim($line, ' '));
    }

    /** True for a blank line. */
    public static function blank(string $line): bool
    {
        return trim($line) === '';
    }

    /**
     * The cells of a GFM table row: split on pipes that are not escaped or in a code span, outer pipes dropped.
     *
     * @return list<string>
     */
    public static function cells(string $row): array
    {
        $row = trim($row);
        if (str_starts_with($row, '|')) {
            $row = substr($row, 1);
        }
        if (str_ends_with($row, '|') && !str_ends_with($row, '\\|')) {
            $row = substr($row, 0, -1);
        }
        $cells = [];
        $cur = '';
        $code = 0;
        $len = strlen($row);
        for ($i = 0; $i < $len; $i++) {
            $ch = $row[$i];
            if ($ch === '\\' && ($row[$i + 1] ?? '') === '|') {
                $cur .= '|';
                $i++;
                continue;
            }
            if ($ch === '`') {
                $run = strspn($row, '`', $i);
                $code = $code === 0 ? $run : ($code === $run ? 0 : $code);
                $cur .= str_repeat('`', $run);
                $i += $run - 1;
                continue;
            }
            if ($ch === '|' && $code === 0) {
                $cells[] = trim($cur);
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        $cells[] = trim($cur);
        return $cells;
    }

    /** True when $line is a GFM table delimiter row. */
    public static function isDelimiterRow(string $line): bool
    {
        return str_contains($line, '-') && preg_match('~^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$~', $line) === 1
            && (str_contains($line, '|') || preg_match('~^\s*:?-+:?\s*$~', $line) !== 1);
    }

    // ------------------------------------------------------------------
    // Blocks
    // ------------------------------------------------------------------

    /**
     * @param list<string> $lines
     * @return list<string> the lines without link reference definitions
     */
    private function collectReferences(array $lines): array
    {
        $out = [];
        $inFence = null;
        $prevBlank = true;
        foreach ($lines as $line) {
            if (preg_match('~^ {0,3}(`{3,}|\~{3,})~', $line, $f) === 1) {
                $inFence = $inFence === null ? $f[1][0] : ($f[1][0] === $inFence ? null : $inFence);
            }
            if ($inFence === null && $prevBlank && preg_match('~^ {0,3}\[([^\]]{1,999})\]:\s*<?([^\s>]+)>?(?:\s+(?:"([^"]*)"|\'([^\']*)\'|\(([^)]*)\)))?\s*$~', $line, $m) === 1) {
                $label = self::label($m[1]);
                $title = ($m[3] ?? '') !== '' ? $m[3] : ((($m[4] ?? '') !== '') ? $m[4] : (($m[5] ?? '') !== '' ? $m[5] : null));
                $this->refs[$label] ??= [$m[2], $title];
                continue;
            }
            $prevBlank = self::blank($line) || ($prevBlank && false);
            $out[] = $line;
        }
        return $out;
    }

    private static function label(string $label): string
    {
        return mb_strtolower(trim(preg_replace('~\s+~u', ' ', $label) ?? $label), 'UTF-8');
    }

    /**
     * @param list<string> $lines
     * @return list<array<string,mixed>>
     */
    private function blocks(array $lines): array
    {
        $out = [];
        $n = count($lines);
        $i = 0;
        while ($i < $n) {
            $line = $lines[$i];
            if (self::blank($line)) {
                $i++;
                continue;
            }
            $ind = self::indent($line);

            // Indented code.
            if ($ind >= 4) {
                $code = [];
                while ($i < $n && (self::blank($lines[$i]) || self::indent($lines[$i]) >= 4)) {
                    $code[] = (string) substr($lines[$i], min(4, self::indent($lines[$i])));
                    $i++;
                }
                while ($code !== [] && trim(end($code)) === '') {
                    array_pop($code);
                }
                $out[] = self::codeBlock(implode("\n", $code));
                continue;
            }
            // Fenced code.
            if (preg_match('~^( {0,3})(`{3,}|\~{3,})\s*([^`]*)$~', $line, $m) === 1) {
                $fence = $m[2];
                $strip = strlen($m[1]);
                $code = [];
                $i++;
                while ($i < $n && preg_match('~^ {0,3}' . preg_quote($fence[0], '~') . '{' . strlen($fence) . ',}\s*$~', $lines[$i]) !== 1) {
                    $l = $lines[$i];
                    $code[] = (string) substr($l, min($strip, self::indent($l)));
                    $i++;
                }
                $i++;
                $out[] = self::codeBlock(implode("\n", $code));
                continue;
            }
            // ATX heading.
            if (preg_match('~^ {0,3}(#{1,6})(?:[ \t]+(.*?))?(?:[ \t]+#+)?[ \t]*$~', $line, $m) === 1) {
                $out[] = $this->heading(strlen($m[1]), (string) ($m[2] ?? ''));
                $i++;
                continue;
            }
            // Thematic break.
            if (self::isBreak($line)) {
                $out[] = ['name' => 'core/separator'];
                $i++;
                continue;
            }
            // Block quote.
            if (preg_match('~^ {0,3}>~', $line) === 1) {
                $inner = [];
                while ($i < $n && !self::blank($lines[$i])) {
                    $l = $lines[$i];
                    if (preg_match('~^ {0,3}> ?(.*)$~', $l, $q) === 1) {
                        $inner[] = $q[1];
                    } elseif ($this->startsBlock($l)) {
                        break;
                    } else {
                        $inner[] = $l; // lazy continuation
                    }
                    $i++;
                }
                $kids = $this->blocks($inner);
                $out[] = ['name' => 'core/quote', 'inner' => $kids !== [] ? $kids : [['name' => 'core/paragraph', 'attrs' => ['content' => '']]]];
                continue;
            }
            // List.
            if (self::listMarker($line) !== null) {
                [$node, $i] = $this->listBlock($lines, $i);
                $out[] = $node;
                continue;
            }
            // GFM table.
            if (str_contains($line, '|') && isset($lines[$i + 1]) && self::isDelimiterRow($lines[$i + 1])
                && count(self::cells($line)) === count(self::cells($lines[$i + 1]))) {
                [$node, $i] = $this->table($lines, $i);
                $out[] = $node;
                continue;
            }
            // HTML block.
            if (self::startsHtml($line)) {
                $html = [];
                while ($i < $n && !self::blank($lines[$i])) {
                    $html[] = $lines[$i];
                    $i++;
                }
                array_push($out, ...$this->htmlBlock(implode("\n", $html)));
                continue;
            }
            // Paragraph (or setext heading).
            $para = [];
            while ($i < $n && !self::blank($lines[$i])) {
                $l = $lines[$i];
                if ($para !== [] && preg_match('~^ {0,3}(=+|-+)\s*$~', $l, $s) === 1) {
                    $out[] = $this->heading($s[1][0] === '=' ? 1 : 2, implode("\n", $para));
                    $para = [];
                    $i++;
                    continue 2;
                }
                if ($para !== [] && $this->startsBlock($l, true)) {
                    break;
                }
                $para[] = $l;
                $i++;
            }
            if ($para !== []) {
                $out[] = $this->paragraph(implode("\n", array_map('ltrim', $para)));
            }
        }
        return $out;
    }

    private static function isBreak(string $line): bool
    {
        return preg_match('~^ {0,3}((\*[ \t]*){3,}|(-[ \t]*){3,}|(_[ \t]*){3,})$~', $line) === 1;
    }

    private static function startsHtml(string $line): bool
    {
        return preg_match('~^ {0,3}(<!--|<(/?)(' . self::HTML_BLOCK_TAGS . ')(\s|/?>|$))~i', $line) === 1;
    }

    /** True when $line starts a block that interrupts a paragraph (CommonMark §4.8). */
    private function startsBlock(string $line, bool $inParagraph = false): bool
    {
        if (preg_match('~^ {0,3}(#{1,6}(\s|$)|>|`{3,}|\~{3,})~', $line) === 1 || self::isBreak($line) || self::startsHtml($line)) {
            return true;
        }
        $marker = self::listMarker($line);
        if ($marker === null) {
            return false;
        }
        // An ordered list interrupts a paragraph only when it starts at 1; an empty item never does.
        return !$inParagraph || ((!$marker['ordered'] || $marker['start'] === 1) && trim($marker['rest']) !== '');
    }

    /**
     * The list marker of $line: {ordered, char, start, width (content indent), rest}, or null.
     *
     * @return array{ordered:bool,char:string,start:int,width:int,indent:int,rest:string}|null
     */
    private static function listMarker(string $line): ?array
    {
        if (self::isBreak($line)) {
            return null;
        }
        if (preg_match('~^( {0,3})([-+*]|(\d{1,9})([.)]))( {1,4}(?! )|[ ]*$)(.*)$~', $line, $m) !== 1) {
            if (preg_match('~^( {0,3})([-+*]|(\d{1,9})([.)]))( {5,})(.*)$~', $line, $m2) === 1) {
                // Five or more spaces: the content starts one space after the marker (indented code inside).
                $w = strlen($m2[1]) + strlen($m2[2]) + 1;
                return ['ordered' => $m2[3] !== '', 'char' => $m2[3] !== '' ? $m2[4] : $m2[2], 'start' => (int) ($m2[3] ?: 1), 'width' => $w, 'indent' => strlen($m2[1]), 'rest' => substr($line, $w)];
            }
            return null;
        }
        $ordered = ($m[3] ?? '') !== '';
        $space = strlen($m[5]) === 0 ? 1 : strlen($m[5]);
        return [
            'ordered' => $ordered,
            'char' => $ordered ? $m[4] : $m[2],
            'start' => $ordered ? (int) $m[3] : 1,
            'width' => strlen($m[1]) + strlen($m[2]) + $space,
            'indent' => strlen($m[1]),
            'rest' => $m[6],
        ];
    }

    /**
     * @param list<string> $lines
     * @return array{0:array<string,mixed>,1:int}
     */
    private function listBlock(array $lines, int $i): array
    {
        $n = count($lines);
        $first = self::listMarker($lines[$i]);
        $items = [];
        while ($i < $n) {
            $marker = self::listMarker($lines[$i]);
            if ($marker === null || $marker['ordered'] !== $first['ordered'] || $marker['char'] !== $first['char'] || $marker['indent'] >= $first['width']) {
                break;
            }
            $content = [$marker['rest']];
            $width = $marker['width'];
            $i++;
            $sawBlank = false;
            while ($i < $n) {
                $l = $lines[$i];
                if (self::blank($l)) {
                    $content[] = '';
                    $sawBlank = true;
                    $i++;
                    continue;
                }
                if (self::indent($l) >= $width) {
                    $content[] = substr($l, $width);
                    $sawBlank = false;
                    $i++;
                    continue;
                }
                if (!$sawBlank && !$this->startsBlock($l) && self::listMarker($l) === null) {
                    $content[] = ltrim($l); // lazy continuation of the item's paragraph
                    $i++;
                    continue;
                }
                break;
            }
            while ($content !== [] && trim(end($content)) === '') {
                array_pop($content);
            }
            $items[] = $this->listItem($content);
            // A blank line followed by something that is not an item of this list ends it.
            if ($i < $n && self::blank($lines[$i - 1] ?? 'x')) {
                $next = self::listMarker($lines[$i]);
                if ($next === null) {
                    break;
                }
            }
        }
        $node = ['name' => 'core/list'];
        $attrs = [];
        if ($first['ordered']) {
            $attrs['ordered'] = true;
            if ($first['start'] !== 1) {
                $attrs['start'] = $first['start'];
            }
        }
        if ($attrs !== []) {
            $node['attrs'] = $attrs;
        }
        $node['inner'] = $items;
        return [$node, $i];
    }

    /**
     * A core/list-item from the item's lines: its first paragraph is the item text, nested lists are inner
     * blocks, other blocks (further paragraphs, code) join the text after a line break.
     *
     * @param list<string> $content
     * @return array<string,mixed>
     */
    private function listItem(array $content): array
    {
        $task = null;
        if (isset($content[0]) && preg_match('~^\[([ xX])\][ \t]+(.*)$~', $content[0], $t) === 1) {
            $task = strtolower($t[1]) === 'x';
            $content[0] = $t[2];
        }
        $blocks = $this->blocks($content);
        $text = [];
        $inner = [];
        foreach ($blocks as $b) {
            if ($b['name'] === 'core/list') {
                $inner[] = $b;
                continue;
            }
            $value = match ($b['name']) {
                'core/paragraph', 'core/heading' => (string) ($b['attrs']['content'] ?? ''),
                'core/code' => '<code>' . (string) ($b['attrs']['content'] ?? '') . '</code>',
                'core/image' => '<img src="' . htmlspecialchars((string) ($b['attrs']['url'] ?? ''), ENT_QUOTES) . '" alt="' . htmlspecialchars((string) ($b['attrs']['alt'] ?? ''), ENT_QUOTES) . '">',
                default => BasicHtml::inline(self::textOf($b)),
            };
            if ($value !== '') {
                $text[] = $value;
            }
        }
        $html = implode('<br>', $text);
        if ($task !== null) {
            $html = ($task ? '☑ ' : '☐ ') . $html;
        }
        $node = ['name' => 'core/list-item', 'attrs' => ['content' => $html]];
        if ($inner !== []) {
            $node['inner'] = $inner;
        }
        return $node;
    }

    /** The rich text of a block and its inner blocks, joined by line breaks. */
    private static function textOf(array $node): string
    {
        $parts = [];
        foreach (['content', 'value', 'citation', 'text'] as $k) {
            if (isset($node['attrs'][$k]) && is_string($node['attrs'][$k]) && $node['attrs'][$k] !== '') {
                $parts[] = $node['attrs'][$k];
            }
        }
        foreach ((array) ($node['inner'] ?? []) as $c) {
            $t = self::textOf($c);
            if ($t !== '') {
                $parts[] = $t;
            }
        }
        return implode('<br>', $parts);
    }

    /**
     * @param list<string> $lines
     * @return array{0:array<string,mixed>,1:int}
     */
    private function table(array $lines, int $i): array
    {
        $head = self::cells($lines[$i]);
        $aligns = array_map(static function (string $c): ?string {
            $c = trim($c);
            $l = str_starts_with($c, ':');
            $r = str_ends_with($c, ':');
            return $l && $r ? 'center' : ($r ? 'right' : ($l ? 'left' : null));
        }, self::cells($lines[$i + 1]));
        $cols = count($head);
        $i += 2;
        $row = function (array $cells, string $tag) use ($cols, $aligns): array {
            $out = [];
            for ($c = 0; $c < $cols; $c++) {
                $cell = ['content' => $this->inline((string) ($cells[$c] ?? '')), 'tag' => $tag];
                if ($aligns[$c] ?? null) {
                    $cell['align'] = $aligns[$c];
                }
                $out[] = $cell;
            }
            return ['cells' => $out];
        };
        $attrs = ['head' => [$row($head, 'th')], 'body' => []];
        $n = count($lines);
        while ($i < $n && !self::blank($lines[$i]) && !$this->startsBlock($lines[$i])) {
            $attrs['body'][] = $row(self::cells($lines[$i]), 'td');
            $i++;
        }
        if ($attrs['body'] === []) {
            unset($attrs['body']);
        }
        return [['name' => 'core/table', 'attrs' => $attrs], $i];
    }

    /** @return array<string,mixed> */
    private static function codeBlock(string $code): array
    {
        return ['name' => 'core/code', 'attrs' => ['content' => htmlspecialchars($code, ENT_NOQUOTES, 'UTF-8')]];
    }

    /** @return array<string,mixed> */
    private function heading(int $level, string $text): array
    {
        return ['name' => 'core/heading', 'attrs' => ['level' => $level, 'content' => $this->inline(trim($text))]];
    }

    /** @return array<string,mixed> */
    private function paragraph(string $text): array
    {
        $t = trim($text);
        // A paragraph that is one image, optionally linked: core/image (the editor's image raw transform).
        if (preg_match('~^(?:\[)?!\[([^\]]*)\]\(\s*<?([^\s)>]+)>?(?:\s+"([^"]*)")?\s*\)(?:\]\(\s*<?([^\s)>]+)>?\s*\))?$~', $t, $m) === 1
            && (str_starts_with($t, '![') || isset($m[4]))) {
            $attrs = ['url' => self::unescape($m[2]), 'alt' => html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')];
            if (($m[3] ?? '') !== '') {
                $attrs['title'] = $m[3];
            }
            if (($m[4] ?? '') !== '') {
                $attrs['href'] = self::unescape($m[4]);
                $attrs['linkDestination'] = 'custom';
            }
            if ($attrs['alt'] === '') {
                unset($attrs['alt']);
            }
            return ['name' => 'core/image', 'attrs' => $attrs];
        }
        return ['name' => 'core/paragraph', 'attrs' => ['content' => $this->inline($t)]];
    }

    /** @return list<array<string,mixed>> */
    private function htmlBlock(string $html): array
    {
        $r = ($this->html ?? new BasicHtml())->html($html, false);
        array_push($this->unmapped, ...$r['unmapped']);
        $this->lost += $r['lost'];
        return $r['blocks'];
    }

    // ------------------------------------------------------------------
    // Inline
    // ------------------------------------------------------------------

    /** Rich-text HTML of a Markdown inline run. */
    public function inline(string $text, bool $autolink = true): string
    {
        $saved = $this->tokens;
        $this->tokens = [];
        $t = $text;

        // Backslash escapes (CommonMark §2.4) and hard breaks.
        $t = (string) preg_replace_callback('~\\\\([!"#$%&\'()*+,\-./:;<=>?@\[\\\\\]^_`{|}\~])~', fn ($m) => $this->token(htmlspecialchars($m[1], ENT_NOQUOTES, 'UTF-8')), $t);
        $t = (string) preg_replace('~(?: {2,}|\\\\)\n~', "\x03", $t);
        // Code spans.
        $t = (string) preg_replace_callback('~(?<!`)(`+)(?!`)(.+?)(?<!`)\1(?!`)~s', function ($m) {
            $code = str_replace("\n", ' ', $m[2]);
            if (strlen($code) > 2 && $code[0] === ' ' && str_ends_with($code, ' ') && trim($code) !== '') {
                $code = substr($code, 1, -1);
            }
            return $this->token('<code>' . htmlspecialchars($code, ENT_NOQUOTES, 'UTF-8') . '</code>');
        }, $t);
        // Autolinks.
        $t = (string) preg_replace_callback('~<((?:https?|ftp|mailto):[^\s<>]+|[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,})>~', function ($m) {
            $url = str_contains($m[1], '@') && !str_contains($m[1], ':') ? 'mailto:' . $m[1] : $m[1];
            return $this->token('<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($m[1], ENT_NOQUOTES, 'UTF-8') . '</a>');
        }, $t);
        // Inline HTML: phrasing tags rich text keeps stay HTML; any other tag is text.
        $t = (string) preg_replace_callback('~</?([A-Za-z][A-Za-z0-9-]*)(?:\s+[A-Za-z_:][\w:.-]*(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*\s*/?>~', function ($m) {
            $tag = strtolower($m[1]);
            return isset(BasicHtml::PHRASING[$tag]) || in_array($tag, ['b', 'i', 'span'], true) ? $this->token(self::phrasingTag($m[0], $tag)) : $m[0];
        }, $t);
        // Images, then links (inline and reference).
        $t = (string) preg_replace_callback('~!\[((?:[^\[\]]|\[[^\]]*\])*)\]\(\s*<?([^\s)>]*)>?(?:\s+"([^"]*)")?\s*\)~', function ($m) {
            $img = '<img src="' . htmlspecialchars(self::unescape($m[2]), ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '">';
            return $this->token($img);
        }, $t);
        $t = (string) preg_replace_callback('~\[((?:[^\[\]]|\[[^\]]*\])*)\]\(\s*<?([^\s)>]*)>?(?:\s+(?:"([^"]*)"|\'([^\']*)\'))?\s*\)~', function ($m) {
            return $this->link($m[1], self::unescape($m[2]), ($m[3] ?? '') !== '' ? $m[3] : (($m[4] ?? '') !== '' ? $m[4] : null));
        }, $t);
        if ($this->refs !== []) {
            $t = (string) preg_replace_callback('~\[((?:[^\[\]]|\[[^\]]*\])+)\](?:\[([^\]]*)\])?~', function ($m) {
                $label = self::label(($m[2] ?? '') !== '' ? $m[2] : $m[1]);
                if (!isset($this->refs[$label])) {
                    return $m[0];
                }
                [$url, $title] = $this->refs[$label];
                return $this->link($m[1], $url, $title);
            }, $t);
        }

        // What is left is text: escape it (entity references kept), then emphasis.
        $t = (string) preg_replace('~&(?!(?:[A-Za-z][A-Za-z0-9]{1,31}|#[0-9]{1,7}|#[xX][0-9a-fA-F]{1,6});)~', '&amp;', $t);
        $t = str_replace(['<', '>'], ['&lt;', '&gt;'], $t);
        if ($autolink) {
            $t = (string) preg_replace_callback('~(?<![\w/&;=])((?:https?://|www\.)[^\s<\x01\x02]*[^\s<\x01\x02.,:;"\')\]!?*_\~])~', function ($m) {
                $url = str_starts_with($m[1], 'www.') ? 'http://' . $m[1] : $m[1];
                return $this->token('<a href="' . str_replace('"', '&quot;', $url) . '">' . $m[1] . '</a>');
            }, $t);
        }
        $t = self::emphasis($t);
        $t = (string) preg_replace('~[ \t]*\n[ \t]*~', ' ', $t);
        $t = str_replace("\x03", '<br>', $t);

        // Tokens may hold tokens (links around code): restore until none is left.
        for ($k = 0; $k < 5 && str_contains($t, "\x01"); $k++) {
            $t = (string) preg_replace_callback('~\x01(\d+)\x02~', fn ($m) => $this->tokens[(int) $m[1]] ?? '', $t);
        }
        $this->tokens = $saved;
        return BasicHtml::trimRich(trim($t));
    }

    /** One inline HTML tag as rich text keeps it: b → strong, i → em, span dropped, known attributes only. */
    private static function phrasingTag(string $tagHtml, string $tag): string
    {
        $tag = ['b' => 'strong', 'i' => 'em'][$tag] ?? $tag;
        if ($tag === 'span') {
            return '';
        }
        if (str_starts_with($tagHtml, '</')) {
            return in_array($tag, ['br', 'img'], true) ? '' : '</' . $tag . '>';
        }
        $attrs = '';
        if (preg_match_all('~([A-Za-z_:][\w:.-]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))~', $tagHtml, $mm, PREG_SET_ORDER)) {
            foreach ($mm as $a) {
                $name = strtolower($a[1]);
                if (in_array($name, BasicHtml::PHRASING[$tag] ?? [], true)) {
                    $v = $a[3] !== '' ? $a[3] : (($a[4] ?? '') !== '' ? $a[4] : ($a[5] ?? ''));
                    $attrs .= ' ' . $name . '="' . htmlspecialchars(html_entity_decode($v, ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8') . '"';
                }
            }
        }
        return '<' . $tag . $attrs . '>';
    }

    private function link(string $text, string $url, ?string $title): string
    {
        $inner = $this->inlineNested($text);
        $a = '<a href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8', false) . '"' . ($title !== null ? ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8', false) . '"' : '') . '>';
        return $this->token($a . $inner . '</a>');
    }

    /** inline() of a link's text, without bare-URL links, keeping this run's tokens. */
    private function inlineNested(string $text): string
    {
        $tokens = $this->tokens;
        // Tokens already placed in the text (code spans) are resolved first: inline() starts a new table.
        $text = (string) preg_replace_callback('~\x01(\d+)\x02~', fn ($m) => "\x04" . $m[1] . "\x05", $text);
        $html = $this->inline($text, false);
        $this->tokens = $tokens;
        return (string) preg_replace_callback('~\x04(\d+)\x05~', fn ($m) => $tokens[(int) $m[1]] ?? '', $html);
    }

    private function token(string $html): string
    {
        $this->tokens[] = $html;
        return "\x01" . (count($this->tokens) - 1) . "\x02";
    }

    private static function unescape(string $s): string
    {
        return (string) preg_replace('~\\\\([!"#$%&\'()*+,\-./:;<=>?@\[\\\\\]^_`{|}\~])~', '$1', $s);
    }

    /** Strong, emphasis and strikethrough on escaped text with tokens. */
    private static function emphasis(string $t): string
    {
        $rules = [
            ['~(?<![\\\\*])\*\*\*(?=\S)(.+?)(?<=\S)\*\*\*(?!\*)~s', '<em><strong>$1</strong></em>'],
            ['~(?<![\w_])___(?=\S)(.+?)(?<=\S)___(?![\w_])~s', '<em><strong>$1</strong></em>'],
            ['~(?<!\*)\*\*(?=\S)(.+?)(?<=\S)\*\*(?!\*)~s', '<strong>$1</strong>'],
            ['~(?<![\w_])__(?=\S)(.+?)(?<=\S)__(?![\w_])~s', '<strong>$1</strong>'],
            ['~(?<!\*)\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?!\*)~s', '<em>$1</em>'],
            ['~(?<![\w_])_(?=[^\s_])(.+?)(?<=[^\s_])_(?![\w_])~s', '<em>$1</em>'],
            ['~(?<!\~)\~\~(?=\S)(.+?)(?<=\S)\~\~(?!\~)~s', '<s>$1</s>'],
        ];
        foreach ($rules as [$re, $rep]) {
            $prev = null;
            while ($prev !== $t) {
                $prev = $t;
                $t = (string) preg_replace($re, $rep, $t);
            }
        }
        return $t;
    }
}
