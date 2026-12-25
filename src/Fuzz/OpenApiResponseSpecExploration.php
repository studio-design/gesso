<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use Generator;
use InvalidArgumentException;
use RuntimeException;
use Studio\Gesso\PHPUnit\CleanTraceAssert;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\RecursiveSchemaNotGenerated;
use Studio\Gesso\Validation\Response\ResponseSchemaResolution;
use Studio\Gesso\Validation\Response\ResponseSchemaResolutionOutcome;
use Studio\Gesso\Validation\Response\ResponseSchemaResolver;
use Studio\Gesso\Validation\Response\ResponseStatusTargetEnumerator;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Throwable;

use function array_key_exists;
use function count;
use function implode;
use function is_array;
use function preg_match;
use function sprintf;
use function strlen;
use function strtoupper;
use function substr;

/**
 * Fluent whole-spec plan for generated SDK response round trips.
 */
final class OpenApiResponseSpecExploration
{
    use SelectsExploredOperations;

    /**
     * @var array<string, array{
     *     operationId: string,
     *     status: string,
     *     decode: callable(GeneratedResponseCase, ExploredOperation): mixed,
     *     encode: callable(mixed, GeneratedResponseCase, ExploredOperation): mixed
     * }>
     */
    private array $mappings = [];
    private bool $failOnUnmapped = false;

    public function __construct(
        private readonly string $specName,
        private readonly int $seed,
        private readonly int $extraCases,
    ) {}

    /**
     * @param callable(GeneratedResponseCase, ExploredOperation): mixed $decode
     * @param callable(mixed, GeneratedResponseCase, ExploredOperation): mixed $encode
     */
    public function mapResponse(
        string $operationId,
        int|string $status,
        callable $decode,
        callable $encode,
    ): self {
        if ($operationId === '') {
            throw new InvalidArgumentException('mapResponse() requires a non-empty operation ID.');
        }

        $normalizedStatus = self::normalizeStatusSelector($status);
        $key = self::mappingKey($operationId, $normalizedStatus);
        if (array_key_exists($key, $this->mappings)) {
            throw new InvalidArgumentException(sprintf(
                "A response mapping is already registered for operation '%s' status '%s'.",
                $operationId,
                $normalizedStatus,
            ));
        }

        $this->mappings[$key] = [
            'operationId' => $operationId,
            'status' => $normalizedStatus,
            'decode' => $decode,
            'encode' => $encode,
        ];

        return $this;
    }

    public function failOnUnmapped(bool $fail = true): self
    {
        $this->failOnUnmapped = $fail;

        return $this;
    }

