<?php
/**
 * Keeps the code samples a widget prints out of reach of WordPress's
 * typography (wptexturize), so `class="hero"` is not shown, and copied, as
 * `class=“hero”`, `i--` as `i–` or `a - b` as `a – b`.
 *
 * wptexturize() already leaves the text inside <pre>, <code>, <kbd>, <tt>,
 * <script> and <style> alone (its no_texturize_tags). What it curls is code
 * shown in any other element: <samp>, and the <div>/<span> markup of a
 * syntax-highlighted sample (`<div class="language-jsx">`,
 * `<span class="token string">"x"</span>`). There each token is a text node of
 * its own, so even a lone `"` or `-` between two spans becomes an opening quote
 * or an en dash. Switching wptexturize off for the whole page (the
 * `run_wptexturize` filter) would fix the sample and change every other
 * paragraph on the page, and the no_texturize_tags filter can only name tags,
 * for every post on the site.
 *
 * What wptexturize never touches is a character reference: `&quot;` is not a
 * `"` to its regular expressions, and a browser shows and copies it as one. So
 * inside the elements wptexturize would curl but that are code, every
 * character it rewrites is written as a reference instead: `"` `'` `-` and
 * backtick, an `x` between two digits, and the dots of `...`. Text nodes only:
 * tags, attributes and comments are never changed. Nothing changes outside a
 * code element, nor inside the elements wptexturize already skips (those come
 * out byte-identical).
 *
 * A code element is: <samp>, or any element whose class has a code marker
 * (`language-*`, `lang-*`, `code`, `hljs`, `prism`, `code-block`, `codeblock`,
 * `sourceCode`, `no-texturize`, `wpc-code`, `ewb-code`), or one with a
 * `data-no-texturize` attribute (the explicit opt-in for widget authors).
 *
 * In Twig mode (the V4 compiled template, rendered later by Elementor) `{{ }}`,
 * `{% %}` and `{# #}` are passed through untouched, inside tags and text alike;
 * what they print is already escaped by Twig (`"` becomes `&quot;`).
 */

declare(strict_types=1);

namespace WPOS\Template;

defined('ABSPATH') || exit;

final class CodeTextShield
{
    /** WordPress's default no_texturize_tags: text inside these is never curled. */
    private const SKIPPED_BY_CORE = ['pre', 'code', 'kbd', 'style', 'script', 'tt'];

    /** Elements that hold code by their tag name alone. */
    private const CODE_TAGS = ['samp'];

    /** Class names that mark an element as a code sample (compared lowercase). */
    private const CODE_CLASSES = [
        'code', 'hljs', 'prism', 'prism-code', 'code-block', 'codeblock', 'sourcecode',
        'no-texturize', 'wpc-code', 'ewb-code',
    ];

