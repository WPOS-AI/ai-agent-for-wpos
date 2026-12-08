<?php
/**
 * Error Handler for Widget Rendering
 *
 * Provides role-based error display:
 * - Elementor Editor: Full error details (for debugging)
 * - Admin on frontend: Error message without stack trace
 * - Visitor: HTML comment only
 *
 * All errors are logged to WordPress debug.log
 *
 * @package WPOS\Template
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

/**
 * Handle widget rendering errors with role-based visibility
 */
class ErrorHandler
{
    /**
     * Render an error based on user role and context
     *
     * @param string $message Error message
     * @param \Exception $e Exception object
     * @param string $widgetId Widget ID
     * @param array $context Additional context (widget_name, template_type, etc.)
     * @return string HTML error output
     */
    public function renderError(string $message, \Exception $e, string $widgetId, array $context = []): string
    {
        // Always log errors to WordPress debug.log
        $this->logError($message, $e, $widgetId, $context);

        // Determine error display level based on context
        if ($this->isElementorEditor()) {
            // Full error details in Elementor editor
            return $this->renderFullError($message, $e, $widgetId, $context);
        }

        if ($this->isAdminOrEditor()) {
            // Admin/Editor on frontend: error message without stack trace
            return $this->renderAdminError($message, $widgetId, $context);
        }

        // Visitor: HTML comment only
        return $this->renderVisitorError($widgetId);
    }

    /**
     * Log error to WordPress debug.log
     *
     * @param string $message Error message
     * @param \Exception $e Exception object
     * @param string $widgetId Widget ID
     * @param array $context Additional context
     */
    private function logError(string $message, \Exception $e, string $widgetId, array $context = []): void
    {
        $contextStr = '';
        if (!empty($context['widget_name'])) {
            $contextStr .= sprintf(' Widget: %s', $context['widget_name']);
        }
        if (!empty($context['template_type'])) {
            $contextStr .= sprintf(' Template: %s', $context['template_type']);
        }

        $logMessage = sprintf(
            "EWB Widget Error [%s]%s: %s - %s in %s:%d",
            $widgetId,
            $contextStr,
            $message,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine()
        );

        \error_log($logMessage);

        // Also log stack trace if WP_DEBUG is enabled
        if (defined('WP_DEBUG') && WP_DEBUG) {
            \error_log("Stack trace: " . $e->getTraceAsString());
        }
    }

    /**
     * Render full error with stack trace (Elementor editor only)
     *
     * @param string $message Error message
     * @param \Exception $e Exception object
     * @param string $widgetId Widget ID
     * @param array $context Additional context
     * @return string HTML error output
     */
    private function renderFullError(string $message, \Exception $e, string $widgetId, array $context = []): string
    {
        $stackTrace = $this->formatStackTrace($e);

        $contextHtml = '';
        if (!empty($context['widget_name'])) {
            $contextHtml .= sprintf('<div style="margin-bottom: 10px;"><strong>Widget:</strong> %s</div>', esc_html($context['widget_name']));
        }
        if (!empty($context['template_type'])) {
            $contextHtml .= sprintf('<div style="margin-bottom: 10px;"><strong>Template Type:</strong> %s</div>', esc_html($context['template_type']));
        }

        return sprintf(
            '<div id="%s" class="wpc-widget wpc-widget-error ewb-widget ewb-widget-error" style="padding: 20px; background: #fee; border: 1px solid #fcc; color: #c00; border-radius: 4px; font-family: monospace; margin: 10px 0;">
                <div style="font-weight: bold; font-size: 14px; margin-bottom: 10px;">⚠️ EWB Widget Error</div>
                %s
                <div style="margin-bottom: 10px;"><strong>Message:</strong> %s</div>
                <div style="margin-bottom: 10px;"><strong>Exception:</strong> %s</div>
                <div style="margin-bottom: 10px;"><strong>File:</strong> %s:%d</div>
                <details style="margin-top: 10px;">
                    <summary style="cursor: pointer; font-weight: bold;">Stack Trace</summary>
                    <pre style="margin: 10px 0; white-space: pre-wrap; background: #fff; padding: 10px; border: 1px solid #ccc; border-radius: 3px; font-size: 11px;">%s</pre>
                </details>
            </div>',
            esc_attr($widgetId),
            $contextHtml,
            esc_html($message),
            esc_html($e->getMessage()),
            esc_html($e->getFile()),
            $e->getLine(),
            esc_html($stackTrace)
        );
    }

    /**
     * Render error message without stack trace (admin/editor on frontend)
     *
     * @param string $message Error message
     * @param string $widgetId Widget ID
     * @param array $context Additional context
     * @return string HTML error output
     */
    private function renderAdminError(string $message, string $widgetId, array $context = []): string
    {
        $contextStr = '';
        if (!empty($context['template_type'])) {
            $contextStr = sprintf(' (%s)', $context['template_type']);
        }

        return sprintf(
            '<div id="%s" class="wpc-widget wpc-widget-error ewb-widget ewb-widget-error" style="padding: 15px; background: #fff3cd; border: 1px solid #ffc107; color: #856404; border-radius: 4px; font-family: -apple-system, BlinkMacSystemFont, \'Segoe UI\', Roboto, sans-serif; margin: 10px 0;">
                <div style="font-weight: 600; margin-bottom: 5px;">⚠️ Widget Error%s</div>
                <div style="font-size: 14px;">%s</div>
                <div style="font-size: 12px; margin-top: 10px; color: #856404; opacity: 0.8;">Check browser console and WordPress debug.log for details.</div>
            </div>',
            esc_attr($widgetId),
            esc_html($contextStr),
            esc_html($message)
        );
    }

    /**
     * Render minimal error for visitors (HTML comment only)
     *
     * @param string $widgetId Widget ID
     * @return string HTML comment
     */
    private function renderVisitorError(string $widgetId): string
    {
        return sprintf('<!-- EWB Widget Error: %s -->', esc_html($widgetId));
    }

    /**
     * Format exception stack trace for display
     *
     * @param \Exception $e Exception object
     * @return string Formatted stack trace
     */
    private function formatStackTrace(\Exception $e): string
    {
        $trace = $e->getTraceAsString();

        // Truncate very long stack traces
        if (strlen($trace) > 3000) {
            $trace = substr($trace, 0, 3000) . "\n\n... (truncated)";
        }

        return $trace;
    }

    /**
     * Check if in Elementor editor or preview mode
     *
     * @return bool
     */
    private function isElementorEditor(): bool
    {
        if (!class_exists('\Elementor\Plugin') || !\Elementor\Plugin::$instance) {
            return false;
        }

        $plugin = \Elementor\Plugin::$instance;

        // Check if we're in the editor frame (edit mode)
        if ($plugin->editor && $plugin->editor->is_edit_mode()) {
            return true;
        }

        // Check if we're in the preview iframe (preview mode)
        if ($plugin->preview && $plugin->preview->is_preview_mode()) {
            return true;
        }

        // Fallback: check for elementor-preview query parameter
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['elementor-preview']) || isset($_GET['elementor_preview'])) {
            return true;
        }

        return false;
    }

    /**
     * Check if current user is admin or editor
     *
     * @return bool
     */
    private function isAdminOrEditor(): bool
    {
        return current_user_can('edit_posts');
    }
}
