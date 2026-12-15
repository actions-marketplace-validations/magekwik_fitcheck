<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Command;

use Magekwik\FitCheck\Application;
use Magekwik\FitCheck\Security\MapBuilder;
use Magekwik\FitCheck\Security\Report\MapMarkdown;
use Magekwik\FitCheck\Security\Report\MapText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'security:map', description: 'Preview: List every entry point an outsider can reach in custom and private modules (static, offline)')]
final class SecurityMapCommand extends Command
{
    private const REPORTERS = ['text', 'markdown', 'json'];

    protected function configure(): void
    {
        $this
            ->addOption('working-dir', 'd', InputOption::VALUE_REQUIRED, 'Magento project root', '.')
            ->addOption('reporter', 'r', InputOption::VALUE_REQUIRED, 'text, markdown or json (json prints entrypoints.json)', 'text')
            ->addOption('output-dir', 'o', InputOption::VALUE_REQUIRED, 'Write inventory.json, entrypoints.json and summary.md to this directory')
            ->setHelp(<<<'HELP'
                Preview: the rules, flags and output may change in minor releases.

                Maps the attack surface of a Magento 2 store without running it: REST routes, frontend and
                admin controllers, GraphQL operations, plugins and observers on guest paths, scripts under
                pub/, cron jobs, queue consumers and template filter calls, each with the auth level it needs.

                Paid and Marketplace modules are only mapped when vendor/ is installed. In CI, run
                composer install --no-scripts --no-plugins in an earlier step to include them.
                HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            return $this->map($input, $output);
        } catch (UsageException $e) {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln('<error>' . $e->getMessage() . '</error>');

            return 2;
        }
    }

    private function map(InputInterface $input, OutputInterface $output): int
    {
        $workingDir = Options::string($input, 'working-dir') ?? '.';
        $reporter = Options::string($input, 'reporter') ?? 'text';
        if (!in_array($reporter, self::REPORTERS, true)) {
            throw new UsageException(sprintf('Unknown reporter "%s". Use one of: %s.', $reporter, implode(', ', self::REPORTERS)));
        }
        if (!is_dir($workingDir)) {
            throw new UsageException(sprintf('Working directory "%s" does not exist.', $workingDir));
        }

        $map = (new MapBuilder())->build($workingDir);
        $entrypoints = self::json($map->toArray(Application::version()));
        $markdown = (new MapMarkdown())->render($map);

        $outputDir = Options::string($input, 'output-dir');
        if ($outputDir !== null) {
            if (!is_dir($outputDir) && !@mkdir($outputDir, 0o777, true) && !is_dir($outputDir)) {
                throw new UsageException(sprintf('Cannot create output directory "%s".', $outputDir));
            }
            file_put_contents($outputDir . '/inventory.json', self::json($map->inventory->toArray()));
            file_put_contents($outputDir . '/entrypoints.json', $entrypoints);
            file_put_contents($outputDir . '/summary.md', $markdown);
        }

        $output->write(match ($reporter) {
            'json' => $entrypoints,
            'markdown' => $markdown,
            default => (new MapText())->render($map),
        }, false, OutputInterface::OUTPUT_RAW);

        return 0;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data): string
    {
        return json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
