<?php
/**
 * Keeps an inline <script> or <style> byte-for-byte intact through WordPress's
 * text filters.
 *
 * The bug this exists for: a widget's JavaScript such as `if (i < n && ok) {}`
 * reaches the browser as `if (i < n &#038;&#038; ok) {}` and stops parsing.
 *
 * wptexturize() is not at fault for what it does to *text*: it never touches
 * the inside of <script> or <style>. But it first splits the page into "tags"
 * and "text" with a regex in which a tag is a `<` followed by everything up to
 * the next `>` (or to the end of the input), and for every tag it replaces each
 * bare `&` with `&#038;`, wherever the tag is. A `<` in JavaScript (a less-than,
 * a shift, a template string with markup) therefore opens a "tag" that runs to
 * the next `>` (an arrow function, a comparison, the `</script>` itself) and
 * every `&` in between, `&&` included, is rewritten. Verified on WordPress 7.1
 * (formatting.php, wptexturize()). Nothing here can be fixed by a filter that
 * runs later or earlier:
 *
 *  - the_content (classic themes, Gutenberg): wptexturize at priority 10;
 *  - block themes: get_the_block_template_html() and the post-content block run
 *    wptexturize over the whole page after every block has rendered, and no
 *    hook follows it, so a placeholder that is restored afterwards has no seam;
 *  - Elementor removes the_content's copy, but not the template one.
 *
 * What the splitter does leave alone is an HTML comment: a piece that starts
 * with `<!--` runs to `-->` and is skipped whole. `/*<!--*&#47;` at the start of
 * the code and `/*-->*&#47;` at its end are block comments to JavaScript (and to
 * CSS), so wrapping the code in them changes nothing the browser runs, while
 * the splitter sees one comment from the first to the last character and
 * returns it untouched. The HTML parser is satisfied too: `<!--` puts the script
 * data tokenizer in its escaped state, `-->` takes it out again before the
 * closing `</script>`.
 *
 * Limits: a literal `-->` inside the code (`while (i --> 0)`) ends the comment
 * early, and what follows is exposed again; code that has it is wrapped anyway
 * (the part before it is protected) and nothing else can be done without a
 * JavaScript parser. Data blocks (`application/json`, `application/ld+json`,
 * `text/template`) are never wrapped: a comment would corrupt them.
 */

declare(strict_types=1);

namespace WPOS\Template;

defined('ABSPATH') || exit;

final class InlineCodeShield
{
    public const OPEN = '/*<!--*/';
    public const CLOSE = '/*-->*/';

    /** Script types a browser runs as JavaScript. */
    private const JS_TYPES = [
        '', 'module', 'text/javascript', 'application/javascript', 'application/x-javascript',
        'text/ecmascript', 'application/ecmascript', 'text/jscript', 'text/babel',
    ];

    /**
     * Whether wptexturize() would rewrite an ampersand in $code: some `<` is
     * followed, before the next `>`, by a `&`. (Closing `</script>` counts as
     * that `>` when the code has a `<` but no `>` after it, which is covered by
     * the same pattern: the `[^>]*` runs on.)
     */
    public static function needsShield(string $code): bool
    {
        return strpos($code, '&') !== false && preg_match('/<[^>]*&/', $code) === 1;
    }

    /** $code wrapped in the comment pair, unless it has no exposed ampersand or is wrapped already. */
    public static function wrapCode(string $code): string
    {
        if (!self::needsShield($code)) {
            return $code;
        }
        $trimmed = ltrim($code);
        if (strncmp($trimmed, self::OPEN, strlen(self::OPEN)) === 0) {
            return $code;
        }

        return self::OPEN . "\n" . $code . "\n" . self::CLOSE;
    }

    /** Every JavaScript <script> and every <style> in $html, wrapped where needed. */
    public static function shieldMarkup(string $html): string
    {
        if ($html === '' || strpos($html, '&') === false || strpos($html, '<') === false) {
            return $html;
        }
        if (stripos($html, '<script') === false && stripos($html, '<style') === false) {
            return $html;
        }

        $out = preg_replace_callback(
            '#(<(script|style)(?=[\s>/])([^>]*)>)(.*?)(</\2\s*>)#is',
            static function (array $m): string {
                if (strtolower($m[2]) === 'script' && !self::isJavaScript($m[3])) {
                    return $m[0];
                }
                $wrapped = self::wrapCode($m[4]);

                return $wrapped === $m[4] ? $m[0] : $m[1] . $wrapped . $m[5];
            },
            $html
        );

        // A failed match (backtrack limit on a huge page) must never blank the output.
        return is_string($out) ? $out : $html;
    }

    /** Whether the attributes of a <script> tag say it holds JavaScript (no type, or a JavaScript one). */
    private static function isJavaScript(string $attributes): bool
    {
        if (preg_match('/(?<![\w-])type\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $attributes, $t) !== 1) {
            return true;
        }
        $type = strtolower(trim($t[1] !== '' ? $t[1] : ($t[2] ?? '') . ($t[3] ?? '')));

        return in_array($type, self::JS_TYPES, true);
    }
}
