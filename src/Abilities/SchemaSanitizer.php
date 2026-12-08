<?php
/**
 * Makes a plugin's ability schema safe to hand to an MCP client.
 *
 * Core validates an ability's input with WordPress's REST schema rules, which
 * are looser than JSON Schema: ACF ships `required: true` on individual
 * properties (draft-3 style) and an empty `properties` array, which PHP
 * encodes as `[]` (so it is dropped: no key says the same thing). WordPress accepts both. MCP clients validate tool schemas
 * against JSON Schema 2020-12 and drop the whole tool ("properties must be
 * object", "required must be array"), so an agent never sees the ability.
 *
 * This rewrites only what a strict validator rejects, and keeps the meaning:
 * per-property `required: true` is lifted into the parent's `required` list.
 * The ability still validates the real input with its own schema.
 *
 * @package WPOS\Abilities
 */

namespace WPOS\Abilities;

defined('ABSPATH') || exit;

final class SchemaSanitizer
{
    private const MAX_DEPTH = 12;

    /**
     * @param mixed $schema
     * @return array<string,mixed>
     */
    public static function clean($schema): array
    {
        $out = self::node($schema, 0);

        return is_array($out) ? $out : ['type' => 'object'];
    }

    /**
     * @param mixed $node
     * @return mixed
     */
    private static function node($node, int $depth)
    {
        if (!is_array($node) || $depth > self::MAX_DEPTH) {
            return is_array($node) ? ['type' => 'object'] : $node;
        }
        // A list where a schema object is expected (e.g. `[]`) says nothing.
        if ($node === [] || array_is_list($node)) {
            return ['type' => 'object'];
        }

        $out = [];
        $liftedRequired = [];

        foreach ($node as $key => $value) {
            switch ($key) {
                case 'properties':
                case 'patternProperties':
                case 'definitions':
                case '$defs':
                    if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                        break; // drop nonsense
                    }
                    $props = [];
                    foreach ($value as $name => $child) {
                        if (is_array($child) && ($child['required'] ?? null) === true && $key === 'properties') {
                            $liftedRequired[] = (string) $name;
                        }
                        $props[(string) $name] = self::node($child, $depth + 1);
                    }
                    // An empty map would encode as [] (PHP has one empty array), and
                    // an object placeholder does not survive the MCP SDK, which
                    // normalises schemas back to arrays. "No properties" and "no
                    // properties key" mean the same thing, so say it the safe way.
                    if ($props !== []) {
                        $out[$key] = $props;
                    }
                    break;

                case 'required':
                    if (is_array($value)) {
                        $names = array_values(array_unique(array_filter($value, 'is_string')));
                        if ($names !== []) {
                            $out['required'] = $names;
                        }
                    }
                    // A boolean here belongs to the parent; it was lifted there.
                    break;

                case 'items':
                case 'additionalProperties':
                case 'not':
                case 'if':
                case 'then':
                case 'else':
                case 'contains':
                case 'propertyNames':
                    if (is_bool($value)) {
                        $out[$key] = $value;
                    } elseif (is_array($value)) {
                        if ($key === 'items' && $value !== [] && array_is_list($value)) {
                            // Tuple form: keep the first member as the item schema.
                            $out[$key] = self::node($value[0], $depth + 1);
                        } elseif ($value !== []) {
                            $out[$key] = self::node($value, $depth + 1);
                        }
                    }
                    break;

                case 'anyOf':
                case 'oneOf':
                case 'allOf':
                    if (is_array($value) && $value !== []) {
                        $out[$key] = array_values(array_map(static fn ($v) => self::node($v, $depth + 1), $value));
                    }
                    break;

                case 'enum':
                    if (is_array($value) && $value !== []) {
                        $out['enum'] = array_values($value);
                    }
                    break;

                case 'type':
                    if (is_string($value) || (is_array($value) && $value !== [] && array_is_list($value))) {
                        $out['type'] = $value;
                    }
                    break;

                default:
                    $out[$key] = $value;
            }
        }

        if ($liftedRequired !== []) {
            $out['required'] = array_values(array_unique(array_merge($out['required'] ?? [], $liftedRequired)));
        }

        return $out;
    }
}
