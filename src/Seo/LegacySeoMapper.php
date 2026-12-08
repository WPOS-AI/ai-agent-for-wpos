<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

/**
 * Bidirectional translator between the legacy SEO row shape (the columns of the
 * plugin SEO custom table, as returned by Database\SeoRepository and consumed
 * by the backend ewb-seo MCP tools + the React UI) and the WPOS SEO engine's
 * FieldId/ChangeSet wire shapes.
 *
 * This class is the backwards-compatibility contract. Its guarantee, locked by
 * the round-trip test, is: for every ENGINE-MANAGED field,
 *     toLegacyRow( engineFieldsFor( toChanges($row) ) )  ==  $row
 * and every field the engine does NOT manage (scores, entities, schema_graph,
 * og_image_id, timestamps) is carried as a "side field" straight from the legacy
 * store, untouched. No field is lost in either direction.
 *
 * Engine-managed  ↔  legacy column:
 *   title              meta_title
 *   description        meta_description
 *   canonical          canonical_url
 *   og_title           og_title
 *   og_description     og_description
 *   og_image           og_image
 *   twitter_title      twitter_title
 *   twitter_description twitter_description
 *   twitter_image      twitter_image
 *   schema_type        schema_type
 *   robots             robots_directives   (format-translated; see robins*)
 *
 * Side fields (NOT sent to the engine; read/written via the legacy store so
 * behavior is byte-identical): og_image_id, focus_entities, schema_graph,
 * seo_score, aeo_score, readability_score, last_analyzed, object_id,
 * object_type, created_at, updated_at.
 */
final class LegacySeoMapper
{
    /** legacy column => engine FieldId wire name (the engine-managed set). */
    private const FIELD_MAP = [
        'meta_title' => 'title',
        'meta_description' => 'description',
        'canonical_url' => 'canonical',
        'og_title' => 'og_title',
        'og_description' => 'og_description',
        'og_image' => 'og_image',
        'twitter_title' => 'twitter_title',
        'twitter_description' => 'twitter_description',
        'twitter_image' => 'twitter_image',
        'robots_directives' => 'robots',
    ];

    /**
     * Columns the engine does not model — passed through the legacy store verbatim.
     *
     * schema_type + schema_graph are BOTH deferred here (not engine-mapped): the
     * engine's typed SchemaNode model differs from ewb's free-form @graph, so
     * routing schema_type through the engine only yields a minimal "{@type}" JSON-LD
     * stub that loses ewb's rich graph. Until the Phase-2.5 schema translation
     * layer, JSON-LD stays fully on the ewb side (SeoEngineFrontend renders it via
     * SchemaGenerator), and these stay in the legacy table untouched.
     */
    public const SIDE_FIELDS = [
        'og_image_id', 'focus_entities', 'schema_type', 'schema_graph',
        'seo_score', 'aeo_score', 'readability_score', 'last_analyzed',
        'object_id', 'object_type', 'created_at', 'updated_at',
    ];

    /**
     * Legacy write payload (subset of columns) -> seo.update `changes.items`.
     * Only present engine-managed keys become items; '' / null clears the field
     * (matching legacy semantics where an empty value blanks the column).
     *
     * @param array<string, mixed> $data legacy column => value
     * @return array{items: list<array{field_id: string, intent: array{op: string, value?: mixed}}>}
     */
    public static function toChanges(array $data): array
    {
        $items = [];
        foreach (self::FIELD_MAP as $col => $fieldId) {
            if (!array_key_exists($col, $data)) {
                continue; // partial update: untouched columns stay untouched
            }
            $value = $data[$col];
            if ($value === null || $value === '') {
                $items[] = ['field_id' => $fieldId, 'intent' => ['op' => 'clear']];
                continue;
            }
            $items[] = [
                'field_id' => $fieldId,
                'intent' => ['op' => 'set', 'value' => self::toEngineValue($col, $value)],
            ];
        }

        return ['items' => $items];
    }

    /**
     * Engine seo.get `data.fields` (+ the legacy side fields) -> a legacy row
     * shaped exactly like Database\SeoRepository::getMetadata would return.
     *
     * @param array<string, mixed> $engineFields FieldId wire => value (data.fields)
     * @param array<string, mixed> $sideFields   legacy side columns read from the legacy store
     * @return array<string, mixed>
     */
    public static function toLegacyRow(array $engineFields, int $objectId, string $objectType, array $sideFields = []): array
    {
        $row = [];
        foreach (self::FIELD_MAP as $col => $fieldId) {
            $row[$col] = array_key_exists($fieldId, $engineFields)
                ? self::toLegacyValue($col, $engineFields[$fieldId])
                : null;
        }
        // Side fields verbatim (scores, entities, schema_graph, timestamps, …).
        foreach (self::SIDE_FIELDS as $col) {
            if (array_key_exists($col, $sideFields)) {
                $row[$col] = $sideFields[$col];
            }
        }
        $row['object_id'] = $objectId;
        $row['object_type'] = $objectType;

        return $row;
    }

