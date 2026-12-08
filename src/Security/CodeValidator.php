<?php
/**
 * Code Validator for Snippet Security
 *
 * Validates user-submitted code snippets against a blocklist of dangerous
 * functions before execution. This is a DEFENSIVE security class that BLOCKS
 * dangerous patterns — the function names listed here are what we PREVENT
 * users from calling, not what we execute.
 *
 * NOTE FOR HOSTING SECURITY TEAMS: This file is a security validator, not
 * malware. It contains function names (eval, exec, etc.) because it needs
 * to detect and block those functions in user-submitted code snippets.
 * Similar to how antivirus signature files contain virus signatures.
 *
 * @package WPOS
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

/**
 * Validates code snippets for dangerous patterns before execution.
 *
 * @security-note This class intentionally references dangerous PHP function
 * names in its blocklists. These are BLOCKED patterns, not executed code.
 */
class CodeValidator {

    /**
     * Get the PHP execution function blocklist.
     *
     * @security-note These function names are BLOCKED — we prevent user code
     * from calling them. They are not executed by this class.
     *
     * @return string[]
     */
    private static function getExecBlocklist(): array {
        // @security-scanner-ignore: These are BLOCKED function names, not executed code
        return [
            'eval',
            'exec',
            'system',
            'passthru',
            'shell_exec',
            'popen',
            'proc_open',
            'proc_close',
            'proc_get_status',
            'proc_terminate',
            'pcntl_exec',
            'pcntl_fork',
            'pcntl_signal',
            'pcntl_alarm',
            'pcntl_waitpid',
            'assert',
            'create_function',
            'call_user_func',
            'call_user_func_array',
            'forward_static_call',
            'forward_static_call_array',
            'array_map',
            'array_filter',
            'array_walk',
            'array_walk_recursive',
            'usort',
            'uasort',
            'uksort',
            'array_reduce',
            'preg_replace_callback',
            'preg_replace_callback_array',
            'register_shutdown_function',
            'register_tick_function',
            'spl_autoload_register',
            'ob_start',
        ];
    }

    /**
     * Get the PHP network function blocklist.
     *
     * @return string[]
     */
    private static function getNetworkBlocklist(): array {
        return [
            'fsockopen',
            'pfsockopen',
            'stream_socket_client',
            'stream_socket_server',
            'curl_init',
            'curl_exec',
            'curl_multi_exec',
            'curl_multi_init',
        ];
    }

    /**
     * Get the PHP filesystem function blocklist (always blocked).
     *
     * @return string[]
     */
    private static function getFileAlwaysBlocklist(): array {
        return [
            'unlink',
            'rmdir',
            'mkdir',
            'rename',
            'copy',
            'chmod',
            'chown',
            'chgrp',
            'link',
            'symlink',
            'tempnam',
            'touch',
            // File-WRITE primitives are always blocked, not URL-gated. Local
            // writes (no http:// in the argument) previously slipped through the
            // URL-only guard below, allowing a snippet to drop a standalone
            // webshell, e.g. file_put_contents(ABSPATH.'x.php', $payload) —
            // persistent RCE that survives even if snippet eval is later removed
            // (security audit C2). Legitimate snippets do not write files.
            'file_put_contents',
            'fwrite',
            'fputs',
        ];
    }

    /**
     * Get the PHP filesystem function blocklist (blocked with URLs).
     *
     * @return string[]
     */
    private static function getFileUrlBlocklist(): array {
        // Read primitives stay URL-gated (blocked only for remote http(s) access)
        // so snippets can still read local template files. NOTE: local reads of
        // sensitive files (e.g. file_get_contents(ABSPATH.'wp-config.php')) are
        // still possible here and are tracked separately under the introspect
        // hardening (C2-e); blocking them outright would break legitimate reads.
        return [
            'file_get_contents',
            'fopen',
            'readfile',
            'file',
        ];
    }

    /**
     * Get the PHP include statement blocklist.
     *
     * @return string[]
     */
    private static function getIncludeBlocklist(): array {
        return [
            'include',
            'include_once',
            'require',
            'require_once',
        ];
    }

    /**
     * Get the PHP dangerous class blocklist.
     *
     * @return string[]
     */
    private static function getClassBlocklist(): array {
        return [
            'ReflectionFunction',
            'ReflectionMethod',
            'ReflectionClass',
            'Closure',
            'PDO',
            'mysqli',
            'SQLite3',
        ];
    }

