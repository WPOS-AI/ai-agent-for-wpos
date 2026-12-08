<?php
/**
 * Block names of the plugin's widget blocks, new and pre-rename.
 *
 * Widget blocks are registered as `wpos/<slug>`. Before the WPOS rename they
 * were `wpcursor-ewb/<slug>`, and that name is saved in the post_content of
 * every page that used one (`<!-- wp:wpcursor-ewb/<slug> ... /-->`). Stored
 * content is never rewritten, so the old name stays registered (hidden from
 * the inserter, same render) and every reader of post_content accepts both.
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

final class BlockNames
{
    /** Namespace new blocks are inserted under. */
    public const NS = 'wpos';

    /** Pre-rename namespace, still found in saved post content (old-name alias). */
    public const LEGACY_NS = 'wpcursor-ewb';

    /** Both namespaces, the current one first. */
    public const NAMESPACES = [self::NS, self::LEGACY_NS];

    /** Whether $blockName is one of the plugin's widget blocks, under either namespace. */
    public static function isOurs(string $blockName): bool
    {
        return self::slugOf($blockName) !== null;
    }

    /** The <slug> of `wpos/<slug>` or `wpcursor-ewb/<slug>`; null for any other block. */
    public static function slugOf(string $blockName): ?string
    {
        foreach (self::NAMESPACES as $ns) {
            $prefix = $ns . '/';
            if (strncmp($blockName, $prefix, strlen($prefix)) === 0 && strlen($blockName) > strlen($prefix)) {
                return substr($blockName, strlen($prefix));
            }
        }

        return null;
    }

    /** The pre-rename name a block was saved under: wpos/x => wpcursor-ewb/x. */
    public static function legacyName(string $slug): string
    {
        return self::LEGACY_NS . '/' . $slug;
    }

    /** Regex alternation of both namespaces, for patterns over post_content. */
    public static function namespacePattern(): string
    {
        return '(?:' . implode('|', array_map(static fn($ns) => preg_quote($ns, '#'), self::NAMESPACES)) . ')';
    }
}
