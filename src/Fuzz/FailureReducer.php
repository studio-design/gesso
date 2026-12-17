<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use InvalidArgumentException;
use stdClass;

use function array_is_list;
use function array_keys;
use function is_array;

/**
 * Deterministically removes payload members while preserving a caller-defined
 * failure classification (for example `status:500` or an exception class).
 */
final class FailureReducer
{
    /** @param callable(ExploredCase): ?string $classify */
    public static function reduce(ExploredCase $case, callable $classify): ExploredCase
    {
        $classification = $classify($case);
        if ($classification === null || $classification === '') {
            throw new InvalidArgumentException('FailureReducer requires the original case to have a failure classification.');
        }

        if (!is_array($case->body)) {
            return $case;
        }

        $body = $case->body;
        $object = !array_is_list($body);
        foreach (array_keys($body) as $key) {
            $candidate = $body;
            unset($candidate[$key]);
            if ($classify($case->withBody(self::emptied($candidate, $object))) === $classification) {
                $body = $candidate;
            }
        }

        return $case->withBody(self::emptied($body, $object));
    }

    /**
     * An object with every member removed is `{}`, not the `[]` an empty
     * PHP array encodes to.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>|stdClass
     */
    private static function emptied(array $body, bool $object): array|stdClass
    {
        return $body === [] && $object ? new stdClass() : $body;
    }
}
