<?php

declare(strict_types=1);

namespace Studio\Gesso\Cli;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_FILENAME;
use const SORT_STRING;

use JsonException;
use RuntimeException;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\CliDocuments;
use Studio\Gesso\Internal\CliIo;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\SpecDigest;
use Studio\Gesso\Internal\ToolVersion;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiPathItems;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Stubs\StubGenerator;
use Studio\Gesso\Validation\Request\ParameterCollector;
use Studio\Gesso\Validation\Support\MalformedSpecNode;
use Throwable;
use WeakMap;

use function array_column;
use function array_diff_key;
use function array_filter;
use function array_intersect;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function array_unique;
use function array_walk_recursive;
use function count;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_encode;
use function ksort;
use function max;
use function pathinfo;
use function rtrim;
use function serialize;
use function sprintf;
use function str_pad;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function strlen;
use function usort;

/**
 * Patch-coverage gate for a spec change (issue #475): the OpenAPI counterpart
 * of `diff-cover` / Codecov's patch status.
 *
 * It answers one question — "did this pull request change an operation that no
 * test exercises?" — by structurally diffing the current spec against a base
 * spec and joining the touched `(method, path, status, content-type)` tuples
 * against a `schema_version: 3` coverage document.
 *
 * Deliberately *not* a breaking-change detector. The diff is structural
 * ("did the resolved node change?"), never semantic ("is the change
 * backwards-incompatible?"); that classification belongs to dedicated diff
 * tools and would drag in a rule catalogue to maintain. Because both specs go
 * through {@see OpenApiSpecLoader}, a pure `$ref` reshuffle that resolves to
 * the same tree reads as unchanged.
 *
 * @phpstan-type GateOptions array{base_spec?: string, spec?: string, coverage?: string, spec_name?: string, format?: string, output_file?: string, config?: string, require_direct_validation?: bool, require_spec_digest?: bool, help?: bool, invalid_options?: list<string>}
 * @phpstan-type DigestCheck array{status: 'match'|'mismatch'|'mixed'|'missing'|'unobserved', code: ?string, docs_url: ?string}
 * @phpstan-type GateResponse array{status: string, content_type: string, change: 'added'|'changed'|'removed', scope: 'response'|'request', state: string, covered: bool, code: ?string, docs_url: ?string, directly_validated: ?bool}
 * @phpstan-type GateOperation array{endpoint: string, change: 'added'|'changed'|'removed', responses: list<GateResponse>}
 * @phpstan-type IndexedResponse array{status: string, content_type: string, hash: string}
 * @phpstan-type IndexedOperation array{endpoint: string, shape: string, responses: array<string, IndexedResponse>}
 *
 * @internal The `gesso coverage:gate` CLI surface is the supported API.
 */
final class CoverageGateCommand
{
    use CliIo;

    public const JSON_SCHEMA_VERSION = 2;
    public const EXIT_UNCOVERED_CHANGE = self::EXIT_FAILURE;
    private const CODE_UNCOVERED = 'GSO401';
    private const CODE_NOT_DIRECT = 'GSO411';
    private const EVIDENCE_MISSING_LINE = 'The coverage document does not record direct validation; rebuild it with this version of Gesso.';
    private const CODE_SPEC_MISMATCH = 'GSO412';
    private const CODE_SPEC_UNKNOWN = 'GSO413';

    /** What the resolver writes for a recursive reference with nothing beside it. */
    private const REFERENCE = ['$ref' => true, OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION => true, OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION => true];

    /** @var WeakMap<RecursiveSchema, array{string, list<RecursiveSchema>}> what {@see self::shape()} says of each */
    private readonly WeakMap $recursiveShapes;

    /** @var array<string, RecursiveSchema> the recursive schemas met so far in the document being indexed, by `$ref` */
    private array $recursive = [];

    /** @param null|callable(string): void $stdoutWriter */
    public function __construct(
        private mixed $stdoutWriter = null,
        private mixed $stderrWriter = null,
        private readonly string $invocation = 'gesso coverage:gate',
    ) {
        $this->recursiveShapes = new WeakMap();
    }

    /**
     * @param list<string> $argv excluding the script name
     *
     * @return GateOptions
     */
    public static function parseArgv(array $argv): array
    {
        /** @var GateOptions */
        return ArgvParser::parse($argv, flags: ['require_direct_validation', 'require_spec_digest'], values: ['base_spec', 'spec', 'coverage', 'spec_name', 'format', 'output_file', 'config']);
    }

