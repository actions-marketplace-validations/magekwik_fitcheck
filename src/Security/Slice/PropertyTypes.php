<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

use Magekwik\FitCheck\Security\Finder\MapContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;

/** Property types per class: declared, promoted, or assigned from a typed constructor parameter. */
final class PropertyTypes
{
    /** @var array<string, array<string, string>> */
    private array $cache = [];

    public function __construct(private readonly MapContext $context) {}

    /**
     * @return array<string, string>
     */
    public function of(string $class): array
    {
        $key = strtolower($class);
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }
        $this->cache[$key] = [];
        $info = $this->context->classes->get($class);
        if ($info === null) {
            return [];
        }
        $types = $info->parent !== null ? $this->of($info->parent) : [];
        foreach ($info->node->getProperties() as $property) {
            if ($property->type instanceof Node\Name) {
                foreach ($property->props as $prop) {
                    $types[$prop->name->toString()] = $property->type->toString();
                }
            }
        }
        $constructor = $info->method('__construct');
        if ($constructor !== null) {
            $paramTypes = [];
            foreach ($constructor->params as $param) {
                if (!$param->var instanceof Expr\Variable || !is_string($param->var->name) || !$param->type instanceof Node\Name) {
                    continue;
                }
                $paramTypes[$param->var->name] = $param->type->toString();
                if ($param->flags !== 0) {
                    $types[$param->var->name] = $param->type->toString();
                }
            }
            foreach ((new NodeFinder())->findInstanceOf($constructor->stmts ?? [], Expr\Assign::class) as $assign) {
                if ($assign->var instanceof Expr\PropertyFetch && $assign->var->var instanceof Expr\Variable && $assign->var->var->name === 'this'
                    && $assign->var->name instanceof Node\Identifier && $assign->expr instanceof Expr\Variable && is_string($assign->expr->name)
                    && isset($paramTypes[$assign->expr->name])) {
                    $types[$assign->var->name->toString()] ??= $paramTypes[$assign->expr->name];
                }
            }
        }

        return $this->cache[$key] = $types;
    }
}
