<?php

declare(strict_types=1);

// Gesso configuration, published by `php artisan vendor:publish --tag=gesso`
// to the application root as gesso.php. The PHPUnit extension, the Laravel
// service provider, the Artisan commands and the CLI all read this one file.
// Every key is optional: an omitted key keeps its documented default. Paths
// resolve against this file's directory. Full key list: docs/configuration.md.
return [
    'spec' => [
        // Directory containing the named spec files (api.json, api.yaml, …).
        'base_path' => 'openapi',
        // Spec used when no #[OpenApiSpec] attribute or openApiSpec() override picks one.
        // Set this or 'names'; an omitted one is derived from the other. Delete the
        // whole section to use the openapi.yaml, .yml or .json in this directory.
        // 'default' => 'api',
        // Specs PHPUnit loads and reports coverage for; also what gesso:routes compares.
        // With several names, set 'default' too.
        // 'names' => ['api', 'admin'],
        // Request-path prefixes stripped before matching OpenAPI paths.
        // 'strip_prefixes' => ['/api'],
        // Decoded YAML specs are kept in the system's temporary directory, so
        // the next process loads them faster. Move them, or turn it off.
        // 'cache_dir' => 'storage/framework/cache',
        // 'cache' => false,
    ],

    // 'validation' => [
    //     'max_errors' => 20,
    //     'enforce_discriminator' => true,
    //     'skip_response_codes' => [], // e.g. ['5\d\d'] to skip server errors
    //     'skip_request_validation_response_codes' => ['422', '400'],
    //     'redact_names' => ['authorization', 'cookie', 'api_key', 'token', 'secret', 'password'],
    //     // Kibibytes of parsed schemas each worker keeps between validations.
    //     'schema_cache_kb' => 512,
    // ],

    // 'fuzz' => [
    //     // Megabytes of parsed schemas the explorers keep between checks.
    //     'cache_memory_mb' => 16,
    // ],

    // 'laravel' => [
    //     // ValidatesOpenApiSchema validates every response and every request.
    //     'auto_assert' => true,
    //     'auto_validate_request' => true,
    //     // Stands in for credentials an actingAs() test does not send:
    //     // true (Bearer and API keys), 'bearer' (Bearer only), or false.
    //     'auto_inject_dummy_credentials' => true,
    //     // 'off', 'warn' (STDERR), or 'fail': a #[SkipOpenApi] without a reason.
    //     'require_skip_reason' => 'warn',
    //     // 'off', 'warn' (STDERR), or 'fail': a spec-valid request that a Laravel
    //     // rule with a schema equivalent (max, in, required, ...) rejected.
    //     // Needs auto_validate_request.
    //     'rule_rejections' => 'off',
    //     'route_parity' => [
    //         'external_operation_ids' => [],
    //         'external_openapi_paths' => [],
    //         'excluded_route_names' => [],
    //     ],
    // ],
];
