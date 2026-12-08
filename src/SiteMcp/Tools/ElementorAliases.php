<?php
/**
 * The legacy Elementor tools as aliases of the engine (spec/elementor-engine/09 §3).
 *
 * The old names and descriptions stay on BuilderTools (elementor_get_page_elements,
 * elementor_add_element, elementor_remove_element, elementor_clear_page,
 * wp_convert_page_to_elementor) and ElementorAbilityTools (the elementor_* V4
 * wrappers); their bodies call here. Each alias runs the matching el_* tool
 * (or el_ability) through Engine::run, under that tool's scope (06 §3) and as
 * the site-MCP run-as user (RestBridge::runUserId, as ElementorEngineTools
 * does), and adds the warning el_deprecated naming the replacement to the
 * result's `warnings`. The result is otherwise the engine's: the el_* tool's
 * output shape, not the old one. An engine refusal is the same isError result
 * with the 07 envelope that the el_* tools give.
 *
 * The input mappings are pure static helpers so they are unit-tested without
 * WordPress (tests/Unit/SiteMcp/ElementorAliasesTest.php).
 *
 * This class has no #[McpTool] attributes, so tool discovery over this
 * directory ignores it.
 *
 * @package WPOS\SiteMcp\Tools
 */

namespace WPOS\SiteMcp\Tools;

defined('ABSPATH') || exit;

use Mcp\Schema\Result\CallToolResult;
use WPOS\Elementor\PageHelper;
use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Document\DocumentRef;
use WPOS\ElementorEngine\Document\DocumentResolver;
use WPOS\ElementorEngine\Driver\V4\AbilityLadder;
use WPOS\ElementorEngine\Driver\V4\V4Driver;
use WPOS\ElementorEngine\Engine;
use WPOS\ElementorEngine\EngineError;
use WPOS\ElementorEngine\Result;
use WPOS\SiteMcp\RequestContext;
use WPOS\SiteMcp\RestBridge;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught and returned as JSON data, never printed as HTML.

final class ElementorAliases
{
    /** Alias => the replacement its el_deprecated warning names (09 §3). */
    public const REPLACEMENTS = [
        // BuilderTools (legacy element tree).
        'elementor_get_page_elements' => 'el_get',
        'elementor_add_element' => 'el_apply',
        'elementor_remove_element' => 'el_apply',
        'elementor_clear_page' => 'el_push',
        'wp_convert_page_to_elementor' => 'el_apply',
        // ElementorAbilityTools (V4 ability wrappers).
        'elementor_capabilities' => 'el_status',
        'elementor_list_widget_schemas' => 'el_widgets',
        'elementor_get_widget_schema' => 'el_schema',
        'elementor_read_resource' => 'el_kit_get',
        'elementor_get_page_structure' => 'el_get',
        'elementor_build_composition' => 'el_build',
        'elementor_manage_elements' => 'el_apply',
        'elementor_manage_classes' => 'el_kit',
        'elementor_reorder_classes' => 'el_kit',
        'elementor_manage_variables' => 'el_kit',
        'elementor_manage_default_styles' => 'el_kit',
        'elementor_get_default_styles' => 'el_kit_get',
        'elementor_list_components' => 'el_ability',
        'elementor_manage_component' => 'el_ability',
        'elementor_update_page_settings' => 'el_settings',
        'elementor_publish_document' => 'el_publish',
        'elementor_create_preview_link' => 'el_preview',
        'elementor_list_assets' => 'el_ability',
    ];

    /** The layout widget_type values elementor_add_element builds without a widget. */
    public const LAYOUT_TYPES = ['container', 'section'];

    /** Refs the add alias puts on the nodes it inserts, so the result's refs name their ids. */
    public const REF_ELEMENT = 'element';
    public const REF_CONTAINER = 'container';

    // ------------------------------------------------------------ running

    /**
     * Run one el_* tool for an alias.
     *
     * @param array<string,mixed> $input the el_* tool input
     * @return array<string,mixed>|CallToolResult
     */
    public static function run(string $alias, string $tool, array $input)
    {
        return self::runWith($alias, $tool, $input, static fn (Engine $engine): array => $engine->run($tool, $input));
    }

