<?php

namespace WPOS\SiteAgents;

defined('ABSPATH') || exit;

/**
 * The building blocks ("legos") for visitor-facing AI experiences, and the
 * prebuilt shapes made from them.
 *
 * An experience is a JSON tree of blocks. This class is the single source of
 * truth for which blocks exist and what each accepts: WPOS reads catalog() to
 * learn them, validate() enforces them on save (with a precise message per
 * mistake), and assets/site-agents/experience.js renders exactly these blocks.
 *
 * There is no raw HTML and no custom script anywhere: text is always text,
 * links go to this site, images are https, styling is a fixed set of tokens.
 * Tools are named, never defined here: an experience can only call tools of
 * the assistant's switched-on skills, under the same rules as the chat
 * (anything that changes something becomes a confirm card; checkout and
 * payment are never reachable).
 *
 * Values in text and tool arguments can use {var} (a value the visitor chose)
 * and, inside a results list, {item.field}.
 */
final class ExperienceKit
{
    private const MAX_NODES = 250;
    private const MAX_DEPTH = 10;
    private const IDENT = '/^[a-z][a-z0-9_]{0,39}$/';

    /** Common to every block. */
    private const COMMON = [
        'id'        => ['type' => 'ident', 'about' => 'Name this block so actions can target it (e.g. a chat or answer).'],
        'show_when' => ['type' => 'condition', 'about' => 'Only show when a value matches: {"var":"step","equals":2} | {"var":"budget","not_empty":true} | {"var":"need","in":["a","b"]}.'],
        'style'     => ['type' => 'style', 'about' => 'Tokens only: {"pad":0-6,"gap":0-6,"align":"start|center|end|stretch","width":"full|wide|narrow","surface":"none|card|tint|accent","radius":true|false,"text":"sm|md|lg"}.'],
    ];

