<?php

declare(strict_types=1);

namespace WPOS\Verify;

defined('ABSPATH') || exit;

use WPOS\Seo\SeoCanaryVerifier;

/**
 * Black-box post-write render check, generalised from {@see SeoCanaryVerifier}.
 *
 * Fetch the PUBLIC page before and after any content write, extract what a visitor
 * or crawler actually sees (the SEO head tags plus a few structural markers), and
 * diff the two. It judges the rendered result, not the stored fields, only blames
 * what the write introduced (differential), and FAILS CLOSED: a fetch error, a
 * non-2xx page or an unparseable body is "inconclusive", never "ok".
 *
 * Verdicts: ok | regression | inconclusive. `passed` is true only for `ok`.
 *
 * Pure parts (extract / diff / verdict) are static so they are unit-testable
 * without WordPress; the HTTP fetch is injectable for the same reason.
 */
final class RenderVerifier
{
    public const OK = 'ok';
    public const REGRESSION = 'regression';
    public const INCONCLUSIVE = 'inconclusive';

    private const SNAPSHOT_TTL = 900;
    /** Meta tags that must appear once per page. */
    private const COUNTED_META = ['description', 'robots', 'og:title', 'og:description', 'og:url', 'og:type', 'twitter:card'];
    /** JSON-LD types a page should carry once; repeats usually mean two emitters. */
    private const SINGLETON_TYPES = ['WebSite', 'WebPage', 'Organization', 'BreadcrumbList', 'Article', 'BlogPosting'];
    private const MAX_URLS = 10;
    private const MAX_BODY_BYTES = 2000000;

    /** @var (callable(string): array{code:int, body:string, error:?string})|null */
    private $fetcher;

    /** @var (callable(string): array{code:int, body:string, error:?string, location?:string})|null one GET, no redirects followed */
    private $transport;
    private ?string $homeUrl;

    /**
     * @param (callable(string): array{code:int, body:string, error:?string})|null $fetcher whole fetch (bypasses the hop loop)
     * @param (callable(string): array{code:int, body:string, error:?string, location?:string})|null $transport a single GET that does not follow redirects; the hop loop and its same-site checks run on top of it
     * @param string|null $homeUrl this site's address; defaults to home_url()
     */
    public function __construct(?callable $fetcher = null, ?callable $transport = null, ?string $homeUrl = null)
    {
        $this->fetcher = $fetcher;
        $this->transport = $transport;
        $this->homeUrl = $homeUrl;
    }

    /**
     * Phase 1: record what the pages look like now. Returns a snapshot id to pass
     * to {@see compare()} after the write.
     *
     * @param list<string> $urls
     * @return array{snapshot_id:string, urls:list<string>, errors:array<string,string>}
     */
    public function capture(array $urls): array
    {
        $urls = $this->allowedUrls($urls);
        $snap = $this->snapshot($urls['ok']);
        $id = $this->newId();
        $this->store($id, $snap);

        $errors = $urls['rejected'];
        foreach ($snap as $u => $s) {
            if (isset($s['error'])) {
                $errors[$u] = $s['error'];
            }
        }

        return ['snapshot_id' => $id, 'urls' => array_keys($snap), 'errors' => $errors];
    }

    /**
     * Phase 2: fetch again and diff against the captured snapshot.
     *
     * @param array{expect_contains?:list<string>, expect_absent?:list<string>} $expect
     * @return array<string,mixed>
     */
    public function compare(string $snapshotId, array $expect = []): array
    {
        $before = $this->load($snapshotId);
        if ($before === null) {
            return self::report(self::INCONCLUSIVE, [], ['snapshot ' . $snapshotId . ' not found or expired: capture first'], []);
        }
        $after = $this->snapshot(array_keys($before));

        return self::judge($before, $after, $expect);
    }

    /**
     * One-shot absolute check (no before): fetch now and flag duplicate tags and
     * missing expectations. Used to prove "only one title/canonical" on a page.
     *
     * @param list<string> $urls
     * @param array{expect_contains?:list<string>, expect_absent?:list<string>} $expect
     * @return array<string,mixed>
     */
    public function check(array $urls, array $expect = []): array
    {
        $urls = $this->allowedUrls($urls);
        $now = $this->snapshot($urls['ok']);
        $problems = [];
        $inconclusive = [];
        foreach ($urls['rejected'] as $u => $why) {
            $inconclusive[] = $u . ': ' . $why;
        }
        if ($now === []) {
            $inconclusive[] = 'no url to check';
        }
        foreach ($now as $u => $s) {
            if (isset($s['error'])) {
                $inconclusive[] = $u . ': ' . $s['error'];
                continue;
            }
            foreach (self::duplicates($s) as $d) {
                $problems[] = $u . ': ' . $d;
            }
            foreach (self::expectations($s, $expect) as $e) {
                $problems[] = $u . ': ' . $e;
            }
        }

        return self::report(
            $inconclusive !== [] ? self::INCONCLUSIVE : ($problems !== [] ? self::REGRESSION : self::OK),
            $problems,
            $inconclusive,
            $now
        );
    }

