<?php
/**
 * font.install / font.uninstall through the Font Library (03 §6, decision J).
 *
 * Install (live immediately, inert until the kit references the family):
 *  - the family is a wp_font_family post created through core's controller in process
 *    (rest_do_request POST /wp/v2/font-families, WP_REST_Font_Families_Controller, font_family_settings
 *    {name, slug, fontFamily}); an existing family with the slug is reused;
 *  - each face's file is downloaded (download_url(), wp-admin/includes/file.php, so pre_http_request and the
 *    safe-URL rules apply) and moved into the fonts directory with wp_handle_sideload() under the same overrides
 *    core's font upload uses (upload_dir _wp_filter_font_directory, mimes WP_Font_Utils::get_allowed_font_mime_types,
 *    WP_REST_Font_Faces_Controller::handle_font_file_upload, 7.1.5). The controller itself takes files only as
 *    real uploads (wp_handle_upload checks is_uploaded_file), so the face is then created through it with the
 *    file's URL as `src` and the file recorded as `_wp_font_face_file` (relative to the fonts directory), exactly
 *    what its create_item() stores (class-wp-rest-font-faces-controller.php:325-400): deleting the face post
 *    deletes the file (_wp_before_delete_font_face, wp-includes/fonts.php:244);
 *  - `collection` + `collection_family` take the family and its faces from a registered font collection
 *    (WP_Font_Library::get_font_collection()->get_data(), class-wp-font-collection.php; the Google Fonts collection
 *    is fetched over HTTP).
 *
 * Uninstall: nothing is deleted when the op runs; the family is scheduled and deleted at gb_publish of the kit
 * (deleteFamilies()). Before a face post is deleted its files are recorded in the undo ledger (kind font_file,
 * UndoState), so undoing the publish puts the files back with the posts (WORKPLAN gaps P3-W 72).
 *
 * Feature: the Font Library exists when the wp_font_family post type is registered and wp_get_font_dir() exists
 * (6.5); otherwise gb_unsupported_feature.
 *
 * Owner: GB-KIT. Spec: 03 §6.
 *
 * @package WPOS\GutenbergEngine\Kit
 */

