<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Command;

use Magekwik\FitCheck\Application;
use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Security\Audit\Auditor;
use Magekwik\FitCheck\Security\Audit\AuditResult;
use Magekwik\FitCheck\Security\Audit\CommandProvider;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Report\FindingsMarkdown;
use Magekwik\FitCheck\Security\Report\MapMarkdown;
use Magekwik\FitCheck\Security\Report\Sarif;
use Magekwik\FitCheck\Security\Slice\SinkCatalogue;
use Magekwik\FitCheck\Security\Slice\Slicer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'security:audit', description: 'Map, slice and (with a model command) audit custom and private modules for exploitable flaws')]
final class SecurityAuditCommand extends Command
{
    private const REPORTERS = ['text', 'markdown', 'json'];

    protected function configure(): void
    {
        $this
            ->addOption('working-dir', 'd', InputOption::VALUE_REQUIRED, 'Magento project root', '.')
            ->addOption('output-dir', 'o', InputOption::VALUE_REQUIRED, 'Where the stage files go', 'fitcheck-security')
            ->addOption('ai-command', null, InputOption::VALUE_REQUIRED, 'Command that reads a prompt on stdin and prints the model answer (or set FITCHECK_AI_COMMAND)')
            ->addOption('offline', null, InputOption::VALUE_NONE, 'Stop after slicing: nothing is sent to a model')
            ->addOption('max-slices', null, InputOption::VALUE_REQUIRED, 'Audit at most this many slices (a cost cap)')
            ->addOption('depth', null, InputOption::VALUE_REQUIRED, 'Call depth to follow from each handler', (string) Slicer::DEFAULT_DEPTH)
            ->addOption('timeout', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for each model answer', '600')
            ->addOption('sarif-path-prefix', null, InputOption::VALUE_REQUIRED, 'The store directory inside the repository, for SARIF paths (for example magento)', '')
            ->addOption('reporter', 'r', InputOption::VALUE_REQUIRED, 'text, markdown or json', 'text')
            ->setHelp(<<<'HELP'
                Stage 1 and 2 (map), stage 3 (slice) and stage 4 (AI audit) of FitCheck Security.

                Stages 1 to 3 run offline and write inventory.json, entrypoints.json and slices.json.
                Stage 4 runs only with a model command, and sends one slice at a time (the code on
                one path from an entry point to a sink, never the repository) to that command on
                stdin. Use a command that calls a model you are allowed to send this code to, for
                example a Claude Code CLI authenticated in your runner:

                  FITCHECK_AI_COMMAND='claude -p --output-format json' magekwik-fitcheck security:audit -d magento

                Findings are candidates until reproduced. Writes findings.json, report.md and findings.sarif.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        try {
            return $this->audit($input, $output, $error);
        } catch (UsageException $e) {
            $error->writeln('<error>' . $e->getMessage() . '</error>');

            return 2;
        }
    }

    private function audit(InputInterface $input, OutputInterface $output, OutputInterface $error): int
    {
        $workingDir = Options::string($input, 'working-dir') ?? '.';
        $outputDir = Options::string($input, 'output-dir') ?? 'fitcheck-security';
        $reporter = Options::string($input, 'reporter') ?? 'text';
        if (!in_array($reporter, self::REPORTERS, true)) {
            throw new UsageException(sprintf('Unknown reporter "%s". Use one of: %s.', $reporter, implode(', ', self::REPORTERS)));
        }
        if (!is_dir($workingDir)) {
            throw new UsageException(sprintf('Working directory "%s" does not exist.', $workingDir));
        }
        $depth = self::positiveInt($input, 'depth') ?? Slicer::DEFAULT_DEPTH;
        $maxSlices = self::positiveInt($input, 'max-slices');
        $timeout = self::positiveInt($input, 'timeout') ?? 600;
        $env = getenv('FITCHECK_AI_COMMAND');
        $command = Options::string($input, 'ai-command') ?? (is_string($env) && $env !== '' ? $env : null);
        $offline = (bool) $input->getOption('offline');
        if (!is_dir($outputDir) && !@mkdir($outputDir, 0o777, true) && !is_dir($outputDir)) {
            throw new UsageException(sprintf('Cannot create output directory "%s".', $outputDir));
        }

        $version = Application::version();
        $catalogue = SinkCatalogue::load(DataPaths::bundledDir() . '/security/sinks.yaml');
        $map = (new MapBuilder())->build($workingDir);
        $context = $map->context;
        if ($context === null) {
            throw new \LogicException('The map has no context.');
        }
        self::write($outputDir . '/inventory.json', $map->inventory->toArray());
        self::write($outputDir . '/entrypoints.json', $map->toArray($version));
        file_put_contents($outputDir . '/summary.md', (new MapMarkdown())->render($map));

        $slices = (new Slicer($context, $catalogue, $depth))->slice($map->entries);
        self::write($outputDir . '/slices.json', $slices->toArray($version));

        $audit = null;
        $skipped = null;
        $toAudit = $maxSlices === null ? $slices->slices : array_slice($slices->slices, 0, $maxSlices);
        if ($offline) {
            $skipped = 'It was turned off with --offline.';
        } elseif ($command === null) {
            $skipped = 'No model command was given (--ai-command or FITCHECK_AI_COMMAND).';
        } elseif ($toAudit !== []) {
            $error->writeln(sprintf('Auditing %d of %d slices with %s', count($toAudit), count($slices->slices), $command));
            $progress = static function (string $line) use ($error): void {
                $error->writeln('  ' . $line);
            };
            $audit = (new Auditor(new CommandProvider($command, $timeout), $catalogue, \Closure::fromCallable($progress)))->audit($toAudit);
        } else {
            $audit = new AuditResult('command: ' . $command, [], [], [], 0, 0, 0.0, null, null, null);
        }

        $report = (new FindingsMarkdown($catalogue))->render($slices, $audit, $skipped);
        file_put_contents($outputDir . '/report.md', $report);
        if ($audit !== null) {
            self::write($outputDir . '/findings.json', $audit->toArray($version));
            self::write($outputDir . '/findings.sarif', (new Sarif($catalogue))->build($audit, $version, Options::string($input, 'sarif-path-prefix') ?? ''));
        }

        $output->write(match ($reporter) {
            'json' => (string) json_encode($audit?->toArray($version) ?? $slices->toArray($version), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            'markdown' => $report,
            default => $this->text($slices->toArray($version), $audit, $skipped, $outputDir),
        }, false, OutputInterface::OUTPUT_RAW);

        return 0;
    }

    /**
     * @param array<string, mixed> $slices
     */
    private function text(array $slices, ?AuditResult $audit, ?string $skipped, string $outputDir): string
    {
        $counts = is_array($slices['counts'] ?? null) ? $slices['counts'] : [];
        $lines = ['FitCheck Security: audit', ''];
        $count = static fn(string $key): int => is_int($counts[$key] ?? null) ? $counts[$key] : 0;
        $lines[] = sprintf('Slices: %d reached a sink, %d reached none, %d could not be sliced.', $count('slices'), $count('no_sink'), $count('skipped'));
        if ($audit === null) {
            $lines[] = 'AI audit not run. ' . $skipped;
        } else {
            $lines[] = sprintf('Candidate findings: %d (not reproduced). Errors: %d.', count($audit->findings), count($audit->errors));
            foreach ($audit->findings as $finding) {
                $lines[] = sprintf('  %s %s %s:%d  [%s, %s]', $finding->id, $finding->sinkClass, $finding->sinkFile, $finding->sinkLine, $finding->slice->entry->display(), $finding->confidence);
            }
        }
        $lines[] = '';
        $lines[] = 'Files in ' . $outputDir . '/';

        return implode("\n", $lines) . "\n";
    }

    private static function positiveInt(InputInterface $input, string $name): ?int
    {
        $value = Options::string($input, $name);
        if ($value === null) {
            return null;
        }
        if (preg_match('/^[1-9]\d*$/', $value) !== 1) {
            throw new UsageException(sprintf('--%s must be a whole number above 0.', $name));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function write(string $file, array $data): void
    {
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
}