    public static function usage(string $invocation = 'gesso coverage:gate'): string
    {
        return <<<USAGE
            {$invocation} — fail when this change touches an operation no test covers.

            Usage:
              {$invocation} --base-spec=<path> --spec=<path> --coverage=<path> [options]

            Options:
              --base-spec=<path>   Spec as it looks on the base branch. Local \$refs
                                   resolve from its own directory, so materialise the
                                   whole tree (`git worktree add /tmp/base origin/main`)
                                   unless the spec is a single self-contained file.
              --spec=<path>        Spec as it looks on this branch.
              --coverage=<path>    Coverage JSON (schema_version 3) written by the
                                   `coverage.report_output.json` setting or
                                   `gesso coverage:merge --report=json:<path>`. Defaults to
                                   `coverage.report_output.json` from gesso.php.
              --spec-name=<name>   Key under `specs` in the coverage document.
                                   Defaults to the --spec filename without extension.
              --format=text|markdown|json
                                   Output format (default: text). `markdown` is meant for
                                   \$GITHUB_STEP_SUMMARY, `json` for tooling.
              --output-file=<path> Write the report there instead of stdout.
              --config=<path>      gesso.php to default --coverage from (default:
                                   ./gesso.php when present). See docs/configuration.md.
              --require-direct-validation
                                   Also fail when a changed response was validated only
                                   through another declaration. [GSO411]
              --require-spec-digest
                                   Also fail when the coverage document was collected
                                   against a different spec than --spec, or does not
                                   record which spec it was collected against.
                                   [GSO412, GSO413]
              --help               Show this message.

            Exit codes:
              0  Every changed operation is covered (including "nothing changed").
              1  A changed operation has a response no test validated, or a --require-* check failed.
              2  Command-line usage is invalid, or a spec / coverage file cannot be read.

            USAGE;
    }

    /**
     * The digest of what this gate compares: two specs share it exactly when
     * the gate sees no change between them. Null when a path or media type is
     * not valid UTF-8.
     *
     * @param array<string, mixed> $spec resolved by {@see OpenApiSpecLoader}
     */
    public static function specDigest(array $spec): ?string
    {
        return self::digestOf((new self(stderrWriter: static fn() => null))->index($spec, ''));
    }

    /** @param GateOptions $options */
    public function run(array $options): int
    {
        if (($options['help'] ?? false) === true) {
            $this->writeStdout(self::usage($this->invocation));

            return self::EXIT_OK;
        }

        if (($options['config'] ?? null) === '') {
            return $this->usageError('--config must name a gesso.php file.');
        }

        try {
            $config = GessoConfig::load($options['config'] ?? null);
            YamlDocumentCache::useConfig($config);
        } catch (InvalidGessoConfigurationException $e) {
            return $this->usageError(FailureCatalogue::tag($e->failureCode) . ' ' . $e->getMessage());
        }
        // Only the coverage document defaults from the file: --spec-name keeps
        // following --spec, so a multi-spec project gating one spec per run
        // never reads another spec's key.
        if (($options['coverage'] ?? '') === '' && $config->has('coverage.report_output.json')) {
            $options['coverage'] = (string) $config->string('coverage.report_output.json');
        }

        $format = $options['format'] ?? 'text';
        $invalid = $options['invalid_options'] ?? [];
        if ($invalid !== []) {
            return $this->usageError('Unknown argument(s): ' . implode(', ', $invalid));
        }
        if (!in_array($format, ['text', 'markdown', 'json'], true)) {
            return $this->usageError("Unsupported --format={$format}.");
        }
        foreach (['base_spec', 'spec', 'coverage'] as $required) {
            if (($options[$required] ?? '') === '') {
                return $this->usageError('--' . str_replace('_', '-', $required) . ' is required.');
            }
        }

        /** @var string $basePath */
        $basePath = $options['base_spec'];
        /** @var string $headPath */
        $headPath = $options['spec'];
        /** @var string $coveragePath */
        $coveragePath = $options['coverage'];

        try {
            $baseIndex = $this->index(CliDocuments::loadSpec($this->absolutise($basePath), $basePath), $basePath);
            $headIndex = $this->index(CliDocuments::loadSpec($this->absolutise($headPath), $headPath), $headPath);
        } catch (InvalidOpenApiSpecException $e) {
            return $this->usageError(FailureCatalogue::tag('GSO011') . ' ' . $e->getMessage());
        } catch (Throwable $e) {
            return $this->usageError($e->getMessage());
        }

        $specName = $options['spec_name'] ?? pathinfo($this->absolutise($headPath), PATHINFO_FILENAME);

        try {
            $coverage = CliDocuments::loadCoverageSpec($this->absolutise($coveragePath), $coveragePath, $specName);
        } catch (Throwable $e) {
            return $this->usageError($e->getMessage());
        }
        $states = StubGenerator::statesFromCoverage($coverage);

        $requireSpecDigest = ($options['require_spec_digest'] ?? false) === true;
        $digestCheck = $requireSpecDigest ? $this->checkSpecDigest($coverage, $states, self::digestOf($headIndex)) : null;

        $requireDirect = ($options['require_direct_validation'] ?? false) === true;
        $operations = $this->diff($baseIndex, $headIndex, $states, $this->directEvidence($coverage), $requireDirect);

        $uncovered = 0;
        $notDirect = 0;
        $evidenceMissing = false;
        foreach ($operations as $operation) {
            foreach ($operation['responses'] as $response) {
                if (!$response['covered']) {
                    $uncovered++;
                }
                if ($response['code'] === self::CODE_NOT_DIRECT) {
                    $notDirect++;
                    $evidenceMissing = $evidenceMissing || $response['directly_validated'] === null;
                }
            }
        }

        $rendered = match ($format) {
            'markdown' => $this->renderMarkdown($operations, $uncovered, $notDirect, $evidenceMissing, $digestCheck),
            'json' => $this->renderJson($operations, $uncovered, $notDirect, $requireDirect, $requireSpecDigest, $digestCheck),
            default => $this->renderText($operations, $uncovered, $notDirect, $evidenceMissing, $digestCheck),
        };

        try {
            $this->writeReport($rendered, $options['output_file'] ?? null);
        } catch (RuntimeException $e) {
            return $this->usageError($e->getMessage());
        }

        return $uncovered === 0 && $notDirect === 0 && ($digestCheck['code'] ?? null) === null ? self::EXIT_OK : self::EXIT_UNCOVERED_CHANGE;
    }

