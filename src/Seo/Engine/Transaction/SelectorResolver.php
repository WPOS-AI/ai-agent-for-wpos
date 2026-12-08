<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use WposSeo\Contracts\Selector;
use WposSeo\Contracts\SubjectUrn;

/**
 * Resolves a Selector to an explicit, frozen list of SubjectUrns at PLAN time
 * (CONTRACT §6 — "freeze the Selector to an explicit urn list"). A `query` or
 * `all` selector is evaluated exactly once here; the resulting urn list is
 * baked into the Plan and APPLY never re-evaluates a Selector.
 *
 * The query/all evaluation needs a WordPress query backend (WP_Query, term
 * queries, …) which is not part of the frozen kernel, so the engine delegates
 * to a SelectorResolver. M3/M4 (or integration) inject a real implementation;
 * the engine ships UrnListSelectorResolver for the urn_list case so it is
 * useful standalone and unit-testable without WordPress.
 */
interface SelectorResolver
{
    /**
     * @return list<SubjectUrn> the frozen subject urns (deduplicated, order-stable)
     */
    public function resolve(Selector $selector): array;
}

/**
 * Default resolver: handles `subject_urn_list` directly and treats `query` /
 * `all` as out of scope (returns an empty list). Replace with a
 * WordPress-backed resolver to support query/all selection.
 */
final class UrnListSelectorResolver implements SelectorResolver
{
    public function resolve(Selector $selector): array
    {
        if ($selector->type !== Selector::TYPE_URN_LIST) {
            // query/all require a WP-backed resolver; nothing to freeze here.
            return [];
        }

        // Deduplicate by canonical string while preserving first-seen order.
        $seen = [];
        $out = [];
        foreach ($selector->urns as $urn) {
            $key = $urn->toString();
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $urn;
        }

        return $out;
    }
}
