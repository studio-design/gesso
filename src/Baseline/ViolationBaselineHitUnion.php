<?php

declare(strict_types=1);

namespace Studio\Gesso\Baseline;

use function array_fill_keys;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_map;
use function array_sum;

/**
 * The `baselineHits` halves of a merge, folded one sidecar at a time
 * (issue #740). Only what the stale evaluation needs is kept: the union of
 * the hits, the keys every worker enforced, and why a worker's hits might
 * prove nothing — never one worker's whole enforced baseline.
 *
 * @internal Used by `gesso coverage:merge`.
 *
 * @phpstan-import-type HitState from ViolationBaselineEnforcer
 */
final class ViolationBaselineHitUnion
{
    private readonly ViolationBaseline $hits;

    /** @var null|array<string, true> keys every worker enforced; null before the first half */
    private ?array $enforcedEverywhere = null;
    private int $count = 0;

    /** @var list<string> */
    private array $partialRuns = [];

    /** @var list<string> */
    private array $incomplete = [];

    /** @var array<string, int> how many sidecars each named shard wrote */
    private array $shards = [];

    public function __construct()
    {
        $this->hits = new ViolationBaseline();
    }

    /** @param HitState $state */
    public function add(array $state): void
    {
        $this->count++;
        $enforced = $state['enforced'];
        foreach ($state['hits']->sorted() as $hit) {
            if ($enforced->contains($hit)) {
                $this->hits->add($hit);
            }
        }
        $keys = array_fill_keys(
            array_map(static fn(ViolationFingerprint $entry): string => $entry->key(), $enforced->sorted()),
            true,
        );
        $this->enforcedEverywhere = $this->enforcedEverywhere === null
            ? $keys
            : array_intersect_key($this->enforcedEverywhere, $keys);
        if ($state['partialRun'] !== null) {
            $this->partialRuns[] = $state['partialRun'];
        }
        if ($state['incomplete'] !== null) {
            $this->incomplete[] = $state['incomplete'];
        }
        if ($state['shard'] !== null) {
            $this->shards[$state['shard']] = ($this->shards[$state['shard']] ?? 0) + 1;
        }
    }

    /** Sidecars folded in. */
    public function count(): int
    {
        return $this->count;
    }

    /** Every enforced entry some worker hit. */
    public function hits(): ViolationBaseline
    {
        return $this->hits;
    }

    /** Whether every worker enforced `$entry`, so an unhit entry is evidence. */
    public function enforcedByEveryWorker(ViolationFingerprint $entry): bool
    {
        return $this->enforcedEverywhere !== null && array_key_exists($entry->key(), $this->enforcedEverywhere);
    }

    /** @return list<string> one partial-selection reason per worker that had one */
    public function partialRuns(): array
    {
        return $this->partialRuns;
    }

    /** @return list<string> one reason per worker that did not complete cleanly */
    public function incomplete(): array
    {
        return $this->incomplete;
    }

    /** Sidecars written by named shards (`GESSO_SIDECAR_TOKEN`). */
    public function namedShardCount(): int
    {
        return array_sum($this->shards);
    }

    /** @return array<string, int> named shards that wrote more than one sidecar, with their count */
    public function duplicateShards(): array
    {
        return array_filter($this->shards, static fn(int $times): bool => $times > 1);
    }
}
