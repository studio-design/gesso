<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support\Unevaluated;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

/** @internal Establish an annotation scope only where an unevaluated keyword reads it. */
final readonly class AnnotationSchema implements Schema
{
    public function __construct(private Schema $schema) {}

    public function info(): SchemaInfo
    {
        return $this->schema->info();
    }

    public function validate(ValidationContext $context): ?ValidationError
    {
        if ($context instanceof AnnotationContext && $context->atLocation()) {
            return $this->schema->validate($context);
        }

        $data = $this->info()->data();
        $consumes = match ($context->currentDataType()) {
            'array' => isset($data->unevaluatedItems),
            'object' => isset($data->unevaluatedProperties),
            default => false,
        };
        if ($consumes) {
            // The parent preserves full error pointers into the original body.
            $context = new AnnotationContext(
                $context->currentData(),
                $context->loader(),
                $context,
                $this,
                $context->globals(),
                $context->slots(),
                $context->maxErrors(),
                $context->stopAtFirstError(),
            );
        }

        return $this->schema->validate($context);
    }
}
