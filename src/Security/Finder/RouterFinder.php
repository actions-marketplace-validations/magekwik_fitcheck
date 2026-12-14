<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;

/**
 * Custom routers added to Magento\Framework\App\RouterList in di.xml. A router's match() runs
 * on every storefront request that earlier routers did not claim, so it reads attacker-chosen
 * URLs before any controller does.
 */
final class RouterFinder implements FinderInterface
{
    public function find(MapContext $context): array
    {
        $out = [];
        foreach ($context->di->routers() as $router) {
            if (!Origin::isAudited($router['module']->origin) || in_array($router['area'], ['adminhtml', 'crontab'], true)) {
                continue;
            }
            $handler = Handler::resolve($context, $router['class'], 'match', $router['area']);
            $out[] = new EntryPoint(
                EntryPoint::ROUTER,
                'router ' . $router['name'],
                'ANY',
                AuthLevel::ANONYMOUS,
                'routers run before any controller, for every visitor',
                $router['module']->label(),
                $router['module']->origin,
                $handler->class,
                'match',
                $handler->file ?? $router['file'],
                $handler->resolved ? $handler->line : $router['line'],
                $handler->resolved,
                $handler->reason,
                [],
                ['declared_in' => $router['file'] . ':' . $router['line']],
            );
        }

        return $out;
    }
}
