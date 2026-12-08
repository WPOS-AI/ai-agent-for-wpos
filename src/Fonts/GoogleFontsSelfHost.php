<?php

namespace WPOS\Fonts;

defined('ABSPATH') || exit;

/**
 * Self-host Google Fonts in one step (PG-049).
 *
 * For the families a WPOS theme names (its fonts tokens and its
 * fonts.googleapis.com @imports) or an explicit list, this:
 *   1. asks the Google Fonts CSS API (server-side) which WOFF2 files make up
 *      each family / weight / style, per unicode subset;
 *   2. downloads those files from fonts.gstatic.com;
 *   3. stores them in the WordPress Fonts Library through FontLibrary, with the
 *      weight (or weight RANGE for variable fonts), style and unicode-range the
 *      CSS states, so FontLibrary prints @font-face with font-display: swap;
 *   4. optionally drops the theme's @import of fonts.googleapis.com once every
 *      family that import loads is self-hosted.
 *
 * Dry run is the default: it lists what would be downloaded and changes
 * nothing. Only https URLs on fonts.googleapis.com (CSS) and fonts.gstatic.com
 * (files) are ever fetched, without following redirects.
 */
class GoogleFontsSelfHost
{
    public const CSS_HOST  = 'fonts.googleapis.com';
    public const FILE_HOST = 'fonts.gstatic.com';

    public const DEFAULT_WEIGHTS = ['400', '700'];
    public const DEFAULT_SUBSETS = ['latin', 'latin-ext'];

    private const MAX_FAMILIES   = 10;
    private const MAX_FILES      = 150;
    private const MAX_FILE_BYTES = 2097152; // 2 MB; a Google WOFF2 subset is 10-100 KB
    private const MAX_CSS_BYTES  = 262144;

    /**
     * A current desktop Chrome user agent: the CSS API picks the file format
     * from the UA, and only a modern one gets WOFF2 + unicode-range subsets.
     */
    private const USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';

    /** CSS generic families and common system fonts: never on Google Fonts. */
    private const NOT_GOOGLE = [
        'serif', 'sans-serif', 'monospace', 'cursive', 'fantasy', 'system-ui', 'ui-serif', 'ui-sans-serif',
        'ui-monospace', 'ui-rounded', 'emoji', 'math', 'fangsong', 'inherit', 'initial', 'unset', 'revert',
        '-apple-system', 'blinkmacsystemfont', 'segoe ui', 'segoe ui emoji', 'segoe ui symbol', 'apple color emoji',
        'noto color emoji', 'helvetica', 'helvetica neue', 'arial', 'arial black', 'verdana', 'tahoma',
        'trebuchet ms', 'georgia', 'times', 'times new roman', 'courier', 'courier new', 'menlo', 'monaco',
        'consolas', 'sf mono', 'sf pro', 'sf pro display', 'sf pro text', 'liberation mono', 'lucida console',
        'lucida grande', 'garamond', 'palatino', 'impact', 'comic sans ms', 'cambria', 'calibri',
    ];

    private FontLibrary $library;

    /** @var callable(string):array{status?:int,body?:string,error?:string} */
    private $http;

    /** Downloads per request; the rest is reported as `remaining` for the next call. */
    private int $maxDownloads;

    /** Seconds of downloading per request, so one call stays well under client timeouts. */
    private float $timeBudget;

    /**
     * @param callable|null $http fn(string $url): ['status' => int, 'body' => string]
     *   or ['error' => string]. Defaults to wp_safe_remote_get (no redirects).
     */
    public function __construct(?FontLibrary $library = null, ?callable $http = null, int $maxDownloads = 24, float $timeBudget = 20.0)
    {
        $this->library = $library ?? new FontLibrary();
        $this->http = $http ?? [$this, 'wpGet'];
        $this->maxDownloads = max(1, $maxDownloads);
        $this->timeBudget = max(0.0, $timeBudget);
    }

