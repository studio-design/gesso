<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Fixtures\Phpstan\Aliases;

/**
 * Bodies built as `phpstan-aliases.json` describes them. PHPStan must report
 * nothing here, including for the extra key an open object allows.
 */
final class Conforming
{
    /** @return OpenApiPet */
    public function pet(bool $tagged): array
    {
        $pet = [
            'id' => 1,
            'name' => 'Rex',
            'status' => 'available',
            'owner-name' => 'Ann',
            'weight' => 1.5,
            'photos' => ['a.png'],
            'extra' => true,
        ];
        if ($tagged) {
            $pet['tag'] = null;
        }

        return $pet;
    }

    /** @return OpenApiListPets200 */
    public function list(): array
    {
        return [$this->pet(true), $this->pet(false)];
    }

    /** @return OpenApiListPetsDefault */
    public function error(): array
    {
        return ['code' => 404, 'message' => 'Not found', 'detail' => null];
    }

    /** @return OpenApiLabels */
    public function labels(): array
    {
        return ['primary' => 'a', 'secondary' => 'b'];
    }

    /** @return OpenApiNamedPet */
    public function namedPet(): array
    {
        return [...$this->pet(false), 'nickname' => 'R'];
    }

    /** @return OpenApiPetKey */
    public function petKey(bool $self): int|string
    {
        return $self ? 'self' : 7;
    }

    /** @return OpenApiPlaceholder */
    public function placeholder(): string
    {
        return '%unknown%';
    }

    /** @return OpenApiGetPetsPetIdTags200 */
    public function tags(): array
    {
        return ['red' => 2];
    }
}
