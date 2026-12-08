<?php
/**
 * gb_verify: render (L3), editor (L2, as gb_validate mode editor) or visual (L4 inputs for the
 * Verifier) (04 §8).
 *
 * - `render`: the source's content (Document\Sources::content, the draft for a draft) through
 *   Validate\RenderCheck; `gb_not_rendered` warnings for every missing block that is not hidden.
 * - `editor`: Ops\Validate::validate( $doc, {mode: editor} ). The editor runtime is GB-RUNTIME (P4): while
 *   Validate is a placeholder it answers gb_runtime_unavailable {reason: "editor_runtime_not_built"}.
 * - `visual` (decisions G and H): mints no link. It returns the gb_preview input the backend Verifier should
 *   call (`{doc, include: "mine"}`), the viewports [1440, 390] and the checks: no console errors, no horizontal
 *   overflow at 390 px, every block that rendered content in L3 is not empty (with a CSS selector and index
 *   taken from the L3 render), and computed colours and fonts equal to the kit tokens the blocks reference
 *   (the preset's CSS variable and the merged kit's value). The L3 result is included as `render`.
 *
 * Owner: GB-VERIFY-RENDER. Spec: 04 §8, 03 §5.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\DocumentRef;
use WPOS\GutenbergEngine\Document\Sources;
use WPOS\GutenbergEngine\Kit\GlobalStyles;
use WPOS\GutenbergEngine\Kit\StyleCheck;
use WPOS\GutenbergEngine\Ops\Validate;
use WPOS\GutenbergEngine\Tree\Tree;
use WPOS\GutenbergEngine\Validate\RenderCheck;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Verify
{
    public const MODES = ['render', 'editor', 'visual'];

    /** L4 viewports (04 §8). */
    public const VIEWPORTS = [1440, 390];

    /** Preset attribute => the computed CSS property it sets. */
    private const TOKEN_PROPERTIES = [
        'backgroundColor' => 'background-color',
        'textColor' => 'color',
        'borderColor' => 'border-color',
        'gradient' => 'background-image',
        'fontSize' => 'font-size',
        'fontFamily' => 'font-family',
    ];

    /** Style leaves (below `style`) => the computed CSS property. */
    private const STYLE_PROPERTIES = [
        'color.background' => 'background-color',
        'color.text' => 'color',
        'color.gradient' => 'background-image',
        'typography.fontSize' => 'font-size',
        'typography.fontFamily' => 'font-family',
    ];

    /** Classes core generates per render (layout containers, element styles, custom CSS): not stable selectors. */
    private const UNSTABLE_CLASS = '~^(wp-container-|wp-elements-|wp-custom-css-|is-style-[^ ]*--|wp-duotone-|wp-block-cover__gradient-background$)~';

    /**
     * @param \Closure|null $content fn(DocumentRef): string — the source's content (tests); default Sources::content
     * @param \Closure|null $editor fn(DocumentRef): array — gb_validate mode editor (tests); default Ops\Validate
     * @param \Closure|null $tokens fn(): array — GlobalStyles::tokensOf() of the merged kit (tests)
     * @param \Closure|null $baseHash fn(DocumentRef): string (tests); default Sources::baseHash
     */
    public function __construct(
        private readonly ?RenderCheck $renderCheck = null,
        private readonly ?\Closure $content = null,
        private readonly ?\Closure $editor = null,
        private readonly ?\Closure $tokens = null,
        private readonly ?\Closure $baseHash = null,
    ) {
    }

    /**
     * The gb_verify result.
     *
     * @return array<string,mixed>
     * @throws EngineError gb_invalid_input (unknown mode), gb_runtime_unavailable (editor before P4)
     */
    public function verify(DocumentRef $doc, string $mode): array
    {
        if (!in_array($mode, self::MODES, true)) {
            throw EngineError::invalidInput("unknown mode \"{$mode}\"", ['mode' => $mode]);
        }
        $sources = new Sources();
        $out = ['doc' => $doc->doc, 'mode' => $mode, 'source' => $doc->source];
        $out['base_hash'] = $this->baseHash !== null ? (string) ($this->baseHash)($doc) : $sources->baseHash($doc);

        if ($mode === 'editor') {
            $out['editor'] = $this->editor($doc);
            $out['warnings'] = is_array($out['editor']['warnings'] ?? null) ? $out['editor']['warnings'] : [];
            return $out;
        }

        $content = $this->content !== null ? (string) ($this->content)($doc) : $sources->content($doc);
        $tree = Tree::parse($content);
        $html = '';
        $check = $this->renderCheck ?? new RenderCheck(null, null, static function (string $h) use (&$html): void {
            $html = $h;
        });
        $render = $check->check($doc, $tree);
        $out['render'] = $render;
        $out['warnings'] = RenderCheck::warnings($render, $doc->doc);

        if ($mode === 'visual') {
            $out['visual'] = [
                'preview_input' => self::previewInput($doc),
                'viewports' => self::VIEWPORTS,
                'checks' => self::checks($tree, $render, $html, $this->tokens()),
            ];
        }
        return $out;
    }

    // -----------------------------------------------------------------
    // Pure helpers
    // -----------------------------------------------------------------

    /** The gb_preview input the Verifier calls for $doc (decision H: this tool mints no link). */
    public static function previewInput(DocumentRef $doc): array
    {
        $in = ['doc' => $doc->doc, 'include' => 'mine'];
        if ($doc->status === 'private') {
            $in['allow_private'] = true;
        }
        if ($doc->isTemplateKind() || $doc->kind === DocumentRef::KIND_NAVIGATION || $doc->kind === DocumentRef::KIND_PATTERN) {
            // Not viewable on their own: the Verifier previews the home page with this document in the overlay.
            $in = ['path' => '/', 'include' => [$doc->doc]];
        }
        return $in;
    }

    /**
     * The L4 checks (04 §8) for the Verifier.
     *
     * @param array<string,mixed> $render verify_result of L3
     * @param string $html the stamped L3 HTML ('' when unknown)
     * @param array<string,mixed>|null $tokens GlobalStyles::tokensOf() of the merged kit
     * @return list<array<string,mixed>>
     */
    public static function checks(Tree $tree, array $render, string $html, ?array $tokens): array
    {
        $missing = [];
        foreach ((array) ($render['missing'] ?? []) as $m) {
            $missing[(string) $m['path']] = true;
        }
        $elements = self::elements($html);

        $blocks = [];
        $tokenRows = [];
        foreach (Tree::preorder($tree->blocks()) as $n) {
            $path = $n['path'];
            $name = Tree::nameOf($n['block']);
            if (!isset($missing[$path]) && isset($elements[$path])) {
                $blocks[] = ['path' => $path, 'name' => $name] + $elements[$path];
            }
            foreach (self::tokenRefs(Tree::attrsOf($n['block'])) as [$property, $type, $slug]) {
                $row = ['path' => $path, 'name' => $name, 'property' => $property, 'token' => 'var:preset|' . $type . '|' . $slug,
                    'css_var' => 'var(--wp--preset--' . $type . '--' . $slug . ')'];
                $value = $tokens !== null ? self::tokenValue($tokens, $type, $slug) : null;
                if ($value !== null) {
                    $row['value'] = $value;
                }
                if (isset($elements[$path])) {
                    $row += $elements[$path];
                }
                $tokenRows[] = $row;
            }
        }

        return [
            ['id' => 'no_console_errors', 'description' => 'The page logs no console errors.', 'viewports' => self::VIEWPORTS],
            ['id' => 'no_horizontal_overflow', 'description' => 'document.documentElement.scrollWidth <= innerWidth at 390 px.', 'viewports' => [390]],
            ['id' => 'blocks_not_empty', 'description' => 'Each block that rendered content server-side (L3) is visible and not empty.', 'viewports' => self::VIEWPORTS, 'blocks' => $blocks],
            ['id' => 'kit_tokens', 'description' => 'Computed colours and fonts equal the kit tokens the blocks reference.', 'viewports' => [1440], 'tokens' => $tokenRows],
        ];
    }

    /**
     * Per stamped path of the L3 HTML: a CSS selector of its element and its index among the matches.
     *
     * @return array<string,array{selector:string,nth:int}>
     */
    public static function elements(string $html): array
    {
        if ($html === '' || !class_exists('\WP_HTML_Tag_Processor')) {
            return [];
        }
        $tags = new \WP_HTML_Tag_Processor($html);
        $found = [];
        $counts = [];
        while ($tags->next_tag()) {
            $tag = strtolower((string) $tags->get_tag());
            $classes = [];
            foreach ($tags->class_list() as $c) {
                if (preg_match(self::UNSTABLE_CLASS, $c) !== 1 && preg_match('~^[A-Za-z_-][A-Za-z0-9_-]*$~', $c) === 1) {
                    $classes[] = $c;
                }
            }
            $id = $tags->get_attribute('id');
            $selectors = [$tag . implode('', array_map(static fn (string $c): string => '.' . $c, $classes))];
            if (is_string($id) && preg_match('~^[A-Za-z][A-Za-z0-9_-]*$~', $id) === 1) {
                array_unshift($selectors, '#' . $id);
            }
            $paths = $tags->get_attribute(RenderCheck::ATTRIBUTE);
            foreach ($selectors as $s) {
                $counts[$s] = ($counts[$s] ?? 0) + 1;
            }
            if (!is_string($paths)) {
                continue;
            }
            $selector = $selectors[0];
            foreach (preg_split('~\s+~', trim($paths)) ?: [] as $p) {
                if ($p !== '' && !isset($found[$p])) {
                    $found[$p] = ['selector' => $selector, 'nth' => $counts[$selector] - 1];
                }
            }
        }
        return $found;
    }

    /**
     * The kit tokens a block's attributes reference: [css property, preset type, slug].
     *
     * @param array<string,mixed> $attrs
     * @return list<array{0:string,1:string,2:string}>
     */
    public static function tokenRefs(array $attrs): array
    {
        $out = [];
        foreach (self::TOKEN_PROPERTIES as $attr => $property) {
            if (isset($attrs[$attr]) && is_string($attrs[$attr]) && $attrs[$attr] !== '') {
                $out[] = [$property, StyleCheck::PRESET_ATTRIBUTES[$attr][0], $attrs[$attr]];
            }
        }
        $style = is_array($attrs['style'] ?? null) ? $attrs['style'] : [];
        foreach (self::STYLE_PROPERTIES as $leaf => $property) {
            [$a, $b] = explode('.', $leaf);
            $v = $style[$a][$b] ?? null;
            if (is_string($v) && ($ref = StyleCheck::presetRef($v)) !== null) {
                $out[] = [$property, $ref[0], $ref[1]];
            }
        }
        return $out;
    }

    /** The merged kit's value of a preset, or null. */
    public static function tokenValue(array $tokens, string $type, string $slug): ?string
    {
        foreach (StyleCheck::TOKEN_TYPES as $key => $t) {
            if ($t !== $type) {
                continue;
            }
            foreach ((array) ($tokens[$key] ?? []) as $row) {
                if (is_array($row) && (string) ($row['slug'] ?? '') === $slug && is_string($row['value'] ?? null)) {
                    return $row['value'];
                }
            }
        }
        return null;
    }

    // -----------------------------------------------------------------

    /** @return array<string,mixed> */
    private function editor(DocumentRef $doc): array
    {
        try {
            return $this->editor !== null
                ? (array) ($this->editor)($doc)
                : (new Validate())->validate($doc, ['doc' => $doc->doc, 'mode' => 'editor', 'source' => $doc->source === DocumentRef::SOURCE_LIVE ? 'live' : 'auto']);
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
            // GB-RUNTIME / GB-VALIDATE (P4) build the editor runtime and gb_validate mode editor.
            throw EngineError::make(
                ErrorCodes::GB_RUNTIME_UNAVAILABLE,
                ['reason' => 'editor_runtime_not_built', 'doc' => $doc->doc],
                'The editor runtime could not be used: it is not available on this site yet, so mode "editor" cannot run. mode "render" works.'
            );
        }
    }

    /** @return array<string,mixed>|null */
    private function tokens(): ?array
    {
        if ($this->tokens !== null) {
            return ($this->tokens)();
        }
        if (!class_exists('\WP_Theme_JSON_Resolver')) {
            return null;
        }
        // class-wp-theme-json-resolver.php:644 (7.1.5).
        $data = \WP_Theme_JSON_Resolver::get_merged_data('custom')->get_raw_data();
        return GlobalStyles::tokensOf(is_array($data) ? $data : []);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
