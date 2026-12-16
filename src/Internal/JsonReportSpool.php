<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use RuntimeException;

use function fopen;
use function ftell;
use function fwrite;
use function json_encode;
use function rewind;
use function str_replace;
use function strlen;
use function sys_get_temp_dir;

/**
 * A pretty-printed JSON report whose lists are too long to hold as one value.
 * The command writes it a piece at a time into `php://temp` (memory up to
 * 2 MiB, then a file PHP removes when the stream closes) and copies it out
 * only once it is complete, so a failed run leaves stdout empty.
 *
 * The bytes are those of one json_encode() of the whole document: an item is
 * encoded alone and its lines get the indent of the list it is in.
 *
 * @internal CLI implementation detail.
 */
final class JsonReportSpool
{
    // One write() per item costs more than encoding it.
    private const FLUSH_AT = 65536;

    /** @var resource */
    private $stream;
    private string $pending = '';
    private int $bytes = 0;
    private int $items = 0;

    public function __construct(private readonly int $jsonFlags)
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new RuntimeException('Cannot open a temporary stream for the report.');
        }
        $this->stream = $stream;
    }

    public function write(string $json): void
    {
        $this->pending .= $json;
        if (strlen($this->pending) >= self::FLUSH_AT) {
            $this->flush();
        }
    }

    /**
     * Add an item to the list that is a member of the root object. The item
     * is two levels down, so it gets what is left of json_encode()'s depth
     * of 512.
     *
     * @param array<string, mixed> $item
     */
    public function listItem(array $item): void
    {
        $this->write(($this->items++ === 0 ? "[\n        " : ",\n        ")
            . str_replace("\n", "\n        ", json_encode($item, $this->jsonFlags, 510)));
    }

    /** Close the list and return how many items it got. */
    public function endList(): int
    {
        $items = $this->items;
        $this->items = 0;
        $this->write($items === 0 ? '[]' : "\n    ]");

        return $items;
    }

    public function bytes(): int
    {
        return $this->bytes + strlen($this->pending);
    }

    /**
     * @return resource the whole report, rewound
     *
     * @throws RuntimeException when the temporary directory did not take all of it
     */
    public function stream()
    {
        $this->flush();
        if (ftell($this->stream) !== $this->bytes) {
            throw new RuntimeException('Cannot buffer the report in the temporary directory: ' . sys_get_temp_dir());
        }
        rewind($this->stream);

        return $this->stream;
    }

    private function flush(): void
    {
        $this->bytes += strlen($this->pending);
        // A short write shows in stream(); PHP's own warning would go to stdout.
        @fwrite($this->stream, $this->pending);
        $this->pending = '';
    }
}