    /** @return array<string, string> legacy column => engine field wire name */
    public static function fieldMap(): array
    {
        return self::FIELD_MAP;
    }

    /** The legacy columns the engine authoritatively manages (for splitting a write). */
    public static function engineColumns(): array
    {
        return array_keys(self::FIELD_MAP);
    }

    // --- per-field value translation (only robots is non-identity today) -----

    private static function toEngineValue(string $col, mixed $value): mixed
    {
        if ($col === 'robots_directives') {
            return self::robotsToEngine($value);
        }

        return $value;
    }

    private static function toLegacyValue(string $col, mixed $value): mixed
    {
        if ($col === 'robots_directives') {
            return self::robotsToLegacy($value);
        }

        return $value;
    }

    /**
     * Legacy robots_directives (comma-separated directive string, e.g.
     * "noindex,nofollow") -> engine robots (a normalized list of directive
     * tokens). Round-trip stable.
     *
     * @return list<string>
     */
    private static function robotsToEngine(mixed $value): array
    {
        // Legacy robots is a comma-separated token string ("noindex,nofollow").
        // The engine's RobotsDirective is an ASSOCIATIVE shape
        // ({index, follow, advanced, max_*}) — a bare token LIST does NOT
        // round-trip through RobotsDirective::fromArray (no index/follow keys →
        // empty directive → robots never renders). Translate tokens → assoc.
        if (is_array($value)) {
            // already-assoc engine value passes through untouched
            if (array_key_exists('index', $value) || array_key_exists('follow', $value) || array_key_exists('advanced', $value)) {
                return $value;
            }
            $tokens = array_map('strval', $value);
        } elseif (is_string($value) && $value !== '') {
            $tokens = explode(',', $value);
        } else {
            return [];
        }

        $tokens = array_values(array_filter(
            array_map(static fn ($t) => strtolower(trim((string) $t)), $tokens),
            static fn ($t) => $t !== ''
        ));
        if ($tokens === []) {
            return [];
        }

        $out = ['advanced' => []];
        foreach ($tokens as $t) {
            if ($t === 'index') {
                $out['index'] = true;
            } elseif ($t === 'noindex') {
                $out['index'] = false;
            } elseif ($t === 'follow') {
                $out['follow'] = true;
            } elseif ($t === 'nofollow') {
                $out['follow'] = false;
            } elseif (str_starts_with($t, 'max-snippet:')) {
                $out['max_snippet'] = (int) substr($t, 12);
            } elseif (str_starts_with($t, 'max-image-preview:')) {
                $out['max_image_preview'] = substr($t, 18);
            } elseif (str_starts_with($t, 'max-video-preview:')) {
                $out['max_video_preview'] = (int) substr($t, 18);
            } else {
                $out['advanced'][] = $t; // noarchive, nosnippet, notranslate, noimageindex, …
            }
        }
        $out['advanced'] = array_values(array_unique($out['advanced']));

        return $out;
    }

    /** Engine robots list -> legacy comma-separated string. */
    private static function robotsToLegacy(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (!is_array($value)) {
            return '';
        }

        // Engine assoc shape ({index, follow, advanced, max_*}) → legacy tokens,
        // in the same canonical order the renderer uses. Also tolerate a bare
        // token list for backward compatibility with rows written pre-fix.
        if (!array_key_exists('index', $value) && !array_key_exists('follow', $value)
            && !array_key_exists('advanced', $value) && array_is_list($value)) {
            return implode(',', array_map('strval', $value));
        }

        $tokens = [];
        if (($value['index'] ?? null) !== null) {
            $tokens[] = $value['index'] ? 'index' : 'noindex';
        }
        if (($value['follow'] ?? null) !== null) {
            $tokens[] = $value['follow'] ? 'follow' : 'nofollow';
        }
        foreach (($value['advanced'] ?? []) as $adv) {
            $tokens[] = (string) $adv;
        }
        if (isset($value['max_snippet'])) {
            $tokens[] = 'max-snippet:' . $value['max_snippet'];
        }
        if (isset($value['max_image_preview'])) {
            $tokens[] = 'max-image-preview:' . $value['max_image_preview'];
        }
        if (isset($value['max_video_preview'])) {
            $tokens[] = 'max-video-preview:' . $value['max_video_preview'];
        }

        return implode(',', $tokens);
    }
}
