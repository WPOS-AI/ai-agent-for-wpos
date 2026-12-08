<?php
/**
 * Snippet runtime: runs active JS and CSS snippets on their hooks and
 * shortcodes. Ships in both editions. The full edition's SnippetExecutor
 * extends it with the PHP runtime.
 *
 * @package WPOS
 */

namespace WPOS\Snippet;

defined('ABSPATH') || exit;

use WPOS\Database\SnippetRepository;
use WPOS\Database\SnippetRunRepository;
use WPOS\Security\CodeValidator;
use WPOS\Chat\Security;
use WPOS\Diagnostics\ServerTiming;

/**
 * Executes code snippets safely (JS and CSS; PHP in the SnippetExecutor subclass)
 */
class SnippetRuntime {

    /**
     * Repository instance
     */
    protected SnippetRepository $repository;

    /**
     * Execution audit log repository
     */
    protected ?SnippetRunRepository $runs;

    /**
     * Minimum seconds between audit rows for the same snippet.
     *
     * Resident snippets execute on every matching request. Writing one row per
     * page view would be a per-request INSERT on a busy site and would bury the
     * interesting runs under thousands of identical ones, so successful runs
     * are sampled. Failures are never sampled — see auditRun().
     */
    const AUDIT_SAMPLE_INTERVAL = 60;

    /**
     * Registered hook callbacks for cleanup
     */
    private array $registeredHooks = [];

    /**
     * Global snippet ids already fired in this request.
     *
     * Read only by the guard in `registerGlobalSnippets()`, and only to decide
     * whether a REPEAT firing of a declaring snippet should be skipped.
     */
    private static array $firedThisRequest = [];

    /**
     * last_error for a snippet whose code can't be decrypted (PG-001). See SnippetHooks.
     */
    const KEY_CHANGED_ERROR = SnippetHooks::KEY_CHANGED_ERROR;

    /**
     * Constructor
     *
     * @param SnippetRepository         $repository Repository instance
     * @param SnippetRunRepository|null $runs       Audit log repository
     */
    public function __construct(SnippetRepository $repository, ?SnippetRunRepository $runs = null) {
        $this->repository = $repository;
        $this->runs       = $runs;
    }

    /**
     * Initialize the executor - register hooks and shortcodes
     */
    public function init(): void {
        // Register global snippets on appropriate hooks
        $this->registerGlobalSnippets();

        // Register shortcode handler
        add_shortcode('wpos_snippet', [$this, 'handleShortcode']);
        // Pre-rename shortcode, still saved in post content (old-name alias).
        add_shortcode('wpcursor_snippet', [$this, 'handleShortcode']);
    }

    /**
     * Register all active global snippets on their hooks
     */
    private function registerGlobalSnippets(): void {
        $globalSnippets = $this->repository->getByExecutionType('global');

        foreach ($globalSnippets as $snippet) {
            $hookName = $snippet['hook_name'];
            $priority = $snippet['hook_priority'];

            if (empty($hookName)) {
                continue;
            }
            if (!$this->runsPhp() && ($snippet['language'] ?? 'php') === 'php') {
                continue;
            }

            // Create closure for this specific snippet
            $snippetId = $snippet['id'];
            /* ONCE PER REQUEST, BUT ONLY FOR A SNIPPET THAT DECLARES SOMETHING.
               "Cannot redeclare" is not a catchable error. It is E_ERROR: PHP
               ends the request there and then, so `set_error_handler` never
               sees it, the try/catch below never runs, and the visitor gets a
               white screen. A global snippet that declares a function and is
               registered on a hook which fires twice therefore takes the page
               down — which is why this guard cannot simply be dropped.
               It must not be unconditional either. A global snippet can sit on
               a hook that legitimately repeats — `the_content`, `loop_start`,
               `the_post` — and one that only echoes has to run on every firing;
               a blanket guard silently turns N into 1. So the question asked is
               the one that matters: would running this again REDECLARE
               anything? Only then is the repeat skipped. */
            $executor  = function () use ($snippetId) {
                $snippet = $this->repository->getById($snippetId);

                if (isset(self::$firedThisRequest[$snippetId])) {
                    // PHP only: a JS/CSS snippet is echoed, never declared, so a
                    // `function name(` inside it cannot redeclare anything.
                    if ($snippet
                        && ($snippet['language'] ?? 'php') === 'php'
                        && self::declaresSymbols((string) ($snippet['code'] ?? ''))
                    ) {
                        return;
                    }
                } else {
                    self::$firedThisRequest[$snippetId] = true;
                }

                if ($snippet && $snippet['is_active']) {
                    $this->executeSnippet($snippet);
                }
            };

            // Register on the hook
            add_action($hookName, $executor, $priority);

            $this->registeredHooks[] = [
                'hook'     => $hookName,
                'callback' => $executor,
                'priority' => $priority,
            ];
        }
    }

