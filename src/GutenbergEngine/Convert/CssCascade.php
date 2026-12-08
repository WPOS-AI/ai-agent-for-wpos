<?php
/**
 * A deliberately small CSS cascade for the HTML converter (03 §9): a stylesheet parser, selector matching
 * with specificity, and per-element computed declarations. What is supported (anything else is skipped and
 * counted in `skipped`):
 *
 * - Sources: `<style>` elements and the `css` input (in that order, as one sheet), then each element's
 *   `style` attribute (highest specificity). `!important` wins over normal declarations, then specificity,
 *   then source order (CSS Cascade 4, without origins or layers; `@layer` blocks are read as plain rules).
 * - At-rules: `@media` is evaluated for a 1440px-wide desktop screen (`screen`, `all`, `min-width` ≤ 1440,
 *   `max-width` ≥ 1440 apply; print, `prefers-*`, `orientation` and narrower `max-width` queries do not, and
 *   are listed in `responsive` so the loss is reported); `@supports` and `@layer` contents apply; `@import`,
 *   `@font-face`, `@keyframes`, `@page`, `@charset`, `@property` are ignored.
 * - Selectors: type, universal, `.class`, `#id`, `[attr]`, `[attr=v]`, `~=`, `|=`, `^=`, `$=`, `*=` (with `i`),
 *   descendant, child `>`, adjacent `+`, sibling `~`, comma lists, `:first-child`, `:last-child`,
 *   `:only-child`, `:first-of-type`, `:last-of-type`, `:nth-child(an+b|odd|even)`, `:not(<compound list>)`,
 *   `:is()`/`:where()` (`:where` with zero specificity), `:root`. State pseudo-classes (`:hover`, `:focus`,
 *   `:focus-visible`, `:focus-within`, `:active`, `:visited`) and pseudo-elements (`::before`, `::after`, …)
 *   match the element and put the declarations under that state (`states()`), not into the computed values.
 * - Custom properties: `--*` are inherited down the tree; `var(--x, fallback)` is substituted (nested,
 *   cycles become the fallback or are dropped).
 * - Shorthands expanded so later longhands override them in order: `margin`, `padding`, `inset`,
 *   `border`, `border-<side>`, `border-width|style|color`, `border-radius` (to corners), `background`
 *   (color, image, size, position, repeat), `gap`, `flex`, `flex-flow`, `place-items`, `place-content`,
 *   `font` (style, weight, size, line-height, family), `grid-column`/`grid-row` kept as given.
 * - Not computed: inheritance of ordinary properties (the converter asks for `inherited()` where it needs
 *   it: text-align, color), `em`/`%` resolution, `calc()` (kept as raw text).
 *
 * Owner: GB-HTML. Spec: 03 §9.
 *
 * @package WPOS\GutenbergEngine\Convert
 */

namespace WPOS\GutenbergEngine\Convert;

defined('ABSPATH') || exit;

final class CssCascade
{
    /** The desktop viewport media queries are evaluated against. */
    public const VIEWPORT = 1440;

    public const STATE_PSEUDOS = ['hover', 'focus', 'focus-visible', 'focus-within', 'active', 'visited'];

    private const IGNORED_AT = ['import', 'font-face', 'keyframes', '-webkit-keyframes', 'page', 'charset', 'property', 'namespace', 'counter-style', 'font-feature-values', 'viewport'];

    /** @var list<array{sel:array,spec:array{0:int,1:int,2:int},order:int,decls:list<array{0:string,1:string,2:bool}>,state:?string,text:string}> */
    private array $rules = [];

    /** @var array<int, array<string,string>> computed longhands per node */
    private array $computed = [];

    /** @var array<int, array<string, array<string,string>>> state => longhands per node */
    private array $states = [];

    /** @var array<int, array<string,string>> custom properties per node (inherited) */
    private array $vars = [];

    /** Media queries that did not apply (reported as responsive rules not converted). @var list<string> */
    public array $responsive = [];

    /** Selectors outside the subset. @var list<string> */
    public array $skipped = [];

    /** Elements whose style attribute or a rule set a property, by property (statistics for the report). */
    public int $ruleCount = 0;

    public function __construct(private readonly HtmlDom $dom, string $css)
    {
        $this->parseSheet(self::stripComments($css));
        $this->ruleCount = count($this->rules);
        $this->cascade(HtmlDom::ROOT, []);
    }

    /** @return array<string,string> computed longhand declarations of one element (not inherited ones) */
    public function computed(int $id): array
    {
        return $this->computed[$id] ?? [];
    }

