<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

/**
 * Read side of the human-in-the-loop approval gate, consulted by
 * {@see TransactionEngine::apply()} when a plan is flagged `requiresApproval`.
 *
 * The engine never decides approval policy — it only asks "has this exact plan_id
 * been approved?". The write side (approve/reject) lives in the M4 control tools
 * backed by an option/queue store; this interface lets that store's decision be
 * honored at apply time. Plan-expiry is enforced separately (and earlier) by the
 * engine, so a stale approval cannot apply: the plan_id embeds the expiry.
 */
interface ApprovalReader
{
    /** True iff plan_id has a recorded `approved` decision. */
    public function isApproved(string $planId): bool;
}
