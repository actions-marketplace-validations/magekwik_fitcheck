<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Command;

use Magekwik\FitCheck\Check\Advisories\PackagistAdvisorySource;
use Magekwik\FitCheck\Check\CheckInterface;
use Magekwik\FitCheck\Check\CheckRegistry;
use Magekwik\FitCheck\Check\MK009Advisories;
use Magekwik\FitCheck\Config\Config;
use Magekwik\FitCheck\Config\ConfigException;
use Magekwik\FitCheck\Config\ConfigLoader;
use Magekwik\FitCheck\Data\DataException;
use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Data\EolData;
use Magekwik\FitCheck\Data\MatrixLoader;
use Magekwik\FitCheck\Data\MetapackageData;
use Magekwik\FitCheck\Detect\ImageMap;
use Magekwik\FitCheck\Detect\MagentoDetector;
use Magekwik\FitCheck\Detect\RepoStateBuilder;
use Magekwik\FitCheck\Engine\Engine;
use Magekwik\FitCheck\Http\StreamHttpClient;
use Magekwik\FitCheck\Repo\GitException;
use Magekwik\FitCheck\Repo\PathFilter;
use Magekwik\FitCheck\Report\Platform\PlatformContext;
use Magekwik\FitCheck\Report\Platform\PlatformReporter;
use Magekwik\FitCheck\Report\Report;
use Magekwik\FitCheck\Report\ReporterRegistry;
use Magekwik\FitCheck\Support\Clock;
use Magekwik\FitCheck\Verdict\Verdict;
use Magekwik\FitCheck\Verdict\VerdictEngine;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shared flags and flow for scan, check and readiness.
 */
abstract class AbstractRunCommand extends Command
{
    public const EXIT_USAGE = 2;
    public const EXIT_INTERNAL = 3;

    protected function configureCommon(): void
    {
        $this
            ->addOption('working-dir', 'd', InputOption::VALUE_REQUIRED, 'The store repository to check', '.')
            ->addOption('reporter', 'r', InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Output: text, markdown, json, github, gitlab, bitbucket or auto (the CI platform it runs on). Repeat for several. Add :FILE to write text, markdown or json to a file (json:report.json)')
            ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'Write the last reporter\'s output to this file instead of the terminal')
            ->addOption('fail-on', null, InputOption::VALUE_REQUIRED, 'When to exit 1: blocked (default), review or never')
            ->addOption('strict', null, InputOption::VALUE_NONE, 'Count problems already on the base branch in full')
            ->addOption('offline', null, InputOption::VALUE_NONE, 'Make no network calls')
            ->addOption('advisories', null, InputOption::VALUE_NONE, 'Also run MK009: abandoned packages, and Packagist security advisories unless --offline');
    }

    abstract protected function produce(Engine $engine, RunSetup $setup, InputInterface $input, OutputInterface $output): Report;

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errorOutput = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        try {
            $setup = $this->setup($input);
            $env = PlatformContext::processEnv();
            $reporters = (new ReporterRegistry())->select(Options::strings($input, 'reporter'), Options::string($input, 'output'), $env);
            $engine = new Engine(
                $setup->matrix,
                $setup->eol,
                $setup->config,
                new RepoStateBuilder(new MagentoDetector($setup->matrix, MetapackageData::bundled()->frameworkMap()), $setup->images, $setup->config),
                $setup->today,
                $setup->strict,
                $setup->dataNotes,
                $this->checks($input, $setup),
            );
            $report = $this->produce($engine, $setup, $input, $output);
            foreach ($reporters as [$reporter, $file]) {
                if ($reporter instanceof PlatformReporter) {
                    // Reporter failures never change the exit code: one notice line, then carry on.
                    $platform = new PlatformContext($env, new StreamHttpClient(), $setup->workingDir, $errorOutput, $setup->failOn);
                    try {
                        $reporter->publish($report, $platform, $output);
                    } catch (\Throwable $e) {
                        $platform->notice(sprintf('The %s reporter failed (%s). The verdict and exit code are unchanged.', $reporter->name(), $e->getMessage()));
                    }
                } elseif ($file === null) {
                    $output->write($reporter->render($report, $output->isDecorated()), false, $output->isDecorated() ? OutputInterface::OUTPUT_NORMAL : OutputInterface::OUTPUT_RAW);
                } elseif (@file_put_contents($file, $reporter->render($report, false)) === false) {
                    throw new UsageException(sprintf('Cannot write %s.', $file));
                }
            }

            return (new VerdictEngine())->exitCode($report->verdict, $setup->failOn);
        } catch (ConfigException|UsageException|GitException|\InvalidArgumentException $e) {
            $errorOutput->writeln('<error>' . $e->getMessage() . '</error>');

            return self::EXIT_USAGE;
        } catch (DataException $e) {
            $errorOutput->writeln('<error>Data error: ' . $e->getMessage() . '</error>');

            return self::EXIT_INTERNAL;
        }
    }

    /**
     * @return list<CheckInterface>
     */
    private function checks(InputInterface $input, RunSetup $setup): array
    {
        $checks = CheckRegistry::all();
        if ((bool) $input->getOption('advisories')) {
            $checks[] = new MK009Advisories($setup->offline ? null : new PackagistAdvisorySource());
        }

        return $checks;
    }

    private function setup(InputInterface $input): RunSetup
    {
        $dir = Options::string($input, 'working-dir') ?? '.';
        $workingDir = realpath($dir);
        if ($workingDir === false || !is_dir($workingDir)) {
            throw new UsageException(sprintf('Working directory %s does not exist.', $dir));
        }
        $configFile = $workingDir . '/' . Config::FILE;
        $config = (new ConfigLoader())->load(is_file($configFile) ? (string) file_get_contents($configFile) : null);

        $failOn = Options::string($input, 'fail-on') ?? $config->failOn ?? Verdict::FAIL_ON_BLOCKED;
        if (!in_array($failOn, [Verdict::FAIL_ON_BLOCKED, Verdict::FAIL_ON_REVIEW, Verdict::FAIL_ON_NEVER], true)) {
            throw new UsageException(sprintf('--fail-on must be blocked, review or never, not "%s".', $failOn));
        }
        $loader = new MatrixLoader(DataPaths::bundledDir(), DataPaths::cacheDir($workingDir));
        $matrix = $loader->load();

        return new RunSetup(
            $workingDir,
            $config,
            new PathFilter($config->pathsExclude),
            $failOn,
            (bool) $input->getOption('strict') || $config->strict === true,
            (bool) $input->getOption('offline') || $config->offline === true,
            $matrix,
            EolData::bundled(),
            ImageMap::bundled(),
            $loader->notes,
            Clock::today(),
        );
    }
}
