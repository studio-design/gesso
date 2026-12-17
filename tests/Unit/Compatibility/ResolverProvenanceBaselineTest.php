<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Compatibility;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Tests\Helpers\StripsSchemaOrigins;

use function dirname;
use function file_get_contents;
use function json_decode;
use function json_encode;
use function str_replace;

final class ResolverProvenanceBaselineTest extends TestCase
{
    use StripsSchemaOrigins;

    #[Test]
    public function resolved_composition_matches_the_v3_provenance_fixture(): void
    {
        $legacyMarker = 'x-studio-openapi-contract-testing-implicit-schema-name';
        $gessoMarker = 'x-studio-gesso-implicit-schema-name';
        $resolved = OpenApiRefResolver::resolve([
            'components' => ['schemas' => [
                'Cat' => [
                    'type' => 'object',
                    'required' => ['meow'],
                    $legacyMarker => 'Legacy component spoof',
                    $gessoMarker => 'Gesso component spoof',
                    OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION => ['spoof.json', '/spoof'],
                ],
            ]],
            'schema' => [
                'oneOf' => [
                    ['$ref' => '#/components/schemas/Cat'],
                    [
                        'type' => 'object',
                        $legacyMarker => 'Legacy inline spoof',
                        $gessoMarker => 'Gesso inline spoof',
                        OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION => ['spoof.json', '/spoof'],
                    ],
                ],
            ],
        ]);

        $this->assertSame($gessoMarker, OpenApiRefResolver::IMPLICIT_SCHEMA_NAME_EXTENSION);
        $this->assertSame('x-studio-gesso-schema-origin', OpenApiRefResolver::SCHEMA_ORIGIN_EXTENSION);
        $this->assertSame(
            $this->fixture('v3-resolver-provenance.json'),
            json_encode(
                $resolved,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ) . "\n",
        );
    }

    #[Test]
    public function v3_provenance_differs_from_v2_only_by_the_schema_origin_marker(): void
    {
        $v3 = json_decode($this->fixture('v3-resolver-provenance.json'), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(
            json_decode($this->fixture('v2-resolver-provenance.json'), true, flags: JSON_THROW_ON_ERROR),
            self::withoutOrigins($v3),
        );
    }

    #[Test]
    public function v2_provenance_differs_from_v1_9_only_by_marker_name(): void
    {
        $normalizedV1 = str_replace(
            'x-studio-openapi-contract-testing-implicit-schema-name',
            'x-studio-gesso-implicit-schema-name',
            $this->fixture('v1.9-resolver-provenance.json'),
        );

        $this->assertSame($normalizedV1, $this->fixture('v2-resolver-provenance.json'));
    }

    private function fixture(string $filename): string
    {
        $contents = file_get_contents(
            dirname(__DIR__, 2) . '/fixtures/compatibility/' . $filename,
        );
        $this->assertIsString($contents);

        return $contents;
    }
}
