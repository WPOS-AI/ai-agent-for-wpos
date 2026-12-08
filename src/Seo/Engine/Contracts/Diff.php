<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * A per-field before/after diff computed at plan time (CONTRACT §3).
 */
final class Diff
{
    public const ADDED = 'added';
    public const MODIFIED = 'modified';
    public const REMOVED = 'removed';
    public const UNCHANGED = 'unchanged';

    public const RISK_LOW = 'low';
    public const RISK_MEDIUM = 'medium';
    public const RISK_HIGH = 'high';

    /**
     * @param SubjectUrn                                       $subject
     * @param FieldId                                          $fieldId
     * @param array{value: mixed, provenance: Provenance}|null $before null when no prior value
     * @param array{value: mixed}|null                         $after  null when removed/cleared
     * @param string                                           $changeType one of ADDED|MODIFIED|REMOVED|UNCHANGED
     * @param string                                           $risk       one of RISK_*
     */
    public function __construct(
        public readonly SubjectUrn $subject,
        public readonly FieldId $fieldId,
        public readonly ?array $before,
        public readonly ?array $after,
        public readonly string $changeType,
        public readonly string $risk = self::RISK_LOW,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'subject_urn' => $this->subject->toString(),
            'field_id' => $this->fieldId->value,
            'before' => $this->before === null ? null : [
                'value' => $this->normalize($this->before['value']),
                'provenance' => $this->before['provenance'] instanceof Provenance
                    ? $this->before['provenance']->toArray()
                    : $this->before['provenance'],
            ],
            'after' => $this->after === null ? null : ['value' => $this->normalize($this->after['value'])],
            'change_type' => $this->changeType,
            'risk' => $this->risk,
        ];
    }

    private function normalize(mixed $value): mixed
    {
        return $value instanceof RobotsDirective ? $value->toArray() : $value;
    }
}
