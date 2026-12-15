<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Command;

use Magekwik\FitCheck\Check\Labels;
use Magekwik\FitCheck\Config\Config;
use Magekwik\FitCheck\Config\ConfigLoader;
use Magekwik\FitCheck\Detect\ImageMap;
use Magekwik\FitCheck\Detect\Stack\StackScanner;
use Magekwik\FitCheck\Detect\StackFact;
use Magekwik\FitCheck\Init\BotSetup;
use Magekwik\FitCheck\Init\CiSetup;
use Magekwik\FitCheck\Init\Platform;
use Magekwik\FitCheck\Init\Step;
use Magekwik\FitCheck\Repo\DirectorySource;
use Magekwik\FitCheck\Repo\GitException;
use Magekwik\FitCheck\Repo\GitSource;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * One-time setup of a store repository (docs/setup.md):
 *  1. .magekwik-fitcheck.yml, with the local stack from files Git does not track (a Warden .env) under
 *     environments.local, and production versions under environments.production only when a person
 *     types or confirms them: a guess about production is not a declaration.
 *  2. The CI wrapper for the platform it detects.
 *  3. The Magento rules for the update bot the repository already uses.
 * Files it already set up are left alone; it reads only version keys and makes no network calls.
 */
#[AsCommand(name: 'init', description: 'Set up the store: write the config, add the CI step and point the update bot at the Magento rules')]
final class InitCommand extends Command
{
    private const ASK = ['php', 'mariadb', 'mysql', 'opensearch', 'elasticsearch', 'valkey', 'redis', 'rabbitmq', 'varnish'];

    protected function configure(): void
    {
        $this
            ->addOption('working-dir', 'd', InputOption::VALUE_REQUIRED, 'The Magento project (it may be a folder inside the repository)', '.')
            ->addOption('platform', null, InputOption::VALUE_REQUIRED, 'github, gitlab or bitbucket (default: from the CI files, else the origin remote)')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Replace an existing .magekwik-fitcheck.yml')
            ->addOption('no-ci', null, InputOption::VALUE_NONE, 'Do not add the CI step')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would change and write nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $dir = realpath(Options::string($input, 'working-dir') ?? '.');
        if ($dir === false || !is_dir($dir)) {
            $output->writeln('<error>Working directory does not exist.</error>');

            return 2;
        }
        $option = Options::string($input, 'platform');
        if ($option !== null && !in_array($option, Platform::ALL, true)) {
            $output->writeln('<error>--platform must be github, gitlab or bitbucket.</error>');

            return 2;
        }
        $write = !(bool) $input->getOption('dry-run');
        $root = Platform::repoRoot($dir);
        $subdir = $root === $dir ? '' : ltrim(substr($dir, strlen($root)), '/');
        $detected = Platform::detect($root);
        $platform = $option === null ? $detected : new Platform($option, $detected->host);

        $steps = [];
        [$steps[], $production] = $this->config($input, $output, $dir, $subdir, $write);
        if (!(bool) $input->getOption('no-ci')) {
            $steps[] = (new CiSetup($root, $subdir, $write))->apply($platform)
                ?? new Step(Step::MANUAL, '(CI)', 'no CI found and the remote host is not GitHub, GitLab or Bitbucket: run init again with --platform=github, gitlab or bitbucket');
        }
        array_push($steps, ...(new BotSetup($root, $write))->apply());

        $this->report($output, $steps, $platform, $root, $subdir, $production, $write);

        return 0;
    }

