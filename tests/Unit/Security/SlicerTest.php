<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Security;

use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Slice\SinkCatalogue;
use Magekwik\FitCheck\Security\Slice\Slicer;
use Magekwik\FitCheck\Security\Slice\SliceSet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Stage 3 against the benchmark store: every module, vulnerable or guarded, must reach its sink class. */
final class SlicerTest extends TestCase
{
    private const BENCHMARK = __DIR__ . '/../../fixtures/security/benchmark';
    private const EXPOSED = __DIR__ . '/../../fixtures/security/store-exposed';

    /** @var array<string, SliceSet> */
    private static array $sets = [];

    private static function slices(string $dir): SliceSet
    {
        if (!isset(self::$sets[$dir])) {
            $map = (new MapBuilder())->build($dir);
            self::assertNotNull($map->context);
            self::$sets[$dir] = (new Slicer($map->context, SinkCatalogue::load(DataPaths::bundledDir() . '/security/sinks.yaml')))->slice($map->entries);
        }

        return self::$sets[$dir];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function benchmarkModules(): array
    {
        $expected = json_decode((string) file_get_contents(self::BENCHMARK . '/expected.json'), true);
        $out = [];
        foreach ($expected['modules'] as $module => $case) {
            $out[$module] = [$module, $case['sink_class']];
        }

        return $out;
    }

    #[DataProvider('benchmarkModules')]
    public function testEveryBenchmarkModuleReachesItsSinkClass(string $module, string $sinkClass): void
    {
        foreach (self::slices(self::BENCHMARK)->slices as $slice) {
            if ($slice->entry->module === 'Bench_' . $module) {
                self::assertContains($sinkClass, $slice->sinkClasses());

                return;
            }
        }
        self::fail('No slice for Bench_' . $module);
    }

    public function testOneSlicePerBenchmarkModule(): void
    {
        self::assertCount(24, self::slices(self::BENCHMARK)->slices, 'template filter calls inside a handler are not sliced twice');
    }

    public function testSlicesFollowCallsIntoPreferredClasses(): void
    {
        foreach (self::slices(self::BENCHMARK)->slices as $slice) {
            if ($slice->entry->module === 'Bench_OwnershipVuln') {
                self::assertSame('Bench\OwnershipVuln\Model\Address', $slice->excerpts[0]['class']);
                self::assertSame('ownership', $slice->sinks[0]->sinkClass);
                self::assertStringContainsString('orderRepository->get($orderId)', $slice->sinks[0]->code);

                return;
            }
        }
        self::fail('No ownership slice');
    }

    public function testExcerptsAreNumberedAndSourcesRecorded(): void
    {
        foreach (self::slices(self::BENCHMARK)->slices as $slice) {
            if ($slice->entry->module === 'Bench_SqlVuln') {
                self::assertMatchesRegularExpression('/^\s+\d+\| /', $slice->excerpts[0]['code']);
                self::assertStringContainsString("getParam('sku')", $slice->sources[0]['code']);
                self::assertStringStartsWith('sl-', $slice->id());
                self::assertSame(16, strlen($slice->hash()));

                return;
            }
        }
        self::fail('No SQL slice');
    }

    public function testAdminAndUnresolvedEntriesAreNotSliced(): void
    {
        $set = self::slices(self::EXPOSED);
        foreach ($set->slices as $slice) {
            self::assertNotSame('admin', $slice->entry->auth);
        }
        $skipped = array_map(static fn(array $s): string => $s['entry']->display(), $set->skipped);
        self::assertContains('GET /rest/V1/blog/stats', $skipped);
        $template = array_filter($set->slices, static fn($s): bool => $s->entry->type === EntryPoint::TEMPLATE_DIRECTIVE);
        self::assertCount(1, $template, 'a template call no request slice covers is sliced on its own');
    }

    public function testSlicesJsonShape(): void
    {
        $data = self::slices(self::BENCHMARK)->toArray('test');
        self::assertSame(1, $data['schema_version']);
        self::assertSame(6, $data['depth']);
        self::assertSame(24, $data['counts']['slices']);
        self::assertSame(2, $data['counts']['by_sink_class']['ownership']);
    }
}
