<?php
/**
 * Site administration: users, options and code snippets. One-off PHP
 * (wp_run_php) is in CodeExecTools, which only the full edition ships.
 * Every route here needs the "admin" scope; RestBridge enforces it.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\RestBridge;

final class AdminTools
{
    private const V2 = '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    // ------------------------------------------------------------------ users

    /**
     * @param string|null $role Role slug (administrator, editor, author, contributor, subscriber, customer, ...).
     * @param string|null $search Login, email or display name search.
     * @param int $per_page Page size.
     * @param int $page Page number.
     */
    #[McpTool(
        name: 'wp_list_users',
        description: 'List users with id, login, email, display name, roles and registration date. Needs admin scope.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listUsers(?string $role = null, ?string $search = null, int $per_page = 20, int $page = 1)
    {
        return RestBridge::get(self::V2 . '/users', compact('role', 'search', 'per_page', 'page'));
    }

    /**
     * @param int $id User ID.
     */
    #[McpTool(name: 'wp_get_user', description: 'Fetch one user with roles, capabilities summary and profile fields. Needs admin scope.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getUser(int $id)
    {
        return RestBridge::get(self::V2 . "/users/{$id}");
    }

    #[McpTool(name: 'wp_list_roles', description: 'List the roles this site defines and how many users hold each. Needs admin scope.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function listRoles()
    {
        return RestBridge::get(self::V2 . '/users/roles');
    }

    /**
     * @param string $username Login name.
     * @param string $email Email address.
     * @param string|null $password Password; a strong one is generated when omitted.
     * @param string $role Role slug. Creating an administrator is refused unless the site allows it.
     * @param string|null $first_name First name.
     * @param string|null $last_name Last name.
     * @param string|null $display_name Display name.
     * @param bool $send_user_notification Email the new user their login details.
     * @param array<string,bool>|null $capabilities Per-user permissions on top of the role: capability => true (grant) or false (deny), e.g. {"edit_pages": true, "publish_posts": false}.
     */
    #[McpTool(name: 'wp_create_user', description: 'Create a user with a role and optional extra per-user capabilities (grant or deny on top of the role). Needs admin scope.')]
    public function createUser(string $username, string $email, ?string $password = null, string $role = 'subscriber', ?string $first_name = null, ?string $last_name = null, ?string $display_name = null, bool $send_user_notification = false, #[Schema(type: 'object')] ?array $capabilities = null)
    {
        return RestBridge::fromUserTool('POST', self::V2 . '/users', compact('username', 'email', 'password', 'role', 'first_name', 'last_name', 'display_name', 'send_user_notification', 'capabilities'));
    }

    /**
     * @param int $id User ID.
     * @param string|null $email New email.
     * @param string|null $role New role slug.
     * @param string|null $password New password.
     * @param string|null $first_name First name.
     * @param string|null $last_name Last name.
     * @param string|null $display_name Display name.
     * @param string|null $url Website URL.
     * @param string|null $description Biographical info.
     * @param array<string,bool>|null $capabilities Replaces the user's per-user capabilities: capability => true (grant) or false (deny). Pass {} to clear them.
     */
    #[McpTool(name: 'wp_update_user', description: 'Update a user\'s email, role, password, profile or per-user capabilities. Only the fields you pass change. Needs admin scope.')]
    public function updateUser(int $id, ?string $email = null, ?string $role = null, ?string $password = null, ?string $first_name = null, ?string $last_name = null, ?string $display_name = null, ?string $url = null, ?string $description = null, #[Schema(type: 'object')] ?array $capabilities = null)
    {
        return RestBridge::fromUserTool('PUT', self::V2 . "/users/{$id}", compact('email', 'role', 'password', 'first_name', 'last_name', 'display_name', 'url', 'description', 'capabilities'));
    }

    /**
     * @param int $id User ID to delete.
     * @param int|null $reassign User ID to reassign their content to; content is deleted when omitted.
     */
    #[McpTool(name: 'wp_delete_user', description: 'Delete a user, optionally reassigning their content. Needs admin scope.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function deleteUser(int $id, ?int $reassign = null)
    {
        return RestBridge::delete(self::V2 . "/users/{$id}", ['reassign' => $reassign]);
    }

    /**
     * @param int $id User ID.
     * @param array<string,mixed> $meta Map of meta key to value.
     */
    #[McpTool(name: 'wp_set_user_meta', description: 'Set user meta values. Needs admin scope.')]
    public function setUserMeta(int $id, #[Schema(type: 'object')] array $meta)
    {
        return RestBridge::fromUserTool('POST', self::V2 . "/users/{$id}/meta", ['meta' => $meta]);
    }

    // ------------------------------------------------------------------ options

    /**
     * @param string|null $search Option name substring.
     * @param bool $exclude_transients Hide transients.
     * @param int $per_page Page size.
     * @param int $page Page number.
     */
    #[McpTool(
        name: 'wp_list_options',
        description: 'List wp_options rows (name, size, autoload, value preview). Secrets are redacted. Needs admin scope.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listOptions(?string $search = null, bool $exclude_transients = true, int $per_page = 50, int $page = 1)
    {
        return RestBridge::get(self::V2 . '/options', compact('search', 'exclude_transients', 'per_page', 'page'));
    }

    /**
     * @param string $name Option name, e.g. "blogname", "posts_per_page", "woocommerce_currency".
     */
    #[McpTool(name: 'wp_get_option', description: 'Read one option\'s value. Needs admin scope.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getOption(string $name)
    {
        return RestBridge::get(self::V2 . '/options/' . rawurlencode($name));
    }

    /**
     * @param string $name Option name.
     * @param mixed $value New value: string, number, boolean, array or object.
     * @param bool|null $autoload Whether to autoload the option.
     */
    #[McpTool(name: 'wp_set_option', description: 'Create or update an option. Arrays and objects are stored as WordPress serialises them. Needs admin scope.')]
    public function setOption(string $name, mixed $value, ?bool $autoload = null)
    {
        return RestBridge::put(self::V2 . '/options/' . rawurlencode($name), ['value' => $value, 'autoload' => $autoload]);
    }

    /**
     * @param string $name Option name.
     */
    #[McpTool(name: 'wp_delete_option', description: 'Delete an option. Needs admin scope.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function deleteOption(string $name)
    {
        return RestBridge::delete(self::V2 . '/options/' . rawurlencode($name));
    }

    /**
     * @param bool|null $hide_user_list true keeps the user list (/wp-json/wp/v2/users, ?author=N, the users sitemap, oEmbed author links) from visitors; false restores WordPress's default. Omit to read the current settings.
     */
    #[McpTool(name: 'wp_privacy_settings', description: 'Read or change the site\'s privacy switches. hide_user_list (recommended, off by default) stops visitors listing account slugs, which are often login names; signed-in editors, application passwords and WPOS tools keep working. Needs admin scope.')]
    public function privacySettings(?bool $hide_user_list = null)
    {
        return $hide_user_list === null
            ? RestBridge::get(self::V2 . '/privacy')
            : RestBridge::post(self::V2 . '/privacy', ['hide_user_list' => $hide_user_list]);
    }

    // ------------------------------------------------------------------ code
    // wp_run_php lives in CodeExecTools (full edition only, php_exec).

    /**
     * @param string|null $search Name/title search.
     * @param int $per_page Page size.
     * @param int $page Page number.
     */
    #[McpTool(
        name: 'wp_list_snippets',
        description: 'List WPOS code snippets (PHP/JS/CSS that run on the site) with status and hook. Needs admin scope.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listSnippets(?string $search = null, int $per_page = 20, int $page = 1)
    {
        return RestBridge::get(self::V2 . '/snippets', compact('search', 'per_page', 'page'));
    }

    /**
     * @param int $id Snippet ID.
     */
    #[McpTool(name: 'wp_get_snippet', description: 'Fetch one code snippet with its code. Needs admin scope.', annotations: new ToolAnnotations(readOnlyHint: true))]
    public function getSnippet(int $id)
    {
        return RestBridge::get(self::V2 . "/snippets/{$id}");
    }

    /**
     * @param string $name Unique slug-like name.
     * @param string $title Human title.
     * @param string $code The code, without a PHP opening tag for PHP.
     * @param string $language php, js or css.
     * @param string $execution_type "global" (runs on every load), "shortcode" (rendered where its shortcode is placed) or "manual" (stored, run on demand).
     * @param string|null $hook_name WordPress hook a global snippet runs on (e.g. "init", "wp_head", "wp_footer"). Defaults to wp_head for CSS and wp_footer for JS; PHP needs one explicitly.
     * @param int|null $hook_priority Hook priority.
     * @param string|null $description What the snippet does.
     * @param bool $is_active Activate immediately.
     */
    #[McpTool(name: 'wp_create_snippet', description: 'Create a persistent code snippet (PHP, JS or CSS) that runs on the site. Validated before saving. Needs admin scope.')]
    public function createSnippet(string $name, string $title, string $code, string $language = 'php', string $execution_type = 'global', ?string $hook_name = null, ?int $hook_priority = null, ?string $description = null, bool $is_active = false)
    {
        // A global snippet only runs from a hook; without one the executor
        // skips it silently. Give CSS and JS the hook they almost always want.
        if ($execution_type === 'global' && ($hook_name === null || $hook_name === '')) {
            $hook_name = match (strtolower($language)) {
                'css' => 'wp_head',
                'js', 'javascript' => 'wp_footer',
                default => null,
            };
        }
        return RestBridge::post(self::V2 . '/snippets', compact('name', 'title', 'code', 'language', 'execution_type', 'hook_name', 'hook_priority', 'description', 'is_active'));
    }

    /**
     * @param int $id Snippet ID.
     * @param string $code New code.
     * @param string|null $language php, js or css.
     * @param string|null $execution_type global, shortcode or manual.
     */
    #[McpTool(name: 'wp_update_snippet', description: 'Replace a snippet\'s code. Validated before saving. Needs admin scope.')]
    public function updateSnippet(int $id, string $code, ?string $language = null, ?string $execution_type = null)
    {
        return RestBridge::put(self::V2 . "/snippets/{$id}", compact('code', 'language', 'execution_type'));
    }

    /**
     * @param int $id Snippet ID.
     * @param bool $active True to activate, false to deactivate.
     */
    #[McpTool(name: 'wp_toggle_snippet', description: 'Activate or deactivate a snippet. Needs admin scope.')]
    public function toggleSnippet(int $id, bool $active)
    {
        return RestBridge::post(self::V2 . "/snippets/{$id}/toggle", ['active' => $active]);
    }

    /**
     * @param int $id Snippet ID.
     */
    #[McpTool(name: 'wp_delete_snippet', description: 'Delete a snippet. Needs admin scope.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function deleteSnippet(int $id)
    {
        return RestBridge::delete(self::V2 . "/snippets/{$id}");
    }
}
