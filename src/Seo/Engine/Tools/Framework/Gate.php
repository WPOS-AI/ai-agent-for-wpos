<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Contracts\Capability;
use WposSeo\Contracts\GateInterface;

/**
 * The capability gate (CONTRACT §5/§8). Runs on every tool before any side
 * effect. Deny-by-default: an unknown/empty capability string returns false,
 * and a known capability is granted iff the ActorContext holds it.
 *
 * Satisfies GateContractTest.
 */
final class Gate implements GateInterface
{
    public function check(string $capability, ActorContext $ctx): bool
    {
        $cap = Capability::tryFromWire($capability);
        if ($cap === null) {
            return false;
        }

        return $ctx->has($cap);
    }
}