    /**
     * Would running this code again redeclare a name PHP already holds?
     *
     * Deliberately crude, and deliberately biased. A false POSITIVE costs a
     * repeat firing of an echoing snippet; a false NEGATIVE is a white screen,
     * because the redeclare it failed to predict is an uncatchable E_ERROR. So
     * anything that looks like a declaration counts as one, including a
     * `function` inside a string or a comment.
     *
     * Closures and arrow functions are not declarations and do not collide —
     * `function (` and `function&(` are excluded on that basis. A name is
     * required.
     *
     * @param string $code the snippet's PHP.
     */
    private static function declaresSymbols(string $code): bool {
        return (bool) preg_match(
            '/\b(?:function|class|interface|trait|enum)\s*&?\s*[A-Za-z_\x80-\xff]/',
            $code
        );
    }

    /**
     * Handle shortcode rendering
     *
     * @param array $atts Shortcode attributes
     * @return string Output
     */
    public function handleShortcode($atts): string {
        $atts = shortcode_atts(
            [
                'id'   => 0,
                'name' => '',
            ],
            $atts,
            'wpos_snippet'
        );

        // Get snippet by ID or name
        $snippet = null;
        if (!empty($atts['id'])) {
            $snippet = $this->repository->getById((int) $atts['id']);
        } elseif (!empty($atts['name'])) {
            $snippet = $this->repository->findByName(sanitize_key($atts['name']));
        }

        if (!$snippet) {
            return $this->debugComment('Snippet not found');
        }

        if (!$snippet['is_active']) {
            return $this->debugComment('Snippet is inactive');
        }

        if ($snippet['execution_type'] !== 'shortcode') {
            return $this->debugComment('Snippet not configured for shortcode execution');
        }

        return $this->executeSnippet($snippet, true);
    }

    /**
     * Execute a snippet
     *
     * @param array $snippet      Snippet data
     * @param bool  $returnOutput Whether to return output instead of echoing
     * @return string Output if $returnOutput is true, empty string otherwise
     */
    public function executeSnippet(array $snippet, bool $returnOutput = false): string {
        // PG-020: timed as the "snippet" Server-Timing phase (no-op unless armed).
        return ServerTiming::measure('snippet', fn() => $this->runSnippet($snippet, $returnOutput));
    }

