<?php

declare(strict_types=1);

namespace WposSeo\Bootstrap;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ActorContext;
use WposSeo\Tools\Control\Service\ApprovalServiceInterface;
use WposSeo\Transaction\ApprovalReader;

/**
 * Integration binding for the M4 {@see ApprovalServiceInterface} (approve /
 * reject). The kernel froze no approval store; this baseline records the
 * approval decision for a plan_id in a WordPress option, stamped with the
 * approver and a decision timestamp (CONTRACT L4 "time-bounded approvals,
 * approver recorded in provenance").
 *
 * The engine's apply() consults requires_approval at plan time; this service is
 * the human-in-the-loop record. A richer queue/notification backend can replace
 * this binding without touching the approve/reject tools.
 */
final class OptionApprovalService implements ApprovalServiceInterface, ApprovalReader
{
    private const OPTION = 'wpos_seo_plan_approvals';

    public function approve(string $planId, ActorContext $ctx, ?string $reason): array
    {
        return $this->record($planId, 'approved', $ctx, $reason);
    }

    public function reject(string $planId, ActorContext $ctx, ?string $reason): array
    {
        return $this->record($planId, 'rejected', $ctx, $reason);
    }

    /**
     * Read side ({@see ApprovalReader}) consulted by the engine at apply time:
     * true iff this exact plan_id has a recorded `approved` decision. Plan-expiry
     * is enforced separately by the engine, so a stale approval cannot apply.
     */
    public function isApproved(string $planId): bool
    {
        if (!function_exists('get_option')) {
            // @codeCoverageIgnoreStart
            return false;
            // @codeCoverageIgnoreEnd
        }
        /** @var array<string, array<string, mixed>> $all */
        $all = get_option(self::OPTION, []);

        return is_array($all)
            && isset($all[$planId]['decision'])
            && $all[$planId]['decision'] === 'approved';
    }

    /**
     * @return array<string, mixed>
     */
    private function record(string $planId, string $decision, ActorContext $ctx, ?string $reason): array
    {
        $entry = [
            'plan_id' => $planId,
            'decision' => $decision,
            'approver_id' => $ctx->actorId,
            'approver_kind' => $ctx->actorKind,
            'reason' => $reason,
            'decided_at' => gmdate('c'),
        ];

        if (function_exists('get_option') && function_exists('update_option')) {
            /** @var array<string, array<string, mixed>> $all */
            $all = get_option(self::OPTION, []);
            if (!is_array($all)) {
                $all = [];
            }
            $all[$planId] = $entry;
            update_option(self::OPTION, $all, false);
        }

        return $entry;
    }
}
