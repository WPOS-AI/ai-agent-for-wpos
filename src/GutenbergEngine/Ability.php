<?php
/**
 * gb_ability (03 §12): run any registered WordPress ability with raw input
 * through wp_get_ability( $id )->execute( $input ), so the ability's own
 * validation, permission callback and hooks run.
 *
 * GB-FOUND built the pure scope lookup the site-MCP door needs (scopeFor,
 * from contracts/ability-scopes.json through the generated ToolContracts) and
 * the refused ids (REFUSED: the generator does not carry ability-scopes.json
 * `refused`, so it is mirrored here and checked against the JSON by
 * tests/Unit/GutenbergEngine/AbilityTest.php).
 *
 * run() (GB-ABILITY), in this order:
 *  1. no Abilities API (wp_get_ability missing, WordPress < 6.9) → gb_unsupported_feature;
 *  2. a refused id (decision L: elementor/* → el_ability, wpos/gb-* → the typed gb_* tools) →
 *     gb_invalid_input {ability, refused: true, use};
 *  3. an unregistered id → gb_invalid_input {ability, registered: false};
 *  4. the token scope (06 §4): when a WPOS token carries this request (RequestContext), the ability's
 *     scope must be held → gb_forbidden {reason: "scope", needed, held}. The site-MCP door checks the
 *     same before dispatch; this holds on every door that carries a token;
 *  5. WP_Ability::execute( $input ) (wp-includes/abilities-api/class-wp-ability.php:769, 7.1.5), so the
 *     ability's own normalization, validation, permission callback and the wp_ability_invoked /
 *     wp_before_execute_ability / wp_after_execute_ability hooks run. Its WP_Error
 *     ability_invalid_permissions (:633) → gb_forbidden; any other WP_Error → gb_ability_error with
 *     data.ability {id, code, message, data}.
 *  6. bypasses_draft abilities add gb_bypassed_draft.
 *
 * Input: passed as given after the contract validation (any JSON value), so the ability's own input
 * schema decides: a string stays a string and null stays null (P3-O2 gap 72). Both doors decode JSON
 * objects as PHP arrays, so `{}` arrives as []. An ability without an input schema refuses any non-null
 * input (validate_input, :519, ability_missing_input_schema), so [] is passed as null to such an ability.
 *
 * Owner: GB-ABILITY (added by GB-FOUND; WORKPLAN.md P3). Spec: 03 §12, 06 §4.
 *
 * @package WPOS\GutenbergEngine
 */

