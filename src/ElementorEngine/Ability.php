<?php
/**
 * el_ability (03 §7): run any ability in Elementor's registry with raw
 * input, result untouched. Scope per ability from
 * contracts/ability-scopes.json (02 §4): ids not listed are admin.
 * Abilities that save live or publish (bypasses_draft) add el_bypassed_draft.
 *
 * scopeFor()/bypassesDraft() are what the MCP door enforces scope with;
 * run() goes through the V4 access ladder (02 §2), which does the permission
 * check with the input, execute_guarded / execute, and the mapping of
 * Elementor's failures (WP_Error, status "error") to el_ability_error,
 * el_v4_unavailable and el_locked.
 *
 * An id Elementor does not register is el_invalid_input (03 §7, data
 * {ability, registered: false, access}): the caller named something that does
 * not exist, which no site setting changes, so it is neither
 * el_v4_unavailable ("turn something on") nor el_ability_error ("Elementor
 * refused"; Elementor was never asked). An id that is registered but not
 * reachable on the current rung, or any id when no rung works, stays
 * el_v4_unavailable. el_status v4.abilities / v4.blockers list what is
 * reachable.
 *
 * Input: both doors decode JSON into associative arrays (REST
 * get_json_params, the MCP SDK's json_decode(..., true)), so `{}` arrives as
 * PHP [] at every depth. That is what Elementor expects: every
 * Abstract_Ability::execute($input = []) reads $input as an array
 * (modules/mcp/abilities/abstract-ability.php:25-27, e.g. list-posts-ability.php:104-105
 * discards a non-array), the proxy passes `is_array($input) ? $input : []`
 * (rest-api/mcp-proxy-rest-api.php:62-78), and on the abilities_api rung
 * WordPress validates [] against Elementor's input schema, which is always at
 * least {type: object} (abilities/ability-definition.php:37-75; WordPress 6.9
 * rest_is_object() accepts an array). Elementor 4.3.5 throughout. So the
 * input is passed as decoded, never cast to stdClass.
 *
 * @package WPOS\ElementorEngine
 */

namespace WPOS\ElementorEngine;

defined('ABSPATH') || exit;

