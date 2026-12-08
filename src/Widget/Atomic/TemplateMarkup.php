<?php
/**
 * A small, quote- and Twig-aware scanner for the HTML inside a WPOS template.
 *
 * Every question the atomic compiler asks about markup — which tag is the
 * root, what class does it carry, is this `{{ }}` inside an attribute value,
 * which element holds this text — used to be answered by its own regex, and
 * every one of those regexes was wrong in its own way: double quotes only, a
 * `>` inside an attribute value ending the tag early, `\bclass` also matching
 * `data-class`, "the last opening tag seen" standing in for "the element that
 * encloses this". Three review rounds kept finding the same mistake in the
 * copy nobody had just fixed. This is the one place that reads tags now.
 *
 * It is not an HTML parser and does not try to be one: no implied end tags,
 * no error recovery. A template whose markup does not nest cleanly is reported
 * as such (rootElement() returns null) and the caller takes its conservative
 * path. Twig is treated as opaque: `{{ ... }}` and `{% ... %}` are skipped as
 * whole units wherever they appear — in text, between attributes, inside an
 * attribute value — so a `>` or a quote inside an expression never ends a tag
 * or a value.
 *
 * @package WPOS\Widget\Atomic
 */

namespace WPOS\Widget\Atomic;

defined('ABSPATH') || exit;

final class TemplateMarkup {

    /**
     * One Twig block, an expression or a tag. The single definition every
     * atomic compiler class uses to tell Twig code from markup.
     */
    const TWIG_BLOCK = '/\{\{.*?\}\}|\{%.*?%\}/s';

    /** Elements whose content is raw text: script code and CSS, never markup. */
    const RAW_TEXT = [ 'script', 'style' ];

    /**
     * Foreign-content roots: inside these a browser parses <script> and
     * <style> as markup — entities decoded, tags read — not as raw text.
     */
    const FOREIGN = [ 'svg', 'math' ];

    /** Elements that never have a closing tag. */
    private const VOID = [ 'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr' ];

    /**
     * Every tag in $source, in document order.
     *
     * Each attribute records where its value sits, so a caller can tell
     * whether an offset falls inside it. A bare Twig block between attributes
     * (`<div {% if x %}hidden{% endif %}>`, `<div {{ attrs }}>`) is recorded
     * as an attribute with an empty name.
     *
     * @return list<array{
     *   name: string, closing: bool, self_closing: bool, start: int, end: int,
     *   attrs: list<array{name: string, quote: string, value: ?string, start: int, end: int, value_start: int, value_end: int}>
     * }>
     */
    public static function tags( string $source ): array {
        $tags   = [];
        $length = strlen( $source );
        $i      = 0;

        while ( $i < $length ) {
            $twigEnd = self::skipTwig( $source, $i );
            if ( $twigEnd !== null ) {
                $i = $twigEnd;
                continue;
            }

            if ( substr_compare( $source, '<!--', $i, 4 ) === 0 ) {
                $close = strpos( $source, '-->', $i + 4 );
                $i     = $close === false ? $length : $close + 3;
                continue;
            }

            if ( $source[ $i ] === '<' && preg_match( '/\G<(\/?)([a-zA-Z][\w-]*)/', $source, $head, 0, $i ) ) {
                $tag = self::scanTag( $source, $i, $head[1] === '/', strtolower( $head[2] ), strlen( $head[0] ) );
                if ( $tag === null ) {
                    break;
                }
                $tags[] = $tag;
                $i      = $tag['end'];

                // A browser reads everything inside <script> and <style> as
                // raw text up to the closing tag — `a<b` in a script is not a
                // tag — and so does this scanner.
                if ( ! $tag['closing'] && ! $tag['self_closing'] && in_array( $tag['name'], self::RAW_TEXT, true ) ) {
                    $close = stripos( $source, '</' . $tag['name'], $i );
                    $i     = $close === false ? $length : $close;
                }
                continue;
            }

            $i++;
        }

        return $tags;
    }

