<?php

declare(strict_types=1);

namespace Studio\Gesso\Fuzz;

/**
 * How an explored case spells its query string, and so which reader its
 * valid / invalid label is checked against.
 *
 * - `OpenApi`: the OAS Style Examples spelling (`tags=a&tags=b` for an
 *   exploded `form` array), read back the way a PSR-7 client adapter reads it.
 * - `Php`: what PHP's query parser reads (`tags[0]=a&tags[1]=b`), for cases
 *   dispatched into a PHP application (`Request::create()`, Laravel `call()`).
 *   Every other row is spelled as in `OpenApi`.
 */
enum QuerySyntax: string
{
    case OpenApi = 'openapi';
    case Php = 'php';
}