use WPOS\ElementorEngine\Contract\ErrorCodes;
use WPOS\ElementorEngine\Contract\ToolContracts;
use WPOS\Abilities\Fixes\ElementorWrites;
use WPOS\ElementorEngine\Driver\V4\AbilityLadder;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Ability
{
    /**
     * @param \Closure|null $around fn(string $abilityId, array $input, callable $run): mixed, the fixes every
     *   engine-run ability goes through; default ElementorWrites::around (09 §3: the Fixes folded into the
     *   engine: live template guarded on draft edits, styles refreshed, result untouched). Unit tests pass one.
     */
    public function __construct(
        private readonly AbilityLadder $ladder = new AbilityLadder(),
        private readonly ?\Closure $around = null,
    ) {
    }

    /**
     * The scope an ability needs (02 §4): read, write or admin; unknown ids admin.
     *
     * @see spec/elementor-engine/02-drivers.md §4
     */
    public static function scopeFor(string $abilityId): string
    {
        $table = ToolContracts::abilityScopes();
        return (string) ($table['abilities'][$abilityId]['scope'] ?? $table['default']);
    }

    /** publish-document, update-page-settings, create-page (02 §4). */
    public static function bypassesDraft(string $abilityId): bool
    {
        return !empty(ToolContracts::abilityScopes()['abilities'][$abilityId]['bypasses_draft']);
    }

    /**
     * @param array<string,mixed> $input passed through untouched
     * @return array<string,mixed> {result: Elementor's result, warnings: [...]} — see the el_ability contract
     * @throws EngineError el_invalid_input (unregistered id), el_v4_unavailable, el_forbidden, el_locked, el_ability_error
     *
     * @see spec/elementor-engine/03-operations.md §7
     */
    public function run(string $abilityId, array $input): array
    {
        $this->refuseUnregistered($abilityId);
        try {
            $run = fn () => $this->ladder->execute($abilityId, $input);
            // The registry rung calls Elementor's ability object directly, so core's *_execute_ability
            // hooks never fire there; the fixes run here instead (ElementorWrites::around).
            $result = $this->around !== null
                ? ($this->around)($abilityId, $input, $run)
                : ElementorWrites::around($abilityId, $input, $run);
        } catch (EngineError $e) {
            throw $e;
        } catch (\Throwable $e) {
            // An exception out of a reading ability saved nothing: the engine's
            // el_internal says so. Out of any other ability it may have saved
            // (02 §2: "an unreadable answer from a writing ability is
            // el_ability_error, not el_internal").
            if (self::scopeFor($abilityId) === 'read') {
                throw $e;
            }
            throw self::thrownByAbility($abilityId, $e);
        }

        return ['result' => $result, 'warnings' => self::warningsFor($abilityId, $result)];
    }

    /**
     * el_invalid_input for an id Elementor does not register (03 §7). Only
     * when the ladder can see a catalogue: with no rung, or a rung that
     * reaches nothing, the ladder's el_v4_unavailable stands, since whether
     * the id exists cannot be told.
     *
     * @throws EngineError el_invalid_input
     */
    private function refuseUnregistered(string $abilityId): void
    {
        $access = $this->ladder->access();
        if ($access === AbilityLadder::RUNG_NONE || $this->ladder->has($abilityId)) {
            return;
        }
        if ($this->ladder->abilityIds() === [] || in_array($abilityId, $this->ladder->unreachable(), true)) {
            return;
        }

        throw EngineError::invalidInput(
            sprintf('the ability %s is not registered on this site; el_status v4.abilities lists the ids el_ability can run', $abilityId),
            ['ability' => $abilityId, 'registered' => false, 'access' => $access]
        );
    }

    /**
     * The warnings of a successful run (03 §4.3): el_bypassed_draft for the
     * abilities that save or publish live (02 §4), el_site_css_cleared when
     * Elementor's own code cleared the site-wide CSS cache (03 §4.4 rule 4).
     *
     * @param mixed $result Elementor's result
     * @return list<array<string,mixed>>
     */
    public static function warningsFor(string $abilityId, $result): array
    {
        $warnings = [];
        if (self::bypassesDraft($abilityId)) {
            $warnings[] = Result::warning(ErrorCodes::EL_BYPASSED_DRAFT, ['ability' => $abilityId]);
        }
        if (self::clearedSiteCss($abilityId, $result)) {
            $warnings[] = Result::warning(ErrorCodes::EL_SITE_CSS_CLEARED);
        }

        return $warnings;
    }

    /**
     * Whether Elementor cleared the site-wide CSS cache during this call,
     * read from the ability's own result (Elementor 4.3.5):
     * - manage-elements clears after every save and sets `version` only after
     *   it (modules/mcp/abilities/manage-elements-ability.php:263-276; an
     *   unchanged tree or a save error returns earlier, without `version`);
     * - reorder-classes clears only when the order changed, answered as
     *   `changed: true` (reorder-classes-ability.php:150-170);
     * - manage-classes and manage-global-variable clear when an operation
     *   applied, i.e. a Bulk_Operations_Result row with status "ok"
     *   (manage-classes-ability.php:175-190, manage-variable-ability.php:165-176,
     *   utils/bulk-operations-result.php:46-60).
     * manage-default-styles never clears (no clear_cache in
     * manage-default-styles-ability.php).
     *
     * @param mixed $result
     */
    public static function clearedSiteCss(string $abilityId, $result): bool
    {
        if (!is_array($result)) {
            return false;
        }
        switch ($abilityId) {
            case 'elementor/manage-elements':
                return isset($result['version']);
            case 'elementor/reorder-classes':
                return ($result['changed'] ?? false) === true;
            case 'elementor/manage-classes':
            case 'elementor/manage-global-variable':
                foreach ((is_array($result['results'] ?? null) ? $result['results'] : []) as $row) {
                    if (is_array($row) && ($row['status'] ?? null) === 'ok') {
                        return true;
                    }
                }
                return false;
            default:
                return false;
        }
    }

    /** el_ability_error for an exception thrown out of an ability that may have saved. */
    public static function thrownByAbility(string $abilityId, \Throwable $e): EngineError
    {
        $message = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);

        return new EngineError(ErrorCodes::EL_ABILITY_ERROR, [
            'ability' => $abilityId,
            'elementor_message' => $message,
            'elementor' => [
                'code' => 'exception',
                'message' => $message,
                'status' => null,
                'data' => ['exception' => get_class($e)],
            ],
            'may_have_saved' => true,
        ], null, $e);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
