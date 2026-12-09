<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Magento;

use Magekwik\FitCheck\Support\Json;

/**
 * Core classes behind anonymous or customer routes, generated from a Magento install by
 * tools/sync-core-surface.php. Used to spot plugins on core routes when vendor/ is not installed.
 */
final class CoreSurface
{
    /**
     * @param array<string, list<array{route: string, auth: string, type: string, method: ?string}>> $byClass lower-cased class => routes
     */
    public function __construct(
        public readonly ?string $magentoVersion,
        private readonly array $byClass,
    ) {}

    public static function empty(): self
    {
        return new self(null, []);
    }

    public static function fromJson(?string $json): self
    {
        $data = $json === null ? null : Json::decodeObject($json);
        if ($data === null) {
            return self::empty();
        }
        $byClass = [];
        foreach (Json::list($data['entries'] ?? null) as $entry) {
            $entry = Json::map($entry);
            $class = Json::string($entry['class'] ?? null);
            $route = Json::string($entry['route'] ?? null);
            $auth = Json::string($entry['auth'] ?? null);
            $type = Json::string($entry['type'] ?? null);
            if ($class === null || $route === null || $auth === null || $type === null) {
                continue;
            }
            $byClass[strtolower($class)][] = ['route' => $route, 'auth' => $auth, 'type' => $type, 'method' => Json::string($entry['method'] ?? null)];
        }

        return new self(Json::string($data['magento_version'] ?? null), $byClass);
    }

    /**
     * @return list<array{route: string, auth: string, type: string, method: ?string}>
     */
    public function lookup(string $class): array
    {
        return $this->byClass[strtolower(ltrim($class, '\\'))] ?? [];
    }
}
