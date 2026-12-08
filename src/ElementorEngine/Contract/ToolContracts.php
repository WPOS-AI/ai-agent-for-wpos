<?php
/**
 * GENERATED from spec/elementor-engine/contracts/ (tools/*.json, common.json,
 * ability-scopes.json) by spec/elementor-engine/tools/gen-php.php. Do not
 * edit: change the contracts and regenerate.
 * tests/Unit/ElementorEngine/Contract/GeneratedContractsTest.php fails when
 * this file is stale.
 *
 * The contracts are kept as JSON text so empty objects stay objects on the
 * way to MCP clients (json_decode(..., false)) while the engine reads them as
 * arrays. `mcp_input_schema` is `input_schema` with every $ref inlined
 * (06 §2); a recursive $ref (node → elements → node) is cut at the first
 * repeat with a plain object schema.
 *
 * Each tool's `rest.path` keeps the backend's REST namespace (see
 * WPOS\Core\LegacyProtocol::NS_EWB_V2): the backend calls these routes by
 * that name, so the paths are wire protocol and are renamed only together
 * with the backend.
 *
 * @package WPOS\ElementorEngine\Contract
 */

namespace WPOS\ElementorEngine\Contract;

defined('ABSPATH') || exit;

final class ToolContracts
{
    /** Tool names, sorted. */
    public const NAMES = [
        'el_ability',
        'el_apply',
        'el_build',
        'el_create',
        'el_diff',
        'el_discard',
        'el_documents',
        'el_get',
        'el_kit',
        'el_kit_get',
        'el_preview',
        'el_publish',
        'el_push',
        'el_schema',
        'el_settings',
        'el_status',
        'el_verify',
        'el_widgets',
    ];

    /** @var array<string,mixed>|null */
    private static ?array $assoc = null;

    /** @var \stdClass|null */
    private static ?\stdClass $objects = null;

