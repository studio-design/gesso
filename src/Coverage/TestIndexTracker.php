<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use const SORT_STRING;

use InvalidArgumentException;
use stdClass;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Spec\OpenApiOperationResolver;

use function array_is_list;
use function array_key_last;
use function array_values;
use function count;
use function get_debug_type;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function ksort;
use function preg_match;
use function sprintf;
use function strcmp;
use function strlen;
use function strpos;
use function substr;
use function uasort;

/**
 * Which PHPUnit test methods validated each selected response declaration
 * (issue #1015), so a changed response maps to the tests to rerun. Opt-in
 * through `coverage.test_index`. A test is named by class and method only:
 * data set names and arguments can carry request data, so they are never
 * kept.
 *
 * The PHPUnit extension tells this tracker which test is running; the core
 * validator only asks it to record, so nothing here depends on PHPUnit.
 *
 * @internal Owned by the PHPUnit extension and parallel merge protocol.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 *
 * @phpstan-type TestIndexTest array{class: string, method: string, dataProvider: bool}
 * @phpstan-type TestIndexRow array{truncated: bool, tests: array<string, TestIndexTest>}
 * @phpstan-type TestIndexState array{version: int, specs: object}
 * @phpstan-type TestIndexEntry array{
 *     endpoint: string,
 *     statusKey: string,
 *     contentTypeKey: string,
 *     truncated: bool,
 *     tests: list<TestIndexTest>,
 * }
 * @phpstan-type TestIndexReport array{
 *     truncated: bool,
 *     workersMissing: int,
 *     observationsWithoutTest: int,
 *     entries: list<TestIndexEntry>,
 * }
 */
final class TestIndexTracker
{
    public const STATE_FORMAT_VERSION = 1;

    /** Tests kept per response; the rest are dropped and the entry marked truncated. */
    public const MAX_TESTS_PER_RESPONSE = 20;

    private const CLASS_PATTERN = '/^[A-Za-z_\x80-\xff][\w\x80-\xff]*(\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*$/D';
    private const METHOD_PATTERN = '/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/D';

    /**
     * spec => "METHOD path" => "statusKey:contentTypeKey" => row
     *
     * @var array<string, array<string, array<string, TestIndexRow>>>
     */
    private array $responses = [];

    /** @var array<string, int> spec => observations recorded outside a test method */
    private array $withoutTest = [];

    /** @var null|TestIndexTest */
    private ?array $currentTest = null;
    private ?string $currentKey = null;
    private bool $currentPrepared = false;
    private bool $recording = false;

    public static function current(): self
    {
        return RunState::slots()->testIndex ??= new self();
    }

    public static function setCurrent(self $tracker): void
    {
        RunState::slots()->testIndex = $tracker;
    }

    public static function resetCurrent(): void
    {
        RunState::slots()->testIndex = null;
    }

    /**
     * Whether {@see OpenApiResponseValidator} records into this tracker. Off
     * unless the PHPUnit extension turns it on; the extension then also
     * installs it, so a run without the index leaves the slot empty and the
     * validators skip it without a call.
     */
    public function isRecording(): bool
    {
        return $this->recording;
    }

    public function setRecording(bool $recording): void
    {
        $this->recording = $recording;
    }

    /**
     * Index one result whose path matched. Only a declaration the response
     * was checked against counts: a skipped body or an unresolved status
     * names no contract to rerun for.
     */
    public function recordResult(string $specName, string $method, OpenApiValidationResult $result): void
    {
        $path = $result->matchedPath();
        $status = $result->matchedStatusCode();
        if (!$this->recording || $path === null || $status === null || $result->isSkipped()) {
            return;
        }
        $contentType = $result->matchedContentType();
        if ($contentType === null) {
            // A declaration without content never yields a body issue; one
            // with a body issue and no media type is a Content-Type the
            // status does not declare (or a malformed `content`), which names
            // no declaration to index.
            foreach ($result->issues() as $issue) {
                if ($issue->category === 'response.body') {
                    return;
                }
            }
            $contentType = OpenApiCoverageTracker::ANY_CONTENT_TYPE;
        }
        $this->recordOn($specName, $method, $path, $status, $contentType);
    }

