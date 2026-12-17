<?php

declare(strict_types=1);

namespace Studio\Gesso\Rector\Rule;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar;
use PHPStan\Type\ObjectType;
use Rector\Rector\AbstractRector;
use Studio\Gesso\Rector\GessoSetList;

/**
 * Wraps a bare body passed to `OpenApiRequestValidator::validate()` or
 * `OpenApiResponseValidator::validate()` in the `DecodedBody` v3 requires:
 * a literal `null` → `absent()`, any other literal → `present()`, anything
 * else → `fromLegacy()`, which evaluates the expression once and keeps an
 * envelope it already holds.
 *
 * @internal Applied through {@see GessoSetList::V3}; the class name is not a contract.
 */
final class DecodedBodyArgumentRector extends AbstractRector
{
    private const string DECODED_BODY = 'Studio\Gesso\DecodedBody';

    /** validator => [body parameter name, its position] */
    private const array BODY_PARAMETERS = [
        'Studio\Gesso\OpenApiRequestValidator' => ['requestBody', 5],
        'Studio\Gesso\OpenApiResponseValidator' => ['responseBody', 4],
    ];

    public function getNodeTypes(): array
    {
        return [MethodCall::class, NullsafeMethodCall::class];
    }

    /**
     * @param MethodCall|NullsafeMethodCall $node
     */
    public function refactor(Node $node): ?Node
    {
        if (!$this->isName($node->name, 'validate') || $node->isFirstClassCallable()) {
            return null;
        }

        foreach (self::BODY_PARAMETERS as $validator => [$name, $position]) {
            if (!$this->isObjectType($node->var, new ObjectType($validator))) {
                continue;
            }
            foreach ($node->getArgs() as $index => $arg) {
                // A spread may hold the body; only a named argument can follow it.
                if ($arg->unpack || ($arg->name === null ? $index !== $position : $arg->name->toString() !== $name)) {
                    continue;
                }
                // Not isObjectType(): a `?DecodedBody` still needs its null converted.
                if ((new ObjectType(self::DECODED_BODY))->isSuperTypeOf($this->getType($arg->value))->yes()) {
                    return null;
                }
                $arg->value = $this->envelope($arg->value);

                return $node;
            }
        }

        return null;
    }

    private function envelope(Expr $body): StaticCall
    {
        $isConstant = $body instanceof ConstFetch;
        if ($isConstant && $body->name->toLowerString() === 'null') {
            return new StaticCall(new FullyQualified(self::DECODED_BODY), 'absent');
        }
        $isLiteral = $body instanceof Scalar || $body instanceof Array_ ||
            $isConstant && ($body->name->toLowerString() === 'true' || $body->name->toLowerString() === 'false');

        return new StaticCall(new FullyQualified(self::DECODED_BODY), $isLiteral ? 'present' : 'fromLegacy', [new Arg($body)]);
    }
}
