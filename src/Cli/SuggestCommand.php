<?php

declare(strict_types=1);

namespace Studio\Gesso\Cli;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;

use RuntimeException;
use stdClass;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\CliDocuments;
use Studio\Gesso\Internal\CliIo;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\SpecDocumentDecoder;
use Studio\Gesso\Internal\SpecLocator;
use Studio\Gesso\Internal\TerminalText;
use Studio\Gesso\Internal\ToolVersion;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function file_exists;
use function file_get_contents;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_file;
use function is_int;
use function is_readable;
use function is_string;
use function json_encode;
use function ksort;
use function ord;
use function pathinfo;
use function preg_replace_callback;
use function realpath;
use function sort;
use function sprintf;
use function str_replace;

/**
 * Writes the spec fixes the strict checks found evidence for as an OpenAPI
 * Overlay (issue #783). It only suggests: nothing here applies an Overlay or
 * writes to a spec (ADR 0007).
 *
 * The evidence comes from the coverage JSON of one run: its strict findings,
 * and the test index, which names the tests behind each of them.
 *
 * @phpstan-import-type Place from SpecLocator
 *
 * @phpstan-type SuggestOptions array{spec?: string, coverage?: string, spec_name?: string, extends?: string, format?: string, output_file?: string, help?: bool, invalid_options?: list<string>}
 * @phpstan-type Finding array{code: string, endpoint: string, status_key: string, content_type_key: string, pointer: string, keys: list<string>, hits: int}
 * @phpstan-type Evidence array{code: string, endpoint: string, status_key: string, content_type_key: string, pointer: string, keys: list<string>, hits: int, tests: list<mixed>, tests_truncated: bool}
 * @phpstan-type Suggestion array{kind: string, at: list<int|string>, append: bool, shared: bool, keys: list<string>, evidence: list<Evidence>}
 * @phpstan-type Unplaced array{code: string, endpoint: string, status_key: string, content_type_key: string, pointer: string, keys: list<string>, reason: string}
 *
 * @internal The `gesso suggest` CLI surface is the supported API.
 */
final class SuggestCommand
{
    use CliIo;

    /** Version of the `x-gesso` objects, not of the Overlay they sit in. */
    public const JSON_SCHEMA_VERSION = 1;

    private const OVERLAY_VERSION = '1.0.0';
    private const REQUIRED = 'strict-required';
    private const ADDITIONAL = 'strict-additional-properties';
    private const NO_TEST_EVIDENCE = 'no-test-evidence';

    /** @param null|callable(string): void $stdoutWriter */
    public function __construct(
        private mixed $stdoutWriter = null,
        private mixed $stderrWriter = null,
        private readonly string $invocation = 'gesso suggest',
    ) {}

    /**
     * @param list<string> $argv excluding the script name
     *
     * @return SuggestOptions
     */
    public static function parseArgv(array $argv): array
    {
        /** @var SuggestOptions */
        return ArgvParser::parse($argv, values: ['spec', 'coverage', 'spec_name', 'extends', 'format', 'output_file']);
    }

    public static function usage(string $invocation = 'gesso suggest'): string
    {
        return <<<USAGE
            {$invocation} — write the spec fixes a test run found evidence for as an OpenAPI Overlay.

            Usage:
              {$invocation} --spec=<path> --coverage=<path> [options]

            Options:
              --spec=<path>        OpenAPI entry document (.json/.yaml/.yml). Only read.
              --coverage=<path>    Coverage JSON (schema_version 3) of a full run with
                                   `coverage.test_index` on and `strict.required.run` or
                                   `strict.additional_properties.run` set to `warn` or `fail`.
              --spec-name=<name>   Key under `specs` in the coverage document.
                                   Defaults to the --spec filename without extension.
              --extends=<uri>      Written as the Overlay's `extends`. Default: left out.
              --format=json        Output format (default: json).
              --output-file=<path> Write the Overlay there instead of stdout.
              --help               Show this message.

            Gesso never applies the Overlay. Review it, then apply it with an Overlay tool.

            Exit codes:
              0  The Overlay was written, or there was nothing to suggest.
              1  Reserved; not returned.
              2  Command-line usage is invalid, the spec or coverage file cannot be read,
                 the coverage file lacks the test index or the strict findings, or
                 --output-file cannot be written.

            USAGE;
    }

