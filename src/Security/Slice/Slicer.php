<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Finder\MapContext;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Php\ClassInfo;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

/**
 * Stage 3. For each custom or private entry point an anonymous or customer request can reach,
 * walk the static call graph from the handler (depth limited, custom and private code only) and
 * keep the methods on the paths to a sink. Deterministic: no model, no network.
 */
final class Slicer
{
    public const DEFAULT_DEPTH = 6;

    private const SOURCE_CALLS = ['getparam', 'getparams', 'getpost', 'getpostvalue', 'getcontent', 'getfiles', 'getheader', 'getcookie', 'getquery', 'getserver', 'getbodyparams', 'getrequestdata'];

    private const SUPERGLOBALS = ['_GET', '_POST', '_REQUEST', '_FILES', '_COOKIE', '_SERVER'];

    private const MAX_METHOD_LINES = 200;

    private const MAX_SLICE_CHARS = 60000;

    private readonly SinkMatcher $matcher;

    private readonly PropertyTypes $properties;

    /** @var array<string, list<string>> */
    private array $fileLines = [];

    public function __construct(
        private readonly MapContext $context,
        private readonly SinkCatalogue $catalogue,
        private readonly int $depth = self::DEFAULT_DEPTH,
    ) {
        $this->matcher = new SinkMatcher($catalogue);
        $this->properties = new PropertyTypes($context);
    }

    /**
     * @param list<EntryPoint> $entries
     */
    public function slice(array $entries): SliceSet
    {
        $slices = [];
        $noSink = [];
        $skipped = [];
        $covered = [];
        // Template filter call sites go last: one already inside a request's slice is not audited twice.
        usort($entries, static fn(EntryPoint $a, EntryPoint $b): int => ($a->type === EntryPoint::TEMPLATE_DIRECTIVE) <=> ($b->type === EntryPoint::TEMPLATE_DIRECTIVE));
        foreach ($entries as $entry) {
            if ($entry->type === EntryPoint::TEMPLATE_DIRECTIVE && isset($covered[strtolower($entry->handler())])) {
                continue;
            }
            if (!Origin::isAudited($entry->origin) || $entry->auth === AuthLevel::ADMIN) {
                continue;
            }
            if (!$entry->resolved || $entry->handlerClass === null || $entry->handlerMethod === null) {
                $skipped[] = ['entry' => $entry, 'reason' => $entry->unresolvedReason ?? 'no handler class and method'];
                continue;
            }
            $slice = $this->sliceOne($entry);
            if ($slice === null) {
                $skipped[] = ['entry' => $entry, 'reason' => sprintf('%s is not in the project files', $entry->handler())];
            } elseif ($slice->sinks === []) {
                $noSink[] = $entry;
            } else {
                $slices[] = $slice;
                foreach ($slice->excerpts as $excerpt) {
                    $covered[strtolower($excerpt['class'] . '::' . $excerpt['method'])] = true;
                }
            }
        }

        return new SliceSet($slices, $noSink, $skipped, $this->catalogue->version, $this->depth);
    }

    public function sliceOne(EntryPoint $entry): ?Slice
    {
        $start = $this->context->classes->findMethod((string) $entry->handlerClass, (string) $entry->handlerMethod);
        if ($start === null) {
            return null;
        }
        // Breadth first, so each method is reached by its shortest path.
        $queue = [[$start, (string) $entry->handlerMethod, 0, null]];
        $nodes = [];
        $hits = [];
        $sources = [];
        while ($queue !== []) {
            [$class, $methodName, $depth, $parent] = array_shift($queue);
            $key = strtolower($class->name . '::' . $methodName);
            if (isset($nodes[$key])) {
                continue;
            }
            $method = $class->method($methodName);
            if ($method === null) {
                continue;
            }
            $nodes[$key] = ['class' => $class, 'method' => $method, 'depth' => $depth, 'parent' => $parent];
            $lines = $this->lines($class->file);
            $types = new TypeResolver($this->context, $class, $method, $this->properties);
            foreach ($this->matcher->match($class, $method, $types, $lines) as $hit) {
                $hits[] = ['hit' => $hit, 'node' => $key];
            }
            foreach ($this->sources($method, $lines, $class->file) as $source) {
                $sources[$source['file'] . ':' . $source['line']] = $source;
            }
            if ($depth >= $this->depth) {
                continue;
            }
            foreach ($this->callees($class, $method, $types) as [$owner, $calleeName]) {
                $queue[] = [$owner, $calleeName, $depth + 1, $key];
            }
        }

        // Keep only the methods on a path from the handler to a sink.
        $keep = [];
        foreach ($hits as $hit) {
            for ($key = $hit['node'], $guard = 0; $key !== null && $guard < 50; ++$guard) {
                $keep[$key] = true;
                $key = $nodes[$key]['parent'];
            }
        }
        $excerpts = [];
        $chars = 0;
        $truncated = false;
        $ordered = array_filter($nodes, static fn(string $k): bool => isset($keep[$k]), ARRAY_FILTER_USE_KEY);
        uasort($ordered, static fn(array $a, array $b): int => $a['depth'] <=> $b['depth']);
        foreach ($ordered as $node) {
            $excerpt = $this->excerpt($node['class'], $node['method'], $node['depth']);
            if ($chars + strlen($excerpt['code']) > self::MAX_SLICE_CHARS) {
                $truncated = true;
                break;
            }
            $chars += strlen($excerpt['code']);
            $truncated = $truncated || str_contains($excerpt['code'], '[lines cut]');
            $excerpts[] = $excerpt;
        }
        $kept = array_column($excerpts, 'file');

        return new Slice(
            $entry,
            array_map(static fn(array $h): SinkHit => $h['hit'], $hits),
            array_values(array_filter($sources, static fn(array $s): bool => in_array($s['file'], $kept, true))),
            $excerpts,
            $truncated,
        );
    }

