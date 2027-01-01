<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use Studio\Gesso\OpenApiVersion;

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
    case Components;

    /** A map whose `x-` keys are extensions, not names: `paths`, and `responses` of an operation. */
    case ExtensibleMap;

    public function allowsBooleanTarget(OpenApiVersion $version): bool
    {
        return $version !== OpenApiVersion::V3_0 && $this !== self::ObjectOnly;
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
        if (!$isKeyword) {
            return self::Other;
        }

        return match ($key) {
            'content' => self::MediaMap,
            'mediaTypes' => $version === OpenApiVersion::V3_2 ? self::MediaMap : self::Other,
            'schema', 'itemSchema' => $this->acceptsBoolean($key, $version) ? self::Other : self::ObjectOnly,
            'components' => self::Components,
            'paths' => self::ExtensibleMap,
            'responses' => $this === self::Components ? self::Other : self::ExtensibleMap,
            default => self::Other,
        };
    }
}
