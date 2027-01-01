<?php

declare(strict_types=1);

namespace Studio\Gesso\Symfony;

use Closure;
use JsonException;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Internal\DummyCredentials;
use Studio\Gesso\Internal\OpenApiAssertionCore;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\PHPUnit\CleanTraceAssert;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\OpenApiSpecResolver;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;
use Symfony\Component\BrowserKit\Exception\BadMethodCallException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

use function array_merge;
use function is_string;
use function sprintf;
use function strtoupper;
use function var_export;

/**
 * OpenAPI contract-testing assertions for Symfony HttpFoundation.
 *
 * Mix this trait into a Symfony test case (typically a `WebTestCase`
 * subclass, but any PHPUnit `TestCase` works) to validate HttpFoundation
 * `Request` / `Response` objects against an OpenAPI 3.0 / 3.1 spec. It is the
 * Symfony counterpart of the Laravel `ValidatesOpenApiSchema` trait and
 * shares the same {@see OpenApiResponseValidator} / {@see OpenApiRequestValidator}
 * engine and {@see OpenApiCoverageTracker} coverage recording.
 *
 * Every check here is an explicit call; {@see ValidatesOpenApiExchanges}
 * adds the automatic one. The spec name is resolved via {@see OpenApiSpecResolver}:
 * a `#[OpenApiSpec]` attribute on the method or class, otherwise the
 * user-overridable {@see self::openApiSpec()} hook.
 *
 * Spec files are still discovered through {@see OpenApiSpecLoader},
 * configured either by the PHPUnit extension (`spec_base_path` in
 * `phpunit.xml`) or a direct `OpenApiSpecLoader::configure()` call.
 *
 * Example:
 *
 * ```php
 * use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
 * use Studio\Gesso\Attribute\OpenApiSpec;
 * use Studio\Gesso\Symfony\OpenApiAssertions;
 *
 * #[OpenApiSpec('api')]
 * final class PetsTest extends WebTestCase
 * {
 *     use OpenApiAssertions;
 *
 *     public function test_list_pets(): void
 *     {
 *         $client = static::createClient();
 *         $client->request('GET', '/api/v1/pets');
 *
 *         $this->assertOpenApiExchange($client);
 *     }
 * }
 * ```
 */
trait OpenApiAssertions
{
    use OpenApiAssertionCore;
    use OpenApiSpecResolver;

    /**
     * Validators are cached per test-case instance, like the Laravel adapter;
     * PHPUnit builds a fresh TestCase per test method, so no reset hook is
     * needed.
     */
    private ?OpenApiResponseValidator $cachedSymfonyResponseValidator = null;
    private ?OpenApiRequestValidator $cachedSymfonyRequestValidator = null;

