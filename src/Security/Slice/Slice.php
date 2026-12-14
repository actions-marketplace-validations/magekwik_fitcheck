<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

use Magekwik\FitCheck\Security\EntryPoint;

/** Stage 3 output for one entry point: the code on the paths from its handler to the sinks it reaches. */
final class Slice
{
    /**
     * @param list<SinkHit> $sinks
     * @param list<array{file: string, line: int, code: string}> $sources
     * @param list<array{class: string, method: string, file: string, start: int, end: int, depth: int, code: string}> $excerpts
     */
    public function __construct(
        public readonly EntryPoint $entry,
        public readonly array $sinks,
        public readonly array $sources,
        public readonly array $excerpts,
        public readonly bool $truncated,
    ) {}

    public function id(): string
    {
        return 'sl-' . substr($this->entry->id(), 3);
    }

    /** Content hash of the code the slice holds: changes when any excerpt changes. */
    public function hash(): string
    {
        return substr(sha1((string) json_encode([$this->entry->id(), array_column($this->excerpts, 'code'), array_map(static fn(SinkHit $h): string => $h->sinkClass . $h->code, $this->sinks)])), 0, 16);
    }

    /** @return list<string> */
    public function sinkClasses(): array
    {
        return array_values(array_unique(array_map(static fn(SinkHit $h): string => $h->sinkClass, $this->sinks)));
    }

    /** @return list<string> */
    public function files(): array
    {
        return array_values(array_unique(array_merge(array_column($this->excerpts, 'file'), array_map(static fn(SinkHit $h): string => $h->file, $this->sinks))));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'hash' => $this->hash(),
            'entry' => $this->entry->toArray(),
            'sinks' => array_map(static fn(SinkHit $h): array => $h->toArray(), $this->sinks),
            'sources' => $this->sources,
            'excerpts' => $this->excerpts,
            'truncated' => $this->truncated,
        ];
    }
}
