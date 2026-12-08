<?php
/**
 * Gutenberg Block Registry
 *
 * Registers EWB widgets as Gutenberg blocks.
 *
 * @package WPOS
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

use WPOS\Database\WidgetRepository;
use WPOS\Template\TemplateRenderer;
use WPOS\DataSource\DataSourceRegistry;
use WPOS\Diagnostics\ServerTiming;
use WPOS\Widget\WidgetDefinition;

/**
 * Registers EWB widgets as Gutenberg blocks
 */
class GutenbergRegistry {

    /**
     * Widget repository
     */
    private WidgetRepository $repository;

    /**
     * Control mapper
     */
    private GutenbergControlMapper $controlMapper;

    /**
     * Template renderer
     */
    private TemplateRenderer $templateRenderer;

    /**
     * Data source registry
     */
    private DataSourceRegistry $dataSourceRegistry;

    /**
     * Cached block configurations
     */
    private ?array $blocksConfig = null;

    /**
     * Theme slug cache: theme_id => normalized slug
     */
    private static array $themeSlugCache = [];

    /**
     * Block category slug
     */
    public const CATEGORY_SLUG = 'wpos';

    /**
     * Block namespace
     */
    public const BLOCK_NAMESPACE = BlockNames::NS;

    /**
     * Widgets that lost a block name to another widget: block name =>
     * ['kept' => widget name, 'dropped' => widget names]. Two widget names can
     * sanitise to the same block name ("hero_a" and "hero-a"), and WordPress
     * keeps only the first registration, so the second widget silently had no
     * block (GB-COLLIDE).
     *
     * @var array<string,array{kept:string,dropped:string[]}>
     */
    private array $collisions = [];

    /** Block name => id of the widget that owns it (the lowest id wins, so it never depends on list order). */
    private array $blockOwners = [];

    /**
     * @return array<string,array{kept:string,dropped:string[]}>
     */
    public function getCollisions(): array {
        return $this->collisions;
    }

    /**
     * admin_notices: say which widgets have no block because of a name collision.
     */
    public function renderCollisionNotice(): void {
        if ($this->collisions === [] || !current_user_can('manage_options')) {
            return;
        }

        echo '<div class="notice notice-warning"><p><strong>WPOS:</strong> some widgets have no Gutenberg block because their names turn into the same block name. Rename one of each pair (or use it in Elementor).</p><ul style="list-style:disc;margin-left:20px">';
        foreach ($this->collisions as $blockName => $collision) {
            printf(
                '<li><code>%s</code> is used by <code>%s</code>; <code>%s</code> has no block.</li>',
                esc_html($blockName),
                esc_html($collision['kept']),
                esc_html(implode(', ', $collision['dropped']))
            );
        }
        echo '</ul></div>';
    }

    /**
     * Constructor
     *
     * @param WidgetRepository       $repository
     * @param GutenbergControlMapper $controlMapper
     * @param TemplateRenderer       $templateRenderer
     * @param DataSourceRegistry     $dataSourceRegistry
     */
    public function __construct(
        WidgetRepository $repository,
        GutenbergControlMapper $controlMapper,
        TemplateRenderer $templateRenderer,
        DataSourceRegistry $dataSourceRegistry
    ) {
        $this->repository         = $repository;
        $this->controlMapper      = $controlMapper;
        $this->templateRenderer   = $templateRenderer;
        $this->dataSourceRegistry = $dataSourceRegistry;
    }

    /**
     * Register all active widgets as Gutenberg blocks
     */
    public function register(): void {
        // A Custom HTML block's <script> is rewritten by wptexturize() the same way a widget's is
        // (`i<n&&ok` -> `i<n&#038;&#038;ok`); the agent writes such blocks with gb_set_page_content.
        add_filter('render_block_core/html', [\WPOS\Template\InlineCodeShield::class, 'shieldMarkup'], 5, 1);

        // Check if database table exists before trying to query
        global $wpdb;
        $table = $wpdb->prefix . 'wpos_widgets';
        $table_exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) === $table;

