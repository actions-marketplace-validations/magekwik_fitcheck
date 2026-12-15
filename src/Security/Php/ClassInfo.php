<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Php;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

/** What the mapper needs to know about one parsed class, interface or trait. */
final class ClassInfo
{
    /** @var array<string, true>|null lower-cased names of every method called in the class */
    private ?array $calls = null;

    /** @var array<string, true>|null every fully qualified name referenced in the class */
    private ?array $names = null;

    /**
     * @param list<string> $interfaces
     * @param array<string, ClassMethod> $methods lower-cased name => method
     * @param list<string> $constants
     */
    public function __construct(
        public readonly string $name,
        public readonly string $file,
        public readonly int $line,
        public readonly string $kind,
        public readonly bool $isAbstract,
        public readonly ?string $parent,
        public readonly array $interfaces,
        public readonly array $methods,
        public readonly array $constants,
        public readonly ClassLike $node,
    ) {}

    public function isClass(): bool
    {
        return $this->kind === 'class';
    }

    public function method(string $name): ?ClassMethod
    {
        return $this->methods[strtolower($name)] ?? null;
    }

    public function methodLine(string $name): ?int
    {
        $method = $this->method($name);

        return $method?->getStartLine();
    }

    /** True when the class calls a method with one of these names anywhere in its body. */
    public function calls(string ...$methods): bool
    {
        if ($this->calls === null) {
            $this->calls = [];
            foreach ((new NodeFinder())->find($this->node, static fn(Node $n): bool => $n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall || $n instanceof Node\Expr\StaticCall) as $call) {
                if (($call instanceof Node\Expr\MethodCall || $call instanceof Node\Expr\NullsafeMethodCall || $call instanceof Node\Expr\StaticCall) && $call->name instanceof Node\Identifier) {
                    $this->calls[strtolower($call->name->toString())] = true;
                }
            }
        }
        foreach ($methods as $method) {
            if (isset($this->calls[strtolower($method)])) {
                return true;
            }
        }

        return false;
    }

    /** True when the class refers to a fully qualified name matching the pattern (types, new, static calls, catch). */
    public function refersTo(string $pattern): bool
    {
        if ($this->names === null) {
            $this->names = [];
            foreach ((new NodeFinder())->findInstanceOf($this->node, Node\Name::class) as $name) {
                $this->names[$name->toString()] = true;
            }
        }
        foreach (array_keys($this->names) as $name) {
            if (preg_match($pattern, (string) $name) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * True when the class stops logged-out visitors: an "if" on authenticate() (the customer session
     * redirect to login), or an "if (!...isLoggedIn())" whose body returns, throws or redirects.
     * Merely calling isLoggedIn() for a branch is not a gate, and neither is authenticate() with its
     * result ignored: it only sets a redirect and returns false, and the action goes on.
     */
    public function gatesOnCustomerLogin(): bool
    {
        $finder = new NodeFinder();
        $isAuthenticate = static fn(Node $n): bool => $n instanceof Node\Expr\MethodCall && $n->name instanceof Node\Identifier && $n->name->toLowerString() === 'authenticate';
        foreach ($finder->findInstanceOf($this->node, Node\Stmt\If_::class) as $if) {
            if ($finder->findFirst([$if->cond], $isAuthenticate) !== null) {
                return true;
            }
        }
        foreach ($finder->findInstanceOf($this->node, Node\Stmt\If_::class) as $if) {
            if (!self::isNotLoggedIn($if->cond)) {
                continue;
            }
            $exits = $finder->findFirst($if->stmts, static fn(Node $n): bool => $n instanceof Node\Stmt\Return_ || $n instanceof Node\Expr\Throw_ || $n instanceof Node\Expr\Exit_
                || (($n instanceof Node\Expr\MethodCall) && $n->name instanceof Node\Identifier && in_array($n->name->toLowerString(), ['_redirect', 'setredirect', 'seturl', 'setpath', 'redirect'], true)));
            if ($exits !== null) {
                return true;
            }
        }

        return false;
    }

    private static function isNotLoggedIn(Node\Expr $cond): bool
    {
        $isCall = static fn(Node $n): bool => ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall)
            && $n->name instanceof Node\Identifier && in_array($n->name->toLowerString(), ['isloggedin', 'getcustomerid'], true);
        if ($cond instanceof Node\Expr\BooleanNot) {
            return $isCall($cond->expr);
        }
        if ($cond instanceof Node\Expr\BinaryOp\Identical || $cond instanceof Node\Expr\BinaryOp\Equal) {
            foreach ([[$cond->left, $cond->right], [$cond->right, $cond->left]] as [$a, $b]) {
                if ($isCall($a) && $b instanceof Node\Expr\ConstFetch && in_array($b->name->toLowerString(), ['false', 'null'], true)) {
                    return true;
                }
            }
        }
        if ($cond instanceof Node\Expr\BinaryOp\BooleanOr) {
            return self::isNotLoggedIn($cond->left) || self::isNotLoggedIn($cond->right);
        }

        return false;
    }

    /** True when the method's only statement is "return true;". */
    public function returnsTrueOnly(string $method): bool
    {
        $node = $this->method($method);
        if ($node === null || $node->stmts === null || count($node->stmts) !== 1) {
            return false;
        }
        $stmt = $node->stmts[0];

        return $stmt instanceof Node\Stmt\Return_
            && $stmt->expr instanceof Node\Expr\ConstFetch
            && strtolower($stmt->expr->name->toString()) === 'true';
    }

    /** Raw source between the class's first and last line, for simple text heuristics. */
    public function source(string $fileContent): string
    {
        $lines = explode("\n", $fileContent);

        return implode("\n", array_slice($lines, $this->node->getStartLine() - 1, $this->node->getEndLine() - $this->node->getStartLine() + 1));
    }
}