    /**
     * Run $body (one or more engine calls) under $tool's scope, as the
     * run-as user; add el_deprecated to its result.
     *
     * @param array<string,mixed> $scopeInput the input the scope is derived from (el_ability: the ability id)
     * @param \Closure(Engine): array<string,mixed> $body
     * @return array<string,mixed>|CallToolResult
     */
    public static function runWith(string $alias, string $tool, array $scopeInput, \Closure $body)
    {
        RequestContext::requireScope(ElementorEngineTools::scopeFor($tool, $scopeInput), $alias);

        $previous = get_current_user_id();
        $runAs = RestBridge::runUserId();
        if ($runAs > 0 && $runAs !== $previous) {
            wp_set_current_user($runAs);
        }
        try {
            return self::deprecate($body(new Engine()), $alias);
        } catch (EngineError $e) {
            return ElementorEngineTools::errorResult($e);
        } finally {
            if ($runAs > 0 && $runAs !== $previous) {
                wp_set_current_user($previous);
            }
        }
    }

    /**
     * $result with the el_deprecated warning (07) appended to its warnings.
     *
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    public static function deprecate(array $result, string $alias): array
    {
        $warnings = isset($result['warnings']) && is_array($result['warnings']) ? array_values($result['warnings']) : [];
        $warnings[] = self::warning($alias);
        $result['warnings'] = $warnings;
        return $result;
    }

    /** @return array{code:string,message:string} */
    public static function warning(string $alias): array
    {
        return Result::warning(ErrorCodes::EL_DEPRECATED, [
            'tool' => $alias,
            'replacement' => self::REPLACEMENTS[$alias] ?? 'the el_* tools',
        ]);
    }

    // ------------------------------------------------- legacy element tree

    /** elementor_get_page_elements → el_get view tree (09 §3). */
    public static function getPageElements(int $pageId, bool $flat, bool $includeSettings)
    {
        return self::run('elementor_get_page_elements', 'el_get', self::getPageElementsInput($pageId, $flat, $includeSettings));
    }

    /**
     * el_get input for elementor_get_page_elements: view tree; flat (a list
     * with depths) is the engine's outline; include_settings false keeps only
     * a node key (isInner), which drops every setting (01 §6 `fields`).
     *
     * @return array<string,mixed>
     */
    public static function getPageElementsInput(int $pageId, bool $flat, bool $includeSettings): array
    {
        $in = ['post_id' => $pageId, 'view' => $flat ? 'outline' : 'tree'];
        if (!$flat && !$includeSettings) {
            $in['fields'] = ['isInner'];
        }
        return $in;
    }

    /**
     * elementor_add_element → el_apply with one add at the end of the document
     * (09 §3): the widget in a container (section > column when containers
     * are off), or the empty layout element for widget_type container/section.
     * A non-Elementor post is converted first (convert op) when convert is
     * true, or when it has nothing a conversion could hide (P0-3).
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>|CallToolResult
     */
    public static function addElement(int $pageId, string $widgetType, array $settings, bool $convert)
    {
        $type = self::normalizeWidgetType($widgetType);
        $isLayout = in_array($type, self::LAYOUT_TYPES, true);

        return self::runWith('elementor_add_element', 'el_apply', ['post_id' => $pageId], static function (Engine $engine) use ($pageId, $type, $isLayout, $settings, $convert): array {
            $doc = self::resolveForWrite($engine, $pageId);
            $needsConvert = $doc !== null && !$doc->isElementor;
            if ($needsConvert && !$convert && PageHelper::conversionRequiredError($doc->postId) !== null) {
                throw new EngineError(ErrorCodes::EL_NOT_ELEMENTOR, ['post_id' => $doc->postId], sprintf(
                    'Post %d is not an Elementor document and has content that adding elements would hide. Repeat elementor_add_element with convert: true (its content is carried over), or convert it first with wp_convert_page_to_elementor. Nothing was changed.',
                    $doc->postId
                ));
            }
            // PageHelper::wrapInLayout: a container when Elementor's container experiment is on (Elementor
            // 3.6+; registered in core/experiments/manager.php, element includes/elements/container.php, Elementor
            // 4.3.5), else section > column (includes/elements/section.php, column.php); the ids it mints are dropped so the engine mints them.
            $node = $isLayout
                ? self::withRef(self::stripIds(PageHelper::wrapInLayout([], $settings)), self::REF_CONTAINER)
                : self::withRef(self::stripIds(PageHelper::wrapInLayout([self::widgetNode($type, $settings)])), self::REF_CONTAINER);

            return $engine->run('el_apply', ['post_id' => $pageId, 'ops' => self::addOps($node, $needsConvert)]);
        });
    }

    /**
     * The el_apply ops of elementor_add_element: an optional convert, then one add at the root's end.
     *
     * @param array<string,mixed> $node
     * @return list<array<string,mixed>>
     */
    public static function addOps(array $node, bool $convert): array
    {
        $ops = [];
        if ($convert) {
            $ops[] = ['op' => 'convert', 'from' => 'content'];
        }
        $ops[] = ['op' => 'add', 'parent' => null, 'position' => 'last', 'node' => $node];
        return $ops;
    }

