<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

/**
 * A pinned per-case branch selection for {@see SchemaDataGenerator}.
 *
 * `selections` maps choice-point JSON Pointers (as reported by
 * {@see SchemaChoicePointEnumerator}) to the branch generation must take
 * there; every choice point without an entry keeps the documented rotation
 * strategy for the case's iteration index. `targetPointer`/`targetBranch`
 * identify the (choice point, branch) pair the case exists to cover — null
 * for extra rotation-only cases — so failures can name the pinned branch.
 * `observation` is filled in by generation: it records whether the target
 * branch was actually taken by the produced value. `refineTarget` marks a
 * target-search retry attempt: the composition site re-merges the target
 * branch's own content after all other merges, so non-conjunctive keywords
 * (`pattern`, `format`) displaced by a later `allOf` merge aim back at the
 * branch itself. `skipDeadRoutes` marks the fallback pass
 * {@see BranchCompleteCaseGenerator::generate()} runs only after the
 * historical pass failed: rotation then passes over conditionals that
 * statically empty a required property, and a forced item may prove a dead
 * end.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final readonly class CaseSelectionPlan
{
    public PinnedBranchObservation $observation;

    /** @param array<string, int> $selections */
    public function __construct(
        public array $selections,
        public ?string $targetPointer = null,
        public ?int $targetBranch = null,
        public bool $refineTarget = false,
        public bool $skipDeadRoutes = false,
    ) {
        $this->observation = new PinnedBranchObservation();
    }

    public function branchFor(string $pointer): ?int
    {
        return $this->selections[$pointer] ?? null;
    }
}
