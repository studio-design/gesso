<?php

declare(strict_types=1);

namespace Studio\Gesso\Psr7;

use const UPLOAD_ERR_OK;

use JsonException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;
use RuntimeException;
use Studio\Gesso\Baseline\ViolationFingerprint;
use Studio\Gesso\Coverage\OpenApiCoverageTracker;
use Studio\Gesso\Coverage\TestIndexTracker;
use Studio\Gesso\Coverage\TrafficRecorder;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\Internal\WireQueryParser;
use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\UploadedPart;
use Studio\Gesso\Validation\Strict\StrictRequiredTracker;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\DeferredBodyPresence;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Studio\Gesso\Validation\Support\ParameterStyleDeserializer;
use Studio\Gesso\Validation\Support\SequentialBodyDecoder;
use Studio\Gesso\Validation\Support\ValidationPolicyDefaults;
use Studio\Gesso\ValidationIssue;
use Throwable;

use function array_is_list;
use function array_merge;
use function array_values;
use function implode;
use function is_array;
use function sprintf;
use function trim;

/**
 * Framework-independent adapter for validating PSR-7 HTTP messages.
 *
 * Body streams are read only when they are seekable, with the original cursor
 * restored afterwards. Opaque request presence is inspected only when the
 * resolved contract requires it, and known sizes need no reads at all.
 */
final class OpenApiPsr7Validator
{
    private readonly OpenApiRequestValidator $requestValidator;
    private readonly OpenApiResponseValidator $responseValidator;
    private readonly ?TrafficRecorder $traffic;
    private readonly ?TestIndexTracker $testIndexTracker;

    /**
     * @param null|int $maxErrors errors reported per request/response (0 = unlimited); `null` reads `validation.max_errors`, else 20
     * @param null|string[] $skipResponseCodes `null` reads `validation.skip_response_codes`, else none
     * @param null|string[] $skipRequestValidationResponseCodes `null` reads `validation.skip_request_validation_response_codes`, else 422 and 400
     */
    public function __construct(
        private readonly string $specName,
        ?int $maxErrors = null,
        ?array $skipResponseCodes = null,
        ?array $skipRequestValidationResponseCodes = null,
    ) {
        $this->requestValidator = new OpenApiRequestValidator(
            maxErrors: $maxErrors,
            skipRequestValidationResponseCodes: $skipRequestValidationResponseCodes
                ?? ValidationPolicyDefaults::skipRequestValidationResponseCodes(
                    OpenApiRequestValidator::DEFAULT_SKIP_REQUEST_VALIDATION_RESPONSE_CODES,
                ),
        );
        $this->responseValidator = new OpenApiResponseValidator(
            strictRequiredTracker: StrictRequiredTracker::current(),
            maxErrors: $maxErrors,
            skipResponseCodes: $skipResponseCodes,
        );
        // Issue #779: the slot, not TrafficRecorder::current(), so a run that records
        // nothing never loads the recorder class (it showed in the peak-memory benchmark).
        $this->traffic = RunState::slots()->traffic;
        $this->testIndexTracker = RunState::slots()->testIndex;
    }