    /** @param SuggestOptions $options */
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
        $format = $options['format'] ?? 'json';
        if ($format !== 'json') {
            return $this->usageError("Unsupported --format={$format}.");
        }
        $specPath = $options['spec'] ?? '';
        $coveragePath = $options['coverage'] ?? '';
        foreach (['--spec' => $specPath, '--coverage' => $coveragePath] as $flag => $value) {
            if ($value === '') {
                return $this->usageError("{$flag} is required.");
            }
        }
        $outputFile = $options['output_file'] ?? '';
        foreach (['--spec' => $specPath, '--coverage' => $coveragePath] as $flag => $input) {
            $target = $outputFile === '' ? false : realpath($this->absolutise($outputFile));
            if ($target !== false && $target === realpath($this->absolutise($input))) {
                return $this->usageError("--output-file must not be the {$flag} file.");
            }
        }

        $specName = $options['spec_name'] ?? pathinfo($this->absolutise($specPath), PATHINFO_FILENAME);

        try {
            $locator = new SpecLocator($this->readSpec($specPath));
            $document = CliDocuments::loadCoverage($this->absolutise($coveragePath), $coveragePath);
            $coverage = CliDocuments::coverageSpec($document, $specName);
            $index = $coverage['test_index'] ?? null;
            if (!is_array($index)) {
                throw new RuntimeException(FailureCatalogue::tag('GSO010') . " The coverage file has no test index for \"{$specName}\". Set coverage.test_index to true and run the whole suite again.");
            }
            if (!isset($coverage['strict_required']) && !isset($coverage['strict_additional_properties'])) {
                throw new RuntimeException(FailureCatalogue::tag('GSO010') . " The coverage file has no strict findings for \"{$specName}\". Set strict.required.run or strict.additional_properties.run to warn and run the whole suite again.");
            }
            $findings = self::findings($coverage);
            [$suggestions, $unplaced] = self::place($findings, $locator, self::testsByResponse($index));
        } catch (InvalidOpenApiSpecException $e) {
            return $this->usageError(FailureCatalogue::tag('GSO011') . ' ' . $e->getMessage());
        } catch (Throwable $e) {
            return $this->usageError($e->getMessage());
        }

        $summary = sprintf('[Gesso] suggest: %d action(s) from %d finding(s); %d not placed.', count($suggestions), count($findings), count($unplaced));
        foreach ($unplaced as $row) {
            $summary .= sprintf(
                "\n  - %s %s %s %s %s (%s): %s",
                $row['code'],
                $row['endpoint'],
                $row['status_key'],
                $row['content_type_key'],
                $row['pointer'],
                implode(', ', $row['keys']),
                $row['reason'],
            );
        }

        // An Overlay needs at least one action, so none is written without one.
        if ($suggestions === []) {
            $summary .= "\nNothing to suggest; no Overlay written.";
            if ($outputFile !== '' && file_exists($this->absolutise($outputFile))) {
                $summary .= "\nNOTE: {$outputFile} already exists and was left as it is; it is from an earlier run.";
            }
            $this->writeStderr(TerminalText::safe($summary) . "\n");

            return self::EXIT_OK;
        }

        $workersMissing = $index['workers_missing'] ?? null;
        $overlay = ['overlay' => self::OVERLAY_VERSION];
        $overlay['info'] = [
            'title' => "Gesso suggestions for {$specName}",
            // Overlay requires a version; the run the evidence is from is the one that means something.
            'version' => is_string($document['generated_at'] ?? null) ? $document['generated_at'] : 'unknown',
        ];
        if (($options['extends'] ?? '') !== '') {
            $overlay['extends'] = $options['extends'];
        }
        $overlay['x-gesso'] = [
            'schema_version' => self::JSON_SCHEMA_VERSION,
            'tool' => ['name' => 'studio-design/gesso', 'version' => ToolVersion::resolve()],
            'spec' => $specPath,
            'spec_name' => $specName,
            'unplaced' => $unplaced,
        ];
        $overlay['actions'] = array_map(
            static fn(array $suggestion): array => self::action($suggestion, $workersMissing !== 0, $locator->hasExternalReferences()),
            $suggestions,
        );

        try {
            $this->writeReport(
                json_encode($overlay, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
                $outputFile,
            );
        } catch (Throwable $e) {
            return $this->usageError($e->getMessage());
        }
        $this->writeStderr(TerminalText::safe($summary) . "\n");

        return self::EXIT_OK;
    }

