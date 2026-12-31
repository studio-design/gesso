<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use Studio\Gesso\Config\InvalidGessoConfigurationException;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\SpecFileNotFoundException;
use Throwable;

use function array_keys;
use function array_slice;
use function asort;
use function implode;
use function ksort;
use function levenshtein;
use function str_starts_with;
use function strtolower;
use function strtoupper;

/**
 * The one catalogue of stable `GSO` failure codes: validator issues, doctor
 * diagnostics, coverage / strict gate verdicts, code / spec parity
 * findings, and configuration, file and spec errors (v3 vision item A1).
 *
 * The codes, and what each one means, are a compatibility surface (see
 * docs/versioning.md). Every code is listed here by hand and looked up, never
 * computed, so adding a category can never renumber an existing code. A code
 * is never reused for a different meaning; a retired code stays listed.
 * `docs/failure-codes.md` is generated from this class
 * (`php scripts/generate-failure-codes-doc.php`).
 *
 * @phpstan-type FailureCode array{title: string, summary: string, causes: list<string>, fix: list<string>, do_not: string}
 *
 * @internal The codes, `gesso explain`, and `docs/failure-codes.md` are the supported surface; this class is not.
 */
final class FailureCatalogue
{
    /** Each major is published under its own path, so the URL a 3.x release prints stays valid once the root serves a later major. */
    public const DOCS_URL = 'https://studio-design.github.io/gesso/3.x/failure-codes';

    /**
     * Range headings, in the order the generated page lists them.
     */
    public const RANGES = [
        0 => 'General (GSO0xx)',
        1 => 'Request validation (GSO1xx)',
        2 => 'Response validation (GSO2xx)',
        3 => 'Doctor diagnostics (GSO3xx)',
        4 => 'Coverage and baseline gates, merge (GSO4xx)',
        5 => 'Strict contract gates (GSO5xx)',
        6 => 'Static parity between code and spec (GSO6xx)',
        9 => 'Configuration (GSO9xx)',
    ];

    /**
     * Validator issue category => keyword => code. The `''` keyword is the
     * fallback for every keyword without a code of its own.
     */
    private const ISSUE_CODES = [
        'unknown' => ['' => 'GSO001'],
        'request.path_match' => ['' => 'GSO101'],
        'request.method' => ['' => 'GSO102'],
        'request.spec' => ['' => 'GSO103'],
        'request.parameter.path' => ['' => 'GSO104'],
        'request.parameter.query' => ['' => 'GSO105'],
        'request.parameter.header' => ['' => 'GSO106'],
        'request.security' => ['' => 'GSO107'],
        'request.parameter.cookie' => ['' => 'GSO108'],
        'request.validation_rule' => ['' => 'GSO117'],
        'request.body' => [
            '' => 'GSO110',
            'required' => 'GSO111',
            'type' => 'GSO112',
            'additionalProperties' => 'GSO113',
            'unevaluatedProperties' => 'GSO113',
            'enum' => 'GSO114',
            'const' => 'GSO114',
            'format' => 'GSO115',
            'parse' => 'GSO116',
        ],
        'response.request_context' => ['' => 'GSO201'],
        'response.spec' => ['' => 'GSO202'],
        'response.status' => ['' => 'GSO203'],
        'response.header' => ['' => 'GSO204'],
        'response.content_type' => ['' => 'GSO205'],
        'response.body' => [
            '' => 'GSO210',
            'required' => 'GSO211',
            'type' => 'GSO212',
            'additionalProperties' => 'GSO213',
            'unevaluatedProperties' => 'GSO213',
            'enum' => 'GSO214',
            'const' => 'GSO214',
            'format' => 'GSO215',
            'parse' => 'GSO216',
        ],
    ];

    /** Doctor issue category => code. */
    private const DOCTOR_CODES = [
        'io' => 'GSO301',
        'parser' => 'GSO302',
        'version' => 'GSO303',
        'dialect' => 'GSO304',
        'references' => 'GSO305',
        'structure' => 'GSO306',
        'keyword' => 'GSO307',
        'feature' => 'GSO308',
        'dependency' => 'GSO309',
        'configuration' => 'GSO310',
        'spec' => 'GSO311',
        'compatibility' => 'GSO312',
        'internal' => 'GSO313',
        'example' => 'GSO314',
        'enum' => 'GSO315',
    ];

    /** Where a code that is not an issue or doctor category is emitted. */
    private const SOURCES = [
        'GSO002' => 'the Laravel `ValidatesOpenApiSchema` trait (`laravel.require_skip_reason`)',
        'GSO003' => 'the Laravel `ValidatesOpenApiSchema` trait (`expectInvalidRequest()`, `expectInvalidResponse()`)',
        'GSO010' => 'the PHPUnit extension and every `gesso` or `gesso:*` command that reads or writes a file',
        'GSO011' => 'the PHPUnit extension and every `gesso` or `gesso:*` command that loads a spec, except `gesso doctor`, which reports a GSO3xx code',
        'GSO401' => '`gesso coverage:gate`',
        'GSO402' => 'the coverage threshold gate (PHPUnit extension and `gesso coverage:merge`)',
        'GSO403' => 'the coverage baseline (PHPUnit extension and `gesso coverage:merge`)',
        'GSO404' => 'the coverage baseline (PHPUnit extension and `gesso coverage:merge`)',
        'GSO405' => '`gesso coverage:merge`',
        'GSO406' => 'the coverage threshold gate and the coverage baseline (PHPUnit extension and `gesso coverage:merge`)',
        'GSO407' => '`gesso baseline:diff`',
        'GSO408' => 'the enum binding baseline (PHPUnit extension, at bootstrap)',
        'GSO409' => 'the enum binding baseline (PHPUnit extension, at bootstrap)',
        'GSO410' => 'the coverage threshold gate (PHPUnit extension and `gesso coverage:merge`)',
        'GSO411' => '`gesso coverage:gate --require-direct-validation`',
        'GSO412' => '`gesso coverage:gate --require-spec-digest`',
        'GSO413' => '`gesso coverage:gate --require-spec-digest`',
        'GSO414' => 'the violation baseline (PHPUnit extension and `gesso coverage:merge`)',
        'GSO415' => 'the violation baseline (`gesso coverage:merge`)',
        'GSO416' => 'baseline generation (PHPUnit extension and `gesso coverage:merge`)',
        'GSO417' => '`gesso coverage:merge`',
        'GSO418' => '`gesso traffic:check`',
        'GSO419' => '`gesso traffic:check`',
        'GSO420' => 'the rule baseline (`php artisan gesso:rules`)',
        'GSO501' => 'the strict-required gate (PHPUnit extension and `gesso coverage:merge`)',
        'GSO502' => 'the strict additional-properties gate (PHPUnit extension and `gesso coverage:merge`)',
        'GSO601' => 'the enum drift check (PHPUnit extension, at bootstrap, `EnumDriftAsserter::assertNoDrift()` and `AssertsNoEnumDrift`)',
        'GSO602' => 'the enum drift check (PHPUnit extension, at bootstrap)',
        'GSO611' => '`gesso:routes` (Laravel and Symfony)',
        'GSO612' => '`gesso:routes` (Laravel and Symfony)',
        'GSO613' => '`gesso:routes` (Laravel and Symfony)',
        'GSO621' => '`php artisan gesso:rules`',
        'GSO631' => '`gesso phpstan:aliases --check`',
        'GSO901' => 'the PHPUnit extension (at bootstrap) and the `gesso` and `gesso:*` commands that read `gesso.php`',
    ];

    private const NO_SKIP = 'Do not add `#[SkipOpenApi]`, list the status in `validation.skip_response_codes`, or regenerate the violation baseline to make this pass.';

