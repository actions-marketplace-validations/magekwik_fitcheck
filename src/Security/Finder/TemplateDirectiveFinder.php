<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * Calls into the CMS or email template filter in custom and private modules. Whether the input
 * comes from a request, and so which entry point's level applies, is decided in stage 3; until
 * then the level is unknown.
 */
final class TemplateDirectiveFinder implements FinderInterface
{
    private const FILTER_TYPES = '/(Cms\\\\Model\\\\Template\\\\Filter(Provider)?|Email\\\\Model\\\\Template\\\\Filter|Framework\\\\Filter\\\\Template|Widget\\\\Model\\\\Template\\\\Filter)$/';

    public function find(MapContext $context): array
    {
        $out = [];
        foreach ($context->modules() as $module) {
            if (!Origin::isAudited($module->origin) || $module->path === null) {
                continue;
            }
            foreach ($context->files->find($module->path, '.php', 10) as $file) {
                if (preg_match('#/(Test|Tests|tests)/#', $file) === 1) {
                    continue;
                }
                $code = $context->files->read($file);
                if ($code === null || !str_contains($code, 'filter(') || preg_match('/Template\\\\Filter|FilterProvider|getPageFilter|getBlockFilter|Filter\\\\Template/', $code) !== 1) {
                    continue;
                }
                foreach ($context->classes->parseFile($file) as $class) {
                    $usesFilter = $class->refersTo(self::FILTER_TYPES) || $class->calls('getPageFilter', 'getBlockFilter');
                    if (!$usesFilter) {
                        continue;
                    }
                    foreach ($class->methods as $method) {
                        $calls = (new NodeFinder())->find($method, static fn(Node $n): bool => $n instanceof Node\Expr\MethodCall && $n->name instanceof Node\Identifier && $n->name->toLowerString() === 'filter');
                        foreach ($calls as $call) {
                            $out[] = new EntryPoint(
                                EntryPoint::TEMPLATE_DIRECTIVE,
                                sprintf('%s::%s()', $class->name, $method->name->toString()),
                                null,
                                AuthLevel::UNKNOWN,
                                'takes the level of whatever calls it (linked in stage 3)',
                                $module->label(),
                                $module->origin,
                                $class->name,
                                $method->name->toString(),
                                $file,
                                $call->getStartLine(),
                                true,
                            );
                        }
                    }
                }
            }
        }

        return $out;
    }
}
