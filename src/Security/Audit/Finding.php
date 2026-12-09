<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Audit;

use Magekwik\FitCheck\Security\Slice\Slice;

/** A candidate finding from the auditor. It stays "candidate" until stage 5 reproduces it. */
final class Finding
{
    /**
     * @param list<string> $inputPath
     */
    public function __construct(
        public readonly string $id,
        public readonly Slice $slice,
        public readonly string $sinkClass,
        public readonly string $sinkFile,
        public readonly int $sinkLine,
        public readonly array $inputPath,
        public readonly string $hypothesis,
        public readonly string $proofPlan,
        public readonly string $confidence,
        public readonly string $fix,
        public readonly string $status = 'candidate',
    ) {}

    /** Stable across runs while the slice and sink stay the same. */
    public function fingerprint(): string
    {
        return substr(sha1(implode('|', [$this->slice->entry->id(), $this->sinkClass, $this->sinkFile])), 0, 16);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $entry = $this->slice->entry;

        return [
            'id' => $this->id,
            'fingerprint' => $this->fingerprint(),
            'module' => $entry->module,
            'origin' => $entry->origin,
            'entrypoint' => $entry->display(),
            'entry_id' => $entry->id(),
            'slice_id' => $this->slice->id(),
            'slice_hash' => $this->slice->hash(),
            'auth_level' => $entry->auth,
            'class' => $this->sinkClass,
            'sink' => ['file' => $this->sinkFile, 'line' => $this->sinkLine],
            'input_path' => $this->inputPath,
            'hypothesis' => $this->hypothesis,
            'proof_plan' => $this->proofPlan,
            'confidence' => $this->confidence,
            'fix' => $this->fix,
            'severity' => 'unconfirmed',
            'status' => $this->status,
        ];
    }
}
