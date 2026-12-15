<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Command;

use Magekwik\FitCheck\Application;
use Magekwik\FitCheck\Data\DataPaths;
use Magekwik\FitCheck\Http\StreamHttpClient;
use Magekwik\FitCheck\Report\Platform\BitbucketStatus;
use Magekwik\FitCheck\Report\Platform\PlatformContext;
use Magekwik\FitCheck\Security\Audit\Auditor;
use Magekwik\FitCheck\Security\Audit\AuditPrompt;
use Magekwik\FitCheck\Security\Audit\AuditResult;
use Magekwik\FitCheck\Security\Audit\CommandProvider;
use Magekwik\FitCheck\Security\Audit\Finding;
use Magekwik\FitCheck\Security\Baseline\Baseline;
use Magekwik\FitCheck\Security\Baseline\Comparison;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Report\BaselineMarkdown;
use Magekwik\FitCheck\Security\Report\FindingsMarkdown;
use Magekwik\FitCheck\Security\Report\MapMarkdown;
use Magekwik\FitCheck\Security\Report\Sarif;
use Magekwik\FitCheck\Security\Slice\SinkCatalogue;
use Magekwik\FitCheck\Security\Slice\Slice;
use Magekwik\FitCheck\Security\Slice\Slicer;
use Magekwik\FitCheck\Security\Slice\SliceSet;
use Magekwik\FitCheck\Security\SurfaceMap;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'security:audit', description: 'Preview: Map, slice and (with a model command) audit custom and private modules for exploitable flaws')]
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
            ->addOption('baseline', null, InputOption::VALUE_REQUIRED, 'Compare with this baseline file: only new or changed slices are audited (for example ' . Baseline::DEFAULT_PATH . ')')
            ->addOption('update-baseline', null, InputOption::VALUE_NONE, 'Write the baseline after the run (to --baseline, or ' . Baseline::DEFAULT_PATH . '), keeping its decisions')
            ->addOption('fail-on-new', null, InputOption::VALUE_NONE, 'Exit 1 when something new needs a decision (needs --baseline)')
            ->setHelp(<<<'HELP'
                Preview: the rules, flags and output may change in minor releases.

                Stage 1 and 2 (map), stage 3 (slice) and stage 4 (AI audit) of FitCheck Security.

                Stages 1 to 3 run offline and write inventory.json, entrypoints.json and slices.json.
                Stage 4 runs only with a model command, and sends one slice at a time (the code on
                one path from an entry point to a sink, never the repository) to that command on
                stdin. Use a command that calls a model you are allowed to send this code to, for
                example a Claude Code CLI authenticated in your runner:

                  FITCHECK_AI_COMMAND='claude -p --output-format json' magekwik-fitcheck security:audit -d magento

                Findings are candidates until reproduced. Writes findings.json, report.md and findings.sarif.

                Pull requests: make a baseline once on the main branch and commit it,

                  magekwik-fitcheck security:audit -d magento --update-baseline

                then run each pull request against it. Unchanged slices keep their baseline
                verdict, so only new or changed code goes to the model, and the check fails only
                on something new: a URL open to anyone, a weakened entry point, or a new finding.

                  magekwik-fitcheck security:audit -d magento --baseline=.fitcheck/security-baseline.json --fail-on-new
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
        $baselineOption = Options::string($input, 'baseline');
        $update = (bool) $input->getOption('update-baseline');
        $failOnNew = (bool) $input->getOption('fail-on-new');
        if ($failOnNew && $baselineOption === null) {
            throw new UsageException('--fail-on-new needs --baseline=FILE to compare with.');
        }
        $baselinePath = $baselineOption ?? Baseline::DEFAULT_PATH;
        $baseline = null;
        $baselineNote = null;
        if (($baselineOption !== null || $update) && is_file($baselinePath)) {
            try {
                $baseline = Baseline::load($baselinePath);
            } catch (\RuntimeException $e) {
                throw new UsageException($e->getMessage());
            }
        } elseif ($baselineOption !== null && !$update) {
            $baselineNote = sprintf('No baseline at %s, so nothing was compared and the check cannot fail on new items. Run security:audit --update-baseline on the main branch and commit the file.', $baselinePath);
        }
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

        $comparison = $baseline === null ? null : Comparison::compare($baseline, $map, $slices, AuditPrompt::VERSION);
        // In a pull request only new or changed slices go to the model; updating the baseline also
        // audits the unchanged ones it never audited (or audited under other rules).
        $candidates = $comparison === null ? $slices->slices : ($update ? array_merge($comparison->changed, $comparison->stale) : $comparison->changed);
        $audit = null;
        $skipped = null;
        $toAudit = $maxSlices === null ? $candidates : array_slice($candidates, 0, $maxSlices);
        if ($offline) {
            $skipped = 'It was turned off with --offline.';
        } elseif ($command === null) {
            $skipped = 'No model command was given (--ai-command or FITCHECK_AI_COMMAND).';
        } elseif ($toAudit !== []) {
            $error->writeln(sprintf('Auditing %d of %d slices with %s', count($toAudit), count($slices->slices), $command));
            if ($comparison !== null) {
                $error->writeln(sprintf('  %d unchanged since the baseline keep their verdict', count($comparison->reused)));
            }
            $progress = static function (string $line) use ($error): void {
                $error->writeln('  ' . $line);
            };
            $audit = (new Auditor(new CommandProvider($command, $timeout), $catalogue, \Closure::fromCallable($progress)))->audit($toAudit);
        } else {
            $audit = new AuditResult('command: ' . $command, [], [], [], 0, 0, 0.0, null, null, null);
        }

        $audited = $audit === null ? [] : array_fill_keys(array_map(static fn(Slice $s): string => $s->id(), $toAudit), true);
        [$audit, $verdicts] = self::merge($slices, $audit, $comparison, $baseline, $audited);
        $notReviewed = [];
        if ($comparison !== null) {
            $reviewed = [];
            foreach ($verdicts as $id => $verdict) {
                if (Baseline::reusable($verdict['verdict'])) {
                    $reviewed[$id] = true;
                }
            }
            $notReviewed = array_values(array_filter($comparison->changed, static fn(Slice $s): bool => !isset($reviewed[$s->id()])));
        }

        $report = (new FindingsMarkdown($catalogue))->render($slices, $audit, $skipped);
        if ($comparison !== null) {
            $report = (new BaselineMarkdown())->render($comparison, $audit->findings ?? [], $notReviewed) . "\n" . $report;
            self::write($outputDir . '/comparison.json', $comparison->toArray($audit->findings ?? [], $notReviewed));
        } elseif ($baselineNote !== null) {
            $report = '> ' . $baselineNote . "\n\n" . $report;
        }
        file_put_contents($outputDir . '/report.md', $report);
        $written = null;
        if ($update) {
            $previous = $baseline->decisions ?? [];
            $new = Baseline::fromRun($map, $slices, $verdicts, $previous, AuditPrompt::VERSION, $audit->provider ?? $baseline->provider ?? null, gmdate('Y-m-d'), $version);
            try {
                $new->save($baselinePath);
            } catch (\RuntimeException $e) {
                throw new UsageException($e->getMessage());
            }
            $written = $baselinePath;
        }
        if ($audit !== null) {
            self::write($outputDir . '/findings.json', $audit->toArray($version));
            self::write($outputDir . '/findings.sarif', (new Sarif($catalogue))->build($audit, $version, Options::string($input, 'sarif-path-prefix') ?? ''));
        }

        $output->write(match ($reporter) {
            'json' => (string) json_encode($audit?->toArray($version) ?? $slices->toArray($version), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
            'markdown' => $report,
            default => $this->text($slices->toArray($version), $audit, $skipped, $outputDir, $comparison, $notReviewed, $baselineNote, $written),
        }, false, OutputInterface::OUTPUT_RAW);

        $blocking = $comparison === null ? 0 : count($comparison->blockingEntries()) + count($comparison->blockingFindings($audit->findings ?? []));
        $failed = $failOnNew && $blocking > 0;
        $env = PlatformContext::processEnv();
        if (($env['BITBUCKET_BUILD_NUMBER'] ?? '') !== '') {
            [$passed, $description] = self::statusLine($comparison, $blocking, $failed, $map);
            BitbucketStatus::post(new PlatformContext($env, new StreamHttpClient(), $workingDir, $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output), 'fitcheck-security', 'FitCheck · Security', $passed, $description);
        }

        return $failed ? 1 : 0;
    }

    /**
     * The line shown in a pull request's builds panel.
     *
     * @return array{0: bool, 1: string}
     */
    public static function statusLine(?Comparison $comparison, int $blocking, bool $failed, SurfaceMap $map): array
    {
        if ($comparison === null) {
            $open = count($map->anonymousAudited());

            return [true, sprintf('Mapped · %d %s open to anyone in custom and private code (no baseline to compare with)', $open, $open === 1 ? 'entry point' : 'entry points')];
        }
        $needs = sprintf('%d new %s a decision', $blocking, $blocking === 1 ? 'item needs' : 'items need');
        if ($blocking === 0) {
            return [true, sprintf('Passed · %s · %d %s unchanged', $needs, $comparison->unchanged(), $comparison->unchanged() === 1 ? 'path' : 'paths')];
        }

        return [!$failed, ($failed ? 'Failed · ' : 'To review · ') . $needs];
    }

    /**
     * Joins the verdicts kept from the baseline with this run's audit, numbers the findings in slice
     * order, and applies the baseline's decisions.
     *
     * @param array<string, true> $audited IDs of the slices this run sent to the model
     *
     * @return array{0: ?AuditResult, 1: array<string, array{verdict: string, findings: list<Finding>}>}
     */
    private static function merge(SliceSet $slices, ?AuditResult $audit, ?Comparison $comparison, ?Baseline $baseline, array $audited): array
    {
        $verdicts = [];
        foreach ($comparison->reused ?? [] as $id => $kept) {
            if (isset($audited[$id])) {
                continue;
            }
            $verdicts[$id] = [
                'verdict' => $kept['verdict'],
                'findings' => array_map(static fn(array $record): Finding => Finding::fromRecord('', $kept['slice'], $record), $kept['findings']),
            ];
        }
        foreach ($audit->clean ?? [] as $clean) {
            $verdicts[$clean['slice_id']] = ['verdict' => Baseline::VERDICT_NO_FINDING, 'findings' => []];
        }
        foreach ($audit->errors ?? [] as $failed) {
            $verdicts[$failed['slice_id']] = ['verdict' => Baseline::VERDICT_ERROR, 'findings' => []];
        }
        foreach ($audit->findings ?? [] as $finding) {
            $id = $finding->slice->id();
            $verdicts[$id] = ['verdict' => Baseline::VERDICT_FINDING, 'findings' => array_merge($verdicts[$id]['findings'] ?? [], [$finding])];
        }
        if ($audit === null && $verdicts === []) {
            return [null, []];
        }

        $findings = [];
        foreach ($slices->slices as $slice) {
            $verdict = $verdicts[$slice->id()] ?? null;
            if ($verdict === null) {
                continue;
            }
            $numbered = [];
            foreach ($verdict['findings'] as $finding) {
                $numbered[] = $finding->with(sprintf('FCS-%04d', count($findings) + 1), $baseline?->decision($finding->fingerprint()) ?? 'candidate');
                $findings[] = end($numbered);
            }
            $verdicts[$slice->id()] = ['verdict' => $verdict['verdict'], 'findings' => $numbered];
        }
        $clean = $audit->clean ?? [];
        foreach ($comparison->reused ?? [] as $id => $kept) {
            if ($kept['verdict'] === Baseline::VERDICT_NO_FINDING && !isset($audited[$id])) {
                $clean[] = ['slice_id' => $id, 'entry' => $kept['slice']->entry->display(), 'reason' => 'Unchanged since the baseline, which found nothing.'];
            }
        }
        $merged = new AuditResult(
            $audit->provider ?? ('baseline ' . ($baseline->created ?? '')),
            $findings,
            $clean,
            $audit->errors ?? [],
            $audit->slicesAudited ?? 0,
            $audit->modelCalls ?? 0,
            $audit->seconds ?? 0.0,
            $audit?->costUsd,
            $audit?->inputTokens,
            $audit?->outputTokens,
        );

        return [$merged, $verdicts];
    }

    /**
     * @param array<string, mixed> $slices
     * @param list<Slice> $notReviewed
     */
    private function text(array $slices, ?AuditResult $audit, ?string $skipped, string $outputDir, ?Comparison $comparison, array $notReviewed, ?string $baselineNote, ?string $written): string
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
        if ($comparison !== null) {
            $blocking = $comparison->blockingEntries();
            $blockingFindings = $comparison->blockingFindings($audit->findings ?? []);
            $lines[] = '';
            $lines[] = sprintf('Compared with the baseline from %s: %d new %s a decision. Slices: %d new or changed, %d unchanged.', $comparison->baseline->created, count($blocking) + count($blockingFindings), count($blocking) + count($blockingFindings) === 1 ? 'item needs' : 'items need', count($comparison->changed), $comparison->unchanged());
            foreach ($blocking as $item) {
                $lines[] = sprintf('  %s %s [%s]: %s', $item['entry']->id(), $item['entry']->display(), $item['entry']->module, $item['reason']);
            }
            foreach ($blockingFindings as $finding) {
                $lines[] = sprintf('  %s new finding %s %s:%d', $finding->fingerprint(), $finding->sinkClass, $finding->sinkFile, $finding->sinkLine);
            }
            if ($notReviewed !== []) {
                $lines[] = sprintf('  %d new or changed %s not reviewed by the AI (see report.md).', count($notReviewed), count($notReviewed) === 1 ? 'slice was' : 'slices were');
            }
            foreach ($comparison->notes as $note) {
                $lines[] = 'Note: ' . $note;
            }
        } elseif ($baselineNote !== null) {
            $lines[] = '';
            $lines[] = 'Note: ' . $baselineNote;
        }
        if ($written !== null) {
            $lines[] = '';
            $lines[] = sprintf('Baseline written to %s. Commit it so pull requests are compared with it.', $written);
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