    /**
     * Validate a Symfony `Response` against the OpenAPI spec.
     *
     * The HTTP method and request path are read from `$request` (a `Response`
     * carries neither), or from `$method` and `$path` (a request path, not a
     * path template) when no request is given. The endpoint is recorded as
     * covered for any matched spec path, mirroring the Laravel adapter.
     *
     * @param string[] $extraSkipResponseCodes additional status-code regex
     *                                         patterns (without delimiters or anchors) to skip body validation
     *                                         for. When non-empty they are added to
     *                                         {@see self::openApiSkipResponseCodes()} in a one-off validator for
     *                                         this call only; an empty array reuses the cached validator
     *                                         unchanged.
     * @param null|OpenApiPathItem $target validate against this webhook or callback Path Item
     *                                     instead of the operation the path matches; without a
     *                                     request, `method:` alone is then enough
     */
    public function assertOpenApiResponse(
        Response $response,
        ?Request $request = null,
        ?string $method = null,
        ?string $path = null,
        array $extraSkipResponseCodes = [],
        ?OpenApiPathItem $target = null,
    ): void {
        if ($request === null) {
            if ($method === null || ($path === null && $target === null)) {
                CleanTraceAssert::fail($target === null
                    ? 'assertOpenApiResponse() needs the request, or both method: and path:.'
                    : 'assertOpenApiResponse() needs the request, or method:, to validate against a target.');
            }
            $request = Request::create($path ?? '/', $method);
        }
        $method = $this->resolveSymfonyHttpMethod($request);
        $requestPath = $request->getPathInfo();
        // Baseline fingerprints and the failure header name the target; the
        // reproduce command keeps the real URL.
        $path = $target?->address() ?? $requestPath;
        $specName = $this->resolveSymfonyOpenApiSpec();

        $content = $response->getContent();
        if ($content === false) {
            CleanTraceAssert::fail(
                'OpenAPI contract testing requires buffered responses, but Response::getContent() '
                . 'returned false (streamed response?).',
            );
        }

        $contentType = $response->headers->get('Content-Type') ?? '';

        // A one-off validator when per-call skip codes are present bypasses the
        // cached instance so test-local codes don't leak into later calls.
        $validator = $extraSkipResponseCodes === []
            ? $this->symfonyResponseValidator()
            : new OpenApiResponseValidator(
                strictRequiredTracker: StrictRequiredTracker::current(),
                maxErrors: ViolationBaselineCollector::uncap($this->openApiMaxErrors()),
                skipResponseCodes: array_merge($this->openApiSkipResponseCodes(), $extraSkipResponseCodes),
            );

        $header = sprintf('OpenAPI schema validation failed for %s %s (spec: %s)', $method->value, $path, $specName);
        $reproduceCommand = fn(): string => $this->symfonyReproduceCommand($request);
        $decodeFailureDemoted = false;
        $decodedBody = $this->extractOrRecordBaselineViolation(
            fn(): DecodedBody => $this->decodeOpenApiBody(fn(): DecodedBody => $this->extractSymfonyJsonBody($content, $contentType, 'Response'), $specName, $method->value, 'response.body', $header, $reproduceCommand),
            $specName,
            $method->value,
            $path,
            'response.body',
            $decodeFailureDemoted,
        );
        // Issue #779: the recorder cannot see the opaque body or the decode failure.
        if (!$decodedBody->present) {
            // Issue #779: the slot, not TrafficRecorder::current(), so a run that records
            // nothing never loads the recorder class (it showed in the peak-memory benchmark).
            RunState::slots()->traffic?->describeAbsentBody($decodedBody, $content !== '', $decodeFailureDemoted);
        }

        $result = $validator->validate(
            $specName,
            $method->value,
            $requestPath,
            $response->getStatusCode(),
            $decodedBody,
            $contentType !== '' ? $contentType : null,
            $response->headers->all(),
            $target,
        );

        // Coverage recording happens inside OpenApiResponseValidator
        // (issue #535); the adapter no longer records a second observation.

        $this->assertSymfonyOpenApiResult(
            $result,
            $specName,
            $method->value,
            $path,
            $header,
            $reproduceCommand,
            $decodeFailureDemoted ? 'response.body' : null,
        );
    }

    /**
     * Validate a Symfony `Request` against the OpenAPI spec (path / query /
     * header / cookie / security / body parameters).
     *
     * When `$responseStatusCode` is supplied and matches a configured
     * skip-request pattern AND the spec documents that status for the
     * operation, a request-validation failure is downgraded to Skipped — the
     * documented-4xx escape hatch that lets "send invalid input → assert 422"
     * tests keep passing. {@see self::assertOpenApiExchange()}
     * forwards the response status automatically.
     *
     * With a `$target`, the request is validated against that webhook or
     * callback Path Item instead of the operation its path matches.
     */
    public function assertOpenApiRequest(
        Request $request,
        ?int $responseStatusCode = null,
        ?OpenApiPathItem $target = null,
    ): void {
        $this->validateSymfonyOpenApiRequest($request, $responseStatusCode, $target);
    }

    /**
     * Validate both the request and the response of the last call made by a
     * Symfony test client (`KernelBrowser` / `HttpKernelBrowser`).
     *
     * The request is validated first so the documented-4xx downgrade can see
     * the response status, matching the ordering of the Laravel adapter's
     * auto-validate hook. Call `$client->request(...)` before this method —
     * otherwise the assertion fails with an actionable message rather than
     * surfacing a raw framework exception.
     *
     * @param string[] $extraSkipResponseCodes forwarded to
     *                                         {@see self::assertOpenApiResponse()}
     * @param null|OpenApiPathItem $target validate both sides against this webhook or callback Path Item
     */
    public function assertOpenApiExchange(
        HttpKernelBrowser $client,
        array $extraSkipResponseCodes = [],
        ?OpenApiPathItem $target = null,
    ): void {
        // getRequest() / getResponse() throw BadMethodCallException when no
        // request has been made yet. Convert it into a normal contract-test
        // failure so client misuse is reported the same way as every other
        // misuse in this trait (clean message, vendor frames stripped),
        // rather than leaking a vendor-framed PHPUnit error.
        try {
            $request = $client->getRequest();
            $response = $client->getResponse();
        } catch (BadMethodCallException $e) {
            CleanTraceAssert::fail(
                'assertOpenApiExchange() needs a completed request, but the test client '
                . 'has not made one yet. Call $client->request(...) before asserting. '
                . '(' . $e->getMessage() . ')',
            );
        }

        $this->assertOpenApiRequest($request, $response->getStatusCode(), $target);
        $this->assertOpenApiResponse($response, $request, extraSkipResponseCodes: $extraSkipResponseCodes, target: $target);
    }

