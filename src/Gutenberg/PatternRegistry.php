<?php
/**
 * Block Pattern Registry
 *
 * Registers each active EWB widget as a WordPress block pattern
 * so users can insert them from the Patterns panel in the block editor.
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

use WPOS\Database\WidgetRepository;

class PatternRegistry
{
    private WidgetRepository $repository;

    public function __construct(WidgetRepository $repository)
    {
        $this->repository = $repository;
    }

    /**
     * Register block patterns for all active widgets
     */
    public function register(): void
    {
        register_block_pattern_category('wpos', [
            'label' => __('WPOS', 'ai-agent-for-wpos'),
        ]);

        // Runs on `init` for every request: a malformed widget row must never
        // fatal the site, so read and per-widget failures are logged and
        // skipped (the Divi bridge does the same).
        try {
            $widgets = $this->repository->getAllActive();
        } catch (\Throwable $e) {
            \error_log('WPOS: pattern registry could not read widgets: ' . $e->getMessage());
            return;
        }

        foreach ($widgets as $widget) {
            try {
                // The slug the block was registered under (GutenbergRegistry), not a
                // second spelling of it: "a__b" is block "a-b", not "a--b".
                $slug = GutenbergRegistry::blockSlug($widget->getName());
                if ($slug === '') {
                    continue;
                }
                $blockName = GutenbergRegistry::BLOCK_NAMESPACE . '/' . $slug;

                register_block_pattern('wpos/' . $slug, [
                    'title'       => $widget->getTitle(),
                    'description' => 'WPOS widget: ' . $widget->getTitle(),
                    'categories'  => ['wpos'],
                    'content'     => '<!-- wp:' . $blockName . ' {"_ewbWidgetId":' . $widget->getId() . ',"align":"full"} /-->',
                ]);
            } catch (\Throwable $e) {
                \error_log(sprintf(
                    'WPOS: pattern for widget "%s" failed to register: %s',
                    $widget->getName(),
                    $e->getMessage()
                ));
            }
        }
    }
}
