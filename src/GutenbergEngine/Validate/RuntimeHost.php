<?php
/**
 * The chat SPA path of the editor runtime (02 §5.3 driver 2): while an administrator has wp-admin open,
 * assets/gutenberg-engine/runtime-host.js runs runtime jobs nobody else ran in a hidden same-origin iframe
 * and writes the results back through the gb_* REST routes with the administrator's cookie and REST nonce.
 *
 * - EditorBridge::job() offers every job it mints (offer()); the entry lives in one short transient list
 *   (at most MAX_PENDING entries of at most MAX_ENTRY_BYTES, each until its token expires).
 * - The runtime page forgets the entry when it spends the job's token (forget(), RuntimeScreen::serve()), so a
 *   job the backend browser already ran in the same run is never claimed.
 * - The host polls admin-ajax.php?action=wpos_gb_runtime_claim. An entry becomes claimable GRACE seconds
 *   after it was minted (the backend browser runs jobs inside the run that minted them, 02 §5.4), and a
 *   claim removes it, so one job is run by one host.
 * - Claims need CAPABILITY (the runtime's write-backs reach templates and parts too, and calls carry draft
 *   markup) and the host nonce; the host is enqueued only for such users while the engine flag is on.
 * - recordUse() / lastUse() are the store of gb_status runtime.last_used_at / last_used_via (02 §5.4, GB-STATUS
 *   gap 57), written by whoever accepts a job result (GB-VALIDATE / GB-MATERIALIZE).
 *
 * Nothing here runs a browser or waits for one. Owner: GB-BRIDGE-CLIENT. Spec: 02 §5.3-§5.4.
 *
 * @package WPOS\GutenbergEngine\Validate
 */

namespace WPOS\GutenbergEngine\Validate;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Engine;

final class RuntimeHost
{
    public const HANDLE = 'wpos-gb-runtime-host';
    public const CLAIM_ACTION = 'wpos_gb_runtime_claim';
    public const NONCE = 'wpos_gb_runtime_host';
    public const PENDING = 'wpos_gb_runtime_pending';
    public const LAST_USED = 'wpos_gb_runtime_last_used';
    public const CAPABILITY = 'edit_theme_options';
    public const GRACE = 15;
    public const POLL_MS = 10000;
    public const MAX_PENDING = 10;
    public const MAX_ENTRY_BYTES = 262144;
    /** gb_status runtime.last_used_via values (gb_status contract), plus `other` (reported as null). */
    public const VIA = ['server_browser', 'spa', 'ci', 'other'];

    /** Hook the host script and its claim endpoint (from RuntimeScreen::register()). */
    public static function register(): void
    {
        add_action('admin_enqueue_scripts', [self::class, 'enqueue']);
        add_action('wp_ajax_' . self::CLAIM_ACTION, [self::class, 'ajaxClaim']);
    }

