<?php
/**
 * Responsive control normalisation (02 §3.3 "responsive suffixes"; port of
 * V3 Abilities src/Compat/ResponsiveNormaliser.php, shim 4).
 *
 * Elementor builds responsive controls in two shapes, possibly mixed in one
 * stack (Elementor 4.3.5 includes/base/controls-stack.php:868-1000,
 * add_responsive_control()):
 *  - expanded: one control per device, `{key}_{device}`, the copy carrying
 *    `responsive.max` (or `responsive.min` for min-direction devices such as
 *    widescreen) and `parent` (:930-985);
 *  - single: `is_responsive: true` with `responsive: []` or
 *    `responsive.devices` (:904-921, the additional-custom-breakpoints mode;
 *    the editor duplicates it per device in JS, the stored keys are the same).
 * Either way the stored setting keys are `{key}` for desktop and
 * `{key}_{device}` for every other active device.
 *
 * @package WPOS\ElementorEngine\Driver\V3\Schema
 */

namespace WPOS\ElementorEngine\Driver\V3\Schema;

defined('ABSPATH') || exit;

final class Responsive
{
    /**
     * Elementor's devices, largest first (Elementor 4.3.5
     * core/breakpoints/manager.php: widescreen, desktop, laptop,
     * tablet_extra, tablet, mobile_extra, mobile).
     */
    public const DEVICE_ORDER = ['widescreen', 'desktop', 'laptop', 'tablet_extra', 'tablet', 'mobile_extra', 'mobile'];

    /**
     * Every control that is not an attached device copy, mapped to its
     * non-desktop devices in DEVICE_ORDER (`[]` when not responsive).
     *
     * A control is a device copy when `dev = responsive.max ?? responsive.min`
     * is a non-desktop device, its key ends with `_{dev}` and the key without
     * the suffix is another control of the same stack. Otherwise its devices
     * are `(responsive.devices ?? $activeDevices)` when `is_responsive`, else
     * the devices of the copies attached to it; both filtered to the active
     * devices.
     *
     * @param array<string,mixed> $controls key => raw control args
     * @param list<string> $activeDevices active devices (desktop may be included)
     * @return array<string,list<string>>
     */
    public static function normalise(array $controls, array $activeDevices): array
    {
        $copies = [];
        foreach ($controls as $key => $control) {
            $key = (string) $key;
            $dev = self::copyDevice($key, $control);
            if ($dev === null) {
                continue;
            }
            $base = substr($key, 0, -strlen('_' . $dev));
            if ($base !== '' && array_key_exists($base, $controls)) {
                $copies[$key] = [$base, $dev];
            }
        }

        $attached = [];
        foreach ($copies as [$base, $dev]) {
            $attached[$base][] = $dev;
        }

        $out = [];
        foreach ($controls as $key => $control) {
            $key = (string) $key;
            if (isset($copies[$key])) {
                continue;
            }
            if (is_array($control) && !empty($control['is_responsive'])) {
                $responsive = is_array($control['responsive'] ?? null) ? $control['responsive'] : [];
                $devices = is_array($responsive['devices'] ?? null) ? $responsive['devices'] : $activeDevices;
                $out[$key] = self::ordered($devices, $activeDevices);
                continue;
            }
            $out[$key] = self::ordered($attached[$key] ?? [], $activeDevices);
        }
        return $out;
    }

    /**
     * The device a raw control is a copy for, or null.
     *
     * @param mixed $control
     */
    public static function copyDevice(string $key, $control): ?string
    {
        if (!is_array($control) || !is_array($control['responsive'] ?? null)) {
            return null;
        }
        $dev = $control['responsive']['max'] ?? ($control['responsive']['min'] ?? null);
        if (!is_string($dev) || $dev === 'desktop' || !in_array($dev, self::DEVICE_ORDER, true)) {
            return null;
        }
        $suffix = '_' . $dev;
        return strlen($key) > strlen($suffix) && str_ends_with($key, $suffix) ? $dev : null;
    }

    /**
     * Non-desktop devices in both lists, in DEVICE_ORDER.
     *
     * @param array<int|string,mixed> $devices
     * @param array<int|string,mixed> $active
     * @return list<string>
     */
    public static function ordered(array $devices, array $active): array
    {
        $out = [];
        foreach (self::DEVICE_ORDER as $device) {
            if ($device !== 'desktop' && in_array($device, $devices, true) && in_array($device, $active, true)) {
                $out[] = $device;
            }
        }
        return $out;
    }
}
