<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use Studio\Gesso\OpenApiPathItem;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Validation\Support\MalformedSpecNode;

use function array_key_exists;
use function array_keys;
use function array_map;
use function count;
use function implode;
use function is_array;
use function sprintf;
use function str_starts_with;
use function strtoupper;

/**
 * The Path Items a document declares outside `paths` matching, keyed by
 * {@see OpenApiPathItem::address()}: every root `webhooks` entry (OpenAPI
 * 3.1+) and every callback expression on an operation under `paths`.
 *
 * Callbacks on webhook or callback operations (nested callbacks) are not
 * enumerated, and Callback Object keys starting with `x-` are
 * Specification Extensions, not expressions. Webhook names are never
 * filtered: `webhooks` is a map of names.
 *
 * `defects` holds the nodes that could not be descended into, keyed by the
 * address of the node itself; a target under one of them is malformed.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final readonly class OpenApiPathItems
{
    /**
     * @param array<string, array{pathItem: array<string, mixed>, label: string}> $entries
     * @param array<string, array{node: mixed, label: string}> $defects
     */
    private function __construct(
        public array $entries,
        public array $defects,
    ) {}

    /**
     * @param array<string, mixed> $spec a loaded, reference-resolved document
     */
    public static function of(array $spec): self
    {
        $entries = [];
        $defects = [];

        if (OpenApiVersion::fromSpec($spec) !== OpenApiVersion::V3_0 && array_key_exists('webhooks', $spec)) {
            $webhooks = $spec['webhooks'];
            if (MalformedSpecNode::isMalformed($webhooks)) {
                $defects['#/webhooks'] = ['node' => $webhooks, 'label' => 'webhooks'];
            } else {
                /** @var array<array-key, mixed> $webhooks */
                foreach ($webhooks as $name => $pathItem) {
                    self::add(['webhooks', (string) $name], sprintf('webhooks["%s"]', (string) $name), $pathItem, $entries, $defects);
                }
            }
        }

        $paths = $spec['paths'] ?? null;
        // A malformed `paths`, Path Item, or operation is reported where it
        // is matched; its callbacks are simply not reachable.
        if (MalformedSpecNode::isMalformed($paths)) {
            return new self($entries, $defects);
        }

        foreach ($paths as $path => $pathItem) {
            // A `paths` key starting with `x-` is a Specification Extension
            // holding arbitrary data, not a Path Item.
            if (str_starts_with((string) $path, 'x-') || MalformedSpecNode::isMalformed($pathItem)) {
                continue;
            }
            foreach (OpenApiOperationResolver::declaredOperations($pathItem) as $declared) {
                $operation = $declared['operation'];
                if (MalformedSpecNode::isMalformed($operation) || !array_key_exists('callbacks', $operation)) {
                    continue;
                }
                $segments = ['paths', (string) $path, ...self::operationSegments($declared['location'], $declared['method']), 'callbacks'];
                $label = sprintf('paths["%s"].%s.callbacks', (string) $path, $declared['location']);
                $callbacks = $operation['callbacks'];
                if (MalformedSpecNode::isMalformed($callbacks)) {
                    $defects[self::address($segments)] = ['node' => $callbacks, 'label' => $label];

                    continue;
                }
                /** @var array<array-key, mixed> $callbacks */
                foreach ($callbacks as $name => $callback) {
                    $callbackSegments = [...$segments, (string) $name];
                    $callbackLabel = sprintf('%s["%s"]', $label, (string) $name);
                    if (MalformedSpecNode::isMalformed($callback)) {
                        $defects[self::address($callbackSegments)] = ['node' => $callback, 'label' => $callbackLabel];

                        continue;
                    }
                    /** @var array<array-key, mixed> $callback */
                    foreach ($callback as $expression => $expressionItem) {
                        if (str_starts_with((string) $expression, 'x-')) {
                            continue;
                        }
                        self::add([...$callbackSegments, (string) $expression], sprintf('%s["%s"]', $callbackLabel, (string) $expression), $expressionItem, $entries, $defects);
                    }
                }
            }
        }

        return new self($entries, $defects);
    }

    /**
     * Every Path Item a coverage row comes from, keyed by the row's path:
     * the `paths` entries as declared (not checked here), then each entry
     * under its address. An address starts with `#/`, so it cannot collide
     * with a `paths` key.
     *
     * @param array<string, mixed> $spec the document this instance was built from
     *
     * @return array<array-key, mixed>
     */
    public function withPaths(array $spec): array
    {
        $paths = is_array($spec['paths'] ?? null) ? $spec['paths'] : [];

        return $paths + array_map(static fn(array $entry): array => $entry['pathItem'], $this->entries);
    }

    /**
     * Why `$target` is not an entry: a malformed node on the way to it, or
     * the first part the document does not declare.
     *
     * @param array<string, mixed> $spec
     *
     * @return array{malformed: bool, message: string}
     */
    public function explainMiss(array $spec, OpenApiPathItem $target, string $specName, string $method): array
    {
        $address = $target->address();
        foreach ($this->defects as $defectAddress => $defect) {
            if ($address === $defectAddress || str_starts_with($address, $defectAddress . '/')) {
                return self::malformed($defect['label'], $defect['node'], $method, $address, $specName);
            }
        }

        $segments = $target->segments();
        if ($segments[0] === 'webhooks') {
            $name = $segments[1];
            if (OpenApiVersion::fromSpec($spec) === OpenApiVersion::V3_0) {
                return self::missing(sprintf(
                    "Webhook '%s' cannot be validated in '%s' spec: webhooks need OpenAPI 3.1+, and the document is OpenAPI 3.0.",
                    $name,
                    $specName,
                ));
            }

            return self::missing(sprintf(
                "Webhook '%s' is not declared in '%s' spec. Declared webhooks: %s.",
                $name,
                $specName,
                self::list(is_array($spec['webhooks'] ?? null) ? array_keys($spec['webhooks']) : []),
            ));
        }

        // paths / {template} / {field} | additionalOperations / {method} / callbacks / {name} / {expression}
        $path = $segments[1];
        $parentMethod = $segments[count($segments) - 4];
        $callbackName = $segments[count($segments) - 2];
        $expression = $segments[count($segments) - 1];
        // A custom (`additionalOperations`) method keeps its exact spelling.
        $parent = (count($segments) === 7 ? $parentMethod : strtoupper($parentMethod)) . ' ' . $path;

        $paths = $spec['paths'] ?? null;
        if (array_key_exists('paths', $spec) && MalformedSpecNode::isMalformed($paths)) {
            return self::malformed('paths', $paths, $method, $address, $specName);
        }
        if (!is_array($paths) || !array_key_exists($path, $paths)) {
            return self::missing(sprintf(
                "Callback parent path '%s' is not declared in '%s' spec (target %s).",
                $path,
                $specName,
                $address,
            ));
        }
        $pathItem = $paths[$path];
        if (MalformedSpecNode::isMalformed($pathItem)) {
            return self::malformed(sprintf('paths["%s"]', $path), $pathItem, $method, $address, $specName);
        }
        /** @var array<string, mixed> $pathItem */
        $resolved = OpenApiOperationResolver::resolve($pathItem, $parentMethod);
        if (!$resolved['found']) {
            return self::missing(sprintf(
                "Callback parent operation %s is not declared in '%s' spec. Defined methods: %s.",
                $parent,
                $specName,
                self::list(OpenApiPathSuggester::methodsForPathItem($pathItem)),
            ));
        }
        $operation = $resolved['operation'];
        if (MalformedSpecNode::isMalformed($operation)) {
            return self::malformed(sprintf('paths["%s"].%s', $path, $resolved['location']), $operation, $method, $address, $specName);
        }
        /** @var array<string, mixed> $operation */
        $callbacks = is_array($operation['callbacks'] ?? null) ? $operation['callbacks'] : [];
        if (!array_key_exists($callbackName, $callbacks)) {
            return self::missing(sprintf(
                "Callback '%s' is not declared on %s in '%s' spec. Declared callbacks: %s.",
                $callbackName,
                $parent,
                $specName,
                self::list(array_keys($callbacks)),
            ));
        }
        $callback = is_array($callbacks[$callbackName]) ? $callbacks[$callbackName] : [];
        $expressions = [];
        foreach (array_keys($callback) as $key) {
            if (!str_starts_with((string) $key, 'x-')) {
                $expressions[] = $key;
            }
        }

        return self::missing(sprintf(
            "Callback '%s' on %s does not declare expression '%s' in '%s' spec. Declared expressions: %s.",
            $callbackName,
            $parent,
            $expression,
            $specName,
            self::list($expressions),
        ));
    }

    /**
     * @param list<string> $segments
     * @param array<string, array{pathItem: array<string, mixed>, label: string}> $entries
     * @param array<string, array{node: mixed, label: string}> $defects
     *
     * @param-out array<string, array{pathItem: array<string, mixed>, label: string}> $entries
     * @param-out array<string, array{node: mixed, label: string}> $defects
     */
    private static function add(array $segments, string $label, mixed $pathItem, array &$entries, array &$defects): void
    {
        $address = self::address($segments);
        if (MalformedSpecNode::isMalformed($pathItem)) {
            $defects[$address] = ['node' => $pathItem, 'label' => $label];

            return;
        }
        /** @var array<string, mixed> $pathItem */
        $entries[$address] = ['pathItem' => $pathItem, 'label' => $label];
    }

    /**
     * @return list<string>
     */
    private static function operationSegments(string $location, string $method): array
    {
        return str_starts_with($location, 'additionalOperations') ? ['additionalOperations', $method] : [$location];
    }

    /**
     * @param list<string> $segments
     */
    private static function address(array $segments): string
    {
        return '#/' . implode('/', array_map(OpenApiRefResolver::escapePointerSegment(...), $segments));
    }

    /**
     * @param array<array-key, mixed> $names
     */
    private static function list(array $names): string
    {
        return $names === [] ? '(none)' : implode(', ', array_map(static fn(int|string $name): string => (string) $name, $names));
    }

    /**
     * @return array{malformed: bool, message: string}
     */
    private static function malformed(string $label, mixed $node, string $method, string $address, string $specName): array
    {
        return ['malformed' => true, 'message' => sprintf(
            "Malformed '%s' for %s %s in '%s' spec: expected object, got %s.",
            $label,
            $method,
            $address,
            $specName,
            MalformedSpecNode::describe($node),
        )];
    }

    /**
     * @return array{malformed: bool, message: string}
     */
    private static function missing(string $message): array
    {
        return ['malformed' => false, 'message' => $message];
    }
}
