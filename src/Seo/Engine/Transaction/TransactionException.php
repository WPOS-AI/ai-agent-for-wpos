<?php

declare(strict_types=1);

namespace WposSeo\Transaction;

defined('ABSPATH') || exit;

use WposSeo\Contracts\WposSeoException;
use WposSeo\Contracts\ErrorCode;
use Throwable;

/**
 * Engine-level failure carrying a canonical ErrorCode (CONTRACT §4) plus
 * structured details, so the controller/envelope layer translates it uniformly
 * via WposSeoException::toAgentError(). Used for cap-check (VALIDATION_ERROR),
 * lock-acquisition and rollback (ROLLBACK_FAILED) failures that are not already
 * modeled by a dedicated kernel exception (OccConflict / PlanTampered /
 * PlanExpired).
 */
final class TransactionException extends WposSeoException
{
    /**
     * @param array<string, mixed>|null $details
     */
    public function __construct(
        private readonly ErrorCode $errorCode,
        string $message,
        private readonly ?array $details = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    public function details(): ?array
    {
        return $this->details;
    }
}
