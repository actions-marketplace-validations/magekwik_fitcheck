<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Command;

use Magekwik\FitCheck\Application;
use Magekwik\FitCheck\Tests\TempDir;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class SecurityMapCommandTest extends TestCase
{
    use TempDir;

    private const EXPOSED = __DIR__ . '/../../fixtures/security/store-exposed';

    /**
     * @param array<string, mixed> $input
     */
    private function map(array $input): CommandTester
    {
        $tester = new CommandTester((new Application())->find('security:map'));
        $tester->execute($input);

        return $tester;
    }

    public function testTextListsAnonymousEntryPointsWithFlags(): void
    {
        $tester = $this->map(['--working-dir' => self::EXPOSED]);
        self::assertSame(0, $tester->getStatusCode());
        $display = $tester->getDisplay();
        self::assertStringContainsString('Anonymous entry points in custom and private modules: 15', $display);
        self::assertStringContainsString('POST /blog/post/like', $display);
        self::assertStringContainsString('CSRF check switched off', $display);
        self::assertStringContainsString('Disabled modules, not mapped (1): Shop_Old', $display);
        self::assertStringNotContainsString("\u{2014}", $display);
    }

    public function testMarkdownIsTheJobSummary(): void
    {
        $display = $this->map(['--working-dir' => self::EXPOSED, '--reporter' => 'markdown'])->getDisplay();
        self::assertStringContainsString('**25 entry points in custom and private modules, 15 anonymous.**', $display);
        self::assertStringContainsString('1 private module was not mapped because vendor/ is not installed', $display);
        self::assertStringContainsString('| Private (paid or Marketplace), 1 module not mapped | 3 |', $display);
        self::assertStringContainsString('1 webhook-like entry point with no visible signature or secret check', $display);
        self::assertStringNotContainsString("\u{2014}", $display);
    }

    public function testOutputDirGetsTheStageFiles(): void
    {
        $dir = $this->tempDir() . '/out';
        $tester = $this->map(['--working-dir' => self::EXPOSED, '--reporter' => 'json', '--output-dir' => $dir]);
        self::assertSame(0, $tester->getStatusCode());
        foreach (['inventory.json', 'entrypoints.json', 'summary.md'] as $file) {
            self::assertFileExists($dir . '/' . $file);
        }
        $entrypoints = json_decode((string) file_get_contents($dir . '/entrypoints.json'), true);
        self::assertIsArray($entrypoints);
        self::assertSame(1, $entrypoints['schema_version']);
        self::assertSame(['Shop_Old'], $entrypoints['disabled_modules']);
        self::assertSame(json_decode($tester->getDisplay(), true), $entrypoints);
        $inventory = json_decode((string) file_get_contents($dir . '/inventory.json'), true);
        self::assertIsArray($inventory);
        self::assertSame(['custom' => 2, 'private' => 2, 'public' => 1, 'core' => 1], $inventory['counts']);
    }

    public function testUnknownReporterIsAUsageError(): void
    {
        self::assertSame(2, $this->map(['--working-dir' => self::EXPOSED, '--reporter' => 'sarif'])->getStatusCode());
    }

    public function testMissingWorkingDirIsAUsageError(): void
    {
        self::assertSame(2, $this->map(['--working-dir' => '/no/such/dir'])->getStatusCode());
    }
}
