<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Baseline;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Baseline\RuleBaselineFile;

use function array_values;

final class RuleBaselineFileTest extends TestCase
{
    private const ENTRY = '{"spec": "front", "method": "GET", "openapi_path": "/a", "location": "query", "field": "q", "keyword": "max"}';

    /** @return iterable<string, array{string, string}> */
    public static function provideParse_rejects_malformed_documentsCases(): iterable
    {
        yield 'not json' => ['{', 'not valid JSON'];
        yield 'unknown version' => ['{"rule_baseline_version": 2, "mismatches": []}', 'Unsupported rule_baseline_version'];
        yield 'another baseline' => ['{"baseline_version": 1, "violations": []}', 'unknown top-level field(s): baseline_version, violations'];
        yield 'keyed list' => ['{"rule_baseline_version": 1, "mismatches": {"x": ' . self::ENTRY . '}}', '"mismatches" must be a JSON array'];
        yield 'unknown entry field' => ['{"rule_baseline_version": 1, "mismatches": [{"rule": "max:3"}]}', 'unknown field(s): rule'];
        yield 'missing entry field' => ['{"rule_baseline_version": 1, "mismatches": [{"spec": "front"}]}', 'field "method" must be a non-empty string'];
        yield 'duplicate' => ['{"rule_baseline_version": 1, "mismatches": [' . self::ENTRY . ',' . self::ENTRY . ']}', 'entry #1 repeats an earlier entry'];
    }

    #[Test]
    #[DataProvider('provideParse_rejects_malformed_documentsCases')]
    public function parse_rejects_malformed_documents(string $document, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        RuleBaselineFile::parse($document);
    }

    #[Test]
    public function render_is_sorted_free_of_duplicates_and_round_trips(): void
    {
        $title = ['spec' => 'front', 'method' => 'POST', 'openapi_path' => '/a', 'location' => 'body', 'field' => 'title', 'keyword' => 'max'];
        $query = ['spec' => 'front', 'method' => 'GET', 'openapi_path' => '/a', 'location' => 'query', 'field' => 'q', 'keyword' => 'max'];

        $rendered = RuleBaselineFile::render([$title, $query, $title]);

        $this->assertSame($rendered, RuleBaselineFile::render([$query, $title]));
        $this->assertSame([$query, $title], array_values(RuleBaselineFile::parse($rendered)));
        $this->assertStringEndsWith("}\n", $rendered);
    }
}
