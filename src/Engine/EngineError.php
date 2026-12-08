<?php
/**
 * The refusal every engine component throws, shared by the builder engines
 * (Elementor today, Gutenberg next).
 *
 * Each engine has one final subclass that names its error registry (the
 * generated Contract\ErrorCodes::ALL of its spec) and its code prefix
 * (`el_`, `gb_`, ...). Status, retryable flag, message and hint come from
 * that registry, with {placeholders} filled from $data. Doors turn it into
 * the error envelope: REST answers HTTP status + envelope, MCP an isError
 * result whose text is the envelope JSON.
 *
 * The shared core never names a code itself: it asks for a role (internal,
 * invalid_input, too_large, busy, locked) and the engine's prefix makes the
 * code (codeOf()). Every registry therefore has a code for each CORE_ROLES
 * entry; the contract generator refuses a registry without them.
 *
 * Everything is resolved through late static binding, so `new` on, and the
 * static factories of, an engine's subclass always produce that subclass:
 * `catch (ElementorEngine\EngineError $e)` keeps catching every Elementor
 * refusal, including those raised by shared code on Elementor's behalf.
 *
 * @package WPOS\Engine
 */

namespace WPOS\Engine;

defined('ABSPATH') || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are internal: caught by the engine and returned as JSON data (or programmer errors), never printed as HTML.

abstract class EngineError extends \RuntimeException
{
    public const ROLE_INTERNAL = 'internal';
    public const ROLE_INVALID_INPUT = 'invalid_input';
    public const ROLE_TOO_LARGE = 'too_large';
    public const ROLE_BUSY = 'busy';
    public const ROLE_LOCKED = 'locked';

    /**
     * Roles the shared core raises; every engine registry has `<prefix><role>`
     * for each (kept equal to ContractGenerator::CORE_ROLES).
     */
    public const CORE_ROLES = [
        self::ROLE_INTERNAL,
        self::ROLE_INVALID_INPUT,
        self::ROLE_TOO_LARGE,
        self::ROLE_BUSY,
        self::ROLE_LOCKED,
    ];

    private string $errorCode;

    /** @var array<string,mixed> */
    private array $data;

    private ?string $hintText;

    private int $status;

    private bool $retryable;

    /**
     * The engine's error registry (its generated Contract\ErrorCodes::ALL).
     *
     * @return array<string,array{kind:string,status:?int,retryable:bool,message:string,hint:?string}>
     */
    abstract public static function registry(): array;

    /** The engine's code prefix, e.g. "el_". */
    abstract public static function prefix(): string;

    /** The engine's code for a core role: prefix() . $role. */
    public static function codeOf(string $role): string
    {
        return static::prefix() . $role;
    }

    /** The registry row of $code, or null when the engine does not know it. */
    public static function definition(string $code): ?array
    {
        return static::registry()[$code] ?? null;
    }

    /**
     * @param string $code a code of kind error or both in the engine's errors.json
     * @param array<string,mixed> $data placeholder values and machine data; travels as error.data
     * @param string|null $message overrides the registry message (still placeholder-filled)
     */
    public function __construct(string $code, array $data = [], ?string $message = null, ?\Throwable $previous = null)
    {
        $registry = static::registry();
        $def = $registry[$code] ?? null;
        if ($def === null || $def['kind'] === 'warning') {
            // A programming error: never leak an unregistered code to a caller.
            $data = ['bad_code' => $code] + $data;
            $code = static::codeOf(self::ROLE_INTERNAL);
            $def = $registry[$code];
            $message = null;
        }
        $this->errorCode = $code;
        $this->data = $data;
        $this->status = (int) $def['status'];
        $this->retryable = (bool) $def['retryable'];
        $this->hintText = $def['hint'] !== null ? self::fill($def['hint'], $data) : null;

        parent::__construct(self::fill($message ?? $def['message'], $data), 0, $previous);
    }

    /** @param array<string,mixed> $data */
    public static function make(string $code, array $data = [], ?string $message = null): static
    {
        return new static($code, $data, $message);
    }

    /**
     * The error of a core role in this engine's codes (codeOf()).
     *
     * @param array<string,mixed> $data
     */
    public static function ofRole(string $role, array $data = [], ?string $message = null, ?\Throwable $previous = null): static
    {
        return new static(static::codeOf($role), $data, $message, $previous);
    }

    /**
     * The placeholder every unbuilt method throws until its task replaces it
     * (<prefix>internal, message "not implemented: <where>").
     */
    public static function notImplemented(string $where): static
    {
        return new static(static::codeOf(self::ROLE_INTERNAL), ['not_implemented' => $where], 'not implemented: ' . $where);
    }

    /** <prefix>invalid_input with a reason. */
    public static function invalidInput(string $reason, array $data = []): static
    {
        return new static(static::codeOf(self::ROLE_INVALID_INPUT), ['reason' => $reason] + $data);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /** @return array<string,mixed> */
    public function data(): array
    {
        return $this->data;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function retryable(): bool
    {
        return $this->retryable;
    }

    public function hint(): ?string
    {
        return $this->hintText;
    }

    public function isNotImplemented(): bool
    {
        return isset($this->data['not_implemented']);
    }

    /**
     * The error envelope: {error: {code, message, hint, status, retryable, data}}.
     *
     * @return array{error:array{code:string,message:string,hint:?string,status:int,retryable:bool,data:?array}}
     */
    public function envelope(): array
    {
        return ['error' => [
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'hint' => $this->hintText,
            'status' => $this->status,
            'retryable' => $this->retryable,
            'data' => $this->data === [] ? null : $this->data,
        ]];
    }

    /**
     * Fill {name} placeholders from $data. Lists join with ", ", other
     * non-scalars are JSON. A placeholder with no value stays as written, so
     * a missing value is visible rather than silently blank.
     *
     * @param array<string,mixed> $data
     */
    public static function fill(string $template, array $data): string
    {
        return (string) preg_replace_callback('/\{([a-z_]+)\}/', static function (array $m) use ($data): string {
            if (!array_key_exists($m[1], $data)) {
                return $m[0];
            }
            $v = $data[$m[1]];
            if (is_bool($v)) {
                return $v ? 'true' : 'false';
            }
            if ($v === null) {
                return 'null';
            }
            if (is_scalar($v)) {
                return (string) $v;
            }
            if (is_array($v) && array_is_list($v) && array_filter($v, 'is_scalar') === $v) {
                return implode(', ', array_map('strval', $v));
            }
            return (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, $template);
    }

    /**
     * Assert that $class is an engine error class (for components given one).
     *
     * @return class-string<EngineError>
     */
    public static function assertClass(string $class): string
    {
        if (!is_subclass_of($class, self::class)) {
            throw new \InvalidArgumentException('not an engine error class: ' . $class);
        }
        return $class;
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
