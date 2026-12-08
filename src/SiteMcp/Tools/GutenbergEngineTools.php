<?php
/**
 * The gb_* tools of the site MCP server (spec/gutenberg-engine/06 §3).
 *
 * Registered from the contracts, not from #[McpTool] methods: the SDK derives
 * an attributed tool's input schema from the PHP signature, and the spec
 * requires the contract's schema (every $ref inlined), description and
 * annotations exactly. So SiteMcpServer calls register(), which adds one tool
 * per contract (GutenbergEngine\Contract\ToolContracts).
 *
 * Listing: gb_status always; the other 23 only while the engine flag
 * wpos_gb_engine is on (the engine answers gb_disabled for them otherwise).
 * Scope (06 §4): the contract's scope through RequestContext::requireScope.
 * Derived scopes: gb_publish / gb_discard are admin when items contains
 * "kit", else write; gb_site is write here (the engine raises it to admin for
 * a plan with kit ops, GB-SITE); gb_ability per ability from
 * contracts/ability-scopes.json (Ability::scopeFor); gb_theme is read for
 * action status, else admin (it writes theme files, 01 §9).
 *
 * Each handler is a thin call into Engine, run as the WordPress user the
 * credential maps to (a minted token's user, else the site-MCP run-as
 * administrator, RestBridge::runUserId). The SDK maps arguments by parameter
 * name, so handlers read the raw arguments from RequestContext::arguments().
 *
 * Refusals: a scope refusal is the usual ToolCallException text (not billed);
 * an engine refusal is an isError result whose text is the 07 error envelope.
 * Definitions and the error result are the shared core's contract-driven
 * helpers (WPOS\Engine\Doors\ContractMcpDoor).
 *
 * This class has no #[McpTool] attributes, so discovery ignores it.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Schema\Result\CallToolResult;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Builder;
use WPOS\Engine\Doors\ContractMcpDoor;
use WPOS\GutenbergEngine\Ability;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Contract\ToolContracts;
use WPOS\GutenbergEngine\Engine;
use WPOS\GutenbergEngine\EngineError;
use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;
use WPOS\SiteMcp\RestBridge;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class GutenbergEngineTools
{
    /** Listed whether or not the engine flag is on (06 §3). */
    public const ALWAYS_LISTED = Engine::ALWAYS_ON;

    public static function register(Builder $builder): Builder
    {
        foreach (self::definitions(Engine::enabled()) as $def) {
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
     * The gb_* tools listed right now.
     *
     * @return list<string>
     */
    public static function listed(bool $enabled): array
    {
        return array_values(array_filter(
            Engine::TOOLS,
            static fn (string $t): bool => $enabled || in_array($t, self::ALWAYS_LISTED, true)
        ));
    }

    /**
     * Tool definitions as registered (tests assert on these too).
     *
     * @return list<array{name:string,description:string,annotations:ToolAnnotations,input_schema:array<string,mixed>}>
     */
    public static function definitions(bool $enabled): array
    {
        return ContractMcpDoor::definitions(self::listed($enabled), [ToolContracts::class, 'tool'], [ToolContracts::class, 'mcpInputSchema']);
    }

    /**
     * The token scope a call needs (06 §4).
     *
     * @param array<string,mixed> $arguments
     */
    public static function scopeFor(string $tool, array $arguments): string
    {
        $scope = (string) (ToolContracts::tool($tool)['scope'] ?? AccessTokens::SCOPE_ADMIN);
        if ($scope === 'derived') {
            switch ($tool) {
                case 'gb_publish':
                case 'gb_discard':
                    $items = $arguments['items'] ?? [];
                    return is_array($items) && in_array('kit', $items, true) ? AccessTokens::SCOPE_ADMIN : AccessTokens::SCOPE_WRITE;
                case 'gb_site':
                    return AccessTokens::SCOPE_WRITE;
                case 'gb_theme':
                    return ($arguments['action'] ?? null) === 'status' ? AccessTokens::SCOPE_READ : AccessTokens::SCOPE_ADMIN;
                case 'gb_ability':
                    $ability = $arguments['ability'] ?? null;
                    return is_string($ability) ? Ability::scopeFor($ability) : AccessTokens::SCOPE_ADMIN;
            }
            return AccessTokens::SCOPE_ADMIN;
        }
        return in_array($scope, AccessTokens::SCOPES, true) ? $scope : AccessTokens::SCOPE_ADMIN;
    }

    /**
     * Run one gb_* tool for the site MCP.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>|CallToolResult
     */
    public static function call(string $tool, array $arguments)
    {
        RequestContext::requireScope(self::scopeFor($tool, $arguments), $tool);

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
     * The WordPress user a site-MCP gb_* call acts as (the ApiGateway::runAs
     * rule, as ElementorEngineTools::actingUser).
     *
     * @param callable(int): bool $userExists
     * @throws EngineError gb_forbidden when a minted token's user no longer exists
     */
    public static function actingUser(bool $contextSet, string $credential, int $boundUser, int $runAsAdmin, callable $userExists): int
    {
        if ($contextSet && $credential === 'token') {
            if ($boundUser > 0 && $userExists($boundUser)) {
                return $boundUser;
            }
            throw EngineError::make(
                ErrorCodes::GB_FORBIDDEN,
                ['reason' => 'token_user_missing'],
                'The WordPress user this token was minted by no longer exists, so it cannot act. Ask the site owner to mint a new token.'
            );
        }

        return $runAsAdmin;
    }

    /** An isError tool result carrying the 07 envelope as JSON text. */
    public static function errorResult(EngineError $e): CallToolResult
    {
        return ContractMcpDoor::errorResult($e);
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
