<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Tests\Unit\Command;

use Magekwik\FitCheck\Application;
use Magekwik\FitCheck\Check\MK010BotConfig;
use Magekwik\FitCheck\Config\ConfigLoader;
use Magekwik\FitCheck\Init\CiSetup;
use Magekwik\FitCheck\Init\Platform;
use Magekwik\FitCheck\Init\YamlInsert;
use Magekwik\FitCheck\Tests\TempDir;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Yaml\Yaml;

/**
 * init: one-time setup of a store (docs/setup.md). Config with the local stack Git cannot see,
 * the CI step for the detected platform, the update bot's Magento rules; idempotent; no network.
 */
final class InitCommandTest extends TestCase
{
    use TempDir;

    private const WARDEN_ENV = "WARDEN_ENV_TYPE=magento2\nWARDEN_OPENSEARCH=1\nOPENSEARCH_VERSION=2.19\nMYSQL_DISTRIBUTION=mariadb\nMYSQL_DISTRIBUTION_VERSION=11.4\nPHP_VERSION=8.4\nREDIS_VERSION=7.2\nSOME_API_TOKEN=secret-value\n";

    /**
     * @param array<string, mixed> $args
     * @param list<string>|null $inputs answers; null runs non-interactive, as in docker run without -it
     */
    private function init(array $args, ?array $inputs = null): CommandTester
    {
        $tester = new CommandTester((new Application())->find('init'));
        if ($inputs !== null) {
            $tester->setInputs($inputs);
        }
        self::assertSame(0, $tester->execute($args, ['interactive' => $inputs !== null]));

        return $tester;
    }

    private function repo(?string $remote = null, string $ignore = ".env\n"): string
    {
        $dir = $this->tempDir();
        exec('git init -q ' . escapeshellarg($dir));
        file_put_contents($dir . '/.gitignore', $ignore);
        if ($remote !== null) {
            exec(sprintf('git -C %s remote add origin %s', escapeshellarg($dir), escapeshellarg($remote)));
        }

        return $dir;
    }

    /** @return array<string, array<string, string>> */
    private static function environments(string $dir): array
    {
        return (new ConfigLoader())->load((string) file_get_contents($dir . '/.magekwik-fitcheck.yml'))->environments;
    }

    public function testCopiesTheLocalStackFromAnIgnoredWardenEnvAndNothingElse(): void
    {
        $dir = $this->repo('git@github.com:acme/store.git');
        file_put_contents($dir . '/.env', self::WARDEN_ENV);
        $tester = $this->init(['--working-dir' => $dir]);

        self::assertSame(['local' => ['php' => '8.4', 'opensearch' => '2.19', 'redis' => '7.2', 'mariadb' => '11.4']], self::environments($dir));
        $config = (string) file_get_contents($dir . '/.magekwik-fitcheck.yml');
        self::assertStringNotContainsString('secret-value', $config);
        self::assertStringNotContainsString('TOKEN', $config);
        self::assertStringContainsString('  # production:', $config, 'production is never written without a person confirming it');
        self::assertStringContainsString('Production versions are not declared', $tester->getDisplay());
    }

    public function testACommittedWardenEnvIsNotCopiedBecauseCiAlreadyReadsIt(): void
    {
        $dir = $this->repo(null, '');
        file_put_contents($dir . '/.env', self::WARDEN_ENV);
        $this->init(['--working-dir' => $dir, '--no-ci' => true]);

        self::assertSame([], self::environments($dir));
    }

    /** Found setting up a real store from a git worktree in Docker: its .git pointed outside the mount. */
    public function testARepositoryGitCannotReadSaysItCouldNotTell(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/.git', "gitdir: /nowhere/.git/worktrees/store\n");
        file_put_contents($dir . '/.env', self::WARDEN_ENV);
        $tester = $this->init(['--working-dir' => $dir, '--no-ci' => true]);

        self::assertSame('8.4', self::environments($dir)['local']['php']);
        $config = (string) file_get_contents($dir . '/.magekwik-fitcheck.yml');
        self::assertStringNotContainsString('which Git does not track', $config);
        self::assertStringContainsString('Git could not read this repository when init ran: if .env is committed, delete this block', $config);
        self::assertStringContainsString('Git could not read this repository, so init could not tell whether .env is committed', preg_replace('/\s+/', ' ', $tester->getDisplay()) ?? '');
    }

    public function testAFolderOutsideGitKeepsTheLocalStack(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/.env', self::WARDEN_ENV);
        $this->init(['--working-dir' => $dir, '--no-ci' => true]);

        self::assertSame('8.4', self::environments($dir)['local']['php']);
    }

