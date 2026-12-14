<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Xml;

/** REST routes from etc/webapi.xml. */
final class RestRouteFinder implements FinderInterface
{
    public function find(MapContext $context): array
    {
        $out = [];
        foreach ($context->modules() as $module) {
            $file = $module->path . '/etc/webapi.xml';
            $doc = Xml::load($context->files->read($file));
            if ($doc === null) {
                continue;
            }
            foreach (Xml::all($doc, 'route') as $route) {
                $url = Xml::attr($route, 'url');
                $service = Xml::children($route, 'service')[0] ?? null;
                if ($url === null || $service === null) {
                    continue;
                }
                $resources = [];
                foreach (Xml::all($route, 'resource') as $resource) {
                    $ref = Xml::attr($resource, 'ref');
                    if ($ref !== null) {
                        $resources[] = $ref;
                    }
                }
                [$auth, $basis] = self::auth($resources);
                $class = Xml::className(Xml::attr($service, 'class'));
                $method = Xml::attr($service, 'method');
                $handler = $class === null ? null : Handler::resolve($context, $class, $method, 'webapi_rest');

                $entry = new EntryPoint(
                    EntryPoint::REST,
                    '/rest' . (str_starts_with($url, '/') ? '' : '/') . $url,
                    strtoupper(Xml::attr($route, 'method') ?? 'GET'),
                    $auth,
                    $basis,
                    $module->label(),
                    $module->origin,
                    $handler?->class,
                    $method,
                    $handler->file ?? $file,
                    $handler?->resolved === true ? $handler->line : $route->getLineNo(),
                    $handler->resolved ?? false,
                    $handler === null ? 'webapi.xml route has no service class' : $handler->reason,
                    [],
                    ['service' => $class, 'declared_in' => $file . ':' . $route->getLineNo(), 'resources' => $resources],
                );
                foreach (Xml::all($route, 'parameter') as $parameter) {
                    if (Xml::attr($parameter, 'force') !== 'true') {
                        continue;
                    }
                    $forced = is_array($entry->extra['forced_params'] ?? null) ? $entry->extra['forced_params'] : [];
                    $entry->extra['forced_params'] = [...$forced, (string) Xml::attr($parameter, 'name')];
                    if (str_contains($parameter->textContent, '%customer_id%')) {
                        $entry->flag('customer_bound');
                    }
                }
                if ($handler !== null && $handler->overriddenByAudited() && $handler->preferredBy !== $module) {
                    $entry->flag('preference_override');
                    $entry->extra['preferred_by'] = $handler->preferredBy?->label();
                }
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * The lowest level any listed resource allows: reporting more exposure is the safe mistake.
     *
     * @param list<string> $resources
     *
     * @return array{0: string, 1: string}
     */
    public static function auth(array $resources): array
    {
        if ($resources === []) {
            return [AuthLevel::UNKNOWN, 'webapi.xml lists no resource'];
        }
        if (in_array('anonymous', $resources, true)) {
            return [AuthLevel::ANONYMOUS, 'webapi.xml resource "anonymous"'];
        }
        if (in_array('self', $resources, true)) {
            return [AuthLevel::CUSTOMER, 'webapi.xml resource "self" (customer token)'];
        }

        return [AuthLevel::ADMIN, sprintf('webapi.xml ACL resource %s (admin or integration token)', implode(', ', $resources))];
    }
}
