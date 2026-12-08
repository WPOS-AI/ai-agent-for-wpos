<?php
/**
 * Files attached in WPOS chat stay private until they are placed (PG-062).
 *
 * A file dropped into the chat composer is uploaded to the WPOS backend, which
 * pushes media (images, video, audio, fonts) to this site through
 * POST /wpcursor-ewb/v2/media/upload-base64 so the agent can place it. That
 * route used to create an ordinary attachment: `/wp-json/wp/v2/media` listed it
 * to anyone and its attachment page was public. Documents went the same way
 * (Semrush reports and a keyword CSV ended up public). The backend now tags
 * these uploads with `purpose: "chat_attachment"`, and for them:
 *
 *  - Anything that is not placeable media (pdf, csv, docx, xlsx, txt, md,
 *    archives, code, unknown types) is refused: no attachment and no file is
 *    written. Documents stay in the chat workspace, where the agent reads them.
 *  - Media becomes a PRIVATE attachment (post_status `private`, flagged with
 *    META). Core then leaves it out of `/wp/v2/media` and its attachment page
 *    for visitors. The stored file name carries a random token, so its file URL
 *    cannot be guessed while it sits unused.
 *  - It is published (status `inherit`, flag removed) when it is actually
 *    placed on the site: saved into a post's content or Elementor data, set as
 *    a featured image, put in a WooCommerce product gallery, set as the site
 *    logo (custom_logo theme mod or site_logo) or site icon, used in a WPOS
 *    widget's stored settings/templates, or in a page made the site header or
 *    footer — each by hooking that one write, never by scanning — or published
 *    explicitly (PUT /media/{id} with `visibility: "public"`).
 *
 * Callers that do not send the purpose (icon fetchers, image generators, agent
 * media tools) are unchanged: their uploads are meant for the site.
 *
 * @package WPOS\Security
 */

declare(strict_types=1);

namespace WPOS\Security;

defined('ABSPATH') || exit;

final class ChatAttachmentPrivacy
{
    /** `purpose` value the backend sends for files attached in chat. */
    public const PURPOSE = 'chat_attachment';

    /**
     * Post meta on a chat attachment that has not been placed yet. Its value is
     * the random token in the stored file name, which every size variant of
     * the file shares, so a placed URL is recognised whatever size it uses.
     */
    public const META = '_wpos_chat_private';

    /** Error code for a chat attachment that is not placeable media. */
    public const NOT_MEDIA_CODE = 'chat_attachment_not_media';

    /**
     * Placeable media by extension: images, video, audio, and fonts (the font
     * branch normally goes to the Fonts Library first; this only matters for
     * its WP < 6.5 fallback). Mirrors the backend's WP_MEDIA_EXT_RE.
     */
    private const MEDIA_EXT_RE = '/\.(jpe?g|jfif|png|gif|webp|svg|bmp|tiff?|avif|heic|mp4|webm|mov|avi|mkv|m4v|ogv|mp3|wav|ogg|m4a|flac|aac|wma|woff2?|ttf|otf|eot)$/i';

    /** Unplaced chat attachments checked per save; older ones are ignored. */
    private const CANDIDATE_LIMIT = 200;

    /** @var array<int,string>|null attachment id => file-name token, per request */
    private static ?array $candidates = null;

    public static function register(): void
    {
        add_action('save_post', [self::class, 'onSavePost'], 20, 2);
        add_action('added_post_meta', [self::class, 'onPostMeta'], 20, 4);
        add_action('updated_post_meta', [self::class, 'onPostMeta'], 20, 4);
        add_action('added_option', [self::class, 'onAddedOption'], 20, 2);
        add_action('updated_option', [self::class, 'onUpdatedOption'], 20, 3);
        add_action('wpos_widget_updated', [self::class, 'onWidgetSaved'], 20, 1);
        add_filter('rest_attachment_query', [self::class, 'restAttachmentQuery'], 10, 2);
    }

    /** Option holding the site header/footer page ids (WpMcp\SiteHeaderFooter). */
    private const HEADER_FOOTER_OPTION = 'wpos_site_header_footer';

    /** True when an upload-base64 body says it is a chat attachment. */
    public static function isChatAttachment(array $body): bool
    {
        return isset($body['purpose']) && is_string($body['purpose']) && $body['purpose'] === self::PURPOSE;
    }

