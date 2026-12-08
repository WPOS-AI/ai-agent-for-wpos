<?php
/**
 * The client side of the editor runtime (02 §5.2-§5.4): mints runtime jobs and verifies the job ids that
 * come back with their results.
 *
 * A job is `common.json` `runtime_job` = `{job, url, expires_at, calls: [{fn, input}]}`:
 *
 * - `url` is the runtime page `admin-post.php?action=wpos_gb_runtime&wpos_gb_runtime=<token>`
 *   (Validate\RuntimeScreen), with a single-use `gb-runtime` token bound to (doc, base_hash)
 *   (Security\PreviewToken::mintRuntime(), P3-O2 gap 62). One page load runs every call of the job.
 * - `job` is base64url( HMAC-SHA256( "gb-job|" doc "|" base_hash "|" sha256(canonical_json(calls)) ) ) keyed
 *   with the site's MCP API key (02 §5.4). Nothing is stored for it: a result is matched to the state it
 *   was computed for by recomputing the id from (doc, base_hash, calls). The caller that verifies MUST
 *   rebuild exactly the calls it minted (same blocks, same order); normalizeCalls() makes the PHP shapes
 *   canonical (empty attrs are an object, inner_count an int) so both sides hash the same bytes.
 * - `calls[].input`: `validate` / `migrate` take block markup (a string); `materialize` takes
 *   `[{path, name, attrs, inner_count}]`. What each returns is runtime.js's (assets/gutenberg-engine).
 *
 * Results come back through the engine's typed tools (decision 8, 02 §5.4), never to this class:
 * materialize as one `gb_apply {doc, base_hash, ops: [{op: "set", target: path, html, job}]}`, validate as
 * `gb_validate {doc, job, results}`. runtime.js `wposGb.runJob()` builds exactly those inputs, so the
 * backend browser (DRIVER_SCRIPT below), the chat SPA host (runtime-host.js) and CI all write back alike.
 *
 * The plugin never waits for a driver. A driver gives up after TIMEOUT_MS and the job degrades to
 * gb_runtime_unavailable (the write stays unmaterialized / the verdict stays pending). job() itself throws
 * gb_runtime_unavailable when it cannot mint (no MCP API key, runtime page not served): callers that
 * should degrade rather than fail catch it and report unavailableWarning().
 *
 * Owner: GB-BRIDGE-CLIENT. Spec: 02 §5.2-§5.4.
 *
 * @package WPOS\GutenbergEngine\Validate
 */

namespace WPOS\GutenbergEngine\Validate;

defined('ABSPATH') || exit;

use WPOS\GutenbergEngine\Contract\ErrorCodes;
use WPOS\GutenbergEngine\Document\BaseHash;
use WPOS\GutenbergEngine\EngineError;
use WPOS\GutenbergEngine\Result;
use WPOS\Security\PreviewToken;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data, never printed as HTML.

final class EditorBridge
{
    /** The admin-post action of the runtime page (wp-admin/admin-post.php dispatches admin_post[_nopriv]_{action}). */
    public const ACTION = 'wpos_gb_runtime';

    /** The query parameter carrying the gb-runtime token. */
    public const PARAM = PreviewToken::RUNTIME_PARAM;

    /** runtime_job calls[].fn (common.json). */
    public const FNS = ['validate', 'materialize', 'migrate'];

    /** The runtime.js protocol: window.wposGb.version, and `v` of every postMessage. */
    public const PROTOCOL = 1;

    /** A driver's wall clock for one job (page load plus every call); past it the job is gb_runtime_unavailable. */
    public const TIMEOUT_MS = 45000;

    /** At most this many materialize blocks per call, and gb_apply ops per write-back (gb_apply ops maxItems). */
    public const MAX_BLOCKS = 200;

    /** The path syntax (common.json path). */
    private const PATH = '/^(0|[1-9][0-9]*)(\.(0|[1-9][0-9]*))*$/';

