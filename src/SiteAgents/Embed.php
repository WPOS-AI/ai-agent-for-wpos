<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * Place the agent inside a page, not only as the floating button:
 *
 *  - Elementor widget "Site Agent" (WPOS category)
 *  - Gutenberg block  wpos/receptionist
 *  - Shortcode        [wpos_agent mode="inline|button" height="520" label="Chat with us" agent="agent_…"]
 *
 * agent picks one of the site's assistants (default: the one the page would
 * show anyway). An embed's choice wins over placement for that page.
 *
 * Two modes:
 *  inline  the chat window sits in the page (contact pages, help centres).
 *  button  a button styled by the page that opens the agent.
 *
 * All three render the same markup (markup()), which assets/site-agents/widget.js
 * picks up. In the editors a static placeholder is shown instead of a live chat.
 */
final class Embed
{
    public const BLOCK = 'wpos/receptionist';

    public static function init(): void
    {
        add_action('init', [self::class, 'registerBlock']);
        add_action('elementor/widgets/register', [self::class, 'registerElementorWidget']);
    }

    /** @param array{mode?:string,height?:int|string,label?:string,agent?:string} $atts */
    public static function markup(array $atts, bool $editorPreview = false): string
    {
        // A built experience (quiz, search bar, concierge…) instead of the plain chat.
        if (!empty($atts['experience'])) {
            if ($editorPreview) {
                $e = Experiences::get((string) $atts['experience']);
                return sprintf('<div class="wpos-agent-placeholder" style="min-height:120px;display:flex;align-items:center;justify-content:center;border:1px dashed #b6bcc6;border-radius:12px;color:#5b616b;font:14px/1.4 -apple-system,sans-serif;background:#f8f9fb">%s</div>',
                    /* translators: %s: experience name. */
                    esc_html(sprintf(__('WPOS experience: %s (shown on the live page)', 'ai-agent-for-wpos'), $e['name'] ?? $atts['experience'])));
            }
            return Experiences::markup((string) $atts['experience']);
        }
        $agentId = (string) ($atts['agent'] ?? '') ?: SiteAgents::settings()['agent_id'];
        $local = SiteAgents::agentLocal($agentId);
        $s = ['agent_id' => $local ? $agentId : '', 'enabled' => $local ? $local['enabled'] : false];
        $mode = ($atts['mode'] ?? 'inline') === 'button' ? 'button' : 'inline';
        $height = max(360, min(900, (int) ($atts['height'] ?? 520)));
        $label = trim((string) ($atts['label'] ?? '')) ?: __('Chat with us', 'ai-agent-for-wpos');

        if ($editorPreview || $s['agent_id'] === '' || !$s['enabled']) {
            if (!$editorPreview && !current_user_can('edit_posts')) {
                return ''; // Visitors never see an empty placeholder.
            }
            $note = $s['agent_id'] === ''
                ? __('Site Agent: set it up in WPOS AI → Site Agents.', 'ai-agent-for-wpos')
                : ($s['enabled'] ? __('The site agent appears here on the live page.', 'ai-agent-for-wpos') : __('The site agent is hidden from visitors. Switch "Show on site" on in WPOS.', 'ai-agent-for-wpos'));
            $box = $mode === 'inline'
                ? sprintf('min-height:%dpx;display:flex;align-items:center;justify-content:center;', min($height, 420))
                : 'display:inline-flex;align-items:center;padding:10px 16px;';
            return sprintf(
                '<div class="wpos-agent-placeholder" style="%sborder:1px dashed #b6bcc6;border-radius:12px;color:#5b616b;font:14px/1.4 -apple-system,sans-serif;background:#f8f9fb;text-align:center">%s</div>',
                esc_attr($box),
                esc_html($mode === 'button' ? $label . ' — ' . $note : $note)
            );
        }

        SiteAgents::enqueueWidget(!empty($atts['agent']) ? $agentId : null);
        if ($mode === 'button') {
            return sprintf('<button type="button" class="wpos-agent-open wp-element-button" data-wpos-agent-open="1">%s</button>', esc_html($label));
        }
        return sprintf('<div class="wpos-agent-inline" data-wpos-agent-inline="1" data-height="%d"></div>', $height);
    }

    // ---- Gutenberg ---------------------------------------------------------------

    public static function registerBlock(): void
    {
        if (!function_exists('register_block_type')) {
            return;
        }
        $version = defined('WPOS_VERSION') ? WPOS_VERSION : '1';
        wp_register_script(
            'wpos-receptionist-block',
            plugins_url('assets/site-agents/block.js', WPOS_FILE),
            ['wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor', 'wp-i18n'],
            $version,
            true
        );
        $list = [];
        foreach (SiteAgents::agents() as $id => $a) {
            $list[] = ['id' => $id, 'name' => (string) ($a['appearance']['name'] ?? $id)];
        }
        $exps = array_values(array_map(static fn($e) => ['id' => $e['id'], 'name' => $e['name']], Experiences::all()));
        wp_add_inline_script('wpos-receptionist-block', 'window.WPOS_AGENT_LIST = ' . wp_json_encode($list) . '; window.WPOS_EXPERIENCE_LIST = ' . wp_json_encode($exps) . ';', 'before');
        register_block_type(self::BLOCK, [
            'api_version'     => 3,
            'title'           => __('Site Agent', 'ai-agent-for-wpos'),
            'category'        => 'widgets',
            'icon'            => 'format-chat',
            'description'     => __('A WPOS site agent, inline in the page or as a button that opens it.', 'ai-agent-for-wpos'),
            'editor_script'   => 'wpos-receptionist-block',
            'attributes'      => [
                'mode'   => ['type' => 'string', 'default' => 'inline'],
                'height' => ['type' => 'number', 'default' => 520],
                'label'  => ['type' => 'string', 'default' => ''],
                'agent'  => ['type' => 'string', 'default' => ''],
                'experience' => ['type' => 'string', 'default' => ''],
            ],
            'supports'        => ['align' => ['wide', 'full'], 'html' => false],
            'render_callback' => static fn(array $atts): string => self::markup($atts, defined('REST_REQUEST') && REST_REQUEST),
        ]);
    }

    // ---- Elementor ---------------------------------------------------------------

    public static function registerElementorWidget($widgetsManager): void
    {
        if (class_exists('\Elementor\Widget_Base')) {
            $widgetsManager->register(new ElementorWidget());
        }
    }
}
