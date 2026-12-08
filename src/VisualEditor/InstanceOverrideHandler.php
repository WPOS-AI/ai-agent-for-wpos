<?php
/**
 * Instance Override Handler
 *
 * Manages per-instance visual overrides stored in Elementor data.
 *
 * @package WPOS
 */

namespace WPOS\VisualEditor;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Document\NodeVersions;
use WPOS\Template\OutputEscaper;

/**
 * Handles instance-specific overrides for EWB widgets
 */
class InstanceOverrideHandler {

    /**
     * Override settings key in Elementor widget settings
     */
    private const OVERRIDE_KEY = 'ewb_visual_overrides';

    /**
     * Save override data for a widget instance
     *
     * @param int $postId The post/page ID
     * @param string $elementId The Elementor element ID
     * @param array $overrides Override data
     * @return bool Success status
     */
    public function saveOverride(int $postId, string $elementId, array $overrides): bool {
        // The write lands in this post's _elementor_data, so the caller must be
        // allowed to edit THIS post, whichever entry point reached here.
        if (!current_user_can('edit_post', $postId)) {
            return false;
        }

        // Get current Elementor data
        $elementorData = $this->getElementorData($postId);

        if ($elementorData === null) {
            return false;
        }

        // Find and update the element
        $updated = $this->updateElementOverrides($elementorData, $elementId, $overrides);

        if (!$updated) {
            return false;
        }

        // Save back to database
        return $this->saveElementorData($postId, $elementorData);
    }

    /**
     * Get overrides for a widget instance
     *
     * @param int $postId The post/page ID
     * @param string $elementId The Elementor element ID
     * @return array Override data
     */
    public function getOverrides(int $postId, string $elementId): array {
        $elementorData = $this->getElementorData($postId);

        if ($elementorData === null) {
            return [];
        }

        $element = $this->findElement($elementorData, $elementId);

        if (!$element || empty($element['settings'][self::OVERRIDE_KEY])) {
            return [];
        }

        return $element['settings'][self::OVERRIDE_KEY];
    }

    /**
     * Apply overrides to rendered output
     *
     * @param string $output Rendered HTML output
     * @param array $overrides Override data
     * @return string Modified output
     */
    public function applyOverrides(string $output, array $overrides): string {
        if (empty($overrides)) {
            return $output;
        }

        // Apply text overrides
        if (!empty($overrides['text']) && is_array($overrides['text'])) {
            $output = $this->applyTextOverrides($output, $overrides['text']);
        }

        // Apply style overrides
        if (!empty($overrides['styles']) && is_array($overrides['styles'])) {
            $output = $this->applyStyleOverrides($output, $overrides['styles']);
        }

        // Apply visibility overrides
        if (!empty($overrides['visibility']) && is_array($overrides['visibility'])) {
            $output = $this->applyVisibilityOverrides($output, $overrides['visibility']);
        }

        return $output;
    }

    /**
     * Clear overrides for a widget instance
     *
     * @param int $postId The post/page ID
     * @param string $elementId The Elementor element ID
     * @return bool Success status
     */
    public function clearOverrides(int $postId, string $elementId): bool {
        return $this->saveOverride($postId, $elementId, []);
    }

