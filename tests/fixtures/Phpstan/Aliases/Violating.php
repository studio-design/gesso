<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Fixtures\Phpstan\Aliases;

/**
 * One contract break per method. Each line PHPStan must report ends in a
 * marker comment the integration test reads.
 */
final class Violating
{
    /** @return OpenApiPet */
    public function wrongValueType(): array
    {
        return ['id' => '1', 'name' => 'Rex', 'status' => 'sold']; // reported
    }

    /** @return OpenApiPet */
    public function missingRequiredKey(): array
    {
        return ['id' => 1, 'status' => 'sold']; // reported
    }

    /** @return OpenApiError */
    public function extraKeyOnClosedObject(): array
    {
        return ['code' => 500, 'message' => 'm', 'trace' => 'x']; // reported
    }

    /** @return OpenApiPet */
    public function enumWiderThanTheSpec(string $status): array
    {
        return ['id' => 1, 'name' => 'Rex', 'status' => $status]; // reported
    }

    /** @return OpenApiMeta */
    public function listForAnOpenObject(): array
    {
        return ['unexpected']; // reported
    }

    /** @return OpenApiNamedPet */
    public function allOfBranchKeyMissing(): array
    {
        return ['id' => 1, 'name' => 'Rex', 'status' => 'sold']; // reported
    }

    /** @return OpenApiPetKey */
    public function valueNoAnyOfBranchAccepts(?bool $self, int $id): int|string
    {
        return $self === null ? $id : ($self ? 'self' : 'other'); // reported
    }

    /** @return OpenApiError */
    public function keySetOnlyInABranch(bool $found): array
    {
        $error = ['code' => 404];
        if ($found) {
            $error['message'] = 'Not found';
        }

        return $error; // reported
    }
}
