<?php

declare(strict_types=1);

namespace Studio\Gesso\Cli;

use const E_USER_WARNING;
use const FILTER_VALIDATE_INT;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_DIRNAME;
use const PATHINFO_FILENAME;

use Faker\Factory as FakerFactory;
use RuntimeException;
use Studio\Gesso\Fuzz\ExplorationCaseKind;
use Studio\Gesso\Fuzz\ExplorationSkip;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\ExploredOperation;
use Studio\Gesso\Fuzz\FuzzGenerationException;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\Fuzz\ResponseSpecExplorationSkip;
use Studio\Gesso\Fuzz\SpecPathsPreflight;
use Studio\Gesso\Fuzz\UnsupportedPatternException;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\CliDocuments;
use Studio\Gesso\Internal\CliIo;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\JsonReportSpool;
use Studio\Gesso\Internal\TerminalText;
use Studio\Gesso\Internal\ToolVersion;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Throwable;

use function array_fill_keys;
use function array_keys;
use function array_unique;
use function array_values;
use function class_exists;
use function count;
use function explode;
use function fclose;
use function filter_var;
use function fopen;
use function fread;
use function implode;
use function in_array;
use function ini_get;
use function ini_set;
use function json_encode;
use function pathinfo;
use function preg_replace;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_contains;
use function str_replace;
use function stream_copy_to_stream;
use function strlen;
use function substr;

/**
 * Write the cases the whole-spec explorers generate as one JSON document, so
 * an SDK written in another language can replay them (issue #744).
 *
 * @phpstan-type FuzzExportOptions array{spec?: string, seed?: string, side?: string, cases?: string, format?: string, output_file?: string, operation_id?: list<string>, help?: bool, invalid_options?: list<string>}
 *
 * @internal The `gesso fuzz:export` CLI surface is the supported API.
 */
final class FuzzExportCommand
{
    use CliIo;

    public const JSON_SCHEMA_VERSION = 1;
    private const VALUE_OPTIONS = ['spec', 'seed', 'side', 'cases', 'format', 'output_file'];
    private const MAX_CAUSE = 300;
    private const SIDES = ['both', 'responses', 'requests'];
    private const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * The INI settings that change generated cases or their bytes: float
     * rendering in the validator's json_encode() and in query strings, and the
     * separator query strings and form bodies are built with. Pinned to PHP's
     * defaults so the export does not depend on php.ini. `arg_separator.input`
     * is per-directory and cannot be set here; form checks follow it, as PHP's
     * own form parsing does.
     */
    private const PINNED_INI = [
        'precision' => '14',
        'serialize_precision' => '-1',
        'arg_separator.output' => '&',
    ];

    /**
     * @param null|callable(string): void $stdoutWriter
     * @param null|callable(string): void $stderrWriter
     */
    public function __construct(
        private mixed $stdoutWriter = null,
        private mixed $stderrWriter = null,
        private readonly string $invocation = 'gesso fuzz:export',
    ) {}

    /**
     * @param list<string> $argv excluding the script name
     *
     * @return FuzzExportOptions
     */
    public static function parseArgv(array $argv): array
    {
        /** @var FuzzExportOptions */
        return ArgvParser::parse($argv, values: self::VALUE_OPTIONS, repeats: ['operation_id']);
    }

    public static function usage(string $invocation = 'gesso fuzz:export'): string
    {
        return <<<USAGE
            {$invocation} — export generated cases as JSON for non-PHP clients.

            Usage:
              {$invocation} --spec=<path> [options]

            Options:
              --spec=<path>        OpenAPI document to generate from (.json/.yaml/.yml).
              --seed=<int>         Global seed (default: 1). The same spec, seed,
                                   options and Gesso version give the same bytes.
              --side=<side>        both|responses|requests (default: both).
              --cases=<n>          Request cases per operation, for valid and for
                                   invalid cases each (default: 30).
              --format=json        Output format (default: json).
              --output-file=<path> Write the export there instead of stdout.
              --operation-id=<id>  Export only the operation with this operationId.
                                   Repeat the flag for more than one.
              --help               Show this message.

            Exit codes:
              0  The export was written. Skipped operations are listed in it.
              1  Case generation failed, or the export would contain no case.
              2  Command-line usage is invalid, the spec cannot be read, an
                 --operation-id names no exported operation, or the output file
                 or temporary directory cannot be written.

            USAGE;
    }

