<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Finder;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;

/** PHP files under pub/ that are not Magento's own entry files: anyone can request them. */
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
        $out = [];
        foreach ($context->files->find('pub', '.php', 8) as $file) {
            if (in_array($file, self::CORE_FILES, true)) {
                continue;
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
                str_starts_with($file, 'pub/media/') || str_starts_with($file, 'pub/static/') ? ['upload_dir_php'] : [],
            );
        }

        return $out;
    }
}
