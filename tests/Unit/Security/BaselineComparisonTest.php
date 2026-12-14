<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Security;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\Baseline\Baseline;
use Magekwik\FitCheck\Security\Baseline\Comparison;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Origin;
use PHPUnit\Framework\TestCase;

/**
 * Which new entry points fail the pull request check. Found in the real-world benchmark: an
 * extension upgrade that added an observer on a storefront event failed the check, though it
 * adds no URL.
 */
final class BaselineComparisonTest extends TestCase
{
    private static function entry(string $type, string $route, array $flags = []): EntryPoint
    {
        return new EntryPoint($type, $route, null, AuthLevel::ANONYMOUS, 'test', 'Shop_Module', Origin::CUSTOM, 'Shop\Module\Handler', 'execute', null, null, true, null, $flags);
    }

    /**
     * @param list<EntryPoint> $new
     *
     * @return list<string>
     */
    private static function blocking(array $new): array
    {
        $baseline = new Baseline([], [], [], false, 1, 1, 6, null, '2026-12-14', 'test');
        $comparison = new Comparison($baseline, $new, [], [], [], [], [], []);

        return array_map(static fn(array $b): string => $b['entry']->route, $comparison->blockingEntries());
    }

    public function testANewUrlOpenToAnyoneFails(): void
    {
        self::assertSame(
            ['/shop/index/index', '/rest/V1/shop', 'query shop', 'router shop'],
            self::blocking([
                self::entry(EntryPoint::CONTROLLER, '/shop/index/index'),
                self::entry(EntryPoint::REST, '/rest/V1/shop'),
                self::entry(EntryPoint::GRAPHQL, 'query shop'),
                self::entry(EntryPoint::ROUTER, 'router shop'),
            ]),
        );
    }

    public function testNewObserversPluginsAndCronJobsFailOnlyWithARiskyFlag(): void
    {
        self::assertSame([], self::blocking([
            self::entry(EntryPoint::OBSERVER, 'event checkout_onepage_controller_success_action'),
            self::entry(EntryPoint::PLUGIN, 'GET /checkout/cart'),
            self::entry(EntryPoint::CRON, 'cron shop_sync', ['second_order']),
        ]));
        self::assertSame(['event shop_webhook'], self::blocking([
            self::entry(EntryPoint::OBSERVER, 'event shop_webhook', ['csrf_exempt']),
        ]));
    }
}
