<?php

declare(strict_types=1);

namespace Studio\Gesso\Validation\Strict;

use Studio\Gesso\Internal\AdvisoryWarning;

use function count;
use function implode;
use function sprintf;

/**
 * Immediate warning companion to the run-level aggregate gate.
 *
 * @internal Configured by the PHPUnit extension.
 */
final class StrictAdditionalPropertiesPerCallChecker
{
    private static StrictAdditionalPropertiesPerCallMode $mode = StrictAdditionalPropertiesPerCallMode::Off;

    private function __construct() {}

    public static function configure(StrictAdditionalPropertiesPerCallMode $mode): void
    {
        self::$mode = $mode;
    }

    public static function reset(): void
    {
        self::$mode = StrictAdditionalPropertiesPerCallMode::Off;
    }

    public static function isEnabled(): bool
    {
        return self::$mode !== StrictAdditionalPropertiesPerCallMode::Off;
    }

    /**
     * @param array<string, string> $findings pointer => property
     */
    public static function maybeWarn(
        string $method,
        string $path,
        string $statusKey,
        string $contentTypeKey,
        array $findings,
    ): void {
        if (!self::isEnabled() || $findings === []) {
            return;
        }

        $rows = [];
        foreach ($findings as $pointer => $property) {
            $rows[] = sprintf('  - %s (%s)', $pointer, $property);
        }
        AdvisoryWarning::raise(sprintf(
            "[OpenAPI Strict Additional Properties per-call] WARN: %s %s  %s  %s returned %d undocumented response propert%s:\n%s\n"
            . 'Action: declare the properties, explicitly document the object as open, or set `strict.additional_properties.per_call` to `off` in gesso.php.',
            $method,
            $path,
            $statusKey,
            $contentTypeKey,
            count($findings),
            count($findings) === 1 ? 'y' : 'ies',
            implode("\n", $rows),
        ));
    }
}
