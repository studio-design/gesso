<?php

declare(strict_types=1);

namespace Studio\Gesso\Internal;

use const JSON_ERROR_DEPTH;
use const JSON_THROW_ON_ERROR;

use DateTimeInterface;
use JsonException;
use stdClass;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSchemaConverter;
use Studio\Gesso\Validation\Support\ObjectConverter;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

use function array_is_list;
use function get_debug_type;
use function get_object_vars;
use function in_array;
use function is_array;
use function is_object;
use function json_decode;
use function preg_replace_callback;
use function rtrim;
use function sprintf;
use function str_contains;

/**
 * Pure decoder for in-memory spec documents (JSON / YAML strings).
 * Both `ExternalRefLoader` (filesystem-based) and `HttpRefLoader`
 * (network-based) call into this once they have the raw body in hand,
 * so the parse + mapping-root checks live in one place.
 *
 * `$context` is a free-form string that surfaces in error messages so
 * the caller can pinpoint which ref / file / URL produced the failure
 * without the decoder having to know the source.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class SpecDocumentDecoder
{
    /**
     * Keys whose value is sample or default data, never Schema keywords;
     * `enum` items are data too. The values keep their JSON types through
     * {@see OpenApiDocumentShapeNormalizer}.
     */
    public const DATA_KEYS = ['default', 'example', 'examples', 'const'];

    private function __construct() {}

    /**
     * @return ($reference is true ? array<string, mixed>|bool : array<string, mixed>)
     *
     * @throws InvalidOpenApiSpecException on malformed JSON or non-mapping root
     */
    public static function decodeJson(string $content, string $context, bool $reference = false): array|bool
    {
        try {
            $decoded = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
            if ($reference && ($decoded === true || $decoded === false)) {
                return $decoded;
            }
        } catch (JsonException $e) {
            // The depth-limit case has a different ergonomic story than a
            // syntax error — surface it explicitly so the user knows the
            // fix is "increase nesting tolerance" rather than "fix your JSON".
            $message = $e->getCode() === JSON_ERROR_DEPTH
                ? sprintf(
                    'JSON document %s exceeds the 512-level nesting limit (likely a deeply '
                    . 'recursive schema). %s',
                    $context,
                    $e->getMessage(),
                )
                : sprintf('Failed to parse JSON document %s: %s', $context, $e->getMessage());

            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::MalformedJson,
                $message,
                ref: $context,
                previous: $e,
            );
        }

        self::restoreJsonPrecision($content, $decoded);

        return self::ensureMappingRoot(self::normalizeObjectMaps($decoded), $context);
    }

    /**
     * @param bool $cache whether {@see YamlDocumentCache} may keep the result; only for a local file
     *
     * @return ($reference is true ? array<string, mixed>|bool : array<string, mixed>)
     *
     * @throws InvalidOpenApiSpecException on missing YAML library, parse failure, or non-mapping root
     */
    public static function decodeYaml(string $content, string $context, bool $reference = false, bool $cache = false): array|bool
    {
        if (!YamlAvailability::isAvailable()) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::YamlLibraryMissing,
                'Loading YAML documents requires symfony/yaml. '
                . 'Install it via: composer require --dev symfony/yaml',
                ref: $context,
            );
        }

        $file = $cache ? YamlDocumentCache::fileFor($content) : null;
        $cached = $file === null ? null : YamlDocumentCache::read($file);
        if ($cached !== null) {
            return $cached;
        }

        try {
            $decoded = Yaml::parse($content, Yaml::PARSE_OBJECT_FOR_MAP | Yaml::PARSE_DATETIME);
            if ($reference && ($decoded === true || $decoded === false)) {
                return $decoded;
            }
        } catch (ParseException $e) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::MalformedYaml,
                sprintf('Failed to parse YAML document %s: %s', $context, $e->getMessage()),
                ref: $context,
                previous: $e,
            );
        } catch (Throwable $e) {
            // Symfony's parser raises non-ParseException classes for some
            // inputs (e.g. \InvalidArgumentException on malformed Unicode,
            // \Error on memory exhaustion mid-parse). Without this catch
            // those propagate as raw stack traces and never receive an
            // InvalidOpenApiSpecReason tag. Re-wrap so consumers can
            // branch on `$reason` consistently.
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::MalformedYaml,
                sprintf('YAML document %s failed to decode: %s', $context, $e->getMessage()),
                ref: $context,
                previous: $e,
            );
        }

        $decoded = self::ensureMappingRoot(self::normalizeObjectMaps($decoded), $context);
        if ($file !== null) {
            YamlDocumentCache::write($file, $decoded);
        }

        return $decoded;
    }

    /**
     * Convert non-empty parsed object maps back to the array representation
     * used by the validator, while temporarily retaining every nested empty
     * object. PHP associative decoding otherwise collapses both `{}` and `[]`
     * to `[]` before the document structure is known.
     *
     * @internal Shared with the root spec loader so root and external `$ref`
     *           documents retain identical collection-shape semantics.
     */
    public static function normalizeObjectMaps(mixed $decoded): mixed
    {
        return self::normalizeValue($decoded, true);
    }

    /**
     * Keep a boolean in the external document cache until the use site
     * is known. A reference to a Response Object must still reject it,
     * even if a Schema Object previously loaded the very same file.
     *
     * @return array<string, mixed>
     */
    public static function ensureMappingRoot(mixed $decoded, string $context, bool $allowBooleanSchema = false): array
    {
        if ($allowBooleanSchema) {
            $decoded = match ($decoded) {
                true, false => OpenApiSchemaConverter::booleanSchema($decoded),
                default => $decoded,
            };
        }

        if (!is_array($decoded)) {
            throw new InvalidOpenApiSpecException(
                InvalidOpenApiSpecReason::NonMappingRoot,
                sprintf('Document %s must decode to a mapping (got %s)', $context, get_debug_type($decoded)),
                ref: $context,
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private static function normalizeValue(
        mixed $value,
        bool $isRoot,
        bool $isNamedMap = false,
        bool $isData = false,
    ): mixed {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            if (!$isRoot && $properties === []) {
                return $value;
            }

            // Most leaf maps contain only scalars. Keep their storage shared
            // with the decoded document until a child actually needs replacing.
            foreach ($properties as $key => $child) {
                if (!is_array($child) && !is_object($child)) {
                    continue;
                }

                // An object-valued `enum` keyword is malformed, yet would
                // collapse into a list here (`{"0": "red"}` to ["red"]). The
                // resolver never walks `enum`, so the object survives `$ref`
                // resolution for the loader to record. Keys of a user-named
                // map are names, not keywords — the resolver's own rule — and
                // nothing under sample/default data is a keyword at all.
                $isKeyword = !$isNamedMap && !$isData;
                if ($isKeyword && $key === 'enum' && $child instanceof stdClass) {
                    // ponytail: only direct members; a date nested deeper in a malformed object enum stays an object.
                    foreach (get_object_vars($child) as $name => $member) {
                        if ($member instanceof DateTimeInterface) {
                            $child->{$name} = self::dateString($member);
                        }
                    }
                    continue;
                }
                // The reverse collapse: a Links map `{"0": …}` becomes the same
                // list as a malformed `links: […]`, and so do `properties` and
                // the other maps of a schema. Tag the JSON array as an object
                // so LinkFollower and the schema validator can still reject it.
                if ($isKeyword && ($key === 'links' || isset(ObjectConverter::SCHEMA_MAP_KEYWORDS[$key])) && is_array($child) && $child !== [] && array_is_list($child)) {
                    $properties[$key] = (object) self::normalizeValue($child, false);

                    continue;
                }
                $properties[$key] = self::normalizeValue(
                    $child,
                    false,
                    $isKeyword && (in_array($key, OpenApiRefResolver::USER_NAMED_MAP_KEYS, true) || isset(ObjectConverter::SCHEMA_MAP_KEYWORDS[$key])),
                    $isData || ($isKeyword && ($key === 'enum' || in_array($key, self::DATA_KEYS, true))),
                );
            }

            return $properties;
        }

        if ($value instanceof DateTimeInterface) {
            return self::dateString($value);
        }

        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $child) {
            if (is_array($child) || is_object($child)) {
                $value[$key] = self::normalizeValue($child, false, isData: $isData);
            }
        }

        return $value;
    }

    /**
     * A parallel lookup only for documents where float rounding can change
     * a count. The source has already passed json_decode. Match an ordinary
     * count name or the suffix from its last Unicode escape. An unescaped
     * closing quote cannot occur inside a string. Decode the corrected copy
     * only on loss, so duplicate keys, arrays and escaped names line up.
     */
    private static function restoreJsonPrecision(string $json, mixed $decoded): void
    {
        // Up to 15 decimal digits round trip through a double. An exponent
        // can also move a short mantissa out of range or underflow to zero.
        $name = 'm(?:in|ax)(?:Length|Items|Properties)';
        if (str_contains($json, '\\u00')) {
            $name = '(?:' . $name . '|\\\\u00[\da-fA-F]{2}[a-zA-Z]*+)';
        }
        $corrected = preg_replace_callback(
            '~' . $name . '"\s*+:\s*+\K-?(?=[0-9.]{16}|[0-9.]++[eE])[0-9]++[.eE][0-9.eE+-]++~',
            static fn(array $match): string => SchemaCount::correctJsonNumber($match[0]),
            $json,
        );
        if ($corrected !== null && $corrected !== $json) {
            SchemaCount::restoreCounts($decoded, json_decode($corrected, true, 512, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Spell an unquoted YAML date as the string a JSON spec would carry.
     * symfony/yaml follows YAML 1.1 and has no switch to leave such a scalar
     * alone, so the source text is gone by the time it gets here: the result
     * is canonical (`Y-m-d`, or `Y-m-d\TH:i:s` plus the fraction and zone as
     * written), not verbatim. A space separator becomes `T`, single-digit
     * fields are padded, a zone-less midnight date-time reads as a date, and
     * an impossible day rolls over (`2026-02-30` to `2026-03-02`).
     */
    private static function dateString(DateTimeInterface $date): string
    {
        // symfony/yaml parses a scalar that names no zone in `UTC`; a written
        // `Z` or offset keeps its own zone name.
        $zone = $date->getTimezone()->getName();
        if ($zone === 'UTC' && $date->format('His.u') === '000000.000000') {
            return $date->format('Y-m-d');
        }

        return $date->format('Y-m-d\TH:i:s')
            . rtrim($date->format('.u'), '0.')
            . match ($zone) {
                'UTC' => '',
                'Z' => 'Z',
                default => $date->format('P'),
            };
    }
}
