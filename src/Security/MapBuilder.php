<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security;

use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Security\Finder\ControllerFinder;
use Magekwik\FitCheck\Security\Finder\FinderInterface;
use Magekwik\FitCheck\Security\Finder\GraphQlFinder;
use Magekwik\FitCheck\Security\Finder\MapContext;
use Magekwik\FitCheck\Security\Finder\ObserverFinder;
use Magekwik\FitCheck\Security\Finder\PluginFinder;
use Magekwik\FitCheck\Security\Finder\RestRouteFinder;
use Magekwik\FitCheck\Security\Finder\RouterFinder;
use Magekwik\FitCheck\Security\Finder\SecondOrderFinder;
use Magekwik\FitCheck\Security\Finder\StaticFlagger;
use Magekwik\FitCheck\Security\Finder\StrayScriptFinder;
use Magekwik\FitCheck\Security\Finder\TemplateDirectiveFinder;
use Magekwik\FitCheck\Security\Finder\WebhookFlagger;
use Magekwik\FitCheck\Security\Inventory\Inventory;
use Magekwik\FitCheck\Security\Inventory\InventoryBuilder;
use Magekwik\FitCheck\Security\Magento\CoreSurface;
use Magekwik\FitCheck\Security\Magento\DiConfig;
use Magekwik\FitCheck\Security\Php\ClassIndex;
use Magekwik\FitCheck\Support\Json;

/**
 * Stages 1 and 2 of FitCheck Security: inventory, then the entry-point map. Static only: files
 * are read and parsed, never run, and nothing goes over the network.
 */
final class MapBuilder
{
    /**
     * Version of the map rules: how entry points are found, rated and flagged (the finders and
     * data/security/flag-rules.json). Bump it with any change that can alter an entry point's auth
     * level or flags, so pull requests compared with an older baseline are not failed by the change.
     * 1 is the rules released in FitCheck 1.2.0; 2 lists a web application under pub/ (WordPress)
     * as one entry point instead of one per PHP file.
     */
    public const RULES_VERSION = 2;

    public function __construct(
        private readonly ?string $dataDir = null,
    ) {}

    public function build(string $workingDir): SurfaceMap
    {
        $files = new ProjectFiles($workingDir);
        $inventory = (new InventoryBuilder($files))->build();

        return $this->map($files, $inventory);
    }

    public function map(ProjectFiles $files, Inventory $inventory): SurfaceMap
    {
        $dataDir = $this->dataDir ?? DataPaths::bundledDir() . '/security';
        $mapped = $inventory->mapped();
        $context = new MapContext(
            $files,
            $inventory,
            new ClassIndex($files, $inventory->modules, $inventory->libraryPsr4),
            new DiConfig($files, $mapped),
            CoreSurface::fromJson(self::read($dataDir . '/core-surface.json')),
            Json::stringList(Json::map(Json::decodeObject(self::read($dataDir . '/guest-events.json') ?? '{}'))['events'] ?? null),
            Json::map(Json::decodeObject(self::read($dataDir . '/flag-rules.json') ?? '{}')),
        );

        /** @var list<FinderInterface> $finders */
        $finders = [
            new RestRouteFinder(),
            new ControllerFinder(),
            new RouterFinder(),
            new GraphQlFinder(),
            new PluginFinder(),
            new ObserverFinder(),
            new StrayScriptFinder(),
            new SecondOrderFinder(),
            new TemplateDirectiveFinder(),
            new WebhookFlagger(),
            new StaticFlagger(),
        ];
        foreach ($finders as $finder) {
            foreach ($finder->find($context) as $entry) {
                $context->entries[] = $entry;
            }
        }

        $notes = $inventory->notes;
        if (!$inventory->hasVendor) {
            $notes[] = 'Core entry points are not counted because vendor/ is not installed.';
        }
        if ($mapped === []) {
            $notes[] = 'No module source was found to map. Check --working-dir points at the Magento project root.';
        }

        $entries = $context->entries;
        usort($entries, static fn(EntryPoint $a, EntryPoint $b): int => [$a->module, $a->type, $a->route, $a->httpMethod ?? ''] <=> [$b->module, $b->type, $b->route, $b->httpMethod ?? '']);

        return new SurfaceMap($inventory, $entries, $notes, $context->classes->parseErrors(), $context);
    }

    private static function read(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }
        $content = file_get_contents($file);

        return $content === false ? null : $content;
    }
}
