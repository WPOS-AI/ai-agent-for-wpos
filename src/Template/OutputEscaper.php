<?php
/**
 * Context-aware output escapers for widget templates.
 *
 * Twig's own autoescape knows one HTML context and applies one strategy per
 * template. A widget prints values into five: element text, quoted attributes,
 * unquoted attributes, <style> and <script>, plus three special attribute
 * kinds (URLs, event handlers, style). Each has a different set of characters
 * that end it, so each has its own escaper here. TemplateEscaper decides which
 * one a `{{ }}` sits in; TwigEngine registers them.
 *
 * The contract every function shares: a value that contains none of the
 * characters that are special in its context comes out byte for byte as it went
 * in. That is what lets escaping be switched on without changing what an
 * existing widget prints for ordinary values.
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use Twig\Markup;

/**
 * Stateless escapers. Every input is coerced to a string first: a template can
 * hand one a number, a bool, null or an array.
 */
final class OutputEscaper {

    /** Twig strategy names (also the names of the escapers registered on the runtime). */
    public const HTML = 'ewb_html';
    public const CSS  = 'ewb_css';
    public const JS   = 'ewb_js';

    /**
     * URL schemes a link, form action or embed may carry when WordPress cannot
     * say. The atomic compiler builds its URL checks from this and the two
     * lists below (a compiled template cannot call wp_allowed_protocols()).
     */
    public const FALLBACK_PROTOCOLS = [
        'http', 'https', 'ftp', 'ftps', 'mailto', 'news', 'irc', 'irc6', 'ircs', 'gopher', 'nntp', 'feed',
        'telnet', 'mms', 'rtsp', 'sms', 'svn', 'tel', 'fax', 'xmpp', 'webcal', 'urn',
    ];

    /** Elements a widget may make configurable through `<{{ tag }}>`. The atomic compiler builds its tag check from this. */
    public const TAG_NAMES = [
        'a', 'abbr', 'address', 'article', 'aside', 'b', 'blockquote', 'button', 'caption', 'cite', 'code', 'dd', 'details', 'div', 'dl', 'dt', 'em',
        'fieldset', 'figcaption', 'figure', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'i', 'label', 'legend', 'li', 'main', 'mark',
        'nav', 'ol', 'p', 'pre', 'q', 'section', 'small', 'span', 'strong', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead',
        'time', 'tr', 'u', 'ul',
    ];

    /** Attributes a widget may name dynamically: none runs script, loads a URL, carries CSS or embeds a document. Shared with the atomic compiler. */
    public const SAFE_ATTRIBUTES = [
        'class', 'id', 'title', 'role', 'lang', 'dir', 'tabindex', 'target', 'rel', 'alt', 'width', 'height', 'name', 'type', 'value', 'placeholder',
        'hidden', 'disabled', 'checked', 'selected', 'readonly', 'required', 'multiple', 'for', 'colspan', 'rowspan', 'aria-label', 'download', 'loading',
        'min', 'max', 'step', 'rows', 'cols', 'maxlength', 'autocomplete', 'draggable', 'translate', 'itemprop', 'itemscope', 'itemtype',
    ];

    /** Deep-link schemes people put in a button: not script, not on WordPress's list. */
    public const APP_PROTOCOLS = ['whatsapp', 'viber', 'skype', 'tg', 'geo', 'callto', 'facetime', 'facetime-audio', 'sip', 'sips', 'slack', 'zoommtg', 'zoomus'];

    /** Raster data: URIs a widget may use as an image source. SVG is not on the list: opened as a document it can run script. */
    public const DATA_IMAGE_TYPES = 'png|gif|jpe?g|webp|avif|bmp|x-icon';
    private const DATA_IMAGE = '#^data:image/(?:' . self::DATA_IMAGE_TYPES . ')[;,]#i';