    /** @return array<string,array{about:string,props:array,children?:string}> */
    public static function blocks(): array
    {
        $action = ['type' => 'action', 'about' => 'What happens on click. See actions.'];
        return [
            // ---- Layout
            'stack'   => ['about' => 'Blocks one after another (column) or side by side (row).', 'children' => 'any',
                'props' => ['direction' => ['type' => 'enum', 'values' => ['column', 'row']], 'wrap' => ['type' => 'bool']]],
            'grid'    => ['about' => 'Blocks in a responsive grid.', 'children' => 'any',
                'props' => ['columns' => ['type' => 'int', 'min' => 1, 'max' => 6], 'min_width' => ['type' => 'int', 'min' => 120, 'max' => 600, 'about' => 'px; columns collapse below it']]],
            'card'    => ['about' => 'A framed group with an optional title.', 'children' => 'any',
                'props' => ['title' => ['type' => 'text'], 'subtitle' => ['type' => 'text']]],
            'split'   => ['about' => 'Two panes side by side (stacked on phones). Exactly 2 children.', 'children' => 'two',
                'props' => ['ratio' => ['type' => 'enum', 'values' => ['1:1', '1:2', '2:1', '2:3', '3:2']]]],
            'tabs'    => ['about' => 'Tabs; one child per tab.', 'children' => 'any',
                'props' => ['labels' => ['type' => 'list', 'of' => 'text', 'max' => 6, 'required' => true]]],
            'steps'   => ['about' => 'A wizard: one child per step, shown one at a time. The current step (1-based) is in the value named by "var" (default "step"); buttons move with next/back/goto.', 'children' => 'any',
                'props' => ['var' => ['type' => 'ident'], 'progress' => ['type' => 'bool', 'about' => 'Show "Step 2 of 4"']]],
            // ---- Content
            'heading' => ['about' => 'A title.', 'props' => ['text' => ['type' => 'text', 'required' => true], 'level' => ['type' => 'int', 'min' => 1, 'max' => 4]]],
            'text'    => ['about' => 'Paragraph. Supports **bold**, [label](/path) links to this site, and line breaks.', 'props' => ['text' => ['type' => 'longtext', 'required' => true], 'muted' => ['type' => 'bool']]],
            'image'   => ['about' => 'An https image.', 'props' => ['src' => ['type' => 'image', 'required' => true], 'alt' => ['type' => 'text'], 'height' => ['type' => 'int', 'min' => 40, 'max' => 600], 'fit' => ['type' => 'enum', 'values' => ['cover', 'contain']]]],
            'badge'   => ['about' => 'A small label.', 'props' => ['text' => ['type' => 'text', 'required' => true], 'tone' => ['type' => 'enum', 'values' => ['neutral', 'accent', 'ok', 'warn']]]],
            'divider' => ['about' => 'A line.', 'props' => []],
            'spacer'  => ['about' => 'Empty space.', 'props' => ['size' => ['type' => 'int', 'min' => 1, 'max' => 6]]],
            // ---- Inputs (each writes the value named "var")
            'choice'  => ['about' => 'Pick one (or several with multiple) from options shown as cards or chips. Writes var.', 'props' => [
                'var' => ['type' => 'ident', 'required' => true], 'label' => ['type' => 'text'], 'multiple' => ['type' => 'bool'],
                'layout' => ['type' => 'enum', 'values' => ['cards', 'chips', 'list']],
                'options' => ['type' => 'options', 'required' => true, 'about' => '[{"label":"…","value":"…","description":"…","image":"https://…"}], up to 12'],
                'then' => $action + ['about' => 'Run after a pick (single choice), e.g. {"do":"next"}.']]],
            'input'   => ['about' => 'A text field. Writes var.', 'props' => [
                'var' => ['type' => 'ident', 'required' => true], 'label' => ['type' => 'text'], 'placeholder' => ['type' => 'text'],
                'kind' => ['type' => 'enum', 'values' => ['text', 'email', 'tel', 'number', 'textarea']], 'required' => ['type' => 'bool']]],
            'select'  => ['about' => 'A dropdown. Writes var.', 'props' => [
                'var' => ['type' => 'ident', 'required' => true], 'label' => ['type' => 'text'], 'options' => ['type' => 'options', 'required' => true]]],
            'range'   => ['about' => 'A slider. Writes var.', 'props' => [
                'var' => ['type' => 'ident', 'required' => true], 'label' => ['type' => 'text'], 'min' => ['type' => 'number', 'required' => true], 'max' => ['type' => 'number', 'required' => true],
                'step' => ['type' => 'number'], 'prefix' => ['type' => 'text'], 'suffix' => ['type' => 'text']]],
            'search'  => ['about' => 'A search box. Writes var and runs "action" on submit (e.g. ask the AI, or refresh results).', 'props' => [
                'var' => ['type' => 'ident', 'required' => true], 'placeholder' => ['type' => 'text'], 'button' => ['type' => 'text'], 'action' => $action]],
            // ---- AI
            'chat'    => ['about' => 'A full chat with the assistant (streaming answers, sources, product cards, confirm cards, cart actions).', 'props' => [
                'height' => ['type' => 'int', 'min' => 240, 'max' => 900], 'greeting' => ['type' => 'text'], 'placeholder' => ['type' => 'text'],
                'suggestions' => ['type' => 'list', 'of' => 'text', 'max' => 4],
                'context' => ['type' => 'longtext', 'about' => 'Sent with each message so the assistant knows what the visitor chose, e.g. "Budget: {budget}. Need: {need}."'],
                'start' => ['type' => 'longtext', 'about' => 'A first message sent for the visitor as soon as the chat is shown, e.g. "Please prepare my enquiry."']]],
            'voice'   => ['about' => 'A voice call with the assistant: the visitor taps the orb and talks; it answers out loud, shows product cards and confirm cards, and can be interrupted. Needs voice switched on for the agent (an ElevenLabs key).', 'props' => [
                'label' => ['type' => 'text', 'about' => 'Shown under the orb before the call, e.g. "Talk to our florist"'],
                'subtitle' => ['type' => 'text']]],
            'answer'  => ['about' => 'The assistant answers one prompt (built from values) and shows only the answer, e.g. a recommendation at the end of a quiz.', 'props' => [
                'prompt' => ['type' => 'longtext', 'required' => true], 'auto' => ['type' => 'bool', 'about' => 'Ask as soon as it is shown'],
                'placeholder' => ['type' => 'text', 'about' => 'Shown before it is asked']]],
            // ---- Data
            'results' => ['about' => 'Results of a skill tool as cards, a list or a table. Cards come from the tool (title, image, price, link) or from "item" field paths into each result. Re-runs when the values in "args" change.', 'props' => [
                'tool' => ['type' => 'tool', 'required' => true], 'args' => ['type' => 'args'], 'auto' => ['type' => 'bool', 'about' => 'Run when shown (default true)'],
                'layout' => ['type' => 'enum', 'values' => ['cards', 'list', 'table']], 'list_path' => ['type' => 'path', 'about' => 'Where the items are in the tool data, e.g. "items" (default: the data itself)'],
                'item' => ['type' => 'fields', 'about' => 'Field paths per item: {"title":"name","image":"images.0.src","price":"prices.price","currency":"prices.currency_prefix","url":"permalink","subtitle":"short_description"}'],
                'price_minor_unit' => ['type' => 'int', 'min' => 0, 'max' => 3, 'about' => 'Divide prices by 10^n (WooCommerce Store API: 2)'],
                'columns' => ['type' => 'columns', 'about' => 'For table: [{"label":"Name","field":"name"}]'],
                'item_actions' => ['type' => 'item_actions', 'about' => '[{"label":"Add to cart","action":{"do":"tool","tool":"add_to_cart","args":{"id":"{item.id}","quantity":1}}}]'],
                'limit' => ['type' => 'int', 'min' => 1, 'max' => 24], 'empty' => ['type' => 'text']]],
            'cart'    => ['about' => 'A live summary of something in the visitor\'s session (e.g. their cart) from a browser tool with a ui summary; refreshes after cart changes.', 'props' => [
                'tool' => ['type' => 'tool', 'required' => true], 'title' => ['type' => 'text']]],
            // ---- Controls
            'button'  => ['about' => 'A button.', 'props' => [
                'label' => ['type' => 'text', 'required' => true], 'action' => $action + ['required' => true],
                'variant' => ['type' => 'enum', 'values' => ['primary', 'secondary', 'ghost', 'link']], 'full' => ['type' => 'bool']]],
        ];
    }

