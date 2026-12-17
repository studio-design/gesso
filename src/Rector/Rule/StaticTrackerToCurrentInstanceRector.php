<?php

declare(strict_types=1);

namespace Studio\Gesso\Rector\Rule;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Attribute;
use PhpParser\Node\Const_;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\CallLike;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Param;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Reflection\ParametersAcceptorSelector;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeUtils;
use Rector\PHPStan\ScopeFetcher;
use Rector\Rector\AbstractRector;
use Rector\Reflection\ReflectionResolver;
use Studio\Gesso\Rector\GessoSetList;

use function count;
use function explode;
use function getenv;
use function ltrim;
use function preg_match;
use function sprintf;
use function strtolower;

/**
 * Moves the static `OpenApiCoverageTracker` methods v3 removed onto the
 * instance: `OpenApiCoverageTracker::recordRequest(...$args)` →
 * `OpenApiCoverageTracker::current()->recordRequestOn(...$args)`.
 *
 * A callable to one of them becomes an arrow function, so the tracker is still
 * looked up when the callable runs. A first-class callable is always one. An
 * array or string only looks like one, so it is rewritten where the code says
 * it is a callable: called directly, assigned, passed to a parameter or
 * returned from a function that declares `callable` or `Closure`.
 *
 * Every other match is left as written and printed with its file and line:
 * above all a constant expression, which cannot hold a closure on PHP 8.3.
 *
 * @internal Applied through {@see GessoSetList::V3}; the class name is not a contract.
 */
final class StaticTrackerToCurrentInstanceRector extends AbstractRector
{
    private const string TRACKER = 'Studio\Gesso\Coverage\OpenApiCoverageTracker';

    /** Lower-cased v2 static method => v3 instance method. */
    private const array METHODS = [
        'recordrequest' => 'recordRequestOn',
        'recordresponse' => 'recordResponseOn',
        'getcovered' => 'getCoveredOn',
        'computecoverage' => 'computeCoverageOn',
        'hasanycoverage' => 'hasAnyCoverageOn',
    ];

    /** Set by config/gesso-v3.php when stdout carries a machine-readable report. */
    private const string SILENT_ENV = 'GESSO_RECTOR_SILENT';

    // Node attributes: set on a parent's visit, read when the child is visited.
    private const string IS_CALLABLE = 'gesso_is_callable';
    private const string IN_CONSTANT_EXPRESSION = 'gesso_in_constant_expression';
    private const string REPORTED = 'gesso_reported';

    public function __construct(private readonly ReflectionResolver $reflectionResolver) {}

    public function getNodeTypes(): array
    {
        return [
            Param::class,
            PropertyItem::class,
            Const_::class,
            Attribute::class,
            Assign::class,
            Return_::class,
            CallLike::class,
            Array_::class,
            String_::class,
            Concat::class,
        ];
    }

    public function refactor(Node $node): ?Node
    {
        match (true) {
            $node instanceof Param, $node instanceof PropertyItem => $this->markConstantExpression($node->default),
            $node instanceof Const_ => $this->markConstantExpression($node->value),
            $node instanceof Attribute => $this->markConstantExpression(...$node->args),
            $node instanceof Assign => $this->markAssigned($node),
            $node instanceof Return_ => $this->markReturned($node),
            $node instanceof CallLike => $this->markCalled($node),
            default => null,
        };

        if ($node instanceof StaticCall && !$node->isFirstClassCallable()) {
            $method = $this->isName($node->class, self::TRACKER) ? $this->replacement($node->name) : null;

            // Keep the Name node the user wrote, so an imported short name stays short.
            return $method === null ? null : new MethodCall(new StaticCall($node->class, 'current'), $method, $node->args);
        }

        $callable = $this->matchCallable($node);
        if ($callable === null) {
            return null;
        }
        if ($node->getAttribute(self::IN_CONSTANT_EXPRESSION) === true ||
            !$node instanceof StaticCall && $node->getAttribute(self::IS_CALLABLE) !== true) {
            $this->report($node, $callable[1]);

            return null;
        }

        return new ArrowFunction([
            'static' => true,
            'params' => [new Param(new Variable('args'), type: new Identifier('mixed'), variadic: true)],
            'expr' => new MethodCall(
                new StaticCall($callable[0], 'current'),
                $callable[1],
                [new Arg(new Variable('args'), unpack: true)],
            ),
        ]);
    }

    /**
     * The tracker's class node and the v3 method, when the node is one of the
     * four ways to write a callable to a removed method.
     *
     * @return null|array{Name, string}
     */
    private function matchCallable(Node $node): ?array
    {
        [$class, $method] = match (true) {
            $node instanceof StaticCall => [$node->class, $node->name],
            $node instanceof Array_ => $this->splitArray($node),
            $node instanceof String_ => explode('::', $node->value, 2) + [1 => null],
            // OpenApiCoverageTracker::class . '::recordRequest'
            $node instanceof Concat && $node->right instanceof String_ && preg_match('/^::\w+$/', $node->right->value) === 1 => [
                $node->left,
                ltrim($node->right->value, ':'),
            ],
            default => [null, null],
        };
        $method = $this->replacement($method);
        $class = $this->trackerName($class);

        return $method === null || $class === null ? null : [$class, $method];
    }