    /**
     * @return array{0: Step, 1: bool} the step, and whether production versions are declared
     */
    private function config(InputInterface $input, OutputInterface $output, string $dir, string $subdir, bool $write): array
    {
        $path = ($subdir === '' ? '' : $subdir . '/') . Config::FILE;
        $file = $dir . '/' . Config::FILE;
        if (is_file($file) && !(bool) $input->getOption('force')) {
            $declared = str_contains((string) file_get_contents($file), 'production:');

            return [new Step(Step::PRESENT, $path, 'kept as it is (--force replaces it)'), $declared];
        }
        $facts = (new StackScanner(ImageMap::bundled(), new Config()))->scan(new DirectorySource($dir));
        try {
            $visible = GitSource::visibleFiles($dir);
        } catch (GitException) {
            $visible = null; // no git binary: treat every file as one CI cannot see
        }
        // A repository Git cannot read here (a worktree whose .git points outside a Docker mount, a
        // missing git binary): init cannot tell whether .env is committed. It still copies the local
        // stack, and says so, because a committed .env would then be read twice.
        $unknown = $visible === null && file_exists(Platform::repoRoot($dir) . '/.git');
        $local = self::hiddenLocal($facts, $visible);
        $production = self::canAsk($input) ? $this->ask($input, $output, $facts, $local) : [];
        if ($write) {
            file_put_contents($file, $this->content($production, $local, $facts, $unknown));
        }
        $parts = [];
        if ($production !== []) {
            $parts[] = 'production: ' . self::describe($production);
        }
        if ($local !== []) {
            $files = implode(', ', array_unique(array_column($local, 'file')));
            $parts[] = sprintf('local stack from %s: %s', $files, self::describe(array_column($local, 'version', 'service')));
            if ($unknown) {
                $parts[] = sprintf('Git could not read this repository, so init could not tell whether %s is committed: if it is, delete environments.local (CI reads %s itself)', $files, $files);
            }
        }

        if ($parts === []) {
            $tracked = array_unique(array_map(static fn(StackFact $f): string => $f->sourceFile, array_filter($facts, static fn(StackFact $f): bool => $f->version !== null && $f->isRuntime() && !$f->declared)));
            $parts[] = $tracked === [] ? 'no stack found to record' : sprintf('nothing to copy: CI reads the stack from %s', implode(', ', $tracked));
        }

        return [new Step(Step::WRITTEN, $path, implode('; ', $parts)), $production !== []];
    }

    /**
     * Only ask when a person can answer: a terminal on stdin, or answers given to the input (tests).
     * Symfony keeps a piped or closed stdin interactive and, at end of input, takes the offered value,
     * which would turn a guess into a production declaration (`docker run` without -it).
     */
    private static function canAsk(InputInterface $input): bool
    {
        if (!$input->isInteractive()) {
            return false;
        }
        if ($input instanceof StreamableInputInterface && $input->getStream() !== null) {
            return true;
        }

        return \defined('STDIN') && @stream_isatty(\STDIN);
    }

    /**
     * Local stack facts from files Git does not track (a Warden .env is usually ignored because it can
     * hold tokens). CI never sees those files, so init copies the versions, and only the versions.
     *
     * @param list<StackFact> $facts
     * @param list<string>|null $visible files Git can see; null when the folder is not a Git work tree
     * @return array<string, array{service: string, version: string, file: string}>
     */
    private static function hiddenLocal(array $facts, ?array $visible): array
    {
        $seen = $visible === null ? null : array_fill_keys($visible, true);
        $out = [];
        foreach ($facts as $fact) {
            if (!$fact->isLocal() || $fact->declared || $fact->version === null || isset($out[$fact->service])
                || !in_array($fact->service, ConfigLoader::SERVICES, true) || ($seen !== null && isset($seen[$fact->sourceFile]))) {
                continue;
            }
            $out[$fact->service] = ['service' => $fact->service, 'version' => $fact->version, 'file' => $fact->sourceFile];
        }

        return $out;
    }

    /**
     * @param list<StackFact> $facts
     * @param array<string, array{service: string, version: string, file: string}> $local
     * @return array<string, string>
     */
    private function ask(InputInterface $input, OutputInterface $output, array $facts, array $local): array
    {
        $output->writeln('Which versions does production run? Enter accepts the value in brackets; type "-" to skip a service.');
        $helper = $this->getHelper('question');
        $declared = [];
        foreach (self::ASK as $service) {
            [$guess, $from] = $this->guess($facts, $local, $service);
            $label = sprintf('  %s%s: ', Labels::service($service), $guess === null ? '' : sprintf(' [%s, from %s]', $guess, $from));
            $question = new Question($label, $guess);
            $question->setValidator(static function (mixed $answer): ?string {
                if ($answer === null || $answer === '' || $answer === '-') {
                    return null;
                }
                if (!is_string($answer) || preg_match('/^\d+(\.\d+)*$/', trim($answer)) !== 1) {
                    throw new \InvalidArgumentException('Type a version such as 10.11, press Enter, or type - to skip.');
                }

                return trim($answer);
            });
            $answer = $helper instanceof QuestionHelper ? $helper->ask($input, $output, $question) : null;
            if (is_string($answer) && $answer !== '') {
                $declared[$service] = $answer;
            }
        }

        return $declared;
    }

