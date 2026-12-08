<?php

declare(strict_types=1);

namespace WposSeo\Domain\Schema;

defined('ABSPATH') || exit;

use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\FieldId;

/**
 * Builds the JSON-LD graph for a subject from its canonical `schema_type` /
 * `schema_type_options` state plus the E-E-A-T fields WPOS SEO renders natively
 * (SPEC §2.5 / §3 schema.upsert; the incumbents paywall E-E-A-T so WPOS SEO
 * emits it itself).
 *
 * Output is DETERMINISTIC: the same canonical state always yields byte-equal
 * JSON, so the head renderer's render_hash is stable. Determinism is achieved by
 * (a) emitting `@context`/`@type` first, (b) preserving the author-supplied
 * property order for the options object, and (c) using JSON_UNESCAPED_SLASHES |
 * JSON_UNESCAPED_UNICODE with no pretty-printing.
 *
 * The builder is pure — it has no dependency on the journal or adapters; it
 * reads only the already-resolved CanonicalSeoState (or a raw type+options
 * pair), so it can be driven from both the render path and schema.upsert's plan
 * preview.
 */
final class JsonLdBuilder
{
    public const CONTEXT = 'https://schema.org';

    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /**
     * Build the JSON-LD graph node array for a raw schema_type + options pair.
     *
     * @param array<string, mixed> $options schema_type_options
     *
     * @return array<string, mixed> the JSON-LD node (with @context, @type)
     */
    public function buildNode(string $schemaType, array $options): array
    {
        $node = [
            '@context' => self::CONTEXT,
            '@type' => $schemaType,
        ];

        foreach ($options as $key => $value) {
            // Skip nulls — a null option means "not present" in the output graph.
            if ($value === null) {
                continue;
            }
            $node[(string) $key] = $this->normalizeValue($value);
        }

        return $node;
    }

    /**
     * Build the full JSON-LD node graph for a subject from its canonical state.
     *
     * Emits at most two nodes: the primary schema_type node and, when E-E-A-T
     * fields are set, an author/freshness overlay merged into the primary node
     * (Person author + dateModified). Returns an empty list when the subject has
     * no schema_type set.
     *
     * @return list<array<string, mixed>>
     */
    public function buildGraph(CanonicalSeoState $state): array
    {
        $schemaType = $state->has(FieldId::SchemaType) ? $state->get(FieldId::SchemaType) : null;

        $options = [];
        if ($state->has(FieldId::SchemaTypeOptions)) {
            $raw = $state->get(FieldId::SchemaTypeOptions);
            if (is_array($raw)) {
                /** @var array<string, mixed> $raw */
                $options = $raw;
            }
        }

        if (!is_string($schemaType) || $schemaType === '') {
            // No primary schema type: nothing to emit (E-E-A-T alone has no host node).
            return [];
        }

        $node = $this->buildNode($schemaType, $options);
        $node = $this->applyEeat($node, $state);

        return [$node];
    }

    /**
     * Encode a JSON-LD graph (list of nodes) into a deterministic JSON-LD string
     * suitable for a <script type="application/ld+json"> block.
     *
     * A single node is emitted bare; multiple nodes are wrapped in an
     * `@graph`. Returns null when the graph is empty.
     *
     * @param list<array<string, mixed>> $graph
     */
    public function encodeGraph(array $graph): ?string
    {
        if ($graph === []) {
            return null;
        }

        if (count($graph) === 1) {
            return $this->encode($graph[0]);
        }

        return $this->encode([
            '@context' => self::CONTEXT,
            '@graph' => array_map(
                static function (array $node): array {
                    unset($node['@context']);

                    return $node;
                },
                $graph,
            ),
        ]);
    }

    /**
     * Convenience: build + encode the JSON-LD for a subject's canonical state.
     */
    public function renderJsonLd(CanonicalSeoState $state): ?string
    {
        return $this->encodeGraph($this->buildGraph($state));
    }

    /**
     * Merge native E-E-A-T fields (eeat_author, eeat_updated) into the primary
     * node when the incumbent could not (free-tier paywall). eeat_author may be
     * a URN/string or a structured author object; eeat_updated is an ISO-8601
     * dateModified signal. Author-supplied options take precedence.
     *
     * @param array<string, mixed> $node
     *
     * @return array<string, mixed>
     */
    private function applyEeat(array $node, CanonicalSeoState $state): array
    {
        if ($state->has(FieldId::EeatAuthor) && !array_key_exists('author', $node)) {
            $author = $state->get(FieldId::EeatAuthor);
            if (is_array($author)) {
                /** @var array<string, mixed> $author */
                $node['author'] = $this->normalizeValue($this->ensureType($author, 'Person'));
            } elseif (is_string($author) && $author !== '') {
                $node['author'] = ['@type' => 'Person', 'name' => $author];
            }
        }

        if ($state->has(FieldId::EeatUpdated) && !array_key_exists('dateModified', $node)) {
            $updated = $state->get(FieldId::EeatUpdated);
            if (is_string($updated) && $updated !== '') {
                $node['dateModified'] = $updated;
            }
        }

        return $node;
    }

    /**
     * Recursively normalize a value into JSON-LD-safe scalars/arrays. Nested
     * objects that carry a schema.org @type are preserved; nothing is reordered
     * (order is author-defined and load-bearing for determinism).
     */
    private function normalizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if ($v === null) {
                    continue;
                }
                $out[$k] = $this->normalizeValue($v);
            }

            return $out;
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $obj
     *
     * @return array<string, mixed>
     */
    private function ensureType(array $obj, string $type): array
    {
        if (!array_key_exists('@type', $obj)) {
            return ['@type' => $type, ...$obj];
        }

        return $obj;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encode(array $data): string
    {
        $json = json_encode($data, self::JSON_FLAGS);

        return $json === false ? '{}' : $json;
    }
}
