<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Helpers;

use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Validation\Request\RequestBodyValidator;
use Studio\Gesso\Validation\Support\DiscriminatorContext;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

use function in_array;
use function rawurldecode;
use function str_replace;
use function str_starts_with;
use function strrpos;
use function substr;

/**
 * Reads an encoded form body as the server does and tells whether the body
 * validator reports the constraint a negative case names (#1122).
 */
trait ReportsFormTargets
{
    private static function reportsFormTarget(string $spec, string $path, ?string $wire, string $pointer, string $keyword): bool
    {
        $document = OpenApiSpecLoader::load($spec);
        $version = OpenApiVersion::fromSpec($document);
        $body = $wire === null || $wire === '' ? DecodedBody::absent() : DecodedBody::present($wire);
        $result = (new RequestBodyValidator(new SchemaValidatorRunner(20)))->validate(
            $spec,
            'POST',
            $path,
            $document['paths'][$path]['post'],
            $body,
            'application/x-www-form-urlencoded',
            $version,
            new DiscriminatorContext($document, true),
            OpenApiSchemaDialect::fromSpec($document, $version),
        );
        if (!$body->present) {
            // A missing body is an error without a schema violation.
            return $result->errors !== [] && [$pointer, $keyword] === ['', 'required'];
        }

        $at = in_array($keyword, ['required', 'additionalProperties'], true) ? substr($pointer, 0, (int) strrpos($pointer, '/')) : $pointer;
        // A failed composition is reported through its branches, and names are
        // percent-encoded (#1120).
        $branch = str_replace('/', '/properties/', $pointer) . "/{$keyword}/";
        foreach ($result->violations as $violation) {
            if ([$violation->keyword, rawurldecode($violation->instancePath)] === [$keyword, $at] || str_starts_with(rawurldecode((string) $violation->schemaPointer), $branch)) {
                return true;
            }
        }

        return false;
    }
}
