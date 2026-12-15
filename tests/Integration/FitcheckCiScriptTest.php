<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Integration;

use Magekwik\FitCheck\Repo\GitSource;
use Magekwik\FitCheck\Tests\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * docker/fitcheck-ci, run with a stub magekwik-fitcheck that prints its arguments.
 */
final class FitcheckCiScriptTest extends TestCase
{
    use TempDir;

    private string $repo;
    private string $bin;

    protected function setUp(): void
    {
        $this->repo = $this->tempDir();
        $git = fn(string ...$args) => GitSource::git($this->repo, array_merge(['-c', 'user.email=t@example.com', '-c', 'user.name=t', '-c', 'commit.gpgsign=false'], $args));
        $git('init', '-q', '-b', 'main');
        file_put_contents($this->repo . '/composer.json', '{}');
        $git('add', '-A');
        $git('commit', '-qm', 'base');
        $git('update-ref', 'refs/remotes/origin/main', 'HEAD');

        $this->bin = $this->tempDir();
        file_put_contents($this->bin . '/magekwik-fitcheck', "#!/bin/sh\nprintf '%s\\n' \"\$@\"\n");
        chmod($this->bin . '/magekwik-fitcheck', 0o755);
    }

    /**
     * @param array<string, string> $env
     * @return list<string>
     */
    private function args(array $env): array
    {
        $env += ['PATH' => $this->bin . ':' . (string) getenv('PATH'), 'HOME' => $this->tempDir(), 'FITCHECK_WORKING_DIR' => $this->repo];
        $process = proc_open(['sh', __DIR__ . '/../../docker/fitcheck-ci'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo, $env);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process));

        return array_values(array_filter(explode("\n", $out), static fn(string $l): bool => $l !== '' && !str_starts_with($l, 'MageKwik FitCheck:')));
    }

    public function testGitHubPullRequestComparesWithTheBaseBranch(): void
    {
        self::assertSame(
            ['check', '--working-dir=' . $this->repo, '--fail-on=blocked', '--reporter=auto', '--base-ref=refs/remotes/origin/main'],
            $this->args(['GITHUB_BASE_REF' => 'main']),
        );
    }

    public function testGitLabUsesTheMergeBaseSha(): void
    {
        $sha = trim(GitSource::git($this->repo, ['rev-parse', 'HEAD'])[1]);
        $args = $this->args(['CI_MERGE_REQUEST_DIFF_BASE_SHA' => $sha, 'FITCHECK_REPORTER' => 'gitlab']);
        self::assertContains('--base-ref=' . $sha, $args);
        self::assertContains('--reporter=gitlab', $args);
    }

    public function testSecurityMapWritesFilesAndSkipsVerdictFlags(): void
    {
        $args = $this->args(['FITCHECK_COMMAND' => 'security:map', 'FITCHECK_ARGS' => '--reporter=text']);
        self::assertSame(['security:map', '--working-dir=' . $this->repo, '--output-dir=fitcheck-security', '--reporter=text'], $args);
    }

    public function testSecurityAuditPassesTheStoreDirectoryForSarifPaths(): void
    {
        $args = $this->args(['FITCHECK_COMMAND' => 'security:audit']);
        self::assertSame(['security:audit', '--working-dir=' . $this->repo, '--output-dir=fitcheck-security', '--sarif-path-prefix=' . $this->repo], $args);
    }

    public function testSecurityAuditFailsTheJobOnlyWhenTheCliDoes(): void
    {
        file_put_contents($this->bin . '/magekwik-fitcheck', "#!/bin/sh\nmkdir -p fitcheck-security\necho '## compared' > fitcheck-security/report.md\nexit 1\n");
        $summary = $this->tempDir() . '/summary.md';
        $env = ['PATH' => $this->bin . ':' . (string) getenv('PATH'), 'HOME' => $this->tempDir(), 'FITCHECK_WORKING_DIR' => $this->repo, 'FITCHECK_COMMAND' => 'security:audit', 'GITHUB_STEP_SUMMARY' => $summary];
        $process = proc_open(['sh', __DIR__ . '/../../docker/fitcheck-ci'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo, $env);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(1, proc_close($process));
        self::assertStringContainsString('## compared', (string) file_get_contents($summary), 'The report still reaches the job summary.');
    }

    public function testOutsideAPullRequestItScans(): void
    {
        self::assertSame('scan', $this->args([])[0]);
    }

    public function testSettingsAndExtraFlagsArePassedThrough(): void
    {
        $args = $this->args(['FITCHECK_COMMAND' => 'scan', 'FITCHECK_FAIL_ON' => 'review', 'FITCHECK_ARGS' => '--strict --advisories']);
        self::assertSame(['scan', '--working-dir=' . $this->repo, '--fail-on=review', '--reporter=auto', '--strict', '--advisories'], $args);
    }

    public function testAMissingBaseThatCannotBeFetchedStillRunsAndLetsTheCliExplain(): void
    {
        $args = $this->args(['BITBUCKET_PR_DESTINATION_BRANCH' => 'develop']);
        self::assertContains('--base-ref=refs/remotes/origin/develop', $args);
    }
}
