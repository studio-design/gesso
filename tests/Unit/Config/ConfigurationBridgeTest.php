<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Config\ConfigurationBridge;

use function array_map;
use function file_put_contents;
use function glob;
use function mkdir;
use function range;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class ConfigurationBridgeTest extends TestCase
{
    /** @return iterable<string, array{mixed, mixed, array{list<string>, ?string}}> */
    public static function provideSpec_selection_derives_the_empty_sideCases(): iterable
    {
        yield 'neither' => [null, null, [[], null]];
        yield 'empty values' => [[], '', [[], null]];
        yield 'blank default' => [null, '  ', [[], null]];
        yield 'default only' => [null, 'api', [['api'], 'api']];
        yield 'padded default' => [null, ' api ', [['api'], ' api ']];
        yield 'one name only' => [['api'], null, [['api'], 'api']];
        yield 'several names only' => [['api', 'admin'], null, [['api', 'admin'], null]];
        yield 'both, kept as declared' => [['api', 'admin'], 'other', [['api', 'admin'], 'other']];
    }

    /** @param array{list<string>, ?string} $expected */
    #[Test]
    #[DataProvider('provideSpec_selection_derives_the_empty_sideCases')]
    public function spec_selection_derives_the_empty_side(mixed $names, mixed $default, array $expected): void
    {
        $this->assertSame($expected, ConfigurationBridge::specSelection($names, $default));
    }

    #[Test]
    public function spec_documents_sentence_lists_top_level_documents(): void
    {
        $dir = sys_get_temp_dir() . '/gesso-documents-' . uniqid();
        mkdir($dir);

        try {
            $this->assertSame('', ConfigurationBridge::specDocumentsSentence(null));
            $this->assertSame("No .json, .yaml or .yml document was found in {$dir}.", ConfigurationBridge::specDocumentsSentence($dir));

            file_put_contents($dir . '/b.yaml', '');
            file_put_contents($dir . '/a.json', '');
            file_put_contents($dir . '/a.yml', '');
            file_put_contents($dir . '/notes.md', '');
            $this->assertSame("Documents in {$dir}: a, b.", ConfigurationBridge::specDocumentsSentence($dir));

            $more = array_map(static fn(int $i): string => "{$dir}/c{$i}.json", range(10, 20));
            array_map(static fn(string $file) => file_put_contents($file, ''), $more);
            $this->assertSame(
                "Documents in {$dir}: a, b, c10, c11, c12, c13, c14, c15, c16, c17 and 3 more.",
                ConfigurationBridge::specDocumentsSentence($dir),
            );
        } finally {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }
}
