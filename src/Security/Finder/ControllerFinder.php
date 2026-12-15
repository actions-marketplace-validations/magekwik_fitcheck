<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Inventory\Module;
use Magekwik\FitCheck\Security\Php\ClassInfo;
use Magekwik\FitCheck\Security\Xml;

/**
 * Frontend and admin controllers: routes.xml for the front name, Controller/** for the actions.
 * Frontend actions are anonymous unless the class or a parent checks the customer session.
 */
final class ControllerFinder implements FinderInterface
{
    private const HTTP_INTERFACES = [
        'Magento\Framework\App\Action\HttpGetActionInterface' => 'GET',
        'Magento\Framework\App\Action\HttpPostActionInterface' => 'POST',
        'Magento\Framework\App\Action\HttpPutActionInterface' => 'PUT',
        'Magento\Framework\App\Action\HttpDeleteActionInterface' => 'DELETE',
        'Magento\Framework\App\Action\HttpPatchActionInterface' => 'PATCH',
        'Magento\Framework\App\Action\HttpHeadActionInterface' => 'HEAD',
        'Magento\Framework\App\Action\HttpOptionsActionInterface' => 'OPTIONS',
    ];

    private const CUSTOMER_GATES = [
        'Magento\Customer\Controller\AccountInterface',
        'Magento\Customer\Controller\AbstractAccount',
        'Magento\Sales\Controller\AbstractController\OrderViewAuthorizationInterface',
    ];

    public function find(MapContext $context): array
    {
        $frontNames = $this->frontNames($context, 'frontend');
        $adminNames = $this->frontNames($context, 'adminhtml');
        $out = [];
        foreach ($context->modules() as $module) {
            $base = $this->controllerDir($context, $module);
            if ($base === null) {
                continue;
            }
            foreach ($context->files->find($base, '.php', 8) as $file) {
                $parts = explode('/', substr($file, strlen($base) + 1, -4));
                $admin = $parts[0] === 'Adminhtml';
                if ($admin) {
                    array_shift($parts);
                }
                if (count($parts) < 2) {
                    continue;
                }
                foreach ($context->classes->parseFile($file) as $class) {
                    if (!$class->isClass() || $class->isAbstract) {
                        continue;
                    }
                    $out[] = $admin
                        ? $this->admin($context, $module, $class, $parts, $adminNames[$module->name ?? ''] ?? [])
                        : $this->frontend($context, $module, $class, $parts, $frontNames[$module->name ?? ''] ?? []);
                }
            }
        }

        return $out;
    }

    /**
     * @param list<string> $parts
     * @param list<string> $names
     */
    private function frontend(MapContext $context, Module $module, ClassInfo $class, array $parts, array $names): EntryPoint
    {
        [$auth, $basis] = $this->frontendAuth($context, $class);
        $entry = $this->entry($context, EntryPoint::CONTROLLER, $module, $class, $parts, $names, '', $auth, $basis);
        $ancestors = $context->classes->ancestors($class->name);
        if ($this->inList('Magento\Framework\App\CsrfAwareActionInterface', $ancestors)) {
            $owner = $context->classes->findMethod($class->name, 'validateForCsrf');
            if ($owner !== null && $owner->returnsTrueOnly('validateForCsrf')) {
                $entry->flag('csrf_exempt');
            }
        }

        return $entry;
    }

    /**
     * @param list<string> $parts
     * @param list<string> $names
     */
    private function admin(MapContext $context, Module $module, ClassInfo $class, array $parts, array $names): EntryPoint
    {
        [$auth, $basis, $notBackend] = $this->adminAuth($context, $class);
        $entry = $this->entry($context, EntryPoint::ADMIN_CONTROLLER, $module, $class, $parts, $names, '/admin', $auth, $basis);
        if ($notBackend) {
            $entry->flag('not_backend_action');

            return $entry;
        }
        $isAllowed = $context->classes->findMethod($class->name, '_isAllowed');
        $ownIsAllowed = $isAllowed !== null && stripos($isAllowed->name, 'Magento\Backend\\') !== 0;
        if ($ownIsAllowed && $isAllowed->returnsTrueOnly('_isAllowed')) {
            $entry->flag('isallowed_true');
        } elseif (!$ownIsAllowed && !$context->classes->hasConstant($class->name, 'ADMIN_RESOURCE', ['Magento\Backend\\'])) {
            $entry->flag('missing_admin_resource');
        }

        return $entry;
    }

