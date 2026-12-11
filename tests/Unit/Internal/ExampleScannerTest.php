<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal;

use Opis\JsonSchema\Exceptions\InvalidKeywordException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\ExampleScanner;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiSchemaDialect;
use Studio\Gesso\Validation\Support\DiscriminatorContext;

use function array_column;

final class ExampleScannerTest extends TestCase
{
    #[Test]
    public function an_example_under_a_schema_opis_cannot_parse_is_handed_back_not_dropped(): void
    {
        // Doctor reports it when its pre-screen let the schema through (#938).
        $media = ['schema' => ['type' => 'integer', 'minimum' => 5, 'exclusiveMinimum' => true], 'example' => 6];
        $spec = [
            'openapi' => '3.1.0',
            'info' => ['title' => 't', 'version' => '1'],
            'paths' => ['/p' => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => $media]]]]]],
        ];

        $drift = ExampleScanner::scan($spec, $spec, OpenApiVersion::V3_1, OpenApiSchemaDialect::OAS_3_1, new DiscriminatorContext($spec, true), $unparsable);

        $this->assertSame([], $drift);
        $this->assertSame(['/paths/~1p/get/responses/200/content/application~1json/schema'], array_column($unparsable, 'pointer'));
        $this->assertInstanceOf(InvalidKeywordException::class, $unparsable[0]['exception']);
    }
}