    /**
     * Validate a PSR-7 request. ServerRequestInterface supplies its parsed
     * query/cookie parameters; a client RequestInterface is parsed from the
     * URI query and Cookie header, as is a server request whose cookie
     * parameters are empty.
     *
     * With a `$target`, the request is validated against that webhook or
     * callback Path Item instead of the operation its path matches.
     */
    public function validateRequest(
        RequestInterface $request,
        ?int $responseStatusCode = null,
        ?OpenApiPathItem $target = null,
    ): OpenApiValidationResult {
        $method = $request->getMethod();
        $path = self::requestPath($request);
        $contentType = self::contentType($request);
        $decoded = $this->decodeRequestBody($request, $contentType);

        if ($request instanceof ServerRequestInterface) {
            /** @var array<string, mixed> $queryParams */
            $queryParams = $request->getQueryParams();
            /** @var array<string, mixed> $cookies */
            $cookies = $request->getCookieParams();
        } else {
            $queryParams = WireQueryParser::parse($request->getUri()->getQuery());
            $cookies = [];
        }
        // A server request built by hand (or by a factory that does not read
        // $_COOKIE) can carry its cookies only in the header.
        if ($cookies === []) {
            $cookies = ParameterStyleDeserializer::parseCookieHeader($request->getHeader('Cookie'));
        }

        $rawQueryString = $request->getUri()->getQuery();

        // validateWithoutRecording(): withAdapterErrors() below can promote
        // the outcome (a decode failure turns Skipped into Failure), so this
        // adapter owns the exchange's single coverage record and takes it
        // from the FINAL result (issue #535 review).
        $result = $this->requestValidator->validateWithoutRecording(
            $this->specName,
            $method,
            $path,
            $queryParams,
            $request->getHeaders(),
            $decoded['body'],
            $contentType,
            $cookies,
            $responseStatusCode,
            $rawQueryString === '' ? null : $rawQueryString,
            bodyDecodeFailed: $decoded['errors'] !== [],
            bodyPresence: $decoded['presence'] ?? null,
            target: $target,
        );

        $result = self::withAdapterErrors(
            $result,
            $decoded['errors'],
            'request.body',
            $method,
            statusCode: null,
            contentType: self::requestBodyIssueContentType($result),
        );

        if ($result->matchedPath() !== null) {
            OpenApiCoverageTracker::current()->recordRequestOn(
                $this->specName,
                $method,
                $result->matchedPath(),
                $result->isSkipped() ? $result->skipReason() : null,
            );
            // Issue #779: an undecodable body has no value to replay.
            if ($target === null && $decoded['errors'] === []) {
                $this->traffic?->request($this->specName, $method, $path, $queryParams, $rawQueryString === '' ? null : $rawQueryString, $request->getHeaders(), $cookies, $contentType, $responseStatusCode, $decoded['body'], $result->matchedPath(), $decoded['presence'] ?? null);
            }
        }

        return $result;
    }

    /**
     * Resolve the operation from a PSR-7 request and validate the response.
     */
    public function validateResponse(
        RequestInterface $request,
        ResponseInterface $response,
        ?OpenApiPathItem $target = null,
    ): OpenApiValidationResult {
        return $this->validateResponseForOperation(
            $request->getMethod(),
            self::requestPath($request),
            $response,
            $target,
        );
    }

    /**
     * Validate a response for an explicit OpenAPI operation address.
     */
    public function validateResponseForOperation(
        string $method,
        string $requestPath,
        ResponseInterface $response,
        ?OpenApiPathItem $target = null,
    ): OpenApiValidationResult {
        $contentType = self::contentType($response);
        $decoded = $this->decodeBody($response->getBody(), $contentType, 'Response');
        // validateWithoutRecording(): withAdapterErrors() below can promote
        // the outcome (a decode failure turns Skipped into Failure), so this
        // adapter owns the exchange's single coverage record and takes it
        // from the FINAL result (issue #535 review).
        $result = $this->responseValidator->validateWithoutRecording(
            $this->specName,
            $method,
            $requestPath,
            $response->getStatusCode(),
            $decoded['body'],
            $contentType,
            $response->getHeaders(),
            bodyDecodeFailed: $decoded['errors'] !== [],
            target: $target,
        );

        $result = self::withAdapterErrors(
            $result,
            $decoded['errors'],
            'response.body',
            $method,
            statusCode: $result->matchedStatusCode(),
            contentType: $result->matchedContentType(),
        );

        if ($result->matchedPath() !== null) {
            OpenApiCoverageTracker::current()->recordResponseOn(
                $this->specName,
                $method,
                $result->matchedPath(),
                $result->matchedStatusCode() ?? (string) $response->getStatusCode(),
                $result->matchedContentType(),
                schemaValidated: !$result->isSkipped(),
                skipReason: $result->skipReason(),
                violated: !$result->isValid(),
            );
            // Issue #1015: null unless the test index is on.
            if ($this->testIndexTracker !== null) {
                $this->testIndexTracker->recordResult($this->specName, $method, $result);
            }
            // Issue #779: an undecodable body has no value to replay.
            if ($target === null && $decoded['errors'] === []) {
                $this->traffic?->response($this->specName, $method, $requestPath, $response->getStatusCode(), $contentType, $response->getHeaders(), $decoded['body'], $result->matchedPath(), $this->opaqueBodyPresence($response->getBody(), $contentType, 'Response'));
            }
        }

        return $result;
    }

