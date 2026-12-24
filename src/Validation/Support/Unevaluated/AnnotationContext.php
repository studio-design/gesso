<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support\Unevaluated;

use ArrayObject;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;
use Opis\JsonSchema\Variables;

use function count;
use function min;
use function range;

/**
 * One context per instance location that consumes annotations (2020-12
 * Core §11). Subschemas at that location share it. A property or item has
 * its own annotations even if its names or indices coincide with ours.
 *
 * @internal Compatibility with opis/json-schema 2.6, see #1021.
 */
final class AnnotationContext extends ValidationContext
{
    public function atLocation(): bool
    {
        return $this->pathIndex === 0;
    }

    /**
     * The context for the target of a `$ref`: opis makes one of its own class,
     * which loses the scope.
     *
     * @param null|array<array-key, mixed> $slots
     */
    public function create(
        Schema $sender,
        ?Variables $mapper = null,
        ?Variables $globals = null,
        ?array $slots = null,
        ?int $maxErrors = null,
        ?bool $stop_at_first_error = null,
    ): self {
        $context = parent::create($sender, $mapper, $globals, $slots, $maxErrors, $stop_at_first_error);

        return new self($context->rootData(), $this->loader, $this, $sender, $context->globals(), $context->slots(), $context->maxErrors(), $context->stopAtFirstError());
    }

    public function markCountAsEvaluatedItems(int $count): bool
    {
        // All-true prefixItems passes a count here, not a last index.
        $length = min($count, count($this->currentData()));

        return $length > 0 && $this->addEvaluatedItems(range(0, $length - 1));
    }

    /** @param null|ArrayObject<int, mixed> $array */
    public function validateSchemaWithoutEvaluated(
        Schema $schema,
        ?int $maxErrors = null,
        bool $reset_on_error_only = false,
        ?ArrayObject $array = null,
    ): ?ValidationError {
        // opis collects each branch's annotations even on failure. Only
        // publish a successful branch to the anyOf/oneOf accumulator.
        $branch = $array === null ? null : new ArrayObject();
        $error = parent::validateSchemaWithoutEvaluated($schema, $maxErrors, $reset_on_error_only, $branch);
        if ($error === null && $branch !== null) {
            foreach ($branch as $annotations) {
                $array[] = $annotations;
            }
        }

        return $error;
    }

    protected function mergeUnevaluated(object $obj): void
    {
        // opis pops the shared schema frame before popping the data path.
        if ($this->atLocation()) {
            parent::mergeUnevaluated($obj);
        }
    }
}