    /**
     * Run (or dry-run) the self-hosting.
     *
     * @param array $args {
     *   families?: array<string|array{family:string,weights?:array,styles?:array}>,
     *   weights?: array, styles?: array, subsets?: string[],
     *   dry_run?: bool (default true), remove_imports?: bool (default false)
     * }
     * @param array|null $theme A WPOS theme row (tokens, tokens_css, custom_css)
     *   used to discover families when none are given, and for remove_imports.
     * @return array Result; when imports were removed, 'theme_update' holds the
     *   new tokens_css / custom_css for the caller to save.
     */
    public function run(array $args, ?array $theme = null): array
    {
        $dryRun = !array_key_exists('dry_run', $args) || self::flag($args['dry_run']);
        $removeImports = self::flag($args['remove_imports'] ?? false);
        $subsets = self::normalizeSubsets($args['subsets'] ?? null);
        $defaultWeights = self::normalizeWeights($args['weights'] ?? null) ?: self::DEFAULT_WEIGHTS;
        $defaultStyles = self::normalizeStyles($args['styles'] ?? null) ?: ['normal'];

        $warnings = [];
        $source = 'request';
        if (!empty($args['families']) && is_array($args['families'])) {
            $requests = [];
            foreach ($args['families'] as $item) {
                $req = self::normalizeFamilyArg($item, $defaultWeights, $defaultStyles);
                if ($req === null) {
                    $warnings[] = 'Skipped an invalid family entry (family names are letters, digits and spaces).';
                    continue;
                }
                $requests = self::mergeRequest($requests, $req);
            }
        } else {
            $source = 'theme';
            if ($theme === null) {
                return ['success' => false, 'code' => 'no_theme', 'error' => 'No families given and there is no active WPOS theme to read them from.'];
            }
            $requests = self::discoverFromTheme($theme, $defaultWeights, $defaultStyles);
        }

        if (!$requests) {
            return [
                'success' => true,
                'dry_run' => $dryRun,
                'source'  => $source,
                'families' => [],
                'message' => 'No Google Fonts families found to self-host.',
            ];
        }
        if (count($requests) > self::MAX_FAMILIES) {
            return ['success' => false, 'code' => 'too_many_families', 'error' => sprintf('At most %d families per call.', self::MAX_FAMILIES)];
        }
        if (!$dryRun && !$this->library->available()) {
            return ['success' => false, 'code' => 'fonts_library_unavailable', 'error' => 'The WordPress Fonts Library needs WordPress 6.5 or newer.'];
        }

        // Plan: one CSS API request per family.
        $families = [];
        $fileCount = 0;
        foreach ($requests as $key => $req) {
            $entry = ['family' => $req['family'], 'weights' => $req['weights'], 'styles' => $req['styles'], 'files' => []];
            $faces = $this->fetchFaces($req, $subsets, $entry);
            if ($faces === null) {
                $families[$key] = $entry;
                continue;
            }
            $entry['files'] = $faces;
            $fileCount += count($faces);
            $families[$key] = $entry;
        }
        if ($fileCount > self::MAX_FILES) {
            return ['success' => false, 'code' => 'too_many_files', 'error' => sprintf('This would download %d files (limit %d). Ask for fewer weights, styles or subsets.', $fileCount, self::MAX_FILES)];
        }

        // Execute (or mark what would happen).
        // Bounded chunk: past the download cap or the time budget, files stay
        // 'pending' and the caller repeats the call (finished files are skipped).
        $downloadBytes = 0;
        $downloads = 0;
        $deadline = microtime(true) + $this->timeBudget;
        foreach ($families as $key => &$entry) {
            foreach ($entry['files'] as &$file) {
                $existing = $this->library->findFaceBySourceUrl($file['url']);
                if ($existing) {
                    $file['status'] = 'exists';
                    $file['face_id'] = $existing;
                    continue;
                }
                if ($dryRun) {
                    $file['status'] = 'would_download';
                    continue;
                }
                if ($downloads >= $this->maxDownloads || microtime(true) > $deadline) {
                    $file['status'] = 'pending';
                    continue;
                }
                $downloads++;
                $bytes = $this->download($file['url'], $err);
                if ($bytes === null) {
                    $file['status'] = 'error';
                    $file['error'] = $err;
                    continue;
                }
                $stored = $this->library->storeFontFace($bytes, $file['filename'], [
                    'family'        => $entry['family'],
                    'weight'        => $file['weight'],
                    'style'         => $file['style'],
                    'unicode_range' => $file['unicode_range'],
                    'source_url'    => $file['url'],
                ]);
                if (!$stored) {
                    $file['status'] = 'error';
                    $file['error'] = 'Could not store the file in the Fonts Library.';
                    continue;
                }
                $downloadBytes += strlen($bytes);
                $file['status'] = !empty($stored['duplicate']) ? 'exists' : 'installed';
                $file['face_id'] = $stored['id'] ?? null;
            }
            unset($file);
            $entry['complete'] = empty($entry['error']) && $entry['files']
                && !array_filter($entry['files'], static fn ($f) => !in_array($f['status'], ['exists', 'installed'], true));
            $entry['ready'] = empty($entry['error']) && $entry['files']
                && !array_filter($entry['files'], static fn ($f) => $f['status'] === 'error');
        }
        unset($entry);

        $result = [
            'success'  => !array_filter($families, static fn ($e) => !$e['ready']),
            'dry_run'  => $dryRun,
            'source'   => $source,
            'subsets'  => $subsets,
            'families' => array_values($families),
            'summary'  => self::summary($families, $downloadBytes),
        ];
        $remaining = $result['summary']['pending'];
        $result['remaining'] = $remaining;
        $result['done'] = $dryRun || $remaining === 0;
        if ($remaining > 0) {
            $warnings[] = sprintf('%d file(s) not downloaded yet (per-call limit). Call again with the same arguments to continue; finished files are skipped.', $remaining);
        }

        // @import removal: only imports whose every family is self-hosted.
        if ($theme !== null) {
            $hosted = [];
            foreach ($families as $e) {
                if ($dryRun ? $e['ready'] : $e['complete']) {
                    $hosted[] = $e['family'];
                }
            }
            $tokensCss = (string) ($theme['tokens_css'] ?? '');
            $customCss = (string) ($theme['custom_css'] ?? '');
            [$newTokens, $removedA] = self::stripGoogleImports($tokensCss, $hosted);
            [$newCustom, $removedB] = self::stripGoogleImports($customCss, $hosted);
            $removed = array_merge($removedA, $removedB);
            if ($removed) {
                if ($removeImports && !$dryRun) {
                    $result['imports_removed'] = $removed;
                    $result['theme_update'] = array_filter([
                        'tokens_css' => $removedA ? $newTokens : null,
                        'custom_css' => $removedB ? $newCustom : null,
                    ], static fn ($v) => $v !== null);
                } elseif ($removeImports) {
                    $result['imports_to_remove'] = $removed;
                } else {
                    $result['imports_kept'] = $removed;
                    $warnings[] = 'The theme still @imports these families from fonts.googleapis.com. Run again with remove_imports: true (and dry_run: false) to drop the import once the files are self-hosted.';
                }
            }
        }

        if ($warnings) {
            $result['warnings'] = array_values(array_unique($warnings));
        }
        return $result;
    }

