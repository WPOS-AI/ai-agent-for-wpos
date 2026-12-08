<?php
/**
 * The guides an agent reads before it works: markdown files in ./guides.
 *
 * A guide is the unit of context. The server's instructions point at them,
 * the wpos://guide/{slug} resources serve them, the wpos_guide tool returns
 * them for clients that never read resources, and the workflow prompts embed
 * them. One source, four doors.
 *
 * @package WPOS\SiteMcp\Context
 */

namespace WPOS\SiteMcp\Context;

defined('ABSPATH') || exit;

final class GuideLibrary
{
    /** Reading order for the index; anything else found on disk follows alphabetically. */
    private const ORDER = [
        'start-here',
        'safety-and-billing',
        'elementor-engine',
        'elementor-native',
        'elementor-pages',
        'gutenberg-engine',
        'gutenberg-pages',
        'wpos-widgets',
        'abilities',
        'content-media',
        'seo',
        'site-ops',
        'diagnostics',
        'rest-routes',
    ];

    /**
     * The guide for block (non-Elementor) sites: gutenberg-engine while the Gutenberg Engine flag
     * wpos_gb_engine is on (GB-GUIDE, spec/gutenberg-engine/09 §3), else gutenberg-pages.
     *
     * @param bool|null $engine the flag; null reads it (Engine::enabled())
     */
    public static function blockGuide(?bool $engine = null): string
    {
        return ($engine ?? \WPOS\GutenbergEngine\Engine::enabled()) ? 'gutenberg-engine' : 'gutenberg-pages';
    }

    /** The guide for an editor: elementor-engine for Elementor, else blockGuide(). */
    public static function editorGuide(string $editor, ?bool $engine = null): string
    {
        return $editor === 'elementor' ? 'elementor-engine' : self::blockGuide($engine);
    }

    public static function dir(): string
    {
        return __DIR__ . '/guides';
    }

    public static function isValidSlug(string $slug): bool
    {
        return (bool) preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug);
    }

    /** @return list<string> */
    public static function slugs(): array
    {
        $found = [];
        foreach (glob(self::dir() . '/*.md') ?: [] as $file) {
            $found[] = basename($file, '.md');
        }
        $ordered = array_values(array_intersect(self::ORDER, $found));
        $rest = array_values(array_diff($found, self::ORDER));
        sort($rest);

        return array_merge($ordered, $rest);
    }

    public static function exists(string $slug): bool
    {
        return self::isValidSlug($slug) && is_file(self::dir() . "/{$slug}.md");
    }

    /** The full markdown, or null when there is no such guide. */
    public static function read(string $slug): ?string
    {
        if (!self::exists($slug)) {
            return null;
        }
        $text = file_get_contents(self::dir() . "/{$slug}.md");

        return $text === false ? null : $text;
    }

    /**
     * Title (first heading) and summary (first paragraph) of a guide.
     *
     * @return array{slug:string,title:string,summary:string,words:int}|null
     */
    public static function describe(string $slug): ?array
    {
        $text = self::read($slug);
        if ($text === null) {
            return null;
        }

        $title = $slug;
        if (preg_match('/^#\s+(.+)$/m', $text, $m)) {
            $title = trim($m[1]);
        }

        $summary = '';
        $body = preg_replace('/^#.*$/m', '', $text) ?? $text;
        foreach (preg_split('/\n\s*\n/', trim($body)) ?: [] as $para) {
            $para = trim(preg_replace('/\s+/', ' ', $para) ?? '');
            if ($para !== '' && $para[0] !== '|' && $para[0] !== '-' && $para[0] !== '`') {
                $summary = $para;
                break;
            }
        }

        return [
            'slug'    => $slug,
            'title'   => $title,
            'summary' => mb_substr($summary, 0, 240),
            'words'   => str_word_count(wp_strip_all_tags($text)),
        ];
    }

    /** @return list<array{slug:string,title:string,summary:string,words:int}> */
    public static function index(): array
    {
        $out = [];
        foreach (self::slugs() as $slug) {
            $row = self::describe($slug);
            if ($row !== null) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /** Resolve a loose topic ("elementor", "seo pass", "widgets") to a slug, or null. */
    public static function resolve(string $topic, ?bool $gbEngine = null): ?string
    {
        $topic = strtolower(trim($topic));
        if ($topic === '') {
            return null;
        }
        if (self::exists($topic)) {
            return $topic;
        }
        $aliases = [
            'start'       => 'start-here',
            'intro'       => 'start-here',
            'overview'    => 'start-here',
            'safety'      => 'safety-and-billing',
            'billing'     => 'safety-and-billing',
            'credits'     => 'safety-and-billing',
            'scopes'      => 'safety-and-billing',
            'gb_'         => 'gutenberg-engine',
            'gutenberg engine' => 'gutenberg-engine',
            'block engine' => 'gutenberg-engine',
            'el_'         => 'elementor-engine',
            'engine'      => 'elementor-engine',
            'elementor'   => 'elementor-pages',
            'pages'       => 'elementor-pages',
            'gutenberg'   => self::blockGuide($gbEngine),
            'blocks'      => self::blockGuide($gbEngine),
            'widget'      => 'wpos-widgets',
            'widgets'     => 'wpos-widgets',
            'content'     => 'content-media',
            'media'       => 'content-media',
            'posts'       => 'content-media',
            'ops'         => 'site-ops',
            'users'       => 'site-ops',
            'options'     => 'site-ops',
            'snippets'    => 'site-ops',
            'php'         => 'site-ops',
            'plugins'     => 'site-ops',
            'debug'       => 'diagnostics',
            'diagnose'    => 'diagnostics',
            'errors'      => 'diagnostics',
            'rest'        => 'rest-routes',
            'routes'      => 'rest-routes',
            'woocommerce' => 'rest-routes',
            'menus'       => 'content-media',
        ];
        foreach ($aliases as $needle => $slug) {
            if (str_contains($topic, $needle) && self::exists($slug)) {
                return $slug;
            }
        }

        return null;
    }
}
