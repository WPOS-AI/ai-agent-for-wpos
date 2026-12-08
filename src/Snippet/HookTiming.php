<?php
/**
 * Snippet hook timing check
 *
 * @package WPOS
 */

namespace WPOS\Snippet;

defined('ABSPATH') || exit;

/**
 * Says, at save time, when a snippet hooks something that has already fired.
 *
 * Snippets are attached from `init` priority 5 (see Plugin::initSnippetExecutor).
 * By then `muplugins_loaded`, `plugins_loaded`, `setup_theme`,
 * `after_setup_theme` … have finished, and WP_Hook iterates over a copy of the
 * running priority, so an `init` callback added at priority 5 or lower is never
 * called that request. Nothing errors: the snippet just never runs. This class
 * spots the two shapes of that mistake so the save response can say so:
 *
 *  - a GLOBAL snippet whose own hook_name / hook_priority is too early;
 *  - PHP code that calls add_action()/add_filter() with a literal hook name
 *    (and literal priority) that will already have fired when the code runs.
 *
 * Purely static and advisory: it never blocks a save and never changes how a
 * snippet executes. Only literal hook names are judged; anything computed at
 * runtime is left alone rather than guessed at.
 *
 * Known gaps, accepted on purpose (it errs towards silence):
 *  - "Runs after init" is a closed list (FIRED_AFTER_INIT). A global snippet on
 *    any other later hook (`template_include`, `pre_get_posts`, …) that calls
 *    add_action('init', …) is not flagged, because a custom or unlisted hook
 *    could just as well fire mid-init.
 *  - A hook that the code also checks with did_action('<hook>') is not flagged:
 *    that is the defensive "run now if it already fired, else hook it" shape,
 *    which works even though its add_action() branch never runs.
 */
final class HookTiming {

    /** Priority the executor itself is attached to on `init`. */
    public const EXECUTOR_INIT_PRIORITY = 5;

    /**
     * Core hooks that have always finished before `init` priority 5.
     *
     * `widgets_init` is fired by wp_widgets_init() from `init` priority 1, so
     * it is over too. Hooks that can ALSO fire later in a request
     * (`set_current_user`, `registered_post_type`, …) are left out on purpose.
     */
    private const FIRED_BEFORE_EXECUTOR = [
        'muplugins_loaded',
        'plugins_loaded',
        'sanitize_comment_cookies',
        'setup_theme',
        'after_setup_theme',
        'widgets_init',
    ];

    /**
     * Global hooks that only ever fire after `init` has run to completion.
     * Code running on one of these (or from a shortcode / manual run, which
     * also happen after `init`) can no longer hook `init` at any priority.
     */
    private const FIRED_AFTER_INIT = [
        'wp_loaded',
        'parse_request',
        'send_headers',
        'wp',
        'template_redirect',
        'wp_enqueue_scripts',
        'wp_head',
        'wp_body_open',
        'wp_footer',
        'the_content',
        'the_title',
        'admin_init',
        'admin_menu',
        'admin_enqueue_scripts',
        'admin_head',
        'admin_footer',
        'admin_notices',
        'rest_api_init',
        'login_enqueue_scripts',
        'login_head',
        'login_footer',
        'shutdown',
    ];

    private const ADVICE = 'Use init at priority 6 or later, or wp_loaded. If it truly has to run that early, it belongs in a small mu-plugin, not a snippet.';

