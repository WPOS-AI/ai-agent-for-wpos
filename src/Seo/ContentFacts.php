<?php
/**
 * Pure content analysis over RENDERED HTML.
 *
 * WPOS widget blocks (Gutenberg `<!-- wp:wpos/x {...} /-->`, or the pre-rename block name) and Elementor
 * widgets keep their content in attributes / settings, so post_content text is empty
 * to anything that just strips tags. Everything here works on the HTML the post
 * actually renders to (produced by {@see RenderedContent}), and has no WordPress
 * dependency so it is unit-testable.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

final class ContentFacts
{
    public const MAX_LINKS = 500;
    public const MAX_FAQ_ITEMS = 50;

    /**
     * Drop things that are not reader-visible content.
     */
    public static function clean(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|noscript|template|svg|head)\b[^>]*>.*?</\1\s*>#is', ' ', $html);
        $html = (string) preg_replace('#<!--.*?-->#s', ' ', $html);
        // Widget error boxes are not content.
        $html = (string) preg_replace('#<div[^>]*class="[^"]*wpc-block-error[^"]*"[^>]*>.*?</div>#is', ' ', $html);

        return $html;
    }

    /**
     * Page-builder shortcode prefixes whose tags are layout, not content: Divi
     * (et_pb_), WPBakery (vc_) and Avada (fusion_). Their tags are removed even when
     * the builder is not active (shortcode unregistered, e.g. a deactivated or
     * migrated builder), so strip_shortcodes() alone would leave them in place.
     */
    private const BUILDER_SHORTCODE_PREFIXES = ['et_pb_', 'vc_', 'fusion_'];

    /**
     * Builder shortcodes whose body is encoded / code, never reader-visible text
     * (WPBakery base64-encodes raw HTML / JS): their content is dropped too.
     */
    private const BUILDER_SHORTCODE_OPAQUE = ['vc_raw_html', 'vc_raw_js'];

    /**
     * Remove the tags of known page-builder shortcodes, keeping the text between
     * them: `[et_pb_text admin_label="x"]Hello[/et_pb_text]` -> ` Hello `. Only
     * tags whose name starts with a builder prefix match, so ordinary bracketed
     * prose ("[1]", "[sic]", "[citation needed]") is untouched. Each tag becomes a
     * space so adjacent modules do not run their words together.
     */
    public static function stripBuilderShortcodes(string $content): string
    {
        if (!str_contains($content, '[')) {
            return $content;
        }
        $opaque = implode('|', array_map(static fn(string $n) => preg_quote($n, '#'), self::BUILDER_SHORTCODE_OPAQUE));
        $content = (string) preg_replace('#\[(' . $opaque . ')(?=[\s/\]])[^\]]*\].*?\[/\1\s*\]#is', ' ', $content);

        $prefixes = implode('|', array_map(static fn(string $p) => preg_quote($p, '#'), self::BUILDER_SHORTCODE_PREFIXES));
        // `[name ...]`, `[name/]`, `[/name]`: the name is followed by whitespace, `/` or `]`.
        $out = preg_replace('#\[/?(?:' . $prefixes . ')[a-z0-9_-]*(?:[\s/][^\]]*)?\]#i', ' ', $content);

        return $out === null ? $content : $out;
    }

    /**
     * Plain text of raw post_content (or any stored content) for descriptions,
     * excerpts and llms.txt: builder shortcode tags removed (their text kept), then
     * any other registered shortcode, then HTML / block comments, entities decoded
     * and whitespace collapsed. Builder tags go FIRST: strip_shortcodes() drops an
     * enclosing shortcode together with its content, which on a site where the
     * builder is active would erase the whole page.
     */
    public static function plainText(string $content): string
    {
        $content = self::stripBuilderShortcodes($content);
        if (function_exists('strip_shortcodes')) {
            $content = (string) strip_shortcodes($content);
        }

        return self::text($content);
    }

    /**
     * Visible text of an HTML fragment, entities decoded once. Leftover page-builder
     * shortcode tags (a builder page that rendered without its builder) are not text.
     */
    public static function text(string $html): string
    {
        $html = self::stripBuilderShortcodes($html);
        $html = self::clean($html);
        $html = (string) preg_replace('#</?(p|div|li|ul|ol|h[1-6]|br|hr|tr|td|th|section|article|aside|header|footer|summary|details|blockquote|figure|figcaption|dt|dd|table)\b[^>]*>#i', ' ', $html);
        $text = wp_strip_all_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Unicode-aware word count (str_word_count only counts ASCII letters).
     */
    public static function wordCount(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]+(?:[\'\x{2019}-][\p{L}\p{N}]+)*/u', $text);
    }

    /**
     * Decode entities for JSON-LD: `A &amp; B` (and the double-encoded `A &amp;amp; B`)
     * come out as `A & B`; tags are removed.
     */
    public static function decode(string $value): string
    {
        $value = wp_strip_all_tags($value);
        for ($i = 0; $i < 3 && str_contains($value, '&'); $i++) {
            $next = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($next === $value) {
                break;
            }
            $value = $next;
        }

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    public static function headingCount(string $html): int
    {
        return (int) preg_match_all('/<h[1-6]\b[^>]*>/i', self::clean($html));
    }

    /**
     * @return array{total:int, missing_alt:int}
     */
    public static function imageStats(string $html): array
    {
        $html = self::clean($html);
        preg_match_all('/<img\b[^>]*>/i', $html, $m);
        $missing = 0;
        foreach ($m[0] as $img) {
            if (!preg_match('/\balt\s*=\s*(["\'])\s*[^"\'\s][^"\']*\1/i', $img)) {
                $missing++;
            }
        }

        return ['total' => count($m[0]), 'missing_alt' => $missing];
    }

    /**
     * Anchor links in the rendered HTML, classified internal/external. Relative hrefs
     * resolve against the page's own URL ($pageUrl, defaulting to the home URL).
     *
     * @return list<array{target_url:string, anchor_text:string, link_type:string}>
     */
    public static function links(string $html, string $homeUrl, ?string $pageUrl = null): array
    {
        $html = self::clean($html);
        if (stripos($html, '<a') === false) {
            return [];
        }
        $home = wp_parse_url($homeUrl);
        $homeHost = strtolower((string) ($home['host'] ?? ''));
        $homeHost = preg_replace('/^www\./', '', $homeHost);
        $scheme = (string) ($home['scheme'] ?? 'https');
        $base = $scheme . '://' . ($home['host'] ?? '') . (isset($home['port']) ? ':' . $home['port'] : '');

        $pageUrl = ($pageUrl !== null && $pageUrl !== '') ? $pageUrl : $homeUrl;
        $out = [];
        $seen = [];
        preg_match_all('#<a\b([^>]*)>(.*?)</a\s*>#is', $html, $m, PREG_SET_ORDER);
        foreach ($m as $a) {
            if (!preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $a[1], $h)) {
                continue;
            }
            $href = html_entity_decode(trim($h[1] !== '' ? $h[1] : (($h[2] ?? '') !== '' ? $h[2] : ($h[3] ?? ''))), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($href === '' || $href[0] === '#' || preg_match('#^(mailto|tel|javascript|sms|data):#i', $href)) {
                continue;
            }
            if (str_starts_with($href, '//')) {
                $href = $scheme . ':' . $href;
            } elseif ($href[0] === '/') {
                $href = $base . $href;
            } elseif (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $href)) {
                $href = self::resolveRelative($href, $pageUrl);
            }
            $host = strtolower((string) wp_parse_url($href, PHP_URL_HOST));
            if ($host === '') {
                continue;
            }
            $type = preg_replace('/^www\./', '', $host) === $homeHost ? 'internal' : 'external';
            $anchor = mb_substr(self::text($a[2]), 0, 255);
            $key = $href . "\0" . $anchor;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [
                'target_url' => mb_substr($href, 0, 2000),
                'anchor_text' => $anchor,
                'link_type' => $type,
            ];
            if (count($out) >= self::MAX_LINKS) {
                break;
            }
        }

        return $out;
    }

    /**
     * RFC 3986 reference resolution of a relative href against the page URL
     * (`../x` climbs a segment; it is not the same as `x`).
     */
    public static function resolveRelative(string $href, string $pageUrl): string
    {
        $b = wp_parse_url($pageUrl) ?: [];
        $origin = ($b['scheme'] ?? 'https') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
        $basePath = (string) ($b['path'] ?? '/');
        if ($basePath === '' || $basePath[0] !== '/') {
            $basePath = '/' . $basePath;
        }
        if ($href[0] === '?') {
            return $origin . $basePath . $href;
        }
        $tail = '';
        if (preg_match('/^([^?#]*)([?#].*)$/s', $href, $m)) {
            $href = $m[1];
            $tail = $m[2];
        }
        $merged = substr($basePath, 0, (int) strrpos($basePath, '/') + 1) . $href;
        $out = [];
        $segments = explode('/', $merged);
        $last = count($segments) - 1;
        foreach ($segments as $i => $seg) {
            if ($seg === '..') {
                array_pop($out);
                if ($i === $last) {
                    $out[] = '';
                }
            } elseif ($seg === '.') {
                if ($i === $last) {
                    $out[] = '';
                }
            } else {
                $out[] = $seg;
            }
        }
        $path = implode('/', $out);
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }

        return $origin . $path . $tail;
    }

    /** Class tokens that mark an element as a WPOS FAQ widget (explicit opt-in). */
    private const FAQ_CONTAINER_TOKENS = ['wpos-faq', 'ewb-faq'];

    /**
     * Whole class token naming an FAQ container, as agent-built widgets write it:
     * `faq`, `faqs`, `faq-list`, `faq-item`, `wpc-faq-section`, `faq__item`, ...
     * Never a question/answer/toggle part (`faq-question`), never a substring
     * (`faqbot`, `my-faqish`).
     */
    private const FAQ_CONTAINER_PATTERN = '(?:[\w]+[-_])*faqs?(?:[-_]+(?:list|items?|section|wrap(?:per)?|container|accordion|block|widget|group|entries|entry))?';

    /** A question / answer class token that itself says FAQ: `faq-question`, `wpc-faq__answer`. */
    private const FAQ_QUESTION_PATTERN = '(?:[\w]+[-_])*faqs?[-_]+(?:[\w]+[-_])*question';

    /**
     * Drop post_class() `{taxonomy}-{term}` tokens (`category-faq`, `tag-faqs`,
     * `product_cat-faq`, `portfolio_category-faqs` on query-loop cards): they name a
     * term, not an FAQ widget. Removed: `category-*` / `tag-*`, any token prefixed by
     * a registered taxonomy name, and, on an element that carries post_class()'s own
     * signature (`post-<id>` plus `type-<post type>`), every `<prefix>-faq*` token.
     */
    private static function withoutTaxonomyTokens(string $class): string
    {
        $prefixes = ['category', 'tag'];
        if (function_exists('get_taxonomies')) {
            foreach ((array) get_taxonomies() as $tax) {
                // A taxonomy literally named `faq(s)` would swallow `faq-list`.
                if (is_string($tax) && $tax !== '' && !preg_match('/^faqs?$/i', $tax)) {
                    $prefixes[] = strtolower($tax);
                }
            }
        }
        $isPostClass = (bool) preg_match('/(?:^|\s)post-\d+(?=\s|$)/', $class)
            && (bool) preg_match('/(?:^|\s)type-\S+/', $class);
        $keep = [];
        foreach (preg_split('/\s+/', trim($class)) ?: [] as $token) {
            $lower = strtolower($token);
            $dash = strpos($lower, '-');
            if ($dash !== false && $dash > 0) {
                if (in_array(substr($lower, 0, $dash), $prefixes, true)) {
                    continue;
                }
                foreach ($prefixes as $prefix) {
                    if (str_starts_with($lower, $prefix . '-')) {
                        continue 2; // taxonomy names may contain '-'
                    }
                }
                if ($isPostClass && preg_match('/^[a-z0-9_-]+?-faqs?(?:-|$)/', $lower)) {
                    continue;
                }
            }
            $keep[] = $token;
        }

        return implode(' ', $keep);
    }

    private static function hasClassToken(string $class, string $pattern): bool
    {
        return (bool) preg_match('/(?:^|\s)' . $pattern . '(?=\s|$)/i', $class);
    }

    /**
     * Q&A pairs found in rendered HTML, OPT-IN only (Google: FAQPage is for pages
     * whose content really is questions with answers, never inferred from a
     * generic accordion or a "Specs" / "Read more" details block).
     *
     * Always (explicit signals): schema.org Question/Answer microdata, anything
     * inside a WPOS FAQ widget (class `wpos-faq` / `ewb-faq`), and markup that names
     * itself FAQ (PG-028, agent-built widgets): a `data-faq*` attribute, an FAQ
     * container class token (`faq`, `faq-list`, `faq-item`, ...), or an FAQ-named
     * question token with its answer (`faq-question` + `faq-answer`).
     * Only when $schemaTypeFaq (the post's schema_type is explicitly FAQPage): any
     * <details><summary>, and elements carrying a whole `question` class token
     * (`question`, `accordion-question`; never `faq-questions-wrap` / `questionnaire`).
     *
     * @return list<array{question:string, answer:string}>
     */
    public static function faqItems(string $html, bool $schemaTypeFaq = false): array
    {
        $html = self::clean($html);
        if ($html === '' || !preg_match('/<details\b|question|itemtype|faq/i', $html)) {
            return [];
        }
        $dom = self::dom($html);
        if ($dom === null) {
            return [];
        }
        $xp = new \DOMXPath($dom);
        $items = [];
        $add = static function (string $q, string $a) use (&$items): void {
            $q = self::decode(self::text($q));
            $a = self::decode(self::text($a));
            if ($q === '' || $a === '' || mb_strlen($q) > 400 || count($items) >= self::MAX_FAQ_ITEMS) {
                return;
            }
            foreach ($items as $i) {
                if ($i['question'] === $q) {
                    return;
                }
            }
            $items[] = ['question' => $q, 'answer' => mb_substr($a, 0, 2000)];
        };
        $inner = static function (\DOMNode $n) use ($dom): string {
            $s = '';
            foreach ($n->childNodes as $c) {
                $s .= $dom->saveHTML($c);
            }

            return $s;
        };
        $pairs = static function (\DOMNode $scope) use ($xp, $dom, $add, $inner): void {
            // <details><summary>Q</summary>A</details>
            foreach ($xp->query('.//details[summary]', $scope) ?: [] as $d) {
                $sum = $xp->query('summary', $d)->item(0);
                $a = '';
                foreach ($d->childNodes as $c) {
                    if ($c !== $sum) {
                        $a .= $dom->saveHTML($c);
                    }
                }
                $add($inner($sum), $a);
            }
            // Whole-token question/answer class pairs.
            foreach ($xp->query(".//*[contains(translate(@class,'QUESTION','question'),'question')]", $scope) ?: [] as $q) {
                /** @var \DOMElement $q */
                $class = $q->getAttribute('class');
                if (!self::hasClassToken($class, '(?:[\w]+[-_])*question') || self::hasClassToken($class, '(?:[\w]+[-_])*answer')) {
                    continue;
                }
                $a = null;
                $sib = $q->nextSibling;
                while ($sib && $sib->nodeType !== XML_ELEMENT_NODE) {
                    $sib = $sib->nextSibling;
                }
                if ($sib instanceof \DOMElement && preg_match('/(?:^|[\s_-])(answer|content|panel|body|text)(?=$|[\s_-])/i', $sib->getAttribute('class'))) {
                    $a = $sib;
                } elseif ($q->parentNode) {
                    foreach ($xp->query(".//*[contains(translate(@class,'ANSWER','answer'),'answer')]", $q->parentNode) ?: [] as $cand) {
                        /** @var \DOMElement $cand */
                        if (self::hasClassToken($cand->getAttribute('class'), '(?:[\w]+[-_])*answer')) {
                            $a = $cand;
                            break;
                        }
                    }
                }
                if ($a) {
                    $add($inner($q), $inner($a));
                }
            }
        };

        // 1. schema.org microdata Question blocks (explicit).
        foreach ($xp->query("//*[contains(@itemtype,'schema.org/Question')]") ?: [] as $q) {
            $name = $xp->query(".//*[@itemprop='name']", $q)->item(0);
            $ans = $xp->query(".//*[@itemprop='acceptedAnswer']//*[@itemprop='text'] | .//*[@itemprop='text']", $q)->item(0);
            if ($name && $ans) {
                $add($inner($name), $inner($ans));
            }
        }
        // 2. WPOS FAQ widget containers (explicit).
        foreach ($xp->query("//*[@class]") ?: [] as $el) {
            /** @var \DOMElement $el */
            $class = $el->getAttribute('class');
            foreach (self::FAQ_CONTAINER_TOKENS as $tok) {
                if (self::hasClassToken($class, preg_quote($tok, '/'))) {
                    $pairs($el);
                    break;
                }
            }
        }
        // 2b. Markup that names itself FAQ (agent-built widgets, PG-028): any
        // data-faq* attribute or FAQ container class token scopes a pair search, and
        // an FAQ-named question token is explicit on its own (its parent is the scope).
        foreach ($xp->query("//*[@*[starts-with(name(),'data-faq')]]") ?: [] as $el) {
            $pairs($el);
        }
        foreach ($xp->query("//*[contains(translate(@class,'FAQ','faq'),'faq')]") ?: [] as $el) {
            /** @var \DOMElement $el */
            $class = self::withoutTaxonomyTokens($el->getAttribute('class'));
            if (self::hasClassToken($class, self::FAQ_CONTAINER_PATTERN)) {
                $pairs($el);
            } elseif (self::hasClassToken($class, self::FAQ_QUESTION_PATTERN) && $el->parentNode) {
                $pairs($el->parentNode);
            }
        }
        // 3. Anything else only when the post is explicitly marked FAQPage.
        if ($schemaTypeFaq) {
            $pairs($dom->documentElement);
        }

        return $items;
    }

    /**
     * Legacy heading-question heuristic: `<h2>Question?</h2><p>answer</p>`.
     *
     * @return list<array{question:string, answer:string}>
     */
    public static function headingFaqItems(string $html): array
    {
        $items = [];
        if (preg_match_all('/<h[2-4][^>]*>([^<]*\?)<\/h[2-4]>\s*(<p>[^<]+<\/p>(?:\s*<p>[^<]+<\/p>)*)/is', $html, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $question = self::decode(trim($match[1]));
                $answer = self::decode(trim($match[2]));
                if (mb_strlen($question) > 10 && mb_strlen($answer) > 20) {
                    $items[] = ['question' => $question, 'answer' => $answer];
                }
            }
        }

        return $items;
    }

    private static function dom(string $html): ?\DOMDocument
    {
        if (!class_exists(\DOMDocument::class)) {
            return null;
        }
        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = $dom->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $ok ? $dom : null;
    }
}
