<?php
/**
 * Which page builder a site's published pages are made with, read from the site itself (the "Built with" of a template: never typed).
 *
 * Gutenberg is core WordPress and Elementor/Divi sites keep it installed too, so "is the builder installed" cannot tell them apart. What
 * does is what the PUBLIC PAGES are built with: Elementor and Divi mark a page with their own meta, and a page with block markup and no
 * such mark is a Gutenberg page. One builder with pages is the answer; none or several is reported as such, never guessed.
 */

namespace WPOS\Templates\Builders;

if (!defined('ABSPATH')) {
    exit;
}

final class Detector {

    /** What a page's own marks say. The one place that decides it, so the site-wide count and the page answer cannot disagree. */
    private const TYPES = ['page', 'post'];

    /** @return array{builder: ?string, ambiguous: bool, none: bool, counts: array<string,int>, found: string[]} */
    public static function detect(): array {
        $counts = self::counts();
        $found  = array_keys(array_filter($counts));
        return [
            'builder'   => count($found) === 1 ? $found[0] : null,
            'ambiguous' => count($found) > 1,
            'none'      => count($found) === 0,
            'counts'    => $counts,
            'found'     => $found,
        ];
    }

    /**
     * The builder of ONE page: what a person typed in "Website URL" names (or the front page when they typed only the address of the
     * site). A site that mixes builders is not a problem here: a Gutenberg page is Gutenberg whatever else the site uses, and the other
     * way round. Only the builder is decided by the page; what a template contains is still every page of that builder.
     *
     * Answers {mode: 'page', builder, found, ambiguous: false, none, reason, page: {id, title, type}|null}. `reason` is null when a
     * builder was found, otherwise one of: bad_url, other_site, no_front_page (the site shows its latest posts: the caller falls back to
     * the site-wide answer), not_a_page, not_public, unsupported_builder, no_builder.
     *
     * @return array<string,mixed>
     */
    public static function detectPage(string $url): array {
        $resolved = self::resolvePage($url);
        if (isset($resolved['reason'])) {
            return self::pageAnswer(null, $resolved['reason'], null);
        }
        $post = get_post((int) $resolved['id']);
        if (!$post) {
            return self::pageAnswer(null, 'not_a_page', null);
        }
        $id    = (int) $post->ID;
        $facts = [
            'type'      => (string) $post->post_type,
            'status'    => (string) $post->post_status,
            'password'  => (string) $post->post_password,
            'elementor' => get_post_meta($id, '_elementor_edit_mode', true) === 'builder',
            'divi'      => get_post_meta($id, '_et_pb_use_builder', true) === 'on',
            'bricks'    => (bool) get_post_meta($id, '_bricks_page_content_2', true),
            'blocks'    => has_blocks((string) $post->post_content),
        ];
        $verdict = self::classify($facts);
        $page    = ['id' => $id, 'title' => get_the_title($post), 'type' => (string) $post->post_type];
        return self::pageAnswer($verdict['builder'], $verdict['reason'], $page);
    }

    /**
     * The builder a page's facts point to. Pure (no WordPress): the rules are tested on their own.
     *
     * @param array{type?:string,status?:string,password?:string,elementor?:bool,divi?:bool,bricks?:bool,blocks?:bool} $f
     * @return array{builder: ?string, reason: ?string}
     */
    public static function classify(array $f): array {
        if (!in_array((string) ($f['type'] ?? ''), self::TYPES, true)) {
            return ['builder' => null, 'reason' => 'not_a_page'];
        }
        if ((string) ($f['status'] ?? '') !== 'publish' || (string) ($f['password'] ?? '') !== '') {
            return ['builder' => null, 'reason' => 'not_public'];
        }
        if (!empty($f['elementor'])) {
            return ['builder' => 'elementor', 'reason' => null];
        }
        if (!empty($f['divi'])) {
            return ['builder' => 'divi', 'reason' => null];
        }
        if (!empty($f['bricks'])) {
            return ['builder' => null, 'reason' => 'unsupported_builder'];
        }
        if (!empty($f['blocks'])) {
            return ['builder' => 'gutenberg', 'reason' => null];
        }
        return ['builder' => null, 'reason' => 'no_builder'];
    }