    public function assertRoundTrips(): ResponseSpecExplorationSummary
    {
        $executedResponses = 0;
        $executedCases = 0;
        $operations = [];
        $decodeFailures = [];
        $roundTripFailures = [];
        $skips = [];

        foreach ($this->responseTargets() as $target) {
            if ($target instanceof ResponseSpecExplorationSkip) {
                $skips[] = $target;

                continue;
            }

            [$operation, $selector, $wireStatus, $contentType, $resolution] = $target;
            $mapping = $operation->operationId === null
                ? null
                : ($this->mappings[self::mappingKey($operation->operationId, $selector)] ?? null);
            if ($mapping === null) {
                $skips[] = new ResponseSpecExplorationSkip(
                    $operation,
                    $selector,
                    $resolution->contentType,
                    sprintf(
                        "No SDK mapping registered for operation '%s' response '%s' (%s).",
                        $operation->operationId ?? '(none)',
                        $selector,
                        $resolution->contentType,
                    ),
                    mappingGap: true,
                );

                continue;
            }

            try {
                $cases = OpenApiResponseExplorer::explore(
                    $this->specName,
                    $operation->method,
                    $operation->path,
                    $wireStatus,
                    $contentType,
                    $operation->seed,
                    $this->extraCases,
                );
            } catch (RecursiveSchemaNotGenerated $e) {
                $skips[] = new ResponseSpecExplorationSkip($operation, $selector, $resolution->contentType, $e->getMessage());

                continue;
            }

            $cases->each(static function (GeneratedResponseCase $case) use (
                $mapping,
                $operation,
                $selector,
                $wireStatus,
                $resolution,
                &$decodeFailures,
                &$roundTripFailures,
                &$executedCases,
            ): void {
                try {
                    $decoded = ($mapping['decode'])($case, $operation);
                } catch (Throwable $failure) {
                    $decodeFailures[] = self::failure(
                        $operation,
                        $selector,
                        $wireStatus,
                        (string) $resolution->contentType,
                        $case,
                        $failure,
                    );

                    return;
                }

                try {
                    $encoded = ($mapping['encode'])($decoded, $case, $operation);
                    $case->assertRoundTrip($encoded);
                } catch (Throwable $failure) {
                    $roundTripFailures[] = self::failure(
                        $operation,
                        $selector,
                        $wireStatus,
                        (string) $resolution->contentType,
                        $case,
                        $failure,
                    );

                    return;
                }

                $executedCases++;
            });

            $executedResponses++;
            if ($operations === [] || $operations[count($operations) - 1] !== $operation) {
                $operations[] = $operation;
            }
        }

        $summary = new ResponseSpecExplorationSummary(
            executedOperations: count($operations),
            executedResponses: $executedResponses,
            executedCases: $executedCases,
            operations: $operations,
            decodeFailures: $decodeFailures,
            roundTripFailures: $roundTripFailures,
            skips: $skips,
        );

        if ($summary->hasFailures() || ($this->failOnUnmapped && $summary->hasMappingGaps())) {
            CleanTraceAssert::fail(self::failureMessage($summary, $this->failOnUnmapped));
        }

        return $summary;
    }

    /**
     * Every generated response case of the selected operations, with no SDK
     * mapping consulted and no SDK exercise coverage recorded: the cases are
     * handed to a non-PHP client, not to a PHP decoder.
     *
     * @internal for `gesso fuzz:export`.
     *
     * @return Generator<int, array{operation: ExploredOperation, declaredStatus: string, case: GeneratedResponseCase}|ResponseSpecExplorationSkip>
     */
    public function generatedCases(): Generator
    {
        foreach ($this->responseTargets() as $target) {
            if ($target instanceof ResponseSpecExplorationSkip) {
                yield $target;

                continue;
            }

            [$operation, $selector, $wireStatus, $contentType, $resolution, $declaredStatus] = $target;

            try {
                $generated = OpenApiResponseExplorer::explore(
                    $this->specName,
                    $operation->method,
                    $operation->path,
                    $wireStatus,
                    $contentType,
                    $operation->seed,
                    $this->extraCases,
                );
            } catch (RecursiveSchemaNotGenerated $e) {
                yield new ResponseSpecExplorationSkip($operation, $selector, $resolution->contentType, $e->getMessage());

                continue;
            } catch (Throwable $e) {
                throw new RuntimeException($this->generationFailureMessage($operation, $wireStatus, $declaredStatus, $resolution, $e), 0, $e);
            }
            // Iterated directly: each() would record SDK exercise coverage
            // for a decoder that never ran.
            foreach ($generated as $case) {
                yield ['operation' => $operation, 'declaredStatus' => $declaredStatus, 'case' => $case];
            }
        }
    }

    private static function normalizeStatusSelector(int|string $status): string
    {
        $normalized = (string) $status;
        if (preg_match('/^[1-5][0-9]{2}$/', $normalized) === 1 || $normalized === 'default') {
            return $normalized;
        }
        if (preg_match('/^[1-5](?:XX|xx)$/', $normalized) === 1) {
            return strtoupper($normalized);
        }

        throw new InvalidArgumentException(sprintf(
            "mapResponse() status must be an exact status, range status, or default; got '%s'.",
            $normalized,
        ));
    }

    private static function mappingKey(string $operationId, string $status): string
    {
        return $operationId . "\0" . $status;
    }

