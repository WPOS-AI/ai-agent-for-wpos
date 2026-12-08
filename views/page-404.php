<?php
/**
 * Site 404 page (PG-036)
 *
 * Loaded by WpMcp\NotFoundPage on a 404 when a page is assigned as the site's
 * 404 page. The main query is still the 404 query (status 404, no canonical);
 * only the assigned page's content is rendered, full width, between the site
 * header and footer:
 *   - classic theme: get_header()/get_footer() (the site header/footer
 *     override replaces the theme's when it is on);
 *   - block theme: the site header/footer override rendered directly, else
 *     the theme's header/footer template parts, inside .wp-site-blocks like
 *     core's template-canvas.php (never core's theme-compat files, PG-024).
 *
 * @package WPOS
 */

defined('ABSPATH') || exit;

use WPOS\WpMcp\NotFoundPage;
use WPOS\WpMcp\SiteHeaderFooter;

$notFoundPageId = NotFoundPage::activePageId();
$isBlockTheme = function_exists('wp_is_block_theme') && wp_is_block_theme();
$siteBlocksOpen = false;

// Printed after the content is known, so the wrapper can be <main> without
// nesting one the theme header left open (PG-023).
ob_start();
if ($isBlockTheme && SiteHeaderFooter::willOverrideHeader()) {
    $headerDone = SiteHeaderFooter::renderHeaderDirect();
    if ($headerDone) {
        echo '<div class="wp-site-blocks">';
        $siteBlocksOpen = true;
    }
} else {
    $headerDone = !$isBlockTheme;
    if ($headerDone) {
        get_header();
    }
}

if (!$headerDone) {
    // Block theme: our shell with the theme's header part, rendered before
    // wp_head() so its block styles enqueue in <head>.
    $blockHeaderHtml = SiteHeaderFooter::blockThemePart('header');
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
<div class="wp-site-blocks">
<?php
    $siteBlocksOpen = true;
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered block markup
    echo $blockHeaderHtml;
}
?>
<style>
    /* Full width for the site 404 page */
    body.wpos-404 .site-content,
    body.wpos-404 .content-area,
    body.wpos-404 .site-main,
    body.wpos-404 #primary,
    body.wpos-404 #main,
    body.wpos-404 main {
        max-width: 100%;
        padding: 0;
        margin: 0;
    }
    body.wpos-404 #secondary,
    body.wpos-404 .sidebar,
    body.wpos-404 aside.widget-area {
        display: none;
    }
</style>
<?php
$headerHtml = (string) ob_get_clean();
$contentHtml = NotFoundPage::renderContent($notFoundPageId);
$wrapperTag = SiteHeaderFooter::contentWrapperTag($headerHtml, $contentHtml);

// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered template output
echo $headerHtml;
?>
<<?php echo tag_escape($wrapperTag); ?> id="wpcursor-404-content<?php /* pre-rename id and classes, kept: site CSS and #anchor links may target them (old-name alias) */ ?>" class="wpos-fullwidth-wrapper wpos-404-wrapper wpcursor-fullwidth-wrapper wpcursor-404-wrapper" data-404-page="<?php echo esc_attr((string) $notFoundPageId); ?>">
<?php echo $contentHtml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</<?php echo tag_escape($wrapperTag); ?>>
<?php
if ($isBlockTheme && SiteHeaderFooter::willOverrideFooter()) {
    // Buffered so .wp-site-blocks closes before the override's footer and
    // </body> when it renders, and stays open for the theme part when not.
    ob_start();
    $footerDone = SiteHeaderFooter::renderFooterDirect();
    $directFooterHtml = (string) ob_get_clean();
    if ($footerDone && $siteBlocksOpen) {
        echo '</div>'; // .wp-site-blocks
        $siteBlocksOpen = false;
    }
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- buffered override output
    echo $directFooterHtml;
} else {
    $footerDone = !$isBlockTheme;
    if ($footerDone) {
        get_footer();
    }
}

if (!$footerDone) {
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered block markup
    echo SiteHeaderFooter::blockThemePart('footer');
    if ($siteBlocksOpen) {
        echo '</div>'; // .wp-site-blocks
        $siteBlocksOpen = false;
    }
    wp_footer();
    ?>
</body>
</html>
<?php
}
