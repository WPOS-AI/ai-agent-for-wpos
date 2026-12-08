<?php
/**
 * What a Divi layout may not carry into someone else's site. The same markup rules as the block editor's Guard, applied to the whole
 * content AND to the bodies of the code modules (which Divi prints raw, and often stores base64-encoded), plus a javascript: address in any
 * link or source attribute of a shortcode, and, for custom CSS, the ways CSS breaks out of its tag. Pure: no WordPress.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Divi;

use WPOS\Templates\Builders\Gutenberg\Guard as MarkupGuard;

if (!defined('ABSPATH')) {
    exit;
}

final class Guard {

    /** A shortcode attribute that is an address (button_url, link_url, src ...) must not run code. */
    const ATTR_JS = '/\b[a-z_]*(?:url|link|src|href)[a-z_]*\s*=\s*["\']\s*(?:javascript|vbscript)\s*:/i';

    /** Custom CSS: rule => pattern. */
    const CSS = [
        'script'         => '/<\s*script\b/i',
        'style_breakout' => '/<\s*\/?\s*style\b/i',
        'javascript_url' => '/(?:javascript|vbscript)\s*:/i',
        'css_expression' => '/expression\s*\(/i',
    ];

    /** @return list<string> the blocking rules this content breaks */
    public static function problems(string $content): array {
        $out = MarkupGuard::deepProblems($content);
        foreach (Content::codeBodies($content) as $body) {
            foreach (MarkupGuard::problems($body) as $rule) {
                $out[] = $rule;
            }
        }
        if (preg_match(self::ATTR_JS, $content) === 1) {
            $out[] = 'javascript_url';
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> */
    public static function warnings(string $content): array {
        $out = MarkupGuard::warnings($content);
        foreach (Content::codeBodies($content) as $body) {
            foreach (MarkupGuard::warnings($body) as $rule) {
                $out[] = $rule;
            }
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> the rules a piece of custom CSS breaks */
    public static function cssProblems(string $css): array {
        $out = [];
        foreach (self::CSS as $rule => $re) {
            if (preg_match($re, $css) === 1) {
                $out[] = $rule;
            }
        }
        return $out;
    }
}
