# Laravel rule parity

> **Experimental.** `gesso:rules` may change or be removed in a 3.x minor release;
> see [Experimental surfaces](versioning.md#experimental-surfaces).

`gesso:rules` compares the validation rules of your FormRequests with the
request schemas in one or more OpenAPI specs, without sending a request. It
finds two kinds of drift that tests rarely reach:

- **The server is stricter than the spec.** The spec allows a value a rule
  rejects, so a client generated from the spec gets a `422` for a call that
  matches its types.
- **The spec is stricter than the server.** An `enum` or `maxLength` exists
  only in the spec, and the application accepts anything.

It matches routes to operations the way [`gesso:routes`](laravel-route-parity.md)
does, and reads the same `spec.*` settings from [`gesso.php`](configuration.md).

## Usage

```bash
php artisan gesso:rules
php artisan gesso:rules --spec=front --prefix=api/v2 --format=json
```

| Option | Effect |
|---|---|
| `--spec` | Spec to compare; repeatable. Default: `spec.names`, else `spec.default` |
| `--prefix`, `--middleware`, `--domain`, `--exclude-route` | Select routes, as in [`gesso:routes`](laravel-route-parity.md#usage). `laravel.route_parity.excluded_route_names` applies too |
| `--format` | `text` (default) or `json` |

| Exit code | Meaning |
|---|---|
| `0` | No mismatch outside the [baseline](#baseline). Fields that were not analysed do not change the exit code |
| `1` | A new mismatch, a stale baseline entry under `baseline_stale.rules` `fail`, or the specs, configuration or baseline could not be loaded |
| `2` | Invalid `--format`, or `GESSO_BASELINE_GENERATE` with `--spec` or a route filter |

> [!IMPORTANT]
> The command **calls `rules()`** once per FormRequest class, on a request with
> no input. A `rules()` that queries the database runs that query. The
> FormRequest is not resolved from the container, so `authorize()` and the
> validation itself do not run, and rule callbacks are not evaluated.

## Where a field is looked up

On `GET` and `HEAD`, rules are compared with the query parameters. On other
methods a field is looked up in the request body first and then in the query,
because Laravel validates both together. The body schema is the JSON one, or
the form one when the operation documents no JSON body.

`a.b` reads the property `b` of `a`, and `a.*` reads `items` (or
`additionalProperties`). The query parameter `filter[status]` is the field
`filter.status`, and `ids[]` is `ids`. `allOf` is read as one schema.

## What is compared

| `keyword` | Rules | Schema |
|---|---|---|
| `field` | the field has rules | the spec declares the field |
| `presence` | `required`, `present`; optional without them or with `sometimes` | `required` |
| `nullable` | `nullable`; without it, `required`, `string`, `array`, `list`, `integer`, `numeric`, `boolean`, `decimal`, `in` and enum rules reject `null` | `nullable` (3.0), `type: [..., "null"]`, a null union branch, `null` in `enum`. Body only |
| `type` | `string`, `array`, `list`, `integer:strict`, `numeric:strict`, `boolean:strict` | `type`. Body only |
| `enum` | `in`, `Rule::in()`, `Rule::enum()` with `only()` / `except()` | `enum`, `const`; compared as strings |
| `min`, `max` | `min`, `max`, `size`, `between`; `required` counts as a minimum length or count of 1 | see below |

A size rule measures what Laravel measures:

| Other rules on the field | Compared with |
|---|---|
| `integer`, `numeric`, `decimal` | `minimum`, `maximum` |
| `array`, `list` | `minItems`, `maxItems` (`minProperties`, `maxProperties` for an object schema) |
| `string` | `minLength`, `maxLength` |
| none of these | the keywords of the schema's `type`, when it is `string` or `array` |

Each mismatch has a `direction`: `rule_stricter`, `spec_stricter`, or
`different` when both sides limit the value differently. A type, value set or
bound that only the spec has is reported only when every rule on the field was
understood, because an unread rule may enforce it.

## What is not analysed

Everything the command could not compare is listed with a reason. For one field:

| Reason | Meaning |
|---|---|
| `coercing_type` | `integer`, `numeric`, `boolean` and `decimal` also accept strings such as `"1"`, so the type is not compared without `:strict`. The other keywords of the field are |
| `conditional` | `required_if`, `exclude_unless`, `Rule::when()`, … |
| `database` | `exists`, `unique` |
| `custom` | A closure, your own rule object, or a rule added with `Validator::extend()` |
| `not_compared` | A rule with no counterpart in the table above (`email`, `regex`, files, `array:<keys>`, …), or a field in a free-form object |
| `in_on_array` | `in` on an `array` field checks its elements |
| `size_without_type`, `size_without_numeric_rule` | A size rule whose unit is unclear. Without a numeric rule, Laravel measures the length of a number |
| `schema_disjunction` | The schema is a `oneOf` or `anyOf` other than a nullable union |
| `no_comparable_request_schema` | The operation documents a body with no JSON or form schema, an `in: querystring` parameter, or a malformed parameter |

For a whole operation:

| Reason | Meaning |
|---|---|
| `no_form_request` | The action takes no FormRequest, for example because it validates inline |
| `multiple_form_requests` | The action takes more than one |
| `no_rules` | The FormRequest has no `rules()`, or it returned an empty array |
| `has_validation_hook` | It overrides `prepareForValidation()`, `validationData()`, `withValidator()`, `after()` or another method that changes what is validated |
| `rules_depend_on_request`, `rules_read_route`, `rules_read_user` | `rules()`, or a method of the class it calls, reads the request, the route or the user |
| `rules_threw`, `form_request_not_instantiable`, `action_not_reflectable` | The rules could not be read; `detail` has the error |
| `malformed_parameter` | A parameter of the operation is invalid, so the query is not compared; `detail` has the error, as in [`gesso doctor`](doctor.md) |
| `ambiguous_route` | The route matches several operations of one spec |

## Baseline

To adopt the check on an application that already has mismatches, commit the
known ones and fail only on new ones:

```php
return [
    'baseline' => ['rules' => 'gesso-rule-baseline.json'],
];
```

```bash
GESSO_BASELINE_GENERATE=1 php artisan gesso:rules
```

An entry names the `spec`, `method`, `openapi_path`, `location`, `field` and
`keyword`, not the two values: a rule changed from `max:255` to `max:300`
against `maxLength: 100` stays accepted.

- Accepted mismatches are counted in the text output and listed in the JSON
  with `baselined: true`.
- An entry that is no longer reported is stale. `baseline_stale.rules` decides:
  `note` (default) lists it, `fail` also exits `1`, `off` says nothing. Stale
  entries are looked for only without `--spec` and the route filters.
- Generation needs the whole comparison, so it refuses `--spec` and the route
  filters. A PHPUnit run with `GESSO_BASELINE_GENERATE` does not write this file.
- Under a [coding agent](baseline.md#regenerating-under-a-coding-agent), a
  regeneration also prints what the new file accepts.

## Limits

- A property the spec declares and no rule mentions is not reported.
- `a.b => required` also makes `a` required in Laravel. Only `a.b` is compared.
- Dependencies of `rules()` are found by reading its source. A read inside
  another class it calls is not seen.

## JSON output

`--format=json` writes `schema_version` `1`: the selected `specs`, a `summary`,
and the arrays `mismatches`, `unanalysed` and `stale_baseline`. `summary.new`
counts the mismatches that fail the command.

Each new mismatch has its failure code, [`GSO621`](failure-codes.md#gso621), in
`code` and the page of that code in `docs_url`; both are `null` on a baselined
one. Each stale entry has [`GSO420`](failure-codes.md#gso420). The text output
shows the code in the heading of each table.

The JSON Schema is
[`schemas/laravel-rules.v1.schema.json`](schemas/laravel-rules.v1.schema.json);
see [JSON Schemas](cli.md#json-schemas).
