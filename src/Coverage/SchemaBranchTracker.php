<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use const SORT_STRING;

use InvalidArgumentException;
use stdClass;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\Spec\OpenApiOperationResolver;

use function array_is_list;
use function array_key_exists;
use function array_unique;
use function count;
use function get_debug_type;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function ksort;
use function sprintf;
use function strlen;
use function strpos;
use function substr;

/**
 * Which side of each schema location the validated responses took
 * (issue #742). Opt-in through `coverage.schema_branches`; the kinds in
 * {@see self::KINDS} are recorded. Every row names its kind and lists the
 * outcomes proven possible there, each seen or not; a row with one outcome
 * was reached, but nothing proved its other outcome possible, so it is
 * counted as unproven rather than judged (issue #857). An `incomplete` row
 * was not evaluated in full (issue #867), so it is listed apart and never
 * judged.
 *
 * @internal Owned by the PHPUnit extension and parallel merge protocol.
 *
 * @phpstan-import-type CoverageResult from OpenApiCoverageTracker
 * @phpstan-import-type SdkExerciseCoverageResult from SdkExerciseCoverageReportBuilder
 *
 * @phpstan-type SchemaBranchRow array{kind: string, outcomes: array<array-key, bool>, incomplete?: true}
 * @phpstan-type SchemaBranchState array{
 *     version: int,
 *     kinds: list<string>,
 *     observations: object,
 * }
 * @phpstan-type SchemaBranchOneSided array{
 *     endpoint: string,
 *     statusKey: string,
 *     contentTypeKey: string,
 *     schemaPointer: string,
 *     kind: string,
 *     seen: list<string>,
 *     unseen: list<string>,
 * }
 * @phpstan-type SchemaBranchIncomplete array{
 *     endpoint: string,
 *     statusKey: string,
 *     contentTypeKey: string,
 *     schemaPointer: string,
 *     kind: string,
 *     seen: list<string>,
 * }
 * @phpstan-type SchemaBranchReport array{
 *     locationsObserved: int,
 *     locationsOneSided: int,
 *     locationsUnproven: int,
 *     locationsIncomplete: int,
 *     workersMissing: int,
 *     oneSided: list<SchemaBranchOneSided>,
 *     incomplete: list<SchemaBranchIncomplete>,
 * }
 */
final class SchemaBranchTracker
{
    public const STATE_FORMAT_VERSION = 2;

    /**
     * The kinds this version records, sorted. A new kind joins this list
     * without a version bump: a reader compares the lists of the workers.
     */
    public const KINDS = [
        SchemaBranchObserver::KIND_ANY_OF, SchemaBranchObserver::KIND_ARRAY, SchemaBranchObserver::KIND_ENUM,
        SchemaBranchObserver::KIND_NULLABLE, SchemaBranchObserver::KIND_ONE_OF, SchemaBranchObserver::KIND_PROPERTY,
    ];

    /** The kinds a version 1 state recorded. */
    private const V1_KINDS = [SchemaBranchObserver::KIND_ARRAY, SchemaBranchObserver::KIND_NULLABLE, SchemaBranchObserver::KIND_PROPERTY];

    /**
     * spec => "METHOD path" => "statusKey:contentTypeKey" => schema pointer => row
     *
     * @var array<string, array<string, array<string, array<string, SchemaBranchRow>>>>
     */
    private array $observations = [];
    private bool $recording = false;

    /** States imported so far. */
    private int $imports = 0;

    /** @var array<string, int> kind => imported states that record it */
    private array $importedKinds = [];

    public static function current(): self
    {
        return RunState::slots()->schemaBranches ??= new self();
    }

    public static function setCurrent(self $tracker): void
    {
        RunState::slots()->schemaBranches = $tracker;
    }

    public static function resetCurrent(): void
    {
        RunState::slots()->schemaBranches = null;
    }

    /**
     * Whether {@see OpenApiResponseValidator} walks validated bodies for this
     * tracker. Off unless the PHPUnit extension turns it on, so a run that
     * did not ask for the report pays nothing.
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
     * @param array<string, SchemaBranchRow> $rows schema pointer => row
     */
    public function recordOn(
        string $specName,
        string $method,
        string $path,
        string $statusKey,
        string $contentTypeKey,
        array $rows,
    ): void {
        $endpoint = OpenApiOperationResolver::normalizeMethodForKey($method) . ' ' . $path;
        $response = $statusKey . ':' . $contentTypeKey;
        foreach ($rows as $pointer => $row) {
            self::mergeRow($this->observations, $specName, $endpoint, $response, $pointer, $row);
        }
    }

    /**
     * The rows already held for one response, keyed by schema pointer.
     *
     * @return array<string, SchemaBranchRow>
     */
    public function rowsOn(string $specName, string $method, string $path, string $statusKey, string $contentTypeKey): array
    {
        return $this->observations[$specName][OpenApiOperationResolver::normalizeMethodForKey($method) . ' ' . $path][$statusKey . ':' . $contentTypeKey] ?? [];
    }

