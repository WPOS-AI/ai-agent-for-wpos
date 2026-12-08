<?php

declare(strict_types=1);

namespace WposSeo\Tools\Framework;

defined('ABSPATH') || exit;

/**
 * A monotonic millisecond clock used to populate `meta.duration_ms`. Injectable
 * so tests can assert deterministic timing.
 */
interface Clock
{
    /** Current time in milliseconds (monotonic-ish; wall clock is acceptable). */
    public function nowMs(): int;

    /** Current epoch seconds (for rate-limit windows). */
    public function nowEpoch(): int;
}
