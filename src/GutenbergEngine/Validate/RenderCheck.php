<?php
/**
 * L3: render the source and report the blocks that produced nothing (04 §8).
 *
 * How:
 *  - Each block of $tree carries its path in the internal key KEY_PATH (a parse_blocks()-shape key, never a
 *    block attribute, so no block sees a changed attribute). The tree is rendered as do_blocks() renders
 *    content: render_block() of every top-level block (wp-includes/blocks.php:2572-2599, 7.1.5). WP_Block keeps
 *    the whole parsed block, extra keys included (class-wp-block.php:128), for inner blocks too, and passes it to
 *    the render_block filter (class-wp-block.php:717).
 *  - During this render only, a render_block filter at the latest priority adds data-wpos-path="<path>" to the
 *    first tag of each block's output with WP_HTML_Tag_Processor (wp-includes/html-api/class-wp-html-tag-
 *    processor.php). When that tag already carries a path (a block without a wrapper of its own), the paths are
 *    listed space-separated, outer first. Blocks rendered outside the tree (a synced pattern's or template
 *    part's content) carry no path key and are left alone.
 *  - A block is present when a tag of the final HTML carries its path, or when its own output was non-empty
 *    text without any tag. Missing reasons: `unknown_type` (not registered), `parent_not_rendered` (an ancestor
 *    is missing), `hidden` (metadata.blockVisibility === false: wp_render_block_visibility_support returns '',
 *    block-supports/block-visibility.php:27-35, 6.9+; not a failure), `no_output` (registered and rendered
 *    nothing), `render_error` (the render threw: rendered false, every block reported).
 *  - Context (04 §8): global $post is the main post (render_block derives postId/postType from it,
 *    blocks.php:2413, :2480-2490); for templates and parts the main query is set up for the template's context:
 *    the front page for home / front-page / index, the newest published post of the matching type for single* /
 *    page*, an empty query otherwise. Password-protected posts render with a post_password_required filter
 *    returning false for that post only (wp-includes/post-template.php post_password_required()).
 *  - Everything is undone in `finally`: filters, $post, the query globals.
 *
 * Owner: GB-VERIFY-RENDER. Spec: 04 §8.
 *
 * @package WPOS\GutenbergEngine\Validate
 */

namespace WPOS\GutenbergEngine\Validate;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Result;
use WPOS\GutenbergEngine\Tree\Tree;

final class RenderCheck
{
    /** The parsed-block key carrying the block's path during a verify render. Never stored. */
    public const KEY_PATH = 'wpos:verify_path';

    /** The attribute the verify render adds (04 §8). */
    public const ATTRIBUTE = 'data-wpos-path';

    public const REASON_UNKNOWN_TYPE = 'unknown_type';
    public const REASON_PARENT_NOT_RENDERED = 'parent_not_rendered';
    public const REASON_NO_OUTPUT = 'no_output';
    public const REASON_HIDDEN = 'hidden';
    public const REASON_RENDER_ERROR = 'render_error';
    /** A block that renders only when its context calls for it (not a failure, EVAL-F1). */
    public const REASON_CONDITIONAL = 'conditional';

    /**
     * Blocks that legitimately render nothing in some contexts: pagination with one page, "no results" when
     * there are results, a term description that is empty, a featured image or terms the post does not have,
     * an adjacent-post link with no adjacent post (block-library *.php render callbacks return '').
     */
    public const CONDITIONAL = [
        'core/query-pagination', 'core/query-pagination-next', 'core/query-pagination-previous', 'core/query-pagination-numbers',
        'core/query-no-results',
        'core/comments-pagination', 'core/comments-pagination-next', 'core/comments-pagination-previous', 'core/comments-pagination-numbers',
        'core/post-navigation-link', 'core/term-description', 'core/post-featured-image', 'core/post-terms',
    ];

    /** @var array<string,true> paths whose own output was non-empty text without a tag */
    private array $textOnly = [];

