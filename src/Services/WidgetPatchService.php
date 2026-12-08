<?php
/**
 * Widget Patch Service
 *
 * High-level service for applying diff-based updates to widget templates.
 * Bridges WidgetDiffService with REST API endpoints and validation.
 *
 * @package WPOS\Services
 */

namespace WPOS\Services;

defined('ABSPATH') || exit;

use WPOS\Database\WidgetRepository;
use WPOS\Template\CssValidator;
use WPOS\Template\TwigValidator;
use WPOS\Template\JsValidator;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

class WidgetPatchService
{
    private WidgetRepository $repository;
    private WidgetDiffService $diffService;
    private CssValidator $cssValidator;
    private TwigValidator $twigValidator;
    private JsValidator $jsValidator;

    public function __construct(
        WidgetRepository $repository,
        WidgetDiffService $diffService,
        CssValidator $cssValidator,
        TwigValidator $twigValidator,
        JsValidator $jsValidator
    ) {
        $this->repository = $repository;
        $this->diffService = $diffService;
        $this->cssValidator = $cssValidator;
        $this->twigValidator = $twigValidator;
        $this->jsValidator = $jsValidator;
    }

    /**
     * Update CSS template and return diff metadata
     *
     * @param int $widgetId Widget ID
     * @param string $newCss New CSS content
     * @return array Result with diff metadata
     * @throws \Exception If validation fails
     */
    public function updateCssWithDiff(int $widgetId, string $newCss): array
    {
        $widget = $this->repository->getFresh($widgetId);
        if (!$widget) {
            throw new \Exception("Widget not found: {$widgetId}");
        }

        $templates = $widget->getTemplates();
        $oldCss = $templates['css'] ?? '';

        // Generate diff before validation
        $diffResult = $this->diffService->generateDiff($oldCss, $newCss);

        // Validate new CSS
        $validation = $this->cssValidator->validateScoping($newCss);
        if (!$validation['valid']) {
            throw new \Exception('CSS validation failed: ' . ($validation['error'] ?? 'Invalid CSS'));
        }

        // Update template
        $templates['css'] = $newCss;
        $success = $this->repository->update($widgetId, ['templates' => $templates]);

        if (!$success) {
            throw new \Exception('Failed to update widget CSS');
        }

        return [
            'success' => true,
            'widget_id' => $widgetId,
            'diff' => $diffResult['diff'],
            'stats' => $diffResult['stats'],
            'summary' => $this->diffService->generateSummary($diffResult['stats']),
            'has_changes' => $diffResult['has_changes']
        ];
    }

    /**
     * Update JavaScript template and return diff metadata
     *
     * @param int $widgetId Widget ID
     * @param string $newJs New JavaScript content
     * @return array Result with diff metadata
     * @throws \Exception If validation fails
     */
    public function updateJsWithDiff(int $widgetId, string $newJs): array
    {
        $widget = $this->repository->getFresh($widgetId);
        if (!$widget) {
            throw new \Exception("Widget not found: {$widgetId}");
        }

        $templates = $widget->getTemplates();
        $oldJs = $templates['js'] ?? '';

        // Generate diff before validation
        $diffResult = $this->diffService->generateDiff($oldJs, $newJs);

        // Validate new JavaScript
        $validation = $this->jsValidator->validate($newJs);
        if (!$validation['valid']) {
            throw new \Exception('JavaScript validation failed: ' . ($validation['error'] ?? 'Invalid JavaScript'));
        }

        // Update template
        $templates['js'] = $newJs;
        $success = $this->repository->update($widgetId, ['templates' => $templates]);

        if (!$success) {
            throw new \Exception('Failed to update widget JavaScript');
        }

        return [
            'success' => true,
            'widget_id' => $widgetId,
            'diff' => $diffResult['diff'],
            'stats' => $diffResult['stats'],
            'summary' => $this->diffService->generateSummary($diffResult['stats']),
            'has_changes' => $diffResult['has_changes']
        ];
    }

