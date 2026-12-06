<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Studio\Gesso\Validation\Support\MalformedSpecNode;

use function array_key_exists;
use function in_array;
use function str_starts_with;

/**
 * Issue #776: whether a declared response media type validates its body
 * against nothing, so a passing validation proves only status, content type,
 * body presence and headers.
 *
 * Syntactic and fail-closed: only an omitted `schema`, or a schema object
 * whose every key carries no validation weight, qualifies. Anything the
 * validator might still reject (a type, a combiner, a malformed node, root
 * `true`, which the validator refuses) is not vacuous.
 *
 * @internal Coverage report implementation detail.
 */
final class VacuousSchema
{
    /**
     * @param string $contentTypeKey the spec's media-type key, as declared
     * @param mixed $media the resolved Media Type Object
     */
    public static function isVacuousMediaType(string $contentTypeKey, mixed $media): bool
    {
        // Only media types whose body the validator judges by `schema`; a
        // non-JSON entry without one is never validated, so it stays honest.
        $mediaType = ContentTypeMatcher::normalizeMediaType($contentTypeKey);
        if (!ContentTypeMatcher::isJsonContentType($mediaType) && $mediaType !== FormBodyDecoder::URLENCODED) {
            return false;
        }
        if (MalformedSpecNode::isMalformed($media) || array_key_exists('itemSchema', $media)) {
            return false;
        }
        if (!array_key_exists('schema', $media)) {
            return true;
        }

        $schema = $media['schema'];
        if (MalformedSpecNode::isMalformed($schema)) {
            return false;
        }
        foreach ($schema as $key => $value) {
            $key = (string) $key;
            if (
                in_array($key, OpenApiRefResolver::ANNOTATION_ONLY_SIBLING_KEYS, true) ||
                str_starts_with($key, 'x-') ||
                $key === 'readOnly' ||
                ($key === 'additionalProperties' && ($value === true || $value === []))
            ) {
                continue;
            }

            return false;
        }

        return true;
    }
}
