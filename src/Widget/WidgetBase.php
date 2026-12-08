<?php
/**
 * Widget Base Class
 *
 * @package WPOS
 */

namespace WPOS\Widget;

defined('ABSPATH') || exit;

use Elementor\Widget_Base;
use WPOS\Core\Plugin;
use WPOS\Control\ControlMapper;
use WPOS\Template\TemplateRenderer;
use WPOS\DataSource\DataSourceRegistry;
use WPOS\DataSource\ItemFieldAnalyzer;
use WPOS\Diagnostics\ServerTiming;
use WPOS\Elementor\RenderDiagnostics;

/**
 * Base class for all EWB widgets
 * Extends Elementor's Widget_Base
 */
class WidgetBase extends Widget_Base {

    /**
     * Widget definition
     */
    protected ?WidgetDefinition $definition = null;

    /**
     * Pagination data from last data source fetch
     */
    protected ?array $paginationData = null;

    /**
     * Constructor
     *
     * @param array $data Widget data
     * @param array|null $args Widget arguments
     */
    public function __construct($data = [], $args = null) {
        // Load the definition before parent constructor (wrapped in try-catch for safety)
        try {
            $this->loadDefinition(is_array($data) ? $data : [], is_array($args) ? $args : null);
        } catch (\Throwable $e) {
            // Log error but continue - widget will work with null definition
            \error_log('WPOS: Error loading widget definition: ' . $e->getMessage());
        }

        parent::__construct($data, $args);
    }

    /**
     * Load the widget definition.
     *
     * Every custom widget is an instance of this one class (see WidgetFactory),
     * so the definition comes from the constructor input, not the class name:
     *  1. $args[WidgetFactory::ARG_WIDGET]: set on the registered type
     *     instance, and merged by Elementor into the args of every element
     *     instance it creates from it;
     *  2. $data['widgetType'] ("ewb_<name>"), present whenever Elementor
     *     instantiates a saved widget;
     *  3. a legacy WPCEWB_Widget_<suffix> class name (older subclasses).
     *
     * @param array      $data Element data
     * @param array|null $args Element args
     */
    protected function loadDefinition(array $data = [], ?array $args = null): void {
        $name = null;

        if (is_array($args) && isset($args[WidgetFactory::ARG_WIDGET]) && is_string($args[WidgetFactory::ARG_WIDGET]) && $args[WidgetFactory::ARG_WIDGET] !== '') {
            $name = $args[WidgetFactory::ARG_WIDGET];
        } elseif (isset($data['widgetType']) && is_string($data['widgetType'])) {
            $name = WidgetFactory::nameFromElementorName($data['widgetType']);
        }

        if ($name === null && preg_match('/WPCEWB_Widget_(.+)$/', get_class($this), $matches)) {
            // Back to the widget name (reversible for every name, see WidgetDefinition::classSuffix)
            $name = WidgetDefinition::nameFromClassSuffix($matches[1]);
        }

        if ($name === null) {
            return;
        }

        // Try to get from factory storage first (for programmatic registration)
        $this->definition = WidgetFactory::getDefinition($name);

        // Fall back to database if not in factory storage
        if ($this->definition === null) {
            try {
                $repository = Plugin::instance()->get(\WPOS\Database\WidgetRepository::class);
                $this->definition = $repository->findByName($name);
            } catch (\Throwable $e) {
                \error_log('WPOS: Error loading definition from database for "' . $name . '": ' . $e->getMessage());
            }
        }
    }

    /**
     * Set the widget definition (used by registry)
     *
     * @param WidgetDefinition $definition Widget definition
     */
    public function setDefinition(WidgetDefinition $definition): void {
        $this->definition = $definition;
    }

    /**
     * Get the widget definition
     *
     * @return WidgetDefinition|null
     */
    public function getDefinition(): ?WidgetDefinition {
        return $this->definition;
    }

    /**
     * Get widget name
     *
     * @return string
     */
    public function get_name(): string {
        if ($this->definition === null) {
            return 'ewb_unknown';
        }
        return $this->definition->getElementorName();
    }

    /**
     * Get widget title
     *
     * @return string
     */
    public function get_title(): string {
        if ($this->definition === null) {
            return 'Unknown Widget';
        }
        return $this->definition->getTitle();
    }

    /**
     * Get widget icon
     *
     * @return string
     */
    public function get_icon(): string {
        if ($this->definition === null) {
            return 'eicon-code';
        }
        return $this->definition->getIcon();
    }

    /**
     * Get widget categories
     *
     * @return array
     */
    public function get_categories(): array {
        return ['wpos'];
    }

    /**
     * Get widget keywords
     *
     * @return array
     */
    public function get_keywords(): array {
        if ($this->definition === null) {
            return ['ewb', 'custom'];
        }

        $keywords = ['ewb', 'custom', 'wpos'];

        // Add widget name parts as keywords
        $name_parts = explode('_', $this->definition->getName());
        $keywords = array_merge($keywords, $name_parts);

        return $keywords;
    }

    /**
     * Font Awesome styles the widget's markup needs (see IconFonts).
     *
     * @return array
     */
    public function get_style_depends(): array {
        $depends = parent::get_style_depends();
        if ($this->definition !== null) {
            $depends = array_merge($depends, IconFonts::styleHandles($this->definition));
        }

        return array_values(array_unique($depends));
    }