    /**
     * The value to offer: what production, CI or an unlabelled Compose file runs, else the local stack.
     *
     * @param list<StackFact> $facts
     * @param array<string, array{service: string, version: string, file: string}> $local
     * @return array{0: ?string, 1: ?string} the version and the file it came from
     */
    private function guess(array $facts, array $local, string $service): array
    {
        foreach ([StackFact::ENV_PRODUCTION, StackFact::ENV_UNKNOWN, StackFact::ENV_CI, StackFact::ENV_LOCAL] as $environment) {
            foreach ($facts as $fact) {
                if ($fact->service === $service && $fact->environment === $environment && $fact->version !== null) {
                    return [$fact->version, $fact->sourceFile];
                }
            }
        }

        return isset($local[$service]) ? [$local[$service]['version'], $local[$service]['file']] : [null, null];
    }

    /**
     * @param array<string, string> $production
     * @param array<string, array{service: string, version: string, file: string}> $local
     * @param list<StackFact> $facts
     */
    private function content(array $production, array $local, array $facts, bool $gitUnknown = false): string
    {
        $lines = [
            '# MageKwik FitCheck configuration, written by magekwik-fitcheck init. All keys are optional.',
            '# Reference: https://github.com/magekwik/fitcheck#configuration',
            '',
            'fail-on: blocked          # blocked | review | never',
            '',
        ];
        if ($production === [] && $local === []) {
            $lines[] = '# What production runs, when the infra is not in this repo. Without it, a store';
            $lines[] = '# whose stack cannot be found is Review, never Safe.';
            $lines[] = '# environments:';
        } else {
            $lines[] = 'environments:';
        }
        if ($production !== []) {
            $lines[] = '  # What production runs, as confirmed when init ran.';
            $lines[] = '  production:';
            foreach ($production as $service => $version) {
                $lines[] = sprintf('    %s: "%s"', $service, $version);
            }
        } else {
            $lines[] = '  # What production runs. Fill this in (or run init in a terminal to be asked):';
            $lines[] = '  # until it is, the tool judges the store by the stack it can see.';
            $lines[] = '  # production:';
            $seen = [];
            foreach ($facts as $fact) {
                if ($fact->version === null || !$fact->isRuntime() || isset($seen[$fact->service]) || isset($local[$fact->service])) {
                    continue;
                }
                $seen[$fact->service] = true;
                $lines[] = sprintf('  #   %s: "%s"    # found in %s', $fact->service, $fact->version, $fact->location());
            }
            foreach ($local as $service => $fact) {
                $lines[] = sprintf('  #   %s: "%s"    # local value; check what production runs', $service, $fact['version']);
            }
            if ($seen === [] && $local === []) {
                $lines[] = '  #   php: "8.3"';
                $lines[] = '  #   mariadb: "10.11"';
                $lines[] = '  #   opensearch: "2.19"';
            }
        }
        if ($local !== []) {
            $files = implode(', ', array_unique(array_column($local, 'file')));
            $lines[] = $gitUnknown
                ? sprintf('  # Your local stack, copied from %s. Git could not read this repository when init ran: if %s is committed, delete this block, as CI reads it already.', $files, $files)
                : sprintf('  # Your local stack, copied from %s, which Git does not track, so CI cannot read it.', $files);
            $lines[] = '  # Judged one severity level lower than production. Run init --force again after changing it.';
            $lines[] = '  local:';
            foreach ($local as $service => $fact) {
                $lines[] = sprintf('    %s: "%s"', $service, $fact['version']);
            }
        }
        array_push($lines, '', '# Silence a finding, with a reason (required) and an optional expiry date:', '# ignore:', '#   - check: MK001', '#     service: nginx', '#     reason: "Served by the hosting provider"', '#     until: "2027-03-01"', '', '# paths:', '#   exclude: ["dev/**"]', '');

        return implode("\n", $lines);
    }

