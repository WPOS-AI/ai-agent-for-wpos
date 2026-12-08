<?php
/**
 * WooCommerce Template Override Render Shim
 *
 * Included by WooCommerce via wc_get_template / wc_get_template_part
 * after our TemplateLoader filter returned this file's path. Pops the
 * matching frame off the loader stack and renders its Twig source.
 *
 * Important contract: WC's wc_get_template extracts $args into the
 * including scope BEFORE include(). Those variables ($product, $cart, ...)
 * are therefore in scope here. We forward both $args and a small set of
 * conventional WC variables into the Twig context so override authors can
 * write e.g. {{ product.name }} without needing to remember exact names.
 *
 * @package WPOS
 */

if (!defined('ABSPATH')) {
    exit;
}

use WPOS\WooCommerce\ContextBuilder;
use WPOS\WooCommerce\TemplateLoader;

$frame = TemplateLoader::pop();
if (!is_array($frame)) {
    // Defensive: should never happen — the loader only returns this file's
    // path after pushing a frame. Silent no-op so the page doesn't break.
    return;
}

$twig = $frame['twig']   ?? null;
$row  = $frame['row']    ?? [];
$args = is_array($frame['args'] ?? null) ? $frame['args'] : [];
$name = is_string($frame['name'] ?? null) ? $frame['name'] : 'wc-template-override';

$twigSource = is_string($row['twig_source'] ?? null) ? $row['twig_source'] : '';
if ($twigSource === '' || !$twig) {
    return;
}

// Build the Twig context: a plain-data view of WooCommerce's objects (the
// sandbox refuses live objects, which is what used to blank these pages).
$context = ContextBuilder::build($args, $name);

try {
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output of the plugin's sandboxed Twig renderer (autoescaping on); HTML template markup by design.
    echo $twig->render('wc:' . $name, $twigSource, $context);
    TemplateLoader::clearFailure($name);
} catch (\Throwable $e) {
    // A failing override must not blank the storefront, and must not fail
    // quietly either (it used to do both: nothing was echoed, and nothing was
    // said unless WP_DEBUG was on). Record it (the admin notice shows it),
    // log it, tell whoever can act on it in view-source, and show WooCommerce's
    // own template instead. Nothing has been echoed yet: the render above is
    // complete before it prints.
    TemplateLoader::recordFailure($name, $e->getMessage());
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    error_log('WPOS: WC template override "' . $name . '" failed to render: ' . $e->getMessage());

    if (function_exists('current_user_can') && current_user_can('manage_options')) {
        echo '<!-- WPOS: override "' . esc_html($name) . '" failed: ' . esc_html($e->getMessage()) . ' (showing the WooCommerce template) -->';
    }

    $original = $frame['original'] ?? null;
    if (is_string($original) && $original !== '' && $original !== __FILE__ && is_file($original)) {
        include $original;
    }
}
