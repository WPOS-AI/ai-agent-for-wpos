<?php
/**
 * Elementor Pro global widget instances (03 §2 `unlink`).
 *
 * An instance is a widget node whose widgetType is "global" and which carries
 * the id of its template (`templateID`), a library post of template type
 * `widget`. Pro renders the template's widget for it and its save puts the
 * template's settings back over the instance's (widgets/global-widget.php:34-82,
 * :117-125, Pro 4.3.2), so the engine refuses a `set` on one and offers Pro's
 * own "Unlink" instead.
 *
 * Unlink, as Pro's editor does it (command document/global/unlink,
 * modules/global-widget/assets/js/editor/commands/unlink.js, built into
 * assets/js/editor.js:495-536, Pro 4.3.2):
 *  1. read the template's widget through the `global-widget/templates` data
 *     controller (modules/global-widget/data/controller.php:16-63): only when the
 *     user may edit the template or it is published without a password, then
 *     `templates_manager->get_template_data(['source' => 'local', 'template_id' =>
 *     id, 'check_permissions' => false])['content'][0]`, which is the template's
 *     published elements with fresh ids, through `elementor/frontend/builder_content_data`
 *     (Source_Local::get_data, includes/template-library/sources/local.php:703-735,
 *     Elementor 4.3.5);
 *  2. create a new element in the instance's place: a fresh id, elType "widget",
 *     the template's widgetType and a copy of its settings;
 *  3. delete the instance.
 *
 * @package WPOS\ElementorEngine\Driver\V3
 */

namespace WPOS\ElementorEngine\Driver\V3;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\EngineError;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class GlobalWidget
{
    /** Global_Widget::get_name() (elementor-pro/modules/global-widget/widgets/global-widget.php:161, Pro 4.3.2). */
    public const WIDGET_TYPE = 'global';

    /**
     * @param \Closure|null $read test seam: fn(int $templateId): array{status:string,widget:?array}
     *   in place of the WordPress/Elementor read (status: ok, not_found or forbidden)
     */
    public function __construct(private readonly ?\Closure $read = null)
    {
    }

    /**
     * The template id of a global widget instance, or null when $node is not one.
     *
     * @param array<string,mixed> $node
     */
    public static function templateIdOf(array $node): ?int
    {
        if (($node['elType'] ?? null) !== 'widget' || ($node['widgetType'] ?? null) !== self::WIDGET_TYPE) {
            return null;
        }
        $id = $node['templateID'] ?? null;
        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }
        return is_int($id) && $id > 0 ? $id : null;
    }

    /**
     * The regular widget that replaces instance $node (no id: the caller mints one, as Pro does).
     *
     * @param array<string,mixed> $node a global widget instance (templateIdOf() is not null)
     * @return array{elType:string,widgetType:string,settings:array<string,mixed>,elements:list<mixed>}
     * @throws EngineError el_not_found (template gone, trashed or empty), el_forbidden (the acting user
     *   may not read it), el_invalid_input (its content is not one widget)
     */
    public function unlinked(array $node): array
    {
        $templateId = self::templateIdOf($node);
        if ($templateId === null) {
            throw EngineError::invalidInput('only a global widget instance can be unlinked');
        }
        $read = $this->read !== null ? ($this->read)($templateId) : $this->readTemplate($templateId);
        $elementId = (string) ($node['id'] ?? '');
        if ($read['status'] === 'forbidden') {
            throw new EngineError(ErrorCodes::EL_FORBIDDEN, ['post_id' => $templateId, 'id' => $elementId, 'template_id' => $templateId], 'The acting user may not read global widget template {template_id}, so {id} cannot be unlinked.');
        }
        $widget = $read['widget'] ?? null;
        if ($read['status'] !== 'ok' || !is_array($widget)) {
            throw new EngineError(ErrorCodes::EL_NOT_FOUND, ['post_id' => $templateId, 'id' => $elementId, 'template_id' => $templateId], 'Global widget template {template_id} of {id} was not found (deleted, trashed or empty).');
        }
        $type = $widget['widgetType'] ?? null;
        if (($widget['elType'] ?? null) !== 'widget' || !is_string($type) || $type === '' || $type === self::WIDGET_TYPE) {
            throw EngineError::invalidInput(
                "global widget template {$templateId} does not hold a widget, so {$elementId} cannot be unlinked",
                ['id' => $elementId, 'template_id' => $templateId]
            );
        }
        $settings = $widget['settings'] ?? [];

        return [
            'elType' => 'widget',
            'widgetType' => $type,
            // cloneObject( elementModel.get( 'settings' ).attributes ) in unlink.js.
            'settings' => is_array($settings) ? $settings : (array) $settings,
            'elements' => [],
        ];
    }

    /**
     * Pro's `global-widget/templates` read for one id (data/controller.php:16-63, Pro 4.3.2).
     *
     * @return array{status:string,widget:?array}
     */
    private function readTemplate(int $templateId): array
    {
        $post = get_post($templateId);
        // A trashed template is not rendered either (Module::get_element_child_type, module.php:112-122).
        if (!$post instanceof \WP_Post || $post->post_status === 'trash' || !class_exists('\\Elementor\\Plugin')) {
            return ['status' => 'not_found', 'widget' => null];
        }
        // Controller::is_allowed_to_read_template (controller.php:48-62).
        $readable = current_user_can('edit_post', $templateId)
            || (get_post_status($templateId) === 'publish' && !post_password_required($templateId));
        if (!$readable) {
            return ['status' => 'forbidden', 'widget' => null];
        }
        // Manager::get_template_data (includes/template-library/manager.php:489, Elementor 4.3.5).
        $data = \Elementor\Plugin::$instance->templates_manager->get_template_data([
            'source' => 'local',
            'template_id' => $templateId,
            'check_permissions' => false,
        ]);
        $first = is_array($data) && isset($data['content'][0]) && is_array($data['content'][0]) ? $data['content'][0] : null;

        return ['status' => $first === null ? 'not_found' : 'ok', 'widget' => $first];
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
