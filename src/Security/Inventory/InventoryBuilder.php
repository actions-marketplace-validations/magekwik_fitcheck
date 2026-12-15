<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Inventory;

use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Php\ConfigPhpReader;
use Magekwik\FitCheck\Security\ProjectFiles;
use Magekwik\FitCheck\Security\Xml;
use Magekwik\FitCheck\Support\Json;

/**
 * Stage 1: one record per module with name, version, path, enabled flag and origin.
 *
 * Origin is decided from composer.lock, not from the download host alone: Adobe Marketplace
 * extensions are served from repo.magento.com like the core packages, so the host cannot
 * separate them (see docs/DECISIONS.md, 2026-12-09).
 */
final class InventoryBuilder
{
    private const MODULE_TYPES = ['magento2-module'];

    public function __construct(private readonly ProjectFiles $files) {}

    public function build(): Inventory
    {
        $notes = [];
        $lockJson = $this->files->read('composer.lock');
        $lock = $lockJson === null ? null : Json::decodeObject($lockJson);
        if ($lock === null) {
            $notes[] = 'No readable composer.lock, so modules installed with Composer are not listed. Run from the Magento project root (--working-dir).';
        }

        $configContent = $this->files->read('app/etc/config.php');
        $enabled = ConfigPhpReader::modules($configContent);
        if ($enabled === null) {
            $notes[] = $configContent === null
                ? 'No app/etc/config.php, so every module is treated as enabled.'
                : 'app/etc/config.php could not be read as a module list, so every module is treated as enabled.';
        }

        $hasVendor = $this->files->isDir('vendor/magento') || $this->files->isDir('vendor/mage-os');
        $libraryPsr4 = [];
        foreach ($lock === null ? [] : $this->lockModules($lock, ['magento2-library']) as $entry) {
            foreach ($this->psr4($entry) as $prefix => $dir) {
                if ($this->files->isDir($dir)) {
                    $libraryPsr4[$prefix] = $dir;
                }
            }
        }
        $modules = [];
        foreach ($lock === null ? [] : $this->lockModules($lock) as $entry) {
            $modules[] = $this->fromPackage($entry, $enabled);
        }
        foreach ($this->appCodeModules($enabled) as $module) {
            $modules[] = $module;
        }

        $missing = count(array_filter($modules, static fn(Module $m): bool => Origin::isAudited($m->origin) && !$m->hasSource()));
        if ($missing > 0) {
            $notes[] = sprintf(
                '%d private %s listed in composer.lock %s not on disk (vendor/ is not installed), so %s not mapped. Run composer install before the map to include %s.',
                $missing,
                $missing === 1 ? 'module' : 'modules',
                $missing === 1 ? 'is' : 'are',
                $missing === 1 ? 'it is' : 'they are',
                $missing === 1 ? 'it' : 'them',
            );
        }

        usort($modules, static fn(Module $a, Module $b): int => [array_search($a->origin, Origin::ALL, true), $a->label()] <=> [array_search($b->origin, Origin::ALL, true), $b->label()]);

        return new Inventory($modules, $lock !== null, $enabled !== null, $hasVendor, $notes, $libraryPsr4);
    }

    /**
     * @param array<string, mixed> $lock
     * @param list<string> $types
     *
     * @return list<array<string, mixed>>
     */
    private function lockModules(array $lock, array $types = self::MODULE_TYPES): array
    {
        $out = [];
        foreach (['packages', 'packages-dev'] as $key) {
            foreach (Json::list($lock[$key] ?? null) as $entry) {
                $entry = Json::map($entry);
                if (in_array(Json::string($entry['type'] ?? null), $types, true) && Json::string($entry['name'] ?? null) !== null) {
                    $out[] = $entry;
                }
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, bool>|null $enabled
     */
    private function fromPackage(array $entry, ?array $enabled): Module
    {
        $package = strtolower((string) Json::string($entry['name'] ?? null));
        $origin = self::packageOrigin($package, Json::string($entry['notification-url'] ?? null));
        $dir = 'vendor/' . $package;
        $psr4 = $this->psr4($entry);

        $name = null;
        $path = null;
        if ($this->files->isDir($dir)) {
            [$name, $path] = $this->findModuleXml($dir, $psr4);
            $path ??= $dir;
        }

        return new Module(
            $name,
            $package,
            Json::string($entry['version'] ?? null),
            $path,
            $origin,
            $name === null || $enabled === null ? null : ($enabled[$name] ?? null),
            $psr4,
        );
    }

    /**
     * @param array<string, mixed> $entry a composer.lock package
     *
     * @return array<string, string>
     */
    private function psr4(array $entry): array
    {
        $dir = 'vendor/' . strtolower((string) Json::string($entry['name'] ?? null));
        $psr4 = [];
        foreach (Json::map(Json::map($entry['autoload'] ?? null)['psr-4'] ?? null) as $prefix => $paths) {
            foreach (is_array($paths) ? $paths : [$paths] as $path) {
                if (is_string($path)) {
                    $psr4[(string) $prefix] = rtrim($dir . '/' . trim($path, '/'), '/');
                    break;
                }
            }
        }

        return $psr4;
    }

    public static function packageOrigin(string $package, ?string $notificationUrl): string
    {
        if (str_starts_with($package, 'magento/') || str_starts_with($package, 'mage-os/')) {
            return Origin::CORE;
        }
        if ($notificationUrl !== null && preg_match('#^https?://(repo\.)?packagist\.org/#', $notificationUrl) === 1) {
            return Origin::PUBLIC;
        }

        return Origin::PRIVATE;
    }

    /**
     * @param array<string, string> $psr4
     *
     * @return array{0: ?string, 1: ?string} module name and module directory
     */
    private function findModuleXml(string $dir, array $psr4): array
    {
        $candidates = array_values(array_unique(array_merge(array_values($psr4), [$dir])));
        foreach ($candidates as $candidate) {
            $name = self::moduleName($this->files->read($candidate . '/etc/module.xml'));
            if ($name !== null) {
                return [$name, $candidate];
            }
        }
        foreach ($this->files->find($dir, 'module.xml', 4) as $file) {
            if (str_ends_with($file, '/etc/module.xml')) {
                $name = self::moduleName($this->files->read($file));
                if ($name !== null) {
                    return [$name, substr($file, 0, -strlen('/etc/module.xml'))];
                }
            }
        }

        return [null, null];
    }

    private static function moduleName(?string $xml): ?string
    {
        $doc = Xml::load($xml);
        if ($doc === null) {
            return null;
        }
        foreach (Xml::all($doc, 'module') as $element) {
            $name = Xml::attr($element, 'name');
            if ($name !== null) {
                return $name;
            }
        }

        return null;
    }

    /**
     * @param array<string, bool>|null $enabled
     *
     * @return list<Module>
     */
    private function appCodeModules(?array $enabled): array
    {
        $out = [];
        foreach ($this->files->childDirs('app/code') as $vendor) {
            foreach ($this->files->childDirs('app/code/' . $vendor) as $moduleDir) {
                $path = 'app/code/' . $vendor . '/' . $moduleDir;
                $name = self::moduleName($this->files->read($path . '/etc/module.xml'));
                if ($name === null && !$this->files->isFile($path . '/registration.php')) {
                    continue;
                }
                $name ??= $vendor . '_' . $moduleDir;
                $out[] = new Module(
                    $name,
                    null,
                    null,
                    $path,
                    Origin::CUSTOM,
                    $enabled === null ? null : ($enabled[$name] ?? null),
                    [$vendor . '\\' . $moduleDir . '\\' => $path],
                );
            }
        }

        return $out;
    }
}