    /** Actions any button / choice / search / item can run. */
    public static function actions(): array
    {
        return [
            'next'     => 'Next step (steps). {"do":"next"}; optional "require":["var",…] that must be filled first.',
            'back'     => 'Previous step. {"do":"back"}',
            'goto'     => 'A step by number. {"do":"goto","step":1}',
            'set'      => 'Set a value. {"do":"set","var":"need","value":"…"}',
            'chat'     => 'Send a message to a chat block. {"do":"chat","prompt":"Tell me about {item.title}","target":"main"}',
            'answer'   => 'Ask an answer block (again). {"do":"answer","target":"rec"}',
            'tool'     => 'Run a skill tool. {"do":"tool","tool":"add_to_cart","args":{"id":"{item.id}","quantity":1}}; optional "save_as":"var" keeps the result. Changes are confirmed by the visitor unless the tool is reversible.',
            'refresh'  => 'Re-run a results or cart block. {"do":"refresh","target":"grid"}',
            'navigate' => 'Go to a page of this site. {"do":"navigate","url":"/checkout/"}',
            'open'     => 'Open a floating/modal experience. {"do":"open"}',
            'close'    => 'Close it. {"do":"close"}',
            'reset'    => 'Clear all values and go back to step 1. {"do":"reset"}',
        ];
    }

    /** What WPOS reads before building. */
    public static function catalog(): array
    {
        $blocks = [];
        foreach (self::blocks() as $type => $b) {
            $blocks[$type] = ['about' => $b['about'], 'props' => array_map(static fn($p) => array_filter([
                'type' => $p['type'], 'required' => $p['required'] ?? null, 'values' => $p['values'] ?? null,
                'min' => $p['min'] ?? null, 'max' => $p['max'] ?? null, 'about' => $p['about'] ?? null,
            ], static fn($v) => $v !== null), $b['props']), 'children' => $b['children'] ?? null];
        }
        return [
            'blocks'     => $blocks,
            'common'     => array_map(static fn($p) => $p['about'], self::COMMON),
            'actions'    => self::actions(),
            'placements' => [
                'inline'   => 'In the page where the block/shortcode/Elementor widget is.',
                'page'     => 'Inline, full width: for a dedicated page (e.g. a shopping concierge page).',
                'floating' => 'A launcher button in a corner that opens it in a panel.',
                'sidebar'  => 'A tab on the side that opens it as a drawer.',
                'modal'    => 'Opens over the page from any [data-wpos-experience-open="<id>"] button or an "open" action.',
            ],
            'shape'      => '{"agent":"agent_…","placement":"inline","values":{"step":1},"root":{"type":"stack","children":[…]}}',
            'templates'  => 'Any text, prompt or tool argument may use {var} and, inside results items, {item.field}.',
        ];
    }

    // ---- Validation ----------------------------------------------------------------------

