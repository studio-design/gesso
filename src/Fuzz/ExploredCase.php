<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const PHP_INT_MAX;

use InvalidArgumentException;
use JsonException;
use LogicException;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Internal\RequestUriBuilder;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\FormBodyDecoder;

use function array_is_list;
use function array_map;
use function base64_encode;
use function get_object_vars;
use function http_build_query;
use function implode;
use function is_array;
use function is_object;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_replace;

/**
 * One generated request case produced by {@see OpenApiEndpointExplorer}.
 *
 * `body` is null when the operation declares no `requestBody` (or no media
 * type the explorer can synthesize; see explorer for the loud-failure cases).
 * `contentType` names the media type the body was generated for:
 * `application/json` unless the operation's only schema-carrying media type
 * is a `+json` one or `application/x-www-form-urlencoded`. Dispatchers send
 * {@see self::bodyAsString()} with `Content-Type: $case->contentType`.
 * `query`, `headers`, `cookies`, and `pathParams` are name → value maps, where
 * the `pathParams` keys are the placeholder *names* extracted from
 * `matchedPath` (e.g. `petId`), not positional. `matchedPath` is the spec
 * template with `{placeholders}` unsubstituted. Use {@see self::uri()} for a
 * concrete URI and {@see self::wireHeaders()} for the header values to send.
 *
 * The values are the generated (typed) values. A case built by the explorer
 * also carries the operation's parameter declarations and a
 * {@see QuerySyntax}, so `uri()` and `wireHeaders()` write each value in its
 * declared `style` / `explode`; a name without a declaration (a hand-built
 * case, a name the spec does not declare) is written as before: brackets via
 * `http_build_query` in the query, `rawurlencode` in the path.
 *
 * A dispatcher must forward `cookies` to its client's cookie bag — Laravel and
 * Symfony test clients take cookies as a separate `SymfonyRequest::create()`
 * argument, so a `Cookie:` request header alone never reaches
 * `$request->cookie(...)`. A dispatcher that drops them would make a
 * cookie-credential `ignored_auth` probe pass for the wrong reason. The
 * explorer fills `cookies` with what is sent, name → decoded value as a cookie
 * bag holds it; a client that takes a header sends {@see self::cookieHeader()}.
 */