    /** @param array<string, IndexedOperation> $index */
    private static function digestOf(array $index): ?string
    {
        $operations = [];
        foreach ($index as $endpoint => $operation) {
            $responses = array_map(static fn(array $response): string => $response['hash'], $operation['responses']);
            ksort($responses, SORT_STRING);
            $operations[$endpoint] = [$operation['shape'], $responses];
        }
        ksort($operations, SORT_STRING);

        // A path or media type that is not valid UTF-8 cannot be encoded.
        $encoded = json_encode([SpecDigest::VERSION, $operations], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $encoded === false ? null : hash('xxh128', $encoded);
    }

    /** @param null|DigestCheck $check */
    private static function describeDigestCheck(?array $check): ?string
    {
        return match ($check['status'] ?? null) {
            'mismatch' => 'Coverage report was collected against a different spec than --spec.',
            'mixed' => 'Coverage report merges workers that ran against different specs.',
            'missing' => 'Coverage report does not record which spec it was collected against. Enable `coverage.spec_digest` and rebuild it with this version of Gesso (every worker on the same version).',
            default => null,
        };
    }

    /**
     * A webhook name or callback expression in an address may hold `|`,
     * which would split the table cell.
     */
    private static function escapeCell(string $value): string
    {
        return str_replace(['|', "\n", "\r"], ['\\|', '<br>', ''], $value);
    }

    private static function notDirectLine(int $count): string
    {
        return sprintf(
            '%d changed response%s no direct validation on record.',
            $count,
            $count === 1 ? ' has' : 's have',
        );
    }

    /**
     * @param array<string, mixed> $coverage the coverage document's entry for the spec
     * @param array<string, string> $states
     *
     * @return DigestCheck
     */
    private function checkSpecDigest(array $coverage, array $states, ?string $head): array
    {
        $block = $coverage['spec_digest'] ?? null;
        $digests = is_array($block) ? $block['digests'] ?? null : null;
        $status = 'missing';
        if ($head !== null &&
            is_array($block) &&
            ($block['version'] ?? null) === SpecDigest::VERSION &&
            is_int($block['workers_missing'] ?? null) &&
            is_array($digests) &&
            array_is_list($digests) &&
            array_filter($digests, is_string(...)) === $digests) {
            $status = match (true) {
                count(array_unique($digests)) > 1 => 'mixed',
                $digests !== [] && $digests[0] !== $head => 'mismatch',
                $block['workers_missing'] !== 0 => 'missing',
                $digests !== [] => 'match',
                // No worker loaded the spec, so no test touched it and the
                // report holds nothing to reuse.
                array_intersect(['validated', 'violated', 'skipped'], $states) === [] => 'unobserved',
                default => 'missing',
            };
        }

        $code = match ($status) {
            'mismatch', 'mixed' => self::CODE_SPEC_MISMATCH,
            'missing' => self::CODE_SPEC_UNKNOWN,
            default => null,
        };

        return ['status' => $status, 'code' => $code, 'docs_url' => $code === null ? null : FailureCatalogue::docsUrl($code)];
    }

    /**
     * Fingerprint every declared operation and response tuple.
     *
     * `shape` covers the operation's *effective* request contract, not just
     * its own node: the operation minus its responses, plus the Path Item
     * fields it inherits (shared `parameters`, `servers`, …), plus the
     * security requirement that actually applies (operation-level, else the
     * root default) together with the `components.securitySchemes`
     * definitions it names. Those live outside the operation object but are
     * part of what the request validator enforces, so a change to any of them
     * makes every response of that operation worth re-testing.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, IndexedOperation>
     */
    private function index(array $spec, string $specPath): array
    {
        $this->recursive = [];
        // Webhook and callback operations are indexed under their address,
        // the path the coverage report gives them. A malformed node is left
        // out like a malformed `paths` entry, but announced: its operations
        // would otherwise read as deleted (or added) without a word.
        $pathItems = OpenApiPathItems::of($spec);
        foreach ($pathItems->defects as $defect) {
            $this->writeStderr(sprintf(
                "[Gesso] WARNING: spec '%s': %s is not an object (got %s); omitted from the gate.\n",
                $specPath,
                $defect['label'],
                MalformedSpecNode::describe($defect['node']),
            ));
        }
        $paths = $pathItems->withPaths($spec);
        $version = OpenApiVersion::fromSpec($spec);
        $dialect = OpenApiSchemaDialect::canonicalDialect(OpenApiSchemaDialect::fromSpec($spec, $version));
        $rootSecurity = $spec['security'] ?? null;
        $rootServers = $spec['servers'] ?? null;
        $components = is_array($spec['components'] ?? null) ? $spec['components'] : [];
        /** @var array<string, mixed> $securitySchemes */
        $securitySchemes = is_array($components['securitySchemes'] ?? null) ? $components['securitySchemes'] : [];
        $index = [];

        foreach ($paths as $path => $pathItem) {
            if (!is_array($pathItem)) {
                continue;
            }

            // Path Item fields the operations under it inherit. Everything
            // that is itself an operation is stripped so a sibling's change
            // does not leak into this operation's fingerprint. `parameters`
            // and `servers` are stripped too — both are fingerprinted per
            // operation, after their inheritance rules are applied.
            $inherited = $pathItem;
            unset($inherited['additionalOperations'], $inherited['parameters'], $inherited['servers']);
            foreach (OpenApiOperationResolver::FIXED_OPERATION_FIELDS as $field) {
                unset($inherited[$field]);
            }

            foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                $operation = $declared['operation'];
                if (!is_array($operation)) {
                    continue;
                }

                $method = $declared['method'];
                if (!OpenApiOperationResolver::isCoverageTracked($method, $declared['location'])) {
                    continue;
                }

                $endpoint = $method . ' ' . (string) $path;
                $ownShape = $operation;
                unset($ownShape['responses'], $ownShape['parameters'], $ownShape['servers']);
                $shape = [
                    $version->value,
                    $this->withDialects($ownShape, $dialect),
                    $inherited,
                    $this->withDialects($this->effectiveParameters($pathItem, $operation), $dialect, 1),
                    $this->effectiveServers($operation, $pathItem, $rootServers),
                    $this->effectiveSecurity($operation, $rootSecurity, $securitySchemes),
                ];

                $responses = [];
                /** @var array<string, mixed> $declaredResponses */
                $declaredResponses = is_array($operation['responses'] ?? null) ? $operation['responses'] : [];
                foreach ($declaredResponses as $status => $response) {
                    $status = (string) $status;
                    // Specification extensions are not responses; skipping them
                    // keeps this index aligned with the coverage tracker.
                    if (str_starts_with($status, 'x-')) {
                        continue;
                    }
                    if (!is_array($response)) {
                        continue;
                    }

                    $response = $this->withDialects($response, $dialect);
                    // Mirrors OpenApiCoverageTracker's declared-response walk:
                    // a response without `content` contributes a single
                    // `(status, '*')` tuple so 204s stay visible.
                    $content = is_array($response['content'] ?? null) ? $response['content'] : [];
                    if ($content === []) {
                        $key = $status . "\x1f" . OpenApiCoverageTracker::ANY_CONTENT_TYPE;
                        $responses[$key] = [
                            'status' => $status,
                            'content_type' => OpenApiCoverageTracker::ANY_CONTENT_TYPE,
                            'hash' => $this->fingerprint($response),
                        ];

                        continue;
                    }

                    $envelope = $response;
                    unset($envelope['content']);
                    foreach ($content as $contentType => $media) {
                        $contentType = (string) $contentType;
                        $responses[$status . "\x1f" . $contentType] = [
                            'status' => $status,
                            'content_type' => $contentType,
                            'hash' => $this->fingerprint([$envelope, $media]),
                        ];
                    }
                }

                $index[$endpoint] = [
                    'endpoint' => $endpoint,
                    'shape' => $this->fingerprint($shape),
                    'responses' => $responses,
                ];
            }
        }

        return $index;
    }