    /** @return array<string,mixed> */
    private static function pageAnswer(?string $builder, ?string $reason, ?array $page): array {
        return [
            'mode'      => 'page',
            'builder'   => $builder,
            'found'     => $builder === null ? [] : [$builder],
            'ambiguous' => false,
            'none'      => $builder === null,
            'reason'    => $builder === null ? ($reason ?? 'no_builder') : null,
            'page'      => $page,
        ];
    }

    /**
     * Which post an address names: only an address on THIS site, as a full address, one without a scheme ("site.com/about") or a path
     * ("/about/"). The site's own address (nothing after the host) is the front page, when the site has a static one.
     *
     * @return array{id?: int, reason?: string}
     */
    private static function resolvePage(string $typed): array {
        $typed = trim($typed);
        if ($typed === '' || strlen($typed) > 2048 || preg_match('/[\x00-\x20]/', $typed)) {
            return ['reason' => 'bad_url'];
        }
        $home = wp_parse_url(home_url('/'));
        if (!is_array($home) || empty($home['host'])) {
            return ['reason' => 'bad_url'];
        }
        if ($typed[0] === '/' && substr($typed, 0, 2) !== '//') {
            $typed = ($home['scheme'] ?? 'https') . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '') . $typed;
        } elseif (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $typed)) {
            $typed = 'https://' . ltrim($typed, '/');
        }
        $u = wp_parse_url($typed);
        if (!is_array($u) || empty($u['host']) || !in_array(strtolower((string) ($u['scheme'] ?? '')), ['http', 'https'], true)) {
            return ['reason' => 'bad_url'];
        }
        $bare = static function (string $h): string {
            $h = strtolower($h);
            return strpos($h, 'www.') === 0 ? substr($h, 4) : $h;
        };
        // This site, under any name it answers to: its home address, its site address, and the host this very request came in on
        // (a local site reached as localhost while it calls itself 192.168.x.x). The address is only resolved to a post here, never fetched.
        $hosts = [$bare((string) $home['host']), $bare((string) wp_parse_url(site_url('/'), PHP_URL_HOST))];
        if (!empty($_SERVER['HTTP_HOST'])) {
            $hosts[] = $bare((string) wp_parse_url('//' . (string) $_SERVER['HTTP_HOST'], PHP_URL_HOST));
        }
        if (!in_array($bare((string) $u['host']), array_filter($hosts), true)) {
            return ['reason' => 'other_site'];
        }
        $path  = (string) ($u['path'] ?? '/');
        $query = isset($u['query']) ? '?' . $u['query'] : '';
        $root  = (string) ($home['path'] ?? '/');
        if (rtrim($path, '/') === rtrim($root, '/') && $query === '') {
            if (get_option('show_on_front') === 'page' && (int) get_option('page_on_front') > 0) {
                return ['id' => (int) get_option('page_on_front')];
            }
            return ['reason' => 'no_front_page'];
        }
        $full = ($home['scheme'] ?? 'https') . '://' . $home['host'] . (isset($home['port']) ? ':' . $home['port'] : '') . $path . $query;
        $id   = (int) url_to_postid($full);
        return $id > 0 ? ['id' => $id] : ['reason' => 'not_a_page'];
    }

    /** @return array<string,int> published, public pages per builder */
    private static function counts(): array {        global $wpdb;
        $base = "FROM {$wpdb->posts} p WHERE p.post_type = 'page' AND p.post_status = 'publish' AND p.post_password = ''";
        // Every value goes through one prepare() per query, so the SQL holds
        // no pre-built fragments (Plugin Check reads those as unescaped).
        $meta = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = %s)";
        $bricks = "EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s)";
        $blocks = '%' . $wpdb->esc_like('<!-- wp:') . '%';
        return [
            'elementor' => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$base} AND {$meta}", '_elementor_edit_mode', 'builder')),
            'divi'      => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) {$base} AND {$meta}", '_et_pb_use_builder', 'on')),
            'gutenberg' => (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) {$base} AND p.post_content LIKE %s AND NOT {$meta} AND NOT {$meta} AND NOT {$bricks}",
                $blocks, '_elementor_edit_mode', 'builder', '_et_pb_use_builder', 'on', '_bricks_page_content_2'
            )),
        ];
    }
}
