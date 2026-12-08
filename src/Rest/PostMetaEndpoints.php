<?php
/**
 * Post Meta REST Endpoints (Thin API)
 *
 * Generic read/write access to wp_postmeta for any post type, so agent work on
 * post meta never has to fall back to executing a PHP snippet.
 *
 * Everything goes through WordPress's own metadata API (get_post_meta /
 * update_post_meta / delete_post_meta) rather than raw SQL, so registered
 * sanitize callbacks, the `*_post_meta` hooks other plugins listen on, and the
 * object meta cache all behave exactly as they would if the change were made in
 * WP Admin.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WPOS\Chat\Security;
use WPOS\Security\MetaKeyGuard;
use WPOS\SiteMcp\RestBridge;

/**
 * Thin REST API for WordPress post meta operations.
 */
class PostMetaEndpoints
{
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /**
     * Hard ceiling on rows returned by the meta lookup route.
     */
    private const MAX_PER_PAGE = 100;

    /**
     * Upper bound on how many matches are read-checked one by one for a
     * logged-in, non-administrator caller of meta-lookup.
     */
    private const READ_CHECK_SCAN_LIMIT = 2000;

    /**
     * Meta keys that are never writable through this generic endpoint.
     *
     * These are not "protected" in WordPress's sense — they are keys where a
     * blind write corrupts state that WordPress or the plugin rebuilds from
     * elsewhere, and where a dedicated code path already exists.
     */
    private const BLOCKED_META_KEYS = [
        '_edit_lock',      // Transient editor lock; writing it fakes a live editing session.
        '_edit_last',      // Set by WP on save; writing it misattributes authorship.
        '_wp_trash_meta_status',    // Restored by wp_untrash_post(); a stale value breaks restore.
        '_wp_trash_meta_time',
    ];

    /**
     * Comparison operators accepted by the meta lookup route.
     */
    private const ALLOWED_COMPARE = [
        '=', '!=', '>', '>=', '<', '<=',
        'LIKE', 'NOT LIKE', 'IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN',
        'EXISTS', 'NOT EXISTS',
    ];

    /**
     * Register the REST API routes.
     */
    public function register(): void
    {
        $this->registerRoutes();
    }

