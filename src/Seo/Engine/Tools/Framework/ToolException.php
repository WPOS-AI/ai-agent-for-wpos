<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

use WposSeo\Contracts\AgentError;
use WposSeo\Contracts\ErrorCode;
use RuntimeException;

/**
 * An internal control-flow exception carrying a canonical ErrorCode. Tools throw
 * it inside fetch(); {@see AbstractReadTool::handle()} catches it and converts
 * it to an AgentError envelope — so it NEVER crosses the public tool boundary.
 */
final class ToolException extends RuntimeException
{
    /**
     * @param array<string, mixed>|null $details
     */
    public function __construct(
        private readonly ErrorCode $errorCode,
        string $message,
        private readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }

    public function toAgentError(): AgentError
    {
        return AgentError::fromCode($this->errorCode, $this->getMessage(), $this->details);
    }
}
