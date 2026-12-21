<?php

declare(strict_types=1);

namespace Studio\Gesso\Laravel\Rules;

use Illuminate\Routing\Route;
use Studio\Gesso\Internal\RuleParity\ConstraintComparator;
use Studio\Gesso\Internal\RuleParity\RuleParityResult;
use Studio\Gesso\Laravel\RouteParity\LaravelRouteParityAnalyzer;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiOperationResolver;

use function array_filter;
use function array_values;
use function count;
use function is_array;
use function is_string;
use function serialize;

/**
 * Compares the FormRequest rules behind each matched route with the request
 * schema of its operation.
 *
 * @internal Part of `gesso:rules`; not a public contract.
 *
 * @phpstan-import-type Filters from LaravelRouteParityAnalyzer
 * @phpstan-import-type MismatchEntry from RuleParityResult
 * @phpstan-import-type UnanalysedEntry from RuleParityResult
 */
final readonly class LaravelRuleParityAnalyzer
{
    public function __construct(private LaravelRouteParityAnalyzer $routes, private FormRequestRules $formRequests) {}

    /**
     * @param array<string, array<string, mixed>> $specs
     * @param list<Route> $routes
     * @param list<string> $stripPrefixes
     * @param Filters $filters
     */
    public function analyze(array $specs, array $routes, array $stripPrefixes = [], array $filters = []): RuleParityResult
    {
        $parity = $this->routes->analyze($specs, $routes, $stripPrefixes, $filters);
        $operations = [];
        $compared = [];
        $mismatches = [];
        $unanalysed = [];

        foreach ($parity->matched as $row => $match) {
            $id = $parity->matchedRouteIds[$row];
            if ($id === null) {
                continue;
            }
            $where = ['spec' => $match['spec'], 'method' => $match['method'], 'openapi_path' => $match['openapi_path'], 'operation_id' => $match['operation_id']];
            $key = $match['spec'] . "\0" . $match['method'] . "\0" . $match['openapi_path'];
            $operations[$key] = true;
            $spec = $specs[$match['spec']];
            $pathItem = $spec['paths'][$match['openapi_path']];
            $version = OpenApiVersion::fromSpec($spec);
            $schemas = RequestFieldSchemas::of(
                $match['method'],
                $match['openapi_path'],
                $pathItem,
                OpenApiOperationResolver::resolve($pathItem, $match['method'])['operation'],
                $version,
            );
            $reading = $this->formRequests->forRoute($routes[$id]);
            $where += ['route_uri' => $match['route_uri']];
            foreach ($schemas->defects as $defect) {
                $unanalysed[] = self::entry($where, ['reason' => 'malformed_parameter', 'detail' => $defect]);
            }
            if ($reading['rules'] === null) {
                // Neither side describes input: there is nothing to compare.
                if ($reading['reason'] !== 'no_form_request' || $schemas->documentsInput) {
                    $unanalysed[] = self::entry($where, ['form_request' => $reading['class'], 'reason' => $reading['reason'], 'detail' => $reading['detail']]);
                }

                continue;
            }

            $formRequest = (string) $reading['class'];
            foreach ($reading['rules'] as $field => $rules) {
                $field = (string) $field;
                $normalized = RuleNormalizer::normalize($field, $rules);
                $at = ['form_request' => $formRequest, 'field' => $field];
                $found = $normalized['constraints'] === null ? null : $schemas->find($field);
                $declared = $found === null || $found['lookup']['schema'] !== null || $found['lookup']['stop'] !== null;
                if ($declared) {
                    foreach ($normalized['skipped'] as $skipped) {
                        $unanalysed[] = self::entry($where, [...$at, ...$skipped]);
                    }
                }
                if ($normalized['constraints'] === null) {
                    continue;
                }
                if ($found === null) {
                    $unanalysed[] = self::entry($where, [...$at, 'reason' => 'no_comparable_request_schema']);

                    continue;
                }
                if ($found['lookup']['stop'] === null) {
                    $compared[$key] = true;
                }
                $result = ConstraintComparator::compare($normalized['constraints'], $found['lookup'], $found['location'], $version);
                foreach ($result['mismatches'] as $mismatch) {
                    $mismatches[] = [
                        'spec' => $match['spec'],
                        'method' => $match['method'],
                        'openapi_path' => $match['openapi_path'],
                        'operation_id' => $match['operation_id'],
                        'form_request' => $formRequest,
                        'location' => $found['location'],
                        'field' => $field,
                        'keyword' => $mismatch['keyword'],
                        'rule' => $mismatch['rule'],
                        'schema' => $mismatch['schema'],
                        'direction' => $mismatch['direction'],
                        'baselined' => false,
                    ];
                }
                foreach ($result['unanalysed'] as $entry) {
                    $unanalysed[] = self::entry($where, [...$at, 'reason' => $entry['reason']]);
                }
            }
        }

        foreach ($parity->ambiguous as $ambiguous) {
            foreach ($ambiguous['candidates'] as $candidate) {
                $operation = OpenApiOperationResolver::resolve($specs[$candidate['spec']]['paths'][$candidate['openapi_path']], $candidate['method'])['operation'];
                $operations[$candidate['spec'] . "\0" . $candidate['method'] . "\0" . $candidate['openapi_path']] = true;
                $unanalysed[] = self::entry([
                    ...$candidate,
                    'operation_id' => is_array($operation) && is_string($operation['operationId'] ?? null) ? $operation['operationId'] : null,
                    'route_uri' => $ambiguous['route_uri'],
                ], ['reason' => 'ambiguous_route']);
            }
        }

        return new RuleParityResult(
            specs: $parity->specs,
            operations: count($operations),
            compared: count($compared),
            mismatches: self::distinct($mismatches),
            unanalysed: self::distinct($unanalysed),
        );
    }

    /**
     * Two routes (an optional parameter, a second domain) may serve one
     * operation with the same FormRequest; its findings are one finding.
     *
     * @template T of array<string, mixed>
     *
     * @param list<T> $entries
     *
     * @return list<T>
     */
    private static function distinct(array $entries): array
    {
        $out = [];
        foreach ($entries as $entry) {
            $out[serialize($entry)] = $entry;
        }

        return array_values($out);
    }

    /**
     * @param array<string, mixed> $where
     * @param array<string, ?string> $what null members are left out
     *
     * @return UnanalysedEntry
     */
    private static function entry(array $where, array $what): array
    {
        /** @var UnanalysedEntry */
        return [...$where, ...array_filter($what, static fn(?string $value): bool => $value !== null)];
    }
}