    /**
     * Register all routes.
     */
    public function registerRoutes(): void
    {
        // Lookup route is registered first and uses a non-numeric literal
        // segment, so it can never be shadowed by the /posts/{id}/meta pattern.
        register_rest_route(self::NAMESPACE, '/posts/meta-lookup', [
            'methods' => 'GET',
            'callback' => [$this, 'listPostsByMeta'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        register_rest_route(self::NAMESPACE, '/posts/(?P<id>\d+)/meta', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getPostMeta'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'updatePostMeta'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'DELETE',
                'callback' => [$this, 'deletePostMeta'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
        ]);
    }

    // ========================================
    // Permission Check
    // ========================================

    /**
     * Check permission for post meta endpoints.
     *
     * Mirrors OptionsEndpoints: writes are feature-gated behind license +
     * domain lock, and every method requires one of the three accepted auth
     * methods. Per-post capability is enforced separately in requirePost(),
     * because API-key callers have no WP user context to check against.
     */
    public function checkPermission(\WP_REST_Request $request)
    {
        $method = $request->get_method();

        // FEATURE-GATING: mutations require license + domain lock.
        if (in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
            if (!Security::hasValidLicense()) {
                return new \WP_Error(
                    'license_required',
                    'Post meta writes require a valid license.',
                    ['status' => 402]
                );
            }

            $domainCheck = \WPOS\Security\DomainLock::verifyDomain();
            if (!$domainCheck['valid']) {
                Security::logEvent('domain_lock_blocked_post_meta_operation', [
                    'code' => $domainCheck['code'],
                    'ip' => Security::getClientIp(),
                    'method' => $method,
                ]);

                return new \WP_Error(
                    'domain_lock_failed',
                    $domainCheck['message'],
                    ['status' => 403]
                );
            }
        }

        // Auth method 1: WordPress nonce (admin UI).
        $wpNonce = $request->get_header('X-WP-Nonce');
        if (!empty($wpNonce) && wp_verify_nonce($wpNonce, 'wp_rest')) {
            if (current_user_can('edit_posts')) {
                return true;
            }
        }

        // Auth method 2: MCP API key (backend MCP server).
        $apiKey = $request->get_header('X-MCP-API-Key');
        if (!empty($apiKey)) {
            $storedKey = Security::getMcpApiKey();
            if (!empty($storedKey) && hash_equals($storedKey, $apiKey)) {
                return true;
            }
        }

        // Allow logged-in editors even without a nonce.
        if (current_user_can('edit_posts')) {
            return true;
        }

        return Security::mcpKeyNotProvisioned($request) ?: false;
    }

    // ========================================
    // Route Handlers
    // ========================================

    /**
     * GET /v2/posts/{id}/meta — read one key or every key on a post.
     *
     * Query params:
     *   meta_key  optional — restrict to a single key
     *   single    optional — "true" collapses single-row keys to a bare value
     */
    public function getPostMeta(\WP_REST_Request $request)
    {
        $post = $this->requirePost($request, 'read');
        if ($post instanceof \WP_REST_Response) {
            return $post;
        }

        $postId = $post->ID;
        $metaKey = $request->get_param('meta_key');
        $metaKey = is_string($metaKey) ? trim($metaKey) : '';

        if ($metaKey !== '' && !$this->mayReadProtected($postId) && MetaKeyGuard::isProtected($metaKey, 'post')) {
            return new \WP_REST_Response([
                'error' => "Meta key '{$metaKey}' is protected; only administrators and editors of this post can read it.",
            ], 403);
        }

        if ($metaKey !== '') {
            // get_post_meta with $single = false returns every row for the key,
            // already unserialized by WordPress.
            $values = get_post_meta($postId, $metaKey, false);

            if ($values === [] ) {
                return new \WP_REST_Response([
                    'post_id' => $postId,
                    'meta_key' => $metaKey,
                    'exists' => false,
                    'value' => null,
                    'values' => [],
                    'count' => 0,
                ], 200);
            }

            return new \WP_REST_Response(array_merge(
                [
                    'post_id' => $postId,
                    'meta_key' => $metaKey,
                    'exists' => true,
                ],
                $this->describeValues($metaKey, $values)
            ), 200);
        }

        // No key given — return the whole meta set. get_post_meta() with no key
        // primes and reads the object meta cache in a single query.
        $all = get_post_meta($postId);
        $meta = [];
        $showProtected = $this->mayReadProtected($postId);

        foreach ($all as $key => $rawValues) {
            if (!$showProtected && MetaKeyGuard::isProtected((string) $key, 'post')) {
                continue;
            }
            // The bulk form returns raw (still-serialized) strings, unlike the
            // per-key form. Unserialize each row so the payload round-trips.
            $values = array_map('maybe_unserialize', (array) $rawValues);
            $meta[$key] = $this->describeValues($key, $values);
        }

        ksort($meta);

        return new \WP_REST_Response([
            'post_id' => $postId,
            'post_type' => $post->post_type,
            'count' => count($meta),
            'meta' => $meta,
        ], 200);
    }

    /**
     * POST /v2/posts/{id}/meta — create or update meta.
     *
     * Body:
     *   meta            object of key => value (null value deletes the key)
     *   meta_key/meta_value   flat alternative to `meta`
     *   allow_protected bool — required to write a protected (_-prefixed) key
     *   prev_value      only valid with a single key; targets one row of a
     *                   multi-value key instead of collapsing them all
     */
    public function updatePostMeta(\WP_REST_Request $request)
    {
        $post = $this->requirePost($request, 'edit');
        if ($post instanceof \WP_REST_Response) {
            return $post;
        }

        $postId = $post->ID;
        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = $request->get_params();
        }

        $meta = $this->resolveMetaPayload($params);
        if ($meta instanceof \WP_REST_Response) {
            return $meta;
        }

        $allowProtected = $this->truthy($params['allow_protected'] ?? false) && $this->isSiteLevelCaller();
        $hasPrevValue = array_key_exists('prev_value', $params) && $params['prev_value'] !== null;

        if ($hasPrevValue && count($meta) > 1) {
            return new \WP_REST_Response([
                'error' => 'prev_value targets a single row and cannot be combined with a multi-key update. Send one meta_key at a time when using prev_value.',
            ], 400);
        }

        $updated = [];
        $errors = [];

        foreach ($meta as $key => $value) {
            $guard = $this->guardWritableKey($key, $allowProtected)
                ?? $this->guardUserMetaCap($value === null ? 'delete_post_meta' : 'edit_post_meta', $postId, $key);
            if ($guard !== null) {
                $errors[] = $guard;
                continue;
            }

            $before = get_post_meta($postId, $key, false);

            if ($value === null) {
                // Null means "remove this key" — the same convention
                // update_user_meta uses.
                delete_post_meta($postId, $key);
                $updated[$key] = [
                    'action' => 'deleted',
                    'before' => $this->collapse($before),
                    'after' => null,
                ];
                continue;
            }

            // update_post_meta() routes through update_metadata(), which runs
            // sanitize_meta() for keys other plugins registered, fires the
            // update_post_meta / updated_post_meta hooks, serializes arrays and
            // objects, and invalidates the post meta cache.
            if ($hasPrevValue) {
                $result = update_post_meta($postId, $key, $value, $params['prev_value']);
            } else {
                $result = update_post_meta($postId, $key, $value);
            }

            if ($result === false) {
                // update_post_meta returns false both on failure and when the
                // value is already identical. Distinguish the two so the agent
                // is not told a no-op failed.
                $after = get_post_meta($postId, $key, false);
                if ($this->valuesMatch($after, $value)) {
                    $updated[$key] = [
                        'action' => 'unchanged',
                        'before' => $this->collapse($before),
                        'after' => $this->collapse($after),
                    ];
                } else {
                    $errors[] = "Failed to update meta key: {$key}";
                }
                continue;
            }

            $updated[$key] = [
                'action' => $before === [] ? 'created' : 'updated',
                'before' => $this->collapse($before),
                'after' => $this->collapse(get_post_meta($postId, $key, false)),
            ];
        }

        $response = [
            'success' => $errors === [],
            'post_id' => $postId,
            'updated' => $updated,
        ];

        if ($errors !== []) {
            $response['errors'] = $errors;
        }

        // A request where every key was rejected is a client error, not a
        // partial success.
        $status = ($errors !== [] && $updated === []) ? 400 : 200;

        return new \WP_REST_Response($response, $status);
    }

    /**
     * DELETE /v2/posts/{id}/meta — delete a meta key.
     *
     * Body / query:
     *   meta_key        required
     *   meta_value      optional — delete only the row holding this value
     *   allow_protected bool — required to delete a protected (_-prefixed) key
     */
    public function deletePostMeta(\WP_REST_Request $request)
    {
        $post = $this->requirePost($request, 'edit');
        if ($post instanceof \WP_REST_Response) {
            return $post;
        }

        $postId = $post->ID;
        $params = $request->get_json_params();
        if (!is_array($params)) {
            $params = [];
        }

        $metaKey = $params['meta_key'] ?? $request->get_param('meta_key');
        $metaKey = is_string($metaKey) ? trim($metaKey) : '';

        if ($metaKey === '') {
            return new \WP_REST_Response([
                'error' => 'meta_key is required to delete post meta.',
            ], 400);
        }

        $allowProtected = $this->truthy(
            $params['allow_protected'] ?? $request->get_param('allow_protected') ?? false
        ) && $this->isSiteLevelCaller();

        $guard = $this->guardWritableKey($metaKey, $allowProtected)
            ?? $this->guardUserMetaCap('delete_post_meta', $postId, $metaKey);
        if ($guard !== null) {
            return new \WP_REST_Response(['error' => $guard], 403);
        }

        $before = get_post_meta($postId, $metaKey, false);
        if ($before === []) {
            return new \WP_REST_Response([
                'success' => true,
                'post_id' => $postId,
                'meta_key' => $metaKey,
                'deleted' => false,
                'message' => "Meta key '{$metaKey}' was not set on post {$postId}; nothing to delete.",
            ], 200);
        }

        // An explicit meta_value scopes the delete to the matching row, which
        // is the only way to remove one entry of a multi-value key.
        // Read from the body OR the query, like meta_key above: a value that
        // was sent and then ignored turns "delete this one row" into "delete
        // every row", which is the opposite of what the caller asked for.
        $metaValue = array_key_exists('meta_value', $params)
            ? $params['meta_value']
            : $request->get_param('meta_value');
        $hasValue = $metaValue !== null;
        $deleted = $hasValue
            ? delete_post_meta($postId, $metaKey, $metaValue)
            : delete_post_meta($postId, $metaKey);

        return new \WP_REST_Response([
            'success' => (bool) $deleted,
            'post_id' => $postId,
            'meta_key' => $metaKey,
            'deleted' => (bool) $deleted,
            'before' => $this->collapse($before),
            'remaining' => $this->collapse(get_post_meta($postId, $metaKey, false)),
        ], 200);
    }

    /**
     * GET /v2/posts/meta-lookup — find posts by a meta key/value.
     *
     * Query params: meta_key (required), meta_value, compare, post_type,
     * post_status, per_page, page.
     *
     * A logged-in caller only sees posts they may read (`read_post`), the
     * same rule /posts/{id}/meta applies through requirePost(). API-key
     * callers authenticate at the site level and see every match.
     */
    public function listPostsByMeta(\WP_REST_Request $request): \WP_REST_Response
    {
        $metaKey = $request->get_param('meta_key');
        $metaKey = is_string($metaKey) ? trim($metaKey) : '';

        if ($metaKey === '') {
            return new \WP_REST_Response([
                'error' => 'meta_key is required.',
            ], 400);
        }

        if (!$this->isSiteLevelCaller() && MetaKeyGuard::isProtected($metaKey, 'post')) {
            return new \WP_REST_Response([
                'error' => "Meta key '{$metaKey}' is protected; only administrators can search by it.",
            ], 403);
        }

        $compare = $request->get_param('compare');
        $compare = is_string($compare) && $compare !== '' ? strtoupper(trim($compare)) : null;

        $hasValue = $request->get_param('meta_value') !== null;
        if ($compare === null) {
            $compare = $hasValue ? '=' : 'EXISTS';
        }

        if (!in_array($compare, self::ALLOWED_COMPARE, true)) {
            return new \WP_REST_Response([
                'error' => "Invalid compare '{$compare}'. Allowed: " . implode(', ', self::ALLOWED_COMPARE),
            ], 400);
        }

        $perPage = (int) ($request->get_param('per_page') ?: 20);
        $perPage = max(1, min($perPage, self::MAX_PER_PAGE));
        $page = max(1, (int) ($request->get_param('page') ?: 1));

        $postType = $request->get_param('post_type');
        $postStatus = $request->get_param('post_status');

        $metaQuery = ['key' => $metaKey, 'compare' => $compare];
        if (!in_array($compare, ['EXISTS', 'NOT EXISTS'], true)) {
            $value = $request->get_param('meta_value');
            // IN / NOT IN / BETWEEN take a list; accept JSON or comma-separated.
            if (in_array($compare, ['IN', 'NOT IN', 'BETWEEN', 'NOT BETWEEN'], true) && is_string($value)) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) ? $decoded : array_map('trim', explode(',', $value));
            }
            $metaQuery['value'] = $value;
        }

        $queryArgs = [
            'post_type' => $postType ?: 'any',
            'post_status' => $postStatus ?: 'any',
            'posts_per_page' => $perPage,
            'paged' => $page,
            'meta_query' => [$metaQuery],
            'fields' => 'ids',
            'no_found_rows' => false,
            'ignore_sticky_posts' => true,
            'suppress_filters' => false,
        ];

        // The caller chooses post_type and post_status, so without a per-post
        // check a contributor could list other authors' drafts, private and
        // trashed posts. Administrators read everything anyway, and API-key
        // callers have no user in context (see requirePost()).
        $truncated = false;
        if (get_current_user_id() > 0 && !current_user_can('manage_options')) {
            // Filter first, page second: paging the raw query would leak how
            // many hidden posts matched through `total` and short pages.
            $scan = new \WP_Query(array_merge($queryArgs, [
                'posts_per_page' => self::READ_CHECK_SCAN_LIMIT + 1,
                'paged' => 1,
                'no_found_rows' => true,
            ]));
            $matched = array_map('intval', $scan->posts);
            if (count($matched) > self::READ_CHECK_SCAN_LIMIT) {
                $truncated = true;
                $matched = array_slice($matched, 0, self::READ_CHECK_SCAN_LIMIT);
            }
            _prime_post_caches($matched, false, false);
            $readable = array_values(array_filter($matched, static function (int $id): bool {
                return current_user_can('read_post', $id);
            }));

            $total = count($readable);
            $totalPages = (int) ceil($total / $perPage);
            $pageIds = array_slice($readable, ($page - 1) * $perPage, $perPage);
        } else {
            $query = new \WP_Query($queryArgs);
            $total = (int) $query->found_posts;
            $totalPages = (int) $query->max_num_pages;
            $pageIds = $query->posts;
        }

        $posts = [];
        foreach ($pageIds as $postId) {
            $postId = (int) $postId;
            $post = get_post($postId);
            if (!$post) {
                continue;
            }
            $posts[] = [
                'id' => $postId,
                'title' => $post->post_title,
                'post_type' => $post->post_type,
                'status' => $post->post_status,
                'meta_value' => $this->collapse(get_post_meta($postId, $metaKey, false)),
            ];
        }

        $response = [
            'meta_key' => $metaKey,
            'compare' => $compare,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => $totalPages,
            'posts' => $posts,
        ];
        if ($truncated) {
            $response['truncated'] = true;
            $response['message'] = 'Only the first ' . self::READ_CHECK_SCAN_LIMIT
                . ' matches were checked. Narrow the lookup with post_type, post_status or meta_value.';
        }

        return new \WP_REST_Response($response, 200);
    }

