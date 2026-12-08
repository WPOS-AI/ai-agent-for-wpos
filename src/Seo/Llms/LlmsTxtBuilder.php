<?php
/**
 * Pure llms.txt renderer.
 *
 * @package WPOS\Seo\Llms
 */

namespace WPOS\Seo\Llms;

defined('ABSPATH') || exit;

final class LlmsTxtBuilder
{
    /**
     * @param list<array{label:string,entries:list<array{title:string,url:string,description?:string}>}> $groups
     * @param list<string> $extraLines
     * @param array{summary?:string,intro?:string,sections?:list<array{title:string,position?:string,items:list<array{title?:string,url?:string,description?:string}>}>} $custom
     *        Owner-written parts (PG-034): a summary that replaces the tagline, free intro text after the summary, and sections
     *        placed after About ("top", default) or at the end ("bottom").
     */
    public static function render(string $siteName, string $siteDesc, string $siteUrl, string $language, array $groups, array $extraLines = [], array $custom = []): string
    {
        $lines = ['# ' . self::oneLine($siteName)];
        $summary = self::oneLine((string) ($custom['summary'] ?? ''), LlmsTxtSettings::SUMMARY_MAX);
        $desc = $summary !== '' ? $summary : self::oneLine($siteDesc);
        if ($desc !== '') {
            $lines[] = '';
            $lines[] = '> ' . $desc;
        }
        $intro = trim((string) ($custom['intro'] ?? ''));
        if ($intro !== '') {
            $lines[] = '';
            foreach (explode("\n", $intro) as $l) {
                $lines[] = $l;
            }
        }
        $lines[] = '';
        $lines[] = '## About';
        $lines[] = '';
        $lines[] = '- Website: ' . $siteUrl;
        $lines[] = '- Language: ' . $language;

        $sections = is_array($custom['sections'] ?? null) ? $custom['sections'] : [];
        self::renderSections($lines, $sections, 'top');

        foreach ($groups as $group) {
            if (empty($group['entries'])) {
                continue;
            }
            $lines[] = '';
            $lines[] = '## ' . self::oneLine($group['label']);
            $lines[] = '';
            foreach ($group['entries'] as $e) {
                $title = str_replace(['[', ']'], ['(', ')'], self::oneLine($e['title']));
                $line = '- [' . ($title !== '' ? $title : $e['url']) . '](' . $e['url'] . ')';
                $d = self::oneLine((string) ($e['description'] ?? ''));
                if ($d !== '') {
                    $line .= ': ' . $d;
                }
                $lines[] = $line;
            }
        }

        if ($extraLines) {
            $lines[] = '';
            $lines[] = '## Feeds';
            $lines[] = '';
            foreach ($extraLines as $l) {
                $lines[] = $l;
            }
        }
        self::renderSections($lines, $sections, 'bottom');
        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $lines
     * @param list<array{title:string,position?:string,items:list<array{title?:string,url?:string,description?:string}>}> $sections
     */
    private static function renderSections(array &$lines, array $sections, string $position): void
    {
        foreach ($sections as $section) {
            if (!is_array($section) || (($section['position'] ?? 'top') === 'bottom') !== ($position === 'bottom')) {
                continue;
            }
            $title = self::oneLine((string) ($section['title'] ?? ''));
            $items = [];
            foreach ((array) ($section['items'] ?? []) as $item) {
                $line = is_array($item) ? self::itemLine($item) : '';
                if ($line !== '') {
                    $items[] = $line;
                }
            }
            if ($title === '' || !$items) {
                continue;
            }
            $lines[] = '';
            $lines[] = '## ' . $title;
            $lines[] = '';
            foreach ($items as $l) {
                $lines[] = $l;
            }
        }
    }

    /** @param array{title?:string,url?:string,description?:string} $item */
    private static function itemLine(array $item): string
    {
        $title = self::oneLine((string) ($item['title'] ?? ''));
        $url = trim((string) ($item['url'] ?? ''));
        $d = self::oneLine((string) ($item['description'] ?? ''), LlmsTxtSettings::TEXT_MAX);
        if ($url !== '') {
            $label = str_replace(['[', ']'], ['(', ')'], $title);
            $line = '- [' . ($label !== '' ? $label : $url) . '](' . $url . ')';
        } elseif ($title !== '') {
            $line = '- ' . $title;
        } elseif ($d !== '') {
            return '- ' . $d;
        } else {
            return '';
        }
        return $d !== '' ? $line . ': ' . $d : $line;
    }

    public static function oneLine(string $s, int $max = 200): string
    {
        $s = trim((string) preg_replace('/\s+/u', ' ', $s));
        if (function_exists('mb_strlen') && mb_strlen($s) > $max) {
            return rtrim(mb_substr($s, 0, $max - 1)) . '…';
        }
        return $s;
    }
}
