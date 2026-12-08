<?php
/**
 * Plugin Health Check
 *
 * Detects file permission issues and other configuration problems
 *
 * @package WPOS
 */

namespace WPOS\Core;

defined('ABSPATH') || exit;

/**
 * Performs health checks on plugin installation
 */
class HealthCheck {

    /**
     * Critical files that must be readable
     */
    private const CRITICAL_FILES = [
        'src/Core/Plugin.php',
        'src/Core/Container.php',
        'src/Template/TemplateRenderer.php',
        'src/Template/RenderAttributeManager.php',
        'src/Template/TwigEngine.php',
        'src/Widget/WidgetRegistry.php',
        'src/Widget/WidgetFactory.php',
        'src/Database/WidgetRepository.php',
        'src/Rest/WidgetEndpoints.php',
        'src/Rest/WpEndpoints.php',
        'src/Rest/ReferenceEndpoints.php',
    ];

    /**
     * Run all health checks
     *
     * @return array Array of issues found (empty if all OK)
     */
    public static function run(): array {
        $issues = [];

        // Check file permissions
        $permissionIssues = self::checkFilePermissions();
        if (!empty($permissionIssues)) {
            $issues = array_merge($issues, $permissionIssues);
        }

        // Check directory permissions
        $dirIssues = self::checkDirectoryPermissions();
        if (!empty($dirIssues)) {
            $issues = array_merge($issues, $dirIssues);
        }

        // Check Composer autoloader
        if (!file_exists(WPOS_PATH . 'vendor/autoload.php')) {
            $issues[] = [
                'type' => 'missing_file',
                'severity' => 'error',
                'message' => 'Composer vendor directory is missing. Run "composer install" in the plugin directory.',
                'file' => 'vendor/autoload.php',
            ];
        }

        return $issues;
    }

    /**
     * Check if critical files are readable
     *
     * @return array Array of permission issues
     */
    private static function checkFilePermissions(): array {
        $issues = [];

        // The main file is wpcursor-ewb.php in the direct build and
        // ai-agent-for-wpos.php in the free build, so take its name from WPOS_FILE.
        $files = array_merge([basename(WPOS_FILE)], self::CRITICAL_FILES);
        foreach ($files as $file) {
            $fullPath = WPOS_PATH . $file;

            if (!file_exists($fullPath)) {
                $issues[] = [
                    'type' => 'missing_file',
                    'severity' => 'error',
                    'message' => sprintf('Critical file is missing: %s', $file),
                    'file' => $file,
                ];
                continue;
            }

            if (!is_readable($fullPath)) {
                $perms = substr(sprintf('%o', fileperms($fullPath)), -4);
                $issues[] = [
                    'type' => 'permission_denied',
                    'severity' => 'critical',
                    'message' => sprintf(
                        'Cannot read critical file: %s (permissions: %s). Expected: 0644 or higher.',
                        $file,
                        $perms
                    ),
                    'file' => $file,
                    'permissions' => $perms,
                    'fix' => sprintf('chmod 644 %s', $fullPath),
                ];
            }
        }

        return $issues;
    }

    /**
     * Check if critical directories are accessible
     *
     * @return array Array of permission issues
     */
    private static function checkDirectoryPermissions(): array {
        $issues = [];
        $criticalDirs = ['src', 'src/Core', 'src/Template', 'src/Widget', 'src/Database', 'src/Rest'];

        foreach ($criticalDirs as $dir) {
            $fullPath = WPOS_PATH . $dir;

            if (!file_exists($fullPath)) {
                $issues[] = [
                    'type' => 'missing_directory',
                    'severity' => 'error',
                    'message' => sprintf('Critical directory is missing: %s', $dir),
                    'directory' => $dir,
                ];
                continue;
            }

            if (!is_readable($fullPath)) {
                $perms = substr(sprintf('%o', fileperms($fullPath)), -4);
                $issues[] = [
                    'type' => 'permission_denied',
                    'severity' => 'critical',
                    'message' => sprintf(
                        'Cannot access critical directory: %s (permissions: %s). Expected: 0755 or higher.',
                        $dir,
                        $perms
                    ),
                    'directory' => $dir,
                    'permissions' => $perms,
                    'fix' => sprintf('chmod 755 %s', $fullPath),
                ];
            }
        }

        return $issues;
    }

    /**
     * Get a formatted error message for admin notices
     *
     * @param array $issues Array of issues from run()
     * @return string HTML-formatted error message
     */
    public static function formatAdminNotice(array $issues): string {
        if (empty($issues)) {
            return '';
        }

        $critical = array_filter($issues, fn($i) => $i['severity'] === 'critical');
        $errors = array_filter($issues, fn($i) => $i['severity'] === 'error');

        $html = '<div class="notice notice-error"><p><strong>WPOS Health Check Failed</strong></p>';

        if (!empty($critical)) {
            $html .= '<p style="color: #dc3232;"><strong>Critical Issues (plugin may not work):</strong></p><ul style="margin-left: 20px;">';
            foreach ($critical as $issue) {
                $html .= sprintf('<li>%s', esc_html($issue['message']));
                if (isset($issue['fix'])) {
                    $html .= sprintf('<br><code style="background: #f0f0f0; padding: 2px 6px;">%s</code>', esc_html($issue['fix']));
                }
                $html .= '</li>';
            }
            $html .= '</ul>';
        }

        if (!empty($errors)) {
            $html .= '<p><strong>Errors:</strong></p><ul style="margin-left: 20px;">';
            foreach ($errors as $issue) {
                $html .= sprintf('<li>%s</li>', esc_html($issue['message']));
            }
            $html .= '</ul>';
        }

        $html .= '<p><em>These issues typically occur when plugin files have incorrect ownership or permissions. ';
        $pluginDir = esc_html(untrailingslashit(WPOS_PATH));
        $html .= 'Run <code>chown -R www-data:www-data ' . $pluginDir . '</code> ';
        $html .= 'and <code>chmod -R 755 ' . $pluginDir . '</code> to fix.</em></p>';
        $html .= '</div>';

        return $html;
    }

    /**
     * Store health check results in transient
     *
     * @param array $issues Issues to store
     */
    public static function storeResults(array $issues): void {
        if (empty($issues)) {
            delete_transient('wpos_health_issues');
        } else {
            set_transient('wpos_health_issues', $issues, HOUR_IN_SECONDS);
        }
    }

    /**
     * Get stored health check results
     *
     * @return array|null Issues or null if none stored
     */
    public static function getStoredResults(): ?array {
        $issues = get_transient('wpos_health_issues');
        return $issues ?: null;
    }
}