    /**
     * Only visit schema-bearing OpenAPI fields. The keys in a map are
     * user-chosen names, including the two levels of a callback (name
     * and expression). Examples, extensions and other data stay literal.
     *
     * @param array<mixed> $node
     *
     * @return array<mixed>
     */
    private function withDialects(array $node, string $default, int $mapDepth = 0): array
    {
        foreach ($node as $key => $child) {
            if (!is_array($child)) {
                continue;
            }

            if ($mapDepth > 0) {
                $node[$key] = $this->withDialects($child, $default, $mapDepth - 1);
            } elseif ($key === 'schema' || $key === 'itemSchema') {
                if ($child === [] || !array_is_list($child)) {
                    $node[$key] = $this->schemaDialects($child, $default);
                }
            } elseif ($key === 'callbacks') {
                $node[$key] = $this->withDialects($child, $default, 2);
            } elseif (in_array($key, ['headers', 'content', 'encoding', 'parameters', 'responses', 'additionalOperations'], true)) {
                $node[$key] = $this->withDialects($child, $default, 1);
            } elseif ($key === 'requestBody' || in_array($key, OpenApiOperationResolver::FIXED_OPERATION_FIELDS, true)) {
                $node[$key] = $this->withDialects($child, $default);
            }
        }

        return $node;
    }

