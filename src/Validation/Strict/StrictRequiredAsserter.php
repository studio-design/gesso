<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Strict;

use const E_USER_WARNING;

use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\SpecFileNotFoundException;
use Studio\Gesso\Exception\StrictRequiredDriftException;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Schema\EnumDriftAsserter;
use Studio\Gesso\Spec\OpenApiSpecLoader;

use function array_diff;
use function array_keys;
use function array_map;
use function array_push;
use function array_values;
use function count;
use function implode;
use function ksort;
use function sort;
use function sprintf;
use function trigger_error;

/**
 * Compare {@see StrictRequiredTracker} observations against each spec's
 * declared `required` arrays, at every walked nesting level. Surfaces
 * endpoints whose response bodies consistently include keys the spec marks
 * as optional — a sign that the spec *under-describes* the implementation.
 *
 * The companion of {@see EnumDriftAsserter}:
 *  - EnumDriftAsserter: PHP enum cases vs spec `enum:` arrays (static).
 *  - StrictRequiredAsserter: runtime response body keys vs spec `required`
 *    arrays (per-test-run aggregate), walked through nested objects and
 *    array elements.
 *
 * Schema-walking helpers (path resolution, `allOf` union, disjunction
 * detection) live in {@see StrictRequiredSchemaWalker} so the per-call
 * checker can share them without duplication.
 *
 * Observations whose `(method, path, status, content-type)` does not resolve
 * to a response schema in the spec are silently skipped from drift reporting
 * — that is the coverage tracker's responsibility, not this asserter's. A
 * NOTE is emitted at run end if any such mismatches were observed so users
 * can tell "no drift" apart from "no schema to compare against".
 */
final class StrictRequiredAsserter
{
    /** Static-only utility — no instances. */
    private function __construct() {}

    /**
     * Detect any under-description drift and either throw
     * {@see StrictRequiredDriftException} (in {@see StrictRequiredMode::Fail})
     * or emit `E_USER_WARNING` (in {@see StrictRequiredMode::Warn}). Off mode
     * short-circuits to a no-op.
     *
     * @throws StrictRequiredDriftException when drift is detected and the
     *                                      mode is {@see StrictRequiredMode::Fail}
     */
    public static function assertNoDrift(StrictRequiredMode $mode): void
    {
        if ($mode === StrictRequiredMode::Off) {
            return;
        }

        $drifting = self::detectAll($mode);

        if ($drifting === []) {
            return;
        }

        $message = self::renderMessage($drifting, $mode === StrictRequiredMode::Fail);

        if ($mode === StrictRequiredMode::Fail) {
            throw new StrictRequiredDriftException($drifting, $message);
        }

        trigger_error($message, E_USER_WARNING);
    }

    /**
     * Compute reports for every recorded `(spec, endpoint, status, content-type,
     * schemaPointer)` cell that **actually drifts** — i.e. whose intersection
     * of observed keys contains at least one key not declared in the matching
     * schema's `required` array at that pointer. Clean cells are filtered out
     * because their `missingFromRequired` is empty by definition; surfacing
     * them would be pure noise.
     *
     * `Off` mode returns `[]` rather than walking observations so the
     * extension can call this from coverage paths without paying the cost
     * when the feature is disabled.
     *
     * @return list<StrictRequiredReport>
     */
    public static function detectAll(StrictRequiredMode $mode): array
    {
        return self::analyse($mode)['reports'];
    }

    /**
     * Render the `unresolved` and `unwalkable` NOTEs from {@see self::analyse()},
     * one string per non-empty list, so the subscriber and the merge CLI
     * print the same lines.
     *
     * - unresolved: a recorded group with no matching response schema. The
     *   validator only records on Success, so this is a spec lookup miss
     *   the user could not tell apart from "no drift".
     * - unwalkable: a pointer on an `anyOf` / `oneOf` node, where `required`
     *   has no AND-semantic and drift advice would mislead.
     *
     * @param list<string> $unresolved
     * @param list<string> $unwalkable
     *
     * @return list<string>
     *
     * @internal Shared by CoverageReportSubscriber and CoverageMergeCommand.
     */
    public static function renderNotes(array $unresolved, array $unwalkable): array
    {
        $notes = [];
        if ($unresolved !== []) {
            $notes[] = sprintf(
                "[OpenAPI Strict Required] NOTE: %d observation group(s) had no matching response schema; skipped from drift detection:\n  - %s\n",
                count($unresolved),
                implode("\n  - ", $unresolved),
            );
        }
        if ($unwalkable !== []) {
            $notes[] = sprintf(
                "[OpenAPI Strict Required] NOTE: %d observation pointer(s) landed on disjunction (anyOf/oneOf) schema nodes; skipped from drift detection because `required` is not safely AND-mergeable across disjunctions. Pin the shape with `allOf` if you need strict_required coverage there:\n  - %s\n",
                count($unwalkable),
                implode("\n  - ", $unwalkable),
            );
        }

        return $notes;
    }