    /**
     * @param array<string, mixed> $coverage
     *
     * @return list<Finding>
     */
    private static function findings(array $coverage): array
    {
        $findings = [];
        foreach (self::rows($coverage['strict_required'] ?? null, 'findings') as $row) {
            $findings[] = self::finding('GSO501', $row, 'schema_pointer', $row['missing_from_required'] ?? null);
        }
        foreach (self::rows($coverage['strict_additional_properties'] ?? null, 'findings') as $row) {
            $findings[] = self::finding('GSO502', $row, 'instance_pointer', [$row['property'] ?? null]);
        }

        return $findings;
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return Finding
     */
    private static function finding(string $code, array $row, string $pointerField, mixed $keys): array
    {
        $strings = is_array($keys) ? array_values(array_filter($keys, is_string(...))) : [];
        $hits = $row['hits'] ?? null;
        $endpoint = $row['endpoint'] ?? null;
        $status = $row['status_key'] ?? null;
        $contentType = $row['content_type_key'] ?? null;
        $pointer = $row[$pointerField] ?? null;
        if (!is_string($endpoint) || !is_string($status) || !is_string($contentType) || !is_string($pointer) || !is_int($hits) || $strings === []) {
            throw new RuntimeException(FailureCatalogue::tag('GSO010') . ' The coverage file has a strict finding this version cannot read.');
        }

        return [
            'code' => $code,
            'endpoint' => $endpoint,
            'status_key' => $status,
            'content_type_key' => $contentType,
            'pointer' => $pointer,
            'keys' => $strings,
            'hits' => $hits,
        ];
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $block, string $key): array
    {
        $rows = is_array($block) ? $block[$key] ?? null : null;

        return is_array($rows) ? array_values(array_filter($rows, is_array(...))) : [];
    }

    /**
     * @param array<array-key, mixed> $index
     *
     * @return array<string, array{tests: list<mixed>, truncated: bool}>
     */
    private static function testsByResponse(array $index): array
    {
        $byResponse = [];
        foreach (self::rows($index, 'entries') as $entry) {
            $tests = is_array($entry['tests'] ?? null) ? array_values($entry['tests']) : [];
            foreach ($tests as $test) {
                if (!is_string($test['class'] ?? null) || !is_string($test['method'] ?? null) || !is_bool($test['data_provider'] ?? null)) {
                    throw new RuntimeException(FailureCatalogue::tag('GSO010') . ' The coverage file has a test index entry this version cannot read.');
                }
            }
            if ($tests !== []) {
                $byResponse[self::responseKey($entry)] = ['tests' => $tests, 'truncated' => ($entry['truncated'] ?? true) !== false];
            }
        }

        return $byResponse;
    }

    /** @param array<array-key, mixed> $row */
    private static function responseKey(array $row): string
    {
        return json_encode([$row['endpoint'] ?? null, $row['status_key'] ?? null, $row['content_type_key'] ?? null], JSON_THROW_ON_ERROR);
    }

    /**
     * Turn findings into edits, merging the ones that make the same edit.
     *
     * @param list<Finding> $findings
     * @param array<string, array{tests: list<mixed>, truncated: bool}> $tests
     *
     * @return array{list<Suggestion>, list<Unplaced>}
     */
    private static function place(array $findings, SpecLocator $locator, array $tests): array
    {
        $suggestions = [];
        $unplaced = [];
        foreach ($findings as $finding) {
            $evidence = $tests[self::responseKey($finding)] ?? null;
            if ($evidence === null) {
                $unplaced[] = [...self::withoutHits($finding), 'reason' => self::NO_TEST_EVIDENCE];

                continue;
            }

            /** @var array<string, list<string>> $refused reason => keys */
            $refused = [];
            /** @var array<string, array{place: Place, append: bool, keys: list<string>}> $edits */
            $edits = [];
            foreach ($finding['keys'] as $key) {
                $where = [$finding['endpoint'], $finding['status_key'], $finding['content_type_key'], $finding['pointer'], $key];
                $place = $finding['code'] === 'GSO501' ? $locator->declaring(...$where) : $locator->parentOf(...$where);
                if (is_string($place)) {
                    $refused[$place][] = $key;

                    continue;
                }
                $append = $finding['code'] === 'GSO501' && is_array($place['node']['required'] ?? null);
                // Overlay 1.0.0 does not say how an update merges into an array the
                // same Overlay created, so the keys of a new `required` share one action.
                $id = json_encode([
                    $finding['code'],
                    self::normalizedPath($append ? [...$place['at'], 'required'] : $place['at']),
                    $append || $finding['code'] === 'GSO502' ? $key : null,
                ], JSON_THROW_ON_ERROR);
                $edits[$id] ??= ['place' => $place, 'append' => $append, 'keys' => []];
                $edits[$id]['keys'][] = $key;
            }

            foreach ($refused as $reason => $keys) {
                $unplaced[] = [...self::withoutHits($finding), 'keys' => $keys, 'reason' => $reason];
            }
            foreach ($edits as $id => $edit) {
                $suggestions[$id] ??= [
                    'kind' => $finding['code'] === 'GSO501' ? self::REQUIRED : self::ADDITIONAL,
                    'at' => $edit['append'] ? [...$edit['place']['at'], 'required'] : $edit['place']['at'],
                    'append' => $edit['append'],
                    'shared' => false,
                    'keys' => [],
                    'evidence' => [],
                ];
                $suggestions[$id]['shared'] = $suggestions[$id]['shared'] || $locator->isShared($edit['place']);
                $suggestions[$id]['keys'] = array_values(array_unique([...$suggestions[$id]['keys'], ...$edit['keys']]));
                $suggestions[$id]['evidence'][] = [
                    ...$finding,
                    'keys' => $edit['keys'],
                    'tests' => $evidence['tests'],
                    'tests_truncated' => $evidence['truncated'],
                ];
            }
        }

        $sorted = [];
        foreach ($suggestions as $suggestion) {
            sort($suggestion['keys']);
            $sorted[self::normalizedPath($suggestion['at']) . "\0" . $suggestion['kind'] . "\0" . $suggestion['keys'][0]] = $suggestion;
        }
        ksort($sorted);

        return [array_values($sorted), $unplaced];
    }

    /**
     * @param Finding $finding
     *
     * @return array{code: string, endpoint: string, status_key: string, content_type_key: string, pointer: string, keys: list<string>}
     */
    private static function withoutHits(array $finding): array
    {
        unset($finding['hits']);

        return $finding;
    }

    /**
     * @param Suggestion $suggestion
     *
     * @return array<string, mixed>
     */
    private static function action(array $suggestion, bool $workersMissing, bool $externalReferences): array
    {
        $keys = $suggestion['keys'];
        $names = implode(', ', array_map(static fn(string $key): string => "`{$key}`", $keys));
        $seen = implode('; ', array_map(
            static fn(array $evidence): string => sprintf('%s %s %s (%d)', $evidence['endpoint'], $evidence['status_key'], $evidence['content_type_key'], $evidence['hits']),
            $suggestion['evidence'],
        ));
        if ($suggestion['kind'] === self::REQUIRED) {
            $update = $suggestion['append'] ? $keys[0] : ['required' => $keys];
            $description = "Add {$names} to `required`: present in every observed response of {$seen}.";
        } else {
            $update = ['properties' => (object) [$keys[0] => new stdClass()]];
            $description = "Declare {$names}, returned but not in the schema: {$seen}. Replace `{}` with its schema.";
        }

        $reasons = array_keys(array_filter([
            'shared-target' => $suggestion['shared'],
            'external-refs' => $externalReferences,
            'tests-truncated' => in_array(true, array_map(static fn(array $evidence): bool => $evidence['tests_truncated'], $suggestion['evidence']), true),
            'workers-missing' => $workersMissing,
        ]));

        return [
            'target' => self::normalizedPath($suggestion['at']),
            'description' => $description,
            'update' => $update,
            'x-gesso' => [
                'kind' => $suggestion['kind'],
                'applicability' => match (true) {
                    $suggestion['kind'] === self::ADDITIONAL => 'HasPlaceholders',
                    $reasons !== [] => 'MaybeIncorrect',
                    default => 'MachineApplicable',
                },
                'applicability_reasons' => $reasons,
                'evidence' => $suggestion['evidence'],
            ],
        ];
    }

    /**
     * RFC 9535 §2.7: the one JSONPath spelling that names exactly this node.
     *
     * @param list<int|string> $segments
     */
    private static function normalizedPath(array $segments): string
    {
        $path = '$';
        foreach ($segments as $segment) {
            $path .= is_int($segment) ? "[{$segment}]" : "['" . preg_replace_callback(
                '/[\x00-\x1F]/',
                static fn(array $match): string => match ($match[0]) {
                    "\x08" => '\b',
                    "\t" => '\t',
                    "\n" => '\n',
                    "\f" => '\f',
                    "\r" => '\r',
                    default => sprintf('\u%04x', ord($match[0])),
                },
                str_replace(['\\', "'"], ['\\\\', "\\'"], $segment),
            ) . "']";
        }

        return $path;
    }

    /**
     * The document as written: the runtime loader would inline its `$ref`s.
     *
     * @return array<string, mixed>
     */
    private function readSpec(string $inputPath): array
    {
        $path = $this->absolutise($inputPath);
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        if (!in_array($extension, ['json', 'yaml', 'yml'], true)) {
            throw new RuntimeException(FailureCatalogue::tag('GSO011') . " Unsupported spec extension: .{$extension} ({$inputPath})");
        }
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($content === false) {
            throw new RuntimeException(FailureCatalogue::tag('GSO011') . " Spec is not a readable file: {$inputPath}");
        }

        return $extension === 'json'
            ? SpecDocumentDecoder::decodeJson($content, $inputPath)
            : SpecDocumentDecoder::decodeYaml($content, $inputPath);
    }
}
