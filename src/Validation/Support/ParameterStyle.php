<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Support;

use Studio\Gesso\OpenApiVersion;

use function array_key_exists;
use function implode;
use function in_array;
use function is_bool;
use function is_string;
use function sprintf;

/**
 * A parameter's declared `style` / `explode` (OAS 3.2 §4.12.2.2, Style
 * Examples §4.12.6) and the spelling that follows from it: the `label` /
 * `matrix` prefix and the delimiter between elements.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final readonly class ParameterStyle
{
    private const DELIMITERS = [
        'simple' => ',',
        'form' => ',',
        'label' => ',',
        'matrix' => ',',
        'pipeDelimited' => '|',
        'spaceDelimited' => ' ',
        'cookie' => ',',
    ];

    /**
     * The styles each location allows: the Style Values table of OAS 3.0.4,
     * 3.1.2 and 3.2.0 §Parameter Object, and their meta-schemas. `cookie`
     * joins `form` in 3.2 ({@see self::defect()}).
     */
    private const ALLOWED = [
        'path' => ['simple', 'label', 'matrix'],
        'header' => ['simple'],
        'query' => ['form', 'spaceDelimited', 'pipeDelimited', 'deepObject'],
        'cookie' => ['form'],
    ];

    private function __construct(
        public string $style,
        public bool $explode,
    ) {}

    /**
     * The declared `style` and `explode`, defaulted by location (OAS 3.2
     * §4.12.2.2), or `null` for a style {@see ParameterStyleDeserializer}
     * does not read. An explicit `style: null` / `explode: null` is a
     * malformed declaration, not an unspecified one, so it must not collapse
     * to the defaults.
     *
     * @param array<string, mixed> $parameter
     */
    public static function of(array $parameter): ?self
    {
        $style = array_key_exists('style', $parameter)
            ? $parameter['style']
            : (in_array($parameter['in'] ?? 'query', ['path', 'header'], true) ? 'simple' : 'form');
        // OAS 3.2 `explode`: "When `style` is `form` or `cookie`, the default value is `true`."
        $explode = array_key_exists('explode', $parameter) ? $parameter['explode'] : in_array($style, ['form', 'cookie'], true);

        return is_string($style) && is_bool($explode) && isset(self::DELIMITERS[$style]) ? new self($style, $explode) : null;
    }

    /**
     * Why a schema-form parameter's declared `style` / `explode` is invalid
     * for its `in`, or null when it is valid. A `content` parameter (no
     * `schema`) and a location without a style table (`querystring`) are out
     * of scope.
     *
     * @param array<string, mixed> $parameter
     */
    public static function defect(array $parameter, OpenApiVersion $version): ?string
    {
        $in = $parameter['in'] ?? null;
        if (!array_key_exists('schema', $parameter) || !is_string($in) || !isset(self::ALLOWED[$in])) {
            return null;
        }
        if (array_key_exists('style', $parameter) && !is_string($parameter['style'])) {
            return "'style' must be a string";
        }
        if (array_key_exists('explode', $parameter) && !is_bool($parameter['explode'])) {
            return "'explode' must be a boolean";
        }
        if (!array_key_exists('style', $parameter)) {
            return null;
        }

        $allowed = self::ALLOWED[$in];
        if ($in === 'cookie' && $version === OpenApiVersion::V3_2) {
            $allowed[] = 'cookie';
        }

        return in_array($parameter['style'], $allowed, true) ? null : sprintf(
            "declares 'style: %s', which OpenAPI %s does not allow for an 'in: %s' parameter (allowed: %s)",
            $parameter['style'],
            $version->value,
            $in,
            implode(', ', $allowed),
        );
    }

    /**
     * How an object parameter's properties travel as values of their own:
     * `deepObject` (`color[R]=100`), or exploded `form` / `cookie`
     * (`R=100&G=200`). `null` when they do not.
     *
     * @param array<string, mixed> $parameter
     *
     * @return null|'cookie'|'deepObject'|'form'
     */
    public static function objectSpread(array $parameter): ?string
    {
        $style = $parameter['style'] ?? 'form';
        if ($style === 'deepObject') {
            return 'deepObject';
        }

        return in_array($style, ['form', 'cookie'], true) && ($parameter['explode'] ?? true) === true ? $style : null;
    }

    /**
     * The leading delimiter a value of this style starts with.
     *
     * @param null|'array'|'object' $kind
     */
    public function prefix(?string $kind, string $name): string
    {
        return match ($this->style) {
            'label' => '.',
            // Style Examples: `;color=blue`, `;color=blue;color=black`, and an
            // exploded object drops the name: `;R=100;G=200`.
            'matrix' => match (true) {
                $this->explode && $kind === 'object' => ';',
                $this->explode && $kind === 'array' => ";{$name}=",
                default => ";{$name}",
            },
            default => '',
        };
    }

    /**
     * The delimiter between elements (or key/value pieces) after the prefix.
     *
     * @param null|'array'|'object' $kind
     */
    public function delimiter(?string $kind, string $name): string
    {
        if ($this->style === 'label') {
            return $this->explode ? '.' : ',';
        }
        if ($this->style === 'matrix' && $this->explode && $kind !== null) {
            return $kind === 'object' ? ';' : ";{$name}=";
        }

        return self::DELIMITERS[$this->style];
    }
}