    /**
     * Render the diagnostic block describing every drifting endpoint.
     *
     * @param list<StrictRequiredReport> $reports
     *
     * @internal Exposed only so the PHPUnit subscriber can reuse the same
     *           block format when invoking the asserter at ExecutionFinished
     *           without re-firing the `trigger_error` / throw path that
     *           {@see self::assertNoDrift()} would use.
     */
    public static function renderMessage(array $reports, bool $isFatal): string
    {
        $severity = $isFatal ? 'FATAL' : 'WARNING';
        $count = count($reports);
        $header = sprintf(
            "[OpenAPI Strict Required] %s: %s %d endpoint response(s) have always-present fields missing from `required`.\n",
            $severity,
            FailureCatalogue::tag('GSO501'),
            $count,
        );

        $bodies = array_map(
            static function (StrictRequiredReport $r): string {
                $missingList = implode("\n", array_map(
                    static fn(string $k): string => '      - ' . $k,
                    $r->missingFromRequired,
                ));

                return sprintf(
                    "  %s %s  %s  %s:%s\n    Observed in %d response(s); the following keys appeared every time but are not declared in `required`:\n%s",
                    $r->method,
                    $r->path,
                    $r->statusKey,
                    $r->contentTypeKey,
                    $r->schemaPointer,
                    $r->hits,
                    $missingList,
                );
            },
            $reports,
        );

        $footer = "\nAction: add these fields to the response schema's `required` array, or set `strict.required.run` to `off` if intentional.\nConfiguration: gesso.php `'strict' => ['required' => ['run' => 'off'|'warn'|'fail']]`\n               (the phpunit.xml `strict_required` parameter is deprecated, removed in 3.0)";

        return $header . "\n" . implode("\n\n", $bodies) . "\n" . $footer;
    }

    /**
     * One end-of-run walk producing drift reports plus the two diagnostic
     * lists the subscriber and merge CLI print as NOTEs.
     *
     * `unresolved` (`"spec :: METHOD path :: status:contentType"`): recorded
     * groups whose response schema could not be resolved at run end — a
     * bug-level signal (match-key disagreement, odd `$ref`, spec unlinked
     * mid-run) that tells "no drift" apart from "nothing to compare against".
     * `unwalkable` (`"... :pointer (reason)"`): observed pointers under
     * `anyOf` / `oneOf` / scalar / malformed nodes, where `required` has no
     * AND-semantic, so drift advice would mislead.
     *
     * @return array{reports: list<StrictRequiredReport>, unresolved: list<string>, unwalkable: list<string>}
     *
     * `$tracker` defaults to {@see StrictRequiredTracker::current()}; the
     * merge CLI passes the tracker it imported the sidecars into.
     *
     * @internal Consumed by CoverageReportSubscriber and CoverageMergeCommand.
     */
    public static function analyse(StrictRequiredMode $mode, ?StrictRequiredTracker $tracker = null): array
    {
        $tracker ??= StrictRequiredTracker::current();

        if ($mode === StrictRequiredMode::Off) {
            return ['reports' => [], 'unresolved' => [], 'unwalkable' => []];
        }

        $reports = [];
        $unresolved = [];
        $unwalkable = [];
        foreach ($tracker->recordedSpecsOn() as $specName) {
            $spec = self::reportsForSpec($specName, $tracker);
            array_push($reports, ...$spec['reports']);
            array_push($unresolved, ...$spec['unresolved']);
            array_push($unwalkable, ...$spec['unwalkable']);
        }
        sort($unresolved);
        sort($unwalkable);

        return ['reports' => $reports, 'unresolved' => $unresolved, 'unwalkable' => $unwalkable];
    }