    /** True when the file name is media that can be placed on a page. */
    public static function isPlaceableMedia(string $filename): bool
    {
        return (bool) preg_match(self::MEDIA_EXT_RE, $filename);
    }

    /** A fresh random token (16 hex) for a chat attachment's file name. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(8));
    }

    /**
     * `photo.jpg` -> `photo-<token>.jpg`, so the file URL of an unplaced chat
     * attachment cannot be guessed from its original name.
     */
    public static function privateFilename(string $filename, string $token): string
    {
        $dot = strrpos($filename, '.');
        if ($dot === false || $dot === 0) {
            return $filename . '-' . $token;
        }
        return substr($filename, 0, $dot) . '-' . $token . substr($filename, $dot);
    }

    /** True when an attachment is a chat attachment that is not placed yet. */
    public static function isPrivate(int $attachment_id): bool
    {
        return $attachment_id > 0 && (bool) get_post_meta($attachment_id, self::META, true);
    }

    /**
     * Make an unplaced chat attachment an ordinary media item. No-op (false)
     * for anything else, so it never touches media that was not ours.
     */
    public static function publish(int $attachment_id): bool
    {
        if (!self::isPrivate($attachment_id)) {
            return false;
        }
        $post = get_post($attachment_id);
        if (!$post || $post->post_type !== 'attachment') {
            return false;
        }
        if ($post->post_status === 'private') {
            $result = wp_update_post(['ID' => $attachment_id, 'post_status' => 'inherit'], true);
            if (is_wp_error($result) || !$result) {
                return false;
            }
        }
        delete_post_meta($attachment_id, self::META);
        if (self::$candidates !== null) {
            unset(self::$candidates[$attachment_id]);
        }
        return true;
    }

    /**
     * Ids from `$candidates` (id => file-name token) that `$haystack` places:
     * it contains the token from the stored file name (any size variant of it,
     * as a URL in blocks, classic content or Elementor JSON) or the
     * `wp-image-<id>` class.
     *
     * @param array<int,string> $candidates
     * @return int[]
     */
    public static function referencedIds(string $haystack, array $candidates): array
    {
        if ($haystack === '' || $candidates === []) {
            return [];
        }
        $found = [];
        foreach ($candidates as $id => $token) {
            $id = (int) $id;
            $token = (string) $token;
            if ((strlen($token) >= 16 && strpos($haystack, $token) !== false)
                || preg_match('/\bwp-image-' . $id . '\b/', $haystack)) {
                $found[] = $id;
            }
        }
        return $found;
    }

    /** save_post: publish chat attachments the saved content places. */
    public static function onSavePost($post_id, $post = null): void
    {
        if (!$post instanceof \WP_Post || $post->post_type === 'attachment' || $post->post_status === 'auto-draft') {
            return;
        }
        if (function_exists('wp_is_post_revision') && wp_is_post_revision($post)) {
            return;
        }
        self::publishReferenced((string) $post->post_content);
    }

    /** added/updated_post_meta: featured image and Elementor data. */
    public static function onPostMeta($meta_id, $object_id, $meta_key, $meta_value): void
    {
        if ($meta_key === '_thumbnail_id') {
            if (is_numeric($meta_value)) {
                self::publish((int) $meta_value);
            }
            return;
        }
        if ($meta_key === '_product_image_gallery') {
            foreach (self::idList($meta_value) as $id) {
                self::publish($id);
            }
            return;
        }
        if ($meta_key === '_elementor_data') {
            $data = is_string($meta_value) ? $meta_value : (string) wp_json_encode($meta_value);
            self::publishReferenced($data);
        }
    }

    /** added_option: same as an update from nothing. */
    public static function onAddedOption($option, $value): void
    {
        self::onUpdatedOption($option, null, $value);
    }

