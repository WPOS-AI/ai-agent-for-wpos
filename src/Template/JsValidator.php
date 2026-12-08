<?php
/**
 * JavaScript Validator
 *
 * Validates JavaScript code in widget templates for security issues.
 *
 * @package WPOS\Template
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

class JsValidator
{
    /**
     * Validate JavaScript code
     *
     * @param string $js JavaScript code
     * @return array Validation result with 'valid' and optional 'error' keys
     */
    public function validate(string $js): array
    {
        $errors = [];

        // Check for dangerous patterns: an eval call
        if (preg_match('/\beval\s*\(/', $js)) {
            $errors[] = 'eval() is not allowed for security reasons';
        }

        // Check for Function constructor
        if (preg_match('/new\s+Function\s*\(/', $js)) {
            $errors[] = 'Function constructor is not allowed for security reasons';
        }

        // Check for setTimeout/setInterval with string (like eval)
        if (preg_match('/setTimeout\s*\(\s*["\']/', $js) || preg_match('/setInterval\s*\(\s*["\']/', $js)) {
            $errors[] = 'setTimeout/setInterval with string argument is not allowed. Use a function instead';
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
