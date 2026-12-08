<?php

declare(strict_types=1);

namespace WposSeo\Contracts;

defined('ABSPATH') || exit;

use RuntimeException;

/**
 * Base kernel exception. Lets repositories/engines signal canonical failure
 * conditions without coupling to a transport. Each subclass carries the
 * ErrorCode it maps to so the envelope assembler translates it uniformly into
 * an AgentError.
 */
abstract class WposSeoException extends RuntimeException
{
    abstract public function errorCode(): ErrorCode;

    public function toAgentError(): AgentError
    {
        return AgentError::fromCode($this->errorCode(), $this->getMessage(), $this->details());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function details(): ?array
    {
        return null;
    }
}