    /** admin_enqueue_scripts: the host for administrators while the engine flag is on. */
    public static function enqueue(): void
    {
        if (!Engine::enabled() || !current_user_can(self::CAPABILITY) || !defined('WPOS_URL')) {
            return;
        }
        wp_enqueue_script(self::HANDLE, WPOS_URL . 'assets/gutenberg-engine/runtime-host.js', [], defined('WPOS_VERSION') ? WPOS_VERSION : null, true);
        wp_add_inline_script(self::HANDLE, 'window.wposGbRuntimeHostConfig = ' . wp_json_encode([
            'ajaxUrl'   => admin_url('admin-ajax.php'),
            'action'    => self::CLAIM_ACTION,
            'nonce'     => wp_create_nonce(self::NONCE),
            // wp-includes/rest-api.php rest_url(); the gb routes take the cookie with X-WP-Nonce (wp_rest).
            'restUrl'   => rest_url(\WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gb/'),
            'restNonce' => wp_create_nonce('wp_rest'),
            'pollMs'    => self::POLL_MS,
            'timeoutMs' => EditorBridge::TIMEOUT_MS,
            'protocol'  => EditorBridge::PROTOCOL,
        ], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES) . ';', 'before');
    }

    /**
     * Keep a minted job for the SPA host: {doc, base_hash, runtime, token_hash, expires_in}. Entries too big to
     * keep are not offered (the backend browser can still run them).
     *
     * @param array<string,mixed> $entry
     */
    public static function offer(array $entry, ?int $now = null): void
    {
        if (!function_exists('get_transient') || !is_string($entry['token_hash'] ?? null)) {
            return;
        }
        $now = $now ?? time();
        $life = max(1, (int) ($entry['expires_in'] ?? 0));
        $row = [
            'doc'        => (string) ($entry['doc'] ?? ''),
            'base_hash'  => (string) ($entry['base_hash'] ?? ''),
            'runtime'    => $entry['runtime'] ?? null,
            'token_hash' => $entry['token_hash'],
            'created'    => $now,
            'expires'    => $now + $life,
        ];
        $bytes = function_exists('wp_json_encode') ? wp_json_encode($row) : json_encode($row);
        if (!is_array($row['runtime']) || !is_string($bytes) || strlen($bytes) > self::MAX_ENTRY_BYTES) {
            return;
        }
        $list = self::live($now);
        $list[] = $row;
        $list = array_slice($list, -self::MAX_PENDING);
        set_transient(self::PENDING, $list, $life + 60);
    }

    /** Drop the entry of a spent token. */
    public static function forget(string $tokenHash, ?int $now = null): void
    {
        if (!function_exists('get_transient')) {
            return;
        }
        $list = self::live($now ?? time());
        $kept = array_values(array_filter($list, static fn (array $r): bool => !hash_equals((string) $r['token_hash'], $tokenHash)));
        self::store($kept);
    }

    /**
     * Take the oldest claimable entry ({doc, base_hash, runtime}), or null.
     *
     * @return array{doc:string,base_hash:string,runtime:array<string,mixed>}|null
     */
    public static function claim(?int $now = null): ?array
    {
        $now = $now ?? time();
        $list = self::live($now);
        foreach ($list as $i => $row) {
            if ($row['created'] + self::GRACE <= $now) {
                array_splice($list, $i, 1);
                self::store($list);
                return ['doc' => $row['doc'], 'base_hash' => $row['base_hash'], 'runtime' => $row['runtime']];
            }
        }
        return null;
    }

    /** wp_ajax_wpos_gb_runtime_claim: {job: entry|null}. */
    public static function ajaxClaim(): void
    {
        // wp-includes/pluggable.php check_ajax_referer() dies with -1 / 403 on a bad nonce.
        check_ajax_referer(self::NONCE, 'nonce');
        if (!Engine::enabled() || !current_user_can(self::CAPABILITY)) {
            wp_send_json_error(['code' => 'gb_forbidden'], 403);
        }
        nocache_headers();
        wp_send_json_success(['job' => self::claim()]);
    }

    /** Who is calling the engine now (via()): set by a door for one call, null = not known. */
    private static ?string $door = null;

    /**
     * Run $fn with via() answering $via (the REST door: `spa` for a cookie + REST nonce request,
     * `server_browser` for the backend's MCP key). The previous value is restored.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function as(string $via, callable $fn)
    {
        $previous = self::$door;
        self::$door = in_array($via, self::VIA, true) ? $via : 'other';
        try {
            return $fn();
        } finally {
            self::$door = $previous;
        }
    }

    /**
     * The `via` of a result accepted now: what the door set (as()), else `server_browser` (the site MCP door and the
     * Abilities API are reached with the backend's key or in-process; the SPA host always posts to REST).
     */
    public static function via(): string
    {
        return self::$door ?? 'server_browser';
    }

    /** Record an accepted job result (gb_status runtime.last_used_at / last_used_via). */
    public static function recordUse(string $via, ?int $now = null): void
    {
        if (!function_exists('update_option')) {
            return;
        }
        $via = in_array($via, self::VIA, true) ? $via : 'other';
        update_option(self::LAST_USED, ['at' => gmdate('c', $now ?? time()), 'via' => $via], false);
    }

    /** @return array{at:string,via:string}|null */
    public static function lastUse(): ?array
    {
        $v = function_exists('get_option') ? get_option(self::LAST_USED, null) : null;
        return is_array($v) && is_string($v['at'] ?? null) && is_string($v['via'] ?? null) ? ['at' => $v['at'], 'via' => $v['via']] : null;
    }

    /** @return list<array<string,mixed>> the unexpired entries */
    private static function live(int $now): array
    {
        $list = get_transient(self::PENDING);
        if (!is_array($list)) {
            return [];
        }
        return array_values(array_filter($list, static fn ($r): bool => is_array($r)
            && is_string($r['token_hash'] ?? null) && is_int($r['created'] ?? null) && is_int($r['expires'] ?? null)
            && $r['expires'] > $now));
    }

    /** @param list<array<string,mixed>> $list */
    private static function store(array $list): void
    {
        if ($list === []) {
            delete_transient(self::PENDING);
            return;
        }
        $life = max(60, max(array_map(static fn (array $r): int => $r['expires'], $list)) - time() + 60);
        set_transient(self::PENDING, $list, $life);
    }
}
