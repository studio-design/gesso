<?php

declare(strict_types=1);

namespace Studio\Gesso\Spec;

use RuntimeException;

/**
 * Tells {@see OpenApiSchemaConverter::convert()} to start over with shared
 * definitions. It never leaves that method.
 *
 * @internal Not part of the package's public API. Do not use from user code.
 */
final class RecursiveSchemaReached extends RuntimeException {}
