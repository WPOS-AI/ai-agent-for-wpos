<?php
/**
 * WPOS widget template -> Elementor V4 atomic Twig template.
 *
 * The two dialects are close enough that most of this is rewriting rather than
 * translating: both are Twig, both address values as `settings.<name>`. What
 * differs:
 *
 *  - WPOS scopes CSS on `#{{ uc_id }}`; the atomic context calls that `id`, so
 *    the compiled template wraps the markup in `#ewb-{{ id }}` and rewrites the
 *    selectors to match.
 *  - WPOS renders with autoescape OFF and a filter allowlist that includes the
 *    WordPress escapers, so `esc_html`/`esc_attr`/`esc_url` are rewritten to
 *    their Twig equivalents and every value is given an explicit escape.
 *  - A WPOS switcher stores "yes"; a V4 boolean prop stores true, so
 *    `settings.x == 'yes'` becomes `settings.x`.
 *
 * The output has to run in two places: Twig on the server for the front end, and
 * Twing (@elementor/twing) in the editor canvas. Nothing here may depend on a
 * filter Elementor registers only on the PHP side, and nothing may depend on
 * autoescape — the two engines do not agree on it (see escapeByContext).
 *
 * @package WPOS\Widget\Atomic
 */

namespace WPOS\Widget\Atomic;

defined('ABSPATH') || exit;

use WPOS\Template\CodeTextShield;
use WPOS\Template\InlineCodeShield;
use WPOS\Template\OutputEscaper;
use WPOS\Template\TemplateEscaper;
use WPOS\Widget\WidgetDefinition;

final class TemplateCompiler {

    /**
     * `</` inside a <style> or <script> would end the block early; `<\/`
     * means the same inside a CSS or JavaScript string.
     */
    private const NEUTRALISE_CLOSE = "|replace({'</': '<\\\\/'})";

    /**
     * A value printed BARE in JavaScript (`var n = {{ settings.n }};`, not
     * inside a string literal) is printed as a JSON literal: valid JS for a
     * number, a boolean, null and a string alike, where `e('js')` — right
     * inside a string — gave `\x2D1` for -1 and `var b = ;` for ''.
     *
     * The options are PHP's JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
     * | JSON_UNESCAPED_LINE_TERMINATORS (64 | 256 | 2048). The canvas engine
     * (Twing) implements json_encode as JSON.stringify and accepts the
     * argument without reading it; with these PHP prints `/`, non-ASCII and
     * U+2028/9 as JSON.stringify does, so both engines print the same text
     * (verified value by value, see FinalReviewTest). `</` is neutralised
     * after, as for every value inside a script.
     */
    private const JSON_LITERAL = '|json_encode(2368)';

    /**
     * Filters that transform a value while it is still data — their output
     * is what the reader would have typed, not markup — so the escape goes
     * after them: `settings.t|striptags|slice(0, 20)` strips and cuts the
     * real text, then escapes what is left. Everything else (`nl2br`,
     * `default`, `split`, `join`) either produces markup from the data or
     * merges it with a template literal, so the escape goes before it.
     *
     * `e`/`escape` here are the ones left in place: a non-HTML strategy such
     * as `e('url')`, whose output is data to the HTML escape that follows.
     */
    private const DATA_FILTERS = [
        'upper', 'lower', 'title', 'capitalize', 'trim', 'striptags', 'slice', 'replace',
        'first', 'last', 'date', 'length', 'json_encode', 'e', 'escape',
    ];

    /** Operators whose operands feed a boolean, not the output. */
    private const COMPARISONS = [ '==', '!=', '<', '>', '<=', '>=', '<=>' ];

    /** Operators that compute a number — from values that must stay values. */
    private const ARITHMETIC = [ '+', '-', '*', '/', '%', '**', '//' ];

    /** `wpos_url` as a string, inside a URL guard's map() (see valueGuard()). */
    private const GUARD_STRING = "(wpos_url ~ '')";

    /**
     * Filters whose result is never a list: a value read through one of
     * them last needs no runtime list check (see listGuard()). Any other
     * value — `|first`, `|slice`, `|default`, no filter at all — may be a
     * list or a hash whatever the control's type says.
     */
    private const SCALAR_FILTERS = [ 'upper', 'lower', 'title', 'capitalize', 'trim', 'striptags', 'date', 'length', 'json_encode' ];

    /** Loop counters: `loop.index ~ item.title` prints a number, not the list. */
    private const LOOP_COUNTERS = [ 'index', 'index0', 'revindex', 'revindex0', 'first', 'last', 'length' ];

    /**
     * Why a print inside <script> or <style> within <svg>/<math> is refused:
     * there the browser decodes entities and reads tags in what looks like
     * code, so neither the JS nor the CSS rule holds (`&quot;` in a value
     * becomes a real quote), and the classic renderer's foreign-content
     * filters have no core-Twig equivalent.
     */
    private const FOREIGN_RAW_TEXT = 'A Twig value is printed inside a <script> or <style> within an <svg> or <math> element, where the browser decodes entities and reads tags in the script or style. The V4 element cannot escape a value for that, as the classic widget does, so this widget stays classic. Move the script or style out of the svg/math element, or place the classic widget.';

    /** Why a print after markup the compiler and a browser read differently in <svg>/<math> is refused (foreignMisreadAt()). */
    private const FOREIGN_MISREAD = 'A Twig value is printed after a CDATA section inside an <svg> or <math> element, or after a comment inside an SVG/MathML <script> or <style>. The browser reads the markup after it differently from the V4 compiler, so this widget stays classic. Remove the CDATA section or comment, or place the classic widget.';

    /** Why JavaScript after an unclosed <svg>/<math> is refused (see compile()). */
    private const FOREIGN_OPEN = 'The HTML template leaves an <svg> or <math> element open, so the widget\'s JavaScript, which prints Twig values, would run inside it, where the browser decodes entities in a script. The V4 element cannot escape a value for that, so this widget stays classic. Close the svg/math element, or place the classic widget.';

    /** Words Twig's lexer treats as operators or literals, never as variables. */
    private const KEYWORDS = [ 'and', 'or', 'not', 'in', 'is', 'matches', 'starts', 'ends', 'has', 'with', 'some', 'every', 'true', 'false', 'null', 'none' ];

