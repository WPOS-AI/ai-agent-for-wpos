<?php
/**
 * The el_* tools of the site MCP server (spec/elementor-engine/06 §2-§3).
 *
 * Registered from the contracts, not from #[McpTool] methods: the SDK
 * derives an attributed tool's input schema from the PHP signature, and the
 * spec requires the contract's schema (every $ref inlined), description and
 * annotations exactly. So SiteMcpServer calls register(), which adds one
 * tool per contract (Contract\ToolContracts, generated from
 * spec/elementor-engine/contracts/tools/*.json).
 *
 * Listing: el_status always; the other 17 only when Elementor is active.
 * Scope (06 §3): the contract's scope through RequestContext::requireScope;
 * el_ability's "derived" scope from contracts/ability-scopes.json per ability.
 * Each handler is a thin call into Engine, run as the site-MCP run-as user
 * (RestBridge::runUserId, 01 §4.2). The SDK maps arguments by parameter name,
 * so handlers read the raw arguments from RequestContext::arguments().
 *
 * Refusals: a scope refusal is the usual ToolCallException text (not billed);
 * an engine refusal is an isError result whose text is the 07 error envelope.
 *
 * Definitions and the error result are the shared core's contract-driven
 * helpers (WPOS\Engine\Doors\ContractMcpDoor).
 *
 * This class has no #[McpTool] attributes, so discovery over this directory
 * ignores it.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use WPOS\ElementorEngine\Ability;
use WPOS\ElementorEngine\Concurrency\Locks;
use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Contract\ToolContracts;
use WPOS\ElementorEngine\Engine;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Status;
use WPOS\Engine\Doors\ContractMcpDoor;
use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;
use WPOS\SiteMcp\RestBridge;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class ElementorEngineTools
{
    /** Listed whether or not Elementor is active (06 §2). */
    public const ALWAYS_LISTED = ['el_status'];

    public static function register(Builder $builder): Builder
    {
        foreach (self::definitions((new Status())->elementorActive()) as $def) {
            $name = $def['name'];
            $builder->addTool(
                handler: static fn () => self::call($name, RequestContext::arguments()),
                name: $name,
                description: $def['description'],
                annotations: $def['annotations'],
                inputSchema: $def['input_schema'],
            );
        }
        return $builder;
    }

    /**
     * The el_* tools listed right now.
     *
     * @return list<string>
     */
    public static function listed(bool $elementorActive): array
    {
        return array_values(array_filter(
            Engine::TOOLS,
            static fn (string $t): bool => $elementorActive || in_array($t, self::ALWAYS_LISTED, true)
        ));
    }

    /**
     * Tool definitions as registered (tests assert on these too).
     *
     * @return list<array{name:string,description:string,annotations:ToolAnnotations,input_schema:array<string,mixed>}>
     */
    public static function definitions(bool $elementorActive): array
    {
        return ContractMcpDoor::definitions(self::listed($elementorActive), [ToolContracts::class, 'tool'], [ToolContracts::class, 'mcpInputSchema']);
    }

    /**
     * The token scope a call needs (06 §3). el_ability: per ability (02 §4),
     * admin for anything that is not a known ability id.
     *
     * @param array<string,mixed> $arguments
     */
    public static function scopeFor(string $tool, array $arguments): string
    {
        $scope = (string) (ToolContracts::tool($tool)['scope'] ?? AccessTokens::SCOPE_ADMIN);
        if ($scope === 'derived') {
            $ability = $arguments['ability'] ?? null;
            return is_string($ability) ? Ability::scopeFor($ability) : AccessTokens::SCOPE_ADMIN;
        }
        return in_array($scope, AccessTokens::SCOPES, true) ? $scope : AccessTokens::SCOPE_ADMIN;
    }

    /**
     * Run one el_* tool for the site MCP.
     *
     * Acts as the same user ApiGateway::runAs does: a minted token acts as the
     * WordPress user who minted it (refused when that user is gone), and the
     * backend's MCP key, which carries no per-user identity, as the run-as
     * administrator (RestBridge::runUserId). The engine edits the acting
     * user's own autosave and its lock checks ignore the acting user, so a
     * write also refuses while that same account has the document open in
     * the editor (Locks::checkOwnSession); force overrides.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>|CallToolResult
     */
    public static function call(string $tool, array $arguments)
    {
        $scope = self::scopeFor($tool, $arguments);
        RequestContext::requireScope($scope, $tool);

        $previous = get_current_user_id();
        try {
            $runAs = self::actingUser(
                RequestContext::isSet(),
                RequestContext::credential(),
                RequestContext::boundUserId(),
                RestBridge::runUserId(),
                static fn (int $id): bool => get_userdata($id) instanceof \WP_User
            );
        } catch (EngineError $e) {
            RequestContext::markRefused();
            return self::errorResult($e);
        }
        if ($runAs > 0 && $runAs !== $previous) {
            wp_set_current_user($runAs);
        }
        try {
            if ($scope !== AccessTokens::SCOPE_READ) {
                (new Locks())->checkOwnSession(self::documentId($arguments), $runAs, self::forced($arguments));
            }
            return (new Engine())->run($tool, $arguments);
        } catch (EngineError $e) {
            return self::errorResult($e);
        } finally {
            if ($runAs > 0 && $runAs !== $previous) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * The WordPress user a site-MCP el_* call acts as (the ApiGateway::runAs rule).
     *
     * @param callable(int): bool $userExists
     * @throws EngineError el_forbidden when a minted token's user no longer exists
     */
    public static function actingUser(bool $contextSet, string $credential, int $boundUser, int $runAsAdmin, callable $userExists): int
    {
        if ($contextSet && $credential === 'token') {
            if ($boundUser > 0 && $userExists($boundUser)) {
                return $boundUser;
            }
            throw EngineError::make(
                ErrorCodes::EL_FORBIDDEN,
                ['reason' => 'token_user_missing'],
                'The WordPress user this token was minted by no longer exists, so it cannot act. Ask the site owner to mint a new token.'
            );
        }

        return $runAsAdmin;
    }

    /**
     * The document a call writes to: post_id, or el_ability's input.post_id. 0 when none (el_create, el_kit).
     *
     * @param array<string,mixed> $arguments
     */
    public static function documentId(array $arguments): int
    {
        $id = $arguments['post_id'] ?? (is_array($arguments['input'] ?? null) ? ($arguments['input']['post_id'] ?? null) : null);

        return is_numeric($id) ? max(0, (int) $id) : 0;
    }

    /** @param array<string,mixed> $arguments */
    private static function forced(array $arguments): bool
    {
        return filter_var($arguments['force'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /** An isError tool result carrying the 07 envelope as JSON text. */
    public static function errorResult(EngineError $e): CallToolResult
    {
        return ContractMcpDoor::errorResult($e);
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
