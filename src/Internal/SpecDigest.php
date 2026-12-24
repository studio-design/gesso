<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Studio\Gesso\Cli\CoverageGateCommand;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Throwable;

use function array_unique;
use function array_values;
use function sort;

/**
 * Which spec a coverage report was collected against (issue #1014): the
 * digest of what `coverage:gate` compares, so two specs share a digest exactly
 * when the gate would see no change between them.
 *
 * @phpstan-type SpecDigestBlock array{version: int, digests: list<string>, workers_missing: int}
 *
 * @internal The `spec_digest` report block and sidecar half are the supported surface.
 */
final class SpecDigest
{
    /** Bump when a change to the gate's fingerprint changes the digest of an unchanged spec. */
    public const VERSION = 1;

    private function __construct() {}

    /** Null when the spec does not load or {@see CoverageGateCommand::specDigest()} has none for it. */
    public static function forLoaded(string $specName): ?string
    {
        try {
            return CoverageGateCommand::specDigest(OpenApiSpecLoader::load($specName));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param list<string> $digests
     *
     * @return SpecDigestBlock
     */
    public static function block(array $digests, int $workersMissing): array
    {
        $digests = array_values(array_unique($digests));
        sort($digests);

        return ['version' => self::VERSION, 'digests' => $digests, 'workers_missing' => $workersMissing];
    }
}
