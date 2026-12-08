<?php
/**
 * Turn builder settings (Gutenberg block attributes, Elementor widget settings)
 * into plain HTML that {@see ContentFacts} can read. Pure; no rendering and no
 * execution of anything stored in the settings. Used when a widget cannot be
 * rendered (Elementor data, unregistered/inactive block) so the content is still
 * visible to the SEO analysis.
 *
 * @package WPOS\Seo
 */

namespace WPOS\Seo;

defined('ABSPATH') || exit;

final class SettingsContent
{
    private const MAX_DEPTH = 12;
    private const MAX_NODES = 5000;

    private const SKIP_KEY = '/^(_|class|css|style|color|background|border|margin|padding|typography|align|width|height|size|icon|image|id$|.*_id$|.*_css$|.*_class$|.*_color$|.*_size$|.*_width$|.*_height$|animation|anchor|html_tag$|header_size$|view$|__|selected_icon|library|source|custom_css)/i';

    private const Q_KEYS = ['question', 'q', 'tab_title', 'item_title', 'faq_question', 'summary', 'title', 'heading'];
    private const A_KEYS = ['answer', 'a', 'tab_content', 'item_content', 'faq_answer', 'content', 'description', 'text', 'body'];

    private int $nodes = 0;

    /**
     * @param array<string,mixed> $settings
     */
    public static function fromSettings(array $settings, string $widgetType = ''): string
    {
        return (new self())->walk($settings, $widgetType, 0);
    }

    /**
     * Elementor element tree (the decoded `_elementor_data`).
     *
     * @param array<int,mixed> $elements
     */
    public static function fromElementorData(array $elements): string
    {
        $self = new self();

        return $self->elements($elements, 0);
    }

