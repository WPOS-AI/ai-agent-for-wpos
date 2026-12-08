<?php
/**
 * MCP Tools for ACF (Advanced Custom Fields) Operations
 *
 * Provides tools for managing ACF field groups, fields, and field values
 * through the Model Context Protocol.
 *
 * @package WPOS\AcfMcp
 */

namespace WPOS\AcfMcp;

defined('ABSPATH') || exit;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Exception\ToolCallException;
use WPOS\Security\MetaKeyGuard;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- ToolCallException messages are caught by the MCP SDK's CallToolHandler and returned as JSON tool-error data, never printed as HTML.

/**
 * MCP Tools for creating and managing ACF field groups and fields
 */
class AcfTools
{
    /**
     * Check if ACF is active
     *
     * @throws ToolCallException if ACF is not active
     */
    private function requireAcf(): void
    {
        if (!function_exists('acf_get_field_groups')) {
            throw new ToolCallException(
                'Advanced Custom Fields (ACF) plugin is not active. Please install and activate ACF to use these tools.'
            );
        }
    }

    /**
     * update_field()/delete_field() with a name ACF does not know writes raw post
     * meta, and the meta table compares keys case-, accent- and padding-insensitively,
     * so a decorated `_order_total` would land on the real row.
     */
    private function assertWritableFieldName(string $name): void
    {
        $refusal = MetaKeyGuard::acfFieldRefusal($name);
        if ($refusal !== null) {
            throw new ToolCallException($refusal);
        }
    }

    // =========================================================================
    // FIELD GROUP TOOLS
    // =========================================================================

    /**
     * List all ACF field groups.
     *
     * @return array List of field groups with their details
     */
    #[McpTool(name: 'acf_list_field_groups', description: 'List all ACF field groups in WordPress')]
    public function listFieldGroups(): array
    {
        $this->requireAcf();

        $groups = acf_get_field_groups();
        $result = [];

        foreach ($groups as $group) {
            $result[] = [
                'ID' => $group['ID'],
                'key' => $group['key'],
                'title' => $group['title'],
                'active' => $group['active'],
                'menu_order' => $group['menu_order'],
                'position' => $group['position'] ?? 'normal',
                'style' => $group['style'] ?? 'default',
                'location' => $this->summarizeLocation($group['location'] ?? []),
            ];
        }

        return [
            'field_groups' => $result,
            'total' => count($result),
        ];
    }

    /**
     * Get detailed information about a specific field group including all fields.
     *
     * @param string $group_id Field group ID or key (e.g., 123 or 'group_abc123')
     * @return array Complete field group data including fields
     */
    #[McpTool(name: 'acf_get_field_group', description: 'Get complete details of an ACF field group including all its fields')]
    public function getFieldGroup(string $group_id): array
    {
        $this->requireAcf();

        // Try by key first, then by ID
        $group = acf_get_field_group($group_id);

        if (!$group) {
            // Try as numeric ID
            if (is_numeric($group_id)) {
                $group = acf_get_field_group((int) $group_id);
            }
        }

        if (!$group) {
            throw new ToolCallException("Field group '{$group_id}' not found.");
        }

        // Get all fields in this group
        $fields = acf_get_fields($group['key']);
        $formattedFields = $this->formatFieldsForOutput($fields ?: []);

        return [
            'ID' => $group['ID'],
            'key' => $group['key'],
            'title' => $group['title'],
            'active' => $group['active'],
            'menu_order' => $group['menu_order'],
            'position' => $group['position'] ?? 'normal',
            'style' => $group['style'] ?? 'default',
            'label_placement' => $group['label_placement'] ?? 'top',
            'instruction_placement' => $group['instruction_placement'] ?? 'label',
            'location' => $group['location'] ?? [],
            'description' => $group['description'] ?? '',
            'fields' => $formattedFields,
            'field_count' => count($formattedFields),
        ];
    }

    /**
     * Create a new ACF field group.
     *
     * @param string $title Human-readable title for the field group
     * @param array $location Location rules array (where the field group should appear)
     * @param string $position Position in the edit screen: 'acf_after_title', 'normal', or 'side'
     * @param string $style Style of the metabox: 'default' or 'seamless'
     * @param string $label_placement Label placement: 'top' or 'left'
     * @param string $instruction_placement Instruction placement: 'label' or 'field'
     * @param int $menu_order Display order (lower = first)
     * @param bool $active Whether the field group is active
     * @param string $description Optional description
     * @return array Created field group details
     */
    #[McpTool(name: 'acf_create_field_group', description: 'Create a new ACF field group with location rules')]
    public function createFieldGroup(
        string $title,
        string|array $location = [],
        string $position = 'normal',
        string $style = 'default',
        string $label_placement = 'top',
        string $instruction_placement = 'label',
        int $menu_order = 0,
        bool $active = true,
        string $description = ''
    ): array {
        $this->requireAcf();

        // Handle location passed as JSON string (common from MCP clients)
        if (is_string($location)) {
            $decoded = json_decode($location, true);
            $location = is_array($decoded) ? $decoded : [];
        }

        // Validate position
        $validPositions = ['acf_after_title', 'normal', 'side'];
        if (!in_array($position, $validPositions, true)) {
            throw new ToolCallException("Invalid position. Valid options: " . implode(', ', $validPositions));
        }

        // Validate style
        $validStyles = ['default', 'seamless'];
        if (!in_array($style, $validStyles, true)) {
            throw new ToolCallException("Invalid style. Valid options: " . implode(', ', $validStyles));
        }

        // Generate a unique key
        $key = 'group_' . uniqid();

        // Default location: show on all posts
        if (empty($location)) {
            $location = [
                [
                    [
                        'param' => 'post_type',
                        'operator' => '==',
                        'value' => 'post',
                    ],
                ],
            ];
        }

        $fieldGroup = [
            'key' => $key,
            'title' => sanitize_text_field($title),
            'fields' => [],
            'location' => $location,
            'menu_order' => $menu_order,
            'position' => $position,
            'style' => $style,
            'label_placement' => $label_placement,
            'instruction_placement' => $instruction_placement,
            'active' => $active,
            'description' => sanitize_textarea_field($description),
        ];

        $result = acf_update_field_group($fieldGroup);

        if (!$result) {
            throw new ToolCallException('Failed to create field group.');
        }

        return [
            'success' => true,
            'message' => "Field group '{$title}' created successfully.",
            'field_group_id' => $result['ID'],
            'key' => $result['key'],
        ];
    }

    /**
     * Update an existing ACF field group.
     *
     * @param string $group_id Field group ID or key
     * @param string|null $title New title (optional)
     * @param array|null $location New location rules (optional)
     * @param string|null $position New position (optional)
     * @param string|null $style New style (optional)
     * @param bool|null $active Active status (optional)
     * @param int|null $menu_order Display order (optional)
     * @return array Update result
     */
    #[McpTool(name: 'acf_update_field_group', description: 'Update an existing ACF field group settings')]
    public function updateFieldGroup(
        string $group_id,
        ?string $title = null,
        string|array|null $location = null,
        ?string $position = null,
        ?string $style = null,
        ?bool $active = null,
        ?int $menu_order = null
    ): array {
        $this->requireAcf();

        // Handle location passed as JSON string (common from MCP clients)
        if (is_string($location)) {
            $decoded = json_decode($location, true);
            $location = is_array($decoded) ? $decoded : null;
        }

        // Get field group with fallback for numeric ID
        $group = acf_get_field_group($group_id);
        if (!$group && is_numeric($group_id)) {
            $group = acf_get_field_group((int) $group_id);
        }
        if (!$group) {
            throw new ToolCallException("Field group '{$group_id}' not found.");
        }

        // Update only provided values
        if ($title !== null) {
            $group['title'] = sanitize_text_field($title);
        }
        if ($location !== null) {
            $group['location'] = $location;
        }
        if ($position !== null) {
            $group['position'] = $position;
        }
        if ($style !== null) {
            $group['style'] = $style;
        }
        if ($active !== null) {
            $group['active'] = $active;
        }
        if ($menu_order !== null) {
            $group['menu_order'] = $menu_order;
        }

        $result = acf_update_field_group($group);

        return [
            'success' => (bool) $result,
            'message' => $result ? 'Field group updated successfully.' : 'Failed to update field group.',
        ];
    }