    private static function unsupportedSkip(
        ExploredOperation $operation,
        string $status,
        ResponseSchemaResolution $resolution,
    ): ResponseSpecExplorationSkip {
        $detail = $resolution->message ?? $resolution->skipReason ?? match ($resolution->outcome) {
            ResponseSchemaResolutionOutcome::NoContent => 'the response declares no content block',
            ResponseSchemaResolutionOutcome::NoJsonContent => 'the response declares no JSON-compatible content type',
            ResponseSchemaResolutionOutcome::MissingSchema => 'the selected response media type declares no schema',
            ResponseSchemaResolutionOutcome::FormSchema => 'form response bodies are validated but not synthesized',
            ResponseSchemaResolutionOutcome::ItemSchemaStreaming => 'the response uses itemSchema streaming semantics',
            default => 'the response schema could not be resolved',
        };

        return new ResponseSpecExplorationSkip(
            $operation,
            $status,
            $resolution->contentType,
            $resolution->outcome->name . ': ' . $detail,
        );
    }

    private static function failure(
        ExploredOperation $operation,
        string $status,
        int $wireStatus,
        string $contentType,
        GeneratedResponseCase $case,
        Throwable $failure,
    ): ResponseSpecExplorationFailure {
        return new ResponseSpecExplorationFailure(
            $operation,
            $status,
            $wireStatus,
            $contentType,
            $case->caseIndex,
            $case->seed,
            $case->pinnedBranch,
            $case->replaySnippet(),
            $failure->getMessage(),
            $failure,
        );
    }

    private static function failureMessage(ResponseSpecExplorationSummary $summary, bool $includeMappingGaps): string
    {
        $sections = [];

        if ($summary->decodeFailures !== []) {
            $lines = ['Decode failures:'];
            foreach ($summary->decodeFailures as $failure) {
                $lines[] = self::failureLine($failure);
            }
            $sections[] = implode("\n", $lines);
        }

        if ($summary->roundTripFailures !== []) {
            $lines = ['Round-trip failures:'];
            foreach ($summary->roundTripFailures as $failure) {
                $lines[] = self::failureLine($failure);
            }
            $sections[] = implode("\n", $lines);
        }

        if ($includeMappingGaps && $summary->hasMappingGaps()) {
            $lines = ['Unmapped response schemas:'];
            foreach ($summary->skips as $skip) {
                if (!$skip->mappingGap) {
                    continue;
                }

                $lines[] = sprintf(
                    '- %s %s operation=%s status=%s content-type=%s',
                    $skip->operation->method,
                    $skip->operation->path,
                    $skip->operation->operationId ?? '(none)',
                    $skip->status,
                    $skip->contentType ?? '(none)',
                );
            }
            $sections[] = implode("\n", $lines);
        }

        return implode("\n\n", $sections);
    }

    private static function failureLine(ResponseSpecExplorationFailure $failure): string
    {
        return sprintf(
            '- %s %s operation=%s status=%s wire-status=%d content-type=%s seed=%d case=%d pinned=%s: %s; replay: %s',
            $failure->operation->method,
            $failure->operation->path,
            $failure->operation->operationId ?? '(none)',
            $failure->status,
            $failure->wireStatus,
            $failure->contentType,
            $failure->seed,
            $failure->caseIndex,
            $failure->pinnedBranch ?? 'none',
            $failure->message,
            $failure->replay,
        );
    }

