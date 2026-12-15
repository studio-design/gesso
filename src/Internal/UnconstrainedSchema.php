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
 * Issue #776: whether a declared response media type's body schema
 * constrains nothing, so a passing validation says nothing about the body.
 *
 * Syntactic and fail-closed: only an omitted `schema`, or a schema object
 * whose every key carries no validation weight, qualifies. Anything the
 * validator might still reject (a type, a combiner, a malformed node)
 * stays constrained. The loader has already mapped a valid boolean root
 * to `{}` for true or `{"not":true}` for false. A raw boolean here is
 * still malformed, for example in OpenAPI 3.0.
 *
 * @internal Coverage report implementation detail.
 */
final class UnconstrainedSchema
{
    /**
     * JSON Schema 2020-12 meta-data annotations the validator never checks
     * at the schema root: `default` is not applied (#935), and `readOnly` /
     * `writeOnly` are enforced only on properties (issue #937).
     */
    private const ROOT_ANNOTATION_KEYS = ['default', 'readOnly', 'writeOnly'];

    /**
     * @param string $contentTypeKey the spec's media-type key, as declared
     * @param mixed $media the resolved Media Type Object
     */
    public static function isUnconstrainedMediaType(string $contentTypeKey, mixed $media): bool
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
                in_array($key, self::ROOT_ANNOTATION_KEYS, true) ||
                ($key === 'additionalProperties' && ($value === true || $value === []))
            ) {
                continue;
            }

            return false;
        }

        return true;
    }
}