    /**
     * Delete an ACF field group and all its fields.
     *
     * @param string $group_id Field group ID or key
     * @return array Delete result
     */
    #[McpTool(name: 'acf_delete_field_group', description: 'Permanently delete an ACF field group and all its fields')]
    public function deleteFieldGroup(string $group_id): array
    {
        $this->requireAcf();

        // Get field group with fallback for numeric ID
        $group = acf_get_field_group($group_id);
        if (!$group && is_numeric($group_id)) {
            $group = acf_get_field_group((int) $group_id);
        }
        if (!$group) {
            throw new ToolCallException("Field group '{$group_id}' not found.");
        }

        $title = $group['title'];
        $result = acf_delete_field_group($group['ID']);

        return [
            'success' => (bool) $result,
            'message' => $result
                ? "Field group '{$title}' deleted permanently."
                : 'Failed to delete field group.',
        ];
    }

    /**
     * Duplicate an ACF field group.
     *
     * @param string $group_id Field group ID or key to duplicate
     * @return array New field group details
     */
    #[McpTool(name: 'acf_duplicate_field_group', description: 'Create a copy of an existing ACF field group')]
    public function duplicateFieldGroup(string $group_id): array
    {
        $this->requireAcf();

        // Get field group with fallback for numeric ID
        $group = acf_get_field_group($group_id);
        if (!$group && is_numeric($group_id)) {
            $group = acf_get_field_group((int) $group_id);
        }
        if (!$group) {
            throw new ToolCallException("Field group '{$group_id}' not found.");
        }

        $duplicated = acf_duplicate_field_group($group['ID']);

        if (!$duplicated) {
            throw new ToolCallException('Failed to duplicate field group.');
        }

        return [
            'success' => true,
            'message' => "Field group duplicated as '{$duplicated['title']}'.",
            'new_field_group_id' => $duplicated['ID'],
            'new_key' => $duplicated['key'],
        ];
    }

    // =========================================================================
    // FIELD TOOLS
    // =========================================================================

    /**
     * Create a new field within a field group.
     *
     * @param string $parent_group Field group key or ID where the field will be added
     * @param string $label Human-readable label for the field
     * @param string $name Field name (used to retrieve values, snake_case recommended)
     * @param string $type Field type (text, textarea, image, repeater, etc.)
     * @param array|string $settings Additional field settings (default, placeholder, instructions, etc.)
     * @return array Created field details
     */
    #[McpTool(name: 'acf_create_field', description: 'Create a new field within an ACF field group')]
    public function createField(
        string $parent_group,
        string $label,
        string $name,
        string $type,
        array|string $settings = []
    ): array {
        $this->requireAcf();

        // Handle settings passed as JSON string
        $settings = $this->normalizeSettings($settings);

        // Validate field type
        $validTypes = $this->getValidFieldTypes();
        if (!in_array($type, $validTypes, true)) {
            throw new ToolCallException(
                "Invalid field type '{$type}'. Valid types: " . implode(', ', array_slice($validTypes, 0, 20)) . '...'
            );
        }

        // Get parent group with fallback for numeric ID passed as string
        $group = acf_get_field_group($parent_group);
        if (!$group && is_numeric($parent_group)) {
            $group = acf_get_field_group((int) $parent_group);
        }
        if (!$group) {
            throw new ToolCallException("Field group '{$parent_group}' not found.");
        }

        // Generate unique key
        $key = 'field_' . uniqid();

        // Build field array - merge settings FIRST so our critical keys take precedence
        $field = array_merge($settings, [
            'ID' => 0, // Ensure new field creation
            'key' => $key,
            'label' => sanitize_text_field($label),
            'name' => sanitize_key($name),
            'type' => $type,
            'parent' => $group['ID'], // Use numeric ID for reliable parent linking
        ]);

        $result = acf_update_field($field);

        if (!$result) {
            throw new ToolCallException('Failed to create field.');
        }

        return [
            'success' => true,
            'message' => "Field '{$label}' created successfully.",
            'field_id' => $result['ID'],
            'key' => $result['key'],
            'name' => $result['name'],
            'parent_id' => $group['ID'],
        ];
    }

    /**
     * Update an existing field's settings.
     *
     * @param string $field_id Field ID or key
     * @param string|null $label New label (optional)
     * @param string|null $name New name (optional)
     * @param string|null $type New type (optional - be careful!)
     * @param array|string $settings Additional settings to update
     * @return array Update result
     */
    #[McpTool(name: 'acf_update_field', description: 'Update an existing ACF field settings')]
    public function updateField(
        string $field_id,
        ?string $label = null,
        ?string $name = null,
        ?string $type = null,
        array|string $settings = []
    ): array {
        $this->requireAcf();

        // Handle settings passed as JSON string
        $settings = $this->normalizeSettings($settings);

        // Get field with fallback for numeric ID
        $field = acf_get_field($field_id);
        if (!$field && is_numeric($field_id)) {
            $field = acf_get_field((int) $field_id);
        }
        if (!$field) {
            throw new ToolCallException("Field '{$field_id}' not found.");
        }

        // Preserve critical field identifiers
        $fieldId = $field['ID'];
        $fieldKey = $field['key'];
        $fieldParent = $field['parent'];

        // Merge additional settings first
        $field = array_merge($field, $settings);

        // Update only provided values (these take precedence over settings)
        if ($label !== null) {
            $field['label'] = sanitize_text_field($label);
        }
        if ($name !== null) {
            $field['name'] = sanitize_key($name);
        }
        if ($type !== null) {
            $validTypes = $this->getValidFieldTypes();
            if (!in_array($type, $validTypes, true)) {
                throw new ToolCallException("Invalid field type '{$type}'.");
            }
            $field['type'] = $type;
        }

        // Restore critical identifiers that should never change
        $field['ID'] = $fieldId;
        $field['key'] = $fieldKey;
        $field['parent'] = $fieldParent;

        $result = acf_update_field($field);

        return [
            'success' => (bool) $result,
            'message' => $result ? 'Field updated successfully.' : 'Failed to update field.',
        ];
    }

    /**
     * Delete a field from a field group.
     *
     * @param string $field_id Field ID or key
     * @return array Delete result
     */
    #[McpTool(name: 'acf_delete_field', description: 'Delete a field from an ACF field group')]
    public function deleteField(string $field_id): array
    {
        $this->requireAcf();

        // Get field with fallback for numeric ID
        $field = acf_get_field($field_id);
        if (!$field && is_numeric($field_id)) {
            $field = acf_get_field((int) $field_id);
        }
        if (!$field) {
            throw new ToolCallException("Field '{$field_id}' not found.");
        }

        $label = $field['label'];
        $result = acf_delete_field($field['ID']);

        return [
            'success' => (bool) $result,
            'message' => $result ? "Field '{$label}' deleted." : 'Failed to delete field.',
        ];
    }

    /**
     * Get details of a specific field.
     *
     * @param string $field_id Field ID, key, or name
     * @return array Field details
     */
    #[McpTool(name: 'acf_get_field', description: 'Get details of a specific ACF field')]
    public function getField(string $field_id): array
    {
        $this->requireAcf();

        // Get field with fallback for numeric ID
        $field = acf_get_field($field_id);
        if (!$field && is_numeric($field_id)) {
            $field = acf_get_field((int) $field_id);
        }
        if (!$field) {
            throw new ToolCallException("Field '{$field_id}' not found.");
        }

        return $this->formatSingleField($field);
    }

    // =========================================================================
    // FIELD VALUE TOOLS
    // =========================================================================

    /**
     * Get the value of an ACF field for a specific post.
     *
     * @param string $field_name Field name or key
     * @param int $post_id Post ID (0 for current post, or use 'option' for options page)
     * @param bool $format_value Whether to format the value (default true)
     * @return array Field value and metadata
     */
    #[McpTool(name: 'acf_get_field_value', description: 'Get the value of an ACF field for a specific post')]
    public function getFieldValue(string $field_name, int $post_id = 0, bool $format_value = true): array
    {
        $this->requireAcf();

        // Handle special post IDs
        $postIdParam = $post_id;
        if ($post_id === 0) {
            $postIdParam = get_the_ID() ?: 0;
        }

        $value = get_field($field_name, $postIdParam, $format_value);
        $field = get_field_object($field_name, $postIdParam, $format_value);

        return [
            'field_name' => $field_name,
            'post_id' => $postIdParam,
            'value' => $value,
            'field_type' => $field ? $field['type'] : null,
            'field_label' => $field ? $field['label'] : null,
        ];
    }

