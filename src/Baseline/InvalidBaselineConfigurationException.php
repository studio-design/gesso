<?php

declare(strict_types=1);

namespace Studio\Gesso\Baseline;

use RuntimeException;
use Studio\Gesso\PHPUnit\OpenApiCoverageExtension;

/**
 * Thrown by {@see OpenApiCoverageExtension} when a baseline is misconfigured
 * at bootstrap — `GESSO_BASELINE_GENERATE` with no baseline file to write, a
 * file that cannot be loaded, an orphaned `baseline_stale.*` key — and when
 * the enum binding baseline gate fails (issue #661), which runs at bootstrap
 * too. A generation run that silently produced nothing would look like "zero
 * violations", so these must abort bootstrap; bootstrap() catches this and
 * translates it to `exit(1)` like the other configuration exceptions.
 *
 * @internal PHPUnit extension configuration boundary. Do not catch from user code.
 */
final class InvalidBaselineConfigurationException extends RuntimeException {}
