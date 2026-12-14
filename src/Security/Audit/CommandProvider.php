<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Audit;

use Magekwik\FitCheck\Support\Json;

/**
 * Runs a command of the user's choice for each slice: the prompt goes in on stdin, the model's
 * answer comes back on stdout. Works with any model CLI. When stdout is a JSON object with a
 * string "result" (the shape `claude -p --output-format json` prints), the result is unwrapped
 * and its cost and token counts are kept.
 */
final class CommandProvider implements ModelProviderInterface
{
    public function __construct(
        private readonly string $command,
        private readonly int $timeoutSeconds = 600,
    ) {}

    public function name(): string
    {
        return 'command: ' . $this->command;
    }

    public function complete(string $prompt): ModelResponse
    {
        $start = microtime(true);
        $process = proc_open(['sh', '-c', $this->command], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new ProviderException(sprintf('Could not start "%s".', $this->command));
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $written = 0;
        $length = strlen($prompt);
        stream_set_blocking($pipes[0], false);
        while (true) {
            if ($written < $length) {
                $chunk = @fwrite($pipes[0], substr($prompt, $written, 65536));
                $written += $chunk === false ? 0 : $chunk;
                if ($written >= $length) {
                    fclose($pipes[0]);
                }
            }
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $stdout .= (string) stream_get_contents($pipes[1]);
                $stderr .= (string) stream_get_contents($pipes[2]);
                $exit = $status['exitcode'];
                break;
            }
            if (microtime(true) - $start > $this->timeoutSeconds) {
                proc_terminate($process);
                throw new ProviderException(sprintf('The model command took longer than %d seconds.', $this->timeoutSeconds));
            }
            usleep(20000);
        }
        if ($written < $length) {
            @fclose($pipes[0]);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $seconds = microtime(true) - $start;
        if ($exit !== 0) {
            throw new ProviderException(sprintf('The model command exited with %d: %s', $exit, trim(substr($stderr !== '' ? $stderr : $stdout, 0, 500))));
        }
        if (trim($stdout) === '') {
            throw new ProviderException('The model command printed nothing.');
        }

        // The Claude Code CLI wraps the answer: {"type": "result", "result": "...", ...}. An answer
        // printed directly also has a "result" key, so only unwrap the CLI's own shape.
        $wrapper = Json::decodeObject($stdout);
        if ($wrapper !== null && ($wrapper['type'] ?? null) === 'result' && is_string($wrapper['result'] ?? null)) {
            $usage = Json::map($wrapper['usage'] ?? null);
            $cost = $wrapper['total_cost_usd'] ?? null;

            return new ModelResponse(
                $wrapper['result'],
                $seconds,
                is_int($cost) || is_float($cost) ? (float) $cost : null,
                is_int($usage['input_tokens'] ?? null) ? $usage['input_tokens'] : null,
                is_int($usage['output_tokens'] ?? null) ? $usage['output_tokens'] : null,
            );
        }

        return new ModelResponse($stdout, $seconds);
    }
}
