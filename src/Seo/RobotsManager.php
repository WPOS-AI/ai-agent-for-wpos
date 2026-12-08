<?php
/**
 * Robots.txt Manager
 *
 * Customizes robots.txt with AI crawler rules (GPTBot, Claude-Web, etc.)
 * and custom user rules. Also handles redirect matching for 301 redirects.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

use WPOS\Database\SeoRepository;

class RobotsManager
{
    /**
     * Register hooks.
     */
    public function register(): void
    {
        // Read through the defaults: the option is empty until someone saves SEO
        // settings, and a raw read made enable_redirects (default on) count as off.
        $settings = SeoSettings::get();
        if (empty($settings['enable_robots_manager'])) {
            return;
        }

        // Filter robots.txt output
        add_filter('robots_txt', [$this, 'filterRobotsTxt'], 10, 2);

        // Handle redirect matching on template_redirect
        if (!empty($settings['enable_redirects'])) {
            add_action('template_redirect', [$this, 'handleRedirects'], 1);
        }
    }

    /**
     * Filter the robots.txt output to add AI crawler rules.
     */
    public function filterRobotsTxt(string $output, bool $public): string
    {
        $settings = SeoSettings::get();
        $aiRules = $settings['ai_crawler_rules'] ?? [];
        $customRules = get_option('wpos_seo_robots_rules', []);

        // Add AI crawler rules
        if (!empty($aiRules)) {
            $output .= "\n# WPOS SEO - AI Crawler Rules\n";

            foreach ($aiRules as $crawler => $action) {
                // Strip newlines to prevent directive injection
                $crawler = preg_replace('/[\r\n]/', '', $crawler);
                $output .= "User-agent: {$crawler}\n";
                if ($action === 'allow') {
                    $output .= "Allow: /\n";
                } elseif ($action === 'block') {
                    $output .= "Disallow: /\n";
                }
                $output .= "\n";
            }
        }

        // Add custom rules
        $validDirectives = ['Allow', 'Disallow', 'Crawl-delay', 'Sitemap'];
        if (!empty($customRules) && is_array($customRules)) {
            $output .= "# WPOS SEO - Custom Rules\n";
            foreach ($customRules as $rule) {
                if (!empty($rule['user_agent']) && !empty($rule['directive'])) {
                    // Whitelist directives and strip newlines from all values
                    $directive = preg_replace('/[\r\n]/', '', $rule['directive']);
                    if (!in_array($directive, $validDirectives, true)) {
                        continue;
                    }
                    $userAgent = preg_replace('/[\r\n]/', '', $rule['user_agent']);
                    $path = preg_replace('/[\r\n]/', '', $rule['path'] ?? '/');
                    $output .= "User-agent: {$userAgent}\n";
                    $output .= "{$directive}: {$path}\n\n";
                }
            }
        }

        return $output;
    }

    /**
     * Handle redirect matching on frontend requests.
     */
    public function handleRedirects(): void
    {
        if (is_admin()) {
            return;
        }

        $requestUri = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        if (empty($requestUri)) {
            return;
        }

        $redirect = $this->findRedirect($requestUri);

        if ($redirect) {
            $statusCode = (int) $redirect['status_code'];

            // Handle 410 Gone
            if ($statusCode === 410) {
                status_header(410);
                nocache_headers();
                echo '<!DOCTYPE html><html><head><title>410 Gone</title></head><body><h1>Gone</h1><p>This resource is no longer available.</p></body></html>';
                exit;
            }

            // Standard redirects (sent by sendRedirect()).
            // Normalise and sanitise BEFORE classifying, so forward() judges the
            // same string the Location header carries (a stored "/<TAB>/evil.com"
            // must not pass as same-site and then become "//evil.com").
            $storedTarget = esc_url_raw(RedirectQuery::normalizeTarget((string) $redirect['target_url']));
            // PG-088: matching is path-only, so carry the visitor's query over;
            // the target's own params win. Same-site targets get the whole query,
            // external ones only utm_*/gclid/fbclid/msclkid/ref_page/ref_cta unless
            // the `redirect_forward_all_query` SEO setting is on (no visitor
            // email=/token=/s= to third parties). A target ending in a bare "?"
            // forwards nothing (mod_rewrite convention). See RedirectQuery.
            $incomingQuery = (string) wp_parse_url(wp_unslash($_SERVER['REQUEST_URI']), PHP_URL_QUERY);
            if ($incomingQuery !== '') {
                $forwardAll = !empty(SeoSettings::get()['redirect_forward_all_query']);
                $storedTarget = RedirectQuery::forward($storedTarget, $incomingQuery, home_url('/'), $forwardAll);
            }
            $targetUrl = esc_url_raw($storedTarget);
            if (!empty($targetUrl)) {
                $this->sendRedirect($targetUrl, $statusCode);
            }
        }
    }

    /**
     * The redirect row for a request ({target_url, status_code}) or null.
     * C2.3: match from the engine's journaled redirects (wp_wpos_seo_redirects)
     * when WPOS SEO is authoritative, else the legacy redirect table.
     */
    protected function findRedirect(string $requestUri): ?array
    {
        return (new SeoEngineProvider())->isEnabled()
            ? $this->matchRedirectJournal($requestUri)
            : (new SeoRepository())->matchRedirect($requestUri);
    }

    /**
     * Send the redirect and end the request. Target URLs are admin-configured,
     * so wp_redirect (wp_safe_redirect would block legitimate external domains).
     */
    protected function sendRedirect(string $url, int $statusCode): void
    {
        wp_redirect($url, $statusCode);
        exit;
    }

    /**
     * Match a request URI against the engine's journaled redirects
     * (wp_wpos_seo_redirects). Mirrors the legacy matchRedirect shape
     * ({target_url, status_code}). The source is stored as
     * `aseo:subject:url:<home_url(path)>` (see SeoEndpoints::mirrorRedirectToEngine),
     * so we normalise the request to a path and reconstruct that URN.
     *
     * @return array{target_url: string, status_code: int}|null
     */
    private function matchRedirectJournal(string $requestUri): ?array
    {
        // Delegate to the provider's slash-insensitive matcher (the single engine
        // redirect serve path, shared with tests). Keeps parity with the legacy
        // matchRedirect's `/x` == `/x/` behavior once the engine is authoritative.
        return (new SeoEngineProvider())->matchEngineRedirect($requestUri);
    }
}
