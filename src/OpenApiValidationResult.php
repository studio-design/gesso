<?php

declare(strict_types=1);

namespace Studio\Gesso;

use InvalidArgumentException;

use function array_values;
use function count;
use function implode;

final readonly class OpenApiValidationResult
{
    /**
     * Private so the three factories (success / failure / skipped) are the
     * only way to construct a result. The outcome enum narrows the legal
     * state space to exactly those three cases — errors are only attached
     * to Failure, and skipReason is only attached to Skipped.
     *
     * `matchedStatusCode` is the spec response key (e.g. `"200"`, `"5XX"`,
     * `"default"`) that the validator selected, or null when no spec response
     * was matched (path/method-not-found failures, or skipped responses where
     * the lookup happens by literal status before any spec key is consulted —
     * in that case the literal status string is reported instead so coverage
     * can still pin the actually-exercised status).
     *
     * `matchedContentType` is the spec media-type key (with the spec author's
     * original casing) the body was checked against, or null when no body
     * lookup occurred (204, non-JSON-only specs, content-type-not-in-spec
     * failures, and most skipped responses). A Skipped result carries it
     * only for the issue #254 case — a non-JSON media type whose declared
     * `schema` this JSON-Schema engine cannot evaluate.
     *
     * `issues` mirrors `errors` one-to-one (guarded in
     * {@see self::failure()}).
     *
     * `specName` / `matchedMethod` name the spec and the HTTP method (as
     * passed, not normalized) the validator checked. The validators set them
     * through the factories' trailing arguments; a result built without them
     * reports null.
     *
     * @param string[] $errors
     * @param list<ValidationIssue> $issues
     */
    private function __construct(
        private OpenApiValidationOutcome $outcome,
        private array $errors = [],
        private ?string $matchedPath = null,
        private ?string $skipReason = null,
        private ?string $matchedStatusCode = null,
        private ?string $matchedContentType = null,
        private array $issues = [],
        private bool $truncated = false,
        private ?string $specName = null,
        private ?string $matchedMethod = null,
    ) {}

    public static function success(
        ?string $matchedPath = null,
        ?string $matchedStatusCode = null,
        ?string $matchedContentType = null,
        ?string $specName = null,
        ?string $matchedMethod = null,
    ): self {
        return new self(
            OpenApiValidationOutcome::Success,
            [],
            $matchedPath,
            null,
            $matchedStatusCode,
            $matchedContentType,
            specName: $specName,
            matchedMethod: $matchedMethod,
        );
    }

    /**
     * Reject `failure([])` so a Failure always carries at least one error
     * message. Without this guard, `errorMessage()` would return an empty
     * string and the Failure would surface as a silent assertion failure.
     * `non-empty-array` surfaces empty-literal callers in PHPStan; the
     * runtime guard covers consumers without static analysis.
     *
     * Contract note: only literal emptiness (`$errors === []`) is rejected.
     * Vacuous string entries such as `['']`, `['   ']`, or `['', '']` are
     * NOT rejected — the caller is responsible for emitting meaningful,
     * non-empty error messages. This keeps the guard cheap and avoids
     * `trim()`-based heuristics whose correctness depends on validator
     * output conventions (e.g. whether multi-line error messages may
     * legitimately begin with whitespace). If a future validator is
     * observed to emit whitespace-only errors in practice, tightening
     * this guard (e.g. rejecting all-blank arrays) can be reconsidered.
     *
     * `$issues` is required in practice and must mirror `$errors` exactly —
     * same count, and `issues[$i]->message === errors[$i]` — so the two views
     * can never drift apart. It keeps its default so the signature stays the
     * one 2.x callers use; leaving it out throws.
     *
     * `$truncated` says `max_errors` may have kept the validator from
     * collecting every schema violation; see {@see self::isTruncated()}.
     *
     * @param non-empty-array<string> $errors
     * @param list<ValidationIssue> $issues
     *
     * @throws InvalidArgumentException when $errors or $issues is empty, or $issues does not mirror $errors
     */
    public static function failure(
        array $errors,
        ?string $matchedPath = null,
        ?string $matchedStatusCode = null,
        ?string $matchedContentType = null,
        array $issues = [],
        bool $truncated = false,
        ?string $specName = null,
        ?string $matchedMethod = null,
    ): self {
        // @phpstan-ignore-next-line identical.alwaysFalse — PHPDoc bound is not enforced at runtime; keep guard for consumers without static analysis
        if ($errors === []) {
            throw new InvalidArgumentException(
                'OpenApiValidationResult::failure() requires at least one error message.',
            );
        }

        if ($issues === []) {
            throw new InvalidArgumentException(
                'OpenApiValidationResult::failure() requires `issues:`, one ValidationIssue per error with the same message.',
            );
        }

        $errorList = array_values($errors);
        if (count($issues) !== count($errorList)) {
            throw new InvalidArgumentException(
                'OpenApiValidationResult::failure() issues must mirror errors one-to-one (count mismatch).',
            );
        }
        foreach ($issues as $index => $issue) {
            if ($issue->message !== $errorList[$index]) {
                throw new InvalidArgumentException(
                    'OpenApiValidationResult::failure() issues must mirror errors one-to-one (message mismatch at index ' . $index . ').',
                );
            }
        }

        return new self(
            OpenApiValidationOutcome::Failure,
            $errors,
            $matchedPath,
            null,
            $matchedStatusCode,
            $matchedContentType,
            $issues,
            $truncated,
            $specName,
            $matchedMethod,
        );
    }

    /**
     * Represents a response whose body was intentionally not validated (e.g. a
     * 5xx production error that the spec does not document). isValid() stays
     * true so callers that gate on it (e.g. PHPUnit assertions) treat the
     * result as non-failing; isSkipped() / outcome() distinguish it from a
     * genuine successful schema match.
     *
     * `matchedStatusCode` for a skipped result is the literal HTTP status
     * string (e.g. `"503"`), not a spec range key — skipping happens before
     * the spec response map is consulted. Coverage tracking reconciles the
     * literal status against any spec range keys (`5XX`/`5xx`/`default`) at
     * compute time, marking the spec-declared response as `skipped`.
     *
     * `matchedContentType` is null for most skip cases (status-code skip,
     * non-JSON-only specs with no Content-Type header — no spec media-type
     * key was resolved). It carries the spec media-type key only when the
     * skip happened *after* a content-type lookup matched a declared key:
     * the "non-JSON media type with an unvalidatable `schema`" case (issue
     * #254, request and response sides), where it lets coverage record the
     * response skip against that exact media-type row instead of the
     * wildcard bucket, and the documented-4xx
     * request downgrade (issue #179), where it preserves the request
     * media-type key the body validator resolved before the downgrade so
     * adapters can still tag their `request.body` issues with it.
     */
    public static function skipped(
        ?string $matchedPath = null,
        ?string $reason = null,
        ?string $matchedStatusCode = null,
        ?string $matchedContentType = null,
        ?string $specName = null,
        ?string $matchedMethod = null,
    ): self {
        return new self(
            OpenApiValidationOutcome::Skipped,
            [],
            $matchedPath,
            $reason,
            $matchedStatusCode,
            $matchedContentType,
            specName: $specName,
            matchedMethod: $matchedMethod,
        );
    }

    public function outcome(): OpenApiValidationOutcome
    {
        return $this->outcome;
    }

    public function isValid(): bool
    {
        return match ($this->outcome) {
            OpenApiValidationOutcome::Success, OpenApiValidationOutcome::Skipped => true,
            OpenApiValidationOutcome::Failure => false,
        };
    }

    public function isSkipped(): bool
    {
        return $this->outcome === OpenApiValidationOutcome::Skipped;
    }

    /** @return string[] */
    public function errors(): array
    {
        return $this->errors;
    }

    public function errorMessage(): string
    {
        return implode("\n", $this->errors);
    }

    /**
     * Structured view of {@see self::errors()}, one issue per error string.
     *
     * @return list<ValidationIssue>
     */
    public function issues(): array
    {
        return $this->issues;
    }

    /**
     * Whether more schema violations may exist than {@see self::issues()}
     * holds, because the validator stopped collecting at its `maxErrors`
     * (`validation.max_errors`). The cap applies to each object, array, and
     * `required` list on its own, so a result can hold more issues than
     * `maxErrors` and still be truncated. True whenever one of them reached
     * the cap, including one with exactly `maxErrors` violations and nothing
     * more, and on every failure at `maxErrors: 1`, which stops at the first
     * failing keyword. Always false with `maxErrors: 0` and on outcomes other
     * than Failure.
     */
    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    public function matchedPath(): ?string
    {
        return $this->matchedPath;
    }

    public function skipReason(): ?string
    {
        return $this->skipReason;
    }

    public function matchedStatusCode(): ?string
    {
        return $this->matchedStatusCode;
    }

    public function matchedContentType(): ?string
    {
        return $this->matchedContentType;
    }

    /**
     * The spec name the validator checked against, or null for a result
     * built without one.
     */
    public function specName(): ?string
    {
        return $this->specName;
    }

    /**
     * The HTTP method as passed to the validator, not normalized (OpenAPI 3.2
     * `additionalOperations` are case-sensitive), or null for a result built
     * without one.
     */
    public function matchedMethod(): ?string
    {
        return $this->matchedMethod;
    }
}