    /**
     * User-overridable default spec name, consulted by
     * {@see OpenApiSpecResolver} when no `#[OpenApiSpec]` attribute is present.
     * Defaults to `spec.default` from gesso.php; override in a base test case to pin a spec
     * without an attribute on every class.
     */
    protected function openApiSpec(): string
    {
        return ValidationPolicyDefaults::defaultSpec();
    }

    /**
     * Maximum number of validation errors reported per request / response.
     * Defaults to `validation.max_errors` from gesso.php (or `max_errors`),
     * else 20. Override to widen or narrow the cap (0 = unlimited).
     */
    protected function openApiMaxErrors(): int
    {
        return ValidationPolicyDefaults::maxErrors();
    }

    /**
     * Status-code patterns whose response bodies are not validated. Override
     * to pin a per-suite set; the default follows `skip_response_codes` from
     * gesso.php, else nothing.
     *
     * @return string[]
     */
    protected function openApiSkipResponseCodes(): array
    {
        return ValidationPolicyDefaults::skipResponseCodes();
    }

    /**
     * Status-code patterns that downgrade a request-validation failure to
     * Skipped. Override to pin a per-suite set; the default follows
     * `skip_request_validation_response_codes` from gesso.php / the extension
     * parameter, else 422 and 400.
     *
     * @return string[]
     */
    protected function openApiSkipRequestValidationResponseCodes(): array
    {
        return ValidationPolicyDefaults::skipRequestValidationResponseCodes(
            OpenApiRequestValidator::DEFAULT_SKIP_REQUEST_VALIDATION_RESPONSE_CODES,
        );
    }

    /**
     * Bridges {@see OpenApiSpecResolver}'s final fallback layer to the
     * user-overridable {@see self::openApiSpec()} hook.
     */
    protected function openApiSpecFallback(): string
    {
        return $this->openApiSpec();
    }

    /** @param bool|string $dummyCredentials what stands in for credentials the request lacks; see {@see DummyCredentials::missing()} */
    private function validateSymfonyOpenApiRequest(
        Request $request,
        ?int $responseStatusCode,
        ?OpenApiPathItem $target = null,
        bool|string $dummyCredentials = false,
    ): void {
        $method = $this->resolveSymfonyHttpMethod($request);
        $requestPath = $request->getPathInfo();
        $path = $target?->address() ?? $requestPath;
        $specName = $this->resolveSymfonyOpenApiSpec();

        $contentType = $request->headers->get('Content-Type') ?? '';

        $header = sprintf('OpenAPI request validation failed for %s %s (spec: %s)', $method->value, $path, $specName);
        $reproduceCommand = fn(): string => $this->symfonyReproduceCommand($request);
        $decodeFailureDemoted = false;
        $decodedBody = $this->extractOrRecordBaselineViolation(
            fn(): DecodedBody => $this->decodeOpenApiBody(fn(): DecodedBody => $this->extractSymfonyRequestBody($request, $contentType), $specName, $method->value, 'request.body', $header, $reproduceCommand),
            $specName,
            $method->value,
            $path,
            'request.body',
            $decodeFailureDemoted,
        );
        // Issue #779: a demoted decode failure is not traffic to replay.
        if ($decodeFailureDemoted) {
            // Issue #779: the slot, not TrafficRecorder::current(), so a run that records
            // nothing never loads the recorder class (it showed in the peak-memory benchmark).
            RunState::slots()->traffic?->describeAbsentBody($decodedBody, true, true);
        }

        // The raw wire form, NOT Request::getQueryString(): Symfony's
        // normalization re-encodes and sorts pairs, which would corrupt the
        // literal delimiters non-exploded query styles split on.
        $rawQueryString = $request->server->get('QUERY_STRING');
        $rawQueryString = is_string($rawQueryString) && $rawQueryString !== '' ? $rawQueryString : null;

        // Arrays, not the bags: HeaderBag turns the `_` of a header name into `-`.
        $headers = $request->headers->all();
        $cookies = $request->cookies->all();
        $query = $request->query->all();
        DummyCredentials::fill(
            DummyCredentials::missing($dummyCredentials, $specName, $method->value, $requestPath, $headers, $cookies, $query),
            $headers,
            $cookies,
            $query,
        );

        $result = $this->symfonyRequestValidator()->validate(
            $specName,
            $method->value,
            $requestPath,
            $query,
            $headers,
            $decodedBody,
            $contentType !== '' ? $contentType : null,
            $cookies,
            $responseStatusCode,
            $rawQueryString,
            $target,
        );

        // Coverage recording happens inside OpenApiRequestValidator
        // (issue #535); the adapter no longer records a second observation.

        $this->assertSymfonyOpenApiResult(
            $result,
            $specName,
            $method->value,
            $path,
            $header,
            $reproduceCommand,
            $decodeFailureDemoted ? 'request.body' : null,
        );
    }

