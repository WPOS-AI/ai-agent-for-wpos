<?php
/**
 * Owner-editable llms.txt settings (PG-034): normalisation of the summary, the
 * free intro text, the custom sections and the page lists. Pure (no WordPress
 * calls beyond an optional sanitize_text_field), so the same rules run when the
 * settings are saved and again when they are rendered.
 *
 * Setting keys (all in `wpos_seo_settings`, all empty by default so the
 * generated file is unchanged until the owner fills them in):
 *  - llms_summary         one-line "> " summary; empty = the site tagline
 *  - llms_intro           free text after the summary (no headings)
 *  - llms_sections        list of {title, position: top|bottom, items: [{title, url, description}]}
 *  - llms_important_pages page ids or paths listed first under "Important pages"
 *  - llms_include_pages   page ids or paths always listed (a path rule does not drop them)
 *  - llms_exclude_pages   page ids or paths never listed
 *
 * @package WPOS\Seo\Llms
 */

namespace WPOS\Seo\Llms;

defined('ABSPATH') || exit;

final class LlmsTxtSettings
{
    public const SUMMARY_MAX = 500;
    public const INTRO_MAX = 4000;
    public const MAX_SECTIONS = 20;
    public const MAX_ITEMS = 50;
    public const MAX_REFS = 50;
    public const TITLE_MAX = 120;
    public const TEXT_MAX = 300;
    public const URL_MAX = 2000;

    /** Setting keys this class owns, in the order they are documented. */
    public const KEYS = ['llms_summary', 'llms_intro', 'llms_sections', 'llms_important_pages', 'llms_include_pages', 'llms_exclude_pages'];

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'llms_summary' => '',
            'llms_intro' => '',
            'llms_sections' => [],
            'llms_important_pages' => [],
            'llms_include_pages' => [],
            'llms_exclude_pages' => [],
        ];
    }

    /**
     * Normalises one llms_* setting value. Returns null for a value of the wrong
     * shape, so the caller keeps the stored value instead of wiping it.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function normalise(string $key, $value)
    {
        switch ($key) {
            case 'llms_summary':
                return is_scalar($value) ? self::summary((string) $value) : null;
            case 'llms_intro':
                return is_scalar($value) ? self::intro((string) $value) : null;
            case 'llms_sections':
                return is_array($value) ? self::sections($value) : null;
            case 'llms_important_pages':
            case 'llms_include_pages':
            case 'llms_exclude_pages':
                return is_array($value) ? self::pageRefs($value) : null;
        }
        return null;
    }

    public static function summary(string $value): string
    {
        return self::text($value, self::SUMMARY_MAX);
    }

    /**
     * Free text kept line by line. A line that would start a heading is escaped,
     * because llms.txt reserves headings for the title and the sections.
     */
    public static function intro(string $value): string
    {
        $value = str_replace(["\r\n", "\r"], "\n", wp_strip_all_tags($value));
        $value = (string) preg_replace('/[^\P{C}\n]/u', '', $value);
        $lines = [];
        foreach (explode("\n", $value) as $line) {
            $line = rtrim((string) preg_replace('/[ \t]+/', ' ', $line));
            if (preg_match('/^\s*#/', $line)) {
                $line = '\\' . ltrim($line);
            }
            $lines[] = $line;
        }
        $out = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
        if (function_exists('mb_strlen') && mb_strlen($out) > self::INTRO_MAX) {
            $out = rtrim(mb_substr($out, 0, self::INTRO_MAX));
        }
        return $out;
    }

    /**
     * Accepts sections as {title, position?, items|lines: [...]}; an item is a
     * plain string (a note) or {title|label, url|href, description|note}.
     * Sections without a title or without any usable item are dropped.
     *
     * @param array<mixed> $value
     * @return list<array{title:string,position:string,items:list<array{title:string,url:string,description:string}>}>
     */
    public static function sections(array $value): array
    {
        $out = [];
        foreach (array_values($value) as $section) {
            if (count($out) >= self::MAX_SECTIONS) {
                break;
            }
            if (!is_array($section)) {
                continue;
            }
            $title = self::text(self::str($section, ['title', 'name', 'heading']), self::TITLE_MAX);
            $raw = $section['items'] ?? ($section['lines'] ?? ($section['links'] ?? []));
            if ($title === '' || !is_array($raw)) {
                continue;
            }
            $items = [];
            foreach (array_values($raw) as $item) {
                if (count($items) >= self::MAX_ITEMS) {
                    break;
                }
                $item = self::item($item);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
            if (!$items) {
                continue;
            }
            $position = strtolower(self::str($section, ['position'])) === 'bottom' ? 'bottom' : 'top';
            $out[] = ['title' => $title, 'position' => $position, 'items' => $items];
        }
        return $out;
    }

    /**
     * Page ids or site paths, in order, without duplicates.
     *
     * @param array<mixed> $value
     * @return list<int|string>
     */
    public static function pageRefs(array $value): array
    {
        $refs = [];
        foreach (array_slice(array_values($value), 0, self::MAX_REFS) as $ref) {
            if (is_int($ref) || (is_string($ref) && ctype_digit($ref))) {
                if ((int) $ref > 0) {
                    $refs[] = (int) $ref;
                }
            } elseif (is_string($ref) && trim($ref) !== '') {
                $clean = function_exists('sanitize_text_field') ? sanitize_text_field($ref) : self::text($ref, 300);
                $refs[] = '/' . trim($clean, '/');
            }
        }
        return array_values(array_unique($refs, SORT_REGULAR));
    }

    /**
     * An absolute http(s) URL or a site path ("/docs/"). Spaces and parentheses
     * are percent-encoded so the Markdown link cannot be broken. '' = rejected.
     */
    public static function url(string $value): string
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > self::URL_MAX || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            return '';
        }
        $value = str_replace([' ', '(', ')', '<', '>'], ['%20', '%28', '%29', '%3C', '%3E'], $value);
        if ($value[0] === '/') {
            return (strlen($value) > 1 && $value[1] === '/') || strpos($value, '\\') !== false ? '' : $value;
        }
        if (!preg_match('~^https?://[^/\s?#]+~i', $value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return '';
        }
        return $value;
    }

    /** @param mixed $item  @return array{title:string,url:string,description:string}|null */
    private static function item($item): ?array
    {
        if (is_string($item)) {
            $text = self::text($item, self::TEXT_MAX);
            return $text === '' ? null : ['title' => '', 'url' => '', 'description' => $text];
        }
        if (!is_array($item)) {
            return null;
        }
        $title = self::text(self::str($item, ['title', 'label', 'name']), self::TITLE_MAX);
        $url = self::url(self::str($item, ['url', 'href', 'link']));
        $description = self::text(self::str($item, ['description', 'note', 'text']), self::TEXT_MAX);
        if ($title === '' && $url === '' && $description === '') {
            return null;
        }
        return ['title' => $title, 'url' => $url, 'description' => $description];
    }

    /** @param array<mixed> $a  @param list<string> $keys */
    private static function str(array $a, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($a[$k]) && is_scalar($a[$k])) {
                return (string) $a[$k];
            }
        }
        return '';
    }

    /** One line: tags and control characters removed, whitespace collapsed, capped. */
    private static function text(string $value, int $max): string
    {
        $value = wp_strip_all_tags($value);
        $value = (string) preg_replace('/\p{C}+/u', ' ', $value);
        return LlmsTxtBuilder::oneLine($value, $max);
    }
}
