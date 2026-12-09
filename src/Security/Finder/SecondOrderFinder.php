<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Inventory\Module;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Xml;

/**
 * Cron jobs and queue consumers in custom and private modules. They run later on data a guest
 * may have written, so they are listed as second-order candidates. Which tables they read is
 * decided by the slicer (stage 3), so they are not in the headline anonymous count.
 */
final class SecondOrderFinder implements FinderInterface
{
    public function find(MapContext $context): array
    {
        $out = [];
        foreach ($context->modules() as $module) {
            if (!Origin::isAudited($module->origin)) {
                continue;
            }
            $file = $module->path . '/etc/crontab.xml';
            $doc = Xml::load($context->files->read($file));
            foreach ($doc === null ? [] : Xml::all($doc, 'job') as $job) {
                $instance = Xml::className(Xml::attr($job, 'instance'));
                $method = Xml::attr($job, 'method') ?? 'execute';
                $out[] = $this->entry($context, EntryPoint::CRON, 'cron ' . (Xml::attr($job, 'name') ?? '(unnamed)'), $module, $instance, $method, $file, $job->getLineNo());
            }
            $file = $module->path . '/etc/queue_consumer.xml';
            $doc = Xml::load($context->files->read($file));
            foreach ($doc === null ? [] : Xml::all($doc, 'consumer') as $consumer) {
                $handler = Xml::attr($consumer, 'handler');
                [$class, $method] = $handler !== null && str_contains($handler, '::') ? explode('::', $handler, 2) : [Xml::attr($consumer, 'consumerInstance'), 'process'];
                $out[] = $this->entry($context, EntryPoint::CONSUMER, 'consumer ' . (Xml::attr($consumer, 'name') ?? '(unnamed)'), $module, Xml::className($class), is_string($method) && $method !== '' ? $method : 'process', $file, $consumer->getLineNo());
            }
        }

        return $out;
    }

    private function entry(MapContext $context, string $type, string $route, Module $module, ?string $class, string $method, string $file, int $line): EntryPoint
    {
        $handler = $class === null ? null : Handler::resolve($context, $class, $method, 'crontab');
        $entry = new EntryPoint(
            $type,
            $route,
            null,
            AuthLevel::ANONYMOUS,
            'second order: may read rows written by guest requests (tables checked in stage 3)',
            $module->label(),
            $module->origin,
            $handler?->class,
            $method,
            $handler->file ?? $file,
            $handler?->resolved === true ? $handler->line : $line,
            $handler->resolved ?? false,
            $handler === null ? 'no handler class in the config' : $handler->reason,
            ['second_order'],
            ['declared_in' => $file . ':' . $line],
        );

        return $entry;
    }
}