    /**
     * Update HTML template and return diff metadata
     *
     * @param int $widgetId Widget ID
     * @param string $newHtml New HTML content
     * @return array Result with diff metadata
     * @throws \Exception If validation fails
     */
    public function updateHtmlWithDiff(int $widgetId, string $newHtml): array
    {
        $widget = $this->repository->getFresh($widgetId);
        if (!$widget) {
            throw new \Exception("Widget not found: {$widgetId}");
        }

        $templates = $widget->getTemplates();
        $oldHtml = $templates['html'] ?? '';

        // Generate diff before validation
        $diffResult = $this->diffService->generateDiff($oldHtml, $newHtml);

        // Validate Twig syntax
        $validation = $this->twigValidator->validate($newHtml);
        if (!$validation['valid']) {
            throw new \Exception('HTML validation failed: ' . ($validation['error'] ?? 'Invalid HTML'));
        }

        // Update template
        $templates['html'] = $newHtml;
        $success = $this->repository->update($widgetId, ['templates' => $templates]);

        if (!$success) {
            throw new \Exception('Failed to update widget HTML');
        }

        return [
            'success' => true,
            'widget_id' => $widgetId,
            'diff' => $diffResult['diff'],
            'stats' => $diffResult['stats'],
            'summary' => $this->diffService->generateSummary($diffResult['stats']),
            'has_changes' => $diffResult['has_changes']
        ];
    }

    /**
     * Apply a CSS patch to widget template
     *
     * @param int $widgetId Widget ID
     * @param string $patch Unified diff patch
     * @return array Result with metadata
     * @throws \Exception If patch cannot be applied or validation fails
     */
    public function applyCssPatch(int $widgetId, string $patch): array
    {
        $widget = $this->repository->getFresh($widgetId);
        if (!$widget) {
            throw new \Exception("Widget not found: {$widgetId}");
        }

        $templates = $widget->getTemplates();
        $oldCss = $templates['css'] ?? '';

        // Validate patch can be applied
        $validation = $this->diffService->validatePatch($oldCss, $patch);
        if (!$validation['valid']) {
            throw new \Exception('Invalid patch: ' . ($validation['error'] ?? 'Cannot apply patch'));
        }

        // Apply patch
        $newCss = $this->diffService->applyPatch($oldCss, $patch);

        // Validate resulting CSS
        $cssValidation = $this->cssValidator->validateScoping($newCss);
        if (!$cssValidation['valid']) {
            throw new \Exception('Patch resulted in invalid CSS: ' . ($cssValidation['error'] ?? 'Invalid CSS'));
        }

        // Update template
        $templates['css'] = $newCss;
        $success = $this->repository->update($widgetId, ['templates' => $templates]);

        if (!$success) {
            throw new \Exception('Failed to update widget CSS');
        }

        return [
            'success' => true,
            'widget_id' => $widgetId,
            'old_size' => strlen($oldCss),
            'new_size' => strlen($newCss),
            'patch_size' => strlen($patch),
            'compression_ratio' => strlen($patch) / max(strlen($newCss), 1)
        ];
    }

    /**
     * Apply a JavaScript patch to widget template
     *
     * @param int $widgetId Widget ID
     * @param string $patch Unified diff patch
     * @return array Result with metadata
     * @throws \Exception If patch cannot be applied or validation fails
     */
    public function applyJsPatch(int $widgetId, string $patch): array
    {
        $widget = $this->repository->getFresh($widgetId);
        if (!$widget) {
            throw new \Exception("Widget not found: {$widgetId}");
        }

        $templates = $widget->getTemplates();
        $oldJs = $templates['js'] ?? '';

        // Validate patch can be applied
        $validation = $this->diffService->validatePatch($oldJs, $patch);
        if (!$validation['valid']) {
            throw new \Exception('Invalid patch: ' . ($validation['error'] ?? 'Cannot apply patch'));
        }

        // Apply patch
        $newJs = $this->diffService->applyPatch($oldJs, $patch);

        // Validate resulting JavaScript
        $jsValidation = $this->jsValidator->validate($newJs);
        if (!$jsValidation['valid']) {
            throw new \Exception('Patch resulted in invalid JavaScript: ' . ($jsValidation['error'] ?? 'Invalid JavaScript'));
        }

        // Update template
        $templates['js'] = $newJs;
        $success = $this->repository->update($widgetId, ['templates' => $templates]);

        if (!$success) {
            throw new \Exception('Failed to update widget JavaScript');
        }

        return [
            'success' => true,
            'widget_id' => $widgetId,
            'old_size' => strlen($oldJs),
            'new_size' => strlen($newJs),
            'patch_size' => strlen($patch),
            'compression_ratio' => strlen($patch) / max(strlen($newJs), 1)
        ];
    }

