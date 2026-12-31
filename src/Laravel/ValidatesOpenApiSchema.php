<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel;

use const E_USER_DEPRECATED;
use const FILTER_NULL_ON_FAILURE;
use const FILTER_VALIDATE_BOOLEAN;
use const STDERR;

use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Studio\Gesso\Attribute\SkipOpenApi;
use Studio\Gesso\Baseline\ViolationBaselineCollector;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Internal\FailureCatalogue;
use Studio\Gesso\Internal\OpenApiAssertionCore;
use Studio\Gesso\Internal\RejectionProbe;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\PHPUnit\CleanTraceAssert;
use Studio\Gesso\SkipOpenApiResolver;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiPathMatcher;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Symfony\HttpFoundationBody;
use Studio\Gesso\Validation\Request\AcknowledgedSecuritySchemes;
use Studio\Gesso\Validation\Request\SecuritySchemeIntrospector;
use Studio\Gesso\Validation\Strict\ConfigEnumParser;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\DiscriminatorEnforcement;
use Studio\Gesso\Validation\Support\HeaderNormalizer;
use Studio\Gesso\ValidationIssue;
use Studio\Gesso\ValidationOutput;
use Studio\Gesso\ValidationOutputFormat;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use WeakMap;

use function array_key_first;
use function array_merge;
use function filter_var;
use function function_exists;
use function fwrite;
use function get_debug_type;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function preg_replace;
use function sprintf;
use function strlen;
use function strtolower;
use function strtoupper;
use function trigger_error;
use function trim;
use function var_export;

trait ValidatesOpenApiSchema
{
    use OpenApiAssertionCore;
    use ResolvesOpenApiSpec;
    use SkipOpenApiResolver;

    // Fixed dummy token injected when auto_inject_dummy_credentials is enabled and
    // the endpoint spec requires bearerAuth but the test did not set one.
    // A fixed string is sufficient because the value is never evaluated by
    // anything downstream — the inject only silences the spec's security
    // check. Making it configurable is a deliberate separate discussion.
    private const DUMMY_BEARER_TOKEN = 'test-token';

    // Counterpart to DUMMY_BEARER_TOKEN for apiKey schemes injected via
    // auto_inject_dummy_credentials. The value avoids `=` and `;` so it is
    // safe in cookie / query / header contexts without escaping concerns.
    private const DUMMY_API_KEY_VALUE = 'test-api-key';

    /** @var null|WeakMap<TestResponse, array<string, true>> */
    private static ?WeakMap $validatedResponses = null;

    /**
     * Receives the warning emitted when a test marked #[SkipOpenApi] still
     * calls assertOpenApiResponse() explicitly. The explicit
     * assertion always runs regardless — this is an advisory nudge that the
     * two signals contradict each other.
     *
     * Defaults to writing to STDERR and emitting an E_USER_DEPRECATED via
     * trigger_error(). Tests can swap it to capture warnings in-memory.
     *
     * @var null|callable(string): void
     */
    private static $skipWarningHandler;

    /**
     * @internal Laravel dispatch snapshot; not a consumer extension point.
     *
     * @var null|WeakMap<Request, Request>
     */
    private ?WeakMap $requestsBeforeDispatch = null;

    /** @internal Per-test-case validator cache; PHPUnit builds a fresh TestCase per test method. */
    private ?OpenApiResponseValidator $responseValidator = null;

    /** @internal Per-test-case validator cache. */
    private ?OpenApiRequestValidator $requestValidator = null;

    /** @internal Per-test-case cache. */
    private ?SecuritySchemeIntrospector $securitySchemeIntrospector = null;

    // Per-request skip flags set by withoutRequestValidation() /
    // withoutResponseValidation() / withoutValidation(). Consumed (and reset)
    // on the next auto-assert attempt, so the flag covers exactly one HTTP
    // call. Instance-level because PHPUnit builds a fresh TestCase per
    // method — this gives us natural per-test isolation.
    private bool $skipNextRequestValidation = false;
    private bool $skipNextResponseValidation = false;

    // Per-request additional response-code skip patterns set by
    // skipResponseCode(). Merged with the config-level skip set when building
    // the validator, then consumed (reset) on the next auto-assert attempt.
    // Patterns are stored raw (without delimiters/anchors); the validator
    // anchors them when compiling.
    /** @var string[] */
    private array $skipNextResponseCodes = [];

    // Set by expectInvalidRequest() / expectInvalidResponse() and consumed on
    // the next HTTP call, like the skip flags.
    private bool $expectInvalidNextRequest = false;
    private bool $expectInvalidNextResponse = false;

    /**
     * @internal Issue #741: the raw dispatch method and path of the call in
     * flight, so a `#[SkipOpenApi]` skip of a method {@see HttpMethod} does
     * not list (`HEAD`, `OPTIONS`) can still be recorded under its operation.
     */
    private ?string $attributeSkipDispatchMethod = null;

    /** @internal See {@see self::$attributeSkipDispatchMethod}. */
    private ?string $attributeSkipDispatchPath = null;

    /**
     * @internal Set when the request hook noted a `#[SkipOpenApi]` skip, so
     * the response hook of the same dispatch does not note it again.
     */
    private bool $attributeSkipNoted = false;

    /** @internal The `warn` line of `laravel.require_skip_reason` prints once per test. */
    private bool $skipReasonWarned = false;

    /** @internal Set by withOpenApiTarget(), bound to the next request createTestRequest() builds. */
    private ?OpenApiPathItem $nextOpenApiTarget = null;

    /** @internal #743: the automatic request verdict of the call in flight, read by the rule-rejection check. */
    private ?OpenApiValidationResult $autoRequestResult = null;

    /**
     * @internal #743: the `warn` line of `laravel.rule_rejections` prints once per path, field and rule.
     *
     * @var array<string, true>
     */
    private array $ruleRejectionsWarned = [];

    /**
     * @internal Targets bound to the request they were set for, so a
     * followed redirect's own request never takes one, and a call that threw
     * before its response leaves none behind.
     *
     * @var null|WeakMap<Request, OpenApiPathItem>
     */
    private ?WeakMap $openApiTargetsByRequest = null;

    // While an expected-invalid side runs, assertLaravelOpenApiResult()
    // records the result here instead of asserting it.
    /** @var null|array{OpenApiValidationResult, string}|false */
    private null|array|false $invalidExpectation = null;

    /**
     * Public bridge for the Pest expectation `expect($response)->toMatchOpenApiResponse()`.
     * Forwards to {@see self::validateOpenApiResponse()}
     * so dedup, skip-codes merging, and coverage recording are shared verbatim
     * with PHPUnit usage. When `$spec` is non-null, pins this single assertion
     * to that spec via {@see OpenApiSpecResolver::withExplicitOpenApiSpec()}.
     *
     * @internal Pest plugin only — see src/Pest/Expectations.php.
     *
     * @param string[] $extraSkipResponseCodes
     */
    public function runOpenApiResponseAssertion(
        TestResponse $response,
        ?string $spec = null,
        ?HttpMethod $method = null,
        ?string $path = null,
        array $extraSkipResponseCodes = [],
    ): void {
        if ($spec === null) {
            $this->validateOpenApiResponse($response, $method, $path, $extraSkipResponseCodes);

            return;
        }

        // try/finally guards against the override leaking into the next
        // assertion if assertOpenApiResponse throws BEFORE
        // resolveOpenApiSpec consumes the override. The resolver also
        // self-clears on read, so the finally is a no-op on the success
        // path — it only matters when an early throw catches the override
        // mid-flight.
        $this->withExplicitOpenApiSpec($spec);

        try {
            $this->validateOpenApiResponse($response, $method, $path, $extraSkipResponseCodes);
        } finally {
            $this->withExplicitOpenApiSpec(null);
        }
    }

