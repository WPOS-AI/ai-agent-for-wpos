<?php
/**
 * Per-action WordPress capability requirements for Command Center's WP
 * write routes.
 *
 * WpEndpoints registers every write route behind the same permission_callback
 * (checkPermission), which historically only ever asked "is this caller
 * trusted at all?" (manage_options, or a shared service credential with no
 * user attached). That let a logged-in WordPress user trigger an action their
 * own role wouldn't be allowed to perform directly — e.g. an Author
 * publishing a page. This class lets each route declare the specific WP
 * capability it actually requires (via the 'required_capability' route
 * attribute, read from $request->get_attributes()), checked against the real
 * acting user, before the route's callback ever runs.
 *
 * Route authors attach a spec to their route args:
 *   'required_capability' => ActionCapabilities::forFixedTypeCreate('page'),
 * or, for a fixed/simple case:
 *   'required_capability' => ActionCapabilities::fixed('upload_files', 'upload media'),
 *
 * A spec is either:
 *   - a single check: ['cap' => string, 'args' => array (optional), 'label' => string]
 *   - multiple checks, ALL of which must pass: ['checks' => [ <single check>, ... ]]
 *     — a request can need more than one capability at once, e.g. WordPress
 *     core itself requires edit_posts to create a post AND publish_posts
 *     to create/transition one straight to publish/future/private
 *     (WP_REST_Posts_Controller::handle_status_param). An empty checks array
 *     means "nothing to enforce for this specific request" (e.g. the target
 *     post doesn't exist — the route's own handler will answer 404) and is
 *     allowed through, distinct from the route declaring no spec at all.
 *   - a callable(\WP_REST_Request): array returning either shape above, for
 *     specs that depend on the request body (e.g. draft vs. publish) or an
 *     existing post's type (e.g. editing a custom post type).
 *
 * IDENTITY: authorize() checks either the real current WordPress user
 * (wp_get_current_user(), on the nonce/wp-admin-session path) or an explicit
 * $actingUser the caller resolves itself. On the X-MCP-API-Key path (how the
 * chat agent's own tool calls reach this API), WpEndpoints::checkPermission()
 * resolves that explicit user from the X-WPCursor-Acting-User-Id header —
 * backend sends the WordPress user id of the workspace member who is
 * actually chatting (ws.wpUserId), when the session belongs to an assigned
 * member rather than the account owner. A genuinely ABSENT header (older
 * backend, or an account-owner/automation session with nothing to resolve)
 * keeps the original fully-trusted behavior for that call — the credential
 * itself already grants full site access, so this only ever narrows what
 * it's allowed to do, never widens it. A header that IS present but can't be
 * resolved (deleted account, stale id, bad value) is refused outright rather
 * than falling back to that same trust — the header's presence is itself
 * proof this is a member's call, so an unresolvable value must not read as
 * "nothing to check."
 *
 * The nonce/cookie-session path (real wp-admin login, including Application
 * Passwords) is a genuine widening: before this class existed, every route
 * here required manage_options regardless of what it did, so only
 * administrators could call any of them directly. Any authenticated user who
 * holds the declared capability now reaches the handler — which is the
 * point, but it means each handler's own field handling has to enforce what
 * WordPress core itself would (see forExistingContent's
 * $checkStatusTransition: updatePage/updatePost let the caller set
 * post_status through the same call core gates separately in
 * handle_status_param(), so edit_post alone is not enough there).
 *
 * The signed X-WPCursor-Request-Token path (used by other REST classes, not
 * WpEndpoints' content routes) still carries no identity — extending it is
 * follow-up work, since its HMAC payload would need to cover the user id too.
 *
 * @package WPOS\Rest
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

final class ActionCapabilities
{
    /** Route attribute key read by WpEndpoints::checkPermission(). */
    public const ATTR = 'required_capability';

    /**
     * A fixed, request-independent capability requirement.
     */
    public static function fixed(string $capability, string $label, array $args = []): array
    {
        return ['cap' => $capability, 'args' => $args, 'label' => $label];
    }

    /**
     * A status value WordPress core itself treats as "publishing" —
     * WP_REST_Posts_Controller::handle_status_param() requires the post
     * type's publish_posts capability for exactly these three, not only
     * literal 'publish' (a scheduled post, or one created/saved private,
     * is live or restricted-but-real the same way an immediate publish is).
     */
    private static function statusRequiresPublish(?string $status): bool
    {
        return in_array($status, ['publish', 'future', 'private'], true);
    }

    /**
     * Creating a post of a known, fixed post type (e.g. createPage always
     * creates a 'page'). Resolves to the type's own publish/edit capability
     * (e.g. 'publish_pages'/'edit_pages'), so a custom post type registered
     * with its own capability_type is respected automatically. Requiring
     * publish_posts in addition to edit_posts whenever the request would
     * actually publish it mirrors WP core's own create_item + status-param
     * gate — edit_posts alone would let anyone save a draft, but only
     * publish_posts may make it live/scheduled/private.
     */
    public static function forFixedTypeCreate(string $postType, string $defaultStatus = 'draft'): callable
    {
        return static function (\WP_REST_Request $request) use ($postType, $defaultStatus): array {
            $body = $request->get_json_params() ?? [];
            $status = $body['status'] ?? $defaultStatus;

            $checks = [[
                'cap' => self::postTypeCap($postType, 'edit_posts') ?? 'edit_posts',
                'label' => "create {$postType}s",
            ]];
            if (self::statusRequiresPublish($status)) {
                $checks[] = [
                    'cap' => self::postTypeCap($postType, 'publish_posts') ?? 'publish_posts',
                    'label' => "publish {$postType}s",
                ];
            }

            return ['checks' => $checks];
        };
    }

    /**
     * Creating a post whose type comes from the request body (createPost
     * accepts any registered post type via body.post_type). Same
     * edit-vs-publish split as forFixedTypeCreate.
     */
    public static function forDynamicTypeCreate(
        string $postTypeParam,
        string $defaultType,
        string $defaultStatus
    ): callable {
        return static function (\WP_REST_Request $request) use ($postTypeParam, $defaultType, $defaultStatus): array {
            $body = $request->get_json_params() ?? [];
            $type = $body[$postTypeParam] ?? $defaultType;
            if (!is_string($type) || !post_type_exists($type)) {
                $type = $defaultType;
            }
            $status = $body['status'] ?? $defaultStatus;

            $checks = [[
                'cap' => self::postTypeCap($type, 'edit_posts') ?? 'edit_posts',
                'label' => "create {$type}s",
            ]];
            if (self::statusRequiresPublish($status)) {
                $checks[] = [
                    'cap' => self::postTypeCap($type, 'publish_posts') ?? 'publish_posts',
                    'label' => "publish {$type}s",
                ];
            }

            return ['checks' => $checks];
        };
    }

    /**
     * Acting on an existing post by id (update/delete/duplicate a page,
     * post, or attachment; edit its Elementor/Gutenberg content). Uses a WP
     * *meta* capability ('edit_post'/'delete_post') so core's own
     * map_meta_cap() resolves it to the right primitive capability for that
     * post's actual type — including the "own vs. others'" distinction and
     * any custom capability_type a plugin registered.
     *
     * @param string $metaKey  'edit_post' or 'delete_post'.
     * @param string $verb     Human verb for the denial message, e.g. 'edit', 'delete', 'duplicate'.
     * @param bool   $checkStatusTransition When true, also require
     *   publish_posts whenever the request body would set post_status to
     *   publish/future/private — updatePage/updatePost let the caller change
     *   status through the same "edit" endpoint core splits behind its own
     *   status-param gate, so edit_post alone would let anyone with edit
     *   access publish through an update even without publish_posts.
     * @param string|null $missingPostCap When set, an id that resolves to no post
     *   requires this plain capability (e.g. edit_posts) instead of nothing, so
     *   callers without it get 403 before the handler's 404.
     * @param bool $hideAsMissing With $missingPostCap: an EXISTING post a holder of
     *   that capability may not edit answers 404 "not found", exactly like a missing id, instead of 403,
     *   so holders of $missingPostCap (contributors, authors) cannot probe which
     *   ids exist. Costs the agent's "ask your admin for this permission" message
     *   on these routes; only the Gutenberg block routes opt in.
     */
    public static function forExistingContent(
        string $metaKey,
        string $verb,
        string $param = 'id',
        bool $checkStatusTransition = false,
        ?string $missingPostCap = null,
        bool $hideAsMissing = false
    ): callable {
        return static function (\WP_REST_Request $request) use ($metaKey, $verb, $param, $checkStatusTransition, $missingPostCap, $hideAsMissing): array {
            $id = (int) $request->get_param($param);
            $post = $id > 0 ? get_post($id) : null;

            // WordPress's own map_meta_cap() unconditionally denies a meta
            // capability (edit_post/delete_post) when it can't load the post
            // — for EVERYONE, administrators included. Checking one against
            // an id that doesn't exist would turn "not found" into "you're
            // forbidden", so leave nothing to enforce here; the route's own
            // handler already looks the post up and answers 404 itself. An
            // empty checks array (not a missing spec) is what lets any
            // authenticated caller through to that 404, not just admins.
            if (!$post) {
                // $missingPostCap: routes that expose editing surfaces ask for a
                // plain capability here so a caller who could edit nothing gets
                // 403 before any lookup, and cannot probe which ids exist.
                if ($missingPostCap !== null) {
                    return ['checks' => [['cap' => $missingPostCap, 'label' => $verb . ' content']]];
                }
                return ['checks' => []];
            }

            $type = $post->post_type;
            $checks = [[
                'cap' => self::postTypeCap($type, $metaKey) ?? $metaKey,
                'args' => [$id],
                'label' => "{$verb} {$type}s",
            ] + ($hideAsMissing && $missingPostCap !== null ? ['hide_as_missing_for' => $missingPostCap] : [])];

            if ($checkStatusTransition) {
                $body = $request->get_json_params() ?? [];
                if (isset($body['status']) && self::statusRequiresPublish($body['status'])) {
                    $checks[] = [
                        'cap' => self::postTypeCap($type, 'publish_posts') ?? 'publish_posts',
                        'label' => "publish {$type}s",
                    ];
                }
            }

            return ['checks' => $checks];
        };
    }

    /**
     * Resolve the spec declared on a route (if any) and check it against the
     * real current WordPress user. Only meaningful when the request carries
     * a real WP user session — see the class docblock.
     *
     * @param \WP_User|null $actingUser The user to check against. Defaults to
     *   wp_get_current_user() (the nonce/cookie-session path). Callers on a
     *   path with no WordPress session of their own (the agent's API-key
     *   calls) resolve a user themselves and pass it explicitly.
     * @return true|\WP_Error|null True if allowed (including a spec that
     *   resolved to zero checks for this specific request, e.g. a missing
     *   post), WP_Error if the acting user fails any required check, or null
     *   when the route declares no per-action capability at all (caller
     *   should fall back to its own default gate, e.g. manage_options).
     */
    public static function authorize(\WP_REST_Request $request, ?\WP_User $actingUser = null)
    {
        $attributes = $request->get_attributes();
        $required = $attributes[self::ATTR] ?? null;
        if ($required === null) {
            return null;
        }

        $spec = is_callable($required) ? $required($request) : $required;
        // A single-check spec (['cap' => ...]) is sugar for one-entry
        // checks; isset() is false for an explicit 'cap' => null (the
        // "nothing to enforce" case some builders return directly), which
        // correctly falls through to an empty $checks below.
        $checks = $spec['checks'] ?? (isset($spec['cap']) ? [$spec] : []);
        if (empty($checks)) {
            return true;
        }

        $user = $actingUser ?? wp_get_current_user();
        if (!$user || !$user->exists()) {
            $label = $checks[0]['label'] ?? ($checks[0]['cap'] ?? 'do this');
            return self::denied($label, null);
        }

        foreach ($checks as $check) {
            $capability = $check['cap'] ?? null;
            if (empty($capability)) {
                continue;
            }
            $args = $check['args'] ?? [];
            $label = $check['label'] ?? $capability;

            if (!user_can($user, $capability, ...$args)) {
                // Callers who hold the missing-post capability get the same 404 a
                // missing id gets; everyone else already gets 403 for a missing id.
                if (!empty($check['hide_as_missing_for']) && user_can($user, $check['hide_as_missing_for'])) {
                    return new \WP_Error('rest_post_not_found', 'Post not found', ['status' => 404]);
                }
                return self::denied($label, $user, $capability);
            }
        }

        return true;
    }

    private static function postTypeCap(string $postType, string $key): ?string
    {
        $object = get_post_type_object($postType);
        if (!$object || empty($object->cap->{$key})) {
            return null;
        }

        return (string) $object->cap->{$key};
    }

    /**
     * Plain-language denial, written as the assistant's own answer — never a
     * generic/technical error. Says (a) sorry, I can't do this, (b) that the
     * person's WordPress account lacks the permission (their role, or a
     * permission removed from them individually, both set by the site admin),
     * and (c) the next step: ask for the permission.
     *
     * `capability` rides along in the error data so the backend can name the
     * exact permission to ask for.
     */
    public static function denied(string $label, ?\WP_User $user, ?string $capability = null): \WP_Error
    {
        $role = '';
        if ($user && !empty($user->roles)) {
            // The role's display name ("Editor", or whatever a role-editor
            // plugin called a custom role), falling back to the slug.
            $slug = (string) reset($user->roles);
            $names = wp_roles()->get_names();
            $role = isset($names[$slug]) ? translate_user_role($names[$slug]) : $slug;
        }

        $message = $role !== ''
            ? sprintf(
                /* translators: 1: the blocked action, e.g. "create pages". 2: the user's WordPress role name. */
                __(
                    "Sorry, I'm not able to %1\$s. Your WordPress account (%2\$s) doesn't have permission for this. Please ask your site admin to give you this permission.",
                    'ai-agent-for-wpos'
                ),
                $label,
                $role
            )
            : sprintf(
                /* translators: %s: the blocked action, e.g. "create pages". */
                __(
                    "Sorry, I'm not able to %s. Your WordPress account doesn't have permission for this. Please ask your site admin to give you this permission.",
                    'ai-agent-for-wpos'
                ),
                $label
            );

        return new \WP_Error(\WPOS\Core\LegacyProtocol::ERR_CAPABILITY_DENIED, $message, array_filter([
            'status' => 403,
            'capability' => $capability,
        ], static fn ($v) => $v !== null));
    }
}