    /**
     * executeSnippet() without the timing wrapper.
     */
    private function runSnippet(array $snippet, bool $returnOutput): string {
        /* PG-001: the code is stored but the site's encryption key changed, so
           it decrypts to ''. Skip the run without a strike: this is not the
           snippet's fault, and the integrity check below would otherwise
           record it as tampering and auto-disable after three page loads. */
        if (!empty($snippet['decrypt_failed'])) {
            // Once per snippet, not once per request: a hook snippet hits
            // this on every page load until the key is sorted out.
            if (($snippet['last_error'] ?? null) !== self::KEY_CHANGED_ERROR) {
                $this->repository->setLastError((int) $snippet['id'], self::KEY_CHANGED_ERROR);
                Security::encryptionKeyState(); // records + logs the site-wide change
            }
            return $this->debugComment(self::KEY_CHANGED_ERROR);
        }
        if (($snippet['last_error'] ?? null) === self::KEY_CHANGED_ERROR) {
            // Readable again (the old key is back): drop the stale message.
            $this->repository->setLastError((int) $snippet['id'], null);
        }

        // Verify code integrity
        if (!empty($snippet['code_hash'])) {
            if (!CodeValidator::verifyHash($snippet['code'], $snippet['code_hash'])) {
                $this->repository->recordError($snippet['id'], 'Code integrity check failed');
                return $this->debugComment('Code integrity check failed');
            }
        }

        // Defense-in-depth: re-validate code before execution
        $validation = CodeValidator::validate($snippet['code'], $snippet['language']);
        if (!$validation['valid']) {
            $error = 'Code validation failed: ' . implode(', ', $validation['errors'] ?? ['Unknown error']);
            $this->repository->recordError($snippet['id'], $error);
            return $this->debugComment($error);
        }

        // Execute based on language
        switch ($snippet['language']) {
            case 'php':
                return $this->executePhp($snippet, $returnOutput);
            case 'javascript':
                return $this->executeJavaScript($snippet, $returnOutput);
            case 'css':
                return $this->executeCss($snippet, $returnOutput);
            default:
                return '';
        }
    }

    /**
     * Whether this runtime runs PHP snippets. The free edition's runtime does
     * not (decision D3); SnippetExecutor, which ships only in the full edition,
     * overrides this and executePhp().
     */
    protected function runsPhp(): bool {
        return false;
    }

    /**
     * PHP snippets are not run by this runtime.
     *
     * @param array $snippet      Snippet data
     * @param bool  $returnOutput Whether to return output
     * @return string Output
     */
    protected function executePhp(array $snippet, bool $returnOutput): string {
        return $this->debugComment('PHP snippets are not available in this edition.');
    }

    /**
     * Execute JavaScript code
     *
     * @param array $snippet      Snippet data
     * @param bool  $returnOutput Whether to return output
     * @return string Output
     */
    private function executeJavaScript(array $snippet, bool $returnOutput): string {
        $id   = 'wpos-snippet-' . esc_attr($snippet['id']);
        $code = $snippet['code'];

        // SECURITY: Prevent </script> breakout (stored XSS)
        $code = str_ireplace('</script', '<\/script', $code);

        // Wrap in IIFE to prevent global pollution
        $output = sprintf(
            '<script id="%s" type="text/javascript">%s(function() {%s%s%s})();%s</script>',
            $id,
            "\n",
            "\n",
            $code,
            "\n",
            "\n"
        );

        // Update last executed timestamp (throttled; see SnippetRepository)
        $this->repository->updateLastExecuted($snippet['id'], $snippet['last_executed'] ?? null);

        if ($returnOutput) {
            return $output;
        }

        echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentional: User-controlled JavaScript
        return '';
    }

    /**
     * Execute CSS code
     *
     * @param array $snippet      Snippet data
     * @param bool  $returnOutput Whether to return output
     * @return string Output
     */
    private function executeCss(array $snippet, bool $returnOutput): string {
        $id   = 'wpos-snippet-' . esc_attr($snippet['id']);
        $code = $snippet['code'];

        // SECURITY: Prevent </style> breakout
        $code = str_ireplace('</style', '<\/style', $code);

        // SECURITY: Block @import to external domains (data exfiltration vector)
        $code = preg_replace('/@import\s+url\s*\(\s*[\'"]?\s*https?:\/\//i', '/* @import blocked */ url(', $code);
        $code = preg_replace('/@import\s+[\'"]https?:\/\//i', '/* @import blocked */ "', $code);

        $output = sprintf(
            '<style id="%s" type="text/css">%s%s%s</style>',
            $id,
            "\n",
            $code,
            "\n"
        );

        // Update last executed timestamp (throttled; see SnippetRepository)
        $this->repository->updateLastExecuted($snippet['id'], $snippet['last_executed'] ?? null);

        if ($returnOutput) {
            return $output;
        }

        echo $output; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Intentional: User-controlled CSS
        return '';
    }

