<?php
namespace WPOS\BuilderBridge\Divi;

defined('ABSPATH') || exit;

use WPOS\Widget\WidgetDefinition;

/**
 * Render bridge between Divi modules and WPOS's TemplateRenderer.
 *
 * Converts Divi props → WPOS settings, fetches data sources,
 * and delegates to TemplateRenderer for Twig-based rendering.
 */
class DiviModuleRenderer {

    /**
     * Render a WPOS widget inside a Divi module.
     *
     * @param string           $renderSlug Divi render slug (et_pb_wpc_*)
     * @param array            $diviProps  Divi module props (flat key→value)
     * @param WidgetDefinition $definition Widget definition
     * @param string|null      $content    Divi inner content (unused for WPOS widgets)
     * @return string Rendered HTML with inline <style> and <script>
     */
    public static function render(string $renderSlug, array $diviProps, WidgetDefinition $definition, ?string $content): string {
        // 1. Get EWB container services
        if (!class_exists('\\WPOS\\Core\\Plugin')) {
            return '<!-- WPOS plugin is not active -->';
        }

        try {
            $ewb = \WPOS\Core\Plugin::instance();
            $templateRenderer  = $ewb->get(\WPOS\Template\TemplateRenderer::class);
            $dataSourceRegistry = $ewb->get(\WPOS\DataSource\DataSourceRegistry::class);
        } catch (\Throwable $e) {
            return '<!-- WPOS services not available: ' . esc_html($e->getMessage()) . ' -->';
        }

        // 2. Convert Divi props → WPOS settings
        $settings = DiviControlMapper::diviPropsToSettings($diviProps, $definition);

        // 3. Fetch data source items
        $items = [];
        $dataSourceConfig = $definition->getDataSourceConfig();
        if (!empty($dataSourceConfig)) {
            $type = $dataSourceConfig['type'] ?? '';
            if (!empty($type)) {
                $source = $dataSourceRegistry->get($type);
                if ($source) {
                    $actualConfig = $dataSourceConfig['config'] ?? [];
                    $actualConfig = \WPOS\DataSource\ItemFieldAnalyzer::withTemplateFields($type, self::normalizeConfig($actualConfig), $definition);
                    $items = \WPOS\Diagnostics\ServerTiming::measure('ds', static fn() => $source->fetch($settings, $actualConfig));
                }
            }
        }

        // 4. Generate unique ID
        $widgetId = 'wpc-divi-' . wp_unique_id();

        // 5. Render via TemplateRenderer
        try {
            $output = $templateRenderer->render($definition, $settings, $items, $widgetId);
        } catch (\Throwable $e) {
            if (current_user_can('manage_options')) {
                return sprintf(
                    '<div style="padding:20px;background:#fef1f1;border:1px solid #dc3232;color:#a00;"><strong>WPOS Widget Error:</strong> %s</div>',
                    esc_html($e->getMessage())
                );
            }
            return '<!-- WPOS Widget Error -->';
        }

        // 6. Return HTML (includes inline <style> and <script> from TemplateRenderer)
        return $output;
    }

    /**
     * A stored data source config as an associative array, the same rules as
     * WidgetBase::normalizeDataSourceConfig(): a JSON string is decoded (a plain
     * `(array)` cast would give [0 => "..."]), `[{key, value}]` pairs are folded.
     *
     * @param mixed $config
     */
    private static function normalizeConfig($config): array {
        if (empty($config)) {
            return [];
        }
        if (is_string($config)) {
            $decoded = json_decode($config, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                return [];
            }
            $config = $decoded;
        }
        if (!is_array($config)) {
            return [];
        }
        if (isset($config[0]) && is_array($config[0]) && isset($config[0]['key'])) {
            $converted = [];
            foreach ($config as $pair) {
                if (is_array($pair) && isset($pair['key'])) {
                    $value = $pair['value'] ?? '';
                    if (is_string($value) && in_array($value, ['true', 'false'], true)) {
                        $value = $value === 'true';
                    }
                    $converted[$pair['key']] = $value;
                }
            }
            return $converted;
        }
        return $config;
    }
}