    /**
     * Warnings for a snippet whose code or hook will never fire.
     *
     * @param string   $code          Snippet code (stored without an opening tag).
     * @param string   $language      php | javascript | css.
     * @param string   $executionType global | shortcode | manual.
     * @param string   $hookName      Hook a global snippet is attached to.
     * @param int|null $hookPriority  Its priority (defaults to 10).
     * @return string[] Human-readable warnings; empty when nothing is wrong.
     */
    public static function warnings(string $code, string $language, string $executionType, string $hookName = '', ?int $hookPriority = null): array {
        $warnings = [];
        $hookName = strtolower(trim($hookName));
        $priority = $hookPriority ?? 10;

        if ($executionType === 'global' && $hookName !== '') {
            if (in_array($hookName, self::FIRED_BEFORE_EXECUTOR, true)) {
                $warnings[] = sprintf(
                    'This snippet is set to run on "%s", which has already fired before snippets load (they are attached at init priority %d), so it will never run. %s',
                    $hookName,
                    self::EXECUTOR_INIT_PRIORITY,
                    self::ADVICE
                );
                // The code inside never runs either; nothing more to say.
                return $warnings;
            }
            if ($hookName === 'init' && $priority <= self::EXECUTOR_INIT_PRIORITY) {
                $warnings[] = sprintf(
                    'This snippet is set to run on init at priority %d, but snippets are attached at init priority %d, so it will never run. %s',
                    $priority,
                    self::EXECUTOR_INIT_PRIORITY,
                    self::ADVICE
                );
                return $warnings;
            }
        }

        if ($language !== 'php' || trim($code) === '') {
            return $warnings;
        }

        // When the code itself runs. Every snippet runs no earlier than init
        // at the executor's priority; global snippets on init run at their own
        // (later) priority; shortcode/manual snippets and globals on a known
        // later hook run after init has finished. An unknown execution type
        // (a bare validate call) only gets the checks that hold for all.
        $runsAfterInit = in_array($executionType, ['shortcode', 'manual'], true)
            || ($executionType === 'global' && in_array($hookName, self::FIRED_AFTER_INIT, true));
        $initFloor = ($executionType === 'global' && $hookName === 'init')
            ? max($priority, self::EXECUTOR_INIT_PRIORITY)
            : self::EXECUTOR_INIT_PRIORITY;

        // Hooks the code checks with did_action(): the defensive
        // `if (did_action('x')) { run(); } else { add_action('x', 'run'); }`
        // works, so its add_action() is not reported as dead.
        $guarded = [];
        foreach (self::literalHookCalls($code, ['did_action']) as $call) {
            $guarded[strtolower($call['hook'])] = true;
        }

        $seen = [];
        foreach (self::hookCalls($code) as $call) {
            $hook = strtolower($call['hook']);
            $msg  = null;

            if (isset($guarded[$hook])) {
                continue;
            }

            if (in_array($hook, self::FIRED_BEFORE_EXECUTOR, true)) {
                $msg = sprintf(
                    'Line %d: %s(\'%s\', …) will never run: "%s" has already fired before snippets load (they are attached at init priority %d). %s',
                    $call['line'],
                    $call['fn'],
                    $call['hook'],
                    $call['hook'],
                    self::EXECUTOR_INIT_PRIORITY,
                    self::ADVICE
                );
            } elseif ($hook === 'init' && $runsAfterInit) {
                $msg = sprintf(
                    'Line %d: %s(\'init\', …) will never run: this code runs after init has finished. Call the code directly, or hook a later action such as wp_loaded.',
                    $call['line'],
                    $call['fn']
                );
            } elseif ($hook === 'init' && $call['priority'] !== null && $call['priority'] <= $initFloor) {
                $msg = sprintf(
                    'Line %d: %s(\'init\', …, %d) will never run: this code itself runs on init at priority %d, and WordPress does not call init callbacks added at or below the running priority. Use a priority above %d, or wp_loaded.',
                    $call['line'],
                    $call['fn'],
                    $call['priority'],
                    $initFloor,
                    $initFloor
                );
            }

            if ($msg !== null && !isset($seen[$msg])) {
                $seen[$msg] = true;
                $warnings[] = $msg;
            }
        }

        return $warnings;
    }

    /**
     * add_action / add_filter calls with a literal hook name.
     *
     * @param string $code PHP without an opening tag.
     * @return array<int,array{fn:string,hook:string,priority:?int,line:int}>
     *         priority is null when the third argument is not a plain integer;
     *         10 when it is omitted.
     */
    public static function hookCalls(string $code): array {
        return self::literalHookCalls($code, ['add_action', 'add_filter']);
    }

