<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Closure;
use Studio\Gesso\Validation\Response\ResponseSchemaResolutionOutcome;
use Studio\Gesso\Validation\Response\ResponseSchemaResolver;

use function in_array;

/**
 * Marks the time during which a contract check sends a request that the API
 * must refuse, so that the framework adapters' automatic validation does not
 * fail the test for the violation the check makes on purpose.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class RejectionProbe
{
    private static bool $inFlight = false;

    private function __construct() {}

    /**
     * @template T
     *
     * @param Closure(): T $dispatch
     *
     * @return T
     */
    public static function during(Closure $dispatch): mixed
    {
        $previous = self::$inFlight;
        self::$inFlight = true;

        try {
            return $dispatch();
        } finally {
            self::$inFlight = $previous;
        }
    }

    public static function inFlight(): bool
    {
        return self::$inFlight;
    }

    /**
     * Whether the spec leaves the method or the status of a probe's answer
     * out: the check scores the status, and there is no schema to hold it to.
     * A documented refusal is validated and covered like any other response.
     */
    public static function isUndocumented(string $specName, string $method, string $path, int $status): bool
    {
        return $specName !== '' && in_array(
            (new ResponseSchemaResolver())->resolve($specName, $method, $path, $status)->outcome,
            [ResponseSchemaResolutionOutcome::MethodNotDefined, ResponseSchemaResolutionOutcome::StatusNotDeclared],
            true,
        );
    }
}
