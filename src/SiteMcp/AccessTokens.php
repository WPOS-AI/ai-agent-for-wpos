<?php
/**
 * Access tokens for the site MCP server.
 *
 * A token is what a site owner hands to one of THEIR OWN agents — Claude Code,
 * Cursor, a custom bot — so it can drive this site over MCP. It is minted in
 * the WPOS settings panel, shown once, and stored here only as a SHA-256 hash.
 *
 * This is deliberately a different credential from the backend's MCP API key
 * (Security::getMcpApiKey()). That key is one-per-site, held by api.wpos.ai,
 * and rotating it re-registers the backend. These are many-per-site, held by
 * whoever the owner chose, and revoking one touches nothing else. Mixing them
 * would mean "revoke Cursor's access" also locks the WPOS agent out.
 *
 * Storage: a single option holding a list of rows. A site will hold a handful
 * of these, never thousands, so a table would be ceremony.
 *
 * @package WPOS\SiteMcp
 */

namespace WPOS\SiteMcp;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class AccessTokens
{
    public const OPTION = 'wpos_site_mcp_tokens';

    /** Token prefix — makes a leaked token recognisable in a log or a scanner. */
    public const PREFIX = 'wpos_mcp_';

    public const SCOPE_READ = 'read';
    public const SCOPE_WRITE = 'write';
    public const SCOPE_ADMIN = 'admin';

    public const SCOPES = [self::SCOPE_READ, self::SCOPE_WRITE, self::SCOPE_ADMIN];

    /** How many live tokens a site may hold. A guard against a runaway script, not a product limit. */
    public const MAX_TOKENS = 25;

    public const NAME_MAX_LENGTH = 60;

