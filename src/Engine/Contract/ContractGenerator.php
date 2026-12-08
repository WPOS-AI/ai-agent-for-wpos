<?php
/**
 * Generates the PHP side of an engine's contracts from <spec>/contracts/
 * (errors.json, common.json, tools/*.json, and ability-scopes.json when the
 * engine has one): <out>/ErrorCodes.php and <out>/ToolContracts.php in the
 * engine's namespace. Shared by the engines; each engine's spec has a thin
 * configured subclass and a gen-php.php that calls run() (Elementor:
 * spec/elementor-engine/tools/PhpContractGenerator.php).
 *
 * The engine's GeneratedContractsTest compares files() byte for byte with
 * what is committed, so a contract change without a regeneration fails CI.
 *
 * Plain PHP, no WordPress, no Composer: it runs in php:8.2-cli. Its
 * namespace is under the plugin's autoload root, but the generator scripts
 * require this file directly.
 *
 * @package WPOS\Engine\Contract
 */

namespace WPOS\Engine\Contract;

defined('ABSPATH') || exit;

use InvalidArgumentException;
use RuntimeException;
use stdClass;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Dev CLI build tool run without WordPress: exception messages go to the terminal, never HTML.

class ContractGenerator
{
    /**
     * Roles the shared core raises (Engine\EngineError::CORE_ROLES): every
     * engine registry has <code prefix><role> for each, or generation fails.
     */
    public const CORE_ROLES = ['internal', 'invalid_input', 'too_large', 'busy', 'locked'];

    private string $specDir;

    private string $specPath;

    private string $namespace;

    private string $outDir;

    private string $codePrefix;

    private string $testPath;

    private string $scriptPath;

    /** @var array<string,mixed> stand-in for a recursive $ref when inlining */
    private array $recursionStub;

    /** @var list<string>|null product keys of ability-scopes.json; null = the engine has no ability-scopes.json */
    private ?array $abilityProducts;

    /**
     * @param string $specDir absolute path of the engine's spec directory (holds contracts/)
     * @param string $specPath the same, repo-relative, as the generated headers name it (e.g. "spec/elementor-engine")
     * @param string $namespace PHP namespace of the generated classes (e.g. "WPOS\\ElementorEngine\\Contract")
     * @param string $outDir repo-relative directory of the generated files (e.g. "src/ElementorEngine/Contract")
     * @param string $codePrefix every error code starts with it (e.g. "el_")
     * @param string $testPath repo-relative test that fails on stale files (named in the headers)
     * @param string $recursionDescription description of the stand-in for a recursive $ref
     * @param list<string>|null $abilityProducts version keys of ability-scopes.json (Elementor: elementor, pro); null = none
     * @param string|null $scriptPath repo-relative regeneration script; default <specPath>/tools/gen-php.php
     */
    public function __construct(
        string $specDir,
        string $specPath,
        string $namespace,
        string $outDir,
        string $codePrefix,
        string $testPath,
        string $recursionDescription,
        ?array $abilityProducts = null,
        ?string $scriptPath = null
    ) {
        if (preg_match('/^[a-z][a-z0-9]*_$/', $codePrefix) !== 1) {
            throw new InvalidArgumentException("bad code prefix {$codePrefix}");
        }
        $this->specDir = rtrim($specDir, '/');
        $this->specPath = trim($specPath, '/');
        $this->namespace = trim($namespace, '\\');
        $this->outDir = trim($outDir, '/');
        $this->codePrefix = $codePrefix;
        $this->testPath = $testPath;
        $this->scriptPath = $scriptPath ?? $this->specPath . '/tools/gen-php.php';
        $this->recursionStub = [
            'type' => 'object',
            'description' => $recursionDescription,
            'additionalProperties' => true,
        ];
        $this->abilityProducts = $abilityProducts === null ? null : array_values($abilityProducts);
    }

    public function errorCodesFile(): string
    {
        return $this->outDir . '/ErrorCodes.php';
    }

    public function toolContractsFile(): string
    {
        return $this->outDir . '/ToolContracts.php';
    }

    /** @return array<string,string> repo-relative path => file contents */
    public function files(): array
    {
        return [
            $this->errorCodesFile() => $this->errorCodesPhp(),
            $this->toolContractsFile() => $this->toolContractsPhp(),
        ];
    }