    /**
     * @return SchemaBranchState
     */
    public function exportStateOn(): array
    {
        $observations = [];
        foreach (self::sorted($this->observations) as $spec => $endpoints) {
            foreach (self::sorted($endpoints) as $endpoint => $responses) {
                foreach (self::sorted($responses) as $response => $pointers) {
                    foreach (self::sorted($pointers) as $pointer => $row) {
                        $outcomes = [];
                        foreach (self::sorted($row['outcomes']) as $token => $seen) {
                            $outcomes[] = ['token' => (string) $token, 'seen' => $seen];
                        }
                        $observations[$spec][$endpoint][$response][$pointer] = isset($row['incomplete'])
                            ? ['kind' => $row['kind'], 'outcomes' => $outcomes, 'incomplete' => true]
                            : ['kind' => $row['kind'], 'outcomes' => $outcomes];
                    }
                }
            }
        }

        // An object, not an array: spec names "0", "1", … would otherwise
        // encode as a JSON list. The keys below are "METHOD path",
        // "status:type" and "/pointer", which are never list indexes.
        return ['version' => self::STATE_FORMAT_VERSION, 'kinds' => self::KINDS, 'observations' => (object) $observations];
    }

    /**
     * Union another tracker's state into this one: an outcome is seen when
     * any worker saw it, and a row is incomplete when any worker left it so.
     * Reads versions 1 and 2. The whole payload is validated before any of
     * it is applied.
     *
     * @param array<string, mixed> $state
     */
    public function importStateOn(array $state): void
    {
        $version = $state['version'] ?? null;
        if ($version === 1) {
            $kinds = self::V1_KINDS;
        } elseif ($version === self::STATE_FORMAT_VERSION) {
            $kinds = $state['kinds'] ?? null;
            if (!is_array($kinds) || !array_is_list($kinds)) {
                throw new InvalidArgumentException('Schema-branch state "kinds" must be a list of kind names.');
            }
            foreach ($kinds as $kind) {
                if (!is_string($kind) || $kind === '') {
                    throw new InvalidArgumentException('Schema-branch state "kinds" must be a list of kind names.');
                }
            }
        } else {
            throw new InvalidArgumentException(sprintf(
                'Unsupported schema-branch state version: got %s, expected 1 or %d.',
                is_int($version) ? (string) $version : get_debug_type($version),
                self::STATE_FORMAT_VERSION,
            ));
        }
        $observations = $state['observations'] ?? null;
        // Spec names "0", "1", … decode to a list-shaped array, so this level
        // takes any array; the levels below must be objects.
        if ($observations instanceof stdClass) {
            $observations = (array) $observations;
        }
        if (!is_array($observations)) {
            throw new InvalidArgumentException('Schema-branch state "observations" must be an object map.');
        }

        $merged = $this->observations;
        foreach ($observations as $spec => $endpoints) {
            // A numeric spec name comes back from json_decode as an int key.
            if (!self::isMap($endpoints)) {
                throw new InvalidArgumentException('Schema-branch state contains a malformed spec row.');
            }
            foreach ($endpoints as $endpoint => $responses) {
                if (!is_string($endpoint) || !self::splits($endpoint, ' ') || !self::isMap($responses)) {
                    throw new InvalidArgumentException('Schema-branch state contains a malformed endpoint row.');
                }
                foreach ($responses as $response => $pointers) {
                    if (!is_string($response) || !self::splits($response, ':') || !self::isMap($pointers)) {
                        throw new InvalidArgumentException('Schema-branch state contains a malformed response row.');
                    }
                    foreach ($pointers as $pointer => $row) {
                        self::mergeRow($merged, (string) $spec, $endpoint, $response, (string) $pointer, self::parseWireRow($pointer, $row));
                    }
                }
            }
        }
        $this->observations = $merged;
        $this->imports++;
        foreach (array_unique($kinds) as $kind) {
            $this->importedKinds[$kind] = ($this->importedKinds[$kind] ?? 0) + 1;
        }
    }

    /**
     * The kinds some imported states record and others do not, with the
     * number of states that do not. A row of such a kind holds only some
     * workers' bodies, so it is reported as incomplete.
     *
     * @return array<string, int> kind => imported states without it, sorted by kind
     */
    public function unrecordedKinds(): array
    {
        $unrecorded = [];
        foreach (self::sorted($this->importedKinds) as $kind => $count) {
            if ($count < $this->imports) {
                $unrecorded[(string) $kind] = $this->imports - $count;
            }
        }

        return $unrecorded;
    }

    /**
     * Add each result's `schemaBranches` block.
     *
     * @template K of array-key
     *
     * @param array<K, CoverageResult> $results a numeric spec name ("2026") is an int key
     * @param int $workersMissing sidecars of a merged run that carried no schema-branch state
     *
     * @return array<K, CoverageResult>
     */
    public function attachTo(array $results, int $workersMissing): array
    {
        foreach ($results as $spec => $result) {
            $result['schemaBranches'] = $this->reportOn((string) $spec, $workersMissing);
            $results[$spec] = $result;
        }

        return $results;
    }

