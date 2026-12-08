<?php
/**
 * Removes data-source credentials from widget config before it is shown to a
 * caller who has no business holding them.
 *
 * A widget's data-source config carries live secrets (a REST source's
 * auth_password, auth_token, api_key, an Authorization header, ...) stored in
 * clear text, and a widget READ used to return them verbatim. A read-scope MCP
 * token can read every widget, so it could lift the site's third-party
 * credentials with a plain wpos_get_widget. Only a caller who can also change
 * data sources (admin scope, a signed-in administrator, the backend's own key)
 * gets the config as stored.
 *
 * @package WPOS\DataSource
 */

namespace WPOS\DataSource;

defined('ABSPATH') || exit;

use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;

final class CredentialRedactor
{
    /** Marker key listing what was removed, so a client can tell "no secret" from "hidden". */
    public const MARKER = '_redacted';

    /**
     * Config keys whose value is a secret, compared case-insensitively with
     * separators ignored (auth_token, authToken and Auth-Token are one key).
     */
    private const SECRET_KEYS = [
        'authpassword', 'authtoken', 'apikey', 'password', 'passwd', 'token', 'accesstoken',
        'refreshtoken', 'bearertoken', 'secret', 'clientsecret', 'apisecret', 'privatekey',
        'authorization', 'cookie',
        // The account name half of a Basic-auth pair, and the request body of a
        // POST/PUT source: a body routinely carries the credentials themselves
        // (client_secret, grant payloads) and there is no telling which part, so
        // it is withheld whole.
        'authusername', 'body',
    ];

    /**
     * Fragments that mark a header name or a query parameter name (normalised)
     * as a secret. Deliberately a substring test: these names are whatever the
     * remote API chose (x-amz-security-token, client_key, sig), so an exact list
     * always misses one. Over-redacting a harmless parameter costs nothing here.
     */
    private const SECRET_NAME_FRAGMENTS = ['key', 'token', 'secret', 'password', 'passwd', 'auth', 'sig', 'credential', 'cookie', 'session'];

    /**
     * Should the current caller get credentials redacted?
     *
     * Only an MCP-token caller below admin scope is redacted (that is the
     * "read scope token" of the finding, and write scope needs no secrets to do
     * its job either). REST calls from a signed-in administrator or with the
     * backend's key are not MCP-token calls and keep the stored config.
     */
    public static function appliesToCurrentCaller(): bool
    {
        return RequestContext::isSet()
            && !AccessTokens::scopeAllows(RequestContext::scope(), AccessTokens::SCOPE_ADMIN);
    }

    /**
     * Redact a whole widget config (`['controls' => ..., 'data_source' => ...]`),
     * or a data-source config on its own, when the caller must not see secrets.
     *
     * @param mixed $config
     * @return mixed
     */
    public static function forCurrentCaller($config)
    {
        if (!is_array($config) || !self::appliesToCurrentCaller()) {
            return $config;
        }

        if (array_key_exists('data_source', $config)) {
            if (is_array($config['data_source'])) {
                $config['data_source'] = self::redact($config['data_source']);
            }

            return $config;
        }

        return self::redact($config);
    }

    /**
     * Redact unconditionally: every secret-named key at any depth, secret
     * header values, and secret query parameters in URLs.
     *
     * @param array<mixed> $config
     * @return array<mixed>
     */
    public static function redact(array $config): array
    {
        $removed = [];
        $clean = self::walk($config, '', $removed);

        if ($removed !== []) {
            $clean[self::MARKER] = array_values(array_unique($removed));
        }

        return $clean;
    }

    /**
     * @param array<mixed> $node
     * @param string[]     $removed Paths of removed values, filled in
     * @return array<mixed>
     */
    private static function walk(array $node, string $path, array &$removed): array
    {
        $out = [];

        foreach ($node as $key => $value) {
            $here = $path === '' ? (string) $key : $path . '.' . $key;
            $norm = self::normalise((string) $key);

            if (in_array($norm, self::SECRET_KEYS, true) && (is_scalar($value) || is_array($value))) {
                if ($value !== '' && $value !== null && $value !== []) {
                    $removed[] = $here;
                }
                continue;
            }

            if ($norm === 'headers') {
                $out[$key] = self::redactHeaders($value, $here, $removed);
                continue;
            }

            if ($norm === 'queryparams') {
                $out[$key] = self::redactQueryParams($value, $here, $removed);
                continue;
            }

            if (is_array($value)) {
                $out[$key] = self::walk($value, $here, $removed);
                continue;
            }

            if (is_string($value) && in_array($norm, ['endpoint', 'url', 'baseurl'], true)) {
                $out[$key] = self::redactUrl($value, $here, $removed);
                continue;
            }

            $out[$key] = $value;
        }

        return $out;
    }