    /**
     * Register widget controls
     */
    protected function register_controls(): void {
        // Skip if no definition
        if ($this->definition === null) {
            return;
        }

        // Wrap in try-catch to prevent editor crashes (like Unlimited Elements)
        try {
            $controls = $this->definition->getControls();

            if (empty($controls)) {
                // Add default content section if no controls defined
                $this->addDefaultControls();
            } else {
                // Use ControlMapper to register controls
                $mapper = new ControlMapper($this);
                $mapper->mapControls($controls);
            }

            // ALWAYS add data source controls if configured (even with no custom controls)
            if ($this->definition->hasDataSource()) {
                $this->addDataSourceControls();
            }
        } catch (\Throwable $e) {
            // Log the error but don't crash the editor
            \error_log(sprintf(
                'WPOS: Error registering controls for widget "%s": %s',
                $this->definition->getName(),
                $e->getMessage()
            ));

            // The failure may have come from inside a section or tab that is
            // still open (addDataSourceControls() opens its own). Elementor
            // wp_die()s when a section starts inside another, so close them first.
            $this->closeOpenControlContainers();

            // Add a fallback section with error message
            $this->start_controls_section(
                'ewb_error_section',
                [
                    'label' => esc_html__('Widget Error', 'ai-agent-for-wpos'),
                    'tab' => \Elementor\Controls_Manager::TAB_CONTENT,
                ]
            );

            $this->add_control(
                'ewb_error_notice',
                [
                    'type' => \Elementor\Controls_Manager::RAW_HTML,
                    'raw' => sprintf(
                        '<div style="color: #c00; padding: 10px; background: #fee; border-radius: 4px;">%s: %s</div>',
                        esc_html__('Control Error', 'ai-agent-for-wpos'),
                        esc_html($e->getMessage())
                    ),
                    'content_classes' => 'elementor-panel-alert elementor-panel-alert-danger',
                ]
            );

            $this->end_controls_section();
        }
    }

    /**
     * End any controls tab/tabs wrapper and section a failed registration left open.
     */
    protected function closeOpenControlContainers(): void {
        try {
            if (method_exists($this, 'get_current_tab') && $this->get_current_tab() !== null) {
                $tab = $this->get_current_tab();
                if (is_array($tab) && !empty($tab['inner_tab'])) {
                    $this->end_controls_tab();
                }
                $this->end_controls_tabs();
            }
            if (method_exists($this, 'get_current_section') && $this->get_current_section() !== null) {
                $this->end_controls_section();
            }
        } catch (\Throwable $e) {
            \error_log('WPOS: could not close the controls section a failed registration left open: ' . $e->getMessage());
        }
    }

    /**
     * Add default controls when none are defined
     */
    protected function addDefaultControls(): void {
        $this->start_controls_section(
            'content_section',
            [
                'label' => esc_html__('Content', 'ai-agent-for-wpos'),
                'tab' => \Elementor\Controls_Manager::TAB_CONTENT,
            ]
        );

        $this->add_control(
            'info_notice',
            [
                'type' => \Elementor\Controls_Manager::RAW_HTML,
                'raw' => esc_html__('This widget has no controls defined. Edit the widget in WPOS to add controls.', 'ai-agent-for-wpos'),
                'content_classes' => 'elementor-panel-alert elementor-panel-alert-info',
            ]
        );

        $this->end_controls_section();
    }

    /**
     * Add data source specific controls
     */
    protected function addDataSourceControls(): void {
        $data_source_config = $this->definition->getDataSourceConfig();

        // Get default type from config, or empty for dynamic selection
        $default_type = $data_source_config['type'] ?? '';
        $allow_dynamic = $data_source_config['allow_dynamic'] ?? true;

        $this->start_controls_section(
            'data_source_section',
            [
                'label' => esc_html__('Data Source', 'ai-agent-for-wpos'),
                'tab' => \Elementor\Controls_Manager::TAB_CONTENT,
            ]
        );

        // Dynamic data source type selector
        if ($allow_dynamic) {
            $this->add_control(
                'ds_type',
                [
                    'label' => esc_html__('Data Source Type', 'ai-agent-for-wpos'),
                    'type' => \Elementor\Controls_Manager::SELECT,
                    'default' => $default_type ?: 'posts',
                    'options' => [
                        'posts' => esc_html__('Posts / CPT', 'ai-agent-for-wpos'),
                        'terms' => esc_html__('Taxonomy Terms', 'ai-agent-for-wpos'),
                        'users' => esc_html__('Users', 'ai-agent-for-wpos'),
                        'menu' => esc_html__('Navigation Menu', 'ai-agent-for-wpos'),
                        'repeater' => esc_html__('Repeater Field', 'ai-agent-for-wpos'),
                        'options' => esc_html__('Site Options / ACF', 'ai-agent-for-wpos'),
                        'rest_api' => esc_html__('REST API', 'ai-agent-for-wpos'),
                    ],
                ]
            );

            // Add ALL data source controls with conditions
            $this->addPostsDataSourceControls($data_source_config, 'posts');
            $this->addTermsDataSourceControls($data_source_config, 'terms');
            $this->addUsersDataSourceControls($data_source_config, 'users');
            $this->addMenuDataSourceControls($data_source_config, 'menu');
            $this->addRepeaterDataSourceControls($data_source_config, 'repeater');
            $this->addOptionsDataSourceControls($data_source_config, 'options');
            $this->addRestApiDataSourceControls($data_source_config, 'rest_api');
        } else {
            // Static data source type (legacy behavior)
            $source_type = $default_type;

            switch ($source_type) {
                case 'posts':
                    $this->addPostsDataSourceControls($data_source_config);
                    break;
                case 'terms':
                    $this->addTermsDataSourceControls($data_source_config);
                    break;
                case 'users':
                    $this->addUsersDataSourceControls($data_source_config);
                    break;
                case 'menu':
                    $this->addMenuDataSourceControls($data_source_config);
                    break;
                case 'rest_api':
                    $this->addRestApiDataSourceControls($data_source_config);
                    break;
                case 'repeater':
                    $this->addRepeaterDataSourceControls($data_source_config);
                    break;
                case 'options':
                    $this->addOptionsDataSourceControls($data_source_config);
                    break;
            }
        }

        $this->end_controls_section();
    }

