<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

/**
 * Null-object {@see ApprovalReader}: nothing is ever pre-approved. This is the
 * engine's safe default when no approval store is wired — a `requiresApproval`
 * plan then always returns APPROVAL_REQUIRED (the pre-fix behavior), so omitting
 * the store can never silently auto-approve.
 */
final class DenyAllApprovals implements ApprovalReader
{
    public function isApproved(string $planId): bool
    {
        return false;
    }
}