    // ------------------------------------------------------------------
    // Discovery
    // ------------------------------------------------------------------

    /**
     * Families a WPOS theme names: its fonts.googleapis.com @imports (with the
     * weights / styles they ask for) plus the first family of every fonts
     * token that is not a generic or system font.
     *
     * @return array<string,array{family:string,weights:string[],styles:string[]}> keyed by lower-case family
     */
    public static function discoverFromTheme(array $theme, array $defaultWeights = self::DEFAULT_WEIGHTS, array $defaultStyles = ['normal']): array
    {
        $requests = [];
        foreach ([(string) ($theme['tokens_css'] ?? ''), (string) ($theme['custom_css'] ?? '')] as $css) {
            foreach (self::findGoogleImports($css) as $import) {
                foreach ($import['families'] as $req) {
                    $requests = self::mergeRequest($requests, $req);
                }
            }
        }
        $fonts = $theme['tokens']['fonts'] ?? [];
        if (is_array($fonts)) {
            foreach ($fonts as $stack) {
                if (!is_string($stack)) {
                    continue;
                }
                $family = self::firstFamily($stack);
                if ($family === null || isset($requests[strtolower($family)])) {
                    continue;
                }
                $requests = self::mergeRequest($requests, ['family' => $family, 'weights' => $defaultWeights, 'styles' => $defaultStyles]);
            }
        }
        return $requests;
    }

