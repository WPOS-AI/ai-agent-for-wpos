<?php
/**
 * What a WPOS widget template may do once compiled for Elementor — decided by
 * Twig's own parser, not by pattern matching.
 *
 * A classic WPOS widget renders inside a Twig sandbox (see TwigEngine): a
 * fixed set of tags, filters and functions, and no method calls. The compiled
 * atomic template renders in Elementor's Template_Renderer, which has no
 * sandbox at all. So this class is the sandbox for the atomic path, applied
 * when the template is compiled: nothing the classic sandbox forbids may
 * reach Elementor's Twig, and nothing WPOS's own Twig extensions provide may
 * either, since Elementor's Twig and the editor canvas's Twing do not have
 * them.
 *
 * It parses with Twig's lexer and parser rather than regexes because the
 * earlier regex version was bypassable: `{%~ include %}` slipped past a
 * `{%-?` pattern, and core filters like `map('system')` accept a PHP callable
 * by name — code execution in an unsandboxed environment.
 *
 * @package WPOS\Widget\Atomic
 */

namespace WPOS\Widget\Atomic;

defined('ABSPATH') || exit;

use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\Binary\RangeBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\Expression\FunctionExpression;
use Twig\Node\Expression\ArrayExpression;
use Twig\Node\Expression\ArrowFunctionExpression;
use Twig\Node\Expression\BlockReferenceExpression;
use Twig\Node\Expression\GetAttrExpression;
use Twig\Node\Expression\MacroReferenceExpression;
use Twig\Node\Expression\MethodCallExpression;
use Twig\Node\Expression\NameExpression;
use Twig\Node\Expression\ParentExpression;
use Twig\Node\Expression\TestExpression;
use Twig\Node\Expression\Unary\NegUnary;
use Twig\Node\Expression\Unary\PosUnary;
use Twig\Node\ForNode;
use Twig\Node\Node;
use Twig\Node\PrintNode;
use Twig\Node\SetNode;
use Twig\Source;
use Twig\Template;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class TemplatePolicy {

    /** Tags the classic sandbox allows. */
    private const TAGS = [ 'if', 'for', 'set' ];

    /**
     * Filters the classic sandbox allows that Elementor's Twig and Twing also
     * have — the WordPress escapers included, since TemplateCompiler rewrites
     * them to core ones. `raw` is not among them: the classic sandbox refuses
     * it too.
     */
    private const FILTERS = [
        'escape', 'e', 'esc_html', 'esc_attr', 'esc_url',
        'date', 'upper', 'lower', 'length', 'join', 'split', 'trim', 'title', 'capitalize',
        'nl2br', 'striptags', 'first', 'last', 'slice', 'default', 'replace', 'json_encode',
        'keys', 'merge',
    ];

    /** Functions likewise. */
    private const FUNCTIONS = [ 'range' ];

    /**
     * The most items one `range()` / `a..b` may produce. Elementor's Twig
     * builds the whole list before the loop starts, so a bound that is
     * a setting (`range(1, settings.count)`, with the count set to a billion
     * by anyone who can edit the page) is a memory and time bomb on the
     * front end. Bounds therefore have to be literal whole numbers, and
     * their span is capped here.
     */
    public const MAX_RANGE_ITEMS = 1000;

    /**
     * Twig tests that only inspect a value. `true` and `false` among them
     * because Twig itself wraps every `if` condition and `? :` in one. Not
     * `constant`, which reads any PHP constant by name.
     */
    private const TESTS = [ 'defined', 'empty', 'null', 'none', 'same as', 'even', 'odd', 'iterable', 'divisible by', 'sequence', 'mapping', 'true', 'false' ];

    /**
     * Expressions no WPOS template may contain: they reach other templates
     * or blocks, or call code. The classic sandbox blocks the same things at
     * render time; Elementor's Twig has no sandbox, so they are refused here.
     */
    private const FORBIDDEN_NODES = [
        BlockReferenceExpression::class => 'block()',
        ParentExpression::class         => 'parent()',
        MacroReferenceExpression::class => 'a macro call',
        MethodCallExpression::class     => 'a method call',
        ArrowFunctionExpression::class  => 'an arrow function',
    ];

    /**
     * Allowed by the classic sandbox, but provided by WPOS's own Twig
     * extensions — so a classic widget can use them and a compiled one
     * cannot. Named separately only so the message can say why.
     */
    private const WPOS_ONLY = [
        'esc_js', 'responsive', 'render_attrs', 'component', 'icon', 'image', 'render_attr',
        'put_items', 'get_items', 'debug', 'get_permalink', 'get_the_title', 'get_the_excerpt',
        'get_the_content', 'get_post_thumbnail', 'wp_get_attachment_image', 'wp_get_attachment_url',
        'home_url', 'site_url', 'admin_url', 'plugins_url', 'get_avatar', 'get_avatar_url',
        'is_user_logged_in', 'current_user_can', 'date_i18n', 'human_time_diff', 'current_time',
    ];

    private static ?Environment $environment = null;

    /**
     * Why $source may not be compiled for Elementor, one message per problem;
     * empty when it may.
     *
     * @return string[]
     */
    public static function violations( string $source ): array {
        if ( trim( $source ) === '' ) {
            return [];
        }

        // The lexer turns a verbatim block into plain text before the parser
        // sees any tag, so it is checked on the source. It is inert, but the
        // literal `{{ }}` inside it would then be rewritten as an expression.
        if ( preg_match( '/\{%[-~]?\s*verbatim\b/', $source ) ) {
            return [ 'The template uses the Twig tag "verbatim", which WPOS widget templates may not use.' ];
        }

        $module = self::parse( $source );
        if ( is_string( $module ) ) {
            return [ $module ];
        }

        $problems = [];
        self::walk( $module, $problems );

        return array_values( array_unique( $problems ) );
    }

    /**
     * The name of the filter applied last to the whole of `{{ $expression }}`
     * — `json_encode` in `settings.items|json_encode` — or null when there is
     * none or it does not parse.
     */
    public static function outermostFilter( string $expression ): ?string {
        $module = self::parse( '{{ ' . $expression . ' }}' );
        if ( is_string( $module ) ) {
            return null;
        }

        $print = self::firstPrint( $module );
        $node  = $print === null ? null : $print->getNode( 'expr' );

        return $node instanceof FilterExpression ? (string) $node->getAttribute( 'name' ) : null;
    }

    /**
     * Why $source does not parse as Twig, or null when it does. The
     * compiler runs this on the template it assembled, as the backstop for
     * its own rewriting: a rewrite that produced something Twig cannot parse
     * used to ship, and rendered as nothing (Elementor swallows the error).
     */
    public static function parseError( string $source ): ?string {
        $module = self::parse( $source );

        return is_string( $module ) ? $module : null;
    }

    /** Backstop: a URL filter must never survive the runtime-guard rewrite. */
    public static function hasUrlEscape( string $source ): bool {
        $module = self::parse( $source );
        if ( is_string( $module ) ) {
            return true; // A parse failure cannot establish safe rewriting.
        }
        $pending = [ $module ];
        while ( $pending !== [] ) {
            $node = array_pop( $pending );
            if ( $node instanceof FilterExpression && $node->getAttribute( 'name' ) === 'esc_url' ) {
                return true;
            }
            foreach ( $node as $child ) {
                $pending[] = $child;
            }
        }
        return false;
    }

    /** Control paths read by any expression, including aliases and loop fields. */
    public static function controlReads( string $source ): array {
        $module = self::parse( $source );
        if ( is_string( $module ) ) {
            return [ '*' ]; // Invalid syntax cannot establish that a prop is unused.
        }
        $aliases = [];
        $found = [];
        self::collectUrlReads( $module, [], $aliases, $found, true );
        return array_values( array_unique( $found ) );
    }

    /**
     * Every value the template passes through `|esc_url`, as the control it
     * belongs to: `settings.cta` for a top-level control, `links.url` for
     * the field `url` of the repeater looped as `{% for l in settings.links
     * %}`. Read off the parsed tree, so the filter is found however the
     * expression is written — `{{ settings.a|trim|esc_url }}`, `url({{
     * settings.bg|esc_url }})` in the CSS, `(settings.a ~ settings.b)|esc_url`
     * (both operands). A `{% set u = settings.cta %}` alias resolves to its
     * source.
     *
     * The compiler uses this to give such a control the URL-sanitizing prop
     * whatever type it was declared with: the template's escape is what
     * kept a `javascript:` href out on the classic path, and the compiled
     * template cannot apply it the same way in both engines, so the check
     * moves to the save (see PropMap::compileUrl()).
     *
     * @return string[] Distinct paths; a value that cannot be traced to a
     *   control is left out.
     */
    public static function urlEscapedReads( string $source ): array {
        if ( trim( $source ) === '' ) {
            return [];
        }

        $module = self::parse( $source );
        if ( is_string( $module ) ) {
            return [];
        }

        $aliases = [];
        $found   = [];
        self::collectUrlReads( $module, [], $aliases, $found );

        return array_values( array_unique( $found ) );
    }

    /**
     * @param array<string,string> $loops   Loop variable => repeater name, for the loops enclosing $node.
     * @param array<string,string> $aliases `{% set %}` variable => the path it was assigned.
     * @param string[]             $found
     */
    private static function collectUrlReads( Node $node, array $loops, array &$aliases, array &$found, bool $allReads = false ): void {
        if ( $node instanceof ForNode ) {
            $inner = $loops;
            $sequence = $node->getNode( 'seq' );
            $base = $sequence;
            // These filters preserve row identity. Their arguments are reads,
            // but merely iterating a sequence does not consume every row field.
            while ( $allReads && $base instanceof FilterExpression
                && in_array( (string) $base->getAttribute( 'name' ), [ 'slice', 'reverse' ], true ) ) {
                foreach ( $base as $key => $child ) {
                    if ( $key !== 'node' ) {
                        self::collectUrlReads( $child, $loops, $aliases, $found, true );
                    }
                }
                $base = $base->getNode( 'node' );
            }
            $seq = self::readPath( $base, $loops, $aliases );
            $known = $seq !== null && count( $seq ) === 2 && $seq[0] === 'settings';
            if ( $known ) {
                $inner[ (string) $node->getNode( 'value_target' )->getAttribute( 'name' ) ] = $seq[1];
            }
            $innerAliases = $aliases;
            foreach ( [ 'value_target', 'key_target' ] as $target ) {
                if ( $node->hasNode( $target ) && $node->getNode( $target )->hasAttribute( 'name' ) ) {
                    unset( $innerAliases[ $node->getNode( $target )->getAttribute( 'name' ) ] );
                }
            }
            foreach ( $node as $key => $child ) {
                if ( $allReads && ( $key === 'value_target' || $key === 'key_target' || ( $key === 'seq' && $known ) ) ) {
                    continue;
                }
                self::collectUrlReads( $child, $inner, $innerAliases, $found, $allReads );
            }
            return;
        }

        if ( $node instanceof SetNode && $node->hasNode( 'names' ) && $node->hasNode( 'values' ) ) {
            $names  = iterator_to_array( $node->getNode( 'names' ), false );
            $values = $node->getNode( 'values' );
            $values = $values instanceof AbstractExpression ? [ $values ] : iterator_to_array( $values, false );
            foreach ( $names as $index => $name ) {
                $path = isset( $values[ $index ] ) ? self::readPath( $values[ $index ], $loops, $aliases ) : null;
                if ( $path !== null && $name->hasAttribute( 'name' ) ) {
                    $aliases[ (string) $name->getAttribute( 'name' ) ] = implode( '.', $path );
                } elseif ( $name->hasAttribute( 'name' ) ) {
                    unset( $aliases[ (string) $name->getAttribute( 'name' ) ] );
                    if ( $allReads && isset( $values[ $index ] ) ) {
                        self::collectUrlReads( $values[ $index ], $loops, $aliases, $found, true );
                    }
                }
            }
        }

        if ( $allReads && $node instanceof SetNode ) {
            return;
        }

        if ( $allReads && ( $node instanceof GetAttrExpression || $node instanceof NameExpression ) ) {
            $path = self::readPath( $node, $loops, $aliases );
            if ( $path === null && $node instanceof GetAttrExpression ) {
                $path = self::readPath( $node->getNode( 'node' ), $loops, $aliases );
                if ( $path !== null ) {
                    $path[] = '*';
                }
            }
            if ( $path !== null ) {
                if ( $path[0] === 'settings' ) {
                    array_shift( $path );
                    $found[] = $path === [] ? '*' : implode( '.', $path );
                } elseif ( $node instanceof GetAttrExpression || ( $node instanceof NameExpression && ( isset( $aliases[ $node->getAttribute( 'name' ) ] ) || isset( $loops[ $node->getAttribute( 'name' ) ] ) ) ) ) {
                    $found[] = implode( '.', $path );
                }
            }
            // The attribute chain is one read. Rewalking its base would turn
            // every settings.foo access into a wildcard read of all settings.
            if ( $node instanceof GetAttrExpression && $node->hasNode( 'attribute' ) ) {
                if ( $path === null ) {
                    self::collectUrlReads( $node->getNode( 'node' ), $loops, $aliases, $found, true );
                }
                self::collectUrlReads( $node->getNode( 'attribute' ), $loops, $aliases, $found, true );
            }
            return;
        }

        if ( $node instanceof FilterExpression && (string) $node->getAttribute( 'name' ) === 'esc_url' && $node->hasNode( 'node' ) ) {
            self::collectReads( $node->getNode( 'node' ), $loops, $aliases, $found );
        }

        foreach ( $node as $child ) {
            self::collectUrlReads( $child, $loops, $aliases, $found, $allReads );
        }
    }

    /**
     * Every value read anywhere under $node, as the control it belongs to.
     *
     * @param string[] $found
     */
    private static function collectReads( Node $node, array $loops, array $aliases, array &$found ): void {
        $path = self::readPath( $node, $loops, $aliases );
        if ( $path !== null ) {
            // The chain is one value (an index inside it, `items[i]`, is a
            // key, not the URL); a bare loop variable is a row, not a value.
            if ( count( $path ) >= 2 ) {
                $found[] = $path[0] . '.' . $path[1];
            }
            return;
        }

        foreach ( $node as $child ) {
            self::collectReads( $child, $loops, $aliases, $found );
        }
    }

    /**
     * A variable or attribute chain as a path, resolved to the control it
     * reads: `settings.cta.url` -> [settings, cta, url]; `l.url` inside `{%
     * for l in settings.links %}` -> [links, url]; a `{% set %}` alias to
     * what it was set from. Null for anything that is not a read.
     *
     * @return string[]|null
     */
    private static function readPath( Node $node, array $loops, array $aliases ): ?array {
        if ( $node instanceof NameExpression ) {
            $name = (string) $node->getAttribute( 'name' );
            if ( isset( $aliases[ $name ] ) ) {
                return explode( '.', $aliases[ $name ] );
            }
            return [ $loops[ $name ] ?? $name ];
        }

        if ( ! $node instanceof GetAttrExpression || ! $node->hasNode( 'node' ) || ! $node->hasNode( 'attribute' ) ) {
            return null;
        }

        $attribute = $node->getNode( 'attribute' );
        if ( ! $attribute instanceof ConstantExpression ) {
            return null;
        }

        $base = self::readPath( $node->getNode( 'node' ), $loops, $aliases );
        if ( $base === null ) {
            return null;
        }

        $path = array_merge( $base, [ (string) $attribute->getAttribute( 'value' ) ] );
        if ( $path[0] === '_context' && ( $path[1] ?? null ) === 'settings' ) {
            array_shift( $path );
        }

        // NameExpression already resolves loop variables and aliases. The
        // resulting control name may itself be another loop variable; mapping
        // it again would attribute this read (and URL protection) to the wrong
        // repeater.
        return $path;
    }

    /**
     * @return Node|string The parsed module, or the syntax error as a message.
     */
    private static function parse( string $source ) {
        $env = self::environment();

        try {
            return $env->parse( $env->tokenize( new Source( $source, 'wpos-widget' ) ) );
        } catch ( SyntaxError $e ) {
            return sprintf( 'The template does not parse as Twig: %s', $e->getRawMessage() );
        }
    }

    /**
     * A bare Twig environment that knows every name, so that parsing never
     * fails on an unknown filter or function — deciding which are allowed is
     * this class's job, done on the parsed tree.
     */
    private static function environment(): Environment {
        if ( self::$environment === null ) {
            $env = new Environment( new ArrayLoader(), [ 'autoescape' => false, 'cache' => false ] );
            $env->registerUndefinedFilterCallback( static fn( string $name ) => new TwigFilter( $name, static fn( $value ) => $value ) );
            $env->registerUndefinedFunctionCallback( static fn( string $name ) => new TwigFunction( $name, static fn() => null ) );
            self::$environment = $env;
        }

        return self::$environment;
    }

    /**
     * @param string[] $problems
     */
    private static function walk( Node $node, array &$problems ): void {
        $tag = $node->getNodeTag();
        if ( $tag !== null && ! in_array( $tag, self::TAGS, true ) ) {
            $problems[] = sprintf( 'The template uses the Twig tag "%s", which WPOS widget templates may not use.', $tag );
        }

        if ( $node instanceof FilterExpression ) {
            self::check( 'filter', (string) $node->getAttribute( 'name' ), self::FILTERS, $problems );
        } elseif ( $node instanceof FunctionExpression ) {
            $function = (string) $node->getAttribute( 'name' );
            self::check( 'function', $function, self::FUNCTIONS, $problems );
            if ( $function === 'range' ) {
                self::checkRange( self::rangeArguments( $node ), $problems );
            }
        } elseif ( $node instanceof TestExpression ) {
            $test = (string) $node->getAttribute( 'name' );
            if ( ! in_array( $test, self::TESTS, true ) ) {
                $problems[] = sprintf( 'The template uses the Twig test "%s", which WPOS widget templates may not use.', $test );
            }
        } elseif ( $node instanceof GetAttrExpression && self::callsSomething( $node ) ) {
            $problems[] = 'The template calls a method, or reads an attribute through attribute(), which WPOS widget templates may not do.';
        }

        if ( $node instanceof RangeBinary ) {
            self::checkRange( [ 'low' => $node->getNode( 'left' ), 'high' => $node->getNode( 'right' ) ], $problems );
        }

        foreach ( self::FORBIDDEN_NODES as $class => $what ) {
            if ( $node instanceof $class ) {
                $problems[] = sprintf( 'The template uses %s, which WPOS widget templates may not use.', $what );
            }
        }

        foreach ( $node as $child ) {
            self::walk( $child, $problems );
        }
    }

    /**
     * The arguments of a `range()` call by parameter name, whether they were
     * passed by position or by name.
     *
     * @return array<string, Node>
     */
    private static function rangeArguments( FunctionExpression $node ): array {
        $names = [ 'low', 'high', 'step' ];
        $found = [];
        $i     = 0;
        foreach ( $node->getNode( 'arguments' ) as $key => $argument ) {
            $found[ is_int( $key ) ? ( $names[ $i ] ?? "extra{$i}" ) : (string) $key ] = $argument;
            ++$i;
        }

        return $found;
    }

    /**
     * A range must have literal whole-number (or single-character) bounds
     * and a literal step, and produce at most MAX_RANGE_ITEMS items.
     *
     * @param array<string, Node> $arguments low, high, and optionally step.
     * @param string[]            $problems
     */
    private static function checkRange( array $arguments, array &$problems ): void {
        $fixed = 'The template builds a range() / `..` whose bounds are not fixed numbers (or are more than %d items apart), so it could be made to loop without limit — use literal bounds.';
        $fail  = static function () use ( &$problems, $fixed ): void {
            $problems[] = sprintf( $fixed, self::MAX_RANGE_ITEMS );
        };

        if ( ! isset( $arguments['low'], $arguments['high'] ) || array_diff( array_keys( $arguments ), [ 'low', 'high', 'step' ] ) !== [] ) {
            $fail();
            return;
        }

        $low  = self::literalBound( $arguments['low'] );
        $high = self::literalBound( $arguments['high'] );
        $step = isset( $arguments['step'] ) ? self::literalBound( $arguments['step'] ) : 1;

        // A one-character string bound (range('a', 'e')) is a letter range:
        // at most 256 items, whatever it is.
        if ( is_string( $low ) && is_string( $high ) && $step === 1 ) {
            return;
        }

        if ( ! is_int( $low ) || ! is_int( $high ) || ! is_int( $step ) || $step === 0 || intdiv( abs( $high - $low ), abs( $step ) ) + 1 > self::MAX_RANGE_ITEMS ) {
            $fail();
        }
    }

    /**
     * A bound's value when it is written into the template: an integer (with
     * an optional sign), or a one-character string; null for anything that is
     * read from somewhere at render time.
     *
     * @return int|string|null
     */
    private static function literalBound( Node $node ) {
        if ( $node instanceof NegUnary || $node instanceof PosUnary ) {
            $inner = self::literalBound( $node->getNode( 'node' ) );

            return is_int( $inner ) ? ( $node instanceof NegUnary ? -$inner : $inner ) : null;
        }

        if ( ! $node instanceof ConstantExpression ) {
            return null;
        }

        $value = $node->getAttribute( 'value' );
        if ( is_int( $value ) && abs( $value ) <= PHP_INT_MAX / 4 ) {
            return $value;
        }

        return is_string( $value ) && strlen( $value ) === 1 ? $value : null;
    }

    /**
     * @param string[] $allowed
     * @param string[] $problems
     */
    private static function check( string $kind, string $name, array $allowed, array &$problems ): void {
        if ( in_array( $name, $allowed, true ) ) {
            return;
        }

        $problems[] = in_array( $name, self::WPOS_ONLY, true )
            ? sprintf( 'The template uses the %s "%s", which only the WPOS renderer has — Elementor\'s Twig and the editor canvas do not, so the element would render nothing.', $kind, $name )
            : sprintf( 'The template uses the %s "%s", which WPOS widget templates may not use.', $kind, $name );
    }

    /**
     * `x.y` and `x[k]` read a value. What does not: an explicit method call,
     * any attribute access with arguments (`attribute(x, 'm', [a])`), and the
     * `attribute()` form at all — the one way to reach a member by a
     * computed name, and to call it — which Twig parses without the empty
     * arguments list a plain `x.y` carries.
     */
    private static function callsSomething( GetAttrExpression $node ): bool {
        if ( $node->getAttribute( 'type' ) === Template::METHOD_CALL ) {
            return true;
        }

        if ( $node->getAttribute( 'type' ) === Template::ARRAY_CALL ) {
            return false;
        }

        if ( ! $node->hasNode( 'arguments' ) ) {
            return true;
        }

        $arguments = $node->getNode( 'arguments' );

        return ! $arguments instanceof ArrayExpression || count( $arguments ) > 0;
    }

    private static function firstPrint( Node $node ): ?PrintNode {
        if ( $node instanceof PrintNode ) {
            return $node;
        }
        foreach ( $node as $child ) {
            $found = self::firstPrint( $child );
            if ( $found !== null ) {
                return $found;
            }
        }

        return null;
    }
}
