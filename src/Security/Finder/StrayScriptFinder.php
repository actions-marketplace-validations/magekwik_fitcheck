<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Support\Json;

/**
 * PHP files under pub/ that are not Magento's own entry files: anyone can request them. A known web
 * application committed under pub/ (bundled_apps in flag-rules.json) is one entry with its version.
 */
final class StrayScriptFinder implements FinderInterface
{
    /** Shipped by Magento Open Source 2.4 and Mage-OS in pub/ (checked against a 2.4.9 install, 2026-12-09). */
    public const CORE_FILES = [
        'pub/cron.php',
        'pub/get.php',
        'pub/health_check.php',
        'pub/index.php',
        'pub/static.php',
        'pub/errors/404.php',
        'pub/errors/503.php',
        'pub/errors/noCache.php',
        'pub/errors/processor.php',
        'pub/errors/processorFactory.php',
        'pub/errors/report.php',
    ];

    public function find(MapContext $context): array
    {
        $files = $context->files->find('pub', '.php', 8);
        $apps = $this->apps($context, $files);
        $out = [];
        foreach ($apps as $app) {
            $out[] = $app['entry'];
        }
        foreach ($files as $file) {
            if (in_array($file, self::CORE_FILES, true)) {
                continue;
            }
            $upload = str_starts_with($file, 'pub/media/') || str_starts_with($file, 'pub/static/');
            foreach ($apps as $app) {
                if (str_starts_with($file, $app['root'] . '/')) {
                    $inUploads = array_filter($app['uploads'], static fn(string $dir): bool => str_starts_with($file, $app['root'] . '/' . $dir . '/')) !== [];
                    if (!$inUploads) {
                        continue 2;
                    }
                    $upload = true;
                }
            }
            $out[] = new EntryPoint(
                EntryPoint::STRAY_SCRIPT,
                '/' . substr($file, strlen('pub/')),
                'ANY',
                AuthLevel::ANONYMOUS,
                'any PHP file under pub/ can be requested directly',
                '(none)',
                Origin::CUSTOM,
                null,
                null,
                $file,
                1,
                true,
                null,
                $upload ? ['upload_dir_php'] : [],
            );
        }

        return $out;
    }

    /**
     * @param list<string> $files
     *
     * @return list<array{root: string, uploads: list<string>, entry: EntryPoint}>
     */
    private function apps(MapContext $context, array $files): array
    {
        $out = [];
        foreach (Json::list($context->rule('bundled_apps')['apps'] ?? null) as $app) {
            $app = Json::map($app);
            $marker = (string) Json::string($app['marker'] ?? null);
            $name = (string) Json::string($app['name'] ?? null);
            if ($marker === '' || $name === '') {
                continue;
            }
            foreach ($files as $file) {
                if (!str_ends_with($file, '/' . $marker)) {
                    continue;
                }
                $root = substr($file, 0, -strlen('/' . $marker));
                $version = null;
                $pattern = (string) Json::string($app['version'] ?? null);
                if ($pattern !== '' && preg_match('~' . $pattern . '~', (string) $context->files->read($file), $m) === 1) {
                    $version = $m[1];
                }
                $count = count(array_filter($files, static fn(string $f): bool => str_starts_with($f, $root . '/')));
                $entry = new EntryPoint(
                    EntryPoint::BUNDLED_APP,
                    '/' . substr($root, strlen('pub/')) . '/',
                    'ANY',
                    AuthLevel::ANONYMOUS,
                    sprintf('%s %s is installed under %s: its %d PHP files can be requested directly', $name, $version ?? '(version not found)', $root, $count),
                    '(none)',
                    Origin::CUSTOM,
                    null,
                    null,
                    $file,
                    1,
                    true,
                    null,
                    ['bundled_app'],
                    ['app' => $name, 'version' => $version, 'php_files' => $count],
                );
                $out[] = ['root' => $root, 'uploads' => Json::stringList($app['upload_dirs'] ?? null), 'entry' => $entry];
            }
        }

        return $out;
    }
}