    /**
     * The settings of a widget with every rich-text value, top level or inside
     * a repeater row, replaced by a Twig Markup holding its wp_kses_post-
     * sanitised markup: the one kind of value that is meant to print as HTML,
     * and only after sanitising. Everything else stays a plain value and is
     * escaped where it is printed.
     *
     * Which fields are rich text is the WIDGET AUTHOR's declaration, never the
     * value's: a `wysiwyg` control, or a `text` / `textarea` control whose
     * default carries a tag (the documented way to write a widget whose text
     * has markup in it, and what the atomic compiler's promoteMarkupFields()
     * already treats as markup). A value someone types into any other control
     * is text.
     *
     * An empty value is left a plain string: a Markup object is always
     * truthy in `{% if settings.body %}`.
     *
     * @param array $controls Control definitions (sections nest controls; repeaters carry `fields`).
     * @param array $settings Settings keyed by control name.
     */
    public static function richTextSettings(array $controls, array $settings): array {
        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            if (!empty($control['controls']) && is_array($control['controls'])) {
                $settings = self::richTextSettings($control['controls'], $settings);
                continue;
            }

            $name  = (string) ($control['name'] ?? '');
            $value = $settings[$name] ?? null;
            if ($name === '' || $value === null) {
                continue;
            }

            $type = (string) ($control['type'] ?? '');
            if (is_string($value) && $value !== '' && self::isRichTextControl($control)) {
                $settings[$name] = new Markup(wp_kses_post($value), 'UTF-8');
            } elseif ($type === 'repeater' && is_array($value) && !empty($control['fields']) && is_array($control['fields'])) {
                $fields = self::repeaterFields($control);
                foreach ($value as $index => $row) {
                    if (is_array($row)) {
                        $settings[$name][$index] = self::richTextSettings($fields, $row);
                    }
                }
            }
        }

