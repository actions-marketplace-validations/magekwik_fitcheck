<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Slice;

use Magekwik\FitCheck\Support\Json;
use Symfony\Component\Yaml\Yaml;

/** The versioned sink catalogue (data/security/sinks.yaml). */
final class SinkCatalogue
{
    /**
     * @param array<string, SinkRule> $rules
     */
    public function __construct(public readonly int $version, public readonly array $rules) {}

    public static function load(string $file): self
    {
        $data = Json::map(Yaml::parseFile($file));
        $rules = [];
        foreach (Json::list($data['sinks'] ?? null) as $sink) {
            $sink = Json::map($sink);
            $id = Json::string($sink['id'] ?? null);
            if ($id === null) {
                continue;
            }
            $matchers = [];
            foreach (Json::list($sink['matchers'] ?? null) as $matcher) {
                $matchers[] = Json::map($matcher);
            }
            $rules[$id] = new SinkRule(
                $id,
                Json::string($sink['name'] ?? null) ?? $id,
                Json::string($sink['flaw'] ?? null) ?? '',
                Json::string($sink['look_for'] ?? null) ?? '',
                Json::string($sink['fix'] ?? null) ?? '',
                $matchers,
            );
        }

        return new self(is_int($data['version'] ?? null) ? $data['version'] : 0, $rules);
    }

    public function get(string $id): ?SinkRule
    {
        return $this->rules[$id] ?? null;
    }

    /** @return list<string> */
    public function ids(): array
    {
        return array_keys($this->rules);
    }
}
