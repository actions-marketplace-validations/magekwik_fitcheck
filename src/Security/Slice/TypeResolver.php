<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

use Magekwik\FitCheck\Security\Finder\MapContext;
use Magekwik\FitCheck\Security\Php\ClassInfo;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

/**
 * Best-effort static types for receivers inside one method: $this, typed properties (declared,
 * promoted or assigned from typed constructor parameters), typed parameters, local variables,
 * new, Magento factories (FooFactory::create() builds Foo) and declared return types.
 */
final class TypeResolver
{
    /** @var array<string, Expr> */
    private array $locals = [];

    /** @var array<string, string> */
    private array $params = [];

    public function __construct(
        private readonly MapContext $context,
        private readonly ClassInfo $class,
        ClassMethod $method,
        private readonly PropertyTypes $properties,
    ) {
        foreach ($method->params as $param) {
            if ($param->var instanceof Expr\Variable && is_string($param->var->name) && $param->type instanceof Node\Name) {
                $this->params[$param->var->name] = $param->type->toString();
            }
        }
        foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\Variable && is_string($assign->var->name)) {
                $this->locals[$assign->var->name] ??= $assign->expr;
            }
        }
    }

    /** Declared type of an expression, or null when it cannot be told. */
    public function typeOf(Expr $expr, int $depth = 0): ?string
    {
        if ($depth > 6) {
            return null;
        }

        return match (true) {
            $expr instanceof Expr\Variable => $this->variable($expr, $depth),
            $expr instanceof Expr\PropertyFetch, $expr instanceof Expr\NullsafePropertyFetch => $this->property($expr),
            $expr instanceof Expr\New_ => $expr->class instanceof Node\Name ? $this->name($expr->class) : null,
            $expr instanceof Expr\MethodCall, $expr instanceof Expr\NullsafeMethodCall => $this->methodCall($expr, $depth),
            $expr instanceof Expr\StaticCall => $expr->class instanceof Node\Name && $expr->name instanceof Node\Identifier
                ? $this->returnType($this->name($expr->class), $expr->name->toString()) : null,
            $expr instanceof Expr\Assign => $this->typeOf($expr->expr, $depth + 1),
            default => null,
        };
    }

    /**
     * Text the sink catalogue's "receiver" pattern is matched against: the declared type, the
     * class Magento would build for it, and the name of the call the receiver comes from.
     */
    /**
     * @return list<string>
     */
    public function describe(Expr $receiver): array
    {
        $parts = [];
        $type = $this->typeOf($receiver);
        if ($type !== null) {
            $parts[] = $type;
            $resolved = $this->context->di->resolve($type)['class'];
            if ($resolved !== $type) {
                $parts[] = $resolved;
            }
        }
        if (($receiver instanceof Expr\MethodCall || $receiver instanceof Expr\NullsafeMethodCall) && $receiver->name instanceof Node\Identifier) {
            $parts[] = $receiver->name->toString();
        }
        if (($receiver instanceof Expr\PropertyFetch || $receiver instanceof Expr\NullsafePropertyFetch) && $receiver->name instanceof Node\Identifier) {
            $parts[] = '$' . $receiver->name->toString();
        }

        return $parts;
    }

    private function variable(Expr\Variable $var, int $depth): ?string
    {
        if (!is_string($var->name)) {
            return null;
        }
        if ($var->name === 'this') {
            return $this->class->name;
        }
        if (isset($this->params[$var->name])) {
            return $this->params[$var->name];
        }
        $assigned = $this->locals[$var->name] ?? null;

        return $assigned === null ? null : $this->typeOf($assigned, $depth + 1);
    }

    private function property(Expr\PropertyFetch|Expr\NullsafePropertyFetch $fetch): ?string
    {
        if (!$fetch->var instanceof Expr\Variable || $fetch->var->name !== 'this' || !$fetch->name instanceof Node\Identifier) {
            return null;
        }

        return $this->properties->of($this->class->name)[$fetch->name->toString()] ?? null;
    }

    private function methodCall(Expr\MethodCall|Expr\NullsafeMethodCall $call, int $depth): ?string
    {
        if (!$call->name instanceof Node\Identifier) {
            return null;
        }
        $receiver = $this->typeOf($call->var, $depth + 1);
        if ($receiver === null) {
            return null;
        }
        $method = $call->name->toString();
        if (strcasecmp($method, 'create') === 0 && str_ends_with($receiver, 'Factory')) {
            return substr($receiver, 0, -strlen('Factory'));
        }

        return $this->returnType($receiver, $method);
    }

    private function returnType(string $class, string $method): ?string
    {
        $resolved = $this->context->di->resolve($class)['class'];
        foreach ([$resolved, $class] as $candidate) {
            $owner = $this->context->classes->findMethod($candidate, $method);
            $node = $owner?->method($method);
            if ($owner !== null && $node !== null && $node->returnType instanceof Node\Name) {
                $name = $node->returnType->toString();

                return in_array(strtolower($name), ['self', 'static'], true) ? $owner->name : $name;
            }
        }

        return null;
    }

    private function name(Node\Name $name): string
    {
        $text = $name->toString();
        if (in_array(strtolower($text), ['self', 'static'], true)) {
            return $this->class->name;
        }
        if (strtolower($text) === 'parent') {
            return $this->class->parent ?? $this->class->name;
        }

        return $text;
    }
}
