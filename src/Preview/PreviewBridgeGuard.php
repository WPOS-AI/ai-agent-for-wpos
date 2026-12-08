<?php
/**
 * Access control for the front-end preview bridge (assets/js/preview-bridge.js).
 *
 * The bridge executes click/type/scroll commands received over postMessage. It
 * used to load for anyone who appended ?wpos_preview_bridge=1 and accepted commands
 * from any origin, so any website could iframe a WPOS site and drive it (issue
 * #58). Three layers now apply:
 *
 *  1. Activation: the script is only enqueued for a signed-in user who can edit
 *     posts (editor-only; there is no signed-link path).
 *  2. Origin allow-list + per-page handshake token (handed to the script as
 *     config; the script only reveals the token to allow-listed parents).
 *  3. frame-ancestors, sent ONLY on bridge-active responses (?wpos_preview_bridge=1
 *     and an editor session) unless the site owner turns on the opt-in site-wide
 *     setting. Never on oEmbed (/embed/, ?embed=true) responses, and never when a
 *     CSP frame-ancestors / X-Frame-Options is already present. Best-effort: only
 *     header() calls made before wp_headers and headers already in the array are
 *     visible; rules added later (send_headers action, nginx/Apache) are not.
 */

declare(strict_types=1);

namespace WPOS\Preview;

defined('ABSPATH') || exit;

final class PreviewBridgeGuard
{
    public const QUERY_FLAG = 'wpos_preview_bridge';
    public const OPT_ORIGINS = 'wpos_preview_allowed_origins';
    /** Opt-in (default OFF): send frame-ancestors on every non-embed front-end response. */
    public const OPT_SITEWIDE = 'wpos_preview_frame_sitewide';

    /** WPOS app origins that legitimately frame a managed site. */
    private const APP_ORIGINS = ['https://app.wpos.ai', 'https://beta.app.wpos.ai'];
    private const LOCAL_ORIGINS = [
        'http://localhost:3000', 'http://localhost:3100', 'http://localhost:3101',
        'http://127.0.0.1:3000', 'http://127.0.0.1:3100', 'http://127.0.0.1:3101',
    ];

    /** Reduce a URL or origin to "scheme://host[:port]", or '' when unusable. */
    public static function normalizeOrigin($value): string
    {
        if (!is_string($value)) {
            return '';
        }
        $value = trim($value);
        if ($value === '' || $value === 'null' || strpos($value, '*') !== false) {
            return '';
        }
        $parts = wp_parse_url($value);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return '';
        }
        $host = strtolower($parts['host']);
        if (!preg_match('/^[a-z0-9.\-\[\]:]+$/', $host)) {
            return '';
        }
        $port = $parts['port'] ?? null;
        if ($port !== null && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
            $host .= ':' . (int) $port;
        }
        return $scheme . '://' . $host;
    }

    /** @return string[] normalized, de-duplicated origins allowed to frame / command the preview. */
    public static function allowedOrigins(): array
    {
        $raw = [];
        foreach (['home_url', 'site_url', 'admin_url'] as $fn) {
            if (function_exists($fn)) {
                $raw[] = $fn();
            }
        }
        $raw = array_merge($raw, self::APP_ORIGINS);

        $env = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';
        if ($env === 'local') {
            $raw = array_merge($raw, self::LOCAL_ORIGINS);
        }

        $configured = get_option(self::OPT_ORIGINS, '');
        if (is_string($configured)) {
            $configured = preg_split('/[\s,]+/', $configured) ?: [];
        }
        if (is_array($configured)) {
            $raw = array_merge($raw, $configured);
        }

        $filtered = apply_filters('wpos_preview_allowed_origins', $raw);
        if (!is_array($filtered)) {
            $filtered = $raw;
        }
        $out = [];
        foreach ($filtered as $o) {
            $n = self::normalizeOrigin($o);
            if ($n !== '') {
                $out[$n] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * Whether the bridge may run on this request. $query is $_GET-shaped.
     * Editor-only: an anonymous visitor appending the flag gets nothing.
     *
     * @param array<string,mixed> $query
     */
    public static function shouldActivate(array $query, bool $isAdminScreen, bool $canEdit): bool
    {
        if ($isAdminScreen || ($query[self::QUERY_FLAG] ?? '') !== '1') {
            return false;
        }
        return $canEdit;
    }

    /** Per-page-load secret; the script echoes it only to allow-listed parents. */
    public static function newSessionToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** @return array{token:string,origins:string[]} */
    public static function scriptConfig(?string $token = null): array
    {
        return ['token' => $token ?? self::newSessionToken(), 'origins' => self::allowedOrigins()];
    }

    public static function siteWideEnabled(): bool
    {
        $v = get_option(self::OPT_SITEWIDE, '0');
        $on = $v === '1' || $v === 1 || $v === true;
        return (bool) apply_filters('wpos_preview_frame_sitewide', $on);
    }

    /** True for oEmbed responses (/embed/ rewrites to embed=true; ?embed=true). */
    public static function isEmbedRequest(array $queryVars, array $get = []): bool
    {
        return !empty($queryVars['embed']) || !empty($get['embed']);
    }

    /**
     * wp_headers filter: add frame-ancestors only where it is wanted.
     *
     * Added when the bridge is active for this request, or when the site owner
     * enabled the site-wide opt-in. Embeds never get it; an existing CSP
     * frame-ancestors or X-Frame-Options (in $headers or $alreadySent) is respected.
     *
     * @param array<string,string> $headers
     * @param string[]             $alreadySent header lines already queued (headers_list())
     * @return array<string,string>
     */
    public static function filterHeaders($headers, array $alreadySent = [], bool $isAdminScreen = false, bool $bridgeActive = false, bool $isEmbed = false)
    {
        if (!is_array($headers) || $isAdminScreen || $isEmbed) {
            return $headers;
        }
        if (!$bridgeActive && !self::siteWideEnabled()) {
            return $headers;
        }
        foreach ($alreadySent as $line) {
            if (preg_match('/^(content-security-policy(-report-only)?|x-frame-options)\s*:/i', (string) $line)) {
                return $headers; // the host / another plugin owns framing policy
            }
        }
        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string) $name, 'X-Frame-Options') === 0) {
                return $headers;
            }
        }
        $directive = "frame-ancestors 'self'";
        $origins = self::allowedOrigins();
        if ($origins) {
            $directive .= ' ' . implode(' ', $origins);
        }
        foreach (array_keys($headers) as $name) {
            if (strcasecmp((string) $name, 'Content-Security-Policy') === 0) {
                if (stripos((string) $headers[$name], 'frame-ancestors') !== false) {
                    return $headers;
                }
                $headers[$name] = rtrim((string) $headers[$name], "; ") . '; ' . $directive;
                return $headers;
            }
        }
        // No X-Frame-Options fallback: it cannot list the WPOS app origins, and
        // browsers that support frame-ancestors ignore it anyway.
        $headers['Content-Security-Policy'] = $directive;
        return $headers;
    }
}
