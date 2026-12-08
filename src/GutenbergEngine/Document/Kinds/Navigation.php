<?php
/**
 * Navigation (`wp_navigation`): helpers behind the resolver, the writer and L0 (GB-NAV; 01 §1, §5.1; 03 §7).
 *
 * What is already done elsewhere, by the same rules as posts: a `navigation:<id>` document resolves to the
 * post (DocumentResolver), a published one is drafted in the acting user's autosave (Writer, 01 §5.1;
 * wp_navigation supports revisions, wp-includes/post.php create_initial_post_types), its top level counts as
 * inside `core/navigation` for nesting (ApplyExecutor, Validate\Structural), and gb_create seeds it from a
 * classic menu (WP_Classic_To_Block_Menu_Converter::convert(), which makes core/navigation-link and, for
 * items with children, core/navigation-submenu), the page list, or the fallback content computed without
 * WP_Navigation_Fallback's side effect of creating a post (Ops\Create).
 *
 * Here:
 * - check() of a `core/navigation` block the caller writes: `ref` names a `wp_navigation` post that is not
 *   trashed (gb_not_found `{what: "navigation"}`); the block renders the post's content only when it is
 *   published (WP_Navigation_Block_Renderer::get_inner_blocks_from_navigation_post(),
 *   wp-includes/blocks/navigation.php:322-347, 7.1.5), so a draft reference is allowed (gb_publish makes it
 *   live) but renders the fallback until then.
 * - 7.0 overlays: `core/navigation` attribute `overlay` names a template part (`slug` or `theme//slug`) whose
 *   blocks replace the mobile overlay (get_overlay_blocks_from_template_part(), navigation.php:417-511, which
 *   reads a published `wp_template_part` of the active theme or the theme's file); parts of the
 *   `navigation-overlay` area (WP_TEMPLATE_PART_AREA_NAVIGATION_OVERLAY, block-template-utils.php:22-24) hold
 *   them, with `core/navigation-overlay-close` as the close button. overlaySupported() detects it (the block
 *   type's `overlay` attribute and the close block); when it is supported, `overlay` must name a part of the
 *   active theme (gb_not_found `{what: "template_part"}`, or `reason: "inactive_theme"`: core renders nothing
 *   for another theme's part). Without it `overlay` is an unknown attribute (gb_attr_unknown, L0 rule 5).
 *
 * Owner: GB-NAV. Spec: 01 §1, 03 §7.
 *
 * @package WPOS\GutenbergEngine\Document\Kinds
 */

namespace WPOS\GutenbergEngine\Document\Kinds;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Navigation
{
    public const BLOCK = 'core/navigation';
    public const OVERLAY_CLOSE = 'core/navigation-overlay-close';
    public const OVERLAY_AREA = 'navigation-overlay';

    /**
     * @param \Closure|null $post fn(int $id): ?array{type:string,status:string}
     * @param \Closure|null $part fn(string $theme, string $slug): bool, a template part exists (file or post)
     * @param \Closure|null $overlay fn(): bool, overlaySupported()
     */
    public function __construct(
        private readonly ?\Closure $post = null,
        private readonly ?\Closure $part = null,
        private readonly ?\Closure $overlay = null,
    ) {
    }

    /**
     * Refuse a `core/navigation` block whose references do not resolve.
     *
     * @param array<string,mixed> $attrs
     */
    public function check(array $attrs, string $path): void
    {
        // navigationMenuId is the legacy name of ref (navigation.php:521-523).
        $ref = $attrs['ref'] ?? ($attrs['navigationMenuId'] ?? null);
        if ($ref !== null) {
            $post = is_int($ref) && $ref > 0 ? $this->post($ref) : null;
            if ($post === null || $post['type'] !== 'wp_navigation' || $post['status'] === 'trash') {
                throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'navigation', 'id' => is_scalar($ref) ? (string) $ref : '', 'path' => $path]);
            }
        }
        $overlay = $attrs['overlay'] ?? null;
        if (is_string($overlay) && $overlay !== '' && $this->overlayOn()) {
            [$theme, $slug] = self::overlayId($overlay, $this->stylesheet());
            if ($theme !== $this->stylesheet()) {
                throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'template_part', 'id' => $theme . '//' . $slug, 'reason' => 'inactive_theme', 'path' => $path]);
            }
            if (!$this->part($theme, $slug)) {
                throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'template_part', 'id' => $theme . '//' . $slug, 'path' => $path]);
            }
        }
    }

    /**
     * Are 7.0 navigation overlays supported (core/navigation `overlay` attribute and the close block)?
     */
    public static function overlaySupported(): bool
    {
        if (!class_exists('\WP_Block_Type_Registry')) {
            return false;
        }
        $registry = \WP_Block_Type_Registry::get_instance();
        $nav = $registry->get_registered(self::BLOCK);
        return $nav !== null && isset($nav->attributes['overlay']) && $registry->is_registered(self::OVERLAY_CLOSE);
    }

    /**
     * [theme, slug] of an `overlay` value: `theme//slug`, or a slug of $stylesheet (navigation.php:425-436).
     *
     * @return array{0:string,1:string}
     */
    public static function overlayId(string $overlay, string $stylesheet): array
    {
        $parts = explode('//', $overlay, 2);
        return count($parts) === 2 ? [$parts[0], $parts[1]] : [$stylesheet, $overlay];
    }

    // ------------------------------------------------------------------

    /** @return array{type:string,status:string}|null */
    private function post(int $id): ?array
    {
        if ($this->post !== null) {
            return ($this->post)($id);
        }
        $p = function_exists('get_post') ? get_post($id) : null;
        return $p instanceof \WP_Post ? ['type' => (string) $p->post_type, 'status' => (string) $p->post_status] : null;
    }

    private function part(string $theme, string $slug): bool
    {
        if ($this->part !== null) {
            return (bool) ($this->part)($theme, $slug);
        }
        // get_block_template() finds the theme file or a stored post, drafts included (block-template-utils.php).
        return function_exists('get_block_template') && get_block_template($theme . '//' . $slug, 'wp_template_part') !== null;
    }

    private function overlayOn(): bool
    {
        return $this->overlay !== null ? (bool) ($this->overlay)() : self::overlaySupported();
    }

    private function stylesheet(): string
    {
        return function_exists('get_stylesheet') ? (string) get_stylesheet() : '';
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
