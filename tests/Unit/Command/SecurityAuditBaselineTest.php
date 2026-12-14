<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Command;

use Magekwik\FitCheck\Application;
use Magekwik\FitCheck\Tests\TempDir;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * security:audit with a baseline: a pull request sends only new or changed slices to the model and
 * fails only on something new. The store is the 24-module benchmark; "main" lacks Bench_SqlVuln and
 * the pull request adds it back.
 */
final class SecurityAuditBaselineTest extends TestCase
{
    use TempDir;

    private const BENCHMARK = __DIR__ . '/../../fixtures/security/benchmark';

    private string $dir;
    private string $store;
    private string $held;
    private string $baseline;
    private string $model;

    protected function setUp(): void
    {
        $this->dir = $this->tempDir();
        $this->store = $this->dir . '/store';
        self::copy(self::BENCHMARK, $this->store);
        $this->held = $this->dir . '/SqlVuln';
        rename($this->store . '/app/code/Bench/SqlVuln', $this->held);
        $this->baseline = $this->dir . '/.fitcheck/security-baseline.json';

        file_put_contents($this->dir . '/clean.json', '{"result": "no_finding", "reason": "Stub: nothing found.", "findings": []}');
        file_put_contents($this->dir . '/finding.json', (string) json_encode([
            'result' => 'finding',
            'reason' => 'Stub: the id parameter is concatenated into SQL.',
            'findings' => [[
                'class' => 'sql_injection',
                'sink' => ['file' => 'app/code/Bench/SqlVuln/Controller/Index/Index.php', 'line' => 20],
                'input_path' => ['id parameter', 'query()'],
                'hypothesis' => 'The id parameter reaches a raw query.',
                'proof_plan' => 'Send a quote in id and look for a database error.',
                'confidence' => 'high',
            ]],
        ]));
        // Counts its calls, and answers with a finding only for the SqlVuln slice.
        $this->model = sprintf(
            'p=$(cat); echo call >> %1$s/calls; case "$p" in *SqlVuln*) cat %1$s/finding.json;; *) cat %1$s/clean.json;; esac',
            $this->dir,
        );
    }

