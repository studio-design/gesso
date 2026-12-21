<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const PREG_SET_ORDER;

use stdClass;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Validation\Strict\StrictRequiredSchemaWalker;

use function array_is_list;
use function array_key_exists;
use function array_map;
use function array_pop;
use function array_slice;
use function count;
use function ctype_digit;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function preg_match_all;
use function rawurldecode;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtolower;

/**
 * Finds where a strict finding belongs in a spec as its author wrote it. The
 * runtime loader inlines every `$ref`, so its tree cannot say which node of
 * the file to edit; this walks the undereferenced document instead, following
 * references inside it and remembering how each node was reached.
 *
 * The rules mirror {@see StrictRequiredSchemaWalker}, which produced the
 * finding: `allOf` branches are looked through, the last branch declaring a
 * property wins, and a union is entered only when its other branches match
 * nothing but `null`.
 *
 * `trail` lists, for the node and for every `$ref` followed on the way to it,
 * the position and the reference target that position was reached through.
 *
 * @phpstan-type Segments list<int|string>
 * @phpstan-type Step array{base: null|Segments, at: Segments}
 * @phpstan-type Place array{node: mixed, base: null|Segments, at: Segments, trail: list<Step>}
 *
 * @internal Used by `gesso suggest`.
 */
final class SpecLocator
{
    public const EXTERNAL_REF = 'external-ref';
    public const WEBHOOK_OR_CALLBACK = 'webhook-or-callback';
    public const NOT_FOUND = 'not-found';
    public const NOT_DECLARED = 'property-not-declared';
    public const ALREADY_IN_SPEC = 'already-in-spec';
    private readonly bool $siblingsApply;

    /** @var array<string, array{to: Segments, count: int}> references inside the document, by target */
    private array $references = [];
    private bool $hasExternalReferences = false;

    /** Whether the lookup in progress stopped at a reference to another document. */
    private bool $leftDocument = false;

    /** @param array<string, mixed> $spec the document with its `$ref`s in place */
    public function __construct(private readonly array $spec)
    {
        // OpenAPI 3.0 ignores everything next to a `$ref`.
        $this->siblingsApply = OpenApiVersion::fromSpec($spec) !== OpenApiVersion::V3_0;
        $this->collectReferences($spec);
    }

    /**
     * The schema object that declares `$key`, whose `required` should list it.
     *
     * @return Place|string the place, or why there is none
     */
    public function declaring(string $endpoint, string $status, string $contentType, string $pointer, string $key): array|string
    {
        $layers = $this->objectAt($endpoint, $status, $contentType, self::tokens($pointer));
        if (is_string($layers)) {
            return $layers;
        }
        foreach ($layers as $layer) {
            if (in_array($key, self::map($layer['node'], 'required'), true)) {
                return self::ALREADY_IN_SPEC;
            }
        }

        return self::lastDeclaring($layers, $key) ?? ($this->leftDocument ? self::EXTERNAL_REF : self::NOT_DECLARED);
    }

    /**
     * The schema object whose `properties` should gain the property at
     * `$pointer`, the property's own location.
     *
     * @return Place|string the place, or why there is none
     */
    public function parentOf(string $endpoint, string $status, string $contentType, string $pointer, string $property): array|string
    {
        $tokens = self::tokens($pointer);
        if ($tokens === null || array_pop($tokens) !== $property) {
            return self::NOT_FOUND;
        }
        $layers = $this->objectAt($endpoint, $status, $contentType, $tokens);
        if (is_string($layers)) {
            return $layers;
        }
        if (self::lastDeclaring($layers, $property) !== null) {
            return self::ALREADY_IN_SPEC;
        }
        $open = null;
        foreach ($layers as $layer) {
            if (self::map($layer['node'], 'properties') !== []) {
                $open = $layer;
            }
        }
        if ($open !== null) {
            return $open;
        }
        foreach ($layers as $layer) {
            foreach (['anyOf', 'oneOf'] as $keyword) {
                $branches = self::map($layer['node'], $keyword);
                // Which branch the property belongs to is not known.
                if ($branches !== [] && StrictRequiredSchemaWalker::onlyNonNullBranch($branches) === null) {
                    return self::NOT_FOUND;
                }
            }
        }

        return $layers[0];
    }

