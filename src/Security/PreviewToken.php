<?php
/**
 * Preview tokens — let an agent SEE a post that is not published yet.
 *
 * ─── Why this exists ──────────────────────────────────────────────────────
 *
 * The WPOS verifier drives a browser as an anonymous visitor, by construction:
 * it holds no write tool, and its browser must carry no wp-admin cookie, or the
 * page it "checks" is the logged-in view rather than what a visitor sees.
 *
 * That made unpublished work invisible to it. Measured on a real build: the
 * builder published a six-section landing page to a public, indexable URL
 * BEFORE anything could check it — because publishing was the only way to make
 * it checkable. It then said plainly that it could not verify what it had
 * shipped. That is correct behaviour under a broken constraint, and this class
 * is the constraint being fixed.
 *
 * ─── THIS IS NOT AN AUTOLOGIN ─────────────────────────────────────────────
 *
 * There is a sibling mechanism — `?wpos_login=` in the sandbox mu-plugin — that
 * calls wp_set_auth_cookie() for the admin. DO NOT COPY IT HERE, and do not
 * "simplify" this class into it.
 *
 * A valid preview token grants exactly one thing: rendering ONE post, as a
 * logged-out visitor, for fifteen minutes. It sets no cookie, elevates no user
 * and grants no capability. Handing a login to a role that is read-only by
 * construction gives it a way to publish, which destroys the single property
 * the WPOS role system exists to guarantee.
 *
 * ─── The token ────────────────────────────────────────────────────────────
 *
 *   ?wpos_preview=<base64url(JSON)>.<base64url(HMAC-SHA256)>
 *
 * JWT-shaped and deliberately NOT a JWT: there is no `alg` header, so there is
 * no algorithm field for this verifier to be talked out of and no `none` to
 * negotiate. Verified with hash_hmac + hash_equals; no library.
 *
 * The HMAC secret is this site's own MCP API key, which the backend already
 * holds — nothing new is distributed, and a token minted for another site
 * cannot verify here even before its siteId claim is read.
 *
 * Minted by src/services/previewTokenService.js in the backend. Contract:
 * docs/specs/preview-token-plugin-contract.md.
 *
 * ─── v2: links this plugin mints itself (PG-096) ──────────────────────────
 *
 * POST /wpcursor-ewb/v2/posts/{id}/preview-link (agent-key authenticated,
 * edit_post on that post) mints a v2 token with mint(). A v2 token is stricter
 * than a v1 one:
 *
 *   - lives at most MAX_TTL (10 minutes), checked against its own iat;
 *   - is SINGLE-USE: its random jti is recorded in a transient when minted and
 *     deleted the first time a page load presents it, so a URL that leaks into
 *     a log, a screenshot or a referrer is dead once the agent has opened it;
 *   - is bound to a post AND a revision (`rev`: the post's own id for its
 *     current content, or one of its revisions), and the record of the jti
 *     must name that same post and revision.
 *
 * Every request carrying the parameter, valid or not, gets no-store and
 * noindex headers, no admin bar and no page caching, so a preview can never be
 * cached for the next visitor and the response does not reveal whether the
 * token was good.
 *
 * ─── v3: a path and a drafts overlay (Gutenberg engine, GB-PREVIEW) ───────
 *
 * gb_preview must show templates, template parts, the staged kit and the home
 * page as they will look after publishing, none of which is one viewable post.
 * mintPath() mints a v3 token: claims {v: 3, iss: wpos-preview, scope,
 * path, overlay, iat, exp, jti} (04 §6). It is as strict as v2 (same issuer and
 * scope, MAX_TTL, single use through the same jti record) and bound to:
 *
 *   - `path`: the request target it is valid for, the path plus the routing
 *     query without the token (pathTarget()), compared with REQUEST_URI;
 *   - `overlay`: the id of a transient living as long as the token, holding
 *     WHICH drafts the request may show (autosave ids per post, override draft
 *     ids per template slug, the staged kit's hash). The record of the jti names
 *     the same target and overlay, so neither can be swapped.
 *
 * A v3 token is verified once, when register() runs at plugin load, so the
 * overlay is in place before any template or global style is resolved. It is
 * spent there (a HEAD is answered without spending it). The overlay is applied
 * by the engine that minted it (OVERLAY_ENGINES: 'gb' → GutenbergEngine\Preview
 * ::applyOverlay); this class only proves the token, opens the main query to
 * the overlay's one unpublished post (allow_post, as narrowly as v2 does) and
 * keeps the no-store / noindex / no-redirect rules. A v3 token never verifies
 * through claims() (which is post-bound v1/v2) and a v1/v2 token never through
 * pathClaims().
 *
 * ─── gb-runtime (reserved for GB-RUNTIME, decision D2) ────────────────────
 *
 * The Gutenberg engine's editor runtime page is gated by a separate issuer,
 * RUNTIME_ISSUER, in its own parameter, scope and jti records: mintRuntime() /
 * runtimeClaims() / consumeRuntime(). It renders no site content and grants no
 * capability either; a runtime token is refused as a preview token and a
 * preview token as a runtime token (different issuer and scope).
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;

class PreviewToken
{
    /** Query parameter carrying the token. */
    const PARAM = 'wpos_preview';

    /** Contract: contracts/capabilities.js PREVIEW_TOKEN_VERSION. */
    const VERSION = 1;

    /** Contract: PREVIEW_ISSUER. Rejecting anything else is what stops an
     *  autologin token being presented in this slot. */
    const ISSUER = 'wpos-preview';

    /** Contract: the only PREVIEW_SCOPES value. */
    const SCOPE = 'read_rendered';

    /** Clock skew allowed against the minting backend, in seconds. */
    const SKEW = 60;

    /** v2: minted by this plugin, single-use, bound to post + revision. */
    const VERSION_SINGLE_USE = 2;

    /** v2 lifetime ceiling in seconds; a longer request is clamped to it. */
    const MAX_TTL = 600;

    /** Shortest v2 lifetime, so a typo'd ttl cannot mint a link dead on arrival. */
    const MIN_TTL = 30;

    /** Transient prefix recording each unused v2 token id (jti). */
    const JTI_PREFIX = 'wpos_preview_jti_';

    /** Elementor caches built from a post's data: hidden and held during a revision preview. */
    const HELD_META_KEYS = ['_elementor_element_cache', '_elementor_css'];

    /** Statuses a preview link may be minted for. */
    const PREVIEWABLE_STATUSES = ['publish', 'draft', 'pending', 'future', 'private'];

    /** Post id this request proved a token for, or 0. Set once per request. */
    private static $authorized = 0;

    /** Revision whose content this request renders in place of the post's, or 0. */
    private static $revisionId = 0;

    /**
     * Elementor meta the revision render tried to store on the live post,
     * kept for this request only (never written), keyed by meta key.
     *
     * @var array<string, mixed>
     */
    private static $heldMeta = [];

    /** True while Elementor enqueues the authorised post's own CSS file. */
    private static $inlinePostCss = false;

    /** True while a parse must see the live post's data, not the revision's. */
    private static $readLive = false;

    /** v3: minted by this plugin, single-use, bound to a request target and a drafts overlay (GB-PREVIEW). */
    const VERSION_PATH = 3;

    /** Transient prefix holding a v3 token's overlay record. */
    const OVERLAY_PREFIX = 'wpos_preview_ov_';

    /** Engines whose overlays a v3 token may carry: engine => [class, static method] applying it. */
    const OVERLAY_ENGINES = [
        'gb' => ['WPOS\\GutenbergEngine\\Preview', 'applyOverlay'],
    ];

    /** gb-runtime (decision D2): the editor runtime page's own issuer, parameter, scope and records. */
    const RUNTIME_ISSUER = 'gb-runtime';
    const RUNTIME_PARAM = 'wpos_gb_runtime';
    const RUNTIME_SCOPE = 'editor_runtime';
    const RUNTIME_VERSION = 1;
    const RUNTIME_MAX_TTL = 300;
    const RUNTIME_JTI_PREFIX = 'wpos_gbrt_jti_';

    /** v3 claims this request proved, or null. Set once per request. */
    private static $pathClaims = null;

    /** The overlay record of the proven v3 token: {engine, data}. */
    private static $pathOverlay = null;

    /** Cache-validity root and file prefix for a revision's atomic (V4) styles. */
    const ATOMIC_PREVIEW_ROOT = 'wpos-revision-preview';

    /** Elementor's styles-manager property holding the registered entries. */
    const ATOMIC_REGISTRY_PROPERTY = 'registered_styles_by_key';

    /**
     * Wire up. Called from Core\Plugin during boot.
     *
     * `pre_get_posts` is the hook, not `template_redirect`: by the time the
     * template is chosen the query has already excluded the draft and WordPress
     * has already decided this is a 404. `init` is too early — the requested
     * post is not known yet.
     */
    public static function register(): void
    {
        if (empty($_GET[self::PARAM])) {
            return;                       // no token, no cost on any normal request
        }
        add_action('pre_get_posts', [self::class, 'allowDraftForToken']);
        add_filter('wp_robots', [self::class, 'noindex']);

        /* Applied to EVERY request carrying the parameter, valid token or not:
           `wp_headers` and the admin-bar decision both run before the main query
           knows whether the token is good, and doing it uniformly is also what
           keeps a bad token indistinguishable from a good one. A preview must
           never be stored by a page cache or CDN and served to the next visitor. */
        add_filter('wp_headers', [self::class, 'noStoreHeaders']);
        add_filter('show_admin_bar', '__return_false', 1000);
        add_filter('redirect_canonical', [self::class, 'keepPreviewUrl'], 10, 1);
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }

        // v3 (path + overlay): proven now, before any template or global style resolves.
        self::authorizePath();
    }

    /**
     * @param array<string,string> $headers
     * @return array<string,string>
     */
    public static function noStoreHeaders($headers): array
    {
        $headers = is_array($headers) ? $headers : [];
        // The URL carries the token: never send it on to third-party assets or links.
        $headers['Referrer-Policy'] = 'no-referrer';
        $headers['Cache-Control'] = 'no-store, no-cache, must-revalidate, max-age=0, private';
        $headers['Pragma']        = 'no-cache';
        $headers['Expires']       = 'Wed, 11 Jan 1984 05:00:00 GMT';
        $headers['X-Robots-Tag']  = 'noindex, nofollow';
        return $headers;
    }

    /**
     * Never canonical-redirect an authorized preview: the redirect would drop
     * or re-present a single-use token that has already been spent.
     *
     * @param string|false $redirectUrl
     * @return string|false
     */
    public static function keepPreviewUrl($redirectUrl)
    {
        return self::$authorized > 0 || self::$pathClaims !== null ? false : $redirectUrl;
    }

    /**
     * Let the main query return the ONE post this token names, whatever its
     * status.
     *
     * @param \WP_Query $query
     */
    public static function allowDraftForToken($query): void
    {
        if (!$query instanceof \WP_Query || !$query->is_main_query() || is_admin()) {
            return;
        }

        $postId = self::requestedPostId($query);
        if ($postId <= 0) {
            return;
        }

        $claims = self::claims((string) wp_unslash($_GET[self::PARAM]), $postId);
        if ($claims === null) {
            /* Behave EXACTLY as if the parameter were absent. No notice, no
               different status, no different body — a probe must not be able to
               tell a bad signature from an expired token from a wrong post. */
            return;
        }

        if ($claims['v'] === self::VERSION_SINGLE_USE) {
            $rev = (int) $claims['rev'];
            if ($rev !== $postId && !self::isRevisionOf($rev, $postId)) {
                return;
            }
            /* Spend it before anything renders. A second load — or a race with
               one — finds no record and is treated as if it had no token.
               A HEAD (link unfurlers, uptime probes) sends no body, so it is
               answered without spending the token. */
            if (self::isHeadRequest()) {
                if (!self::isRecorded($claims)) {
                    return;
                }
            } elseif (!self::consume($claims)) {
                return;
            }
            if ($rev !== $postId) {
                self::$revisionId = $rev;
                add_filter('the_posts', [self::class, 'swapInRevision'], 10, 2);
                add_filter('get_post_metadata', [self::class, 'revisionMeta'], 10, 4);
                /* Rendering the revision must not leave anything on the live
                   post: Elementor would store the revision's elements in the
                   element cache and rebuild the post CSS from it, and visitors
                   would get them. Those writes are held for this request only,
                   and the post's CSS is printed inline, never written to its file. */
                add_filter('update_post_metadata', [self::class, 'holdLiveMetaWrite'], 10, 4);
                add_filter('add_post_metadata', [self::class, 'holdLiveMetaWrite'], 10, 4);
                add_filter('delete_post_metadata', [self::class, 'holdLiveMetaWrite'], 10, 4);
                add_action('elementor/css-file/before_enqueue', [self::class, 'watchCssEnqueue']);
                add_action('elementor/css-file/post/enqueue', [self::class, 'endCssEnqueue']);
                add_filter('pre_option_elementor_css_print_method', [self::class, 'inlinePostCss']);
                /* Elementor V4 atomic styles are written to their own files
                   (local-<post>-frontend-<bp>.css) and cache-validity option,
                   not post meta. Keep the live post's entry on the live data and
                   render the revision's styles under a revision-scoped path. */
                self::guardAtomicStyles();
            }
        }

        self::$authorized = $postId;

        /* Narrow, not broad: this names the single post and adds only the
           statuses a preview needs. It does not open the query to every draft
           on the site. */
        $query->set('post_status', ['publish', 'draft', 'pending', 'future', 'private']);
        $query->set('p', $postId);
    }

    /** A previewed draft must never be indexable, however short-lived the URL. */
    public static function noindex($robots)
    {
        if (self::$authorized > 0 || self::$pathClaims !== null) {
            $robots['noindex']  = true;
            $robots['nofollow'] = true;
        }
        return $robots;
    }

    /**
     * Which post is this request actually asking for?
     *
     * Resolved from the QUERY, never from the token — the token says which post
     * it is good for, and comparing that against a value taken from the same
     * token would compare it with itself.
     */
    private static function requestedPostId($query): int
    {
        $p = (int) $query->get('p');
        if ($p > 0) {
            return $p;
        }
        $pageId = (int) $query->get('page_id');
        if ($pageId > 0) {
            return $pageId;
        }

        /* Pretty permalinks: resolve the requested path to a post of any status,
           which is the whole reason a draft 404s without this. */
        $name = $query->get('name') ?: $query->get('pagename');
        if (!$name) {
            return 0;
        }
        $post = get_page_by_path(
            (string) $name,
            OBJECT,
            array_values(get_post_types(['public' => true]))
        );

        return $post ? (int) $post->ID : 0;
    }

    /**
     * Verify a token for a specific post, without spending it.
     */
    public static function verify(string $token, int $postId, ?int $now = null): bool
    {
        return self::claims($token, $postId, $now) !== null;
    }

    /**
     * The verified claims of a token for a specific post, or null.
     *
     * ORDER MATTERS. The payload is attacker-shaped until the signature
     * verifies, so nothing is parsed before it.
     *
     * @return array<string,mixed>|null
     */
    public static function claims(string $token, int $postId, ?int $now = null): ?array
    {
        /* $now is for tests ONLY. Production always passes null and reads the
           clock here — an injectable time that a caller could set is a way to
           revive an expired token, so no request path may supply it. */
        $now = $now ?? time();

        $secret = Security::getMcpApiKey();
        if ($secret === '' || $postId <= 0) {
            return null;
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        list($body, $sig) = $parts;

        // 1. Signature FIRST.
        $expected = self::b64urlEncode(hash_hmac('sha256', $body, $secret, true));
        if (!hash_equals($expected, $sig)) {
            return null;
        }

        // 2. Only now is the payload safe to read.
        $json = self::b64urlDecode($body);
        if ($json === false) {
            return null;
        }
        $claims = json_decode($json, true);
        if (!is_array($claims)) {
            return null;
        }

        // 3. Shape. The issuer check is what refuses an autologin token here.
        $version = $claims['v'] ?? null;
        if ($version !== self::VERSION && $version !== self::VERSION_SINGLE_USE) {
            return null;
        }
        if (($claims['iss'] ?? '') !== self::ISSUER) {
            return null;
        }
        if (($claims['scope'] ?? '') !== self::SCOPE) {
            return null;
        }

        // 4. Lifetime.
        $exp = isset($claims['exp']) ? (int) $claims['exp'] : 0;
        if ($exp <= 0 || $now > $exp + self::SKEW) {
            return null;
        }

        /* 5. Bound to THIS post. Without this a valid token for post 12 renders
              post 99 — the whole-site grant the backend refuses to mint,
              arriving through the back door. */
        if ((int) ($claims['postId'] ?? 0) !== $postId) {
            return null;
        }

        // 6. v2 only: short-lived by construction, revision-bound, and issued here.
        if ($version === self::VERSION_SINGLE_USE && !self::v2Valid($claims, $postId, $now)) {
            return null;
        }

        return $claims;
    }

    /** @param array<string,mixed> $claims */
    private static function v2Valid(array $claims, int $postId, int $now): bool
    {
        $iat = $claims['iat'] ?? null;
        $rev = $claims['rev'] ?? null;
        $jti = $claims['jti'] ?? null;
        if (!is_int($iat) || !is_int($rev) || !is_string($jti)) {
            return false;
        }
        $exp = (int) $claims['exp'];
        if ($exp <= $iat || $exp - $iat > self::MAX_TTL || $iat > $now + self::SKEW) {
            return false;
        }
        if ($rev <= 0 || !preg_match('/^[a-f0-9]{32}$/', $jti)) {
            return false;
        }
        /* Minted by THIS site and not yet used: the record names the same post
           and revision, so a token cannot be pointed at anything else. */
        return get_transient(self::JTI_PREFIX . $jti) === self::jtiRecord($postId, $rev);
    }

    /**
     * Spend a verified v2 token. True only for the request that removed the
     * record; any later presentation of the same token finds nothing.
     *
     * @param array<string,mixed> $claims
     */
    public static function consume(array $claims): bool
    {
        $jti = (string) ($claims['jti'] ?? '');
        if ($jti === '') {
            return false;
        }
        return (bool) delete_transient(self::JTI_PREFIX . $jti);
    }

    /** Is the token's single-use record still there (not yet spent)? */
    private static function isRecorded(array $claims): bool
    {
        $jti = (string) ($claims['jti'] ?? '');
        return $jti !== '' && get_transient(self::JTI_PREFIX . $jti) !== false;
    }

    private static function jtiRecord(int $postId, int $rev): string
    {
        return $postId . ':' . $rev;
    }

    /**
     * Mint a single-use preview link for one post (PG-096).
     *
     * @param int|string $revision 0 / '' for the post's current content,
     *                             'latest' for its newest revision, or a revision id.
     * @return array<string,mixed>|\WP_Error
     */
    public static function mint(int $postId, $revision = 0, ?int $ttl = null, ?int $now = null)
    {
        $secret = Security::getMcpApiKey();
        if ($secret === '') {
            return new \WP_Error(
                'preview_unavailable',
                'This site has no MCP API key, so a preview link cannot be signed.',
                ['status' => 409]
            );
        }

        $post = $postId > 0 ? get_post($postId) : null;
        if (!$post || $post->post_type === 'revision') {
            return new \WP_Error('post_not_found', 'Post not found.', ['status' => 404]);
        }
        if ($post->post_type === 'attachment' || !is_post_type_viewable($post->post_type)) {
            return new \WP_Error(
                'preview_not_viewable',
                "Posts of type '{$post->post_type}' have no front-end page to preview.",
                ['status' => 400]
            );
        }
        if (!in_array($post->post_status, self::PREVIEWABLE_STATUSES, true)) {
            return new \WP_Error(
                'preview_bad_status',
                "A post with status '{$post->post_status}' cannot be previewed.",
                ['status' => 400]
            );
        }

        $rev = self::resolveRevision($postId, $revision);
        if (is_wp_error($rev)) {
            return $rev;
        }

        $now  = $now ?? time();
        $life = $ttl === null ? self::MAX_TTL : max(self::MIN_TTL, min($ttl, self::MAX_TTL));
        $jti  = bin2hex(random_bytes(16));

        $claims = [
            'v'      => self::VERSION_SINGLE_USE,
            'postId' => $postId,
            'rev'    => $rev,
            'scope'  => self::SCOPE,
            'iat'    => $now,
            'exp'    => $now + $life,
            'jti'    => $jti,
            'iss'    => self::ISSUER,
        ];
        set_transient(self::JTI_PREFIX . $jti, self::jtiRecord($postId, $rev), $life + self::SKEW);

        $body  = self::b64urlEncode((string) wp_json_encode($claims));
        $token = $body . '.' . self::b64urlEncode(hash_hmac('sha256', $body, $secret, true));

        return [
            'url'         => self::previewUrl($post, $token),
            'post_id'     => $postId,
            'post_type'   => $post->post_type,
            'status'      => $post->post_status,
            'revision_id' => $rev === $postId ? null : $rev,
            'expires_at'  => gmdate('c', $now + $life),
            'expires_in'  => $life,
            'single_use'  => true,
        ];
    }

    /**
     * @param int|string $revision
     * @return int|\WP_Error the post id itself for current content, else a revision id
     */
    private static function resolveRevision(int $postId, $revision)
    {
        if ($revision === 0 || $revision === '' || $revision === null || $revision === '0') {
            return $postId;
        }
        if ($revision === 'latest') {
            $revisions = wp_get_post_revisions($postId, ['numberposts' => 1, 'orderby' => 'date ID', 'order' => 'DESC']);
            $latest = $revisions ? reset($revisions) : null;
            /* No revisions yet: the post row IS its latest content. */
            return $latest ? (int) $latest->ID : $postId;
        }
        $revId = is_numeric($revision) ? (int) $revision : 0;
        if ($revId === $postId) {
            return $postId;
        }
        if ($revId <= 0 || !self::isRevisionOf($revId, $postId)) {
            return new \WP_Error(
                'preview_bad_revision',
                'revision_id must be a revision of this post, "latest", or 0 for the current content.',
                ['status' => 400]
            );
        }
        return $revId;
    }

    private static function isRevisionOf(int $revId, int $postId): bool
    {
        return $revId > 0 && (int) wp_is_post_revision($revId) === $postId;
    }

    /**
     * A query-string URL WordPress resolves for any status — a draft often has
     * no slug yet, so its pretty permalink would not route.
     *
     * @param \WP_Post $post
     */
    private static function previewUrl($post, string $token): string
    {
        if ($post->post_type === 'page') {
            $args = ['page_id' => (int) $post->ID];
        } elseif ($post->post_type === 'post') {
            $args = ['p' => (int) $post->ID];
        } else {
            $args = ['p' => (int) $post->ID, 'post_type' => $post->post_type];
        }
        $args[self::PARAM] = $token;
        return add_query_arg($args, home_url('/'));
    }

    /**
     * Render the bound revision's title, content and excerpt in place of the
     * post's own, for the main query only.
     *
     * @param array $posts
     * @param \WP_Query $query
     * @return array
     */
    public static function swapInRevision($posts, $query)
    {
        if (self::$revisionId <= 0 || !$query instanceof \WP_Query || !$query->is_main_query() || !is_array($posts)) {
            return $posts;
        }
        $rev = get_post(self::$revisionId);
        if (!$rev) {
            return $posts;
        }
        foreach ($posts as $i => $post) {
            if ($post instanceof \WP_Post && (int) $post->ID === self::$authorized) {
                $copy = clone $post;
                $copy->post_title   = $rev->post_title;
                $copy->post_content = $rev->post_content;
                $copy->post_excerpt = $rev->post_excerpt;
                $posts[$i] = $copy;
            }
        }
        return $posts;
    }

    /**
     * Builder data stored on the revision (Elementor copies its meta to every
     * revision) is read in place of the post's. The caches Elementor builds
     * from a post's data (element cache, post CSS meta) are hidden so they
     * cannot stand in for the revision; what this render builds is held for the
     * request (holdLiveMetaWrite) and the post CSS is printed inline.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function revisionMeta($value, $objectId, $metaKey, $single)
    {
        if (self::$revisionId <= 0 || self::$readLive || (int) $objectId !== self::$authorized || !is_string($metaKey) || $metaKey === '') {
            return $value;
        }
        if (in_array($metaKey, self::HELD_META_KEYS, true)) {
            // Never the live post's copy (built from its current data): what this
            // render produced, or nothing so Elementor builds it from the revision.
            if (array_key_exists($metaKey, self::$heldMeta)) {
                return [self::$heldMeta[$metaKey]];
            }
            return $single ? [''] : [];
        }
        $keys = apply_filters('wpos_preview_revision_meta_keys', [
            '_elementor_data', '_elementor_page_settings', '_elementor_edit_mode',
            '_elementor_template_type', '_elementor_version',
        ]);
        if (!is_array($keys) || !in_array($metaKey, $keys, true)) {
            return $value;
        }
        if (!metadata_exists('post', self::$revisionId, $metaKey)) {
            return $value;
        }
        return get_post_meta(self::$revisionId, $metaKey, false);
    }

    /**
     * During a revision preview, an Elementor meta write on the authorised
     * post is held for the request instead of stored (update/add/delete).
     *
     * @param mixed $check
     * @param mixed $value  meta value (update/add) or the value to delete
     * @return mixed
     */
    public static function holdLiveMetaWrite($check, $objectId, $metaKey, $value = null)
    {
        if (self::$revisionId <= 0 || (int) $objectId !== self::$authorized || !is_string($metaKey)) {
            return $check;
        }
        $prefixes = apply_filters('wpos_preview_revision_held_meta_prefixes', ['_elementor_']);
        foreach ((array) $prefixes as $prefix) {
            if (is_string($prefix) && $prefix !== '' && strncmp($metaKey, $prefix, strlen($prefix)) === 0) {
                if (current_filter() === 'delete_post_metadata') {
                    unset(self::$heldMeta[$metaKey]);
                } else {
                    self::$heldMeta[$metaKey] = $value;
                }
                return true;
            }
        }
        return $check;
    }

    /**
     * Note when Elementor starts enqueueing the authorised post's own CSS
     * file, so its print method is "internal" for that file only.
     *
     * @param object $cssFile
     */
    public static function watchCssEnqueue($cssFile): void
    {
        self::$inlinePostCss = self::$revisionId > 0
            && is_object($cssFile)
            && method_exists($cssFile, 'get_post_id')
            && (int) $cssFile->get_post_id() === self::$authorized;
    }

    /**
     * pre_option_elementor_css_print_method: "internal" while the authorised
     * post's CSS is built from the revision, so Elementor prints it inline and
     * never writes the post's CSS file. Every other file keeps the site setting.
     *
     * @param mixed $pre
     * @return mixed
     */
    public static function inlinePostCss($pre)
    {
        return self::$revisionId > 0 && self::$inlinePostCss ? 'internal' : $pre;
    }

    /** elementor/css-file/post/enqueue: the post CSS file is done; others keep the site setting. */
    public static function endCssEnqueue(): void
    {
        self::$inlinePostCss = false;
    }

    /**
     * Elementor V4 atomic styles during a revision preview.
     *
     * Elementor registers per-post entries on elementor/atomic-widgets/styles/register:
     * ['global', <post>, ctx] at 20 (global classes; it also persists relation
     * maps there) and ['local', <post>, ctx] at 30. Their parsers read the
     * post's _elementor_data, which is swapped for the revision's, and when an
     * entry's cache leaf is invalid or its file missing the manager writes the
     * result to the LIVE files (local-/global-<post>-<ctx>-<bp>.css) and marks
     * them valid in elementor_atomic_cache_validity__*. So:
     *  - 19..29: the global classes' registration reads the live data;
     *  - 31: every entry of the authorised post is wrapped to parse the live
     *    data (what any visitor's request writes), and the revision's styles are
     *    registered read-only under [ATOMIC_PREVIEW_ROOT, <revision>, local|global];
     *  - after the styles are enqueued, the live local handles are dequeued so
     *    only the revision's local styles apply.
     * If the manager's registry cannot be reached (Elementor internals changed),
     * fail closed: atomic styles are not rendered at all for this request.
     */
    private static function guardAtomicStyles(): void
    {
        $manager = '\\Elementor\\Modules\\AtomicWidgets\\Styles\\Atomic_Styles_Manager';
        if (class_exists($manager) && !property_exists($manager, self::ATOMIC_REGISTRY_PROPERTY)) {
            \error_log('[wpos] revision preview: Elementor atomic styles manager changed; atomic styles are skipped for this preview so nothing is written to the live post.');
            add_action('elementor/frontend/after_enqueue_post_styles', [self::class, 'disableAtomicStylesForRequest'], 0);
            return;
        }
        add_action('elementor/atomic-widgets/styles/register', [self::class, 'startLiveRead'], 19, 0);
        add_action('elementor/atomic-widgets/styles/register', [self::class, 'endLiveRead'], 29, 0);
        add_action('elementor/atomic-widgets/styles/register', [self::class, 'scopeAtomicStyles'], 31, 2);
        add_action('elementor/frontend/after_enqueue_post_styles', [self::class, 'dequeueLiveLocalStyles'], 1000);
    }

    public static function startLiveRead(): void
    {
        self::$readLive = self::$revisionId > 0;
    }

    public static function endLiveRead(): void
    {
        self::$readLive = false;
    }

    /**
     * elementor/atomic-widgets/styles/register at 31, after Elementor's entries.
     *
     * @param object $manager Atomic_Styles_Manager
     * @param array  $postIds
     */
    public static function scopeAtomicStyles($manager, $postIds): void
    {
        if (self::$revisionId <= 0 || !is_object($manager) || !method_exists($manager, 'register')
            || !in_array(self::$authorized, array_map('intval', (array) $postIds), true)) {
            return;
        }
        try {
            $prop = new \ReflectionProperty($manager, self::ATOMIC_REGISTRY_PROPERTY);
            $entries = $prop->getValue($manager);
        } catch (\Throwable $e) {
            $entries = null;
        }
        if (!is_array($entries)) {
            /* Fail closed. The manager is already rendering, so its hook cannot be
               removed any more: from here on the post's data reads as the live
               post's, so whatever the manager writes is the live styles (the
               preview shows live atomic styles, never leaks the revision's). */
            \error_log('[wpos] revision preview: cannot reach the atomic styles registry; this preview uses the live atomic styles.');
            self::$readLive = true;
            return;
        }

        $postId = self::$authorized;
        $revId = self::$revisionId;
        $roots = [];
        foreach ($entries as $key => $entry) {
            $path = is_array($entry) ? ($entry['path'] ?? null) : null;
            $get = is_array($entry) ? ($entry['get_styles'] ?? null) : null;
            if (!is_array($path) || (int) ($path[1] ?? 0) !== $postId || !is_callable($get)) {
                continue;
            }
            $roots[(string) $path[0]] = $get;
            // The live entry keeps the live data, as a visitor's request would write it.
            $entries[$key]['get_styles'] = static function () use ($get) {
                self::$readLive = true;
                try {
                    return $get();
                } finally {
                    self::$readLive = false;
                }
            };
        }
        $prop->setValue($manager, $entries);

        do_action('elementor/atomic-widgets/styles/clear', [self::ATOMIC_PREVIEW_ROOT, $revId]);
        if (isset($roots['local'])) {
            // Elementor's local parser only reads: it sees the revision's data.
            $manager->register([self::ATOMIC_PREVIEW_ROOT, $revId, 'local'], $roots['local']);
        }
        if (isset($roots['global'])) {
            $manager->register([self::ATOMIC_PREVIEW_ROOT, $revId, 'global'], static fn () => self::revisionGlobalClassStyles($postId));
        }
    }

    /**
     * The global classes the revision uses, built read-only (Elementor's own
     * entry would also update class-usage meta on the global-class posts).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function revisionGlobalClassStyles(int $postId): array
    {
        $relations = '\\Elementor\\Modules\\GlobalClasses\\Global_Classes_Relations';
        $repository = '\\Elementor\\Modules\\GlobalClasses\\Global_Classes_Repository';
        if (!class_exists($relations) || !class_exists($repository)
            || !method_exists($relations, 'collect_class_ids_from_post')) {
            return [];
        }
        try {
            $ids = array_values(array_unique((new $relations())->collect_class_ids_from_post($postId)));
            if ($ids === []) {
                return [];
            }
            $repo = $repository::make();
            $labels = $repo->all_labels();
            $ordered = array_values(array_intersect(array_keys($labels), $ids));
            if ($ordered === []) {
                return [];
            }
            $items = $repo->get_by_ids($ordered);
            $styles = [];
            foreach (array_reverse($ordered) as $classId) {
                $item = $items[$classId] ?? null;
                if (!is_array($item)) {
                    continue;
                }
                $label = $labels[$classId] ?? ($item['label'] ?? $classId);
                $item['id'] = $label;
                $item['label'] = $label;
                $styles[] = $item;
            }
            return $styles;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * After the atomic styles are enqueued: drop the live post's local handles
     * (local-<post>-<ctx>-<bp>), which share selectors with the revision's and
     * would bring back removed properties and live breakpoint overrides.
     */
    public static function dequeueLiveLocalStyles(): void
    {
        if (self::$revisionId <= 0 || !function_exists('wp_styles')) {
            return;
        }
        $prefix = 'local-' . self::$authorized . '-';
        foreach ((array) wp_styles()->queue as $handle) {
            if (is_string($handle) && strncmp($handle, $prefix, strlen($prefix)) === 0) {
                wp_dequeue_style($handle);
            }
        }
    }

    /**
     * Fail closed: remove Elementor's atomic-styles enqueue for this request,
     * so nothing about the revision can reach the live atomic files.
     */
    public static function disableAtomicStylesForRequest(): void
    {
        global $wp_filter;
        $hook = $wp_filter['elementor/frontend/after_enqueue_post_styles'] ?? null;
        if (!is_object($hook) || !isset($hook->callbacks) || !is_array($hook->callbacks)) {
            return;
        }
        foreach ($hook->callbacks as $priority => $callbacks) {
            foreach ((array) $callbacks as $cb) {
                $fn = $cb['function'] ?? null;
                if (!$fn instanceof \Closure) {
                    continue;
                }
                $bound = (new \ReflectionFunction($fn))->getClosureThis();
                if (is_object($bound) && preg_match('/(^|\\\\)Atomic_Styles_Manager$/', get_class($bound)) === 1) {
                    remove_action('elementor/frontend/after_enqueue_post_styles', $fn, $priority);
                }
            }
        }
    }

    // ─── v3: path + overlay ─────────────────────────────────────────────

    /**
     * The request target a v3 token is bound to: the path (leading slash, no
     * trailing slash but for "/") plus the query without the token, keys
     * sorted. Built the same way from the minted URL and from REQUEST_URI.
     */
    public static function pathTarget(string $uri): string
    {
        $parts = wp_parse_url($uri);
        if (!is_array($parts)) {
            return '';
        }
        $path = '/' . ltrim((string) ($parts['path'] ?? '/'), '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        unset($query[self::PARAM]);
        ksort($query);
        $q = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $q === '' ? $path : $path . '?' . $q;
    }

    /**
     * Mint a single-use v3 link for a site path and a drafts overlay.
     *
     * @param string               $path    a site path ("/", "/blog/", "/?page_id=12"), relative to home_url()
     * @param array<string, mixed> $overlay what the request may show, applied by OVERLAY_ENGINES[$engine]
     * @return array<string,mixed>|\WP_Error {url, target, overlay_id, expires_at, expires_in, single_use}
     */
    public static function mintPath(string $path, array $overlay, string $engine = 'gb', ?int $ttl = null, ?int $now = null)
    {
        $secret = Security::getMcpApiKey();
        if ($secret === '') {
            return new \WP_Error(
                'preview_unavailable',
                'This site has no MCP API key, so a preview link cannot be signed.',
                ['status' => 409]
            );
        }
        if ($path === '' || $path[0] !== '/' || !isset(self::OVERLAY_ENGINES[$engine])) {
            return new \WP_Error('preview_bad_path', 'A preview path starts with "/".', ['status' => 400]);
        }

        $url = home_url($path);
        $target = self::pathTarget($url);
        $now  = $now ?? time();
        $life = $ttl === null ? self::MAX_TTL : max(self::MIN_TTL, min($ttl, self::MAX_TTL));
        $jti  = bin2hex(random_bytes(16));
        $ovId = bin2hex(random_bytes(16));

        set_transient(self::OVERLAY_PREFIX . $ovId, ['engine' => $engine, 'data' => $overlay], $life + self::SKEW);
        set_transient(self::JTI_PREFIX . $jti, self::pathRecord($target, $ovId), $life + self::SKEW);

        $claims = [
            'v'       => self::VERSION_PATH,
            'path'    => $target,
            'overlay' => $ovId,
            'scope'   => self::SCOPE,
            'iat'     => $now,
            'exp'     => $now + $life,
            'jti'     => $jti,
            'iss'     => self::ISSUER,
        ];
        $token = self::sign($claims, $secret);

        return [
            'url'        => add_query_arg(self::PARAM, $token, $url),
            'target'     => $target,
            'overlay_id' => $ovId,
            'expires_at' => gmdate('c', $now + $life),
            'expires_in' => $life,
            'single_use' => true,
        ];
    }

    /**
     * The verified claims of a v3 token for a request target, without spending
     * it, or null. Signature first, as claims() does.
     *
     * @return array<string,mixed>|null
     */
    public static function pathClaims(string $token, string $target, ?int $now = null): ?array
    {
        // $now is for tests ONLY (see claims()).
        $now = $now ?? time();
        $claims = self::verifiedPayload($token);
        if ($claims === null || $target === '') {
            return null;
        }
        if (($claims['v'] ?? null) !== self::VERSION_PATH || ($claims['iss'] ?? '') !== self::ISSUER || ($claims['scope'] ?? '') !== self::SCOPE) {
            return null;
        }
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        $jti = $claims['jti'] ?? null;
        $ov  = $claims['overlay'] ?? null;
        $tgt = $claims['path'] ?? null;
        if (!is_int($iat) || !is_int($exp) || !is_string($jti) || !is_string($ov) || !is_string($tgt)) {
            return null;
        }
        if ($exp <= $iat || $exp - $iat > self::MAX_TTL || $iat > $now + self::SKEW || $now > $exp + self::SKEW) {
            return null;
        }
        if (!preg_match('/^[a-f0-9]{32}$/', $jti) || !preg_match('/^[a-f0-9]{32}$/', $ov)) {
            return null;
        }
        // Bound to THIS request target: compared with the URL asked for, never with itself.
        if (!hash_equals($tgt, $target)) {
            return null;
        }
        // Minted here and not spent: the record names the same target and overlay.
        if (get_transient(self::JTI_PREFIX . $jti) !== self::pathRecord($target, $ov)) {
            return null;
        }
        return $claims;
    }

    /** The overlay record {engine, data} of this request's proven v3 token, or null. */
    public static function authorizedOverlay(): ?array
    {
        return self::$pathOverlay;
    }

    /**
     * Prove a v3 token presented with this request and hand its overlay to the
     * engine that minted it. Invalid in any way: nothing happens (as with v1/v2,
     * a bad token behaves exactly like no token).
     */
    public static function authorizePath(): void
    {
        if (self::$pathClaims !== null || empty($_GET[self::PARAM]) || (function_exists('is_admin') && is_admin())) {
            return;
        }
        $token = (string) wp_unslash($_GET[self::PARAM]);
        $target = self::pathTarget((string) wp_unslash($_SERVER['REQUEST_URI'] ?? ''));
        $claims = self::pathClaims($token, $target);
        if ($claims === null) {
            return;
        }
        $record = get_transient(self::OVERLAY_PREFIX . $claims['overlay']);
        if (!is_array($record) || !isset(self::OVERLAY_ENGINES[$record['engine'] ?? '']) || !is_array($record['data'] ?? null)) {
            return;
        }
        if (self::isHeadRequest()) {
            // Answered without spending; nothing is rendered for a HEAD.
        } elseif (!self::consume($claims)) {
            return;                                   // lost a race with another load
        } else {
            delete_transient(self::OVERLAY_PREFIX . $claims['overlay']);
        }

        self::$pathClaims = $claims;
        self::$pathOverlay = $record;

        $allow = (int) ($record['data']['allow_post'] ?? 0);
        if ($allow > 0) {
            add_action('pre_get_posts', [self::class, 'allowOverlayPost']);
        }
        [$class, $method] = self::OVERLAY_ENGINES[$record['engine']];
        if (class_exists($class) && method_exists($class, $method)) {
            $class::$method($record['data']);
        }
    }

    /**
     * v3: let the main query return the overlay's one unpublished post when the
     * request routes to it (resolved from the query, as for v2).
     *
     * @param \WP_Query $query
     */
    public static function allowOverlayPost($query): void
    {
        if (!$query instanceof \WP_Query || !$query->is_main_query() || is_admin() || self::$pathOverlay === null) {
            return;
        }
        $allow = (int) (self::$pathOverlay['data']['allow_post'] ?? 0);
        if ($allow <= 0 || self::requestedPostId($query) !== $allow) {
            return;
        }
        $query->set('post_status', self::PREVIEWABLE_STATUSES);
        $query->set('p', $allow);
    }

    private static function pathRecord(string $target, string $overlayId): string
    {
        return 'v3|' . hash('sha256', $target) . '|' . $overlayId;
    }

    // ─── gb-runtime (GB-RUNTIME, decision D2) ───────────────────────────

    /**
     * Mint a gb-runtime token for the editor runtime page: bound to a document
     * reference and its base_hash, short-lived, recorded by jti.
     *
     * @return array<string,mixed>|\WP_Error {token, param, expires_at, expires_in}
     */
    public static function mintRuntime(string $doc, string $baseHash, ?int $ttl = null, ?int $now = null)
    {
        $secret = Security::getMcpApiKey();
        if ($secret === '') {
            return new \WP_Error('preview_unavailable', 'This site has no MCP API key, so a runtime token cannot be signed.', ['status' => 409]);
        }
        $now  = $now ?? time();
        $life = $ttl === null ? self::RUNTIME_MAX_TTL : max(self::MIN_TTL, min($ttl, self::RUNTIME_MAX_TTL));
        $jti  = bin2hex(random_bytes(16));
        $claims = [
            'v'         => self::RUNTIME_VERSION,
            'doc'       => $doc,
            'base_hash' => $baseHash,
            'scope'     => self::RUNTIME_SCOPE,
            'iat'       => $now,
            'exp'       => $now + $life,
            'jti'       => $jti,
            'iss'       => self::RUNTIME_ISSUER,
        ];
        set_transient(self::RUNTIME_JTI_PREFIX . $jti, self::runtimeRecord($doc, $baseHash), $life + self::SKEW);
        return [
            'token'      => self::sign($claims, $secret),
            'param'      => self::RUNTIME_PARAM,
            'expires_at' => gmdate('c', $now + $life),
            'expires_in' => $life,
        ];
    }

    /**
     * The verified claims of a gb-runtime token, without spending it, or null.
     *
     * @return array<string,mixed>|null
     */
    public static function runtimeClaims(string $token, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $claims = self::verifiedPayload($token);
        if ($claims === null) {
            return null;
        }
        if (($claims['v'] ?? null) !== self::RUNTIME_VERSION || ($claims['iss'] ?? '') !== self::RUNTIME_ISSUER || ($claims['scope'] ?? '') !== self::RUNTIME_SCOPE) {
            return null;
        }
        $iat = $claims['iat'] ?? null;
        $exp = $claims['exp'] ?? null;
        $jti = $claims['jti'] ?? null;
        $doc = $claims['doc'] ?? null;
        $hash = $claims['base_hash'] ?? null;
        if (!is_int($iat) || !is_int($exp) || !is_string($jti) || !is_string($doc) || !is_string($hash)) {
            return null;
        }
        if ($exp <= $iat || $exp - $iat > self::RUNTIME_MAX_TTL || $iat > $now + self::SKEW || $now > $exp + self::SKEW) {
            return null;
        }
        if (!preg_match('/^[a-f0-9]{32}$/', $jti)) {
            return null;
        }
        return get_transient(self::RUNTIME_JTI_PREFIX . $jti) === self::runtimeRecord($doc, $hash) ? $claims : null;
    }

    /** Spend a verified gb-runtime token; true only for the call that removed the record. */
    public static function consumeRuntime(array $claims): bool
    {
        $jti = (string) ($claims['jti'] ?? '');
        return $jti !== '' && (bool) delete_transient(self::RUNTIME_JTI_PREFIX . $jti);
    }

    private static function runtimeRecord(string $doc, string $baseHash): string
    {
        return 'rt|' . hash('sha256', $doc . "\n" . $baseHash);
    }

    // ─── shared by v3 and gb-runtime ────────────────────────────────────

    /** @param array<string,mixed> $claims */
    private static function sign(array $claims, string $secret): string
    {
        $body = self::b64urlEncode((string) wp_json_encode($claims));
        return $body . '.' . self::b64urlEncode(hash_hmac('sha256', $body, $secret, true));
    }

    /**
     * The payload of a token whose signature verifies with this site's key, or
     * null. The payload is not read before the signature is checked.
     *
     * @return array<string,mixed>|null
     */
    private static function verifiedPayload(string $token): ?array
    {
        $secret = Security::getMcpApiKey();
        if ($secret === '') {
            return null;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$body, $sig] = $parts;
        if (!hash_equals(self::b64urlEncode(hash_hmac('sha256', $body, $secret, true)), $sig)) {
            return null;
        }
        $json = self::b64urlDecode($body);
        $claims = $json === false ? null : json_decode($json, true);
        return is_array($claims) ? $claims : null;
    }

    private static function isHeadRequest(): bool
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD';
    }

    private static function b64urlEncode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @return string|false */
    private static function b64urlDecode(string $s)
    {
        $pad = strlen($s) % 4;
        if ($pad) {
            $s .= str_repeat('=', 4 - $pad);
        }
        return base64_decode(strtr($s, '-_', '+/'), true);
    }
}
