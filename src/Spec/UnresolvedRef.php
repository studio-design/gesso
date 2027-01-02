<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;

use function count;
use function is_array;
use function sprintf;

/**
 * A `$ref` that a defect of the document keeps from resolving (issue #1210).
 * It stands where the reference was and in place of every operation that
 * reaches it. It is not an array, so every reader takes the node for malformed
 * and none can take it for a schema that accepts everything.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final readonly class UnresolvedRef
{
    /** Top-level key of a loaded document: the list of its unresolved references. Absent when there are none. */
    public const LIST_KEY = 'x-studio-gesso-unresolved-refs';

    /**
     * Defects of the documents themselves. The other reasons come from the
     * configuration, the environment or a safety check, would hit many
     * references at once, and still refuse the whole document.
     */
    public const REASONS = [
        InvalidOpenApiSpecReason::UnresolvableRef,
        InvalidOpenApiSpecReason::NonObjectRefTarget,
        InvalidOpenApiSpecReason::NonStringRef,
        InvalidOpenApiSpecReason::EmptyRef,
        InvalidOpenApiSpecReason::RootPointerRef,
        InvalidOpenApiSpecReason::BareFragmentRef,
        InvalidOpenApiSpecReason::CircularRef,
        InvalidOpenApiSpecReason::FileSchemeNotSupported,
        InvalidOpenApiSpecReason::LocalRefNotFound,
        InvalidOpenApiSpecReason::MalformedJson,
        InvalidOpenApiSpecReason::MalformedYaml,
        InvalidOpenApiSpecReason::NonMappingRoot,
        InvalidOpenApiSpecReason::UnsupportedExtension,
    ];

    /** Holds the parts of the exception: a trace would keep the loaded document from being serialized. */
    public function __construct(
        public InvalidOpenApiSpecReason $reason,
        public string $message,
        public ?string $ref,
    ) {}

    /**
     * @param array<string, mixed> $spec a loaded document
     *
     * @return list<self>
     */
    public static function in(array $spec): array
    {
        $refs = $spec[self::LIST_KEY] ?? null;

        // A document may use the name for its own data.
        /** @var list<self> */
        return is_array($refs) && ($refs[0] ?? null) instanceof self ? $refs : [];
    }

    /**
     * One sentence on what the document cannot validate, or null when every reference resolves.
     *
     * @param array<string, mixed> $spec a loaded document
     */
    public static function summary(array $spec): ?string
    {
        $refs = self::in($spec);
        if ($refs === []) {
            return null;
        }

        $operations = 0;
        foreach (['paths', 'webhooks'] as $section) {
            foreach (is_array($spec[$section] ?? null) ? $spec[$section] : [] as $pathItem) {
                if ($pathItem instanceof self) {
                    $operations++;
                }
                foreach (is_array($pathItem) ? OpenApiOperationResolver::declaredOperations($pathItem) : [] as $declared) {
                    $operations += $declared['operation'] instanceof self ? 1 : 0;
                }
            }
        }

        return sprintf(
            '%d unresolvable $ref%s, %d operation%s cannot be validated. First: %s',
            count($refs),
            count($refs) === 1 ? '' : 's',
            $operations,
            $operations === 1 ? '' : 's',
            $refs[0]->message,
        );
    }

    public function exception(?string $specName = null): InvalidOpenApiSpecException
    {
        return new InvalidOpenApiSpecException($this->reason, $this->message, $this->ref, $specName);
    }
}