    /**
     * The same block on the SDK result of each spec without an HTTP result,
     * so its JSON report still says the run recorded (with nothing
     * observed) without inventing HTTP figures for it.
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
            $result['schemaBranches'] = $this->reportOn((string) $spec, $workersMissing);
            $sdkResults[$spec] = $result;
        }

        return $sdkResults;
    }

    /**
     * @return SchemaBranchReport
     */
    public function reportOn(string $specName, int $workersMissing = 0): array
    {
        $observed = 0;
        $unproven = 0;
        $oneSided = [];
        $incomplete = [];
        $unrecorded = $this->unrecordedKinds();
        foreach (self::sorted($this->observations[$specName] ?? []) as $endpoint => $responses) {
            foreach (self::sorted($responses) as $response => $pointers) {
                $colon = (int) strpos($response, ':');
                foreach (self::sorted($pointers) as $pointer => $row) {
                    if (isset($row['incomplete']) || isset($unrecorded[$row['kind']])) {
                        $seen = [];
                        foreach (self::sorted($row['outcomes']) as $token => $wasSeen) {
                            if ($wasSeen) {
                                $seen[] = (string) $token;
                            }
                        }
                        $incomplete[] = [
                            'endpoint' => $endpoint,
                            'statusKey' => substr($response, 0, $colon),
                            'contentTypeKey' => substr($response, $colon + 1),
                            'schemaPointer' => $pointer,
                            'kind' => $row['kind'],
                            'seen' => $seen,
                        ];

                        continue;
                    }
                    if (count($row['outcomes']) < 2) {
                        $unproven++;

                        continue;
                    }
                    $observed++;
                    $seen = [];
                    $unseen = [];
                    foreach (self::sorted($row['outcomes']) as $token => $wasSeen) {
                        if ($wasSeen) {
                            $seen[] = (string) $token;
                        } else {
                            $unseen[] = (string) $token;
                        }
                    }
                    if ($unseen === []) {
                        continue;
                    }
                    $oneSided[] = [
                        'endpoint' => $endpoint,
                        'statusKey' => substr($response, 0, $colon),
                        'contentTypeKey' => substr($response, $colon + 1),
                        'schemaPointer' => $pointer,
                        'kind' => $row['kind'],
                        'seen' => $seen,
                        'unseen' => $unseen,
                    ];
                }
            }
        }

        return [
            'locationsObserved' => $observed,
            'locationsOneSided' => count($oneSided),
            'locationsUnproven' => $unproven,
            'locationsIncomplete' => count($incomplete),
            'workersMissing' => $workersMissing,
            'oneSided' => $oneSided,
            'incomplete' => $incomplete,
        ];
    }

    /**
     * @param array<string, array<string, array<string, array<string, SchemaBranchRow>>>> $observations
     * @param SchemaBranchRow $row
     */
    private static function mergeRow(array &$observations, string $spec, string $endpoint, string $response, string $pointer, array $row): void
    {
        if ($pointer === '' || $row['kind'] === '' || ($row['outcomes'] === [] && !isset($row['incomplete']))) {
            throw new InvalidArgumentException('Schema-branch rows require a non-empty pointer, kind, and outcome list unless incomplete.');
        }
        $existing = $observations[$spec][$endpoint][$response][$pointer] ?? null;
        if ($existing === null) {
            $observations[$spec][$endpoint][$response][$pointer] = $row;

            return;
        }
        if ($existing['kind'] !== $row['kind']) {
            throw new InvalidArgumentException(sprintf(
                "Schema-branch pointer '%s' changed kind from '%s' to '%s'.",
                $pointer,
                $existing['kind'],
                $row['kind'],
            ));
        }
        foreach ($row['outcomes'] as $token => $seen) {
            $existing['outcomes'][$token] = ($existing['outcomes'][$token] ?? false) || $seen;
        }
        if (isset($row['incomplete'])) {
            $existing['incomplete'] = true;
        }
        $observations[$spec][$endpoint][$response][$pointer] = $existing;
    }

    /**
     * @return SchemaBranchRow
     */
    private static function parseWireRow(int|string $pointer, mixed $row): array
    {
        if (
            !is_string($pointer) ||
            !is_array($row) ||
            !is_string($row['kind'] ?? null) ||
            !is_array($row['outcomes'] ?? null) ||
            !array_is_list($row['outcomes']) ||
            (array_key_exists('incomplete', $row) && !is_bool($row['incomplete']))
        ) {
            throw new InvalidArgumentException('Schema-branch state contains a malformed location row.');
        }
        $outcomes = [];
        foreach ($row['outcomes'] as $outcome) {
            if (
                !is_array($outcome) ||
                !is_string($outcome['token'] ?? null) ||
                $outcome['token'] === '' ||
                !is_bool($outcome['seen'] ?? null) ||
                array_key_exists($outcome['token'], $outcomes)
            ) {
                throw new InvalidArgumentException(sprintf("Schema-branch location '%s' has a malformed outcome list.", $pointer));
            }
            $outcomes[$outcome['token']] = $outcome['seen'];
        }

        return ($row['incomplete'] ?? false) === true
            ? ['kind' => $row['kind'], 'outcomes' => $outcomes, 'incomplete' => true]
            : ['kind' => $row['kind'], 'outcomes' => $outcomes];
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
