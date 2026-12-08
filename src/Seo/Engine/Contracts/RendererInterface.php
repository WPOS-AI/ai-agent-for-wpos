<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Pure head renderer (CONTRACT §7; BUILD Appendix). render() is a pure
 * function of canonical state → RenderedHead; same input MUST yield byte-equal
 * output (deterministic hashing for render-parity verify).
 *
 * Contract (asserted by RendererContractTest):
 *  - Output HTML is sentinel-fenced (RenderedHead::BEGIN/END_SENTINEL).
 *  - render() is deterministic: rendering equal state twice yields equal
 *    render_hash.
 *  - render_hash changes when any source field value changes.
 */
interface RendererInterface
{
    public function render(CanonicalSeoState $state): RenderedHead;
}
