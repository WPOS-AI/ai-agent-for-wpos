<?php

declare(strict_types=1);

namespace WposSeo\Tools\Write\Support;

defined('ABSPATH') || exit;

use WposSeo\Contracts\ToolRegistry;
use WposSeo\Contracts\ToolSpec;
use RuntimeException;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

/**
 * Resolves a frozen {@see ToolSpec} from the {@see ToolRegistry} by dot-form
 * label, so concrete tools never re-declare their capabilities/annotations —
 * the registry stays the single source of truth.
 */
final class SpecLocator
{
    public static function byLabel(string $label): ToolSpec
    {
        $spec = ToolRegistry::byLabel()[$label] ?? null;
        if ($spec === null) {
            throw new RuntimeException('Unknown tool label "' . $label . '" — not in ToolRegistry.');
        }

        return $spec;
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
