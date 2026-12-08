<?php
/**
 * Prepares a widget template for context-aware output escaping.
 *
 * Twig's autoescape picks one strategy for a whole template. A widget's html
 * template is several contexts at once, and the strategy that is right for
 * element text (HTML entities) is wrong in a <style>, in a <script>, in an
 * inline event handler, in a URL and in an unquoted attribute. This class
 * reads the template's markup with the same quote- and Twig-aware scanner the
 * atomic compiler uses (TemplateMarkup) and, for every `{{ expression }}`
 * that sits in one of those special contexts, does one of two things at the
 * source level, before Twig compiles it:
 *
 *  - wraps the expression in the context's escaping filter
 *    (`{{ x }}` -> `{{ (x)|ewb_css }}`), or
 *  - for an UNQUOTED attribute value, puts quotes around the value, because no
 *    escaper can make a space-delimited value safe: `class={{ x }}` becomes
 *    `class="{{ x }}"`.
 *
 * Text expressions are left alone: the environment's default strategy
 * (OutputEscaper::html) covers them. Expressions in an ordinary attribute
 * value are wrapped too (`ewb_attr`), for one reason: rich-text values are Twig
 * Markup, which autoescape never touches, and markup inside an attribute value
 * can end it. The css template is not rewritten (its whole body is one context
 * and the environment applies the css strategy to it by template name); the js
 * template is, only where a value is in script CODE rather than in a string.
 *
 * A template that has nothing in a special context comes back unchanged except
 * for the version marker comment, which exists only so that Twig's compile
 * cache (keyed by template name and source) cannot serve a class compiled
 * before escaping was switched on.
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use WPOS\Widget\Atomic\TemplateCompiler;
use WPOS\Widget\Atomic\TemplateMarkup;

final class TemplateEscaper {

    /**
     * Bump when the escaping the compiled templates carry changes: a compiled
     * template is cached by (name, source), so a different marker is the
     * only thing that retires the old classes.
     */
    public const VERSION = 3;

    /** Attributes whose value the browser navigates to, loads or embeds. */
    public const URL_ATTRIBUTES = [
        'href', 'src', 'action', 'formaction', 'poster', 'data', 'cite', 'background', 'manifest', 'xlink:href', 'ping', 'longdesc', 'usemap',
        'srcset', 'imagesrcset',
    ];

    /**
     * @param string $name   The template's name in the Twig loader ('html', 'css', 'js', or any other).
     * @param string $source The template code.
     * @return string The code to give Twig.
     */
    public static function prepare(string $name, string $source): string {
        // A page renders the same few templates over and over (three Twig environments per widget).
        static $memo = [];
        $key = $name . ':' . md5($source);

        return $memo[$key] ??= self::rewrite($name, $source);
    }

    private static function rewrite(string $name, string $source): string {
        $marker = '{# ewb-escape:' . self::VERSION . ' #}';
        if ($source === '') {
            return $marker . $source;
        }
        if ($name === 'css') {
            // The css strategy escapes every value; one printed in a declaration's value or in a string is also
            // kept from adding declarations (cssFilter()).
            $edits = [];
            foreach (TemplateMarkup::expressions($source) as $expression) {
                $expr = substr($source, $expression['expr_start'], $expression['expr_end'] - $expression['expr_start']);
                $filter = trim($expr) === '' ? null : self::cssFilter($source, 0, $expression, false);
                if ($filter !== null) {
                    $edits[] = [$expression['expr_start'], $expression['expr_end'] - $expression['expr_start'], ' (' . trim($expr) . ')|' . $filter . ' '];
                }
            }
            usort($edits, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
            foreach ($edits as [$offset, $length, $replacement]) {
                $source = substr_replace($source, $replacement, $offset, $length);
            }

            return $marker . $source;
        }

        $tags   = $name === 'js' ? [] : TemplateMarkup::tags(self::scanCopy($source));
        $edits  = [];
        $quoted = [];

        foreach (TemplateMarkup::expressions($source) as $expression) {
            $expr = substr($source, $expression['expr_start'], $expression['expr_end'] - $expression['expr_start']);
            if (trim($expr) === '') {
                continue;
            }

            $filter = $name === 'js'
                ? self::scriptFilter($source, 0, $expression, false, false)
                : self::filterFor($source, $tags, $expression, $edits, $quoted);
            if ($filter === null) {
                continue;
            }

            $edits[] = [$expression['expr_start'], $expression['expr_end'] - $expression['expr_start'], ' (' . trim($expr) . ')|' . $filter . ' '];
        }

        usort($edits, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as [$offset, $length, $replacement]) {
            $source = substr_replace($source, $replacement, $offset, $length);
        }

        return $marker . $source;
    }

    /**
     * What the tag scanner is given instead of the template, same length so
     * every offset means the same thing in both:
     *
     * - a tag whose name is printed by Twig (`<{{ tag }} href="...">`,
     *   `<{{ a }}{{ b }}>`, `<{% if x %}{{ t }}{% endif %}>`) is not a tag to
     *   the scanner, which wants a letter after `<`, so its attributes would be
     *   read as text: the Twig blocks of the name are filled with letters;
     * - the quoted value after a Twig-printed attribute NAME
     *   (`{{ k }}="a>b"`) is not one to the scanner either, and a `>` in it
     *   would end the tag early: `<` and `>` inside it are filled.
     *
     * The atomic compiler scans the same copy, so it finds the same tags.
     */
    public static function scanCopy(string $source): string {
        $copy = $source;

        if (preg_match_all('/<\/?(?=\{[{%])/', $source, $starts, PREG_OFFSET_CAPTURE)) {
            foreach ($starts[0] as [$match, $offset]) {
                $i = $offset + strlen($match);
                $length = strlen($source);
                while ($i < $length) {
                    $end = TemplateMarkup::twigBlockEndAt($source, $i);
                    if ($end !== null) {
                        $copy = substr_replace($copy, str_repeat('x', $end - $i), $i, $end - $i);
                        $i = $end;
                    } elseif (preg_match('/[A-Za-z0-9_:-]/', $source[$i])) {
                        $i++;
                    } else {
                        break;
                    }
                }
            }
        }

        return (string) preg_replace_callback(
            '/(?:\}\}|%\})\s*=\s*("[^"]*"|\'[^\']*\')/',
            static fn (array $m): string => str_replace([$m[1]], [strtr($m[1], ['<' => 'x', '>' => 'x'])], $m[0]),
            $copy
        );
    }

    /**
     * The escaping filter the expression needs, or null when the default
     * strategy is the right one. May also record quote insertions in $edits.
     *
     * @param array<int, array> $tags
     * @param array<string, mixed> $expression
     * @param list<array{0: int, 1: int, 2: string}> $edits
     * @param array<int, bool> $quoted attribute start offsets already given quotes
     */
    private static function filterFor(string $source, array $tags, array $expression, array &$edits, array &$quoted): ?string {
        $tag = TemplateMarkup::tagAt($tags, $expression['start']);

        if ($tag === null) {
            $element = TemplateMarkup::rawTextElementAt($tags, $expression['start']);
            if ($element === null) {
                return null;
            }

            $foreign = self::inForeignContent($source, $tags, $expression['start']);
            $contentStart = (int) TemplateMarkup::rawTextContentStart($tags, $expression['start']);
            if ($element === 'style') {
                $css = self::cssFilter($source, $contentStart, $expression, false);
                if ($foreign) {
                    return $css === null ? 'ewb_css_foreign' : (string) preg_replace('/^ewb_css_(value|string)/', 'ewb_css_$1_foreign', $css);
                }

                return $css ?? 'ewb_css';
            }

            if (!self::isCodeScript($tags, $contentStart)) {
                return null; // `<script type="text/template">`: the body is markup for a template engine, not code
            }

            return self::scriptFilter($source, $contentStart, $expression, true, $foreign);
        }

        // Inside the tag NAME: `<{{ tag }}>` is one of the known elements; anything glued to other text or
        // to another block (`<h{{ level }}>`, `<{{ a }}{{ b }}>`) can only be digits.
        $nameStart = $tag['start'] + 1 + ($tag['closing'] ? 1 : 0);
        $nameEnd   = $nameStart + strlen($tag['name']);
        if ($expression['start'] >= $nameStart && $expression['end'] <= $nameEnd) {
            return $expression['start'] === $nameStart && $expression['end'] === $nameEnd ? 'ewb_tag_name' : 'ewb_tag_suffix';
        }

        foreach ($tag['attrs'] as $attr) {
            if ($attr['start'] > $expression['start'] || $expression['end'] > $attr['end']) {
                continue;
            }

            if ($attr['name'] === '') {
                return self::bareFilter($source, $tag, $attr, $expression);
            }

            if ($expression['start'] < $attr['value_start'] || $attr['value_end'] < $expression['end']) {
                return 'ewb_attr_name'; // inside the attribute's name
            }

            if ($attr['quote'] === '') {
                if (!isset($quoted[$attr['start']])) {
                    if (!self::canQuote($attr)) {
                        return 'ewb_attr_name';
                    }
                    $quoted[$attr['start']] = true;
                    $edits[] = [$attr['value_start'], 0, '"'];
                    $edits[] = [$attr['value_end'], 0, '"'];
                }
            }

            return self::attributeFilter(strtolower($attr['name']), $source, $attr, $expression);
        }

        return 'ewb_attr_name';
    }

    /**
     * A Twig block between attributes, where no attribute value is being
     * scanned: an attribute NAME (`<div {{ k }}="{{ v }}">`, its value, a bare
     * boolean attribute) or the end of a tag name (`<h{{ level }}>`).
     */
    private static function bareFilter(string $source, array $tag, array $attr, array $expression): ?string {
        $expr = substr($source, $expression['expr_start'], $expression['expr_end'] - $expression['expr_start']);

        // Only a call to render_attr() with a literal element key is a finished attribute string.
        if (preg_match('/^\s*render_attr\s*\(\s*([\'"])[\w-]+\1\s*\)\s*$/', $expr)) {
            return null;
        }

        // `{{ settings.on ? 'target="_blank"' : '' }}`: the author's own text, not a setting.
        if (self::isAuthorLiteral($expr)) {
            return null;
        }

        // `<h{{ level }}>`: glued to the tag name.
        if ($attr['start'] === $tag['start'] + 1 + ($tag['closing'] ? 1 : 0) + strlen($tag['name'])) {
            return 'ewb_tag_suffix';
        }

        // `data-{{ key }}="..."`: a name that carries its own inert prefix only needs a name's characters.
        foreach ($tag['attrs'] as $previous) {
            if ($previous['name'] !== '' && $previous['end'] === $attr['start'] && $previous['value'] === null) {
                return preg_match('/^(?:data|aria)-[a-z0-9_.:-]*$/i', $previous['name']) ? 'ewb_attr_slug' : 'ewb_attr_name';
            }
        }

        // `{{ name }}="..."`: the name of an attribute. Not on*, style, srcdoc or a URL.
        if (preg_match('/\G\s*=/', $source, $m, 0, $expression['end'])) {
            return 'ewb_attr_key';
        }

        // `="{{ value }}"` after such a name: the value of an attribute whose name was checked above.
        if (self::insideStrayQuote($source, $tag, $expression['start'])) {
            return 'ewb_attr';
        }

        return 'ewb_attr_name';
    }

    /**
     * Whether $position, between attributes of $tag, sits inside a `="..."`
     * value the scanner did not recognise as an attribute (the value that
     * follows a Twig-printed attribute name).
     */
    private static function insideStrayQuote(string $source, array $tag, int $position): bool {
        $text = (string) preg_replace(TemplateMarkup::TWIG_BLOCK, "\x01", substr($source, $tag['start'], $position - $tag['start']));
        $quote = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; $i++) {
            $char = $text[$i];
            if ($quote !== '') {
                if ($char === $quote) {
                    $quote = '';
                }
                continue;
            }
            if ($char === '=') {
                $j = $i + 1;
                while ($j < $length && ctype_space($text[$j])) {
                    $j++;
                }
                if ($j < $length && ($text[$j] === '"' || $text[$j] === "'")) {
                    $quote = $text[$j];
                    $i = $j;
                }
            }
        }

        return $quote !== '';
    }

    /**
     * The filter for an expression in script code that starts at $start.
     *
     * Inside a JS string literal the value is string-escaped: by the js
     * strategy in a js template (no wrapper), by `ewb_js` in an html
     * template's <script>. Anywhere else in the code it is a value, printed
     * as a number, a keyword or a JSON string. An expression that already ends
     * in `|json_encode` is a finished JS literal and one that ends in an
     * escaper for a JS string (`|esc_js`, `|e('js')`) is finished text: both
     * pass through as they are.
     */
    private static function scriptFilter(string $source, int $start, array $expression, bool $inHtmlTemplate, bool $foreign): ?string {
        if (TemplateCompiler::insideJsString($source, $start, $expression['start'])) {
            if (self::endsInJsStringEscaper($source, $expression)) {
                return 'ewb_js_literal';
            }
            if (!$inHtmlTemplate) {
                // The js strategy escapes it; an esc_js that is not between single quotes is not trusted (below), and
                // its output is marked safe, so it needs the explicit wrapper.
                return self::endsIn($source, $expression, 'esc_js') ? 'ewb_js' : null;
            }

            return $foreign ? 'ewb_js_foreign' : 'ewb_js';
        }
        if (self::endsIn($source, $expression, 'json_encode')) {
            return $inHtmlTemplate ? 'ewb_js_literal' : null;
        }
        if (self::isAuthorLiteral(substr($source, $expression['expr_start'], $expression['expr_end'] - $expression['expr_start']))) {
            return null;
        }

        return 'ewb_js_value';
    }

    /** The filter for an expression inside the (now quoted) value of the attribute $name. */
    private static function attributeFilter(string $name, string $source, array $attr, array $expression): ?string {
        if (str_starts_with($name, 'on')) {
            return self::eventHandlerFilter($source, $attr, $expression);
        }
        if ($name === 'style') {
            return self::cssFilter($source, $attr['value_start'], $expression, true) ?? 'ewb_css_attr';
        }
        if ($name === 'srcdoc') {
            return 'ewb_srcdoc_attr';
        }
        $url = self::urlPart($name, $source, $attr, $expression);
        if ($url !== null) {
            if ($url[0] === 'scheme') {
                return sprintf("ewb_url_scheme('%s', '%s')", $url[1], $url[2]);
            }
            if ($url[0] === 'scheme_none') {
                return 'ewb_url_scheme_none';
            }

            return self::endsIn($source, $expression, 'esc_url') ? null : 'ewb_url_attr';
        }

        // Anything the author already escaped for an attribute is left as it is; everything else is encoded
        // even when it is rich text.
        foreach (['esc_attr', 'esc_html', 'esc_url'] as $escaper) {
            if (self::endsIn($source, $expression, $escaper)) {
                return null;
            }
        }

        return 'ewb_attr';
    }

    /**
     * An expression in an inline event handler is script, in the value of an
     * attribute: in a string it is string-escaped, in code it is a value.
     */
    private static function eventHandlerFilter(string $source, array $attr, array $expression): ?string {
        if (self::isAuthorLiteral(substr($source, $expression['expr_start'], $expression['expr_end'] - $expression['expr_start']))) {
            return null; // `onclick="{{ settings.on ? 'open()' : 'close()' }}"`: the author's own code
        }
        // The browser decodes the attribute before it runs it, so the string state is read from the decoded text:
        // `go(&quot;{{ x }}&quot;)` is a string.
        $prefix = html_entity_decode(substr($source, $attr['value_start'], $expression['start'] - $attr['value_start']), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (TemplateCompiler::insideJsString($prefix, 0, strlen($prefix))) {
            if (!self::endsInJsStringEscaper($source, $expression)) {
                return 'ewb_js_attr';
            }
            // esc_js() keeps a character reference that was in the value, and the browser decodes the attribute
            // before running it: `&#92;` became the backslash that ended the string. |e('js') writes none.
            return self::endsIn($source, $expression, 'esc_js') ? 'ewb_esc_js_attr' : 'ewb_js_literal';
        }

        return self::endsIn($source, $expression, 'json_encode') ? 'ewb_js_literal_attr' : 'ewb_js_value_attr';
    }

    /**
     * The filter for an expression in CSS, from where the CSS before it (from
     * $start: the style attribute's value, the <style> element's content or
     * the css template) leaves it: in a CSS string, the string escaper for its
     * quote; in a declaration's VALUE (a `:` since the last `;`, `{` or `}`),
     * the value escaper, which keeps a `;` from ending the declaration; null
     * where a whole declaration list is printed (`style="{{ css }}"`) or a
     * selector, for the caller's default.
     */
    private static function cssFilter(string $source, int $start, array $expression, bool $inAttribute): ?string {
        // A Twig comment prints nothing: its quotes and colons are not the CSS's.
        $prefix = (string) preg_replace_callback(
            TemplateMarkup::TWIG_BLOCK,
            static fn (array $m): string => str_repeat('x', strlen($m[0])),
            (string) preg_replace('/\{#.*?#\}/s', '', substr($source, $start, $expression['start'] - $start))
        );
        if ($inAttribute) {
            // The browser decodes the attribute before it parses the CSS in it.
            $prefix = self::decodeAttributeText($prefix);
        }

        $quote = '';
        $inValue = false;
        for ($i = 0, $n = strlen($prefix); $i < $n; $i++) {
            $c = $prefix[$i];
            if ($quote !== '') {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === $quote || $c === "\n" || $c === "\r" || $c === "\f") {
                    $quote = '';
                }
                continue;
            }
            if ($c === '/' && ($prefix[$i + 1] ?? '') === '*') {
                $end = strpos($prefix, '*/', $i + 2);
                $i = $end === false ? $n : $end + 1;
            } elseif ($c === '\\') {
                $i++;
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === ';' || $c === '{' || $c === '}') {
                $inValue = false;
            } elseif ($c === ':') {
                $inValue = true;
            }
        }

        $suffix = $inAttribute ? '_attr' : '';
        if ($quote !== '') {
            return sprintf("ewb_css_string%s('%s')", $suffix, $quote === "'" ? "\\'" : '"');
        }

        return $inValue ? 'ewb_css_value' . $suffix : null;
    }

    /**
     * Attribute text as the browser reads it: character references decoded,
     * including numeric ones without the `;` (`&#58` is a colon to a browser,
     * not to html_entity_decode()).
     */
    private static function decodeAttributeText(string $text): string {
        $text = (string) preg_replace_callback(
            '/&#(?:x([0-9a-f]+)|([0-9]+));?/i',
            static function (array $m): string {
                $code = $m[1] !== '' ? hexdec($m[1]) : (int) $m[2];
                return $code > 0 && $code <= 0x10FFFF ? \WPOS\Support\Utf8::chr((int) $code) : "\u{FFFD}";
            },
            $text
        );

        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * What part of a URL the expression prints in the value of attribute
     * $name (lowercase), or null when it is not a URL attribute or the value
     * is past the point where it could decide the scheme:
     *
     *  - ['scheme', $before, $suffix]: (part of) the scheme, with the literal
     *    scheme characters around it (see schemeFilter());
     *  - ['scheme_none']: one of several expressions in one scheme;
     *  - ['url']: the start of the URL, where its own text decides the scheme.
     *
     * Shared with the atomic compiler, which has to protect the same values
     * without the classic filters.
     *
     * @param array<string, mixed> $attr       An attribute of TemplateMarkup::tags().
     * @param array<string, mixed> $expression One of TemplateMarkup::expressions().
     * @return array{0: string, 1?: string, 2?: string}|null
     */
    public static function urlPart(string $name, string $source, array $attr, array $expression): ?array {
        if (!in_array($name, self::URL_ATTRIBUTES, true)) {
            return null;
        }
        $scheme = self::schemeFilter($source, $attr, $expression);
        if ($scheme !== null) {
            return $scheme;
        }

        return self::mayCompleteAScheme($source, $attr, $expression) ? ['url'] : null;
    }

    /**
     * Where an expression is in the SCHEME of a URL attribute, or null when it
     * is not in one.
     *
     * A browser reads a URL's scheme up to the first `:`, as long as nothing
     * but scheme characters come before it. When the template's own text puts
     * that colon after the expression (`{{ kind }}:{{ number }}`,
     * `{{ proto }}://{{ host }}`, `java{{ x }}:`), the value is (part of) the
     * scheme, and urlAttr(), which looks for a scheme inside the value, never
     * sees one: `kind` = "javascript" produced a script URL (#413 review).
     * The literal scheme characters around the value are handed to
     * urlScheme(), which keeps the value only when the whole is an allowed
     * scheme. Two expressions in one scheme cannot be judged apart, so both
     * are dropped.
     *
     * @return array{0: string, 1?: string, 2?: string}|null
     */
    private static function schemeFilter(string $source, array $attr, array $expression): ?array {
        $mask = static fn (string $text): string => (string) preg_replace_callback(
            TemplateMarkup::TWIG_BLOCK,
            static fn (array $m): string => str_repeat("\x01", strlen($m[0])),
            (string) preg_replace('/\{#.*?#\}/s', '', $text)
        );
        // The browser decodes the attribute first: `&#58;` is a colon to it.
        $after = self::decodeAttributeText($mask(substr($source, $expression['end'], $attr['value_end'] - $expression['end'])));
        $colon = strpos($after, ':');
        if ($colon === false) {
            return null;
        }
        $suffix = substr($after, 0, $colon);
        $before = self::decodeAttributeText($mask(substr($source, $attr['value_start'], $expression['start'] - $attr['value_start'])));

        $schemeText = '/^[\sA-Za-z0-9+.\-\x01]*$/';
        if (!preg_match($schemeText, $suffix) || !preg_match($schemeText, $before)) {
            return null; // a `/`, `?`, `#`, ... before the colon: it is not the scheme's
        }
        if (str_contains($suffix, "\x01") || str_contains($before, "\x01")) {
            return ['scheme_none'];
        }

        return ['scheme', trim($before), trim($suffix)];
    }

    /**
     * Whether the expression can be where a URL's scheme is printed: nothing
     * literal stands in front of it. A Twig tag in front of it (`{% if %}#{% endif %}`)
     * means the literal may or may not be there, so it does not count; other
     * expressions in front do not either (`{{ a }}{{ b }}`).
     */
    private static function mayCompleteAScheme(string $source, array $attr, array $expression): bool {
        $before = substr($source, $attr['value_start'], $expression['start'] - $attr['value_start']);
        if (str_contains($before, '{%')) {
            return true;
        }

        return trim((string) preg_replace(TemplateMarkup::TWIG_BLOCK, '', $before)) === '';
    }

    /** An unquoted value can be quoted when no literal quote (outside Twig) is in it. */
    private static function canQuote(array $attr): bool {
        $literal = (string) preg_replace(TemplateMarkup::TWIG_BLOCK, '', (string) $attr['value']);

        return !str_contains($literal, '"');
    }

    /**
     * Whether the raw-text element whose content starts at $contentStart is
     * code (any type a browser might execute, or JSON), not a template for a
     * template engine. Everything is code except a short list of template
     * types: an unknown type is the safe direction to be wrong in.
     */
    private static function isCodeScript(array $tags, int $contentStart): bool {
        foreach ($tags as $tag) {
            if ($tag['end'] === $contentStart && $tag['name'] === 'script' && !$tag['closing']) {
                $type = TemplateMarkup::attribute($tag, 'type');
                $value = $type === null ? '' : strtolower(trim((string) $type['value']));

                return $value === '' || str_contains($value, '{{')
                    || !preg_match('#^text/(?:template|html|plain|x-template|x-handlebars-template|x-tmpl|x-jsrender|x-mustache|ng-template|x-underscore|x-dot-template)$#', $value);
            }
        }

        return true;
    }

    /** Whether $position is inside an <svg> or <math> element, where <script> and <style> are parsed as markup. */
    private static function inForeignContent(string $source, array $tags, int $position): bool {
        foreach (TemplateMarkup::openElementsAt($source, $position, $tags) as $open) {
            if ($open['name'] === 'svg' || $open['name'] === 'math') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the expression is a plain variable path piped through filters
     * that ends in $escaper (`settings.link.url|esc_url`): the author already
     * applied the right one for this context, and applying a second would only
     * re-spell its output. An expression with an operator (`a ~ b|esc_url`
     * escapes only `b`) does not qualify.
     */
    private static function endsIn(string $source, array $expression, string $escaper): bool {
        $expr = substr($source, $expression['expr_start'], $expression['expr_end'] - $expression['expr_start']);

        return (bool) preg_match('/^\s*[\w.\[\]]+(?:\s*\|\s*\w+(?:\((?:[^()~?:]|\([^()]*\))*\))?)*\s*\|\s*' . $escaper . '\s*(?:\([^()]*\))?\s*$/', $expr);
    }

    /**
     * An expression whose every possible RESULT is a string the template
     * author wrote: `'text'`, `cond ? 'a' : 'b'`, `cond ? 'a'`. Twig itself
     * treats string literals as safe; so does this, since nothing a setting
     * holds can reach the output through one.
     */
    private static function isAuthorLiteral(string $expression): bool {
        // A double-quoted Twig string interpolates `#{ ... }`: a setting can be inside it.
        $literal = '(?:\'[^\'\\\\]*\'|"(?:[^"\\\\#]|#(?!\\{))*")';

        return (bool) preg_match('/^\s*' . $literal . '\s*$/', $expression)
            || (bool) preg_match('/^\s*[^?:]+\?\s*' . $literal . '\s*(?::\s*' . $literal . '\s*)?$/', $expression);
    }

    /** `|esc_js`, `|e('js')`, `|escape("js")` last in a plain filter chain. */
    private static function endsInJsStringEscaper(string $source, array $expression): bool {
        $expr = substr($source, $expression['expr_start'], $expression['expr_end'] - $expression['expr_start']);

        // WordPress's esc_js is built for exactly `'...'`: it leaves `"`, `$` and the backtick for the string around it.
        $inSingles = ($source[$expression['start'] - 1] ?? '') === "'" && ($source[$expression['end']] ?? '') === "'";

        return ($inSingles && self::endsIn($source, $expression, 'esc_js'))
            || (bool) preg_match('/^\s*[\w.\[\]]+(?:\s*\|\s*\w+(?:\((?:[^()~?:]|\([^()]*\))*\))?)*\s*\|\s*(?:e|escape)\s*\(\s*([\'"])js\1\s*\)\s*$/', $expr);
    }
}
