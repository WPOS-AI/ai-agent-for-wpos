<?php
namespace WPOS\BuilderBridge\Builders;

defined('ABSPATH') || exit;

/**
 * Contract for all page builder adapters.
 *
 * Converts between Divi's native storage format and the unified WpcElement
 * array model. Claude only ever sees WpcElements.
 *
 * WpcElement schema:
 * {
 *   id:         string  — stable opaque client ID  (e.g. "dv_abc123")
 *   type:       string  — semantic type: heading|text|image|button|html|video|spacer|divider|section|row|column
 *                         Divi modules: blurb|cta|testimonial|team_member|fullwidth_header|accordion|toggle|slider|slide|tabs|tab|pricing_tables|pricing_table|countdown|number_counter
 *   content?:   object  — { text?, html?, src?, alt?, caption?, label?, url?, level? }
 *   style?:     object  — { align?, color?, background?, padding?, margin?, font_size?, font_weight?, custom_css? }
 *   children?:  array   — nested WpcElements (for section/row/column)
 *   _builder:   string  — "divi4"|"divi5"  — opaque, echoed back on write
 *   _native_id: string  — Divi-internal element ID — opaque, echoed back on write
 *   divi_attrs?: object — flat dict of all raw Divi shortcode attributes (preserved through round-trips)
 *   specialty?: bool   — true if section has specialty="on" (different column structure)
 *   fullwidth?: bool   — true if section has fullwidth="on" (full-width section)
 *   inner?:     bool   — true if row/column is nested inside a specialty section (et_pb_row_inner/et_pb_column_inner)
 * }
 */
interface BuilderInterface {

    /**
     * Returns true if this builder plugin/theme is active on this WordPress install.
     */
    public function detect(): bool;

    /**
     * Returns true if a specific post was built with this builder.
     */
    public function isBuilderUsed( int $postId ): bool;

    /**
     * Returns the builder slug used in _builder field.
     * One of: divi4, divi5
     */
    public function getSlug(): string;

    /**
     * Read the full WpcElement tree from a post.
     * Returns an array of top-level WpcElements (may be nested).
     */
    public function read( int $postId ): array;

    /**
     * Full-replace write: overwrites all builder content on the post.
     * Returns true on success, WP_Error on failure.
     */
    public function write( int $postId, array $elements ): bool|\WP_Error;

    /**
     * Targeted patch: update a single element identified by its _native_id.
     * $patch is a partial WpcElement — only keys present will be merged.
     * Returns true on success, WP_Error on failure.
     */
    public function updateElement( int $postId, string $nativeId, array $patch ): bool|\WP_Error;

    /**
     * Read page-level builder settings (layout, background, custom CSS, etc.)
     */
    public function getPageSettings(int $postId): array;

    /**
     * Write page-level builder settings.
     */
    public function setPageSettings(int $postId, array $settings): bool|\WP_Error;
}
