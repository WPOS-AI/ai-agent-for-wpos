<?php

namespace WPOS\Chat;

defined('ABSPATH') || exit;

/**
 * "What's new" announcements: which ones this WordPress user has already seen
 * and which they have closed.
 *
 * The announcements themselves are managed in the WPOS admin portal
 * ("Features") and served by the backend at GET /api/v1/announcements. This
 * class keeps the last good copy of that feed for the page (no network call
 * while the page renders), refreshes it from GET .../announcements/feed, and
 * remembers, per user, what each person has done with each announcement, so a
 * closed one stays closed on every browser and device:
 *
 *   seen    the full announcement (the modal) was shown and put away. An
 *           existing user is shown it once; after that they get the compact
 *           banner instead.
 *   closed  the banner's X, or "Got it" in the modal. Nothing more about this
 *           announcement until the next one ships.
 *
 * Stored in user meta, one small array per user. Open to everyone who can use
 * the chat, the same door as member-permissions: this is the person's own
 * reading state, not site configuration.
 */
final class AnnouncementsApi
{
    const META_KEY = 'wpos_announcements';
    const ROUTE = '/announcements';

    /** Ids are the chat app's announcement slugs, e.g. "playbook-2026-09". */
    const ID_PATTERN = '/^[a-z0-9][a-z0-9-]{0,63}$/';

    /** Plenty for years of announcements; a runaway client cannot grow the row. */
    const MAX_IDS = 200;

    /** The last good copy of the backend feed: items, ETag, when fetched, from which backend. */
    const FEED_OPTION = 'wpos_announcements_feed';
    const FEED_ROUTE = '/announcements/feed';
    /** A slow backend must not hold the request: the cached copy is served. */
    const FEED_TIMEOUT = 4;
    const MAX_FEED_ITEMS = 50;

    public static function registerRoutesOnInit(): void
    {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function registerRoutes(): void
    {
        register_rest_route(Api::REST_NAMESPACE, self::ROUTE, [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [self::class, 'getState'],
                'permission_callback' => [Security::class, 'restConnectPermissionCallback'],
            ],
            [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [self::class, 'updateState'],
                'permission_callback' => [Security::class, 'restConnectPermissionCallback'],
                'args' => [
                    // Every announcement the action covers, in one request:
                    // closing the modal after paging through several, or the
                    // banner's X, touches them all at once. One request each
                    // raced, and two first writes made two rows.
                    'ids' => ['required' => true, 'type' => 'array', 'items' => ['type' => 'string']],
                    'action' => ['required' => true, 'type' => 'string', 'enum' => ['seen', 'closed']],
                ],
            ],
        ]);
        register_rest_route(Api::REST_NAMESPACE, self::FEED_ROUTE, [
            [
                'methods' => \WP_REST_Server::READABLE,
                'callback' => [self::class, 'getFeed'],
                'permission_callback' => [Security::class, 'restConnectPermissionCallback'],
            ],
        ]);
    }

    // ---- the feed --------------------------------------------------------

    /** The last good copy of the feed, for the page config. Never calls the backend. */
    public static function cachedFeed(): array
    {
        $saved = self::savedFeed();
        return is_array($saved['items'] ?? null) ? self::cleanFeed($saved['items']) : [];
    }

    /**
     * The saved copy, if it came from the backend the plugin talks to now.
     * Each backend has its own announcements: after the API URL changes, the
     * old backend's copy (and its ETag) must not stand in for the new one's,
     * or the modal keeps showing announcements the new backend never had.
     */
    private static function savedFeed(): array
    {
        $saved = get_option(self::FEED_OPTION, []);
        if (!is_array($saved)) {
            return [];
        }
        $api = $saved['api'] ?? null;
        return is_string($api) && $api !== self::apiBase() ? [] : $saved;
    }

    private static function apiBase(): string
    {
        return rtrim(Settings::getApiUrl(), '/');
    }