    /**
     * Validate both sides of one PSR-7 exchange against the request operation.
     */
    public function validateExchange(
        RequestInterface $request,
        ResponseInterface $response,
        ?OpenApiPathItem $target = null,
    ): OpenApiPsr7ValidationResult {
        return new OpenApiPsr7ValidationResult(
            $this->validateRequest($request, $response->getStatusCode(), $target),
            $this->validateResponse($request, $response, $target),
        );
    }

    /**
     * Prepend adapter-level body errors (unreadable/non-seekable stream, JSON
     * parse failure) to the validator result. Adapter errors are tagged with
     * the given body category (`request.body` / `response.body`) and the
     * synthetic `parse` keyword — the violation baseline uses it to keep a
     * decode failure distinct from a genuinely empty body and to identify
     * same-category sibling issues as placeholder artifacts. The validator's
     * structured issues are kept as-is, in the same order as `errors()`, so
     * `issues()` never degrades to `unknown` here.
     *
     * `$statusCode` / `$contentType` are the issue context for the adapter
     * entries and are side-specific: the caller passes the result's matched
     * values on the response side, and `statusCode: null` on the request side
     * — request issues never carry a status, and the result-level
     * matchedStatusCode of a downgraded (documented-4xx) request result is a
     * response spec key that must not leak into request issue context.
     *
     * @param list<string> $adapterErrors
     */
    private static function withAdapterErrors(
        OpenApiValidationResult $result,
        array $adapterErrors,
        string $category,
        string $method,
        ?string $statusCode,
        ?string $contentType,
    ): OpenApiValidationResult {
        if ($adapterErrors === []) {
            return $result;
        }

        $adapterIssues = [];
        foreach ($adapterErrors as $message) {
            $adapterIssues[] = new ValidationIssue(
                $category,
                $message,
                keyword: ViolationFingerprint::KEYWORD_PARSE,
                method: $method,
                path: $result->matchedPath(),
                statusCode: $statusCode,
                contentType: $contentType,
            );
        }

        return OpenApiValidationResult::failure(
            array_merge($adapterErrors, $result->errors()),
            $result->matchedPath(),
            $result->matchedStatusCode(),
            $result->matchedContentType(),
            array_merge($adapterIssues, $result->issues()),
            $result->isTruncated(),
            $result->specName(),
            $result->matchedMethod(),
        );
    }

    /**
     * Media-type key for a request-side adapter body issue. A failed request
     * result carries the resolved request media-type on its tagged
     * `request.body` issues — reuse theirs so the adapter entry and its
     * sibling body issues report the same key. A downgraded (documented-4xx)
     * request result is Skipped and has no issues; there the key resolved
     * before the downgrade is carried at result level instead. Null when
     * neither channel has one (no `requestBody` in the spec, success).
     */
    private static function requestBodyIssueContentType(OpenApiValidationResult $result): ?string
    {
        foreach ($result->issues() as $issue) {
            if ($issue->category === 'request.body') {
                return $issue->contentType;
            }
        }

        return $result->matchedContentType();
    }

    private static function requestPath(RequestInterface $request): string
    {
        $path = $request->getUri()->getPath();

        return $path === '' ? '/' : $path;
    }

    private static function contentType(RequestInterface|ResponseInterface $message): ?string
    {
        $contentType = trim($message->getHeaderLine('Content-Type'));

        return $contentType === '' ? null : $contentType;
    }

    /**
     * Map PSR-7 uploaded files onto the validator's {@see UploadedPart}
     * envelope, preserving the nesting of `files[0][avatar]`-style names.
     *
     * PSR-7 defines `UPLOAD_ERR_OK` as the only successful upload, so a part
     * carrying any other error (no file sent, size limit hit, partial write)
     * is dropped instead of mapped — the server never received a file, and a
     * failed upload must not satisfy a `required` part.
     *
     * @param array<array-key, mixed> $files
     *
     * @return array<array-key, mixed>
     */
    private static function uploadedParts(array $files): array
    {
        // A dropped element must not leave a hole: `files[0]` failing would
        // otherwise turn the remaining list into the map `{1: ...}`, which
        // reaches the schema as an object and fails `type: array` even though
        // a valid file is still there.
        $wasList = array_is_list($files);

        foreach ($files as $key => $file) {
            if ($file instanceof UploadedFileInterface) {
                if ($file->getError() !== UPLOAD_ERR_OK) {
                    unset($files[$key]);

                    continue;
                }

                $files[$key] = new UploadedPart($file->getClientMediaType(), $file->getClientFilename());
            } elseif (is_array($file)) {
                $files[$key] = self::uploadedParts($file);
            }
        }

        return $wasList ? array_values($files) : $files;
    }