    /**
     * Clean and validate an experience. Every problem is reported with where it
     * is and how to fix it, so a model can correct its own spec.
     *
     * @param string[] $tools tool names the experience may call (the agent's skills)
     * @return array|\WP_Error the cleaned spec
     */
    public static function validate(array $spec, array $tools)
    {
        $errors = [];
        $count = 0;
        $root = is_array($spec['root'] ?? null) ? self::node($spec['root'], 'root', 0, $tools, $errors, $count) : null;
        if (!$root) {
            $errors[] = 'root: an experience needs a root block, e.g. {"type":"stack","children":[…]}.';
        }
        $placement = in_array($spec['placement'] ?? 'inline', ['inline', 'page', 'floating', 'sidebar', 'modal'], true) ? ($spec['placement'] ?? 'inline') : null;
        if ($placement === null) {
            $errors[] = 'placement: one of inline, page, floating, sidebar, modal.';
        }
        $values = [];
        foreach ((array) ($spec['values'] ?? []) as $k => $v) {
            if (preg_match(self::IDENT, (string) $k) && (is_scalar($v) || $v === null)) {
                $values[(string) $k] = is_string($v) ? mb_substr(sanitize_text_field($v), 0, 300) : $v;
            }
        }
        if ($errors) {
            return new \WP_Error('invalid_experience', implode("\n", array_slice($errors, 0, 15)), ['status' => 400, 'errors' => $errors]);
        }
        return [
            'version'   => 1,
            'placement' => $placement,
            'launcher'  => self::launcher((array) ($spec['launcher'] ?? [])),
            'values'    => $values,
            'root'      => $root,
        ];
    }

    private static function launcher(array $l): array
    {
        return array_filter([
            'label'    => isset($l['label']) ? mb_substr(sanitize_text_field((string) $l['label']), 0, 40) : null,
            'position' => in_array($l['position'] ?? '', ['left', 'right'], true) ? $l['position'] : null,
            'width'    => isset($l['width']) ? max(300, min(720, (int) $l['width'])) : null,
        ], static fn($v) => $v !== null);
    }

    private static function node($n, string $path, int $depth, array $tools, array &$errors, int &$count): ?array
    {
        if (!is_array($n)) {
            $errors[] = "{$path}: a block is an object with a \"type\".";
            return null;
        }
        if (++$count > self::MAX_NODES) {
            $errors[] = "{$path}: too many blocks (max " . self::MAX_NODES . ').';
            return null;
        }
        if ($depth > self::MAX_DEPTH) {
            $errors[] = "{$path}: nested too deeply (max " . self::MAX_DEPTH . ' levels).';
            return null;
        }
        $type = (string) ($n['type'] ?? '');
        $def = self::blocks()[$type] ?? null;
        if (!$def) {
            $errors[] = "{$path}: unknown block \"{$type}\". Blocks: " . implode(', ', array_keys(self::blocks())) . '.';
            return null;
        }
        $out = ['type' => $type];
        $props = array_merge(self::COMMON, $def['props']);
        // Props may be given flat on the node or under "props".
        $given = array_merge(is_array($n['props'] ?? null) ? $n['props'] : [], array_diff_key($n, array_flip(['type', 'props', 'children'])));
        foreach ($given as $key => $value) {
            if (!isset($props[$key])) {
                $errors[] = "{$path}: \"{$type}\" has no \"{$key}\". It takes: " . implode(', ', array_keys($props)) . '.';
                continue;
            }
            $clean = self::value($props[$key], $value, "{$path}.{$key}", $tools, $errors);
            if ($clean !== null) {
                $out[$key] = $clean;
            }
        }
        foreach ($props as $key => $spec) {
            if (!empty($spec['required']) && !array_key_exists($key, $out)) {
                $errors[] = "{$path}: \"{$type}\" needs \"{$key}\".";
            }
        }
        $kids = $def['children'] ?? null;
        $children = is_array($n['children'] ?? null) ? $n['children'] : [];
        if ($kids === null && $children) {
            $errors[] = "{$path}: \"{$type}\" cannot contain blocks.";
        } elseif ($kids) {
            if ($kids === 'two' && count($children) !== 2) {
                $errors[] = "{$path}: split needs exactly 2 children.";
            }
            if ($type === 'tabs' && isset($out['labels']) && count($out['labels']) !== count($children)) {
                $errors[] = "{$path}: tabs needs one child per label.";
            }
            // A plain loop: errors must collect by reference (an arrow fn would copy them).
            $out['children'] = [];
            foreach (array_values($children) as $i => $c) {
                $child = self::node($c, "{$path}.children[{$i}]", $depth + 1, $tools, $errors, $count);
                if ($child) {
                    $out['children'][] = $child;
                }
            }
        }
        return $out;
    }

