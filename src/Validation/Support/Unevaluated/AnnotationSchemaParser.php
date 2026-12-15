<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support\Unevaluated;

use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\KeywordValidator;
use Opis\JsonSchema\Parsers\KeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ContainsKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\IfThenElseKeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Schema;

use function is_object;

/** @internal Keep the workaround in the shared parser so exploration uses the same rules. */
final class AnnotationSchemaParser extends SchemaParser
{
    /** @param KeywordParser[] $parsers */
    protected function parseSchemaKeywords(
        SchemaInfo $info,
        ?KeywordValidator $keywordValidator,
        array $parsers,
        object $shared,
        bool $hasRef = false,
    ): Schema {
        if ($info->draft() !== '2020-12' || !$this->option('allowUnevaluated')) {
            return parent::parseSchemaKeywords($info, $keywordValidator, $parsers, $shared, $hasRef);
        }

        $data = $info->data();
        // An enclosing allOf/anyOf/oneOf can consume annotations from a
        // subschema that has no unevaluated keyword of its own.
        if (isset($data->contains) || is_object($data->if ?? null)) {
            foreach ($parsers as $index => $parser) {
                if (
                    ($parser instanceof ContainsKeywordParser && isset($data->contains)) ||
                    ($parser instanceof IfThenElseKeywordParser && is_object($data->if ?? null))
                ) {
                    $parsers[$index] = new AnnotationKeywordParser($parser);
                }
            }
        }

        $schema = parent::parseSchemaKeywords($info, $keywordValidator, $parsers, $shared, $hasRef);

        return isset($data->unevaluatedProperties) || isset($data->unevaluatedItems)
            ? new AnnotationSchema($schema)
            : $schema;
    }
}