    /**
     * The single element $body consists of, or null when it is not exactly
     * one cleanly nested element (allowing whitespace around it). A void or
     * self-closing root counts: `<img class="logo" src="...">` is one element.
     *
     * Strict about nesting on purpose: a close tag that does not match the
     * innermost open element means the markup is not what it appears to be —
     * that is exactly how a corrupted `<li></span></li>` used to pass as a
     * single root — so the answer is null, not a guess.
     *
     * @return array|null The root's opening tag, as returned by tags().
     */
    public static function rootElement( string $body ): ?array {
        $tags = self::tags( $body );
        if ( $tags === [] ) {
            return null;
        }

        $first = $tags[0];
        if ( $first['closing'] || trim( substr( $body, 0, $first['start'] ) ) !== '' ) {
            return null;
        }

        $rootEnd = null;
        if ( self::opensNothing( $first ) ) {
            $rootEnd = $first['end'];
        } else {
            $stack = [];
            foreach ( $tags as $tag ) {
                if ( ! $tag['closing'] ) {
                    if ( ! self::opensNothing( $tag ) ) {
                        $stack[] = $tag['name'];
                    }
                    continue;
                }

                if ( $stack === [] || end( $stack ) !== $tag['name'] ) {
                    return null;
                }

                array_pop( $stack );
                if ( $stack === [] ) {
                    $rootEnd = $tag['end'];
                    break;
                }
            }
        }

        if ( $rootEnd === null || trim( substr( $body, $rootEnd ) ) !== '' ) {
            return null;
        }

        return $first;
    }

    /**
     * The elements open at $position, outermost first — so end() of the
     * result is the element that directly encloses that offset. Tags that
     * start at or after $position are ignored.
     *
     * @param array|null $tags tags( $source ), when the caller already has it.
     * @return list<array> Opening tags, as returned by tags().
     */
    public static function openElementsAt( string $source, int $position, ?array $tags = null ): array {
        $stack = [];

        foreach ( $tags ?? self::tags( $source ) as $tag ) {
            if ( $tag['start'] >= $position ) {
                break;
            }

            if ( ! $tag['closing'] ) {
                if ( ! self::opensNothing( $tag ) ) {
                    $stack[] = $tag;
                }
                continue;
            }

            // Pop back to the matching element; a stray close tag with no
            // matching open one changes nothing.
            for ( $index = count( $stack ) - 1; $index >= 0; $index-- ) {
                if ( $stack[ $index ]['name'] === $tag['name'] ) {
                    $stack = array_slice( $stack, 0, $index );
                    break;
                }
            }
        }

        return $stack;
    }