    private static function value(array $spec, $v, string $path, array $tools, array &$errors)
    {
        $fail = static function (string $msg) use (&$errors, $path) {
            $errors[] = "{$path}: {$msg}";
            return null;
        };
        switch ($spec['type']) {
            case 'text':     return is_scalar($v) ? mb_substr(sanitize_text_field((string) $v), 0, 300) : $fail('text expected.');
            case 'longtext': return is_scalar($v) ? mb_substr(sanitize_textarea_field((string) $v), 0, 3000) : $fail('text expected.');
            case 'bool':     return (bool) $v;
            case 'ident':    return is_string($v) && preg_match(self::IDENT, $v) ? $v : $fail('a name like "budget" (lowercase, digits, _).');
            case 'path':     return is_string($v) && preg_match('/^[A-Za-z0-9_.]{1,80}$/', $v) ? $v : $fail('a dot-path like "items" or "prices.price".');
            case 'enum':     return in_array($v, $spec['values'], true) ? $v : $fail('one of ' . implode(', ', $spec['values']) . '.');
            case 'int':
                if (!is_numeric($v)) {
                    return $fail('a whole number.');
                }
                return max($spec['min'] ?? PHP_INT_MIN, min($spec['max'] ?? PHP_INT_MAX, (int) $v));
            case 'number':   return is_numeric($v) ? 0 + $v : $fail('a number.');
            case 'image':
                $url = (string) $v;
                return preg_match('#^https://#', $url) || (str_starts_with($url, '/') && !str_starts_with($url, '//')) ? esc_url_raw($url) : $fail('an https:// image URL or a path on this site.');
            case 'tool':
                if (!in_array($v, $tools, true)) {
                    return $fail('"' . (is_scalar($v) ? $v : '') . '" is not a tool this assistant has. Its tools: ' . (implode(', ', $tools) ?: 'none (switch a skill on first)') . '.');
                }
                return $v;
            case 'args':     return is_array($v) ? self::scalarTree($v) : $fail('an object of tool arguments.');
            case 'fields':
                $out = [];
                foreach ((array) $v as $k => $p) {
                    if (in_array($k, ['title', 'subtitle', 'image', 'price', 'currency', 'url', 'badge'], true) && is_string($p) && preg_match('/^[A-Za-z0-9_.]{1,80}$/', $p)) {
                        $out[$k] = $p;
                    }
                }
                return $out ?: $fail('field paths for title, subtitle, image, price, currency (symbol shown before the price), url, badge.');
            case 'columns':
                $out = [];
                foreach (array_slice((array) $v, 0, 6) as $c) {
                    if (is_array($c) && !empty($c['label']) && preg_match('/^[A-Za-z0-9_.]{1,80}$/', (string) ($c['field'] ?? ''))) {
                        $out[] = ['label' => mb_substr(sanitize_text_field((string) $c['label']), 0, 40), 'field' => (string) $c['field']];
                    }
                }
                return $out ?: $fail('[{"label":"…","field":"…"}].');
            case 'list':
                if (!is_array($v)) {
                    return $fail('a list.');
                }
                return array_values(array_map(static fn($x) => mb_substr(sanitize_text_field((string) $x), 0, 120), array_slice(array_filter($v, 'is_scalar'), 0, $spec['max'] ?? 10)));
            case 'options':
                $out = [];
                foreach (array_slice((array) $v, 0, 12) as $i => $o) {
                    if (is_scalar($o)) {
                        $o = ['label' => (string) $o, 'value' => (string) $o];
                    }
                    if (!is_array($o) || !isset($o['label'])) {
                        return $fail("option {$i} needs a label.");
                    }
                    $opt = ['label' => mb_substr(sanitize_text_field((string) $o['label']), 0, 80), 'value' => mb_substr(sanitize_text_field((string) ($o['value'] ?? $o['label'])), 0, 120)];
                    if (!empty($o['description'])) {
                        $opt['description'] = mb_substr(sanitize_text_field((string) $o['description']), 0, 160);
                    }
                    if (!empty($o['image']) && preg_match('#^https://#', (string) $o['image'])) {
                        $opt['image'] = esc_url_raw((string) $o['image']);
                    }
                    $out[] = $opt;
                }
                return $out ?: $fail('at least one option.');
            case 'condition':
                if (!is_array($v) || !preg_match(self::IDENT, (string) ($v['var'] ?? ''))) {
                    return $fail('{"var":"step","equals":2} (or not_empty / in).');
                }
                $c = ['var' => $v['var']];
                if (array_key_exists('equals', $v) && is_scalar($v['equals'])) {
                    $c['equals'] = $v['equals'];
                } elseif (!empty($v['not_empty'])) {
                    $c['not_empty'] = true;
                } elseif (isset($v['in']) && is_array($v['in'])) {
                    $c['in'] = array_values(array_filter($v['in'], 'is_scalar'));
                } else {
                    return $fail('give equals, not_empty or in.');
                }
                return $c;
            case 'style':
                if (!is_array($v)) {
                    return $fail('an object of style tokens.');
                }
                return array_filter([
                    'pad'     => isset($v['pad']) ? max(0, min(6, (int) $v['pad'])) : null,
                    'gap'     => isset($v['gap']) ? max(0, min(6, (int) $v['gap'])) : null,
                    'align'   => in_array($v['align'] ?? '', ['start', 'center', 'end', 'stretch'], true) ? $v['align'] : null,
                    'width'   => in_array($v['width'] ?? '', ['full', 'wide', 'narrow'], true) ? $v['width'] : null,
                    'surface' => in_array($v['surface'] ?? '', ['none', 'card', 'tint', 'accent'], true) ? $v['surface'] : null,
                    'radius'  => isset($v['radius']) ? (bool) $v['radius'] : null,
                    'text'    => in_array($v['text'] ?? '', ['sm', 'md', 'lg'], true) ? $v['text'] : null,
                ], static fn($x) => $x !== null);
            case 'action':
                return self::action($v, $path, $tools, $errors);
            case 'item_actions':
                $out = [];
                foreach (array_slice((array) $v, 0, 3) as $i => $a) {
                    $act = is_array($a) ? self::action($a['action'] ?? null, "{$path}[{$i}].action", $tools, $errors) : null;
                    if ($act && !empty($a['label'])) {
                        $out[] = ['label' => mb_substr(sanitize_text_field((string) $a['label']), 0, 40), 'action' => $act];
                    }
                }
                return $out;
        }
        return $fail('unsupported.');
    }

