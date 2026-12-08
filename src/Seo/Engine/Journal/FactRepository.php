<?php

declare(strict_types=1);

namespace WposSeo\Journal;

defined('ABSPATH') || exit;

use WposSeo\Contracts\Fact;
use WposSeo\Contracts\FactRepositoryInterface;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\OccConflictException;
use WposSeo\Contracts\Provenance;
use WposSeo\Contracts\RunId;
use WposSeo\Contracts\Schema;
use WposSeo\Contracts\SubjectUrn;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * `$wpdb`-backed append-only fact journal `{$wpdb->prefix}wpos_seo_facts`
 * (CONTRACT §2/§6; BUILD Appendix; satisfies FactRepositoryContractTest).
 *
 * Enforces the two unique constraints of the table:
 *   uq_event           — a second append() with a known event_ulid is a NO-OP:
 *                        it returns the existing fact_id and does NOT advance the
 *                        stream (client idempotency).
 *   uq_stream_version  — (subject_urn, stream_version) collision by a DIFFERENT
 *                        event_ulid throws OccConflictException (structural OCC).
 *
 * The journal is append-only at this layer — no UPDATE/DELETE of committed rows.
 * Rollback is performed by appending compensating facts (the TransactionEngine's
 * concern); `superseded_by` is mutated only by the internal rollback subsystem
 * and is not exposed here.
 */
final class FactRepository implements FactRepositoryInterface
{
    private readonly string $table;

    /**
     * @param object $wpdb the WordPress `$wpdb` global (typed loosely so this
     *                     file lints without the WP runtime present).
     */
    public function __construct(private readonly object $wpdb)
    {
        $this->table = $wpdb->prefix . Schema::TABLE_FACTS;
    }

    public function append(Fact $fact): int
    {
        // uq_event idempotency: a known event_ulid is a no-op.
        $existing = $this->findByEventUlid($fact->eventUlid);
        if ($existing !== null && $existing->factId !== null) {
            return $existing->factId;
        }

        $createdAt = $fact->createdAt ?? $this->now();

        $data = [
            'event_ulid' => $fact->eventUlid,
            'subject_urn' => $fact->subject->toString(),
            'stream_version' => $fact->streamVersion,
            'field_id' => $fact->fieldId->value,
            'intent' => $fact->intent,
            'value_json' => $fact->valueJson,
            'prev_json' => $fact->prevJson,
            'value_hash' => $fact->valueHash,
            'approval_state' => $fact->approvalState,
            'provenance' => $this->encodeJson($fact->provenance->toArray()),
            'run_id' => $fact->runId,
            'plan_id' => $fact->planId,
            'schema_version' => $fact->schemaVersion,
            'superseded_by' => $fact->supersededBy,
            'created_at' => $createdAt,
        ];

        $formats = [
            '%s', // event_ulid
            '%s', // subject_urn
            '%d', // stream_version
            '%s', // field_id
            '%s', // intent
            '%s', // value_json
            '%s', // prev_json
            '%s', // value_hash
            '%s', // approval_state
            '%s', // provenance
            '%s', // run_id
            '%s', // plan_id
            '%d', // schema_version
            '%d', // superseded_by
            '%s', // created_at
        ];

        // Suppress WP's error printing for this INSERT so a duplicate-key
        // collision surfaces as a return value we can classify, not a notice.
        $priorSuppress = $this->wpdb->suppress_errors(true);
        $result = $this->wpdb->insert($this->table, $data, $formats);
        $this->wpdb->suppress_errors($priorSuppress);

        if ($result !== false && $result !== 0) {
            return (int) $this->wpdb->insert_id;
        }

        // INSERT failed. Classify the cause against the two unique keys.

        // A race could have landed the same event_ulid between our pre-check
        // and this INSERT — re-resolve idempotency first (uq_event no-op).
        $racedEvent = $this->findByEventUlid($fact->eventUlid);
        if ($racedEvent !== null && $racedEvent->factId !== null) {
            // @codeCoverageIgnoreStart
            // Concurrency race: a duplicate event_ulid landing between the
            // pre-check and this INSERT needs two real concurrent requests.
            return $racedEvent->factId;
            // @codeCoverageIgnoreEnd
        }

        // @codeCoverageIgnoreStart
        // (subject_urn, stream_version) already occupied → structural OCC. Only
        // reached on an INSERT failing the unique key, which the engine's
        // pre-insert version check prevents in a healthy DB.
        if ($this->factAt($fact->subject, $fact->streamVersion) !== null) {
            throw new OccConflictException(
                subjectUrn: $fact->subject->toString(),
                expectedVersion: $fact->streamVersion - 1,
                actualVersion: $this->head($fact->subject),
            );
        }

        // Unattributable write failure — surface as a generic runtime error so
        // upper layers map it to INTERNAL_ERROR rather than mislabeling it OCC.
        throw new \RuntimeException(
            'Fact insert failed: ' . ($this->wpdb->last_error !== '' ? $this->wpdb->last_error : 'unknown error'),
        );
        // @codeCoverageIgnoreEnd
    }

