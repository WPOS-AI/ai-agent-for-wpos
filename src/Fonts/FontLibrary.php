<?php

namespace WPOS\Fonts;

defined('ABSPATH') || exit;

/**
 * WordPress Fonts Library integration (WP 6.5+).
 *
 * Uploaded fonts go HERE — into the Fonts Library (wp_font_family / wp_font_face
 * posts, files stored under wp-content/fonts) — NOT the Media Library, so they
 * don't clutter Media → Library and are managed as real fonts. This class also
 * makes those fonts actually render everywhere:
 *   - emits @font-face CSS on the front end and in the Elementor editor/preview,
 *   - registers the families in Elementor's font picker (works without Pro).
 *
 * Everything is gated on the Fonts Library post types existing, so it no-ops on
 * WordPress < 6.5.
 */
class FontLibrary
{
    private const FONT_EXTS      = ['woff', 'woff2', 'ttf', 'otf'];
    private const OUR_META       = '_wpos_font';        // marks faces we created
    private const HASH_META      = '_wpos_font_sha256'; // content dedupe
    private const SOURCE_ZIP_META = '_wpos_source_zip'; // zip-folder grouping
    private const SOURCE_URL_META = '_wpos_font_source_url'; // remote file a self-hosted face came from
    private const ELEMENTOR_GROUP = 'wpos';
    /** Largest WOFF table we will inflate (fvar tables are a few hundred bytes). */
    private const MAX_WOFF_TABLE_BYTES = 65536;

    /**
     * font-weight range for a variable font whose wght axis can't be read
     * (WOFF2 is Brotli-compressed, so only TTF/OTF/WOFF tables are parsed).
     * Covers every CSS weight keyword, so the browser never fakes bold.
     */
    public const VARIABLE_WEIGHT_DEFAULT = '100 900';

    /** True when the WP 6.5+ Fonts Library is available. */
    public function available(): bool
    {
        return post_type_exists('wp_font_family')
            && post_type_exists('wp_font_face')
            && function_exists('wp_get_font_dir');
    }

