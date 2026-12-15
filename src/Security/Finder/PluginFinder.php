<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Support\Json;

/**
 * Plugins from custom and private modules on a class that an anonymous or customer request
 * reaches: a handler already in the map, or a core handler from data/security/core-surface.json.
 * The plugin inherits the route's auth level. Runs after the route finders.
 */
final class PluginFinder implements FinderInterface
{
    private const AREAS = ['global', 'frontend', 'webapi_rest', 'graphql'];

    public function find(MapContext $context): array
    {
        $targets = $this->targets($context);
        $outputHooks = $this->outputHooks($context);
        $out = [];
        foreach ($context->di->plugins() as $plugin) {
            if (!Origin::isAudited($plugin['module']->origin) || !in_array($plugin['area'], self::AREAS, true)) {
                continue;
            }
            $names = [strtolower($plugin['target']), strtolower($context->di->resolve($plugin['target'], $plugin['area'])['class'])];
            $reached = [];
            foreach (array_unique($names) as $name) {
                foreach ($targets[$name] ?? [] as $target) {
                    $reached[$target['route']] = $target;
                }
                foreach ($context->coreSurface->lookup($name) as $core) {
                    $reached[$core['route']] ??= ['route' => $core['route'], 'auth' => $core['auth'], 'method' => $core['method'], 'entry' => null];
                }
                if ($plugin['area'] !== 'webapi_rest' && $plugin['area'] !== 'graphql') {
                    foreach ($outputHooks[$name] ?? [] as $hook) {
                        $reached[$hook['route']] ??= $hook;
                    }
                }
            }
            if ($reached === []) {
                continue;
            }
            $pluginClass = $context->di->resolve($plugin['plugin'], $plugin['area'])['class'];
            $info = $context->classes->get($pluginClass);
            foreach ($reached as $target) {
                $methods = $this->pluginMethods($info?->methods === null ? [] : array_keys($info->methods), $target['method']);
                if ($info !== null && $methods === []) {
                    continue;
                }
                $method = $methods[0] ?? null;
                $out[] = new EntryPoint(
                    EntryPoint::PLUGIN,
                    $target['route'],
                    null,
                    $target['auth'],
                    sprintf('inherits the level of %s', $target['route']),
                    $plugin['module']->label(),
                    $plugin['module']->origin,
                    $pluginClass,
                    $method === null ? null : $info?->method($method)?->name->toString(),
                    $info->file ?? $plugin['file'],
                    $method === null ? $plugin['line'] : $info?->methodLine($method),
                    $info !== null,
                    $info === null ? sprintf('%s is not in the project files', $pluginClass) : null,
                    [],
                    ['target' => $plugin['target'], 'plugin_name' => $plugin['name'], 'area' => $plugin['area'], 'methods' => $methods, 'declared_in' => $plugin['file'] . ':' . $plugin['line']],
                );
                if ($target['entry'] instanceof EntryPoint && !Origin::isAudited($target['entry']->origin)) {
                    $target['entry']->flag('extended');
                    $by = $target['entry']->extra['extended_by'] ?? [];
                    $by = is_array($by) ? array_values(array_filter($by, 'is_string')) : [];
                    $target['entry']->extra['extended_by'] = array_values(array_unique([...$by, $plugin['module']->label()]));
                }
            }
        }

        return $out;
    }

    /**
     * Core methods that build or send the storefront page (flag-rules.json, output_hooks), by
     * class: a plugin on one runs for every visitor.
     *
     * @return array<string, list<array{route: string, auth: string, method: ?string, entry: ?EntryPoint}>>
     */
    private function outputHooks(MapContext $context): array
    {
        $rule = $context->rule('output_hooks');
        $label = Json::string($rule['route'] ?? null) ?? 'page output';
        $out = [];
        foreach (Json::list($rule['targets'] ?? null) as $target) {
            $target = Json::map($target);
            $class = (string) Json::string($target['class'] ?? null);
            foreach (Json::stringList($target['methods'] ?? null) as $method) {
                $out[strtolower($class)][] = ['route' => sprintf('%s: %s::%s()', $label, $class, $method), 'auth' => AuthLevel::ANONYMOUS, 'method' => $method, 'entry' => null];
            }
        }

        return $out;
    }

    /**
     * Class (lower-cased) => reachable routes, from the entries found so far.
     *
     * @return array<string, list<array{route: string, auth: string, method: ?string, entry: ?EntryPoint}>>
     */
    private function targets(MapContext $context): array
    {
        $out = [];
        foreach ($context->entries as $entry) {
            if (!in_array($entry->auth, [AuthLevel::ANONYMOUS, AuthLevel::CUSTOMER, AuthLevel::UNKNOWN], true) || !in_array($entry->type, [EntryPoint::REST, EntryPoint::GRAPHQL, EntryPoint::CONTROLLER], true)) {
                continue;
            }
            $classes = [$entry->handlerClass, $entry->extra['service'] ?? null, $entry->extra['resolver'] ?? null];
            foreach (array_unique(array_filter($classes, 'is_string')) as $class) {
                $out[strtolower($class)][] = ['route' => $entry->display(), 'auth' => $entry->auth, 'method' => $entry->handlerMethod, 'entry' => $entry];
            }
        }

        return $out;
    }

    /**
     * The plugin's before, around and after methods for the target method, or all of them when
     * the target method is not known.
     *
     * @param list<string> $methods lower-cased
     *
     * @return list<string>
     */
    private function pluginMethods(array $methods, ?string $target): array
    {
        $out = [];
        foreach ($methods as $method) {
            foreach (['before', 'around', 'after'] as $prefix) {
                if (str_starts_with($method, $prefix) && strlen($method) > strlen($prefix)
                    && ($target === null || substr($method, strlen($prefix)) === strtolower($target))) {
                    $out[] = $method;
                }
            }
        }

        return $out;
    }
}
