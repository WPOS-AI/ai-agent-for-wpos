<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Thrown when a plan is presented after its expiry. Maps to PLAN_EXPIRED.
 */
final class PlanExpiredException extends WposSeoException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::PLAN_EXPIRED;
    }
}
