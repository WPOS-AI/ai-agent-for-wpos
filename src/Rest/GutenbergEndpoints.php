<?php
/**
 * Gutenberg REST Endpoints
 *
 * Provides REST API endpoints for Gutenberg block operations.
 *
 * @package WPOS
 */

namespace WPOS\Rest;

defined('ABSPATH') || exit;

use WP_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;
use WPOS\Core\Plugin;
use WPOS\Database\WidgetRepository;
use WPOS\Template\TemplateRenderer;
use WPOS\DataSource\DataSourceRegistry;
use WPOS\Gutenberg\DatasourceAttributes;
use WPOS\Widget\WidgetDefinition;

/**
 * Gutenberg REST API endpoints
 */
class GutenbergEndpoints {

    /**
     * REST namespace
     */
    private const NAMESPACE = \WPOS\Core\LegacyProtocol::NS_EWB_V2;

    /**
     * Widget repository
     */
    private WidgetRepository $repository;

    /**
     * Template renderer
     */
    private TemplateRenderer $templateRenderer;

    /**
     * Data source registry
     */
    private DataSourceRegistry $dataSourceRegistry;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository         = Plugin::instance()->get(WidgetRepository::class);
        $this->templateRenderer   = Plugin::instance()->get(TemplateRenderer::class);
        $this->dataSourceRegistry = Plugin::instance()->get(DataSourceRegistry::class);
    }

    /**
     * Register REST routes
     * Note: This should be called during rest_api_init action.
     */
    public function register(): void {
        // Call registerRoutes directly since we're already inside rest_api_init
        $this->registerRoutes();
    }

    /**
     * Register REST API routes
     */
    public function registerRoutes(): void {
        // Render widget endpoint (for ServerSideRender)
        register_rest_route(self::NAMESPACE, '/gutenberg/render', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'renderWidget'],
            'permission_callback' => [$this, 'checkRenderPermission'],
            'args'                => [
                'widget_id'  => [
                    'required'          => false,
                    'type'              => 'integer',
                    'sanitize_callback' => 'absint',
                ],
                'widget_name' => [
                    'required'          => false,
                    'type'              => 'string',
                    'sanitize_callback' => 'sanitize_text_field',
                ],
                'attributes' => [
                    'required' => false,
                    'type'     => 'object',
                    'default'  => [],
                ],
            ],
        ]);

        // Get widget configuration (for editor)
        register_rest_route(self::NAMESPACE, '/gutenberg/widget/(?P<id>\d+)', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'getWidget'],
            'permission_callback' => [$this, 'checkEditorPermission'],
            'args'                => [
                'id' => [
                    'required'          => true,
                    'type'              => 'integer',
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);

        // List all widgets for block inserter
        register_rest_route(self::NAMESPACE, '/gutenberg/widgets', [
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => [$this, 'listWidgets'],
            'permission_callback' => [$this, 'checkEditorPermission'],
        ]);
    }

    /**
     * Check editor permission
     *
     * @return bool|WP_Error
     */
    public function checkEditorPermission() {
        if (!current_user_can('edit_posts')) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to access this endpoint.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        return true;
    }

    /**
     * Permission for POST /gutenberg/render.
     *
     * Rendering runs a widget's Twig template with request-supplied attribute
     * values, so edit_posts is not enough (a Contributor or Author could
     * otherwise render any widget with values of their choosing). The bar is
     * unfiltered_html, the same trust boundary the widget-code writes use
     * (decision D3): Editors and Administrators keep their block previews, while
     * roles WordPress itself kses-filters, and multisite site admins, do not.
     * Filterable for sites that want a different line.
     *
     * @return bool|WP_Error
     */
    public function checkRenderPermission() {
        $editor = $this->checkEditorPermission();
        if (is_wp_error($editor)) {
            return $editor;
        }

        /**
         * Capability required to server-render a widget through the REST route.
         *
         * @param string $capability Default unfiltered_html.
         */
        $capability = (string) apply_filters('wpos/gutenberg/render_capability', 'unfiltered_html');

        if (!current_user_can($capability)) {
            return new WP_Error(
                'rest_forbidden',
                __('You do not have permission to render widgets.', 'ai-agent-for-wpos'),
                ['status' => 403]
            );
        }

        return true;
    }

    /**
     * Render widget endpoint
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error
     */
    public function renderWidget(WP_REST_Request $request) {
        $widgetId   = $request->get_param('widget_id');
        $widgetName = $request->get_param('widget_name');
        $attributes = $request->get_param('attributes') ?? [];

        if (!is_array($attributes)) {
            return new WP_Error(
                'invalid_attributes',
                __('attributes must be an object.', 'ai-agent-for-wpos'),
                ['status' => 400]
            );
        }

        // Get widget data
        $widgetData = null;

        if ($widgetId) {
            $widgetData = $this->repository->getById($widgetId);
        } elseif ($widgetName) {
            $widgetData = $this->repository->findByName($widgetName);
        }

        if (!$widgetData) {
            return new WP_Error(
                'widget_not_found',
                __('Widget not found.', 'ai-agent-for-wpos'),
                ['status' => 404]
            );
        }

        $definition = $widgetData; // Already a WidgetDefinition object from repository

        // A deactivated widget is switched off everywhere, this route included
        // (GET /gutenberg/widgets already hides it from the inserter).
        if (!$definition->isActive()) {
            return new WP_Error(
                'widget_inactive',
                __('Widget is not active.', 'ai-agent-for-wpos'),
                ['status' => 404]
            );
        }

        // Only attributes the widget's block declares. Anything else used to flow
        // straight into the template and the data-source query.
        $unknown = $this->unknownAttributes($attributes, $definition);
        if ($unknown !== []) {
            return new WP_Error(
                'invalid_attributes',
                // Names are request input: sanitised and capped, never echoed raw.
                sprintf(
                    /* translators: %s: comma separated attribute names */
                    __('Unknown block attributes: %s', 'ai-agent-for-wpos'),
                    implode(', ', array_slice($unknown, 0, 10))
                ),
                ['status' => 400]
            );
        }

        // Fetch data source items if configured
        $items = [];
        if ($definition->hasDataSource()) {
            $items = $this->fetchDataSourceItems($definition->getDataSourceConfig(), $attributes, $definition);
        }

        // Generate unique block ID
        $blockId = 'ewb-preview-' . wp_unique_id();

        // Prepare settings
        $settings = $this->prepareSettings($attributes, $definition);

        try {
            // Render using template renderer
            // Note: TemplateRenderer signature is: render($definition, $settings, $items, $widgetId)
            $output = $this->templateRenderer->render(
                $definition,
                $settings,
                $items,
                $blockId
            );

            return new WP_REST_Response([
                'success' => true,
                'html'    => $output,
                'blockId' => $blockId,
                'itemCount' => count($items),
            ]);
        } catch (\Exception $e) {
            // The exception text can carry template source, paths or data-source
            // detail; it goes to the log, not to the caller.
            error_log('[wpos] gutenberg/render failed: ' . $e->getMessage());

            return new WP_Error(
                'render_error',
                __('The widget could not be rendered.', 'ai-agent-for-wpos'),
                ['status' => 500]
            );
        }
    }

    /**
     * Names in $attributes that the widget's block does not declare.
     *
     * Declared = the widget's control names (sections flattened), the internal
     * widget id, the datasource_* set when the data source allows dynamic
     * overrides, and the core block supports the block registers (className,
     * anchor, align).
     *
     * @param array            $attributes Request attributes
     * @param WidgetDefinition $definition Widget definition
     * @return string[] Sanitised, de-duplicated names of the undeclared attributes
     */
    private function unknownAttributes(array $attributes, WidgetDefinition $definition): array {
        $known = ['_ewbWidgetId', 'className', 'anchor', 'align'];
        $this->collectControlNames($definition->getControls(), $known);

        $dataSourceConfig = $definition->getDataSourceConfig();
        if (!empty($dataSourceConfig['allow_dynamic'])) {
            $known = array_merge($known, array_keys(DatasourceAttributes::schema()));
        }

        $unknown = [];
        foreach (array_keys($attributes) as $name) {
            if (!in_array((string) $name, $known, true)) {
                $unknown[] = substr((string) preg_replace('/[^A-Za-z0-9_\-]/', '', (string) $name), 0, 64);
            }
        }

        return array_values(array_unique($unknown));
    }

    /**
     * Flatten control names, descending into sections.
     *
     * @param array    $controls Control definitions
     * @param string[] &$names   Collected names
     */
    private function collectControlNames(array $controls, array &$names): void {
        foreach ($controls as $control) {
            if (($control['type'] ?? '') === 'section' && !empty($control['controls'])) {
                $this->collectControlNames($control['controls'], $names);
                continue;
            }
            if (!empty($control['name'])) {
                $names[] = (string) $control['name'];
            }
        }
    }

    /**
     * Get widget configuration
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response|WP_Error
     */
    public function getWidget(WP_REST_Request $request) {
        $widgetId   = $request->get_param('id');
        $widgetData = $this->repository->getById($widgetId);

        if (!$widgetData) {
            return new WP_Error(
                'widget_not_found',
                __('Widget not found.', 'ai-agent-for-wpos'),
                ['status' => 404]
            );
        }

        $definition   = $widgetData; // Already a WidgetDefinition object from repository
        $controlMapper = Plugin::instance()->get(\WPOS\Gutenberg\GutenbergControlMapper::class);

        return new WP_REST_Response([
            'id'         => $definition->getId(),
            'name'       => $definition->getName(),
            'title'      => $definition->getTitle(),
            'icon'       => $controlMapper->mapIcon($definition->getIcon()),
            'attributes' => $controlMapper->mapControlsToAttributes($definition->getControls()),
            'controls'   => $controlMapper->getControlsConfig($definition->getControls()),
        ]);
    }

    /**
     * List all widgets
     *
     * @param WP_REST_Request $request Request object
     * @return WP_REST_Response
     */
    public function listWidgets(WP_REST_Request $request) {
        $widgets       = $this->repository->getAll();
        $controlMapper = Plugin::instance()->get(\WPOS\Gutenberg\GutenbergControlMapper::class);
        $result        = [];

        foreach ($widgets as $definition) {
            // $widgets is already an array of WidgetDefinition objects
            if (!$definition->isActive()) {
                continue;
            }

            $result[] = [
                'id'    => $definition->getId(),
                'name'  => $definition->getName(),
                'title' => $definition->getTitle(),
                'icon'  => $controlMapper->mapIcon($definition->getIcon()),
            ];
        }

        return new WP_REST_Response($result);
    }

    /**
     * Prepare settings for template renderer
     *
     * @param array            $attributes Block attributes
     * @param WidgetDefinition $definition Widget definition
     * @return array Prepared settings
     */
    private function prepareSettings(array $attributes, WidgetDefinition $definition): array {
        $settings = [];

        // Process controls recursively to handle nested sections
        $this->processControlsForSettings($definition->getControls(), $attributes, $settings);

        return $settings;
    }

    /**
     * Process controls recursively to extract settings from attributes
     *
     * @param array $controls Control definitions
     * @param array $attributes Gutenberg block attributes
     * @param array &$settings Settings array (passed by reference)
     */
    private function processControlsForSettings(array $controls, array $attributes, array &$settings): void {
        foreach ($controls as $control) {
            $type = $control['type'] ?? '';

            // Process sections recursively
            if ($type === 'section' && !empty($control['controls'])) {
                $this->processControlsForSettings($control['controls'], $attributes, $settings);
                continue;
            }

            $name = $control['name'] ?? '';
            if (empty($name)) {
                continue;
            }

            // Get value from attributes or use default
            if (isset($attributes[$name])) {
                $settings[$name] = $this->convertAttributeValue($attributes[$name], $control);
            } elseif (isset($control['default'])) {
                $settings[$name] = $control['default'];
            }
        }
    }

    /**
     * Convert Gutenberg attribute value to Elementor-compatible format
     *
     * @param mixed $value   Attribute value
     * @param array $control Control definition
     * @return mixed Converted value
     */
    private function convertAttributeValue($value, array $control) {
        $type = $control['type'] ?? 'text';

        switch ($type) {
            case 'switcher':
                return $value ? 'yes' : '';

            case 'image':
            case 'media':
                if (is_array($value)) {
                    return $value;
                }
                return ['id' => 0, 'url' => $value];

            case 'slider':
                if (is_array($value) && isset($value['size'])) {
                    return $value;
                }
                return ['size' => $value, 'unit' => 'px'];

            default:
                return $value;
        }
    }

    /**
     * Fetch data source items
     *
     * @param array            $config     Data source configuration
     * @param array            $attributes Block attributes
     * @param WidgetDefinition $definition Widget definition
     * @return array Items
     */
    private function fetchDataSourceItems(array $config, array $attributes, WidgetDefinition $definition): array {
        $type = $config['type'] ?? '';
        if (empty($type)) {
            return [];
        }

        $source = $this->dataSourceRegistry->get($type);
        if (!$source) {
            return [];
        }

        // Prepare settings from attributes (convert Gutenberg format to Elementor format)
        $settings = $this->prepareSettings($attributes, $definition);

        // Extract the actual config from the datasource config structure
        $actualConfig = $config['config'] ?? [];

        // Merge dynamic settings into config
        if (!empty($config['allow_dynamic'])) {
            // Validated: allowed post types, clamped posts_per_page, allow-listed orderby.
            foreach (DatasourceAttributes::fromAttributes($attributes) as $field => $value) {
                $actualConfig[$field] = $value;
            }
        }

        return $source->fetch($settings, $actualConfig);
    }
}