    /** First family in a CSS font stack, unless it is generic / a system font / a var(). */
    public static function firstFamily(string $stack): ?string
    {
        $first = trim(explode(',', $stack)[0] ?? '');
        $first = trim($first, " \t\n\r\"'");
        if ($first === '' || stripos($first, 'var(') !== false || in_array(strtolower($first), self::NOT_GOOGLE, true)) {
            return null;
        }
        return self::validFamily($first) ? $first : null;
    }

    /**
     * Every @import of fonts.googleapis.com in a CSS block.
     *
     * @return array<int,array{rule:string,url:string,families:array<int,array{family:string,weights:string[],styles:string[]}>}>
     */
    public static function findGoogleImports(string $css): array
    {
        $out = [];
        if ($css === '' || !preg_match_all('/@import\s+(?:url\(\s*)?([\'"]?)\s*((?:https?:)?\/\/fonts\.googleapis\.com\/[^\'")\s]*)\s*\1\s*\)?[^;]*;?/i', $css, $m, PREG_SET_ORDER)) {
            return $out;
        }
        foreach ($m as $hit) {
            $url = html_entity_decode($hit[2], ENT_QUOTES);
            $out[] = ['rule' => $hit[0], 'url' => $url, 'families' => self::parseGoogleCssUrl($url)];
        }
        return $out;
    }

    /**
     * Families, weights and styles from a Google Fonts CSS URL (css2 or the
     * older css API).
     *
     * @return array<int,array{family:string,weights:string[],styles:string[]}>
     */
    public static function parseGoogleCssUrl(string $url): array
    {
        $parts = wp_parse_url(strpos($url, '//') === 0 ? 'https:' . $url : $url);
        if (!is_array($parts) || strtolower((string) ($parts['host'] ?? '')) !== self::CSS_HOST) {
            return [];
        }
        $path = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');
        $values = [];
        foreach (explode('&', $query) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            if (strtolower(urldecode($k)) === 'family') {
                $values[] = urldecode(str_replace('+', ' ', $v));
            }
        }

        $out = [];
        if (stripos($path, '/css2') === 0) {
            foreach ($values as $value) {
                $req = self::parseCss2Family($value);
                if ($req) {
                    $out[] = $req;
                }
            }
        } else {
            // css v1: family=Roboto:400,700italic|Open+Sans
            foreach ($values as $value) {
                foreach (explode('|', $value) as $one) {
                    [$name, $spec] = array_pad(explode(':', $one, 2), 2, '');
                    $name = trim($name);
                    if (!self::validFamily($name)) {
                        continue;
                    }
                    $weights = [];
                    $styles = [];
                    foreach (array_filter(explode(',', $spec), 'strlen') as $v) {
                        $v = strtolower(trim($v));
                        $italic = (bool) preg_match('/(italic|i)$/', $v);
                        $w = preg_replace('/(italic|i)$/', '', $v);
                        $w = $w === '' || $w === 'regular' ? '400' : ($w === 'bold' ? '700' : $w);
                        if (preg_match('/^\d{3}$/', $w)) {
                            $weights[] = $w;
                            $styles[] = $italic ? 'italic' : 'normal';
                        }
                    }
                    $out[] = [
                        'family'  => $name,
                        'weights' => $weights ? array_values(array_unique($weights)) : ['400'],
                        'styles'  => $styles ? array_values(array_unique($styles)) : ['normal'],
                    ];
                }
            }
        }
        return $out;
    }