    /** @return array<string,mixed> the whole contract set, objects as arrays */
    public static function data(): array
    {
        return self::$assoc ??= json_decode(self::JSON, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed>|null one tool contract, or null for an unknown name */
    public static function tool(string $name): ?array
    {
        return self::data()['tools'][$name] ?? null;
    }

    /** @return array<string,mixed> common.json $defs */
    public static function commonDefs(): array
    {
        return self::data()['common_defs'];
    }

    /** @return array{elementor:?string,pro:?string,default:string,abilities:array<string,array{scope:string,bypasses_draft:bool}>} */
    public static function abilityScopes(): array
    {
        return self::data()['ability_scopes'];
    }

    /**
     * The MCP input schema of a tool as a JSON-ready value: top level is an
     * array (the SDK checks $schema['type']), nested empty objects stay
     * \stdClass so they encode as {}.
     *
     * @return array<string,mixed>
     */
    public static function mcpInputSchema(string $name): array
    {
        self::$objects ??= json_decode(self::JSON, false, 512, JSON_THROW_ON_ERROR);
        $schema = self::$objects->tools->{$name}->mcp_input_schema ?? null;
        if (!$schema instanceof \stdClass) {
            throw new \InvalidArgumentException('unknown tool ' . $name); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Programmer error with an internal tool name; never printed as HTML.
        }
        // A deep copy, so a caller cannot change the shared decoded tree.
        return get_object_vars(json_decode((string) json_encode($schema), false, 512, JSON_THROW_ON_ERROR));
    }

    private const JSON = <<<'JSON'
{
    "tools": {
        "el_ability": {
            "name": "el_ability",
            "kind": "mixed",
            "scope": "derived",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Run any ability Elementor registers (elementor/*), input passed through and result returned as Elementor gives it. Escape hatch for anything the typed el_* tools do not cover yet; scope depends on the ability.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/el/abilities/run"
            },
            "cli": {
                "command": "wpos el ability",
                "positional": [
                    "ability"
                ],
                "json": "input"
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "ability",
                    "input"
                ],
                "properties": {
                    "ability": {
                        "type": "string",
                        "pattern": "^elementor(-pro)?/[a-z0-9-]+$"
                    },
                    "input": {
                        "type": "object"
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "description": "Elementor's result, untouched."
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "ability",
                    "input"
                ],
                "properties": {
                    "ability": {
                        "type": "string",
                        "pattern": "^elementor(-pro)?/[a-z0-9-]+$"
                    },
                    "input": {
                        "type": "object"
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_v4_unavailable",
                "el_ability_error",
                "el_locked"
            ]
        },
        "el_apply": {
            "name": "el_apply",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Change elements in one call: add, set, move, copy, remove (V3 and V4, routed by element version), unlink a Pro global widget instance, or convert a non-Elementor post first. All-V3 batches save once and are atomic.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/ops"
            },
            "cli": {
                "command": "wpos el apply",
                "positional": [
                    "post_id"
                ],
                "file": "ops",
                "sugar": [
                    "add",
                    "set",
                    "mv",
                    "cp",
                    "rm",
                    "unlink"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id",
                    "ops"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "ops": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 200,
                        "items": {
                            "oneOf": [
                                {
                                    "type": "object",
                                    "required": [
                                        "op"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "add"
                                        },
                                        "node": {
                                            "$ref": "../common.json#/$defs/node"
                                        },
                                        "nodes": {
                                            "$ref": "../common.json#/$defs/nodes"
                                        },
                                        "parent": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "Parent element id; null = document root."
                                        },
                                        "position": {
                                            "$ref": "../common.json#/$defs/position"
                                        },
                                        "before": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        },
                                        "after": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "set"
                                        },
                                        "id": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        },
                                        "settings": {
                                            "type": "object"
                                        },
                                        "mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch",
                                            "description": "replace is V3 only."
                                        },
                                        "style": {
                                            "type": "string",
                                            "description": "V4 only: plain CSS."
                                        },
                                        "style_mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch",
                                            "description": "V4 only."
                                        },
                                        "classes": {
                                            "type": "array",
                                            "items": {
                                                "type": "string"
                                            },
                                            "description": "V4 only: global class labels."
                                        },
                                        "interactions": {
                                            "type": "array",
                                            "description": "V4 only."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "move"
                                        },
                                        "id": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        },
                                        "parent": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "Parent element id; null = document root."
                                        },
                                        "position": {
                                            "$ref": "../common.json#/$defs/position"
                                        },
                                        "before": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        },
                                        "after": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "copy"
                                        },
                                        "id": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        },
                                        "parent": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "Parent element id; null = document root."
                                        },
                                        "position": {
                                            "$ref": "../common.json#/$defs/position"
                                        },
                                        "before": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        },
                                        "after": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "remove"
                                        },
                                        "id": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "description": "V3, Elementor Pro: turn a global widget instance (widgetType \"global\" with a templateID) into a regular widget of the template's widget type with a copy of the template's current (published) settings, in the same place under a new id, as Pro's editor \"Unlink\" does. The op row reports the new id. A set on an instance is refused (el_global_widget) until it is unlinked.",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "unlink"
                                        },
                                        "id": {
                                            "$ref": "../common.json#/$defs/element_id"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "description": "Turn a non-Elementor post into an Elementor document: its content becomes one text-editor widget, or the layout it still stores from an earlier Elementor edit is resumed with its ids. Must be the first op.",
                                    "required": [
                                        "op",
                                        "from"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "convert"
                                        },
                                        "from": {
                                            "const": "content"
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            ]
                        }
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "$ref": "../common.json#/$defs/write_result"
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id",
                    "ops"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "ops": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 200,
                        "items": {
                            "oneOf": [
                                {
                                    "type": "object",
                                    "required": [
                                        "op"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "add"
                                        },
                                        "node": {
                                            "type": "object",
                                            "description": "Elementor native element JSON. Unknown keys are preserved.",
                                            "required": [
                                                "elType"
                                            ],
                                            "properties": {
                                                "id": {
                                                    "type": "string",
                                                    "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                                    "description": "Element id from el_get."
                                                },
                                                "ref": {
                                                    "type": "string",
                                                    "maxLength": 64,
                                                    "description": "Caller-chosen name mapped to the minted id in the result. Not stored."
                                                },
                                                "elType": {
                                                    "type": "string",
                                                    "minLength": 1
                                                },
                                                "widgetType": {
                                                    "type": "string",
                                                    "minLength": 1
                                                },
                                                "isInner": {
                                                    "type": "boolean"
                                                },
                                                "settings": {
                                                    "type": "object"
                                                },
                                                "styles": {
                                                    "type": "object"
                                                },
                                                "elements": {
                                                    "type": "array",
                                                    "items": {
                                                        "type": "object",
                                                        "description": "Elementor native element JSON, same shape as the enclosing node. Unknown keys are preserved.",
                                                        "additionalProperties": true
                                                    }
                                                }
                                            },
                                            "additionalProperties": true
                                        },
                                        "nodes": {
                                            "type": "array",
                                            "minItems": 1,
                                            "items": {
                                                "type": "object",
                                                "description": "Elementor native element JSON. Unknown keys are preserved.",
                                                "required": [
                                                    "elType"
                                                ],
                                                "properties": {
                                                    "id": {
                                                        "type": "string",
                                                        "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                                        "description": "Element id from el_get."
                                                    },
                                                    "ref": {
                                                        "type": "string",
                                                        "maxLength": 64,
                                                        "description": "Caller-chosen name mapped to the minted id in the result. Not stored."
                                                    },
                                                    "elType": {
                                                        "type": "string",
                                                        "minLength": 1
                                                    },
                                                    "widgetType": {
                                                        "type": "string",
                                                        "minLength": 1
                                                    },
                                                    "isInner": {
                                                        "type": "boolean"
                                                    },
                                                    "settings": {
                                                        "type": "object"
                                                    },
                                                    "styles": {
                                                        "type": "object"
                                                    },
                                                    "elements": {
                                                        "type": "array",
                                                        "items": {
                                                            "type": "object",
                                                            "description": "Elementor native element JSON, same shape as the enclosing node. Unknown keys are preserved.",
                                                            "additionalProperties": true
                                                        }
                                                    }
                                                },
                                                "additionalProperties": true
                                            }
                                        },
                                        "parent": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "Parent element id; null = document root."
                                        },
                                        "position": {
                                            "description": "Index among the parent's children, or first/last.",
                                            "oneOf": [
                                                {
                                                    "type": "integer",
                                                    "minimum": 0
                                                },
                                                {
                                                    "enum": [
                                                        "first",
                                                        "last"
                                                    ]
                                                }
                                            ]
                                        },
                                        "before": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        },
                                        "after": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "set"
                                        },
                                        "id": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        },
                                        "settings": {
                                            "type": "object"
                                        },
                                        "mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch",
                                            "description": "replace is V3 only."
                                        },
                                        "style": {
                                            "type": "string",
                                            "description": "V4 only: plain CSS."
                                        },
                                        "style_mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch",
                                            "description": "V4 only."
                                        },
                                        "classes": {
                                            "type": "array",
                                            "items": {
                                                "type": "string"
                                            },
                                            "description": "V4 only: global class labels."
                                        },
                                        "interactions": {
                                            "type": "array",
                                            "description": "V4 only."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "move"
                                        },
                                        "id": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        },
                                        "parent": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "Parent element id; null = document root."
                                        },
                                        "position": {
                                            "description": "Index among the parent's children, or first/last.",
                                            "oneOf": [
                                                {
                                                    "type": "integer",
                                                    "minimum": 0
                                                },
                                                {
                                                    "enum": [
                                                        "first",
                                                        "last"
                                                    ]
                                                }
                                            ]
                                        },
                                        "before": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        },
                                        "after": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "copy"
                                        },
                                        "id": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        },
                                        "parent": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "Parent element id; null = document root."
                                        },
                                        "position": {
                                            "description": "Index among the parent's children, or first/last.",
                                            "oneOf": [
                                                {
                                                    "type": "integer",
                                                    "minimum": 0
                                                },
                                                {
                                                    "enum": [
                                                        "first",
                                                        "last"
                                                    ]
                                                }
                                            ]
                                        },
                                        "before": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        },
                                        "after": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "remove"
                                        },
                                        "id": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "description": "V3, Elementor Pro: turn a global widget instance (widgetType \"global\" with a templateID) into a regular widget of the template's widget type with a copy of the template's current (published) settings, in the same place under a new id, as Pro's editor \"Unlink\" does. The op row reports the new id. A set on an instance is refused (el_global_widget) until it is unlinked.",
                                    "required": [
                                        "op",
                                        "id"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "unlink"
                                        },
                                        "id": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "description": "Turn a non-Elementor post into an Elementor document: its content becomes one text-editor widget, or the layout it still stores from an earlier Elementor edit is resumed with its ids. Must be the first op.",
                                    "required": [
                                        "op",
                                        "from"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "convert"
                                        },
                                        "from": {
                                            "const": "content"
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            ]
                        }
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → el_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_conflict",
                "el_locked",
                "el_busy",
                "el_too_large",
                "el_draft_stale",
                "el_draft_exists",
                "el_unknown_type",
                "el_bad_node",
                "el_bad_nesting",
                "el_duplicate_id",
                "el_v4_unavailable",
                "el_v4_invalid",
                "el_not_elementor",
                "el_element_not_found",
                "el_global_widget",
                "el_unknown_node",
                "el_ability_error",
                "el_corrupt_data"
            ]
        },
        "el_build": {
            "name": "el_build",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Insert a section or a whole page: format=xml uses Elementor's build-composition (V4); format=json takes native nodes (V3, V4 or both). mode=replace_children clears the parent (or the page) first.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/build"
            },
            "cli": {
                "command": "wpos el build",
                "positional": [
                    "post_id"
                ],
                "file": "content",
                "flags": {
                    "parent": "parent",
                    "at": "position",
                    "before": "before",
                    "after": "after",
                    "replace": {
                        "field": "mode",
                        "value": "replace_children"
                    }
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id",
                    "format",
                    "content"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "format": {
                        "enum": [
                            "xml",
                            "json"
                        ]
                    },
                    "content": {
                        "oneOf": [
                            {
                                "type": "string",
                                "description": "XML for format=xml."
                            },
                            {
                                "$ref": "../common.json#/$defs/nodes"
                            }
                        ]
                    },
                    "extras": {
                        "type": "object",
                        "description": "format=xml: element_config, style, classes, interactions as elementor/build-composition defines them.",
                        "properties": {
                            "element_config": {
                                "type": "object"
                            },
                            "style": {
                                "type": "object"
                            },
                            "classes": {
                                "type": "object"
                            },
                            "interactions": {
                                "type": "object"
                            }
                        },
                        "additionalProperties": false
                    },
                    "parent": {
                        "type": [
                            "string",
                            "null"
                        ],
                        "description": "Parent element id; null = document root."
                    },
                    "position": {
                        "$ref": "../common.json#/$defs/position"
                    },
                    "before": {
                        "$ref": "../common.json#/$defs/element_id"
                    },
                    "after": {
                        "$ref": "../common.json#/$defs/element_id"
                    },
                    "mode": {
                        "enum": [
                            "append",
                            "replace_children"
                        ],
                        "default": "append"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "$ref": "../common.json#/$defs/write_result"
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id",
                    "format",
                    "content"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "format": {
                        "enum": [
                            "xml",
                            "json"
                        ]
                    },
                    "content": {
                        "oneOf": [
                            {
                                "type": "string",
                                "description": "XML for format=xml."
                            },
                            {
                                "type": "array",
                                "minItems": 1,
                                "items": {
                                    "type": "object",
                                    "description": "Elementor native element JSON. Unknown keys are preserved.",
                                    "required": [
                                        "elType"
                                    ],
                                    "properties": {
                                        "id": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                            "description": "Element id from el_get."
                                        },
                                        "ref": {
                                            "type": "string",
                                            "maxLength": 64,
                                            "description": "Caller-chosen name mapped to the minted id in the result. Not stored."
                                        },
                                        "elType": {
                                            "type": "string",
                                            "minLength": 1
                                        },
                                        "widgetType": {
                                            "type": "string",
                                            "minLength": 1
                                        },
                                        "isInner": {
                                            "type": "boolean"
                                        },
                                        "settings": {
                                            "type": "object"
                                        },
                                        "styles": {
                                            "type": "object"
                                        },
                                        "elements": {
                                            "type": "array",
                                            "items": {
                                                "type": "object",
                                                "description": "Elementor native element JSON, same shape as the enclosing node. Unknown keys are preserved.",
                                                "additionalProperties": true
                                            }
                                        }
                                    },
                                    "additionalProperties": true
                                }
                            }
                        ]
                    },
                    "extras": {
                        "type": "object",
                        "description": "format=xml: element_config, style, classes, interactions as elementor/build-composition defines them.",
                        "properties": {
                            "element_config": {
                                "type": "object"
                            },
                            "style": {
                                "type": "object"
                            },
                            "classes": {
                                "type": "object"
                            },
                            "interactions": {
                                "type": "object"
                            }
                        },
                        "additionalProperties": false
                    },
                    "parent": {
                        "type": [
                            "string",
                            "null"
                        ],
                        "description": "Parent element id; null = document root."
                    },
                    "position": {
                        "description": "Index among the parent's children, or first/last.",
                        "oneOf": [
                            {
                                "type": "integer",
                                "minimum": 0
                            },
                            {
                                "enum": [
                                    "first",
                                    "last"
                                ]
                            }
                        ]
                    },
                    "before": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{1,64}$",
                        "description": "Element id from el_get."
                    },
                    "after": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{1,64}$",
                        "description": "Element id from el_get."
                    },
                    "mode": {
                        "enum": [
                            "append",
                            "replace_children"
                        ],
                        "default": "append"
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → el_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_conflict",
                "el_locked",
                "el_busy",
                "el_too_large",
                "el_draft_stale",
                "el_draft_exists",
                "el_unknown_type",
                "el_bad_node",
                "el_bad_nesting",
                "el_duplicate_id",
                "el_v4_unavailable",
                "el_v4_invalid",
                "el_not_elementor",
                "el_element_not_found",
                "el_ability_error",
                "el_corrupt_data"
            ]
        },
        "el_create": {
            "name": "el_create",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Create an Elementor page, post or library template, optionally with content in one go. Created as a draft unless status says otherwise.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/el/documents"
            },
            "cli": {
                "command": "wpos el new",
                "positional": [
                    "title"
                ],
                "file": "elements",
                "flags": {
                    "type": "type",
                    "status": "status",
                    "template": "template"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "title"
                ],
                "properties": {
                    "title": {
                        "type": "string",
                        "minLength": 1
                    },
                    "type": {
                        "enum": [
                            "page",
                            "post",
                            "template"
                        ],
                        "default": "page"
                    },
                    "template_type": {
                        "enum": [
                            "page",
                            "section",
                            "container"
                        ],
                        "description": "Library template type when type=template."
                    },
                    "status": {
                        "enum": [
                            "draft",
                            "publish",
                            "private",
                            "pending"
                        ],
                        "default": "draft"
                    },
                    "template": {
                        "type": "string",
                        "description": "Page template, e.g. elementor_canvas, elementor_header_footer."
                    },
                    "elements": {
                        "$ref": "../common.json#/$defs/nodes"
                    },
                    "settings": {
                        "type": "object"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "anyOf": [
                    {
                        "$ref": "../common.json#/$defs/write_result"
                    },
                    {
                        "$ref": "../common.json#/$defs/create_dry_run_result"
                    }
                ]
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "title"
                ],
                "properties": {
                    "title": {
                        "type": "string",
                        "minLength": 1
                    },
                    "type": {
                        "enum": [
                            "page",
                            "post",
                            "template"
                        ],
                        "default": "page"
                    },
                    "template_type": {
                        "enum": [
                            "page",
                            "section",
                            "container"
                        ],
                        "description": "Library template type when type=template."
                    },
                    "status": {
                        "enum": [
                            "draft",
                            "publish",
                            "private",
                            "pending"
                        ],
                        "default": "draft"
                    },
                    "template": {
                        "type": "string",
                        "description": "Page template, e.g. elementor_canvas, elementor_header_footer."
                    },
                    "elements": {
                        "type": "array",
                        "minItems": 1,
                        "items": {
                            "type": "object",
                            "description": "Elementor native element JSON. Unknown keys are preserved.",
                            "required": [
                                "elType"
                            ],
                            "properties": {
                                "id": {
                                    "type": "string",
                                    "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                    "description": "Element id from el_get."
                                },
                                "ref": {
                                    "type": "string",
                                    "maxLength": 64,
                                    "description": "Caller-chosen name mapped to the minted id in the result. Not stored."
                                },
                                "elType": {
                                    "type": "string",
                                    "minLength": 1
                                },
                                "widgetType": {
                                    "type": "string",
                                    "minLength": 1
                                },
                                "isInner": {
                                    "type": "boolean"
                                },
                                "settings": {
                                    "type": "object"
                                },
                                "styles": {
                                    "type": "object"
                                },
                                "elements": {
                                    "type": "array",
                                    "items": {
                                        "type": "object",
                                        "description": "Elementor native element JSON, same shape as the enclosing node. Unknown keys are preserved.",
                                        "additionalProperties": true
                                    }
                                }
                            },
                            "additionalProperties": true
                        }
                    },
                    "settings": {
                        "type": "object"
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → el_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_unknown_type",
                "el_bad_node",
                "el_bad_nesting",
                "el_duplicate_id",
                "el_v4_unavailable",
                "el_v4_invalid",
                "el_too_large"
            ]
        },
        "el_diff": {
            "name": "el_diff",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "What the draft changes compared with the live page, element by element.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/diff"
            },
            "cli": {
                "command": "wpos el diff",
                "positional": [
                    "post_id"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "has_draft",
                    "changes",
                    "base_hash"
                ],
                "properties": {
                    "has_draft": {
                        "type": "boolean"
                    },
                    "stale_draft": {
                        "type": "boolean"
                    },
                    "changes": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "change",
                                "id"
                            ],
                            "properties": {
                                "change": {
                                    "enum": [
                                        "added",
                                        "removed",
                                        "moved",
                                        "changed"
                                    ]
                                },
                                "id": {
                                    "type": "string"
                                },
                                "type": {
                                    "type": "string"
                                },
                                "keys": {
                                    "type": "array",
                                    "items": {
                                        "type": "string"
                                    }
                                }
                            }
                        }
                    },
                    "settings_changed": {
                        "type": "array",
                        "items": {
                            "type": "string"
                        }
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash",
                        "description": "The current base_hash a source-auto read reports (01 §5)."
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_corrupt_data"
            ]
        },
        "el_discard": {
            "name": "el_discard",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Throw away the acting user's draft; the live page is unchanged.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/discard"
            },
            "cli": {
                "command": "wpos el discard",
                "positional": [
                    "post_id"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "force": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "outcome",
                    "post_id",
                    "discarded",
                    "warnings"
                ],
                "properties": {
                    "outcome": {
                        "enum": [
                            "saved",
                            "noop"
                        ]
                    },
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "discarded": {
                        "type": "boolean"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    },
                    "undo": {
                        "type": "object"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → el_conflict."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_conflict",
                "el_locked",
                "el_busy",
                "el_not_elementor"
            ]
        },
        "el_documents": {
            "name": "el_documents",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "List Elementor documents (pages, posts, templates, theme parts) with their V3/V4 content and draft state.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/el/documents"
            },
            "cli": {
                "command": "wpos el ls",
                "flags": {
                    "search": "search",
                    "type": "type",
                    "v3": {
                        "field": "version",
                        "value": 3
                    },
                    "v4": {
                        "field": "version",
                        "value": 4
                    },
                    "limit": "per_page"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "search": {
                        "type": "string"
                    },
                    "type": {
                        "enum": [
                            "page",
                            "post",
                            "template",
                            "part",
                            "any"
                        ],
                        "default": "any"
                    },
                    "version": {
                        "enum": [
                            3,
                            4
                        ]
                    },
                    "status": {
                        "type": "string",
                        "default": "any"
                    },
                    "page": {
                        "type": "integer",
                        "minimum": 1,
                        "default": 1
                    },
                    "per_page": {
                        "type": "integer",
                        "minimum": 1,
                        "maximum": 100,
                        "default": 20
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "documents",
                    "total"
                ],
                "properties": {
                    "documents": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/document"
                        }
                    },
                    "total": {
                        "type": "integer"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "search": {
                        "type": "string"
                    },
                    "type": {
                        "enum": [
                            "page",
                            "post",
                            "template",
                            "part",
                            "any"
                        ],
                        "default": "any"
                    },
                    "version": {
                        "enum": [
                            3,
                            4
                        ]
                    },
                    "status": {
                        "type": "string",
                        "default": "any"
                    },
                    "page": {
                        "type": "integer",
                        "minimum": 1,
                        "default": 1
                    },
                    "per_page": {
                        "type": "integer",
                        "minimum": 1,
                        "maximum": 100,
                        "default": 20
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal"
            ]
        },
        "el_get": {
            "name": "el_get",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Read a document. view=outline (default, one line per element), tree (native JSON with settings), full (round-trips through el_push), v4 (Elementor's plain V4 settings + CSS for one element).",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}"
            },
            "cli": {
                "command": "wpos el get",
                "positional": [
                    "post_id"
                ],
                "flags": {
                    "id": "element_id",
                    "depth": "depth",
                    "tree": {
                        "field": "view",
                        "value": "tree"
                    },
                    "full": {
                        "field": "view",
                        "value": "full"
                    },
                    "v4": {
                        "field": "view",
                        "value": "v4"
                    },
                    "live": {
                        "field": "source",
                        "value": "live"
                    }
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "view": {
                        "enum": [
                            "outline",
                            "tree",
                            "full",
                            "v4"
                        ],
                        "default": "outline"
                    },
                    "element_id": {
                        "$ref": "../common.json#/$defs/element_id"
                    },
                    "depth": {
                        "type": "integer",
                        "minimum": 0
                    },
                    "source": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto"
                    },
                    "fields": {
                        "type": "array",
                        "items": {
                            "type": "string"
                        }
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "document"
                ],
                "properties": {
                    "document": {
                        "$ref": "../common.json#/$defs/document"
                    },
                    "outline": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/outline_line"
                        }
                    },
                    "elements": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/node"
                        }
                    },
                    "settings": {
                        "type": "object"
                    },
                    "v4": {
                        "type": "object"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    },
                    "popup": {
                        "type": "object",
                        "description": "view full of an Elementor Pro popup: its triggers and timing in el_settings popup shape, the groups that are on with their stored options. Pro keeps one copy, on the main post, whatever source is read.",
                        "properties": {
                            "triggers": {
                                "type": "object"
                            },
                            "timing": {
                                "type": "object"
                            }
                        }
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "view": {
                        "enum": [
                            "outline",
                            "tree",
                            "full",
                            "v4"
                        ],
                        "default": "outline"
                    },
                    "element_id": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{1,64}$",
                        "description": "Element id from el_get."
                    },
                    "depth": {
                        "type": "integer",
                        "minimum": 0
                    },
                    "source": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto"
                    },
                    "fields": {
                        "type": "array",
                        "items": {
                            "type": "string"
                        }
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_element_not_found",
                "el_too_large",
                "el_v4_unavailable",
                "el_corrupt_data"
            ]
        },
        "el_kit": {
            "name": "el_kit",
            "kind": "write",
            "scope": "admin",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Change the site-wide design system in one call: V4 classes, variables and default styles; V3 global colours and fonts.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/el/kit/ops"
            },
            "cli": {
                "command": "wpos el kit-apply",
                "file": "ops"
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "ops"
                ],
                "properties": {
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "ops": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 100,
                        "items": {
                            "type": "object",
                            "required": [
                                "op"
                            ],
                            "properties": {
                                "op": {
                                    "enum": [
                                        "class.create",
                                        "class.update",
                                        "class.delete",
                                        "class.reorder",
                                        "variable.create",
                                        "variable.update",
                                        "variable.delete",
                                        "default_style.set",
                                        "color.set",
                                        "color.delete",
                                        "font.set",
                                        "font.delete"
                                    ]
                                }
                            },
                            "additionalProperties": true
                        }
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "outcome",
                    "ops",
                    "warnings"
                ],
                "properties": {
                    "outcome": {
                        "enum": [
                            "saved",
                            "dry_run",
                            "noop",
                            "partial"
                        ]
                    },
                    "ops": {
                        "type": "array"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    },
                    "undo": {
                        "type": "object"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "ops"
                ],
                "properties": {
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "ops": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 100,
                        "items": {
                            "type": "object",
                            "required": [
                                "op"
                            ],
                            "properties": {
                                "op": {
                                    "enum": [
                                        "class.create",
                                        "class.update",
                                        "class.delete",
                                        "class.reorder",
                                        "variable.create",
                                        "variable.update",
                                        "variable.delete",
                                        "default_style.set",
                                        "color.set",
                                        "color.delete",
                                        "font.set",
                                        "font.delete"
                                    ]
                                }
                            },
                            "additionalProperties": true
                        }
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_v4_unavailable",
                "el_too_large",
                "el_ability_error"
            ]
        },
        "el_kit_get": {
            "name": "el_kit_get",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Design system of the active kit: V4 global classes and variables, V3 global colours and fonts, default styles per tag.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/el/kit"
            },
            "cli": {
                "command": "wpos el kit",
                "positional": [
                    "part",
                    "tag"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "part": {
                        "enum": [
                            "all",
                            "classes",
                            "variables",
                            "colors",
                            "fonts",
                            "styles"
                        ],
                        "default": "all"
                    },
                    "tag": {
                        "type": "string"
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "properties": {
                    "classes": {},
                    "variables": {},
                    "colors": {
                        "type": "array"
                    },
                    "fonts": {
                        "type": "array"
                    },
                    "styles": {}
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "part": {
                        "enum": [
                            "all",
                            "classes",
                            "variables",
                            "colors",
                            "fonts",
                            "styles"
                        ],
                        "default": "all"
                    },
                    "tag": {
                        "type": "string"
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_v4_unavailable"
            ]
        },
        "el_preview": {
            "name": "el_preview",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Single-use anonymous URL (up to 10 minutes) that renders the current draft, for checking your own work with a fetch or screenshot. Do not hand it to people; give them edit_url.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/preview"
            },
            "cli": {
                "command": "wpos el preview",
                "positional": [
                    "post_id"
                ],
                "local": {
                    "shot": "run wpos-browser on the URL at the given widths"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "ttl": {
                        "type": "integer",
                        "minimum": 30,
                        "maximum": 600,
                        "default": 600
                    },
                    "allow_private": {
                        "type": "boolean",
                        "default": false,
                        "description": "Required for private posts. Password-protected posts cannot be previewed."
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "url",
                    "expires_at",
                    "source"
                ],
                "properties": {
                    "url": {
                        "type": "string"
                    },
                    "expires_at": {
                        "type": "string"
                    },
                    "source": {
                        "enum": [
                            "draft",
                            "live",
                            "unpublished"
                        ]
                    },
                    "edit_url": {
                        "type": "string"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "ttl": {
                        "type": "integer",
                        "minimum": 30,
                        "maximum": 600,
                        "default": 600
                    },
                    "allow_private": {
                        "type": "boolean",
                        "default": false,
                        "description": "Required for private posts. Password-protected posts cannot be previewed."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_not_elementor"
            ]
        },
        "el_publish": {
            "name": "el_publish",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Make the draft live (V3 and V4 edits together) and keep the post status; status=publish also publishes a document that is not published yet.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/publish"
            },
            "cli": {
                "command": "wpos el publish",
                "positional": [
                    "post_id"
                ],
                "flags": {
                    "status": "status"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "status": {
                        "enum": [
                            "keep",
                            "publish"
                        ],
                        "default": "keep"
                    },
                    "force": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "outcome",
                    "post_id",
                    "base_hash",
                    "warnings",
                    "promoted",
                    "status"
                ],
                "properties": {
                    "outcome": {
                        "enum": [
                            "saved",
                            "noop"
                        ]
                    },
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    },
                    "promoted": {
                        "type": "boolean"
                    },
                    "status": {
                        "type": "string"
                    },
                    "view_url": {
                        "type": "string"
                    },
                    "undo": {
                        "type": "object"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → el_conflict."
                    },
                    "status": {
                        "enum": [
                            "keep",
                            "publish"
                        ],
                        "default": "keep"
                    },
                    "force": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_conflict",
                "el_locked",
                "el_busy",
                "el_not_elementor",
                "el_draft_stale",
                "el_corrupt_data"
            ]
        },
        "el_push": {
            "name": "el_push",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Replace the whole element tree (and optionally merge document settings) with the edited result of el_get view=full. Send base_hash from that read; without it the call is refused unless force is true.",
            "rest": {
                "method": "PUT",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/tree"
            },
            "cli": {
                "command": "wpos el push",
                "file": "document"
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id",
                    "elements"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "elements": {
                        "type": "array",
                        "description": "The whole new tree. An empty array empties the document; a publish/private document whose live page has elements can only be emptied with target live (Elementor shows the live elements for a draft without elements).",
                        "items": {
                            "$ref": "../common.json#/$defs/node"
                        }
                    },
                    "settings": {
                        "type": "object"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "$ref": "../common.json#/$defs/write_result"
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id",
                    "elements"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "elements": {
                        "type": "array",
                        "description": "The whole new tree. An empty array empties the document; a publish/private document whose live page has elements can only be emptied with target live (Elementor shows the live elements for a draft without elements).",
                        "items": {
                            "type": "object",
                            "description": "Elementor native element JSON. Unknown keys are preserved.",
                            "required": [
                                "elType"
                            ],
                            "properties": {
                                "id": {
                                    "type": "string",
                                    "pattern": "^[A-Za-z0-9_-]{1,64}$",
                                    "description": "Element id from el_get."
                                },
                                "ref": {
                                    "type": "string",
                                    "maxLength": 64,
                                    "description": "Caller-chosen name mapped to the minted id in the result. Not stored."
                                },
                                "elType": {
                                    "type": "string",
                                    "minLength": 1
                                },
                                "widgetType": {
                                    "type": "string",
                                    "minLength": 1
                                },
                                "isInner": {
                                    "type": "boolean"
                                },
                                "settings": {
                                    "type": "object"
                                },
                                "styles": {
                                    "type": "object"
                                },
                                "elements": {
                                    "type": "array",
                                    "items": {
                                        "type": "object",
                                        "description": "Elementor native element JSON, same shape as the enclosing node. Unknown keys are preserved.",
                                        "additionalProperties": true
                                    }
                                }
                            },
                            "additionalProperties": true
                        }
                    },
                    "settings": {
                        "type": "object"
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → el_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_conflict",
                "el_locked",
                "el_busy",
                "el_too_large",
                "el_draft_stale",
                "el_draft_exists",
                "el_unknown_type",
                "el_bad_node",
                "el_bad_nesting",
                "el_duplicate_id",
                "el_v4_unavailable",
                "el_v4_invalid",
                "el_not_elementor",
                "el_corrupt_data"
            ]
        },
        "el_schema": {
            "name": "el_schema",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Settings schema of one widget or layout type (JSON Schema from its Elementor controls for V3; Elementor's own schema for V4).",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/el/widgets/{type}"
            },
            "cli": {
                "command": "wpos el schema",
                "positional": [
                    "type"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "type"
                ],
                "properties": {
                    "type": {
                        "type": "string"
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "type",
                    "v",
                    "schema"
                ],
                "properties": {
                    "type": {
                        "type": "string"
                    },
                    "v": {
                        "enum": [
                            3,
                            4
                        ]
                    },
                    "elType": {
                        "type": "string"
                    },
                    "schema": {
                        "type": "object"
                    },
                    "guidance": {
                        "type": "string"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "type"
                ],
                "properties": {
                    "type": {
                        "type": "string"
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_unknown_type",
                "el_v4_unavailable",
                "el_ability_error"
            ]
        },
        "el_settings": {
            "name": "el_settings",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Patch document settings in the draft: title, page template, page settings (background, padding, hide title, custom CSS), and a popup's triggers and timing. Pass at least one of settings, title, template, popup. Only the keys passed change; null deletes a key.",
            "rest": {
                "method": "PATCH",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/settings"
            },
            "cli": {
                "command": "wpos el settings",
                "positional": [
                    "post_id"
                ],
                "kv": "settings",
                "flags": {
                    "title": "title",
                    "template": "template",
                    "popup": "popup"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "settings": {
                        "type": "object",
                        "minProperties": 1
                    },
                    "title": {
                        "type": "string",
                        "minLength": 1
                    },
                    "template": {
                        "type": "string",
                        "minLength": 1
                    },
                    "popup": {
                        "type": "object",
                        "minProperties": 1,
                        "additionalProperties": false,
                        "description": "Elementor Pro popup documents only: the popup's triggers and timing (Pro's _elementor_popup_display_settings). Keyed by Pro's group names (triggers: page_load, scrolling, scrolling_to, click, inactivity, exit_intent, adblock_detection; timing: page_views, sessions, times, url, sources, logged_in, devices, browsers, schedule). true turns a group on, an object turns it on and sets its options (e.g. {\"page_load\": {\"delay\": 3}}; null resets one to Pro's default), false or null turns it off; groups not named are kept. Pro keeps one copy, on the main post: it is saved at once, never in the draft.",
                        "properties": {
                            "triggers": {
                                "type": "object",
                                "minProperties": 1,
                                "additionalProperties": {
                                    "type": [
                                        "boolean",
                                        "null",
                                        "object"
                                    ]
                                }
                            },
                            "timing": {
                                "type": "object",
                                "minProperties": 1,
                                "additionalProperties": {
                                    "type": [
                                        "boolean",
                                        "null",
                                        "object"
                                    ]
                                }
                            }
                        }
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "$ref": "../common.json#/$defs/write_result"
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "settings": {
                        "type": "object",
                        "minProperties": 1
                    },
                    "title": {
                        "type": "string",
                        "minLength": 1
                    },
                    "template": {
                        "type": "string",
                        "minLength": 1
                    },
                    "popup": {
                        "type": "object",
                        "minProperties": 1,
                        "additionalProperties": false,
                        "description": "Elementor Pro popup documents only: the popup's triggers and timing (Pro's _elementor_popup_display_settings). Keyed by Pro's group names (triggers: page_load, scrolling, scrolling_to, click, inactivity, exit_intent, adblock_detection; timing: page_views, sessions, times, url, sources, logged_in, devices, browsers, schedule). true turns a group on, an object turns it on and sets its options (e.g. {\"page_load\": {\"delay\": 3}}; null resets one to Pro's default), false or null turns it off; groups not named are kept. Pro keeps one copy, on the main post: it is saved at once, never in the draft.",
                        "properties": {
                            "triggers": {
                                "type": "object",
                                "minProperties": 1,
                                "additionalProperties": {
                                    "type": [
                                        "boolean",
                                        "null",
                                        "object"
                                    ]
                                }
                            },
                            "timing": {
                                "type": "object",
                                "minProperties": 1,
                                "additionalProperties": {
                                    "type": [
                                        "boolean",
                                        "null",
                                        "object"
                                    ]
                                }
                            }
                        }
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → el_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for publish/private documents. live: save the main post directly."
                    },
                    "draft": {
                        "enum": [
                            "adopt",
                            "reset"
                        ],
                        "description": "Only when the draft is stale: keep editing it (adopt) or replace it with a copy of live (reset)."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false,
                        "description": "Render after saving and report elements that did not render."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Save even though the document holds elements this site cannot load; Elementor drops them on save and the result lists them."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks and other users' unsaved editor work (V3 writer), and a missing base_hash for el_push."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_conflict",
                "el_locked",
                "el_busy",
                "el_too_large",
                "el_draft_stale",
                "el_draft_exists",
                "el_not_elementor",
                "el_ability_error",
                "el_corrupt_data"
            ]
        },
        "el_status": {
            "name": "el_status",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "What this site can do with Elementor: versions, V3 and V4 availability (with blockers and how to fix them), containers vs sections, kit, limits. Call first.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/el/status"
            },
            "cli": {
                "command": "wpos el status"
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {},
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "elementor",
                    "v3",
                    "v4"
                ],
                "properties": {
                    "elementor": {
                        "type": "object",
                        "properties": {
                            "active": {
                                "type": "boolean"
                            },
                            "version": {
                                "type": [
                                    "string",
                                    "null"
                                ]
                            },
                            "pro": {
                                "type": [
                                    "string",
                                    "null"
                                ]
                            }
                        }
                    },
                    "layout": {
                        "type": "object",
                        "properties": {
                            "containers": {
                                "type": "boolean"
                            },
                            "sections": {
                                "type": "boolean"
                            }
                        }
                    },
                    "v3": {
                        "type": "object",
                        "properties": {
                            "available": {
                                "type": "boolean"
                            },
                            "writer": {
                                "enum": [
                                    "mutator",
                                    "ported",
                                    null
                                ]
                            }
                        }
                    },
                    "v4": {
                        "type": "object",
                        "properties": {
                            "available": {
                                "type": "boolean"
                            },
                            "access": {
                                "enum": [
                                    "registry",
                                    "abilities_api",
                                    "proxy",
                                    "none"
                                ]
                            },
                            "atomic_editor": {
                                "type": [
                                    "boolean",
                                    "null"
                                ]
                            },
                            "mcp_setting": {
                                "type": [
                                    "boolean",
                                    "null"
                                ]
                            },
                            "abilities": {
                                "type": "integer"
                            },
                            "blockers": {
                                "type": "array",
                                "items": {
                                    "type": "string"
                                }
                            }
                        }
                    },
                    "kit": {
                        "type": "object"
                    },
                    "limits": {
                        "type": "object"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [],
                "properties": {},
                "additionalProperties": false
            },
            "errors": [
                "el_internal"
            ]
        },
        "el_verify": {
            "name": "el_verify",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Render the document (draft or live) on the server and list elements that are saved but did not render (unknown or misplaced types).",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/el/documents/{post_id}/verify"
            },
            "cli": {
                "command": "wpos el verify",
                "positional": [
                    "post_id"
                ],
                "flags": {
                    "live": {
                        "field": "source",
                        "value": "live"
                    }
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "$ref": "../common.json#/$defs/post_id"
                    },
                    "source": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto"
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "$ref": "../common.json#/$defs/verify_result"
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "post_id"
                ],
                "properties": {
                    "post_id": {
                        "type": "integer",
                        "minimum": 1,
                        "description": "Elementor document (post) id."
                    },
                    "source": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto"
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_not_found",
                "el_corrupt_data"
            ]
        },
        "el_widgets": {
            "name": "el_widgets",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Widget and layout types this site can place: V3 widgets (core, Pro, add-ons, WPOS widgets) and V4 atomic types.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/el/widgets"
            },
            "cli": {
                "command": "wpos el widgets",
                "flags": {
                    "v3": {
                        "field": "version",
                        "value": 3
                    },
                    "v4": {
                        "field": "version",
                        "value": 4
                    },
                    "search": "search"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "version": {
                        "enum": [
                            3,
                            4
                        ]
                    },
                    "search": {
                        "type": "string"
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "widgets"
                ],
                "properties": {
                    "widgets": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "type",
                                "v"
                            ],
                            "properties": {
                                "type": {
                                    "type": "string"
                                },
                                "v": {
                                    "enum": [
                                        3,
                                        4
                                    ]
                                },
                                "elType": {
                                    "type": "string"
                                },
                                "title": {
                                    "type": "string"
                                },
                                "category": {
                                    "type": "string"
                                },
                                "source": {
                                    "type": "string"
                                }
                            }
                        }
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "version": {
                        "enum": [
                            3,
                            4
                        ]
                    },
                    "search": {
                        "type": "string"
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "el_invalid_input",
                "el_elementor_inactive",
                "el_forbidden",
                "el_internal",
                "el_ability_error"
            ]
        }
    },
    "common_defs": {
        "post_id": {
            "type": "integer",
            "minimum": 1,
            "description": "Elementor document (post) id."
        },
        "element_id": {
            "type": "string",
            "pattern": "^[A-Za-z0-9_-]{1,64}$",
            "description": "Element id from el_get."
        },
        "base_hash": {
            "type": "string",
            "pattern": "^[0-9a-f]{16}$",
            "description": "Concurrency token from the last read or write. Stale → el_conflict."
        },
        "node": {
            "type": "object",
            "description": "Elementor native element JSON. Unknown keys are preserved.",
            "required": [
                "elType"
            ],
            "properties": {
                "id": {
                    "$ref": "#/$defs/element_id"
                },
                "ref": {
                    "type": "string",
                    "maxLength": 64,
                    "description": "Caller-chosen name mapped to the minted id in the result. Not stored."
                },
                "elType": {
                    "type": "string",
                    "minLength": 1
                },
                "widgetType": {
                    "type": "string",
                    "minLength": 1
                },
                "isInner": {
                    "type": "boolean"
                },
                "settings": {
                    "type": "object"
                },
                "styles": {
                    "type": "object"
                },
                "elements": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/node"
                    }
                }
            },
            "additionalProperties": true
        },
        "nodes": {
            "type": "array",
            "minItems": 1,
            "items": {
                "$ref": "#/$defs/node"
            }
        },
        "position": {
            "description": "Index among the parent's children, or first/last.",
            "oneOf": [
                {
                    "type": "integer",
                    "minimum": 0
                },
                {
                    "enum": [
                        "first",
                        "last"
                    ]
                }
            ]
        },
        "warning": {
            "type": "object",
            "required": [
                "code",
                "message"
            ],
            "properties": {
                "code": {
                    "type": "string"
                },
                "message": {
                    "type": "string"
                },
                "i": {
                    "type": "integer"
                },
                "id": {
                    "type": "string"
                },
                "key": {
                    "type": "string"
                }
            }
        },
        "write_result": {
            "type": "object",
            "required": [
                "outcome",
                "post_id",
                "base_hash",
                "warnings"
            ],
            "properties": {
                "outcome": {
                    "enum": [
                        "saved",
                        "dry_run",
                        "noop",
                        "partial"
                    ],
                    "description": "A refused call returns the error envelope (07-errors.md), not a write_result."
                },
                "post_id": {
                    "$ref": "#/$defs/post_id"
                },
                "source": {
                    "enum": [
                        "draft",
                        "live",
                        "unpublished"
                    ]
                },
                "base_hash": {
                    "$ref": "#/$defs/base_hash"
                },
                "ops": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "required": [
                            "i",
                            "op",
                            "outcome"
                        ],
                        "properties": {
                            "i": {
                                "type": "integer"
                            },
                            "op": {
                                "type": "string"
                            },
                            "driver": {
                                "enum": [
                                    "v3",
                                    "v4"
                                ]
                            },
                            "outcome": {
                                "enum": [
                                    "saved",
                                    "dry_run",
                                    "noop",
                                    "failed",
                                    "skipped"
                                ]
                            },
                            "id": {
                                "type": "string"
                            },
                            "ref": {
                                "type": "string"
                            },
                            "error": {
                                "type": "object"
                            }
                        }
                    }
                },
                "refs": {
                    "type": "object",
                    "additionalProperties": {
                        "type": "string"
                    }
                },
                "warnings": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/warning"
                    }
                },
                "undo": {
                    "type": "object",
                    "properties": {
                        "run_id": {
                            "type": "string"
                        }
                    }
                },
                "verify": {
                    "$ref": "#/$defs/verify_result"
                },
                "edit_url": {
                    "type": "string"
                }
            }
        },
        "verify_result": {
            "type": "object",
            "required": [
                "rendered",
                "missing"
            ],
            "properties": {
                "rendered": {
                    "type": "boolean"
                },
                "missing": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "required": [
                            "id"
                        ],
                        "properties": {
                            "id": {
                                "type": "string"
                            },
                            "type": {
                                "type": "string"
                            },
                            "reason": {
                                "type": "string"
                            }
                        }
                    }
                },
                "html_bytes": {
                    "type": "integer"
                }
            }
        },
        "document": {
            "type": "object",
            "required": [
                "post_id",
                "title",
                "post_type",
                "status",
                "versions",
                "source",
                "base_hash"
            ],
            "properties": {
                "post_id": {
                    "$ref": "#/$defs/post_id"
                },
                "title": {
                    "type": "string"
                },
                "post_type": {
                    "type": "string"
                },
                "status": {
                    "type": "string"
                },
                "doc_type": {
                    "type": "string"
                },
                "edit_url": {
                    "type": "string"
                },
                "view_url": {
                    "type": "string"
                },
                "versions": {
                    "type": "array",
                    "items": {
                        "enum": [
                            3,
                            4
                        ]
                    }
                },
                "source": {
                    "enum": [
                        "draft",
                        "live",
                        "unpublished"
                    ]
                },
                "has_draft": {
                    "type": "boolean"
                },
                "base_hash": {
                    "$ref": "#/$defs/base_hash"
                },
                "locked_by": {
                    "type": [
                        "integer",
                        "null"
                    ]
                },
                "element_count": {
                    "type": "integer"
                }
            }
        },
        "outline_line": {
            "type": "object",
            "required": [
                "d",
                "id",
                "v",
                "t"
            ],
            "properties": {
                "d": {
                    "type": "integer",
                    "minimum": 0
                },
                "id": {
                    "type": "string"
                },
                "v": {
                    "enum": [
                        3,
                        4,
                        "unknown"
                    ]
                },
                "t": {
                    "type": "string"
                },
                "l": {
                    "type": "string"
                }
            }
        },
        "create_dry_run_result": {
            "type": "object",
            "description": "el_create with dry_run: everything is checked and nothing is inserted, so there is no post_id.",
            "required": [
                "outcome",
                "base_hash",
                "warnings"
            ],
            "properties": {
                "outcome": {
                    "const": "dry_run"
                },
                "source": {
                    "enum": [
                        "draft",
                        "live",
                        "unpublished"
                    ]
                },
                "base_hash": {
                    "$ref": "#/$defs/base_hash"
                },
                "refs": {
                    "type": "object",
                    "additionalProperties": {
                        "type": "string"
                    }
                },
                "warnings": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/warning"
                    }
                }
            }
        }
    },
    "ability_scopes": {
        "elementor": "4.3.5",
        "pro": "4.3.2",
        "default": "admin",
        "abilities": {
            "elementor/get-page-structure": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/update-page-settings": {
                "scope": "admin",
                "bypasses_draft": true
            },
            "elementor/create-page": {
                "scope": "admin",
                "bypasses_draft": true
            },
            "elementor/create-preview-link": {
                "scope": "write",
                "bypasses_draft": false
            },
            "elementor/publish-document": {
                "scope": "admin",
                "bypasses_draft": true
            },
            "elementor/style-best-practices": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/wordpress-best-practices": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/manage-global-variable": {
                "scope": "admin",
                "bypasses_draft": false
            },
            "elementor/manage-classes": {
                "scope": "admin",
                "bypasses_draft": false
            },
            "elementor/manage-default-styles": {
                "scope": "admin",
                "bypasses_draft": false
            },
            "elementor/get-default-styles": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/reorder-classes": {
                "scope": "admin",
                "bypasses_draft": false
            },
            "elementor/manage-global-variable-guide": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/get-widget-schema": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/get-widget-schemas": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/list-widget-schemas": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/list-dynamic-tags": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/build-composition": {
                "scope": "write",
                "bypasses_draft": false
            },
            "elementor/manage-elements": {
                "scope": "write",
                "bypasses_draft": false
            },
            "elementor/global-classes-resource": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/list-assets": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/global-variables-resource": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/interactions-schema-resource": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/list-resources": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/read-resource": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/list-components": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/manage-component": {
                "scope": "admin",
                "bypasses_draft": false
            },
            "elementor/list-posts": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/list-site-parts": {
                "scope": "read",
                "bypasses_draft": false
            },
            "elementor/manage-site-parts": {
                "scope": "admin",
                "bypasses_draft": false
            }
        }
    }
}
JSON;
}