    /**
     * @param \Closure|null $render override of the render (tests): fn(DocumentRef $doc, list<array> $blocks): string,
     *   the blocks carrying KEY_PATH; it must return the HTML with the data-wpos-path attributes
     * @param \Closure|null $isRegistered fn(string $name): bool (tests); default WP_Block_Type_Registry
     * @param \Closure|null $onHtml fn(string $html): void — receives the stamped HTML (Verify uses it for L4 selectors)
     */
    public function __construct(
        private readonly ?\Closure $render = null,
        private readonly ?\Closure $isRegistered = null,
        private readonly ?\Closure $onHtml = null,
    ) {
    }

    /**
     * verify_result (Result::blockVerify) for $tree rendered as $doc.
     *
     * @return array{rendered:bool,missing:list<array<string,string>>,html_bytes?:int}
     */
    public function check(DocumentRef $doc, Tree $tree): array
    {
        $blocks = self::stamp($tree->blocks());
        $nodes = Tree::preorder($tree->blocks());
        $this->textOnly = [];

        try {
            $html = $this->render !== null ? (string) ($this->render)($doc, $blocks) : $this->renderInContext($doc, $blocks);
        } catch (\Throwable $e) {
            // The front end would fail the same way: nothing of this document is shown.
            $missing = [];
            foreach ($nodes as $n) {
                $missing[] = ['path' => $n['path'], 'name' => Tree::nameOf($n['block']), 'reason' => self::REASON_RENDER_ERROR];
            }
            return Result::blockVerify(false, $missing);
        }
        if ($this->onHtml !== null) {
            ($this->onHtml)($html);
        }

        $missing = self::missing($nodes, self::renderedPaths($html) + $this->textOnly, $this->isRegistered ?? self::registryCheck());
        $hiddenOnly = array_filter($missing, static fn (array $m): bool => !in_array($m['reason'] ?? '', [self::REASON_HIDDEN, self::REASON_CONDITIONAL], true)) === [];
        $rendered = trim($html) !== '' || $nodes === [] || $hiddenOnly;

        return Result::blockVerify($rendered, $missing, strlen($html));
    }

    // -----------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------

    /**
     * The blocks with KEY_PATH set on every node (top-level gaps keep no path, as in Tree::preorder).
     *
     * @param list<array<string,mixed>> $blocks parse_blocks() shape
     * @return list<array<string,mixed>>
     */
    public static function stamp(array $blocks, ?string $parent = null): array
    {
        $out = [];
        $i = 0;
        foreach (array_values($blocks) as $block) {
            if (!is_array($block)) {
                continue;
            }
            if ($parent === null && Tree::isGap($block)) {
                $out[] = $block;
                continue;
            }
            $path = $parent === null ? (string) $i : $parent . '.' . $i;
            $block[self::KEY_PATH] = $path;
            if (isset($block['innerBlocks']) && is_array($block['innerBlocks'])) {
                $block['innerBlocks'] = self::stamp($block['innerBlocks'], $path);
            }
            $out[] = $block;
            $i++;
        }
        return $out;
    }

    /**
     * Every path carried by a data-wpos-path attribute in $html. Pure (a regex over the serialized attribute,
     * whose value WP_HTML_Tag_Processor writes escaped and double-quoted; paths are digits and dots only).
     *
     * @return array<string,true>
     */
    public static function renderedPaths(string $html): array
    {
        $out = [];
        if (preg_match_all('~\s' . self::ATTRIBUTE . '="([0-9. ]+)"~', $html, $m) > 0) {
            foreach ($m[1] as $list) {
                foreach (preg_split('~\s+~', trim($list)) ?: [] as $p) {
                    if ($p !== '') {
                        $out[$p] = true;
                    }
                }
            }
        }
        return $out;
    }

