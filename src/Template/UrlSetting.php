<?php
/**
 * A url / image / media control value that reads as both a string and an array.
 *
 * Elementor hands a url control over as ['url' => '', 'is_external' => '',
 * 'nofollow' => '', ...] and an image control as ['url' => '', 'id' => '', ...];
 * the widgets that ship with WPOS (and every widget written against them) read
 * `settings.link.url`. The authoring guide, and the V4 atomic compiler, treat
 * the same control as a bare URL string: `{{ settings.link|esc_url }}`. Handed
 * the array, that second form prints "Array" in an href (finding X7).
 *
 * This value serves both. `{{ settings.link }}` and `|esc_url` get the URL
 * (Stringable), `settings.link.url` / `.id` / `.is_external` still work
 * (ArrayAccess), and `is empty` / `|default('#')` treat an empty URL as empty
 * (Countable). `{% if settings.link %}` stays true either way: it was always
 * true for the array, which is never empty.
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

class UrlSetting implements \ArrayAccess, \Countable, \IteratorAggregate, \JsonSerializable, \Stringable {

    /**
     * Control types whose value Elementor stores as a ['url' => …] array.
     * `link` is ControlTypes' alias of `url` (both are Controls_Manager::URL).
     */
    private const URL_TYPES = ['url', 'link', 'image', 'media'];

    private array $data;

    public function __construct(array $data) {
        $this->data = $data;
    }

    public function __toString(): string {
        $url = $this->data['url'] ?? '';
        return is_scalar($url) ? (string) $url : '';
    }

    #[\ReturnTypeWillChange]
    public function offsetExists($offset): bool {
        return isset($this->data[$offset]);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($offset) {
        return $this->data[$offset] ?? null;
    }

    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $value): void {
        // Read-only: a template must not be able to edit the setting it reads.
    }

    #[\ReturnTypeWillChange]
    public function offsetUnset($offset): void {
        // Read-only, see offsetSet().
    }

    public function count(): int {
        return $this->__toString() === '' ? 0 : count($this->data);
    }

    public function getIterator(): \ArrayIterator {
        return new \ArrayIterator($this->data);
    }

    #[\ReturnTypeWillChange]
    public function jsonSerialize() {
        return $this->data;
    }

    /** The control value as Elementor stored it. */
    public function toArray(): array {
        return $this->data;
    }

    /**
     * $value, with a UrlSetting turned back into its array. For helpers that
     * branch on is_array() or read items as arrays (image(), |pluck, |where):
     * handed the object, they took none of their branches.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function unwrap($value) {
        return $value instanceof self ? $value->data : $value;
    }

    /**
     * Replace every url/image/media value in a settings array with a UrlSetting,
     * following the widget's control definitions (sections and repeater fields
     * included). Anything that is not an array carrying a 'url' key is left
     * exactly as it was, so a control default such as "#" stays a plain string.
     *
     * @param array $settings Settings as Elementor / the renderer produced them
     * @param array $controls The widget definition's controls (sections allowed)
     */
    public static function wrapSettings(array $settings, array $controls): array {
        foreach (self::typedControls($controls) as $name => $control) {
            if (!array_key_exists($name, $settings)) {
                continue;
            }
            $type  = $control['type'] ?? '';
            $value = $settings[$name];
            if (in_array($type, self::URL_TYPES, true)) {
                $settings[$name] = self::wrapValue($value);
            } elseif ($type === 'gallery' && is_array($value)) {
                // A gallery is a list of ['id' => …, 'url' => …] images.
                foreach ($value as $i => $image) {
                    $value[$i] = self::wrapValue($image);
                }
                $settings[$name] = $value;
            } elseif ($type === 'repeater' && is_array($value) && is_array($control['fields'] ?? null)) {
                foreach ($value as $i => $row) {
                    if (is_array($row)) {
                        $value[$i] = self::wrapSettings($row, $control['fields']);
                    }
                }
                $settings[$name] = $value;
            }
        }
        return $settings;
    }

    /** @return mixed */
    private static function wrapValue($value) {
        return is_array($value) && array_key_exists('url', $value) ? new self($value) : $value;
    }

    /** name => control, sections flattened. */
    private static function typedControls(array $controls): array {
        $out = [];
        foreach ($controls as $control) {
            if (!is_array($control)) {
                continue;
            }
            if (($control['type'] ?? '') === 'section' && is_array($control['controls'] ?? null)) {
                $out = array_merge($out, self::typedControls($control['controls']));
            } elseif (isset($control['name']) && is_string($control['name'])) {
                $out[$control['name']] = $control;
            }
        }
        return $out;
    }
}
