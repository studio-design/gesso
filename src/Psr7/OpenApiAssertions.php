<?php

declare(strict_types=1);

namespace Studio\Gesso\Psr7;

use Closure;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Baseline\ViolationBaselineEnforcer;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Internal\FailureOutput;
use Studio\Gesso\Internal\OpenApiAssertionCore;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\PHPUnit\CleanTraceAssert;
use Studio\Gesso\Spec\OpenApiSpecResolver;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use Throwable;

use function sprintf;

/**
 * PHPUnit assertions for PSR-7 request and response messages.
 *
 * Resolve the spec with #[OpenApiSpec] or by overriding openApiSpec(). For a
 * non-PHPUnit result API, instantiate {@see OpenApiPsr7Validator} directly.
 */
trait OpenApiAssertions
{
    use OpenApiAssertionCore;
    use OpenApiSpecResolver;
    private ?OpenApiPsr7Validator $cachedPsr7Validator = null;
    private ?string $cachedPsr7SpecName = null;

    /**
     * With a `$target`, the request is validated against that webhook or
     * callback Path Item instead of the operation its path matches.
     */
    public function assertOpenApiRequest(
        RequestInterface $request,
        ?int $responseStatusCode = null,
        ?OpenApiPathItem $target = null,
    ): void {
        $result = $this->psr7Validator()->validateRequest($request, $responseStatusCode, $target);
        $path = $target?->address() ?? ($request->getUri()->getPath() ?: '/');

        $this->assertPsr7Result(
            $result,
            $request->getMethod(),
            $path,
            sprintf(
                'OpenAPI PSR-7 request validation failed for %s %s',
                $request->getMethod(),
                $path,
            ),
            fn(): string => $this->psr7ReproduceCommand($request),
        );
    }

    /**
     * Validates the response against the operation of `$request`, or of
     * `$method` and `$path` (a request path, not a path template) when no
     * request is given. With a `$target` (a webhook or callback Path Item)
     * the path is not matched, so `method:` alone stands in for the request.
     */
    public function assertOpenApiResponse(
        ResponseInterface $response,
        ?RequestInterface $request = null,
        ?string $method = null,
        ?string $path = null,
        ?OpenApiPathItem $target = null,
    ): void {
        if ($request === null) {
            if ($method === null || ($path === null && $target === null)) {
                CleanTraceAssert::fail($target === null
                    ? 'assertOpenApiResponse() needs the request, or both method: and path:.'
                    : 'assertOpenApiResponse() needs the request, or method:, to validate against a target.');
            }
            $requestPath = $path ?? '/';
            $result = $this->psr7Validator()->validateResponseForOperation($method, $requestPath, $response, $target);
            $label = $target?->address() ?? $requestPath;

            $this->assertPsr7Result(
                $result,
                $method,
                $label,
                sprintf('OpenAPI PSR-7 response validation failed for %s %s', $method, $label),
                static fn(): string => CurlCommandFormatter::format($method, $requestPath, [], null, null),
            );

            return;
        }

        $result = $this->psr7Validator()->validateResponse($request, $response, $target);
        $label = $target?->address() ?? ($request->getUri()->getPath() ?: '/');

        $this->assertPsr7Result(
            $result,
            $request->getMethod(),
            $label,
            sprintf(
                'OpenAPI PSR-7 response validation failed for %s %s',
                $request->getMethod(),
                $label,
            ),
            fn(): string => $this->psr7ReproduceCommand($request),
        );
    }

    /**
     * With a `$target`, both sides are validated against that webhook or
     * callback Path Item instead of the operation the request path matches.
     */
    public function assertOpenApiExchange(
        RequestInterface $request,
        ResponseInterface $response,
        ?OpenApiPathItem $target = null,
    ): void {
        $result = $this->psr7Validator()->validateExchange($request, $response, $target);

        if ($result->isValid()) {
            CleanTraceAssert::assertTrue(true, '');

            return;
        }

        $collector = ViolationBaselineCollector::current();
        if ($collector !== null) {
            $method = $request->getMethod();
            $path = $target?->address() ?? ($request->getUri()->getPath() ?: '/');
            foreach ([$result->requestResult(), $result->responseResult()] as $sideResult) {
                if (!$sideResult->isValid()) {
                    $collector->recordResult((string) $this->cachedPsr7SpecName, $sideResult, $method, $path);
                }
            }
            CleanTraceAssert::assertTrue(true, '');

            return;
        }

        $enforcer = ViolationBaselineEnforcer::current();
        if ($enforcer !== null) {
            $method = $request->getMethod();
            $path = $target?->address() ?? ($request->getUri()->getPath() ?: '/');
            // Every failing side is checked — no short-circuit — so hits are
            // marked on baselined sides even when another side fails loud.
            $allSuppressed = true;
            foreach ([$result->requestResult(), $result->responseResult()] as $sideResult) {
                if (
                    !$sideResult->isValid() &&
                    !$enforcer->suppressesResult((string) $this->cachedPsr7SpecName, $sideResult, $method, $path)
                ) {
                    $allSuppressed = false;
                }
            }
            if ($allSuppressed) {
                CleanTraceAssert::assertTrue(true, '');

                return;
            }
        }

        $message = FailureOutput::composeExchange(
            sprintf(
                'OpenAPI PSR-7 exchange validation failed for %s %s (spec: %s)',
                $request->getMethod(),
                $target?->address() ?? ($request->getUri()->getPath() ?: '/'),
                $this->cachedPsr7SpecName,
            ),
            ['request' => $result->requestResult(), 'response' => $result->responseResult()],
            fn(): string => $this->psr7ReproduceCommand($request),
        );

        // See OpenApiAssertionCore::assertOpenApiResult(): json and agent mode end without PHPUnit's suffix.
        if (ValidationOutput::format() !== ValidationOutputFormat::Text) {
            CleanTraceAssert::fail($message);
        }

        CleanTraceAssert::assertTrue(false, $message);
    }