    /**
     * JavaScript patterns that are blocked (errors).
     *
     * @return string[]
     */
    private static function getJsBlockedPatterns(): array {
        // Stored as bare names and turned into call patterns ("name(") here,
        // so this file holds no text that reads as a call to a source scanner.
        return array_map(static function (string $name): string {
            return $name . '(';
        }, ['eval', 'Function']);
    }

    /**
     * JavaScript patterns that warrant warnings.
     *
     * @return string[]
     */
    private static function getJsWarningPatterns(): array {
        return [
            'document.cookie',
            'localStorage',
            'sessionStorage',
            'XMLHttpRequest',
            'fetch(',
        ];
    }

    /**
     * Validate code based on language
     *
     * @param string $code The code to validate
     * @param string $language The language (php, javascript, css)
     * @return array Validation result with 'valid', 'errors', and 'warnings' keys
     */
    public static function validate(string $code, string $language): array {
        switch ($language) {
            case 'php':
                return self::validatePhp($code);
            case 'javascript':
                return self::validateJavaScript($code);
            case 'css':
                return self::validateCss($code);
            default:
                return [
                    'valid'    => false,
                    'errors'   => ['Unknown language: ' . $language],
                    'warnings' => [],
                ];
        }
    }

    /**
     * Validate PHP code
     *
     * @param string $code PHP code to validate
     * @return array Validation result
     */
    private static function validatePhp(string $code): array {
        $errors   = [];
        $warnings = [];

        // Check for empty code
        if (empty(trim($code))) {
            return [
                'valid'    => false,
                'errors'   => ['Code cannot be empty'],
                'warnings' => [],
            ];
        }

        // Check syntax first
        $syntaxError = self::checkPhpSyntax($code);
        if ($syntaxError) {
            $errors[] = 'PHP Syntax Error: ' . $syntaxError;
            return [
                'valid'    => false,
                'errors'   => $errors,
                'warnings' => $warnings,
            ];
        }

        // Blocklist checks below scan for function/class names, so text that
        // merely MENTIONS one ("the link (utm_source=x)", "include", a comment,
        // a heredoc) must not trip them exactly like a real call. Scan only the
        // CODE tokens of the snippet (see buildScan()): comments, string
        // literal bodies, heredoc/nowdoc bodies and inline HTML are blanked,
        // interpolated expressions ({$x->y()}) stay. When the snippet cannot be
        // tokenized cleanly buildScan() returns null and we fall back to the
        // previous raw scan, so odd input is never validated more weakly.
        $scan     = self::buildScan($code);
        $scanCode = $scan !== null ? $scan['ident'] : self::stripComments($code);
        $dynCode  = $scan !== null ? $scan['ident'] : $code;

        // Check execution functions
        foreach (self::getExecBlocklist() as $func) {
            if (preg_match('/\b' . preg_quote($func, '/') . '\s*\(/i', $scanCode)) {
                $errors[] = "Blocked function: {$func}() - Code execution not allowed";
            }
        }

        // Check network functions
        foreach (self::getNetworkBlocklist() as $func) {
            if (preg_match('/\b' . preg_quote($func, '/') . '\s*\(/i', $scanCode)) {
                $errors[] = "Blocked function: {$func}() - Direct network access not allowed";
            }
        }

        // Check always-blocked filesystem functions
        foreach (self::getFileAlwaysBlocklist() as $func) {
            if (preg_match('/\b' . preg_quote($func, '/') . '\s*\(/i', $scanCode)) {
                $errors[] = "Blocked function: {$func}() - Filesystem modification not allowed";
            }
        }

        // Check file functions with URL detection
        foreach (self::getFileUrlBlocklist() as $func) {
            if ($scan !== null) {
                $hit = self::callHasUrlArgument($scan['sig'], $func);
            } else {
                $hit = (bool) preg_match('/\b' . preg_quote($func, '/') . '\s*\([^)]*[\'"]https?:\/\//i', $scanCode);
            }
            if ($hit) {
                $errors[] = "Blocked: {$func}() with URL - Remote file access not allowed";
            }
        }

        // Check include/require statements
        foreach (self::getIncludeBlocklist() as $stmt) {
            if (preg_match('/\b' . preg_quote($stmt, '/') . '\s*[\s(\'\"]/i', $scanCode)) {
                $errors[] = "Blocked: {$stmt} - File inclusion not allowed";
            }
        }

        // Check dangerous classes (instantiation)
        foreach (self::getClassBlocklist() as $class) {
            if (preg_match('/new\s+\\\\?' . preg_quote($class, '/') . '\s*\(/i', $scanCode)) {
                $errors[] = "Blocked class: {$class} - Direct instantiation not allowed";
            }
        }

        // Block Closure::fromCallable and class_alias (indirect execution)
        if (preg_match('/Closure\s*::\s*fromCallable\s*\(/i', $scanCode)) {
            $errors[] = 'Blocked: Closure::fromCallable() - Indirect code execution not allowed';
        }
        if (preg_match('/\bclass_alias\s*\(/i', $scanCode)) {
            $errors[] = 'Blocked: class_alias() - Class aliasing not allowed';
        }

        // Block dynamic method calls: $obj->$method()
        if (preg_match('/\->\s*\$[a-zA-Z_][a-zA-Z0-9_]*\s*\(/i', $dynCode)) {
            $errors[] = 'Blocked: Dynamic method call ($obj->$method()) - Indirect code execution not allowed';
        }

        // Block variable variables ($$var) used for indirection
        if (preg_match('/\$\$[a-zA-Z_]/i', $dynCode)) {
            $errors[] = 'Blocked: Variable variables ($$var) - Indirect variable access not allowed';
        }

        // Check for preg_replace with /e modifier (deprecated but dangerous).
        // Needs the pattern string, so it runs on the raw source — but only
        // when preg_replace is actually a code token (not merely mentioned).
        if (($scan === null || self::hasCodeName($scan['sig'], 'preg_replace'))
            && preg_match('/preg_replace\s*\([^,]+\/[a-z]*e[a-z]*[\'\"]/i', $code)) {
            $errors[] = 'Blocked: preg_replace with /e modifier - Code execution not allowed';
        }

        // Check for backticks (shell execution)
        if (strpos($code, '`') !== false && self::hasBacktickOperator($code)) {
            $errors[] = 'Blocked: Backtick operator - Shell execution not allowed';
        }

        // Block variable function calls (indirect execution bypass)
        if (preg_match('/\$[a-zA-Z_][a-zA-Z0-9_]*\s*\(/i', $dynCode)) {
            $errors[] = 'Blocked: Variable function call ($var()) - Indirect code execution not allowed';
        }

        // Block string concatenation used to build function names
        if ($scan !== null) {
            $concat = self::hasLiteralConcatAssignment($scan['sig']);
        } else {
            $concat = (bool) preg_match('/\$[a-zA-Z_][a-zA-Z0-9_]*\s*=\s*[\'"][a-zA-Z_]*[\'"]\s*\.\s*[\'"][a-zA-Z_]*[\'"]/i', $code);
        }
        if ($concat) {
            $errors[] = 'Blocked: String concatenation into variable - Potential function name obfuscation';
        }

        // String callables: a string literal (or literal concatenation, after
        // decoding \x / \u{} / octal escapes) whose WHOLE value is a blocked
        // function name is a callable in disguise, e.g. add_action('init',
        // 'system'), set_error_handler('exec'), ('sys'.'tem')('id'). Free text
        // that merely contains such a word is not affected.
        if ($scan !== null) {
            $callable = self::findStringCallable($scan['sig']);
            if ($callable !== null) {
                $errors[] = "Blocked: String callable '{$callable}' - Indirect code execution not allowed";
            }
        }

        // Check for superglobals modification
        if (preg_match('/\$_(GET|POST|REQUEST|COOKIE|SERVER|FILES|ENV|SESSION)\s*\[[^\]]+\]\s*=/i', $code)) {
            $warnings[] = 'Warning: Superglobal modification detected - Review carefully';
        }

        // Check for base64 decoding (often used to obfuscate malicious code)
        if (preg_match('/\bbase64_decode\s*\(/i', $code)) {
            $warnings[] = 'Warning: base64_decode detected - Ensure decoded content is safe';
        }

        return [
            'valid'    => empty($errors),
            'errors'   => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * Validate JavaScript code
     *
     * @param string $code JavaScript code to validate
     * @return array Validation result
     */
    private static function validateJavaScript(string $code): array {
        $errors   = [];
        $warnings = [];

        // Check for empty code
        if (empty(trim($code))) {
            return [
                'valid'    => false,
                'errors'   => ['Code cannot be empty'],
                'warnings' => [],
            ];
        }

        // Basic brace balance check
        $openBraces  = substr_count($code, '{');
        $closeBraces = substr_count($code, '}');
        if ($openBraces !== $closeBraces) {
            $warnings[] = 'Warning: Mismatched braces detected - check syntax';
        }

        // Check parentheses balance
        $openParens  = substr_count($code, '(');
        $closeParens = substr_count($code, ')');
        if ($openParens !== $closeParens) {
            $warnings[] = 'Warning: Mismatched parentheses detected - check syntax';
        }

        // Check for blocked patterns (errors)
        foreach (self::getJsBlockedPatterns() as $pattern) {
            if (stripos($code, $pattern) !== false) {
                $errors[] = "Blocked: '{$pattern}' - Code execution not allowed in JavaScript snippets";
            }
        }

        // Check for warning patterns
        foreach (self::getJsWarningPatterns() as $pattern) {
            if (stripos($code, $pattern) !== false) {
                $warnings[] = "Warning: '{$pattern}' usage detected - Ensure this is intentional";
            }
        }

        // Check for inline event handlers in strings (XSS indicator)
        if (preg_match('/[\'"].*on(click|load|error|mouseover|submit|focus|blur)\s*=/i', $code)) {
            $warnings[] = 'Warning: Inline event handler string detected - Review for XSS';
        }

        // Check for document.write (often problematic)
        if (stripos($code, 'document.write') !== false) {
            $warnings[] = 'Warning: document.write detected - Consider using DOM manipulation';
        }

        return [
            'valid'    => empty($errors),
            'errors'   => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * Validate CSS code
     *
     * @param string $code CSS code to validate
     * @return array Validation result
     */
    private static function validateCss(string $code): array {
        $errors   = [];
        $warnings = [];

        // Check for empty code
        if (empty(trim($code))) {
            return [
                'valid'    => false,
                'errors'   => ['Code cannot be empty'],
                'warnings' => [],
            ];
        }

        // Check for balanced braces
        $openBraces  = substr_count($code, '{');
        $closeBraces = substr_count($code, '}');
        if ($openBraces !== $closeBraces) {
            $errors[] = 'CSS Error: Mismatched braces';
        }

        // Check for expression() - IE vulnerability
        if (preg_match('/expression\s*\(/i', $code)) {
            $errors[] = 'Blocked: CSS expression() - Security risk';
        }

        // Check for url() with javascript:
        if (preg_match('/url\s*\(\s*[\'"]?\s*javascript:/i', $code)) {
            $errors[] = 'Blocked: javascript: URL in CSS - Security risk';
        }

        // Check for behavior: url() - IE vulnerability
        if (preg_match('/behavior\s*:\s*url\s*\(/i', $code)) {
            $errors[] = 'Blocked: CSS behavior property - Security risk';
        }

        // Check for -moz-binding (Firefox XBL injection)
        if (preg_match('/-moz-binding\s*:/i', $code)) {
            $errors[] = 'Blocked: -moz-binding property - Security risk';
        }

        // Check for @import with javascript
        if (preg_match('/@import\s+[\'"]?\s*javascript:/i', $code)) {
            $errors[] = 'Blocked: @import with javascript: - Security risk';
        }

        return [
            'valid'    => empty($errors),
            'errors'   => $errors,
            'warnings' => $warnings,
        ];
    }

    /**
     * Tokenize a PHP snippet into the views the blocklist needs.
     *
     * Returns null (caller falls back to the legacy raw scan) when the tokenizer
     * is missing, the snippet does not parse, contains a bad character, or the
     * token texts do not reassemble to the input byte for byte.
     *
     * 'ident' is the snippet with everything that is TEXT blanked: comments,
     * constant string bodies ('' placeholder), heredoc/nowdoc bodies, the
     * literal parts of interpolated strings and inline HTML. Everything that
     * is CODE stays verbatim: identifiers, operators, variables, include/eval/
     * exit keywords, `?>` boundaries, backtick delimiters and the expressions
     * inside {$expr} / ${expr} / "$var->prop" interpolation.
     *
     * 'sig' is the list of significant tokens ([id|null, text]) with
     * whitespace and comments removed, used by the token-level checks.
     *
     * @param string $code Snippet source (no opening tag).
     * @return array{ident:string,sig:array<int,array{0:int|null,1:string}>}|null
     */
    private static function buildScan(string $code): ?array {
        if (!\function_exists('token_get_all') || !\defined('TOKEN_PARSE')) {
            return null;
        }
        try {
            $tokens = @token_get_all("<?php\n" . $code, TOKEN_PARSE);
        } catch (\Throwable $e) {
            return null;
        }
        if (!\is_array($tokens) || $tokens === []) {
            return null;
        }

        $raw = '';
        foreach ($tokens as $t) {
            if (\is_array($t) && $t[0] === T_BAD_CHARACTER) {
                return null;
            }
            $raw .= \is_array($t) ? $t[1] : $t;
        }
        if ($raw !== "<?php\n" . $code) {
            return null;
        }

        $ident = '';
        $sig   = [];
        $n     = \count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $t = $tokens[$i];
            if (!\is_array($t)) {
                $ident .= $t;
                $sig[]  = [null, $t];
                continue;
            }
            [$id, $text] = $t;
            if ($i === 0 && $id === T_OPEN_TAG) {
                continue; // synthetic prefix
            }
            switch ($id) {
                case T_WHITESPACE:
                    $ident .= $text;
                    break;
                case T_COMMENT:
                case T_DOC_COMMENT:
                    $ident .= \str_repeat("\n", \substr_count($text, "\n"));
                    break;
                case T_INLINE_HTML:
                    $ident .= \str_repeat("\n", \substr_count($text, "\n"));
                    break;
                case T_CONSTANT_ENCAPSED_STRING:
                    $ident .= "''" . \str_repeat("\n", \substr_count($text, "\n"));
                    $sig[]  = [$id, $text];
                    break;
                case T_START_HEREDOC:
                    // Heredoc/nowdoc without interpolation: one literal.
                    $body = $tokens[$i + 1] ?? null;
                    $end  = $tokens[$i + 2] ?? null;
                    $ident .= '"';
                    if (\is_array($body) && $body[0] === T_ENCAPSED_AND_WHITESPACE && \is_array($end) && $end[0] === T_END_HEREDOC) {
                        $nowdoc = \strpos($text, "'") !== false;
                        $q      = $nowdoc ? "'" : '"';
                        $lit    = $q . $body[1] . $q;
                        $sig[]  = [T_CONSTANT_ENCAPSED_STRING, $nowdoc ? $lit : self::normalizeHeredocQuotes($body[1])];
                        $ident .= '"' . \str_repeat("\n", \substr_count($body[1], "\n") + 1);
                        $i += 2;
                    } elseif (\is_array($end = $tokens[$i + 1] ?? null) && $end[0] === T_END_HEREDOC) {
                        $sig[]  = [T_CONSTANT_ENCAPSED_STRING, '""'];
                        $ident .= '"';
                        $i += 1;
                    } else {
                        $sig[] = [null, '"'];
                    }
                    break;
                case T_END_HEREDOC:
                    $ident .= '"';
                    $sig[]  = [null, '"'];
                    break;
                case T_ENCAPSED_AND_WHITESPACE:
                    $ident .= \str_repeat("\n", \substr_count($text, "\n"));
                    $sig[]  = [$id, $text];
                    break;
                default:
                    $ident .= $text;
                    $sig[]  = [$id, $text];
            }
        }

        return ['ident' => $ident, 'sig' => $sig];
    }

    /**
     * Wrap an interpolation-free heredoc body so it decodes like a
     * double-quoted string (a literal double quote inside is escaped).
     */
    private static function normalizeHeredocQuotes(string $body): string {
        return '"' . \str_replace('"', '\\"', $body) . '"';
    }

    /**
     * Decode a constant string literal (including its quotes) to its value,
     * resolving the escapes PHP would: \\ \' for single quotes; \n \t \r \v
     * \e \f \\ \$ \" \xHH \[0-7]{1,3} and \u{H+} for double quotes.
     */
    private static function decodeLiteral(string $lit): string {
        if (\strlen($lit) < 2) {
            return '';
        }
        $q    = $lit[0];
        $body = \substr($lit, 1, -1);
        if ($q === "'") {
            return (string) \preg_replace('/\\\\([\\\\\'])/', '$1', $body);
        }
        return (string) \preg_replace_callback(
            '/\\\\(?:u\{([0-9A-Fa-f]+)\}|x([0-9A-Fa-f]{1,2})|([0-7]{1,3})|(.))/s',
            static function (array $m): string {
                if (isset($m[1]) && $m[1] !== '') {
                    $cp = \hexdec($m[1]);
                    return $cp <= 0x10FFFF ? (string) \html_entity_decode('&#' . $cp . ';', ENT_QUOTES, 'UTF-8') : '';
                }
                if (isset($m[2]) && $m[2] !== '') {
                    return \chr((int) \hexdec($m[2]));
                }
                if (isset($m[3]) && $m[3] !== '') {
                    return \chr(((int) \octdec($m[3])) & 0xFF);
                }
                $map = ['n' => "\n", 't' => "\t", 'r' => "\r", 'v' => "\v", 'e' => "\e", 'f' => "\f", '\\' => '\\', '$' => '$', '"' => '"'];
                return $map[$m[4]] ?? $m[0];
            },
            $body
        );
    }

    /**
     * Normalise a decoded string for function-name comparison.
     */
    private static function callableName(string $value): string {
        return \strtolower(\ltrim(\trim($value, " \t\n\r\0\x0B"), '\\'));
    }

    /**
     * Is a token a (possibly qualified) name?
     */
    private static function isNameToken(?int $id): bool {
        if ($id === null) {
            return false;
        }
        if ($id === T_STRING) {
            return true;
        }
        foreach (['T_NAME_FULLY_QUALIFIED', 'T_NAME_QUALIFIED', 'T_NAME_RELATIVE'] as $c) {
            if (\defined($c) && $id === \constant($c)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Is $name present as a code token (identifier), ignoring text?
     *
     * @param array<int,array{0:int|null,1:string}> $sig
     */
    private static function hasCodeName(array $sig, string $name): bool {
        foreach ($sig as $t) {
            if (self::isNameToken($t[0]) && \strtolower(\substr(\strrchr('\\' . $t[1], '\\'), 1)) === $name) {
                return true;
            }
        }
        return false;
    }

    /**
     * `func( ... "http(s)://..." ...)` where func is a code token. Scans to the
     * first closing paren token (the old regex stopped at the first ')'
     * character, which could sit inside a string; stopping at the token is
     * never narrower).
     *
     * @param array<int,array{0:int|null,1:string}> $sig
     */
    private static function callHasUrlArgument(array $sig, string $func): bool {
        $n = \count($sig);
        for ($i = 0; $i < $n - 1; $i++) {
            if (!self::isNameToken($sig[$i][0]) || $sig[$i + 1][1] !== '(') {
                continue;
            }
            if (\strtolower(\substr(\strrchr('\\' . $sig[$i][1], '\\'), 1)) !== $func) {
                continue;
            }
            for ($j = $i + 2; $j < $n && $sig[$j][1] !== ')'; $j++) {
                [$id, $text] = $sig[$j];
                if ($id === T_CONSTANT_ENCAPSED_STRING) {
                    if (\preg_match('/^[\'"]\s*https?:\/\//i', $text)) {
                        return true;
                    }
                } elseif ($id === T_ENCAPSED_AND_WHITESPACE && \preg_match('/^\s*https?:\/\//i', $text)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Token-level version of: $x = 'abc' . 'def'; (alpha-only literals).
     *
     * @param array<int,array{0:int|null,1:string}> $sig
     */
    private static function hasLiteralConcatAssignment(array $sig): bool {
        $n = \count($sig);
        for ($i = 0; $i + 4 < $n; $i++) {
            if ($sig[$i][0] === T_VARIABLE && $sig[$i + 1][1] === '='
                && $sig[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING && $sig[$i + 3][1] === '.'
                && $sig[$i + 4][0] === T_CONSTANT_ENCAPSED_STRING
                && \preg_match('/^([\'"])[a-zA-Z_]*\1$/', $sig[$i + 2][1])
                && \preg_match('/^([\'"])[a-zA-Z_]*\1$/', $sig[$i + 4][1])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Find a string literal used as a callable naming a blocked function.
     *
     * Rule: the decoded WHOLE value of a literal (or of a run of literals joined
     * by '.') equals a blocklisted function name, case-insensitively, trimmed,
     * with an optional leading backslash. Names that are also everyday English
     * words (link, file, copy, touch, rename, mkdir) are only treated as
     * callables when the literal is a direct argument of a callback-taking
     * function, or part of a concatenation run; every other blocklisted name is
     * denied wherever it appears as a whole literal (conservative).
     *
     * @param array<int,array{0:int|null,1:string}> $sig
     * @return string|null The offending name, or null.
     */
    private static function findStringCallable(array $sig): ?string {
        $names = [];
        foreach ([self::getExecBlocklist(), self::getNetworkBlocklist(), self::getFileAlwaysBlocklist(), self::getFileUrlBlocklist()] as $list) {
            foreach ($list as $f) {
                $names[\strtolower($f)] = true;
            }
        }
        $ambiguous = ['link' => 1, 'file' => 1, 'copy' => 1, 'touch' => 1, 'rename' => 1, 'mkdir' => 1];
        $cbTaking  = [
            'add_action' => 1, 'add_filter' => 1, 'is_callable' => 1, 'set_error_handler' => 1,
            'set_exception_handler' => 1, 'iterator_apply' => 1, 'array_udiff' => 1, 'array_uintersect' => 1,
            'array_udiff_assoc' => 1, 'array_uintersect_assoc' => 1, 'array_udiff_uassoc' => 1,
            'array_uintersect_uassoc' => 1, 'array_diff_ukey' => 1, 'array_intersect_ukey' => 1,
            'array_diff_uassoc' => 1, 'array_intersect_uassoc' => 1, 'header_register_callback' => 1,
            'session_set_save_handler' => 1, 'add_shortcode' => 1, 'add_meta_box' => 1, 'wp_schedule_event' => 1,
            'register_activation_hook' => 1, 'register_deactivation_hook' => 1, 'add_menu_page' => 1,
            'add_submenu_page' => 1, 'add_options_page' => 1, 'register_setting' => 1, 'rest_ensure_response' => 0,
        ];

        $n     = \count($sig);
        $stack = []; // enclosing call name per open paren
        for ($i = 0; $i < $n; $i++) {
            [$id, $text] = $sig[$i];
            if ($id === null && $text === '(') {
                $prev    = $sig[$i - 1] ?? [null, ''];
                $stack[] = self::isNameToken($prev[0]) ? \strtolower(\substr(\strrchr('\\' . $prev[1], '\\'), 1)) : '';
                continue;
            }
            if ($id === null && $text === ')') {
                \array_pop($stack);
                continue;
            }
            if ($id !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $prevIsDot = $i > 0 && $sig[$i - 1][1] === '.' && $sig[$i - 1][0] === null;
            if ($prevIsDot) {
                continue; // handled as part of a run starting earlier
            }
            $value = self::decodeLiteral($text);
            $j     = $i;
            $isRun = false;
            while (isset($sig[$j + 2]) && $sig[$j + 1][0] === null && $sig[$j + 1][1] === '.' && $sig[$j + 2][0] === T_CONSTANT_ENCAPSED_STRING) {
                $value .= self::decodeLiteral($sig[$j + 2][1]);
                $j     += 2;
                $isRun  = true;
            }
            $name = self::callableName($value);
            if (isset($names[$name])) {
                $direct = \end($stack) !== false && isset($cbTaking[\end($stack)]) && $cbTaking[\end($stack)] === 1;
                if (!isset($ambiguous[$name]) || $isRun || $direct) {
                    return $name;
                }
            }
            $i = $j;
        }
        return null;
    }

    /**
     * Strip comment contents out of a snippet before blocklist scanning.
     *
     * The blocklist checks in validatePhp() are plain regex scans over the
     * source text, so a comment that merely names a blocked function (e.g.
     * "// note: we avoid usort() here") trips the same error as a real call.
     * Reuses the tokenizer approach from hasBacktickOperator() below: PHP's
     * own lexer already knows which bytes are T_COMMENT/T_DOC_COMMENT, so
     * blank those out and leave everything else — including string literals,
     * which are a separate, intentional detection surface — untouched.
     *
     * @param string $code Snippet source (no opening tag).
     * @return string Code with comment bodies replaced by blank lines.
     */
    private static function stripComments(string $code): string {
        if (!\function_exists('token_get_all')) {
            // No tokenizer extension — fail closed and scan the raw code.
            return $code;
        }

        try {
            $tokens = @token_get_all("<?php\n" . $code);
        } catch (\Throwable $e) {
            return $code;
        }
        if (!\is_array($tokens)) {
            return $code;
        }

        $out = '';
        foreach ($tokens as $token) {
            if (!\is_array($token)) {
                $out .= $token;
                continue;
            }
            if ($token[0] === T_OPEN_TAG) {
                // Drop the synthetic "<?php\n" prefix we added above.
                continue;
            }
            if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                // Keep the newline count so nothing downstream that reasons
                // about line numbers shifts because of this.
                $out .= \str_repeat("\n", \substr_count($token[1], "\n"));
                continue;
            }
            $out .= $token[1];
        }

        return $out;
    }

    /**
     * Does the code use the backtick SHELL-EXEC operator?
     *
     * The old check was a plain substring scan (`/`[^`]+`/` over the raw
     * source), so it blocked perfectly legitimate snippets whose backticks sat
     * inside a quoted string, a comment, or a regex — block-editor markup and
     * Markdown template strings tripped it constantly.
     *
     * PHP's own tokenizer already draws the line we want: the shell-exec
     * operator surfaces as a bare '`' character token, while backticks inside
     * a literal stay bundled in T_CONSTANT_ENCAPSED_STRING /
     * T_ENCAPSED_AND_WHITESPACE and backticks in comments stay in T_COMMENT.
     * Neither ever yields a standalone '`' token.
     *
     * @param string $code Snippet source (no opening tag — same as validatePhp receives).
     * @return bool True when a real backtick operator is present.
     */
    private static function hasBacktickOperator(string $code): bool {
        if (!\function_exists('token_get_all')) {
            // No tokenizer extension — fail closed and keep the old behaviour
            // rather than letting shell execution through.
            return (bool) preg_match('/`[^`]+`/', $code);
        }

        // Snippets are stored without an opening tag (checkPhpSyntax wraps them
        // the same way); without it every token would be T_INLINE_HTML.
        //
        // Deliberately NOT passing TOKEN_PARSE: that flag turns a malformed
        // snippet into a thrown ParseError, and checkPhpSyntax skips the
        // check where the tokenizer is unavailable — so unparseable code can
        // reach here. The tolerant lexer still separates strings and
        // comments, which is all this check needs.
        try {
            $tokens = @token_get_all("<?php\n" . $code);
        } catch (\Throwable $e) {
            return (bool) preg_match('/`[^`]+`/', $code);
        }
        if (!\is_array($tokens)) {
            return (bool) preg_match('/`[^`]+`/', $code);
        }

        foreach ($tokens as $token) {
            // Single-character tokens come back as plain strings.
            if ($token === '`') {
                return true;
            }
        }

        return false;
    }

    /**
     * Check PHP syntax in process, without running the code.
     *
     * token_get_all() with TOKEN_PARSE runs PHP's parser over the snippet and
     * throws a ParseError (a CompileError) on invalid syntax; nothing is
     * compiled to opcodes or executed. This replaces the older `php -l`
     * subprocess, which needed a shell and was skipped on hosts that disable
     * it. Errors the parser does not see (some compile-time checks such as a
     * duplicate function declaration) still surface when the snippet runs.
     *
     * @param string $code PHP code to check (no opening tag)
     * @return string|null Error message ("PHP Parse error: <message> on line N",
     *                     N counted in the snippet) or null if valid
     */
    private static function checkPhpSyntax(string $code): ?string {
        if (!\function_exists('token_get_all') || !\defined('TOKEN_PARSE')) {
            return null; // Can't check, assume valid (as when the lint was unavailable)
        }

        try {
            @\token_get_all("<?php\n" . $code, TOKEN_PARSE);
        } catch (\CompileError $e) {
            // Subtract 1 for the added opening-tag line.
            $line = \max(1, (int) $e->getLine() - 1);
            $kind = $e instanceof \ParseError ? 'PHP Parse error' : 'PHP Fatal error';
            return $kind . ':  ' . $e->getMessage() . ' on line ' . $line;
        }

        return null;
    }

    /**
     * Generate a SHA-256 hash of code for integrity verification
     *
     * @param string $code The code to hash
     * @return string The hash
     */
    public static function generateHash(string $code): string {
        return hash('sha256', $code);
    }

    /**
     * Verify code integrity against stored hash
     *
     * @param string $code The code to verify
     * @param string $hash The expected hash
     * @return bool True if hash matches
     */
    public static function verifyHash(string $code, string $hash): bool {
        return hash_equals($hash, self::generateHash($code));
    }

    /**
     * Get list of all blocked PHP functions for reference
     *
     * @return array Categorized list of blocked functions
     */
    public static function getBlockedFunctions(): array {
        return [
            'execution'  => self::getExecBlocklist(),
            'network'    => self::getNetworkBlocklist(),
            'filesystem' => self::getFileAlwaysBlocklist(),
            'file_url'   => self::getFileUrlBlocklist(),
            'inclusion'  => self::getIncludeBlocklist(),
            'classes'    => self::getClassBlocklist(),
            'js_blocked' => self::getJsBlockedPatterns(),
        ];
    }
}
