<?php
/**
 * Twig Template Validator
 *
 * Validates Twig syntax in widget templates.
 *
 * @package WPOS\Template
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

class TwigValidator
{
    /**
     * Validate Twig template syntax
     *
     * @param string $template Twig template content
     * @return array Validation result with 'valid' and optional 'error' keys
     */
    public function validate(string $template): array
    {
        $errors = [];

        // Check for unbalanced output braces
        $openBraces = substr_count($template, '{{');
        $closeBraces = substr_count($template, '}}');
        if ($openBraces !== $closeBraces) {
            $errors[] = "Unbalanced output tags: {$openBraces} {{ but {$closeBraces} }}";
        }

        // Check for unbalanced control tags
        $openTags = substr_count($template, '{%');
        $closeTags = substr_count($template, '%}');
        if ($openTags !== $closeTags) {
            $errors[] = "Unbalanced control tags: {$openTags} {% but {$closeTags} %}";
        }

        // Check for dangerous variable usage
        if (strpos($template, '{{ post.') !== false) {
            $errors[] = "Variable 'post' does not exist in widget templates. Use 'items[0]' for single templates or 'items' loop for archives";
        }

        if (!empty($errors)) {
            return [
                'valid' => false,
                'error' => implode('; ', $errors)
            ];
        }

        return ['valid' => true];
    }
}