    /**
     * Get Elementor data for a post
     *
     * @param int $postId Post ID
     * @return array|null Elementor data or null
     */
    private function getElementorData(int $postId): ?array {
        $data = get_post_meta($postId, '_elementor_data', true);

        if (empty($data)) {
            return null;
        }

        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Save Elementor data for a post
     *
     * Written through Elementor's Document::save() so the safety floor holds
     * (spec 03 §4.4 rule 1): Elementor's revision, `elementor/document/after_save`
     * (page-cache purge, atomic CSS), the per-document CSS and element cache
     * drop, and the WPOS undo ledger (it records the `_elementor_data` meta
     * update Document::save_elements makes). Never update_post_meta.
     *
     * Document::save() is Elementor's own editor save, side effects included:
     * for a user without unfiltered_html it runs Utils::kses_post_deep over the
     * whole page, so markup wp_kses_post strips (scripts, iframes, forms) goes
     * from every widget, not only the one overridden, exactly as when that user
     * saves the page in Elementor (core/base/document.php:856-858, Elementor
     * 4.3.5); and save_elements regenerates post_content from the tree
     * (Plugin::$instance->db->save_plain_text, includes/db.php:225-242).
     *
     * Refused (false, nothing written) without Elementor's document API (the
     * handler is only hooked once Elementor is loaded, Plugin::init), when the
     * user cannot edit the document, and when the tree holds a node Elementor
     * cannot build: Document::get_elements_raw_data skips those, so saving
     * would silently delete them from the page.
     *
     * @param int $postId Post ID
     * @param array $data Elementor data
     * @return bool Success status
     */
    private function saveElementorData(int $postId, array $data): bool {
        if (!class_exists('\Elementor\Plugin') || !isset(\Elementor\Plugin::$instance->documents)) {
            return false;
        }
        // Documents_Manager::get( $post_id, false ): the post's document, uncached; false when the post
        // has no document type (core/documents-manager.php get, Elementor 2.0-4.3.5).
        $document = \Elementor\Plugin::$instance->documents->get($postId, false);
        if (!is_object($document) || !method_exists($document, 'save')) {
            return false;
        }
        // get_elements_raw_data drops every element create_element_instance() cannot build
        // (core/base/document.php, includes/managers/elements.php, Elementor 4.3.5).
        if ((new NodeVersions())->unknownIds($data) !== []) {
            return false;
        }

        try {
            // Document::save( [ 'elements' => … ] ): false when !is_editable_by_current_user(); else
            // save_elements (update_metadata, elementor/db/before_save -> revision), Post_CSS delete,
            // delete_cache, elementor/document/after_save (core/base/document.php save, Elementor 2.5-4.3.5).
            return $document->save(['elements' => $data]) !== false;
        } catch (\Throwable $e) {
            // get_elements_raw_data throws on a non-array element (core/base/document.php, Elementor 4.3.5).
            return false;
        }
    }