    // ========================================
    // Helpers
    // ========================================

    /**
     * Resolve the post from the route and enforce per-post capability.
     *
     * Returns a WP_REST_Response on failure, or the WP_Post on success.
     *
     * @return \WP_Post|\WP_REST_Response
     */
    private function requirePost(\WP_REST_Request $request, string $intent)
    {
        $postId = (int) $request->get_param('id');
        $post = $postId > 0 ? get_post($postId) : null;

        if (!$post) {
            return new \WP_REST_Response([
                'error' => 'Post not found',
                'post_id' => $postId,
            ], 404);
        }

        // Revisions and autosaves carry meta that WordPress rebuilds from the
        // parent; writing it directly desyncs the two.
        if ($intent === 'edit' && in_array($post->post_type, ['revision'], true)) {
            return new \WP_REST_Response([
                'error' => "Post {$postId} is a revision. Write meta on the parent post instead.",
                'parent_id' => (int) $post->post_parent,
            ], 400);
        }

        // Only enforce the per-post capability when there is a real user in
        // context. API-key callers authenticate at the site level in
        // checkPermission(), the same as every other backend-facing endpoint.
        if (get_current_user_id() > 0) {
            $cap = $intent === 'edit' ? 'edit_post' : 'read_post';
            if (!current_user_can($cap, $post->ID)) {
                return new \WP_REST_Response([
                    'error' => "You do not have permission to {$intent} post {$postId}.",
                ], 403);
            }
        }

        return $post;
    }