    /** "Inter:ital,wght@0,400;1,700" / "Inter:wght@100..900" / "Inter" */
    private static function parseCss2Family(string $value): ?array
    {
        [$name, $spec] = array_pad(explode(':', $value, 2), 2, '');
        $name = trim($name);
        if (!self::validFamily($name)) {
            return null;
        }
        $weights = [];
        $styles = [];
        if ($spec !== '' && strpos($spec, '@') !== false) {
            [$axes, $tuples] = explode('@', $spec, 2);
            $axes = array_map('trim', explode(',', strtolower($axes)));
            $iItal = array_search('ital', $axes, true);
            $iWght = array_search('wght', $axes, true);
            foreach (explode(';', $tuples) as $tuple) {
                $vals = explode(',', $tuple);
                if (count($vals) !== count($axes)) {
                    continue;
                }
                $styles[] = ($iItal !== false && trim($vals[$iItal]) === '1') ? 'italic' : 'normal';
                if ($iWght !== false) {
                    $w = self::normalizeWeight(trim($vals[$iWght]));
                    if ($w !== null) {
                        $weights[] = $w;
                    }
                }
            }
        }
        return [
            'family'  => $name,
            'weights' => $weights ? array_values(array_unique($weights)) : ['400'],
            'styles'  => $styles ? array_values(array_unique($styles)) : ['normal'],
        ];
    }

    /**
     * Remove the fonts.googleapis.com @import rules whose every family is in
     * $hosted. Imports that also load a family we did not self-host stay.
     *
     * @param string[] $hosted
     * @return array{0:string,1:string[]} [new css, removed import URLs]
     */
    public static function stripGoogleImports(string $css, array $hosted): array
    {
        $hostedLower = array_map('strtolower', $hosted);
        $removed = [];
        foreach (self::findGoogleImports($css) as $import) {
            if (!$import['families']) {
                continue;
            }
            foreach ($import['families'] as $req) {
                if (!in_array(strtolower($req['family']), $hostedLower, true)) {
                    continue 2;
                }
            }
            $pos = strpos($css, $import['rule']);
            if ($pos === false) {
                continue;
            }
            $end = $pos + strlen($import['rule']);
            // Take the line break after the rule too, so no blank line is left.
            if (substr($css, $end, 2) === "\r\n") {
                $end += 2;
            } elseif (($css[$end] ?? '') === "\n") {
                $end += 1;
            }
            $css = substr($css, 0, $pos) . substr($css, $end);
            $removed[] = $import['url'];
        }
        return [$css, $removed];
    }

    // ------------------------------------------------------------------
    // CSS API + downloads
    // ------------------------------------------------------------------

    /** The css2 URL for one family request. */
    public static function buildCssUrl(array $req): string
    {
        $family = str_replace(' ', '+', $req['family']);
        $weights = $req['weights'] ?: ['400'];
        $styles = $req['styles'] ?: ['normal'];
        $sortKey = static fn (string $w): int => (int) explode('..', $w)[0];
        usort($weights, static fn ($a, $b) => $sortKey($a) <=> $sortKey($b));
        $italic = in_array('italic', $styles, true);

        if ($weights === ['400'] && !$italic) {
            $spec = '';
        } elseif ($italic) {
            $tuples = [];
            foreach (['normal' => 0, 'italic' => 1] as $style => $flag) {
                if (!in_array($style, $styles, true)) {
                    continue;
                }
                foreach ($weights as $w) {
                    $tuples[] = $flag . ',' . $w;
                }
            }
            $spec = ':ital,wght@' . implode(';', $tuples);
        } else {
            $spec = ':wght@' . implode(';', $weights);
        }
        return 'https://' . self::CSS_HOST . '/css2?family=' . $family . $spec . '&display=swap';
    }

