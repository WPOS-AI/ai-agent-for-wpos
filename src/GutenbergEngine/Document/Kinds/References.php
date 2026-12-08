<?php
/**
 * L0 reference checks of the blocks a write makes or changes (called by Validate\Structural after its rules):
 * blocks that point at another document must point at one that exists.
 *
 * - `core/block` (a synced pattern instance): `ref` names a `wp_block` post that is not trashed, else
 *   gb_not_found `{what: "pattern", id: "wp_block:<id>"}` (render_block_core_block() renders nothing for
 *   anything else, wp-includes/blocks/block.php:25-28, 7.1.5); its `content` attribute (pattern overrides,
 *   6.6+) names only overridable blocks of that pattern with their overridable attributes
 *   (Ops\Patterns::checkOverrides, gb_binding_unsupported).
 * - `core/navigation`: Document\Kinds\Navigation::check() (`ref`, 7.0 `overlay`).
 *
 * Without WordPress (unit tests of Structural) nothing is checked.
 *
 * Owner: GB-NAV / GB-PATTERNS-WRITE. Spec: 03 §2.11, 03 §5.1.
 *
 * @package WPOS\GutenbergEngine\Document\Kinds
 */

namespace WPOS\GutenbergEngine\Document\Kinds;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Catalog\BindingSources;
use WPOS\GutenbergEngine\Catalog\Patterns as PatternCatalog;
use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Ops\Patterns;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class References
{
    /**
     * @param \Closure|null $pattern fn(int $id): ?array{type:string,status:string,content:string}
     */
    public function __construct(
        private readonly ?\Closure $pattern = null,
        private readonly ?Navigation $navigation = null,
        private readonly ?BindingSources $bindings = null,
    ) {
    }

    /** Whether the checks can run (WordPress loaded, or test seams given). */
    public function active(): bool
    {
        return $this->pattern !== null || $this->navigation !== null || (function_exists('get_post') && function_exists('parse_blocks') && class_exists('\WP_Block_Type_Registry', false));
    }

    /**
     * Refuse $name's block at $path when a reference in $attrs does not resolve.
     *
     * @param array<string,mixed> $attrs
     */
    public function check(string $name, array $attrs, string $path): void
    {
        if ($name === 'core/block') {
            $ref = $attrs['ref'] ?? null;
            $post = is_int($ref) && $ref > 0 ? $this->pattern($ref) : null;
            if ($post === null || $post['type'] !== 'wp_block' || $post['status'] === 'trash') {
                throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'pattern', 'id' => 'wp_block:' . (is_scalar($ref) ? (string) $ref : ''), 'path' => $path]);
            }
            if (isset($attrs['content'])) {
                if (!is_array($attrs['content'])) {
                    throw EngineError::invalidInput('core/block content (pattern overrides) is an object {<metadata.name>: {<attr>: value}}', ['path' => $path]);
                }
                $slots = (new PatternCatalog($this->bindings ?? new BindingSources()))->overrides($post['content']);
                Patterns::checkOverrides('wp_block:' . $ref, $slots, $attrs['content']);
            }
            return;
        }
        if ($name === Navigation::BLOCK) {
            ($this->navigation ?? new Navigation())->check($attrs, $path);
        }
    }

    /** @return array{type:string,status:string,content:string}|null */
    private function pattern(int $id): ?array
    {
        if ($this->pattern !== null) {
            return ($this->pattern)($id);
        }
        $p = function_exists('get_post') ? get_post($id) : null;
        return $p instanceof \WP_Post ? ['type' => (string) $p->post_type, 'status' => (string) $p->post_status, 'content' => (string) $p->post_content] : null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
