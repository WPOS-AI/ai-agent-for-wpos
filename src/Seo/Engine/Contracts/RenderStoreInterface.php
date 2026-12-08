<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Persists the frozen render head projection `wpos_seo_render` (CONTRACT §2).
 *
 * Behavioral contract (asserted by RenderStoreContractTest):
 *  - put() then get() round-trips a RenderedHead for a subject.
 *  - get() returns null for an unknown subject.
 *  - put() overwrites the prior head for the same subject (single head row;
 *    PRIMARY KEY (subject_urn)).
 */
interface RenderStoreInterface
{
    public function get(SubjectUrn $subject): ?RenderedHead;

    public function put(RenderedHead $head): void;

    /**
     * Drop the frozen head for a subject (e.g. on takeover handoff back to an
     * incumbent).
     */
    public function forget(SubjectUrn $subject): void;
}