    /**
     * The feed, fresh from the backend on every call (once per chat page
     * load), so an announcement published in the portal shows on the next
     * load. The saved ETag makes an unchanged feed a cheap 304. Any failure
     * (no license key, backend down, a bad answer) serves the saved copy, so
     * the modal never errors and never empties because the backend blinked.
     */
    public static function refreshFeed(): array
    {
        $saved = self::savedFeed();
        $items = is_array($saved['items'] ?? null) ? self::cleanFeed($saved['items']) : [];
        $key = Security::getSiteLicenseKey();
        if ($key === '') {
            $key = Security::getLicenseKey();
        }
        if ($key === '') {
            return $items;
        }

        $headers = ['X-License-Key' => $key, 'Accept' => 'application/json'];
        if (is_string($saved['etag'] ?? null) && $saved['etag'] !== '') {
            $headers['If-None-Match'] = $saved['etag'];
        }
        $response = wp_remote_get(self::apiBase() . '/api/v1/announcements', [
            'timeout' => self::FEED_TIMEOUT,
            'headers' => $headers,
        ]);
        if (is_wp_error($response)) {
            return $items;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code === 304) {
            $saved['fetched'] = time();
            update_option(self::FEED_OPTION, $saved, false);
            return $items;
        }
        if ($code !== 200) {
            return $items;
        }
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !is_array($body['announcements'] ?? null)) {
            return $items;
        }