    private static function action($a, string $path, array $tools, array &$errors): ?array
    {
        $fail = static function (string $msg) use (&$errors, $path) {
            $errors[] = "{$path}: {$msg}";
            return null;
        };
        if (!is_array($a) || !isset(self::actions()[$a['do'] ?? ''])) {
            return $fail('an action like {"do":"next"}. Actions: ' . implode(', ', array_keys(self::actions())) . '.');
        }
        $do = $a['do'];
        $out = ['do' => $do];
        switch ($do) {
            case 'next':
                if (isset($a['require'])) {
                    $out['require'] = array_values(array_filter((array) $a['require'], static fn($x) => is_string($x) && preg_match(self::IDENT, $x)));
                }
                break;
            case 'goto':
                $out['step'] = max(1, (int) ($a['step'] ?? 1));
                break;
            case 'set':
                if (!preg_match(self::IDENT, (string) ($a['var'] ?? ''))) {
                    return $fail('set needs "var".');
                }
                $out['var'] = $a['var'];
                $out['value'] = is_scalar($a['value'] ?? null) ? mb_substr((string) $a['value'], 0, 300) : null;
                break;
            case 'chat':
                if (empty($a['prompt'])) {
                    return $fail('chat needs "prompt".');
                }
                $out['prompt'] = mb_substr(sanitize_textarea_field((string) $a['prompt']), 0, 1000);
                break;
            case 'tool':
                if (!in_array($a['tool'] ?? null, $tools, true)) {
                    return $fail('"' . (is_scalar($a['tool'] ?? null) ? $a['tool'] : '') . '" is not a tool this assistant has. Its tools: ' . (implode(', ', $tools) ?: 'none') . '.');
                }
                $out['tool'] = $a['tool'];
                $out['args'] = is_array($a['args'] ?? null) ? self::scalarTree($a['args']) : [];
                if (isset($a['save_as']) && preg_match(self::IDENT, (string) $a['save_as'])) {
                    $out['save_as'] = $a['save_as'];
                }
                break;
            case 'navigate':
                $url = (string) ($a['url'] ?? '');
                if (!str_starts_with($url, '/') || str_starts_with($url, '//')) {
                    return $fail('navigate takes a path on this site, like "/checkout/".');
                }
                $out['url'] = $url;
                break;
        }
        if (in_array($do, ['chat', 'answer', 'refresh'], true) && isset($a['target'])) {
            if (!preg_match(self::IDENT, (string) $a['target'])) {
                return $fail('target is the id of a block.');
            }
            $out['target'] = $a['target'];
        }
        if (isset($a['then'])) {
            $then = self::action($a['then'], "{$path}.then", $tools, $errors);
            if ($then) {
                $out['then'] = $then;
            }
        }
        return $out;
    }

    private static function scalarTree(array $a, int $depth = 0): array
    {
        $out = [];
        foreach (array_slice($a, 0, 20, true) as $k => $v) {
            if (is_scalar($v) || $v === null) {
                $out[(string) $k] = is_string($v) ? mb_substr($v, 0, 500) : $v;
            } elseif (is_array($v) && $depth < 3) {
                $out[(string) $k] = self::scalarTree($v, $depth + 1);
            }
        }
        return $out;
    }