    public function head(SubjectUrn $subject): int
    {
        $sql = $this->wpdb->prepare(
            "SELECT MAX(stream_version) FROM {$this->table} WHERE subject_urn = %s",
            $subject->toString(),
        );

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $max = $this->wpdb->get_var($sql);

        return $max === null ? 0 : (int) $max;
    }

    public function byRun(RunId $run): array
    {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE run_id = %s ORDER BY fact_id ASC",
            $run->toString(),
        );

        /** @var list<array<string, mixed>>|null $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $rows = $this->wpdb->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            // @codeCoverageIgnoreStart
            // DB-error guard: non-array only on a query error (never in a healthy DB).
            return [];
            // @codeCoverageIgnoreEnd
        }

        return array_map([$this, 'hydrate'], $rows);
    }

    public function findByEventUlid(string $ulid): ?Fact
    {
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE event_ulid = %s LIMIT 1",
            $ulid,
        );

        /** @var array<string, mixed>|null $row */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $row = $this->wpdb->get_row($sql, ARRAY_A);
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row);
    }

    /**
     * The fact (if any) occupying a given stream_version for a subject.
     */
    private function factAt(SubjectUrn $subject, int $streamVersion): ?Fact
    {
        // @codeCoverageIgnoreStart
        // Only invoked from the unreachable INSERT-failed classification path
        // (the engine's pre-insert version check prevents that failure).
        $sql = $this->wpdb->prepare(
            "SELECT * FROM {$this->table} WHERE subject_urn = %s AND stream_version = %d LIMIT 1",
            $subject->toString(),
            $streamVersion,
        );

        /** @var array<string, mixed>|null $row */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql was built by $wpdb->prepare() just above.
        $row = $this->wpdb->get_row($sql, ARRAY_A);
        if (!is_array($row)) {
            return null;
        }

        return $this->hydrate($row);
        // @codeCoverageIgnoreEnd
    }

    /**
     * @param array<string, mixed> $row a `{prefix}wpos_seo_facts` row (ARRAY_A)
     */
    private function hydrate(array $row): Fact
    {
        $field = FieldId::tryFromWire((string) $row['field_id']) ?? FieldId::Title;
        $provenance = Provenance::fromArray($this->decodeJson((string) $row['provenance']));

        return new Fact(
            eventUlid: (string) $row['event_ulid'],
            subject: SubjectUrn::parse((string) $row['subject_urn']),
            streamVersion: (int) $row['stream_version'],
            fieldId: $field,
            intent: (string) $row['intent'],
            valueJson: $row['value_json'] !== null ? (string) $row['value_json'] : null,
            prevJson: $row['prev_json'] !== null ? (string) $row['prev_json'] : null,
            valueHash: (string) $row['value_hash'],
            approvalState: (string) $row['approval_state'],
            provenance: $provenance,
            runId: $row['run_id'] !== null ? (string) $row['run_id'] : null,
            planId: $row['plan_id'] !== null ? (string) $row['plan_id'] : null,
            schemaVersion: (int) $row['schema_version'],
            supersededBy: $row['superseded_by'] !== null ? (int) $row['superseded_by'] : null,
            createdAt: $row['created_at'] !== null ? (string) $row['created_at'] : null,
            factId: isset($row['fact_id']) ? (int) $row['fact_id'] : null,
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encodeJson(array $data): string
    {
        return (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $json): array
    {
        $decoded = json_decode($json, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
