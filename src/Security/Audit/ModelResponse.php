<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Audit;

/** What a model returned for one prompt, with whatever cost data the provider reports. */
final class ModelResponse
{
    public function __construct(
        public readonly string $text,
        public readonly float $seconds,
        public readonly ?float $costUsd = null,
        public readonly ?int $inputTokens = null,
        public readonly ?int $outputTokens = null,
    ) {}
}