    /**
     * Update the value of an ACF field for a specific post.
     *
     * @param string $field_name Field name or key
     * @param mixed $value The new value
     * @param int $post_id Post ID (0 for current post)
     * @return array Update result
     */
    #[McpTool(name: 'acf_update_field_value', description: 'Update the value of an ACF field for a specific post')]
    public function updateFieldValue(string $field_name, mixed $value, int $post_id = 0): array
    {
        $this->requireAcf();

        $postIdParam = $post_id ?: get_the_ID() ?: 0;

        if ($postIdParam === 0) {
            throw new ToolCallException('Cannot determine post ID. Please provide a valid post_id.');
        }

        $this->assertWritableFieldName($field_name);
        $result = update_field($field_name, $value, $postIdParam);

        return [
            'success' => (bool) $result,
            'message' => $result
                ? "Field '{$field_name}' updated for post #{$postIdParam}."
                : "Failed to update field (or value unchanged).",
            'field_name' => $field_name,
            'post_id' => $postIdParam,
        ];
    }

    /**
     * Get all ACF field values for a specific post.
     *
     * @param int $post_id Post ID
     * @param bool $format_values Whether to format values (default true)
     * @return array All field values
     */
    #[McpTool(name: 'acf_get_post_fields', description: 'Get all ACF field values for a specific post')]
    public function getPostFields(int $post_id, bool $format_values = true): array
    {
        $this->requireAcf();

        $post = get_post($post_id);
        if (!$post) {
            throw new ToolCallException("Post #{$post_id} not found.");
        }

        $fields = get_fields($post_id, $format_values);

        return [
            'post_id' => $post_id,
            'post_title' => $post->post_title,
            'post_type' => $post->post_type,
            'fields' => $fields ?: [],
            'field_count' => $fields ? count($fields) : 0,
        ];
    }

    /**
     * Delete an ACF field value for a specific post.
     *
     * @param string $field_name Field name or key
     * @param int $post_id Post ID
     * @return array Delete result
     */
    #[McpTool(name: 'acf_delete_field_value', description: 'Delete an ACF field value for a specific post')]
    public function deleteFieldValue(string $field_name, int $post_id): array
    {
        $this->requireAcf();

        $this->assertWritableFieldName($field_name);
        $result = delete_field($field_name, $post_id);

        return [
            'success' => (bool) $result,
            'message' => $result
                ? "Field value '{$field_name}' deleted from post #{$post_id}."
                : 'Failed to delete field value.',
        ];
    }

    // =========================================================================
    // REFERENCE TOOLS
    // =========================================================================

    /**
     * Get all available ACF field types.
     *
     * @return array List of field types with descriptions
     */
    #[McpTool(name: 'acf_get_field_types', description: 'Get all available ACF field types with descriptions')]
    public function getFieldTypes(): array
    {
        $this->requireAcf();

        $types = [
            // Basic
            'text' => 'Single line text input',
            'textarea' => 'Multi-line text input',
            'number' => 'Numeric input with min/max/step',
            'range' => 'Slider for numeric range',
            'email' => 'Email address input',
            'url' => 'URL input',
            'password' => 'Password input (masked)',

            // Content
            'image' => 'Image upload/selection',
            'file' => 'File upload/selection',
            'wysiwyg' => 'Rich text editor (TinyMCE)',
            'oembed' => 'Embed videos/content via URL',
            'gallery' => 'Multiple image gallery',

            // Choice
            'select' => 'Dropdown select',
            'checkbox' => 'Multiple checkboxes',
            'radio' => 'Radio buttons',
            'button_group' => 'Inline button group',
            'true_false' => 'Toggle/boolean switch',

            // Relational
            'link' => 'URL with title and target',
            'post_object' => 'Select post(s)',
            'page_link' => 'Select page URL(s)',
            'relationship' => 'Select multiple posts with UI',
            'taxonomy' => 'Select taxonomy terms',
            'user' => 'Select user(s)',

            // jQuery
            'google_map' => 'Google Maps location picker',
            'date_picker' => 'Date selection',
            'date_time_picker' => 'Date and time selection',
            'time_picker' => 'Time selection',
            'color_picker' => 'Color selection',

            // Layout
            'message' => 'Display message (no input)',
            'accordion' => 'Collapsible content sections',
            'tab' => 'Tabbed content sections',
            'group' => 'Group of sub-fields',
            'repeater' => 'Repeating set of sub-fields (PRO)',
            'flexible_content' => 'Flexible layout builder (PRO)',
            'clone' => 'Clone fields from other groups (PRO)',
        ];

        return [
            'field_types' => $types,
            'total' => count($types),
            'note' => 'Types marked (PRO) require ACF PRO license',
        ];
    }

    /**
     * Get common location rule examples for field groups.
     *
     * @return array Location rule examples
     */
    #[McpTool(name: 'acf_get_location_rules', description: 'Get examples of ACF location rules for field groups')]
    public function getLocationRules(): array
    {
        return [
            'description' => 'Location rules determine where field groups appear. Use nested arrays for AND/OR logic.',
            'structure' => 'Outer array = OR groups, Inner array = AND conditions',
            'examples' => [
                'all_posts' => [
                    'description' => 'Show on all posts',
                    'rules' => [
                        [
                            ['param' => 'post_type', 'operator' => '==', 'value' => 'post'],
                        ],
                    ],
                ],
                'specific_page' => [
                    'description' => 'Show on a specific page by ID',
                    'rules' => [
                        [
                            ['param' => 'page', 'operator' => '==', 'value' => '123'],
                        ],
                    ],
                ],
                'page_template' => [
                    'description' => 'Show on pages using a specific template',
                    'rules' => [
                        [
                            ['param' => 'page_template', 'operator' => '==', 'value' => 'template-contact.php'],
                        ],
                    ],
                ],
                'custom_post_type' => [
                    'description' => 'Show on a custom post type',
                    'rules' => [
                        [
                            ['param' => 'post_type', 'operator' => '==', 'value' => 'product'],
                        ],
                    ],
                ],
                'taxonomy_term' => [
                    'description' => 'Show when editing a taxonomy term',
                    'rules' => [
                        [
                            ['param' => 'taxonomy', 'operator' => '==', 'value' => 'category'],
                        ],
                    ],
                ],
                'user_profile' => [
                    'description' => 'Show on user profile pages',
                    'rules' => [
                        [
                            ['param' => 'user_form', 'operator' => '==', 'value' => 'all'],
                        ],
                    ],
                ],
                'options_page' => [
                    'description' => 'Show on ACF options page (PRO)',
                    'rules' => [
                        [
                            ['param' => 'options_page', 'operator' => '==', 'value' => 'acf-options'],
                        ],
                    ],
                ],
                'multiple_conditions' => [
                    'description' => 'Show on posts AND specific category (AND logic)',
                    'rules' => [
                        [
                            ['param' => 'post_type', 'operator' => '==', 'value' => 'post'],
                            ['param' => 'post_category', 'operator' => '==', 'value' => 'news'],
                        ],
                    ],
                ],
                'either_or' => [
                    'description' => 'Show on posts OR pages (OR logic)',
                    'rules' => [
                        [
                            ['param' => 'post_type', 'operator' => '==', 'value' => 'post'],
                        ],
                        [
                            ['param' => 'post_type', 'operator' => '==', 'value' => 'page'],
                        ],
                    ],
                ],
            ],
            'available_params' => [
                'post_type', 'post_template', 'post_status', 'post_format', 'post_category', 'post_taxonomy', 'post',
                'page_template', 'page_type', 'page_parent', 'page',
                'current_user', 'current_user_role', 'user_form', 'user_role',
                'taxonomy', 'attachment', 'comment', 'widget', 'nav_menu', 'nav_menu_item',
                'block', 'options_page',
            ],
            'available_operators' => ['==', '!='],
        ];
    }

    /**
     * Search for posts that have a specific ACF field value.
     *
     * @param string $field_name Field name to search
     * @param mixed $value Value to search for
     * @param string $post_type Post type to search (default 'any')
     * @param string $compare Comparison operator: '=', '!=', 'LIKE', 'NOT LIKE', etc.
     * @param int $limit Maximum results (default 20)
     * @return array Matching posts
     */
    #[McpTool(name: 'acf_search_by_field', description: 'Search for posts by ACF field value')]
    public function searchByFieldValue(
        string $field_name,
        mixed $value,
        string $post_type = 'any',
        string $compare = '=',
        int $limit = 20
    ): array {
        $this->requireAcf();

        $args = [
            'post_type' => $post_type,
            'posts_per_page' => min($limit, 100),
            'meta_query' => [
                [
                    'key' => $field_name,
                    'value' => $value,
                    'compare' => $compare,
                ],
            ],
        ];

        $query = new \WP_Query($args);
        $results = [];

        foreach ($query->posts as $post) {
            $results[] = [
                'ID' => $post->ID,
                'title' => $post->post_title,
                'post_type' => $post->post_type,
                'field_value' => get_field($field_name, $post->ID),
                'edit_link' => get_edit_post_link($post->ID, 'raw'),
            ];
        }

        return [
            'field_name' => $field_name,
            'search_value' => $value,
            'compare' => $compare,
            'results' => $results,
            'total_found' => $query->found_posts,
            'returned' => count($results),
        ];
    }