    /**
     * Missing rows for the preorder $nodes given the present paths.
     *
     * @param list<array{path:string,parent:?string,block:array}> $nodes Tree::preorder()
     * @param array<string,true> $present
     * @param \Closure $isRegistered fn(string $name): bool
     * @return list<array{path:string,name:string,reason:string}>
     */
    public static function missing(array $nodes, array $present, \Closure $isRegistered): array
    {
        $missingPaths = [];
        $out = [];
        foreach ($nodes as $n) {
            $path = $n['path'];
            if (isset($present[$path])) {
                continue;
            }
            $block = $n['block'];
            $name = Tree::nameOf($block);
            $parentMissing = $n['parent'] !== null && isset($missingPaths[$n['parent']]);
            $attrs = Tree::attrsOf($block);
            if ($parentMissing && in_array($missingPaths[$n['parent']], [self::REASON_HIDDEN, self::REASON_CONDITIONAL], true)) {
                // Inside a hidden or conditional block: not a failure either.
                $reason = $missingPaths[$n['parent']];
            } elseif ($parentMissing) {
                $reason = self::REASON_PARENT_NOT_RENDERED;
            } elseif (in_array($name, self::CONDITIONAL, true)) {
                $reason = self::REASON_CONDITIONAL;
            } elseif (($attrs['metadata']['blockVisibility'] ?? null) === false) {
                $reason = self::REASON_HIDDEN;
            } elseif ($name !== Tree::FREEFORM && !$isRegistered($name)) {
                $reason = self::REASON_UNKNOWN_TYPE;
            } else {
                $reason = self::REASON_NO_OUTPUT;
            }
            $missingPaths[$path] = $reason;
            $out[] = ['path' => $path, 'name' => $name, 'reason' => $reason];
        }
        return $out;
    }

    /**
     * gb_not_rendered warnings for a verify result (hidden blocks are not failures). For writes with
     * verify: true and gb_verify.
     *
     * @param array<string,mixed> $verify verify_result
     * @return list<array<string,mixed>>
     */
    public static function warnings(array $verify, ?string $doc = null): array
    {
        $out = [];
        foreach ((array) ($verify['missing'] ?? []) as $row) {
            if (!is_array($row) || !is_string($row['path'] ?? null) || in_array($row['reason'] ?? null, [self::REASON_HIDDEN, self::REASON_CONDITIONAL], true)) {
                continue;
            }
            $out[] = Result::blockWarning(
                ErrorCodes::GB_NOT_RENDERED,
                ['name' => (string) ($row['name'] ?? 'unknown'), 'reason' => (string) ($row['reason'] ?? self::REASON_NO_OUTPUT)],
                null,
                $row['path'],
                null,
                $doc
            );
        }
        return Result::dedupe($out);
    }

    /**
     * The template context of 04 §8 for a template slug: ['front'] for home / front-page / index,
     * ['newest', <post type>] for single* / page*, a representative archive for archive templates (EVAL-F1:
     * they rendered without one, so inherited queries, query titles, term descriptions and pagination read as
     * not rendered): ['term', <taxonomy>, <term slug>?] for category* / tag* / taxonomy-*, ['author'],
     * ['date'] for archive / date, ['post_type_archive', <type>] for archive-<type>, ['search']; ['empty']
     * otherwise (404, ...).
     *
     * @return array{0:string,1?:string,2?:string}
     */
    public static function templateContext(string $slug): array
    {
        if (in_array($slug, ['home', 'front-page', 'index'], true)) {
            return ['front'];
        }
        foreach (['category' => 'category', 'tag' => 'post_tag'] as $prefix => $taxonomy) {
            if ($slug === $prefix) {
                return ['term', $taxonomy];
            }
            if (str_starts_with($slug, $prefix . '-')) {
                return ['term', $taxonomy, substr($slug, strlen($prefix) + 1)];
            }
        }
        if (str_starts_with($slug, 'taxonomy-')) {
            // taxonomy-<tax> or taxonomy-<tax>-<term> (wp-includes/template.php get_taxonomy_template()).
            $rest = substr($slug, 9);
            if (function_exists('taxonomy_exists')) {
                $parts = explode('-', $rest);
                for ($n = count($parts); $n > 0; $n--) {
                    $tax = implode('-', array_slice($parts, 0, $n));
                    if (taxonomy_exists($tax)) {
                        $term = implode('-', array_slice($parts, $n));
                        return $term === '' ? ['term', $tax] : ['term', $tax, $term];
                    }
                }
            }
            return ['term', $rest];
        }
        if ($slug === 'author' || str_starts_with($slug, 'author-')) {
            return ['author'];
        }
        if ($slug === 'archive' || $slug === 'date') {
            return ['date'];
        }
        if (str_starts_with($slug, 'archive-')) {
            return ['post_type_archive', substr($slug, 8)];
        }
        if ($slug === 'search') {
            return ['search'];
        }
        if ($slug === 'page' || str_starts_with($slug, 'page-')) {
            return ['newest', 'page'];
        }
        if ($slug === 'single' || $slug === 'singular') {
            return ['newest', 'post'];
        }
        if (str_starts_with($slug, 'single-')) {
            // single-<type> or single-<type>-<slug> (wp-includes/template.php get_single_template()).
            $rest = substr($slug, 7);
            if (function_exists('post_type_exists')) {
                $parts = explode('-', $rest);
                for ($n = count($parts); $n > 0; $n--) {
                    $type = implode('-', array_slice($parts, 0, $n));
                    if (post_type_exists($type)) {
                        return ['newest', $type];
                    }
                }
            }
            return ['newest', 'post'];
        }
        return ['empty'];
    }

