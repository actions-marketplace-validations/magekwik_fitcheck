<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

/** A sink found in one method. */
final class SinkHit
{
    public function __construct(
        public readonly string $sinkClass,
        public readonly string $file,
        public readonly int $line,
        public readonly string $code,
        public readonly string $via,
        public readonly string $matched,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return ['class' => $this->sinkClass, 'file' => $this->file, 'line' => $this->line, 'code' => $this->code, 'in' => $this->via, 'matched' => $this->matched];
    }
}
