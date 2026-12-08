<?php
/**
 * The builders the Template Library can export and restore, and the gate for them.
 *
 * PHASE 0. Elementor is read by its own code and is never registered here. A builder is usable only when it has a registered adapter AND
 * multi-builder support is switched on (the WPOS_TEMPLATE_MULTI_BUILDER constant, or the wpos_template_multi_builder filter,
 * both off by default). In phase 0 no adapter exists, so nothing is usable and nothing changes for any site.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders;

if (!defined('ABSPATH')) {
    exit;
}

final class BuilderRegistry {

    /** Elementor: the verified builder, read by SnapshotBuilder / ApplyPlan / ApplyRunner. Never an adapter. */
    const ELEMENTOR = 'elementor';

    /** The builders the backend database accepts (templates_builder_check). Being listed does not make one usable. */
    const KNOWN = ['elementor', 'gutenberg', 'divi', 'custom'];

    /**
     * Builders that need their OWN switch on top of the multi-builder one: slug => [constant, filter]. Divi has not been tested against a
     * licensed Divi 4 or 5 install, so switching multi-builder support on for the block editor never switches Divi on with it.
     */
    const GATES = ['divi' => ['WPOS_TEMPLATE_DIVI', 'wpos_template_divi_enabled']];

    /** @var array<string,TemplateBuilderAdapter> */
    private static array $adapters = [];

    /** The WPOS backend asked, on an authenticated request, for other builders' templates on THIS request (see allowForThisRequest). */
    private static bool $requested = false;

    /**
     * Whether multi-builder support is on. Off unless the site says exactly true (the constant, then the filter), or the WPOS backend asked
     * for it on this very request. An explicit site setting always wins: a constant that is false keeps it off whatever the backend asks.
     */
    public static function enabled(): bool {
        if (defined('WPOS_TEMPLATE_MULTI_BUILDER')) {
            return WPOS_TEMPLATE_MULTI_BUILDER === true;
        }
        if (self::$requested) {
            return true;
        }
        return function_exists('apply_filters') && apply_filters('wpos_template_multi_builder', false) === true;
    }

    /**
     * The backend's own switch (TEMPLATE_MULTI_BUILDER) decides whether templates of another builder are in play, so a site does not need a
     * setting of its own. Called by the router for a request that already passed the site's key check (only the WPOS backend holds the key),
     * and forgotten when the request ends. It never opens a builder's OWN switch (Divi keeps WPOS_TEMPLATE_DIVI), and a site that set
     * WPOS_TEMPLATE_MULTI_BUILDER itself is not overridden.
     */
    public static function allowForThisRequest(): void {
        self::$requested = true;
    }

    /** Is the builder's own switch on? True for a builder that has none. Off unless the constant or the filter says exactly true. */
    public static function gateOpen(string $slug): bool {
        if (!isset(self::GATES[$slug])) {
            return true;
        }
        [$const, $filter] = self::GATES[$slug];
        if (defined($const)) {
            return constant($const) === true;
        }
        return function_exists('apply_filters') && apply_filters($filter, false) === true;
    }

    /** Registers an adapter. Refused for Elementor, for an unknown slug, for formats that are not integers >= 2, and for a second adapter of one slug. */
    public static function register(TemplateBuilderAdapter $adapter): bool {
        $slug = $adapter->slug();
        if ($slug === self::ELEMENTOR || !in_array($slug, self::KNOWN, true) || isset(self::$adapters[$slug])) {
            return false;
        }
        $formats = $adapter->formats();
        if (!$formats) {
            return false;
        }
        foreach ($formats as $f) {
            if (!is_int($f) || $f < 2) {
                return false;
            }
        }
        self::$adapters[$slug] = $adapter;
        return true;
    }

    /**
     * The adapter for a builder, or null: not registered, or multi-builder support is off.
     *
     * @param mixed $slug
     */
    public static function adapter($slug): ?TemplateBuilderAdapter {
        if (!is_string($slug) || !self::enabled() || !self::gateOpen($slug)) {
            return null;
        }
        return self::$adapters[$slug] ?? null;
    }

    /** The slugs that can be used now. Elementor is always one of them (it is read by its own code). */
    public static function usable(): array {
        $out = [self::ELEMENTOR];
        if (self::enabled()) {
            foreach (array_keys(self::$adapters) as $slug) {
                if (self::gateOpen((string) $slug)) {
                    $out[] = $slug;
                }
            }
        }
        return $out;
    }

    /**
     * Whether a manifest is one this site reads: Elementor as it always was (format 1), any other builder only through its adapter.
     *
     * @param mixed $manifest
     */
    public static function manifestReadable($manifest): bool {
        if (!is_array($manifest)) {
            return false;
        }
        $builder = $manifest['builder'] ?? null;
        $format  = $manifest['format'] ?? null;
        if ($builder === self::ELEMENTOR) {
            return $format === 1;
        }
        $adapter = self::adapter($builder);
        return $adapter !== null && is_int($format) && in_array($format, $adapter->formats(), true);
    }

    /** For tests: forget every registered adapter. */
    public static function reset(): void {
        self::$adapters  = [];
        self::$requested = false;
    }
}