    /**
     * @param array<int,mixed> $elements
     */
    private function elements(array $elements, int $depth): string
    {
        if ($depth > self::MAX_DEPTH) {
            return '';
        }
        $out = '';
        foreach ($elements as $el) {
            if (!is_array($el) || ++$this->nodes > self::MAX_NODES) {
                continue;
            }
            if (($el['elType'] ?? '') === 'widget' && is_array($el['settings'] ?? null)) {
                $out .= $this->widget((string) ($el['widgetType'] ?? ''), $el['settings']);
            }
            if (is_array($el['elements'] ?? null)) {
                $out .= $this->elements($el['elements'], $depth + 1);
            }
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $s
     */
    private function widget(string $type, array $s): string
    {
        if (str_starts_with($type, 'e-')) {
            return $this->atomicWidget($type, $this->unwrap($s, 0));
        }
        if ($type === 'heading') {
            $tag = preg_match('/^h[1-6]$/', (string) ($s['header_size'] ?? '')) ? $s['header_size'] : 'h2';
            $t = (string) ($s['title'] ?? '');

            return $t === '' ? '' : "<{$tag}>" . $t . "</{$tag}>\n";
        }
        if ($type === 'text-editor') {
            return '<div>' . (string) ($s['editor'] ?? '') . "</div>\n";
        }
        if ($type === 'button') {
            $url = is_array($s['link'] ?? null) ? (string) ($s['link']['url'] ?? '') : '';
            $text = (string) ($s['text'] ?? '');

            return $url !== '' ? '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . $text . "</a>\n" : '';
        }

        return $this->walk($s, $type, 0);
    }

    /**
     * Elementor V4 (atomic) widgets: settings are typed props, already unwrapped to
     * plain values here. e-heading renders a <h*> from `tag`, e-paragraph a <p>,
     * e-button / links carry their destination in `link.url`.
     *
     * @param array<string,mixed> $s
     */
    private function atomicWidget(string $type, array $s): string
    {
        $link = is_array($s['link'] ?? null) ? (string) ($s['link']['url'] ?? '') : '';
        $wrap = static fn(string $inner): string => $link !== ''
            ? '<a href="' . htmlspecialchars($link, ENT_QUOTES) . '">' . $inner . '</a>'
            : $inner;
        if ($type === 'e-heading') {
            $t = is_string($s['title'] ?? null) ? $s['title'] : '';
            $tag = preg_match('/^h[1-6]$/', (string) ($s['tag'] ?? '')) ? (string) $s['tag'] : 'h2';

            return $t === '' ? '' : "<{$tag}>" . $wrap($t) . "</{$tag}>\n";
        }
        if ($type === 'e-paragraph') {
            $t = is_string($s['paragraph'] ?? null) ? $s['paragraph'] : '';

            return $t === '' ? '' : '<p>' . $wrap($t) . "</p>\n";
        }
        if ($type === 'e-button') {
            $t = is_string($s['text'] ?? null) ? $s['text'] : '';

            return $link !== '' ? $wrap($t !== '' ? $t : $link) . "\n" : ($t !== '' ? '<div>' . $t . "</div>\n" : '');
        }

        return $this->walk($s, $type, 0);
    }

    /**
     * Strip Elementor V4 `{"$$type": "string", "value": ...}` wrappers (recursively).
     * A `link` prop becomes {url: destination}.
     *
     * @param mixed $v
     * @return mixed
     */
    private function unwrap($v, int $depth)
    {
        if (!is_array($v) || $depth > self::MAX_DEPTH || ++$this->nodes > self::MAX_NODES) {
            return is_array($v) ? [] : $v;
        }
        if (isset($v['$$type']) && is_string($v['$$type'])) {
            $val = $this->unwrap($v['value'] ?? null, $depth + 1);
            if ($v['$$type'] === 'link') {
                $dest = is_array($val) ? ($val['destination'] ?? '') : '';

                // An internal link stores the target post id ({"$$type":"number"}).
                if ((is_int($dest) || (is_string($dest) && ctype_digit($dest))) && (int) $dest > 0 && function_exists('get_permalink')) {
                    $dest = (string) get_permalink((int) $dest);
                }

                return ['url' => is_string($dest) ? $dest : ''];
            }
            if (is_array($val) && isset($val['content']) && is_string($val['content'])) {
                return $val['content']; // html-v3: {content, children}
            }

            return $val;
        }
        foreach ($v as $k => $x) {
            $v[$k] = $this->unwrap($x, $depth + 1);
        }

        return $v;
    }

    /**
     * @param mixed $node
     */
    private function walk($node, string $type, int $depth): string
    {
        if ($depth > self::MAX_DEPTH || !is_array($node) || $this->nodes > self::MAX_NODES) {
            return '';
        }
        $out = '';

        // A "link" structure: {url, ...} next to a label.
        if (isset($node['url']) && is_string($node['url']) && $node['url'] !== '' && count($node) <= 8 && !isset($node['title'])) {
            $label = (string) ($node['text'] ?? $node['label'] ?? $node['url']);

            return '<a href="' . htmlspecialchars($node['url'], ENT_QUOTES) . '">' . htmlspecialchars($label, ENT_QUOTES) . "</a>\n";
        }

        // A repeater of Q/A items becomes <details><summary>.
        $faq = $this->isList($node) ? $this->faqList($node, $type) : null;
        if ($faq !== null) {
            foreach ($node as $item) {
                [$q, $a] = $this->pair($item);
                $out .= '<details><summary>' . $q . '</summary>' . $a . "</details>\n";
            }

            // Only a FAQ widget / explicit question keys are an explicit Q&A signal; an
            // accordion or toggle is plain <details> and needs schema_type FAQPage.
            return $faq === 'explicit' ? '<div class="wpos-faq">' . $out . "</div>\n" : $out;
        }

        foreach ($node as $key => $value) {
            if (++$this->nodes > self::MAX_NODES) {
                break;
            }
            $k = (string) $key;
            if (!is_int($key) && preg_match(self::SKIP_KEY, $k)) {
                continue;
            }
            if (is_array($value)) {
                $out .= $this->walk($value, $type, $depth + 1);
                continue;
            }
            if (!is_string($value)) {
                continue;
            }
            $v = trim($value);
            $isHeading = (bool) preg_match('/^(title|heading|headline)$/i', $k);
            if ($v === '' || preg_match('#^(https?:)?//\S+$#', $v) || (!$isHeading && preg_match('/^[#\w.-]+$/', $v) && strlen($v) < 4)) {
                continue;
            }
            if (!$isHeading && !str_contains($v, '<') && !preg_match('/\s/', $v)) {
                continue; // single token: an enum/slug, not prose (a one-word title is a heading)
            }
            if ($isHeading) {
                $out .= '<h2>' . $v . "</h2>\n";
            } else {
                $out .= '<div>' . $v . "</div>\n";
            }
        }

        return $out;
    }

    /**
     * @param array<mixed> $a
     */
    private function isList(array $a): bool
    {
        return $a !== [] && array_keys($a) === range(0, count($a) - 1);
    }

    /**
     * @param array<int,mixed> $list
     * @return 'explicit'|'plain'|null
     */
    private function faqList(array $list, string $type): ?string
    {
        $faqish = (bool) preg_match('/faq|accordion|toggle|question/i', $type);
        $faqWidget = (bool) preg_match('/(?:^|[-_])faq(?:[-_]|$)/i', $type);
        $allExplicit = true;
        $n = 0;
        foreach ($list as $item) {
            if (!is_array($item)) {
                return null;
            }
            [$q, $a] = $this->pair($item);
            if ($q === '' || $a === '') {
                return null;
            }
            $explicit = $this->firstKey($item, ['question', 'faq_question', 'q']) !== null;
            if (!$faqish && !$explicit) {
                return null;
            }
            $allExplicit = $allExplicit && $explicit;
            $n++;
        }
        if ($n === 0) {
            return null;
        }

        return ($faqWidget || $allExplicit) ? 'explicit' : 'plain';
    }

    /**
     * @param array<string,mixed> $item
     * @return array{0:string,1:string}
     */
    private function pair(array $item): array
    {
        $qk = $this->firstKey($item, self::Q_KEYS);
        $ak = $this->firstKey($item, self::A_KEYS);

        return [
            $qk !== null ? trim((string) $item[$qk]) : '',
            $ak !== null && $ak !== $qk ? trim((string) $item[$ak]) : '',
        ];
    }

    /**
     * @param array<string,mixed> $item
     * @param list<string> $keys
     */
    private function firstKey(array $item, array $keys): ?string
    {
        foreach ($keys as $k) {
            if (isset($item[$k]) && is_string($item[$k]) && trim($item[$k]) !== '') {
                return $k;
            }
        }

        return null;
    }
}
