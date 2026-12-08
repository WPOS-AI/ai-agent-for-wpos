<?php

declare(strict_types=1);

namespace WposSeo\Journal;

defined('ABSPATH') || exit;

use WposSeo\Contracts\CanonicalSeoState;
use WposSeo\Contracts\Fact;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\FieldIntent;
use WposSeo\Contracts\Provenance;
use WposSeo\Contracts\Schema;
use WposSeo\Contracts\StateProjectorInterface;
use WposSeo\Contracts\SubjectUrn;

/**
 * `$wpdb`-backed `wpos_seo_state` projection (CONTRACT §2/§6; satisfies
 * StateProjectorContractTest).
 *
 * project() reads the materialized head value per field. applyFact() folds a
 * single fact into the projection:
 *   set     → upsert the field row with the new value/hash/provenance
 *   clear   → delete the field row (revert to incumbent default)
 *   inherit → delete the field row (leave to incumbent)
 *
 * stream_version on each row tracks the head fact applied. The projection is
 * monotonic: a stale fact (lower stream_version than the row's) never regresses
 * a newer value, so a full replay in append order reconstructs the same state.
 */
final class StateProjector implements StateProjectorInterface
{
    private readonly string $table;

    public function __construct(private readonly object $wpdb)
    {
        $this->table = $wpdb->prefix . Schema::TABLE_STATE;
    }

    public function project(SubjectUrn $subject): CanonicalSeoState
    {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE subject_urn = %s",
            $subject->toString(),
        );

        /** @var list<array<string, mixed>>|null $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $rows = $this->wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            // @codeCoverageIgnoreStart
            // DB-error guard: get_results returns non-array only on a query error.
            $rows = [];
            // @codeCoverageIgnoreEnd
        }

        $fields = [];
        $hashes = [];
        $provenance = [];
        $streamVersion = 0;

        foreach ($rows as $row) {
            $field = FieldId::tryFromWire((string) $row['field_id']);
            if ($field === null) {
                continue;
            }
            // The subject's head version advances with every fact applied,
            // including clear/inherit tombstones — so the projection never
            // regresses the reported head after a field is cleared.
            $streamVersion = max($streamVersion, (int) $row['stream_version']);

            // Clear/inherit tombstones carry the head version but no value: the
            // field is absent from the projection (reverts to incumbent default).
            if (((string) ($row['intent'] ?? FieldIntent::OP_SET)) !== FieldIntent::OP_SET) {
                continue;
            }

            $key = $field->value;
            $fields[$key] = ValueCodec::decode(
                $row['value_json'] !== null ? (string) $row['value_json'] : null,
                $field,
            );
            $hashes[$key] = (string) $row['value_hash'];
            $provenance[$key] = $this->provenanceFromRow($row);
        }

        return new CanonicalSeoState(
            subject: $subject,
            fields: $fields,
            valueHashes: $hashes,
            streamVersion: $streamVersion,
            provenance: $provenance,
        );
    }

    public function applyFact(Fact $fact): void
    {
        $urn = $fact->subject->toString();
        $field = $fact->fieldId->value;

        // Monotonic guard: never let an out-of-order (older) fact regress a row
        // already advanced past this stream_version.
        $currentVersion = $this->fieldVersion($urn, $field);
        if ($currentVersion !== null && $currentVersion >= $fact->streamVersion) {
            return;
        }

        // set upserts the value; clear/inherit upsert a value-less tombstone that
        // hides the field from the projection while still advancing the subject's
        // head version (so a clear never regresses the reported stream_version).
        $this->upsert($fact);
    }

    private function upsert(Fact $fact): void
    {
        $data = [
            'subject_urn' => $fact->subject->toString(),
            'field_id' => $fact->fieldId->value,
            'intent' => $fact->intent,
            'value_json' => $fact->valueJson,
            'value_hash' => $fact->valueHash,
            'set_by_kind' => $this->setByKind($fact->provenance),
            'confidence' => $fact->provenance->confidence,
            'head_fact_id' => $fact->factId ?? 0,
            'stream_version' => $fact->streamVersion,
            'updated_at' => $fact->createdAt ?? $this->now(),
        ];

        $formats = [
            'subject_urn' => '%s',
            'field_id' => '%s',
            'intent' => '%s',
            'value_json' => '%s',
            'value_hash' => '%s',
            'set_by_kind' => '%s',
            'confidence' => '%d',
            'head_fact_id' => '%d',
            'stream_version' => '%d',
            'updated_at' => '%s',
        ];

        // PRIMARY KEY (subject_urn, field_id): replace existing head if present.
        $exists = $this->fieldVersion($fact->subject->toString(), $fact->fieldId->value) !== null;
        if ($exists) {
            $where = [
                'subject_urn' => $fact->subject->toString(),
                'field_id' => $fact->fieldId->value,
            ];
            unset($data['subject_urn'], $data['field_id']);
            $updateFormats = $formats;
            unset($updateFormats['subject_urn'], $updateFormats['field_id']);

            $this->wpdb->update(
                $this->table,
                $data,
                $where,
                array_values($updateFormats),
                ['%s', '%s'],
            );

            return;
        }

        $this->wpdb->insert($this->table, $data, array_values($formats));
    }

    /**
     * Head stream_version already projected for a field, or null if no row.
     */
    private function fieldVersion(string $urn, string $field): ?int
    {
        $sql = $this->wpdb->prepare(
            "SELECT stream_version FROM {$this->table} WHERE subject_urn = %s AND field_id = %s LIMIT 1",
            $urn,
            $field,
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $value = $this->wpdb->get_var($sql);

        return $value === null ? null : (int) $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function provenanceFromRow(array $row): Provenance
    {
        $kind = (string) ($row['set_by_kind'] ?? Provenance::KIND_SYSTEM);
        $confidence = $row['confidence'] !== null ? (int) $row['confidence'] : 100;

        return new Provenance(
            actorKind: in_array($kind, Provenance::ACTOR_KINDS, true) ? $kind : Provenance::KIND_SYSTEM,
            actorId: '',
            confidence: $confidence,
        );
    }

    /**
     * `wpos_seo_state.set_by_kind` is constrained to human|agent|system|import — map
     * the fact's actor_kind through, defaulting to system for any other value.
     */
    private function setByKind(Provenance $provenance): string
    {
        return in_array($provenance->actorKind, Provenance::ACTOR_KINDS, true)
            ? $provenance->actorKind
            : Provenance::KIND_SYSTEM;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