    /**
     * Accept either { meta: {...} } or flat { meta_key, meta_value }.
     *
     * @return array<string,mixed>|\WP_REST_Response
     */
    private function resolveMetaPayload(array $params)
    {
        $meta = $params['meta'] ?? null;

        // Agents sometimes send the object pre-stringified.
        if (is_string($meta)) {
            $decoded = json_decode($meta, true);
            $meta = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($meta) || $meta === []) {
            $metaKey = $params['meta_key'] ?? null;
            if (is_string($metaKey) && trim($metaKey) !== '') {
                // array_key_exists, not ??, so an explicit null still deletes.
                $meta = [
                    trim($metaKey) => array_key_exists('meta_value', $params) ? $params['meta_value'] : null,
                ];
            }
        }

        if (!is_array($meta) || $meta === []) {
            return new \WP_REST_Response([
                'error' => 'Provide either a non-empty "meta" object of key-value pairs, or a "meta_key" with "meta_value". '
                    . 'Example: { "meta": { "subtitle": "Hello" } } or { "meta_key": "subtitle", "meta_value": "Hello" }. '
                    . 'Set a value to null to delete that key.',
            ], 400);
        }

        return $meta;
    }

    /**
     * Reject keys that are blocked outright, or protected without opt-in.
     *
     * @return string|null Error message, or null when the key is writable.
     */
    /**
     * The backend (API key, no WordPress user) or an administrator. Only these
     * may touch protected (`_`-prefixed) meta: for anyone else WordPress
     * itself refuses it (map_meta_cap on edit_post_meta), and an Author must
     * not get around that through this route.
     */
    private function isSiteLevelCaller(): bool
    {
        return get_current_user_id() === 0 || current_user_can('manage_options');
    }