    private function generationFailureMessage(
        ExploredOperation $operation,
        int $wireStatus,
        string $declaredStatus,
        ResponseSchemaResolution $resolution,
        Throwable $failure,
    ): string {
        if ($failure instanceof UnsupportedPatternException) {
            $failure->schema = $resolution->convertedSchema();
        }
        // Never generated; it only spells the replay expression. No case index:
        // the failure carries its place in the plan, which counts branches
        // that are dropped from the returned cases.
        $case = new GeneratedResponseCase(null, $wireStatus, $resolution->contentType, $operation->seed, 0, null, $this->specName, $operation->method, $operation->path, [], $this->extraCases);

        return sprintf(
            "Whole-spec response generation failed.\nSide: responses\nSpec: %s\nOperation: %s\nMethod/path: %s %s\nStatus: %d%s\nContent type: %s\nGlobal seed: %d\nOperation seed: %d\nReplay: %s",
            $operation->specName,
            $operation->operationId ?? '(none)',
            $operation->method,
            $operation->path,
            $wireStatus,
            $declaredStatus === (string) $wireStatus ? '' : " (declared {$declaredStatus})",
            $resolution->contentType,
            $this->seed,
            $operation->seed,
            substr($case->replaySnippet(), 0, -strlen('->cases[0]')),
        );
    }

    /**
     * The (operation, status, JSON media type) triples a response case can be
     * generated for, in resolver order, or the skip explaining why a declared
     * response cannot be.
     *
     * @return Generator<int, array{ExploredOperation, string, int, ?string, ResponseSchemaResolution, string}|ResponseSpecExplorationSkip>
     *
     * @throws InvalidArgumentException when the filters match no operation
     */
    private function responseTargets(): Generator
    {
        $spec = OpenApiSpecLoader::load($this->specName);
        $paths = SpecPathsPreflight::validatedPaths($this->specName, $spec);
        $resolver = new ResponseSchemaResolver();
        $selected = 0;

        foreach ($paths as $path => $pathItem) {
            foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                $operation = $this->operationFromDeclaration($path, $declared['method'], $declared['operation']);
                if (!$this->matchesFilters($operation)) {
                    continue;
                }
                $selected++;

                $operationResolution = $resolver->resolveOperation(
                    $this->specName,
                    $operation->method,
                    $operation->path,
                );
                if ($operationResolution->outcome !== ResponseSchemaResolutionOutcome::Resolved ||
                    $operationResolution->responses === null
                ) {
                    throw new InvalidArgumentException($operationResolution->message ?? sprintf(
                        'Response operation resolution stopped with outcome=%s.',
                        $operationResolution->outcome->name,
                    ));
                }

                foreach (ResponseStatusTargetEnumerator::enumerate($operationResolution->responses) as $target) {
                    if ($target['wireStatus'] === null) {
                        yield new ResponseSpecExplorationSkip(
                            $operation,
                            $target['selector'],
                            null,
                            'UnreachableStatus: no wire status can select this declared response.',
                        );

                        continue;
                    }

                    $initialResolution = $resolver->resolveResponseSchema(
                        $operationResolution,
                        $target['wireStatus'],
                    );
                    $initialResolution->throwIfMalformed();

                    $content = $initialResolution->responseSpec['content'] ?? null;
                    $contentTypes = is_array($content) ? ContentTypeMatcher::findJsonContentTypes($content) : [];
                    if ($contentTypes === []) {
                        yield self::unsupportedSkip($operation, $target['selector'], $initialResolution);

                        continue;
                    }

                    foreach ($contentTypes as $contentType) {
                        $requested = $contentType === 'application/*' ? null : $contentType;
                        $resolution = $resolver->resolveResponseSchema(
                            $operationResolution,
                            $target['wireStatus'],
                            $requested,
                        );
                        $resolution->throwIfMalformed();
                        if ($resolution->outcome !== ResponseSchemaResolutionOutcome::Resolved ||
                            $resolution->contentType === null
                        ) {
                            yield self::unsupportedSkip($operation, $target['selector'], $resolution);

                            continue;
                        }

                        yield [
                            $operation,
                            $target['selector'],
                            $target['wireStatus'],
                            $requested,
                            $resolution,
                            $target['declaredStatusKey'],
                        ];
                    }
                }
            }
        }

        if ($selected === 0) {
            throw new InvalidArgumentException(sprintf(
                "Spec-wide SDK round-trip filters matched no operations in spec '%s'.",
                $this->specName,
            ));
        }
    }
}