    // ---- Prebuilt shapes --------------------------------------------------------------------

    /** Shapes to start from. Each is an ordinary spec; WPOS can change anything. */
    public static function presets(): array
    {
        return [
            'chat'      => ['label' => 'Chat', 'about' => 'A chat in the page (or floating with placement "floating").', 'needs' => []],
            'search'    => ['label' => 'AI search bar', 'about' => 'A search box: the assistant answers from your site, with sources, and you can keep chatting.', 'needs' => []],
            'quiz'      => ['label' => 'Product finder quiz', 'about' => 'A few questions, then a recommendation and matching products with Add to cart.', 'needs' => ['search_tool', 'add_tool?', 'add_args? (default {"id":"{item.id}","quantity":1})', 'cart_tool?', 'questions? [{var,label,options}]', 'item? field paths']],
            'concierge' => ['label' => 'Shopping concierge page', 'about' => 'Chat on one side, live product results and the cart on the other.', 'needs' => ['search_tool', 'add_tool?', 'cart_tool?']],
            'voice'     => ['label' => 'Voice concierge', 'about' => 'A big talk button: visitors ask out loud and hear the answer, with products and actions on screen. Needs voice switched on.', 'needs' => ['title?', 'label?']],
            'enquiry'   => ['label' => 'Guided enquiry', 'about' => 'Step-by-step questions, then the assistant prepares the enquiry for the visitor to send.', 'needs' => []],
        ];
    }

