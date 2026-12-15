<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support\Unevaluated;

use Opis\JsonSchema\Info\SchemaInfo;
use Opis\JsonSchema\Keyword;
use Opis\JsonSchema\Keywords\IfThenElseKeyword;
use Opis\JsonSchema\Parsers\KeywordParser;
use Opis\JsonSchema\Parsers\Keywords\ContainsKeywordParser;
use Opis\JsonSchema\Parsers\Keywords\IfThenElseKeywordParser;
use Opis\JsonSchema\Parsers\SchemaParser;

/** @internal Retain the native parser's schema checks and keyword ordering. */
final class AnnotationKeywordParser extends KeywordParser
{
    public function __construct(private readonly ContainsKeywordParser|IfThenElseKeywordParser $inner)
    {
        parent::__construct($inner instanceof ContainsKeywordParser ? 'contains' : 'if');
    }

    public function type(): string
    {
        return $this->inner->type();
    }

    public function parse(SchemaInfo $info, SchemaParser $parser, object $shared): Keyword
    {
        $native = $this->inner->parse($info, $parser, $shared);
        $data = $info->data();
        if ($this->inner instanceof IfThenElseKeywordParser) {
            // 2.6.2 drops a standalone if. A successful predicate still
            // contributes annotations (Core §10.2.2.1), as in 2.6.3.
            return $native ?? new IfThenElseKeyword($data->if, true, true);
        }

        // Even minContains = 0 without maxContains (no assertion left
        // for opis to run) can contribute evaluated array indices.
        return new MatchingContains(
            $native,
            $data->contains,
            isset($data->minContains) ? (int) $data->minContains : null,
            isset($data->maxContains) ? (int) $data->maxContains : null,
        );
    }
}
