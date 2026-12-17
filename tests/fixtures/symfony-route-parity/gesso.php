<?php

declare(strict_types=1);

return [
    'spec' => [
        'base_path' => '../specs',
        'default' => 'route-parity',
        'strip_prefixes' => ['/api'],
    ],
    'symfony' => [
        'route_parity' => [
            'excluded_route_names' => ['internal.*'],
        ],
    ],
];
