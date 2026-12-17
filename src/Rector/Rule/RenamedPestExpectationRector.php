<?php

declare(strict_types=1);

namespace Studio\Gesso\Rector\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use Rector\Rector\AbstractRector;
use Studio\Gesso\Rector\GessoSetList;

/**
 * Renames the v2 Pest expectations toMatchOpenApiResponseSchema() and
 * toMatchOpenApiRequestSchema() to toMatchOpenApiResponse() and
 * toMatchOpenApiRequest().
 *
 * Pest registers expectations at runtime, so the type resolver cannot follow
 * a chain through them and Rector's own RenameMethodRector would miss calls.
 * The rule follows the chain back to Pest's `expect()` function instead,
 * which leaves a method of the same name on another object alone.
 *
 * @internal Applied through {@see GessoSetList::V3}; the class name is not a contract.
 */
final class RenamedPestExpectationRector extends AbstractRector
{
    private const array RENAMES = [
        'toMatchOpenApiResponseSchema' => 'toMatchOpenApiResponse',
        'toMatchOpenApiRequestSchema' => 'toMatchOpenApiRequest',
    ];

    public function getNodeTypes(): array
    {
        return [MethodCall::class];
    }

    /**
     * @param MethodCall $node
     */
    public function refactor(Node $node): ?Node
    {
        $name = $node->name instanceof Identifier ? $node->name->toString() : '';
        if (!isset(self::RENAMES[$name])) {
            return null;
        }

        $root = $node->var;
        while ($root instanceof MethodCall || $root instanceof PropertyFetch) {
            $root = $root->var;
        }
        if (!$root instanceof FuncCall || !$this->isName($root, 'expect')) {
            return null;
        }

        $node->name = new Identifier(self::RENAMES[$name]);

        return $node;
    }
}