    /**
     * Use the document default at the schema root only. Nested resources
     * inherit from there and can declare a different dialect of their own.
     *
     * @param array<mixed> $schema
     *
     * @return array<mixed>
     */
    private function schemaDialects(array $schema, ?string $default = null): array
    {
        if ($default !== null && !array_key_exists('$schema', $schema)) {
            $schema['$schema'] = $default;
        } elseif (is_string($schema['$schema'] ?? null) && OpenApiSchemaDialect::isSupported($schema['$schema'])) {
            $schema['$schema'] = OpenApiSchemaDialect::canonicalDialect($schema['$schema']);
        }

        foreach ($schema as $keyword => $child) {
            if (!is_array($child)) {
                continue;
            }

            [$single, $collection] = OpenApiRefResolver::subschemaPosition($keyword, $child);
            if ($single) {
                $schema[$keyword] = $this->schemaDialects($child);
            } elseif ($collection) {
                foreach ($child as $key => $entry) {
                    if (is_array($entry)) {
                        $schema[$keyword][$key] = $this->schemaDialects($entry);
                    }
                }
            }
        }

        return $schema;
    }

    /**
     * The parameters that actually apply, merged the way
     * {@see ParameterCollector::collect()}
     * merges them: an operation-level entry replaces the Path Item entry with
     * the same `in` + `name`. Fingerprinting the two lists separately would
     * flag a change to an already-overridden Path Item parameter, even though
     * the request validator never sees it.
     *
     * @param array<string, mixed> $pathItem
     * @param array<string, mixed> $operation
     *
     * @return array<string, mixed>
     */
    private function effectiveParameters(array $pathItem, array $operation): array
    {
        $merged = [];
        $unkeyable = 0;

        foreach ([$pathItem['parameters'] ?? [], $operation['parameters'] ?? []] as $index => $source) {
            if (!is_array($source)) {
                // Malformed node: keep it in the fingerprint rather than
                // dropping it, so a change to it still reads as a change.
                $merged['!' . $index] = $source;

                continue;
            }

            foreach ($source as $parameter) {
                $key = is_array($parameter) &&
                    is_string($parameter['in'] ?? null) &&
                    is_string($parameter['name'] ?? null)
                        ? $parameter['in'] . ':' . $parameter['name']
                        : '#' . $unkeyable++;
                $merged[$key] = $parameter;
            }
        }

        return $merged;
    }

    /**
     * The servers that actually apply. `servers` is not inherited additively:
     * an Operation Object's array overrides the Path Item's, which overrides
     * the root's, so only one of the three is ever in force. Fingerprinting
     * the levels separately would both miss a root-only change and flag a
     * Path Item change an operation already overrides.
     *
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $pathItem
     */
    private function effectiveServers(array $operation, array $pathItem, mixed $rootServers): mixed
    {
        if (array_key_exists('servers', $operation)) {
            return $operation['servers'];
        }
        if (array_key_exists('servers', $pathItem)) {
            return $pathItem['servers'];
        }

        return $rootServers;
    }

    /**
     * The security requirement that actually applies, resolved to the scheme
     * definitions it names. An operation-level `security` — including an
     * explicit `[]` opting out — overrides the root default, matching how
     * the request validator selects it.
     *
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $securitySchemes
     */
    private function effectiveSecurity(array $operation, mixed $rootSecurity, array $securitySchemes): mixed
    {
        $security = array_key_exists('security', $operation) ? $operation['security'] : $rootSecurity;
        if (!is_array($security)) {
            return $security;
        }

        $schemes = [];
        foreach ($security as $requirement) {
            if (!is_array($requirement)) {
                continue;
            }
            foreach (array_keys($requirement) as $name) {
                $name = (string) $name;
                $schemes[$name] = $securitySchemes[$name] ?? null;
            }
        }

        return [$security, $schemes];
    }