    /** @param FuzzExportOptions $options */
    public function run(array $options): int
    {
        if (($options['help'] ?? false) === true) {
            $this->writeStdout(self::usage($this->invocation));

            return self::EXIT_OK;
        }

        $invalid = $options['invalid_options'] ?? [];
        if ($invalid !== []) {
            return $this->usageError('Unknown argument(s): ' . implode(', ', $invalid));
        }
        if (($options['spec'] ?? '') === '') {
            return $this->usageError('--spec is required.');
        }
        $format = $options['format'] ?? 'json';
        if ($format !== 'json') {
            return $this->usageError("Unsupported --format={$format}.");
        }
        $side = $options['side'] ?? 'both';
        if (!in_array($side, self::SIDES, true)) {
            return $this->usageError(sprintf('Unsupported --side=%s. Use one of: %s.', $side, implode(', ', self::SIDES)));
        }
        $seed = filter_var($options['seed'] ?? '1', FILTER_VALIDATE_INT);
        if ($seed === false) {
            return $this->usageError('--seed must be an integer.');
        }
        $cases = filter_var($options['cases'] ?? '30', FILTER_VALIDATE_INT);
        if ($cases === false || $cases < 1) {
            return $this->usageError('--cases must be an integer of at least 1.');
        }
        $operationIds = $options['operation_id'] ?? [];
        if (in_array('', $operationIds, true)) {
            return $this->usageError('--operation-id requires an operation ID.');
        }
        $operationIds = array_values(array_unique($operationIds));

        /** @var string $specPath */
        $specPath = $options['spec'];
        $absolute = $this->absolutise($specPath);

        $previousIni = [];
        foreach (self::PINNED_INI as $key => $value) {
            $previousIni[$key] = (string) ini_get($key);
            ini_set($key, $value);
        }
        // Loader and generator warnings go to stderr: stdout carries only the
        // export. The spec loads twice (checked, then explored), so dedupe.
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[$message] = true;

            return true;
        }, E_USER_WARNING);

        try {
            try {
                $spec = CliDocuments::loadSpec($absolute, $specPath);
            } catch (Throwable $e) {
                return $this->usageError($e->getMessage());
            }

            $specName = pathinfo($absolute, PATHINFO_FILENAME);
            if ($operationIds !== []) {
                [$errors, $notes] = self::checkOperationIds($specName, $specPath, $spec, $operationIds);
                foreach ([...$errors, ...$notes] as $line) {
                    $this->writeStderr("[Gesso] {$line}\n");
                }
                if ($errors !== []) {
                    return self::EXIT_USAGE;
                }
            }
            // The explorers load their own copy; holding this one would add
            // the decoded document to the peak.
            unset($spec);
            $spool = new JsonReportSpool(self::JSON_FLAGS);
            // Up to the last member's value; the three lists follow in turn.
            $spool->write(substr(json_encode([
                'schema_version' => self::JSON_SCHEMA_VERSION,
                'tool' => ['name' => ToolVersion::PACKAGE, 'version' => ToolVersion::resolve()],
                'spec' => $specName,
                'seed' => $seed,
                'cases_per_operation' => $cases,
                'faker' => class_exists(FakerFactory::class),
            ], self::JSON_FLAGS), 0, -2) . ",\n    \"responses\": ");
            [$exported, $skips] = OpenApiSpecLoader::using(function () use ($spool, $absolute, $specName, $side, $cases, $seed, $operationIds): array {
                OpenApiSpecLoader::configure(pathinfo($absolute, PATHINFO_DIRNAME));
                $skips = [];
                if ($side !== 'requests') {
                    $skips = $this->addResponses($spool, $specName, $seed, $operationIds);
                }
                $exported = $spool->endList();
                $spool->write(",\n    \"requests\": ");
                if ($side !== 'responses') {
                    $skips = [
                        ...$skips,
                        ...$this->addRequests($spool, $specName, $cases, $seed, $operationIds, ExplorationCaseKind::Valid),
                        ...$this->addRequests($spool, $specName, $cases, $seed, $operationIds, ExplorationCaseKind::Invalid),
                    ];
                }
                $exported += $spool->endList();
                // The list is one level down: its lines get one indent.
                $spool->write(",\n    \"skips\": " . str_replace("\n", "\n    ", json_encode($skips, self::JSON_FLAGS, 511)) . "\n}\n");

                return [$exported, $skips];
            }, clearYamlOverride: true);
        } catch (Throwable $e) {
            $this->writeStderr(TerminalText::safe("[Gesso] {$e->getMessage()}\n" . self::causeLine($e->getPrevious())));

            return self::EXIT_FAILURE;
        } finally {
            restore_error_handler();
            foreach ($previousIni as $key => $value) {
                ini_set($key, $value);
            }
            foreach (array_keys($warnings) as $warning) {
                $this->writeStderr($warning . "\n");
            }
        }

        if ($exported === 0) {
            $this->writeStderr('[Gesso] ' . ($operationIds === [] ? 'The spec yields' : 'The selected operations yield') . " no case to export.\n");
            foreach ($skips as $skip) {
                $this->writeStderr(sprintf("[Gesso] Skipped %s %s %s: %s\n", $skip['scope'], $skip['method'], $skip['path'], $skip['reason']));
            }

            return self::EXIT_FAILURE;
        }

        try {
            $this->writeSpool($spool, $options['output_file'] ?? null);
        } catch (RuntimeException $e) {
            return $this->usageError($e->getMessage());
        }

        if ($skips !== []) {
            $this->writeStderr(sprintf(
                "[Gesso] %d declared request or response shape(s) skipped; see \"skips\" in the export.\n",
                count($skips),
            ));
        }

        return self::EXIT_OK;
    }

    /**
     * What stopped generation, on one line: the failed keyword and its schema
     * pointer when they are known, then the generator's message. The message
     * may quote a pattern of any length, so it is cut; the pointer comes first.
     */
    private static function causeLine(?Throwable $cause): string
    {
        if ($cause === null) {
            return '';
        }
        $constraint = $cause instanceof FuzzGenerationException || $cause instanceof UnsupportedPatternException
            ? $cause->failedConstraint()
            : null;
        $message = $cause->getMessage();
        if ($cause instanceof FuzzGenerationException) {
            // A request failure has its own `Case:` line, and on a response the
            // number is a place in the plan, not an index into the cases.
            $message = str_replace("valid case {$cause->caseIndex} ", 'a valid case ', $message);
        }
        $line = str_replace(["\r", "\n"], ' ', ($constraint === null ? '' : "{$constraint}: ") . $message);

        return 'Cause: ' . (preg_replace('/^(.{' . self::MAX_CAUSE . '}).+$/su', '$1…', $line) ?? substr($line, 0, self::MAX_CAUSE)) . "\n";
    }

    /** @return array<string, mixed> */
    private static function requestRecord(ExploredCase $case, ExploredOperation $operation, bool $generatesBody): array
    {
        // A null body is a JSON `null` when the operation generates bodies,
        // except in the probe that removes a required body. A null
        // `content_type` is what tells the reader to send no body.
        $removedBody = $case->kind === ExplorationCaseKind::Invalid &&
            $case->targetKeyword === 'required' &&
            $case->targetPointer === 'body';
        $hasBody = $generatesBody && !$removedBody;
        $isForm = ContentTypeMatcher::normalizeMediaType($case->contentType) === FormBodyDecoder::URLENCODED;

        return [
            'kind' => $case->kind->value,
            'target' => $case->kind === ExplorationCaseKind::Invalid ? self::target($case) : null,
            'method' => $operation->method,
            'path' => $operation->path,
            'operation_id' => $operation->operationId,
            'uri' => $case->uri(),
            // Cast so an empty map encodes as {}, not [].
            'path_params' => (object) $case->pathParams,
            'query' => (object) $case->query,
            'headers' => (object) $case->headers,
            'wire_headers' => (object) $case->wireHeaders(),
            'cookies' => (object) $case->cookies,
            'content_type' => $hasBody ? $case->contentType : null,
            // A form goes out as Gesso encodes it; the field object alone
            // leaves null-dropping and list encoding to the reader.
            'body' => $hasBody && $isForm ? $case->bodyAsString() : $case->body,
            'seed' => $case->seed,
            'case' => $case->caseIndex,
        ];
    }

    /**
     * What the invalid case broke. `targetPointer` is the location followed
     * by the pointer into the body or the parameter value (`query/a~1b`).
     *
     * @return array{location: string, parameter: ?string, pointer: string, keyword: ?string}
     */
    private static function target(ExploredCase $case): array
    {
        $target = (string) $case->targetPointer;
        $location = explode('/', $target, 2)[0];

        return [
            'location' => $location,
            'parameter' => $case->targetParameter,
            'pointer' => substr($target, strlen($location)),
            'keyword' => $case->targetKeyword,
        ];
    }

    /** @return array<string, mixed> */
    private static function responseSkip(ResponseSpecExplorationSkip $skip): array
    {
        return [
            'scope' => 'response',
            'method' => $skip->operation->method,
            'path' => $skip->operation->path,
            'operation_id' => $skip->operation->operationId,
            'status' => $skip->status,
            'content_type' => $skip->contentType,
            'reason' => $skip->reason,
        ];
    }

    /** @return array<string, mixed> */
    private static function requestSkip(ExplorationSkip $skip, ExplorationCaseKind $kind): array
    {
        return [
            'scope' => 'request.' . $kind->value,
            'method' => $skip->operation->method,
            'path' => $skip->operation->path,
            'operation_id' => $skip->operation->operationId,
            'status' => null,
            'content_type' => null,
            'reason' => $skip->reason,
        ];
    }

    /**
     * Match the selected IDs against the operations the explorers would
     * export, before anything is generated, so a typo cannot pass as an
     * export that is merely missing rows.
     *
     * @param array<string, mixed> $spec
     * @param list<string> $operationIds
     *
     * @return array{list<string>, list<string>} errors, then notes
     */
    private static function checkOperationIds(string $specName, string $specPath, array $spec, array $operationIds): array
    {
        $active = array_fill_keys($operationIds, []);
        $deprecated = $active;
        foreach (SpecPathsPreflight::validatedPaths($specName, $spec) as $path => $pathItem) {
            foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                $operation = ExploredOperation::fromDeclaration($specName, $path, $declared['method'], $declared['operation'], 0);
                if ($operation->operationId === null || !isset($active[$operation->operationId])) {
                    continue;
                }
                $label = "{$operation->method} {$path}";
                if ($operation->deprecated) {
                    $deprecated[$operation->operationId][] = $label;
                } else {
                    $active[$operation->operationId][] = $label;
                }
            }
        }

        $errors = [];
        $notes = [];
        foreach ($operationIds as $id) {
            if (count($active[$id]) > 1) {
                $notes[] = sprintf("operationId '%s' is declared by %d operations (%s); all are exported.", $id, count($active[$id]), implode(', ', $active[$id]));
            } elseif ($active[$id] !== []) {
                continue;
            } elseif ($deprecated[$id] !== []) {
                $errors[] = sprintf("Operation '%s' (%s) is deprecated; fuzz:export does not export deprecated operations.", $id, implode(', ', $deprecated[$id]));
            } else {
                $errors[] = sprintf(
                    "No operation in %s has operationId '%s'.%s",
                    $specPath,
                    $id,
                    str_contains($id, ',') ? ' --operation-id is not split on commas; repeat it for each ID.' : '',
                );
            }
        }

        return [$errors, $notes];
    }

    /**
     * @param list<string> $operationIds
     *
     * @return list<array<string, mixed>> the skips
     */
    private function addResponses(JsonReportSpool $spool, string $specName, int $seed, array $operationIds): array
    {
        $skips = [];
        foreach (OpenApiResponseExplorer::exploreSpec($specName, $seed)->includeOperations($operationIds)->generatedCases() as $generated) {
            if ($generated instanceof ResponseSpecExplorationSkip) {
                $skips[] = self::responseSkip($generated);

                continue;
            }
            ['operation' => $operation, 'declaredStatus' => $declaredStatus, 'case' => $case] = $generated;
            $spool->listItem([
                'method' => $operation->method,
                'path' => $operation->path,
                'operation_id' => $operation->operationId,
                'status' => $case->status,
                'declared_status' => $declaredStatus,
                'content_type' => $case->contentType,
                'seed' => $case->seed,
                'case' => $case->caseIndex,
                'pinned_branch' => $case->pinnedBranch,
                'body' => $case->body,
            ]);
        }

        return $skips;
    }

    /**
     * @param list<string> $operationIds
     *
     * @return list<array<string, mixed>> the skips
     */
    private function addRequests(JsonReportSpool $spool, string $specName, int $cases, int $seed, array $operationIds, ExplorationCaseKind $kind): array
    {
        // `uri` is the OAS Style Examples spelling, for any HTTP client.
        $plan = OpenApiSpecExplorer::explore($specName, $cases, $seed)
            ->includeOperations($operationIds)
            ->querySyntax(QuerySyntax::OpenApi)
            ->dispatchUsing(static function (ExploredCase $case, ExploredOperation $operation) use ($spool, $specName): null {
                $spool->listItem(self::requestRecord(
                    $case,
                    $operation,
                    OpenApiEndpointExplorer::generatesRequestBody($specName, $operation->method, $operation->path),
                ));

                return null;
            });
        if ($kind === ExplorationCaseKind::Invalid) {
            // Only carried into PHP assertions; the export does not include it.
            $plan->negativeCases([4]);
        }

        $skips = [];
        foreach ($plan->assertResponses()->skips as $skip) {
            $skips[] = self::requestSkip($skip, $kind);
        }

        return $skips;
    }

    /**
     * The export goes to `--output-file`, or to stdout when it is absent.
     *
     * @throws RuntimeException when the export cannot be written in full
     */
    private function writeSpool(JsonReportSpool $spool, ?string $outputFile): void
    {
        $stream = $spool->stream();
        if ($outputFile === null || $outputFile === '') {
            while (($chunk = (string) fread($stream, 65536)) !== '') {
                $this->writeStdout($chunk);
            }

            return;
        }
        $file = @fopen($this->absolutise($outputFile), 'wb');
        if ($file === false || stream_copy_to_stream($stream, $file) !== $spool->bytes() || !fclose($file)) {
            throw new RuntimeException(FailureCatalogue::tag('GSO010') . " Cannot write --output-file: {$outputFile}");
        }
    }
}