    /**
     * Public bridge for the Pest expectation `expect($request)->toMatchOpenApiRequest()`.
     * Always runs (bypasses the `auto_validate_request` config gate) because
     * the user explicitly opted in by writing the expectation. The
     * `#[SkipOpenApi]` attribute is NOT consulted here — the request side has
     * no auto-vs-explicit advisory pattern to mirror (unlike the response
     * side, where `assertOpenApiResponse()` warns when both
     * signals are present), so silence on the explicit request bridge is
     * the deliberate behaviour, not a bug.
     *
     * @internal Pest plugin only — see src/Pest/Expectations.php.
     */
    public function runOpenApiRequestAssertion(
        Request $request,
        ?string $spec = null,
        ?HttpMethod $method = null,
        ?string $path = null,
    ): void {
        // Coerce the HTTP method BEFORE setting the explicit spec override.
        // CleanTraceAssert::fail() throws AssertionFailedError, which a downstream test
        // can intentionally catch (`expect(static fn () => ...)->toThrow(...)`).
        // If the override were already set, the leak would carry into the
        // next assertion in the same test method — exactly the invariant
        // the resolver's single-shot consumption is meant to prevent.
        $resolvedMethod = $method ?? HttpMethod::tryFrom(strtoupper($request->getMethod()));
        if ($resolvedMethod === null) {
            CleanTraceAssert::fail(sprintf(
                'toMatchOpenApiRequest received a Request with unrecognised HTTP method %s. '
                . 'Supported methods: %s.',
                var_export($request->getMethod(), true),
                HttpMethod::listOfValues(),
            ));
        }

        if ($spec === null) {
            $this->runRequestAssertion($request, $resolvedMethod, $path, null);

            return;
        }

        // Same try/finally rationale as runOpenApiResponseAssertion above —
        // protects the override against an early throw in runRequestAssertion
        // (e.g. the failure for an empty spec name) that would otherwise
        // leak into the next assertion in the same test method.
        $this->withExplicitOpenApiSpec($spec);

        try {
            $this->runRequestAssertion($request, $resolvedMethod, $path, null);
        } finally {
            $this->withExplicitOpenApiSpec(null);
        }
    }

    /**
     * Laravel's `json()` with a pre-encoded body: `$json` is sent verbatim, so
     * bodies a PHP array cannot express (`{}` — an empty array encodes as
     * `[]`) reach the app and the validator as written. Defaults match
     * `json()` (`Content-Type` / `Accept: application/json`, `CONTENT_LENGTH`);
     * `$headers` overrides them. Goes through the same auto-assert /
     * auto-validate-request hook as every other Laravel HTTP helper.
     *
     * @param array<string, mixed> $headers
     */
    public function jsonRaw(string $method, string $uri, string $json, array $headers = []): TestResponse
    {
        $headers = array_merge([
            'CONTENT_LENGTH' => strlen($json),
            'CONTENT_TYPE' => 'application/json',
            'Accept' => 'application/json',
        ], $headers);

        return $this->call(
            $method,
            $uri,
            [],
            $this->prepareCookiesForJsonRequest(),
            [],
            $this->transformHeadersToServerVars($headers),
            $json,
        );
    }

    /**
     * Skips both request and response validation for the next HTTP call only.
     * The flag self-resets after one auto-assert attempt, so subsequent calls
     * are validated as usual.
     *
     * Scoped to auto-assert only — explicit calls to
     * assertOpenApiResponse() still run, matching the convention
     * already established by #[SkipOpenApi].
     */
    public function withoutValidation(): static
    {
        $this->skipNextRequestValidation = true;
        $this->skipNextResponseValidation = true;

        return $this;
    }

    /**
     * Skips request validation for the next HTTP call only. The flag
     * self-resets after one auto-validate-request attempt. Scoped to
     * auto-validate only — the request validator is otherwise only exercised
     * from user code (no explicit-assertion counterpart on the request side).
     */
    public function withoutRequestValidation(): static
    {
        $this->skipNextRequestValidation = true;

        return $this;
    }

    /**
     * Skips response validation for the next HTTP call only. The flag
     * self-resets after one auto-assert attempt.
     *
     * Scoped to auto-assert only, matching the convention established by
     * #[SkipOpenApi] and `withoutValidation()`.
     */
    public function withoutResponseValidation(): static
    {
        $this->skipNextResponseValidation = true;

        return $this;
    }

    /**
     * Validates the next HTTP call's request and response against a webhook
     * or callback Path Item instead of the operation the request path
     * matches. Both sides run whether or not `auto_validate_request` /
     * `auto_assert` is on; `withoutRequestValidation()` and
     * `withoutResponseValidation()` still drop a side. Applies to one call.
     */
    public function withOpenApiTarget(OpenApiPathItem $target): static
    {
        $this->nextOpenApiTarget = $target;

        return $this;
    }

    /**
     * Asserts that the next HTTP call's request violates the spec, and fails
     * the test when it matches. Runs whether or not `auto_validate_request`
     * is on, and ignores `skip_request_validation_response_codes`, so a
     * documented 4xx does not hide the violation.
     */
    public function expectInvalidRequest(): static
    {
        $this->expectInvalidNextRequest = true;

        return $this;
    }

    /**
     * Asserts that the next HTTP call's response violates the spec, and fails
     * the test when it matches or is skipped. Runs whether or not
     * `auto_assert` is on.
     */
    public function expectInvalidResponse(): static
    {
        $this->expectInvalidNextResponse = true;

        return $this;
    }

    /**
     * Adds one or more response status codes to skip for the next auto-assert
     * HTTP call only. Merged with the config-level `skip_response_codes` set,
     * then consumed (reset) after one call — matching the per-request
     * consumption model of withoutValidation().
     *
     * - int: exact match (anchored for exact match, so `500` matches only "500").
     * - string: regex pattern (anchored automatically).
     * - array: expanded one level; each element must be int or string.
     *   Nested arrays are rejected with a clear error message rather than a
     *   raw TypeError.
     *
     * Scoped to auto-assert only. Explicit calls to
     * assertOpenApiResponse() emit an advisory warning because
     * the per-request flag is silently ignored there.
     *
     * @param array<int|string>|int|string ...$codes
     *
     * @throws InvalidArgumentException when no codes are supplied, when an
     *                                  array argument is nested, or when an
     *                                  array element is not int|string.
     */
    public function skipResponseCode(array|int|string ...$codes): static
    {
        if ($codes === []) {
            throw new InvalidArgumentException(
                'skipResponseCode() requires at least one code.',
            );
        }

        $normalized = [];
        foreach ($codes as $index => $code) {
            if (is_array($code)) {
                foreach ($code as $innerIndex => $inner) {
                    if (!is_int($inner) && !is_string($inner)) {
                        throw new InvalidArgumentException(sprintf(
                            'skipResponseCode() array elements must be int or string; got %s at position [%d][%s]. '
                            . 'Nested arrays are not supported.',
                            get_debug_type($inner),
                            $index,
                            (string) $innerIndex,
                        ));
                    }
                    $normalized[] = self::normalizeSkipCode($inner);
                }
            } else {
                $normalized[] = self::normalizeSkipCode($code);
            }
        }

        if ($normalized === []) {
            throw new InvalidArgumentException(
                'skipResponseCode() requires at least one code, but all supplied arrays were empty.',
            );
        }

        foreach ($normalized as $code) {
            $this->skipNextResponseCodes[] = $code;
        }

        return $this;
    }

    /**
     * Validates the response against the spec. Method and path default to
     * the request Laravel dispatched.
     */
    public function assertOpenApiResponse(
        TestResponse $response,
        ?HttpMethod $method = null,
        ?string $path = null,
    ): void {
        $this->validateOpenApiResponse($response, $method, $path);
    }