    /**
     * The fixed script the WPOS backend browser runs for a job (GB-BROWSER, 02 §5.3 driver 1) through
     * backend src/mcp/browser-runner/lib/runScript.js. runScript evaluates `code` as
     * `async (page, tools) => …`; the backend substitutes the one token `__WPOS_GB_INPUT__` with
     * JSON.stringify(JSON.stringify({doc, base_hash, runtime})) — a JS string literal, so the input is data,
     * never code — and runs the result. Nothing else in the script may change. The script returns
     * `{ok: true, job, writebacks: [{tool, input}], outputs, warnings}` or `{ok: false, error: {code, reason}}`;
     * the backend sends each write-back through the gateway as the named tool, in the same run.
     * spec/gutenberg-engine/reference/runtime-driver.js is this script with its contract; tests/browser runs it.
     */
    public const DRIVER_SCRIPT = <<<'JS'
async (page) => {
  const input = JSON.parse(__WPOS_GB_INPUT__);
  const runtime = input && input.runtime;
  const fail = (reason) => ({ ok: false, error: { code: 'gb_runtime_unavailable', reason } });
  if (!runtime || typeof runtime.url !== 'string' || !Array.isArray(runtime.calls)) return fail('bad_job');
  let target;
  try { target = new URL(runtime.url); } catch (e) { return fail('bad_job'); }
  if (!/^https?:$/.test(target.protocol) || !/\/admin-post\.php$/.test(target.pathname)
    || target.searchParams.get('action') !== 'wpos_gb_runtime') return fail('bad_job');
  const deadline = Date.now() + 45000;
  const left = () => Math.max(1000, deadline - Date.now());
  let response;
  try {
    response = await page.goto(target.href, { waitUntil: 'load', timeout: left() });
  } catch (e) { return fail('load_failed'); }
  if (!response || response.status() !== 200) return fail('http_' + (response ? response.status() : 0));
  try {
    await page.waitForFunction(() => window.wposGb && window.wposGb.version === 1, null, { timeout: left() });
    return await page.evaluate(
      ([job, ms]) => window.wposGb.runJob(job, { timeoutMs: ms }),
      [{ doc: input.doc, base_hash: input.base_hash, runtime }, left()]
    );
  } catch (e) { return fail('timeout'); }
}
JS;

    /** @var \Closure(string,string,?int):(array|\WP_Error) */
    private \Closure $mint;

    /** @var \Closure():string */
    private \Closure $secret;

    /** @var \Closure(string):string */
    private \Closure $url;

    /** @var \Closure():bool */
    private \Closure $served;

    /** @var \Closure(array):void */
    private \Closure $offer;

    /**
     * @param (callable(string,string,?int):(array|\WP_Error))|null $mint PreviewToken::mintRuntime
     * @param (callable():string)|null $secret the HMAC key (the site's MCP API key)
     * @param (callable(string):string)|null $url the runtime page URL for a token
     * @param (callable():bool)|null $served whether the runtime page is hooked (RuntimeScreen::register())
     * @param (callable(array):void)|null $offer hand the job to the chat SPA host (RuntimeHost::offer())
     */
    public function __construct(?callable $mint = null, ?callable $secret = null, ?callable $url = null, ?callable $served = null, ?callable $offer = null)
    {
        $this->mint = $mint !== null ? \Closure::fromCallable($mint)
            : static fn (string $doc, string $hash, ?int $ttl) => PreviewToken::mintRuntime($doc, $hash, $ttl);
        $this->secret = $secret !== null ? \Closure::fromCallable($secret)
            : static fn (): string => \WPOS\Chat\Security::getMcpApiKey();
        $this->url = $url !== null ? \Closure::fromCallable($url) : static fn (string $token): string => self::runtimeUrl(
            // wp-includes/link-template.php admin_url(): the site's own wp-admin, scheme 'admin'.
            admin_url('admin-post.php'),
            $token
        );
        // wp-admin/admin-post.php dispatches admin_post_nopriv_{action} / admin_post_{action} (02 §5.1).
        $this->served = $served !== null ? \Closure::fromCallable($served) : static fn (): bool => function_exists('has_action')
            && has_action('admin_post_nopriv_' . self::ACTION) !== false
            && has_action('admin_post_' . self::ACTION) !== false;
        $this->offer = $offer !== null ? \Closure::fromCallable($offer) : static function (array $entry): void {
            RuntimeHost::offer($entry);
        };
    }

    /**
     * A runtime_job {job, url, expires_at, calls} for $calls on $doc at $baseHash.
     *
     * @param list<array{fn:string,input:mixed}> $calls
     * @return array{job:string,url:string,expires_at:string,calls:list<array{fn:string,input:mixed}>}
     * @throws EngineError gb_invalid_input for malformed calls; gb_runtime_unavailable when no job can be issued
     */
    public function job(string $doc, string $baseHash, array $calls): array
    {
        $calls = self::normalizeCalls($calls);
        $secret = ($this->secret)();
        if ($secret === '') {
            throw self::unavailable('this site has no MCP API key to sign runtime jobs');
        }
        if (!($this->served)()) {
            throw self::unavailable('the runtime page is not served on this site');
        }
        $minted = ($this->mint)($doc, $baseHash, null);
        if (!is_array($minted) || !is_string($minted['token'] ?? null) || $minted['token'] === '') {
            throw self::unavailable('a runtime token could not be minted');
        }
        $job = [
            'job'        => self::signature($doc, $baseHash, $calls, $secret),
            'url'        => ($this->url)($minted['token']),
            'expires_at' => (string) ($minted['expires_at'] ?? ''),
            'calls'      => $calls,
        ];
        ($this->offer)([
            'doc'        => $doc,
            'base_hash'  => $baseHash,
            'runtime'    => $job,
            'token_hash' => self::tokenHash($minted['token']),
            'expires_in' => (int) ($minted['expires_in'] ?? PreviewToken::RUNTIME_MAX_TTL),
        ]);
        return $job;
    }