    /**
     * Headers arrive as an array ['Name' => 'value'] or the editor's
     * "Name: value" per line string.
     *
     * @param mixed    $headers
     * @param string[] $removed
     * @return mixed
     */
    private static function redactHeaders($headers, string $path, array &$removed)
    {
        if (is_array($headers)) {
            $out = [];
            foreach ($headers as $name => $value) {
                if (is_string($name) && self::looksSecret($name)) {
                    $removed[] = $path . '.' . $name;
                    continue;
                }
                $out[$name] = $value;
            }

            return $out;
        }

        if (!is_string($headers)) {
            return $headers;
        }

        $lines = preg_split('/\r\n|\r|\n/', $headers) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false && self::looksSecret(substr($line, 0, $colon))) {
                $removed[] = $path . '.' . trim(substr($line, 0, $colon));
                continue;
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }

    /**
     * The extra query parameters of a source: an array, or a "a=1&b=2" string.
     * Secret-named parameters are dropped, the rest kept.
     *
     * @param mixed    $params
     * @param string[] $removed
     * @return mixed
     */
    private static function redactQueryParams($params, string $path, array &$removed)
    {
        if (is_array($params)) {
            $out = [];
            foreach ($params as $name => $value) {
                if (is_string($name) && self::looksSecret($name)) {
                    $removed[] = $path . '.' . $name;
                    continue;
                }
                $out[$name] = $value;
            }

            return $out;
        }

        if (!is_string($params) || $params === '') {
            return $params;
        }

        $kept = [];
        foreach (preg_split('/[&\r\n]+/', $params) ?: [] as $pair) {
            $name = urldecode((string) strtok($pair, '='));
            if ($pair !== '' && self::looksSecret($name)) {
                $removed[] = $path . '.' . $name;
                continue;
            }
            $kept[] = $pair;
        }

        return implode('&', $kept);
    }

    /**
     * Clean an endpoint URL: drop `user:pass@` userinfo (Basic auth written into
     * the URL) and secret-named query parameters, keep the rest.
     *
     * @param string[] $removed
     */
    private static function redactUrl(string $url, string $path, array &$removed): string
    {
        // scheme://userinfo@host -> scheme://host. The userinfo ends at the LAST
        // '@' before the first '/', '?' or '#', so a '@' inside the password
        // (or a "user@example.com" login) cannot leave a fragment behind.
        if (preg_match('#^([A-Za-z][A-Za-z0-9+.\-]*://)([^/?\#]*)@([^@/?\#]*)(.*)$#s', $url, $m)) {
            $removed[] = $path . '@userinfo';
            $url = $m[1] . $m[3] . $m[4];
        }

        $q = strpos($url, '?');
        if ($q === false) {
            return $url;
        }

        $base = substr($url, 0, $q);
        $fragment = '';
        $query = substr($url, $q + 1);
        $hash = strpos($query, '#');
        if ($hash !== false) {
            $fragment = substr($query, $hash);
            $query = substr($query, 0, $hash);
        }

        $kept = [];
        foreach (explode('&', $query) as $pair) {
            $name = urldecode((string) strtok($pair, '='));
            if (self::looksSecret($name)) {
                $removed[] = $path . '?' . $name;
                continue;
            }
            $kept[] = $pair;
        }

        return $base . ($kept === [] ? '' : '?' . implode('&', $kept)) . $fragment;
    }

    private static function looksSecret(string $name): bool
    {
        $norm = self::normalise($name);
        if ($norm === '') {
            return false;
        }
        foreach (self::SECRET_NAME_FRAGMENTS as $fragment) {
            if (strpos($norm, $fragment) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function normalise(string $key): string
    {
        return strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $key));
    }
}
