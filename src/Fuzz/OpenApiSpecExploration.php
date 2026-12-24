<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

use InvalidArgumentException;
use RuntimeException;
use Studio\Gesso\HttpMethod;
use Studio\Gesso\Internal\ObservedResponse;
use Studio\Gesso\Spec\OpenApiOperationResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Throwable;

use function array_intersect;
use function count;
use function crc32;
use function explode;
use function implode;
use function in_array;
use function sprintf;
use function usort;

/**
 * Fluent, process-local whole-spec exploration plan.
 *
 * The plan stores no static aggregation state, so separate PHPUnit workers can
 * execute it independently while the existing coverage sidecars remain the
 * source of cross-process aggregation.
 */
final class OpenApiSpecExploration
{
    use RunsOperationHooks;
    use SelectsExploredOperations;

    /** @var null|list<int> */
    private ?array $negativeExpectedStatusClasses = null;

    /** @var null|callable(ExploredCase, ExploredOperation): mixed */
    private $mutateCase;

    /** @var null|callable(ExploredCase, ExploredOperation): mixed */
    private $dispatch;

    /** @var null|callable(mixed, ExploredCase, ExploredOperation): void */
    private $assertResponse;

    /** @var null|callable(mixed): mixed */
    private $observeResponse;
    private int $maxLinkDepth = 0;
    private int $followedLinks = 0;

    /** Non-read follow-ups dispatched so far; a lifecycle check is only sound when none ran between parent and child. */
    private int $linkMutations = 0;
    private ?LinkFollower $linkFollower = null;
    private QuerySyntax $querySyntax = QuerySyntax::OpenApi;
    private ?RegressionTestWriter $regressionWriter = null;

    public function __construct(
        private readonly string $specName,
        private readonly int $casesPerOperation,
        private readonly int $seed,
    ) {}

    /**
     * Switch the plan to single-constraint invalid cases. The expected status
     * classes are carried by every ExploredCase for the response assertion.
     *
     * @param list<int> $expectedStatusClasses
     */
    public function negativeCases(array $expectedStatusClasses): self
    {
        if ($expectedStatusClasses === []) {
            throw new InvalidArgumentException('negativeCases() requires at least one expected HTTP status class.');
        }
        foreach ($expectedStatusClasses as $statusClass) {
            if ($statusClass < 1 || $statusClass > 5) {
                throw new InvalidArgumentException(sprintf(
                    'Expected HTTP status class must be between 1 and 5, got %d.',
                    $statusClass,
                ));
            }
        }
        $this->negativeExpectedStatusClasses = $expectedStatusClasses;

        return $this;
    }

    /**
     * The query syntax every case, link follow-up included, is written in
     * (default `QuerySyntax::OpenApi`). A dispatcher that sends
     * `$case->uri()` into a PHP application (`Request::create()`, Laravel
     * `call()`) must use `QuerySyntax::Php`.
     */
    public function querySyntax(QuerySyntax $querySyntax): self
    {
        $this->querySyntax = $querySyntax;

        return $this;
    }

    /**
     * Opt in to writing each failing case out as a test that sends the
     * reduced request and fails until the failure is fixed: one file per
     * failure in `$directory` (relative to the working directory), never
     * overwriting one. The failure message names the file. `$adapter` is
     * `laravel` (a PHPUnit class) or `pest`; `$namespace` applies to
     * `laravel`, `$requestPrefix` (such as `/api`) is prepended to the
     * request path, and `$baseClass` defaults to `Tests\TestCase`.
     *
     * Reduction dispatches the failing case again, once per top-level body
     * member.
     */
    public function writeRegressionTestsTo(
        string $directory,
        string $adapter,
        string $namespace = '',
        string $requestPrefix = '',
        ?string $baseClass = null,
    ): self {
        $this->regressionWriter = RegressionTestWriter::create($directory, $adapter, $this->specName, $namespace, $requestPrefix, $baseClass);

        return $this;
    }

    /** @param callable(ExploredCase, ExploredOperation): ExploredCase $callback */
    public function mutateCasesUsing(callable $callback): self
    {
        $this->mutateCase = $callback;

        return $this;
    }

    /** @param callable(ExploredCase, ExploredOperation): mixed $callback */
    public function dispatchUsing(callable $callback): self
    {
        $this->dispatch = $callback;

        return $this;
    }

    /** @param callable(mixed, ExploredCase, ExploredOperation): void $callback */
    public function assertResponseUsing(callable $callback): self
    {
        $this->assertResponse = $callback;

        return $this;
    }

