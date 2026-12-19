<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use InvalidArgumentException;
use RuntimeException;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\PHPUnit\CleanTraceAssert;
use Studio\Gesso\Stubs\StubRenderer;
use Throwable;

use function array_key_exists;
use function array_unique;
use function error_get_last;
use function file_exists;
use function file_put_contents;
use function getcwd;
use function hash;
use function implode;
use function in_array;
use function intdiv;
use function is_array;
use function is_callable;
use function is_dir;
use function is_int;
use function is_object;
use function mkdir;
use function preg_match_all;
use function rtrim;
use function serialize;
use function sort;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function strpbrk;
use function substr;
use function ucfirst;
use function unserialize;

/**
 * Writes a failing whole-spec case out as a Laravel or Pest test: reduced,
 * with mutation-hook credentials redacted, as a request literal that does not
 * depend on the seed or the generator.
 *
 * @internal Implementation of OpenApiSpecExploration::writeRegressionTestsTo().
 */
final class RegressionTestWriter
{
    private function __construct(
        private readonly string $directory,
        private readonly StubRenderer $renderer,
        private readonly string $specName,
    ) {}

    public static function create(
        string $directory,
        string $adapter,
        string $specName,
        string $namespace,
        string $requestPrefix,
        ?string $baseClass,
    ): self {
        if ($directory === '') {
            throw new InvalidArgumentException('writeRegressionTestsTo() requires a directory.');
        }
        if ($adapter === 'phpunit') {
            throw new InvalidArgumentException(
                "writeRegressionTestsTo() supports 'laravel' and 'pest'; a plain PHPUnit test has no HTTP client to send the case with.",
            );
        }
        if ($adapter !== 'laravel' && $adapter !== 'pest') {
            throw new InvalidArgumentException(sprintf("writeRegressionTestsTo() supports 'laravel' and 'pest', got '%s'.", $adapter));
        }

        try {
            $renderer = new StubRenderer(
                $adapter,
                $specName,
                $adapter === 'pest' ? '' : $namespace,
                $baseClass ?? StubRenderer::DEFAULT_BASE_CLASSES[$adapter],
                $requestPrefix,
            );
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException(str_replace('--request-prefix', 'writeRegressionTestsTo() requestPrefix', $e->getMessage()), 0, $e);
        }

        if (!str_starts_with($directory, '/')) {
            $cwd = getcwd();
            $directory = rtrim($cwd !== false ? $cwd : '.', '/') . '/' . $directory;
        }

        return new self(rtrim($directory, '/'), $renderer, $specName);
    }

    /**
     * A copy of `$case` that shares no object with it, so a mutation hook
     * writing into a generated object cannot change what was generated.
     */
    public static function snapshot(ExploredCase $case): ExploredCase
    {
        $copy = unserialize(serialize($case));
        if (!$copy instanceof ExploredCase) {
            throw new RuntimeException('An explored case did not survive a copy.');
        }

        return $copy;
    }

    /**
     * Write the test and return the line the failure message gains. Never
     * throws: the original failure must reach the user whatever happens here.
     *
     * @param callable(ExploredCase, ExploredOperation): mixed $dispatch
     * @param null|callable(mixed, ExploredCase, ExploredOperation): void $assert
     */
    public function write(
        ExploredOperation $operation,
        ExploredCase $generated,
        ExploredCase $case,
        Throwable $failure,
        bool $returned,
        mixed $response,
        callable $dispatch,
        ?callable $assert,
        bool $hooks,
    ): string {
        try {
            return $this->writeOrThrow($operation, $generated, $case, $failure, $returned, $response, $dispatch, $assert, $hooks);
        } catch (Throwable $e) {
            return 'Regression test: not written: ' . $e->getMessage();
        }
    }

    /**
     * The failure's identity for reduction: exception class, failure codes,
     * and the status when the dispatcher returned a response.
     *
     * ponytail: a coarse triple; when auto_assert throws inside the dispatch,
     * a reduced body can reach another violation with the same code. Compare
     * the failing pointer too if that shows up in practice.
     */
    private static function fingerprint(Throwable $failure, ?int $status): string
    {
        return implode('|', [$failure::class, ...self::codes($failure), $status === null ? '' : 'status:' . $status]);
    }

    /** @return list<string> sorted unique `GSOnnn` codes in the message */
    private static function codes(Throwable $failure): array
    {
        preg_match_all('/\[(GSO\d{3})\]/', $failure->getMessage(), $matches);
        $codes = array_unique($matches[1]);
        sort($codes);

        return $codes;
    }

    /** The status of a PSR-7, Symfony, or Laravel response, or an observed-response array. */
    private static function statusOf(mixed $response): ?int
    {
        if (is_object($response) && is_callable([$response, 'getStatusCode'])) {
            $status = $response->getStatusCode();

            return is_int($status) ? $status : null;
        }

        return is_array($response) && is_int($response['status'] ?? null) ? $response['status'] : null;
    }

    /**
     * Values a mutation hook added or changed under a sensitive name become
     * `<redacted>`; values the explorer generated stay as they are.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $generated
     *
     * @return array<array-key, mixed>
     */
    private static function redact(array $values, array $generated, bool &$redacted): array
    {
        foreach ($values as $name => $value) {
            if (array_key_exists($name, $generated) && $generated[$name] === $value) {
                continue;
            }
            $clean = CurlCommandFormatter::redactValues([$name => $value])[$name];
            // Compared by value: redactValues() rebuilds every stdClass it walks.
            if (serialize($clean) !== serialize($value)) {
                $values[$name] = $clean;
                $redacted = true;
            }
        }

        return $values;
    }