    // ---- pure core ---------------------------------------------------------

    /**
     * @param array<string,array<string,mixed>> $before
     * @param array<string,array<string,mixed>> $after
     * @param array{expect_contains?:list<string>, expect_absent?:list<string>} $expect
     * @return array<string,mixed>
     */
    public static function judge(array $before, array $after, array $expect = []): array
    {
        $problems = [];
        $inconclusive = [];
        if ($before === []) {
            $inconclusive[] = 'empty snapshot: nothing was compared';
        }

        $seoDiff = SeoCanaryVerifier::diffSnapshots(self::seoView($before), self::seoView($after));
        foreach ($before as $url => $b) {
            $a = $after[$url] ?? ['error' => 'url missing from the after snapshot'];

            // Fail closed. diffSnapshots() tolerates a before-only error (fine for a
            // flip whose baseline was broken); for a post-write check a missing
            // baseline means we cannot prove anything.
            if (isset($b['error']) || isset($a['error'])) {
                $inconclusive[] = $url . ': ' . (isset($b['error']) ? 'before: ' . $b['error'] : 'after: ' . $a['error']);
                continue;
            }

            $d = $seoDiff[$url] ?? ['regressions' => []];
            foreach ($d['regressions'] as $r) {
                $problems[] = $url . ': ' . $r;
            }
            if (isset($d['inconclusive'])) {
                $inconclusive[] = $url . ': ' . $d['inconclusive'];
            }

            // Structure the SEO diff does not see (differential, like the canary).
            if (($b['h1_count'] ?? 0) > 0 && ($a['h1_count'] ?? 0) === 0) {
                $problems[] = $url . ': every <h1> disappeared';
            }
            if (($a['h1_count'] ?? 0) > 1 && ($a['h1_count'] ?? 0) > ($b['h1_count'] ?? 0)) {
                $problems[] = $url . ': duplicate <h1> introduced (' . $a['h1_count'] . ')';
            }
            if (($b['body_bytes'] ?? 0) > 2000 && ($a['body_bytes'] ?? 0) < ($b['body_bytes'] ?? 0) * 0.3) {
                $problems[] = $url . ': page body shrank to ' . $a['body_bytes'] . ' bytes (was ' . $b['body_bytes'] . ')';
            }
            foreach (self::duplicates($a) as $dup) {
                if (!in_array($dup, self::duplicates($b), true)) {
                    $problems[] = $url . ': ' . $dup;
                }
            }
            foreach (self::expectations($a, $expect) as $e) {
                $problems[] = $url . ': ' . $e;
            }
        }

        $problems = array_values(array_unique($problems));
        $verdict = $inconclusive !== [] && $problems === [] ? self::INCONCLUSIVE
            : ($problems !== [] ? self::REGRESSION : self::OK);

        return self::report($verdict, $problems, $inconclusive, $after);
    }