    /**
     * Opt in to following explicit response `links`: after each valid case,
     * every link declared on the observed response status is followed with a
     * generated request for the target operation whose linked parameters and
     * body are evaluated from the parent exchange, up to `$maxDepth` hops.
     * Each (parent, follow-up) pair is checked for {@see LinkChainCheck}
     * violations. `$observe` converts whatever dispatchUsing() returned into a
     * PSR-7 ResponseInterface or `['status' => int, 'headers' => array, 'body' => string]`.
     *
     * Specs without `links`, plans that never call this, and negativeCases()
     * plans behave exactly as before.
     *
     * @param callable(mixed): mixed $observe
     */
    public function followLinksUsing(callable $observe, int $maxDepth = 2): self
    {
        if ($maxDepth < 1) {
            throw new InvalidArgumentException(sprintf('followLinksUsing() needs a maxDepth of at least 1, got %d.', $maxDepth));
        }

        $this->observeResponse = $observe;
        $this->maxLinkDepth = $maxDepth;

        return $this;
    }

    public function assertResponses(): SpecExplorationSummary
    {
        if ($this->dispatch === null) {
            throw new InvalidArgumentException('Whole-spec exploration requires dispatchUsing() before assertResponses().');
        }

        $spec = OpenApiSpecLoader::load($this->specName);
        $paths = SpecPathsPreflight::validatedPaths($this->specName, $spec);
        $this->followedLinks = 0;
        $this->linkFollower = $this->observeResponse !== null && $this->negativeExpectedStatusClasses === null
            ? new LinkFollower($this->specName, $spec)
            : null;
        $selected = 0;
        $executedOperations = 0;
        $executedCases = 0;
        $operations = [];
        $skips = [];

        foreach ($paths as $path => $pathItem) {
            foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                $operation = $this->operationFromDeclaration($path, $declared['method'], $declared['operation']);
                if (!$this->matchesFilters($operation)) {
                    continue;
                }
                $selected++;

                if (HttpMethod::tryFrom($operation->method) === null) {
                    $skips[] = new ExplorationSkip(
                        $operation,
                        sprintf('HTTP method is not supported by the explorer. Supported: %s.', HttpMethod::listOfValues()),
                    );

                    continue;
                }

                try {
                    $cases = $this->negativeExpectedStatusClasses === null
                        ? OpenApiEndpointExplorer::explore(
                            $this->specName,
                            $operation->method,
                            $operation->path,
                            $this->casesPerOperation,
                            $operation->seed,
                            $this->querySyntax,
                        )
                        : OpenApiEndpointExplorer::exploreInvalid(
                            $this->specName,
                            $operation->method,
                            $operation->path,
                            $this->negativeExpectedStatusClasses,
                            $this->casesPerOperation,
                            $operation->seed,
                            $this->querySyntax,
                        );
                } catch (InvalidArgumentException $e) {
                    $skips[] = new ExplorationSkip($operation, $e->getMessage());

                    continue;
                } catch (Throwable $e) {
                    throw new RuntimeException($this->generationFailureMessage($operation, $e), 0, $e);
                }

                $this->runOperation($operation, $cases, $executedCases, $skips);
                $executedOperations++;
                $operations[] = $operation;
            }
        }

        if ($selected === 0) {
            throw new InvalidArgumentException(sprintf(
                "Whole-spec exploration filters matched no operations in spec '%s'.",
                $this->specName,
            ));
        }

