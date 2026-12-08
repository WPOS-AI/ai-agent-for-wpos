<?php
/**
 * Saying so when a page asks for a widget this install does not have.
 *
 * A WPOS widget can fail to reach the front end in two ways, and only one of
 * them can speak for itself. If the widget IS registered and its template
 * throws, `WidgetBase::renderError()` runs and leaves a comment saying what
 * broke. If the widget is NOT registered — the row is `is_active = 0`, or the
 * migration brought the page across and not the widget — Elementor never
 * builds the element at all: it looks the type up, gets null, and skips it
 * without a warning. The page then renders its containers and nothing inside
 * them.
 *
 * That is indistinguishable, from the browser, from a page whose content was
 * lost, and it is what makes "the site migrated but the page is empty" so hard
 * to place. So the data is checked before it renders and every `ewb_*` type in
 * it that this install cannot build is named in an HTML comment and in the
 * error log — invisible to a visitor, immediate to anyone looking.
 *
 * The V4 generation is stored differently and is covered too: an atomic
 * widget is `widgetType: "ewb-<name>"`, a compound parent or one of its rows
 * is `elType: "ewb-<name>"` / `elType: "ewb-<name>--<repeater>-item"` with no
 * widgetType at all, and Elementor looks the two up in different managers.
 * The reasons a V4 element can be missing are also more: the atomic path
 * switched off, Elementor's atomic module off, the compile failing, or the
 * widget compiled to the other kind since the page was saved.
 *
 * The two filters are used rather than one because the FIRST is where the
 * element tree is available already decoded (no second JSON parse) and the
 * SECOND is where there is a string to append to. Echoing from the first would
 * put the comment before the content it describes, or inside whatever buffer
 * Elementor happens to be filling.
 *
 * @package WPOS
 */

namespace WPOS\Elementor;

use WPOS\Core\Plugin;
use WPOS\Database\WidgetRepository;
use WPOS\Widget\Atomic;

if (!defined('ABSPATH')) {
    exit;
}

class MissingWidgetNotice {

    /** Types found in the tree that this install cannot build, type => reason. */
    private static array $pending = [];

    /** Types already logged this request, so a page using one widget ten times
     *  writes one line rather than ten. */
    private static array $logged = [];

    /**
     * Hook up, front end only.
     *
     * The editor has its own reporting for an unbuildable element and does not
     * need a comment in its preview iframe.
     */
    public static function register(): void {
        add_filter('elementor/frontend/builder_content_data', [self::class, 'inspect'], 10, 2);
        add_filter('elementor/frontend/the_content', [self::class, 'appendNotice'], 999);
    }

    /**
     * Walk the element tree, note every `ewb_*` type Elementor cannot build.
     *
     * A pass-through filter — `$data` is returned exactly as it arrived. The
     * walk is over an array Elementor has already decoded for its own use, so
     * this costs a tree traversal and no parsing.
     *
     * @param mixed $data    element tree.
     * @param int   $post_id post being rendered.
     * @return mixed the same `$data`.
     */
    public static function inspect($data, $post_id = 0) {
        /* THE EDITOR PREVIEW IS A FRONT-END REQUEST. It loads the page over
           `?elementor-preview=`, so `is_admin()` is false there and the guard
           that registered this filter let it through — while the editor
           reports an unbuildable element itself, in the panel, where it can be
           acted on. Asked here rather than at registration because Elementor's
           preview object is not reliably built that early. */
        if (self::inEditorPreview()) {
            return $data;
        }

        if (is_array($data)) {
            self::walk($data);
        }
        return $data;
    }

    /** True inside the Elementor editor's preview iframe. */
    private static function inEditorPreview(): bool {
        if (!class_exists('\Elementor\Plugin')) {
            return false;
        }

        $elementor = \Elementor\Plugin::$instance ?? null;
        if (!$elementor || !isset($elementor->preview)) {
            return false;
        }

        return method_exists($elementor->preview, 'is_preview_mode')
            && $elementor->preview->is_preview_mode();
    }

