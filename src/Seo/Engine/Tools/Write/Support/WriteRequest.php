<?php

declare(strict_types=1);

namespace WposSeo\Tools\Write\Support;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ChangeSet;
use WposSeo\Contracts\PlanOpts;
use WposSeo\Contracts\Selector;

/**
 * The triple a write tool hands to {@see AbstractWriteTool} for the
 * plan → apply → verify ladder: a frozen-at-plan Selector, the ChangeSet of
 * field edits, and the PlanOpts (mode, event_ulid, expected_versions, …).
 */
final class WriteRequest
{
    public function __construct(
        public readonly Selector $selector,
        public readonly ChangeSet $changeSet,
        public readonly PlanOpts $opts,
    ) {
    }
}