        $items = self::cleanFeed($body['announcements']);
        update_option(self::FEED_OPTION, [
            'items' => $items,
            'etag' => (string) wp_remote_retrieve_header($response, 'etag'),
            'fetched' => time(),
            'api' => self::apiBase(),
        ], false);
        return $items;
    }

    public static function getFeed(\WP_REST_Request $request)
    {
        return rest_ensure_response(['items' => self::refreshFeed()]);
    }

    /**
     * Only well-formed announcements, with only the fields the chat app uses.
     * The feed is remote input: text is plain text, media must be https URLs.
     *
     * @param mixed $list
     */
    private static function cleanFeed($list): array
    {
        if (!is_array($list)) {
            return [];
        }
        $text = static function ($v, int $max): ?string {
            if (!is_string($v)) {
                return null;
            }
            $v = trim(wp_strip_all_tags($v));
            return $v === '' || mb_strlen($v) > $max ? null : $v;
        };
        // A plain check, no DNS lookup (wp_http_validate_url resolves the host,
        // which costs a lookup per URL): https, a host, no credentials in it.
        $https = static function ($v): ?string {
            if (!is_string($v) || strlen($v) > 2000 || filter_var($v, FILTER_VALIDATE_URL) === false) {
                return null;
            }
            $parts = wp_parse_url($v);
            if (($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                return null;
            }
            return esc_url_raw($v, ['https']);
        };
        // A poster is a still image. One that is the video itself (the same
        // URL, or a video file) would render as a broken image in the banner
        // and blank the video until it plays, so it is dropped.
        $isVideoFile = static function (string $url): bool {
            return (bool) preg_match('/\.(mp4|m4v|webm|mov|ogv)$/i', (string) wp_parse_url($url, PHP_URL_PATH));
        };
        $frac = static function ($v): float {
            return is_numeric($v) ? max(0.0, min(0.3, (float) $v)) : 0.0;
        };

        $out = [];
        foreach (array_slice(array_values($list), 0, self::MAX_FEED_ITEMS) as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !preg_match(self::ID_PATTERN, $item['id'])) {
                continue;
            }
            $title = $text($item['title'] ?? null, 200);
            $body = $text($item['body'] ?? null, 2000);
            if ($title === null || $body === null) {
                continue;
            }
            $clean = [
                'id' => $item['id'],
                'title' => $title,
                'body' => $body,
                'tagline' => $text($item['tagline'] ?? null, 300) ?? '',
            ];
            $media = is_array($item['media'] ?? null) ? $item['media'] : [];
            $video = $https($media['video'] ?? null);
            $poster = $https($media['poster'] ?? null);
            if ($poster && ($poster === $video || $isVideoFile($poster))) {
                $poster = null;
            }
            if ($video || $poster) {
                $clean['media'] = [];
                if ($video) {
                    $clean['media']['video'] = $video;
                    $trim = is_array($media['trim'] ?? null) ? $media['trim'] : [];
                    $clean['media']['trim'] = ['top' => $frac($trim['top'] ?? 0), 'bottom' => $frac($trim['bottom'] ?? 0)];
                    $aspect = is_numeric($media['aspect'] ?? null) ? (float) $media['aspect'] : 16 / 9;
                    $clean['media']['aspect'] = $aspect > 0.2 && $aspect < 5 ? $aspect : 16 / 9;
                }
                if ($poster) {
                    $clean['media']['poster'] = $poster;
                }
            }
            $out[] = $clean;
        }
        return $out;
    }

    /**
     * The state for a user, always well formed, whatever is in the row.
     *
     * @return array{seen: string[], closed: string[]}
     */
    public static function stateFor(int $userId): array
    {
        // Every row, merged: builds before the single-request write could
        // leave two rows for one user, and the first alone lost the other's ids.
        $rows = $userId > 0 ? get_user_meta($userId, self::META_KEY, false) : [];
        $seen = [];
        $closed = [];
        foreach (is_array($rows) ? $rows : [] as $raw) {
            if (is_array($raw)) {
                $seen = array_merge($seen, is_array($raw['seen'] ?? null) ? $raw['seen'] : []);
                $closed = array_merge($closed, is_array($raw['closed'] ?? null) ? $raw['closed'] : []);
            }
        }
        return [
            'seen' => self::cleanIds($seen),
            'closed' => self::cleanIds($closed),
        ];
    }

    /** @param mixed $ids @return string[] */
    private static function cleanIds($ids): array
    {
        if (!is_array($ids)) {
            return [];
        }
        $ids = array_values(array_unique(array_filter($ids, static function ($id) {
            return is_string($id) && preg_match(self::ID_PATTERN, $id);
        })));
        return array_slice($ids, -self::MAX_IDS);
    }

    public static function getState(\WP_REST_Request $request)
    {
        return rest_ensure_response(self::stateFor(get_current_user_id()));
    }

    /**
     * Record that the current user saw or closed announcements. Closing
     * implies seeing. Idempotent: repeating it changes nothing.
     */
    public static function updateState(\WP_REST_Request $request)
    {
        $ids = $request->get_param('ids');
        $action = (string) $request->get_param('action');
        if (!is_array($ids) || $ids === [] || count($ids) > self::MAX_IDS) {
            return new \WP_Error('wpos_announcement_id', __('Unknown announcement.', 'ai-agent-for-wpos'), ['status' => 400]);
        }
        foreach ($ids as $id) {
            if (!is_string($id) || !preg_match(self::ID_PATTERN, $id)) {
                return new \WP_Error('wpos_announcement_id', __('Unknown announcement.', 'ai-agent-for-wpos'), ['status' => 400]);
            }
        }
        if (!in_array($action, ['seen', 'closed'], true)) {
            return new \WP_Error('wpos_announcement_action', __('Unknown announcement action.', 'ai-agent-for-wpos'), ['status' => 400]);
        }

        $userId = get_current_user_id();
        $state = self::stateFor($userId);
        $state['seen'] = self::cleanIds(array_merge($state['seen'], $ids));
        if ($action === 'closed') {
            $state['closed'] = self::cleanIds(array_merge($state['closed'], $ids));
        }
        // Rewritten as a single row, which also folds any duplicates away.
        delete_user_meta($userId, self::META_KEY);
        add_user_meta($userId, self::META_KEY, $state, true);

        return rest_ensure_response($state);
    }
}
