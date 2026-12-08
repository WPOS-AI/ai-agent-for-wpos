<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * An ordered set of field edits applied to a subject (CONTRACT §3).
 *
 * Invariant: no duplicate field_id within a single ChangeSet (per subject).
 */
final class ChangeSet
{
    /** @var list<ChangeSetItem> */
    public readonly array $items;

    /**
     * @param list<ChangeSetItem> $items
     *
     * @throws InvalidArgumentException when a field_id appears twice; callers
     *         translate this into a VALIDATION_ERROR.
     */
    public function __construct(array $items)
    {
        $seen = [];
        foreach ($items as $item) {
            $key = $item->fieldId->value;
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Duplicate field_id "' . $key . '" in ChangeSet.');
            }
            $seen[$key] = true;
        }
        $this->items = array_values($items);
    }

    public function isEmpty(): bool
    {
        return $this->items === [];
    }

    public function fieldIds(): array
    {
        return array_map(static fn (ChangeSetItem $i): FieldId => $i->fieldId, $this->items);
    }

    /**
     * @return array{items: list<array{field_id: string, intent: array, reason?: string}>}
     */
    public function toArray(): array
    {
        return ['items' => array_map(static fn (ChangeSetItem $i): array => $i->toArray(), $this->items)];
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
