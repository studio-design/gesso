<?php

declare(strict_types=1);

// Gives Gesso and league/openapi-psr7-validator the same documents and bodies,
// and compares each verdict with the one the JSON Schema Test Suite expects.
// Rewrites docs/benchmarks/correctness-league.json and the tables in the
// section of docs/conformance.md that explains the rules.
//
//   composer install
//   composer install --working-dir=benchmarks/correctness
//   php benchmarks/correctness/run.php

use Composer\InstalledVersions;
use GuzzleHttp\Psr7\Response;
use League\OpenAPIValidation\PSR7\Exception\Validation\InvalidBody;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use League\OpenAPIValidation\Schema\Exception\SchemaMismatch;
use Studio\Gesso\OpenApiValidationOutcome;
use Studio\Gesso\Psr7\OpenApiPsr7Validator;
use Studio\Gesso\Spec\OpenApiSpecLoader;

require __DIR__ . '/vendor/autoload.php';

// Both libraries raise a warning for a pattern that PCRE cannot compile. It changes no verdict.
error_reporting(E_ALL & ~E_WARNING);

// Without the first flag `1.0` would become `1`.
const JSON = JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

// A `$ref` in these is data, not a reference.
const DATA = ['const', 'default', 'enum', 'examples'];

// These map names to schemas, so a property called `$ref` is not a reference.
const SCHEMAS_BY_NAME = ['$defs', 'definitions', 'dependencies', 'dependentSchemas', 'patternProperties', 'properties'];

// https://spec.openapis.org/oas/v3.0.4.html#schema-object
const OPENAPI_30_FIELDS = [
    'title', 'multipleOf', 'maximum', 'exclusiveMaximum', 'minimum', 'exclusiveMinimum', 'maxLength', 'minLength',
    'pattern', 'maxItems', 'minItems', 'uniqueItems', 'maxProperties', 'minProperties', 'required', 'enum', 'type',
    'allOf', 'oneOf', 'anyOf', 'not', 'items', 'properties', 'additionalProperties', 'description', 'format',
    'default', 'nullable', 'discriminator', 'readOnly', 'writeOnly', 'xml', 'externalDocs', 'example', 'deprecated',
    '$ref',
];

/** Calls $visit on every schema object in $schema. */
function visitSchemas(mixed $schema, Closure $visit): void
{
    if (is_array($schema)) {
        foreach ($schema as $item) {
            visitSchemas($item, $visit);
        }
    } elseif ($schema instanceof stdClass) {
        $visit($schema);
        foreach (get_object_vars($schema) as $keyword => $value) {
            if (!in_array($keyword, DATA, true)) {
                visitSchemas(in_array($keyword, SCHEMAS_BY_NAME, true) ? (array) $value : $value, $visit);
            }
        }
    }
}

/** Why neither library gets this schema, or null. It never depends on a verdict. */
function exclusionReason(string $openapi, mixed $schema): ?string
{
    $not30 = null;
    $keywords = [];
    $references = [];
    visitSchemas($schema, static function (stdClass $node) use (&$not30, &$keywords, &$references): void {
        $fields = get_object_vars($node);
        $keywords += $fields;
        if (is_string($fields['$ref'] ?? null)) {
            $references[] = $fields['$ref'];
        }
        $unknown = array_key_first(array_diff_key($fields, array_flip(OPENAPI_30_FIELDS)));
        $type = $fields['type'] ?? null;
        $not30 ??= match (true) {
            $unknown !== null => "`{$unknown}`",
            is_array($type) => '`type` as a list',
            $type === 'null' => '`type: null`',
            is_array($fields['items'] ?? null) => '`items` as a list',
            $type === 'array' && !array_key_exists('items', $fields) => '`type: array` without `items`',
            $type !== 'array' && is_array($fields['default'] ?? null) => '`default` of another type',
            default => null,
        };
    });

    return match (true) {
        $not30 !== null && str_starts_with($openapi, '3.0') => "not in OpenAPI 3.0: {$not30}",
        isset($keywords['$id']) && $references !== [] => '`$id` together with a `$ref`',
        array_intersect_key($keywords, ['$anchor' => 1, '$dynamicAnchor' => 1, '$dynamicRef' => 1]) !== [] => '`$anchor` or `$dynamicRef`',
        preg_grep('~^#(/|$)~', $references, PREG_GREP_INVERT) !== [] => 'remote `$ref`',
        default => null,
    };
}

