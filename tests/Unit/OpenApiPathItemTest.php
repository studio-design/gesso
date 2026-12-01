<?php

declare(strict_types=1);

namespace Studio\Gesso\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Studio\Gesso\OpenApiPathItem;

class OpenApiPathItemTest extends TestCase
{
    #[Test]
    public function webhook_address_points_at_the_webhooks_entry(): void
    {
        $this->assertSame('#/webhooks/newPet', OpenApiPathItem::webhook('newPet')->address());
    }

    #[Test]
    public function only_tilde_and_slash_are_escaped(): void
    {
        $this->assertSame('#/webhooks/a~1b~0c d%20{e}#f', OpenApiPathItem::webhook('a/b~c d%20{e}#f')->address());
    }

    #[Test]
    public function callback_address_uses_the_lower_case_fixed_field(): void
    {
        $this->assertSame(
            '#/paths/~1streams/post/callbacks/onData/{$request.query.callbackUrl}~1data',
            OpenApiPathItem::callback('POST', '/streams', 'onData', '{$request.query.callbackUrl}/data')->address(),
        );
    }

    #[Test]
    public function callback_on_a_custom_method_goes_through_additional_operations_with_its_exact_spelling(): void
    {
        $this->assertSame(
            '#/paths/~1x/additionalOperations/Copy/callbacks/onCopied/{$request.header.X-Callback}',
            OpenApiPathItem::callback('Copy', '/x', 'onCopied', '{$request.header.X-Callback}')->address(),
        );
    }
}
