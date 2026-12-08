<?php
/**
 * el_status: engine and site capabilities (02 §1). Feature-detected, never
 * version-gated (README principle 7).
 *
 * The V4 block comes from v4Report() on the access ladder (02 §2) and the
 * V4 driver's Atomic Editor check. The engine never switches the Atomic
 * Editor on (02 §1): the blocker only says where the user can do it.
 *
 * The mappings from facts to fields are pure static helpers (v4Block,
 * blockers, kitV4) so they are unit-tested without WordPress; the methods
 * that gather the facts from Elementor are thin.
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Driver\V4\AbilityLadder;
use WPOS\ElementorEngine\Driver\V4\V4Driver;

final class Status
{
    /** Elementor 4.3.5: modules/atomic-widgets/module.php Module::EXPERIMENT_NAME. */
    private const ATOMIC_EXPERIMENT = 'e_atomic_elements';

    public const BLOCKER_INACTIVE = 'Elementor is not active on this site.';

    public const BLOCKER_NOT_BUILT = "The engine's V4 driver is not built yet on this WPOS version; V4 (atomic) elements cannot be written through el_* tools.";

    public const BLOCKER_NO_ACCESS = "Elementor's MCP abilities are not present on this site (Elementor's mcp module is missing, so this Elementor release has no V4 abilities). V4 (atomic) elements cannot be written through el_* tools; update Elementor to a release that ships its MCP module, or use V3 widgets.";

    public const BLOCKER_ATOMIC_OFF = 'The Atomic Editor is off on this site, so V4 (atomic) elements cannot be written. Turn it on in WP Admin → Elementor → Settings → Atomic Editor. It changes the editor for every user of the site: switch it on only after the user agrees (WPOS never switches it on by itself). Until then use V3 widgets.';

    public function __construct(
        private readonly AbilityLadder $ladder = new AbilityLadder(),
        private readonly V4Driver $v4 = new V4Driver(),
        private readonly Limits $limits = new Limits(),
    ) {
    }

    /**
     * v3.available (02 §1): did_action('elementor/loaded') and \Elementor\Plugin exists.
     * Every door and the el_* tool listing gate on this.
     */
    public function elementorActive(): bool
    {
        return function_exists('did_action') && did_action('elementor/loaded') > 0 && class_exists('\Elementor\Plugin');
    }

    /**
     * The el_status result (contracts/tools/el_status.json output_schema).
     *
     * @return array<string,mixed>
     *
     * @see spec/elementor-engine/02-drivers.md §1
     */
    public function report(): array
    {
        $active = $this->elementorActive();
        try {
            $v4 = $active ? $this->v4Report() : $this->v4Off(self::BLOCKER_INACTIVE);
        } catch (EngineError $e) {
            if (!$e->isNotImplemented()) {
                throw $e;
            }
            $v4 = $this->v4Off(self::BLOCKER_NOT_BUILT);
        }

        return [
            'elementor' => [
                'active' => $active,
                'version' => $active && defined('ELEMENTOR_VERSION') ? (string) ELEMENTOR_VERSION : null,
                'pro' => $active && defined('ELEMENTOR_PRO_VERSION') ? (string) ELEMENTOR_PRO_VERSION : null,
            ],
            'layout' => [
                'containers' => $active && $this->experimentActive('container'),
                'sections' => $active,
            ],
            'v3' => [
                'available' => $active,
                // Elementor 4.3+: core/utils/document/document-mutator.php.
                'writer' => $active ? (class_exists('\Elementor\Core\Utils\Document\Document_Mutator') ? 'mutator' : 'ported') : null,
            ],
            'v4' => $v4,
            'kit' => $this->kitReport($active),
            'limits' => [
                'max_ops' => $this->limits->maxOps('el_apply'),
                'max_kit_ops' => $this->limits->maxOps('el_kit'),
                'max_request_bytes' => $this->limits->maxRequestBytes(),
                'max_nodes' => $this->limits->maxNodes(),
            ],
        ];
    }

    /**
     * The v4 block (02 §1): available, access (AbilityLadder::access),
     * atomic_editor, mcp_setting (option elementor_mcp_enabled, informational),
     * abilities (count reachable), blockers (sentences naming what is missing
     * and where to switch it on; never switches the Atomic Editor on).
     *
     * @return array{available:bool,access:string,atomic_editor:?bool,mcp_setting:?bool,abilities:int,blockers:list<string>}
     * @throws EngineError el_internal "not implemented" while the ladder or the V4 driver is unbuilt
     */
    public function v4Report(): array
    {
        if (!$this->elementorActive()) {
            return $this->v4Off(self::BLOCKER_INACTIVE);
        }
        $access = $this->ladder->access();
        $reachable = $access === AbilityLadder::RUNG_NONE ? [] : $this->ladder->abilityIds();
        $unreachable = $access === AbilityLadder::RUNG_NONE ? [] : $this->ladder->unreachable();

        return self::v4Block($access, $this->v4->atomicEditorActive(), $this->mcpSetting(), $reachable, $unreachable);
    }

    /**
     * Pure mapping of the V4 facts to the v4 block (02 §1): available is
     * "access is not none AND the Atomic Editor is on"; abilities counts the
     * distinct reachable ids.
     *
     * @param list<string> $reachable   AbilityLadder::abilityIds()
     * @param list<string> $unreachable AbilityLadder::unreachable()
     * @return array{available:bool,access:string,atomic_editor:?bool,mcp_setting:?bool,abilities:int,blockers:list<string>}
     */
    public static function v4Block(string $access, ?bool $atomicEditor, ?bool $mcpSetting, array $reachable, array $unreachable): array
    {
        return [
            'available' => $access !== AbilityLadder::RUNG_NONE && $atomicEditor === true,
            'access' => $access,
            'atomic_editor' => $atomicEditor,
            'mcp_setting' => $mcpSetting,
            'abilities' => count(array_unique($reachable)),
            'blockers' => self::blockers($access, $atomicEditor, $unreachable),
        ];
    }

    /**
     * The v4.blockers sentences (02 §1, §2): no rung; Atomic Editor off (and
     * where to switch it on); abilities the current rung cannot reach
     * (proxy opt-outs), whose operations answer el_v4_unavailable. The MCP
     * setting is informational and never a blocker.
     *
     * @param list<string> $unreachable
     * @return list<string>
     */
    public static function blockers(string $access, ?bool $atomicEditor, array $unreachable): array
    {
        $out = [];
        if ($access === AbilityLadder::RUNG_NONE) {
            $out[] = self::BLOCKER_NO_ACCESS;
        }
        if ($atomicEditor !== true) {
            $out[] = self::BLOCKER_ATOMIC_OFF;
        }
        $unreachable = array_values(array_unique(array_filter($unreachable, 'is_string')));
        if ($access !== AbilityLadder::RUNG_NONE && $unreachable !== []) {
            sort($unreachable);
            $out[] = sprintf(
                "On this site Elementor's abilities are reached through the \"%s\" rung, which cannot run %s; el_* operations that need them answer el_v4_unavailable.",
                $access,
                implode(', ', $unreachable)
            );
        }
        return $out;
    }

    /**
     * kit.v4_classes / kit.v4_variables (02 §1): Elementor's global-classes and
     * variables modules are loaded, and the Atomic Editor is on (both modules
     * register nothing without it).
     *
     * @return array{v4_classes:bool,v4_variables:bool}
     */
    public static function kitV4(bool $classesModule, bool $variablesModule, bool $atomicEditor): array
    {
        return [
            'v4_classes' => $atomicEditor && $classesModule,
            'v4_variables' => $atomicEditor && $variablesModule,
        ];
    }

    /** @return array{available:bool,access:string,atomic_editor:?bool,mcp_setting:?bool,abilities:int,blockers:list<string>} */
    private function v4Off(string $blocker): array
    {
        $active = $this->elementorActive();
        $atomic = $active ? $this->experimentActive(self::ATOMIC_EXPERIMENT) : null;
        return [
            'available' => false,
            'access' => AbilityLadder::RUNG_NONE,
            'atomic_editor' => $atomic,
            'mcp_setting' => $this->mcpSetting(),
            'abilities' => 0,
            'blockers' => $atomic === false ? [$blocker, self::BLOCKER_ATOMIC_OFF] : [$blocker],
        ];
    }

    /**
     * v4.mcp_setting (02 §1): informational only, never required. Null when
     * Elementor is not active.
     */
    private function mcpSetting(): ?bool
    {
        if (!$this->elementorActive()) {
            return null;
        }
        // Elementor 4.3.5: vendor/elementor/elementor-mcp-composer/src/Admin/McpSettingsController.php
        // is_enabled() reads option elementor_mcp_enabled, missing = false, else (bool).
        if (class_exists('\Elementor\MCP\Composer\Admin\McpSettingsController') && method_exists('\Elementor\MCP\Composer\Admin\McpSettingsController', 'is_enabled')) {
            try {
                return (bool) \Elementor\MCP\Composer\Admin\McpSettingsController::is_enabled();
            } catch (\Throwable $e) {
                // Fall through to the raw option.
            }
        }
        return function_exists('get_option') ? (bool) get_option('elementor_mcp_enabled', false) : null;
    }

    /** @return array<string,mixed> */
    private function kitReport(bool $active): array
    {
        $id = null;
        if ($active) {
            try {
                // Elementor 3.0+: core/kits/manager.php Manager::get_active_id().
                $id = (int) \Elementor\Plugin::$instance->kits_manager->get_active_id();
            } catch (\Throwable $e) {
                $id = null;
            }
        }
        $v4 = $active
            ? self::kitV4($this->moduleLoaded('global-classes'), $this->moduleLoaded('variables'), $this->experimentActive(self::ATOMIC_EXPERIMENT))
            : self::kitV4(false, false, false);
        return [
            'id' => $id ?: null,
            'v3_globals' => $active && $id > 0,
            'v4_classes' => $v4['v4_classes'],
            'v4_variables' => $v4['v4_variables'],
        ];
    }

    /**
     * Elementor 4.3.5: core/modules-manager.php Modules_Manager::get_modules($name)
     * answers the module instance or null; modules/global-classes/module.php and
     * modules/variables/module.php register their hooks only when the
     * e_atomic_elements experiment is active.
     */
    private function moduleLoaded(string $name): bool
    {
        try {
            $modules = \Elementor\Plugin::$instance->modules_manager ?? null;
            return $modules !== null && $modules->get_modules($name) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function experimentActive(string $feature): bool
    {
        try {
            // Elementor 3.1+: core/experiments/manager.php Manager::is_feature_active().
            $experiments = \Elementor\Plugin::$instance->experiments ?? null;
            return $experiments !== null && (bool) $experiments->is_feature_active($feature);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
