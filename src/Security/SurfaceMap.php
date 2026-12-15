<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security;

use Magekwik\FitCheck\Security\Inventory\Inventory;

/** Stage 2 result: every entry point found, and which ones are listed rather than only counted. */
final class SurfaceMap
{
    public const SCHEMA_VERSION = 1;

    /**
     * @param list<EntryPoint> $entries every entry point, core and public included
     * @param list<string> $notes
     * @param list<string> $parseErrors
     */
    public function __construct(
        public readonly Inventory $inventory,
        public readonly array $entries,
        public readonly array $notes,
        public readonly array $parseErrors,
        public readonly ?Finder\MapContext $context = null,
    ) {}

    /** Listed one by one: custom and private entries, plus core entries with custom code attached. */
    public static function isListed(EntryPoint $entry): bool
    {
        return Origin::isAudited($entry->origin) || $entry->has('extended') || $entry->has('preference_override');
    }

    /** @return list<EntryPoint> */
    public function listed(): array
    {
        return array_values(array_filter($this->entries, self::isListed(...)));
    }

    /**
     * Request entry points (no second-order jobs, no template calls) by origin and auth level.
     *
     * @return array<string, array<string, int>>
     */
    public function counts(): array
    {
        $counts = [];
        foreach (Origin::ALL as $origin) {
            $counts[$origin] = array_fill_keys(AuthLevel::ALL, 0);
        }
        foreach ($this->requestEntries() as $entry) {
            ++$counts[$entry->origin][$entry->auth];
        }

        return $counts;
    }

    /** @return list<EntryPoint> */
    public function requestEntries(): array
    {
        return array_values(array_filter(
            $this->entries,
            static fn(EntryPoint $e): bool => !$e->isSecondOrder() && $e->type !== EntryPoint::TEMPLATE_DIRECTIVE,
        ));
    }

    /**
     * Anonymous request entry points owned by custom and private modules: the headline list.
     *
     * @return list<EntryPoint>
     */
    public function anonymousAudited(): array
    {
        return array_values(array_filter(
            $this->requestEntries(),
            static fn(EntryPoint $e): bool => Origin::isAudited($e->origin) && $e->auth === AuthLevel::ANONYMOUS,
        ));
    }

    /** @return list<EntryPoint> */
    public function ofType(string ...$types): array
    {
        return array_values(array_filter($this->listed(), static fn(EntryPoint $e): bool => in_array($e->type, $types, true)));
    }

    /** @return list<EntryPoint> */
    public function flagged(string $flag): array
    {
        return array_values(array_filter($this->listed(), static fn(EntryPoint $e): bool => $e->has($flag)));
    }

    /** @return list<EntryPoint> */
    public function unresolved(): array
    {
        return array_values(array_filter($this->listed(), static fn(EntryPoint $e): bool => !$e->resolved));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(string $toolVersion): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'tool_version' => $toolVersion,
            'counts' => $this->counts(),
            'notes' => $this->notes,
            'parse_errors' => $this->parseErrors,
            'disabled_modules' => array_map(static fn($m): string => $m->label(), $this->inventory->disabled()),
            'entrypoints' => array_map(static fn(EntryPoint $e): array => $e->toArray(), $this->listed()),
        ];
    }
}