    /**
     * Capture the immutable validation view immediately before Laravel sends
     * the request through middleware and the application kernel. Request,
     * file, query, cookie, server, and header bags are cloned by Symfony's
     * Request::__clone(), so later mutations cannot rewrite the wire input
     * that contract validation observes.
     *
     * @internal Laravel testing hook; not a consumer extension point.
     *
     * @param Request $symfonyRequest
     */
    protected function createTestRequest($symfonyRequest): Request
    {
        $request = parent::createTestRequest($symfonyRequest);

        $this->requestsBeforeDispatch ??= new WeakMap();
        $this->requestsBeforeDispatch[$request] = clone $request;

        if ($this->nextOpenApiTarget !== null) {
            $this->openApiTargetsByRequest ??= new WeakMap();
            $this->openApiTargetsByRequest[$request] = $this->nextOpenApiTarget;
            $this->nextOpenApiTarget = null;
        }

        return $request;
    }

    /**
     * Overrides Laravel's MakesHttpRequests::createTestResponse hook so every
     * HTTP test call runs schema validation when auto_assert is enabled.
     * When the library is used outside Laravel, this method is never called.
     *
     * Method and path are resolved from the Request passed in by Laravel
     * rather than from app('request'), so auto-assert stays independent of
     * container state and sees the exact values the framework dispatched.
     *
     * @param Response $response
     * @param null|Request $request
     */
    protected function createTestResponse($response, $request = null): TestResponse
    {
        $testResponse = parent::createTestResponse($response, $request);

        $validationRequest = $request !== null
            ? $this->takeRequestBeforeDispatch($request)
            : null;

        $method = $validationRequest !== null ? HttpMethod::tryFrom(strtoupper($validationRequest->getMethod())) : null;
        $path = $validationRequest?->getPathInfo();

        $target = null;
        if ($request !== null && $this->openApiTargetsByRequest !== null && isset($this->openApiTargetsByRequest[$request])) {
            $target = $this->openApiTargetsByRequest[$request];
            unset($this->openApiTargetsByRequest[$request]);
        }
        if ($target !== null) {
            $this->validateOpenApiTargetDispatch($testResponse, $validationRequest, $method, $response->getStatusCode(), $target);

            return $testResponse;
        }

        // Request-side runs first so that the skipNextRequestValidation flag is
        // consumed at the HTTP boundary before the response hook gets a chance
        // to (defensively) clear it. The response status is forwarded so the
        // request validator can apply the documented-4xx downgrade (issue #179).
        $this->attributeSkipNoted = false;
        $this->attributeSkipDispatchMethod = $validationRequest?->getMethod();
        $this->attributeSkipDispatchPath = $path;
        $this->autoRequestResult = null;

        try {
            $this->maybeAutoValidateOpenApiRequest($validationRequest, $method, $path, $response->getStatusCode());
            $this->maybeAutoAssertOpenApiSchema($testResponse, $method, $path);
            // After the response hook, so a failure here cannot leak its per-call flags.
            $this->reportRuleRejections($testResponse, $validationRequest);
        } finally {
            $this->attributeSkipDispatchMethod = null;
            $this->attributeSkipDispatchPath = null;
        }

        return $testResponse;
    }

    /**
     * Request-side counterpart to {@see self::maybeAutoAssertOpenApiSchema()}.
     * Invokes {@see OpenApiRequestValidator} against the Laravel-dispatched
     * Request when `auto_validate_request` is enabled, mirroring the
     * per-request opt-out (withoutRequestValidation / #[SkipOpenApi]) and
     * coverage-recording behavior already in place for responses.
     *
     * Auto-inject-dummy-bearer is a view-only rewrite: the Authorization
     * header is injected into the headers array we hand to the validator, not
     * into the Symfony Request itself. Laravel has already dispatched by the
     * time this method runs, so mutating the Request would be pointless — the
     * rewrite exists purely to keep the security check from false-failing on
     * tests that authenticate via actingAs() or middleware bypass.
     */
    protected function maybeAutoValidateOpenApiRequest(
        ?Request $request,
        ?HttpMethod $method = null,
        ?string $path = null,
        ?int $responseStatusCode = null,
    ): void {
        // Consume the per-request skip flag unconditionally at the HTTP call
        // boundary — see the analogous comment in maybeAutoAssertOpenApiSchema().
        $skipRequest = $this->skipNextRequestValidation;
        $this->skipNextRequestValidation = false;
        $expectInvalid = $this->expectInvalidNextRequest;
        $this->expectInvalidNextRequest = false;
        $dispatchMethod = $method?->value ?? self::unlistedDispatchMethod($request);

        if ($expectInvalid) {
            $this->assertInvalid('request', function () use ($request, $dispatchMethod, $path): void {
                if ($request !== null && $dispatchMethod !== null) {
                    $this->runRequestAssertionFor($request, $dispatchMethod, $path, null);
                }
            });

            return;
        }

        if (!$this->isAutoValidateRequestEnabled()) {
            return;
        }

        // A contract check's probe violates the request side on purpose.
        if ($skipRequest || RejectionProbe::inFlight()) {
            return;
        }

        // No request object, or a verb outside HttpMethod other than HEAD,
        // OPTIONS and TRACE → nothing meaningful to validate. Stay silent
        // rather than fabricating an error.
        if ($request === null || $dispatchMethod === null) {
            return;
        }

        $skipAttribute = $this->findSkipOpenApiAttribute();
        if ($skipAttribute !== null) {
            $this->attributeSkipNoted = true;
            $passed = false;

            try {
                $message = $this->noteSkippedByAttribute($skipAttribute, $method, $path);
                if ($message !== null) {
                    CleanTraceAssert::fail($message);
                }
                $passed = true;
            } finally {
                // A failure here (a missing reason, an invalid mode) means the
                // response hook that would consume these will not run.
                if (!$passed) {
                    $this->skipNextResponseValidation = false;
                    $this->skipNextResponseCodes = [];
                    $this->expectInvalidNextResponse = false;
                    $this->attributeSkipNoted = false;
                }
            }

            return;
        }

        $this->autoRequestResult = $this->runRequestAssertionFor($request, $dispatchMethod, $path, $responseStatusCode);
    }

    protected function maybeAutoAssertOpenApiSchema(
        TestResponse $response,
        ?HttpMethod $method = null,
        ?string $path = null,
    ): void {
        // Consume per-request skip flags unconditionally, so they track the
        // HTTP call boundary regardless of auto_assert state. Without this,
        // a flag set before an auto_assert=false call would silently leak
        // into the next call after auto_assert flips on.
        $skipResponse = $this->skipNextResponseValidation;
        $extraSkipCodes = $this->skipNextResponseCodes;
        $expectInvalid = $this->expectInvalidNextResponse;
        $attributeSkipNoted = $this->attributeSkipNoted;
        $this->skipNextRequestValidation = false;
        $this->skipNextResponseValidation = false;
        $this->skipNextResponseCodes = [];
        $this->expectInvalidNextRequest = false;
        $this->expectInvalidNextResponse = false;
        $this->attributeSkipNoted = false;

        if ($expectInvalid) {
            $this->assertInvalid('response', fn() => $this->validateOpenApiResponse($response, $method, $path, $extraSkipCodes));

            return;
        }

        if (!$this->isAutoAssertEnabled()) {
            return;
        }

        if ($skipResponse) {
            return;
        }

        // #[SkipOpenApi] opts the test out of auto-assert: no validation and
        // no coverage observation, only a skip record (issue #741) and the
        // `laravel.require_skip_reason` check. Explicit calls to
        // assertOpenApiResponse() still run but emit a warning.
        $skipAttribute = $this->findSkipOpenApiAttribute();
        if ($skipAttribute !== null) {
            $message = $attributeSkipNoted ? null : $this->noteSkippedByAttribute($skipAttribute, $method, $path);
            if ($message !== null) {
                CleanTraceAssert::fail($message);
            }

            return;
        }

        if (RejectionProbe::inFlight() && RejectionProbe::isUndocumented(
            $this->resolveOpenApiSpec(),
            $method !== null ? $method->value : app('request')->getMethod(),
            $path ?? app('request')->getPathInfo(),
            $response->getStatusCode(),
        )) {
            return;
        }

        $this->validateOpenApiResponse($response, $method, $path, $extraSkipCodes);
    }