    /**
     * The widget node elementor_add_element inserts: the legacy defaults (zero
     * _margin/_padding) under the caller's settings, no id (the engine mints
     * it), ref "element".
     *
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    public static function widgetNode(string $type, array $settings): array
    {
        $zero = ['unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0', 'isLinked' => true];
        return [
            'ref' => self::REF_ELEMENT,
            'elType' => 'widget',
            'widgetType' => $type,
            'settings' => array_merge(['_margin' => $zero, '_padding' => $zero], $settings),
            'elements' => [],
        ];
    }

    /** The legacy widget_type normalisation: ewb-foo-bar → ewb_foo_bar (WPOS widgets). */
    public static function normalizeWidgetType(string $widgetType): string
    {
        $widgetType = trim($widgetType);
        if (strpos($widgetType, 'ewb-') === 0) {
            $widgetType = 'ewb_' . substr($widgetType, 4);
        }
        if (strpos($widgetType, 'ewb_') === 0) {
            $widgetType = str_replace('-', '_', $widgetType);
        }
        return $widgetType;
    }

    /**
     * $node and its descendants without `id` keys.
     *
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    public static function stripIds(array $node): array
    {
        unset($node['id']);
        if (isset($node['elements']) && is_array($node['elements'])) {
            $node['elements'] = array_map(static fn ($child) => is_array($child) ? self::stripIds($child) : $child, $node['elements']);
        }
        return $node;
    }

    /**
     * @param array<string,mixed> $node
     * @return array<string,mixed>
     */
    private static function withRef(array $node, string $ref): array
    {
        return ['ref' => $ref] + $node;
    }

    /** elementor_remove_element → el_apply remove (09 §3). */
    public static function removeElement(int $pageId, string $elementId)
    {
        return self::run('elementor_remove_element', 'el_apply', self::removeElementInput($pageId, $elementId));
    }

    /** @return array<string,mixed> */
    public static function removeElementInput(int $pageId, string $elementId): array
    {
        return ['post_id' => $pageId, 'ops' => [['op' => 'remove', 'id' => $elementId]]];
    }

    /**
     * elementor_clear_page → el_push with no elements, guarded by the
     * base_hash of a read just before (09 §3; el_build replace_children
     * cannot carry empty content, el_push can).
     *
     * A publish/private page whose live tree has elements is refused
     * (el_invalid_input, nothing changed). Its draft cannot be emptied:
     * Elementor shows the live elements for an autosave without elements
     * (Document::get_elements_data, Elementor 4.3.5
     * core/base/document.php:1139-1167). Emptying the live page instead would
     * blank the public page, and the rebuild that usually follows
     * (elementor_add_element) writes to the draft, so the public page would
     * stay blank until someone publishes (03 §4.4 rule 3: no live write the
     * caller did not ask for). The refusal names the explicit ways: rebuild in
     * the draft with el_push and the new elements, then el_publish; or empty
     * the live page on purpose with el_push target "live". Every other page
     * is emptied where the engine edits it (its draft, or the main post).
     */
    public static function clearPage(int $pageId)
    {
        return self::runWith('elementor_clear_page', 'el_push', ['post_id' => $pageId, 'elements' => []], static function (Engine $engine) use ($pageId): array {
            $read = $engine->run('el_get', ['post_id' => $pageId, 'view' => 'outline']);
            $document = is_array($read['document'] ?? null) ? $read['document'] : [];
            $liveCount = null;
            if (self::clearNeedsLiveCount($document)) {
                $live = $engine->run('el_get', ['post_id' => $pageId, 'view' => 'outline', 'source' => 'live']);
                $liveCount = (int) ($live['document']['element_count'] ?? 0);
            }
            if (self::clearHidesLive($document, $liveCount)) {
                throw EngineError::invalidInput(sprintf(
                    'Page %d is published (or private) and its live page has elements. Its draft cannot be emptied (Elementor would show the live elements), and emptying the live page would blank the public page while the rebuild goes to the draft. To rebuild it, send the whole new layout to the draft with el_push (elements, base_hash from el_get), then el_publish; to empty the public page now, use el_push with elements [] and target "live". Nothing was changed',
                    $pageId
                ), ['post_id' => $pageId]);
            }
            return $engine->run('el_push', self::clearPageInput($pageId, (string) ($document['base_hash'] ?? '')));
        });
    }

    /** @return array<string,mixed> */
    public static function clearPageInput(int $pageId, string $baseHash): array
    {
        return ['post_id' => $pageId, 'elements' => [], 'base_hash' => $baseHash];
    }