    /**
     * @param array $elements one level of the tree.
     */
    private static function walk(array $elements): void {
        foreach (self::findTypes($elements) as $type => $form) {
            if (isset(self::$pending[$type])) {
                continue;
            }

            $reason = self::whyUnavailable($type, $form);
            if ($reason !== null) {
                self::$pending[$type] = $reason;
            }
        }
    }

    /**
     * Every WPOS type in the tree, with the form it is stored in — which
     * decides where Elementor will look it up (see whyUnavailable()):
     *
     *   'classic'  widgetType `ewb_<name>`                       widgets_manager
     *   'widget'   widgetType `ewb-<name>` (an atomic widget)     widgets_manager
     *   'element'  elType `ewb-<name>` or `ewb-<name>--<r>-item`  elements_manager
     *              (a compound parent or one of its rows; no widgetType)
     *
     * A pure walk over an already-decoded tree: no Elementor, no database.
     *
     * @param array $elements one level of the tree.
     * @return array<string,string> type => form, first occurrence wins.
     */
    public static function findTypes(array $elements): array {
        $found = [];

        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }

            $elType     = isset($element['elType']) ? (string) $element['elType'] : '';
            $widgetType = isset($element['widgetType']) ? (string) $element['widgetType'] : '';

            if ($widgetType !== '' && strpos($widgetType, 'ewb_') === 0) {
                $found[$widgetType] = $found[$widgetType] ?? 'classic';
            } elseif ($widgetType !== '' && strpos($widgetType, 'ewb-') === 0) {
                $found[$widgetType] = $found[$widgetType] ?? 'widget';
            } elseif ($elType !== '' && strpos($elType, 'ewb-') === 0) {
                $found[$elType] = $found[$elType] ?? 'element';
            }

