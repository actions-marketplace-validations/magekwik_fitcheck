<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Magento\GraphQlSchema;
use Magekwik\FitCheck\Security\Php\ClassInfo;
use PhpParser\Node;
use PhpParser\NodeFinder;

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
            $guard = $this->authorizationHelper($context, $current);
            if ($guard !== null) {
                return $guard;
            }
            $current = $current->parent === null ? null : $context->classes->get($current->parent);
        }

        return [AuthLevel::ANONYMOUS, 'resolver does not check the context user'];
    }

    /**
     * A constructor dependency with a method that throws an authorization exception, called by the
     * resolver: a custom guard such as $this->adminAuthorization->assertAuthorized(). Admin when the
     * guard checks an ACL resource or an admin user type, customer otherwise.
     *
     * @return array{0: string, 1: string}|null
     */
    private function authorizationHelper(MapContext $context, ClassInfo $resolver): ?array
    {
        foreach ($resolver->method('__construct')->params ?? [] as $param) {
            if (!$param->type instanceof Node\Name) {
                continue;
            }
            $helper = $context->classes->get($context->di->resolve($param->type->toString(), 'graphql')['class']);
            if ($helper === null || stripos($helper->name, 'Magento\\') === 0) {
                continue;
            }
            foreach ($helper->methods as $method) {
                $name = $method->name->toString();
                if (!$method->isPublic() || $name === '__construct' || !$resolver->calls($name) || !self::throwsAuthorization($method)) {
                    continue;
                }
                $source = (string) $context->files->read($helper->file);
                $admin = $helper->calls('isAllowed', 'getIsAdmin') || preg_match('/USER_TYPE_(ADMIN|INTEGRATION)/', $helper->source($source)) === 1;

                return [$admin ? AuthLevel::ADMIN : AuthLevel::CUSTOMER, sprintf('calls %s::%s(), which throws when the caller is not allowed', $helper->name, $name)];
            }
        }

        return null;
    }

    private static function throwsAuthorization(Node\Stmt\ClassMethod $method): bool
    {
        foreach ((new NodeFinder())->findInstanceOf($method->stmts ?? [], Node\Expr\Throw_::class) as $throw) {
            if ($throw->expr instanceof Node\Expr\New_ && $throw->expr->class instanceof Node\Name
                && preg_match('/Authoriz\w*Exception$/', $throw->expr->class->toString()) === 1) {
                return true;
            }
        }

        return false;
    }
}