    /**
     * The test method now running. Replaces any test a missing finish event
     * left behind.
     */
    public function enterTest(string $class, string $method, bool $dataProvider): void
    {
        $this->currentTest = ['class' => $class, 'method' => $method, 'dataProvider' => $dataProvider];
        $this->currentKey = $class . '::' . $method;
        $this->currentPrepared = false;
    }

    /** The running test's setUp() completed; it will end with a Finished event. */
    public function markPrepared(): void
    {
        $this->currentPrepared = true;
    }

    /**
     * End a test that stopped before its setUp() completed, which PHPUnit
     * ends without a Finished event. After setUp(), the test keeps its
     * context until Finished, so its tearDown() still counts.
     */
    public function leaveUnpreparedTest(): void
    {
        if (!$this->currentPrepared) {
            $this->leaveTest();
        }
    }

    public function leaveTest(): void
    {
        $this->currentTest = null;
        $this->currentKey = null;
    }

    public function recordOn(string $specName, string $method, string $path, string $statusKey, string $contentTypeKey): void
    {
        if ($this->currentTest === null || $this->currentKey === null) {
            $this->withoutTest[$specName] = ($this->withoutTest[$specName] ?? 0) + 1;

            return;
        }
        $endpoint = OpenApiOperationResolver::normalizeMethodForKey($method) . ' ' . $path;
        $response = $statusKey . ':' . $contentTypeKey;
        $row = $this->responses[$specName][$endpoint][$response] ?? null;
        // The steady state: the same test validating the same response again.
        if ($row !== null && isset($row['tests'][$this->currentKey])) {
            if ($this->currentTest['dataProvider'] && !$row['tests'][$this->currentKey]['dataProvider']) {
                $this->responses[$specName][$endpoint][$response]['tests'][$this->currentKey]['dataProvider'] = true;
            }

            return;
        }
        $this->responses[$specName][$endpoint][$response] = self::addTests(
            $row ?? ['truncated' => false, 'tests' => []],
            [$this->currentKey => $this->currentTest],
            false,
        );
    }

    /**
     * @return TestIndexState
     */
    public function exportStateOn(): array
    {
        $specs = [];
        foreach (self::specNames($this->responses, $this->withoutTest) as $spec) {
            $responses = [];
            foreach (self::sorted($this->responses[$spec] ?? []) as $endpoint => $rows) {
                foreach (self::sorted($rows) as $response => $row) {
                    $tests = [];
                    foreach (self::sortedTests($row['tests']) as $test) {
                        $tests[] = $test;
                    }
                    $responses[$endpoint][$response] = ['truncated' => $row['truncated'], 'tests' => $tests];
                }
            }
            // An object: "METHOD path" keys never form a list, but an empty map must stay `{}`.
            $specs[$spec] = ['withoutTest' => $this->withoutTest[$spec] ?? 0, 'responses' => (object) $responses];
        }

        // An object, not an array: spec names "0", "1", … would otherwise encode as a JSON list.
        return ['version' => self::STATE_FORMAT_VERSION, 'specs' => (object) $specs];
    }