final readonly class ExploredCase
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $pathParams
     *
     * @throws InvalidArgumentException when `matchedPath` is empty — the spec
     *                                  template is the only handle the caller
     *                                  has back to "which operation produced
     *                                  this case", so it must always be set.
     */
    public function __construct(
        public mixed $body,
        public array $query,
        public array $headers,
        public array $pathParams,
        public HttpMethod $method,
        public string $matchedPath,
        public ExplorationCaseKind $kind = ExplorationCaseKind::Valid,
        public ?string $targetKeyword = null,
        public ?string $targetPointer = null,
        /** @var list<int> */
        public array $expectedStatusClasses = [],
        public ?int $seed = null,
        public ?int $caseIndex = null,
        /** @var array<string, mixed> name → value; dispatchers must forward these to the client's cookie bag */
        public array $cookies = [],
        public string $contentType = 'application/json',
        /** @var list<array<string, mixed>> the operation's Parameter Objects; set by the explorer */
        private array $parameters = [],
        private QuerySyntax $querySyntax = QuerySyntax::OpenApi,
        /** The declared name of the parameter `targetPointer` leads into; null when it targets the body, and on a valid case. */
        public ?string $targetParameter = null,
    ) {
        if ($matchedPath === '') {
            throw new InvalidArgumentException(
                'ExploredCase requires a non-empty matchedPath; an empty template would prevent callers from '
                . 'constructing a request URI.',
            );
        }
    }

    public function withBody(mixed $body): self
    {
        return $this->copy($body, $this->query, $this->headers, $this->pathParams);
    }

    /** @param array<string, mixed> $query */
    public function withQuery(array $query): self
    {
        return $this->copy($this->body, $query, $this->headers, $this->pathParams);
    }

    /** @param array<string, mixed> $headers */
    public function withHeaders(array $headers): self
    {
        return $this->copy($this->body, $this->query, $headers, $this->pathParams);
    }

    /** @param array<string, mixed> $pathParams */
    public function withPathParams(array $pathParams): self
    {
        return $this->copy($this->body, $this->query, $this->headers, $pathParams);
    }

    /** @param array<string, mixed> $cookies */
    public function withCookies(array $cookies): self
    {
        return $this->copy($this->body, $this->query, $this->headers, $this->pathParams, $cookies);
    }

    /**
     * Convert a generated JSON object or array for array-typed HTTP helpers.
     *
     * Empty JSON objects become empty PHP arrays, so callers that must preserve
     * the distinction between `{}` and `[]` must use {@see self::bodyAsJson()}
     * for HTTP dispatch instead (including nested objects).
     *
     * @return null|array<array-key, mixed>
     *
     * @throws JsonException when the generated body cannot be encoded or decoded
     * @throws LogicException when the generated JSON body is a scalar
     */
    public function bodyAsArray(): ?array
    {
        if ($this->body === null) {
            return null;
        }

        $body = json_decode(json_encode($this->body, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($body)) {
            throw new LogicException(
                'ExploredCase::bodyAsArray() requires a JSON object or array body; encode the scalar body directly.',
            );
        }

        return $body;
    }

    /**
     * Encode the original generated value without changing JSON object/array
     * types. Pass this string as the client's raw request content.
     *
     * A null value encodes to the literal `null`, not an absent body. Dispatchers
     * sending a no-body operation or a missing-required-body probe must omit
     * the body separately; this accessor does not infer presence from a value.
     *
     * @throws JsonException when the body cannot be encoded
     */
    public function bodyAsJson(): string
    {
        return json_encode($this->body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Serialize the body for the wire in the media type `contentType` names:
     * JSON ({@see self::bodyAsJson()}) or, for
     * `application/x-www-form-urlencoded`, {@see self::bodyAsFormFields()}
     * through `http_build_query()`.
     *
     * @throws JsonException when a JSON body cannot be encoded
     * @throws LogicException for a media type this class cannot serialize, or a non-object form body
     */
    public function bodyAsString(): string
    {
        $mediaType = ContentTypeMatcher::normalizeMediaType($this->contentType);
        if ($mediaType === FormBodyDecoder::URLENCODED) {
            return http_build_query($this->bodyAsFormFields());
        }
        if (!ContentTypeMatcher::isJsonContentType($mediaType)) {
            throw new LogicException(sprintf('ExploredCase cannot serialize a body as %s.', $this->contentType));
        }

        return $this->bodyAsJson();
    }

    /**
     * The generated object as form fields, the way a client sends them:
     * scalars as strings (`true` / `false`, numbers verbatim), object-valued
     * properties JSON-encoded (the Encoding Object default for an object),
     * lists as lists of the same, and `null` dropped (an absent field).
     *
     * @return array<string, mixed>
     *
     * @throws JsonException when a field cannot be encoded
     * @throws LogicException when the body is not a JSON object
     */
    public function bodyAsFormFields(): array
    {
        // Read the original value tree: bodyAsArray() would turn `{}` into
        // `[]`, which a form then drops or encodes as a JSON array.
        $body = is_object($this->body) ? get_object_vars($this->body) : $this->body ?? [];
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            throw new LogicException('ExploredCase::bodyAsFormFields() requires a JSON object body.');
        }

        $fields = [];
        foreach ($body as $name => $value) {
            if ($value !== null) {
                $fields[(string) $name] = is_array($value) && array_is_list($value)
                    ? array_map(self::formValue(...), $value)
                    : self::formValue($value);
            }
        }

        return $fields;
    }

    /**
     * The `@internal` copy of this case with another method, keeping its
     * declarations and query syntax.
     *
     * @internal for the `unsupported_method` contract probe
     */
    public function withMethod(HttpMethod $method): self
    {
        return $this->copy($this->body, $this->query, $this->headers, $this->pathParams, method: $method);
    }

    /**
     * The request target: path parameters and query parameters written in
     * their declared `style` / `explode`, the query in the case's
     * {@see QuerySyntax}. With `QuerySyntax::OpenApi` (the core explorers'
     * default) this is the OAS Style Examples spelling, which PHP's query
     * parser reads only partly (`tags=a&tags=b` arrives as `"b"`); explore
     * with `QuerySyntax::Php` for a case dispatched into a PHP application.
     */
    public function uri(string $prefix = ''): string
    {
        return RequestUriBuilder::build($this->matchedPath, $this->pathParams, $this->query, $prefix, $this->parameters, $this->querySyntax === QuerySyntax::Php);
    }

    /**
     * The header values to send, each written in its `simple` style
     * (`X-Ids: 1,2`, `X-Color: R,100,G,200`). A header with nothing to send
     * is left out.
     *
     * @return array<string, string>
     */
    public function wireHeaders(): array
    {
        return RequestUriBuilder::headers($this->headers, $this->parameters);
    }

    public function replayToken(): string
    {
        return base64_encode((string) json_encode([
            'method' => $this->method->value,
            'path' => $this->matchedPath,
            'seed' => $this->seed,
            'case' => $this->caseIndex,
            'kind' => $this->kind->value,
            'keyword' => $this->targetKeyword,
            'pointer' => $this->targetPointer,
            'syntax' => $this->querySyntax->value,
        ]));
    }

    public function replaySnippet(string $specName): string
    {
        $syntax = $this->querySyntax === QuerySyntax::OpenApi ? '' : ', querySyntax: QuerySyntax::' . $this->querySyntax->name;
        if ($this->kind === ExplorationCaseKind::Invalid) {
            return sprintf(
                "OpenApiEndpointExplorer::exploreInvalid('%s', '%s', '%s', expectedStatusClasses: [%s], cases: %d, seed: %d%s)",
                $specName,
                $this->method->value,
                $this->matchedPath,
                implode(', ', $this->expectedStatusClasses),
                ($this->caseIndex ?? 0) + 1,
                $this->seed ?? 0,
                $syntax,
            );
        }

        return sprintf(
            "OpenApiEndpointExplorer::explore('%s', '%s', '%s', cases: %d, seed: %d%s)",
            $specName,
            $this->method->value,
            $this->matchedPath,
            ($this->caseIndex ?? 0) + 1,
            $this->seed ?? 0,
            $syntax,
        );
    }

    /**
     * A curl command that sends this case as {@see self::uri()} and
     * {@see self::wireHeaders()} do. Unless `$redactSensitiveHeaders` is
     * false, the value of every sensitive name (`token`, `password`, …) is
     * redacted before serialization, inside object and list values too —
     * in a form or JSON body as well; the case itself is not modified.
     */
    public function curlSnippet(string $baseUrl = '', bool $redactSensitiveHeaders = true): string
    {
        $case = $redactSensitiveHeaders
            ? $this->copy(
                // Wrapped in a list so a root object, list, or scalar body
                // goes through the same recursive rule as the parameters.
                CurlCommandFormatter::redactValues([$this->body])[0],
                CurlCommandFormatter::redactValues($this->query),
                CurlCommandFormatter::redactValues($this->headers),
                CurlCommandFormatter::redactValues($this->pathParams),
            )
            : $this;
        $headers = $case->wireHeaders();
        $body = null;
        if ($this->body !== null) {
            $headers['Content-Type'] = $this->contentType;
            // A form body percent-encodes the placeholder as the URI does.
            $body = str_replace('%3Credacted%3E', CurlCommandFormatter::REDACTED_PLACEHOLDER, $case->bodyAsString());
        }

        // The placeholder's own `<` `>` are percent-encoded in a URI.
        $uri = str_replace('%3Credacted%3E', CurlCommandFormatter::REDACTED_PLACEHOLDER, $case->uri($baseUrl));

        return CurlCommandFormatter::format(
            $this->method->value,
            $uri,
            $headers,
            $body,
            $body !== null ? $this->contentType : null,
            $redactSensitiveHeaders,
            $this->cookies === [] ? null : CookieWireCheck::curl($this, $this->parameters, $redactSensitiveHeaders),
            // Explicit replay exports are independent of the assertion budget.
            maxBytes: PHP_INT_MAX,
        );
    }

    /**
     * The `Cookie` header that sends {@see self::$cookies}: each value
     * percent-encoded, as PHP decodes `$_COOKIE`. For a client that takes a
     * header rather than a cookie map (PSR-7). `null` without cookies.
     */
    public function cookieHeader(): ?string
    {
        return CookieWireCheck::header($this->cookies);
    }

    /**
     * This case with `$cookies` as the cookies the explorer generated for
     * it: {@see self::curlSnippet()} shows a cookie only while it still has
     * its generated value, so one a hook adds or changes stays redacted.
     *
     * @internal for the explorer
     *
     * @param array<string, mixed> $cookies
     */
    public function withGeneratedCookies(array $cookies): self
    {
        $copy = $this->withCookies($cookies);
        CookieWireCheck::generated($copy, $cookies);

        return $copy;
    }

    /** One form field value: objects (and nested lists) as JSON, scalars as text. */
    private static function formValue(mixed $value): string
    {
        return is_array($value) || is_object($value)
            ? json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
            : (string) RequestUriBuilder::serialise($value);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $headers
     * @param array<string, mixed> $pathParams
     * @param null|array<string, mixed> $cookies null keeps the current cookies
     */
    private function copy(
        mixed $body,
        array $query,
        array $headers,
        array $pathParams,
        ?array $cookies = null,
        ?HttpMethod $method = null,
    ): self {
        $copy = new self(
            $body,
            $query,
            $headers,
            $pathParams,
            $method ?? $this->method,
            $this->matchedPath,
            $this->kind,
            $this->targetKeyword,
            $this->targetPointer,
            $this->expectedStatusClasses,
            $this->seed,
            $this->caseIndex,
            $cookies ?? $this->cookies,
            $this->contentType,
            $this->parameters,
            $this->querySyntax,
            $this->targetParameter,
        );
        if ($this->cookies !== []) {
            CookieWireCheck::carryGenerated($this, $copy);
        }

        return $copy;
    }
}
