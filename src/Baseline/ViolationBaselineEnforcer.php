<?php

declare(strict_types=1);

namespace Studio\Gesso\Baseline;

use Closure;
use InvalidArgumentException;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\OpenApiValidationResult;

use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function get_debug_type;
use function implode;
use function is_array;
use function is_string;
use function sprintf;

/**
 * Run-level enforcement of a committed violation baseline (issue #402).
 *
 * Installed by the PHPUnit extension when a `baseline_file` is configured
 * and the run is not a generation run. A failing result is suppressed only
 * when **every** one of its issues is baselined — any new violation keeps
 * the full, unmodified assertion failure so the ratchet only ever moves
 * forward. Baselined entries that occur are tracked as hits; the
 * end-of-run summary reports never-hit entries as stale (removable).
 *
 * Like the collector, {@see current()} is nullable on purpose: a `null`
 * enforcer means "no baseline is loaded" and adapters take the normal
 * assertion path, so no lazy default instance may ever exist. The extension
 * installs at most one of collector and enforcer per run.
 *
 * Under a parallel runner each worker sees only its share of the suite, so
 * it stages its hits in the sidecar envelope ({@see exportState()}) and
 * `gesso coverage:merge` evaluates staleness on their union (issue #740).
 *
 * @internal Implementation detail of the violation baseline; the
 *           `baseline_file` / `baseline_stale` extension parameters are
 *           the supported surface.
 *
 * @phpstan-type HitState array{
 *     enforced: ViolationBaseline,
 *     hits: ViolationBaseline,
 *     partialRun: string|null,
 *     incomplete: string|null,
 *     shard: string|null,
 * }
 */
final class ViolationBaselineEnforcer
{
    /** Version of the sidecar `baselineHits` half; parseState() rejects every other one. */
    public const HIT_STATE_VERSION = 1;

    /** @var array<string, true> keyed by fingerprint key */
    private array $hitKeys = [];

    /** @var Closure(): ViolationBaseline|ViolationBaseline */
    private Closure|ViolationBaseline $baseline;

    /**
     * @param Closure(): ViolationBaseline|ViolationBaseline $baseline a closure defers reading the
     *                                                                 file to the first violation
     *                                                                 (issue #865: a child process
     *                                                                 whose tests pass never reads it)
     */
    public function __construct(Closure|ViolationBaseline $baseline)
    {
        $this->baseline = $baseline;
    }

    public static function current(): ?self
    {
        return RunState::slots()->baselineEnforcer;
    }

    public static function setCurrent(self $enforcer): void
    {
        RunState::slots()->baselineEnforcer = $enforcer;
    }

    public static function resetCurrent(): void
    {
        RunState::slots()->baselineEnforcer = null;
    }

    /**
     * Validate a `baselineHits` half. Every field is required: a missing
     * one must not read as "clean".
     *
     * @param array<mixed, mixed> $state
     *
     * @return HitState
     *
     * @throws InvalidArgumentException on an unknown version, a missing
     *                                  field, or a field of the wrong type
     */
    public static function parseState(array $state): array
    {
        if (($state['version'] ?? null) !== self::HIT_STATE_VERSION) {
            throw new InvalidArgumentException(sprintf(
                'Sidecar "baselineHits" version must be %d; got %s. Run every worker on the same Gesso version as the merge step.',
                self::HIT_STATE_VERSION,
                get_debug_type($state['version'] ?? null),
            ));
        }
        foreach (['enforced', 'hits', 'partialRun', 'incomplete', 'shard'] as $field) {
            if (!array_key_exists($field, $state)) {
                throw new InvalidArgumentException(sprintf('Sidecar "baselineHits" is missing "%s".', $field));
            }
        }
        $enforced = $state['enforced'];
        $hits = $state['hits'];
        $partialRun = $state['partialRun'];
        $incomplete = $state['incomplete'];
        $shard = $state['shard'];
        if (
            !is_array($enforced) ||
            !is_array($hits) ||
            ($partialRun !== null && !is_string($partialRun)) ||
            ($incomplete !== null && !is_string($incomplete)) ||
            ($shard !== null && !is_string($shard))
        ) {
            throw new InvalidArgumentException(
                'Sidecar "baselineHits" fields must be enforced: object, hits: object, partialRun: string|null, incomplete: string|null, shard: string|null.',
            );
        }

        return [
            'enforced' => ViolationBaselineFile::parseDocument($enforced),
            'hits' => ViolationBaselineFile::parseDocument($hits),
            'partialRun' => $partialRun,
            'incomplete' => $incomplete,
            'shard' => $shard,
        ];
    }

    /**
     * The stale-entry listing shared by the sequential summary and the merge
     * (and the step-summary block): one `  - <entry>` line per entry.
     *
     * @param list<ViolationFingerprint> $stale
     */
    public static function renderStaleListing(array $stale): string
    {
        return implode("\n", array_map(
            static fn(ViolationFingerprint $fingerprint): string => '  - ' . $fingerprint->describe(),
            $stale,
        ));
    }

    /** @param list<ViolationFingerprint> $stale */
    public static function renderStaleMessage(array $stale, bool $isFatal): string
    {
        return sprintf(
            "[Gesso] %s: %s %d baseline entry(ies) no longer occurred and can be removed from the baseline file:\n%s\n",
            $isFatal ? 'FATAL' : 'NOTE',
            FailureCatalogue::tag('GSO414'),
            count($stale),
            self::renderStaleListing($stale),
        );
    }

