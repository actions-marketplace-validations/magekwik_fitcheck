<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

/** One class of sink from data/security/sinks.yaml. */
final class SinkRule
{
    /**
     * @param list<array<string, mixed>> $matchers
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $flaw,
        public readonly string $lookFor,
        public readonly string $fix,
        public readonly array $matchers,
    ) {}

    /**
     * What the auditor is told about this sink class.
     *
     * @return array<string, string>
     */
    public function brief(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'typical_flaw' => $this->flaw, 'look_for' => $this->lookFor];
    }
}
