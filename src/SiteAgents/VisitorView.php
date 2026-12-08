<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * A page of this site exactly as a given visitor sees it.
 *
 * A loopback GET, logged out or with a 2-minute login for that user that is
 * created and destroyed on the server (the cookie never leaves it). Every
 * plugin's own access logic runs as on a real visit: LMS enrolment redirects,
 * membership walls, "log in to continue" teasers, drip schedules. That makes it
 * the one access check that works for any plugin, which is why both the public
 * search index (as a logged-out visitor) and the "page" skill tool use it.
 */
final class VisitorView
{
    /**
     * Query argument that makes each read a URL no page cache has stored (PG-099).
     *
     * A CDN or host page cache (Cloudflare, WP Engine) ignores the request's
     * Cache-Control: no-cache and answers the public URL from memory, so a re-read
     * queued after an edit learned the page as it was before. Every cache keys on
     * the query string, so a unique value is always a miss and the page is rendered
     * by WordPress. Rendering the post in-process instead would skip what the
     * loopback exists for (each plugin's own redirects, walls and teasers run as on
     * a real visit) and would run a full theme render inside cron or a REST call.
     */
    public const READ_ARG = 'wpos_agent_read';

    public static function init(): void
    {
        // The busted copy must not be stored either: one entry per read would fill the cache.
        add_action('send_headers', [self::class, 'noStoreAgentRead']);
        // Yoast's "remove unregistered URL parameters" would 301 the read to the bare URL.
        add_filter('Yoast\\WP\\SEO\\allowlist_permalink_vars', [self::class, 'allowReadArg']);
    }

    /** Is this request one of our own cache-busted reads? */
    public static function isAgentRead(): bool
    {
        return !empty($_SERVER['HTTP_X_WPOS_AGENT_READ']) && isset($_GET[self::READ_ARG]);
    }

