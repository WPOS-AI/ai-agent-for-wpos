<?php
/**
 * Twig Engine Wrapper
 *
 * @package WPOS
 */

namespace WPOS\Template;

defined('ABSPATH') || exit;

use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Error\Error as TwigError;
use Twig\Extension\SandboxExtension;
use Twig\Runtime\EscaperRuntime;
use Twig\Sandbox\SecurityPolicy;

/**
 * Wrapper class for Twig template engine
 */
class TwigEngine {

    /**
     * Twig extension instance
     */
    private ?TwigExtensions $extensions = null;

    /**
     * Render a template string with given parameters
     *
     * @param string $name Template name (for identification)
     * @param string $template Template content
     * @param array $params Template parameters
     * @return string Rendered output
     * @throws TwigError
     */
    public function render(string $name, string $template, array $params): string {
        // Skip empty templates
        if (empty(trim($template))) {
            return '';
        }

        // Create environment for this render
        $env = $this->createEnvironment([$name => $template]);

        // Render and return
        return $env->render($name, $params);
    }

    /**
     * Render multiple templates with given parameters
     *
     * @param array $templates Array of name => template content
     * @param array $params Template parameters
     * @return array Array of name => rendered output
     * @throws TwigError
     */
    public function renderMultiple(array $templates, array $params): array {
        // Filter out empty templates
        $filtered_templates = array_filter($templates, function($template) {
            return !empty(trim($template));
        });

        if (empty($filtered_templates)) {
            return array_fill_keys(array_keys($templates), '');
        }

        // Create environment with all templates
        $env = $this->createEnvironment($filtered_templates);

        // Render each template
        $output = [];
        foreach ($templates as $name => $template) {
            if (isset($filtered_templates[$name])) {
                $output[$name] = $env->render($name, $params);
            } else {
                $output[$name] = '';
            }
        }

        return $output;
    }

    /**
     * Create a Twig environment with given templates
     *
     * SECURITY: every value a template prints is escaped for the context it is
     * printed in, automatically (D1: blanket autoescape). Before this,
     * autoescape was off and only a template that remembered |esc_html on
     * every value was safe: a setting value written by anyone who can edit a
     * page was stored XSS (X1). Now:
     * - html template: `html` strategy (OutputEscaper::html, which leaves an
     *   existing entity alone, as esc_html does), and TemplateEscaper wraps
     *   the `{{ }}`s inside <style>, <script>, URL / on* / style / srcdoc
     *   attributes and quotes unquoted attribute values;
     * - css template: OutputEscaper::css; js template: OutputEscaper::js;
     * - the four esc_* filters are marked safe, so a template that already
     *   escapes is not escaped twice.
     * Anything else a template wants to print as markup goes through a
     * control its author declared rich text (wysiwyg, or text/textarea whose
     * default carries a tag; sanitised by OutputEscaper::richTextSettings()),
     * or a helper that returns safe HTML (icon(), image(), component(),
     * render_attr()).
     *
     * Layer 2 Cache: Twig compilation cached persistently
     *
     * @param array $templates Array of name => template content
     * @return Environment
     */
    private function createEnvironment(array $templates): Environment {
        // Create array loader with templates: the code Twig compiles is the
        // template plus the per-context escaping TemplateEscaper adds.
        $prepared = [];
        foreach ($templates as $templateName => $code) {
            $prepared[$templateName] = TemplateEscaper::prepare((string) $templateName, (string) $code);
        }
        $loader = new ArrayLoader($prepared);

        // Layer 2 Cache: compiled Twig classes stored in DB, loaded via temp files.
        // Works on restrictive hosts (WP Engine, etc.) where wp-content is read-only.
        $env = new TwigEnvironment($loader, [
            'debug' => WP_DEBUG,
            // SECURITY: the css and js templates escape as css and js, everything else as html.
            'autoescape' => static function (string $templateName) {
                return $templateName === 'css' ? OutputEscaper::CSS : ($templateName === 'js' ? OutputEscaper::JS : 'html');
            },
            'strict_variables' => false,
            'cache' => new DatabaseCache(),
            'auto_reload' => true,
        ]);

        // Add extensions
        $this->getExtensions()->register($env);

        $escapers = $env->getRuntime(EscaperRuntime::class);
        $escapers->setEscaper(OutputEscaper::CSS, static fn ($value): string => OutputEscaper::css($value));
        $escapers->setEscaper(OutputEscaper::JS, static fn ($value): string => OutputEscaper::js($value));

        // SECURITY: Enable Twig sandbox to prevent dangerous operations
        $this->enableSandbox($env);

        /**
         * Action hook to add custom Twig extensions
         *
         * @param Environment $env Twig environment
         */
        do_action('wpos/twig/extensions', $env);

        return $env;
    }

