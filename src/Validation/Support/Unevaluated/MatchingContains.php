<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support\Unevaluated;

use Opis\JsonSchema\Errors\ErrorContainer;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Keyword;
use Opis\JsonSchema\Keywords\ErrorTrait;
use Opis\JsonSchema\Schema;
use Opis\JsonSchema\ValidationContext;

use function array_keys;
use function count;
use function is_object;

/** @internal Collect exactly the matching indices (2020-12 Core §10.3.1.3). */
final readonly class MatchingContains implements Keyword
{
    use ErrorTrait;

    public function __construct(
        private ?Keyword $native,
        private bool|object $predicate,
        private ?int $min,
        private ?int $max,
    ) {}

    public function validate(ValidationContext $context, Schema $schema): ?ValidationError
    {
        if (!$context instanceof AnnotationContext || !$context->atLocation()) {
            return $this->native?->validate($context, $schema);
        }

        $data = $context->currentData();
        $matches = $this->predicate === true ? array_keys($data) : [];
        $errors = new ErrorContainer($context->maxErrors());
        if (is_object($this->predicate)) {
            $predicate = $context->loader()->loadObjectSchema($this->predicate);
            foreach ($data as $index => $_) {
                $context->pushDataPath($index);

                try {
                    $error = $predicate->validate($context);
                } finally {
                    $context->popDataPath();
                }
                if ($error === null) {
                    $matches[] = $index;
                } elseif ($this->min === null && !$matches && !$errors->isFull()) {
                    $errors->add($error);
                }
            }
        }

        $count = count($matches);
        if ($count < ($this->min ?? 1)) {
            if ($this->min === null) {
                return $this->error($schema, $context, 'contains', 'At least one array item must match the schema', [], $errors);
            }

            return $this->error($schema, $context, 'minContains', 'At least {min} array items must match the schema', ['min' => $this->min, 'count' => $count]);
        }
        if ($this->max !== null && $count > $this->max) {
            return $this->error($schema, $context, 'maxContains', 'At most {max} array items may match the schema', ['max' => $this->max, 'count' => $count]);
        }

        $context->addEvaluatedItems($matches);

        return null;
    }
}
