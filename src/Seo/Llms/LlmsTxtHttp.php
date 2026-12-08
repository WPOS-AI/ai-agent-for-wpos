<?php
/**
 * HTTP semantics of GET /llms.txt: content type, validators, caching, HEAD, 304.
 *
 * Pure: takes the request facts, returns status, headers and body, so the
 * handler stays a thin emitter and every header can be asserted without exit().
 *
 * @package WPOS\Seo\Llms
 */

namespace WPOS\Seo\Llms;

defined('ABSPATH') || exit;

final class LlmsTxtHttp
{
    public const CONTENT_TYPE = 'text/plain; charset=utf-8';
    public const MAX_AGE = 300;

    public static function etag(string $content): string
    {
        return '"' . substr(hash('sha256', $content), 0, 32) . '"';
    }

    /**
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function response(string $method, string $content, int $modified, string $ifNoneMatch = '', string $ifModifiedSince = ''): array
    {
        $method = strtoupper($method);
        if ($method !== 'GET' && $method !== 'HEAD') {
            return ['status' => 405, 'headers' => ['Allow' => 'GET, HEAD', 'X-Content-Type-Options' => 'nosniff'], 'body' => ''];
        }

        $etag = self::etag($content);
        $headers = [
            'Content-Type' => self::CONTENT_TYPE,
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'public, max-age=' . self::MAX_AGE,
            'ETag' => $etag,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $modified) . ' GMT',
        ];

        if (self::notModified($etag, $modified, $ifNoneMatch, $ifModifiedSince)) {
            return ['status' => 304, 'headers' => $headers, 'body' => ''];
        }

        $headers['Content-Length'] = (string) strlen($content);
        return ['status' => 200, 'headers' => $headers, 'body' => $method === 'HEAD' ? '' : $content];
    }

    private static function notModified(string $etag, int $modified, string $ifNoneMatch, string $ifModifiedSince): bool
    {
        if (trim($ifNoneMatch) !== '') {
            // If-None-Match wins over If-Modified-Since (RFC 9110 13.1.3); weak comparison.
            if (trim($ifNoneMatch) === '*') {
                return true;
            }
            foreach (explode(',', $ifNoneMatch) as $candidate) {
                $candidate = trim($candidate);
                if (strncmp($candidate, 'W/', 2) === 0) {
                    $candidate = substr($candidate, 2);
                }
                if ($candidate === $etag) {
                    return true;
                }
            }
            return false;
        }
        if (trim($ifModifiedSince) !== '') {
            $since = strtotime($ifModifiedSince);
            return $since !== false && $modified <= $since;
        }
        return false;
    }
}