    /** Protected meta of a post is readable by site-level callers and whoever may edit that post. */
    private function mayReadProtected(int $postId): bool
    {
        return $this->isSiteLevelCaller() || current_user_can('edit_post', $postId);
    }

    /**
     * For a logged-in user below administrator, WordPress's own per-key check
     * (register_meta auth callbacks included). Null when allowed.
     */
    private function guardUserMetaCap(string $cap, int $postId, string $key): ?string
    {
        if ($this->isSiteLevelCaller() || current_user_can($cap, $postId, $key)) {
            return null;
        }
        return "You may not change meta key '{$key}' on post {$postId}.";
    }

    private function guardWritableKey(string $key, bool $allowProtected): ?string
    {
        if (trim($key) === '') {
            return 'Meta key cannot be empty.';
        }

        // wp_postmeta.meta_key is matched case-, accent- and padding-insensitively
        // (zero-width space, BOM, word joiner and no-break space compare EQUAL to
        // the real key), while is_protected_meta() is a literal `_`-prefix test.
        // A key outside plain ASCII could be a protected row spelled differently,
        // so it is refused before anything is compared, whatever allow_protected says.
        if (!MetaKeyGuard::isPlain($key)) {
            return 'Meta key must be plain ASCII letters, digits, underscore, dot, colon or hyphen '
                . '(the database treats look-alike spellings as the same key).';
        }

        if (in_array(MetaKeyGuard::fold($key), self::BLOCKED_META_KEYS, true)) {
            return "Meta key '{$key}' is managed by WordPress and cannot be written through this endpoint.";
        }

        // Elementor document meta is written only by the engine (spec/elementor-engine 06 §6,
        // 03 §4.4): writing _elementor_data and its siblings directly skips the writer, the
        // per-document CSS clear, the draft model and the undo bracketing. The same keys
        // RestBridge refuses on the site-MCP door; allow_protected does not lift it.
        if (in_array(MetaKeyGuard::fold($key), RestBridge::ELEMENTOR_DOCUMENT_META, true)) {
            return "Meta key '{$key}' is Elementor document data and is written only by the Elementor engine. "
                . 'Use the el_* tools (el_apply, el_push, el_settings) instead.';
        }

        // Case-folded `_` prefix plus anything a plugin registered as protected
        // via the is_protected_meta filter.
        if (MetaKeyGuard::isProtected($key, 'post') && !$allowProtected) {
            return "Meta key '{$key}' is protected (WordPress hides _-prefixed keys from the UI). "
                . "Pass allow_protected: true to write it deliberately.";
        }

        return null;
    }

