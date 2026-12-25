<?php

declare(strict_types=1);

namespace Studio\Gesso\Coverage;

/**
 * Resolved coverage state for a single declared `(status, content-type)`
 * pair on an endpoint — exposed on `CoverageResult.endpoints[].responses[].state`.
 *
 * - {@see self::Validated}: at least one recording reconciled to this pair
 *   passed validation.
 * - {@see self::Violated}: the validator ran and no reconciled recording
 *   passed; at least one failed.
 * - {@see self::Skipped}: at least one recording reconciled to this pair
 *   but every reconciled recording was skipped (e.g. the status matched
 *   a `skip_response_codes` pattern, or the validator had no schema
 *   engine for the declared content-type).
 * - {@see self::Uncovered}: no recording reconciled to this pair.
 */
enum ResponseCoverageState: string
{
    case Validated = 'validated';
    case Violated = 'violated';
    case Skipped = 'skipped';
    case Uncovered = 'uncovered';
}
