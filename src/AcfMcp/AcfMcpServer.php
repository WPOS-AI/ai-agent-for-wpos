<?php
/**
 * ACF MCP Server Factory
 *
 * Creates and configures the MCP server for ACF operations.
 *
 * @package WPOS\AcfMcp
 */

namespace WPOS\AcfMcp;

defined('ABSPATH') || exit;

use Mcp\Server;
use Mcp\Server\Builder;
use Mcp\Server\Session\FileSessionStore;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Factory for creating configured ACF MCP Server instances
 */
class AcfMcpServer
{
    private static ?Server $instance = null;
    private static ?LoggerInterface $logger = null;

    /**
     * Get or create the ACF MCP server instance.
     */
    public static function getInstance(?LoggerInterface $logger = null): Server
    {
        if (self::$instance === null) {
            self::$logger = $logger ?? new NullLogger();
            self::$instance = self::createServer();
        }
        return self::$instance;
    }

    /**
     * Set the logger for the server.
     */
    public static function setLogger(LoggerInterface $logger): void
    {
        self::$logger = $logger;
    }

    /**
     * Create a new ACF MCP server instance.
     */
    private static function createServer(): Server
    {
        $logger = self::$logger ?? new NullLogger();

        // Use WordPress uploads directory for session storage
        $uploadDir = wp_upload_dir();
        $sessionDir = \WPOS\Core\UploadDirs::resolve((string) $uploadDir['basedir'], 'wpos-acf-sessions');

        return (new Builder())
            ->setServerInfo(
                name: \WPOS\Core\LegacyProtocol::MCP_SERVER_ACF,
                version: '1.0.0',
                description: 'MCP server for managing Advanced Custom Fields (ACF) via AI'
            )
            ->setLogger($logger)
            ->setSession(new FileSessionStore($sessionDir, 3600)) // 1 hour TTL
            ->setDiscovery(
                basePath: dirname(__DIR__, 2),
                scanDirs: ['src/AcfMcp'],
                excludeDirs: ['vendor', 'mcp-php-sdk']
            )
            ->setInstructions(self::getInstructions())
            ->build();
    }

    /**
     * Get the server instructions.
     */
    private static function getInstructions(): string
    {
        return <<<'INSTRUCTIONS'
# WPOS ACF - Advanced Custom Fields Management

This MCP server provides tools for managing Advanced Custom Fields (ACF) in WordPress.

## Prerequisites

- ACF plugin must be installed and activated
- Some features (repeater, flexible_content, clone) require ACF PRO

## Available Tools

### Field Group Management
- `acf_list_field_groups` - List all field groups
- `acf_get_field_group` - Get field group details with all fields
- `acf_create_field_group` - Create new field group with location rules
- `acf_update_field_group` - Update field group settings
- `acf_delete_field_group` - Delete field group and all fields
- `acf_duplicate_field_group` - Copy an existing field group

### Field Management
- `acf_get_field` - Get field details
- `acf_create_field` - Add field to a field group
- `acf_update_field` - Update field settings
- `acf_delete_field` - Remove field from group

### Field Values
- `acf_get_field_value` - Get field value for a post
- `acf_update_field_value` - Set field value for a post
- `acf_get_post_fields` - Get all ACF values for a post
- `acf_get_post_fields_formatted` - Get ACF values with URLs for images, labels for selects
- `acf_delete_field_value` - Remove field value from post

### Bulk Operations (RECOMMENDED)
- `acf_update_fields` - Update MULTIPLE fields in ONE call (30+ fields at once!)
- `acf_set_image` - Upload image from URL and set to ACF image field in one call

### Reference & Search
- `acf_get_field_types` - List all available field types
- `acf_get_location_rules` - Get location rule examples
- `acf_search_by_field` - Find posts by ACF field value

## Field Types

### Basic Fields
- `text` - Single line text
- `textarea` - Multi-line text
- `number` - Numeric with min/max
- `email` - Email validation
- `url` - URL validation
- `password` - Masked input

### Content Fields
- `image` - Image upload/selection
- `file` - File upload/selection
- `wysiwyg` - Rich text editor
- `oembed` - Video/content embed
- `gallery` - Multiple images

### Choice Fields
- `select` - Dropdown
- `checkbox` - Multiple checkboxes
- `radio` - Radio buttons
- `button_group` - Inline buttons
- `true_false` - Boolean toggle

### Relational Fields
- `post_object` - Select post(s)
- `page_link` - Select page URL(s)
- `relationship` - Multi-post selector
- `taxonomy` - Term selector
- `user` - User selector

### Layout Fields (PRO)
- `repeater` - Repeating sub-fields
- `flexible_content` - Flexible layouts
- `group` - Grouped sub-fields
- `clone` - Clone other fields

## Location Rules

Location rules determine where field groups appear in WordPress admin.

### Structure
```json
[
    [
        {"param": "post_type", "operator": "==", "value": "post"}
    ]
]
```

- Outer array: OR groups (any can match)
- Inner array: AND conditions (all must match)

### Common Parameters
- `post_type` - Post type (post, page, custom_type)
- `post_template` - Post template file
- `page_template` - Page template file
- `page_type` - front_page, posts_page, top_level, parent, child
- `post_category` - Category ID or slug
- `taxonomy` - Taxonomy name (for term edit screens)
- `user_form` - User form (all, edit, register)
- `options_page` - Options page slug (PRO)

### Operators
- `==` - Equals
- `!=` - Not equals

## Workflow Examples

### Create a basic text field group
1. `acf_create_field_group` with title and location
2. `acf_create_field` to add fields
3. Fields appear on matching posts/pages

### Add fields to existing group
1. `acf_get_field_group` to get the group key
2. `acf_create_field` with parent_group = key

### Query by field value
1. `acf_search_by_field` with field name and value
2. Returns matching posts

### Get all data for a post
1. `acf_get_post_fields` with post_id
2. Returns all ACF field values

## Best Practices

1. **Use descriptive field names** - snake_case, like `hero_title`
2. **Set good instructions** - Help editors understand each field
3. **Use conditional logic** - Show/hide fields based on values
4. **Group related fields** - Use sections or group field type
5. **Test location rules** - Make sure fields appear where expected

## Notes

- Field groups are stored as custom post type `acf-field-group`
- Fields are stored as custom post type `acf-field`
- Field values are stored in post meta with field name as key
- Some features require ACF PRO (repeater, flexible_content, options pages)
INSTRUCTIONS;
    }

    /**
     * Reset the server instance (useful for testing).
     */
    public static function reset(): void
    {
        self::$instance = null;
        self::$logger = null;
    }

    /**
     * Check if ACF is available.
     */
    public static function isAcfAvailable(): bool
    {
        return function_exists('acf_get_field_groups');
    }
}
