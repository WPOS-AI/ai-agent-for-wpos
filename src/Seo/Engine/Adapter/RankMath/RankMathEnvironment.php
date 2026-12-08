<?php

declare(strict_types=1);

namespace WposSeo\Adapter\RankMath;

defined('ABSPATH') || exit;

/**
 * A seam over the Rank Math runtime detection + head-suppression hooks so the
 * adapter is unit-testable without WordPress or Rank Math loaded.
 *
 * Detection: Rank Math exposes its version via the `RANK_MATH_VERSION` constant
 * and bootstraps the `RankMath` class. isActive()/version() answer from those.
 *
 * Takeover: Rank Math emits its <head> through the `rank_math/head` action and
 * filters individual tags via `rank_math/frontend/{title,description,robots,
 * canonical,…}`. To suppress the incumbent head we remove the `rank_math/head`
 * action's output and short-circuit the frontend filters. suppressHead() wires
 * those removals; headSuppressed() reports whether it has run.
 */
interface RankMathEnvironment
{
    /** Whether Rank Math is loaded/active in this request. */
    public function isActive(): bool;

    /** Detected Rank Math version (e.g. "1.0.272"), or null when inactive. */
    public function version(): ?string;

    /**
     * Suppress Rank Math's head output (Takeover): unhook its `rank_math/head`
     * emitters and neutralise the `rank_math/frontend/*` tag filters.
     */
    public function suppressHead(): void;

    /** Whether suppressHead() has already executed. */
    public function headSuppressed(): bool;
}
