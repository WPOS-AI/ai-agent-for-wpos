<?php
/**
 * No WordPress admin bar inside the chat's page-preview iframe.
 *
 * The chat UI previews the site's own front-end pages in a same-origin iframe.
 * The person is logged in, so WordPress renders its toolbar (Site name, Edit
 * Site, New, Edit Page, Howdy…) plus `html { margin-top: 32px }` into every
 * one of those documents. The chat UI strips it after the document arrives,
 * but anything it paints before that — a same-page refresh after an agent
 * edit, which no loader covers — flashes the bar at the top of the preview.
 *
 * So the bar is not rendered for those requests at all. A browser marks a
 * frame navigation with `Sec-Fetch-Dest: iframe`; `Sec-Fetch-Site` says who
 * started it. A same-origin (or browser-initiated, "none") frame load of a
 * front-end page is the preview — nobody wants a toolbar inside a frame, and a
 * cross-site page framing this site never carries the login cookie anyway.
 * Page builders that frame the front end (Elementor, Divi, Beaver, the
 * Customizer) already hide the bar in their frames; this changes nothing for
 * them. Browsers that send no fetch metadata keep the client-side strip.
 *
 * Only the display is affected: no capability, cookie or content changes.
 *
 * @package WPOS\Chat
 */

namespace WPOS\Chat;

defined('ABSPATH') || exit;

class PreviewFrameAdminBar
{
    public static function register(): void
    {
        // Late priority: runs after a theme/plugin that forces the bar on.
        add_filter('show_admin_bar', [self::class, 'filterShowAdminBar'], 1000);
    }

    /**
     * @param mixed $show
     * @return mixed
     */
    public static function filterShowAdminBar($show)
    {
        if (!$show) {
            return $show;
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared against constants only.
        return self::isFramedSameOriginRequest($_SERVER) ? false : $show;
    }

    /**
     * Pure decision: is this request a frame navigation started by this site
     * itself (or by the browser, e.g. "reload frame")?
     *
     * @param array<string, mixed> $server $_SERVER-shaped array.
     */
    public static function isFramedSameOriginRequest(array $server): bool
    {
        $dest = strtolower(trim((string) ($server['HTTP_SEC_FETCH_DEST'] ?? '')));
        if ($dest !== 'iframe' && $dest !== 'frame') {
            return false;
        }
        $site = strtolower(trim((string) ($server['HTTP_SEC_FETCH_SITE'] ?? '')));
        return $site === 'same-origin' || $site === 'none';
    }
}