    private static function isAlreadyValidated(TestResponse $response, string $signature): bool
    {
        return self::$validatedResponses !== null &&
            isset(self::$validatedResponses[$response][$signature]);
    }

    private static function markValidated(TestResponse $response, string $signature): void
    {
        self::$validatedResponses ??= new WeakMap();
        $signatures = self::$validatedResponses[$response] ?? [];
        $signatures[$signature] = true;
        self::$validatedResponses[$response] = $signatures;
    }

    private static function normalizeSkipCode(int|string $code): string
    {
        // Int codes are returned as a bare string so the existing
        // OpenApiResponseValidator::compileSkipPatterns() pipeline wraps them
        // in ^(?:...)$ for exact-match semantics. Strings are already regex.
        return is_int($code) ? (string) $code : $code;
    }

    /**
     * Treat a slot as populated only when it carries a non-empty string value,
     * matching {@see Validation\Request\SecurityValidator::checkApiKeySatisfied()}'s
     * "missing" definition.
     *
     * Symfony's HeaderBag exposes header values as `list<?string>` (array
     * branch); CookieBag and ParameterBag (query) expose plain strings (scalar
     * branch). The array branch peels the first element before applying the
     * same string check so all three bag shapes converge on the same
     * "absent vs populated" verdict.
     */
    private static function slotIsAlreadyPopulated(mixed $value): bool
    {
        $first = is_array($value) ? ($value[array_key_first($value) ?? ''] ?? null) : $value;

        return is_string($first) && $first !== '';
    }

    /**
     * @internal #886: the dispatch method when it is HEAD, OPTIONS or TRACE.
     * {@see HttpMethod} does not list them (its cases are the
     * `unsupported_method` probe candidates), so the hooks receive `null`;
     * the automatic request side validates them under this string. Other
     * unlisted verbs stay unvalidated.
     */
    private static function unlistedDispatchMethod(?Request $request): ?string
    {
        $method = $request?->getMethod();

        return in_array($method, ['HEAD', 'OPTIONS', 'TRACE'], true) ? $method : null;
    }

    /**
     * The dispatch {@see self::withOpenApiTarget()} named: an explicit
     * opt-in, so the `auto_*` switches and `#[SkipOpenApi]` do not gate it,
     * while the per-call flags still apply and are consumed here.
     *
     * @internal Laravel dispatch plumbing.
     */
    private function validateOpenApiTargetDispatch(
        TestResponse $response,
        ?Request $request,
        ?HttpMethod $method,
        int $statusCode,
        OpenApiPathItem $target,
    ): void {
        $skipRequest = $this->skipNextRequestValidation;
        $skipResponse = $this->skipNextResponseValidation;
        $extraSkipCodes = $this->skipNextResponseCodes;
        $expectInvalidRequest = $this->expectInvalidNextRequest;
        $expectInvalidResponse = $this->expectInvalidNextResponse;
        $this->skipNextRequestValidation = false;
        $this->skipNextResponseValidation = false;
        $this->skipNextResponseCodes = [];
        $this->expectInvalidNextRequest = false;
        $this->expectInvalidNextResponse = false;

        if ($request === null || $method === null) {
            CleanTraceAssert::fail(sprintf(
                'withOpenApiTarget() needs a dispatched request with one of the HTTP methods %s; got %s.',
                HttpMethod::listOfValues(),
                var_export($request?->getMethod(), true),
            ));
        }

        if ($expectInvalidRequest) {
            $this->assertInvalid('request', fn() => $this->runRequestAssertion($request, $method, null, null, $target));
        } elseif (!$skipRequest) {
            $this->runRequestAssertion($request, $method, null, $statusCode, $target);
        }

        if ($expectInvalidResponse) {
            $this->assertInvalid('response', fn() => $this->validateOpenApiResponse($response, $method, $request->getPathInfo(), $extraSkipCodes, $target));
        } elseif (!$skipResponse) {
            $this->validateOpenApiResponse($response, $method, $request->getPathInfo(), $extraSkipCodes, $target);
        }
    }

    /**
     * @param string[] $extraSkipResponseCodes Additional skip patterns for
     *                                         this call only; populated by maybeAutoAssertOpenApiSchema().
     *                                         Empty for explicit user calls.
     * @param null|OpenApiPathItem $target set by {@see self::withOpenApiTarget()}
     */
    private function validateOpenApiResponse(
        TestResponse $response,
        ?HttpMethod $method = null,
        ?string $path = null,
        array $extraSkipResponseCodes = [],
        ?OpenApiPathItem $target = null,
    ): void {
        $skipAttribute = $this->findSkipOpenApiAttribute();
        if ($skipAttribute !== null) {
            $this->emitSkipOpenApiWarning($skipAttribute);
        }

        // Pending per-request skip codes with no auto-assert in sight: the
        // user set skipResponseCode() but is calling explicit assert, which
        // ignores the flag by design. Warn and consume so the flag doesn't
        // leak into a later HTTP call and surprise the user.
        if ($extraSkipResponseCodes === [] && $this->skipNextResponseCodes !== []) {
            $this->emitSkipResponseCodeWarning();
            $this->skipNextResponseCodes = [];
        }

        $resolvedMethod = $method !== null ? $method->value : app('request')->getMethod();
        $resolvedPath = $path ?? app('request')->getPathInfo();
        // Baseline fingerprints and the failure header name the target; the
        // reproduce command keeps the real URL.
        $label = $target?->address() ?? $resolvedPath;

        $specName = $this->resolveOpenApiSpec();
        if ($specName === '') {
            CleanTraceAssert::fail(self::EMPTY_SPEC_MESSAGE);
        }

        // Idempotency key includes the spec so that validating the same
        // response against a different spec (or a different method/path on
        // the same spec) still runs — auto-assert's no-op only applies to
        // exact repeats.
        $signature = $specName . ':' . $resolvedMethod . ' ' . $label;

        if (self::isAlreadyValidated($response, $signature)) {
            return;
        }
        self::markValidated($response, $signature);

        $content = $response->getContent();
        if ($content === false) {
            CleanTraceAssert::fail('OpenAPI contract testing requires buffered responses, but getContent() returned false (streamed response?).');
        }

        $contentType = $response->headers->get('Content-Type', '');

        // One-off validator when per-request skip codes are present — bypasses
        // the per-instance cache so test-local codes don't pollute it.
        $validator = $extraSkipResponseCodes !== []
            ? $this->buildOneOffValidator($extraSkipResponseCodes)
            : $this->getOrCreateValidator();
        $header = "OpenAPI schema validation failed for {$resolvedMethod} {$label} (spec: {$specName})";
        $statusCode = $response->getStatusCode();
        $cause = $statusCode >= 500 ? $this->describeOpenApiApplicationException($response) : null;
        $reproduceCommand = fn(): string => $this->responseReproduceCommand($resolvedMethod, $resolvedPath);
        $decodeFailureDemoted = false;
        $decodedBody = $this->extractOrRecordBaselineViolation(
            fn(): DecodedBody => $this->decodeOpenApiBody(fn(): DecodedBody => $this->extractJsonBody($content, $contentType), $specName, $resolvedMethod, 'response.body', $header, $reproduceCommand, $cause),
            $specName,
            $resolvedMethod,
            $label,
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
            $resolvedMethod,
            $resolvedPath,
            $statusCode,
            $decodedBody,
            $contentType !== '' ? $contentType : null,
            // HeaderNormalizer is idempotent; HeaderBag's already-lower-cased
            // keys pass through unchanged.
            $response->headers->all(),
            $target,
        );

        // Coverage recording happens inside OpenApiResponseValidator
        // (issue #535); the adapter no longer records a second observation.
        // Under auto_assert this still means every Laravel HTTP call with a
        // matched path records coverage, because every call runs the validator.

        $this->assertLaravelOpenApiResult(
            $result,
            $specName,
            $resolvedMethod,
            $label,
            $header,
            $reproduceCommand,
            $decodeFailureDemoted ? 'response.body' : null,
            $cause,
        );
    }

