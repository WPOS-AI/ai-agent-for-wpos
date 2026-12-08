<?php
/**
 * Template Library
 *
 * Provides pre-built widget templates for quick widget creation.
 *
 * @package WPOS\Template
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

/**
 * Template library for pre-built widgets
 */
class TemplateLibrary
{
    private array $templates = [];

    public function __construct()
    {
        $this->loadTemplates();
    }

    /**
     * Load all templates from JSON files
     */
    private function loadTemplates(): void
    {
        $templateDir = dirname(__DIR__, 2) . '/templates';

        if (!is_dir($templateDir)) {
            return;
        }

        $files = glob($templateDir . '/*.json');

        if (!$files) {
            return;
        }

        foreach ($files as $file) {
            $content = file_get_contents($file);
            if ($content === false) {
                continue;
            }

            $template = json_decode($content, true);
            if ($template && isset($template['name'])) {
                $this->templates[$template['name']] = $template;
            }
        }
    }

    /**
     * Get all templates
     *
     * @return array
     */
    public function getAll(): array
    {
        return array_values($this->templates);
    }

    /**
     * Get template by category
     *
     * @param string $category
     * @return array
     */
    public function getByCategory(string $category): array
    {
        return array_values(array_filter(
            $this->templates,
            fn($t) => isset($t['category']) && $t['category'] === $category
        ));
    }

    /**
     * Get template by name
     *
     * @param string $name
     * @return array|null
     */
    public function getByName(string $name): ?array
    {
        return $this->templates[$name] ?? null;
    }

    /**
     * Get all categories
     *
     * @return array
     */
    public function getCategories(): array
    {
        $categories = [];
        foreach ($this->templates as $template) {
            if (isset($template['category'])) {
                $categories[$template['category']] = true;
            }
        }
        return array_keys($categories);
    }
}