    /**
     * Describe a key's values for a read response.
     *
     * @param array<int,mixed> $values
     * @return array<string,mixed>
     */
    private function describeValues(string $key, array $values): array
    {
        $first = $values[0] ?? null;

        return [
            'value' => $this->collapse($values),
            'values' => array_values($values),
            'count' => count($values),
            'type' => is_object($first) ? 'object' : gettype($first),
            'is_protected' => MetaKeyGuard::isProtected($key, 'post'),
        ];
    }

    /**
     * Collapse WordPress's always-an-array meta result to the shape callers
     * expect: the bare value for a single row, the full list for multi-value
     * keys, and null when the key is unset.
     *
     * @param array<int,mixed> $values
     * @return mixed
     */
    private function collapse(array $values)
    {
        if ($values === []) {
            return null;
        }

        return count($values) === 1 ? $values[0] : array_values($values);
    }

    /**
     * Did the stored meta end up matching what we tried to write?
     *
     * Compared loosely because WordPress stores every scalar as a string, so a
     * written int 5 reads back as "5".
     *
     * @param array<int,mixed> $stored
     * @param mixed $intended
     */
    private function valuesMatch(array $stored, $intended): bool
    {
        if (count($stored) !== 1) {
            return false;
        }

        $actual = $stored[0];

        if (is_array($intended) || is_object($intended)) {
            return $actual == $intended;
        }

        if (is_array($actual) || is_object($actual)) {
            return false;
        }

        if (is_bool($intended)) {
            // update_post_meta stores true as "1" and false as "".
            return (string) $actual === ($intended ? '1' : '');
        }

        return (string) $actual === (string) $intended;
    }

    /**
     * Interpret the loose booleans agents and query strings send.
     *
     * @param mixed $value
     */
    private function truthy($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $value;
    }
}
