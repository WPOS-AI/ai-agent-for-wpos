<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control\Support;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\ChangeSetItem;
use WposSeo\Contracts\ErrorCode;
use WposSeo\Contracts\FieldId;
use WposSeo\Contracts\FieldIntent;
use WposSeo\Contracts\PlanOpts;
use WposSeo\Contracts\ResultEnvelope;
use WposSeo\Contracts\RunId;
use WposSeo\Contracts\Selector;
use WposSeo\Contracts\SubjectUrn;
use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * Parses raw tool input arrays into validated kernel DTOs, translating every
 * malformed value into a canonical {@see ToolException} (CONTRACT §4 codes).
 *
 * Pure & stateless: no side effects, no engine access. Shared by write and
 * control tools so the wire→DTO mapping is identical everywhere.
 */
final class InputParser
{
    /**
     * @param array<string, mixed> $input
     */
    public function requireString(array $input, string $key): string
    {
        $value = $input[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw ToolException::of(
                ErrorCode::VALIDATION_ERROR,
                'Missing or invalid "' . $key . '".',
                ['field_errors' => [['field' => $key, 'message' => 'required non-empty string']]],
            );
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function subjectUrn(array $input, string $key = 'subject_urn'): SubjectUrn
    {
        $raw = $this->requireString($input, $key);
        try {
            return SubjectUrn::parse($raw);
        } catch (InvalidArgumentException $e) {
            throw ToolException::of(
                ErrorCode::SUBJECT_UNRESOLVABLE,
                $e->getMessage(),
                ['subject_urn' => $raw],
            );
        }
    }

    /**
     * Parse the `changes` / `change_set` wire object into a {@see ChangeSet}.
     *
     * @param array<string, mixed> $input
     */
    public function changeSet(array $input, string $key = 'changes'): ChangeSet
    {
        $raw = $input[$key] ?? null;
        if (!is_array($raw) || !isset($raw['items']) || !is_array($raw['items'])) {
            throw ToolException::of(
                ErrorCode::VALIDATION_ERROR,
                '"' . $key . '" must be an object with an items[] array.',
                ['field_errors' => [['field' => $key, 'message' => 'expected {items:[...]}']]],
            );
        }

        $items = [];
        foreach (array_values($raw['items']) as $i => $itemRaw) {
            $items[] = $this->changeSetItem(is_array($itemRaw) ? $itemRaw : [], (int) $i);
        }

        try {
            return new ChangeSet($items);
        } catch (InvalidArgumentException $e) {
            // Duplicate field_id within a subject.
            throw ToolException::of(ErrorCode::VALIDATION_ERROR, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $itemRaw
     */
    private function changeSetItem(array $itemRaw, int $index): ChangeSetItem
    {
        $fieldRaw = $itemRaw['field_id'] ?? null;
        if (!is_string($fieldRaw)) {
            throw ToolException::of(
                ErrorCode::FIELD_INVALID,
                'changes.items[' . $index . '].field_id must be a string.',
                ['index' => $index],
            );
        }
        $fieldId = FieldId::tryFromWire($fieldRaw);
        if ($fieldId === null) {
            throw ToolException::of(
                ErrorCode::FIELD_INVALID,
                'Unknown field_id "' . $fieldRaw . '".',
                ['field_id' => $fieldRaw, 'allowed' => FieldId::allWire()],
            );
        }

        $intentRaw = $itemRaw['intent'] ?? null;
        if (!is_array($intentRaw)) {
            throw ToolException::of(
                ErrorCode::INTENT_INVALID,
                'changes.items[' . $index . '].intent must be an object.',
                ['field_id' => $fieldRaw],
            );
        }
        try {
            $intent = FieldIntent::fromArray($intentRaw);
        } catch (InvalidArgumentException $e) {
            throw ToolException::of(
                ErrorCode::INTENT_INVALID,
                $e->getMessage(),
                ['field_id' => $fieldRaw],
            );
        }

        $reason = isset($itemRaw['reason']) && is_string($itemRaw['reason']) ? $itemRaw['reason'] : null;

        return new ChangeSetItem($fieldId, $intent, $reason);
    }

    /**
     * Build a single-subject Selector from a subject_urn input field.
     *
     * @param array<string, mixed> $input
     */
    public function singleSubjectSelector(array $input, string $key = 'subject_urn'): Selector
    {
        return Selector::urnList([$this->subjectUrn($input, $key)]);
    }

    /**
     * Parse the polymorphic `selector` wire object into a {@see Selector}.
     *
     * @param array<string, mixed> $input
     */
    public function selector(array $input, string $key = 'selector'): Selector
    {
        $raw = $input[$key] ?? null;
        if (!is_array($raw) || !isset($raw['type']) || !is_string($raw['type'])) {
            throw ToolException::of(
                ErrorCode::VALIDATION_ERROR,
                '"' . $key . '" must be an object with a "type".',
                ['field_errors' => [['field' => $key, 'message' => 'expected a Selector']]],
            );
        }

        try {
            return match ($raw['type']) {
                Selector::TYPE_URN_LIST => Selector::urnList($this->parseUrnList($raw)),
                Selector::TYPE_QUERY => Selector::query(
                    is_array($raw['filters'] ?? null) ? $raw['filters'] : [],
                    isset($raw['limit']) && is_int($raw['limit']) ? $raw['limit'] : null,
                ),
                Selector::TYPE_ALL => Selector::all(is_string($raw['scope'] ?? null) ? $raw['scope'] : ''),
                default => throw new InvalidArgumentException('Unknown selector type "' . $raw['type'] . '".'),
            };
        } catch (InvalidArgumentException $e) {
            throw ToolException::of(ErrorCode::VALIDATION_ERROR, $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $raw
     *
     * @return list<SubjectUrn>
     */
    private function parseUrnList(array $raw): array
    {
        $urns = $raw['urns'] ?? null;
        if (!is_array($urns)) {
            throw new InvalidArgumentException('selector.urns must be an array.');
        }
        $out = [];
        foreach (array_values($urns) as $u) {
            if (!is_string($u)) {
                throw new InvalidArgumentException('selector.urns entries must be strings.');
            }
            $out[] = SubjectUrn::parse($u);
        }

        return $out;
    }

    /**
     * Validate an optional event_ulid (idempotency key).
     *
     * @param array<string, mixed> $input
     */
    public function optionalEventUlid(array $input, string $key = 'event_ulid'): ?string
    {
        $raw = $input[$key] ?? null;
        if ($raw === null) {
            return null;
        }
        if (!is_string($raw) || !RunId::isValid($raw)) {
            throw ToolException::of(
                ErrorCode::VALIDATION_ERROR,
                '"' . $key . '" must be a 26-char Crockford ULID.',
                ['field_errors' => [['field' => $key, 'message' => 'invalid ULID']]],
            );
        }

        return strtoupper($raw);
    }

    /**
     * Parse the write `mode` (defaults to plan).
     *
     * @param array<string, mixed> $input
     */
    public function mode(array $input, string $default = ResultEnvelope::MODE_PLAN): string
    {
        $raw = $input['mode'] ?? $default;
        $allowed = [ResultEnvelope::MODE_PLAN, ResultEnvelope::MODE_APPLY, ResultEnvelope::MODE_APPLY_AND_VERIFY];
        if (!is_string($raw) || !in_array($raw, $allowed, true)) {
            throw ToolException::of(
                ErrorCode::VALIDATION_ERROR,
                '"mode" must be one of: ' . implode(', ', $allowed) . '.',
            );
        }

        return $raw;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function requireRunId(array $input, string $key = 'run_id'): RunId
    {
        $raw = $this->requireString($input, $key);
        try {
            return RunId::fromString($raw);
        } catch (InvalidArgumentException $e) {
            throw ToolException::of(ErrorCode::VALIDATION_ERROR, $e->getMessage(), ['field' => $key]);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    public function optionalReason(array $input, string $key = 'reason'): ?string
    {
        $raw = $input[$key] ?? null;

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    /**
     * Build {@see PlanOpts} for a single write, lifting expected_version /
     * require_approval / event_ulid off the raw input.
     *
     * @param array<string, mixed> $input
     */
    public function planOpts(
        array $input,
        \WposSeo\Contracts\ActorContext $ctx,
        Selector $selector,
        string $mode,
        ?string $eventUlid,
        int $maxSubjects = PlanOpts::DEFAULT_MAX_SUBJECTS,
    ): PlanOpts {
        $expected = [];
        if (isset($input['expected_version'])) {
            $ev = $input['expected_version'];
            if (!is_int($ev) || $ev < 0) {
                throw ToolException::of(ErrorCode::VALIDATION_ERROR, '"expected_version" must be a non-negative integer.');
            }
            if ($selector->type === Selector::TYPE_URN_LIST) {
                foreach ($selector->urns as $urn) {
                    $expected[$urn->toString()] = $ev;
                }
            }
        }

        $requireApproval = isset($input['require_approval']) && $input['require_approval'] === true;

        return new PlanOpts(
            actor: $ctx,
            mode: $mode,
            eventUlid: $eventUlid,
            expectedVersions: $expected,
            requireApproval: $requireApproval,
            maxSubjects: $maxSubjects,
        );
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
