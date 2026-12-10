<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Support;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Support\ParameterStyle;

use function implode;
use function in_array;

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
     * @return iterable<string, array{array<string, mixed>, null|string}>
     */
    public static function provideDefect_checks_types_and_skips_what_has_no_style_tableCases(): iterable
    {
        yield 'style not a string' => [['in' => 'query', 'style' => 1, 'schema' => []], "'style' must be a string"];
        yield 'style null' => [['in' => 'query', 'style' => null, 'schema' => []], "'style' must be a string"];
        yield 'explode null' => [['in' => 'cookie', 'explode' => null, 'schema' => []], "'explode' must be a boolean"];
        yield 'explode string' => [['in' => 'header', 'explode' => 'true', 'schema' => []], "'explode' must be a boolean"];
        // Valid declarations the explorer alone cannot serialize.
        yield 'exploded spaceDelimited' => [['in' => 'query', 'style' => 'spaceDelimited', 'explode' => true, 'schema' => []], null];
        yield 'deepObject not exploded' => [['in' => 'query', 'style' => 'deepObject', 'explode' => false, 'schema' => []], null];
        yield 'content parameter' => [['in' => 'header', 'style' => 'matrix', 'content' => []], null];
        yield 'querystring' => [['in' => 'querystring', 'style' => 'form', 'schema' => []], null];
        yield 'in not a string' => [['in' => 1, 'style' => 'matrix', 'schema' => []], null];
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

    /**
     * Every location x style pair against the Parameter Object style values
     * table, which is the same in 3.0, 3.1 and 3.2 except `cookie` (3.2 only).
     */
    #[Test]
    public function defect_follows_the_style_values_table(): void
    {
        $allowed = [
            'path' => ['simple', 'label', 'matrix'],
            'header' => ['simple'],
            'query' => ['form', 'spaceDelimited', 'pipeDelimited', 'deepObject'],
            'cookie' => ['form'],
        ];
        $styles = ['simple', 'label', 'matrix', 'form', 'spaceDelimited', 'pipeDelimited', 'deepObject', 'cookie', 'tabDelimited'];
        foreach (OpenApiVersion::cases() as $version) {
            foreach ($allowed as $in => $styleNames) {
                if ($in === 'cookie' && $version === OpenApiVersion::V3_2) {
                    $styleNames[] = 'cookie';
                }
                foreach ($styles as $style) {
                    $defect = ParameterStyle::defect(['in' => $in, 'style' => $style, 'schema' => []], $version);
                    $label = "{$version->value} {$in} {$style}";
                    if (in_array($style, $styleNames, true)) {
                        $this->assertNull($defect, $label);
                    } else {
                        $this->assertSame("declares 'style: {$style}', which OpenAPI {$version->value} does not allow for an 'in: {$in}' parameter (allowed: " . implode(', ', $styleNames) . ')', $defect, $label);
                    }
                }
                $this->assertNull(ParameterStyle::defect(['in' => $in, 'schema' => []], $version), "{$version->value} {$in} without style");
            }
        }
    }

    /**
     * @param array<string, mixed> $parameter
     */
    #[Test]
    #[DataProvider('provideDefect_checks_types_and_skips_what_has_no_style_tableCases')]
    public function defect_checks_types_and_skips_what_has_no_style_table(array $parameter, ?string $expected): void
    {
        $this->assertSame($expected, ParameterStyle::defect($parameter, OpenApiVersion::V3_1));
    }
}
