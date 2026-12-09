<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Inventory\Inventory;
use Magekwik\FitCheck\Security\Inventory\Module;
use Magekwik\FitCheck\Security\Magento\CoreSurface;
use Magekwik\FitCheck\Security\Magento\DiConfig;
use Magekwik\FitCheck\Security\Php\ClassIndex;
use Magekwik\FitCheck\Security\ProjectFiles;

/** Everything a finder needs, plus the entry points found so far. */
final class MapContext
{
    /** @var list<EntryPoint> */
    public array $entries = [];

    /** @var array<string, Module> namespace prefix => module, longest first */
    private array $prefixes = [];

    /**
     * @param list<string> $guestEvents event names; a trailing * matches a prefix
     */
    public function __construct(
        public readonly ProjectFiles $files,
        public readonly Inventory $inventory,
        public readonly ClassIndex $classes,
        public readonly DiConfig $di,
        public readonly CoreSurface $coreSurface,
        public readonly array $guestEvents,
    ) {
        foreach ($inventory->modules as $module) {
            foreach (array_keys($module->psr4) as $prefix) {
                $this->prefixes[ltrim($prefix, '\\')] = $module;
            }
        }
        uksort($this->prefixes, static fn(string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));
    }

    /** @return list<Module> */
    public function modules(): array
    {
        return $this->inventory->mapped();
    }

    public function moduleOfClass(string $class): ?Module
    {
        foreach ($this->prefixes as $prefix => $module) {
            if (stripos(ltrim($class, '\\'), $prefix) === 0) {
                return $module;
            }
        }

        return null;
    }
}
