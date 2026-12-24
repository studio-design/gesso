<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use Studio\Gesso\OpenApiVersion;

use function is_string;
use function str_starts_with;

/**
 * The media position belongs to the reference site. An external file
 * containing a Media Type Object has no surrounding content map of its own.
 *
 * @internal State for the reference walker.
 */
enum MediaPosition
{
    case Other;
    case MediaMap;
    case MediaType;
    case ObjectOnly;
    case Extension;
    /** Below an `x-` field of a Schema Object. */
    case SchemaExtension;

    /** No validator reads what is here, so a reference cycle may end in a plain `$ref`. */
    public function isExtension(): bool
    {
        return $this === self::Extension || $this === self::SchemaExtension;
    }

    public function allowsBooleanTarget(OpenApiVersion $version): bool
    {
        return $version !== OpenApiVersion::V3_0 && $this !== self::ObjectOnly && $this !== self::Extension;
    }

    public function acceptsBoolean(int|string $key, OpenApiVersion $version): bool
    {
        return $this === self::MediaType && match ($key) {
            'schema' => $version !== OpenApiVersion::V3_0,
            'itemSchema' => $version === OpenApiVersion::V3_2,
            default => false,
        };
    }

    public function child(int|string $key, OpenApiVersion $version, bool $isKeyword): self
    {
        if ($this === self::MediaMap) {
            return self::MediaType;
        }
        if ($this === self::SchemaExtension) {
            return $this;
        }
        if ($this === self::Extension || ($isKeyword && is_string($key) && str_starts_with($key, 'x-'))) {
            return self::Extension;
        }
        if (!$isKeyword) {
            return self::Other;
        }

        return match ($key) {
            'content' => self::MediaMap,
            'mediaTypes' => $version === OpenApiVersion::V3_2 ? self::MediaMap : self::Other,
            'schema', 'itemSchema' => $this->acceptsBoolean($key, $version) ? self::Other : self::ObjectOnly,
            default => self::Other,
        };
    }
}
