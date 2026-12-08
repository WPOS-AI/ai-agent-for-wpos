<?php
/**
 * GENERATED from spec/gutenberg-engine/contracts/ (tools/*.json, common.json,
 * ability-scopes.json) by spec/gutenberg-engine/tools/gen-php.php. Do not
 * edit: change the contracts and regenerate.
 * tests/Unit/GutenbergEngine/Contract/GeneratedContractsTest.php fails when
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
 * @package WPOS\GutenbergEngine\Contract
 */

namespace WPOS\GutenbergEngine\Contract;

defined('ABSPATH') || exit;

final class ToolContracts
{
    /** Tool names, sorted. */
    public const NAMES = [
        'gb_ability',
        'gb_apply',
        'gb_blocks',
        'gb_build',
        'gb_convert',
        'gb_create',
        'gb_diff',
        'gb_discard',
        'gb_documents',
        'gb_get',
        'gb_kit',
        'gb_kit_get',
        'gb_media',
        'gb_patterns',
        'gb_preview',
        'gb_publish',
        'gb_push',
        'gb_schema',
        'gb_settings',
        'gb_site',
        'gb_status',
        'gb_theme',
        'gb_validate',
        'gb_verify',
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

    /** @return array{wordpress:?string,default:string,abilities:array<string,array{scope:string,bypasses_draft:bool}>} */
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
        "gb_ability": {
            "name": "gb_ability",
            "kind": "mixed",
            "scope": "derived",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Run any ability registered with the WordPress Abilities API, input passed through and result returned untouched. Escape hatch for what the typed gb_* tools do not cover; scope per ability (unknown ids are admin). Not for elementor/* or wpos/gb-*.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/abilities/run"
            },
            "cli": {
                "command": "wpos gb ability",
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
                        "pattern": "^[a-z0-9-]+/[a-z0-9-]+$",
                        "maxLength": 200
                    },
                    "input": {
                        "type": [
                            "object",
                            "array",
                            "string",
                            "number",
                            "integer",
                            "boolean",
                            "null"
                        ]
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "result",
                    "warnings"
                ],
                "properties": {
                    "result": {
                        "description": "The ability's result, untouched."
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    }
                }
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
                        "pattern": "^[a-z0-9-]+/[a-z0-9-]+$",
                        "maxLength": 200
                    },
                    "input": {
                        "type": [
                            "object",
                            "array",
                            "string",
                            "number",
                            "integer",
                            "boolean",
                            "null"
                        ]
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_ability_error",
                "gb_unsupported_feature"
            ]
        },
        "gb_apply": {
            "name": "gb_apply",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Change blocks in one call: insert, set, set_style, replace, move, copy, remove, wrap, unwrap, transform, insert_pattern, bind, lock, rename. Address blocks by path, bid or selector. Atomic: all ops saved once, or nothing.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/document/ops"
            },
            "cli": {
                "command": "wpos gb apply",
                "positional": [
                    "doc"
                ],
                "file": "ops",
                "sugar": [
                    "add",
                    "set",
                    "style",
                    "mv",
                    "cp",
                    "rm"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "doc",
                    "ops"
                ],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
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
                                            "const": "insert"
                                        },
                                        "node": {
                                            "$ref": "../common.json#/$defs/node_input"
                                        },
                                        "nodes": {
                                            "type": "array",
                                            "minItems": 1,
                                            "items": {
                                                "$ref": "../common.json#/$defs/node_input"
                                            }
                                        },
                                        "parent": {
                                            "$ref": "../common.json#/$defs/parent"
                                        },
                                        "position": {
                                            "$ref": "../common.json#/$defs/position"
                                        },
                                        "before": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "after": {
                                            "$ref": "../common.json#/$defs/address"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "set"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "attrs": {
                                            "type": "object"
                                        },
                                        "mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch"
                                        },
                                        "html": {
                                            "type": "string",
                                            "description": "Saved markup for this block, e.g. from a runtime materialize job."
                                        },
                                        "job": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{16,128}$"
                                        },
                                        "sideload": {
                                            "type": "boolean"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target",
                                        "style"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "set_style"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "style": {
                                            "type": "object",
                                            "description": "The block style attribute shape; preset references as var:preset|<type>|<slug> (03 §2.3)."
                                        },
                                        "mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "replace"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "node": {
                                            "$ref": "../common.json#/$defs/node_input"
                                        },
                                        "nodes": {
                                            "type": "array",
                                            "minItems": 1,
                                            "items": {
                                                "$ref": "../common.json#/$defs/node_input"
                                            }
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "move"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "parent": {
                                            "$ref": "../common.json#/$defs/parent"
                                        },
                                        "position": {
                                            "$ref": "../common.json#/$defs/position"
                                        },
                                        "before": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "after": {
                                            "$ref": "../common.json#/$defs/address"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "copy"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "ref": {
                                            "type": "string",
                                            "minLength": 1,
                                            "maxLength": 64,
                                            "description": "Caller-chosen name for the copy; the result's refs map it to the new path (as a node_input ref). Not stored."
                                        },
                                        "parent": {
                                            "$ref": "../common.json#/$defs/parent"
                                        },
                                        "position": {
                                            "$ref": "../common.json#/$defs/position"
                                        },
                                        "before": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "after": {
                                            "$ref": "../common.json#/$defs/address"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "remove"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "targets",
                                        "with"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "wrap"
                                        },
                                        "targets": {
                                            "type": "array",
                                            "minItems": 1,
                                            "maxItems": 200,
                                            "items": {
                                                "$ref": "../common.json#/$defs/address"
                                            }
                                        },
                                        "with": {
                                            "$ref": "../common.json#/$defs/node_input"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "unwrap"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target",
                                        "to"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "transform"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "to": {
                                            "$ref": "../common.json#/$defs/block_name"
                                        },
                                        "attrs": {
                                            "type": "object"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "pattern"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "insert_pattern"
                                        },
                                        "pattern": {
                                            "type": "string",
                                            "minLength": 1,
                                            "maxLength": 200,
                                            "description": "Registered pattern name, or \"wp_block:<id>\" for a synced pattern."
                                        },
                                        "mode": {
                                            "enum": [
                                                "copy",
                                                "synced"
                                            ],
                                            "default": "copy"
                                        },
                                        "overrides": {
                                            "type": "object",
                                            "description": "synced: {\"<metadata.name>\": {\"<attr>\": value}} stored in core/block content."
                                        },
                                        "ref": {
                                            "type": "string",
                                            "maxLength": 64
                                        },
                                        "parent": {
                                            "$ref": "../common.json#/$defs/parent"
                                        },
                                        "position": {
                                            "$ref": "../common.json#/$defs/position"
                                        },
                                        "before": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "after": {
                                            "$ref": "../common.json#/$defs/address"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target",
                                        "attr",
                                        "source"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "bind"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "attr": {
                                            "type": "string",
                                            "minLength": 1,
                                            "maxLength": 100
                                        },
                                        "source": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                            "description": "null removes the binding."
                                        },
                                        "args": {
                                            "type": "object"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "lock"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "lock": {
                                            "oneOf": [
                                                {
                                                    "type": "null"
                                                },
                                                {
                                                    "type": "object",
                                                    "properties": {
                                                        "move": {
                                                            "type": "boolean"
                                                        },
                                                        "remove": {
                                                            "type": "boolean"
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "template_lock": {
                                            "enum": [
                                                "all",
                                                "insert",
                                                "contentOnly",
                                                false,
                                                null
                                            ]
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target",
                                        "name"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "rename"
                                        },
                                        "target": {
                                            "$ref": "../common.json#/$defs/address"
                                        },
                                        "name": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "maxLength": 200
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
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                        "description": "Render after saving and report blocks that did not render (04 §8)."
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow writing core/html and core/freeform blocks."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow removing blocks of unregistered types."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks, block locks and a stale or missing base_hash."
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
                    "doc",
                    "ops"
                ],
                "properties": {
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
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
                                            "const": "insert"
                                        },
                                        "node": {
                                            "type": "object",
                                            "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                            "required": [
                                                "name"
                                            ],
                                            "properties": {
                                                "name": {
                                                    "type": "string",
                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                    "description": "Registered block type name, e.g. core/group."
                                                },
                                                "attrs": {
                                                    "type": "object"
                                                },
                                                "inner": {
                                                    "type": "array",
                                                    "items": {
                                                        "type": "object",
                                                        "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                        "additionalProperties": true
                                                    }
                                                },
                                                "html": {
                                                    "type": "string",
                                                    "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                },
                                                "ref": {
                                                    "type": "string",
                                                    "minLength": 1,
                                                    "maxLength": 64,
                                                    "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                },
                                                "sideload": {
                                                    "type": "boolean",
                                                    "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                },
                                                "path": {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                "bid": {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                "markup": {
                                                    "type": "string",
                                                    "description": "Ignored on input; present when a full read is pushed back."
                                                },
                                                "unknown": {
                                                    "type": "boolean",
                                                    "description": "Ignored on input; present when a full read is pushed back."
                                                }
                                            },
                                            "additionalProperties": false
                                        },
                                        "nodes": {
                                            "type": "array",
                                            "minItems": 1,
                                            "items": {
                                                "type": "object",
                                                "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                                "required": [
                                                    "name"
                                                ],
                                                "properties": {
                                                    "name": {
                                                        "type": "string",
                                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                        "description": "Registered block type name, e.g. core/group."
                                                    },
                                                    "attrs": {
                                                        "type": "object"
                                                    },
                                                    "inner": {
                                                        "type": "array",
                                                        "items": {
                                                            "type": "object",
                                                            "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                            "additionalProperties": true
                                                        }
                                                    },
                                                    "html": {
                                                        "type": "string",
                                                        "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                    },
                                                    "ref": {
                                                        "type": "string",
                                                        "minLength": 1,
                                                        "maxLength": 64,
                                                        "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                    },
                                                    "sideload": {
                                                        "type": "boolean",
                                                        "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                    },
                                                    "path": {
                                                        "type": "string",
                                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                    },
                                                    "bid": {
                                                        "type": "string",
                                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                    },
                                                    "markup": {
                                                        "type": "string",
                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                    },
                                                    "unknown": {
                                                        "type": "boolean",
                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                    }
                                                },
                                                "additionalProperties": false
                                            }
                                        },
                                        "parent": {
                                            "description": "Parent block address; null = document root.",
                                            "oneOf": [
                                                {
                                                    "description": "A block: path, bid, or a selector (01 §3).",
                                                    "oneOf": [
                                                        {
                                                            "type": "string",
                                                            "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                            "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                        },
                                                        {
                                                            "type": "string",
                                                            "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                            "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "anchor"
                                                            ],
                                                            "properties": {
                                                                "anchor": {
                                                                    "type": "string",
                                                                    "minLength": 1,
                                                                    "maxLength": 200
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "name"
                                                            ],
                                                            "properties": {
                                                                "name": {
                                                                    "type": "string",
                                                                    "minLength": 1,
                                                                    "maxLength": 200,
                                                                    "description": "metadata.name (the editor's \"Rename\")."
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "block"
                                                            ],
                                                            "properties": {
                                                                "block": {
                                                                    "type": "string",
                                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                    "description": "Registered block type name, e.g. core/group."
                                                                },
                                                                "nth": {
                                                                    "type": "integer",
                                                                    "minimum": 0,
                                                                    "default": 0,
                                                                    "description": "Zero-based, document order."
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        }
                                                    ]
                                                },
                                                {
                                                    "type": "null"
                                                }
                                            ]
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
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "after": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "set"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "attrs": {
                                            "type": "object"
                                        },
                                        "mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch"
                                        },
                                        "html": {
                                            "type": "string",
                                            "description": "Saved markup for this block, e.g. from a runtime materialize job."
                                        },
                                        "job": {
                                            "type": "string",
                                            "pattern": "^[A-Za-z0-9_-]{16,128}$"
                                        },
                                        "sideload": {
                                            "type": "boolean"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target",
                                        "style"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "set_style"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "style": {
                                            "type": "object",
                                            "description": "The block style attribute shape; preset references as var:preset|<type>|<slug> (03 §2.3)."
                                        },
                                        "mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "replace"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "node": {
                                            "type": "object",
                                            "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                            "required": [
                                                "name"
                                            ],
                                            "properties": {
                                                "name": {
                                                    "type": "string",
                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                    "description": "Registered block type name, e.g. core/group."
                                                },
                                                "attrs": {
                                                    "type": "object"
                                                },
                                                "inner": {
                                                    "type": "array",
                                                    "items": {
                                                        "type": "object",
                                                        "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                        "additionalProperties": true
                                                    }
                                                },
                                                "html": {
                                                    "type": "string",
                                                    "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                },
                                                "ref": {
                                                    "type": "string",
                                                    "minLength": 1,
                                                    "maxLength": 64,
                                                    "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                },
                                                "sideload": {
                                                    "type": "boolean",
                                                    "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                },
                                                "path": {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                "bid": {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                "markup": {
                                                    "type": "string",
                                                    "description": "Ignored on input; present when a full read is pushed back."
                                                },
                                                "unknown": {
                                                    "type": "boolean",
                                                    "description": "Ignored on input; present when a full read is pushed back."
                                                }
                                            },
                                            "additionalProperties": false
                                        },
                                        "nodes": {
                                            "type": "array",
                                            "minItems": 1,
                                            "items": {
                                                "type": "object",
                                                "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                                "required": [
                                                    "name"
                                                ],
                                                "properties": {
                                                    "name": {
                                                        "type": "string",
                                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                        "description": "Registered block type name, e.g. core/group."
                                                    },
                                                    "attrs": {
                                                        "type": "object"
                                                    },
                                                    "inner": {
                                                        "type": "array",
                                                        "items": {
                                                            "type": "object",
                                                            "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                            "additionalProperties": true
                                                        }
                                                    },
                                                    "html": {
                                                        "type": "string",
                                                        "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                    },
                                                    "ref": {
                                                        "type": "string",
                                                        "minLength": 1,
                                                        "maxLength": 64,
                                                        "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                    },
                                                    "sideload": {
                                                        "type": "boolean",
                                                        "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                    },
                                                    "path": {
                                                        "type": "string",
                                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                    },
                                                    "bid": {
                                                        "type": "string",
                                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                    },
                                                    "markup": {
                                                        "type": "string",
                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                    },
                                                    "unknown": {
                                                        "type": "boolean",
                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                    }
                                                },
                                                "additionalProperties": false
                                            }
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "move"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "parent": {
                                            "description": "Parent block address; null = document root.",
                                            "oneOf": [
                                                {
                                                    "description": "A block: path, bid, or a selector (01 §3).",
                                                    "oneOf": [
                                                        {
                                                            "type": "string",
                                                            "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                            "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                        },
                                                        {
                                                            "type": "string",
                                                            "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                            "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "anchor"
                                                            ],
                                                            "properties": {
                                                                "anchor": {
                                                                    "type": "string",
                                                                    "minLength": 1,
                                                                    "maxLength": 200
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "name"
                                                            ],
                                                            "properties": {
                                                                "name": {
                                                                    "type": "string",
                                                                    "minLength": 1,
                                                                    "maxLength": 200,
                                                                    "description": "metadata.name (the editor's \"Rename\")."
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "block"
                                                            ],
                                                            "properties": {
                                                                "block": {
                                                                    "type": "string",
                                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                    "description": "Registered block type name, e.g. core/group."
                                                                },
                                                                "nth": {
                                                                    "type": "integer",
                                                                    "minimum": 0,
                                                                    "default": 0,
                                                                    "description": "Zero-based, document order."
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        }
                                                    ]
                                                },
                                                {
                                                    "type": "null"
                                                }
                                            ]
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
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "after": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "copy"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "ref": {
                                            "type": "string",
                                            "minLength": 1,
                                            "maxLength": 64,
                                            "description": "Caller-chosen name for the copy; the result's refs map it to the new path (as a node_input ref). Not stored."
                                        },
                                        "parent": {
                                            "description": "Parent block address; null = document root.",
                                            "oneOf": [
                                                {
                                                    "description": "A block: path, bid, or a selector (01 §3).",
                                                    "oneOf": [
                                                        {
                                                            "type": "string",
                                                            "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                            "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                        },
                                                        {
                                                            "type": "string",
                                                            "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                            "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "anchor"
                                                            ],
                                                            "properties": {
                                                                "anchor": {
                                                                    "type": "string",
                                                                    "minLength": 1,
                                                                    "maxLength": 200
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "name"
                                                            ],
                                                            "properties": {
                                                                "name": {
                                                                    "type": "string",
                                                                    "minLength": 1,
                                                                    "maxLength": 200,
                                                                    "description": "metadata.name (the editor's \"Rename\")."
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "block"
                                                            ],
                                                            "properties": {
                                                                "block": {
                                                                    "type": "string",
                                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                    "description": "Registered block type name, e.g. core/group."
                                                                },
                                                                "nth": {
                                                                    "type": "integer",
                                                                    "minimum": 0,
                                                                    "default": 0,
                                                                    "description": "Zero-based, document order."
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        }
                                                    ]
                                                },
                                                {
                                                    "type": "null"
                                                }
                                            ]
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
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "after": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "remove"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "targets",
                                        "with"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "wrap"
                                        },
                                        "targets": {
                                            "type": "array",
                                            "minItems": 1,
                                            "maxItems": 200,
                                            "items": {
                                                "description": "A block: path, bid, or a selector (01 §3).",
                                                "oneOf": [
                                                    {
                                                        "type": "string",
                                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                    },
                                                    {
                                                        "type": "string",
                                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                    },
                                                    {
                                                        "type": "object",
                                                        "required": [
                                                            "anchor"
                                                        ],
                                                        "properties": {
                                                            "anchor": {
                                                                "type": "string",
                                                                "minLength": 1,
                                                                "maxLength": 200
                                                            }
                                                        },
                                                        "additionalProperties": false
                                                    },
                                                    {
                                                        "type": "object",
                                                        "required": [
                                                            "name"
                                                        ],
                                                        "properties": {
                                                            "name": {
                                                                "type": "string",
                                                                "minLength": 1,
                                                                "maxLength": 200,
                                                                "description": "metadata.name (the editor's \"Rename\")."
                                                            }
                                                        },
                                                        "additionalProperties": false
                                                    },
                                                    {
                                                        "type": "object",
                                                        "required": [
                                                            "block"
                                                        ],
                                                        "properties": {
                                                            "block": {
                                                                "type": "string",
                                                                "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                "description": "Registered block type name, e.g. core/group."
                                                            },
                                                            "nth": {
                                                                "type": "integer",
                                                                "minimum": 0,
                                                                "default": 0,
                                                                "description": "Zero-based, document order."
                                                            }
                                                        },
                                                        "additionalProperties": false
                                                    }
                                                ]
                                            }
                                        },
                                        "with": {
                                            "type": "object",
                                            "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                            "required": [
                                                "name"
                                            ],
                                            "properties": {
                                                "name": {
                                                    "type": "string",
                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                    "description": "Registered block type name, e.g. core/group."
                                                },
                                                "attrs": {
                                                    "type": "object"
                                                },
                                                "inner": {
                                                    "type": "array",
                                                    "items": {
                                                        "type": "object",
                                                        "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                        "additionalProperties": true
                                                    }
                                                },
                                                "html": {
                                                    "type": "string",
                                                    "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                },
                                                "ref": {
                                                    "type": "string",
                                                    "minLength": 1,
                                                    "maxLength": 64,
                                                    "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                },
                                                "sideload": {
                                                    "type": "boolean",
                                                    "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                },
                                                "path": {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                "bid": {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                "markup": {
                                                    "type": "string",
                                                    "description": "Ignored on input; present when a full read is pushed back."
                                                },
                                                "unknown": {
                                                    "type": "boolean",
                                                    "description": "Ignored on input; present when a full read is pushed back."
                                                }
                                            },
                                            "additionalProperties": false
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "unwrap"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target",
                                        "to"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "transform"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "to": {
                                            "type": "string",
                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                            "description": "Registered block type name, e.g. core/group."
                                        },
                                        "attrs": {
                                            "type": "object"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "pattern"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "insert_pattern"
                                        },
                                        "pattern": {
                                            "type": "string",
                                            "minLength": 1,
                                            "maxLength": 200,
                                            "description": "Registered pattern name, or \"wp_block:<id>\" for a synced pattern."
                                        },
                                        "mode": {
                                            "enum": [
                                                "copy",
                                                "synced"
                                            ],
                                            "default": "copy"
                                        },
                                        "overrides": {
                                            "type": "object",
                                            "description": "synced: {\"<metadata.name>\": {\"<attr>\": value}} stored in core/block content."
                                        },
                                        "ref": {
                                            "type": "string",
                                            "maxLength": 64
                                        },
                                        "parent": {
                                            "description": "Parent block address; null = document root.",
                                            "oneOf": [
                                                {
                                                    "description": "A block: path, bid, or a selector (01 §3).",
                                                    "oneOf": [
                                                        {
                                                            "type": "string",
                                                            "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                            "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                        },
                                                        {
                                                            "type": "string",
                                                            "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                            "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "anchor"
                                                            ],
                                                            "properties": {
                                                                "anchor": {
                                                                    "type": "string",
                                                                    "minLength": 1,
                                                                    "maxLength": 200
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "name"
                                                            ],
                                                            "properties": {
                                                                "name": {
                                                                    "type": "string",
                                                                    "minLength": 1,
                                                                    "maxLength": 200,
                                                                    "description": "metadata.name (the editor's \"Rename\")."
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        },
                                                        {
                                                            "type": "object",
                                                            "required": [
                                                                "block"
                                                            ],
                                                            "properties": {
                                                                "block": {
                                                                    "type": "string",
                                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                    "description": "Registered block type name, e.g. core/group."
                                                                },
                                                                "nth": {
                                                                    "type": "integer",
                                                                    "minimum": 0,
                                                                    "default": 0,
                                                                    "description": "Zero-based, document order."
                                                                }
                                                            },
                                                            "additionalProperties": false
                                                        }
                                                    ]
                                                },
                                                {
                                                    "type": "null"
                                                }
                                            ]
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
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "after": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target",
                                        "attr",
                                        "source"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "bind"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "attr": {
                                            "type": "string",
                                            "minLength": 1,
                                            "maxLength": 100
                                        },
                                        "source": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                            "description": "null removes the binding."
                                        },
                                        "args": {
                                            "type": "object"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "lock"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "lock": {
                                            "oneOf": [
                                                {
                                                    "type": "null"
                                                },
                                                {
                                                    "type": "object",
                                                    "properties": {
                                                        "move": {
                                                            "type": "boolean"
                                                        },
                                                        "remove": {
                                                            "type": "boolean"
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "template_lock": {
                                            "enum": [
                                                "all",
                                                "insert",
                                                "contentOnly",
                                                false,
                                                null
                                            ]
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "target",
                                        "name"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "rename"
                                        },
                                        "target": {
                                            "description": "A block: path, bid, or a selector (01 §3).",
                                            "oneOf": [
                                                {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "anchor"
                                                    ],
                                                    "properties": {
                                                        "anchor": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "name": {
                                                            "type": "string",
                                                            "minLength": 1,
                                                            "maxLength": 200,
                                                            "description": "metadata.name (the editor's \"Rename\")."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "block"
                                                    ],
                                                    "properties": {
                                                        "block": {
                                                            "type": "string",
                                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                            "description": "Registered block type name, e.g. core/group."
                                                        },
                                                        "nth": {
                                                            "type": "integer",
                                                            "minimum": 0,
                                                            "default": 0,
                                                            "description": "Zero-based, document order."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        },
                                        "name": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "maxLength": 200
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
                        "description": "Concurrency token from the last read or write. Stale → gb_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                        "description": "Render after saving and report blocks that did not render (04 §8)."
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow writing core/html and core/freeform blocks."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow removing blocks of unregistered types."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks, block locks and a stale or missing base_hash."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_conflict",
                "gb_locked",
                "gb_busy",
                "gb_too_large",
                "gb_draft_stale",
                "gb_draft_exists",
                "gb_unknown_type",
                "gb_bad_nesting",
                "gb_multiple_forbidden",
                "gb_block_locked",
                "gb_attr_invalid",
                "gb_markup_mismatch",
                "gb_reparse_mismatch",
                "gb_html_not_allowed",
                "gb_unknown_block",
                "gb_block_theme_required",
                "gb_unsupported_feature",
                "gb_block_not_found",
                "gb_ambiguous_selector",
                "gb_binding_unsupported",
                "gb_transform_unsupported",
                "gb_media_blocked",
                "gb_media_error"
            ]
        },
        "gb_blocks": {
            "name": "gb_blocks",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Block catalogue: every registered block type with title, category, parent/ancestor/allowedBlocks, whether it saves markup or renders on the server, and how the engine writes it (dynamic, generator, materializer).",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/blocks"
            },
            "cli": {
                "command": "wpos gb blocks",
                "flags": {
                    "search": "search",
                    "category": "category",
                    "namespace": "namespace",
                    "limit": "per_page"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "search": {
                        "type": "string",
                        "maxLength": 200
                    },
                    "category": {
                        "type": "string",
                        "maxLength": 100
                    },
                    "namespace": {
                        "type": "string",
                        "pattern": "^[a-z][a-z0-9-]*$"
                    },
                    "markup_path": {
                        "enum": [
                            "dynamic",
                            "generator",
                            "materializer",
                            "any"
                        ],
                        "default": "any"
                    },
                    "include_hidden": {
                        "type": "boolean",
                        "default": false,
                        "description": "Include blocks with supports.inserter false."
                    },
                    "page": {
                        "type": "integer",
                        "minimum": 1,
                        "default": 1
                    },
                    "per_page": {
                        "type": "integer",
                        "minimum": 1,
                        "maximum": 500,
                        "default": 100
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "blocks",
                    "total"
                ],
                "properties": {
                    "total": {
                        "type": "integer"
                    },
                    "blocks": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "name",
                                "markup_path"
                            ],
                            "properties": {
                                "name": {
                                    "type": "string"
                                },
                                "title": {
                                    "type": "string"
                                },
                                "category": {
                                    "type": [
                                        "string",
                                        "null"
                                    ]
                                },
                                "parent": {
                                    "type": [
                                        "array",
                                        "null"
                                    ]
                                },
                                "ancestor": {
                                    "type": [
                                        "array",
                                        "null"
                                    ]
                                },
                                "allowed_blocks": {
                                    "type": [
                                        "array",
                                        "null"
                                    ]
                                },
                                "save": {
                                    "enum": [
                                        "markup",
                                        "inner_only",
                                        "none",
                                        "unknown"
                                    ]
                                },
                                "markup_path": {
                                    "enum": [
                                        "dynamic",
                                        "generator",
                                        "materializer"
                                    ]
                                },
                                "generator_proven": {
                                    "type": "boolean"
                                },
                                "inserter": {
                                    "type": "boolean"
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
                    "search": {
                        "type": "string",
                        "maxLength": 200
                    },
                    "category": {
                        "type": "string",
                        "maxLength": 100
                    },
                    "namespace": {
                        "type": "string",
                        "pattern": "^[a-z][a-z0-9-]*$"
                    },
                    "markup_path": {
                        "enum": [
                            "dynamic",
                            "generator",
                            "materializer",
                            "any"
                        ],
                        "default": "any"
                    },
                    "include_hidden": {
                        "type": "boolean",
                        "default": false,
                        "description": "Include blocks with supports.inserter false."
                    },
                    "page": {
                        "type": "integer",
                        "minimum": 1,
                        "default": 1
                    },
                    "per_page": {
                        "type": "integer",
                        "minimum": 1,
                        "maximum": 500,
                        "default": 100
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal"
            ]
        },
        "gb_build": {
            "name": "gb_build",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Insert content into a document from a tree (JSON nodes), block markup, GBX, HTML or Markdown (the last two through the converter). mode=append (default) or replace_children of parent (the whole document when parent is null).",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/document/build"
            },
            "cli": {
                "command": "wpos gb build",
                "positional": [
                    "doc"
                ],
                "file": "content",
                "flags": {
                    "parent": "parent",
                    "at": "position",
                    "replace": {
                        "field": "mode",
                        "value": "replace_children"
                    }
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "doc",
                    "format",
                    "content"
                ],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "format": {
                        "enum": [
                            "tree",
                            "markup",
                            "gbx",
                            "html",
                            "markdown"
                        ]
                    },
                    "content": {
                        "oneOf": [
                            {
                                "type": "array",
                                "minItems": 1,
                                "items": {
                                    "$ref": "../common.json#/$defs/node_input"
                                }
                            },
                            {
                                "type": "string",
                                "minLength": 1,
                                "maxLength": 1048576
                            }
                        ]
                    },
                    "css": {
                        "type": "string",
                        "maxLength": 524288
                    },
                    "parent": {
                        "$ref": "../common.json#/$defs/parent"
                    },
                    "position": {
                        "$ref": "../common.json#/$defs/position"
                    },
                    "before": {
                        "$ref": "../common.json#/$defs/address"
                    },
                    "after": {
                        "$ref": "../common.json#/$defs/address"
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
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                        "description": "Render after saving and report blocks that did not render (04 §8)."
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow writing core/html and core/freeform blocks."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow removing blocks of unregistered types."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks, block locks and a stale or missing base_hash."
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
                    "doc",
                    "format",
                    "content"
                ],
                "properties": {
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                    },
                    "format": {
                        "enum": [
                            "tree",
                            "markup",
                            "gbx",
                            "html",
                            "markdown"
                        ]
                    },
                    "content": {
                        "oneOf": [
                            {
                                "type": "array",
                                "minItems": 1,
                                "items": {
                                    "type": "object",
                                    "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                    "required": [
                                        "name"
                                    ],
                                    "properties": {
                                        "name": {
                                            "type": "string",
                                            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                            "description": "Registered block type name, e.g. core/group."
                                        },
                                        "attrs": {
                                            "type": "object"
                                        },
                                        "inner": {
                                            "type": "array",
                                            "items": {
                                                "type": "object",
                                                "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                "additionalProperties": true
                                            }
                                        },
                                        "html": {
                                            "type": "string",
                                            "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                        },
                                        "ref": {
                                            "type": "string",
                                            "minLength": 1,
                                            "maxLength": 64,
                                            "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                        },
                                        "sideload": {
                                            "type": "boolean",
                                            "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                        },
                                        "path": {
                                            "type": "string",
                                            "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                            "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                        },
                                        "bid": {
                                            "type": "string",
                                            "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                            "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                        },
                                        "markup": {
                                            "type": "string",
                                            "description": "Ignored on input; present when a full read is pushed back."
                                        },
                                        "unknown": {
                                            "type": "boolean",
                                            "description": "Ignored on input; present when a full read is pushed back."
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            },
                            {
                                "type": "string",
                                "minLength": 1,
                                "maxLength": 1048576
                            }
                        ]
                    },
                    "css": {
                        "type": "string",
                        "maxLength": 524288
                    },
                    "parent": {
                        "description": "Parent block address; null = document root.",
                        "oneOf": [
                            {
                                "description": "A block: path, bid, or a selector (01 §3).",
                                "oneOf": [
                                    {
                                        "type": "string",
                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                    },
                                    {
                                        "type": "string",
                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                    },
                                    {
                                        "type": "object",
                                        "required": [
                                            "anchor"
                                        ],
                                        "properties": {
                                            "anchor": {
                                                "type": "string",
                                                "minLength": 1,
                                                "maxLength": 200
                                            }
                                        },
                                        "additionalProperties": false
                                    },
                                    {
                                        "type": "object",
                                        "required": [
                                            "name"
                                        ],
                                        "properties": {
                                            "name": {
                                                "type": "string",
                                                "minLength": 1,
                                                "maxLength": 200,
                                                "description": "metadata.name (the editor's \"Rename\")."
                                            }
                                        },
                                        "additionalProperties": false
                                    },
                                    {
                                        "type": "object",
                                        "required": [
                                            "block"
                                        ],
                                        "properties": {
                                            "block": {
                                                "type": "string",
                                                "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                "description": "Registered block type name, e.g. core/group."
                                            },
                                            "nth": {
                                                "type": "integer",
                                                "minimum": 0,
                                                "default": 0,
                                                "description": "Zero-based, document order."
                                            }
                                        },
                                        "additionalProperties": false
                                    }
                                ]
                            },
                            {
                                "type": "null"
                            }
                        ]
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
                        "description": "A block: path, bid, or a selector (01 §3).",
                        "oneOf": [
                            {
                                "type": "string",
                                "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                            },
                            {
                                "type": "string",
                                "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                            },
                            {
                                "type": "object",
                                "required": [
                                    "anchor"
                                ],
                                "properties": {
                                    "anchor": {
                                        "type": "string",
                                        "minLength": 1,
                                        "maxLength": 200
                                    }
                                },
                                "additionalProperties": false
                            },
                            {
                                "type": "object",
                                "required": [
                                    "name"
                                ],
                                "properties": {
                                    "name": {
                                        "type": "string",
                                        "minLength": 1,
                                        "maxLength": 200,
                                        "description": "metadata.name (the editor's \"Rename\")."
                                    }
                                },
                                "additionalProperties": false
                            },
                            {
                                "type": "object",
                                "required": [
                                    "block"
                                ],
                                "properties": {
                                    "block": {
                                        "type": "string",
                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                        "description": "Registered block type name, e.g. core/group."
                                    },
                                    "nth": {
                                        "type": "integer",
                                        "minimum": 0,
                                        "default": 0,
                                        "description": "Zero-based, document order."
                                    }
                                },
                                "additionalProperties": false
                            }
                        ]
                    },
                    "after": {
                        "description": "A block: path, bid, or a selector (01 §3).",
                        "oneOf": [
                            {
                                "type": "string",
                                "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                            },
                            {
                                "type": "string",
                                "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                            },
                            {
                                "type": "object",
                                "required": [
                                    "anchor"
                                ],
                                "properties": {
                                    "anchor": {
                                        "type": "string",
                                        "minLength": 1,
                                        "maxLength": 200
                                    }
                                },
                                "additionalProperties": false
                            },
                            {
                                "type": "object",
                                "required": [
                                    "name"
                                ],
                                "properties": {
                                    "name": {
                                        "type": "string",
                                        "minLength": 1,
                                        "maxLength": 200,
                                        "description": "metadata.name (the editor's \"Rename\")."
                                    }
                                },
                                "additionalProperties": false
                            },
                            {
                                "type": "object",
                                "required": [
                                    "block"
                                ],
                                "properties": {
                                    "block": {
                                        "type": "string",
                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                        "description": "Registered block type name, e.g. core/group."
                                    },
                                    "nth": {
                                        "type": "integer",
                                        "minimum": 0,
                                        "default": 0,
                                        "description": "Zero-based, document order."
                                    }
                                },
                                "additionalProperties": false
                            }
                        ]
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
                        "description": "Concurrency token from the last read or write. Stale → gb_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                        "description": "Render after saving and report blocks that did not render (04 §8)."
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow writing core/html and core/freeform blocks."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow removing blocks of unregistered types."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks, block locks and a stale or missing base_hash."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_conflict",
                "gb_locked",
                "gb_busy",
                "gb_too_large",
                "gb_draft_stale",
                "gb_draft_exists",
                "gb_unknown_type",
                "gb_bad_nesting",
                "gb_multiple_forbidden",
                "gb_block_locked",
                "gb_attr_invalid",
                "gb_markup_mismatch",
                "gb_reparse_mismatch",
                "gb_html_not_allowed",
                "gb_unknown_block",
                "gb_block_theme_required",
                "gb_unsupported_feature",
                "gb_block_not_found",
                "gb_ambiguous_selector",
                "gb_media_blocked",
                "gb_media_error"
            ]
        },
        "gb_convert": {
            "name": "gb_convert",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Convert HTML (with CSS), classic content, Markdown or an Elementor page into native blocks, in place or into a new document. Reports a fidelity score and regions it could not map.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/convert"
            },
            "cli": {
                "command": "wpos gb convert",
                "positional": [
                    "from"
                ],
                "file": "content",
                "flags": {
                    "doc": "doc",
                    "into": "into",
                    "new": "new_title"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "from"
                ],
                "properties": {
                    "from": {
                        "enum": [
                            "html",
                            "classic",
                            "markdown",
                            "elementor"
                        ]
                    },
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref",
                        "description": "Source document: classic (its post_content) and elementor (its Elementor tree)."
                    },
                    "content": {
                        "type": "string",
                        "maxLength": 1048576,
                        "description": "Source text for html and markdown."
                    },
                    "css": {
                        "type": "string",
                        "maxLength": 524288
                    },
                    "into": {
                        "enum": [
                            "same",
                            "new",
                            "doc"
                        ],
                        "default": "new",
                        "description": "same: write into the source document; doc: into target_doc; new: a new post."
                    },
                    "target_doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "new_title": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 500
                    },
                    "new_post_type": {
                        "type": "string",
                        "pattern": "^[a-z0-9_-]{1,20}$",
                        "default": "page"
                    },
                    "mode": {
                        "enum": [
                            "replace",
                            "append"
                        ],
                        "default": "replace"
                    },
                    "snap_tokens": {
                        "type": "boolean",
                        "default": true,
                        "description": "Snap colours, fonts and spacing to kit presets."
                    },
                    "sideload": {
                        "type": "boolean",
                        "default": false,
                        "description": "Sideload external images."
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
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                        "description": "Render after saving and report blocks that did not render (04 §8)."
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow writing core/html and core/freeform blocks."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow removing blocks of unregistered types."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks, block locks and a stale or missing base_hash."
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "outcome",
                    "warnings"
                ],
                "properties": {
                    "outcome": {
                        "enum": [
                            "saved",
                            "dry_run",
                            "noop"
                        ]
                    },
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "source": {
                        "$ref": "../common.json#/$defs/source"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "fidelity": {
                        "type": "number",
                        "minimum": 0,
                        "maximum": 1
                    },
                    "unmapped": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "properties": {
                                "selector": {
                                    "type": "string"
                                },
                                "reason": {
                                    "type": "string"
                                },
                                "bytes": {
                                    "type": "integer"
                                }
                            }
                        }
                    },
                    "counts": {
                        "$ref": "../common.json#/$defs/counts"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    },
                    "undo": {
                        "type": "object"
                    },
                    "runtime": {
                        "$ref": "../common.json#/$defs/runtime_job"
                    },
                    "verify": {
                        "$ref": "../common.json#/$defs/verify_result",
                        "description": "With verify: true, the render check of the saved document (04 §8)."
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "from"
                ],
                "properties": {
                    "from": {
                        "enum": [
                            "html",
                            "classic",
                            "markdown",
                            "elementor"
                        ]
                    },
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Source document: classic (its post_content) and elementor (its Elementor tree)."
                    },
                    "content": {
                        "type": "string",
                        "maxLength": 1048576,
                        "description": "Source text for html and markdown."
                    },
                    "css": {
                        "type": "string",
                        "maxLength": 524288
                    },
                    "into": {
                        "enum": [
                            "same",
                            "new",
                            "doc"
                        ],
                        "default": "new",
                        "description": "same: write into the source document; doc: into target_doc; new: a new post."
                    },
                    "target_doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                    },
                    "new_title": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 500
                    },
                    "new_post_type": {
                        "type": "string",
                        "pattern": "^[a-z0-9_-]{1,20}$",
                        "default": "page"
                    },
                    "mode": {
                        "enum": [
                            "replace",
                            "append"
                        ],
                        "default": "replace"
                    },
                    "snap_tokens": {
                        "type": "boolean",
                        "default": true,
                        "description": "Snap colours, fonts and spacing to kit presets."
                    },
                    "sideload": {
                        "type": "boolean",
                        "default": false,
                        "description": "Sideload external images."
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → gb_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                        "description": "Render after saving and report blocks that did not render (04 §8)."
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow writing core/html and core/freeform blocks."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow removing blocks of unregistered types."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks, block locks and a stale or missing base_hash."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_conflict",
                "gb_locked",
                "gb_busy",
                "gb_too_large",
                "gb_draft_stale",
                "gb_draft_exists",
                "gb_unknown_type",
                "gb_bad_nesting",
                "gb_multiple_forbidden",
                "gb_block_locked",
                "gb_attr_invalid",
                "gb_markup_mismatch",
                "gb_reparse_mismatch",
                "gb_html_not_allowed",
                "gb_unknown_block",
                "gb_block_theme_required",
                "gb_unsupported_feature",
                "gb_media_blocked",
                "gb_media_error"
            ]
        },
        "gb_create": {
            "name": "gb_create",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Create a document of any kind (post of any block-editable type, template, template part, synced pattern, navigation menu), optionally with content. Templates and parts start as drafts. A navigation can be seeded from a classic menu or the page list; a pattern can be made from blocks of another document (from).",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/documents"
            },
            "cli": {
                "command": "wpos gb new",
                "positional": [
                    "kind",
                    "title"
                ],
                "file": "content",
                "flags": {
                    "type": "post_type",
                    "status": "status",
                    "slug": "slug",
                    "area": "area"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "kind",
                    "title"
                ],
                "properties": {
                    "kind": {
                        "$ref": "../common.json#/$defs/kind"
                    },
                    "title": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 500
                    },
                    "post_type": {
                        "type": "string",
                        "pattern": "^[a-z0-9_-]{1,20}$",
                        "default": "page"
                    },
                    "slug": {
                        "type": "string",
                        "pattern": "^[a-z0-9-]{1,200}$"
                    },
                    "status": {
                        "enum": [
                            "draft",
                            "pending",
                            "private",
                            "publish"
                        ],
                        "default": "draft"
                    },
                    "content": {
                        "$ref": "../common.json#/$defs/content_input"
                    },
                    "from": {
                        "type": "object",
                        "required": [
                            "doc",
                            "targets"
                        ],
                        "properties": {
                            "doc": {
                                "$ref": "../common.json#/$defs/doc_ref"
                            },
                            "targets": {
                                "type": "array",
                                "minItems": 1,
                                "maxItems": 50,
                                "items": {
                                    "$ref": "../common.json#/$defs/address"
                                },
                                "description": "The blocks to copy, each with its inner blocks, in this order."
                            },
                            "base_hash": {
                                "$ref": "../common.json#/$defs/base_hash"
                            }
                        },
                        "additionalProperties": false,
                        "description": "pattern only, instead of content: the new pattern is a copy of these blocks of a document as it reads with source auto (03 §7). The document is not changed; replace the blocks with the pattern through gb_apply (remove, then insert_pattern mode synced)."
                    },
                    "template": {
                        "type": "string",
                        "maxLength": 200,
                        "description": "post: page template or block template slug to assign."
                    },
                    "description": {
                        "type": "string",
                        "maxLength": 1000
                    },
                    "area": {
                        "type": "string",
                        "pattern": "^[a-z0-9-]{1,50}$",
                        "description": "Template part area: header, footer, uncategorized, navigation-overlay, or one a plugin adds (default_wp_template_part_areas)."
                    },
                    "sync": {
                        "enum": [
                            "synced",
                            "unsynced"
                        ],
                        "default": "synced"
                    },
                    "categories": {
                        "type": "array",
                        "items": {
                            "type": "string",
                            "maxLength": 100
                        },
                        "maxItems": 20
                    },
                    "seed": {
                        "enum": [
                            "classic_menu",
                            "page_list",
                            "fallback",
                            "none"
                        ],
                        "default": "none"
                    },
                    "menu_id": {
                        "type": "integer",
                        "minimum": 1
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "oneOf": [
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
                    "kind",
                    "title"
                ],
                "properties": {
                    "kind": {
                        "enum": [
                            "post",
                            "template",
                            "template_part",
                            "pattern",
                            "navigation"
                        ]
                    },
                    "title": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 500
                    },
                    "post_type": {
                        "type": "string",
                        "pattern": "^[a-z0-9_-]{1,20}$",
                        "default": "page"
                    },
                    "slug": {
                        "type": "string",
                        "pattern": "^[a-z0-9-]{1,200}$"
                    },
                    "status": {
                        "enum": [
                            "draft",
                            "pending",
                            "private",
                            "publish"
                        ],
                        "default": "draft"
                    },
                    "content": {
                        "type": "object",
                        "required": [
                            "format",
                            "content"
                        ],
                        "properties": {
                            "format": {
                                "enum": [
                                    "tree",
                                    "markup",
                                    "gbx",
                                    "html",
                                    "markdown"
                                ]
                            },
                            "content": {
                                "description": "tree: array of node_input; every other format: a string.",
                                "oneOf": [
                                    {
                                        "type": "array",
                                        "items": {
                                            "type": "object",
                                            "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                            "required": [
                                                "name"
                                            ],
                                            "properties": {
                                                "name": {
                                                    "type": "string",
                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                    "description": "Registered block type name, e.g. core/group."
                                                },
                                                "attrs": {
                                                    "type": "object"
                                                },
                                                "inner": {
                                                    "type": "array",
                                                    "items": {
                                                        "type": "object",
                                                        "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                        "additionalProperties": true
                                                    }
                                                },
                                                "html": {
                                                    "type": "string",
                                                    "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                },
                                                "ref": {
                                                    "type": "string",
                                                    "minLength": 1,
                                                    "maxLength": 64,
                                                    "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                },
                                                "sideload": {
                                                    "type": "boolean",
                                                    "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                },
                                                "path": {
                                                    "type": "string",
                                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                },
                                                "bid": {
                                                    "type": "string",
                                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                },
                                                "markup": {
                                                    "type": "string",
                                                    "description": "Ignored on input; present when a full read is pushed back."
                                                },
                                                "unknown": {
                                                    "type": "boolean",
                                                    "description": "Ignored on input; present when a full read is pushed back."
                                                }
                                            },
                                            "additionalProperties": false
                                        }
                                    },
                                    {
                                        "type": "string",
                                        "maxLength": 1048576
                                    }
                                ]
                            },
                            "css": {
                                "type": "string",
                                "description": "html only: stylesheet the converter maps to styles (03 §9)."
                            }
                        },
                        "additionalProperties": false
                    },
                    "from": {
                        "type": "object",
                        "required": [
                            "doc",
                            "targets"
                        ],
                        "properties": {
                            "doc": {
                                "type": "string",
                                "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                                "maxLength": 200,
                                "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                            },
                            "targets": {
                                "type": "array",
                                "minItems": 1,
                                "maxItems": 50,
                                "items": {
                                    "description": "A block: path, bid, or a selector (01 §3).",
                                    "oneOf": [
                                        {
                                            "type": "string",
                                            "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                            "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                        },
                                        {
                                            "type": "string",
                                            "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                            "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                        },
                                        {
                                            "type": "object",
                                            "required": [
                                                "anchor"
                                            ],
                                            "properties": {
                                                "anchor": {
                                                    "type": "string",
                                                    "minLength": 1,
                                                    "maxLength": 200
                                                }
                                            },
                                            "additionalProperties": false
                                        },
                                        {
                                            "type": "object",
                                            "required": [
                                                "name"
                                            ],
                                            "properties": {
                                                "name": {
                                                    "type": "string",
                                                    "minLength": 1,
                                                    "maxLength": 200,
                                                    "description": "metadata.name (the editor's \"Rename\")."
                                                }
                                            },
                                            "additionalProperties": false
                                        },
                                        {
                                            "type": "object",
                                            "required": [
                                                "block"
                                            ],
                                            "properties": {
                                                "block": {
                                                    "type": "string",
                                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                    "description": "Registered block type name, e.g. core/group."
                                                },
                                                "nth": {
                                                    "type": "integer",
                                                    "minimum": 0,
                                                    "default": 0,
                                                    "description": "Zero-based, document order."
                                                }
                                            },
                                            "additionalProperties": false
                                        }
                                    ]
                                },
                                "description": "The blocks to copy, each with its inner blocks, in this order."
                            },
                            "base_hash": {
                                "type": "string",
                                "pattern": "^[0-9a-f]{16}$",
                                "description": "Concurrency token from the last read or write. Stale → gb_conflict."
                            }
                        },
                        "additionalProperties": false,
                        "description": "pattern only, instead of content: the new pattern is a copy of these blocks of a document as it reads with source auto (03 §7). The document is not changed; replace the blocks with the pattern through gb_apply (remove, then insert_pattern mode synced)."
                    },
                    "template": {
                        "type": "string",
                        "maxLength": 200,
                        "description": "post: page template or block template slug to assign."
                    },
                    "description": {
                        "type": "string",
                        "maxLength": 1000
                    },
                    "area": {
                        "type": "string",
                        "pattern": "^[a-z0-9-]{1,50}$",
                        "description": "Template part area: header, footer, uncategorized, navigation-overlay, or one a plugin adds (default_wp_template_part_areas)."
                    },
                    "sync": {
                        "enum": [
                            "synced",
                            "unsynced"
                        ],
                        "default": "synced"
                    },
                    "categories": {
                        "type": "array",
                        "items": {
                            "type": "string",
                            "maxLength": 100
                        },
                        "maxItems": 20
                    },
                    "seed": {
                        "enum": [
                            "classic_menu",
                            "page_list",
                            "fallback",
                            "none"
                        ],
                        "default": "none"
                    },
                    "menu_id": {
                        "type": "integer",
                        "minimum": 1
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_block_theme_required",
                "gb_unsupported_feature",
                "gb_unknown_type",
                "gb_bad_nesting",
                "gb_multiple_forbidden",
                "gb_attr_invalid",
                "gb_markup_mismatch",
                "gb_reparse_mismatch",
                "gb_html_not_allowed",
                "gb_too_large",
                "gb_media_blocked",
                "gb_media_error"
            ]
        },
        "gb_diff": {
            "name": "gb_diff",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "What publishing would change: a document's draft against live, block by block, or the staged kit against live global styles, key by key.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/diff"
            },
            "cli": {
                "command": "wpos gb diff",
                "positional": [
                    "doc"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/subject_ref"
                    },
                    "max_changes": {
                        "type": "integer",
                        "minimum": 1,
                        "maximum": 500,
                        "default": 200
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "doc",
                    "has_draft",
                    "changes"
                ],
                "properties": {
                    "doc": {
                        "type": "string"
                    },
                    "has_draft": {
                        "type": "boolean"
                    },
                    "stale_draft": {
                        "type": "boolean"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "live_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "changes": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "type"
                            ],
                            "properties": {
                                "type": {
                                    "enum": [
                                        "added",
                                        "removed",
                                        "changed",
                                        "moved",
                                        "settings",
                                        "kit"
                                    ]
                                },
                                "path": {
                                    "type": "string"
                                },
                                "from_path": {
                                    "type": "string"
                                },
                                "name": {
                                    "type": "string"
                                },
                                "keys": {
                                    "type": "array"
                                },
                                "key": {
                                    "type": "string"
                                },
                                "before": {},
                                "after": {}
                            }
                        }
                    },
                    "truncated": {
                        "type": "boolean"
                    },
                    "total": {
                        "type": "integer"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "description": "A document reference, or \"kit\" for the staged global styles.",
                        "oneOf": [
                            {
                                "type": "string",
                                "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                                "maxLength": 200,
                                "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                            },
                            {
                                "const": "kit"
                            }
                        ]
                    },
                    "max_changes": {
                        "type": "integer",
                        "minimum": 1,
                        "maximum": 500,
                        "default": 200
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_too_large",
                "gb_corrupt_data"
            ]
        },
        "gb_discard": {
            "name": "gb_discard",
            "kind": "write",
            "scope": "derived",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Drop drafts and the staged kit (items or site=<plan_id>). what=customization on a template or part resets it to the theme's version instead. Live content is not touched by what=draft. Kit needs admin scope.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/discard"
            },
            "cli": {
                "command": "wpos gb discard",
                "positional": [
                    "items"
                ],
                "flags": {
                    "site": "site",
                    "reset": {
                        "field": "what",
                        "value": "customization"
                    }
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "items": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 100,
                        "items": {
                            "$ref": "../common.json#/$defs/subject_ref"
                        }
                    },
                    "site": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{8,64}$"
                    },
                    "what": {
                        "enum": [
                            "draft",
                            "customization"
                        ],
                        "default": "draft"
                    },
                    "base_hashes": {
                        "type": "object",
                        "additionalProperties": {
                            "type": "string",
                            "pattern": "^[0-9a-f]{16}$"
                        }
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
                    "items",
                    "warnings"
                ],
                "properties": {
                    "outcome": {
                        "enum": [
                            "saved",
                            "noop",
                            "partial"
                        ]
                    },
                    "items": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "doc",
                                "outcome"
                            ],
                            "properties": {
                                "doc": {
                                    "type": "string"
                                },
                                "outcome": {
                                    "enum": [
                                        "saved",
                                        "noop",
                                        "failed",
                                        "skipped"
                                    ]
                                },
                                "discarded": {
                                    "type": "boolean"
                                },
                                "reset": {
                                    "type": "boolean"
                                },
                                "error": {
                                    "type": "object"
                                }
                            }
                        }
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
                "required": [],
                "properties": {
                    "items": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 100,
                        "items": {
                            "description": "A document reference, or \"kit\" for the staged global styles.",
                            "oneOf": [
                                {
                                    "type": "string",
                                    "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                                    "maxLength": 200,
                                    "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                                },
                                {
                                    "const": "kit"
                                }
                            ]
                        }
                    },
                    "site": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{8,64}$"
                    },
                    "what": {
                        "enum": [
                            "draft",
                            "customization"
                        ],
                        "default": "draft"
                    },
                    "base_hashes": {
                        "type": "object",
                        "additionalProperties": {
                            "type": "string",
                            "pattern": "^[0-9a-f]{16}$"
                        }
                    },
                    "force": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_conflict",
                "gb_locked",
                "gb_busy"
            ]
        },
        "gb_documents": {
            "name": "gb_documents",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "List block documents of every kind (posts of any block-editable type, templates, template parts, synced patterns, navigation menus) with their draft state. Filter by kind, post type, status or search.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/documents"
            },
            "cli": {
                "command": "wpos gb ls",
                "flags": {
                    "kind": "kind",
                    "type": "post_type",
                    "status": "status",
                    "search": "search",
                    "drafts": {
                        "field": "has_draft",
                        "value": true
                    },
                    "limit": "per_page"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "kind": {
                        "enum": [
                            "post",
                            "template",
                            "template_part",
                            "pattern",
                            "navigation",
                            "any"
                        ],
                        "default": "any"
                    },
                    "post_type": {
                        "type": "string",
                        "pattern": "^[a-z0-9_-]{1,20}$"
                    },
                    "status": {
                        "type": "string",
                        "maxLength": 100,
                        "description": "A WordPress status, a comma-separated list, or any."
                    },
                    "search": {
                        "type": "string",
                        "maxLength": 200
                    },
                    "has_draft": {
                        "type": "boolean"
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
                    },
                    "page": {
                        "type": "integer"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "kind": {
                        "enum": [
                            "post",
                            "template",
                            "template_part",
                            "pattern",
                            "navigation",
                            "any"
                        ],
                        "default": "any"
                    },
                    "post_type": {
                        "type": "string",
                        "pattern": "^[a-z0-9_-]{1,20}$"
                    },
                    "status": {
                        "type": "string",
                        "maxLength": 100,
                        "description": "A WordPress status, a comma-separated list, or any."
                    },
                    "search": {
                        "type": "string",
                        "maxLength": 200
                    },
                    "has_draft": {
                        "type": "boolean"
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
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal"
            ]
        },
        "gb_get": {
            "name": "gb_get",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Read a document. view=outline (default, one line per block), tree (adds attrs), full (adds stored markup; round-trips through gb_push), markup (the serialized content). path limits to a subtree, depth to levels, fields to attrs.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/document"
            },
            "cli": {
                "command": "wpos gb get",
                "positional": [
                    "doc"
                ],
                "flags": {
                    "path": "path",
                    "depth": "depth",
                    "tree": {
                        "field": "view",
                        "value": "tree"
                    },
                    "full": {
                        "field": "view",
                        "value": "full"
                    },
                    "markup": {
                        "field": "view",
                        "value": "markup"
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
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "view": {
                        "enum": [
                            "outline",
                            "tree",
                            "full",
                            "markup"
                        ],
                        "default": "outline"
                    },
                    "path": {
                        "$ref": "../common.json#/$defs/path"
                    },
                    "depth": {
                        "type": "integer",
                        "minimum": 0
                    },
                    "fields": {
                        "type": "array",
                        "items": {
                            "type": "string",
                            "maxLength": 100
                        },
                        "maxItems": 50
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
                    "blocks": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/node"
                        }
                    },
                    "markup": {
                        "type": "string"
                    },
                    "settings": {
                        "type": "object"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                    },
                    "view": {
                        "enum": [
                            "outline",
                            "tree",
                            "full",
                            "markup"
                        ],
                        "default": "outline"
                    },
                    "path": {
                        "type": "string",
                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                    },
                    "depth": {
                        "type": "integer",
                        "minimum": 0
                    },
                    "fields": {
                        "type": "array",
                        "items": {
                            "type": "string",
                            "maxLength": 100
                        },
                        "maxItems": 50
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
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_too_large",
                "gb_block_not_found"
            ]
        },
        "gb_kit": {
            "name": "gb_kit",
            "kind": "write",
            "scope": "admin",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Change global styles in one call: tokens, layout, viewport, block and element styles, section styles, theme style variation, fonts, custom CSS. Changes are staged and previewable until gb_publish with \"kit\".",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/kit/ops"
            },
            "cli": {
                "command": "wpos gb kit-apply",
                "file": "ops"
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "ops"
                ],
                "properties": {
                    "ops": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 100,
                        "items": {
                            "$ref": "../common.json#/$defs/kit_op"
                        }
                    },
                    "kit_hash": {
                        "$ref": "../common.json#/$defs/kit_hash"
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
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "outcome",
                    "ops",
                    "kit_hash",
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
                    "source": {
                        "const": "staged"
                    },
                    "kit_hash": {
                        "$ref": "../common.json#/$defs/kit_hash"
                    },
                    "ops": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/op_result"
                        }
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
                    "ops": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 100,
                        "items": {
                            "description": "One gb_kit op (03 §6); the same ops go in gb_site plan.kit.ops.",
                            "oneOf": [
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "type",
                                        "slug",
                                        "value"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "token.set"
                                        },
                                        "type": {
                                            "enum": [
                                                "color",
                                                "gradient",
                                                "duotone",
                                                "font_size",
                                                "font_family",
                                                "spacing",
                                                "shadow"
                                            ],
                                            "description": "The preset list: color (palette), gradient, duotone, font_size, font_family, spacing, shadow."
                                        },
                                        "slug": {
                                            "type": "string",
                                            "description": "Preset slug (letters, digits, - and _); blocks reference it as var:preset|<type>|<slug>. A theme slug is overridden."
                                        },
                                        "value": {
                                            "description": "color/gradient/shadow/spacing: a CSS string; font_size: a CSS size or {size, fluid?}; font_family: a CSS font-family string; duotone: a list of two or more colours."
                                        },
                                        "name": {
                                            "type": "string",
                                            "description": "Display name (default: from the slug)."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "type",
                                        "slug"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "token.delete"
                                        },
                                        "type": {
                                            "enum": [
                                                "color",
                                                "gradient",
                                                "duotone",
                                                "font_size",
                                                "font_family",
                                                "spacing",
                                                "shadow"
                                            ]
                                        },
                                        "slug": {
                                            "type": "string"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "layout.set"
                                        },
                                        "content_size": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "settings.layout.contentSize (a CSS length; null removes)."
                                        },
                                        "wide_size": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "settings.layout.wideSize (a CSS length; null removes)."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "viewport.set"
                                        },
                                        "mobile": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "Mobile breakpoint (px, em or rem; null removes). 7.1+."
                                        },
                                        "tablet": {
                                            "type": [
                                                "string",
                                                "null"
                                            ],
                                            "description": "Tablet breakpoint, larger than mobile."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "style"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "style.set"
                                        },
                                        "style": {
                                            "type": "object",
                                            "description": "theme.json style object (color, typography, spacing, border, shadow, …); null values delete keys in patch mode."
                                        },
                                        "block": {
                                            "type": "string",
                                            "description": "Block type name (core/group): style every instance of it."
                                        },
                                        "element": {
                                            "type": "string",
                                            "description": "Element: link, heading, h1-h6, button, caption, cite."
                                        },
                                        "variation": {
                                            "type": "string",
                                            "description": "With block: a block style variation name (styles.blocks.<block>.variations.<name>)."
                                        },
                                        "mode": {
                                            "enum": [
                                                "patch",
                                                "replace"
                                            ],
                                            "default": "patch"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "style.delete"
                                        },
                                        "block": {
                                            "type": "string",
                                            "description": "Block type name (core/group): style every instance of it."
                                        },
                                        "element": {
                                            "type": "string",
                                            "description": "Element: link, heading, h1-h6, button, caption, cite."
                                        },
                                        "variation": {
                                            "type": "string",
                                            "description": "With block: a block style variation name (styles.blocks.<block>.variations.<name>)."
                                        },
                                        "keys": {
                                            "type": "array",
                                            "items": {
                                                "type": "string"
                                            },
                                            "description": "Dotted style keys to remove (color.text); none removes the whole target."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "name",
                                        "label",
                                        "block_types",
                                        "style"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "section_style.set"
                                        },
                                        "name": {
                                            "type": "string",
                                            "description": "Lowercase slug (a-z, 0-9, -): blocks use it as class is-style-<name> or set_style {variation: <name>}."
                                        },
                                        "label": {
                                            "type": "string",
                                            "description": "Label shown in the editor's Styles panel."
                                        },
                                        "block_types": {
                                            "type": "array",
                                            "minItems": 1,
                                            "items": {
                                                "type": "string"
                                            },
                                            "description": "Block names the style is offered for (core/group, core/columns, …)."
                                        },
                                        "style": {
                                            "type": "object",
                                            "description": "theme.json style object of the section (color, spacing, elements, nested blocks)."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "name"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "section_style.delete"
                                        },
                                        "name": {
                                            "type": "string"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "variation.apply"
                                        },
                                        "title": {
                                            "type": "string",
                                            "description": "A theme style variation's title as gb_kit_get lists it."
                                        },
                                        "slug": {
                                            "type": "string",
                                            "description": "Or its slug."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "font.install"
                                        },
                                        "slug": {
                                            "type": "string"
                                        },
                                        "name": {
                                            "type": "string"
                                        },
                                        "font_family": {
                                            "type": "string",
                                            "description": "CSS font-family value (\"Brand Sans\", sans-serif)."
                                        },
                                        "faces": {
                                            "type": "array",
                                            "minItems": 1,
                                            "items": {
                                                "type": "object",
                                                "required": [
                                                    "src"
                                                ],
                                                "properties": {
                                                    "src": {
                                                        "type": "string"
                                                    },
                                                    "weight": {
                                                        "type": [
                                                            "string",
                                                            "integer"
                                                        ]
                                                    },
                                                    "style": {
                                                        "type": "string"
                                                    },
                                                    "unicode_range": {
                                                        "type": "string"
                                                    }
                                                },
                                                "additionalProperties": false
                                            },
                                            "description": "Font files to sideload."
                                        },
                                        "collection": {
                                            "type": "string",
                                            "description": "Or a Font Library collection slug (with collection_family)."
                                        },
                                        "collection_family": {
                                            "type": "string"
                                        },
                                        "activate": {
                                            "type": "boolean",
                                            "default": true,
                                            "description": "Add the family to settings.typography.fontFamilies."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "slug"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "font.uninstall"
                                        },
                                        "slug": {
                                            "type": "string"
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "css"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "css.set"
                                        },
                                        "css": {
                                            "type": "string",
                                            "description": "Custom CSS ('' removes); needs edit_css; warns gb_custom_css. Last resort."
                                        },
                                        "block": {
                                            "type": "string",
                                            "description": "Block type for styles.blocks.<block>.css; none: the whole site."
                                        }
                                    },
                                    "additionalProperties": false
                                },
                                {
                                    "type": "object",
                                    "required": [
                                        "op",
                                        "path",
                                        "value"
                                    ],
                                    "properties": {
                                        "op": {
                                            "const": "settings.set"
                                        },
                                        "path": {
                                            "type": "string",
                                            "description": "Dotted theme.json path starting settings. or styles."
                                        },
                                        "value": {
                                            "description": "Any JSON value; null deletes."
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            ]
                        }
                    },
                    "kit_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token of the staged kit (01 §6). Stale → gb_conflict."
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
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_conflict",
                "gb_busy",
                "gb_too_large",
                "gb_draft_stale",
                "gb_corrupt_data",
                "gb_unsupported_feature",
                "gb_media_blocked",
                "gb_media_error"
            ]
        },
        "gb_kit_get": {
            "name": "gb_kit_get",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Global styles: tokens (palette, gradients, duotone, fonts, font sizes, spacing, shadows, layout, viewport; each slug once), block and element styles, section styles, theme style variations and installed fonts; merged, user, staged or theme layer. part=all is a summary (variations as names and summaries, section styles without styles); detail=full or one named part gives everything.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/kit"
            },
            "cli": {
                "command": "wpos gb kit",
                "positional": [
                    "part"
                ],
                "flags": {
                    "layer": "layer",
                    "detail": "detail"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "part": {
                        "enum": [
                            "all",
                            "tokens",
                            "styles",
                            "section_styles",
                            "variations",
                            "fonts",
                            "raw"
                        ],
                        "default": "all"
                    },
                    "layer": {
                        "enum": [
                            "merged",
                            "user",
                            "staged",
                            "theme"
                        ],
                        "default": "merged"
                    },
                    "detail": {
                        "enum": [
                            "summary",
                            "full"
                        ],
                        "description": "summary (the default of part=all): variations as names and summaries, section styles without their styles; full (the default of one named part): everything"
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "layer",
                    "kit_hash",
                    "staged"
                ],
                "properties": {
                    "layer": {
                        "type": "string"
                    },
                    "kit_hash": {
                        "$ref": "../common.json#/$defs/kit_hash"
                    },
                    "staged": {
                        "type": "boolean"
                    },
                    "stale_staged": {
                        "type": "boolean"
                    },
                    "global_styles_id": {
                        "type": [
                            "integer",
                            "null"
                        ]
                    },
                    "tokens": {
                        "type": "object"
                    },
                    "styles": {
                        "type": "object"
                    },
                    "section_styles": {
                        "type": "array"
                    },
                    "variations": {
                        "type": "array"
                    },
                    "fonts": {
                        "type": "array"
                    },
                    "raw": {
                        "type": "object"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    },
                    "detail": {
                        "enum": [
                            "summary",
                            "full"
                        ]
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "part": {
                        "enum": [
                            "all",
                            "tokens",
                            "styles",
                            "section_styles",
                            "variations",
                            "fonts",
                            "raw"
                        ],
                        "default": "all"
                    },
                    "layer": {
                        "enum": [
                            "merged",
                            "user",
                            "staged",
                            "theme"
                        ],
                        "default": "merged"
                    },
                    "detail": {
                        "enum": [
                            "summary",
                            "full"
                        ],
                        "description": "summary (the default of part=all): variations as names and summaries, section styles without their styles; full (the default of one named part): everything"
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_corrupt_data"
            ]
        },
        "gb_media": {
            "name": "gb_media",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Sideload external images and files into the media library, so blocks get a real attachment id, sizeSlug and wp-image-N class. Reuses an attachment already sideloaded from the same URL.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/media"
            },
            "cli": {
                "command": "wpos gb media",
                "positional": [
                    "url"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "items"
                ],
                "properties": {
                    "items": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 20,
                        "items": {
                            "type": "object",
                            "required": [
                                "url"
                            ],
                            "properties": {
                                "url": {
                                    "type": "string",
                                    "pattern": "^https?://",
                                    "maxLength": 2048
                                },
                                "alt": {
                                    "type": "string",
                                    "maxLength": 1000
                                },
                                "title": {
                                    "type": "string",
                                    "maxLength": 500
                                },
                                "caption": {
                                    "type": "string",
                                    "maxLength": 2000
                                },
                                "ref": {
                                    "type": "string",
                                    "maxLength": 64
                                }
                            },
                            "additionalProperties": false
                        }
                    },
                    "dedupe": {
                        "type": "boolean",
                        "default": true
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "outcome",
                    "items",
                    "warnings"
                ],
                "properties": {
                    "outcome": {
                        "enum": [
                            "saved",
                            "noop",
                            "partial"
                        ]
                    },
                    "items": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "url",
                                "outcome"
                            ],
                            "properties": {
                                "url": {
                                    "type": "string"
                                },
                                "ref": {
                                    "type": "string"
                                },
                                "outcome": {
                                    "enum": [
                                        "saved",
                                        "reused",
                                        "failed"
                                    ]
                                },
                                "attachment_id": {
                                    "type": "integer"
                                },
                                "src": {
                                    "type": "string"
                                },
                                "sizes": {
                                    "type": "object"
                                },
                                "mime": {
                                    "type": "string"
                                },
                                "error": {
                                    "type": "object"
                                }
                            }
                        }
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
                    "items"
                ],
                "properties": {
                    "items": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 20,
                        "items": {
                            "type": "object",
                            "required": [
                                "url"
                            ],
                            "properties": {
                                "url": {
                                    "type": "string",
                                    "pattern": "^https?://",
                                    "maxLength": 2048
                                },
                                "alt": {
                                    "type": "string",
                                    "maxLength": 1000
                                },
                                "title": {
                                    "type": "string",
                                    "maxLength": 500
                                },
                                "caption": {
                                    "type": "string",
                                    "maxLength": 2000
                                },
                                "ref": {
                                    "type": "string",
                                    "maxLength": 64
                                }
                            },
                            "additionalProperties": false
                        }
                    },
                    "dedupe": {
                        "type": "boolean",
                        "default": true
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_media_blocked",
                "gb_media_error",
                "gb_too_large"
            ]
        },
        "gb_patterns": {
            "name": "gb_patterns",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Registered patterns and synced patterns (wp_block) with categories, the block types they are meant for, and override slots; content on request.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/patterns"
            },
            "cli": {
                "command": "wpos gb patterns",
                "flags": {
                    "search": "search",
                    "category": "category",
                    "content": {
                        "field": "include_content",
                        "value": true
                    }
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "kind": {
                        "enum": [
                            "registered",
                            "synced",
                            "any"
                        ],
                        "default": "any"
                    },
                    "search": {
                        "type": "string",
                        "maxLength": 200
                    },
                    "category": {
                        "type": "string",
                        "maxLength": 100
                    },
                    "block_type": {
                        "$ref": "../common.json#/$defs/block_name"
                    },
                    "name": {
                        "type": "string",
                        "maxLength": 200,
                        "description": "One registered pattern by name, or a synced pattern id."
                    },
                    "include_content": {
                        "type": "boolean",
                        "default": false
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
                        "default": 50
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "patterns"
                ],
                "properties": {
                    "total": {
                        "type": "integer"
                    },
                    "categories": {
                        "type": "array"
                    },
                    "patterns": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "kind",
                                "name",
                                "title"
                            ],
                            "properties": {
                                "kind": {
                                    "enum": [
                                        "registered",
                                        "synced"
                                    ]
                                },
                                "name": {
                                    "type": "string"
                                },
                                "id": {
                                    "type": [
                                        "integer",
                                        "null"
                                    ]
                                },
                                "title": {
                                    "type": "string"
                                },
                                "categories": {
                                    "type": "array"
                                },
                                "block_types": {
                                    "type": "array"
                                },
                                "sync_status": {
                                    "enum": [
                                        "synced",
                                        "unsynced",
                                        null
                                    ]
                                },
                                "overrides": {
                                    "type": "array"
                                },
                                "content": {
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
                    "kind": {
                        "enum": [
                            "registered",
                            "synced",
                            "any"
                        ],
                        "default": "any"
                    },
                    "search": {
                        "type": "string",
                        "maxLength": 200
                    },
                    "category": {
                        "type": "string",
                        "maxLength": 100
                    },
                    "block_type": {
                        "type": "string",
                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                        "description": "Registered block type name, e.g. core/group."
                    },
                    "name": {
                        "type": "string",
                        "maxLength": 200,
                        "description": "One registered pattern by name, or a synced pattern id."
                    },
                    "include_content": {
                        "type": "boolean",
                        "default": false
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
                        "default": 50
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found"
            ]
        },
        "gb_preview": {
            "name": "gb_preview",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Mint a short-lived, single-use anonymous link showing a page as it will look after publishing: its draft, plus the acting user's other drafts and the staged kit by default. Do not hand it to people.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/preview"
            },
            "cli": {
                "command": "wpos gb preview",
                "positional": [
                    "doc"
                ],
                "flags": {
                    "path": "path",
                    "ttl": "ttl",
                    "allow-private": {
                        "field": "allow_private",
                        "value": true
                    }
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "path": {
                        "type": "string",
                        "pattern": "^/",
                        "maxLength": 2048
                    },
                    "include": {
                        "oneOf": [
                            {
                                "enum": [
                                    "mine",
                                    "none"
                                ]
                            },
                            {
                                "type": "array",
                                "maxItems": 100,
                                "items": {
                                    "$ref": "../common.json#/$defs/subject_ref"
                                }
                            }
                        ],
                        "default": "mine"
                    },
                    "ttl": {
                        "type": "integer",
                        "minimum": 30,
                        "maximum": 600,
                        "default": 600
                    },
                    "allow_private": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "url",
                    "expires_at",
                    "single_use"
                ],
                "properties": {
                    "url": {
                        "type": "string"
                    },
                    "path": {
                        "type": "string"
                    },
                    "expires_at": {
                        "type": "string"
                    },
                    "expires_in": {
                        "type": "integer"
                    },
                    "single_use": {
                        "const": true
                    },
                    "overlay": {
                        "type": "array",
                        "items": {
                            "type": "string"
                        }
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                    },
                    "path": {
                        "type": "string",
                        "pattern": "^/",
                        "maxLength": 2048
                    },
                    "include": {
                        "oneOf": [
                            {
                                "enum": [
                                    "mine",
                                    "none"
                                ]
                            },
                            {
                                "type": "array",
                                "maxItems": 100,
                                "items": {
                                    "description": "A document reference, or \"kit\" for the staged global styles.",
                                    "oneOf": [
                                        {
                                            "type": "string",
                                            "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                                            "maxLength": 200,
                                            "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                                        },
                                        {
                                            "const": "kit"
                                        }
                                    ]
                                }
                            }
                        ],
                        "default": "mine"
                    },
                    "ttl": {
                        "type": "integer",
                        "minimum": 30,
                        "maximum": 600,
                        "default": 600
                    },
                    "allow_private": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_unsupported_feature"
            ]
        },
        "gb_publish": {
            "name": "gb_publish",
            "kind": "write",
            "scope": "derived",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Make drafts and the staged kit live: list documents and/or \"kit\" in items, or give site=<plan_id> from gb_site. Status is kept unless status=publish. Refuses unmaterialized or editor-invalid blocks unless force. Kit needs admin scope.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/publish"
            },
            "cli": {
                "command": "wpos gb publish",
                "positional": [
                    "items"
                ],
                "flags": {
                    "site": "site",
                    "status": "status"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "items": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 100,
                        "items": {
                            "$ref": "../common.json#/$defs/subject_ref"
                        }
                    },
                    "site": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{8,64}$"
                    },
                    "base_hashes": {
                        "type": "object",
                        "additionalProperties": {
                            "type": "string",
                            "pattern": "^[0-9a-f]{16}$"
                        }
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
                    "items",
                    "warnings"
                ],
                "properties": {
                    "outcome": {
                        "enum": [
                            "saved",
                            "noop",
                            "partial"
                        ]
                    },
                    "items": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "doc",
                                "outcome"
                            ],
                            "properties": {
                                "doc": {
                                    "type": "string"
                                },
                                "outcome": {
                                    "enum": [
                                        "saved",
                                        "noop",
                                        "failed",
                                        "skipped"
                                    ]
                                },
                                "promoted": {
                                    "type": "boolean"
                                },
                                "status": {
                                    "type": "string"
                                },
                                "base_hash": {
                                    "$ref": "../common.json#/$defs/base_hash"
                                },
                                "view_url": {
                                    "type": [
                                        "string",
                                        "null"
                                    ]
                                },
                                "error": {
                                    "type": "object"
                                }
                            }
                        }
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
                "required": [],
                "properties": {
                    "items": {
                        "type": "array",
                        "minItems": 1,
                        "maxItems": 100,
                        "items": {
                            "description": "A document reference, or \"kit\" for the staged global styles.",
                            "oneOf": [
                                {
                                    "type": "string",
                                    "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                                    "maxLength": 200,
                                    "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                                },
                                {
                                    "const": "kit"
                                }
                            ]
                        }
                    },
                    "site": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{8,64}$"
                    },
                    "base_hashes": {
                        "type": "object",
                        "additionalProperties": {
                            "type": "string",
                            "pattern": "^[0-9a-f]{16}$"
                        }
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
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_conflict",
                "gb_locked",
                "gb_busy",
                "gb_draft_stale",
                "gb_unmaterialized",
                "gb_invalid_block",
                "gb_corrupt_data"
            ]
        },
        "gb_push": {
            "name": "gb_push",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Replace a document's whole tree (the write half of pull/push): blocks from a full read, or markup. Unchanged blocks keep their bytes. Needs base_hash unless force is true.",
            "rest": {
                "method": "PUT",
                "path": "wpcursor-ewb/v2/gb/document/tree"
            },
            "cli": {
                "command": "wpos gb push",
                "positional": [
                    "file"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "blocks": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/node_input"
                        }
                    },
                    "markup": {
                        "type": "string",
                        "maxLength": 1048576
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
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                        "description": "Render after saving and report blocks that did not render (04 §8)."
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow writing core/html and core/freeform blocks."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow removing blocks of unregistered types."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks, block locks and a stale or missing base_hash."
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
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                    },
                    "blocks": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                            "required": [
                                "name"
                            ],
                            "properties": {
                                "name": {
                                    "type": "string",
                                    "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                    "description": "Registered block type name, e.g. core/group."
                                },
                                "attrs": {
                                    "type": "object"
                                },
                                "inner": {
                                    "type": "array",
                                    "items": {
                                        "type": "object",
                                        "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                        "additionalProperties": true
                                    }
                                },
                                "html": {
                                    "type": "string",
                                    "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                },
                                "ref": {
                                    "type": "string",
                                    "minLength": 1,
                                    "maxLength": 64,
                                    "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                },
                                "sideload": {
                                    "type": "boolean",
                                    "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                },
                                "path": {
                                    "type": "string",
                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                },
                                "bid": {
                                    "type": "string",
                                    "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                    "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                },
                                "markup": {
                                    "type": "string",
                                    "description": "Ignored on input; present when a full read is pushed back."
                                },
                                "unknown": {
                                    "type": "boolean",
                                    "description": "Ignored on input; present when a full read is pushed back."
                                }
                            },
                            "additionalProperties": false
                        }
                    },
                    "markup": {
                        "type": "string",
                        "maxLength": 1048576
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → gb_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                        "description": "Render after saving and report blocks that did not render (04 §8)."
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow writing core/html and core/freeform blocks."
                    },
                    "drop_unknown": {
                        "type": "boolean",
                        "default": false,
                        "description": "Allow removing blocks of unregistered types."
                    },
                    "force": {
                        "type": "boolean",
                        "default": false,
                        "description": "Override post locks, block locks and a stale or missing base_hash."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_conflict",
                "gb_locked",
                "gb_busy",
                "gb_too_large",
                "gb_draft_stale",
                "gb_draft_exists",
                "gb_unknown_type",
                "gb_bad_nesting",
                "gb_multiple_forbidden",
                "gb_block_locked",
                "gb_attr_invalid",
                "gb_markup_mismatch",
                "gb_reparse_mismatch",
                "gb_html_not_allowed",
                "gb_unknown_block",
                "gb_block_theme_required",
                "gb_unsupported_feature"
            ]
        },
        "gb_schema": {
            "name": "gb_schema",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "One block type in full: attributes (type, enum, default, source and selector), supports and the style schema they allow, block styles, variations, nesting rules, bindable attributes, markup path and fingerprint, and an example.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/block-schema"
            },
            "cli": {
                "command": "wpos gb schema",
                "positional": [
                    "block"
                ]
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "block"
                ],
                "properties": {
                    "block": {
                        "$ref": "../common.json#/$defs/block_name"
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "name",
                    "attributes",
                    "supports",
                    "markup_path"
                ],
                "properties": {
                    "name": {
                        "type": "string"
                    },
                    "title": {
                        "type": "string"
                    },
                    "attributes": {
                        "type": "object"
                    },
                    "supports": {
                        "type": "object"
                    },
                    "style_schema": {
                        "type": "object"
                    },
                    "styles": {
                        "type": "array"
                    },
                    "variations": {
                        "type": "array"
                    },
                    "parent": {
                        "type": [
                            "array",
                            "null"
                        ]
                    },
                    "ancestor": {
                        "type": [
                            "array",
                            "null"
                        ]
                    },
                    "allowed_blocks": {
                        "type": [
                            "array",
                            "null"
                        ]
                    },
                    "uses_context": {
                        "type": "array"
                    },
                    "provides_context": {
                        "type": "object"
                    },
                    "bindable": {
                        "type": "array",
                        "items": {
                            "type": "string"
                        }
                    },
                    "save": {
                        "enum": [
                            "markup",
                            "inner_only",
                            "none",
                            "unknown"
                        ]
                    },
                    "markup_path": {
                        "enum": [
                            "dynamic",
                            "generator",
                            "materializer"
                        ]
                    },
                    "fingerprint": {
                        "type": "string"
                    },
                    "generator_proven": {
                        "type": "boolean"
                    },
                    "example": {
                        "type": "object"
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "block"
                ],
                "properties": {
                    "block": {
                        "type": "string",
                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                        "description": "Registered block type name, e.g. core/group."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_unknown_type"
            ]
        },
        "gb_settings": {
            "name": "gb_settings",
            "kind": "write",
            "scope": "write",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": false,
                "idempotentHint": false
            },
            "description": "Change document fields: title, slug, excerpt, assigned template, featured image, REST-registered meta; template description; part area; pattern sync status. Published documents stage the change in the draft.",
            "rest": {
                "method": "PATCH",
                "path": "wpcursor-ewb/v2/gb/document/settings"
            },
            "cli": {
                "command": "wpos gb settings",
                "positional": [
                    "doc"
                ],
                "flags": {
                    "title": "title",
                    "slug": "slug",
                    "template": "template",
                    "excerpt": "excerpt",
                    "image": "featured_image"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "title": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 500
                    },
                    "slug": {
                        "type": "string",
                        "pattern": "^[a-z0-9-]{1,200}$"
                    },
                    "excerpt": {
                        "type": "string",
                        "maxLength": 10000
                    },
                    "template": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 200
                    },
                    "featured_image": {
                        "type": [
                            "integer",
                            "null"
                        ],
                        "minimum": 1
                    },
                    "meta": {
                        "type": "object"
                    },
                    "description": {
                        "type": "string",
                        "maxLength": 1000
                    },
                    "area": {
                        "type": "string",
                        "pattern": "^[a-z0-9-]{1,50}$",
                        "description": "Template part area: header, footer, uncategorized, navigation-overlay, or one a plugin adds (default_wp_template_part_areas)."
                    },
                    "sync": {
                        "enum": [
                            "synced",
                            "unsynced"
                        ]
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
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                    "force": {
                        "type": "boolean",
                        "default": false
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
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                    },
                    "title": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 500
                    },
                    "slug": {
                        "type": "string",
                        "pattern": "^[a-z0-9-]{1,200}$"
                    },
                    "excerpt": {
                        "type": "string",
                        "maxLength": 10000
                    },
                    "template": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 200
                    },
                    "featured_image": {
                        "type": [
                            "integer",
                            "null"
                        ],
                        "minimum": 1
                    },
                    "meta": {
                        "type": "object"
                    },
                    "description": {
                        "type": "string",
                        "maxLength": 1000
                    },
                    "area": {
                        "type": "string",
                        "pattern": "^[a-z0-9-]{1,50}$",
                        "description": "Template part area: header, footer, uncategorized, navigation-overlay, or one a plugin adds (default_wp_template_part_areas)."
                    },
                    "sync": {
                        "enum": [
                            "synced",
                            "unsynced"
                        ]
                    },
                    "base_hash": {
                        "type": "string",
                        "pattern": "^[0-9a-f]{16}$",
                        "description": "Concurrency token from the last read or write. Stale → gb_conflict."
                    },
                    "target": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto",
                        "description": "auto: the draft for published documents (01 §5). live: save the main post directly."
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
                    "force": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_conflict",
                "gb_locked",
                "gb_busy",
                "gb_draft_stale",
                "gb_draft_exists"
            ]
        },
        "gb_site": {
            "name": "gb_site",
            "kind": "write",
            "scope": "derived",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Apply a whole-site plan in one run: kit, template parts, templates, navigation, patterns and pages. Everything is staged or drafted; publish it with gb_publish site=<plan_id>. Supports dry_run. Scope admin when the plan has kit ops.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/site"
            },
            "cli": {
                "command": "wpos gb site",
                "file": "plan"
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "plan"
                ],
                "properties": {
                    "plan": {
                        "$ref": "../common.json#/$defs/site_plan"
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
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
                    "plan_id",
                    "items",
                    "warnings"
                ],
                "properties": {
                    "outcome": {
                        "enum": [
                            "saved",
                            "dry_run",
                            "partial"
                        ]
                    },
                    "plan_id": {
                        "type": "string"
                    },
                    "items": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "section",
                                "outcome"
                            ],
                            "properties": {
                                "section": {
                                    "enum": [
                                        "kit",
                                        "parts",
                                        "templates",
                                        "navigation",
                                        "patterns",
                                        "pages"
                                    ]
                                },
                                "ref": {
                                    "type": "string"
                                },
                                "doc": {
                                    "type": "string"
                                },
                                "matched": {
                                    "enum": [
                                        "created",
                                        "existing"
                                    ],
                                    "description": "created: the plan made this document; existing: the item matched a document the site already has (a page by slug, a template or part by slug) and the plan edits it (EVAL2). A page matched by slug also gets warning gb_site_existing."
                                },
                                "created": {
                                    "type": "boolean",
                                    "description": "true when the plan created the document (matched created)."
                                },
                                "base_hash": {
                                    "type": "string",
                                    "description": "The document's base_hash after everything the plan set on it (content, template, status), for the next write."
                                },
                                "source": {
                                    "type": "string"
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
                                "error": {
                                    "type": "object"
                                },
                                "runtime": {
                                    "$ref": "../common.json#/$defs/runtime_job",
                                    "description": "The runtime job this item's write returned (02 §5), if any."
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
                    "runtime": {
                        "$ref": "../common.json#/$defs/runtime_job"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    },
                    "undo": {
                        "type": "object"
                    },
                    "runtime_jobs": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/runtime_job"
                        },
                        "description": "Every item's runtime job, in plan order (EVAL-F1); `runtime` is the first of them."
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "plan"
                ],
                "properties": {
                    "plan": {
                        "type": "object",
                        "description": "A whole-site plan for gb_site (03 §11).",
                        "properties": {
                            "kit": {
                                "type": "object",
                                "required": [
                                    "ops"
                                ],
                                "properties": {
                                    "ops": {
                                        "type": "array",
                                        "minItems": 1,
                                        "items": {
                                            "description": "One gb_kit op (03 §6); the same ops go in gb_site plan.kit.ops.",
                                            "oneOf": [
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op",
                                                        "type",
                                                        "slug",
                                                        "value"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "token.set"
                                                        },
                                                        "type": {
                                                            "enum": [
                                                                "color",
                                                                "gradient",
                                                                "duotone",
                                                                "font_size",
                                                                "font_family",
                                                                "spacing",
                                                                "shadow"
                                                            ],
                                                            "description": "The preset list: color (palette), gradient, duotone, font_size, font_family, spacing, shadow."
                                                        },
                                                        "slug": {
                                                            "type": "string",
                                                            "description": "Preset slug (letters, digits, - and _); blocks reference it as var:preset|<type>|<slug>. A theme slug is overridden."
                                                        },
                                                        "value": {
                                                            "description": "color/gradient/shadow/spacing: a CSS string; font_size: a CSS size or {size, fluid?}; font_family: a CSS font-family string; duotone: a list of two or more colours."
                                                        },
                                                        "name": {
                                                            "type": "string",
                                                            "description": "Display name (default: from the slug)."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op",
                                                        "type",
                                                        "slug"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "token.delete"
                                                        },
                                                        "type": {
                                                            "enum": [
                                                                "color",
                                                                "gradient",
                                                                "duotone",
                                                                "font_size",
                                                                "font_family",
                                                                "spacing",
                                                                "shadow"
                                                            ]
                                                        },
                                                        "slug": {
                                                            "type": "string"
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "layout.set"
                                                        },
                                                        "content_size": {
                                                            "type": [
                                                                "string",
                                                                "null"
                                                            ],
                                                            "description": "settings.layout.contentSize (a CSS length; null removes)."
                                                        },
                                                        "wide_size": {
                                                            "type": [
                                                                "string",
                                                                "null"
                                                            ],
                                                            "description": "settings.layout.wideSize (a CSS length; null removes)."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "viewport.set"
                                                        },
                                                        "mobile": {
                                                            "type": [
                                                                "string",
                                                                "null"
                                                            ],
                                                            "description": "Mobile breakpoint (px, em or rem; null removes). 7.1+."
                                                        },
                                                        "tablet": {
                                                            "type": [
                                                                "string",
                                                                "null"
                                                            ],
                                                            "description": "Tablet breakpoint, larger than mobile."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op",
                                                        "style"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "style.set"
                                                        },
                                                        "style": {
                                                            "type": "object",
                                                            "description": "theme.json style object (color, typography, spacing, border, shadow, …); null values delete keys in patch mode."
                                                        },
                                                        "block": {
                                                            "type": "string",
                                                            "description": "Block type name (core/group): style every instance of it."
                                                        },
                                                        "element": {
                                                            "type": "string",
                                                            "description": "Element: link, heading, h1-h6, button, caption, cite."
                                                        },
                                                        "variation": {
                                                            "type": "string",
                                                            "description": "With block: a block style variation name (styles.blocks.<block>.variations.<name>)."
                                                        },
                                                        "mode": {
                                                            "enum": [
                                                                "patch",
                                                                "replace"
                                                            ],
                                                            "default": "patch"
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "style.delete"
                                                        },
                                                        "block": {
                                                            "type": "string",
                                                            "description": "Block type name (core/group): style every instance of it."
                                                        },
                                                        "element": {
                                                            "type": "string",
                                                            "description": "Element: link, heading, h1-h6, button, caption, cite."
                                                        },
                                                        "variation": {
                                                            "type": "string",
                                                            "description": "With block: a block style variation name (styles.blocks.<block>.variations.<name>)."
                                                        },
                                                        "keys": {
                                                            "type": "array",
                                                            "items": {
                                                                "type": "string"
                                                            },
                                                            "description": "Dotted style keys to remove (color.text); none removes the whole target."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op",
                                                        "name",
                                                        "label",
                                                        "block_types",
                                                        "style"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "section_style.set"
                                                        },
                                                        "name": {
                                                            "type": "string",
                                                            "description": "Lowercase slug (a-z, 0-9, -): blocks use it as class is-style-<name> or set_style {variation: <name>}."
                                                        },
                                                        "label": {
                                                            "type": "string",
                                                            "description": "Label shown in the editor's Styles panel."
                                                        },
                                                        "block_types": {
                                                            "type": "array",
                                                            "minItems": 1,
                                                            "items": {
                                                                "type": "string"
                                                            },
                                                            "description": "Block names the style is offered for (core/group, core/columns, …)."
                                                        },
                                                        "style": {
                                                            "type": "object",
                                                            "description": "theme.json style object of the section (color, spacing, elements, nested blocks)."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op",
                                                        "name"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "section_style.delete"
                                                        },
                                                        "name": {
                                                            "type": "string"
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "variation.apply"
                                                        },
                                                        "title": {
                                                            "type": "string",
                                                            "description": "A theme style variation's title as gb_kit_get lists it."
                                                        },
                                                        "slug": {
                                                            "type": "string",
                                                            "description": "Or its slug."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "font.install"
                                                        },
                                                        "slug": {
                                                            "type": "string"
                                                        },
                                                        "name": {
                                                            "type": "string"
                                                        },
                                                        "font_family": {
                                                            "type": "string",
                                                            "description": "CSS font-family value (\"Brand Sans\", sans-serif)."
                                                        },
                                                        "faces": {
                                                            "type": "array",
                                                            "minItems": 1,
                                                            "items": {
                                                                "type": "object",
                                                                "required": [
                                                                    "src"
                                                                ],
                                                                "properties": {
                                                                    "src": {
                                                                        "type": "string"
                                                                    },
                                                                    "weight": {
                                                                        "type": [
                                                                            "string",
                                                                            "integer"
                                                                        ]
                                                                    },
                                                                    "style": {
                                                                        "type": "string"
                                                                    },
                                                                    "unicode_range": {
                                                                        "type": "string"
                                                                    }
                                                                },
                                                                "additionalProperties": false
                                                            },
                                                            "description": "Font files to sideload."
                                                        },
                                                        "collection": {
                                                            "type": "string",
                                                            "description": "Or a Font Library collection slug (with collection_family)."
                                                        },
                                                        "collection_family": {
                                                            "type": "string"
                                                        },
                                                        "activate": {
                                                            "type": "boolean",
                                                            "default": true,
                                                            "description": "Add the family to settings.typography.fontFamilies."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op",
                                                        "slug"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "font.uninstall"
                                                        },
                                                        "slug": {
                                                            "type": "string"
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op",
                                                        "css"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "css.set"
                                                        },
                                                        "css": {
                                                            "type": "string",
                                                            "description": "Custom CSS ('' removes); needs edit_css; warns gb_custom_css. Last resort."
                                                        },
                                                        "block": {
                                                            "type": "string",
                                                            "description": "Block type for styles.blocks.<block>.css; none: the whole site."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                },
                                                {
                                                    "type": "object",
                                                    "required": [
                                                        "op",
                                                        "path",
                                                        "value"
                                                    ],
                                                    "properties": {
                                                        "op": {
                                                            "const": "settings.set"
                                                        },
                                                        "path": {
                                                            "type": "string",
                                                            "description": "Dotted theme.json path starting settings. or styles."
                                                        },
                                                        "value": {
                                                            "description": "Any JSON value; null deletes."
                                                        }
                                                    },
                                                    "additionalProperties": false
                                                }
                                            ]
                                        }
                                    }
                                },
                                "additionalProperties": false
                            },
                            "parts": {
                                "type": "array",
                                "items": {
                                    "type": "object",
                                    "required": [
                                        "slug",
                                        "content"
                                    ],
                                    "properties": {
                                        "ref": {
                                            "type": "string"
                                        },
                                        "slug": {
                                            "type": "string",
                                            "pattern": "^[a-z0-9-]+$"
                                        },
                                        "title": {
                                            "type": "string"
                                        },
                                        "area": {
                                            "type": "string",
                                            "pattern": "^[a-z0-9-]{1,50}$",
                                            "description": "Template part area: header, footer, uncategorized, navigation-overlay, or one a plugin adds (default_wp_template_part_areas)."
                                        },
                                        "content": {
                                            "type": "object",
                                            "required": [
                                                "format",
                                                "content"
                                            ],
                                            "properties": {
                                                "format": {
                                                    "enum": [
                                                        "tree",
                                                        "markup",
                                                        "gbx",
                                                        "html",
                                                        "markdown"
                                                    ]
                                                },
                                                "content": {
                                                    "description": "tree: array of node_input; every other format: a string.",
                                                    "oneOf": [
                                                        {
                                                            "type": "array",
                                                            "items": {
                                                                "type": "object",
                                                                "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                                                "required": [
                                                                    "name"
                                                                ],
                                                                "properties": {
                                                                    "name": {
                                                                        "type": "string",
                                                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                        "description": "Registered block type name, e.g. core/group."
                                                                    },
                                                                    "attrs": {
                                                                        "type": "object"
                                                                    },
                                                                    "inner": {
                                                                        "type": "array",
                                                                        "items": {
                                                                            "type": "object",
                                                                            "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                                            "additionalProperties": true
                                                                        }
                                                                    },
                                                                    "html": {
                                                                        "type": "string",
                                                                        "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                                    },
                                                                    "ref": {
                                                                        "type": "string",
                                                                        "minLength": 1,
                                                                        "maxLength": 64,
                                                                        "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                                    },
                                                                    "sideload": {
                                                                        "type": "boolean",
                                                                        "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                                    },
                                                                    "path": {
                                                                        "type": "string",
                                                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                                    },
                                                                    "bid": {
                                                                        "type": "string",
                                                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                                    },
                                                                    "markup": {
                                                                        "type": "string",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    },
                                                                    "unknown": {
                                                                        "type": "boolean",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    }
                                                                },
                                                                "additionalProperties": false
                                                            }
                                                        },
                                                        {
                                                            "type": "string",
                                                            "maxLength": 1048576
                                                        }
                                                    ]
                                                },
                                                "css": {
                                                    "type": "string",
                                                    "description": "html only: stylesheet the converter maps to styles (03 §9)."
                                                }
                                            },
                                            "additionalProperties": false
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            },
                            "templates": {
                                "type": "array",
                                "items": {
                                    "type": "object",
                                    "required": [
                                        "slug",
                                        "content"
                                    ],
                                    "properties": {
                                        "ref": {
                                            "type": "string"
                                        },
                                        "slug": {
                                            "type": "string",
                                            "pattern": "^[a-z0-9-]+$"
                                        },
                                        "title": {
                                            "type": "string"
                                        },
                                        "description": {
                                            "type": "string"
                                        },
                                        "content": {
                                            "type": "object",
                                            "required": [
                                                "format",
                                                "content"
                                            ],
                                            "properties": {
                                                "format": {
                                                    "enum": [
                                                        "tree",
                                                        "markup",
                                                        "gbx",
                                                        "html",
                                                        "markdown"
                                                    ]
                                                },
                                                "content": {
                                                    "description": "tree: array of node_input; every other format: a string.",
                                                    "oneOf": [
                                                        {
                                                            "type": "array",
                                                            "items": {
                                                                "type": "object",
                                                                "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                                                "required": [
                                                                    "name"
                                                                ],
                                                                "properties": {
                                                                    "name": {
                                                                        "type": "string",
                                                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                        "description": "Registered block type name, e.g. core/group."
                                                                    },
                                                                    "attrs": {
                                                                        "type": "object"
                                                                    },
                                                                    "inner": {
                                                                        "type": "array",
                                                                        "items": {
                                                                            "type": "object",
                                                                            "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                                            "additionalProperties": true
                                                                        }
                                                                    },
                                                                    "html": {
                                                                        "type": "string",
                                                                        "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                                    },
                                                                    "ref": {
                                                                        "type": "string",
                                                                        "minLength": 1,
                                                                        "maxLength": 64,
                                                                        "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                                    },
                                                                    "sideload": {
                                                                        "type": "boolean",
                                                                        "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                                    },
                                                                    "path": {
                                                                        "type": "string",
                                                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                                    },
                                                                    "bid": {
                                                                        "type": "string",
                                                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                                    },
                                                                    "markup": {
                                                                        "type": "string",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    },
                                                                    "unknown": {
                                                                        "type": "boolean",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    }
                                                                },
                                                                "additionalProperties": false
                                                            }
                                                        },
                                                        {
                                                            "type": "string",
                                                            "maxLength": 1048576
                                                        }
                                                    ]
                                                },
                                                "css": {
                                                    "type": "string",
                                                    "description": "html only: stylesheet the converter maps to styles (03 §9)."
                                                }
                                            },
                                            "additionalProperties": false
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            },
                            "navigation": {
                                "type": "array",
                                "items": {
                                    "type": "object",
                                    "required": [
                                        "ref",
                                        "title"
                                    ],
                                    "properties": {
                                        "ref": {
                                            "type": "string"
                                        },
                                        "title": {
                                            "type": "string"
                                        },
                                        "seed": {
                                            "enum": [
                                                "classic_menu",
                                                "page_list",
                                                "none"
                                            ]
                                        },
                                        "menu_id": {
                                            "type": "integer",
                                            "minimum": 1
                                        },
                                        "content": {
                                            "type": "object",
                                            "required": [
                                                "format",
                                                "content"
                                            ],
                                            "properties": {
                                                "format": {
                                                    "enum": [
                                                        "tree",
                                                        "markup",
                                                        "gbx",
                                                        "html",
                                                        "markdown"
                                                    ]
                                                },
                                                "content": {
                                                    "description": "tree: array of node_input; every other format: a string.",
                                                    "oneOf": [
                                                        {
                                                            "type": "array",
                                                            "items": {
                                                                "type": "object",
                                                                "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                                                "required": [
                                                                    "name"
                                                                ],
                                                                "properties": {
                                                                    "name": {
                                                                        "type": "string",
                                                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                        "description": "Registered block type name, e.g. core/group."
                                                                    },
                                                                    "attrs": {
                                                                        "type": "object"
                                                                    },
                                                                    "inner": {
                                                                        "type": "array",
                                                                        "items": {
                                                                            "type": "object",
                                                                            "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                                            "additionalProperties": true
                                                                        }
                                                                    },
                                                                    "html": {
                                                                        "type": "string",
                                                                        "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                                    },
                                                                    "ref": {
                                                                        "type": "string",
                                                                        "minLength": 1,
                                                                        "maxLength": 64,
                                                                        "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                                    },
                                                                    "sideload": {
                                                                        "type": "boolean",
                                                                        "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                                    },
                                                                    "path": {
                                                                        "type": "string",
                                                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                                    },
                                                                    "bid": {
                                                                        "type": "string",
                                                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                                    },
                                                                    "markup": {
                                                                        "type": "string",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    },
                                                                    "unknown": {
                                                                        "type": "boolean",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    }
                                                                },
                                                                "additionalProperties": false
                                                            }
                                                        },
                                                        {
                                                            "type": "string",
                                                            "maxLength": 1048576
                                                        }
                                                    ]
                                                },
                                                "css": {
                                                    "type": "string",
                                                    "description": "html only: stylesheet the converter maps to styles (03 §9)."
                                                }
                                            },
                                            "additionalProperties": false
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            },
                            "patterns": {
                                "type": "array",
                                "items": {
                                    "type": "object",
                                    "required": [
                                        "ref",
                                        "title",
                                        "content"
                                    ],
                                    "properties": {
                                        "ref": {
                                            "type": "string"
                                        },
                                        "title": {
                                            "type": "string"
                                        },
                                        "sync": {
                                            "enum": [
                                                "synced",
                                                "unsynced"
                                            ]
                                        },
                                        "categories": {
                                            "type": "array",
                                            "items": {
                                                "type": "string"
                                            }
                                        },
                                        "content": {
                                            "type": "object",
                                            "required": [
                                                "format",
                                                "content"
                                            ],
                                            "properties": {
                                                "format": {
                                                    "enum": [
                                                        "tree",
                                                        "markup",
                                                        "gbx",
                                                        "html",
                                                        "markdown"
                                                    ]
                                                },
                                                "content": {
                                                    "description": "tree: array of node_input; every other format: a string.",
                                                    "oneOf": [
                                                        {
                                                            "type": "array",
                                                            "items": {
                                                                "type": "object",
                                                                "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                                                "required": [
                                                                    "name"
                                                                ],
                                                                "properties": {
                                                                    "name": {
                                                                        "type": "string",
                                                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                        "description": "Registered block type name, e.g. core/group."
                                                                    },
                                                                    "attrs": {
                                                                        "type": "object"
                                                                    },
                                                                    "inner": {
                                                                        "type": "array",
                                                                        "items": {
                                                                            "type": "object",
                                                                            "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                                            "additionalProperties": true
                                                                        }
                                                                    },
                                                                    "html": {
                                                                        "type": "string",
                                                                        "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                                    },
                                                                    "ref": {
                                                                        "type": "string",
                                                                        "minLength": 1,
                                                                        "maxLength": 64,
                                                                        "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                                    },
                                                                    "sideload": {
                                                                        "type": "boolean",
                                                                        "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                                    },
                                                                    "path": {
                                                                        "type": "string",
                                                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                                    },
                                                                    "bid": {
                                                                        "type": "string",
                                                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                                    },
                                                                    "markup": {
                                                                        "type": "string",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    },
                                                                    "unknown": {
                                                                        "type": "boolean",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    }
                                                                },
                                                                "additionalProperties": false
                                                            }
                                                        },
                                                        {
                                                            "type": "string",
                                                            "maxLength": 1048576
                                                        }
                                                    ]
                                                },
                                                "css": {
                                                    "type": "string",
                                                    "description": "html only: stylesheet the converter maps to styles (03 §9)."
                                                }
                                            },
                                            "additionalProperties": false
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            },
                            "pages": {
                                "type": "array",
                                "items": {
                                    "type": "object",
                                    "required": [
                                        "ref",
                                        "title",
                                        "content"
                                    ],
                                    "properties": {
                                        "ref": {
                                            "type": "string"
                                        },
                                        "title": {
                                            "type": "string"
                                        },
                                        "slug": {
                                            "type": "string"
                                        },
                                        "post_type": {
                                            "type": "string"
                                        },
                                        "template": {
                                            "type": "string"
                                        },
                                        "front_page": {
                                            "type": "boolean"
                                        },
                                        "content": {
                                            "type": "object",
                                            "required": [
                                                "format",
                                                "content"
                                            ],
                                            "properties": {
                                                "format": {
                                                    "enum": [
                                                        "tree",
                                                        "markup",
                                                        "gbx",
                                                        "html",
                                                        "markdown"
                                                    ]
                                                },
                                                "content": {
                                                    "description": "tree: array of node_input; every other format: a string.",
                                                    "oneOf": [
                                                        {
                                                            "type": "array",
                                                            "items": {
                                                                "type": "object",
                                                                "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
                                                                "required": [
                                                                    "name"
                                                                ],
                                                                "properties": {
                                                                    "name": {
                                                                        "type": "string",
                                                                        "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
                                                                        "description": "Registered block type name, e.g. core/group."
                                                                    },
                                                                    "attrs": {
                                                                        "type": "object"
                                                                    },
                                                                    "inner": {
                                                                        "type": "array",
                                                                        "items": {
                                                                            "type": "object",
                                                                            "description": "A block node, same shape as the enclosing node (name, attrs, inner, ...).",
                                                                            "additionalProperties": true
                                                                        }
                                                                    },
                                                                    "html": {
                                                                        "type": "string",
                                                                        "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                                                                    },
                                                                    "ref": {
                                                                        "type": "string",
                                                                        "minLength": 1,
                                                                        "maxLength": 64,
                                                                        "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                                                                    },
                                                                    "sideload": {
                                                                        "type": "boolean",
                                                                        "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                                                                    },
                                                                    "path": {
                                                                        "type": "string",
                                                                        "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                                                        "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                                                    },
                                                                    "bid": {
                                                                        "type": "string",
                                                                        "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
                                                                        "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
                                                                    },
                                                                    "markup": {
                                                                        "type": "string",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    },
                                                                    "unknown": {
                                                                        "type": "boolean",
                                                                        "description": "Ignored on input; present when a full read is pushed back."
                                                                    }
                                                                },
                                                                "additionalProperties": false
                                                            }
                                                        },
                                                        {
                                                            "type": "string",
                                                            "maxLength": 1048576
                                                        }
                                                    ]
                                                },
                                                "css": {
                                                    "type": "string",
                                                    "description": "html only: stylesheet the converter maps to styles (03 §9)."
                                                }
                                            },
                                            "additionalProperties": false
                                        }
                                    },
                                    "additionalProperties": false
                                }
                            }
                        },
                        "additionalProperties": false
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false
                    },
                    "allow_html": {
                        "type": "boolean",
                        "default": false
                    },
                    "verify": {
                        "type": "boolean",
                        "default": false
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_conflict",
                "gb_locked",
                "gb_busy",
                "gb_too_large",
                "gb_draft_stale",
                "gb_draft_exists",
                "gb_unknown_type",
                "gb_bad_nesting",
                "gb_multiple_forbidden",
                "gb_block_locked",
                "gb_attr_invalid",
                "gb_markup_mismatch",
                "gb_reparse_mismatch",
                "gb_html_not_allowed",
                "gb_unknown_block",
                "gb_block_theme_required",
                "gb_unsupported_feature",
                "gb_corrupt_data",
                "gb_media_blocked",
                "gb_media_error"
            ]
        },
        "gb_status": {
            "name": "gb_status",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "What this site can do with blocks: WordPress features detected, block or classic theme, editor runtime, proven generators, binding sources, limits. Call first.",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/status"
            },
            "cli": {
                "command": "wpos gb status"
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
                    "engine",
                    "wordpress",
                    "features",
                    "runtime",
                    "generators",
                    "limits"
                ],
                "properties": {
                    "engine": {
                        "type": "object",
                        "properties": {
                            "enabled": {
                                "type": "boolean"
                            },
                            "version": {
                                "type": "string"
                            }
                        }
                    },
                    "wordpress": {
                        "type": "object",
                        "properties": {
                            "version": {
                                "type": "string"
                            },
                            "block_theme": {
                                "type": "boolean"
                            },
                            "theme": {
                                "type": "string"
                            },
                            "template_parts": {
                                "type": "boolean"
                            },
                            "block_templates": {
                                "type": "boolean"
                            }
                        }
                    },
                    "features": {
                        "type": "object",
                        "description": "One boolean per detected feature (03 §1.1), plus block_theme and user_style_layer (false: WordPress keeps no user style layer for this theme, so gb_kit is gb_unsupported_feature).",
                        "additionalProperties": {
                            "type": "boolean"
                        }
                    },
                    "runtime": {
                        "type": "object",
                        "properties": {
                            "mintable": {
                                "type": "boolean"
                            },
                            "last_used_at": {
                                "type": [
                                    "string",
                                    "null"
                                ]
                            },
                            "last_used_via": {
                                "enum": [
                                    "server_browser",
                                    "spa",
                                    "ci",
                                    null
                                ]
                            }
                        }
                    },
                    "generators": {
                        "type": "object",
                        "properties": {
                            "block_library": {
                                "type": "string"
                            },
                            "proven": {
                                "type": "array",
                                "items": {
                                    "type": "string"
                                }
                            },
                            "unproven": {
                                "type": "array",
                                "items": {
                                    "type": "string"
                                }
                            }
                        }
                    },
                    "bindings": {
                        "type": "array",
                        "items": {
                            "type": "string"
                        }
                    },
                    "abilities": {
                        "type": "object",
                        "properties": {
                            "registered": {
                                "type": "boolean"
                            },
                            "mcp_adapter": {
                                "type": "boolean"
                            }
                        }
                    },
                    "limits": {
                        "type": "object"
                    },
                    "blockers": {
                        "type": "array",
                        "items": {
                            "type": "string"
                        }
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
                "gb_internal"
            ]
        },
        "gb_theme": {
            "name": "gb_theme",
            "kind": "write",
            "scope": "derived",
            "annotations": {
                "readOnlyHint": false,
                "destructiveHint": true,
                "idempotentHint": false
            },
            "description": "Theme files (block themes): status lists database customisations not in files; create_child makes a WPOS child theme of the active theme carrying them as files (activate:true switches to it and checks the look); save writes a WPOS child's customisations to its files and removes the database copies. Admin scope except status.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/theme"
            },
            "cli": {
                "command": "wpos gb theme",
                "positional": [
                    "action"
                ],
                "flags": {
                    "name": "name",
                    "slug": "slug",
                    "activate": "activate",
                    "skip-pending": "skip_pending",
                    "dry-run": "dry_run"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "action"
                ],
                "properties": {
                    "action": {
                        "enum": [
                            "status",
                            "create_child",
                            "save"
                        ],
                        "description": "status: read only. create_child: new WPOS child theme of the active block theme. save: write the active WPOS child theme's database customisations to its files."
                    },
                    "name": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 80,
                        "description": "create_child: the child theme's name (default \"<parent name> Child\")."
                    },
                    "slug": {
                        "type": "string",
                        "pattern": "^[a-z0-9][a-z0-9-]{0,62}$",
                        "description": "create_child: folder under wp-content/themes (default \"<parent>-child\")."
                    },
                    "activate": {
                        "type": "boolean",
                        "default": false,
                        "description": "create_child: switch the site to the child theme and compare the look before and after."
                    },
                    "skip_pending": {
                        "type": "boolean",
                        "default": false,
                        "description": "create_child / save: leave documents with engine drafts (and a staged kit) in the database instead of refusing with gb_theme_pending."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false,
                        "description": "create_child / save: report the files that would be written; nothing is changed."
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "action",
                    "outcome",
                    "theme",
                    "warnings"
                ],
                "properties": {
                    "action": {
                        "enum": [
                            "status",
                            "create_child",
                            "save"
                        ]
                    },
                    "outcome": {
                        "enum": [
                            "report",
                            "saved",
                            "noop",
                            "dry_run"
                        ]
                    },
                    "theme": {
                        "type": "object",
                        "required": [
                            "stylesheet",
                            "block_theme",
                            "wpos_child"
                        ],
                        "properties": {
                            "stylesheet": {
                                "type": "string"
                            },
                            "name": {
                                "type": "string"
                            },
                            "template": {
                                "type": "string",
                                "description": "The parent theme's folder when the active theme is a child theme, else the active theme's own."
                            },
                            "child_theme": {
                                "type": "boolean"
                            },
                            "block_theme": {
                                "type": "boolean"
                            },
                            "wpos_child": {
                                "type": "boolean",
                                "description": "The active theme was created by WPOS (style.css header \"WPOS Child Theme\"): the only theme gb_theme save writes."
                            },
                            "wpos_children": {
                                "type": "array",
                                "description": "Installed WPOS child themes of the active theme (status).",
                                "items": {
                                    "type": "string"
                                }
                            }
                        }
                    },
                    "filesystem": {
                        "type": "object",
                        "properties": {
                            "method": {
                                "type": "string",
                                "description": "get_filesystem_method() for the themes folder; only \"direct\" is written."
                            },
                            "writable": {
                                "type": "boolean"
                            },
                            "file_edit": {
                                "type": "boolean",
                                "description": "false when DISALLOW_FILE_EDIT is set."
                            },
                            "file_mods": {
                                "type": "boolean",
                                "description": "false when DISALLOW_FILE_MODS is set."
                            },
                            "can_write": {
                                "type": "boolean"
                            },
                            "reason": {
                                "type": [
                                    "string",
                                    "null"
                                ]
                            }
                        }
                    },
                    "customizations": {
                        "type": "array",
                        "description": "Database customisations of the active theme that are not in its files.",
                        "items": {
                            "type": "object",
                            "required": [
                                "what"
                            ],
                            "properties": {
                                "what": {
                                    "enum": [
                                        "template",
                                        "template_part",
                                        "global_styles"
                                    ]
                                },
                                "doc": {
                                    "type": "string"
                                },
                                "slug": {
                                    "type": "string"
                                },
                                "title": {
                                    "type": "string"
                                },
                                "area": {
                                    "type": "string"
                                },
                                "has_file": {
                                    "type": "boolean",
                                    "description": "The theme (or its parent) ships a file this customisation overrides."
                                },
                                "pending": {
                                    "type": "boolean",
                                    "description": "An engine draft (or a staged kit) is waiting on it."
                                },
                                "summary": {
                                    "type": "object",
                                    "description": "Templates and parts: blocks and lines of the stored copy against the file. Global styles: the paths the user layer sets.",
                                    "additionalProperties": true
                                }
                            }
                        }
                    },
                    "pending": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "item",
                                "reason"
                            ],
                            "properties": {
                                "item": {
                                    "type": "string"
                                },
                                "reason": {
                                    "type": "string"
                                }
                            }
                        }
                    },
                    "child": {
                        "type": "object",
                        "properties": {
                            "stylesheet": {
                                "type": "string"
                            },
                            "name": {
                                "type": "string"
                            },
                            "path": {
                                "type": "string",
                                "description": "The folder, relative to wp-content."
                            },
                            "created": {
                                "type": "boolean"
                            },
                            "activated": {
                                "type": "boolean"
                            }
                        }
                    },
                    "files": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "path",
                                "action"
                            ],
                            "properties": {
                                "path": {
                                    "type": "string",
                                    "description": "Relative to the child theme folder."
                                },
                                "action": {
                                    "enum": [
                                        "created",
                                        "updated",
                                        "unchanged"
                                    ]
                                },
                                "bytes": {
                                    "type": "integer"
                                },
                                "from": {
                                    "type": "string"
                                }
                            }
                        }
                    },
                    "removed": {
                        "type": "array",
                        "description": "save: database copies removed after their file was written (undoable).",
                        "items": {
                            "type": "string"
                        }
                    },
                    "kept_in_db": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "what",
                                "reason"
                            ],
                            "properties": {
                                "what": {
                                    "type": "string"
                                },
                                "reason": {
                                    "type": "string"
                                }
                            }
                        }
                    },
                    "skipped": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "item",
                                "reason"
                            ],
                            "properties": {
                                "item": {
                                    "type": "string"
                                },
                                "reason": {
                                    "type": "string"
                                }
                            }
                        }
                    },
                    "verify": {
                        "type": "object",
                        "description": "create_child with activate: the look before and after the switch.",
                        "properties": {
                            "same": {
                                "type": "boolean"
                            },
                            "checks": {
                                "type": "array",
                                "items": {
                                    "type": "object",
                                    "required": [
                                        "what",
                                        "same"
                                    ],
                                    "properties": {
                                        "what": {
                                            "type": "string"
                                        },
                                        "same": {
                                            "type": "boolean"
                                        },
                                        "detail": {
                                            "type": "string"
                                        }
                                    }
                                }
                            }
                        }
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
                    "action"
                ],
                "properties": {
                    "action": {
                        "enum": [
                            "status",
                            "create_child",
                            "save"
                        ],
                        "description": "status: read only. create_child: new WPOS child theme of the active block theme. save: write the active WPOS child theme's database customisations to its files."
                    },
                    "name": {
                        "type": "string",
                        "minLength": 1,
                        "maxLength": 80,
                        "description": "create_child: the child theme's name (default \"<parent name> Child\")."
                    },
                    "slug": {
                        "type": "string",
                        "pattern": "^[a-z0-9][a-z0-9-]{0,62}$",
                        "description": "create_child: folder under wp-content/themes (default \"<parent>-child\")."
                    },
                    "activate": {
                        "type": "boolean",
                        "default": false,
                        "description": "create_child: switch the site to the child theme and compare the look before and after."
                    },
                    "skip_pending": {
                        "type": "boolean",
                        "default": false,
                        "description": "create_child / save: leave documents with engine drafts (and a staged kit) in the database instead of refusing with gb_theme_pending."
                    },
                    "dry_run": {
                        "type": "boolean",
                        "default": false,
                        "description": "create_child / save: report the files that would be written; nothing is changed."
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_corrupt_data",
                "gb_too_large",
                "gb_theme_classic",
                "gb_theme_not_owned",
                "gb_theme_file_edit_disabled",
                "gb_theme_fs_unavailable",
                "gb_theme_pending",
                "gb_theme_exists"
            ]
        },
        "gb_validate": {
            "name": "gb_validate",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Check a document or arbitrary block markup without writing. mode=structure runs L0 in PHP; mode=editor also returns a runtime job for the block editor's own validation (L2). Send the job's results back with job+results to record them.",
            "rest": {
                "method": "POST",
                "path": "wpcursor-ewb/v2/gb/validate"
            },
            "cli": {
                "command": "wpos gb validate",
                "positional": [
                    "doc"
                ],
                "flags": {
                    "editor": {
                        "field": "mode",
                        "value": "editor"
                    },
                    "file": "content"
                }
            },
            "input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "content": {
                        "type": "string",
                        "maxLength": 1048576,
                        "description": "Block markup to check instead of a document."
                    },
                    "source": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto"
                    },
                    "mode": {
                        "enum": [
                            "structure",
                            "editor"
                        ],
                        "default": "structure"
                    },
                    "job": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{16,128}$"
                    },
                    "results": {
                        "type": "array",
                        "maxItems": 5000,
                        "items": {
                            "type": "object",
                            "required": [
                                "path",
                                "valid"
                            ],
                            "properties": {
                                "path": {
                                    "$ref": "../common.json#/$defs/path"
                                },
                                "name": {
                                    "type": "string"
                                },
                                "valid": {
                                    "type": "boolean"
                                },
                                "deprecated": {
                                    "type": "boolean"
                                },
                                "issues": {
                                    "type": "array",
                                    "items": {
                                        "type": "string"
                                    }
                                }
                            },
                            "additionalProperties": false
                        }
                    }
                },
                "additionalProperties": false
            },
            "output_schema": {
                "type": "object",
                "required": [
                    "valid",
                    "levels",
                    "problems"
                ],
                "properties": {
                    "valid": {
                        "type": [
                            "boolean",
                            "null"
                        ],
                        "description": "null while the editor level is pending."
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "levels": {
                        "type": "object",
                        "properties": {
                            "l0": {
                                "enum": [
                                    "pass",
                                    "fail"
                                ]
                            },
                            "l1": {
                                "enum": [
                                    "proven",
                                    "unproven",
                                    "n/a"
                                ]
                            },
                            "l2": {
                                "enum": [
                                    "pass",
                                    "fail",
                                    "pending",
                                    "unavailable",
                                    "skipped"
                                ]
                            }
                        }
                    },
                    "problems": {
                        "type": "array",
                        "items": {
                            "type": "object",
                            "required": [
                                "level",
                                "code"
                            ],
                            "properties": {
                                "level": {
                                    "enum": [
                                        "l0",
                                        "l1",
                                        "l2"
                                    ]
                                },
                                "code": {
                                    "type": "string"
                                },
                                "path": {
                                    "type": "string"
                                },
                                "name": {
                                    "type": "string"
                                },
                                "message": {
                                    "type": "string"
                                }
                            }
                        }
                    },
                    "runtime": {
                        "$ref": "../common.json#/$defs/runtime_job"
                    },
                    "counts": {
                        "$ref": "../common.json#/$defs/counts"
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [],
                "properties": {
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                    },
                    "content": {
                        "type": "string",
                        "maxLength": 1048576,
                        "description": "Block markup to check instead of a document."
                    },
                    "source": {
                        "enum": [
                            "auto",
                            "live"
                        ],
                        "default": "auto"
                    },
                    "mode": {
                        "enum": [
                            "structure",
                            "editor"
                        ],
                        "default": "structure"
                    },
                    "job": {
                        "type": "string",
                        "pattern": "^[A-Za-z0-9_-]{16,128}$"
                    },
                    "results": {
                        "type": "array",
                        "maxItems": 5000,
                        "items": {
                            "type": "object",
                            "required": [
                                "path",
                                "valid"
                            ],
                            "properties": {
                                "path": {
                                    "type": "string",
                                    "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
                                    "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
                                },
                                "name": {
                                    "type": "string"
                                },
                                "valid": {
                                    "type": "boolean"
                                },
                                "deprecated": {
                                    "type": "boolean"
                                },
                                "issues": {
                                    "type": "array",
                                    "items": {
                                        "type": "string"
                                    }
                                }
                            },
                            "additionalProperties": false
                        }
                    }
                },
                "additionalProperties": false
            },
            "errors": [
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_too_large",
                "gb_runtime_unavailable"
            ]
        },
        "gb_verify": {
            "name": "gb_verify",
            "kind": "read",
            "scope": "read",
            "annotations": {
                "readOnlyHint": true,
                "destructiveHint": false,
                "idempotentHint": true
            },
            "description": "Check what a document shows. mode=render renders it server-side and reports blocks that produced nothing (L3); mode=editor runs gb_validate editor; mode=visual returns the gb_preview input and the checks for the visual verifier (L4).",
            "rest": {
                "method": "GET",
                "path": "wpcursor-ewb/v2/gb/verify"
            },
            "cli": {
                "command": "wpos gb verify",
                "positional": [
                    "doc"
                ],
                "flags": {
                    "mode": "mode",
                    "live": {
                        "field": "source",
                        "value": "live"
                    }
                }
            },
            "input_schema": {
                "type": "object",
                "required": [
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "$ref": "../common.json#/$defs/doc_ref"
                    },
                    "mode": {
                        "enum": [
                            "render",
                            "editor",
                            "visual"
                        ],
                        "default": "render"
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
                "type": "object",
                "required": [
                    "doc",
                    "mode"
                ],
                "properties": {
                    "doc": {
                        "type": "string"
                    },
                    "mode": {
                        "type": "string"
                    },
                    "source": {
                        "$ref": "../common.json#/$defs/source"
                    },
                    "base_hash": {
                        "$ref": "../common.json#/$defs/base_hash"
                    },
                    "render": {
                        "$ref": "../common.json#/$defs/verify_result"
                    },
                    "editor": {
                        "type": "object"
                    },
                    "visual": {
                        "type": "object",
                        "properties": {
                            "preview_input": {
                                "type": "object"
                            },
                            "viewports": {
                                "type": "array",
                                "items": {
                                    "type": "integer"
                                }
                            },
                            "checks": {
                                "type": "array"
                            }
                        }
                    },
                    "warnings": {
                        "type": "array",
                        "items": {
                            "$ref": "../common.json#/$defs/warning"
                        }
                    }
                }
            },
            "mcp_input_schema": {
                "type": "object",
                "required": [
                    "doc"
                ],
                "properties": {
                    "doc": {
                        "type": "string",
                        "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
                        "maxLength": 200,
                        "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
                    },
                    "mode": {
                        "enum": [
                            "render",
                            "editor",
                            "visual"
                        ],
                        "default": "render"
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
                "gb_invalid_input",
                "gb_disabled",
                "gb_forbidden",
                "gb_internal",
                "gb_not_found",
                "gb_not_editable",
                "gb_too_large",
                "gb_runtime_unavailable"
            ]
        }
    },
    "common_defs": {
        "doc_ref": {
            "type": "string",
            "pattern": "^((post|pattern|navigation):[1-9][0-9]*|(template|template_part):[^/\\s]+//[^/\\s]+)$",
            "maxLength": 200,
            "description": "Document reference \"<kind>:<id>\": post:12, pattern:40, navigation:7, template:twentytwentyfive//home, template_part:twentytwentyfive//header (01 §1)."
        },
        "subject_ref": {
            "description": "A document reference, or \"kit\" for the staged global styles.",
            "oneOf": [
                {
                    "$ref": "#/$defs/doc_ref"
                },
                {
                    "const": "kit"
                }
            ]
        },
        "kind": {
            "enum": [
                "post",
                "template",
                "template_part",
                "pattern",
                "navigation"
            ]
        },
        "base_hash": {
            "type": "string",
            "pattern": "^[0-9a-f]{16}$",
            "description": "Concurrency token from the last read or write. Stale → gb_conflict."
        },
        "path": {
            "type": "string",
            "pattern": "^(0|[1-9][0-9]*)(\\.(0|[1-9][0-9]*))*$",
            "description": "Position in the tree, e.g. \"0.2.1\" (01 §3)."
        },
        "bid": {
            "type": "string",
            "pattern": "^b[0-9a-f]{4}-[0-9a-z]{1,6}$",
            "description": "Block id from a read, bound to the base_hash it was read with (01 §3)."
        },
        "block_name": {
            "type": "string",
            "pattern": "^[a-z][a-z0-9-]*/[a-z][a-z0-9-]*$",
            "description": "Registered block type name, e.g. core/group."
        },
        "address": {
            "description": "A block: path, bid, or a selector (01 §3).",
            "oneOf": [
                {
                    "$ref": "#/$defs/path"
                },
                {
                    "$ref": "#/$defs/bid"
                },
                {
                    "type": "object",
                    "required": [
                        "anchor"
                    ],
                    "properties": {
                        "anchor": {
                            "type": "string",
                            "minLength": 1,
                            "maxLength": 200
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "name"
                    ],
                    "properties": {
                        "name": {
                            "type": "string",
                            "minLength": 1,
                            "maxLength": 200,
                            "description": "metadata.name (the editor's \"Rename\")."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "block"
                    ],
                    "properties": {
                        "block": {
                            "$ref": "#/$defs/block_name"
                        },
                        "nth": {
                            "type": "integer",
                            "minimum": 0,
                            "default": 0,
                            "description": "Zero-based, document order."
                        }
                    },
                    "additionalProperties": false
                }
            ]
        },
        "parent": {
            "description": "Parent block address; null = document root.",
            "oneOf": [
                {
                    "$ref": "#/$defs/address"
                },
                {
                    "type": "null"
                }
            ]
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
        "node_input": {
            "type": "object",
            "description": "A block to write. attrs are the block's attributes, html-sourced ones included (02 §2.2). inner holds child blocks. html is optional caller markup, checked at L0.",
            "required": [
                "name"
            ],
            "properties": {
                "name": {
                    "$ref": "#/$defs/block_name"
                },
                "attrs": {
                    "type": "object"
                },
                "inner": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/node_input"
                    }
                },
                "html": {
                    "type": "string",
                    "description": "Saved markup of this block without its delimiters and without inner blocks' markup (02 §1, \"caller\")."
                },
                "ref": {
                    "type": "string",
                    "minLength": 1,
                    "maxLength": 64,
                    "description": "Caller-chosen name; the result maps it to the new path. Not stored."
                },
                "sideload": {
                    "type": "boolean",
                    "description": "Sideload the external media URL(s) in attrs into the media library first (03 §8)."
                },
                "path": {
                    "$ref": "#/$defs/path"
                },
                "bid": {
                    "$ref": "#/$defs/bid"
                },
                "markup": {
                    "type": "string",
                    "description": "Ignored on input; present when a full read is pushed back."
                },
                "unknown": {
                    "type": "boolean",
                    "description": "Ignored on input; present when a full read is pushed back."
                }
            },
            "additionalProperties": false
        },
        "node": {
            "type": "object",
            "description": "A block as read (01 §2).",
            "required": [
                "path",
                "bid",
                "name",
                "attrs",
                "inner"
            ],
            "properties": {
                "path": {
                    "$ref": "#/$defs/path"
                },
                "bid": {
                    "$ref": "#/$defs/bid"
                },
                "name": {
                    "type": "string"
                },
                "attrs": {
                    "type": "object"
                },
                "inner": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/node"
                    }
                },
                "html": {
                    "type": "string"
                },
                "markup": {
                    "enum": [
                        "dynamic",
                        "generator",
                        "materialized",
                        "caller",
                        "kept",
                        "unmaterialized",
                        "freeform",
                        "unknown"
                    ]
                },
                "unknown": {
                    "type": "boolean"
                },
                "unsourced": {
                    "type": "array",
                    "items": {
                        "type": "string"
                    }
                },
                "inner_truncated": {
                    "type": "integer",
                    "minimum": 1
                },
                "read_reduced": {
                    "type": "array",
                    "items": {
                        "enum": [
                            "path",
                            "fields"
                        ]
                    }
                }
            },
            "additionalProperties": false
        },
        "outline_line": {
            "type": "object",
            "required": [
                "d",
                "p",
                "b",
                "n"
            ],
            "properties": {
                "d": {
                    "type": "integer",
                    "minimum": 0
                },
                "p": {
                    "$ref": "#/$defs/path"
                },
                "b": {
                    "$ref": "#/$defs/bid"
                },
                "n": {
                    "type": "string"
                },
                "l": {
                    "type": "string"
                },
                "m": {
                    "enum": [
                        "unknown",
                        "unmaterialized",
                        "freeform",
                        "html"
                    ]
                }
            },
            "additionalProperties": false
        },
        "content_input": {
            "type": "object",
            "required": [
                "format",
                "content"
            ],
            "properties": {
                "format": {
                    "enum": [
                        "tree",
                        "markup",
                        "gbx",
                        "html",
                        "markdown"
                    ]
                },
                "content": {
                    "description": "tree: array of node_input; every other format: a string.",
                    "oneOf": [
                        {
                            "type": "array",
                            "items": {
                                "$ref": "#/$defs/node_input"
                            }
                        },
                        {
                            "type": "string",
                            "maxLength": 1048576
                        }
                    ]
                },
                "css": {
                    "type": "string",
                    "description": "html only: stylesheet the converter maps to styles (03 §9)."
                }
            },
            "additionalProperties": false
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
                "path": {
                    "type": "string"
                },
                "key": {
                    "type": "string"
                },
                "doc": {
                    "type": "string"
                },
                "data": {
                    "type": "object"
                },
                "ref": {
                    "type": "string",
                    "description": "gb_site: the plan item the warning is about (a new item has no doc yet)."
                }
            }
        },
        "op_result": {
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
                "outcome": {
                    "enum": [
                        "saved",
                        "dry_run",
                        "noop",
                        "failed",
                        "skipped"
                    ]
                },
                "path": {
                    "type": "string"
                },
                "paths": {
                    "type": "array",
                    "items": {
                        "type": "string"
                    }
                },
                "ref": {
                    "type": "string"
                },
                "markup": {
                    "type": "object",
                    "additionalProperties": {
                        "type": "integer"
                    },
                    "description": "Count of written blocks per markup path (02 §1)."
                },
                "error": {
                    "type": "object"
                }
            }
        },
        "runtime_job": {
            "type": "object",
            "description": "Work for the editor runtime (02 §5). Run it and send the results back through gb_apply (materialize) or gb_validate (validate).",
            "required": [
                "job",
                "url",
                "expires_at",
                "calls"
            ],
            "properties": {
                "job": {
                    "type": "string",
                    "pattern": "^[A-Za-z0-9_-]{16,128}$"
                },
                "url": {
                    "type": "string"
                },
                "expires_at": {
                    "type": "string"
                },
                "calls": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "required": [
                            "fn",
                            "input"
                        ],
                        "properties": {
                            "fn": {
                                "enum": [
                                    "validate",
                                    "materialize",
                                    "migrate"
                                ]
                            },
                            "input": {}
                        }
                    }
                }
            }
        },
        "counts": {
            "type": "object",
            "properties": {
                "blocks": {
                    "type": "integer"
                },
                "html_blocks": {
                    "type": "integer"
                },
                "freeform": {
                    "type": "integer"
                },
                "unknown": {
                    "type": "integer"
                },
                "unmaterialized": {
                    "type": "integer"
                }
            }
        },
        "write_result": {
            "type": "object",
            "required": [
                "outcome",
                "doc",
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
                "doc": {
                    "$ref": "#/$defs/doc_ref"
                },
                "source": {
                    "$ref": "#/$defs/source"
                },
                "has_draft": {
                    "type": "boolean"
                },
                "base_hash": {
                    "$ref": "#/$defs/base_hash"
                },
                "ops": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/op_result"
                    }
                },
                "refs": {
                    "type": "object",
                    "additionalProperties": {
                        "type": "string"
                    }
                },
                "counts": {
                    "$ref": "#/$defs/counts"
                },
                "warnings": {
                    "type": "array",
                    "items": {
                        "$ref": "#/$defs/warning"
                    }
                },
                "runtime": {
                    "$ref": "#/$defs/runtime_job"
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
        "create_dry_run_result": {
            "type": "object",
            "description": "gb_create with dry_run: everything is checked and nothing is inserted, so there is no doc.",
            "required": [
                "outcome",
                "warnings"
            ],
            "properties": {
                "outcome": {
                    "const": "dry_run"
                },
                "counts": {
                    "$ref": "#/$defs/counts"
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
        },
        "source": {
            "enum": [
                "draft",
                "live",
                "unpublished",
                "staged"
            ]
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
                            "path"
                        ],
                        "properties": {
                            "path": {
                                "type": "string"
                            },
                            "name": {
                                "type": "string"
                            },
                            "reason": {
                                "enum": [
                                    "unknown_type",
                                    "parent_not_rendered",
                                    "no_output",
                                    "hidden",
                                    "conditional",
                                    "render_error"
                                ]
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
                "doc",
                "kind",
                "title",
                "status",
                "source",
                "has_draft",
                "base_hash"
            ],
            "properties": {
                "doc": {
                    "$ref": "#/$defs/doc_ref"
                },
                "kind": {
                    "$ref": "#/$defs/kind"
                },
                "title": {
                    "type": "string"
                },
                "post_id": {
                    "type": [
                        "integer",
                        "null"
                    ],
                    "description": "null for a template or part that exists only as a theme file."
                },
                "post_type": {
                    "type": "string"
                },
                "status": {
                    "type": "string"
                },
                "theme": {
                    "type": "string"
                },
                "area": {
                    "type": "string"
                },
                "origin": {
                    "enum": [
                        "theme",
                        "custom",
                        "plugin",
                        null
                    ],
                    "description": "Templates and parts: where the live version comes from."
                },
                "has_theme_file": {
                    "type": "boolean"
                },
                "source": {
                    "$ref": "#/$defs/source"
                },
                "has_draft": {
                    "type": "boolean"
                },
                "stale_draft": {
                    "type": "boolean"
                },
                "draft_storage": {
                    "enum": [
                        "autosave",
                        "override",
                        null
                    ]
                },
                "pending_settings": {
                    "type": "object"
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
                "counts": {
                    "$ref": "#/$defs/counts"
                },
                "edit_url": {
                    "type": "string"
                },
                "view_url": {
                    "type": [
                        "string",
                        "null"
                    ]
                }
            }
        },
        "kit_hash": {
            "type": "string",
            "pattern": "^[0-9a-f]{16}$",
            "description": "Concurrency token of the staged kit (01 §6). Stale → gb_conflict."
        },
        "site_plan": {
            "type": "object",
            "description": "A whole-site plan for gb_site (03 §11).",
            "properties": {
                "kit": {
                    "type": "object",
                    "required": [
                        "ops"
                    ],
                    "properties": {
                        "ops": {
                            "type": "array",
                            "minItems": 1,
                            "items": {
                                "$ref": "#/$defs/kit_op"
                            }
                        }
                    },
                    "additionalProperties": false
                },
                "parts": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "required": [
                            "slug",
                            "content"
                        ],
                        "properties": {
                            "ref": {
                                "type": "string"
                            },
                            "slug": {
                                "type": "string",
                                "pattern": "^[a-z0-9-]+$"
                            },
                            "title": {
                                "type": "string"
                            },
                            "area": {
                                "type": "string",
                                "pattern": "^[a-z0-9-]{1,50}$",
                                "description": "Template part area: header, footer, uncategorized, navigation-overlay, or one a plugin adds (default_wp_template_part_areas)."
                            },
                            "content": {
                                "$ref": "#/$defs/content_input"
                            }
                        },
                        "additionalProperties": false
                    }
                },
                "templates": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "required": [
                            "slug",
                            "content"
                        ],
                        "properties": {
                            "ref": {
                                "type": "string"
                            },
                            "slug": {
                                "type": "string",
                                "pattern": "^[a-z0-9-]+$"
                            },
                            "title": {
                                "type": "string"
                            },
                            "description": {
                                "type": "string"
                            },
                            "content": {
                                "$ref": "#/$defs/content_input"
                            }
                        },
                        "additionalProperties": false
                    }
                },
                "navigation": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "required": [
                            "ref",
                            "title"
                        ],
                        "properties": {
                            "ref": {
                                "type": "string"
                            },
                            "title": {
                                "type": "string"
                            },
                            "seed": {
                                "enum": [
                                    "classic_menu",
                                    "page_list",
                                    "none"
                                ]
                            },
                            "menu_id": {
                                "type": "integer",
                                "minimum": 1
                            },
                            "content": {
                                "$ref": "#/$defs/content_input"
                            }
                        },
                        "additionalProperties": false
                    }
                },
                "patterns": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "required": [
                            "ref",
                            "title",
                            "content"
                        ],
                        "properties": {
                            "ref": {
                                "type": "string"
                            },
                            "title": {
                                "type": "string"
                            },
                            "sync": {
                                "enum": [
                                    "synced",
                                    "unsynced"
                                ]
                            },
                            "categories": {
                                "type": "array",
                                "items": {
                                    "type": "string"
                                }
                            },
                            "content": {
                                "$ref": "#/$defs/content_input"
                            }
                        },
                        "additionalProperties": false
                    }
                },
                "pages": {
                    "type": "array",
                    "items": {
                        "type": "object",
                        "required": [
                            "ref",
                            "title",
                            "content"
                        ],
                        "properties": {
                            "ref": {
                                "type": "string"
                            },
                            "title": {
                                "type": "string"
                            },
                            "slug": {
                                "type": "string"
                            },
                            "post_type": {
                                "type": "string"
                            },
                            "template": {
                                "type": "string"
                            },
                            "front_page": {
                                "type": "boolean"
                            },
                            "content": {
                                "$ref": "#/$defs/content_input"
                            }
                        },
                        "additionalProperties": false
                    }
                }
            },
            "additionalProperties": false
        },
        "kit_op": {
            "description": "One gb_kit op (03 §6); the same ops go in gb_site plan.kit.ops.",
            "oneOf": [
                {
                    "type": "object",
                    "required": [
                        "op",
                        "type",
                        "slug",
                        "value"
                    ],
                    "properties": {
                        "op": {
                            "const": "token.set"
                        },
                        "type": {
                            "enum": [
                                "color",
                                "gradient",
                                "duotone",
                                "font_size",
                                "font_family",
                                "spacing",
                                "shadow"
                            ],
                            "description": "The preset list: color (palette), gradient, duotone, font_size, font_family, spacing, shadow."
                        },
                        "slug": {
                            "type": "string",
                            "description": "Preset slug (letters, digits, - and _); blocks reference it as var:preset|<type>|<slug>. A theme slug is overridden."
                        },
                        "value": {
                            "description": "color/gradient/shadow/spacing: a CSS string; font_size: a CSS size or {size, fluid?}; font_family: a CSS font-family string; duotone: a list of two or more colours."
                        },
                        "name": {
                            "type": "string",
                            "description": "Display name (default: from the slug)."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op",
                        "type",
                        "slug"
                    ],
                    "properties": {
                        "op": {
                            "const": "token.delete"
                        },
                        "type": {
                            "enum": [
                                "color",
                                "gradient",
                                "duotone",
                                "font_size",
                                "font_family",
                                "spacing",
                                "shadow"
                            ]
                        },
                        "slug": {
                            "type": "string"
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op"
                    ],
                    "properties": {
                        "op": {
                            "const": "layout.set"
                        },
                        "content_size": {
                            "type": [
                                "string",
                                "null"
                            ],
                            "description": "settings.layout.contentSize (a CSS length; null removes)."
                        },
                        "wide_size": {
                            "type": [
                                "string",
                                "null"
                            ],
                            "description": "settings.layout.wideSize (a CSS length; null removes)."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op"
                    ],
                    "properties": {
                        "op": {
                            "const": "viewport.set"
                        },
                        "mobile": {
                            "type": [
                                "string",
                                "null"
                            ],
                            "description": "Mobile breakpoint (px, em or rem; null removes). 7.1+."
                        },
                        "tablet": {
                            "type": [
                                "string",
                                "null"
                            ],
                            "description": "Tablet breakpoint, larger than mobile."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op",
                        "style"
                    ],
                    "properties": {
                        "op": {
                            "const": "style.set"
                        },
                        "style": {
                            "type": "object",
                            "description": "theme.json style object (color, typography, spacing, border, shadow, …); null values delete keys in patch mode."
                        },
                        "block": {
                            "type": "string",
                            "description": "Block type name (core/group): style every instance of it."
                        },
                        "element": {
                            "type": "string",
                            "description": "Element: link, heading, h1-h6, button, caption, cite."
                        },
                        "variation": {
                            "type": "string",
                            "description": "With block: a block style variation name (styles.blocks.<block>.variations.<name>)."
                        },
                        "mode": {
                            "enum": [
                                "patch",
                                "replace"
                            ],
                            "default": "patch"
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op"
                    ],
                    "properties": {
                        "op": {
                            "const": "style.delete"
                        },
                        "block": {
                            "type": "string",
                            "description": "Block type name (core/group): style every instance of it."
                        },
                        "element": {
                            "type": "string",
                            "description": "Element: link, heading, h1-h6, button, caption, cite."
                        },
                        "variation": {
                            "type": "string",
                            "description": "With block: a block style variation name (styles.blocks.<block>.variations.<name>)."
                        },
                        "keys": {
                            "type": "array",
                            "items": {
                                "type": "string"
                            },
                            "description": "Dotted style keys to remove (color.text); none removes the whole target."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op",
                        "name",
                        "label",
                        "block_types",
                        "style"
                    ],
                    "properties": {
                        "op": {
                            "const": "section_style.set"
                        },
                        "name": {
                            "type": "string",
                            "description": "Lowercase slug (a-z, 0-9, -): blocks use it as class is-style-<name> or set_style {variation: <name>}."
                        },
                        "label": {
                            "type": "string",
                            "description": "Label shown in the editor's Styles panel."
                        },
                        "block_types": {
                            "type": "array",
                            "minItems": 1,
                            "items": {
                                "type": "string"
                            },
                            "description": "Block names the style is offered for (core/group, core/columns, …)."
                        },
                        "style": {
                            "type": "object",
                            "description": "theme.json style object of the section (color, spacing, elements, nested blocks)."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op",
                        "name"
                    ],
                    "properties": {
                        "op": {
                            "const": "section_style.delete"
                        },
                        "name": {
                            "type": "string"
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op"
                    ],
                    "properties": {
                        "op": {
                            "const": "variation.apply"
                        },
                        "title": {
                            "type": "string",
                            "description": "A theme style variation's title as gb_kit_get lists it."
                        },
                        "slug": {
                            "type": "string",
                            "description": "Or its slug."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op"
                    ],
                    "properties": {
                        "op": {
                            "const": "font.install"
                        },
                        "slug": {
                            "type": "string"
                        },
                        "name": {
                            "type": "string"
                        },
                        "font_family": {
                            "type": "string",
                            "description": "CSS font-family value (\"Brand Sans\", sans-serif)."
                        },
                        "faces": {
                            "type": "array",
                            "minItems": 1,
                            "items": {
                                "type": "object",
                                "required": [
                                    "src"
                                ],
                                "properties": {
                                    "src": {
                                        "type": "string"
                                    },
                                    "weight": {
                                        "type": [
                                            "string",
                                            "integer"
                                        ]
                                    },
                                    "style": {
                                        "type": "string"
                                    },
                                    "unicode_range": {
                                        "type": "string"
                                    }
                                },
                                "additionalProperties": false
                            },
                            "description": "Font files to sideload."
                        },
                        "collection": {
                            "type": "string",
                            "description": "Or a Font Library collection slug (with collection_family)."
                        },
                        "collection_family": {
                            "type": "string"
                        },
                        "activate": {
                            "type": "boolean",
                            "default": true,
                            "description": "Add the family to settings.typography.fontFamilies."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op",
                        "slug"
                    ],
                    "properties": {
                        "op": {
                            "const": "font.uninstall"
                        },
                        "slug": {
                            "type": "string"
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op",
                        "css"
                    ],
                    "properties": {
                        "op": {
                            "const": "css.set"
                        },
                        "css": {
                            "type": "string",
                            "description": "Custom CSS ('' removes); needs edit_css; warns gb_custom_css. Last resort."
                        },
                        "block": {
                            "type": "string",
                            "description": "Block type for styles.blocks.<block>.css; none: the whole site."
                        }
                    },
                    "additionalProperties": false
                },
                {
                    "type": "object",
                    "required": [
                        "op",
                        "path",
                        "value"
                    ],
                    "properties": {
                        "op": {
                            "const": "settings.set"
                        },
                        "path": {
                            "type": "string",
                            "description": "Dotted theme.json path starting settings. or styles."
                        },
                        "value": {
                            "description": "Any JSON value; null deletes."
                        }
                    },
                    "additionalProperties": false
                }
            ]
        }
    },
    "ability_scopes": {
        "wordpress": "7.1.5",
        "default": "admin",
        "abilities": {
            "core/get-site-info": {
                "scope": "read",
                "bypasses_draft": false
            },
            "core/get-user-info": {
                "scope": "read",
                "bypasses_draft": false
            },
            "core/get-environment-info": {
                "scope": "read",
                "bypasses_draft": false
            },
            "wpos/undo-list": {
                "scope": "read",
                "bypasses_draft": false
            },
            "wpos/verify-render": {
                "scope": "read",
                "bypasses_draft": false
            },
            "wpos/undo-restore": {
                "scope": "write",
                "bypasses_draft": false
            },
            "wpos/seo-rollback": {
                "scope": "write",
                "bypasses_draft": true
            }
        }
    }
}
JSON;
}
