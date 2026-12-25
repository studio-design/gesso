<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Compatibility;

use const JSON_THROW_ON_ERROR;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use PHPUnit\Runner\Extension\Extension;
use Studio\Gesso\Attribute\BoundToOpenApiEnum;
use Studio\Gesso\Contract\ContractCheck;
use Studio\Gesso\Contract\ContractCheckFailure;
use Studio\Gesso\Contract\ContractCheckPlan;
use Studio\Gesso\Contract\ContractCheckSkip;
use Studio\Gesso\Contract\ContractCheckSummary;
use Studio\Gesso\Contract\OpenApiContractChecks;
use Studio\Gesso\Coverage\ConsoleCoverageRenderer;
use Studio\Gesso\Coverage\CoverageSidecarEnvelope;
use Studio\Gesso\Coverage\CoverageSidecarReader;
use Studio\Gesso\Coverage\CoverageSidecarWriter;
use Studio\Gesso\Coverage\CoverageThresholdEvaluator;
use Studio\Gesso\Coverage\HtmlCoverageRenderer;
use Studio\Gesso\Coverage\InvalidCoverageOutputPathException;
use Studio\Gesso\Coverage\InvalidThresholdConfigurationException;
use Studio\Gesso\Coverage\JsonCoverageRenderer;
use Studio\Gesso\Coverage\JUnitCoverageRenderer;
use Studio\Gesso\Coverage\MarkdownCoverageRenderer;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\ResponseCoverageState;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Exception\EnumBindingException;
use Studio\Gesso\Exception\EnumBindingReason;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Fuzz\ExploredCase;
use Studio\Gesso\Fuzz\ExploredOperation;
use Studio\Gesso\Fuzz\GeneratedResponseCase;
use Studio\Gesso\Fuzz\GeneratedResponseCases;
use Studio\Gesso\Fuzz\LinkChainCheck;
use Studio\Gesso\Fuzz\OpenApiEndpointExplorer;
use Studio\Gesso\Fuzz\OpenApiResponseExplorer;
use Studio\Gesso\Fuzz\OpenApiResponseSpecExploration;
use Studio\Gesso\Fuzz\OpenApiSpecExploration;
use Studio\Gesso\Fuzz\QuerySyntax;
use Studio\Gesso\Fuzz\ResponseSpecExplorationFailure;
use Studio\Gesso\Fuzz\ResponseSpecExplorationSkip;
use Studio\Gesso\Fuzz\ResponseSpecExplorationSummary;
use Studio\Gesso\Fuzz\SpecExplorationSummary;
use Studio\Gesso\IssueProperties;
use Studio\Gesso\JsonValidationResultRenderer;
use Studio\Gesso\Laravel\Commands\OpenApiRoutesCommand;
use Studio\Gesso\Laravel\ExploresOpenApiEndpoint;
use Studio\Gesso\Laravel\OpenApiHttpFake as LaravelOpenApiHttpFake;
use Studio\Gesso\Laravel\ValidatesOpenApiSchema;
use Studio\Gesso\OpenApiFakeResponse;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\Pest\Expectations;
use Studio\Gesso\PHPUnit\AssertsNoEnumDrift;
use Studio\Gesso\PHPUnit\ConsoleOutput;
use Studio\Gesso\PHPUnit\InvalidStrictRequiredConfigurationException;
use Studio\Gesso\PHPUnit\OpenApiCoverageExtension;
use Studio\Gesso\Psr7\OpenApiAssertions as Psr7OpenApiAssertions;
use Studio\Gesso\Psr7\OpenApiPsr7Validator;
use Studio\Gesso\Rector\GessoSetList;
use Studio\Gesso\Schema\EnumDriftAsserter;
use Studio\Gesso\SchemaContext;
use Studio\Gesso\SchemaOrigin;
use Studio\Gesso\SkipOpenApiResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\RemoteSpecSource;
use Studio\Gesso\Symfony\GessoBundle;
use Studio\Gesso\Symfony\OpenApiAssertions as SymfonyOpenApiAssertions;
use Studio\Gesso\Symfony\OpenApiHttpFake as SymfonyOpenApiHttpFake;
use Studio\Gesso\Symfony\ValidatesOpenApiExchanges;
use Studio\Gesso\Tests\Helpers\PublicApiInventory;
use Studio\Gesso\Tests\Unit\Compatibility\Fixture\PublicApiImplicitConstructorFixture;
use Studio\Gesso\Tests\Unit\Compatibility\Fixture\PublicApiInternalTraitConsumerFixture;
use Studio\Gesso\Tests\Unit\Compatibility\Fixture\PublicApiPrivateConstructorFixture;
use Studio\Gesso\Tests\Unit\Compatibility\Fixture\PublicApiReturnTypeFixture;
use Studio\Gesso\Tests\Unit\Compatibility\Fixture\PublicApiTraitSurfaceConsumerFixture;
use Studio\Gesso\Tests\Unit\Compatibility\Fixture\PublicApiTraitSurfaceFixture;
use Studio\Gesso\UploadedPart;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\ValidationIssue;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;

use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function dirname;
use function file_get_contents;
use function interface_exists;
use function json_decode;
use function ksort;
use function str_replace;

final class PublicApiBaselineTest extends TestCase
{
    /** PHPUnit 13.4+ only; a string, so PHPStan on PHPUnit 12 resolves no missing class. */
    private const CHILD_PROCESS_EXTENSION = 'PHPUnit\\Runner\\Extension\\ChildProcessExtension';

    #[Test]
    public function inventory_normalises_self_without_hiding_explicit_class_names(): void
    {
        $inventory = PublicApiInventory::capture(
            __DIR__ . '/Fixture',
            'Studio\\Gesso\\Tests\\Unit\\Compatibility\\Fixture\\',
        );
        $methods = $inventory[PublicApiReturnTypeFixture::class]['methods'];

        $this->assertSame('self', $methods['declaredAsSelf']['return_type']);
        $this->assertSame(
            PublicApiReturnTypeFixture::class,
            $methods['declaredAsClassName']['return_type'],
        );
    }

    #[Test]
    public function inventory_records_constructor_availability_and_visibility(): void
    {
        $inventory = PublicApiInventory::capture(
            __DIR__ . '/Fixture',
            'Studio\\Gesso\\Tests\\Unit\\Compatibility\\Fixture\\',
        );

        $implicitConstructor = $inventory[PublicApiImplicitConstructorFixture::class];
        $this->assertTrue($implicitConstructor['instantiable']);
        $this->assertSame(
            ['kind' => 'implicit', 'visibility' => 'public'],
            $implicitConstructor['constructor'],
        );

        $privateConstructor = $inventory[PublicApiPrivateConstructorFixture::class];
        $this->assertFalse($privateConstructor['instantiable']);
        $this->assertSame('declared', $privateConstructor['constructor']['kind']);
        $this->assertSame('private', $privateConstructor['constructor']['visibility']);
    }