    /**
     * What the application threw while handling the request, so a 5xx failure
     * leads to its cause.
     *
     * @internal message building for the response assertion.
     */
    private function describeOpenApiApplicationException(TestResponse $response): ?string
    {
        $exception = $response->baseResponse->exception ?? null;
        if (!$exception instanceof Throwable) {
            return null;
        }
        // Laravel's assertions print the message of the last reported exception
        // only; an unreported one may hold what the application keeps private.
        $message = $response->exceptions->last() === $exception ? $exception->getMessage() : '';

        return preg_replace('/\s+/', ' ', sprintf(
            'the application threw %s%s at %s:%d',
            get_debug_type($exception),
            $message === '' ? '' : ': ' . $message,
            $exception->getFile(),
            $exception->getLine(),
        ));
    }

    /**
     * @internal Laravel dispatch snapshot plumbing.
     */
    private function takeRequestBeforeDispatch(Request $request): Request
    {
        if ($this->requestsBeforeDispatch === null || !isset($this->requestsBeforeDispatch[$request])) {
            return $request;
        }

        $snapshot = $this->requestsBeforeDispatch[$request];
        unset($this->requestsBeforeDispatch[$request]);

        return $snapshot;
    }

    /**
     * Run request schema validation against a Request, recording coverage and
     * asserting the outcome. Callers gate on auto-validate config / skip
     * flags / `#[SkipOpenApi]` themselves; this method always runs.
     *
     * Shared implementation for the auto-validate hook and the explicit
     * `runOpenApiRequestAssertion()` public bridge.
     *
     * @param null|OpenApiPathItem $target set by {@see self::withOpenApiTarget()};
     *                                     dummy credentials are not injected for it
     */
    private function runRequestAssertion(
        Request $request,
        HttpMethod $method,
        ?string $path,
        ?int $responseStatusCode,
        ?OpenApiPathItem $target = null,
    ): void {
        $this->runRequestAssertionFor($request, $method->value, $path, $responseStatusCode, $target);
    }

    /**
     * @internal #886: the body of {@see self::runRequestAssertion()}, taking
     * the method as the string the core validator reads.
     *
     * @return null|OpenApiValidationResult null when the baseline replaced an
     *                                      undecodable body, so the verdict says nothing about it
     */
    private function runRequestAssertionFor(
        Request $request,
        string $resolvedMethod,
        ?string $path,
        ?int $responseStatusCode,
        ?OpenApiPathItem $target = null,
    ): ?OpenApiValidationResult {
        $specName = $this->resolveOpenApiSpec();
        if ($specName === '') {
            CleanTraceAssert::fail(self::EMPTY_SPEC_MESSAGE);
        }

        $resolvedPath = $path ?? $request->getPathInfo();
        $label = $target?->address() ?? $resolvedPath;

        /** @var array<string, mixed> $queryParams */
        $queryParams = $request->query->all();
        /** @var array<string, array<int, null|string>> $headers */
        $headers = $request->headers->all();
        /** @var array<string, mixed> $cookies */
        $cookies = TestCookieDecrypter::decrypt($request->cookies->all());
        $rawContentType = $request->headers->get('Content-Type');
        $contentType = is_string($rawContentType) ? $rawContentType : '';

        $header = "OpenAPI request validation failed for {$resolvedMethod} {$label} (spec: {$specName})";
        $reproduceCommand = fn(): string => $this->requestReproduceCommand($request);
        $decodeFailureDemoted = false;
        $body = $this->extractOrRecordBaselineViolation(
            fn(): DecodedBody => $this->decodeOpenApiBody(fn(): DecodedBody => $this->extractRequestBody($request, $contentType), $specName, $resolvedMethod, 'request.body', $header, $reproduceCommand),
            $specName,
            $resolvedMethod,
            $label,
            'request.body',
            $decodeFailureDemoted,
        );
        // Issue #779: a demoted decode failure is not traffic to replay.
        if ($decodeFailureDemoted) {
            // Issue #779: the slot, not TrafficRecorder::current(), so a run that records
            // nothing never loads the recorder class (it showed in the peak-memory benchmark).
            RunState::slots()->traffic?->describeAbsentBody($body, true, true);
        }

        $credentials = $target === null
            ? $this->resolveAutoInjectCredentials($specName, $resolvedMethod, $resolvedPath, $headers, $cookies, $queryParams)
            : [];
        foreach ($credentials as $credential) {
            if ($credential['kind'] === 'bearer') {
                // Lower-case the key so it round-trips through
                // HeaderNormalizer::normalize() the same way Symfony's
                // already-lowercased header bag does.
                $headers['authorization'] = ['Bearer ' . self::DUMMY_BEARER_TOKEN];

                continue;
            }

            $name = $credential['name'];
            switch ($credential['in']) {
                case 'header':
                    $headers[strtolower($name)] = [self::DUMMY_API_KEY_VALUE];

                    break;
                case 'cookie':
                    $cookies[$name] = self::DUMMY_API_KEY_VALUE;

                    break;
                case 'query':
                    $queryParams[$name] = self::DUMMY_API_KEY_VALUE;

                    break;
            }
        }

        // The raw wire form, NOT Request::getQueryString(): Symfony's
        // normalization re-encodes and sorts pairs, which would corrupt the
        // literal delimiters non-exploded query styles split on.
        $rawQueryString = $request->server->get('QUERY_STRING');
        $rawQueryString = is_string($rawQueryString) && $rawQueryString !== '' ? $rawQueryString : null;

        $validator = $this->getOrCreateRequestValidator();
        $result = $validator->validate(
            $specName,
            $resolvedMethod,
            $resolvedPath,
            $queryParams,
            $headers,
            $body,
            $contentType !== '' ? $contentType : null,
            $cookies,
            $responseStatusCode,
            $rawQueryString,
            $target,
        );

        // Coverage recording happens inside OpenApiRequestValidator
        // (issue #535); the adapter no longer records a second observation.

        $this->assertLaravelOpenApiResult(
            $result,
            $specName,
            $resolvedMethod,
            $label,
            $header,
            $reproduceCommand,
            $decodeFailureDemoted ? 'request.body' : null,
        );

        return $decodeFailureDemoted ? null : $result;
    }

    /**
     * A full curl line is only possible when the container still holds the
     * request that produced the response; the bound request is used only when
     * its identity matches the resolved method/path, so an explicit assert
     * against an unrelated response never renders a misleading command.
     */
    private function responseReproduceCommand(string $resolvedMethod, string $resolvedPath): string
    {
        if (function_exists('app') && app()->bound('request')) {
            $request = app('request');
            if (
                $request instanceof Request &&
                strtoupper($request->getMethod()) === $resolvedMethod &&
                $request->getPathInfo() === $resolvedPath
            ) {
                return $this->requestReproduceCommand($request);
            }
        }

        return CurlCommandFormatter::format($resolvedMethod, $resolvedPath, [], null, null);
    }

    private function requestReproduceCommand(Request $request): string
    {
        return $this->httpFoundationReproduceCommand($request);
    }

    private function getOrCreateRequestValidator(): OpenApiRequestValidator
    {
        $this->applyDiscriminatorEnforcementConfig();
        $this->applyAcknowledgedUnvalidatableSchemesConfig();

        return $this->requestValidator ??= new OpenApiRequestValidator(
            maxErrors: $this->resolveMaxErrors(),
            skipRequestValidationResponseCodes: $this->resolveSkipRequestValidationResponseCodes(),
        );
    }

