<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Request;

use Studio\Gesso\Validation\Support\ParameterStyle;

/**
 * Outcome of merging path-level and operation-level `parameters` entries.
 *
 * `$parameters` contains the deduplicated list of well-formed parameter
 * definitions that downstream per-transport validators should iterate.
 * `$specErrors` contains human-readable errors about malformed entries that
 * were dropped during collection — these are surfaced to callers alongside
 * any per-request validation errors so a single test run reports every
 * contract drift at once.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final readonly class CollectionResult
{
    /**
     * @param list<array<string, mixed>> $parameters
     * @param string[] $specErrors
     * @param list<string> $styleDefects the `specErrors` entries for a `style` / `explode` invalid for the parameter's location ({@see ParameterStyle::defect()})
     */
    public function __construct(
        public array $parameters,
        public array $specErrors,
        public array $styleDefects = [],
    ) {}
}
