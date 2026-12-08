<?php
/**
 * Twig Extensions
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use Twig\Environment;
use Twig\TwigFunction;
use Twig\TwigFilter;
use WPOS\Component\ComponentRepository;

/**
 * Custom Twig functions and filters for WPOS
 */
class TwigExtensions {

    /**
     * Render attribute manager instance
     *
     * @var RenderAttributeManager|null
     */
    private $attributeManager = null;

    /**
     * Component repository instance
     *
     * @var ComponentRepository|null
     */
    private ?ComponentRepository $componentRepository = null;

    /**
     * Track which components have had their CSS included
     * (for deduplication within a single render)
     *
     * @var array
     */
    private static array $includedComponentCss = [];

    /**
     * Set the render attribute manager
     *
     * @param RenderAttributeManager $manager Attribute manager instance
     * @return void
     */
    public function setAttributeManager(RenderAttributeManager $manager): void {
        $this->attributeManager = $manager;
    }

    /**
     * Register all extensions with a Twig environment
     *
     * @param Environment $twig Twig environment
     */
    public function register(Environment $twig): void {
        $this->registerFunctions($twig);
        $this->registerFilters($twig);
    }

    /**
     * Register custom Twig functions
     *
     * @param Environment $twig Twig environment
     */
    private function registerFunctions(Environment $twig): void {
        // WordPress functions
        $twig->addFunction(new TwigFunction('get_permalink', 'get_permalink'));
        $twig->addFunction(new TwigFunction('get_the_title', 'get_the_title'));
        $twig->addFunction(new TwigFunction('get_the_excerpt', 'get_the_excerpt'));
        // Post content is markup by nature: it prints as markup, through wp_kses_post (what WordPress applies to
        // content authors without unfiltered_html), never raw. Everything else a function returns is text.
        $twig->addFunction(new TwigFunction('get_the_content', [$this, 'getTheContent'], ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('get_post_thumbnail', [$this, 'getPostThumbnail']));
        // WordPress builds these with escaped attributes; they are the markup the function exists to print.
        $twig->addFunction(new TwigFunction('wp_get_attachment_image', 'wp_get_attachment_image', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('wp_get_attachment_url', 'wp_get_attachment_url'));

        // URL functions
        $twig->addFunction(new TwigFunction('home_url', 'home_url'));
        $twig->addFunction(new TwigFunction('site_url', 'site_url'));
        $twig->addFunction(new TwigFunction('admin_url', 'admin_url'));
        $twig->addFunction(new TwigFunction('plugins_url', 'plugins_url'));

        // User functions
        $twig->addFunction(new TwigFunction('get_avatar', 'get_avatar', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('get_avatar_url', 'get_avatar_url'));
        $twig->addFunction(new TwigFunction('is_user_logged_in', 'is_user_logged_in'));
        $twig->addFunction(new TwigFunction('current_user_can', 'current_user_can'));

        // Date/Time functions
        $twig->addFunction(new TwigFunction('date_i18n', 'date_i18n'));
        $twig->addFunction(new TwigFunction('human_time_diff', 'human_time_diff'));
        $twig->addFunction(new TwigFunction('current_time', 'current_time'));

        // SECURITY: do_shortcode, do_action, apply_filters, get_option removed
        // These allow arbitrary code execution via shortcodes/hooks and database reads

        // Custom EWB functions
        $twig->addFunction(new TwigFunction('put_items', [$this, 'putItems'], ['needs_context' => true, 'is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('get_items', [$this, 'getItems'], ['needs_context' => true]));
        $twig->addFunction(new TwigFunction('debug', [$this, 'debug'], ['needs_context' => true]));
        $twig->addFunction(new TwigFunction('icon', [$this, 'renderIcon'], ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('image', [$this, 'renderImage'], ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('render_attr', [$this, 'renderAttributes'], ['is_safe' => ['html']]));

        // Component function for design system
        $twig->addFunction(new TwigFunction('component', [$this, 'renderComponent'], ['is_safe' => ['html']]));
    }

    /**
     * Register custom Twig filters
     *
     * @param Environment $twig Twig environment
     */
    private function registerFilters(Environment $twig): void {
        // Text filters
        $twig->addFilter(new TwigFilter('truncate', [$this, 'truncate']));
        $twig->addFilter(new TwigFilter('words', [$this, 'limitWords']));
        $twig->addFilter(new TwigFilter('excerpt', [$this, 'createExcerpt']));

        // WordPress filters
        $twig->addFilter(new TwigFilter('wpautop', 'wpautop'));
        $twig->addFilter(new TwigFilter('wptexturize', 'wptexturize'));
        $twig->addFilter(new TwigFilter('strip_shortcodes', 'strip_shortcodes'));
        // SECURITY: do_shortcode filter removed - allows arbitrary code execution via shortcodes
        $twig->addFilter(new TwigFilter('antispambot', 'antispambot'));

        // Escaping filters. Their output is already escaped for HTML, so it is marked safe: with autoescape
        // on, a template that escapes explicitly (`{{ x|esc_html }}`) is not escaped a second time.
        $twig->addFilter(new TwigFilter('esc_html', 'esc_html', ['is_safe' => ['html']]));
        $twig->addFilter(new TwigFilter('esc_attr', 'esc_attr', ['is_safe' => ['html']]));
        $twig->addFilter(new TwigFilter('esc_url', 'esc_url', ['is_safe' => ['html']]));
        $twig->addFilter(new TwigFilter('esc_js', 'esc_js', ['is_safe' => ['html', OutputEscaper::JS]]));

        // Context escapers. TemplateEscaper wraps a `{{ }}` in one of these when it sits in a <style>, a <script>, a
        // URL / event-handler / style / srcdoc attribute or between attributes. Each returns a finished value for
        // its context, so none is escaped again ('all').
        $twig->addFilter(new TwigFilter('ewb_css', [OutputEscaper::class, 'css'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_js', [OutputEscaper::class, 'js'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_js_value', [OutputEscaper::class, 'jsValue'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_js_literal', [OutputEscaper::class, 'text'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_js_foreign', [OutputEscaper::class, 'jsForeign'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_css_foreign', [OutputEscaper::class, 'cssForeign'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_js_value_attr', [OutputEscaper::class, 'jsValueAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_js_literal_attr', [OutputEscaper::class, 'jsLiteralAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_attr', [OutputEscaper::class, 'attr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_attr_key', [OutputEscaper::class, 'attrKey'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_tag_name', [OutputEscaper::class, 'tagName'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_tag_suffix', [OutputEscaper::class, 'tagSuffix'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_attr_slug', [OutputEscaper::class, 'attrSlug'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_url_attr', [OutputEscaper::class, 'urlAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_url_scheme', [OutputEscaper::class, 'urlScheme'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_css_value', [OutputEscaper::class, 'cssValue'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_css_string', [OutputEscaper::class, 'cssString'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_css_value_attr', [OutputEscaper::class, 'cssValueAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_css_value_foreign', [OutputEscaper::class, 'cssValueForeign'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_css_string_foreign', [OutputEscaper::class, 'cssStringForeign'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_css_string_attr', [OutputEscaper::class, 'cssStringAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_url_scheme_none', static fn ($value): string => '', ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_esc_js_attr', [OutputEscaper::class, 'escJsAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_js_attr', [OutputEscaper::class, 'jsAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_css_attr', [OutputEscaper::class, 'cssAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_srcdoc_attr', [OutputEscaper::class, 'srcdocAttr'], ['is_safe' => ['all']]));
        $twig->addFilter(new TwigFilter('ewb_attr_name', [OutputEscaper::class, 'bareAttr'], ['is_safe' => ['all']]));

        // Twig's json_encode, but safe to print inside a <script> or a js template: `<` is \u003C, so the JSON
        // cannot write `</script>`. The result is a JS literal, so it is not escaped again as a js string.
        $twig->addFilter(new TwigFilter('json_encode', [$this, 'jsonEncode'], ['is_safe' => [OutputEscaper::JS]]));
        $twig->addFilter(new TwigFilter('sanitize_title', 'sanitize_title'));
        $twig->addFilter(new TwigFilter('sanitize_html_class', 'sanitize_html_class'));

        // Date filters
        $twig->addFilter(new TwigFilter('wpdate', [$this, 'formatDate']));
        $twig->addFilter(new TwigFilter('time_ago', [$this, 'timeAgo']));

        // Numeric filters
        $twig->addFilter(new TwigFilter('number_format', 'number_format_i18n'));
        $twig->addFilter(new TwigFilter('size_format', 'size_format'));

        // Array filters
        $twig->addFilter(new TwigFilter('pluck', [$this, 'pluck']));
        $twig->addFilter(new TwigFilter('where', [$this, 'where']));

        // Responsive filter
        $twig->addFilter(new TwigFilter('responsive', [$this, 'getResponsiveValue'], ['needs_context' => true]));
    }

    // ========================
    // Custom Functions
    // ========================

    /**
     * Get post thumbnail HTML or URL
     *
     * @param int|null $post_id Post ID (or null for current post)
     * @param string $size Image size
     * @param bool $url_only Return URL only instead of img tag
     * @return string
     */
    public function getPostThumbnail(?int $post_id = null, string $size = 'thumbnail', bool $url_only = false) {
        if ($url_only) {
            return get_the_post_thumbnail_url($post_id, $size) ?: ''; // a URL: escaped where it is printed
        }
        // WordPress-built <img>, like wp_get_attachment_image() (is_safe): printed as markup, not as visible tags.
        return new \Twig\Markup(get_the_post_thumbnail($post_id, $size) ?: '', 'UTF-8');
    }

    /**
     * Output items using a template (similar to Unlimited Elements put_items)
     *
     * @param array $context Twig context
     * @param string $separator Separator between items
     * @return string
     */
    public function putItems(array $context, string $separator = ''): string {
        $items = $context['items'] ?? [];

        if (empty($items)) {
            return '';
        }

        $output = [];

        foreach ($items as $index => $item) {
            // This would need the item template to be set
            // For now, return JSON representation
            if (is_array($item) || is_object($item)) {
                $output[] = '<pre>' . esc_html(print_r($item, true)) . '</pre>';
            } else {
                $output[] = esc_html($item);
            }
        }

        return implode($separator, $output);
    }

    /**
     * Get items from context
     *
     * @param array $context Twig context
     * @param int|null $limit Limit number of items
     * @param int $offset Offset
     * @return array
     */
    public function getItems(array $context, ?int $limit = null, int $offset = 0): array {
        $items = $context['items'] ?? [];

        if ($offset > 0) {
            $items = array_slice($items, $offset);
        }

        if ($limit !== null) {
            $items = array_slice($items, 0, $limit);
        }

        return $items;
    }

    /**
     * Debug output (only in development)
     *
     * @param array $context Twig context
     * @param mixed $var Variable to debug
     * @return string
     */
    public function debug(array $context, $var = null): string {
        if (!WP_DEBUG) {
            return '';
        }

        $data = $var ?? $context;
        return '<pre>' . esc_html(print_r($data, true)) . '</pre>';
    }

    /**
     * Render an icon
     *
     * @param array|string $icon Icon data (Elementor format) or icon class
     * @param array $attributes Additional attributes
     * @return string
     */
    public function renderIcon($icon, array $attributes = []): string {
        if (is_string($icon)) {
            $class = 'ewb-icon ' . esc_attr($icon);
            $attr_string = $this->buildAttributes(array_merge(['class' => $class], $attributes));
            return '<i ' . $attr_string . '></i>';
        }

        if (is_array($icon)) {
            // Elementor icon format
            if (!empty($icon['library']) && !empty($icon['value'])) {
                if ($icon['library'] === 'svg') {
                    // SVG icon
                    if (!empty($icon['value']['url'])) {
                        return '<img src="' . esc_url($icon['value']['url']) . '" alt=""' . $this->buildAttributes($attributes) . '>';
                    }
                } else {
                    // Font icon
                    $class = 'ewb-icon ' . esc_attr($icon['value']);
                    $attr_string = $this->buildAttributes(array_merge(['class' => $class], $attributes));
                    return '<i ' . $attr_string . '></i>';
                }
            }
        }

        return '';
    }

    /**
     * Render an image
     *
     * @param array|string|int $image Image data, URL, or attachment ID
     * @param string $size Image size
     * @param array $attributes Additional attributes
     * @return string
     */
    public function renderImage($image, string $size = 'full', array $attributes = []): string {
        // An image/media setting reaches templates as a UrlSetting (X7).
        $image = UrlSetting::unwrap($image);

        // Handle attachment ID
        if (is_numeric($image)) {
            return wp_get_attachment_image((int) $image, $size, false, $attributes);
        }

        // Handle URL string
        if (is_string($image)) {
            $attr_string = $this->buildAttributes(array_merge([
                'src' => esc_url($image),
                'alt' => '',
            ], $attributes));
            return '<img ' . $attr_string . '>';
        }

        // Handle Elementor image format
        if (is_array($image)) {
            if (!empty($image['id'])) {
                return wp_get_attachment_image((int) $image['id'], $size, false, $attributes);
            }
            if (!empty($image['url'])) {
                $attr_string = $this->buildAttributes(array_merge([
                    'src' => esc_url($image['url']),
                    'alt' => $image['alt'] ?? '',
                ], $attributes));
                return '<img ' . $attr_string . '>';
            }
        }

        return '';
    }

    // ========================
    // Custom Filters
    // ========================

    /**
     * Truncate text to a specified number of characters
     *
     * @param string $text Text to truncate
     * @param int $length Maximum length
     * @param string $suffix Suffix to append
     * @param bool $preserve_words Preserve whole words
     * @return string
     */
    public function truncate(string $text, int $length = 100, string $suffix = '...', bool $preserve_words = true): string {
        $text = wp_strip_all_tags($text);

        if (mb_strlen($text) <= $length) {
            return $text;
        }

        $truncated = mb_substr($text, 0, $length);

        if ($preserve_words) {
            $last_space = mb_strrpos($truncated, ' ');
            if ($last_space !== false) {
                $truncated = mb_substr($truncated, 0, $last_space);
            }
        }

        return rtrim($truncated) . $suffix;
    }

    /**
     * Limit text to a specified number of words
     *
     * @param string $text Text to limit
     * @param int $count Number of words
     * @param string $suffix Suffix to append
     * @return string
     */
    public function limitWords(string $text, int $count = 20, string $suffix = '...'): string {
        return wp_trim_words($text, $count, $suffix);
    }

    /**
     * Create an excerpt from text
     *
     * @param string $text Text to create excerpt from
     * @param int $length Length in characters
     * @return string
     */
    public function createExcerpt(string $text, int $length = 150): string {
        // Builder tags first (text kept): unregistered ones survive strip_shortcodes,
        // registered enclosing ones would be dropped with their content.
        $text = wp_strip_all_tags(\WPOS\Seo\ContentFacts::stripBuilderShortcodes($text));
        $text = strip_shortcodes($text);
        return $this->truncate($text, $length);
    }

    /**
     * Format a date using WordPress settings
     *
     * @param mixed $date Date string or timestamp
     * @param string|null $format Date format (null for WordPress default)
     * @return string
     */
    public function formatDate($date, ?string $format = null): string {
        if (empty($date)) {
            return '';
        }

        if ($format === null) {
            $format = get_option('date_format');
        }

        // Convert to timestamp if string
        if (is_string($date)) {
            $timestamp = strtotime($date);
        } else {
            $timestamp = (int) $date;
        }

        return date_i18n($format, $timestamp);
    }

    /**
     * Format as "time ago"
     *
     * @param mixed $date Date string or timestamp
     * @return string
     */
    public function timeAgo($date): string {
        if (empty($date)) {
            return '';
        }

        // Convert to timestamp if string
        if (is_string($date)) {
            $timestamp = strtotime($date);
        } else {
            $timestamp = (int) $date;
        }

        // Use time() instead of deprecated current_time('timestamp')
        return human_time_diff($timestamp, time()) . ' ' . __('ago', 'ai-agent-for-wpos');
    }

    /**
     * Pluck a key from array of arrays/objects
     *
     * @param array $array Input array
     * @param string $key Key to pluck
     * @return array
     */
    public function pluck(array $array, string $key): array {
        // wp_list_pluck() reads an object's properties; a gallery's images are UrlSettings (X7), read as arrays.
        return wp_list_pluck(array_map([UrlSetting::class, 'unwrap'], $array), $key);
    }

    /**
     * Filter array by key/value
     *
     * @param array $array Input array
     * @param string $key Key to filter by
     * @param mixed $value Value to match
     * @return array
     */
    public function where(array $array, string $key, $value): array {
        // Matched as arrays (see pluck()); the items themselves come back unchanged.
        return array_intersect_key($array, wp_list_filter(array_map([UrlSetting::class, 'unwrap'], $array), [$key => $value]));
    }

    /**
     * Get responsive control value for a specific device
     * Usage in templates: {{ settings.margin|responsive('tablet') }}
     *
     * @param array $context Twig context (contains settings)
     * @param mixed $value Control value (from settings.control_name)
     * @param string $device Device: desktop, tablet, or mobile
     * @param string|null $control_name Optional control name (auto-detected from context)
     * @return mixed Responsive value for the specified device
     */
    public function getResponsiveValue(array $context, $value, string $device = 'desktop', ?string $control_name = null): mixed {
        // Load ResponsiveControlHandler
        require_once dirname(__DIR__) . '/Control/ResponsiveControlHandler.php';

        // Get settings from context
        $settings = $context['settings'] ?? [];

        // If control name is not provided, try to detect it
        // This requires the control name to be tracked during template parsing
        // For now, we'll require explicit control name or use value as-is
        if ($device === 'desktop') {
            return $value;
        }

        // Try to find device-specific value in settings
        // We need to determine the control name from the context
        // For simplicity, we'll search for matching values in settings
        foreach ($settings as $key => $settingValue) {
            if ($settingValue === $value) {
                // Found the control, now check for device variant
                $deviceKey = $key . '_' . $device;
                if (isset($settings[$deviceKey])) {
                    return $settings[$deviceKey];
                }
            }
        }

        // Fallback: return the original value
        return $value;
    }

    // ========================
    // Helpers
    // ========================

    /**
     * The `json_encode` filter (see registerFilters()).
     *
     * @param mixed $value
     * @param int   $flags json_encode flags
     * @return string
     */
    public function jsonEncode($value, int $flags = 0): string {
        $json = json_encode($value, $flags | JSON_HEX_TAG);

        return $json === false ? 'null' : $json;
    }

    /**
     * `get_the_content()`, sanitised: the post body as markup, as far as
     * wp_kses_post allows.
     *
     * @param mixed ...$args get_the_content arguments
     * @return string
     */
    public function getTheContent(...$args): string {
        return wp_kses_post((string) get_the_content(...$args));
    }

    /**
     * Render a component by name
     *
     * This function allows widgets and templates to include reusable components.
     * Components are rendered with provided props merged with default values.
     *
     * Usage in Twig templates:
     * {{ component('button', {label: 'Click me', variant: 'primary'}) }}
     *
     * @param string $name Component name
     * @param array $props Props to pass to the component
     * @return string Rendered HTML (with CSS on first use)
     */
    public function renderComponent(string $name, array $props = []): string {
        // Get component from repository
        $component = $this->getComponentRepository()->findByName($name);

        if (!$component) {
            return "<!-- Component '{$name}' not found -->";
        }

        if (!$component['is_active']) {
            return "<!-- Component '{$name}' is inactive -->";
        }

        // Merge props with defaults from schema
        $mergedProps = $this->mergePropsWithDefaults($props, $component['props']);

        // Render the component HTML
        try {
            $twig = new TwigEngine();
            $html = $twig->render(
                'component_' . $name,
                $component['html_template'],
                ['props' => $mergedProps]
            );
        } catch (\Exception $e) {
            return "<!-- Error rendering component '{$name}': " . esc_html($e->getMessage()) . " -->";
        }

        // Include component CSS (deduplicated - only once per page)
        $output = '';
        if (!isset(self::$includedComponentCss[$name]) && !empty($component['css_template'])) {
            self::$includedComponentCss[$name] = true;
            $sanitizedCss = $this->sanitizeCss($component['css_template']);
            $escapedName = esc_attr($name);
            $output .= "<style data-component=\"{$escapedName}\">\n";
            $output .= $sanitizedCss;
            $output .= "\n</style>\n";
        }

        $output .= $html;

        return $output;
    }

    /**
     * Sanitize CSS content to prevent XSS and CSS injection
     *
     * @param string $css CSS content
     * @return string Sanitized CSS
     */
    private function sanitizeCss(string $css): string {
        // Remove any HTML tags completely
        $css = wp_strip_all_tags($css);

        // Remove null bytes and control characters
        $css = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $css);

        // Remove javascript: protocol (various obfuscations)
        $css = preg_replace('/j\s*a\s*v\s*a\s*s\s*c\s*r\s*i\s*p\s*t\s*:/i', '', $css);

        // Remove vbscript: protocol
        $css = preg_replace('/vbscript\s*:/i', '', $css);

        // Remove data: URIs (can contain scripts)
        $css = preg_replace('/data\s*:[^;)}\s]*/i', 'data:blocked', $css);

        // Remove expression() (IE vulnerability)
        $css = preg_replace('/expression\s*\(/i', 'blocked(', $css);

        // Remove behavior: (IE vulnerability)
        $css = preg_replace('/behavior\s*:/i', 'blocked:', $css);

        // Remove -moz-binding (Firefox vulnerability)
        $css = preg_replace('/-moz-binding\s*:/i', 'blocked:', $css);

        // Remove @import (prevents loading external stylesheets)
        $css = preg_replace('/@import\s+/i', '/* import blocked */ ', $css);

        // Remove </style> tags that could break out
        $css = preg_replace('/<\/?\s*style[^>]*>/i', '', $css);

        // Remove HTML comments
        $css = preg_replace('/<!--.*?-->/s', '', $css);

        return $css;
    }

    /**
     * Get the component repository instance
     *
     * @return ComponentRepository
     */
    private function getComponentRepository(): ComponentRepository {
        if ($this->componentRepository === null) {
            $this->componentRepository = new ComponentRepository();
        }
        return $this->componentRepository;
    }

    /**
     * Merge provided props with default values from schema
     *
     * @param array $props Provided props
     * @param array $schema Props schema with defaults
     * @return array Merged props
     */
    private function mergePropsWithDefaults(array $props, array $schema): array {
        $merged = [];

        // First, add all defaults from schema
        foreach ($schema as $propName => $definition) {
            if (isset($definition['default'])) {
                $merged[$propName] = $definition['default'];
            }
        }

        // Then override with provided props
        foreach ($props as $propName => $value) {
            $merged[$propName] = $value;
        }

        return $merged;
    }

    /**
     * Reset the included component CSS tracking
     *
     * Call this at the start of a new page render to ensure
     * component CSS is included fresh.
     */
    public static function resetComponentCss(): void {
        self::$includedComponentCss = [];
    }

    /**
     * Build HTML attributes string from array
     *
     * @param array $attributes Attributes array
     * @return string
     */
    private function buildAttributes(array $attributes): string {
        $attr_parts = [];

        foreach ($attributes as $name => $value) {
            if ($value === true) {
                $attr_parts[] = esc_attr($name);
            } elseif ($value !== false && $value !== null) {
                $attr_parts[] = esc_attr($name) . '="' . esc_attr($value) . '"';
            }
        }

        return implode(' ', $attr_parts);
    }

    /**
     * Render HTML attributes for an element
     *
     * This function is used in Twig templates to output pre-built HTML attributes
     * with automatic sanitization and merging.
     *
     * Usage in templates:
     * <div {{ render_attr('wrapper') }}></div>
     *
     * @param string $element Element key (e.g., 'wrapper', 'content', 'title')
     * @return string Sanitized HTML attributes string
     */
    public function renderAttributes(string $element): string {
        if ($this->attributeManager === null) {
            return '';
        }

        return $this->attributeManager->renderAttributes($element);
    }
}
