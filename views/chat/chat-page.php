<?php
/**
 * WPOS Chat Page Template
 *
 * Full-page chat experience with persistent conversation history.
 *
 * @package WPOS
 */

defined('ABSPATH') || exit;
?>
<div id="wpos-chat-app" class="wpos-chat-app">
    <!-- Header Bar -->
    <header class="wpos-chat-header">
        <div class="wpos-chat-header-left">
            <!-- Mobile: Conversations toggle -->
            <button type="button" class="wpos-mobile-toggle wpos-conversations-toggle" id="mobile-conversations-toggle" aria-label="<?php esc_attr_e('Toggle conversations', 'ai-agent-for-wpos'); ?>">
                <span class="dashicons dashicons-menu"></span>
            </button>
            <span class="dashicons dashicons-format-chat wpos-header-icon"></span>
            <h1><?php esc_html_e('WPOS Chat', 'ai-agent-for-wpos'); ?></h1>
        </div>
        <div class="wpos-chat-header-right">
            <div class="wpos-credits-display" id="wpos-credits">
                <span class="dashicons dashicons-star-filled"></span>
                <span class="credits-label"><?php esc_html_e('Credits:', 'ai-agent-for-wpos'); ?></span>
                <span class="credits-value" id="credits-value">--</span>
            </div>
            <button type="button" class="wpos-btn wpos-btn-primary" id="new-chat-btn">
                <span class="dashicons dashicons-plus-alt2"></span>
                <?php esc_html_e('New Chat', 'ai-agent-for-wpos'); ?>
            </button>
            <label class="wpos-auto-allow-toggle" title="<?php esc_attr_e('When enabled, tools run automatically without asking for approval', 'ai-agent-for-wpos'); ?>">
                <input type="checkbox" id="auto-allow-toggle">
                <span><?php esc_html_e('Auto-Allow', 'ai-agent-for-wpos'); ?></span>
            </label>
            <a href="<?php echo esc_url(admin_url('admin.php?page=wpos-settings')); ?>" class="wpos-btn wpos-btn-icon" title="<?php esc_attr_e('Settings', 'ai-agent-for-wpos'); ?>">
                <span class="dashicons dashicons-admin-generic"></span>
            </a>
            <!-- Mobile: Tasks/Plans toggle -->
            <button type="button" class="wpos-mobile-toggle wpos-plans-toggle" id="mobile-plans-toggle" aria-label="<?php esc_attr_e('Toggle tasks & plans', 'ai-agent-for-wpos'); ?>">
                <span class="dashicons dashicons-clipboard"></span>
            </button>
        </div>
    </header>

    <div class="wpos-chat-container">
        <!-- Conversations Sidebar -->
        <aside class="wpos-conversations-sidebar" id="conversations-sidebar">
            <div class="wpos-sidebar-header">
                <div class="wpos-search-box">
                    <span class="dashicons dashicons-search"></span>
                    <input type="text" id="conversation-search" placeholder="<?php esc_attr_e('Search conversations...', 'ai-agent-for-wpos'); ?>">
                </div>
                <div class="wpos-site-filter">
                    <select id="site-filter">
                        <option value=""><?php esc_html_e('All Sites', 'ai-agent-for-wpos'); ?></option>
                    </select>
                </div>
            </div>

            <div class="wpos-conversations-list" id="conversations-list">
                <div class="wpos-loading">
                    <span class="dashicons dashicons-update spin"></span>
                    <?php esc_html_e('Loading conversations...', 'ai-agent-for-wpos'); ?>
                </div>
            </div>

            <div class="wpos-sidebar-footer" id="load-more-container" style="display: none;">
                <button type="button" class="wpos-btn wpos-btn-text" id="load-more-btn">
                    <?php esc_html_e('Load More', 'ai-agent-for-wpos'); ?>
                </button>
            </div>
        </aside>

        <!-- Main Chat Area -->
        <main class="wpos-chat-main">
            <!-- Conversation Header -->
            <div class="wpos-chat-conversation-header" id="conversation-header" style="display: none;">
                <div class="wpos-conversation-info">
                    <h2 class="wpos-conversation-title" id="conversation-title"></h2>
                    <span class="wpos-conversation-meta" id="conversation-meta"></span>
                </div>
                <div class="wpos-conversation-actions">
                    <button type="button" class="wpos-btn wpos-btn-icon" id="favorite-btn" title="<?php esc_attr_e('Favorite', 'ai-agent-for-wpos'); ?>">
                        <span class="dashicons dashicons-star-empty"></span>
                    </button>
                    <button type="button" class="wpos-btn wpos-btn-icon wpos-btn-danger" id="delete-conversation-btn" title="<?php esc_attr_e('Delete', 'ai-agent-for-wpos'); ?>">
                        <span class="dashicons dashicons-trash"></span>
                    </button>
                </div>
            </div>

            <!-- Messages Container -->
            <div class="wpos-messages-container" id="messages-container">
                <!-- Welcome State -->
                <div class="wpos-welcome-state" id="welcome-state">
                    <div class="wpos-welcome-icon">
                        <span class="dashicons dashicons-format-chat"></span>
                    </div>
                    <h2><?php esc_html_e('Welcome to WPOS Chat!', 'ai-agent-for-wpos'); ?></h2>
                    <p><?php esc_html_e('Start a new conversation or select an existing one from the sidebar.', 'ai-agent-for-wpos'); ?></p>
                    <p class="wpos-welcome-hint"><?php esc_html_e('I can help you with your WordPress site - create pages, manage content, fix issues, and more.', 'ai-agent-for-wpos'); ?></p>
                    <button type="button" class="wpos-btn wpos-btn-primary wpos-btn-large" id="welcome-new-chat-btn">
                        <span class="dashicons dashicons-plus-alt2"></span>
                        <?php esc_html_e('Start New Chat', 'ai-agent-for-wpos'); ?>
                    </button>
                </div>

                <!-- Messages will be rendered here -->
                <div class="wpos-messages" id="messages" style="display: none;"></div>
            </div>

            <!-- File Dropzone -->
            <div id="wpos-file-dropzone" class="wpos-file-dropzone wpos-hidden">
                <div class="wpos-dropzone-content">
                    <span class="dashicons dashicons-upload"></span>
                    <p><?php esc_html_e('Drop files here or click to browse', 'ai-agent-for-wpos'); ?></p>
                    <span class="wpos-dropzone-hint"><?php esc_html_e('Max 25MB per file', 'ai-agent-for-wpos'); ?></span>
                </div>
            </div>

            <!-- Input Area -->
            <div class="wpos-input-container" id="input-container" style="display: none;">
                <div id="wpos-attached-files" class="wpos-attached-files"></div>
                <div class="wpos-input-wrapper">
                    <div class="wpos-input-tools">
                        <button type="button" class="wpos-btn wpos-btn-icon" id="wpos-attach" title="<?php esc_attr_e('Attach file', 'ai-agent-for-wpos'); ?>">
                            <span class="dashicons dashicons-paperclip"></span>
                        </button>
                        <input type="file" id="wpos-file-input" multiple accept="image/*,.pdf,.txt,.md,.json,.xml,.csv" style="display: none;">
                    </div>
                    <div class="wpos-textarea-wrapper">
                        <textarea id="message-input" placeholder="<?php esc_attr_e('Type your message...', 'ai-agent-for-wpos'); ?>" rows="1"></textarea>
                        <div class="wpos-file-preview" id="file-preview"></div>
                    </div>
                    <div class="wpos-input-actions">
                        <button type="button" class="wpos-btn wpos-btn-primary" id="send-btn" disabled>
                            <span class="dashicons dashicons-arrow-right-alt"></span>
                        </button>
                        <button type="button" class="wpos-btn wpos-btn-danger" id="abort-btn" style="display: none;">
                            <span class="dashicons dashicons-no"></span>
                        </button>
                    </div>
                </div>
                <div class="wpos-status-bar">
                    <span class="wpos-connection-status" id="connection-status">
                        <span class="status-dot"></span>
                        <span class="status-text"><?php esc_html_e('Connecting...', 'ai-agent-for-wpos'); ?></span>
                    </span>
                </div>
            </div>
        </main>

        <!-- Tasks & Plans Sidebar (Right) -->
        <aside class="wpos-plans-sidebar" id="plans-sidebar">
            <div class="wpos-plans-header">
                <h3>
                    <span class="dashicons dashicons-clipboard"></span>
                    <span class="sidebar-title"><?php esc_html_e('Tasks & Plans', 'ai-agent-for-wpos'); ?></span>
                </h3>
                <button type="button" class="wpos-btn wpos-btn-icon" id="toggle-plans-btn" title="<?php esc_attr_e('Toggle Sidebar', 'ai-agent-for-wpos'); ?>">
                    <span class="dashicons dashicons-arrow-right-alt2"></span>
                </button>
            </div>

            <div class="wpos-plans-content">
                <!-- Current Tasks Section -->
                <div class="wpos-plans-section wpos-tasks-section" id="tasks-section" style="display: none;">
                    <div class="wpos-plans-section-header">
                        <span class="dashicons dashicons-list-view"></span>
                        <span><?php esc_html_e('Current Tasks', 'ai-agent-for-wpos'); ?></span>
                        <span class="wpos-task-count" id="task-count"></span>
                    </div>
                    <div class="wpos-tasks-list" id="tasks-list"></div>
                </div>

                <!-- Site-level Plans Section -->
                <div class="wpos-plans-section" id="site-plans-section">
                    <div class="wpos-plans-section-header">
                        <span class="dashicons dashicons-admin-site"></span>
                        <span><?php esc_html_e('Site Plans', 'ai-agent-for-wpos'); ?></span>
                    </div>
                    <div class="wpos-plans-list" id="site-plans-list">
                        <div class="wpos-empty-plans"><?php esc_html_e('No site plans yet', 'ai-agent-for-wpos'); ?></div>
                    </div>
                </div>

                <!-- Chat-specific Plans Section -->
                <div class="wpos-plans-section" id="chat-plans-section">
                    <div class="wpos-plans-section-header">
                        <span class="dashicons dashicons-format-chat"></span>
                        <span><?php esc_html_e('Chat Plans', 'ai-agent-for-wpos'); ?></span>
                    </div>
                    <div class="wpos-plans-list" id="chat-plans-list">
                        <div class="wpos-empty-plans"><?php esc_html_e('No plans in this chat', 'ai-agent-for-wpos'); ?></div>
                    </div>
                </div>

                <!-- Uploaded Files Section -->
                <div class="wpos-plans-section" id="uploads-section">
                    <div class="wpos-plans-section-header">
                        <span class="dashicons dashicons-upload"></span>
                        <span><?php esc_html_e('Uploaded Files', 'ai-agent-for-wpos'); ?></span>
                        <span class="wpos-file-count" id="uploads-count"></span>
                    </div>
                    <div class="wpos-files-list" id="uploads-list">
                        <div class="wpos-empty-files"><?php esc_html_e('No files uploaded', 'ai-agent-for-wpos'); ?></div>
                    </div>
                </div>

                <!-- Scraped Pages Section -->
                <div class="wpos-plans-section" id="scraped-section">
                    <div class="wpos-plans-section-header">
                        <span class="dashicons dashicons-admin-page"></span>
                        <span><?php esc_html_e('Scraped Pages', 'ai-agent-for-wpos'); ?></span>
                        <span class="wpos-file-count" id="scraped-count"></span>
                    </div>
                    <div class="wpos-files-list" id="scraped-list">
                        <div class="wpos-empty-files"><?php esc_html_e('No pages scraped', 'ai-agent-for-wpos'); ?></div>
                    </div>
                </div>
            </div>
        </aside>

        <!-- Mobile Sidebar Backdrop -->
        <div class="wpos-mobile-backdrop" id="mobile-backdrop"></div>
    </div>