    public static function isFontFilename(string $filename): bool
    {
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));
        return in_array($ext, self::FONT_EXTS, true);
    }

    /**
     * Store raw font bytes in the Fonts Library. Reuses an existing face when
     * the same bytes were already uploaded (content dedupe). Returns a
     * descriptor array, or null on failure / when the Fonts Library isn't
     * available (caller then falls back to the Media Library path).
     */
    public function storeFont(string $bytes, string $filename, string $sourceZip = ''): ?array
    {
        if (!$this->available()) {
            return null;
        }

        // Content dedupe — same bytes already in the library → reuse it.
        $sha = hash('sha256', $bytes);
        $dupe = $this->findFaceByHash($sha);
        if ($dupe) {
            return $this->faceDescriptor($dupe, true);
        }

        $filename = sanitize_file_name($filename);
        [$familyName, $weight, $style] = self::describeFontFile($bytes, $filename);

        return $this->writeFace($bytes, $filename, $sha, [
            'family' => $familyName,
            'weight' => $weight,
            'style'  => $style,
        ], $sourceZip);
    }

    /**
     * Store font bytes whose face is already known (family, weight, style,
     * unicode range), e.g. a file downloaded from the Google Fonts CSS API,
     * where the CSS states those values exactly and the filename says nothing.
     *
     * @param array{family:string,weight:string,style?:string,unicode_range?:string,source_url?:string} $face
     */
    public function storeFontFace(string $bytes, string $filename, array $face): ?array
    {
        if (!$this->available()) {
            return null;
        }
        $face['family'] = trim(str_replace(['"', "'"], '', (string) ($face['family'] ?? '')));
        if ($face['family'] === '' || trim((string) ($face['weight'] ?? '')) === '') {
            return null;
        }

        $sha = hash('sha256', $bytes);
        $dupe = $this->findFaceByHash($sha);
        if ($dupe) {
            return $this->faceDescriptor($dupe, true);
        }

        return $this->writeFace($bytes, sanitize_file_name($filename), $sha, $face, '');
    }

    /** The face we self-hosted from this remote URL, if any. */
    public function findFaceBySourceUrl(string $url): ?int
    {
        if (!$this->available() || $url === '') {
            return null;
        }
        $ids = get_posts([
            'post_type'   => 'wp_font_face',
            'post_status' => 'publish',
            'numberposts' => 1,
            'fields'      => 'ids',
            'meta_key'    => self::SOURCE_URL_META,
            'meta_value'  => $url,
        ]);
        return !empty($ids) ? (int) $ids[0] : null;
    }

    /**
     * Write the file into wp-content/fonts and register the family + face.
     *
     * @param array{family:string,weight:string,style?:string,unicode_range?:string,source_url?:string} $face
     */
    private function writeFace(string $bytes, string $filename, string $sha, array $face, string $sourceZip): ?array
    {
        $familyName = (string) $face['family'];
        $weight = (string) $face['weight'];
        $style = (string) (($face['style'] ?? '') ?: 'normal');
        $unicodeRange = self::cleanUnicodeRange((string) ($face['unicode_range'] ?? ''));
        $slug = sanitize_title($familyName);
        if ($slug === '' || $filename === '') {
            return null;
        }

        // Write the font file into wp-content/fonts (NOT the media library).
        $font_dir = wp_get_font_dir();
        $dir = $font_dir['path'] ?? '';
        $baseurl = $font_dir['url'] ?? '';
        if (!$dir || !wp_mkdir_p($dir)) {
            return null;
        }
        $unique = wp_unique_filename($dir, $filename);
        $target = trailingslashit($dir) . $unique;
        if (file_put_contents($target, $bytes) === false) {
            return null;
        }
        $url = trailingslashit($baseurl) . $unique;

        $family_id = $this->findOrCreateFamily($familyName, $slug);
        if (!$family_id) {
            wp_delete_file($target);
            return null;
        }

        $face_settings = [
            'fontFamily' => $familyName,
            'fontStyle'  => $style,
            'fontWeight' => $weight,
            'fontDisplay' => 'swap',
            'src'        => [$url],
        ];
        if ($unicodeRange !== '') {
            $face_settings['unicodeRange'] = $unicodeRange;
        }
        $face_id = wp_insert_post([
            'post_type'    => 'wp_font_face',
            'post_status'  => 'publish',
            'post_parent'  => $family_id,
            'post_title'   => trim($familyName . ' ' . $weight . ' ' . $style),
            'post_content' => wp_json_encode($face_settings),
        ], true);
        if (is_wp_error($face_id) || !$face_id) {
            wp_delete_file($target);
            return null;
        }

        // `_wp_font_face_file` (basename, relative to the fonts dir) is WordPress
        // core's own bookkeeping — core deletes the file when the face post is
        // deleted, so our DELETE /fonts endpoint gets file cleanup for free.
        add_post_meta($face_id, '_wp_font_face_file', $unique);
        update_post_meta($face_id, self::OUR_META, 1);
        update_post_meta($face_id, self::HASH_META, $sha);
        if ($sourceZip !== '') {
            update_post_meta($face_id, self::SOURCE_ZIP_META, sanitize_text_field($sourceZip));
        }
        if (!empty($face['source_url'])) {
            update_post_meta($face_id, self::SOURCE_URL_META, esc_url_raw((string) $face['source_url']));
        }

        return $this->faceDescriptor($face_id, false);
    }

    /** List every font face we registered, newest first. */
    public function listFonts(): array
    {
        if (!$this->available()) {
            return [];
        }
        $faces = get_posts([
            'post_type'   => 'wp_font_face',
            'post_status' => 'publish',
            'numberposts' => 500,
            'orderby'     => 'date',
            'order'       => 'DESC',
            'meta_key'    => self::OUR_META,
            'meta_value'  => '1',
        ]);
        $out = [];
        foreach ($faces as $face) {
            $d = $this->faceDescriptor($face->ID, false);
            if ($d) {
                $out[] = $d;
            }
        }
        return $out;
    }

    /**
     * Delete a font face (and its family if that leaves the family empty).
     * wp_delete_post on a wp_font_face removes the underlying file via core.
     */
    public function deleteFace(int $faceId): bool
    {
        if (!$this->available()) {
            return false;
        }
        $face = get_post($faceId);
        if (!$face || $face->post_type !== 'wp_font_face') {
            return false;
        }
        $family_id = (int) $face->post_parent;
        wp_delete_post($faceId, true);

        if ($family_id) {
            $remaining = get_children([
                'post_parent' => $family_id,
                'post_type'   => 'wp_font_face',
                'numberposts' => 1,
            ]);
            if (empty($remaining)) {
                wp_delete_post($family_id, true);
            }
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Rendering: @font-face CSS + Elementor picker
    // ------------------------------------------------------------------

    /** Build the @font-face CSS for every font we registered. */
    public function buildFontFaceCss(): string
    {
        if (!$this->available()) {
            return '';
        }
        $css = '';
        foreach ($this->listFonts() as $f) {
            if (empty($f['url'])) {
                continue;
            }
            $format = $this->srcFormat($f['url']);
            $range = self::cleanUnicodeRange((string) ($f['unicode_range'] ?? ''));
            $css .= sprintf(
                "@font-face{font-family:\"%s\";font-style:%s;font-weight:%s;font-display:swap;src:url(\"%s\")%s;%s}\n",
                str_replace('"', '', $f['family']),
                $f['style'] ?: 'normal',
                $f['weight'] ?: '400',
                esc_url_raw($f['url']),
                $format ? " format(\"{$format}\")" : '',
                $range !== '' ? "unicode-range:{$range};" : ''
            );
        }
        return $css;
    }

    /** wp_enqueue_scripts / Elementor style callback — print the @font-face CSS. */
    public function enqueueFontFaces(): void
    {
        $css = $this->buildFontFaceCss();
        if ($css === '') {
            return;
        }
        // Register a tiny handle so wp_add_inline_style has something to attach.
        if (!wp_style_is('wpos-fonts', 'registered')) {
            wp_register_style('wpos-fonts', false, [], WPOS_VERSION);
        }
        wp_enqueue_style('wpos-fonts');
        wp_add_inline_style('wpos-fonts', $css);
    }

    /** Front-end fallback: echo the @font-face CSS directly in <head>. */
    public function printFontFacesInHead(): void
    {
        $css = $this->buildFontFaceCss();
        if ($css === '') {
            return;
        }
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- @font-face CSS from buildFontFaceCss() inside a <style> element; HTML-escaping would corrupt the CSS quoting.
        echo "<style id=\"wpos-fonts\">\n" . $css . "</style>\n";
    }

    /** Filter: elementor/fonts/additional_fonts — add our families to the picker. */
    public function registerElementorFonts($fonts)
    {
        if (!is_array($fonts) || !$this->available()) {
            return $fonts;
        }
        foreach ($this->listFonts() as $f) {
            if (!empty($f['family'])) {
                $fonts[$f['family']] = self::ELEMENTOR_GROUP;
            }
        }
        return $fonts;
    }

    /** Filter: elementor/fonts/groups — label our picker group. */
    public function registerElementorFontGroup($groups)
    {
        if (is_array($groups)) {
            $groups[self::ELEMENTOR_GROUP] = __('Custom Fonts', 'ai-agent-for-wpos');
        }
        return $groups;
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    private function findFaceByHash(string $sha): ?int
    {
        $ids = get_posts([
            'post_type'   => 'wp_font_face',
            'post_status' => 'any',
            'numberposts' => 1,
            'fields'      => 'ids',
            'meta_key'    => self::HASH_META,
            'meta_value'  => $sha,
        ]);
        return !empty($ids) ? (int) $ids[0] : null;
    }

    private function findOrCreateFamily(string $familyName, string $slug): ?int
    {
        $family = get_page_by_path($slug, OBJECT, 'wp_font_family');
        if ($family instanceof \WP_Post) {
            return (int) $family->ID;
        }
        $settings = [
            'name'       => $familyName,
            'slug'       => $slug,
            'fontFamily' => sprintf('"%s", sans-serif', $familyName),
        ];
        $id = wp_insert_post([
            'post_type'    => 'wp_font_family',
            'post_status'  => 'publish',
            'post_title'   => $familyName,
            'post_name'    => $slug,
            'post_content' => wp_json_encode($settings),
        ], true);
        return (is_wp_error($id) || !$id) ? null : (int) $id;
    }

    private function faceDescriptor(int $faceId, bool $duplicate): ?array
    {
        $face = get_post($faceId);
        if (!$face) {
            return null;
        }
        $settings = json_decode((string) $face->post_content, true);
        $settings = is_array($settings) ? $settings : [];
        $src = (array) ($settings['src'] ?? []);
        $url = $src[0] ?? '';
        $family_id = (int) $face->post_parent;
        $file = get_post_meta($faceId, '_wp_font_face_file', true);
        $path = $file ? trailingslashit((wp_get_font_dir()['path'] ?? '')) . $file : '';

        return [
            'id'         => $faceId,
            'family_id'  => $family_id,
            'family'     => (string) ($settings['fontFamily'] ?? get_the_title($family_id)),
            'slug'       => $family_id ? get_post_field('post_name', $family_id) : '',
            'weight'     => (string) ($settings['fontWeight'] ?? '400'),
            'style'      => (string) ($settings['fontStyle'] ?? 'normal'),
            'unicode_range' => (string) ($settings['unicodeRange'] ?? ''),
            'url'        => $url,
            'filename'   => $file ?: basename((string) $url),
            'size'       => ($path && file_exists($path)) ? (int) filesize($path) : 0,
            'source_zip' => get_post_meta($faceId, self::SOURCE_ZIP_META, true) ?: null,
            'duplicate'  => $duplicate,
        ];
    }

    /**
     * A CSS unicode-range value ("U+0000-00FF, U+0131, U+0??"), or '' when the
     * input is anything else, so a stored value can never break out of the
     * printed @font-face rule.
     */
    public static function cleanUnicodeRange(string $range): string
    {
        $range = trim($range);
        if ($range === '' || strlen($range) > 4096) {
            return '';
        }
        return preg_match('/^U\+[0-9A-F?]{1,6}(?:-[0-9A-F]{1,6})?(?:\s*,\s*U\+[0-9A-F?]{1,6}(?:-[0-9A-F]{1,6})?)*$/i', $range)
            ? $range
            : '';
    }

    private function srcFormat(string $url): string
    {
        $ext = strtolower((string) pathinfo(wp_parse_url($url, PHP_URL_PATH) ?: $url, PATHINFO_EXTENSION));
        return [
            'woff2' => 'woff2',
            'woff'  => 'woff',
            'ttf'   => 'truetype',
            'otf'   => 'opentype',
        ][$ext] ?? '';
    }

    /**
     * Work out [familyName, weight, style] for an uploaded font file.
     *
     * Static fonts take weight and style from the filename. Variable fonts
     * (Inter[wght].woff2, Inter-VariableFont_wght.ttf, InterVariable.woff2)
     * get a font-weight RANGE ("100 900"): read from the file's fvar wght axis
     * when the tables are readable, otherwise VARIABLE_WEIGHT_DEFAULT. Without
     * the range one variable file was registered as weight 400 only, so every
     * other weight fell back to synthetic bold or the next font in the stack.
     */
    public static function describeFontFile(string $bytes, string $filename): array
    {
        $base = (string) pathinfo($filename, PATHINFO_FILENAME);
        [$familyName, $weight, $style] = self::parseFontName(self::stripVariableTokens($base));

        $axis = self::readWeightAxis($bytes);
        if (is_array($axis)) {
            $weight = $axis[0] === $axis[1] ? (string) $axis[0] : $axis[0] . ' ' . $axis[1];
        } elseif ($axis === null && self::looksVariableByName($base)) {
            $weight = self::VARIABLE_WEIGHT_DEFAULT;
        }
        return [$familyName, $weight, $style];
    }

    /**
     * Filename hints for a variable font. sanitize_file_name() strips "[",
     * "]" and ",", so "Inter[wght]" arrives as "Interwght": match the bare
     * axis tag too ("wght" is not a word that occurs in family names).
     */
    private static function looksVariableByName(string $base): bool
    {
        return (bool) preg_match('/wght|variable|(?:^|[-_ ])VF(?:$|[-_ ])/i', $base);
    }

    /** Remove variable-font markers so they don't end up in the family name. */
    private static function stripVariableTokens(string $base): string
    {
        $out = preg_replace(
            [
                '/\[[^\]]*\]/',                                          // [wght], [opsz,wght]
                '/[-_ ]*VariableFont(?:_[a-z,]+)?/i',                     // -VariableFont_wght
                '/[-_ ]*(?:(?:opsz|wdth|slnt|ital|grad),?)*wght(?:,?(?:opsz|wdth|slnt|ital|grad))*/i',
                '/[-_ ]*Variable/i',                                       // InterVariable
                '/(?:^|[-_ ])VF(?=$|[-_ ])/i',                             // Inter-VF
            ],
            '',
            $base
        );
        $out = trim((string) $out, " -_");
        return $out !== '' ? $out : $base;
    }

    /**
     * Read the wght axis from a TTF/OTF or WOFF (1.0) file's fvar table.
     *
     * @return array{0:int,1:int}|false|null [min, max] when the font has a wght
     *   axis; false when the tables were readable and there is no wght axis
     *   (a static font, whatever its name says); null when the format can't be
     *   parsed here (WOFF2, collections, truncated or unknown data).
     */
    private static function readWeightAxis(string $bytes)
    {
        $len = strlen($bytes);
        if ($len < 12) {
            return null;
        }
        $sig = substr($bytes, 0, 4);
        $fvar = null;

        if ($sig === 'wOFF') {
            if ($len < 44) {
                return null;
            }
            $numTables = unpack('n', $bytes, 12)[1];
            for ($i = 0; $i < $numTables; $i++) {
                $p = 44 + $i * 20;
                if ($p + 20 > $len) {
                    return null;
                }
                $e = unpack('a4tag/Noffset/Ncomp/Norig', $bytes, $p);
                if ($e['tag'] !== 'fvar') {
                    continue;
                }
                if ($e['offset'] + $e['comp'] > $len) {
                    return null;
                }
                $fvar = substr($bytes, $e['offset'], $e['comp']);
                if ($e['comp'] < $e['orig']) {
                    // Bounded inflate: the output may never exceed the declared
                    // origLength (itself capped; an fvar table is a few hundred
                    // bytes), and must match it exactly. 0 would mean "unlimited"
                    // to gzuncompress, so it is rejected by the comp < orig check
                    // above and the cap below.
                    if ($e['orig'] > self::MAX_WOFF_TABLE_BYTES) {
                        return null;
                    }
                    $fvar = function_exists('gzuncompress') ? @gzuncompress($fvar, $e['orig']) : false;
                    if ($fvar === false || strlen($fvar) !== $e['orig']) {
                        return null;
                    }
                }
                break;
            }
        } elseif ($sig === "\x00\x01\x00\x00" || $sig === 'OTTO' || $sig === 'true') {
            $numTables = unpack('n', $bytes, 4)[1];
            for ($i = 0; $i < $numTables; $i++) {
                $p = 12 + $i * 16;
                if ($p + 16 > $len) {
                    return null;
                }
                $e = unpack('a4tag/Nsum/Noffset/Nlength', $bytes, $p);
                if ($e['tag'] !== 'fvar') {
                    continue;
                }
                if ($e['offset'] + $e['length'] > $len) {
                    return null;
                }
                $fvar = substr($bytes, $e['offset'], $e['length']);
                break;
            }
        } else {
            return null;
        }

        if ($fvar === null) {
            return false;
        }
        if (strlen($fvar) < 16) {
            return null;
        }
        $h = unpack('nmajor/nminor/naxes/nreserved/ncount/nsize', $fvar);
        for ($i = 0; $i < $h['count']; $i++) {
            $p = $h['axes'] + $i * $h['size'];
            if ($h['size'] < 20 || $p + 20 > strlen($fvar)) {
                return null;
            }
            $a = unpack('a4tag/Nmin/Ndef/Nmax', $fvar, $p);
            if ($a['tag'] !== 'wght') {
                continue;
            }
            $toInt = static function (int $fixed): int {
                if ($fixed >= 0x80000000) {
                    $fixed -= 0x100000000;
                }
                return max(1, min(1000, (int) round($fixed / 65536)));
            };
            $min = $toInt($a['min']);
            $max = $toInt($a['max']);
            return $min <= $max ? [$min, $max] : [$max, $min];
        }
        return false;
    }

    /**
     * Parse a font filename base into [familyName, weight, style]. Compound
     * keywords are matched before their substrings (extrabold before bold) so
     * "Inter-ExtraBold" → ["Inter", "800", "normal"].
     */
    private static function parseFontName(string $base): array
    {
        $weights = [
            'thin' => '100', 'extralight' => '200', 'ultralight' => '200',
            'semibold' => '600', 'demibold' => '600', 'extrabold' => '800', 'ultrabold' => '800',
            'light' => '300', 'regular' => '400', 'normal' => '400', 'book' => '400',
            'medium' => '500', 'bold' => '700', 'black' => '900', 'heavy' => '900',
        ];
        $lower = strtolower($base);
        $style = (strpos($lower, 'italic') !== false || strpos($lower, 'oblique') !== false) ? 'italic' : 'normal';
        $weight = '400';
        foreach ($weights as $kw => $w) {
            if (strpos($lower, $kw) !== false) {
                $weight = $w;
                break;
            }
        }
        $name = preg_replace(
            '/[-_ ]*(thin|extralight|ultralight|light|regular|normal|book|medium|semibold|demibold|bold|extrabold|ultrabold|black|heavy|italic|oblique)/i',
            '',
            $base
        );
        $name = trim(preg_replace('/[-_]+/', ' ', (string) $name));
        if ($name === '') {
            $name = $base;
        }
        return [ucwords($name), $weight, $style];
    }
}