    private static function copy(string $from, string $to): void
    {
        mkdir($to, 0o777, true);
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            $target = $to . substr($item->getPathname(), strlen($from));
            $item->isDir() ? @mkdir($target, 0o777, true) : copy($item->getPathname(), $target);
        }
    }

    private function addSqlVuln(): void
    {
        rename($this->held, $this->store . '/app/code/Bench/SqlVuln');
    }

    private function calls(): int
    {
        $log = $this->dir . '/calls';

        return is_file($log) ? count(file($log) ?: []) : 0;
    }

    /**
     * @param array<string, mixed> $options
     */
    private function audit(array $options, string $out = 'out'): CommandTester
    {
        $tester = new CommandTester((new Application())->find('security:audit'));
        $tester->execute(['--working-dir' => $this->store, '--output-dir' => $this->dir . '/' . $out] + $options);

        return $tester;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true);
        self::assertIsArray($data);

        return $data;
    }

    private function makeBaseline(bool $offline = false): void
    {
        $options = ['--baseline' => $this->baseline, '--update-baseline' => true];
        $options += $offline ? ['--offline' => true] : ['--ai-command' => $this->model];
        self::assertSame(0, $this->audit($options, 'main')->getStatusCode());
    }

    private function pullRequest(string $out = 'pr'): CommandTester
    {
        return $this->audit(['--baseline' => $this->baseline, '--fail-on-new' => true, '--ai-command' => $this->model], $out);
    }

    public function testAnUnchangedPullRequestSendsNothingToTheModel(): void
    {
        $this->makeBaseline();
        self::assertSame(23, $this->calls());
        $baseline = $this->json($this->baseline);
        self::assertCount(23, $baseline['slices']);
        self::assertSame('no_finding', array_values($baseline['slices'])[0]['verdict']);
        self::assertStringNotContainsString('class Index', (string) file_get_contents($this->baseline), 'The baseline holds no source code.');

        $tester = $this->pullRequest();
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(23, $this->calls(), 'Unchanged slices keep their verdict.');
        self::assertStringContainsString('0 new items need a decision. Slices: 0 new or changed, 23 unchanged.', $tester->getDisplay());
    }

    public function testANewOpenEntryPointAndFindingFailTheCheckAndOnlyTheNewSliceIsAudited(): void
    {
        $this->makeBaseline();
        $this->addSqlVuln();

        $tester = $this->pullRequest();
        self::assertSame(1, $tester->getStatusCode());
        self::assertSame(24, $this->calls(), 'Only the new slice went to the model.');
        $comparison = $this->json($this->dir . '/pr/comparison.json');
        self::assertSame(2, $comparison['blocking']);
        self::assertSame('GET /benchsqlvuln/index/index', $comparison['blocking_entries'][0]['entry']);
        self::assertStringContainsString('anyone can call it without logging in', $comparison['blocking_entries'][0]['reason']);
        $report = (string) file_get_contents($this->dir . '/pr/report.md');
        self::assertStringContainsString('**2 new items need a decision.**', $report);
        self::assertStringContainsString('### New candidate findings', $report);
        self::assertStringNotContainsString("\u{2014}", $report);
    }

    public function testCommittingTheUpdatedBaselineAcceptsTheChangeAndKeepsDecisions(): void
    {
        $this->makeBaseline();
        $this->addSqlVuln();
        $this->pullRequest();
        $fingerprint = $this->json($this->dir . '/pr/findings.json')['findings'][0]['fingerprint'];

        // The developer records a decision, then updates the baseline in the branch.
        $baseline = $this->json($this->baseline);
        $baseline['decisions'] = [$fingerprint => ['status' => 'false_positive', 'note' => 'id is cast to int upstream']];
        file_put_contents($this->baseline, (string) json_encode($baseline));
        $this->makeBaseline();
        self::assertSame(25, $this->calls(), 'Updating audits only the slice the baseline did not have.');
        self::assertSame('false_positive', $this->json($this->baseline)['decisions'][$fingerprint]['status']);

        $tester = $this->pullRequest('pr2');
        self::assertSame(0, $tester->getStatusCode());
        self::assertSame(25, $this->calls());
        $finding = $this->json($this->dir . '/pr2/findings.json')['findings'][0];
        self::assertSame('false_positive', $finding['status']);
        self::assertStringContainsString('marked false positive in the baseline', (string) file_get_contents($this->dir . '/pr2/report.md'));
    }

    public function testAnOfflineBaselineLeavesUnchangedSlicesForTheNextUpdate(): void
    {
        $this->makeBaseline(offline: true);
        self::assertSame('not_audited', array_values($this->json($this->baseline)['slices'])[0]['verdict']);

        self::assertSame(0, $this->pullRequest()->getStatusCode());
        self::assertSame(0, $this->calls(), 'A pull request audits only what it changed.');

        $this->makeBaseline();
        self::assertSame(23, $this->calls());
    }

    public function testAnEntryPointThatLostItsLoginCheckIsWeakened(): void
    {
        $this->makeBaseline(offline: true);
        $baseline = $this->json($this->baseline);
        foreach ($baseline['entries'] as $id => $entry) {
            if ($entry['entry'] === 'GET /benchsqlsafe/index/index') {
                $baseline['entries'][$id]['auth'] = 'customer';
            }
        }
        $baseline['decisions'] = new \stdClass();
        file_put_contents($this->baseline, (string) json_encode($baseline));

        $tester = $this->audit(['--baseline' => $this->baseline, '--fail-on-new' => true, '--offline' => true]);
        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('GET /benchsqlsafe/index/index [Bench_SqlSafe]: it was customer only and is now open to anyone', $tester->getDisplay());
    }

    public function testAcceptedEntryPointsDoNotFail(): void
    {
        $this->makeBaseline(offline: true);
        $this->addSqlVuln();
        $first = $this->audit(['--baseline' => $this->baseline, '--fail-on-new' => true, '--offline' => true]);
        self::assertSame(1, $first->getStatusCode());
        $id = $this->json($this->dir . '/out/comparison.json')['blocking_entries'][0]['id'];

        $baseline = $this->json($this->baseline);
        $baseline['decisions'] = [$id => ['status' => 'accepted', 'note' => 'public search endpoint']];
        file_put_contents($this->baseline, (string) json_encode($baseline));
        self::assertSame(0, $this->audit(['--baseline' => $this->baseline, '--fail-on-new' => true, '--offline' => true])->getStatusCode());
    }

    public function testFailOnNewNeedsABaseline(): void
    {
        $tester = $this->audit(['--fail-on-new' => true, '--offline' => true]);
        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('--fail-on-new needs --baseline', $tester->getDisplay());
    }

    public function testAMissingBaselineIsANoteNotAPass(): void
    {
        $tester = $this->audit(['--baseline' => $this->baseline, '--fail-on-new' => true, '--offline' => true]);
        self::assertSame(0, $tester->getStatusCode());
        self::assertStringContainsString('No baseline at ' . $this->baseline . ', so nothing was compared', $tester->getDisplay());
        self::assertStringContainsString('No baseline at', (string) file_get_contents($this->dir . '/out/report.md'));
    }

    public function testAnInvalidBaselineIsAUsageError(): void
    {
        mkdir(dirname($this->baseline));
        file_put_contents($this->baseline, '{"schema_version": 1}');
        $tester = $this->audit(['--baseline' => $this->baseline, '--offline' => true]);
        self::assertSame(2, $tester->getStatusCode());
        self::assertStringContainsString('is not valid', $tester->getDisplay());
    }
}