    private function getSecuritySchemeIntrospector(): SecuritySchemeIntrospector
    {
        return $this->securitySchemeIntrospector ??= new SecuritySchemeIntrospector();
    }

    /**
     * Determine which dummy credentials to splice into the validator's view of
     * the request. Returns the list of inject targets the caller should write —
     * empty list means "leave everything as the test set it up".
     *
     * `laravel.auto_inject_dummy_credentials` accepts true to inject bearer +
     * every apiKey scheme (header / cookie / query), or 'bearer' to inject
     * bearer only.
     *
     * Precondition: callers must already have gated on
     * `auto_validate_request` being on. Without that gate this method would
     * load the spec even when request validation is disabled, which is both
     * wasteful and surfacing-time-dependent (the validator's error path is
     * what makes the swallow below safe).
     *
     * Errors walking the spec (unreadable file, no matching path, missing
     * operation) fall through as "do not inject" — the validator will surface
     * the real error. We stay silent here so a broken spec produces exactly
     * one failure, not a confusing cascade.
     *
     * Slots already populated by the test (Authorization header, named cookie,
     * named query / header param) are filtered out — the test's intent always
     * wins, even when the supplied value is malformed and would fail the
     * security check on its own. Empty-string and empty-array values count as
     * absent, mirroring {@see Validation\Request\SecurityValidator::checkApiKeySatisfied()}'s
     * own missing-value definition so the inject path and the validation path
     * agree on what "no credential" looks like.
     *
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $cookies
     * @param array<string, mixed> $queryParams
     *
     * @return list<array{kind: 'apiKey', in: 'cookie'|'header'|'query', name: string}|array{kind: 'bearer'}>
     */
    private function resolveAutoInjectCredentials(
        string $specName,
        string $method,
        string $path,
        array $headers,
        array $cookies,
        array $queryParams,
    ): array {
        $credentials = $this->autoInjectDummyCredentialsMode();

        if ($credentials === false) {
            return [];
        }

        try {
            $spec = OpenApiSpecLoader::load($specName);
        } catch (RuntimeException) {
            // OpenApiSpecLoader throws RuntimeException on unreadable files,
            // malformed JSON/YAML, unsupported extensions, etc. Swallow those
            // and decline to inject — the validator re-loads the same spec
            // immediately after and will surface the real error. Broader
            // Throwable (TypeError, AssertionError, ...) keeps bubbling so
            // programmer bugs are not silently downgraded to "missing auth".
            return [];
        }

        $paths = $spec['paths'] ?? null;
        if (!is_array($paths)) {
            return [];
        }

        $matchedOperation = $this->matchOperation(OpenApiSpecLoader::pathMatcher($specName), $paths, $method, $path)['operation'] ?? null;
        if ($matchedOperation === null) {
            return [];
        }

        $introspector = $this->getSecuritySchemeIntrospector();

        if ($credentials === true) {
            $candidates = $introspector->injectableCredentialsFor($spec, $matchedOperation);
        } else {
            $candidates = $introspector->endpointAcceptsBearer($spec, $matchedOperation)
                ? [['kind' => 'bearer']]
                : [];
        }

        if ($candidates === []) {
            return [];
        }

        $normalizedHeaders = HeaderNormalizer::normalize($headers);

        $filtered = [];
        foreach ($candidates as $candidate) {
            $existing = match ($candidate['kind']) {
                'bearer' => $normalizedHeaders['authorization'] ?? null,
                'apiKey' => match ($candidate['in']) {
                    'header' => $normalizedHeaders[strtolower($candidate['name'])] ?? null,
                    'cookie' => $cookies[$candidate['name']] ?? null,
                    'query' => $queryParams[$candidate['name']] ?? null,
                },
            };

            if (self::slotIsAlreadyPopulated($existing)) {
                continue;
            }

            $filtered[] = $candidate;
        }

        return $filtered;
    }

    /**
     * Locate the spec operation for (method, path) in a path map. Only
     * spec-declared paths are consulted; prefix stripping matches the
     * validator's behavior via OpenApiSpecLoader. Gesso itself looks loaded
     * specs up by name, which does not rebuild the matcher's cache key from
     * every path (issue #1010).
     *
     * @param array<string, mixed> $paths
     * @param array<string, list<string>> $serverBasePaths
     *
     * @return null|array{operation: array<string, mixed>, path: string} the operation and its path template
     */
    private function findOperationForRequest(array $paths, string $method, string $path, array $serverBasePaths): ?array
    {
        $specPaths = [];
        foreach ($paths as $specPath => $_definition) {
            if (is_string($specPath)) {
                $specPaths[] = $specPath;
            }
        }

        $matcher = OpenApiPathMatcher::shared(
            $specPaths,
            OpenApiSpecLoader::getStripPrefixes(),
            $serverBasePaths,
        );

        return $this->matchOperation($matcher, $paths, $method, $path);
    }

    /**
     * @internal Laravel dispatch plumbing.
     *
     * @param array<string, mixed> $paths
     *
     * @return null|array{operation: array<string, mixed>, path: string} the operation and its path template
     */
    private function matchOperation(OpenApiPathMatcher $matcher, array $paths, string $method, string $path): ?array
    {
        $matched = $matcher->matchOperation($path, $method, $paths)['path'] ?? null;
        if ($matched === null) {
            return null;
        }

        $pathSpec = $paths[$matched] ?? null;
        if (!is_array($pathSpec)) {
            return null;
        }

        $resolved = OpenApiOperationResolver::resolve($pathSpec, $method);
        $operation = $resolved['operation'];

        return $resolved['found'] && is_array($operation) ? ['operation' => $operation, 'path' => $matched] : null;
    }

    /**
     * Issue #741: one automatic validation `#[SkipOpenApi]` suppressed.
     * Checks the reason before touching any spec, so an empty spec name or a
     * broken spec cannot hide a missing one, then records the skip and
     * applies `laravel.require_skip_reason`.
     *
     * @internal Laravel dispatch plumbing.
     *
     * @return null|string the failure message in `fail` mode
     */
    private function noteSkippedByAttribute(SkipOpenApi $attribute, ?HttpMethod $method, ?string $path): ?string
    {
        $mode = $this->requireSkipReasonMode();
        $missing = trim($attribute->reason) === '';

        $this->recordAttributeSkip(
            $attribute->reason,
            $method?->value ?? $this->attributeSkipDispatchMethod,
            $path ?? $this->attributeSkipDispatchPath,
        );

        if (!$missing || $mode === 'off') {
            return null;
        }

        $test = static::class . '::' . $this->name(); // @phpstan-ignore method.notFound
        if ($mode === 'warn') {
            if (!$this->skipReasonWarned) {
                $this->skipReasonWarned = true;
                Diagnostics::stderr(sprintf(
                    "[Gesso] WARNING: %s %s is marked #[SkipOpenApi] without a reason. Add `reason:`; set laravel.require_skip_reason to `fail` to enforce it or `off` to silence this.\n",
                    FailureCatalogue::tag('GSO002'),
                    $test,
                ));
            }

            return null;
        }

        return sprintf(
            "%s %s is marked #[SkipOpenApi] without a reason.\n"
            . "Add one, e.g. #[SkipOpenApi(reason: 'OAuth callback, not in the spec')], or remove the attribute.\n"
            . '(laravel.require_skip_reason = fail)',
            FailureCatalogue::tag('GSO002'),
            $test,
        ) . (ValidationOutput::format() === ValidationOutputFormat::Agent ? "\nExplain: vendor/bin/gesso explain GSO002" : '');
    }