    /**
     * Write (or with $check, only compare) the generated files of $generators
     * under $repo; the body of an engine's gen-php.php.
     *
     * @param list<ContractGenerator> $generators
     * @param string $command the regeneration command named in the stale message
     * @param resource|null $stderr where the stale message goes (default STDERR)
     * @return int exit code: 0 current or written, 1 stale under $check
     */
    public static function run(array $generators, string $repo, bool $check, string $command, $stderr = null): int
    {
        $stale = [];
        foreach ($generators as $generator) {
            foreach ($generator->files() as $rel => $contents) {
                $path = $repo . '/' . $rel;
                $current = is_file($path) ? file_get_contents($path) : null;
                if ($current === $contents) {
                    continue;
                }
                if ($check) {
                    $stale[] = $rel;
                    continue;
                }
                if (!is_dir(dirname($path))) {
                    mkdir(dirname($path), 0775, true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Dev CLI build tool run without WordPress loaded; WP_Filesystem is unavailable.
                }
                file_put_contents($path, $contents);
                echo "wrote {$rel}\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Dev CLI build tool: plain-text terminal output, never HTML.
            }
        }

        if ($check && $stale !== []) {
            fwrite($stderr ?? STDERR, "stale generated files (run {$command}):\n  " . implode("\n  ", $stale) . "\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Dev CLI build tool writing to STDERR without WordPress loaded.
            return 1;
        }
        echo $check ? "generated files are current\n" : "done\n";
        return 0;
    }

    // ------------------------------------------------------------ inputs

    /** @return mixed */
    private function json(string $rel, bool $assoc = true)
    {
        $path = $this->specDir . '/' . $rel;
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("cannot read {$path}");
        }
        return json_decode($raw, $assoc, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<string> tool file names, sorted */
    private function toolFiles(): array
    {
        $files = glob($this->specDir . '/contracts/tools/*.json') ?: [];
        $names = array_map('basename', $files);
        sort($names, SORT_STRING);
        return $names;
    }

    // ------------------------------------------------------------ inlining

    /**
     * Replace every $ref with the definition it points at. A ref back into a
     * definition that is already being inlined (recursion) becomes $stub,
     * because an MCP schema cannot be infinite.
     *
     * Works on json_decode(..., false) values so empty objects stay objects.
     *
     * @param mixed $schema
     * @param array<string,mixed> $defs common.json $defs (objects)
     * @param array<string,mixed> $stub the stand-in for a recursive $ref
     * @param list<string> $stack
     * @return mixed
     */
    public static function inlineSchema($schema, $defs, array $stub, array $stack = [])
    {
        if (is_array($schema)) {
            return array_map(static fn ($v) => self::inlineSchema($v, $defs, $stub, $stack), $schema);
        }
        if (!$schema instanceof stdClass) {
            return $schema;
        }
        if (isset($schema->{'$ref'})) {
            $name = self::refName((string) $schema->{'$ref'});
            if (in_array($name, $stack, true)) {
                return (object) $stub;
            }
            if (!isset($defs->{$name})) {
                throw new RuntimeException("unresolved \$ref {$schema->{'$ref'}}");
            }
            $out = self::inlineSchema($defs->{$name}, $defs, $stub, array_merge($stack, [$name]));
            foreach (get_object_vars($schema) as $k => $v) {
                if ($k !== '$ref') {
                    $out->{$k} = self::inlineSchema($v, $defs, $stub, $stack);
                }
            }
            return $out;
        }
        $out = new stdClass();
        foreach (get_object_vars($schema) as $k => $v) {
            $out->{$k} = self::inlineSchema($v, $defs, $stub, $stack);
        }
        return $out;
    }

    /** The stand-in for a recursive $ref of this engine's contracts. */
    public function recursionStub(): array
    {
        return $this->recursionStub;
    }

    public static function refName(string $ref): string
    {
        if (preg_match('~^(?:\.\./)?(?:common\.json)?#/\$defs/([A-Za-z0-9_]+)$~', $ref, $m) !== 1) {
            throw new RuntimeException("unsupported \$ref {$ref}");
        }
        return $m[1];
    }

    /**
     * The MCP input schema of one tool contract: the contract's input_schema
     * with every $ref inlined.
     *
     * @return stdClass
     */
    public function mcpInputSchema(string $toolName)
    {
        $common = $this->json('contracts/common.json', false);
        $tool = $this->json("contracts/tools/{$toolName}.json", false);
        return self::inlineSchema($tool->input_schema, $common->{'$defs'}, $this->recursionStub);
    }

    // ------------------------------------------------------------ ErrorCodes.php

    private function errorCodesPhp(): string
    {
        $errors = $this->json('contracts/errors.json');
        $this->checkCodes($errors['codes']);
        $spec = $this->specPath;
        $script = $this->scriptPath;
        $test = $this->testPath;
        $ns = $this->namespace;
        $consts = '';
        $rows = '';
        foreach ($errors['codes'] as $c) {
            $const = strtoupper($c['code']);
            $consts .= "    public const {$const} = " . self::str($c['code']) . ";\n";
            $rows .= '        ' . self::str($c['code']) . " => [\n"
                . "            'kind' => " . self::str($c['kind']) . ",\n"
                . "            'status' => " . (isset($c['status']) ? (string) (int) $c['status'] : 'null') . ",\n"
                . "            'retryable' => " . (!empty($c['retryable']) ? 'true' : 'false') . ",\n"
                . "            'message' => " . self::str($c['message']) . ",\n"
                . "            'hint' => " . (isset($c['hint']) ? self::str($c['hint']) : 'null') . ",\n"
                . "        ],\n";
        }
        $version = (int) ($errors['version'] ?? 1);

        return strtr(<<<'PHP'
<?php
/**
 * GENERATED from {$spec}/contracts/errors.json by
 * {$script}. Do not edit: change the contract
 * and regenerate. {$test}
 * fails when this file is stale.
 *
 * @package {$ns}
 */

namespace {$ns};

defined('ABSPATH') || exit;

final class ErrorCodes
{
    public const VERSION = {$version};

{$consts}
    /**
     * Every code: kind (error|warning|both), HTTP status (null for warnings),
     * retryable, message and hint templates ({placeholder} filled from data).
     *
     * @var array<string,array{kind:string,status:?int,retryable:bool,message:string,hint:?string}>
     */
    public const ALL = [
{$rows}    ];
}

PHP, ['{$consts}' => $consts, '{$ns}' => $ns, '{$rows}' => $rows, '{$script}' => $script, '{$spec}' => $spec, '{$test}' => $test, '{$version}' => $version]);
    }

    // ------------------------------------------------------------ ToolContracts.php
    //
    // The `rest.path` values come verbatim from the contracts and start with
    // the backend's REST namespace (LegacyProtocol::NS_EWB_V2). They are wire
    // names shared with the backend, so they stay as they are here; the
    // generated header says so for reviewers.

    private function toolContractsPhp(): string
    {
        $commonObj = $this->json('contracts/common.json', false);
        $defsObj = $commonObj->{'$defs'};
        $scopes = $this->abilityProducts !== null ? $this->json('contracts/ability-scopes.json', false) : null;

        $tools = new stdClass();
        $names = [];
        foreach ($this->toolFiles() as $file) {
            $t = $this->json('contracts/tools/' . $file, false);
            $names[] = $t->name;
            $tools->{$t->name} = (object) [
                'name' => $t->name,
                'kind' => $t->kind,
                'scope' => $t->scope,
                'annotations' => $t->annotations,
                'description' => $t->description,
                'rest' => $t->rest,
                'cli' => $t->cli,
                'input_schema' => $t->input_schema,
                'output_schema' => $t->output_schema,
                'mcp_input_schema' => self::inlineSchema($t->input_schema, $defsObj, $this->recursionStub),
                'errors' => $t->errors,
            ];
        }
        $data = (object) [
            'tools' => $tools,
            'common_defs' => $defsObj,
        ];
        if ($scopes !== null) {
            $abilities = new stdClass();
            foreach (get_object_vars($scopes->abilities) as $id => $row) {
                $abilities->{$id} = (object) ['scope' => $row->scope, 'bypasses_draft' => !empty($row->bypasses_draft)];
            }
            $abilityScopes = new stdClass();
            foreach ($this->abilityProducts as $product) {
                $abilityScopes->{$product} = $scopes->{$product} ?? null;
            }
            $abilityScopes->default = $scopes->default;
            $abilityScopes->abilities = $abilities;
            $data->ability_scopes = $abilityScopes;
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (str_contains($json, "\nJSON")) {
            throw new RuntimeException('contract text collides with the nowdoc terminator');
        }
        $nameList = implode(",\n", array_map(static fn (string $n): string => '        ' . self::str($n), $names));
        $spec = $this->specPath;
        $script = $this->scriptPath;
        $test = $this->testPath;
        $ns = $this->namespace;
        if ($this->abilityProducts !== null) {
            $sources = "(tools/*.json, common.json,\n * ability-scopes.json)";
            $shape = implode('', array_map(static fn (string $p): string => $p . ':?string,', $this->abilityProducts));
            $abilityMethod = strtr(<<<'PHP'

    /** @return array{{$shape}default:string,abilities:array<string,array{scope:string,bypasses_draft:bool}>} */
    public static function abilityScopes(): array
    {
        return self::data()['ability_scopes'];
    }

PHP, ['{$shape}' => $shape]);
        } else {
            $sources = "(tools/*.json, common.json)";
            $abilityMethod = "\n";
        }

        return strtr(<<<'PHP'
<?php
/**
 * GENERATED from {$spec}/contracts/ {$sources} by {$script}. Do not
 * edit: change the contracts and regenerate.
 * {$test} fails when
 * this file is stale.
 *
 * The contracts are kept as JSON text so empty objects stay objects on the
 * way to MCP clients (json_decode(..., false)) while the engine reads them as
 * arrays. `mcp_input_schema` is `input_schema` with every $ref inlined
 * (06 §2); a recursive $ref (node → elements → node) is cut at the first
 * repeat with a plain object schema.
 *
 * Each tool's `rest.path` keeps the backend's REST namespace (see
 * WPOS\Core\LegacyProtocol::NS_EWB_V2): the backend calls these routes by
 * that name, so the paths are wire protocol and are renamed only together
 * with the backend.
 *
 * @package {$ns}
 */

namespace {$ns};

defined('ABSPATH') || exit;

final class ToolContracts
{
    /** Tool names, sorted. */
    public const NAMES = [
{$nameList},
    ];

    /** @var array<string,mixed>|null */
    private static ?array $assoc = null;

    /** @var \stdClass|null */
    private static ?\stdClass $objects = null;

    /** @return array<string,mixed> the whole contract set, objects as arrays */
    public static function data(): array
    {
        return self::$assoc ??= json_decode(self::JSON, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,mixed>|null one tool contract, or null for an unknown name */
    public static function tool(string $name): ?array
    {
        return self::data()['tools'][$name] ?? null;
    }

    /** @return array<string,mixed> common.json $defs */
    public static function commonDefs(): array
    {
        return self::data()['common_defs'];
    }
{$abilityMethod}
    /**
     * The MCP input schema of a tool as a JSON-ready value: top level is an
     * array (the SDK checks $schema['type']), nested empty objects stay
     * \stdClass so they encode as {}.
     *
     * @return array<string,mixed>
     */
    public static function mcpInputSchema(string $name): array
    {
        self::$objects ??= json_decode(self::JSON, false, 512, JSON_THROW_ON_ERROR);
        $schema = self::$objects->tools->{$name}->mcp_input_schema ?? null;
        if (!$schema instanceof \stdClass) {
            throw new \InvalidArgumentException('unknown tool ' . $name); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Programmer error with an internal tool name; never printed as HTML.
        }
        // A deep copy, so a caller cannot change the shared decoded tree.
        return get_object_vars(json_decode((string) json_encode($schema), false, 512, JSON_THROW_ON_ERROR));
    }

    private const JSON = <<<'JSON'
{$json}
JSON;
}

PHP, ['{$abilityMethod}' => $abilityMethod, '{$json}' => $json, '{$nameList}' => $nameList, '{$ns}' => $ns, '{$script}' => $script, '{$sources}' => $sources, '{$spec}' => $spec, '{$test}' => $test]);
    }

    // ------------------------------------------------------------ helpers

    /**
     * Every code carries the engine's prefix (no `el_` in another engine's
     * registry, and the reverse), is unique, and the core roles are there.
     *
     * @param list<array<string,mixed>> $codes
     */
    private function checkCodes(array $codes): void
    {
        $seen = [];
        foreach ($codes as $c) {
            $code = (string) ($c['code'] ?? '');
            if (!str_starts_with($code, $this->codePrefix) || strlen($code) === strlen($this->codePrefix)) {
                throw new RuntimeException("error code {$code} lacks the prefix {$this->codePrefix}");
            }
            if (isset($seen[$code])) {
                throw new RuntimeException("duplicate error code {$code}");
            }
            $seen[$code] = $c['kind'] ?? null;
        }
        foreach (self::CORE_ROLES as $role) {
            $code = $this->codePrefix . $role;
            if (!isset($seen[$code]) || $seen[$code] === 'warning') {
                throw new RuntimeException("errors.json has no error {$code}, which the shared engine core raises");
            }
        }
    }

    private static function str(string $s): string
    {
        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $s) . "'";
    }
}

// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