    /**
     * Whether clearing the page read as $document is refused: a
     * publish/private document (edited in its draft, 01 §4.1) whose live
     * tree has elements. $liveCount is the live element_count when the read
     * came from the draft (null: the read was the live tree itself).
     *
     * @param array<string,mixed> $document el_get's document
     */
    public static function clearHidesLive(array $document, ?int $liveCount): bool
    {
        if (!in_array($document['status'] ?? null, DocumentResolver::DRAFT_STATUSES, true)) {
            return false;
        }
        return ($liveCount ?? (int) ($document['element_count'] ?? 0)) > 0;
    }

    /**
     * Whether clearHidesLive() needs the live element_count from a second read:
     * a publish/private document read from its draft.
     *
     * @param array<string,mixed> $document el_get's document
     */
    public static function clearNeedsLiveCount(array $document): bool
    {
        return in_array($document['status'] ?? null, DocumentResolver::DRAFT_STATUSES, true)
            && ($document['source'] ?? null) === DocumentRef::SOURCE_DRAFT;
    }

    /** wp_convert_page_to_elementor → el_apply convert (09 §3); an Elementor document is a noop. */
    public static function convertToElementor(int $postId)
    {
        $input = self::convertInput($postId);
        return self::runWith('wp_convert_page_to_elementor', 'el_apply', $input, static function (Engine $engine) use ($input): array {
            return $engine->run('el_apply', $input);
        });
    }

    /** @return array<string,mixed> */
    public static function convertInput(int $postId): array
    {
        return ['post_id' => $postId, 'ops' => [['op' => 'convert', 'from' => 'content']]];
    }

    /**
     * The document as a converting write sees it, or null while Elementor is
     * inactive (the engine's own call then refuses el_elementor_inactive).
     */
    private static function resolveForWrite(Engine $engine, int $postId): ?DocumentRef
    {
        if (!$engine->elementorActive()) {
            return null;
        }
        return (new DocumentResolver())->resolve($postId, DocumentResolver::INTENT_WRITE, 'auto', true);
    }

    // --------------------------------------------------- V4 ability wrappers