    /**
     * Whether an edit at the place also changes what another part of the
     * document says: some reference other than the ones followed to reach it
     * points at the place or at something that contains it, or a followed one
     * led out of `components`, to a schema that is also in use where it is
     * written.
     *
     * @param Place $place
     */
    public function isShared(array $place): bool
    {
        foreach ([...$place['trail'], ['base' => $place['base'], 'at' => $place['at']]] as $step) {
            if ($step['base'] !== null && ($step['base'][0] ?? null) !== 'components') {
                return true;
            }
            $at = array_map(strval(...), $step['at']);
            foreach ($this->references as $reference) {
                $to = array_map(strval(...), $reference['to']);
                if (array_slice($at, 0, count($to)) !== $to) {
                    continue;
                }
                $followed = $step['base'] !== null && array_map(strval(...), $step['base']) === $to ? 1 : 0;
                if ($reference['count'] > $followed) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Another file may refer back to this document, which cannot be seen from here. */
    public function hasExternalReferences(): bool
    {
        return $this->hasExternalReferences;
    }

    /**
     * Split the strict checks' pointer notation into property names and
     * `null` for `[*]`; null when it is not in that notation.
     *
     * @return null|list<null|string>
     */
    private static function tokens(string $pointer): ?array
    {
        if ($pointer === '/' || $pointer === '') {
            return [];
        }
        $tokens = [];
        preg_match_all('~\[\*\]|/((?:(?!\[\*\])[^/])*)~', $pointer, $matches, PREG_SET_ORDER);
        $read = '';
        foreach ($matches as $match) {
            $read .= $match[0];
            $tokens[] = isset($match[1]) ? OpenApiRefResolver::unescapePointerSegment(str_replace('[~*]', '[*]', $match[1])) : null;
        }

        return $read === $pointer ? $tokens : null;
    }

    /**
     * @param list<Place> $layers
     *
     * @return null|Place
     */
    private static function lastDeclaring(array $layers, string $property): ?array
    {
        $found = null;
        foreach ($layers as $layer) {
            if (array_key_exists($property, self::map($layer['node'], 'properties'))) {
                $found = $layer;
            }
        }

        return $found;
    }

    /** @return array<array-key, mixed> */
    private static function map(mixed $node, string $key): array
    {
        return is_array($node) && is_array($node[$key] ?? null) ? $node[$key] : [];
    }

    /**
     * @param Place $place
     *
     * @return Place
     */
    private static function descend(array $place, int|string $key): array
    {
        return [
            'node' => is_array($place['node']) ? $place['node'][$key] ?? null : null,
            'base' => $place['base'],
            'at' => [...$place['at'], $key],
            'trail' => $place['trail'],
        ];
    }

    /**
     * Every schema object that applies at the body location, in the order
     * the strict-required walker merges them.
     *
     * @param null|list<null|string> $tokens
     *
     * @return non-empty-list<Place>|string
     */
    private function objectAt(string $endpoint, string $status, string $contentType, ?array $tokens): array|string
    {
        $this->leftDocument = false;
        // Not splitEndpointKey(), which upper-cases: custom methods are case-sensitive.
        [$method, $path] = [...explode(' ', $endpoint, 2), ''];
        if (str_starts_with($path, '#')) {
            return self::WEBHOOK_OR_CALLBACK;
        }
        if ($tokens === null) {
            return self::NOT_FOUND;
        }

        $place = ['node' => $this->spec, 'base' => null, 'at' => [], 'trail' => []];
        $item = $this->descendAll($place, ['paths', $path]);
        $operation = $item === null ? null : $this->child($item, strtolower($method))
            ?? $this->descendAll($item, ['additionalOperations', $method]);
        $schema = $operation === null ? null : $this->descendAll($operation, ['responses', $status, 'content', $contentType, 'schema']);
        if ($schema === null) {
            return $this->stopped();
        }

        $layers = $this->layers($schema, []);
        foreach ($tokens as $token) {
            $next = null;
            if ($token !== null) {
                $owner = self::lastDeclaring($layers, $token);
                $next = $owner === null ? null : self::descend(self::descend($owner, 'properties'), $token);
            } else {
                foreach ($layers as $layer) {
                    // `[*]` does not say which element, and these have schemas of their own.
                    if (self::map($layer['node'], 'prefixItems') !== []) {
                        return self::NOT_FOUND;
                    }
                    if ($next === null && is_array($layer['node']) && isset($layer['node']['items'])) {
                        $next = self::descend($layer, 'items');
                    }
                }
            }
            if ($next === null) {
                return $this->stopped();
            }
            $this->leftDocument = false;
            $layers = $this->layers($next, []);
        }

        return $layers === [] ? $this->stopped() : $layers;
    }

    private function stopped(): string
    {
        return $this->leftDocument ? self::EXTERNAL_REF : self::NOT_FOUND;
    }

    /**
     * @param Place $place
     * @param list<string> $keys
     *
     * @return null|Place
     */
    private function descendAll(array $place, array $keys): ?array
    {
        foreach ($keys as $key) {
            $place = $this->child($place, $key);
            if ($place === null) {
                return null;
            }
        }

        return $place;
    }

    /**
     * The member of a non-schema object, looking through its `$ref`.
     *
     * @param Place $place
     *
     * @return null|Place
     */
    private function child(array $place, string $key): ?array
    {
        for ($hops = 0; $hops <= count($this->references); $hops++) {
            if (!is_array($place['node'])) {
                return null;
            }
            if (array_key_exists($key, $place['node'])) {
                return self::descend($place, $key);
            }
            $target = $this->follow($place);
            if ($target === null) {
                return null;
            }
            $place = $target;
        }

        return null;
    }

    /**
     * @param Place $place
     * @param array<string, true> $seen references already followed, so a cycle ends
     *
     * @return list<Place>
     */
    private function layers(array $place, array $seen): array
    {
        $node = $place['node'] instanceof stdClass ? [] : $place['node'];
        if (!is_array($node)) {
            return [];
        }
        $place['node'] = $node;

        $layers = [];
        if (is_string($node['$ref'] ?? null)) {
            $target = isset($seen[$node['$ref']]) ? null : $this->follow($place);
            if ($target !== null) {
                $layers = $this->layers($target, [...$seen, $node['$ref'] => true]);
            }
            if (!$this->siblingsApply || count($node) === 1) {
                return $layers;
            }
        }
        $layers[] = $place;

        foreach (self::map($node, 'allOf') as $index => $_) {
            $layers = [...$layers, ...$this->layers(self::descend(self::descend($place, 'allOf'), $index), $seen)];
        }
        foreach (['anyOf', 'oneOf'] as $keyword) {
            $only = StrictRequiredSchemaWalker::onlyNonNullBranch(self::map($node, $keyword));
            if ($only !== null) {
                $layers = [...$layers, ...$this->layers(self::descend(self::descend($place, $keyword), $only), $seen)];
            }
        }

        return $layers;
    }

    /**
     * @param Place $place
     *
     * @return null|Place
     */
    private function follow(array $place): ?array
    {
        $reference = is_array($place['node']) ? $place['node']['$ref'] ?? null : null;
        if (!is_string($reference)) {
            return null;
        }
        if (!str_starts_with($reference, '#')) {
            $this->leftDocument = true;

            return null;
        }
        $to = $this->target($reference);
        if ($to === null) {
            return null;
        }
        $node = $this->spec;
        foreach ($to as $segment) {
            if (!is_array($node) || !array_key_exists($segment, $node)) {
                return null;
            }
            $node = $node[$segment];
        }

        return [
            'node' => $node,
            'base' => $to,
            'at' => $to,
            'trail' => [...$place['trail'], ['base' => $place['base'], 'at' => $place['at']]],
        ];
    }

    /**
     * The segments a `#...` reference names, list positions as integers;
     * null for an anchor.
     *
     * @return null|Segments
     */
    private function target(string $reference): ?array
    {
        if ($reference === '#') {
            return [];
        }
        if (!str_starts_with($reference, '#/')) {
            return null;
        }
        $segments = [];
        $node = $this->spec;
        foreach (array_slice(explode('/', $reference), 1) as $raw) {
            $segment = OpenApiRefResolver::unescapePointerSegment(rawurldecode($raw));
            if (is_array($node) && $node !== [] && array_is_list($node) && ctype_digit($segment)) {
                $segment = (int) $segment;
            }
            $segments[] = $segment;
            $node = is_array($node) ? $node[$segment] ?? null : null;
        }

        return $segments;
    }

    private function collectReferences(mixed $node): void
    {
        if (!is_array($node)) {
            return;
        }
        if (is_string($node['$ref'] ?? null)) {
            $this->countReference($node['$ref']);
        }
        // A mapping names schemas by reference or by component name.
        $discriminator = self::map($node, 'discriminator');
        foreach ([...self::map($discriminator, 'mapping'), $discriminator['defaultMapping'] ?? null] as $target) {
            if (is_string($target)) {
                $this->countReference(str_contains($target, '/') || str_contains($target, '#') || str_contains($target, '.')
                    ? $target
                    : '#/components/schemas/' . $target);
            }
        }
        foreach ($node as $child) {
            $this->collectReferences($child);
        }
    }

    private function countReference(string $reference): void
    {
        if (!str_starts_with($reference, '#')) {
            $this->hasExternalReferences = true;

            return;
        }
        $to = $this->target($reference);
        if ($to === null) {
            return;
        }
        $key = implode('/', array_map(static fn(int|string $s): string => OpenApiRefResolver::escapePointerSegment((string) $s), $to));
        $this->references[$key] = ['to' => $to, 'count' => ($this->references[$key]['count'] ?? 0) + 1];
    }
}
