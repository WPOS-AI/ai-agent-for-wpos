<?php
/**
 * Request-shape checks for the widget write routes.
 *
 * The widget endpoints read their JSON body with `$body['x'] ?? ''` and hand the
 * result to typed functions, so a wrong JSON type either 500s (an array where a
 * string is expected is a TypeError) or is silently juggled: PHP's truthiness
 * makes {"active":"false"} the string "false", which is true, so a request to
 * DEACTIVATE a widget ACTIVATED it (M-juggle). And the activate / import paths
 * validated a widget in its stored shape (`templates.html`, `config.controls`)
 * with a validator that reads the flat shape (`html_template`, `controls`), so
 * every template check was a no-op there (M-validate).
 *
 * Pure functions, no WordPress — unit-testable.
 *
 * @package WPOS\Validation
 */

namespace WPOS\Validation;

defined('ABSPATH') || exit;

final class WidgetInput
{
    /** Flat-body fields that must be text when present. */
    private const STRING_FIELDS = ['name', 'title', 'icon', 'html_template', 'css_template', 'js_template', 'patch'];

    /** Every flat-body field flatError() checks (route `args` are built from this). */
    public const FLAT_FIELDS = [
        'name', 'title', 'icon', 'html_template', 'css_template', 'js_template', 'patch',
        'controls', 'data_source', 'is_active', 'active', 'theme_id',
    ];

    /**
     * A JSON value as a strict boolean, or null when it is not one.
     *
     * Accepts real booleans, 0/1, and the strings clients actually send
     * ("true"/"false", "1"/"0", "yes"/"no", "on"/"off"). Anything else is null,
     * so callers can refuse it instead of guessing.
     *
     * @param mixed $value
     */
    public static function bool($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) && ($value === 0 || $value === 1)) {
            return $value === 1;
        }
        if (is_string($value)) {
            $v = strtolower(trim($value));
            if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($v, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }
        return null;
    }

    /**
     * What is wrong with a widget body in the FLAT shape the write routes take
     * (name, title, icon, html_template, css_template, js_template, controls,
     * data_source, is_active, theme_id), or null when every present field has
     * the right type. Absent and null fields are the caller's business.
     *
     * @param array $body Decoded JSON body (or one entry of a bulk request)
     */
    public static function flatError(array $body): ?string
    {
        foreach (self::STRING_FIELDS as $field) {
            if (array_key_exists($field, $body) && $body[$field] !== null && !self::isText($body[$field])) {
                return sprintf('%s must be a string', $field);
            }
        }
        if (array_key_exists('controls', $body) && $body['controls'] !== null && !is_array($body['controls'])) {
            return 'controls must be an array';
        }
        if (array_key_exists('data_source', $body) && $body['data_source'] !== null && !is_array($body['data_source'])) {
            return 'data_source must be an object or null';
        }
        foreach (['is_active', 'active'] as $field) {
            if (array_key_exists($field, $body) && $body[$field] !== null && self::bool($body[$field]) === null) {
                return sprintf('%s must be a boolean', $field);
            }
        }
        if (array_key_exists('theme_id', $body) && $body['theme_id'] !== null && !self::isIntLike($body['theme_id'])) {
            return 'theme_id must be an integer or null';
        }
        return null;
    }

    /**
     * What is wrong with a widget in its STORED shape (`templates` and
     * `config` sub-objects, as export / import / the database carry it), or
     * null. `templates` may only hold html, css and js as text; `config` may
     * only hold controls (array), data_source (object or null) and options.
     */
    public static function nestedError(array $widget): ?string
    {
        foreach (['name', 'title', 'icon'] as $field) {
            if (array_key_exists($field, $widget) && $widget[$field] !== null && !self::isText($widget[$field])) {
                return sprintf('%s must be a string', $field);
            }
        }
        if (array_key_exists('templates', $widget) && $widget['templates'] !== null) {
            if (!is_array($widget['templates'])) {
                return 'templates must be an object with html, css and js';
            }
            foreach ($widget['templates'] as $key => $value) {
                if (!in_array($key, ['html', 'css', 'js'], true)) {
                    return sprintf('templates.%s is not a template (expected html, css or js)', $key);
                }
                if (!is_string($value)) {
                    return sprintf('templates.%s must be a string', $key);
                }
            }
        }
        if (array_key_exists('config', $widget) && $widget['config'] !== null) {
            if (!is_array($widget['config'])) {
                return 'config must be an object';
            }
            if (isset($widget['config']['controls']) && !is_array($widget['config']['controls'])) {
                return 'config.controls must be an array';
            }
            if (isset($widget['config']['data_source']) && !is_array($widget['config']['data_source'])) {
                return 'config.data_source must be an object or null';
            }
            if (isset($widget['config']['options']) && !is_array($widget['config']['options'])) {
                return 'config.options must be an object';
            }
        }
        return null;
    }

    /**
     * A widget in either shape, as the flat array WidgetValidator::validateWidget()
     * reads. Flat keys win when both are present (they are what the write
     * routes take); the nested `templates` / `config` shape is what
     * WidgetDefinition::toArray() and export produce.
     */
    public static function toFlat(array $widget): array
    {
        $templates = is_array($widget['templates'] ?? null) ? $widget['templates'] : [];
        $config    = is_array($widget['config'] ?? null) ? $widget['config'] : [];

        return [
            'name'          => is_string($widget['name'] ?? null) ? $widget['name'] : '',
            'title'         => is_string($widget['title'] ?? null) ? $widget['title'] : '',
            'html_template' => is_string($widget['html_template'] ?? null) ? $widget['html_template'] : (is_string($templates['html'] ?? null) ? $templates['html'] : ''),
            'css_template'  => is_string($widget['css_template'] ?? null) ? $widget['css_template'] : (is_string($templates['css'] ?? null) ? $templates['css'] : ''),
            'js_template'   => is_string($widget['js_template'] ?? null) ? $widget['js_template'] : (is_string($templates['js'] ?? null) ? $templates['js'] : ''),
            'controls'      => is_array($widget['controls'] ?? null) ? $widget['controls'] : (is_array($config['controls'] ?? null) ? $config['controls'] : []),
            'data_source'   => is_array($widget['data_source'] ?? null) ? $widget['data_source'] : (is_array($config['data_source'] ?? null) ? $config['data_source'] : null),
        ];
    }

    /** @param mixed $value */
    private static function isText($value): bool
    {
        return is_string($value) || is_int($value) || is_float($value);
    }

    /** @param mixed $value */
    private static function isIntLike($value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1);
    }
}
