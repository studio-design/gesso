<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Baseline;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Studio\Gesso\Baseline\EnumBindingBaselineFile;

use function sys_get_temp_dir;
use function uniqid;
use function unlink;

class EnumBindingBaselineFileTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function provideParse_rejects_malformed_documentsCases(): iterable
    {
        yield 'not json' => ['{', 'not valid JSON'];
        yield 'scalar' => ['1', 'must decode to a JSON object'];
        yield 'unknown version' => ['{"enum_binding_baseline_version": 2, "bindings": []}', 'Unsupported enum_binding_baseline_version'];
        yield 'missing version' => ['{"bindings": []}', 'Unsupported enum_binding_baseline_version'];
        yield 'unknown top-level key' => ['{"enum_binding_baseline_version": 1, "bindings": [], "generated_at": "x"}', 'unknown top-level field(s): generated_at'];
        yield 'bindings not an array' => ['{"enum_binding_baseline_version": 1, "bindings": "x"}', '"bindings" must be an array'];
        yield 'bindings a string-keyed object' => [
            '{"enum_binding_baseline_version": 1, "bindings": {"x": {"enum": "A", "spec_path": "#/a"}}}',
            '"bindings" must be a JSON array',
        ];
        yield 'entry not an object' => ['{"enum_binding_baseline_version": 1, "bindings": ["A"]}', 'entry #0 must be an object'];
        yield 'unknown entry field' => [
            '{"enum_binding_baseline_version": 1, "bindings": [{"enum": "A", "spec_path": "#/a", "spec": "front"}]}',
            'unknown field(s): spec',
        ];
        yield 'missing spec_path' => ['{"enum_binding_baseline_version": 1, "bindings": [{"enum": "A"}]}', 'field "spec_path" must be a non-empty string'];
        yield 'empty enum' => ['{"enum_binding_baseline_version": 1, "bindings": [{"enum": "", "spec_path": "#/a"}]}', 'field "enum" must be a non-empty string'];
        yield 'duplicate enum' => [
            '{"enum_binding_baseline_version": 1, "bindings": [{"enum": "A", "spec_path": "#/a"}, {"enum": "A", "spec_path": "#/b"}]}',
            'entry #1 lists A a second time',
        ];
    }

    #[Test]
    public function render_sorts_by_enum_and_ends_with_a_newline(): void
    {
        $rendered = EnumBindingBaselineFile::render([
            'App\\Enums\\Shade' => '#/components/schemas/Shade',
            'App\\Enums\\Color' => '#/components/schemas/ColorEnum',
        ]);

        $this->assertSame(<<<'JSON'
            {
                "enum_binding_baseline_version": 1,
                "bindings": [
                    {
                        "enum": "App\\Enums\\Color",
                        "spec_path": "#/components/schemas/ColorEnum"
                    },
                    {
                        "enum": "App\\Enums\\Shade",
                        "spec_path": "#/components/schemas/Shade"
                    }
                ]
            }

            JSON, $rendered);
    }

    #[Test]
    public function render_is_byte_identical_regardless_of_insertion_order(): void
    {
        $this->assertSame(
            EnumBindingBaselineFile::render(['A\\B' => '#/x', 'A\\A' => '#/y']),
            EnumBindingBaselineFile::render(['A\\A' => '#/y', 'A\\B' => '#/x']),
        );
    }

    #[Test]
    public function an_empty_baseline_renders_an_empty_list_and_round_trips(): void
    {
        $rendered = EnumBindingBaselineFile::render([]);

        $this->assertStringContainsString('"bindings": []', $rendered);
        $this->assertSame([], EnumBindingBaselineFile::parse($rendered));
    }

    #[Test]
    public function parse_round_trips_a_rendered_document(): void
    {
        $bindings = ['App\\Enums\\Color' => '#/components/schemas/Color', 'App\\Enums\\Shade' => '#/components/schemas/Shade'];

        $this->assertSame($bindings, EnumBindingBaselineFile::parse(EnumBindingBaselineFile::render($bindings)));
    }

    #[Test]
    public function write_and_read_round_trip_through_a_file(): void
    {
        $path = sys_get_temp_dir() . '/gesso-enum-binding-baseline-' . uniqid() . '.json';
        $bindings = ['App\\Enums\\Color' => '#/components/schemas/Color'];

        try {
            EnumBindingBaselineFile::write($path, $bindings);
            $this->assertSame($bindings, EnumBindingBaselineFile::read($path));
        } finally {
            @unlink($path);
        }
    }

    #[Test]
    public function read_rejects_a_missing_file(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Could not read enum binding baseline file');

        EnumBindingBaselineFile::read(sys_get_temp_dir() . '/gesso-missing-' . uniqid() . '.json');
    }

    #[Test]
    public function write_reports_an_unwritable_path(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not write enum binding baseline file');

        EnumBindingBaselineFile::write(sys_get_temp_dir() . '/gesso-missing-dir-' . uniqid() . '/baseline.json', []);
    }

    #[Test]
    #[DataProvider('provideParse_rejects_malformed_documentsCases')]
    public function parse_rejects_malformed_documents(string $document, string $expected): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expected);

        EnumBindingBaselineFile::parse($document);
    }
}