    /**
     * Fetch and parse one family's CSS. Returns the files to download (merged
     * per URL), or null with $entry['error'] set.
     */
    private function fetchFaces(array $req, array $subsets, array &$entry): ?array
    {
        $url = self::buildCssUrl($req);
        $entry['css_url'] = $url;
        $res = $this->fetch($url, self::CSS_HOST, self::MAX_CSS_BYTES);
        if (isset($res['error']) && ($res['status'] ?? 0) === 400 && ($req['weights'] !== ['400'] || $req['styles'] !== ['normal'])) {
            // The family exists but not in every asked weight/style: retry with
            // what Google calls the default (regular), and say so.
            $fallback = ['family' => $req['family'], 'weights' => ['400'], 'styles' => ['normal']];
            $retry = $this->fetch(self::buildCssUrl($fallback), self::CSS_HOST, self::MAX_CSS_BYTES);
            if (!isset($retry['error'])) {
                $entry['note'] = sprintf('Google Fonts rejected weights %s / styles %s for %s; only the regular face was planned.', implode(',', $req['weights']), implode(',', $req['styles']), $req['family']);
                $entry['css_url'] = self::buildCssUrl($fallback);
                $res = $retry;
            }
        }
        if (isset($res['error'])) {
            $entry['error'] = ($res['status'] ?? 0) === 400
                ? sprintf('"%s" is not on Google Fonts in the requested weights/styles.', $req['family'])
                : $res['error'];
            return null;
        }
        $faces = self::parseFontFaceCss((string) $res['body'], $subsets);
        if (!$faces) {
            $entry['error'] = 'The Google Fonts CSS listed no WOFF2 files for the requested subsets.';
            return null;
        }
        return $faces;
    }