    /**
     * updated_option: the site icon, the site logo (block themes' site_logo and
     * classic themes' custom_logo theme mod), and the site header/footer pages.
     * Only these option names do any work.
     */
    public static function onUpdatedOption($option, $old_value, $value): void
    {
        if (!is_string($option)) {
            return;
        }
        if ($option === 'site_icon' || $option === 'site_logo') {
            if (is_numeric($value)) {
                self::publish((int) $value);
            }
            return;
        }
        if (strncmp($option, 'theme_mods_', 11) === 0) {
            if (is_array($value) && isset($value['custom_logo']) && is_numeric($value['custom_logo'])) {
                self::publish((int) $value['custom_logo']);
            }
            return;
        }
        if ($option === self::HEADER_FOOTER_OPTION && is_array($value)) {
            foreach (['header_page_id', 'footer_page_id'] as $key) {
                $page_id = isset($value[$key]) && is_numeric($value[$key]) ? (int) $value[$key] : 0;
                if ($page_id <= 0) {
                    continue;
                }
                $page = get_post($page_id);
                $data = get_post_meta($page_id, '_elementor_data', true);
                self::publishReferenced(
                    ($page ? (string) $page->post_content : '')
                    . (is_string($data) ? $data : (string) wp_json_encode($data))
                );
            }
        }
    }

    /**
     * wpos_widget_updated (create, update, delete): the widget's stored
     * row — settings, templates, config — may reference a chat image. A deleted
     * widget has no row and does nothing.
     */
    public static function onWidgetSaved($widget_id): void
    {
        global $wpdb;
        $widget_id = (int) $widget_id;
        if ($widget_id <= 0 || !isset($wpdb) || !class_exists(\WPOS\Database\Schema::class)) {
            return;
        }
        $table = \WPOS\Database\Schema::widgetsTable();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $widget_id), ARRAY_A);
        if (!is_array($row)) {
            return;
        }
        self::publishReferenced(implode("\n", array_filter($row, 'is_string')));
    }

    /**
     * Attachment ids from a comma-separated list (WooCommerce gallery meta) or
     * an array of ids.
     *
     * @return int[]
     */
    public static function idList($value): array
    {
        $parts = is_array($value) ? $value : explode(',', (string) $value);
        $ids = [];
        foreach ($parts as $part) {
            $part = is_scalar($part) ? trim((string) $part) : '';
            if ($part !== '' && ctype_digit($part) && (int) $part > 0) {
                $ids[] = (int) $part;
            }
        }
        return $ids;
    }

    /**
     * Core lists only `inherit` attachments at /wp/v2/media, so the chat Files
     * panel (logged-in, cookie + nonce) would lose the private ones. Include
     * `private` for users who can read private attachments when the caller did
     * not ask for a status — the same rule wp-admin's Media Library applies.
     * Visitors still never see them.
     */
    public static function restAttachmentQuery($args, $request)
    {
        if (!is_array($args) || !$request instanceof \WP_REST_Request) {
            return $args;
        }
        $query = $request->get_query_params();
        if (isset($query['status'])) {
            return $args;
        }
        $type = get_post_type_object('attachment');
        $cap = $type && isset($type->cap->read_private_posts) ? $type->cap->read_private_posts : 'read_private_posts';
        if (!current_user_can($cap)) {
            return $args;
        }
        $status = $args['post_status'] ?? 'inherit';
        $status = is_array($status) ? $status : [$status];
        if ($status === ['inherit']) {
            $args['post_status'] = ['inherit', 'private'];
        }
        return $args;
    }

    private static function publishReferenced(string $haystack): void
    {
        if ($haystack === '') {
            return;
        }
        foreach (self::referencedIds($haystack, self::candidates()) as $id) {
            self::publish($id);
        }
    }

    /** @return array<int,string> unplaced chat attachments: id => file-name token */
    private static function candidates(): array
    {
        if (self::$candidates !== null) {
            return self::$candidates;
        }
        $ids = get_posts([
            'post_type'        => 'attachment',
            'post_status'      => 'private',
            'meta_key'         => self::META,
            'fields'           => 'ids',
            'numberposts'      => self::CANDIDATE_LIMIT,
            'orderby'          => 'ID',
            'order'            => 'DESC',
            'no_found_rows'    => true,
            'suppress_filters' => true,
        ]);
        $map = [];
        foreach ((array) $ids as $id) {
            $map[(int) $id] = (string) get_post_meta((int) $id, self::META, true);
        }
        return self::$candidates = $map;
    }

    /** Test seam: forget the per-request candidate cache. */
    public static function reset(): void
    {
        self::$candidates = null;
    }
}
