<?php

declare(strict_types=1);

namespace Studio\Gesso\Baseline;

use const SORT_STRING;

use InvalidArgumentException;
use RuntimeException;

use function array_diff;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function implode;
use function ksort;
use function sprintf;

/**
 * Versioned wire format of the committed enum binding baseline file (issue
 * #661): which backed enum binds to which `#/components/schemas/Name`
 * pointer. Deterministic like the other baselines — entries sorted by enum,
 * no timestamps — so regenerating an unchanged codebase produces a
 * byte-identical file.
 *
 * @internal The committed baseline file format is the supported, versioned
 *           compatibility surface (docs/versioning.md); this class is its
 *           implementation.
 */
final class EnumBindingBaselineFile
{
    /**
     * Enum-binding-baseline wire-format version. Parsers reject unknown
     * values rather than guessing.
     */
    public const BASELINE_VERSION = 1;

    private const LABEL = 'Enum binding baseline';
    private const VERSION_KEY = 'enum_binding_baseline_version';
    private const LIST_KEY = 'bindings';

    private function __construct() {}

    /**
     * @param array<string, string> $bindings enum FQCN => spec pointer
     */
    public static function render(array $bindings): string
    {
        ksort($bindings, SORT_STRING);
        $entries = [];
        foreach ($bindings as $enum => $specPath) {
            $entries[] = ['enum' => $enum, 'spec_path' => $specPath];
        }

        return BaselineFileFormat::render([self::VERSION_KEY => self::BASELINE_VERSION, self::LIST_KEY => $entries]);
    }

    /**
     * @return array<string, string> enum FQCN => spec pointer
     *
     * @throws InvalidArgumentException on malformed JSON, an unknown
     *                                  version, an unknown field, or a
     *                                  duplicate enum
     */
    public static function parse(string $document): array
    {
        $decoded = BaselineFileFormat::decode($document, self::LABEL);

        // The shared helper checks only the version and the list key; this
        // format also rejects extra top-level keys and a keyed `bindings`
        // object, so a hand edit cannot be half-read.
        $unknown = array_diff(array_keys($decoded), [self::VERSION_KEY, self::LIST_KEY]);
        if ($unknown !== []) {
            throw new InvalidArgumentException(sprintf('%s file has unknown top-level field(s): %s.', self::LABEL, implode(', ', $unknown)));
        }

        $entries = BaselineFileFormat::entries($decoded, self::LABEL, self::VERSION_KEY, self::BASELINE_VERSION, self::LIST_KEY);
        if (!array_is_list($entries)) {
            throw new InvalidArgumentException(sprintf('%s "%s" must be a JSON array, not an object.', self::LABEL, self::LIST_KEY));
        }

        $bindings = [];
        foreach ($entries as $index => $entry) {
            $values = BaselineFileFormat::entry($index, $entry, 'Enum binding baseline entry', ['enum', 'spec_path'], []);
            $enum = $values['enum'];
            if (array_key_exists($enum, $bindings)) {
                throw new InvalidArgumentException(sprintf('Enum binding baseline entry #%s lists %s a second time.', $index, $enum));
            }
            $bindings[$enum] = $values['spec_path'];
        }

        return $bindings;
    }

    /**
     * @return array<string, string>
     *
     * @throws InvalidArgumentException when the file is unreadable or malformed
     */
    public static function read(string $path): array
    {
        return self::parse(BaselineFileFormat::readFile($path, self::LABEL));
    }

    /**
     * @param array<string, string> $bindings
     *
     * @throws RuntimeException when the file cannot be written
     */
    public static function write(string $path, array $bindings): void
    {
        BaselineFileFormat::writeFile($path, self::render($bindings), self::LABEL);
    }
}
