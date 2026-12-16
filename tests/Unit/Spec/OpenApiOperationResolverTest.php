<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Spec\OpenApiOperationResolver;

use function array_column;
use function array_fill_keys;
use function array_filter;

final class OpenApiOperationResolverTest extends TestCase
{
    #[Test]
    public function resolves_query_fixed_field(): void
    {
        $operation = ['operationId' => 'search'];

        $result = OpenApiOperationResolver::resolve(['query' => $operation], 'QUERY');

        $this->assertTrue($result['found']);
        $this->assertSame($operation, $result['operation']);
        $this->assertSame('query', $result['location']);
    }

    #[Test]
    public function resolves_custom_method_from_additional_operations(): void
    {
        $operation = ['operationId' => 'copy'];

        $result = OpenApiOperationResolver::resolve(
            ['additionalOperations' => ['COPY' => $operation]],
            'COPY',
        );

        $this->assertTrue($result['found']);
        $this->assertSame($operation, $result['operation']);
        $this->assertSame('additionalOperations["COPY"]', $result['location']);
    }

    #[Test]
    public function additional_operation_method_matching_is_case_sensitive(): void
    {
        $pathItem = ['additionalOperations' => [
            'COPY' => ['operationId' => 'upperCopy'],
            'copy' => ['operationId' => 'lowerCopy'],
        ]];

        $upper = OpenApiOperationResolver::resolve($pathItem, 'COPY');
        $lower = OpenApiOperationResolver::resolve($pathItem, 'copy');
        $mixed = OpenApiOperationResolver::resolve($pathItem, 'Copy');

        $this->assertSame('upperCopy', $upper['operation']['operationId']);
        $this->assertSame('lowerCopy', $lower['operation']['operationId']);
        $this->assertFalse($mixed['found']);
    }

    #[Test]
    public function does_not_treat_path_item_metadata_as_an_operation(): void
    {
        $result = OpenApiOperationResolver::resolve(['servers' => []], 'SERVERS');

        $this->assertFalse($result['found']);
    }

    #[Test]
    public function malformed_additional_operations_container_is_returned_for_loud_validation(): void
    {
        $result = OpenApiOperationResolver::resolve(['additionalOperations' => ['not-an-object-map']], 'COPY');

        $this->assertTrue($result['found']);
        $this->assertSame('additionalOperations', $result['location']);
        $this->assertSame(['not-an-object-map'], $result['operation']);
    }

    #[Test]
    public function declared_operations_include_query_and_custom_methods(): void
    {
        $result = OpenApiOperationResolver::declaredOperations([
            'get' => ['responses' => []],
            'query' => ['responses' => []],
            'additionalOperations' => [
                'COPY' => ['responses' => []],
                'copy' => ['responses' => []],
            ],
        ]);

        $this->assertSame(['GET', 'QUERY', 'COPY', 'copy'], array_column($result, 'method'));
    }

    #[Test]
    public function coverage_tracks_the_six_fixed_methods_and_every_additional_operation(): void
    {
        $operation = ['responses' => []];
        $pathItem = [
            ...array_fill_keys(OpenApiOperationResolver::FIXED_OPERATION_FIELDS, $operation),
            // `HEAD` is tracked or not by where it is declared, not by its name.
            'additionalOperations' => ['COPY' => $operation, 'HEAD' => $operation],
        ];

        $tracked = array_filter(
            OpenApiOperationResolver::declaredOperations($pathItem),
            static fn(array $declared): bool => OpenApiOperationResolver::isCoverageTracked(
                $declared['method'],
                $declared['location'],
            ),
        );

        $this->assertSame(
            ['get', 'put', 'post', 'delete', 'patch', 'query', 'additionalOperations["COPY"]', 'additionalOperations["HEAD"]'],
            array_column($tracked, 'location'),
        );
    }
}