    /**
     * Add repeater data source controls (info only)
     */
    protected function addRepeaterDataSourceControls(array $config, ?string $condition_type = null): void {
        $base_config = $this->normalizeDataSourceConfig($config['config'] ?? []);
        $field_name = $base_config['field_name'] ?? 'items';

        $control_args = [
            'label' => esc_html__('Repeater Field Name', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $field_name,
            'placeholder' => 'items',
            'description' => esc_html__('Name of the repeater control to use as data source', 'ai-agent-for-wpos'),
        ];

        if ($condition_type) {
            $control_args['condition'] = ['ds_type' => $condition_type];
        }

        $this->add_control('ds_repeater_field_name', $control_args);

        $info_args = [
            'type' => \Elementor\Controls_Manager::RAW_HTML,
            'raw' => '<div style="padding: 10px; background: #f0f0f1; border-radius: 4px; font-size: 12px;">
                <strong>Usage:</strong><br>
                <code>{% for item in items %}</code><br>
                <code>&nbsp;&nbsp;{{ item.field_name }}</code><br>
                <code>{% endfor %}</code>
            </div>',
            'content_classes' => 'elementor-descriptor',
        ];

        if ($condition_type) {
            $info_args['condition'] = ['ds_type' => $condition_type];
        }

        $this->add_control('ds_repeater_info', $info_args);
    }

    /**
     * Add options data source controls
     */
    protected function addOptionsDataSourceControls(array $config, ?string $condition_type = null): void {
        $base_config = $this->normalizeDataSourceConfig($config['config'] ?? []);

        $control_args = [
            'label' => esc_html__('Option Name', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['option_name'] ?? '',
            'placeholder' => 'my_option_name',
            'description' => esc_html__('WordPress option name or ACF options field', 'ai-agent-for-wpos'),
        ];

        if ($condition_type) {
            $control_args['condition'] = ['ds_type' => $condition_type];
        }

        $this->add_control('ds_option_name', $control_args);

        $acf_args = [
            'label' => esc_html__('ACF Field Group', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['acf_group'] ?? '',
            'placeholder' => 'options, theme_settings...',
            'description' => esc_html__('ACF options page slug (leave empty for default)', 'ai-agent-for-wpos'),
        ];

        if ($condition_type) {
            $acf_args['condition'] = ['ds_type' => $condition_type];
        }

        $this->add_control('ds_acf_group', $acf_args);
    }

    /**
     * Add posts data source controls
     */
    protected function addPostsDataSourceControls(array $config, ?string $condition_type = null): void {
        // Get base config
        $base_config = $this->normalizeDataSourceConfig($config['config'] ?? []);

        // Helper to add condition
        $addCondition = function(array $args) use ($condition_type) {
            if ($condition_type) {
                $args['condition'] = array_merge($args['condition'] ?? [], ['ds_type' => $condition_type]);
            }
            return $args;
        };

        // Post type selector
        $post_types = get_post_types(['public' => true], 'objects');
        $post_type_options = [];
        foreach ($post_types as $pt) {
            $post_type_options[$pt->name] = $pt->label;
        }

        // Get default from base config - ensure it's a valid option. A stored
        // config may list several types (["post", "page"]); the selector takes
        // one, so the first registered one is the default.
        $default_post_type = 'post'; // Fallback if the post type doesn't exist
        foreach ((array) ($base_config['post_type'] ?? []) as $candidate) {
            if (is_string($candidate) && isset($post_type_options[$candidate])) {
                $default_post_type = $candidate;
                break;
            }
        }

        $this->add_control('ds_post_type', $addCondition([
            'label' => esc_html__('Post Type', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $default_post_type,
            'options' => $post_type_options,
            'render_type' => 'template', // Force re-render when changed
        ]));

        // Number of posts
        $this->add_control('ds_posts_per_page', $addCondition([
            'label' => esc_html__('Number of Items', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::NUMBER,
            'default' => $base_config['posts_per_page'] ?? $base_config['limit'] ?? 10,
            'min' => 1,
            'max' => 100,
            'render_type' => 'template',
        ]));

        // Order by
        $this->add_control('ds_orderby', $addCondition([
            'label' => esc_html__('Order By', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $base_config['orderby'] ?? 'date',
            'options' => [
                'date' => esc_html__('Date', 'ai-agent-for-wpos'),
                'title' => esc_html__('Title', 'ai-agent-for-wpos'),
                'menu_order' => esc_html__('Menu Order', 'ai-agent-for-wpos'),
                'rand' => esc_html__('Random', 'ai-agent-for-wpos'),
                'modified' => esc_html__('Modified Date', 'ai-agent-for-wpos'),
                'meta_value' => esc_html__('Custom Field', 'ai-agent-for-wpos'),
                'meta_value_num' => esc_html__('Custom Field (Numeric)', 'ai-agent-for-wpos'),
            ],
            'render_type' => 'template',
        ]));

        // Order direction
        $this->add_control('ds_order', $addCondition([
            'label' => esc_html__('Order', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $base_config['order'] ?? 'DESC',
            'options' => [
                'DESC' => esc_html__('Descending', 'ai-agent-for-wpos'),
                'ASC' => esc_html__('Ascending', 'ai-agent-for-wpos'),
            ],
            'render_type' => 'template',
        ]));

        // Taxonomy filter (for CPTs)
        $this->add_control('ds_taxonomy', $addCondition([
            'label' => esc_html__('Filter by Taxonomy', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['taxonomy'] ?? '',
            'placeholder' => 'category, product_cat, genre...',
            'description' => esc_html__('Enter taxonomy slug to filter by', 'ai-agent-for-wpos'),
        ]));

        // Terms filter - needs additional condition for taxonomy
        $terms_condition = ['ds_taxonomy!' => ''];
        if ($condition_type) {
            $terms_condition['ds_type'] = $condition_type;
        }
        $this->add_control('ds_terms', [
            'label' => esc_html__('Term IDs', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['terms'] ?? '',
            'placeholder' => '1, 2, 3',
            'description' => esc_html__('Comma-separated term IDs', 'ai-agent-for-wpos'),
            'condition' => $terms_condition,
        ]);

        // Include specific posts
        $this->add_control('ds_include', $addCondition([
            'label' => esc_html__('Include Posts', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['include'] ?? '',
            'placeholder' => '1, 2, 3',
            'description' => esc_html__('Comma-separated post IDs to include', 'ai-agent-for-wpos'),
        ]));

        // Exclude specific posts
        $this->add_control('ds_exclude', $addCondition([
            'label' => esc_html__('Exclude Posts', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['exclude'] ?? '',
            'placeholder' => '1, 2, 3',
            'description' => esc_html__('Comma-separated post IDs to exclude', 'ai-agent-for-wpos'),
        ]));

        // Meta key for ordering - needs additional condition for orderby
        $meta_condition = ['ds_orderby' => ['meta_value', 'meta_value_num']];
        if ($condition_type) {
            $meta_condition['ds_type'] = $condition_type;
        }
        $this->add_control('ds_meta_key', [
            'label' => esc_html__('Meta Key', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['meta_key'] ?? '',
            'placeholder' => '_price, event_date...',
            'description' => esc_html__('For custom field ordering or filtering', 'ai-agent-for-wpos'),
            'condition' => $meta_condition,
        ]);
    }

    /**
     * Add terms data source controls
     */
    protected function addTermsDataSourceControls(array $config, ?string $condition_type = null): void {
        $base_config = $this->normalizeDataSourceConfig($config['config'] ?? []);

        // Helper to add condition
        $addCondition = function(array $args) use ($condition_type) {
            if ($condition_type) {
                $args['condition'] = array_merge($args['condition'] ?? [], ['ds_type' => $condition_type]);
            }
            return $args;
        };

        // Taxonomy selector
        $taxonomies = get_taxonomies(['public' => true], 'objects');
        $tax_options = [];
        foreach ($taxonomies as $tax) {
            $tax_options[$tax->name] = $tax->label;
        }

        $this->add_control('ds_terms_taxonomy', $addCondition([
            'label' => esc_html__('Taxonomy', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $base_config['taxonomy'] ?? 'category',
            'options' => $tax_options,
        ]));

        $this->add_control('ds_terms_number', $addCondition([
            'label' => esc_html__('Number of Terms', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::NUMBER,
            'default' => $base_config['number'] ?? 10,
            'min' => 1,
            'max' => 100,
        ]));

        $this->add_control('ds_hide_empty', $addCondition([
            'label' => esc_html__('Hide Empty', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SWITCHER,
            'default' => 'yes',
        ]));

        $this->add_control('ds_terms_orderby', $addCondition([
            'label' => esc_html__('Order By', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $base_config['orderby'] ?? 'name',
            'options' => [
                'name' => esc_html__('Name', 'ai-agent-for-wpos'),
                'count' => esc_html__('Count', 'ai-agent-for-wpos'),
                'id' => esc_html__('ID', 'ai-agent-for-wpos'),
                'slug' => esc_html__('Slug', 'ai-agent-for-wpos'),
            ],
        ]));

        $this->add_control('ds_terms_parent', $addCondition([
            'label' => esc_html__('Parent Term ID', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['parent'] ?? '',
            'placeholder' => '0 for top-level only',
            'description' => esc_html__('Leave empty for all, 0 for top-level', 'ai-agent-for-wpos'),
        ]));
    }

    /**
     * Add users data source controls
     */
    protected function addUsersDataSourceControls(array $config, ?string $condition_type = null): void {
        $base_config = $this->normalizeDataSourceConfig($config['config'] ?? []);

        // Helper to add condition
        $addCondition = function(array $args) use ($condition_type) {
            if ($condition_type) {
                $args['condition'] = array_merge($args['condition'] ?? [], ['ds_type' => $condition_type]);
            }
            return $args;
        };

        $this->add_control('ds_users_number', $addCondition([
            'label' => esc_html__('Number of Users', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::NUMBER,
            'default' => $base_config['number'] ?? 10,
            'min' => 1,
            'max' => 100,
        ]));

        // Get all roles
        $roles = wp_roles()->get_names();

        $this->add_control('ds_role', $addCondition([
            'label' => esc_html__('Role', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $base_config['role'] ?? '',
            'options' => array_merge(['' => esc_html__('All Roles', 'ai-agent-for-wpos')], $roles),
        ]));

        $this->add_control('ds_users_orderby', $addCondition([
            'label' => esc_html__('Order By', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $base_config['orderby'] ?? 'display_name',
            'options' => [
                'display_name' => esc_html__('Display Name', 'ai-agent-for-wpos'),
                'user_login' => esc_html__('Username', 'ai-agent-for-wpos'),
                'registered' => esc_html__('Registration Date', 'ai-agent-for-wpos'),
                'post_count' => esc_html__('Post Count', 'ai-agent-for-wpos'),
            ],
        ]));
    }

    /**
     * Add menu data source controls
     */
    protected function addMenuDataSourceControls(array $config, ?string $condition_type = null): void {
        $base_config = $this->normalizeDataSourceConfig($config['config'] ?? []);

        // Helper to add condition
        $addCondition = function(array $args) use ($condition_type) {
            if ($condition_type) {
                $args['condition'] = array_merge($args['condition'] ?? [], ['ds_type' => $condition_type]);
            }
            return $args;
        };

        $menus = wp_get_nav_menus();
        $menu_options = ['' => esc_html__('Select Menu', 'ai-agent-for-wpos')];

        foreach ($menus as $menu) {
            $menu_options[$menu->term_id] = $menu->name;
        }

        $this->add_control('ds_menu_id', $addCondition([
            'label' => esc_html__('Menu', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $base_config['menu_id'] ?? '',
            'options' => $menu_options,
        ]));

        $this->add_control('ds_depth', $addCondition([
            'label' => esc_html__('Depth', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::NUMBER,
            'default' => $base_config['depth'] ?? 0,
            'min' => 0,
            'max' => 10,
            'description' => esc_html__('0 = All levels', 'ai-agent-for-wpos'),
        ]));
    }

    /**
     * Add REST API data source controls
     */
    protected function addRestApiDataSourceControls(array $config, ?string $condition_type = null): void {
        $base_config = $this->normalizeDataSourceConfig($config['config'] ?? []);

        // Helper to add condition
        $addCondition = function(array $args) use ($condition_type) {
            if ($condition_type) {
                $args['condition'] = array_merge($args['condition'] ?? [], ['ds_type' => $condition_type]);
            }
            return $args;
        };

        $this->add_control('ds_endpoint', $addCondition([
            'label' => esc_html__('API Endpoint', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXT,
            'default' => $base_config['endpoint'] ?? '',
            'placeholder' => '/wp-json/wp/v2/posts',
            'description' => esc_html__('Relative or absolute URL (same domain only)', 'ai-agent-for-wpos'),
        ]));

        $this->add_control('ds_rest_method', $addCondition([
            'label' => esc_html__('Method', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::SELECT,
            'default' => $base_config['method'] ?? 'GET',
            'options' => [
                'GET' => 'GET',
                'POST' => 'POST',
            ],
        ]));

        $this->add_control('ds_rest_headers', $addCondition([
            'label' => esc_html__('Headers (JSON)', 'ai-agent-for-wpos'),
            'type' => \Elementor\Controls_Manager::TEXTAREA,
            'default' => $base_config['headers'] ?? '',
            'placeholder' => '{"Authorization": "Bearer xxx"}',
            'rows' => 3,
        ]));
    }

    /**
     * Render the widget output
     */
    protected function render(): void {
        if ($this->definition === null) {
            $this->renderError('Widget definition not found.');
            return;
        }

        // Get all settings
        $settings = $this->get_settings_for_display();

        // Filter out internal Elementor settings (underscore prefix)
        $filtered_settings = [];
        foreach ($settings as $key => $value) {
            if (strpos($key, '_') !== 0) {
                $filtered_settings[$key] = $value;
            }
        }

        // Pre-populate settings with control defaults for empty values
        // This ensures {{ settings.field }} renders default content in Twig
        $filtered_settings = $this->applyControlDefaults($filtered_settings);

        // Fetch data source items if configured
        $items = $this->fetchDataSourceItems($filtered_settings);

        // Render using the template renderer
        try {
            $renderer = Plugin::instance()->get(TemplateRenderer::class);
            $output = $renderer->render($this->definition, $filtered_settings, $items, $this->get_id(), $this->paginationData);

            /**
             * Filter the widget output before rendering
             *
             * @param string $output The rendered output
             * @param string $widget_name The widget name
             * @param array $settings The widget settings
             * @param array $items The data source items
             */
            $output = apply_filters('wpos/render/output', $output, $this->definition->getName(), $filtered_settings, $items);

            // Output is intentionally unescaped as it contains rendered HTML/CSS/JS
            // Security is handled at the template level with escaping filters
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo $output;
        } catch (\Throwable $e) {
            $this->renderError($e->getMessage());
        }
    }

    /**
     * Apply control default values to settings
     *
     * This ensures that settings have default values populated when:
     * - The value is empty string, null, or not set
     * - The control has a default defined
     *
     * This allows Twig templates to use {{ settings.field }} without needing |default()
     *
     * @param array $settings Current widget settings
     * @return array Settings with defaults applied
     */
    protected function applyControlDefaults(array $settings): array {
        if ($this->definition === null) {
            return $settings;
        }

        $controls = $this->definition->getControls();
        if (empty($controls)) {
            return $settings;
        }

        foreach ($controls as $control) {
            // Skip if no name
            if (!isset($control['name'])) {
                continue;
            }

            $name = $control['name'];

            // Skip if control has no default
            if (!isset($control['default']) && !array_key_exists('default', $control)) {
                continue;
            }

            $default = $control['default'];

            // Check if the setting needs a default applied
            // Apply if: not set, null, or empty string (but NOT for 0, false, '0', or empty arrays meant to be empty)
            if (!isset($settings[$name]) || $settings[$name] === '' || $settings[$name] === null) {
                $settings[$name] = $default;
            }
        }

        return $settings;
    }

    /**
     * Fetch items from the configured data source
     *
     * @param array $settings Widget settings
     * @return array
     */
    protected function fetchDataSourceItems(array $settings): array {
        // Check if data source is configured in widget definition
        $config = $this->definition->getDataSourceConfig();
        $has_definition_ds = $this->definition->hasDataSource() && !empty($config['type']);

        // Check if user dynamically selected a data source type in Elementor
        $dynamic_type = $settings['ds_type'] ?? '';

        // Determine which data source type to use
        // Priority: 1) Dynamic selection from Elementor, 2) Widget definition config
        if (!empty($dynamic_type)) {
            $source_type = $dynamic_type;
        } elseif ($has_definition_ds) {
            $source_type = $config['type'];
        } else {
            // No data source configured
            return [];
        }

        try {
            $registry = Plugin::instance()->get(DataSourceRegistry::class);
            $source = $registry->get($source_type);

            if ($source === null) {
                \error_log("WPOS: Data source type '{$source_type}' not found in registry");
                return [];
            }

            // Normalize config from widget definition (if exists)
            $base_config = $this->normalizeDataSourceConfig($config['config'] ?? []);

            // Build merged config based on data source type
            $merged_config = $this->buildMergedDataSourceConfig(
                $source_type,
                $base_config,
                $settings
            );

            // Skip building post content/excerpt the templates never read.
            $merged_config = ItemFieldAnalyzer::withTemplateFields($source_type, $merged_config, $this->definition);

            $items = ServerTiming::measure('ds', static fn() => $source->fetch($settings, $merged_config));

            // Get pagination data if supported
            if ($source->supportsPagination()) {
                $this->paginationData = $source->getPaginationData($merged_config);
            } else {
                $this->paginationData = null;
            }

            /**
             * Filter the fetched data source items
             *
             * @param array $items The fetched items
             * @param string $source_type The data source type
             * @param array $config The merged configuration
             */
            return apply_filters('wpos/data_source/items', $items, $source_type, $merged_config);
        } catch (\Throwable $e) {
            // Log error and return empty array
            \error_log('WPOS Data Source Error: ' . $e->getMessage());
            return [];
        }
    }

    /**
     * Normalize data source config to associative array
     *
     * Handles multiple formats:
     * - Standard associative array: { 'post_type': 'post', 'posts_per_page': 10 }
     * - Key-value array: [{ 'key': 'post_type', 'value': 'post' }]
     * - Empty or null values
     *
     * @param mixed $config Raw config
     * @return array Normalized associative config
     */
    protected function normalizeDataSourceConfig($config): array {
        // Handle null/empty
        if (empty($config)) {
            return [];
        }

        // Handle JSON string (in case config was stored as encoded string)
        if (is_string($config)) {
            $decoded = json_decode($config, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $config = $decoded;
            } else {
                // Not valid JSON, return empty
                return [];
            }
        }

        // Already associative array
        if (!is_array($config)) {
            return [];
        }

        // Check for key-value array format: [{ key: 'x', value: 'y' }, ...]
        if (isset($config[0]) && is_array($config[0])) {
            // Check if first item has 'key' property
            if (isset($config[0]['key'])) {
                $converted = [];
                foreach ($config as $item) {
                    if (is_array($item) && isset($item['key'])) {
                        $key = $item['key'];
                        $value = $item['value'] ?? '';
                        // Handle nested values
                        if (is_string($value) && in_array($value, ['true', 'false'])) {
                            $value = $value === 'true';
                        }
                        $converted[$key] = $value;
                    }
                }
                return $converted;
            }
        }

        // Standard associative array - return as-is
        return $config;
    }

    /**
     * Build merged data source config from base config and widget settings
     *
     * @param string $type Data source type
     * @param array $base_config Base config from widget definition
     * @param array $settings Widget instance settings
     * @return array Merged config
     */
    protected function buildMergedDataSourceConfig(string $type, array $base_config, array $settings): array {
        // Start with base config
        $merged = $base_config;

        // Routine diagnostics: opt-in only (see Support\Log).
        \WPOS\Support\Log::debug('WPOS buildMergedDataSourceConfig', [
            'type' => $type,
            'base_config' => $base_config,
            'ds_post_type' => $settings['ds_post_type'] ?? 'NOT SET',
            'ds_type' => $settings['ds_type'] ?? 'NOT SET',
        ]);

        // Type-specific merging
        switch ($type) {
            case 'posts':
                // Post type (CPT support) - User selection ALWAYS overrides base config
                if (isset($settings['ds_post_type']) && $settings['ds_post_type'] !== '') {
                    $merged['post_type'] = $settings['ds_post_type'];
                } elseif (!isset($merged['post_type'])) {
                    $merged['post_type'] = 'post';
                }

                // Posts data source settings
                if (isset($settings['ds_posts_per_page']) && $settings['ds_posts_per_page'] !== '') {
                    $merged['posts_per_page'] = (int) $settings['ds_posts_per_page'];
                } elseif (!isset($merged['posts_per_page'])) {
                    $merged['posts_per_page'] = 10;
                }

                if (isset($settings['ds_orderby']) && $settings['ds_orderby'] !== '') {
                    $merged['orderby'] = $settings['ds_orderby'];
                } elseif (!isset($merged['orderby'])) {
                    $merged['orderby'] = 'date';
                }

                if (isset($settings['ds_order']) && $settings['ds_order'] !== '') {
                    $merged['order'] = $settings['ds_order'];
                } elseif (!isset($merged['order'])) {
                    $merged['order'] = 'DESC';
                }

                // Taxonomy filter (for CPTs)
                if (isset($settings['ds_taxonomy']) && $settings['ds_taxonomy'] !== '') {
                    $merged['taxonomy'] = sanitize_key($settings['ds_taxonomy']);
                }
                if (isset($settings['ds_terms']) && $settings['ds_terms'] !== '') {
                    $terms = array_map('intval', array_filter(explode(',', $settings['ds_terms'])));
                    if (!empty($terms)) {
                        $merged['terms'] = $terms;
                    }
                }

                // Include/exclude specific posts
                if (isset($settings['ds_include']) && $settings['ds_include'] !== '') {
                    $merged['include'] = $settings['ds_include'];
                }
                if (isset($settings['ds_exclude']) && $settings['ds_exclude'] !== '') {
                    $merged['exclude'] = $settings['ds_exclude'];
                }

                // Meta key for ordering
                if (isset($settings['ds_meta_key']) && $settings['ds_meta_key'] !== '') {
                    $merged['meta_key'] = sanitize_key($settings['ds_meta_key']);
                }

                // Map limit to posts_per_page if set
                if (isset($merged['limit']) && !isset($merged['posts_per_page'])) {
                    $merged['posts_per_page'] = (int) $merged['limit'];
                }
                break;

            case 'terms':
                // Terms data source settings
                if (isset($settings['ds_terms_taxonomy']) && $settings['ds_terms_taxonomy'] !== '') {
                    $merged['taxonomy'] = $settings['ds_terms_taxonomy'];
                } elseif (!isset($merged['taxonomy'])) {
                    $merged['taxonomy'] = 'category';
                }

                // Handle both old and new control names for number
                $number = $settings['ds_terms_number'] ?? $settings['ds_number'] ?? null;
                if ($number !== null && $number !== '') {
                    $merged['number'] = (int) $number;
                } elseif (!isset($merged['number'])) {
                    $merged['number'] = 10;
                }

                if (isset($settings['ds_hide_empty'])) {
                    $merged['hide_empty'] = $settings['ds_hide_empty'] === 'yes';
                }

                if (isset($settings['ds_terms_orderby']) && $settings['ds_terms_orderby'] !== '') {
                    $merged['orderby'] = $settings['ds_terms_orderby'];
                }

                if (isset($settings['ds_terms_parent']) && $settings['ds_terms_parent'] !== '') {
                    $merged['parent'] = (int) $settings['ds_terms_parent'];
                }
                break;

            case 'users':
                // Users data source settings
                $number = $settings['ds_users_number'] ?? $settings['ds_number'] ?? null;
                if ($number !== null && $number !== '') {
                    $merged['number'] = (int) $number;
                } elseif (!isset($merged['number'])) {
                    $merged['number'] = 10;
                }

                if (isset($settings['ds_role']) && $settings['ds_role'] !== '') {
                    $merged['role'] = $settings['ds_role'];
                }

                if (isset($settings['ds_users_orderby']) && $settings['ds_users_orderby'] !== '') {
                    $merged['orderby'] = $settings['ds_users_orderby'];
                }
                break;

            case 'menu':
                // Menu data source settings
                if (isset($settings['ds_menu_id']) && $settings['ds_menu_id'] !== '') {
                    $merged['menu_id'] = $settings['ds_menu_id'];
                    $merged['menu'] = $settings['ds_menu_id']; // Also set 'menu' for compatibility
                }

                if (isset($settings['ds_depth']) && $settings['ds_depth'] !== '') {
                    $merged['depth'] = (int) $settings['ds_depth'];
                } elseif (!isset($merged['depth'])) {
                    $merged['depth'] = 0;
                }
                break;

            case 'rest_api':
                // REST API data source settings
                if (isset($settings['ds_endpoint']) && $settings['ds_endpoint'] !== '') {
                    $merged['endpoint'] = $settings['ds_endpoint'];
                }

                if (isset($settings['ds_rest_method']) && $settings['ds_rest_method'] !== '') {
                    $merged['method'] = $settings['ds_rest_method'];
                }

                if (isset($settings['ds_rest_headers']) && $settings['ds_rest_headers'] !== '') {
                    $headers = json_decode($settings['ds_rest_headers'], true);
                    if (is_array($headers)) {
                        $merged['headers'] = $headers;
                    }
                }
                break;

            case 'repeater':
                // Repeater data source - uses field_name to find items in settings
                if (isset($settings['ds_repeater_field_name']) && $settings['ds_repeater_field_name'] !== '') {
                    $merged['field_name'] = $settings['ds_repeater_field_name'];
                } elseif (!isset($merged['field_name'])) {
                    $merged['field_name'] = 'items';
                }
                break;

            case 'options':
                // Options/ACF data source settings
                if (isset($settings['ds_option_name']) && $settings['ds_option_name'] !== '') {
                    $merged['option_name'] = $settings['ds_option_name'];
                }

                if (isset($settings['ds_acf_group']) && $settings['ds_acf_group'] !== '') {
                    $merged['acf_group'] = $settings['ds_acf_group'];
                }
                break;
        }

        return $merged;
    }

    /**
     * Render an error message (only visible in editor)
     *
     * @param string $message Error message
     */
    protected function renderError(string $message): void {
        // Check if in Elementor editor mode with null safety
        $is_edit_mode = class_exists('\Elementor\Plugin')
            && \Elementor\Plugin::$instance
            && \Elementor\Plugin::$instance->editor
            && \Elementor\Plugin::$instance->editor->is_edit_mode();

        if ($is_edit_mode) {
            printf(
                '<div class="wpc-widget-error ewb-widget-error" style="padding: 20px; background: #f8d7da; border: 1px solid #f5c6cb; color: #721c24; border-radius: 4px;">
                    <strong>%s</strong>: %s
                </div>',
                esc_html__('Widget Error', 'ai-agent-for-wpos'),
                esc_html($message)
            );
            return;
        }

        /* The front end must not show a visitor a stack of red boxes, so it
           shows them nothing — but "nothing" used to mean nothing ANYWHERE,
           and a page that is one widget then renders as a blank white screen
           while the editor renders it perfectly. That pair of symptoms names
           no cause, and the usual conclusion drawn from it is that the
           migration lost the page, which it did not.
           So the failure is still invisible to a visitor and no longer
           invisible to whoever is looking for it: an HTML comment says which
           widget failed and why, and the same line goes to the PHP error log
           for the case where the response is empty enough that nobody thinks
           to read its source. */
        $name = $this->definition ? $this->definition->getName() : 'unknown';

        /* TO WHOEVER CAN ACT ON IT, NOT TO EVERY VISITOR. The comment is
           invisible on screen and perfectly visible in view-source, where it
           would hand a stranger the plugin's name, the widget's slug and the
           state of a database column. Everyone who needs it is either signed in
           with edit rights or running with debug on. */
        if (RenderDiagnostics::operatorIsLooking()) {
            // `-->` inside the message would close the comment early and spill
            // the rest onto the page.
            $safe = str_replace(['-->', '<!--'], ['-- >', '<!-- '], wp_strip_all_tags($message));

            printf(
                "\n<!-- WPOS widget \"%s\" (id %s) rendered nothing: %s -->\n",
                esc_html($name),
                esc_html((string) $this->get_id()),
                esc_html($safe)
            );
        }

        /* ONCE AN HOUR PER WIDGET. What this reports is a widget that will keep
           failing until somebody fixes it, so an unthrottled line here is one
           or two writes per page view for as long as that takes — on a page
           with traffic, a log that fills a disk describing a single fault. The
           permalink lookup is inside the guard for the same reason: it is a
           query, and it is only worth making when there is a line to put it
           in. */
        if (RenderDiagnostics::shouldLog('widget:' . $name)) {
            \error_log(sprintf(
                'WPOS: widget "%s" (element %s) failed to render on %s: %s',
                $name,
                $this->get_id(),
                \is_singular() ? (string) get_permalink() : 'a non-singular request',
                $message
            ));
        }
    }

    /**
     * Render content template (for Elementor editor preview)
     */
    protected function content_template(): void {
        // We use server-side rendering, so no JS template needed
        // The preview will be generated via AJAX
    }
}
