<?php

declare(strict_types=1);

// Usage: php engine.php <gesso|league|osteel> <document> <milliseconds>
// Measures one library with one document in this process and prints JSON: the
// first verdict (ms), the peak memory up to there (bytes) and the time per
// validation (µs), measured for <milliseconds> each. Started by run.php.

use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder as LeagueBuilder;
use Nyholm\Psr7\Response as PsrResponse;
use Nyholm\Psr7\ServerRequest as PsrRequest;
use Osteel\OpenApi\Testing\Exceptions\ValidationException;
use Osteel\OpenApi\Testing\ValidatorBuilder as OsteelBuilder;
use Psr\Http\Message\ResponseInterface;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\Psr7\OpenApiPsr7Validator;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** User and system time of this process in microseconds. */
function cpu(): float
{
    $usage = getrusage();

    return ($usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']) * 1e6 + $usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec'];
}

$start = cpu();
require __DIR__ . '/vendor/autoload.php';
$autoload = cpu() - $start;

[, $engine, $document, $milliseconds] = $argv;
$file = __DIR__ . "/cache/{$document}.json";
$read = static fn(string $message): array => json_decode(file_get_contents(__DIR__ . "/cache/{$document}.{$message}.json"), true, flags: JSON_THROW_ON_ERROR);

// osteel is made for HttpFoundation messages, the other two for PSR-7 messages.
$response = static fn(array $exchange, string $body): object => $engine === 'osteel'
    ? new SymfonyResponse($body, $exchange['status'], ['Content-Type' => 'application/json'])
    : new PsrResponse($exchange['status'], ['Content-Type' => 'application/json'], $body);
$request = static function (array $exchange) use ($engine): object {
    $uri = "https://api.example.com{$exchange['path']}?" . http_build_query($exchange['query']);

    return $engine === 'osteel'
        ? SymfonyRequest::create($uri, $exchange['method'], server: ['CONTENT_TYPE' => 'application/json'], content: $exchange['body'])
        : (new PsrRequest($exchange['method'], $uri, ['Content-Type' => 'application/json'], $exchange['body']))->withQueryParams($exchange['query']);
};

// Loads the document and returns a function that tells whether a message is valid.
$open = match ($engine) {
    'gesso' => static function () use ($file): Closure {
        OpenApiSpecLoader::configure(dirname($file));
        $validator = new OpenApiPsr7Validator(basename($file, '.json'));

        return static function (object $message, array $exchange) use ($validator): bool {
            $result = $message instanceof ResponseInterface
                ? $validator->validateResponseForOperation($exchange['method'], $exchange['path'], $message)
                : $validator->validateRequest($message);

            // No arm for Skipped, which is not a verdict.
            return match ($result->outcome()) {
                OpenApiValidationOutcome::Success => true,
                OpenApiValidationOutcome::Failure => false,
            };
        };
    },
    'league' => static function () use ($file): Closure {
        $responses = (new LeagueBuilder())->fromJsonFile($file)->getResponseValidator();

        return static function (object $message, array $exchange) use ($responses): bool {
            static $requests;
            $operation = new OperationAddress($exchange['template'], strtolower($exchange['method']));

            try {
                if ($message instanceof ResponseInterface) {
                    $responses->validate($operation, $message);
                } else {
                    // Its README's way to parse the document only once, and its faster request validator.
                    $requests ??= (new LeagueBuilder())->fromSchema($responses->getSchema())->getRoutedRequestValidator();
                    $requests->validate($operation, $message);
                }

                return true;
            } catch (ValidationFailed) {
                return false;
            }
        };
    },
    'osteel' => static function () use ($file): Closure {
        $validator = OsteelBuilder::fromJsonFile($file)->getValidator();

        return static function (object $message, array $exchange) use ($validator): bool {
            try {
                return $validator->validate($message, $exchange['template'], $exchange['method']);
            } catch (ValidationException) {
                return false;
            }
        };
    },
};

$exchange = $read('exchange');
$message = $response($exchange, $exchange['response']);
$start = cpu();
$validate = $open();
$valid = $validate($message, $exchange);
$figures = ['first' => ($autoload + cpu() - $start) / 1e3, 'peak' => memory_get_peak_usage()];

// A library that does not validate would look fast.
$expect = static function (bool $expected, bool $actual, string $what) use ($engine, $document): void {
    if ($actual !== $expected) {
        throw new RuntimeException("{$engine} with the {$document} document " . ($actual ? 'accepts ' : 'rejects ') . $what);
    }
};
$list = $read('list');
$expect(true, $valid, 'the response');
$expect(false, $validate($response($exchange, $exchange['brokenResponse']), $exchange), 'the broken response');
$expect(false, $validate($response($list, $list['brokenResponse']), $list), 'the broken list');
foreach ($exchange['brokenRequests'] as $broken) {
    $expect(false, $validate($request($broken + $exchange), $broken + $exchange), 'the request with a broken ' . key($broken));
}

$measure = static function (float $microseconds, object $message, array $exchange) use ($validate, $expect): float {
    $calls = 0;
    $start = cpu();
    // Twice as many calls each time, so that asking for the time costs nothing.
    for ($batch = 1; ($spent = cpu() - $start) < $microseconds; $batch *= 2) {
        for ($i = 0; $i < $batch; $i++) {
            $expect(true, $validate($message, $exchange), 'a valid message');
        }
        $calls += $batch;
    }

    return $spent / $calls;
};
foreach ([
    'object' => [$message, $exchange],
    'list' => [$response($list, $list['response']), $list],
    'request' => [$request($exchange), $exchange],
] as $name => $call) {
    $measure($milliseconds * 200, ...$call); // warm up
    $figures[$name] = $measure($milliseconds * 1e3, ...$call);
}

echo json_encode($figures, JSON_THROW_ON_ERROR), "\n";