    /**
     * @return array{content: null, errors: non-empty-list<string>}
     */
    private static function readFailure(string $subject, string $reason): array
    {
        return ['content' => null, 'errors' => [sprintf('%s %s.', $subject, $reason)]];
    }

    /**
     * Decode a request body, routing form media types to their parsed field
     * map so the validator can apply the media type's schema (issue #405).
     *
     * A `ServerRequestInterface` already carries the parsed fields and uploaded
     * files. For a client `RequestInterface` only the raw bytes exist: an
     * urlencoded payload is forwarded for the validator to parse, while a raw
     * multipart payload is left undecoded (the validator then reports a skip
     * rather than a silent pass).
     *
     * Opaque bodies carry a deferred presence probe, not a guessed absent
     * value. Only the core's required-body check and the traffic recorder
     * (when recording is on) may invoke that probe.
     *
     * @return array{body: DecodedBody, errors: list<string>, presence?: DeferredBodyPresence}
     */
    private function decodeRequestBody(RequestInterface $request, ?string $contentType): array
    {
        if (ContentTypeMatcher::isJsonOrUnspecified($contentType)) {
            return $this->decodeBody($request->getBody(), $contentType, 'Request');
        }
        $normalizedType = ContentTypeMatcher::normalizeMediaType($contentType ?? '');
        $isForm = FormBodyDecoder::isFormMediaType($normalizedType);

        // A sequential stream (OAS 3.2 itemSchema) is read raw below, like a form body.
        if (!$isForm && SequentialBodyDecoder::kind($normalizedType) === null) {
            return [
                'body' => DecodedBody::absent(),
                'presence' => new DeferredBodyPresence(function () use ($request): bool {
                    try {
                        if ($request instanceof ServerRequestInterface) {
                            $parsed = $request->getParsedBody();
                            // Objects establish opaque presence too. Form decoding
                            // below deliberately retains its array-only field-map policy.
                            if (($parsed !== null && $parsed !== []) || $request->getUploadedFiles() !== []) {
                                return true;
                            }
                        }

                        return $this->streamHasContent($request->getBody(), 'Request');
                    } catch (Throwable $e) {
                        throw new RuntimeException($e->getMessage(), previous: $e);
                    }
                }),
                'errors' => [],
            ];
        }

        if ($isForm && $request instanceof ServerRequestInterface) {
            /** @var mixed $parsed */
            $parsed = $request->getParsedBody();
            $uploaded = $request->getUploadedFiles();

            // Emptiness is judged before failed uploads are dropped: a request
            // whose only file failed to upload still went through the parsed
            // path, and must reach the schema as an empty field map (a loud
            // "required part missing") rather than fall through to the raw
            // body and be skipped.
            if ((is_array($parsed) && $parsed !== []) || $uploaded !== []) {
                return [
                    'body' => DecodedBody::present(array_merge(
                        is_array($parsed) ? $parsed : [],
                        self::uploadedParts($uploaded),
                    )),
                    'errors' => [],
                ];
            }
        }

        $read = $this->readBody($request->getBody(), 'Request');

        if ($read['errors'] !== []) {
            return ['body' => DecodedBody::absent(), 'errors' => $read['errors']];
        }

        if ($read['content'] === null || $read['content'] === '') {
            return ['body' => DecodedBody::absent(), 'errors' => []];
        }

        return ['body' => DecodedBody::present($read['content']), 'errors' => []];
    }

