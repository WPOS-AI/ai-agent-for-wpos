<?php
/**
 * Template Part Provider for Full Site Editing
 *
 * Makes WPOS header/footer pages discoverable in the WordPress Site Editor
 * (Appearance > Editor > Template Parts).
 *
 * @package WPOS\Gutenberg
 */

namespace WPOS\Gutenberg;

defined('ABSPATH') || exit;

use WP_Block_Template;
use WPOS\WpMcp\SiteHeaderFooter;

class TemplatePartProvider
{
    /**
     * The parts' slugs. A template-part block only renders a part of the
     * ACTIVE theme (core/template-part resolves `<stylesheet>//<slug>`), so
     * the parts are served under the active theme, with slugs of their own
     * so they never stand in for the theme's `header`/`footer`. They used to
     * be `wpcursor-ewb//header`, which the Site Editor listed and the front
     * end rendered empty (#412 review).
     */
    // Saved in post content as template-part slugs; content is never rewritten, so these keep their pre-rename names (REBRAND constraint 3).
    public const SLUGS = ['header' => 'wpcursor-header', 'footer' => 'wpcursor-footer'];

    /** The id the parts had before; still answered for anything that saved it. */
    private const LEGACY_THEME = 'wpcursor-ewb'; // pre-rename template-part theme id, still saved in content (old-name alias)

    /**
     * Register template part filters
     */
    public function register(): void
    {
        add_filter('get_block_templates', [$this, 'addTemplateParts'], 10, 3);
        add_filter('get_block_file_template', [$this, 'getTemplatePart'], 10, 3);
    }

    /** `<active theme>//wpcursor-<area>`: the id a template-part block of the active theme resolves. */
    public static function partId(string $area): string
    {
        return get_stylesheet() . '//' . self::SLUGS[$area];
    }

    /**
     * Add WPOS template parts to the template list
     *
     * @param array  $templates     Existing templates
     * @param array  $query         Template query parameters
     * @param string $template_type Template type (wp_template or wp_template_part)
     * @return array Modified templates array
     */
    public function addTemplateParts(array $templates, array $query, string $template_type): array
    {
        if ($template_type !== 'wp_template_part') {
            return $templates;
        }

        $settings = (new SiteHeaderFooter())->getSettings();
        $listed = [];
        foreach ($templates as $template) {
            if (is_object($template) && isset($template->id)) {
                $listed[(string) $template->id] = true;
            }
        }

        foreach (['header', 'footer'] as $area) {
            // The listing names the parts; it does not render their content (that
            // ran the_content over the whole header and footer on every listing),
            // and it only names parts a visitor could see anyway (GB-TPP).
            if (!$this->isServed($settings, $area) || isset($listed[self::partId($area)])) {
                continue; // an edited copy saved from the Site Editor is already listed
            }
            if (!empty($query['area']) && $query['area'] !== $area) {
                continue;
            }
            if (!empty($query['slug__in']) && !in_array(self::SLUGS[$area], (array) $query['slug__in'], true)) {
                continue;
            }
            if (!empty($query['slug__not_in']) && in_array(self::SLUGS[$area], (array) $query['slug__not_in'], true)) {
                continue;
            }
            $templates[] = $this->buildTemplatePart($area, (int) $settings[$area . '_page_id'], false);
        }

        return $templates;
    }

    /**
     * Get a specific template part by ID
     *
     * @param WP_Block_Template|null $template   The template object
     * @param string                 $id         Template ID
     * @param string                 $template_type Template type
     * @return WP_Block_Template|null
     */
    public function getTemplatePart($template, string $id, string $template_type)
    {
        if ($template_type !== 'wp_template_part') {
            return $template;
        }

        foreach (['header', 'footer'] as $area) {
            if ($id !== self::partId($area) && $id !== self::LEGACY_THEME . '//' . $area) {
                continue;
            }
            $settings = (new SiteHeaderFooter())->getSettings();

            return $this->isServed($settings, $area)
                ? $this->buildTemplatePart($area, (int) $settings[$area . '_page_id'])
                : $template;
        }

        return $template;
    }

    /** Whether the $area page is set, enabled and public. */
    private function isServed(array $settings, string $area): bool
    {
        return !empty($settings[$area . '_page_id']) && !empty($settings[$area . '_enabled'])
            && $this->isPublic((int) $settings[$area . '_page_id']);
    }

    /**
     * Whether a header/footer page may be exposed as a template part: a
     * published, unprotected page. A draft, private, scheduled or
     * password-protected page is not public, and the template-part list is
     * readable by everyone who can open the Site Editor (GB-TPP).
     */
    private function isPublic(int $pageId): bool
    {
        $page = get_post($pageId);

        return $page instanceof \WP_Post
            && $page->post_status === 'publish'
            && (string) $page->post_password === '';
    }

    /**
     * Build a WP_Block_Template for a header/footer page
     *
     * @param string $area   Template area ('header' or 'footer')
     * @param int    $pageId WordPress page ID
     * @param bool   $withContent Render the page's content into the template (false for listings)
     * @return WP_Block_Template
     */
    private function buildTemplatePart(string $area, int $pageId, bool $withContent = true): WP_Block_Template
    {
        $page = get_post($pageId);

        $template = new WP_Block_Template();
        $template->id             = self::partId($area);
        $template->theme          = get_stylesheet();
        $template->slug           = self::SLUGS[$area];
        $template->title          = $page ? $page->post_title : ucfirst($area);
        $template->area           = $area;
        $template->type           = 'wp_template_part';
        $template->source         = 'plugin';
        $template->origin         = 'plugin';
        $template->content        = ($page && $withContent) ? SiteHeaderFooter::templatePartContent($pageId) : '';
        $template->has_theme_file = false;
        $template->is_custom      = true;

        return $template;
    }
}