    /**
     * The engine call behind each elementor_* V4 wrapper (09 §3): the matching
     * el_* tool where one does the same job with the engine's draft model and
     * guards (el_status, el_build, el_settings, el_publish, el_preview), else
     * el_ability with the ability input the wrapper always sent (nulls
     * omitted, as Abilities::elementor did).
     *
     * @param array<string,mixed> $args the wrapper's arguments by parameter name
     * @param (callable(string): bool)|null $has whether Elementor's registry has an ability id
     *        (picks get-widget-schemas or get-widget-schema; null = neither new id, the 4.3 call)
     * @return array{0:string,1:array<string,mixed>} [el tool, input]
     */
    public static function v4Call(string $alias, array $args, ?callable $has = null): array
    {
        $ability = static function (string $id, array $input): array {
            return ['el_ability', ['ability' => $id, 'input' => array_filter($input, static fn ($v): bool => $v !== null)]];
        };

        switch ($alias) {
            case 'elementor_capabilities':
                return ['el_status', []];

            case 'elementor_list_widget_schemas':
                return $ability('elementor/list-widget-schemas', ['summary' => (bool) ($args['summary'] ?? true)]);

            case 'elementor_get_widget_schema':
                // Elementor 4.4 renamed the ability and takes a list (V4Driver::widgetSchemaCall()).
                [$id, $input] = V4Driver::widgetSchemaCall((string) ($args['widget_type'] ?? ''), $has ?? static fn (): bool => false);
                return $ability($id, $input);

            case 'elementor_read_resource':
                $uri = isset($args['uri']) ? trim((string) $args['uri']) : '';
                return $uri === '' ? $ability('elementor/list-resources', []) : $ability('elementor/read-resource', ['uri' => $uri]);

            case 'elementor_get_page_structure':
                return $ability('elementor/get-page-structure', [
                    'post_id' => (int) ($args['post_id'] ?? 0),
                    'element_id' => $args['element_id'] ?? null,
                    'include_content' => !empty($args['include_content']) ? true : null,
                ]);

            case 'elementor_build_composition':
                $in = [
                    'post_id' => (int) ($args['post_id'] ?? 0),
                    'format' => 'xml',
                    'content' => (string) ($args['xml_structure'] ?? ''),
                ];
                $extras = array_filter([
                    'element_config' => $args['element_config'] ?? null,
                    'style' => $args['style'] ?? null,
                    'classes' => $args['classes'] ?? null,
                    'interactions' => $args['interactions'] ?? null,
                ], static fn ($v): bool => $v !== null);
                if ($extras !== []) {
                    $in['extras'] = $extras;
                }
                if (isset($args['parent_id']) && $args['parent_id'] !== '') {
                    $in['parent'] = (string) $args['parent_id'];
                }
                $in['mode'] = (string) ($args['mode'] ?? 'append');
                if (!empty($args['dry_run'])) {
                    $in['dry_run'] = true;
                }
                return ['el_build', $in];

            case 'elementor_manage_elements':
                return $ability('elementor/manage-elements', [
                    'post_id' => (int) ($args['post_id'] ?? 0),
                    'operations' => array_values((array) ($args['operations'] ?? [])),
                ]);

            case 'elementor_manage_classes':
                return $ability('elementor/manage-classes', ['operations' => array_values((array) ($args['operations'] ?? []))]);

            case 'elementor_reorder_classes':
                return $ability('elementor/reorder-classes', [
                    'moves' => isset($args['moves']) ? array_values((array) $args['moves']) : null,
                    'order' => isset($args['order']) ? array_values((array) $args['order']) : null,
                ]);

            case 'elementor_manage_variables':
                return $ability('elementor/manage-global-variable', ['operations' => array_values((array) ($args['operations'] ?? []))]);

            case 'elementor_manage_default_styles':
                return $ability('elementor/manage-default-styles', ['operations' => array_values((array) ($args['operations'] ?? []))]);

            case 'elementor_get_default_styles':
                return $ability('elementor/get-default-styles', ['tag' => (string) ($args['tag'] ?? '')]);

            case 'elementor_list_components':
                return $ability('elementor/list-components', [
                    'component_ids' => isset($args['component_ids']) ? array_values((array) $args['component_ids']) : null,
                ]);

            case 'elementor_manage_component':
                $listOf = static fn (string $k) => isset($args[$k]) ? array_values((array) $args[$k]) : null;
                return $ability('elementor/manage-component', [
                    'action' => (string) ($args['action'] ?? ''),
                    'title' => $args['title'] ?? null,
                    'xml_structure' => $args['xml_structure'] ?? null,
                    'element_config' => $args['element_config'] ?? null,
                    'style' => $args['style'] ?? null,
                    'classes' => $args['classes'] ?? null,
                    'overridable_props' => $args['overridable_props'] ?? null,
                    'source_post_id' => $args['source_post_id'] ?? null,
                    'element_id' => $args['element_id'] ?? null,
                    'component_id' => $args['component_id'] ?? null,
                    'component_ids' => $listOf('component_ids'),
                    'publish_status' => $args['publish_status'] ?? null,
                ]);

            case 'elementor_update_page_settings':
                return ['el_settings', ['post_id' => (int) ($args['post_id'] ?? 0), 'settings' => (array) ($args['settings'] ?? [])]];

            case 'elementor_publish_document':
                // Elementor's publish-document also makes a draft page public.
                return ['el_publish', ['post_id' => (int) ($args['post_id'] ?? 0), 'status' => 'publish']];

            case 'elementor_create_preview_link':
                return ['el_preview', ['post_id' => (int) ($args['post_id'] ?? 0)]];

            case 'elementor_list_assets':
                return $ability('elementor/list-assets', [
                    'search' => $args['search'] ?? null,
                    'type' => (string) ($args['type'] ?? 'all'),
                    'page' => (int) ($args['page'] ?? 1),
                    'per_page' => (int) ($args['per_page'] ?? 20),
                ]);
        }

        throw new \InvalidArgumentException("not a V4 wrapper alias: {$alias}");
    }

    /**
     * Run a V4 wrapper.
     *
     * @param array<string,mixed> $args
     * @return array<string,mixed>|CallToolResult
     */
    public static function v4(string $alias, array $args)
    {
        if ($alias === 'elementor_get_widget_schema') {
            $ladder = new AbilityLadder();
            [$tool, $input] = self::v4Call($alias, $args, static fn (string $id): bool => $ladder->has($id));
            // The wrapper always answered one schema: get-widget-schemas' {schemas, errors} is
            // reduced to the type's schema, or its error (V4Driver::singleWidgetSchema()).
            $type = (string) ($args['widget_type'] ?? '');
            return self::runWith($alias, $tool, $input, static function (Engine $engine) use ($tool, $input, $type): array {
                $out = $engine->run($tool, $input);
                $out['result'] = V4Driver::singleWidgetSchema((string) $input['ability'], $type, $out['result'] ?? null);
                return $out;
            });
        }
        [$tool, $input] = self::v4Call($alias, $args);
        return self::run($alias, $tool, $input);
    }
}
// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
