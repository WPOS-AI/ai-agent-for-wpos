<?php
/**
 * A widget write refused because the widget changed after the caller read it.
 *
 * @package WPOS
 */

namespace WPOS\Database;

defined('ABSPATH') || exit;

class WidgetConflictException extends \Exception {

    /** @var int|null The widget whose stored version moved. */
    public ?int $widgetId = null;

    public static function forWidget(int $widgetId, string $message): self {
        $e = new self($message);
        $e->widgetId = $widgetId;
        return $e;
    }
}
