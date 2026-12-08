<?php
/**
 * The one place an SVG the plugin is about to store gets cleaned (PG-046).
 *
 * Every plugin path that writes an SVG into the uploads directory — the
 * `/media/upload` URL sideload, `/media/upload-base64` (chat attachments,
 * Streamline icon downloads, site-MCP `wp_upload_media`) — runs through
 * WpEndpoints::withExtendedMediaMimes(), which hooks filterSideload() as a
 * `wp_handle_sideload_prefilter`. The temp file is rewritten with the
 * sanitised SVG before WordPress moves it into uploads.
 *
 * Policy:
 *   - an SVG that cannot be sanitised (malformed, entities, not <svg>) is
 *     refused for everyone;
 *   - an SVG in which the sanitiser found something dangerous is refused for a
 *     user without `unfiltered_html` (an Author, an Editor on multisite, an
 *     agent acting for such a user or for no user at all), and stored cleaned
 *     for a user who could already publish raw script anyway;
 *   - a clean SVG is stored as the sanitiser re-serialised it.
 *
 * Site Transfer media batches (Transfer\Archive::unpackInto) and the
 * `wp wpos-svg scan` command use cleanImported(): always the cleaned copy,
 * never the original, since no user picked those bytes.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

final class SvgUploadGuard
{
    /**
     * Pure policy: what to do with a sanitiser result.
     *
     * @param array{ok:bool, svg:?string, threats:list<string>, error:?string} $result
     * @return array{store:bool, svg:?string, error:?string}
     */
    public static function decide(array $result, bool $canUnfilteredHtml): array
    {
        if (!$result['ok'] || $result['svg'] === null) {
            return ['store' => false, 'svg' => null, 'error' => 'SVG rejected: ' . ($result['error'] ?? 'it could not be sanitised.')];
        }
        if ($result['threats'] !== [] && !$canUnfilteredHtml) {
            return [
                'store' => false,
                'svg'   => null,
                'error' => 'SVG rejected: it contains active or external content (' . implode('; ', array_slice($result['threats'], 0, 5)) . ').',
            ];
        }
        return ['store' => true, 'svg' => $result['svg'], 'error' => null];
    }

    /**
     * Clean an SVG that an administrator-initiated copy is bringing in from
     * another site (Transfer media batches, the rescan command). Nobody here
     * chose the bytes, so threats are never kept: the cleaned copy is returned,
     * and null when the document cannot be sanitised at all.
     *
     * @return array{svg:?string, threats:list<string>, error:?string}
     */
    public static function cleanImported(string $raw): array
    {
        $result   = SvgSanitizer::sanitize($raw);
        $decision = self::decide($result, true);
        return ['svg' => $decision['svg'], 'threats' => $result['threats'], 'error' => $decision['error']];
    }

    /**
     * Sanitise the SVG file at $path in place. Returns null when the file may be
     * stored (it now holds the cleaned SVG) or the refusal message.
     */
    public static function sanitizeFile(string $path): ?string
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return 'SVG rejected: the uploaded file could not be read.';
        }
        $decision = self::decide(
            SvgSanitizer::sanitize($raw),
            function_exists('current_user_can') && current_user_can('unfiltered_html')
        );
        if (!$decision['store']) {
            return $decision['error'];
        }
        if (@file_put_contents($path, $decision['svg']) === false) {
            return 'SVG rejected: the cleaned file could not be written.';
        }
        return null;
    }

    /**
     * `wp_handle_sideload_prefilter` callback: sanitise an SVG in place, or set
     * the file's error so WordPress refuses it before anything is moved.
     *
     * @param array<string,mixed> $file
     * @return array<string,mixed>
     */
    public static function filterSideload(array $file): array
    {
        $name = (string) ($file['name'] ?? '');
        $tmp  = (string) ($file['tmp_name'] ?? '');
        if ($tmp === '' || !SvgSanitizer::isSvgFilename($name) || !empty($file['error'])) {
            return $file;
        }
        $error = self::sanitizeFile($tmp);
        if ($error !== null) {
            $file['error'] = $error;
        } elseif (isset($file['size'])) {
            clearstatcache(true, $tmp);
            $file['size'] = (int) @filesize($tmp);
        }
        return $file;
    }
}