    // =========================================================================
    // POST TYPE TOOLS (ACF 6.1+)
    // =========================================================================

    /**
     * List all ACF-registered custom post types.
     *
     * @return array List of post types
     */
    #[McpTool(name: 'acf_list_post_types', description: 'List all custom post types registered through ACF')]
    public function listPostTypes(): array
    {
        $this->requireAcf();

        if (!function_exists('acf_get_acf_post_types')) {
            throw new ToolCallException('ACF Post Types feature requires ACF 6.1 or higher.');
        }

        $postTypes = acf_get_acf_post_types();
        $result = [];

        foreach ($postTypes as $pt) {
            $result[] = [
                'ID' => $pt['ID'],
                'key' => $pt['key'],
                'post_type' => $pt['post_type'],
                'title' => $pt['title'],
                'singular_name' => $pt['labels']['singular_name'] ?? '',
                'plural_name' => $pt['labels']['name'] ?? '',
                'active' => $pt['active'],
                'public' => $pt['public'],
                'hierarchical' => $pt['hierarchical'],
                'has_archive' => $pt['has_archive'],
                'show_in_rest' => $pt['show_in_rest'],
            ];
        }

        return [
            'post_types' => $result,
            'total' => count($result),
        ];
    }

    /**
     * Get detailed information about an ACF post type.
     *
     * @param string $post_type_id Post type ID, key, or slug
     * @return array Post type details
     */
    #[McpTool(name: 'acf_get_post_type', description: 'Get details of an ACF-registered custom post type')]
    public function getPostType(string $post_type_id): array
    {
        $this->requireAcf();

        if (!function_exists('acf_get_post_type')) {
            throw new ToolCallException('ACF Post Types feature requires ACF 6.1 or higher.');
        }

        // Use helper that supports ID, key, AND slug lookup
        $pt = $this->resolvePostType($post_type_id);

        if (!$pt) {
            throw new ToolCallException("Post type '{$post_type_id}' not found.");
        }

        return [
            'ID' => $pt['ID'],
            'key' => $pt['key'],
            'post_type' => $pt['post_type'],
            'title' => $pt['title'],
            'active' => $pt['active'],
            'labels' => $pt['labels'],
            'description' => $pt['description'] ?? '',
            'public' => $pt['public'],
            'hierarchical' => $pt['hierarchical'],
            'exclude_from_search' => $pt['exclude_from_search'],
            'publicly_queryable' => $pt['publicly_queryable'],
            'show_ui' => $pt['show_ui'],
            'show_in_menu' => $pt['show_in_menu'],
            'show_in_nav_menus' => $pt['show_in_nav_menus'],
            'show_in_rest' => $pt['show_in_rest'],
            'rest_base' => $pt['rest_base'] ?? '',
            'menu_position' => $pt['menu_position'],
            'menu_icon' => $pt['menu_icon'] ?? '',
            'supports' => $pt['supports'] ?? [],
            'taxonomies' => $pt['taxonomies'] ?? [],
            'has_archive' => $pt['has_archive'],
            'rewrite' => $pt['rewrite'] ?? [],
        ];
    }