</div>

<!-- Plan Viewer Modal -->
<div class="wpos-modal wpos-plan-viewer-modal" id="plan-viewer-modal" style="display: none;">
    <div class="wpos-modal-backdrop"></div>
    <div class="wpos-modal-content wpos-plan-viewer">
        <div class="wpos-modal-header">
            <h3 id="plan-viewer-title"><?php esc_html_e('Plan', 'ai-agent-for-wpos'); ?></h3>
            <button type="button" class="wpos-btn wpos-btn-icon" id="close-plan-viewer">
                <span class="dashicons dashicons-no-alt"></span>
            </button>
        </div>
        <div class="wpos-modal-body">
            <div class="wpos-plan-content" id="plan-viewer-content"></div>
        </div>
    </div>
</div>

<!-- Permission Modal -->
<div class="wpos-modal" id="permission-modal" style="display: none;">
    <div class="wpos-modal-backdrop"></div>
    <div class="wpos-modal-content">
        <div class="wpos-modal-header">
            <h3>
                <span class="dashicons dashicons-shield"></span>
                <?php esc_html_e('Permission Required', 'ai-agent-for-wpos'); ?>
            </h3>
        </div>
        <div class="wpos-modal-body">
            <p class="wpos-modal-message"><?php esc_html_e('Claude wants to use:', 'ai-agent-for-wpos'); ?></p>
            <div class="wpos-tool-info" id="tool-info"></div>
        </div>
        <div class="wpos-modal-footer">
            <button type="button" class="wpos-btn wpos-btn-secondary" id="deny-btn">
                <?php esc_html_e('Deny', 'ai-agent-for-wpos'); ?>
            </button>
            <button type="button" class="wpos-btn wpos-btn-primary" id="approve-btn">
                <?php esc_html_e('Approve', 'ai-agent-for-wpos'); ?>
            </button>
        </div>
    </div>
</div>