    /** @var array<string, FailureCode> */
    private const CODES = [
        'GSO001' => [
            'title' => 'Unclassified validation failure',
            'summary' => 'The result was built by code that gave its issue the category `unknown`, so Gesso cannot say which validator produced it.',
            'causes' => ['A custom integration passes an issue with the category `unknown` to `OpenApiValidationResult::failure()`.'],
            'fix' => ['Read the message for the actual problem.', 'If you own the integration, give the `ValidationIssue` the category of the check that failed, so the failure gets a specific code.'],
            'do_not' => 'Do not match on the message text in CI; it is not a compatibility surface.',
        ],
        'GSO002' => [
            'title' => '`#[SkipOpenApi]` has no reason',
            'summary' => 'A test marked `#[SkipOpenApi]` without a `reason:` made an HTTP call whose automatic validation the attribute suppressed. It fails the test when `laravel.require_skip_reason` is `fail` and is a warning on STDERR under `warn`, the default.',
            'causes' => [
                'The attribute was added to get a failing test green without saying why.',
                'The attribute predates the setting and was never given a reason.',
            ],
            'fix' => [
                'Add a reason, for example `#[SkipOpenApi(reason: \'OAuth callback, not in the spec\')]`.',
                'Or remove the attribute and fix the spec, the code, or baseline the violation.',
            ],
            'do_not' => 'Do not set `laravel.require_skip_reason` to `off` to silence this.',
        ],
        'GSO003' => [
            'title' => 'Expected violation did not happen',
            'summary' => '`expectInvalidRequest()` or `expectInvalidResponse()` announced a violation of the OpenAPI spec, but that side of the call matched the spec, was skipped, or was not validated. The message says which.',
            'causes' => [
                'The request or response was corrected, or the spec was loosened, and the expectation was left in the test.',
                'The test data does not break the constraint it was written for.',
                'Validation of that call is skipped, for example by a skipped response code, so nothing can be invalid.',
            ],
            'fix' => [
                'If the message says `matched`, check which side is right: change the test data so that it breaks the spec, or remove the expectation.',
                'If the spec lost a constraint by mistake, restore it.',
                'If the message says the side was skipped or not validated, remove the skip for this call.',
            ],
            'do_not' => 'Do not change the application to return an invalid response only to satisfy the expectation.',
        ],
        'GSO010' => [
            'title' => 'File cannot be read or written',
            'summary' => 'A file or directory that is not a spec, such as `gesso.php`, a baseline, a coverage document, a worker sidecar, recorded traffic, or a report, is missing, cannot be read, is not in a form this version of Gesso reads, lacks the data the command needs, or cannot be written. The message names it.',
            'causes' => [
                'The path is wrong, or relative to another directory than the one the command runs in.',
                'The run that should have written the file did not run, or had the setting for it off.',
                'The file is damaged, or was written by another Gesso version.',
                'The directory does not exist, is not writable, or the disk is full.',
            ],
            'fix' => [
                'Correct the path or the permissions.',
                'If the content is the problem, write the file again with this version of Gesso; the message says which run or setting produces it.',
            ],
            'do_not' => 'Do not create an empty file at the path or edit a generated one by hand to get past the check.',
        ],
        'GSO011' => [
            'title' => 'Spec cannot be loaded',
            'summary' => 'An OpenAPI spec named in `spec.names` or `spec.default` or on the command line was not found, could not be parsed, or was rejected by the loader, so nothing can be checked against it.',
            'causes' => [
                'The path, `spec.base_path`, or the name in `spec.names` is wrong.',
                'The document was not generated before the command ran.',
                'The document is not valid JSON or YAML, has a `$ref` that does not resolve where the whole document is needed, or declares an unsupported OpenAPI version or schema dialect.',
            ],
            'fix' => [
                'Run `vendor/bin/gesso doctor --spec=<path>`; it names the exact place and cause.',
                'Build the bundle again, or correct the path.',
            ],
            'do_not' => 'Do not remove the spec from `spec.names` to make the run start: its operations would no longer be checked.',
        ],
        'GSO101' => [
            'title' => 'Request path is not in the spec',
            'summary' => 'No path template in the spec matches the request path, so the request cannot be validated.',
            'causes' => [
                'The endpoint is new and not documented yet.',
                'A base path or version prefix (`/api`, `/v1`) is in the request but in neither the spec paths nor its `servers`.',
                'A trailing slash or a typo differs between the route and the spec.',
            ],
            'fix' => [
                'Spec wrong: add the path to `paths`.',
                'Prefix mismatch: declare the base path in the spec\'s `servers`, or set `spec.strip_prefixes` in `gesso.php`.',
                'Test wrong: fix the URL the test calls. The failure lists the closest spec paths.',
            ],
            'do_not' => 'Do not skip the test with `#[SkipOpenApi]`; an undocumented endpoint is the drift contract testing exists to catch.',
        ],
        'GSO102' => [
            'title' => 'Request method is not defined for the path',
            'summary' => 'The path exists in the spec, but it declares no operation for this HTTP method.',
            'causes' => ['The operation is missing from the spec.', 'The test uses the wrong method (for example `PUT` instead of `PATCH`).'],
            'fix' => ['Spec wrong: add the operation under the path item.', 'Test wrong: call the documented method.'],
            'do_not' => 'Do not skip the test; an undocumented operation is real drift.',
        ],
        'GSO103' => [
            'title' => 'Request side of the spec is malformed',
            'summary' => 'A node the request validator needs (an operation, parameter, or request body) is not shaped as OpenAPI requires, so it cannot be enforced.',
            'causes' => ['A parameter is missing `name` or `in`, or has a non-object schema.', 'A parameter declares both or neither of `schema` and `content`, or a `content` map without exactly one media type.', 'A parameter declares a `style` its location does not allow (for example `in: header` with `style: matrix`), or a non-string `style` / non-boolean `explode`.', 'In an OpenAPI 3.2 document, an array or object `in: cookie` parameter declares `explode: false`.', 'The operation reaches a `$ref` that cannot be resolved, or that resolved to the wrong kind of object.'],
            'fix' => ['Run `vendor/bin/gesso doctor` for the exact node and fix the spec.'],
            'do_not' => 'Do not skip the test; a malformed spec node fails every request to this operation.',
        ],
        'GSO104' => [
            'title' => 'Path parameter does not match its schema',
            'summary' => 'A path parameter value does not satisfy the schema the spec declares for it.',
            'causes' => ['The test passes a value of the wrong shape (a slug where the spec says integer).', 'The spec schema is narrower than the application accepts.'],
            'fix' => ['Test wrong: use a valid value.', 'Spec wrong: widen the parameter schema.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO105' => [
            'title' => 'Query parameter is missing or does not match its schema',
            'summary' => 'A required query parameter is absent, or a query value does not satisfy its schema. `keyword` is `required` when the parameter is missing.',
            'causes' => ['The test omits a required parameter.', 'A value has the wrong type or is outside an `enum`.', 'The `style` / `explode` serialization differs from what the client sends.'],
            'fix' => ['Test wrong: send the documented parameter.', 'Spec wrong: fix `required`, the schema, or the serialization fields.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO106' => [
            'title' => 'Header parameter is missing or does not match its schema',
            'summary' => 'A required request header is absent, or its value does not satisfy its schema. `keyword` is `required` when the header is missing.',
            'causes' => ['The test does not send the header.', 'The value has the wrong format.'],
            'fix' => ['Test wrong: send the header.', 'Spec wrong: fix `required` or the schema.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO107' => [
            'title' => 'Security requirement is not satisfied',
            'summary' => 'No security requirement of the operation is satisfied. `keyword` is `required` when credentials are absent and `format` when they are present but unusable.',
            'causes' => ['The test sends no credentials.', 'The credential goes to a different header, query, or cookie than the scheme declares.', 'The operation should be public but inherits root-level `security`.'],
            'fix' => [
                'Test wrong: send credentials (Laravel: `laravel.auto_inject_dummy_credentials`).',
                'Spec wrong: fix the scheme, or set `security: []` on a public operation.',
                'A scheme Gesso cannot check (for example `mutualTLS`): list it in `validation.acknowledged_unvalidatable_schemes`.',
            ],
            'do_not' => 'Do not remove `security` from the spec to make the test pass.',
        ],
        'GSO108' => [
            'title' => 'Cookie parameter is missing or does not match its schema',
            'summary' => 'A required `in: cookie` parameter is absent, or a cookie value does not satisfy its schema. `keyword` is `required` when the cookie is missing.',
            'causes' => ['The test does not send the cookie.', 'The value has the wrong type or format.', 'The `style` / `explode` serialization differs from what the client sends.'],
            'fix' => ['Test wrong: send the documented cookie.', 'Spec wrong: fix `required`, the schema, or the serialization fields.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO110' => [
            'title' => 'Request body does not match its schema',
            'summary' => 'The request body violates a schema keyword that has no more specific code. `keyword` names the failing keyword.',
            'causes' => ['The test sends a body the spec does not allow.', 'The spec schema is stricter than the application.'],
            'fix' => ['Use `instance_path` and `keyword` to find the field.', 'Test wrong: send a valid body.', 'Spec wrong: fix the schema.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO111' => [
            'title' => 'Request body is missing a required property',
            'summary' => 'An object in the request body lacks a property listed in `required`.',
            'causes' => ['The test omits a field.', 'The spec marks a field required that the application treats as optional.'],
            'fix' => ['Test wrong: send the field.', 'Spec wrong: remove it from `required`.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO112' => [
            'title' => 'Request body value has the wrong type',
            'summary' => 'A request body value has a JSON type the schema does not allow.',
            'causes' => ['A number is sent as a string, or the reverse.', 'A value is `null` but the schema is not nullable.'],
            'fix' => ['Test wrong: send the documented type.', 'Spec wrong: widen `type` (OpenAPI 3.0: `nullable: true`; 3.1+: `type: [x, "null"]`).'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO113' => [
            'title' => 'Request body has an undeclared property',
            'summary' => 'The request body has a property the schema forbids through `additionalProperties: false` or `unevaluatedProperties: false`.',
            'causes' => ['The client sends a field the spec does not document.', 'A typo in a property name.'],
            'fix' => ['Spec wrong: document the property.', 'Test wrong: stop sending it.'],
            'do_not' => 'Do not set `additionalProperties: true` only to silence this.',
        ],
        'GSO114' => [
            'title' => 'Request body value is not an allowed value',
            'summary' => 'A request body value is not in the schema\'s `enum`, or differs from its `const`.',
            'causes' => ['A new enum value was added in code but not in the spec.', 'Case or spelling differs.'],
            'fix' => ['Spec wrong: add the value to `enum`.', 'Test wrong: send an allowed value.'],
            'do_not' => 'Do not drop the `enum` from the spec only to silence this.',
        ],
        'GSO115' => [
            'title' => 'Request body value does not match its format',
            'summary' => 'A request body string does not satisfy the schema `format` (`date-time`, `uuid`, `email`, ...).',
            'causes' => ['A date is sent without a time zone or in another layout.', 'The spec declares a stricter format than the application uses.'],
            'fix' => ['Test wrong: send a value in the documented format.', 'Spec wrong: change or remove `format`.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO116' => [
            'title' => 'Request body cannot be decoded',
            'summary' => 'The request body could not be read or parsed for its content type (for example invalid JSON), so its schema could not be checked.',
            'causes' => ['The test sends malformed JSON.', 'The `Content-Type` header does not match the body.'],
            'fix' => ['Send a body that parses as its declared content type.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO117' => [
            'title' => 'Spec-valid request rejected by a Laravel validation rule',
            'summary' => 'The request is valid against the spec, but a Laravel validation rule the schema could express (`required`, `in`, `max`, a type rule, ...) rejected it. A client generated from the spec can send this request and get a 422. Reported by the Laravel adapter when `laravel.rule_rejections` is `fail`; a warning on STDERR under `warn`.',
            'causes' => ['The spec lacks a constraint the application enforces (a `maxLength`, an `enum`, a `required` field).', 'The rule checks data other than the request (a `Validator::make()` in the controller), so the request verdict does not apply to it.'],
            'fix' => ['Spec wrong: add the schema keyword the message names to the field.', 'Rule wrong: relax the rule to match the spec.', 'Rule on other data: call `withoutRequestValidation()` for that call, or use `warn`.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO201' => [
            'title' => 'Response request context is not in the spec',
            'summary' => 'The path or method of the request that produced this response is not in the spec, so the response has no operation to check against.',
            'causes' => ['The endpoint is undocumented.', 'A path prefix is not stripped (`spec.strip_prefixes`).'],
            'fix' => ['Spec wrong: add the path or operation.', 'Prefix mismatch: declare the base path in `servers`, or set `spec.strip_prefixes`.', 'Test wrong: call the documented path.'],
            'do_not' => 'Do not skip the test with `#[SkipOpenApi]`; an undocumented endpoint is real drift.',
        ],
        'GSO202' => [
            'title' => 'Response side of the spec is malformed',
            'summary' => 'A node the response validator needs (`responses`, a response object, or its content) is not shaped as OpenAPI requires.',
            'causes' => ['`responses` is not an object.', 'The operation reaches a `$ref` that cannot be resolved, or that resolved to the wrong kind of object.'],
            'fix' => ['Run `vendor/bin/gesso doctor` for the exact node and fix the spec.'],
            'do_not' => 'Do not skip the test; a malformed spec node fails every response of this operation.',
        ],
        'GSO203' => [
            'title' => 'Response status is not documented',
            'summary' => 'The operation declares no response for this status code, no matching range (`4XX`), and no `default`.',
            'causes' => ['An error path returns a status the spec does not list (often 401, 403, 404, 422).', 'The application returns the wrong status.', 'An unhandled exception returned 500; under Laravel the message names it.'],
            'fix' => ['Spec wrong: document the response.', 'Implementation wrong: return the documented status.', 'A 5xx from a crash: fix the exception. To keep the 2.x behaviour for server errors, set `validation.skip_response_codes` to `[\'5\\d\\d\']`.'],
            'do_not' => 'Do not list a status the application returns on purpose in `validation.skip_response_codes` to hide an undocumented response.',
        ],
        'GSO204' => [
            'title' => 'Response header is missing or does not match its schema',
            'summary' => 'A required response header is absent, or its value does not satisfy its schema. `keyword` is `required` when the header is missing.',
            'causes' => ['The application does not set the header on this path.', 'The value has the wrong format.', 'The header definition is malformed: `headers` or the definition is not an object, a `style` other than `simple` or a non-boolean `explode`, a required header with neither `schema` nor `content`, or a `content` map without exactly one media type (or alongside `schema`).', 'A header declared with a JSON `content` media type carries a value that is not valid JSON.'],
            'fix' => ['Implementation wrong: set the header.', 'Spec wrong: fix `required`, the schema, or the header definition.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO205' => [
            'title' => 'Response media type is not declared',
            'summary' => 'The response arrived with a `Content-Type` the spec does not declare for this status, so there is no schema to check the body against.',
            'causes' => ['The application returns `application/problem+json` but the spec only declares `application/json`, or the reverse.'],
            'fix' => ['Spec wrong: declare the media type.', 'Implementation wrong: send the documented `Content-Type`.'],
            'do_not' => 'Do not delete the `content` entry to make this check go away.',
        ],
        'GSO210' => [
            'title' => 'Response body does not match its schema',
            'summary' => 'The response body violates a schema keyword that has no more specific code. `keyword` names the failing keyword.',
            'causes' => ['The application returns a body the spec does not allow.', 'The spec is out of date.'],
            'fix' => ['Use `instance_path` and `keyword` to find the field.', 'Decide which side is wrong, then fix the implementation or the schema.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO211' => [
            'title' => 'Response body is missing a required property',
            'summary' => 'An object in the response body lacks a property listed in `required`.',
            'causes' => ['The serializer omits a field when it is null or empty.', 'The spec marks a field required that is optional in practice.'],
            'fix' => ['Implementation wrong: always serialize the field (as `null` if the schema allows it).', 'Spec wrong: remove it from `required`.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO212' => [
            'title' => 'Response body value has the wrong type',
            'summary' => 'A response body value has a JSON type the schema does not allow.',
            'causes' => [
                'A value is `null` but the schema is not nullable.',
                'A numeric string is returned where the spec says number, or the reverse.',
                'An empty PHP array serializes as `[]` where the schema expects an object.',
            ],
            'fix' => [
                'Implementation wrong: cast the value.',
                'Spec wrong: widen `type` (OpenAPI 3.0: `nullable: true`; 3.1+: `type: [x, "null"]`).',
            ],
            'do_not' => self::NO_SKIP,
        ],
        'GSO213' => [
            'title' => 'Response body has an undeclared property',
            'summary' => 'The response body has a property the schema forbids through `additionalProperties: false` or `unevaluatedProperties: false`.',
            'causes' => ['The application returns a field the spec does not document yet.', 'A resource leaks an internal field.'],
            'fix' => ['Spec wrong: document the property.', 'Implementation wrong: stop returning it.'],
            'do_not' => 'Do not set `additionalProperties: true` only to silence this.',
        ],
        'GSO214' => [
            'title' => 'Response body value is not an allowed value',
            'summary' => 'A response body value is not in the schema\'s `enum`, or differs from its `const`.',
            'causes' => ['A PHP enum gained a case the spec does not list (see enum drift).'],
            'fix' => ['Spec wrong: add the value to `enum`.', 'Implementation wrong: return an allowed value.'],
            'do_not' => 'Do not drop the `enum` from the spec only to silence this.',
        ],
        'GSO215' => [
            'title' => 'Response body value does not match its format',
            'summary' => 'A response body string does not satisfy the schema `format` (`date-time`, `uuid`, `email`, ...).',
            'causes' => ['A date is serialized without a time zone or in another layout.'],
            'fix' => ['Implementation wrong: serialize in the documented format.', 'Spec wrong: change or remove `format`.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO216' => [
            'title' => 'Response body cannot be decoded',
            'summary' => 'The response body could not be read or parsed for its content type (for example invalid JSON), so its schema could not be checked.',
            'causes' => ['The application emits debug output or a PHP warning before the JSON.', 'The `Content-Type` header does not match the body.'],
            'fix' => ['Implementation wrong: return a body that parses as its declared content type.'],
            'do_not' => self::NO_SKIP,
        ],
        'GSO301' => [
            'title' => 'Spec file cannot be read',
            'summary' => 'The spec path does not name a readable file.',
            'causes' => ['A wrong path or `spec.base_path`.', 'File permissions.'],
            'fix' => ['Check the path and the permissions.'],
            'do_not' => 'Do not remove the spec from `spec.names` to make doctor pass.',
        ],
        'GSO302' => [
            'title' => 'Spec cannot be parsed',
            'summary' => 'The spec is not valid JSON or YAML, has an unsupported extension, or its root is not a mapping.',
            'causes' => ['A syntax error.', 'A YAML spec without `symfony/yaml` installed.'],
            'fix' => ['Fix the syntax.', 'For YAML: `composer require --dev symfony/yaml`.'],
            'do_not' => 'Do not convert the spec by hand to dodge the parser; fix the source.',
        ],
        'GSO303' => [
            'title' => 'OpenAPI version is missing or unsupported',
            'summary' => 'The `openapi` field is missing, or names a version Gesso does not support (3.0, 3.1, and 3.2 are supported).',
            'causes' => ['A Swagger 2.0 document.', 'A typo in the `openapi` field.'],
            'fix' => ['Convert Swagger 2.0 to OpenAPI 3.x.', 'Set `openapi` to the version the document follows.'],
            'do_not' => 'Do not change the version number without converting the document.',
        ],
        'GSO304' => [
            'title' => 'JSON Schema dialect is unsupported',
            'summary' => '`jsonSchemaDialect` or a schema `$schema` names a dialect Gesso cannot enforce.',
            'causes' => ['A custom or draft dialect URI.'],
            'fix' => ['Check the URI against the supported dialects. OpenAPI 3.2 accepts the published dialects dated 2025-09-17 and 2026-02-26.'],
            'do_not' => 'Do not remove the dialect declaration if the schemas really depend on it.',
        ],
        'GSO305' => [
            'title' => 'Reference cannot be resolved',
            'summary' => 'A `$ref` points to a missing target, a file outside the allowed root, a remote document that is not allowed, or forms a cycle that never reaches another value. In a test run, a missing target fails only the operations that reach it, and the PHPUnit extension prints this code as a warning when the run starts.',
            'causes' => [
                'A typo in the pointer.',
                'A remote `$ref` without `--allow-remote-refs`.',
                'A local file outside `--local-ref-root`.',
                'A schema that includes itself through `allOf`, `anyOf`, `oneOf`, `not` or `if`. A recursive schema that reaches itself through a property or an array item is supported.',
                'A base schema that lists its subtypes in `oneOf` while each subtype includes the base through `allOf`.',
            ],
            'fix' => [
                'Fix the pointer.',
                'Bundle the spec, or allow the exact remote host or local root.',
                'Move the self-reference under `properties` or `items`.',
                'For a base with subtypes, keep either the `oneOf` on the base or the `allOf` in the subtypes, and put the union in a separate wrapper schema.',
            ],
            'do_not' => 'Do not widen the allowed reference root beyond the directory you trust.',
        ],
        'GSO306' => [
            'title' => 'Spec structure is invalid',
            'summary' => 'A node has the wrong shape for OpenAPI (for example `paths` is not an object, or a discriminator is inconsistent). Runtime validation fails on the same node.',
            'causes' => ['A hand edit broke a node.', 'A generator emitted an invalid node.', 'A schema keyword holds a value JSON Schema does not allow, such as a boolean `exclusiveMinimum` under OpenAPI 3.1.'],
            'fix' => ['Fix the node the message names.'],
            'do_not' => 'Do not disable discriminator enforcement only to make doctor pass.',
        ],
        'GSO307' => [
            'title' => 'Schema keyword or format is not enforced',
            'summary' => 'The spec uses a keyword or format Gesso does not enforce, so values that violate it pass.',
            'causes' => ['A vendor format, or a keyword outside the selected dialect.'],
            'fix' => ['Accept the gap knowingly, or express the rule with a keyword Gesso enforces (`pattern`, `enum`, ...).'],
            'do_not' => 'Do not assume the constraint is tested.',
        ],
        'GSO308' => [
            'title' => 'Spec feature is not validated',
            'summary' => 'Doctor reports a feature Gesso skips (for example a callback nested in a webhook, `webhooks` in an OpenAPI 3.0 document, or an unvalidatable security scheme). This is reported as `skipped`, not as an error.',
            'causes' => ['The spec uses a feature outside what runtime validation checks.'],
            'fix' => ['See the supported-features page. For security schemes, acknowledge them in `validation.acknowledged_unvalidatable_schemes`.'],
            'do_not' => 'Do not read a clean doctor run as proof that skipped features are tested.',
        ],
        'GSO309' => [
            'title' => 'Optional dependency is missing',
            'summary' => 'An option needs a package that is not installed.',
            'causes' => ['`--allow-remote-refs` without a PSR-18 HTTP client.'],
            'fix' => ['Install the package the message names.'],
            'do_not' => 'Do not drop the option if the spec needs it; bundle the spec instead.',
        ],
        'GSO310' => [
            'title' => 'Configuration is inconsistent with the spec',
            'summary' => '`gesso.php` or the doctor options name a spec, prefix, or setting the runtime would reject or never use.',
            'causes' => ['A `spec.names` entry that leaves `spec.base_path`.', 'A stale `spec.strip_prefixes` or `spec.default`.'],
            'fix' => ['Fix the configuration key the message names.'],
            'do_not' => 'Do not delete the key without checking what it was for.',
        ],
        'GSO311' => [
            'title' => 'Spec is invalid',
            'summary' => 'The loader rejected the spec for a reason that has no more specific code.',
            'causes' => ['See the message.'],
            'fix' => ['Fix the spec as the message describes.'],
            'do_not' => 'Do not skip the spec; runtime validation rejects it the same way.',
        ],
        'GSO312' => [
            'title' => 'Spec uses a construct with limited support',
            'summary' => 'The spec loads, but uses a construct Gesso handles with a documented limitation.',
            'causes' => ['A construct listed under known limitations.'],
            'fix' => ['Read the warning and the supported-features page.'],
            'do_not' => 'Do not ignore the warning without reading the limitation.',
        ],
        'GSO313' => [
            'title' => 'Doctor failed internally',
            'summary' => 'Doctor hit an unexpected error while analysing the spec.',
            'causes' => ['A bug in Gesso.'],
            'fix' => ['Report it with the spec and the stack trace at <https://github.com/studio-design/gesso/issues>.'],
            'do_not' => 'Do not assume the spec is fine; the check did not complete.',
        ],
        'GSO314' => [
            'title' => 'Example does not match its schema',
            'summary' => 'An `example` or `examples` value fails validation against the schema it illustrates. This is reported as a `warning`: the spec is enforceable, but the example drifted from it.',
            'causes' => ['The schema changed and the example was not updated.', 'The example was written by hand and has a typo or a wrong type.', 'A YAML spec writes a date-time unquoted in a spelling that is not kept (`2024-01-01 12:00:00` is read as `2024-01-01T12:00:00`), so quote it.'],
            'fix' => ['Example wrong: update it to a value the schema accepts.', 'Schema wrong: fix the schema, then re-run your tests.'],
            'do_not' => 'Do not delete the example only to silence doctor; generated docs, mocks, and SDKs read it.',
        ],
        'GSO315' => [
            'title' => 'Enum component is not referenced by any operation',
            'summary' => 'A `components.schemas` entry with an `enum` array is not reached through `$ref` from any operation under `paths` or `webhooks`, and no operation holds an identical copy of it. This is reported as a `warning`: enum drift still binds a backed enum to the component, so it checks values against a schema the API does not use.',
            'causes' => ['The operations that used the enum were removed or now use another component.', 'The operations declare the values inline, in a schema that differs from the component.'],
            'fix' => ['Still part of the contract: reference the component from the operations that carry the value.', 'Dead: remove the component, and the `#[BoundToOpenApiEnum]` attribute that names it.'],
            'do_not' => 'Do not delete a component a backed enum still binds to without removing the binding: an attribute binding then fails with `ComponentNotFound`, and a name match silently stops checking unless that binding is already recorded in `baseline.enum_bindings`.',
        ],
        'GSO401' => [
            'title' => 'Changed operation is not covered',
            'summary' => '`coverage:gate` found a response whose operation changed against the base spec, and no test validated it successfully in this run.',
            'causes' => ['The pull request changed an operation and added no test for it.', 'The coverage document is from another run or another spec (`--spec-name`).'],
            'fix' => ['Add a test that validates the listed response.', 'Check that `--coverage` comes from this run.'],
            'do_not' => 'Do not exclude the operation or point `--base-spec` at the changed spec to pass the gate.',
        ],
        'GSO402' => [
            'title' => 'Coverage is below the threshold',
            'summary' => 'Endpoint, response, or SDK exercise coverage is below the configured `coverage.min_coverage` threshold. The run exits 1 unless `coverage.min_coverage.strict` is false.',
            'causes' => ['New operations without tests.', 'A partial test run.', 'Responses with no passing observation and at least one failing one (marked `!` in the report). They have a test; common with a violation baseline.'],
            'fix' => ['Add tests for the uncovered responses the report lists.', 'Run the full suite before gating.', 'Violated responses: fix the violation so that one observation passes.'],
            'do_not' => 'Do not lower the threshold to the current number; consider a coverage baseline, which fails on new gaps by name.',
        ],
        'GSO403' => [
            'title' => 'Response is not covered and not in the coverage baseline',
            'summary' => 'A declared response was not validated in this run and is not listed in the coverage baseline file.',
            'causes' => ['A new response in the spec without a test.', 'A test that used to cover it was removed or skipped.', 'No observation of the response passed validation and at least one failed (a violated row). The failure may be for a Content-Type the spec does not declare.'],
            'fix' => ['Add a test that validates the response.'],
            'do_not' => 'Do not regenerate the coverage baseline (`GESSO_BASELINE_GENERATE=1`) only to accept the gap.',
        ],
        'GSO404' => [
            'title' => 'Coverage baseline entry is covered now',
            'summary' => 'A response listed in the coverage baseline was validated in this run, so the entry is stale.',
            'causes' => ['A test now covers the response.'],
            'fix' => ['Remove the entry, or regenerate the baseline with `GESSO_BASELINE_GENERATE=1`.'],
            'do_not' => 'Do not set `baseline_stale.coverage` to `off` to hide stale entries.',
        ],
        'GSO405' => [
            'title' => 'Parallel run is incomplete',
            'summary' => 'A worker failed to write its coverage sidecar, or the number of sidecars differs from `--expect-sidecars`, so the merged report would be wrong.',
            'causes' => ['A worker crashed or was cancelled.', 'Sidecars from another run are in the directory.', 'A wrong `--expect-sidecars` count.'],
            'fix' => ['Re-run the failed shard.', 'Use `GESSO_RUN_ID` to keep runs apart.', 'Correct `--expect-sidecars`.'],
            'do_not' => 'Do not delete the failure markers or drop `--expect-sidecars` to make the merge pass.',
        ],
        'GSO406' => [
            'title' => 'No coverage was recorded',
            'summary' => 'The run validated no response, so no coverage gate can be evaluated. It fails the run when a coverage threshold is configured (unless `coverage.min_coverage.strict` is false) or the coverage baseline is configured, and is a warning otherwise.',
            'causes' => ['The PHPUnit extension is not registered.', 'The workers wrote no sidecars, or the merge reads the wrong directory.', 'No test calls an assertion.'],
            'fix' => ['Register the extension and check `coverage.sidecar_dir`.'],
            'do_not' => 'Do not set `coverage.min_coverage.strict` to false to make this pass.',
        ],
        'GSO407' => [
            'title' => 'Baseline gained entries',
            'summary' => '`baseline:diff` found a violation or uncovered response in the baseline file that the base revision\'s file does not list.',
            'causes' => [
                'The baseline was regenerated with `GESSO_BASELINE_GENERATE=1` to make a failing run pass.',
                'An entry was added by hand.',
                'A spec or path was renamed, so its entries have a new identity.',
            ],
            'fix' => [
                'Fix the violation, or cover the response with a test, and remove the entry.',
                'If the growth is intended, ask a maintainer to approve it; the CI job then passes `--allow-growth`.',
            ],
            'do_not' => 'Do not add `--allow-growth` to the CI command yourself, point `--base` at the head file, or remove the check to make this pass.',
        ],
        'GSO408' => [
            'title' => 'Enum binding in the baseline no longer holds',
            'summary' => 'A backed enum listed in the enum binding baseline (`baseline.enum_bindings`) no longer binds to the component the file records: it is unbound, binds to another component, or is no longer under `enum_drift.scan_namespaces`. This fails the run whatever `enum_drift.fail_on_drift` says.',
            'causes' => ['The component was renamed or removed, so a name match silently stopped.', 'An `Enum`-suffixed component now matches instead of the recorded one.', 'The enum was moved, renamed, or deleted.'],
            'fix' => ['Restore or rename the component, or bind the enum with `#[BoundToOpenApiEnum(component: ...)]`.', 'If the change is intended, regenerate the baseline with `GESSO_BASELINE_GENERATE=1`.'],
            'do_not' => 'Do not regenerate the baseline before checking that the enum should really stop being checked.',
        ],
        'GSO409' => [
            'title' => 'Bound enum is not in the enum binding baseline',
            'summary' => 'A backed enum binds to a component but is not listed in the enum binding baseline, so losing that binding later would go unnoticed. Reported per `baseline_stale.enum_bindings`: a note by default, a failure with `fail`.',
            'causes' => ['A new enum or a new component name match since the baseline was generated.'],
            'fix' => ['Regenerate the baseline with `GESSO_BASELINE_GENERATE=1` and commit it.'],
            'do_not' => 'Do not set `baseline_stale.enum_bindings` to `off` to hide new bindings.',
        ],
        'GSO410' => [
            'title' => 'Validated response has an unconstrained schema',
            'summary' => 'The share of validated responses whose schema constrains the body is below `coverage.min_coverage.constrained_response`. A response validated only against `{}`, a missing `schema`, an annotation-only schema, or an untyped `additionalProperties: true` counts as covered but unconstrained.',
            'causes' => ['The spec declares the response without describing its body.'],
            'fix' => ['Describe the response body in the spec: its type, properties, and `required` fields. The coverage report marks the unconstrained rows.'],
            'do_not' => 'Do not lower the threshold or replace the schema with one that still accepts any body to make this pass.',
        ],
        'GSO411' => [
            'title' => 'Changed response has no direct validation on record',
            'summary' => '`coverage:gate --require-direct-validation` found a changed response that tests validated only through another declaration: a response matched it, but the validator selected a more specific status (`200` over `2XX`, either over `default`) or no content entry, so this declaration\'s schema was never checked.',
            'causes' => [
                'Every tested status has an explicit code or range that takes precedence, so the changed range or `default` is never selected.',
                'The only response sent a Content-Type the operation does not declare.',
                'The coverage document was written by a Gesso version that does not record `directly_validated`.',
            ],
            'fix' => [
                'Add a test that returns a status and content type this declaration is selected for.',
                'If the coverage document has no `directly_validated` field, rebuild it with this version of Gesso.',
            ],
            'do_not' => 'Do not drop `--require-direct-validation` or point `--base-spec` at the changed spec to pass the gate.',
        ],
        'GSO412' => [
            'title' => 'Coverage report was collected against a different spec',
            'summary' => '`coverage:gate --require-spec-digest` found that the coverage document was collected against a spec the gate would read as changed from `--spec`, or merges workers that disagree on it.',
            'causes' => ['A CI cache restored a coverage report from an earlier revision.', 'A file the spec references changed after the tests ran.', 'Parallel workers ran against different checkouts.'],
            'fix' => ['Re-run the tests against this revision and gate the new report.', 'Key a cached report on the spec files, `$ref` targets included.'],
            'do_not' => 'Do not drop `--require-spec-digest` to reuse a report from another revision: it can approve a response the current schema rejects.',
        ],
        'GSO413' => [
            'title' => 'Coverage report does not record its spec',
            'summary' => '`coverage:gate --require-spec-digest` found no spec digest it can compare in the coverage document.',
            'causes' => ['`coverage.spec_digest` is off.', 'The report was written by an older Gesso, or by another Gesso version than the gate.', 'A parallel worker did not record the digest, or its spec no longer loaded.'],
            'fix' => ['Enable `coverage.spec_digest` and rebuild the report with this version of Gesso, every worker on the same version.'],
            'do_not' => 'Do not hand-edit `spec_digest` into the report: the digest is the evidence.',
        ],
        'GSO414' => [
            'title' => 'Violation baseline entry no longer occurs',
            'summary' => 'A violation listed in the violation baseline did not occur in this run, so the entry is stale. Reported per `baseline_stale.violations`: a note by default, a failure with `fail`.',
            'causes' => ['The violation was fixed.', 'The test that met it was removed, or no longer reaches the assertion.'],
            'fix' => ['Remove the listed entries from the baseline file.', 'If a test was lost by mistake, restore it.'],
            'do_not' => 'Do not set `baseline_stale.violations` to `off` to hide stale entries.',
        ],
        'GSO415' => [
            'title' => 'Removed violation baseline entry still occurs',
            'summary' => 'A parallel worker met a violation that its baseline listed, but the baseline file the merge reads no longer lists it. The next run fails on it. Reported per `baseline_stale.violations`: a note by default, a failure with `fail`.',
            'causes' => ['The entry was removed before the violation was fixed.', 'The workers and the merge read different baseline files.'],
            'fix' => ['Fix the violation the entry describes.', 'If the entry was removed by mistake, put it back.', 'Point the workers and the merge at the same file.'],
            'do_not' => 'Do not regenerate the baseline only to bring the entry back.',
        ],
        'GSO416' => [
            'title' => 'Baseline was not generated',
            'summary' => 'A run with `GESSO_BASELINE_GENERATE=1`, or the merge after it, did not write the baseline file, because the file would have been incomplete or had nowhere to go.',
            'causes' => [
                'Only part of the suite ran, or some tests ran in separate processes.',
                'The run recorded no coverage, or the workers wrote no sidecars.',
                'Some workers ran without `GESSO_BASELINE_GENERATE=1`, or on another Gesso version.',
                'The merge was not given `--baseline="violations=<path>"`.',
            ],
            'fix' => [
                'Run the whole suite in every worker with `GESSO_BASELINE_GENERATE=1` and the same Gesso version, then merge with `--baseline`.',
                'If tests in separate processes are the cause, use PHPUnit 13.4 or later, or run them in the main process.',
            ],
            'do_not' => 'Do not write the baseline file by hand from a partial run: later runs fail on every entry it misses.',
        ],
        'GSO417' => [
            'title' => 'Worker sidecars lack the data a gate needs',
            'summary' => '`coverage:merge` was asked to evaluate a strict gate or the SDK exercise threshold, but some or all workers recorded nothing for it. A strict gate set to `warn`, or a threshold with `coverage.min_coverage.strict` set to false, only gets a warning.',
            'causes' => [
                'The workers loaded a `gesso.php` in which the setting is `off`.',
                'A worker ran another Gesso version than the merge.',
                'The workers wrote no sidecars, or the merge reads the wrong directory.',
            ],
            'fix' => [
                'Turn the setting on in the `gesso.php` the workers load, and run every worker on the Gesso version of the merge.',
                'Check that `coverage.sidecar_dir` and `--sidecar-dir` name the same directory.',
            ],
            'do_not' => 'Do not turn the gate off in the merge to make this pass.',
        ],
        'GSO418' => [
            'title' => 'Recorded exchange no longer satisfies the spec',
            'summary' => '`traffic:check` found a recorded request or response that the base spec accepts and this spec does not: this spec rejects it, or no longer declares a property the response carries. A client that works today can break.',
            'causes' => [
                'An operation, a status, or a response property was removed from the spec.',
                'A request or response schema became stricter, such as a new required field or a shorter `enum`.',
            ],
            'fix' => [
                'If the change is not intended, restore what the finding names in the spec.',
                'If it is intended, ship it as a breaking change: update the implementation and the tests, delete the traffic directory, and record again.',
            ],
            'do_not' => 'Do not point `--base-spec` at the changed spec or delete lines from the recorded traffic to make this pass.',
        ],
        'GSO419' => [
            'title' => 'Spec accepts a response the base spec rejects',
            'summary' => '`traffic:check` found a recorded response that the base spec rejects and this spec accepts. A client written to the base spec may not handle it.',
            'causes' => [
                'A value was added to a response `enum`, or a response property became nullable, optional, or another type.',
                'The implementation returned the response before the spec allowed it, and the spec was corrected.',
            ],
            'fix' => [
                'If the response is not intended, restore the response schema and correct the implementation.',
                'If it is intended, check that existing clients can handle it, and ship it as a breaking change.',
            ],
            'do_not' => 'Do not point `--base-spec` at the changed spec or delete lines from the recorded traffic to make this pass.',
        ],
        'GSO420' => [
            'title' => 'Rule baseline entry is no longer reported',
            'summary' => '`gesso:rules` no longer finds a mismatch that the rule baseline lists, so the entry is stale. Reported per `baseline_stale.rules`: a note by default, a failure with `fail`.',
            'causes' => [
                'The rule or the schema was corrected.',
                'The route, the operation, or the field was removed or renamed.',
                'The rules of the FormRequest can no longer be read, so the field is not compared; the report lists it under "Not analysed".',
            ],
            'fix' => ['Remove the listed entries from the baseline file, or regenerate it with `GESSO_BASELINE_GENERATE=1 php artisan gesso:rules`.'],
            'do_not' => 'Do not set `baseline_stale.rules` to `off` to hide stale entries.',
        ],
        'GSO501' => [
            'title' => 'Always-present response field is not required',
            'summary' => 'Strict-required detection saw a field in every observed response, but the schema does not list it in `required`.',
            'causes' => ['The spec under-declares `required`.'],
            'fix' => ['Spec wrong: add the field to `required`.', 'If the field is really optional, add a test whose response omits it.'],
            'do_not' => 'Do not switch `strict.required.run` to `off` to silence the report.',
        ],
        'GSO502' => [
            'title' => 'Undocumented response property was observed',
            'summary' => 'Strict additional-properties detection saw a response property the schema does not declare.',
            'causes' => ['The application returns fields the spec does not document.'],
            'fix' => ['Spec wrong: document the property.', 'Implementation wrong: stop returning it.'],
            'do_not' => 'Do not switch `strict.additional_properties.run` to `off` to silence the report.',
        ],
        'GSO601' => [
            'title' => 'PHP enum and spec enum differ',
            'summary' => 'A backed PHP enum and the `components.schemas` enum it binds to do not list the same values. The message lists the values only one side has. A failure by default, a warning with `enum_drift.fail_on_drift` set to `false`.',
            'causes' => [
                'A case was added to or removed from the PHP enum without the spec, or the other way around.',
                'The enum has the name of a component it was never meant to match.',
            ],
            'fix' => [
                'Spec wrong: update the `enum` array of the component.',
                'Implementation wrong: add or remove the case in the PHP enum.',
                'If the two only share a name, rename one of them.',
            ],
            'do_not' => 'Do not set `enum_drift.fail_on_drift` to `false` or remove the namespace from `enum_drift.scan_namespaces` to make this pass.',
        ],
        'GSO602' => [
            'title' => 'Enum binding cannot be resolved',
            'summary' => 'A PHP enum could not be compared with the spec, because its binding does not lead to a list of values. It fails the run whatever `enum_drift.fail_on_drift` says.',
            'causes' => [
                '`#[BoundToOpenApiEnum]` names a component that no configured spec defines with an `enum` array, or has no valid argument.',
                'The `enum` of the component is not an array, or holds a value other than a string or an integer.',
                'Two specs define the component with different values.',
                'No Composer class loader is registered, so the enums cannot be found.',
            ],
            'fix' => [
                'Correct the component name in `#[BoundToOpenApiEnum(component: ...)]`, or the `enum` array in the spec.',
                'If two specs disagree, give the component the same values in both.',
            ],
            'do_not' => 'Do not remove the attribute to make this pass: the enum would no longer be checked.',
        ],
        'GSO611' => [
            'title' => 'Registered route is not in the spec',
            'summary' => '`gesso:routes` found a route that no operation in the selected specs describes, or a route with an HTTP method the specs do not declare. It fails the command with `--fail-on-undocumented`.',
            'causes' => [
                'The route was added without its operation.',
                'The path differs from the spec, or `spec.strip_prefixes` does not remove the prefix the routes have.',
                'The route is internal, or belongs to a spec that was not selected.',
                'The route uses a custom HTTP method the spec does not list under `additionalOperations`.',
            ],
            'fix' => [
                'Spec wrong: add the operation.',
                'Implementation wrong: correct or remove the route.',
                'If the route is not part of the API, narrow the comparison with `--prefix`, or list its name in `excluded_route_names` of `laravel.route_parity` or `symfony.route_parity`.',
            ],
            'do_not' => 'Do not exclude a public route to make this pass: tests against it have no contract to check.',
        ],
        'GSO612' => [
            'title' => 'Spec operation has no route',
            'summary' => '`gesso:routes` found an operation in the spec that no registered route implements. It fails the command with `--fail-on-unimplemented`.',
            'causes' => [
                'The operation is not implemented yet, or its route was removed.',
                'The path or method differs from the route, or `spec.strip_prefixes` does not remove the prefix the routes have.',
                'A route filter, such as `--prefix`, left the route out.',
                'Another service implements the operation.',
            ],
            'fix' => [
                'Implementation wrong: add or correct the route.',
                'Spec wrong: remove or correct the operation.',
                'If another service implements it, list it in `external_operation_ids` or `external_openapi_paths` of `laravel.route_parity` or `symfony.route_parity`.',
            ],
            'do_not' => 'Do not list an operation as external when this application should serve it.',
        ],
        'GSO613' => [
            'title' => 'Route does not match exactly one operation',
            'summary' => '`gesso:routes` cannot tell which operation a route implements: it matches several operations of one spec, or it is a Laravel fallback route. It fails the command with `--fail-on-ambiguous`.',
            'causes' => [
                'Two path templates in the spec match the same route.',
                'The application registers a fallback route.',
            ],
            'fix' => [
                'Make the paths in the spec or the routes distinct, so that each route has one operation.',
                'If the fallback route is intended, list its name in `excluded_route_names` of `laravel.route_parity` or `symfony.route_parity`.',
            ],
            'do_not' => 'Do not drop `--fail-on-ambiguous` to make this pass: the route is not compared with any operation.',
        ],
        'GSO621' => [
            'title' => 'FormRequest rule and request schema disagree',
            'summary' => '`gesso:rules` found a field that the `rules()` of a FormRequest and the request schema in the spec restrict differently, and the rule baseline does not list it. `rule_stricter` means that the server rejects a value the spec allows, `spec_stricter` that the server accepts a value the spec forbids.',
            'causes' => [
                'A rule was changed without the spec, or the other way around.',
                'A field was added on one side only.',
            ],
            'fix' => [
                'Spec wrong: change the request schema to what the rule enforces.',
                'Implementation wrong: change the rule to what the schema says.',
            ],
            'do_not' => 'Do not regenerate the rule baseline (`GESSO_BASELINE_GENERATE=1`) only to accept a new mismatch.',
        ],
        'GSO631' => [
            'title' => 'Generated PHPStan aliases are out of date',
            'summary' => '`phpstan:aliases --check` found that the alias file is missing, or differs from what the command would write for the spec now.',
            'causes' => [
                'The spec changed and the file was not generated again.',
                'The file was edited by hand, or not committed.',
                'The file was written with another `--prefix` or by another Gesso version.',
            ],
            'fix' => ['Run the same command without `--check` and commit the file.'],
            'do_not' => 'Do not edit the alias file by hand: the next run overwrites it.',
        ],
        'GSO901' => [
            'title' => 'Setting is missing, invalid, or contradicts another',
            'summary' => 'A setting in `gesso.php`, the PHPUnit `config` parameter, or a `coverage:merge` flag cannot be used as written. The message names it; a `gesso.php` that cannot be read at all is `GSO010`. It stops the run, except for a bad `coverage:merge --min-coverage` value with `strict=false`, which is a warning and turns that threshold off.',
            'causes' => [
                'A key Gesso does not know, or a value of the wrong type or outside the accepted ones.',
                'A setting that needs another one, such as `baseline_stale.violations` without `baseline.violations`.',
                'A v2 PHPUnit parameter that moved to `gesso.php`.',
                'A required flag of `coverage:merge` is missing, such as `--spec-base-path`.',
            ],
            'fix' => [
                'Correct the setting the message names; `docs/configuration.md` lists every key.',
                'If v2 settings are left, run `vendor/bin/gesso config:migrate`.',
            ],
            'do_not' => 'Do not delete the setting only to make the run start: a gate it configured would be off without a word.',
        ],
    ];

    private function __construct() {}

    /** The code for a validator issue; a keyword without its own code falls back to the category's. */
    public static function forIssue(string $category, ?string $keyword): ?string
    {
        $codes = self::ISSUE_CODES[$category] ?? null;
        if ($codes === null) {
            return null;
        }

        return $codes[$keyword ?? ''] ?? $codes[''];
    }

    public static function forDoctor(string $category): ?string
    {
        return self::DOCTOR_CODES[$category] ?? null;
    }

    /** @return null|FailureCode */
    public static function find(string $code): ?array
    {
        return self::CODES[strtoupper($code)] ?? null;
    }

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::CODES);
    }

    public static function docsUrl(string $code): string
    {
        return self::DOCS_URL . '#' . strtolower($code);
    }

    /** How a code is shown in human-readable output: `[GSO212]`. */
    public static function tag(string $code): string
    {
        return '[' . $code . ']';
    }

    /** What emits a code, for `gesso explain` and the generated page. */
    /** The message of an error that stops a `gesso:*` framework command, with its code when it has one. */
    public static function describe(Throwable $e): string
    {
        $code = match (true) {
            $e instanceof InvalidGessoConfigurationException => $e->failureCode,
            $e instanceof SpecFileNotFoundException, $e instanceof InvalidOpenApiSpecException => 'GSO011',
            default => null,
        };

        return ($code === null ? '' : self::tag($code) . ' ') . $e->getMessage();
    }

    public static function source(string $code): string
    {
        $issue = [];
        foreach (self::ISSUE_CODES as $category => $keywords) {
            foreach ($keywords as $keyword => $candidate) {
                if ($candidate === $code) {
                    $issue[] = $keyword === '' ? "`{$category}`" : "`{$category}` with keyword `{$keyword}`";
                }
            }
        }
        if ($issue !== []) {
            return 'Validator issue category ' . implode(' or ', $issue) . '.';
        }
        $doctor = array_keys(self::DOCTOR_CODES, $code, true);
        if ($doctor !== []) {
            return "`gesso doctor` issue category `{$doctor[0]}`.";
        }

        return 'Emitted by ' . (self::SOURCES[$code] ?? 'Gesso') . '.';
    }

    /**
     * The `docs/failure-codes.md` page. A test fails when the committed page drifts from this.
     */
    public static function markdown(): string
    {
        $lines = [
            '# Failure codes',
            '',
            '<!-- Generated from src/Internal/FailureCatalogue.php by `php scripts/generate-failure-codes-doc.php`. Do not edit by hand. -->',
            '',
            'Validator issues, `gesso doctor` diagnostics, the coverage and strict gate verdicts, parity',
            'findings between code and spec, and configuration, file, and spec errors carry a stable',
            'failure code. Text output shows it as `[GSO212]`;',
            'JSON output has `code` and `docs_url` fields. `vendor/bin/gesso explain GSO212` prints',
            'the entry below in the terminal, and `--format=json` prints it for tools and agents.',
            '',
            'Codes are a compatibility surface ([versioning](versioning.md)). A code keeps its',
            'meaning for the whole major line and is never reused; new codes may appear in minor',
            'releases. Ranges group the codes: `GSO0xx` general, `GSO1xx` request validation,',
            '`GSO2xx` response validation, `GSO3xx` doctor, `GSO4xx` coverage and baseline gates and merge,',
            '`GSO5xx` strict contract gates, `GSO6xx` static parity between code and spec,',
            '`GSO9xx` configuration. `GSO7xx` and `GSO8xx` are reserved.',
            '',
            'A mistake in how a command was typed (an unknown option, a missing or bad value) has no code:',
            'the message and the usage text printed with it say what to fix. The `FATAL` lines of',
            '`coverage:merge` are the exception and carry `GSO901`. A file or spec that cannot be read or',
            'written has a code, `GSO010` or `GSO011`, also when the usage text follows.',
        ];

        $byRange = [];
        foreach (self::CODES as $code => $entry) {
            $byRange[(int) $code[3]][$code] = $entry;
        }
        ksort($byRange);

        foreach ($byRange as $range => $entries) {
            $lines[] = '';
            $lines[] = '## ' . self::RANGES[$range];
            foreach ($entries as $code => $entry) {
                $lines[] = '';
                $lines[] = '### ' . $code;
                $lines[] = '';
                $lines[] = "**{$entry['title']}.** {$entry['summary']}";
                $lines[] = '';
                $lines[] = self::source($code);
                $lines[] = '';
                $lines[] = 'Common causes:';
                $lines[] = '';
                foreach ($entry['causes'] as $cause) {
                    $lines[] = '- ' . $cause;
                }
                $lines[] = '';
                $lines[] = 'How to fix:';
                $lines[] = '';
                foreach ($entry['fix'] as $fix) {
                    $lines[] = '- ' . $fix;
                }
                $lines[] = '';
                $lines[] = $entry['do_not'];
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Codes close to an unknown one, for `gesso explain`'s exit-2 message.
     *
     * @return list<string>
     */
    public static function suggest(string $code): array
    {
        $code = strtoupper($code);
        if (!str_starts_with($code, 'GSO')) {
            $code = 'GSO' . $code;
        }

        $distances = [];
        foreach (self::codes() as $candidate) {
            $distance = levenshtein($candidate, $code);
            if ($distance <= 2) {
                $distances[$candidate] = $distance;
            }
        }
        asort($distances);

        return array_slice(array_keys($distances), 0, 3);
    }
}
