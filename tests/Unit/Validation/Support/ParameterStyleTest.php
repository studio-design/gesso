<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Validation\Support\ParameterStyle;

class ParameterStyleTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, null|array{string, bool}}>
     */
    public static function provideOf_defaults_by_location_and_rejects_malformed_declarationsCases(): iterable
    {
        yield 'query defaults to exploded form' => [['in' => 'query'], ['form', true]];
        yield 'missing in reads as query' => [[], ['form', true]];
        yield 'path defaults to simple' => [['in' => 'path'], ['simple', false]];
        yield 'header defaults to simple' => [['in' => 'header'], ['simple', false]];
        yield 'cookie defaults to exploded form' => [['in' => 'cookie'], ['form', true]];
        yield 'cookie style defaults to exploded' => [['in' => 'cookie', 'style' => 'cookie'], ['cookie', true]];
        yield 'explicit explode wins' => [['in' => 'query', 'style' => 'form', 'explode' => false], ['form', false]];
        yield 'pipeDelimited defaults to not exploded' => [['in' => 'query', 'style' => 'pipeDelimited'], ['pipeDelimited', false]];
        yield 'label' => [['in' => 'path', 'style' => 'label', 'explode' => true], ['label', true]];
        yield 'matrix' => [['in' => 'path', 'style' => 'matrix'], ['matrix', false]];
        yield 'style null is malformed' => [['in' => 'query', 'style' => null], null];
        yield 'explode null is malformed' => [['in' => 'query', 'explode' => null], null];
        yield 'non-bool explode is malformed' => [['in' => 'query', 'explode' => 'true'], null];
        yield 'deepObject is not read' => [['in' => 'query', 'style' => 'deepObject'], null];
        yield 'unknown style' => [['in' => 'query', 'style' => 'tabDelimited'], null];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, null|string}>
     */
    public static function provideObject_spread_names_how_object_properties_travelCases(): iterable
    {
        yield 'default is exploded form' => [['in' => 'query'], 'form'];
        yield 'missing in' => [[], 'form'];
        yield 'deepObject' => [['in' => 'query', 'style' => 'deepObject'], 'deepObject'];
        yield 'deepObject ignores explode' => [['in' => 'query', 'style' => 'deepObject', 'explode' => false], 'deepObject'];
        yield 'cookie style' => [['in' => 'cookie', 'style' => 'cookie'], 'cookie'];
        yield 'form not exploded' => [['in' => 'query', 'explode' => false], null];
        // `style ?? 'form'` and `explode ?? true` read an explicit null as the default.
        yield 'explode null' => [['in' => 'query', 'explode' => null], 'form'];
        yield 'style null' => [['in' => 'query', 'style' => null], 'form'];
        yield 'header defaults are not location-aware here' => [['in' => 'header'], 'form'];
        yield 'pipeDelimited' => [['in' => 'query', 'style' => 'pipeDelimited'], null];
    }

    /**
     * @param array<string, mixed> $parameter
     * @param null|array{string, bool} $expected
     */
    #[Test]
    #[DataProvider('provideOf_defaults_by_location_and_rejects_malformed_declarationsCases')]
    public function of_defaults_by_location_and_rejects_malformed_declarations(array $parameter, ?array $expected): void
    {
        $style = ParameterStyle::of($parameter);

        $this->assertSame($expected, $style === null ? null : [$style->style, $style->explode]);
    }

    /**
     * @param array<string, mixed> $parameter
     */
    #[Test]
    #[DataProvider('provideObject_spread_names_how_object_properties_travelCases')]
    public function object_spread_names_how_object_properties_travel(array $parameter, ?string $expected): void
    {
        $this->assertSame($expected, ParameterStyle::objectSpread($parameter));
    }

    #[Test]
    public function prefix_and_delimiter_follow_the_style_examples(): void
    {
        $style = static function (string $style, bool $explode): ParameterStyle {
            $parsed = ParameterStyle::of(['style' => $style, 'explode' => $explode]);
            self::assertNotNull($parsed);

            return $parsed;
        };

        $this->assertSame(['.', ','], [$style('label', false)->prefix('array', 'c'), $style('label', false)->delimiter('array', 'c')]);
        $this->assertSame(['.', '.'], [$style('label', true)->prefix('array', 'c'), $style('label', true)->delimiter('array', 'c')]);
        $this->assertSame([';c', ','], [$style('matrix', false)->prefix('array', 'c'), $style('matrix', false)->delimiter('array', 'c')]);
        $this->assertSame([';c=', ';c='], [$style('matrix', true)->prefix('array', 'c'), $style('matrix', true)->delimiter('array', 'c')]);
        $this->assertSame([';', ';'], [$style('matrix', true)->prefix('object', 'c'), $style('matrix', true)->delimiter('object', 'c')]);
        $this->assertSame([';c', ','], [$style('matrix', true)->prefix(null, 'c'), $style('matrix', true)->delimiter(null, 'c')]);
        $this->assertSame(['', ','], [$style('simple', true)->prefix('object', 'c'), $style('simple', true)->delimiter('object', 'c')]);
        $this->assertSame(['', '|'], [$style('pipeDelimited', false)->prefix('array', 'c'), $style('pipeDelimited', false)->delimiter('array', 'c')]);
        $this->assertSame(['', ' '], [$style('spaceDelimited', false)->prefix('array', 'c'), $style('spaceDelimited', false)->delimiter('array', 'c')]);
    }
}