    /**
     * Find an element by ID in Elementor data (recursive)
     *
     * @param array $elements Elements array
     * @param string $elementId Element ID to find
     * @return array|null Element data or null
     */
    private function findElement(array $elements, string $elementId): ?array {
        foreach ($elements as $element) {
            if (isset($element['id']) && $element['id'] === $elementId) {
                return $element;
            }

            // Search in nested elements
            if (!empty($element['elements'])) {
                $found = $this->findElement($element['elements'], $elementId);
                if ($found) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * Update element overrides in Elementor data (recursive)
     *
     * @param array &$elements Elements array (by reference)
     * @param string $elementId Element ID to update
     * @param array $overrides Override data
     * @return bool Whether element was found and updated
     */
    private function updateElementOverrides(array &$elements, string $elementId, array $overrides): bool {
        foreach ($elements as &$element) {
            if (isset($element['id']) && $element['id'] === $elementId) {
                // Initialize settings if needed
                if (!isset($element['settings'])) {
                    $element['settings'] = [];
                }

                // Set or clear overrides
                if (empty($overrides)) {
                    unset($element['settings'][self::OVERRIDE_KEY]);
                } else {
                    $element['settings'][self::OVERRIDE_KEY] = $overrides;
                }

                return true;
            }

            // Search in nested elements
            if (!empty($element['elements'])) {
                if ($this->updateElementOverrides($element['elements'], $elementId, $overrides)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Apply text overrides to output
     *
     * @param string $output HTML output
     * @param array $textOverrides Text overrides by node ID
     * @return string Modified output
     */
    private function applyTextOverrides(string $output, array $textOverrides): string {
        foreach ($textOverrides as $nodeId => $text) {
            // Find element by data-ewb-node-id and replace its text content
            // A whole start tag, attribute values read as quoted strings (a `>`
            // inside one does not end the tag), carrying the node id as an attribute.
            $tag = '<[a-zA-Z][^\s\/>]*(?:\s+[^\s"\'>\/=]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?)*\s*>';
            $pattern = '/(' . $tag . ')([^<]*)(<\/)/';

            $output = preg_replace_callback($pattern, function ($matches) use ($text, $nodeId) {
                if (self::nodeIdOf($matches[1]) !== (string) $nodeId) {
                    return $matches[0];
                }
                return $matches[1] . esc_html(is_scalar($text) ? (string) $text : '') . $matches[3];
            }, $output) ?? $output;
        }

        return $output;
    }

    /**
     * The data-ewb-node-id of a start tag, read attribute by attribute (so the
     * text of another attribute's value never counts), or null.
     */
    private static function nodeIdOf(string $tag): ?string {
        preg_match_all('/\s+([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+)))?/', (string) preg_replace('/^<[^\s\/>]*/', '', $tag), $attributes, PREG_SET_ORDER);
        foreach ($attributes as $attribute) {
            if (strtolower($attribute[1]) === 'data-ewb-node-id') {
                return html_entity_decode(($attribute[2] ?? '') . ($attribute[3] ?? '') . ($attribute[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
        return null;
    }

    /**
     * Apply style overrides to output
     *
     * The overrides are page-editor input (ewb_visual_overrides, saved by
     * anyone who can edit the post) applied to the finished, already-escaped
     * HTML, so nothing here may reach the markup unescaped. Each override is
     * one declaration: a property name and a value that cannot end it (see
     * declaration()). The tag is changed through the HTML tag processor (see
     * addStyleToNode()): the values used to be concatenated into a
     * preg_replace() REPLACEMENT, where "$0" re-inserted the matched
     * style="…" quotes and all, ending the attribute and turning the rest of
     * the value into new attributes (onmouseover=…).
     *
     * @param string $output HTML output
     * @param array $styleOverrides Style overrides by node ID
     * @return string Modified output
     */
    private function applyStyleOverrides(string $output, array $styleOverrides): string {
        foreach ($styleOverrides as $nodeId => $styles) {
            if (!is_array($styles)) {
                continue;
            }

            $declarations = [];
            foreach ($styles as $property => $value) {
                $declaration = self::declaration((string) $property, $value);
                if ($declaration !== '') {
                    $declarations[] = $declaration;
                }
            }
            if ($declarations === []) {
                continue;
            }

            $output = $this->addStyleToNode($output, (string) $nodeId, implode(' ', $declarations));
        }

        return $output;
    }

    /**
     * Apply visibility overrides to output
     *
     * @param string $output HTML output
     * @param array $visibilityOverrides Visibility overrides by node ID
     * @return string Modified output
     */
    private function applyVisibilityOverrides(string $output, array $visibilityOverrides): string {
        foreach ($visibilityOverrides as $nodeId => $visible) {
            if ($visible) {
                continue; // Don't hide visible elements
            }

            $output = $this->addStyleToNode($output, (string) $nodeId, 'display: none;');
        }

        return $output;
    }

    /**
     * "property: value;" for one override, or '' when either part could do
     * more than set that one property: a property is a CSS identifier, and a
     * value may not hold `;` (a second declaration) and goes through the
     * stylesheet escaper (no `{`/`}`/`<`, no script URL, no expression()).
     *
     * @param mixed $value
     */
    private static function declaration(string $property, $value): string {
        if (!preg_match('/^-{0,2}[a-zA-Z][a-zA-Z0-9-]{0,63}$/', $property) || !is_scalar($value)) {
            return '';
        }
        $value = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (strpos($value, ';') !== false) {
            return '';
        }
        $value = trim(OutputEscaper::css($value));

        return $value === '' ? '' : strtolower($property) . ': ' . $value . ';';
    }

    /**
     * Append $declarations to the style of every element carrying
     * data-ewb-node-id="$nodeId" (adding a style attribute when it has none).
     *
     * Done with WordPress's HTML tag processor, which reads attributes the way
     * a browser does and escapes what it sets. Regex offsets could not: a tag
     * "ended" at a `>` inside another attribute's value, and `style=` matched
     * inside one (`title="a style="`), so the declarations landed in the
     * wrong attribute and the rest became live attributes (final review, P1).
     * Where the processor is not available (WordPress before 6.2) nothing is
     * applied: the widget renders without the override.
     */
    private function addStyleToNode(string $output, string $nodeId, string $declarations): string {
        if (!class_exists('WP_HTML_Tag_Processor') || stripos($output, 'data-ewb-node-id') === false) {
            return $output;
        }

        $tags = new \WP_HTML_Tag_Processor($output);
        while ($tags->next_tag()) {
            if ($tags->get_attribute('data-ewb-node-id') !== $nodeId) {
                continue;
            }
            $existing = $tags->get_attribute('style');
            $existing = is_string($existing) ? rtrim($existing) : '';
            $glue = $existing === '' ? '' : (substr($existing, -1) === ';' ? ' ' : '; ');
            $tags->set_attribute('style', $existing . $glue . $declarations);
        }

        return $tags->get_updated_html();
    }

    /**
     * Merge base output with instance overrides for rendering
     *
     * @param string $output Base rendered output
     * @param array $settings Widget settings (may contain overrides)
     * @return string Final output with overrides applied
     */
    public function mergeWithBase(string $output, array $settings): string {
        if (empty($settings[self::OVERRIDE_KEY])) {
            return $output;
        }

        return $this->applyOverrides($output, $settings[self::OVERRIDE_KEY]);
    }
}