    /**
     * User-overridable fallback when no #[OpenApiSpec] attribute is present.
     * Defaults to `spec.default` from gesso.php.
     */
    protected function openApiSpec(): string
    {
        return ValidationPolicyDefaults::defaultSpec();
    }

    /** Defaults to `validation.max_errors` from gesso.php (or `max_errors`), else 20. */
    protected function openApiMaxErrors(): int
    {
        return ValidationPolicyDefaults::maxErrors();
    }

    /**
     * Defaults to `validation.skip_response_codes` from gesso.php (or
     * `skip_response_codes`), else 5xx.
     *
     * @return string[]
     */
    protected function openApiSkipResponseCodes(): array
    {
        return ValidationPolicyDefaults::skipResponseCodes();
    }

    /**
     * Defaults to `validation.skip_request_validation_response_codes` from
     * gesso.php (or the like-named parameter), else 422 and 400.
     *
     * @return string[]
     */
    protected function openApiSkipRequestValidationResponseCodes(): array
    {
        return ValidationPolicyDefaults::skipRequestValidationResponseCodes(
            OpenApiRequestValidator::DEFAULT_SKIP_REQUEST_VALIDATION_RESPONSE_CODES,
        );
    }

    protected function openApiSpecFallback(): string
    {
        return $this->openApiSpec();
    }

    private function psr7Validator(): OpenApiPsr7Validator
    {
        $specName = $this->resolveOpenApiSpec();
        if ($specName === '') {
            CleanTraceAssert::fail(
                'No OpenAPI spec is configured for this PSR-7 assertion. Add '
                . "#[OpenApiSpec('your-spec')] or override openApiSpec().",
            );
        }

        if ($this->cachedPsr7Validator === null || $this->cachedPsr7SpecName !== $specName) {
            $this->cachedPsr7Validator = new OpenApiPsr7Validator(
                $specName,
                maxErrors: ViolationBaselineCollector::uncap($this->openApiMaxErrors()),
                skipResponseCodes: $this->openApiSkipResponseCodes(),
                skipRequestValidationResponseCodes: $this->openApiSkipRequestValidationResponseCodes(),
            );
            $this->cachedPsr7SpecName = $specName;
        }

        return $this->cachedPsr7Validator;
    }

    /**
     * The reproduce command is a closure so the request body stream is only
     * touched when the assertion actually fails; a passing assertion must not
     * observe or move the caller's stream cursor. Baseline demotion and
     * json-mode failure live in OpenApiAssertionCore::assertOpenApiResult().
     *
     * @param Closure(): string $reproduceCommand
     */
    private function assertPsr7Result(
        OpenApiValidationResult $result,
        string $method,
        string $path,
        string $prefix,
        Closure $reproduceCommand,
    ): void {
        $this->assertOpenApiResult(
            $result,
            (string) $this->cachedPsr7SpecName,
            $method,
            $path,
            sprintf('%s (spec: %s)', $prefix, $this->cachedPsr7SpecName),
            $reproduceCommand,
        );
    }

    private function psr7ReproduceCommand(RequestInterface $request): string
    {
        $body = null;
        $stream = $request->getBody();
        if ($stream->isSeekable()) {
            $position = null;

            try {
                $position = $stream->tell();
                $stream->rewind();
                $body = $stream->getContents();
            } catch (Throwable) {
                // An unreadable stream must not replace the real validation
                // failure; degrade to a body-less command ($body stays null).
            } finally {
                if ($position !== null) {
                    try {
                        $stream->seek($position);
                    } catch (Throwable) {
                        // Restoring the cursor is best-effort; the command
                        // must still render.
                    }
                }
            }
        }

        return CurlCommandFormatter::format(
            $request->getMethod(),
            (string) $request->getUri(),
            $request->getHeaders(),
            $body,
            $request->getHeaderLine('Content-Type') ?: null,
        );
    }
}
