<?php

declare(strict_types=1);

namespace Studio\Gesso\Cli;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_FILENAME;

use Generator;
use JsonException;
use RuntimeException;
use Studio\Gesso\Config\GessoConfig;
use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Coverage\SchemaBranchTracker;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Internal\ArgvParser;
use Studio\Gesso\Internal\CliDocuments;
use Studio\Gesso\Internal\CliIo;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\Internal\TerminalText;
use Studio\Gesso\Internal\ToolVersion;
use Studio\Gesso\Internal\YamlDocumentCache;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Validation\Response\ResponseSchemaResolutionOutcome;
use Studio\Gesso\Validation\Response\ResponseSchemaResolver;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesInspector;
use Studio\Gesso\Validation\Strict\StrictAdditionalPropertiesTracker;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\DiscriminatorEnforcement;
use Studio\Gesso\ValidationIssue;

use function array_filter;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function fclose;
use function fgets;
use function fopen;
use function glob;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_dir;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function ksort;
use function pathinfo;
use function rtrim;
use function sort;
use function sprintf;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function trim;

/**
 * Replays the exchanges recorded under `coverage.traffic_dir` against the
 * base-branch spec and this branch's spec, and reports each exchange whose
 * verdict changed (issue #779). Every finding stands on a recorded exchange,
 * so this compares an implementation against two specs, never two specs with
 * each other (ADR 0004).
 *
 * @phpstan-type CheckOptions array{base_spec?: string, spec?: string, traffic_dir?: string, spec_name?: string, format?: string, output_file?: string, config?: string, help?: bool, invalid_options?: list<string>}
 * @phpstan-type Policy array{strip_prefixes: list<string>, skip_response_codes: list<string>, skip_request_validation_response_codes: list<string>}
 * @phpstan-type Verdict array{kind: string, method: string, status: ?string, content_type: ?string, matched: ?string, not_in_spec: bool, issues: list<ValidationIssue>, redacted: bool, undeclared: list<string>}
 * @phpstan-type Finding array{endpoint: string, kind: string, status: ?string, content_type: ?string, change: string, fails: bool, exchanges: int, pointer: ?string, messages: list<string>, code: ?string, docs_url: ?string}
 * @phpstan-type Summary array{records: int, checked: int, findings: int, failing: int, skipped_redacted: int, not_checked: array{body_not_recorded: int, added_in_head: int}}
 *
 * @internal The `gesso traffic:check` CLI surface is the supported API.
 */
final class TrafficCheckCommand
{
    use CliIo;

    public const JSON_SCHEMA_VERSION = 1;
    private const RECORD_VERSION = 1;
    private const MAX_MESSAGES = 3;

    /** A base spec failing with one of these has no such operation or status: the exchange is new. */
    private const NOT_IN_SPEC = ['request.path_match', 'request.method', 'response.request_context', 'response.status'];

    /** @param null|callable(string): void $stdoutWriter */
    public function __construct(
        private mixed $stdoutWriter = null,
        private mixed $stderrWriter = null,
        private readonly string $invocation = 'gesso traffic:check',
    ) {}

    /**
     * @param list<string> $argv excluding the script name
     *
     * @return CheckOptions
     */
    public static function parseArgv(array $argv): array
    {
        /** @var CheckOptions */
        return ArgvParser::parse($argv, values: ['base_spec', 'spec', 'traffic_dir', 'spec_name', 'format', 'output_file', 'config']);
    }

