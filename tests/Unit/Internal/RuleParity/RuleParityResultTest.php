<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit\Internal\RuleParity;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\Internal\RuleParity\RuleParityResult;

use function array_column;
use function array_keys;

final class RuleParityResultTest extends TestCase
{
    #[Test]
    public function summary_splits_new_and_baselined_mismatches(): void
    {
        $mismatch = ['spec' => 'api', 'method' => 'POST', 'openapi_path' => '/users', 'operation_id' => null, 'form_request' => 'App\StoreUser', 'location' => 'body', 'field' => 'name', 'keyword' => 'max', 'rule' => 'max:255', 'schema' => 'maxLength: 100', 'direction' => 'different', 'baselined' => false];
        $unanalysed = ['spec' => 'api', 'method' => 'GET', 'openapi_path' => '/users', 'operation_id' => null, 'route_uri' => 'users', 'reason' => 'no_form_request'];
        $stale = ['spec' => 'api', 'method' => 'POST', 'openapi_path' => '/old', 'location' => 'body', 'field' => 'x', 'keyword' => 'min'];

        $json = (new RuleParityResult(['api'], 3, 2, [$mismatch, ['baselined' => true] + $mismatch], [$unanalysed], [$stale]))->jsonSerialize();

        $this->assertSame(1, $json['schema_version']);
        $this->assertSame(
            ['operations' => 3, 'compared' => 2, 'mismatches' => 2, 'new' => 1, 'baselined' => 1, 'stale_baseline' => 1, 'unanalysed' => 1],
            $json['summary'],
        );
        $this->assertSame(['schema_version', 'specs', 'summary', 'mismatches', 'unanalysed', 'stale_baseline'], array_keys($json));
        $this->assertSame(['GSO621', null], array_column($json['mismatches'], 'code'));
        $this->assertSame(['https://studio-design.github.io/gesso/3.x/failure-codes#gso621', null], array_column($json['mismatches'], 'docs_url'));
        $this->assertSame(['GSO420'], array_column($json['stale_baseline'], 'code'));
    }
}
