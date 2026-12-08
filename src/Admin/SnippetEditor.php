<?php
/**
 * Snippet Editor Admin Page
 *
 * @package WPOS
 */

namespace WPOS\Admin;

defined('ABSPATH') || exit;

use WPOS\Core\Edition;
use WPOS\Core\Plugin;
use WPOS\Database\SnippetRepository;
use WPOS\Snippet\SnippetHooks;

/**
 * Renders the snippet editor admin page
 */
class SnippetEditor {

    /**
     * Snippet repository
     */
    private SnippetRepository $repository;

    /**
     * Current snippet data
     */
    private ?array $snippet = null;

    /**
     * Constructor
     */
    public function __construct() {
        $this->repository = Plugin::instance()->get(SnippetRepository::class);
    }

    /**
     * Render the snippet editor page
     */
    public function render(): void {
        // Check for existing snippet
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only operation
        $snippet_id = isset($_GET['snippet_id']) ? absint($_GET['snippet_id']) : 0;

        if ($snippet_id > 0) {
            $this->snippet = $this->repository->getById($snippet_id);
            if (!$this->snippet) {
                wp_die(esc_html__('Snippet not found.', 'ai-agent-for-wpos'));
            }
        }

        // The free edition runs no PHP (decision D3): PHP snippets can be listed,
        // toggled and deleted from the list, but not created or edited here.
        $php_allowed = Edition::allows('php_exec');
        if (!$php_allowed && !empty($this->snippet) && ($this->snippet['language'] ?? 'php') === 'php') {
            ?>
            <div class="wrap ewb-admin-wrap">
                <h1><?php esc_html_e('Edit Snippet', 'ai-agent-for-wpos'); ?></h1>
                <div class="notice notice-error"><p><?php esc_html_e('PHP snippets are not available in this edition. You can still switch this snippet off or delete it from the snippet list.', 'ai-agent-for-wpos'); ?></p></div>
                <p><a href="<?php echo esc_url(AdminMenu::getSnippetListUrl()); ?>" class="button"><?php esc_html_e('Back to Snippets', 'ai-agent-for-wpos'); ?></a></p>
            </div>
            <?php
            return;
        }
        $default_language = $php_allowed ? 'php' : 'javascript';

        $is_new = empty($this->snippet);
        $available_hooks = SnippetHooks::getAvailableHooks();
        ?>
        <div class="wrap ewb-admin-wrap ewb-snippet-editor-wrap">
            <h1 class="wp-heading-inline">
                <?php echo $is_new ? esc_html__('Add New Snippet', 'ai-agent-for-wpos') : esc_html__('Edit Snippet', 'ai-agent-for-wpos'); ?>
            </h1>
            <a href="<?php echo esc_url(AdminMenu::getSnippetListUrl()); ?>" class="page-title-action">
                <?php esc_html_e('Back to Snippets', 'ai-agent-for-wpos'); ?>
            </a>
            <hr class="wp-header-end">

            <div id="ewb-snippet-notices"></div>

            <form id="ewb-snippet-form" class="ewb-snippet-form" method="post">
                <?php wp_nonce_field('ewb_snippet_save', 'ewb_snippet_nonce'); ?>
                <input type="hidden" name="snippet_id" value="<?php echo esc_attr($snippet_id); ?>">

                <div class="ewb-snippet-editor-layout">
                    <!-- Main Content -->
                    <div class="ewb-snippet-main">
                        <!-- Title -->
                        <div class="ewb-field-group">
                            <label for="snippet-title"><?php esc_html_e('Title', 'ai-agent-for-wpos'); ?></label>
                            <input type="text" id="snippet-title" name="title"
                                   value="<?php echo esc_attr($this->snippet['title'] ?? ''); ?>"
                                   placeholder="<?php esc_attr_e('My Custom Snippet', 'ai-agent-for-wpos'); ?>"
                                   class="large-text" required>
                        </div>

                        <!-- Name (slug) -->
                        <div class="ewb-field-group">
                            <label for="snippet-name"><?php esc_html_e('Name (Identifier)', 'ai-agent-for-wpos'); ?></label>
                            <input type="text" id="snippet-name" name="name"
                                   value="<?php echo esc_attr($this->snippet['name'] ?? ''); ?>"
                                   placeholder="<?php esc_attr_e('my_custom_snippet', 'ai-agent-for-wpos'); ?>"
                                   class="regular-text" pattern="[a-z0-9_]+" required
                                   <?php echo !$is_new ? 'readonly' : ''; ?>>
                            <p class="description"><?php esc_html_e('Unique identifier (lowercase, underscores only). Cannot be changed after creation.', 'ai-agent-for-wpos'); ?></p>
                        </div>

                        <!-- Description -->
                        <div class="ewb-field-group">
                            <label for="snippet-description"><?php esc_html_e('Description', 'ai-agent-for-wpos'); ?></label>
                            <textarea id="snippet-description" name="description" rows="2" class="large-text"
                                      placeholder="<?php esc_attr_e('Brief description of what this snippet does...', 'ai-agent-for-wpos'); ?>"><?php echo esc_textarea($this->snippet['description'] ?? ''); ?></textarea>
                        </div>

                        <!-- Code Editor -->
                        <div class="ewb-field-group ewb-code-editor-group">
                            <div class="ewb-code-editor-header">
                                <label><?php esc_html_e('Code', 'ai-agent-for-wpos'); ?></label>
                                <div class="ewb-code-actions">
                                    <button type="button" id="ewb-validate-code" class="button button-small">
                                        <span class="dashicons dashicons-yes-alt"></span>
                                        <?php esc_html_e('Validate', 'ai-agent-for-wpos'); ?>
                                    </button>
                                    <button type="button" id="ewb-format-code" class="button button-small">
                                        <span class="dashicons dashicons-editor-code"></span>
                                        <?php esc_html_e('Format', 'ai-agent-for-wpos'); ?>
                                    </button>
                                </div>
                            </div>
                            <div id="ewb-monaco-editor" class="ewb-monaco-container"></div>
                            <textarea id="snippet-code" name="code" style="display:none;"><?php echo esc_textarea($this->snippet['code'] ?? ''); ?></textarea>
                        </div>

                        <!-- Validation Results -->
                        <div id="ewb-validation-results" class="ewb-validation-results" style="display:none;">
                            <div class="ewb-validation-header">
                                <span class="ewb-validation-icon"></span>
                                <span class="ewb-validation-title"></span>
                            </div>
                            <div class="ewb-validation-messages"></div>
                        </div>
                    </div>

                    <!-- Sidebar -->
                    <div class="ewb-snippet-sidebar">
                        <!-- Save Box -->
                        <div class="ewb-sidebar-box ewb-save-box">
                            <h3><?php esc_html_e('Save', 'ai-agent-for-wpos'); ?></h3>
                            <div class="ewb-box-content">
                                <div class="ewb-status-row">
                                    <label>
                                        <input type="checkbox" name="is_active" value="1"
                                               <?php checked(!empty($this->snippet['is_active'])); ?>>
                                        <?php esc_html_e('Active', 'ai-agent-for-wpos'); ?>
                                    </label>
                                </div>

                                <?php if (!$is_new && !empty($this->snippet['error_count'])): ?>
                                <div class="ewb-error-info">
                                    <span class="dashicons dashicons-warning" style="color:#dc3232;"></span>
                                    <?php
                                    printf(
                                        /* translators: %d: number of errors. */
                                        esc_html__('%d errors recorded', 'ai-agent-for-wpos'),
                                        intval($this->snippet['error_count'])
                                    );
                                    ?>
                                    <button type="button" id="ewb-clear-errors" class="button button-link">
                                        <?php esc_html_e('Clear', 'ai-agent-for-wpos'); ?>
                                    </button>
                                </div>
                                <?php endif; ?>

                                <div class="ewb-save-actions">
                                    <button type="submit" class="button button-primary button-large" id="ewb-save-snippet">
                                        <?php echo $is_new ? esc_html__('Create Snippet', 'ai-agent-for-wpos') : esc_html__('Update Snippet', 'ai-agent-for-wpos'); ?>
                                    </button>
                                    <?php if (!$is_new): ?>
                                    <button type="button" class="button button-link-delete" id="ewb-delete-snippet">
                                        <?php esc_html_e('Delete', 'ai-agent-for-wpos'); ?>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <!-- Language Box -->
                        <div class="ewb-sidebar-box">
                            <h3><?php esc_html_e('Language', 'ai-agent-for-wpos'); ?></h3>
                            <div class="ewb-box-content">
                                <div class="ewb-language-selector">
                                    <?php
                                    $current_language = $this->snippet['language'] ?? $default_language;
                                    $languages = [
                                        'php' => ['label' => 'PHP', 'icon' => 'dashicons-editor-code'],
                                        'javascript' => ['label' => 'JavaScript', 'icon' => 'dashicons-media-code'],
                                        'css' => ['label' => 'CSS', 'icon' => 'dashicons-admin-appearance'],
                                    ];
                                    if (!$php_allowed) {
                                        unset($languages['php']);
                                    }
                                    foreach ($languages as $lang => $info):
                                    ?>
                                    <label class="ewb-language-option <?php echo $current_language === $lang ? 'selected' : ''; ?>">
                                        <input type="radio" name="language" value="<?php echo esc_attr($lang); ?>"
                                               <?php checked($current_language, $lang); ?>>
                                        <span class="dashicons <?php echo esc_attr($info['icon']); ?>"></span>
                                        <?php echo esc_html($info['label']); ?>
                                    </label>
                                    <?php endforeach; ?>
                                </div>
                                <p class="description" id="ewb-language-note">
                                    <?php if ($php_allowed) : ?>
                                    <?php esc_html_e('PHP code is validated for dangerous functions before saving.', 'ai-agent-for-wpos'); ?>
                                    <?php endif; ?>
                                </p>
                            </div>
                        </div>

                        <!-- Execution Box -->
                        <div class="ewb-sidebar-box">
                            <h3><?php esc_html_e('Execution', 'ai-agent-for-wpos'); ?></h3>
                            <div class="ewb-box-content">
                                <div class="ewb-field-group">
                                    <label for="execution-type"><?php esc_html_e('Type', 'ai-agent-for-wpos'); ?></label>
                                    <select id="execution-type" name="execution_type">
                                        <?php
                                        $current_type = $this->snippet['execution_type'] ?? 'shortcode';
                                        $types = [
                                            'global' => __('Global (WordPress Hook)', 'ai-agent-for-wpos'),
                                            'shortcode' => __('Shortcode', 'ai-agent-for-wpos'),
                                            'manual' => __('Manual (API Only)', 'ai-agent-for-wpos'),
                                        ];
                                        foreach ($types as $type => $label):
                                        ?>
                                        <option value="<?php echo esc_attr($type); ?>" <?php selected($current_type, $type); ?>>
                                            <?php echo esc_html($label); ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <!-- Hook Settings (shown for global type) -->
                                <div id="ewb-hook-settings" class="ewb-conditional-fields" style="<?php echo $current_type !== 'global' ? 'display:none;' : ''; ?>">
                                    <div class="ewb-field-group">
                                        <label for="hook-name"><?php esc_html_e('WordPress Hook', 'ai-agent-for-wpos'); ?></label>
                                        <select id="hook-name" name="hook_name">
                                            <option value=""><?php esc_html_e('-- Select Hook --', 'ai-agent-for-wpos'); ?></option>
                                            <?php
                                            $current_hook = $this->snippet['hook_name'] ?? '';
                                            foreach ($available_hooks as $category => $hooks):
                                            ?>
                                            <optgroup label="<?php echo esc_attr($category); ?>">
                                                <?php foreach ($hooks as $hook => $desc): ?>
                                                <option value="<?php echo esc_attr($hook); ?>" <?php selected($current_hook, $hook); ?>>
                                                    <?php echo esc_html($hook); ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </optgroup>
                                            <?php endforeach; ?>
                                        </select>
                                        <p class="description" id="ewb-hook-description"></p>
                                    </div>

                                    <div class="ewb-field-group">
                                        <label for="hook-priority"><?php esc_html_e('Priority', 'ai-agent-for-wpos'); ?></label>
                                        <input type="number" id="hook-priority" name="hook_priority"
                                               value="<?php echo esc_attr($this->snippet['hook_priority'] ?? 10); ?>"
                                               min="1" max="999" class="small-text">
                                        <p class="description"><?php esc_html_e('Lower = runs earlier (default: 10)', 'ai-agent-for-wpos'); ?></p>
                                    </div>
                                </div>

                                <!-- Shortcode Info (shown for shortcode type) -->
                                <div id="ewb-shortcode-info" class="ewb-conditional-fields" style="<?php echo $current_type !== 'shortcode' ? 'display:none;' : ''; ?>">
                                    <div class="ewb-info-box">
                                        <strong><?php esc_html_e('Shortcode Usage:', 'ai-agent-for-wpos'); ?></strong>
                                        <?php if (!$is_new): ?>
                                        <code>[wpos_snippet id="<?php echo esc_attr($snippet_id); ?>"]</code>
                                        <br>
                                        <code>[wpos_snippet name="<?php echo esc_attr($this->snippet['name'] ?? ''); ?>"]</code>
                                        <?php else: ?>
                                        <p class="description"><?php esc_html_e('Shortcode will be available after saving.', 'ai-agent-for-wpos'); ?></p>
                                        <?php endif; ?>
                                    </div>
                                </div>

                                <!-- Manual Info (shown for manual type) -->
                                <div id="ewb-manual-info" class="ewb-conditional-fields" style="<?php echo $current_type !== 'manual' ? 'display:none;' : ''; ?>">
                                    <div class="ewb-info-box">
                                        <strong><?php esc_html_e('API Execution:', 'ai-agent-for-wpos'); ?></strong>
                                        <p class="description"><?php esc_html_e('This snippet will only execute via REST API or programmatic calls.', 'ai-agent-for-wpos'); ?></p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Info Box (for existing snippets) -->
                        <?php if (!$is_new): ?>
                        <div class="ewb-sidebar-box ewb-info-box-panel">
                            <h3><?php esc_html_e('Info', 'ai-agent-for-wpos'); ?></h3>
                            <div class="ewb-box-content">
                                <table class="ewb-info-table">
                                    <tr>
                                        <th><?php esc_html_e('ID', 'ai-agent-for-wpos'); ?></th>
                                        <td><?php echo esc_html($this->snippet['id']); ?></td>
                                    </tr>
                                    <tr>
                                        <th><?php esc_html_e('Created', 'ai-agent-for-wpos'); ?></th>
                                        <td><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($this->snippet['created_at']))); ?></td>
                                    </tr>
                                    <tr>
                                        <th><?php esc_html_e('Updated', 'ai-agent-for-wpos'); ?></th>
                                        <td><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($this->snippet['updated_at']))); ?></td>
                                    </tr>
                                    <?php if (!empty($this->snippet['last_executed'])): ?>
                                    <tr>
                                        <th><?php esc_html_e('Last Run', 'ai-agent-for-wpos'); ?></th>
                                        <td><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($this->snippet['last_executed']))); ?>
                                            <br><span class="description"><?php esc_html_e('Accurate to within an hour.', 'ai-agent-for-wpos'); ?></span></td>
                                    </tr>
                                    <?php endif; ?>
                                </table>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>

        <script>
        // Pass data to JavaScript
        window.ewbSnippetData = {
            snippetId: <?php echo intval($snippet_id); ?>,
            isNew: <?php echo $is_new ? 'true' : 'false'; ?>,
            language: <?php echo wp_json_encode($this->snippet['language'] ?? $default_language); ?>,
            code: <?php echo wp_json_encode($this->snippet['code'] ?? ''); ?>,
            availableHooks: <?php echo wp_json_encode($available_hooks); ?>,
            listUrl: <?php echo wp_json_encode(AdminMenu::getSnippetListUrl()); ?>,
            restNonce: <?php echo wp_json_encode(wp_create_nonce('wp_rest')); ?>,
            restUrl: <?php echo wp_json_encode(rest_url(\WPOS\Core\LegacyProtocol::NS_EWB_V2 . '/snippets')); ?>
        };
        </script>
        <?php
    }
}