    /**
     * Calls to the given global functions whose first argument is a literal hook name.
     *
     * @param string   $code PHP without an opening tag.
     * @param string[] $fns  Lower-case function names to look for.
     * @return array<int,array{fn:string,hook:string,priority:?int,line:int}>
     */
    private static function literalHookCalls(string $code, array $fns): array {
        try {
            $tokens = @token_get_all("<?php\n" . $code);
        } catch (\Throwable $e) {
            return [];
        }
        if (!is_array($tokens)) {
            return [];
        }

        // Drop whitespace and comments so argument positions are easy to read.
        $sig = [];
        foreach ($tokens as $t) {
            if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $sig[] = $t;
        }

        $calls = [];
        $n     = count($sig);
        for ($i = 0; $i < $n; $i++) {
            $t = $sig[$i];
            if (!is_array($t)) {
                continue;
            }
            $name = ltrim(strtolower($t[1]), '\\');
            if (!in_array($name, $fns, true)
                || !in_array($t[0], self::nameTokens(), true)
            ) {
                continue;
            }
            // A method (->add_action, ::add_action) or a declaration is not the WP function.
            $prev = $sig[$i - 1] ?? null;
            if (is_array($prev) && in_array($prev[0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                continue;
            }
            if (defined('T_NULLSAFE_OBJECT_OPERATOR') && is_array($prev) && $prev[0] === T_NULLSAFE_OBJECT_OPERATOR) {
                continue;
            }
            if (($sig[$i + 1] ?? null) !== '(') {
                continue;
            }

            $args = self::splitArgs($sig, $i + 2);
            if (count($args) < 1 || count($args[0]) !== 1) {
                continue;
            }
            $first = $args[0][0];
            if (!is_array($first) || $first[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $hook = self::unquote($first[1]);
            if ($hook === null || $hook === '') {
                continue;
            }

            $calls[] = [
                'fn'       => $name,
                'hook'     => $hook,
                'priority' => isset($args[2]) ? self::intLiteral($args[2]) : 10,
                'line'     => max(1, (int) $t[2] - 1),
            ];
        }

        return $calls;
    }

    /** Token ids a plain or fully-qualified function name can arrive as. */
    private static function nameTokens(): array {
        $ids = [T_STRING];
        if (defined('T_NAME_FULLY_QUALIFIED')) {
            $ids[] = T_NAME_FULLY_QUALIFIED;
        }
        return $ids;
    }

    /**
     * Top-level arguments of a call, starting just after its "(".
     *
     * @return array<int,array<int,mixed>>
     */
    private static function splitArgs(array $sig, int $start): array {
        $args  = [];
        $cur   = [];
        $depth = 0;
        $n     = count($sig);
        for ($j = $start; $j < $n; $j++) {
            $t = $sig[$j];
            $c = is_array($t) ? null : $t;
            if ($c === '(' || $c === '[' || $c === '{'
                || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
            ) {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    if ($cur !== []) {
                        $args[] = $cur;
                    }
                    return $args;
                }
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $args[] = $cur;
                $cur    = [];
                continue;
            }
            $cur[] = $t;
        }
        // Unterminated call: not something to judge.
        return [];
    }

    /** Integer value of an argument that is a plain (optionally signed) integer, else null. */
    private static function intLiteral(array $arg): ?int {
        $sign = 1;
        if (($arg[0] ?? null) === '-' || ($arg[0] ?? null) === '+') {
            $sign = $arg[0] === '-' ? -1 : 1;
            array_shift($arg);
        }
        if (count($arg) !== 1 || !is_array($arg[0]) || $arg[0][0] !== T_LNUMBER) {
            return null;
        }
        return $sign * (int) intval($arg[0][1], 0);
    }

    /** A quoted literal without interpolation, unquoted; null if it can't be read plainly. */
    private static function unquote(string $literal): ?string {
        $q = $literal[0] ?? '';
        if (($q !== '\'' && $q !== '"') || substr($literal, -1) !== $q) {
            return null;
        }
        $inner = substr($literal, 1, -1);
        if (strpbrk($inner, '\\$') !== false) {
            return null;
        }
        return $inner;
    }
}