    public function testAsksForProductionOfferingTheLocalValues(): void
    {
        $dir = $this->repo();
        file_put_contents($dir . '/.env', self::WARDEN_ENV);
        // In order: PHP Enter takes 8.4; MariaDB typed 11.8; MySQL nothing; OpenSearch "-" skips the offered
        // 2.19; Elasticsearch, Valkey nothing; Redis Enter takes 7.2; RabbitMQ, Varnish nothing.
        $tester = $this->init(['--working-dir' => $dir, '--platform' => 'github'], ['', '11.8', '', '-', '', '', '', '', '']);

        $environments = self::environments($dir);
        self::assertSame(['php' => '8.4', 'mariadb' => '11.8', 'redis' => '7.2'], $environments['production']);
        self::assertSame('2.19', $environments['local']['opensearch']);
        self::assertStringContainsString('PHP [8.4, from .env]', $tester->getDisplay());
        self::assertStringNotContainsString('Production versions are not declared', $tester->getDisplay());
    }

    public function testWritesTheGitHubWorkflowOnceAndKeepsEverythingOnTheSecondRun(): void
    {
        $dir = $this->repo('https://github.com/acme/store.git');
        $first = $this->init(['--working-dir' => $dir]);
        $workflow = $dir . '/.github/workflows/magekwik-fitcheck.yml';

        $data = Yaml::parseFile($workflow);
        self::assertIsArray($data);
        self::assertSame('magekwik/fitcheck@v1', $data['jobs']['fitcheck']['steps'][1]['uses']);
        self::assertSame('write', $data['permissions']['pull-requests']);
        self::assertStringContainsString(sprintf("git -C '%s' add .magekwik-fitcheck.yml .github/workflows/magekwik-fitcheck.yml", realpath($dir)), $first->getDisplay());

        file_put_contents($dir . '/.magekwik-fitcheck.yml', "fail-on: review\n");
        $second = $this->init(['--working-dir' => $dir]);
        self::assertSame("fail-on: review\n", file_get_contents($dir . '/.magekwik-fitcheck.yml'));
        self::assertStringContainsString('Nothing to change', $second->getDisplay());
        self::assertCount(1, glob($dir . '/.github/workflows/*') ?: []);
    }

    public function testAWorkflowNamedYamlCountsAsAlreadySetUp(): void
    {
        $dir = $this->repo('https://github.com/acme/store.git');
        mkdir($dir . '/.github/workflows', 0o777, true);
        file_put_contents($dir . '/.github/workflows/checks.yaml', "jobs:\n  x:\n    steps:\n      - uses: magekwik/fitcheck@v1\n");
        $tester = $this->init(['--working-dir' => $dir]);

        self::assertStringContainsString('.github/workflows/checks.yaml', $tester->getDisplay());
        self::assertFileDoesNotExist($dir . '/.github/workflows/magekwik-fitcheck.yml');
    }