    /**
     * Mint a token.
     *
     * @return array{token:string,row:array<string,mixed>} The plaintext token
     *         (the only time it exists) and the stored row.
     * @throws \InvalidArgumentException on a bad name or scope, \OverflowException at the cap.
     */
    /**
     * @param array<string,string> $meta Optional provenance: client_id, client_name, via ("oauth").
     */
    public static function create(string $name, string $scope, ?int $userId = null, array $meta = []): array
    {
        $name = trim(wp_strip_all_tags($name));
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'A token needs a name of 1 to %d characters, so you can tell later which agent holds it.',
                self::NAME_MAX_LENGTH
            ));
        }
        if (!in_array($scope, self::SCOPES, true)) {
            throw new \InvalidArgumentException('Scope must be one of: ' . implode(', ', self::SCOPES) . '.');
        }

        $rows = self::rows();
        if (count(self::live($rows)) >= self::MAX_TOKENS) {
            throw new \OverflowException(sprintf(
                'This site already holds %d active tokens. Revoke one before minting another.',
                self::MAX_TOKENS
            ));
        }

        $secret = bin2hex(random_bytes(24));
        $token = self::PREFIX . $secret;

        $row = [
            'id'           => 'tok_' . bin2hex(random_bytes(6)),
            'name'         => $name,
            'scope'        => $scope,
            'prefix'       => substr($token, 0, strlen(self::PREFIX) + 6),
            'hash'         => self::hash($token),
            'created_at'   => time(),
            'created_by'   => $userId ?? get_current_user_id(),
            'last_used_at' => null,
            'last_used_ip' => null,
            'calls'        => 0,
            'revoked_at'   => null,
            'via'          => (string) ($meta['via'] ?? 'panel'),
            'client_id'    => (string) ($meta['client_id'] ?? ''),
            'client_name'  => (string) ($meta['client_name'] ?? ''),
        ];

        $rows[] = $row;
        self::save($rows);

        return ['token' => $token, 'row' => $row];
    }

    /**
     * Resolve a presented token to its row, or null.
     *
     * Constant-time on the hash comparison. The list is tiny, so walking it
     * costs nothing, and it means a revoked token is refused the moment the
     * option is saved with no cache to purge.
     *
     * @return array<string,mixed>|null
     */
    public static function verify(string $presented): ?array
    {
        $presented = trim($presented);
        if ($presented === '' || strncmp($presented, self::PREFIX, strlen(self::PREFIX)) !== 0) {
            return null;
        }

        $hash = self::hash($presented);
        foreach (self::rows() as $row) {
            if (!empty($row['revoked_at'])) {
                continue;
            }
            if (hash_equals((string) ($row['hash'] ?? ''), $hash)) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Stamp a token as used. Throttled to once a minute per token so a busy
     * agent does not turn every tool call into an option write.
     */
    public static function touch(string $id, string $ip = ''): void
    {
        $rows = self::rows();
        $changed = false;
        foreach ($rows as &$row) {
            if (($row['id'] ?? '') !== $id) {
                continue;
            }
            $row['calls'] = (int) ($row['calls'] ?? 0) + 1;
            $last = (int) ($row['last_used_at'] ?? 0);
            if (time() - $last >= 60 || ($row['last_used_ip'] ?? '') !== $ip) {
                $row['last_used_at'] = time();
                $row['last_used_ip'] = $ip;
            }
            $changed = true;
            break;
        }
        unset($row);

        if ($changed) {
            self::save($rows);
        }
    }

    /** A live row by id, or null. Hash included; callers must not expose it. */
    public static function find(string $id): ?array
    {
        foreach (self::rows() as $row) {
            if (($row['id'] ?? '') === $id && empty($row['revoked_at'])) {
                return $row;
            }
        }
        return null;
    }

    /** Revoke by id. Returns false when no live token has that id. */
    public static function revoke(string $id): bool
    {
        $rows = self::rows();
        foreach ($rows as &$row) {
            if (($row['id'] ?? '') === $id && empty($row['revoked_at'])) {
                $row['revoked_at'] = time();
                unset($row);
                self::save($rows);
                if (\WPOS\Core\Edition::allows('site_mcp')) {
                    \WPOS\SiteMcp\OAuth\RefreshTokens::forgetToken($id);
                }
                return true;
            }
        }
        return false;
    }

    /** Revoke every live token — the panic button. Returns how many it stopped. */
    public static function revokeAll(): int
    {
        $rows = self::rows();
        $n = 0;
        foreach ($rows as &$row) {
            if (empty($row['revoked_at'])) {
                $row['revoked_at'] = time();
                $n++;
            }
        }
        unset($row);
        if ($n > 0) {
            self::save($rows);
            if (\WPOS\Core\Edition::allows('site_mcp')) {
                update_option(\WPOS\SiteMcp\OAuth\RefreshTokens::OPTION, [], false);
            }
        }
        return $n;
    }

    /**
     * Rows safe to show in the settings panel — everything but the hash.
     * Revoked rows older than 30 days are pruned on the way out.
     *
     * @return list<array<string,mixed>>
     */
    public static function listForDisplay(): array
    {
        $out = [];
        foreach (self::rows() as $row) {
            $revoked = (int) ($row['revoked_at'] ?? 0);
            if ($revoked && time() - $revoked > 30 * DAY_IN_SECONDS) {
                continue;
            }
            unset($row['hash']);
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b): int => ($b['created_at'] ?? 0) <=> ($a['created_at'] ?? 0));
        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function rows(): array
    {
        $rows = get_option(self::OPTION, []);
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /** @param list<array<string,mixed>> $rows */
    private static function live(array $rows): array
    {
        return array_values(array_filter($rows, static fn (array $r): bool => empty($r['revoked_at'])));
    }

    /** @param list<array<string,mixed>> $rows */
    private static function save(array $rows): void
    {
        // Keep the option small: drop revoked rows older than 30 days.
        $rows = array_values(array_filter($rows, static function (array $r): bool {
            $revoked = (int) ($r['revoked_at'] ?? 0);
            return !$revoked || time() - $revoked <= 30 * DAY_IN_SECONDS;
        }));
        update_option(self::OPTION, $rows, false);
    }

    private static function hash(string $token): string
    {
        // Salted with the site's own auth salt so a copied wp_options row is
        // not a usable credential list on another install.
        $salt = defined('AUTH_SALT') ? AUTH_SALT : '';
        return hash('sha256', $salt . '|' . $token);
    }

    /** Does a scope grant what a call needs? read < write < admin. */
    public static function scopeAllows(string $held, string $needed): bool
    {
        $rank = [self::SCOPE_READ => 0, self::SCOPE_WRITE => 1, self::SCOPE_ADMIN => 2];
        return ($rank[$held] ?? -1) >= ($rank[$needed] ?? 99);
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