    /**
     * Pull the SEO head tags and structural markers out of a full HTML document.
     *
     * @return array<string,mixed>
     */
    public static function extract(string $html): array
    {
        $head = $html;
        if (preg_match('#<head\b[^>]*>(.*?)</head>#is', $html, $m)) {
            $head = $m[1];
        }
        $tags = SeoCanaryVerifier::extractSeoTags($head);
        $tags['meta_counts'] = [];
        foreach (self::COUNTED_META as $name) {
            $tags['meta_counts'][$name] = (int) preg_match_all('#<meta\b[^>]*\b(?:name|property)\s*=\s*["\']' . preg_quote($name, '#') . '["\']#i', $head);
        }
        $tags['jsonld_blocks'] = (int) preg_match_all('#<script\b[^>]*application/ld\+json#i', $head);
        $tags['h1_count'] = preg_match_all('#<h1\b#i', $html);
        $tags['body_bytes'] = strlen($html);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- script/style already removed; untrimmed text keeps the stored text hash stable.
        $tags['text_hash'] = md5((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#is', '', $html))));
        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- script/style already removed; same text extraction as text_hash above.
        $tags['_text'] = mb_substr((string) preg_replace('/\s+/', ' ', strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#is', '', $html))), 0, 200000);

        return $tags;
    }

    /** Duplicate material tags present in one snapshot (title / canonical / meta description). */
    public static function duplicates(array $s): array
    {
        $out = [];
        if (($s['title_count'] ?? 0) > 1) {
            $out[] = 'duplicate <title> (' . $s['title_count'] . ')';
        }
        if (($s['canonical_count'] ?? 0) > 1) {
            $out[] = 'duplicate canonical (' . $s['canonical_count'] . ')';
        }
        foreach (($s['meta_counts'] ?? []) as $name => $n) {
            if ($n > 1) {
                $out[] = 'duplicate meta ' . $name . ' (' . $n . ')';
            }
        }
        $dups = array_keys(array_filter(
            array_count_values($s['jsonld_types'] ?? []),
            static fn($n, $t) => $n > 1 && in_array($t, self::SINGLETON_TYPES, true),
            ARRAY_FILTER_USE_BOTH
        ));
        if ($dups !== []) {
            $out[] = 'repeated JSON-LD @type (' . implode(', ', $dups) . ')';
        }

        return $out;
    }

    /** @return list<string> */
    private static function expectations(array $s, array $expect): array
    {
        $out = [];
        $text = (string) ($s['_text'] ?? '');
        foreach ($expect['expect_contains'] ?? [] as $needle) {
            if ($needle !== '' && stripos($text, $needle) === false && stripos((string) ($s['title'] ?? ''), $needle) === false) {
                $out[] = 'expected text missing: "' . $needle . '"';
            }
        }
        foreach ($expect['expect_absent'] ?? [] as $needle) {
            if ($needle !== '' && stripos($text, $needle) !== false) {
                $out[] = 'unexpected text present: "' . $needle . '"';
            }
        }

        return $out;
    }

    /** @param array<string,array<string,mixed>> $snap */
    private static function seoView(array $snap): array
    {
        return $snap; // extract() output is a superset of extractSeoTags()
    }

    /**
     * @param list<string> $problems
     * @param list<string> $inconclusive
     * @return array<string,mixed>
     */
    private static function report(string $verdict, array $problems, array $inconclusive, array $pages): array
    {
        foreach ($pages as &$p) {
            unset($p['_text']);
        }
        unset($p);

        return [
            'verdict' => $verdict,
            'passed' => $verdict === self::OK,
            'problems' => $problems,
            'inconclusive' => $inconclusive,
            'pages' => $pages,
            'hint' => $verdict === self::OK ? null
                : ($verdict === self::REGRESSION
                    ? 'The write changed the rendered page for the worse. Undo it (seo-rollback / restore the snapshot) and retry.'
                    : 'Could not prove the page is fine. Treat as failed: fix the fetch problem or verify by hand before continuing.'),
        ];
    }

    // ---- fetch + storage ---------------------------------------------------

    /**
     * Only same-site http(s) URLs: the ability must not become a server-side fetcher.
     *
     * @param list<string> $urls
     * @return array{ok:list<string>, rejected:array<string,string>}
     */
    private function allowedUrls(array $urls): array
    {
        $ok = [];
        $rejected = [];
        $home = $this->homeHost();
        foreach (array_slice(array_values(array_unique(array_map('strval', $urls))), 0, self::MAX_URLS) as $u) {
            $parts = wp_parse_url($u);
            if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ($parts['host'] ?? '') === '') {
                $rejected[$u] = 'not an absolute http(s) url';
            } elseif ($home === '') {
                $rejected[$u] = 'this site\'s address is unknown, so no URL can be confirmed as same-site';
            } elseif (!$this->isSameSiteUrl($u)) {
                $rejected[$u] = 'not on this site (' . $home . ')';
            } else {
                $ok[] = $u;
            }
        }

        return ['ok' => $ok, 'rejected' => $rejected];
    }

    /**
     * @param list<string> $urls
     * @return array<string,array<string,mixed>>
     */
    private function snapshot(array $urls): array
    {
        $out = [];
        foreach ($urls as $url) {
            $r = $this->fetch($url);
            if ($r['error'] !== null) {
                $out[$url] = ['error' => $r['error']];
            } elseif ($r['code'] < 200 || $r['code'] >= 300) {
                $out[$url] = ['error' => 'http ' . $r['code']]; // WAF / login redirect / 500 is not a render
            } elseif (trim($r['body']) === '' || stripos($r['body'], '<html') === false) {
                $out[$url] = ['error' => 'response is not an html document'];
            } else {
                $out[$url] = self::extract(substr($r['body'], 0, self::MAX_BODY_BYTES));
            }
        }

        return $out;
    }

    /** @return array{code:int, body:string, error:?string} */
    private function fetch(string $url): array
    {
        if ($this->fetcher !== null) {
            return ($this->fetcher)($url);
        }
        $current = \function_exists('add_query_arg')
            ? \add_query_arg('_wposvr', \wp_generate_password(8, false), $url)
            : $url . (str_contains($url, '?') ? '&' : '?') . '_wposvr=' . bin2hex(random_bytes(4));
        $transport = $this->transport ?? [$this, 'httpTransport'];
        // Redirects are followed by hand (max 3) so every hop is re-checked against this
        // site's host and port: a same-site open redirect must not turn the verifier into a fetcher.
        for ($hop = 0; $hop <= 3; $hop++) {
            if (!$this->isSameSiteUrl($current)) {
                return ['code' => 0, 'body' => '', 'error' => 'redirected off this site'];
            }
            $resp = $transport($current);
            if ($resp['error'] !== null) {
                return ['code' => 0, 'body' => '', 'error' => $resp['error']];
            }
            $code = (int) $resp['code'];
            $location = (string) ($resp['location'] ?? '');
            if ($code >= 300 && $code < 400 && $location !== '') {
                $current = self::resolveLocation($current, $location);
                continue;
            }

            return ['code' => $code, 'body' => (string) $resp['body'], 'error' => null];
        }

        return ['code' => 0, 'body' => '', 'error' => 'too many redirects'];
    }

    /** @return array{code:int, body:string, error:?string, location:string} */
    private function httpTransport(string $url): array
    {
        $local = \function_exists('wp_get_environment_type') && \wp_get_environment_type() === 'local';
        $resp = \wp_safe_remote_get($url, [
            'timeout' => 10,
            'redirection' => 0,
            'sslverify' => !$local,
            'headers' => ['Cache-Control' => 'no-cache', 'X-WPOS-Verify' => '1'],
        ]);
        if (\is_wp_error($resp)) {
            return ['code' => 0, 'body' => '', 'error' => $resp->get_error_message(), 'location' => ''];
        }

        return [
            'code' => (int) \wp_remote_retrieve_response_code($resp),
            'body' => (string) \wp_remote_retrieve_body($resp),
            'error' => null,
            'location' => (string) \wp_remote_retrieve_header($resp, 'location'),
        ];
    }

    /** This site's host; '' when it cannot be determined (then NOTHING is fetched). */
    private function homeHost(): string
    {
        $home = $this->homeUrl ?? (\function_exists('home_url') ? (string) \home_url() : '');

        return strtolower((string) wp_parse_url($home, PHP_URL_HOST));
    }

    /** Effective port of a URL: the explicit one, else the scheme default; null when neither is known. */
    private static function portOf(array $parts): ?int
    {
        if (isset($parts['port'])) {
            return (int) $parts['port'];
        }

        return match (strtolower((string) ($parts['scheme'] ?? ''))) {
            'http' => 80,
            'https' => 443,
            default => null,
        };
    }

    private function isSameSiteUrl(string $url): bool
    {
        $home = $this->homeHost();
        $parts = wp_parse_url($url);
        if ($home === '' || !is_array($parts)
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || strtolower((string) ($parts['host'] ?? '')) !== $home) {
            return false;
        }
        $homeParts = wp_parse_url($this->homeUrl ?? (\function_exists('home_url') ? (string) \home_url() : ''));
        $homeParts = is_array($homeParts) ? $homeParts : [];
        // Same host on another port (e.g. :8080) is another service. When neither side names a
        // port, http<->https on the default ports stays allowed (a site's own redirect to its canonical scheme).
        if (!isset($parts['port']) && !isset($homeParts['port'])) {
            return true;
        }

        return self::portOf($parts) === self::portOf($homeParts);
    }

    /** Resolve a Location header against the URL it came from. */
    private static function resolveLocation(string $base, string $location): string
    {
        if (preg_match('#^https?://#i', $location) === 1) {
            return $location;
        }
        $b = wp_parse_url($base);
        $origin = ($b['scheme'] ?? 'http') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($b['scheme'] ?? 'http') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = preg_replace('#/[^/]*$#', '/', (string) ($b['path'] ?? '/'));

        return $origin . $dir . $location;
    }

    private function newId(): string
    {
        return 'vr_' . (\function_exists('wp_generate_password') ? \wp_generate_password(16, false) : bin2hex(random_bytes(8)));
    }

    /** @param array<string,array<string,mixed>> $snap */
    private function store(string $id, array $snap): void
    {
        \set_transient('wpos_vr_' . $id, $snap, self::SNAPSHOT_TTL);
    }

    /** @return array<string,array<string,mixed>>|null */
    private function load(string $id): ?array
    {
        if (!preg_match('/^vr_[A-Za-z0-9]{8,32}$/', $id)) {
            return null;
        }
        $snap = \get_transient('wpos_vr_' . $id);

        return is_array($snap) ? $snap : null;
    }
}
