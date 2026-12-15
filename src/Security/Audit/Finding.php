<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Audit;

use Magekwik\FitCheck\Security\Slice\Slice;
use Magekwik\FitCheck\Support\Json;

/**
 * A candidate finding from the auditor. It stays "candidate" until it is reproduced or a person
 * marks it in the baseline as confirmed, false_positive or accepted.
 */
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

    /**
     * A finding kept in the baseline, shown again for an unchanged slice.
     *
     * @param array<string, mixed> $record
     */
    public static function fromRecord(string $id, Slice $slice, array $record): self
    {
        $sink = Json::map($record['sink'] ?? null);

        return new self(
            $id,
            $slice,
            (string) Json::string($record['class'] ?? null),
            (string) Json::string($sink['file'] ?? null),
            is_int($sink['line'] ?? null) ? $sink['line'] : 0,
            Json::stringList($record['input_path'] ?? null),
            (string) Json::string($record['hypothesis'] ?? null),
            (string) Json::string($record['proof_plan'] ?? null),
            (string) Json::string($record['confidence'] ?? null),
            (string) Json::string($record['fix'] ?? null),
        );
    }

    public function with(string $id, string $status): self
    {
        return new self($id, $this->slice, $this->sinkClass, $this->sinkFile, $this->sinkLine, $this->inputPath, $this->hypothesis, $this->proofPlan, $this->confidence, $this->fix, $status);
    }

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
            'severity' => $this->status === 'confirmed' ? 'confirmed' : 'unconfirmed',
            'status' => $this->status,
        ];
    }
}
