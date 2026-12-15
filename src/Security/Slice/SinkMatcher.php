<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

use Magekwik\FitCheck\Security\Php\ClassInfo;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

/** Applies the sink catalogue's matchers to one method body. */
final class SinkMatcher
{
    public function __construct(private readonly SinkCatalogue $catalogue) {}

    /**
     * @param list<string> $lines the file's lines, for the code column
     *
     * @return list<SinkHit>
     */
    public function match(ClassInfo $class, ClassMethod $method, TypeResolver $types, array $lines): array
    {
        $hits = [];
        $via = $class->name . '::' . $method->name->toString();
        $nodes = (new NodeFinder())->find($method->stmts ?? [], static fn(Node $n): bool => true);
        foreach ($this->catalogue->rules as $rule) {
            foreach ($rule->matchers as $matcher) {
                foreach ($nodes as $node) {
                    $label = $this->matches($matcher, $node, $class, $types);
                    if ($label === null) {
                        continue;
                    }
                    $line = $node->getStartLine();
                    $key = $rule->id . ':' . $line;
                    $hits[$key] ??= new SinkHit($rule->id, $class->file, $line, trim($lines[$line - 1] ?? ''), $via, $label);
                }
            }
        }
        ksort($hits);

        return array_values($hits);
    }

    /**
     * @param array<string, mixed> $m
     *
     * @return string|null what matched, or null
     */
    private function matches(array $m, Node $node, ClassInfo $class, TypeResolver $types): ?string
    {
        $classCalls = self::strings($m['unless_class_calls'] ?? null);
        if ($classCalls !== [] && $class->calls(...$classCalls)) {
            return null;
        }
        if (isset($m['function']) && $node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = strtolower($node->name->getLast());
            if (in_array($name, array_map('strtolower', self::strings($m['function'])), true) && $this->args($m, self::argList($node->getArgs()))) {
                return $name . '()';
            }
        }
        if (isset($m['method']) && ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall) && $node->name instanceof Node\Identifier) {
            $name = $node->name->toString();
            if (!in_array(strtolower($name), array_map('strtolower', self::strings($m['method'])), true) || !$this->args($m, self::argList($node->getArgs()))) {
                return null;
            }
            $receiver = $node instanceof Expr\StaticCall
                ? ($node->class instanceof Node\Name ? [$node->class->toString()] : [])
                : $types->describe($node->var);
            $pattern = is_string($m['receiver'] ?? null) ? $m['receiver'] : null;
            if ($pattern !== null && array_filter($receiver, static fn(string $r): bool => preg_match('#' . str_replace('#', '\#', $pattern) . '#', $r) === 1) === []) {
                return null;
            }

            return ($receiver === [] ? '' : $receiver[0] . '->') . $name . '()';
        }
        if (isset($m['new']) && $node instanceof Expr\New_ && $node->class instanceof Node\Name && is_string($m['new'])
            && preg_match('#' . str_replace('#', '\#', $m['new']) . '#', $node->class->toString()) === 1 && $this->args($m, self::argList($node->getArgs()))) {
            return 'new ' . $node->class->toString();
        }
        if (($m['dynamic_new'] ?? false) === true && $node instanceof Expr\New_ && $node->class instanceof Expr) {
            return 'new $variable';
        }
        if (($m['include'] ?? false) === true && $node instanceof Expr\Include_ && (($m['args'] ?? 'any') === 'any' || !self::isLiteral($node->expr))) {
            return 'include/require';
        }
        if (($m['shell'] ?? false) === true && $node instanceof Expr\ShellExec) {
            return 'backticks';
        }
        if (is_string($m['literal'] ?? null) && $node instanceof Node\Scalar\String_
            && preg_match('#' . str_replace('#', '\#', $m['literal']) . '#', $node->value) === 1) {
            return sprintf('"%s"', $node->value);
        }

        return null;
    }

    /**
     * @param array<string, mixed> $m
     * @param list<Node\Arg> $args
     */
    private function args(array $m, array $args): bool
    {
        $calls = array_map('strtolower', self::strings($m['arg_calls'] ?? null));
        if ($calls !== []) {
            foreach ($args as $arg) {
                $found = (new NodeFinder())->findFirst($arg, static fn(Node $n): bool => ($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall)
                    && $n->name instanceof Node\Identifier && in_array($n->name->toLowerString(), $calls, true));
                if ($found !== null) {
                    return true;
                }
            }

            return false;
        }

        return match ($m['args'] ?? 'any') {
            'nonliteral' => array_filter($args, static fn(Node\Arg $a): bool => !self::isLiteral($a->value)) !== [],
            'concat' => array_filter($args, static fn(Node\Arg $a): bool => self::isBuilt($a->value)) !== [],
            default => true,
        };
    }

    /**
     * @param array<Node\Arg|Node\VariadicPlaceholder> $args
     *
     * @return list<Node\Arg>
     */
    private static function argList(array $args): array
    {
        return array_values(array_filter($args, static fn($a): bool => $a instanceof Node\Arg));
    }

    private static function isLiteral(Expr $expr): bool
    {
        return $expr instanceof Node\Scalar\String_ || $expr instanceof Node\Scalar\Int_ || $expr instanceof Node\Scalar\Float_
            || $expr instanceof Expr\ConstFetch || $expr instanceof Expr\ClassConstFetch
            || ($expr instanceof Expr\Array_ && array_filter($expr->items, static fn($i): bool => !self::isLiteral($i->value)) === []);
    }

    /** Built from parts: ".", "$x" interpolation, sprintf()/implode(). */
    private static function isBuilt(Expr $expr): bool
    {
        return (new NodeFinder())->findFirst($expr, static fn(Node $n): bool => $n instanceof Expr\BinaryOp\Concat
            || $n instanceof Node\Scalar\InterpolatedString
            || ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name && in_array(strtolower($n->name->getLast()), ['sprintf', 'vsprintf', 'implode', 'str_replace'], true))) !== null;
    }

    /**
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        if (is_string($value)) {
            return [$value];
        }

        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