            if (!empty($element['elements']) && is_array($element['elements'])) {
                foreach (self::findTypes($element['elements']) as $type => $form) {
                    $found[$type] = $found[$type] ?? $form;
                }
            }
        }

        return $found;
    }

    /**
     * The WPOS widget name a stored type belongs to: `ewb_faq_list` and
     * `ewb-faq-list` are both `faq_list`, and so is the compound row
     * `ewb-faq-list--items-item`. Only snake_case names compile to V4 types
     * (see AtomicCompiler::isCanonicalName()), so `-` back to `_` is exact.
     */
    public static function widgetNameFor(string $type): string {
        if (strpos($type, 'ewb_') === 0) {
            return substr($type, 4);
        }

        $parent = (string) preg_replace('/--.*$/', '', $type);

        return str_replace('-', '_', substr($parent, 4));
    }

    /**
     * Why this install cannot build `$type`, or null if it can.
     *
     * Elementor's own registry is the authority on buildability — it is what
     * the renderer is about to consult — and the widgets table is then asked
     * only to tell the interesting failures apart, because the operator's
     * next action is different for each: a deactivated widget is switched back
     * on, a missing one has to be brought over from the source, a V4 element
     * that is not compiled or not switched on is a WPOS setting.
     *
     * @param string $form see findTypes().
     * @return string|null
     */
    private static function whyUnavailable(string $type, string $form): ?string {
        if (!class_exists('\Elementor\Plugin')) {
            return null;
        }

        if ($form === 'element') {
            $manager = \Elementor\Plugin::$instance->elements_manager ?? null;
            if (!$manager || !method_exists($manager, 'get_element_types')) {
                return null;
            }
            $registered = $manager->get_element_types($type) !== null;
        } else {
            $manager = \Elementor\Plugin::$instance->widgets_manager ?? null;
            if (!$manager || !method_exists($manager, 'get_widget_types')) {
                return null;
            }
            $registered = $manager->get_widget_types($type) !== null;
        }

        if ($registered) {
            return null; // Registered. It will render, or report its own error.
        }

        return self::explain($type, $form);
    }

    /**
     * The reason for an unregistered `$type`, worded for the operator.
     *
     * @param string        $form   see findTypes().
     * @param callable|null $lookup (string $name): ?WidgetDefinition — the
     *                              widget table; defaults to the repository.
     */
    public static function explain(string $type, string $form, ?callable $lookup = null): string {
        $name = self::widgetNameFor($type);

        try {
            $definition = $lookup !== null
                ? $lookup($name)
                : Plugin::instance()->get(WidgetRepository::class)->findByName($name);
        } catch (\Throwable $e) {
            return 'this install cannot build it and the widget table could not be read';
        }

        if ($definition === null) {
            return 'no widget named `' . $name . '` exists on this site — the page was copied here but the widget was not';
        }

        if (method_exists($definition, 'isActive') && !$definition->isActive()) {
            return 'widget `' . $name . '` exists but is deactivated (is_active = 0), so it is never registered with Elementor';
        }

        if ($form === 'classic') {
            return 'widget `' . $name . '` exists and is active but failed to register — see the PHP error log';
        }

        /* A V4 element of an active widget. In order of what the operator can
           act on: the switch, Elementor, then what the compile recorded. */
        $availability = Atomic::registry()->availability();
        if (!$availability['available']) {
            return 'widget `' . $name . '` exists and is active, but its V4 element `' . $type . '` is not registered: '
                . implode(' ', $availability['reasons']);
        }

        $entry = Atomic::registry()->manifest()[$name] ?? null;
        if (is_array($entry) && !empty($entry['ok'])) {
            $kind = (string) ($entry['kind'] ?? 'widget');
            if (($form === 'widget' && $kind !== 'widget') || ($form === 'element' && $kind !== 'compound')) {
                return 'widget `' . $name . '` is now compiled as ' . ($kind === 'compound' ? 'a compound element' : 'a plain widget')
                    . ', but this page holds `' . $type . '` as ' . ($form === 'element' ? 'an element' : 'a widget')
                    . ' — saved before the widget changed shape. Elementor will drop it from the page on its next save; restore the widget\'s previous form or place the element again';
            }
            if ($form === 'element' && $kind === 'compound' && ($entry['child']['type'] ?? null) !== $type && $type !== (string) ($entry['type'] ?? '')) {
                return 'widget `' . $name . '` now compiles its rows as `' . (string) ($entry['child']['type'] ?? '') . '`, but this page holds `' . $type . '` — saved before the repeater changed. Elementor will drop it from the page on its next save';
            }
            return 'widget `' . $name . '` exists, is active and is compiled, but its V4 element `' . $type . '` failed to register — see the PHP error log';
        }

        if (is_array($entry)) {
            $reasons = (array) ($entry['stale_reasons'] ?? $entry['reasons'] ?? []);
            return 'widget `' . $name . '` exists and is active, but its V4 element `' . $type . '` does not compile'
                . ($reasons === [] ? '' : ': ' . implode(' ', $reasons));
        }

        return 'widget `' . $name . '` exists and is active, but its V4 element `' . $type . '` has not been compiled yet — it compiles on the next editor or front-end load, or with `wp wpos-atomic recompile`';
    }

    /**
     * Append one comment per unbuildable type to the rendered content.
     *
     * @param string $content rendered Elementor content.
     * @return string
     */
    public static function appendNotice($content) {
        if (empty(self::$pending) || !is_string($content)) {
            return $content;
        }

        /* Only to someone who can act on it — see RenderDiagnostics. A visitor
           reading view-source has no use for a widget slug and the state of an
           `is_active` column. */
        $tellTheReader = RenderDiagnostics::operatorIsLooking();

        foreach (self::$pending as $type => $reason) {
            if ($tellTheReader) {
                $safe = str_replace(['-->', '<!--'], ['-- >', '<!-- '], $reason);

                $content .= sprintf(
                    "\n<!-- WPOS: this page uses `%s`, which did not render: %s -->\n",
                    esc_html($type),
                    esc_html($safe)
                );
            }

            /* Throttled to once an hour for this type. A widget the migration
               did not bring across stays missing until somebody fixes it, and
               a line per page view until then is a log nobody can read. */
            if (RenderDiagnostics::shouldLog('missing:' . $type)) {
                \error_log(sprintf('WPOS: "%s" did not render: %s', $type, $reason));
            }
        }

        self::$pending = [];

        return $content;
    }
}
