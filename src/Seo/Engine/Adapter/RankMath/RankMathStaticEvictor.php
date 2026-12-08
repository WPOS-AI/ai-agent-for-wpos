<?php

declare(strict_types=1);

namespace WposSeo\Adapter\RankMath;

defined('ABSPATH') || exit;

use ReflectionClass;
use ReflectionException;

/**
 * Clears Rank Math's in-request meta caches (CONTRACT §7, Rank Math 1.0.272).
 *
 * Rank Math has NO SEO cache table — `can_invalidate` is false at the
 * persistence layer. The only thing to evict is the *in-request* memoised meta
 * Rank Math holds in `RankMath\Post\Post`, which resolves through the trait
 * `RankMath\Traits\Meta` and caches into:
 *   - static  `RankMath\Post\Post::$objects`     (the resolved Post objects)
 *   - static  `RankMath\Traits\Meta::$objects`   (per-object-type metadata map)
 *
 * Neither has a public reset API, so this evictor nulls them via reflection.
 * It is defensive: each target class/property may be absent (Rank Math not
 * loaded, or its internals changed between versions) — any miss is swallowed,
 * because the adapter already reads through get_post_meta() (the WP object
 * cache), so a stale Rank Math static never corrupts WPOS SEO's own verify.
 *
 * @codeCoverageIgnore Reflection over runtime-only Rank Math classes.
 */
final class RankMathStaticEvictor
{
    /**
     * Fully-qualified class => list of static array properties to reset to [].
     *
     * @var array<class-string|string, list<string>>
     */
    private const TARGETS = [
        'RankMath\\Post\\Post' => ['objects'],
        'RankMath\\Traits\\Meta' => ['objects'],
        'RankMath\\Helpers\\DB' => ['cache'],
    ];

    /**
     * Reset every known Rank Math in-request static cache. Safe to call when
     * Rank Math is not loaded (all targets simply absent).
     */
    public function evictAll(): void
    {
        foreach (self::TARGETS as $class => $properties) {
            if (!class_exists($class, false)) {
                continue;
            }
            foreach ($properties as $property) {
                $this->resetStaticArray($class, $property);
            }
        }
    }

    private function resetStaticArray(string $class, string $property): void
    {
        try {
            $ref = new ReflectionClass($class);
            if (!$ref->hasProperty($property)) {
                return;
            }
            $prop = $ref->getProperty($property);
            if (!$prop->isStatic()) {
                return;
            }
            $prop->setValue(null, []);
        } catch (ReflectionException) {
            // Property/class shape changed across Rank Math versions — ignore;
            // the adapter never relies on Rank Math's cache for correctness.
        }
    }
}