    /**
     * @return array{reports: list<StrictRequiredReport>, unresolved: list<string>, unwalkable: list<string>}
     */
    private static function reportsForSpec(string $specName, StrictRequiredTracker $tracker): array
    {
        $observations = $tracker->getObservationsOn($specName);
        if ($observations === []) {
            return ['reports' => [], 'unresolved' => [], 'unwalkable' => []];
        }

        try {
            $spec = OpenApiSpecLoader::load($specName);
        } catch (InvalidOpenApiSpecException|SpecFileNotFoundException $e) {
            // A spec file unlinked or rewritten between bootstrap and
            // ExecutionFinished is not the asserter's job to escalate
            // (coverage reporting handles that channel) — but if we
            // silently dropped the observations, the user would see "no
            // drift" with no clue that the spec itself is the cause.
            // Degrade to an unresolved NOTE per observation, carrying the
            // load failure message so the diagnostic points at the spec
            // not at strict_required.
            $unresolvedAll = [];
            foreach ($observations as $endpointKey => $responses) {
                foreach (array_keys($responses) as $responseKey) {
                    $unresolvedAll[] = sprintf(
                        '%s :: %s :: %s (spec failed to load: %s)',
                        $specName,
                        $endpointKey,
                        $responseKey,
                        $e->getMessage(),
                    );
                }
            }

            return ['reports' => [], 'unresolved' => $unresolvedAll, 'unwalkable' => []];
        }

        $reports = [];
        $unresolved = [];
        $unwalkable = [];
        foreach ($observations as $endpointKey => $responses) {
            [$method, $path] = StrictRequiredSchemaWalker::splitEndpointKey($endpointKey);
            foreach ($responses as $responseKey => $row) {
                [$statusKey, $contentTypeKey] = StrictRequiredSchemaWalker::splitResponseKey($responseKey);
                $schemaNode = StrictRequiredSchemaWalker::resolveResponseSchema(
                    $spec,
                    $method,
                    $path,
                    $statusKey,
                    $contentTypeKey,
                );
                if ($schemaNode === null) {
                    // Schema does not exist for this observation. The
                    // validator only records on Success, so reaching this
                    // branch means either a $ref resolved to an unexpected
                    // shape or the path matcher and the asserter disagree
                    // on the canonical key — both are bug-level. Record
                    // the group so the subscriber can surface a NOTE; do
                    // not produce a drift report (`required = []` would
                    // falsely flag every always-present key).
                    $unresolved[] = sprintf('%s :: %s :: %s', $specName, $endpointKey, $responseKey);

                    continue;
                }

                $analysis = StrictRequiredSchemaWalker::analyse($schemaNode);

                // Sort the observed pointers so generated reports are
                // deterministic — useful for snapshot-style assertions and
                // stable CI diffs.
                $pointers = $row['pointers'];
                ksort($pointers);

                foreach ($pointers as $pointer => $alwaysPresent) {
                    $lookup = $analysis->lookup($pointer);
                    if ($lookup['kind'] === 'map') {
                        // Map-shaped node (`additionalProperties` schema
                        // form or `true`, no `properties`): observed keys
                        // are data, not shape (issue #437). Nothing to
                        // fix in the spec, so skip silently — no drift
                        // report and no NOTE.
                        continue;
                    }
                    if ($lookup['kind'] === 'disjunction') {
                        // The spec node at (or above) this pointer is a
                        // disjunction (`anyOf` / `oneOf`); the "add to
                        // required" advice does not apply. Surface as a
                        // NOTE separately from drift reports.
                        $unwalkable[] = sprintf(
                            '%s :: %s :: %s:%s (%s at %s)',
                            $specName,
                            $endpointKey,
                            $responseKey,
                            $pointer,
                            $lookup['reason'],
                            $lookup['coveringPointer'] === '' ? '<root>' : $lookup['coveringPointer'],
                        );

                        continue;
                    }

                    $missing = array_values(array_diff($alwaysPresent, $lookup['required']));
                    if ($missing === []) {
                        continue;
                    }
                    sort($missing);

                    $reports[] = new StrictRequiredReport(
                        specName: $specName,
                        method: $method,
                        path: $path,
                        statusKey: $statusKey,
                        contentTypeKey: $contentTypeKey,
                        missingFromRequired: $missing,
                        hits: $row['hits'],
                        schemaPointer: $pointer,
                    );
                }
            }
        }

        return ['reports' => $reports, 'unresolved' => $unresolved, 'unwalkable' => $unwalkable];
    }
}
