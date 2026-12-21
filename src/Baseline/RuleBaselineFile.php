<?php

declare(strict_types=1);

namespace Studio\Gesso\Baseline;

use const SORT_STRING;

use InvalidArgumentException;
use RuntimeException;

use function array_diff;
use function array_is_list;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function ksort;
use function sprintf;

/**
 * Versioned wire format of the committed rule baseline file (issue #737): the
 * mismatches between FormRequest rules and request schemas that `gesso:rules`
 * accepts. An entry names the operation, the field and the keyword, not the
 * two values, so it survives a change to either side that keeps them apart.
 *
 * @internal The committed baseline file format is the supported, versioned
 *           compatibility surface (docs/versioning.md); this class is its
 *           implementation.
 *
 * @phpstan-type RuleBaselineEntry array{spec: string, method: string, openapi_path: string, location: string, field: string, keyword: string}
 */
final class RuleBaselineFile
{
    /** Parsers reject unknown values rather than guessing. */
    public const BASELINE_VERSION = 1;

    private const LABEL = 'Rule baseline';
    private const VERSION_KEY = 'rule_baseline_version';
    private const LIST_KEY = 'mismatches';
    private const FIELDS = ['spec', 'method', 'openapi_path', 'location', 'field', 'keyword'];

    private function __construct() {}

    /** @param array{spec: string, method: string, openapi_path: string, location: string, field: string, keyword: string, ...} $entry */
    public static function key(array $entry): string
    {
        return implode("\0", array_map(static fn(string $field): string => $entry[$field], self::FIELDS));
    }

    /**
     * Sorted, without duplicates, and reduced to the entry fields.
     *
     * @param list<array{spec: string, method: string, openapi_path: string, location: string, field: string, keyword: string, ...}> $entries
     *
     * @return array<string, RuleBaselineEntry> by {@see self::key()}
     */
    public static function index(array $entries): array
    {
        $indexed = [];
        foreach ($entries as $entry) {
            $indexed[self::key($entry)] = [
                'spec' => $entry['spec'],
                'method' => $entry['method'],
                'openapi_path' => $entry['openapi_path'],
                'location' => $entry['location'],
                'field' => $entry['field'],
                'keyword' => $entry['keyword'],
            ];
        }
        ksort($indexed, SORT_STRING);

        return $indexed;
    }

    /** @param list<RuleBaselineEntry> $entries */
    public static function render(array $entries): string
    {
        return BaselineFileFormat::render([self::VERSION_KEY => self::BASELINE_VERSION, self::LIST_KEY => array_values(self::index($entries))]);
    }

    /**
     * @return array<string, RuleBaselineEntry> by {@see self::key()}
     *
     * @throws InvalidArgumentException on malformed JSON, an unknown version,
     *                                  an unknown field, or a duplicate entry
     */
    public static function parse(string $document): array
    {
        $decoded = BaselineFileFormat::decode($document, self::LABEL);
        $unknown = array_diff(array_keys($decoded), [self::VERSION_KEY, self::LIST_KEY]);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('%s file has unknown top-level field(s): %s.', self::LABEL, implode(', ', $unknown)));
        }
        $entries = BaselineFileFormat::entries($decoded, self::LABEL, self::VERSION_KEY, self::BASELINE_VERSION, self::LIST_KEY);
        if (!array_is_list($entries)) {
            throw new InvalidArgumentException(sprintf('%s "%s" must be a JSON array, not an object.', self::LABEL, self::LIST_KEY));
        }

        $parsed = [];
        foreach ($entries as $index => $entry) {
            /** @var RuleBaselineEntry $values */
            $values = BaselineFileFormat::entry($index, $entry, 'Rule baseline entry', self::FIELDS, []);
            $key = self::key($values);
            if (isset($parsed[$key])) {
                throw new InvalidArgumentException(sprintf('Rule baseline entry #%s repeats an earlier entry.', $index));
            }
            $parsed[$key] = $values;
        }

        return $parsed;
    }

    /**
     * @return array<string, RuleBaselineEntry> by {@see self::key()}
     *
     * @throws InvalidArgumentException when the file is unreadable or malformed
     */
    public static function read(string $path): array
    {
        return self::parse(BaselineFileFormat::readFile($path, self::LABEL));
    }

    /**
     * @param list<RuleBaselineEntry> $entries
     *
     * @throws RuntimeException when the file cannot be written
     */
    public static function write(string $path, array $entries): void
    {
        BaselineFileFormat::writeFile($path, self::render($entries), self::LABEL);
    }
}
