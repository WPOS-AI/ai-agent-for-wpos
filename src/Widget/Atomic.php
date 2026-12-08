<?php
/**
 * The one way in to atomic (Elementor V4) widgets, in every edition.
 *
 * registry() returns the real registry when the feature `atomic_widgets` is
 * allowed and its code is present, and NullAtomicRegistry otherwise (the
 * WordPress.org edition, which does not ship Widget/Atomic/AtomicRegistry and
 * the compiler). An add-on can supply its own through the
 * 'wpos_atomic_registry' filter.
 *
 * Also home to the pure naming rule that free code needs without the
 * compiler (elementType()).
 *
 * @package WPOS
 */

namespace WPOS\Widget;

use WPOS\Core\Edition;

defined('ABSPATH') || exit;

final class Atomic
{
    /** The site switch. Mirrored by Atomic\AtomicRegistry::ENABLED_OPTION. */
    public const ENABLED_OPTION = 'wpos_atomic_enabled';

    /** The filter over the switch. Mirrored by Atomic\AtomicRegistry::ENABLED_FILTER. */
    public const ENABLED_FILTER = 'wpos_atomic_enabled';

    /** @var AtomicRegistryContract|null */
    private static $registry = null;

    public static function registry(): AtomicRegistryContract
    {
        if (self::$registry !== null) {
            return self::$registry;
        }

        $supplied = function_exists('apply_filters') ? apply_filters('wpos_atomic_registry', null) : null;
        if ($supplied instanceof AtomicRegistryContract) {
            return self::$registry = $supplied;
        }

        if (Edition::allows('atomic_widgets') && class_exists(Atomic\AtomicRegistryAdapter::class)) {
            return self::$registry = new Atomic\AtomicRegistryAdapter();
        }

        return self::$registry = new NullAtomicRegistry();
    }

    /** Whether this edition has atomic widgets at all (not whether the site switched them on). */
    public static function inEdition(): bool
    {
        return !(self::registry() instanceof NullAtomicRegistry);
    }

    /** Test seam: forget the resolved registry. */
    public static function reset(): void
    {
        self::$registry = null;
    }

    /**
     * `mcp_cta` -> `ewb-mcp-cta`. Dashes because a V4 type is used as an XML tag
     * in elementor/build-composition, and reads better beside `e-heading`.
     * One-to-one for a canonical name, and never contains `--`, which is what
     * keeps child types out of its namespace.
     */
    public static function elementType(string $name): string
    {
        $slug = strtolower(preg_replace('/[^a-zA-Z0-9]+/', '-', $name) ?? $name);
        return 'ewb-' . trim($slug, '-');
    }
}