    public static function usage(string $invocation = 'gesso traffic:check'): string
    {
        return <<<USAGE
            {$invocation} — replay recorded traffic against the base spec and this spec.

            Usage:
              {$invocation} --base-spec=<path> --spec=<path> [options]

            Options:
              --base-spec=<path>   Spec as it looks on the base branch. Local \$refs
                                   resolve from its own directory, so materialise the
                                   whole tree (`git worktree add /tmp/base origin/main`)
                                   unless the spec is a single self-contained file.
              --spec=<path>        Spec as it looks on this branch.
              --traffic-dir=<dir>  Directory the suite recorded into. Defaults to
                                   `coverage.traffic_dir` from gesso.php.
              --spec-name=<name>   Spec name the exchanges were recorded under.
                                   Defaults to the --spec filename without extension.
              --format=text|json   Output format (default: text).
              --output-file=<path> Write the report there instead of stdout.
              --config=<path>      gesso.php to read settings from (default:
                                   ./gesso.php when present). See docs/configuration.md.
              --help               Show this message.

            Exit codes:
              0  No finding fails. Requests only this spec accepts may be listed.
              1  A recorded exchange that the base spec accepted is rejected by this spec,
                 a recorded response carries a property this spec no longer declares,
                 or a recorded response the base spec rejects is accepted by this spec.
              2  Command-line usage is invalid, a spec cannot be read, or the traffic
                 directory is missing, holds no exchange for the spec, or holds a line
                 this version cannot read.

            USAGE;
    }

    /** @param CheckOptions $options */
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
        if (($options['traffic_dir'] ?? '') === '' && $config->string('coverage.traffic_dir') !== null) {
            $options['traffic_dir'] = (string) $config->string('coverage.traffic_dir');
        }

        $format = $options['format'] ?? 'text';
        $invalid = $options['invalid_options'] ?? [];
        if ($invalid !== []) {
            return $this->usageError('Unknown argument(s): ' . implode(', ', $invalid));
        }
        if (!in_array($format, ['text', 'json'], true)) {
            return $this->usageError("Unsupported --format={$format}.");
        }
        foreach (['base_spec', 'spec', 'traffic_dir'] as $required) {
            if (($options[$required] ?? '') === '') {
                return $this->usageError('--' . str_replace('_', '-', $required) . ' is required.');
            }
        }

        /** @var string $basePath */
        $basePath = $options['base_spec'];
        /** @var string $headPath */
        $headPath = $options['spec'];
        /** @var string $trafficDir */
        $trafficDir = $options['traffic_dir'];
        $directory = rtrim($this->absolutise($trafficDir), '/');
        if (!is_dir($directory)) {
            return $this->usageError(FailureCatalogue::tag('GSO010') . " Traffic directory does not exist: {$trafficDir}. Set coverage.traffic_dir and run the suite first.");
        }
        $files = glob($directory . '/traffic-*.jsonl') ?: [];
        sort($files);
        if ($files === []) {
            return $this->usageError(FailureCatalogue::tag('GSO010') . " Traffic directory holds no recorded exchange: {$trafficDir}. Set coverage.traffic_dir and run the suite first.");
        }

        $specName = $options['spec_name'] ?? pathinfo($this->absolutise($headPath), PATHINFO_FILENAME);
        $policy = [
            'strip_prefixes' => $config->strings('spec.strip_prefixes'),
            'skip_response_codes' => $config->strings('validation.skip_response_codes'),
            'skip_request_validation_response_codes' => $config->strings('validation.skip_request_validation_response_codes'),
        ];

        // Replay as the suite validated, and leave an in-process caller's run state as it was.
        $slots = RunState::slots();
        $saved = [$slots->strictAdditionalProperties, $slots->schemaBranches, DiscriminatorEnforcement::isEnabled()];
        $slots->strictAdditionalProperties = new StrictAdditionalPropertiesTracker();
        $slots->strictAdditionalProperties->setRecording(false);
        $slots->schemaBranches = new SchemaBranchTracker();
        $slots->schemaBranches->setRecording(false);
        DiscriminatorEnforcement::configure($config->bool('validation.enforce_discriminator'));

