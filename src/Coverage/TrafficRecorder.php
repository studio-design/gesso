<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PREG_SPLIT_NO_EMPTY;

use Closure;
use RuntimeException;
use stdClass;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Internal\CurlCommandFormatter;
use Studio\Gesso\Internal\Diagnostics;
use Studio\Gesso\Internal\RunState;
use Studio\Gesso\Spec\OpenApiPathMatcher;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Spec\RecursiveSchema;
use Studio\Gesso\Spec\UnresolvedRef;
use Studio\Gesso\Validation\Support\ContentTypeMatcher;
use Studio\Gesso\Validation\Support\DeferredBodyPresence;
use Studio\Gesso\Validation\Support\FormBodyDecoder;
use Throwable;
use WeakMap;

use function array_filter;
use function array_map;
use function bin2hex;
use function chmod;
use function count;
use function explode;
use function fopen;
use function fwrite;
use function get_object_vars;
use function getmypid;
use function implode;
use function is_array;
use function is_string;
use function json_encode;
use function preg_match;
use function preg_match_all;
use function preg_split;
use function random_bytes;
use function sha1;
use function sprintf;
use function str_contains;
use function strlen;
use function strtolower;
use function substr;

/**
 * Appends each validated request and response, redacted, to a JSONL file in
 * `coverage.traffic_dir` so they can be replayed against another spec (issue
 * #779). One file per process; the line format (`"v": 1`) is internal to gesso.
 * Validators read {@see self::current()} when constructed, like the strict
 * trackers, so the default-off path costs one null check per validation.
 *
 * Redaction always uses the default `validation.redact_names` list on top of
 * the configured one, so `redact_names: []` cannot turn it off. A property or
 * parameter declared `format: password` anywhere in the spec is redacted by
 * name wherever it appears: the recorder sees values, not schema positions.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class TrafficRecorder
{
    public const MAX_RECORD_BYTES = 65536;
    private const VERSION = 1;
    private const JSON_FLAGS = JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** @var null|resource */
    private $handle;
    private ?int $pid = null;
    private bool $stopped = false;

    /** @var array<string, true> sha1 of every line written */
    private array $written = [];

    /** @var array<string, array<string, true>> spec name → lower-cased `format: password` names */
    private array $passwordNames = [];

    /** @var WeakMap<DecodedBody, 'sent'|'skip'> what an adapter said about an absent body it passed on */
    private WeakMap $adapterBodies;

    public function __construct(private readonly string $dir)
    {
        $this->adapterBodies = new WeakMap();
    }

    public static function current(): ?self
    {
        return RunState::slots()->traffic;
    }

    public static function setCurrent(self $recorder): void
    {
        RunState::slots()->traffic = $recorder;
    }

    public static function resetCurrent(): void
    {
        RunState::slots()->traffic = null;
    }

    /**
     * What an HttpFoundation adapter knows about an absent body it passes on:
     * that the response carried an opaque body the validator does not read,
     * or that it stands in for a body that failed to decode (the exchange is
     * then not recorded, as with PSR-7). Keyed by the instance, so it cannot
     * reach another exchange.
     */
    public function describeAbsentBody(DecodedBody $body, bool $sent, bool $decodeFailed): void
    {
        if ($decodeFailed || $sent) {
            $this->adapterBodies[$body] = $decodeFailed ? 'skip' : 'sent';
        }
    }

    /**
     * @param array<string, mixed> $query
     * @param array<array-key, mixed> $headers
     * @param array<string, mixed> $cookies
     * @param null|string $matchedPath the spec path template `$path` matched, to find its parameters
     * @param null|DeferredBodyPresence $presence whether an opaque body passed as absent was sent
     */
    public function request(
        string $spec,
        string $method,
        string $path,
        array $query,
        ?string $rawQuery,
        array $headers,
        array $cookies,
        ?string $contentType,
        ?int $responseStatus,
        DecodedBody $body,
        ?string $matchedPath,
        ?DeferredBodyPresence $presence = null,
    ): void {
        $described = $this->adapterBodies[$body] ?? null;
        if ($this->stopped || $described === 'skip') {
            return;
        }
        if ($described === 'sent') {
            $presence = new DeferredBodyPresence(static fn(): bool => true);
        }
        $isSensitive = $this->sensitivity($spec);
        $this->write([
            'v' => self::VERSION,
            'kind' => 'request',
            'spec' => $spec,
            'method' => $method,
            'path' => self::redactPath($path, $matchedPath, $isSensitive),
            'query' => (object) CurlCommandFormatter::redactValues($query, $isSensitive),
            'raw_query' => $rawQuery === null ? null : CurlCommandFormatter::redactPairs($rawQuery, $isSensitive),
            'headers' => (object) self::redactHeaders($headers, $isSensitive),
            // Cookie values are session material whatever their name.
            'cookies' => (object) array_map(static fn(): string => CurlCommandFormatter::REDACTED_PLACEHOLDER, $cookies),
            'content_type' => $contentType,
            'response_status' => $responseStatus,
            'body' => self::body($body, $presence, $contentType, $isSensitive),
        ]);
    }

    /**
     * @param null|array<array-key, mixed> $headers
     * @param null|string $matchedPath see {@see self::request()}
     * @param null|DeferredBodyPresence $presence see {@see self::request()}
     */
    public function response(
        string $spec,
        string $method,
        string $path,
        int $status,
        ?string $contentType,
        ?array $headers,
        DecodedBody $body,
        ?string $matchedPath,
        ?DeferredBodyPresence $presence = null,
    ): void {
        $described = $this->adapterBodies[$body] ?? null;
        if ($this->stopped || $described === 'skip') {
            return;
        }
        if ($described === 'sent') {
            $presence = new DeferredBodyPresence(static fn(): bool => true);
        }
        $isSensitive = $this->sensitivity($spec);
        $this->write([
            'v' => self::VERSION,
            'kind' => 'response',
            'spec' => $spec,
            'method' => $method,
            'path' => self::redactPath($path, $matchedPath, $isSensitive),
            'status' => $status,
            'content_type' => $contentType,
            'headers' => $headers === null ? null : (object) self::redactHeaders($headers, $isSensitive),
            'body' => self::body($body, $presence, $contentType, $isSensitive),
        ]);
    }

    /**
     * @param array<array-key, mixed> $headers
     * @param Closure(string): bool $isSensitive
     *
     * @return array<array-key, mixed>
     */
    private static function redactHeaders(array $headers, Closure $isSensitive): array
    {
        $redacted = [];
        foreach ($headers as $name => $value) {
            $name = (string) $name;
            if (!$isSensitive($name)) {
                $redacted[$name] = $value;

                continue;
            }
            // Keep the scheme so the replay still selects the same security scheme.
            $keepScheme = str_contains(strtolower($name), 'authorization');
            $redact = static fn(mixed $single): string => $keepScheme && is_string($single) && preg_match('/^(\S+)\s+\S/', $single, $match) === 1
                ? $match[1] . ' ' . CurlCommandFormatter::REDACTED_PLACEHOLDER
                : CurlCommandFormatter::REDACTED_PLACEHOLDER;
            $redacted[$name] = is_array($value) ? array_map($redact, $value) : $redact($value);
        }

        return $redacted;
    }

    /**
     * Replace the segments that fill a sensitive `{parameter}` of the matched
     * template. Template segments line up with the trailing request segments,
     * as a stripped prefix or server base path only adds leading ones; a path
     * that does not line up is kept, as in failure output.
     *
     * @param Closure(string): bool $isSensitive
     */
    private static function redactPath(string $path, ?string $template, Closure $isSensitive): string
    {
        if ($template === null || !str_contains($template, '{')) {
            return $path;
        }
        // Align the way the matcher does: trailing slashes off both sides.
        $trimmed = OpenApiPathMatcher::trimTrailingSlash($path);
        $actual = explode('/', $trimmed);
        $segments = explode('/', OpenApiPathMatcher::trimTrailingSlash($template));
        $offset = count($actual) - count($segments);
        if ($offset < 0) {
            return $path;
        }
        foreach ($segments as $index => $segment) {
            if (preg_match_all('/\{([^}]+)\}/', $segment, $names) > 0 && array_filter($names[1], $isSensitive) !== []) {
                $actual[$index + $offset] = CurlCommandFormatter::REDACTED_PLACEHOLDER;
            }
        }

        return implode('/', $actual) . substr($path, strlen($trimmed));
    }

    /**
     * @param Closure(string): bool $isSensitive
     *
     * @return array<string, mixed>
     */
    private static function body(DecodedBody $body, ?DeferredBodyPresence $presence, ?string $contentType, Closure $isSensitive): array
    {
        if (!$body->present) {
            try {
                return $presence?->isPresent() === true ? ['present' => true, 'omitted' => 'media_type'] : ['present' => false];
            } catch (RuntimeException) {
                // Unknown is not absent: a replay must not read it as "no body sent".
                return ['present' => null, 'omitted' => 'presence_unknown'];
            }
        }
        if (!CurlCommandFormatter::rendersBody($contentType)) {
            return ['present' => true, 'omitted' => 'media_type'];
        }
        $value = $body->value;

        return [
            'present' => true,
            'json_types' => $body->preservesJsonTypes,
            'value' => match (true) {
                $value instanceof stdClass => (object) CurlCommandFormatter::redactValues(get_object_vars($value), $isSensitive),
                is_array($value) => CurlCommandFormatter::redactValues($value, $isSensitive),
                // PSR-7 hands a raw urlencoded body over undecoded.
                is_string($value) && ContentTypeMatcher::normalizeMediaType($contentType ?? '') === FormBodyDecoder::URLENCODED => CurlCommandFormatter::redactPairs($value, $isSensitive),
                default => $value,
            },
        ];
    }

    /**
     * Names of the properties and parameters whose schema, or a direct
     * `allOf` / `anyOf` / `oneOf` member of it, is `format: password`.
     *
     * @param array<array-key, mixed> $node
     * @param array<string, true> $names
     * @param array<string, true> $seen recursive schemas already read
     *
     * @return array<string, true>
     */
    private static function passwordNames(array $node, array $names = [], array &$seen = []): array
    {
        if (is_array($node['properties'] ?? null)) {
            foreach ($node['properties'] as $name => $schema) {
                if (self::isPassword($schema)) {
                    $names[strtolower((string) $name)] = true;
                }
            }
        }
        if (is_string($node['name'] ?? null) && self::isPassword($node['schema'] ?? null)) {
            $names[strtolower($node['name'])] = true;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                $names = self::passwordNames($child, $names, $seen);
            } elseif ($child instanceof RecursiveSchema && !isset($seen[$child->name])) {
                $seen[$child->name] = true;
                $names = self::passwordNames($child->schema(), $names, $seen);
            }
        }

        return $names;
    }

    private static function isPassword(mixed $schema): bool
    {
        if (!is_array($schema)) {
            return false;
        }
        $schema = RecursiveSchema::unfold($schema);
        if (($schema['format'] ?? null) === 'password') {
            return true;
        }
        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            foreach (is_array($schema[$keyword] ?? null) ? $schema[$keyword] : [] as $member) {
                if (is_array($member) && (RecursiveSchema::unfold($member)['format'] ?? null) === 'password') {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return Closure(string): bool */
    private function sensitivity(string $spec): Closure
    {
        $passwordNames = $this->passwordNames[$spec] ??= self::passwordNames(OpenApiSpecLoader::loadConfined($spec));

        $isSensitive = static function (string $name) use ($passwordNames): bool {
            if (CurlCommandFormatter::isSensitiveName($name)) {
                return true;
            }
            $lower = strtolower($name);
            foreach (CurlCommandFormatter::DEFAULT_REDACT_NAMES as $needle) {
                if (str_contains($lower, $needle)) {
                    return true;
                }
            }

            return isset($passwordNames[$lower]);
        };

        // A deepObject or bracketed form key (`user[pin]`) is judged by each of its names too.
        return static fn(string $name): bool => $isSensitive($name) ||
            (str_contains($name, '[') && array_filter(preg_split('/[\[\]]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [], $isSensitive) !== []);
    }

    /** @param array<string, mixed> $record */
    private function write(array $record): void
    {
        // A broken `$ref` hides which names are `format: password`, and
        // `traffic:check` refuses such a document anyway.
        if (UnresolvedRef::in(OpenApiSpecLoader::loadConfined($record['spec'])) !== []) {
            return;
        }
        $line = json_encode($record, self::JSON_FLAGS);
        if ($line === false || strlen($line) > self::MAX_RECORD_BYTES) {
            if ($record['body']['present'] && !isset($record['body']['omitted'])) {
                $record['body'] = ['present' => true, 'omitted' => $line === false ? 'unencodable' : 'too_large'];
                $record['truncated'] = true;
                $line = json_encode($record, self::JSON_FLAGS);
            }
            if ($line === false || strlen($line) > self::MAX_RECORD_BYTES) {
                return;
            }
        }
        $hash = sha1($line);
        if (isset($this->written[$hash])) {
            return;
        }

        $line .= "\n";
        $pid = (int) getmypid();
        // A forked child opens its own file.
        if ($this->handle === null || $this->pid !== $pid) {
            try {
                $path = sprintf('%s/traffic-%d-%s.jsonl', $this->dir, $pid, bin2hex(random_bytes(8)));
                $handle = @fopen($path, 'xb');
                if ($handle === false || !@chmod($path, 0o600)) {
                    $this->stop(sprintf('could not create "%s"', $path));

                    return;
                }
            } catch (Throwable $e) {
                $this->stop($e->getMessage());

                return;
            }
            $this->handle = $handle;
            $this->pid = $pid;
        }
        if (@fwrite($this->handle, $line) !== strlen($line)) {
            $this->stop(sprintf('could not write to the traffic file in "%s"', $this->dir));

            return;
        }
        $this->written[$hash] = true;
    }

    /** Recording is a side channel: one warning, then the tests carry on unrecorded. */
    private function stop(string $reason): void
    {
        $this->stopped = true;
        Diagnostics::stderr("[Gesso] WARNING: traffic recording stopped ({$reason}); the rest of this process's exchanges are not recorded.\n");
    }
}
