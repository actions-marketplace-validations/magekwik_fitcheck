<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Command;

use Magekwik\FitCheck\Command\SecurityAuditCommand;
use Magekwik\FitCheck\Security\AuthLevel;
use Magekwik\FitCheck\Security\Baseline\Baseline;
use Magekwik\FitCheck\Security\Baseline\Comparison;
use Magekwik\FitCheck\Security\EntryPoint;
use Magekwik\FitCheck\Security\Inventory\Inventory;
use Magekwik\FitCheck\Security\Origin;
use Magekwik\FitCheck\Security\SurfaceMap;
use PHPUnit\Framework\TestCase;

/** The "FitCheck · Security" line in a Bitbucket pull request's builds panel. */
final class SecurityAuditStatusLineTest extends TestCase
{
    private static function map(): SurfaceMap
    {
        $open = new EntryPoint(EntryPoint::CONTROLLER, '/shop/a/b', 'GET', AuthLevel::ANONYMOUS, 'test', 'Shop_Module', Origin::CUSTOM, 'Shop\Module\A', 'execute', null, null, true, null);

        return new SurfaceMap(new Inventory([], true, true, false, []), [$open], [], []);
    }

    private static function comparison(int $unchanged): Comparison
    {
        return new Comparison(new Baseline([], [], [], false, 1, 1, 6, null, '2026-12-15', 'test'), [], [], [], [], [], [], [], $unchanged);
    }

    public function testLines(): void
    {
        self::assertSame([true, 'Passed · 0 new items need a decision · 19 paths unchanged'], SecurityAuditCommand::statusLine(self::comparison(19), 0, false, self::map()));
        self::assertSame([false, 'Failed · 4 new items need a decision'], SecurityAuditCommand::statusLine(self::comparison(19), 4, true, self::map()));
        self::assertSame([true, 'To review · 1 new item needs a decision'], SecurityAuditCommand::statusLine(self::comparison(19), 1, false, self::map()), 'without --fail-on-new it does not fail');
        self::assertSame([true, 'Mapped · 1 entry point open to anyone in custom and private code (no baseline to compare with)'], SecurityAuditCommand::statusLine(null, 0, false, self::map()));
    }
}
