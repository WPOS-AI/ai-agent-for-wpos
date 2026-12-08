<?php

declare(strict_types=1);

namespace WposSeo\Tools\Control\Support;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ErrorCode;
use RuntimeException;

/**
 * Internal control-flow exception used by tool bodies to surface a canonical
 * {@see ErrorCode} without constructing an envelope inline. Caught by
 * {@see AbstractTool::handle()} and translated into an AgentError envelope.
 *
 * This NEVER escapes the tool boundary — it is an M4-internal convenience only.
 */
final class ToolException extends RuntimeException
{
    /**
     * @param array<string, mixed>|null $details
     */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly ?array $details = null,
    ) {
        parent::__construct($message);
    }

    /**
     * @param array<string, mixed>|null $details
     */
    public static function of(ErrorCode $code, string $message, ?array $details = null): self
    {
        return new self($code, $message, $details);
    }
}