    // -----------------------------------------------------------------
    // WordPress
    // -----------------------------------------------------------------

    /**
     * render_block filter (verify render only): stamp the first tag of the block's output with its path.
     *
     * @param mixed $content
     * @param mixed $block
     * @return mixed
     */
    public function stampOutput($content, $block)
    {
        if (!is_string($content) || !is_array($block) || !isset($block[self::KEY_PATH]) || !is_string($block[self::KEY_PATH])) {
            return $content;
        }
        $path = $block[self::KEY_PATH];
        $tags = new \WP_HTML_Tag_Processor($content);
        if (!$tags->next_tag()) {
            if (trim(wp_strip_all_tags($content)) !== '') {
                $this->textOnly[$path] = true;
            }
            return $content;
        }
        $existing = $tags->get_attribute(self::ATTRIBUTE);
        $tags->set_attribute(self::ATTRIBUTE, is_string($existing) && $existing !== '' ? $path . ' ' . $existing : $path);
        return $tags->get_updated_html();
    }

    /** @param list<array<string,mixed>> $blocks */
    private function renderInContext(DocumentRef $doc, array $blocks): string
    {
        global $post, $wp_query, $wp_the_query;

        $savedPost = $post ?? null;
        $savedQuery = $wp_query ?? null;
        $savedTheQuery = $wp_the_query ?? null;
        $filter = [$this, 'stampOutput'];
        $password = null;

        add_filter('render_block', $filter, PHP_INT_MAX, 2);
        try {
            if ($doc->isTemplateKind()) {
                $this->setUpTemplateQuery($doc);
            } elseif ($doc->postId !== null) {
                $main = get_post($doc->postId);
                if ($main instanceof \WP_Post) {
                    $post = $main;
                    setup_postdata($main);
                    if ((string) $main->post_password !== '') {
                        $id = (int) $main->ID;
                        $password = static fn ($required, $p) => ($p instanceof \WP_Post && (int) $p->ID === $id) ? false : $required;
                        add_filter('post_password_required', $password, PHP_INT_MAX, 2);
                    }
                }
            }

            $html = '';
            foreach ($blocks as $block) {
                // do_blocks() renders each top-level block with render_block() (wp-includes/blocks.php:2596).
                $html .= render_block($block);
            }
            return $html;
        } finally {
            remove_filter('render_block', $filter, PHP_INT_MAX);
            if ($password !== null) {
                remove_filter('post_password_required', $password, PHP_INT_MAX);
            }
            $wp_query = $savedQuery;
            $wp_the_query = $savedTheQuery;
            $post = $savedPost;
            if ($savedPost instanceof \WP_Post) {
                setup_postdata($savedPost);
            } else {
                wp_reset_postdata();
            }
        }
    }

