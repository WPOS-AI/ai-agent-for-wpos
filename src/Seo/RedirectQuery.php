<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

/**
 * Carries the visitor's query string (utm_*, gclid, ...) across a WPOS redirect.
 *
 * Redirects match on the request path only, so before PG-088 `/go/x?utm_source=a`
 * landed on the stored target with the query dropped. Pure string work (no WP
 * calls) so it is unit-testable.
 *
 * What is forwarded (forward()):
 *   - same-site target: the whole incoming query;
 *   - external target: only campaign keys (utm_*, gclid, fbclid, msclkid,
 *     ref_page, ref_cta), so visitor params such as email=, token= or s= never
 *     reach a third-party domain; the whole query only with $forwardAll
 *     (the `redirect_forward_all_query` SEO setting);
 *   - a target ending in a bare "?" forwards nothing.
 *
 * Classification runs on the string that will actually be sent: control
 * characters and %0d/%0a are removed and backslashes become "/" (normalizeTarget(),
 * also applied when a redirect is saved), then characters esc_url_raw() /
 * wp_sanitize_redirect() would drop are dropped too, so "/<TAB>/evil.com" or
 * "/^/evil.com" cannot be classified same-site and then sanitised into
 * "//evil.com".
 */
final class RedirectQuery
{
    /** Keys forwarded to external targets (matched case-insensitively), plus any utm_* key. */
    public const TRACKING_KEYS = ['gclid', 'fbclid', 'msclkid', 'ref_page', 'ref_cta'];

    /**
     * The URL to send the visitor to: the stored target with the allowed part of
     * the incoming query merged in (see the class doc for the policy).
     */
    public static function forward(string $storedTarget, string $incomingQuery, string $homeUrl, bool $forwardAll = false): string
    {
        if (self::optsOut($storedTarget)) {
            return $storedTarget;
        }
        if (!$forwardAll && !self::isSameSite($storedTarget, $homeUrl)) {
            $incomingQuery = self::trackingOnly($incomingQuery);
        }
        return self::merge($storedTarget, $incomingQuery);
    }

    /**
     * Whether a stored target points at this site: a root-relative path ("/x",
     * not the protocol-relative "//host"), or an absolute URL whose host is the
     * home URL's host (case-insensitive, port included). Anything else, including
     * a target that cannot be parsed, counts as external.
     */
    public static function isSameSite(string $target, string $homeUrl): bool
    {
        $sent = self::sendable($target);
        if ($sent === '' || $sent[0] === '?' || $sent[0] === '#') {
            return true;
        }
        if ($sent[0] === '/') {
            // Root-relative only if neither the sent form nor its fully
            // percent-decoded form starts with "//" (or "/\"), so an
            // intermediary that decodes "/%2F/evil.com" or "/%09/evil.com"
            // cannot turn it into a protocol-relative URL either.
            $decoded = $sent;
            for ($i = 0; $i < 5; $i++) {
                $next = self::sendable(rawurldecode($decoded));
                if ($next === $decoded) {
                    break;
                }
                $decoded = $next;
            }
            if (!self::protocolRelative($sent) && !self::protocolRelative($decoded)) {
                return true;
            }
        }
        $host = self::hostOf($sent);
        $home = self::hostOf(self::sendable($homeUrl));
        return $host !== '' && $home !== '' && $host === $home;
    }

    /**
     * A stored redirect target in the form it should be stored and sent:
     * ASCII control characters (tab, CR, LF, NUL, ...) and encoded CR/LF/NUL
     * removed, surrounding whitespace trimmed, inner spaces encoded as %20 and
     * backslashes turned into "/" (browsers read "\" as "/" in http(s) URLs).
     * Repeated until stable, so "%0%0aa" cannot reassemble into "%0a".
     */
    public static function normalizeTarget(string $target): string
    {
        for ($i = 0; $i < 10; $i++) {
            $next = preg_replace('/[\x00-\x1F\x7F]+/', '', $target) ?? '';
            $next = str_ireplace(['%0d', '%0a', '%00'], '', trim($next));
            $next = str_replace(['\\', ' '], ['/', '%20'], $next);
            if ($next === $target) {
                break;
            }
            $target = $next;
        }
        return $target;
    }

