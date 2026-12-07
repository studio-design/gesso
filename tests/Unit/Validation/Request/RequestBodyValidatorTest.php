<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Validation\Request;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\UploadedPart;
use Studio\Gesso\Validation\Request\RequestBodyValidationResult;
use Studio\Gesso\Validation\Request\RequestBodyValidator;
use Studio\Gesso\Validation\Support\SchemaValidatorRunner;

use function implode;

class RequestBodyValidatorTest extends TestCase
{
    private RequestBodyValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->validator = new RequestBodyValidator(new SchemaValidatorRunner(20));
    }

    #[Test]
    public function validate_returns_empty_when_operation_defines_no_body(): void
    {
        $result = $this->validator->validate(
            'spec',
            'GET',
            '/pets',
            [],
            DecodedBody::absent(),
            null,
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_flags_missing_required_body(): void
    {
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('Request body is empty', $result->errors[0]);
    }

    #[Test]
    public function validate_flags_missing_required_body_when_content_is_absent(): void
    {
        $operation = [
            'requestBody' => [
                'required' => true,
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            null,
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('Request body is empty', $result->errors[0]);
    }

    #[Test]
    public function validate_flags_missing_required_body_when_media_type_has_no_schema(): void
    {
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => [],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('Request body is empty', $result->errors[0]);
    }

    #[Test]
    public function validate_flags_present_literal_null_body_against_object_schema_when_optional(): void
    {
        // Issue #246 — the core silent-pass bug. A request body of the literal
        // JSON `null` against an OPTIONAL `type: object` body must NOT pass:
        // before the fix the validator read the decoded `null` as "no body"
        // and, because the body was optional, returned no errors — letting a
        // malformed `null` body slip through unchecked. A present DecodedBody
        // carrying `null` is now type-checked against the schema and fails loudly.
        $operation = [
            'requestBody' => [
                'required' => false,
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present(null),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertNotEmpty($result->errors);
        $this->assertStringContainsString('must match the type', $result->errors[0]);
    }

    #[Test]
    public function validate_flags_present_literal_null_body_against_object_schema_when_required(): void
    {
        // A present literal `null` against a REQUIRED object body fails with a
        // schema type error, not the "Request body is empty" message — the
        // body WAS present on the wire, it is simply the wrong type.
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present(null),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertNotEmpty($result->errors);
        $this->assertStringContainsString('must match the type', $result->errors[0]);
        $this->assertStringNotContainsString('Request body is empty', $result->errors[0]);
    }

    #[Test]
    public function validate_accepts_present_literal_null_body_against_oas_31_nullable_schema(): void
    {
        // OAS 3.1 `type: ["object", "null"]` explicitly permits a null body.
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => ['schema' => ['type' => ['object', 'null']]],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present(null),
            'application/json',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_accepts_present_literal_null_body_against_oas_30_nullable_schema(): void
    {
        // OAS 3.0 expresses a nullable body with `nullable: true`;
        // OpenApiSchemaConverter lowers it to a `["object", "null"]` type
        // array for Draft 07. A present literal `null` validates cleanly
        // against it — distinct conversion branch from the OAS 3.1 type-array
        // form covered above.
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object', 'nullable' => true]],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present(null),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_still_treats_absent_body_as_no_body(): void
    {
        // Regression guard for issue #246: an absent body (raw content was
        // empty) keeps the historical "no body" semantics — it is NOT
        // type-checked. An optional absent body still passes; only a present
        // DecodedBody carrying `null` is type-checked against the schema.
        $operation = [
            'requestBody' => [
                'required' => false,
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_flags_unknown_non_json_content_type(): void
    {
        $operation = [
            'requestBody' => [
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            'application/xml',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString("Content-Type 'application/xml' is not defined", $result->errors[0]);
    }

    #[Test]
    public function validate_flags_malformed_non_array_request_body(): void
    {
        $operation = ['requestBody' => 'oops'];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            null,
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString("Malformed 'requestBody'", $result->errors[0]);
    }

    #[Test]
    public function validate_flags_malformed_media_type_schema(): void
    {
        $operation = [
            'requestBody' => [
                'content' => [
                    'application/json' => ['schema' => 'not-an-array'],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            null,
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('.schema\'', $result->errors[0]);
        $this->assertStringContainsString('expected object, got string', $result->errors[0]);
    }

    #[Test]
    public function validate_flags_list_request_body(): void
    {
        // A `requestBody` written as a JSON list passes `is_array()` but is
        // not an object. The shared MalformedSpecNode guard surfaces it with
        // the same loud diagnostic as a scalar `requestBody` (issue #256).
        $operation = ['requestBody' => ['this should have been an object']];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            null,
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString("Malformed 'requestBody'", $result->errors[0]);
        $this->assertStringContainsString('expected object, got list', $result->errors[0]);
    }

    #[Test]
    public function validate_flags_list_media_type_schema(): void
    {
        // A `schema` written as a JSON list is malformed the same way — a
        // list is not a JSON Schema object (issue #256).
        $operation = [
            'requestBody' => [
                'content' => [
                    'application/json' => ['schema' => ['this should have been an object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            null,
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('.schema\'', $result->errors[0]);
        $this->assertStringContainsString('expected object, got list', $result->errors[0]);
    }

    #[Test]
    public function validate_validates_json_body_against_schema(): void
    {
        $operation = [
            'requestBody' => [
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => ['name' => ['type' => 'string']],
                            'required' => ['name'],
                        ],
                    ],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present(['name' => 'Fido']),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_carries_structured_violations_aligned_with_errors(): void
    {
        // Issue #282 stage 2: schema errors keep their structured twin so the
        // orchestrator can attach instancePath/keyword to request.body issues.
        $operation = [
            'requestBody' => [
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => ['name' => ['type' => 'string']],
                            'required' => ['name', 'age'],
                        ],
                    ],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present(['name' => 42]),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(2, $result->errors);
        $this->assertCount(2, $result->violations);
        foreach ($result->violations as $index => $violation) {
            $this->assertSame(
                "[{$violation->displayPath()}] {$violation->message}",
                $result->errors[$index],
            );
            $this->assertNotNull($violation->keyword);
        }
    }

    #[Test]
    public function validate_reports_no_violations_for_non_schema_errors(): void
    {
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::absent(),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertNotSame([], $result->errors);
        $this->assertSame([], $result->violations);
    }

    #[Test]
    public function validate_accepts_empty_object_body_against_type_object(): void
    {
        // PHP's `json_decode('{}', true) === []` — the Laravel adapter's
        // associative-array decoding loses the {} vs [] distinction. Without
        // schema-aware coercion the validator would reject `[]` against
        // `type: object`. Pin the fix so empty-{} request bodies validate,
        // matching the response-side coercion (issue #217).
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/p',
            $operation,
            DecodedBody::present([]),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_accepts_empty_object_body_against_oas_31_nullable_object(): void
    {
        // Coercion fires on the OAS 3.1 type-array form too: `type: ["object", "null"]`.
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => ['schema' => ['type' => ['object', 'null']]],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/p',
            $operation,
            DecodedBody::present([]),
            'application/json',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_does_not_coerce_empty_array_when_schema_has_no_explicit_type(): void
    {
        // A schema that only declares `properties` (no `type`) is common in
        // third-party specs. `schemaAcceptsObject` returns false for this
        // shape — pin so a future "infer object from properties" change
        // doesn't silently start coercing array bodies.
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'properties' => ['id' => ['type' => 'integer']],
                        ],
                    ],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/p',
            $operation,
            DecodedBody::present([]),
            'application/json',
            OpenApiVersion::V3_0,
        );

        // No error AND no coercion fired — the property bag is permissive
        // so empty input passes for either array or object interpretation.
        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_does_not_coerce_empty_array_for_oneof_with_object_branch(): void
    {
        // `oneOf: [{type: object, required: [foo]}]` with body `[]`. Composition
        // keywords are NOT walked by `schemaAcceptsObject` — by design — so the
        // body is validated as a JSON array against the oneOf and fails. Pin
        // the design choice so a future "let's walk oneOf" change is forced
        // through review.
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'oneOf' => [
                                ['type' => 'object', 'required' => ['foo'], 'properties' => ['foo' => ['type' => 'string']]],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/p',
            $operation,
            DecodedBody::present([]),
            'application/json',
            OpenApiVersion::V3_0,
        );

        // Coercion did NOT fire — body remained a JSON array, oneOf reported
        // an array-vs-object type mismatch. Assert on message shape, not just
        // non-empty errors: if a future change made the gate walk oneOf and
        // coerce, the body would be stdClass and the failure would shift to
        // a `required` (missing foo) error instead of a type-mismatch error.
        // The substring "must match the type" only appears in the pre-coercion
        // world; the post-coercion world would say "required properties".
        $this->assertNotEmpty($result->errors);
        $this->assertStringContainsString('must match the type', $result->errors[0]);
    }

    #[Test]
    public function validate_does_not_coerce_empty_array_when_schema_is_array_type(): void
    {
        // Coercion must NOT fire when the schema actually wants an array —
        // an empty array is a legitimate value for `type: array` (with no
        // minItems constraint).
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => ['type' => 'array', 'items' => ['type' => 'string']],
                    ],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/p',
            $operation,
            DecodedBody::present([]),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_still_flags_missing_required_property_after_empty_object_coercion(): void
    {
        // Pin: the `[] -> stdClass` coercion must NOT mask missing-required-
        // property errors. An empty `{}` body against `{type: object,
        // required: [foo]}` is still a contract violation; the coercion only
        // fixes the {} vs [] shape ambiguity, it does not satisfy `required`.
        // Without this pin, a future refactor that moved the coercion past
        // the schema check or fed opis a permissive schema could silently
        // accept an empty body that omits required fields — exactly the
        // silent-pass class this library exists to surface.
        $operation = [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => [
                            'type' => 'object',
                            'properties' => ['foo' => ['type' => 'string']],
                            'required' => ['foo'],
                        ],
                    ],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/p',
            $operation,
            DecodedBody::present([]),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertNotEmpty($result->errors);
        $this->assertStringContainsString('required properties (foo)', $result->errors[0]);
    }

    #[Test]
    public function validate_accepts_empty_object_body_when_request_body_is_optional(): void
    {
        // Request-side-specific invariant: the coercion fires regardless of
        // `required: true|false` because an empty `{}` body arrives as PHP
        // `[]`, not as an absent body — only an absent body short-circuits the
        // `required` branch. A future refactor that moved the optional-body
        // fast-path to also match `[]` would silently skip the coercion gate;
        // this test pins the current behaviour.
        $operation = [
            'requestBody' => [
                'required' => false,
                'content' => [
                    'application/json' => ['schema' => ['type' => 'object']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/p',
            $operation,
            DecodedBody::present([]),
            'application/json',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_skips_non_json_content_type_when_spec_entry_has_a_schema(): void
    {
        // Issue #254: the request Content-Type is a non-JSON media type that
        // matches a spec media-type key, and that key declares a `schema`.
        // OpenAPI permits a schema on any media type, but this engine only
        // evaluates JSON Schema — the body cannot be checked. The validator
        // must surface a skip (empty errors + non-null skipReason) so the
        // unvalidated body is not recorded as a clean pass.
        $operation = [
            'requestBody' => [
                'content' => [
                    'text/plain' => ['schema' => ['type' => 'string']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present('raw pet body'),
            'text/plain; charset=utf-8',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('text/plain', $result->skipReason);
        $this->assertStringContainsString('JSON Schema engine only', $result->skipReason);
    }

    #[Test]
    public function validate_does_not_skip_non_json_content_type_without_a_schema(): void
    {
        // A non-JSON media type with NO `schema` has nothing to validate —
        // it stays silently successful (no errors, no skipReason), so it is
        // not noisily surfaced in coverage as an unvalidated endpoint.
        $operation = [
            'requestBody' => [
                'content' => [
                    'text/plain' => [],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present('raw pet body'),
            'text/plain',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    public function validate_skips_non_json_content_type_matched_via_wildcard_range_with_a_schema(): void
    {
        // Issue #254 skip detection keys off `findContentTypeKey()`, which
        // also matches `<type>/*` ranges. A non-JSON Content-Type that
        // matches a wildcard spec key declaring a `schema` must skip too —
        // not just exact-key matches.
        $operation = [
            'requestBody' => [
                'content' => [
                    'application/*' => ['schema' => ['type' => 'string']],
                ],
            ],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/blob',
            $operation,
            DecodedBody::present('binary-ish blob'),
            'application/octet-stream',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('application/*', $result->skipReason);
    }

    #[Test]
    public function result_rejects_a_skip_reason_alongside_errors(): void
    {
        // A skip means the body was deliberately not checked — that is
        // mutually exclusive with reporting errors. The DTO guard makes the
        // contradictory state unconstructable so a future producer bug fails
        // loudly instead of silently miscounting an errored body as a skip.
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot also carry errors');

        new RequestBodyValidationResult(['some error'], 'a skip reason');
    }

    #[Test]
    public function validate_checks_a_form_urlencoded_body_against_its_schema(): void
    {
        // Issue #405: form bodies are no longer presence-only. Values arrive
        // as strings and are coerced to the declared types before the schema
        // runs, exactly as query parameters are.
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            self::formOperation(),
            DecodedBody::present(['name' => 'Fido', 'age' => '3']),
            'application/x-www-form-urlencoded',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
        $this->assertSame('application/x-www-form-urlencoded', $result->matchedContentType);
    }

    #[Test]
    public function validate_reports_a_form_urlencoded_type_violation(): void
    {
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            self::formOperation(),
            DecodedBody::present(['name' => 'Fido', 'age' => 'three']),
            'application/x-www-form-urlencoded; charset=utf-8',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('/age', $result->errors[0]);
        $this->assertCount(1, $result->violations);
        $this->assertSame('/age', $result->violations[0]->instancePath);
    }

    #[Test]
    public function validate_reports_a_missing_required_form_field(): void
    {
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            self::formOperation(),
            DecodedBody::present(['age' => '3']),
            'application/x-www-form-urlencoded',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('name', $result->errors[0]);
    }

    #[Test]
    public function validate_parses_a_raw_urlencoded_body(): void
    {
        // Adapters without a parsed bag (a client PSR-7 request) hand over the
        // raw bytes; the validator parses them rather than skipping.
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            self::formOperation(),
            DecodedBody::present('name=Fido&age=notanumber'),
            'application/x-www-form-urlencoded',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('/age', $result->errors[0]);
    }

    #[Test]
    public function validate_accepts_a_multipart_file_part_for_a_required_binary_property(): void
    {
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            self::multipartOperation(),
            DecodedBody::present(['avatar' => new UploadedPart('image/png', 'avatar.png')]),
            'multipart/form-data; boundary=----x',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
        $this->assertSame('multipart/form-data', $result->matchedContentType);
    }

    #[Test]
    public function validate_reports_a_missing_required_multipart_part(): void
    {
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            self::multipartOperation(),
            DecodedBody::present(['note' => 'no file here']),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('avatar', $result->errors[0]);
    }

    #[Test]
    public function validate_rejects_a_part_content_type_the_encoding_object_forbids(): void
    {
        // The bytes of a binary part are never read, but the part's declared
        // Content-Type is a contract the encoding object can pin.
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            self::multipartOperation(),
            DecodedBody::present(['avatar' => new UploadedPart('application/pdf', 'avatar.pdf')]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('application/pdf', $result->errors[0]);
        $this->assertStringContainsString('image/*', $result->errors[0]);
    }

    #[Test]
    public function validate_applies_a_subschema_to_a_json_part(): void
    {
        // league/openapi-psr7-validator#234: a JSON part declared through
        // encoding.contentType is decoded before its subschema is applied.
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            self::multipartOperation(),
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'meta' => '{"label": 7}',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('/meta/label', $result->errors[0]);
    }

    #[Test]
    public function validate_reports_a_json_part_that_does_not_parse(): void
    {
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            self::multipartOperation(),
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'meta' => '{not json',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertNotEmpty($result->errors);
        $this->assertStringContainsString('not valid JSON', $result->errors[0]);
    }

    #[Test]
    public function validate_skips_a_multipart_body_that_was_never_parsed(): void
    {
        // Raw multipart bytes are not reassembled here. That must surface as a
        // skip with a reason, never as a clean pass.
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            self::multipartOperation(),
            DecodedBody::present('--boundary\r\nContent-Disposition: form-data; name="avatar"'),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('parsed field map', $result->skipReason);
        $this->assertSame('multipart/form-data', $result->matchedContentType);
    }

    #[Test]
    public function validate_rejects_a_malformed_encoding_object(): void
    {
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = 'oops';

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => new UploadedPart('image/png', 'avatar.png')]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString("Malformed 'requestBody.content[\"multipart/form-data\"].encoding'", $result->errors[0]);
    }

    #[Test]
    public function validate_decodes_an_object_part_that_declares_no_encoding(): void
    {
        // OAS 3.0.3 Encoding Object: an object property defaults to
        // application/json. Without this the part stays a string and fails
        // its own `type: object` subschema, so a perfectly valid spec that
        // omits `encoding` could never pass.
        $operation = self::multipartOperation();
        unset($operation['requestBody']['content']['multipart/form-data']['encoding']['meta']);

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'meta' => '{"label": "hero"}',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);

        $invalid = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'meta' => '{"label": 7}',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $invalid->errors);
        $this->assertStringContainsString('/meta/label', $invalid->errors[0]);
    }

    #[Test]
    public function validate_decodes_a_json_part_regardless_of_its_position_in_the_encoding_list(): void
    {
        // `encoding.contentType` may list several JSON flavours; the part is
        // JSON whichever one comes first.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['encoding']['meta']['contentType']
            = 'application/problem+json, application/json';

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'meta' => '{"label": 7}',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('/meta/label', $result->errors[0]);
    }

    #[Test]
    public function validate_does_not_sniff_a_string_part_against_a_mixed_encoding_list(): void
    {
        // OAS 3.2 §4.15.4.1: the part's own Content-Type selects among several
        // declared media types, and sniffing is not the default. That header
        // does not survive any adapter's form parsing, so a text/plain value
        // that happens to parse as JSON (`42`) must NOT be decoded — doing so
        // turned a valid string part into an integer and failed its schema.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['note']
            = ['type' => 'string'];
        $operation['requestBody']['content']['multipart/form-data']['encoding']['note']
            = ['contentType' => 'application/json, text/plain'];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'note' => '42',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        // Not a pass either: the part could have been JSON, so the body is
        // reported as unchecked rather than silently validated as a string.
        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
    }

    #[Test]
    public function validate_skips_an_object_part_that_may_be_json_or_xml(): void
    {
        // A non-JSON media type can carry an object too, so an XML part must
        // not be rejected as "invalid JSON". Without the part's Content-Type
        // there is no way to choose between the declared types — skip.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['encoding']['meta']['contentType']
            = 'application/json, application/xml';

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'meta' => '<meta><label>hero</label></meta>',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('meta', $result->skipReason);
    }

    #[Test]
    public function validate_rejects_a_binary_part_that_arrived_as_a_plain_field(): void
    {
        // A non-file part carries no Content-Type through any adapter, so an
        // `image/*` encoding entry cannot be matched against one. The schema
        // still decides the case that matters: raw-bytes properties must
        // arrive as file parts.
        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            self::multipartOperation(),
            DecodedBody::present(['avatar' => 'hello']),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('did not arrive as a file part', $result->errors[0]);
    }

    #[Test]
    public function validate_accepts_a_binary_property_as_a_plain_field_for_urlencoded_bodies(): void
    {
        // The file-part rule is multipart-only: an urlencoded body has no
        // parts at all, so `format: binary` there is just a string.
        $operation = self::formOperation();
        $operation['requestBody']['content']['application/x-www-form-urlencoded']['schema']['properties']['name']
            = ['type' => 'string', 'format' => 'binary'];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/pets',
            $operation,
            DecodedBody::present(['name' => 'Fido']),
            'application/x-www-form-urlencoded',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_skips_a_plain_field_whose_declared_content_type_cannot_be_confirmed(): void
    {
        // `encoding.contentType` on a non-file part is unverifiable: form
        // parsing keeps no per-part headers. Reporting success would claim a
        // constraint was checked when it was not.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['note']
            = ['type' => 'string'];
        $operation['requestBody']['content']['multipart/form-data']['encoding']['note']
            = ['contentType' => 'image/png'];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'note' => 'hello',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('image/png', $result->skipReason);
        $this->assertSame('multipart/form-data', $result->matchedContentType);
    }

    #[Test]
    public function validate_rejects_binary_array_items_that_arrived_as_plain_strings(): void
    {
        // A multi-file upload is an array of binary items; the per-item
        // declaration must be honoured, not just the top-level property.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['avatar']
            = ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary']];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => ['one', 'two']]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('did not arrive as a file part', $result->errors[0]);
    }

    #[Test]
    public function validate_rejects_a_binary_array_with_one_plain_element(): void
    {
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['avatar']
            = ['type' => 'array', 'items' => ['type' => 'string', 'format' => 'binary']];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => [new UploadedPart('image/png', 'a.png'), 'not-a-file']]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('did not arrive as a file part', $result->errors[0]);
    }

    #[Test]
    public function validate_accepts_a_content_media_type_string_part_as_a_plain_field(): void
    {
        // JSON Schema 2020-12: a string with `contentMediaType` and no
        // `contentEncoding` is identity-encoded UTF-8 text, not raw bytes.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['avatar']
            = ['type' => 'string', 'contentMediaType' => 'text/plain'];
        unset($operation['requestBody']['content']['multipart/form-data']['encoding']['avatar']);

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => 'just text']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    public function validate_rejects_a_typeless_octet_stream_part_that_arrived_as_a_plain_field(): void
    {
        // OAS 3.1's replacement for `format: binary` omits `type`, because a
        // JSON string cannot hold arbitrary bytes.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['avatar']
            = ['contentMediaType' => 'application/octet-stream'];
        unset($operation['requestBody']['content']['multipart/form-data']['encoding']['avatar']);

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => 'not-a-file']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('did not arrive as a file part', $result->errors[0]);
    }

    #[Test]
    public function validate_treats_a_typed_string_with_any_content_media_type_as_a_plain_field(): void
    {
        // JSON Schema 2020-12: `type: string` with a `contentMediaType` and no
        // `contentEncoding` is identity-encoded UTF-8 text, whatever the media
        // type happens to be.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['avatar']
            = ['type' => 'string', 'contentMediaType' => 'application/sql; charset=UTF-8'];
        unset($operation['requestBody']['content']['multipart/form-data']['encoding']['avatar']);

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => 'SELECT 1']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    public function validate_does_not_read_a_typeless_part_as_json(): void
    {
        // OAS 3.1: a schema with no `type` defaults to application/octet-stream
        // in the Encoding Object, so an object-shaped `properties` block is not
        // a licence to decode the part as JSON and call it validated.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['meta']
            = ['properties' => ['label' => ['type' => 'string']]];
        unset($operation['requestBody']['content']['multipart/form-data']['encoding']['meta']);

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'meta' => '{"label": 7}',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('meta', $result->skipReason);
    }

    #[Test]
    public function validate_keeps_object_level_constraints_intact_around_an_unverifiable_part(): void
    {
        // The part is neither removed from the data nor from the schema, so
        // the object still counts two properties for `minProperties` and the
        // composed `required` still sees the field that is there.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'minProperties' => 2,
            'allOf' => [['required' => ['note']]],
            'properties' => [
                'note' => ['type' => 'string'],
                'label' => ['type' => 'string'],
            ],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = [
            'note' => ['contentType' => 'image/png'],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['note' => 'hello', 'label' => 'ok']),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
    }

    #[Test]
    public function validate_skips_a_root_violation_that_hinges_on_an_unverifiable_part(): void
    {
        // OAS 3.2 "Handling multiple contentType values": with the part's own
        // Content-Type lost, an `if` keyed on that part branches on the raw
        // string and demands a `fallback` that a JSON reading would not. The
        // verdict depends on a header the wire did not preserve, so it is a
        // skip — not a `[/] required` failure.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'properties' => ['fallback' => ['type' => 'string']],
            'if' => ['required' => ['meta'], 'properties' => ['meta' => ['type' => 'string']]],
            'then' => ['required' => ['fallback']],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = [
            'meta' => ['contentType' => 'application/json, application/xml'],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['meta' => '{"label": "hero"}']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('meta', $result->skipReason);
    }

    #[Test]
    public function validate_keeps_a_decoded_json_part_an_object(): void
    {
        // `json_decode(..., true)` would hand `{}` to the schema as an empty
        // array and fail its own `type: object`.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['meta'] = [
            'type' => 'object',
            'properties' => ['nested' => ['type' => 'object']],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present([
                'avatar' => new UploadedPart('image/png', 'avatar.png'),
                'meta' => '{"nested": {}}',
            ]),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    public function validate_reads_an_unverifiable_part_as_a_json_string_too(): void
    {
        // With `application/json, text/plain` the part may be the six-byte
        // text `"hello"` or the JSON string `hello`. A branch that fires only
        // for the text reading must not be reported: the JSON reading — just
        // as permitted — never asks for `fallback`.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'properties' => ['fallback' => ['type' => 'string']],
            'if' => ['required' => ['meta'], 'not' => ['properties' => ['meta' => ['const' => 'hello']]]],
            'then' => ['required' => ['fallback']],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = [
            'meta' => ['contentType' => 'application/json, text/plain'],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['meta' => '"hello"']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
    }

    #[Test]
    public function validate_combines_the_readings_of_two_parts_independently(): void
    {
        // Both parts may be text or JSON, and they choose independently. The
        // branch fires only when the two agree in type, so the mixed readings
        // — equally permitted — never ask for `fallback`.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'properties' => ['fallback' => ['type' => 'string']],
            'if' => [
                'required' => ['a', 'b'],
                'anyOf' => [
                    ['properties' => ['a' => ['type' => 'string'], 'b' => ['type' => 'string']]],
                    ['properties' => ['a' => ['type' => 'object'], 'b' => ['type' => 'object']]],
                ],
            ],
            'then' => ['required' => ['fallback']],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = [
            'a' => ['contentType' => 'application/json, text/plain'],
            'b' => ['contentType' => 'application/json, text/plain'],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['a' => '{"x": 1}', 'b' => '{"y": 2}']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
    }

    #[Test]
    public function validate_does_not_confirm_violations_it_could_not_enumerate_the_readings_of(): void
    {
        // Seven parts choosing between JSON and text are 128 readings, past
        // what this validator enumerates. The branch here is satisfied only
        // when two parts are read as JSON at once, so no single-part reading
        // clears it — reporting `fallback` would fail a body that a permitted
        // but unchecked combination validates.
        $properties = ['fallback' => ['type' => 'string']];
        $encoding = [];
        $fields = [];
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $part) {
            $encoding[$part] = ['contentType' => 'application/json, text/plain'];
            $fields[$part] = '{"x": 1}';
        }

        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'properties' => $properties,
            'if' => [
                'required' => ['a', 'b'],
                'properties' => ['a' => ['type' => 'object'], 'b' => ['type' => 'object']],
            ],
            'then' => true,
            'else' => ['required' => ['fallback']],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = $encoding;

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present($fields),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('left unconfirmed', $result->skipReason);
    }

    #[Test]
    public function validate_keeps_a_reading_independent_violation_past_the_reading_ceiling(): void
    {
        // Same seven unresolved parts, but `must` is required unconditionally:
        // no Content-Type any part could have puts it back, so the violation
        // is a failure even though the readings went unenumerated.
        $encoding = [];
        $fields = [];
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $part) {
            $encoding[$part] = ['contentType' => 'application/json, text/plain'];
            $fields[$part] = '{"x": 1}';
        }

        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'properties' => ['must' => ['type' => 'string']],
            'required' => ['must'],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = $encoding;

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present($fields),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertNull($result->skipReason);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('must', $result->errors[0]);
    }

    #[Test]
    public function validate_separates_conditional_from_unconditional_violations_past_the_ceiling(): void
    {
        // One schema carrying both: `must` is required outright, `fallback`
        // only through a branch keyed on two unresolved parts. Past the
        // ceiling the first is still reported and the second is not.
        $encoding = [];
        $fields = [];
        foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $part) {
            $encoding[$part] = ['contentType' => 'application/json, text/plain'];
            $fields[$part] = '{"x": 1}';
        }

        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'properties' => ['must' => ['type' => 'string'], 'fallback' => ['type' => 'string']],
            'required' => ['must'],
            'if' => [
                'required' => ['a', 'b'],
                'properties' => ['a' => ['type' => 'object'], 'b' => ['type' => 'object']],
            ],
            'then' => true,
            'else' => ['required' => ['fallback']],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = $encoding;

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present($fields),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertNull($result->skipReason);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('must', $result->errors[0]);
        $this->assertStringNotContainsString('fallback', $result->errors[0]);
    }

    /**
     * A root `enum` compares the whole object, so which reading each part has
     * decides it. It must not survive the reading ceiling as a confirmed
     * violation — on either side of it.
     *
     * @param list<string> $parts
     */
    #[Test]
    #[TestWith([['a', 'b', 'c', 'd', 'e', 'f'], '64 readings, enumerated'])]
    #[TestWith([['a', 'b', 'c', 'd', 'e', 'f', 'g'], '128 readings, past the ceiling'])]
    public function validate_never_confirms_a_root_enum_over_unresolved_parts(array $parts, string $case): void
    {
        $encoding = [];
        $fields = [];
        $allJson = [];
        foreach ($parts as $part) {
            $encoding[$part] = ['contentType' => 'application/json, text/plain'];
            $fields[$part] = '{"x": 1}';
            $allJson[$part] = ['x' => 1];
        }

        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'enum' => [$allJson],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = $encoding;

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present($fields),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors, $case);
        $this->assertNotNull($result->skipReason, $case);
    }

    #[Test]
    public function validate_does_not_apply_one_parts_probes_to_another(): void
    {
        // `a` may be an image, so its value is unknown; `b` may only be JSON
        // or text, and its bytes are not JSON — so `b` is a string under every
        // reading it is allowed to have. A branch keyed on that holds
        // throughout and stays a failure.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'properties' => ['fallback' => ['type' => 'string']],
            'if' => ['required' => ['b'], 'properties' => ['b' => ['type' => 'string']]],
            'then' => ['required' => ['fallback']],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = [
            'a' => ['contentType' => 'image/png'],
            'b' => ['contentType' => 'application/json, text/plain'],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['a' => 'opaque', 'b' => 'hello']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertNull($result->skipReason);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('fallback', $result->errors[0]);
    }

    #[Test]
    public function validate_keeps_an_array_part_an_array_in_every_reading(): void
    {
        // `encoding` applies to an array property's items, so the container is
        // an array under every reading. A branch keyed on that must therefore
        // hold under every reading too, and stay a failure.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'properties' => ['fallback' => ['type' => 'string']],
            'if' => ['required' => ['items'], 'properties' => ['items' => ['type' => 'array']]],
            'then' => ['required' => ['fallback']],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = [
            'items' => ['contentType' => 'application/json, application/xml'],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['items' => ['{"a": 1}', '{"b": 2}']]),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertNull($result->skipReason);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('fallback', $result->errors[0]);
    }

    #[Test]
    public function validate_still_reports_a_root_violation_both_readings_agree_on(): void
    {
        // The counterpart: a `required` the object states unconditionally
        // fails under either reading of the unverifiable part, so it is a real
        // failure rather than an artifact.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'required' => ['fallback'],
            'properties' => [
                'meta' => ['type' => 'object'],
                'fallback' => ['type' => 'string'],
            ],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = [
            'meta' => ['contentType' => 'application/json, application/xml'],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['meta' => '{"label": "hero"}']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertNull($result->skipReason);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('fallback', $result->errors[0]);
    }

    #[Test]
    public function validate_reports_an_object_level_violation_beside_an_unverifiable_part(): void
    {
        // The mirror image: a constraint the object states about itself is
        // still evaluated on the real data, so a body that breaks it fails
        // instead of hiding behind the skip.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema'] = [
            'type' => 'object',
            'maxProperties' => 1,
            'properties' => [
                'note' => ['type' => 'string'],
                'label' => ['type' => 'string'],
            ],
        ];
        $operation['requestBody']['content']['multipart/form-data']['encoding'] = [
            'note' => ['contentType' => 'image/png'],
        ];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['note' => 'hello', 'label' => 'ok']),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertNull($result->skipReason);
        $this->assertCount(1, $result->errors);
    }

    #[Test]
    public function validate_still_reports_violations_beside_an_unverifiable_part(): void
    {
        // An unverifiable part is dropped from the schema pass, not used as a
        // blanket excuse: the missing required file is still a failure, and a
        // failure outranks the skip.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['note']
            = ['type' => 'string'];
        $operation['requestBody']['content']['multipart/form-data']['encoding']['note']
            = ['contentType' => 'image/png'];

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['note' => 'hello']),
            'multipart/form-data',
            OpenApiVersion::V3_0,
        );

        $this->assertNull($result->skipReason);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('avatar', $result->errors[0]);
    }

    #[Test]
    public function validate_rejects_a_typeless_content_media_type_part_that_arrived_as_a_plain_field(): void
    {
        // OAS 3.1 writes raw binary as a `contentMediaType` with no `type` at
        // all, and the media type is whatever the bytes are — not necessarily
        // the octet stream.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['avatar']
            = ['contentMediaType' => 'image/png'];
        unset($operation['requestBody']['content']['multipart/form-data']['encoding']['avatar']);

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => 'not-a-file']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('did not arrive as a file part', $result->errors[0]);
    }

    #[Test]
    public function validate_rejects_plain_strings_for_an_empty_item_schema_file_list(): void
    {
        // The OAS 3.2 multi-file example is `type: array, items: {}`; an empty
        // schema defaults to application/octet-stream, so those items are
        // files.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['avatar']
            = ['type' => 'array', 'items' => []];
        unset($operation['requestBody']['content']['multipart/form-data']['encoding']['avatar']);

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => ['one', 'two']]),
            'multipart/form-data',
            OpenApiVersion::V3_2,
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('did not arrive as a file part', $result->errors[0]);
    }

    #[Test]
    public function validate_does_not_derive_the_encoding_default_from_content_media_type(): void
    {
        // OpenAPI computes the Encoding Object default from the property type
        // alone and ignores `contentMediaType` where the two disagree, so this
        // part defaults to text/plain and must not be parsed as JSON.
        $operation = self::multipartOperation();
        $operation['requestBody']['content']['multipart/form-data']['schema']['properties']['avatar']
            = ['type' => 'string', 'contentMediaType' => 'application/json'];
        unset($operation['requestBody']['content']['multipart/form-data']['encoding']['avatar']);

        $result = $this->validator->validate(
            'spec',
            'POST',
            '/uploads',
            $operation,
            DecodedBody::present(['avatar' => 'hello']),
            'multipart/form-data',
            OpenApiVersion::V3_1,
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    public function validate_splits_a_non_exploded_form_array_part_before_validation(): void
    {
        // Issue #487: `style: form, explode: false` sends `tags=1,2`.
        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tags' => ['style' => 'form', 'explode' => false]],
            ['tags' => '1,2'],
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    public function validate_reports_a_non_exploded_array_item_at_its_pointer(): void
    {
        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tags' => ['style' => 'form', 'explode' => false]],
            ['tags' => '1,x'],
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('/tags/1', $result->errors[0]);
    }

    #[Test]
    #[TestWith(['pipeDelimited', '1|2'])]
    #[TestWith(['spaceDelimited', '1 2'])]
    public function validate_splits_pipe_and_space_delimited_form_parts(string $style, string $value): void
    {
        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tags' => ['style' => $style]],
            ['tags' => $value],
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_splits_a_raw_urlencoded_part_before_percent_decoding(): void
    {
        // `%2C` is a comma inside a value; only the literal comma delimits.
        // Splitting after decoding would yield ['a', 'b', 'c'] and fail the enum.
        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tags' => ['style' => 'form', 'explode' => false]],
            'tags=a%2Cb,c',
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a,b', 'c']]],
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_finds_the_raw_value_of_a_field_name_parse_str_mangles(): void
    {
        // parse_str() turns `tag.list` into `tag_list`; the raw lookup must too.
        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tag_list' => ['style' => 'form', 'explode' => false]],
            'tag.list=a%2Cb',
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a,b']]],
            property: 'tag_list',
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_splits_the_raw_value_of_the_pair_parse_str_keeps(): void
    {
        // parse_str() keeps the last of repeated keys; its raw value is used.
        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tags' => ['style' => 'form', 'explode' => false]],
            'tags=x&tags=a%2Cb',
            ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'string', 'enum' => ['a,b']]],
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_rebuilds_an_exploded_array_from_repeated_raw_keys(): void
    {
        // Exploded (the default) repeats the name per element; parse_str()
        // keeps only the last pair, so every element must come from the wire.
        $schema = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]];
        // A `contentType` encodes each element, so it repeats the name too.
        $encodings = [[], ['tags' => ['style' => 'form', 'explode' => true]], ['tags' => ['contentType' => 'text/plain']]];
        foreach ($encodings as $encoding) {
            $invalid = $this->validateStyled('application/x-www-form-urlencoded', $encoding, 'tags=INVALID&tags=b', $schema);
            $this->assertStringContainsString('/tags/0', implode("\n", $invalid->errors));

            $valid = $this->validateStyled('application/x-www-form-urlencoded', $encoding, 'tags=a&tags=b', $schema);
            $this->assertSame([], $valid->errors);
        }
    }

    #[Test]
    public function validate_decodes_each_json_element_of_a_rebuilt_exploded_array(): void
    {
        // `contentType` encodes each element, so each repeated pair is its own
        // JSON document; invalid JSON must not slip past a string item schema.
        $encoding = ['tags' => ['contentType' => 'application/json']];
        $schema = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]];

        $valid = $this->validateStyled('application/x-www-form-urlencoded', $encoding, 'tags=%22a%22&tags=%22b%22', $schema);
        $this->assertSame([], $valid->errors);

        $invalid = $this->validateStyled('application/x-www-form-urlencoded', $encoding, 'tags=a&tags=%22b%22', $schema);
        $this->assertStringContainsString('[/tags/0] part is declared as application/json but its content is not valid JSON', implode("\n", $invalid->errors));

        $objects = ['type' => 'array', 'items' => ['type' => 'object', 'required' => ['city']]];
        $missingCity = $this->validateStyled('application/x-www-form-urlencoded', [], 'addr=%7B%22city%22%3A%22X%22%7D&addr=%7B%7D', $objects, property: 'addr');
        $this->assertStringContainsString('/addr/1', implode("\n", $missingCity->errors));
    }

    #[Test]
    public function validate_keeps_a_single_json_element_an_array(): void
    {
        // One pair is still a one-element array: each item is its own JSON
        // document, so the array is never unwrapped to its only element.
        $encoding = ['tags' => ['contentType' => 'application/json']];
        $schema = ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]];

        $single = $this->validateStyled('application/x-www-form-urlencoded', $encoding, 'tags=%22a%22', $schema);
        $this->assertSame([], $single->errors);

        // A parsed field map (adapters hand one over) decodes per element too.
        $parsed = $this->validateStyled('application/x-www-form-urlencoded', $encoding, ['tags' => ['"a"', 'b']], $schema);
        $this->assertStringContainsString('[/tags/1] part is declared as application/json but its content is not valid JSON', implode("\n", $parsed->errors));
    }

    #[Test]
    public function validate_rebuilds_an_exploded_array_declared_through_all_of(): void
    {
        $schema = ['allOf' => [['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a', 'b']]]]];

        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tags' => ['style' => 'form', 'explode' => true]],
            'tags=INVALID&tags=b',
            $schema,
        );

        $this->assertStringContainsString('/tags/0', implode("\n", $result->errors));
    }

    #[Test]
    public function validate_applies_last_wins_after_parse_str_key_mangling(): void
    {
        // `tag.list` and `tag_list` collide only after mangling; parse_str()
        // keeps the last pair, so its raw value must be the one split.
        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tag_list' => ['style' => 'form', 'explode' => false]],
            'tag.list=x&tag_list=a,b&tag.list=a%2Cb',
            ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'string', 'enum' => ['a,b']]],
            property: 'tag_list',
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_percent_decodes_styled_multipart_values_after_splitting(): void
    {
        // Multipart parsing leaves the RFC 6570 percent-encoding in place.
        $result = $this->validateStyled(
            'multipart/form-data',
            ['tags' => ['style' => 'form', 'explode' => false]],
            ['tags' => 'a%2Cb,c+d'],
            ['type' => 'array', 'maxItems' => 2, 'items' => ['type' => 'string', 'enum' => ['a,b', 'c+d']]],
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_percent_decodes_exploded_styled_multipart_items(): void
    {
        $result = $this->validateStyled(
            'multipart/form-data',
            ['tags' => ['style' => 'form', 'explode' => true]],
            ['tags' => ['a%2Cb', 'c%20d']],
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a,b', 'c d']]],
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_ignores_file_part_content_type_when_style_is_declared(): void
    {
        $result = $this->validateStyled(
            'multipart/form-data',
            ['avatar' => ['style' => 'form', 'contentType' => 'image/png']],
            ['avatar' => new UploadedPart('text/plain', 'avatar.txt')],
            ['type' => 'string', 'format' => 'binary'],
            property: 'avatar',
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_ignores_part_content_type_when_style_is_declared(): void
    {
        // OAS 3.1/3.2 Encoding Object: with style / explode / allowReserved
        // declared, "the value of contentType (implicit or explicit) SHALL be
        // ignored" — an object part is not decoded as JSON.
        $result = $this->validateStyled(
            'multipart/form-data',
            ['tags' => ['style' => 'form']],
            ['tags' => '{"label":"x"}'],
            ['type' => 'object'],
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('/tags', $result->errors[0]);
        $this->assertStringNotContainsString('not valid JSON', $result->errors[0]);
    }

    #[Test]
    public function validate_ignores_multipart_style_on_openapi_3_0(): void
    {
        // OAS 3.0 scopes style / explode to urlencoded bodies only.
        $encoding = ['tags' => ['style' => 'form', 'explode' => false]];
        $schema = ['type' => 'array', 'items' => ['type' => 'string', 'maxLength' => 1]];

        $v30 = $this->validateStyled('multipart/form-data', $encoding, ['tags' => 'a,b'], $schema, OpenApiVersion::V3_0);
        $this->assertCount(1, $v30->errors);
        $this->assertStringContainsString('/tags/0', $v30->errors[0]);

        $v31 = $this->validateStyled('multipart/form-data', $encoding, ['tags' => 'a,b'], $schema, OpenApiVersion::V3_1);
        $this->assertSame([], $v31->errors);
    }

    #[Test]
    public function validate_skips_a_part_that_declares_per_part_headers(): void
    {
        $result = $this->validateStyled(
            'multipart/form-data',
            ['avatar' => ['contentType' => 'image/*', 'headers' => ['X-Part-Id' => ['schema' => ['type' => 'string']]]]],
            ['avatar' => new UploadedPart('image/png', 'a.png')],
            ['type' => 'string', 'format' => 'binary'],
            property: 'avatar',
        );

        $this->assertSame([], $result->errors);
        $this->assertNotNull($result->skipReason);
        $this->assertStringContainsString('avatar', $result->skipReason);
        $this->assertStringContainsString('X-Part-Id', $result->skipReason);
    }

    #[Test]
    public function validate_still_fails_a_part_that_declares_headers_when_its_content_type_mismatches(): void
    {
        $result = $this->validateStyled(
            'multipart/form-data',
            ['avatar' => ['contentType' => 'image/*', 'headers' => ['X-Part-Id' => ['schema' => ['type' => 'string']]]]],
            ['avatar' => new UploadedPart('text/plain', 'a.txt')],
            ['type' => 'string', 'format' => 'binary'],
            property: 'avatar',
        );

        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('image/*', $result->errors[0]);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    public function validate_does_not_skip_for_headers_on_an_absent_optional_part(): void
    {
        $result = $this->validateStyled(
            'multipart/form-data',
            ['avatar' => ['headers' => ['X-Part-Id' => ['schema' => ['type' => 'string']]]]],
            ['other' => 'x'],
            ['type' => 'string', 'format' => 'binary'],
            property: 'avatar',
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    #[TestWith(['application/x-www-form-urlencoded', 'X-Part-Id'])]
    #[TestWith(['multipart/form-data', 'Content-Type'])]
    public function validate_ignores_per_part_headers_that_cannot_apply(string $mediaType, string $header): void
    {
        // Headers exist only on multipart parts, and the spec says to ignore a
        // `Content-Type` key there — neither case leaves anything unchecked.
        $result = $this->validateStyled(
            $mediaType,
            ['note' => ['headers' => [$header => ['schema' => ['type' => 'string']]]]],
            ['note' => 'hello'],
            ['type' => 'string'],
            property: 'note',
        );

        $this->assertSame([], $result->errors);
        $this->assertNull($result->skipReason);
    }

    #[Test]
    public function validate_leaves_a_malformed_style_declaration_untouched(): void
    {
        $result = $this->validateStyled(
            'application/x-www-form-urlencoded',
            ['tags' => ['style' => null, 'explode' => false]],
            ['tags' => 'a,b'],
            ['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['a,b']]],
        );

        $this->assertSame([], $result->errors);
    }

    #[Test]
    public function validate_does_not_let_a_property_default_satisfy_required(): void
    {
        // Issue #921: `default` is an annotation; it never satisfies `required`.
        $schema = [
            'type' => 'object',
            'required' => ['a'],
            'properties' => ['a' => ['type' => 'string', 'default' => 'x']],
        ];
        $operation = ['requestBody' => ['content' => ['application/json' => ['schema' => $schema]]]];

        foreach ([OpenApiVersion::V3_0, OpenApiVersion::V3_1, OpenApiVersion::V3_2] as $version) {
            $missing = $this->validator->validate('spec', 'POST', '/p', $operation, DecodedBody::fromJsonValue(new stdClass()), 'application/json', $version);
            $this->assertCount(1, $missing->violations, $version->value);
            $this->assertSame('required', $missing->violations[0]->keyword, $version->value);

            $sent = $this->validator->validate('spec', 'POST', '/p', $operation, DecodedBody::fromJsonValue((object) ['a' => 'y']), 'application/json', $version);
            $this->assertSame([], $sent->errors, $version->value);
        }
    }

    /** @return array<string, mixed> */
    private static function formOperation(): array
    {
        return [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'application/x-www-form-urlencoded' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['name'],
                            'properties' => [
                                'name' => ['type' => 'string'],
                                'age' => ['type' => 'integer'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function multipartOperation(): array
    {
        return [
            'requestBody' => [
                'required' => true,
                'content' => [
                    'multipart/form-data' => [
                        'schema' => [
                            'type' => 'object',
                            'required' => ['avatar'],
                            'properties' => [
                                'avatar' => ['type' => 'string', 'format' => 'binary'],
                                'note' => ['type' => 'string'],
                                'meta' => [
                                    'type' => 'object',
                                    'properties' => ['label' => ['type' => 'string']],
                                ],
                            ],
                        ],
                        'encoding' => [
                            'avatar' => ['contentType' => 'image/*'],
                            'meta' => ['contentType' => 'application/json'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $encoding
     * @param array<string, mixed>|string $body
     * @param array<string, mixed> $propertySchema
     */
    private function validateStyled(
        string $mediaType,
        array $encoding,
        array|string $body,
        array $propertySchema = ['type' => 'array', 'items' => ['type' => 'integer']],
        OpenApiVersion $version = OpenApiVersion::V3_1,
        string $property = 'tags',
    ): RequestBodyValidationResult {
        $operation = [
            'requestBody' => [
                'content' => [
                    $mediaType => [
                        'schema' => ['type' => 'object', 'properties' => [$property => $propertySchema]],
                        'encoding' => $encoding,
                    ],
                ],
            ],
        ];

        return $this->validator->validate('spec', 'POST', '/form', $operation, DecodedBody::present($body), $mediaType, $version);
    }
}
