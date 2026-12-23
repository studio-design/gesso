<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\RuleParity;

use JsonSerializable;
use Studio\Gesso\Baseline\RuleBaselineFile;
use Studio\Gesso\Internal\FailureCatalogue;

use function array_filter;
use function array_map;
use function array_values;
use function count;

/**
 * Result of the FormRequest rule / request schema comparison.
 *
 * @internal Not part of the package's public API. The versioned JSON emitted
 *           by `gesso:rules` is the supported machine-readable contract.
 *
 * @phpstan-type MismatchEntry array{spec: string, method: string, openapi_path: string, operation_id: ?string, form_request: string, location: string, field: string, keyword: string, rule: ?string, schema: ?string, direction: string, baselined: bool}
 * @phpstan-type UnanalysedEntry array{spec: string, method: string, openapi_path: string, operation_id: ?string, route_uri: string, form_request?: string, field?: string, rule?: string, reason: string, detail?: string}
 * @phpstan-type StaleEntry array{spec: string, method: string, openapi_path: string, location: string, field: string, keyword: string}
 */
final readonly class RuleParityResult implements JsonSerializable
{
    /**
     * @param list<string> $specs
     * @param int $operations Matched operations considered.
     * @param int $compared Operations whose rules were compared with a schema.
     * @param list<MismatchEntry> $mismatches
     * @param list<UnanalysedEntry> $unanalysed
     * @param list<StaleEntry> $staleBaseline
     */
    public function __construct(
        public array $specs,
        public int $operations,
        public int $compared,
        public array $mismatches,
        public array $unanalysed,
        public array $staleBaseline = [],
    ) {}

    /**
     * Marks the mismatches the baseline accepts. Entries that matched nothing
     * are stale only when the whole configured comparison ran.
     *
     * @param array<string, StaleEntry> $baseline by {@see RuleBaselineFile::key()}
     */
    public function withBaseline(array $baseline, bool $reportStale): self
    {
        $mismatches = [];
        $stale = $baseline;
        foreach ($this->mismatches as $mismatch) {
            $key = RuleBaselineFile::key($mismatch);
            $mismatches[] = [...$mismatch, 'baselined' => isset($baseline[$key])];
            unset($stale[$key]);
        }

        return new self($this->specs, $this->operations, $this->compared, $mismatches, $this->unanalysed, $reportStale ? array_values($stale) : []);
    }

    /** Mismatches no baseline entry accepts. */
    public function newMismatches(): int
    {
        return count(array_filter($this->mismatches, static fn(array $m): bool => !$m['baselined']));
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $new = $this->newMismatches();

        return [
            'schema_version' => 1,
            'specs' => $this->specs,
            'summary' => [
                'operations' => $this->operations,
                'compared' => $this->compared,
                'mismatches' => count($this->mismatches),
                'new' => $new,
                'baselined' => count($this->mismatches) - $new,
                'stale_baseline' => count($this->staleBaseline),
                'unanalysed' => count($this->unanalysed),
            ],
            'mismatches' => array_map(static fn(array $m): array => self::coded($m, $m['baselined'] ? null : 'GSO621'), $this->mismatches),
            'unanalysed' => $this->unanalysed,
            'stale_baseline' => array_map(static fn(array $s): array => self::coded($s, 'GSO420'), $this->staleBaseline),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function coded(array $row, ?string $code): array
    {
        return [...$row, 'code' => $code, 'docs_url' => $code === null ? null : FailureCatalogue::docsUrl($code)];
    }
}
