<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

/**
 * Thrown when a signed plan_id fails HMAC verification. Maps to PLAN_TAMPERED.
 */
final class PlanTamperedException extends WposSeoException
{
    public function errorCode(): ErrorCode
    {
        return ErrorCode::PLAN_TAMPERED;
    }
}
