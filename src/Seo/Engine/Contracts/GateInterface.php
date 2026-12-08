<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * The capability gate (CONTRACT §5/§8; BUILD Appendix). Runs on every tool
 * before any side effect.
 *
 * Contract (asserted by GateContractTest):
 *  - check() returns true iff the ActorContext holds the named capability.
 *  - An unknown/empty capability string returns false (deny by default).
 */
interface GateInterface
{
    /**
     * @param string $capability a Capability backing value (e.g. 'wpos_seo_edit_seo')
     */
    public function check(string $capability, ActorContext $ctx): bool;
}
