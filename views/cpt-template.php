<?php
/**
 * CPT Template - Renders Elementor page content for CPT single/archive views
 *
 * This template is loaded when a custom post type single or archive page
 * has a custom Elementor template assigned via CptTemplateTools.
 *
 * On block themes core's get_header()/get_footer() are never called: those
 * themes have no header.php/footer.php, so core falls back to the deprecated
 * wp-includes/theme-compat files (PG-024). The theme's header/footer template
 * parts are rendered as blocks instead, or SiteHeaderFooter renders directly.
 *
 * @package WPOS
 */

defined('ABSPATH') || exit;

// Get the template page ID
$templatePageId = $GLOBALS['wpos_cpt_template_page_id'] ?? 0;

if (!$templatePageId) {
    // Fallback to theme's index.php
    get_template_part('index');
    return;
}

// Get the context
$context = \WPOS\WpMcp\CptTemplateLoader::getCurrentContext();
$isSingle = $context && $context['type'] === 'single';
$isArchive = $context && $context['type'] === 'archive';
$postType = $context['post_type'] ?? '';

// Check if the template page uses Elementor Canvas (full-screen, no header/footer)
$elementorTemplateType = get_post_meta($templatePageId, '_elementor_template_type', true);
$isCanvasMode = ($elementorTemplateType === 'elementor_canvas');

// Also check the page template setting (for themes that use this)
$pageTemplate = get_post_meta($templatePageId, '_wp_page_template', true);
$isCanvasTemplate = ($pageTemplate === 'elementor_canvas' || strpos($pageTemplate, 'canvas') !== false);

$useCanvas = $isCanvasMode || $isCanvasTemplate;
$isBlockTheme = function_exists('wp_is_block_theme') && wp_is_block_theme();
// Block theme, standard mode: the page is wrapped in .wp-site-blocks like
// core's template-canvas.php (theme.json layout and spacing styles target it),
// whichever of our shell or the site header/footer override prints the
// document. Opened once right after <body>, closed once before the footer
// override's </body> or after the theme footer part, so every header/footer
// override combination yields balanced markup.
$siteBlocksShell = !$useCanvas && $isBlockTheme;
// Whichever shell prints <body> (ours or the site header override), its skip
// link jumps to the content wrapper (PG-023). A classic theme's own header
// brings its own skip link.
// Pre-rename element id, kept as is: site CSS and #anchor links may target it, and an element has only one id (old-name alias). The wpos-* classes sit next to the old ones.
$cptContentId = 'wpcursor-cpt-template';
\WPOS\WpMcp\SiteHeaderFooter::setSkipLinkTarget($cptContentId);
$siteBlocksOpen = false;

// Get header/footer templates for this post type (only used in Canvas mode)
$headerTemplateId = null;
$footerTemplateId = null;
if ($useCanvas && $postType) {
    $mappings = get_option('wpos_cpt_templates', []);
    $headerTemplateId = $mappings[$postType]['header'] ?? null;
    $footerTemplateId = $mappings[$postType]['footer'] ?? null;
}

// Printed after the content is known, so the wrapper can be <main> without
// nesting one the theme header left open (PG-023).
ob_start();
$blockHeaderHtml = '';
if (!$useCanvas && $isBlockTheme && \WPOS\WpMcp\SiteHeaderFooter::willOverrideHeader()) {
    $headerDone = \WPOS\WpMcp\SiteHeaderFooter::renderHeaderDirect();
    if ($headerDone) {
        // The override printed DOCTYPE..<body> and the site header.
        echo '<div class="wp-site-blocks">';
        $siteBlocksOpen = true;
    }
} else {
    $headerDone = !$useCanvas && !$isBlockTheme;
    if ($headerDone) {
        // Standard mode, classic theme: use theme header
        get_header();
    }
}