    /**
     * normalizeTarget() plus what esc_url_raw() and wp_redirect()'s
     * wp_sanitize_redirect() do to the remaining characters: non-ASCII bytes are
     * percent-encoded and anything outside wp_sanitize_redirect's allowed set
     * ("$", "|", "'", "^", "<", ...) is dropped. Used for classification only.
     */
    private static function sendable(string $target): string
    {
        for ($i = 0; $i < 10; $i++) {
            $next = self::normalizeTarget($target);
            $next = preg_replace_callback('/[\x80-\xFF]/', static fn ($m) => '%' . strtoupper(bin2hex($m[0])), $next) ?? '';
            $next = preg_replace('|[^a-z0-9\-~+_.?#=&;,/:%!*\[\]()@]|i', '', $next) ?? '';
            if ($next === $target) {
                break;
            }
            $target = $next;
        }
        return $target;
    }

    private static function protocolRelative(string $path): bool
    {
        return isset($path[1]) && $path[0] === '/' && ($path[1] === '/' || $path[1] === '\\');
    }

    /** The incoming query reduced to the campaign keys forwarded to external targets. */
    public static function trackingOnly(string $query): string
    {
        $keep = [];
        foreach (self::pairs(ltrim($query, '?')) as $pair) {
            $key = strtolower(self::key($pair));
            if (strncmp($key, 'utm_', 4) === 0 || in_array($key, self::TRACKING_KEYS, true)) {
                $keep[] = $pair;
            }
        }
        return implode('&', $keep);
    }

    /**
     * Whether the stored target opts out of query forwarding. Same convention as
     * mod_rewrite: a target ending in a bare "?" discards the incoming query.
     */
    public static function optsOut(string $storedTarget): bool
    {
        return substr(rtrim($storedTarget), -1) === '?';
    }

    /**
     * Merge the incoming query into the target URL. The target's own parameters
     * win on a key clash; incoming pairs are kept byte-for-byte (no re-encoding).
     * A target fragment stays at the end.
     */
    public static function merge(string $target, string $incomingQuery): string
    {
        $incomingQuery = ltrim($incomingQuery, '?');
        if ($incomingQuery === '') {
            return $target;
        }

        $fragment = '';
        $hashPos = strpos($target, '#');
        if ($hashPos !== false) {
            $fragment = substr($target, $hashPos);
            $target = substr($target, 0, $hashPos);
        }

        $base = $target;
        $targetQuery = '';
        $qPos = strpos($target, '?');
        if ($qPos !== false) {
            $base = substr($target, 0, $qPos);
            $targetQuery = substr($target, $qPos + 1);
        }

        $targetPairs = self::pairs($targetQuery);
        $targetKeys = [];
        foreach ($targetPairs as $pair) {
            $targetKeys[self::key($pair)] = true;
        }

        $merged = $targetPairs;
        foreach (self::pairs($incomingQuery) as $pair) {
            if (!isset($targetKeys[self::key($pair)])) {
                $merged[] = $pair;
            }
        }

        return $base . ($merged ? '?' . implode('&', $merged) : '') . $fragment;
    }

    /** Lower-cased "host[:port]" of an absolute or protocol-relative URL, else ''. */
    private static function hostOf(string $url): string
    {
        $parts = wp_parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    /** @return list<string> non-empty raw "k=v" pairs */
    private static function pairs(string $query): array
    {
        return array_values(array_filter(explode('&', $query), static fn ($p) => $p !== ''));
    }

    private static function key(string $pair): string
    {
        $eq = strpos($pair, '=');
        return rawurldecode(str_replace('+', ' ', $eq === false ? $pair : substr($pair, 0, $eq)));
    }
}