    /**
     * @param list<Step> $steps
     */
    private function report(OutputInterface $output, array $steps, Platform $platform, string $root, string $subdir, bool $production, bool $write): void
    {
        $names = [Platform::GITHUB => 'GitHub', Platform::GITLAB => 'GitLab', Platform::BITBUCKET => 'Bitbucket'];
        $output->writeln(sprintf(
            'MageKwik FitCheck setup in %s%s%s',
            $root,
            $subdir === '' ? '' : sprintf(' (Magento project in %s/)', $subdir),
            $platform->name === null ? '' : sprintf(', CI on %s', $names[$platform->name]),
        ));
        $output->writeln('');
        $labels = [Step::WRITTEN => $write ? 'wrote' : 'would write', Step::UPDATED => $write ? 'updated' : 'would update', Step::PRESENT => 'kept', Step::MANUAL => 'to do'];
        $width = max(0, ...array_map(static fn(Step $s): int => strlen($s->path), $steps));
        foreach ($steps as $step) {
            $output->writeln(sprintf('  %-12s %-' . $width . 's  %s', $labels[$step->status], $step->path, $step->message), OutputInterface::OUTPUT_RAW);
            if ($step->status === Step::MANUAL && $step->snippet !== null) {
                foreach (explode("\n", rtrim($step->snippet)) as $line) {
                    $output->writeln('      ' . $line, OutputInterface::OUTPUT_RAW);
                }
            }
        }

        $changed = array_values(array_map(static fn(Step $s): string => $s->path, array_filter($steps, static fn(Step $s): bool => $s->changed())));
        $output->writeln('');
        if (!$write) {
            $output->writeln('Dry run: nothing was written.');
        } elseif ($changed !== []) {
            $git = 'git' . self::gitDir($root);
            $output->writeln('Next: commit and push. Pull requests are checked from then on.');
            $output->writeln(sprintf('  %s add %s', $git, implode(' ', array_map(static fn(string $p): string => preg_match('#^[\w./-]+$#', $p) === 1 ? $p : escapeshellarg($p), $changed))), OutputInterface::OUTPUT_RAW);
            $output->writeln(sprintf('  %s commit -m "Add MageKwik FitCheck"', $git), OutputInterface::OUTPUT_RAW);
            $output->writeln(sprintf('  %s push', $git), OutputInterface::OUTPUT_RAW);
        } else {
            $output->writeln('Nothing to change: this store is already set up.');
        }
        if (!$production) {
            $output->writeln('');
            $output->writeln('Production versions are not declared. Run init in a terminal (docker run -it ...) to be asked, or add them under environments.production.');
        }
        $token = match ($platform->name) {
            Platform::GITLAB => 'Optional: for one merge request note, add an access token with the api scope as the masked CI/CD variable MAGEKWIK_GITLAB_TOKEN (not protected).',
            Platform::BITBUCKET => 'Optional: for one pull request comment, add a repository access token (pullrequest:write) as the secured variable FITCHECK_ACCESS_TOKEN and uncomment the line in bitbucket-pipelines.yml.',
            default => null,
        };
        if ($token !== null) {
            $output->writeln('');
            $output->writeln($token);
        }
    }

    /**
     * Nothing when run from the repository root (the usual case, and the only one that makes sense in
     * Docker, where the root is /app); otherwise -C with the path from here.
     */
    private static function gitDir(string $root): string
    {
        $cwd = getcwd();
        $cwd = $cwd === false ? null : (realpath($cwd) ?: $cwd);
        if ($cwd === $root) {
            return '';
        }

        return ' -C ' . escapeshellarg($cwd !== null && str_starts_with($root, $cwd . '/') ? substr($root, strlen($cwd) + 1) : $root);
    }

    /** @param array<string, string> $versions */
    private static function describe(array $versions): string
    {
        return implode(', ', array_map(static fn(string $s, string $v): string => Labels::service($s) . ' ' . $v, array_keys($versions), $versions));
    }
}
