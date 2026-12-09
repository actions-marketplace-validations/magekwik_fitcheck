<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Magento\GraphQlSchema;

/** GraphQL queries and mutations from etc/schema.graphqls with their resolver classes. */
final class GraphQlFinder implements FinderInterface
{
    public function find(MapContext $context): array
    {
        $out = [];
        foreach ($context->modules() as $module) {
            $file = $module->path . '/etc/schema.graphqls';
            $schema = $context->files->read($file);
            if ($schema === null) {
                continue;
            }
            foreach (GraphQlSchema::operations($schema) as $operation) {
                $route = $operation['kind'] . ' ' . $operation['name'];
                if ($operation['resolver'] === null) {
                    $out[] = new EntryPoint(EntryPoint::GRAPHQL, $route, null, AuthLevel::UNKNOWN, 'no @resolver on the field', $module->label(), $module->origin, null, null, $file, $operation['line'], false, 'field has no @resolver directive (it may be added by another module)');
                    continue;
                }
                $handler = Handler::resolve($context, $operation['resolver'], 'resolve', 'graphql');
                [$auth, $basis] = $this->auth($context, $handler);
                $entry = new EntryPoint(
                    EntryPoint::GRAPHQL,
                    $route,
                    null,
                    $auth,
                    $basis,
                    $module->label(),
                    $module->origin,
                    $handler->class,
                    'resolve',
                    $handler->file ?? $file,
                    $handler->resolved ? $handler->line : $operation['line'],
                    $handler->resolved,
                    $handler->reason,
                    [],
                    ['resolver' => $operation['resolver'], 'declared_in' => $file . ':' . $operation['line']],
                );
                if ($handler->overriddenByAudited() && $handler->preferredBy !== $module) {
                    $entry->flag('preference_override');
                    $entry->extra['preferred_by'] = $handler->preferredBy?->label();
                }
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function auth(MapContext $context, Handler $handler): array
    {
        $info = $handler->resolved ? $context->classes->get($handler->class) : null;
        if ($info === null) {
            return [AuthLevel::UNKNOWN, 'resolver source not available'];
        }
        $current = $info;
        $depth = 0;
        while ($current !== null && $depth++ < 10) {
            if ($current->calls('getUserId', 'getIsCustomer', 'getUserType') || $current->refersTo('/GraphQlAuthorizationException$/')) {
                return [AuthLevel::CUSTOMER, sprintf('%s checks the context user', $current->name)];
            }
            $current = $current->parent === null ? null : $context->classes->get($current->parent);
        }

        return [AuthLevel::ANONYMOUS, 'resolver does not check the context user'];
    }
}
