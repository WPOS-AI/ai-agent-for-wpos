<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control\Service;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;

/**
 * Backend for agentseo.approve / agentseo.reject (CONTRACT §4/§5; L4
 * time-bounded approvals). Supplied by the transaction/approval layer.
 *
 * Implementations move a pending plan/run through the approval gate, recording
 * the approver in provenance. Expired approvals raise APPROVAL_EXPIRED.
 */
interface ApprovalServiceInterface
{
    /**
     * Approve a pending plan, unblocking its apply.
     *
     * @return array<string, mixed>
     */
    public function approve(string $planId, ActorContext $ctx, ?string $reason): array;

    /**
     * Reject a pending plan; subsequent apply attempts raise APPROVAL_REJECTED.
     *
     * @return array<string, mixed>
     */
    public function reject(string $planId, ActorContext $ctx, ?string $reason): array;
}