    /** @return array{null|Expr, null|Expr} */
    private function splitArray(Array_ $array): array
    {
        if (count($array->items) !== 2) {
            return [null, null];
        }
        foreach ($array->items as $item) {
            if ($item->key !== null || $item->unpack || $item->byRef) {
                return [null, null];
            }
        }

        return [$array->items[0]->value, $array->items[1]->value];
    }

    private function trackerName(null|Node|string $class): ?Name
    {
        if ($class instanceof ClassConstFetch && $this->isName($class->name, 'class')) {
            $class = $class->class;
        }
        if ($class instanceof Name) {
            return $this->isName($class, self::TRACKER) ? $class : null;
        }
        $class = $class instanceof String_ ? $class->value : $class;

        return $class === self::TRACKER || $class === '\\' . self::TRACKER ? new FullyQualified(self::TRACKER) : null;
    }

    private function replacement(null|Node|string $method): ?string
    {
        if ($method instanceof Identifier) {
            $method = $method->toString();
        } elseif ($method instanceof String_) {
            $method = $method->value;
        } elseif ($method instanceof Node) {
            return null;
        }

        return self::METHODS[strtolower((string) $method)] ?? null;
    }

    private function markConstantExpression(?Node ...$nodes): void
    {
        foreach ($nodes as $node) {
            if ($node !== null) {
                $this->traverseNodesWithCallable($node, static function (Node $child): null {
                    $child->setAttribute(self::IN_CONSTANT_EXPRESSION, true);

                    return null;
                });
            }
        }
    }

    /** A variable takes a closure; a property only when its type does. */
    private function markAssigned(Assign $assign): void
    {
        if ($this->matchCallable($assign->expr) !== null &&
            ($assign->var instanceof Variable || !$this->getType($assign->var)->isSuperTypeOf(new ObjectType('Closure'))->no())) {
            $assign->expr->setAttribute(self::IS_CALLABLE, true);
        }
    }

    private function markReturned(Return_ $return): void
    {
        if ($return->expr === null || $this->matchCallable($return->expr) === null) {
            return;
        }
        $scope = ScopeFetcher::fetch($return);
        $function = $scope->getFunction();
        $type = $scope->isInAnonymousFunction() || $function === null
            ? $scope->getAnonymousFunctionReturnType()
            : ParametersAcceptorSelector::combineAcceptors($function->getVariants())->getReturnType();
        if ($type !== null && $this->declaresCallable($type)) {
            $return->expr->setAttribute(self::IS_CALLABLE, true);
        }
    }

    private function markCalled(CallLike $call): void
    {
        if ($call instanceof FuncCall && $call->name instanceof Expr) {
            $call->name->setAttribute(self::IS_CALLABLE, true);
        }
        if ($call->isFirstClassCallable()) {
            return;
        }
        $parameters = null;
        foreach ($call->getArgs() as $index => $arg) {
            if ($arg->unpack || $this->matchCallable($arg->value) === null) {
                continue;
            }
            $function = $this->reflectionResolver->resolveFunctionLikeReflectionFromCall($call);
            if ($function === null) {
                return;
            }
            $parameters ??= ParametersAcceptorSelector::combineAcceptors($function->getVariants())->getParameters();
            foreach ($parameters as $position => $parameter) {
                $isMatch = $arg->name !== null
                    ? $parameter->getName() === $arg->name->toString()
                    : $position === $index || $parameter->isVariadic() && $position < $index;
                if ($isMatch && $this->declaresCallable($parameter->getType())) {
                    $arg->value->setAttribute(self::IS_CALLABLE, true);
                }
            }
        }
    }

    /**
     * `callable`, `Closure`, or a union with one of them. `mixed` does not say,
     * and `callable-string` does not accept the closure.
     */
    private function declaresCallable(Type $type): bool
    {
        foreach (TypeUtils::flattenTypes($type) as $part) {
            if ($part->isCallable()->yes() && !$part->isSuperTypeOf(new ObjectType('Closure'))->no()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rector has no reporting API for a rule that changes nothing: a
     * `RectorWithLineChange` is dropped when the file's diff is empty, and the
     * error handler behind `trigger_error()` does not run in its parallel
     * workers. A worker does share the main process's stdout, which Rector's
     * own WorkerCommand uses for `--debug`, so this prints there.
     */
    private function report(Node $node, string $method): void
    {
        // Rector visits the same node once per pass until the file is stable.
        if ($node->getAttribute(self::REPORTED) === true || getenv(self::SILENT_ENV) === '1') {
            return;
        }
        $node->setAttribute(self::REPORTED, true);
        echo sprintf(
            "Gesso, migrate by hand: %s:%d refers to a static OpenApiCoverageTracker method removed in 3.0. Call OpenApiCoverageTracker::current()->%s() when the callable runs.\n",
            $this->getFile()->getFilePath(),
            $node->getStartLine(),
            $method,
        );
    }
}