    /**
     * Create a new custom post type via ACF.
     *
     * @param string $post_type_slug Post type slug (lowercase, no spaces, max 20 chars)
     * @param string $singular_name Singular label (e.g., "Book")
     * @param string $plural_name Plural label (e.g., "Books")
     * @param bool $public Whether publicly accessible
     * @param bool $has_archive Whether to enable archive pages
     * @param bool $hierarchical Whether posts can have parent/child relationships
     * @param array $supports Features to support: title, editor, thumbnail, excerpt, etc.
     * @param string $menu_icon Dashicon class or URL (e.g., 'dashicons-book')
     * @param int|null $menu_position Position in admin menu
     * @param bool $show_in_rest Enable REST API and Gutenberg
     * @return array Created post type details
     */
    #[McpTool(name: 'acf_create_post_type', description: 'Create a new custom post type via ACF')]
    public function createPostType(
        string $post_type_slug,
        string $singular_name,
        string $plural_name,
        bool $public = true,
        bool $has_archive = true,
        bool $hierarchical = false,
        array $supports = ['title', 'editor', 'thumbnail'],
        string $menu_icon = 'dashicons-admin-post',
        ?int $menu_position = null,
        bool $show_in_rest = true
    ): array {
        $this->requireAcf();

        if (!function_exists('acf_update_post_type')) {
            throw new ToolCallException('ACF Post Types feature requires ACF 6.1 or higher.');
        }

        // Validate slug
        $post_type_slug = sanitize_key($post_type_slug);
        if (strlen($post_type_slug) > 20) {
            throw new ToolCallException('Post type slug must be 20 characters or less.');
        }
        if (post_type_exists($post_type_slug)) {
            throw new ToolCallException("Post type '{$post_type_slug}' already exists.");
        }

        // Generate unique key
        $key = 'post_type_' . uniqid();

        $postType = [
            'key' => $key,
            'title' => $plural_name,
            'post_type' => $post_type_slug,
            'active' => true,
            'labels' => [
                'name' => sanitize_text_field($plural_name),
                'singular_name' => sanitize_text_field($singular_name),
                'menu_name' => sanitize_text_field($plural_name),
                /* translators: %s: plural name of the post type or taxonomy. */
                'all_items' => sprintf(__('All %s', 'ai-agent-for-wpos'), $plural_name),
                'add_new' => __('Add New', 'ai-agent-for-wpos'),
                /* translators: %s: singular name of the post type or taxonomy. */
                'add_new_item' => sprintf(__('Add New %s', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: singular name of the post type or taxonomy. */
                'edit_item' => sprintf(__('Edit %s', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: singular name of the post type. */
                'new_item' => sprintf(__('New %s', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: name of the post type or taxonomy. */
                'view_item' => sprintf(__('View %s', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: name of the post type or taxonomy. */
                'view_items' => sprintf(__('View %s', 'ai-agent-for-wpos'), $plural_name),
                /* translators: %s: plural name of the post type or taxonomy. */
                'search_items' => sprintf(__('Search %s', 'ai-agent-for-wpos'), $plural_name),
                /* translators: %s: plural name of the post type or taxonomy. */
                'not_found' => sprintf(__('No %s found', 'ai-agent-for-wpos'), strtolower($plural_name)),
                /* translators: %s: plural name of the post type. */
                'not_found_in_trash' => sprintf(__('No %s found in Trash', 'ai-agent-for-wpos'), strtolower($plural_name)),
            ],
            'public' => $public,
            'hierarchical' => $hierarchical,
            'show_ui' => true,
            'show_in_menu' => true,
            'show_in_nav_menus' => true,
            'show_in_rest' => $show_in_rest,
            'menu_icon' => $menu_icon,
            'menu_position' => $menu_position,
            'supports' => $supports,
            'has_archive' => $has_archive,
        ];

        $result = acf_update_post_type($postType);

        if (!$result || empty($result['ID'])) {
            throw new ToolCallException('Failed to create post type.');
        }

        return [
            'success' => true,
            'message' => "Post type '{$singular_name}' created successfully.",
            'post_type_id' => $result['ID'],
            'key' => $result['key'],
            'slug' => $post_type_slug,
            'note' => 'The post type will be registered on the next page load.',
        ];
    }

    /**
     * Update an existing ACF post type.
     *
     * @param string $post_type_id Post type ID, key, or slug
     * @param string|null $singular_name New singular label
     * @param string|null $plural_name New plural label
     * @param bool|null $public Public visibility
     * @param bool|null $has_archive Enable archives
     * @param array|null $supports Features to support
     * @param string|null $menu_icon Menu icon
     * @param bool|null $active Active status
     * @return array Update result
     */
    #[McpTool(name: 'acf_update_post_type', description: 'Update an ACF-registered custom post type')]
    public function updatePostType(
        string $post_type_id,
        ?string $singular_name = null,
        ?string $plural_name = null,
        ?bool $public = null,
        ?bool $has_archive = null,
        string|array|null $supports = null,
        ?string $menu_icon = null,
        ?bool $active = null
    ): array {
        $this->requireAcf();

        if (!function_exists('acf_get_post_type') || !function_exists('acf_update_post_type')) {
            throw new ToolCallException('ACF Post Types feature requires ACF 6.1 or higher.');
        }

        $pt = $this->resolvePostType($post_type_id);
        if (!$pt) {
            throw new ToolCallException("Post type '{$post_type_id}' not found.");
        }

        // Update provided fields
        if ($singular_name !== null) {
            $pt['labels']['singular_name'] = sanitize_text_field($singular_name);
        }
        if ($plural_name !== null) {
            $pt['labels']['name'] = sanitize_text_field($plural_name);
            $pt['title'] = sanitize_text_field($plural_name);
        }
        if ($public !== null) {
            $pt['public'] = $public;
        }
        if ($has_archive !== null) {
            $pt['has_archive'] = $has_archive;
        }
        if ($supports !== null) {
            if (is_string($supports)) {
                $decoded = json_decode($supports, true);
                $supports = is_array($decoded) ? $decoded : null;
            }
            if ($supports !== null) {
                $pt['supports'] = $supports;
            }
        }
        if ($menu_icon !== null) {
            $pt['menu_icon'] = $menu_icon;
        }
        if ($active !== null) {
            $pt['active'] = $active;
        }

        $result = acf_update_post_type($pt);

        return [
            'success' => (bool) $result,
            'message' => $result ? 'Post type updated successfully.' : 'Failed to update post type.',
        ];
    }

    /**
     * Delete an ACF post type.
     *
     * @param string $post_type_id Post type ID, key, or slug
     * @return array Delete result
     */
    #[McpTool(name: 'acf_delete_post_type', description: 'Delete an ACF-registered custom post type')]
    public function deletePostType(string $post_type_id): array
    {
        $this->requireAcf();

        if (!function_exists('acf_delete_post_type')) {
            throw new ToolCallException('ACF Post Types feature requires ACF 6.1 or higher.');
        }

        $pt = $this->resolvePostType($post_type_id);
        if (!$pt) {
            throw new ToolCallException("Post type '{$post_type_id}' not found.");
        }

        $title = $pt['title'];
        $result = acf_delete_post_type($pt['ID']);

        return [
            'success' => (bool) $result,
            'message' => $result
                ? "Post type '{$title}' deleted."
                : 'Failed to delete post type.',
        ];
    }

    /**
     * Duplicate an ACF post type.
     *
     * @param string $post_type_id Post type ID, key, or slug to duplicate
     * @return array New post type details
     */
    #[McpTool(name: 'acf_duplicate_post_type', description: 'Duplicate an ACF-registered custom post type')]
    public function duplicatePostType(string $post_type_id): array
    {
        $this->requireAcf();

        if (!function_exists('acf_duplicate_post_type')) {
            throw new ToolCallException('ACF Post Types feature requires ACF 6.1 or higher.');
        }

        $pt = $this->resolvePostType($post_type_id);
        if (!$pt) {
            throw new ToolCallException("Post type '{$post_type_id}' not found.");
        }

        $duplicated = acf_duplicate_post_type($pt['ID']);

        if (!$duplicated) {
            throw new ToolCallException('Failed to duplicate post type.');
        }

        return [
            'success' => true,
            'message' => "Post type duplicated as '{$duplicated['title']}'.",
            'new_post_type_id' => $duplicated['ID'],
            'new_key' => $duplicated['key'],
            'new_slug' => $duplicated['post_type'],
        ];
    }

    // =========================================================================
    // TAXONOMY TOOLS (ACF 6.1+)
    // =========================================================================

    /**
     * List all ACF-registered taxonomies.
     *
     * @return array List of taxonomies
     */
    #[McpTool(name: 'acf_list_taxonomies', description: 'List all taxonomies registered through ACF')]
    public function listTaxonomies(): array
    {
        $this->requireAcf();

        if (!function_exists('acf_get_acf_taxonomies')) {
            throw new ToolCallException('ACF Taxonomies feature requires ACF 6.1 or higher.');
        }

        $taxonomies = acf_get_acf_taxonomies();
        $result = [];

        foreach ($taxonomies as $tax) {
            $result[] = [
                'ID' => $tax['ID'],
                'key' => $tax['key'],
                'taxonomy' => $tax['taxonomy'],
                'title' => $tax['title'],
                'singular_name' => $tax['labels']['singular_name'] ?? '',
                'plural_name' => $tax['labels']['name'] ?? '',
                'active' => $tax['active'],
                'public' => $tax['public'],
                'hierarchical' => $tax['hierarchical'],
                'object_type' => $tax['object_type'] ?? [],
            ];
        }

        return [
            'taxonomies' => $result,
            'total' => count($result),
        ];
    }

    /**
     * Get detailed information about an ACF taxonomy.
     *
     * @param string $taxonomy_id Taxonomy ID, key, or slug
     * @return array Taxonomy details
     */
    #[McpTool(name: 'acf_get_taxonomy', description: 'Get details of an ACF-registered taxonomy')]
    public function getTaxonomy(string $taxonomy_id): array
    {
        $this->requireAcf();

        if (!function_exists('acf_get_taxonomy')) {
            throw new ToolCallException('ACF Taxonomies feature requires ACF 6.1 or higher.');
        }

        // Use helper that supports ID, key, AND slug lookup
        $tax = $this->resolveTaxonomy($taxonomy_id);

        if (!$tax) {
            throw new ToolCallException("Taxonomy '{$taxonomy_id}' not found.");
        }

        return [
            'ID' => $tax['ID'],
            'key' => $tax['key'],
            'taxonomy' => $tax['taxonomy'],
            'title' => $tax['title'],
            'active' => $tax['active'],
            'labels' => $tax['labels'],
            'description' => $tax['description'] ?? '',
            'public' => $tax['public'],
            'hierarchical' => $tax['hierarchical'],
            'publicly_queryable' => $tax['publicly_queryable'],
            'show_ui' => $tax['show_ui'],
            'show_in_menu' => $tax['show_in_menu'],
            'show_in_nav_menus' => $tax['show_in_nav_menus'],
            'show_in_rest' => $tax['show_in_rest'],
            'rest_base' => $tax['rest_base'] ?? '',
            'object_type' => $tax['object_type'] ?? [],
            'rewrite' => $tax['rewrite'] ?? [],
        ];
    }

    /**
     * Create a new taxonomy via ACF.
     *
     * @param string $taxonomy_slug Taxonomy slug (lowercase, no spaces, max 32 chars)
     * @param string $singular_name Singular label (e.g., "Genre")
     * @param string $plural_name Plural label (e.g., "Genres")
     * @param array $object_types Post types to attach to (e.g., ['post', 'book'])
     * @param bool $public Whether publicly accessible
     * @param bool $hierarchical Whether terms can have parent/child (like categories vs tags)
     * @param bool $show_in_rest Enable REST API and Gutenberg
     * @return array Created taxonomy details
     */
    #[McpTool(name: 'acf_create_taxonomy', description: 'Create a new taxonomy via ACF')]
    public function createTaxonomy(
        string $taxonomy_slug,
        string $singular_name,
        string $plural_name,
        array $object_types = ['post'],
        bool $public = true,
        bool $hierarchical = true,
        bool $show_in_rest = true
    ): array {
        $this->requireAcf();

        if (!function_exists('acf_update_taxonomy')) {
            throw new ToolCallException('ACF Taxonomies feature requires ACF 6.1 or higher.');
        }

        // Validate slug
        $taxonomy_slug = sanitize_key($taxonomy_slug);
        if (strlen($taxonomy_slug) > 32) {
            throw new ToolCallException('Taxonomy slug must be 32 characters or less.');
        }
        if (taxonomy_exists($taxonomy_slug)) {
            throw new ToolCallException("Taxonomy '{$taxonomy_slug}' already exists.");
        }

        // Generate unique key
        $key = 'taxonomy_' . uniqid();

        $taxonomy = [
            'key' => $key,
            'title' => $plural_name,
            'taxonomy' => $taxonomy_slug,
            'active' => true,
            'object_type' => $object_types,
            'labels' => [
                'name' => sanitize_text_field($plural_name),
                'singular_name' => sanitize_text_field($singular_name),
                'menu_name' => sanitize_text_field($plural_name),
                /* translators: %s: plural name of the post type or taxonomy. */
                'all_items' => sprintf(__('All %s', 'ai-agent-for-wpos'), $plural_name),
                /* translators: %s: singular name of the post type or taxonomy. */
                'edit_item' => sprintf(__('Edit %s', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: name of the post type or taxonomy. */
                'view_item' => sprintf(__('View %s', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: singular taxonomy name. */
                'update_item' => sprintf(__('Update %s', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: singular name of the post type or taxonomy. */
                'add_new_item' => sprintf(__('Add New %s', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: singular taxonomy name. */
                'new_item_name' => sprintf(__('New %s Name', 'ai-agent-for-wpos'), $singular_name),
                /* translators: %s: plural name of the post type or taxonomy. */
                'search_items' => sprintf(__('Search %s', 'ai-agent-for-wpos'), $plural_name),
                /* translators: %s: plural name of the post type or taxonomy. */
                'not_found' => sprintf(__('No %s found', 'ai-agent-for-wpos'), strtolower($plural_name)),
            ],
            'public' => $public,
            'hierarchical' => $hierarchical,
            'show_ui' => true,
            'show_in_menu' => true,
            'show_in_nav_menus' => true,
            'show_in_rest' => $show_in_rest,
        ];

        $result = acf_update_taxonomy($taxonomy);

        if (!$result || empty($result['ID'])) {
            throw new ToolCallException('Failed to create taxonomy.');
        }

        return [
            'success' => true,
            'message' => "Taxonomy '{$singular_name}' created successfully.",
            'taxonomy_id' => $result['ID'],
            'key' => $result['key'],
            'slug' => $taxonomy_slug,
            'note' => 'The taxonomy will be registered on the next page load.',
        ];
    }

    /**
     * Update an existing ACF taxonomy.
     *
     * @param string $taxonomy_id Taxonomy ID, key, or slug
     * @param string|null $singular_name New singular label
     * @param string|null $plural_name New plural label
     * @param array|null $object_types Post types to attach to
     * @param bool|null $public Public visibility
     * @param bool|null $hierarchical Hierarchical structure
     * @param bool|null $active Active status
     * @return array Update result
     */
    #[McpTool(name: 'acf_update_taxonomy', description: 'Update an ACF-registered taxonomy')]
    public function updateTaxonomy(
        string $taxonomy_id,
        ?string $singular_name = null,
        ?string $plural_name = null,
        string|array|null $object_types = null,
        ?bool $public = null,
        ?bool $hierarchical = null,
        ?bool $active = null
    ): array {
        $this->requireAcf();

        if (!function_exists('acf_get_taxonomy') || !function_exists('acf_update_taxonomy')) {
            throw new ToolCallException('ACF Taxonomies feature requires ACF 6.1 or higher.');
        }

        $tax = $this->resolveTaxonomy($taxonomy_id);
        if (!$tax) {
            throw new ToolCallException("Taxonomy '{$taxonomy_id}' not found.");
        }

        // Update provided fields
        if ($singular_name !== null) {
            $tax['labels']['singular_name'] = sanitize_text_field($singular_name);
        }
        if ($plural_name !== null) {
            $tax['labels']['name'] = sanitize_text_field($plural_name);
            $tax['title'] = sanitize_text_field($plural_name);
        }
        if ($object_types !== null) {
            if (is_string($object_types)) {
                $decoded = json_decode($object_types, true);
                $object_types = is_array($decoded) ? $decoded : null;
            }
            if ($object_types !== null) {
                $tax['object_type'] = $object_types;
            }
        }
        if ($public !== null) {
            $tax['public'] = $public;
        }
        if ($hierarchical !== null) {
            $tax['hierarchical'] = $hierarchical;
        }
        if ($active !== null) {
            $tax['active'] = $active;
        }

        $result = acf_update_taxonomy($tax);

        return [
            'success' => (bool) $result,
            'message' => $result ? 'Taxonomy updated successfully.' : 'Failed to update taxonomy.',
        ];
    }

    /**
     * Delete an ACF taxonomy.
     *
     * @param string $taxonomy_id Taxonomy ID, key, or slug
     * @return array Delete result
     */
    #[McpTool(name: 'acf_delete_taxonomy', description: 'Delete an ACF-registered taxonomy')]
    public function deleteTaxonomy(string $taxonomy_id): array
    {
        $this->requireAcf();

        if (!function_exists('acf_delete_taxonomy')) {
            throw new ToolCallException('ACF Taxonomies feature requires ACF 6.1 or higher.');
        }

        $tax = $this->resolveTaxonomy($taxonomy_id);
        if (!$tax) {
            throw new ToolCallException("Taxonomy '{$taxonomy_id}' not found.");
        }

        $title = $tax['title'];
        $result = acf_delete_taxonomy($tax['ID']);

        return [
            'success' => (bool) $result,
            'message' => $result
                ? "Taxonomy '{$title}' deleted."
                : 'Failed to delete taxonomy.',
        ];
    }

    /**
     * Duplicate an ACF taxonomy.
     *
     * @param string $taxonomy_id Taxonomy ID, key, or slug to duplicate
     * @return array New taxonomy details
     */
    #[McpTool(name: 'acf_duplicate_taxonomy', description: 'Duplicate an ACF-registered taxonomy')]
    public function duplicateTaxonomy(string $taxonomy_id): array
    {
        $this->requireAcf();

        if (!function_exists('acf_duplicate_taxonomy')) {
            throw new ToolCallException('ACF Taxonomies feature requires ACF 6.1 or higher.');
        }

        $tax = $this->resolveTaxonomy($taxonomy_id);
        if (!$tax) {
            throw new ToolCallException("Taxonomy '{$taxonomy_id}' not found.");
        }

        $duplicated = acf_duplicate_taxonomy($tax['ID']);

        if (!$duplicated) {
            throw new ToolCallException('Failed to duplicate taxonomy.');
        }

        return [
            'success' => true,
            'message' => "Taxonomy duplicated as '{$duplicated['title']}'.",
            'new_taxonomy_id' => $duplicated['ID'],
            'new_key' => $duplicated['key'],
            'new_slug' => $duplicated['taxonomy'],
        ];
    }

    /**
     * Get reference information for creating post types and taxonomies.
     *
     * @return array Reference information
     */
    #[McpTool(name: 'acf_get_cpt_reference', description: 'Get reference info for creating post types and taxonomies')]
    public function getCptReference(): array
    {
        return [
            'post_type_supports' => [
                'title' => 'Post title field',
                'editor' => 'Content editor (classic or Gutenberg)',
                'thumbnail' => 'Featured image',
                'excerpt' => 'Excerpt field',
                'author' => 'Author selection',
                'trackbacks' => 'Trackbacks/pingbacks',
                'custom-fields' => 'Custom fields metabox',
                'comments' => 'Comments support',
                'revisions' => 'Revision history',
                'page-attributes' => 'Page attributes (menu order, parent)',
                'post-formats' => 'Post format selection',
            ],
            'common_menu_icons' => [
                'dashicons-admin-post' => 'Posts (default)',
                'dashicons-admin-page' => 'Pages',
                'dashicons-admin-media' => 'Media',
                'dashicons-admin-users' => 'Users',
                'dashicons-products' => 'Products',
                'dashicons-portfolio' => 'Portfolio',
                'dashicons-book' => 'Books',
                'dashicons-calendar' => 'Events',
                'dashicons-location' => 'Locations',
                'dashicons-store' => 'Store',
                'dashicons-cart' => 'Cart/Orders',
                'dashicons-testimonial' => 'Testimonials',
                'dashicons-format-gallery' => 'Gallery',
                'dashicons-video-alt3' => 'Videos',
                'dashicons-megaphone' => 'Announcements',
            ],
            'hierarchical_note' => 'Hierarchical = like Pages (parent/child). Non-hierarchical = like Posts (flat).',
            'taxonomy_types' => [
                'hierarchical_true' => 'Like Categories - terms can have parents (tree structure)',
                'hierarchical_false' => 'Like Tags - flat list of terms',
            ],
            'examples' => [
                'book_cpt' => [
                    'slug' => 'book',
                    'singular' => 'Book',
                    'plural' => 'Books',
                    'supports' => ['title', 'editor', 'thumbnail', 'excerpt'],
                    'icon' => 'dashicons-book',
                ],
                'genre_taxonomy' => [
                    'slug' => 'genre',
                    'singular' => 'Genre',
                    'plural' => 'Genres',
                    'object_types' => ['book'],
                    'hierarchical' => true,
                ],
            ],
        ];
    }

    // =========================================================================
    // HELPER METHODS
    // =========================================================================

    /**
     * Normalize settings parameter - handles JSON string or array.
     *
     * @param array|string $settings Settings as array or JSON string
     * @return array Normalized settings array
     */
    private function normalizeSettings(array|string $settings): array
    {
        if (is_array($settings)) {
            return $settings;
        }

        if (is_string($settings) && !empty($settings)) {
            $decoded = json_decode($settings, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    /**
     * Resolve post type by ID, key, or slug.
     *
     * @param string $post_type_id Post type identifier
     * @return array|null Post type data or null if not found
     */
    private function resolvePostType(string $post_type_id): ?array
    {
        if (!function_exists('acf_get_post_type') || !function_exists('acf_get_acf_post_types')) {
            return null;
        }

        // Try direct lookup first (by key)
        $pt = acf_get_post_type($post_type_id);
        if ($pt) {
            return $pt;
        }

        // Try as numeric ID
        if (is_numeric($post_type_id)) {
            $pt = acf_get_post_type((int) $post_type_id);
            if ($pt) {
                return $pt;
            }
        }

        // Try by slug - iterate all post types
        $allPostTypes = acf_get_acf_post_types();
        foreach ($allPostTypes as $pt) {
            if (isset($pt['post_type']) && $pt['post_type'] === $post_type_id) {
                return $pt;
            }
        }

        return null;
    }

    /**
     * Resolve taxonomy by ID, key, or slug.
     *
     * @param string $taxonomy_id Taxonomy identifier
     * @return array|null Taxonomy data or null if not found
     */
    private function resolveTaxonomy(string $taxonomy_id): ?array
    {
        if (!function_exists('acf_get_taxonomy') || !function_exists('acf_get_acf_taxonomies')) {
            return null;
        }

        // Try direct lookup first (by key)
        $tax = acf_get_taxonomy($taxonomy_id);
        if ($tax) {
            return $tax;
        }

        // Try as numeric ID
        if (is_numeric($taxonomy_id)) {
            $tax = acf_get_taxonomy((int) $taxonomy_id);
            if ($tax) {
                return $tax;
            }
        }

        // Try by slug - iterate all taxonomies
        $allTaxonomies = acf_get_acf_taxonomies();
        foreach ($allTaxonomies as $tax) {
            if (isset($tax['taxonomy']) && $tax['taxonomy'] === $taxonomy_id) {
                return $tax;
            }
        }

        return null;
    }

    /**
     * Get valid ACF field types.
     */
    private function getValidFieldTypes(): array
    {
        return [
            'text', 'textarea', 'number', 'range', 'email', 'url', 'password',
            'image', 'file', 'wysiwyg', 'oembed', 'gallery',
            'select', 'checkbox', 'radio', 'button_group', 'true_false',
            'link', 'post_object', 'page_link', 'relationship', 'taxonomy', 'user',
            'google_map', 'date_picker', 'date_time_picker', 'time_picker', 'color_picker',
            'message', 'accordion', 'tab', 'group', 'repeater', 'flexible_content', 'clone',
        ];
    }

    /**
     * Format fields for output.
     */
    private function formatFieldsForOutput(array $fields): array
    {
        $formatted = [];
        foreach ($fields as $field) {
            $formatted[] = $this->formatSingleField($field);
        }
        return $formatted;
    }

    /**
     * Format a single field for output.
     */
    private function formatSingleField(array $field): array
    {
        $output = [
            'ID' => $field['ID'] ?? null,
            'key' => $field['key'] ?? null,
            'label' => $field['label'] ?? null,
            'name' => $field['name'] ?? null,
            'type' => $field['type'] ?? null,
            'instructions' => $field['instructions'] ?? '',
            'required' => $field['required'] ?? false,
            'default_value' => $field['default_value'] ?? null,
        ];

        // Add type-specific settings
        switch ($field['type'] ?? '') {
            case 'text':
            case 'textarea':
                $output['placeholder'] = $field['placeholder'] ?? '';
                $output['maxlength'] = $field['maxlength'] ?? '';
                break;

            case 'number':
            case 'range':
                $output['min'] = $field['min'] ?? '';
                $output['max'] = $field['max'] ?? '';
                $output['step'] = $field['step'] ?? '';
                break;

            case 'select':
            case 'checkbox':
            case 'radio':
            case 'button_group':
                $output['choices'] = $field['choices'] ?? [];
                $output['allow_null'] = $field['allow_null'] ?? false;
                $output['multiple'] = $field['multiple'] ?? false;
                break;

            case 'image':
            case 'file':
            case 'gallery':
                $output['return_format'] = $field['return_format'] ?? 'array';
                $output['preview_size'] = $field['preview_size'] ?? 'thumbnail';
                $output['library'] = $field['library'] ?? 'all';
                break;

            case 'repeater':
                $output['sub_fields'] = $this->formatFieldsForOutput($field['sub_fields'] ?? []);
                $output['min'] = $field['min'] ?? '';
                $output['max'] = $field['max'] ?? '';
                $output['layout'] = $field['layout'] ?? 'table';
                break;

            case 'group':
                $output['sub_fields'] = $this->formatFieldsForOutput($field['sub_fields'] ?? []);
                $output['layout'] = $field['layout'] ?? 'block';
                break;

            case 'flexible_content':
                $output['layouts'] = $field['layouts'] ?? [];
                $output['min'] = $field['min'] ?? '';
                $output['max'] = $field['max'] ?? '';
                break;

            case 'relationship':
            case 'post_object':
                $output['post_type'] = $field['post_type'] ?? [];
                $output['taxonomy'] = $field['taxonomy'] ?? [];
                $output['filters'] = $field['filters'] ?? [];
                $output['return_format'] = $field['return_format'] ?? 'object';
                break;

            case 'taxonomy':
                $output['taxonomy'] = $field['taxonomy'] ?? 'category';
                $output['field_type'] = $field['field_type'] ?? 'checkbox';
                $output['return_format'] = $field['return_format'] ?? 'id';
                break;
        }

        // Add conditional logic if present
        if (!empty($field['conditional_logic'])) {
            $output['conditional_logic'] = $field['conditional_logic'];
        }

        return $output;
    }

    /**
     * Summarize location rules for listing.
     */
    private function summarizeLocation(array $location): array
    {
        $summary = [];
        foreach ($location as $group) {
            $conditions = [];
            foreach ($group as $rule) {
                $conditions[] = "{$rule['param']} {$rule['operator']} {$rule['value']}";
            }
            $summary[] = implode(' AND ', $conditions);
        }
        return $summary;
    }

    // =========================================================================
    // BULK OPERATIONS
    // =========================================================================

    /**
     * Update multiple ACF field values for a post in a single call.
     * This is much more efficient than calling acf_update_field_value multiple times.
     *
     * @param int $post_id Post ID
     * @param array $fields Associative array of field_name => value pairs
     * @return array Update results for each field
     */
    #[McpTool(name: 'acf_update_fields', description: 'Update multiple ACF field values for a post in one call. Pass fields as {"field_name": value, ...}')]
    public function updateFields(int $post_id, string|array $fields): array
    {
        $this->requireAcf();

        if (is_string($fields)) {
            $decoded = json_decode($fields, true);
            $fields = is_array($decoded) ? $decoded : [];
        }

        if ($post_id <= 0) {
            throw new ToolCallException('Invalid post_id. Please provide a valid post ID.');
        }

        $post = get_post($post_id);
        if (!$post) {
            throw new ToolCallException("Post #{$post_id} not found.");
        }

        if (empty($fields)) {
            throw new ToolCallException('No fields provided. Pass fields as {"field_name": value, ...}');
        }

        $results = [];
        $successCount = 0;
        $failCount = 0;

        foreach ($fields as $fieldName => $value) {
            if (MetaKeyGuard::acfFieldRefusal((string) $fieldName) !== null) {
                // Not a field name ACF would resolve: it would be written as raw post meta.
                $results[$fieldName] = ['success' => false, 'error' => MetaKeyGuard::acfFieldRefusal((string) $fieldName)];
                $failCount++;
                continue;
            }
            $result = update_field($fieldName, $value, $post_id);
            $success = (bool) $result;

            $results[$fieldName] = [
                'success' => $success,
                'value_type' => gettype($value),
            ];

            if ($success) {
                $successCount++;
            } else {
                $failCount++;
            }
        }

        return [
            'post_id' => $post_id,
            'post_title' => $post->post_title,
            'total_fields' => count($fields),
            'success_count' => $successCount,
            'fail_count' => $failCount,
            'results' => $results,
            'message' => $failCount === 0
                ? "All {$successCount} fields updated successfully."
                : "{$successCount} fields updated, {$failCount} failed.",
        ];
    }

    /**
     * Upload an image from URL and set it to an ACF image field.
     * Handles download, media library upload, and field assignment in one call.
     *
     * @param int $post_id Post ID
     * @param string $field_name ACF field name
     * @param string $image_url URL of the image to upload
     * @param string $title Optional title for the media item
     * @param string $alt Optional alt text for the image
     * @return array Upload and field update result
     */
    #[McpTool(name: 'acf_set_image', description: 'Upload an image from URL and set it to an ACF image field in one call')]
    public function setImage(
        int $post_id,
        string $field_name,
        string $image_url,
        string $title = '',
        string $alt = ''
    ): array {
        $this->requireAcf();

        if ($post_id <= 0) {
            throw new ToolCallException('Invalid post_id.');
        }

        $post = get_post($post_id);
        if (!$post) {
            throw new ToolCallException("Post #{$post_id} not found.");
        }

        // Validate URL
        if (!filter_var($image_url, FILTER_VALIDATE_URL)) {
            throw new ToolCallException('Invalid image URL provided.');
        }

        // Download the image
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        // Download to temp file
        $tempFile = download_url($image_url, 30);

        if (is_wp_error($tempFile)) {
            throw new ToolCallException('Failed to download image: ' . $tempFile->get_error_message());
        }

        // Get filename from URL
        $urlPath = wp_parse_url($image_url, PHP_URL_PATH);
        $filename = basename($urlPath);

        // If no extension, try to detect from content
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        if (empty($ext)) {
            $mimeType = mime_content_type($tempFile);
            $mimeToExt = [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/gif' => 'gif',
                'image/webp' => 'webp',
            ];
            $ext = $mimeToExt[$mimeType] ?? 'jpg';
            $filename .= '.' . $ext;
        }

        // Cap the filename length. WordPress never truncates, so a long remote
        // basename (e.g. a Stitch/Google `.../aida/<token>` URL ~290 chars)
        // makes core's copy into wp-content/uploads fail with ENAMETOOLONG,
        // surfacing as the misleading "could not be moved to …" error.
        $safeName = sanitize_file_name($filename);
        $nameExt = pathinfo($safeName, PATHINFO_EXTENSION);
        $nameBase = ($nameExt !== '') ? substr($safeName, 0, -(strlen($nameExt) + 1)) : $safeName;
        if (strlen($nameBase) > 80) {
            $nameBase = substr($nameBase, 0, 71) . '-' . substr(md5($safeName), 0, 8);
            $safeName = ($nameExt !== '') ? $nameBase . '.' . $nameExt : $nameBase;
        }

        $fileArray = [
            'name' => $safeName,
            'tmp_name' => $tempFile,
        ];

        // Upload to media library
        $attachmentId = media_handle_sideload($fileArray, $post_id, $title ?: $filename);

        // Clean up temp file
        wp_delete_file($tempFile);

        if (is_wp_error($attachmentId)) {
            throw new ToolCallException('Failed to upload image: ' . $attachmentId->get_error_message());
        }

        // Set alt text if provided
        if ($alt) {
            update_post_meta($attachmentId, '_wp_attachment_image_alt', sanitize_text_field($alt));
        }

        // Set title if provided
        if ($title) {
            wp_update_post([
                'ID' => $attachmentId,
                'post_title' => sanitize_text_field($title),
            ]);
        }

        // Update the ACF field with the attachment ID
        $this->assertWritableFieldName($field_name);
        $result = update_field($field_name, $attachmentId, $post_id);

        // Get the uploaded image URL
        $imageUrl = wp_get_attachment_url($attachmentId);

        return [
            'success' => (bool) $result,
            'post_id' => $post_id,
            'field_name' => $field_name,
            'attachment_id' => $attachmentId,
            'image_url' => $imageUrl,
            'message' => $result
                ? "Image uploaded and set to field '{$field_name}'."
                : "Image uploaded (ID: {$attachmentId}) but failed to set field.",
        ];
    }

    /**
     * Get all ACF field values for a post with both raw and formatted values.
     * Formatted values include resolved URLs for images, labels for selects, etc.
     *
     * @param int $post_id Post ID
     * @return array All field values in both raw and formatted forms
     */
    #[McpTool(name: 'acf_get_post_fields_formatted', description: 'Get all ACF fields with both raw and formatted values (URLs for images, labels for selects)')]
    public function getPostFieldsFormatted(int $post_id): array
    {
        $this->requireAcf();

        $post = get_post($post_id);
        if (!$post) {
            throw new ToolCallException("Post #{$post_id} not found.");
        }

        // Get field objects to understand types
        $fieldObjects = get_field_objects($post_id);

        if (!$fieldObjects) {
            return [
                'post_id' => $post_id,
                'post_title' => $post->post_title,
                'post_type' => $post->post_type,
                'fields' => [],
                'formatted' => [],
                'field_count' => 0,
            ];
        }

        $raw = [];
        $formatted = [];

        foreach ($fieldObjects as $fieldName => $fieldObj) {
            // Raw value (unformatted)
            $rawValue = get_field($fieldName, $post_id, false);
            $raw[$fieldName] = $rawValue;

            // Formatted value (with ACF formatting)
            $formattedValue = get_field($fieldName, $post_id, true);

            // Further format based on type
            $type = $fieldObj['type'] ?? 'text';

            switch ($type) {
                case 'image':
                    // Return URL if it's an array or ID
                    if (is_array($formattedValue) && isset($formattedValue['url'])) {
                        $formatted[$fieldName] = $formattedValue['url'];
                    } elseif (is_numeric($formattedValue)) {
                        $formatted[$fieldName] = wp_get_attachment_url($formattedValue);
                    } else {
                        $formatted[$fieldName] = $formattedValue;
                    }
                    break;

                case 'file':
                    if (is_array($formattedValue) && isset($formattedValue['url'])) {
                        $formatted[$fieldName] = $formattedValue['url'];
                    } elseif (is_numeric($formattedValue)) {
                        $formatted[$fieldName] = wp_get_attachment_url($formattedValue);
                    } else {
                        $formatted[$fieldName] = $formattedValue;
                    }
                    break;

                case 'gallery':
                    $urls = [];
                    if (is_array($formattedValue)) {
                        foreach ($formattedValue as $img) {
                            if (is_array($img) && isset($img['url'])) {
                                $urls[] = $img['url'];
                            } elseif (is_numeric($img)) {
                                $urls[] = wp_get_attachment_url($img);
                            }
                        }
                    }
                    $formatted[$fieldName] = $urls;
                    break;

                case 'select':
                case 'radio':
                case 'button_group':
                    // Return label if choices are available
                    $choices = $fieldObj['choices'] ?? [];
                    if (is_array($formattedValue)) {
                        $labels = [];
                        foreach ($formattedValue as $val) {
                            $labels[] = $choices[$val] ?? $val;
                        }
                        $formatted[$fieldName] = $labels;
                    } else {
                        $formatted[$fieldName] = $choices[$formattedValue] ?? $formattedValue;
                    }
                    break;

                case 'post_object':
                case 'relationship':
                    // Return post titles/IDs
                    if (is_array($formattedValue)) {
                        $posts = [];
                        foreach ($formattedValue as $p) {
                            if (is_object($p)) {
                                $posts[] = ['id' => $p->ID, 'title' => $p->post_title];
                            } elseif (is_numeric($p)) {
                                $postObj = get_post($p);
                                $posts[] = ['id' => $p, 'title' => $postObj ? $postObj->post_title : ''];
                            }
                        }
                        $formatted[$fieldName] = $posts;
                    } elseif (is_object($formattedValue)) {
                        $formatted[$fieldName] = ['id' => $formattedValue->ID, 'title' => $formattedValue->post_title];
                    } else {
                        $formatted[$fieldName] = $formattedValue;
                    }
                    break;

                case 'taxonomy':
                    // Return term names
                    if (is_array($formattedValue)) {
                        $terms = [];
                        foreach ($formattedValue as $term) {
                            if (is_object($term)) {
                                $terms[] = ['id' => $term->term_id, 'name' => $term->name];
                            } elseif (is_numeric($term)) {
                                $termObj = get_term($term);
                                $terms[] = ['id' => $term, 'name' => $termObj ? $termObj->name : ''];
                            }
                        }
                        $formatted[$fieldName] = $terms;
                    } elseif (is_object($formattedValue)) {
                        $formatted[$fieldName] = ['id' => $formattedValue->term_id, 'name' => $formattedValue->name];
                    } else {
                        $formatted[$fieldName] = $formattedValue;
                    }
                    break;

                case 'user':
                    if (is_array($formattedValue)) {
                        $users = [];
                        foreach ($formattedValue as $user) {
                            if (is_object($user)) {
                                $users[] = ['id' => $user->ID, 'name' => $user->display_name];
                            }
                        }
                        $formatted[$fieldName] = $users;
                    } elseif (is_object($formattedValue)) {
                        $formatted[$fieldName] = ['id' => $formattedValue->ID, 'name' => $formattedValue->display_name];
                    } else {
                        $formatted[$fieldName] = $formattedValue;
                    }
                    break;

                default:
                    $formatted[$fieldName] = $formattedValue;
                    break;
            }
        }

        return [
            'post_id' => $post_id,
            'post_title' => $post->post_title,
            'post_type' => $post->post_type,
            'fields' => $raw,
            'formatted' => $formatted,
            'field_count' => count($raw),
        ];
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
