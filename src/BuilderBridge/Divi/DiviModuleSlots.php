<?php
/**
 * The pool of pre-declared Divi 4 module classes, and which widget holds which.
 *
 * Divi 4 wants one ET_Builder_Module class per module (it keeps per-class
 * state, see WposDiviModule), and EWB widgets are user-defined, so their
 * count is not known in advance. Instead of declaring a class per widget at
 * runtime, the plugin ships POOL_SIZE empty classes
 * (Stubs/DiviModuleSlot001.php ... DiviModuleSlotNNN.php, each a bare
 * `extends DiviModuleSlot`) and binds each active widget's shortcode slug to
 * one of them for the request.
 *
 * Which slot a widget holds is remembered in an option, so a widget keeps the
 * same class across requests (as the old per-widget class name did). A slot
 * whose widget is no longer active is handed out again only when the pool has
 * no never-used slot left.
 *
 * This class has no parent and never touches a Divi class, so it is safe to
 * load on any site.
 */

namespace WPOS\BuilderBridge\Divi;

defined('ABSPATH') || exit;

final class DiviModuleSlots
{
    /** Number of shipped slot classes (Stubs/DiviModuleSlot001 ... 064). */
    public const POOL_SIZE = 64;

    /** Option: [safeName => slot number]. */
    public const OPTION = 'wpos_divi_module_slots';

    /** @var array<string,string> slot class => shortcode slug, for this request */
    private static array $slugByClass = [];

    /** @var string[] safeNames that found no free slot this request */
    private static array $unslotted = [];

    /** Fully qualified class name of slot $n (1-based). */
    public static function className(int $n): string
    {
        return __NAMESPACE__ . '\\Stubs\\DiviModuleSlot' . sprintf('%03d', $n);
    }

    /**
     * Assign a slot to each widget, reusing remembered assignments.
     *
     * @param string[]        $safeNames Active widgets, in registration order.
     * @param array<string,int> $remembered Stored assignment (safeName => slot).
     * @return array{0: array<string,int>, 1: array<string,int>, 2: string[]}
     *         [assignment for $safeNames, map to store, safeNames left without a slot]
     */
    public static function assign(array $safeNames, array $remembered, int $poolSize = self::POOL_SIZE): array
    {
        // Keep only valid, unique remembered slots.
        $map = [];
        $taken = [];
        foreach ($remembered as $safeName => $slot) {
            $safeName = (string) $safeName; // a numeric name comes back as an int key
            $slot = (int) $slot;
            if ($safeName === '' || $slot < 1 || $slot > $poolSize || isset($taken[$slot])) {
                continue;
            }
            $map[$safeName] = $slot;
            $taken[$slot] = $safeName;
        }

        $active = array_fill_keys($safeNames, true);
        $assigned = [];
        $pending = [];
        foreach ($safeNames as $safeName) {
            if (isset($assigned[$safeName])) {
                continue;
            }
            if (isset($map[$safeName])) {
                $assigned[$safeName] = $map[$safeName];
            } else {
                $pending[] = $safeName;
            }
        }

        $unslotted = [];
        $next = 1;
        foreach ($pending as $safeName) {
            // A never-used slot first.
            while ($next <= $poolSize && isset($taken[$next])) {
                $next++;
            }
            if ($next <= $poolSize) {
                $slot = $next;
            } else {
                // Then one held by a widget that is not active now.
                $slot = null;
                foreach ($taken as $n => $holder) {
                    if (!isset($active[$holder])) {
                        $slot = $n;
                        unset($map[$holder]);
                        break;
                    }
                }
                if ($slot === null) {
                    $unslotted[] = $safeName;
                    continue;
                }
            }
            $taken[$slot] = $safeName;
            $map[$safeName] = $slot;
            $assigned[$safeName] = $slot;
        }

        return [$assigned, $map, $unslotted];
    }

    /**
     * Assign slots for this request's widgets, persisting new assignments.
     *
     * @param string[] $safeNames
     * @return array<string,int> safeName => slot number
     */
    public static function allocate(array $safeNames): array
    {
        $stored = function_exists('get_option') ? get_option(self::OPTION, []) : [];
        $stored = is_array($stored) ? $stored : [];

        [$assigned, $map, $unslotted] = self::assign($safeNames, $stored);

        if ($map !== $stored && function_exists('update_option')) {
            update_option(self::OPTION, $map, false);
        }

        self::$unslotted = $unslotted;
        if ($unslotted) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            \error_log(sprintf(
                'WPOS: Divi 4 module pool exhausted (%d slots); not registered as Divi 4 modules: %s. Their shortcodes still render.',
                self::POOL_SIZE,
                implode(', ', $unslotted)
            ));
            if (function_exists('do_action')) {
                do_action('wpos/divi/module_slots_exhausted', $unslotted, self::POOL_SIZE);
            }
        }

        return $assigned;
    }

    /** Bind a slot class to the shortcode slug it stands for in this request. */
    public static function bind(string $class, string $slug): void
    {
        self::$slugByClass[$class] = $slug;
    }

    /** The shortcode slug bound to a slot class, or null. */
    public static function slugFor(string $class): ?string
    {
        return self::$slugByClass[$class] ?? null;
    }

    /** Widgets that found no slot in the last allocation (for diagnostics). */
    public static function unslotted(): array
    {
        return self::$unslotted;
    }
}
