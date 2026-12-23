# Symfony route parity

`gesso:routes` compares Symfony's registered routes with the operations in
one or more OpenAPI specs. It catches drift before runtime coverage can: a
documented operation may have no application route, or an application route
may never have been documented. It is the Symfony counterpart of
[Laravel route parity](laravel-route-parity.md), with the same matching rules,
exit codes and JSON document.

Route parity complements contract coverage. Parity checks that a route and an
operation exist; runtime coverage still proves that tests exercised the
operation and validated its responses.

## Setup

The command needs FrameworkBundle's router. Register the bundle for the
environments that run it:

```php
// config/bundles.php
return [
    // ...
    Studio\Gesso\Symfony\GessoBundle::class => ['dev' => true, 'test' => true],
];
```

## Configuration

The command reads `gesso.php` in the project directory (`%kernel.project_dir%`),
the same file the PHPUnit extension reads:

```php
return [
    'spec' => [
        'base_path' => 'openapi/bundled',
        'default' => 'front',
        'names' => ['front', 'admin'],
        'strip_prefixes' => ['/api'],
    ],
    'symfony' => [
        'route_parity' => [
            'external_operation_ids' => ['forms.*'],
            'external_openapi_paths' => ['/v2/proxy/*'],
            'excluded_route_names' => ['internal.*'],
        ],
    ],
];
```

`spec.base_path` is the directory searched for `front.json`, `front.yaml`, or
`front.yml`, relative to `gesso.php`; unset, it is `openapi/` in the project
directory. Because PHPUnit reads the same `spec.strip_prefixes`, static parity
and runtime validation agree. Pass `--config=<path>` to read another file; a
missing `--config` file fails, while a project without `gesso.php` runs on the
defaults.

## Usage

Use the configured `spec.names`, or `spec.default` when the list is empty:

```bash
bin/console gesso:routes
```

`--spec` replaces the configured `spec.names` list rather than adding to it.

Select multiple specs and narrow the route collection:

```bash
bin/console gesso:routes \
  --spec=front \
  --spec=admin \
  --prefix=api/v2 \
  --host=api.example.com \
  --exclude-route='internal.*' \
  --exclude-operation='forms.*' \
  --exclude-openapi-path='/v2/proxy/*'
```

Filters are combined with AND semantics:

- `--prefix` matches a complete path prefix segment.
- Repeat `--host` to allow any listed exact route host. JSON reports the host
  as `domain`, the key the Laravel document uses.
- Repeat `--exclude-route` to exclude route names; `*` wildcards are
  supported. Values are merged with `symfony.route_parity.excluded_route_names`
  from `gesso.php`.

Documented-side exclusions classify operations implemented by another service
in a gateway topology. Repeat `--exclude-operation` to match `operationId`, or
`--exclude-openapi-path` to match the OpenAPI path template. Both support `*`
wildcards and are merged with `symfony.route_parity.external_operation_ids` and
`symfony.route_parity.external_openapi_paths` from `gesso.php`. An exclusion is
applied only when the operation has no matching route: implemented operations
remain in `matched`. External operations are reported separately instead of
being silently removed.

## How routes are compared

- Route variable names do not need to equal OpenAPI parameter names:
  `/pets/{id}` matches `/pets/{petId}`.
- A trailing variable with a default is optional in Symfony, together with
  its separator, so the route is compared in every form it serves:
  `/blog/{page}.{_format}` with defaults for both is compared as `/blog`,
  `/blog/{page}` and `/blog/{page}.{_format}`. A `{!variable}` is never
  optional.
- Symfony answers `HEAD` with a `GET` route. That `HEAD` is ignored when the
  spec omits `head`, but it implements and matches an explicitly documented
  `head` operation on the same path.
- A route without `methods` accepts any method. It implements every
  documented operation on its path; when there is none it is reported once as
  undocumented with the method `ANY`.
- A localized route is one route per locale, so `about.en` and `about.fr` are
  reported separately.
- Requirements, conditions and schemes are not compared.
- A custom HTTP method is supported when the selected OpenAPI 3.2 spec
  declares the same, case-sensitive key under `additionalOperations`;
  otherwise it is reported as unsupported.

## CI exit codes

By default, discovered differences are reported but the command exits `0`.
Enable each gate independently:

```bash
bin/console gesso:routes --fail-on-undocumented
bin/console gesso:routes --fail-on-unimplemented
bin/console gesso:routes --fail-on-ambiguous
```

- `--fail-on-undocumented` exits `1` for registered-but-undocumented routes or
  unsupported route methods.
- `--fail-on-unimplemented` exits `1` for documented-but-not-registered
  operations, excluding those classified under `external_operations`.
- `--fail-on-ambiguous` exits `1` for a route that matches several operations
  of one spec.
- Invalid command options exit `2`; load/configuration failures exit `1`.

## JSON output

```bash
bin/console gesso:routes --format=json > route-parity.json
```

The document is the one the Laravel command writes: `schema_version` `2`, the
selected `specs`, a `summary`, and the `matched`,
`documented_but_not_registered`, `external_operations`,
`registered_but_undocumented`, `ambiguous` and `unsupported` arrays. Symfony
has no fallback routes, so `ambiguous` holds only
`multiple_openapi_operations` rows. Paths and route names are emitted, but
absolute filesystem paths and spec contents are not.

Each row of `documented_but_not_registered`
([`GSO612`](failure-codes.md#gso612)), `registered_but_undocumented` and
`unsupported` ([`GSO611`](failure-codes.md#gso611)), and `ambiguous`
([`GSO613`](failure-codes.md#gso613)) has its failure code in `code` and the
page of that code in `docs_url`, whether or not a `--fail-on-*` flag is set. The
text output shows the code in the heading of each table.

The JSON Schema is
[`schemas/symfony-routes.v2.schema.json`](schemas/symfony-routes.v2.schema.json);
see [JSON Schemas](cli.md#json-schemas).