        return new SpecExplorationSummary($executedOperations, $executedCases, $operations, $skips, $this->followedLinks);
    }

    private static function requestPath(ExploredCase $case): string
    {
        return explode('?', $case->uri(), 2)[0];
    }

    private static function chainLine(int $position, string $link, ExploredCase $case, string $status): string
    {
        return sprintf('%d. [%s] %s %s → %s', $position, $link, $case->method->value, $case->uri(), $status);
    }

    /** @param list<ExplorationSkip> $skips */
    private function runOperation(
        ExploredOperation $operation,
        ExplorationCases $cases,
        int &$executedCases,
        array &$skips,
    ): void {
        $this->runWithOperationHooks($operation, true, function () use ($operation, $cases, &$executedCases, &$skips): void {
            foreach ($cases as $caseIndex => $generatedCase) {
                $case = $generatedCase;
                $dispatch = $this->dispatch;
                $sent = false;
                $returned = false;
                $response = null;
                // A hook can write into the generated objects; keep what was generated for redaction.
                $generated = $this->regressionWriter !== null && $this->mutateCase !== null
                    ? RegressionTestWriter::snapshot($generatedCase)
                    : $generatedCase;

                try {
                    if ($this->mutateCase !== null) {
                        $mutatedCase = ($this->mutateCase)($case, $operation);
                        if (!$mutatedCase instanceof ExploredCase) {
                            throw new InvalidArgumentException('mutateCasesUsing() must return an ExploredCase.');
                        }
                        $case = $mutatedCase;
                    }

                    $sent = true;
                    $response = $dispatch($case, $operation);
                    $returned = true;
                    if ($this->assertResponse !== null) {
                        ($this->assertResponse)($response, $case, $operation);
                    }
                    $executedCases++;
                } catch (Throwable $e) {
                    $message = $this->caseFailureMessage($operation, $case, $caseIndex);
                    if ($this->regressionWriter !== null) {
                        $message .= "\n" . ($sent
                            ? $this->regressionWriter->write($operation, $generated, $case, $e, $returned, $response, $dispatch, $this->assertResponse, $this->setUp !== null || $this->authenticate !== null)
                            : 'Regression test: not written: the case failed before it was dispatched');
                    }

                    throw new RuntimeException($message, 0, $e);
                }

                // After the try/catch so a chain failure keeps its own ordered-chain message.
                if ($this->linkFollower !== null) {
                    $observed = $this->observe($response, $operation, $case, $caseIndex);
                    $root = sprintf('1. %s %s → %d (case %d, operation seed %d)', $case->method->value, $case->uri(), $observed->statusCode, $caseIndex, $operation->seed);
                    $this->followLinks($this->linkFollower, $operation, $caseIndex, $case, $observed, 1, [$root], [$case->method->value . ' ' . $case->matchedPath], $this->linkMutations, $skips);
                }
            }
        });
    }

    /**
     * @param list<string> $chain ordered chain lines so far
     * @param list<string> $visited `METHOD path` pairs already in the chain
     * @param list<ExplorationSkip> $skips
     */
    private function followLinks(
        LinkFollower $follower,
        ExploredOperation $root,
        int $caseIndex,
        ExploredCase $parent,
        ObservedResponse $parentResponse,
        int $depth,
        array $chain,
        array $visited,
        int $mutationsAtParent,
        array &$skips,
    ): void {
        $followUps = [];
        foreach ($follower->links($parent->method->value, $parent->matchedPath, $parentResponse->statusCode) as $name => $link) {
            $name = (string) $name;
            $target = $follower->target($name, $link);
            $operation = $this->operationFromDeclaration($target['path'], $target['method'], $target['operation']);
            if (!$this->allowsLinkTarget($operation)) {
                continue;
            }

            LinkFollower::assertDispatchable($name, $target);

            $followUps[] = [$name, $link, $target, $operation];
        }

        // Destructive follow-ups run last so read-backs observe the parent's state.
        usort($followUps, static fn(array $a, array $b): int => ($a[2]['method'] === 'DELETE') <=> ($b[2]['method'] === 'DELETE'));

        foreach ($followUps as [$name, $link, $target, $operation]) {
            $checkable = $this->linkMutations === $mutationsAtParent;
            $seed = crc32(implode("\0", [(string) $root->seed, (string) $caseIndex, ...$chain, $name])) & 0x7fffffff;
            $child = $follower->generate($name, $target, $seed, $this->querySyntax);

            try {
                if ($this->mutateCase !== null) {
                    $mutated = ($this->mutateCase)($child, $operation);
                    if (!$mutated instanceof ExploredCase) {
                        throw new InvalidArgumentException('mutateCasesUsing() must return an ExploredCase.');
                    }
                    $child = $mutated;
                }

                // Authored link values win over mutations.
                $child = $follower->apply($name, $link, $target, $child, $parent, $parentResponse);
                // Link values and mutations can be values the declared style cannot carry.
                $problems = OpenApiEndpointExplorer::wireCheck($this->specName, $target['method'], $target['path'], $this->querySyntax)->arrival($child);
                if ($problems !== []) {
                    $skips[] = new ExplorationSkip($operation, sprintf(
                        "Link '%s' after %s %s: %s; the follow-up request was not dispatched.",
                        $name,
                        $parent->method->value,
                        $parent->matchedPath,
                        implode('; ', $problems),
                    ));

                    continue;
                }
                $response = ($this->dispatch)($child, $operation);
                if ($this->assertResponse !== null) {
                    ($this->assertResponse)($response, $child, $operation);
                }
                $observed = ObservedResponse::from(($this->observeResponse ?? static fn(mixed $r): mixed => $r)($response));
            } catch (Throwable $e) {
                throw new RuntimeException($this->chainFailureMessage('Link chain failed: ' . $e->getMessage(), $root, $caseIndex, [...$chain, self::chainLine(count($chain) + 1, $name, $child, '(failed)')], $child), 0, $e);
            }

            $this->followedLinks++;
            if ($child->method !== HttpMethod::GET && $child->method !== HttpMethod::QUERY) {
                $this->linkMutations++;
            }

            $chainSoFar = [...$chain, self::chainLine(count($chain) + 1, $name, $child, (string) $observed->statusCode)];
            // A sibling branch that changed state since the parent response makes the pair unjudgeable.
            $check = $checkable ? LinkFollower::check($parent->method, $parentResponse->statusCode, self::requestPath($parent), $child->method, $observed->statusCode, self::requestPath($child)) : null;
            if ($check !== null) {
                throw new RuntimeException($this->chainFailureMessage(sprintf("Link chain check '%s' failed.", $check->value), $root, $caseIndex, $chainSoFar, $child));
            }

            $key = $child->method->value . ' ' . $child->matchedPath;
            if ($depth < $this->maxLinkDepth && !in_array($key, $visited, true)) {
                $this->followLinks($follower, $root, $caseIndex, $child, $observed, $depth + 1, $chainSoFar, [...$visited, $key], $this->linkMutations, $skips);
            }
        }
    }

    /**
     * Explicit exclusions (and the default deprecated exclusion) are safety
     * boundaries, so links never reach an excluded operation. Inclusion
     * filters only select the chain roots.
     */
    private function allowsLinkTarget(ExploredOperation $operation): bool
    {
        return ($this->includeDeprecated || !$operation->deprecated) &&
            array_intersect($this->excludedTags, $operation->tags) === [] &&
            !in_array($operation->method, $this->excludedMethods, true) &&
            !in_array($operation->path, $this->excludedPaths, true) &&
            !in_array($operation->operationId, $this->excludedOperationIds, true);
    }

    private function observe(mixed $response, ExploredOperation $operation, ExploredCase $case, int $caseIndex): ObservedResponse
    {
        try {
            return ObservedResponse::from(($this->observeResponse ?? static fn(mixed $r): mixed => $r)($response));
        } catch (Throwable $e) {
            throw new RuntimeException('followLinksUsing() observer failed: ' . $e->getMessage() . "\n" . $this->caseFailureMessage($operation, $case, $caseIndex), 0, $e);
        }
    }

    /**
     * @param list<string> $chain
     */
    private function chainFailureMessage(string $headline, ExploredOperation $root, int $caseIndex, array $chain, ExploredCase $last): string
    {
        return sprintf(
            "%s\nSpec: %s\nGlobal seed: %d\nChain:\n%s\nReplay: %s\nCurl: %s",
            $headline,
            $root->specName,
            $this->seed,
            implode("\n", $chain),
            $root->replaySnippet($caseIndex, $this->querySyntax) . ' (the chain root; follow-ups are derived deterministically from it)',
            $last->curlSnippet(),
        );
    }

    private function caseFailureMessage(ExploredOperation $operation, ExploredCase $case, int $caseIndex): string
    {
        return sprintf(
            "Whole-spec exploration failed.\nSpec: %s\nOperation: %s\nMethod/path: %s %s\nGlobal seed: %d\nOperation seed: %d\nCase: %d\nReplay: %s\nCurl: %s",
            $operation->specName,
            $operation->operationId ?? '(none)',
            $operation->method,
            $operation->path,
            $this->seed,
            $operation->seed,
            $caseIndex,
            $case->replaySnippet($operation->specName),
            $case->curlSnippet(),
        );
    }

    private function generationFailureMessage(ExploredOperation $operation, Throwable $failure): string
    {
        $caseIndex = $failure instanceof FuzzGenerationException ? $failure->caseIndex : null;

        return sprintf(
            "Whole-spec input generation failed.\nSide: requests (%s cases)\nSpec: %s\nOperation: %s\nMethod/path: %s %s\nGlobal seed: %d\nOperation seed: %d%s\nReplay: %s",
            $this->negativeExpectedStatusClasses === null ? 'valid' : 'invalid',
            $operation->specName,
            $operation->operationId ?? '(none)',
            $operation->method,
            $operation->path,
            $this->seed,
            $operation->seed,
            $caseIndex === null ? '' : "\nCase: {$caseIndex}",
            // Without an index the failure is not tied to one case; asking for
            // all of them meets it again.
            $this->generationReplaySnippet($operation, $caseIndex ?? $this->casesPerOperation - 1),
        );
    }

    private function generationReplaySnippet(ExploredOperation $operation, int $caseIndex): string
    {
        if ($this->negativeExpectedStatusClasses !== null) {
            return $operation->replayInvalidSnippet($caseIndex, $this->negativeExpectedStatusClasses, $this->querySyntax);
        }

        return $operation->replaySnippet($caseIndex, $this->querySyntax);
    }
}
