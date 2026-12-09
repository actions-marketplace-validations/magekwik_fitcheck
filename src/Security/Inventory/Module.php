<?php

declare(strict_types=1);

namespace Magekwik\FitCheck\Security\Inventory;

/** One Magento module in the store, from composer.lock, app/code or both. */
final class Module
{
    /**
     * @param array<string, string> $psr4 namespace prefix (with trailing backslash) => project-relative directory
     */
    public function __construct(
        public readonly ?string $name,
        public readonly ?string $package,
        public readonly ?string $version,
        public readonly ?string $path,
        public readonly string $origin,
        public readonly ?bool $enabled,
        public readonly array $psr4,
    ) {}

    /** True when the module's files are on disk and can be mapped. */
    public function hasSource(): bool
    {
        return $this->path !== null;
    }

    /**
     * Mapped unless config.php disables it. A module missing from config.php is mapped: setup:upgrade
     * enables new modules on the next deploy.
     */
    public function isMapped(): bool
    {
        return $this->hasSource() && $this->enabled !== false;
    }

    public function label(): string
    {
        return $this->name ?? $this->package ?? '(unnamed)';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'package' => $this->package,
            'version' => $this->version,
            'path' => $this->path,
            'origin' => $this->origin,
            'enabled' => $this->enabled,
            'source_present' => $this->hasSource(),
        ];
    }
}