    /** A cache-busted read is answered as uncacheable, for the host cache and any CDN in front. */
    public static function noStoreAgentRead(): void
    {
        if (!self::isAgentRead()) {
            return;
        }
        if (function_exists('nocache_headers') && !headers_sent()) {
            nocache_headers();
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
    }

    /**
     * @param mixed $vars
     * @return mixed
     */
    public static function allowReadArg($vars)
    {
        if (is_array($vars) && !in_array(self::READ_ARG, $vars, true)) {
            $vars[] = self::READ_ARG;
        }
        return $vars;
    }

    /** $url with a fresh READ_ARG, so no page cache can answer it. */
    public static function bustedUrl(string $url): string
    {
        return add_query_arg(self::READ_ARG, strtolower(wp_generate_password(12, false)), $url);
    }

    /**
     * @return array{ok:bool,code?:string,locked?:bool,redirect?:string,status?:int,title?:string,text?:string,url?:string}
     */
    public static function fetch(string $url, int $userId = 0): array
    {
        $target = self::sameSiteUrl($url);
        if (!$target) {
            return ['ok' => false, 'code' => 'invalid_url'];
        }
        $cookies = [];
        $token = '';
        if ($userId > 0) {
            $cookie = wp_generate_auth_cookie($userId, time() + 120, 'logged_in');
            $token = (string) (wp_parse_auth_cookie($cookie, 'logged_in')['token'] ?? '');
            $cookies[] = new \WP_Http_Cookie(['name' => LOGGED_IN_COOKIE, 'value' => $cookie]);
        }
        $args = [
            'timeout'     => 10,
            'redirection' => 0,
            'cookies'     => $cookies,
            'headers'     => array_filter(['Host' => self::loopbackHost(), 'X-WPOS-Agent-Read' => '1', 'Cache-Control' => 'no-cache']),
            'sslverify'   => false, // our own site
        ];
        // Past any page cache (PG-099): a URL with a unique argument is never a hit.
        $response = wp_remote_get(self::loopbackUrl(self::bustedUrl($target)), $args);
        if (!is_wp_error($response) && self::redirectsToBareUrl($response, $target)) {
            // Something (an SEO or "clean URLs" plugin) strips unknown arguments with a
            // redirect to this very page: read it as before rather than call it locked.
            $response = wp_remote_get(self::loopbackUrl($target), $args);
        }
        if ($token !== '') {
            \WP_Session_Tokens::get_instance($userId)->destroy($token);
        }
        if (is_wp_error($response)) {
            return ['ok' => false, 'code' => 'loopback_failed'];
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status >= 300 && $status < 400) {
            return ['ok' => true, 'locked' => true, 'status' => $status, 'redirect' => wp_make_link_relative((string) wp_remote_retrieve_header($response, 'location'))];
        }
        if ($status >= 400) {
            return ['ok' => true, 'locked' => true, 'status' => $status, 'redirect' => ''];
        }
        [$title, $text] = self::mainText((string) wp_remote_retrieve_body($response));
        return ['ok' => true, 'locked' => false, 'status' => $status, 'url' => $target, 'title' => $title, 'text' => $text];
    }

    /**
     * Submit a form on a page of this site as the visitor would: load the page
     * with their login, take the form exactly as rendered for them (hidden
     * fields, nonces, defaults), set the given fields, and post it back with
     * the same cookies. The plugin behind the form runs all its own checks.
     *
     * $match picks the form: text in its id, class, action or submit button.
     * Only the visitor's own session is used; nothing runs with more rights
     * than they have.
     *
     * @return array{ok:bool,code?:string,status?:int,redirect?:string,message?:string,fields_sent?:array}
     */
    /**
     * $values fill fields the form already has (others are ignored: an argument
     * that is only there for the confirm card never reaches the form); $extra is
     * always sent (explicitly mapped fields).
     */
    public static function submitForm(string $url, int $userId, string $match, array $values, bool $submit = true, array $extra = [], string $successText = ''): array
    {
        $target = self::sameSiteUrl($url);
        if (!$target) {
            return ['ok' => false, 'code' => 'invalid_url'];
        }
        $cookies = [];
        $token = '';
        if ($userId > 0) {
            $cookie = wp_generate_auth_cookie($userId, time() + 120, 'logged_in');
            $token = (string) (wp_parse_auth_cookie($cookie, 'logged_in')['token'] ?? '');
            $cookies[LOGGED_IN_COOKIE] = $cookie;
        }
        try {
            $page = self::request('GET', $target, $cookies);
            if (is_wp_error($page)) {
                return ['ok' => false, 'code' => 'loopback_failed'];
            }
            $status = (int) wp_remote_retrieve_response_code($page);
            if ($status >= 300) {
                return ['ok' => false, 'code' => 'no_access', 'status' => $status, 'message' => 'This visitor cannot open the page with that form.'];
            }
            $cookies = self::mergeCookies($cookies, $page);
            $form = self::findForm((string) wp_remote_retrieve_body($page), $match);
            if (!$form) {
                return ['ok' => false, 'code' => 'form_not_found', 'message' => 'That form is not on the page for this visitor (it may already be done, or not offered to them).'];
            }
            foreach ($values as $name => $value) {
                if (is_scalar($value) && array_key_exists((string) $name, $form['fields'])) {
                    $form['fields'][(string) $name] = (string) $value;
                }
            }
            foreach ($extra as $name => $value) {
                if (is_scalar($value)) {
                    $form['fields'][(string) $name] = (string) $value;
                }
            }
            $action = $form['action'] === '' ? $target : (str_starts_with($form['action'], 'http') ? $form['action'] : home_url($form['action']));
            if (!self::sameSiteUrl($action) && !self::isAdminHandler($action)) {
                return ['ok' => false, 'code' => 'form_off_site', 'message' => 'That form sends to another website.'];
            }
            if (!$submit) {
                // Dry run: what would be sent (nonce values hidden).
                $shown = [];
                foreach ($form['fields'] as $k => $v) {
                    $shown[$k] = preg_match('/nonce|token|_wp_http_referer/i', (string) $k) ? '(set by the site)' : $v;
                }
                return ['ok' => true, 'status' => 0, 'dry_run' => true, 'method' => $form['method'], 'action' => wp_make_link_relative($action), 'fields_sent' => $shown];
            }
            $res = self::request($form['method'], $action, $cookies, $form['fields']);
            if (is_wp_error($res)) {
                return ['ok' => false, 'code' => 'loopback_failed'];
            }
            $code = (int) wp_remote_retrieve_response_code($res);
            $redirect = $code >= 300 && $code < 400 ? (string) wp_remote_retrieve_header($res, 'location') : '';
            $body = (string) wp_remote_retrieve_body($res);
            if ($redirect !== '' && self::sameSiteUrl($redirect)) {
                // Read the page it lands on (success or error notices live there).
                $cookies = self::mergeCookies($cookies, $res);
                $landing = self::request('GET', $redirect, $cookies);
                $body = is_wp_error($landing) ? '' : (string) wp_remote_retrieve_body($landing);
            }
            // Did it take? A 2xx is not enough: many plugins answer 200 and show
            // the form again with (or without) an error. Success when the page
            // says success_text, or the form is no longer offered to the visitor.
            // Then look at the original page again as the visitor: an enrol, RSVP
            // or sign-up form that worked is no longer offered there. This also
            // catches plugins that answer with an empty page or a dead redirect.
            $message = self::notice($body);
            $again = self::request('GET', $target, self::mergeCookies($cookies, $res));
            $againBody = is_wp_error($again) ? '' : (string) wp_remote_retrieve_body($again);
            if ($successText !== '') {
                $accepted = $code < 400 && (stripos(wp_strip_all_tags($body), $successText) !== false || stripos(wp_strip_all_tags($againBody), $successText) !== false);
            } else {
                $accepted = $code < 400 && trim($body) !== '' && $againBody !== '' && self::findForm($againBody, $match) === null;
            }
            if (!$accepted && $message === '') {
                $message = self::notice($againBody); // some plugins keep the error for the next view
            }
            return [
                'ok'       => $accepted,
                'code'     => $accepted ? null : 'not_accepted',
                'status'   => $code,
                'redirect' => $redirect !== '' ? wp_make_link_relative($redirect) : '',
                'message'  => $message ?: ($accepted ? '' : 'The site did not accept it (the form is still being offered).'),
            ];
        } finally {
            if ($token !== '') {
                \WP_Session_Tokens::get_instance($userId)->destroy($token);
            }
        }
    }

    /** @return array{action:string,method:string,fields:array<string,string>}|null */
    private static function findForm(string $html, string $match): ?array
    {
        if ($html === '' || !class_exists('DOMDocument')) {
            return null;
        }
        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        $match = strtolower(trim($match));
        foreach ($doc->getElementsByTagName('form') as $form) {
            $hay = strtolower($form->getAttribute('id') . ' ' . $form->getAttribute('class') . ' ' . $form->getAttribute('action') . ' ' . $form->getAttribute('name'));
            $fields = [];
            foreach (['input', 'select', 'textarea', 'button'] as $tag) {
                foreach ($form->getElementsByTagName($tag) as $input) {
                    $name = $input->getAttribute('name');
                    $type = strtolower($input->getAttribute('type'));
                    if ($tag === 'button' || in_array($type, ['submit', 'button'], true)) {
                        $hay .= ' ' . strtolower(trim($input->textContent . ' ' . $input->getAttribute('value')));
                        // The submit button's own name/value is often what the handler checks.
                        if ($name !== '' && !isset($fields[$name])) {
                            $fields[$name] = $input->getAttribute('value');
                        }
                        continue;
                    }
                    if ($name === '' || (in_array($type, ['checkbox', 'radio'], true) && !$input->hasAttribute('checked'))) {
                        continue;
                    }
                    if ($tag === 'select') {
                        $value = '';
                        foreach ($input->getElementsByTagName('option') as $opt) {
                            if ($value === '' || $opt->hasAttribute('selected')) {
                                $value = $opt->hasAttribute('value') ? $opt->getAttribute('value') : $opt->textContent;
                            }
                        }
                        $fields[$name] = $value;
                    } else {
                        $fields[$name] = $tag === 'textarea' ? $input->textContent : $input->getAttribute('value');
                    }
                }
            }
            if ($match === '' || str_contains($hay, $match)) {
                return ['action' => trim($form->getAttribute('action')), 'method' => strtoupper($form->getAttribute('method') ?: 'GET') === 'POST' ? 'POST' : 'GET', 'fields' => $fields];
            }
        }
        return null;
    }

    private static function request(string $method, string $url, array $cookies, array $body = [])
    {
        // Cookies (including the visitor's login) never leave this site.
        if (!self::sameHost($url)) {
            return new \WP_Error('wpos_sa_off_site', 'Refusing to send the visitor\'s cookies to another host.');
        }
        $jar = [];
        foreach ($cookies as $name => $value) {
            $jar[] = new \WP_Http_Cookie(['name' => $name, 'value' => $value]);
        }
        $args = [
            'method'      => $method,
            'timeout'     => 15,
            'redirection' => 0,
            'cookies'     => $jar,
            'headers'     => array_filter(['Host' => self::loopbackHost(), 'X-WPOS-Agent-Read' => '1', 'Cache-Control' => 'no-cache', 'Referer' => $url]),
            'sslverify'   => false,
        ];
        if ($method === 'POST') {
            $args['body'] = $body;
            return wp_remote_post(self::loopbackUrl($url), $args);
        }
        if ($body) {
            $url = add_query_arg(array_map('rawurlencode', $body), $url);
        }
        return wp_remote_request(self::loopbackUrl($url), $args);
    }

    /** Keep any cookies the site set (sessions, carts) for the next request. */
    private static function mergeCookies(array $cookies, $response): array
    {
        foreach ((array) wp_remote_retrieve_cookies($response) as $c) {
            if ($c instanceof \WP_Http_Cookie && $c->name !== '' && $c->value !== 'deleted') {
                $cookies[$c->name] = $c->value;
            }
        }
        return $cookies;
    }

    /** The first notice-looking message on a page (WordPress/plugin notices), for the visitor. */
    private static function notice(string $html): string
    {
        // Main content only: skip the header/footer and the site's own chat widget.
        $html = (string) preg_replace('#<(script|style|header|footer|nav|noscript)\b[^>]*>.*?</\1>#si', ' ', $html);
        if (preg_match_all('#<(div|p|ul|section)[^>]+class="[^"]*\b(llms-notice|llms-error|woocommerce-(?:message|error|info)|notice|alert|wpcf7-response-output|gform_validation_errors|error|success)\b[^"]*"[^>]*>(.*?)</\1>#si', $html, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(wp_strip_all_tags($m[3]), ENT_QUOTES)));
                if ($text !== '') {
                    return mb_substr($text, 0, 300);
                }
            }
        }
        return '';
    }

    /** Is this a 3xx to $target itself, only without READ_ARG? */
    private static function redirectsToBareUrl($response, string $target): bool
    {
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 300 || $status >= 400) {
            return false;
        }
        $location = (string) wp_remote_retrieve_header($response, 'location');
        if ($location === '') {
            return false;
        }
        if (str_starts_with($location, '/') && !str_starts_with($location, '//')) {
            $location = home_url($location);
        }
        $location = remove_query_arg(self::READ_ARG, $location);
        $norm = static fn(string $u): string => untrailingslashit(strtolower((string) preg_replace('#^https?:#i', '', $u)));
        return $norm($location) === $norm($target);
    }

    /** Can this site read its own pages? Cached for an hour. */
    public static function works(): bool
    {
        $cached = get_transient('wpos_sa_loopback_ok');
        if ($cached !== false) {
            return $cached === 'yes';
        }
        $ok = self::fetch(home_url('/'))['ok'];
        set_transient('wpos_sa_loopback_ok', $ok ? 'yes' : 'no', HOUR_IN_SECONDS);
        return $ok;
    }

    /** Same scheme-less host and port as home_url(). */
    private static function sameHost(string $url): bool
    {
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return true;
        }
        $home = wp_parse_url(home_url('/'));
        $parts = wp_parse_url($url);
        return (bool) $parts && strtolower($parts['host'] ?? '') === strtolower($home['host'] ?? '') && ($parts['port'] ?? null) === ($home['port'] ?? null);
    }

    /** Exactly this site's admin-post.php or admin-ajax.php (where many front-end forms post). */
    private static function isAdminHandler(string $url): bool
    {
        if (!self::sameHost($url)) {
            return false;
        }
        $path = (string) (wp_parse_url($url, PHP_URL_PATH) ?? '');
        foreach (['admin-post.php', 'admin-ajax.php'] as $file) {
            if ($path === (string) wp_parse_url(admin_url($file), PHP_URL_PATH)) {
                return true;
            }
        }
        return false;
    }

    private static function sameSiteUrl(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        if (str_starts_with($url, '/')) {
            $url = home_url($url);
        }
        $home = wp_parse_url(home_url('/'));
        $parts = wp_parse_url($url);
        if (!$parts || strtolower($parts['host'] ?? '') !== strtolower($home['host'] ?? '') || ($parts['port'] ?? null) !== ($home['port'] ?? null)) {
            return null;
        }
        $path = (string) ($parts['path'] ?? '/');
        if (preg_match('#/(wp-admin|wp-login\.php|wp-json|xmlrpc\.php|wp-cron\.php)#', $path) || (isset($parts['query']) && str_contains($parts['query'], 'rest_route'))) {
            return null;
        }
        return $url;
    }

    /** Some hosts (Docker, some proxies) cannot reach their public URL; the base can be overridden. */
    private static function base(): string
    {
        return (string) apply_filters('wpos_site_agents_loopback_base', defined('WPOS_SA_LOOPBACK_BASE') ? WPOS_SA_LOOPBACK_BASE : '');
    }

    private static function loopbackUrl(string $url): string
    {
        $base = self::base();
        if ($base === '') {
            return $url;
        }
        $query = wp_parse_url($url, PHP_URL_QUERY);
        return untrailingslashit($base) . (string) (wp_parse_url($url, PHP_URL_PATH) ?? '/') . ($query ? '?' . $query : '');
    }

    private static function loopbackHost(): string
    {
        return self::base() === '' ? '' : SiteAgents::siteHost();
    }

    /** @return array{0:string,1:string} the page title and its readable main text */
    private static function mainText(string $html): array
    {
        $title = preg_match('#<title[^>]*>(.*?)</title>#si', $html, $m) ? html_entity_decode(wp_strip_all_tags($m[1]), ENT_QUOTES) : '';
        $title = trim((string) preg_split('/\s+[–|-]\s+/u', $title)[0]);
        $html = (string) preg_replace('#<(script|style|noscript|svg|nav|header|footer|form|template)\b[^>]*>.*?</\1>#si', ' ', $html);
        // The site's own chat widget markup is not page content.
        $html = (string) preg_replace('#<div class="wpos-agent-[^"]*"[^>]*></div>#', ' ', $html);
        // <article> is the page body only on a single-post page. With a grid of
        // <article> cards it would keep just first-card..last-card (PG-091).
        $regions = ['#<main\b[^>]*>(.*)</main>#si', '#<article\b[^>]*>(.*)</article>#si', '#<body\b[^>]*>(.*)</body>#si'];
        if (preg_match_all('#<article\b#i', $html) !== 1) {
            unset($regions[1]);
        }
        foreach ($regions as $re) {
            if (preg_match($re, $html, $m)) {
                $html = $m[1];
                break;
            }
        }
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES);
        return [$title, trim((string) preg_replace('/\s+/', ' ', $text))];
    }
}
