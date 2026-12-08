<?php
/**
 * Media library.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use WPOS\SiteMcp\RestBridge;

final class MediaTools
{
    private const V2 = '/' . \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /**
     * @param int $per_page Page size (max 100).
     * @param int $page Page number.
     * @param string|null $search Filename/title search.
     * @param string|null $type image, video, audio, application or a full mime type.
     * @param string|null $orderby date, title or ID.
     * @param string|null $order asc or desc.
     * @param int|null $attached_to Only media attached to this post ID.
     */
    #[McpTool(
        name: 'wp_list_media',
        description: 'List media library items with id, URL, mime type, dimensions, alt text and the post they are attached to.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function listMedia(int $per_page = 20, int $page = 1, ?string $search = null, ?string $type = null, ?string $orderby = null, ?string $order = null, ?int $attached_to = null)
    {
        return RestBridge::get(self::V2 . '/media', compact('per_page', 'page', 'search', 'type', 'orderby', 'order', 'attached_to'));
    }

    /**
     * @param int $id Attachment ID.
     */
    #[McpTool(
        name: 'wp_get_media',
        description: 'Fetch one media item: URL, sizes, alt text, caption, description and metadata.',
        annotations: new ToolAnnotations(readOnlyHint: true)
    )]
    public function getMedia(int $id)
    {
        return RestBridge::get(self::V2 . "/media/{$id}");
    }

    /**
     * @param string|null $url Public URL to fetch the file from.
     * @param string|null $data Base64-encoded file contents (alternative to url).
     * @param string|null $filename Filename to store as, required with data.
     * @param string|null $title Attachment title.
     * @param string|null $alt Alt text.
     * @param int|null $post_id Attach to this post.
     */
    #[McpTool(
        name: 'wp_upload_media',
        description: 'Add a file to the media library from a URL or base64 data. Returns the attachment id and URL.'
    )]
    public function uploadMedia(?string $url = null, ?string $data = null, ?string $filename = null, ?string $title = null, ?string $alt = null, ?int $post_id = null)
    {
        if (($url === null || $url === '') && ($data === null || $data === '')) {
            throw new ToolCallException('Pass either url or data (base64).');
        }
        if ($data !== null && $data !== '') {
            if ($filename === null || $filename === '') {
                throw new ToolCallException('filename is required when uploading base64 data.');
            }
            return RestBridge::post(self::V2 . '/media/upload-base64', compact('data', 'filename', 'title', 'alt', 'post_id'));
        }
        return RestBridge::post(self::V2 . '/media/upload', compact('url', 'title', 'alt', 'post_id', 'filename'));
    }

    /**
     * @param int $id Attachment ID.
     * @param string|null $title Title.
     * @param string|null $caption Caption.
     * @param string|null $description Description.
     * @param string|null $alt Alt text.
     */
    #[McpTool(name: 'wp_update_media', description: 'Update a media item\'s title, caption, description or alt text.')]
    public function updateMedia(int $id, ?string $title = null, ?string $caption = null, ?string $description = null, ?string $alt = null)
    {
        return RestBridge::put(self::V2 . "/media/{$id}", compact('title', 'caption', 'description', 'alt'));
    }

    /**
     * @param int $id Attachment ID.
     * @param bool $force Delete the file permanently (attachments have no trash by default).
     */
    #[McpTool(name: 'wp_delete_media', description: 'Delete a media item and its file.', annotations: new ToolAnnotations(destructiveHint: true))]
    public function deleteMedia(int $id, bool $force = true)
    {
        return RestBridge::delete(self::V2 . "/media/{$id}", ['force' => $force]);
    }
}