    /**
     * @param WidgetDefinition $definition Source widget.
     * @param array            $controls   Flattened controls (see AtomicCompiler).
     * @param bool             $wrapRoot   Whether to add the id/classes wrapper
     *   div around the compiled markup. True for an ordinary widget body,
     *   which is a fragment with no root of its own. False for a compound
     *   child's body: CompoundCompiler::injectRootAttributes() has already put
     *   the id, interaction id and classes prop onto the body's own single
     *   root tag, so a second wrapper here would double it — literally two
     *   nested divs with the same id, one of them from nothing the widget
     *   author wrote.
     * @return array{ok: bool, twig: string, errors: string[], warnings: string[]}
     */
    public static function compile( WidgetDefinition $definition, array $controls, bool $wrapRoot = true ): array {
        $errors   = [];
        $warnings = [];

        $html = (string) $definition->getHtmlTemplate();
        $css  = (string) $definition->getCssTemplate();
        $js   = (string) $definition->getJsTemplate();

        if ( trim( $html ) === '' ) {
            $errors[] = 'The widget has no HTML template.';
        }

        // The atomic template renders in Elementor's Twig, which has no
        // sandbox: TemplatePolicy is that sandbox, applied here. Each part is
        // its own template, checked as written.
        foreach ( [ $html, $css, $js ] as $part ) {
            $errors = array_merge( $errors, TemplatePolicy::violations( $part ) );
        }
        $errors = array_values( array_unique( $errors ) );

        if ( strpos( $html, '{#' ) !== false || strpos( $css, '{#' ) !== false || strpos( $js, '{#' ) !== false ) {
            $errors[] = 'Template contains a Twig comment opener "{#", which is not allowed.';
        }

        $html = self::rewriteUrlFilters( $html, $errors );
        $css  = self::rewriteUrlFilters( $css, $errors );
        $js   = self::rewriteUrlFilters( $js, $errors );
        $html = self::rewriteFilters( $html );
        $css  = self::rewriteFilters( $css );
        $js   = self::rewriteFilters( $js );

        // A `{% set %}` alias is escaped where it is read, like every other
        // value; an escape the author put on the assignment
        // (`{% set u = settings.t|esc_url %}`) has to go for the same reason
        // theirs go from a print — kept, the read's own escape made it
        // `a&amp;amp;b` on the front end (Twig's explicit `e` does not
        // recognise its own Markup; only autoescape does) and `a&amp;b` in
        // the canvas (Twing's does).
        $html = self::stripSetEscapes( $html );
        $css  = self::stripSetEscapes( $css );
        $js   = self::stripSetEscapes( $js );

        $shape = self::shape( $controls );

        $html = self::rewriteSwitchers( $html, $shape['booleans'], $shape['repeaters'] );

        // Scope first: `{{ uc_id }}` has to become `ewb-{{ id }}` before the
        // escaping pass, which would otherwise turn it into `{{ (uc_id)|e }}`
        // — a form the scope rewrite no longer recognises, leaving an empty id
        // in every ARIA reference, anchor and inline script.
        $html = self::rewriteScope( $html );
        $css  = self::rewriteScope( $css );
        $js   = self::rewriteScope( $js );

        // The widget's own <script> follows the markup (assemble()): after an
        // <svg> the markup leaves open, it is an SVG script.
        if ( TemplateMarkup::expressions( $js ) !== []
            && TemplateMarkup::inForeignContent( TemplateMarkup::tags( TemplateEscaper::scanCopy( $html ) ), strlen( $html ) ) ) {
            $errors[] = self::FOREIGN_OPEN;
        }

        $html   = self::escapeByContext( $html, $shape, $errors );
        $errors = array_values( array_unique( $errors ) );
        $css    = self::escapeBlock( $css, 'style', $shape );
        $js   = self::escapeBlock( $js, 'script', $shape );

        if ( $js !== '' ) {
            $warnings[] = 'The widget has JavaScript. It runs on the front end; the editor canvas renders the markup without executing it.';
        }

        $twig = self::assemble( $html, $css, $js, $wrapRoot );

        // The backstop for everything above: a rewrite that produced Twig
        // the engine cannot parse used to ship and render as nothing, since
        // Elementor swallows the error. Only when the source itself was
        // fine — otherwise the policy's message already says what is wrong.
        if ( $errors === [] ) {
            $parseError = TemplatePolicy::parseError( $twig );
            if ( $parseError !== null ) {
                $errors[] = 'The compiled template does not parse, so it was not written: ' . $parseError;
            }
        }

        return [
            'ok'       => $errors === [],
            'twig'     => $twig,
            'errors'   => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * What the escaper needs to know about each name: which top-level
     * controls are switchers (rewriteSwitchers), which carry markup, which
     * hold a list or an object rather than a value, and the same for each
     * repeater's own fields, read through that repeater's loop variable and
     * only inside that repeater's loop. Scoping the field names to their
     * own loop matters: two repeaters (or a repeater and a top-level
     * control) routinely reuse a field name like "mode" or "text" with
     * different types.
     *
     * @return array{booleans: string[], markup: string[], arrays: string[], repeaters: array<string,array{switchers: string[], markup: string[]}>}
     */
    private static function shape( array $controls ): array {
        $shape = [ 'booleans' => [], 'markup' => [], 'arrays' => [ 'classes' ], 'repeaters' => [] ];

        foreach ( $controls as $control ) {
            $name = (string) ( $control['name'] ?? '' );
            $type = (string) ( $control['type'] ?? '' );
            if ( $name === '' ) {
                continue;
            }

            if ( $type === 'switcher' ) {
                $shape['booleans'][] = $name;
            } elseif ( $type === 'wysiwyg' ) {
                $shape['markup'][] = $name;
            } elseif ( $type === 'slider' ) {
                $shape['arrays'][] = $name;
            } elseif ( $type === 'repeater' ) {
                $shape['arrays'][] = $name;
                $scope = [ 'switchers' => [], 'markup' => [] ];
                foreach ( (array) ( $control['fields'] ?? [] ) as $field ) {
                    if ( ! is_array( $field ) || empty( $field['name'] ) ) {
                        continue;
                    }
                    if ( ( $field['type'] ?? '' ) === 'switcher' ) {
                        $scope['switchers'][] = (string) $field['name'];
                    } elseif ( ( $field['type'] ?? '' ) === 'wysiwyg' ) {
                        $scope['markup'][] = (string) $field['name'];
                    }
                }
                $shape['repeaters'][ $name ] = $scope;
            }
        }

        return $shape;
    }

    /**
     * `#{{ uc_id }}` is WPOS's per-instance scope. The atomic render context
     * exposes the element id as `id`, and the compiled wrapper carries
     * `id="ewb-{{ id }}"`, so every scoped selector still resolves.
     */
    private static function rewriteScope( string $source ): string {
        return preg_replace( '/\{\{\s*uc_id\s*\}\}/', 'ewb-{{ id }}', $source ) ?? $source;
    }

    /**
     * Makes every value's escaping explicit.
     *
     * The same template renders twice: through Twig in PHP on the front end and
     * through Twing in the editor canvas. Their autoescape defaults are NOT the
     * same — for a template name with no file extension PHP guesses `html` and
     * escapes, Twing escapes nothing — so a widget written to rely on either one
     * looks different in the editor than on the site. Verified on 4.3.0-beta3:
     * `&` came out `&amp;` on the front end and `&` in the canvas, and a `<code>`
     * tag in a default rendered as text in one and as an element in the other.
     *
     * So nothing is left to autoescape. The escape is applied to the DATA —
     * each `settings.x`, `item.field`, or variable the expression reads —
     * and the printed result is marked `raw`, so what the template itself
     * produces survives: the `<br />` of `{{ settings.t|nl2br }}`, the
     * `</li><li>` of `|join('</li><li>')`, the `&rarr;` of a `|default('Read
     * more &rarr;')`. The escape is chosen by where the value is printed
     * (see rewritePrint()): `e` in text and quoted attributes, `e('js')`
     * inside <script>, none inside <style>; an unquoted attribute value is
     * escaped whole with `e('html_attr')`, since template markup has no
     * meaning there. A markup-bearing field is printed as it was saved,
     * where it has already been through wp_kses_post (see PropMap).
     *
     * Plain text is escaped rather than stripped because the two engines do not
     * agree on malformed markup either: a widget whose icon is the literal
     * string "</>" lost it on the front end (PHP striptags removes it) and kept
     * it in the canvas (Twing does not).
     *
     * A print the compiled template cannot make safe without the classic
     * filters — inside srcdoc, or the value of an attribute whose name Twig
     * assembles — adds its reason to $errors instead (see tagPosition()).
     *
     * @param array    $shape  shape( $controls ).
     * @param string[] $errors Compile errors, appended to.
     */
    private static function escapeByContext( string $source, array $shape, array &$errors ): string {
        // The classic escaper's scan copy: a tag whose name Twig prints
        // (`<{{ tag }} href="{{ u }}">`) is still a tag, with attributes.
        $tags   = TemplateMarkup::tags( TemplateEscaper::scanCopy( $source ) );
        $loops  = self::loopScopes( $source, $shape['repeaters'], 'markup', true );
        $sets   = self::arraySets( $source, $shape );
        $misread = self::foreignMisreadAt( $source, $tags );
        $result = '';
        $offset = 0;

        foreach ( TemplateMarkup::expressions( $source ) as $print ) {
            $position   = $print['start'];
            $expression = substr( $source, $print['expr_start'], $print['expr_end'] - $print['expr_start'] );

            $result .= substr( $source, $offset, $position - $offset );

            if ( $misread !== null && $position > $misread ) {
                $errors[] = self::FOREIGN_MISREAD;
            }

            // The attribute question first: an interpolation inside the
            // `<script …>` tag itself (`src="{{ x }}"`) is an attribute, not
            // script content.
            $attribute = self::attributeContext( $tags, $position );
            if ( $attribute !== false ) {
                $context = $attribute;
                $place   = trim( $expression ) === '' ? null : self::tagPosition( $source, $tags, $print );
                if ( $place !== null && $place[0] === 'refuse' ) {
                    $errors[] = $place[1];
                } elseif ( $place !== null ) {
                    $expression = self::nameGuard( trim( $expression ), $place[0] );
                } elseif ( $attribute !== 'handler' ) {
                    $expression = self::guardUrlPart( $source, $tags, $print, $expression );
                }
            } else {
                // Inside an inline <script> or <style> in the markup: the
                // same rule as the widget's own JS and CSS.
                $context = TemplateMarkup::rawTextElementAt( $tags, $position ) ?? 'text';
                if ( $context !== 'text' && TemplateMarkup::inForeignContent( $tags, $position ) ) {
                    $errors[] = self::FOREIGN_RAW_TEXT;
                }
                if ( $context === 'script' ) {
                    $context = self::scriptContext( $source, (int) TemplateMarkup::rawTextContentStart( $tags, $position ), $position );
                }
            }

            $result .= '{{' . $print['open'] . ' '
                . self::rewritePrint( $expression, $context, $shape, self::loopsAt( $loops, $position ), $sets )
                . ' ' . $print['close'] . '}}';

            $offset = $print['end'];
        }

        return $result . substr( $source, $offset );
    }

    /**
     * The offset after which the scanner's reading of $source may not be
     * the browser's, because of foreign content, or null. Inside <svg> or
     * <math>, a `<![CDATA[` section is text (a `</svg>` or `</script>` in
     * it closes nothing), and so is a comment inside a <script> or <style>,
     * which the browser parses as markup there. The scanner reads neither,
     * so after either it may place a print outside a script that a browser
     * runs it in. Twig blocks are skipped: a literal inside one is not
     * markup.
     *
     * @param array $tags tags() of the scan copy of $source.
     */
    private static function foreignMisreadAt( string $source, array $tags ): ?int {
        $length = strlen( $source );
        for ( $i = 0; $i < $length; $i++ ) {
            if ( $source[ $i ] === '{' ) {
                $end = TemplateMarkup::twigBlockEndAt( $source, $i );
                if ( $end !== null ) {
                    $i = $end - 1;
                    continue;
                }
            }
            if ( $source[ $i ] !== '<' ) {
                continue;
            }
            $cdata   = strncasecmp( substr( $source, $i, 9 ), '<![CDATA[', 9 ) === 0;
            $comment = ! $cdata && substr( $source, $i, 4 ) === '<!--' && TemplateMarkup::rawTextElementAt( $tags, $i ) !== null;
            if ( ( $cdata || $comment ) && TemplateMarkup::inForeignContent( $tags, $i ) ) {
                return $i;
            }
        }

        return null;
    }

    /**
     * A print in a URL attribute, with the check the classic renderer's
     * TemplateEscaper gives it automatically, decided by the same
     * TemplateEscaper::urlPart(): at the start of the URL, urlAttr()'s
     * scheme check (urlGuard()); in the scheme, urlScheme()'s (schemeGuard());
     * one of several prints in one scheme, nothing. Elementor saves a plain
     * text control with sanitize_text_field only, and older values were
     * saved before any sanitizer, so the check has to happen here. Anywhere
     * later in the URL the value cannot pick the scheme, and HTML escaping
     * is its protection, as in classic.
     */
    private static function guardUrlPart( string $source, array $tags, array $print, string $expression ): string {
        $attr = self::attributeAt( $tags, $print['start'] );
        $part = $attr === null || trim( $expression ) === '' ? null : TemplateEscaper::urlPart( strtolower( $attr['name'] ), $source, $attr, $print );

        switch ( $part[0] ?? '' ) {
            case 'url':
                return self::urlGuard( trim( $expression ), false );
            case 'scheme':
                return self::schemeGuard( trim( $expression ), $part[1], $part[2] );
            case 'scheme_none':
                return "''";
            default:
                return $expression;
        }
    }

    /**
     * What a print inside a tag decides beyond an attribute's value, where
     * the classic renderer applies a filter of its own (TemplateEscaper::
     * filterFor()) and the compiled template needs a check or a refusal:
     *
     *  - ['tag']: the whole tag name (`<{{ tag }}>`, `</{{ tag }}>`), held to
     *    classic's tagName() list (nameGuard());
     *  - ['digits']: part of a tag name or glued to one (`<h{{ level }}>`,
     *    `<{{ a }}{{ b }}>`, `<s{{ a }}{{ b }}>`), held to digits;
     *  - ['key']: a whole attribute name (`{{ name }}="…"`), held to
     *    classic's attrKey() list;
     *  - ['refuse', reason]: a value in srcdoc — the browser parses the
     *    decoded value as a document, and classic's srcdocAttr() sanitizer
     *    has no core-Twig equivalent — or in the value of an attribute whose
     *    name Twig assembles (`src{{ x }}="…"`, `src{% if %}doc{% endif %}="…"`),
     *    which could be srcdoc, an event handler or a URL;
     *  - null: an ordinary attribute value, or a bare token (`<input {{ x }}>`),
     *    which the attribute escape keeps one inert name.
     *
     * Read off the same scan copy as the attribute contexts, so a tag whose
     * name Twig prints still has attributes.
     */
    private static function tagPosition( string $source, array $tags, array $print ): ?array {
        $tag = TemplateMarkup::tagAt( $tags, $print['start'] );
        if ( $tag === null ) {
            return null;
        }
        $nameStart = $tag['start'] + 1 + ( $tag['closing'] ? 1 : 0 );
        $nameEnd   = $nameStart + strlen( $tag['name'] );
        if ( $print['start'] >= $nameStart && $print['end'] <= $nameEnd ) {
            return [ $print['start'] === $nameStart && $print['end'] === $nameEnd ? 'tag' : 'digits' ];
        }

        $srcdoc  = 'A Twig value is printed inside an iframe srcdoc attribute, which the browser parses as a document. The V4 element cannot sanitize that document as the classic widget does, so this widget stays classic. Keep srcdoc fixed text, or place the classic widget.';
        $dynamic = 'A Twig value is printed in an attribute whose name is put together by Twig (such as src{{ x }}="…" or a name split by {% if %}), which the V4 element cannot check, so this widget stays classic. Print the whole name as one value ({{ name }}="…"), use a fixed or data-/aria- name, or place the classic widget.';

        $attrs = $tag['attrs'];
        foreach ( $attrs as $index => $attr ) {
            if ( $attr['value'] !== null && $print['start'] >= $attr['value_start'] && $print['end'] <= $attr['value_end'] ) {
                if ( strtolower( $attr['name'] ) === 'srcdoc' ) {
                    return [ 'refuse', $srcdoc ];
                }
                return self::attributeName( $source, $attrs, $index, $nameEnd, true ) === 'dynamic' ? [ 'refuse', $dynamic ] : null;
            }
        }

        foreach ( $attrs as $index => $attr ) {
            if ( $attr['name'] !== '' || $print['start'] < $attr['start'] || $print['end'] > $attr['end'] ) {
                continue;
            }
            $first = $index;
            while ( $first > 0 && $attrs[ $first - 1 ]['end'] === $attrs[ $first ]['start'] && $attrs[ $first - 1 ]['value'] === null ) {
                $first--;
            }
            if ( $attrs[ $first ]['start'] === $nameEnd ) {
                return [ 'digits' ];
            }

            // The value after a Twig-printed name (`{{ k }}="{{ v }}"`), which
            // the scanner does not read as a value: judged by that name.
            $equals = self::strayValueEquals( $source, $tag, $print['start'] );
            if ( $equals !== null ) {
                $last = null;
                foreach ( $attrs as $at => $candidate ) {
                    if ( $candidate['end'] <= $equals && trim( substr( $source, $candidate['end'], $equals - $candidate['end'] ) ) === '' ) {
                        $last = $at;
                    }
                }
                $name = $last === null ? 'dynamic' : self::attributeName( $source, $attrs, $last, $nameEnd, false );
                if ( $name === 'srcdoc' ) {
                    return [ 'refuse', $srcdoc ];
                }
                return $name === 'dynamic' ? [ 'refuse', $dynamic ] : null;
            }

            return $first === $index && preg_match( '/\G\s*=/', $source, $m, 0, $print['end'] ) ? [ 'key' ] : null;
        }

        return null;
    }

    /**
     * The name of the attribute that ends with attrs[$last], as far as the
     * value printed after it is concerned: the name itself (lowercase) when
     * nothing but `{% %}` tags stands glued in front of the scanned name
     * (`{% if x %}title="…"`); 'guarded' for a whole name printed by one
     * value, which tagPosition() checks as a 'key'; 'inert' for a data- or
     * aria- name, or one glued to the tag name (no attribute at all);
     * 'dynamic' for anything else Twig puts together.
     *
     * @param bool $valued Whether attrs[$last] carries the value (a scanned
     *                     attribute) or ends just before a stray `=`.
     */
    private static function attributeName( string $source, array $attrs, int $last, int $nameEnd, bool $valued ): string {
        $first = $last;
        while ( $first > 0 && $attrs[ $first - 1 ]['end'] === $attrs[ $first ]['start'] && $attrs[ $first - 1 ]['value'] === null ) {
            $first--;
        }
        if ( $attrs[ $first ]['start'] === $nameEnd ) {
            return 'inert';
        }
        if ( preg_match( '/^(?:data|aria)-/i', $attrs[ $first ]['name'] ) ) {
            return 'inert';
        }

        $twig = static fn( array $attr, string $open ): bool => $attr['name'] === '' && substr( $source, $attr['start'], 2 ) === $open;
        if ( ! $valued && $first === $last && $twig( $attrs[ $last ], '{{' ) ) {
            return 'guarded';
        }
        for ( $at = $first; $at < $last; $at++ ) {
            if ( ! $twig( $attrs[ $at ], '{%' ) ) {
                return 'dynamic';
            }
        }

        return $attrs[ $last ]['name'] === '' ? 'dynamic' : strtolower( $attrs[ $last ]['name'] );
    }

    /**
     * The offset of the `=` whose value contains $position in $tag when
     * that value is one the scanner did not read as an attribute's — quoted
     * or not, after a Twig-printed name — or null. Twig blocks count as
     * value text and their quotes as nothing.
     */
    private static function strayValueEquals( string $source, array $tag, int $position ): ?int {
        $text = (string) preg_replace_callback(
            TemplateMarkup::TWIG_BLOCK,
            static fn( array $m ): string => str_repeat( "\x01", strlen( $m[0] ) ),
            substr( $source, $tag['start'], $position - $tag['start'] )
        );
        $length = strlen( $text );
        $quote  = '';
        $equals = null;

        for ( $i = 0; $i < $length; $i++ ) {
            $char = $text[ $i ];
            if ( $quote !== '' ) {
                if ( $char === $quote ) {
                    $quote  = '';
                    $equals = null;
                }
                continue;
            }
            if ( $equals !== null ) {
                if ( ctype_space( $char ) ) {
                    $equals = null; // an unquoted value ends at whitespace
                }
                continue;
            }
            if ( $char === '=' ) {
                $j = $i + 1;
                while ( $j < $length && ctype_space( $text[ $j ] ) ) {
                    $j++;
                }
                $equals = $i;
                if ( $j < $length && ( $text[ $j ] === '"' || $text[ $j ] === "'" ) ) {
                    $quote = $text[ $j ];
                }
                $i = $j < $length && $quote !== '' ? $j : $j - 1;
            }
        }

        return $equals === null ? null : $tag['start'] + $equals;
    }

    /**
     * $value held to what classic allows where it is printed (tagPosition()):
     * a tag name from OutputEscaper::TAG_NAMES, else 'div' (tagName()); an
     * attribute name from SAFE_ATTRIBUTES or data-/aria-, else the inert
     * 'data-ewb-blocked' (attrKey()); digits, else ''. Core Twig only, so
     * Twig and Twing agree: the allowed text is ASCII, surrounded by at most
     * spaces, before it is trimmed and lowercased. Unlike classic, a value
     * with a tab or newline around it gets the fallback, and a value with
     * anything but digits prints no digits at all (classic keeps its digits).
     */
    private static function nameGuard( string $value, string $kind ): string {
        $list = static fn( array $names ): string => implode( '|', array_map( static fn( string $name ): string => preg_quote( $name, '/' ), $names ) );

        switch ( $kind ) {
            case 'tag':
                return self::valueGuard( $value, self::GUARD_STRING . ' matches ' . json_encode( '/^ *(?:' . $list( OutputEscaper::TAG_NAMES ) . ') *$/i' ), '|trim|lower', "'div'" );
            case 'key':
                return self::valueGuard( $value, self::GUARD_STRING . ' matches ' . json_encode( '/^ *(?:(?:data|aria)-[a-z0-9_.:-]+|' . $list( OutputEscaper::SAFE_ATTRIBUTES ) . ') *$/i' ), '|trim|lower', "'data-ewb-blocked'" );
            default:
                return self::valueGuard( $value, self::GUARD_STRING . ' matches ' . json_encode( '/^[0-9]+$/' ), '' );
        }
    }

    /**
     * Every value in the widget's own CSS or JavaScript template, escaped the
     * same way as a value inside an inline <style> or <script>.
     */
    private static function escapeBlock( string $source, string $kind, array $shape ): string {
        $loops  = self::loopScopes( $source, $shape['repeaters'], 'markup', true );
        $sets   = self::arraySets( $source, $shape );
        $result = '';
        $offset = 0;

        foreach ( TemplateMarkup::expressions( $source ) as $print ) {
            $expression = substr( $source, $print['expr_start'], $print['expr_end'] - $print['expr_start'] );
            $context    = $kind === 'script' ? self::scriptContext( $source, 0, $print['start'] ) : $kind;

            $result .= substr( $source, $offset, $print['start'] - $offset );
            $result .= '{{' . $print['open'] . ' '
                . self::rewritePrint( $expression, $context, $shape, self::loopsAt( $loops, $print['start'] ), $sets )
                . ' ' . $print['close'] . '}}';
            $offset  = $print['end'];
        }

        return $result . substr( $source, $offset );
    }

    /**
     * Which of the two script contexts a print at $position is in:
     * 'script' inside a JS string literal, where `e('js')` is the escape,
     * or 'script_value' bare in the code, where the value is printed as a
     * JSON literal (see JSON_LITERAL).
     *
     * @param int $start Where the script text begins in $source (0 for the
     *                   widget's own JS; just after the `<script>` tag for
     *                   an inline one).
     */
    private static function scriptContext( string $source, int $start, int $position ): string {
        return self::insideJsString( $source, $start, $position ) ? 'script' : 'script_value';
    }

    /**
     * Whether $position in $source is inside a JavaScript string literal,
     * read from $start: '…', "…" and `…` (a template literal counts as a
     * string; inside its `${ … }` is code again), with backslash escapes,
     * skipping `//` and `/* *​/` comments and regex literals — a quote inside
     * one opens nothing — and stepping over every Twig block before the
     * position as one unit, since `{{ settings.t|default('x') }}` has
     * quotes of its own. An unterminated single- or double-quoted string
     * ends at the line, as it does for the browser.
     *
     * Small on purpose: this reads only enough JavaScript to answer the one
     * question, and where it cannot be sure (an odd regex) the value gets
     * one of the two escapes, both of which are safe — the wrong one only
     * prints an ugly value, never an unescaped one.
     */
    public static function insideJsString( string $source, int $start, int $position ): bool {
        $i       = $start;
        $state   = 'code';
        $quote   = '';
        $nesting = []; // for each open `${` inside a template literal: its brace depth
        $lastSig = ''; // the last significant character of code, for the regex question
        $lastWord = '';

        while ( $i < $position ) {
            $char = $source[ $i ];
            $next = $source[ $i + 1 ] ?? '';

            if ( $char === '{' && ( $next === '{' || $next === '%' || $next === '#' ) ) {
                $end = TemplateMarkup::twigBlockEndAt( $source, $i );
                if ( $end !== null ) {
                    $i = $end;
                    if ( $state === 'code' ) {
                        $lastSig  = ')'; // a printed value, as an operand
                        $lastWord = '';
                    }
                    continue;
                }
            }

            if ( $state === 'string' ) {
                if ( $char === '\\' ) {
                    $i += 2;
                } elseif ( $char === $quote || $char === "\n" ) {
                    $state = 'code';
                    $i++;
                } else {
                    $i++;
                }
                continue;
            }

            if ( $state === 'template' ) {
                if ( $char === '\\' ) {
                    $i += 2;
                } elseif ( $char === '`' ) {
                    $state = 'code';
                    $i++;
                } elseif ( $char === '$' && $next === '{' ) {
                    $nesting[] = 0;
                    $state     = 'code';
                    $i        += 2;
                } else {
                    $i++;
                }
                continue;
            }

            // code
            if ( $char === '/' && $next === '/' ) {
                $end = strpos( $source, "\n", $i );
                $i   = $end === false ? $position : $end + 1;
                continue;
            }
            if ( $char === '/' && $next === '*' ) {
                $end = strpos( $source, '*/', $i + 2 );
                $i   = $end === false ? $position : $end + 2;
                continue;
            }
            if ( $char === "'" || $char === '"' ) {
                $state = 'string';
                $quote = $char;
                $i++;
                continue;
            }
            if ( $char === '`' ) {
                $state = 'template';
                $i++;
                continue;
            }
            if ( $nesting !== [] ) {
                if ( $char === '{' ) {
                    $nesting[ count( $nesting ) - 1 ]++;
                } elseif ( $char === '}' ) {
                    if ( $nesting[ count( $nesting ) - 1 ] === 0 ) {
                        array_pop( $nesting );
                        $state = 'template';
                        $i++;
                        continue;
                    }
                    $nesting[ count( $nesting ) - 1 ]--;
                }
            }
            if ( $char === '/' ) {
                // A regex literal starts where an operand can, not after
                // one: after `(`, an operator, a keyword, or nothing.
                $regex = $lastSig === '' || strpos( '(,=:[!&|?{};+-*%<>~^', $lastSig ) !== false
                    || in_array( $lastWord, [ 'return', 'typeof', 'case', 'in', 'of', 'do', 'else', 'instanceof', 'new', 'delete', 'void', 'throw', 'yield', 'await' ], true );
                if ( $regex ) {
                    $i++;
                    $inClass = false;
                    while ( $i < $position && $source[ $i ] !== "\n" ) {
                        $c = $source[ $i ];
                        if ( $c === '\\' ) {
                            $i += 2;
                            continue;
                        }
                        if ( $c === '[' ) {
                            $inClass = true;
                        } elseif ( $c === ']' ) {
                            $inClass = false;
                        } elseif ( $c === '/' && ! $inClass ) {
                            $i++;
                            break;
                        }
                        $i++;
                    }
                    $lastSig  = ')';
                    $lastWord = '';
                    continue;
                }
            }
            if ( ! ctype_space( $char ) ) {
                if ( ctype_alnum( $char ) || $char === '_' || $char === '$' ) {
                    $lastWord = ( $lastSig !== '' && ( ctype_alnum( $lastSig ) || $lastSig === '_' || $lastSig === '$' ) ) ? $lastWord . $char : $char;
                } else {
                    $lastWord = '';
                }
                $lastSig = $char;
            }
            $i++;
        }

        return $state === 'string' || $state === 'template';
    }

    /**
     * Removes the author's HTML escapes from the expression of every
     * one-line `{% set name = expression %}` in $source (a block `{% set
     * %}…{% endset %}` has no expression to read). The same escapes
     * analyse() removes from a print, judged in the text context: an
     * `e('js')` on an assignment is kept, since it is not an HTML escape.
     */
    private static function stripSetEscapes( string $source ): string {
        $result = '';
        $offset = 0;
        $i      = 0;
        $length = strlen( $source );

        while ( $i < $length ) {
            if ( $source[ $i ] !== '{' ) {
                $i++;
                continue;
            }
            $end = TemplateMarkup::twigBlockEndAt( $source, $i );
            if ( $end === null ) {
                $i++;
                continue;
            }
            $block = substr( $source, $i, $end - $i );
            if ( preg_match( '/^\{%-?\s*set\s+[a-zA-Z_][a-zA-Z0-9_]*(?:\s*,\s*[a-zA-Z_][a-zA-Z0-9_]*)*\s*=\s*(.*?)\s*-?%\}$/s', $block, $m, PREG_OFFSET_CAPTURE ) ) {
                [ $expression, $at ] = $m[1];
                $stripped = self::withoutAuthorEscapes( $expression );
                if ( $stripped !== $expression ) {
                    $result .= substr( $source, $offset, $i - $offset )
                        . substr( $block, 0, $at ) . $stripped . substr( $block, $at + strlen( $expression ) );
                    $offset = $end;
                }
            }
            $i = $end;
        }

        return $result . substr( $source, $offset );
    }

    /** $expression with the author's HTML escapes removed, as a print in text would have them removed. */
    private static function withoutAuthorEscapes( string $expression ): string {
        $tokens = self::lex( trim( $expression ) );
        if ( $tokens === null || $tokens === [] ) {
            return $expression;
        }
        $analysis = self::analyse( $tokens, 'text' );
        if ( $analysis['strips'] === [] ) {
            return $expression;
        }
        $edits = [];
        foreach ( $analysis['strips'] as $strip ) {
            $edits[] = [ $strip[0], $strip[1] - $strip[0], '' ];
        }

        return self::applyEdits( trim( $expression ), $edits );
    }

    /**
     * One `{{ expression }}`, rewritten for where it is printed.
     *
     * The expression is read as tokens (see lex()), never as a regex over
     * its text: the value reads are found by grammar position — a name that
     * is not a filter, function, test, keyword, hash key or attribute of a
     * longer path — and each one is escaped in place, after any filters that
     * transform it as data (DATA_FILTERS) and before any that make markup of
     * it. The author's own HTML escapes are removed first, so every value
     * ends up with exactly one (see stripAuthorEscapes() for why theirs
     * could not simply be honoured). The printed result is marked `raw`.
     *
     * What is not escaped, and why:
     *  - a list or object (`settings.items`, a slider, the bare loop variable,
     *    a variable set to one): PHP's `e` passes an array through, Twing
     *    turns it into "a,b" — so `settings.items|length` would break in the
     *    canvas. The values reached through it (`item.title`) are escaped,
     *    and a print that turns it back into text (`links|first ~ x`) is
     *    escaped whole (listStaysData()).
     *  - an operand of a comparison or a test (`settings.mode == 'a'`,
     *    `settings.x is defined`): it feeds a boolean, and `defined` refuses
     *    an escaped operand outright.
     *  - a markup field (unless the author escaped it): saved through
     *    wp_kses_post, printed as markup.
     *
     * Which names hold a list is known only for the controls and the
     * canonical repeater loop. Anything else — a `split` alias, a `for k, v`
     * or `|slice` loop, a value saved as a list under a text control — gets
     * the in-place escape only when it is not a list at render time
     * (listGuard()): PHP's `e` would pass the list through, and `|join` or
     * `|first.x` would then print its strings as they were saved.
     *
     * Inside a JavaScript string even JSON is escaped, as one value
     * (`'{{ x|json_encode }}'` -> `e('js')`): JSON leaves `'`, the backtick
     * and `${` alone. Only JSON printed bare in the code stays JSON
     * (rewriteJsValue()).
     *
     * When the whole expression is one value with only data filters on it
     * (`settings.t`, `settings.t|upper`) the escape sits at the end and the
     * output is the short form `(expression)|e`. When escaping in place is
     * not possible — the expression has `??`, which like `defined` refuses an
     * escaped operand; does arithmetic (Twing's escape is a Markup object,
     * which `+` concatenates); reads an attribute of a computed value; or
     * keeps an escape whose strategy is not a literal — the whole expression
     * gets one escape, as every value used to.
     *
     * Context: 'text' (element content), 'quoted' / 'unquoted' (attribute
     * value), 'script', 'style'.
     *
     * @param array<string,string> $loops Loop variable => repeater, for the loops open at this print.
     * @param string[]             $sets  Variables `{% set %}` to a list or object.
     */
    private static function rewritePrint( string $expression, string $context, array $shape, array $loops, array $sets ): string {
        $expression = trim( $expression );
        $tokens     = self::lex( $expression );

        if ( $tokens === null || $tokens === [] ) {
            // Not Twig either; the policy has already refused it.
            return '(' . $expression . ')' . self::wholeFilter( $context );
        }

        $analysis = self::analyse( $tokens, $context );
        $strips   = [];
        foreach ( $analysis['strips'] as $strip ) {
            $strips[] = [ $strip[0], $strip[1] - $strip[0], '' ];
        }

        if ( $context === 'script_value' ) {
            return self::rewriteJsValue( $expression, $tokens, $analysis, $strips );
        }

        // Inside <style> nothing is escaped (the CSS escaper would mangle
        // font lists and URLs) and an unquoted attribute is escaped whole,
        // so in both the value reads are left alone.
        if ( $analysis['fallback'] || ! in_array( $context, [ 'text', 'quoted', 'script', 'handler' ], true ) ) {
            return '(' . self::applyEdits( $expression, $strips ) . ')' . self::wholeFilter( $context );
        }

        // The whole print is JSON (`{{ {k: settings.a}|json_encode }}`): its
        // structural quotes are the template's, so it is escaped as one
        // value — inside a JS string too, where JSON's own `'`, backtick
        // and `${` would end the string or start code.
        if ( $analysis['outer_json'] ) {
            return '(' . self::applyEdits( $expression, $strips ) . ')' . self::wholeFilter( $context );
        }

        $single = count( $analysis['reads'] ) === 1
            && $analysis['reads'][0]['first_token'] === 0
            && $analysis['reads'][0]['last_token'] === count( $tokens ) - 1;

        $edits   = $strips;
        $inPlace = false;
        $asText  = false;
        $checks  = [];
        foreach ( $analysis['reads'] as $read ) {
            $escape = self::readEscape( $read, $context, $shape, $loops, $sets );
            $edit   = $escape['filter'] === '' ? [] : [ [ $escape['at'], 0, '|' . $escape['filter'] ] ];

            if ( $single && $escape['kind'] === 'escape' && $escape['at'] === $read['kept_end'] ) {
                // `(settings.t|upper)|e`: the escape lands at the end
                // anyway, in the form every value used to get — whatever
                // the value turns out to be.
                return '(' . self::applyEdits( $expression, $strips ) . ')' . self::wholeFilter( $context );
            }

            $check = self::listCheck( $expression, $read, $escape, $strips );
            if ( $check !== null ) {
                $checks[] = $check;
            }

            $edits   = array_merge( $edits, $edit );
            $inPlace = $inPlace || $escape['kind'] !== 'skip';
            $asText  = $asText || ( ! empty( $escape['list'] ) && ! self::listStaysData( $read ) );
        }

        if ( ! $inPlace || $asText ) {
            // Nothing printed as data (a list's length, a comparison): the
            // whole value takes the escape. So does a print where a list or
            // an object, left unescaped, is turned back into text
            // (`links|first ~ settings.q`, `parts|join(' ')`, `(row)|first`):
            // marked raw, its strings would print as they were saved.
            return '(' . self::applyEdits( $expression, $strips ) . ')' . self::wholeFilter( $context );
        }

        return self::listGuard(
            $checks,
            '(' . self::applyEdits( $expression, $strips ) . ')' . self::wholeFilter( $context ),
            '(' . self::applyEdits( $expression, $edits ) . ')' . self::outputFilter( $context )
        );
    }

    /**
     * The value a read's in-place escape (or, for a markup field, its raw
     * print) applies to, as Twig text to test at render time — or null when
     * it cannot be a list there: a boolean operand, a known list (decided
     * statically, see listStaysData()), the pieces of a `split` (each one
     * escaped by the map), or a value through a filter that never returns
     * one (SCALAR_FILTERS). The author's escapes inside it are removed, as
     * they are from the print.
     *
     * @param array $escape readEscape()'s answer for $read.
     * @param array $strips The author's escapes, as edits on $expression.
     */
    private static function listCheck( string $expression, array $read, array $escape, array $strips ): ?string {
        if ( $escape['kind'] === 'markup' ) {
            $end = $read['path_end'];
        } elseif ( $escape['kind'] === 'escape' && strpos( $escape['filter'], 'map(' ) !== 0 ) {
            $end = $escape['at'];
        } else {
            return null;
        }

        $last = null;
        foreach ( $read['chain'] as $filter ) {
            if ( $filter['end'] <= $end ) {
                $last = $filter['name'];
            }
        }
        if ( $escape['kind'] === 'escape' && in_array( $last, self::SCALAR_FILTERS, true ) ) {
            return null;
        }

        $edits = [];
        foreach ( $strips as [ $offset, $length ] ) {
            if ( $offset >= $read['start'] && $offset + $length <= $end ) {
                $edits[] = [ $offset - $read['start'], $length, '' ];
            }
        }

        return '(' . self::applyEdits( substr( $expression, $read['start'], $end - $read['start'] ), $edits ) . ') is iterable';
    }

    /**
     * $inPlace — the print with each value escaped where it is read, so the
     * template's own markup survives — unless one of the $checks values is
     * a list or a hash when the template renders; then $whole, the print
     * escaped as one value. PHP's `e` returns a list unchanged, so escaped
     * in place, `parts|e|join(', ')` or `rows|first|e.x` would print the
     * strings inside it as they were saved. Decided at render time, like the
     * URL guards, because the compiler cannot know every list: a `split`
     * alias, a `for k, v in …` or `|slice` loop variable, a hash reached
     * through `|first`, or a value saved as a list under a control that is
     * text now. `is iterable` is core Twig in both engines. Twing's `e`
     * escapes a list as text anyway, and a hash there is not iterable but
     * prints as an escaped `[object Object]`, so the canvas is safe either
     * way.
     *
     * @param string[] $checks listCheck() conditions.
     */
    private static function listGuard( array $checks, string $whole, string $inPlace ): string {
        $checks = array_values( array_unique( $checks ) );
        if ( $checks === [] ) {
            return $inPlace;
        }

        return '((' . implode( ' or ', $checks ) . ') ? ' . $whole . ' : ' . $inPlace . ')|raw';
    }

    /**
     * A print that sits bare in JavaScript — `var n = {{ settings.n }};`,
     * `go({{ settings.a == 'x' }})` — is the value itself, not text inside
     * a string, so the expression's result is printed as one JSON literal
     * (see JSON_LITERAL): a number stays a number, a boolean a boolean, ''
     * becomes `""` rather than nothing, and a string is quoted and escaped.
     * The whole expression, because JSON is the shape of the result, not
     * of each operand: escaping operands in place would print `"a""b"`
     * for `settings.a ~ settings.b`.
     *
     * Each plain value read gets `?? null` — a key that is not set renders
     * as `null` in PHP but is `undefined` in the canvas, where JSON.stringify
     * returns no string at all and Twing then fails the whole render. Not
     * on a boolean operand (`is defined` refuses it), and not when the
     * expression could not be read in place (fallback), where PHP and
     * Twing already agree on the value.
     *
     * A print that is already JSON (`|json_encode`) is JavaScript by
     * intent and stays as it was.
     *
     * @param array $strips The author's escapes to remove, as edits.
     */
    private static function rewriteJsValue( string $expression, array $tokens, array $analysis, array $strips ): string {
        $single = count( $analysis['reads'] ) === 1
            && $analysis['reads'][0]['first_token'] === 0
            && $analysis['reads'][0]['last_token'] === count( $tokens ) - 1;

        if ( $analysis['outer_json'] ) {
            return '(' . self::applyEdits( $expression, $strips ) . ')' . self::outputFilter( 'script' );
        }
        if ( $single ) {
            foreach ( $analysis['reads'][0]['chain'] as $filter ) {
                if ( $filter['name'] === 'json_encode' ) {
                    return '(' . self::applyEdits( $expression, $strips ) . ')' . self::outputFilter( 'script' );
                }
            }
        }

        $edits = $strips;
        if ( ! $analysis['fallback'] ) {
            foreach ( $analysis['reads'] as $read ) {
                if ( $read['boolean'] ) {
                    continue;
                }
                $edits[] = [ $read['start'], 0, '(' ];
                $edits[] = [ $read['path_end'], 0, ' ?? null)' ];
            }
        }

        return '(' . self::applyEdits( $expression, $edits ) . ')' . self::JSON_LITERAL . self::NEUTRALISE_CLOSE . '|raw';
    }

    /**
     * How one value read is handled: 'escape' (with where, and which
     * filter), 'markup' (printed as saved) or 'skip' (a list, or a boolean
     * operand). A `|json_encode` is data like any other filter here: in a
     * JS string (the 'script' context) its JSON is escaped with `e('js')`,
     * and JSON printed bare in the code never reaches this (rewriteJsValue()).
     *
     * @return array{kind: string, at: int, filter: string}
     */
    private static function readEscape( array $read, string $context, array $shape, array $loops, array $sets ): array {
        $skip = [ 'kind' => 'skip', 'at' => 0, 'filter' => '' ];

        if ( $read['boolean'] ) {
            return $skip;
        }

        $root     = $read['segments'][0];
        $leaf     = $read['segments'][1] ?? null;
        $segments = count( $read['segments'] );

        // A list or an object, never printed as such. rewritePrint() escapes
        // the whole print when one can still reach the output as text.
        $list = [ 'list' => true ] + $skip;
        if ( $root === 'loop' || $root === '_context' ) {
            return $list;
        }
        if ( $segments === 1 && ( isset( $loops[ $root ] ) || in_array( $root, $sets, true ) || $root === 'base_styles' ) ) {
            return $list;
        }
        if ( $segments === 2 && $root === 'settings' && in_array( $leaf, $shape['arrays'], true ) ) {
            return $list;
        }

        $markup = false;
        if ( $segments === 2 && ! $read['has_index'] ) {
            if ( $root === 'settings' ) {
                $markup = in_array( $leaf, $shape['markup'], true );
            } elseif ( isset( $loops[ $root ] ) ) {
                $markup = in_array( $leaf, $shape['repeaters'][ $loops[ $root ] ]['markup'] ?? [], true );
            }
        }
        // Markup renders raw in element content only. Inside an attribute
        // — quoted, unquoted, an href or src — a `<b>` is not markup but
        // text (or, with a quote in it, the end of the attribute), so there
        // the field is escaped for that attribute like any other value.
        if ( $markup && ! $read['author_escaped'] && $context === 'text' ) {
            // Twig's nl2br has `pre_escape: html`: under the front end's
            // autoescape PHP escapes its input unless that is already safe,
            // and Twing does not — so `{{ settings.body|nl2br }}` showed the
            // markup as text on the front end only. `raw` before it marks the
            // value safe in PHP and is a no-op in Twing.
            foreach ( $read['chain'] as $filter ) {
                if ( $filter['name'] === 'nl2br' ) {
                    return [ 'kind' => 'markup', 'at' => $read['path_end'], 'filter' => 'raw' ];
                }
            }
            return [ 'kind' => 'markup', 'at' => 0, 'filter' => '' ];
        }

        // After the data filters, before the first that makes markup. A
        // `default` whose fallback is plain text (`default('Untitled')`)
        // is still data — escaping after it lets a `|title` or `|slice`
        // behind it work on the real text; one whose fallback carries an
        // entity or a tag, or reads another value, is where the escape
        // stops, so the fallback prints as written.
        $at     = $read['path_end'];
        $escape = ( $context === 'script' || $context === 'handler' ) ? "e('js')" : 'e';
        foreach ( $read['chain'] as $filter ) {
            $data = in_array( $filter['name'], self::DATA_FILTERS, true )
                || ( $filter['name'] === 'default' && $filter['plain_args'] );
            if ( ! $data ) {
                // `split` turns the value into a list, and in Twing an
                // escaped value is a Markup object that `split` cannot read
                // (it gave an empty list): so each piece is escaped after
                // the split instead, which is the same data either way.
                if ( $filter['name'] === 'split' ) {
                    return [ 'kind' => 'escape', 'at' => $filter['end'], 'filter' => 'map(v => v|' . $escape . ')' ];
                }
                break;
            }
            $at = $filter['end'];
        }

        return [ 'kind' => 'escape', 'at' => $at, 'filter' => $escape ];
    }

    /**
     * Whether a list or object read left unescaped can only reach the output
     * as a number or a boolean: one ending in `|length`, or a loop counter
     * (LOOP_COUNTERS). Anything else — `|first`, `|join`, `|keys|last`, a
     * read with no filter that a later `)|first` or a function turns into a
     * value, `loop.parent.…`, `_context.…` — may print one of its strings.
     */
    private static function listStaysData( array $read ): bool {
        if ( $read['chain'] !== [] ) {
            return $read['chain'][ count( $read['chain'] ) - 1 ]['name'] === 'length';
        }

        return $read['segments'][0] === 'loop' && count( $read['segments'] ) === 2
            && in_array( $read['segments'][1], self::LOOP_COUNTERS, true );
    }

    /**
     * The one escape for a value printed whole, by context. Every non-HTML
     * escape ends in `|raw`: Twig counts `e('html_attr')` output as safe for
     * html_attr only, so the front end's HTML autoescape would escape its
     * entities a second time.
     *
     * Quoted attributes take plain HTML escaping, which is enough inside
     * quotes and, unlike the attribute escaper, leaves a URL readable:
     * `#top` stays `#top` instead of becoming `&#x23;top`. Elementor's own
     * macros escape hrefs the same way.
     *
     * JavaScript gets Twig's `js` escaper, which makes the value safe inside
     * a JS string (the usual `var t = '{{ settings.t }}'`): a raw value there
     * was a stored-XSS path for anyone who can edit the element. CSS stays
     * raw, as WPOS prints it — its escaper would mangle font lists and URLs
     * — with `</` neutralised (NEUTRALISE_CLOSE). Left to autoescape, PHP
     * HTML-escaped both and Twing did not: a font-family of 'Inter' reached
     * the stylesheet as &#039;Inter&#039; on the front end only.
     */
    private static function wholeFilter( string $context ): string {
        switch ( $context ) {
            case 'script':
            case 'handler':
                return "|e('js')|raw";
            case 'script_value':
                return self::JSON_LITERAL . self::NEUTRALISE_CLOSE . '|raw';
            case 'style':
                return self::NEUTRALISE_CLOSE . '|raw';
            case 'unquoted':
                return "|e('html_attr')|raw";
            default:
                return '|e';
        }
    }

    /** The output filter when the value reads were escaped in place. */
    private static function outputFilter( string $context ): string {
        switch ( $context ) {
            case 'script':
            case 'script_value':
            case 'style':
                return self::NEUTRALISE_CLOSE . '|raw';
            case 'unquoted':
                return "|e('html_attr')|raw";
            default:
                // 'text', 'quoted' and 'handler': every value read already
                // carries its escape (`e`, or `e('js')` in a handler, whose
                // output has nothing an attribute can misread).
                return '|raw';
        }
    }

    /**
     * Expression text with $edits applied: each `[offset, length, text]`
     * replaces `length` bytes at `offset` (in the original text) with
     * `text`. Applied right to left; at one offset a removal goes before an
     * insertion, so an escape inserted where the author's was removed lands
     * in its place.
     */
    private static function applyEdits( string $expression, array $edits ): string {
        // Descending offset; at the same offset a removal (length > 0)
        // first. Removals never overlap each other (each is one author
        // escape) and an insertion never falls inside one (it sits at a
        // path or filter end), so right-to-left keeps every offset valid.
        usort( $edits, static function ( array $a, array $b ): int {
            return ( $b[0] <=> $a[0] ) ?: ( (int) ( $a[1] === 0 ) <=> (int) ( $b[1] === 0 ) );
        } );

        foreach ( $edits as [ $offset, $length, $text ] ) {
            $expression = substr_replace( $expression, $text, $offset, $length );
        }

        return trim( $expression );
    }

    /**
     * The value reads in a token list, with each one's attribute path and
     * filter chain, plus the author's HTML escapes to remove.
     *
     * Every printed value gets exactly one escape, chosen by where it is
     * printed, and the author's own (`|e`, `|esc_html`, `|esc_attr`,
     * `|esc_url`) are removed to make room for it. Keeping theirs as well
     * could not be made right: `a|e ~ b` escapes only a; `x|e|upper` is, to
     * Twig, an unescaped value, which the front end's autoescape then
     * escapes again (and the canvas does not); every attempt to detect
     * "already escaped" was either unsafe or double-escaped. An escape with
     * a different purpose — `e('url')`, `e('js')` outside a script — is not
     * an HTML escape and stays. Inside a script the author's `e('js')` is
     * the one escape this compiler applies anyway, so it goes too, or the
     * value would be escaped twice (`Hello\\u0020World`).
     *
     * Done on tokens, so a `|e` inside a quoted string is text, and
     * `|e(settings.mode)` — a strategy that is not a literal — is left
     * whole rather than half-removed.
     *
     * @return array{reads: list<array>, strips: list<array{0: int, 1: int}>, fallback: bool}
     */
    private static function analyse( array $tokens, string $context ): array {
        $count    = count( $tokens );
        $strips   = [];
        $stripped = [];
        $fallback = false;

        // Author escapes first, anywhere in the expression: on a value, on a
        // parenthesised group, wherever. An `e`/`escape` whose strategy is
        // not a string literal cannot be judged and is kept, which means
        // the whole expression takes one escape as before.
        for ( $k = 0; $k < $count - 1; $k++ ) {
            if ( $tokens[ $k ][0] !== 'punct' || $tokens[ $k ][1] !== '|' || $tokens[ $k + 1 ][0] !== 'name' ) {
                continue;
            }
            $filter = self::filterAt( $tokens, $k );
            if ( $filter === null ) {
                return [ 'reads' => [], 'strips' => [], 'fallback' => true, 'outer_json' => false ];
            }

            // Only compiler-generated URL guards contain map at this stage
            // (the source policy rejects it). Its lambda must inspect raw
            // values, so escape the result whole instead of each nested read.
            if ( $filter['name'] === 'map' ) {
                $fallback = true;
            }

            $strip = false;
            if ( in_array( $filter['name'], [ 'esc_html', 'esc_attr' ], true ) ) {
                $strip = true;
            } elseif ( $filter['name'] === 'e' || $filter['name'] === 'escape' ) {
                if ( ! $filter['has_args'] ) {
                    $strip = true;
                } elseif ( $filter['literal'] === null ) {
                    $fallback = true;
                } elseif ( in_array( $filter['literal'], [ 'html', 'html_attr' ], true )
                    || ( in_array( $context, [ 'script', 'script_value', 'handler' ], true ) && $filter['literal'] === 'js' ) ) {
                    $strip = true;
                }
            }

            if ( $strip ) {
                $strips[]       = [ $tokens[ $k ][2], $filter['end'] ];
                $stripped[ $k ] = true;
            }
        }

        $reads      = [];
        $brackets   = [];
        $expectTest = 0;
        $expectWord = false;

        for ( $k = 0; $k < $count; $k++ ) {
            [ $type, $text ] = $tokens[ $k ];
            $prev = $tokens[ $k - 1 ] ?? null;
            $next = $tokens[ $k + 1 ] ?? null;

            if ( $type === 'interp_open' ) {
                $brackets[] = '#{';
                continue;
            }
            if ( $type === 'interp_close' ) {
                array_pop( $brackets );
                continue;
            }
            if ( $type === 'punct' ) {
                if ( $text === '(' || $text === '[' || $text === '{' ) {
                    $brackets[] = $text;
                } elseif ( $text === ')' || $text === ']' || $text === '}' ) {
                    array_pop( $brackets );
                    // `(x)|first.title`: an attribute of a computed value,
                    // which is not a read this can place an escape on.
                    if ( $next !== null && $next[0] === 'punct' && ( $next[1] === '.' || $next[1] === '?.' ) ) {
                        $fallback = true;
                    }
                } elseif ( $text === '??' || in_array( $text, self::ARITHMETIC, true ) ) {
                    // Arithmetic on an escaped value: in Twing the escape is
                    // a Markup object and `+` concatenates it ("31" for 3 +
                    // 1). The whole result is escaped instead, as before.
                    $fallback = true;
                }
                continue;
            }
            if ( $type !== 'name' ) {
                continue;
            }

            $lower = strtolower( $text );

            if ( $prev !== null && $prev[0] === 'punct' && ( $prev[1] === '.' || $prev[1] === '?.' || $prev[1] === '|' ) ) {
                continue; // an attribute of a path, or a filter name
            }
            if ( $expectTest > 0 ) {
                // `is defined`, `is not same as(...)`, `is divisible by(...)`.
                if ( $lower !== 'not' ) {
                    $expectTest = ( $lower === 'same' || $lower === 'divisible' ) ? 1 : 0;
                }
                continue;
            }
            if ( $expectWord ) {
                $expectWord = false; // the `with` of `starts with`, the `some` of `has some`
                continue;
            }
            if ( in_array( $lower, self::KEYWORDS, true ) ) {
                if ( $lower === 'is' ) {
                    $expectTest = 1;
                } elseif ( $lower === 'starts' || $lower === 'ends' || $lower === 'has' ) {
                    $expectWord = true;
                }
                continue;
            }
            if ( $next !== null && $next[0] === 'punct' && ( $next[1] === '(' || $next[1] === '=' ) ) {
                continue; // a function call, or a named argument
            }
            if ( $next !== null && $next[0] === 'punct' && $next[1] === ':' && end( $brackets ) === '{'
                && $prev !== null && $prev[0] === 'punct' && ( $prev[1] === '{' || $prev[1] === ',' ) ) {
                continue; // a hash key
            }

            $read = self::readAt( $tokens, $k, $stripped );
            if ( $read === null ) {
                $fallback = true;
                break;
            }

            $before = $tokens[ $k - 1 ] ?? null;
            $after  = $tokens[ $read['last_token'] + 1 ] ?? null;
            $after2 = $tokens[ $read['last_token'] + 2 ] ?? null;

            $read['boolean'] = ( $before !== null && self::isComparison( $before, false ) )
                || ( $after !== null && self::isComparison( $after, true ) )
                || ( $after !== null && $after[0] === 'name' && strtolower( $after[1] ) === 'not'
                    && $after2 !== null && $after2[0] === 'name' && strtolower( $after2[1] ) === 'in' );

            $reads[] = $read;
            $k       = $read['path_token'];
        }

        // `…|json_encode` applied to the whole expression: the last two
        // tokens, with every bracket before them closed.
        $outerJson = false;
        if ( $count >= 3 && $tokens[ $count - 2 ][0] === 'punct' && $tokens[ $count - 2 ][1] === '|'
            && $tokens[ $count - 1 ][0] === 'name' && $tokens[ $count - 1 ][1] === 'json_encode' ) {
            $depth = 0;
            for ( $k = 0; $k < $count - 2; $k++ ) {
                $token = $tokens[ $k ];
                if ( $token[0] === 'interp_open' || ( $token[0] === 'punct' && in_array( $token[1], [ '(', '[', '{' ], true ) ) ) {
                    $depth++;
                } elseif ( $token[0] === 'interp_close' || ( $token[0] === 'punct' && in_array( $token[1], [ ')', ']', '}' ], true ) ) ) {
                    $depth--;
                }
            }
            $outerJson = $depth === 0;
        }

        return [ 'reads' => $reads, 'strips' => $strips, 'fallback' => $fallback, 'outer_json' => $outerJson ];
    }

    /** Whether $token is a comparison operator, before ($after false) or after a value. */
    private static function isComparison( array $token, bool $after ): bool {
        if ( $token[0] === 'punct' ) {
            return in_array( $token[1], self::COMPARISONS, true );
        }
        if ( $token[0] !== 'name' ) {
            return false;
        }
        $word = strtolower( $token[1] );

        return $after
            ? in_array( $word, [ 'in', 'is', 'matches', 'starts', 'ends', 'has' ], true )
            : in_array( $word, [ 'in', 'matches', 'with', 'some', 'every' ], true );
    }

    /**
     * The value read starting at token $k: its dotted / indexed path, then
     * its filter chain (with the author's escapes noted, not counted).
     *
     * @param array<int,bool> $stripped Indexes of `|` tokens whose filter is removed.
     * @return array|null Null when a bracket never closes.
     */
    private static function readAt( array $tokens, int $k, array $stripped ): ?array {
        $count    = count( $tokens );
        $segments = [ $tokens[ $k ][1] ];
        $hasIndex = false;
        $j        = $k;

        while ( $j + 1 < $count ) {
            $next = $tokens[ $j + 1 ];
            if ( $next[0] === 'punct' && ( $next[1] === '.' || $next[1] === '?.' ) && isset( $tokens[ $j + 2 ] )
                && ( $tokens[ $j + 2 ][0] === 'name' || $tokens[ $j + 2 ][0] === 'number' ) ) {
                $segments[] = $tokens[ $j + 2 ][1];
                $j         += 2;
                continue;
            }
            if ( $next[0] === 'punct' && $next[1] === '[' ) {
                $close = self::matchingClose( $tokens, $j + 1 );
                if ( $close === null ) {
                    return null;
                }
                $segments[] = '[]';
                $hasIndex   = true;
                $j          = $close;
                continue;
            }
            break;
        }

        $pathToken     = $j;
        $chain         = [];
        $authorEscaped = false;
        $keptEnd       = $tokens[ $pathToken ][3];

        while ( $j + 1 < $count && $tokens[ $j + 1 ][0] === 'punct' && $tokens[ $j + 1 ][1] === '|'
            && isset( $tokens[ $j + 2 ] ) && $tokens[ $j + 2 ][0] === 'name' ) {
            $filter = self::filterAt( $tokens, $j + 1 );
            if ( $filter === null ) {
                return null;
            }
            if ( isset( $stripped[ $j + 1 ] ) ) {
                $authorEscaped = true;
            } else {
                $chain[] = $filter;
                $keptEnd = $filter['end'];
            }
            $j = $filter['last_token'];
        }

        return [
            'first_token'    => $k,
            'path_token'     => $pathToken,
            'last_token'     => $j,
            'start'          => $tokens[ $k ][2],
            'path_end'       => $tokens[ $pathToken ][3],
            'kept_end'       => $keptEnd,
            'segments'       => $segments,
            'has_index'      => $hasIndex,
            'chain'          => $chain,
            'author_escaped' => $authorEscaped,
            'boolean'        => false,
        ];
    }

    /**
     * The filter whose `|` is token $k: name, argument list, whether its
     * one argument is a string literal (the escape strategy), and whether
     * its arguments are plain — literals only, with no entity or tag, and
     * no value read.
     *
     * @return array{name: string, has_args: bool, literal: ?string, plain_args: bool, end: int, last_token: int}|null
     */
    private static function filterAt( array $tokens, int $k ): ?array {
        $name  = $tokens[ $k + 1 ];
        $j     = $k + 1;
        $has   = false;
        $lit   = null;
        $plain = true;

        if ( isset( $tokens[ $k + 2 ] ) && $tokens[ $k + 2 ][0] === 'punct' && $tokens[ $k + 2 ][1] === '(' ) {
            $close = self::matchingClose( $tokens, $k + 2 );
            if ( $close === null ) {
                return null;
            }
            $has = true;
            if ( $close === $k + 4 && $tokens[ $k + 3 ][0] === 'string' ) {
                $lit = substr( $tokens[ $k + 3 ][1], 1, -1 );
            }
            for ( $a = $k + 3; $a < $close; $a++ ) {
                $token = $tokens[ $a ];
                if ( $token[0] === 'string' ) {
                    $plain = $plain && ! preg_match( '/[&<>]/', $token[1] );
                } elseif ( ! ( $token[0] === 'number' || ( $token[0] === 'punct' && $token[1] === ',' ) ) ) {
                    $plain = false;
                }
            }
            $j = $close;
        }

        return [ 'name' => $name[1], 'has_args' => $has, 'literal' => $lit, 'plain_args' => $plain, 'end' => $tokens[ $j ][3], 'last_token' => $j ];
    }

    /** Index of the token closing the bracket opened at token $k, or null. */
    private static function matchingClose( array $tokens, int $k ): ?int {
        $depth = 0;
        for ( $j = $k, $count = count( $tokens ); $j < $count; $j++ ) {
            $token = $tokens[ $j ];
            if ( $token[0] === 'interp_open' || ( $token[0] === 'punct' && in_array( $token[1], [ '(', '[', '{' ], true ) ) ) {
                $depth++;
            } elseif ( $token[0] === 'interp_close' || ( $token[0] === 'punct' && in_array( $token[1], [ ')', ']', '}' ], true ) ) ) {
                $depth--;
                if ( $depth === 0 ) {
                    return $j;
                }
            }
        }

        return null;
    }

    /**
     * A Twig expression as tokens, each `[type, text, start, end]` with
     * offsets into $expression: 'name', 'number', 'string' (a whole literal,
     * quotes included), 'string_part' / 'interp_open' / 'interp_close' for
     * a double-quoted string with `#{ … }` interpolation, and 'punct' for
     * every operator and bracket. The same character classes as Twig's own
     * lexer; null when a string never closes.
     */
    private static function lex( string $expression ): ?array {
        $tokens = [];
        $length = strlen( $expression );
        $interp = [];
        $i      = 0;

        while ( $i < $length ) {
            $char = $expression[ $i ];

            if ( ctype_space( $char ) ) {
                $i++;
                continue;
            }

            if ( $char === "'" ) {
                if ( ! preg_match( '/\G\'(?:\\\\.|[^\'\\\\])*\'/s', $expression, $m, 0, $i ) ) {
                    return null;
                }
                $tokens[] = [ 'string', $m[0], $i, $i + strlen( $m[0] ) ];
                $i       += strlen( $m[0] );
                continue;
            }

            if ( $char === '"' || ( $interp !== [] && $char === '}' && end( $interp ) === 0 ) ) {
                // The start of a double-quoted string, or the `}` closing an
                // interpolation inside one: either way, string text follows.
                $partStart = $i;
                if ( $char === '}' ) {
                    array_pop( $interp );
                    $tokens[] = [ 'interp_close', '}', $i, $i + 1 ];
                    $partStart = ++$i;
                } else {
                    $i++;
                }
                while ( $i < $length && $expression[ $i ] !== '"' && ! ( $expression[ $i ] === '#' && ( $expression[ $i + 1 ] ?? '' ) === '{' ) ) {
                    $i += $expression[ $i ] === '\\' ? 2 : 1;
                }
                if ( $i >= $length ) {
                    return null;
                }
                if ( $expression[ $i ] === '"' ) {
                    $i++;
                    // Opened and closed with no interpolation: one literal.
                    $tokens[] = [ $char === '"' ? 'string' : 'string_part', substr( $expression, $partStart, $i - $partStart ), $partStart, $i ];
                    continue;
                }
                $tokens[] = [ 'string_part', substr( $expression, $partStart, $i - $partStart ), $partStart, $i ];
                $tokens[] = [ 'interp_open', '#{', $i, $i + 2 ];
                $interp[] = 0;
                $i       += 2;
                continue;
            }

            if ( $interp !== [] ) {
                if ( $char === '(' || $char === '[' || $char === '{' ) {
                    $interp[ count( $interp ) - 1 ]++;
                } elseif ( $char === ')' || $char === ']' || $char === '}' ) {
                    $interp[ count( $interp ) - 1 ]--;
                }
            }

            if ( preg_match( '/\G[0-9]+(?:\.[0-9]+)?(?:[Ee][+\-]?[0-9]+)?/', $expression, $m, 0, $i ) ) {
                $tokens[] = [ 'number', $m[0], $i, $i + strlen( $m[0] ) ];
                $i       += strlen( $m[0] );
                continue;
            }

            if ( preg_match( '/\Gb-(?:and|or|xor)(?![a-zA-Z0-9_])/', $expression, $m, 0, $i ) ) {
                $tokens[] = [ 'punct', $m[0], $i, $i + strlen( $m[0] ) ];
                $i       += strlen( $m[0] );
                continue;
            }

            if ( preg_match( '/\G[a-zA-Z_\x7f-\xff][a-zA-Z0-9_\x7f-\xff]*/', $expression, $m, 0, $i ) ) {
                $tokens[] = [ 'name', $m[0], $i, $i + strlen( $m[0] ) ];
                $i       += strlen( $m[0] );
                continue;
            }

            if ( preg_match( '/\G(?:\.\.\.|<=>|\*\*|\/\/|==|!=|<=|>=|\?\?|\?:|\.\.|\?\.|[()\[\]{}.,|?:~+\-*\/%<>=!])/', $expression, $m, 0, $i ) ) {
                $tokens[] = [ 'punct', $m[0], $i, $i + strlen( $m[0] ) ];
                $i       += strlen( $m[0] );
                continue;
            }

            return null;
        }

        return $interp === [] ? $tokens : null;
    }

    /**
     * Variables `{% set %}` to a list or an object in $source — a repeater,
     * a slider, an array or hash literal — which the escaper must leave
     * alone the way it leaves the list itself alone.
     *
     * @return string[]
     */
    private static function arraySets( string $source, array $shape ): array {
        $names = [];
        if ( ! preg_match_all( '/\{%-?\s*set\s+(\w+)\s*=\s*(\[|\{|settings\.(\w+)\b|_context\b)/', $source, $matches, PREG_SET_ORDER ) ) {
            return [];
        }
        foreach ( $matches as $match ) {
            $value = $match[2];
            if ( $value === '[' || $value === '{' || $value === '_context' || in_array( $match[3] ?? '', $shape['arrays'], true ) ) {
                $names[] = $match[1];
            }
        }

        return array_values( array_unique( $names ) );
    }

    /**
     * Loop variable => repeater name for every repeater loop whose body
     * contains $position, innermost winning.
     *
     * @param list<array{var: string, start: int, end: int, repeater: string}> $loops
     * @return array<string,string>
     */
    private static function loopsAt( array $loops, int $position ): array {
        $open = [];
        foreach ( $loops as $loop ) {
            if ( $position >= $loop['start'] && $position < $loop['end'] ) {
                $open[ $loop['var'] ] = $loop['repeater'];
            }
        }

        return $open;
    }

    /**
     * Each repeater loop's body, with its loop variable and the field names
     * of the kind asked for ('switchers' or 'markup'). With $all, every
     * repeater's loops, whether or not it has fields of that kind.
     *
     * @param array<string,array{switchers: string[], markup: string[]}> $repeaters
     * @return list<array{var: string, start: int, end: int, names: string[], repeater: string}>
     */
    private static function loopScopes( string $source, array $repeaters, string $kind, bool $all = false ): array {
        $scopes = [];
        foreach ( $repeaters as $repeaterName => $fields ) {
            if ( ! $all && $fields[ $kind ] === [] ) {
                continue;
            }
            foreach ( TemplateMarkup::loopSpans( $source, (string) $repeaterName ) as $span ) {
                $scopes[] = [
                    'var'      => $span['loop_var'],
                    'start'    => $span['body_start'],
                    'end'      => $span['body_end'],
                    'names'    => $fields[ $kind ],
                    'repeater' => (string) $repeaterName,
                ];
            }
        }

        return $scopes;
    }

    /**
     * Where the interpolation at $position sits: inside a quoted attribute
     * value, inside an unquoted one (or loose in the tag, where an attribute
     * name would go), or in element content.
     *
     * Quoting decides how much escaping is needed — inside quotes only the quote
     * character and the markup delimiters can break out, unquoted almost
     * anything can — so it decides which escaper the value gets. Read off the
     * scanned tag rather than by counting quote characters since the last
     * `<`: an apostrophe in an earlier attribute's value (`data-label="Don't"`)
     * made that count odd and misfiled every later attribute in the tag.
     *
     * An event handler (`onclick`, `ONMOUSEOVER`, any `on…` attribute) is
     * JavaScript whatever its quoting: a value there gets the JS escape,
     * whose output (`\x27`, `"`, `\x3C`…) has nothing an attribute
     * can misread either.
     *
     * @return string|false 'quoted', 'unquoted', 'handler', or false for content.
     */
    private static function attributeContext( array $tags, int $position ) {
        if ( TemplateMarkup::tagAt( $tags, $position ) === null ) {
            return false;
        }

        $attr = self::attributeAt( $tags, $position );
        if ( $attr === null ) {
            return 'unquoted';
        }
        if ( preg_match( '/^on[a-z]/i', $attr['name'] ) ) {
            return 'handler';
        }

        return $attr['quote'] !== '' ? 'quoted' : 'unquoted';
    }

    /** The attribute whose value contains $position, or null. */
    private static function attributeAt( array $tags, int $position ): ?array {
        foreach ( TemplateMarkup::tagAt( $tags, $position )['attrs'] ?? [] as $attr ) {
            if ( $position >= $attr['value_start'] && $position < max( $attr['value_end'], $attr['value_start'] + 1 ) ) {
                return $attr;
            }
        }

        return null;
    }

    private static function rewriteFilters( string $source ): string {
        $map = [
            '/\|\s*esc_html\b/' => '|e',
            '/\|\s*esc_attr\b/' => "|e('html_attr')",
        ];

        foreach ( $map as $pattern => $replacement ) {
            $source = preg_replace( $pattern, $replacement, $source ) ?? $source;
        }

        return $source;
    }

    /**
     * Check the final URL in both Twig and Twing, rather than relying on
     * save-time prop sanitization or tracing every possible alias assignment.
     * Core map/matches return a plain string: the context pass below still
     * applies HTML/JS escaping exactly once. In particular this does not use
     * Elementor's full_url escaper (different relative-URL and quote behavior
     * in the two renderers), or change stored page data.
     */
    private static function rewriteUrlFilters( string $source, array &$errors ): string {
        $rewrite = static function ( array $match ) use ( &$errors ): string {
            $block = $match[0];
            $body = substr( $block, 2, -2 );
            // Rewrite one innermost/leftmost filter at a time. A generated
            // guard contains no esc_url, and argument/parenthesis offsets are
            // recomputed after each replacement.
            while ( true ) {
                $tokens = self::lex( $body );
                if ( $tokens === null ) {
                    if ( strpos( $body, 'esc_url' ) !== false ) {
                        $errors[] = 'The URL expression cannot be safely compiled. Simplify its esc_url expression.';
                    }
                    break;
                }
                $changed = false;
                foreach ( $tokens as $index => $token ) {
                    if ( $token[0] !== 'punct' || $token[1] !== '|'
                        || ( $tokens[ $index + 1 ][1] ?? '' ) !== 'esc_url' ) {
                        continue;
                    }
                    $filter = self::filterAt( $tokens, $index );
                    $start = self::urlOperandStart( $tokens, $index - 1 );
                    if ( $filter === null || $start === null || $filter['has_args'] ) {
                        $errors[] = 'The URL expression cannot be safely compiled. Use esc_url without arguments on a value or parenthesized expression.';
                        return $block;
                    }
                    $offset = $tokens[ $start ][2];
                    $value = trim( substr( $body, $offset, $token[2] - $offset ) );
                    $body = substr_replace( $body, self::urlGuard( $value, true ), $offset, $filter['end'] - $offset );
                    $changed = true;
                    break;
                }
                if ( ! $changed ) {
                    break;
                }
            }
            return substr( $block, 0, 2 ) . $body . substr( $block, -2 );
        };
        $output = '';
        $cursor = 0;
        for ( $index = 0, $length = strlen( $source ); $index < $length; $index++ ) {
            if ( $source[ $index ] !== '{' || ! in_array( $source[ $index + 1 ] ?? '', [ '{', '%' ], true ) ) {
                continue;
            }
            // Unlike a non-greedy regex, this understands quoted }} / %}
            // and nested hash literals before the actual closing delimiter.
            $end = TemplateMarkup::twigBlockEndAt( $source, $index );
            if ( $end === null ) {
                $errors[] = 'The template contains an unterminated Twig block.';
                return $source;
            }
            $output .= substr( $source, $cursor, $index - $cursor ) . $rewrite( [ substr( $source, $index, $end - $index ) ] );
            $cursor = $end;
            $index = $end - 1;
        }
        $output .= substr( $source, $cursor );
        if ( TemplatePolicy::hasUrlEscape( $output ) ) {
            $errors[] = 'A URL expression could not be protected. Simplify its esc_url expression.';
        }
        return $output;
    }

    /**
     * $value as a URL, checked by core Twig only so Twig and Twing agree: an
     * array, a browser-ignored control character, or a colon before any
     * `/?#` that does not end an allowed scheme gives ''.
     *
     * With $escUrl, esc_url's rules: WordPress's standard protocols, and the
     * delimiters percent-encoded, since URL data also occurs inside CSS
     * url(...), and encoding keeps old or indirectly supplied values from
     * closing it (existing percent escapes stay intact). Without, the
     * classic renderer's urlAttr() rules for a value printed bare at the
     * start of a URL attribute: the app deep links and raster data: images
     * it allows too, and the value otherwise unchanged. HTML escaping is
     * applied after either.
     */
    private static function urlGuard( string $value, bool $escUrl ): string {
        $protocols = $escUrl ? OutputEscaper::FALLBACK_PROTOCOLS : array_merge( OutputEscaper::FALLBACK_PROTOCOLS, OutputEscaper::APP_PROTOCOLS );
        $data      = $escUrl ? '' : '|data:image\/(?:' . OutputEscaper::DATA_IMAGE_TYPES . ')[;,]';
        $scheme    = '/^(?:(?:' . self::protocolPattern( $protocols ) . '):' . $data . '|[^:\/?#]*(?:[\/?#]|$))/i';
        $encode    = $escUrl ? '|replace(' . json_encode( [
            ' '=>'%20', '"'=>'%22', "'"=>'%27', '('=>'%28', ')'=>'%29',
            '<'=>'%3C', '>'=>'%3E', '\\'=>'%5C', '{'=>'%7B', '}'=>'%7D',
        ], JSON_UNESCAPED_SLASHES ) . ')' : '';

        return self::valueGuard( $value, self::GUARD_STRING . ' matches ' . json_encode( $scheme ), $encode );
    }

    /**
     * $value as (part of) a URL's scheme, between the literal scheme text
     * $before and $after (see TemplateEscaper::urlPart()), as the classic
     * renderer's urlScheme() keeps it: only scheme characters, making an
     * allowed scheme with the text around it; '' otherwise. Applied even
     * when the value went through esc_url, which passes `javascript` as a
     * relative URL.
     */
    private static function schemeGuard( string $value, string $before, string $after ): string {
        // Only scheme characters and whitespace reach here; a browser ignores neither, so the check
        // drops the whitespace and fails closed on it in the value.
        $literal = static fn( string $text ): string => "'" . preg_replace( '/[^A-Za-z0-9+.\-]/', '', $text ) . "'";
        $whole   = '/^(?:' . self::protocolPattern( array_merge( OutputEscaper::FALLBACK_PROTOCOLS, OutputEscaper::APP_PROTOCOLS ) ) . ')$/i';

        return self::valueGuard( $value, self::GUARD_STRING . ' matches ' . json_encode( '/^[A-Za-z0-9+.\-]+$/' )
            . ' and (' . $literal( $before ) . ' ~ ' . self::GUARD_STRING . ' ~ ' . $literal( $after ) . ') matches ' . json_encode( $whole ), '' );
    }

    /**
     * $value, kept (through $filters) when it is not a list or an object,
     * has no control character and passes $test; $fallback (a Twig literal)
     * otherwise. A map() over a one-item list is how core Twig runs a test
     * on a computed value without printing it twice. The control check
     * comes first and is unanchored: PHP's `$` matches before a final
     * newline, JavaScript's does not.
     */
    private static function valueGuard( string $value, string $test, string $filters, string $fallback = "''" ): string {
        return '([' . $value . ']|map(wpos_url => (wpos_url is iterable ? ' . $fallback . ' : ('
            . 'not (' . self::GUARD_STRING . ' matches ' . json_encode( '/[\\x00-\\x1f\\x7f]/' ) . ') and '
            . $test . ' ? ' . self::GUARD_STRING . $filters . ' : ' . $fallback . ')))|first)';
    }

    /** @param string[] $protocols */
    private static function protocolPattern( array $protocols ): string {
        return implode( '|', array_map( static fn( string $protocol ): string => preg_quote( $protocol, '/' ), $protocols ) );
    }

    /** Start of the primary/filter chain immediately before a URL filter. */
    private static function urlOperandStart( array $tokens, int $end ): ?int {
        $depth = 0;
        for ( $index = $end; $index >= 0; $index-- ) {
            [ $kind, $text ] = $tokens[ $index ];
            if ( $kind === 'interp_open' || $kind === 'interp_close' || $kind === 'string_part' ) {
                return null;
            }
            if ( $kind === 'punct' && in_array( $text, [ ')', ']', '}' ], true ) ) {
                $depth++;
            } elseif ( $kind === 'punct' && in_array( $text, [ '(', '[', '{' ], true ) ) {
                if ( $depth === 0 ) {
                    return $index + 1 <= $end ? $index + 1 : null;
                }
                $depth--;
            } elseif ( $depth === 0 && ( ( $kind === 'punct' && ! in_array( $text, [ '.', '?.', '|' ], true ) )
                || ( $kind === 'name' && in_array( $text, array_merge( array_diff( self::KEYWORDS, [ 'true', 'false', 'null', 'none' ] ), [ 'set', 'if', 'elseif', 'for', 'in' ] ), true )
                    && ( $tokens[ $index - 1 ][1] ?? '' ) !== '.' ) ) ) {
                return $index + 1 <= $end ? $index + 1 : null;
            }
        }
        return $depth === 0 && $end >= 0 ? 0 : null;
    }

    /**
     * A WPOS switcher stores the string "yes"; the compiled prop is a real
     * boolean, so a template's own comparison against that string has to
     * become a truthy (or negated) test instead — for both the equality form
     * (`== 'yes'`, `is same as('yes')`) and, just as commonly written, the
     * negation (`!= 'yes'`, `is not same as('yes')`).
     *
     * A top-level switcher matches only `settings.<name>`, and only as a
     * whole path: not `item_settings.<name>`, not `x.settings.<name>`. A
     * repeater's switcher field matches only `<var>.<field>` inside that
     * repeater's own loop, with `<var>` that loop's variable — a field of the
     * same name in a different repeater, or read through a different loop,
     * is a different value and may well be a select whose "yes" is a real
     * string.
     *
     * @param string[] $names Top-level switcher control names.
     * @param array<string,array{switchers: string[], markup: string[]}> $repeaters
     */
    private static function rewriteSwitchers( string $source, array $names, array $repeaters = [] ): string {
        foreach ( $names as $name ) {
            $source = self::rewriteComparisons( $source, 'settings.' . $name );
        }

        // Last loop first, so an earlier span's offsets survive the edit.
        $scopes = self::loopScopes( $source, $repeaters, 'switchers' );
        usort( $scopes, static fn( array $a, array $b ) => $b['start'] <=> $a['start'] );

        foreach ( $scopes as $scope ) {
            $body = substr( $source, $scope['start'], $scope['end'] - $scope['start'] );
            foreach ( $scope['names'] as $name ) {
                $body = self::rewriteComparisons( $body, $scope['var'] . '.' . $name );
            }
            $source = substr_replace( $source, $body, $scope['start'], $scope['end'] - $scope['start'] );
        }

        return $source;
    }

    /**
     * `<path> == 'yes'` -> `<path>`, `<path> != 'yes'` -> `not <path>`, and
     * the same for `is (not) same as('yes')`. $path matches only as a whole
     * dotted path, bounded on the left by anything that cannot continue one.
     *
     * The `same as(...)` form owns its closing parenthesis; the `==` form owns
     * none. The earlier pattern made the `)` optional for both, so
     * `(settings.a == 'yes')` lost the parenthesis that closed the group.
     */
    private static function rewriteComparisons( string $source, string $path ): string {
        $pattern = '/(?<![\w.])' . preg_quote( $path, '/' ) . '(?![\w.])\s*'
            . '(?:(?P<eq>==|!=)\s*[\'"]yes[\'"]|(?P<same>is\s+(?:not\s+)?same\s+as)\s*\(\s*[\'"]yes[\'"]\s*\))/';

        $rewrite = static function ( array $match ) use ( $path ) {
            $operator  = ( $match['eq'] ?? '' ) !== '' ? $match['eq'] : $match['same'];
            $isNegated = $operator === '!=' || preg_match( '/\bnot\b/', $operator );

            return $isNegated ? 'not ' . $path : $path;
        };

        // Inside Twig blocks only: a sentence in the markup that happens to
        // read "settings.dark == 'yes'" is text.
        return preg_replace_callback(
            TemplateMarkup::TWIG_BLOCK,
            static fn( array $block ) => preg_replace_callback( $pattern, $rewrite, $block[0] ) ?? $block[0],
            $source
        ) ?? $source;
    }

    /**
     * The compiled template: style, markup and script, wrapped (for an
     * ordinary widget) in the div that makes it stylable by Elementor —
     * everything the abilities or the editor put on the element arrives as
     * `settings.classes`, and `base_styles.base` is the widget's own base
     * class.
     *
     * A compound child is not wrapped: CompoundCompiler has already made the
     * body's own root the element, so a wrapper would nest two elements with
     * the same id. `id` there is the real root, so a `<style>`/`<script>`
     * targeting `#ewb-{{ id }}` still resolves.
     *
     * The wrapper's own prints come before any of the author's code, so no
     * `{% set id %}` can reach them; they are escaped all the same, exactly
     * as a compound child's root (CompoundCompiler::injectRootAttributes()
     * plus this compiler's quoted-attribute rule) prints the same three —
     * nothing is left to autoescape, which the two engines do not share.
     * The script prologue comes after it, so its id is escaped like any
     * other value printed into JavaScript.
     */
    private static function assemble( string $html, string $css, string $js, bool $wrap ): string {
        $parts = [];

        if ( $wrap ) {
            $parts[] = "{%- set wpos_classes = [ base_styles.base ] | merge( settings.classes | default([]) ) | join(' ') | trim -%}";
            $parts[] = '<div id="ewb-{{ (id)|e }}" data-interaction-id="{{ (interaction_id)|e }}" class="{{ (wpos_classes)|e }}">';
        }

        if ( trim( $css ) !== '' ) {
            $parts[] = '<style>' . "\n" . rtrim( $css ) . "\n" . '</style>';
        }

        // wptexturize() rewrites the `&`s of an inline script that has a `<` before them (see
        // InlineCodeShield); a V4 element is printed into the same page, so it gets the same cover.
        // The same function curls the quotes of a code sample outside <pre>/<code> (CodeTextShield);
        // Twig mode keeps the template's own {{ }} / {% %} intact.
        $parts[] = CodeTextShield::shieldMarkup( InlineCodeShield::shieldMarkup( rtrim( $html ) ), true );

        if ( trim( $js ) !== '' ) {
            $parts[] = '<script>(function(){var el=document.getElementById("ewb-{{ id|e(\'js\') }}");if(!el){return;}try{' . "\n"
                . InlineCodeShield::wrapCode( rtrim( $js ) ) . "\n"
                . '}catch(e){console.error("WPOS widget error",e);}})();</script>';
        }

        if ( $wrap ) {
            $parts[] = '</div>';
        }

        return implode( "\n", $parts ) . "\n";
    }
}
