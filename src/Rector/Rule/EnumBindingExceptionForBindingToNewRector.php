<?php

declare(strict_types=1);

namespace Studio\Gesso\Rector\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use Rector\Rector\AbstractRector;
use Studio\Gesso\Rector\GessoSetList;

/**
 * `EnumBindingException::forBinding(...)` → `new EnumBindingException(...)`, same
 * arguments. Rector 2.9 turned the built-in StaticCallToNewRector into a stub that
 * throws, asking for a project rule instead.
 *
 * @internal Applied through {@see GessoSetList::V3}; the class name is not a contract.
 */
final class EnumBindingExceptionForBindingToNewRector extends AbstractRector
{
    public function getNodeTypes(): array
    {
        return [StaticCall::class];
    }

    /**
     * @param StaticCall $node
     */
    public function refactor(Node $node): ?Node
    {
        if (!$this->isName($node->class, 'Studio\Gesso\Exception\EnumBindingException') ||
            !$this->isName($node->name, 'forBinding') ||
            $node->isFirstClassCallable()) {
            return null;
        }

        // Keep the Name node the user wrote, so an imported short name stays short.
        return new New_($node->class, $node->args);
    }
}