        try {
            $recorded = [];
            $base = $this->replay($basePath, $files, $specName, $policy, $recorded);
            if ($base === []) {
                $names = array_map(static fn(int|string $name): string => (string) $name, array_keys($recorded));
                sort($names);

                return $this->usageError(sprintf(
                    'No recorded exchange for spec "%s" in %s. Recorded specs: %s. Use --spec-name to select one.',
                    $specName,
                    $trafficDir,
                    $names === [] ? '(none)' : implode(', ', $names),
                ));
            }
            $head = $this->replay($headPath, $files, $specName, $policy, $recorded);
        } catch (InvalidOpenApiSpecException $e) {
            return $this->usageError(FailureCatalogue::tag('GSO011') . ' ' . $e->getMessage());
        } catch (RuntimeException $e) {
            return $this->usageError($e->getMessage());
        } finally {
            [$slots->strictAdditionalProperties, $slots->schemaBranches] = [$saved[0], $saved[1]];
            DiscriminatorEnforcement::configure($saved[2]);
        }

        [$summary, $findings] = self::compare($base, $head);
        $rendered = $format === 'json'
            ? $this->renderJson($specName, $summary, $findings)
            : $this->renderText($specName, $summary, $findings);

        try {
            $this->writeReport($rendered, $options['output_file'] ?? null);
        } catch (RuntimeException $e) {
            return $this->usageError($e->getMessage());
        }

