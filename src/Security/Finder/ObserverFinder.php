<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Xml;

/** Observers in custom and private modules on events a guest request fires (data/security/guest-events.json). */
final class ObserverFinder implements FinderInterface
{
    private const AREAS = ['', 'frontend/', 'webapi_rest/', 'graphql/'];

    public function find(MapContext $context): array
    {
        $out = [];
        foreach ($context->modules() as $module) {
            if (!Origin::isAudited($module->origin)) {
                continue;
            }
            foreach (self::AREAS as $area) {
                $file = $module->path . '/etc/' . $area . 'events.xml';
                $doc = Xml::load($context->files->read($file));
                if ($doc === null) {
                    continue;
                }
                foreach (Xml::all($doc, 'event') as $event) {
                    $name = Xml::attr($event, 'name');
                    if ($name === null || !$this->isGuestEvent($name, $context->guestEvents)) {
                        continue;
                    }
                    foreach (Xml::children($event, 'observer') as $observer) {
                        $instance = Xml::className(Xml::attr($observer, 'instance'));
                        if ($instance === null || Xml::attr($observer, 'disabled') === 'true') {
                            continue;
                        }
                        $handler = Handler::resolve($context, $instance, 'execute', $area === '' ? 'global' : rtrim($area, '/'));
                        $out[] = new EntryPoint(
                            EntryPoint::OBSERVER,
                            'event ' . $name,
                            null,
                            AuthLevel::ANONYMOUS,
                            'event fires during guest requests',
                            $module->label(),
                            $module->origin,
                            $handler->class,
                            'execute',
                            $handler->file ?? $file,
                            $handler->resolved ? $handler->line : $observer->getLineNo(),
                            $handler->resolved,
                            $handler->reason,
                            [],
                            ['observer' => Xml::attr($observer, 'name'), 'area' => $area === '' ? 'global' : rtrim($area, '/'), 'declared_in' => $file . ':' . $observer->getLineNo()],
                        );
                    }
                }
            }
        }

        return $out;
    }

    /**
     * @param list<string> $patterns
     */
    private function isGuestEvent(string $name, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern === $name || (str_ends_with($pattern, '*') && str_starts_with($name, substr($pattern, 0, -1)))) {
                return true;
            }
        }

        return false;
    }
}
