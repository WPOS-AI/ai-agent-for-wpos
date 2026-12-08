<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

/**
 * The default wall-clock implementation of {@see Clock}.
 */
final class SystemClock implements Clock
{
    public function nowMs(): int
    {
        return (int) (microtime(true) * 1000);
    }

    public function nowEpoch(): int
    {
        return time();
    }
}