if (!$headerDone) {
    // Canvas mode, or a block theme: our own shell, never theme-compat.
    // Render the block theme's header part before wp_head() so its block styles enqueue in <head>.
    if (!$useCanvas) {
        $blockHeaderHtml = \WPOS\WpMcp\SiteHeaderFooter::blockThemePart('header');
    }
    ?>
    <!DOCTYPE html>
    <html <?php language_attributes(); ?>>
    <head>
        <meta charset="<?php bloginfo('charset'); ?>">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <?php wp_head(); ?>
    </head>
    <body <?php body_class($useCanvas ? 'elementor-template-canvas wpos-cpt-canvas wpcursor-cpt-canvas' /* pre-rename class kept for site CSS (old-name alias) */ : ''); ?>>
    <?php wp_body_open(); ?>
    <?php echo \WPOS\WpMcp\SiteHeaderFooter::skipLink($cptContentId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts ?>
    <?php if ($siteBlocksShell) : ?>
    <div class="wp-site-blocks">
    <?php $siteBlocksOpen = true; endif; ?>
    <?php
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered block markup
    echo $blockHeaderHtml;
    // Render custom header template if set
    if ($useCanvas && $headerTemplateId && class_exists('\Elementor\Plugin')) {
        $headerContent = \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($headerTemplateId);
        if (!empty($headerContent)) {
            // <header> unless the template already carries one: no nested banner (PG-023).
            $cptTag = \WPOS\WpMcp\SiteHeaderFooter::landmarkWrapperTag('header', $headerContent);
            echo '<' . tag_escape($cptTag) . ' id="wpcursor-cpt-header" class="wpos-cpt-header-template wpcursor-cpt-header-template">'; // pre-rename id and class kept for site CSS (old-name alias)
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Elementor content is already escaped
            echo $headerContent;
            echo '</' . tag_escape($cptTag) . '>';
        }
    }
}

?>
<style>
    /* Ensure full width for CPT templates */
    .wpos-cpt-template-wrapper {
        width: 100%;
        max-width: 100%;
        margin: 0;
        padding: 0;
    }

    /* Override theme content width restrictions */
    .wpos-cpt-template-wrapper .elementor-section.elementor-section-boxed > .elementor-container {
        max-width: 100%;
    }

    /* Remove any theme margins/padding that might interfere */
    body.wpos-cpt-template .site-content,
    body.wpos-cpt-template .content-area,
    body.wpos-cpt-template .site-main,
    body.wpos-cpt-template #primary,
    body.wpos-cpt-template #main,
    body.wpos-cpt-template main {
        max-width: 100%;
        padding: 0;
        margin: 0;
    }

    /* Hide sidebar if theme has one */
    body.wpos-cpt-template #secondary,
    body.wpos-cpt-template .sidebar,
    body.wpos-cpt-template aside.widget-area {
        display: none;
    }
</style>

<?php
$headerHtml = (string) ob_get_clean();
ob_start();
?>
    <?php
    // Check if Elementor is active and the page is built with Elementor
    if (class_exists('\Elementor\Plugin')) {
        $elementor = \Elementor\Plugin::instance();

        // Ensure frontend is initialized
        if (!$elementor->frontend->did_register_scripts) {
            $elementor->frontend->register_scripts();
            $elementor->frontend->register_styles();
        }

        // Get the Elementor content
        $content = $elementor->frontend->get_builder_content_for_display($templatePageId);

        if (!empty($content)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Elementor content is already escaped
            echo $content;
        } else {
            // Fallback: show the page content
            $templatePage = get_post($templatePageId);
            if ($templatePage) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Content filtered through the_content
                echo apply_filters('the_content', $templatePage->post_content);
            }
        }
    } else {
        // Elementor not active, show page content
        $templatePage = get_post($templatePageId);
        if ($templatePage) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Content filtered through the_content
            echo apply_filters('the_content', $templatePage->post_content);
        }
    }
$contentHtml = (string) ob_get_clean();
$wrapperTag = \WPOS\WpMcp\SiteHeaderFooter::contentWrapperTag($headerHtml, $contentHtml);

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered template output
echo $headerHtml;
?>
<<?php echo tag_escape($wrapperTag); ?> id="<?php echo esc_attr($cptContentId); ?>" class="wpos-cpt-template-wrapper wpcursor-cpt-template-wrapper<?php /* pre-rename class, kept for site CSS (old-name alias) */ ?>" data-template-page="<?php echo esc_attr($templatePageId); ?>" data-context-type="<?php echo esc_attr($context['type'] ?? ''); ?>" data-post-type="<?php echo esc_attr($context['post_type'] ?? ''); ?>">
    <?php echo $contentHtml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</<?php echo tag_escape($wrapperTag); ?>>

<?php
if (!$useCanvas && $isBlockTheme && \WPOS\WpMcp\SiteHeaderFooter::willOverrideFooter()) {
    // Buffered so .wp-site-blocks can be closed before the override's footer
    // and </body> when it renders, and kept open for the theme footer part when not.
    ob_start();
    $footerDone = \WPOS\WpMcp\SiteHeaderFooter::renderFooterDirect();
    $directFooterHtml = (string) ob_get_clean();
    if ($footerDone && $siteBlocksOpen) {
        echo '</div>'; // .wp-site-blocks
        $siteBlocksOpen = false;
    }
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered override output
    echo $directFooterHtml;
} else {
    $footerDone = !$useCanvas && !$isBlockTheme;
    if ($footerDone) {
        // Standard mode, classic theme: use theme footer
        get_footer();
    }
}

if (!$footerDone) {
    if (!$useCanvas) {
        // Block theme: the theme's footer template part
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered block markup
        echo \WPOS\WpMcp\SiteHeaderFooter::blockThemePart('footer');
    }
    // Render custom footer template if set
    if ($useCanvas && $footerTemplateId && class_exists('\Elementor\Plugin')) {
        $footerContent = \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($footerTemplateId);
        if (!empty($footerContent)) {
            // <footer> unless the template already carries one: no nested contentinfo (PG-023).
            $cptTag = \WPOS\WpMcp\SiteHeaderFooter::landmarkWrapperTag('footer', $footerContent);
            echo '<' . tag_escape($cptTag) . ' id="wpcursor-cpt-footer" class="wpos-cpt-footer-template wpcursor-cpt-footer-template">'; // pre-rename id and class kept for site CSS (old-name alias)
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Elementor content is already escaped
            echo $footerContent;
            echo '</' . tag_escape($cptTag) . '>';
        }
    }
    if ($siteBlocksOpen) {
        echo '</div>'; // .wp-site-blocks
        $siteBlocksOpen = false;
    }
    // Our own shell: close it, always with wp_footer()
    wp_footer();
    ?>
    </body>
    </html>
    <?php
}
