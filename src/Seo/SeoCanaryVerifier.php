<?php

declare(strict_types=1);

namespace WPOS\Seo;

defined('ABSPATH') || exit;

/**
 * Post-flip render canary (the teeth the data-only SeoParityVerifier lacks).
 *
 * The parity gate compares stored FIELDS; it is structurally blind to anything
 * derived at render time (twitter:card, structural OG, JSON-LD, templated title,
 * canonical fallbacks). This canary compares the ACTUAL rendered <head>:
 *
 *   1. in `shadow` (legacy renders) snapshot the SEO tags of a sample of URLs
 *   2. flip to `wpos_seo`
 *   3. snapshot the same URLs again (engine renders)
 *   4. diff the normalised tag sets
 *   5. if ANY material tag was lost or changed, auto-rollback to `shadow`
 *
 * So a flip that silently drops a canonical / twitter card / schema is caught and
 * reverted automatically instead of shipping. Runs from `shadow` only (needs the
 * legacy baseline). The parse + diff are pure static methods so they unit-test
 * without HTTP or WordPress.
 */
final class SeoCanaryVerifier
{
    /** meta name= / property= tags that matter for SEO parity. */
    private const MATERIAL_META = [
        'description', 'robots',
        'og:title', 'og:description', 'og:image', 'og:url', 'og:type', 'og:site_name', 'og:locale',
        'twitter:card', 'twitter:title', 'twitter:description', 'twitter:image',
    ];

    /** URL-valued keys get trailing-slash / entity normalisation. */
    private const URL_KEYS = ['canonical', 'og:url', 'og:image', 'twitter:image'];

    public function __construct(
        private readonly SeoEngineProvider $engine = new SeoEngineProvider(),
    ) {
    }