    /**
     * @param list<string> $parts
     * @param list<string> $names
     */
    private function entry(MapContext $context, string $type, Module $module, ClassInfo $class, array $parts, array $names, string $prefix, string $auth, string $basis): EntryPoint
    {
        $action = strtolower((string) array_pop($parts));
        $controller = strtolower(implode('_', $parts));
        $front = $names === [] ? '{no-route}' : $names[0];
        $methods = [];
        foreach ($context->classes->ancestors($class->name) as $ancestor) {
            foreach (self::HTTP_INTERFACES as $interface => $verb) {
                if (strcasecmp($ancestor, $interface) === 0) {
                    $methods[] = $verb;
                }
            }
        }
        $methods = array_values(array_unique($methods));
        sort($methods);
        $owner = $context->classes->findMethod($class->name, 'execute');

        $entry = new EntryPoint(
            $type,
            sprintf('%s/%s/%s/%s', $prefix, $front, $controller, $action),
            $methods === [] ? 'ANY' : implode('|', $methods),
            $auth,
            $basis,
            $module->label(),
            $module->origin,
            $class->name,
            'execute',
            $owner->file ?? $class->file,
            $owner?->methodLine('execute') ?? $class->line,
            $names !== [],
            $names === [] ? 'no routes.xml front name includes this module, so the URL is not known' : null,
        );
        if (count($names) > 1) {
            $entry->extra['front_names'] = $names;
        }

        return $entry;
    }

    /**
     * Magento checks the admin login in a plugin on Magento\Backend\App\AbstractAction. An
     * action under Controller/Adminhtml that is known not to extend it gets no such check, so its
     * level is unknown rather than admin. When the parent chain cannot be followed (vendor/ not
     * installed) the route is taken as admin.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function adminAuth(MapContext $context, ClassInfo $class): array
    {
        $ancestors = $context->classes->ancestors($class->name);
        if ($this->inList('Magento\Backend\App\AbstractAction', $ancestors)) {
            return [AuthLevel::ADMIN, 'extends Magento\Backend\App\AbstractAction (admin login required)', false];
        }
        if ($this->inList('Magento\Framework\App\ActionInterface', $ancestors) && $context->classes->get('Magento\Framework\App\ActionInterface') !== null) {
            return [AuthLevel::UNKNOWN, 'under Controller/Adminhtml but does not extend Magento\Backend\App\AbstractAction, so the admin login check may not run', true];
        }
        if ($this->hasNoParentClass($context, $class) && preg_grep('/ActionInterface$/i', $ancestors) !== []) {
            return [AuthLevel::UNKNOWN, 'under Controller/Adminhtml but neither the class nor its parents extend another class, so it is not a Magento\Backend\App\AbstractAction and the admin login check may not run', true];
        }

        return [AuthLevel::ADMIN, 'admin route (adminhtml); parent classes not all in the project files', false];
    }

    /**
     * True when the class and every parent are in the project files and the last one extends
     * nothing: the whole chain is known, so it cannot reach Magento\Backend\App\AbstractAction.
     * Decidable without vendor/.
     */
    private function hasNoParentClass(MapContext $context, ClassInfo $class): bool
    {
        $current = $class;
        for ($depth = 0; $depth < 20; ++$depth) {
            if ($current->parent === null) {
                return true;
            }
            $next = $context->classes->get($current->parent);
            if ($next === null) {
                return false;
            }
            $current = $next;
        }

        return false;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function frontendAuth(MapContext $context, ClassInfo $class): array
    {
        $ancestors = $context->classes->ancestors($class->name);
        foreach (self::CUSTOMER_GATES as $gate) {
            if ($this->inList($gate, $ancestors)) {
                return [AuthLevel::CUSTOMER, 'extends or implements ' . $gate];
            }
        }
        $current = $class;
        $depth = 0;
        while ($current !== null && $depth++ < 10 && stripos($current->name, 'Magento\Framework\\') !== 0) {
            if ($current->gatesOnCustomerLogin()) {
                return [AuthLevel::CUSTOMER, sprintf('%s stops logged-out visitors', $current->name)];
            }
            $current = $current->parent === null ? null : $context->classes->get($current->parent);
        }

        return [AuthLevel::ANONYMOUS, 'no customer session check found in the class or its parents'];
    }

    /**
     * @param list<string> $list
     */
    private function inList(string $needle, array $list): bool
    {
        foreach ($list as $item) {
            if (strcasecmp($item, $needle) === 0) {
                return true;
            }
        }

        return false;
    }

    private function controllerDir(MapContext $context, Module $module): ?string
    {
        foreach ($module->psr4 as $dir) {
            if ($context->files->isDir($dir . '/Controller')) {
                return $dir . '/Controller';
            }
        }
        if ($module->path !== null && $context->files->isDir($module->path . '/Controller')) {
            return $module->path . '/Controller';
        }

        return null;
    }

    /**
     * Module name => front names whose route lists the module (a module can join another's route).
     *
     * @return array<string, list<string>>
     */
    private function frontNames(MapContext $context, string $area): array
    {
        $out = [];
        foreach ($context->modules() as $module) {
            $doc = Xml::load($context->files->read($module->path . '/etc/' . $area . '/routes.xml'));
            if ($doc === null) {
                continue;
            }
            foreach (Xml::all($doc, 'route') as $route) {
                $front = Xml::attr($route, 'frontName');
                if ($front === null) {
                    continue;
                }
                foreach (Xml::children($route, 'module') as $member) {
                    $name = Xml::attr($member, 'name');
                    if ($name !== null && !in_array($front, $out[$name] ?? [], true)) {
                        $out[$name][] = $front;
                    }
                }
            }
        }

        return $out;
    }
}