namespace WPOS\GutenbergEngine;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Contract\ToolContracts;
use WPOS\SiteMcp\AccessTokens;
use WPOS\SiteMcp\RequestContext;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class Ability
{
    /** contracts/ability-scopes.json `refused`: pattern => reason. */
    public const REFUSED = [
        '^elementor(-pro)?/' => 'Elementor abilities go through el_ability (spec/elementor-engine/03 §7).',
        '^wpos/gb-' => "The engine's own abilities: call the gb_* tool.",
    ];

    /** Where a refused id goes instead (decision L). */
    private const USE_INSTEAD = [
        '^elementor(-pro)?/' => 'el_ability',
        '^wpos/gb-' => 'gb_*',
    ];

    /**
     * @param \Closure|null $lookup fn(string $id): ?object — the registered ability (a WP_Ability or a
     *   test double with execute() and get_input_schema()); default wp_get_ability()
     * @param \Closure|null $heldScope fn(): ?string — the token scope carried by this request, null when
     *   none; default RequestContext
     */
    public function __construct(
        private readonly ?\Closure $lookup = null,
        private readonly ?\Closure $heldScope = null,
    ) {
    }

    /**
     * The gb_ability result {result, warnings}.
     *
     * @param mixed $input passed through untouched (see the class comment for [] / null)
     * @return array{result:mixed,warnings:list<array<string,mixed>>}
     * @throws EngineError gb_unsupported_feature, gb_invalid_input, gb_forbidden, gb_ability_error
     *
     * @see spec/gutenberg-engine/03-operations.md §12
     */
    public function run(string $ability, mixed $input): array
    {
        if ($this->lookup === null && !function_exists('wp_get_ability')) {
            // wp-includes/abilities-api.php:401 (6.9+).
            throw new EngineError(ErrorCodes::GB_UNSUPPORTED_FEATURE, ['feature' => 'The WordPress Abilities API']);
        }
        $reason = self::refusal($ability);
        if ($reason !== null) {
            throw EngineError::invalidInput(
                rtrim($reason, '.') . " ({$ability})",
                ['ability' => $ability, 'refused' => true, 'use' => self::useInstead($ability)]
            );
        }

        $object = $this->lookup !== null ? ($this->lookup)($ability) : self::registered($ability);
        if (!is_object($object) || !method_exists($object, 'execute')) {
            throw EngineError::invalidInput(
                "the ability {$ability} is not registered on this site",
                ['ability' => $ability, 'registered' => false]
            );
        }

        $needed = self::scopeFor($ability);
        $held = $this->heldScope !== null ? ($this->heldScope)() : (RequestContext::isSet() ? RequestContext::scope() : null);
        if ($held !== null && !AccessTokens::scopeAllows($held, $needed)) {
            throw EngineError::make(
                ErrorCodes::GB_FORBIDDEN,
                ['doc' => $ability, 'ability' => $ability, 'reason' => 'scope', 'needed' => $needed, 'held' => $held],
                sprintf('This token has "%s" scope, but the ability %s needs "%s".', $held, $ability, $needed)
            );
        }

        $schema = method_exists($object, 'get_input_schema') ? $object->get_input_schema() : [];
        $arg = ($input === [] && empty($schema)) ? null : $input;

        $result = $object->execute($arg);

        if (is_object($result) && is_a($result, 'WP_Error')) {
            throw self::errorFrom($ability, $result);
        }

        $warnings = [];
        if (!empty(ToolContracts::abilityScopes()['abilities'][$ability]['bypasses_draft'])) {
            $warnings[] = Result::blockWarning(ErrorCodes::GB_BYPASSED_DRAFT, ['ability' => $ability]);
        }
        return ['result' => $result, 'warnings' => $warnings];
    }

    /** The tool a refused id goes through instead (el_ability, gb_*), or null. */
    public static function useInstead(string $ability): ?string
    {
        foreach (self::USE_INSTEAD as $pattern => $use) {
            if (preg_match('~' . $pattern . '~', $ability) === 1) {
                return $use;
            }
        }
        return null;
    }

    /** gb_forbidden for a failed permission callback, else gb_ability_error with the ability's error (a WP_Error). */
    public static function errorFrom(string $ability, object $error): EngineError
    {
        $code = method_exists($error, 'get_error_code') ? (string) $error->get_error_code() : 'error';
        $message = method_exists($error, 'get_error_message') ? (string) $error->get_error_message() : '';
        if ($code === 'ability_invalid_permissions') {
            // class-wp-ability.php:633: the permission callback said no.
            return EngineError::make(
                ErrorCodes::GB_FORBIDDEN,
                ['doc' => $ability, 'ability' => $ability, 'reason' => 'permission_callback'],
                $message !== '' ? $message : null
            );
        }
        $data = method_exists($error, 'get_error_data') ? $error->get_error_data() : null;
        return new EngineError(ErrorCodes::GB_ABILITY_ERROR, [
            'ability_message' => $message !== '' ? $message : $code,
            'ability' => ['id' => $ability, 'code' => $code, 'message' => $message, 'data' => $data],
        ]);
    }

    private static function registered(string $ability): ?object
    {
        // wp_has_ability first: wp_get_ability() of an unknown id calls _doing_it_wrong
        // (WP_Abilities_Registry::get_registered, class-wp-abilities-registry.php:260, 7.1.5).
        if (function_exists('wp_has_ability') && !wp_has_ability($ability)) {
            return null;
        }
        return wp_get_ability($ability);
    }

    /**
     * The token scope running $ability needs (03 §12): its row in
     * ability-scopes.json, else the default (admin). Refused ids are admin
     * here; run() refuses them with gb_invalid_input.
     */
    public static function scopeFor(string $ability): string
    {
        $scopes = ToolContracts::abilityScopes();
        if (self::refusal($ability) !== null) {
            return (string) $scopes['default'];
        }
        return (string) ($scopes['abilities'][$ability]['scope'] ?? $scopes['default']);
    }

    /** Why gb_ability never runs $ability, or null when it may. */
    public static function refusal(string $ability): ?string
    {
        foreach (self::REFUSED as $pattern => $reason) {
            if (preg_match('~' . $pattern . '~', $ability) === 1) {
                return $reason;
            }
        }
        return null;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