    /**
     * Enable Twig sandbox with security policy
     *
     * Prevents dangerous Twig functions/tags/filters from being used
     *
     * @param Environment $env Twig environment
     */
    private function enableSandbox(Environment $env): void {
        // Define allowed tags (control structures)
        $allowedTags = ['if', 'for', 'set', 'endif', 'endfor', 'endset', 'else', 'elseif'];

        // Define allowed filters (safe transformations)
        $allowedFilters = [
            'escape', 'e', 'esc_html', 'esc_attr', 'esc_url', 'esc_js',
            'date', 'upper', 'lower', 'length', 'join', 'split',
            'trim', 'title', 'capitalize', 'nl2br', 'striptags',
            'first', 'last', 'slice', 'default', 'replace',
            'json_encode', 'keys', 'merge', 'responsive',
            'render_attrs', // Custom filter from TwigExtensions
            // Context escapers TemplateEscaper wraps around a value (see TwigExtensions)
            'ewb_css', 'ewb_js', 'ewb_js_value', 'ewb_js_literal', 'ewb_js_foreign', 'ewb_css_foreign', 'ewb_js_value_attr',
            'ewb_js_literal_attr', 'ewb_attr', 'ewb_attr_key', 'ewb_attr_slug', 'ewb_tag_name', 'ewb_tag_suffix', 'ewb_url_attr', 'ewb_url_scheme', 'ewb_url_scheme_none', 'ewb_css_value', 'ewb_css_string', 'ewb_css_value_attr', 'ewb_css_string_attr', 'ewb_css_value_foreign', 'ewb_css_string_foreign', 'ewb_esc_js_attr', 'ewb_js_attr', 'ewb_css_attr', 'ewb_srcdoc_attr', 'ewb_attr_name',
        ];

        // Define allowed functions (safe helpers + custom TwigExtensions functions)
        $allowedFunctions = [
            'range',
            // Custom widget functions
            'component', 'icon', 'image', 'render_attr',
            'put_items', 'get_items', 'debug',
            // WordPress content
            'get_permalink', 'get_the_title', 'get_the_excerpt', 'get_the_content',
            'get_post_thumbnail', 'wp_get_attachment_image', 'wp_get_attachment_url',
            // WordPress URLs
            'home_url', 'site_url', 'admin_url', 'plugins_url',
            // WordPress user
            'get_avatar', 'get_avatar_url', 'is_user_logged_in', 'current_user_can',
            // WordPress date/time
            'date_i18n', 'human_time_diff', 'current_time',
        ];

        // Define allowed methods (empty = none allowed)
        $allowedMethods = [];

        // Define allowed properties (empty = all allowed for now)
        $allowedProperties = [];

        // Create security policy
        $policy = new WidgetSecurityPolicy(new SecurityPolicy(
            $allowedTags,
            $allowedFilters,
            $allowedMethods,
            $allowedProperties,
            $allowedFunctions
        ));

        // Add sandbox extension with policy
        $sandbox = new SandboxExtension($policy, true); // true = enable sandbox by default
        $env->addExtension($sandbox);
    }

    /**
     * Get the Twig extensions instance
     *
     * @return TwigExtensions
     */
    private function getExtensions(): TwigExtensions {
        if ($this->extensions === null) {
            $this->extensions = new TwigExtensions();
        }
        return $this->extensions;
    }

    /**
     * Set attribute manager on Twig extensions
     *
     * @param RenderAttributeManager $manager Attribute manager instance
     * @return void
     */
    public function setAttributeManager(RenderAttributeManager $manager): void {
        $this->getExtensions()->setAttributeManager($manager);
    }

    /**
     * Validate a template syntax
     *
     * @param string $template Template content
     * @return array Array with 'valid' bool and 'error' string if invalid
     */
    public function validate(string $template): array {
        try {
            $loader = new ArrayLoader(['test' => $template]);
            $env = new Environment($loader, ['autoescape' => false]);

            // Try to tokenize and parse the template
            $tokens = $env->tokenize($env->getLoader()->getSourceContext('test'));
            $env->parse($tokens);

            return [
                'valid' => true,
                'error' => null,
            ];
        } catch (TwigError $e) {
            return [
                'valid' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Get available Twig variables documentation
     *
     * @return array
     */
    public function getAvailableVariables(): array {
        return [
            'Widget Variables' => [
                'uc_id' => 'Unique widget ID for this instance',
                'uc_num_items' => 'Number of items from data source',
            ],
            'Data Source Variables' => [
                'items' => 'Array of items from the configured data source',
                'item' => 'Current item when iterating (inside {% for item in items %})',
            ],
            'WordPress Variables' => [
                'site_url' => 'WordPress site URL',
                'home_url' => 'WordPress home URL',
                'current_user' => 'Current logged-in user object (or null)',
            ],
        ];
    }
}
