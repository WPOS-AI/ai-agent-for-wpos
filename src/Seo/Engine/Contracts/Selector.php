<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

use InvalidArgumentException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * Subject selection for plan/bulk operations (CONTRACT §3). Three variants:
 *
 *   subject_urn_list — explicit urns, ≤1000
 *   query            — filters evaluated and FROZEN to a urn list at plan time
 *   all              — site|network scope, requires wpos_seo_bulk
 *
 * A query/all Selector is resolved to an explicit urn list during PLAN and
 * frozen into the Plan; APPLY never re-evaluates a Selector.
 */
final class Selector
{
    public const TYPE_URN_LIST = 'subject_urn_list';
    public const TYPE_QUERY = 'query';
    public const TYPE_ALL = 'all';

    public const SCOPE_SITE = 'site';
    public const SCOPE_NETWORK = 'network';

    public const MAX_URN_LIST = 1000;

    /**
     * @param string                $type    one of the TYPE_* constants
     * @param list<SubjectUrn>      $urns    populated for TYPE_URN_LIST
     * @param array<string, mixed>  $filters populated for TYPE_QUERY
     * @param int|null              $limit   optional cap for TYPE_QUERY
     * @param string|null           $scope   site|network for TYPE_ALL
     */
    private function __construct(
        public readonly string $type,
        public readonly array $urns = [],
        public readonly array $filters = [],
        public readonly ?int $limit = null,
        public readonly ?string $scope = null,
    ) {
    }

    /**
     * @param list<SubjectUrn> $urns
     */
    public static function urnList(array $urns): self
    {
        if (count($urns) > self::MAX_URN_LIST) {
            throw new InvalidArgumentException('subject_urn_list exceeds ' . self::MAX_URN_LIST . ' urns.');
        }

        return new self(self::TYPE_URN_LIST, urns: array_values($urns));
    }

    /**
     * @param array<string, mixed> $filters
     */
    public static function query(array $filters, ?int $limit = null): self
    {
        return new self(self::TYPE_QUERY, filters: $filters, limit: $limit);
    }

    public static function all(string $scope): self
    {
        if (!in_array($scope, [self::SCOPE_SITE, self::SCOPE_NETWORK], true)) {
            throw new InvalidArgumentException('Selector "all" scope must be site|network.');
        }

        return new self(self::TYPE_ALL, scope: $scope);
    }

    public function requiresBulk(): bool
    {
        return $this->type === self::TYPE_ALL
            || ($this->type === self::TYPE_URN_LIST && count($this->urns) > 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return match ($this->type) {
            self::TYPE_URN_LIST => [
                'type' => $this->type,
                'urns' => array_map(static fn (SubjectUrn $u): string => $u->toString(), $this->urns),
            ],
            self::TYPE_QUERY => array_filter([
                'type' => $this->type,
                'filters' => $this->filters,
                'limit' => $this->limit,
            ], static fn ($v): bool => $v !== null),
            default => ['type' => $this->type, 'scope' => $this->scope],
        };
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