    /**
     * Whether an <svg> or <math> element (FOREIGN) is open at $position,
     * at any depth. The scanner closes it no later than a browser does: a
     * browser also leaves foreign content early at an HTML tag like <p>.
     *
     * @param array $tags tags() of the source.
     */
    public static function inForeignContent( array $tags, int $position ): bool {
        foreach ( self::openElementsAt( '', $position, $tags ) as $open ) {
            if ( in_array( $open['name'], self::FOREIGN, true ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Offset where the element opened by $open ends its content — the start
     * of its matching close tag — or null if it never closes.
     */
    public static function contentEnd( array $tags, array $open ): ?int {
        $depth = 0;

        foreach ( $tags as $tag ) {
            if ( $tag['start'] < $open['end'] || $tag['name'] !== $open['name'] ) {
                continue;
            }

            if ( ! $tag['closing'] ) {
                if ( ! self::opensNothing( $tag ) ) {
                    $depth++;
                }
                continue;
            }

            if ( $depth === 0 ) {
                return $tag['start'];
            }
            $depth--;
        }

        return null;
    }

    /**
     * The raw-text element ('script' or 'style') whose CONTENT contains
     * $position, or null when the offset is not inside one.
     *
     * An offset inside a tag's own text is never content: `src="{{ x }}"`
     * on a `<script>` opening tag is an attribute of the tag, not script
     * code, and used to be reported as script content because the tag had
     * been seen and not yet closed — which JS-escaped the URL into
     * `https:\/\/…`.
     */
    public static function rawTextElementAt( array $tags, int $position ): ?string {
        $open = self::rawTextOpenTagAt( $tags, $position );

        return $open === null ? null : $open['name'];
    }

    /**
     * Where the content of the raw-text element containing $position
     * begins — the offset just after its opening tag — or null when the
     * offset is not inside one. What a reader of the script text needs
     * (see TemplateCompiler::insideJsString()): the code before the
     * position, and none of the tag.
     */
    public static function rawTextContentStart( array $tags, int $position ): ?int {
        $open = self::rawTextOpenTagAt( $tags, $position );

        return $open === null ? null : $open['end'];
    }

    /** The opening <script>/<style> tag whose content contains $position. */
    private static function rawTextOpenTagAt( array $tags, int $position ): ?array {
        $open = null;
        foreach ( $tags as $tag ) {
            if ( $tag['start'] >= $position ) {
                break;
            }
            if ( $position < $tag['end'] ) {
                return null;
            }
            if ( ! in_array( $tag['name'], self::RAW_TEXT, true ) || $tag['self_closing'] ) {
                continue;
            }
            $open = $tag['closing'] ? null : $tag;
        }

        return $open;
    }

    /**
     * The offset just past the Twig block (`{{ … }}`, `{% … %}` or `{# … #}`)
     * that starts at $i, or null when no block starts there. Public so a
     * reader of non-Twig text (the JS lexer in TemplateCompiler) can step
     * over a block as one unit instead of reading the quotes inside it.
     */
    public static function twigBlockEndAt( string $source, int $i ): ?int {
        return self::skipTwig( $source, $i );
    }

    /**
     * Every `{{ … }}` in $source, in order, found by the same string- and
     * bracket-aware scan skipTwig() uses — so `{{ "a}}b" }}`, `{{ x|default({"a":
     * {"b": "c"}}) }}` and `{{~ x ~}}` are each one whole expression, where a
     * non-greedy regex ended them at the first `}}` and left a broken
     * template behind. `{% … %}` tags are stepped over as units, so a `{{`
     * inside one is not an expression.
     *
     * An unterminated `{{` ends the list: whatever follows cannot be
     * rewritten safely, and the template does not parse anyway.
     *
     * @return list<array{start: int, end: int, open: string, close: string, expr_start: int, expr_end: int}>
     *   `open`/`close` are the whitespace modifiers (`-`, `~` or empty);
     *   `expr_start`/`expr_end` bound the expression text between them.
     */
    public static function expressions( string $source ): array {
        $found  = [];
        $length = strlen( $source );
        $i      = 0;

        while ( $i < $length ) {
            if ( substr_compare( $source, '{{', $i, 2 ) === 0 ) {
                $exprStart = $i + 2;
                $open      = '';
                if ( isset( $source[ $exprStart ] ) && ( $source[ $exprStart ] === '-' || $source[ $exprStart ] === '~' ) ) {
                    $open = $source[ $exprStart ];
                    $exprStart++;
                }

                $end = self::twigBlockEnd( $source, $exprStart, '}}' );
                if ( $end === null ) {
                    break;
                }

                $close   = $source[ $end - 3 ] === '-' || $source[ $end - 3 ] === '~' ? $source[ $end - 3 ] : '';
                $found[] = [
                    'start'      => $i,
                    'end'        => $end,
                    'open'       => $open,
                    'close'      => $close,
                    'expr_start' => $exprStart,
                    'expr_end'   => $end - 2 - strlen( $close ),
                ];
                $i = $end;
                continue;
            }

            $twigEnd = self::skipTwig( $source, $i );
            $i       = $twigEnd ?? $i + 1;
        }

        return $found;
    }

    /** The tag whose own text (`<` through `>`) contains $position, if any. */
    public static function tagAt( array $tags, int $position ): ?array {
        foreach ( $tags as $tag ) {
            if ( $tag['start'] < $position && $position < $tag['end'] ) {
                return $tag;
            }
            if ( $tag['start'] >= $position ) {
                break;
            }
        }

        return null;
    }

    /** The attribute named $name on $tag, matched exactly and case-insensitively. */
    public static function attribute( array $tag, string $name ): ?array {
        foreach ( $tag['attrs'] as $attr ) {
            if ( $attr['name'] !== '' && strcasecmp( $attr['name'], $name ) === 0 ) {
                return $attr;
            }
        }

        return null;
    }

    /**
     * The first class on $tag that is static text and a plain CSS identifier
     * — usable in a generated selector as-is. A class printed by Twig, or one
     * like `md:flex` that would need escaping, is skipped rather than
     * mis-targeted.
     */
    public static function staticClass( array $tag ): ?string {
        foreach ( self::staticClasses( $tag ) as $class ) {
            return $class;
        }

        return null;
    }

    /** @return string[] Every static, plain-identifier class on $tag. */
    public static function staticClasses( array $tag ): array {
        $attr = self::attribute( $tag, 'class' );
        if ( $attr === null || $attr['value'] === null ) {
            return [];
        }

        $static = preg_replace( self::TWIG_BLOCK, ' ', $attr['value'] ) ?? '';
        $tokens = preg_split( '/\s+/', trim( $static ) ) ?: [];

        return array_values( array_filter(
            $tokens,
            static fn( string $token ) => (bool) preg_match( '/^-?[_a-zA-Z][_a-zA-Z0-9-]*$/', $token )
        ) );
    }

    /**
     * How many elements in $source carry $class as a static class.
     *
     * @param array|null $tags tags( $source ), when the caller already has it.
     */
    public static function countWithClass( string $source, string $class, ?array $tags = null ): int {
        $count = 0;
        foreach ( $tags ?? self::tags( $source ) as $tag ) {
            if ( ! $tag['closing'] && in_array( $class, self::staticClasses( $tag ), true ) ) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Whether $attr on $tag only exists under some Twig condition — it sits
     * inside an `{% if %}` / `{% for %}` opened among the tag's attributes,
     * like `<li {% if hot %}class="card"{% endif %}>`. Such an attribute is
     * not on the element every time it renders.
     */
    public static function isConditional( array $tag, array $attr ): bool {
        $depth = 0;
        foreach ( $tag['attrs'] as $candidate ) {
            if ( $candidate['start'] === $attr['start'] ) {
                return $depth > 0;
            }
            if ( $candidate['name'] !== '' ) {
                continue;
            }

            $block = substr( (string) ( $candidate['text'] ?? '' ), 0, 64 );
            if ( preg_match( '/^\{%-?\s*(if|for)\b/', $block ) ) {
                $depth++;
            } elseif ( preg_match( '/^\{%-?\s*end(if|for)\b/', $block ) ) {
                $depth = max( 0, $depth - 1 );
            }
        }

        return false;
    }

    private static function opensNothing( array $tag ): bool {
        return $tag['self_closing'] || in_array( $tag['name'], self::VOID, true );
    }

    /**
     * @return int|null Offset just past the Twig block starting at $i, or null if none starts there.
     *   An unterminated block runs to the end of the source.
     */
    private static function skipTwig( string $source, int $i ): ?int {
        if ( substr_compare( $source, '{{', $i, 2 ) === 0 ) {
            $close = '}}';
        } elseif ( substr_compare( $source, '{%', $i, 2 ) === 0 ) {
            $close = '%}';
        } elseif ( substr_compare( $source, '{#', $i, 2 ) === 0 ) {
            $end = strpos( $source, '#}', $i + 2 );
            return $end === false ? strlen( $source ) : $end + 2;
        } else {
            return null;
        }

        return self::twigBlockEnd( $source, $i + 2, $close ) ?? strlen( $source );
    }

    /**
     * Offset just past the `}}` or `%}` that closes the Twig block whose
     * body starts at $i, read the way Twig's lexer reads it: a closer inside
     * a string literal is text, and one inside open brackets (a hash such as
     * `{"a": {"b": 1}}`) is punctuation. A `-` or `~` whitespace modifier
     * directly before the closer belongs to it. Null when the source ends
     * first.
     */
    public static function twigBlockEnd( string $source, int $i, string $close ): ?int {
        $length = strlen( $source );
        $depth  = 0;

        while ( $i < $length ) {
            $char = $source[ $i ];

            if ( $char === "'" || $char === '"' ) {
                $i = self::stringEnd( $source, $i );
                continue;
            }

            if ( $depth === 0 ) {
                if ( ( $char === '-' || $char === '~' ) && substr_compare( $source, $close, $i + 1, 2 ) === 0 ) {
                    return $i + 3;
                }
                if ( substr_compare( $source, $close, $i, 2 ) === 0 ) {
                    return $i + 2;
                }
            }

            if ( $char === '(' || $char === '[' || $char === '{' ) {
                $depth++;
            } elseif ( $char === ')' || $char === ']' || $char === '}' ) {
                $depth = max( 0, $depth - 1 );
            }
            $i++;
        }

        return null;
    }

    /**
     * Offset just past the string literal opening at $i (or the end of the
     * source if it never closes). Backslash escapes are honoured in both
     * quote styles; a `#{ … }` interpolation inside a double-quoted string
     * is an expression of its own, scanned as one, so a quote or bracket
     * inside it cannot end the string.
     */
    private static function stringEnd( string $source, int $i ): int {
        $length = strlen( $source );
        $quote  = $source[ $i ];
        $i++;

        while ( $i < $length ) {
            $char = $source[ $i ];
            if ( $char === '\\' ) {
                $i += 2;
                continue;
            }
            if ( $char === $quote ) {
                return $i + 1;
            }
            if ( $quote === '"' && $char === '#' && ( $source[ $i + 1 ] ?? '' ) === '{' ) {
                $i = self::interpolationEnd( $source, $i + 2 );
                continue;
            }
            $i++;
        }

        return $length;
    }

    /** Offset just past the `}` closing a `#{` interpolation whose body starts at $i. */
    private static function interpolationEnd( string $source, int $i ): int {
        $length = strlen( $source );
        $depth  = 0;

        while ( $i < $length ) {
            $char = $source[ $i ];
            if ( $char === "'" || $char === '"' ) {
                $i = self::stringEnd( $source, $i );
                continue;
            }
            if ( $char === '(' || $char === '[' || $char === '{' ) {
                $depth++;
            } elseif ( $char === ')' || $char === ']' ) {
                $depth = max( 0, $depth - 1 );
            } elseif ( $char === '}' ) {
                if ( $depth === 0 ) {
                    return $i + 1;
                }
                $depth--;
            }
            $i++;
        }

        return $length;
    }

    /**
     * @return array|null The tag, or null when the source ends inside it.
     */
    private static function scanTag( string $source, int $start, bool $closing, string $name, int $headLength ): ?array {
        $length      = strlen( $source );
        $position    = $start + $headLength;
        $attrs       = [];
        $selfClosing = false;

        while ( $position < $length ) {
            $char = $source[ $position ];

            if ( ctype_space( $char ) ) {
                $position++;
                continue;
            }

            if ( $char === '>' ) {
                return self::tag( $name, $closing, $selfClosing, $start, $position + 1, $attrs );
            }

            if ( $char === '/' && ( $source[ $position + 1 ] ?? '' ) === '>' ) {
                return self::tag( $name, $closing, true, $start, $position + 2, $attrs );
            }

            $twigEnd = self::skipTwig( $source, $position );
            if ( $twigEnd !== null ) {
                $attrs[]  = [
                    'name' => '', 'quote' => '', 'value' => null,
                    'start' => $position, 'end' => $twigEnd, 'value_start' => $position, 'value_end' => $twigEnd,
                    'text' => substr( $source, $position, $twigEnd - $position ),
                ];
                $position = $twigEnd;
                continue;
            }

            // A name ends where a Twig block begins: `data-hot{% endif %}`
            // is an attribute and then a tag, not one long name.
            if ( ! preg_match( '/\G[^\s"\'>\/={]+/', $source, $nameMatch, 0, $position ) ) {
                // A stray quote, `/` or `=` where a name belongs: step over it.
                $position++;
                continue;
            }

            $attrStart = $position;
            $attrName  = $nameMatch[0];
            $position += strlen( $attrName );

            $afterName = $position;
            while ( $position < $length && ctype_space( $source[ $position ] ) ) {
                $position++;
            }

            if ( ( $source[ $position ] ?? '' ) !== '=' ) {
                $attrs[]  = [
                    'name' => $attrName, 'quote' => '', 'value' => null,
                    'start' => $attrStart, 'end' => $afterName, 'value_start' => $afterName, 'value_end' => $afterName,
                ];
                $position = $afterName;
                continue;
            }

            $position++;
            while ( $position < $length && ctype_space( $source[ $position ] ) ) {
                $position++;
            }

            $quote = $source[ $position ] ?? '';
            if ( $quote === '"' || $quote === "'" ) {
                $valueStart = $position + 1;
                $valueEnd   = self::quotedValueEnd( $source, $valueStart, $quote );
                if ( $valueEnd === null ) {
                    return null;
                }
                $end = $valueEnd + 1;
            } else {
                $quote      = '';
                $valueStart = $position;
                $valueEnd   = self::unquotedValueEnd( $source, $valueStart );
                $end        = $valueEnd;
            }

            $attrs[]  = [
                'name'        => $attrName,
                'quote'       => $quote,
                'value'       => substr( $source, $valueStart, $valueEnd - $valueStart ),
                'start'       => $attrStart,
                'end'         => $end,
                'value_start' => $valueStart,
                'value_end'   => $valueEnd,
            ];
            $position = $end;
        }

        return null;
    }

    private static function quotedValueEnd( string $source, int $position, string $quote ): ?int {
        $length = strlen( $source );

        while ( $position < $length ) {
            $twigEnd = self::skipTwig( $source, $position );
            if ( $twigEnd !== null ) {
                $position = $twigEnd;
                continue;
            }
            if ( $source[ $position ] === $quote ) {
                return $position;
            }
            $position++;
        }

        return null;
    }

    private static function unquotedValueEnd( string $source, int $position ): int {
        $length = strlen( $source );

        while ( $position < $length ) {
            $twigEnd = self::skipTwig( $source, $position );
            if ( $twigEnd !== null ) {
                $position = $twigEnd;
                continue;
            }
            $char = $source[ $position ];
            if ( ctype_space( $char ) || $char === '>' ) {
                break;
            }
            $position++;
        }

        return $position;
    }

    private static function tag( string $name, bool $closing, bool $selfClosing, int $start, int $end, array $attrs ): array {
        return [
            'name'         => $name,
            'closing'      => $closing,
            'self_closing' => $selfClosing,
            'start'        => $start,
            'end'          => $end,
            'attrs'        => $attrs,
        ];
    }

    /**
     * Every `{% for <var> in settings.<name> %}...{% endfor %}` over one
     * repeater, in order — nesting-aware, so a loop whose own body contains
     * another `{% for %}` (feature-grid's comma-split tools list, looped
     * inside each card) is closed by its *matching* `{% endfor %}`, not the
     * first one, which belongs to the inner loop.
     *
     * @return list<array{loop_var: string, start: int, body_start: int, body_end: int, end: int}>
     */
    public static function loopSpans( string $html, string $repeaterName ): array {
        $openPattern = '/\{%-?\s*for\s+(\w+)\s+in\s+settings\.'
            . preg_quote( $repeaterName, '/' )
            . '\s*-?%\}/';

        if ( ! preg_match_all( $openPattern, $html, $opens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return [];
        }

        $spans = [];
        foreach ( $opens as $open ) {
            $bodyStart = $open[0][1] + strlen( $open[0][0] );
            $close     = self::matchingEndfor( $html, $bodyStart );
            if ( $close === null ) {
                continue;
            }

            $spans[] = [
                'loop_var'   => $open[1][0],
                'start'      => $open[0][1],
                'body_start' => $bodyStart,
                'body_end'   => $close[0],
                'end'        => $close[1],
            ];
        }

        return $spans;
    }

    /**
     * Depth-tracked scan for the `{% endfor %}` closing a loop whose body
     * starts at $bodyStart: any `{% for %}` pushes, any `{% endfor %}` pops,
     * and the one that returns to zero closes this loop.
     *
     * @return array{0: int, 1: int}|null [start, end] of the closing tag.
     */
    public static function matchingEndfor( string $html, int $bodyStart ): ?array {
        if ( ! preg_match_all( '/\{%-?\s*(for)\b|\{%-?\s*endfor\s*-?%\}/', $html, $tags, PREG_OFFSET_CAPTURE, $bodyStart ) ) {
            return null;
        }

        $depth = 0;
        foreach ( $tags[0] as $index => $tag ) {
            if ( ( $tags[1][ $index ][0] ?? '' ) !== '' ) {
                $depth++;
                continue;
            }

            if ( $depth > 0 ) {
                $depth--;
                continue;
            }

            return [ $tag[1], $tag[1] + strlen( $tag[0] ) ];
        }

        return null;
    }
}