    /**
     * Best-effort: no spec name, or a spec that does not load, records
     * nothing and never fails the test. A call that matches no operation
     * goes to the spec's unmatched bucket.
     *
     * @internal Laravel dispatch plumbing.
     */
    private function recordAttributeSkip(string $reason, ?string $method, ?string $path): void
    {
        $specName = $this->resolveOpenApiSpec();
        if ($specName === '') {
            return;
        }

        try {
            $spec = OpenApiSpecLoader::load($specName);
        } catch (RuntimeException) {
            return;
        }

        $paths = $spec['paths'] ?? null;

        try {
            $matched = $method !== null && $path !== null && is_array($paths)
                ? $this->matchOperation(OpenApiSpecLoader::pathMatcher($specName), $paths, $method, $path)
                : null;
        } catch (InvalidArgumentException) {
            // A path template the matcher cannot compile. The validator
            // reports it when validation runs; a skip is only counted.
            $matched = null;
        }

        OpenApiCoverageTracker::current()->recordAttributeSkipOn($specName, $matched === null ? null : $method, $matched['path'] ?? null, $reason);
    }

    /**
     * `laravel.require_skip_reason`, normalised the way `gesso.php` is
     * (trimmed, lower-cased); anything else fails loudly.
     *
     * @internal Laravel config plumbing.
     *
     * @return 'fail'|'off'|'warn'
     */
    private function requireSkipReasonMode(): string
    {
        $raw = LaravelConfig::get('laravel.require_skip_reason', 'warn');
        $mode = is_string($raw) ? ConfigEnumParser::normalize($raw) : null;

        return match ($mode) {
            'off', 'warn', 'fail' => $mode,
            default => CleanTraceAssert::fail(sprintf(
                'gesso.laravel.require_skip_reason must be one of off, warn, fail, got %s.',
                var_export($raw, true),
            )),
        };
    }

    /**
     * Issue #743: a request the spec accepts but a Laravel rule with a schema
     * equivalent ({@see StructuralRules}) rejected is spec drift. Only a
     * `Success` request verdict counts: `Skipped` also reads as valid.
     *
     * @internal Laravel dispatch plumbing.
     */
    private function reportRuleRejections(TestResponse $response, ?Request $request): void
    {
        // Laravel's routing pipeline attaches the handled exception to an
        // Illuminate response; `??` keeps a plain Symfony response silent.
        $exception = $response->exception ?? null;
        if (!$exception instanceof ValidationException) {
            return;
        }
        $mode = $this->ruleRejectionsMode();
        if ($mode === 'off') {
            return;
        }
        if (!$this->isAutoValidateRequestEnabled()) {
            CleanTraceAssert::fail('gesso.laravel.rule_rejections needs gesso.laravel.auto_validate_request = true: the check reads the request verdict.');
        }
        $requestResult = $this->autoRequestResult;
        if ($request === null || $requestResult?->outcome() !== OpenApiValidationOutcome::Success) {
            return;
        }

        $specName = $this->resolveOpenApiSpec();
        $method = strtoupper($request->getMethod());
        $path = $requestResult->matchedPath() ?? $request->getPathInfo();
        /** @var array<string, mixed> $files */
        $files = $request->files->all();

        $messages = [];
        $issues = [];
        foreach ($exception->validator->failed() as $attribute => $rules) {
            $attribute = (string) $attribute;
            // An uploaded file's size is not a schema value; a list of files' count is.
            if (Arr::get($files, $attribute) instanceof UploadedFile) {
                continue;
            }
            $field = (string) preg_replace('/(?<=^|\.)\d+(?=\.|$)/', '*', $attribute);
            foreach ($rules as $rule => $parameters) {
                $keywords = StructuralRules::KEYWORDS[$rule] ?? null;
                if ($keywords === null) {
                    continue;
                }
                $keyword = Str::snake(Str::afterLast($rule, '\\'));
                $message = sprintf(
                    '%s: rejected by Laravel rule %s, but the request is valid against the spec. Schema keywords that can express it: %s.',
                    $attribute,
                    $parameters === [] ? $keyword : $keyword . ':' . implode(',', $parameters),
                    implode(', ', $keywords),
                );

                if ($mode === 'warn') {
                    $key = "{$method} {$path}\0{$field}\0{$keyword}";
                    if (!isset($this->ruleRejectionsWarned[$key])) {
                        $this->ruleRejectionsWarned[$key] = true;
                        Diagnostics::stderr(sprintf("[Gesso] WARNING: %s %s %s (spec: %s): %s\n", FailureCatalogue::tag('GSO117'), $method, $path, $specName, $message));
                    }

                    continue;
                }
                $messages[] = $message;
                $issues[] = new ValidationIssue('request.validation_rule', $message, keyword: $keyword, method: $method, path: $path, parameter: $field);
            }
        }

        if ($messages === []) {
            return;
        }
        $this->assertLaravelOpenApiResult(
            OpenApiValidationResult::failure($messages, $path, issues: $issues),
            $specName,
            $method,
            $path,
            "OpenAPI request for {$method} {$path} is valid against the spec but was rejected by Laravel validation (spec: {$specName})",
            fn(): string => $this->requestReproduceCommand($request),
        );
    }

    /**
     * `laravel.rule_rejections`, normalised like {@see self::requireSkipReasonMode()}.
     *
     * @internal Laravel config plumbing.
     *
     * @return 'fail'|'off'|'warn'
     */
    private function ruleRejectionsMode(): string
    {
        $raw = LaravelConfig::get('laravel.rule_rejections', 'off');
        $mode = is_string($raw) ? ConfigEnumParser::normalize($raw) : null;

        return match ($mode) {
            'off', 'warn', 'fail' => $mode,
            default => CleanTraceAssert::fail(sprintf(
                'gesso.laravel.rule_rejections must be one of off, warn, fail, got %s.',
                var_export($raw, true),
            )),
        };
    }

    private function getOrCreateValidator(): OpenApiResponseValidator
    {
        $this->applyDiscriminatorEnforcementConfig();

        return $this->responseValidator ??= new OpenApiResponseValidator(
            strictRequiredTracker: StrictRequiredTracker::current(),
            maxErrors: $this->resolveMaxErrors(),
            skipResponseCodes: $this->resolveSkipResponseCodes(),
        );
    }

    /**
     * @param string[] $extraSkipResponseCodes
     */
    private function buildOneOffValidator(array $extraSkipResponseCodes): OpenApiResponseValidator
    {
        $this->applyDiscriminatorEnforcementConfig();

        return new OpenApiResponseValidator(
            strictRequiredTracker: StrictRequiredTracker::current(),
            maxErrors: $this->resolveMaxErrors(),
            skipResponseCodes: array_merge(
                $this->resolveSkipResponseCodes(),
                $extraSkipResponseCodes,
            ),
        );
    }

    /**
     * Push the `enforce_discriminator` config flag (Issue #262, default on)
     * into the process-global {@see DiscriminatorEnforcement} gate the body
     * validators read at conversion time. Called from every validator-build
     * path so the current test's config is reflected even when the cached
     * validator instance is reused.
     */
    private function applyDiscriminatorEnforcementConfig(): void
    {
        DiscriminatorEnforcement::configure($this->resolveBoolConfig('validation.enforce_discriminator', true));
    }

    /**
     * Push the `acknowledged_unvalidatable_schemes` config list (issue #445)
     * into the process-global {@see AcknowledgedSecuritySchemes} registry the
     * security validator reads. Called from the request-validator build path
     * — the only path where security validation runs — so the current test's
     * config is reflected even when the cached validator instance is reused.
     */
    private function applyAcknowledgedUnvalidatableSchemesConfig(): void
    {
        AcknowledgedSecuritySchemes::configure($this->resolveAcknowledgedUnvalidatableSchemes());
    }

    /** @return list<string> */
    private function resolveAcknowledgedUnvalidatableSchemes(): array
    {
        return $this->resolveStringListConfig('validation.acknowledged_unvalidatable_schemes', [], 'security scheme name');
    }