    /** The Docker image runs PHP on Alpine (musl), which does not define GLOB_BRACE; 1.1.0 crashed on it. */
    public function testSourceAvoidsConstantsMuslDoesNotDefine(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__ . '/../../../src', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $code = (string) preg_replace('#//[^\n]*|/\*.*?\*/#s', '', (string) file_get_contents($file->getPathname()));
                self::assertStringNotContainsString('GLOB_BRACE', $code, $file->getPathname());
            }
        }
    }

    public function testFromTheRepositoryRootTheGitCommandsArePlain(): void
    {
        $dir = $this->repo('https://github.com/acme/store.git');
        mkdir($dir . '/magento');
        $cwd = (string) getcwd();
        chdir($dir);
        try {
            $display = $this->init(['--working-dir' => 'magento'])->getDisplay();
        } finally {
            chdir($cwd);
        }
        self::assertStringContainsString('  git add magento/.magekwik-fitcheck.yml .github/workflows/magekwik-fitcheck.yml', $display);
        self::assertStringContainsString('  git push', $display);
    }

    public function testAMagentoFolderInsideTheRepoGetsTheConfigThereAndTheCiAtTheRoot(): void
    {
        $root = $this->repo('git@github-work:acme/store.git');
        mkdir($root . '/magento');
        file_put_contents($root . '/magento/.env', self::WARDEN_ENV);
        $this->init(['--working-dir' => $root . '/magento']);

        self::assertFileExists($root . '/magento/.magekwik-fitcheck.yml');
        self::assertSame('8.4', self::environments($root . '/magento')['local']['php']);
        $data = Yaml::parseFile($root . '/.github/workflows/magekwik-fitcheck.yml');
        self::assertIsArray($data);
        self::assertSame('magento', $data['jobs']['fitcheck']['steps'][1]['with']['working-directory']);
    }

    public function testGitLabDotComGetsTheComponentAndOtherHostsTheTemplate(): void
    {
        $dir = $this->repo('git@gitlab.com:acme/store.git');
        $this->init(['--working-dir' => $dir]);
        $data = Yaml::parseFile($dir . '/.gitlab-ci.yml');
        self::assertIsArray($data);
        self::assertSame('$CI_SERVER_FQDN/magekwik/fitcheck/check@1', $data['include'][0]['component']);

        $dir = $this->repo('https://gitlab.example.com/acme/store.git');
        mkdir($dir . '/magento');
        $this->init(['--working-dir' => $dir . '/magento']);
        $data = Yaml::parseFile($dir . '/.gitlab-ci.yml');
        self::assertIsArray($data);
        self::assertSame(CiSetup::GITLAB_TEMPLATE, $data['include'][0]['remote']);
        self::assertSame('magento', $data['variables']['FITCHECK_WORKING_DIR']);
    }

    public function testAddsToAnExistingGitLabFileAndKeepsItsComments(): void
    {
        $dir = $this->repo();
        file_put_contents($dir . '/.gitlab-ci.yml', "# our pipeline\nstages: [build]\n\ninclude:\n    - local: ci/build.yml   # keep me\n\nbuild:\n  stage: build\n  script: [make]\n");
        $tester = $this->init(['--working-dir' => $dir]);

        $content = (string) file_get_contents($dir . '/.gitlab-ci.yml');
        self::assertStringContainsString('# keep me', $content);
        $data = YamlInsert::parse($content);
        self::assertIsArray($data);
        self::assertSame('ci/build.yml', $data['include'][1]['local']);
        self::assertSame('blocked', $data['include'][0]['inputs']['fail-on']);
        self::assertStringContainsString('updated', $tester->getDisplay());

        $dir = $this->repo();
        file_put_contents($dir . '/.gitlab-ci.yml', "build:\n  script: [make]\n");
        $this->init(['--working-dir' => $dir]);
        $data = YamlInsert::parse((string) file_get_contents($dir . '/.gitlab-ci.yml'));
        self::assertIsArray($data);
        self::assertSame(['make'], $data['build']['script']);
        self::assertArrayHasKey('component', $data['include'][0]);
    }

    public function testLeavesAGitLabFileItCannotChangeSafelyAndPrintsTheSnippet(): void
    {
        $dir = $this->repo();
        $original = "include: 'ci/build.yml'\n";
        file_put_contents($dir . '/.gitlab-ci.yml', $original);
        $tester = $this->init(['--working-dir' => $dir]);

        self::assertSame($original, file_get_contents($dir . '/.gitlab-ci.yml'));
        self::assertStringContainsString('to do', $tester->getDisplay());
        self::assertStringContainsString('component: $CI_SERVER_FQDN/magekwik/fitcheck/check@1', $tester->getDisplay());
    }

    public function testBitbucketGetsAPullRequestPipeline(): void
    {
        $dir = $this->repo('git@bitbucket.org:acme/store.git');
        $this->init(['--working-dir' => $dir]);
        $data = Yaml::parseFile($dir . '/bitbucket-pipelines.yml');
        self::assertIsArray($data);
        self::assertSame('docker://magekwik/fitcheck-pipe:1', $data['pipelines']['pull-requests']['**'][0]['step']['script'][0]['pipe']);
        self::assertSame(['BITBUCKET_ACCESS_TOKEN' => '$FITCHECK_ACCESS_TOKEN'], $data['pipelines']['pull-requests']['**'][0]['step']['script'][0]['variables'], 'the builds line needs the token; an unset variable is ignored');

        $dir = $this->repo();
        file_put_contents($dir . '/bitbucket-pipelines.yml', "image: php:8.3\npipelines:\n    default:\n        - step:\n            script: [make]\n");
        $this->init(['--working-dir' => $dir]);
        $data = Yaml::parseFile($dir . '/bitbucket-pipelines.yml');
        self::assertIsArray($data);
        self::assertSame(['make'], $data['pipelines']['default'][0]['step']['script']);
        self::assertArrayHasKey('**', $data['pipelines']['pull-requests']);

        $dir = $this->repo();
        $original = "pipelines:\n  pull-requests:\n    '**':\n      - step:\n          script: [make test]\n";
        file_put_contents($dir . '/bitbucket-pipelines.yml', $original);
        $tester = $this->init(['--working-dir' => $dir]);
        self::assertSame($original, file_get_contents($dir . '/bitbucket-pipelines.yml'));
        self::assertStringContainsString('add this step', $tester->getDisplay());
    }

    public function testAddsTheRenovatePresetToPlainJsonAndKeepsItsLayout(): void
    {
        $dir = $this->repo();
        file_put_contents($dir . '/renovate.json', "{\n    \"extends\": [\"config:recommended\"],\n    \"labels\": [],\n    \"lockFileMaintenance\": {}\n}\n");
        $this->init(['--working-dir' => $dir, '--no-ci' => true]);

        $content = (string) file_get_contents($dir . '/renovate.json');
        self::assertStringContainsString("\n    \"extends\"", $content, 'four-space indent kept');
        self::assertStringContainsString('"lockFileMaintenance": {}', $content, 'empty objects stay objects');
        $config = json_decode($content, true);
        self::assertIsArray($config);
        self::assertSame(['config:recommended', MK010BotConfig::RENOVATE_PRESET], $config['extends']);

        $tester = $this->init(['--working-dir' => $dir, '--no-ci' => true]);
        self::assertStringContainsString('already extends a Magento preset', $tester->getDisplay());
    }

    public function testRenovateJson5AndDependabotGetInstructionsNotEdits(): void
    {
        $dir = $this->repo();
        file_put_contents($dir . '/renovate.json5', "{\n  // ours\n  extends: ['config:recommended'],\n}\n");
        mkdir($dir . '/.github');
        file_put_contents($dir . '/.github/dependabot.yml', "version: 2\nupdates:\n  - package-ecosystem: composer\n    directory: /\n");
        $tester = $this->init(['--working-dir' => $dir, '--no-ci' => true]);

        self::assertStringContainsString('// ours', (string) file_get_contents($dir . '/renovate.json5'));
        self::assertStringNotContainsString('magento', (string) file_get_contents($dir . '/.github/dependabot.yml'));
        self::assertStringContainsString(MK010BotConfig::RENOVATE_PRESET, $tester->getDisplay());
        self::assertStringContainsString(MK010BotConfig::DEPENDABOT_SNIPPET, $tester->getDisplay());
    }

    public function testDryRunWritesNothing(): void
    {
        $dir = $this->repo('https://github.com/acme/store.git');
        file_put_contents($dir . '/.env', self::WARDEN_ENV);
        file_put_contents($dir . '/renovate.json', "{}\n");
        $tester = $this->init(['--working-dir' => $dir, '--dry-run' => true]);

        self::assertFileDoesNotExist($dir . '/.magekwik-fitcheck.yml');
        self::assertDirectoryDoesNotExist($dir . '/.github');
        self::assertSame("{}\n", file_get_contents($dir . '/renovate.json'));
        self::assertStringContainsString('would write', $tester->getDisplay());
        self::assertStringContainsString('Dry run: nothing was written.', $tester->getDisplay());
    }

    public function testNoPlatformFoundAsksForOne(): void
    {
        $dir = $this->repo('https://git.example.com/acme/store.git');
        $tester = $this->init(['--working-dir' => $dir]);

        self::assertStringContainsString('--platform=github, gitlab or bitbucket', $tester->getDisplay());
        self::assertSame(2, (new CommandTester((new Application())->find('init')))->execute(['--working-dir' => $dir, '--platform' => 'jenkins']));
    }

    public function testReadsTheOriginHostFromEveryUrlForm(): void
    {
        foreach ([
            'https://github.com/acme/store.git' => 'github.com',
            'https://user@bitbucket.org/acme/store.git' => 'bitbucket.org',
            'ssh://git@gitlab.example.com:2222/acme/store.git' => 'gitlab.example.com',
            'git@ssh.bitbucket.org:acme/store.git' => 'ssh.bitbucket.org',
            'git@github-work:acme/store.git' => 'github-work',
        ] as $url => $host) {
            $dir = $this->repo($url);
            self::assertSame($host, Platform::originHost($dir), $url);
        }
        self::assertSame(Platform::GITHUB, Platform::detect($this->repo('git@github-work:acme/store.git'))->name);
        self::assertNull(Platform::originHost($this->tempDir()));
    }

    public function testFindsTheRemoteFromAGitWorktree(): void
    {
        $main = $this->repo('git@gitlab.com:acme/store.git');
        exec(sprintf('git -C %1$s -c user.name=t -c user.email=t@example.invalid commit -q --allow-empty -m init && git -C %1$s worktree add -q %2$s 2>&1', escapeshellarg($main), escapeshellarg($main . '-wt')));
        $this->tempDirs[] = $main . '-wt';

        self::assertSame(Platform::GITLAB, Platform::detect($main . '-wt')->name);
    }
}
