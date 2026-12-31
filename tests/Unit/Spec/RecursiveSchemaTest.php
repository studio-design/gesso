<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Spec;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_BINARY;

use GuzzleHttp\Psr7\HttpFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Cli\DoctorCommand;
use Studio\Gesso\Coverage\SchemaBranchObserver;
use Studio\Gesso\DecodedBody;
use Studio\Gesso\Exception\InvalidOpenApiSpecException;
use Studio\Gesso\Exception\InvalidOpenApiSpecReason;
use Studio\Gesso\OpenApiRequestValidator;
use Studio\Gesso\OpenApiResponseValidator;
use Studio\Gesso\OpenApiValidationResult;
use Studio\Gesso\OpenApiVersion;
use Studio\Gesso\Spec\OpenApiRefResolver;
use Studio\Gesso\Spec\OpenApiSpecLoader;
use Studio\Gesso\Tests\Helpers\FakeHttpClient;
use Studio\Gesso\Validation\Response\ResponseSchemaResolver;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function bin2hex;
use function file_put_contents;
use function glob;
use function hrtime;
use function is_array;
use function json_decode;
use function json_encode;
use function mkdir;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rmdir;
use function sprintf;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function sys_get_temp_dir;
use function unlink;

final class RecursiveSchemaTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/gesso-recursive-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        OpenApiSpecLoader::configure($this->dir);
    }

    protected function tearDown(): void
    {
        OpenApiSpecLoader::reset();
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /** @return iterable<string, array{string, string, string, string, null|string}> version, schemas, direction, body, failing "pointer keyword" or null */
    public static function provideVerdictsCases(): iterable
    {
        $node = '"Node":{"type":"object","required":["name"],"additionalProperties":false,"properties":{"name":{"type":"string"},"children":{"type":"array","items":{"$ref":"#/components/schemas/Node"}}}}';
        $ro = '"Node":{"type":"object","required":["id","name"],"properties":{"id":{"type":"integer","readOnly":true},"secret":{"type":"string","writeOnly":true},"name":{"type":"string"},"child":{"$ref":"#/components/schemas/Node"}}}';
        $roSelf = '"Node":{"type":"object","readOnly":true,"properties":{"parent":{"$ref":"#/components/schemas/Node"}}}';
        $pet = '"Node":{"oneOf":[{"$ref":"#/components/schemas/Cat"},{"$ref":"#/components/schemas/Dog"}],"discriminator":{"propertyName":"kind","mapping":{"cat":"#/components/schemas/Cat","dog":"#/components/schemas/Dog"}}},'
            . '"Cat":{"type":"object","required":["kind","lives"],"properties":{"kind":{"type":"string"},"lives":{"type":"integer"},"friend":{"$ref":"#/components/schemas/Node"}}},'
            . '"Dog":{"type":"object","required":["kind","bark"],"properties":{"kind":{"type":"string"},"bark":{"type":"boolean"},"friend":{"$ref":"#/components/schemas/Node"}}}';
        $base = '"Node":{"type":"object","required":["kind"],"properties":{"kind":{"type":"string"},"children":{"type":"array","items":{"$ref":"#/components/schemas/Node"}}},"discriminator":{"propertyName":"kind","mapping":{"cat":"#/components/schemas/Cat","dog":"#/components/schemas/Dog"}}},'
            . '"Cat":{"allOf":[{"$ref":"#/components/schemas/Node"},{"type":"object","required":["lives"],"properties":{"lives":{"type":"integer"}}}]},'
            . '"Dog":{"allOf":[{"$ref":"#/components/schemas/Node"},{"type":"object","required":["bark"],"properties":{"bark":{"type":"boolean"}}}]}';
        // the base refers to its subtypes, so base and subtypes are one cycle through allOf
        $baseCycle = '"Node":{"type":"object","required":["kind"],"properties":{"kind":{"type":"string"},"children":{"type":"array","items":{"oneOf":[{"$ref":"#/components/schemas/Cat"},{"$ref":"#/components/schemas/Dog"}]}}},"discriminator":{"propertyName":"kind","mapping":{"cat":"#/components/schemas/Cat","dog":"#/components/schemas/Dog"}}},'
            . '"Cat":{"allOf":[{"$ref":"#/components/schemas/Node"},{"type":"object","required":["lives"],"properties":{"lives":{"type":"integer"}}}]},'
            . '"Dog":{"allOf":[{"$ref":"#/components/schemas/Node"},{"type":"object","required":["bark"],"properties":{"bark":{"type":"boolean"}}}]}';
        // the discriminated union is written out at each place instead of being a component
        $union = '{"anyOf":[{"$ref":"#/components/schemas/Text"},{"$ref":"#/components/schemas/Group"}],"discriminator":{"propertyName":"kind","mapping":{"text":"#/components/schemas/Text","group":"#/components/schemas/Group"}}}';
        $inlineUnion = '"Node":' . $union . ',"Text":{"type":"object","required":["kind"],"properties":{"kind":{"type":"string"},"text":{"type":"string"}}},'
            . '"Group":{"type":"object","required":["kind","children"],"properties":{"kind":{"type":"string"},"children":{"type":"array","items":' . $union . '}}}';
        // a subtype the mapping finds somewhere else than among the components
        $elsewhere = str_replace(['schemas/Group', '"Group":{'], ['schemas/Box/properties/group', '"Box":{"properties":{"group":{'], $inlineUnion) . '}}';
        $mutual = '"Node":{"type":"object","required":["a"],"properties":{"a":{"type":"integer"},"b":{"$ref":"#/components/schemas/B"}}},"B":{"type":"object","required":["b"],"properties":{"b":{"type":"string"},"a":{"$ref":"#/components/schemas/Node"}}}';
        $allOf = '"Item":{"type":"object","required":["name"],"properties":{"name":{"type":"string"}}},"Node":{"allOf":[{"$ref":"#/components/schemas/Item"},{"type":"object","properties":{"entries":{"type":"array","items":{"$ref":"#/components/schemas/Node"}}}}]}';
        $json = '"Node":{"oneOf":[{"type":"string"},{"type":"boolean"},{"type":"array","items":{"$ref":"#/components/schemas/Node"}},{"type":"object","additionalProperties":{"$ref":"#/components/schemas/Node"}}]}';

        foreach (['3.0.3', '3.1.0'] as $v) {
            yield "{$v} tree valid" => [$v, $node, 'response', '{"name":"a","children":[{"name":"b","children":[{"name":"c","children":[]}]}]}', null];
            yield "{$v} tree type at depth 3" => [$v, $node, 'response', '{"name":"a","children":[{"name":"b","children":[{"name":7}]}]}', '/children/0/children/0/name type'];
            yield "{$v} tree required at depth 3" => [$v, $node, 'response', '{"name":"a","children":[{"name":"b","children":[{}]}]}', '/children/0/children/0 required'];
            yield "{$v} tree closed at depth 3" => [$v, $node, 'request', '{"name":"a","children":[{"name":"b","children":[{"name":"c","x":1}]}]}', '/children/0/children/0 additionalProperties'];

            yield "{$v} readOnly sent at depth 3" => [$v, $ro, 'request', '{"name":"a","child":{"name":"b","child":{"name":"c","id":1}}}', '/child/child properties'];
            yield "{$v} readOnly required not demanded in a request" => [$v, $ro, 'request', '{"name":"a","secret":"x","child":{"name":"b","secret":"x","child":{"name":"c"}}}', null];
            yield "{$v} readOnly required demanded in a response" => [$v, $ro, 'response', '{"id":1,"name":"a","child":{"id":1,"name":"b","child":{"name":"c"}}}', '/child/child required'];
            yield "{$v} writeOnly returned at depth 3" => [$v, $ro, 'response', '{"id":1,"name":"a","child":{"id":1,"name":"b","child":{"id":1,"name":"c","secret":"x"}}}', '/child/child properties'];
            yield "{$v} readOnly on the recursive schema itself" => [$v, $roSelf, 'request', '{"parent":{}}', ' properties'];
            yield "{$v} readOnly on the recursive schema itself, response" => [$v, $roSelf, 'response', '{"parent":{"parent":{}}}', null];

            foreach (['oneOf' => $pet, 'inheritance' => $base] as $name => $schemas) {
                $below = $name === 'oneOf' ? 'friend":' : 'children":[';
                $end = $name === 'oneOf' ? '' : ']';
                yield "{$v} discriminator {$name} valid" => [$v, $schemas, 'response', '{"kind":"cat","lives":9,"' . $below . '{"kind":"dog","bark":true,"' . $below . '{"kind":"cat","lives":1}' . $end . '}' . $end . '}', null];
                yield "{$v} discriminator {$name} wrong subtype below" => [$v, $schemas, 'response', '{"kind":"cat","lives":9,"' . $below . '{"kind":"dog","bark":true,"' . $below . '{"kind":"cat","bark":true}' . $end . '}' . $end . '}', '* '];
                yield "{$v} discriminator {$name} unknown value below" => [$v, $schemas, 'response', '{"kind":"cat","lives":9,"' . $below . '{"kind":"cow"}' . $end . '}', '* '];
            }
            yield "{$v} discriminator base in the cycle, valid" => [$v, $baseCycle, 'response', '{"kind":"cat","lives":9,"children":[{"kind":"dog","bark":true,"children":[{"kind":"cat","lives":1}]}]}', null];
            yield "{$v} discriminator base in the cycle, invalid" => [$v, $baseCycle, 'response', '{"kind":"cat","lives":9,"children":[{"kind":"dog","bark":true,"children":[{"kind":"cat","bark":true}]}]}', '* '];

            yield "{$v} inline discriminated union valid" => [$v, $inlineUnion, 'response', '{"kind":"group","children":[{"kind":"group","children":[{"kind":"text"}]}]}', null];
            yield "{$v} inline discriminated union, unknown value below" => [$v, $inlineUnion, 'response', '{"kind":"group","children":[{"kind":"nope"}]}', '/children/0'];
            yield "{$v} inline discriminated union, wrong subtype below" => [$v, $inlineUnion, 'response', '{"kind":"group","children":[{"kind":"group","children":[{"kind":"group"}]}]}', '/children/0/children/0'];
            yield "{$v} discriminated union with a subtype elsewhere valid" => [$v, $elsewhere, 'response', '{"kind":"group","children":[{"kind":"group","children":[{"kind":"text"}]}]}', null];
            yield "{$v} discriminated union with a subtype elsewhere invalid" => [$v, $elsewhere, 'response', '{"kind":"group","children":[{"kind":"group","children":[{"kind":"group"}]}]}', '/children/0/children/0'];
            yield "{$v} mutual valid" => [$v, $mutual, 'response', '{"a":1,"b":{"b":"x","a":{"a":2,"b":{"b":"y"}}}}', null];
            yield "{$v} mutual invalid" => [$v, $mutual, 'response', '{"a":1,"b":{"b":"x","a":{"a":2,"b":{"b":3}}}}', '/b/a/b/b type'];
            yield "{$v} allOf valid" => [$v, $allOf, 'response', '{"name":"a","entries":[{"name":"b","entries":[{"name":"c"}]}]}', null];
            yield "{$v} allOf invalid" => [$v, $allOf, 'response', '{"name":"a","entries":[{"name":"b","entries":[{"entries":[]}]}]}', '/entries/0/entries/0 required'];
            yield "{$v} any JSON valid" => [$v, $json, 'response', '{"a":["x",{"b":[true]}]}', null];
            yield "{$v} any JSON invalid" => [$v, $json, 'response', '{"a":["x",{"b":[1.5]}]}', '* '];
        }

        $nullableWrapped = '"Node":{"type":"object","required":["name"],"properties":{"name":{"type":"string"},"parent":{"nullable":true,"allOf":[{"$ref":"#/components/schemas/Node"}]}}}';
        $nullableSelf = '"Node":{"type":"object","nullable":true,"required":["name"],"properties":{"name":{"type":"string"},"parent":{"$ref":"#/components/schemas/Node"}}}';
        $null31 = '"Node":{"type":"object","required":["name"],"properties":{"name":{"type":"string"},"parent":{"anyOf":[{"$ref":"#/components/schemas/Node"},{"type":"null"}]}}}';
        foreach (['wrapped' => ['3.0.3', $nullableWrapped], 'itself' => ['3.0.3', $nullableSelf], 'anyOf' => ['3.1.0', $null31]] as $name => [$v, $schemas]) {
            yield "nullable {$name} valid" => [$v, $schemas, 'response', '{"name":"a","parent":{"name":"b","parent":null}}', null];
            yield "nullable {$name} invalid" => [$v, $schemas, 'response', '{"name":"a","parent":{"name":"b","parent":{"name":"c","parent":{}}}}', '* '];
        }
        $plain = '"Node":{"type":"object","required":["name"],"properties":{"name":{"type":"string"},"parent":{"$ref":"#/components/schemas/Node"}}}';
        yield 'null where nothing is nullable' => ['3.0.3', $plain, 'response', '{"name":"a","parent":{"name":"b","parent":null}}', '/parent/parent type'];

        // OpenAPI 3.1: what is written beside the `$ref` and what it names are one schema for `readOnly` and `writeOnly`
        $requiresBeside = str_replace(['"required":["id","name"],', '"child":{'], ['', '"child":{"required":["id","secret"],'], $ro);
        $marksBeside = '"Node":{"type":"object","properties":{"child":{"$ref":"#/components/schemas/Node","required":["id","secret"],"properties":{"id":{"readOnly":true},"secret":{"writeOnly":true}}}}}';
        foreach (['required' => $requiresBeside, 'marker' => $marksBeside] as $what => $schemas) {
            yield "{$what} beside the reference, request" => ['3.1.0', $schemas, 'request', '{"child":{"secret":"x","child":{"secret":"x"}}}', null];
            yield "{$what} beside the reference, readOnly sent" => ['3.1.0', $schemas, 'request', '{"child":{"secret":"x","child":{"id":1,"secret":"x"}}}', '/child/child properties'];
            yield "{$what} beside the reference, response" => ['3.1.0', $schemas, 'response', '{"child":{"id":1,"child":{"id":1}}}', null];
            yield "{$what} beside the reference, missing in a response" => ['3.1.0', $schemas, 'response', '{"child":{"id":1,"child":{}}}', '/child/child required'];
        }
        $declared = str_replace('"Node":{', '"Node":{"$schema":"https://json-schema.org/draft/2020-12/schema",', $requiresBeside);
        yield 'required beside a reference to a schema that declares its dialect' => ['3.1.0', $declared, 'request', '{"child":{"secret":"x","child":{"secret":"x"}}}', null];
        $requiredByTarget = '"Node":{"type":"object","properties":{"child":{"$ref":"#/components/schemas/Other","properties":{"id":{"readOnly":true}}}}},"Other":{"type":"object","required":["id"],"properties":{"child":{"$ref":"#/components/schemas/Node"}}}';
        yield 'marker beside a reference to a schema that requires the member' => ['3.1.0', $requiredByTarget, 'request', '{"child":{"child":{"child":{}}}}', null];

        // OpenAPI 3.1: keywords beside the `$ref` apply too
        $sibling = '"Node":{"type":"object","properties":{"name":{"type":"string"},"child":{"$ref":"#/components/schemas/Node","required":["name"]}}}';
        yield 'sibling valid' => ['3.1.0', $sibling, 'response', '{"child":{"name":"b","child":{"name":"c"}}}', null];
        yield 'sibling invalid' => ['3.1.0', $sibling, 'response', '{"child":{"name":"b","child":{}}}', '/child/child required'];
        $uneval = '"Tree":{"type":"object","required":["data"],"properties":{"data":true,"branches":{"type":"array","items":{"$ref":"#/components/schemas/Tree"}}}},"Node":{"allOf":[{"$ref":"#/components/schemas/Tree"}],"properties":{"extra":true,"next":{"$ref":"#/components/schemas/Node"}},"unevaluatedProperties":false}';
        yield 'unevaluated valid' => ['3.1.0', $uneval, 'response', '{"data":1,"extra":1,"next":{"data":1,"branches":[{"data":2,"more":1}]}}', null];
        yield 'unevaluated invalid' => ['3.1.0', $uneval, 'response', '{"data":1,"next":{"data":1,"more":1}}', '/next unevaluatedProperties'];
        // What a referenced schema evaluates counts for the schema that refers to it; what an object nested in it evaluates does not.
        $closed = '"Audited":{"type":"object","properties":{"author":{"type":"object","properties":{"name":{"type":"string"}}}}},'
            . '"Node":{"type":"object","allOf":[{"$ref":"#/components/schemas/Audited"}],"required":["text"],"properties":{"text":{"type":"string"},"replies":{"type":"array","items":{"$ref":"#/components/schemas/Node"}}},"unevaluatedProperties":false}';
        yield 'closed over a referenced schema valid' => ['3.1.0', $closed, 'response', '{"text":"a","author":{"name":"x"},"replies":[{"text":"b","author":{"name":"y"}}]}', null];
        yield 'closed over a referenced schema, a name of a nested object' => ['3.1.0', $closed, 'response', '{"text":"a","author":{"name":"x"},"name":"undeclared"}', ' unevaluatedProperties'];
        yield 'closed over a referenced schema, below' => ['3.1.0', $closed, 'response', '{"text":"a","replies":[{"text":"b","author":{"name":"x"},"name":"undeclared"}]}', '/replies/0 unevaluatedProperties'];
        $closedTwice = '"Person":{"type":"object","properties":{"name":{"type":"string"}},"unevaluatedProperties":false},"Lead":{"allOf":[{"$ref":"#/components/schemas/Person"}],"unevaluatedProperties":false},'
            . '"Node":{"type":"object","properties":{"lead":{"$ref":"#/components/schemas/Lead"},"parent":{"$ref":"#/components/schemas/Node"}}}';
        yield 'closed twice valid' => ['3.1.0', $closedTwice, 'response', '{"lead":{"name":"x"}}', null];
        yield 'closed twice invalid' => ['3.1.0', $closedTwice, 'response', '{"lead":{"name":"x","more":1}}', '/lead unevaluatedProperties'];
        $pair = '"Pair":{"type":"array","prefixItems":[true,true]},"Texts":{"type":"array","contains":{"type":"string"},"minContains":0},'
            . '"Node":{"type":"object","properties":{"pair":{"allOf":[{"$ref":"#/components/schemas/Pair"}],"unevaluatedItems":false},"texts":{"allOf":[{"$ref":"#/components/schemas/Texts"}],"unevaluatedItems":false},"parent":{"$ref":"#/components/schemas/Node"}}}';
        yield 'closed arrays valid' => ['3.1.0', $pair, 'response', '{"pair":["a",1],"texts":["a","b"]}', null];
        yield 'closed arrays, one item more' => ['3.1.0', $pair, 'response', '{"pair":["a",1,2]}', '/pair unevaluatedItems'];
        yield 'closed arrays, an item of another type' => ['3.1.0', $pair, 'response', '{"texts":["a",1]}', '/texts unevaluatedItems'];
        $ownDefs = '"Node":{"type":"object","$defs":{"Node":{"type":"string"}},"properties":{"child":{"$ref":"#/components/schemas/Node"},"name":{"$ref":"#/components/schemas/Node/$defs/Node"}}}';
        yield 'an own $defs entry of the same name' => ['3.1.0', $ownDefs, 'response', '{"child":{"child":{"name":"x"}}}', null];
        yield 'an own $defs entry of the same name, invalid' => ['3.1.0', $ownDefs, 'response', '{"child":{"child":{"name":1}}}', '/child/child/name type'];
        // Nothing can refer into it, so it says nothing, as without recursion.
        yield 'a $defs that is no object' => ['3.1.0', '"Node":{"type":"object","$defs":"none","properties":{"next":{"$ref":"#/components/schemas/Node"}}}', 'response', '{"next":{"next":1}}', '/next/next type'];
        // the recursive schema itself is only an alias, with and without keywords beside it
        $alias = '"Node":{"$ref":"#/components/schemas/Tree"},"Tree":{"type":"object","properties":{"name":{"type":"string"},"next":{"$ref":"#/components/schemas/Node"}}}';
        yield 'alias root valid' => ['3.0.3', $alias, 'response', '{"next":{"next":{"name":"x"}}}', null];
        yield 'alias root invalid' => ['3.0.3', $alias, 'response', '{"next":{"next":{"name":1}}}', '/next/next/name type'];
        $required = '"Node":{"$ref":"#/components/schemas/Tree","required":["name"]},"Tree":{"type":"object","properties":{"name":{"type":"string"},"next":{"$ref":"#/components/schemas/Node"}}}';
        yield 'alias with siblings valid' => ['3.1.0', $required, 'response', '{"name":"a","next":{"name":"b"}}', null];
        yield 'alias with siblings invalid' => ['3.1.0', $required, 'response', '{"name":"a","next":{}}', '/next required'];

        // opis refuses one `$anchor` declared twice
        $anchor = '"Node":{"$anchor":"node","type":"object","properties":{"v":{"type":"integer"},"next":{"$ref":"#/components/schemas/Node"}}}';
        yield '$anchor valid' => ['3.1.0', $anchor, 'response', '{"next":{"next":{"v":1}}}', null];
        yield '$anchor invalid' => ['3.1.0', $anchor, 'response', '{"next":{"next":{"v":"x"}}}', '/next/next/v type'];

        foreach (['relative' => 'node', 'urn' => 'urn:example:node'] as $name => $uri) {
            $schema = '"Node":{"$id":"' . $uri . '","type":"object","properties":{"name":{"type":"string"},"next":{"$ref":"#/components/schemas/Node"}}}';
            yield "{$name} \$id valid" => ['3.1.0', $schema, 'response', '{"next":{"next":{"name":"x"}}}', null];
            yield "{$name} \$id invalid" => ['3.1.0', $schema, 'response', '{"next":{"next":{"name":1}}}', '/next/next/name type'];
        }

        $mapped = '"Node":{"type":"object","required":["kind"],"properties":{"kind":{"type":"string"},"next":{"$ref":"#/components/schemas/Node"}},"discriminator":{"propertyName":"kind","mapping":{"cat":"#/components/schemas/Cat"},"defaultMapping":"#/components/schemas/Other"}},'
            . '"Cat":{"allOf":[{"$ref":"#/components/schemas/Node"},{"required":["lives"]}]},"Other":{"allOf":[{"$ref":"#/components/schemas/Node"},{"required":["name"]}]}';
        yield 'defaultMapping valid' => ['3.2.0', $mapped, 'response', '{"kind":"cat","lives":1,"next":{"kind":"cow","name":"x"}}', null];
        yield 'defaultMapping invalid below' => ['3.2.0', $mapped, 'response', '{"kind":"cat","lives":1,"next":{"kind":"cow"}}', '* '];

        // only the subtype has `friend`, so only its own branch says who `friend` is
        $friend = '"Node":{"type":"object","required":["kind"],"properties":{"kind":{"type":"string"},"next":{"$ref":"#/components/schemas/Node"}},"discriminator":{"propertyName":"kind","mapping":{"cat":"#/components/schemas/Cat"}}},'
            . '"Cat":{"allOf":[{"$ref":"#/components/schemas/Node"},{"type":"object","required":["lives"],"properties":{"friend":{"$ref":"#/components/schemas/Node"}}}]}';
        yield 'subtype below a subtype valid' => ['3.1.0', $friend, 'response', '{"kind":"cat","lives":1,"friend":{"kind":"cat","lives":2}}', null];
        yield 'subtype below a subtype invalid' => ['3.1.0', $friend, 'response', '{"kind":"cat","lives":1,"friend":{"kind":"cat"}}', '* '];

        foreach (['Draft 07' => 'http://json-schema.org/draft-07/schema#', '2019-09' => 'https://json-schema.org/draft/2019-09/schema'] as $name => $dialect) {
            $schema = '"Node":{"$schema":"' . $dialect . '","type":"object","properties":{"name":{"type":"string"},"next":{"$ref":"#/components/schemas/Node"}}}';
            yield "{$name} valid" => ['3.1.0', $schema, 'response', '{"next":{"next":{"name":"x"}}}', null];
            yield "{$name} invalid" => ['3.1.0', $schema, 'response', '{"next":{"next":{"name":1}}}', '/next/next/name type'];
        }

        // two recursive schemas whose pointers end in the same segment
        $twins = '"Node":{"type":"object","properties":{"a":{"$ref":"#/components/schemas/A/properties/item"},"b":{"$ref":"#/components/schemas/B/properties/item"}}},'
            . '"A":{"type":"object","properties":{"item":{"type":"object","properties":{"v":{"type":"integer"},"next":{"$ref":"#/components/schemas/A/properties/item"}}}}},'
            . '"B":{"type":"object","properties":{"item":{"type":"object","properties":{"v":{"type":"string"},"next":{"$ref":"#/components/schemas/B/properties/item"}}}}}';
        yield 'equal last segments valid' => ['3.1.0', $twins, 'response', '{"a":{"next":{"next":{"v":1}}},"b":{"next":{"next":{"v":"x"}}}}', null];
        yield 'equal last segments invalid' => ['3.1.0', $twins, 'response', '{"a":{"next":{"next":{"v":1}}},"b":{"next":{"next":{"v":1}}}}', '/b/next/next/v type'];

        $node = '{"$ref":"#/components/schemas/Node"}';
        $keywords = [
            'patternProperties' => ['{"type":"object","patternProperties":{"^n":' . $node . ',"^v":{"type":"integer"}}}', '{"n1":{"n2":{"v":1}}}', '{"n1":{"n2":{"v":"x"}}}', '/n1/n2/v type'],
            'prefixItems' => ['{"type":"array","prefixItems":[{"type":"string"},' . $node . ']}', '["a",["b",["c"]]]', '["a",["b",[1]]]', '/1/1/0 type'],
            'contains' => ['{"type":["array","string"],"contains":' . $node . '}', '[1,[2,"x"]]', '[1,[2]]', '/1/0 type'],
            'propertyNames' => ['{"type":["object","string"],"maxLength":3,"propertyNames":' . $node . '}', '{"abc":1}', '{"abcd":1}', ' maxLength'],
            'if then' => ['{"type":"object","if":{"required":["child"]},"then":{"properties":{"child":' . $node . '}},"else":{"required":["size"]}}', '{"child":{"child":{"size":1}}}', '{"child":{"child":{}}}', '/child/child required'],
            'dependentSchemas' => ['{"type":"object","properties":{"v":{"type":"integer"}},"dependentSchemas":{"more":{"properties":{"more":' . $node . '}}}}', '{"more":{"more":{"v":1}}}', '{"more":{"more":{"v":"x"}}}', '/more/more/v type'],
            'unevaluatedProperties' => ['{"type":"object","properties":{"v":{"type":"integer"}},"unevaluatedProperties":' . $node . '}', '{"a":{"b":{"v":1}}}', '{"a":{"b":{"v":"x"}}}', '/a/b/v type'],
            'unevaluatedItems' => ['{"type":"array","prefixItems":[{"type":"integer"}],"unevaluatedItems":' . $node . '}', '[1,[2,[3]]]', '[1,[2,["x"]]]', '/1/1/0 type'],
        ];
        foreach ($keywords as $keyword => [$schema, $valid, $invalid, $failure]) {
            yield "through {$keyword} valid" => ['3.1.0', '"Node":' . $schema, 'response', $valid, null];
            yield "through {$keyword} invalid" => ['3.1.0', '"Node":' . $schema, 'response', $invalid, $failure];
        }

        $id = '"Node":{"$id":"https://example.test/node","type":"object","properties":{"name":{"type":"string"},"next":{"$ref":"node"}}}';
        yield '$id valid' => ['3.1.0', $id, 'response', '{"next":{"next":{"name":"x"}}}', null];
        yield '$id invalid' => ['3.1.0', $id, 'response', '{"next":{"next":{"name":1}}}', '/next/next/name type'];
    }

    /** @return iterable<string, array{string}> */
    public static function provideA_schema_that_applies_itself_to_the_same_value_is_rejectedCases(): iterable
    {
        yield 'alias loop' => ['"Node":{"$ref":"#/components/schemas/B"},"B":{"$ref":"#/components/schemas/Node"}'];
        yield 'self alias' => ['"Node":{"$ref":"#/components/schemas/Node"}'];
        yield 'allOf' => ['"Node":{"allOf":[{"$ref":"#/components/schemas/Node"},{"type":"object"}]}'];
        yield 'oneOf through another' => ['"Node":{"oneOf":[{"type":"string"},{"$ref":"#/components/schemas/B"}]},"B":{"allOf":[{"$ref":"#/components/schemas/Node"}]}'];
        yield 'beside a sound recursion' => ['"Node":{"properties":{"n":{"$ref":"#/components/schemas/Node"}},"not":{"$ref":"#/components/schemas/Node"}}'];
    }

    #[Test]
    #[DataProvider('provideVerdictsCases')]
    public function verdicts(string $version, string $schemas, string $direction, string $body, ?string $failure): void
    {
        $result = $this->validate($version, $schemas, '{"$ref":"#/components/schemas/Node"}', $direction, $body);

        if ($failure === null) {
            $this->assertSame('', $result->isValid() ? '' : $result->errorMessage());

            return;
        }
        $this->assertFalse($result->isValid());
        $this->assertStringNotContainsString('nresolved', $result->errorMessage());
        $found = array_map(static fn($issue): string => $issue->instancePath . ' ' . $issue->keyword, $result->issues());
        if ($failure !== '* ') {
            $this->assertNotSame([], array_filter($found, static fn(string $at): bool => str_starts_with($at, $failure)), $failure . ' not in ' . json_encode($found));
        }
    }

    #[Test]
    #[DataProvider('provideA_schema_that_applies_itself_to_the_same_value_is_rejectedCases')]
    public function a_schema_that_applies_itself_to_the_same_value_is_rejected(string $schemas): void
    {
        try {
            $this->validate('3.1.0', $schemas, '{"$ref":"#/components/schemas/Node"}', 'response', '{}');
            $this->fail('expected InvalidOpenApiSpecException');
        } catch (InvalidOpenApiSpecException $e) {
            $this->assertSame(InvalidOpenApiSpecReason::CircularRef, $e->reason);
        }
    }

    #[Test]
    public function a_recursive_schema_in_another_file(): void
    {
        file_put_contents($this->dir . '/node.json', '{"type":"object","required":["name"],"properties":{"name":{"type":"string"},"next":{"$ref":"node.json"},"other":{"$ref":"other.json#/defs/Other"}}}');
        file_put_contents($this->dir . '/other.json', '{"defs":{"Other":{"type":"object","properties":{"back":{"$ref":"node.json"}}}}}');

        $this->assertTrue($this->validate('3.0.3', '', '{"$ref":"node.json"}', 'response', '{"name":"a","next":{"name":"b","other":{"back":{"name":"c"}}}}')->isValid());
        $this->assertFalse($this->validate('3.0.3', '', '{"$ref":"node.json"}', 'response', '{"name":"a","next":{"name":"b","other":{"back":{}}}}')->isValid());
    }

    #[Test]
    public function a_schema_file_may_call_itself_by_its_root_pointer(): void
    {
        file_put_contents($this->dir . '/node.json', '{"type":"object","required":["name"],"properties":{"name":{"type":"string"},"next":{"$ref":"#"}}}');
        file_put_contents($this->dir . '/page.json', '{"properties":{"node":{"$ref":"node.json"},"other":{"$ref":"node.json"}}}');

        foreach (['3.0.3', '3.1.0'] as $version) {
            foreach (['{"$ref":"node.json"}' => '%s', '{"$ref":"page.json"}' => '{"node":%1$s,"other":%1$s}'] as $schema => $body) {
                $this->assertTrue($this->validate($version, '', $schema, 'response', sprintf($body, '{"name":"a","next":{"name":"b","next":{"name":"c"}}}'))->isValid());
                $this->assertFalse($this->validate($version, '', $schema, 'response', sprintf($body, '{"name":"a","next":{"name":"b","next":{}}}'))->isValid());
            }
        }

        // From OpenAPI 3.1 it is the root of the schema resource, wherever that is written.
        $schemas = '"Node":{"$id":"https://example.test/node","type":"object","required":["name"],"properties":{"name":{"type":"string"},"next":{"$ref":"#"}}}';
        $this->assertTrue($this->validate('3.1.0', $schemas, '{"$ref":"#/components/schemas/Node"}', 'response', '{"name":"a","next":{"name":"b"}}')->isValid());
        $this->assertFalse($this->validate('3.1.0', $schemas, '{"$ref":"#/components/schemas/Node"}', 'response', '{"name":"a","next":{}}')->isValid());
    }

    #[Test]
    public function the_root_pointer_of_an_openapi_document_is_no_schema(): void
    {
        $result = $this->validate('3.1.0', '"Node":{"properties":{"next":{"$ref":"#"}}}', '{"$ref":"#/components/schemas/Node"}', 'response', '{}');

        $this->assertFalse($result->isValid());
        $this->assertStringContainsString('root pointer', $result->errorMessage());
    }

    #[Test]
    public function a_failure_does_not_show_the_credential_of_a_schema_url(): void
    {
        $url = 'https://schemas.example.test/node.json?token=SECRET123';
        $this->writeSpec(['openapi' => '3.0.3', 'paths' => ['/t' => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => ['application/json' => ['schema' => ['$ref' => $url]]]]]]]]]);
        $client = new FakeHttpClient([$url => FakeHttpClient::jsonResponse(json_encode(['type' => 'object', 'properties' => ['v' => ['type' => 'integer'], 'next' => ['$ref' => $url]]], JSON_THROW_ON_ERROR))]);
        OpenApiSpecLoader::configure($this->dir, httpClient: $client, requestFactory: new HttpFactory(), allowRemoteRefs: true, allowedRemoteRefHosts: ['schemas.example.test']);

        $result = (new OpenApiResponseValidator())->validate('api', 'GET', '/t', 200, DecodedBody::fromJsonValue(json_decode('{"next":{"v":"x"}}')), 'application/json');

        $this->assertStringStartsWith('/$defs/node.json/', (string) $result->issues()[0]->schemaPointer);
        $this->assertStringNotContainsString('SECRET123', json_encode($result->issues(), JSON_THROW_ON_ERROR) . $result->errorMessage());
    }

    #[Test]
    public function an_inline_resource_id_does_not_hide_the_definitions(): void
    {
        $node = '"Node":{"type":"object","properties":{"name":{"type":"string"},"next":{"$ref":"#/components/schemas/Node"}}}';
        $schema = '{"$id":"https://example.test/page","type":"object","properties":{"node":{"$ref":"#/components/schemas/Node"}}}';
        $nested = '{"type":"object","properties":{"page":' . $schema . '}}';

        $this->assertFalse($this->validate('3.1.0', $node, $schema, 'response', '{"node":{"next":{"next":{"name":1}}}}')->isValid());
        $this->assertTrue($this->validate('3.1.0', $node, $schema, 'response', '{"node":{"next":{"next":{"name":"x"}}}}')->isValid());
        $this->assertTrue($this->validate('3.1.0', $node, $nested, 'response', '{"page":{"node":{"next":{"next":{"name":"x"}}}}}')->isValid());
    }

    #[Test]
    public function the_refusal_says_what_a_recursive_schema_must_do(): void
    {
        // A base that lists its subtypes, each of which includes the base.
        $schemas = '"Node":{"oneOf":[{"$ref":"#/components/schemas/Cat"}],"discriminator":{"propertyName":"kind"}},"Cat":{"allOf":[{"$ref":"#/components/schemas/Node"}]}';

        $this->expectException(InvalidOpenApiSpecException::class);
        $this->expectExceptionMessage('Each schema applies the next one to the same value, so no value can be checked. A recursive schema must reach itself through a property, an array item or another nested value.');

        $this->validate('3.1.0', $schemas, '{"$ref":"#/components/schemas/Node"}', 'response', '{}');
    }

    #[Test]
    public function two_files_with_a_component_of_the_same_name(): void
    {
        foreach (['a' => 'integer', 'b' => 'string'] as $file => $type) {
            file_put_contents($this->dir . "/{$file}.json", '{"components":{"schemas":{"Node":{"type":"object","properties":{"v":{"type":"' . $type . '"},"next":{"$ref":"#/components/schemas/Node"}}}}}}');
        }
        $schema = '{"type":"object","properties":{"a":{"$ref":"a.json#/components/schemas/Node"},"b":{"$ref":"b.json#/components/schemas/Node"}}}';

        $this->assertTrue($this->validate('3.1.0', '', $schema, 'response', '{"a":{"next":{"next":{"v":1}}},"b":{"next":{"next":{"v":"x"}}}}')->isValid());
        $this->assertFalse($this->validate('3.1.0', '', $schema, 'response', '{"a":{"next":{"next":{"v":"x"}}},"b":{"next":{"next":{"v":"x"}}}}')->isValid());
    }

    #[Test]
    public function a_cycle_is_kept_exactly_where_the_schema_refers_back(): void
    {
        $resolved = OpenApiRefResolver::resolve(['openapi' => '3.1.0', 'components' => ['schemas' => [
            'Leaf' => ['type' => 'string'],
            'A' => ['properties' => ['b' => ['$ref' => '#/components/schemas/B'], 'leaf' => ['$ref' => '#/components/schemas/Leaf']]],
            'B' => ['properties' => ['c' => ['$ref' => '#/components/schemas/C']]],
            'C' => ['items' => ['$ref' => '#/components/schemas/A'], 'not' => ['properties' => ['b' => ['$ref' => '#/components/schemas/B']]]],
        ]]]);

        // Every member of the cycle is a reference inside another member;
        // what is not part of it is inlined as ever.
        $this->assertSame([
            'Leaf' => [],
            'A' => ['properties/b/properties/c' => '#/components/schemas/C'],
            'B' => ['properties/c/items' => '#/components/schemas/A', 'properties/c/not/properties/b' => '#/components/schemas/B'],
            'C' => ['items/properties/b' => '#/components/schemas/B', 'not/properties/b/properties/c' => '#/components/schemas/C'],
        ], array_map(self::references(...), $resolved['components']['schemas']));
    }

    #[Test]
    public function no_media_parameter_or_header_schema_is_a_bare_reference(): void
    {
        $ref = ['$ref' => '#/components/schemas/Node'];
        $content = ['application/json' => ['schema' => $ref]];
        file_put_contents($this->dir . '/item.json', '{"post":{"responses":{"200":{"description":"ok","content":{"application/json":{"schema":{"$ref":"api.json#/components/schemas/Node"}}}}}}}');
        $operation = ['parameters' => [['name' => 'q', 'in' => 'query', 'schema' => $ref], ['$ref' => '#/components/parameters/P']], 'requestBody' => ['content' => $content], 'responses' => ['200' => ['description' => 'ok', 'content' => $content, 'headers' => ['X-Node' => ['schema' => $ref]]]]];
        $this->writeSpec([
            'openapi' => '3.1.0',
            'paths' => [
                '/inline' => ['post' => $operation],
                '/component' => ['post' => ['requestBody' => ['$ref' => '#/components/requestBodies/R'], 'responses' => ['200' => ['$ref' => '#/components/responses/R']]]],
                '/external' => ['$ref' => 'item.json'],
            ],
            'components' => [
                'schemas' => ['Node' => ['type' => 'object', 'properties' => ['state' => ['enum' => ['on', 'off']], 'next' => $ref]]],
                'requestBodies' => ['R' => ['content' => $content]],
                'responses' => ['R' => ['description' => 'ok', 'content' => $content]],
                'parameters' => ['P' => ['name' => 'p', 'in' => 'query', 'schema' => $ref]],
            ],
        ]);

        $spec = OpenApiSpecLoader::load('api');

        foreach (self::references($spec) as $path => $_) {
            $this->assertDoesNotMatchRegularExpression('~schema$~', $path);
        }
        $this->assertNotSame([], self::references($spec));

        // So `[]`, an empty object as PHP decodes it, passes at each of them
        // and the same branches are observed.
        $rows = [];
        foreach (['/inline', '/component', '/external'] as $path) {
            $result = (new OpenApiResponseValidator())->validate('api', 'POST', $path, 200, DecodedBody::present([]), 'application/json');
            $this->assertSame('', $result->isValid() ? '' : $result->errorMessage(), $path);
            $resolution = (new ResponseSchemaResolver())->resolve('api', 'POST', $path, 200);
            $rows[$path] = array_keys(SchemaBranchObserver::observe(json_decode('{"state":"on"}'), (array) $resolution->schema, OpenApiVersion::V3_1));
        }
        $this->assertNotSame([], $rows['/inline']);
        $this->assertSame($rows['/inline'], $rows['/component']);
        $this->assertSame($rows['/inline'], $rows['/external']);
    }

    #[Test]
    public function a_long_chain_that_applies_one_schema_twice_is_checked_in_linear_time(): void
    {
        $schemas = [];
        for ($i = 0; $i < 22; $i++) {
            $next = ['$ref' => '#/components/schemas/S' . ($i + 1)];
            $schemas['S' . $i] = ['anyOf' => [$next, $next]];
        }
        $schemas['S22'] = ['properties' => ['back' => ['$ref' => '#/components/schemas/S0']]];
        $started = hrtime(true);

        OpenApiRefResolver::resolve(['openapi' => '3.1.0', 'components' => ['schemas' => $schemas]]);

        // Visiting every path takes seconds; visiting every schema, none.
        $this->assertLessThan(1.0, (hrtime(true) - $started) / 1e9);
    }

    #[Test]
    public function many_schemas_that_all_refer_to_each_other_stay_small(): void
    {
        $this->writeSpec(self::clique(97));

        $result = (new OpenApiResponseValidator())->validate('api', 'POST', '/n', 200, DecodedBody::present(json_decode('{"p1":{"p96":{"p0":{"p5":1}}}}')), 'application/json');

        $this->assertSame(['/p1/p96/p0/p5'], array_map(static fn($issue): string => $issue->instancePath, $result->issues()));
    }

    #[Test]
    public function type_aliases_of_many_recursive_schemas_fit_in_128_megabytes(): void
    {
        $this->writeSpec(self::clique(97));

        $process = proc_open(
            [PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/../../../bin/gesso', 'phpstan:aliases', '--spec=' . $this->dir . '/api.json'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        $this->assertSame(0, proc_close($process), $stderr . $stdout);
        $this->assertStringContainsString('components.schemas.S96: recursive schema at api.json#/components/schemas/S', $stdout);
    }

    #[Test]
    public function doctor_checks_examples_inside_a_recursive_schema(): void
    {
        // A Schema-level example describes both directions, at every depth.
        $this->writeSpec(['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => [], 'components' => ['schemas' => [
            'Good' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer', 'readOnly' => true], 'secret' => ['type' => 'string', 'writeOnly' => true], 'next' => ['$ref' => '#/components/schemas/Good']], 'example' => ['next' => ['next' => ['id' => 1, 'secret' => 's']]]],
            'Bad' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer'], 'next' => ['$ref' => '#/components/schemas/Bad']], 'example' => ['next' => ['next' => ['id' => 'x']]]],
        ]]]);

        $this->assertSame(['/components/schemas/Bad/example'], array_column($this->doctorFindings(), 'pointer'));
    }

    #[Test]
    public function doctor_compiles_a_schema_behind_a_recursive_reference(): void
    {
        // Seen from the operation, `c` is only a definition.
        file_put_contents($this->dir . '/a.json', '{"type":"object","properties":{"b":{"$ref":"b.json"},"c":{"$ref":"c.json"}}}');
        file_put_contents($this->dir . '/b.json', '{"type":"object","properties":{"c":{"$ref":"c.json"}}}');
        file_put_contents($this->dir . '/c.json', '{"type":"object","properties":{"a":{"$ref":"a.json"},"n":{"type":"nmber"}}}');
        $content = ['application/json' => ['schema' => ['$ref' => 'a.json']]];
        $this->writeSpec(['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/x' => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => $content]]]]]]);

        $this->assertContains('structure', array_column($this->doctorFindings(), 'category'));
    }

    #[Test]
    public function doctor_reports_an_example_in_a_cycle_spanning_files_once(): void
    {
        // Seen from `a`, `c` only ever appears behind a recursive reference.
        file_put_contents($this->dir . '/a.json', '{"type":"object","properties":{"b":{"$ref":"b.json"},"c":{"$ref":"c.json"}}}');
        file_put_contents($this->dir . '/b.json', '{"type":"object","properties":{"c":{"$ref":"c.json"}}}');
        file_put_contents($this->dir . '/c.json', '{"type":"object","properties":{"a":{"$ref":"a.json"},"n":{"type":"integer","example":"bad"}}}');
        $content = ['application/json' => ['schema' => ['$ref' => 'a.json']]];
        $operation = ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => $content]]]];
        $this->writeSpec(['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/x' => $operation, '/y' => $operation]]);

        $findings = $this->doctorFindings();

        $this->assertCount(1, $findings, (string) json_encode($findings));
    }

    #[Test]
    public function doctor_reads_an_example_in_a_schema_file_under_the_dialect_of_the_file(): void
    {
        // Draft 07 writes a tuple as a list of `items`; `c` only ever appears behind a recursive reference.
        file_put_contents($this->dir . '/a.json', '{"$schema":"http://json-schema.org/draft-07/schema#","type":"object","properties":{"b":{"$ref":"#/definitions/b"},"c":{"$ref":"#/definitions/c"}},"definitions":{'
            . '"b":{"type":"object","properties":{"c":{"$ref":"#/definitions/c"}}},'
            . '"c":{"type":"object","properties":{"a":{"$ref":"#"},"pair":{"type":"array","items":[{"type":"integer"},{"type":"string"}],"example":[1,2]}}}}}');
        $content = ['application/json' => ['schema' => ['$ref' => 'a.json']]];
        $this->writeSpec(['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/x' => ['get' => ['responses' => ['200' => ['description' => 'ok', 'content' => $content]]]]]]);

        $findings = $this->doctorFindings();

        $this->assertSame(['example'], array_column($findings, 'category'), (string) json_encode($findings));
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return array<string, string> the recursive references in `$node`, by path
     */
    private static function references(array $node, string $path = ''): array
    {
        if (isset($node[OpenApiRefResolver::RECURSIVE_SCHEMA_EXTENSION])) {
            return [$path => (string) $node['$ref']];
        }
        $references = [];
        foreach ($node as $key => $child) {
            if (is_array($child)) {
                $references += self::references($child, $path === '' ? (string) $key : $path . '/' . $key);
            }
        }

        return $references;
    }

    /** @return array<string, mixed> `$count` schemas, each with a property referring to every one */
    private static function clique(int $count): array
    {
        $schemas = [];
        for ($i = 0; $i < $count; $i++) {
            $properties = [];
            for ($j = 0; $j < $count; $j++) {
                $properties['p' . $j] = ['$ref' => '#/components/schemas/S' . $j];
            }
            $schemas['S' . $i] = ['type' => 'object', 'properties' => $properties];
        }
        $content = ['application/json' => ['schema' => ['$ref' => '#/components/schemas/S0']]];

        return ['openapi' => '3.1.0', 'info' => ['title' => 't', 'version' => '1'], 'paths' => ['/n' => ['post' => ['responses' => ['200' => ['description' => 'ok', 'content' => $content]]]]], 'components' => ['schemas' => $schemas]];
    }

    /** @param array<string, mixed> $spec */
    private function writeSpec(array $spec): void
    {
        file_put_contents($this->dir . '/api.json', json_encode($spec, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        OpenApiSpecLoader::configure($this->dir);
    }

    /** @return list<array<string, mixed>> */
    private function doctorFindings(): array
    {
        $output = '';
        $command = new DoctorCommand(stdoutWriter: static function (string $message) use (&$output): void {
            $output .= $message;
        });
        $command->run(['specs' => [$this->dir . '/api.json'], 'format' => 'json']);

        /** @var array{issues: list<array<string, mixed>>} $report */
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        return $report['issues'];
    }

    private function validate(string $version, string $schemas, string $schema, string $direction, string $body): OpenApiValidationResult
    {
        $content = '"content":{"application/json":{"schema":' . $schema . '}}';
        file_put_contents($this->dir . '/api.json', '{"openapi":"' . $version . '","info":{"title":"t","version":"1"},"paths":{"/n":{"post":{"requestBody":{' . $content . '},"responses":{"200":{"description":"ok",' . $content . '}}}}},"components":{"schemas":{' . $schemas . '}}}');
        OpenApiSpecLoader::configure($this->dir);
        $decoded = DecodedBody::present(json_decode($body));

        return $direction === 'request'
            ? (new OpenApiRequestValidator())->validate('api', 'POST', '/n', [], [], $decoded, 'application/json')
            : (new OpenApiResponseValidator())->validate('api', 'POST', '/n', 200, $decoded, 'application/json');
    }
}
