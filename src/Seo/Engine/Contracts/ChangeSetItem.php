<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * One field-level edit within a ChangeSet (CONTRACT §3).
 */
final class ChangeSetItem
{
    public function __construct(
        public readonly FieldId $fieldId,
        public readonly FieldIntent $intent,
        public readonly ?string $reason = null,
    ) {
    }

    /**
     * @return array{field_id: string, intent: array{op: string, value?: mixed}, reason?: string}
     */
    public function toArray(): array
    {
        $out = [
            'field_id' => $this->fieldId->value,
            'intent' => $this->intent->toArray(),
        ];
        if ($this->reason !== null) {
            $out['reason'] = $this->reason;
        }

        return $out;
    }
}
