<?php

declare(strict_types=1);

namespace Magekwik\FitCheck;

use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Exception\ExceptionInterface as ConsoleException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class Application extends ConsoleApplication
{
    public const NAME = 'magekwik-fitcheck';

    /** Replaced by Box with the Git tag when the PHAR is built. */
    public const VERSION = '@git_version@';

    public function __construct()
    {
        parent::__construct('MageKwik FitCheck', self::version());
        $this->addCommands([
            new Command\CheckCommand(),
            new Command\ScanCommand(),
            new Command\ReadinessCommand(),
            new Command\MatrixShowCommand(),
            new Command\DataUpdateCommand(),
            new Command\InitCommand(),
            new Command\SecurityMapCommand(),
            new Command\SecurityAuditCommand(),
        ]);
    }

    /**
     * Exit codes from docs/06-output-contract.md: 2 for usage errors (including unknown options),
     * 3 for internal errors. Commands return 0 or 1 for verdicts themselves.
     */
    public function doRun(InputInterface $input, OutputInterface $output): int
    {
        try {
            return parent::doRun($input, $output);
        } catch (ConsoleException $e) {
            $this->renderThrowable($e, $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output);

            return 2;
        } catch (\Throwable $e) {
            $error = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $error->writeln('<error>Internal error: ' . $e->getMessage() . '</error>');
            $error->writeln('Please report this at https://github.com/magekwik/fitcheck/issues with the command you ran (no code is needed).');
            if ($output->isVerbose()) {
                $this->renderThrowable($e, $error);
            }

            return 3;
        }
    }

    public static function version(): string
    {
        $version = self::VERSION;

        return str_starts_with($version, '@') ? 'dev' : ltrim($version, 'v');
    }
}