    /**
     * Methods this method calls that live in custom or private code.
     *
     * @return list<array{0: ClassInfo, 1: string}>
     */
    private function callees(ClassInfo $class, ClassMethod $method, TypeResolver $types): array
    {
        $out = [];
        $calls = (new NodeFinder())->find($method->stmts ?? [], static fn(Node $n): bool => $n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall || $n instanceof Expr\StaticCall);
        foreach ($calls as $call) {
            if (!($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall || $call instanceof Expr\StaticCall) || !$call->name instanceof Node\Identifier) {
                continue;
            }
            $name = $call->name->toString();
            if ($call instanceof Expr\StaticCall) {
                if (!$call->class instanceof Node\Name) {
                    continue;
                }
                $target = match (strtolower($call->class->toString())) {
                    'self', 'static' => $class->name,
                    'parent' => $class->parent,
                    default => $call->class->toString(),
                };
            } else {
                $target = $types->typeOf($call->var);
            }
            if ($target === null) {
                continue;
            }
            $resolved = $this->context->di->resolve($target)['class'];
            $owner = $this->context->classes->findMethod($resolved, $name) ?? $this->context->classes->findMethod($target, $name);
            if ($owner === null || !$this->audited($owner->name)) {
                continue;
            }
            $out[] = [$owner, $name];
        }

        return $out;
    }

    private function audited(string $class): bool
    {
        $module = $this->context->moduleOfClass($class);

        return $module !== null && Origin::isAudited($module->origin);
    }

    /**
     * Lines in the method that read attacker input.
     *
     * @param list<string> $lines
     *
     * @return list<array{file: string, line: int, code: string}>
     */
    private function sources(ClassMethod $method, array $lines, string $file): array
    {
        $out = [];
        $found = (new NodeFinder())->find($method->stmts ?? [], static fn(Node $n): bool => (($n instanceof Expr\MethodCall || $n instanceof Expr\NullsafeMethodCall)
            && $n->name instanceof Node\Identifier && in_array($n->name->toLowerString(), self::SOURCE_CALLS, true))
            || ($n instanceof Expr\Variable && is_string($n->name) && in_array($n->name, self::SUPERGLOBALS, true)));
        foreach ($found as $node) {
            $line = $node->getStartLine();
            $out[$line] = ['file' => $file, 'line' => $line, 'code' => trim($lines[$line - 1] ?? '')];
        }

        return array_values($out);
    }

    /**
     * @return array{class: string, method: string, file: string, start: int, end: int, depth: int, code: string}
     */
    private function excerpt(ClassInfo $class, ClassMethod $method, int $depth): array
    {
        $lines = $this->lines($class->file);
        $start = $method->getStartLine();
        $end = $method->getEndLine();
        $numbered = [];
        for ($i = $start; $i <= $end; ++$i) {
            if ($i - $start === self::MAX_METHOD_LINES) {
                $numbered[] = sprintf('%5d| ... [lines cut]', $i);
                break;
            }
            $numbered[] = sprintf('%5d| %s', $i, $lines[$i - 1] ?? '');
        }

        return [
            'class' => $class->name,
            'method' => $method->name->toString(),
            'file' => $class->file,
            'start' => $start,
            'end' => $end,
            'depth' => $depth,
            'code' => implode("\n", $numbered),
        ];
    }

    /**
     * @return list<string>
     */
    private function lines(string $file): array
    {
        return $this->fileLines[$file] ??= explode("\n", $this->context->files->read($file) ?? '');
    }
}
