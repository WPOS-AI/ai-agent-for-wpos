<?php
/**
 * el_preview (04 §6): a WPOS PreviewToken v2 link (Security\PreviewToken::mint(
 * $post_id, $revision )) bound to the acting user's autosave when there is a
 * live draft, else to the post's current content. Single-use, noindex,
 * no-cache, elevates no user, ttl 30-600 s. Private posts need
 * allow_private; password-protected posts are refused in v1.
 *
 * Rendering is PreviewToken's: for an autosave binding it swaps in the
 * autosave's title/content and reads its Elementor meta (_elementor_data,
 * _elementor_page_settings, ...) in place of the main post's, holding any
 * Elementor cache write on the live post for that request.
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\Security\PreviewToken;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Preview
{
    /** Contract bounds of `ttl` (el_preview.json; PreviewToken::MIN_TTL / MAX_TTL). */
    public const MIN_TTL = 30;
    public const MAX_TTL = 600;

    /**
     * @param \Closure|null $mint override of the minting (tests): fn(int $postId, int $revision, int $ttl): array|\WP_Error;
     *                            default Security\PreviewToken::mint
     * @param \Closure|null $password override of the password lookup (tests): fn(int $postId): string;
     *                                default the main post's post_password
     */
    public function __construct(
        private readonly ?\Closure $mint = null,
        private readonly ?\Closure $password = null,
    ) {
    }

    /**
     * @return array<string,mixed> el_preview output_schema {url, expires_at, source, edit_url?}
     * @throws EngineError el_forbidden (also: no MCP API key to sign with), el_invalid_input (private without allow_private, password-protected)
     *
     * @see spec/elementor-engine/04-lifecycle.md §6
     */
    public function mint(DocumentRef $doc, int $ttl, bool $allowPrivate): array
    {
        $password = $this->password !== null ? (string) ($this->password)($doc->postId) : self::postPassword($doc->postId);
        self::guard($doc, $allowPrivate, $password);

        $revision = self::revisionFor($doc);
        $life = self::clampTtl($ttl);
        $minted = $this->mint !== null
            ? ($this->mint)($doc->postId, $revision, $life)
            : PreviewToken::mint($doc->postId, $revision, $life);

        if (is_object($minted) && method_exists($minted, 'get_error_code')) {
            // A \WP_Error from PreviewToken::mint (src/Security/PreviewToken.php).
            $data = method_exists($minted, 'get_error_data') ? $minted->get_error_data() : null;
            throw self::errorFrom(
                (string) $minted->get_error_code(),
                method_exists($minted, 'get_error_message') ? (string) $minted->get_error_message() : '',
                $doc->postId,
                is_array($data) ? $data : []
            );
        }
        if (!is_array($minted) || !is_string($minted['url'] ?? null) || !is_string($minted['expires_at'] ?? null)) {
            throw new EngineError(ErrorCodes::EL_INTERNAL, ['post_id' => $doc->postId, 'reason' => 'preview_mint_failed']);
        }

        return self::output($doc, $minted);
    }

    /**
     * Refusals before anything is minted (04 §6, 06 §6): a private post needs
     * allow_private because the link shows it to anyone holding it; a
     * password-protected post is not previewable in v1 (the link would show
     * the password form: Frontend::get_builder_content() returns '' when
     * post_password_required(), includes/frontend.php:1135, Elementor 4.3.5).
     *
     * @throws EngineError el_invalid_input
     */
    public static function guard(DocumentRef $doc, bool $allowPrivate, string $password): void
    {
        if ($password !== '') {
            throw EngineError::invalidInput(
                'password-protected posts cannot be previewed in v1; open edit_url instead',
                ['post_id' => $doc->postId, 'password_protected' => true]
            );
        }
        if ($doc->status === 'private' && !$allowPrivate) {
            throw EngineError::invalidInput(
                'post ' . $doc->postId . ' is private and the link shows it to anyone holding it; pass allow_private: true',
                ['post_id' => $doc->postId, 'status' => 'private', 'needs' => 'allow_private']
            );
        }
    }

    /**
     * What the link binds to: the acting user's autosave when the source is a
     * live draft (DocumentRef::targetId, 01 §4), else 0 = the post's current
     * content. A stale draft resolves to source live, so it binds the post.
     */
    public static function revisionFor(DocumentRef $doc): int
    {
        if ($doc->source === DocumentRef::SOURCE_DRAFT && $doc->targetId > 0 && $doc->targetId !== $doc->postId) {
            return $doc->targetId;
        }
        return 0;
    }

    /** The engine passes the contract default (600); keep any direct caller inside 30-600. */
    public static function clampTtl(int $ttl): int
    {
        return max(self::MIN_TTL, min($ttl, self::MAX_TTL));
    }

    /**
     * The el_preview result from PreviewToken::mint's array.
     *
     * @param array<string,mixed> $minted
     * @return array<string,mixed>
     */
    public static function output(DocumentRef $doc, array $minted): array
    {
        $out = [
            'url' => (string) $minted['url'],
            'expires_at' => (string) $minted['expires_at'],
            'source' => $doc->source,
        ];
        if ($doc->editUrl !== null && $doc->editUrl !== '') {
            $out['edit_url'] = $doc->editUrl;
        }
        return $out;
    }

    /**
     * Map a PreviewToken::mint WP_Error to the engine's codes (el_preview
     * errors: el_invalid_input, el_not_found, el_forbidden, el_internal).
     *
     * @param array<string,mixed> $data the WP_Error data
     */
    public static function errorFrom(string $code, string $message, int $postId, array $data = []): EngineError
    {
        unset($data['status']);
        switch ($code) {
            case 'post_not_found':
                return new EngineError(ErrorCodes::EL_NOT_FOUND, ['post_id' => $postId]);
            case 'preview_not_viewable':
            case 'preview_bad_status':
            case 'preview_bad_revision':
                $reason = rtrim($message !== '' ? $message : $code, '.');
                return EngineError::invalidInput($reason, ['post_id' => $postId, 'preview_error' => $code] + $data);
            case 'preview_unavailable':
                // No site MCP API key to sign with (PreviewToken::mint): a standing fact of the site's
                // setup, not a failure of this call. Not el_internal ("retryable, nothing was saved"):
                // retrying cannot help. el_forbidden (403, not retryable) is el_preview's code for "this
                // site refuses the request whatever the input"; the message says why and what to do.
                // The key is minted by Security::ensureMcpApiKey() when WPOS is opened or its settings saved.
                return new EngineError(
                    ErrorCodes::EL_FORBIDDEN,
                    ['post_id' => $postId, 'reason' => 'no_mcp_api_key', 'preview_error' => $code] + $data,
                    'Preview links cannot be made on this site: it has no MCP API key to sign them with. '
                    . 'Retrying will not help, and nothing was changed. A site administrator creates the key by '
                    . 'opening WPOS in wp-admin (or saving its settings); until then check the page in the '
                    . 'Elementor editor (edit_url) instead.'
                );
            default:
                return new EngineError(ErrorCodes::EL_INTERNAL, ['post_id' => $postId, 'preview_error' => $code] + $data);
        }
    }

    private static function postPassword(int $postId): string
    {
        $post = get_post($postId);
        return $post instanceof \WP_Post ? (string) $post->post_password : '';
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
