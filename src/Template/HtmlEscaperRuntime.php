<?php
/**
 * Twig's escaper runtime, with one behaviour changed: what AUTOMATIC html
 * escaping does to an ampersand that already starts an entity.
 *
 * Twig escapes `&` unconditionally, so a value that is already
 * entity-encoded (WordPress stores and returns post titles and excerpts that
 * way: `Tom &amp; Jerry`, `it&#8217;s`) would print as `Tom &amp;amp; Jerry`
 * the moment autoescape is switched on. OutputEscaper::html() escapes exactly
 * what WordPress's esc_html() does, so a value that was fine before still is.
 * That is safe in the two places automatic html escaping applies to (element
 * text and quoted attribute values): the browser turns an entity there into
 * text, never markup. Attributes the browser interprets further (URLs, event
 * handlers, style) never reach this path; TemplateEscaper routes them to
 * escapers that decode first.
 *
 * Every other case, explicit `|e('js')` and friends included, is Twig's own.
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use Twig\Extension\RuntimeExtensionInterface;
use Twig\Runtime\EscaperRuntime;

final class HtmlEscaperRuntime implements RuntimeExtensionInterface {

    private EscaperRuntime $inner;

    public function __construct(EscaperRuntime $inner) {
        $this->inner = $inner;
    }

    /**
     * @param mixed       $string
     * @param string      $strategy
     * @param string|null $charset
     * @param bool        $autoescape
     * @return mixed
     */
    public function escape($string, string $strategy = 'html', ?string $charset = null, bool $autoescape = false) {
        if ($autoescape && $strategy === 'html' && (is_string($string) || is_scalar($string))) {
            return OutputEscaper::html($string);
        }

        return $this->inner->escape($string, $strategy, $charset, $autoescape);
    }

    /**
     * Everything else the runtime offers (setEscaper, getEscapers, safe
     * classes) is Twig's.
     *
     * @param string $name
     * @param array  $arguments
     * @return mixed
     */
    public function __call(string $name, array $arguments) {
        return $this->inner->$name(...$arguments);
    }

    /**
     * @return mixed
     */
    public function __get(string $name) {
        return $this->inner->$name;
    }
}
