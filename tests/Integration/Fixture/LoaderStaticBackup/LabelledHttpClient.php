<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Integration\Fixture\LoaderStaticBackup;

use Closure;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

/**
 * A PSR-18 client that only carries a label. With a closure it can no longer
 * be serialized, so PHPUnit's static backup leaves it out of the snapshot.
 */
final readonly class LabelledHttpClient implements ClientInterface
{
    public function __construct(
        public string $label,
        public ?Closure $closure = null,
    ) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        throw new RuntimeException('not used');
    }
}
