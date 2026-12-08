<?php
/**
 * Turning one site's URLs into another's, in every form a site writes them.
 *
 * The same address appears three ways across a WordPress, and a rewrite that
 * knew only the first left the other two pointing at the site somebody just
 * migrated away from:
 *
 *   https://old.com        plain, in post_content and ordinary meta
 *   https:\/\/old.com      JSON, which is how Elementor stores every URL in
 *                          `_elementor_data` — and how most builders do
 *   https%3A%2F%2Fold.com  percent-encoded, in redirect and share links
 *
 * Recursive, because meta and options are unserialized on the way in: a value
 * can be an array of arrays with the URL somewhere at the bottom, and
 * str_replace on an array replaces nothing and warns.
 *
 * ON UPLOADS, AND WHY IT CHANGED. Media used to be exempt: the files stayed on
 * the source, which went on serving them, so a URL pointing into uploads was
 * not a link to re-home but the address of a file that existed in exactly one
 * place. Rewriting it produced a page full of empty frames.
 *
 * Media now crosses (see Media). When it does, the exemption inverts: the file
 * is HERE, at the same relative path, and leaving the URL alone is what leaves
 * a migrated site loading its images off hosting the customer is cancelling.
 * So the caller says which world it is in, and both are correct — the mistake
 * is applying either one unconditionally.
 *
 * @package WPOS
 */

namespace WPOS\Chat\Transfer;

if (!defined('ABSPATH')) {
    exit;
}

class Rewrite {

    /**
     * @param  mixed  $value          any shape; returned in the same shape.
     * @param  string $sourceUrl      the site the payload came from, no trailing slash.
     * @param  string $destUrl        this site, no trailing slash.
     * @param  string $uploadsPath    the source's uploads path, relative to its home url.
     * @param  bool   $includeUploads true when the media files crossed too, so
     *                                uploads URLs must point here as well.
     * @return mixed
     */
    public static function urls($value, string $sourceUrl, string $destUrl, string $uploadsPath = '/wp-content/uploads', bool $includeUploads = false) {
        if ($sourceUrl === '' || $sourceUrl === $destUrl) {
            return $value;
        }

        if (is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = self::urls($v, $sourceUrl, $destUrl, $uploadsPath, $includeUploads);
            }
            return $value;
        }
        if (is_object($value)) {
            foreach (get_object_vars($value) as $k => $v) {
                $value->$k = self::urls($v, $sourceUrl, $destUrl, $uploadsPath, $includeUploads);
            }
            return $value;
        }
        if (!is_string($value) || $value === '') {
            return $value;
        }

        /* When the files cross, the uploads URL is rewritten WHOLE — base path
           included — before the domain pass runs.
           Swapping only the domain assumes both installs keep their media at
           the same path, which is true until it is not: an install with a
           custom UPLOADS constant, or a multisite child whose files live under
           /wp-content/uploads/sites/7/, would have every image rewritten to a
           correct domain and a path that does not exist here. The files were
           unpacked under THIS site's uploads directory, so that is the address
           they have. */
        if ($includeUploads && $uploadsPath !== '') {
            $localUploads = self::localUploadsUrl();
            $sourceUploads = $sourceUrl . $uploadsPath;
            if ($localUploads !== '' && $localUploads !== $sourceUploads) {
                foreach (self::encodings($sourceUploads, $localUploads) as [$from, $to]) {
                    if ($from !== '' && strpos($value, $from) !== false) {
                        $value = str_replace($from, $to, $value);
                    }
                }
            }
        }

        /* One pass per encoding, each with a negative lookahead for the uploads
           path in that same encoding — unless uploads are crossing, in which
           case there is nothing to exempt and the lookahead is dropped. A plain
           str_replace cannot express "not when followed by this", which is the
           whole requirement. */
        $forms = [
            // plain — post_content, ordinary meta
            [$sourceUrl, $destUrl, $uploadsPath],
            // JSON-escaped — how Elementor stores every URL it holds
            [
                str_replace('/', '\\/', $sourceUrl),
                str_replace('/', '\\/', $destUrl),
                str_replace('/', '\\/', $uploadsPath),
            ],
            // percent-encoded — redirect and share links
            [rawurlencode($sourceUrl), rawurlencode($destUrl), rawurlencode($uploadsPath)],
        ];

        foreach ($forms as [$from, $to, $exempt]) {
            if ($from === '' || strpos($value, $from) === false) {
                continue;
            }
            $pattern = $includeUploads || $exempt === ''
                ? '#' . preg_quote($from, '#') . '#'
                : '#' . preg_quote($from, '#') . '(?!' . preg_quote($exempt, '#') . ')#';

            $rewritten = preg_replace($pattern, str_replace('\\', '\\\\', $to), $value);

            /* preg_replace returns null on failure (a pathological backtrack on
               a very large _elementor_data). Keeping the original is the safe
               half of that trade: a link home is recoverable, a blanked page is
               not. */
            if ($rewritten !== null) {
                $value = $rewritten;
            }
        }

        return $value;
    }

    /** This site's uploads URL, read once per request. */
    private static function localUploadsUrl(): string {
        static $url = null;

        if ($url === null) {
            $uploads = wp_upload_dir();
            $url = rtrim((string) ($uploads['baseurl'] ?? ''), '/');
        }
        return $url;
    }

    /**
     * One string pair per way a URL is written: plain, JSON-escaped,
     * percent-encoded.
     *
     * @return array<int,array{0:string,1:string}>
     */
    private static function encodings(string $from, string $to): array {
        return [
            [$from, $to],
            [str_replace('/', '\\/', $from), str_replace('/', '\\/', $to)],
            [rawurlencode($from), rawurlencode($to)],
        ];
    }

    /**
     * Re-point every id inside a value, through a map.
     *
     * Used for the handful of options and meta values that hold a bare post,
     * attachment or term id. Not applied blindly to everything: a number in a
     * settings array is far more often a font size than it is a post id, and a
     * rewrite that guessed would corrupt more than it fixed.
     *
     * @param  mixed          $value
     * @param  array<int,int> $map
     * @return mixed
     */
    public static function id($value, array $map) {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $out[$k] = self::id($v, $map);
            }
            return $out;
        }
        if (is_numeric($value)) {
            $id = (int) $value;
            return isset($map[$id]) ? $map[$id] : $value;
        }
        return $value;
    }
}