    #[Test]
    public function inventory_omits_internal_traits_from_the_traits_list(): void
    {
        $inventory = PublicApiInventory::capture(
            __DIR__ . '/Fixture',
            'Studio\\Gesso\\Tests\\Unit\\Compatibility\\Fixture\\',
        );

        $this->assertSame(
            [PublicApiTraitSurfaceFixture::class],
            $inventory[PublicApiInternalTraitConsumerFixture::class]['traits'],
        );
    }

    #[Test]
    public function inventory_records_the_complete_trait_composition_surface(): void
    {
        $consumer = new PublicApiTraitSurfaceConsumerFixture();
        $this->assertSame('public', $consumer->publicProperty);

        $inventory = PublicApiInventory::capture(
            __DIR__ . '/Fixture',
            'Studio\\Gesso\\Tests\\Unit\\Compatibility\\Fixture\\',
        );
        $surface = $inventory[PublicApiTraitSurfaceFixture::class]['trait_composition'];

        $this->assertSame(
            ['PRIVATE_CONSTANT', 'PROTECTED_CONSTANT', 'PUBLIC_CONSTANT'],
            array_keys($surface['constants']),
        );
        $this->assertSame('private', $surface['constants']['PRIVATE_CONSTANT']['visibility']);
        $this->assertSame('protected', $surface['constants']['PROTECTED_CONSTANT']['visibility']);
        $this->assertSame('public', $surface['constants']['PUBLIC_CONSTANT']['visibility']);

        $this->assertSame(
            ['privateProperty', 'protectedProperty', 'publicProperty'],
            array_keys($surface['properties']),
        );
        $this->assertSame('private', $surface['properties']['privateProperty']['visibility']);
        $this->assertSame('protected', $surface['properties']['protectedProperty']['visibility']);
        $this->assertSame('public', $surface['properties']['publicProperty']['visibility']);

        $this->assertSame(
            ['privateMethod', 'protectedMethod', 'publicMethod'],
            array_keys($surface['methods']),
        );
        $this->assertSame('private', $surface['methods']['privateMethod']['visibility']);
        $this->assertSame('protected', $surface['methods']['protectedMethod']['visibility']);
        $this->assertSame('public', $surface['methods']['publicMethod']['visibility']);
    }

    #[Test]
    public function public_php_api_matches_the_v2_baseline(): void
    {
        $root = dirname(__DIR__, 3);
        $baselinePath = $root . '/tests/fixtures/compatibility/v2-public-api.json';
        $baselineJson = file_get_contents($baselinePath);

        $this->assertNotFalse($baselineJson, "Unable to read {$baselinePath}");

        /** @var array<string, array<string, mixed>> $expected */
        $expected = json_decode($baselineJson, true, flags: JSON_THROW_ON_ERROR);
        $actual = PublicApiInventory::capture(
            $root . '/src',
            'Studio\\Gesso\\',
        );
        // The baseline is captured on PHPUnit 13.4+; older versions have no
        // ChildProcessExtension for the extension to implement (#865).
        if (!interface_exists(self::CHILD_PROCESS_EXTENSION)) {
            $extension = OpenApiCoverageExtension::class;
            $expected[$extension]['interfaces'] = [Extension::class];
        }

        $this->assertSame(
            $expected,
            $actual,
            'The non-@internal PHP API changed. If intentional, document the migration first, '
            . 'then regenerate with `php scripts/export-public-api.php --write`.',
        );
    }