    /**
     * Whether $job is the job of ($doc, $baseHash, $calls).
     *
     * @param list<array{fn:string,input:mixed}> $calls
     */
    public function verifyJob(string $job, string $doc, string $baseHash, array $calls): bool
    {
        $secret = ($this->secret)();
        if ($secret === '' || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $job)) {
            return false;
        }
        try {
            $calls = self::normalizeCalls($calls);
        } catch (EngineError $e) {
            return false;
        }
        return hash_equals(self::signature($doc, $baseHash, $calls, $secret), $job);
    }

    // ─── pure static helpers ────────────────────────────────────────────

    /**
     * The job id of ($doc, $baseHash, $calls) under $secret: base64url(HMAC-SHA256), 43 characters.
     * $calls must already be normalizeCalls()' output.
     *
     * @param list<array{fn:string,input:mixed}> $calls
     */
    public static function signature(string $doc, string $baseHash, array $calls, string $secret): string
    {
        $digest = hash('sha256', (new BaseHash())->canonicalJson($calls));
        $mac = hash_hmac('sha256', 'gb-job|' . $doc . '|' . $baseHash . '|' . $digest, $secret, true);
        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    /**
     * Canonical calls: a list of {fn, input} in the given order. validate / migrate input is a string;
     * materialize input a non-empty list of {path, name, attrs, inner_count} (attrs an object, so `{}` and not
     * `[]` reaches the editor; inner_count an int ≥ 0).
     *
     * @param array<mixed> $calls
     * @return list<array{fn:string,input:mixed}>
     * @throws EngineError gb_invalid_input (reason "runtime_call")
     */
    public static function normalizeCalls(array $calls): array
    {
        if ($calls === [] || !array_is_list($calls)) {
            throw EngineError::invalidInput('runtime_call', ['detail' => 'a runtime job needs a list of calls']);
        }
        $out = [];
        foreach ($calls as $i => $call) {
            $fn = is_array($call) ? ($call['fn'] ?? null) : null;
            if (!is_string($fn) || !in_array($fn, self::FNS, true) || !array_key_exists('input', $call)) {
                throw EngineError::invalidInput('runtime_call', ['i' => $i, 'detail' => 'each call is {fn: validate|materialize|migrate, input}']);
            }
            $input = $call['input'];
            if ($fn !== 'materialize') {
                if (!is_string($input)) {
                    throw EngineError::invalidInput('runtime_call', ['i' => $i, 'detail' => "{$fn} takes block markup"]);
                }
                $out[] = ['fn' => $fn, 'input' => $input];
                continue;
            }
            if (!is_array($input) || $input === [] || !array_is_list($input) || count($input) > self::MAX_BLOCKS) {
                throw EngineError::invalidInput('runtime_call', ['i' => $i, 'detail' => 'materialize takes 1-' . self::MAX_BLOCKS . ' blocks']);
            }
            $blocks = [];
            foreach ($input as $b) {
                $path = is_array($b) ? ($b['path'] ?? null) : null;
                $name = is_array($b) ? ($b['name'] ?? null) : null;
                $attrs = is_array($b) ? ($b['attrs'] ?? []) : null;
                $inner = is_array($b) ? ($b['inner_count'] ?? 0) : null;
                if (is_object($attrs)) {
                    $attrs = (array) json_decode((string) json_encode($attrs), true);
                }
                if (!is_string($path) || !preg_match(self::PATH, $path) || !is_string($name) || $name === ''
                    || !is_array($attrs) || ($attrs !== [] && array_is_list($attrs)) || !is_int($inner) || $inner < 0) {
                    throw EngineError::invalidInput('runtime_call', ['i' => $i, 'detail' => 'a materialize block is {path, name, attrs, inner_count}']);
                }
                $blocks[] = ['path' => $path, 'name' => $name, 'attrs' => $attrs === [] ? new \stdClass() : $attrs, 'inner_count' => $inner];
            }
            $out[] = ['fn' => $fn, 'input' => $blocks];
        }
        return $out;
    }

    /** The runtime page URL for $token on the admin-post.php URL $adminPost. */
    public static function runtimeUrl(string $adminPost, string $token): string
    {
        $sep = str_contains($adminPost, '?') ? '&' : '?';
        return $adminPost . $sep . 'action=' . self::ACTION . '&' . self::PARAM . '=' . rawurlencode($token);
    }

    /** The key a job's pending SPA entry is kept under: sha256 of its token. */
    public static function tokenHash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** gb_runtime_unavailable (503, retryable) with a reason. */
    public static function unavailable(string $reason): EngineError
    {
        return EngineError::make(ErrorCodes::GB_RUNTIME_UNAVAILABLE, ['reason' => $reason]);
    }

    /**
     * The gb_runtime_unavailable warning for a write or a validation that needed a job and got none.
     *
     * @return array<string,mixed>
     */
    public static function unavailableWarning(string $reason, ?string $doc = null): array
    {
        return Result::blockWarning(ErrorCodes::GB_RUNTIME_UNAVAILABLE, ['reason' => $reason], null, null, null, $doc);
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
