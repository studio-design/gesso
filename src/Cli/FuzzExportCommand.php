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
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;
use Studio\Gesso\Fuzz\OpenApiSpecExplorer;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\Fuzz\ResponseSpecExplorationSkip;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\CliDocuments;
use Studio\Gesso\Internal\CliIo;
use Studio\Gesso\Internal\JsonReportSpool;
use Studio\Gesso\Internal\ToolVersion;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Throwable;

use function array_keys;
use function class_exists;
use function count;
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
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function str_replace;
use function stream_copy_to_stream;
use function substr;

/**
 * Write the cases the whole-spec explorers generate as one JSON document, so
 * an SDK written in another language can replay them (issue #744).
 *
 * @phpstan-type FuzzExportOptions array{spec?: string, seed?: string, side?: string, cases?: string, format?: string, output_file?: string, help?: bool, invalid_options?: list<string>}
 *
 * @internal The `gesso fuzz:export` CLI surface is the supported API.
 */
final class FuzzExportCommand
{
    use CliIo;

    public const JSON_SCHEMA_VERSION = 1;
    private const VALUE_OPTIONS = ['spec', 'seed', 'side', 'cases', 'format', 'output_file'];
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
        return ArgvParser::parse($argv, values: self::VALUE_OPTIONS);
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
              --help               Show this message.

            Exit codes:
              0  The export was written. Skipped operations are listed in it.
              1  Case generation failed, or the export would contain no case.
              2  Command-line usage is invalid, the spec cannot be read, or the
                 output file or temporary directory cannot be written.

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
                CliDocuments::loadSpec($absolute, $specPath);
            } catch (Throwable $e) {
                return $this->usageError($e->getMessage());
            }

            $specName = pathinfo($absolute, PATHINFO_FILENAME);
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
            [$exported, $skips] = OpenApiSpecLoader::using(function () use ($spool, $absolute, $specName, $side, $cases, $seed): array {
                OpenApiSpecLoader::configure(pathinfo($absolute, PATHINFO_DIRNAME));
                $skips = [];
                if ($side !== 'requests') {
                    $skips = $this->addResponses($spool, $specName, $seed);
                }
                $exported = $spool->endList();
                $spool->write(",\n    \"requests\": ");
                if ($side !== 'responses') {
                    $skips = [
                        ...$skips,
                        ...$this->addRequests($spool, $specName, $cases, $seed, ExplorationCaseKind::Valid),
                        ...$this->addRequests($spool, $specName, $cases, $seed, ExplorationCaseKind::Invalid),
                    ];
                }
                $exported += $spool->endList();
                // The list is one level down: its lines get one indent.
                $spool->write(",\n    \"skips\": " . str_replace("\n", "\n    ", json_encode($skips, self::JSON_FLAGS, 511)) . "\n}\n");

                return [$exported, $skips];
            }, clearYamlOverride: true);
        } catch (Throwable $e) {
            $this->writeStderr("[Gesso] {$e->getMessage()}\n");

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
            $this->writeStderr("[Gesso] The spec yields no case to export.\n");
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
            'method' => $operation->method,
            'path' => $operation->path,
            'operation_id' => $operation->operationId,
            'uri' => $case->uri(),
            // Cast so an empty map encodes as {}, not [].
            'path_params' => (object) $case->pathParams,
            'query' => (object) $case->query,
            'headers' => (object) $case->headers,
            'cookies' => (object) $case->cookies,
            'content_type' => $hasBody ? $case->contentType : null,
            // A form goes out as Gesso encodes it; the field object alone
            // leaves null-dropping and list encoding to the reader.
            'body' => $hasBody && $isForm ? $case->bodyAsString() : $case->body,
            'seed' => $case->seed,
            'case' => $case->caseIndex,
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

    /** @return list<array<string, mixed>> the skips */
    private function addResponses(JsonReportSpool $spool, string $specName, int $seed): array
    {
        $skips = [];
        foreach (OpenApiResponseExplorer::exploreSpec($specName, $seed)->generatedCases() as $generated) {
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

    /** @return list<array<string, mixed>> the skips */
    private function addRequests(JsonReportSpool $spool, string $specName, int $cases, int $seed, ExplorationCaseKind $kind): array
    {
        // `uri` is the OAS Style Examples spelling, for any HTTP client.
        $plan = OpenApiSpecExplorer::explore($specName, $cases, $seed)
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
            throw new RuntimeException("Cannot write --output-file: {$outputFile}");
        }
    }
}