    /**
     * @param array<string, IndexedOperation> $base
     * @param array<string, IndexedOperation> $head
     * @param array<string, string> $states
     * @param array<string, bool> $direct
     *
     * @return list<GateOperation>
     */
    private function diff(array $base, array $head, array $states, array $direct, bool $requireDirect): array
    {
        $operations = [];

        foreach ($head as $endpoint => $current) {
            $previous = $base[$endpoint] ?? null;
            $shapeChanged = $previous !== null && $previous['shape'] !== $current['shape'];

            $touched = [];
            foreach ($current['responses'] as $key => $response) {
                $before = $previous['responses'][$key] ?? null;
                if ($previous !== null && !$shapeChanged && $before !== null && $before['hash'] === $response['hash']) {
                    continue;
                }
                $state = $states[$endpoint . "\x1f" . $key] ?? 'uncovered';
                $covered = $state === 'validated';
                $directlyValidated = $direct[$endpoint . "\x1f" . $key] ?? null;
                $scope = $before !== null && $before['hash'] === $response['hash'] ? 'request' : 'response';
                // Issue #1013: a request-only change leaves the response
                // schema as it was, so any validation of the row retests it.
                $code = match (true) {
                    !$covered => self::CODE_UNCOVERED,
                    $requireDirect && $scope === 'response' && $directlyValidated !== true => self::CODE_NOT_DIRECT,
                    default => null,
                };
                $touched[] = [
                    'status' => $response['status'],
                    'content_type' => $response['content_type'],
                    'change' => $before === null ? 'added' : 'changed',
                    // Only the request contract changed: the response is in
                    // scope because its operation is, not because it moved.
                    'scope' => $scope,
                    'state' => $state,
                    'covered' => $covered,
                    'code' => $code,
                    'docs_url' => $code === null ? null : FailureCatalogue::docsUrl($code),
                    'directly_validated' => $directlyValidated,
                ];
            }

            // A tuple the change deletes is still a structural change worth
            // showing, but it cannot be tested any more, so it never fails
            // the gate.
            foreach ($previous['responses'] ?? [] as $key => $response) {
                if (isset($current['responses'][$key])) {
                    continue;
                }
                $touched[] = [
                    'status' => $response['status'],
                    'content_type' => $response['content_type'],
                    'change' => 'removed',
                    'scope' => 'response',
                    'state' => 'removed',
                    'covered' => true,
                    'code' => null,
                    'docs_url' => null,
                    'directly_validated' => null,
                ];
            }

            if ($previous !== null && $touched === []) {
                continue;
            }

            usort($touched, static fn(array $a, array $b): int => strcmp(
                $a['status'] . ' ' . $a['content_type'],
                $b['status'] . ' ' . $b['content_type'],
            ));

            $operations[] = [
                'endpoint' => $endpoint,
                'change' => $previous === null ? 'added' : 'changed',
                'responses' => $touched,
            ];
        }

        foreach ($base as $endpoint => $previous) {
            if (isset($head[$endpoint])) {
                continue;
            }
            $operations[] = ['endpoint' => $endpoint, 'change' => 'removed', 'responses' => []];
        }

        usort($operations, static fn(array $a, array $b): int => strcmp($a['endpoint'], $b['endpoint']));

        return $operations;
    }

    /**
     * Read each row's `directly_validated` out of a coverage document, keyed
     * like {@see StubGenerator::statesFromCoverage()}. A row that does not
     * carry a boolean (a report from before the field) has no entry.
     *
     * @param array<string, mixed> $spec
     *
     * @return array<string, bool>
     */
    private function directEvidence(array $spec): array
    {
        $direct = [];
        foreach (is_array($spec['endpoints'] ?? null) ? $spec['endpoints'] : [] as $endpoint) {
            if (!is_array($endpoint) || !is_string($endpoint['method'] ?? null) || !is_string($endpoint['path'] ?? null)) {
                continue;
            }
            foreach (is_array($endpoint['responses'] ?? null) ? $endpoint['responses'] : [] as $response) {
                if (is_array($response) && is_string($response['status_key'] ?? null) && is_string($response['content_type_key'] ?? null) && is_bool($response['directly_validated'] ?? null)) {
                    $direct[$endpoint['method'] . ' ' . $endpoint['path'] . "\x1f" . $response['status_key'] . "\x1f" . $response['content_type_key']] = $response['directly_validated'];
                }
            }
        }

        return $direct;
    }