    /**
     * Union another tracker's state into this one. The whole payload is
     * validated before any of it is applied.
     *
     * @param array<string, mixed> $state
     */
    public function importStateOn(array $state): void
    {
        $version = $state['version'] ?? null;
        if ($version !== self::STATE_FORMAT_VERSION) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported test-index state version: got %s, expected %d.',
                is_int($version) ? (string) $version : get_debug_type($version),
                self::STATE_FORMAT_VERSION,
            ));
        }
        $specs = $state['specs'] ?? null;
        // Spec names "0", "1", … decode to a list-shaped array, so this level
        // takes any array; the levels below must be objects.
        if ($specs instanceof stdClass) {
            $specs = (array) $specs;
        }
        if (!is_array($specs)) {
            throw new InvalidArgumentException('Test-index state "specs" must be an object map.');
        }

        $parsed = [];
        $withoutTest = [];
        foreach ($specs as $spec => $entry) {
            if (
                !is_array($entry) ||
                !is_int($entry['withoutTest'] ?? null) ||
                $entry['withoutTest'] < 0 ||
                !self::isMap($entry['responses'] ?? null)
            ) {
                throw new InvalidArgumentException('Test-index state contains a malformed spec row.');
            }
            $withoutTest[(string) $spec] = $entry['withoutTest'];
            foreach ($entry['responses'] as $endpoint => $rows) {
                if (!is_string($endpoint) || !self::splits($endpoint, ' ') || !self::isMap($rows)) {
                    throw new InvalidArgumentException('Test-index state contains a malformed endpoint row.');
                }
                foreach ($rows as $response => $row) {
                    if (!is_string($response) || !self::splits($response, ':')) {
                        throw new InvalidArgumentException('Test-index state contains a malformed response row.');
                    }
                    $parsed[(string) $spec][$endpoint][$response] = self::parseWireRow($endpoint, $response, $row);
                }
            }
        }

        foreach ($withoutTest as $spec => $count) {
            $this->withoutTest[$spec] = ($this->withoutTest[$spec] ?? 0) + $count;
        }
        foreach ($parsed as $spec => $endpoints) {
            foreach ($endpoints as $endpoint => $rows) {
                foreach ($rows as $response => $row) {
                    $this->responses[$spec][$endpoint][$response] = self::addTests(
                        $this->responses[$spec][$endpoint][$response] ?? ['truncated' => false, 'tests' => []],
                        $row['tests'],
                        $row['truncated'],
                    );
                }
            }
        }
    }

    /**
     * Add each result's `testIndex` block.
     *
     * @template K of array-key
     *
     * @param array<K, CoverageResult> $results a numeric spec name ("2026") is an int key
     * @param int $workersMissing sidecars of a merged run that carried no test-index state
     *
     * @return array<K, CoverageResult>
     */
    public function attachTo(array $results, int $workersMissing): array
    {
        foreach ($results as $spec => $result) {
            $result['testIndex'] = $this->reportOn((string) $spec, $workersMissing);
            $results[$spec] = $result;
        }

        return $results;
    }

    /**
     * The same block on the SDK result of each spec without an HTTP result,
     * so a run that recorded nothing still says it recorded.
     *
     * @template K of array-key
     *
     * @param array<K, SdkExerciseCoverageResult> $sdkResults
     * @param array<array-key, mixed> $results the HTTP results, by spec
     *
     * @return array<K, SdkExerciseCoverageResult>
     */
    public function attachToSdk(array $sdkResults, array $results, int $workersMissing): array
    {
        foreach ($sdkResults as $spec => $result) {
            if (isset($results[$spec])) {
                continue;
            }
            $result['testIndex'] = $this->reportOn((string) $spec, $workersMissing);
            $sdkResults[$spec] = $result;
        }

        return $sdkResults;
    }

    /**
     * @return TestIndexReport
     */
    public function reportOn(string $specName, int $workersMissing = 0): array
    {
        $truncated = false;
        $entries = [];
        foreach (self::sorted($this->responses[$specName] ?? []) as $endpoint => $rows) {
            foreach (self::sorted($rows) as $response => $row) {
                $colon = (int) strpos($response, ':');
                $truncated = $truncated || $row['truncated'];
                $entries[] = [
                    'endpoint' => (string) $endpoint,
                    'statusKey' => substr((string) $response, 0, $colon),
                    'contentTypeKey' => substr((string) $response, $colon + 1),
                    'truncated' => $row['truncated'],
                    'tests' => array_values(self::sortedTests($row['tests'])),
                ];
            }
        }

        return [
            'truncated' => $truncated,
            'workersMissing' => $workersMissing,
            'observationsWithoutTest' => $this->withoutTest[$specName] ?? 0,
            'entries' => $entries,
        ];
    }

    /**
     * Union tests into a row, keeping the first {@see self::MAX_TESTS_PER_RESPONSE}
     * in class and method order. Keeping the smallest makes the cap
     * associative: capping each worker, then the union, keeps the same tests
     * as capping one run that saw them all.
     *
     * @param TestIndexRow $row
     * @param array<string, TestIndexTest> $tests
     *
     * @return TestIndexRow
     */
    private static function addTests(array $row, array $tests, bool $truncated): array
    {
        $row['truncated'] = $row['truncated'] || $truncated;
        foreach ($tests as $key => $test) {
            $existing = $row['tests'][$key] ?? null;
            $row['tests'][$key] = $existing === null ? $test : [...$existing, 'dataProvider' => $existing['dataProvider'] || $test['dataProvider']];
        }
        if (count($row['tests']) > self::MAX_TESTS_PER_RESPONSE) {
            $row['tests'] = self::sortedTests($row['tests']);
            while (count($row['tests']) > self::MAX_TESTS_PER_RESPONSE) {
                unset($row['tests'][array_key_last($row['tests'])]);
            }
            $row['truncated'] = true;
        }

        return $row;
    }

    /**
     * @return TestIndexRow
     */
    private static function parseWireRow(string $endpoint, string $response, mixed $row): array
    {
        if (
            !is_array($row) ||
            !is_bool($row['truncated'] ?? null) ||
            !is_array($row['tests'] ?? null) ||
            $row['tests'] === [] ||
            !array_is_list($row['tests'])
        ) {
            throw new InvalidArgumentException(sprintf("Test-index response '%s %s' is malformed.", $endpoint, $response));
        }
        $tests = [];
        foreach ($row['tests'] as $test) {
            if (
                !is_array($test) ||
                !is_string($test['class'] ?? null) ||
                !is_string($test['method'] ?? null) ||
                !is_bool($test['dataProvider'] ?? null) ||
                preg_match(self::CLASS_PATTERN, $test['class']) !== 1 ||
                preg_match(self::METHOD_PATTERN, $test['method']) !== 1
            ) {
                throw new InvalidArgumentException(sprintf("Test-index response '%s %s' names a test that is not a PHP class and method.", $endpoint, $response));
            }
            $key = $test['class'] . '::' . $test['method'];
            $tests[$key] = [
                'class' => $test['class'],
                'method' => $test['method'],
                'dataProvider' => $test['dataProvider'] || ($tests[$key]['dataProvider'] ?? false),
            ];
        }

        return ['truncated' => $row['truncated'], 'tests' => $tests];
    }

    /**
     * By class, then method: "A0" sorts before "A\B", which a single
     * "class::method" string would not.
     *
     * @param array<string, TestIndexTest> $tests
     *
     * @return array<string, TestIndexTest>
     */
    private static function sortedTests(array $tests): array
    {
        uasort($tests, static fn(array $a, array $b): int => strcmp($a['class'], $b['class']) ?: strcmp($a['method'], $b['method']));

        return $tests;
    }

    /**
     * @param array<string, mixed> $responses
     * @param array<string, int> $withoutTest
     *
     * @return list<string>
     */
    private static function specNames(array $responses, array $withoutTest): array
    {
        // Not a spread: it would renumber the int key of a spec named "0".
        $names = [];
        foreach ($responses as $spec => $_) {
            $names[(string) $spec] = true;
        }
        foreach ($withoutTest as $spec => $_) {
            $names[(string) $spec] = true;
        }
        ksort($names, SORT_STRING);
        $list = [];
        foreach ($names as $spec => $_) {
            $list[] = (string) $spec;
        }

        return $list;
    }

    /**
     * @template K of array-key
     * @template V
     *
     * @param array<K, V> $map
     *
     * @return array<K, V>
     */
    private static function sorted(array $map): array
    {
        ksort($map, SORT_STRING);

        return $map;
    }

    /**
     * @phpstan-assert-if-true array<array-key, mixed> $value
     */
    private static function isMap(mixed $value): bool
    {
        return is_array($value) && ($value === [] || !array_is_list($value));
    }

    private static function splits(string $key, string $separator): bool
    {
        $at = strpos($key, $separator);

        return $at !== false && $at !== 0 && $at !== strlen($key) - 1;
    }
}