    /**
     * Run the canary: snapshot legacy → flip → snapshot engine → diff → keep or
     * auto-rollback. Returns a structured report.
     *
     * @return array<string, mixed>
     */
    public function run(int $limit = 10): array
    {
        if ($this->engine->state() !== SeoEngineProvider::STATE_SHADOW) {
            return [
                'outcome' => 'error',
                'error' => 'canary must run from shadow (legacy baseline needed); current: ' . $this->engine->state(),
            ];
        }

        // The flip needs the engine's tables (#1885) — a site that reached shadow
        // before that was checked must not be flipped onto missing storage.
        $refusal = $this->engine->storageRefusal();
        if ($refusal !== '') {
            return ['outcome' => 'error', 'error' => $refusal];
        }

        // Parity gate FIRST — the canary flips; never flip an incompletely-imported
        // site, or its un-migrated posts silently lose SEO. Mirror setEngineState.
        $parity = (new SeoParityVerifier($this->engine))->verify();
        if (empty($parity['ready'])) {
            return ['outcome' => 'error', 'error' => 'parity not ready — canary refuses to flip', 'parity' => $parity];
        }

        $limit = max(1, min(25, $limit)); // clamp (bounds the self-fetch budget)
        if (\function_exists('set_time_limit')) {
            @\set_time_limit(120);
        }

        $urls = $this->sampleUrls($limit);
        if ($urls === []) {
            return ['outcome' => 'error', 'error' => 'no sample URLs'];
        }

        $before = $this->snapshot($urls); // legacy render (still in shadow)

        // FAIL-SAFE: from here we flip to wpos_seo. A throw / fatal / timeout / SIGKILL
        // before an explicit clean decision must NOT strand the site on wpos_seo
        // unverified. $verified is set only on a clean pass; finally + a shutdown
        // function both revert to shadow while it is false. (Battalion CRITICAL.)
        $verified = false;
        $engine = $this->engine;
        $revert = static function () use ($engine, &$verified): void {
            if (!$verified && $engine->state() === SeoEngineProvider::STATE_WPOS_SEO) {
                $engine->setState(SeoEngineProvider::STATE_SHADOW);
            }
        };
        if (\function_exists('register_shutdown_function')) {
            \register_shutdown_function($revert);
        }

        try {
            $this->engine->setState(SeoEngineProvider::STATE_WPOS_SEO); // flip
            $after = $this->snapshot($urls); // engine render

            $diff = self::diffSnapshots($before, $after);
            $regressions = [];
            $inconclusive = [];
            foreach ($diff as $url => $d) {
                foreach ($d['regressions'] as $r) {
                    $regressions[] = ['url' => $url, 'issue' => $r];
                }
                if (!empty($d['inconclusive'])) {
                    $inconclusive[] = ['url' => $url, 'issue' => $d['inconclusive']];
                }
            }

            // Fail-open guard: count URLs that produced a REAL both-sides-rendered
            // comparison. If NONE did (e.g. every legacy baseline errored — a
            // before-only error is not itself a regression), we verified nothing,
            // so we must NOT keep the flip. Force inconclusive.
            $comparable = 0;
            foreach ($urls as $u) {
                if (!isset($before[$u]['error']) && !isset($after[$u]['error'])) {
                    $comparable++;
                }
            }
            if ($comparable === 0 && $inconclusive === []) {
                $inconclusive[] = ['url' => '(all)', 'issue' => 'no URL produced a comparable legacy+engine render'];
            }

            if ($regressions !== []) {
                $this->engine->setState(SeoEngineProvider::STATE_SHADOW); // auto-rollback
                $this->recordOutcome('rolled_back', count($regressions));
                return [
                    'outcome' => 'rolled_back', 'flipped' => false,
                    'urls_checked' => count($urls), 'regression_count' => count($regressions),
                    'regressions' => $regressions, 'diff' => $diff,
                ];
            }

            if ($inconclusive !== []) {
                // Could not compare (the self-fetch was blocked in BOTH states — WAF /
                // basic-auth / staging challenge). NOT a flip regression, but we must
                // not pass having verified nothing → fail CLOSED: revert to shadow with
                // a DISTINCT outcome so an operator sees "environment blocked", not a
                // fake regression, and the site isn't silently held as canary-failed.
                $this->engine->setState(SeoEngineProvider::STATE_SHADOW);
                $this->recordOutcome('inconclusive', 0);
                return [
                    'outcome' => 'inconclusive', 'flipped' => false,
                    'urls_checked' => count($urls), 'inconclusive' => $inconclusive, 'diff' => $diff,
                ];
            }

            $verified = true; // clean pass — keep wpos_seo (finally must not revert)
            $this->recordOutcome('passed', 0);
            return [
                'outcome' => 'passed', 'flipped' => true,
                'urls_checked' => count($urls), 'regression_count' => 0, 'diff' => $diff,
            ];
        } catch (\Throwable $e) {
            $revert();
            // A throw AFTER a clean pass ($verified=true, e.g. recordOutcome failing)
            // leaves the site correctly on wpos_seo — report the real state, don't
            // hardcode "reverted to shadow" and mislead the fleet driver.
            $keptWposSeo = $this->engine->state() === SeoEngineProvider::STATE_WPOS_SEO;
            $this->recordOutcome('error', 0);
            return [
                'outcome' => 'error',
                'flipped' => $keptWposSeo,
                'error' => 'canary aborted (' . ($keptWposSeo ? 'kept wpos_seo, was verified' : 'reverted to shadow') . '): ' . $e->getMessage(),
            ];
        } finally {
            $revert(); // belt-and-suspenders; no-op after a clean pass
        }
    }

    /** Persist + log the canary outcome so a rollback is not silent (surfaced by /seo/engine + fleet status). */
    private function recordOutcome(string $outcome, int $regressionCount): void
    {
        \update_option('wpos_seo_canary_last', [
            'outcome' => $outcome,
            'regressions' => $regressionCount,
            'at' => \gmdate('c'),
        ], false);
        \error_log(sprintf('[wpos-seo] canary %s (regressions=%d)', $outcome, $regressionCount));
    }