    /**
     * @param callable(ExploredCase, ExploredOperation): mixed $dispatch
     * @param null|callable(mixed, ExploredCase, ExploredOperation): void $assert
     */
    private static function attempt(ExploredCase $case, ExploredOperation $operation, callable $dispatch, ?callable $assert): ?string
    {
        $response = null;

        try {
            $response = $dispatch($case, $operation);
            if ($assert !== null) {
                $assert($response, $case, $operation);
            }

            return null;
        } catch (Throwable $e) {
            return self::fingerprint($e, self::statusOf($response));
        }
    }

    /**
     * @param callable(ExploredCase, ExploredOperation): mixed $dispatch
     * @param null|callable(mixed, ExploredCase, ExploredOperation): void $assert
     */
    private function writeOrThrow(
        ExploredOperation $operation,
        ExploredCase $generated,
        ExploredCase $case,
        Throwable $failure,
        bool $returned,
        mixed $response,
        callable $dispatch,
        ?callable $assert,
        bool $hooks,
    ): string {
        $status = self::statusOf($response);
        $codes = self::codes($failure);
        $fingerprint = self::fingerprint($failure, $status);
        $statusClass = $status === null ? null : intdiv($status, 100);
        $invalid = $case->kind === ExplorationCaseKind::Invalid;
        // A status is the reason only when it is one the case did not expect;
        // otherwise a returned response failed a user assertion this test cannot repeat.
        $statusIsReason = $codes === [] && $statusClass !== null &&
            ($invalid ? !in_array($statusClass, $case->expectedStatusClasses, true) : $statusClass !== 2);
        // Only an exception from the dispatch itself is one sending the request throws again.
        $classified = $codes !== [] || $statusIsReason ||
            (!$returned && !CleanTraceAssert::isAssertionFailure($failure));

        if ($classified && !$invalid) {
            $calls = 0;
            $case = FailureReducer::reduce($case, function (ExploredCase $candidate) use (&$calls, $fingerprint, $operation, $dispatch, $assert): ?string {
                // The original already failed this way; dispatching it again
                // could only disagree through state the first dispatch changed.
                if ($calls++ === 0) {
                    return $fingerprint;
                }

                return self::attempt($candidate, $operation, $dispatch, $assert);
            });
        }

        $redacted = false;
        $body = $case->body;
        if (is_array($body)) {
            $body = self::redact($body, is_array($generated->body) ? $generated->body : [], $redacted);
        } elseif ($body !== $generated->body) {
            $body = self::redact([$body], [], $redacted)[0];
        }
        $case = $case
            ->withQuery(self::redact($case->query, $generated->query, $redacted))
            ->withHeaders(self::redact($case->headers, $generated->headers, $redacted))
            ->withPathParams(self::redact($case->pathParams, $generated->pathParams, $redacted))
            ->withCookies(self::redact($case->cookies, $generated->cookies, $redacted))
            ->withBody($body);

        $incomplete = [];
        if ($hooks) {
            $incomplete[] = 'the plan registers setUpUsing() or authenticateUsing(), whose state this test does not recreate';
        }
        if ($redacted) {
            $incomplete[] = 'sensitive values set by mutateCasesUsing() are redacted';
        }
        if (!$classified) {
            $incomplete[] = 'the failure carries no failure code or unexpected status to assert';
        }
        $incompleteReason = $incomplete === [] ? null : implode('; ', $incomplete);

        $label = match (true) {
            $codes !== [] => implode(', ', $codes),
            $statusIsReason => 'status ' . $status,
            default => $failure::class,
        };

        $name = $this->renderer->regressionClassName($case->method->value, $case->matchedPath, ucfirst(substr(hash('xxh128', implode("\0", [
            $case->method->value,
            $case->matchedPath,
            $case->kind->value,
            $case->targetKeyword ?? '',
            $case->targetPointer ?? '',
            $fingerprint,
        ])), 0, 7)));
        // An `additionalOperations` key can hold any string; a separator would leave the directory.
        if (strpbrk($name, "/\\\0") !== false) {
            throw new RuntimeException(sprintf('refusing to write outside %s: %s', $this->directory, $name));
        }
        $file = $this->directory . '/' . $name . '.php';
        if (file_exists($file)) {
            return sprintf('Regression test: %s (already exists)', $file);
        }

        $code = $this->renderer->renderRegressionTest(
            $name,
            $case,
            $label,
            $case->replaySnippet($this->specName),
            // A null body is JSON `null` when the operation has one, except in the missing-body probe.
            OpenApiEndpointExplorer::generatesRequestBody($this->specName, $operation->method, $operation->path) &&
                !($invalid && $case->targetKeyword === 'required' && $case->targetPointer === 'body'),
            $statusIsReason && !$invalid ? $status : null,
            $statusIsReason && $invalid ? $case->expectedStatusClasses : [],
            $incompleteReason,
        );

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o777, true) && !is_dir($this->directory)) {
            throw new RuntimeException(sprintf('cannot create %s: %s', $this->directory, error_get_last()['message'] ?? 'unknown error'));
        }
        if (@file_put_contents($file, $code) === false) {
            throw new RuntimeException(sprintf('cannot write %s: %s', $file, error_get_last()['message'] ?? 'unknown error'));
        }

        return $incompleteReason === null
            ? 'Regression test: ' . $file
            : sprintf('Regression test: %s (incomplete: %s)', $file, $incompleteReason);
    }
}