        return $summary['failing'] === 0 ? self::EXIT_OK : self::EXIT_FAILURE;
    }

    /**
     * Pointers to the properties of an accepted JSON response that its schema
     * does not declare, by the same inspector as `strict.additional_properties`.
     * Called directly rather than through the validator, which inspects only a
     * body without violations, and a redacted value may have failed.
     *
     * @param array<string, mixed> $record
     *
     * @return list<string>
     */
    private static function undeclared(ResponseSchemaResolver $resolver, string $name, array $record, DecodedBody $body): array
    {
        $operation = $resolver->resolveOperation($name, $record['method'], $record['path']);
        if ($operation->outcome !== ResponseSchemaResolutionOutcome::Resolved) {
            return [];
        }
        $resolution = $resolver->resolveResponseSchema($operation, $record['status'], $record['content_type'] ?? null);
        if ($resolution->outcome !== ResponseSchemaResolutionOutcome::Resolved || $resolution->schema === null) {
            return [];
        }

        return array_map('strval', array_keys(StrictAdditionalPropertiesInspector::inspect(
            $body->value,
            $resolution->schema,
            (string) $operation->jsonSchemaDialect,
            $operation->version !== OpenApiVersion::V3_0,
        )));
    }

    /**
     * Each recorded exchange with the body to validate, or null when the
     * recorder kept only that a body was there.
     *
     * @param list<string> $files
     *
     * @return Generator<int, array{array<string, mixed>, ?DecodedBody}>
     *
     * @throws RuntimeException naming the file and line that cannot be read
     */
    private static function records(array $files): Generator
    {
        foreach ($files as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                throw new RuntimeException(FailureCatalogue::tag('GSO010') . " Cannot read the traffic file {$file}.");
            }

            try {
                $number = 0;
                while (($line = fgets($handle)) !== false) {
                    $number++;
                    if (trim($line) === '') {
                        continue;
                    }
                    $where = FailureCatalogue::tag('GSO010') . " {$file}:{$number}";

                    try {
                        $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                    } catch (JsonException) {
                        throw new RuntimeException("{$where} is not valid JSON. Delete the traffic directory and run the suite again.");
                    }
                    if (!is_array($record)) {
                        throw new RuntimeException("{$where} is not a recorded exchange.");
                    }
                    if (($record['v'] ?? null) !== self::RECORD_VERSION) {
                        throw new RuntimeException(sprintf(
                            '%s was recorded in another format (v %s; this Gesso reads v %d). Delete the traffic directory and record again with this Gesso version.',
                            $where,
                            json_encode($record['v'] ?? null),
                            self::RECORD_VERSION,
                        ));
                    }
                    if (!self::wellFormed($record)) {
                        throw new RuntimeException("{$where} is not a recorded exchange.");
                    }

                    yield [$record, self::body($record['body'], $line)];
                }
            } finally {
                fclose($handle);
            }
        }
    }

    /** @param array<array-key, mixed> $record */
    private static function wellFormed(array $record): bool
    {
        $nullable = static fn(string $key, callable $is): bool => ($record[$key] ?? null) === null || $is($record[$key]);
        $body = $record['body'] ?? null;
        $common = is_string($record['spec'] ?? null) && is_string($record['method'] ?? null) && is_string($record['path'] ?? null) &&
            $nullable('content_type', is_string(...)) &&
            is_array($body) && (isset($body['omitted']) || is_bool($body['present'] ?? null));

        return $common && match ($record['kind'] ?? null) {
            'request' => is_array($record['query'] ?? null) && is_array($record['headers'] ?? null) && is_array($record['cookies'] ?? null) &&
                $nullable('raw_query', is_string(...)) && $nullable('response_status', is_int(...)),
            'response' => is_int($record['status'] ?? null) && $nullable('headers', is_array(...)),
            default => false,
        };
    }

    /**
     * Rebuild the body the validator saw: `json_types` keeps `{}` and `[]`
     * apart, as the adapter's object-preserving decode did.
     *
     * @param array<array-key, mixed> $body
     */
    private static function body(array $body, string $line): ?DecodedBody
    {
        if (isset($body['omitted'])) {
            return null;
        }
        if (!$body['present']) {
            return DecodedBody::absent();
        }
        if (($body['json_types'] ?? false) === true) {
            return DecodedBody::fromJsonValue(json_decode($line, false, 512, JSON_THROW_ON_ERROR)->body->value ?? null);
        }

        return DecodedBody::present($body['value'] ?? null);
    }

    /**
     * @param list<null|Verdict> $base
     * @param list<null|Verdict> $head
     *
     * @return array{Summary, list<Finding>}
     */
    private static function compare(array $base, array $head): array
    {
        $checked = $skippedRedacted = $bodyNotRecorded = $addedInHead = 0;
        /** @var array<string, Finding> $findings */
        $findings = [];
        $add = static function (array $verdict, string $endpoint, string $change, bool $fails, ?string $pointer, array $issues) use (&$findings): void {
            $key = implode("\0", [$endpoint, $verdict['kind'], $verdict['status'] ?? '', $verdict['content_type'] ?? '', $change, $pointer ?? '']);
            if (isset($findings[$key])) {
                $findings[$key]['exchanges']++;

                return;
            }
            $code = $change === 'rejected_by_base' ? 'GSO419' : 'GSO418';
            $findings[$key] = [
                'endpoint' => $endpoint,
                'kind' => $verdict['kind'],
                'status' => $verdict['status'],
                'content_type' => $verdict['content_type'],
                'change' => $change,
                'fails' => $fails,
                'exchanges' => 1,
                'pointer' => $pointer,
                'messages' => array_map(static fn(ValidationIssue $issue): string => $issue->message, array_slice($issues, 0, self::MAX_MESSAGES)),
                'code' => $fails ? $code : null,
                'docs_url' => $fails ? FailureCatalogue::docsUrl($code) : null,
            ];
        };

        foreach ($base as $index => $before) {
            $after = $head[$index] ?? null;
            if ($before === null || $after === null) {
                $bodyNotRecorded++;

                continue;
            }
            if ($before['redacted'] || $after['redacted']) {
                $skippedRedacted++;
            }
            if ($before['not_in_spec']) {
                $addedInHead++;

                continue;
            }
            $checked++;
            $endpoint = $before['method'] . ' ' . ($before['matched'] ?? $after['matched'] ?? '?');
            $baseAccepts = $before['issues'] === [];
            $headAccepts = $after['issues'] === [];
            if ($baseAccepts && !$headAccepts) {
                $add($before, $endpoint, 'rejected_by_head', true, null, $after['issues']);
            } elseif (!$baseAccepts && $headAccepts) {
                // A client written to the base spec cannot handle a response it forbids; a wider request breaks no one.
                $add($before, $endpoint, 'rejected_by_base', $before['kind'] === 'response', null, $before['issues']);
            } elseif ($baseAccepts) {
                foreach ($after['undeclared'] as $pointer) {
                    if (self::declaredIn($pointer, $before['undeclared'])) {
                        $add($before, $endpoint, 'undeclared_in_head', true, $pointer, []);
                    }
                }
            }
        }

        ksort($findings);
        $findings = array_values($findings);
        $summary = [
            'records' => count($base),
            'checked' => $checked,
            'findings' => count($findings),
            'failing' => count(array_filter($findings, static fn(array $finding): bool => $finding['fails'])),
            'skipped_redacted' => $skippedRedacted,
            'not_checked' => ['body_not_recorded' => $bodyNotRecorded, 'added_in_head' => $addedInHead],
        ];

        return [$summary, $findings];
    }

    private static function exchanges(int $count): string
    {
        return $count === 1 ? '1 exchange' : "{$count} exchanges";
    }

    /**
     * Whether the base spec declared the property at `$pointer`: neither it nor
     * an ancestor is undeclared there. The inspector stops at an undeclared
     * property, so a head spec that declares the parent moves the finding down
     * from `/meta` to `/meta/x` without either spec declaring `x`.
     *
     * @param list<string> $baseUndeclared
     */
    private static function declaredIn(string $pointer, array $baseUndeclared): bool
    {
        foreach ($baseUndeclared as $undeclared) {
            if ($pointer === $undeclared || str_starts_with($pointer, $undeclared . '/')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validate every exchange recorded for `$specName` against one spec;
     * null stands for an exchange whose body was not recorded.
     *
     * @param list<string> $files
     * @param Policy $policy
     * @param array<array-key, true> $recorded every spec name seen, for the "no exchange" message
     *
     * @return list<null|Verdict>
     *
     * @throws RuntimeException
     */
    private function replay(string $path, array $files, string $specName, array $policy, array &$recorded): array
    {
        return CliDocuments::withSpec(
            $this->absolutise($path),
            $path,
            $policy['strip_prefixes'],
            static function (string $name) use ($files, $specName, $policy, &$recorded): array {
                $requests = new OpenApiRequestValidator(0, $policy['skip_request_validation_response_codes']);
                $strictRequired = new StrictRequiredTracker();
                $strictRequired->setRecording(false);
                $responses = new OpenApiResponseValidator($strictRequired, 0, $policy['skip_response_codes']);
                $resolver = new ResponseSchemaResolver();
                $verdicts = [];
                foreach (self::records($files) as [$record, $body]) {
                    $recorded[$record['spec']] = true;
                    if ($record['spec'] !== $specName) {
                        continue;
                    }
                    if ($body === null) {
                        $verdicts[] = null;

                        continue;
                    }
                    if ($record['kind'] === 'request') {
                        $result = $requests->validateWithoutRecording(
                            $name,
                            $record['method'],
                            $record['path'],
                            $record['query'],
                            $record['headers'],
                            $body,
                            $record['content_type'] ?? null,
                            $record['cookies'],
                            $record['response_status'] ?? null,
                            $record['raw_query'] ?? null,
                        );
                        $status = $record['response_status'] ?? null;
                    } else {
                        $result = $responses->validateWithoutRecording(
                            $name,
                            $record['method'],
                            $record['path'],
                            $record['status'],
                            $body,
                            $record['content_type'] ?? null,
                            $record['headers'] ?? null,
                        );
                        $status = $record['status'];
                    }
                    $issues = $result->isValid() ? [] : $result->issues();
                    // A placeholder stands where the recorder dropped a value; what it fails says nothing.
                    $kept = array_values(array_filter(
                        $issues,
                        static fn(ValidationIssue $issue): bool => $issue->actual === null || !str_contains($issue->actual, CurlCommandFormatter::REDACTED_PLACEHOLDER),
                    ));
                    $verdicts[] = [
                        'kind' => $record['kind'],
                        'method' => OpenApiOperationResolver::normalizeMethodForKey($record['method']),
                        'status' => $status === null ? null : (string) $status,
                        'content_type' => $record['content_type'] ?? null,
                        'matched' => $result->matchedPath(),
                        'not_in_spec' => array_filter($kept, static fn(ValidationIssue $issue): bool => in_array($issue->category, self::NOT_IN_SPEC, true)) !== [],
                        'issues' => $kept,
                        'redacted' => count($kept) < count($issues),
                        'undeclared' => $record['kind'] === 'response' && $kept === [] && !$result->isSkipped()
                            ? self::undeclared($resolver, $name, $record, $body)
                            : [],
                    ];
                }

                return $verdicts;
            },
        );
    }

    /**
     * @param Summary $summary
     * @param list<Finding> $findings
     */
    private function renderText(string $specName, array $summary, array $findings): string
    {
        $text = sprintf(
            "[Gesso] traffic:check: %s recorded for spec \"%s\", %d checked against both specs, %s.\n",
            self::exchanges($summary['records']),
            TerminalText::safe($specName),
            $summary['checked'],
            $summary['failing'] === 0 ? 'none fails' : sprintf('%d failing %s', $summary['failing'], $summary['failing'] === 1 ? 'finding' : 'findings'),
        );
        if ($findings !== []) {
            $text .= "\n";
        }
        foreach ($findings as $finding) {
            $text .= sprintf(
                "  %s  %s  %s%s: %s (%s)\n",
                $finding['code'] === null ? 'INFO' : 'FAIL ' . FailureCatalogue::tag($finding['code']),
                TerminalText::safe($finding['endpoint']),
                $finding['kind'],
                TerminalText::safe(rtrim(' ' . ($finding['status'] ?? '') . ' ' . ($finding['content_type'] ?? ''))),
                match ($finding['change']) {
                    'rejected_by_head' => 'the base spec accepts it, this spec rejects it',
                    'rejected_by_base' => 'the base spec rejects it, this spec accepts it',
                    default => TerminalText::safe((string) $finding['pointer']) . ' is no longer declared',
                },
                self::exchanges($finding['exchanges']),
            );
            foreach ($finding['messages'] as $message) {
                $text .= '        ' . TerminalText::safe(str_replace("\n", ' ', $message)) . "\n";
            }
        }

        $notes = [];
        if ($summary['not_checked']['body_not_recorded'] > 0) {
            $notes[] = self::exchanges($summary['not_checked']['body_not_recorded']) . ' not checked: the body was not recorded (not JSON or form data, over 64 KiB, or of unknown presence)';
        }
        if ($summary['not_checked']['added_in_head'] > 0) {
            $notes[] = self::exchanges($summary['not_checked']['added_in_head']) . ' not checked: the base spec has no such operation or status';
        }
        if ($summary['skipped_redacted'] > 0) {
            $notes[] = self::exchanges($summary['skipped_redacted']) . ' failed at a redacted value; those failures were ignored';
        }
        if ($notes !== []) {
            $text .= "\n" . implode('', array_map(static fn(string $note): string => "  {$note}.\n", $notes));
        }

        return $text;
    }

    /**
     * @param Summary $summary
     * @param list<Finding> $findings
     */
    private function renderJson(string $specName, array $summary, array $findings): string
    {
        return json_encode([
            'schema_version' => self::JSON_SCHEMA_VERSION,
            'tool' => ['name' => ToolVersion::PACKAGE, 'version' => ToolVersion::resolve()],
            'spec' => $specName,
            'summary' => $summary,
            'findings' => $findings,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