    /**
     * Representative URLs: front page, a sample of migrated singular subjects, and
     * one term archive.
     *
     * @return list<string>
     */
    private function sampleUrls(int $limit): array
    {
        $urls = [\home_url('/')];

        global $wpdb;
        $table = $wpdb->prefix . 'wpos_seo_render';
        $urns = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT subject_urn FROM {$table} WHERE subject_urn LIKE %s ORDER BY subject_urn LIMIT %d",
                'aseo:subject:post/%',
                max(1, $limit)
            )
        );
        foreach ((array) $urns as $urn) {
            if (preg_match('#post/(\d+)$#', (string) $urn, $m)) {
                $link = \get_permalink((int) $m[1]);
                if (is_string($link) && $link !== '') {
                    $urls[] = $link;
                }
            }
        }

        $cats = \get_categories(['number' => 1, 'hide_empty' => true]);
        if (!empty($cats)) {
            $link = \get_category_link($cats[0]->term_id);
            if (is_string($link) && $link !== '') {
                $urls[] = $link;
            }
        }

        // Include a KNOWN un-migrated subject (published post/page with no frozen
        // render) so the diff exercises the head===null derive path — the class of
        // regression that hides precisely where the migrated-only sample is blind.
        $unmigrated = $wpdb->get_col(
            "SELECT p.ID FROM {$wpdb->posts} p
             LEFT JOIN {$table} r ON r.subject_urn = CONCAT('aseo:subject:post/', p.ID)
             WHERE p.post_status = 'publish' AND p.post_type IN ('post','page') AND r.subject_urn IS NULL
             LIMIT 2"
        );
        foreach ((array) $unmigrated as $id) {
            $link = \get_permalink((int) $id);
            if (is_string($link) && $link !== '') {
                $urls[] = $link;
            }
        }

        // A search-results URL (HTTP 200) — a non-front/home/archive non-singular
        // page that exercises the same canonical-less renderNonSingular path as
        // 404, which the migrated-only sample would otherwise never observe
        // (legacy emits site-level OG/Twitter there). We deliberately do NOT add a
        // synthetic 404 URL: it returns HTTP 404 by design, which the 2xx guard
        // (correctly) treats as inconclusive — search covers the same code path.
        $urls[] = \home_url('/?s=' . \wp_generate_password(6, false));

        return array_values(array_unique($urls));
    }

    /**
     * Fetch each URL and extract its normalised head SEO tags.
     *
     * @param list<string> $urls
     * @return array<string, array<string, mixed>>
     */
    private function snapshot(array $urls): array
    {
        $out = [];
        foreach ($urls as $url) {
            // Cache-bust so a page cache can't serve a stale (pre-flip) head.
            $fetch = \add_query_arg('_wpcanary', (string) \wp_generate_password(8, false), $url);
            $resp = \wp_remote_get($fetch, [
                'timeout' => 8,
                'redirection' => 3,
                'sslverify' => false,
                'headers' => ['Cache-Control' => 'no-cache', 'X-WPOS-Canary' => '1'],
            ]);
            if (\is_wp_error($resp)) {
                $out[$url] = ['error' => $resp->get_error_message()];
                continue;
            }
            // Treat any non-2xx as INCONCLUSIVE (a WAF/Cloudflare/login-redirect/500
            // body is not a valid render to compare) — record it as an error so the
            // diff flags it and the flip does NOT count as a clean pass verifying
            // nothing. (Battalion CRITICAL: fail-open on non-2xx.)
            $code = (int) \wp_remote_retrieve_response_code($resp);
            if ($code < 200 || $code >= 300) {
                $out[$url] = ['error' => "http {$code}"];
                continue;
            }
            $body = (string) \wp_remote_retrieve_body($resp);
            $head = $body;
            if (preg_match('#<head\b[^>]*>(.*?)</head>#is', $body, $m)) {
                $head = $m[1];
            }
            $out[$url] = self::extractSeoTags($head);
        }

        return $out;
    }

    /**
     * Parse the SEO-material tags out of a <head> HTML fragment. Pure + static.
     *
     * @return array{title:string, meta:array<string,string>, canonical:string, jsonld_types:list<string>}
     */
    public static function extractSeoTags(string $html): array
    {
        $tags = ['title' => '', 'title_count' => 0, 'meta' => [], 'canonical' => '', 'canonical_count' => 0, 'jsonld_types' => []];
        if (trim($html) === '') {
            return $tags;
        }

        $prev = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><head>' . $html . '</head>');
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        $titleNodes = $doc->getElementsByTagName('title');
        $tags['title_count'] = $titleNodes->length; // >1 => duplicate <title> regression
        if ($titleNodes->length > 0) {
            $tags['title'] = self::normalizeValue('title', $titleNodes->item(0)->textContent);
        }

        foreach ($doc->getElementsByTagName('meta') as $meta) {
            /** @var \DOMElement $meta */
            $name = $meta->getAttribute('name');
            $prop = $meta->getAttribute('property');
            $content = $meta->getAttribute('content');
            $key = strtolower($name !== '' ? $name : $prop);
            if ($key === '' || $content === '' || !in_array($key, self::MATERIAL_META, true)) {
                continue;
            }
            // First occurrence wins (matches how a crawler reads the first tag).
            if (!isset($tags['meta'][$key])) {
                $tags['meta'][$key] = self::normalizeValue($key, $content);
            }
        }

        foreach ($doc->getElementsByTagName('link') as $link) {
            /** @var \DOMElement $link */
            if (strtolower($link->getAttribute('rel')) === 'canonical') {
                $tags['canonical_count']++; // >1 => duplicate canonical regression
                if ($tags['canonical'] === '') {
                    $tags['canonical'] = self::normalizeValue('canonical', $link->getAttribute('href'));
                }
            }
        }

        $types = [];
        foreach ($doc->getElementsByTagName('script') as $script) {
            /** @var \DOMElement $script */
            if (strtolower($script->getAttribute('type')) !== 'application/ld+json') {
                continue;
            }
            $decoded = json_decode($script->textContent, true);
            if (is_array($decoded)) {
                self::collectTypes($decoded, $types);
            }
        }
        // Sorted MULTISET (not unique) so dropping one of two same-typed nodes is caught.
        sort($types);
        $tags['jsonld_types'] = $types;

        return $tags;
    }

    /**
     * Diff two snapshots. A "regression" = a material tag present in `before`
     * (legacy) that is missing or changed in `after` (engine). Pure + static.
     *
     * @param array<string, array<string, mixed>> $before
     * @param array<string, array<string, mixed>> $after
     * @return array<string, array{regressions:list<string>, additions:list<string>}>
     */
    public static function diffSnapshots(array $before, array $after): array
    {
        $result = [];
        foreach ($before as $url => $b) {
            $a = $after[$url] ?? [];
            $regr = [];
            $adds = [];

            $bErr = isset($b['error']);
            $aErr = isset($a['error']);
            if ($bErr || $aErr) {
                if ($aErr && $bErr) {
                    // Both states failed to fetch (WAF/basic-auth/staging challenge):
                    // cannot compare — INCONCLUSIVE, not a flip regression. run() still
                    // reverts (fail-closed) but reports it distinctly.
                    $result[$url] = ['regressions' => [], 'additions' => [], 'inconclusive' => 'both-sided fetch error (' . ($a['error'] ?? '') . ')'];
                } elseif ($aErr) {
                    // wpos_seo newly failed to render a page legacy served → real regression.
                    $result[$url] = ['regressions' => ['render failed after flip: ' . $a['error']], 'additions' => []];
                } else {
                    // before-only error (legacy failed, engine ok) → not a regression.
                    $result[$url] = ['regressions' => [], 'additions' => []];
                }
                continue;
            }

            if (($b['title'] ?? '') !== '' && ($a['title'] ?? '') !== ($b['title'] ?? '')) {
                $regr[] = 'title changed: "' . ($b['title'] ?? '') . '" -> "' . ($a['title'] ?? '') . '"';
            }
            if (($b['canonical'] ?? '') !== '' && ($a['canonical'] ?? '') !== ($b['canonical'] ?? '')) {
                $regr[] = 'canonical changed: "' . ($b['canonical'] ?? '') . '" -> "' . ($a['canonical'] ?? '') . '"';
            }

            // Duplicate tags — but DIFFERENTIAL: only a duplicate the FLIP introduced.
            // A 3rd-party theme/plugin that already emitted 2 canonicals in the
            // legacy baseline is not a flip regression (else every flip rolls back).
            $aTitleN = (int) ($a['title_count'] ?? 0);
            if ($aTitleN > 1 && $aTitleN > (int) ($b['title_count'] ?? 0)) {
                $regr[] = 'duplicate <title> introduced (' . $aTitleN . ')';
            }
            $aCanN = (int) ($a['canonical_count'] ?? 0);
            if ($aCanN > 1 && $aCanN > (int) ($b['canonical_count'] ?? 0)) {
                $regr[] = 'duplicate canonical introduced (' . $aCanN . ')';
            }

            foreach (($b['meta'] ?? []) as $k => $v) {
                if ($v === '') {
                    continue;
                }
                $av = $a['meta'][$k] ?? null;
                if ($av === null) {
                    $regr[] = "meta {$k} removed (was \"{$v}\")";
                } elseif ($av !== $v) {
                    $regr[] = "meta {$k} changed: \"{$v}\" -> \"{$av}\"";
                }
            }

            // Count-aware JSON-LD @type loss (multiset): dropping one of two same-typed
            // nodes counts, which a set diff would miss.
            $bc = array_count_values($b['jsonld_types'] ?? []);
            $ac = array_count_values($a['jsonld_types'] ?? []);
            foreach ($bc as $type => $n) {
                $an = $ac[$type] ?? 0;
                if ($an < $n) {
                    $regr[] = 'JSON-LD @type lost: ' . $type . ($n > 1 ? " (x{$n} -> x{$an})" : '');
                }
            }

            foreach (($a['meta'] ?? []) as $k => $v) {
                if (!isset($b['meta'][$k])) {
                    $adds[] = "meta {$k}";
                }
            }

            $result[$url] = ['regressions' => $regr, 'additions' => $adds];
        }

        return $result;
    }

    /** Normalise a tag value for comparison (entity-decode, trim, URL slash). */
    public static function normalizeValue(string $key, string $value): string
    {
        $v = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $v = trim(preg_replace('/\s+/', ' ', $v) ?? $v);
        if (in_array($key, self::URL_KEYS, true) && $v !== '') {
            // Strip our own cache-buster query param so it never pollutes a
            // canonical/og:url comparison (get_pagenum_link echoes the query).
            $v = preg_replace('/[?&]_wpcanary=[A-Za-z0-9]+/', '', $v) ?? $v;
            $v = rtrim($v, '?&');
            $v = preg_replace('#(?<!:)//+#', '/', $v) ?? $v; // collapse dup slashes (not after scheme)
            $v = rtrim($v, '/');
        }
        return $v;
    }

    /**
     * Recursively collect @type values from a JSON-LD structure (handles @graph).
     *
     * @param array<mixed> $node
     * @param list<string> $out
     */
    private static function collectTypes(array $node, array &$out): void
    {
        foreach ($node as $key => $val) {
            if ($key === '@type') {
                foreach ((array) $val as $t) {
                    if (is_string($t)) {
                        $out[] = $t;
                    }
                }
            } elseif (is_array($val)) {
                self::collectTypes($val, $out);
            }
        }
    }
}