    /**
     * Fingerprint of a resolved node. A recursive schema behind it counts by
     * its own shape and by the order it is met in, so neither its name nor the
     * file it is in is a change.
     */
    private function fingerprint(mixed $node): string
    {
        $shapes = [$this->shape($node)];
        if ($shapes[0][1] === []) {
            return $shapes[0][0];
        }

        $numbers = [];
        $graph = [];
        for ($i = 0; isset($shapes[$i]); $i++) {
            [$hash, $schemas] = $shapes[$i];
            $graph[] = $hash;
            foreach ($schemas as $schema) {
                if (!isset($numbers[$schema->name])) {
                    $numbers[$schema->name] = count($shapes);
                    // Without its origin, or it would count as a reference to itself.
                    $shapes[] = $this->recursiveShapes[$schema] ??= $this->shape(array_diff_key($schema->schema(), [OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION => true]));
                }
                $graph[] = $numbers[$schema->name];
            }
        }

        return hash('xxh128', implode(' ', $graph));
    }

    /**
     * Order-insensitive hash of a node: object keys sort, array order is
     * kept. With it, the recursive schemas the node refers to.
     *
     * @return array{string, list<RecursiveSchema>}
     */
    private function shape(mixed $node): array
    {
        $recursive = [];
        $canonical = $this->canonicalize($node, $recursive);

        try {
            $encoded = json_encode(
                $canonical,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException) {
            // Bytes that are not valid UTF-8, such as a YAML `!!binary` example.
            $encoded = serialize($canonical);
        }

        return [hash('xxh128', $encoded), array_column($recursive, 1)];
    }

    /** @param array<string, array{int, RecursiveSchema}> $recursive the recursive schemas met so far, by name, with their number */
    private function canonicalize(mixed $node, array &$recursive): mixed
    {
        if ($node instanceof RecursiveSchema) {
            $this->meet($node);
            // A schema that only names another one is that schema.
            while (($named = $node->schema()[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION] ?? null) instanceof RecursiveSchema && array_diff_key($node->schema(), self::REFERENCE) === []) {
                $node = $named;
            }

            // Neither its name nor the file it is in changes what it accepts.
            return ($recursive[$node->name] ??= [count($recursive), $node])[0];
        }
        if (!is_array($node)) {
            return $node;
        }

        $source = $node;
        $before = $recursive;
        // Where a schema was declared does not change what it accepts. Nor does
        // the component name of a `oneOf` / `anyOf` entry, unless it is also a
        // value of a `discriminator` beside it.
        if (isset($node['discriminator'])) {
            $node['discriminator'] = [$node['discriminator'], array_map(
                static fn(mixed $entry): mixed => $entry[OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION] ?? null,
                [...(array) ($node['oneOf'] ?? []), ...(array) ($node['anyOf'] ?? [])],
            )];
        }
        unset($node[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION], $node[OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION]);
        if (array_key_exists(OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION, $node)) {
            unset($node['$ref']);
        }
        if (!array_is_list($node)) {
            ksort($node);
        }
        foreach ($node as $key => $child) {
            $node[$key] = $this->canonicalize($child, $recursive);
        }

        // Outside every `$ref` target the resolver writes a recursive schema
        // out once, which means the same as the reference it leaves elsewhere.
        if ($this->recursive !== [] && is_array($origin = $source[OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION] ?? null)) {
            $written = $this->recursive[implode('#', $origin)] ?? null;
            $implicitName = [OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION => true];
            if ($written !== null && array_diff_key($source, $implicitName) === $written->schema()) {
                $recursive = $before;

                return $this->canonicalize([OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION => $written], $recursive);
            }
        }

        return $node;
    }

    /** Remember a recursive schema and all it leads to. */
    private function meet(RecursiveSchema $schema): void
    {
        $queue = [$schema];
        while ($queue !== []) {
            $next = array_pop($queue);
            if (isset($this->recursive[$next->ref])) {
                continue;
            }
            $this->recursive[$next->ref] = $next;
            $definition = $next->schema();
            array_walk_recursive($definition, static function (mixed $value) use (&$queue): void {
                if ($value instanceof RecursiveSchema) {
                    $queue[] = $value;
                }
            });
        }
    }

    /**
     * @param list<GateOperation> $operations
     * @param null|DigestCheck $digestCheck
     */
    private function renderJson(array $operations, int $uncovered, int $notDirect, bool $requireDirect, bool $requireSpecDigest, ?array $digestCheck): string
    {
        $document = [
            'schema_version' => self::JSON_SCHEMA_VERSION,
            'tool' => ['name' => ToolVersion::PACKAGE, 'version' => ToolVersion::resolve()],
            'summary' => ['operations' => count($operations), 'uncovered' => $uncovered, 'not_directly_validated' => $notDirect],
            'require_direct_validation' => $requireDirect,
            'require_spec_digest' => $requireSpecDigest,
            'operations' => $operations,
        ];
        if ($digestCheck !== null) {
            $document['report'] = ['spec_digest' => $digestCheck];
        }

        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param list<GateOperation> $operations
     * @param null|DigestCheck $digestCheck
     */
    private function renderText(array $operations, int $uncovered, int $notDirect, bool $evidenceMissing, ?array $digestCheck): string
    {
        $digestLine = self::describeDigestCheck($digestCheck);
        $digestLine = $digestLine === null ? '' : $digestLine . ' ' . FailureCatalogue::tag((string) $digestCheck['code']) . "\n";
        if ($operations === []) {
            return $digestLine . "[Gesso] No operation changed against the base spec.\n";
        }

        $changed = 0;
        $width = 0;
        foreach ($operations as $operation) {
            if ($operation['change'] !== 'removed') {
                $changed++;
            }
            foreach ($operation['responses'] as $response) {
                $width = max($width, strlen($this->describeResponse($response)));
            }
        }

        $lines = [sprintf(
            '[Gesso] %d operation%s changed against the base spec:',
            $changed,
            $changed === 1 ? '' : 's',
        ), ''];

        foreach ($operations as $operation) {
            if ($operation['change'] === 'removed') {
                $lines[] = sprintf('  %s    removed from the spec (not testable)', $operation['endpoint']);

                continue;
            }
            $lines[] = '  ' . $operation['endpoint'];
            foreach ($operation['responses'] as $response) {
                $lines[] = sprintf(
                    '    %s    %s',
                    str_pad($this->describeResponse($response), $width),
                    $this->describeState($response) . ($response['code'] !== null ? ' ' . FailureCatalogue::tag($response['code']) : '')
                    . ($response['scope'] === 'request' ? ' (request change)' : ''),
                );
            }
        }

        $lines[] = '';
        if ($digestLine !== '') {
            $lines[] = rtrim($digestLine);
        }
        $lines[] = $uncovered === 0
            ? 'All changed responses are covered.'
            : sprintf(
                '%d changed response%s not covered by any test.',
                $uncovered,
                $uncovered === 1 ? ' is' : 's are',
            );
        if ($notDirect > 0) {
            $lines[] = self::notDirectLine($notDirect);
        }
        if ($evidenceMissing) {
            $lines[] = self::EVIDENCE_MISSING_LINE;
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<GateOperation> $operations
     * @param null|DigestCheck $digestCheck
     */
    private function renderMarkdown(array $operations, int $uncovered, int $notDirect, bool $evidenceMissing, ?array $digestCheck): string
    {
        $lines = ['### Gesso spec patch coverage', ''];
        $digestLine = self::describeDigestCheck($digestCheck);
        if ($digestLine !== null) {
            $lines[] = sprintf('**%s** ([%s](%s))', $digestLine, (string) $digestCheck['code'], (string) $digestCheck['docs_url']);
            $lines[] = '';
        }
        if ($operations === []) {
            $lines[] = 'No operation changed against the base spec.';

            return implode("\n", $lines) . "\n";
        }

        $lines[] = $uncovered === 0
            ? 'All changed responses are covered.'
            : sprintf(
                '**%d changed response%s not covered by any test.**',
                $uncovered,
                $uncovered === 1 ? ' is' : 's are',
            );
        if ($notDirect > 0) {
            $lines[] = '';
            $lines[] = '**' . self::notDirectLine($notDirect) . '**';
            if ($evidenceMissing) {
                $lines[] = '';
                $lines[] = self::EVIDENCE_MISSING_LINE;
            }
        }
        $lines[] = '';
        $lines[] = '| Operation | Change | Response | Coverage |';
        $lines[] = '| --- | --- | --- | --- |';

        foreach ($operations as $operation) {
            if ($operation['responses'] === []) {
                $lines[] = sprintf('| `%s` | %s | — | — |', self::escapeCell($operation['endpoint']), $operation['change']);

                continue;
            }
            foreach ($operation['responses'] as $response) {
                $lines[] = sprintf(
                    '| `%s` | %s | `%s` | %s |',
                    self::escapeCell($operation['endpoint']),
                    $response['change'] . ($response['scope'] === 'request' ? ' (request)' : ''),
                    $this->describeResponse($response),
                    $this->describeState($response) . ($response['code'] !== null ? sprintf(' ([%s](%s))', $response['code'], (string) $response['docs_url']) : ''),
                );
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param GateResponse $response */
    private function describeResponse(array $response): string
    {
        return $response['content_type'] === OpenApiCoverageTracker::ANY_CONTENT_TYPE
            ? $response['status'] . ' (no content)'
            : $response['status'] . ' ' . $response['content_type'];
    }

    /** @param GateResponse $response */
    private function describeState(array $response): string
    {
        return match ($response['state']) {
            'validated' => $response['code'] === self::CODE_NOT_DIRECT ? 'covered, NOT DIRECT' : 'covered',
            'violated' => 'VIOLATED',
            'skipped' => 'SKIPPED',
            'removed' => 'removed (not testable)',
            default => 'UNCOVERED',
        };
    }
}