    /**
     * Apply an HTML patch to widget template
     *
     * @param int $widgetId Widget ID
     * @param string $patch Unified diff patch
     * @return array Result with metadata
     * @throws \Exception If patch cannot be applied or validation fails
     */
    public function applyHtmlPatch(int $widgetId, string $patch): array
    {
        $widget = $this->repository->getFresh($widgetId);
        if (!$widget) {
            throw new \Exception("Widget not found: {$widgetId}");
        }

        $templates = $widget->getTemplates();
        $oldHtml = $templates['html'] ?? '';

        // Validate patch can be applied
        $validation = $this->diffService->validatePatch($oldHtml, $patch);
        if (!$validation['valid']) {
            throw new \Exception('Invalid patch: ' . ($validation['error'] ?? 'Cannot apply patch'));
        }

        // Apply patch
        $newHtml = $this->diffService->applyPatch($oldHtml, $patch);

        // Validate resulting HTML
        $htmlValidation = $this->twigValidator->validate($newHtml);
        if (!$htmlValidation['valid']) {
            throw new \Exception('Patch resulted in invalid HTML: ' . ($htmlValidation['error'] ?? 'Invalid HTML'));
        }

        // Update template
        $templates['html'] = $newHtml;
        $success = $this->repository->update($widgetId, ['templates' => $templates]);

        if (!$success) {
            throw new \Exception('Failed to update widget HTML');
        }

        return [
            'success' => true,
            'widget_id' => $widgetId,
            'old_size' => strlen($oldHtml),
            'new_size' => strlen($newHtml),
            'patch_size' => strlen($patch),
            'compression_ratio' => strlen($patch) / max(strlen($newHtml), 1)
        ];
    }

    /**
     * Check if update is substantial (not just whitespace)
     *
     * @param int $widgetId Widget ID
     * @param string $templateType Template type (css, js, html)
     * @param string $newContent New content
     * @return bool True if substantial changes exist
     */
    public function hasSubstantialChanges(int $widgetId, string $templateType, string $newContent): bool
    {
        $widget = $this->repository->getFresh($widgetId);
        if (!$widget) {
            return false;
        }

        $templates = $widget->getTemplates();
        $oldContent = $templates[$templateType] ?? '';

        return $this->diffService->hasSubstantialChanges($oldContent, $newContent);
    }

    /**
     * Preview diff without applying changes
     *
     * @param int $widgetId Widget ID
     * @param string $templateType Template type (css, js, html)
     * @param string $newContent New content
     * @return array Diff preview with statistics
     */
    public function previewDiff(int $widgetId, string $templateType, string $newContent): array
    {
        $widget = $this->repository->getFresh($widgetId);
        if (!$widget) {
            throw new \Exception("Widget not found: {$widgetId}");
        }

        $templates = $widget->getTemplates();
        $oldContent = $templates[$templateType] ?? '';

        $diffResult = $this->diffService->generateDiff($oldContent, $newContent);

        return [
            'widget_id' => $widgetId,
            'template_type' => $templateType,
            'diff' => $diffResult['diff'],
            'stats' => $diffResult['stats'],
            'summary' => $this->diffService->generateSummary($diffResult['stats']),
            'has_changes' => $diffResult['has_changes'],
            'hunks' => $this->diffService->splitIntoHunks($diffResult['diff'])
        ];
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