        return $settings;
    }

    /** A control the author made rich text: `wysiwyg`, or text / textarea whose default carries markup. */
    private static function isRichTextControl(array $control): bool {
        $type = (string) ($control['type'] ?? '');
        if ($type === 'wysiwyg') {
            return true;
        }

        return in_array($type, ['text', 'textarea'], true)
            && is_string($control['default'] ?? null)
            && self::carriesMarkup($control['default']);
    }

    /**
     * A repeater's fields; a text / textarea field is rich text when the
     * repeater's default rows carry markup in it (a field has no default of its own).
     */
    private static function repeaterFields(array $repeater): array {
        $fields = [];
        foreach ((array) $repeater['fields'] as $field) {
            if (is_array($field) && in_array($field['type'] ?? '', ['text', 'textarea'], true) && !isset($field['default'])) {
                foreach ((array) ($repeater['default'] ?? []) as $row) {
                    $sample = is_array($row) ? ($row[$field['name'] ?? ''] ?? null) : null;
                    if (is_string($sample) && self::carriesMarkup($sample)) {
                        $field['default'] = $sample;
                        break;
                    }
                }
            }
            $fields[] = $field;
        }

        return $fields;
    }

    /** A real tag, not a stray angle bracket ("</>" as an icon glyph is text). Same test as AtomicCompiler's. */
    private static function carriesMarkup(string $value): bool {
        return (bool) preg_match('/<[a-z][a-z0-9]*(\s[^>]*)?>/i', $value);
    }

    /**
     * The exact text of a value, whatever type it is. Arrays are not text.
     *
     * @param mixed $value
     */
    public static function text($value): string {
        if ($value === null || $value === false) {
            return '';
        }
        if ($value === true) {
            return '1';
        }
        if (is_array($value)) {
            return '';
        }
        if (is_scalar($value) || $value instanceof \Stringable) {
            $string = (string) $value;
            if (function_exists('mb_scrub') && !preg_match('//u', $string)) {
                $string = mb_scrub($string, 'UTF-8');
            }
            return $string;
        }
        return '';
    }

    /**
     * Element text and quoted attribute values.
     *
     * `& < > " '` become entities, except that an `&` that already starts a
     * valid entity is left alone (WordPress's esc_html does the same, and WP
     * stores post titles entity-encoded: `Tom &amp; Jerry` must not become
     * `Tom &amp;amp; Jerry`). That is safe in these two contexts: a browser
     * turns an entity into TEXT there, never into markup. It is NOT safe
     * where the browser then reads the result as URL, script or CSS, which is
     * why urlAttr(), jsAttr() and cssAttr() decode first.
     *
     * @param mixed $value
     */
    public static function html($value): string {
        $escaped = htmlspecialchars(self::text($value), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8', false);

        return str_replace('&apos;', '&#039;', $escaped);
    }

    /**
     * A value printed inside <style> (or a css template).
     *
     * Only what can end the declaration, the rule or the element is touched:
     * `<` (so `</style>` cannot be written), `{` and `}`, a comment opener, and
     * a backslash that would escape whatever follows the value. They become CSS
     * hex escapes, which mean the same character in a string and are inert
     * anywhere else. A value that is a script-bearing URL or a legacy
     * scripting hook is dropped whole: there is no rewriting `expression(`.
     *
     * @param mixed $value
     */
    public static function css($value): string {
        // Decoded first, as the attribute escapers do: nothing decodes entities
        // inside <style>, and WordPress stores titles entity-encoded, so
        // `content:"{{ title }}"` printed `Tom &amp; Jerry` (#413 review).
        $css = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', html_entity_decode(self::text($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
        if ($css === '' || self::looksLikeCssScript($css)) {
            return '';
        }

        $css = str_replace(['<', '{', '}', '/*'], ['\\3C ', '\\7B ', '\\7D ', '\\2F *'], $css);

        // A backslash at the end of the value would escape the character the template puts after it.
        return preg_replace('/\\\\(?=$|[\r\n\f])/', '\\\\5C ', $css) ?? $css;
    }

    /**
     * One control's value where a control selector puts it: `color: {{VALUE}}`.
     * css(), and nothing when the value holds a `;`: one control is one
     * declaration's worth of CSS, and a `;` could only add more to the rule
     * (`left; position:fixed; inset:0; z-index:…` laid a page-wide overlay
     * over the site from a text or select setting; #413 review).
     *
     * @param mixed $value
     */
    public static function cssDeclarationValue($value): string {
        $css = self::css($value);

        return str_contains($css, ';') ? '' : $css;
    }

    /**
     * A value printed where a template's CSS expects a VALUE (`color: {{ x }}`,
     * in a style attribute, a <style> element or the css template): css(), with
     * `;` written as the escape `\3B `, which cannot end the declaration. Without
     * it one setting could append declarations (`red; position:fixed;
     * inset:0; …`: a page-wide overlay; #413 review, reproduced in a browser).
     * Where the template prints a whole declaration list (`style="{{ x }}"`)
     * the value is left to css(): that slot is the template author's choice.
     *
     * @param mixed $value
     */
    public static function cssValue($value): string {
        return str_replace(';', '\3B ', self::css($value));
    }

    /**
     * A value printed inside a CSS string of the template's (`content: "{{ x }}"`):
     * css(), with the string's own quote and line breaks escaped, so the value
     * cannot end the string (a quote, or a newline that makes it a bad string)
     * and add declarations after it. `;` is escaped too (\3B is still `;`
     * inside a string): if a value printed before this one opened or closed a
     * string the template did not expect, this one is not really in a string.
     *
     * @param mixed $value
     */
    public static function cssString($value, string $quote = '"'): string {
        $quote = $quote === "'" ? "'" : '"';

        return strtr(self::css($value), [$quote => $quote === '"' ? '\22 ' : '\27 ', ';' => '\3B ', "\n" => '\A ', "\r" => '\D ', "\f" => '\C ']);
    }

    /** cssValue() inside SVG/MathML <style>, where `&` is decoded (see cssForeign()). @param mixed $value */
    public static function cssValueForeign($value): string {
        return str_replace('&', '\26 ', self::cssValue($value));
    }

    /** cssString() inside SVG/MathML <style>. @param mixed $value */
    public static function cssStringForeign($value, string $quote = '"'): string {
        return str_replace('&', '\26 ', self::cssString($value, $quote));
    }

    /** cssValue() inside a style="" attribute. @param mixed $value */
    public static function cssValueAttr($value): string {
        return self::attribute(self::cssValue($value));
    }

    /** cssString() inside a style="" attribute. @param mixed $value */
    public static function cssStringAttr($value, string $quote = '"'): string {
        return self::attribute(self::cssString($value, $quote));
    }

    /**
     * A value printed inside <script> (or a js template): safe inside a quoted
     * string of any kind and inside a template literal, and unable to close the
     * element. Quotes, backslash, backtick, `<`, `>` and line terminators
     * become \uXXXX escapes, valid in a JS string and in JSON alike, so
     * `Don't` is the same string as before and `</script>` cannot be written.
     *
     * A value printed OUTSIDE a string (`speed: {{ x }}`) is a number or it is
     * a script injection: numbers pass untouched here, anything else is the
     * template's to wrap in `|json_encode` (see TwigExtensions::jsonEncode()).
     *
     * @param mixed $value
     */
    public static function js($value): string {
        // Decoded first (see css()): `textContent = '{{ title }}'` showed the entities.
        $string = html_entity_decode(self::text($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($string === '' || !preg_match('/[\\\\\'"`$<>\x00-\x1F\x{2028}\x{2029}]/u', $string)) {
            return $string;
        }

        return preg_replace_callback(
            '/[\\\\\'"`$<>\x00-\x1F\x{2028}\x{2029}]/u',
            static fn (array $m): string => sprintf('\\u%04X', \WPOS\Support\Utf8::ord($m[0])),
            $string
        ) ?? '';
    }

    /**
     * A value printed in script CODE, outside any string: a number, a keyword
     * or, for anything else, a JSON string literal. `speed: {{ x }}` with
     * 5000 stays `speed: 5000`; with `alert(1)` it becomes the string
     * `"alert(1)"`, which does nothing. A template that wants an array or an
     * object prints it with `|json_encode`.
     *
     * @param mixed $value
     */
    public static function jsValue($value): string {
        $string = trim(self::text($value));
        if ($string === '' || preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?$/i', $string) || preg_match('/^0x[0-9a-f]+$/i', $string) || in_array($string, ['true', 'false', 'null', 'undefined', 'NaN', 'Infinity'], true)) {
            return $string;
        }
        $json = json_encode($string, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '""' : $json;
    }

    /**
     * script text inside SVG or MathML: the HTML parser reads `<script>` and
     * `<style>` there as ordinary markup, entities decoded, so an `&quot;` in a
     * value would become a quote. Ampersands are escaped on top of js().
     *
     * @param mixed $value
     */
    public static function jsForeign($value): string {
        return str_replace('&', '\\u0026', self::js($value));
    }

    /**
     * The same for CSS inside SVG or MathML.
     *
     * @param mixed $value
     */
    public static function cssForeign($value): string {
        return str_replace('&', '\\26 ', self::css($value));
    }

    /**
     * A value in script CODE inside an attribute (`onclick="go({{ x }})"`):
     * jsValue(), then encoded for the attribute.
     *
     * @param mixed $value
     */
    public static function jsValueAttr($value): string {
        return self::attribute(self::jsValue(html_entity_decode(self::text($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /**
     * A finished JS literal (json_encode output) inside an attribute: only
     * the attribute encoding.
     *
     * @param mixed $value
     */
    public static function jsLiteralAttr($value): string {
        return self::attribute(self::text($value));
    }

    /**
     * A value where a tag name goes (`<{{ tag }}>`): one of the elements a
     * widget legitimately makes configurable, else "div". Never a script,
     * style, frame, form-control or foreign-content element.
     *
     * @param mixed $value
     */
    public static function tagName($value): string {
        $tag = strtolower(trim(self::text($value)));

        return in_array($tag, self::TAG_NAMES, true) ? $tag : 'div';
    }

    /**
     * A value glued to the end of a tag name (`<h{{ level }}>`): digits only.
     *
     * @param mixed $value
     */
    public static function tagSuffix($value): string {
        return preg_replace('/[^0-9]/', '', self::text($value)) ?? '';
    }

    /**
     * A value where an attribute NAME goes (`{{ name }}="{{ value }}"`): data-*,
     * aria-*, or a plain attribute that cannot run script, load a URL or carry
     * a stylesheet or a document. Anything else (onfocus, href, style, srcdoc,
     * ...) becomes the inert `data-ewb-blocked`, so the value after it lands in
     * an attribute nothing reads.
     *
     * @param mixed $value
     */
    public static function attrKey($value): string {
        $name = strtolower(trim(self::text($value)));
        if (preg_match('/^(?:data|aria)-[a-z0-9_.:-]+$/', $name) || in_array($name, self::SAFE_ATTRIBUTES, true)) {
            return $name;
        }

        return 'data-ewb-blocked';
    }

    /**
     * A value glued to the end of a `data-` / `aria-` attribute name.
     *
     * @param mixed $value
     */
    public static function attrSlug($value): string {
        return preg_replace('/[^A-Za-z0-9_.:-]/', '', self::text($value)) ?? '';
    }

    /**
     * A value in a quoted attribute, encoded whatever it is, rich text
     * included: a Twig Markup is never escaped by autoescape, and `" onfocus="`
     * inside sanitised markup ends the attribute all the same.
     *
     * @param mixed $value
     */
    public static function attr($value): string {
        $text = self::text($value);

        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Exact strip needed: wp_strip_all_tags() would trim the attribute value, changing output.
        return self::html($value instanceof Markup ? strip_tags($text) : $text);
    }

    /**
     * A value that is (the start of) a URL in an attribute: href, src, action,
     * formaction, poster, data, cite, background, xlink:href, manifest.
     *
     * The value is entity-decoded FIRST — `java&#115;cript:` is `javascript:`
     * to the browser — then judged by its scheme, then re-encoded for the
     * attribute. A scheme WordPress does not allow (javascript:, vbscript:,
     * data:text/html, ...) empties the attribute, as esc_url does.
     *
     * @param mixed $value
     */
    public static function urlAttr($value): string {
        $decoded = html_entity_decode(self::text($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === '') {
            return '';
        }

        // Browsers ignore control characters and whitespace inside the scheme.
        $probe = preg_replace('/[\x00-\x20\x7F\x{A0}\x{2028}\x{2029}]+/u', '', $decoded) ?? '';
        // A value that STARTS with the colon is the tail of a scheme another expression printed before it
        // (`{{ a }}{{ b }}` with `javascript` and `:alert(1)`); no URL starts with one.
        if ($probe !== '' && $probe[0] === ':') {
            return '';
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $probe, $scheme)) {
            $allowed = self::allowedProtocols();
            if (!in_array(strtolower($scheme[1]), $allowed, true) && !preg_match(self::DATA_IMAGE, $probe)) {
                return '';
            }
        }

        return self::attribute($decoded);
    }

    /**
     * A value inside an inline event handler (`onclick="f('{{ x }}')"`): an
     * attribute the browser entity-decodes and THEN runs as script, so the
     * script escaping has to survive the decode — `&#039;` would come back as a
     * quote and end the string. The value is decoded, script-escaped, and only
     * then encoded for the attribute.
     *
     * @param mixed $value
     */
    public static function jsAttr($value): string {
        return self::attribute(self::js($value)); // js() decodes first
    }

    /**
     * A value that is (part of) a URL's SCHEME: a URL attribute whose template
     * text puts a literal `:` after it (`href="{{ kind }}:{{ number }}"`,
     * `src="{{ proto }}://{{ host }}"`). urlAttr() judges a value by its own
     * scheme and found none in `javascript`; the colon came from the template
     * (#413 review). The scheme is $prefix . value . $suffix, the template's
     * literal text around the value; the value is kept only when that is an
     * allowed scheme, and is otherwise dropped (the URL is left without one).
     *
     * @param mixed $value
     */
    public static function urlScheme($value, string $prefix = '', string $suffix = ''): string {
        $strip = static fn (string $s): string => preg_replace('/[\x00-\x20\x7F\x{A0}\x{2028}\x{2029}]+/u', '', $s) ?? '';
        $scheme = $strip(html_entity_decode(self::text($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($scheme === '' || !preg_match('/^[a-z0-9+.\-]+$/i', $scheme)) {
            return '';
        }
        $whole = strtolower($strip($prefix) . $scheme . $strip($suffix));

        return preg_match('/^[a-z]/', $whole) && in_array($whole, self::allowedProtocols(), true) ? self::attribute($scheme) : '';
    }

    /**
     * WordPress's esc_js() output inside an inline event handler, between
     * single quotes (`onclick="go('{{ x|esc_js }}')"`).
     *
     * esc_js() is WordPress's escaper for exactly this place, but it leaves a
     * character reference that was already in the value (`&#92;`, `&#39;`)
     * as it is, and the browser decodes the attribute before running it: the
     * reference became a real backslash or quote and ended the string (#413
     * review). Each reference here is decoded; one that stands for a character
     * that could end or bend a JS string is written as a \uXXXX escape
     * instead; the result is attribute-encoded, so what the browser runs is
     * esc_js()'s string with every such character inert. esc_js()'s own
     * `\'` and `&quot;` keep their meaning, so ordinary text is unchanged.
     *
     * @param mixed $value
     */
    public static function escJsAttr($value): string {
        $js = preg_replace_callback(
            '/&(?:#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i',
            static function (array $m): string {
                $char = html_entity_decode($m[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                if ($char === $m[0]) {
                    return $m[0]; // not a reference the browser knows: stays text (encoded below)
                }
                return preg_replace_callback(
                    '/[\\\\\'"`$<>\x00-\x1F\x7F\x{2028}\x{2029}]/u',
                    static fn (array $c): string => sprintf('\\u%04X', \WPOS\Support\Utf8::ord($c[0])),
                    $char
                ) ?? '';
            },
            self::text($value)
        ) ?? '';

        return self::attribute($js);
    }

    /** URL schemes a widget's URL attribute may use: WordPress's list, a few app deep links, filterable. */
    private static function allowedProtocols(): array {
        $allowed = array_merge(function_exists('wp_allowed_protocols') ? (array) wp_allowed_protocols() : self::FALLBACK_PROTOCOLS, self::APP_PROTOCOLS);
        if (function_exists('apply_filters')) {
            /**
             * The URL schemes a widget's URL attribute may start with (href, src, action, ...).
             * WordPress's list plus a few app deep links; never add javascript, vbscript or data.
             *
             * @param string[] $allowed Scheme names, lowercase, without the colon.
             */
            $allowed = (array) apply_filters('wpos/allowed_url_protocols', $allowed);
        }

        return array_map('strtolower', array_map('strval', $allowed));
    }

    /**
     * A value inside a style="" attribute: the same decode-then-escape order.
     *
     * @param mixed $value
     */
    public static function cssAttr($value): string {
        return self::attribute(self::css($value)); // css() decodes first
    }

    /**
     * A value inside srcdoc="": the browser decodes it and parses the result
     * as an HTML DOCUMENT, in this page's origin. Encoded twice, it arrives as
     * text.
     *
     * @param mixed $value
     */
    public static function srcdocAttr($value): string {
        return self::attribute(htmlspecialchars(self::text($value), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
    }

    /**
     * A value printed between attributes, where it can only be an attribute
     * NAME or a bare token (`<div {{ x }}>`). Everything but letters, digits
     * and `, . - _ :` becomes a numeric entity: a name cannot contain a space,
     * `=`, a quote or `>`, so an `onmouseover=alert(1)` value stays one inert
     * token instead of becoming an attribute.
     *
     * @param mixed $value
     */
    public static function bareAttr($value): string {
        return preg_replace_callback(
            '/[^A-Za-z0-9,.\-_:]/u',
            static fn (array $m): string => sprintf('&#x%X;', \WPOS\Support\Utf8::ord($m[0])),
            self::text($value)
        ) ?? '';
    }

    /**
     * A CSS <color>: a hex value, a colour function, a keyword or a var().
     * Anything else is '' so the declaration is dropped by the browser
     * instead of carrying a payload.
     *
     * @param mixed $value
     */
    public static function cssColor($value): string {
        $color = trim(self::text($value));
        if ($color === '') {
            return '';
        }
        $valid = preg_match('/^#[0-9a-f]{3,8}$/i', $color)
            || preg_match('/^[a-z]{3,30}$/i', $color)
            || preg_match('/^var\(\s*--[\w-]+\s*(?:,\s*[\w#.%\s\-]+)?\)$/i', $color)
            || preg_match('/^(?:rgb|rgba|hsl|hsla|hwb|lab|lch|oklab|oklch|color|color-mix|light-dark)\([\w\s.,%#()+\-\/]*\)$/i', $color);

        return $valid ? self::css($color) : '';
    }

    /**
     * A CSS number, length or keyword (`24`, `-1.5`, `50%`, `2em`, `auto`,
     * `calc(...)`). Anything else is $fallback: for a size, "0" is safer than
     * a hole that would shift the other values of a shorthand.
     *
     * @param mixed $value
     */
    public static function cssNumber($value, string $fallback = '0'): string {
        $number = trim(self::text($value));
        if ($number === '') {
            return $fallback;
        }
        $valid = preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?(?:%|[a-z]{1,5})?$/i', $number)
            || preg_match('/^(?:auto|inherit|initial|unset|revert|none|normal|min-content|max-content|fit-content)$/i', $number)
            || self::isCssMath($number);

        return $valid ? $number : $fallback;
    }

    /**
     * A CSS font-family list: names (quoted or not), commas, and a var(). A
     * value that needs anything else — a semicolon, a brace, a bracket, a
     * function, a backslash — is not a font list and comes back empty.
     *
     * @param mixed $value
     */
    public static function cssFontFamily($value): string {
        $font = trim(self::text($value));
        if ($font === '') {
            return '';
        }
        $valid = (preg_match('/^[\w\s\-,.\'"\x{80}-\x{10FFFF}]+$/u', $font) && substr_count($font, '"') % 2 === 0 && substr_count($font, "'") % 2 === 0)
            || preg_match('/^var\(\s*--[\w-]+\s*\)$/i', $font);

        return $valid ? self::css($font) : '';
    }

    /**
     * calc() / min() / max() / clamp() / var(--x) made of nothing but numbers,
     * units, operators, commas, parentheses, the four function names and
     * custom-property references: no url(), no comment opener, no string.
     */
    private static function isCssMath(string $value): bool {
        if (!preg_match('/^(?:calc|min|max|clamp|var)\(/i', $value) || str_contains($value, '/*') || str_contains($value, '*/')) {
            return false;
        }
        $rest = preg_replace('/var\(\s*--[\w-]+\s*\)/i', '0', $value) ?? '';
        $rest = preg_replace('/\b(?:calc|min|max|clamp)(?=\()/i', '', $rest) ?? '';
        $rest = preg_replace('/[+-]?(?:\d+\.?\d*|\.\d+)(?:%|[a-z]{1,5})?/i', '0', $rest) ?? '';

        return (bool) preg_match('/^[0\s,+\-*\/()]*$/', $rest);
    }

    /**
     * A CSS unit: one of the units CSS has, else "px".
     *
     * @param mixed $value
     */
    public static function cssUnit($value): string {
        $unit = strtolower(trim(self::text($value)));
        $known = ['px', 'em', 'rem', '%', 'vh', 'vw', 'vmin', 'vmax', 'svh', 'lvh', 'dvh', 'pt', 'pc', 'cm', 'mm', 'in', 'ch', 'ex', 'fr', 'deg', 'rad', 'turn', 's', 'ms'];

        return in_array($unit, $known, true) ? $unit : 'px';
    }

    /**
     * A URL that goes inside `url(...)` (quoted or not): http(s), a relative
     * URL or a raster data: image; the characters that end a `url()` token or
     * its quotes are percent-encoded, which a URL treats as the same URL.
     *
     * @param mixed $value
     */
    public static function cssUrl($value): string {
        $url   = trim(preg_replace('/[\x00-\x1F\x7F]/', '', self::text($value)) ?? '');
        $probe = preg_replace('/[\x00-\x20\x7F]+/', '', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
        if ($url === '') {
            return '';
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $probe, $scheme)
            && !in_array(strtolower($scheme[1]), ['http', 'https'], true)
            && !preg_match(self::DATA_IMAGE, $probe)
        ) {
            return '';
        }

        return strtr($url, ["'" => '%27', '"' => '%22', '(' => '%28', ')' => '%29', '\\' => '%5C', '<' => '%3C', '>' => '%3E', ' ' => '%20', '{' => '%7B', '}' => '%7D']);
    }

    /** A value that would run script if the browser read it as CSS. */
    private static function looksLikeCssScript(string $css): bool {
        // Undo what a stylesheet would: escapes (`java\73 cript`), comments, whitespace.
        $probe = preg_replace_callback('/\\\\([0-9a-f]{1,6})\s?/i', static function (array $m): string {
            $code = hexdec($m[1]);
            return $code > 0 && $code < 0x110000 ? \WPOS\Support\Utf8::chr($code) : '';
        }, $css) ?? $css;
        $probe = preg_replace(['#/\*.*?\*/#s', '/\s+/'], '', $probe) ?? $probe;

        return (bool) preg_match('/(?:javascript|vbscript|livescript|mocha):|expression\(|-moz-binding|behavior:|@import|data:text\/html/i', $probe);
    }

    /** Encode a decoded value for an attribute: every `& < > " '` becomes an entity, none is spared. */
    private static function attribute(string $value): string {
        return str_replace('&apos;', '&#039;', htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
    }
}
