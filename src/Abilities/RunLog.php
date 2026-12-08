<?php
/**
 * The last few ability runs, for the Abilities page.
 *
 * A ring of at most 50 entries in one option: who ran what, whether it
 * worked, how long it took. Enough to answer "did the agent actually use
 * this?" and "why did it fail?" without a table or a log file. Inputs and
 * results are never stored — an ability's input can carry anything.
 *
 * @package WPOS\Abilities
 */

namespace WPOS\Abilities;

defined('ABSPATH') || exit;

final class RunLog
{
    public const OPTION = 'wpos_abilities_runs';
    public const MAX = 50;

    /**
     * @param string $caller 'site-mcp', 'backend', 'spa' or 'wp-cli'
     */
    public static function record(string $name, string $caller, bool $ok, int $tookMs, ?string $errorCode = null, ?string $errorMessage = null): void
    {
        $rows = self::rows();
        array_unshift($rows, [
            'name'    => $name,
            'caller'  => $caller,
            'ok'      => $ok,
            'took_ms' => max(0, $tookMs),
            'at'      => time(),
            'error'   => $ok ? null : array_filter([
                'code'    => $errorCode,
                'message' => $errorMessage !== null ? self::truncate($errorMessage, 200) : null,
            ]),
        ]);
        $rows = array_slice($rows, 0, self::MAX);

        update_option(self::OPTION, $rows, false);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function rows(): array
    {
        $rows = get_option(self::OPTION, []);

        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * Per-ability rollup: runs, failures, last run.
     *
     * @return array<string, array{runs:int, failures:int, last_at:int, last_ok:bool}>
     */
    public static function stats(): array
    {
        $stats = [];
        foreach (self::rows() as $row) {
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            if (!isset($stats[$name])) {
                $stats[$name] = ['runs' => 0, 'failures' => 0, 'last_at' => (int) ($row['at'] ?? 0), 'last_ok' => (bool) ($row['ok'] ?? false)];
            }
            $stats[$name]['runs']++;
            if (empty($row['ok'])) {
                $stats[$name]['failures']++;
            }
        }

        return $stats;
    }

    public static function clear(): void
    {
        delete_option(self::OPTION);
    }

    /** Who is calling, from the request. */
    public static function caller(): string
    {
        if (class_exists(\WPOS\SiteMcp\RequestContext::class) && \WPOS\SiteMcp\RequestContext::isSet()) {
            return 'site-mcp';
        }
        if (defined('WP_CLI') && WP_CLI) {
            return 'wp-cli';
        }
        if (isset($_SERVER['HTTP_X_MCP_API_KEY']) && $_SERVER['HTTP_X_MCP_API_KEY'] !== '') {
            return 'backend';
        }

        return is_user_logged_in() ? 'spa' : 'unknown';
    }

    private static function truncate(string $text, int $max): string
    {
        return (function_exists('mb_strlen') ? mb_strlen($text) : strlen($text)) <= $max
            ? $text
            : rtrim(function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max)) . '…';
    }
}
