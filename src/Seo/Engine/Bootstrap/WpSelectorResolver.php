<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Contracts\Selector;
use WposSeo\Contracts\SubjectUrn;
use WposSeo\Transaction\SelectorResolver;
use WposSeo\Transaction\UrnListSelectorResolver;

/**
 * WordPress-backed {@see SelectorResolver} (seam 3d). Freezes a Selector to an
 * explicit urn list at PLAN time:
 *
 *  - subject_urn_list — delegated verbatim to {@see UrnListSelectorResolver}
 *    (dedupe + order-stable), no WP needed.
 *  - query            — evaluated once via WP_Query from the Selector filters
 *    (post_type, post_status, s, … plus the optional limit) and mapped to
 *    aseo:subject:post/{id} urns.
 *  - all              — site scope expands to a bounded WP_Query over public
 *    post types; network scope is not supported here (returns empty — multisite
 *    fan-out is v0.3 backlog).
 *
 * Outside a WP runtime (WP_Query absent) the query/all branches return an empty
 * frozen list, exactly like the kernel default, so the engine stays usable and
 * unit-testable.
 */
final class WpSelectorResolver implements SelectorResolver
{
    private const QUERY_HARD_CAP = 1000;

    public function __construct(
        private readonly UrnListSelectorResolver $urnList = new UrnListSelectorResolver(),
    ) {
    }

    public function resolve(Selector $selector): array
    {
        if ($selector->type === Selector::TYPE_URN_LIST) {
            return $this->urnList->resolve($selector);
        }

        if (!class_exists('WP_Query')) {
            // non-WP guard (WP_Query always present)
            return []; // @codeCoverageIgnore
        }

        return match ($selector->type) {
            Selector::TYPE_QUERY => $this->resolveQuery($selector->filters, $selector->limit),
            Selector::TYPE_ALL => $this->resolveAll($selector->scope),
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $filters
     *
     * @return list<SubjectUrn>
     */
    private function resolveQuery(array $filters, ?int $limit): array
    {
        $args = [
            'post_type' => $filters['post_type'] ?? 'any',
            'post_status' => $filters['post_status'] ?? 'publish',
            'fields' => 'ids',
            'posts_per_page' => $this->cap($limit),
            'no_found_rows' => true,
        ];
        if (isset($filters['s']) && is_string($filters['s'])) {
            $args['s'] = $filters['s'];
        }
        if (isset($filters['meta_key'], $filters['meta_value'])) {
            $args['meta_key'] = (string) $filters['meta_key'];
            $args['meta_value'] = (string) $filters['meta_value'];
        }

        return $this->idsToUrns($this->runQuery($args));
    }

    /**
     * @return list<SubjectUrn>
     */
    private function resolveAll(?string $scope): array
    {
        if ($scope === Selector::SCOPE_NETWORK) {
            // Multisite network fan-out is out of scope for v0.2.
            return [];
        }

        return $this->idsToUrns($this->runQuery([
            'post_type' => 'any',
            'post_status' => 'publish',
            'fields' => 'ids',
            'posts_per_page' => self::QUERY_HARD_CAP,
            'no_found_rows' => true,
        ]));
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return list<int>
     */
    private function runQuery(array $args): array
    {
        /** @var object{posts: array<int, mixed>} $query */
        $query = new \WP_Query($args);
        $ids = [];
        foreach ($query->posts as $id) {
            $ids[] = (int) $id;
        }

        return $ids;
    }

    /**
     * @param list<int> $ids
     *
     * @return list<SubjectUrn>
     */
    private function idsToUrns(array $ids): array
    {
        $seen = [];
        $out = [];
        foreach ($ids as $id) {
            if ($id <= 0 || isset($seen[$id])) {
                // defensive dedupe: WP_Query ids are unique+positive
                continue; // @codeCoverageIgnore
            }
            $seen[$id] = true;
            $out[] = SubjectUrn::forPost($id);
        }

        return $out;
    }

    private function cap(?int $limit): int
    {
        if ($limit === null || $limit <= 0) {
            return self::QUERY_HARD_CAP;
        }

        return min($limit, self::QUERY_HARD_CAP);
    }
}