/** Reads a file of the suite. A long number becomes a marked string, because PHP would round it before a library sees it. */
function decode(string $json): mixed
{
    return json_decode((string) preg_replace('~"(?:[^"\\\\]|\\\\.)*"(*SKIP)(*FAIL)|(?<![\d.eE])-?\d{16,}(?:\.\d+)?(?![\d.eE])~', '"\u0001$0"', $json), flags: JSON_THROW_ON_ERROR);
}

/**
 * The JSON of a schema or a body, with every `#` reference moved to where the document below puts the schema.
 * Bodies too: one group lists a `$ref` object in `enum` and sends the same object.
 */
function encode(mixed $value): string
{
    $json = str_replace('"$ref":"#', '"$ref":"#/components/schemas/Case', json_encode($value, JSON));

    return (string) preg_replace('~"\\\\u0001(-?[\d.]+)"~', '$1', $json);
}

function document(string $openapi, mixed $schema): string
{
    return sprintf(<<<'JSON'
        {
          "openapi": "%s",
          "info": {"title": "Case", "version": "1"},
          "paths": {"/probe": {"get": {"responses": {"200": {
            "description": "Case",
            "content": {"application/json": {"schema": {"$ref": "#/components/schemas/Case"}}}
          }}}}},
          "components": {"schemas": {"Case": %s}}
        }
        JSON, $openapi, encode($schema));
}

function gesso(string $directory, string $body): string
{
    try {
        OpenApiSpecLoader::configure($directory);
        $result = (new OpenApiPsr7Validator('case'))
            ->validateResponseForOperation('GET', '/probe', new Response(200, ['Content-Type' => 'application/json'], $body));
    } catch (Throwable $e) {
        return 'error: ' . $e::class;
    }
    if ($result->outcome() === OpenApiValidationOutcome::Success) {
        return 'valid';
    }
    // Only an issue about the body names a keyword. A schema that Gesso cannot use is a failure without one.
    foreach ($result->issues() as $issue) {
        if ($issue->keyword !== null) {
            return 'invalid';
        }
    }

    return 'error';
}

function league(string $directory, string $body): string
{
    try {
        (new ValidatorBuilder())->fromJsonFile("{$directory}/case.json")->getResponseValidator()
            ->validate(new OperationAddress('/probe', 'get'), new Response(200, ['Content-Type' => 'application/json'], $body));

        return 'valid';
    } catch (Throwable $e) {
        return $e instanceof InvalidBody && $e->getPrevious() instanceof SchemaMismatch ? 'invalid' : 'error: ' . $e::class;
    }
}

/** A mistake in this file must not count against a library, so both have to get these bodies right first. */
function selfCheck(string $openapi, string $directory): void
{
    file_put_contents("{$directory}/case.json", document($openapi, ['type' => 'object', 'required' => ['id'], 'properties' => [
        'id' => ['type' => 'integer'],
        'parent' => ['$ref' => '#/properties/id'],
        'child' => ['$ref' => '#'],
    ]]));
    $bodies = [
        '{"id": 1, "parent": 2, "child": {"id": 3}}' => 'valid',
        '{"id": "1"}' => 'invalid',
        '{"id": 1, "parent": "2"}' => 'invalid',
        '{"id": 1, "child": {"id": "3"}}' => 'invalid',
    ];
    foreach ($bodies as $body => $expected) {
        foreach (['gesso', 'league'] as $library) {
            if (($outcome = $library($directory, $body)) !== $expected) {
                throw new RuntimeException("Self-check: {$library} answered '{$outcome}' for {$body} under OpenAPI {$openapi}, not '{$expected}'.");
            }
        }
    }
}