    /**
     * Parse Google Fonts CSS into files to download. Blocks for other subsets
     * are dropped; a URL that several weights share (a variable font served
     * once per requested weight) becomes ONE face with a weight range, the
     * same "min max" form FontLibrary gives variable uploads.
     *
     * @param string[] $subsets
     * @return array<int,array{url:string,filename:string,family:string,style:string,weight:string,subset:string,unicode_range:string}>
     */
    public static function parseFontFaceCss(string $css, array $subsets = self::DEFAULT_SUBSETS): array
    {
        if (!preg_match_all('#(?:/\*\s*([^*]*?)\s*\*/\s*)?@font-face\s*\{([^}]*)\}#i', $css, $m, PREG_SET_ORDER)) {
            return [];
        }
        $byUrl = [];
        foreach ($m as $block) {
            $subset = strtolower(trim($block[1] ?? ''));
            if ($subset !== '' && $subsets && !in_array($subset, $subsets, true)) {
                continue;
            }
            $body = $block[2];
            $prop = static function (string $name) use ($body): string {
                return preg_match('/(?:^|;)\s*' . preg_quote($name, '/') . '\s*:\s*([^;]+)/i', $body, $pm) ? trim($pm[1]) : '';
            };
            if (!preg_match('/url\(\s*[\'"]?(https:\/\/[^\'")\s]+)[\'"]?\s*\)/i', $prop('src'), $um)) {
                continue;
            }
            $url = $um[1];
            if (!self::isAllowedUrl($url, self::FILE_HOST) || !preg_match('/\.woff2$/i', (string) wp_parse_url($url, PHP_URL_PATH))) {
                continue;
            }
            $family = trim($prop('font-family'), " \"'");
            $style = strtolower($prop('font-style')) === 'italic' ? 'italic' : 'normal';
            $weight = preg_replace('/\s+/', ' ', $prop('font-weight')) ?: '400';
            if (!preg_match('/^\d{1,4}( \d{1,4})?$/', $weight) || !self::validFamily($family)) {
                continue;
            }
            $range = FontLibrary::cleanUnicodeRange($prop('unicode-range'));

            if (isset($byUrl[$url])) {
                $byUrl[$url]['weight'] = self::widenWeight($byUrl[$url]['weight'], $weight);
                continue;
            }
            $byUrl[$url] = [
                'url'           => $url,
                'family'        => $family,
                'style'         => $style,
                'weight'        => $weight,
                'subset'        => $subset,
                'unicode_range' => $range,
            ];
        }
        foreach ($byUrl as &$f) {
            $f['filename'] = sprintf(
                '%s-%s-%s%s.woff2',
                trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($f['family'])), '-'),
                str_replace(' ', '-', $f['weight']),
                $f['style'],
                $f['subset'] !== '' ? '-' . preg_replace('/[^a-z0-9-]/', '', $f['subset']) : ''
            );
        }
        unset($f);
        return array_values($byUrl);
    }

    /** "400" + "700" → "400 700"; "100 900" + "400" → "100 900". */
    private static function widenWeight(string $a, string $b): string
    {
        $nums = array_map('intval', array_merge(explode(' ', $a), explode(' ', $b)));
        $min = min($nums);
        $max = max($nums);
        return $min === $max ? (string) $min : $min . ' ' . $max;
    }

    /** Download one file from fonts.gstatic.com. */
    private function download(string $url, ?string &$error): ?string
    {
        $res = $this->fetch($url, self::FILE_HOST, self::MAX_FILE_BYTES);
        if (isset($res['error'])) {
            $error = $res['error'];
            return null;
        }
        $bytes = (string) $res['body'];
        if (strncmp($bytes, 'wOF2', 4) !== 0) {
            $error = 'The download is not a WOFF2 font.';
            return null;
        }
        return $bytes;
    }

    /** @return array{status?:int,body?:string,error?:string} */
    private function fetch(string $url, string $host, int $maxBytes): array
    {
        if (!self::isAllowedUrl($url, $host)) {
            return ['error' => sprintf('Refused a URL outside https://%s/.', $host)];
        }
        $res = ($this->http)($url);
        if (!is_array($res)) {
            return ['error' => 'No response.'];
        }
        if (isset($res['error'])) {
            return ['error' => (string) $res['error'], 'status' => (int) ($res['status'] ?? 0)];
        }
        $status = (int) ($res['status'] ?? 0);
        $body = (string) ($res['body'] ?? '');
        if ($status !== 200) {
            return ['error' => sprintf('%s answered HTTP %d.', $host, $status), 'status' => $status];
        }
        if (strlen($body) > $maxBytes) {
            return ['error' => sprintf('Response from %s is larger than %d bytes.', $host, $maxBytes)];
        }
        return ['status' => 200, 'body' => $body];
    }

    /** https, exactly $host, default port, no credentials. */
    public static function isAllowedUrl(string $url, string $host): bool
    {
        $p = wp_parse_url($url);
        return is_array($p)
            && strtolower((string) ($p['scheme'] ?? '')) === 'https'
            && strtolower((string) ($p['host'] ?? '')) === $host
            && !isset($p['user'])
            && !isset($p['pass'])
            && (!isset($p['port']) || (int) $p['port'] === 443);
    }

    /** Default transport: WordPress HTTP API, no redirects, size-capped. */
    private function wpGet(string $url): array
    {
        $res = wp_safe_remote_get($url, [
            'timeout'             => 15,
            'redirection'         => 0,
            'user-agent'          => self::USER_AGENT,
            'limit_response_size' => self::MAX_FILE_BYTES + 1,
        ]);
        if (is_wp_error($res)) {
            return ['error' => $res->get_error_message()];
        }
        return [
            'status' => (int) wp_remote_retrieve_response_code($res),
            'body'   => (string) wp_remote_retrieve_body($res),
        ];
    }

    // ------------------------------------------------------------------
    // Argument normalisation
    // ------------------------------------------------------------------

    /** true/false/1/0/"true"/"false" → bool. */
    private static function flag($v): bool
    {
        if (is_string($v)) {
            return !in_array(strtolower(trim($v)), ['', '0', 'false', 'no', 'off'], true);
        }
        return (bool) $v;
    }

    private static function validFamily(string $name): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9 ]{0,63}$/', $name);
    }

    /** "400", 400, "100..900", "100 900" → canonical token, else null. */
    private static function normalizeWeight($w): ?string
    {
        $w = trim(str_replace(' ', '..', trim((string) $w)));
        if (!preg_match('/^(\d{1,4})(?:\.\.(\d{1,4}))?$/', $w, $m)) {
            return null;
        }
        $a = (int) $m[1];
        $b = isset($m[2]) ? (int) $m[2] : $a;
        if ($a < 1 || $b > 1000 || $a > $b) {
            return null;
        }
        return $a === $b ? (string) $a : $a . '..' . $b;
    }

    /** @return string[] */
    private static function normalizeWeights($weights): array
    {
        if (is_string($weights)) {
            $weights = preg_split('/[,;]/', $weights);
        }
        if (!is_array($weights)) {
            return [];
        }
        $out = [];
        foreach ($weights as $w) {
            $n = is_scalar($w) ? self::normalizeWeight($w) : null;
            if ($n !== null && !in_array($n, $out, true)) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /** @return string[] */
    private static function normalizeStyles($styles): array
    {
        if (is_string($styles)) {
            $styles = explode(',', $styles);
        }
        if (!is_array($styles)) {
            return [];
        }
        $out = [];
        foreach ($styles as $s) {
            $s = strtolower(trim((string) $s));
            if (in_array($s, ['normal', 'italic'], true) && !in_array($s, $out, true)) {
                $out[] = $s;
            }
        }
        return $out;
    }

    /** @return string[] */
    private static function normalizeSubsets($subsets): array
    {
        if (is_string($subsets)) {
            $subsets = explode(',', $subsets);
        }
        if (!is_array($subsets) || !$subsets) {
            return self::DEFAULT_SUBSETS;
        }
        $out = [];
        foreach ($subsets as $s) {
            $s = strtolower(trim((string) $s));
            if (preg_match('/^[a-z0-9\-\[\]]{1,32}$/', $s) && !in_array($s, $out, true)) {
                $out[] = $s;
            }
        }
        return $out ?: self::DEFAULT_SUBSETS;
    }

    /** "Inter", "Inter:400,700", or {family, weights, styles}. */
    private static function normalizeFamilyArg($item, array $defaultWeights, array $defaultStyles): ?array
    {
        $weights = [];
        $styles = [];
        if (is_string($item)) {
            [$family, $spec] = array_pad(explode(':', $item, 2), 2, '');
            $weights = self::normalizeWeights($spec);
        } elseif (is_array($item)) {
            $family = (string) ($item['family'] ?? $item['name'] ?? '');
            $weights = self::normalizeWeights($item['weights'] ?? null);
            $styles = self::normalizeStyles($item['styles'] ?? null);
        } else {
            return null;
        }
        $family = trim($family, " \t\"'");
        if (!self::validFamily($family)) {
            return null;
        }
        return ['family' => $family, 'weights' => $weights ?: $defaultWeights, 'styles' => $styles ?: $defaultStyles];
    }

    private static function mergeRequest(array $requests, array $req): array
    {
        $key = strtolower($req['family']);
        if (isset($requests[$key])) {
            $requests[$key]['weights'] = array_values(array_unique(array_merge($requests[$key]['weights'], $req['weights'])));
            $requests[$key]['styles'] = array_values(array_unique(array_merge($requests[$key]['styles'], $req['styles'])));
        } else {
            $requests[$key] = $req;
        }
        return $requests;
    }

    private static function summary(array $families, int $bytes): array
    {
        $s = ['families' => count($families), 'files' => 0, 'would_download' => 0, 'installed' => 0, 'exists' => 0, 'pending' => 0, 'errors' => 0, 'downloaded_bytes' => $bytes];
        foreach ($families as $e) {
            if (!empty($e['error'])) {
                $s['errors']++;
            }
            foreach ($e['files'] as $f) {
                $s['files']++;
                $k = $f['status'] === 'error' ? 'errors' : $f['status'];
                $s[$k] = ($s[$k] ?? 0) + 1;
            }
        }
        return $s;
    }
}
