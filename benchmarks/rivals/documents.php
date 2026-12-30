<?php

declare(strict_types=1);

// GitHub's own description of its REST API: https://github.com/github/rest-api-description
const GITHUB_COMMIT = 'f95a79452bdf3101fda195f9f088f469158c705a';
const GITHUB_SHA256 = '4dce9e1717057156657c7206ad42bff60f6ca1e6982a4525d75ad5fcc2f1ceb3';

/**
 * Writes the documents to `cache/<name>.json` and the messages to
 * `cache/<name>.exchange.json` (a request with its response) and
 * `cache/<name>.list.json` (a response with 100 items).
 *
 * @return array<string, array{operations: int, bytes: int}> by document name
 */
function writeDocuments(string $cache): array
{
    is_dir($cache) || mkdir($cache);
    file_put_contents("{$cache}/small.json", json(shop(1)));
    file_put_contents("{$cache}/medium.json", json(shop(20)));
    if (@hash_file('sha256', "{$cache}/large.json") !== GITHUB_SHA256) {
        $url = 'https://raw.githubusercontent.com/github/rest-api-description/' . GITHUB_COMMIT . '/descriptions/api.github.com/api.github.com.json';
        fwrite(STDERR, "Downloading {$url}\n");
        copy($url, "{$cache}/large.json");
        if (hash_file('sha256', "{$cache}/large.json") !== GITHUB_SHA256) {
            throw new RuntimeException("{$cache}/large.json is not the pinned document.");
        }
    }

    $documents = [];
    foreach (['small', 'medium', 'large'] as $name) {
        $bytes = file_get_contents("{$cache}/{$name}.json");
        $document = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
        $methods = array_merge(...array_map(array_keys(...), array_values($document['paths'])));
        $documents[$name] = [
            'operations' => count(array_intersect($methods, ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'])),
            'bytes' => strlen($bytes),
        ];
        // Of the generated resources the middle one, so that searching the paths in order is neither at its best nor at its worst.
        $messages = $name === 'large' ? githubMessages($document) : shopMessages($name === 'small' ? 1 : 10);
        foreach ($messages as $message => $content) {
            file_put_contents("{$cache}/{$name}.{$message}.json", json($content));
        }
    }

    return $documents;
}

function json(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

/** @return array<string, mixed> an OpenAPI document with five operations per resource */
function shop(int $resources): array
{
    $ref = static fn(string $schema): array => ['$ref' => "#/components/schemas/{$schema}"];
    $content = static fn(array $schema): array => ['content' => ['application/json' => ['schema' => $schema]]];
    $input = [
        'status' => ['type' => 'string', 'enum' => ['open', 'paid', 'shipped', 'cancelled']],
        'gift' => ['type' => 'boolean'],
        'note' => ['type' => 'string', 'nullable' => true],
        'customer' => $ref('Customer'),
        'lines' => ['type' => 'array', 'minItems' => 1, 'items' => $ref('Line')],
    ];
    $output = [
        'id' => ['type' => 'integer', 'minimum' => 1],
        'total' => ['type' => 'number', 'minimum' => 0],
        'created_at' => ['type' => 'string', 'format' => 'date-time'],
    ];
    $schemas = [
        'Customer' => ['type' => 'object', 'required' => ['id', 'name', 'email'], 'properties' => [
            'id' => ['type' => 'integer', 'minimum' => 1],
            'name' => ['type' => 'string', 'minLength' => 1],
            'email' => ['type' => 'string', 'format' => 'email'],
        ]],
        'Line' => ['type' => 'object', 'required' => ['sku', 'quantity', 'price'], 'properties' => [
            'sku' => ['type' => 'string'],
            'quantity' => ['type' => 'integer', 'minimum' => 1],
            'price' => ['type' => 'number', 'minimum' => 0],
        ]],
    ];
    $paths = [];
    for ($n = 1; $n <= $resources; $n++) {
        $schemas["OrderInput{$n}"] = ['type' => 'object', 'required' => array_keys($input), 'properties' => $input];
        $schemas["Order{$n}"] = ['type' => 'object', 'required' => array_keys($output + $input), 'properties' => $output + $input];
        $body = ['required' => true] + $content($ref("OrderInput{$n}"));
        $order = ['description' => 'One order'] + $content($ref("Order{$n}"));
        $orders = ['description' => 'Many orders'] + $content(['type' => 'array', 'items' => $ref("Order{$n}")]);
        $paths["/orders{$n}"] = [
            'get' => ['responses' => ['200' => $orders]],
            'post' => ['requestBody' => $body, 'responses' => ['201' => $order]],
        ];
        $paths["/orders{$n}/{orderId}"] = [
            'parameters' => [['name' => 'orderId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
            'get' => ['responses' => ['200' => $order]],
            'put' => [
                'parameters' => [['name' => 'notify', 'in' => 'query', 'schema' => ['type' => 'boolean']]],
                'requestBody' => $body,
                'responses' => ['200' => $order],
            ],
            'delete' => ['responses' => ['204' => ['description' => 'Deleted']]],
        ];
    }

    return [
        'openapi' => '3.0.3',
        'info' => ['title' => 'Shop', 'version' => '1.0.0'],
        'servers' => [['url' => 'https://api.example.com']],
        'paths' => $paths,
        'components' => ['schemas' => $schemas],
    ];
}

/** @return array<string, array<string, mixed>> messages for resource $n of shop() */
function shopMessages(int $n): array
{
    $input = [
        'status' => 'paid',
        'gift' => false,
        'note' => null,
        'customer' => ['id' => 12, 'name' => 'Ada Lovelace', 'email' => 'ada@example.com'],
        'lines' => [
            ['sku' => 'MUG-1', 'quantity' => 2, 'price' => 12.5],
            ['sku' => 'TEE-2', 'quantity' => 1, 'price' => 24.9],
            ['sku' => 'PEN-3', 'quantity' => 4, 'price' => 3],
        ],
    ];
    $order = static fn(int $id): array => ['id' => $id, 'total' => 61.9, 'created_at' => '2026-12-01T09:30:00Z'] + $input;
    $orders = array_map($order, range(1, 100));
    $broken = ['lines' => [2 => ['quantity' => 'four']]];

    return [
        'exchange' => [
            'method' => 'PUT',
            'template' => "/orders{$n}/{orderId}",
            'path' => "/orders{$n}/7",
            'query' => ['notify' => 'true'],
            'body' => json($input),
            'status' => 200,
            'response' => json($order(7)),
            'brokenRequests' => [
                ['path' => "/orders{$n}/seven"],
                ['query' => ['notify' => 'maybe']],
                ['body' => json(array_replace_recursive($input, $broken))],
            ],
            'brokenResponse' => json(array_replace_recursive($order(7), $broken)),
        ],
        'list' => [
            'method' => 'GET',
            'template' => "/orders{$n}",
            'path' => "/orders{$n}",
            'status' => 200,
            'response' => json($orders),
            'brokenResponse' => json(array_replace_recursive($orders, [99 => $broken])),
        ],
    ];
}

/**
 * The bodies are the examples of the document itself.
 *
 * @param array<string, mixed> $document
 *
 * @return array<string, array<string, mixed>>
 */
function githubMessages(array $document): array
{
    $tokens = '/app/installations/{installation_id}/access_tokens';
    $input = $document['paths'][$tokens]['post']['requestBody']['content']['application/json']['examples']['default']['value'];
    $token = $document['components']['examples']['installation-token']['value'];
    $issue = $document['components']['examples']['issue-items']['value'][0];
    $issues = array_map(static fn(int $id): array => ['id' => $id] + $issue, range(1, 100));

    return [
        'exchange' => [
            'method' => 'POST',
            'template' => $tokens,
            'path' => '/app/installations/1/access_tokens',
            'query' => ['client_id' => 'Iv1.8a61f9b3a7aba766'],
            'body' => json($input),
            'status' => 201,
            'response' => json($token),
            // Nothing breaks the query parameter: its schema takes any string.
            'brokenRequests' => [
                ['path' => '/app/installations/one/access_tokens'],
                ['body' => json(array_replace_recursive($input, ['permissions' => ['issues' => 'everything']]))],
            ],
            'brokenResponse' => json(array_replace_recursive($token, ['repositories' => [0 => ['owner' => ['id' => 'one']]]])),
        ],
        'list' => [
            'method' => 'GET',
            'template' => '/repos/{owner}/{repo}/issues',
            'path' => '/repos/octocat/Hello-World/issues',
            'status' => 200,
            'response' => json($issues),
            'brokenResponse' => json(array_replace_recursive($issues, [99 => ['user' => ['id' => 'one']]])),
        ],
    ];
}