/**
 * @param list<string> $header
 * @param non-empty-list<list<int|string>> $rows
 */
function table(array $header, array $rows): string
{
    $rows = array_map(
        static fn(array $row): array => array_map(static fn(int|string $cell): string => is_int($cell) ? number_format($cell) : $cell, $row),
        $rows,
    );
    // Columns of counts go to the right.
    $align = array_map(static fn(string $cell): string => preg_match('~^[\d,]+( / |$)~', $cell) === 1 ? '---:' : '---', $rows[0]);

    return implode('', array_map(static fn(array $cells): string => '| ' . implode(' | ', $cells) . " |\n", [$header, $align, ...$rows]));
}

$root = dirname(__DIR__, 2);
$directory = sys_get_temp_dir() . '/gesso-correctness-' . getmypid();
mkdir($directory);
register_shutdown_function(static function () use ($directory): void {
    unlink("{$directory}/case.json");
    rmdir($directory);
});

// Composer knows only the branch of a path repository. The checkout is what runs, and it can be ahead of the release.
$gesso = json_decode((string) file_get_contents("{$root}/.release-please-manifest.json"), true, flags: JSON_THROW_ON_ERROR)['.'];
exec('git -C ' . escapeshellarg($root) . " diff --quiet v{$gesso} -- src", result_code: $changed);

$report = [
    'date' => gmdate('Y-m-d'),
    'versions' => [
        'studio-design/gesso' => $gesso . ($changed === 0 ? '' : ' with unreleased changes'),
        'opis/json-schema' => InstalledVersions::getPrettyVersion('opis/json-schema'),
        'league/openapi-psr7-validator' => InstalledVersions::getPrettyVersion('league/openapi-psr7-validator'),
        'devizzent/cebe-php-openapi' => InstalledVersions::getPrettyVersion('devizzent/cebe-php-openapi'),
        'respect/validation' => InstalledVersions::getPrettyVersion('respect/validation'),
        'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
    ],
    'suite_commit' => (require "{$root}/vendor/composer/installed.php")['versions']['json-schema-org/json-schema-test-suite']['reference'],
    'openapi' => [],
];

foreach (['3.0.3' => 'draft4', '3.1.0' => 'draft2020-12'] as $openapi => $suite) {
    selfCheck($openapi, $directory);

    $none = ['correct' => 0, 'wrong' => 0, 'error' => 0];
    $part = ['suite' => $suite, 'totals' => ['cases' => 0, 'gesso' => $none, 'league' => $none], 'files' => [], 'excluded' => [], 'not_correct' => []];
    foreach (['', 'optional/', 'optional/format/'] as $folder) {
        $paths = glob("{$root}/vendor/json-schema-org/json-schema-test-suite/tests/{$suite}/{$folder}*.json")
            ?: throw new RuntimeException("The JSON Schema Test Suite has no {$suite}/{$folder}*.json. Run `composer install` in {$root}.");
        sort($paths);
        foreach ($paths as $path) {
            $file = $folder . basename($path, '.json');
            foreach (decode((string) file_get_contents($path)) as $group) {
                $reason = $folder === 'optional/format/' ? 'optional format' : exclusionReason($openapi, $group->schema);
                if ($reason !== null) {
                    $part['excluded'][] = ['file' => $file, 'group' => $group->description, 'cases' => count($group->tests), 'reason' => $reason];

                    continue;
                }
                file_put_contents("{$directory}/case.json", document($openapi, $group->schema));
                $part['files'][$file] ??= ['cases' => 0, 'gesso' => $none, 'league' => $none];
                foreach ($group->tests as $test) {
                    $expected = $test->valid ? 'valid' : 'invalid';
                    $body = encode($test->data);
                    $outcomes = ['gesso' => gesso($directory, $body), 'league' => league($directory, $body)];
                    $part['files'][$file]['cases']++;
                    $part['totals']['cases']++;
                    foreach ($outcomes as $library => $outcome) {
                        $kind = match (true) {
                            $outcome === $expected => 'correct',
                            str_starts_with($outcome, 'error') => 'error',
                            default => 'wrong',
                        };
                        $part['files'][$file][$library][$kind]++;
                        $part['totals'][$library][$kind]++;
                    }
                    if ($outcomes !== ['gesso' => $expected, 'league' => $expected]) {
                        $part['not_correct'][] = ['file' => $file, 'group' => $group->description, 'test' => $test->description, 'expected' => $expected, ...$outcomes];
                    }
                }
            }
        }
    }
    $report['openapi'][$openapi] = $part;
}

