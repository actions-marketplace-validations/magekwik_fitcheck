<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Report\Platform;

use Magekwik\FitCheck\Http\HttpClient;
use Magekwik\FitCheck\Verdict\Verdict;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * What a platform reporter may use: the environment, an HTTP client, the run's working directory,
 * and a notice channel. Tokens come from the environment only and are never written anywhere.
 */
final class PlatformContext
{
    /** @var list<string> */
    public array $notices = [];

    /**
     * @param array<string, string> $env
     */
    public function __construct(
        public readonly array $env,
        public readonly HttpClient $http,
        public readonly string $workingDir,
        private readonly ?OutputInterface $noticeOutput = null,
        public readonly string $failOn = Verdict::FAIL_ON_BLOCKED,
    ) {}

    public function env(string $name): ?string
    {
        $value = $this->env[$name] ?? null;

        return $value === null || $value === '' ? null : $value;
    }

    /** One plain line, never containing a token. */
    public function notice(string $message): void
    {
        foreach ($this->env as $name => $value) {
            if (strlen($value) >= 8 && preg_match('/TOKEN|KEY|SECRET|PASSWORD/i', $name) === 1) {
                $message = str_replace($value, '***', $message);
            }
        }
        $this->notices[] = $message;
        $this->noticeOutput?->writeln('MageKwik FitCheck: ' . $message, OutputInterface::OUTPUT_RAW);
    }

    /**
     * Path of a finding's file relative to the repository root (CI checkouts report paths from there).
     */
    public function repoPath(string $file, ?string $repoRoot): string
    {
        // CI jobs start in the checkout root, so the current directory is the best fallback.
        $repoRoot ??= getcwd() ?: null;
        if ($repoRoot === null) {
            return $file;
        }
        $root = rtrim((string) (realpath($repoRoot) ?: $repoRoot), '/');
        $dir = rtrim((string) (realpath($this->workingDir) ?: $this->workingDir), '/');
        if ($dir === $root || !str_starts_with($dir, $root . '/')) {
            return $file;
        }

        return substr($dir, strlen($root) + 1) . '/' . $file;
    }

    /**
     * @return array<string, string>
     */
    public static function processEnv(): array
    {
        $env = [];
        foreach (getenv() as $name => $value) {
            $env[(string) $name] = (string) $value;
        }

        return $env;
    }
}
