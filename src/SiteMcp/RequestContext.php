<?php
/**
 * Who is calling the site MCP server, for the duration of one HTTP request.
 *
 * The MCP SDK instantiates tool classes itself, with no arguments, so the
 * endpoint parks the authenticated caller here before running the server and
 * tools read it back. It is request-scoped by construction: PHP-FPM gives
 * every request a fresh process image, and the endpoint resets it anyway.
 *
 * @package WPOS\SiteMcp
 */

namespace WPOS\SiteMcp;

defined('ABSPATH') || exit;

use Mcp\Exception\ToolCallException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class RequestContext
{
    private static ?string $scope = null;
    private static string $tokenId = '';
    private static string $tokenName = '';
    private static string $credential = '';
    /** WordPress user a minted token is bound to (the user who minted it); 0 = none (MCP key: the backend binds the acting user itself). */
    private static int $userId = 0;

    /** Set when the current tool call was refused before doing any work. */
    private static bool $refused = false;

    /**
     * The raw arguments of the tools/call now running, exactly as the client
     * sent them (explicit nulls kept). Set by MeteredCallToolHandler; tools
     * registered from data (ElementorEngineTools) read them here because the
     * SDK maps arguments onto handler parameters by name.
     *
     * @var array<string,mixed>
     */
    private static array $arguments = [];

    /** @param array<string,mixed> $arguments */
    public static function setArguments(array $arguments): void
    {
        self::$arguments = $arguments;
    }

    /** @return array<string,mixed> */
    public static function arguments(): array
    {
        return self::$arguments;
    }

    /** @var array<string,mixed> the operation the running tool performed (route_id, method, bulk, items): per-op metering */
    private static array $op = [];

    /** @param array<string,mixed> $op */
    public static function setOp(array $op): void
    {
        self::$op = $op;
    }

    /** @return array<string,mixed> */
    public static function op(): array
    {
        return self::$op;
    }

    /**
     * @param string $credential 'token' for an owner-minted token, 'mcp_key' for the backend's key.
     */
    public static function set(string $scope, string $tokenId, string $tokenName, string $credential, int $userId = 0): void
    {
        self::$userId = $userId;
        self::$scope = $scope;
        self::$tokenId = $tokenId;
        self::$tokenName = $tokenName;
        self::$credential = $credential;
        self::$refused = false;
    }

    public static function boundUserId(): int
    {
        return self::$userId;
    }

    public static function clear(): void
    {
        self::$arguments = [];
        self::$userId = 0;
        self::$scope = null;
        self::$tokenId = '';
        self::$tokenName = '';
        self::$credential = '';
        self::$refused = false;
    }

    public static function isSet(): bool
    {
        return self::$scope !== null;
    }

    public static function scope(): string
    {
        return self::$scope ?? AccessTokens::SCOPE_READ;
    }

    public static function tokenId(): string
    {
        return self::$tokenId;
    }

    public static function tokenName(): string
    {
        return self::$tokenName;
    }

    /**
     * Record that the call now running was refused (scope, forbidden route)
     * before it did anything, so it is not billed.
     */
    public static function markRefused(): void
    {
        self::$refused = true;
    }

    /** Whether markRefused() ran since the last resetRefused(). */
    public static function refused(): bool
    {
        return self::$refused;
    }

    public static function resetRefused(): void
    {
        self::$refused = false;
        self::$op = [];
    }

    public static function credential(): string
    {
        return self::$credential;
    }

    /**
     * Refuse the call unless the caller's scope covers what it is about to do.
     *
     * The message names the scope that would have worked, because the person
     * reading it is usually the owner deciding whether to mint a wider token.
     *
     * @throws ToolCallException
     */
    public static function requireScope(string $needed, string $what = 'this tool'): void
    {
        if (!self::isSet()) {
            self::markRefused();
            throw new ToolCallException('No authenticated caller for this request.');
        }
        if (!AccessTokens::scopeAllows(self::scope(), $needed)) {
            self::markRefused();
            // A fleet token is minted on the WPOS dashboard, not on this site,
            // so the agent is told where its owner can actually widen it.
            $where = str_contains(self::$tokenName, '(fleet:')
                ? 'Ask the account owner to contact WPOS support about an account token with wider access.'
                : 'Ask the site administrator to contact WPOS support about a token with wider scope.';
            throw new ToolCallException(sprintf(
                'This token has "%s" scope, but %s needs "%s". %s',
                self::scope(),
                $what,
                $needed,
                $where
            ));
        }
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