    /** @return array<string, array<string,string>> declarations under a state or pseudo-element (`:hover`, `::before`) */
    public function states(int $id): array
    {
        return $this->states[$id] ?? [];
    }

    /** The value of an inherited property: the element's own, else its nearest ancestor's. */
    public function inherited(int $id, string $prop): ?string
    {
        for ($n = $id; $n !== null; $n = $this->dom->parent($n)) {
            if (isset($this->computed[$n][$prop])) {
                return $this->computed[$n][$prop];
            }
        }
        return null;
    }

    // ------------------------------------------------------------------
    // Pure static helpers
    // ------------------------------------------------------------------

    public static function stripComments(string $css): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', $css);
    }

    /**
     * Declarations of a block body: [prop, value, important] in order.
     *
     * @return list<array{0:string,1:string,2:bool}>
     */
    public static function declarations(string $body): array
    {
        $out = [];
        foreach (self::splitTop($body, ';') as $decl) {
            $c = strpos($decl, ':');
            if ($c === false) {
                continue;
            }
            $prop = strtolower(trim(substr($decl, 0, $c)));
            $value = trim(substr($decl, $c + 1));
            if ($prop === '' || $value === '' || preg_match('/^-?-?[a-z][a-z0-9-]*$/i', $prop) !== 1) {
                continue;
            }
            $important = false;
            if (preg_match('/!\s*important\s*$/i', $value) === 1) {
                $important = true;
                $value = trim((string) preg_replace('/!\s*important\s*$/i', '', $value));
            }
            $out[] = [str_starts_with($prop, '--') ? trim(substr($decl, 0, $c)) : $prop, $value, $important];
        }
        return $out;
    }

    /**
     * Split at a top-level separator (outside parentheses, brackets and quotes).
     *
     * @return list<string>
     */
    public static function splitTop(string $s, string $sep): array
    {
        $out = [];
        $depth = 0;
        $quote = null;
        $cur = '';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $ch = $s[$i];
            if ($quote !== null) {
                $cur .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $cur .= $s[++$i];
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
            } elseif ($ch === '(' || $ch === '[') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']') {
                $depth = max(0, $depth - 1);
            } elseif ($depth === 0 && ($sep === ' ' ? ctype_space($ch) : $ch === $sep)) {
                if (trim($cur) !== '') {
                    $out[] = trim($cur);
                }
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        if (trim($cur) !== '') {
            $out[] = trim($cur);
        }
        return $out;
    }

    /** Whether a media query list applies to the desktop viewport. */
    public static function mediaApplies(string $query): bool
    {
        $any = false;
        foreach (self::splitTop(strtolower($query), ',') as $q) {
            $q = trim($q);
            if ($q === '') {
                continue;
            }
            $ok = true;
            if (preg_match('/^\s*not\b/', $q) === 1 || preg_match('/\b(print|speech)\b/', $q) === 1) {
                $ok = false;
            }
            if (preg_match_all('/\(\s*([a-z-]+)\s*(?::\s*([^)]+))?\)/', $q, $m, PREG_SET_ORDER)) {
                foreach ($m as $f) {
                    $feature = $f[1];
                    $px = isset($f[2]) ? self::lengthPx(trim($f[2])) : null;
                    if ($feature === 'min-width' && ($px === null || $px > self::VIEWPORT)) {
                        $ok = false;
                    } elseif ($feature === 'max-width' && ($px === null || $px < self::VIEWPORT)) {
                        $ok = false;
                    } elseif (!in_array($feature, ['min-width', 'max-width', 'hover', 'pointer', 'any-hover', 'any-pointer', 'min-resolution', 'color'], true)) {
                        $ok = false;
                    }
                }
            }
            // Width range syntax (width >= 768px) and (width < 1024px).
            if (preg_match_all('/\(\s*width\s*(>=|<=|>|<)\s*([0-9.]+[a-z]*)\s*\)/', $q, $r, PREG_SET_ORDER)) {
                foreach ($r as $f) {
                    $px = self::lengthPx($f[2]);
                    $v = self::VIEWPORT;
                    $ok = $ok && $px !== null && match ($f[1]) {
                        '>=' => $v >= $px, '>' => $v > $px, '<=' => $v <= $px, '<' => $v < $px,
                    };
                }
            }
            $any = $any || $ok;
        }
        return $any;
    }

    /** A CSS length in px (px, rem/em at 16px, plain 0), else null. */
    public static function lengthPx(string $v): ?float
    {
        $v = strtolower(trim($v));
        if (preg_match('/^(-?[0-9]*\.?[0-9]+)(px|rem|em)?$/', $v, $m) !== 1) {
            return null;
        }
        $n = (float) $m[1];
        $unit = $m[2] ?? '';
        if ($unit === '' && $n != 0.0) {
            return null;
        }
        return in_array($unit, ['rem', 'em'], true) ? $n * 16 : $n;
    }

    /**
     * Longhands of one declaration.
     *
     * @return array<string,string>
     */
    public static function expand(string $prop, string $value): array
    {
        $sides = ['top', 'right', 'bottom', 'left'];
        switch ($prop) {
            case 'margin':
            case 'padding':
            case 'inset':
                $box = self::box($value);
                if ($box === null) {
                    return [];
                }
                $out = [];
                foreach ($sides as $k => $s) {
                    $out[$prop === 'inset' ? $s : "{$prop}-{$s}"] = $box[$k];
                }
                return $out;
            case 'border-width':
            case 'border-style':
            case 'border-color':
                $box = self::box($value);
                if ($box === null) {
                    return [];
                }
                $kind = substr($prop, 7);
                $out = [];
                foreach ($sides as $k => $s) {
                    $out["border-{$s}-{$kind}"] = $box[$k];
                }
                return $out;
            case 'border':
            case 'border-top':
            case 'border-right':
            case 'border-bottom':
            case 'border-left':
                $parts = self::borderParts($value);
                $out = [];
                foreach ($prop === 'border' ? $sides : [substr($prop, 7)] as $s) {
                    foreach ($parts as $k => $v) {
                        $out["border-{$s}-{$k}"] = $v;
                    }
                }
                return $out;
            case 'border-radius':
                $slash = self::splitTop($value, '/');
                $box = self::box($slash[0] ?? $value);
                if ($box === null) {
                    return [];
                }
                return ['border-top-left-radius' => $box[0], 'border-top-right-radius' => $box[1], 'border-bottom-right-radius' => $box[2], 'border-bottom-left-radius' => $box[3]];
            case 'background':
                return self::background($value);
            case 'gap':
            case 'grid-gap':
                $p = self::splitTop($value, ' ');
                return ['row-gap' => $p[0] ?? $value, 'column-gap' => $p[1] ?? ($p[0] ?? $value)];
            case 'grid-row-gap':
                return ['row-gap' => $value];
            case 'grid-column-gap':
                return ['column-gap' => $value];
            case 'flex':
                $p = self::splitTop($value, ' ');
                if ($value === 'none') {
                    return ['flex-grow' => '0', 'flex-shrink' => '0', 'flex-basis' => 'auto'];
                }
                if ($value === 'auto') {
                    return ['flex-grow' => '1', 'flex-shrink' => '1', 'flex-basis' => 'auto'];
                }
                if (count($p) === 1) {
                    return is_numeric($p[0]) ? ['flex-grow' => $p[0], 'flex-shrink' => '1', 'flex-basis' => '0%'] : ['flex-grow' => '1', 'flex-shrink' => '1', 'flex-basis' => $p[0]];
                }
                if (count($p) === 2) {
                    return is_numeric($p[1]) ? ['flex-grow' => $p[0], 'flex-shrink' => $p[1], 'flex-basis' => '0%'] : ['flex-grow' => $p[0], 'flex-shrink' => '1', 'flex-basis' => $p[1]];
                }
                return ['flex-grow' => $p[0], 'flex-shrink' => $p[1], 'flex-basis' => $p[2]];
            case 'flex-flow':
                $out = [];
                foreach (self::splitTop($value, ' ') as $t) {
                    if (in_array($t, ['row', 'row-reverse', 'column', 'column-reverse'], true)) {
                        $out['flex-direction'] = $t;
                    } else {
                        $out['flex-wrap'] = $t;
                    }
                }
                return $out;
            case 'place-items':
                $p = self::splitTop($value, ' ');
                return ['align-items' => $p[0] ?? $value, 'justify-items' => $p[1] ?? ($p[0] ?? $value)];
            case 'place-content':
                $p = self::splitTop($value, ' ');
                return ['align-content' => $p[0] ?? $value, 'justify-content' => $p[1] ?? ($p[0] ?? $value)];
            case 'font':
                return self::font($value);
        }
        return [$prop => $value];
    }

    /** @return list<string>|null a 1–4 value box as [top, right, bottom, left] */
    private static function box(string $value): ?array
    {
        $p = self::splitTop($value, ' ');
        return match (count($p)) {
            1 => [$p[0], $p[0], $p[0], $p[0]],
            2 => [$p[0], $p[1], $p[0], $p[1]],
            3 => [$p[0], $p[1], $p[2], $p[1]],
            4 => [$p[0], $p[1], $p[2], $p[3]],
            default => null,
        };
    }

    /** @return array<string,string> width, style, color of a border shorthand */
    private static function borderParts(string $value): array
    {
        if (in_array(strtolower(trim($value)), ['none', '0', 'hidden'], true)) {
            return ['width' => '0', 'style' => 'none'];
        }
        $out = [];
        foreach (self::splitTop($value, ' ') as $t) {
            $l = strtolower($t);
            if (in_array($l, ['none', 'hidden', 'dotted', 'dashed', 'solid', 'double', 'groove', 'ridge', 'inset', 'outset'], true)) {
                $out['style'] = $l;
            } elseif (preg_match('/^(-?[0-9.]+[a-z%]*|thin|medium|thick)$/', $l) === 1) {
                $out['width'] = $t;
            } else {
                $out['color'] = $t;
            }
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function background(string $value): array
    {
        $layers = self::splitTop($value, ',');
        $images = [];
        $color = null;
        $size = null;
        $position = null;
        $repeat = null;
        foreach ($layers as $layer) {
            $img = null;
            foreach (self::splitTop($layer, ' ') as $t) {
                $l = strtolower($t);
                if (preg_match('/^(url|linear-gradient|radial-gradient|conic-gradient|repeating-linear-gradient|repeating-radial-gradient|image-set|-webkit-[a-z-]*gradient)\(/', $l) === 1) {
                    $img = $t;
                } elseif (in_array($l, ['cover', 'contain'], true)) {
                    $size = $l;
                } elseif (in_array($l, ['no-repeat', 'repeat', 'repeat-x', 'repeat-y', 'space', 'round'], true)) {
                    $repeat = $l;
                } elseif (in_array($l, ['center', 'top', 'bottom', 'left', 'right'], true) || preg_match('/^-?[0-9.]+%$/', $l) === 1) {
                    $position = trim(($position ?? '') . ' ' . $l);
                } elseif (in_array($l, ['fixed', 'scroll', 'local', 'border-box', 'padding-box', 'content-box', 'none', '/'], true)) {
                    continue;
                } elseif (str_contains($l, '/')) {
                    $size = trim(explode('/', $l, 2)[1]) ?: $size;
                } else {
                    $color = $t;
                }
            }
            if ($img !== null) {
                $images[] = $img;
            }
        }
        $out = ['background-color' => $color ?? 'transparent', 'background-image' => $images === [] ? 'none' : implode(', ', $images)];
        if ($size !== null) {
            $out['background-size'] = $size;
        }
        if ($position !== null) {
            $out['background-position'] = $position;
        }
        if ($repeat !== null) {
            $out['background-repeat'] = $repeat;
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function font(string $value): array
    {
        // [style] [variant] [weight] size[/line-height] family
        if (preg_match('/^(.*?)(-?[0-9.]+(?:px|rem|em|%|pt|vw|vh)|xx-small|x-small|small|medium|large|x-large|xx-large|smaller|larger)(?:\s*\/\s*([^\s]+))?\s+(.+)$/i', trim($value), $m) !== 1) {
            return [];
        }
        $out = ['font-size' => $m[2], 'font-family' => trim($m[4])];
        if (($m[3] ?? '') !== '') {
            $out['line-height'] = $m[3];
        }
        foreach (self::splitTop(trim($m[1]), ' ') as $t) {
            $l = strtolower($t);
            if (in_array($l, ['italic', 'oblique'], true)) {
                $out['font-style'] = $l;
            } elseif (preg_match('/^([1-9]00|bold|bolder|lighter)$/', $l) === 1) {
                $out['font-weight'] = $l;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Sheet
    // ------------------------------------------------------------------

    private function parseSheet(string $css, int $depth = 0): void
    {
        $len = strlen($css);
        $i = 0;
        while ($i < $len) {
            $open = $this->nextBrace($css, $i);
            if ($open === null) {
                return;
            }
            $prelude = trim(substr($css, $i, $open - $i));
            $close = $this->matchingBrace($css, $open);
            $body = substr($css, $open + 1, $close - $open - 1);
            $i = $close + 1;
            // A statement at-rule (@import …;) before the block: drop everything up to its semicolon.
            while (str_starts_with($prelude, '@') && ($semi = strpos($prelude, ';')) !== false) {
                $prelude = trim(substr($prelude, $semi + 1));
            }
            if (str_starts_with($prelude, '@')) {
                if (preg_match('/^@([a-z-]+)\s*(.*)$/is', $prelude, $m) !== 1) {
                    continue;
                }
                $name = strtolower($m[1]);
                if ($name === 'media') {
                    if (self::mediaApplies($m[2])) {
                        $this->parseSheet($body, $depth + 1);
                    } else {
                        $this->responsive[] = '@media ' . trim($m[2]);
                    }
                } elseif (in_array($name, ['supports', 'layer', 'document', 'container', 'scope'], true)) {
                    $this->parseSheet($body, $depth + 1);
                }
                // IGNORED_AT and unknown at-rules: skipped.
                continue;
            }
            $decls = self::declarations($body);
            if ($decls === []) {
                continue;
            }
            foreach (self::splitTop($prelude, ',') as $selText) {
                $sel = self::parseSelector($selText);
                if ($sel === null) {
                    $this->skipped[] = $selText;
                    continue;
                }
                $this->rules[] = ['sel' => $sel['parts'], 'spec' => $sel['spec'], 'order' => count($this->rules), 'decls' => $decls, 'state' => $sel['state'], 'text' => $selText];
            }
        }
    }

    private function nextBrace(string $css, int $from): ?int
    {
        $quote = null;
        $len = strlen($css);
        for ($i = $from; $i < $len; $i++) {
            $ch = $css[$i];
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
            } elseif ($ch === '{') {
                return $i;
            }
        }
        return null;
    }

    private function matchingBrace(string $css, int $open): int
    {
        $depth = 0;
        $quote = null;
        $len = strlen($css);
        for ($i = $open; $i < $len; $i++) {
            $ch = $css[$i];
            if ($quote !== null) {
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
            } elseif ($ch === '{') {
                $depth++;
            } elseif ($ch === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return $len;
    }

    // ------------------------------------------------------------------
    // Selectors
    // ------------------------------------------------------------------

    /**
     * A complex selector as compounds right to left with their combinators, its specificity and its state.
     *
     * @return array{parts:list<array{0:array,1:?string}>,spec:array{0:int,1:int,2:int},state:?string}|null
     */
    public static function parseSelector(string $text): ?array
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        // Tokenize into compounds and combinators at the top level.
        $tokens = [];
        $cur = '';
        $depth = 0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($ch === '(' || $ch === '[') {
                $depth++;
            } elseif ($ch === ')' || $ch === ']') {
                $depth--;
            }
            if ($depth === 0 && ($ch === '>' || $ch === '+' || $ch === '~' || ctype_space($ch))) {
                if ($cur !== '') {
                    $tokens[] = $cur;
                    $cur = '';
                }
                if (!ctype_space($ch)) {
                    $tokens[] = $ch;
                } elseif (end($tokens) !== false && !in_array(end($tokens), ['>', '+', '~', ' '], true)) {
                    $tokens[] = ' ';
                }
                continue;
            }
            $cur .= $ch;
        }
        if ($cur !== '') {
            $tokens[] = $cur;
        }
        // Collapse "a ' ' > b" into "a > b".
        $clean = [];
        foreach ($tokens as $t) {
            if (in_array($t, ['>', '+', '~'], true) && end($clean) === ' ') {
                array_pop($clean);
            }
            if ($t === ' ' && in_array(end($clean), ['>', '+', '~'], true)) {
                continue;
            }
            $clean[] = $t;
        }
        if ($clean !== [] && end($clean) === ' ') {
            array_pop($clean);
        }

        $parts = [];
        $spec = [0, 0, 0];
        $state = null;
        $comb = null;
        foreach ($clean as $k => $t) {
            if (in_array($t, ['>', '+', '~', ' '], true)) {
                $comb = $t;
                continue;
            }
            $compound = self::parseCompound($t, $spec, $state, $k === count($clean) - 1);
            if ($compound === null) {
                return null;
            }
            $parts[] = [$compound, $comb];
            $comb = null;
        }
        if ($parts === []) {
            return null;
        }
        // Right to left: the subject first, each entry's combinator links it to the next (to the left).
        $out = [];
        for ($i = count($parts) - 1; $i >= 0; $i--) {
            $out[] = [$parts[$i][0], $parts[$i][1]];
        }
        return ['parts' => $out, 'spec' => $spec, 'state' => $state];
    }

    /**
     * @param array{0:int,1:int,2:int} $spec
     * @return array<string,mixed>|null
     */
    private static function parseCompound(string $t, array &$spec, ?string &$state, bool $subject): ?array
    {
        $c = ['tag' => null, 'id' => null, 'classes' => [], 'attrs' => [], 'pseudo' => []];
        $re = '/\G(?:(?<tag>\*|[a-zA-Z][a-zA-Z0-9-]*)|\#(?<id>[\w-]+)|\.(?<class>[\w-]+)|\[(?<attr>[^\]]+)\]|(?<pe>::[a-zA-Z-]+(?:\([^)]*\))?)|:(?<pc>[a-zA-Z-]+)(?:\((?<arg>(?:[^()]|\([^()]*\))*)\))?)/';
        $pos = 0;
        $len = strlen($t);
        while ($pos < $len) {
            if (preg_match($re, $t, $m, 0, $pos) !== 1 || $m[0] === '') {
                return null;
            }
            $pos += strlen($m[0]);
            if (($m['tag'] ?? '') !== '') {
                if ($m['tag'] !== '*') {
                    $c['tag'] = strtolower($m['tag']);
                    $spec[2]++;
                }
            } elseif (($m['id'] ?? '') !== '') {
                $c['id'] = $m['id'];
                $spec[0]++;
            } elseif (($m['class'] ?? '') !== '') {
                $c['classes'][] = $m['class'];
                $spec[1]++;
            } elseif (($m['attr'] ?? '') !== '') {
                if (preg_match('/^\s*([\w-]+)\s*(?:([~|^$*]?=)\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s]+?))\s*(i)?)?\s*$/', $m['attr'], $a) !== 1) {
                    return null;
                }
                $val = ($a[3] ?? '') !== '' ? $a[3] : (($a[4] ?? '') !== '' ? $a[4] : ($a[5] ?? ''));
                $c['attrs'][] = [strtolower($a[1]), $a[2] ?? '', $val, ($a[6] ?? '') === 'i'];
                $spec[1]++;
            } elseif (($m['pe'] ?? '') !== '') {
                // A pseudo-element: only on the subject compound.
                if (!$subject) {
                    return null;
                }
                $state = strtolower((string) preg_replace('/\(.*$/', '', $m['pe']));
                $spec[2]++;
            } else {
                $pc = strtolower($m['pc']);
                $arg = $m['arg'] ?? null;
                if (in_array($pc, ['before', 'after', 'first-line', 'first-letter'], true)) {
                    if (!$subject) {
                        return null;
                    }
                    $state = '::' . $pc;
                    $spec[2]++;
                    continue;
                }
                if (in_array($pc, self::STATE_PSEUDOS, true)) {
                    // State on the subject (a:hover) or an ancestor (.card:hover .title): the rule is state CSS.
                    $state ??= ':' . $pc;
                    $spec[1]++;
                    continue;
                }
                switch ($pc) {
                    case 'first-child':
                    case 'last-child':
                    case 'only-child':
                    case 'first-of-type':
                    case 'last-of-type':
                    case 'root':
                    case 'empty':
                        $c['pseudo'][] = [$pc, null];
                        $spec[1]++;
                        break;
                    case 'nth-child':
                    case 'nth-of-type':
                    case 'nth-last-child':
                        $ab = self::nth((string) $arg);
                        if ($ab === null) {
                            return null;
                        }
                        $c['pseudo'][] = [$pc, $ab];
                        $spec[1]++;
                        break;
                    case 'not':
                    case 'is':
                    case 'where':
                    case 'matches':
                        $alts = [];
                        $max = [0, 0, 0];
                        foreach (self::splitTop((string) $arg, ',') as $alt) {
                            $sub = self::parseSelector($alt);
                            if ($sub === null || $sub['state'] !== null) {
                                return null;
                            }
                            $alts[] = $sub['parts'];
                            if ($sub['spec'] > $max) {
                                $max = $sub['spec'];
                            }
                        }
                        $c['pseudo'][] = [$pc === 'not' ? 'not' : 'is', $alts];
                        if ($pc !== 'where') {
                            $spec = [$spec[0] + $max[0], $spec[1] + $max[1], $spec[2] + $max[2]];
                        }
                        break;
                    default:
                        return null;
                }
            }
        }
        return $c;
    }

    /** @return array{0:int,1:int}|null an+b */
    private static function nth(string $arg): ?array
    {
        $a = strtolower(str_replace(' ', '', $arg));
        if ($a === 'odd') {
            return [2, 1];
        }
        if ($a === 'even') {
            return [2, 0];
        }
        if (preg_match('/^([+-]?\d*)n([+-]\d+)?$/', $a, $m) === 1) {
            $n = $m[1] === '' || $m[1] === '+' ? 1 : ($m[1] === '-' ? -1 : (int) $m[1]);
            return [$n, (int) ($m[2] ?? 0)];
        }
        if (preg_match('/^[+-]?\d+$/', $a) === 1) {
            return [0, (int) $a];
        }
        return null;
    }

    /** @param list<array{0:array,1:?string}> $parts right to left */
    public function matches(int $id, array $parts, int $k = 0): bool
    {
        if (!$this->matchesCompound($id, $parts[$k][0])) {
            return false;
        }
        if ($k === count($parts) - 1) {
            return true;
        }
        $comb = $parts[$k][1] ?? ' ';
        switch ($comb) {
            case '>':
                $p = $this->dom->parent($id);
                return $p !== null && $p !== HtmlDom::ROOT && $this->matches($p, $parts, $k + 1);
            case '+':
                $s = $this->previousElement($id);
                return $s !== null && $this->matches($s, $parts, $k + 1);
            case '~':
                for ($s = $this->previousElement($id); $s !== null; $s = $this->previousElement($s)) {
                    if ($this->matches($s, $parts, $k + 1)) {
                        return true;
                    }
                }
                return false;
            default:
                for ($p = $this->dom->parent($id); $p !== null && $p !== HtmlDom::ROOT; $p = $this->dom->parent($p)) {
                    if ($this->matches($p, $parts, $k + 1)) {
                        return true;
                    }
                }
                // html and body are the root: `body .x`, `html body .x` match top-level elements.
                return $this->rootMatches($parts, $k + 1);
        }
    }

    /** `html`, `body` and `:root` compounds match the (implicit) root. */
    private function rootMatches(array $parts, int $k): bool
    {
        for (; $k < count($parts); $k++) {
            $c = $parts[$k][0];
            $isRoot = in_array($c['tag'], ['html', 'body'], true) || (count($c['pseudo']) === 1 && $c['pseudo'][0][0] === 'root');
            if (!$isRoot || $c['classes'] !== [] || $c['id'] !== null || $c['attrs'] !== []) {
                return false;
            }
        }
        return true;
    }

    private function previousElement(int $id): ?int
    {
        $p = $this->dom->parent($id);
        if ($p === null) {
            return null;
        }
        $sibs = $this->dom->elementChildren($p);
        $i = array_search($id, $sibs, true);
        return $i === false || $i === 0 ? null : $sibs[$i - 1];
    }

    /** @param array<string,mixed> $c */
    private function matchesCompound(int $id, array $c): bool
    {
        $tag = $this->dom->tag($id);
        if ($tag === '#text' || $tag === '#root') {
            return false;
        }
        if ($c['tag'] !== null && $c['tag'] !== $tag) {
            return false;
        }
        if ($c['id'] !== null && $this->dom->attr($id, 'id') !== $c['id']) {
            return false;
        }
        if ($c['classes'] !== []) {
            $classes = $this->dom->classes($id);
            foreach ($c['classes'] as $cls) {
                if (!in_array($cls, $classes, true)) {
                    return false;
                }
            }
        }
        foreach ($c['attrs'] as [$name, $op, $val, $ci]) {
            $have = $this->dom->attr($id, $name);
            if ($have === null) {
                return false;
            }
            if ($op === '') {
                continue;
            }
            $h = $have === true ? '' : $have;
            if ($ci) {
                $h = strtolower($h);
                $val = strtolower($val);
            }
            $ok = match ($op) {
                '=' => $h === $val,
                '~=' => in_array($val, preg_split('/\s+/', $h) ?: [], true),
                '|=' => $h === $val || str_starts_with($h, $val . '-'),
                '^=' => $val !== '' && str_starts_with($h, $val),
                '$=' => $val !== '' && str_ends_with($h, $val),
                '*=' => $val !== '' && str_contains($h, $val),
                default => false,
            };
            if (!$ok) {
                return false;
            }
        }
        foreach ($c['pseudo'] as [$name, $arg]) {
            if (!$this->matchesPseudo($id, $name, $arg)) {
                return false;
            }
        }
        return true;
    }

    private function matchesPseudo(int $id, string $name, $arg): bool
    {
        $p = $this->dom->parent($id);
        $sibs = $p === null ? [$id] : $this->dom->elementChildren($p);
        $i = (int) array_search($id, $sibs, true);
        $tag = $this->dom->tag($id);
        $ofType = array_values(array_filter($sibs, fn (int $s): bool => $this->dom->tag($s) === $tag));
        $j = (int) array_search($id, $ofType, true);
        switch ($name) {
            case 'first-child':
                return $i === 0;
            case 'last-child':
                return $i === count($sibs) - 1;
            case 'only-child':
                return count($sibs) === 1;
            case 'first-of-type':
                return $j === 0;
            case 'last-of-type':
                return $j === count($ofType) - 1;
            case 'root':
                return false;
            case 'empty':
                return $this->dom->children($id) === [];
            case 'nth-child':
            case 'nth-of-type':
            case 'nth-last-child':
                $pos = match ($name) {
                    'nth-child' => $i + 1,
                    'nth-of-type' => $j + 1,
                    default => count($sibs) - $i,
                };
                [$a, $b] = $arg;
                if ($a === 0) {
                    return $pos === $b;
                }
                $n = ($pos - $b) / $a;
                return $n >= 0 && floor($n) == $n;
            case 'not':
                foreach ($arg as $parts) {
                    if ($this->matches($id, $parts)) {
                        return false;
                    }
                }
                return true;
            case 'is':
                foreach ($arg as $parts) {
                    if ($this->matches($id, $parts)) {
                        return true;
                    }
                }
                return false;
        }
        return false;
    }

    // ------------------------------------------------------------------
    // Cascade
    // ------------------------------------------------------------------

    /** @param array<string,string> $inheritedVars */
    private function cascade(int $id, array $inheritedVars): void
    {
        $tag = $this->dom->tag($id);
        if ($id !== HtmlDom::ROOT && $tag !== '#text') {
            $entries = [];
            foreach ($this->rules as $r) {
                if ($this->matches($id, $r['sel'])) {
                    foreach ($r['decls'] as $n => $d) {
                        $entries[] = ['d' => $d, 'key' => [$d[2] ? 1 : 0, 0, $r['spec'][0], $r['spec'][1], $r['spec'][2], $r['order'], $n], 'state' => $r['state']];
                    }
                }
            }
            $inline = $this->dom->attr($id, 'style');
            if (is_string($inline)) {
                foreach (self::declarations($inline) as $n => $d) {
                    $entries[] = ['d' => $d, 'key' => [$d[2] ? 1 : 0, 1, 0, 0, 0, PHP_INT_MAX, $n], 'state' => null];
                }
            }
            usort($entries, static fn (array $x, array $y): int => $x['key'] <=> $y['key']);

            $vars = $inheritedVars;
            foreach ($entries as $e) {
                if ($e['state'] === null && str_starts_with($e['d'][0], '--')) {
                    $vars[$e['d'][0]] = $e['d'][1];
                }
            }
            $computed = [];
            $states = [];
            foreach ($entries as $e) {
                [$prop, $value] = $e['d'];
                if (str_starts_with($prop, '--')) {
                    continue;
                }
                $value = self::substitute($value, $vars);
                if ($value === null) {
                    continue;
                }
                foreach (self::expand($prop, $value) as $lp => $lv) {
                    if ($e['state'] === null) {
                        $computed[$lp] = $lv;
                    } else {
                        $states[$e['state']][$lp] = $lv;
                    }
                }
            }
            $this->computed[$id] = $computed;
            if ($states !== []) {
                $this->states[$id] = $states;
            }
            $this->vars[$id] = $vars;
            $inheritedVars = $vars;
        } elseif ($id === HtmlDom::ROOT) {
            // :root, html and body custom properties and declarations feed the whole tree.
            foreach ($this->rules as $r) {
                if ($r['state'] === null && $this->rootMatches($r['sel'], 0)) {
                    foreach ($r['decls'] as $d) {
                        if (str_starts_with($d[0], '--')) {
                            $inheritedVars[$d[0]] = $d[1];
                        }
                    }
                }
            }
            $this->vars[$id] = $inheritedVars;
        }
        foreach ($this->dom->children($id) as $c) {
            $this->cascade($c, $inheritedVars);
        }
    }

    /**
     * $value with var() substituted from $vars; null when a var() has neither value nor fallback.
     *
     * @param array<string,string> $vars
     */
    public static function substitute(string $value, array $vars, int $guard = 0): ?string
    {
        if (!str_contains($value, 'var(') || $guard > 10) {
            return $guard > 10 ? null : $value;
        }
        $pos = strpos($value, 'var(');
        $depth = 0;
        $end = null;
        for ($i = $pos + 3; $i < strlen($value); $i++) {
            if ($value[$i] === '(') {
                $depth++;
            } elseif ($value[$i] === ')') {
                $depth--;
                if ($depth === 0) {
                    $end = $i;
                    break;
                }
            }
        }
        if ($end === null) {
            return null;
        }
        $inside = substr($value, $pos + 4, $end - $pos - 4);
        $comma = self::splitTop($inside, ',');
        $name = trim($comma[0] ?? '');
        $fallback = null;
        $c = strpos($inside, ',');
        if ($c !== false) {
            $fallback = trim(substr($inside, $c + 1));
        }
        $replacement = $vars[$name] ?? $fallback;
        if ($replacement === null) {
            return null;
        }
        $replacement = self::substitute($replacement, $vars, $guard + 1);
        if ($replacement === null) {
            return null;
        }
        return self::substitute(substr($value, 0, $pos) . $replacement . substr($value, $end + 1), $vars, $guard + 1);
    }
}