    /**
     * A preset as a spec. $p: agent, and for shop shapes search_tool (a results
     * tool taking "search"), add_tool (takes "id" and "quantity"), cart_tool;
     * questions for quiz/enquiry.
     */
    public static function preset(string $name, array $p): ?array
    {
        $search = $p['search_tool'] ?? null;
        $add = $p['add_tool'] ?? null;
        $cart = $p['cart_tool'] ?? null;
        $item = $p['item'] ?? ['title' => 'name', 'image' => 'images.0.src', 'price' => 'prices.price', 'currency' => 'prices.currency_prefix', 'url' => 'permalink', 'subtitle' => 'short_description'];
        $addArgs = is_array($p['add_args'] ?? null) ? $p['add_args'] : ['id' => '{item.id}', 'quantity' => 1];
        $addAction = $add ? [['label' => 'Add to cart', 'action' => ['do' => 'tool', 'tool' => $add, 'args' => $addArgs]]] : [];
        $results = static fn(string $q, string $id = 'products') => $search ? [
            'type' => 'results', 'id' => $id, 'tool' => $search, 'args' => ['search' => $q], 'layout' => 'cards', 'item' => $item,
            'price_minor_unit' => $p['price_minor_unit'] ?? 2, 'item_actions' => $addAction, 'limit' => 6, 'empty' => 'Nothing matches yet. Try other words.',
        ] : null;
        switch ($name) {
            case 'chat':
                return ['placement' => $p['placement'] ?? 'inline', 'root' => ['type' => 'chat', 'id' => 'main', 'height' => 560, 'greeting' => $p['greeting'] ?? 'Hi! How can I help?', 'suggestions' => $p['suggestions'] ?? []]];
            case 'search':
                return ['placement' => 'inline', 'values' => ['q' => ''], 'root' => ['type' => 'stack', 'style' => ['gap' => 3], 'children' => [
                    ['type' => 'search', 'var' => 'q', 'placeholder' => $p['placeholder'] ?? 'Ask anything about us…', 'button' => 'Ask', 'action' => ['do' => 'chat', 'prompt' => '{q}', 'target' => 'main']],
                    ['type' => 'chat', 'id' => 'main', 'height' => 420, 'show_when' => ['var' => 'q', 'not_empty' => true]],
                ]]];
            case 'quiz':
                $qs = $p['questions'] ?? [
                    ['var' => 'need', 'label' => 'What are you looking for?', 'options' => ['Safety', 'Lower bills', 'A new boiler', 'Not sure']],
                    ['var' => 'home', 'label' => 'What kind of home?', 'options' => ['Flat', 'Terraced', 'Semi-detached', 'Detached']],
                ];
                $steps = [];
                foreach ($qs as $q) {
                    $steps[] = ['type' => 'stack', 'style' => ['gap' => 3], 'children' => [
                        ['type' => 'heading', 'text' => $q['label'], 'level' => 2],
                        ['type' => 'choice', 'var' => $q['var'], 'options' => $q['options'], 'layout' => 'cards', 'then' => ['do' => 'next']],
                        ['type' => 'button', 'label' => 'Back', 'variant' => 'ghost', 'action' => ['do' => 'back'], 'show_when' => ['var' => 'step', 'in' => range(2, 20)]],
                    ]];
                }
                $summary = implode('. ', array_map(static fn($q) => $q['label'] . ' {' . $q['var'] . '}', $qs));
                $steps[] = ['type' => 'stack', 'style' => ['gap' => 3], 'children' => array_values(array_filter([
                    ['type' => 'heading', 'text' => $p['result_title'] ?? 'Our recommendation', 'level' => 2],
                    ['type' => 'answer', 'id' => 'rec', 'auto' => true, 'prompt' => ($p['result_prompt'] ?? 'Recommend what I should buy, in 3 short bullet points, using only products from your shop.') . ' My answers: ' . $summary . '.'],
                    $results('{' . $qs[0]['var'] . '}'),
                    $cart ? ['type' => 'cart', 'tool' => $cart, 'title' => 'Your cart'] : null,
                    ['type' => 'button', 'label' => 'Start again', 'variant' => 'ghost', 'action' => ['do' => 'reset']],
                ]))];
                return ['placement' => $p['placement'] ?? 'inline', 'values' => ['step' => 1], 'root' => ['type' => 'card', 'title' => $p['title'] ?? 'Find the right product', 'children' => [['type' => 'steps', 'progress' => true, 'children' => $steps]]]];
            case 'concierge':
                return ['placement' => 'page', 'values' => ['q' => ''], 'root' => ['type' => 'split', 'ratio' => '2:3', 'children' => [
                    ['type' => 'chat', 'id' => 'main', 'height' => 640, 'greeting' => $p['greeting'] ?? 'Tell me what you need and I will find it.', 'suggestions' => $p['suggestions'] ?? []],
                    ['type' => 'stack', 'style' => ['gap' => 3], 'children' => array_values(array_filter([
                        $search ? ['type' => 'search', 'var' => 'q', 'placeholder' => 'Search products…', 'button' => 'Search', 'action' => ['do' => 'refresh', 'target' => 'products']] : null,
                        $results('{q}'),
                        $cart ? ['type' => 'cart', 'tool' => $cart, 'title' => 'Your cart'] : null,
                    ]))],
                ]]];
            case 'voice':
                return ['placement' => $p['placement'] ?? 'inline', 'values' => new \stdClass(), 'root' => ['type' => 'card', 'children' => [
                    ['type' => 'heading', 'text' => $p['title'] ?? 'Ask us anything, out loud', 'level' => 2],
                    ['type' => 'text', 'text' => $p['text'] ?? 'Tap the circle and talk. You can interrupt any time, and everything also appears on screen.'],
                    ['type' => 'voice', 'label' => $p['label'] ?? 'Tap to talk'],
                ]]];
            case 'enquiry':
                return ['placement' => $p['placement'] ?? 'inline', 'values' => ['step' => 1], 'root' => ['type' => 'card', 'title' => $p['title'] ?? 'Tell us what you need', 'children' => [['type' => 'steps', 'progress' => true, 'children' => [
                    ['type' => 'stack', 'children' => [
                        ['type' => 'choice', 'var' => 'topic', 'label' => 'What is it about?', 'options' => $p['topics'] ?? ['A quote', 'A repair', 'A question'], 'layout' => 'chips', 'then' => ['do' => 'next']],
                    ]],
                    ['type' => 'stack', 'children' => [
                        ['type' => 'input', 'var' => 'details', 'label' => 'Tell us more', 'kind' => 'textarea', 'required' => true],
                        ['type' => 'input', 'var' => 'name', 'label' => 'Your name', 'required' => true],
                        ['type' => 'input', 'var' => 'email', 'label' => 'Email', 'kind' => 'email', 'required' => true],
                        ['type' => 'stack', 'direction' => 'row', 'children' => [
                            ['type' => 'button', 'label' => 'Back', 'variant' => 'ghost', 'action' => ['do' => 'back']],
                            ['type' => 'button', 'label' => 'Continue', 'action' => ['do' => 'next', 'require' => ['details', 'name', 'email']]],
                        ]],
                    ]],
                    ['type' => 'chat', 'id' => 'main', 'height' => 380, 'context' => 'Topic: {topic}. Name: {name}. Email: {email}. Details: {details}.',
                        'start' => 'Please prepare my enquiry for the team so I can check and send it.'],
                ]]]]];
        }
        return null;
    }
}
