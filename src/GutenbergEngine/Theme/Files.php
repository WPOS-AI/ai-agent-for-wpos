<?php
/**
 * The only code that writes theme files (gb_theme, spec/gutenberg-engine 01 §9.5): inside a theme folder under
 * the themes root, only style.css, theme.json and .html templates and parts, never through a symbolic link,
 * never over 1 MiB, every write recorded in the undo ledger first (kind theme_file: the prior bytes, or "did not
 * exist", so a restore puts the file back or removes it and the folders the run created).
 *
 * Path rules: the folder is a slug (^[a-z0-9][a-z0-9-]{0,62}$); the relative path matches
 * UndoState::THEME_FILE_KEY; the themes root, the folder and every sub-folder are resolved with realpath() and
 * must be what they claim (a folder that is a link, or resolves elsewhere, is refused); the file itself must not
 * be a link. Folders are created 0755 with wp_mkdir_p.
 *
 * Owner: GB-THEME. Spec: 01 §9.5.
 *
 * @package WPOS\GutenbergEngine\Theme
 */

namespace WPOS\GutenbergEngine\Theme;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\EngineError;
use WPOS\Undo\UndoRecorder;
use WPOS\Undo\UndoState;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Files
{
    /** The largest file gb_theme writes. */
    public const MAX_BYTES = 1048576;

    /** The style.css header that marks a theme WPOS created (registered with extra_theme_headers). */
    public const OWNER_HEADER = 'WPOS Child Theme';

    /** A theme folder name gb_theme creates. */
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]{0,62}$/';

    /** A template or part slug written as a file (others stay in the database). */
    public const FILE_SLUG_PATTERN = '/^[a-z0-9][a-z0-9_-]{0,180}$/';

    private string $root;

    public function __construct(?string $root = null)
    {
        $real = realpath($root ?? (string) get_theme_root());
        if ($real === false || !is_dir($real)) {
            throw new EngineError(ErrorCodes::GB_THEME_FS_UNAVAILABLE, ['reason' => 'the themes folder does not exist']);
        }
        $this->root = $real;
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * What is at wp-content/themes/<slug>.
     *
     * @return array{exists:bool,link:bool,wpos:bool,template:string,name:string}
     */
    public function folder(string $slug): array
    {
        $dir = $this->root . '/' . $slug;
        $out = ['exists' => file_exists($dir) || is_link($dir), 'link' => is_link($dir), 'wpos' => false, 'template' => '', 'name' => ''];
        if ($out['exists'] && !$out['link'] && is_dir($dir) && realpath($dir) === $dir) {
            $style = $dir . '/style.css';
            if (is_file($style) && !is_link($style)) {
                $h = self::headers($style);
                $out['wpos'] = $h['wpos'] !== '';
                $out['template'] = $h['template'];
                $out['name'] = $h['name'];
            }
        }
        return $out;
    }

    /** @return array{wpos:string,template:string,name:string} the style.css headers gb_theme reads */
    public static function headers(string $styleCss): array
    {
        $h = get_file_data($styleCss, ['wpos' => self::OWNER_HEADER, 'template' => 'Template', 'name' => 'Theme Name']);
        return ['wpos' => trim((string) $h['wpos']), 'template' => trim((string) $h['template']), 'name' => trim((string) $h['name'])];
    }

    /** The current bytes of <slug>/<rel>, or null when there is no file. */
    public function current(string $slug, string $rel): ?string
    {
        $path = $this->path($slug, $rel);
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    /** created | updated | unchanged, without writing. */
    public function plan(string $slug, string $rel, string $content): string
    {
        $this->path($slug, $rel);
        $this->checkSize($rel, $content);
        $now = $this->current($slug, $rel);
        return $now === null ? 'created' : ($now === $content ? 'unchanged' : 'updated');
    }

    /**
     * Write <slug>/<rel> (recorded in the undo ledger first). Returns created | updated | unchanged.
     *
     * @throws EngineError gb_invalid_input (a path gb_theme never writes), gb_too_large, gb_theme_fs_unavailable
     */
    public function write(string $slug, string $rel, string $content): string
    {
        $action = $this->plan($slug, $rel, $content);
        if ($action === 'unchanged') {
            return $action;
        }
        $path = $this->path($slug, $rel);
        $key = $slug . '/' . $rel;
        if (class_exists(UndoRecorder::class) && UndoRecorder::currentRunId() !== null) {
            UndoRecorder::capture(UndoState::THEME_FILE, 0, $key, UndoState::read(UndoState::THEME_FILE, 0, $key), 'theme file ' . $key);
        }
        $dir = dirname($path);
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            throw new EngineError(ErrorCodes::GB_THEME_FS_UNAVAILABLE, ['reason' => 'cannot create ' . self::relative($dir)]);
        }
        $this->path($slug, $rel);                               // the folders now exist: check them again
        if (file_put_contents($path, $content, LOCK_EX) !== strlen($content)) {
            throw new EngineError(ErrorCodes::GB_THEME_FS_UNAVAILABLE, ['reason' => 'cannot write ' . $key]);
        }
        return $action;
    }

    /**
     * The absolute path of <slug>/<rel> after every path rule (class doc).
     *
     * @throws EngineError gb_invalid_input
     */
    public function path(string $slug, string $rel): string
    {
        $key = $slug . '/' . $rel;
        if (preg_match(self::SLUG_PATTERN, $slug) !== 1 || preg_match(UndoState::THEME_FILE_KEY, $key) !== 1 || str_contains($key, '..') || str_contains($key, "\0")) {
            throw EngineError::invalidInput("gb_theme never writes \"{$key}\"", ['path' => $key, 'refused' => 'path']);
        }
        $dir = $this->root . '/' . $slug;
        foreach (array_merge([$dir], str_contains($rel, '/') ? [$dir . '/' . dirname($rel)] : []) as $d) {
            if (is_link($d) || (file_exists($d) && (!is_dir($d) || realpath($d) !== $d))) {
                throw EngineError::invalidInput('theme folder ' . self::relative($d) . ' is a link or not a folder', ['path' => $key, 'refused' => 'link']);
            }
        }
        $path = $dir . '/' . $rel;
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw EngineError::invalidInput('theme file ' . $key . ' is a link or not a file', ['path' => $key, 'refused' => 'link']);
        }
        return $path;
    }

    private function checkSize(string $rel, string $content): void
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new EngineError(ErrorCodes::GB_TOO_LARGE, ['what' => $rel, 'bytes' => strlen($content), 'limit' => self::MAX_BYTES]);
        }
    }

    /** A path for messages: relative to wp-content. */
    public static function relative(string $path): string
    {
        $content = defined('WP_CONTENT_DIR') ? (string) realpath(WP_CONTENT_DIR) : '';
        return $content !== '' && str_starts_with($path, $content . '/') ? substr($path, strlen($content) + 1) : basename($path);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
