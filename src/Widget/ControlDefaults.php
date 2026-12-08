<?php
/**
 * Control defaults, applied the way a rendered widget would see them.
 *
 * Elementor supplies control defaults when it renders a widget, so a page never
 * needs them spelled out. Anything that renders a widget WITHOUT Elementor (the
 * agent's test-render, the seed-widget check) has to apply them itself, and the
 * controls are nested: sections hold controls and repeaters hold fields. The
 * test-render read only the top level of the controls list, which is nothing
 * but sections, so it applied no default at all and rendered every widget empty
 * (H12). This walks the whole tree.
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

final class ControlDefaults {

    /**
     * Fill unset, null and empty-string settings from each control's default.
     * 0, false, '0' and an explicit empty array are values, not gaps.
     *
     * Sections are descended into. Every row of a repeater that has settings
     * gets its FIELD defaults too; a repeater with no rows takes the control's
     * own default (its sample rows).
     *
     * @param array $controls Widget controls (sections allowed)
     * @param array $settings Settings to complete
     */
    public static function apply(array $controls, array $settings): array {
        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }

            if (($control['type'] ?? '') === 'section' && is_array($control['controls'] ?? null)) {
                $settings = self::apply($control['controls'], $settings);
                continue;
            }

            $name = $control['name'] ?? null;
            if (!is_string($name) || $name === '') {
                continue;
            }

            $missing = !isset($settings[$name]) || $settings[$name] === '';
            if ($missing && array_key_exists('default', $control)) {
                $settings[$name] = $control['default'];
            }

            if (($control['type'] ?? '') === 'repeater' && is_array($control['fields'] ?? null) && is_array($settings[$name] ?? null)) {
                foreach ($settings[$name] as $i => $row) {
                    if (is_array($row)) {
                        $settings[$name][$i] = self::apply($control['fields'], $row);
                    }
                }
            }
        }

        return $settings;
    }
}
