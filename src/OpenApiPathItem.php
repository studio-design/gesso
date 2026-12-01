<?php

declare(strict_types=1);

namespace Studio\Gesso;

use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiRefResolver;

use function array_map;
use function implode;
use function in_array;
use function strtolower;

/**
 * A Path Item that request paths cannot reach: a root `webhooks` entry
 * (OpenAPI 3.1+) or one expression of a callback declared on an operation
 * under `paths`. Pass it as `target:` to validate an exchange against that
 * Path Item instead of matching the request path.
 *
 * {@see self::address()} is the identity the validators report in place of a
 * matched path template.
 */
final readonly class OpenApiPathItem
{
    /**
     * @param list<string> $segments unescaped JSON Pointer segments from the document root
     */
    private function __construct(private array $segments) {}

    /**
     * The Path Item at `webhooks[$name]`.
     */
    public static function webhook(string $name): self
    {
        return new self(['webhooks', $name]);
    }

    /**
     * The Path Item at `$expression` in callback `$callback` of the operation
     * `$parentMethod $parentPathTemplate` under `paths`.
     *
     * @param string $parentMethod method of the operation declaring the callback; a fixed field matches case-insensitively, any other names an OpenAPI 3.2 `additionalOperations` entry exactly
     * @param string $parentPathTemplate the literal `paths` key, e.g. `/subscribe`
     * @param string $callback the key under the operation's `callbacks`
     * @param string $expression the literal key of the Callback Object; it is not evaluated
     */
    public static function callback(
        string $parentMethod,
        string $parentPathTemplate,
        string $callback,
        string $expression,
    ): self {
        $field = strtolower($parentMethod);
        $operation = in_array($field, OpenApiOperationResolver::FIXED_OPERATION_FIELDS, true)
            ? [$field]
            : ['additionalOperations', $parentMethod];

        return new self(['paths', $parentPathTemplate, ...$operation, 'callbacks', $callback, $expression]);
    }

    /**
     * `#` followed by the RFC 6901 JSON Pointer to the Path Item, e.g.
     * `#/webhooks/newPet` or
     * `#/paths/~1subscribe/post/callbacks/onData/{$request.query.callbackUrl}~1data`.
     * Only `~` and `/` are escaped (`~0`, `~1`).
     */
    public function address(): string
    {
        return '#/' . implode('/', array_map(OpenApiRefResolver::escapePointerSegment(...), $this->segments));
    }

    /**
     * @internal the resolver walks these to name the part of a target the spec does not declare
     *
     * @return list<string>
     */
    public function segments(): array
    {
        return $this->segments;
    }
}
