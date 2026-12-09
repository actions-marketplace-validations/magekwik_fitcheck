<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Magento;

use Magekwik\FitCheck\Security\Inventory\Module;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\ProjectFiles;
use Magekwik\FitCheck\Security\Xml;

/**
 * Preferences, virtual types and plugins from every mapped module's di.xml, by area.
 * When several modules prefer the same interface, a custom or private module wins: its code
 * is the one worth auditing, and load order cannot be known statically.
 */
final class DiConfig
{
    public const AREAS = ['global', 'frontend', 'adminhtml', 'webapi_rest', 'webapi_soap', 'graphql', 'crontab'];

    /** @var array<string, array<string, array{type: string, module: Module}>> area => for => preference */
    private array $preferences = [];

    /** @var array<string, string> virtual type name => base type */
    private array $virtualTypes = [];

    /** @var list<array{area: string, target: string, plugin: string, name: string, module: Module, file: string, line: int}> */
    private array $plugins = [];

    /** @var list<array{area: string, class: string, name: string, module: Module, file: string, line: int}> */
    private array $routers = [];

    /**
     * @param list<Module> $modules
     */
    public function __construct(ProjectFiles $files, array $modules)
    {
        foreach ($modules as $module) {
            if ($module->path === null) {
                continue;
            }
            foreach (self::AREAS as $area) {
                $file = $module->path . '/etc/' . ($area === 'global' ? '' : $area . '/') . 'di.xml';
                $doc = Xml::load($files->read($file));
                if ($doc !== null) {
                    $this->read($doc, $area, $module, $file);
                }
            }
        }
    }

    private function read(\DOMDocument $doc, string $area, Module $module, string $file): void
    {
        foreach (Xml::all($doc, 'preference') as $element) {
            $for = Xml::className(Xml::attr($element, 'for'));
            $type = Xml::className(Xml::attr($element, 'type'));
            if ($for === null || $type === null) {
                continue;
            }
            $current = $this->preferences[$area][strtolower($for)] ?? null;
            if ($current === null || !Origin::isAudited($current['module']->origin) || Origin::isAudited($module->origin)) {
                $this->preferences[$area][strtolower($for)] = ['type' => $type, 'module' => $module];
            }
        }
        foreach (Xml::all($doc, 'virtualType') as $element) {
            $name = Xml::className(Xml::attr($element, 'name'));
            $type = Xml::className(Xml::attr($element, 'type'));
            if ($name !== null && $type !== null) {
                $this->virtualTypes[strtolower($name)] = $type;
            }
        }
        foreach (Xml::all($doc, 'type') as $type) {
            if (strcasecmp((string) Xml::className(Xml::attr($type, 'name')), 'Magento\\Framework\\App\\RouterList') !== 0) {
                continue;
            }
            foreach (Xml::all($type, 'argument') as $argument) {
                if (Xml::attr($argument, 'name') !== 'routerList') {
                    continue;
                }
                foreach (Xml::children($argument, 'item') as $item) {
                    foreach (Xml::children($item, 'item') as $field) {
                        if (Xml::attr($field, 'name') === 'disable' && strtolower(trim($field->textContent)) === 'true') {
                            continue 2;
                        }
                    }
                    foreach (Xml::children($item, 'item') as $field) {
                        $class = Xml::className(trim($field->textContent));
                        if (Xml::attr($field, 'name') === 'class' && $class !== null) {
                            $this->routers[] = ['area' => $area, 'class' => $class, 'name' => Xml::attr($item, 'name') ?? $class, 'module' => $module, 'file' => $file, 'line' => $item->getLineNo()];
                        }
                    }
                }
            }
        }
        foreach (Xml::all($doc, 'plugin') as $element) {
            $parent = $element->parentNode;
            $plugin = Xml::className(Xml::attr($element, 'type'));
            if (!$parent instanceof \DOMElement || $plugin === null || Xml::attr($element, 'disabled') === 'true') {
                continue;
            }
            $target = Xml::className(Xml::attr($parent, 'name'));
            if ($target === null) {
                continue;
            }
            $this->plugins[] = [
                'area' => $area,
                'target' => $target,
                'plugin' => $plugin,
                'name' => Xml::attr($element, 'name') ?? $plugin,
                'module' => $module,
                'file' => $file,
                'line' => $element->getLineNo(),
            ];
        }
    }

    /**
     * The class Magento would build for a type in an area: virtual types and preferences followed.
     *
     * @return array{class: string, preferredBy: ?Module}
     */
    public function resolve(string $type, string $area = 'global'): array
    {
        $current = ltrim($type, '\\');
        $preferredBy = null;
        for ($i = 0; $i < 10; ++$i) {
            $key = strtolower($current);
            if (isset($this->virtualTypes[$key])) {
                $current = $this->virtualTypes[$key];
                continue;
            }
            $preference = $this->preferences[$area][$key] ?? $this->preferences['global'][$key] ?? null;
            if ($preference === null || strcasecmp($preference['type'], $current) === 0) {
                break;
            }
            $current = $preference['type'];
            $preferredBy = $preference['module'];
        }

        return ['class' => $current, 'preferredBy' => $preferredBy];
    }

    /**
     * Routers added to Magento\Framework\App\RouterList (disabled ones left out).
     *
     * @return list<array{area: string, class: string, name: string, module: Module, file: string, line: int}>
     */
    public function routers(): array
    {
        return $this->routers;
    }

    /**
     * @return list<array{area: string, target: string, plugin: string, name: string, module: Module, file: string, line: int}>
     */
    public function plugins(): array
    {
        return $this->plugins;
    }
}
