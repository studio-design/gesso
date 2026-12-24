<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use Faker\Generator;
use InvalidArgumentException;

use function count;
use function max;
use function sprintf;

/**
 * Deterministic branch-complete case generation over a converted JSON Schema.
 *
 * A pre-pass ({@see SchemaChoicePointEnumerator}) collects every composition
 * choice point; the derived case list contains one case per (choice point,
 * branch) pair — each pinned through a {@see CaseSelectionPlan} whose ancestor
 * selections force the targeted branch to be reachable — plus any
 * caller-requested extra rotation-only cases, and always at least one case.
 * For a fixed (schema, seed) every branch of every reachable choice point
 * therefore appears in at least one generated case.
 *
 * Every untargeted case keeps the existing loud self-check against the
 * converted schema. Targeted cases are different: a pinned branch's
 * reachability is undecidable in general — parent constraints such as
 * `oneOf` exclusivity, `const`, `minProperties`, or folded conditional
 * suppressions can forbid the pinned state on a perfectly valid schema. A
 * targeted case counts as covering its branch only when the value is valid
 * for the whole schema AND generation observed the target branch itself
 * being taken ({@see PinnedBranchObservation}) — whole-schema validity alone
 * cannot tell the target from a sibling branch that also matches the value.
 *
 * A single failed candidate proves nothing, so an unrealized target is
 * searched: attempts alternate the plain pinned view with a branch-refined
 * view (the branch content re-merged last, restoring non-conjunctive
 * keywords such as `pattern` that a later `allOf` merge displaced) across
 * iteration offsets that re-rotate every unpinned choice and redraw random
 * domains — at least {@see self::TARGET_SEARCH_ITERATIONS} offsets, widened
 * to cycle the widest choice point completely, since an unpinned sibling
 * rotation can gate the target's validity (e.g. via `dependentSchemas`).
 * A branch is dropped only on a static unreachability proof — generation
 * recorded a schema-derived contradiction at a node whose constraints are
 * unavoidable under the plan ({@see PinnedBranchObservation::$provenDeadEnd}):
 * an emptied enum/type intersection or const conflict, an absorbing `not`,
 * an exhausted finite const/enum domain, or impossible presence arithmetic.
 * Search failure is kept strictly apart: generator determinism is not
 * evidence that no other value exists on the schema, so without a proof the
 * run fails loudly instead of silently under-covering. If every case is
 * dropped, one rotation-only case still runs loudly, so an unsatisfiable
 * schema remains an error. Schemas outside the enumeration subset or beyond
 * its documented bounds throw from the pre-pass before anything is
 * generated.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class BranchCompleteCaseGenerator
{
    /**
     * Minimum iteration offsets tried per targeted case before concluding;
     * each offset runs a plain and a branch-refined attempt. The actual
     * width grows to the widest choice point's branch count plus one so a
     * single untargeted rotation is always cycled through completely — an
     * unpinned sibling choice can gate the target's validity (e.g. via
     * `dependentSchemas`) and must not run out of rounds before its
     * admissible pick comes up.
     */
    private const TARGET_SEARCH_ITERATIONS = 4;

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<PlannedSchemaCase>
     */
    public static function generate(array $schema, ?int $seed = null, int $extraCases = 0): array
    {
        if ($extraCases < 0) {
            throw new InvalidArgumentException(
                'BranchCompleteCaseGenerator::generate() requires extraCases >= 0, got ' . $extraCases . '.',
            );
        }

        $finite = FiniteSchema::of($schema);
        if ($finite !== $schema) {
            try {
                $cases = self::generate($finite, $seed, $extraCases);
            } catch (FuzzGenerationException|InvalidArgumentException $e) {
                throw RecursiveSchemaNotGenerated::noCase($e);
            }
            foreach ($cases as $case) {
                if (!SchemaValueValidator::isValid($case->value, $schema)) {
                    throw RecursiveSchemaNotGenerated::noCase();
                }
            }

            return $cases;
        }

        try {
            return self::generateCases($schema, $seed, $extraCases, false);
        } catch (FuzzGenerationException|InvalidArgumentException $failure) {
        }

        // The historical pass runs first and alone decides every schema it
        // generates, so their seeded output never moves. Only a failed run,
        // or a shape the enumeration rejected, is redone from the seed: with
        // dead discriminator routes skipped (#989), then as the last resort
        // (#993, #994), which resolves some shapes the earlier passes
        // reject, then with format values repaired (#1032). If every pass
        // fails, the historical failure is the one reported.
        // The dead-route pass enumerates like the historical one, so a shape
        // the enumeration rejected goes straight to the last resort.
        $passes = $failure instanceof FuzzGenerationException
            ? [static fn(): array => self::generateCases($schema, $seed, $extraCases, true)]
            : [];
        if (SchemaDataGenerator::lastResortApplies($schema)) {
            $passes[] = static fn(): array => SchemaDataGenerator::withLastResort(
                static fn(): array => self::generateCases($schema, $seed, $extraCases, true),
            );
        }
        if (SchemaDataGenerator::formatRepairApplies($schema)) {
            $passes[] = static fn(): array => SchemaDataGenerator::withFormatRepair(
                static fn(): array => SchemaDataGenerator::withLastResort(
                    static fn(): array => self::generateCases($schema, $seed, $extraCases, true),
                ),
            );
        }
        foreach ($passes as $pass) {
            try {
                return $pass();
            } catch (FuzzGenerationException|InvalidArgumentException) {
            }
        }

        throw $failure;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return list<PlannedSchemaCase>
     */
    private static function generateCases(array $schema, ?int $seed, int $extraCases, bool $skipDeadRoutes): array
    {
        $plans = [];
        $widestChoice = 0;
        foreach (SchemaChoicePointEnumerator::enumerate($schema) as $point) {
            $widestChoice = max($widestChoice, $point->branchCount);
            for ($branch = 0; $branch < $point->branchCount; $branch++) {
                $plans[] = new CaseSelectionPlan(
                    [...$point->ancestors, $point->pointer => $branch],
                    $point->pointer,
                    $branch,
                    skipDeadRoutes: $skipDeadRoutes,
                );
            }
        }
        if ($plans === []) {
            $plans[] = new CaseSelectionPlan([], skipDeadRoutes: $skipDeadRoutes);
        }
        for ($extra = 0; $extra < $extraCases; $extra++) {
            $plans[] = new CaseSelectionPlan([], skipDeadRoutes: $skipDeadRoutes);
        }

        $faker = SchemaDataGenerator::createFaker($seed);
        $cases = [];
        foreach ($plans as $index => $plan) {
            if ($plan->targetPointer === null) {
                $cases[] = new PlannedSchemaCase(SchemaDataGenerator::generateValid($schema, $faker, $index, $plan), $plan);

                continue;
            }

            $case = self::searchTarget($schema, $faker, $index, $plan, max(self::TARGET_SEARCH_ITERATIONS, $widestChoice + 1));
            if ($case !== null) {
                $cases[] = $case;
            }
        }

        // Dropping must never swallow a schema no value satisfies: if every
        // targeted case was dropped, one rotation-only case still runs and
        // fails loudly on an unsatisfiable schema.
        if ($cases === []) {
            $index = count($plans);
            $plan = new CaseSelectionPlan([], skipDeadRoutes: $skipDeadRoutes);
            $cases[] = new PlannedSchemaCase(SchemaDataGenerator::generateValid($schema, $faker, $index, $plan), $plan);
        }

        return $cases;
    }

    /**
     * Search for a value that realizes the plan's target branch; null means
     * the branch is a proven (deterministic) dead end and its case is
     * dropped. See the class docblock for the drop/throw semantics.
     *
     * @param array<string, mixed> $schema
     */
    private static function searchTarget(
        array $schema,
        ?Generator $faker,
        int $index,
        CaseSelectionPlan $plan,
        int $rounds,
    ): ?PlannedSchemaCase {
        $attempts = 0;
        $case = self::searchRounds($schema, $faker, $index, $plan, $rounds, $attempts);
        if ($case === false) {
            // Only once the historical search failed: name-aware filling
            // could otherwise change a value that generated before.
            $retried = 0;
            $case = SchemaDataGenerator::withNameAwareFill(
                static fn(): null|false|PlannedSchemaCase => self::searchRounds($schema, $faker, $index, $plan, $rounds, $retried),
            );
        }
        if ($case !== false) {
            return $case;
        }

        SchemaDataGenerator::throwNameShortfall();

        // No proof and no success: generator determinism or a too-narrow
        // synthesis repertoire is not evidence that no other value exists
        // on the schema, so silent dropping here would under-cover. Fail
        // loudly instead.
        throw new FuzzGenerationException(sprintf(
            "Branch %d of choice point '%s' was not realized after %d attempts and could not be "
            . 'proven unreachable; this schema is outside the branch-complete generation subset.',
            $plan->targetBranch ?? -1,
            $plan->targetPointer ?? '',
            $attempts,
        ), $index);
    }

    /**
     * The search rounds of {@see self::searchTarget()}: the realized case,
     * null for a proven dead end, or false when every round failed.
     *
     * @param array<string, mixed> $schema
     */
    private static function searchRounds(
        array $schema,
        ?Generator $faker,
        int $index,
        CaseSelectionPlan $plan,
        int $rounds,
        int &$attempts,
    ): null|false|PlannedSchemaCase {
        for ($round = 0; $round < $rounds; $round++) {
            foreach ([false, true] as $refine) {
                $attempt = new CaseSelectionPlan(
                    $plan->selections,
                    $plan->targetPointer,
                    $plan->targetBranch,
                    $refine,
                    $plan->skipDeadRoutes,
                );
                $value = SchemaDataGenerator::generateOne($schema, $faker, $index + $round, $attempt);
                if ($attempt->observation->targetSatisfied && SchemaValueValidator::isValid($value, $schema)) {
                    return new PlannedSchemaCase($value, $attempt);
                }
                if ($attempt->observation->provenDeadEnd) {
                    // A schema-derived proof (statically empty domain at a
                    // forced node, presence arithmetic) that the pinned view
                    // admits no value: no search can succeed, drop now.
                    return null;
                }
                $attempts++;
            }
        }

        return false;
    }
}