    /** The main query and $post for a template's context (04 §8). */
    private function setUpTemplateQuery(DocumentRef $doc): void
    {
        global $post, $wp_query, $wp_the_query;

        $slug = (string) ($doc->slug ?? (str_contains($doc->id, '//') ? explode('//', $doc->id, 2)[1] : $doc->id));
        $ctx = $doc->kind === DocumentRef::KIND_TEMPLATE ? self::templateContext($slug) : ['empty'];
        $args = null;
        if ($ctx[0] === 'front') {
            $front = (int) get_option('page_on_front');
            $args = get_option('show_on_front') === 'page' && $front > 0
                ? ['page_id' => $front]
                : ['post_type' => 'post', 'post_status' => 'publish'];
        } elseif ($ctx[0] === 'newest') {
            $newest = get_posts(['post_type' => $ctx[1], 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'date', 'order' => 'DESC', 'suppress_filters' => false]);
            $args = $newest ? ['p' => (int) $newest[0]->ID, 'post_type' => $ctx[1]] : null;
        } else {
            $args = self::archiveArgs($ctx);
        }
        $query = $args === null ? new \WP_Query() : new \WP_Query($args);
        $wp_query = $query;
        $wp_the_query = $query;
        $post = ($ctx[0] === 'newest' || ($ctx[0] === 'front' && isset($args['page_id']))) && $query->posts ? $query->posts[0] : null;
        if ($post instanceof \WP_Post) {
            setup_postdata($post);
        }
    }

    /**
     * WP_Query args for a representative archive (04 §8, EVAL-F1): the named term or a term with posts (one with a
     * description first), the author of the newest post, the year of the newest post, a post type archive, a search
     * for a word of the newest post's title. Null when the site has nothing to show (an empty query).
     *
     * @param array{0:string,1?:string,2?:string} $ctx
     * @return array<string,mixed>|null
     */
    private static function archiveArgs(array $ctx): ?array
    {
        $newest = static function (string $type = 'post'): ?\WP_Post {
            $p = get_posts(['post_type' => $type, 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'date', 'order' => 'DESC']);
            return $p ? $p[0] : null;
        };
        switch ($ctx[0]) {
            case 'term':
                $taxonomy = (string) ($ctx[1] ?? 'category');
                if (!taxonomy_exists($taxonomy)) {
                    return null;
                }
                $term = isset($ctx[2]) ? get_term_by('slug', (string) $ctx[2], $taxonomy) : null;
                if (!$term instanceof \WP_Term) {
                    // A term with posts, one with a description first (so term-description has something to show).
                    $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => true, 'number' => 20, 'orderby' => 'count', 'order' => 'DESC']);
                    $terms = is_array($terms) ? array_values(array_filter($terms, static fn ($t): bool => $t instanceof \WP_Term)) : [];
                    $described = array_values(array_filter($terms, static fn (\WP_Term $t): bool => trim((string) $t->description) !== ''));
                    $term = $described[0] ?? $terms[0] ?? null;
                }
                if (!$term instanceof \WP_Term) {
                    return null;
                }
                // The query vars core's rewrite rules give (is_category / is_tag / is_tax and the queried term).
                return match ($taxonomy) {
                    'category' => ['cat' => (int) $term->term_id],
                    'post_tag' => ['tag_id' => (int) $term->term_id],
                    default => ['taxonomy' => $taxonomy, 'term' => $term->slug],
                };
            case 'author':
                $p = $newest();
                return $p !== null ? ['author' => (int) $p->post_author] : null;
            case 'date':
                $p = $newest();
                return $p !== null ? ['year' => (int) mysql2date('Y', $p->post_date)] : null;
            case 'post_type_archive':
                $type = (string) ($ctx[1] ?? '');
                return post_type_exists($type) ? ['post_type' => $type] : null;
            case 'search':
                $p = $newest();
                $word = $p !== null ? (string) (preg_split('/\s+/', trim(wp_strip_all_tags($p->post_title)))[0] ?? '') : '';
                return ['s' => $word !== '' ? $word : 'a'];
        }
        return null;
    }

    private static function registryCheck(): \Closure
    {
        return static function (string $name): bool {
            if (!class_exists('\WP_Block_Type_Registry')) {
                return true;
            }
            return \WP_Block_Type_Registry::get_instance()->is_registered($name);
        };
    }
}