    private const VOID_TAGS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta',
        'source', 'track', 'wbr',
    ];

    /** What a text node inside a code element gets instead of each character wptexturize rewrites. */
    private const REFERENCES = [
        '"'   => '&quot;',
        "'"   => '&#39;',
        '-'   => '&#45;',
        '`'   => '&#96;',
        '...' => '&#46;&#46;&#46;',
    ];

    /**
     * $html with the text of every code element that wptexturize would curl written as character
     * references. $twig: the input is a Twig template, whose `{{ }}`, `{% %}` and `{# #}` are kept.
     */
    public static function shieldMarkup(string $html, bool $twig = false): string
    {
        if ($html === '' || strpos($html, '<') === false || !self::mayHaveCodeElement($html)) {
            return $html;
        }

        $twigPart = '\{\{.*?\}\}|\{%.*?%\}|\{#.*?#\}';
        $tag = $twig
            ? '<(?:' . $twigPart . '|[^>{]|\{(?![{%#]))*>?'
            : '<[^>]*>?';
        $pattern = '~(<!--.*?(?:-->|\z)|<!\[CDATA\[.*?(?:\]\]>|\z)|' . $tag . ($twig ? '|' . $twigPart : '') . ')~s';

        $parts = preg_split($pattern, $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            // A failed split (backtrack limit on a huge page) must never blank the output.
            return $html;
        }

        $skipped = [];    // open elements wptexturize itself skips, innermost last
        $codeTag = null;  // name of the outermost open code element
        $codeDepth = 0;   // how many $codeTag elements are open inside it, itself included
        $changed = false;

        foreach ($parts as &$part) {
            if ($part[0] === '<') {
                if (strncmp($part, '<!--', 4) === 0 || strncmp($part, '<![', 3) === 0) {
                    continue;
                }
                if (preg_match('~^<(/?)([a-zA-Z][a-zA-Z0-9:-]*)~', $part, $m) !== 1) {
                    continue;
                }
                $closing = $m[1] === '/';
                $name = strtolower($m[2]);
                $selfClosing = !$closing && substr(rtrim($part, " \t\r\n>"), -1) === '/';

                // The same bookkeeping as WordPress's _wptexturize_pushpop_element().
                if (in_array($name, self::SKIPPED_BY_CORE, true) && !$selfClosing) {
                    if ($closing) {
                        if (end($skipped) === $name) {
                            array_pop($skipped);
                        }
                    } else {
                        $skipped[] = $name;
                    }
                }

                if ($codeTag !== null) {
                    if ($name === $codeTag && !$selfClosing) {
                        $codeDepth += $closing ? -1 : 1;
                        if ($codeDepth === 0) {
                            $codeTag = null;
                        }
                    }
                } elseif (!$closing && !$selfClosing && !in_array($name, self::VOID_TAGS, true) && self::isCodeElement($name, $part)) {
                    $codeTag = $name;
                    $codeDepth = 1;
                }
                continue;
            }

            if ($twig && $part[0] === '{' && preg_match('~^\{[{%#]~', $part) === 1) {
                continue;
            }
            if ($codeTag === null || $skipped !== []) {
                continue;
            }
            $shielded = self::shieldText($part);
            if ($shielded !== $part) {
                $part = $shielded;
                $changed = true;
            }
        }
        unset($part);

        return $changed ? implode('', $parts) : $html;
    }

    /** $text with every character wptexturize would rewrite written as a character reference. */
    public static function shieldText(string $text): string
    {
        $out = strtr($text, self::REFERENCES);
        // 9x9 becomes 9×9; an x between two digits is written as a reference too.
        if (strpos($out, 'x') !== false) {
            $out = (string) preg_replace('/(?<=\d)x(?=\d)/', '&#120;', $out);
        }

        return $out;
    }

    /** Cheap pre-check: could $html hold a code element at all? */
    private static function mayHaveCodeElement(string $html): bool
    {
        return stripos($html, '<samp') !== false
            || stripos($html, 'no-texturize') !== false
            || (stripos($html, 'class') !== false
                && preg_match('~(?:language-|lang-|code|hljs|prism|sourcecode)~i', $html) === 1);
    }

    /** Whether the opening tag $tag of element $name marks a code sample. */
    private static function isCodeElement(string $name, string $tag): bool
    {
        if (in_array($name, self::CODE_TAGS, true)) {
            return true;
        }
        if (preg_match('~[\s"\'/]data-no-texturize(?=[\s=/>]|$)~i', $tag) === 1) {
            return true;
        }
        if (preg_match('~[\s"\'/]class\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', $tag, $c) !== 1) {
            return false;
        }
        $classes = ($c[1] ?? '') . ' ' . ($c[2] ?? '') . ' ' . ($c[3] ?? '');
        foreach (preg_split('/\s+/', strtolower(trim($classes))) ?: [] as $class) {
            if (in_array($class, self::CODE_CLASSES, true)
                // lang-* is Prism's short form; Polylang's language switcher
                // (lang-item, lang-item-en) is not code.
                || preg_match('~^(?:language-|lang-(?!item(?:-|$)))[a-z0-9]~', $class) === 1) {
                return true;
            }
        }

        return false;
    }
}