    /**
     * Get snippet output for embedding (e.g., in Elementor widgets)
     *
     * @param int $id Snippet ID
     * @return string Output
     */
    public function getSnippetOutput(int $id): string {
        $snippet = $this->repository->getById($id);

        if (!$snippet || !$snippet['is_active']) {
            return '';
        }

        return $this->executeSnippet($snippet, true);
    }

    /**
     * Get snippet output by name
     *
     * @param string $name Snippet name
     * @return string Output
     */
    public function getSnippetOutputByName(string $name): string {
        $snippet = $this->repository->findByName($name);

        if (!$snippet || !$snippet['is_active']) {
            return '';
        }

        return $this->executeSnippet($snippet, true);
    }

    /**
     * Write an audit record for a resident (hook/shortcode) snippet execution.
     *
     * POLICY — deliberately not "every execution":
     *
     *   - FAILURES are always recorded. They are rare, and they are the runs
     *     someone will need to explain later.
     *   - SUCCESSES are recorded only when the snippet has `audit_runs` set,
     *     and then at most once per AUDIT_SAMPLE_INTERVAL.
     *
     * A resident snippet runs on every matching request. Logging every success
     * would mean an INSERT per page view per active snippet, which is a real
     * cost on a busy site and drowns the signal. One-shot runs, which are the
     * ones that actually change data, are always logged in full — see
     * OneShotExecutor.
     *
     * Never throws: a failure to audit must not take the site down.
     *
     * @param array       $snippet    Snippet data
     * @param string      $status     'success' or 'failed'
     * @param string|null $error      Error message, if any
     * @param string      $output     Captured output
     * @param float       $startedAt  microtime(true) at execution start
     */
    protected function auditRun(array $snippet, string $status, ?string $error, string $output, float $startedAt): void {
        if ($this->runs === null) {
            return;
        }

        try {
            if ($status !== 'failed') {
                if (empty($snippet['audit_runs'])) {
                    return;
                }

                $key = 'wpos_snpaudit_' . (int) $snippet['id'];
                if (get_transient($key)) {
                    return;
                }
                set_transient($key, 1, self::AUDIT_SAMPLE_INTERVAL);
            }

            $runUuid = $this->runs->start([
                'kind'           => $snippet['execution_type'] === 'shortcode' ? 'shortcode' : 'global',
                'snippet_id'     => (int) $snippet['id'],
                'snippet_name'   => $snippet['name'] ?? null,
                'language'       => $snippet['language'] ?? 'php',
                'code'           => $snippet['code'] ?? '',
                'description'    => $snippet['description'] ?? null,
                'trigger_source' => $snippet['execution_type'] === 'shortcode' ? 'shortcode' : 'hook',
                'trigger_hook'   => $snippet['hook_name'] ?? null,
                'trigger_actor'  => null,
            ]);

            if ($runUuid === false) {
                return;
            }

            $this->runs->finish($runUuid, [
                'status'      => $status,
                'output'      => $output,
                'php_errors'  => $error,
                // No change ledger for resident snippets: the ledger attaches
                // hooks to update_option/meta writes, which is not free to do
                // on every page load. One-shots always get one.
                'duration_ms' => (int) round((\microtime(true) - $startedAt) * 1000),
            ]);
        } catch (\Throwable $e) {
            // Auditing is best-effort for resident snippets; never let it
            // escalate into a site error.
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                \error_log('WPOS: snippet audit failed — ' . $e->getMessage());
            }
        }
    }

    /**
     * Generate a debug HTML comment (only in WP_DEBUG mode)
     *
     * @param string $message Debug message
     * @return string HTML comment or empty string
     */
    protected function debugComment(string $message): string {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            return '<!-- WPOS Snippet: ' . esc_html($message) . ' -->';
        }
        return '';
    }

}