    /**
     * Whether a failing result is fully covered by the baseline. Every
     * baselined issue is marked as hit even when the overall verdict is
     * "not suppressed" — the entry did occur, so it must not be reported
     * as stale just because a new violation failed the same assertion.
     *
     * `$excludeCategory` skips issues of one category from the verdict:
     * after a suppressed body-decode failure the validator ran against an
     * absent placeholder body, so same-side body issues are artifacts of
     * the decode failure, not violations the baseline needs to cover
     * (mirroring the collector's generation-time exclusion).
     *
     * The PSR-7 adapter folds decode failures into the result itself as
     * `parse`-keyword issues, so the same artifact exclusion is derived
     * from the issue list here: only the `parse` issue of an affected
     * category needs baseline coverage, its placeholder siblings do not
     * ({@see ViolationFingerprint::decodeFailureCategories()}).
     */
    public function suppressesResult(
        string $specName,
        OpenApiValidationResult $result,
        string $fallbackMethod,
        string $fallbackPath,
        ?string $excludeCategory = null,
    ): bool {
        $artifactCategories = ViolationFingerprint::decodeFailureCategories($result->issues());
        $allBaselined = true;
        foreach ($result->issues() as $issue) {
            if ($issue->category === $excludeCategory || ViolationFingerprint::isContextOnly($issue)) {
                continue;
            }
            if (
                $issue->keyword !== ViolationFingerprint::KEYWORD_PARSE &&
                isset($artifactCategories[$issue->category])
            ) {
                continue;
            }

            $fingerprint = ViolationFingerprint::fromIssue($specName, $issue, $fallbackMethod, $fallbackPath);
            if ($this->baseline()->contains($fingerprint)) {
                $this->hitKeys[$fingerprint->key()] = true;
            } else {
                $allBaselined = false;
            }
        }

        return $allBaselined;
    }

    /**
     * Whether a body-decode failure is baselined. The fingerprint must be
     * rebuilt exactly as the adapters record it at generation time
     * ({@see ViolationFingerprint::forDecodeFailure()}): raw request
     * method / path with no matched status, content-type, or pointer
     * context, because the failure happens before path matching.
     */
    public function suppressesDecodeFailure(
        string $specName,
        string $method,
        string $path,
        string $category,
    ): bool {
        $fingerprint = ViolationFingerprint::forDecodeFailure($specName, $method, $path, $category);

        if (!$this->baseline()->contains($fingerprint)) {
            return false;
        }

        $this->hitKeys[$fingerprint->key()] = true;

        return true;
    }

    public function baseline(): ViolationBaseline
    {
        if ($this->baseline instanceof Closure) {
            $this->baseline = ($this->baseline)();
        }

        return $this->baseline;
    }

    /**
     * Keys of the entries hit so far (issue #865: what a child process hands
     * back; reading them never loads a deferred baseline).
     *
     * @return list<string>
     */
    public function hitKeys(): array
    {
        return array_keys($this->hitKeys);
    }

    /**
     * Mark entries a child process hit, by {@see hitKeys()}. Keys outside
     * this baseline are ignored.
     *
     * @param list<string> $keys
     */
    public function markHitKeys(array $keys): void
    {
        if ($keys === []) {
            return;
        }
        $keys = array_flip($keys);
        foreach ($this->baseline()->sorted() as $fingerprint) {
            if (array_key_exists($fingerprint->key(), $keys)) {
                $this->hitKeys[$fingerprint->key()] = true;
            }
        }
    }

    public function hitCount(): int
    {
        return count($this->hitKeys);
    }

    /**
     * Baseline entries that never occurred during this run, in the
     * baseline's deterministic order. Meaningful only after a full run —
     * a subset run cannot prove an entry no longer occurs.
     *
     * @return list<ViolationFingerprint>
     */
    public function staleEntries(): array
    {
        return array_values(array_filter(
            $this->baseline()->sorted(),
            fn(ViolationFingerprint $fingerprint): bool => !array_key_exists($fingerprint->key(), $this->hitKeys),
        ));
    }

    /**
     * Mark entries another process hit (issue #740: the merge replays each
     * worker's staged hits). Hits outside this baseline are ignored.
     */
    public function markHits(ViolationBaseline $hits): void
    {
        foreach ($hits->sorted() as $fingerprint) {
            if ($this->baseline()->contains($fingerprint)) {
                $this->hitKeys[$fingerprint->key()] = true;
            }
        }
    }

    /**
     * The worker's `baselineHits` sidecar half (issue #740): the baseline it
     * enforced, the entries of it that occurred, and why those hits might
     * not prove an entry stale (`$partialRun`, `$incomplete`; the merge skips
     * evaluation when any worker sets one). Carrying the enforced baseline,
     * not a digest, lets the merge re-evaluate kept sidecars after entries
     * were removed from the file. `$shard` names a named shard (null for a
     * paratest worker), so the merge can spot one shard arriving twice.
     *
     * @return array{version: int, enforced: array<string, mixed>, hits: array<string, mixed>, partialRun: null|string, incomplete: null|string, shard: null|string}
     */
    public function exportState(?string $partialRun, ?string $incomplete, ?string $shard): array
    {
        $hits = new ViolationBaseline();
        foreach ($this->baseline()->sorted() as $fingerprint) {
            if (array_key_exists($fingerprint->key(), $this->hitKeys)) {
                $hits->add($fingerprint);
            }
        }

        return [
            'version' => self::HIT_STATE_VERSION,
            'enforced' => ViolationBaselineFile::toDocument($this->baseline()),
            'hits' => ViolationBaselineFile::toDocument($hits),
            'partialRun' => $partialRun,
            'incomplete' => $incomplete,
            'shard' => $shard,
        ];
    }
}
