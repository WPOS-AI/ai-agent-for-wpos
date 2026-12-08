<?php
/**
 * What block markup may not carry into someone else's site. A shared template is written to a stranger's site by an import, so a page
 * that holds a script, a javascript: address, an inline event handler or an embedded object is never written (and the WPOS backend
 * refuses to list it: the same rules, in services/templateScanGutenberg.js). Pure: no WordPress.
 *
 * @package WPOS
 */

namespace WPOS\Templates\Builders\Gutenberg;

if (!defined('ABSPATH')) {
    exit;
}

final class Guard {

    /** Rule => pattern. A match is a block. */
    const BLOCK = [
        'script'         => '/<\s*script\b/i',
        'javascript_url' => '/\b(?:href|src|action|formaction|data|xlink:href)\s*=\s*["\']?\s*(?:javascript|vbscript)\s*:/i',
        'data_html_url'  => '/\b(?:href|src|data)\s*=\s*["\']?\s*data\s*:\s*(?:text\/html|application\/xhtml|image\/svg)/i',
        'event_handler'  => '/<[a-z][^>]*[\s"\'\/]on[a-z]{3,}\s*=/i',
        'plugin_embed'   => '/<\s*(?:object|embed|applet)\b/i',
        'meta_refresh'   => '/<\s*meta\b[^>]*http-equiv\s*=\s*["\']?\s*refresh/i',
        'base_tag'       => '/<\s*base\b[^>]*\bhref\s*=/i',
    ];

    /** Rule => pattern. A match is worth a moderator's attention, never a block. */
    const WARN = [
        'iframe' => '/<\s*iframe\b/i',
    ];

    /** @return list<string> the blocking rules this text breaks */
    public static function problems(string $text): array {
        $out = [];
        foreach (self::BLOCK as $rule => $re) {
            if (preg_match($re, $text) === 1) {
                $out[] = $rule;
            }
        }
        return $out;
    }

    /**
     * problems() on the text AND on every string in the decoded block attributes (needs WordPress's parser; without it, the text alone).
     *
     * @return list<string>
     */
    public static function deepProblems(string $text): array {
        $out = self::problems($text);
        if (function_exists('parse_blocks') && strpos($text, '<!-- wp:') !== false) {
            foreach (Blocks::attrStrings(parse_blocks($text)) as $s) {
                foreach (self::problems($s) as $rule) {
                    $out[] = $rule;
                }
            }
        }
        return array_values(array_unique($out));
    }

    /** @return list<string> */
    public static function warnings(string $text): array {
        $out = [];
        foreach (self::WARN as $rule => $re) {
            if (preg_match($re, $text) === 1) {
                $out[] = $rule;
            }
        }
        return $out;
    }
}
