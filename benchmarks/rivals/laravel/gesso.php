<?php

declare(strict_types=1);

return [
    'spec' => ['base_path' => '../cache', 'default' => getenv('RIVALS_DOCUMENT')],
    // Spectator validates both sides of an exchange too.
    'laravel' => ['auto_assert' => true, 'auto_validate_request' => true],
    // Left out, a coding agent that runs the benchmark would get a shorter report.
    'coverage' => ['console_report' => 'default'],
];
