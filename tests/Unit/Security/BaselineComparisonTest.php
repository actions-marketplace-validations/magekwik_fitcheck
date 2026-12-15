<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Security;

use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\Baseline\Baseline;
use Magekwik\FitCheck\Security\Baseline\Comparison;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Inventory\Inventory;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\Slice\SliceSet;
use Magekwik\FitCheck\Security\SurfaceMap;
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

    /** Found in the held-out benchmark: a fix that narrowed ANY to POST failed the check as a new URL. */
    public function testARouteNarrowedToPostIsNotNew(): void
    {
        $route = static fn(?string $method, array $flags = []): EntryPoint => new EntryPoint(EntryPoint::CONTROLLER, '/shop/cart/add', $method, AuthLevel::ANONYMOUS, 'test', 'Shop_Module', Origin::CUSTOM, 'Shop\Module\Handler', 'execute', null, null, true, null, $flags);
        $map = static fn(EntryPoint $e): SurfaceMap => new SurfaceMap(new Inventory([], true, true, false, []), [$e], [], []);
        $slices = new SliceSet([], [], [], 1, 6);
        $baseline = Baseline::fromRun($map($route('ANY')), $slices, [], [], 1, null, '2026-12-14', 'test');

        $narrowed = Comparison::compare($baseline, $map($route('POST')), $slices, 1);
        self::assertSame([], $narrowed->blockingEntries());
        self::assertSame([], $narrowed->removed);

        $flagged = Comparison::compare($baseline, $map($route('POST', ['no_owner_check'])), $slices, 1);
        self::assertCount(1, $flagged->weakened, 'Flags are still compared with the old entry.');
    }

    /** After a FitCheck upgrade with new map rules, existing entry points rated lower do not fail an unrelated pull request. */
    public function testOlderMapRulesListChangesWithoutFailing(): void
    {
        $entry = static fn(string $route, string $auth, array $flags = []): EntryPoint => new EntryPoint(EntryPoint::CONTROLLER, $route, 'GET', $auth, 'test', 'Shop_Module', Origin::CUSTOM, 'Shop\Module\Handler', 'execute', null, null, true, null, $flags);
        $map = static fn(EntryPoint ...$e): SurfaceMap => new SurfaceMap(new Inventory([], true, true, false, []), $e, [], []);
        $slices = new SliceSet([], [], [], 1, 6);
        $made = Baseline::fromRun($map($entry('/shop/orders/view', AuthLevel::CUSTOMER)), $slices, [], [], 1, null, '2026-12-14', 'test');
        $older = new Baseline($made->entries, $made->slices, [], false, 1, 1, 6, null, '2026-12-14', 'test', MapBuilder::RULES_VERSION - 1);
        $now = $map($entry('/shop/orders/view', AuthLevel::ANONYMOUS, ['no_owner_check']), $entry('/shop/orders/new', AuthLevel::ANONYMOUS));

        $comparison = Comparison::compare($older, $now, $slices, 1);
        self::assertSame([], $comparison->weakened);
        self::assertCount(1, $comparison->ruleChanges);
        self::assertSame(['/shop/orders/new'], array_map(static fn(array $b): string => $b['entry']->route, $comparison->blockingEntries()), 'A new URL open to anyone still fails.');
        self::assertStringContainsString('1 existing entry point is rated lower or listed differently under the new rules', implode(' ', $comparison->notes));

        $same = Comparison::compare($made, $now, $slices, 1);
        self::assertCount(1, $same->weakened, 'With the same rules it is a weakening, as before.');
        self::assertSame([], $same->ruleChanges);
    }

    /** Baselines written by FitCheck 1.2.0 have no map_rules_version: they were made with rules 1. */
    public function testBaselinesWithoutAMapRulesVersionAreVersionOne(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'fcb');
        $data = (new Baseline([], [], [], false, 1, 1, 6, null, '2026-12-14', '1.2.0'))->toArray();
        unset($data['map_rules_version']);
        file_put_contents($file, json_encode($data));
        try {
            self::assertSame(1, Baseline::load($file)->mapRulesVersion);
        } finally {
            unlink($file);
        }
    }

    /** Map rules 2 list a web application under pub/ as one entry: on a rules 1 baseline it is not a new URL. */
    public function testABundledAppOnAnOlderBaselineDoesNotFail(): void
    {
        $app = new EntryPoint(EntryPoint::BUNDLED_APP, '/wp/', 'ANY', AuthLevel::ANONYMOUS, 'test', '(none)', Origin::CUSTOM, null, null, 'pub/wp/wp-includes/version.php', 1, true, null, ['bundled_app']);
        $map = new SurfaceMap(new Inventory([], true, true, false, []), [$app], [], []);
        $slices = new SliceSet([], [], [], 1, 6);
        $rulesOne = new Baseline([], [], [], false, 1, 1, 6, null, '2026-12-15', '1.2.0', 1);

        $comparison = Comparison::compare($rulesOne, $map, $slices, 1);
        self::assertSame([], $comparison->blockingEntries());
        self::assertCount(1, $comparison->ruleChanges);

        $current = new Baseline([], [], [], false, 1, 1, 6, null, '2026-12-15', 'test');
        self::assertCount(1, Comparison::compare($current, $map, $slices, 1)->blockingEntries(), 'Added in a pull request, it is a new URL open to anyone.');
    }
}