    /**
     * Read a `gesso.$key` list of non-empty strings, failing loudly on any
     * other shape so a typo is not silently read as "nothing configured".
     *
     * @param list<string> $default
     * @param string $what singular noun for the error prose, e.g. "regex pattern"
     *
     * @return list<string>
     */
    private function resolveStringListConfig(string $key, array $default, string $what): array
    {
        $raw = LaravelConfig::get($key, $default);

        if (!is_array($raw)) {
            CleanTraceAssert::fail(sprintf(
                'gesso.%s must be an array of %ss, got %s: %s.',
                $key,
                $what,
                get_debug_type($raw),
                var_export($raw, true),
            ));
        }

        $values = [];
        foreach ($raw as $index => $value) {
            if (!is_string($value)) {
                CleanTraceAssert::fail(sprintf(
                    'gesso.%s[%s] must be a string %s, got %s.',
                    $key,
                    (string) $index,
                    $what,
                    get_debug_type($value),
                ));
            }
            if ($value === '') {
                CleanTraceAssert::fail(sprintf('gesso.%s[%s] must not be an empty string.', $key, (string) $index));
            }
            $values[] = $value;
        }

        return $values;
    }

    private function resolveMaxErrors(): int
    {
        // A baseline generation run (issue #402) lifts the cap: a truncated
        // error list would drop violations from the generated baseline. The
        // collector is installed before any validator is built on an instance.
        return ViolationBaselineCollector::uncap(LaravelConfig::maxErrors());
    }

    /** @return string[] */
    private function resolveSkipResponseCodes(): array
    {
        return $this->resolveStringListConfig(
            'validation.skip_response_codes',
            OpenApiResponseValidator::DEFAULT_SKIP_RESPONSE_CODES,
            'regex pattern',
        );
    }

    /** @return string[] */
    private function resolveSkipRequestValidationResponseCodes(): array
    {
        return $this->resolveStringListConfig(
            'validation.skip_request_validation_response_codes',
            OpenApiRequestValidator::DEFAULT_SKIP_REQUEST_VALIDATION_RESPONSE_CODES,
            'regex pattern',
        );
    }

    private function emitSkipOpenApiWarning(SkipOpenApi $attribute): void
    {
        $reason = $attribute->reason;
        $message = sprintf(
            '%s::%s is marked #[SkipOpenApi%s] but called assertOpenApiResponse() explicitly. '
            . 'The assertion will run. Remove the attribute or the explicit call to clarify intent.',
            static::class,
            $this->name(), // @phpstan-ignore method.notFound
            $reason !== '' ? sprintf('(reason: %s)', var_export($reason, true)) : '',
        );

        $this->dispatchSkipWarning($message);
    }

    private function emitSkipResponseCodeWarning(): void
    {
        $message = sprintf(
            '%s::%s set skipResponseCode() before calling assertOpenApiResponse() explicitly. '
            . 'Per-request skip codes apply only to auto-assert; the explicit assertion ignores them. '
            . 'Remove the skipResponseCode() call or rely on auto-assert to clarify intent.',
            static::class,
            $this->name(), // @phpstan-ignore method.notFound
        );

        $this->dispatchSkipWarning($message);
    }

    private function dispatchSkipWarning(string $message): void
    {
        $handler = self::$skipWarningHandler;
        if ($handler !== null) {
            $handler($message);

            return;
        }

        // STDERR guarantees the message body is visible in CI regardless of
        // PHPUnit's `displayDetailsOnTestsThatTriggerDeprecations` setting —
        // without it, the default config would only show a "1 deprecation"
        // tally and hide the actual contradictory-intent message.
        fwrite(STDERR, sprintf("\n[Gesso] %s\n", $message));
        // trigger_error still fires so PHPUnit counts the deprecation and
        // surfaces it in the run summary for downstream tools to detect.
        trigger_error($message, E_USER_DEPRECATED);
    }

    /**
     * Frozen private name (docs/versioning.md); the body lives in
     * OpenApiAssertionCore::assertOpenApiResult().
     *
     * @param Closure(): string $reproduceCommand
     */
    private function assertLaravelOpenApiResult(
        OpenApiValidationResult $result,
        string $specName,
        string $method,
        string $path,
        string $header,
        Closure $reproduceCommand,
        ?string $recordExcludeCategory = null,
        ?string $cause = null,
    ): void {
        if ($this->invalidExpectation !== null) {
            $this->invalidExpectation = [$result, "{$method} {$path} (spec: {$specName})"];

            return;
        }
        $this->assertOpenApiResult($result, $specName, $method, $path, $header, $reproduceCommand, $recordExcludeCategory, $cause);
    }

    /**
     * Runs one side's validation and asserts that it failed.
     *
     * @param 'request'|'response' $side
     */
    private function assertInvalid(string $side, Closure $validate): void
    {
        $this->invalidExpectation = false;

        try {
            $validate();
            $expectation = $this->invalidExpectation;
        } finally {
            $this->invalidExpectation = null;
        }

        $failure = null;
        if ($expectation === false) {
            $failure = sprintf('Expected the %s to violate the OpenAPI spec, but it was not validated.', $side);
        } elseif ($expectation[0]->isValid()) {
            [$result, $label] = $expectation;
            $failure = sprintf(
                'Expected the %s of %s to violate the OpenAPI spec, but it %s.',
                $side,
                $label,
                $result->isSkipped() ? 'was skipped: ' . $result->skipReason() : 'matched',
            );
        }
        if ($failure !== null) {
            CleanTraceAssert::fail(
                FailureCatalogue::tag('GSO003') . " {$failure}"
                . (ValidationOutput::format() === ValidationOutputFormat::Agent ? "\nExplain: vendor/bin/gesso explain GSO003" : ''),
            );
        }
        CleanTraceAssert::assertTrue(true, '');
    }

    private function isAutoAssertEnabled(): bool
    {
        return $this->resolveBoolConfig('laravel.auto_assert');
    }

    private function isAutoValidateRequestEnabled(): bool
    {
        return $this->resolveBoolConfig('laravel.auto_validate_request');
    }

    /** `'bearer'` injects HTTP Bearer only; `true` every inject-eligible scheme. */
    private function autoInjectDummyCredentialsMode(): bool|string
    {
        if (LaravelConfig::get('laravel.auto_inject_dummy_credentials') === 'bearer') {
            return 'bearer';
        }

        return $this->resolveBoolConfig('laravel.auto_inject_dummy_credentials');
    }

    /**
     * Three-way coercion for a config flag: real bool passes through, null
     * coerces to false, string passes through FILTER_VALIDATE_BOOLEAN so
     * `'auto_X' => env('X')` (strings like "true" / "1") works without an
     * explicit cast. Anything else raises a loud PHPUnit failure so a typo
     * is not silently read as "off".
     *
     * `$default` is returned when the key is entirely absent (most flags
     * default off, but `enforce_discriminator` defaults on — Issue #262); an
     * explicit `null` value still coerces to false.
     */
    private function resolveBoolConfig(string $key, bool $default = false): bool
    {
        $raw = LaravelConfig::get($key, $default);

        if ($raw === true) {
            return true;
        }
        if ($raw === false || $raw === null) {
            return false;
        }

        $parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed === null) {
            CleanTraceAssert::fail(sprintf(
                'gesso.%s must be a boolean (or a boolean-compatible value '
                . 'like "true"/"false"/"1"/"0"), got %s: %s.',
                $key,
                get_debug_type($raw),
                var_export($raw, true),
            ));
        }

        return $parsed;
    }

    /**
     * Share HttpFoundation extraction with the other framework adapter:
     * JSON retains object/array types and literal-null presence, form bodies
     * carry parsed fields or raw bytes, and opaque bodies carry presence only.
     * Keep JSON failures in this trait's assertion/baseline handling.
     */
    private function extractRequestBody(Request $request, string $contentType): DecodedBody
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
     */
    private function extractJsonBody(string $content, string $contentType): DecodedBody
    {
        try {
            return HttpFoundationBody::json($content, $contentType);
        } catch (JsonException $e) {
            CleanTraceAssert::fail(HttpFoundationBody::parseFailure($e, $contentType, 'Response'));
        }
    }
}
