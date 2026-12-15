<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Php;

use Magekwik\FitCheck\Security\Inventory\Module;
use Magekwik\FitCheck\Security\ProjectFiles;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;

/**
 * Finds and parses classes on demand through each module's PSR-4 prefixes. Classes outside the
 * project (for example core classes when vendor/ is not installed) are simply unknown.
 */
final class ClassIndex
{
    /** @var array<string, string> namespace prefix => directory, longest first */
    private array $prefixes = [];

    /** @var array<string, ClassInfo|null> */
    private array $classes = [];

    /** @var array<string, list<ClassInfo>> */
    private array $files = [];

    /** @var list<string> files that did not parse */
    private array $parseErrors = [];

    /**
     * @param list<Module> $modules
     * @param array<string, string> $libraries extra PSR-4 prefixes (framework packages)
     */
    public function __construct(private readonly ProjectFiles $project, array $modules, array $libraries = [])
    {
        foreach ($libraries as $prefix => $dir) {
            $this->prefixes[ltrim($prefix, '\\')] = $dir;
        }
        foreach ($modules as $module) {
            foreach ($module->psr4 as $prefix => $dir) {
                $this->prefixes[ltrim($prefix, '\\')] = $dir;
            }
        }
        uksort($this->prefixes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
    }

    public function get(string $class): ?ClassInfo
    {
        $class = ltrim($class, '\\');
        $key = strtolower($class);
        if (array_key_exists($key, $this->classes)) {
            return $this->classes[$key];
        }
        $this->classes[$key] = null;
        foreach ($this->prefixes as $prefix => $dir) {
            if (stripos($class, $prefix) === 0) {
                $file = $dir . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                foreach ($this->parseFile($file) as $info) {
                    if (strtolower($info->name) === $key) {
                        return $this->classes[$key] = $info;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return list<ClassInfo>
     */
    public function parseFile(string $file): array
    {
        if (isset($this->files[$file])) {
            return $this->files[$file];
        }
        $this->files[$file] = [];
        $code = $this->project->read($file);
        if ($code === null) {
            return [];
        }
        $stmts = Parser::parse($code);
        if ($stmts === null) {
            $this->parseErrors[] = $file;

            return [];
        }
        $out = [];
        foreach ((new NodeFinder())->findInstanceOf($stmts, ClassLike::class) as $node) {
            if ($node->namespacedName === null) {
                continue;
            }
            $methods = [];
            foreach ($node->getMethods() as $method) {
                $methods[$method->name->toLowerString()] = $method;
            }
            $constants = [];
            foreach ($node->getConstants() as $group) {
                foreach ($group->consts as $const) {
                    $constants[] = $const->name->toString();
                }
            }
            $info = new ClassInfo(
                $node->namespacedName->toString(),
                $file,
                $node->getStartLine(),
                match (true) {
                    $node instanceof Interface_ => 'interface',
                    $node instanceof Trait_ => 'trait',
                    $node instanceof Class_ => 'class',
                    default => 'other',
                },
                $node instanceof Class_ && $node->isAbstract(),
                $node instanceof Class_ && $node->extends !== null ? $node->extends->toString() : null,
                array_values($node instanceof Class_
                    ? array_map(static fn($n): string => $n->toString(), $node->implements)
                    : ($node instanceof Interface_ ? array_map(static fn($n): string => $n->toString(), $node->extends) : [])),
                $methods,
                $constants,
                $node,
            );
            $out[] = $info;
            $this->classes[strtolower($info->name)] = $info;
        }

        return $this->files[$file] = $out;
    }

    /**
     * Every parent class and interface name, as far as the index can follow them. Names that
     * cannot be loaded are still listed, so a known core base class is recognised without its source.
     *
     * @return list<string>
     */
    public function ancestors(string $class): array
    {
        $out = [];
        $queue = [$class];
        $seen = [];
        while ($queue !== [] && count($seen) < 50) {
            $current = array_shift($queue);
            $key = strtolower($current);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            if ($current !== $class) {
                $out[] = $current;
            }
            $info = $this->get($current);
            if ($info === null) {
                continue;
            }
            if ($info->parent !== null) {
                $queue[] = $info->parent;
            }
            foreach ($info->interfaces as $interface) {
                $queue[] = $interface;
            }
        }

        return $out;
    }

    public function isA(string $class, string $target): bool
    {
        if (strcasecmp($class, $target) === 0) {
            return true;
        }
        foreach ($this->ancestors($class) as $ancestor) {
            if (strcasecmp($ancestor, $target) === 0) {
                return true;
            }
        }

        return false;
    }

    /** The method as defined on the class or its nearest known parent. */
    public function findMethod(string $class, string $method): ?ClassInfo
    {
        $current = $this->get($class);
        $depth = 0;
        while ($current !== null && $depth++ < 20) {
            if ($current->method($method) instanceof ClassMethod) {
                return $current;
            }
            $current = $current->parent === null ? null : $this->get($current->parent);
        }

        return null;
    }

    /**
     * True when the class or a known parent defines the constant. Parents whose name starts with
     * one of $stopAt are not looked at (for example a framework base class that sets a default).
     *
     * @param list<string> $stopAt namespace prefixes
     */
    public function hasConstant(string $class, string $constant, array $stopAt = []): bool
    {
        $current = $this->get($class);
        $depth = 0;
        while ($current !== null && $depth++ < 20) {
            foreach ($stopAt as $prefix) {
                if (stripos($current->name, $prefix) === 0) {
                    return false;
                }
            }
            if (in_array($constant, $current->constants, true)) {
                return true;
            }
            $current = $current->parent === null ? null : $this->get($current->parent);
        }

        return false;
    }

    /** @return list<string> */
    public function parseErrors(): array
    {
        return $this->parseErrors;
    }
}