namespace WPOS\GutenbergEngine\Kit;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Fonts
{
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,99}$/';

    /** Faces per install. */
    public const MAX_FACES = 30;

    /** Seconds per font file download. */
    public const TIMEOUT = 30;

    private const UNDO_RECORDER = '\\WPOS\\Undo\\UndoRecorder';
    private const UNDO_STATE = '\\WPOS\\Undo\\UndoState';

    /**
     * Install a font family (live immediately); returns the op row data:
     * {slug, name, font_family, family_id, created, face_ids, faces: [{src, fontWeight, fontStyle, ...}], preset}.
     * `preset` is the settings.typography.fontFamilies entry that activates it.
     *
     * @param array<string,mixed> $op the font.install op
     * @return array<string,mixed>
     */
    public function install(array $op): array
    {
        self::requireLibrary();
        $spec = $this->spec($op);

        $made = ['family_id' => null, 'created' => false, 'face_ids' => []];
        try {
            $family = $this->family($spec['slug']);
            if ($family === null) {
                $made['family_id'] = $this->createFamily($spec);
                $made['created'] = true;
            } else {
                $made['family_id'] = (int) $family->ID;
            }
            $existing = $this->faceSlugs((int) $made['family_id']);
            $faces = [];
            foreach ($spec['faces'] as $face) {
                $settings = ['fontFamily' => $spec['font_family'], 'fontWeight' => $face['fontWeight'], 'fontStyle' => $face['fontStyle']];
                if (isset($face['unicodeRange'])) {
                    $settings['unicodeRange'] = $face['unicodeRange'];
                }
                $faceSlug = class_exists('\WP_Font_Utils') ? \WP_Font_Utils::get_font_face_slug($settings + ['src' => $face['src']]) : '';
                if ($faceSlug !== '' && isset($existing[$faceSlug])) {
                    $faces[] = $existing[$faceSlug];
                    continue;
                }
                [$url, $relative] = $this->sideload($face['src']);
                $settings['src'] = $url;
                $made['face_ids'][] = $this->createFace((int) $made['family_id'], $settings, $relative);
                $faces[] = $settings;
            }
        } catch (EngineError $e) {
            $this->remove($made);
            throw $e;
        }

        $preset = ['name' => $spec['name'], 'slug' => $spec['slug'], 'fontFamily' => $spec['font_family']];
        if ($faces !== []) {
            $preset['fontFace'] = array_map(static function (array $f): array {
                $f['src'] = (array) $f['src'];
                return $f;
            }, $faces);
        }
        return [
            'slug' => $spec['slug'],
            'name' => $spec['name'],
            'font_family' => $spec['font_family'],
            'family_id' => (int) $made['family_id'],
            'created' => $made['created'],
            'face_ids' => $made['face_ids'],
            'faces' => $faces,
            'preset' => $preset,
        ];
    }

    /**
     * Schedule a font family for deletion at publish: {slug, family_id|null, scheduled}. `scheduled` is false when
     * the Font Library has no such family (only the kit's preset is removed then).
     */
    public function uninstall(string $slug): array
    {
        $family = self::libraryAvailable() ? $this->family($slug) : null;
        return ['slug' => $slug, 'family_id' => $family !== null ? (int) $family->ID : null, 'scheduled' => $family !== null];
    }

    // -----------------------------------------------------------------
    // Added by GB-KIT (not in the GB-FOUND interface table)
    // -----------------------------------------------------------------

    /** The library's wp_font_family post with $slug, or null. */
    public function family(string $slug): ?\WP_Post
    {
        if (!function_exists('get_posts')) {
            return null;
        }
        $posts = get_posts([
            'post_type' => 'wp_font_family', 'name' => $slug, 'post_status' => 'publish',
            'posts_per_page' => 1, 'no_found_rows' => true, 'suppress_filters' => true,
        ]);
        return isset($posts[0]) && $posts[0] instanceof \WP_Post ? $posts[0] : null;
    }

    /**
     * Undo what an install made (the batch failed later): faces it created, and the family when it created it.
     * Returns false when something could not be deleted.
     *
     * @param array{family_id?:int|null, created?:bool, face_ids?:list<int>} $made
     */
    public function remove(array $made): bool
    {
        $ok = true;
        foreach ((array) ($made['face_ids'] ?? []) as $id) {
            // before_delete_post → _wp_before_delete_font_face deletes the file (wp-includes/fonts.php:244).
            $ok = (bool) wp_delete_post((int) $id, true) && $ok;
        }
        if (!empty($made['created']) && !empty($made['family_id'])) {
            $ok = (bool) wp_delete_post((int) $made['family_id'], true) && $ok;
        }
        return $ok;
    }

    /**
     * gb_publish of the kit (04 §3.3 step 4): delete the families $slugs, faces first, each face's files recorded
     * in the undo ledger before core deletes them. Returns the slugs deleted.
     *
     * @param list<string> $slugs
     * @return list<string>
     */
    public function deleteFamilies(array $slugs): array
    {
        if (!self::libraryAvailable()) {
            return [];
        }
        $deleted = [];
        foreach (array_unique($slugs) as $slug) {
            $family = $this->family((string) $slug);
            if ($family === null) {
                continue;
            }
            foreach ($this->faceIds((int) $family->ID) as $faceId) {
                foreach ((array) get_post_meta($faceId, '_wp_font_face_file', false) as $file) {
                    self::recordFile((string) $file);
                }
                wp_delete_post($faceId, true);
            }
            // deleted_post → _wp_after_delete_font_family (wp-includes/fonts.php:217) would delete remaining faces.
            if (wp_delete_post((int) $family->ID, true)) {
                $deleted[] = (string) $slug;
            }
        }
        return $deleted;
    }

    /** The Font Library is available (wp_font_family registered, wp_get_font_dir(), 6.5). */
    public static function libraryAvailable(): bool
    {
        return function_exists('post_type_exists') && post_type_exists('wp_font_family') && function_exists('wp_get_font_dir');
    }

    /**
     * The normalised install spec of a font.install op without the collection lookup (pure):
     * {slug, name, font_family, faces: [{src, fontWeight, fontStyle, unicodeRange?}]}.
     *
     * @param array<string,mixed> $op
     * @return array<string,mixed>
     */
    public static function specOf(array $op): array
    {
        $slug = $op['slug'] ?? null;
        if (!is_string($slug) || preg_match(self::SLUG_PATTERN, $slug) !== 1) {
            throw EngineError::invalidInput('font.install needs a lowercase slug (a-z, 0-9, -)', ['field' => 'slug']);
        }
        $name = isset($op['name']) && is_string($op['name']) && trim($op['name']) !== '' ? trim($op['name']) : null;
        $family = isset($op['font_family']) && is_string($op['font_family']) && trim($op['font_family']) !== '' ? trim($op['font_family']) : null;
        if ($name === null || $family === null) {
            throw EngineError::invalidInput('font.install needs name and font_family (or collection and collection_family)', ['field' => $name === null ? 'name' : 'font_family']);
        }
        $faces = $op['faces'] ?? null;
        if (!is_array($faces) || $faces === [] || !array_is_list($faces)) {
            throw EngineError::invalidInput('font.install needs faces: [{src, weight?, style?, unicode_range?}]', ['field' => 'faces']);
        }
        if (count($faces) > self::MAX_FACES) {
            throw new EngineError(ErrorCodes::GB_TOO_LARGE, ['what' => 'font.install faces', 'limit' => self::MAX_FACES]);
        }
        $out = [];
        foreach ($faces as $n => $face) {
            if (!is_array($face)) {
                throw EngineError::invalidInput("faces[{$n}] is not an object", ['field' => "faces.{$n}"]);
            }
            $extra = array_diff(array_keys($face), ['src', 'weight', 'style', 'unicode_range']);
            if ($extra !== []) {
                throw EngineError::invalidInput("faces[{$n}] has unknown fields: " . implode(', ', $extra), ['field' => "faces.{$n}", 'unknown' => array_values($extra)]);
            }
            $src = $face['src'] ?? null;
            if (!is_string($src) || preg_match('#^https?://#i', $src) !== 1) {
                throw EngineError::invalidInput("faces[{$n}].src must be an http(s) URL of a font file", ['field' => "faces.{$n}.src"]);
            }
            $row = [
                'src' => $src,
                'fontWeight' => isset($face['weight']) ? (string) $face['weight'] : '400',
                'fontStyle' => isset($face['style']) ? (string) $face['style'] : 'normal',
            ];
            if (isset($face['unicode_range']) && is_string($face['unicode_range']) && $face['unicode_range'] !== '') {
                $row['unicodeRange'] = $face['unicode_range'];
            }
            $out[] = $row;
        }
        return ['slug' => $slug, 'name' => $name, 'font_family' => $family, 'faces' => $out];
    }

    /** The font file extension of a URL when the Font Library accepts it (otf, ttf, woff, woff2), else null. */
    public static function extensionOf(string $url): ?string
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($ext, ['otf', 'ttf', 'woff', 'woff2'], true) ? $ext : null;
    }

    // -----------------------------------------------------------------

    private static function requireLibrary(): void
    {
        if (!self::libraryAvailable()) {
            throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => 'The Font Library (font.install)']);
        }
    }

    /** specOf(), with `collection` + `collection_family` resolved from a registered font collection. */
    private function spec(array $op): array
    {
        if (!isset($op['collection'])) {
            return self::specOf($op);
        }
        $collection = (string) $op['collection'];
        $want = (string) ($op['collection_family'] ?? '');
        if ($want === '') {
            throw EngineError::invalidInput('collection needs collection_family (the family slug in the collection)', ['field' => 'collection_family']);
        }
        if (!class_exists('\WP_Font_Library')) {
            throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => 'Font collections']);
        }
        $coll = \WP_Font_Library::get_instance()->get_font_collection($collection);
        if (!$coll instanceof \WP_Font_Collection) {
            throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Font collection', 'id' => $collection]);
        }
        // class-wp-font-collection.php get_data(): fetched (and cached) from its JSON URL for remote collections.
        $data = $coll->get_data();
        if (function_exists('is_wp_error') && is_wp_error($data)) {
            throw new EngineError(ErrorCodes::GB_MEDIA_ERROR, ['url' => $collection, 'reason' => $data->get_error_message()]);
        }
        foreach ((array) ($data['font_families'] ?? []) as $entry) {
            $settings = is_array($entry['font_family_settings'] ?? null) ? $entry['font_family_settings'] : [];
            if (($settings['slug'] ?? null) !== $want) {
                continue;
            }
            $faces = [];
            foreach ((array) ($settings['fontFace'] ?? []) as $face) {
                $src = is_array($face['src'] ?? null) ? reset($face['src']) : ($face['src'] ?? null);
                $faces[] = array_filter([
                    'src' => $src,
                    'weight' => isset($face['fontWeight']) ? (string) $face['fontWeight'] : null,
                    'style' => isset($face['fontStyle']) ? (string) $face['fontStyle'] : null,
                    'unicode_range' => isset($face['unicodeRange']) ? (string) $face['unicodeRange'] : null,
                ], static fn ($v) => $v !== null);
            }
            return self::specOf([
                'slug' => $op['slug'] ?? $settings['slug'],
                'name' => $op['name'] ?? ($settings['name'] ?? $settings['slug']),
                'font_family' => $op['font_family'] ?? ($settings['fontFamily'] ?? null),
                'faces' => $faces,
            ]);
        }
        throw new EngineError(ErrorCodes::GB_NOT_FOUND, ['what' => 'Font family', 'id' => $collection . '/' . $want]);
    }

    private function createFamily(array $spec): int
    {
        // WP_REST_Font_Families_Controller::create_item (class-wp-rest-font-families-controller.php, 6.5).
        $request = new \WP_REST_Request('POST', '/wp/v2/font-families');
        $request->set_param('font_family_settings', (string) wp_json_encode(['name' => $spec['name'], 'slug' => $spec['slug'], 'fontFamily' => $spec['font_family']]));
        $response = rest_do_request($request);
        if ($response->is_error()) {
            throw self::restError($response, 'font family ' . $spec['slug']);
        }
        $data = $response->get_data();
        return (int) ($data['id'] ?? 0);
    }

    private function createFace(int $familyId, array $settings, string $relative): int
    {
        // WP_REST_Font_Faces_Controller::create_item with a URL src (class-wp-rest-font-faces-controller.php:325).
        $request = new \WP_REST_Request('POST', '/wp/v2/font-families/' . $familyId . '/font-faces');
        $request->set_param('font_face_settings', (string) wp_json_encode($settings));
        $response = rest_do_request($request);
        if ($response->is_error()) {
            self::deleteFile($relative);
            throw self::restError($response, 'font face of ' . $settings['fontFamily']);
        }
        $id = (int) ($response->get_data()['id'] ?? 0);
        // What create_item() records for an uploaded file, so deleting the face deletes the file.
        add_post_meta($id, '_wp_font_face_file', $relative);
        return $id;
    }

    /**
     * Download $src into the fonts directory: [url, path relative to the fonts directory].
     *
     * @return array{0:string,1:string}
     */
    private function sideload(string $src): array
    {
        $ext = self::extensionOf($src);
        if ($ext === null) {
            throw EngineError::invalidInput('a font file must be .woff2, .woff, .ttf or .otf: ' . $src, ['src' => $src]);
        }
        if (!function_exists('download_url') || !function_exists('wp_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $tmp = download_url($src, self::TIMEOUT);
        if (is_wp_error($tmp)) {
            throw new EngineError(ErrorCodes::GB_MEDIA_ERROR, ['url' => $src, 'reason' => $tmp->get_error_message()]);
        }
        $name = sanitize_file_name(basename((string) wp_parse_url($src, PHP_URL_PATH)));
        $file = ['name' => $name !== '' ? $name : 'font.' . $ext, 'tmp_name' => $tmp, 'error' => 0, 'size' => (int) @filesize($tmp)];
        // The overrides of WP_REST_Font_Faces_Controller::handle_font_file_upload (:865).
        $mimes = \WP_Font_Utils::get_allowed_font_mime_types();
        add_filter('upload_mimes', ['WP_Font_Utils', 'get_allowed_font_mime_types']);
        add_filter('upload_dir', '_wp_filter_font_directory');
        try {
            $result = wp_handle_sideload($file, ['test_form' => false, 'mimes' => $mimes]);
        } finally {
            remove_filter('upload_dir', '_wp_filter_font_directory');
            remove_filter('upload_mimes', ['WP_Font_Utils', 'get_allowed_font_mime_types']);
            if (is_file($tmp)) {
                wp_delete_file($tmp);
            }
        }
        if (!is_array($result) || isset($result['error'])) {
            throw new EngineError(ErrorCodes::GB_MEDIA_ERROR, ['url' => $src, 'reason' => (string) ($result['error'] ?? 'the font file could not be stored')]);
        }
        $base = untrailingslashit(wp_get_font_dir()['basedir']);
        $relative = ltrim(str_starts_with((string) $result['file'], $base) ? substr((string) $result['file'], strlen($base)) : basename((string) $result['file']), '/');
        // The run's undo: the file did not exist before (restore deletes it).
        self::recordFile($relative, true);
        return [(string) $result['url'], $relative];
    }

    /** @return array<string,array<string,mixed>> face slug (WP_Font_Utils::get_font_face_slug) => settings */
    private function faceSlugs(int $familyId): array
    {
        $out = [];
        foreach ($this->faceIds($familyId) as $id) {
            $settings = json_decode((string) get_post_field('post_content', $id), true);
            if (is_array($settings) && class_exists('\WP_Font_Utils')) {
                $out[\WP_Font_Utils::get_font_face_slug($settings)] = $settings;
            }
        }
        return $out;
    }

    /** @return list<int> */
    private function faceIds(int $familyId): array
    {
        return array_map('intval', get_posts([
            'post_type' => 'wp_font_face', 'post_parent' => $familyId, 'post_status' => 'any',
            'posts_per_page' => 200, 'fields' => 'ids', 'no_found_rows' => true, 'suppress_filters' => true,
        ]));
    }

    private static function restError(\WP_REST_Response $response, string $what): EngineError
    {
        $error = $response->as_error();
        $code = (string) $error->get_error_code();
        if ($response->get_status() === 403 || $code === 'rest_cannot_create') {
            return new EngineError(ErrorCodes::GB_FORBIDDEN, ['doc' => 'kit', 'capability' => 'edit_theme_options', 'rest_error' => $code]);
        }
        return EngineError::invalidInput("the Font Library refused the {$what}: " . $error->get_error_message(), ['rest_error' => $code]);
    }

    /** Record a font file in the undo ledger (no-op outside a run); $absent: the file is about to be created. */
    private static function recordFile(string $relative, bool $absent = false): void
    {
        $recorder = self::UNDO_RECORDER;
        $state = self::UNDO_STATE;
        if ($relative === '' || !class_exists($recorder) || !method_exists($recorder, 'currentRunId') || $recorder::currentRunId() === null) {
            return;
        }
        $prior = $absent ? null : $state::read('font_file', 0, $relative);
        $recorder::capture('font_file', 0, $relative, $prior, 'font file ' . $relative);
    }

    private static function deleteFile(string $relative): void
    {
        $path = untrailingslashit(wp_get_font_dir()['basedir']) . '/' . $relative;
        if ($relative !== '' && is_file($path)) {
            wp_delete_file($path);
        }
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
