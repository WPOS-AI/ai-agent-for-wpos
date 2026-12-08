<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The fully-resolved, canonical SEO state for one subject — the projection
 * read by adapters, the renderer and verify (CONTRACT §3/§7).
 *
 * `fields` maps a FieldId wire string to its resolved value (PHP-native:
 * string, RobotsDirective, list<string>, …). A field absent from the map is
 * inheriting / unset. `valueHashes` carries the per-field hash used to build
 * the aggregate render `doc_hash`.
 */
final class CanonicalSeoState
{
    /**
     * @param SubjectUrn               $subject
     * @param array<string, mixed>     $fields      field_id => resolved value
     * @param array<string, string>    $valueHashes field_id => value_hash
     * @param int                      $streamVersion current head version for the subject
     * @param array<string, Provenance> $provenance field_id => provenance of the head fact
     */
    public function __construct(
        public readonly SubjectUrn $subject,
        public readonly array $fields = [],
        public readonly array $valueHashes = [],
        public readonly int $streamVersion = 0,
        public readonly array $provenance = [],
    ) {
    }

    public function has(FieldId $field): bool
    {
        return array_key_exists($field->value, $this->fields);
    }

    public function get(FieldId $field): mixed
    {
        return $this->fields[$field->value] ?? null;
    }

    public function hashOf(FieldId $field): ?string
    {
        return $this->valueHashes[$field->value] ?? null;
    }

    public function provenanceOf(FieldId $field): ?Provenance
    {
        return $this->provenance[$field->value] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $fields = [];
        foreach ($this->fields as $key => $value) {
            $fields[$key] = $value instanceof RobotsDirective ? $value->toArray() : $value;
        }

        return [
            'subject_urn' => $this->subject->toString(),
            'stream_version' => $this->streamVersion,
            'fields' => $fields,
            'value_hashes' => $this->valueHashes,
        ];
    }
}