// One line per case and per file, so a changed verdict is a one-line diff.
$json = (string) preg_replace_callback(
    '/\{(?:[^{}"]|"(?:[^"\\\\]|\\\\.)*")*+\}/',
    static fn(array $object): string => (string) preg_replace('/\n\s*/', ' ', $object[0]),
    json_encode($report, JSON | JSON_PRETTY_PRINT),
);
file_put_contents("{$root}/docs/benchmarks/correctness-league.json", $json . "\n");

$versions = $report['versions'];
$blocks = [
    'versions' => "Measured on {$report['date']} with Gesso {$versions['studio-design/gesso']} and league/openapi-psr7-validator {$versions['league/openapi-psr7-validator']}, on PHP {$versions['php']}.\n",
];
$totals = [];
$onlyLeague = [];
$excluded = [];
foreach ($report['openapi'] as $openapi => $part) {
    $version = substr($openapi, 0, 3);
    $totals[] = [$version, $part['totals']['cases'], ...array_values($part['totals']['gesso']), ...array_values($part['totals']['league'])];
    $rows = [];
    foreach ($part['files'] as $file => $count) {
        $rows[] = ["`{$file}`", $count['cases'], implode(' / ', $count['gesso']), implode(' / ', $count['league'])];
    }
    $blocks[$version] = table(['Suite file', 'Cases', 'Gesso correct / wrong / error', 'league correct / wrong / error'], $rows);
    foreach ($part['not_correct'] as $case) {
        if ($case['league'] === $case['expected']) {
            $onlyLeague["{$version}|{$case['file']}"][] = $case['group'];
        }
    }
    foreach ($part['excluded'] as $group) {
        $excluded[$group['reason']] ??= ['3.0' => 0, '3.1' => 0];
        $excluded[$group['reason']][$version] += $group['cases'];
    }
}
$blocks['totals'] = table(['OpenAPI', 'Cases', 'Gesso correct', 'Gesso wrong', 'Gesso error', 'league correct', 'league wrong', 'league error'], $totals);
$rows = [];
foreach ($onlyLeague as $key => $groups) {
    [$version, $file] = explode('|', $key);
    $rows[] = [$version, "`{$file}`", implode('; ', array_unique($groups)), count($groups)];
}
$blocks['only-league'] = table(['OpenAPI', 'Suite file', 'Groups', 'Cases'], $rows);
ksort($excluded);
$rows = [];
foreach ($excluded as $reason => $cases) {
    $rows[] = [$reason, ...array_values($cases)];
}
$blocks['excluded'] = table(['Reason', 'OpenAPI 3.0', 'OpenAPI 3.1'], $rows);

$page = (string) preg_replace_callback(
    '~(<!-- correctness-league: (\S+) -->\n).*?(<!-- /correctness-league -->)~s',
    static fn(array $match): string => "{$match[1]}\n{$blocks[$match[2]]}\n{$match[3]}",
    (string) file_get_contents("{$root}/docs/conformance.md"),
    count: $replaced,
);
if ($replaced !== count($blocks)) {
    throw new RuntimeException("docs/conformance.md has {$replaced} blocks to fill, not " . count($blocks) . '.');
}
file_put_contents("{$root}/docs/conformance.md", $page);

echo $blocks['versions'], "\n", $blocks['totals'];