    /**
     * Read a body stream without disturbing the caller's cursor. `content` is
     * null when the stream is empty or could not be read; `errors` is
     * non-empty only in the latter case.
     *
     * @return array{content: null|string, errors: list<string>}
     */
    private function readBody(StreamInterface $stream, string $subject, bool $presenceOnly = false): array
    {
        $position = null;
        $content = null;
        $failure = null;

        try {
            if ($stream->getSize() === 0) {
                return ['content' => null, 'errors' => []];
            }

            if (!$stream->isReadable()) {
                return self::readFailure($subject, 'body stream is not readable');
            }

            if (!$stream->isSeekable()) {
                return self::readFailure(
                    $subject,
                    'body stream is not seekable; validation was refused to avoid consuming caller state',
                );
            }

            $position = $stream->tell();
            $stream->rewind();
            $content = $presenceOnly ? $stream->read(1) : $stream->getContents();
        } catch (Throwable $e) {
            $failure = self::readFailure($subject, 'body stream could not be read: ' . $e->getMessage());
        }

        // Restore outside `finally`: returning from one is deprecated in PHP 8.6.
        // A failed restore outranks a failed read, as the caller's cursor is lost.
        if ($position !== null) {
            try {
                $stream->seek($position);
            } catch (Throwable $e) {
                return self::readFailure($subject, 'body stream cursor could not be restored: ' . $e->getMessage());
            }
        }

        return $failure ?? ['content' => $content, 'errors' => []];
    }

    /** @throws RuntimeException when the stream cannot be read */
    private function streamHasContent(StreamInterface $stream, string $subject): bool
    {
        $size = $stream->getSize();
        if ($size !== null) {
            return $size > 0;
        }
        $read = $this->readBody($stream, $subject, presenceOnly: true);
        if ($read['errors'] !== []) {
            throw new RuntimeException(implode(' ', $read['errors']));
        }

        return $read['content'] !== null && $read['content'] !== '';
    }

    /**
     * Issue #779: a presence probe for an opaque response body, which
     * {@see self::decodeBody()} passes as absent. Built only as an argument of
     * `$this->traffic?->`, so a run that records nothing never builds it.
     */
    private function opaqueBodyPresence(StreamInterface $stream, ?string $contentType, string $subject): ?DeferredBodyPresence
    {
        $normalizedType = ContentTypeMatcher::normalizeMediaType($contentType ?? '');
        if (ContentTypeMatcher::isJsonOrUnspecified($contentType) || $normalizedType === FormBodyDecoder::URLENCODED || SequentialBodyDecoder::kind($normalizedType) !== null) {
            return null;
        }

        return new DeferredBodyPresence(function () use ($stream, $subject): bool {
            try {
                return $this->streamHasContent($stream, $subject);
            } catch (Throwable $e) {
                throw new RuntimeException($e->getMessage(), previous: $e);
            }
        });
    }

    /**
     * @return array{body: DecodedBody, errors: list<string>}
     */
    private function decodeBody(
        StreamInterface $stream,
        ?string $contentType,
        string $subject,
    ): array {
        // A raw urlencoded body or sequential stream is handed over as-is; the
        // response validator parses it (issues #488, #774). Request-side form
        // bodies never get here.
        $normalizedType = ContentTypeMatcher::normalizeMediaType($contentType ?? '');
        $isForm = $normalizedType === FormBodyDecoder::URLENCODED || SequentialBodyDecoder::kind($normalizedType) !== null;
        if (!$isForm && !ContentTypeMatcher::isJsonOrUnspecified($contentType)) {
            return ['body' => DecodedBody::absent(), 'errors' => []];
        }

        $read = $this->readBody($stream, $subject);

        if ($read['errors'] !== []) {
            return ['body' => DecodedBody::absent(), 'errors' => $read['errors']];
        }

        $content = $read['content'];

        // An empty urlencoded body is a form with no fields, not a missing
        // one, and an empty stream has no items; the schema decides.
        if ($isForm) {
            return ['body' => DecodedBody::present($content ?? ''), 'errors' => []];
        }

        if ($content === null || $content === '') {
            return ['body' => DecodedBody::absent(), 'errors' => []];
        }

        try {
            return ['body' => DecodedBody::decodeJson($content), 'errors' => []];
        } catch (JsonException $e) {
            return [
                'body' => DecodedBody::present($content),
                'errors' => [sprintf('%s body could not be parsed as JSON: %s', $subject, $e->getMessage())],
            ];
        }
    }
}