    #[Test]
    public function v2_public_api_matches_the_documented_contract_changes(): void
    {
        $root = dirname(__DIR__, 3);
        $v1Json = file_get_contents($root . '/tests/fixtures/compatibility/v1.9-public-api.json');
        $v2Json = file_get_contents($root . '/tests/fixtures/compatibility/v2-public-api.json');

        $this->assertNotFalse($v1Json);
        $this->assertNotFalse($v2Json);

        $mappedV1Json = str_replace(
            [
                'Studio\\\\OpenApiContractTesting',
                'OpenApiContractTestingServiceProvider',
            ],
            [
                'Studio\\\\Gesso',
                'GessoServiceProvider',
            ],
            $v1Json,
        );

        /** @var array<string, array<string, mixed>> $expected */
        $expected = json_decode($mappedV1Json, true, flags: JSON_THROW_ON_ERROR);
        /** @var array<string, array<string, mixed>> $actual */
        $actual = json_decode($v2Json, true, flags: JSON_THROW_ON_ERROR);
        // #560: additive JSON provenance; existing body factories stay intact.
        // See UPGRADING.md, "Unreleased: body-validation reliability".
        $expected[DecodedBody::class]['methods']['fromJsonValue'] = [
            'static' => true,
            'final' => false,
            'abstract' => false,
            'returns_reference' => false,
            'return_type' => 'self',
            'attributes' => [],
            'parameters' => [[
                'name' => 'value',
                'type' => 'mixed',
                'optional' => false,
                'variadic' => false,
                'by_reference' => false,
                'default' => ['unavailable' => true],
                'attributes' => [],
            ]],
        ];
        ksort($expected[DecodedBody::class]['methods']);
        unset(
            $expected[InvalidOpenApiSpecReason::class]['cases']['ExternalRef'],
            $expected[InvalidOpenApiSpecReason::class]['cases']['RemoteRefNotImplemented'],
        );
        $reasonCases = [];
        foreach ($expected[InvalidOpenApiSpecReason::class]['cases'] as $name => $value) {
            $reasonCases[$name] = $value;
            if ($name === 'LocalRefNotFound') {
                $reasonCases['LocalRefOutsideAllowedRoot'] = null;
            }
            if ($name === 'RemoteRefDisallowed') {
                $reasonCases['RemoteRefHostDisallowed'] = null;
            }
            if ($name === 'RemoteRefFetchFailed') {
                // #407: authenticated remote spec sources (minor additions).
                $reasonCases['RemoteSpecAuthEnvMissing'] = null;
                $reasonCases['RemoteSpecHashMismatch'] = null;
            }
        }
        $expected[InvalidOpenApiSpecReason::class]['cases'] = $reasonCases;
        $bindingReasonCases = [];
        foreach ($expected[EnumBindingReason::class]['cases'] as $name => $value) {
            $bindingReasonCases[$name] = $value;
            if ($name === 'MalformedJson') {
                // #433: YAML bound enum files (minor additions).
                $bindingReasonCases['MalformedYaml'] = null;
                $bindingReasonCases['YamlLibraryMissing'] = null;
            }
        }
        $expected[EnumBindingReason::class]['cases'] = $bindingReasonCases;
        $expected[OpenApiSpecLoader::class]['constants']['DEFAULT_MAX_REMOTE_REF_BYTES'] = 10_485_760;
        $expected[OpenApiSpecLoader::class]['methods']['configure']['parameters'][] = [
            'name' => 'allowedRemoteRefHosts',
            'type' => 'array',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => [],
            'attributes' => [],
        ];
        $expected[OpenApiSpecLoader::class]['methods']['configure']['parameters'][] = [
            'name' => 'maxRemoteRefBytes',
            'type' => 'int',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => [
                'constant' => 'self::DEFAULT_MAX_REMOTE_REF_BYTES',
                'value' => 10_485_760,
            ],
            'attributes' => [],
        ];
        // #407: named specs may resolve to HTTP(S) entry documents.
        $expected[OpenApiSpecLoader::class]['methods']['configure']['parameters'][] = [
            'name' => 'remoteSpecs',
            'type' => 'array',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => [],
            'attributes' => [],
        ];
        $expected[JsonCoverageRenderer::class]['constants']['SCHEMA_VERSION'] = 2;
        $expected[ExploredCase::class]['methods']['bodyAsArray'] = [
            'static' => false,
            'final' => false,
            'abstract' => false,
            'returns_reference' => false,
            'return_type' => '?array',
            'attributes' => [],
            'parameters' => [],
        ];
        $expected[ExploredCase::class]['methods']['bodyAsJson'] = $expected[ExploredCase::class]['methods']['bodyAsArray'];
        $expected[ExploredCase::class]['methods']['bodyAsJson']['return_type'] = 'string';
        $expected[ExploredCase::class]['methods']['uri'] = [
            'static' => false,
            'final' => false,
            'abstract' => false,
            'returns_reference' => false,
            'return_type' => 'string',
            'attributes' => [],
            'parameters' => [[
                'name' => 'prefix',
                'type' => 'string',
                'optional' => true,
                'variadic' => false,
                'by_reference' => false,
                'default' => '',
                'attributes' => [],
            ]],
        ];
        $expected[ExploredCase::class]['methods']['curlSnippet']['parameters'][] = [
            'name' => 'redactSensitiveHeaders',
            'type' => 'bool',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => true,
            'attributes' => [],
        ];
        // #401: cookies are a transport of their own — a Cookie request header
        // never reaches a test client's cookie bag, so `ignored_auth` cookie
        // credentials need a first-class field a dispatcher can forward.
        $expected[ExploredCase::class]['properties']['cookies'] = [
            'type' => 'array',
            'static' => false,
            'readonly' => true,
            'default' => [
                'unavailable' => true,
            ],
        ];
        $expected[ExploredCase::class]['methods']['__construct']['parameters'][] = [
            'name' => 'cookies',
            'type' => 'array',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => [],
            'attributes' => [],
        ];
        $expected[ExploredCase::class]['methods']['withCookies'] = [
            'static' => false,
            'final' => false,
            'abstract' => false,
            'returns_reference' => false,
            'return_type' => 'self',
            'attributes' => [],
            'parameters' => [[
                'name' => 'cookies',
                'type' => 'array',
                'optional' => false,
                'variadic' => false,
                'by_reference' => false,
                'default' => [
                    'unavailable' => true,
                ],
                'attributes' => [],
            ]],
        ];
        // #498: a form-encoded body needs its media type and a wire
        // serializer, so dispatchers stop hardcoding application/json.
        $expected[ExploredCase::class]['properties']['contentType'] = [
            'type' => 'string',
            'static' => false,
            'readonly' => true,
            'default' => [
                'unavailable' => true,
            ],
        ];
        $expected[ExploredCase::class]['methods']['__construct']['parameters'][] = [
            'name' => 'contentType',
            'type' => 'string',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => 'application/json',
            'attributes' => [],
        ];
        $expected[ExploredCase::class]['methods']['bodyAsString'] = $expected[ExploredCase::class]['methods']['bodyAsJson'];
        $expected[ExploredCase::class]['methods']['bodyAsFormFields'] = $expected[ExploredCase::class]['methods']['bodyAsJson'];
        $expected[ExploredCase::class]['methods']['bodyAsFormFields']['return_type'] = 'array';
        ksort($expected[ExploredCase::class]['properties']);
        ksort($expected[ExploredCase::class]['methods']);

        $responseValidatorConstructor = $expected[OpenApiResponseValidator::class]['methods']['__construct'];
        $maxErrors = $responseValidatorConstructor['parameters'][0];
        $skipResponseCodes = $responseValidatorConstructor['parameters'][1];
        // #502 (additive half): the optional validator constructor arguments
        // widened to nullable — `null` (the new default) reads the
        // process-wide value configured by the extension's like-named
        // parameters, which falls back to the previous literal default, so
        // omitting the argument behaves exactly as before. Behaviour-
        // preserving widening: every previously valid call stays valid.
        $widenToProcessDefault = static function (array $parameter): array {
            $parameter['type'] = '?' . $parameter['type'];
            $parameter['default'] = null;

            return $parameter;
        };
        $maxErrors = $widenToProcessDefault($maxErrors);
        $skipResponseCodes = $widenToProcessDefault($skipResponseCodes);
        $expected[OpenApiRequestValidator::class]['methods']['__construct']['parameters'] = array_map(
            $widenToProcessDefault,
            $expected[OpenApiRequestValidator::class]['methods']['__construct']['parameters'],
        );
        $expected[OpenApiResponseValidator::class]['methods']['__construct']['parameters'] = [
            // #882: optional; `null` reads StrictRequiredTracker::current().
            [
                'name' => 'strictRequiredTracker',
                'type' => '?' . StrictRequiredTracker::class,
                'optional' => true,
                'variadic' => false,
                'by_reference' => false,
                'default' => null,
                'attributes' => [],
            ],
            $maxErrors,
            $skipResponseCodes,
        ];

        $expected[OpenApiValidationResult::class]['methods']['failure']['parameters'][] = [
            'name' => 'issues',
            'type' => 'array',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => [],
            'attributes' => [],
        ];
        $expected[OpenApiValidationResult::class]['methods']['issues'] = [
            'static' => false,
            'final' => false,
            'abstract' => false,
            'returns_reference' => false,
            'return_type' => 'array',
            'attributes' => [],
            'parameters' => [],
        ];
        ksort($expected[OpenApiValidationResult::class]['methods']);

        // #436: the raw query string lets non-exploded query styles split
        // before percent-decoding (minor addition).
        $expected[OpenApiRequestValidator::class]['methods']['validate']['parameters'][] = [
            'name' => 'rawQueryString',
            'type' => '?string',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => null,
            'attributes' => [],
        ];

        // New public class in v2.x (#282 stage 1): structured issue DTO.
        $issueStringProperty = static fn(): array => [
            'type' => 'string',
            'static' => false,
            'readonly' => true,
            'default' => ['unavailable' => true],
        ];
        $issueNullableProperty = static fn(): array => [
            'type' => '?string',
            'static' => false,
            'readonly' => true,
            'default' => ['unavailable' => true],
        ];
        $issueRequiredParam = static fn(string $name): array => [
            'name' => $name,
            'type' => 'string',
            'optional' => false,
            'variadic' => false,
            'by_reference' => false,
            'default' => ['unavailable' => true],
            'attributes' => [],
        ];
        $issueOptionalParam = static fn(string $name): array => [
            'name' => $name,
            'type' => '?string',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => null,
            'attributes' => [],
        ];
        $expected[ValidationIssue::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => true,
            'instantiable' => true,
            'constructor' => ['kind' => 'declared', 'visibility' => 'public'],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => [],
            'properties' => [
                // v3 A3: schema-side pointer and value excerpts (minor addition).
                'actual' => $issueNullableProperty(),
                'category' => $issueStringProperty(),
                'contentType' => $issueNullableProperty(),
                'expected' => $issueNullableProperty(),
                'instancePath' => $issueNullableProperty(),
                'keyword' => $issueNullableProperty(),
                'message' => $issueStringProperty(),
                'method' => $issueNullableProperty(),
                // #402: names the parameter / response header / security
                // scheme a non-body issue is about (minor addition).
                'parameter' => $issueNullableProperty(),
                'path' => $issueNullableProperty(),
                'schemaPointer' => $issueNullableProperty(),
                'statusCode' => $issueNullableProperty(),
            ],
            'methods' => [
                '__construct' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => null,
                    'attributes' => [],
                    'parameters' => [
                        $issueRequiredParam('category'),
                        $issueRequiredParam('message'),
                        $issueOptionalParam('instancePath'),
                        $issueOptionalParam('keyword'),
                        $issueOptionalParam('method'),
                        $issueOptionalParam('path'),
                        $issueOptionalParam('statusCode'),
                        $issueOptionalParam('contentType'),
                        $issueOptionalParam('parameter'),
                        $issueOptionalParam('schemaPointer'),
                        $issueOptionalParam('actual'),
                        $issueOptionalParam('expected'),
                    ],
                ],
                // v3 A1: the stable GSO failure code (minor addition).
                'code' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => '?string',
                    'attributes' => [],
                    'parameters' => [],
                ],
            ],
        ];
        // New public class in v2.x (#282 stage 2): versioned JSON output for
        // validation results.
        $expected[JsonValidationResultRenderer::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => false,
            'instantiable' => true,
            'constructor' => ['kind' => 'implicit', 'visibility' => 'public'],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => ['SCHEMA_VERSION' => 1],
            'properties' => [],
            'methods' => [
                'render' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'string',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'result',
                            'type' => 'Studio\Gesso\OpenApiValidationResult',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => ['unavailable' => true],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'reproduceCommand',
                            'type' => '?string',
                            'optional' => true,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => null,
                            'attributes' => [],
                        ],
                    ],
                ],
            ],
        ];
        // New public symbols in v2.x (#282 stage 3): process-wide validation
        // failure output format selection.
        $expected[ValidationOutput::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => false,
            'instantiable' => false,
            'constructor' => ['kind' => 'declared', 'visibility' => 'private'],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => [],
            'properties' => [],
            'methods' => [
                'format' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'Studio\Gesso\ValidationOutputFormat',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'reset' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'void',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'use' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'void',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'format',
                            'type' => 'Studio\Gesso\ValidationOutputFormat',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => ['unavailable' => true],
                            'attributes' => [],
                        ],
                    ],
                ],
            ],
        ];
        $expected[ValidationOutputFormat::class] = [
            'kind' => 'enum',
            'final' => true,
            'abstract' => false,
            'readonly' => false,
            'instantiable' => false,
            'constructor' => null,
            'parent' => null,
            'interfaces' => ['BackedEnum', 'UnitEnum'],
            'traits' => [],
            'attributes' => [],
            'backing_type' => 'string',
            'cases' => ['Text' => 'text', 'Json' => 'json', 'Agent' => 'agent', 'Auto' => 'auto'],
            'constants' => [],
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => ['unavailable' => true],
                ],
                'value' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => ['unavailable' => true],
                ],
            ],
            'methods' => [
                'cases' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'array',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'from' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'static',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'value',
                            'type' => 'string|int',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => ['unavailable' => true],
                            'attributes' => [],
                        ],
                    ],
                ],
                'tryFrom' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => '?static',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'value',
                            'type' => 'string|int',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => ['unavailable' => true],
                            'attributes' => [],
                        ],
                    ],
                ],
            ],
        ];
        // #420: @internal traits are an implementation detail and are no
        // longer recorded in a consuming class's trait list. The v1.9 baseline
        // still names them, so drop them from the expectation.
        $expected[ExploresOpenApiEndpoint::class]['traits'] = [];
        $expected[ValidatesOpenApiSchema::class]['traits'] = [];
        // #662: additive raw-JSON request helper on the Laravel trait.
        $expected[ValidatesOpenApiSchema::class]['methods']['jsonRaw'] = $actual[ValidatesOpenApiSchema::class]['methods']['jsonRaw'];
        // v3.0: additive negative-test expectations on the Laravel trait.
        foreach (['expectInvalidRequest', 'expectInvalidResponse'] as $method) {
            $expected[ValidatesOpenApiSchema::class]['methods'][$method] = $actual[ValidatesOpenApiSchema::class]['methods'][$method];
        }
        ksort($expected[ValidatesOpenApiSchema::class]['methods']);

        // #444: response payload exploration adds three public types and one
        // Laravel convenience method. Their exact signatures remain pinned by
        // public_php_api_matches_the_v2_baseline(); this inventory declares
        // the precise new symbols that are intentional relative to v1.9.
        foreach ([
            GeneratedResponseCase::class,
            GeneratedResponseCases::class,
            OpenApiResponseExplorer::class,
            OpenApiResponseSpecExploration::class,
            ResponseSpecExplorationFailure::class,
            ResponseSpecExplorationSkip::class,
            ResponseSpecExplorationSummary::class,
        ] as $responseExplorerType) {
            $expected[$responseExplorerType] = $actual[$responseExplorerType];
        }
        $explorerMethods = [];
        foreach ($expected[ExploresOpenApiEndpoint::class]['methods'] as $name => $method) {
            if ($name === 'exploreSpec') {
                $explorerMethods['exploreResponseSchema'] =
                    $actual[ExploresOpenApiEndpoint::class]['methods']['exploreResponseSchema'];
                $explorerMethods['exploreResponseSpec'] =
                    $actual[ExploresOpenApiEndpoint::class]['methods']['exploreResponseSpec'];
            }
            $explorerMethods[$name] = $method;
        }
        $expected[ExploresOpenApiEndpoint::class]['methods'] = $explorerMethods;

        // New public symbols in v2.x (named contract checks): the
        // ContractCheck enum, its ContractCheckFailure/ContractCheckSkip
        // result DTOs, ContractCheckSummary, and the
        // OpenApiContractChecks/ContractCheckPlan fluent entry point.
        $expected[ContractCheck::class] = [
            'kind' => 'enum',
            'final' => true,
            'abstract' => false,
            'readonly' => false,
            'instantiable' => false,
            'constructor' => null,
            'parent' => null,
            'interfaces' => [
                'BackedEnum',
                'UnitEnum',
            ],
            'traits' => [],
            'attributes' => [],
            'backing_type' => 'string',
            'cases' => [
                'IgnoredAuth' => 'ignored_auth',
                'MissingRequiredHeader' => 'missing_required_header',
                'UnsupportedMethod' => 'unsupported_method',
                'NegativeDataRejection' => 'negative_data_rejection',
                'PositiveDataAcceptance' => 'positive_data_acceptance',
            ],
            'constants' => [],
            'properties' => [
                'name' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'value' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
            ],
            'methods' => [
                'cases' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'array',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'defaultExpectedStatusClasses' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'array',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'defaultExpectedStatuses' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'array',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'from' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'static',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'value',
                            'type' => 'string|int',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'tryFrom' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => '?static',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'value',
                            'type' => 'string|int',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
            ],
        ];

        $expected[ContractCheckFailure::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => true,
            'instantiable' => true,
            'constructor' => [
                'kind' => 'declared',
                'visibility' => 'public',
            ],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => [],
            'properties' => [
                'actualStatus' => [
                    'type' => 'int',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'case' => [
                    'type' => 'Studio\\Gesso\\Fuzz\\ExploredCase',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'check' => [
                    'type' => 'Studio\\Gesso\\Contract\\ContractCheck',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'expectedStatusClasses' => [
                    'type' => 'array',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'expectedStatuses' => [
                    'type' => 'array',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'method' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'mutation' => [
                    'type' => '?string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'operationId' => [
                    'type' => '?string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'path' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'reason' => [
                    'type' => '?string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
            ],
            'methods' => [
                '__construct' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => null,
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'check',
                            'type' => 'Studio\\Gesso\\Contract\\ContractCheck',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'method',
                            'type' => 'string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'path',
                            'type' => 'string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'operationId',
                            'type' => '?string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'expectedStatuses',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'actualStatus',
                            'type' => 'int',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'case',
                            'type' => 'Studio\\Gesso\\Fuzz\\ExploredCase',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'expectedStatusClasses',
                            'type' => 'array',
                            'optional' => true,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'mutation',
                            'type' => '?string',
                            'optional' => true,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => null,
                            'attributes' => [],
                        ],
                        [
                            'name' => 'reason',
                            'type' => '?string',
                            'optional' => true,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => null,
                            'attributes' => [],
                        ],
                    ],
                ],
                'describe' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'string',
                    'attributes' => [],
                    'parameters' => [],
                ],
            ],
        ];

        $expected[ContractCheckPlan::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => false,
            'instantiable' => true,
            'constructor' => [
                'kind' => 'declared',
                'visibility' => 'public',
            ],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => [],
            'properties' => [],
            'methods' => [
                '__construct' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => null,
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'specName',
                            'type' => 'string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'seed',
                            'type' => 'int',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'authenticateUsing' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'callback',
                            'type' => 'callable',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'checks' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'checks',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'dispatchIsolatedUsing' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'callback',
                            'type' => 'callable',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'dispatchUsing' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'callback',
                            'type' => 'callable',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'excludeMethods' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'methods',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'excludeOperations' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'operationIds',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'excludePaths' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'paths',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'excludeTags' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'tags',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'expectedStatusClasses' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'check',
                            'type' => 'Studio\\Gesso\\Contract\\ContractCheck',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'statusClasses',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'expectedStatuses' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'check',
                            'type' => 'Studio\\Gesso\\Contract\\ContractCheck',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'statuses',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'includeDeprecated' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'include',
                            'type' => 'bool',
                            'optional' => true,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => true,
                            'attributes' => [],
                        ],
                    ],
                ],
                'includeMethods' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'methods',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'includeOperations' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'operationIds',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'includePaths' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'paths',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'includeTags' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'tags',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'report' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'Studio\\Gesso\\Contract\\ContractCheckSummary',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'setUpUsing' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'callback',
                            'type' => 'callable',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'tearDownUsing' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'self',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'callback',
                            'type' => 'callable',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
            ],
        ];

        $expected[ContractCheckSkip::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => true,
            'instantiable' => true,
            'constructor' => [
                'kind' => 'declared',
                'visibility' => 'public',
            ],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => [],
            'properties' => [
                'check' => [
                    'type' => 'Studio\\Gesso\\Contract\\ContractCheck',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'method' => [
                    'type' => '?string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'path' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'reason' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
            ],
            'methods' => [
                '__construct' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => null,
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'check',
                            'type' => 'Studio\\Gesso\\Contract\\ContractCheck',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'path',
                            'type' => 'string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'method',
                            'type' => '?string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'reason',
                            'type' => 'string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
            ],
        ];

        $expected[ContractCheckSummary::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => true,
            'instantiable' => true,
            'constructor' => [
                'kind' => 'declared',
                'visibility' => 'public',
            ],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => [],
            'properties' => [
                'dispatchedProbes' => [
                    'type' => 'int',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'failures' => [
                    'type' => 'array',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'probedPaths' => [
                    'type' => 'int',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
                'skips' => [
                    'type' => 'array',
                    'static' => false,
                    'readonly' => true,
                    'default' => [
                        'unavailable' => true,
                    ],
                ],
            ],
            'methods' => [
                '__construct' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => null,
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'probedPaths',
                            'type' => 'int',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'dispatchedProbes',
                            'type' => 'int',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'failures',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'skips',
                            'type' => 'array',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                    ],
                ],
                'describeFailures' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'string',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'hasFailures' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'bool',
                    'attributes' => [],
                    'parameters' => [],
                ],
                'hasSkips' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'bool',
                    'attributes' => [],
                    'parameters' => [],
                ],
            ],
        ];

        $expected[OpenApiContractChecks::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => false,
            'instantiable' => true,
            'constructor' => [
                'kind' => 'implicit',
                'visibility' => 'public',
            ],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => [],
            'properties' => [],
            'methods' => [
                'run' => [
                    'static' => true,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => 'Studio\\Gesso\\Contract\\ContractCheckPlan',
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'specName',
                            'type' => 'string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => [
                                'unavailable' => true,
                            ],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'seed',
                            'type' => 'int',
                            'optional' => true,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => 1,
                            'attributes' => [],
                        ],
                    ],
                ],
            ],
        ];
        // New public class in v2.x (#407): remote entry-document source.
        $remoteSpecNullableProperty = static fn(): array => [
            'type' => '?string',
            'static' => false,
            'readonly' => true,
            'default' => ['unavailable' => true],
        ];
        $expected[RemoteSpecSource::class] = [
            'kind' => 'class',
            'final' => true,
            'abstract' => false,
            'readonly' => true,
            'instantiable' => true,
            'constructor' => ['kind' => 'declared', 'visibility' => 'public'],
            'parent' => null,
            'interfaces' => [],
            'traits' => [],
            'attributes' => [],
            'backing_type' => null,
            'cases' => [],
            'constants' => [],
            'properties' => [
                'authorizationEnv' => $remoteSpecNullableProperty(),
                'expectedSha256' => $remoteSpecNullableProperty(),
                'url' => [
                    'type' => 'string',
                    'static' => false,
                    'readonly' => true,
                    'default' => ['unavailable' => true],
                ],
            ],
            'methods' => [
                '__construct' => [
                    'static' => false,
                    'final' => false,
                    'abstract' => false,
                    'returns_reference' => false,
                    'return_type' => null,
                    'attributes' => [],
                    'parameters' => [
                        [
                            'name' => 'url',
                            'type' => 'string',
                            'optional' => false,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => ['unavailable' => true],
                            'attributes' => [],
                        ],
                        [
                            'name' => 'authorizationEnv',
                            'type' => '?string',
                            'optional' => true,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => null,
                            'attributes' => [],
                        ],
                        [
                            'name' => 'expectedSha256',
                            'type' => '?string',
                            'optional' => true,
                            'variadic' => false,
                            'by_reference' => false,
                            'default' => null,
                            'attributes' => [],
                        ],
                    ],
                ],
            ],
        ];
        // #405: form request bodies validate against their media-type schema.
        // UploadedPart is the new public envelope for a multipart file part;
        // its exact signature stays pinned by
        // public_php_api_matches_the_v2_baseline().
        $expected[UploadedPart::class] = $actual[UploadedPart::class];
        // #400: opt-in explicit-Links chains during whole-spec exploration —
        // one additive plan method, one optional trailing summary parameter
        // and the chain-check enum.
        $expected[OpenApiSpecExploration::class]['methods']['followLinksUsing'] = $actual[OpenApiSpecExploration::class]['methods']['followLinksUsing'];
        ksort($expected[OpenApiSpecExploration::class]['methods']);
        $expected[SpecExplorationSummary::class]['constructor'] = $actual[SpecExplorationSummary::class]['constructor'];
        $expected[SpecExplorationSummary::class]['methods']['__construct'] = $actual[SpecExplorationSummary::class]['methods']['__construct'];
        $expected[SpecExplorationSummary::class]['properties']['followedLinks'] = $actual[SpecExplorationSummary::class]['properties']['followedLinks'];
        ksort($expected[SpecExplorationSummary::class]['properties']);
        $expected[LinkChainCheck::class] = $actual[LinkChainCheck::class];

        // #508: enums bind to components.schemas by name. Additive except the
        // attribute's specPath, which widens to ?string (default null) so
        // component: can be passed alone.
        $optional = static fn(string $name, string $type, mixed $default): array => [
            'name' => $name,
            'type' => $type,
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => $default,
            'attributes' => [],
        ];
        $expected[EnumBindingReason::class]['cases']['ComponentNotFound'] = null;
        $expected[EnumBindingReason::class]['cases']['ComponentConflict'] = null;
        $expected[EnumBindingReason::class]['cases']['AttributeInvalid'] = null;
        $expected[BoundToOpenApiEnum::class]['properties']['specPath']['type'] = '?string';
        $expected[BoundToOpenApiEnum::class]['properties']['component'] = $expected[BoundToOpenApiEnum::class]['properties']['specPath'];
        ksort($expected[BoundToOpenApiEnum::class]['properties']);
        $expected[BoundToOpenApiEnum::class]['methods']['__construct']['parameters'] = [
            $optional('specPath', '?string', null),
            $optional('component', '?string', null),
        ];
        $expected[AssertsNoEnumDrift::class]['methods']['assertNoEnumDrift']['parameters'][] = $optional('specNames', 'array', []);
        $expected[EnumDriftAsserter::class]['methods']['assertNoDrift']['parameters'][] = $optional('specNames', 'array', []);
        $expected[EnumDriftAsserter::class]['methods']['detectAll']['parameters'][] = $optional('specNames', 'array', []);
        $expected[EnumDriftAsserter::class]['methods']['detectAll']['parameters'][] = $optional('skipUnbound', 'bool', false);

        // #403: consumer-side HTTP client fakes (additive). Their exact
        // signatures stay pinned by public_php_api_matches_the_v2_baseline().
        foreach ([OpenApiFakeResponse::class, LaravelOpenApiHttpFake::class, SymfonyOpenApiHttpFake::class] as $fakeType) {
            $expected[$fakeType] = $actual[$fakeType];
        }

        // v3.0: the static hasAnyCoverage() forwarder, deprecated in 2.7.0,
        // is removed; hasAnyCoverageOn() on the instance replaces it.
        unset($expected[OpenApiCoverageTracker::class]['methods']['hasAnyCoverage'], $expected[BoundToOpenApiEnum::class]['properties']['specPath'],
            $expected[OpenApiCoverageTracker::class]['methods']['recordRequest'],
            $expected[OpenApiCoverageTracker::class]['methods']['recordResponse'],
            $expected[OpenApiCoverageTracker::class]['methods']['getCovered'],
            $expected[OpenApiCoverageTracker::class]['methods']['computeCoverage'],
        );

        // #893: so are the static record and query methods deprecated in
        // 2.12.0; their ...On() instance methods replace them.

        // #1029: the documented replacement uses the public current() accessor.
        $expected[OpenApiCoverageTracker::class]['methods']['current'] = $actual[OpenApiCoverageTracker::class]['methods']['current'];
        ksort($expected[OpenApiCoverageTracker::class]['methods']);

        // v3.0: enums bind by component name only (#508). The file-path
        // binding, the enum root and forBinding() (deprecated in 2.7.0/2.8.0)
        // are removed, with the reason cases only file-path bindings raised
        // (deprecated in 2.9.0, #664).

        $expected[BoundToOpenApiEnum::class]['properties']['component']['type'] = 'string';
        $expected[BoundToOpenApiEnum::class]['methods']['__construct']['parameters'] = [[
            'name' => 'component',
            'type' => 'string',
            'optional' => false,
            'variadic' => false,
            'by_reference' => false,
            'default' => ['unavailable' => true],
            'attributes' => [],
        ]];
        foreach (['BasePathNotConfigured', 'EnumBasePathNotFound', 'EnumSpecBasePathOrphaned', 'SpecFileNotFound', 'MalformedJson', 'MalformedYaml', 'YamlLibraryMissing', 'NonMappingRoot', 'EnumKeyMissing'] as $case) {
            unset($expected[EnumBindingReason::class]['cases'][$case]);
        }
        unset($expected[EnumBindingException::class]['methods']['forBinding'], $expected[OpenApiSpecLoader::class]['methods']['getEnumBasePath']);

        $expected[OpenApiSpecLoader::class]['methods']['configure']['parameters'] = array_values(array_filter(
            $expected[OpenApiSpecLoader::class]['methods']['configure']['parameters'],
            static fn(array $parameter): bool => $parameter['name'] !== 'enumBasePath',
        ));

        // v3.0: the assertion methods of the Laravel, Symfony, and PSR-7
        // traits are renamed (UPGRADING.md, "Assertion methods").
        foreach ([
            ValidatesOpenApiSchema::class => [[], ['assertOpenApiResponse']],
            SymfonyOpenApiAssertions::class => [
                ['assertResponseMatchesOpenApiSchema', 'assertRequestMatchesOpenApiSchema', 'assertClientMatchesOpenApiSchema'],
                ['assertOpenApiResponse', 'assertOpenApiRequest', 'assertOpenApiExchange'],
            ],
            Psr7OpenApiAssertions::class => [
                ['assertPsr7RequestMatchesOpenApiSchema', 'assertPsr7ResponseMatchesOpenApiSchema', 'assertPsr7ResponseForOperationMatchesOpenApiSchema', 'assertPsr7ExchangeMatchesOpenApiSchema'],
                ['assertOpenApiResponse', 'assertOpenApiRequest', 'assertOpenApiExchange'],
            ],
        ] as $trait => [$removed, $added]) {
            foreach ($removed as $method) {
                unset($expected[$trait]['methods'][$method]);
            }
            foreach ($added as $method) {
                $expected[$trait]['methods'][$method] = $actual[$trait]['methods'][$method];
            }
            ksort($expected[$trait]['methods']);
        }

        // v3.0: Rector sets for migrations (additive). The constants name set
        // files, recorded relative to src/.
        $expected[GessoSetList::class] = $actual[GessoSetList::class];
        $this->assertSame(
            ['KIRSCHBAUM_TO_GESSO' => 'src/Rector/config/kirschbaum-to-gesso.php', 'LEAGUE_TO_GESSO' => 'src/Rector/config/league-to-gesso.php', 'OSTEEL_TO_GESSO' => 'src/Rector/config/osteel-to-gesso.php', 'SPECTATOR_TO_GESSO' => 'src/Rector/config/spectator-to-gesso.php', 'V3' => 'src/Rector/config/gesso-v3.php'],
            $actual[GessoSetList::class]['constants'],
        );

        // #693: whether max_errors cut violations (additive: one accessor
        // and one optional trailing failure() parameter).
        $expected[OpenApiValidationResult::class]['methods']['isTruncated'] = $actual[OpenApiValidationResult::class]['methods']['isTruncated'];
        $expected[OpenApiValidationResult::class]['methods']['failure']['parameters'][] = $optional('truncated', 'bool', false);
        ksort($expected[OpenApiValidationResult::class]['methods']);

        // #775: webhooks and callbacks validate against an OpenApiPathItem
        // target (additive: one public class, one Laravel method, and an
        // optional trailing `target` parameter on the validators; the PSR-7,
        // Symfony, and fake signatures are taken from $actual above).
        $expected[OpenApiPathItem::class] = $actual[OpenApiPathItem::class];
        $target = $optional('target', '?' . OpenApiPathItem::class, null);
        $expected[OpenApiRequestValidator::class]['methods']['validate']['parameters'][] = $target;
        $expected[OpenApiResponseValidator::class]['methods']['validate']['parameters'][] = $target;
        foreach (['validateRequest', 'validateResponse', 'validateResponseForOperation', 'validateExchange'] as $method) {
            $expected[OpenApiPsr7Validator::class]['methods'][$method]['parameters'][] = $target;
        }
        $expected[ValidatesOpenApiSchema::class]['methods']['withOpenApiTarget'] = $actual[ValidatesOpenApiSchema::class]['methods']['withOpenApiTarget'];
        ksort($expected[ValidatesOpenApiSchema::class]['methods']);

        // #883: the PSR-7 validator's maxErrors widens as the core
        // validators' did in #502 — `null` reads `validation.max_errors`,
        // which falls back to the previous 20.
        $psr7MaxErrors = $expected[OpenApiPsr7Validator::class]['methods']['__construct']['parameters'][1];
        $this->assertSame('maxErrors', $psr7MaxErrors['name']);
        $expected[OpenApiPsr7Validator::class]['methods']['__construct']['parameters'][1] = $widenToProcessDefault($psr7MaxErrors);

        // #1137: its skip lists widen the same way — `null` reads the
        // configured list, which falls back to the previous default.
        foreach ([2 => 'skipResponseCodes', 3 => 'skipRequestValidationResponseCodes'] as $index => $name) {
            $parameter = $expected[OpenApiPsr7Validator::class]['methods']['__construct']['parameters'][$index];
            $this->assertSame($name, $parameter['name']);
            $expected[OpenApiPsr7Validator::class]['methods']['__construct']['parameters'][$index] = $widenToProcessDefault($parameter);
        }

        // #809: explored cases are written in their declared style and in a
        // chosen QuerySyntax — OpenApi by default in the core, Php in the
        // Laravel trait. Every addition is an optional trailing argument or
        // a new method; see UPGRADING.md.
        $expected[QuerySyntax::class] = $actual[QuerySyntax::class];
        $syntax = static fn(string $default): array => [
            'name' => 'querySyntax',
            'type' => QuerySyntax::class,
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => [
                'constant' => QuerySyntax::class . '::' . $default,
                'value' => ['enum' => QuerySyntax::class . '::' . $default, 'value' => $default === 'Php' ? 'php' : 'openapi'],
            ],
            'attributes' => [],
        ];
        $expected[ExploredCase::class]['methods']['__construct']['parameters'][] = [
            'name' => 'parameters',
            'type' => 'array',
            'optional' => true,
            'variadic' => false,
            'by_reference' => false,
            'default' => [],
            'attributes' => [],
        ];
        $expected[ExploredCase::class]['methods']['__construct']['parameters'][] = $syntax('OpenApi');
        $expected[ExploredCase::class]['methods']['wireHeaders'] = $actual[ExploredCase::class]['methods']['wireHeaders'];
        // #1017: which parameter a negative case targets.
        $expected[ExploredCase::class]['properties']['targetParameter'] = $expected[ExploredCase::class]['properties']['targetPointer'];
        ksort($expected[ExploredCase::class]['properties']);
        $expected[ExploredCase::class]['methods']['__construct']['parameters'][] = $optional('targetParameter', '?string', null);
        // #929: generated cookies, as the header a PSR-7 client sends.
        $expected[ExploredCase::class]['methods']['cookieHeader'] = [
            'static' => false,
            'final' => false,
            'abstract' => false,
            'returns_reference' => false,
            'return_type' => '?string',
            'attributes' => [],
            'parameters' => [],
        ];
        ksort($expected[ExploredCase::class]['methods']);
        foreach (['explore', 'exploreInvalid'] as $method) {
            $expected[OpenApiEndpointExplorer::class]['methods'][$method]['parameters'][] = $syntax('OpenApi');
        }
        foreach (['replaySnippet', 'replayInvalidSnippet'] as $method) {
            $expected[ExploredOperation::class]['methods'][$method]['parameters'][] = $syntax('OpenApi');
        }
        foreach ([OpenApiSpecExploration::class, ContractCheckPlan::class] as $plan) {
            $expected[$plan]['methods']['querySyntax'] = $actual[$plan]['methods']['querySyntax'];
            ksort($expected[$plan]['methods']);
        }
        // #780: opt-in writing of failing explored cases as regression tests.
        $expected[OpenApiSpecExploration::class]['methods']['writeRegressionTestsTo'] = $actual[OpenApiSpecExploration::class]['methods']['writeRegressionTestsTo'];
        ksort($expected[OpenApiSpecExploration::class]['methods']);
        foreach (['exploreEndpoint', 'exploreInvalidEndpoint', 'exploreSpec'] as $method) {
            $expected[ExploresOpenApiEndpoint::class]['methods'][$method]['parameters'][] = $syntax('Php');
        }

        // #778: the additive object_level_authorization check and its two hooks.
        $expected[ContractCheck::class]['cases']['ObjectLevelAuthorization'] = 'object_level_authorization';
        foreach (['authenticateSecondIdentityUsing', 'ownedObjectUsing'] as $method) {
            $expected[ContractCheckPlan::class]['methods'][$method] = $expected[ContractCheckPlan::class]['methods']['authenticateUsing'];
        }
        ksort($expected[ContractCheckPlan::class]['methods']);

        // v3.0: the validators take the body as a DecodedBody only
        // (UPGRADING.md, "Validator body argument").
        $this->assertSame('requestBody', $expected[OpenApiRequestValidator::class]['methods']['validate']['parameters'][5]['name']);
        $expected[OpenApiRequestValidator::class]['methods']['validate']['parameters'][5]['type'] = DecodedBody::class;
        $this->assertSame('responseBody', $expected[OpenApiResponseValidator::class]['methods']['validate']['parameters'][4]['name']);
        $expected[OpenApiResponseValidator::class]['methods']['validate']['parameters'][4]['type'] = DecodedBody::class;

        // #781: the Symfony bundle that registers gesso:routes (additive).
        $expected[GessoBundle::class] = $actual[GessoBundle::class];
        // #782: the trait that validates every kernel exchange (additive).
        $expected[ValidatesOpenApiExchanges::class] = $actual[ValidatesOpenApiExchanges::class];
        unset($expected[ValidatesOpenApiExchanges::class]['trait_composition']);

        // #790: the spec name and method the validator checked, and where a
        // failing schema node was declared (additive: two accessors, two
        // optional trailing arguments on each factory, one value class, and
        // an optional trailing ValidationIssue argument).
        foreach (['specName', 'matchedMethod'] as $method) {
            $expected[OpenApiValidationResult::class]['methods'][$method] = $actual[OpenApiValidationResult::class]['methods'][$method];
            foreach (['success', 'failure', 'skipped'] as $factory) {
                $expected[OpenApiValidationResult::class]['methods'][$factory]['parameters'][] = $optional($method, '?string', null);
            }
        }
        ksort($expected[OpenApiValidationResult::class]['methods']);
        $expected[SchemaOrigin::class] = $actual[SchemaOrigin::class];
        $expected[ValidationIssue::class]['properties']['schemaOrigin'] = [
            'type' => '?' . SchemaOrigin::class,
            'static' => false,
            'readonly' => true,
            'default' => ['unavailable' => true],
        ];
        $expected[ValidationIssue::class]['methods']['__construct']['parameters'][] = $optional('schemaOrigin', '?' . SchemaOrigin::class, null);
        // #1018: the missing or unexpected members of a schema issue (additive).
        $expected[IssueProperties::class] = $actual[IssueProperties::class];
        $expected[ValidationIssue::class]['properties']['properties'] = [
            'type' => '?' . IssueProperties::class,
            'static' => false,
            'readonly' => true,
            'default' => ['unavailable' => true],
        ];
        ksort($expected[ValidationIssue::class]['properties']);
        $expected[ValidationIssue::class]['methods']['__construct']['parameters'][] = $optional('properties', '?' . IssueProperties::class, null);

        // #1138: 5xx responses are validated by default (UPGRADING.md, "5xx
        // responses are validated").
        $expected[OpenApiResponseValidator::class]['constants']['DEFAULT_SKIP_RESPONSE_CODES'] = [];

        // #865: PHPUnit 13.4+ also bootstraps the extension in the child
        // process of a process-isolated test (captured on PHPUnit 13.4+).
        $expected[OpenApiCoverageExtension::class]['interfaces'] = [self::CHILD_PROCESS_EXTENSION, Extension::class];

        // #1141: a response that only violated its schema is its own state,
        // and a manual record can say so through a trailing optional flag.
        $expected[ResponseCoverageState::class]['cases'] = $actual[ResponseCoverageState::class]['cases'];
        $expected[OpenApiCoverageTracker::class]['methods']['recordResponseOn']['parameters'][] = $optional('violated', 'bool', false);

        ksort($expected);

        foreach ([
            ConsoleCoverageRenderer::class,
            CoverageSidecarEnvelope::class,
            CoverageSidecarReader::class,
            CoverageSidecarWriter::class,
            CoverageThresholdEvaluator::class,
            HtmlCoverageRenderer::class,
            InvalidCoverageOutputPathException::class,
            InvalidStrictRequiredConfigurationException::class,
            InvalidThresholdConfigurationException::class,
            JUnitCoverageRenderer::class,
            JsonCoverageRenderer::class,
            MarkdownCoverageRenderer::class,
            OpenApiRoutesCommand::class,
            ConsoleOutput::class,
            Expectations::class,
            SchemaContext::class,
            SkipOpenApiResolver::class,
        ] as $internalType) {
            unset($expected[$internalType]);
        }

        foreach ($actual as &$type) {
            unset($type['trait_composition']);
        }
        unset($type);

        $this->assertSame($expected, $actual);
    }
}
