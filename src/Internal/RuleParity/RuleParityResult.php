<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal\RuleParity;

use JsonSerializable;

use function array_filter;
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

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $baselined = count(array_filter($this->mismatches, static fn(array $m): bool => $m['baselined']));

        return [
            'schema_version' => 1,
            'specs' => $this->specs,
            'summary' => [
                'operations' => $this->operations,
                'compared' => $this->compared,
                'mismatches' => count($this->mismatches),
                'new' => count($this->mismatches) - $baselined,
                'baselined' => $baselined,
                'stale_baseline' => count($this->staleBaseline),
                'unanalysed' => count($this->unanalysed),
            ],
            'mismatches' => $this->mismatches,
            'unanalysed' => $this->unanalysed,
            'stale_baseline' => $this->staleBaseline,
        ];
    }
}
