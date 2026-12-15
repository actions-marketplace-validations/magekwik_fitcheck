<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Inventory;

use Magekwik\FitCheck\Security\Origin;

/** Every module in the store, with its origin and whether it is enabled. */
final class Inventory
{
    /** @var array<string, Module> by module name, for modules with a known name */
    private array $byName = [];

    /**
     * @param list<Module> $modules
     * @param list<string> $notes plain-English notes about what could not be read
     * @param array<string, string> $libraryPsr4 PSR-4 prefixes of installed magento2-library packages (the framework)
     */
    public function __construct(
        public readonly array $modules,
        public readonly bool $hasLock,
        public readonly bool $hasConfig,
        public readonly bool $hasVendor,
        public readonly array $notes,
        public readonly array $libraryPsr4 = [],
    ) {
        foreach ($modules as $module) {
            if ($module->name !== null) {
                $this->byName[$module->name] = $module;
            }
        }
    }

    public function byName(string $name): ?Module
    {
        return $this->byName[$name] ?? null;
    }

    /** @return list<Module> */
    public function mapped(): array
    {
        return array_values(array_filter($this->modules, static fn(Module $m): bool => $m->isMapped()));
    }

    /** @return list<Module> */
    public function disabled(): array
    {
        return array_values(array_filter($this->modules, static fn(Module $m): bool => $m->enabled === false));
    }

    /**
     * Custom and private modules whose source is not on disk (vendor/ not installed).
     *
     * @return list<Module>
     */
    public function unmappedAudited(): array
    {
        return array_values(array_filter(
            $this->modules,
            static fn(Module $m): bool => Origin::isAudited($m->origin) && !$m->hasSource() && $m->enabled !== false,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $counts = array_fill_keys(Origin::ALL, 0);
        foreach ($this->modules as $module) {
            ++$counts[$module->origin];
        }

        return [
            'sources' => [
                'composer_lock' => $this->hasLock,
                'config_php' => $this->hasConfig,
                'vendor' => $this->hasVendor,
            ],
            'counts' => $counts,
            'notes' => $this->notes,
            'modules' => array_map(static fn(Module $m): array => $m->toArray(), $this->modules),
        ];
    }
}
