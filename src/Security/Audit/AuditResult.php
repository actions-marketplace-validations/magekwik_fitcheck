<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Audit;

/** Stage 4 result: candidate findings, slices with no finding, errors, and what it cost. */
final class AuditResult
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param list<Finding> $findings
     * @param list<array{slice_id: string, entry: string, reason: string}> $clean
     * @param list<array{slice_id: string, entry: string, error: string}> $errors
     */
    public function __construct(
        public readonly string $provider,
        public readonly array $findings,
        public readonly array $clean,
        public readonly array $errors,
        public readonly int $slicesAudited,
        public readonly int $modelCalls,
        public readonly float $seconds,
        public readonly ?float $costUsd,
        public readonly ?int $inputTokens,
        public readonly ?int $outputTokens,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(string $toolVersion): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'tool_version' => $toolVersion,
            'prompt_version' => AuditPrompt::VERSION,
            'provider' => $this->provider,
            'stats' => [
                'slices_audited' => $this->slicesAudited,
                'model_calls' => $this->modelCalls,
                'findings' => count($this->findings),
                'no_finding' => count($this->clean),
                'errors' => count($this->errors),
                'seconds' => round($this->seconds, 1),
                'cost_usd' => $this->costUsd === null ? null : round($this->costUsd, 4),
                'input_tokens' => $this->inputTokens,
                'output_tokens' => $this->outputTokens,
            ],
            'findings' => array_map(static fn(Finding $f): array => $f->toArray(), $this->findings),
            'no_finding' => $this->clean,
            'errors' => $this->errors,
        ];
    }
}