        if (!$table_exists) {
            return; // Skip registration if table doesn't exist yet
        }

        // Runs on `init` for every request: one malformed widget row must never
        // fatal the site. Read and per-widget failures are logged and skipped,
        // as the Divi bridge does.
        try {
            $widgets = $this->repository->getAll();
            $this->resolveBlockNames($widgets);
        } catch (\Throwable $e) {
            \error_log('WPOS: Gutenberg could not read widgets: ' . $e->getMessage());
            return;
        }

        foreach ($widgets as $definition) {
            try {
                if (!$definition->isActive()) {
                    continue;
                }

                // Skip widgets with empty names (invalid for Gutenberg)
                if (empty($definition->getName())) {
                    continue;
                }

                // Skip a widget whose block name another widget owns (see $collisions)
                $blockName = self::BLOCK_NAMESPACE . '/' . self::blockSlug($definition->getName());
                if (($this->blockOwners[$blockName] ?? $definition->getId()) !== $definition->getId()) {
                    continue;
                }

                $this->registerBlock($definition);
            } catch (\Throwable $e) {
                \error_log(sprintf(
                    'WPOS: Gutenberg block "%s" failed to register: %s',
                    $definition->getName(),
                    $e->getMessage()
                ));
            }
        }
    }

    /**
     * Sanitize widget name for use in block name
     *
     * @param string $name Raw widget name
     * @return string Sanitized block name
     */
    private function sanitizeBlockName(string $name): string {
        return self::blockSlug($name);
    }

    /**
     * Decide which widget owns each block name, and record the ones that lose.
     *
     * @param WidgetDefinition[] $widgets
     */
    private function resolveBlockNames(array $widgets): void {
        $this->blockOwners = [];
        $this->collisions = [];
        $names = [];

        foreach ($widgets as $definition) {
            if (!$definition->isActive() || $definition->getName() === '') {
                continue;
            }
            $slug = self::blockSlug($definition->getName());
            if ($slug === '') {
                continue;
            }
            $blockName = self::BLOCK_NAMESPACE . '/' . $slug;
            $names[$blockName][$definition->getId()] = $definition->getName();
        }

        foreach ($names as $blockName => $owners) {
            $ids = array_keys($owners);
            sort($ids);
            $this->blockOwners[$blockName] = $ids[0];

            if (count($ids) > 1) {
                $kept = $owners[$ids[0]];
                unset($owners[$ids[0]]);
                $this->collisions[$blockName] = ['kept' => $kept, 'dropped' => array_values($owners)];
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log(sprintf(
                    'WPOS: Gutenberg block name %s is used by widget "%s"; widget(s) %s get no block',
                    $blockName,
                    $kept,
                    implode(', ', array_map(static fn($n) => '"' . $n . '"', $owners))
                ));
            }
        }

        if ($this->collisions !== []) {
            add_action('admin_notices', [$this, 'renderCollisionNotice']);
        }
    }

    /**
     * The block-name slug for a widget name. Public so everything that names
     * a widget's block (patterns, usage checks) uses this and cannot drift.
     */
    public static function blockSlug(string $name): string {
        // Only lowercase letters, numbers, and hyphens
        $name = preg_replace('/[^a-z0-9-]/', '-', strtolower($name));
        $name = preg_replace('/-+/', '-', $name); // Replace multiple hyphens with single
        $name = trim($name, '-'); // Remove leading/trailing hyphens
        return $name;
    }

    /**
     * Register a single widget as a Gutenberg block
     *
     * @param WidgetDefinition $definition Widget definition
     */
    private function registerBlock(WidgetDefinition $definition): void {
        // Validate required fields
        $name = $definition->getName();
        $title = $definition->getTitle();

        if (empty($name) || empty($title)) {
            return; // Skip invalid widgets
        }

        // Sanitize widget name for use in block name
        $name = $this->sanitizeBlockName($name);

        if (empty($name)) {
            return; // Skip if name becomes empty after sanitization
        }

        $blockName = self::BLOCK_NAMESPACE . '/' . $name;

        // Validate block name format - must contain namespace prefix
        if (empty($blockName) || strpos($blockName, '/') === false || strpos($blockName, self::BLOCK_NAMESPACE . '/') !== 0) {
            return; // Invalid block name format
        }

        $controls  = $definition->getControls();

        // Build attributes from controls
        $attributes = $this->controlMapper->mapControlsToAttributes($controls);

        // Add widget ID attribute (for server-side rendering)
        $attributes['_ewbWidgetId'] = [
            'type'    => 'number',
            'default' => $definition->getId(),
        ];

        // Dynamic data-source overrides: declared with a schema so WordPress
        // validates them; undeclared attributes are not filtered at all.
        $dataSourceConfig = $definition->getDataSourceConfig();
        if (!empty($dataSourceConfig['allow_dynamic'])) {
            $attributes += DatasourceAttributes::schema();
        }

        // Get icon with fallback
        $icon = $definition->getIcon();
        if (empty($icon)) {
            $icon = 'admin-generic';
        }
        $mappedIcon = $this->controlMapper->mapIcon($icon);

        // Ensure all string values are non-null
        $description = sprintf(
            /* translators: %s: Widget name */
            __('WPOS widget: %s', 'ai-agent-for-wpos'),
            $title
        );

        // Register the block with error handling
        try {
            $args = [
            'api_version'     => 3,
            'title'           => (string) $title,
            'description'     => (string) $description,
            'category'        => (string) self::CATEGORY_SLUG,
            'icon'            => (string) $mappedIcon,
            'keywords'        => [(string) 'ewb', (string) 'widget', (string) $name],
            'attributes'      => $attributes,
            'supports'        => [
                'html'      => false,
                'anchor'    => true,
                'className' => true,
                'align'     => ['wide', 'full'],
            ],
            'render_callback' => [$this, 'renderBlock'],
            'editor_script'   => 'ewb-gutenberg-editor',
            'editor_style'    => 'ewb-gutenberg-editor-style',
            // Font Awesome for templates that print icon classes (front end and editor canvas).
            'style_handles'   => \WPOS\Widget\IconFonts::styleHandles($definition),
        ];
            register_block_type($blockName, $args);

            // Pre-rename name, saved in existing post content: same render,
            // hidden from the inserter so new content uses the wpos/ name.
            $legacyName = BlockNames::legacyName($name);
            if (!\WP_Block_Type_Registry::get_instance()->is_registered($legacyName)) {
                $args['supports']['inserter'] = false;
                register_block_type($legacyName, $args);
            }
        } catch (\Throwable $e) {
            // Skip blocks that fail to register, and say why
            \error_log(sprintf('WPOS: register_block_type failed for "%s": %s', $blockName, $e->getMessage()));
            return;
        }
    }

    /**
     * Render block callback for server-side rendering
     *
     * @param array     $attributes Block attributes
     * @param string    $content    Inner content (empty for dynamic blocks)
     * @param \WP_Block $block      Block instance
     * @return string Rendered HTML
     */
    public function renderBlock(array $attributes, string $content, \WP_Block $block): string {
        // A block's render_callback runs inside the page render: an uncaught
        // Error (TypeError etc.) here 500s the whole page, so nothing thrown
        // by a malformed widget or attribute may escape it.
        try {
            return $this->renderBlockUnguarded($attributes, $block);
        } catch (\Throwable $e) {
            \error_log('WPOS: Gutenberg block render failed: ' . $e->getMessage());
            return $this->renderError($e->getMessage());
        }
    }

    /**
     * @param array     $attributes Block attributes
     * @param \WP_Block $block      Block instance
     * @return string Rendered HTML
     */
    private function renderBlockUnguarded(array $attributes, \WP_Block $block): string {
        // Get widget ID from attributes
        $widgetId = $attributes['_ewbWidgetId'] ?? 0;

        if (empty($widgetId)) {
            // Try to get from block name
            $blockName  = $block->name ?? '';
            $widgetName = (string) BlockNames::slugOf((string) $blockName);
            // Convert sanitized block name back to original widget name (hyphen to underscore)
            $widgetName = str_replace('-', '_', $widgetName);
            $definition = $this->repository->findByName($widgetName);

            if (!$definition) {
                return $this->renderError(__('Widget not found.', 'ai-agent-for-wpos'));
            }

            $widgetId = $definition->getId();
        }

        // Load widget definition if not already loaded
        if (!isset($definition)) {
            $definition = $this->repository->getById($widgetId);
            if (!$definition) {
                return $this->renderError(__('Widget not found.', 'ai-agent-for-wpos'));
            }
        }

        // `_ewbWidgetId` is just an attribute in post_content, so whoever can save
        // a post can point ANY block at ANY widget id. A block may only render the
        // widget it was registered for, and only while that widget is active
        // (deactivating a widget is the kill switch: it must stop rendering here too).
        if (!$this->blockOwnsWidget($block, $definition)) {
            return $this->renderError(__('This block does not belong to that widget.', 'ai-agent-for-wpos'));
        }
        if (!$definition->isActive()) {
            return $this->renderError(__('Widget is not active.', 'ai-agent-for-wpos'));
        }

        // Fetch data source items if configured
        $items = [];
        $dataSourceConfig = $definition->getDataSourceConfig();
        if (!empty($dataSourceConfig)) {
            $items = $this->fetchDataSourceItems($dataSourceConfig, $attributes, $definition);
        }

        // Generate unique block ID
        $blockId = 'ewb-block-' . wp_unique_id();

        // Remove internal attributes before passing to renderer
        $settings = $this->prepareSettings($attributes, $definition);

        try {
            // Use existing template renderer
            $output = $this->templateRenderer->render(
                $definition,
                $settings,
                $items,
                $blockId
            );

            // Wrap in block wrapper
            $widgetName = $definition->getName() ?: 'unknown';
            $blockClasses = 'wpc-gutenberg-block wpc-widget-' . sanitize_html_class($widgetName)
                . ' ewb-gutenberg-block ewb-widget-' . sanitize_html_class($widgetName);
            if ($definition->getThemeId()) {
                $themeSlug = $this->resolveThemeSlug($definition->getThemeId());
                if ($themeSlug) {
                    $blockClasses .= ' wpc-theme-' . sanitize_html_class($themeSlug);
                }
                // Enqueue this theme for footer output
                try {
                    \WPOS\Core\Plugin::instance()
                        ->get(\WPOS\Theme\ThemeProvider::class)
                        ->enqueueThemeById($definition->getThemeId());
                } catch (\Throwable $e) {
                    // Skip silently
                }
            }
            $wrapperAttributes = get_block_wrapper_attributes([
                'class' => $blockClasses,
            ]);

            return sprintf(
                '<div %s>%s</div>',
                $wrapperAttributes,
                $output
            );
        } catch (\Throwable $e) {
            return $this->renderError($e->getMessage());
        }
    }

    /**
     * Is this block the one registered for this widget?
     *
     * Compares the block name (wpos/<slug>, or its pre-rename alias) with the widget's slug, and
     * the widget id with the id the block type was registered with.
     */
    private function blockOwnsWidget(\WP_Block $block, WidgetDefinition $definition): bool {
        $blockSlug = BlockNames::slugOf((string) ($block->name ?? ''));

        if ($blockSlug === null) {
            return false;
        }
        if ($this->sanitizeBlockName((string) $definition->getName()) !== $blockSlug) {
            return false;
        }

        $registered = $block->block_type->attributes['_ewbWidgetId']['default'] ?? null;

        return $registered === null || (int) $registered === (int) $definition->getId();
    }

    /**
     * Prepare settings for template renderer
     *
     * @param array            $attributes Block attributes
     * @param WidgetDefinition $definition Widget definition
     * @return array Prepared settings
     */
    /**
     * Resolve theme_id to a normalized CSS-safe slug.
     */
    private function resolveThemeSlug(int $themeId): string {
        if (isset(self::$themeSlugCache[$themeId])) {
            return self::$themeSlugCache[$themeId];
        }
        $repo = new \WPOS\Theme\ThemeRepository();
        $theme = $repo->getById($themeId);
        $name = $theme['name'] ?? '';
        $slug = preg_replace('/[^a-z0-9\-]/', '', str_replace('_', '-', strtolower($name)));
        // Return empty string for deleted/missing themes so the caller skips adding the class
        self::$themeSlugCache[$themeId] = $slug ?: '';
        return self::$themeSlugCache[$themeId];
    }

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
            if (!is_array($control)) {
                continue;
            }
            $type = $control['type'] ?? '';

            // Process sections recursively
            if ($type === 'section' && !empty($control['controls']) && is_array($control['controls'])) {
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
                // Gutenberg uses boolean, Elementor uses 'yes'/'no'
                return $value ? 'yes' : '';

            case 'image':
            case 'media':
                // Ensure consistent format
                if (is_array($value)) {
                    return $value;
                }
                return ['id' => 0, 'url' => $value];

            case 'slider':
                // Ensure slider has size and unit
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
            $actualConfig = $this->mergeDynamicConfig($actualConfig, $attributes);
        }

        return ServerTiming::measure('ds', static fn() => $source->fetch($settings, $actualConfig));
    }

    /**
     * Merge dynamic configuration from attributes
     *
     * @param array $config     Base config
     * @param array $attributes Block attributes
     * @return array Merged config
     */
    private function mergeDynamicConfig(array $config, array $attributes): array {
        // Only validated values get through (allowed post types, clamped
        // posts_per_page, allow-listed orderby): the attributes are untrusted.
        foreach (DatasourceAttributes::fromAttributes($attributes) as $field => $value) {
            $config[$field] = $value;
        }

        return $config;
    }

    /**
     * Render error message
     *
     * @param string $message Error message
     * @return string HTML
     */
    private function renderError(string $message): string {
        if (current_user_can('manage_options')) {
            return sprintf(
                '<div class="wpc-block-error ewb-block-error" style="padding:20px;background:#fef1f1;border:1px solid #dc3232;color:#a00;">
                    <strong>%s</strong> %s
                </div>',
                esc_html__('EWB Widget Error:', 'ai-agent-for-wpos'),
                esc_html($message)
            );
        }

        return '<!-- EWB Widget Error -->';
    }

    /**
     * Get block configurations for JavaScript
     *
     * @return array Block configurations
     */
    public function getBlocksConfig(): array {
        if ($this->blocksConfig !== null) {
            return $this->blocksConfig;
        }

        try {
            $widgets = $this->repository->getAll();
        } catch (\Throwable $e) {
            \error_log('WPOS: Gutenberg could not read widgets for the editor: ' . $e->getMessage());
            return $this->blocksConfig = [];
        }
        $blocks  = [];

        foreach ($widgets as $definition) {
            if (!$definition->isActive()) {
                continue;
            }

            // Skip widgets with invalid data
            $name = $definition->getName();
            $title = $definition->getTitle();

            if (empty($name) || empty($title)) {
                continue;
            }

            // Sanitize name to match block registration
            $sanitizedName = $this->sanitizeBlockName($name);

            if (empty($sanitizedName)) {
                continue;
            }

            try {
                $blocks[] = [
                    'name'       => $sanitizedName,
                    'title'      => $title,
                    'icon'       => $this->controlMapper->mapIcon($definition->getIcon() ?: 'admin-generic'),
                    'attributes' => $this->controlMapper->mapControlsToAttributes($definition->getControls()),
                    'controls'   => $this->controlMapper->getControlsConfig($definition->getControls()),
                    'widgetId'   => $definition->getId(),
                ];
            } catch (\Throwable $e) {
                \error_log(sprintf('WPOS: Gutenberg editor config skipped "%s": %s', $name, $e->getMessage()));
            }
        }

        $this->blocksConfig = $blocks;

        return $blocks;
    }

    /**
     * Register block category
     *
     * @param array $categories Existing categories
     * @return array Updated categories
     */
    public function registerBlockCategory(array $categories): array {
        return array_merge(
            [
                [
                    'slug'  => self::CATEGORY_SLUG,
                    'title' => __('WPOS', 'ai-agent-for-wpos'),
                    'icon'  => 'editor-code',
                ],
            ],
            $categories
        );
    }

    /**
     * Enqueue Gutenberg editor assets
     */
    public function enqueueEditorAssets(): void {
        // Ensure constants are defined
        $pluginUrl = defined('WPOS_URL') ? WPOS_URL : plugin_dir_url(__FILE__);
        $version = defined('WPOS_VERSION') ? WPOS_VERSION : '1.0.0';

        // Editor script
        wp_enqueue_script(
            'ewb-gutenberg-editor',
            $pluginUrl . 'assets/gutenberg/js/ewb-blocks.js',
            [
                'wp-blocks',
                'wp-element',
                'wp-editor',
                'wp-components',
                'wp-i18n',
                'wp-block-editor',
                'wp-server-side-render',
                'wp-data',
            ],
            $version,
            true
        );

        // Pass block configurations to JS
        wp_localize_script('ewb-gutenberg-editor', 'ewbGutenberg', [
            'blocks'   => $this->getBlocksConfig(),
            'restUrl'  => (string) rest_url(\WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/gutenberg'),
            'nonce'    => (string) wp_create_nonce('wp_rest'),
            'category' => (string) self::CATEGORY_SLUG,
            'namespace' => (string) self::BLOCK_NAMESPACE,
            'legacyNamespace' => (string) BlockNames::LEGACY_NS,
            'i18n'     => [
                'widgetError' => (string) __('Widget Error', 'ai-agent-for-wpos'),
                'loading'     => (string) __('Loading...', 'ai-agent-for-wpos'),
                'noPreview'   => (string) __('Preview not available', 'ai-agent-for-wpos'),
            ],
        ]);

        // Enqueue block variations script
        $this->enqueueBlockVariations();

        // Editor style
        wp_enqueue_style(
            'ewb-gutenberg-editor-style',
            $pluginUrl . 'assets/gutenberg/css/editor.css',
            ['wp-edit-blocks'],
            $version
        );
    }

    /**
     * Enqueue block variations script
     *
     * Generates and enqueues JavaScript to register block variations
     */
    private function enqueueBlockVariations(): void {
        try {
            $widgets = $this->repository->getAllActive();
        } catch (\Throwable $e) {
            \error_log('WPOS: Gutenberg could not read widgets for variations: ' . $e->getMessage());
            return;
        }
        if (empty($widgets)) {
            return;
        }

        $allVariationsScript = '';

        foreach ($widgets as $widget) {
            try {
                $variations = BlockVariations::getVariations($widget);
                if (empty($variations)) {
                    continue;
                }

                $blockName = self::BLOCK_NAMESPACE . '/' . $this->sanitizeBlockName($widget->getName());
                $variationScript = BlockVariations::generateVariationScript($blockName, $variations);

                if (!empty($variationScript)) {
                    $allVariationsScript .= $variationScript . "\n\n";
                }
            } catch (\Throwable $e) {
                \error_log(sprintf('WPOS: Gutenberg variations skipped "%s": %s', $widget->getName(), $e->getMessage()));
            }
        }

        if (!empty($allVariationsScript)) {
            wp_add_inline_script(
                'ewb-gutenberg-editor',
                $allVariationsScript,
                'after'
            );
        }
    }
}