    private function resolveSymfonyHttpMethod(Request $request): HttpMethod
    {
        $method = HttpMethod::tryFrom(strtoupper($request->getMethod()));
        if ($method === null) {
            CleanTraceAssert::fail(sprintf(
                'Request uses unsupported HTTP method %s. Supported methods: %s.',
                var_export($request->getMethod(), true),
                HttpMethod::listOfValues(),
            ));
        }

        return $method;
    }

    private function symfonyReproduceCommand(Request $request): string
    {
        return $this->httpFoundationReproduceCommand($request);
    }

    private function resolveSymfonyOpenApiSpec(): string
    {
        $specName = $this->resolveOpenApiSpec();
        if ($specName === '') {
            CleanTraceAssert::fail(
                'No OpenAPI spec is configured for this test. Add #[OpenApiSpec(\'your-spec\')] to the '
                . 'test class or method, or override openApiSpec() to return the spec name.',
            );
        }

        return $specName;
    }

    private function symfonyResponseValidator(): OpenApiResponseValidator
    {
        return $this->cachedSymfonyResponseValidator ??= new OpenApiResponseValidator(
            strictRequiredTracker: StrictRequiredTracker::current(),
            maxErrors: ViolationBaselineCollector::uncap($this->openApiMaxErrors()),
            skipResponseCodes: $this->openApiSkipResponseCodes(),
        );
    }

    private function symfonyRequestValidator(): OpenApiRequestValidator
    {
        return $this->cachedSymfonyRequestValidator ??= new OpenApiRequestValidator(
            maxErrors: ViolationBaselineCollector::uncap($this->openApiMaxErrors()),
            skipRequestValidationResponseCodes: $this->openApiSkipRequestValidationResponseCodes(),
        );
    }

    /**
     * Share HttpFoundation extraction with the other framework adapter:
     * JSON retains object/array types and literal-null presence, form bodies
     * carry parsed fields or raw bytes, and opaque bodies carry presence only.
     * Keep JSON failures in this trait's assertion/baseline handling.
     */
    private function extractSymfonyRequestBody(Request $request, string $contentType): DecodedBody
    {
        try {
            return HttpFoundationBody::request($request, $contentType);
        } catch (JsonException $e) {
            CleanTraceAssert::fail(HttpFoundationBody::parseFailure($e, $contentType, 'Request'));
        }
    }

    /**
     * Decode JSON with type provenance via the shared HttpFoundation helper.
     * Literal null remains present; absent and non-JSON responses retain the
     * existing absent-envelope policy for content negotiation.
     *
     * @param string $subject either Request or Response, for JSON error prose
     */
    private function extractSymfonyJsonBody(string $content, string $contentType, string $subject): DecodedBody
    {
        try {
            return HttpFoundationBody::json($content, $contentType);
        } catch (JsonException $e) {
            CleanTraceAssert::fail(HttpFoundationBody::parseFailure($e, $contentType, $subject));
        }
    }

    /**
     * Frozen private name (docs/versioning.md); the body lives in
     * OpenApiAssertionCore::assertOpenApiResult().
     *
     * @param Closure(): string $reproduceCommand
     */
    private function assertSymfonyOpenApiResult(
        OpenApiValidationResult $result,
        string $specName,
        string $method,
        string $path,
        string $header,
        Closure $reproduceCommand,
        ?string $recordExcludeCategory = null,
    ): void {
        $this->assertOpenApiResult($result, $specName, $method, $path, $header, $reproduceCommand, $recordExcludeCategory);
    }
}
