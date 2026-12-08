<?php
/**
 * WPOS Full Width Page Template
 *
 * Minimal HTML shell for full-width pages with no theme header/footer.
 * Works with both Gutenberg and Elementor content.
 *
 * When SiteHeaderFooter is active, delegates to its get_header/get_footer hooks.
 * Otherwise outputs its own minimal HTML structure.
 *
 * On block themes core's get_header()/get_footer() are never called: those
 * themes have no header.php/footer.php, so core falls back to the deprecated
 * wp-includes/theme-compat files (PG-024). SiteHeaderFooter renders directly.
 *
 * @package WPOS
 */

defined('ABSPATH') || exit;

use WPOS\WpMcp\SiteHeaderFooter;

$siteHeaderActive = SiteHeaderFooter::willOverrideHeader();
$siteFooterActive = SiteHeaderFooter::willOverrideFooter();
$isBlockTheme = function_exists('wp_is_block_theme') && wp_is_block_theme();
// Whichever shell prints <body>, its skip link jumps to the content wrapper (PG-023).
// Pre-rename element id, kept as is: site CSS and #anchor links may target it, and an element has only one id (old-name alias). The wpos-* classes sit next to the old ones.
$contentId = 'wpcursor-fullwidth-content';
SiteHeaderFooter::setSkipLinkTarget($contentId);

// Printed after the content is known, so the wrapper can be <main> without
// nesting one the theme header left open (PG-023).
ob_start();
$headerDone = false;
if ($siteHeaderActive && $isBlockTheme) {
    $headerDone = SiteHeaderFooter::renderHeaderDirect();
} elseif ($siteHeaderActive) {
    // SiteHeaderFooter will intercept get_header() and render its own header
    get_header();
    $headerDone = true;
}
if (!$headerDone) {
    // Minimal HTML shell — no theme header
    ?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<?php echo SiteHeaderFooter::skipLink($contentId); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts ?>
<?php
}
?>

<style>
    /* Full-width overrides for WPOS Full Width template */
    body.wpos-fullwidth .site-content,
    body.wpos-fullwidth .content-area,
    body.wpos-fullwidth .site-main,
    body.wpos-fullwidth #primary,
    body.wpos-fullwidth #main,
    body.wpos-fullwidth main {
        max-width: 100%;
        padding: 0;
        margin: 0;
    }
    body.wpos-fullwidth #secondary,
    body.wpos-fullwidth .sidebar,
    body.wpos-fullwidth aside.widget-area {
        display: none;
    }
</style>

<?php
$headerHtml = (string) ob_get_clean();

ob_start();
if (have_posts()) {
    while (have_posts()) {
        the_post();

        $pageId = get_the_ID();
        $isElementor = get_post_meta($pageId, '_elementor_edit_mode', true) === 'builder';

        if ($isElementor && class_exists('\Elementor\Plugin')) {
            // Render via Elementor
            $content = \Elementor\Plugin::instance()->frontend->get_builder_content_for_display($pageId);
            if (!empty($content)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                echo $content;
            } else {
                the_content();
            }
        } else {
            // Standard WordPress / Gutenberg content
            the_content();
        }
    }
}
$contentHtml = (string) ob_get_clean();
$wrapperTag = SiteHeaderFooter::contentWrapperTag($headerHtml, $contentHtml);

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered template output
echo $headerHtml;
?>
<<?php echo tag_escape($wrapperTag); ?> id="<?php echo esc_attr($contentId); ?>" class="wpos-fullwidth-wrapper wpcursor-fullwidth-wrapper<?php /* pre-rename class, kept for site CSS (old-name alias) */ ?>">
<?php echo $contentHtml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</<?php echo tag_escape($wrapperTag); ?>>

<?php
$footerDone = false;
if ($siteFooterActive && $isBlockTheme) {
    $footerDone = SiteHeaderFooter::renderFooterDirect();
} elseif ($siteFooterActive) {
    // SiteHeaderFooter will intercept get_footer() and render its own footer
    get_footer();
    $footerDone = true;
}
if (!$footerDone) {
    // Minimal close — no theme footer
    wp_footer();
    ?>
</body>
</html>
<?php
}
