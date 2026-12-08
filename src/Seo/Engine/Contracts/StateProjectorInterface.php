<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Materializes and reads the `wpos_seo_state` projection from the fact journal
 * (CONTRACT §2/§6; BUILD Appendix).
 *
 * Behavioral contract (asserted by StateProjectorContractTest):
 *  - project() returns the current CanonicalSeoState — the head value per field.
 *  - applyFact() advances the projection: after applying a set fact, project()
 *    reflects the new value and bumps stream_version; a clear/inherit fact
 *    removes/resets the field per intent.
 *  - The projection MUST be reconstructible by replaying facts in order.
 */
interface StateProjectorInterface
{
    public function project(SubjectUrn $subject): CanonicalSeoState;

    /**
     * Fold a single fact into the `wpos_seo_state` projection row(s).
     */
    public function applyFact(Fact $fact): void;
}
