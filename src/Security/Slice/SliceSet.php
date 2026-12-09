<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

use Magekwik\FitCheck\Security\EntryPoint;

/** Stage 3 result: slices, entry points that reach no sink, and those not sliced. */
final class SliceSet
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param list<Slice> $slices
     * @param list<EntryPoint> $noSink
     * @param list<array{entry: EntryPoint, reason: string}> $skipped
     */
    public function __construct(
        public readonly array $slices,
        public readonly array $noSink,
        public readonly array $skipped,
        public readonly int $catalogueVersion,
        public readonly int $depth,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(string $toolVersion): array
    {
        $counts = [];
        foreach ($this->slices as $slice) {
            foreach ($slice->sinkClasses() as $class) {
                $counts[$class] = ($counts[$class] ?? 0) + 1;
            }
        }
        ksort($counts);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'tool_version' => $toolVersion,
            'sink_catalogue_version' => $this->catalogueVersion,
            'depth' => $this->depth,
            'counts' => ['slices' => count($this->slices), 'no_sink' => count($this->noSink), 'skipped' => count($this->skipped), 'by_sink_class' => $counts === [] ? new \stdClass() : $counts],
            'slices' => array_map(static fn(Slice $s): array => $s->toArray(), $this->slices),
            'no_sink' => array_map(static fn(EntryPoint $e): array => ['id' => $e->id(), 'entry' => $e->display(), 'module' => $e->module], $this->noSink),
            'skipped' => array_map(static fn(array $s): array => ['id' => $s['entry']->id(), 'entry' => $s['entry']->display(), 'module' => $s['entry']->module, 'reason' => $s['reason']], $this->skipped),
        ];
    }
}
